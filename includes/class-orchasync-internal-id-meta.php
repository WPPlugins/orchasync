<?php
defined( 'ABSPATH' ) || exit;

/**
 * Adds an "External ID" field — the record's ID in the system OrchaSync
 * connects the store to (e.g. the record's ID in an ERP or CRM) — to:
 *   • Products (simple & variable)
 *   • Product categories (taxonomy)
 *   • Users / customers
 *   • Orders (admin order detail page)
 *
 * The stored meta key for each is orchasync_internal_id (no underscore prefix,
 * so it is writable via the WooCommerce REST API without extra workarounds).
 */
class OrchaSync_Internal_Id_Meta {

    const META_KEY = 'orchasync_internal_id';

    /** The key's name before version 3.0; still accepted in REST requests so existing workflows keep working. */
    const LEGACY_KEY = 'wcn_internal_id';

    public static function init() {
        // ── Register meta with REST API (allows read/write via WC REST API) ──
        add_action( 'rest_api_init', [ __CLASS__, 'register_rest_meta' ] );
        add_action( 'init',          [ __CLASS__, 'register_rest_meta' ] );

        // Explicitly tell WooCommerce this key is allowed through the REST API
        add_filter( 'is_protected_meta',               [ __CLASS__, 'unprotect_meta' ], 10, 2 );
        add_filter( 'woocommerce_rest_meta_keys_allowed', [ __CLASS__, 'allow_meta_key' ] );

        // ── Products ──
        add_action( 'woocommerce_product_options_general_product_data', [ __CLASS__, 'product_field' ] );
        add_action( 'woocommerce_process_product_meta',                 [ __CLASS__, 'save_product_field' ] );

        // Variable product variations
        add_action( 'woocommerce_variation_options_pricing',            [ __CLASS__, 'variation_field' ], 10, 3 );
        add_action( 'woocommerce_save_product_variation',               [ __CLASS__, 'save_variation_field' ], 10, 2 );

        // ── WooCommerce REST API hooks ──────────────────────────────────────────
        // Use the AFTER hooks so WC has fully saved its own data first,
        // then we write on top at priority 99 to guarantee last-write wins.
        // Products
        add_action( 'woocommerce_rest_after_insert_product_object',           [ __CLASS__, 'rest_save_product_meta' ], 99, 3 );
        add_action( 'woocommerce_rest_after_insert_product_variation_object', [ __CLASS__, 'rest_save_product_meta' ], 99, 3 );
        // Fallback: also hook insert (fires on some WC versions instead of after_insert)
        add_action( 'woocommerce_rest_insert_product_object',           [ __CLASS__, 'rest_save_product_meta' ], 99, 3 );
        add_action( 'woocommerce_rest_insert_product_variation_object', [ __CLASS__, 'rest_save_product_meta' ], 99, 3 );
        // Customer
        add_action( 'woocommerce_rest_insert_customer',                 [ __CLASS__, 'rest_save_customer_meta' ], 99, 3 );
        add_action( 'woocommerce_rest_after_insert_customer',           [ __CLASS__, 'rest_save_customer_meta' ], 99, 3 );
        // Order
        add_action( 'woocommerce_rest_insert_shop_order_object',        [ __CLASS__, 'rest_save_order_meta' ], 99, 3 );
        add_action( 'woocommerce_rest_after_insert_shop_order_object',  [ __CLASS__, 'rest_save_order_meta' ], 99, 3 );

        // ── WordPress core REST API fallback ─────────────────────────────────
        // Catches any REST update that goes through wp-json/wp/v2/... instead
        // of the WC-specific endpoints.
        add_filter( 'rest_pre_insert_post',                [ __CLASS__, 'wp_rest_pre_insert' ], 99, 2 );
        add_action( 'rest_after_insert_post',              [ __CLASS__, 'wp_rest_after_insert' ], 99, 3 );

        // ── Categories ──
        add_action( 'product_cat_add_form_fields',  [ __CLASS__, 'category_add_field' ] );
        add_action( 'product_cat_edit_form_fields', [ __CLASS__, 'category_edit_field' ] );
        add_action( 'created_product_cat',          [ __CLASS__, 'save_category_field' ] );
        add_action( 'edited_product_cat',           [ __CLASS__, 'save_category_field' ] );

        // ── Users ──
        add_action( 'show_user_profile',        [ __CLASS__, 'user_field' ] );
        add_action( 'edit_user_profile',        [ __CLASS__, 'user_field' ] );
        add_action( 'personal_options_update',  [ __CLASS__, 'save_user_field' ] );
        add_action( 'edit_user_profile_update', [ __CLASS__, 'save_user_field' ] );

        // ── Orders (meta box) ──
        add_action( 'add_meta_boxes', [ __CLASS__, 'register_order_meta_box' ] );
        add_action( 'woocommerce_process_shop_order_meta', [ __CLASS__, 'save_order_field' ] );
        // HPOS
        add_action( 'woocommerce_update_order', [ __CLASS__, 'save_order_field_hpos' ], 10, 2 );
    }

