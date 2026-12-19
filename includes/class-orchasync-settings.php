<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings page.
 */
class OrchaSync_Settings {

    const OPTION_KEY = 'orchasync_settings';

    /** Value-type constants for custom fields */
    const VT_STATIC       = 'static';
    const VT_ORDER_META   = 'order_meta';
    const VT_USER_META    = 'user_meta';

    public static function init() {
        if ( self::has_woocommerce() ) {
            add_filter( 'woocommerce_get_sections_integration', [ __CLASS__, 'add_section' ] );
        }
        add_action( 'admin_menu',  [ __CLASS__, 'register_menu' ] );
        add_action( 'admin_init',  [ __CLASS__, 'register_settings' ] );
    }

    // ── Menu ──────────────────────────────────────────────────────────────────

    public static function register_menu() {
        // Own top-level menu, so the plugin works on any WordPress site.
        add_menu_page(
            __( 'OrchaSync', 'orchasync' ),
            __( 'OrchaSync', 'orchasync' ),
            self::capability(),
            'orchasync-settings',
            [ __CLASS__, 'render_settings_page' ],
            'dashicons-randomize',
            58
        );
        add_submenu_page(
            'orchasync-settings',
            __( 'OrchaSync Settings', 'orchasync' ),
            __( 'Settings', 'orchasync' ),
            self::capability(),
            'orchasync-settings',
            [ __CLASS__, 'render_settings_page' ]
        );
    }

    /** Shop managers on WooCommerce sites; administrators everywhere else. */
    public static function capability() {
        return self::has_woocommerce() ? 'manage_woocommerce' : 'manage_options';
    }

    public static function has_woocommerce() {
        return class_exists( 'WooCommerce' );
    }

    // ── Settings API ──────────────────────────────────────────────────────────

    public static function register_settings() {
        register_setting( 'orchasync_settings_group', self::OPTION_KEY, [ __CLASS__, 'sanitize' ] );

        // API Credentials
        add_settings_section( 'orchasync_credentials', __( 'OrchaSync Connection', 'orchasync' ), '__return_false', 'orchasync-settings' );
        add_settings_field( 'api_endpoint',    __( 'OrchaSync Listener URL', 'orchasync' ),    [ __CLASS__, 'field_text' ],   'orchasync-settings', 'orchasync_credentials', [ 'key' => 'api_endpoint',   'type' => 'url', 'description' => __( 'The webhook URL of your OrchaSync listener (OrchaSync → Listeners).', 'orchasync' ) ] );
        add_settings_field( 'secret_key',      __( 'Listener Token', 'orchasync' ),    [ __CLASS__, 'field_secret' ], 'orchasync-settings', 'orchasync_credentials', [ 'key' => 'secret_key',     'description' => __( 'The listener token from OrchaSync, sent as a Bearer token. Leave blank to keep existing.', 'orchasync' ) ] );
        add_settings_field( 'signing_secret',  __( 'Signing Secret (HMAC)', 'orchasync' ), [ __CLASS__, 'field_secret' ], 'orchasync-settings', 'orchasync_credentials', [ 'key' => 'signing_secret', 'description' => __( 'Optional. Paste the listener webhook secret from OrchaSync. When set, each request is signed (X-FC-Signature, HMAC-SHA256) so OrchaSync can verify it. Leave blank to keep existing.', 'orchasync' ) ] );
        add_settings_field( 'listener_key',    __( 'Listener Field Name', 'orchasync' ), [ __CLASS__, 'field_text' ],   'orchasync-settings', 'orchasync_credentials', [ 'key' => 'listener_key',   'description' => __( 'Static key sent top-level in every payload, e.g. listener_id', 'orchasync' ) ] );
        add_settings_field( 'listener_value',  __( 'Listener Field Value', 'orchasync' ),[ __CLASS__, 'field_text' ],   'orchasync-settings', 'orchasync_credentials', [ 'key' => 'listener_value', 'description' => __( 'Value for the listener field above.', 'orchasync' ) ] );

        // Sync Options
        add_settings_section( 'orchasync_wp_events', __( 'WordPress events', 'orchasync' ), [ __CLASS__, 'wp_events_desc' ], 'orchasync-settings' );
        add_settings_field( 'events_wp', __( 'Send these events', 'orchasync' ), [ __CLASS__, 'field_events_table' ], 'orchasync-settings', 'orchasync_wp_events', [ 'woo' => false ] );

        if ( ! self::has_woocommerce() ) {
            // Orders, stock and custom order fields need WooCommerce.
            self::register_alert_fields();
            add_settings_section( 'orchasync_logging', __( 'Logging', 'orchasync' ), '__return_false', 'orchasync-settings' );
            add_settings_field( 'log_retention_days', __( 'Log Retention (days)', 'orchasync' ), [ __CLASS__, 'field_number' ], 'orchasync-settings', 'orchasync_logging', [ 'key' => 'log_retention_days', 'description' => __( 'Logs older than this many days are deleted automatically. 0 = keep forever.', 'orchasync' ), 'min' => 0, 'max' => 3650 ] );
            return;
        }

        add_settings_section( 'orchasync_sync', __( 'WooCommerce events', 'orchasync' ), [ __CLASS__, 'woo_events_desc' ], 'orchasync-settings' );
        add_settings_field( 'events_woo', __( 'Send these events', 'orchasync' ), [ __CLASS__, 'field_events_table' ], 'orchasync-settings', 'orchasync_sync', [ 'woo' => true ] );

        // Custom Fields
        add_settings_section( 'orchasync_custom_fields', __( 'Custom Fields', 'orchasync' ), [ __CLASS__, 'custom_fields_desc' ], 'orchasync-settings' );
        add_settings_field( 'custom_fields', __( 'Fields', 'orchasync' ), [ __CLASS__, 'field_custom_fields_table' ], 'orchasync-settings', 'orchasync_custom_fields' );

        self::register_alert_fields();

        // Logging
        add_settings_section( 'orchasync_logging', __( 'Logging', 'orchasync' ), '__return_false', 'orchasync-settings' );
        add_settings_field( 'log_retention_days', __( 'Log Retention (days)', 'orchasync' ), [ __CLASS__, 'field_number' ], 'orchasync-settings', 'orchasync_logging', [ 'key' => 'log_retention_days', 'description' => __( 'Logs older than this many days are deleted automatically. 0 = keep forever.', 'orchasync' ), 'min' => 0, 'max' => 3650 ] );
    }

