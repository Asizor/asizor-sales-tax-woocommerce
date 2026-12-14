<?php
/**
 * Collecting states and ship-from sync to PUT /v1/store/settings.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Store_Settings_Sync.
 */
class StoreSettingsSyncTest extends WpTestCase {

	protected function set_up() {
		parent::set_up();
		$this->options['woocommerce_default_country'] = 'US:CO';
		$this->options['woocommerce_store_address']   = '1400 Wazee St';
		$this->options['woocommerce_store_city']      = 'Denver';
		$this->options['woocommerce_store_postcode']  = '80202';
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( $timestamp, $hook, $args = array(), $group = '' ) {
				$this->scheduled[] = array( 'as_schedule_single_action', $hook, array( $timestamp, $args, $group ) );
				return 1;
			}
		);
	}

	public function test_defaults_are_the_base_state_and_base_address() {
		$current = Asizor_Store_Settings_Sync::current();

		$this->assertSame( array( 'CO' ), $current['collecting_states'] );
		$this->assertSame( 'Denver', $current['ship_from']['city'] );
		$this->assertSame( 'CO', $current['ship_from']['state'] );
		$this->assertSame( '80202', $current['ship_from']['postal_code'] );
	}

	public function test_a_non_us_base_country_defaults_to_no_states() {
		$this->options['woocommerce_default_country'] = 'CA:ON';

		$this->assertSame( array(), Asizor_Store_Settings_Sync::current()['collecting_states'] );
	}

	public function test_push_sends_collecting_states_and_ship_from() {
		$this->connect();
		$this->options['asizor_settings']   = array(
			'collecting_states' => array( 'CO', 'UT' ),
			'ship_from'         => array(
				'line1'       => '1400 Wazee St',
				'city'        => 'Denver',
				'state'       => 'CO',
				'postal_code' => '80202',
				'country'     => 'US',
			),
		);
		$this->options['asizor_sync_error'] = 'asizor_network';
		$this->responses[]                  = $this->json_response( 200, array( 'collecting_states' => array( 'CO', 'UT' ) ) );

		$result = Asizor_Store_Settings_Sync::push();

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->http );
		list( $method, $url, $args ) = $this->http[0];
		$this->assertSame( 'PUT', $method );
		$this->assertSame( 'https://api.asizor.com/v1/store/settings', $url );
		$body = json_decode( $args['body'], true );
		$this->assertSame( array( 'CO', 'UT' ), $body['collecting_states'] );
		$this->assertSame(
			array(
				'line1'       => '1400 Wazee St',
				'city'        => 'Denver',
				'state'       => 'CO',
				'postal_code' => '80202',
				'country'     => 'US',
			),
			$body['ship_from']
		);
		$this->assertArrayNotHasKey( 'asizor_sync_error', $this->options );
	}

	public function test_a_retryable_failure_schedules_one_retry_in_five_minutes() {
		$this->connect();
		$this->responses[] = $this->json_response( 503, array( 'error' => array( 'code' => 'unavailable' ) ) );

		$result = Asizor_Store_Settings_Sync::push();

		$this->assertSame( 'asizor_server', $result->get_error_code() );
		$this->assertSame( 'asizor_server', $this->options['asizor_sync_error'] );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( 'asizor_sync_settings', $this->scheduled[0][1] );
		$this->assertEqualsWithDelta( time() + 300, $this->scheduled[0][2][0], 2 );
	}

	public function test_a_rejected_change_is_not_retried() {
		$this->connect();
		$this->responses[] = $this->json_response( 400, array( 'error' => array( 'code' => 'invalid_state' ) ) );

		$result = Asizor_Store_Settings_Sync::push();

		$this->assertSame( 'asizor_client_error', $result->get_error_code() );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_connecting_saves_the_defaults_without_autoload_and_pushes_them() {
		$this->connect();
		$this->responses[] = $this->json_response( 200, array( 'collecting_states' => array( 'CO' ) ) );

		Asizor_Store_Settings_Sync::on_connected();

		$this->assertSame( array( 'CO' ), $this->options['asizor_settings']['collecting_states'] );
		$this->assertSame( 'no', $this->autoload['asizor_settings'] );
		$body = json_decode( $this->http[0][2]['body'], true );
		$this->assertSame( array( 'CO' ), $body['collecting_states'] );
	}

	public function test_connecting_keeps_saved_settings() {
		$this->connect();
		$this->options['asizor_settings'] = array(
			'collecting_states' => array( 'UT' ),
			'ship_from'         => array(
				'state'       => 'UT',
				'postal_code' => '84101',
				'country'     => 'US',
			),
			'class_map'         => array( 'standard' => 'clothing' ),
		);
		$this->responses[]                = $this->json_response( 200, array() );

		Asizor_Store_Settings_Sync::on_connected();

		$this->assertSame( array( 'UT' ), $this->options['asizor_settings']['collecting_states'] );
		$this->assertSame( array( 'standard' => 'clothing' ), $this->options['asizor_settings']['class_map'] );
		$this->assertSame( array( 'UT' ), json_decode( $this->http[0][2]['body'], true )['collecting_states'] );
	}

	public function test_the_token_response_environment_wins_over_the_hint() {
		Asizor_Connection::store_tokens(
			array(
				'access_token'  => 'a',
				'refresh_token' => 'r',
				'environment'   => 'development',
			),
			'production'
		);

		$this->assertSame( 'development', Asizor_Connection::environment() );
	}
}
