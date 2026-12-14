<?php
/**
 * Cart answer caching: a fresh transient per cart state, a per-request memo and a durable last-good store.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fresh answers live in 6-hour transients. The last-good store backs the outage fallback and is a capped
 * option, never a transient, because transients can be evicted. Only successful responses are cached.
 */
class Asizor_Cache {

	const GROUP          = 'asizor';
	const LAST_GOOD      = 'asizor_last_good';
	const LAST_GOOD_CAP  = 200;
	const FRESH_LIFETIME = 21600; // 6 hours.

	/**
	 * Cache key for a request body, ship-from address and UTC date.
	 *
	 * @param array       $body      Request body.
	 * @param array|null  $ship_from Normalized ship-from; defaults to the settings value.
	 * @param string|null $date      UTC Y-m-d; defaults to today.
	 * @return string
	 */
	public static function key( $body, $ship_from = null, $date = null ) {
		return Asizor_Cart_Request::key( $body, $ship_from, $date );
	}

	/**
	 * The fresh answer for a key, or null. Repeat calls in one request are served from the memo.
	 *
	 * @param string $key Cache key.
	 * @return array|null
	 */
	public static function get_fresh( $key ) {
		$memo = wp_cache_get( $key, self::GROUP );
		if ( is_array( $memo ) ) {
			return $memo;
		}
		$value = get_transient( $key );
		if ( ! is_array( $value ) ) {
			return null;
		}
		wp_cache_set( $key, $value, self::GROUP );
		return $value;
	}

	/**
	 * Stores a successful answer for 6 hours.
	 *
	 * @param string $key      Cache key.
	 * @param array  $response Decoded 200 response.
	 */
	public static function set_fresh( $key, $response ) {
		if ( ! is_array( $response ) ) {
			return; // Errors are never cached.
		}
		set_transient( $key, $response, self::FRESH_LIFETIME );
		wp_cache_set( $key, $response, self::GROUP );
	}

	/**
	 * Keeps the newest good answer per key, capped at 200 entries (oldest evicted).
	 *
	 * @param string $key      Cache key.
	 * @param array  $response Decoded 200 response.
	 */
	public static function remember_good( $key, $response ) {
		if ( ! is_array( $response ) ) {
			return;
		}
		$entries = self::last_good_entries();
		unset( $entries[ $key ] ); // Re-append so insertion order breaks stored_at ties (same second).
		$entries[ $key ] = array(
			'stored_at' => time(),
			'response'  => $response,
		);
		if ( count( $entries ) > self::LAST_GOOD_CAP ) {
			$position = array_flip( array_keys( $entries ) );
			uksort(
				$entries,
				function ( $a, $b ) use ( $entries, $position ) {
					$by_time = (int) $entries[ $a ]['stored_at'] - (int) $entries[ $b ]['stored_at'];
					return 0 !== $by_time ? $by_time : $position[ $a ] - $position[ $b ];
				}
			);
			$entries = array_slice( $entries, -self::LAST_GOOD_CAP, null, true );
		}
		update_option( self::LAST_GOOD, $entries, false );
	}

	/**
	 * The last good answer for a key, or null.
	 *
	 * @param string $key Cache key.
	 * @return array|null
	 */
	public static function last_good( $key ) {
		$entries = self::last_good_entries();
		return isset( $entries[ $key ]['response'] ) && is_array( $entries[ $key ]['response'] ) ? $entries[ $key ]['response'] : null;
	}

	/**
	 * The stored last-good entries.
	 *
	 * @return array
	 */
	private static function last_good_entries() {
		$entries = get_option( self::LAST_GOOD, array() );
		return is_array( $entries ) ? $entries : array();
	}
}