    // ── REST API registration ─────────────────────────────────────────────────

    /**
     * Registers orchasync_internal_id with the WP/WC REST API so it is
     * readable and writable via standard meta_data requests.
     */
    public static function register_rest_meta() {
        $args = [
            'single'            => true,
            'type'              => 'string',
            'description'       => 'External ID (ID of this record in the system connected through OrchaSync)',
            'show_in_rest'      => true,
            'auth_callback'     => function() {
                return current_user_can( 'edit_posts' );
            },
        ];

        // Products (post type)
        register_post_meta( 'product', self::META_KEY, $args );
        register_post_meta( 'product_variation', self::META_KEY, $args );

        // Users
        register_meta( 'user', self::META_KEY, array_merge( $args, [
            'auth_callback' => function() {
                return current_user_can( 'edit_users' );
            },
        ] ) );

        // Orders — WooCommerce HPOS uses a custom table but also respects post meta registration
        register_post_meta( 'shop_order', self::META_KEY, $args );
    }

    // ── WooCommerce REST API save handlers ───────────────────────────────────

    /**
     * Fires on woocommerce_rest_insert_product_object / variation.
     * Reads orchasync_internal_id from the raw request meta_data and saves it.
     *
     * @param WC_Product       $product
     * @param WP_REST_Request  $request
     * @param bool             $creating
     */
    public static function rest_save_product_meta( $product, $request, $creating ) {
        $value = self::extract_from_request( $request );
        if ( $value === null ) {
            return;
        }
        update_post_meta( $product->get_id(), self::META_KEY, sanitize_text_field( $value ) );
    }

    /**
     * Fires on woocommerce_rest_insert_customer.
     *
     * @param WP_User         $customer
     * @param WP_REST_Request $request
     * @param bool            $creating
     */
    public static function rest_save_customer_meta( $customer, $request, $creating ) {
        $value = self::extract_from_request( $request );
        if ( $value === null ) {
            return;
        }
        update_user_meta( $customer->get_id(), self::META_KEY, sanitize_text_field( $value ) );
    }

    /**
     * Fires on woocommerce_rest_insert_shop_order_object.
     *
     * @param WC_Order        $order
     * @param WP_REST_Request $request
     * @param bool            $creating
     */
    public static function rest_save_order_meta( $order, $request, $creating ) {
        $value = self::extract_from_request( $request );
        if ( $value === null ) {
            return;
        }
        $order->update_meta_data( self::META_KEY, sanitize_text_field( $value ) );
        $order->save_meta_data();
    }

    /**
     * WordPress core REST pre_insert — runs before WP saves meta.
     * Store the value in a transient so we can apply it after.
     */
    public static function wp_rest_pre_insert( $prepared_post, $request ) {
        $value = self::extract_from_request( $request );
        if ( $value !== null && ! empty( $prepared_post->ID ) ) {
            set_transient( 'orchasync_iid_' . $prepared_post->ID, $value, 60 );
        }
        return $prepared_post;
    }

    /**
     * WordPress core REST after_insert — now safe to write the meta.
     */
    public static function wp_rest_after_insert( $post, $request, $creating ) {
        // Check transient first
        $value = get_transient( 'orchasync_iid_' . $post->ID );
        if ( $value === false ) {
            $value = self::extract_from_request( $request );
        }
        if ( $value === null || $value === false ) {
            return;
        }
        delete_transient( 'orchasync_iid_' . $post->ID );
        update_post_meta( $post->ID, self::META_KEY, sanitize_text_field( (string) $value ) );
    }

    /**
     * Scans the request's meta_data array for our key and returns its value,
     * or null if not present in this request.
     *
     * @param  WP_REST_Request $request
     * @return string|null
     */
    private static function extract_from_request( $request ) {
        $meta_data = $request->get_param( 'meta_data' );
        if ( empty( $meta_data ) || ! is_array( $meta_data ) ) {
            return null;
        }
        foreach ( $meta_data as $item ) {
            if (
                isset( $item['key'] ) &&
                in_array( $item['key'], [ self::META_KEY, self::LEGACY_KEY ], true ) &&
                isset( $item['value'] )
            ) {
                return (string) $item['value'];
            }
        }
        return null;
    }

