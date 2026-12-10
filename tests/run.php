<?php
/**
 * Dependency-free unit tests for the plugin's pure logic.
 * Run with:  php tests/run.php
 */

require __DIR__ . '/bootstrap.php';

use WCPOS\API\REST_Server;
use WCPOS\Orders\SalesEngine;
use WCPOS\POS\Inventory;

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

echo "\nPOS tax on order lines\n";

wcpos_test( 'tax is split across lines by their totals and adds up exactly', function () {
    $split = call_private_static( SalesEngine::class, 'split_tax_across_lines', 75.0, array( 11 => 600.0, 12 => 400.0 ), 2 );
    assert_same( array( 11 => 45.0, 12 => 30.0 ), $split );

    // Rounding difference goes on the largest line (0 decimals, e.g. NGN).
    $split = call_private_static( SalesEngine::class, 'split_tax_across_lines', 100.0, array( 1 => 1.0, 2 => 1.0, 3 => 1.0 ), 0 );
    assert_same( 100.0, array_sum( $split ), 'sum' );
    assert_same( array( 1 => 34.0, 2 => 33.0, 3 => 33.0 ), $split );

    // Free lines get no tax, and nothing taxable means no shares.
    $split = call_private_static( SalesEngine::class, 'split_tax_across_lines', 50.0, array( 5 => 0.0, 6 => 500.0 ), 2 );
    assert_same( array( 5 => 0.0, 6 => 50.0 ), $split );
    $split = call_private_static( SalesEngine::class, 'split_tax_across_lines', 50.0, array( 5 => 0.0 ), 2 );
    assert_same( array( 5 => 0.0 ), $split );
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
    public function __construct( $via ) { $this->via = $via; }
    public function get_created_via() { return $this->via; }
}
class Test_Item {
    private $order;
    public function __construct( $order ) { $this->order = $order; }
    public function get_order() { return $this->order; }
}

wcpos_test( 'only POS orders skip WooCommerce stock adjustment', function () {
    assert_same( true, Inventory::prevent_adjust_for_pos_orders( false, new Test_Item( new Test_Order( 'wc_pos_pro' ) ) ) );
    assert_same( false, Inventory::prevent_adjust_for_pos_orders( false, new Test_Item( new Test_Order( 'checkout' ) ) ) );
    assert_same( false, Inventory::prevent_adjust_for_pos_orders( false, new Test_Item( null ) ) );
    assert_same( true, Inventory::prevent_adjust_for_pos_orders( true, new Test_Item( new Test_Order( 'checkout' ) ) ), 'keeps an earlier true' );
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
