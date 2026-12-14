<?php
/**
 * Asizor_Backfill: 24 months of orders, newest first, stopping at the server's allowance.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Backfill.
 */
class BackfillTest extends WpTestCase {

	/**
	 * Orders served per page.
	 *
	 * @var array
	 */
	public $pages = array();

	/**
	 * Queries passed to wc_get_orders.
	 *
	 * @var array
	 */
	public $queries = array();

	/**
	 * Whether as_has_scheduled_action reports a pending batch.
	 *
	 * @var bool
	 */
	public $pending = false;

	protected function set_up() {
		parent::set_up();
		$this->pages   = array();
		$this->queries = array();
		$this->pending = false;
		$this->connect();
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'wc_get_orders' )->alias(
			function ( $query ) {
				$this->queries[] = $query;
				return isset( $this->pages[ $query['paged'] ] ) ? $this->pages[ $query['paged'] ] : array();
			}
		);
		Functions\when( 'as_has_scheduled_action' )->alias(
			function () {
				return $this->pending;
			}
		);
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( $time, $hook, $args = array(), $group = '' ) {
				$this->scheduled[] = array( 'as_schedule_single_action', $hook, array( $args, $group ), $time - time() );
				return 1;
			}
		);
	}

	private function start() {
		Asizor_Backfill::on_connected();
	}

	/**
	 * Orders with IDs and dates, newest first.
	 *
	 * @param array $ids_dates id => Y-m-d.
	 * @return Asizor_RC_Order[]
	 */
	private function orders( array $ids_dates ) {
		$out = array();
		foreach ( $ids_dates as $id => $date ) {
			$order          = new Asizor_RC_Order( $id );
			$order->paid    = new Asizor_RC_Date( $date );
			$order->status  = 'completed';
			$out[]          = $order;
		}
		return $out;
	}

	private function ok( $n = 1 ) {
		for ( $i = 0; $i < $n; $i++ ) {
			$this->responses[] = $this->json_response( 200, array() );
		}
	}

	private function posts() {
		return array_values(
			array_filter(
				$this->http,
				function ( $call ) {
					return 'POST' === $call[0];
				}
			)
		);
	}

	private function last_put() {
		foreach ( array_reverse( $this->http ) as $call ) {
			if ( 'PUT' === $call[0] ) {
				$this->assertSame( 'https://api.asizor.com/v1/store/settings', $call[1] );
				return json_decode( $call[2]['body'], true );
			}
		}
		$this->fail( 'no PUT /v1/store/settings' );
	}

	public function test_connect_schedules_page_one_once() {
		$this->start();
		$this->assertSame( array( 'as_enqueue_async_action', 'asizor_backfill_batch', array( array( 'page' => 1, 'attempt' => 0 ), 'asizor' ) ), $this->scheduled[0] );
		$this->assertSame( 'running', $this->options['asizor_backfill']['status'] );
		$this->assertSame( 0, $this->options['asizor_backfill']['loaded'] );
		$this->assertSame( gmdate( 'Y-m-d', strtotime( '-24 months' ) ), $this->options['asizor_backfill']['from'] );

		$this->scheduled = array();
		$this->pending   = true;
		$this->start();
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_batch_query_and_backfill_payloads_with_refunds() {
		$this->start();
		$orders              = $this->orders( array( 12 => '2026-11-30', 11 => '2026-10-01' ) );
		$orders[0]->refunds  = array( new Asizor_RC_Refund( 120, '-43.08', '-3.08' ) );
		$orders[0]->meta['_asizor_components'] = array( array( 'jurisdiction_id' => '08', 'name' => 'Colorado', 'type' => 'state', 'rate' => '0.029', 'taxable_amount' => '1', 'tax' => '1' ) );
		$this->pages[1]      = $orders;
		$this->ok( 4 );

		Asizor_Backfill::batch( 1, 0 );

		$q = $this->queries[0];
		$this->assertSame( 'shop_order', $q['type'] );
		$this->assertSame( array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded' ), $q['status'] );
		$this->assertSame( '>=' . $this->options['asizor_backfill']['from'], $q['date_created'] );
		$this->assertSame( array( 'date', 'DESC', 50, 1, 'objects' ), array( $q['orderby'], $q['order'], $q['limit'], $q['paged'], $q['return'] ) );

		$posts = $this->posts();
		$this->assertSame( 'https://api.asizor.com/v1/transactions', $posts[0][1] );
		$first = json_decode( $posts[0][2]['body'], true );
		$this->assertSame( 'backfill', $first['origin'] );
		$this->assertArrayNotHasKey( 'components', $first );
		$this->assertSame( 'https://api.asizor.com/v1/transactions/12/refunds', $posts[1][1] );
		$this->assertSame( '11', json_decode( $posts[2][2]['body'], true )['external_id'] );
		$this->assertSame( 'backfill', $orders[1]->meta['_asizor_origin'] );

		$this->assertSame( array( 'from' => $this->options['asizor_backfill']['from'], 'loaded' => 2, 'skipped_before' => null, 'status' => 'complete' ), $this->last_put()['backfill'] );
		$this->assertSame( 'complete', $this->options['asizor_backfill']['status'] );
	}

	public function test_already_recorded_orders_are_skipped() {
		$this->start();
		$orders                                  = $this->orders( array( 12 => '2026-11-30' ) );
		$orders[0]->meta['_asizor_recorded_at']  = 1;
		$orders[0]->meta['_asizor_recorded_to']  = 'production';
		$this->pages[1]                          = $orders;
		$this->ok();

		Asizor_Backfill::batch( 1, 0 );

		$this->assertSame( array(), $this->posts() );
		$this->assertSame( 0, $this->last_put()['backfill']['loaded'] );
	}

	public function test_full_page_schedules_the_next_with_progress() {
		$this->start();
		$ids = array();
		for ( $i = 100; $i > 50; $i-- ) {
			$ids[ $i ] = '2026-11-01';
		}
		$this->pages[1] = $this->orders( $ids );
		$this->ok( 50 );

		Asizor_Backfill::batch( 1, 0 );

		$this->assertSame( array( 'as_enqueue_async_action', 'asizor_backfill_batch', array( array( 'page' => 2, 'attempt' => 0 ), 'asizor' ) ), end( $this->scheduled ) );
		$this->assertSame( 'running', $this->options['asizor_backfill']['status'] );
		$this->assertSame( 50, $this->options['asizor_backfill']['loaded'] );
		$this->assertSame( 2, $this->options['asizor_backfill']['page'] );
	}

	public function test_stops_at_the_allowance_and_reports_what_was_not_loaded() {
		$this->start();
		$this->pages[1]    = $this->orders( array( 12 => '2026-11-30', 11 => '2026-10-01', 10 => '2026-09-01' ) );
		$this->responses[] = $this->json_response( 200, array() );
		$this->responses[] = $this->json_response( 403, array( 'error' => array( 'code' => 'transaction_limit_reached' ) ) );
		$this->ok();

		Asizor_Backfill::batch( 1, 0 );

		$this->assertCount( 2, $this->posts(), 'no order after the refusal is sent' );
		$this->assertSame( array( 'from' => $this->options['asizor_backfill']['from'], 'loaded' => 1, 'skipped_before' => '2026-10-01', 'status' => 'stopped_at_allowance' ), $this->last_put()['backfill'] );
		$this->assertSame( 'stopped_at_allowance', $this->options['asizor_backfill']['status'] );
		$this->assertSame( '2026-10-01', $this->options['asizor_backfill']['skipped_before'] );
	}

	public function test_server_errors_retry_the_page_then_fail() {
		$this->start();
		$this->pages[1] = $this->orders( array( 12 => '2026-11-30' ) );
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$this->responses[] = $this->json_response( 503, array() );
			Asizor_Backfill::batch( 1, $attempt );
			$this->assertSame( array( 'page' => 1, 'attempt' => $attempt + 1 ), end( $this->scheduled )[2][0] );
			$this->assertSame( Asizor_Recorder::BACKOFF[ $attempt + 1 ], end( $this->scheduled )[3] );
		}
		$this->assertSame( 'running', $this->options['asizor_backfill']['status'] );

		$this->responses[] = $this->json_response( 429, array( 'error' => array( 'code' => 'rate_limited' ) ) );
		$this->ok();
		Asizor_Backfill::batch( 1, 5 );
		$this->assertSame( 'failed', $this->last_put()['backfill']['status'] );
		$this->assertSame( 'failed', $this->options['asizor_backfill']['status'] );
	}

	public function test_paused_while_the_site_address_differs() {
		$this->start();
		$this->home     = 'https://copy.example.com';
		$this->pages[1] = $this->orders( array( 12 => '2026-11-30' ) );

		Asizor_Backfill::batch( 1, 0 );

		$this->assertSame( array(), $this->http );
		$this->assertSame( array(), $this->queries );
		$this->assertSame( HOUR_IN_SECONDS, end( $this->scheduled )[3] );
	}
}