    /** Failure emails (OrchaSync_Failure_Alerts): optional, off by default. */
    private static function register_alert_fields() {
        add_settings_section( 'orchasync_alerts', __( 'Failure emails', 'orchasync' ), [ __CLASS__, 'alerts_desc' ], 'orchasync-settings' );
        add_settings_field( 'alerts_enabled', __( 'Email me', 'orchasync' ), [ __CLASS__, 'field_checkbox' ], 'orchasync-settings', 'orchasync_alerts', [ 'key' => 'alerts_enabled', 'label' => __( "Email when something doesn't sync to OrchaSync", 'orchasync' ) ] );
        add_settings_field( 'alerts_to', __( 'Send to', 'orchasync' ), [ __CLASS__, 'field_text' ], 'orchasync-settings', 'orchasync_alerts', [ 'key' => 'alerts_to', 'description' => sprintf(
            /* translators: 1: max addresses, 2: admin email */
            __( 'Up to %1$d addresses, separated by commas. Blank = the site admin email (%2$s).', 'orchasync' ),
            OrchaSync_Failure_Alerts::MAX_TO, get_option( 'admin_email' )
        ) ] );
        add_settings_field( 'alerts_mode', __( 'How often', 'orchasync' ), [ __CLASS__, 'field_radio' ], 'orchasync-settings', 'orchasync_alerts', [ 'key' => 'alerts_mode', 'default' => 'immediate', 'options' => [
            'immediate' => __( 'Right away: failures within a few minutes go in one email, at most one email an hour', 'orchasync' ),
            'daily'     => __( 'Daily summary, if anything failed', 'orchasync' ),
        ] ] );
        add_settings_field( 'alerts_recovery', __( 'When it recovers', 'orchasync' ), [ __CLASS__, 'field_checkbox' ], 'orchasync-settings', 'orchasync_alerts', [ 'key' => 'alerts_recovery', 'default' => 1, 'label' => __( 'Also email when OrchaSync can be reached again (right away mode)', 'orchasync' ) ] );
    }

    public static function alerts_desc() {
        echo '<p class="orchasync-muted">' . esc_html__( "OrchaSync emails its own users when a workflow fails, but it can't report data it never received. These emails cover that: OrchaSync couldn't be reached or timed out, it refused a request (for example a wrong token), or it reported back that the destination system turned a record down. They use this site's own email setup.", 'orchasync' ) . '</p>';
    }

    // ── Renderers ─────────────────────────────────────────────────────────────
    public static function field_radio( $args ) {
        $opts    = self::get();
        $key     = $args['key'];
        $current = isset( $opts[ $key ] ) ? $opts[ $key ] : ( isset( $args['default'] ) ? $args['default'] : '' );
        foreach ( $args['options'] as $value => $label ) {
            printf( '<label style="display:block;margin-bottom:4px;"><input type="radio" name="%s[%s]" value="%s" %s /> %s</label>',
                esc_attr( self::OPTION_KEY ), esc_attr( $key ), esc_attr( $value ), checked( $current, $value, false ), esc_html( $label ) );
        }
    }


    public static function field_text( $args ) {
        $opts  = self::get();
        $key   = $args['key'];
        $value = isset( $opts[ $key ] ) ? (string) $opts[ $key ] : '';
        $type  = isset( $args['type'] ) ? $args['type'] : 'text';
        printf( '<input type="%s" name="%s[%s]" value="%s" placeholder="%s" class="regular-text" /><p class="description">%s</p>',
            esc_attr( $type ), esc_attr( self::OPTION_KEY ), esc_attr( $key ), esc_attr( $value ),
            esc_attr( isset( $args['placeholder'] ) ? $args['placeholder'] : '' ),
            esc_html( isset( $args['description'] ) ? $args['description'] : '' ) );
    }

    public static function field_secret( $args ) {
        $opts  = self::get();
        $key   = $args['key'];
        $saved = ! empty( $opts[ $key ] );
        printf( '<input type="password" name="%s[%s]" value="" placeholder="%s" class="regular-text" autocomplete="new-password" /><p class="description">%s</p>',
            esc_attr( self::OPTION_KEY ), esc_attr( $key ),
            esc_attr( $saved ? '●●●●●●●●●●●●' : '' ),
            esc_html( isset( $args['description'] ) ? $args['description'] : '' ) );
        if ( $saved ) {
            echo '<p class="description" style="color:#2e7d32;">&#10003; ' . esc_html__( 'Saved. Leave blank to keep existing.', 'orchasync' ) . '</p>';
        }
    }

