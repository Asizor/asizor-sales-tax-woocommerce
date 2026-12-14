<?php
/**
 * Shared WooCommerce stand-ins for the checkout tax tests (cart, session, shipping, orders).
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

require_once __DIR__ . '/WpTestCase.php';

/**
 * Minimal woocommerce_tax_rates stand-in: one id per (state, label, rate).
 */
class Asizor_CT_Wpdb {
	public $prefix    = 'wp_';
	public $rows      = array();
	public $insert_id = 0;
	private $args     = array();

	public function prepare( $sql, ...$args ) {
		$this->args = $args;
		return $sql;
	}

	public function get_row( $sql ) {
		foreach ( $this->rows as $id => $row ) {
			if ( array( $row['tax_rate_state'], $row['tax_rate_name'], $row['tax_rate'] ) === array_slice( $this->args, 0, 3 ) ) {
				return (object) array(
					'tax_rate_id'       => $id,
					'tax_rate_priority' => $row['tax_rate_priority'],
				);
			}
		}
		return null;
	}

	public function insert( $table, $data ) {
		$this->insert_id                = count( $this->rows ) + 1;
		$this->rows[ $this->insert_id ] = $data;
		return 1;
	}

	public function update( $table, $data, $where ) {
		return 1;
	}
}

/**
 * Session stand-in.
 */
class Asizor_CT_Session {
	public $data = array();

	public function get( $key, $fallback = null ) {
		return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $fallback;
	}

	public function set( $key, $value ) {
		$this->data[ $key ] = $value;
	}
}

/**
 * Shipping rate stand-in.
 */
class Asizor_CT_Rate {
	public $cost;
	public $taxes = array();

	public function __construct( $cost ) {
		$this->cost = $cost;
	}

	public function get_cost() {
		return $this->cost;
	}

	public function set_taxes( $taxes ) {
		$this->taxes = $taxes;
	}
}

/**
 * WC() stand-in.
 */
class Asizor_CT_Woo {
	public $session;
	public $packages = array();

	public function __construct() {
		$this->session = new Asizor_CT_Session();
	}

	public function shipping() {
		return $this;
	}

	public function get_packages() {
		return $this->packages;
	}
}

/**
 * Customer stand-in.
 */
class Asizor_CT_Customer {
	public $fields = array(
		'shipping_address_1' => '1437 Bannock St',
		'shipping_city'      => 'Denver',
		'shipping_state'     => 'CO',
		'shipping_postcode'  => '80202',
		'shipping_country'   => 'US',
	);

	public function __call( $name, $args ) {
		$field = substr( $name, 4 );
		return isset( $this->fields[ $field ] ) ? $this->fields[ $field ] : '';
	}

	public function get_id() {
		return 0;
	}

	public function get_is_vat_exempt() {
		return false;
	}
}

/**
 * Product stand-in.
 */
class Asizor_CT_Product {
	public function get_id() {
		return 11;
	}

	public function get_parent_id() {
		return 0;
	}

	public function get_tax_status() {
		return 'taxable';
	}

	public function get_tax_class() {
		return '';
	}

	public function get_meta( $key, $single = true ) {
		return '';
	}
}

/**
 * Cart stand-in recording every setter.
 */
class Asizor_CT_Cart {
	public $cart_contents = array();
	public $fees          = array();
	public $set           = array();
	public $subtotal      = '100.00';
	public $discount      = '0';
	public $shipping      = '5.00';
	public $fee_total     = '0';
	public $total         = '105.00';
	public $total_tax     = 0;
	public $customer;

	public function __construct() {
		$this->customer = new Asizor_CT_Customer();
	}

	public function __call( $name, $args ) {
		if ( 0 === strpos( $name, 'set_' ) ) {
			$this->set[ substr( $name, 4 ) ] = $args[0];
			return null;
		}
		throw new BadMethodCallException( $name );
	}

	public function get_cart() {
		return $this->cart_contents;
	}

	public function get_fees() {
		return $this->fees;
	}

	public function get_customer() {
		return $this->customer;
	}

	public function needs_shipping() {
		return true;
	}

	public function is_empty() {
		return ! $this->cart_contents;
	}

	public function get_total( $context = 'view' ) {
		return $this->total;
	}

	public function get_total_tax() {
		return $this->total_tax;
	}

	public function get_subtotal() {
		return $this->subtotal;
	}

	public function get_discount_total() {
		return $this->discount;
	}

	public function get_shipping_total() {
		return $this->shipping;
	}

	public function get_fee_total() {
		return $this->fee_total;
	}

	/**
	 * Adds a taxable line.
	 *
	 * @param string $key    Cart item key.
	 * @param string $amount Line total.
	 * @param int    $qty    Quantity.
	 */
	public function add_line( $key, $amount, $qty = 1 ) {
		$this->cart_contents[ $key ] = array(
			'data'       => new Asizor_CT_Product(),
			'quantity'   => $qty,
			'line_total' => $amount,
		);
	}
}

/**
 * Order stand-in with HPOS-style meta and notes.
 */
class Asizor_FB_Order {
	public $id    = 42;
	public $meta  = array();
	public $notes = array();
	public $saves = 0;

	public function get_id() {
		return $this->id;
	}

