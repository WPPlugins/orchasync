<?php
defined( 'ABSPATH' ) || exit;

class OrchaSync_Install {

    /** Names the plugin had before the WordPress.org release; its folder may vary (e.g. a GitHub "-main" zip). */
    const OLD_NAMES = [ 'OrchaSync for WordPress', 'OrchaSync for WooCommerce' ];

    public static function init() {
        if ( ! get_option( 'orchasync_wcn_migrated' ) ) {
            self::migrate_from_wcn();
        }
        self::maybe_generate_token();
        if ( ! get_option( 'orchasync_meta_key_migrated' ) ) {
            self::migrate_meta_key();
        }
    }

    public static function activate() {
        // The same plugin under its earlier name: switch it off so events
        // are not sent twice, then carry its settings and data over.
        if ( ! function_exists( 'get_plugin_data' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach ( (array) get_option( 'active_plugins', [] ) as $plugin ) {
            $file = WP_PLUGIN_DIR . '/' . $plugin;
            if ( plugin_basename( ORCHASYNC_PLUGIN_FILE ) === $plugin || ! is_readable( $file ) ) {
                continue;
            }
            $data = get_plugin_data( $file, false, false );
            if ( in_array( $data['Name'] ?? '', self::OLD_NAMES, true ) ) {
                deactivate_plugins( $plugin );
            }
        }
        self::migrate_from_wcn();
        self::create_tables();
        self::maybe_generate_token();
        self::migrate_meta_key();
        flush_rewrite_rules();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook( 'orchasync_daily_log_cleanup' );
        wp_clear_scheduled_hook( 'orchasync_failure_alert' );
        wp_clear_scheduled_hook( 'orchasync_failure_digest' );
        wp_unschedule_hook( 'orchasync_dispatch_event' );
        foreach ( [ 'orchasync_cloud_offload_one', 'orchasync_cloud_bulk', 'orchasync_cloud_restore', 'orchasync_cloud_free', 'orchasync_cloud_return', 'orchasync_product_job' ] as $hook ) {
            wp_unschedule_hook( $hook );
        }
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( '', [], 'orchasync' );
            as_unschedule_all_actions( '', [], 'orchasync-cloud' );
        }
        flush_rewrite_rules();
    }

    public static function maybe_generate_token() {
        $opts = (array) get_option( OrchaSync_Settings::OPTION_KEY, [] );
        if ( empty( $opts['webhook_token'] ) ) {
            OrchaSync_Settings::generate_webhook_token();
        }
    }

    public static function create_tables() {
        global $wpdb;

        $table           = $wpdb->prefix . ORCHASYNC_LOG_TABLE;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            event VARCHAR(60) NOT NULL DEFAULT '',
            endpoint TEXT NOT NULL,
            request LONGTEXT NOT NULL,
            response LONGTEXT NOT NULL,
            http_status SMALLINT(6) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY order_id (order_id),
            KEY event (event),
            KEY created_at (created_at)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        update_option( 'orchasync_db_version', ORCHASYNC_VERSION );
    }

    /** Settings of the plugin's earlier version ("OrchaSync for WordPress" 2.x), by name. */
    const WCN_OPTIONS = [
        'wcn_settings'          => 'orchasync_settings',
        'wcn_cloud_media'       => 'orchasync_cloud_media',
        'wcn_failure_state'     => 'orchasync_failure_state',
        'wcn_failure_buffer'    => 'orchasync_failure_buffer',
        'wcn_meta_key_migrated' => 'orchasync_meta_key_migrated',
        'wcn_db_version'        => 'orchasync_db_version',
        'wcn_cloud_db_version'  => 'orchasync_cloud_db_version',
    ];

    /** Meta keys of the earlier version on posts, orders, users and terms, by name. */
    const WCN_META = [
        '_wcn_netsuite_so_number'  => '_orchasync_record_number',
        '_wcn_netsuite_so_url'     => '_orchasync_record_url',
        '_wcn_netsuite_location'   => '_orchasync_record_location',
        '_wcn_netsuite_id'         => '_orchasync_record_id',
        '_wcn_external_system'     => '_orchasync_external_system',
        '_wcn_order_snapshot'      => '_orchasync_order_snapshot',
        '_wcn_webhook_received_at' => '_orchasync_webhook_received_at',
        '_wcn_cloud'               => '_orchasync_cloud',
        '_wcn_cloud_status'        => '_orchasync_cloud_status',
        '_wcn_internal_id'         => '_orchasync_internal_id',
        'wcn_internal_id'          => 'orchasync_internal_id',
    ];

    /**
     * One-time move from the plugin's earlier version (wcn_ names) to the
     * orchasync_ names. Only the earlier version's own settings, tables and
     * meta keys are touched, by exact name, and only on a site where that
     * version was installed. Nothing is overwritten: a setting or meta value
     * that already exists under the new name is kept, and its old copy left.
     */
    public static function migrate_from_wcn() {
        global $wpdb;
        if ( get_option( 'orchasync_wcn_migrated' ) ) {
            return;
        }

        $old_tables = [ 'wcn_api_logs' => 'orchasync_api_logs', 'wcn_cloud_files' => 'orchasync_cloud_files' ];
        $had_tables = false;
        foreach ( array_keys( $old_tables ) as $old ) {
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $old ) ) === $wpdb->prefix . $old ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $had_tables = true;
            }
        }
        $had_options = false;
        foreach ( array_keys( self::WCN_OPTIONS ) as $old ) {
            if ( false !== get_option( $old, false ) ) {
                $had_options = true;
            }
        }
        if ( ! $had_options && ! $had_tables ) {
            // A new install: nothing of the earlier version to move.
            update_option( 'orchasync_wcn_migrated', '1', false );
            return;
        }

        // Settings: copied when the new one isn't there yet; the old one is
        // removed only once it has been copied.
        foreach ( self::WCN_OPTIONS as $old => $new ) {
            $value = get_option( $old, null );
            if ( null === $value || false === $value ) {
                continue;
            }
            if ( false === get_option( $new, false ) ) {
                add_option( $new, $value, '', ( 'wcn_settings' === $old ) ? 'yes' : 'no' );
                delete_option( $old );
            }
        }
        // The earlier version's own short-lived caches (wcn_iid_…).
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_wcn_iid_' ) . '%', $wpdb->esc_like( '_transient_timeout_wcn_iid_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        // Tables.
        foreach ( $old_tables as $old => $new ) {
            $old = $wpdb->prefix . $old;
            $new = $wpdb->prefix . $new;
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) ) !== $old ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                continue;
            }
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new ) ) === $new ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new ) ) > 0 ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    continue; // already in use: keep it
                }
                $wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- empty table of this plugin, replaced by its earlier version's
            }
            $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-time rename of the plugin's own tables
        }

        // Meta keys, by exact name; a record that already has the new key keeps it.
        $meta_tables = [ $wpdb->postmeta => 'post_id', $wpdb->usermeta => 'user_id', $wpdb->termmeta => 'term_id' ];
        $hpos        = $wpdb->prefix . 'wc_orders_meta';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos ) ) === $hpos ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $meta_tables[ $hpos ] = 'order_id';
        }
        foreach ( $meta_tables as $t => $id ) {
            foreach ( self::WCN_META as $old => $new ) {
                $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = %s WHERE meta_key = %s AND %i NOT IN ( SELECT owner FROM ( SELECT %i AS owner FROM %i WHERE meta_key = %s ) AS has_new )', $t, $new, $old, $id, $id, $t, $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            }
        }
        wp_cache_flush();

        update_option( 'orchasync_wcn_migrated', 'legacy', false );

        // A move to or from the cloud that was running carries on.
        if ( class_exists( 'OrchaSync_Cloud_Media' ) ) {
            OrchaSync_Cloud_Media::resume_jobs();
        }
    }

    /**
     * One-time migration: copies _orchasync_internal_id (old protected key) to
     * orchasync_internal_id (new public key) for all post types and users.
     */
    public static function migrate_meta_key() {
        global $wpdb;

        $old_key = '_orchasync_internal_id';
        $new_key = 'orchasync_internal_id';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT post_id, meta_value FROM %i WHERE meta_key = %s',
            $wpdb->postmeta,
            $old_key
        ) );
        foreach ( $rows as $row ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration
            $exists = $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE post_id = %d AND meta_key = %s',
                $wpdb->postmeta,
                $row->post_id, $new_key
            ) );
            if ( ! $exists ) {
                update_post_meta( $row->post_id, $new_key, $row->meta_value );
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration
        $users = $wpdb->get_results( $wpdb->prepare(
            'SELECT user_id, meta_value FROM %i WHERE meta_key = %s',
            $wpdb->usermeta,
            $old_key
        ) );
        foreach ( $users as $row ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration
            $exists = $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key = %s',
                $wpdb->usermeta,
                $row->user_id, $new_key
            ) );
            if ( ! $exists ) {
                update_user_meta( $row->user_id, $new_key, $row->meta_value );
            }
        }

        update_option( 'orchasync_meta_key_migrated', '1' );
    }
}
