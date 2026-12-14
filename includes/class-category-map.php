<?php
/**
 * Maps WooCommerce products to Asizor tax category codes.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Category precedence: product override meta, then the first mapped product category, then the tax-class map,
 * then none (the API treats an omitted category as general merchandise).
 */
class Asizor_Category_Map {

	const META_KEY      = '_asizor_category';
	const OPTIONS_CACHE = 'asizor_category_options';

	/**
	 * Category code for a product, or null for general merchandise.
	 *
	 * @param WC_Product $product Product (a variation falls back to its parent's override and categories).
	 * @return string|null
	 */
	public static function for_product( $product ) {
		$parent_id = method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : 0;

		$override = self::clean( $product->get_meta( self::META_KEY, true ) );
		if ( null === $override && $parent_id > 0 ) {
			$parent   = wc_get_product( $parent_id );
			$override = $parent ? self::clean( $parent->get_meta( self::META_KEY, true ) ) : null;
		}
		if ( null !== $override ) {
			return $override;
		}

		$settings = self::settings();

		$cat_map = isset( $settings['product_cat_map'] ) && is_array( $settings['product_cat_map'] ) ? $settings['product_cat_map'] : array();
		if ( $cat_map ) {
			$term_ids = wc_get_product_term_ids( $parent_id > 0 ? $parent_id : $product->get_id(), 'product_cat' );
			$term_ids = array_map( 'intval', (array) $term_ids );
			sort( $term_ids ); // Stable "first" regardless of assignment order.
			foreach ( $term_ids as $term_id ) {
				$code = isset( $cat_map[ $term_id ] ) ? self::clean( $cat_map[ $term_id ] ) : null;
				if ( null !== $code ) {
					return $code;
				}
			}
		}

		$class_map = isset( $settings['class_map'] ) && is_array( $settings['class_map'] ) ? $settings['class_map'] : array();
		$class     = (string) $product->get_tax_class();
		$class     = '' === $class ? 'standard' : $class;
		return isset( $class_map[ $class ] ) ? self::clean( $class_map[ $class ] ) : null;
	}

	/**
	 * The API's category list (id => name) for the settings screen, cached for a day.
	 *
	 * @param callable|null $fetch Request function with Asizor_Api_Client::request's signature (injectable for tests).
	 * @return array<string,string>|WP_Error
	 */
	public static function options( $fetch = null ) {
		$cached = get_transient( self::OPTIONS_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$fetch   = $fetch ? $fetch : array( 'Asizor_Api_Client', 'request' );
		$options = array();
		$after   = null;
		do {
			$path = '/v1/tax/categories?limit=100' . ( null === $after ? '' : '&starting_after=' . rawurlencode( $after ) );
			$page = call_user_func( $fetch, 'GET', $path, null, 'admin' );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			if ( ! is_array( $page ) || ! isset( $page['data'] ) || ! is_array( $page['data'] ) ) {
				return new WP_Error( 'asizor_invalid_response', 'Unexpected category list.' );
			}
			foreach ( $page['data'] as $category ) {
				if ( isset( $category['id'] ) ) {
					$options[ (string) $category['id'] ] = isset( $category['name'] ) ? (string) $category['name'] : (string) $category['id'];
					$after                               = (string) $category['id'];
				}
			}
		} while ( ! empty( $page['has_more'] ) && $page['data'] );

		set_transient( self::OPTIONS_CACHE, $options, DAY_IN_SECONDS );
		return $options;
	}

	/**
	 * The plugin settings option.
	 *
	 * @return array
	 */
	public static function settings() {
		$settings = get_option( 'asizor_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * A non-empty trimmed code, or null.
	 *
	 * @param mixed $code Raw value.
	 * @return string|null
	 */
	private static function clean( $code ) {
		$code = is_scalar( $code ) ? trim( (string) $code ) : '';
		return '' === $code ? null : $code;
	}
}
