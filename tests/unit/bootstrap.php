<?php
/**
 * Unit test bootstrap: Composer autoload, Brain Monkey, and the few WooCommerce stand-ins the unit tests need.
 *
 * @package Asizor_Sales_Tax
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/' );
}

require_once __DIR__ . '/stubs.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-plugin.php';
require_once __DIR__ . '/WpTestCase.php';
require_once __DIR__ . '/CheckoutTestCase.php';
