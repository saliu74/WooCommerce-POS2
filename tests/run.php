<?php
/**
 * Dependency-free unit tests for the plugin's pure logic.
 * Run with:  php tests/run.php
 */

require __DIR__ . '/bootstrap.php';

use WCPOS\API\REST_Server;
use WCPOS\Orders\SalesEngine;
use WCPOS\POS\Inventory;
use WCPOS\Orders\OrderDates;
use WCPOS\Admin\OrderDateRepair;

$plugin = wc_pos_pro();

echo "Placeholder email filters\n";

wcpos_test( 'recognises placeholder addresses exactly', function () {
    assert_same( true, WC_POS_Pro::is_pos_placeholder_address( 'customer_1_abc@pos.local' ) );
    assert_same( true, WC_POS_Pro::is_pos_placeholder_address( 'Walk In <x@POS.LOCAL>' ) );
    assert_same( false, WC_POS_Pro::is_pos_placeholder_address( 'x@pos.localhost.com' ) );
    assert_same( false, WC_POS_Pro::is_pos_placeholder_address( 'real@example.com' ) );
} );

wcpos_test( 'placeholder-only email is cancelled', function () use ( $plugin ) {
    $atts = $plugin->strip_pos_local_recipients( array( 'to' => 'a@pos.local' ) );
    assert_same( array(), $atts['to'] );
    assert_same( true, $plugin->block_pos_local_wp_mail( null, $atts ) );
} );

wcpos_test( 'real recipients still receive a mixed email', function () use ( $plugin ) {
    $atts = $plugin->strip_pos_local_recipients( array( 'to' => 'real@example.com, a@pos.local' ) );
    assert_same( array( 'real@example.com' ), $atts['to'] );
    assert_same( null, $plugin->block_pos_local_wp_mail( null, $atts ) );
} );

wcpos_test( 'email with no To address is left alone', function () use ( $plugin ) {
    $atts = $plugin->strip_pos_local_recipients( array( 'to' => array() ) );
    assert_same( null, $plugin->block_pos_local_wp_mail( null, $atts ) );
} );

wcpos_test( 'another plugin\'s pre_wp_mail result is respected', function () use ( $plugin ) {
    assert_same( false, $plugin->block_pos_local_wp_mail( false, array( 'to' => 'a@pos.local' ) ) );
} );

wcpos_test( 'WooCommerce recipient lists keep real addresses', function () use ( $plugin ) {
    assert_same( 'shop@example.com', $plugin->block_pos_local_email( 'shop@example.com,a@pos.local', null ) );
    assert_same( '', $plugin->block_pos_local_email( 'a@pos.local', null ) );
} );

echo "\nPayments\n";

wcpos_test( 'sanitize_payments keeps only known methods and non-negative amounts', function () {
    $clean = call_private_static( SalesEngine::class, 'sanitize_payments', array(
        array( 'method' => 'cash', 'amount' => '10.555' ),
        array( 'method' => 'CARD', 'amount' => 5 ),
        array( 'method' => 'bitcoin', 'amount' => 3 ),
        array( 'method' => 'transfer', 'amount' => -1 ),
        'not-an-array',
        array( 'method' => 'transfer', 'amount' => 2, 'extra' => '<script>' ),
    ) );
    assert_same( array(
        array( 'method' => 'cash', 'amount' => 10.56 ),
        array( 'method' => 'card', 'amount' => 5.0 ),
        array( 'method' => 'transfer', 'amount' => 2.0 ),
    ), $clean );
    assert_same( array(), call_private_static( SalesEngine::class, 'sanitize_payments', 'nope' ) );
} );

wcpos_test( 'payment method title reflects the methods used', function () {
    $single = call_private_static( SalesEngine::class, 'derive_payment_method_info', array( array( 'method' => 'transfer', 'amount' => 1 ) ) );
    assert_same( array( 'slug' => 'wc_pos_transfer', 'title' => 'Bank Transfer' ), $single );

    $split = call_private_static( SalesEngine::class, 'derive_payment_method_info', array(
        array( 'method' => 'cash', 'amount' => 1 ),
        array( 'method' => 'card', 'amount' => 1 ),
        array( 'method' => 'cash', 'amount' => 1 ),
    ) );
    assert_same( array( 'slug' => 'wc_pos_split', 'title' => 'Split (Cash + Card)' ), $split );

    $none = call_private_static( SalesEngine::class, 'derive_payment_method_info', array() );
    assert_same( 'wc_pos_custom', $none['slug'] );
} );

