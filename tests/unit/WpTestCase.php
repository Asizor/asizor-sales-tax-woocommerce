<?php
/**
 * Shared base for unit tests: in-memory options and transients, and a recorded HTTP stub.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Base test case with fake WordPress storage and HTTP.
 */
abstract class WpTestCase extends TestCase {

	/**
	 * Options by name.
	 *
	 * @var array
	 */
	public $options = array();

	/**
	 * Autoload flag passed on the last add_option/update_option, by name.
	 *
	 * @var array
	 */
	public $autoload = array();

	/**
	 * Transients by name.
	 *
	 * @var array
	 */
	public $transients = array();

	/**
	 * HTTP calls made, as [method, url, args].
	 *
	 * @var array
	 */
	public $http = array();

	/**
	 * Queued HTTP responses (array or WP_Error), consumed in order.
	 *
	 * @var array
	 */
	public $responses = array();

	/**
	 * Action Scheduler calls, as [function, hook, args].
	 *
	 * @var array
	 */
	public $scheduled = array();

	/**
	 * Home URL returned by home_url().
	 *
	 * @var string
	 */
	public $home = 'https://shop.example.com';

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		$this->options    = array();
		$this->autoload   = array();
		$this->transients = array();
		$this->http       = array();
		$this->responses  = array();
		$this->scheduled  = array();

		defined( 'ASIZOR_ST_VERSION' ) || define( 'ASIZOR_ST_VERSION', '0.1.0' );
		defined( 'ASIZOR_ST_DIR' ) || define( 'ASIZOR_ST_DIR', dirname( __DIR__, 2 ) . '/' );
		defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
		spl_autoload_register( array( 'Asizor_Plugin', 'autoload' ) );

		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback;
			}
		);
		Functions\when( 'add_option' )->alias(
			function ( $name, $value = '', $deprecated = '', $autoload = null ) {
				if ( array_key_exists( $name, $this->options ) ) {
					return false;
				}
				$this->options[ $name ]  = $value;
				$this->autoload[ $name ] = $autoload;
				return true;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				$this->options[ $name ]  = $value;
				$this->autoload[ $name ] = $autoload;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return isset( $this->transients[ $name ] ) ? $this->transients[ $name ][0] : false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value, $ttl = 0 ) {
				$this->transients[ $name ] = array( $value, $ttl );
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				return true;
			}
		);
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'home_url' )->alias(
			function () {
				return $this->home;
			}
		);
		Functions\when( 'admin_url' )->alias(
			function ( $path = '' ) {
				return $this->home . '/wp-admin/' . $path;
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'untrailingslashit' )->alias(
			function ( $s ) {
				return rtrim( $s, '/\\' );
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->alias(
			function ( $thing ) {
				return $thing instanceof WP_Error;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_generate_uuid4' )->justReturn( '11111111-2222-4333-8444-555555555555' );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			function ( $r ) {
				return is_array( $r ) ? $r['response']['code'] : '';
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			function ( $r ) {
				return is_array( $r ) ? $r['body'] : '';
			}
		);
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			function ( $r, $name ) {
				return is_array( $r ) && isset( $r['headers'][ $name ] ) ? $r['headers'][ $name ] : '';
			}
		);
		$record = function ( $method ) {
			return function ( $url, $args = array() ) use ( $method ) {
				$method       = isset( $args['method'] ) ? $args['method'] : $method;
				$this->http[] = array( $method, $url, $args );
				if ( empty( $this->responses ) ) {
					return new WP_Error( 'http_request_failed', 'no stubbed response' );
				}
				return array_shift( $this->responses );
			};
		};
		Functions\when( 'wp_remote_get' )->alias( $record( 'GET' ) );
		Functions\when( 'wp_remote_post' )->alias( $record( 'POST' ) );
		Functions\when( 'wp_remote_request' )->alias( $record( 'GET' ) );
		foreach ( array( 'as_enqueue_async_action', 'as_schedule_recurring_action', 'as_unschedule_all_actions' ) as $fn ) {
			Functions\when( $fn )->alias(
				function ( $hook, ...$rest ) use ( $fn ) {
					$this->scheduled[] = array( $fn, $hook, $rest );
					return 1;
				}
			);
		}
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
	}

	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}

	/**
	 * A JSON HTTP response.
	 *
	 * @param int   $code    Status.
	 * @param mixed $body    Body (encoded unless a string).
	 * @param array $headers Headers.
	 * @return array
	 */
	protected function json_response( $code, $body, $headers = array() ) {
		return array(
			'response' => array( 'code' => $code ),
			'headers'  => $headers,
			'body'     => is_string( $body ) ? $body : json_encode( $body ),
		);
	}

	/**
	 * Stores a connected Production connection.
	 *
	 * @param array $overrides Fields to override.
	 */
	protected function connect( $overrides = array() ) {
		$this->transients['asizor_oauth_metadata'] = array(
			array(
				'issuer'                 => 'https://mcp.asizor.com',
				'authorization_endpoint' => 'https://app.asizor.com/oauth/authorize',
				'token_endpoint'         => 'https://mcp.asizor.com/oauth/token',
				'registration_endpoint'  => 'https://mcp.asizor.com/oauth/register',
			),
			86400,
		);
		$this->options['asizor_connection'] = array_merge(
			array(
				'client_id'     => 'cli_1',
				'redirect_uri'  => $this->home . '/wp-admin/admin.php?page=wc-settings&tab=tax&section=asizor&asizor_oauth=callback',
				'access_token'  => 'asz_at_current',
				'refresh_token' => 'asz_rt_current',
				'expires_at'    => time() + 3000,
				'environment'   => 'production',
				'site_host'     => 'shop.example.com',
				'site_id'       => 'site-1',
				'connected_at'  => time() - 100,
			),
			$overrides
		);
	}
}
