<?php
/**
 * Asizor_Incident: one notice and one email per incident, kinds, copy, closing on success.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Incident.
 */
class IncidentTest extends CheckoutTestCase {

	protected function set_up() {
		parent::set_up();
		$this->connect();
		Functions\when( 'wp_nonce_url' )->alias(
			function ( $url ) {
				return $url . '&_wpnonce=n';
			}
		);
	}

	private function notice_html() {
		ob_start();
		Asizor_Incident::notice();
		return html_entity_decode( ob_get_clean(), ENT_QUOTES ); // Escaped output, decoded to compare copy.
	}

	public function test_first_open_stores_the_incident_and_sends_one_email() {
		Asizor_Incident::open( 'timeout', 'store_rates' );
		Asizor_Incident::open( 'timeout', 'store_rates' );
		Asizor_Incident::open( 'timeout', 'store_rates' );

		$incident = $this->options['asizor_incident'];
		$this->assertSame( 'timeout', $incident['kind'] );
		$this->assertTrue( $incident['notified'] );
		$this->assertFalse( $incident['dismissed'] );
		$this->assertFalse( $this->autoload['asizor_incident'] ); // Never autoloaded.
		$this->assertCount( 1, $this->mail );
		list( $to, $subject, $body ) = $this->mail[0];
		$this->assertSame( 'owner@shop.example.com', $to );
		$this->assertSame( "Asizor couldn't calculate tax at checkout", $subject );
		$this->assertSame(
			"Since December 12, 9:00 am, checkout has been using your WooCommerce tax rates because Asizor didn't answer in time. Orders are still going through. There's nothing you need to do. This notice clears itself once Asizor answers again.",
			$body
		);
	}

	public function test_a_new_kind_while_open_updates_without_a_second_email() {
		Asizor_Incident::open( 'timeout', 'zero' );
		Asizor_Incident::open( 'quota_reached', 'zero', 'https://app.asizor.com/billing' );

		$this->assertSame( 'quota_reached', $this->options['asizor_incident']['kind'] );
		$this->assertSame( 'https://app.asizor.com/billing', $this->options['asizor_incident']['upgrade_url'] );
		$this->assertCount( 1, $this->mail );
	}

	public function test_a_concurrent_open_that_loses_the_add_option_race_sends_nothing() {
		Functions\when( 'add_option' )->justReturn( false );
		Asizor_Incident::open( 'timeout', 'zero' );
		$this->assertCount( 0, $this->mail );
	}

	public function test_success_closes_it_and_the_next_failure_is_a_new_incident() {
		Asizor_Incident::open( 'timeout', 'zero' );
		Asizor_Incident::resolve_success();
		$this->assertArrayNotHasKey( 'asizor_incident', $this->options );
		$this->assertSame( '', $this->notice_html() );

		Asizor_Incident::open( 'unreachable', 'zero' );
		$this->assertCount( 2, $this->mail );
	}

	public function test_notice_shows_once_per_incident_until_dismissed() {
		Asizor_Incident::open( 'timeout', 'last_good' );
		$html = $this->notice_html();
		$this->assertStringContainsString( "Asizor couldn't calculate tax at checkout", $html );
		$this->assertStringContainsString( 'your last known rates', $html );
		$this->assertStringContainsString( 'action=asizor_dismiss_incident', $html );

		$this->options['asizor_incident']['dismissed'] = true;
		$this->assertSame( '', $this->notice_html() );
	}

	public function test_quota_notice_links_the_upgrade_url_from_the_api() {
		Asizor_Incident::open( 'quota_reached', 'zero', 'https://app.asizor.com/billing?org=1' );
		$html = $this->notice_html();
		$this->assertStringContainsString( "this month's included orders are used up", $html );
		$this->assertStringContainsString( 'Upgrade your plan to resume.', $html );
		$this->assertStringContainsString( 'href="https://app.asizor.com/billing?org=1"', $html );
	}

	public function test_quota_without_upgrade_url_has_no_link_and_non_https_is_dropped() {
		Asizor_Incident::open( 'fair_use_reached', 'zero', 'javascript:alert(1)' );
		$this->assertNull( $this->options['asizor_incident']['upgrade_url'] );
		$html = $this->notice_html();
		$this->assertStringContainsString( 'Review your plan in your Asizor account to resume.', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
	}

	public function test_email_unconfirmed_and_revoked_copy() {
		Asizor_Incident::open( 'email_unconfirmed', 'zero' );
		$this->assertStringContainsString( 'Confirm your email', $this->mail[0][2] );

		Asizor_Incident::resolve_success();
		Functions\when( 'add_query_arg' )->alias(
			function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'wp_create_nonce' )->justReturn( 'n' );
		Asizor_Incident::open( 'revoked', 'zero' );
		$html = $this->notice_html();
		$this->assertStringContainsString( 'Reconnect the store to resume.', $html );
		$this->assertStringContainsString( '>Reconnect</a>', $html );
	}

	public function test_site_mismatch_emails_but_leaves_the_notice_to_the_site_guard() {
		Asizor_Incident::open( 'site_mismatch', 'store_rates' );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( '', $this->notice_html() );
	}

	/**
	 * Error to kind mapping.
	 *
	 * @return array
	 */
	public function kinds() {
		return array(
			array( 'asizor_timeout', array(), 'timeout' ),
			array( 'asizor_no_time', array(), 'timeout' ),
			array( 'asizor_network', array(), 'unreachable' ),
			array( 'asizor_server', array(), 'unreachable' ),
			array( 'asizor_monthly_quota_exceeded', array(), 'quota_reached' ),
			array( 'asizor_fair_use_exceeded', array(), 'fair_use_reached' ),
			array( 'asizor_spend_cap_reached', array(), 'spend_cap_reached' ),
			array( 'asizor_forbidden', array( 'code' => 'email_unconfirmed' ), 'email_unconfirmed' ),
			array( 'asizor_forbidden', array( 'code' => 'other' ), 'rejected' ),
			array( 'asizor_unauthorized', array(), 'revoked' ),
			array( 'asizor_site_mismatch', array(), 'site_mismatch' ),
			array( 'asizor_blocked', array(), 'blocked' ),
			array( 'asizor_rate_limited', array(), 'rate_limited' ),
		);
	}

	/**
	 * @dataProvider kinds
	 *
	 * @param string $code     Error code.
	 * @param array  $data     Error data.
	 * @param string $expected Kind.
	 */
	public function test_kind_for( $code, $data, $expected ) {
		$this->assertSame( $expected, Asizor_Incident::kind_for( new WP_Error( $code, '', $data ) ) );
	}
}