echo "\nPrices\n";

/** Stand-in for WC_Product with just the price getters. */
class Test_Product {
    private $price;
    private $regular;
    public function __construct( $price, $regular ) { $this->price = $price; $this->regular = $regular; }
    public function get_price() { return $this->price; }
    public function get_regular_price() { return $this->regular; }
}

wcpos_test( 'catalog price uses the active price, then the regular price', function () {
    assert_same( 8.5, call_private_static( SalesEngine::class, 'get_catalog_unit_price', new Test_Product( '8.50', '10' ) ) );
    assert_same( 10.0, call_private_static( SalesEngine::class, 'get_catalog_unit_price', new Test_Product( '', '10' ) ) );
    assert_same( 0.0, call_private_static( SalesEngine::class, 'get_catalog_unit_price', new Test_Product( '', '' ) ) );
} );

echo "\nCustomer accounts\n";

wcpos_test( 'only pure customer accounts count as customers', function () {
    assert_same( true, REST_Server::is_customer_account( (object) array( 'roles' => array( 'customer' ) ) ) );
    assert_same( true, REST_Server::is_customer_account( (object) array( 'roles' => array( 'subscriber' ) ) ) );
    assert_same( false, REST_Server::is_customer_account( (object) array( 'roles' => array( 'administrator' ) ) ) );
    assert_same( false, REST_Server::is_customer_account( (object) array( 'roles' => array( 'customer', 'shop_manager' ) ) ) );
    assert_same( false, REST_Server::is_customer_account( (object) array( 'roles' => array() ) ) );
} );

echo "\nStock adjustment filter\n";

/** Stand-ins for an order line item and its order. */
class Test_Order {
    private $via;
    private $meta;
    private $paid;
    public function __construct( $via, $meta = array(), $paid = null ) { $this->via = $via; $this->meta = $meta; $this->paid = $paid; }
    public function get_created_via() { return $this->via; }
    public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
    public function get_date_paid( $context = 'view' ) { return $this->paid ? new DateTime( '@' . $this->paid ) : null; }
}
class Test_Item {
    private $order;
    private $meta;
    public function __construct( $order, $meta = array() ) { $this->order = $order; $this->meta = $meta; }
    public function get_order() { return $this->order; }
    public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
}

wcpos_test( 'WooCommerce adjusts stock on line-item edits except for unmarked POS items', function () {
    $legacy = new Test_Order( 'wc_pos_pro' );
    $marked = new Test_Order( 'wc_pos_pro', array( '_wc_pos_stock_markers' => 'yes' ) );
    assert_same( true, Inventory::prevent_adjust_for_pos_orders( false, new Test_Item( $legacy ) ), 'old POS item, no marker' );
    assert_same( false, Inventory::prevent_adjust_for_pos_orders( false, new Test_Item( $legacy, array( '_reduced_stock' => 2 ) ) ), 'old POS item WooCommerce has since marked' );
    assert_same( false, Inventory::prevent_adjust_for_pos_orders( false, new Test_Item( $marked ) ), 'new POS order (item added in admin)' );
    assert_same( false, Inventory::prevent_adjust_for_pos_orders( false, new Test_Item( new Test_Order( 'checkout' ) ) ), 'online order' );
    assert_same( false, Inventory::prevent_adjust_for_pos_orders( false, new Test_Item( null ) ) );
    assert_same( true, Inventory::prevent_adjust_for_pos_orders( true, new Test_Item( new Test_Order( 'checkout' ) ) ), 'keeps an earlier true' );
} );

echo "\nStock markers for older POS orders\n";

