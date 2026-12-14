<?php
/**
 * Asizor_Dashboard_Widget: sketch 045 C + B bars, rendering server verdicts only.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Dashboard_Widget.
 */
class DashboardWidgetTest extends WpTestCase {

	/**
	 * Per-user meta for user 7.
	 *
	 * @var array
	 */
	public $meta = array();

	/**
	 * Widgets registered, as [id, title].
	 *
	 * @var array
	 */
	public $widgets = array();

	protected function set_up() {
		parent::set_up();
		$this->connect();
		$this->meta    = array();
		$this->widgets = array();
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
		Functions\when( 'wp_add_dashboard_widget' )->alias(
			function ( $id, $title ) {
				$this->widgets[] = array( $id, $title );
			}
		);
		Functions\when( 'wp_date' )->alias(
			function ( $format, $ts ) {
				return gmdate( 'F j, Y', $ts );
			}
		);
		Functions\when( 'wp_nonce_url' )->alias(
			function ( $url ) {
				return $url . '&_wpnonce=n';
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
							'TX' => 'Texas',
						);
					}
				},
			)
		);
	}

	/**
	 * A verdict like /v1/nexus/evaluate returns.
	 *
	 * @param string     $state   Code.
	 * @param string     $status  Verdict.
	 * @param float|null $percent Percent.
	 * @param string     $period  Rule period.
	 * @param string     $reason  Reason.
	 * @return array
	 */
	private function verdict( $state, $status, $percent, $period = 'current_or_prior_calendar_year', $reason = null ) {
		return array(
			'state'        => $state,
			'status'       => $status,
			'reason'       => $reason,
			'percent'      => $percent,
			'sales'        => null === $percent ? null : array(
				'measured'  => $percent * 1000,
				'threshold' => 100000,
				'percent'   => $percent,
			),
			'transactions' => null,
			'notify'       => true,
			'window'       => array(
				'from' => '2026-01-01',
				'to'   => '2026-12-31',
			),
			'local_only'   => false,
			'rule'         => null === $percent ? null : array(
				'period'         => $period,
				'effective_from' => '2019-07-01',
				'source'         => array(
					'url'        => 'https://tax.illinois.gov/research/remote-sellers.html',
					'quote'      => '...',
					'fetched_at' => '2026-12-01T00:00:00Z',
				),
			),
		);
	}

	private function status( array $states, array $overrides = array() ) {
		return array_merge(
			array(
				'calculation'       => array(
					'state'       => 'ok',
					'upgrade_url' => null,
				),
				'collecting_states' => array( 'CA' ),
				'nexus'             => array(
					'as_of'     => '2026-12-12',
					'data_from' => '2024-12-14',
					'states'    => $states,
				),
				'filing_url'        => 'https://asizor.com/filing',
				'filing_disclosure' => 'Asizor may earn a referral fee if you buy filing help through this link.',
				'disclaimer'        => 'Informational only; verify with your tax professional',
				'stale'             => false,
				'fetched_at'        => 1765530000,
			),
			$overrides
		);
	}

	private function render( $status ) {
		ob_start();
		Asizor_Dashboard_Widget::render_status( $status );
		return html_entity_decode( ob_get_clean(), ENT_QUOTES );
	}

	public function test_nothing_close_is_one_quiet_line_with_an_open_asizor_link() {
		$html = $this->render( $this->status( array( $this->verdict( 'CA', 'below', 19.0 ) ) ) );
		$this->assertStringContainsString( 'Tax: nothing needs you. Asizor is calculating at checkout.', $html );
		$this->assertStringContainsString( 'Open Asizor', $html );
		$this->assertStringContainsString( 'href="https://app.asizor.com/"', $html );
		$this->assertStringNotContainsString( '<progress', $html );
		$this->assertStringNotContainsString( 'Informational only', $html );
	}

	public function test_open_asizor_links_to_the_store_view_when_the_status_names_the_org() {
		$status = $this->status( array( $this->verdict( 'CA', 'below', 19.0 ) ), array( 'organization' => array( 'id' => 'org_Ab3-x' ) ) );
		$this->assertStringContainsString( 'href="https://app.asizor.com/orgs/org_Ab3-x/store"', $this->render( $status ) );

		$odd = $this->status( array(), array( 'organization' => array( 'id' => '../x?y' ) ) );
		$this->assertStringContainsString( 'href="https://app.asizor.com/"', $this->render( $odd ) );
	}

	public function test_quiet_line_does_not_claim_calculation_when_the_api_says_it_stopped() {
		$status = $this->status( array(), array( 'calculation' => array( 'state' => 'quota_reached' ) ) );
		$html   = $this->render( $status );
		$this->assertStringContainsString( 'Tax: nothing needs you.', $html );
		$this->assertStringNotContainsString( 'Asizor is calculating at checkout', $html );
	}

	public function test_approaching_state_gets_a_callout_with_bar_period_source_and_basis_line() {
		$html = $this->render( $this->status( array( $this->verdict( 'FL', 'approaching', 91.0 ) ) ) );
		$this->assertStringContainsString( '▲ Getting close', $html );
		$this->assertStringContainsString( 'Florida', $html );
		$this->assertStringContainsString( '$91,000 of $100,000 in this or last calendar year', $html );
		$this->assertMatchesRegularExpression( '/<progress[^>]*value="91"[^>]*max="100"[^>]*aria-label="Florida: 91% of its threshold"/', $html );
		$this->assertStringContainsString( 'Source: <a href="https://tax.illinois.gov/research/remote-sellers.html"', $html );
		$this->assertStringContainsString( 'tax.illinois.gov</a> (effective July 1, 2019)', $html );
		$this->assertStringContainsString( "Based on orders Asizor recorded or loaded from December 14, 2024. Marketplace sales aren't counted unless you record them.", $html );
		$this->assertStringContainsString( 'Informational only; verify with your tax professional', $html );
		$this->assertStringNotContainsString( 'Need filing help?', $html ); // Only past the threshold.
	}

	public function test_exceeded_state_links_filing_with_the_disclosure_beside_it() {
		$html = $this->render( $this->status( array( $this->verdict( 'IL', 'exceeded', 104.0 ) ) ) );
		$this->assertStringContainsString( '■ Over', $html );
		$this->assertStringContainsString( 'value="100"', $html ); // Bar clamps at full.
		$this->assertStringContainsString( 'Illinois usually expects sellers past this threshold to register. <a href="https://asizor.com/filing"', $html );
		$this->assertMatchesRegularExpression( '/Need filing help\?<\/a> <span class="asizor-disclosure">Asizor may earn a referral fee/', $html );
	}

	public function test_rolling_periods_read_as_the_last_12_months_with_exact_dates_in_a_title() {
		$html = $this->render( $this->status( array( $this->verdict( 'TX', 'approaching', 85.0, 'rolling_12_months' ) ) ) );
		$this->assertStringContainsString( '<span title="2026-01-01 to 2026-12-31">the last 12 months</span>', $html );
		$html = $this->render( $this->status( array( $this->verdict( 'TX', 'approaching', 85.0, 'twelve_months_ending_sept_30' ) ) ) );
		$this->assertStringContainsString( 'the 12 months to September 30', $html );
	}

	public function test_exceeded_states_come_first() {
		$html = $this->render( $this->status( array( $this->verdict( 'FL', 'approaching', 91.0 ), $this->verdict( 'IL', 'exceeded', 104.0 ) ) ) );
		$this->assertLessThan( strpos( $html, 'Florida' ), strpos( $html, 'Illinois' ) );
	}

	public function test_indeterminate_is_listed_only_for_actionable_reasons() {
		$states = array(
			$this->verdict( 'TX', 'indeterminate', null, 'rolling_12_months', 'missing_retail' ),
			$this->verdict( 'CA', 'indeterminate', null, 'rolling_12_months', 'no_machine_readable_source' ),
		);
		$html   = $this->render( $this->status( $states ) );
		$this->assertStringContainsString( "Can't tell yet for: Texas", $html );
		$this->assertStringContainsString( 'retail sales', $html );
		$this->assertStringNotContainsString( 'California', $html );
		$this->assertStringContainsString( 'Informational only', $html );

		$html = $this->render( $this->status( array( $states[1] ) ) );
		$this->assertStringContainsString( 'Tax: nothing needs you.', $html );
	}

	public function test_remote_strings_are_escaped_and_non_https_links_dropped() {
		$v                         = $this->verdict( 'IL', 'exceeded', 104.0 );
		$v['rule']['source']['url'] = 'javascript:alert(1)';
		$status                    = $this->status( array( $v ), array( 'filing_url' => 'http://evil.example' ) );
		ob_start();
		Asizor_Dashboard_Widget::render_status( $status );
		$raw = ob_get_clean();
		$this->assertStringNotContainsString( 'javascript:', $raw );
		$this->assertStringNotContainsString( 'evil.example', $raw );
	}

	public function test_stale_status_explains_calmly_and_still_shows_the_last_verdicts() {
		$html = $this->render( $this->status( array( $this->verdict( 'FL', 'approaching', 91.0 ) ), array( 'stale' => true ) ) );
		$this->assertStringContainsString( "Asizor couldn't be reached just now. This shows the last update, from", $html );
		$this->assertStringContainsString( 'Florida', $html );
	}

	public function test_null_status_is_one_calm_line() {
		$html = $this->render( null );
		$this->assertStringContainsString( "Asizor couldn't be reached just now", $html );
		$this->assertStringContainsString( 'Informational only', $html );
	}

	public function test_registers_only_for_managers_and_hides_after_dismissal_until_the_set_changes() {
		$this->transients['asizor_store_status'] = array( $this->status( array( $this->verdict( 'FL', 'approaching', 91.0 ) ) ), 900 );

		Asizor_Dashboard_Widget::register();
		$this->assertCount( 1, $this->widgets );
		$this->assertSame( 'asizor_dashboard_widget', $this->widgets[0][0] );

		$this->meta['asizor_widget_dismissed'] = Asizor_Dashboard_Widget::attention_hash( Asizor_Store_Status::get() );
		$this->widgets                         = array();
		Asizor_Dashboard_Widget::register();
		$this->assertCount( 0, $this->widgets );

		// A new state needing attention brings it back.
		$this->transients['asizor_store_status'] = array( $this->status( array( $this->verdict( 'FL', 'approaching', 91.0 ), $this->verdict( 'IL', 'exceeded', 104.0 ) ) ), 900 );
		Asizor_Dashboard_Widget::register();
		$this->assertCount( 1, $this->widgets );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->widgets = array();
		Asizor_Dashboard_Widget::register();
		$this->assertCount( 0, $this->widgets );
	}

	public function test_hides_itself_once_nothing_needs_attention_after_a_callout() {
		$this->transients['asizor_store_status'] = array( $this->status( array() ), 900 );
		Asizor_Dashboard_Widget::register();
		$this->assertCount( 1, $this->widgets ); // Quiet line before any callout.

		$this->transients['asizor_store_status'] = array( $this->status( array( $this->verdict( 'FL', 'approaching', 91.0 ) ) ), 900 );
		Asizor_Dashboard_Widget::register();
		$this->transients['asizor_store_status'] = array( $this->status( array() ), 900 );
		$this->widgets                           = array();
		Asizor_Dashboard_Widget::register();
		$this->assertCount( 0, $this->widgets );
	}

	public function test_dismiss_handler_checks_the_nonce_and_capability_and_stores_the_current_hash() {
		$this->transients['asizor_store_status'] = array( $this->status( array( $this->verdict( 'FL', 'approaching', 91.0 ) ) ), 900 );
		$checked                                 = array();
		Functions\when( 'check_ajax_referer' )->alias(
			function ( $action ) use ( &$checked ) {
				$checked[] = $action;
				return 1;
			}
		);
		Functions\when( 'wp_send_json_success' )->justReturn( null );
		Functions\when( 'wp_get_referer' )->justReturn( false ); // An XHR: answers JSON instead of redirecting.

		Asizor_Dashboard_Widget::handle_dismiss();

		$this->assertSame( array( 'asizor_dismiss_widget' ), $checked );
		$this->assertSame( Asizor_Dashboard_Widget::attention_hash( Asizor_Store_Status::get() ), $this->meta['asizor_widget_dismissed'] );
	}
}
