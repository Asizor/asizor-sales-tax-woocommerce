<?php
/**
 * The settings section's test order: one cart calculation shown line by line with its sources.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prices one made-up line at an address. Nothing is recorded and the answer never enters the checkout cache.
 */
final class Asizor_Test_Order {

	/**
	 * Calculates the test order.
	 *
	 * @param array $input address fields (line1, city, state, postal_code), amount, category.
	 * @return array|WP_Error The cart answer.
	 */
	public static function run( array $input ) {
		$address = Asizor_Cart_Request::normalize_address( array_merge( $input, array( 'country' => 'US' ) ) );
		if ( null === $address ) {
			return new WP_Error( 'asizor_invalid_address', __( 'Enter a US state and a 5-digit ZIP code.', 'asizor-sales-tax' ) );
		}
		$amount = isset( $input['amount'] ) && is_scalar( $input['amount'] ) ? trim( (string) $input['amount'] ) : '';
		if ( ! preg_match( '/^\d{1,7}(\.\d{1,2})?$/', $amount ) || 0 >= (float) $amount ) {
			return new WP_Error( 'asizor_invalid_amount', __( 'Enter an amount like 100.00.', 'asizor-sales-tax' ) );
		}
		$line     = array(
			'id'       => 'test_1',
			'amount'   => number_format( (float) $amount, 2, '.', '' ),
			'quantity' => 1,
		);
		$category = isset( $input['category'] ) && is_scalar( $input['category'] ) ? trim( (string) $input['category'] ) : '';
		if ( preg_match( '/^[A-Za-z0-9_.\-]{1,64}$/', $category ) ) {
			$line['category'] = $category;
		}
		return Asizor_Api_Client::request(
			'POST',
			'/v1/tax/sales/cart',
			array(
				'address' => $address,
				'lines'   => array( $line ),
			),
			'admin'
		);
	}