wcpos_test( 'markers come from the inventory log, capped at the item quantity', function () {
    $items = array(
        11 => array( 'product_id' => 5, 'variation_id' => 0, 'quantity' => 2, 'manages_stock' => true ),
        12 => array( 'product_id' => 7, 'variation_id' => 9, 'quantity' => 1, 'manages_stock' => true ),
        13 => array( 'product_id' => 8, 'variation_id' => 0, 'quantity' => 4, 'manages_stock' => false ),
        14 => array( 'product_id' => 6, 'variation_id' => 0, 'quantity' => 3, 'manages_stock' => true ),
    );
    $rows = array(
        array( 'product_id' => 5, 'variation_id' => 0, 'quantity_change' => -5, 'reason' => 'POS Sale' ),
        array( 'product_id' => 7, 'variation_id' => 9, 'quantity_change' => -1, 'reason' => 'POS Sale' ),
        array( 'product_id' => 8, 'variation_id' => 0, 'quantity_change' => -4, 'reason' => 'POS Sale' ),
        array( 'product_id' => 6, 'variation_id' => 0, 'quantity_change' => -3, 'reason' => 'POS Sale (stock not tracked)' ),
    );
    assert_same( array( 11 => 2, 12 => 1 ), Inventory::markers_from_log( $items, $rows ) );
} );

wcpos_test( 'two lines of the same product share the logged quantity', function () {
    $items = array(
        1 => array( 'product_id' => 5, 'variation_id' => 0, 'quantity' => 2, 'manages_stock' => true ),
        2 => array( 'product_id' => 5, 'variation_id' => 0, 'quantity' => 2, 'manages_stock' => true ),
    );
    $rows = array(
        array( 'product_id' => 5, 'variation_id' => 0, 'quantity_change' => -2, 'reason' => 'POS Sale' ),
        array( 'product_id' => 5, 'variation_id' => 0, 'quantity_change' => -1, 'reason' => 'POS Sale' ),
    );
    assert_same( array( 1 => 2, 2 => 1 ), Inventory::markers_from_log( $items, $rows ) );
    assert_same( array(), Inventory::markers_from_log( $items, array() ), 'no log rows, no markers' );
} );

echo "\nOrder created dates\n";

wcpos_test( 'expected created time: recorded checkout time, else paid date', function () {
    $recorded = new Test_Order( 'wc_pos_pro', array( '_wc_pos_checkout_time' => 1796187171 ), 1796187172 );
    assert_same( array( 'timestamp' => 1796187171, 'source' => 'checkout_time' ), OrderDates::expected_created_timestamp( $recorded ) );
    $legacy = new Test_Order( 'wc_pos_pro', array(), 1796187172 );
    assert_same( array( 'timestamp' => 1796187172, 'source' => 'date_paid' ), OrderDates::expected_created_timestamp( $legacy ) );
    assert_same( 'none', OrderDates::expected_created_timestamp( new Test_Order( 'wc_pos_pro' ) )['source'] );
} );

wcpos_test( 'only real gaps need repair', function () {
    $paid = 1796187171; // 2026-12-02 04:52:51 GMT, order 81949
    assert_same( true, OrderDates::needs_repair( $paid - 3 * 3600, $paid ), '3 hours early' );
    assert_same( false, OrderDates::needs_repair( $paid - 1, $paid ), 'paid a second after creation' );
    assert_same( false, OrderDates::needs_repair( $paid, 0 ), 'no expected time' );
    assert_same( '-74 h 0 min', OrderDateRepair::format_difference( -74 * 3600 ) );
    assert_same( '+0 h 5 min', OrderDateRepair::format_difference( 300 ) );
} );

echo "\nHidden item fields\n";

wcpos_test( 'internal POS item fields are added to WooCommerce\'s hidden list', function () {
    $hidden = SalesEngine::hide_internal_item_meta( array( '_qty', '_reduced_stock' ) );
    foreach ( array( '_qty', '_reduced_stock', '_wc_pos_original_subtotal', '_wc_pos_line_discount', '_wc_pos_branch_reduced' ) as $key ) {
        assert_same( true, in_array( $key, $hidden, true ), $key );
    }
} );

echo "\nPOS VAT after an order is edited\n";

