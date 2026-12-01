<?php
/**
 * Minimal stand-ins for the WordPress functions the plugin's pure logic
 * touches, so those parts can be unit-tested without a WordPress install.
 * Anything that needs a database (order creation, stock deduction) is not
 * covered here and still needs testing on a staging site.
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['wcpos_test_filters'] = array();

function add_action( ...$args ) {}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['wcpos_test_filters'][ $hook ][] = $callback;
}
function register_activation_hook( ...$args ) {}
function register_deactivation_hook( ...$args ) {}
function plugin_dir_path( $file ) { return rtrim( dirname( $file ), '/\\' ) . '/'; }
function plugin_dir_url( $file ) { return 'https://example.test/wp-content/plugins/wc-pos-pro/'; }
function __( $text, $domain = 'default' ) { return $text; }
function esc_html__( $text, $domain = 'default' ) { return $text; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

class WP_Error {
    public $code;
    public $message;
    public function __construct( $code = '', $message = '' ) {
        $this->code    = $code;
        $this->message = $message;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}

/** Runs a test function; collects failures instead of stopping. */
function wcpos_test( $name, callable $fn ) {
    try {
        $fn();
        echo "  ok    $name\n";
    } catch ( Throwable $e ) {
        $GLOBALS['wcpos_test_failures'][] = $name;
        echo "  FAIL  $name\n        " . $e->getMessage() . "\n";
    }
}

function assert_same( $expected, $actual, $label = '' ) {
    if ( $expected !== $actual ) {
        throw new Exception( ( $label ? "$label: " : '' ) . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
    }
}

/** Calls a private/protected static method. */
function call_private_static( $class, $method, ...$args ) {
    $ref = new ReflectionMethod( $class, $method );
    $ref->setAccessible( true );
    return $ref->invoke( null, ...$args );
}

$GLOBALS['wcpos_test_failures'] = array();

$root = dirname( __DIR__ );
require $root . '/wc-pos-pro.php'; // Defines constants, registers the autoloader, builds the singleton.
