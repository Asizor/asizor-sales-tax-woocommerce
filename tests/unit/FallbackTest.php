<?php
/**
 * Asizor_Fallback: last good answer, else the store's own rates, else $0; notes and order meta.
 *
 * @package Asizor_Sales_Tax
 */

/**
 * Tests for Asizor_Fallback and Asizor_Checkout_Meta.
 */
class FallbackTest extends CheckoutTestCase {

	protected function set_up() {
		parent::set_up();
		$this->connect();
	}

	private function request_for( $cart ) {
		return Asizor_Cart_Request::from_cart( $cart );
	}

	private function timeout() {
		return new WP_Error( 'asizor_timeout', 'Asizor did not answer in time.', array( 'status' => 0 ) );
	}

	public function test_last_good_answer_is_used_first() {
		$cart = $this->denver_cart();
		$req  = $this->request_for( $cart );
		Asizor_Cache::remember_good( $req['key'], $this->denver_answer() );
		$cart->total_tax = '6.50';

		$this->assertSame( 'last_good', Asizor_Fallback::resolve( $cart, $req, $this->timeout() ) );

		$this->assertEqualsWithDelta( 8.10, $cart->set['total_tax'], 0.0001 );
		$result = $this->woo->session->get( 'asizor_last_result' );
		$this->assertSame( 'last_good', $result['fallback'] );
		$this->assertSame( 'timeout', $result['reason'] );
		$this->assertSame( 'asizor_timeout', $result['code'] );
		$this->assertSame( array(), $result['components'] );
		$this->assertSame( 'timeout', $this->options['asizor_incident']['kind'] );
	}

	public function test_store_rates_are_left_as_woocommerce_computed_them() {
		$cart            = $this->denver_cart();
		$cart->total_tax = '6.50';

		$this->assertSame( 'store_rates', Asizor_Fallback::resolve( $cart, $this->request_for( $cart ), $this->timeout() ) );

		$this->assertSame( array(), $cart->set );
		$this->assertSame( 'store_rates', $this->woo->session->get( 'asizor_last_result' )['fallback'] );
		$this->assertSame( 'store_rates', $this->options['asizor_incident']['fallback'] );
	}

	public function test_zero_when_nothing_else_exists() {
		$cart = $this->denver_cart();

		$this->assertSame( 'zero', Asizor_Fallback::resolve( $cart, $this->request_for( $cart ), $this->timeout() ) );

		$this->assertEquals( 0, $cart->set['total_tax'] );
		$this->assertSame( array(), $cart->cart_contents['a1']['line_tax_data']['total'] );
		$this->assertSame( 'zero', $this->woo->session->get( 'asizor_last_result' )['fallback'] );
		$this->assertCount( 1, $this->mail );
	}

	public function test_upgrade_url_from_the_error_reaches_the_incident() {
		$cart  = $this->denver_cart();
		$error = new WP_Error(
			'asizor_monthly_quota_exceeded',
			'limited',
			array(
				'status'      => 429,
				'code'        => 'monthly_quota_exceeded',
				'upgrade_url' => 'https://app.asizor.com/billing',
			)
		);

		Asizor_Fallback::resolve( $cart, $this->request_for( $cart ), $error );

		$this->assertSame( 'quota_reached', $this->options['asizor_incident']['kind'] );
		$this->assertSame( 'https://app.asizor.com/billing', $this->options['asizor_incident']['upgrade_url'] );
	}

	public function test_fallback_order_gets_meta_and_one_note() {
		$cart = $this->denver_cart();
		Asizor_Fallback::resolve( $cart, $this->request_for( $cart ), $this->timeout() );
		$order = new Asizor_FB_Order();

		Asizor_Checkout_Meta::on_create_order( $order );
		Asizor_Checkout_Meta::on_order_created( $order );
		Asizor_Checkout_Meta::on_order_created( $order ); // A retry adds nothing.

		$this->assertSame(
			array(
				'path'   => 'zero',
				'reason' => 'timeout',
				'code'   => 'asizor_timeout',
			),
			$order->meta['_asizor_fallback']
		);
		$this->assertArrayNotHasKey( '_asizor_components', $order->meta );
		$this->assertSame( array( "Tax not calculated by Asizor (Asizor didn't answer in time). Used no tax." ), $order->notes );
	}

	public function test_asizor_answer_writes_components_and_the_uncertain_note() {
		$cart   = $this->denver_cart();
		$answer = $this->denver_answer();
		$answer['lines'][0]['components'][1]['uncertain'] = true;
		Asizor_Cart_Applicator::apply( $cart, $answer, 'CO', array( 'key' => 'k' ) );
		$order = new Asizor_FB_Order();

		Asizor_Checkout_Meta::on_store_api_update( $order );

		$this->assertArrayNotHasKey( '_asizor_fallback', $order->meta );
		$this->assertSame( array( 'Colorado State', 'Denver City' ), array_column( $order->meta['_asizor_components'], 'name' ) );
		$this->assertSame( '5.05', $order->meta['_asizor_components'][1]['tax'] ); // Lines plus shipping.
		$this->assertSame( 'Denver City', $order->meta['_asizor_uncertain'][0]['name'] );
		$this->assertSame(
			array( 'Asizor charged the highest rate for Denver City because the address could fall in more than one district.' ),
			$order->notes
		);
	}

	public function test_store_rates_note_wording() {
		$this->assertSame(
			"Tax not calculated by Asizor (this month's included orders are used up). Used this store's WooCommerce tax rates.",
			Asizor_Fallback::order_note( 'quota_reached', 'store_rates' )
		);
		$this->assertSame(
			'Tax not calculated by Asizor (the connection to Asizor needs renewing). Used the last known Asizor answer.',
			Asizor_Fallback::order_note( 'revoked', 'last_good' )
		);
	}
}
