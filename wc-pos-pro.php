<?php
/**
 * Plugin Name: WooCommerce POS Pro (Enterprise Edition)
 * Plugin URI: https://github.com/saliu75/WooCommerce-pos-pro/
 * Description: Enterprise-grade, atomic inventory protected Point of Sale system built specifically for WooCommerce.
 * Version: 1.9.2
 * Author: Muideen Saliu
 * Author URI: https://github.com/saliu74
 * License: GPL-2.0+
 * Text Domain: wc-pos-pro
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * WC requires at least: 7.0
 * WC tests up to: 9.2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

define( 'WC_POS_VERSION', '1.9.2' );
define( 'WC_POS_FILE', __FILE__ );
define( 'WC_POS_PATH', plugin_dir_path( __FILE__ ) );
define( 'WC_POS_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoload Classes using PSR-4 standard.
 */
require_once WC_POS_PATH . 'includes/Autoloader.php';
WCPOS\Autoloader::register();

/**
 * Main Plugin Bootstrap Class
 */
final class WC_POS_Pro {

    private static $instance = null;

    public static function get_instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->init_hooks();
    }

    private function init_hooks() {
        // Note: activation/deactivation hooks are registered at file-load time
        // below the class definition — they cannot fire from inside plugins_loaded.
        add_action( 'plugins_loaded', array( $this, 'init_plugin' ) );
    }

    public function activate() {
        // Ensure WooCommerce is active.
        if ( ! class_exists( 'WooCommerce' ) ) {
            deactivate_plugins( plugin_basename( WC_POS_FILE ) );
            wp_die( esc_html__( 'WooCommerce POS Pro requires WooCommerce to be installed and active.', 'wc-pos-pro' ) );
        }

        // Install Custom Database Tables.
        WCPOS\Database\Tables::create_tables();

        // Seed a "default" branch so registers/shifts/orders that default to
        // branch_id = 'default' (the schema default) point at a real row
        // instead of an orphaned reference — this matters for single-location
        // stores that never explicitly create a branch of their own.
        $this->seed_default_branch();

        // Register Capabilities.
        WCPOS\Admin\Permissions::register_capabilities();

        $this->register_rewrite_rules();
        flush_rewrite_rules();
    }

    /**
     * Insert a "default" branch row if one doesn't already exist. Idempotent —
     * safe to call on every activation (e.g. after a deactivate/reactivate).
     */
    private function seed_default_branch() {
        global $wpdb;
        $table = $wpdb->prefix . 'wc_pos_branches';

        $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %s", 'default' ) );
        if ( $exists ) {
            return;
        }

        $wpdb->insert( $table, array(
            'id'     => 'default',
            'name'   => __( 'Main Branch', 'wc-pos-pro' ),
            'status' => 'active',
        ) );
    }

    /**
     * Cheap existence check so init_plugin() doesn't error out on a site
     * where the plugin was just updated but hasn't been reactivated yet
     * (i.e. the branches table may not exist for a brief window).
     */
    private function table_exists( $table_name ) {
        global $wpdb;
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
        return $found === $table_name;
    }

    public function deactivate() {
        flush_rewrite_rules();
    }

    public function init_plugin() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }

        global $wpdb;

        // Register Rewrite Rules for /pos route.
        add_action( 'init', array( $this, 'register_rewrite_rules' ) );
        add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
        add_action( 'template_redirect', array( $this, 'handle_terminal_template' ) );

        // Block customer-facing order emails from being sent to the
        // auto-generated @pos.local placeholder address used for walk-in
        // customers with no real email on file (see
        // REST_Server::create_customer()). Never touches the admin
        // "New Order" notification, and never affects a real customer
        // email, online or POS-entered.
        add_filter( 'woocommerce_email_recipient_customer_processing_order', array( $this, 'block_pos_local_email' ), 10, 2 );
        add_filter( 'woocommerce_email_recipient_customer_completed_order', array( $this, 'block_pos_local_email' ), 10, 2 );
        add_filter( 'woocommerce_email_recipient_customer_on_hold_order', array( $this, 'block_pos_local_email' ), 10, 2 );
        add_filter( 'woocommerce_email_recipient_customer_invoice', array( $this, 'block_pos_local_email' ), 10, 2 );

        // Bug fix: the four filters above only cover WooCommerce's own
        // order-status emails — but every new POS customer (including
        // walk-ins with no real email) gets a genuine WordPress user
        // account created via wp_create_user(), which other plugins can
        // independently hook into. A separate email-verification plugin,
        // for example, sends its own "please activate your account" email
        // straight to whatever address that account was created with —
        // completely bypassing the WooCommerce-specific filters above.
        // Rather than try to enumerate every plugin that might attempt to
        // email a placeholder address, block it at the source every email
        // in WordPress passes through: pre_wp_mail can short-circuit
        // wp_mail() entirely before anything is sent, for any recipient
        // ending in @pos.local, regardless of which plugin or hook
        // triggered it.
        //
        // Bug fix: pre_wp_mail used to cancel the WHOLE email if any one
        // recipient was a placeholder, so real recipients on the same email
        // never got it either. The 'wp_mail' filter now removes just the
        // placeholder addresses, and pre_wp_mail only cancels the email when
        // no real recipient is left.
        add_filter( 'wp_mail', array( $this, 'strip_pos_local_recipients' ), 999 );
        add_filter( 'pre_wp_mail', array( $this, 'block_pos_local_wp_mail' ), 10, 2 );

        // Initialize API Endpoints.
        WCPOS\API\REST_Server::get_instance();

        // Initialize Branch Management API. (Previously defined but never
        // instantiated — its REST routes were unreachable/404 until this call.)
        WCPOS\API\Branches_Controller::init();

        // Self-healing table check. activate() runs Tables::create_tables()
        // once, but dbDelta() can occasionally fail to create a table on some
        // hosting setups without throwing a visible error — as happened here
        // with wc_pos_branches. Rather than require a manual deactivate/
        // reactivate to retry, re-verify all expected tables whenever the
        // plugin version changes (covers a fresh activation gap immediately,
        // and re-checks again on every future update) and recreate anything
        // missing. dbDelta() is always safe to re-run — it won't touch
        // existing data, only creates what's missing or brings schema in line.
        //
        // Bug fix: this previously only called create_tables() when a table
        // was found COMPLETELY missing — so a table that already existed
        // from an earlier version, but was missing a newly-added COLUMN
        // (e.g. transfer_sales, added to wc_pos_shifts for the Bank
        // Transfer feature), never got that column added. dbDelta() only
        // ever runs when re-invoked; "table exists" isn't the same as
        // "schema is current." Any query referencing a column that hadn't
        // actually been added yet would fail with a genuine database error
        // — which is exactly what happened on shift close. Now it always
        // re-runs on a version change, regardless of whether any table was
        // fully missing, since dbDelta() is safe and idempotent either way.
        $verified_version = get_option( 'wc_pos_tables_verified_version', '' );
        if ( $verified_version !== WC_POS_VERSION ) {
            WCPOS\Database\Tables::create_tables();
            update_option( 'wc_pos_tables_verified_version', WC_POS_VERSION );
        }

        // Belt-and-braces: also seed the default branch here, not just in
        // activate(). This plugin may already be active on existing sites,
        // where activate() won't re-fire just because this code was added —
        // it only runs on a fresh activation or a manual deactivate/reactivate.
        // seed_default_branch() is idempotent (one indexed lookup), so this
        // is safe to call on every load.
        if ( $this->table_exists( $wpdb->prefix . 'wc_pos_branches' ) ) {
            $this->seed_default_branch();
        }

        // Initialize Admin Submenu.
        if ( is_admin() ) {
            WCPOS\Admin\AdminMenu::get_instance();
        }

        // Register POS Order Hooks.
        WCPOS\Orders\SalesEngine::init_hooks();

        // Register Inventory Integrity Listeners.
        WCPOS\POS\Inventory::init_hooks();
    }

    public function register_rewrite_rules() {
        add_rewrite_rule( '^pos/?$', 'index.php?wc_pos_terminal=1', 'top' );
    }

    public function register_query_vars( $vars ) {
        $vars[] = 'wc_pos_terminal';
        return $vars;
    }

    /**
     * Empties the recipient for a customer-facing order email if it's one
     * of the auto-generated @pos.local placeholder addresses — an empty
     * recipient makes WooCommerce silently skip sending that email, since
     * there's no real person on the other end to receive it.
     */
    public function block_pos_local_email( $recipient, $order ) {
        if ( ! $recipient || ! is_string( $recipient ) ) {
            return $recipient;
        }
        // WooCommerce recipients are a comma-separated list; drop only the
        // placeholder addresses and keep any real ones.
        $kept = array_filter( array_map( 'trim', explode( ',', $recipient ) ), function ( $address ) {
            return '' !== $address && ! self::is_pos_placeholder_address( $address );
        } );
        return implode( ',', $kept );
    }

    /**
     * True for an auto-generated walk-in placeholder address, including the
     * "Name <address>" form. Matches the domain exactly, so an address like
     * someone@pos.localhost.com is not caught.
     */
    public static function is_pos_placeholder_address( $address ) {
        return is_string( $address ) && 1 === preg_match( '/@pos\.local\s*>?\s*$/i', trim( $address ) );
    }

    /**
     * 'wp_mail' filter: remove placeholder addresses from the recipient
     * list, leaving every real recipient in place.
     */
    public function strip_pos_local_recipients( $atts ) {
        if ( ! is_array( $atts ) || empty( $atts['to'] ) ) {
            return $atts;
        }
        $to_list = is_array( $atts['to'] ) ? $atts['to'] : explode( ',', $atts['to'] );
        $kept    = array_values( array_filter( array_map( 'trim', $to_list ), function ( $address ) {
            return '' !== $address && ! self::is_pos_placeholder_address( $address );
        } ) );

        if ( count( $kept ) < count( array_filter( array_map( 'trim', $to_list ) ) ) ) {
            // Lets block_pos_local_wp_mail() tell "only placeholders" apart
            // from an email that never had a To address.
            $atts['wc_pos_removed_placeholders'] = true;
        }
        $atts['to'] = $kept;
        return $atts;
    }

    /**
     * Short-circuits wp_mail() entirely — before anything is actually sent
     * — whenever every recipient is one of the auto-generated @pos.local
     * placeholder addresses. Catches emails from ANY plugin, not just
     * WooCommerce's own order emails (block_pos_local_email() above only
     * covers those four specific hooks). Returning true here tells
     * wp_mail() "this was handled, don't actually send it" without
     * throwing an error — there's no real person behind the address, so
     * there's nothing to actually deliver.
     */
    public function block_pos_local_wp_mail( $return, $atts ) {
        if ( null !== $return ) {
            return $return; // Another plugin already handled this email.
        }

        $to      = $atts['to'] ?? '';
        $to_list = is_array( $to ) ? $to : explode( ',', (string) $to );
        $real    = array_filter( array_map( 'trim', $to_list ), function ( $address ) {
            return '' !== $address && ! self::is_pos_placeholder_address( $address );
        } );

        // Cancel only when placeholders were removed (or are still present)
        // and no real recipient is left. An email with real recipients
        // still goes out, and an email this plugin didn't touch is left
        // alone.
        $had_placeholders = ! empty( $atts['wc_pos_removed_placeholders'] ) || count( $real ) < count( array_filter( array_map( 'trim', $to_list ) ) );
        if ( $had_placeholders && empty( $real ) ) {
            return true;
        }

        return $return;
    }

    public function handle_terminal_template() {
        // Only respond to the registered query var — drop the raw $_GET fallbacks
        // that bypassed the rewrite system and introduced an undocumented access path.
        if ( ! get_query_var( 'wc_pos_terminal' ) ) {
            return;
        }

        if ( ! is_user_logged_in() || ( ! current_user_can( 'process_wc_pos_sales' ) && ! current_user_can( 'read_private_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) ) {
            auth_redirect();
        }

        $template_file = WC_POS_PATH . 'templates/pos-terminal.php';
        if ( file_exists( $template_file ) ) {
            include $template_file;
            exit;
        }
    }
}

function wc_pos_pro() {
    return WC_POS_Pro::get_instance();
}

// Activation / deactivation hooks must be registered at file-load time,
// not inside a plugins_loaded callback — WordPress fires them before that hook.
register_activation_hook( WC_POS_FILE, array( wc_pos_pro(), 'activate' ) );
register_deactivation_hook( WC_POS_FILE, array( wc_pos_pro(), 'deactivate' ) );

wc_pos_pro();