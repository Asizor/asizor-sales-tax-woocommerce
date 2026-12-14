<?php
/**
 * Bootstrap behaviour: compatibility declarations and no network hooks before connecting.
 *
 * @package Asizor_Sales_Tax
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Tests for the main plugin file and Asizor_Plugin.
 */
class PluginBootstrapTest extends TestCase {

	/**
	 * Callbacks captured from add_action, by hook.
	 *
	 * @var array
	 */
	private $callbacks = array();

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'plugin_dir_path' )->alias(
			function ( $file ) {
				return dirname( $file ) . '/';
			}
		);
		FeaturesUtil::$declared = array();
		$this->callbacks        = array();
	}

	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}

	private function load_plugin() {
		foreach ( array( 'before_woocommerce_init', 'plugins_loaded' ) as $hook ) {
			Actions\expectAdded( $hook )->once()->whenHappen(
				function ( $callback ) use ( $hook ) {
					$this->callbacks[ $hook ] = $callback;
				}
			);
		}
		require dirname( __DIR__, 2 ) . '/asizor-sales-tax.php';
	}

	public function test_declares_hpos_and_blocks_compatibility() {
		$this->load_plugin();

		call_user_func( $this->callbacks['before_woocommerce_init'] );

		$features = array();
		foreach ( FeaturesUtil::$declared as $declaration ) {
			$features[ $declaration[0] ] = $declaration[2];
		}
		$this->assertSame(
			array(
				'custom_order_tables'  => true,
				'cart_checkout_blocks' => true,
			),
			$features
		);
	}

	public function test_no_network_hooks_or_calls_before_connecting() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test stand-in.
		}
		Functions\when( 'get_option' )->justReturn( array() );
		Actions\expectAdded( 'woocommerce_after_calculate_totals' )->never();
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_remote_request' )->never();

		$this->load_plugin();
		call_user_func( $this->callbacks['plugins_loaded'] );

		$this->assertFalse( Asizor_Plugin::instance()->is_connected() );
	}
}
