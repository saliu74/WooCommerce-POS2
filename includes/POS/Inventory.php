<?php
namespace WCPOS\POS;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Inventory {

    /** Order meta set on POS orders whose items carry WooCommerce's _reduced_stock markers (v1.9.5+). */
    const MARKERS_META = '_wc_pos_stock_markers';

    /** Item meta: quantity taken from the branch allocation, so it can be put back on cancel. */
    const BRANCH_REDUCED_META = '_wc_pos_branch_reduced';

    /** Quantities about to be returned by WooCommerce, captured per order before it deletes the markers. */
    private static $pending_restore = array();

    public static function init_hooks() {
        // WooCommerce must not adjust stock for POS line items it has no
        // record of (older POS orders), or it would deduct them a second time.
        add_filter( 'woocommerce_prevent_adjust_line_item_product_stock', array( __CLASS__, 'prevent_adjust_for_pos_orders' ), 10, 2 );

        // WooCommerce returns stock on cancel / pending payment (priority 10)
        // and deducts it again if the order is reopened. Keep branch stock
        // and the inventory log in step with that.
        add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'before_wc_restore' ), 5, 2 );
        add_action( 'woocommerce_order_status_pending', array( __CLASS__, 'before_wc_restore' ), 5, 2 );
        add_action( 'woocommerce_restore_order_stock', array( __CLASS__, 'after_wc_restore' ) );
        add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'after_wc_reduce' ) );
    }

    /**
     * Blocks WooCommerce's stock adjustment on wp-admin line-item edits only
     * for POS items it has no _reduced_stock record of. Orders from v1.9.5 on
     * carry the markers, so WooCommerce can adjust them like any other order.
     *
     * @param bool                   $prevent Current value.
     * @param \WC_Order_Item_Product $item    The line item being adjusted.
     */
    public static function prevent_adjust_for_pos_orders( $prevent, $item ) {
        if ( $prevent || ! is_object( $item ) || ! method_exists( $item, 'get_order' ) ) {
            return $prevent;
        }
        $order = $item->get_order();
        if ( ! self::is_pos_order( $order ) || 'yes' === $order->get_meta( self::MARKERS_META ) ) {
            return false;
        }
        return '' === (string) $item->get_meta( '_reduced_stock' );
    }

    /** @param mixed $order */
    public static function is_pos_order( $order ) {
        return is_object( $order ) && method_exists( $order, 'get_created_via' ) && 'wc_pos_pro' === $order->get_created_via();
    }

    /**
     * Records a POS sale's deduction the way WooCommerce records its own:
     * _reduced_stock on each stock-tracked item, the order's "stock reduced"
     * flag, and a "Stock levels reduced" note.
     *
     * @param \WC_Order $order
     * @param array     $lines   Lines passed to reduce_stock_batch(), each with an 'item'.
     * @param array     $details Per-line details filled in by reduce_stock_batch().
     */
    public static function mark_order_stock_reduced( $order, array $lines, array $details ) {
        $changes = array();

        foreach ( $lines as $index => $line ) {
            $item = $line['item'] ?? null;
            $d    = $details[ $index ] ?? null;
            if ( ! $item || ! $d ) {
                continue;
            }
            if ( null !== $d['new_stock'] ) {
                $item->update_meta_data( '_reduced_stock', (int) $line['quantity'] );
                $changes[] = sprintf( '%s %d&rarr;%d', $item->get_name(), $d['previous_stock'], $d['new_stock'] );
            }
            if ( $d['branch_qty'] > 0 ) {
                $item->update_meta_data( self::BRANCH_REDUCED_META, (int) $d['branch_qty'] );
            }
            $item->save();
        }

        $order->update_meta_data( self::MARKERS_META, 'yes' );
        $order->get_data_store()->set_stock_reduced( $order->get_id(), true );
        // Also set it on the object, so a later save of this same object
        // can't write the old "not reduced" value back.
        if ( method_exists( $order, 'set_order_stock_reduced' ) ) {
            $order->set_order_stock_reduced( true );
        }

        if ( $changes ) {
            $order->add_order_note( __( 'Stock levels reduced:', 'wc-pos-pro' ) . ' ' . implode( ', ', $changes ) );
        }
    }

    /**
     * Runs just before WooCommerce returns stock on cancel / pending payment.
     * Captures what it's about to return (it deletes the markers as it goes),
     * and for POS orders made before v1.9.5, which have no markers, adds them
     * from the POS inventory log so the stock taken at the till comes back.
     *
     * @param int            $order_id
     * @param \WC_Order|null $order
     */
    public static function before_wc_restore( $order_id, $order = null ) {
        $order = $order ?: wc_get_order( $order_id );
        if ( ! self::is_pos_order( $order ) || ! $order->get_data_store()->get_stock_reduced( $order->get_id() ) ) {
            return;
        }

        $has_markers = false;
        foreach ( $order->get_items() as $item ) {
            if ( '' !== (string) $item->get_meta( '_reduced_stock' ) ) {
                $has_markers = true;
                break;
            }
        }
        if ( ! $has_markers && 'yes' !== $order->get_meta( self::MARKERS_META ) ) {
            self::add_markers_from_log( $order );
        }

        $pending = array();
        foreach ( $order->get_items() as $item_id => $item ) {
            $qty = (int) $item->get_meta( '_reduced_stock' );
            if ( $qty > 0 ) {
                $pending[ $item_id ] = $qty;
            }
        }
        self::$pending_restore[ $order->get_id() ] = $pending;
    }

    /**
     * Adds _reduced_stock to an older POS order's items from the inventory
     * log rows written when it was sold, capped at each item's quantity.
     *
     * @param \WC_Order $order
     */
    private static function add_markers_from_log( $order ) {
        global $wpdb;

        $refs = array_filter( array( (string) $order->get_meta( '_wc_pos_order_id' ), 'ORD-' . $order->get_id() ) );
        $placeholders = implode( ',', array_fill( 0, count( $refs ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT product_id, variation_id, quantity_change, reason FROM {$wpdb->prefix}wc_pos_inventory_logs
             WHERE action = 'sale' AND reference_id IN ({$placeholders})",
            ...array_values( $refs )
        ), ARRAY_A );

        $items = array();
        foreach ( $order->get_items() as $item_id => $item ) {
            $product = $item->get_product();
            $items[ $item_id ] = array(
                'product_id'    => (int) $item->get_product_id(),
                'variation_id'  => (int) $item->get_variation_id(),
                'quantity'      => (int) $item->get_quantity(),
                'manages_stock' => $product && $product->managing_stock(),
            );
        }

        $markers = self::markers_from_log( $items, (array) $rows );
        if ( ! $markers ) {
            return;
        }

        $names = array();
        foreach ( $markers as $item_id => $qty ) {
            $item = $order->get_item( $item_id );
            $item->update_meta_data( '_reduced_stock', $qty );
            $item->save();
            $names[] = $item->get_name() . ' &times;' . $qty;
        }
        $order->add_order_note(
            __( 'POS: this order was sold before stock markers were recorded. Stock taken at the till was read from the POS inventory log so it can be returned:', 'wc-pos-pro' )
            . ' ' . implode( ', ', $names )
        );
    }

    /**
     * Works out _reduced_stock per item from inventory log rows. Pure, so it
     * can be unit-tested.
     *
     * @param array $items Item ID => product_id, variation_id, quantity, manages_stock.
     * @param array $rows  Log rows: product_id, variation_id, quantity_change, reason.
     * @return array Item ID => quantity deducted at the till.
     */
    public static function markers_from_log( array $items, array $rows ) {
        $logged = array();
        foreach ( $rows as $row ) {
            if ( false !== strpos( (string) ( $row['reason'] ?? '' ), 'stock not tracked' ) ) {
                continue;
            }
            $key            = (int) $row['product_id'] . ':' . (int) $row['variation_id'];
            $logged[ $key ] = ( $logged[ $key ] ?? 0 ) - (int) $row['quantity_change'];
        }

        $markers = array();
        foreach ( $items as $item_id => $item ) {
            if ( empty( $item['manages_stock'] ) ) {
                continue;
            }
            $key = (int) $item['product_id'] . ':' . (int) $item['variation_id'];
            $qty = min( (int) $item['quantity'], max( 0, $logged[ $key ] ?? 0 ) );
            if ( $qty > 0 ) {
                $markers[ $item_id ] = $qty;
                $logged[ $key ]     -= $qty; // Two lines of the same product share the logged total.
            }
        }
        return $markers;
    }

    /**
     * After WooCommerce has returned stock: put back the branch allocation
     * and log what came back.
     *
     * @param \WC_Order $order
     */
    public static function after_wc_restore( $order ) {
        if ( ! self::is_pos_order( $order ) ) {
            return;
        }
        $returned = self::$pending_restore[ $order->get_id() ] ?? array();
        unset( self::$pending_restore[ $order->get_id() ] );

        foreach ( $order->get_items() as $item_id => $item ) {
            $branch_qty = (int) $item->get_meta( self::BRANCH_REDUCED_META );
            if ( $branch_qty > 0 ) {
                self::change_branch_stock( $order, $item, $branch_qty );
                $item->delete_meta_data( self::BRANCH_REDUCED_META );
                $item->save();
            }
            if ( ! empty( $returned[ $item_id ] ) ) {
                self::log_order_movement( $order, $item, (int) $returned[ $item_id ], 'restock', __( 'Order cancelled / set to pending payment', 'wc-pos-pro' ) );
            }
        }
    }

    /**
     * After WooCommerce has deducted stock again for a reopened POS order:
     * take the branch allocation again and log it.
     *
     * @param \WC_Order $order
     */
    public static function after_wc_reduce( $order ) {
        if ( ! self::is_pos_order( $order ) ) {
            return;
        }
        // Older POS orders never had their branch stock returned, so only
        // orders with markers have their branch allocation taken again.
        $with_branch = 'yes' === $order->get_meta( self::MARKERS_META );

        foreach ( $order->get_items() as $item ) {
            $qty = (int) $item->get_meta( '_reduced_stock' );
            if ( $qty <= 0 ) {
                continue;
            }
            if ( $with_branch && ! $item->get_meta( self::BRANCH_REDUCED_META ) ) {
                $taken = self::change_branch_stock( $order, $item, -$qty );
                if ( $taken > 0 ) {
                    $item->update_meta_data( self::BRANCH_REDUCED_META, $taken );
                    $item->save();
                }
            }
            self::log_order_movement( $order, $item, -$qty, 'sale', __( 'Order reopened', 'wc-pos-pro' ) );
        }
    }

    /**
     * Adds (positive) or takes (negative) branch stock for an order item,
     * if the order's branch has an allocation for that product.
     *
     * @return int Quantity actually moved (always positive), 0 if no allocation.
     */
    private static function change_branch_stock( $order, $item, $change ) {
        global $wpdb;
        $branch_id = (string) $order->get_meta( '_wc_pos_branch_id' );
        if ( '' === $branch_id ) {
            return 0;
        }
        $table = $wpdb->prefix . 'wc_pos_branch_stock';
        $row   = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, stock_quantity FROM {$table} WHERE branch_id = %s AND product_id = %d AND variation_id = %d",
            $branch_id, (int) $item->get_product_id(), (int) $item->get_variation_id()
        ) );
        if ( ! $row ) {
            return 0;
        }
        $moved = $change > 0 ? $change : min( -$change, max( 0, (int) $row->stock_quantity ) );
        if ( $moved <= 0 ) {
            return 0;
        }
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET stock_quantity = stock_quantity + %d WHERE id = %d",
            $change > 0 ? $moved : -$moved,
            $row->id
        ) );
        return $moved;
    }

    /** Writes an inventory log row for a stock change WooCommerce made on a POS order. */
    private static function log_order_movement( $order, $item, $change, $action, $reason ) {
        global $wpdb;
        $product   = $item->get_product();
        $holder    = $product && $product->managing_stock() ? wc_get_product( $product->get_stock_managed_by_id() ) : null;
        $new_stock = $holder ? (int) $holder->get_stock_quantity() : 0;
        $user      = wp_get_current_user();

        $wpdb->insert(
            $wpdb->prefix . 'wc_pos_inventory_logs',
            array(
                'id'              => 'INV-' . wp_generate_uuid4(),
                'branch_id'       => (string) $order->get_meta( '_wc_pos_branch_id' ),
                'product_id'      => (int) $item->get_product_id(),
                'variation_id'    => (int) $item->get_variation_id(),
                'product_name'    => $item->get_name(),
                'sku'             => $product ? $product->get_sku() : '',
                'action'          => $action,
                'quantity_change' => $change,
                'previous_stock'  => $new_stock - $change,
                'new_stock'       => $new_stock,
                'reference_id'    => (string) $order->get_meta( '_wc_pos_order_id' ) ?: 'ORD-' . $order->get_id(),
                'user_id'         => (int) $user->ID,
                'user_name'       => $user->ID ? ( $user->display_name ?: $user->user_login ) : 'system',
                'register_id'     => (string) $order->get_meta( '_wc_pos_register_id' ),
                'reason'          => $reason,
                'created_at'      => current_time( 'mysql', true ),
            )
        );
    }

    /**
     * Atomically reduces product stock with database row locking.
     * Prevents race conditions during simultaneous sales.
     *
     * @param int         $product_id   Product or variation ID being sold.
     * @param int         $quantity     Quantity sold.
     * @param string      $order_id     POS/WC order reference for the audit log.
     * @param int         $user_id      Cashier user ID.
     * @param string      $user_name    Cashier display name.
     * @param string      $register_id  Register identifier.
     * @param string      $reason       Audit log reason text.
     * @param string|null $branch_id    Multi-branch feature: optional branch this
     *                                  sale belongs to. When a wc_pos_branch_stock
     *                                  row exists for this product at this branch,
     *                                  that row is checked and deducted alongside
     *                                  the global WooCommerce stock, inside the
     *                                  same transaction/lock. Products that have
     *                                  never had branch-specific stock allocated
     *                                  fall through to the original global-only
     *                                  behavior — this is fully backward compatible
     *                                  with single-location stores.
     */
    public static function reduce_stock_atomic( $product_id, $quantity, $order_id, $user_id, $user_name, $register_id, $reason = 'POS Sale', $branch_id = null ) {
        $result = self::reduce_stock_batch(
            array( array( 'product_id' => $product_id, 'quantity' => $quantity ) ),
            $order_id, $user_id, $user_name, $register_id, $reason, $branch_id
        );

        return is_wp_error( $result ) ? $result : reset( $result );
    }

    /**
     * Deducts stock for every line of a sale inside ONE database transaction:
     * either every line is deducted, or none is. Previously each line ran in
     * its own committed transaction, so a failure on a later line left the
     * earlier lines' stock deducted for an order that was then cancelled.
     *
     * Rows are locked (SELECT ... FOR UPDATE) in ascending product ID order
     * so two concurrent sales touching the same products can't deadlock.
     *
     * @param array $lines List of [ 'product_id' => int, 'quantity' => int ],
     *                     where product_id is the product or variation sold.
     *                     Other params as reduce_stock_atomic().
     * @param array|null $details Filled with per-line new_stock, previous_stock,
     *                          stock_id and branch_qty (by input line index).
     * @return array|\WP_Error New stock level per input line index, or an
     *                         error — in which case nothing was deducted.
     */
    public static function reduce_stock_batch( array $lines, $order_id, $user_id, $user_name, $register_id, $reason = 'POS Sale', $branch_id = null, &$details = null ) {
        global $wpdb;

        if ( empty( $lines ) ) {
            return array();
        }

        foreach ( $lines as $line ) {
            if ( (int) ( $line['quantity'] ?? 0 ) <= 0 ) {
                return new \WP_Error( 'invalid_qty', __( 'Stock deduction quantity must be greater than zero.', 'wc-pos-pro' ) );
            }
        }

        // Lock in a consistent order (by the post that actually holds the
        // stock) to avoid deadlocks between concurrent sales.
        $sort_keys = array();
        foreach ( $lines as $index => $line ) {
            $p                   = wc_get_product( (int) $line['product_id'] );
            $sort_keys[ $index ] = ( $p && $p->managing_stock() ) ? (int) $p->get_stock_managed_by_id() : (int) $line['product_id'];
        }
        $lock_order = array_keys( $lines );
        usort( $lock_order, function ( $a, $b ) use ( $sort_keys ) {
            return $sort_keys[ $a ] <=> $sort_keys[ $b ];
        } );

        $new_stock_levels = array();
        $touched_ids      = array();
        $line_details     = array();

        $wpdb->query( 'START TRANSACTION' );

        try {
            foreach ( $lock_order as $index ) {
                $result = self::deduct_line_locked(
                    (int) $lines[ $index ]['product_id'],
                    (int) $lines[ $index ]['quantity'],
                    $order_id, $user_id, $user_name, $register_id, $reason, $branch_id
                );

                if ( is_wp_error( $result ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return $result;
                }

                $new_stock_levels[ $index ] = $result['new_stock'];
                $line_details[ $index ]     = $result;
                if ( $result['stock_id'] ) {
                    $touched_ids[] = $result['stock_id'];
                }
            }

            $wpdb->query( 'COMMIT' );
        } catch ( \Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );
            return new \WP_Error( 'inventory_exception', $e->getMessage() );
        }

        self::sync_woocommerce_stock_state( array_unique( $touched_ids ) );

        ksort( $new_stock_levels );
        $details = $line_details;
        return $new_stock_levels;
    }

    /**
     * Stock is written with direct SQL inside the transaction, bypassing
     * WooCommerce. After COMMIT, re-save each product so WooCommerce updates
     * its stock status, lookup table, notifications and stock hooks. The
     * save only writes changed props, so it can't overwrite a newer sale.
     *
     * @param int[] $stock_ids IDs of the posts whose _stock was changed.
     */
    private static function sync_woocommerce_stock_state( array $stock_ids ) {
        foreach ( $stock_ids as $stock_id ) {
            clean_post_cache( $stock_id );
            wc_delete_product_transients( $stock_id );

            $product = wc_get_product( $stock_id );
            if ( ! $product ) {
                continue;
            }

            try {
                $product->validate_props(); // Derives stock status from quantity.
                $product->save();

                if ( $product->is_type( 'variation' ) ) {
                    do_action( 'woocommerce_variation_set_stock', $product );
                    \WC_Product_Variable::sync( $product->get_parent_id() );
                } else {
                    do_action( 'woocommerce_product_set_stock', $product );
                }
            } catch ( \Throwable $e ) {
                // The sale and stock deduction are already committed; a
                // failure here only affects derived data, so log and carry on.
                if ( function_exists( 'wc_get_logger' ) ) {
                    wc_get_logger()->warning(
                        sprintf( 'Stock status sync failed for product %d: %s', $stock_id, $e->getMessage() ),
                        array( 'source' => 'wc-pos-pro' )
                    );
                }
            }
        }
    }

    /**
     * Checks and deducts one line. Must be called inside an open transaction;
     * never commits or rolls back itself — reduce_stock_batch() does that.
     *
     * @return array|\WP_Error [ 'new_stock' => int|null, 'previous_stock' => int,
     *                         'stock_id' => int, 'branch_qty' => int ]
     *                         (stock_id 0 / new_stock null when the product
     *                         doesn't track stock), or an error.
     */
    private static function deduct_line_locked( $product_id, $quantity, $order_id, $user_id, $user_name, $register_id, $reason, $branch_id ) {
        global $wpdb;

        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return new \WP_Error( 'product_not_found', sprintf( __( 'Product ID %d could not be found.', 'wc-pos-pro' ), $product_id ) );
        }

        // Products that don't track stock used to fail with "stock
        // record not found" (no _stock row) or get a meaningless negative
        // _stock written. They're now sold without touching global stock.
        // Variations whose stock is managed at the parent level are deducted
        // from the parent, which is where WooCommerce keeps that stock.
        $tracks_stock  = $product->managing_stock();
        $stock_id      = $tracks_stock ? (int) $product->get_stock_managed_by_id() : 0;
        $current_stock = 0;

        if ( $tracks_stock ) {
            // Pessimistic lock on WooCommerce stock meta.
            $stock_row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock' FOR UPDATE",
                    $stock_id
                )
            );

            if ( ! $stock_row ) {
                return new \WP_Error( 'missing_stock', __( 'Product stock record not found.', 'wc-pos-pro' ) );
            }

            $current_stock = (int) $stock_row->meta_value;
        }

        // Determine whether $product_id is a variation or a simple product,
        // so both the audit log and branch-stock lookups use the correct
        // parent/variation ID pairing (wc_pos_branch_stock keys on the
        // parent product_id + a separate variation_id column).
        $is_variation     = $product && $product->is_type( 'variation' );
        $log_product_id   = $is_variation ? $product->get_parent_id() : $product_id;
        $log_variation_id = $is_variation ? $product_id : 0;

        // --- Multi-branch: check + lock branch-specific stock, if allocated ---
        $branch_stock_row   = null;
        $branch_stock_table = $wpdb->prefix . 'wc_pos_branch_stock';

        if ( $branch_id ) {
            $branch_stock_row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, stock_quantity FROM {$branch_stock_table}
                 WHERE branch_id = %s AND product_id = %d AND variation_id = %d FOR UPDATE",
                $branch_id, $log_product_id, $log_variation_id
            ) );
        }

        if ( $branch_stock_row && $product && $product->managing_stock() && ! $product->backorders_allowed() ) {
            if ( (int) $branch_stock_row->stock_quantity < $quantity ) {
                return new \WP_Error(
                    'insufficient_branch_stock',
                    sprintf(
                        /* translators: 1: product name, 2: available branch stock, 3: requested quantity */
                        __( 'Insufficient stock for %1$s at this branch. Available: %2$d, Requested: %3$d', 'wc-pos-pro' ),
                        $product->get_name(),
                        (int) $branch_stock_row->stock_quantity,
                        $quantity
                    )
                );
            }
        }

        // Check global stock sufficiency (unchanged from original behavior —
        // global stock is always deducted regardless of branch allocation,
        // since it represents the company-wide total).
        if ( $product && $product->managing_stock() && ! $product->backorders_allowed() ) {
            if ( $current_stock < $quantity ) {
                return new \WP_Error(
                    'insufficient_stock',
                    sprintf( __( 'Insufficient stock for product %s. Available: %d, Requested: %d', 'wc-pos-pro' ), $product->get_name(), $current_stock, $quantity )
                );
            }
        }

        $new_stock = $tracks_stock ? $current_stock - $quantity : 0;

        if ( $tracks_stock ) {
            // Update stock directly via $wpdb to stay inside the transaction.
            // wc_update_product_stock() would trigger WC hooks that can issue
            // their own queries and implicitly commit the transaction; WC's
            // derived state is refreshed after COMMIT instead (see
            // sync_woocommerce_stock_state()).
            $updated = $wpdb->update(
                $wpdb->postmeta,
                array( 'meta_value' => $new_stock ),
                array( 'post_id' => $stock_id, 'meta_key' => '_stock' ),
                array( '%d' ),
                array( '%d', '%s' )
            );

            if ( false === $updated ) {
                return new \WP_Error( 'stock_update_failed', __( 'Failed to update product stock.', 'wc-pos-pro' ) );
            }
        }

        // Deduct the branch-specific allocation too, if one exists.
        $branch_qty = 0;
        if ( $branch_stock_row ) {
            $new_branch_stock = max( 0, (int) $branch_stock_row->stock_quantity - $quantity );
            $branch_qty       = (int) $branch_stock_row->stock_quantity - $new_branch_stock;
            $branch_updated   = $wpdb->update(
                $branch_stock_table,
                array( 'stock_quantity' => $new_branch_stock ),
                array( 'id' => $branch_stock_row->id ),
                array( '%d' ),
                array( '%d' )
            );

            if ( false === $branch_updated ) {
                return new \WP_Error( 'branch_stock_update_failed', __( 'Failed to update branch stock.', 'wc-pos-pro' ) );
            }
        }

        // Record Immutable Inventory Audit Log.
        $log_table = $wpdb->prefix . 'wc_pos_inventory_logs';
        $wpdb->insert(
            $log_table,
            array(
                'id'               => 'INV-' . wp_generate_uuid4(),
                'branch_id'        => $branch_id ?: '',
                'product_id'       => $log_product_id,
                'variation_id'     => $log_variation_id,
                'product_name'     => $product ? $product->get_name() : 'Unknown Product',
                'sku'              => $product ? $product->get_sku() : '',
                'action'           => 'sale',
                'quantity_change'  => -$quantity,
                'previous_stock'   => $current_stock,
                'new_stock'        => $new_stock,
                'reference_id'     => $order_id,
                'user_id'          => $user_id,
                'user_name'        => $user_name,
                'register_id'      => $register_id,
                'reason'           => $tracks_stock ? $reason : $reason . ' (stock not tracked)',
                'created_at'       => current_time( 'mysql', true )
            )
        );

        return array(
            'new_stock'      => $tracks_stock ? $new_stock : null,
            'previous_stock' => $current_stock,
            'stock_id'       => $stock_id,
            'branch_qty'     => $branch_qty,
        );
    }
}
