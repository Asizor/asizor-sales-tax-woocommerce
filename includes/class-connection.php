<?php
/**
 * Connection state and tokens: one non-autoloaded option, single-flight refresh.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores the connection and keeps exactly one token refresh in flight.
 *
 * Refresh tokens rotate and a reused one revokes the whole connection after a short grace, so two
 * requests must never refresh at once: an add_option row is the mutex (add_option is atomic on the
 * option_name unique key). A checkout request never waits for another request's refresh.
 */
final class Asizor_Connection {

	const OPTION = 'asizor_connection';
	const LOCK   = 'asizor_refresh_lock';
	const NOTICE = 'asizor_reconnect_notice';

	/**
	 * Seconds a refresh lock is held before another request may take it over.
	 */
	const LOCK_TTL = 30;

	/**
	 * Refresh when the access token has fewer seconds than this left.
	 */
	const REFRESH_WINDOW = 600;

	/**
	 * The stored connection.
	 *
	 * @return array
	 */
	public static function get() {
		$connection = get_option( self::OPTION, array() );
		return is_array( $connection ) ? $connection : array();
	}

	/**
	 * Writes the connection, never autoloaded.
	 *
	 * @param array $connection Connection fields.
	 */
	public static function save( array $connection ) {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $connection, '', 'no' );
			return;
		}
		update_option( self::OPTION, $connection, false );
	}

	/**
	 * Connection state: connected, disconnected (needs reconnecting), suspended_site_mismatch or not_connected.
	 *
	 * @return string
	 */
	public static function state() {
		$connection = self::get();
		if ( ! empty( $connection['access_token'] ) ) {
			return Asizor_Site_Guard::allows( self::environment() ) ? 'connected' : 'suspended_site_mismatch';
		}
		return get_option( self::NOTICE ) ? 'disconnected' : 'not_connected';
	}

	/**
	 * The connection's environment: production or development.
	 *
	 * @return string
	 */
	public static function environment() {
		$connection = self::get();
		return isset( $connection['environment'] ) && 'development' === $connection['environment'] ? 'development' : 'production';
	}

	/**
	 * Stores tokens from a token response and schedules the hourly refresh.
	 *
	 * @param array  $tokens      Token response.
	 * @param string $environment production or development; the token response's own environment wins when present.
	 */
	public static function store_tokens( array $tokens, $environment ) {
		if ( isset( $tokens['environment'] ) && in_array( $tokens['environment'], array( 'production', 'development' ), true ) ) {
			$environment = $tokens['environment'];
		}
		$connection = self::get();
		$now        = time();
		self::save(
			array_merge(
				$connection,
				array(
					'access_token'  => (string) $tokens['access_token'],
					'refresh_token' => (string) $tokens['refresh_token'],
					'expires_at'    => $now + ( isset( $tokens['expires_in'] ) ? (int) $tokens['expires_in'] : 3600 ),
					'environment'   => 'development' === $environment ? 'development' : 'production',
					'site_host'     => isset( $connection['site_host'] ) ? $connection['site_host'] : Asizor_Site_Guard::current_host(),
					'site_id'       => isset( $connection['site_id'] ) ? $connection['site_id'] : wp_generate_uuid4(),
					'connected_at'  => isset( $connection['connected_at'] ) ? $connection['connected_at'] : $now,
				)
			)
		);
		delete_option( self::NOTICE );
		if ( function_exists( 'as_schedule_recurring_action' ) && ! as_has_scheduled_action( 'asizor_refresh_token' ) ) {
			as_schedule_recurring_action( $now + HOUR_IN_SECONDS, HOUR_IN_SECONDS, 'asizor_refresh_token', array(), 'asizor' );
		}
	}

	/**
	 * A usable access token, or null.
	 *
	 * @param bool $may_block Admin and cron callers may wait briefly for another request's refresh.
	 * @return string|null
	 */
	public static function access_token( $may_block = false ) {
		return self::refresh_if_needed( $may_block );
	}

	/**
	 * Returns a usable token, refreshing when it is due.
	 *
	 * A token that is due but still valid is returned as is from a checkout request (the hourly
	 * action refreshes it off the checkout path). An expired token is refreshed inline by whichever
	 * request takes the lock; the others return null rather than wait.
	 *
	 * @param bool $may_block Whether this caller may wait up to 3 s for another request's refresh.
	 * @param bool $force     Refresh even when the token looks fresh (after a 401).
	 * @return string|null
	 */
	public static function refresh_if_needed( $may_block = false, $force = false ) {
		$connection = self::get();
		if ( empty( $connection['refresh_token'] ) ) {
			return null;
		}
		$valid = self::valid_token( $connection );
		$due   = $force || (int) $connection['expires_at'] - self::REFRESH_WINDOW < time();
		if ( ! $due || ( null !== $valid && ! $may_block ) ) {
			return $valid;
		}
		if ( ! self::take_lock() ) {
			return $may_block ? self::wait_for_refresh( $connection['access_token'] ) : $valid;
		}
		try {
			// Another request may have refreshed between our read and the lock: re-read before using the refresh token.
			wp_cache_delete( self::OPTION, 'options' );
			$fresh = self::get();
			if ( empty( $fresh['refresh_token'] ) ) {
				return null;
			}
			if ( $fresh['refresh_token'] !== $connection['refresh_token'] ) {
				return self::valid_token( $fresh );
			}
			return self::refresh( $fresh, $may_block ? 10 : 2 );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Action Scheduler callback: hourly pre-expiry refresh, or a forced one after a 401.
	 *
	 * @param bool $force Refresh even when the token looks fresh.
	 */
	public static function scheduled_refresh( $force = false ) {
		self::refresh_if_needed( true, (bool) $force );
	}

	/**
	 * Disconnects: revokes server-side when possible, then forgets the tokens and the schedule.
	 */
	public static function disconnect() {
		if ( ! empty( self::get()['access_token'] ) && class_exists( 'Asizor_Api_Client' ) ) {
			Asizor_Api_Client::request( 'DELETE', '/v1/store/connection', null, 'admin' );
		}
		delete_option( self::OPTION );
		delete_option( self::NOTICE );
		delete_option( self::LOCK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'asizor_refresh_token' );
		}
	}

	/**
	 * Site Health section: connection facts only, never tokens.
	 *
	 * @param array $info Site Health sections.
	 * @return array
	 */
	public static function debug_information( $info ) {
		$connection               = self::get();
		$info['asizor-sales-tax'] = array(
			'label'  => __( 'Asizor Sales Tax', 'asizor-sales-tax' ),
			'fields' => array(
				'connected'   => array(
					'label' => __( 'Connected', 'asizor-sales-tax' ),
					'value' => ! empty( $connection['access_token'] ) ? __( 'Yes', 'asizor-sales-tax' ) : __( 'No', 'asizor-sales-tax' ),
				),
				'environment' => array(
					'label' => __( 'Environment', 'asizor-sales-tax' ),
					'value' => self::environment(),
				),
				'store'       => array(
					'label' => __( 'Store', 'asizor-sales-tax' ),
					'value' => isset( $connection['site_host'] ) ? $connection['site_host'] : '',
				),
			),
		);
		return $info;
	}

	/**
	 * Admin notice after the connection was revoked or expired: shown until the merchant reconnects.
	 */
	public static function reconnect_notice() {
		if ( ! get_option( self::NOTICE ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%1$s <a class="button" href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Asizor Sales Tax lost its connection, so checkout is using your WooCommerce tax rates. Reconnect to resume.', 'asizor-sales-tax' ),
			esc_url( Asizor_OAuth::connect_url() ),
			esc_html__( 'Reconnect', 'asizor-sales-tax' )
		);
	}

	/**
	 * Calls the token endpoint with the refresh token.
	 *
	 * @param array $connection Current connection.
	 * @param int   $timeout    Seconds.
	 * @return string|null New access token, or null.
	 */
	private static function refresh( array $connection, $timeout ) {
		$metadata = Asizor_OAuth::discover();
		if ( is_wp_error( $metadata ) ) {
			return self::valid_token( $connection );
		}
		$response = wp_remote_post(
			$metadata['token_endpoint'],
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'body'        => array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $connection['refresh_token'],
					'client_id'     => isset( $connection['client_id'] ) ? $connection['client_id'] : '',
					'resource'      => Asizor_OAuth::resource(),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::valid_token( $connection );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$doc    = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 === $status && is_array( $doc ) && ! empty( $doc['access_token'] ) && ! empty( $doc['refresh_token'] ) ) {
			self::store_tokens( $doc, self::environment() );
			return (string) $doc['access_token'];
		}
		if ( is_array( $doc ) && isset( $doc['error'] ) && 'invalid_grant' === $doc['error'] ) {
			self::mark_disconnected( $connection );
			return null;
		}
		return self::valid_token( $connection );
	}

	/**
	 * The refresh token was revoked or expired: keep the client registration, drop the tokens, flag one notice.
	 *
	 * @param array $connection Current connection.
	 */
	private static function mark_disconnected( array $connection ) {
		$keep = array_intersect_key( $connection, array_flip( array( 'client_id', 'redirect_uri' ) ) );
		self::save( $keep );
		update_option( self::NOTICE, 1, false );
	}

	/**
	 * Takes the refresh mutex; a lock older than its expiry is deleted and taken once.
	 *
	 * @return bool
	 */
	private static function take_lock() {
		if ( add_option( self::LOCK, time() + self::LOCK_TTL, '', 'no' ) ) {
			return true;
		}
		wp_cache_delete( self::LOCK, 'options' );
		if ( (int) get_option( self::LOCK, 0 ) >= time() ) {
			return false;
		}
		delete_option( self::LOCK );
		return add_option( self::LOCK, time() + self::LOCK_TTL, '', 'no' );
	}

	/**
	 * Admin and cron only: polls up to 3 s for another request's refresh to land.
	 *
	 * @param string $old_token The token before the refresh.
	 * @return string|null
	 */
	private static function wait_for_refresh( $old_token ) {
		for ( $i = 0; $i < 12; $i++ ) {
			usleep( 250000 );
			wp_cache_delete( self::OPTION, 'options' );
			$connection = self::get();
			if ( empty( $connection['access_token'] ) || $connection['access_token'] !== $old_token ) {
				break;
			}
		}
		return self::valid_token( self::get() );
	}

	/**
	 * The access token when it has more than 30 s left.
	 *
	 * @param array $connection Connection.
	 * @return string|null
	 */
	private static function valid_token( array $connection ) {
		if ( empty( $connection['access_token'] ) || (int) $connection['expires_at'] - 30 <= time() ) {
			return null;
		}
		return (string) $connection['access_token'];
	}
}
