<?php
/**
 * Asizor_Notices: one calm, resolvable notice per condition (Guideline 11).
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Notices.
 */
class NoticesTest extends WpTestCase {

	/**
	 * Per-user meta for user 7.
	 *
	 * @var array
	 */
	public $meta = array();

	/**
	 * Current screen id.
	 *
	 * @var string
	 */
	public $screen = 'dashboard';

	/**
	 * Whether prices include tax.
	 *
	 * @var bool
	 */
	public $inclusive = false;

	protected function set_up() {
		parent::set_up();
		$this->connect();
		$this->meta      = array();
		$this->screen    = 'dashboard';
		$this->inclusive = false;
		Functions\when( 'get_user_meta' )->alias(
			function ( $user, $key ) {
				return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
			}
		);
		Functions\when( 'update_user_meta' )->alias(
			function ( $user, $key, $value ) {
				$this->meta[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_current_screen' )->alias(
			function () {
				return (object) array( 'id' => $this->screen );
			}
		);
		Functions\when( 'wc_get_screen_ids' )->justReturn( array( 'woocommerce_page_wc-settings', 'edit-shop_order' ) );
		Functions\when( 'wc_prices_include_tax' )->alias(
			function () {
				return $this->inclusive;
			}
		);
		Functions\when( 'wp_nonce_url' )->alias(
			function ( $url ) {
				return $url . '&_ajax_nonce=n';
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			function ( $args, $url ) {
				return $url . ( $args ? '&' . http_build_query( $args ) : '' );
			}
		);
		Functions\when( 'WC' )->justReturn(
			(object) array(
				'countries' => new class() {
					/**
					 * US states.
					 *
					 * @return array
					 */
					public function get_states() {
						return array(
							'IL' => 'Illinois',
							'FL' => 'Florida',
							'CA' => 'California',
						);
					}
				},
			)
		);
		$this->set_status( array() );
	}

	private function set_status( array $overrides ) {
		$this->transients['asizor_store_status'] = array(
			array_merge(
				array(
					'calculation'       => array(
						'state'       => 'ok',
						'upgrade_url' => null,
					),
					'storage'           => array( 'state' => 'ok' ),
					'collecting_states' => array( 'CA' ),
					'nexus'             => array( 'states' => array() ),
					'stale'             => false,
					'fetched_at'        => 1765530000,
				),
				$overrides
			),
			900,
		);
	}

	private function html() {
		ob_start();
		Asizor_Notices::render();
		return html_entity_decode( ob_get_clean(), ENT_QUOTES );
	}

	public function test_nothing_to_say_prints_nothing() {
		$this->assertSame( '', $this->html() );
	}

	public function test_tax_inclusive_prices_notice_links_woocommerce_tax_settings() {
		$this->inclusive = true;
		$html            = $this->html();
		$this->assertStringContainsString( "Your prices include tax, so Asizor isn't calculating checkout tax. WooCommerce's own tax settings apply. Asizor works with prices entered without tax.", $html );
		$this->assertStringContainsString( 'href="https://shop.example.com/wp-admin/admin.php?page=wc-settings&tab=tax"', $html );
		$this->assertStringContainsString( 'action=asizor_dismiss_notice&id=prices_include_tax', $html );
	}

	public function test_nothing_on_unrelated_admin_screens() {
		$this->inclusive = true;
		$this->screen    = 'edit-post';
		$this->assertSame( '', $this->html() );
		$this->screen = 'woocommerce_page_wc-settings';
		$this->assertStringContainsString( 'Your prices include tax', $this->html() );
	}

	public function test_nothing_for_users_who_cannot_manage_woocommerce() {
		$this->inclusive = true;
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( '', $this->html() );
	}

	public function test_another_tax_calculator_is_named() {
		$this->options['wc_connect_taxes_enabled'] = 'yes';
		$this->assertStringContainsString( 'Another tax calculator (WooCommerce Tax) is active. Two calculators can charge tax twice; turn one off.', $this->html() );
	}

	public function test_quota_notice_links_the_upgrade_url_from_the_status() {
		$this->set_status(
			array(
				'calculation' => array(
					'state'       => 'quota_reached',
					'upgrade_url' => 'https://app.asizor.com/billing?org=1',
				),
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( "this month's included orders are used up", $html );
		$this->assertStringContainsString( 'href="https://app.asizor.com/billing?org=1"', $html );
		$this->assertStringContainsString( 'Upgrade plan', $html );
	}

	public function test_non_https_upgrade_url_is_never_a_link() {
		$this->set_status(
			array(
				'calculation' => array(
					'state'       => 'spend_cap_reached',
					'upgrade_url' => 'javascript:alert(1)',
				),
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'spending limit', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
	}

	public function test_email_unconfirmed_says_how_to_confirm() {
		$this->set_status( array( 'calculation' => array( 'state' => 'email_unconfirmed' ) ) );
		$this->assertStringContainsString( 'Confirm your email', $this->html() );
	}

	public function test_calculation_notice_is_suppressed_while_the_same_incident_shows() {
		$this->set_status( array( 'calculation' => array( 'state' => 'fair_use_reached' ) ) );
		$this->options['asizor_incident'] = array(
			'kind'        => 'fair_use_reached',
			'fallback'    => 'zero',
			'upgrade_url' => null,
			'started_at'  => 1,
			'notified'    => true,
			'dismissed'   => false,
		);
		$this->assertSame( '', $this->html() );

		$this->options['asizor_incident']['kind'] = 'timeout';
		$this->assertStringContainsString( 'fair-use limit', $this->html() );
	}

	public function test_storage_notices() {
		$this->set_status( array( 'storage' => array( 'state' => 'over_allowance' ) ) );
		$this->assertStringContainsString( "over your plan's storage allowance", $this->html() );

		$this->set_status( array( 'storage' => array( 'state' => 'recording_stopped' ) ) );
		$html = $this->html();
		$this->assertStringContainsString( 'stopped recording new orders', $html );
		$this->assertStringContainsString( 'Checkout tax still works', $html );
	}

	public function test_passed_state_not_collected_points_to_the_collecting_states_setting() {
		$this->set_status(
			array(
				'nexus' => array(
					'states' => array(
						array(
							'state'  => 'IL',
							'status' => 'exceeded',
						),
						array(
							'state'  => 'CA',
							'status' => 'exceeded',
						),
						array(
							'state'  => 'FL',
							'status' => 'approaching',
						),
					),
				),
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'Your sales into Illinois passed its threshold. If you register there, add Illinois to States where you collect tax so Asizor charges its tax.', $html );
		$this->assertStringContainsString( 'section=asizor', $html );
		$this->assertStringNotContainsString( 'California', $html ); // Already collected.
		$this->assertStringNotContainsString( 'Florida', $html ); // Not over.
		$this->assertSame( 1, substr_count( $html, 'class="notice ' ) );
	}

	public function test_dismissal_lasts_until_the_condition_changes() {
		$this->set_status( array( 'storage' => array( 'state' => 'over_allowance' ) ) );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_get_referer' )->justReturn( false );
		Functions\when( 'wp_send_json_success' )->justReturn( null );
		$_GET['id'] = 'storage';

		Asizor_Notices::handle_dismiss();
		unset( $_GET['id'] );

		$this->assertSame( '', $this->html() );
		$this->set_status( array( 'storage' => array( 'state' => 'recording_stopped' ) ) );
		$this->assertStringContainsString( 'stopped recording new orders', $this->html() );
	}

	public function test_dismiss_checks_the_ajax_nonce() {
		$checked = array();
		Functions\when( 'check_ajax_referer' )->alias(
			function ( $action ) use ( &$checked ) {
				$checked[] = $action;
				return 1;
			}
		);
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_get_referer' )->justReturn( false );
		Functions\when( 'wp_send_json_success' )->justReturn( null );
		Functions\when( 'wp_send_json_error' )->justReturn( null );

		Asizor_Notices::handle_dismiss();

		$this->assertSame( array( 'asizor_dismiss_notice' ), $checked );
		$this->assertSame( '', isset( $this->meta['asizor_dismissed_notices'] ) ? 'stored' : '' ); // No id: nothing stored.
	}
}
