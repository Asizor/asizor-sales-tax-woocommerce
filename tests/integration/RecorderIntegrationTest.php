<?php
/**
 * Order recording on a real WooCommerce: status transitions enqueue the right Action Scheduler actions and
 * the posted payloads carry only the fields the ledger's request schemas allow. HPOS on and off.
 *
 * @package Asizor_Sales_Tax
 */

/**
 * Recorder status mapping end to end.
 */
class RecorderIntegrationTest extends Asizor_Integration_Test_Case {

	/**
	 * TransactionRequest in the published OpenAPI document (additionalProperties: false).
	 */
	const SALE_REQUIRED = array( 'external_id', 'state', 'amount', 'taxable_amount', 'tax_amount', 'date' );
	const SALE_ALLOWED  = array( 'external_id', 'state', 'amount', 'taxable_amount', 'tax_amount', 'date', 'category', 'marketplace_facilitated', 'retail_amount', 'components', 'origin' );

	/**
	 * TransactionComponent.
	 */
	const COMPONENT_REQUIRED = array( 'jurisdiction_id', 'name', 'type', 'rate', 'taxable_amount', 'tax' );
	const COMPONENT_ALLOWED  = array( 'jurisdiction_id', 'name', 'type', 'rate', 'taxable_amount', 'tax', 'uncertain' );

	/**
	 * RefundRequest.
	 */
	const REFUND_REQUIRED = array( 'refund_id', 'amount', 'date' );
	const REFUND_ALLOWED  = array( 'refund_id', 'amount', 'tax_amount', 'date' );

	/**
	 * Whether an action is pending for an order.
	 *
	 * @param string $hook     Hook.
	 * @param int    $order_id Order ID.
	 * @return bool
	 */
	private static function queued( $hook, $order_id ) {
		foreach ( as_get_scheduled_actions(
			array(
				'hook'   => $hook,
				'group'  => 'asizor',
				'status' => ActionScheduler_Store::STATUS_PENDING,
			)
		) as $action ) {
			$args = $action->get_args();
			if ( isset( $args['order_id'] ) && (int) $args['order_id'] === (int) $order_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Asserts a body has the required keys and nothing outside the allowed ones.
	 *
	 * @param array $required Required keys.
	 * @param array $allowed  Allowed keys.
	 * @param array $body     Body.
	 */
	private function assertShape( array $required, array $allowed, array $body ) {
		$this->assertSame( array(), array_diff( $required, array_keys( $body ) ), 'missing required fields' );
		$this->assertSame( array(), array_diff( array_keys( $body ), $allowed ), 'fields the schema does not allow' );
	}

	/**
	 * Processing enqueues a record; the action posts a schema-shaped sale with the order's components.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS on.
	 */
	public function test_processing_enqueues_record_and_posts_a_schema_shaped_sale( $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->admin_recalculate( $this->denver_order() );
		$order->set_status( 'processing' );
		$order->save();

		$this->assertTrue( self::queued( 'asizor_record_order', $order->get_id() ) );
		$this->assertFalse( self::queued( 'asizor_void_order', $order->get_id() ) );

		Asizor_Recorder::record_order( $order->get_id() );
		$sales = $this->calls( 'POST', '/v1/transactions' );
		$this->assertCount( 1, $sales );
		$sale = $sales[0];
		$this->assertShape( self::SALE_REQUIRED, self::SALE_ALLOWED, $sale );
		$this->assertSame( (string) $order->get_id(), (string) $sale['external_id'] );
		$this->assertSame( 'CO', $sale['state'] );
		$this->assertSame( 'live', $sale['origin'] );
		$this->assertEqualsWithDelta( (float) $order->get_total_tax(), (float) $sale['tax_amount'], 0.001 );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $sale['date'] );
		$this->assertNotEmpty( $sale['components'] );
		foreach ( $sale['components'] as $component ) {
			$this->assertShape( self::COMPONENT_REQUIRED, self::COMPONENT_ALLOWED, $component );
		}
		$this->assertTrue( Asizor_Recorder::is_recorded( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * Cancelled after recording enqueues a void; the void PATCHes the sale and clears the recorded mark.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS on.
	 */
	public function test_cancel_of_a_recorded_order_enqueues_void( $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->admin_recalculate( $this->denver_order() );
		$order->set_status( 'processing' );
		$order->save();
		Asizor_Recorder::record_order( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'cancelled' );
		$order->save();
		$this->assertTrue( self::queued( 'asizor_void_order', $order->get_id() ) );

		Asizor_Recorder::void_order( $order->get_id() );
		$voids = $this->calls( 'PATCH', '/v1/transactions/' . $order->get_id() );
		$this->assertSame( array( array( 'status' => 'voided' ) ), $voids );
		$this->assertFalse( Asizor_Recorder::is_recorded( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * A pending or failed order that was never recorded enqueues nothing.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS on.
	 */
	public function test_unrecorded_failed_order_enqueues_nothing( $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->denver_order();
		$order->set_status( 'failed' );
		$order->save();
		$this->assertFalse( self::queued( 'asizor_record_order', $order->get_id() ) );
		$this->assertFalse( self::queued( 'asizor_void_order', $order->get_id() ) );
	}

	/**
	 * A refund enqueues asizor_record_refund; the action posts a schema-shaped refund under the sale.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS on.
	 */
	public function test_refund_enqueues_and_posts_a_schema_shaped_refund( $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->admin_recalculate( $this->denver_order() );
		$order->set_status( 'completed' );
		$order->save();
		Asizor_Recorder::record_order( $order->get_id() );

		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => 20.0,
				'refund_payment' => false,
			)
		);
		$this->assertNotWPError( $refund );
		$this->assertTrue( self::queued( 'asizor_record_refund', $order->get_id() ) );

		Asizor_Recorder::record_refund( $order->get_id(), $refund->get_id() );
		$posted = $this->calls( 'POST', '#^/v1/transactions/' . $order->get_id() . '/refunds$#' );
		$this->assertCount( 1, $posted );
		$this->assertShape( self::REFUND_REQUIRED, self::REFUND_ALLOWED, $posted[0] );
		$this->assertSame( (string) $refund->get_id(), (string) $posted[0]['refund_id'] );
		$this->assertEqualsWithDelta( 20.0, (float) $posted[0]['amount'], 0.001 );
	}
}