if ( ! function_exists( 'wc_get_price_decimals' ) ) {
    function wc_get_price_decimals() { return 2; }
}
if ( ! function_exists( 'sanitize_title' ) ) {
    function sanitize_title( $t ) { return strtolower( preg_replace( '/[^a-z0-9]+/i', '-', $t ) ); }
}
if ( ! function_exists( 'wc_price' ) ) {
    function wc_price( $v ) { return number_format( (float) $v, 2 ); }
}
if ( ! class_exists( 'WC_Order_Item_Tax' ) ) {
    class WC_Order_Item_Tax {
        public $data = array();
        public function __call( $name, $args ) {
            if ( 0 === strpos( $name, 'set_' ) ) { $this->data[ substr( $name, 4 ) ] = $args[0]; return; }
            if ( 0 === strpos( $name, 'get_' ) ) { return $this->data[ substr( $name, 4 ) ] ?? null; }
        }
        public function get_rate_id() { return $this->data["rate_id"] ?? 0; }
        public function get_rate_percent() { return $this->data["rate_percent"] ?? null; }
        public function get_label() { return $this->data["label"] ?? ""; }
    }
}

/** Stand-in for $wpdb: the matching WooCommerce tax rate ID (0 = none). */
class Tax_Test_DB {
    public $prefix = 'wp_';
    public $rate_id = 0;
    public function prepare( $query, ...$args ) { return $query; }
    public function get_var( $query ) { return $this->rate_id; }
}
$GLOBALS['wpdb'] = new Tax_Test_DB();

/** Line item / fee stand-in. */
class Tax_Test_Item {
    public $total;
    public $subtotal;
    public $taxes = 'unset';
    public function __construct( $total, $subtotal = null ) { $this->total = (float) $total; $this->subtotal = (float) ( $subtotal ?? $total ); }
    public function get_total() { return $this->total; }
    public function get_subtotal() { return $this->subtotal; }
    public function set_total( $v ) { $this->total = (float) $v; }
    public function set_subtotal( $v ) { $this->subtotal = (float) $v; }
    public function set_taxes( $t ) { $this->taxes = $t; }
}

/** Order stand-in with just what apply_pos_tax() and get_order_tax_config() use. */
class Tax_Test_Order {
    public $lines; public $fees; public $taxes; public $meta; public $total = null; public $cart_tax = null; public $notes = array(); public $shipping = 0;
    public function __construct( $lines, $fees = array(), $meta = array(), $taxes = array() ) {
        $this->lines = $lines; $this->fees = $fees; $this->meta = $meta; $this->taxes = $taxes;
    }
    public function get_id() { return 81962; }
    public function get_meta( $k ) { return $this->meta[ $k ] ?? ''; }
    public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
    public function get_items( $type = 'line_item' ) {
        if ( is_array( $type ) ) { return array_merge( $this->lines, $this->fees ); }
        return 'fee' === $type ? $this->fees : $this->lines;
    }
    public function get_taxes() { return $this->taxes; }
    public function remove_order_items( $type ) { if ( 'tax' === $type ) { $this->taxes = array(); } }
    public function add_item( $item ) { $this->taxes[] = $item; }
    public $discount_tax = null; public $discount_total = null;
    public function set_discount_tax( $v ) { $this->discount_tax = $v; }
    public function set_discount_total( $v ) { $this->discount_total = $v; }
    public function set_shipping_tax( $v ) {}
    public function get_shipping_tax() { return 0; }
    public function get_shipping_total() { return $this->shipping; }
    public function set_cart_tax( $v ) { $this->cart_tax = $v; }
    public function get_cart_tax() { return $this->cart_tax; }
    public function set_total( $v ) { $this->total = $v; }
    public function add_order_note( $n ) { $this->notes[] = $n; }
}

$vat = array( 'name' => 'VAT', 'rate' => 7.5, 'inclusive' => false );

wcpos_test( 'VAT is charged on the edited quantity and added to the total', function () use ( $vat ) {
    // Qty edited from 1 to 2 at 2,000 each: WooCommerce has already deleted the VAT line.
    $order = new Tax_Test_Order( array( new Tax_Test_Item( 4000 ) ) );
    $tax   = call_private_static( SalesEngine::class, 'apply_pos_tax', $order, $vat, false );
    assert_same( 300.0, $tax );
    assert_same( 4300.0, $order->total );
    assert_same( 300.0, $order->cart_tax );
    assert_same( 1, count( $order->taxes ), 'one VAT line' );
    assert_same( 300.0, $order->taxes[0]->get_tax_total() );
    assert_same( array( 'total' => array( 0 => 300.0 ), 'subtotal' => array( 0 => 300.0 ) ), $order->lines[0]->taxes, 'VAT on the line, where wp-admin edits it' );
    assert_same( 1, $order->meta['_wc_pos_tax_on_lines'] );
    assert_same( array(), $order->notes, 'no note on edits' );
} );

