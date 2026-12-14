<?php
/**
 * What checkout charges when Asizor cannot answer.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checkout never blocks. In order: the last good Asizor answer for this cart, else the store's own
 * WooCommerce rates (left exactly as WooCommerce computed them), else no tax.
 */
class Asizor_Fallback {

	const LAST_GOOD   = 'last_good';
	const STORE_RATES = 'store_rates';
	const ZERO        = 'zero';

	/**
	 * Applies the fallback for a failed calculation, opens (or continues) the incident and returns the path.
	 *
	 * @param WC_Cart  $cart    Cart after WooCommerce computed its own totals.
	 * @param array    $request Request from Asizor_Cart_Request::from_cart().
	 * @param WP_Error $error   Error from Asizor_Api_Client.
	 * @return string last_good, store_rates or zero.
	 */
	public static function resolve( $cart, array $request, $error ) {
		$kind   = Asizor_Incident::kind_for( $error );
		$state  = $request['body']['address']['state'];
		$result = array(
			'key'        => $request['key'],
			'reason'     => $kind,
			'code'       => $error->get_error_code(),
			'components' => array(),
		);

		if ( self::apply_last_good( $cart, $request, $state, $result ) ) {
			$path = self::LAST_GOOD;
		} elseif ( Asizor_Cart_Applicator::cents( $cart->get_total_tax() ) > 0 ) {
			$path = self::STORE_RATES; // WooCommerce's own totals stay exactly as it computed them.
			Asizor_Cart_Applicator::remember(
				array_merge(
					$result,
					array(
						'fallback'  => $path,
						'uncertain' => array(),
					)
				)
			);
		} else {
			$path = self::ZERO;
			Asizor_Cart_Applicator::apply( $cart, array( 'collecting' => false ), $state, array_merge( $result, array( 'fallback' => $path ) ) );
		}

		$data = $error->get_error_data();
		Asizor_Incident::open( $kind, $path, is_array( $data ) && isset( $data['upgrade_url'] ) ? $data['upgrade_url'] : null );
		return $path;
	}

	/**
	 * What checkout used, for order notes.
	 *
	 * @param string $path Fallback path.
	 * @return string
	 */
	public static function used( $path ) {
		switch ( $path ) {
			case self::LAST_GOOD:
				return __( 'the last known Asizor answer', 'asizor-sales-tax' );
			case self::STORE_RATES:
				return __( "this store's WooCommerce tax rates", 'asizor-sales-tax' );
			default:
				return __( 'no tax', 'asizor-sales-tax' );
		}
	}

	/**
	 * The order note for an order placed on a fallback.
	 *
	 * @param string $kind Incident kind (Asizor_Incident::kind_for).
	 * @param string $path Fallback path.
	 * @return string
	 */
	public static function order_note( $kind, $path ) {
		return sprintf(
			/* translators: 1: why Asizor did not answer, 2: what checkout used instead. */
			__( 'Tax not calculated by Asizor (%1$s). Used %2$s.', 'asizor-sales-tax' ),
			Asizor_Incident::reason( $kind ),
			self::used( $path )
		);
	}

	/**
	 * Applies the last good answer for this cart, if one is stored and usable.
	 *
	 * @param WC_Cart $cart    Cart.
	 * @param array   $request Request.
	 * @param string  $state   Destination state.
	 * @param array   $result  Session result fields.
	 * @return bool
	 */
	private static function apply_last_good( $cart, array $request, $state, array $result ) {
		$good = Asizor_Cache::last_good( $request['key'] );
		if ( null === $good ) {
			return false;
		}
		try {
			// $result's empty components win the merge: the order records none (not calculated for this checkout).
			Asizor_Cart_Applicator::apply( $cart, $good, $state, array_merge( $result, array( 'fallback' => self::LAST_GOOD ) ) );
			return true;
		} catch ( Throwable $e ) {
			return false; // An unusable stored answer: carry on down the chain.
		}
	}
}
