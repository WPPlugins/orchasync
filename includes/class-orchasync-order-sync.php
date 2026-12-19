<?php
defined( 'ABSPATH' ) || exit;

/**
 * Hooks into WooCommerce order lifecycle and sends order data to OrchaSync,
 * which delivers it to whatever system the store is connected to there.
 *
 * Deduplication: a static in-memory set tracks order IDs already synced
 * in this request so exactly ONE API call fires per order action.
 *
 * Change detection on update: a snapshot of key order fields is taken
 * before and compared after; the API is only called if something changed.
 */
class OrchaSync_Order_Sync {

    // The linked record in the destination system. Key names predate the
    // OrchaSync rename and are kept so existing stores keep their links.
    const META_RECORD_NUMBER = '_orchasync_record_number';
    const META_RECORD_URL    = '_orchasync_record_url';
    const META_SYSTEM    = '_orchasync_external_system';

    /** Hash of the order as it was when last sent to OrchaSync (see mark_sent()). */
    const META_SNAPSHOT  = '_orchasync_order_snapshot';

    /** In-memory set of order IDs synced during this PHP request. */
    private static $synced_this_request = [];

    public static function init() {
        // Priority 10 — new orders via checkout payment.
        add_action( 'woocommerce_payment_complete',      [ __CLASS__, 'on_payment_complete' ], 10, 1 );

        // Orders created already paid (admin, REST API, imports, POS-style
        // flows) fire neither payment_complete nor a status change.
        add_action( 'woocommerce_new_order',             [ __CLASS__, 'on_new_order' ], 10, 2 );

        // Priority 10 — status changes.
        add_action( 'woocommerce_order_status_changed',  [ __CLASS__, 'on_status_changed' ], 10, 4 );

        // Refunds, full or partial (a partial refund changes no status, so it
        // was never sent before 2.6).
        add_action( 'woocommerce_order_refunded',        [ __CLASS__, 'on_refunded' ], 10, 2 );

        // Priority 20 — catch-all admin saves, skipped if already claimed above.
        add_action( 'woocommerce_update_order',          [ __CLASS__, 'on_update_order' ], 20, 2 );

        // Background worker that performs the actual API call (see sync()).
        add_action( 'orchasync_send_order', [ __CLASS__, 'dispatch' ], 10, 3 );
    }

    // ── Snapshot ──────────────────────────────────────────────────────────────

