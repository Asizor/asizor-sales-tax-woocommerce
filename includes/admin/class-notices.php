<?php
/**
 * Admin notices for conditions the merchant must act on (Guideline 11).
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * One notice per kind, each saying how to resolve it, each dismissible (per user, until its condition changes) and
 * gone once the condition ends. Shown only on WooCommerce screens and the dashboard. Service state comes from
 * Asizor_Store_Status (the server's verdicts); only tax-inclusive prices and other calculators are local.
 */
final class Asizor_Notices {

	const DISMISSED = 'asizor_dismissed_notices';

	/**
	 * Other tax calculators, by name: [kind, class or option name]. Detection is by class or a 'yes' option.
	 */
	const OTHER_CALCULATORS = array(
		'TaxJar'          => array( 'class', 'WC_Taxjar' ),
		'WooCommerce Tax' => array( 'option', 'wc_connect_taxes_enabled' ),
		'Avalara AvaTax'  => array( 'class', 'WC_AvaTax_Loader' ),
		'Quaderno'        => array( 'class', 'WooCommerce_Quaderno' ),
		'Taxually'        => array( 'class', 'Taxually_For_WooCommerce' ),
	);

	const CALCULATION_STATES = array( 'email_unconfirmed', 'quota_reached', 'fair_use_reached', 'spend_cap_reached' );

	/**
	 * Hooked on admin_notices.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::on_relevant_screen() ) {
			return;
		}
		$dismissed = self::dismissed();
		foreach ( self::current() as $notice ) {
			if ( isset( $dismissed[ $notice['id'] ] ) && $dismissed[ $notice['id'] ] === $notice['hash'] ) {
				continue;
			}
			$link = '';
			if ( $notice['link'] ) {
				$link = sprintf( '<a class="button button-primary" href="%1$s">%2$s</a> ', esc_url( $notice['link'] ), esc_html( $notice['label'] ) );
			}
			printf(
				'<div class="notice notice-warning asizor-notice"><p>%1$s</p><p>%2$s<a href="%3$s">%4$s</a></p></div>',
				esc_html( $notice['text'] ),
				$link, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=asizor_dismiss_notice&id=' . $notice['id'] ), 'asizor_dismiss_notice', '_ajax_nonce' ) ),
				esc_html__( 'Dismiss', 'asizor-sales-tax' )
			);
		}
	}

	/**
	 * Admin-ajax handler: hides one notice for this user until its condition changes.
	 */
	public static function handle_dismiss() {
		check_ajax_referer( 'asizor_dismiss_notice' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You need permission to manage WooCommerce.', 'asizor-sales-tax' ), 403 );
		}
		$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		foreach ( self::current() as $notice ) {
			if ( $notice['id'] === $id ) {
				$dismissed        = self::dismissed();
				$dismissed[ $id ] = $notice['hash'];
				update_user_meta( get_current_user_id(), self::DISMISSED, $dismissed );
			}
		}
		if ( wp_get_referer() ) {
			wp_safe_redirect( wp_get_referer() );
			exit;
		}
		wp_send_json_success();
	}

	/**
	 * The notices that apply now, at most one per kind.
	 *
	 * @return array[] Each {id, hash, text, link, label}.
	 */
	public static function current() {
		$out = array();
		if ( function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax() ) {
			$out[] = self::notice(
				'prices_include_tax',
				'on',
				__( "Your prices include tax, so Asizor isn't calculating checkout tax. WooCommerce's own tax settings apply. Asizor works with prices entered without tax.", 'asizor-sales-tax' ),
				admin_url( 'admin.php?page=wc-settings&tab=tax' ),
				__( 'Open tax settings', 'asizor-sales-tax' )
			);
		}
		$others = self::other_calculators();
		if ( $others ) {
			$out[] = self::notice(
				'other_calculator',
				implode( ',', $others ),
				sprintf(
					/* translators: %s: name of the other tax plugin or service. */
					__( 'Another tax calculator (%s) is active. Two calculators can charge tax twice; turn one off.', 'asizor-sales-tax' ),
					implode( ', ', $others )
				)
			);
		}

		$status = Asizor_Store_Status::get();
		if ( null === $status ) {
			return $out;
		}
		$calc = self::calculation_notice( $status );
		if ( $calc ) {
			$out[] = $calc;
		}
		$storage = self::storage_notice( $status );
		if ( $storage ) {
			$out[] = $storage;
		}
		$nexus = self::nexus_notice( $status );
		if ( $nexus ) {
			$out[] = $nexus;
		}
		return $out;
	}

