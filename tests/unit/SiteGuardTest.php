<?php
/**
 * Asizor_Site_Guard: host comparison, environment rule, the mismatch notice and its dismissal.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Functions;

/**
 * Tests for Asizor_Site_Guard.
 */
class SiteGuardTest extends WpTestCase {

	/**
	 * User meta stand-in.
	 *
	 * @var array
	 */
	private $meta = array();

	protected function set_up() {
		parent::set_up();
		$this->meta = array();
		Functions\when( 'get_user_meta' )->alias(
			function ( $user, $key ) {
				return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
			}
		);
		Functions\when( 'wp_nonce_url' )->alias(
			function ( $url ) {
				return $url . '&_wpnonce=n';
			}
		);
	}

	public function test_current_host_is_lowercased_and_keeps_the_port() {
		$this->home = 'https://Shop.Example.com:8443/store';
		$this->assertSame( 'shop.example.com:8443', Asizor_Site_Guard::current_host() );
	}

	public function test_matching_host_allows_production() {
		$this->connect();
		$this->assertTrue( Asizor_Site_Guard::allows( 'production' ) );
		$this->assertFalse( Asizor_Site_Guard::mismatch() );
		$this->assertSame( 'connected', Asizor_Connection::state() );
	}

	public function test_different_host_stops_production() {
		$this->connect();
		$this->home = 'https://copy.example.com';
		$this->assertFalse( Asizor_Site_Guard::allows( 'production' ) );
		$this->assertSame( 'suspended_site_mismatch', Asizor_Connection::state() );
	}

	public function test_development_connection_is_allowed() {
		$this->connect( array( 'environment' => 'development' ) );
		$this->home = 'https://copy.example.com';
		$this->assertTrue( Asizor_Site_Guard::allows( 'development' ) );
		$this->assertSame( 'connected', Asizor_Connection::state() );
	}

	public function test_notice_names_both_hosts_and_offers_development() {
		$this->connect();
		$this->home = 'https://copy.example.com';

		ob_start();
		Asizor_Site_Guard::notice();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'copy.example.com', $html );
		$this->assertStringContainsString( 'shop.example.com', $html );
		$this->assertStringContainsString( 'Connect this copy to Development', $html );
		$this->assertStringContainsString( 'action=asizor_connect&env=development', $html );
		$this->assertStringContainsString( 'action=asizor_dismiss_site_notice', $html );
	}

	public function test_notice_stays_dismissed_for_the_same_incident_only() {
		$this->connect();
		$this->home                                 = 'https://copy.example.com';
		$this->meta['asizor_dismissed_site_notice'] = Asizor_Site_Guard::incident();

		ob_start();
		Asizor_Site_Guard::notice();
		$this->assertSame( '', ob_get_clean() );

		$this->home = 'https://other-copy.example.com';
		ob_start();
		Asizor_Site_Guard::notice();
		$this->assertStringContainsString( 'other-copy.example.com', ob_get_clean() );
	}

	public function test_no_notice_when_hosts_match() {
		$this->connect();
		ob_start();
		Asizor_Site_Guard::notice();
		$this->assertSame( '', ob_get_clean() );
	}
}
