<?php
/**
 * Site address guard: a copied or cloned site must not calculate or record against the live store.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Compares this site's address with the one the connection was made from.
 */
final class Asizor_Site_Guard {

	/**
	 * This site's host, lowercased, with the port when there is one.
	 *
	 * @return string
	 */
	public static function current_host() {
		$parts = wp_parse_url( home_url() );
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		return isset( $parts['port'] ) ? $host . ':' . (int) $parts['port'] : $host;
	}

	/**
	 * Whether this site's address differs from the connected store's.
	 *
	 * @return bool
	 */
	public static function mismatch() {
		$connection = Asizor_Connection::get();
		return ! empty( $connection['site_host'] ) && self::current_host() !== $connection['site_host'];
	}

	/**
	 * Whether calls for this environment may go out. Production stops when the address differs:
	 * a copy of the site must never calculate or record against the live store.
	 *
	 * @param string $environment production or development.
	 * @return bool
	 */
	public static function allows( $environment ) {
		return 'production' !== $environment || ! self::mismatch();
	}

	/**
	 * Identifies one mismatch (this host against the connected host), for per-incident dismissal.
	 *
	 * @return string
	 */
	public static function incident() {
		$connection = Asizor_Connection::get();
		return md5( self::current_host() . '|' . ( isset( $connection['site_host'] ) ? $connection['site_host'] : '' ) );
	}

	/**
	 * Admin notice: what happened and how to resolve it; dismissible per incident.
	 */
	public static function notice() {
		if ( self::allows( Asizor_Connection::environment() ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), 'asizor_dismissed_site_notice', true ) === self::incident() ) {
			return;
		}
		$connection = Asizor_Connection::get();
		printf(
			'<div class="notice notice-warning"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> <a href="%4$s">%5$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: 1: this site's address, 2: the connected store's address. */
					__( 'This site\'s address (%1$s) doesn\'t match the store connected to Asizor (%2$s), so Asizor has paused tax calculation and order recording here to keep your live records clean. If this is a test copy or cloned site, connect it to Development.', 'asizor-sales-tax' ),
					self::current_host(),
					$connection['site_host']
				)
			),
			esc_url( Asizor_OAuth::connect_url( 'development' ) ),
			esc_html__( 'Connect this copy to Development', 'asizor-sales-tax' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=asizor_dismiss_site_notice' ), 'asizor_dismiss_site_notice' ) ),
			esc_html__( 'Dismiss', 'asizor-sales-tax' )
		);
	}

	/**
	 * Admin-post handler: dismisses the notice for the current incident.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You need permission to manage WooCommerce.', 'asizor-sales-tax' ), 403 );
		}
		check_admin_referer( 'asizor_dismiss_site_notice' );
		update_user_meta( get_current_user_id(), 'asizor_dismissed_site_notice', self::incident() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
