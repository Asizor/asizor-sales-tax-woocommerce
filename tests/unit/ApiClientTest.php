<?php
/**
 * Asizor_Api_Client: timeouts, no retry, error taxonomy, headers, site guard; latency summary.
 *
 * @package Asizor_Sales_Tax
 */

/**
 * Tests for Asizor_Api_Client and the latency statistics in Asizor_CLI.
 */
class ApiClientTest extends WpTestCase {

	protected function set_up() {
		parent::set_up();
		$this->connect();
	}

	private function call( $context = 'calculate' ) {
		return Asizor_Api_Client::request( 'POST', '/v1/tax/sales/cart', array( 'lines' => array() ), $context );
	}

	private function error_for( $response ) {
		$this->responses = array( $response );
		$result          = $this->call();
		$this->assertInstanceOf( WP_Error::class, $result );
		return $result;
	}

	public function test_calculate_uses_a_two_second_timeout_and_never_retries() {
		$result = $this->error_for( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 2001 milliseconds' ) );

		$this->assertSame( 'asizor_timeout', $result->get_error_code() );
		$this->assertCount( 1, $this->http );
		list( $method, $url, $args ) = $this->http[0];
		$this->assertSame( 'POST', $method );
		$this->assertSame( 'https://api.asizor.com/v1/tax/sales/cart', $url );
		$this->assertSame( 2.0, (float) $args['timeout'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertTrue( $args['blocking'] );
	}

	public function test_record_and_admin_timeouts() {
		$this->assertSame( 15.0, (float) Asizor_Api_Client::timeout( 'record' ) );
		$this->assertSame( 10.0, (float) Asizor_Api_Client::timeout( 'admin' ) );
		$this->assertLessThanOrEqual( 2.0, Asizor_Api_Client::timeout( 'calculate' ) );
	}

	public function test_sends_bearer_site_and_user_agent_headers_and_json() {
		$this->responses = array( $this->json_response( 200, array( 'totals' => array( 'tax' => '1.00' ) ) ) );

		$this->assertSame( array( 'totals' => array( 'tax' => '1.00' ) ), $this->call() );
		$args = $this->http[0][2];
		$this->assertSame( 'Bearer asz_at_current', $args['headers']['Authorization'] );
		$this->assertSame( 'shop.example.com', $args['headers']['X-Asizor-Site'] );
		$this->assertSame( 'application/json', $args['headers']['Content-Type'] );
		$this->assertSame( 'AsizorSalesTax/0.1.0', $args['user-agent'] );
		$this->assertSame( '{"lines":[]}', $args['body'] );
	}

	public function test_other_transport_errors_are_network_errors() {
		$this->assertSame( 'asizor_network', $this->error_for( new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ) )->get_error_code() );
	}

	public function test_blocked_external_requests_are_reported_as_blocked() {
		$result = $this->error_for( new WP_Error( 'http_request_not_executed', 'User has blocked requests through HTTP.' ) );
		$this->assertSame( 'asizor_blocked', $result->get_error_code() );
	}

	public function test_401_schedules_a_refresh_and_does_not_retry() {
		$result = $this->error_for( $this->json_response( 401, array( 'error' => array( 'code' => 'invalid_token' ) ) ) );

		$this->assertSame( 'asizor_unauthorized', $result->get_error_code() );
		$this->assertCount( 1, $this->http );
		$this->assertSame( array( 'as_enqueue_async_action', 'asizor_refresh_token', array( array( true ), 'asizor' ) ), $this->scheduled[0] );
	}

	public function test_403_carries_the_server_code() {
		$result = $this->error_for(
			$this->json_response(
				403,
				array(
					'error' => array(
						'code'    => 'insufficient_scope',
						'message' => 'm',
					),
				)
			)
		);
		$this->assertSame( 'asizor_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( 'insufficient_scope', $result->get_error_data()['code'] );
	}

	public function test_429_codes_map_one_to_one_with_retry_after() {
		foreach ( array( 'monthly_quota_exceeded', 'fair_use_exceeded', 'spend_cap_reached', 'rate_limited' ) as $code ) {
			$this->http = array();
			$result     = $this->error_for( $this->json_response( 429, array( 'error' => array( 'code' => $code ) ), array( 'retry-after' => '30' ) ) );
			$this->assertSame( 'asizor_' . $code, $result->get_error_code() );
			$this->assertSame( 30, $result->get_error_data()['retry_after'] );
		}
	}

	public function test_upgrade_url_is_kept_only_when_https() {
		$doc    = array(
			'error' => array(
				'code'        => 'monthly_quota_exceeded',
				'upgrade_url' => 'https://app.asizor.com/billing',
			),
		);
		$result = $this->error_for( $this->json_response( 429, $doc ) );
		$this->assertSame( 'https://app.asizor.com/billing', $result->get_error_data()['upgrade_url'] );

		$doc['error']['upgrade_url'] = 'http://evil.example/';
		$this->assertArrayNotHasKey( 'upgrade_url', $this->error_for( $this->json_response( 429, $doc ) )->get_error_data() );
	}

	public function test_5xx_is_a_server_error() {
		$this->assertSame( 'asizor_server', $this->error_for( $this->json_response( 503, 'Service Unavailable' ) )->get_error_code() );
	}

	public function test_non_json_2xx_is_an_invalid_response() {
		$this->assertSame( 'asizor_invalid_response', $this->error_for( $this->json_response( 200, '<html>' ) )->get_error_code() );
	}

	public function test_refuses_without_calling_when_under_a_second_of_execution_time_is_left() {
		$saved_limit = ini_get( 'max_execution_time' );
		$saved_start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? $_SERVER['REQUEST_TIME_FLOAT'] : null;
		ini_set( 'max_execution_time', '30' );
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 29.5;
		try {
			$result = $this->call();
		} finally {
			ini_set( 'max_execution_time', (string) $saved_limit );
			$_SERVER['REQUEST_TIME_FLOAT'] = $saved_start;
		}
		$this->assertSame( 'asizor_no_time', $result->get_error_code() );
		$this->assertSame( array(), $this->http );
	}

	public function test_site_mismatch_blocks_production_calls_without_http() {
		$this->home = 'https://copy.example.com';
		$result     = $this->call();
		$this->assertSame( 'asizor_site_mismatch', $result->get_error_code() );
		$this->assertSame( array(), $this->http );
	}

	public function test_not_connected_makes_no_call() {
		$this->options = array();
		$this->assertSame( 'asizor_not_connected', $this->call()->get_error_code() );
		$this->assertSame( array(), $this->http );
	}

	public function test_latency_summary_percentiles_and_shares() {
		$ms      = range( 10, 2500, 10 ); // 250 samples: 10, 20, ... 2500 ms.
		$summary = Asizor_CLI::summarize( $ms, 3 );

		$this->assertSame( 250, $summary['count'] );
		$this->assertSame( 3, $summary['errors'] );
		$this->assertSame( 1250.0, $summary['p50'] );
		$this->assertSame( 2380.0, $summary['p95'] );
		$this->assertSame( 2480.0, $summary['p99'] );
		$this->assertSame( 60.0, $summary['over_1000'] );
		$this->assertSame( 40.0, $summary['over_1500'] );
		$this->assertSame( 20.0, $summary['over_2000'] );
	}
}
