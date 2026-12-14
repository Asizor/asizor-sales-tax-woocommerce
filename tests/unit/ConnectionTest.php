<?php
/**
 * Asizor_Connection: token storage, single-flight refresh, disconnect state, Site Health redaction.
 *
 * @package Asizor_Sales_Tax
 */

/**
 * Tests for Asizor_Connection.
 */
class ConnectionTest extends WpTestCase {

	private function refreshed() {
		return $this->json_response(
			200,
			array(
				'access_token'  => 'asz_at_new',
				'refresh_token' => 'asz_rt_new',
				'expires_in'    => 3600,
			)
		);
	}

	public function test_not_connected_without_an_option() {
		$this->assertSame( 'not_connected', Asizor_Connection::state() );
		$this->assertNull( Asizor_Connection::access_token() );
	}

	public function test_first_write_adds_the_option_with_autoload_no() {
		Asizor_Connection::save( array( 'client_id' => 'cli_1' ) );
		$this->assertSame( 'no', $this->autoload['asizor_connection'] );
		Asizor_Connection::save( array( 'client_id' => 'cli_2' ) );
		$this->assertFalse( $this->autoload['asizor_connection'] );
	}

	public function test_fresh_token_is_returned_without_http() {
		$this->connect();
		$this->assertSame( 'asz_at_current', Asizor_Connection::access_token() );
		$this->assertSame( array(), $this->http );
	}

	public function test_held_lock_returns_the_still_valid_token_without_http() {
		$this->connect( array( 'expires_at' => time() + 120 ) );
		$this->options['asizor_refresh_lock'] = time() + 30;

		$this->assertSame( 'asz_at_current', Asizor_Connection::refresh_if_needed( false ) );
		$this->assertSame( array(), $this->http );
	}

	public function test_held_lock_with_an_expired_token_returns_null_without_http() {
		$this->connect( array( 'expires_at' => time() - 5 ) );
		$this->options['asizor_refresh_lock'] = time() + 30;

		$this->assertNull( Asizor_Connection::refresh_if_needed( false ) );
		$this->assertSame( array(), $this->http );
	}

	public function test_stale_lock_is_deleted_and_taken_once() {
		$this->connect( array( 'expires_at' => time() - 5 ) );
		$this->options['asizor_refresh_lock'] = time() - 1;
		$this->responses                      = array( $this->refreshed() );

		$this->assertSame( 'asz_at_new', Asizor_Connection::refresh_if_needed( false ) );
		$this->assertCount( 1, $this->http );
		$this->assertSame( 'refresh_token', $this->http[0][2]['body']['grant_type'] );
		$this->assertSame( 'asz_rt_current', $this->http[0][2]['body']['refresh_token'] );
		$this->assertSame( 'cli_1', $this->http[0][2]['body']['client_id'] );
		$this->assertArrayNotHasKey( 'asizor_refresh_lock', $this->options, 'lock released' );
		$c = $this->options['asizor_connection'];
		$this->assertSame( 'asz_rt_new', $c['refresh_token'] );
		$this->assertSame( 'site-1', $c['site_id'] );
		$this->assertSame( 'shop.example.com', $c['site_host'] );
	}

	public function test_lock_is_taken_with_a_thirty_second_expiry() {
		$this->connect( array( 'expires_at' => time() - 5 ) );
		$seen            = null;
		$this->responses = array( $this->refreshed() );
		\Brain\Monkey\Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$seen ) {
				$seen         = isset( $this->options['asizor_refresh_lock'] ) ? $this->options['asizor_refresh_lock'] : null;
				$this->http[] = array( 'POST', $url, $args );
				return array_shift( $this->responses );
			}
		);

		Asizor_Connection::refresh_if_needed( false );

		$this->assertEqualsWithDelta( time() + 30, $seen, 2 );
	}

	public function test_due_but_valid_token_is_not_refreshed_inside_a_checkout_request() {
		$this->connect( array( 'expires_at' => time() + 300 ) );
		$this->assertSame( 'asz_at_current', Asizor_Connection::refresh_if_needed( false ) );
		$this->assertSame( array(), $this->http );
	}

	public function test_scheduled_refresh_refreshes_inside_the_window() {
		$this->connect( array( 'expires_at' => time() + 300 ) );
		$this->responses = array( $this->refreshed() );

		Asizor_Connection::scheduled_refresh();

		$this->assertSame( 'asz_at_new', $this->options['asizor_connection']['access_token'] );
	}

	public function test_scheduled_refresh_skips_a_token_outside_the_window() {
		$this->connect();
		Asizor_Connection::scheduled_refresh();
		$this->assertSame( array(), $this->http );
	}

	public function test_invalid_grant_disconnects_keeping_the_client_and_one_notice() {
		$this->connect( array( 'expires_at' => time() - 5 ) );
		$this->responses = array( $this->json_response( 400, array( 'error' => 'invalid_grant' ) ) );

		$this->assertNull( Asizor_Connection::refresh_if_needed( false ) );

		$c = $this->options['asizor_connection'];
		$this->assertSame( 'cli_1', $c['client_id'] );
		$this->assertArrayNotHasKey( 'access_token', $c );
		$this->assertArrayNotHasKey( 'refresh_token', $c );
		$this->assertSame( 'disconnected', Asizor_Connection::state() );
		$this->assertSame( 1, $this->options['asizor_reconnect_notice'] );
	}

	public function test_server_error_keeps_the_tokens() {
		$this->connect( array( 'expires_at' => time() - 5 ) );
		$this->responses = array( $this->json_response( 503, array( 'error' => 'temporarily_unavailable' ) ) );

		$this->assertNull( Asizor_Connection::refresh_if_needed( false ) );
		$this->assertSame( 'asz_rt_current', $this->options['asizor_connection']['refresh_token'] );
		$this->assertSame( 'connected', Asizor_Connection::state() );
	}

	public function test_connecting_schedules_the_hourly_refresh() {
		Asizor_Connection::store_tokens(
			array(
				'access_token'  => 'a',
				'refresh_token' => 'r',
				'expires_in'    => 3600,
			),
			'production'
		);
		$this->assertSame( 'as_schedule_recurring_action', $this->scheduled[0][0] );
		$this->assertSame( 3600, $this->scheduled[0][2][0] ); // [timestamp, [interval, hook, ...]].
		$this->assertSame( 'asizor_refresh_token', $this->scheduled[0][2][1] );
	}

	public function test_site_health_never_shows_tokens() {
		$this->connect();
		$info = Asizor_Connection::debug_information( array() );
		$dump = json_encode( $info );
		$this->assertStringNotContainsString( 'asz_at_current', $dump );
		$this->assertStringNotContainsString( 'asz_rt_current', $dump );
		$this->assertSame(
			array( 'connected', 'environment', 'store' ),
			array_keys( $info['asizor-sales-tax']['fields'] )
		);
	}

	public function test_disconnect_deletes_tokens_and_the_schedule() {
		$this->connect();
		$this->options['asizor_reconnect_notice'] = 1;
		Asizor_Connection::disconnect();
		$this->assertArrayNotHasKey( 'asizor_connection', $this->options );
		$this->assertArrayNotHasKey( 'asizor_reconnect_notice', $this->options );
		$this->assertSame( 'not_connected', Asizor_Connection::state() );
		$this->assertContains( 'as_unschedule_all_actions', array_column( $this->scheduled, 0 ) );
	}
}
