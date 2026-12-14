<?php
/**
 * Asizor_Recorder: lifecycle hooks enqueue, the scheduled actions call /v1/transactions.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Recorder.
 */
class RecorderTest extends WpTestCase {

	/**
	 * Orders by ID, served by wc_get_order.
	 *
	 * @var array
	 */
	public $orders = array();

	/**
	 * Pending actions as_has_scheduled_action reports, as hook|json(args).
	 *
	 * @var array
	 */
	public $pending = array();

	protected function set_up() {
		parent::set_up();
		$this->orders  = array();
		$this->pending = array();
		$this->connect();
		Functions\when( 'wc_get_order' )->alias(
			function ( $id ) {
				return isset( $this->orders[ $id ] ) ? $this->orders[ $id ] : false;
			}
		);
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'as_has_scheduled_action' )->alias(
			function ( $hook, $args = null ) {
				return in_array( $hook . '|' . json_encode( $args ), $this->pending, true );
			}
		);
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( $time, $hook, $args = array(), $group = '' ) {
				$this->scheduled[] = array( 'as_schedule_single_action', $hook, array( $args, $group ), $time - time() );
				return 1;
			}
		);
	}

	private function order( $id = 42 ) {
		$this->orders[ $id ] = new Asizor_RC_Order( $id );
		return $this->orders[ $id ];
	}

	private function recorded( $id = 42 ) {
		$order                               = $this->order( $id );
		$order->meta['_asizor_recorded_at']  = 1700000000;
		$order->meta['_asizor_recorded_to']  = 'production';
		return $order;
	}

	private function body( $i = 0 ) {
		return json_decode( $this->http[ $i ][2]['body'], true );
	}

	public function test_recordable_statuses_enqueue_a_record_job() {
		Asizor_Recorder::enqueue_record( 42 );
		$this->assertSame( array( 'as_enqueue_async_action', 'asizor_record_order', array( array( 'order_id' => 42 ), 'asizor' ) ), $this->scheduled[0] );
		$this->assertSame( array(), $this->http, 'nothing is sent from the hook itself' );
	}

	public function test_register_hooks_lifecycle_but_not_pending_or_draft() {
		$added = array();
		Functions\when( 'add_action' )->alias(
			function ( $hook ) use ( &$added ) {
				$added[] = $hook;
			}
		);
		Asizor_Recorder::register();
		foreach ( array( 'woocommerce_order_status_processing', 'woocommerce_order_status_completed', 'woocommerce_order_status_on-hold', 'woocommerce_order_status_cancelled', 'woocommerce_order_status_failed', 'woocommerce_trash_order', 'wp_trash_post', 'woocommerce_order_refunded', 'woocommerce_update_order', 'asizor_record_order', 'asizor_void_order', 'asizor_record_refund' ) as $hook ) {
			$this->assertContains( $hook, $added );
		}
		$this->assertNotContains( 'woocommerce_order_status_pending', $added );
		$this->assertNotContains( 'woocommerce_order_status_checkout-draft', $added );
	}

	public function test_no_duplicate_enqueue_while_pending() {
		$this->pending[] = 'asizor_record_order|' . json_encode( array( 'order_id' => 42 ) );
		Asizor_Recorder::enqueue_record( 42 );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_record_posts_the_order_and_marks_it() {
		$order                             = $this->order();
		$order->meta['_asizor_components'] = array(
			array(
				'jurisdiction_id' => '08',
				'name'            => 'Colorado',
				'type'            => 'state',
				'rate'            => '0.029',
				'taxable_amount'  => '105.00',
				'tax'             => '8.10',
			),
		);
		$this->responses[]                 = $this->json_response( 200, array( 'external_id' => '42' ) );

		Asizor_Recorder::record_order( 42 );

		$this->assertSame( 'POST', $this->http[0][0] );
		$this->assertSame( 'https://api.asizor.com/v1/transactions', $this->http[0][1] );
		$this->assertSame( 'live', $this->body()['origin'] );
		$this->assertSame( '08', $this->body()['components'][0]['jurisdiction_id'] );
		$this->assertNotEmpty( $order->meta['_asizor_recorded_at'] );
		$this->assertSame( 'production', $order->meta['_asizor_recorded_to'] );
		$this->assertTrue( Asizor_Recorder::is_recorded( $order ) );
	}

	public function test_record_also_posts_existing_refunds() {
		$order             = $this->order();
		$order->refunds    = array( new Asizor_RC_Refund( 77, '-43.08', '-3.08' ) );
		$this->responses[] = $this->json_response( 200, array() );
		$this->responses[] = $this->json_response( 200, array() );

		Asizor_Recorder::record_order( 42 );

		$this->assertSame( 'https://api.asizor.com/v1/transactions/42/refunds', $this->http[1][1] );
		$this->assertSame( '77', $this->body( 1 )['refund_id'] );
	}

	public function test_pending_order_is_not_recorded_by_a_stale_job() {
		$this->order()->status = 'pending';
		Asizor_Recorder::record_order( 42 );
		$this->assertSame( array(), $this->http );
	}

	public function test_retryable_errors_back_off_then_leave_a_note() {
		$order = $this->order();
		foreach ( array( 0 => 60, 1 => 300, 2 => 900, 3 => 3600, 4 => 21600 ) as $attempt => $wait ) {
			$this->responses[] = $this->json_response( 503, array() );
			Asizor_Recorder::record_order( 42, $attempt );
			$last = end( $this->scheduled );
			$this->assertSame( 'asizor_record_order', $last[1] );
			$this->assertSame( array( 'order_id' => 42, 'attempt' => $attempt + 1 ), $last[2][0] );
			$this->assertSame( $wait, $last[3] );
		}
		$this->assertSame( array(), $order->notes );

		$this->responses[] = $this->json_response( 429, array( 'error' => array( 'code' => 'rate_limited' ) ) );
		Asizor_Recorder::record_order( 42, 5 );
		$this->assertCount( 5, $this->scheduled );
		$this->assertSame( array( "Asizor couldn't record this order; it will be included next time the order changes." ), $order->notes );
		$this->assertArrayNotHasKey( '_asizor_recorded_at', $order->meta );
	}

	public function test_retry_after_longer_than_backoff_wins() {
		$this->order();
		$this->responses[] = $this->json_response( 429, array( 'error' => array( 'code' => 'rate_limited' ) ), array( 'retry-after' => '120' ) );
		Asizor_Recorder::record_order( 42 );
		$this->assertSame( 120, end( $this->scheduled )[3] );
	}

	public function test_client_error_leaves_a_note_with_the_api_message_and_no_retry() {
		$order             = $this->order();
		$this->responses[] = $this->json_response(
			400,
			array(
				'error' => array(
					'code'    => 'invalid_parameter',
					'message' => 'state must be a US state',
				),
			)
		);
		Asizor_Recorder::record_order( 42 );
		$this->assertSame( array(), $this->scheduled );
		$this->assertSame( array( 'Asizor did not record this order: state must be a US state' ), $order->notes );
	}

	public function test_site_mismatch_skips_without_calling() {
		$this->home = 'https://copy.example.com';
		$order      = $this->order();
		Asizor_Recorder::record_order( 42 );
		$this->assertSame( array(), $this->http );
		$this->assertSame( 'site_mismatch', $order->meta['_asizor_record_skipped'] );
	}

	public function test_cancel_of_a_recorded_order_enqueues_void_and_void_patches() {
		$order = $this->recorded();
		Asizor_Recorder::enqueue_void( 42 );
		$this->assertSame( array( 'as_enqueue_async_action', 'asizor_void_order', array( array( 'order_id' => 42 ), 'asizor' ) ), $this->scheduled[0] );

		$order->status     = 'cancelled';
		$this->responses[] = $this->json_response( 200, array() );
		Asizor_Recorder::void_order( 42 );
		$this->assertSame( 'PATCH', $this->http[0][0] );
		$this->assertSame( 'https://api.asizor.com/v1/transactions/42', $this->http[0][1] );
		$this->assertSame( array( 'status' => 'voided' ), $this->body() );
		$this->assertFalse( Asizor_Recorder::is_recorded( $order ) );
	}

	public function test_cancel_or_trash_of_an_unrecorded_order_does_nothing() {
		$this->order();
		Asizor_Recorder::enqueue_void( 42 );
		Asizor_Recorder::enqueue_void( 999 ); // A non-order post being trashed.
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_refund_hook_enqueues_and_posts_under_the_sale() {
		$this->recorded();
		$this->orders[77] = new Asizor_RC_Refund( 77, '-43.08', '-3.08' );
		Asizor_Recorder::enqueue_refund( 42, 77 );
		$this->assertSame( array( 'as_enqueue_async_action', 'asizor_record_refund', array( array( 'order_id' => 42, 'refund_id' => 77 ), 'asizor' ) ), $this->scheduled[0] );

		$this->responses[] = $this->json_response( 200, array() );
		Asizor_Recorder::record_refund( 42, 77 );
		$this->assertSame( 'https://api.asizor.com/v1/transactions/42/refunds', $this->http[0][1] );
		$this->assertSame(
			array(
				'refund_id'  => '77',
				'amount'     => '40.00',
				'tax_amount' => '3.08',
				'date'       => '2026-11-20',
			),
			$this->body()
		);
	}

	public function test_admin_edit_of_a_recorded_order_re_records() {
		$this->recorded();
		Asizor_Recorder::on_update( 42 );
		$this->assertSame( 'asizor_record_order', $this->scheduled[0][1] );
	}

	public function test_update_of_an_unrecorded_or_cancelled_order_does_not_record() {
		$this->order( 42 );
		$this->recorded( 43 )->status = 'cancelled';
		Asizor_Recorder::on_update( 42 );
		Asizor_Recorder::on_update( 43 );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_recorders_own_save_does_not_re_record() {
		$order = new class( 42 ) extends Asizor_RC_Order {
			public function save() {
				Asizor_Recorder::on_update( $this->id );
				return parent::save();
			}
		};
		$order->meta['_asizor_recorded_at'] = 1;
		$order->meta['_asizor_recorded_to'] = 'production';
		$this->orders[42]                   = $order;
		$this->responses[]                  = $this->json_response( 200, array() );
		Asizor_Recorder::record_order( 42 );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_recorded_in_development_is_not_recorded_in_production() {
		$order                              = $this->recorded();
		$order->meta['_asizor_recorded_to'] = 'development';
		$this->assertFalse( Asizor_Recorder::is_recorded( $order ) );
	}
}