    /**
     * Prevent WordPress from treating our key as protected.
     * Without this, even non-underscore keys can be blocked by some WC versions.
     */
    public static function unprotect_meta( $protected, $meta_key ) {
        if ( $meta_key === self::META_KEY ) {
            return false;
        }
        return $protected;
    }

    /**
     * Explicitly whitelist our key in WooCommerce's meta allowlist (WC 7+).
     */
    public static function allow_meta_key( $keys ) {
        $keys[] = self::META_KEY;
        return $keys;
    }

    // ── Products ─────────────────────────────────────────────────────────────

    public static function product_field() {
        global $post;
        $value = get_post_meta( $post->ID, self::META_KEY, true );
        echo '<div class="options_group">';
        woocommerce_wp_text_input( [
            'id'          => 'orchasync_internal_id',
            'name'        => 'orchasync_internal_id',
            'label'       => __( 'External ID (OrchaSync)', 'orchasync' ),
            'description' => __( 'ID of this product in the connected system, e.g. its ID in your ERP or CRM. OrchaSync uses it to match records.', 'orchasync' ),
            'desc_tip'    => true,
            'value'       => esc_attr( $value ),
        ] );
        wp_nonce_field( 'orchasync_save_internal_id', 'orchasync_iid_nonce', false );
        echo '</div>';
    }

