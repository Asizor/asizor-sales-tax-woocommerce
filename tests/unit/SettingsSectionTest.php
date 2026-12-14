<?php
/**
 * The Tax tab section: connect box, connected settings, save and sync, Home task.
 *
 * @package Asizor_Sales_Tax
 */

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;
use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Settings_Section.
 */
class SettingsSectionTest extends WpTestCase {

	/**
	 * Nonce checks made, as [action, field].
	 *
	 * @var array
	 */
	private $nonce_checks = array();

	protected function set_up() {
		parent::set_up();
		$GLOBALS['current_section'] = 'asizor';
		$this->nonce_checks         = array();
		WC_Tax::$classes            = array(
			(object) array(
				'slug' => 'reduced-rate',
				'name' => 'Reduced rate',
			),
		);
		TaskLists::$added           = array();

		$this->options['woocommerce_default_country'] = 'US:CO';
		$this->options['woocommerce_store_address']   = '1400 Wazee St';
		$this->options['woocommerce_store_city']      = 'Denver';
		$this->options['woocommerce_store_postcode']  = '80202';

		Functions\when( 'add_query_arg' )->alias(
			function ( $args, $url ) {
				return $args ? $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ) : $url;
			}
		);
		Functions\when( 'wp_nonce_url' )->alias(
			function ( $url, $action ) {
				return $url . '&_wpnonce=nonce-' . $action;
			}
		);
		Functions\when( 'wp_nonce_field' )->alias(
			function ( $action, $name ) {
				echo '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stand-in.
			}
		);
		Functions\when( 'selected' )->alias(
			function ( $a, $b, $display = true ) {
				return (string) $a === (string) $b ? " selected='selected'" : '';
			}
		);
		Functions\when( 'get_terms' )->justReturn( array() );
		Functions\when( 'WC' )->justReturn(
			(object) array(
				'countries' => new class() {
					/**
					 * US state names (two are enough for the test).
					 *
					 * @return array
					 */
					public function get_states() {
						return array(
							'CO' => 'Colorado',
							'UT' => 'Utah',
						);
					}
				},
			)
		);
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'check_admin_referer' )->alias(
			function ( $action, $field ) {
				$this->nonce_checks[] = array( $action, $field );
				return 1;
			}
		);
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( $timestamp, $hook ) {
				$this->scheduled[] = array( 'as_schedule_single_action', $hook, array( $timestamp ) );
				return 1;
			}
		);
	}

	protected function tear_down() {
		unset( $GLOBALS['current_section'], $GLOBALS['hide_save_button'], $_GET['asizor_notice'], $_GET['asizor_result'] );
		parent::tear_down();
	}

	/**
	 * Captured output of the section.
	 *
	 * @return string
	 */
	private function render() {
		ob_start();
		Asizor_Settings_Section::output();
		return (string) ob_get_clean();
	}

	/**
	 * Category list cached as if the API had answered.
	 *
	 * @param array $options id => name.
	 */
	private function categories( array $options ) {
		$this->transients['asizor_category_options'] = array( $options, 86400 );
	}

	public function test_adds_the_asizor_section_to_the_tax_tab() {
		$sections = Asizor_Settings_Section::add_section( array( '' => 'Tax options' ) );

		$this->assertSame( 'Asizor', $sections['asizor'] );
		$this->assertSame( 'Tax options', $sections[''] );
	}

	public function test_renders_only_on_the_asizor_section() {
		$GLOBALS['current_section'] = 'standard';

		$this->assertSame( '', $this->render() );
		$this->assertArrayNotHasKey( 'hide_save_button', $GLOBALS );
	}

	public function test_not_connected_shows_only_the_connect_box_and_step_one() {
		$html = $this->render();

		$this->assertStringContainsString( 'Connect your store to Asizor', $html );
		$this->assertStringContainsString( 'admin-post.php?action=asizor_connect', $html );
		$this->assertStringContainsString( '_wpnonce=nonce-asizor_connect', $html );
		$this->assertStringContainsString( 'Asizor receives ship-to addresses, cart and order totals, and order IDs to calculate and record tax.', $html );
		$this->assertStringContainsString( 'https://asizor.com/trust', $html );
		$this->assertMatchesRegularExpression( '/<li class="on" aria-current="step">1\. Connect<\/li>/', $html );
		$this->assertStringContainsString( '2. Your products', $html );
		$this->assertStringContainsString( '3. Try a test order', $html );
		$this->assertStringNotContainsString( 'States where you collect tax', $html );
		$this->assertStringNotContainsString( 'Save changes', $html );
		$this->assertSame( array(), $this->http, 'no API call before connecting' );
		$this->assertTrue( $GLOBALS['hide_save_button'] );
	}

	public function test_a_plain_http_site_is_told_to_turn_on_https() {
		$this->home = 'http://shop.example.com';

		$html = $this->render();

		$this->assertStringContainsString( 'needs your site to use https', $html );
		$this->assertStringNotContainsString( 'asizor_connect', $html );
	}

	public function test_a_user_without_the_capability_sees_nothing() {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertSame( '', $this->render() );
	}

	public function test_connected_shows_status_states_ship_from_and_category_map() {
		$this->connect();
		$this->categories(
			array(
				'clothing' => 'Clothing',
				'evil'     => '<script>alert(1)</script>',
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'Connected to Asizor as shop.example.com · Production', $html );
		$this->assertStringContainsString( 'States where you collect tax', $html );
		$this->assertMatchesRegularExpression( "/<option value=\"CO\" selected='selected'>Colorado<\/option>/", $html );
		$this->assertStringContainsString( 'value="1400 Wazee St"', $html );
		$this->assertStringContainsString( 'name="asizor[class_map][standard]"', $html );
		$this->assertStringContainsString( 'name="asizor[class_map][reduced-rate]"', $html );
		$this->assertStringContainsString( 'General merchandise (default)', $html );
		$this->assertStringContainsString( '<option value="clothing">Clothing</option>', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'name="_asizor_nonce" value="nonce-asizor_settings"', $html );
		$this->assertStringContainsString( 'value="asizor_save_settings"', $html );
		$this->assertStringContainsString( 'value="asizor_disconnect"', $html );
		$this->assertMatchesRegularExpression( '/<li class="on" aria-current="step">2\. Your products<\/li>/', $html );
		$this->assertStringNotContainsString( 'Connect your store to Asizor', $html );
	}

	public function test_connected_development_shows_the_environment() {
		$this->connect( array( 'environment' => 'development' ) );
		$this->categories( array() );

		$this->assertStringContainsString( '· Development', $this->render() );
	}

	public function test_category_list_failure_keeps_the_default_and_the_saved_value() {
		$this->connect();
		$this->options['asizor_settings'] = array( 'class_map' => array( 'standard' => 'clothing' ) );

		$html = $this->render(); // No stubbed response: the category request fails.

		$this->assertStringContainsString( 'product types couldn&#039;t be loaded', $html );
		$this->assertStringContainsString( "<option value=\"clothing\" selected='selected'>clothing</option>", $html );
	}

	public function test_backfill_progress_line() {
		$this->connect();
		$this->categories( array() );
		$this->options['asizor_backfill'] = array(
			'status'         => 'stopped_at_allowance',
			'loaded'         => 1200,
			'skipped_before' => '2025-03-04',
		);

		$this->assertStringContainsString( 'Loaded 1200 past orders. Orders before 2025-03-04 weren&#039;t loaded', $this->render() );
	}

	public function test_save_validates_stores_and_syncs() {
		$this->connect();
		$this->responses[] = $this->json_response( 200, array( 'collecting_states' => array( 'CO', 'UT' ) ) );

		$notice = Asizor_Settings_Section::save(
			array(
				'collecting_states' => array( 'ut', 'CO', 'XX', 'CO' ),
				'ship_from'         => array(
					'line1'       => '1400 Wazee St',
					'city'        => 'Denver',
					'state'       => 'CO',
					'postal_code' => '80202',
				),
				'class_map'         => array(
					'standard'     => 'clothing',
					'reduced-rate' => '',
					'unknown'      => 'food',
				),
				'product_cat_map'   => array(
					'12' => 'gift_card',
					'0'  => 'food',
				),
			)
		);

		$this->assertSame( 'saved', $notice );
		$settings = $this->options['asizor_settings'];
		$this->assertSame( array( 'CO', 'UT' ), $settings['collecting_states'] );
		$this->assertSame( 'US', $settings['ship_from']['country'] );
		$this->assertSame( array( 'standard' => 'clothing' ), $settings['class_map'] );
		$this->assertSame( array( 12 => 'gift_card' ), $settings['product_cat_map'] );
		$this->assertTrue( $settings['setup']['products'] );
		$this->assertSame( 'no', $this->autoload['asizor_settings'] );
		$this->assertSame( 'https://api.asizor.com/v1/store/settings', $this->http[0][1] );
		$this->assertSame( array( 'CO', 'UT' ), json_decode( $this->http[0][2]['body'], true )['collecting_states'] );
		$this->assertSame( 3, Asizor_Settings_Section::setup_step() );
	}

	public function test_an_invalid_zip_saves_nothing_and_calls_nothing() {
		$this->connect();

		$notice = Asizor_Settings_Section::save(
			array(
				'collecting_states' => array( 'CO' ),
				'ship_from'         => array(
					'state'       => 'CO',
					'postal_code' => '8020',
				),
			)
		);

		$this->assertSame( 'invalid_ship_from', $notice );
		$this->assertArrayNotHasKey( 'asizor_settings', $this->options );
		$this->assertSame( array(), $this->http );
	}

	public function test_sync_failure_keeps_the_local_save_and_retries() {
		$this->connect();
		$this->responses[] = new WP_Error( 'http_request_failed', 'connection refused' );

		$notice = Asizor_Settings_Section::save(
			array(
				'collecting_states' => array( 'CO' ),
				'ship_from'         => array(
					'state'       => 'CO',
					'postal_code' => '80202',
				),
			)
		);

		$this->assertSame( 'sync_retry', $notice );
		$this->assertSame( array( 'CO' ), $this->options['asizor_settings']['collecting_states'] );
		$this->assertSame( 'asizor_sync_settings', $this->scheduled[0][1] );

		$_GET['asizor_notice'] = 'sync_retry';
		$this->categories( array() );
		$this->assertStringContainsString( 'It will try again in 5 minutes.', $this->render() );
	}

	public function test_progress_indicator_disappears_after_a_test_order() {
		$this->connect();
		$this->categories( array() );
		$this->options['asizor_settings'] = array( 'setup' => array( 'products' => true ) );
		$this->assertSame( 3, Asizor_Settings_Section::setup_step() );

		Asizor_Settings_Section::mark_setup( 'tested' );

		$this->assertSame( 0, Asizor_Settings_Section::setup_step() );
		$this->assertStringNotContainsString( 'asizor-steps', $this->render() );
	}

	public function test_connect_callback_result_is_shown() {
		$_GET['asizor_result'] = 'asizor_state_mismatch';

		$this->assertStringContainsString( 'The connection didn&#039;t finish (asizor_state_mismatch).', $this->render() );
	}

	public function test_actions_check_the_capability_and_the_nonce() {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_die' )->alias(
			function () {
				throw new RuntimeException( 'wp_die' );
			}
		);

		try {
			Asizor_Settings_Section::guard();
			$this->fail( 'guard must stop a user without manage_woocommerce' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		}

		Functions\when( 'current_user_can' )->justReturn( true );
		Asizor_Settings_Section::guard();
		$this->assertSame( array( array( 'asizor_settings', '_asizor_nonce' ) ), $this->nonce_checks );
	}

	public function test_home_task_links_to_the_section_until_connected() {
		Asizor_Settings_Section::register_home_task();

		$this->assertCount( 1, TaskLists::$added );
		list( $list, $task ) = TaskLists::$added[0];
		$this->assertSame( 'extended', $list );
		$this->assertSame( 'list:extended', $task->task_list );
		$this->assertStringContainsString( 'section=asizor', $task->get_action_url() );
		$this->assertFalse( $task->is_complete() );

		$this->connect();
		$this->assertTrue( $task->is_complete() );
	}

	/**
	 * A Denver cart answer with three components and their sources.
	 *
	 * @return array
	 */
	private function denver_answer() {
		return array(
			'lines'        => array(
				array(
					'id'         => 'test_1',
					'amount'     => 100.0,
					'tax'        => 8.0,
					'components' => array(
						array(
							'jurisdiction_id' => 'CO-state',
							'name'            => 'Colorado',
							'type'            => 'state',
							'rate'            => 0.029,
							'tax'             => 2.9,
							'uncertain'       => false,
						),
						array(
							'jurisdiction_id' => 'CO-denver',
							'name'            => 'Denver <b>city</b>',
							'type'            => 'city',
							'rate'            => 0.0515,
							'tax'             => 5.15,
							'uncertain'       => false,
						),
						array(
							'jurisdiction_id' => 'CO-scfd',
							'name'            => 'Scientific and Cultural Facilities District',
							'type'            => 'special',
							'rate'            => 0.001,
							'tax'             => 0.1,
							'uncertain'       => true,
						),
					),
				),
			),
			'shipping'     => null,
			'totals'       => array(
				'taxable_amount' => 100.0,
				'tax'            => 8.15,
				'tax_range'      => null,
			),
			'collecting'   => true,
			'unresolved'   => array(),
			'provenance'   => array(
				array(
					'jurisdiction_id' => 'CO-state',
					'source'          => array( 'url' => 'https://tax.colorado.gov/rates' ),
				),
				array(
					'jurisdiction_id' => 'CO-denver',
					'source'          => array( 'url' => 'javascript:alert(1)' ),
				),
			),
			'notes'        => array(),
			'disclaimer'   => 'Informational only; verify with your tax professional.',
			'environment'  => 'production',
		);
	}

	public function test_test_order_calls_the_cart_endpoint_once_and_records_nothing() {
		$this->connect();
		$this->responses[] = $this->json_response( 200, $this->denver_answer() );

		$result = Asizor_Test_Order::run(
			array(
				'line1'       => '1437 Bannock St',
				'city'        => 'Denver',
				'state'       => 'CO',
				'postal_code' => '80202',
				'amount'      => '100',
				'category'    => 'clothing',
			)
		);

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->http );
		list( $method, $url, $args ) = $this->http[0];
		$this->assertSame( 'POST', $method );
		$this->assertSame( 'https://api.asizor.com/v1/tax/sales/cart', $url );
		$body = json_decode( $args['body'], true );
		$this->assertSame( 'CO', $body['address']['state'] );
		$this->assertSame(
			array(
				array(
					'id'       => 'test_1',
					'amount'   => '100.00',
					'quantity' => 1,
					'category' => 'clothing',
				),
			),
			$body['lines']
		);
		$this->assertArrayNotHasKey( 'asizor_last_good', $this->options, 'never cached as last-good' );
	}

	public function test_test_order_rejects_a_bad_address_or_amount_without_calling() {
		$this->connect();

		$this->assertSame( 'asizor_invalid_address', Asizor_Test_Order::run( array( 'state' => 'CO', 'postal_code' => '802', 'amount' => '10' ) )->get_error_code() );
		$this->assertSame( 'asizor_invalid_amount', Asizor_Test_Order::run( array( 'state' => 'CO', 'postal_code' => '80202', 'amount' => '-5' ) )->get_error_code() );
		$this->assertSame( array(), $this->http );
	}

	public function test_result_shows_every_jurisdiction_line_with_its_source() {
		$this->connect();
		$this->categories( array() );
		$this->responses[] = $this->json_response( 200, $this->denver_answer() );

		Asizor_Test_Order::run_and_store(
			array(
				'state'       => 'CO',
				'postal_code' => '80202',
				'amount'      => '100.00',
			)
		);
		$html = $this->render();

		$this->assertStringContainsString( '<td>Colorado</td><td>state</td><td>2.9%</td><td>$2.90</td><td><a href="https://tax.colorado.gov/rates"', $html );
		$this->assertStringContainsString( 'Denver &lt;b&gt;city&lt;/b&gt;', $html );
		$this->assertStringContainsString( '<td>5.15%</td><td>$5.15</td><td></td>', $html, 'a non-https source is not linked' );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringContainsString( '(may not apply at this address)', $html );
		$this->assertStringContainsString( '$8.15', $html );
		$this->assertStringContainsString( 'Informational only; verify with your tax professional.', $html );
		$this->assertTrue( $this->options['asizor_settings']['setup']['tested'] );
		$this->assertCount( 1, array_filter( $this->http, function ( $call ) {
			return false !== strpos( $call[1], '/v1/tax/sales/cart' );
		} ) );
		$this->assertCount( 0, array_filter( $this->http, function ( $call ) {
			return false !== strpos( $call[1], '/v1/transactions' );
		} ) );
	}

	public function test_api_error_shows_the_plain_message_and_code() {
		$this->connect();
		$this->categories( array() );
		$this->responses[] = $this->json_response(
			429,
			array(
				'error' => array(
					'code'    => 'fair_use_exceeded',
					'message' => 'This store is over its fair-use limit.',
				),
			)
		);

		Asizor_Test_Order::run_and_store(
			array(
				'state'       => 'CO',
				'postal_code' => '80202',
				'amount'      => '100.00',
			)
		);
		$html = $this->render();

		$this->assertStringContainsString( 'This store is over its fair-use limit. <code>fair_use_exceeded</code>', $html );
		$this->assertArrayNotHasKey( 'asizor_settings', $this->options, 'a failed test order does not complete setup' );
	}

	public function test_a_state_not_collected_says_so() {
		$answer               = $this->denver_answer();
		$answer['collecting'] = false;

		ob_start();
		Asizor_Test_Order::render_answer( $answer, 'UT' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'collect tax in UT, so checkout charges no tax there', $html );
	}
}
