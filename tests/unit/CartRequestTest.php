<?php
/**
 * Asizor_Cart_Request: destination guards, line building, exemptions, determinism.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-category-map.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-cart-request.php';

/**
 * Product stand-in.
 */
class Asizor_CR_Fake_Product {
	public $id;
	public $parent_id  = 0;
	public $tax_status = 'taxable';
	public $tax_class  = '';
	public $meta       = array();
	public $name       = 'Widget';

	public function __construct( $id, array $props = array() ) {
		$this->id = $id;
		foreach ( $props as $k => $v ) {
			$this->$k = $v;
		}
	}

	public function get_id() {
		return $this->id;
	}

	public function get_parent_id() {
		return $this->parent_id;
	}

	public function get_tax_status() {
		return $this->tax_status;
	}

	public function get_tax_class() {
		return $this->tax_class;
	}

	public function get_meta( $key, $single = true ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}
}

/**
 * Customer stand-in: get_{billing|shipping}_{field}() read from $fields.
 */
class Asizor_CR_Fake_Customer {
	public $id         = 0;
	public $vat_exempt = false;
	public $fields     = array();

	public function __call( $name, $args ) {
		$field = substr( $name, 4 );
		return isset( $this->fields[ $field ] ) ? $this->fields[ $field ] : '';
	}

	public function get_id() {
		return $this->id;
	}

	public function get_is_vat_exempt() {
		return $this->vat_exempt;
	}
}

/**
 * Cart stand-in.
 */
class Asizor_CR_Fake_Cart {
	public $customer;
	public $items          = array();
	public $fees           = array();
	public $needs_shipping = true;
	public $shipping_total = 5;

	public function get_customer() {
		return $this->customer;
	}

	public function get_cart() {
		return $this->items;
	}

	public function get_fees() {
		return $this->fees;
	}

	public function needs_shipping() {
		return $this->needs_shipping;
	}

	public function get_shipping_total() {
		return $this->shipping_total;
	}
}

/**
 * Tests for Asizor_Cart_Request.
 */
class CartRequestTest extends TestCase {

