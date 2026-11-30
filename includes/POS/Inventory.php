<?php
namespace WCPOS\POS;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Inventory {

    public static function init_hooks() {
        // Stock for POS orders is handled entirely by reduce_stock_batch()
        // below, so WooCommerce must not adjust it again when a POS order's
        // line items are edited in wp-admin.
        //
        // Bug fix: this used to be '__return_true' for EVERY order, which
        // also switched off WooCommerce's normal stock adjustment when staff
        // edited online orders. Now it only applies to POS orders.
        add_filter( 'woocommerce_prevent_adjust_line_item_product_stock', array( __CLASS__, 'prevent_adjust_for_pos_orders' ), 10, 2 );
    }

    /**
     * @param bool                   $prevent Current value.
     * @param \WC_Order_Item_Product $item    The line item being adjusted.
     */
    public static function prevent_adjust_for_pos_orders( $prevent, $item ) {
        if ( $prevent || ! is_object( $item ) || ! method_exists( $item, 'get_order' ) ) {
            return $prevent;
        }
        $order = $item->get_order();
        return $order && 'wc_pos_pro' === $order->get_created_via();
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
     * @return array|\WP_Error New stock level per input line index, or an
     *                         error — in which case nothing was deducted.
     */
    public static function reduce_stock_batch( array $lines, $order_id, $user_id, $user_name, $register_id, $reason = 'POS Sale', $branch_id = null ) {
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
        return $new_stock_levels;
    }

    /**
     * Bug fix: the stock quantity is written with direct SQL (to stay inside
     * the transaction), which bypasses WooCommerce. Without this, a product
     * sold down to 0 at the till still showed "In stock" online, the product
     * lookup table (used for shop filters/sorting) kept the old values, and
     * no low-stock / out-of-stock notifications or stock hooks fired.
     *
     * Runs after COMMIT. It re-reads each product fresh and saves it so
     * WooCommerce recalculates the stock status and lookup table. The stock
     * quantity itself is unchanged by the save (only changed props are
     * written), so a sale committed in between can't be overwritten.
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
     * @return array|\WP_Error [ 'new_stock' => int|null, 'stock_id' => int ]
     *                         (stock_id 0 / new_stock null when the product
     *                         doesn't track stock), or an error.
     */
    private static function deduct_line_locked( $product_id, $quantity, $order_id, $user_id, $user_name, $register_id, $reason, $branch_id ) {
        global $wpdb;

        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return new \WP_Error( 'product_not_found', sprintf( __( 'Product ID %d could not be found.', 'wc-pos-pro' ), $product_id ) );
        }

        // Bug fix: products that don't track stock used to fail with "stock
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
        if ( $branch_stock_row ) {
            $new_branch_stock = max( 0, (int) $branch_stock_row->stock_quantity - $quantity );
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
            'new_stock' => $tracks_stock ? $new_stock : null,
            'stock_id'  => $stock_id,
        );
    }
}
