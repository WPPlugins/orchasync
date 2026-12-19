<?php
/**
 * OrchaSync → Events: every event the plugin can send, when it is sent,
 * what it contains, and whether it is on. Read-only; events are turned on
 * in OrchaSync → Settings.
 */

defined( 'ABSPATH' ) || exit;

class OrchaSync_Events_Page {

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'register_menu' ], 20 );
    }

    public static function register_menu() {
        add_submenu_page(
            'orchasync-settings',
            __( 'OrchaSync Events', 'orchasync' ),
            __( 'Events', 'orchasync' ),
            OrchaSync_Settings::capability(),
            'orchasync-events',
            [ __CLASS__, 'render' ]
        );
    }

    /**
     * When each event is sent and its main fields. Every event also has
     * event_type, source, site and sent_at.
     *
     * @return array<string, array{when: string, fields: string[]}>
     */
    public static function reference() {
        $media   = [ 'id', 'url', 'file_name', 'file', 'year', 'month', 'mime_type', 'filesize', 'width', 'height', 'title', 'alt', 'caption', 'sizes.*', 'parent_id' ];
        $post    = [ 'id', 'post_type', 'status', 'title', 'slug', 'url', 'content', 'excerpt', 'author.name', 'featured_image', 'terms.*', 'date', 'modified' ];
        $user    = [ 'id', 'login', 'email', 'first_name', 'last_name', 'display_name', 'roles', 'registered' ];
        $order   = [ 'order_event', 'order_id', 'order_number', 'status', 'status_change.*', 'currency', 'total', 'customer_email', 'billing.*', 'shipping.*', 'line_items[] (sku, quantity, total)', 'payment_method', 'custom_fields.*' ];
        $product = [ 'id', 'type', 'status', 'name', 'sku', 'price', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'images[] (url, alt)', 'categories[]', 'tags', 'attributes[]', 'variations[] (sku, price, stock, attributes, image)', 'price_min', 'price_max', 'total_stock', 'weight', 'dimensions.*' ];

        return [
            'media.added'           => [ 'when' => __( 'A file or image is uploaded to the media library.', 'orchasync' ), 'fields' => $media ],
            'media.updated'         => [ 'when' => __( 'A media file\'s title, alt text, caption or description is changed.', 'orchasync' ), 'fields' => $media ],
            'media.deleted'         => [ 'when' => __( 'A media file is deleted permanently.', 'orchasync' ), 'fields' => $media ],
            'user.registered'       => [ 'when' => __( 'Someone registers, or an admin adds a user.', 'orchasync' ), 'fields' => $user ],
            'user.updated'          => [ 'when' => __( 'A user\'s profile is saved.', 'orchasync' ), 'fields' => $user ],
            'user.deleted'          => [ 'when' => __( 'A user is deleted.', 'orchasync' ), 'fields' => $user ],
            'order.created'         => [ 'when' => __( 'An order is paid, or placed already paid (admin, REST, POS).', 'orchasync' ), 'fields' => $order ],
            'order.status_changed'  => [ 'when' => __( 'An order\'s status changes, e.g. processing → completed.', 'orchasync' ), 'fields' => $order ],
            'order.updated'         => [ 'when' => __( 'Anything else sent with the order changes (address, items, notes…).', 'orchasync' ), 'fields' => $order ],
            'product.created'       => [ 'when' => __( 'A new product is saved (simple or variable, after its variations).', 'orchasync' ), 'fields' => $product ],
            'product.updated'       => [ 'when' => __( 'A product or any of its variations is saved, including price and stock changes.', 'orchasync' ), 'fields' => $product ],
            'product.deleted'       => [ 'when' => __( 'A product is trashed or deleted.', 'orchasync' ), 'fields' => [ 'id', 'type', 'name', 'sku', 'skus[] (product and variation SKUs)', 'permanent' ] ],
            'product.stock_changed' => [ 'when' => __( 'A product\'s or variation\'s stock quantity changes (sales, refunds, edits).', 'orchasync' ), 'fields' => [ 'product_id', 'parent_id', 'sku', 'stock_quantity', 'stock_status' ] ],
        ];
    }

    /** When and what for events whose names depend on the site: {post_type}.*, {form_plugin}.submitted. */
    private static function describe( array $g, $event ) {
        $post = [ 'id', 'post_type', 'status', 'title', 'slug', 'url', 'content', 'excerpt', 'author.name', 'featured_image', 'terms.*', 'meta.* (custom fields)', 'acf.* (ACF fields)', 'parent_id', 'date', 'modified' ];
        if ( $g['kind'] === 'post' ) {
            $verb = substr( $event, strrpos( $event, '.' ) + 1 );
            $when = [
                /* translators: %s: post type name, e.g. Pages */
                'published' => __( '%s: an item goes live.', 'orchasync' ),
                /* translators: %s: post type name */
                'updated'   => __( '%s: a published item is saved again.', 'orchasync' ),
                /* translators: %s: post type name */
                'deleted'   => __( '%s: a published item is unpublished, trashed or deleted.', 'orchasync' ),
            ];
            return [ 'when' => sprintf( $when[ $verb ] ?? '%s', $g['label'] ), 'fields' => $post ];
        }
        if ( $g['kind'] === 'form' ) {
            return [
                /* translators: %s: form plugin name */
                'when'   => sprintf( __( 'A %s form is sent (optionally only chosen form IDs).', 'orchasync' ), $g['label'] ),
                'fields' => [ 'form_plugin', 'form_id', 'form_title', 'fields.* (each field the visitor filled in)', 'page_url', 'id', 'submitted_at' ],
            ];
        }
        return [ 'when' => '', 'fields' => [] ];
    }

    public static function render() {
        if ( ! current_user_can( OrchaSync_Settings::capability() ) ) {
            wp_die( esc_html__( 'Permission denied.', 'orchasync' ) );
        }
        $ref      = self::reference();
        $settings = admin_url( 'admin.php?page=orchasync-settings' );
        $woo      = OrchaSync_Settings::has_woocommerce();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Events OrchaSync can receive from this site', 'orchasync' ); ?></h1>
            <p class="orchasync-muted" style="max-width:900px">
                <?php esc_html_e( 'Each event reaches your OrchaSync listener with its name in event_type, plus source, site and sent_at. In OrchaSync, a workflow runs on an event name, and "Run only when" can narrow it further (e.g. post_type is event, order_event is order.updated, type is variable).', 'orchasync' ); ?>
                <a href="<?php echo esc_url( $settings ); ?>"><?php esc_html_e( 'Turn events on or off in Settings →', 'orchasync' ); ?></a>
            </p>

            <table class="orchasync-ref">
                <thead><tr>
                    <th style="width:170px"><?php esc_html_e( 'Event', 'orchasync' ); ?></th>
                    <th style="width:70px"><?php esc_html_e( 'Status', 'orchasync' ); ?></th>
                    <th style="width:280px"><?php esc_html_e( 'Sent when', 'orchasync' ); ?></th>
                    <th><?php esc_html_e( 'Main fields', 'orchasync' ); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ( OrchaSync_Settings::event_groups() as $group ) : ?>
                    <tr><th colspan="4" style="background:#fafafa"><?php echo esc_html( $group['label'] ); ?><?php if ( $group['woo'] ) : ?> <span class="orchasync-muted" style="font-weight:normal">(WooCommerce)</span><?php endif; ?></th></tr>
                    <?php foreach ( array_keys( $group['events'] ) as $event ) :
                        $info = $ref[ $event ] ?? self::describe( $group, $event );
                        if ( $group['woo'] && ! $woo ) {
                            $status = '<span class="orchasync-off">' . esc_html__( 'Needs WooCommerce', 'orchasync' ) . '</span>';
                        } elseif ( OrchaSync_Settings::event_enabled( $event ) ) {
                            $status = '<span class="orchasync-on">' . esc_html__( 'On', 'orchasync' ) . '</span>';
                        } else {
                            $status = '<span class="orchasync-off">' . esc_html__( 'Off', 'orchasync' ) . '</span>';
                        }
                        ?>
                        <tr>
                            <td><code><?php echo esc_html( $event ); ?></code></td>
                            <td><?php echo wp_kses_post( $status ); ?></td>
                            <td><?php echo esc_html( $info['when'] ); ?></td>
                            <td class="orchasync-fields"><?php foreach ( $info['fields'] as $f ) { echo '<code>' . esc_html( $f ) . '</code>'; } ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2 style="margin-top:28px"><?php esc_html_e( 'Post types on this site', 'orchasync' ); ?></h2>
            <p class="orchasync-muted"><?php esc_html_e( 'Every post type sends its own events, named {post_type}.published, {post_type}.updated and {post_type}.deleted. Custom post types from your theme or other plugins are included, and new ones appear here and in Settings automatically. A developer can rename them with the orchasync_post_event_name filter.', 'orchasync' ); ?></p>
            <p>
                <?php
                $chosen = OrchaSync_WP_Events::post_types();
                foreach ( OrchaSync_WP_Events::available_post_types() as $type => $label ) {
                    printf(
                        '<span class="orchasync-chip" style="cursor:default">%s <code>%s</code> %s</span>',
                        esc_html( $label ),
                        esc_html( $type . '.*' ),
                        in_array( $type, $chosen, true ) ? '<span class="orchasync-on">✓</span>' : ''
                    );
                }
                ?>
            </p>

            <h2 style="margin-top:28px"><?php esc_html_e( 'Send your own events', 'orchasync' ); ?></h2>
            <p class="orchasync-muted"><?php esc_html_e( 'From your theme or a plugin, send any event with one line. It is always sent (no checkbox needed) and shows up in OrchaSync under its name.', 'orchasync' ); ?></p>
            <pre class="orchasync-panel" style="max-width:900px;white-space:pre-wrap">do_action( 'orchasync_send_event', 'booking.created', [
    'id'    => $booking_id,
    'email' => $guest_email,
] );

// Add fields to any event before it is sent:
add_filter( 'orchasync_event_payload', function ( $payload, $event ) {
    return $payload;
}, 10, 2 );</pre>
        </div>
        <?php
    }
}
