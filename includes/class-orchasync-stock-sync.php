<?php
/**
 * Sends stock changes to OrchaSync, so other sales channels (Amazon, and any
 * store OrchaSync connects) can follow WooCommerce's stock.
 *
 * Off unless "Stock Sync" is ticked in OrchaSync → Settings. Every change of
 * a product's or variation's stock is queued once per request (an order with
 * three lines of one SKU sends one event) and sent in the background.
 *
 * The event name replaces the listener field's value ("product.stock_changed"),
 * so OrchaSync can start the flows for stock and not those for orders.
 */

defined( 'ABSPATH' ) || exit;

class OrchaSync_Stock_Sync {

    const EVENT = 'product.stock_changed';

    /** @var array<int, true> products already queued in this request */
    private static $queued = [];

    public static function init() {
        add_action( 'woocommerce_product_set_stock',   [ __CLASS__, 'on_set_stock' ], 20, 1 );
        add_action( 'woocommerce_variation_set_stock', [ __CLASS__, 'on_set_stock' ], 20, 1 );
        add_action( 'orchasync_send_stock',                  [ __CLASS__, 'dispatch' ], 10, 1 );
    }

    /** @param WC_Product $product */
    public static function on_set_stock( $product ) {
        if ( ! OrchaSync_Settings::is_product_sync_enabled() || ! $product || ! $product->managing_stock() ) {
            return;
        }
        $id = (int) $product->get_id();
        if ( isset( self::$queued[ $id ] ) ) {
            return;
        }
        self::$queued[ $id ] = true;

        if ( function_exists( 'as_enqueue_async_action' ) && apply_filters( 'orchasync_sync_async', true, $id, self::EVENT ) ) {
            // The stock is read when the job runs, so a burst of changes sends the latest figure.
            if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( 'orchasync_send_stock', [ $id ], 'orchasync' ) ) {
                as_enqueue_async_action( 'orchasync_send_stock', [ $id ], 'orchasync' );
            }
            return;
        }
        self::dispatch( $id );
    }

    public static function dispatch( $product_id ) {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return;
        }
        OrchaSync_API::send_order( 0, self::build_payload( $product ), 'stock_changed' );
    }

    /** @param WC_Product $product */
    public static function build_payload( $product ) {
        $payload = [
            'source'         => 'woocommerce',
            'event_type'     => self::EVENT,
            'product_id'     => (int) $product->get_id(),
            'parent_id'      => (int) $product->get_parent_id(),
            'sku'            => (string) $product->get_sku(),
            'name'           => $product->get_name(),
            'stock_quantity' => (int) $product->get_stock_quantity(),
            'stock_status'   => $product->get_stock_status(),
            'date_modified'  => $product->get_date_modified() ? $product->get_date_modified()->format( DATE_ATOM ) : '',
        ];

        // The listener field carries the event name OrchaSync routes on.
        $listener = OrchaSync_Settings::get_listener_field();
        foreach ( array_keys( $listener ) as $key ) {
            $payload[ $key ] = self::EVENT;
        }

        return apply_filters( 'orchasync_stock_payload', $payload, $product );
    }
}