	public function get_meta( $key ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}

	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}

	public function add_order_note( $note ) {
		$this->notes[] = $note;
		return count( $this->notes );
	}

	public function save() {
		++$this->saves;
		return $this->id;
	}
}

/**
 * Base: WooCommerce money helpers, fake WC(), fake $wpdb, and a Denver answer.
 */
abstract class CheckoutTestCase extends WpTestCase {

	/**
	 * WC() stand-in.
	 *
	 * @var Asizor_CT_Woo
	 */
	public $woo;

	/**
	 * Mail sent, as [to, subject, body].
	 *
	 * @var array
	 */
	public $mail = array();

	protected function set_up() {
		parent::set_up();
		global $wpdb;
		$wpdb       = new Asizor_CT_Wpdb();
		$this->woo  = new Asizor_CT_Woo();
		$this->mail = array();
		$cache      = array();
		Functions\when( 'WC' )->alias(
			function () {
				return $this->woo;
			}
		);
		Functions\when( 'wc_add_number_precision' )->alias(
			function ( $v ) {
				return (float) $v * 100;
			}
		);
		Functions\when( 'wc_remove_number_precision' )->alias(
			function ( $v ) {
				return $v / 100;
			}
		);
		Functions\when( 'wc_format_decimal' )->alias(
			function ( $v, $dp = false ) {
				return false === $dp ? (string) $v : number_format( (float) $v, $dp, '.', '' );
			}
		);
		Functions\when( 'wc_prices_include_tax' )->justReturn( false );
		Functions\when( 'sanitize_text_field' )->alias(
			function ( $s ) {
				return trim( strip_tags( $s ) );
			}
		);
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_date' )->justReturn( 'December 12, 9:00 am' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'doing_action' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_cache_get' )->alias(
			function ( $key, $group = '' ) use ( &$cache ) {
				return isset( $cache[ $group . $key ] ) ? $cache[ $group . $key ] : false;
			}
		);
		Functions\when( 'wp_cache_set' )->alias(
			function ( $key, $value, $group = '' ) use ( &$cache ) {
				$cache[ $group . $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $body ) {
				$this->mail[] = array( $to, $subject, $body );
				return true;
			}
		);
		$this->options['admin_email'] = 'owner@shop.example.com';
		Asizor_Calculator::reset();
	}

	/**
	 * A two-line Denver answer: CO state 2.9%, Denver city 4.81%, plus shipping.
	 *
	 * @param array $overrides Top-level fields to replace.
	 * @return array
	 */
	protected function denver_answer( $overrides = array() ) {
		$component = function ( $name, $type, $rate, $taxable, $tax, $uncertain = false ) {
			return array(
				'jurisdiction_id' => strtolower( str_replace( ' ', '-', $name ) ),
				'name'            => $name,
				'type'            => $type,
				'rate'            => $rate,
				'taxable_amount'  => $taxable,
				'tax'             => $tax,
				'uncertain'       => $uncertain,
			);
		};
		return array_merge(
			array(
				'lines'      => array(
					array(
						'id'         => 'a1',
						'amount'     => '40.00',
						'tax'        => '3.08',
						'tax_range'  => null,
						'components' => array(
							$component( 'Colorado State', 'state', '0.029', '40.00', '1.16' ),
							$component( 'Denver City', 'city', '0.0481', '40.00', '1.92' ),
						),
					),
					array(
						'id'         => 'b2',
						'amount'     => '60.00',
						'tax'        => '4.63',
						'tax_range'  => null,
						'components' => array(
							$component( 'Colorado State', 'state', '0.029', '60.00', '1.74' ),
							$component( 'Denver City', 'city', '0.0481', '60.00', '2.89' ),
						),
					),
				),
				'shipping'   => array(
					'amount'     => '5.00',
					'tax'        => '0.39',
					'components' => array(
						$component( 'Colorado State', 'state', '0.029', '5.00', '0.15' ),
						$component( 'Denver City', 'city', '0.0481', '5.00', '0.24' ),
					),
				),
				'totals'     => array(
					'taxable_amount' => '105.00',
					'tax'            => '8.10',
					'tax_range'      => null,
				),
				'collecting' => true,
				'unresolved' => array(),
			),
			$overrides
		);
	}

	/**
	 * A cart with lines a1 (40.00) and b2 (60.00) and one 5.00 shipping rate chosen.
	 *
	 * @return Asizor_CT_Cart
	 */
	protected function denver_cart() {
		$cart = new Asizor_CT_Cart();
		$cart->add_line( 'a1', '40.00', 2 );
		$cart->add_line( 'b2', '60.00' );
		$this->woo->packages = array( array( 'rates' => array( 'flat_rate:1' => new Asizor_CT_Rate( '5.00' ) ) ) );
		$this->woo->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );
		return $cart;
	}

	/**
	 * Rate id the fake table gave a jurisdiction.
	 *
	 * @param string $name Label.
	 * @return int
	 */
	protected function rate_id( $name ) {
		global $wpdb;
		foreach ( $wpdb->rows as $id => $row ) {
			if ( $name === $row['tax_rate_name'] ) {
				return $id;
			}
		}
		$this->fail( "no rate row for $name" );
	}
}
