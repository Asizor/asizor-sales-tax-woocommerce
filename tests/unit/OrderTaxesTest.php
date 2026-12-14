<?php
/**
 * Asizor_Order_Taxes: block-checkout restore after the native recalculation, admin Recalculate re-applies.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Order item stand-in (line_item, fee or shipping).
 */
class Asizor_OT_Item {
	public $type;
	public $total;
	public $taxes = array(
		'total'    => array(),
		'subtotal' => array(),
	);

	public function __construct( $type, $total ) {
		$this->type  = $type;
		$this->total = $total;
	}

	public function get_type() {
		return $this->type;
	}

	public function get_total() {
		return $this->total;
	}

	public function get_quantity() {
		return 1;
	}

	public function get_tax_status() {
		return 'taxable';
	}

	public function get_product() {
		return null;
	}

	public function get_taxes() {
		return $this->taxes;
	}

	public function set_taxes( $taxes ) {
		$this->taxes = $taxes;
	}
}

/**
 * Order stand-in.
 */
class Asizor_OT_Order extends Asizor_FB_Order {
	public $status          = 'processing';
	public $items           = array();
	public $calls           = array();
	public $shipping_fields = array(
		'shipping_address_1' => '1437 Bannock St',
		'shipping_city'      => 'Denver',
		'shipping_state'     => 'CO',
		'shipping_postcode'  => '80202',
		'shipping_country'   => 'US',
	);

	public function __call( $name, $args ) {
		$field = substr( $name, 4 );
		return isset( $this->shipping_fields[ $field ] ) ? $this->shipping_fields[ $field ] : '';
	}

	public function get_status() {
		return $this->status;
	}

	public function get_items( $types = 'line_item' ) {
		$types = (array) $types;
		return array_filter(
			$this->items,
			function ( $item ) use ( $types ) {
				return in_array( $item->type, $types, true );
			}
		);
	}

	public function get_fees() {
		return $this->get_items( 'fee' );
	}

	public function get_shipping_methods() {
		return $this->get_items( 'shipping' );
	}

	public function get_prices_include_tax() {
		return false;
	}

	public function get_customer_id() {
		return 0;
	}

	public function get_date_created() {
		return new DateTime( '2026-11-30 12:00:00', new DateTimeZone( 'UTC' ) );
	}

	public function get_shipping_total() {
		return '5.00';
	}

	public function get_total_tax() {
		return 0;
	}

	public function update_taxes() {
		$this->calls[] = 'update_taxes';
	}

	public function calculate_totals( $and_taxes = true ) {
		$this->calls[] = $and_taxes ? 'calculate_totals(true)' : 'calculate_totals(false)';
	}
}

/**
 * Tests for Asizor_Order_Taxes.
 */
class OrderTaxesTest extends CheckoutTestCase {

	protected function set_up() {
		parent::set_up();
		$this->connect();
	}

	private function denver_order() {
		$order        = new Asizor_OT_Order();
		$order->items = array(
			101 => new Asizor_OT_Item( 'line_item', '40.00' ),
			102 => new Asizor_OT_Item( 'line_item', '60.00' ),
			103 => new Asizor_OT_Item( 'shipping', '5.00' ),
		);
		return $order;
	}

	public function test_block_checkout_restores_the_cart_taxes_after_native_recalculation() {
		$order         = $this->denver_order();
		$order->status = 'checkout-draft';
		$cart_taxes    = array(
			'total'    => array( 7 => 1.16 ),
			'subtotal' => array( 7 => 1.16 ),
		);
		$order->items[101]->taxes = $cart_taxes;

		Asizor_Order_Taxes::before_calculate_taxes( array(), $order );
		$order->items[101]->taxes = array(
			'total'    => array(),
			'subtotal' => array(),
		); // WooCommerce's native matching found no rows.
		Asizor_Order_Taxes::after_calculate_totals( true, $order );

		$this->assertSame( $cart_taxes, $order->items[101]->taxes );
		$this->assertSame( array( 'update_taxes', 'calculate_totals(false)' ), $order->calls );
		$this->assertSame( array(), $this->http );
	}

