<?php
/**
 * Asizor_Cart_Applicator: per-rate_id line, shipping and fee taxes, totals in cents, session result.
 *
 * @package Asizor_Sales_Tax
 */

/**
 * Tests for Asizor_Cart_Applicator.
 */
class CartApplicatorTest extends CheckoutTestCase {

	public function test_two_line_denver_cart_gets_per_rate_taxes() {
		$cart = $this->denver_cart();
		Asizor_Cart_Applicator::apply( $cart, $this->denver_answer(), 'CO', array( 'key' => 'k1' ) );

		$state = $this->rate_id( 'Colorado State' );
		$city  = $this->rate_id( 'Denver City' );
		global $wpdb;
		$this->assertSame( '2.9000', $wpdb->rows[ $state ]['tax_rate'] );
		$this->assertSame( 1, $wpdb->rows[ $state ]['tax_rate_priority'] );
		$this->assertSame( '4.8100', $wpdb->rows[ $city ]['tax_rate'] );
		$this->assertSame( 3, $wpdb->rows[ $city ]['tax_rate_priority'] );
		$this->assertSame( 'asizor-sales-tax', $wpdb->rows[ $city ]['tax_rate_class'] );

		// Summed across lines per rate_id.
		$this->assertEqualsWithDelta( 2.90, $cart->set['cart_contents_taxes'][ $state ], 0.0001 );
		$this->assertEqualsWithDelta( 4.81, $cart->set['cart_contents_taxes'][ $city ], 0.0001 );
		$this->assertEqualsWithDelta( 7.71, $cart->set['cart_contents_tax'], 0.0001 );

		// Each line's taxes match its own components.
		$a1 = $cart->cart_contents['a1'];
		$this->assertEqualsWithDelta( 1.16, $a1['line_tax_data']['total'][ $state ], 0.0001 );
		$this->assertEqualsWithDelta( 1.92, $a1['line_tax_data']['total'][ $city ], 0.0001 );
		$this->assertSame( $a1['line_tax_data']['total'], $a1['line_tax_data']['subtotal'] );
		$this->assertEqualsWithDelta( 3.08, $a1['line_tax'], 0.0001 );
		$this->assertEqualsWithDelta( 4.63, $cart->cart_contents['b2']['line_tax'], 0.0001 );

		// Shipping onto the chosen rate and the cart.
		$rate = $this->woo->packages[0]['rates']['flat_rate:1'];
		$this->assertEqualsWithDelta( 0.15, $rate->taxes[ $state ], 0.0001 );
		$this->assertEqualsWithDelta( 0.24, $rate->taxes[ $city ], 0.0001 );
		$this->assertEqualsWithDelta( 0.39, $cart->set['shipping_tax'], 0.0001 );
		$this->assertEqualsWithDelta( 0.24, $cart->set['shipping_taxes'][ $city ], 0.0001 );

		// Total tax equals the answer's totals.tax; total = subtotal - discounts + shipping + fees + tax.
		$this->assertEqualsWithDelta( 8.10, $cart->set['total_tax'], 0.0001 );
		$this->assertEqualsWithDelta( 113.10, $cart->set['total'], 0.0001 );

		$result = $this->woo->session->get( 'asizor_last_result' );
		$this->assertSame( 'k1', $result['key'] );
		$this->assertNull( $result['fallback'] );
		$this->assertSame( array(), $result['uncertain'] );
		$this->assertSame( 'Colorado State', $result['components'][0]['name'] );
		$this->assertSame( '3.05', $result['components'][0]['tax'] );
		$this->assertSame( '105.00', $result['components'][0]['taxable_amount'] );
		$this->assertSame( $state, $result['components'][0]['rate_id'] );
	}

	public function test_fees_get_their_line_taxes() {
		$cart         = $this->denver_cart();
		$fee          = (object) array(
			'id'    => 'gift-wrap',
			'total' => '10.00',
		);
		$cart->fees   = array( $fee );
		$answer       = $this->denver_answer();
		$answer['lines'][] = array(
			'id'         => 'fee_gift-wrap',
			'tax'        => '0.29',
			'components' => array(
				array(
					'name'           => 'Colorado State',
					'type'           => 'state',
					'rate'           => '0.029',
					'taxable_amount' => '10.00',
					'tax'            => '0.29',
				),
			),
		);
		Asizor_Cart_Applicator::apply( $cart, $answer, 'CO' );

		$state = $this->rate_id( 'Colorado State' );
		$this->assertEqualsWithDelta( 0.29, $fee->tax, 0.0001 );
		$this->assertEqualsWithDelta( 0.29, $fee->tax_data[ $state ], 0.0001 );
		$this->assertEqualsWithDelta( 0.29, $cart->set['fee_tax'], 0.0001 );
		$this->assertEqualsWithDelta( 8.39, $cart->set['total_tax'], 0.0001 );
	}

