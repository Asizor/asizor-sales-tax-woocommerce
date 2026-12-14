<?php
/**
 * Rate-rows spike, run inside a real WordPress + WooCommerce (see blueprint.json and `npm run spike`).
 *
 * Proves that taxes written against Asizor_Rate_Rows rows render one line per jurisdiction on the order,
 * that a partial refund of a mixed-rate order refunds the right tax per rate_id, and records how the
 * rows behave in the Tax settings, under native rate matching, on "Recalculate" and after uninstall.
 * Prints PASS / FAIL / INFO lines to test-results/spike.log in the plugin directory and to stdout.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__, 2 ) . '/includes/class-rate-rows.php';

$asizor_log_dir = dirname( __DIR__, 2 ) . '/test-results';
wp_mkdir_p( $asizor_log_dir );
$asizor_log = $asizor_log_dir . '/spike.log';
file_put_contents( $asizor_log, '' );

$asizor_out = function ( $status, $name, $detail = '' ) use ( $asizor_log ) {
	$line = trim( "{$status} {$name} {$detail}" ) . "\n";
	file_put_contents( $asizor_log, $line, FILE_APPEND );
	echo $line; // phpcs:ignore WordPress.Security.EscapeOutput
};
$asizor_check = function ( $name, $ok, $detail = '' ) use ( $asizor_out ) {
	$asizor_out( $ok ? 'PASS' : 'FAIL', $name, $detail );
};

try {
	$asizor_out( 'INFO', 'versions', 'WordPress ' . get_bloginfo( 'version' ) . ', WooCommerce ' . WC()->version . ', PHP ' . PHP_VERSION );

	update_option( 'woocommerce_calc_taxes', 'yes' );
	update_option( 'woocommerce_prices_include_tax', 'no' );
	update_option( 'woocommerce_tax_round_at_subtotal', 'no' );

	$state_id = Asizor_Rate_Rows::ensure_row( 'CO', 'Colorado State', '2.9', 1 );
	$city_id  = Asizor_Rate_Rows::ensure_row( 'CO', 'Denver City', '4.81', 3 );
	$asizor_check( 'rows-created', $state_id > 0 && $city_id > 0 && $state_id !== $city_id, "state={$state_id} city={$city_id}" );
	$asizor_check( 'rows-idempotent', Asizor_Rate_Rows::ensure_row( 'CO', 'Denver City', '4.8100', 3 ) === $city_id );

	// Two lines: 100.00 and 50.00, taxed by both jurisdictions.
	$lines = array(
		array( 'Widget', 100.00, array( $state_id => 2.90, $city_id => 4.81 ) ),
		array( 'Gadget', 50.00, array( $state_id => 1.45, $city_id => 2.41 ) ),
	);
	$order = wc_create_order();
	$order->set_billing_country( 'US' );
	$order->set_billing_state( 'CO' );
	$order->set_billing_postcode( '80202' );
	$order->set_shipping_country( 'US' );
	$order->set_shipping_state( 'CO' );
	$order->set_shipping_postcode( '80202' );
	$item_ids = array();
	foreach ( $lines as $line ) {
		$product = new WC_Product_Simple();
		$product->set_name( $line[0] );
		$product->set_regular_price( (string) $line[1] );
		$product->save();

		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( $line[1] );
		$item->set_total( $line[1] );
		$item->set_taxes(
			array(
				'total'    => $line[2],
				'subtotal' => $line[2],
			)
		);
		$order->add_item( $item );
		$order->save();
		$item_ids[] = $item->get_id();
	}
	$order->update_taxes();
	$order->calculate_totals( false );
	$order->set_status( 'processing' );
	$order->save();

	// Re-read from storage (HPOS or posts, whichever the site uses).
	$order  = wc_get_order( $order->get_id() );
	$labels = array();
	foreach ( $order->get_items( 'tax' ) as $tax_item ) {
		$labels[ $tax_item->get_rate_id() ] = array( $tax_item->get_label(), (float) $tax_item->get_tax_total() );
	}
	ksort( $labels );
	$expected = array(
		$state_id => array( 'Colorado State', 4.35 ),
		$city_id  => array( 'Denver City', 7.22 ),
	);
	ksort( $expected );
	$asizor_check( 'labels-per-jurisdiction', $labels === $expected, wp_json_encode( $labels ) );
	$asizor_check( 'order-totals', abs( (float) $order->get_total() - 161.57 ) < 0.001 && abs( (float) $order->get_total_tax() - 11.57 ) < 0.001, 'total=' . $order->get_total() . ' tax=' . $order->get_total_tax() );

	// What customers see on the thank-you page and in emails.
	$shown = array();
	foreach ( $order->get_tax_totals() as $code => $total ) {
		$shown[] = $total->label . '=' . $total->amount;
	}
	sort( $shown );
	$asizor_check( 'email-tax-totals', array( 'Colorado State=4.35', 'Denver City=7.22' ) === $shown, implode( ', ', $shown ) . ' (orders.' . ( wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled() ? 'hpos' : 'posts' ) . ')' );

	// Partial refund: the Widget line only.
	$refund = wc_create_refund(
		array(
			'order_id'       => $order->get_id(),
			'amount'         => 107.71,
			'reason'         => 'spike',
			'refund_payment' => false,
			'restock_items'  => false,
			'line_items'     => array(
				$item_ids[0] => array(
					'qty'          => 1,
					'refund_total' => 100.00,
					'refund_tax'   => array(
						$state_id => 2.90,
						$city_id  => 4.81,
					),
				),
			),
		)
	);
	if ( is_wp_error( $refund ) ) {
		throw new Exception( 'wc_create_refund: ' . $refund->get_error_message() );
	}
	$order    = wc_get_order( $order->get_id() );
	$per_item = array(
		'widget_state' => $order->get_tax_refunded_for_item( $item_ids[0], $state_id ),
		'widget_city'  => $order->get_tax_refunded_for_item( $item_ids[0], $city_id ),
		'gadget_state' => $order->get_tax_refunded_for_item( $item_ids[1], $state_id ),
		'gadget_city'  => $order->get_tax_refunded_for_item( $item_ids[1], $city_id ),
	);
	$per_rate = array(
		$state_id => round( $order->get_total_tax_refunded_by_rate_id( $state_id ), 2 ),
		$city_id  => round( $order->get_total_tax_refunded_by_rate_id( $city_id ), 2 ),
	);
	$asizor_check(
		'refund-per-rate',
		abs( $per_item['widget_state'] - 2.90 ) < 0.001 && abs( $per_item['widget_city'] - 4.81 ) < 0.001
			&& 0.0 === (float) $per_item['gadget_state'] && 0.0 === (float) $per_item['gadget_city']
			&& abs( $per_rate[ $state_id ] - 2.90 ) < 0.001 && abs( $per_rate[ $city_id ] - 4.81 ) < 0.001,
		wp_json_encode( array( 'per_item' => $per_item, 'per_rate' => $per_rate ) )
	);
	$asizor_check( 'refund-total-tax', abs( (float) $order->get_total_tax_refunded() - 7.71 ) < 0.001, 'tax_refunded=' . $order->get_total_tax_refunded() );

	// Visibility: the class slug is not registered, so no settings section, no product dropdown entry,
	// and no Standard-rate listing.
	$registered = in_array( Asizor_Rate_Rows::class_slug(), WC_Tax::get_tax_class_slugs(), true );
	$dropdown   = array_key_exists( Asizor_Rate_Rows::class_slug(), wc_get_product_tax_class_options() );
	$standard   = array_keys( WC_Tax::get_rates_for_tax_class( '' ) );
	$asizor_check( 'class-hidden', ! $registered && ! $dropdown && ! in_array( $state_id, array_map( 'intval', $standard ), true ), 'registered=' . wp_json_encode( $registered ) . ' product_dropdown=' . wp_json_encode( $dropdown ) );

	// Native matching never applies the rows to a Standard-class product in that state.
	$native = WC_Tax::find_rates(
		array(
			'country'   => 'US',
			'state'     => 'CO',
			'postcode'  => '80202',
			'city'      => 'DENVER',
			'tax_class' => '',
		)
	);
	$asizor_check( 'native-match-skips-rows', ! isset( $native[ $state_id ] ) && ! isset( $native[ $city_id ] ), 'native_rate_ids=' . wp_json_encode( array_keys( $native ) ) );

	// A virtual (non-persistent) rate id, for contrast: the label WooCommerce shows for it.
	$asizor_out( 'INFO', 'virtual-rate-label', '"' . WC_Tax::get_rate_label( 987654321 ) . '" (what an order line would show without a persistent row)' );

	// Admin "Recalculate" re-runs native rate matching for the line items.
	$copy = wc_create_order();
	foreach ( $order->get_items() as $src ) {
		$dup = new WC_Order_Item_Product();
		$dup->set_product( $src->get_product() );
		$dup->set_quantity( 1 );
		$dup->set_subtotal( $src->get_subtotal() );
		$dup->set_total( $src->get_total() );
		$dup->set_taxes( $src->get_taxes() );
		$copy->add_item( $dup );
	}
	$copy->set_billing_country( 'US' );
	$copy->set_billing_state( 'CO' );
	$copy->set_billing_postcode( '80202' );
	$copy->update_taxes();
	$copy->calculate_totals( true );
	$asizor_out( 'INFO', 'recalculate-with-taxes', 'tax after calculate_totals(true)=' . $copy->get_total_tax() . ' (11.57 before; a drop means the admin Recalculate button discards plugin taxes)' );

	// Uninstall cleanup: rows go, the order keeps its stored labels and refund amounts.
	$deleted = Asizor_Rate_Rows::delete_all();
	$order   = wc_get_order( $order->get_id() );
	$after   = array();
	foreach ( $order->get_items( 'tax' ) as $tax_item ) {
		$after[] = $tax_item->get_label();
	}
	sort( $after );
	$asizor_check( 'uninstall-cleanup', $deleted >= 2 && null === WC_Tax::_get_tax_rate( $state_id ), "deleted={$deleted}" );
	$asizor_out( 'INFO', 'labels-after-uninstall', implode( ', ', $after ) . '; tax_refunded=' . $order->get_total_tax_refunded() );
} catch ( Throwable $e ) {
	$asizor_out( 'FAIL', 'exception', get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
}