	/**
	 * Runs the test order and keeps the input and answer for the page the merchant returns to (10 minutes).
	 * A success completes the last setup step.
	 *
	 * @param array $input Form input.
	 */
	public static function run_and_store( array $input ) {
		$result = self::run( $input );
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$stored = array(
				'error' => array(
					'message' => is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : $result->get_error_message(),
					'code'    => is_array( $data ) && ! empty( $data['code'] ) ? (string) $data['code'] : $result->get_error_code(),
				),
			);
		} else {
			$stored = array( 'answer' => $result );
			Asizor_Settings_Section::mark_setup( 'tested' );
		}
		$stored['input'] = $input;
		set_transient( self::transient_key(), $stored, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * The test order form and the last result.
	 *
	 * @param array $ship_from Ship-from address, the default test address.
	 */
	public static function render( array $ship_from ) {
		$stored = get_transient( self::transient_key() );
		$stored = is_array( $stored ) ? $stored : array();
		$input  = isset( $stored['input'] ) && is_array( $stored['input'] ) ? $stored['input'] : array_merge(
			$ship_from,
			array(
				'amount'   => '100.00',
				'category' => '',
			)
		);

		echo '<h2 id="asizor-test-order">' . esc_html__( 'Try a test order', 'asizor-sales-tax' ) . '</h2>';
		echo '<p>' . esc_html__( 'See what checkout would charge for one item shipped to an address. Nothing is recorded.', 'asizor-sales-tax' ) . '</p>';
		echo '<fieldset class="asizor-address">';
		Asizor_Settings_Section::render_address_fields( 'asizor_test', 'asizor_test', $input );
		printf(
			'<br /><label for="asizor_test_amount">%1$s</label> <input type="text" id="asizor_test_amount" name="asizor_test[amount]" value="%2$s" inputmode="decimal" /> ',
			esc_html__( 'Amount', 'asizor-sales-tax' ),
			esc_attr( isset( $input['amount'] ) ? (string) $input['amount'] : '100.00' )
		);
		$options = Asizor_Category_Map::options();
		echo '<label for="asizor_test_category">' . esc_html__( 'Taxed as', 'asizor-sales-tax' ) . '</label> ';
		Asizor_Settings_Section::render_category_select( 'asizor_test[category]', 'asizor_test_category', is_wp_error( $options ) ? array() : $options, isset( $input['category'] ) ? (string) $input['category'] : '' );
		echo '</fieldset>';
		printf(
			'<p class="submit"><button type="submit" class="button" formaction="%1$s" name="action" value="asizor_test_order">%2$s</button></p>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_html__( 'Calculate', 'asizor-sales-tax' )
		);

		if ( isset( $stored['error'] ) ) {
			printf(
				'<div class="notice notice-error inline"><p>%1$s <code>%2$s</code></p></div>',
				esc_html( $stored['error']['message'] ),
				esc_html( $stored['error']['code'] )
			);
		} elseif ( isset( $stored['answer'] ) && is_array( $stored['answer'] ) ) {
			self::render_answer( $stored['answer'], isset( $input['state'] ) ? (string) $input['state'] : '' );
		}
	}

	/**
	 * Every jurisdiction line with its rate, tax and source, then the total and the disclaimer.
	 *
	 * @param array  $answer Cart answer.
	 * @param string $state  Destination state.
	 */
	public static function render_answer( array $answer, $state ) {
		$sources = array();
		foreach ( isset( $answer['provenance'] ) && is_array( $answer['provenance'] ) ? $answer['provenance'] : array() as $entry ) {
			$url = isset( $entry['jurisdiction_id'], $entry['source']['url'] ) && is_string( $entry['source']['url'] ) ? $entry['source']['url'] : '';
			if ( 0 === strpos( $url, 'https://' ) ) {
				$sources[ (string) $entry['jurisdiction_id'] ] = $url;
			}
		}
		$line       = isset( $answer['lines'][0] ) && is_array( $answer['lines'][0] ) ? $answer['lines'][0] : array();
		$components = isset( $line['components'] ) && is_array( $line['components'] ) ? $line['components'] : array();

		echo '<div class="asizor-test-result">';
		if ( isset( $answer['collecting'] ) && false === $answer['collecting'] ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: state code */
					__( "You don't collect tax in %s, so checkout charges no tax there. Add the state under States where you collect tax once you register there.", 'asizor-sales-tax' ),
					$state
				)
			) . '</p>';
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Jurisdiction', 'asizor-sales-tax' ), __( 'Type', 'asizor-sales-tax' ), __( 'Rate', 'asizor-sales-tax' ), __( 'Tax', 'asizor-sales-tax' ), __( 'Source', 'asizor-sales-tax' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $components as $component ) {
			$id   = isset( $component['jurisdiction_id'] ) ? (string) $component['jurisdiction_id'] : '';
			$name = isset( $component['name'] ) && is_string( $component['name'] ) && '' !== $component['name'] ? $component['name'] : $id;
			if ( ! empty( $component['uncertain'] ) ) {
				$name .= ' ' . __( '(may not apply at this address)', 'asizor-sales-tax' );
			}
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td></tr>',
				esc_html( $name ),
				esc_html( isset( $component['type'] ) ? (string) $component['type'] : '' ),
				esc_html( self::percent( isset( $component['rate'] ) ? $component['rate'] : null ) ),
				esc_html( self::money( isset( $component['tax'] ) ? $component['tax'] : null ) ),
				isset( $sources[ $id ] ) ? sprintf( '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( $sources[ $id ] ), esc_html__( 'Source', 'asizor-sales-tax' ) ) : ''
			);
		}
		printf(
			'<tr class="asizor-total"><td colspan="3">%1$s</td><td>%2$s</td><td></td></tr>',
			esc_html__( 'Tax at checkout', 'asizor-sales-tax' ),
			esc_html( self::money( isset( $answer['totals']['tax'] ) ? $answer['totals']['tax'] : null ) )
		);
		echo '</tbody></table>';
		foreach ( isset( $answer['notes'] ) && is_array( $answer['notes'] ) ? $answer['notes'] : array() as $note ) {
			echo '<p class="description">' . esc_html( (string) $note ) . '</p>';
		}
		if ( isset( $answer['disclaimer'] ) && is_string( $answer['disclaimer'] ) ) {
			echo '<p class="description">' . esc_html( $answer['disclaimer'] ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * A rate as a percentage without trailing zeros (0.0515 -> 5.15%).
	 *
	 * @param mixed $rate Rate as a fraction.
	 * @return string
	 */
	private static function percent( $rate ) {
		if ( ! is_numeric( $rate ) ) {
			return __( 'Not known', 'asizor-sales-tax' );
		}
		return rtrim( rtrim( number_format( (float) $rate * 100, 4, '.', '' ), '0' ), '.' ) . '%';
	}

	/**
	 * Dollars and cents.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		return is_numeric( $amount ) ? '$' . number_format( (float) $amount, 2, '.', ',' ) : __( 'Not known', 'asizor-sales-tax' );
	}

	/**
	 * Per-user transient for the last test order.
	 *
	 * @return string
	 */
	private static function transient_key() {
		return 'asizor_test_order_' . get_current_user_id();
	}
}
