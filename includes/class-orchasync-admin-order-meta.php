<?php
defined( 'ABSPATH' ) || exit;

/**
 * Adds a meta box to the WooCommerce order detail page showing:
 *  • The record OrchaSync created for this order in the connected system
 *  • Full request/response log for that specific order
 */
class OrchaSync_Admin_Order_Meta {

    public static function init() {
        // WooCommerce ≥ 7.1 uses a custom post type; legacy uses 'shop_order'.
        add_action( 'add_meta_boxes', [ __CLASS__, 'register_meta_box' ] );

        // HPOS (High-Performance Order Storage) compatibility.
        add_action( 'woocommerce_shop_order_list_table_extra_tablenav', '__return_false' );

        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
        add_action( 'wp_ajax_orchasync_resync_order',       [ __CLASS__, 'ajax_resync_order' ] );
        add_action( 'wp_ajax_orchasync_force_sync_order',  [ __CLASS__, 'ajax_force_sync_order' ] );
    }

    public static function register_meta_box() {
        $screens = [ 'shop_order', 'woocommerce_page_wc-orders' ];
        foreach ( $screens as $screen ) {
            add_meta_box(
                'orchasync_order_record',
                __( 'OrchaSync', 'orchasync' ),
                [ __CLASS__, 'render_meta_box' ],
                $screen,
                'normal',
                'high'
            );
        }
    }