    public static function save_product_field( $post_id ) {
        if ( ! isset( $_POST['orchasync_iid_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['orchasync_iid_nonce'] ) ), 'orchasync_save_internal_id' ) || ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }
        if ( isset( $_POST['orchasync_internal_id'] ) ) {
            update_post_meta( $post_id, self::META_KEY, sanitize_text_field( wp_unslash( $_POST['orchasync_internal_id'] ) ) );
        }
    }

    public static function variation_field( $loop, $variation_data, $variation ) {
        $value = get_post_meta( $variation->ID, self::META_KEY, true );
        woocommerce_wp_text_input( [
            'id'            => 'orchasync_internal_id_' . $loop,
            'name'          => 'orchasync_internal_id[' . $loop . ']',
            'label'         => __( 'External ID (OrchaSync)', 'orchasync' ),
            'desc_tip'      => true,
            'description'   => __( 'ID of this variation in the connected system.', 'orchasync' ),
            'value'         => esc_attr( $value ),
            'wrapper_class' => 'form-row form-row-full',
        ] );
        wp_nonce_field( 'orchasync_save_internal_id', 'orchasync_iid_nonce', false );
    }

    public static function save_variation_field( $variation_id, $loop ) {
        if ( ! isset( $_POST['orchasync_iid_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['orchasync_iid_nonce'] ) ), 'orchasync_save_internal_id' ) || ! current_user_can( 'edit_post', $variation_id ) ) {
            return;
        }
        $i = absint( $loop );
        if ( isset( $_POST['orchasync_internal_id'][ $i ] ) ) {
            update_post_meta( $variation_id, self::META_KEY, sanitize_text_field( wp_unslash( $_POST['orchasync_internal_id'][ $i ] ) ) );
        }
    }

    // ── Categories ───────────────────────────────────────────────────────────

    public static function category_add_field() {
        ?>
        <div class="form-field">
            <label for="orchasync_internal_id"><?php esc_html_e( 'External ID (OrchaSync)', 'orchasync' ); ?></label>
            <input type="text" name="orchasync_internal_id" id="orchasync_internal_id" value="" />
            <?php wp_nonce_field( 'orchasync_save_internal_id', 'orchasync_iid_nonce', false ); ?>
            <p class="description"><?php esc_html_e( 'ID of this category in the connected system, e.g. its ID in your ERP or CRM.', 'orchasync' ); ?></p>
        </div>
        <?php
    }

    public static function category_edit_field( $term ) {
        $value = get_term_meta( $term->term_id, self::META_KEY, true );
        ?>
        <tr class="form-field">
            <th scope="row"><label for="orchasync_internal_id"><?php esc_html_e( 'External ID (OrchaSync)', 'orchasync' ); ?></label></th>
            <td>
                <input type="text" name="orchasync_internal_id" id="orchasync_internal_id" value="<?php echo esc_attr( $value ); ?>" />
                <?php wp_nonce_field( 'orchasync_save_internal_id', 'orchasync_iid_nonce', false ); ?>
                <p class="description"><?php esc_html_e( 'ID of this category in the connected system, e.g. its ID in your ERP or CRM.', 'orchasync' ); ?></p>
            </td>
        </tr>
        <?php
    }

    public static function save_category_field( $term_id ) {
        if ( ! isset( $_POST['orchasync_iid_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['orchasync_iid_nonce'] ) ), 'orchasync_save_internal_id' ) || ! current_user_can( 'edit_term', $term_id ) ) {
            return;
        }
        if ( isset( $_POST['orchasync_internal_id'] ) ) {
            update_term_meta( $term_id, self::META_KEY, sanitize_text_field( wp_unslash( $_POST['orchasync_internal_id'] ) ) );
        }
    }

    // ── Users ─────────────────────────────────────────────────────────────────

    public static function user_field( $user ) {
        if ( ! current_user_can( 'edit_users' ) ) {
            return;
        }
        $value = get_user_meta( $user->ID, self::META_KEY, true );
        ?>
        <h2><?php esc_html_e( 'OrchaSync', 'orchasync' ); ?></h2>
        <table class="form-table">
            <tr>
                <th><label for="orchasync_internal_id"><?php esc_html_e( 'External ID (OrchaSync)', 'orchasync' ); ?></label></th>
                <td>
                    <input type="text" name="orchasync_internal_id" id="orchasync_internal_id" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
                    <?php wp_nonce_field( 'orchasync_save_internal_id', 'orchasync_iid_nonce', false ); ?>
                    <p class="description"><?php esc_html_e( 'ID of this customer in the connected system, e.g. their ID in your ERP or CRM.', 'orchasync' ); ?></p>
                </td>
            </tr>
        </table>
        <?php
    }

    public static function save_user_field( $user_id ) {
        if ( ! isset( $_POST['orchasync_iid_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['orchasync_iid_nonce'] ) ), 'orchasync_save_internal_id' ) || ! current_user_can( 'edit_user', $user_id ) ) {
            return;
        }
        if ( isset( $_POST['orchasync_internal_id'] ) ) {
            update_user_meta( $user_id, self::META_KEY, sanitize_text_field( wp_unslash( $_POST['orchasync_internal_id'] ) ) );
        }
    }

    // ── Orders ────────────────────────────────────────────────────────────────

    public static function register_order_meta_box() {
        $screens = [ 'shop_order', 'woocommerce_page_wc-orders' ];
        foreach ( $screens as $screen ) {
            add_meta_box(
                'orchasync_order_internal_id',
                __( 'OrchaSync External ID', 'orchasync' ),
                [ __CLASS__, 'render_order_meta_box' ],
                $screen,
                'side',
                'high'
            );
        }
    }

    public static function render_order_meta_box( $post_or_order ) {
        $order    = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
        if ( ! $order ) return;
        $value    = $order->get_meta( self::META_KEY );
        $record_id    = $order->get_meta( '_orchasync_record_id' );
        $record_loc   = $order->get_meta( '_orchasync_record_location' );
        wp_nonce_field( 'orchasync_save_order_internal_id', 'orchasync_order_id_nonce' );
        ?>
        <p>
            <label for="orchasync_internal_id"><strong><?php esc_html_e( 'External ID', 'orchasync' ); ?></strong></label><br>
            <input type="text" name="orchasync_internal_id" id="orchasync_internal_id"
                   value="<?php echo esc_attr( $value ); ?>"
                   style="width:100%" />
        </p>
        <?php if ( $record_id ) : ?>
        <p style="font-size:12px;color:#555;">
            <strong><?php esc_html_e( 'Record ID:', 'orchasync' ); ?></strong> <?php echo esc_html( $record_id ); ?>
        </p>
        <?php endif; ?>
        <?php if ( $record_loc ) : ?>
        <p style="font-size:12px;">
            <a href="<?php echo esc_url( $record_loc ); ?>" target="_blank" rel="noopener"><?php echo esc_html( sprintf( /* translators: %s: value */ __( 'Open in %s', 'orchasync' ), OrchaSync_Order_Sync::system_label( $order ) ) ); ?> &rarr;</a>
        </p>
        <?php endif; ?>
        <?php
    }

    public static function save_order_field( $order_id ) {
        if ( ! isset( $_POST['orchasync_order_id_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['orchasync_order_id_nonce'] ) ), 'orchasync_save_order_internal_id' ) ) {
            return;
        }
        if ( isset( $_POST['orchasync_internal_id'] ) ) {
            update_post_meta( $order_id, self::META_KEY, sanitize_text_field( wp_unslash( $_POST['orchasync_internal_id'] ) ) );
        }
    }

    // HPOS path
    public static function save_order_field_hpos( $order_id, $order ) {
        if ( ! isset( $_POST['orchasync_order_id_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['orchasync_order_id_nonce'] ) ), 'orchasync_save_order_internal_id' ) ) {
            return;
        }
        if ( $order && isset( $_POST['orchasync_internal_id'] ) ) {
            $order->update_meta_data( self::META_KEY, sanitize_text_field( wp_unslash( $_POST['orchasync_internal_id'] ) ) );
            $order->save_meta_data();
        }
    }
}
