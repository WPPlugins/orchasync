<?php
defined( 'ABSPATH' ) || exit;

/**
 * REST API endpoint that receives results from OrchaSync (for example the
 * record created in an ERP, store or CRM for an order).
 *
 * Endpoint : POST /wp-json/orchasync/v1/response
 * Auth     : Authorization: Bearer <webhook_token from settings>
 *
 * Expected body:
 * {
 *   "id":       "8844029",
 *   "success":  true,
 *   "location": "https://erp.example.com/records/8844029",
 *   "order_id": 123          // optional: WooCommerce order ID to attach response to
 * }
 */
class OrchaSync_Webhook_Receiver {

    public static function init() {
        // Hook on both rest_api_init and init to ensure routes register
        // regardless of request type or caching layer.
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ], 1 );
    }

    /**
     * REST namespaces to register. Sites upgraded from before 3.0 also keep
     * the earlier namespace, so workflows that call the old address carry on.
     */
    public static function namespaces() {
        return get_option( 'orchasync_wcn_migrated' ) === 'legacy' ? [ 'orchasync/v1', 'wcn/v1' ] : [ 'orchasync/v1' ];
    }

    public static function register_routes() {
        foreach ( self::namespaces() as $ns ) {
            self::register_routes_in( $ns );
        }
    }

    private static function register_routes_in( $ns ) {
        register_rest_route( $ns, '/response', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'handle' ],
            'permission_callback' => [ __CLASS__, 'authenticate' ],
        ] );

        // Dedicated endpoint to set orchasync_internal_id on any object type.
        // POST /wp-json/orchasync/v1/internal-id
        // Body: { "type": "product|user|order", "id": 123, "value": "8398" }
        // Auth: same Bearer token as the response endpoint.
        register_rest_route( $ns, '/internal-id', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'handle_internal_id' ],
            'permission_callback' => [ __CLASS__, 'authenticate' ],
        ] );
    }

    // ── Auth ──────────────────────────────────────────────────────────────────

    public static function authenticate( WP_REST_Request $request ) {
        $token = OrchaSync_Settings::get_option( 'webhook_token', '' );
        if ( empty( $token ) ) {
            return new WP_Error( 'orchasync_no_token', __( 'Webhook token not configured.', 'orchasync' ), [ 'status' => 500 ] );
        }

        // 1) HMAC signature (preferred): X-FC-Signature over the raw request body,
        //    keyed by the webhook token. Matches OrchaSync's signing convention.
        $signature = $request->get_header( OrchaSync_Signature::HEADER );
        if ( $signature ) {
            if ( OrchaSync_Signature::verify( $request->get_body(), $token, $signature ) ) {
                return true;
            }
            return new WP_Error( 'orchasync_bad_signature', __( 'Invalid webhook signature.', 'orchasync' ), [ 'status' => 401 ] );
        }

        // 2) Bearer token (backward compatible for senders that don't sign).
        $auth   = $request->get_header( 'Authorization' );
        $bearer = '';
        if ( $auth && stripos( $auth, 'Bearer ' ) === 0 ) {
            $bearer = trim( substr( $auth, 7 ) );
        }

        if ( $bearer !== '' && hash_equals( $token, $bearer ) ) {
            return true;
        }

        return new WP_Error( 'orchasync_unauthorized', __( 'Invalid or missing credentials.', 'orchasync' ), [ 'status' => 401 ] );
    }

    // ── Handler ───────────────────────────────────────────────────────────────

    public static function handle( WP_REST_Request $request ) {
        $body = $request->get_json_params();

        if ( empty( $body ) ) {
            return new WP_REST_Response( [ 'success' => false, 'message' => 'Empty body.' ], 400 );
        }

        $record_id = isset( $body['id'] )       ? sanitize_text_field( $body['id'] )  : '';
        $success     = isset( $body['success'] )  ? (bool) $body['success']             : false;
        $location    = isset( $body['location'] ) ? esc_url_raw( $body['location'] )    : '';
        $target      = isset( $body['target'] )   ? sanitize_text_field( $body['target'] ) : '';
        $order_id    = isset( $body['order_id'] ) ? absint( $body['order_id'] )         : 0;

        // Log the incoming payload
        OrchaSync_API::log( $order_id, 'webhook_received', rest_url( 'orchasync/v1/response' ), [], $body, 200 );

        // OrchaSync ran the workflow but the destination turned the record down.
        if ( isset( $body['success'] ) && ! $success ) {
            $reason = '';
            foreach ( [ 'message', 'error' ] as $k ) {
                if ( ! empty( $body[ $k ] ) && is_string( $body[ $k ] ) ) {
                    $reason = sanitize_text_field( $body[ $k ] );
                    break;
                }
            }
            if ( $order_id && ( $failed_order = wc_get_order( $order_id ) ) ) {
                $failed_order->add_order_note( sprintf(
                    /* translators: %s: reason */
                    __( '[OrchaSync] Sync failed in the destination system: %s', 'orchasync' ),
                    $reason !== '' ? $reason : __( 'no reason given', 'orchasync' )
                ) );
            }
            do_action( 'orchasync_sync_failed', $order_id, 'order_sync', 0, ( $target !== '' && $target !== 'order' ? '(' . $target . ') ' : '' ) . $reason, 'result' );
        }

        if ( $order_id && $success && $record_id ) {
            $order = wc_get_order( $order_id );
            if ( $order ) {
                // Always store the raw record ID, its location and the time received
                $order->update_meta_data( '_orchasync_record_id', $record_id );
                if ( $location ) {
                    $order->update_meta_data( '_orchasync_record_location', $location );
                }
                $order->update_meta_data( '_orchasync_webhook_received_at', current_time( 'mysql' ) );

                // The linked record (record_number/record_url/system, or the older so_number/so_url).
                $record    = OrchaSync_Order_Sync::linked_record_from( $body );
                $so_number = $record['number'];
                $so_url    = $record['url'];

                // If no explicit so_url, derive it from location when target is order/sales_order
                if ( ! $so_url && $location && in_array( $target, [ 'order', 'sales_order', 'salesorder', '' ], true ) ) {
                    $so_url = $location;
                }
                $record['url'] = $so_url;
                OrchaSync_Order_Sync::save_linked_record( $order, $record );
                $system = OrchaSync_Order_Sync::system_label( $order );

                // Route internal ID to the right entity based on target
                if ( $target === 'customer' ) {
                    $customer_id = $order->get_customer_id();
                    if ( $customer_id ) {
                        update_user_meta( $customer_id, OrchaSync_Internal_Id_Meta::META_KEY, $record_id );
                        $order->add_order_note( sprintf(
                            /* translators: 1: system, 2: id, 3: user id */
                            __( '[OrchaSync] Customer linked in %1$s. ID %2$s stored on user #%3$d', 'orchasync' ),
                            $system, $record_id, $customer_id
                        ) );
                    } else {
                        $order->update_meta_data( OrchaSync_Internal_Id_Meta::META_KEY, $record_id );
                        $order->add_order_note( sprintf(
                            /* translators: 1: system, 2: id */
                            __( '[OrchaSync] Guest customer linked in %1$s. ID: %2$s', 'orchasync' ),
                            $system, $record_id
                        ) );
                    }
                } else {
                    $order->update_meta_data( OrchaSync_Internal_Id_Meta::META_KEY, $record_id );
                    $note = sprintf(
                        /* translators: 1: record type, 2: system, 3: id */
                        __( '[OrchaSync] %1$s synced to %2$s. ID: %3$s', 'orchasync' ),
                        ucfirst( str_replace( '_', ' ', $target ?: 'order' ) ), $system, $record_id
                    );
                    if ( $so_number ) {
                        $note .= sprintf( /* translators: %s: value */ __( ' | Record #: %s', 'orchasync' ), $so_number );
                    }
                    if ( $so_url ) {
                        $note .= sprintf( ' | <a href="%s" target="_blank">%s</a>',
                            esc_url( $so_url ),
                            /* translators: %s: system name */
                            esc_html( sprintf( __( 'Open in %s', 'orchasync' ), $system ) )
                        );
                    }
                    $order->add_order_note( $note );
                }

                $order->save_meta_data();
            }
        }

        /**
         * Fires after a result from OrchaSync is received and processed.
         *
         * @param array $body      Decoded request body.
         * @param int   $order_id  WooCommerce order ID (0 if not provided).
         */
        do_action( 'orchasync_webhook_received', $body, $order_id );

        return new WP_REST_Response( [
            'success'  => true,
            'message'  => 'Response received.',
            'order_id' => $order_id,
            'target'   => $target,
        ], 200 );
    }

    // ── Internal ID setter endpoint ───────────────────────────────────────────

    /**
     * POST /wp-json/orchasync/v1/internal-id
     *
     * Body:
     * {
     *   "type":  "product" | "user" | "order",
     *   "id":    123,
     *   "value": "8398"
     * }
     */
    public static function handle_internal_id( WP_REST_Request $request ) {
        // Try JSON body first, then fall back to body params, then query params
        $body = $request->get_json_params();
        if ( empty( $body ) ) {
            $body = $request->get_body_params();
        }
        if ( empty( $body ) ) {
            // Last resort: parse raw body manually
            $raw = $request->get_body();
            if ( $raw ) {
                $decoded = json_decode( $raw, true );
                if ( is_array( $decoded ) ) {
                    $body = $decoded;
                }
            }
        }

        $type  = isset( $body['type'] )  ? sanitize_text_field( $body['type'] )  : '';
        $id    = isset( $body['id'] )    ? absint( $body['id'] )                 : 0;
        $value = isset( $body['value'] ) ? sanitize_text_field( $body['value'] ) : '';

        // Also check query params as last fallback
        if ( ! $id ) {
            $id = absint( $request->get_param( 'id' ) );
        }
        if ( ! $type ) {
            $type = sanitize_text_field( $request->get_param( 'type' ) );
        }
        if ( ! $value && $value !== '0' ) {
            $value = sanitize_text_field( $request->get_param( 'value' ) );
        }

        if ( ! $id ) {
            // Do NOT echo request headers/body back here — that would leak the
            // Authorization token to the caller. A plain error is enough.
            return new WP_REST_Response( [
                'success' => false,
                'message' => 'Missing id. Provide type, id and value in the JSON body.',
            ], 400 );
        }

        $key = OrchaSync_Internal_Id_Meta::META_KEY;

        switch ( $type ) {
            case 'product':
            case 'variation':
                update_post_meta( $id, $key, $value );
                break;

            case 'user':
            case 'customer':
                update_user_meta( $id, $key, $value );
                break;

            case 'order':
                $order = wc_get_order( $id );
                if ( ! $order ) {
                    return new WP_REST_Response( [ 'success' => false, 'message' => 'Order not found.' ], 404 );
                }
                $order->update_meta_data( $key, $value );
                $order->save_meta_data();
                break;

            default:
                return new WP_REST_Response( [ 'success' => false, 'message' => 'Unknown type. Use: product, user, order.' ], 400 );
        }

        return new WP_REST_Response( [
            'success' => true,
            'type'    => $type,
            'id'      => $id,
            'key'     => $key,
            'value'   => $value,
        ], 200 );
    }
}
