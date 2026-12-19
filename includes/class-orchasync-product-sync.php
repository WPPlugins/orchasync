<?php
/**
 * Sends whole WooCommerce products to OrchaSync: simple and variable
 * products with prices, sale prices, stock, attributes, every variation
 * (its SKU, price, stock, attributes and image), images and categories.
 *
 *   product.created   a new product's first save (created in the last day and
 *                     not seen before)
 *   product.updated   any other save of the product or one of its variations,
 *                     including the first save of a product that existed
 *                     before this was turned on
 *   product.deleted   moved to the trash or deleted
 *
 * Each is ticked on its own in OrchaSync → Settings, so a site can send only
 * updates (keep existing products in step) or only new products.
 *
 * One save in the admin triggers many hooks (the product, then each
 * variation over AJAX). They are collapsed into one background job per
 * product, and the product is read when the job runs, so the event carries
 * the finished product with all its variations.
 */

defined( 'ABSPATH' ) || exit;

class OrchaSync_Product_Sync {

    const HOOK      = 'orchasync_product_job';
    const META_SENT = '_orchasync_product_sent';

    /** @var array<int, true> */
    private static $queued = [];

    public static function init() {
        add_action( self::HOOK, [ __CLASS__, 'dispatch' ], 10, 1 );

        if ( ! OrchaSync_Settings::group_enabled( 'product' ) ) {
            return;
        }
        add_action( 'woocommerce_new_product',               [ __CLASS__, 'on_product' ], 20, 1 );
        add_action( 'woocommerce_update_product',            [ __CLASS__, 'on_product' ], 20, 1 );
        add_action( 'woocommerce_new_product_variation',     [ __CLASS__, 'on_variation' ], 20, 1 );
        add_action( 'woocommerce_update_product_variation',  [ __CLASS__, 'on_variation' ], 20, 1 );
        add_action( 'woocommerce_delete_product_variation',  [ __CLASS__, 'on_variation_deleted' ], 20, 1 );
        add_action( 'wp_trash_post',                         [ __CLASS__, 'on_trash' ], 20, 1 );
        add_action( 'before_delete_post',                    [ __CLASS__, 'on_trash' ], 20, 1 );
        add_action( 'untrashed_post',                        [ __CLASS__, 'on_untrash' ], 20, 1 );
    }

    // ── Hooks ────────────────────────────────────────────────────────────────

    public static function on_product( $id ) {
        self::queue( (int) $id );
    }

    public static function on_variation( $variation_id ) {
        $parent = (int) wp_get_post_parent_id( $variation_id );
        if ( $parent ) {
            self::queue( $parent );
        }
    }

    public static function on_variation_deleted( $variation_id ) {
        // The variation is already gone here; its parent is in the cache.
        $parent = (int) wp_get_post_parent_id( $variation_id );
        if ( $parent ) {
            self::queue( $parent );
        }
    }

    public static function on_trash( $post_id ) {
        if ( get_post_type( $post_id ) !== 'product' || ! OrchaSync_Settings::event_enabled( 'product.deleted' ) ) {
            return;
        }
        $product = wc_get_product( $post_id );
        if ( ! $product || $product->get_status() === 'auto-draft' ) {
            return; // Never saved.
        }
        if ( doing_action( 'before_delete_post' ) && $product->get_status() === 'trash' ) {
            return; // Already reported when it was trashed.
        }
        delete_post_meta( $post_id, self::META_SENT );
        $payload = [
            'id'         => (int) $product->get_id(),
            'type'       => $product->get_type(),
            'name'       => $product->get_name(),
            'sku'        => (string) $product->get_sku(),
            'skus'       => self::all_skus( $product ),
            'permanent'  => doing_action( 'before_delete_post' ),
        ];
        unset( self::$queued[ (int) $post_id ] );
        // Sent now (the product may no longer exist when a job would run).
        self::send_deleted( $payload );
    }

    public static function on_untrash( $post_id ) {
        if ( get_post_type( $post_id ) === 'product' ) {
            self::queue( (int) $post_id ); // Back from the trash: sent as product.updated.
        }
    }

    // ── Queue and send ───────────────────────────────────────────────────────