wcpos_test( 'VAT excludes the delivery fee and follows a manual order discount', function () use ( $vat ) {
    $order = new Tax_Test_Order( array( new Tax_Test_Item( 1000 ), new Tax_Test_Item( 1000 ) ), array( new Tax_Test_Item( 500 ), new Tax_Test_Item( -200 ) ) );
    $order->shipping = 100;
    $tax = call_private_static( SalesEngine::class, 'apply_pos_tax', $order, $vat, false );
    assert_same( 135.0, $tax );                     // (2000 - 200) * 7.5%
    assert_same( 2535.0, $order->total );           // 2000 + 500 - 200 + 100 shipping + 135
    assert_same( 67.5, $order->lines[0]->taxes['total'][0] + 0.0 );
    assert_same( 'unset', $order->fees[0]->taxes === false ? 'unset' : 'set', 'fees carry no VAT' );
} );

wcpos_test( 'the VAT line points at the matching WooCommerce rate when there is one', function () use ( $vat ) {
    $GLOBALS['wpdb']->rate_id = 7;
    $order = new Tax_Test_Order( array( new Tax_Test_Item( 4000 ) ) );
    call_private_static( SalesEngine::class, 'apply_pos_tax', $order, $vat, true );
    $GLOBALS['wpdb']->rate_id = 0;
    assert_same( 7, $order->taxes[0]->get_rate_id() );
    assert_same( array( 7 => 300.0 ), $order->lines[0]->taxes['total'] );
} );

wcpos_test( 'tax-inclusive prices: VAT is shown separately, the total is unchanged', function () {
    $incl  = array( 'name' => 'VAT', 'rate' => 7.5, 'inclusive' => true );
    $order = new Tax_Test_Order( array( new Tax_Test_Item( 2150 ) ), array(), array( '_wc_pos_tax_inclusive' => 1 ) );
    $tax   = call_private_static( SalesEngine::class, 'apply_pos_tax', $order, $incl, false );
    assert_same( 150.0, $tax );
    assert_same( 2150.0, $order->total );
    assert_same( 2000.0, $order->lines[0]->total, 'line now holds the price without VAT' );
    assert_same( 1, count( $order->taxes ) );

    // Recalculated again later: the line already excludes VAT, so it isn't taken out twice.
    $tax = call_private_static( SalesEngine::class, 'apply_pos_tax', $order, $incl, false );
    assert_same( 150.0, $tax );
    assert_same( 2000.0, $order->lines[0]->total );
    assert_same( 2150.0, $order->total );
} );

wcpos_test( 'tax-inclusive with a manual order discount gives the same VAT on every recalculation', function () {
    $incl  = array( 'name' => 'VAT', 'rate' => 7.5, 'inclusive' => true );
    $order = new Tax_Test_Order( array( new Tax_Test_Item( 2150 ), new Tax_Test_Item( 1075 ) ), array( new Tax_Test_Item( -215 ) ) );
    $first = call_private_static( SalesEngine::class, 'apply_pos_tax', $order, $incl, false );
    assert_same( 210.0, $first );                   // 3010 - 3010 / 1.075
    assert_same( 3010.0, $order->total );
    $again = call_private_static( SalesEngine::class, 'apply_pos_tax', $order, $incl, false );
    assert_same( $first, $again );
    assert_same( 3010.0, $order->total );
} );

