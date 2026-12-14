<?php
/**
 * Asizor_OAuth: PKCE, dynamic registration, authorize URL, callback checks and code exchange.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Tests for Asizor_OAuth.
 */
class OAuthTest extends WpTestCase {

	protected function set_up() {
		parent::set_up();
		Functions\when( 'add_query_arg' )->alias(
			function ( $args, $url ) {
				$pairs = array();
				foreach ( $args as $k => $v ) {
					$pairs[] = $k . '=' . $v; // Like WordPress: values are not encoded here.
				}
				return $url . '?' . implode( '&', $pairs );
			}
		);
	}

	private function metadata() {
		return $this->json_response(
			200,
			array(
				'issuer'                 => 'https://mcp.asizor.com',
				'authorization_endpoint' => 'https://app.asizor.com/oauth/authorize',
				'token_endpoint'         => 'https://mcp.asizor.com/oauth/token',
				'registration_endpoint'  => 'https://mcp.asizor.com/oauth/register',
			)
		);
	}

	private function start() {
		$this->responses = array( $this->metadata(), $this->json_response( 201, array( 'client_id' => 'cli_new' ) ) );
		return Asizor_OAuth::start_connect( '' );
	}

	public function test_pkce_challenge_matches_rfc_7636_appendix_b() {
		$this->assertSame(
			'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
			Asizor_OAuth::pkce_challenge( 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' )
		);
	}

	public function test_verifier_is_valid_for_the_server_regex() {
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9\-._~]{43,128}$/', Asizor_OAuth::pkce_verifier() );
	}

	public function test_start_connect_registers_a_public_client_and_builds_the_authorize_url() {
		$url = $this->start();

		$this->assertIsString( $url );
		list( , , $register ) = $this->http[1];
		$doc                  = json_decode( $register['body'], true );
		$this->assertSame( 'none', $doc['token_endpoint_auth_method'] );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $doc['grant_types'] );
		$this->assertSame( array( 'code' ), $doc['response_types'] );
		$this->assertSame( 'Asizor Sales Tax for WooCommerce (shop.example.com)', $doc['client_name'] );
		$callback = 'https://shop.example.com/wp-admin/admin.php?page=wc-settings&tab=tax&section=asizor&asizor_oauth=callback';
		$this->assertSame( array( $callback ), $doc['redirect_uris'] );
		$this->assertSame( 'cli_new', $this->options['asizor_connection']['client_id'] );

		$this->assertStringStartsWith( 'https://app.asizor.com/oauth/authorize?', $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		$pending = $this->transients['asizor_oauth_7'][0];
		$this->assertSame( 600, $this->transients['asizor_oauth_7'][1] );
		$this->assertSame( 'code', $q['response_type'] );
		$this->assertSame( 'cli_new', $q['client_id'] );
		$this->assertSame( $callback, $q['redirect_uri'] );
		$this->assertSame( 'store:calculate store:read store:record', $q['scope'] );
		$this->assertSame( $pending['state'], $q['state'] );
		$this->assertSame( Asizor_OAuth::pkce_challenge( $pending['verifier'] ), $q['code_challenge'] );
		$this->assertSame( 'S256', $q['code_challenge_method'] );
		$this->assertSame( 'https://api.asizor.com/v1', $q['resource'] );
		$this->assertSame( 'shop.example.com', $q['asizor_site'] );
		$this->assertSame( 'production', $q['asizor_env_hint'] );
		$this->assertSame( 'production', $pending['env_hint'] );
	}

	public function test_non_production_environment_defaults_the_hint_to_development() {
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		$url = $this->start();
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		$this->assertSame( 'development', $q['asizor_env_hint'] );
	}

	public function test_reuses_a_registered_client_for_the_same_redirect() {
		$this->connect( array( 'client_id' => 'cli_old' ) ); // Also caches the server metadata.
		$url = Asizor_OAuth::start_connect( 'development' );
		$this->assertSame( array(), $this->http );
		$this->assertStringContainsString( 'client_id=cli_old', $url );
		$this->assertStringContainsString( 'asizor_env_hint=development', $url );
	}

