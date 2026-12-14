<?php
/**
 * Cached GET /v1/store/status: everything the widget and notices show comes from here.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the store status from the API at most every 15 minutes. The plugin computes no nexus or quota itself.
 */
final class Asizor_Store_Status {

	const TRANSIENT = 'asizor_store_status';
	const OPTION    = 'asizor_last_status';
	const BACKOFF   = 300;

	/**
	 * The status array (with 'stale' and 'fetched_at' added), the last good one flagged stale when the API fails,
	 * or null when Asizor never answered.
	 *
	 * @return array|null
	 */
	public static function get() {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && empty( $cached['error'] ) ) {
			return $cached;
		}
		if ( ! is_array( $cached ) ) {
			$status = Asizor_Api_Client::request( 'GET', '/v1/store/status', null, 'admin' );
			if ( is_array( $status ) && ! is_wp_error( $status ) ) {
				$status['stale']      = false;
				$status['fetched_at'] = time();
				set_transient( self::TRANSIENT, $status, 15 * MINUTE_IN_SECONDS );
				update_option(
					self::OPTION,
					array(
						'status'     => $status,
						'fetched_at' => $status['fetched_at'],
					),
					false
				);
				return $status;
			}
			// Remember the failure briefly so every admin page does not wait on an unreachable API.
			set_transient( self::TRANSIENT, array( 'error' => true ), self::BACKOFF );
		}
		$last = get_option( self::OPTION, false );
		if ( ! is_array( $last ) || ! isset( $last['status'] ) || ! is_array( $last['status'] ) ) {
			return null;
		}
		$status               = $last['status'];
		$status['stale']      = true;
		$status['fetched_at'] = isset( $last['fetched_at'] ) ? (int) $last['fetched_at'] : 0;
		return $status;
	}

	/**
	 * A URL from the API, only when it is https (anything else is never rendered as a link).
	 *
	 * @param mixed $url URL from the status.
	 * @return string|null
	 */
	public static function https_url( $url ) {
		return is_string( $url ) && 0 === strpos( $url, 'https://' ) ? $url : null;
	}

	/**
	 * A state's name from its code (WooCommerce's names; the code when WooCommerce has none).
	 *
	 * @param string $code Two-letter code.
	 * @return string
	 */
	public static function state_name( $code ) {
		$names = Asizor_Settings_Section::us_states();
		return isset( $names[ $code ] ) ? $names[ $code ] : (string) $code;
	}

	/**
	 * Forgets the cached status (after settings change), so the next read asks the API.
	 */
	public static function flush() {
		delete_transient( self::TRANSIENT );
	}
}
