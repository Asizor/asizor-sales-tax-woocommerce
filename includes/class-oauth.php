<?php
/**
 * Connect flow: OAuth 2.1 authorization code with PKCE (S256) and dynamic client registration.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers a public client, sends the merchant to Asizor to approve, and exchanges the code.
 */
final class Asizor_OAuth {

	const SCOPE = 'store:calculate store:read store:record';

	/**
	 * Authorization server issuer. Filterable for development hosts.
	 *
	 * @return string
	 */
	public static function issuer() {
		return untrailingslashit( (string) apply_filters( 'asizor_sales_tax_issuer', 'https://mcp.asizor.com' ) );
	}

	/**
	 * API base URL (no /v1). Filterable for development hosts.
	 *
	 * @return string
	 */
	public static function api_base() {
		return untrailingslashit( (string) apply_filters( 'asizor_sales_tax_api_base', 'https://api.asizor.com' ) );
	}

	/**
	 * The protected resource the token is issued for.
	 *
	 * @return string
	 */
	public static function resource() {
		return self::api_base() . '/v1';
	}

	/**
	 * Where Asizor sends the merchant back.
	 *
	 * @return string
	 */
	public static function callback_url() {
		return admin_url( 'admin.php?page=wc-settings&tab=tax&section=asizor&asizor_oauth=callback' );
	}

	/**
	 * URL for a Connect button: an admin-post action guarded by a nonce and the capability.
	 *
	 * @param string $env_hint 'development' to suggest Development on the consent screen, '' for the default.
	 * @return string
	 */
	public static function connect_url( $env_hint = '' ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=asizor_connect&env=' . rawurlencode( $env_hint ) ), 'asizor_connect' );
	}

	/**
	 * Authorization server metadata, cached for a day.
	 *
	 * @return array|WP_Error
	 */
	public static function discover() {
		$cached = get_transient( 'asizor_oauth_metadata' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$response = wp_remote_get(
			self::issuer() . '/.well-known/oauth-authorization-server',
			array(
				'timeout'     => 10,
				'redirection' => 0,
			)
		);
		$doc      = self::decode( $response, 200 );
		if ( ! is_array( $doc ) || ! isset( $doc['issuer'], $doc['authorization_endpoint'], $doc['token_endpoint'], $doc['registration_endpoint'] )
			|| untrailingslashit( $doc['issuer'] ) !== self::issuer() ) {
			return new WP_Error( 'asizor_discovery_failed', __( 'Asizor could not be reached. Try again in a minute.', 'asizor-sales-tax' ) );
		}
		set_transient( 'asizor_oauth_metadata', $doc, DAY_IN_SECONDS );
		return $doc;
	}

	/**
	 * Registers this site as a public client (RFC 7591), or reuses the client registered for the same redirect.
	 *
	 * @param array $metadata Server metadata.
	 * @return string|WP_Error Client id.
	 */
	public static function register_client( array $metadata ) {
		$connection = Asizor_Connection::get();
		$redirect   = self::callback_url();
		if ( ! empty( $connection['client_id'] ) && isset( $connection['redirect_uri'] ) && $redirect === $connection['redirect_uri'] ) {
			return $connection['client_id'];
		}
		$response = wp_remote_post(
			$metadata['registration_endpoint'],
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode(
					array(
						'client_name'                => 'Asizor Sales Tax for WooCommerce (' . Asizor_Site_Guard::current_host() . ')',
						'redirect_uris'              => array( $redirect ),
						'grant_types'                => array( 'authorization_code', 'refresh_token' ),
						'response_types'             => array( 'code' ),
						'token_endpoint_auth_method' => 'none',
					)
				),
			)
		);
		$doc      = self::decode( $response, 201 );
		if ( ! is_array( $doc ) || empty( $doc['client_id'] ) ) {
			return new WP_Error( 'asizor_registration_failed', __( 'Asizor could not register this site. Try again in a minute.', 'asizor-sales-tax' ) );
		}
		Asizor_Connection::save(
			array(
				'client_id'    => (string) $doc['client_id'],
				'redirect_uri' => $redirect,
			)
		);
		return (string) $doc['client_id'];
	}

	/**
	 * A PKCE code verifier (43 base64url characters).
	 *
	 * @return string
	 */
	public static function pkce_verifier() {
		return self::base64url( random_bytes( 32 ) );
	}

	/**
	 * The S256 challenge for a verifier.
	 *
	 * @param string $verifier Verifier.
	 * @return string
	 */
	public static function pkce_challenge( $verifier ) {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Starts connecting: returns the authorize URL to send the merchant to.
	 *
	 * @param string $env_hint 'development' or 'production'; '' derives it from the WordPress environment type.
	 * @return string|WP_Error
	 */
	public static function start_connect( $env_hint = '' ) {
		if ( ! self::redirect_allowed( self::callback_url() ) ) {
			return new WP_Error(
				'asizor_https_required',
				__( 'Asizor needs your site to use https before it can connect, because the sign-in sends you back to this site. Turn on https for your site, then connect again.', 'asizor-sales-tax' )
			);
		}
		if ( 'development' !== $env_hint && 'production' !== $env_hint ) {
			$env_hint = 'production' === wp_get_environment_type() ? 'production' : 'development';
		}
		$metadata = self::discover();
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}
		$client_id = self::register_client( $metadata );
		if ( is_wp_error( $client_id ) ) {
			return $client_id;
		}
		$state    = self::pkce_verifier();
		$verifier = self::pkce_verifier();
		set_transient(
			self::pending_key(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
				'env_hint' => $env_hint,
			),
			10 * MINUTE_IN_SECONDS
		);
		return add_query_arg(
			array_map(
				'rawurlencode',
				array(
					'response_type'         => 'code',
					'client_id'             => $client_id,
					'redirect_uri'          => self::callback_url(),
					'scope'                 => self::SCOPE,
					'state'                 => $state,
					'code_challenge'        => self::pkce_challenge( $verifier ),
					'code_challenge_method' => 'S256',
					'resource'              => self::resource(),
					'asizor_site'           => Asizor_Site_Guard::current_host(),
					'asizor_env_hint'       => $env_hint,
				)
			),
			$metadata['authorization_endpoint']
		);
	}

