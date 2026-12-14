<?php
/**
 * Asizor_Order_Payload: order and refund bodies for /v1/transactions. Also holds the order stand-ins the
 * recorder and backfill tests share (classmap autoload).
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * WC_DateTime stand-in (date() renders in the store timezone).
 */
class Asizor_RC_Date {
	public $ymd;

	public function __construct( $ymd ) {
		$this->ymd = $ymd;
	}

	public function date( $format ) {
		return $this->ymd;
	}
}

/**
 * Order item stand-in.
 */
class Asizor_RC_Item {
	public $type;
	public $total;
	public $status;

	public function __construct( $type, $total, $status = 'taxable' ) {
		$this->type   = $type;
		$this->total  = $total;
		$this->status = $status;
	}

	public function get_total() {
		return $this->total;
	}

	public function get_tax_status() {
		return $this->status;
	}
}

/**
 * Refund stand-in (WooCommerce stores refund totals as negatives).
 */
class Asizor_RC_Refund {
	public $id;
	public $total;
	public $tax;
	public $date;

	public function __construct( $id, $total, $tax, $date = '2026-11-20' ) {
		$this->id    = $id;
		$this->total = $total;
		$this->tax   = $tax;
		$this->date  = new Asizor_RC_Date( $date );
	}

	public function get_id() {
		return $this->id;
	}

	public function get_total() {
		return $this->total;
	}

	public function get_total_tax() {
		return $this->tax;
	}

	public function get_date_created() {
		return $this->date;
	}
}

/**
 * Order stand-in: a Denver order of 100.00 goods + 5.00 shipping + 8.10 tax.
 */
class Asizor_RC_Order extends Asizor_FB_Order {
	public $status   = 'processing';
	public $total    = '113.10';
	public $tax      = '8.10';
	public $customer = 0;
	public $paid;
	public $created;
	public $refunds  = array();
	public $items;
	public $address  = array(
		'shipping_state'   => 'CO',
		'shipping_country' => 'US',
		'billing_state'    => 'NY',
		'billing_country'  => 'US',
	);

	public function __construct( $id = 42 ) {
		$this->id      = $id;
		$this->created = new Asizor_RC_Date( '2026-11-01' );
		$this->paid    = new Asizor_RC_Date( '2026-11-02' );
		$this->items   = array(
			'line_item' => array( new Asizor_RC_Item( 'line_item', '40.00' ), new Asizor_RC_Item( 'line_item', '60.00' ) ),
			'shipping'  => array( new Asizor_RC_Item( 'shipping', '5.00' ) ),
			'fee'       => array(),
		);
	}

	public function __call( $name, $args ) {
		$field = substr( $name, 4 );
		if ( isset( $this->address[ $field ] ) ) {
			return $this->address[ $field ];
		}
		throw new BadMethodCallException( $name );
	}

	public function get_status() {
		return $this->status;
	}

	public function get_total() {
		return $this->total;
	}

	public function get_total_tax() {
		return $this->tax;
	}

	public function get_customer_id() {
		return $this->customer;
	}

	public function get_date_paid() {
		return $this->paid;
	}

	public function get_date_created() {
		return $this->created;
	}

	public function get_refunds() {
		return $this->refunds;
	}

	public function get_items( $types = 'line_item' ) {
		$out = array();
		foreach ( (array) $types as $type ) {
			$out = array_merge( $out, isset( $this->items[ $type ] ) ? $this->items[ $type ] : array() );
		}
		return $out;
	}
}

/**
 * Tests for Asizor_Order_Payload.
 */
class OrderPayloadTest extends WpTestCase {

	public $user_meta = array();

	protected function set_up() {
		parent::set_up();
		$this->user_meta = array();
		Functions\when( 'get_user_meta' )->alias(
			function ( $id, $key ) {
				return isset( $this->user_meta[ $id ][ $key ] ) ? $this->user_meta[ $id ][ $key ] : '';
			}
		);
	}

	private function components() {
		return array(
			array(
				'jurisdiction_id' => '08',
				'name'            => 'Colorado',
				'type'            => 'state',
				'rate'            => '0.029',
				'rate_id'         => 3,
				'taxable_amount'  => '105.00',
				'tax'             => '3.05',
			),
			array(
				'jurisdiction_id' => '0820000',
				'name'            => 'Denver',
				'type'            => 'city',
				'rate'            => '0.0481',
				'rate_id'         => 4,
				'taxable_amount'  => '105.00',
				'tax'             => '5.05',
			),
		);
	}

