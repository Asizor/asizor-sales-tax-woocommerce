<?php
/**
 * The one path from the plugin to the Asizor API.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends API requests with fixed per-context timeouts, no retries, and a fixed error taxonomy.
 *
 * Error codes (WP_Error code, data = status, code, retry_after, and message and upgrade_url when the API sent them):
 * asizor_site_mismatch, asizor_not_connected, asizor_no_time, asizor_timeout, asizor_network,
 * asizor_blocked, asizor_unauthorized, asizor_forbidden, asizor_monthly_quota_exceeded,
 * asizor_fair_use_exceeded, asizor_spend_cap_reached, asizor_rate_limited, asizor_client_error, asizor_server,
 * asizor_invalid_response.
 *
 * Money in request bodies is always a decimal string, never a float.
 */
final class Asizor_Api_Client {

	/**
	 * Checkout calculation never waits longer than this many seconds.
	 */
	const CALC_TIMEOUT_CEILING = 2;

	/**
	 * Timeout in seconds for a context: calculate (checkout), record (background) or admin.
	 * ASIZOR_ST_CALC_TIMEOUT may lower the calculation timeout, never raise it.
	 *
	 * @param string $context Context.
	 * @return float
	 */
	public static function timeout( $context ) {
		if ( 'calculate' === $context ) {
			$wanted = defined( 'ASIZOR_ST_CALC_TIMEOUT' ) ? (float) ASIZOR_ST_CALC_TIMEOUT : self::CALC_TIMEOUT_CEILING;
			return (float) max( 0.5, min( self::CALC_TIMEOUT_CEILING, $wanted ) );
		}
		return 'record' === $context ? 15.0 : 10.0;
	}

	/**
	 * Calls the API as the connected store.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path starting with /v1.
	 * @param array|null $body    JSON body.
	 * @param string     $context calculate, record or admin.
	 * @return array|WP_Error Decoded body or an error from the taxonomy.
	 */
	public static function request( $method, $path, $body = null, $context = 'admin' ) {
		if ( ! Asizor_Site_Guard::allows( Asizor_Connection::environment() ) ) {
			return self::error( 'asizor_site_mismatch', __( "This site's address doesn't match the connected store.", 'asizor-sales-tax' ) );
		}
		if ( self::seconds_left() < 1 ) {
			return self::error( 'asizor_no_time', __( 'Not enough request time left to call Asizor.', 'asizor-sales-tax' ) );
		}
		$token = Asizor_Connection::access_token( 'calculate' !== $context );
		if ( null === $token ) {
			return self::error( 'asizor_not_connected', __( 'The store is not connected to Asizor.', 'asizor-sales-tax' ) );
		}
		return self::send(
			$method,
			Asizor_OAuth::api_base() . $path,
			$body,
			self::timeout( $context ),
			array(
				'Authorization' => 'Bearer ' . $token,
				'X-Asizor-Site' => Asizor_Site_Guard::current_host(),
			)
		);
	}

	/**
	 * Sends one request through the WordPress HTTP API and classifies the result. No retry.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $url     Full URL.
	 * @param array|null $body    JSON body.
	 * @param float      $timeout Seconds.
	 * @param array      $headers Extra headers (auth).
	 * @return array|WP_Error
	 */
	public static function send( $method, $url, $body, $timeout, array $headers ) {
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout, // Calculate context: clamped to <= 2 s by timeout().
			'redirection' => 0,
			'blocking'    => true,
			'user-agent'  => 'AsizorSalesTax/' . ASIZOR_ST_VERSION,
			'headers'     => array_merge(
				array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		return self::classify( wp_remote_request( $url, $args ) );
	}

	/**
	 * Maps a WordPress HTTP result onto the taxonomy.
	 *
	 * @param array|WP_Error $response HTTP result.
	 * @return array|WP_Error
	 */
	private static function classify( $response ) {
		if ( is_wp_error( $response ) ) {
			if ( 'http_request_not_executed' === $response->get_error_code() ) {
				return self::error( 'asizor_blocked', __( 'This site blocks outgoing requests to Asizor (WP_HTTP_BLOCK_EXTERNAL). Allow api.asizor.com in WP_ACCESSIBLE_HOSTS.', 'asizor-sales-tax' ) );
			}
			if ( false !== stripos( $response->get_error_message(), 'timed out' ) ) {
				return self::error( 'asizor_timeout', __( 'Asizor did not answer in time.', 'asizor-sales-tax' ) );
			}
			return self::error( 'asizor_network', __( 'Asizor could not be reached.', 'asizor-sales-tax' ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$doc    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$code   = is_array( $doc ) && isset( $doc['error']['code'] ) && is_string( $doc['error']['code'] ) ? $doc['error']['code'] : '';
		$retry  = wp_remote_retrieve_header( $response, 'retry-after' );
		$data   = array(
			'status'      => $status,
			'code'        => $code,
			'retry_after' => is_numeric( $retry ) ? (int) $retry : null,
		);
		// The API's own message, for order notes on a refused record (shown after sanitize_text_field).
		if ( is_array( $doc ) && isset( $doc['error']['message'] ) && is_string( $doc['error']['message'] ) ) {
			$data['message'] = substr( $doc['error']['message'], 0, 300 );
		}
		// Quota, spend-cap and fair-use refusals may carry the account's upgrade link; only https is kept.
		if ( is_array( $doc ) && isset( $doc['error']['upgrade_url'] ) && is_string( $doc['error']['upgrade_url'] ) && 0 === strpos( $doc['error']['upgrade_url'], 'https://' ) ) {
			$data['upgrade_url'] = $doc['error']['upgrade_url'];
		}
		if ( $status >= 200 && $status < 300 ) {
			return is_array( $doc ) ? $doc : self::error( 'asizor_invalid_response', __( 'Asizor sent an unreadable answer.', 'asizor-sales-tax' ), $data );
		}
		if ( 401 === $status ) {
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( 'asizor_refresh_token', array( true ), 'asizor' );
			}
			return self::error( 'asizor_unauthorized', __( 'Asizor did not accept the connection.', 'asizor-sales-tax' ), $data );
		}
		if ( 403 === $status ) {
			return self::error( 'asizor_forbidden', __( 'Asizor refused the request.', 'asizor-sales-tax' ), $data );
		}
		if ( 429 === $status ) {
			$known = in_array( $code, array( 'monthly_quota_exceeded', 'fair_use_exceeded', 'spend_cap_reached', 'rate_limited' ), true );
			return self::error( 'asizor_' . ( $known ? $code : 'rate_limited' ), __( 'Asizor limited the request.', 'asizor-sales-tax' ), $data );
		}
		if ( $status >= 500 ) {
			return self::error( 'asizor_server', __( 'Asizor had a problem answering.', 'asizor-sales-tax' ), $data );
		}
		return self::error( 'asizor_client_error', __( 'Asizor rejected the request.', 'asizor-sales-tax' ), $data );
	}

	/**
	 * Seconds left before PHP's max_execution_time (a large number when unlimited).
	 *
	 * @return float
	 */
	private static function seconds_left() {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 ) {
			return PHP_INT_MAX;
		}
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		return $limit - ( microtime( true ) - $start );
	}

	/**
	 * Builds a taxonomy error.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param array  $data    Status, server code, retry_after.
	 * @return WP_Error
	 */
	private static function error( $code, $message, array $data = array() ) {
		return new WP_Error(
			$code,
			$message,
			array_merge(
				array(
					'status'      => 0,
					'code'        => '',
					'retry_after' => null,
				),
				$data
			)
		);
	}
}