	/**
	 * Handles the redirect back from Asizor. The per-user state transient is the CSRF check.
	 *
	 * @param array $query Query arguments (unslashed).
	 * @return true|WP_Error
	 */
	public static function handle_callback( array $query ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new WP_Error( 'asizor_forbidden', __( 'You need permission to manage WooCommerce to connect Asizor.', 'asizor-sales-tax' ) );
		}
		$pending = get_transient( self::pending_key() );
		delete_transient( self::pending_key() );
		$state = isset( $query['state'] ) ? (string) $query['state'] : '';
		if ( ! is_array( $pending ) || '' === $state || ! hash_equals( (string) $pending['state'], $state ) ) {
			return new WP_Error( 'asizor_state_mismatch', __( 'That connection attempt expired or did not start here. Click Connect again.', 'asizor-sales-tax' ) );
		}
		if ( isset( $query['iss'] ) && untrailingslashit( (string) $query['iss'] ) !== self::issuer() ) {
			return new WP_Error( 'asizor_issuer_mismatch', __( 'That response did not come from Asizor. Click Connect again.', 'asizor-sales-tax' ) );
		}
		if ( isset( $query['error'] ) || empty( $query['code'] ) ) {
			return new WP_Error( 'asizor_denied', __( 'The connection was not approved. Click Connect to try again.', 'asizor-sales-tax' ) );
		}
		return self::exchange_code( (string) $query['code'], $pending );
	}

	/**
	 * Exchanges the authorization code for tokens and stores them.
	 *
	 * @param string $code    Authorization code.
	 * @param array  $pending The stored state, verifier and environment hint.
	 * @return true|WP_Error
	 */
	public static function exchange_code( $code, array $pending ) {
		$metadata = self::discover();
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}
		$connection = Asizor_Connection::get();
		$response   = wp_remote_post(
			$metadata['token_endpoint'],
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'body'        => array(
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'redirect_uri'  => self::callback_url(),
					'client_id'     => isset( $connection['client_id'] ) ? $connection['client_id'] : '',
					'code_verifier' => $pending['verifier'],
					'resource'      => self::resource(),
				),
			)
		);
		$tokens     = self::decode( $response, 200 );
		if ( ! is_array( $tokens ) || empty( $tokens['access_token'] ) || empty( $tokens['refresh_token'] ) ) {
			return new WP_Error( 'asizor_exchange_failed', __( 'Asizor did not finish connecting. Click Connect again.', 'asizor-sales-tax' ) );
		}
		Asizor_Connection::store_tokens( $tokens, isset( $pending['env_hint'] ) ? $pending['env_hint'] : 'production' );
		// The Tax settings tab is hidden until tax calculation is on.
		if ( 'no' === get_option( 'woocommerce_calc_taxes' ) ) {
			update_option( 'woocommerce_calc_taxes', 'yes' );
		}
		do_action( 'asizor_connected' );
		return true;
	}

	/**
	 * Admin-post handler for the Connect button.
	 */
	public static function handle_connect_request() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You need permission to manage WooCommerce to connect Asizor.', 'asizor-sales-tax' ), 403 );
		}
		check_admin_referer( 'asizor_connect' );
		$env = isset( $_GET['env'] ) ? sanitize_key( wp_unslash( $_GET['env'] ) ) : '';
		$url = self::start_connect( $env );
		if ( is_wp_error( $url ) ) {
			wp_die( esc_html( $url->get_error_message() ) );
		}
		// The authorize endpoint is on Asizor's host, so wp_safe_redirect would refuse it.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Runs on admin_init: completes the callback when Asizor redirects back.
	 */
	public static function maybe_handle_callback() {
		// The state parameter, compared with hash_equals against a per-user transient, is the CSRF check here.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['asizor_oauth'] ) || 'callback' !== $_GET['asizor_oauth'] ) {
			return;
		}
		$query = array();
		foreach ( array( 'code', 'state', 'iss', 'error' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$query[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$result = self::handle_callback( $query );
		$flag   = is_wp_error( $result ) ? $result->get_error_code() : 'connected';
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=tax&section=asizor&asizor_result=' . rawurlencode( $flag ) ) );
		exit;
	}

	/**
	 * Whether the server accepts this redirect URI: https, or http on a loopback host.
	 *
	 * @param string $url Redirect URI.
	 * @return bool
	 */
	public static function redirect_allowed( $url ) {
		$parts  = wp_parse_url( $url );
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( trim( $parts['host'], '[]' ) ) : '';
		return 'https' === $scheme || ( 'http' === $scheme && in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) );
	}

	/**
	 * Transient key holding the in-flight connect attempt for the current user.
	 *
	 * @return string
	 */
	private static function pending_key() {
		return 'asizor_oauth_' . get_current_user_id();
	}

	/**
	 * Decodes a JSON body when the status matches.
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @param int            $status   Expected status.
	 * @return array|null
	 */
	private static function decode( $response, $status ) {
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== $status ) {
			return null;
		}
		$doc = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $doc ) ? $doc : null;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE encoding.
	}
}
