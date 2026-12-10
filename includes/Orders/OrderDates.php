<?php
namespace WCPOS\Orders;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Keeps a POS order's created date equal to its real checkout time.
 *
 * The POS only sets date_created once, when the order is created. Some POS
 * orders were later found with a created date moved whole hours (or days)
 * earlier after being edited, while date_paid, set in the same request,
 * stayed correct. This class records the checkout time at sale, reverts any
 * later change to date_created on a POS order, and logs who or what made
 * the change (WooCommerce > Status > Logs, source "wc-pos-pro-order-dates").
 */
class OrderDates {

    /** Order meta: real checkout time (Unix timestamp, GMT). */
    const CHECKOUT_TIME_META = '_wc_pos_checkout_time';

    const LOG_SOURCE = 'wc-pos-pro-order-dates';

    /** Set while the repair tool is writing dates, so the guard lets it through. */
    private static $allow_change = false;

    /** Orders already noted in this request, so repeated saves don't add repeat notes. */
    private static $noted = array();

    public static function init_hooks() {
        add_action( 'woocommerce_before_order_object_save', array( __CLASS__, 'guard_created_date' ) );
    }

    /**
     * @param \WC_Order $order
     */
    public static function guard_created_date( $order ) {
        if ( self::$allow_change || ! $order instanceof \WC_Order || ! $order->get_id()
            || 'wc_pos_pro' !== $order->get_created_via() ) {
            return;
        }

        $changes = $order->get_changes();
        if ( ! array_key_exists( 'date_created', $changes ) ) {
            return;
        }

        // WooCommerce flags a date as changed whenever it's set, even to the
        // same moment (e.g. every save of the admin edit form), so compare
        // with the saved value.
        $new_ts  = $changes['date_created'] ? $changes['date_created']->getTimestamp() : 0;
        $data    = $order->get_data(); // Saved values; pending changes are separate.
        $old_ts  = ! empty( $data['date_created'] ) ? $data['date_created']->getTimestamp() : 0;
        if ( $new_ts === $old_ts ) {
            return;
        }

        $expected = self::expected_created_timestamp( $order );
        $lock     = $expected['source'] === 'checkout_time'
            && apply_filters( 'wc_pos_lock_order_created_date', true, $order );

        if ( $expected['timestamp'] && $new_ts === $expected['timestamp'] ) {
            return;
        }

        $user    = wp_get_current_user();
        $context = array(
            'order_id'      => $order->get_id(),
            'new_gmt'       => $new_ts ? gmdate( 'Y-m-d H:i:s', $new_ts ) : '(empty)',
            'expected_gmt'  => $expected['timestamp'] ? gmdate( 'Y-m-d H:i:s', $expected['timestamp'] ) : '(unknown)',
            'expected_from' => $expected['source'],
            'reverted'      => $lock,
            'status'        => $order->get_status(),
            'user'          => $user->ID ? $user->user_login . ' (#' . $user->ID . ')' : '(none)',
            'via'           => self::request_type(),
            'uri'           => isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
            'agent'         => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
            'changed'       => implode( ', ', array_keys( $changes ) ),
            'trace'         => function_exists( 'wp_debug_backtrace_summary' ) ? wp_debug_backtrace_summary( __CLASS__ ) : '',
        );

        if ( function_exists( 'wc_get_logger' ) ) {
            wc_get_logger()->warning(
                sprintf( 'Created date of POS order #%d changed to %s GMT (checkout was %s GMT).', $order->get_id(), $context['new_gmt'], $context['expected_gmt'] ),
                array_merge( array( 'source' => self::LOG_SOURCE ), $context )
            );
        }

        if ( $lock ) {
            $order->set_date_created( $expected['timestamp'] );
        }

        if ( empty( self::$noted[ $order->get_id() ] ) ) {
            self::$noted[ $order->get_id() ] = true;
            $order->add_order_note( sprintf(
                /* translators: 1: new date, 2: checkout date, 3: user, 4: request type */
                $lock
                    ? __( 'POS: a change of the created date to %1$s was reverted to the checkout time %2$s (by %3$s, via %4$s). Details: WooCommerce > Status > Logs, wc-pos-pro-order-dates.', 'wc-pos-pro' )
                    : __( 'POS: the created date was changed to %1$s; the sale was paid at %2$s (by %3$s, via %4$s). Details: WooCommerce > Status > Logs, wc-pos-pro-order-dates.', 'wc-pos-pro' ),
                self::format_local( $new_ts ),
                self::format_local( $expected['timestamp'] ),
                $context['user'],
                $context['via']
            ) );
        }
    }

    /**
     * The correct created time for a POS order: the checkout time stored at
     * sale (v1.9.5+), else date_paid, which older orders got in the same
     * request as their created date and which edits don't change.
     *
     * @param \WC_Order $order
     * @return array{timestamp:int, source:string}
     */
    public static function expected_created_timestamp( $order ) {
        $checkout = (int) $order->get_meta( self::CHECKOUT_TIME_META );
        if ( $checkout > 0 ) {
            return array( 'timestamp' => $checkout, 'source' => 'checkout_time' );
        }
        $paid = $order->get_date_paid( 'edit' );
        if ( $paid ) {
            return array( 'timestamp' => $paid->getTimestamp(), 'source' => 'date_paid' );
        }
        return array( 'timestamp' => 0, 'source' => 'none' );
    }

    /**
     * Whether a created date is far enough from the expected time to need
     * repair. date_paid is set a moment after date_created, so small gaps are
     * normal.
     */
    public static function needs_repair( $created_ts, $expected_ts, $tolerance = 120 ) {
        return $expected_ts > 0 && $created_ts > 0 && abs( $created_ts - $expected_ts ) > $tolerance;
    }

    /**
     * Sets an order's created date to its expected time and stores that as the
     * checkout time, so the guard protects it from then on.
     *
     * @param \WC_Order $order
     * @return bool Whether the order was changed.
     */
    public static function repair( $order ) {
        $expected = self::expected_created_timestamp( $order );
        $created  = $order->get_date_created( 'edit' );
        if ( ! $created || ! self::needs_repair( $created->getTimestamp(), $expected['timestamp'] ) ) {
            return false;
        }

        self::$allow_change = true;
        try {
            $old = $created->getTimestamp();
            $order->set_date_created( $expected['timestamp'] );
            $order->update_meta_data( self::CHECKOUT_TIME_META, $expected['timestamp'] );
            $order->add_order_note( sprintf(
                /* translators: 1: old date, 2: corrected date */
                __( 'POS: created date corrected from %1$s to the checkout time %2$s.', 'wc-pos-pro' ),
                self::format_local( $old ),
                self::format_local( $expected['timestamp'] )
            ) );
            $order->save();
        } finally {
            self::$allow_change = false;
        }
        return true;
    }

    /** Formats a GMT timestamp in the store's timezone. */
    public static function format_local( $ts ) {
        return $ts ? wp_date( 'Y-m-d H:i:s', $ts ) : '(empty)';
    }

    private static function request_type() {
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            return 'WP-CLI';
        }
        if ( wp_doing_cron() ) {
            return 'cron';
        }
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return 'REST API';
        }
        if ( wp_doing_ajax() ) {
            return 'admin AJAX';
        }
        return is_admin() ? 'wp-admin' : 'front end';
    }
}
