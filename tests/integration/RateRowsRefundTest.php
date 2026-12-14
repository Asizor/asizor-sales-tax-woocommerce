<?php
/**
 * Persistent rate rows on a real WooCommerce: one tax line per jurisdiction, partial refunds per rate_id,
 * uninstall removes only the plugin's rows. HPOS on and off.
 *
 * @package Asizor_Sales_Tax
 */

/**
 * Promotes the rate-rows spike's checks into the integration suite.
 */
class RateRowsRefundTest extends Asizor_Integration_Test_Case {

	/**
	 * Tax per jurisdiction label on the order.
	 *
	 * @param WC_Order $order Order.
	 * @return array label => total tax (line + shipping)
	 */
	private static function tax_by_label( WC_Order $order ) {
		$out = array();
		foreach ( $order->get_items( 'tax' ) as $item ) {
			$out[ $item->get_label() ] = round( (float) $item->get_tax_total() + (float) $item->get_shipping_tax_total(), 2 );
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Expected per-label totals from the fixture (lines + shipping summed per component name).
	 *
	 * @return array
	 */
	private static function fixture_by_label() {
		$answer = self::fixture( 'cart-denver' );
		$out    = array();
		$parts  = $answer['lines'];
		if ( $answer['shipping'] ) {
			$parts[] = $answer['shipping'];
		}
		foreach ( $parts as $part ) {
			foreach ( $part['components'] as $c ) {
				$out[ $c['name'] ] = round( ( isset( $out[ $c['name'] ] ) ? $out[ $c['name'] ] : 0 ) + (float) $c['tax'], 2 );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Admin Recalculate re-asks Asizor and writes one tax line per jurisdiction through the rate rows.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS on.
	 */
	public function test_admin_recalculate_writes_one_tax_line_per_jurisdiction( $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->admin_recalculate( $this->denver_order() );

		$this->assertCount( 1, $this->calls( 'POST', '/v1/tax/sales/cart' ) );
		$this->assertSame( self::fixture_by_label(), self::tax_by_label( $order ) );
		$this->assertEqualsWithDelta( (float) self::fixture( 'cart-denver' )['totals']['tax'], (float) $order->get_total_tax(), 0.001 );

		// Every tax line points at a persistent row under the plugin's unregistered class.
		foreach ( $order->get_items( 'tax' ) as $item ) {
			$rate = WC_Tax::_get_tax_rate( $item->get_rate_id() );
			$this->assertSame( Asizor_Rate_Rows::class_slug(), $rate['tax_rate_class'] );
		}
		$this->assertNotContains( Asizor_Rate_Rows::class_slug(), WC_Tax::get_tax_class_slugs() );
		$this->assertNotEmpty( $order->get_meta( '_asizor_components' ) );
	}

	/**
	 * A partial refund of one line refunds that line's tax per rate_id and nothing of the other line.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS on.
	 */
	public function test_partial_refund_returns_the_lines_tax_per_rate( $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->admin_recalculate( $this->denver_order() );
		$order->set_status( 'processing' );
		$order->save();

		$items  = array_values( $order->get_items( 'line_item' ) );
		$widget = 100.0 === (float) $items[0]->get_total() ? $items[0] : $items[1];
		$gadget = $widget === $items[0] ? $items[1] : $items[0];
		$taxes  = $widget->get_taxes()['total'];
		$tax    = round( array_sum( array_map( 'floatval', $taxes ) ), 2 );

		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => 100.0 + $tax,
				'refund_payment' => false,
				'restock_items'  => false,
				'line_items'     => array(
					$widget->get_id() => array(
						'qty'          => 1,
						'refund_total' => 100.0,
						'refund_tax'   => $taxes,
					),
				),
			)
		);
		$this->assertNotWPError( $refund );

		$order = wc_get_order( $order->get_id() );
		foreach ( $taxes as $rate_id => $amount ) {
			$this->assertEqualsWithDelta( (float) $amount, (float) $order->get_tax_refunded_for_item( $widget->get_id(), $rate_id ), 0.001 );
			$this->assertEqualsWithDelta( 0.0, (float) $order->get_tax_refunded_for_item( $gadget->get_id(), $rate_id ), 0.001 );
			$this->assertEqualsWithDelta( (float) $amount, (float) $order->get_total_tax_refunded_by_rate_id( $rate_id ), 0.001 );
		}
		$this->assertEqualsWithDelta( (float) self::fixture( 'cart-denver' )['lines'][0]['tax'], (float) $order->get_total_tax_refunded(), 0.001 );
		// The refund was queued for the ledger.
		$this->assertTrue( (bool) as_has_scheduled_action( 'asizor_record_refund', null, 'asizor' ) );
	}

	/**
	 * Uninstall deletes the plugin's rows and options only; a merchant's own rate stays, orders keep labels.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS on.
	 */
	public function test_uninstall_deletes_only_plugin_rows( $hpos ) {
		$this->use_hpos( $hpos );
		$order    = $this->admin_recalculate( $this->denver_order() );
		$labels   = array_keys( self::tax_by_label( $order ) );
		$merchant = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '2.9000',
				'tax_rate_name'     => 'Merchant CO',
				'tax_rate_priority' => 1,
				'tax_rate_shipping' => 0,
				'tax_rate_class'    => '',
			)
		);
		update_option( 'woocommerce_merchant_marker', 'keep' );

		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'asizor-sales-tax/asizor-sales-tax.php' );
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		wp_cache_flush(); // uninstall.php deletes options with SQL, under the option cache.

		global $wpdb;
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class = %s", Asizor_Rate_Rows::class_slug() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, $left );
		$this->assertNotNull( WC_Tax::_get_tax_rate( $merchant ) );
		$this->assertSame( 'keep', get_option( 'woocommerce_merchant_marker' ) );
		$this->assertFalse( get_option( 'asizor_connection' ) );
		$this->assertSame( $labels, array_keys( self::tax_by_label( wc_get_order( $order->get_id() ) ) ) );
	}
}
