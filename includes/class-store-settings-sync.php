<?php
/**
 * Sends the store's collecting states and ship-from address to Asizor.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's copy of collecting states and ship-from lives in asizor_settings; Asizor keeps the store's
 * nexus_states from PUT /v1/store/settings. A failed push keeps the local save and retries in 5 minutes.
 */
final class Asizor_Store_Settings_Sync {

	const HOOK        = 'asizor_sync_settings';
	const ERROR       = 'asizor_sync_error';
	const RETRY_DELAY = 300;

	/**
	 * Errors worth retrying: the request may succeed later without anyone changing anything.
	 */
	const RETRYABLE = array( 'asizor_timeout', 'asizor_network', 'asizor_server', 'asizor_rate_limited', 'asizor_unauthorized', 'asizor_no_time' );

	/**
	 * The store's base address from WooCommerce > Settings > General.
	 *
	 * @return array{line1: string, line2: string, city: string, state: string, postal_code: string, country: string}
	 */
	public static function base_address() {
		$parts = explode( ':', (string) get_option( 'woocommerce_default_country', '' ) );
		return array(
			'line1'       => (string) get_option( 'woocommerce_store_address', '' ),
			'line2'       => (string) get_option( 'woocommerce_store_address_2', '' ),
			'city'        => (string) get_option( 'woocommerce_store_city', '' ),
			'state'       => isset( $parts[1] ) ? strtoupper( $parts[1] ) : '',
			'postal_code' => (string) get_option( 'woocommerce_store_postcode', '' ),
			'country'     => strtoupper( $parts[0] ),
		);
	}

	/**
	 * Collecting states and ship-from as saved, defaulting to the store's base state and address.
	 *
	 * @return array{collecting_states: string[], ship_from: array}
	 */
	public static function current() {
		$settings = Asizor_Category_Map::settings();
		$base     = self::base_address();
		if ( isset( $settings['collecting_states'] ) && is_array( $settings['collecting_states'] ) ) {
			$states = array_values( $settings['collecting_states'] );
		} else {
			$states = 'US' === $base['country'] && in_array( $base['state'], explode( ' ', Asizor_Cart_Request::US_STATES ), true ) ? array( $base['state'] ) : array();
		}
		return array(
			'collecting_states' => $states,
			'ship_from'         => isset( $settings['ship_from'] ) && is_array( $settings['ship_from'] ) ? $settings['ship_from'] : $base,
		);
	}

	/**
	 * Sends the current values. On a retryable failure, schedules one retry in 5 minutes.
	 *
	 * @return array|WP_Error
	 */
	public static function push() {
		$current = self::current();
		$result  = Asizor_Api_Client::request(
			'PUT',
			'/v1/store/settings',
			array(
				'collecting_states' => $current['collecting_states'],
				'ship_from'         => Asizor_Cart_Request::normalize_address( $current['ship_from'] ),
			),
			'admin'
		);
		if ( ! is_wp_error( $result ) ) {
			delete_option( self::ERROR );
			Asizor_Store_Status::flush(); // Collecting states changed: the status (and its notices) must reread them.
			return $result;
		}
		update_option( self::ERROR, $result->get_error_code(), false );
		if ( in_array( $result->get_error_code(), self::RETRYABLE, true ) && function_exists( 'as_schedule_single_action' )
			&& ! as_has_scheduled_action( self::HOOK, null, 'asizor' ) ) {
			as_schedule_single_action( time() + self::RETRY_DELAY, self::HOOK, array(), 'asizor' );
		}
		return $result;
	}

	/**
	 * After connecting: saves the defaults (base state, base address) when unset and pushes them, so the store's
	 * nexus_states start at its home state.
	 */
	public static function on_connected() {
		$settings = Asizor_Category_Map::settings();
		if ( ! isset( $settings['collecting_states'], $settings['ship_from'] ) ) {
			self::save_settings( array_merge( self::current(), $settings ) );
		}
		self::push();
	}

	/**
	 * Action Scheduler callback for the retry.
	 */
	public static function retry() {
		self::push();
	}

	/**
	 * Writes asizor_settings, never autoloaded.
	 *
	 * @param array $settings Settings.
	 */
	public static function save_settings( array $settings ) {
		if ( false === get_option( 'asizor_settings', false ) ) {
			add_option( 'asizor_settings', $settings, '', 'no' );
			return;
		}
		update_option( 'asizor_settings', $settings, false );
	}
}
