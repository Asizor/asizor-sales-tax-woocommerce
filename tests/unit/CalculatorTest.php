<?php
/**
 * Asizor_Calculator: guards, fresh cache, one API call per miss, memoised failures, no escaping exceptions.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Calculator.
 */
class CalculatorTest extends CheckoutTestCase {

	protected function set_up() {
		parent::set_up();
		$this->connect();
	}

	/**
	 * The cache key Asizor_Cart_Request gives a cart.
	 *
	 * @param Asizor_CT_Cart $cart Cart.
	 * @return string
	 */
	private function key_for( $cart ) {
		return Asizor_Cart_Request::from_cart( $cart )['key'];
	}

	public function test_miss_calls_the_api_once_and_caches_the_answer() {
		$cart            = $this->denver_cart();
		$this->responses = array( $this->json_response( 200, $this->denver_answer() ) );

		Asizor_Calculator::maybe_apply( $cart );

		$this->assertCount( 1, $this->http );
		$this->assertSame( 'https://api.asizor.com/v1/tax/sales/cart', $this->http[0][1] );
		$this->assertSame( 'POST', $this->http[0][0] );
		$body = json_decode( $this->http[0][2]['body'], true );
		$this->assertSame( 'CO', $body['address']['state'] );
		$this->assertSame( '5.00', $body['shipping_amount'] );
		$key = $this->key_for( $cart );
		$this->assertSame( $this->denver_answer(), $this->transients[ $key ][0] );
		$this->assertArrayHasKey( $key, $this->options['asizor_last_good'] );
		$this->assertEqualsWithDelta( 8.10, $cart->set['total_tax'], 0.0001 );
	}

	public function test_fresh_hit_applies_without_calling_the_api() {
		$cart                                  = $this->denver_cart();
		$this->transients[ $this->key_for( $cart ) ] = array( $this->denver_answer(), 21600 );

		Asizor_Calculator::maybe_apply( $cart );

		$this->assertSame( array(), $this->http );
		$this->assertEqualsWithDelta( 8.10, $cart->set['total_tax'], 0.0001 );
	}

	public function test_a_failure_costs_one_call_per_request() {
		$cart            = $this->denver_cart();
		$this->responses = array( new WP_Error( 'http_request_failed', 'Operation timed out' ) );

		Asizor_Calculator::maybe_apply( $cart );
		Asizor_Calculator::maybe_apply( $cart );

		$this->assertCount( 1, $this->http );
		$this->assertSame( 'zero', $this->woo->session->get( 'asizor_last_result' )['fallback'] );
	}

	public function test_an_answer_without_a_maximum_falls_back_and_is_never_cached() {
		$cart                      = $this->denver_cart();
		$answer                    = $this->denver_answer();
		$answer['lines'][0]['tax'] = null;
		$this->responses           = array( $this->json_response( 200, $answer ) );

		Asizor_Calculator::maybe_apply( $cart );

		$key = $this->key_for( $cart );
		$this->assertArrayNotHasKey( $key, $this->transients );
		$this->assertArrayNotHasKey( $key, $this->options['asizor_last_good'] ?? array() );
		$result = $this->woo->session->get( 'asizor_last_result' );
		$this->assertSame( 'zero', $result['fallback'] );
		$this->assertSame( 'incomplete_answer', $result['code'] );
	}

	public function test_success_closes_an_open_incident() {
		$this->options['asizor_incident'] = array(
			'kind'        => 'timeout',
			'fallback'    => 'zero',
			'upgrade_url' => null,
			'started_at'  => time() - 60,
			'notified'    => true,
			'dismissed'   => false,
		);
		$this->responses                  = array( $this->json_response( 200, $this->denver_answer() ) );

		Asizor_Calculator::maybe_apply( $this->denver_cart() );

		$this->assertArrayNotHasKey( 'asizor_incident', $this->options );
	}

	/**
	 * Guard cases: each returns before any API call.
	 *
	 * @return array
	 */
	public function guards() {
		return array(
			'adding to cart'    => array( 'add_to_cart' ),
			'not connected'     => array( 'disconnected' ),
			'empty cart'        => array( 'empty' ),
			'zero total'        => array( 'zero_total' ),
			'non-US address'    => array( 'non_us' ),
			'tax-inclusive'     => array( 'inclusive' ),
			'wp-admin page'     => array( 'admin' ),
		);
	}

	/**
	 * @dataProvider guards
	 *
	 * @param string $case Guard case.
	 */
	public function test_guards_skip_the_call( $case ) {
		$cart = $this->denver_cart();
		switch ( $case ) {
			case 'add_to_cart':
				Functions\when( 'doing_action' )->alias(
					function ( $hook ) {
						return 'woocommerce_add_to_cart' === $hook;
					}
				);
				break;
			case 'disconnected':
				unset( $this->options['asizor_connection'] );
				break;
			case 'empty':
				$cart->cart_contents = array();
				break;
			case 'zero_total':
				$cart->total = '0.00';
				break;
			case 'non_us':
				$cart->customer->fields['shipping_country'] = 'CA';
				break;
			case 'inclusive':
				Functions\when( 'wc_prices_include_tax' )->justReturn( true );
				break;
			case 'admin':
				Functions\when( 'is_admin' )->justReturn( true );
				break;
		}

		Asizor_Calculator::maybe_apply( $cart );

		$this->assertSame( array(), $this->http );
		$this->assertSame( array(), $cart->set );
	}

	public function test_admin_ajax_still_calculates() {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( true );
		$this->responses = array( $this->json_response( 200, $this->denver_answer() ) );

		Asizor_Calculator::maybe_apply( $this->denver_cart() );

		$this->assertCount( 1, $this->http );
	}

	public function test_an_exception_never_escapes_and_falls_back() {
		$cart            = $this->denver_cart();
		$cart->total_tax = '6.50'; // WooCommerce's own rates.
		$this->responses = array( $this->json_response( 200, $this->denver_answer() ) );
		Functions\when( 'wc_remove_number_precision' )->alias(
			function () {
				throw new RuntimeException( 'boom' );
			}
		);

		Asizor_Calculator::maybe_apply( $cart );

		$result = $this->woo->session->get( 'asizor_last_result' );
		$this->assertSame( 'store_rates', $result['fallback'] );
		$this->assertSame( 'asizor_plugin_error', $result['code'] );
	}
}
