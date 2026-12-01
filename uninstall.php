<?php
/**
 * WooCommerce POS Pro Uninstall Procedure
 *
 * Runs only when the plugin is deleted. Nothing is removed unless the store
 * owner ticked "Remove Data" in POS > Settings. WooCommerce orders and
 * products (including the _wc_pos_* meta on POS orders) are never deleted,
 * so past sales stay intact and readable.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

if ( ! get_option( 'wc_pos_remove_data_on_uninstall', false ) ) {
    // Keep everything; only forget the schema check so a reinstall re-verifies tables.
    delete_option( 'wc_pos_tables_verified_version' );
    return;
}

// 1. Custom tables.
$tables = array(
    'wc_pos_registers',
    'wc_pos_shifts',
    'wc_pos_inventory_logs',
    'wc_pos_transfers',
    'wc_pos_branches',
    'wc_pos_branch_stock',
    'wc_pos_tax_rates',
    'wc_pos_gift_cards', // Removed feature; dropped in case an older version created it.
);
foreach ( $tables as $table ) {
    $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

// 2. Options: every setting plus internal state (version markers, checkout locks).
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like( 'wc_pos_' ) . '%'
    )
);
wp_cache_flush();

// 3. Cashier PINs and lockout counters.
foreach ( array( '_wc_pos_pin_hash', '_wc_pos_pin_failed_attempts', '_wc_pos_pin_locked_until' ) as $meta_key ) {
    delete_metadata( 'user', 0, $meta_key, '', true );
}

// 4. Custom capabilities and the POS Cashier role. Users who only had the
//    POS Cashier role are given the site's default role so they aren't left
//    with no role at all.
$pos_caps = array( 'manage_wc_pos', 'process_wc_pos_sales', 'override_wc_pos_prices', 'manage_wc_pos_branches' );
foreach ( wp_roles()->role_objects as $role ) {
    foreach ( $pos_caps as $cap ) {
        if ( $role->has_cap( $cap ) ) {
            $role->remove_cap( $cap );
        }
    }
}

$cashiers = get_users( array( 'role' => 'pos_cashier', 'fields' => 'ID' ) );
foreach ( $cashiers as $user_id ) {
    $user = new WP_User( $user_id );
    $user->remove_role( 'pos_cashier' );
    if ( empty( $user->roles ) ) {
        $user->set_role( get_option( 'default_role', 'subscriber' ) );
    }
}
remove_role( 'pos_cashier' );
