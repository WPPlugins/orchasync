<?php
defined( 'ABSPATH' ) || exit;

/**
 * Handles all outbound API calls to OrchaSync
 * and persists every request/response to the log table.
 */
class OrchaSync_API {

    public static function init() {
        // Schedule daily log cleanup if retention is configured.
        if ( ! wp_next_scheduled( 'orchasync_daily_log_cleanup' ) ) {
            wp_schedule_event( time(), 'daily', 'orchasync_daily_log_cleanup' );
        }
        add_action( 'orchasync_daily_log_cleanup', [ __CLASS__, 'cleanup_old_logs' ] );
    }

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * POSTs order data to the external API.
     *
     * @param  int    $order_id WooCommerce order ID.
     * @param  array  $payload  Data to send.
     * @param  string $event    Label for the log row (e.g. 'order_created').
     * @return array|WP_Error  Decoded response body or WP_Error on failure.
     */
    public static function send_order( $order_id, $payload, $event = 'order_sync' ) {
        $endpoint       = OrchaSync_Settings::get_option( 'api_endpoint', '' );
        $secret_key     = OrchaSync_Settings::get_option( 'secret_key', '' );
        $signing_secret = OrchaSync_Settings::get_option( 'signing_secret', '' );

        if ( empty( $endpoint ) ) {
            return new WP_Error( 'orchasync_no_endpoint', __( 'The OrchaSync listener URL is not configured.', 'orchasync' ) );
        }

        // Encode once so the signature covers the exact bytes we send.
        $body = wp_json_encode( $payload );

        $headers = [
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $secret_key,
            'X-Source'      => 'OrchaSync-WordPress/' . ORCHASYNC_VERSION,
        ];

        // HMAC-SHA256 signature (OrchaSync's X-FC-Signature). Sent when a signing
        // secret is configured; OrchaSync verifies it against the same secret.
        $signature = OrchaSync_Signature::sign( $body, $signing_secret );
        if ( $signature !== '' ) {
            $headers[ OrchaSync_Signature::HEADER ] = $signature;
        }

        $args = [
            'method'  => 'POST',
            // Short timeout: order saves run through this. The real work happens
            // asynchronously (see OrchaSync_Order_Sync), so we never want to hang a
            // request for long even on the synchronous fallback path.
            'timeout' => 15,
            'headers' => $headers,
            'body'    => $body,
        ];

        /**
         * Fires before the API request is sent.
         *
         * @param int    $order_id
         * @param array  $payload
         * @param string $event
         * @param array  $args     HTTP request args (modifiable via filter below).
         */
        do_action( 'orchasync_before_api_request', $order_id, $payload, $event, $args );

        /**
         * Filters the HTTP request args before sending.
         *
         * @param array  $args
         * @param int    $order_id
         * @param string $event
         */
        $args = apply_filters( 'orchasync_api_request_args', $args, $order_id, $event );

        $response    = wp_remote_post( $endpoint, $args );
        $http_status = 0;
        $body        = '';

        if ( is_wp_error( $response ) ) {
            $body = $response->get_error_message();
            self::log( $order_id, $event, $endpoint, $payload, $body, 0 );
            /**
             * Fires when a request to OrchaSync fails (unreachable, timed out,
             * or not a 2xx answer). Failure emails listen to this.
             *
             * @param int    $order_id Object ID (order, product, post, user; 0 if none).
             * @param string $event
             * @param int    $status   HTTP status, 0 when there was no answer.
             * @param string $message
             * @param string $source   'send'
             */
            do_action( 'orchasync_sync_failed', $order_id, $event, 0, $body, 'send' );
            return $response;
        }

        $http_status = wp_remote_retrieve_response_code( $response );
        $body        = wp_remote_retrieve_body( $response );

        self::log( $order_id, $event, $endpoint, $payload, $body, $http_status );

        $decoded = json_decode( $body, true );

        /**
         * Fires after the API response is received.
         *
         * @param int    $order_id
         * @param mixed  $decoded  Decoded JSON response.
         * @param int    $http_status
         * @param string $event
         */
        do_action( 'orchasync_after_api_response', $order_id, $decoded, $http_status, $event );

        if ( $http_status < 200 || $http_status >= 300 ) {
            $reason = is_array( $decoded ) && isset( $decoded['message'] ) ? (string) $decoded['message'] : mb_substr( wp_strip_all_tags( (string) $body ), 0, 300 );
            do_action( 'orchasync_sync_failed', $order_id, $event, (int) $http_status, $reason, 'send' );
            return new WP_Error( 'orchasync_api_error', sprintf( /* translators: %d: number */ __( 'API returned HTTP %d.', 'orchasync' ), $http_status ), $decoded );
        }

        /**
         * Fires when OrchaSync accepted a request (2xx).
         *
         * @param string $event
         */
        do_action( 'orchasync_sync_succeeded', $event );

        return is_array( $decoded ) ? $decoded : [];
    }

