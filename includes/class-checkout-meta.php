<?php
/**
 * Marks orders with how their tax was calculated.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Copies the session's last calculation result onto the order (HPOS-safe meta APIs only):
 * _asizor_components (applied components, Asizor answers only; the recorder sends them),
 * _asizor_fallback (orders placed on a fallback) and _asizor_uncertain (range components charged at the maximum),
 * and adds the matching order notes once.
 */
class Asizor_Checkout_Meta {

	/**
	 * Classic checkout: woocommerce_checkout_create_order (order not saved yet; notes follow on created).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function on_create_order( $order ) {
		self::write( $order );
	}

	/**
	 * Classic checkout: woocommerce_checkout_order_created (order saved).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function on_order_created( $order ) {
		self::add_notes( $order );
	}

	/**
	 * Block checkout: woocommerce_store_api_checkout_update_order_from_request (draft order exists).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function on_store_api_update( $order ) {
		self::write( $order );
		self::add_notes( $order );
	}

	/**
	 * Writes (or clears) the Asizor meta from the session result.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function write( $order ) {
		$result = Asizor_Cart_Applicator::last_result();
		if ( null === $result ) {
			return;
		}
		self::write_result( $order, $result );
	}

	/**
	 * Writes meta for a calculation result (checkout or an admin recalculation).
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $result Result: fallback, reason, code, components, uncertain.
	 */
	public static function write_result( $order, array $result ) {
		if ( empty( $result['fallback'] ) ) {
			$order->update_meta_data( '_asizor_components', isset( $result['components'] ) ? $result['components'] : array() );
			$order->delete_meta_data( '_asizor_fallback' );
		} else {
			$order->update_meta_data(
				'_asizor_fallback',
				array(
					'path'   => $result['fallback'],
					'reason' => $result['reason'],
					'code'   => $result['code'],
				)
			);
			$order->delete_meta_data( '_asizor_components' );
		}
		if ( ! empty( $result['uncertain'] ) ) {
			$order->update_meta_data( '_asizor_uncertain', array_values( $result['uncertain'] ) );
		} else {
			$order->delete_meta_data( '_asizor_uncertain' );
		}
	}

	/**
	 * Adds the fallback and uncertainty notes, once per distinct content (checkout retries add nothing).
	 *
	 * @param WC_Order $order Saved order.
	 */
	public static function add_notes( $order ) {
		$notes    = array();
		$fallback = $order->get_meta( '_asizor_fallback' );
		if ( is_array( $fallback ) && isset( $fallback['path'] ) ) {
			$notes[] = Asizor_Fallback::order_note( isset( $fallback['reason'] ) ? $fallback['reason'] : '', $fallback['path'] );
		}
		$uncertain = $order->get_meta( '_asizor_uncertain' );
		if ( is_array( $uncertain ) && $uncertain ) {
			$names   = array_map(
				function ( $component ) {
					return is_array( $component ) && isset( $component['name'] ) ? (string) $component['name'] : '';
				},
				$uncertain
			);
			$notes[] = sprintf(
				/* translators: %s: comma-separated jurisdiction names. */
				__( 'Asizor charged the highest rate for %s because the address could fall in more than one district.', 'asizor-sales-tax' ),
				implode( ', ', array_filter( $names ) )
			);
		}
		if ( ! $notes ) {
			return;
		}
		$signature = md5( implode( "\n", $notes ) );
		if ( $order->get_meta( '_asizor_noted' ) === $signature || ! $order->get_id() ) {
			return;
		}
		foreach ( $notes as $note ) {
			$order->add_order_note( $note ); // Names were sanitized when stored; WooCommerce runs wp_kses_post on display.
		}
		$order->update_meta_data( '_asizor_noted', $signature );
		$order->save();
	}
}
