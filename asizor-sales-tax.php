<?php
/**
 * Plugin Name:          Asizor Sales Tax for WooCommerce
 * Plugin URI:           https://asizor.com/woocommerce
 * Description:          Real-time US sales tax at checkout through the Asizor service, plus nexus tracking.
 * Version:              0.1.1
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 11.0
 * WC tested up to:      11.3
 * Author:               Asizor
 * Author URI:           https://asizor.com
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          asizor-sales-tax
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

defined( 'ASIZOR_ST_VERSION' ) || define( 'ASIZOR_ST_VERSION', '0.1.1' );
defined( 'ASIZOR_ST_FILE' ) || define( 'ASIZOR_ST_FILE', __FILE__ );
defined( 'ASIZOR_ST_DIR' ) || define( 'ASIZOR_ST_DIR', plugin_dir_path( __FILE__ ) );

require_once ASIZOR_ST_DIR . 'includes/class-plugin.php';

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ASIZOR_ST_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ASIZOR_ST_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( class_exists( 'WooCommerce' ) ) {
			Asizor_Plugin::instance()->boot();
			return;
		}
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Asizor Sales Tax needs WooCommerce.', 'asizor-sales-tax' ) . '</p></div>';
			}
		);
	}
);
