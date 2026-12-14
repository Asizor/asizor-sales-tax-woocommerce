<?php
/**
 * Plugin Name: Asizor test config
 * Description: Test environments only. Points the plugin at the mock API and seeds a fake connection.
 *
 * Mapped as a must-use plugin by .wp-env.json, the Playground blueprint and the integration bootstrap,
 * never shipped (tests/ is excluded from the release zip).
 *
 * The mock API base comes from, in order: the ASIZOR_TEST_API_BASE constant, the asizor_test_api_base
 * option (the compatibility workflow sets it to the Docker gateway address so the WordPress container can
 * reach the mock on the runner), then http://127.0.0.1:8787.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * The mock API base URL.
 *
 * @return string
 */
function asizor_test_api_base() {
	if ( defined( 'ASIZOR_TEST_API_BASE' ) ) {
		return (string) ASIZOR_TEST_API_BASE;
	}
	$option = get_option( 'asizor_test_api_base' );
	return is_string( $option ) && '' !== $option ? $option : 'http://127.0.0.1:8787';
}

/**
 * The current host as the plugin's site guard computes it (host plus port).
 *
 * @return string
 */
function asizor_test_current_host() {
	$parts = wp_parse_url( home_url() );
	$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
	return isset( $parts['port'] ) ? $host . ':' . (int) $parts['port'] : $host;
}

/**
 * Writes a connected-store option with a fake, long-lived token, so no refresh is ever attempted.
 */
function asizor_test_seed_connection() {
	$connection = array(
		'access_token'  => 'test-access-token',
		'refresh_token' => 'test-refresh-token',
		'expires_at'    => time() + 10 * YEAR_IN_SECONDS,
		'environment'   => 'production',
		'site_host'     => asizor_test_current_host(),
		'site_id'       => 'test-site',
		'client_id'     => 'test-client',
		'connected_at'  => time(),
	);
	delete_option( 'asizor_connection' );
	add_option( 'asizor_connection', $connection, '', 'no' );
	update_option( 'asizor_test_seeded', 1, false );
}

add_filter( 'asizor_sales_tax_api_base', 'asizor_test_api_base' );

// Seed once, so a test can disconnect and see the result. ?asizor_test_reset=1 (an administrator) re-seeds.
if ( ! get_option( 'asizor_test_seeded' ) ) {
	asizor_test_seed_connection();
}
add_action(
	'init',
	function () {
		if ( isset( $_GET['asizor_test_reset'] ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			asizor_test_seed_connection();
			delete_transient( 'asizor_store_status' );
			// Cached cart answers: every spec starts by asking the mock.
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_asizor_cart_' ) . '%', $wpdb->esc_like( '_transient_timeout_asizor_cart_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			delete_option( 'asizor_last_good' );
			delete_option( 'asizor_incident' );
			wp_cache_flush();
			delete_user_meta( get_current_user_id(), 'asizor_widget_dismissed' );
			delete_user_meta( get_current_user_id(), 'asizor_widget_had_callout' );
		}
	}
);

// ?asizor_empty_cart=1 empties the visitor's cart (e2e specs start every checkout from a known cart).
add_action(
	'wp_loaded',
	function () {
		if ( isset( $_GET['asizor_empty_cart'] ) && function_exists( 'WC' ) && WC()->cart ) { // phpcs:ignore WordPress.Security.NonceVerification
			WC()->cart->empty_cart();
		}
	}
);
