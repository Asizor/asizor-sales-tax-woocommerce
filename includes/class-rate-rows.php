<?php
/**
 * Persistent WooCommerce tax rate rows for Asizor jurisdictions.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns rows in {prefix}woocommerce_tax_rates under the tax class slug `asizor-sales-tax`.
 *
 * Order tax items and refunds are keyed by rate_id, so every jurisdiction label + rate the API returns
 * gets a real row. The class slug is deliberately NOT registered in wc_tax_rate_classes: an unregistered
 * class never appears in the Tax settings sections or the product tax-class dropdown, and no product can
 * carry it, so WooCommerce's own rate matching never applies these rows. WC_Tax::_insert_tax_rate()
 * blanks any unregistered class (which would turn the row into a Standard rate applied to every
 * product), so rows are written with $wpdb directly and the WooCommerce tax cache is invalidated here.
 */
class Asizor_Rate_Rows {

	const CLASS_SLUG  = 'asizor-sales-tax';
	const CACHE_GROUP = 'asizor';

	/**
	 * The tax class slug the rows live under.
	 *
	 * @return string
	 */
	public static function class_slug() {
		return self::CLASS_SLUG;
	}

	/**
	 * Returns the rate_id for (US, state, label, rate), creating the row when missing.
	 *
	 * A rate change creates a new row; the old row stays for the orders that reference it.
	 *
	 * @param string $state        Two-letter state code.
	 * @param string $label        Jurisdiction name as returned by the API, e.g. "Denver City".
	 * @param string $rate_percent Rate in percent, e.g. "4.81".
	 * @param int    $priority     WooCommerce priority (one row per priority applies per order line).
	 * @return int
	 */
	public static function ensure_row( $state, $label, $rate_percent, $priority ) {
		global $wpdb;

		$state     = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) $state ), 0, 2 ) );
		$label     = substr( trim( wp_strip_all_tags( (string) $label ) ), 0, 200 );
		$rate      = number_format( (float) $rate_percent, 4, '.', '' );
		$priority  = absint( $priority );
		$cache_key = 'rate_row:' . md5( $state . '|' . $label . '|' . $rate );

		$found = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $found ) {
			return (int) $found;
		}

		$table = $wpdb->prefix . 'woocommerce_tax_rates';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- memoised above; WooCommerce has no lookup API for this key.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT tax_rate_id, tax_rate_priority FROM {$table} WHERE tax_rate_country = 'US' AND tax_rate_state = %s AND tax_rate_name = %s AND tax_rate = %s AND tax_rate_class = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				$state,
				$label,
				$rate,
				self::CLASS_SLUG
			)
		);

		if ( $row ) {
			$rate_id = (int) $row->tax_rate_id;
			if ( (int) $row->tax_rate_priority !== $priority ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see class docblock.
				$wpdb->update( $table, array( 'tax_rate_priority' => $priority ), array( 'tax_rate_id' => $rate_id ) );
				self::invalidate();
			}
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see class docblock.
			$wpdb->insert(
				$table,
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => $state,
					'tax_rate'          => $rate,
					'tax_rate_name'     => $label,
					'tax_rate_priority' => $priority,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 0,
					'tax_rate_class'    => self::CLASS_SLUG,
				)
			);
			$rate_id = (int) $wpdb->insert_id;
			self::invalidate();
		}

		wp_cache_set( $cache_key, $rate_id, self::CACHE_GROUP );
		return $rate_id;
	}

	/**
	 * Deletes every row this plugin owns (uninstall). Returns the number of rows deleted.
	 *
	 * @return int
	 */
	public static function delete_all() {
		global $wpdb;

		$rates     = $wpdb->prefix . 'woocommerce_tax_rates';
		$locations = $wpdb->prefix . 'woocommerce_tax_rate_locations';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$locations} WHERE tax_rate_id IN (SELECT tax_rate_id FROM {$rates} WHERE tax_rate_class = %s)", self::CLASS_SLUG ) );
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$rates} WHERE tax_rate_class = %s", self::CLASS_SLUG ) );
		// phpcs:enable
		self::invalidate();
		// A persistent object cache would otherwise hand out ids of the rows just deleted.
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( self::CACHE_GROUP );
		}
		return $deleted;
	}

	/**
	 * Invalidates WooCommerce's tax cache group (absent during uninstall when WooCommerce is inactive).
	 */
	private static function invalidate() {
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		}
	}
}