	/**
	 * Names of other active tax calculators.
	 *
	 * @return string[]
	 */
	private static function other_calculators() {
		$found = array();
		foreach ( self::OTHER_CALCULATORS as $name => $detect ) {
			$on = 'class' === $detect[0] ? class_exists( $detect[1], false ) : 'yes' === get_option( $detect[1], 'no' );
			if ( $on ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * Quota, fair use, spend cap or email: skipped while Asizor_Incident already shows the same kind.
	 *
	 * @param array $status Store status.
	 * @return array|null
	 */
	private static function calculation_notice( array $status ) {
		$state = isset( $status['calculation']['state'] ) ? $status['calculation']['state'] : 'ok';
		if ( ! in_array( $state, self::CALCULATION_STATES, true ) || Asizor_Incident::current_kind() === $state ) {
			return null;
		}
		$text = sprintf(
			/* translators: %s: why, in plain words. */
			__( "Asizor isn't calculating checkout tax because %s. Checkout uses your fallback rates until then.", 'asizor-sales-tax' ),
			Asizor_Incident::reason( $state )
		);
		if ( 'email_unconfirmed' === $state ) {
			return self::notice( 'calculation', $state, $text . ' ' . __( 'Confirm your email: open the message Asizor sent you and click the link.', 'asizor-sales-tax' ) );
		}
		$upgrade = Asizor_Store_Status::https_url( isset( $status['calculation']['upgrade_url'] ) ? $status['calculation']['upgrade_url'] : null );
		return self::notice(
			'calculation',
			$state,
			$text . ' ' . ( $upgrade ? __( 'Upgrade your plan to resume.', 'asizor-sales-tax' ) : __( 'Review your plan in your Asizor account to resume.', 'asizor-sales-tax' ) ),
			$upgrade ? $upgrade : Asizor_Dashboard_Widget::APP_URL,
			$upgrade ? __( 'Upgrade plan', 'asizor-sales-tax' ) : __( 'Open Asizor', 'asizor-sales-tax' )
		);
	}

	/**
	 * Stored orders over the allowance, or recording stopped at the ceiling.
	 *
	 * @param array $status Store status.
	 * @return array|null
	 */
	private static function storage_notice( array $status ) {
		$state = isset( $status['storage']['state'] ) ? $status['storage']['state'] : 'ok';
		$texts = array(
			'over_allowance'    => __( "Your stored orders are over your plan's storage allowance. Asizor keeps recording new orders for now; upgrade your plan before recording stops.", 'asizor-sales-tax' ),
			'recording_stopped' => __( "Asizor has stopped recording new orders because stored orders reached your plan's limit, so nexus tracking misses new sales. Checkout tax still works. Upgrade your plan to resume recording.", 'asizor-sales-tax' ),
		);
		if ( ! isset( $texts[ $state ] ) ) {
			return null;
		}
		$upgrade = Asizor_Store_Status::https_url( isset( $status['calculation']['upgrade_url'] ) ? $status['calculation']['upgrade_url'] : null );
		return self::notice( 'storage', $state, $texts[ $state ], $upgrade ? $upgrade : Asizor_Dashboard_Widget::APP_URL, __( 'Open billing', 'asizor-sales-tax' ) );
	}

	/**
	 * States whose threshold the server says was passed but that are not in the collecting states.
	 *
	 * @param array $status Store status.
	 * @return array|null
	 */
	private static function nexus_notice( array $status ) {
		$collecting = isset( $status['collecting_states'] ) && is_array( $status['collecting_states'] ) ? $status['collecting_states'] : array();
		$codes      = array();
		$states     = isset( $status['nexus']['states'] ) && is_array( $status['nexus']['states'] ) ? $status['nexus']['states'] : array();
		foreach ( $states as $v ) {
			if ( is_array( $v ) && isset( $v['state'], $v['status'] ) && 'exceeded' === $v['status'] && ! in_array( $v['state'], $collecting, true ) ) {
				$codes[] = (string) $v['state'];
			}
		}
		if ( ! $codes ) {
			return null;
		}
		sort( $codes );
		$names = implode( ', ', array_map( array( 'Asizor_Store_Status', 'state_name' ), $codes ) );
		$text  = 1 === count( $codes )
			/* translators: %s: state name. */
			? sprintf( __( 'Your sales into %1$s passed its threshold. If you register there, add %1$s to States where you collect tax so Asizor charges its tax.', 'asizor-sales-tax' ), $names )
			/* translators: %s: state names. */
			: sprintf( __( 'Your sales into %s passed their thresholds. If you register in any of them, add it to States where you collect tax so Asizor charges its tax.', 'asizor-sales-tax' ), $names );
		return self::notice( 'nexus_not_collected', implode( ',', $codes ), $text, Asizor_Settings_Section::url(), __( 'Open Asizor settings', 'asizor-sales-tax' ) );
	}

	/**
	 * Builds one notice.
	 *
	 * @param string      $id    Notice kind.
	 * @param string      $key   What identifies the condition (dismissal lasts until it changes).
	 * @param string      $text  Message, including how to resolve it.
	 * @param string|null $link  Action URL.
	 * @param string      $label Action label.
	 * @return array
	 */
	private static function notice( $id, $key, $text, $link = null, $label = '' ) {
		return array(
			'id'    => $id,
			'hash'  => md5( $id . '|' . $key ),
			'text'  => $text,
			'link'  => $link,
			'label' => $label,
		);
	}

	/**
	 * This user's dismissals, notice id => condition hash.
	 *
	 * @return array
	 */
	private static function dismissed() {
		$dismissed = get_user_meta( get_current_user_id(), self::DISMISSED, true );
		return is_array( $dismissed ) ? $dismissed : array();
	}

	/**
	 * WooCommerce screens and the dashboard only.
	 *
	 * @return bool
	 */
	private static function on_relevant_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || empty( $screen->id ) ) {
			return false;
		}
		$ids = function_exists( 'wc_get_screen_ids' ) ? (array) wc_get_screen_ids() : array();
		return 'dashboard' === $screen->id || in_array( $screen->id, $ids, true );
	}
}