	public function test_live_sale_with_components() {
		$order                               = new Asizor_RC_Order();
		$order->meta['_asizor_components']   = $this->components();
		$order->meta['_asizor_uncertain']    = array( array( 'jurisdiction_id' => '0820000', 'name' => 'Denver', 'type' => 'city' ) );
		$body                                = Asizor_Order_Payload::sale( $order, 'live' );

		$this->assertSame( '42', $body['external_id'] );
		$this->assertSame( 'CO', $body['state'] );
		$this->assertSame( '105.00', $body['amount'] );
		$this->assertSame( '105.00', $body['taxable_amount'] );
		$this->assertSame( '8.10', $body['tax_amount'] );
		$this->assertSame( '2026-11-02', $body['date'] );
		$this->assertSame( '105.00', $body['retail_amount'] );
		$this->assertSame( 'live', $body['origin'] );
		$this->assertSame(
			array(
				'jurisdiction_id' => '08',
				'name'            => 'Colorado',
				'type'            => 'state',
				'rate'            => '0.029',
				'taxable_amount'  => '105.00',
				'tax'             => '3.05',
				'uncertain'       => false,
			),
			$body['components'][0]
		);
		$this->assertTrue( $body['components'][1]['uncertain'] );
		$this->assertArrayNotHasKey( 'rate_id', $body['components'][1] );
	}

	public function test_no_personal_data_in_the_body() {
		$order = new Asizor_RC_Order();
		$keys  = array_keys( Asizor_Order_Payload::sale( $order ) );
		sort( $keys );
		$this->assertSame( array( 'amount', 'date', 'external_id', 'origin', 'retail_amount', 'state', 'tax_amount', 'taxable_amount' ), $keys );
	}

	public function test_fallback_order_sends_no_components() {
		$order                           = new Asizor_RC_Order();
		$order->meta['_asizor_fallback'] = array( 'path' => 'woo_rates', 'reason' => 'timeout', 'code' => 'asizor_timeout' );
		$this->assertArrayNotHasKey( 'components', Asizor_Order_Payload::sale( $order ) );
	}

	public function test_backfill_sends_no_components() {
		$order                             = new Asizor_RC_Order();
		$order->meta['_asizor_components'] = $this->components();
		$body                              = Asizor_Order_Payload::sale( $order, 'backfill' );
		$this->assertSame( 'backfill', $body['origin'] );
		$this->assertArrayNotHasKey( 'components', $body );
	}

	public function test_billing_state_when_nothing_ships() {
		$order                    = new Asizor_RC_Order();
		$order->items['shipping'] = array();
		$this->assertSame( 'NY', Asizor_Order_Payload::sale( $order )['state'] );
	}

	public function test_non_us_destination_is_not_recorded() {
		$order                               = new Asizor_RC_Order();
		$order->address['shipping_country']  = 'CA';
		$order->address['shipping_state']    = 'ON';
		$this->assertNull( Asizor_Order_Payload::sale( $order ) );
	}

	public function test_untaxed_lines_are_not_taxable_and_date_falls_back_to_created() {
		$order                     = new Asizor_RC_Order();
		$order->items['line_item'] = array( new Asizor_RC_Item( 'line_item', '40.00' ), new Asizor_RC_Item( 'line_item', '60.00', 'none' ) );
		$order->items['fee']       = array( new Asizor_RC_Item( 'fee', '2.50' ) );
		$order->paid               = null;
		$body                      = Asizor_Order_Payload::sale( $order );
		$this->assertSame( '47.50', $body['taxable_amount'] );
		$this->assertSame( '2026-11-01', $body['date'] );
	}

	public function test_resale_exemption_sends_zero_retail_amount() {
		$order           = new Asizor_RC_Order();
		$order->customer = 9;
		$order->tax      = '0';
		$order->total    = '105.00';
		$this->user_meta = array( 9 => array( 'asizor_exemption_code' => 'resale' ) );
		$body            = Asizor_Order_Payload::sale( $order );
		$this->assertSame( '0.00', $body['retail_amount'] );
		$this->assertSame( '105.00', $body['amount'] );
	}

	public function test_refund_body() {
		$this->assertSame(
			array(
				'refund_id'  => '77',
				'amount'     => '40.00',
				'tax_amount' => '3.08',
				'date'       => '2026-11-20',
			),
			Asizor_Order_Payload::refund( new Asizor_RC_Refund( 77, '-43.08', '-3.08' ) )
		);
	}

	public function test_tax_only_refund_is_skipped() {
		$this->assertNull( Asizor_Order_Payload::refund( new Asizor_RC_Refund( 78, '-3.08', '-3.08' ) ) );
	}
}
