<?php
/**
 * Plugin Name:       OrchaSync
 * Plugin URI:        https://orchasync.com/integrations
 * Description:       Sync, migrate and automate data and files between WordPress, WooCommerce and any app, database, ERP, CRM or cloud storage through OrchaSync, without code. Includes media offload to S3 and R2.
 * Version:           3.0.0
 * Author:            OrchaSync
 * Author URI:        https://orchasync.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orchasync
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 6.0
 * WC tested up to:   11.3
 */

defined( 'ABSPATH' ) || exit;

// --- Constants ----------------------------------------------------------------
define( 'ORCHASYNC_VERSION',     '3.0.0' );
define( 'ORCHASYNC_PLUGIN_FILE', __FILE__ );
define( 'ORCHASYNC_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'ORCHASYNC_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'ORCHASYNC_LOG_TABLE',   'orchasync_api_logs' );

// --- Load all classes ---------------------------------------------------------
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-signature.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-install.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-settings.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-api.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-failure-alerts.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-wp-events.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-events-page.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-order-sync.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-stock-sync.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-product-sync.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-webhook-receiver.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-cloud-media.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-internal-id-meta.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-admin-order-meta.php';
require_once ORCHASYNC_PLUGIN_DIR . 'includes/class-orchasync-logs-page.php';

// --- Activation / Deactivation ------------------------------------------------
register_activation_hook( __FILE__, function () {
    OrchaSync_Install::activate();
} );

register_deactivation_hook( __FILE__, function () {
    OrchaSync_Install::deactivate();
} );

// --- Declare HPOS (High-Performance Order Storage) compatibility ---------------
// The plugin uses the CRUD order API throughout, so it is HPOS-safe. Declaring it
// stops WooCommerce from flagging the plugin as incompatible on HPOS stores.
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

// --- Shared admin styling and scripts (OrchaSync branding) ---------------------
add_action( 'admin_enqueue_scripts', function ( $hook ) {
    // The plugin's own pages, product/order edit screens, and user profile.
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $own    = $screen && false !== strpos( (string) $screen->id, 'orchasync-' );
    $load   = $own || ( $screen && in_array( $screen->id, [ 'product', 'shop_order', 'woocommerce_page_wc-orders', 'profile', 'user-edit' ], true ) );
    if ( $load ) {
        wp_enqueue_style( 'orchasync-admin', ORCHASYNC_PLUGIN_URL . 'assets/css/admin.css', [], ORCHASYNC_VERSION );
    }
    if ( $own ) {
        wp_enqueue_script( 'orchasync-pages', ORCHASYNC_PLUGIN_URL . 'assets/js/pages.js', [ 'jquery' ], ORCHASYNC_VERSION, true );
        wp_localize_script( 'orchasync-pages', 'orchasyncPages', [ 'copied' => __( 'Copied', 'orchasync' ) ] );
    }
} );

// --- Boot ---------------------------------------------------------------------
add_action( 'plugins_loaded', function () {
    // The same plugin under its earlier folder name is still active: run only one.
    if ( defined( 'WCN_VERSION' ) ) {
        add_action( 'admin_notices', function () {
            if ( ! current_user_can( 'activate_plugins' ) ) {
                return;
            }
            echo '<div class="notice notice-warning"><p>' . esc_html__( 'OrchaSync: an older copy of this plugin ("OrchaSync for WordPress") is still active. Deactivate it on the Plugins screen, then deactivate and activate OrchaSync once to carry its settings over.', 'orchasync' ) . '</p></div>';
        } );
        return;
    }

    // Works on any WordPress site.
    OrchaSync_Install::init();
    OrchaSync_Settings::init();
    OrchaSync_API::init();
    OrchaSync_Failure_Alerts::init();
    // At init (after post types are registered): which events are on depends
    // on them, and their labels are translated.
    add_action( 'init', [ 'OrchaSync_WP_Events', 'init' ], 20 );
    OrchaSync_Events_Page::init();
    OrchaSync_Logs_Page::init();
    OrchaSync_Cloud_Media::init();

    // Orders, stock, the results webhook and external ID fields need WooCommerce.
    if ( class_exists( 'WooCommerce' ) ) {
        OrchaSync_Order_Sync::init();
        OrchaSync_Stock_Sync::init();
        OrchaSync_Product_Sync::init();
        OrchaSync_Webhook_Receiver::init();
        OrchaSync_Internal_Id_Meta::init();
        OrchaSync_Admin_Order_Meta::init();
    }
} );

// Settings link on the Plugins screen.
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
    array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=orchasync-settings' ) ) . '">' . esc_html__( 'Settings', 'orchasync' ) . '</a>' );
    return $links;
} );
