<?php
namespace WCPOS\Orders;

use WCPOS\POS\Inventory;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SalesEngine {

    public static function init_hooks() {
        // Orders now land in "processing" rather than auto-completing (see
        // create_pos_order()), so the post-sale note/hook fires on that
        // transition instead of on "completed".
        add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_order_reached_processing' ) );

        // Surface the POS terminal reference on the admin order
        // screen so office staff can see it without digging through order meta.
        add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'render_terminal_reference_admin' ) );

        // VAT editing on On Hold POS orders in wp-admin (see record_tax_on_lines()).
        add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_restore_vat_action' ), 10, 2 );
        add_action( 'woocommerce_order_action_wc_pos_restore_line_vat', array( __CLASS__, 'restore_line_vat' ) );
        add_action( 'woocommerce_order_after_calculate_totals', array( __CLASS__, 'sync_tax_meta_after_admin_edit' ), 10, 2 );
    }

    /**
     * Show the captured POS terminal/payment reference on the wp-admin order
     * edit screen, just under the billing address block.
     *
     * @param \WC_Order $order
     */
    public static function render_terminal_reference_admin( $order ) {
        $ref = $order->get_meta( '_wc_pos_terminal_reference' );
        if ( $ref ) {
            echo '<p><strong>' . esc_html__( 'POS Terminal Reference:', 'wc-pos-pro' ) . '</strong><br>' . esc_html( $ref ) . '</p>';
        }
    }

    public static function create_pos_order( $payload ) {
        // Multi-branch feature build-out: which branch this sale belongs to.
        // Defaults to the seeded "default" branch so existing single-location
        // callers (or any request sent before the frontend has a branch
        // selector) keep working unchanged.
        $branch_id = sanitize_text_field( $payload['branchId'] ?? 'default' );

        // --- Input validation ---
        if ( empty( $payload['items'] ) || ! is_array( $payload['items'] ) ) {
            return new \WP_Error( 'empty_cart', __( 'Cannot process order with empty items list.', 'wc-pos-pro' ) );
        }

        // Enforce a sane maximum to prevent runaway inserts.
        if ( count( $payload['items'] ) > 200 ) {
            return new \WP_Error( 'too_many_items', __( 'Order exceeds maximum item count of 200.', 'wc-pos-pro' ) );
        }

        foreach ( $payload['items'] as $idx => $item_data ) {
            $qty = intval( $item_data['quantity'] ?? 0 );
            if ( $qty <= 0 || $qty > 9999 ) {
                return new \WP_Error(
                    'invalid_quantity',
                    sprintf( __( 'Item #%d has an invalid quantity (%d). Must be 1–9999.', 'wc-pos-pro' ), $idx + 1, $qty )
                );
            }
            $unit_price = floatval( $item_data['unitPrice'] ?? -1 );
            if ( $unit_price < 0 ) {
                return new \WP_Error(
                    'invalid_price',
                    sprintf( __( 'Item #%d has a missing or negative unit price.', 'wc-pos-pro' ), $idx + 1 )
                );
            }
            $line_discount = floatval( $item_data['discountTotal'] ?? 0 );
            if ( $line_discount < 0 || $line_discount > ( $unit_price * $qty ) + 0.005 ) {
                return new \WP_Error(
                    'invalid_discount',
                    sprintf( __( 'Item #%d has a discount that is negative or larger than the line total.', 'wc-pos-pro' ), $idx + 1 )
                );
            }
            if ( empty( $item_data['productId'] ) || intval( $item_data['productId'] ) <= 0 ) {
                return new \WP_Error(
                    'invalid_product',
                    sprintf( __( 'Item #%d is missing a valid product ID.', 'wc-pos-pro' ), $idx + 1 )
                );
            }
        }

        // --- Idempotency check: prevent duplicate order submission ---
        $idempotency_key = sanitize_text_field( $payload['idempotencyKey'] ?? '' );
        if ( $idempotency_key ) {
            // Only a completed sale counts as "already done" — a cancelled
            // attempt (e.g. stock ran out) must not be replayed as success.
            $existing_order = self::find_order_by_idempotency_key( $idempotency_key );
            if ( $existing_order ) {
                return $existing_order;
            }

            // Two identical requests arriving together (a double-tap, or a
            // retry while the first is still running) would both pass the
            // check above. Only one request can hold this lock; the other is
            // told to wait. The lock is released when this request finishes.
            $lock_name = 'wc_pos_checkout_lock_' . md5( $idempotency_key );
            if ( ! self::acquire_lock( $lock_name, 120 ) ) {
                return new \WP_Error(
                    'checkout_in_progress',
                    __( 'This sale is already being processed. Wait a moment, then check Order History before trying again.', 'wc-pos-pro' )
                );
            }

            try {
                // Re-check now that the lock is held: the other request may
                // have finished between the first check and taking the lock.
                $existing_order = self::find_order_by_idempotency_key( $idempotency_key );
                if ( $existing_order ) {
                    return $existing_order;
                }
                return self::create_pos_order_unlocked( $payload, $branch_id, $idempotency_key );
            } finally {
                self::release_lock( $lock_name );
            }
        }

        return self::create_pos_order_unlocked( $payload, $branch_id, $idempotency_key );
    }

    /**
     * Take a short-lived lock stored as a row in the options table.
     * INSERT IGNORE on the unique option_name is atomic, unlike add_option()
     * (which uses ON DUPLICATE KEY UPDATE and can let two callers "win").
     * A lock older than $ttl seconds is treated as abandoned and taken over
     * with a compare-and-swap UPDATE, so only one caller can take it over.
     */
    private static function acquire_lock( $name, $ttl ) {
        global $wpdb;
        $now = time();

        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name, (string) $now
        ) );
        if ( $inserted ) {
            return true;
        }

        $locked_at = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $name
        ) );
        if ( null === $locked_at ) {
            // Released between our insert and this read — try once more.
            return (bool) $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name, (string) $now
            ) );
        }
        if ( ( $now - (int) $locked_at ) < $ttl ) {
            return false;
        }

        return (bool) $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            (string) $now, $name, $locked_at
        ) );
    }

    private static function release_lock( $name ) {
        global $wpdb;
        $wpdb->delete( $wpdb->options, array( 'option_name' => $name ), array( '%s' ) );
    }

    /**
     * A finished sale already recorded under this idempotency key, if any.
     * Cancelled attempts (e.g. stock ran out) don't count, so they're never
     * replayed to the terminal as a success.
     */
    private static function find_order_by_idempotency_key( $idempotency_key ) {
        $orders = wc_get_orders( array(
            'meta_key'   => '_wc_pos_idempotency_key',
            'meta_value' => $idempotency_key,
            'status'     => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
            'limit'      => 1,
        ) );
        return empty( $orders ) ? null : $orders[0];
    }

    /**
     * The body of create_pos_order(), run after input validation and while
     * holding the idempotency lock (when a key was supplied).
     */
    private static function create_pos_order_unlocked( $payload, $branch_id, $idempotency_key ) {

        // --- Stock pre-check: reject the whole sale before creating an order
        // if any item is out of stock (by status or quantity). ---
        $stock_check_errors = array();
        $has_price_override = false;
        foreach ( $payload['items'] as $item_data ) {
            $product_id   = intval( $item_data['productId'] );
            $variation_id = intval( $item_data['variationId'] ?? 0 );
            $target_id    = $variation_id ? $variation_id : $product_id;
            $quantity     = intval( $item_data['quantity'] ?? 0 );

            $product = wc_get_product( $target_id );
            if ( ! $product ) {
                $stock_check_errors[] = sprintf(
                    __( 'Product ID %d could not be found.', 'wc-pos-pro' ),
                    $target_id
                );
                continue;
            }

            // unitPrice comes from the browser. Any difference
            // from the catalog price is a price override and is held to the
            // same authorization bar as a discount (checked below) — otherwise
            // a cashier could send unitPrice: 0 and bypass the discount gate.
            if ( abs( floatval( $item_data['unitPrice'] ) - self::get_catalog_unit_price( $product ) ) > 0.005 ) {
                $has_price_override = true;
            }

            // Explicit stock_status check — catches items manually marked
            // "Out of stock" even if a stale _stock quantity is still positive.
            if ( 'outofstock' === $product->get_stock_status() ) {
                $stock_check_errors[] = sprintf(
                    __( '"%1$s" is out of stock. Contact the inventory manager before selling this item.', 'wc-pos-pro' ),
                    $product->get_name()
                );
                continue;
            }

            if ( 'onbackorder' === $product->get_stock_status() && ! $product->backorders_allowed() ) {
                $stock_check_errors[] = sprintf(
                    __( '"%1$s" is on backorder and cannot be sold at POS.', 'wc-pos-pro' ),
                    $product->get_name()
                );
                continue;
            }

            // Quantity check for stock-managed products.
            if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
                $available = $product->get_stock_quantity();
                if ( $available === null || $available < $quantity ) {
                    $stock_check_errors[] = sprintf(
                        __( '"%1$s" has insufficient stock. Available: %2$d, Requested: %3$d.', 'wc-pos-pro' ),
                        $product->get_name(),
                        (int) $available,
                        $quantity
                    );
                    continue;
                }
            }

            // Multi-branch: if this product has branch-specific stock
            // allocated, also pre-check that count. This is an early,
            // non-locking estimate for a fast fail/good error message —
            // Inventory::reduce_stock_atomic() below still does the
            // authoritative, row-locked check at deduction time, so a race
            // between this check and the actual sale can't oversell.
            $branch_check = self::check_branch_stock( $product, $branch_id, $quantity );
            if ( is_wp_error( $branch_check ) ) {
                $stock_check_errors[] = $branch_check->get_error_message();
            }
        }

        if ( ! empty( $stock_check_errors ) ) {
            return new \WP_Error( 'out_of_stock', implode( ' | ', $stock_check_errors ) );
        }

        // --- Shift enforcement: disabled per client decision (2026-08) ---
        // The open-shift requirement was causing real sales disruption due
        // to reliability issues in the shift close flow that couldn't be
        // resolved quickly enough to justify blocking live sales on it.
        // require_open_shift() itself, the shifts table, the Shift History
        // report, and the admin Force Close tooling are all left fully
        // intact — only the hard block on create_pos_order() is removed —
        // so this can be re-enabled with a single line change later.
        $register_id = sanitize_text_field( $payload['registerId'] ?? 'REG-MAIN' );

        // --- Delivery requires an address (defense in depth — the
        // terminal already checks this before submitting) ---
        if ( 'delivery' === ( $payload['fulfillmentType'] ?? 'pickup' )
            && empty( trim( $payload['deliveryAddress'] ?? '' ) ) ) {
            return new \WP_Error(
                'delivery_address_required',
                __( 'A delivery address is required for delivery orders.', 'wc-pos-pro' )
            );
        }

        // --- Whole-order discount pre-check (separate from the per-item
        // discount feature above, which stays unchanged) ---
        // Three modes, mirroring the flexibility already offered per-item:
        //  - 'coupon': a real WooCommerce coupon code — self-authorizing
        //    (the code itself is the authorization; no manager gate needed).
        //  - 'percent' / 'fixed': an ad-hoc whole-order discount typed in at
        //    checkout — this is the same kind of arbitrary judgment call as
        //    a per-item discount, so it's held to the same authorization
        //    bar (checked together with per-item discounts below).
        // Checked before any stock is touched, so an invalid/expired/
        // exhausted coupon (or an unauthorized manual discount) can never
        // leave stock deducted with nothing to show for it.
        $order_discount = is_array( $payload['orderDiscount'] ?? null ) ? $payload['orderDiscount'] : null;
        $discount_mode   = $order_discount ? sanitize_text_field( $order_discount['mode'] ?? '' ) : '';
        $coupon_code     = ( 'coupon' === $discount_mode ) ? sanitize_text_field( $order_discount['code'] ?? '' ) : '';
        $manual_value    = ( in_array( $discount_mode, array( 'percent', 'fixed' ), true ) ) ? floatval( $order_discount['value'] ?? 0 ) : 0;

        if ( $coupon_code ) {
            $coupon_subtotal = 0.0;
            foreach ( $payload['items'] as $item_data ) {
                $coupon_subtotal += ( floatval( $item_data['unitPrice'] ) * intval( $item_data['quantity'] ) )
                    - floatval( $item_data['discountTotal'] ?? 0 );
            }
            $coupon_check = self::validate_coupon_code( $coupon_code, $coupon_subtotal );
            if ( is_wp_error( $coupon_check ) ) {
                return $coupon_check;
            }
        }

        // --- Server-side discount authorization ---
        // Any non-zero per-item discount OR a manual (percent/fixed)
        // whole-order discount requires the account processing the sale to
        // hold 'override_wc_pos_prices' (or 'manage_woocommerce'). A coupon
        // code is deliberately NOT included here — see above. The
        // terminal's "manager PIN" confirmation is a UI friction step for
        // the currently logged-in account — it does not establish a
        // separate manager identity — so the real authorization boundary
        // has to be this capability check, not the PIN alone.
        $discount_check = self::check_discount_authorization( $payload['items'], $manual_value > 0 || $has_price_override );
        if ( is_wp_error( $discount_check ) ) {
            return $discount_check;
        }

        // Only store a customer_id that resolves to a real user (some plugins
        // assume it always does), and fill the billing name from that user.
        $customer_id = intval( $payload['customerId'] ?? 0 );
        $customer    = $customer_id ? get_user_by( 'id', $customer_id ) : false;
        // The terminal can only search for customer accounts,
        // so a sale attached to a staff/admin account can only come from a
        // crafted request. Refuse it rather than silently recording it.
        if ( $customer && ! \WCPOS\API\REST_Server::is_customer_account( $customer ) ) {
            return new \WP_Error(
                'invalid_customer',
                __( 'The selected customer is not a customer account. Choose a different customer or sell as a walk-in.', 'wc-pos-pro' )
            );
        }
        if ( $customer_id && ! $customer ) {
            // Stale/invalid reference (e.g. the customer account was
            // deleted after being selected) — fall back to guest rather
            // than store a dangling ID.
            $customer_id = 0;
        }

        $order = wc_create_order( array(
            'status'      => 'pending',   // Start pending; move to completed after stock is confirmed.
            'customer_id' => $customer_id,
            'created_via' => 'wc_pos_pro',
        ) );

        if ( is_wp_error( $order ) ) {
            return $order;
        }

        if ( $customer ) {
            $first_name = get_user_meta( $customer->ID, 'first_name', true ) ?: $customer->display_name;
            $last_name  = get_user_meta( $customer->ID, 'last_name', true );
            $order->set_billing_first_name( $first_name );
            $order->set_billing_last_name( $last_name );
            // The POS auto-generates a placeholder @pos.local email for
            // walk-ins with no email given — don't carry that onto the
            // order's billing email as if it were real.
            if ( $customer->user_email && false === strpos( $customer->user_email, '@pos.local' ) ) {
                $order->set_billing_email( $customer->user_email );
            }
        }

        // The cashier recorded on the order, the inventory log
        // and the reports is always the logged-in account — never the
        // cashierId/cashierName sent by the browser, which could be forged.
        $cashier      = wp_get_current_user();
        $cashier_id   = (int) $cashier->ID;
        $cashier_name = $cashier->display_name ?: $cashier->user_login;

        // --- Add line items, then reduce stock for all of them atomically ---
        $stock_lines = array();

        foreach ( $payload['items'] as $item_data ) {
            $product_id   = intval( $item_data['productId'] );
            $variation_id = intval( $item_data['variationId'] ?? 0 );
            $target_id    = $variation_id ? $variation_id : $product_id;
            $quantity     = intval( $item_data['quantity'] );
            $unit_price   = floatval( $item_data['unitPrice'] );
            $discount     = floatval( $item_data['discountTotal'] ?? 0 );

            $product = wc_get_product( $target_id );
            if ( ! $product ) {
                // Unknown product — cancel the whole order and report the problem.
                $order->update_status( 'cancelled', __( 'POS: product not found, order auto-cancelled.', 'wc-pos-pro' ) );
                return new \WP_Error(
                    'product_not_found',
                    sprintf( __( 'Product ID %d could not be found.', 'wc-pos-pro' ), $target_id )
                );
            }

            // Subtotal uses the catalog price, so an authorized price
            // markdown shows up as a discount on the line (subtotal - total)
            // in WooCommerce and in reports, not as a silently lower price.
            $catalog_price     = self::get_catalog_unit_price( $product );
            $original_subtotal = max( $catalog_price, $unit_price ) * $quantity;
            $line_total        = max( 0, ( $unit_price * $quantity ) - $discount );

            // Applying a coupon resets each line total to its subtotal before
            // discounting, which would wipe item discounts. So with a coupon,
            // the subtotal is the already-discounted price (the base the
            // terminal uses); the original price is kept in item meta.
            $item_id = $order->add_product( $product, $quantity, array(
                'subtotal' => $coupon_code ? $line_total : $original_subtotal,
                'total'    => $line_total,
            ) );

            $line_item = $item_id ? $order->get_item( $item_id ) : null;
            if ( $line_item ) {
                $line_item->update_meta_data( '_wc_pos_original_subtotal', round( $original_subtotal, 4 ) );
                $line_item->update_meta_data( '_wc_pos_line_discount', round( $original_subtotal - $line_total, 4 ) );
                $line_item->save();
            }

            $stock_lines[] = array( 'product_id' => $target_id, 'quantity' => $quantity );
        }

        // Stock for ALL lines is now deducted in one transaction.
        // Previously each line committed separately, so if line 3 failed,
        // lines 1–2 stayed deducted for an order that was then cancelled —
        // stock silently lost. Now a failure deducts nothing at all.
        $stock_result = Inventory::reduce_stock_batch(
            $stock_lines,
            sanitize_text_field( $payload['id'] ?? ( 'ORD-' . $order->get_id() ) ),
            $cashier_id,
            $cashier_name,
            $register_id,
            'POS Sale',
            $branch_id
        );

        if ( is_wp_error( $stock_result ) ) {
            $order->update_status(
                'cancelled',
                __( 'POS: stock deduction failed — order auto-cancelled. No stock was deducted.', 'wc-pos-pro' )
            );
            $order->save();
            return new \WP_Error( 'stock_deduction_failed', $stock_result->get_error_message() );
        }

        // Stock was already reduced above. Mark it so WooCommerce's own
        // reduction on pending -> processing doesn't reduce it a second time.
        $order->get_data_store()->set_stock_reduced( $order->get_id(), true );

        // --- Attach POS metadata ---
        $order->update_meta_data( '_wc_pos_order_id',       sanitize_text_field( $payload['id'] ?? '' ) );
        $payments = self::sanitize_payments( $payload['payments'] ?? array() );

        $order->update_meta_data( '_wc_pos_register_id',    $register_id );
        $order->update_meta_data( '_wc_pos_branch_id',      $branch_id );
        $order->update_meta_data( '_wc_pos_cashier_id',     $cashier_id );
        $order->update_meta_data( '_wc_pos_cashier_name',   $cashier_name );
        $order->update_meta_data( '_wc_pos_payments',       $payments );
        $order->update_meta_data( '_wc_pos_idempotency_key', $idempotency_key );

        // Delivery feature: the terminal UI (Pickup/Delivery toggle +
        // address field) already existed but was never actually wired to
        // anything server-side — the address was captured in the browser
        // and then silently discarded on submit. Stored as dedicated meta,
        // and — for delivery orders — also written to WooCommerce's normal
        // shipping-address field so it shows up in the standard admin
        // order screen without needing a custom admin UI.
        $fulfillment_type = in_array( $payload['fulfillmentType'] ?? 'pickup', array( 'pickup', 'delivery' ), true )
            ? $payload['fulfillmentType']
            : 'pickup';
        $order->update_meta_data( '_wc_pos_fulfillment_type', $fulfillment_type );

        if ( 'delivery' === $fulfillment_type ) {
            $delivery_address = sanitize_textarea_field( $payload['deliveryAddress'] ?? '' );
            $order->update_meta_data( '_wc_pos_delivery_address', $delivery_address );
            if ( $delivery_address ) {
                $order->set_shipping_address_1( $delivery_address );
            }

            // Delivery fee: added as a positive fee line item (the same
            // mechanism used for the manual whole-order discount, just
            // adding to the total instead of subtracting from it) — there
            // was previously no way to charge a delivery fee at all, only
            // capture the address, which meant deliveries to more distant
            // zones couldn't be charged for at the point of sale.
            $delivery_fee = floatval( $payload['deliveryFee'] ?? 0 );
            if ( $delivery_fee > 0 ) {
                $fee = new \WC_Order_Item_Fee();
                $fee->set_name( __( 'Delivery Fee', 'wc-pos-pro' ) );
                $fee->set_amount( $delivery_fee );
                $fee->set_total( $delivery_fee );
                $fee->set_tax_status( 'none' );
                $order->add_item( $fee );
                $order->update_meta_data( '_wc_pos_delivery_fee', $delivery_fee );
            }
        }

        // --- Cashier's order note / terminal reference: stored as the customer
        // note, as _wc_pos_terminal_reference meta (for reports), and as a
        // private order note (see on_order_reached_processing()). ---
        $order_note = isset( $payload['orderNote'] ) ? sanitize_textarea_field( $payload['orderNote'] ) : '';
        if ( '' !== $order_note ) {
            $order->set_customer_note( $order_note );
            $order->update_meta_data( '_wc_pos_terminal_reference', $order_note );
        }

        // This previously always set the same generic payment
        // method/title regardless of what the cashier actually selected —
        // Cash, Card, and Bank Transfer all showed identically, and since
        // WooCommerce didn't recognize the fixed slug used here, most order
        // views displayed it simply as "Other" with no indication of the
        // real method used. Now derived from the actual payments array.
        $payment_info = self::derive_payment_method_info( $payments );
        $order->set_payment_method( $payment_info['slug'] );
        $order->set_payment_method_title( $payment_info['title'] );

        // Apply the whole-order discount now that all line items exist —
        // WooCommerce calculates the actual amounts against whatever's on
        // the order when calculate_totals() runs next, so this must happen
        // before that call.
        if ( $coupon_code ) {
            $coupon_applied = $order->apply_coupon( $coupon_code );
            if ( is_wp_error( $coupon_applied ) ) {
                // Stock has already been deducted at this point. Rather than
                // reversing it (a real risk of its own) over what should be
                // an extremely rare race, complete the sale without the
                // coupon and leave a clear, auditable note rather than
                // silently dropping it.
                $order->add_order_note( sprintf(
                    /* translators: 1: coupon code, 2: error message */
                    __( 'Coupon "%1$s" could not be applied at final checkout and was skipped: %2$s', 'wc-pos-pro' ),
                    $coupon_code,
                    $coupon_applied->get_error_message()
                ) );
            }
        } elseif ( $manual_value > 0 && in_array( $discount_mode, array( 'percent', 'fixed' ), true ) ) {
            // Manual whole-order percentage/fixed discount — there's no
            // WooCommerce coupon entity behind this, so it's applied as a
            // negative fee line item (the standard WC approach for an
            // ad-hoc order-level adjustment). Already authorized above via
            // check_discount_authorization().
            $order_subtotal = 0.0;
            foreach ( $order->get_items() as $line_item ) {
                $order_subtotal += (float) $line_item->get_total();
            }

            if ( 'percent' === $discount_mode ) {
                $discount_amount = $order_subtotal * ( min( $manual_value, 100 ) / 100 );
                $fee_label       = sprintf(
                    /* translators: %s: discount percentage */
                    __( 'Order Discount (%s%%)', 'wc-pos-pro' ),
                    $manual_value
                );
            } else {
                $discount_amount = $manual_value;
                $fee_label       = __( 'Order Discount (Fixed)', 'wc-pos-pro' );
            }

            // Never let a fixed discount exceed what's actually in the cart.
            $discount_amount = min( $discount_amount, $order_subtotal );

            if ( $discount_amount > 0 ) {
                $fee = new \WC_Order_Item_Fee();
                $fee->set_name( $fee_label );
                $fee->set_amount( -$discount_amount );
                $fee->set_total( -$discount_amount );
                $fee->set_tax_status( 'none' );
                $order->add_item( $fee );
            }
        }

        $order->calculate_totals();

        // Total discount given on this sale (item discounts and markdowns,
        // coupon, manual order discount), stored once so reports don't have
        // to reconstruct it — WooCommerce's own discount total can't be used
        // for this when a coupon is applied (see the line-item note above).
        $line_discounts = 0.0;
        foreach ( $order->get_items() as $line_item ) {
            $line_discounts += (float) $line_item->get_meta( '_wc_pos_line_discount' );
        }
        $fee_discounts = 0.0;
        foreach ( $order->get_items( 'fee' ) as $fee_item ) {
            if ( (float) $fee_item->get_total() < 0 ) {
                $fee_discounts += abs( (float) $fee_item->get_total() );
            }
        }
        $wc_discount = (float) $order->get_total_discount(); // = coupon share when a coupon is used, else the line discounts
        $order->update_meta_data(
            '_wc_pos_discount_total',
            round( ( $coupon_code ? $line_discounts + $wc_discount : $wc_discount ) + $fee_discounts, 2 )
        );

        // The terminal charges tax using the POS tax rates (POS >
        // Tax), but the order total was computed by WooCommerce's own tax
        // settings, so the recorded order total could differ from what was
        // collected. Apply the same POS rate on the server; when no POS rate
        // is configured, WooCommerce's calculation above stands (the terminal
        // falls back to the WooCommerce rate in that case too).
        $tax_amount = self::apply_pos_tax( $order );
        $order->update_meta_data( '_wc_pos_tax_amount', $tax_amount );

        // Flag (don't reject — the money is already collected) any gap
        // between what the terminal says it took and the recorded total.
        $collected = array_sum( wp_list_pluck( $payments, 'amount' ) );
        if ( ! empty( $payments ) && abs( $collected - (float) $order->get_total() ) > 0.01 ) {
            $order->update_meta_data( '_wc_pos_payment_mismatch', round( $collected - (float) $order->get_total(), 2 ) );
            $order->add_order_note( sprintf(
                /* translators: 1: amount collected, 2: order total */
                __( 'POS: payments recorded at the terminal (%1$s) do not match the order total (%2$s). Please check.', 'wc-pos-pro' ),
                wc_price( $collected ),
                wc_price( $order->get_total() )
            ) );
        }

        // Mark completed only after stock is confirmed deducted.
        // Move to "processing" (not "completed") once stock is confirmed
        // deducted. Completing automatically skipped the normal fulfillment/
        // review step office staff expect to see orders pass through.
        $order->update_status( 'processing' );
        $order->save();

        do_action( 'wc_pos_order_created', $order->get_id(), $payload );

        return $order;
    }

    /**
     * Total discount on a POS order for reporting. Uses the figure stored at
     * sale time (v1.9.1+), falling back to WooCommerce's discount total for
     * older orders.
     *
     * @param \WC_Order $order
     */
    public static function get_order_discount_total( $order ) {
        $stored = $order->get_meta( '_wc_pos_discount_total' );
        return '' !== $stored ? (float) $stored : (float) $order->get_total_discount();
    }

    /**
     * The catalog unit price for a product or variation, resolved the same
     * way the terminal's product list does (REST_Server::get_products()):
     * the active price, falling back to the regular price.
     */
    private static function get_catalog_unit_price( $product ) {
        $price = (float) $product->get_price();
        if ( ! $price ) {
            $price = (float) $product->get_regular_price();
        }
        return $price;
    }

    /**
     * Keep only well-formed payment rows: a known method and a non-negative
     * amount. Anything else the browser sent is dropped.
     */
    private static function sanitize_payments( $payments ) {
        $clean = array();
        if ( ! is_array( $payments ) ) {
            return $clean;
        }
        foreach ( $payments as $payment ) {
            $method = is_array( $payment ) ? sanitize_key( $payment['method'] ?? '' ) : '';
            $amount = is_array( $payment ) ? floatval( $payment['amount'] ?? 0 ) : 0;
            if ( in_array( $method, array( 'cash', 'card', 'transfer' ), true ) && $amount >= 0 ) {
                $clean[] = array( 'method' => $method, 'amount' => round( $amount, 2 ) );
            }
        }
        return $clean;
    }

    /**
     * The POS tax configuration the terminal uses: the first active POS tax
     * rate (same ordering as GET /tax-rates) plus the store-wide
     * "prices include tax" setting. Null when no POS rate is configured.
     */
    private static function get_pos_tax_config() {
        global $wpdb;
        $table = $wpdb->prefix . 'wc_pos_tax_rates';
        $row   = $wpdb->get_row( "SELECT name, rate FROM {$table} WHERE is_active = 1 ORDER BY priority ASC, id ASC LIMIT 1" );

        if ( ! $row ) {
            return null;
        }

        return array(
            'name'      => $row->name,
            'rate'      => (float) $row->rate,
            'inclusive' => (bool) get_option( 'wc_pos_tax_inclusive_prices', false ),
        );
    }

    /**
     * Replace WooCommerce's computed tax with the POS tax rate, using the
     * same formula as the terminal: the taxable base is the line totals
     * (after item and coupon discounts) minus any manual order discount;
     * the delivery fee is not taxed. Must run after calculate_totals().
     *
     * The tax is recorded on each line item (as WooCommerce does itself),
     * not only as an order-level total, so staff can still edit the VAT on
     * an On Hold order in wp-admin, and saving the order there keeps it.
     *
     * @return float The tax amount on the order (included in the price when
     *               prices are tax-inclusive, added on top otherwise).
     */
    private static function apply_pos_tax( $order ) {
        $config = self::get_pos_tax_config();
        if ( null === $config ) {
            return (float) $order->get_total_tax();
        }

        // Clear any tax WooCommerce calculated, so it's never charged twice.
        $order->remove_order_items( 'tax' );
        foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
            $item->set_taxes( false );
        }
        $order->set_discount_tax( 0 );
        $order->set_shipping_tax( 0 );
        $order->set_cart_tax( 0 );

        $decimals    = wc_get_price_decimals();
        $items_total = 0.0;
        foreach ( $order->get_items() as $item ) {
            $items_total += (float) $item->get_total();
        }
        $order_discount = 0.0;
        foreach ( $order->get_items( 'fee' ) as $fee ) {
            $fee_total = (float) $fee->get_total();
            if ( $fee_total < 0 ) {
                $order_discount += $fee_total;
            }
        }

        $taxable = max( 0, $items_total + $order_discount );
        $rate    = $config['rate'] / 100;
        $tax     = $config['inclusive'] ? $taxable - ( $taxable / ( 1 + $rate ) ) : $taxable * $rate;
        $tax     = round( max( 0, $tax ), $decimals );

        if ( $config['inclusive'] ) {
            $order->update_meta_data( '_wc_pos_tax_inclusive', 1 );
            if ( $tax > 0 ) {
                $order->add_order_note( sprintf(
                    /* translators: 1: tax name, 2: rate, 3: amount */
                    __( 'POS: prices include %1$s (%2$s%%): %3$s', 'wc-pos-pro' ),
                    $config['name'],
                    $config['rate'],
                    wc_price( $tax )
                ) );
            }
        }

        if ( $tax > 0 ) {
            self::record_tax_on_lines( $order, $tax, $config );
        }

        // Inclusive: the lines now hold the price without tax and the tax is
        // added back, so the total is still exactly what the customer paid.
        $order->set_total( self::sum_order_total( $order ) );
        return $tax;
    }

    /**
     * Record a POS tax amount the way WooCommerce stores tax: split across
     * the line items (each line's share of the taxable amount) plus one tax
     * line for the order. This is what makes the tax editable per line on
     * the wp-admin order screen while an order is On Hold or Pending.
     * The caller must have removed any earlier tax first.
     *
     * When prices include tax, each line's price is reduced by its share and
     * the tax is shown separately, as WooCommerce does for tax-inclusive
     * prices, so the order total doesn't change.
     *
     * @param \WC_Order $order
     * @param float     $tax    Total tax to record.
     * @param array     $config From get_pos_tax_config(): name, rate, inclusive.
     */
    private static function record_tax_on_lines( $order, $tax, $config ) {
        $decimals = wc_get_price_decimals();
        $rate     = (float) $config['rate'] / 100;
        $rate_id  = self::get_wc_tax_rate_id( $config );
        $lines    = $order->get_items( 'line_item' );

        $weights = array();
        foreach ( $lines as $item_id => $item ) {
            $weights[ $item_id ] = (float) $item->get_total();
        }
        $shares = self::split_tax_across_lines( $tax, $weights, $decimals );

        $subtotal_tax_sum = 0.0;
        $discount_total   = 0.0;
        foreach ( $lines as $item_id => $item ) {
            $share    = $shares[ $item_id ];
            $subtotal = (float) $item->get_subtotal();
            $total    = (float) $item->get_total();

            if ( $config['inclusive'] ) {
                $subtotal_tax = $rate > 0 ? round( $subtotal - ( $subtotal / ( 1 + $rate ) ), $decimals ) : 0.0;
                $subtotal_tax = max( $share, min( $subtotal_tax, $subtotal ) );
                $item->set_subtotal( $subtotal - $subtotal_tax );
                $item->set_total( $total - $share );
            } else {
                $subtotal_tax = max( $share, round( $subtotal * $rate, $decimals ) );
            }

            $item->set_taxes( array(
                'total'    => array( $rate_id => $share ),
                'subtotal' => array( $rate_id => $subtotal_tax ),
            ) );

            $subtotal_tax_sum += $subtotal_tax;
            $discount_total   += (float) $item->get_subtotal() - (float) $item->get_total();
        }

        $tax_item = new \WC_Order_Item_Tax();
        $tax_item->set_rate_id( $rate_id );
        $tax_item->set_rate_code( sanitize_title( $config['name'] ) );
        $tax_item->set_label( $config['name'] );
        $tax_item->set_compound( false );
        $tax_item->set_tax_total( $tax );
        $tax_item->set_shipping_tax_total( 0 );
        if ( method_exists( $tax_item, 'set_rate_percent' ) ) {
            $tax_item->set_rate_percent( $config['rate'] );
        }
        $order->add_item( $tax_item );

        // Same figures WooCommerce works out when the order is saved in
        // wp-admin, so saving it there doesn't move any total.
        $order->set_cart_tax( $tax );
        $order->set_discount_tax( max( 0, round( $subtotal_tax_sum - $tax, $decimals ) ) );
        if ( $config['inclusive'] ) {
            $order->set_discount_total( max( 0, round( $discount_total, $decimals ) ) );
        }
        $order->update_meta_data( '_wc_pos_tax_on_lines', 1 );
    }

    /**
     * Split a tax amount across lines in proportion to their totals, each
     * share rounded to the store's decimals, with the rounding difference
     * on the largest line so the shares always add up to the tax exactly.
     *
     * @param float $tax
     * @param array $weights Line totals keyed by item ID.
     * @param int   $decimals
     * @return array Shares keyed by the same item IDs.
     */
    private static function split_tax_across_lines( $tax, array $weights, $decimals ) {
        $shares = array_fill_keys( array_keys( $weights ), 0.0 );
        $base   = 0.0;
        foreach ( $weights as $weight ) {
            $base += max( 0, (float) $weight );
        }
        if ( $base <= 0 || $tax <= 0 ) {
            return $shares;
        }

        $largest   = null;
        $allocated = 0.0;
        foreach ( $weights as $key => $weight ) {
            $weight         = max( 0, (float) $weight );
            $shares[ $key ] = round( $tax * $weight / $base, $decimals );
            $allocated     += $shares[ $key ];
            if ( null === $largest || $weight > max( 0, (float) $weights[ $largest ] ) ) {
                $largest = $key;
            }
        }
        $shares[ $largest ] = round( $shares[ $largest ] + ( $tax - $allocated ), $decimals );

        return $shares;
    }

    /**
     * The ID of the store's own WooCommerce tax rate that matches the POS
     * rate (same percentage; the standard tax class and same name
     * preferred), so the tax line on the order points at a real rate and
     * keeps its name when the order is saved in wp-admin. 0 if none matches.
     */
    private static function get_wc_tax_rate_id( $config ) {
        global $wpdb;
        $table = $wpdb->prefix . 'woocommerce_tax_rates';
        $id    = $wpdb->get_var( $wpdb->prepare(
            "SELECT tax_rate_id FROM {$table}
             WHERE ABS( CAST( tax_rate AS DECIMAL(10,4) ) - %f ) < 0.0001
             ORDER BY ( tax_rate_class = '' ) DESC, ( tax_rate_name = %s ) DESC, tax_rate_order ASC, tax_rate_id ASC
             LIMIT 1",
            (float) $config['rate'],
            (string) $config['name']
        ) );
        return $id ? (int) $id : 0;
    }

    /** Line items + fees + shipping + tax, rounded to the store's decimals. */
    private static function sum_order_total( $order ) {
        $total = (float) $order->get_shipping_total() + (float) $order->get_cart_tax() + (float) $order->get_shipping_tax();
        foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
            $total += (float) $item->get_total();
        }
        return round( $total, wc_get_price_decimals() );
    }

    /**
     * Orders made with 1.9.1–1.9.4 kept the POS tax only as an order-level
     * total, so their VAT can't be edited in wp-admin (and saving the order
     * there drops it). Offer an order action, on editable POS orders only,
     * that records that same tax on the lines the way new orders are.
     *
     * @param array          $actions
     * @param \WC_Order|null $order
     */
    public static function add_restore_vat_action( $actions, $order = null ) {
        if ( ! $order ) {
            global $theorder;
            $order = $theorder;
        }
        if ( self::needs_line_vat_restore( $order ) ) {
            $actions['wc_pos_restore_line_vat'] = __( 'Make POS VAT editable', 'wc-pos-pro' );
        }
        return $actions;
    }

    /** Whether an order is an editable POS order whose tax isn't on its lines. */
    public static function needs_line_vat_restore( $order ) {
        if ( ! $order instanceof \WC_Order || 'wc_pos_pro' !== $order->get_created_via() || ! $order->is_editable() ) {
            return false;
        }
        if ( $order->get_meta( '_wc_pos_tax_on_lines' ) || (float) $order->get_meta( '_wc_pos_tax_amount' ) <= 0 ) {
            return false;
        }
        foreach ( $order->get_items() as $item ) {
            $taxes = $item->get_taxes();
            if ( ! empty( $taxes['total'] ) ) {
                return false;
            }
        }
        return true;
    }

    /** Order action handler: see add_restore_vat_action(). */
    public static function restore_line_vat( $order ) {
        if ( ! self::needs_line_vat_restore( $order ) ) {
            return;
        }

        $tax    = round( (float) $order->get_meta( '_wc_pos_tax_amount' ), wc_get_price_decimals() );
        $config = self::get_pos_tax_config();
        $name   = $config ? $config['name'] : '';
        $rate   = $config ? $config['rate'] : 0;
        foreach ( $order->get_taxes() as $tax_item ) {
            $name = $tax_item->get_label() ?: $name;
            if ( method_exists( $tax_item, 'get_rate_percent' ) && (float) $tax_item->get_rate_percent() > 0 ) {
                $rate = (float) $tax_item->get_rate_percent();
            }
        }
        if ( $rate <= 0 ) {
            return;
        }

        $order->remove_order_items( 'tax' );
        self::record_tax_on_lines( $order, $tax, array(
            'name'      => $name ?: __( 'VAT', 'wc-pos-pro' ),
            'rate'      => $rate,
            'inclusive' => (bool) $order->get_meta( '_wc_pos_tax_inclusive' ),
        ) );
        $order->set_total( self::sum_order_total( $order ) );
        $order->add_order_note( sprintf(
            /* translators: %s: tax amount */
            __( 'POS: VAT of %s moved onto the order lines so it can be edited.', 'wc-pos-pro' ),
            wc_price( $tax )
        ) );
        $order->save();
    }

    /**
     * Keep the tax figure the receipt reprint reads in step when staff edit
     * the VAT on a POS order in wp-admin. Only for orders whose tax is on
     * the lines (1.9.5+ or restored), and never during a sale at the terminal.
     *
     * @param bool      $and_taxes
     * @param \WC_Order $order
     */
    public static function sync_tax_meta_after_admin_edit( $and_taxes, $order ) {
        if ( ! is_admin() && ! wp_doing_ajax() ) {
            return;
        }
        if ( ! $order instanceof \WC_Order || 'wc_pos_pro' !== $order->get_created_via() || ! $order->get_meta( '_wc_pos_tax_on_lines' ) ) {
            return;
        }
        $order->update_meta_data( '_wc_pos_tax_amount', (float) $order->get_total_tax() );
    }

    /**
     * Multi-branch feature build-out: lightweight, non-locking pre-check of a
     * product's branch-specific stock allocation (wc_pos_branch_stock), used
     * only to fail fast with a clear error before an order is even created.
     * Products with no branch allocation for this branch are treated as
     * "not branch-tracked" and skip this check entirely — they're covered by
     * the existing global stock check already run in create_pos_order().
     * The authoritative, row-locked check happens later in
     * Inventory::reduce_stock_atomic(); this can't itself cause overselling
     * even if stock changes between this check and that one.
     */
    private static function check_branch_stock( $product, $branch_id, $quantity ) {
        global $wpdb;

        if ( ! $branch_id || ! $product->managing_stock() || $product->backorders_allowed() ) {
            return true;
        }

        $is_variation = $product->is_type( 'variation' );
        $bs_product_id   = $is_variation ? $product->get_parent_id() : $product->get_id();
        $bs_variation_id = $is_variation ? $product->get_id() : 0;

        $table = $wpdb->prefix . 'wc_pos_branch_stock';
        $row   = $wpdb->get_row( $wpdb->prepare(
            "SELECT stock_quantity FROM {$table} WHERE branch_id = %s AND product_id = %d AND variation_id = %d",
            $branch_id, $bs_product_id, $bs_variation_id
        ) );

        // No row = this product hasn't been allocated per-branch stock yet;
        // nothing further to check here.
        if ( ! $row ) {
            return true;
        }

        if ( (int) $row->stock_quantity < $quantity ) {
            return new \WP_Error(
                'insufficient_branch_stock',
                sprintf(
                    /* translators: 1: product name, 2: available branch stock, 3: requested quantity */
                    __( '"%1$s" has insufficient stock at this branch. Available: %2$d, Requested: %3$d.', 'wc-pos-pro' ),
                    $product->get_name(),
                    (int) $row->stock_quantity,
                    $quantity
                )
            );
        }

        return true;
    }

    /**
     * Reject the sale if this register has no active shift, or if its shift
     * is stale: opened on an earlier day and it's now past 8:00 AM local
     * time. Currently not called (shift enforcement is disabled — see
     * create_pos_order_unlocked()).
     */
    private static function require_open_shift( $register_id ) {
        global $wpdb;

        $shifts_table = $wpdb->prefix . 'wc_pos_shifts';
        $shift        = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, opened_at FROM {$shifts_table} WHERE register_id = %s AND status = 'active' LIMIT 1",
            $register_id
        ) );

        if ( ! $shift ) {
            return new \WP_Error(
                'shift_not_open',
                __( 'This register does not have an open shift. Open a shift before processing sales.', 'wc-pos-pro' )
            );
        }

        $opened_at_local   = get_date_from_gmt( $shift->opened_at, 'Y-m-d H:i:s' );
        $opened_date_local = substr( $opened_at_local, 0, 10 );
        $today_local       = current_time( 'Y-m-d' );

        if ( $opened_date_local !== $today_local ) {
            $eight_am_today = strtotime( $today_local . ' 08:00:00' );
            if ( current_time( 'timestamp' ) >= $eight_am_today ) {
                return new \WP_Error(
                    'stale_shift',
                    sprintf(
                        /* translators: %s: date/time the stale shift was opened */
                        __( 'The shift from %s is still open. It must be closed, and a new shift opened for today, before any further sales can be made.', 'wc-pos-pro' ),
                        date_i18n( 'M j, g:i A', strtotime( $opened_at_local ) )
                    )
                );
            }
        }

        return true;
    }

    /**
     * Reject the order if any line item carries a discount and the account
     * processing the sale isn't authorized to apply one.
     *
     * Note on the authorization model: the terminal's "manager PIN" prompt
     * verifies the currently logged-in account's own PIN — it does not
     * establish a separate manager identity on a shared-login terminal. The
     * real authorization boundary is therefore this capability check against
     * whichever WordPress account the terminal is logged in as, with the PIN
     * step serving as deliberate-intent friction on top of it. Granting a
     * distinct manager their own login (rather than sharing the terminal's
     * account) is the way to get true per-person authorization; that's a
     * bigger change than this capability wiring and isn't done here.
     */
    private static function check_discount_authorization( $items, $has_manual_order_discount = false ) {
        $has_discount = $has_manual_order_discount;
        if ( ! $has_discount ) {
            foreach ( $items as $item_data ) {
                if ( floatval( $item_data['discountTotal'] ?? 0 ) > 0 ) {
                    $has_discount = true;
                    break;
                }
            }
        }

        if ( ! $has_discount ) {
            return true;
        }

        if ( ! current_user_can( 'override_wc_pos_prices' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            return new \WP_Error(
                'discount_not_authorized',
                __( 'This account is not authorized to apply discounts or change prices. Ask a manager to log in or grant the override_wc_pos_prices capability. If a product price was just changed, refresh the product list.', 'wc-pos-pro' )
            );
        }

        return true;
    }

    /**
     * Map the terminal's payments array (each entry like
     * { method: 'cash'|'card'|'transfer', amount: 12.5 }) to a proper
     * WooCommerce payment method slug + human-readable title, so orders
     * actually reflect what the cashier used instead of a fixed generic
     * value that WooCommerce doesn't recognize and displays as "Other."
     * A split payment lists every method actually used, e.g.
     * "Split (Cash + Card)".
     */
    private static function derive_payment_method_info( $payments ) {
        $labels = array(
            'cash'     => __( 'Cash', 'wc-pos-pro' ),
            'card'     => __( 'Card', 'wc-pos-pro' ),
            'transfer' => __( 'Bank Transfer', 'wc-pos-pro' ),
        );

        $fallback = array( 'slug' => 'wc_pos_custom', 'title' => __( 'POS Sale', 'wc-pos-pro' ) );

        if ( ! is_array( $payments ) || empty( $payments ) ) {
            return $fallback;
        }

        $methods_used = array();
        foreach ( $payments as $payment ) {
            $method = $payment['method'] ?? '';
            if ( isset( $labels[ $method ] ) && ! in_array( $method, $methods_used, true ) ) {
                $methods_used[] = $method;
            }
        }

        if ( empty( $methods_used ) ) {
            return $fallback;
        }

        if ( 1 === count( $methods_used ) ) {
            return array(
                'slug'  => 'wc_pos_' . $methods_used[0],
                'title' => $labels[ $methods_used[0] ],
            );
        }

        $used_labels = array_map( function ( $method ) use ( $labels ) {
            return $labels[ $method ];
        }, $methods_used );

        return array(
            'slug'  => 'wc_pos_split',
            'title' => sprintf(
                /* translators: %s: payment methods used in the split, e.g. "Cash + Card" */
                __( 'Split (%s)', 'wc-pos-pro' ),
                implode( ' + ', $used_labels )
            ),
        );
    }

    /**
     * Validate a coupon code against the core checks WooCommerce itself
     * applies (existence, status, expiry, usage limit, min/max spend).
     * Shared between the pre-flight check in create_pos_order() and
     * REST_Server's coupon preview endpoint, so the "does this coupon look
     * valid" logic only lives in one place. Returns the WC_Coupon object on
     * success, or a WP_Error describing exactly why it isn't usable.
     *
     * This is a best-effort check for fast, friendly UI feedback — the
     * authoritative check is WooCommerce's own $order->apply_coupon(),
     * called later once the coupon is actually applied to a real order.
     */
    public static function validate_coupon_code( $code, $subtotal ) {
        $coupon_id = wc_get_coupon_id_by_code( $code );
        if ( ! $coupon_id ) {
            return new \WP_Error( 'coupon_not_found', __( 'Coupon code not found.', 'wc-pos-pro' ) );
        }

        if ( 'publish' !== get_post_status( $coupon_id ) ) {
            return new \WP_Error( 'coupon_inactive', __( 'This coupon is no longer active.', 'wc-pos-pro' ) );
        }

        $coupon = new \WC_Coupon( $code );

        $expiry = $coupon->get_date_expires();
        if ( $expiry && $expiry->getTimestamp() < time() ) {
            return new \WP_Error( 'coupon_expired', __( 'This coupon has expired.', 'wc-pos-pro' ) );
        }

        $usage_limit = $coupon->get_usage_limit();
        if ( $usage_limit && $coupon->get_usage_count() >= $usage_limit ) {
            return new \WP_Error( 'coupon_usage_limit', __( 'This coupon has reached its usage limit.', 'wc-pos-pro' ) );
        }

        $min_amount = floatval( $coupon->get_minimum_amount() );
        if ( $min_amount && $subtotal < $min_amount ) {
            return new \WP_Error(
                'coupon_min_spend',
                sprintf(
                    /* translators: %s: formatted minimum spend amount */
                    __( 'This coupon requires a minimum spend of %s.', 'wc-pos-pro' ),
                    wc_price( $min_amount )
                )
            );
        }

        $max_amount = floatval( $coupon->get_maximum_amount() );
        if ( $max_amount && $subtotal > $max_amount ) {
            return new \WP_Error(
                'coupon_max_spend',
                sprintf(
                    /* translators: %s: formatted maximum spend amount */
                    __( 'This coupon can only be used on orders up to %s.', 'wc-pos-pro' ),
                    wc_price( $max_amount )
                )
            );
        }

        return $coupon;
    }

    /**
     * Fires when a POS order reaches "processing" status (POS orders no
     * longer auto-complete — see create_pos_order()).
     * Adds a timestamped order note and lets third-party code hook in.
     */
    public static function on_order_reached_processing( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        // Only act on orders created via this POS plugin.
        if ( 'wc_pos_pro' !== $order->get_created_via() ) {
            return;
        }

        $cashier_name = $order->get_meta( '_wc_pos_cashier_name' ) ?: __( 'POS Cashier', 'wc-pos-pro' );
        $register_id  = $order->get_meta( '_wc_pos_register_id' ) ?: 'REG-MAIN';

        $order->add_order_note(
            sprintf(
                /* translators: 1: cashier name, 2: register ID */
                __( 'POS sale processed by %1$s on register %2$s.', 'wc-pos-pro' ),
                $cashier_name,
                $register_id
            )
        );

        $terminal_reference = $order->get_meta( '_wc_pos_terminal_reference' );
        if ( $terminal_reference ) {
            $order->add_order_note(
                sprintf(
                    /* translators: %s: cashier-entered note/terminal reference */
                    __( 'POS terminal/payment reference recorded: %s', 'wc-pos-pro' ),
                    $terminal_reference
                ),
                0,     // private/internal note, not emailed to the customer
                false
            );
        }

        /**
         * Fires once a POS order reaches "processing" (stock deducted, sale
         * finalized). Hook name kept as wc_pos_sale_completed for backwards
         * compatibility with any existing integrations built against it.
         *
         * @param int      $order_id     WooCommerce order ID.
         * @param WC_Order $order        Order object.
         * @param string   $cashier_name Name of the cashier who processed the sale.
         * @param string   $register_id  Register identifier.
         */
        do_action( 'wc_pos_sale_completed', $order_id, $order, $cashier_name, $register_id );
    }
}
