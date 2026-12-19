<?php
defined( 'ABSPATH' ) || exit;

class OrchaSync_Logs_Page {

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'register_menu' ] );
    }

    public static function register_menu() {
        add_submenu_page(
            'orchasync-settings',
            __( 'OrchaSync Logs', 'orchasync' ),
            __( 'Logs', 'orchasync' ),
            OrchaSync_Settings::capability(),
            'orchasync-logs',
            [ __CLASS__, 'render' ]
        );
    }

    /** Where a log row's item can be opened: the order, post, media file or user. */
    private static function item_url( $id, $event ) {
        if ( ! $id || preg_match( '/(deleted|form\.)/', $event ) ) {
            return '';
        }
        if ( strpos( $event, 'user.' ) === 0 ) {
            return admin_url( 'user-edit.php?user_id=' . $id );
        }
        if ( strpos( $event, 'stock' ) !== false && function_exists( 'wc_get_product' ) ) {
            $product = wc_get_product( $id );
            $id      = $product && $product->get_parent_id() ? $product->get_parent_id() : $id;
        }
        if ( strpos( $event, 'order' ) !== false && function_exists( 'wc_get_order' ) ) {
            $order = wc_get_order( $id );
            return $order ? $order->get_edit_order_url() : '';
        }
        return admin_url( 'post.php?post=' . $id . '&action=edit' );
    }

    public static function render() {
        if ( ! current_user_can( OrchaSync_Settings::capability() ) ) {
            wp_die( esc_html__( 'Permission denied.', 'orchasync' ) );
        }

        if ( isset( $_POST['orchasync_delete_logs'] ) && check_admin_referer( 'orchasync_bulk_logs' ) ) {
            self::handle_bulk_delete();
        }

        $per_page = 30;
        $page     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
        $search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';

        $data  = OrchaSync_API::get_logs( $per_page, $page, $search );
        $rows  = $data['rows'];
        $total = $data['total'];
        $pages = ceil( $total / $per_page );
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline"><?php esc_html_e( 'OrchaSync Logs', 'orchasync' ); ?></h1>
            <hr class="wp-header-end">

            <form method="get">
                <input type="hidden" name="page" value="orchasync-logs">
                <p class="search-box">
                    <label for="orchasync-search"><?php esc_html_e( 'Search:', 'orchasync' ); ?></label>
                    <input type="search" id="orchasync-search" name="s" value="<?php echo esc_attr( $search ); ?>">
                    <?php submit_button( __( 'Search', 'orchasync' ), 'button', '', false ); ?>
                </p>
            </form>

            <form method="post">
                <?php wp_nonce_field( 'orchasync_bulk_logs' ); ?>
                <div class="tablenav top">
                    <div class="alignleft actions">
                        <?php submit_button( __( 'Delete All Logs', 'orchasync' ), 'button orchasync-danger', 'orchasync_delete_logs', false,
                            [ 'data-orchasync-confirm' => __( 'Delete all API logs? This cannot be undone.', 'orchasync' ) ]
                        ); ?>
                    </div>
                    <div class="tablenav-pages">
                        <span class="displaying-num">
                            <?php echo esc_html( sprintf( /* translators: %s: value */ _n( '%s item', '%s items', $total, 'orchasync' ), number_format_i18n( $total ) ) ); ?>
                        </span>
                        <?php if ( $pages > 1 ) : ?>
                            <?php echo wp_kses_post( (string) paginate_links( [
                                'base'      => add_query_arg( 'paged', '%#%' ),
                                'format'    => '',
                                'prev_text' => '&laquo;',
                                'next_text' => '&raquo;',
                                'total'     => $pages,
                                'current'   => $page,
                            ] ) ); ?>
                        <?php endif; ?>
                    </div>
                </div>

                <table class="wp-list-table widefat fixed striped orchasync-logs-table">
                    <thead>
                        <tr>
                            <th style="width:55px"><?php esc_html_e( 'ID', 'orchasync' ); ?></th>
                            <th style="width:70px"><?php esc_html_e( 'Item', 'orchasync' ); ?></th>
                            <th style="width:160px"><?php esc_html_e( 'Event', 'orchasync' ); ?></th>
                            <th style="width:55px"><?php esc_html_e( 'HTTP', 'orchasync' ); ?></th>
                            <th><?php esc_html_e( 'Endpoint', 'orchasync' ); ?></th>
                            <th style="width:150px"><?php esc_html_e( 'Date', 'orchasync' ); ?></th>
                            <th style="width:70px"><?php esc_html_e( 'Actions', 'orchasync' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ( empty( $rows ) ) : ?>
                            <tr><td colspan="7"><?php esc_html_e( 'No logs found.', 'orchasync' ); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ( $rows as $log ) :
                                $is_ok    = (int) $log['http_status'] >= 200 && (int) $log['http_status'] < 300;
                                $edit_url = self::item_url( (int) $log['order_id'], (string) $log['event'] );
                                // Encode request/response safely for JS — store in hidden spans, not data attributes
                                $req_json = wp_json_encode( json_decode( $log['request'], true ) );
                                $res_json = wp_json_encode( json_decode( $log['response'], true ) );
                            ?>
                                <tr>
                                    <td><?php echo esc_html( $log['id'] ); ?></td>
                                    <td>
                                        <?php if ( $edit_url ) : ?>
                                            <a href="<?php echo esc_url( $edit_url ); ?>">#<?php echo esc_html( $log['order_id'] ); ?></a>
                                        <?php else : ?>—<?php endif; ?>
                                    </td>
                                    <td><code style="font-size:11px;"><?php echo esc_html( $log['event'] ); ?></code></td>
                                    <td>
                                        <span class="orchasync-badge <?php echo $is_ok ? 'orchasync-badge-ok' : 'orchasync-badge-err'; ?>">
                                            <?php echo esc_html( $log['http_status'] ?: '—' ); ?>
                                        </span>
                                    </td>
                                    <td class="orchasync-endpoint" style="word-break:break-all;font-size:11px;"><?php echo esc_html( $log['endpoint'] ); ?></td>
                                    <td style="font-size:12px;"><?php echo esc_html( $log['created_at'] ); ?></td>
                                    <td>
                                        <button type="button"
                                                class="button button-small orchasync-view-log"
                                                data-log-id="<?php echo esc_attr( $log['id'] ); ?>"
                                                data-request="<?php echo esc_attr( (string) $req_json ); ?>"
                                                data-response="<?php echo esc_attr( (string) $res_json ); ?>">
                                            <?php esc_html_e( 'View', 'orchasync' ); ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </form>
        </div>


        <div id="orchasync-log-modal-backdrop"></div>
        <div id="orchasync-log-modal" role="dialog" aria-modal="true">
            <div class="orchasync-modal-header">
                <h2><?php esc_html_e( 'Log Detail', 'orchasync' ); ?> <span id="orchasync-modal-log-id" style="color:#888;font-weight:400;font-size:13px;"></span></h2>
                <button type="button" class="orchasync-modal-close-btn" id="orchasync-modal-close">&times;</button>
            </div>
            <div class="orchasync-modal-body">
                <div class="orchasync-modal-pane">
                    <div class="orchasync-modal-pane-header"><?php esc_html_e( 'Request', 'orchasync' ); ?></div>
                    <pre id="orchasync-modal-request"></pre>
                </div>
                <div class="orchasync-modal-pane">
                    <div class="orchasync-modal-pane-header"><?php esc_html_e( 'Response', 'orchasync' ); ?></div>
                    <pre id="orchasync-modal-response"></pre>
                </div>
            </div>
        </div>

        <?php
    }

    private static function handle_bulk_delete() {
        global $wpdb;
        $table = $wpdb->prefix . ORCHASYNC_LOG_TABLE;
        $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own log table
        echo '<div class="notice notice-success"><p>' . esc_html__( 'All logs have been deleted.', 'orchasync' ) . '</p></div>';
    }
}
