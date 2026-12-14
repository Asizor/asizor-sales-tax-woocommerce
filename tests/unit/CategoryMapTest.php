<?php
/**
 * Asizor_Category_Map: precedence and the cached category list.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-category-map.php';
require_once __DIR__ . '/CartRequestTest.php'; // Asizor_CR_Fake_Product.

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

/**
 * Tests for Asizor_Category_Map.
 */
class CategoryMapTest extends TestCase {

	private $settings;
	private $terms;
	private $parent_meta;
	private $transients;

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		$this->settings    = array(
			'class_map'       => array(
				'standard'     => 'general',
				'reduced-rate' => 'food_grocery',
			),
			'product_cat_map' => array(
				30 => 'clothing',
				20 => 'digital_goods',
			),
		);
		$this->terms       = array();
		$this->parent_meta = '';
		$this->transients  = array();
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return 'asizor_settings' === $name ? $this->settings : $default;
			}
		);
		Functions\when( 'wc_get_product_term_ids' )->alias(
			function ( $id ) {
				return isset( $this->terms[ $id ] ) ? $this->terms[ $id ] : array();
			}
		);
		Functions\when( 'wc_get_product' )->alias(
			function () {
				return new class( $this->parent_meta ) {
					private $meta;

					public function __construct( $meta ) {
						$this->meta = $meta;
					}

					public function get_meta() {
						return $this->meta;
					}
				};
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $k ) {
				return isset( $this->transients[ $k ] ) ? $this->transients[ $k ] : false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl ) {
				$this->transients[ $k ] = array( $v, $ttl );
				return true;
			}
		);
		Functions\when( 'is_wp_error' )->alias(
			function ( $v ) {
				return $v instanceof stdClass && isset( $v->wp_error );
			}
		);
	}

	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}

	public function test_product_override_wins() {
		$this->terms[1] = array( 30 );
		$p              = new Asizor_CR_Fake_Product( 1, array( 'meta' => array( '_asizor_category' => ' medical_devices ' ) ) );
		$this->assertSame( 'medical_devices', Asizor_Category_Map::for_product( $p ) );
	}

	public function test_variation_inherits_parent_override_and_categories() {
		$this->parent_meta = 'books';
		$v                 = new Asizor_CR_Fake_Product( 2, array( 'parent_id' => 1 ) );
		$this->assertSame( 'books', Asizor_Category_Map::for_product( $v ) );

		$this->parent_meta = '';
		$this->terms[1]    = array( 30 );
		$this->assertSame( 'clothing', Asizor_Category_Map::for_product( $v ) );
	}

	public function test_first_mapped_product_category_by_term_id_beats_tax_class() {
		$this->terms[1] = array( 99, 30, 20 ); // 99 unmapped; 20 is the lowest mapped id.
		$p              = new Asizor_CR_Fake_Product( 1, array( 'tax_class' => 'reduced-rate' ) );
		$this->assertSame( 'digital_goods', Asizor_Category_Map::for_product( $p ) );
	}

	public function test_tax_class_map_then_standard_then_omitted() {
		$this->assertSame( 'food_grocery', Asizor_Category_Map::for_product( new Asizor_CR_Fake_Product( 1, array( 'tax_class' => 'reduced-rate' ) ) ) );
		$this->assertSame( 'general', Asizor_Category_Map::for_product( new Asizor_CR_Fake_Product( 1 ) ) );
		$this->assertNull( Asizor_Category_Map::for_product( new Asizor_CR_Fake_Product( 1, array( 'tax_class' => 'zero-rate' ) ) ) );

		$this->settings = array();
		$this->assertNull( Asizor_Category_Map::for_product( new Asizor_CR_Fake_Product( 1 ) ) );
	}

	public function test_options_pages_through_the_list_and_caches_a_day() {
		$calls = array();
		$fetch = function ( $method, $path, $body, $context ) use ( &$calls ) {
			$calls[] = array( $method, $path, $context );
			return 1 === count( $calls )
				? array(
					'data'     => array(
						array(
							'id'   => 'books',
							'name' => 'Books',
						),
					),
					'has_more' => true,
				)
				: array(
					'data'     => array(
						array(
							'id'   => 'clothing',
							'name' => 'Clothing',
						),
					),
					'has_more' => false,
				);
		};

		$expected = array(
			'books'    => 'Books',
			'clothing' => 'Clothing',
		);
		$this->assertSame( $expected, Asizor_Category_Map::options( $fetch ) );
		$this->assertSame(
			array(
				array( 'GET', '/v1/tax/categories?limit=100', 'admin' ),
				array( 'GET', '/v1/tax/categories?limit=100&starting_after=books', 'admin' ),
			),
			$calls
		);
		$this->assertSame( array( $expected, DAY_IN_SECONDS ), $this->transients['asizor_category_options'] );

		$this->transients['asizor_category_options'] = $expected;
		$this->assertSame( $expected, Asizor_Category_Map::options( $fetch ) );
		$this->assertCount( 2, $calls );
	}

	public function test_options_returns_errors_uncached() {
		$error = (object) array( 'wp_error' => true );
		$this->assertSame(
			$error,
			Asizor_Category_Map::options(
				function () use ( $error ) {
					return $error;
				}
			)
		);
		$this->assertSame( array(), $this->transients );
	}
}