	public function test_range_charges_the_given_tax_and_records_uncertain_components() {
		$cart   = $this->denver_cart();
		$answer = $this->denver_answer();
		$answer['lines'][0]['tax_range']                    = array(
			'min' => '1.16',
			'max' => '3.08',
		);
		$answer['lines'][0]['components'][1]['name']        = 'RTD District';
		$answer['lines'][0]['components'][1]['type']        = 'district';
		$answer['lines'][0]['components'][1]['uncertain']   = true;
		$answer['lines'][0]['components'][1]['jurisdiction_id'] = 'rtd';
		Asizor_Cart_Applicator::apply( $cart, $answer, 'CO' );

		$rtd = $this->rate_id( 'RTD District' );
		$this->assertEqualsWithDelta( 1.92, $cart->cart_contents['a1']['line_tax_data']['total'][ $rtd ], 0.0001 );
		$this->assertEqualsWithDelta( 8.10, $cart->set['total_tax'], 0.0001 );
		$result = $this->woo->session->get( 'asizor_last_result' );
		$this->assertSame(
			array(
				array(
					'jurisdiction_id' => 'rtd',
					'name'            => 'RTD District',
					'type'            => 'district',
				),
			),
			$result['uncertain']
		);
	}

	public function test_not_collecting_writes_zero_taxes() {
		$cart = $this->denver_cart();
		Asizor_Cart_Applicator::apply( $cart, $this->denver_answer( array( 'collecting' => false ) ), 'CO' );

		$this->assertSame( array(), $cart->set['cart_contents_taxes'] );
		$this->assertSame( array(), $cart->cart_contents['a1']['line_tax_data']['total'] );
		$this->assertEquals( 0, $cart->set['total_tax'] );
		$this->assertEqualsWithDelta( 105.00, $cart->set['total'], 0.0001 );
	}

	public function test_total_is_never_negative() {
		$cart           = $this->denver_cart();
		$cart->discount = '500.00';
		Asizor_Cart_Applicator::apply( $cart, array( 'collecting' => false ), 'CO' );
		$this->assertEquals( 0, $cart->set['total'] );
	}

	public function test_shipping_tax_splits_across_packages_by_cost() {
		$parts = Asizor_Cart_Applicator::split_shipping( array( 7 => 10 ), array( 100, 200 ) );
		$this->assertSame( array( array( 7 => 3 ), array( 7 => 7 ) ), $parts );
		$this->assertSame( array( array( 7 => 10 ) ), Asizor_Cart_Applicator::split_shipping( array( 7 => 10 ), array( 0 ) ) );
	}

	public function test_hostile_names_are_sanitized_and_capped() {
		$cart   = $this->denver_cart();
		$answer = $this->denver_answer();
		$answer['lines'][0]['components'][0]['name'] = '<script>x</script>' . str_repeat( 'A', 300 );
		Asizor_Cart_Applicator::apply( $cart, $answer, 'CO' );
		global $wpdb;
		foreach ( $wpdb->rows as $row ) {
			$this->assertStringNotContainsString( '<script>', $row['tax_rate_name'] );
			$this->assertLessThanOrEqual( 200, strlen( $row['tax_rate_name'] ) );
		}
	}

	public function test_complete_answer_is_applicable() {
		$this->assertNull( Asizor_Cart_Applicator::incomplete( $this->denver_answer() ) );
		$this->assertNull( Asizor_Cart_Applicator::incomplete( array( 'collecting' => false, 'lines' => array() ) ) );
	}

	public function test_null_line_tax_is_incomplete() {
		$answer                     = $this->denver_answer();
		$answer['lines'][0]['tax']  = null;
		$error                      = Asizor_Cart_Applicator::incomplete( $answer );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'incomplete_answer', $error->get_error_code() );
	}

	public function test_null_component_tax_rate_or_name_is_incomplete() {
		foreach ( array( 'tax', 'rate', 'name' ) as $field ) {
			$answer = $this->denver_answer();
			$answer['lines'][0]['components'][0][ $field ] = null;
			$this->assertInstanceOf( WP_Error::class, Asizor_Cart_Applicator::incomplete( $answer ), $field );
		}
	}
}
