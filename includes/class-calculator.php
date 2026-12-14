<?php
/**
 * Checkout tax calculation hook.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs on woocommerce_after_calculate_totals (priority 20), after WooCommerce has computed its own totals,
 * for classic checkout and the Store API (block checkout) alike. Never blocks checkout: any failure goes
 * to the fallback chain and no exception escapes.
 */
class Asizor_Calculator {

	const PATH = '/v1/tax/sales/cart';

	/**
	 * Results (answer or WP_Error) by cache key for this PHP request. Classic checkout recalculates several
	 * times per request; a failure must not cost the timeout more than once.
	 *
	 * @var array
	 */
	private static $memo = array();

	/**
	 * Applies Asizor's answer to the cart, or the fallback when Asizor cannot answer.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function maybe_apply( $cart ) {
		$request = null;
		try {
			$request = self::request_for( $cart );
			if ( null !== $request ) {
				self::calculate( $cart, $request );
			}
		} catch ( Throwable $e ) {
			if ( null === $request ) {
				return;
			}
			try {
				Asizor_Fallback::resolve( $cart, $request, new WP_Error( 'asizor_plugin_error', $e->getMessage() ) );
			} catch ( Throwable $ignored ) {
				// Leave WooCommerce's own totals in place: checkout must go through.
				return;
			}
		}
	}

	/**
	 * Forgets this request's memo (tests and long-running workers).
	 */
	public static function reset() {
		self::$memo = array();
	}

	/**
	 * The cart request, or null when Asizor must not be asked for this calculation.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return array|null
	 */
	private static function request_for( $cart ) {
		if ( doing_action( 'woocommerce_add_to_cart' ) ) {
			return null; // Totals are recalculated again before display.
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return null;
		}
		$connection = Asizor_Connection::get();
		if ( empty( $connection['access_token'] ) ) {
			return null;
		}
		if ( $cart->is_empty() || (float) $cart->get_total( 'edit' ) <= 0 ) {
			return null;
		}
		return Asizor_Cart_Request::from_cart( $cart );
	}

	/**
	 * Fresh cache, else one API call; applies the answer or hands the error to the fallback chain.
	 *
	 * @param WC_Cart $cart    Cart.
	 * @param array   $request Request from Asizor_Cart_Request::from_cart().
	 */
	private static function calculate( $cart, array $request ) {
		$key    = $request['key'];
		$called = false;
		if ( array_key_exists( $key, self::$memo ) ) {
			$result = self::$memo[ $key ];
		} else {
			$result = Asizor_Cache::get_fresh( $key );
			if ( null === $result ) {
				$result = Asizor_Api_Client::request( 'POST', self::PATH, $request['body'], 'calculate' );
				$called = true;
				$broken = is_wp_error( $result ) ? null : Asizor_Cart_Applicator::incomplete( $result );
				if ( null !== $broken ) {
					$result = $broken;
				}
				if ( is_array( $result ) ) {
					Asizor_Cache::set_fresh( $key, $result );
					Asizor_Cache::remember_good( $key, $result );
				}
			}
			self::$memo[ $key ] = $result;
		}

		if ( is_wp_error( $result ) ) {
			Asizor_Fallback::resolve( $cart, $request, $result );
			return;
		}
		Asizor_Cart_Applicator::apply( $cart, $result, $request['body']['address']['state'], array( 'key' => $key ) );
		if ( $called ) {
			Asizor_Incident::resolve_success();
		}
	}
}