    public static function enqueue_assets( $hook ) {
        // Only on the order edit screens (classic and HPOS), not every editor.
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || ! in_array( $screen->id, [ 'shop_order', 'woocommerce_page_wc-orders' ], true ) ) {
            return;
        }
        wp_enqueue_style(
            'orchasync-admin',
            ORCHASYNC_PLUGIN_URL . 'assets/css/admin.css',
            [],
            ORCHASYNC_VERSION
        );
        wp_enqueue_script(
            'orchasync-admin',
            ORCHASYNC_PLUGIN_URL . 'assets/js/admin.js',
            [ 'jquery' ],
            ORCHASYNC_VERSION,
            true
        );
        wp_localize_script( 'orchasync-admin', 'orchasyncAdmin', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'orchasync_resync_order' ),
            'nonceForceSyncOrder' => wp_create_nonce( 'orchasync_force_sync_order' ),
            'i18n'    => [
                'resyncing'    => __( 'Resyncing…', 'orchasync' ),
                'resync'       => __( 'Re-sync to OrchaSync', 'orchasync' ),
                'forcing'      => __( 'Forcing sync…', 'orchasync' ),
                'force'        => __( 'Force Sync', 'orchasync' ),
                'success'      => __( 'Sent to OrchaSync.', 'orchasync' ),
                'error'        => __( 'Sync failed. See logs for details.', 'orchasync' ),
            ],
        ] );
    }

    // ── Meta box renderer ─────────────────────────────────────────────────────

    public static function render_meta_box( $post_or_order ) {
        // Support both post object (legacy) and WC_Order (HPOS).
        if ( $post_or_order instanceof WP_Post ) {
            $order_id = $post_or_order->ID;
            $order    = wc_get_order( $order_id );
        } else {
            $order    = $post_or_order;
            $order_id = $order->get_id();
        }

        if ( ! $order ) {
            echo '<p>' . esc_html__( 'Order not found.', 'orchasync' ) . '</p>';
            return;
        }

        $record      = OrchaSync_Order_Sync::linked_record( $order );
        $so_number   = $record['number'];
        $so_url      = $record['url'];
        $record_id       = $order->get_meta( '_orchasync_record_id' );
        $record_loc      = $order->get_meta( '_orchasync_record_location' );
        $display_url = $so_url ?: $record_loc;
        $system      = OrchaSync_Order_Sync::system_label( $order );
        $logs        = OrchaSync_API::get_logs_for_order( $order_id );
        $sync_on     = OrchaSync_Settings::is_order_sync_enabled();
        $linked      = $so_number || $record_id || $display_url;

        $ok_count  = 0;
        foreach ( $logs as $log ) {
            if ( self::is_ok( $log ) ) {
                $ok_count++;
            }
        }
        $last      = $logs ? $logs[0] : null;
        $shown     = array_slice( $logs, 0, 10 );
        ?>
        <div class="orchasync-meta-box" data-order-id="<?php echo esc_attr( $order_id ); ?>">

            <div class="orchasync-ob-head">
                <div class="orchasync-ob-record">
                    <div class="orchasync-ob-label"><?php
                        /* translators: %s: name of the connected system */
                        echo esc_html( sprintf( __( 'Linked record in %s', 'orchasync' ), $system ) );
                    ?></div>
                    <?php if ( $linked ) : ?>
                        <div class="orchasync-ob-record-line">
                            <span class="orchasync-pill orchasync-pill-ok"><?php esc_html_e( 'Synced', 'orchasync' ); ?></span>
                            <?php if ( $so_number ) : ?><strong class="orchasync-ob-number"><?php echo esc_html( $so_number ); ?></strong><?php endif; ?>
                            <?php if ( $record_id ) : ?><span class="orchasync-muted"><?php esc_html_e( 'ID', 'orchasync' ); ?> <?php echo esc_html( $record_id ); ?></span><?php endif; ?>
                            <?php if ( $display_url ) : ?>
                                <a class="orchasync-ob-open" href="<?php echo esc_url( $display_url ); ?>" target="_blank" rel="noopener"><?php
                                    echo esc_html( sprintf( /* translators: %s: value */ __( 'Open in %s', 'orchasync' ), $system ) );
                                ?> &rarr;</a>
                            <?php endif; ?>
                        </div>
                    <?php else : ?>
                        <div class="orchasync-ob-record-line">
                            <span class="orchasync-pill orchasync-pill-wait"><?php esc_html_e( 'Not synced yet', 'orchasync' ); ?></span>
                            <span class="orchasync-muted"><?php esc_html_e( 'The linked record shows here once OrchaSync delivers this order.', 'orchasync' ); ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="orchasync-ob-actions">
                    <?php if ( $sync_on ) : ?>
                        <button type="button" class="button orchasync-resync-btn" data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                title="<?php esc_attr_e( 'Send this order to OrchaSync again if it changed', 'orchasync' ); ?>">
                            <?php esc_html_e( 'Re-sync to OrchaSync', 'orchasync' ); ?>
                        </button>
                        <button type="button" class="button orchasync-btn-primary orchasync-force-sync-btn" data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                title="<?php esc_attr_e( 'Send this order to OrchaSync even if nothing changed', 'orchasync' ); ?>">
                            <?php esc_html_e( 'Force Sync', 'orchasync' ); ?>
                        </button>
                    <?php else : ?>
                        <span class="orchasync-pill orchasync-pill-off"><?php esc_html_e( 'Order sync is off', 'orchasync' ); ?></span>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=orchasync-settings' ) ); ?>"><?php esc_html_e( 'Turn on in settings', 'orchasync' ); ?></a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="orchasync-tiles">
                <div class="orchasync-tile">
                    <span class="orchasync-tile-label"><?php esc_html_e( 'Requests', 'orchasync' ); ?></span>
                    <span class="orchasync-tile-value"><?php echo esc_html( count( $logs ) ); ?></span>
                </div>
                <div class="orchasync-tile">
                    <span class="orchasync-tile-label"><?php esc_html_e( 'Accepted', 'orchasync' ); ?></span>
                    <span class="orchasync-tile-value orchasync-ok-text"><?php echo esc_html( $ok_count ); ?></span>
                </div>
                <div class="orchasync-tile">
                    <span class="orchasync-tile-label"><?php esc_html_e( 'Failed', 'orchasync' ); ?></span>
                    <span class="orchasync-tile-value <?php echo ( count( $logs ) - $ok_count ) ? 'orchasync-err-text' : ''; ?>"><?php echo esc_html( count( $logs ) - $ok_count ); ?></span>
                </div>
                <div class="orchasync-tile">
                    <span class="orchasync-tile-label"><?php esc_html_e( 'Last sent', 'orchasync' ); ?></span>
                    <span class="orchasync-tile-value orchasync-tile-small"><?php echo $last ? esc_html( self::when( $last['created_at'] ) ) : '—'; ?></span>
                </div>
            </div>

            <div class="orchasync-log-title">
                <?php esc_html_e( 'Activity', 'orchasync' ); ?>
                <?php if ( count( $logs ) > count( $shown ) ) : ?>
                    <span class="orchasync-muted">· <?php echo esc_html( sprintf( /* translators: %1$d: number, %2$d: number */ __( 'latest %1$d of %2$d', 'orchasync' ), count( $shown ), count( $logs ) ) ); ?></span>
                <?php endif; ?>
                <a class="orchasync-log-all" href="<?php echo esc_url( admin_url( 'admin.php?page=orchasync-logs&s=' . rawurlencode( (string) $order_id ) ) ); ?>"><?php esc_html_e( 'All logs', 'orchasync' ); ?> &rarr;</a>
            </div>

            <?php if ( empty( $logs ) ) : ?>
                <div class="orchasync-empty"><?php esc_html_e( 'Nothing sent to OrchaSync for this order yet.', 'orchasync' ); ?></div>
            <?php else : ?>
                <div class="orchasync-steps">
                <?php foreach ( $shown as $i => $log ) :
                    $ok       = self::is_ok( $log );
                    $summary  = self::summary( $log );
                    $request  = self::pretty_json( $log['request'] );
                    $response = self::pretty_json( $log['response'] );
                    ?>
                    <details class="orchasync-step <?php echo $ok ? 'is-ok' : 'is-err'; ?>" <?php echo 0 === $i ? 'open' : ''; ?>>
                        <summary>
                            <span class="orchasync-step-icon" aria-hidden="true"><?php echo $ok ? '&#10003;' : '&#10005;'; ?></span>
                            <span class="orchasync-step-main">
                                <span class="orchasync-step-name"><?php echo esc_html( self::event_label( $log['event'] ) ); ?></span>
                                <span class="orchasync-step-time" title="<?php echo esc_attr( $log['created_at'] ); ?>"><?php echo esc_html( self::when( $log['created_at'] ) ); ?></span>
                            </span>
                            <?php if ( $summary ) : ?><span class="orchasync-step-summary"><?php echo esc_html( $summary ); ?></span><?php endif; ?>
                            <span class="orchasync-pill <?php echo $ok ? 'orchasync-pill-ok' : 'orchasync-pill-err'; ?>">HTTP <?php echo esc_html( $log['http_status'] ?: '—' ); ?></span>
                            <span class="orchasync-step-chevron" aria-hidden="true"></span>
                        </summary>
                        <div class="orchasync-step-body">
                            <?php if ( ! $ok ) : ?>
                                <div class="orchasync-step-error">
                                    <strong><?php esc_html_e( 'Error', 'orchasync' ); ?></strong>
                                    <div><?php echo esc_html( $summary ?: __( 'OrchaSync did not accept this request.', 'orchasync' ) ); ?></div>
                                </div>
                            <?php endif; ?>
                            <div class="orchasync-step-endpoint"><span><?php esc_html_e( 'Sent to', 'orchasync' ); ?></span><code><?php echo esc_html( $log['endpoint'] ); ?></code></div>
                            <div class="orchasync-code-grid">
                                <div>
                                    <div class="orchasync-code-label">&#8595; <?php esc_html_e( 'Request', 'orchasync' ); ?></div>
                                    <pre class="orchasync-code"><?php echo $request === '' ? '—' : wp_kses( self::highlight( $request ), self::HIGHLIGHT_TAGS ); ?></pre>
                                </div>
                                <div>
                                    <div class="orchasync-code-label">&#8593; <?php esc_html_e( 'Response', 'orchasync' ); ?></div>
                                    <pre class="orchasync-code"><?php echo $response === '' ? '—' : wp_kses( self::highlight( $response ), self::HIGHLIGHT_TAGS ); ?></pre>
                                </div>
                            </div>
                        </div>
                    </details>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    // ── Panel helpers ─────────────────────────────────────────────────────────

    private static function is_ok( array $log ) {
        $code = (int) $log['http_status'];
        return $code >= 200 && $code < 300;
    }

    /** "order_manual_resync" → "Manual re-sync". */
    private static function event_label( $event ) {
        $labels = [
            'order_created'       => __( 'Order created', 'orchasync' ),
            'order_updated'       => __( 'Order updated', 'orchasync' ),
            'order_manual_resync' => __( 'Manual re-sync', 'orchasync' ),
            'order_force_sync'    => __( 'Force sync', 'orchasync' ),
            'webhook_received'    => __( 'Result from OrchaSync', 'orchasync' ),
            'test_connection'     => __( 'Connection test', 'orchasync' ),
        ];
        return $labels[ $event ] ?? ucfirst( str_replace( '_', ' ', (string) $event ) );
    }

    /** One line from the response: what OrchaSync did, or why it refused. */
    private static function summary( array $log ) {
        $body = json_decode( (string) $log['response'], true );
        if ( ! is_array( $body ) ) {
            $text = trim( wp_strip_all_tags( (string) $log['response'] ) );
            return $text === '' ? '' : mb_strimwidth( $text, 0, 140, '…' );
        }
        if ( self::is_ok( $log ) && ! empty( $body['workflow'] ) ) {
            /* translators: %s: workflow name */
            return sprintf( __( 'Started “%s” in OrchaSync', 'orchasync' ), $body['workflow'] );
        }
        foreach ( [ 'message', 'error', 'reason' ] as $key ) {
            if ( ! empty( $body[ $key ] ) && is_string( $body[ $key ] ) ) {
                return mb_strimwidth( $body[ $key ], 0, 140, '…' );
            }
        }
        return '';
    }

    /** "2 min ago" for today, otherwise the site's date and time format. */
    private static function when( $mysql ) {
        $ts = strtotime( (string) $mysql );
        if ( ! $ts ) {
            return (string) $mysql;
        }
        $now = current_time( 'timestamp' );
        if ( $now - $ts < DAY_IN_SECONDS && $now >= $ts ) {
            /* translators: %s: human time difference */
            return sprintf( __( '%s ago', 'orchasync' ), human_time_diff( $ts, $now ) );
        }
        return date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
    }

    /** Escaped JSON with keys, strings, numbers and literals wrapped for colour. */
    /** The only markup highlight() adds. */
    const HIGHLIGHT_TAGS = [ 'span' => [ 'class' => true ] ];

    private static function highlight( $json ) {
        $html = esc_html( $json );
        return preg_replace_callback(
            '/(&quot;(?:[^&]|&(?!quot;))*?&quot;)(\s*:)?|\b(true|false|null)\b|(-?\b\d+(?:\.\d+)?\b)/',
            function ( $m ) {
                if ( $m[1] !== '' ) {
                    $cls = ! empty( $m[2] ) ? 'k' : 's';
                    return '<span class="orchasync-j' . $cls . '">' . $m[1] . '</span>' . ( $m[2] ?? '' );
                }
                if ( ! empty( $m[3] ) ) {
                    return '<span class="orchasync-jl">' . $m[3] . '</span>';
                }
                return '<span class="orchasync-jn">' . $m[4] . '</span>';
            },
            $html
        );
    }

    /** The panel's HTML, for refreshing it after a re-sync without reloading the page. */
    public static function panel_html( $order ) {
        ob_start();
        try {
            self::render_meta_box( $order );
        } finally {
            $html = (string) ob_get_clean(); // closed even if rendering fails
        }
        return $html;
    }

    // ── AJAX: re-sync ─────────────────────────────────────────────────────────

    public static function ajax_resync_order() {
        check_ajax_referer( 'orchasync_resync_order', 'nonce' );

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'orchasync' ) ] );
        }

        $order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
        $order    = $order_id ? wc_get_order( $order_id ) : null;

        if ( ! $order ) {
            wp_send_json_error( [ 'message' => __( 'Order not found.', 'orchasync' ) ] );
        }

        $payload  = OrchaSync_Order_Sync::build_payload( $order );
        $response = OrchaSync_API::send_order( $order_id, $payload, 'order_manual_resync' );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( [ 'message' => $response->get_error_message(), 'html' => self::panel_html( wc_get_order( $order_id ) ) ] );
        }

        OrchaSync_Order_Sync::mark_sent( $order );
        OrchaSync_Order_Sync::handle_response( $order, $response );
        wp_send_json_success( [ 'message' => __( 'Sent to OrchaSync.', 'orchasync' ), 'html' => self::panel_html( wc_get_order( $order_id ) ) ] );
    }

    // ── AJAX: force sync (bypasses change detection) ─────────────────────────

    public static function ajax_force_sync_order() {
        check_ajax_referer( 'orchasync_force_sync_order', 'nonce' );

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'orchasync' ) ] );
        }

        $order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
        $order    = $order_id ? wc_get_order( $order_id ) : null;

        if ( ! $order ) {
            wp_send_json_error( [ 'message' => __( 'Order not found.', 'orchasync' ) ] );
        }

        // Clear the snapshot so change detection is bypassed on this save.
        $order->delete_meta_data( OrchaSync_Order_Sync::META_SNAPSHOT );
        $order->save_meta_data();

        $payload  = OrchaSync_Order_Sync::build_payload( $order );
        $response = OrchaSync_API::send_order( $order_id, $payload, 'order_force_sync' );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( [ 'message' => $response->get_error_message(), 'html' => self::panel_html( wc_get_order( $order_id ) ) ] );
        }

        OrchaSync_Order_Sync::mark_sent( $order );
        OrchaSync_Order_Sync::handle_response( $order, $response );
        wp_send_json_success( [ 'message' => __( 'Sent to OrchaSync.', 'orchasync' ), 'html' => self::panel_html( wc_get_order( $order_id ) ) ] );
    }

    // ── Utility ───────────────────────────────────────────────────────────────

    private static function pretty_json( $raw ) {
        $decoded = json_decode( $raw, true );
        if ( JSON_ERROR_NONE === json_last_error() && $decoded !== null ) {
            return json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        }
        return $raw;
    }
}
