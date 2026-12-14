<?php
/**
 * Shared helpers: HPOS on/off, the recorded mock API answers, a Denver order.
 *
 * @package Asizor_Sales_Tax
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\Features\FeaturesController;

/**
 * Base class for the integration tests.
 */
abstract class Asizor_Integration_Test_Case extends WP_UnitTestCase {

	/**
	 * Requests the tests' HTTP stub saw: list of [method, url, decoded body].
	 *
	 * @var array
	 */
	protected $http = array();

	/**
	 * Both order storage modes.
	 *
	 * @return array
	 */
	public function storage_modes() {
		return array(
			'hpos'  => array( true ),
			'posts' => array( false ),
		);
	}

	public function set_up() {
		parent::set_up();
		$this->http = array();
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		add_filter( 'pre_http_request', array( $this, 'answer_http' ), 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'answer_http' ), 10 );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Switches order storage, the way WooCommerce's own test helpers do.
	 *
	 * @param bool $hpos Whether HPOS is the authoritative store.
	 */
	protected function use_hpos( $hpos ) {
		$features = wc_get_container()->get( FeaturesController::class );
		$features->change_feature_enable( 'custom_order_tables', true );
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, wc_bool_to_string( $hpos ) );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		$current = WC_Data_Store::load( 'order' )->get_current_class_name();
		$this->assertSame( $hpos, is_a( $current, Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class, true ), "order store is {$current}" );
	}

	/**
	 * A recorded mock API fixture.
	 *
	 * @param string $name File name without .json.
	 * @return array
	 */
	protected static function fixture( $name ) {
		return json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/mock-api/fixtures/' . $name . '.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * The cart fixture with the request's line ids (matched by amount), as the mock server answers.
	 *
	 * @param string $name    Fixture name.
	 * @param array  $request Decoded request body.
	 * @return array
	 */
	protected static function cart_answer( $name, array $request ) {
		$answer = self::fixture( $name );
		$pool   = $answer['lines'];
		$lines  = array();
		foreach ( $request['lines'] as $line ) {
			foreach ( $pool as $i => $candidate ) {
				if ( abs( (float) $candidate['amount'] - (float) $line['amount'] ) < 0.001 ) {
					$candidate['id'] = $line['id'];
					$lines[]         = $candidate;
					unset( $pool[ $i ] );
					continue 2;
				}
			}
			throw new RuntimeException( 'No fixture line for amount ' . $line['amount'] );
		}
		$answer['lines'] = $lines;
		if ( ! isset( $request['shipping_amount'] ) ) {
			$answer['shipping'] = null;
		}
		return $answer;
	}

	/**
	 * Hook: pre_http_request. Answers Asizor API calls like the mock server; nothing leaves the process.
	 *
	 * @param false|array $pre  Short-circuit value.
	 * @param array       $args Request args.
	 * @param string      $url  URL.
	 * @return array|WP_Error
	 */
	public function answer_http( $pre, $args, $url ) {
		$body         = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : null;
		$path         = (string) wp_parse_url( $url, PHP_URL_PATH );
		$this->http[] = array( $args['method'], $path, $body );
		$status       = 200;
		$answer       = $body;
		if ( '/v1/tax/sales/cart' === $path ) {
			$answer = self::cart_answer( 'cart-denver', $body );
		} elseif ( '/v1/store/status' === $path ) {
			$answer = self::fixture( 'store-status' );
		} elseif ( 'POST' === $args['method'] ) {
			$status = 201;
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $answer ),
			'response' => array(
				'code'    => $status,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * The calls made to one path.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path (exact or a regex starting with #).
	 * @return array Bodies.
	 */
	protected function calls( $method, $path ) {
		$out = array();
		foreach ( $this->http as $call ) {
			$hit = 0 === strpos( $path, '#' ) ? preg_match( $path, $call[1] ) : $call[1] === $path;
			if ( $call[0] === $method && $hit ) {
				$out[] = $call[2];
			}
		}
		return $out;
	}

	/**
	 * A Denver order with the fixture's two lines (100.00 and 50.00) and 10.00 shipping, no tax yet.
	 *
	 * @return WC_Order
	 */
	protected function denver_order() {
		$order = wc_create_order();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$order->{"set_{$type}_first_name"}( 'Test' );
			$order->{"set_{$type}_address_1"}( '1437 Bannock St' );
			$order->{"set_{$type}_city"}( 'Denver' );
			$order->{"set_{$type}_state"}( 'CO' );
			$order->{"set_{$type}_postcode"}( '80202' );
			$order->{"set_{$type}_country"}( 'US' );
		}
		foreach ( array( 'Widget' => '100.00', 'Gadget' => '50.00' ) as $name => $price ) {
			$product = new WC_Product_Simple();
			$product->set_name( $name );
			$product->set_regular_price( $price );
			$product->save();
			$order->add_product( $product, 1 );
		}
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '10.00' );
		$order->add_item( $shipping );
		$order->calculate_totals( false );
		$order->save();
		return $order;
	}

	/**
	 * Recalculates an order the way the admin Recalculate button does (wp-admin, taxes on).
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order Reloaded order.
	 */
	protected function admin_recalculate( WC_Order $order ) {
		set_current_screen( 'woocommerce_page_wc-orders' );
		$order->calculate_totals( true );
		$order->save();
		set_current_screen( 'front' );
		return wc_get_order( $order->get_id() );
	}
}