    /**
     * The events, compact: post types as a grid (a row per post type, a
     * column per event), then one row per other group with small chips.
     */
    /** Markup allowed in the event checkboxes. */
    const CHECKBOX_KSES = [ 'input' => [ 'type' => true, 'name' => true, 'value' => true, 'title' => true, 'checked' => true ] ];

    public static function field_events_table( $args ) {
        $name   = esc_attr( self::OPTION_KEY );
        $box    = function ( $event, $title = '' ) use ( $name ) {
            return sprintf(
                '<input type="checkbox" name="%1$s[events][%2$s]" value="1" title="%3$s" %4$s />',
                $name, esc_attr( $event ), esc_attr( $title ?: $event ), checked( self::event_enabled( $event ), true, false )
            );
        };
        $groups = array_filter( self::event_groups(), fn ( $g ) => $g['woo'] === $args['woo'] );

        if ( ! $args['woo'] ) {
            echo '<table class="orchasync-grid"><thead><tr><th>' . esc_html__( 'Content', 'orchasync' ) . '</th><th>' . esc_html__( 'Published', 'orchasync' ) . '</th><th>' . esc_html__( 'Updated', 'orchasync' ) . '</th><th>' . esc_html__( 'Unpublished / deleted', 'orchasync' ) . '</th><th>' . esc_html__( 'Event names', 'orchasync' ) . '</th></tr></thead><tbody>';
            foreach ( $groups as $g ) {
                if ( $g['kind'] !== 'post' ) {
                    continue;
                }
                $t = $g['post_type'];
                printf(
                    '<tr><th scope="row">%1$s</th><td>%2$s</td><td>%3$s</td><td>%4$s</td><td><code>%5$s</code></td></tr>',
                    esc_html( $g['label'] ),
                    wp_kses( $box( "$t.published" ), self::CHECKBOX_KSES ), wp_kses( $box( "$t.updated" ), self::CHECKBOX_KSES ), wp_kses( $box( "$t.deleted" ), self::CHECKBOX_KSES ),
                    esc_html( $t . '.*' )
                );
            }
            echo '</tbody></table>';
            echo '<p class="orchasync-help">' . esc_html__( 'Every post type on this site is listed, including custom ones from your theme or plugins; new ones appear here automatically. Each sends the whole item: content, taxonomies, featured image and custom fields.', 'orchasync' ) . '</p>';
        }

        echo '<table class="orchasync-events-table"><tbody>';
        foreach ( $groups as $g ) {
            if ( $g['kind'] === 'post' ) {
                continue;
            }
            $inactive = isset( $g['active'] ) && ! $g['active'];
            echo '<tr' . ( $inactive ? ' class="orchasync-inactive"' : '' ) . '><th scope="row">' . esc_html( $g['label'] ) . '</th><td>';
            foreach ( $g['events'] as $event => $label ) {
                printf( '<label class="orchasync-chip" title="%2$s">%1$s %3$s <code>%2$s</code></label>', wp_kses( $box( $event ), self::CHECKBOX_KSES ), esc_attr( $event ), esc_html( $label ) );
            }
            if ( $g['kind'] === 'form' ) {
                printf(
                    '<span class="orchasync-sub-inline">%1$s <input type="text" name="%2$s[form_ids_by_plugin][%3$s]" value="%4$s" placeholder="%5$s" /></span>',
                    esc_html__( 'Only form IDs:', 'orchasync' ),
                    esc_attr( self::OPTION_KEY ),
                    esc_attr( $g['form_plugin'] ),
                    esc_attr( implode( ', ', self::form_ids( $g['form_plugin'] ) ) ),
                    esc_attr__( 'all', 'orchasync' )
                );
                if ( $inactive ) {
                    echo ' <span class="orchasync-help">' . esc_html__( '(not installed)', 'orchasync' ) . '</span>';
                }
            }
            if ( ! empty( $g['help'] ) ) {
                echo '<div class="orchasync-help">' . esc_html( $g['help'] ) . '</div>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        printf(
            '<p class="description"><a href="%s">%s</a></p>',
            esc_url( admin_url( 'admin.php?page=orchasync-events' ) ),
            esc_html__( 'All events and what each contains →', 'orchasync' )
        );
    }

    public static function field_checkbox( $args ) {
        $opts    = self::get();
        $key     = $args['key'];
        $on      = array_key_exists( $key, $opts ) ? ! empty( $opts[ $key ] ) : ! empty( $args['default'] );
        printf( '<label><input type="checkbox" name="%s[%s]" value="1" %s /> %s</label>',
            esc_attr( self::OPTION_KEY ), esc_attr( $key ), checked( $on, true, false ),
            isset( $args['label'] ) ? esc_html( $args['label'] ) : '' );
    }

    public static function field_number( $args ) {
        $opts  = self::get();
        $key   = $args['key'];
        $value = isset( $opts[ $key ] ) ? (int) $opts[ $key ] : 30;
        printf( '<input type="number" name="%s[%s]" value="%d" min="%d" max="%d" class="small-text" /><p class="description">%s</p>',
            esc_attr( self::OPTION_KEY ), esc_attr( $key ), (int) $value,
            isset( $args['min'] ) ? (int) $args['min'] : 0,
            isset( $args['max'] ) ? (int) $args['max'] : 9999,
            isset( $args['description'] ) ? esc_html( $args['description'] ) : '' );
    }

    // ── Custom fields table ───────────────────────────────────────────────────

    public static function custom_fields_desc() {
        echo '<p>' . esc_html__( 'Sent under "custom_fields" in every order payload. Choose static text or pull a value dynamically from order or user meta at send time.', 'orchasync' ) . '</p>';
    }

    public static function field_custom_fields_table() {
        $opts = self::get();
        $rows = ( isset( $opts['custom_fields'] ) && is_array( $opts['custom_fields'] ) ) ? $opts['custom_fields'] : [];
        if ( empty( $rows ) ) {
            $rows = [ [ 'key' => '', 'value_type' => self::VT_STATIC, 'value' => '' ] ];
        }
        $vt_options = [
            self::VT_STATIC     => __( 'Static value', 'orchasync' ),
            self::VT_ORDER_META => __( 'Order meta field', 'orchasync' ),
            self::VT_USER_META  => __( 'User meta field', 'orchasync' ),
        ];
        $op = self::OPTION_KEY;
        ?>
        <table class="widefat orchasync-cf-table" style="max-width:750px;">
            <thead>
                <tr>
                    <th style="width:28%"><?php esc_html_e( 'Field Name (Key)', 'orchasync' ); ?></th>
                    <th style="width:22%"><?php esc_html_e( 'Value Type', 'orchasync' ); ?></th>
                    <th style="width:40%"><?php esc_html_e( 'Value / Meta Key', 'orchasync' ); ?></th>
                    <th style="width:10%"></th>
                </tr>
            </thead>
            <tbody id="orchasync-cf-rows">
            <?php foreach ( $rows as $i => $row ) :
                $vt = isset( $row['value_type'] ) ? $row['value_type'] : self::VT_STATIC;
                $ph = ( $vt === self::VT_STATIC ) ? __( 'e.g. UK_STORE', 'orchasync' ) : __( 'e.g. _billing_company', 'orchasync' );
            ?>
                <tr class="orchasync-cf-row">
                    <td><input type="text" name="<?php echo esc_attr($op); ?>[custom_fields][<?php echo absint( $i ); ?>][key]" value="<?php echo esc_attr( isset($row['key']) ? $row['key'] : '' ); ?>" placeholder="<?php esc_attr_e('e.g. store_code','orchasync'); ?>" class="regular-text" /></td>
                    <td>
                        <select name="<?php echo esc_attr($op); ?>[custom_fields][<?php echo absint( $i ); ?>][value_type]" class="orchasync-cf-vtype">
                            <?php foreach ( $vt_options as $v => $label ) : ?>
                                <option value="<?php echo esc_attr($v); ?>" <?php selected( $vt, $v ); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td><input type="text" name="<?php echo esc_attr($op); ?>[custom_fields][<?php echo absint( $i ); ?>][value]" value="<?php echo esc_attr( isset($row['value']) ? $row['value'] : '' ); ?>" placeholder="<?php echo esc_attr($ph); ?>" class="regular-text orchasync-cf-val" /></td>
                    <td><button type="button" class="button orchasync-cf-remove">&#x2715;</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p><button type="button" class="button button-secondary" id="orchasync-add-cf-row" data-option="<?php echo esc_attr( $op ); ?>" data-ph-static="<?php echo esc_attr__( 'e.g. UK_STORE', 'orchasync' ); ?>" data-ph-order_meta="<?php echo esc_attr__( 'e.g. _billing_company', 'orchasync' ); ?>" data-ph-user_meta="<?php echo esc_attr__( 'e.g. billing_phone', 'orchasync' ); ?>" data-key-ph="<?php echo esc_attr__( 'e.g. store_code', 'orchasync' ); ?>" data-l-static="<?php echo esc_attr__( 'Static value', 'orchasync' ); ?>" data-l-order_meta="<?php echo esc_attr__( 'Order meta field', 'orchasync' ); ?>" data-l-user_meta="<?php echo esc_attr__( 'User meta field', 'orchasync' ); ?>">+ <?php esc_html_e( 'Add Field', 'orchasync' ); ?></button></p>
        <?php
    }

    // ── Sanitize ──────────────────────────────────────────────────────────────

    public static function sanitize( $input ) {
        $existing = self::get();
        $clean    = [];

        $clean['api_endpoint']       = isset( $input['api_endpoint'] )       ? esc_url_raw( trim( $input['api_endpoint'] ) )                      : '';
        // One switch per event. WooCommerce events keep their saved value
        // when the form doesn't show them (WooCommerce inactive).
        $clean['events'] = [];
        $ticked          = isset( $input['events'] ) && is_array( $input['events'] ) ? $input['events'] : [];
        foreach ( self::event_groups() as $group ) {
            foreach ( array_keys( $group['events'] ) as $event ) {
                if ( $group['woo'] && ! self::has_woocommerce() ) {
                    $clean['events'][ $event ] = self::event_enabled( $event ) ? 1 : 0;
                } else {
                    $clean['events'][ $event ] = ! empty( $ticked[ $event ] ) ? 1 : 0;
                }
            }
        }
        $clean['events_v'] = 2;
        // The old group switches, kept in step so a downgrade still works.
        foreach ( self::event_groups() as $group ) {
            $clean[ $group['legacy'] ] = (int) ( ! empty( $clean[ $group['legacy'] ] ) || array_filter( array_intersect_key( $clean['events'], $group['events'] ) ) );
        }
        $clean['form_ids_by_plugin'] = [];
        foreach ( array_keys( self::form_plugins() ) as $fp ) {
            $raw = isset( $input['form_ids_by_plugin'][ $fp ] ) ? (string) $input['form_ids_by_plugin'][ $fp ] : implode( ',', self::form_ids( $fp ) );
            $clean['form_ids_by_plugin'][ $fp ] = implode( ', ', array_filter( array_map( 'absint', explode( ',', $raw ) ) ) );
        }
        // Kept for downgrades: the post types with any event ticked.
        $types = [];
        foreach ( self::event_groups() as $g ) {
            if ( $g['kind'] === 'post' && array_filter( array_intersect_key( $clean['events'], $g['events'] ) ) ) {
                $types[] = $g['post_type'];
            }
        }
        $clean['post_types'] = implode( ', ', $types );
        $clean['log_retention_days'] = isset( $input['log_retention_days'] )  ? absint( $input['log_retention_days'] )                              : 30;
        $clean['listener_key']       = isset( $input['listener_key'] )        ? sanitize_text_field( trim( $input['listener_key'] ) )               : '';
        $clean['listener_value']     = isset( $input['listener_value'] )      ? sanitize_text_field( trim( $input['listener_value'] ) )             : '';

        // Failure emails.
        $clean['alerts_enabled']  = ! empty( $input['alerts_enabled'] ) ? 1 : 0;
        $clean['alerts_to']       = implode( ', ', OrchaSync_Failure_Alerts::parse_recipients( isset( $input['alerts_to'] ) ? (string) $input['alerts_to'] : '' ) );
        $clean['alerts_mode']     = isset( $input['alerts_mode'] ) && $input['alerts_mode'] === 'daily' ? 'daily' : 'immediate';
        $clean['alerts_recovery'] = ! empty( $input['alerts_recovery'] ) ? 1 : 0;

        // secret_key: only overwrite if new value typed
        $clean['secret_key'] = ! empty( $input['secret_key'] )
            ? sanitize_text_field( $input['secret_key'] )
            : ( isset( $existing['secret_key'] ) ? $existing['secret_key'] : '' );

        // signing_secret (HMAC): only overwrite if new value typed
        $clean['signing_secret'] = ! empty( $input['signing_secret'] )
            ? sanitize_text_field( trim( $input['signing_secret'] ) )
            : ( isset( $existing['signing_secret'] ) ? $existing['signing_secret'] : '' );

        // webhook_token is auto-generated, never set via the settings form
        $clean['webhook_token'] = isset( $existing['webhook_token'] ) ? $existing['webhook_token'] : '';

        if ( ! self::has_woocommerce() ) {
            foreach ( [ 'custom_fields' ] as $kept ) {
                if ( isset( $existing[ $kept ] ) ) {
                    $clean[ $kept ] = $existing[ $kept ];
                }
            }
            return $clean;
        }

        $clean['custom_fields'] = [];
        if ( ! empty( $input['custom_fields'] ) && is_array( $input['custom_fields'] ) ) {
            $allowed_vt = [ self::VT_STATIC, self::VT_ORDER_META, self::VT_USER_META ];
            foreach ( $input['custom_fields'] as $row ) {
                $k  = isset( $row['key'] )        ? sanitize_text_field( trim( $row['key'] ) )        : '';
                $vt = isset( $row['value_type'] )  && in_array( $row['value_type'], $allowed_vt, true ) ? $row['value_type'] : self::VT_STATIC;
                $v  = isset( $row['value'] )       ? sanitize_text_field( trim( $row['value'] ) )      : '';
                if ( $k !== '' ) {
                    $clean['custom_fields'][] = [ 'key' => $k, 'value_type' => $vt, 'value' => $v ];
                }
            }
        }

        return $clean;
    }

    // ── Page renderer ─────────────────────────────────────────────────────────

    public static function render_settings_page() {
        if ( ! current_user_can( self::capability() ) ) {
            wp_die( esc_html__( 'Permission denied.', 'orchasync' ) );
        }

        // Handle token regeneration
        if (
            isset( $_POST['orchasync_regenerate_token'] ) &&
            check_admin_referer( 'orchasync_regenerate_token' )
        ) {
            self::generate_webhook_token();
            echo '<div class="notice notice-success"><p>' . esc_html__( 'Webhook token regenerated.', 'orchasync' ) . '</p></div>';
        }

        // Handle "Test Connection"
        $test_result = null;
        if (
            isset( $_POST['orchasync_test_connection'] ) &&
            check_admin_referer( 'orchasync_test_connection' )
        ) {
            $test_result = OrchaSync_API::test_connection();
        }

        // Handle "Send test failure email"
        $alert_test = null;
        if (
            isset( $_POST['orchasync_test_alert'] ) &&
            check_admin_referer( 'orchasync_test_alert' )
        ) {
            $alert_test = OrchaSync_Failure_Alerts::send_test();
        }

        $token    = self::get_option( 'webhook_token', '' );
        $endpoint = rest_url( 'orchasync/v1/response' );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'OrchaSync', 'orchasync' ); ?></h1>
            <p class="orchasync-muted"><?php esc_html_e( 'Sends what happens on this site (new media, posts, users, form entries and, with WooCommerce, orders and stock) to OrchaSync, whose workflows sync, migrate or automate it with the systems you connect there: cloud storage, databases, ERPs, CRMs, stores, marketplaces and any app with an API.', 'orchasync' ); ?></p>

            <!-- Incoming Webhook section — outside the settings form so it doesn't interfere -->
            <div class="orchasync-webhook-info orchasync-panel">
                <h2 style="margin-top:0;"><?php esc_html_e( 'Incoming Webhook (OrchaSync → WordPress)', 'orchasync' ); ?></h2>
                <p><?php esc_html_e( 'OrchaSync uses this token to send things back to this site: where your media is now (Media in the cloud) and, on WooCommerce stores, results such as the ID and link of the record created in the destination system. In OrchaSync, create a WordPress connection with the site URL and webhook token below.', 'orchasync' ); ?></p>
                <table class="form-table" style="margin:0;">
                    <tr>
                        <th style="width:160px;"><?php esc_html_e( 'Site URL', 'orchasync' ); ?></th>
                        <td>
                            <code style="font-size:13px;user-select:all;"><?php echo esc_html( home_url() ); ?></code>
                            <button type="button" class="button button-small" style="margin-left:8px;" data-orchasync-copy="<?php echo esc_attr( home_url() ); ?>">
                                <?php esc_html_e( 'Copy', 'orchasync' ); ?>
                            </button>
                        </td>
                    </tr>
                    <?php if ( self::has_woocommerce() ) : ?>
                    <tr>
                        <th style="width:160px;"><?php esc_html_e( 'Endpoint URL', 'orchasync' ); ?></th>
                        <td>
                            <code id="orchasync-endpoint-url" style="font-size:13px;user-select:all;"><?php echo esc_html( $endpoint ); ?></code>
                            <button type="button" class="button button-small" style="margin-left:8px;" data-orchasync-copy="<?php echo esc_attr( $endpoint ); ?>">
                                <?php esc_html_e( 'Copy', 'orchasync' ); ?>
                            </button>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <th><?php esc_html_e( 'Webhook token', 'orchasync' ); ?></th>
                        <td>
                            <?php if ( $token ) : ?>
                                <code id="orchasync-token-display" style="font-size:13px;user-select:all;"><?php echo esc_html( $token ); ?></code>
                                <button type="button" class="button button-small" style="margin-left:8px;" data-orchasync-copy="<?php echo esc_attr( $token ); ?>">
                                    <?php esc_html_e( 'Copy', 'orchasync' ); ?>
                                </button>
                            <?php else : ?>
                                <em><?php esc_html_e( 'No token generated yet.', 'orchasync' ); ?></em>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
                <form method="post" style="margin-top:14px;">
                    <?php wp_nonce_field( 'orchasync_regenerate_token' ); ?>
                    <button type="submit" name="orchasync_regenerate_token" value="1"
                            class="button button-secondary"
                            data-orchasync-confirm="<?php echo esc_attr__( 'Regenerate token? The old token will stop working immediately.', 'orchasync' ); ?>">
                        <?php echo $token ? esc_html__( 'Regenerate Token', 'orchasync' ) : esc_html__( 'Generate Token', 'orchasync' ); ?>
                    </button>
                </form>
            </div>

            <!-- Outbound connection test -->
            <div class="orchasync-panel">
                <h2 style="margin-top:0;"><?php esc_html_e( 'Outbound Connection (WordPress → OrchaSync)', 'orchasync' ); ?></h2>
                <p class="orchasync-muted"><?php esc_html_e( 'Sends a small test payload to the configured API endpoint using your saved credentials and signing secret. Save your settings first, then test.', 'orchasync' ); ?></p>
                <?php if ( is_array( $test_result ) ) : ?>
                    <?php $ok = ! empty( $test_result['ok'] ); ?>
                    <p class="orchasync-test-result <?php echo $ok ? 'ok' : 'err'; ?>">
                        <?php echo $ok ? '&#10003; ' : '&#10007; '; ?>
                        <?php echo esc_html( $test_result['message'] ); ?>
                        <?php if ( ! empty( $test_result['status'] ) ) : ?>
                            <?php echo ' (HTTP ' . (int) $test_result['status'] . ')'; ?>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                <form method="post" style="margin-top:4px;">
                    <?php wp_nonce_field( 'orchasync_test_connection' ); ?>
                    <button type="submit" name="orchasync_test_connection" value="1" class="button orchasync-btn-primary">
                        <?php esc_html_e( 'Test Connection', 'orchasync' ); ?>
                    </button>
                </form>
            </div>

            <form method="post" action="options.php">
                <?php settings_fields( 'orchasync_settings_group' ); do_settings_sections( 'orchasync-settings' ); submit_button( __( 'Save Settings', 'orchasync' ), 'primary orchasync-btn-primary' ); ?>
            </form>

            <!-- Failure email check (outside the settings form) -->
            <div class="orchasync-panel">
                <h2 style="margin-top:0;"><?php esc_html_e( 'Check failure emails', 'orchasync' ); ?></h2>
                <p class="orchasync-muted">
                    <?php
                    printf(
                        /* translators: %s: recipient list */
                        esc_html__( 'Sends a sample failure email to %s, so you can check it arrives (and isn\'t in spam). Save your settings first.', 'orchasync' ),
                        esc_html( implode( ', ', OrchaSync_Failure_Alerts::recipients() ) )
                    );
                    ?>
                </p>
                <?php if ( $alert_test !== null ) : ?>
                    <p class="orchasync-test-result <?php echo $alert_test ? 'ok' : 'err'; ?>">
                        <?php echo $alert_test
                            ? '&#10003; ' . esc_html__( 'Sent. If it doesn\'t arrive in a few minutes, check spam, or set up an SMTP plugin for this site.', 'orchasync' )
                            : '&#10007; ' . esc_html__( 'WordPress could not send the email. This site may need an SMTP plugin to send mail.', 'orchasync' ); ?>
                    </p>
                <?php endif; ?>
                <form method="post" style="margin-top:4px;">
                    <?php wp_nonce_field( 'orchasync_test_alert' ); ?>
                    <button type="submit" name="orchasync_test_alert" value="1" class="button">
                        <?php esc_html_e( 'Send test failure email', 'orchasync' ); ?>
                    </button>
                </form>
            </div>
        </div>
        <?php
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    public static function get() {
        return (array) get_option( self::OPTION_KEY, [] );
    }

    public static function get_option( $key, $default = null ) {
        $opts = self::get();
        return isset( $opts[ $key ] ) ? $opts[ $key ] : $default;
    }

    public static function wp_events_desc() {
        echo '<p class="orchasync-muted">' . esc_html__( 'Tick only the events you need: each is sent on its own, in the background, with its name in event_type, so one OrchaSync listener can start a different workflow for each. In OrchaSync you can narrow a workflow further with "Run only when" (e.g. only post_type event, only images).', 'orchasync' ) . '</p>';
    }

    public static function woo_events_desc() {
        echo '<p class="orchasync-muted">' . esc_html__( 'For example, tick only "Product or one of its variations changed" to keep existing products in step without creating new ones elsewhere.', 'orchasync' ) . '</p>';
    }

    /** Form plugins whose submissions can be sent: key => [label, detected]. */
    public static function form_plugins() {
        return [
            'contact_form_7' => [ 'label' => 'Contact Form 7', 'active' => defined( 'WPCF7_VERSION' ) ],
            'wpforms'        => [ 'label' => 'WPForms', 'active' => function_exists( 'wpforms' ) ],
            'gravity_forms'  => [ 'label' => 'Gravity Forms', 'active' => class_exists( 'GFForms' ) ],
        ];
    }

    /**
     * Every event the plugin can send, by group. Each one is ticked on its
     * own. Events are named {what}.{happened}:
     *
     *   {post_type}.published|updated|deleted   one group per post type on
     *       the site: post.published, page.updated, event.published… Custom
     *       post types added later get their own row automatically.
     *   {form_plugin}.submitted                 one per form plugin:
     *       contact_form_7.submitted, wpforms.submitted, gravity_forms.submitted
     *   media.*, user.*, and with WooCommerce order.*, product.*
     *
     * 'legacy' is the 1.x–2.3 setting that turned the group on; it is used
     * until the settings are saved once with this version.
     */
    public static function event_groups() {
        $groups = [];
        foreach ( OrchaSync_WP_Events::available_post_types() as $type => $label ) {
            $groups[ 'type:' . $type ] = [ 'label' => $label, 'kind' => 'post', 'post_type' => $type, 'woo' => false, 'legacy' => 'post_events', 'events' => [
                $type . '.published' => __( 'Published', 'orchasync' ),
                $type . '.updated'   => __( 'Updated', 'orchasync' ),
                $type . '.deleted'   => __( 'Unpublished / deleted', 'orchasync' ),
            ] ];
        }
        $groups['media'] = [ 'label' => __( 'Media library', 'orchasync' ), 'kind' => 'media', 'woo' => false, 'legacy' => 'media_events', 'events' => [
            'media.added'   => __( 'Added', 'orchasync' ),
            'media.updated' => __( 'Details changed', 'orchasync' ),
            'media.deleted' => __( 'Deleted', 'orchasync' ),
        ], 'help' => __( 'With the file\'s URL, so OrchaSync can copy it to S3 or other storage.', 'orchasync' ) ];
        $groups['user'] = [ 'label' => __( 'Users', 'orchasync' ), 'kind' => 'user', 'woo' => false, 'legacy' => 'user_events', 'events' => [
            'user.registered' => __( 'Registered', 'orchasync' ),
            'user.updated'    => __( 'Profile changed', 'orchasync' ),
            'user.deleted'    => __( 'Deleted', 'orchasync' ),
        ] ];
        foreach ( self::form_plugins() as $key => $fp ) {
            $groups[ 'form:' . $key ] = [ 'label' => $fp['label'], 'kind' => 'form', 'form_plugin' => $key, 'active' => $fp['active'], 'woo' => false, 'legacy' => 'form_events', 'events' => [
                $key . '.submitted' => __( 'Form submitted', 'orchasync' ),
            ] ];
        }
        $groups['order'] = [ 'label' => __( 'Orders', 'orchasync' ), 'kind' => 'order', 'woo' => true, 'legacy' => 'order_sync', 'events' => [
            'order.created'        => __( 'New order', 'orchasync' ),
            'order.status_changed' => __( 'Status changed', 'orchasync' ),
            'order.updated'        => __( 'Other changes', 'orchasync' ),
            'order.refunded'       => __( 'Refunded (in full or in part)', 'orchasync' ),
        ], 'help' => __( 'Each carries order_event (order.created, order.status_changed, order.updated or order.refunded).', 'orchasync' ) ];
        $groups['product'] = [ 'label' => __( 'Products', 'orchasync' ), 'kind' => 'product', 'woo' => true, 'legacy' => 'product_events', 'events' => [
            'product.created' => __( 'Created', 'orchasync' ),
            'product.updated' => __( 'Updated', 'orchasync' ),
            'product.deleted' => __( 'Deleted', 'orchasync' ),
        ], 'help' => __( 'The whole product: prices, stock, attributes, every variation, images, categories.', 'orchasync' ) ];
        $groups['stock'] = [ 'label' => __( 'Stock', 'orchasync' ), 'kind' => 'stock', 'woo' => true, 'legacy' => 'product_sync', 'events' => [
            'product.stock_changed' => __( 'Quantity changed', 'orchasync' ),
        ], 'help' => __( 'Only the SKU and new stock.', 'orchasync' ) ];

        return $groups;
    }

    /** The group an event belongs to, or null for your own events. */
    public static function group_of( $event ) {
        foreach ( self::event_groups() as $key => $group ) {
            if ( isset( $group['events'][ $event ] ) ) {
                return $key;
            }
        }
        return null;
    }

    /** Whether this event is ticked. Your own events (orchasync_send_event) are always sent. */
    public static function event_enabled( $event ) {
        $group = self::group_of( $event );
        if ( $group === null ) {
            return true;
        }
        $g      = self::event_groups()[ $group ];
        $events = self::get_option( 'events', null );
        if ( is_array( $events ) && (int) self::get_option( 'events_v', 1 ) >= 2 ) {
            // New in 2.6: on wherever status changes are sent, until set on its own.
            if ( $event === 'order.refunded' && ! array_key_exists( $event, $events ) ) {
                return ! empty( $events['order.status_changed'] );
            }
            return ! empty( $events[ $event ] );
        }

        // Settings saved before 2.4.
        $verb = substr( $event, strrpos( $event, '.' ) + 1 );
        if ( $g['kind'] === 'post' ) {
            // One set of post.* checkboxes applied to the chosen post types.
            $types = array_filter( array_map( 'trim', explode( ',', (string) self::get_option( 'post_types', 'post,page' ) ) ) ) ?: [ 'post', 'page' ];
            $on    = is_array( $events ) ? ! empty( $events[ 'post.' . $verb ] ) : (bool) self::get_option( 'post_events', false );
            return $on && in_array( $g['post_type'], $types, true );
        }
        if ( $g['kind'] === 'form' ) {
            return is_array( $events ) ? ! empty( $events['form.submitted'] ) : (bool) self::get_option( 'form_events', false );
        }
        if ( is_array( $events ) ) {
            return ! empty( $events[ $event === 'order.refunded' && ! array_key_exists( $event, $events ) ? 'order.status_changed' : $event ] );
        }
        return (bool) self::get_option( $g['legacy'], false );
    }

    /** Whether any event of a group (or of every group of a kind: post, form) is ticked. */
    public static function group_enabled( $group ) {
        foreach ( self::event_groups() as $key => $g ) {
            if ( $key !== $group && ( $g['kind'] ?? '' ) !== $group ) {
                continue;
            }
            foreach ( array_keys( $g['events'] ) as $event ) {
                if ( self::event_enabled( $event ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The event a post type sends, e.g. event.published. */
    public static function post_event( $post_type, $verb ) {
        /**
         * Filters the event name of a post type's event (default {post_type}.{verb}).
         *
         * @param string $event
         * @param string $post_type
         * @param string $verb published, updated or deleted
         */
        return (string) apply_filters( 'orchasync_post_event_name', $post_type . '.' . $verb, $post_type, $verb );
    }

    /** @deprecated 2.2 Use group_enabled() / event_enabled(). Accepts the old switch names. */
    public static function is_enabled( $key ) {
        $kinds = [ 'media_events' => 'media', 'post_events' => 'post', 'user_events' => 'user', 'form_events' => 'form', 'order_sync' => 'order', 'product_events' => 'product', 'product_sync' => 'stock' ];
        return isset( $kinds[ $key ] ) ? self::group_enabled( $kinds[ $key ] ) : (bool) self::get_option( $key, false );
    }

    public static function is_order_sync_enabled()   { return self::group_enabled( 'order' ); }
    public static function is_product_sync_enabled() { return self::event_enabled( 'product.stock_changed' ); }

    /** Form IDs of one form plugin to send (empty = every form). */
    public static function form_ids( $plugin = null ) {
        $all = self::get_option( 'form_ids_by_plugin', null );
        $ids = is_array( $all ) && $plugin !== null ? (string) ( $all[ $plugin ] ?? '' ) : (string) self::get_option( 'form_ids', '' );
        return array_values( array_filter( array_map( 'absint', explode( ',', $ids ) ) ) );
    }

    public static function get_listener_field() {
        $key = self::get_option( 'listener_key', '' );
        return $key !== '' ? [ $key => self::get_option( 'listener_value', '' ) ] : [];
    }

    /**
     * Resolves custom fields against a live order, substituting meta values
     * for dynamic rows. Returns [ 'field_key' => 'resolved_value', ... ]
     *
     * @param WC_Order $order
     */
    public static function get_custom_fields( $order = null ) {
        $rows   = self::get_option( 'custom_fields', [] );
        $result = [];
        if ( ! is_array( $rows ) ) {
            return $result;
        }
        foreach ( $rows as $row ) {
            if ( empty( $row['key'] ) ) {
                continue;
            }
            $vt = isset( $row['value_type'] ) ? $row['value_type'] : self::VT_STATIC;
            $v  = isset( $row['value'] ) ? $row['value'] : '';

            if ( $order instanceof WC_Order ) {
                if ( $vt === self::VT_ORDER_META && $v !== '' ) {
                    $v = (string) $order->get_meta( $v );
                } elseif ( $vt === self::VT_USER_META && $v !== '' ) {
                    $customer_id = $order->get_customer_id();
                    $v = $customer_id ? (string) get_user_meta( $customer_id, $v, true ) : '';
                }
                // VT_STATIC: use $v as-is
            }

            $result[ $row['key'] ] = $v;
        }
        return $result;
    }

    /**
     * Generates and stores a cryptographically secure webhook token.
     * Called on activation and when the admin clicks "Regenerate Token".
     */
    public static function generate_webhook_token() {
        $token = bin2hex( random_bytes( 32 ) ); // 64-char hex string
        $opts  = self::get();
        $opts['webhook_token'] = $token;
        update_option( self::OPTION_KEY, $opts );
        return $token;
    }

    public static function add_section( $sections ) {
        $sections['orchasync'] = __( 'OrchaSync', 'orchasync' );
        return $sections;
    }
}