	private $settings;
	private $user_meta;
	private $prices_include_tax;

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		$this->settings           = array();
		$this->user_meta          = array();
		$this->prices_include_tax = false;
		Functions\when( 'wc_prices_include_tax' )->alias(
			function () {
				return $this->prices_include_tax;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return 'asizor_settings' === $name ? $this->settings : $default;
			}
		);
		Functions\when( 'get_user_meta' )->alias(
			function ( $id, $key ) {
				return isset( $this->user_meta[ $id ][ $key ] ) ? $this->user_meta[ $id ][ $key ] : '';
			}
		);
		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'wc_get_product_term_ids' )->justReturn( array() );
		Functions\when( 'wc_format_decimal' )->alias(
			function ( $n, $dp ) {
				return number_format( (float) $n, $dp, '.', '' );
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}

	private function cart( array $address = array(), $type = 'shipping' ) {
		$address  = array_merge(
			array(
				'address_1' => ' 1600  Main St ',
				'address_2' => '',
				'city'      => ' Denver ',
				'state'     => 'co',
				'postcode'  => '80202',
				'country'   => 'US',
			),
			$address
		);
		$customer = new Asizor_CR_Fake_Customer();
		foreach ( $address as $k => $v ) {
			$customer->fields[ "{$type}_{$k}" ] = $v;
		}
		$cart           = new Asizor_CR_Fake_Cart();
		$cart->customer = $customer;
		$cart->items    = array(
			'bbb' => array(
				'data'       => new Asizor_CR_Fake_Product( 11 ),
				'quantity'   => 2,
				'line_total' => 40,
			),
			'aaa' => array(
				'data'       => new Asizor_CR_Fake_Product( 12 ),
				'quantity'   => 1,
				'line_total' => 9.5,
			),
		);
		return $cart;
	}

	public function test_us_shipping_cart_becomes_one_request() {
		$req = Asizor_Cart_Request::from_cart( $this->cart() );

		$this->assertSame(
			array(
				'address'         => array(
					'line1'       => '1600 Main St',
					'city'        => 'Denver',
					'state'       => 'CO',
					'postal_code' => '80202',
					'country'     => 'US',
				),
				'lines'           => array(
					array(
						'id'       => 'aaa',
						'amount'   => '9.50',
						'quantity' => 1,
						'taxable'  => true,
					),
					array(
						'id'       => 'bbb',
						'amount'   => '40.00',
						'quantity' => 2,
						'taxable'  => true,
					),
				),
				'shipping_amount' => '5.00',
			),
			$req['body']
		);
		$this->assertMatchesRegularExpression( '/^asizor_cart_[0-9a-f]{40}$/', $req['key'] );
	}

	public function test_zip_plus_four_is_kept() {
		$req = Asizor_Cart_Request::from_cart( $this->cart( array( 'postcode' => '80202-1234' ) ) );
		$this->assertSame( '80202-1234', $req['body']['address']['postal_code'] );
	}

	public function test_invalid_destinations_yield_no_request() {
		foreach ( array(
			array( 'country' => 'CA' ),
			array( 'postcode' => '8020' ),
			array( 'postcode' => '80202-12' ),
			array( 'postcode' => 'K1A 0B1' ),
			array( 'state' => 'ZZ' ),
			array( 'state' => 'Colorado' ),
		) as $bad ) {
			$this->assertNull( Asizor_Cart_Request::from_cart( $this->cart( $bad ) ), wp_json_encode( $bad ) );
		}
	}

	public function test_tax_inclusive_store_yields_no_request() {
		$this->prices_include_tax = true;
		$this->assertNull( Asizor_Cart_Request::from_cart( $this->cart() ) );
	}

	public function test_billing_address_used_when_cart_does_not_ship() {
		$cart                 = $this->cart( array( 'postcode' => '10001', 'state' => 'NY' ), 'billing' );
		$cart->needs_shipping = false;
		$req                  = Asizor_Cart_Request::from_cart( $cart );

		$this->assertSame( 'NY', $req['body']['address']['state'] );
		$this->assertArrayNotHasKey( 'shipping_amount', $req['body'] );

		$cart->needs_shipping = true; // Now the (empty) shipping address is the destination.
		$this->assertNull( Asizor_Cart_Request::from_cart( $cart ) );
	}

	public function test_tax_status_none_and_shipping_send_taxable_false() {
		$cart = $this->cart();
		$cart->items['aaa']['data']->tax_status = 'none';
		$cart->items['bbb']['data']->tax_status = 'shipping';
		$req = Asizor_Cart_Request::from_cart( $cart );

		$this->assertFalse( $req['body']['lines'][0]['taxable'] );
		$this->assertFalse( $req['body']['lines'][1]['taxable'] );
	}

	public function test_category_comes_from_the_map_and_is_omitted_when_unmapped() {
		$this->settings = array( 'class_map' => array( 'reduced-rate' => 'food_grocery' ) );
		$cart           = $this->cart();
		$cart->items['aaa']['data']->tax_class = 'reduced-rate';
		$req = Asizor_Cart_Request::from_cart( $cart );

		$this->assertSame( 'food_grocery', $req['body']['lines'][0]['category'] );
		$this->assertArrayNotHasKey( 'category', $req['body']['lines'][1] );
	}

	public function test_fees_become_lines() {
		$cart       = $this->cart();
		$cart->fees = array(
			(object) array(
				'id'      => 'gift-wrap',
				'amount'  => 3,
				'total'   => 3,
				'taxable' => true,
			),
			(object) array(
				'id'      => 'handling',
				'amount'  => 2,
				'taxable' => false,
			),
		);
		$lines = Asizor_Cart_Request::from_cart( $cart )['body']['lines'];

		$this->assertSame(
			array(
				'id'       => 'fee_gift-wrap',
				'amount'   => '3.00',
				'quantity' => 1,
				'taxable'  => true,
			),
			$lines[2]
		);
		$this->assertSame( 'fee_handling', $lines[3]['id'] );
		$this->assertFalse( $lines[3]['taxable'] );
	}

	public function test_exemption_code_from_user_meta() {
		$cart               = $this->cart();
		$cart->customer->id = 7;
		$this->user_meta    = array( 7 => array( 'asizor_exemption_code' => 'nonprofit' ) );
		$req                = Asizor_Cart_Request::from_cart( $cart );

		$this->assertSame( 'nonprofit', $req['body']['exemption_code'] );
		$this->assertTrue( $req['body']['lines'][0]['taxable'] );
	}

	public function test_unknown_exemption_code_is_not_sent() {
		$cart               = $this->cart();
		$cart->customer->id = 7;
		$this->user_meta    = array( 7 => array( 'asizor_exemption_code' => 'friend' ) );

		$this->assertArrayNotHasKey( 'exemption_code', Asizor_Cart_Request::from_cart( $cart )['body'] );
	}

	public function test_vat_exempt_without_code_makes_every_line_untaxed_and_assumes_no_code() {
		$cart                       = $this->cart();
		$cart->customer->vat_exempt = true;
		$body                       = Asizor_Cart_Request::from_cart( $cart )['body'];

		$this->assertArrayNotHasKey( 'exemption_code', $body );
		$this->assertArrayNotHasKey( 'shipping_amount', $body );
		foreach ( $body['lines'] as $line ) {
			$this->assertFalse( $line['taxable'] );
		}
	}

	public function test_same_cart_twice_is_identical_and_product_names_do_not_change_the_key() {
		$a = Asizor_Cart_Request::from_cart( $this->cart() );
		$cart = $this->cart();
		$cart->items['aaa']['data']->name = 'Renamed';
		$b = Asizor_Cart_Request::from_cart( $cart );

		$this->assertSame( $a, $b );
	}

	public function test_empty_cart_yields_no_request() {
		$cart        = $this->cart();
		$cart->items = array();
		$this->assertNull( Asizor_Cart_Request::from_cart( $cart ) );
	}
}