	public function test_http_site_that_is_not_loopback_cannot_connect() {
		$this->home = 'http://shop.example.com';
		$result     = Asizor_OAuth::start_connect( '' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'asizor_https_required', $result->get_error_code() );
		$this->assertSame( array(), $this->http );
	}

	public function test_http_loopback_site_may_connect() {
		$this->home = 'http://localhost:8888';
		$this->assertIsString( $this->start() );
	}

	public function test_state_mismatch_makes_no_http_call() {
		$this->start();
		$this->http = array();
		$result     = Asizor_OAuth::handle_callback(
			array(
				'code'  => 'c',
				'state' => 'wrong',
			)
		);
		$this->assertSame( 'asizor_state_mismatch', $result->get_error_code() );
		$this->assertSame( array(), $this->http );
	}

	public function test_issuer_mismatch_is_refused() {
		$this->start();
		$state      = $this->transients['asizor_oauth_7'][0]['state'];
		$this->http = array();
		$result     = Asizor_OAuth::handle_callback(
			array(
				'code'  => 'c',
				'state' => $state,
				'iss'   => 'https://evil.example',
			)
		);
		$this->assertSame( 'asizor_issuer_mismatch', $result->get_error_code() );
		$this->assertSame( array(), $this->http );
	}

	public function test_successful_exchange_stores_tokens_with_autoload_off() {
		$this->start();
		$pending                               = $this->transients['asizor_oauth_7'][0];
		$this->options['woocommerce_calc_taxes'] = 'no';
		$this->http                            = array();
		$this->responses                       = array(
			$this->json_response(
				200,
				array(
					'access_token'  => 'asz_at_x',
					'refresh_token' => 'asz_rt_x',
					'expires_in'    => 3600,
					'token_type'    => 'Bearer',
				)
			),
		);
		Actions\expectDone( 'asizor_connected' )->once();

		$result = Asizor_OAuth::handle_callback(
			array(
				'code'  => 'the-code',
				'state' => $pending['state'],
				'iss'   => 'https://mcp.asizor.com',
			)
		);

		$this->assertTrue( $result );
		list( $method, $url, $args ) = $this->http[0];
		$this->assertSame( 'POST', $method );
		$this->assertSame( 'https://mcp.asizor.com/oauth/token', $url );
		$this->assertSame( 'authorization_code', $args['body']['grant_type'] );
		$this->assertSame( 'the-code', $args['body']['code'] );
		$this->assertSame( $pending['verifier'], $args['body']['code_verifier'] );
		$this->assertSame( 'cli_new', $args['body']['client_id'] );
		$this->assertSame( 'https://api.asizor.com/v1', $args['body']['resource'] );

		$c = $this->options['asizor_connection'];
		foreach ( array( 'access_token', 'refresh_token', 'expires_at', 'client_id', 'site_host', 'site_id', 'connected_at' ) as $key ) {
			$this->assertArrayHasKey( $key, $c );
		}
		$this->assertSame( 'asz_at_x', $c['access_token'] );
		$this->assertSame( 'shop.example.com', $c['site_host'] );
		$this->assertEqualsWithDelta( time() + 3600, $c['expires_at'], 2 );
		$this->assertFalse( $this->autoload['asizor_connection'] );
		$this->assertSame( 'yes', $this->options['woocommerce_calc_taxes'] );
		$this->assertArrayNotHasKey( 'asizor_oauth_7', $this->transients );
		$this->assertSame( 'connected', Asizor_Connection::state() );
	}

	public function test_callback_needs_the_capability() {
		Functions\when( 'current_user_can' )->justReturn( false );
		$result = Asizor_OAuth::handle_callback( array( 'code' => 'c' ) );
		$this->assertSame( 'asizor_forbidden', $result->get_error_code() );
	}
}