	public function test_admin_recalculate_asks_asizor_with_the_order_lines_and_reapplies() {
		Functions\when( 'is_admin' )->justReturn( true );
		$order           = $this->denver_order();
		$answer          = $this->denver_answer();
		$answer['lines'][0]['id'] = 'item_101';
		$answer['lines'][1]['id'] = 'item_102';
		$this->responses = array( $this->json_response( 200, $answer ) );

		Asizor_Order_Taxes::after_calculate_totals( true, $order );

		$this->assertCount( 1, $this->http );
		$body = json_decode( $this->http[0][2]['body'], true );
		$this->assertSame( array( 'item_101', 'item_102' ), array_column( $body['lines'], 'id' ) );
		$this->assertSame( '2026-11-30', $body['on'] );
		$this->assertSame( '5.00', $body['shipping_amount'] );
		$this->assertSame( 10.0, (float) $this->http[0][2]['timeout'] ); // Admin context, not the checkout clamp.

		$state = $this->rate_id( 'Colorado State' );
		$city  = $this->rate_id( 'Denver City' );
		$this->assertEqualsWithDelta( 1.92, $order->items[101]->taxes['total'][ $city ], 0.0001 );
		$this->assertEqualsWithDelta( 2.89, $order->items[102]->taxes['total'][ $city ], 0.0001 );
		$this->assertEqualsWithDelta( 0.15, $order->items[103]->taxes['total'][ $state ], 0.0001 );
		$this->assertSame( array( 'update_taxes', 'calculate_totals(false)' ), $order->calls );
		$this->assertSame( '3.05', $order->meta['_asizor_components'][0]['tax'] );
	}

	public function test_recalculate_button_sequence_calculate_taxes_then_totals_without_taxes_reapplies() {
		// WooCommerce's Recalculate button: calculate_taxes() then calculate_totals( false ).
		Functions\when( 'is_admin' )->justReturn( true );
		$order                    = $this->denver_order();
		$answer                   = $this->denver_answer();
		$answer['lines'][0]['id'] = 'item_101';
		$answer['lines'][1]['id'] = 'item_102';
		$this->responses          = array( $this->json_response( 200, $answer ) );

		Asizor_Order_Taxes::before_calculate_taxes( array(), $order );
		Asizor_Order_Taxes::after_calculate_totals( false, $order );

		$this->assertCount( 1, $this->http );
		$this->assertEqualsWithDelta( 1.92, $order->items[101]->taxes['total'][ $this->rate_id( 'Denver City' ) ], 0.0001 );
		$this->assertSame( array( 'update_taxes', 'calculate_totals(false)' ), $order->calls );

		// The mark is used once: a later totals-only save does not ask again.
		Asizor_Order_Taxes::after_calculate_totals( false, $order );
		$this->assertCount( 1, $this->http );
	}

	public function test_admin_recalculate_failure_marks_the_order_and_keeps_woocommerce_result() {
		Functions\when( 'is_admin' )->justReturn( true );
		$order           = $this->denver_order();
		$this->responses = array( new WP_Error( 'http_request_failed', 'Could not resolve host' ) );

		Asizor_Order_Taxes::after_calculate_totals( true, $order );

		$this->assertSame( 'zero', $order->meta['_asizor_fallback']['path'] );
		$this->assertSame( array( "Tax not calculated by Asizor (Asizor couldn't be reached). Used no tax." ), $order->notes );
		$this->assertSame( array(), $order->calls );
	}

	public function test_totals_without_taxes_and_front_end_orders_are_left_alone() {
		$order = $this->denver_order();
		Asizor_Order_Taxes::after_calculate_totals( false, $order );
		Asizor_Order_Taxes::after_calculate_totals( true, $order ); // Not admin, no snapshot.
		$this->assertSame( array(), $this->http );
		$this->assertSame( array(), $order->calls );
	}
}
