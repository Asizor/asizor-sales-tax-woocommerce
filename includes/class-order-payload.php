<?php
/**
 * Builds /v1/transactions bodies from WooCommerce orders and refunds.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order and refund payloads. Only totals, the destination state, the date, the order ID and the jurisdiction
 * components leave the site: never names, emails or street addresses.
 */
final class Asizor_Order_Payload {

	/**
	 * Component types the ledger accepts; anything else is sent as special.
	 */
	const TYPES = array( 'state', 'county', 'city', 'district', 'special' );

	/**
	 * The ledger accepts at most this many components per sale.
	 */
	const MAX_COMPONENTS = 50;

	/**
	 * The sale body for an order, or null when the order is not a US sale.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $origin live or backfill (backfill sends no components).
	 * @return array|null
	 */
	public static function sale( $order, $origin = 'live' ) {
		$state = self::state( $order );
		if ( null === $state ) {
			return null;
		}
		$tax_cents = self::cents( $order->get_total_tax() );
		$amount    = max( 0, self::cents( $order->get_total() ) - $tax_cents );
		$taxable   = 0;
		if ( 'yes' !== $order->get_meta( 'is_vat_exempt' ) ) {
			foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
				if ( 'none' !== $item->get_tax_status() ) {
					$taxable += self::cents( $item->get_total() );
				}
			}
		}
		$body = array(
			'external_id'    => (string) $order->get_id(),
			'state'          => $state,
			'amount'         => self::money( $amount ),
			'taxable_amount' => self::money( max( 0, min( $taxable, $amount ) ) ),
			'tax_amount'     => self::money( $tax_cents ),
			'date'           => self::date( $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created() ),
			'retail_amount'  => 'resale' === self::exemption_code( $order ) ? '0.00' : self::money( $amount ),
			'origin'         => 'backfill' === $origin ? 'backfill' : 'live',
		);
		if ( 'backfill' !== $origin ) {
			$components = self::components( $order );
			if ( $components ) {
				$body['components'] = $components;
			}
		}
		return $body;
	}

	/**
	 * The refund body, or null when nothing but tax was refunded (the ledger needs a positive amount).
	 *
	 * @param WC_Order_Refund $refund Refund.
	 * @return array|null
	 */
	public static function refund( $refund ) {
		$tax    = abs( self::cents( $refund->get_total_tax() ) );
		$amount = abs( self::cents( $refund->get_total() ) ) - $tax;
		if ( $amount <= 0 ) {
			return null;
		}
		return array(
			'refund_id'  => (string) $refund->get_id(),
			'amount'     => self::money( $amount ),
			'tax_amount' => self::money( $tax ),
			'date'       => self::date( $refund->get_date_created() ),
		);
	}

	/**
	 * Destination state: shipping when the order ships, billing otherwise; null outside the US.
	 *
	 * @param WC_Order $order Order.
	 * @return string|null
	 */
	private static function state( $order ) {
		$ships   = (bool) $order->get_items( 'shipping' ) && '' !== (string) $order->get_shipping_state();
		$country = $ships ? $order->get_shipping_country() : $order->get_billing_country();
		$state   = strtoupper( (string) ( $ships ? $order->get_shipping_state() : $order->get_billing_state() ) );
		return 'US' === $country && preg_match( '/^[A-Z]{2}$/', $state ) ? $state : null;
	}

	/**
	 * Components applied at checkout (_asizor_components), with the uncertain flag; none on fallback orders.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function components( $order ) {
		$stored = $order->get_meta( '_asizor_components' );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$uncertain = array();
		foreach ( (array) $order->get_meta( '_asizor_uncertain' ) as $u ) {
			if ( is_array( $u ) && isset( $u['jurisdiction_id'] ) ) {
				$uncertain[ (string) $u['jurisdiction_id'] ] = true;
			}
		}
		$list = array();
		foreach ( $stored as $c ) {
			if ( ! is_array( $c ) || empty( $c['jurisdiction_id'] ) || empty( $c['name'] ) || ! isset( $c['rate'], $c['taxable_amount'], $c['tax'] ) ) {
				continue;
			}
			$id     = (string) $c['jurisdiction_id'];
			$list[] = array(
				'jurisdiction_id' => $id,
				'name'            => (string) $c['name'],
				'type'            => isset( $c['type'] ) && in_array( $c['type'], self::TYPES, true ) ? $c['type'] : 'special',
				'rate'            => (string) $c['rate'],
				'taxable_amount'  => self::money( self::cents( $c['taxable_amount'] ) ),
				'tax'             => self::money( self::cents( $c['tax'] ) ),
				'uncertain'       => isset( $uncertain[ $id ] ),
			);
		}
		return array_slice( $list, 0, self::MAX_COMPONENTS );
	}

	/**
	 * The customer's exemption code (user meta asizor_exemption_code), if any.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function exemption_code( $order ) {
		$customer = (int) $order->get_customer_id();
		return $customer ? (string) get_user_meta( $customer, 'asizor_exemption_code', true ) : '';
	}

	/**
	 * A WC_DateTime as Y-m-d in the store's timezone (WC_DateTime::date applies the site offset).
	 *
	 * @param WC_DateTime|null $date Date.
	 * @return string
	 */
	private static function date( $date ) {
		return $date ? $date->date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	}

	/**
	 * Whole cents from a decimal amount.
	 *
	 * @param mixed $value Amount.
	 * @return int
	 */
	private static function cents( $value ) {
		return (int) round( (float) $value * 100 );
	}

	/**
	 * Cents as a 2-dp decimal string (money is never sent as a float).
	 *
	 * @param int $cents Cents.
	 * @return string
	 */
	private static function money( $cents ) {
		return number_format( $cents / 100, 2, '.', '' );
	}
}