    /**
     * Sends a lightweight test payload to the configured endpoint so admins can
     * verify connectivity, auth, and signing without creating a real order.
     *
     * @return array { ok: bool, status: int, message: string }
     */
    public static function test_connection() {
        $endpoint = OrchaSync_Settings::get_option( 'api_endpoint', '' );
        if ( empty( $endpoint ) ) {
            return [ 'ok' => false, 'status' => 0, 'message' => __( 'No OrchaSync listener URL configured.', 'orchasync' ) ];
        }

        $payload = [
            'event'     => 'connection_test',
            'source'    => 'OrchaSync-WordPress/' . ORCHASYNC_VERSION,
            'site'      => home_url(),
            'timestamp' => current_time( 'mysql' ),
        ];
        // Include the listener field so the receiver can route the ping.
        $payload = array_merge( $payload, OrchaSync_Settings::get_listener_field() );

        $result = self::send_order( 0, $payload, 'connection_test' );

        if ( is_wp_error( $result ) ) {
            $data   = $result->get_error_data();
            $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
            return [
                'ok'      => false,
                'status'  => $status,
                'message' => $result->get_error_message(),
            ];
        }

        return [
            'ok'      => true,
            'status'  => 200,
            'message' => __( 'Connected — OrchaSync accepted the test payload.', 'orchasync' ),
        ];
    }

    // ── Logging ───────────────────────────────────────────────────────────────

    /**
     * Inserts a log row into the database.
     *
     * @param int    $order_id
     * @param string $event
     * @param string $endpoint
     * @param mixed  $request   Array or string.
     * @param mixed  $response  Array or string.
     * @param int    $http_status
     * @return int|false  Inserted row ID, or false on failure.
     */
    public static function log( $order_id, $event, $endpoint, $request, $response, $http_status ) {
        global $wpdb;

        $table = $wpdb->prefix . ORCHASYNC_LOG_TABLE;

        $request_str  = is_array( $request )  ? wp_json_encode( $request )  : (string) $request;
        $response_str = is_array( $response ) ? wp_json_encode( $response ) : (string) $response;

        // Strip the secret key from logged request headers.
        $request_str = preg_replace( '/"Authorization":"Bearer [^"]*"/', '"Authorization":"Bearer [REDACTED]"', $request_str );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own log table
        $result = $wpdb->insert(
            $table,
            [
                'order_id'    => (int) $order_id,
                'event'       => substr( preg_replace( '/[^a-z0-9._\-\/]/', '', strtolower( (string) $event ) ), 0, 60 ),
                'endpoint'    => esc_url_raw( $endpoint ),
                'request'     => $request_str,
                'response'    => $response_str,
                'http_status' => (int) $http_status,
                'created_at'  => current_time( 'mysql' ),
            ],
            [ '%d', '%s', '%s', '%s', '%s', '%d', '%s' ]
        );

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Returns log rows for a specific order.
     *
     * @param int $order_id
     * @return array
     */
    public static function get_logs_for_order( $order_id ) {
        global $wpdb;
        $table = $wpdb->prefix . ORCHASYNC_LOG_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own log table
        return $wpdb->get_results(
            $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY created_at DESC', $table, $order_id ),
            ARRAY_A
        );
    }

    /**
     * Returns paginated log rows (for the admin logs page).
     *
     * @param int    $per_page
     * @param int    $page      1-based.
     * @param string $search    Optional search term (matched against event/response).
     * @return array { rows, total }
     */
    public static function get_logs( $per_page = 50, $page = 1, $search = '' ) {
        global $wpdb;
        $table    = $wpdb->prefix . ORCHASYNC_LOG_TABLE;
        // Cast to int — these are interpolated into the LIMIT/OFFSET clause.
        $per_page = max( 1, (int) $per_page );
        $page     = max( 1, (int) $page );
        $offset   = ( $page - 1 ) * $per_page;
        if ( $search ) {
            $like  = '%' . $wpdb->esc_like( $search ) . '%';
            $rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE event LIKE %s OR response LIKE %s OR order_id = %d ORDER BY created_at DESC LIMIT %d OFFSET %d', $table, $like, $like, (int) $search, $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table
            $total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event LIKE %s OR response LIKE %s OR order_id = %d', $table, $like, $like, (int) $search ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        } else {
            $rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC LIMIT %d OFFSET %d', $table, $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- no user input
        }

        return compact( 'rows', 'total' );
    }

    // ── Cleanup ───────────────────────────────────────────────────────────────

    public static function cleanup_old_logs() {
        $days = (int) OrchaSync_Settings::get_option( 'log_retention_days', 30 );
        if ( $days <= 0 ) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . ORCHASYNC_LOG_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own log table
        $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)',
                $table,
                $days
            )
        );
    }
}
