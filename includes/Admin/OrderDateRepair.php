<?php
namespace WCPOS\Admin;

use WCPOS\Orders\OrderDates;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * POS > Order Dates: finds POS orders whose created date no longer matches
 * the checkout time and, after the admin reviews the list, corrects them.
 * Nothing changes until "Correct selected orders" is pressed.
 */
class OrderDateRepair {

    const PAGE   = 'wc-pos-pro-order-dates';
    const ACTION = 'wc_pos_repair_order_dates';

    /** Most orders scanned per run, to keep the page responsive. */
    const SCAN_LIMIT = 3000;

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 20 );
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_repair' ) );
    }

    public static function register_menu() {
        add_submenu_page(
            'wc-pos-pro',
            __( 'Order Dates', 'wc-pos-pro' ),
            __( 'Order Dates', 'wc-pos-pro' ),
            'manage_woocommerce',
            self::PAGE,
            array( __CLASS__, 'render_page' )
        );
    }

    public static function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'wc-pos-pro' ) );
        }

        $today = wp_date( 'Y-m-d' );
        $from  = self::date_param( 'from', wp_date( 'Y-m-d', strtotime( '-90 days' ) ) );
        $to    = self::date_param( 'to', $today );
        $scan  = ! empty( $_GET['scan'] );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'POS Order Dates', 'wc-pos-pro' ); ?></h1>
            <p><?php esc_html_e( 'Finds POS orders whose created date differs from the checkout time (by more than 2 minutes). The checkout time is the time recorded at sale, or for older orders the time the order was paid, which is set at checkout and not changed by edits. Review the list, then correct the orders you select. Each corrected order gets an order note with the old and new dates.', 'wc-pos-pro' ); ?></p>

            <?php if ( isset( $_GET['corrected'] ) ) : ?>
                <div class="notice notice-success"><p><?php
                    /* translators: %d: number of orders */
                    echo esc_html( sprintf( __( '%d order(s) corrected.', 'wc-pos-pro' ), absint( $_GET['corrected'] ) ) );
                ?></p></div>
            <?php endif; ?>

            <form method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
                <input type="hidden" name="scan" value="1">
                <label><?php esc_html_e( 'Paid from', 'wc-pos-pro' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $from ); ?>"></label>
                <label><?php esc_html_e( 'to', 'wc-pos-pro' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $to ); ?>"></label>
                <?php submit_button( __( 'Scan', 'wc-pos-pro' ), 'secondary', '', false ); ?>
            </form>

            <?php
            if ( $scan ) {
                self::render_results( $from, $to );
            }
            ?>
        </div>
        <?php
    }

    private static function render_results( $from, $to ) {
        $result     = self::find_candidates( $from, $to );
        $candidates = $result['candidates'];
        ?>
        <p><?php
            /* translators: 1: POS orders scanned, 2: orders found */
            echo esc_html( sprintf( __( 'Scanned %1$d POS order(s); %2$d need correcting.', 'wc-pos-pro' ), $result['scanned'], count( $candidates ) ) );
            if ( $result['truncated'] ) {
                echo ' ' . esc_html__( 'The scan limit was reached; narrow the date range to see the rest.', 'wc-pos-pro' );
            }
        ?></p>
        <?php if ( ! $candidates ) {
            return;
        } ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
            <input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
            <input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
            <?php wp_nonce_field( self::ACTION ); ?>
            <table class="widefat striped">
                <thead><tr>
                    <td class="check-column"><input type="checkbox" checked onclick="document.querySelectorAll('.wcpos-date-fix').forEach(function(c){c.checked=this.checked;}.bind(this))"></td>
                    <th><?php esc_html_e( 'Order', 'wc-pos-pro' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'wc-pos-pro' ); ?></th>
                    <th><?php esc_html_e( 'Created date now', 'wc-pos-pro' ); ?></th>
                    <th><?php esc_html_e( 'Checkout time', 'wc-pos-pro' ); ?></th>
                    <th><?php esc_html_e( 'Difference', 'wc-pos-pro' ); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ( $candidates as $c ) : ?>
                    <tr>
                        <th class="check-column"><input type="checkbox" class="wcpos-date-fix" name="order_ids[]" value="<?php echo esc_attr( $c['id'] ); ?>" checked></th>
                        <td><a href="<?php echo esc_url( $c['edit_url'] ); ?>">#<?php echo esc_html( $c['number'] ); ?></a></td>
                        <td><?php echo esc_html( wc_get_order_status_name( $c['status'] ) ); ?></td>
                        <td><?php echo esc_html( OrderDates::format_local( $c['created'] ) ); ?></td>
                        <td><?php echo esc_html( OrderDates::format_local( $c['expected'] ) ); ?>
                            <small>(<?php echo esc_html( 'checkout_time' === $c['source'] ? __( 'recorded at sale', 'wc-pos-pro' ) : __( 'paid date', 'wc-pos-pro' ) ); ?>)</small></td>
                        <td><?php echo esc_html( self::format_difference( $c['created'] - $c['expected'] ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php submit_button( __( 'Correct selected orders', 'wc-pos-pro' ), 'primary' ); ?>
        </form>
        <?php
    }

    /**
     * @return array{candidates:array, scanned:int, truncated:bool}
     */
    public static function find_candidates( $from, $to ) {
        $candidates = array();
        $scanned    = 0;
        $page       = 1;
        $per_page   = 200;
        $truncated  = false;

        do {
            $orders = wc_get_orders( array(
                'type'        => 'shop_order',
                'created_via' => 'wc_pos_pro',
                'date_paid'   => $from . '...' . $to,
                'limit'       => $per_page,
                'paged'       => $page,
                'orderby'     => 'ID',
                'order'       => 'DESC',
            ) );

            foreach ( $orders as $order ) {
                // Checked here too in case created_via isn't a supported
                // query arg on this WooCommerce version.
                if ( 'wc_pos_pro' !== $order->get_created_via() ) {
                    continue;
                }
                $scanned++;
                $created  = $order->get_date_created( 'edit' );
                $expected = OrderDates::expected_created_timestamp( $order );
                if ( $created && OrderDates::needs_repair( $created->getTimestamp(), $expected['timestamp'] ) ) {
                    $candidates[] = array(
                        'id'       => $order->get_id(),
                        'number'   => $order->get_order_number(),
                        'status'   => $order->get_status(),
                        'created'  => $created->getTimestamp(),
                        'expected' => $expected['timestamp'],
                        'source'   => $expected['source'],
                        'edit_url' => $order->get_edit_order_url(),
                    );
                }
            }

            $page++;
            if ( ( $page - 1 ) * $per_page >= self::SCAN_LIMIT && count( $orders ) === $per_page ) {
                $truncated = true;
                break;
            }
        } while ( count( $orders ) === $per_page );

        return array( 'candidates' => $candidates, 'scanned' => $scanned, 'truncated' => $truncated );
    }

    public static function handle_repair() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Unauthorized', 'wc-pos-pro' ) );
        }
        check_admin_referer( self::ACTION );

        $ids       = array_map( 'absint', (array) ( $_POST['order_ids'] ?? array() ) );
        $corrected = 0;
        foreach ( array_unique( array_filter( $ids ) ) as $id ) {
            $order = wc_get_order( $id );
            if ( $order && 'wc_pos_pro' === $order->get_created_via() && OrderDates::repair( $order ) ) {
                $corrected++;
            }
        }

        wp_safe_redirect( add_query_arg( array(
            'page'      => self::PAGE,
            'scan'      => 1,
            'from'      => self::date_param( 'from', '', $_POST ),
            'to'        => self::date_param( 'to', '', $_POST ),
            'corrected' => $corrected,
        ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /** e.g. "-3 h 0 min", "-74 h 0 min". */
    public static function format_difference( $seconds ) {
        $sign    = $seconds < 0 ? '-' : '+';
        $seconds = abs( (int) $seconds );
        return sprintf( '%s%d h %d min', $sign, intdiv( $seconds, 3600 ), intdiv( $seconds % 3600, 60 ) );
    }

    private static function date_param( $key, $default, $source = null ) {
        $source = null === $source ? $_GET : $source;
        $value  = isset( $source[ $key ] ) ? sanitize_text_field( wp_unslash( $source[ $key ] ) ) : '';
        return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : $default;
    }
}
