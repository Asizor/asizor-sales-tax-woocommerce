<?php
/**
 * Integration bootstrap: the WordPress test suite with WooCommerce and this plugin loaded.
 *
 * Runs in the wp-env tests-cli container (WP_TESTS_DIR is set there):
 *   npx wp-env run tests-cli --env-cwd=wp-content/plugins/asizor-sales-tax vendor/bin/phpunit -c phpunit-integration.xml.dist
 *
 * @package Asizor_Sales_Tax
 */

$asizor_plugin_dir = dirname( __DIR__, 2 );
$asizor_tests_dir  = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit';

if ( ! file_exists( $asizor_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$asizor_tests_dir}. Run inside wp-env tests-cli.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit( 1 );
}

require_once $asizor_plugin_dir . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $asizor_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	function () use ( $asizor_plugin_dir ) {
		$plugins = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : ABSPATH . 'wp-content/plugins';
		// wp-env names a zip-installed plugin's folder after the zip (a WooCommerce beta is not in /woocommerce).
		$woo = glob( $plugins . '/*/woocommerce.php' );
		if ( empty( $woo ) ) {
			fwrite( STDERR, "WooCommerce not found under {$plugins}.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			exit( 1 );
		}
		require_once $woo[0];
		// Connected to the mock API (no HTTP leaves the process: the tests answer through pre_http_request).
		// wp-env maps tests/mu-plugins onto wp-content/mu-plugins, so WordPress core usually loaded this file
		// already under another path; require_once does not dedupe across paths (a redeclare fatal, exit 255).
		if ( ! function_exists( 'asizor_test_api_base' ) ) {
			require_once $asizor_plugin_dir . '/tests/mu-plugins/asizor-test-config.php';
		}
		require_once $asizor_plugin_dir . '/asizor-sales-tax.php';
	}
);

tests_add_filter(
	'setup_theme',
	function () {
		// WooCommerce tables (orders, HPOS, Action Scheduler) are created once here: inside a test the suite
		// turns CREATE TABLE into temporary tables that vanish.
		WC_Install::install();
		$sync = wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
		if ( ! $sync->check_orders_table_exists() ) {
			$sync->create_database_tables();
		}
		$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		wp_roles();
	}
);

require $asizor_tests_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/class-asizor-integration-test-case.php';