    /**
     * Remember the order as it was when it reached OrchaSync, so a later save
     * that changes none of the fields we send is not sent again.
     *
     * (This used to be taken just before every save, but by then the order
     * already held the new values, so every save looked unchanged.)
     */
    public static function mark_sent( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return;
        }
        $order->update_meta_data( self::META_SNAPSHOT, self::order_hash( $order ) );
        $order->save_meta_data();
    }

    /**
     * Generates a compact hash of the fields we care about.
     */
    private static function order_hash( $order ) {
        $data = [
            'status'          => $order->get_status(),
            'total'           => $order->get_total(),
            'billing_first'   => $order->get_billing_first_name(),
            'billing_last'    => $order->get_billing_last_name(),
            'billing_email'   => $order->get_billing_email(),
            'billing_phone'   => $order->get_billing_phone(),
            'billing_address' => $order->get_billing_address_1() . $order->get_billing_address_2(),
            'billing_city'    => $order->get_billing_city(),
            'billing_state'   => $order->get_billing_state(),
            'billing_postcode' => $order->get_billing_postcode(),
            'billing_country' => $order->get_billing_country(),
            'shipping_address'=> $order->get_shipping_address_1() . $order->get_shipping_address_2(),
            'shipping_city'   => $order->get_shipping_city(),
            'shipping_state'  => $order->get_shipping_state(),
            'shipping_postcode'=> $order->get_shipping_postcode(),
            'customer_note'   => $order->get_customer_note(),
            'payment_method'  => $order->get_payment_method(),
            'shipping_total'  => $order->get_shipping_total(),
            'discount_total'  => $order->get_discount_total(),
            'line_items'      => [],
            'meta'            => [],
        ];

        foreach ( $order->get_items() as $item ) {
            $data['line_items'][] = $item->get_product_id() . ':' . $item->get_quantity() . ':' . $item->get_total();
        }

        // Include order meta keys that are configured as dynamic custom fields
        // so that updating those meta fields triggers a sync.
        $custom_fields = OrchaSync_Settings::get_option( 'custom_fields', [] );
        if ( is_array( $custom_fields ) ) {
            foreach ( $custom_fields as $cf ) {
                if (
                    ! empty( $cf['key'] ) &&
                    isset( $cf['value_type'] ) &&
                    $cf['value_type'] === OrchaSync_Settings::VT_ORDER_META &&
                    ! empty( $cf['value'] )
                ) {
                    $data['meta'][ $cf['value'] ] = (string) $order->get_meta( $cf['value'] );
                }
            }
        }

        // Also always include the plugin's own internal ID meta
        $data['meta']['orchasync_internal_id'] = (string) $order->get_meta( 'orchasync_internal_id' );

        return md5( serialize( $data ) );
    }

    // ── Deduplication ────────────────────────────────────────────────────────

    private static function claim( $order_id ) {
        if ( isset( self::$synced_this_request[ $order_id ] ) ) {
            return false;
        }
        self::$synced_this_request[ $order_id ] = true;
        return true;
    }

    // ── Hook callbacks ────────────────────────────────────────────────────────

    public static function on_payment_complete( $order_id ) {
        if ( ! OrchaSync_Settings::is_order_sync_enabled() ) return;
        if ( ! self::claim( $order_id ) ) return;
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;
        self::sync( $order, 'order_created' );
        do_action( 'orchasync_order_created', $order_id );
    }

    /** Statuses that mean the order is placed and should go to OrchaSync. */
    private static function placed_statuses() {
        return apply_filters( 'orchasync_placed_order_statuses', [ 'processing', 'completed', 'on-hold' ] );
    }

    public static function on_new_order( $order_id, $order = null ) {
        if ( ! OrchaSync_Settings::is_order_sync_enabled() ) return;
        $order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
        // Checkout orders start as pending; they are sent on payment instead.
        if ( ! $order || ! in_array( $order->get_status(), self::placed_statuses(), true ) ) return;
        if ( ! self::claim( $order_id ) ) return;
        self::sync( $order, 'order_created' );
        do_action( 'orchasync_order_created', $order_id );
    }

    public static function on_status_changed( $order_id, $old_status, $new_status, $order ) {
        if ( ! OrchaSync_Settings::is_order_sync_enabled() ) return;
        // Checkout payment fires this and payment_complete in one request;
        // claim() makes sure only one of them sends. A pending order the
        // admin marks as processing now gets sent too (it used to be skipped).
        if ( ! self::claim( $order_id ) ) return;
        $placed = $old_status === 'pending' && in_array( $new_status, self::placed_statuses(), true );
        self::sync( $order, $placed ? 'order_created' : 'order_status_changed', [
            'status_change' => [ 'old_status' => $old_status, 'new_status' => $new_status ],
        ] );
        if ( $placed ) {
            do_action( 'orchasync_order_created', $order_id );
        } else {
            do_action( 'orchasync_order_updated', $order_id );
        }
    }

    public static function on_refunded( $order_id, $refund_id ) {
        if ( ! OrchaSync_Settings::is_order_sync_enabled() ) return;
        $order = wc_get_order( $order_id );
        if ( ! $order || ! self::claim( $order_id ) ) return;
        self::sync( $order, 'order_refunded', [ 'refund_id' => (int) $refund_id ] );
        do_action( 'orchasync_order_updated', $order_id );
    }

    public static function on_update_order( $order_id, $order ) {
        if ( ! OrchaSync_Settings::is_order_sync_enabled() ) return;
        if ( ! $order || in_array( $order->get_status(), [ 'auto-draft', 'checkout-draft' ], true ) ) return;

        // Change detection first, and only then claim: claiming an unchanged
        // order used to block the status-change hook that runs right after
        // in the same request, so orders created or completed through the
        // REST API (or by OrchaSync) were never sent.
        $old_hash = $order->get_meta( self::META_SNAPSHOT );
        if ( $old_hash !== '' && $old_hash === self::order_hash( $order ) ) {
            return; // Nothing we send has changed since the last send.
        }
        if ( ! self::claim( $order_id ) ) return;

        self::sync( $order, 'order_updated' );
        do_action( 'orchasync_order_updated', $order_id );
    }

    // ── Core sync ─────────────────────────────────────────────────────────────

    /**
     * Queues the sync. By default it runs asynchronously via Action Scheduler
     * (bundled with WooCommerce) so a slow or unreachable API never blocks
     * checkout or an order save. Falls back to inline sending when Action
     * Scheduler isn't available or when disabled via the `orchasync_sync_async` filter.
     */
    /** order_created → order.created (the names in settings and in order_event). */
    public static function event_name( $event ) {
        $map = [
            'order_created'        => 'order.created',
            'order_status_changed' => 'order.status_changed',
            'order_updated'        => 'order.updated',
            'order_refunded'       => 'order.refunded',
        ];
        return isset( $map[ $event ] ) ? $map[ $event ] : $event;
    }

    private static function sync( $order, $event, $extra = [] ) {
        $order_id = $order->get_id();

        // Only the order events ticked in settings, e.g. just new orders.
        if ( ! OrchaSync_Settings::event_enabled( self::event_name( $event ) ) ) {
            return;
        }

        /** Filter: set false to send inline instead of in the background. */
        $async = apply_filters( 'orchasync_sync_async', true, $order_id, $event );

        if ( $async && function_exists( 'as_enqueue_async_action' ) ) {
            as_enqueue_async_action( 'orchasync_send_order', [ $order_id, $event, $extra ], 'orchasync' );
            return;
        }

        self::dispatch( $order_id, $event, $extra );
    }

    /**
     * Performs the actual API call. Runs in the background (Action Scheduler) or
     * inline on the fallback path. Rebuilds the payload at run time so it reflects
     * the latest order state.
     *
     * @param int    $order_id
     * @param string $event
     * @param array  $extra
     */
    public static function dispatch( $order_id, $event = 'order_sync', $extra = [] ) {
        $name = self::event_name( $event );
        if ( ! OrchaSync_Settings::is_order_sync_enabled() || ( $name !== 'order_sync' && ! OrchaSync_Settings::event_enabled( $name ) ) ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $payload = self::build_payload( $order );
        if ( ! empty( $extra ) && is_array( $extra ) ) {
            $payload = array_merge( $payload, $extra );
        }
        // Which kind of order event this is. The event name OrchaSync sees
        // stays the listener field value (existing workflows keep working);
        // filter on order_event to run a workflow only for, say, new orders.
        if ( $name !== 'order_sync' ) {
            $payload['order_event'] = $name;
            if ( ! isset( $payload['event_type'] ) ) {
                $payload['event_type'] = $name;
            }
        }

        $response = OrchaSync_API::send_order( $order_id, $payload, $event );
        if ( is_wp_error( $response ) ) {
            $order->add_order_note( sprintf(
                /* translators: %1$s: value, %2$s: value */ __( '[OrchaSync] Sync failed (%1$s): %2$s', 'orchasync' ),
                $event, $response->get_error_message()
            ) );
            return;
        }

        self::mark_sent( $order );
        self::handle_response( $order, $response );
    }

    // ── Payload ───────────────────────────────────────────────────────────────

    public static function build_payload( $order ) {
        $line_items = [];
        foreach ( $order->get_items() as $item ) {
            $product     = $item->get_product();
            $product_id  = $item->get_product_id();
            $variation_id = $item->get_variation_id();

            // External ID (the record's ID in the connected system): prefer variation-level, fall back to parent product
            $external_id = '';
            if ( $variation_id ) {
                $external_id = (string) get_post_meta( $variation_id, OrchaSync_Internal_Id_Meta::META_KEY, true );
            }
            if ( $external_id === '' ) {
                $external_id = (string) get_post_meta( $product_id, OrchaSync_Internal_Id_Meta::META_KEY, true );
            }

            $line_items[] = [
                'product_id'          => $product_id,
                'variation_id'        => $variation_id,
                'sku'                 => $product ? $product->get_sku() : '',
                'name'                => $item->get_name(),
                'quantity'            => $item->get_quantity(),
                'subtotal'            => $item->get_subtotal(),
                'total'               => $item->get_total(),
                'tax_total'           => $item->get_total_tax(),
                'external_id'         => $external_id,
            ];
        }

        $payload = [
            'source'         => 'woocommerce',
            'order_id'       => $order->get_id(),
            'order_number'   => $order->get_order_number(),
            'status'         => $order->get_status(),
            'currency'       => $order->get_currency(),
            'total'          => $order->get_total(),
            'subtotal'       => $order->get_subtotal(),
            'total_tax'      => $order->get_total_tax(),
            'shipping_total' => $order->get_shipping_total(),
            'discount_total' => $order->get_discount_total(),
            'payment_method' => $order->get_payment_method(),
            'date_created'   => $order->get_date_created()  ? $order->get_date_created()->format( DATE_ATOM )  : '',
            'date_modified'  => $order->get_date_modified() ? $order->get_date_modified()->format( DATE_ATOM ) : '',
            'customer_id'    => $order->get_customer_id(),
            'customer_email' => $order->get_billing_email(),
            'customer_note'  => $order->get_customer_note(),
            'billing'        => [
                'first_name' => $order->get_billing_first_name(),
                'last_name'  => $order->get_billing_last_name(),
                'company'    => $order->get_billing_company(),
                'address_1'  => $order->get_billing_address_1(),
                'address_2'  => $order->get_billing_address_2(),
                'city'       => $order->get_billing_city(),
                'state'      => $order->get_billing_state(),
                'postcode'   => $order->get_billing_postcode(),
                'country'    => $order->get_billing_country(),
                'phone'      => $order->get_billing_phone(),
            ],
            'shipping'       => [
                'first_name' => $order->get_shipping_first_name(),
                'last_name'  => $order->get_shipping_last_name(),
                'company'    => $order->get_shipping_company(),
                'address_1'  => $order->get_shipping_address_1(),
                'address_2'  => $order->get_shipping_address_2(),
                'city'       => $order->get_shipping_city(),
                'state'      => $order->get_shipping_state(),
                'postcode'   => $order->get_shipping_postcode(),
                'country'    => $order->get_shipping_country(),
            ],
            'line_items'      => $line_items,
            // Shipment tracking, for channels that need it back (Amazon).
            'tracking'        => self::tracking( $order ),
            'external_record' => [
                'system' => self::linked_record( $order )['system'],
                'number' => self::linked_record( $order )['number'],
                'url'    => self::linked_record( $order )['url'],
            ],
        ];

        // Listener field (static, top-level)
        $listener = OrchaSync_Settings::get_listener_field();
        if ( ! empty( $listener ) ) {
            $payload = array_merge( $payload, $listener );
        }

        // Dynamic custom fields (resolved against live order/user meta)
        $custom = OrchaSync_Settings::get_custom_fields( $order );
        if ( ! empty( $custom ) ) {
            $payload['custom_fields'] = $custom;
        }

        return apply_filters( 'orchasync_order_payload', $payload, $order );
    }

    // ── Response ──────────────────────────────────────────────────────────────

    /**
     * The record OrchaSync created or updated in the destination system.
     * Accepts record_number / record_url / system, and the older
     * so_number / so_url names.
     *
     * @return array{number:string, url:string, system:string}
     */
    /**
     * The order's tracking, newest first, from WooCommerce Shipment Tracking or
     * Advanced Shipment Tracking (_wc_shipment_tracking_items), or the
     * orchasync_tracking_* fields OrchaSync writes. Empty when there is none.
     *
     * @return array{tracking_number?: string, carrier?: string, tracking_url?: string, items?: array}
     */
    public static function tracking( $order ) {
        $items = [];
        $stored = $order->get_meta( '_wc_shipment_tracking_items' );
        if ( is_array( $stored ) ) {
            foreach ( $stored as $row ) {
                if ( ! is_array( $row ) || empty( $row['tracking_number'] ) ) continue;
                $items[] = [
                    'tracking_number' => (string) $row['tracking_number'],
                    'carrier'         => (string) ( ! empty( $row['custom_tracking_provider'] ) ? $row['custom_tracking_provider'] : ( $row['tracking_provider'] ?? '' ) ),
                    'tracking_url'    => (string) ( $row['custom_tracking_link'] ?? '' ),
                    'date_shipped'    => isset( $row['date_shipped'] ) ? (string) $row['date_shipped'] : '',
                ];
            }
        }
        $own = (string) $order->get_meta( 'orchasync_tracking_number' );
        if ( $own !== '' ) {
            $items[] = [
                'tracking_number' => $own,
                'carrier'         => (string) $order->get_meta( 'orchasync_carrier' ),
                'tracking_url'    => (string) $order->get_meta( 'orchasync_tracking_url' ),
                'date_shipped'    => '',
            ];
        }
        if ( ! $items ) {
            return [];
        }
        $latest = end( $items );

        return [
            'tracking_number' => $latest['tracking_number'],
            'carrier'         => $latest['carrier'],
            'tracking_url'    => $latest['tracking_url'],
            'items'           => $items,
        ];
    }

    public static function linked_record_from( $data ) {
        $data = is_array( $data ) ? $data : [];
        $pick = function ( array $keys ) use ( $data ) {
            foreach ( $keys as $key ) {
                if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && (string) $data[ $key ] !== '' ) {
                    return (string) $data[ $key ];
                }
            }
            return '';
        };

        return [
            'number' => sanitize_text_field( $pick( [ 'record_number', 'so_number' ] ) ),
            'url'    => esc_url_raw( $pick( [ 'record_url', 'so_url' ] ) ),
            'system' => sanitize_text_field( $pick( [ 'system', 'target_system' ] ) ),
        ];
    }

    /** Store the linked record and note it on the order. */
    public static function save_linked_record( $order, array $record ) {
        if ( $record['number'] ) $order->update_meta_data( self::META_RECORD_NUMBER, $record['number'] );
        if ( $record['url'] )    $order->update_meta_data( self::META_RECORD_URL, $record['url'] );
        if ( $record['system'] ) $order->update_meta_data( self::META_SYSTEM, $record['system'] );
    }

    /**
     * The order's linked record. Set by a result sent to the plugin's webhook,
     * or written straight onto the order by an OrchaSync flow through the
     * WooCommerce REST API as orchasync_record_number / orchasync_record_url /
     * orchasync_system meta (no plugin token needed for that).
     *
     * @return array{number:string, url:string, system:string}
     */
    public static function linked_record( $order ) {
        if ( ! $order ) {
            return [ 'number' => '', 'url' => '', 'system' => '' ];
        }
        $get = function ( $primary, $fallback ) use ( $order ) {
            $value = (string) $order->get_meta( $primary );
            return $value !== '' ? $value : (string) $order->get_meta( $fallback );
        };
        return [
            'number' => $get( self::META_RECORD_NUMBER, 'orchasync_record_number' ),
            'url'    => $get( self::META_RECORD_URL, 'orchasync_record_url' ),
            'system' => $get( self::META_SYSTEM, 'orchasync_system' ),
        ];
    }

    /** Name of the connected system for this order, e.g. "Shopify". */
    public static function system_label( $order ) {
        $system = self::linked_record( $order )['system'];
        return $system !== '' ? $system : __( 'the connected system', 'orchasync' );
    }

    public static function handle_response( $order, $response ) {
        $record = self::linked_record_from( $response );
        if ( ! $record['number'] && ! $record['url'] ) {
            return;
        }
        self::save_linked_record( $order, $record );
        $order->save_meta_data();
        $order->add_order_note( sprintf(
            /* translators: 1: system name, 2: record number */
            __( '[OrchaSync] Synced to %1$s. Record #: %2$s', 'orchasync' ),
            self::system_label( $order ),
            $record['number'] ?: 'N/A'
        ) );
    }
}