wcpos_test( 'tax is split across lines by their totals and adds up exactly', function () {
    $split = call_private_static( SalesEngine::class, 'split_tax_across_lines', 75.0, array( 11 => 600.0, 12 => 400.0 ), 2 );
    assert_same( array( 11 => 45.0, 12 => 30.0 ), $split );
    // Rounding difference goes on the largest line (0 decimals, e.g. NGN).
    $split = call_private_static( SalesEngine::class, 'split_tax_across_lines', 100.0, array( 1 => 1.0, 2 => 1.0, 3 => 1.0 ), 0 );
    assert_same( array( 1 => 34.0, 2 => 33.0, 3 => 33.0 ), $split );
    // Free lines get no tax; nothing taxable means no shares.
    assert_same( array( 5 => 0.0, 6 => 50.0 ), call_private_static( SalesEngine::class, 'split_tax_across_lines', 50.0, array( 5 => 0.0, 6 => 500.0 ), 2 ) );
    assert_same( array( 5 => 0.0 ), call_private_static( SalesEngine::class, 'split_tax_across_lines', 50.0, array( 5 => 0.0 ), 2 ) );
} );

wcpos_test( 'an edited order keeps the VAT rate it was sold at', function () {
    $sold = new Tax_Test_Order( array(), array(), array( '_wc_pos_tax_mode' => 'pos', '_wc_pos_tax_name' => 'VAT', '_wc_pos_tax_rate' => 7.5, '_wc_pos_tax_inclusive' => 0 ) );
    assert_same( array( 'name' => 'VAT', 'rate' => 7.5, 'inclusive' => false ), SalesEngine::get_order_tax_config( $sold ) );
    $wc = new Tax_Test_Order( array(), array(), array( '_wc_pos_tax_mode' => 'woocommerce' ) );
    assert_same( null, SalesEngine::get_order_tax_config( $wc ), 'WooCommerce tax orders are left to WooCommerce' );
} );

wcpos_test( 'an older order\'s rate is read from its POS VAT line', function () {
    $line = new WC_Order_Item_Tax();
    $line->set_rate_id( 0 );
    $line->set_rate_percent( 7.5 );
    $line->set_label( 'VAT' );
    $order = new Tax_Test_Order( array(), array(), array( '_wc_pos_tax_amount' => 150 ), array( $line ) );
    assert_same( array( 'name' => 'VAT', 'rate' => 7.5, 'inclusive' => false ), SalesEngine::get_order_tax_config( $order ) );

    $no_tax = new Tax_Test_Order( array(), array(), array( '_wc_pos_tax_amount' => 0 ) );
    assert_same( null, SalesEngine::get_order_tax_config( $no_tax ), 'no POS tax recorded' );
} );

echo "\nAdmin settings forms\n";

wcpos_test( 'each settings form posts exactly the options in its own group', function () {
    $source = file_get_contents( dirname( __DIR__ ) . '/includes/Admin/AdminMenu.php' );
    $groups = \WCPOS\Admin\AdminMenu::SETTINGS_GROUPS;

    preg_match_all( '#<form method="post" action="options\.php".*?</form>#s', $source, $forms );
    assert_same( count( $groups ), count( $forms[0] ), 'number of options.php forms' );

    $seen = array();
    foreach ( $forms[0] as $form ) {
        if ( ! preg_match( "#settings_fields\(\s*'([a-z_]+)'\s*\)#", $form, $m ) ) {
            throw new Exception( 'a settings form has no settings_fields() call' );
        }
        $group = $m[1];
        if ( ! isset( $groups[ $group ] ) ) {
            throw new Exception( "form uses unregistered group $group" );
        }
        if ( isset( $seen[ $group ] ) ) {
            throw new Exception( "group $group is used by more than one form" );
        }
        $seen[ $group ] = true;

        preg_match_all( '#name="(wc_pos_[a-z_]+)"#', $form, $fields );
        $posted     = array_values( array_unique( $fields[1] ) );
        $registered = $groups[ $group ];
        sort( $posted );
        sort( $registered );
        // A registered option the form doesn't post would be blanked on save;
        // a posted field that isn't registered would be silently ignored.
        assert_same( $registered, $posted, "fields in the $group form" );
    }
} );

$failures = $GLOBALS['wcpos_test_failures'];
echo "\n" . ( empty( $failures ) ? 'All PHP tests passed.' : count( $failures ) . ' PHP test(s) failed.' ) . "\n";
exit( empty( $failures ) ? 0 : 1 );