    public static function queue( $id ) {
        if ( ! $id || isset( self::$queued[ $id ] ) ) {
            return;
        }
        $type = get_post_type( $id );
        if ( $type !== 'product' ) {
            return;
        }
        self::$queued[ $id ] = true;

        if ( apply_filters( 'orchasync_send_async', true, 'product' ) ) {
            if ( function_exists( 'as_enqueue_async_action' ) ) {
                if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( self::HOOK, [ $id ], 'orchasync' ) ) {
                    // A short delay lets the variations' AJAX saves finish first.
                    if ( function_exists( 'as_schedule_single_action' ) ) {
                        as_schedule_single_action( time() + 20, self::HOOK, [ $id ], 'orchasync' );
                    } else {
                        as_enqueue_async_action( self::HOOK, [ $id ], 'orchasync' );
                    }
                }
                return;
            }
            if ( ! wp_next_scheduled( self::HOOK, [ $id ] ) ) {
                wp_schedule_single_event( time() + 20, self::HOOK, [ $id ] );
            }
            return;
        }
        // Sending during the request: wait until everything in it is saved.
        if ( ! has_action( 'shutdown', [ __CLASS__, 'flush' ] ) ) {
            add_action( 'shutdown', [ __CLASS__, 'flush' ] );
        }
    }

    public static function flush() {
        foreach ( array_keys( self::$queued ) as $id ) {
            self::dispatch( $id );
        }
    }

    public static function dispatch( $id ) {
        $product = wc_get_product( $id );
        if ( ! $product || $product->get_parent_id() ) {
            return;
        }
        $status = $product->get_status();
        if ( in_array( $status, [ 'auto-draft', 'trash' ], true ) ) {
            return;
        }

        $seen    = (bool) get_post_meta( $id, self::META_SENT, true );
        $created = $product->get_date_created();
        $is_new  = ! $seen && ( ! $created || $created->getTimestamp() > time() - DAY_IN_SECONDS );
        $event   = $is_new ? 'product.created' : 'product.updated';

        if ( ! OrchaSync_Settings::event_enabled( $event ) ) {
            // Not ticked: remember the product anyway, so its next save is
            // an update (and isn't taken for a new product).
            if ( ! $seen ) {
                update_post_meta( $id, self::META_SENT, gmdate( DATE_ATOM ) );
            }
            return;
        }

        /**
         * Return false to skip sending this product (e.g. only published ones).
         *
         * @param bool       $send
         * @param WC_Product $product
         * @param string     $event
         */
        if ( ! apply_filters( 'orchasync_send_product', true, $product, $event ) ) {
            return;
        }

        $payload = apply_filters( 'orchasync_product_payload', self::build_payload( $product ), $product, $event );
        $result  = OrchaSync_API::send_order( (int) $id, OrchaSync_WP_Events::envelope( $event, $payload ), $event );

        if ( ! is_wp_error( $result ) ) {
            update_post_meta( $id, self::META_SENT, gmdate( DATE_ATOM ) );
        }
    }

    public static function send_deleted( $payload ) {
        $id = isset( $payload['id'] ) ? (int) $payload['id'] : 0;
        OrchaSync_API::send_order( $id, OrchaSync_WP_Events::envelope( 'product.deleted', (array) $payload ), 'product.deleted' );
    }

    // ── Payload ──────────────────────────────────────────────────────────────

    /** @param WC_Product $product */
    public static function build_payload( $product ) {
        $out = array_merge(
            [
                'id'                => (int) $product->get_id(),
                'type'              => $product->get_type(),
                'status'            => $product->get_status(),
                'name'              => $product->get_name(),
                'slug'              => $product->get_slug(),
                'url'               => (string) get_permalink( $product->get_id() ),
                'description'       => $product->get_description(),
                'short_description' => $product->get_short_description(),
                'currency'          => get_woocommerce_currency(),
                'catalog_visibility'=> $product->get_catalog_visibility(),
                'featured'          => $product->is_featured(),
                'categories'        => self::terms( $product->get_id(), 'product_cat' ),
                'tags'              => wp_list_pluck( self::terms( $product->get_id(), 'product_tag' ), 'name' ),
                'images'            => self::images( $product ),
                'attributes'        => self::attributes( $product ),
                'default_attributes'=> self::named_attributes( $product->get_default_attributes(), $product ),
                'external_id'       => (string) $product->get_meta( 'orchasync_internal_id' ),
                'date_created'      => $product->get_date_created() ? $product->get_date_created()->format( DATE_ATOM ) : null,
                'date_modified'     => $product->get_date_modified() ? $product->get_date_modified()->format( DATE_ATOM ) : null,
            ],
            self::sellable( $product )
        );

        if ( $product->is_type( 'variable' ) ) {
            $out['variations'] = [];
            foreach ( $product->get_children() as $child_id ) {
                $variation = wc_get_product( $child_id );
                if ( $variation && $variation->get_status() !== 'trash' ) {
                    $out['variations'][] = self::variation( $variation, $product );
                }
            }
            $prices                 = array_filter( wp_list_pluck( $out['variations'], 'price' ), 'strlen' );
            $out['price_min']       = $prices ? (string) min( $prices ) : '';
            $out['price_max']       = $prices ? (string) max( $prices ) : '';
            $out['total_stock']     = array_sum( array_map( 'intval', wp_list_pluck( $out['variations'], 'stock_quantity' ) ) );
            $out['variation_count'] = count( $out['variations'] );
        } elseif ( $product->is_type( 'grouped' ) ) {
            $out['children'] = array_map( 'intval', $product->get_children() );
        } elseif ( $product->is_type( 'external' ) ) {
            $out['external_url'] = $product->get_product_url();
            $out['button_text']  = $product->get_button_text();
        }

        return $out;
    }

    /** Fields a product and a variation share: SKU, prices, stock, shipping. */
    private static function sellable( $p ) {
        $from = $p->get_date_on_sale_from();
        $to   = $p->get_date_on_sale_to();

        return [
            'sku'               => (string) $p->get_sku(),
            'gtin'              => method_exists( $p, 'get_global_unique_id' ) ? (string) $p->get_global_unique_id() : '',
            'price'             => (string) $p->get_price( 'edit' ),
            'regular_price'     => (string) $p->get_regular_price( 'edit' ),
            'sale_price'        => (string) $p->get_sale_price( 'edit' ),
            'on_sale'           => $p->is_on_sale( 'edit' ),
            'sale_from'         => $from ? $from->format( DATE_ATOM ) : null,
            'sale_to'           => $to ? $to->format( DATE_ATOM ) : null,
            'manage_stock'      => $p->get_manage_stock() === true,
            'stock_quantity'    => $p->get_manage_stock() === true ? (int) $p->get_stock_quantity() : null,
            'stock_status'      => $p->get_stock_status(),
            'backorders'        => $p->get_backorders(),
            'tax_status'        => $p->get_tax_status(),
            'tax_class'         => $p->get_tax_class(),
            'weight'            => (string) $p->get_weight(),
            'dimensions'        => [ 'length' => (string) $p->get_length(), 'width' => (string) $p->get_width(), 'height' => (string) $p->get_height() ],
            'weight_unit'       => get_option( 'woocommerce_weight_unit' ),
            'dimension_unit'    => get_option( 'woocommerce_dimension_unit' ),
            'shipping_class'    => $p->get_shipping_class(),
            'virtual'           => $p->is_virtual(),
            'downloadable'      => $p->is_downloadable(),
        ];
    }

    /** @param WC_Product_Variation $v */
    private static function variation( $v, $parent ) {
        $image_id = (int) $v->get_image_id( 'edit' );

        return array_merge(
            [
                'id'          => (int) $v->get_id(),
                'status'      => $v->get_status(),
                'description' => $v->get_description(),
                'attributes'  => self::named_attributes( $v->get_attributes(), $parent ),
                'image'       => $image_id ? self::image( $image_id, 0 ) : null,
                'external_id' => (string) $v->get_meta( 'orchasync_internal_id' ),
            ],
            self::sellable( $v )
        );
    }

    /** Main image first, then the gallery. */
    private static function images( $product ) {
        $ids = array_filter( array_merge( [ (int) $product->get_image_id() ], array_map( 'intval', $product->get_gallery_image_ids() ) ) );
        $out = [];
        foreach ( array_values( array_unique( $ids ) ) as $pos => $id ) {
            $img = self::image( $id, $pos );
            if ( $img ) {
                $out[] = $img;
            }
        }
        return $out;
    }

    private static function image( $id, $position ) {
        $url = wp_get_attachment_url( $id );
        if ( ! $url ) {
            return null;
        }
        return [
            'id'       => (int) $id,
            'url'      => $url,
            'alt'      => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
            'name'     => get_the_title( $id ),
            'position' => (int) $position,
        ];
    }

    /** The product's attributes with their human names and options. */
    private static function attributes( $product ) {
        $out = [];
        foreach ( $product->get_attributes() as $key => $attr ) {
            if ( ! $attr instanceof WC_Product_Attribute ) {
                continue;
            }
            $options = $attr->is_taxonomy()
                ? wp_list_pluck( $attr->get_terms() ?: [], 'name' )
                : $attr->get_options();
            $out[] = [
                'name'      => wc_attribute_label( $attr->get_name(), $product ),
                'slug'      => $key,
                'options'   => array_values( array_map( 'strval', (array) $options ) ),
                'variation' => $attr->get_variation(),
                'visible'   => $attr->get_visible(),
                'position'  => (int) $attr->get_position(),
            ];
        }
        return $out;
    }

    /**
     * pa_size => 'medium' becomes 'Size' => 'Medium'. An empty value on a
     * variation means "any".
     */
    private static function named_attributes( array $attrs, $product ) {
        $out = [];
        foreach ( $attrs as $key => $value ) {
            $name = wc_attribute_label( $key, $product );
            if ( $value !== '' && taxonomy_exists( $key ) ) {
                $term  = get_term_by( 'slug', $value, $key );
                $value = $term ? $term->name : $value;
            }
            $out[ $name ] = (string) $value;
        }
        return (object) $out;
    }

    private static function terms( $id, $tax ) {
        $terms = get_the_terms( $id, $tax );
        if ( ! $terms || is_wp_error( $terms ) ) {
            return [];
        }
        return array_map( function ( $t ) {
            return [ 'id' => (int) $t->term_id, 'name' => $t->name, 'slug' => $t->slug ];
        }, array_values( $terms ) );
    }

    private static function all_skus( $product ) {
        $skus = array_filter( [ (string) $product->get_sku() ] );
        if ( $product->is_type( 'variable' ) ) {
            foreach ( $product->get_children() as $child ) {
                $sku = (string) get_post_meta( $child, '_sku', true );
                if ( $sku !== '' ) {
                    $skus[] = $sku;
                }
            }
        }
        return array_values( array_unique( $skus ) );
    }
}
