<?php
/**
 * One admin notice and one email per checkout incident, not per order.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * An incident opens on the first calculation Asizor cannot answer and closes on the next one it does.
 * The open incident lives in the option asizor_incident; add_option is atomic, so concurrent checkouts
 * that fail at the same moment still send one email. The plugin only acts on the error the API returned:
 * it holds no plan or quota logic of its own.
 */
class Asizor_Incident {

	const OPTION        = 'asizor_incident';
	const DISMISS_FIELD = 'dismissed';

	/**
	 * The incident kind for an API error. Quota kinds match /v1/store/status calculation.state.
	 *
	 * @param WP_Error $error Error from Asizor_Api_Client.
	 * @return string
	 */
	public static function kind_for( $error ) {
		$data = $error->get_error_data();
		switch ( $error->get_error_code() ) {
			case 'asizor_monthly_quota_exceeded':
				return 'quota_reached';
			case 'asizor_fair_use_exceeded':
				return 'fair_use_reached';
			case 'asizor_spend_cap_reached':
				return 'spend_cap_reached';
			case 'asizor_forbidden':
				return is_array( $data ) && isset( $data['code'] ) && 'email_unconfirmed' === $data['code'] ? 'email_unconfirmed' : 'rejected';
			case 'asizor_client_error':
				return 'rejected';
			case 'asizor_unauthorized':
			case 'asizor_not_connected':
				return 'revoked';
			case 'asizor_site_mismatch':
				return 'site_mismatch';
			case 'asizor_blocked':
				return 'blocked';
			case 'asizor_rate_limited':
				return 'rate_limited';
			case 'asizor_timeout':
			case 'asizor_no_time':
				return 'timeout';
			default:
				return 'unreachable';
		}
	}

	/**
	 * Why Asizor did not answer, in plain words.
	 *
	 * @param string $kind Incident kind.
	 * @return string
	 */
	public static function reason( $kind ) {
		$reasons = array(
			'timeout'           => __( "Asizor didn't answer in time", 'asizor-sales-tax' ),
			'quota_reached'     => __( "this month's included orders are used up", 'asizor-sales-tax' ),
			'fair_use_reached'  => __( 'the store reached its fair-use limit', 'asizor-sales-tax' ),
			'spend_cap_reached' => __( 'the store reached its spending limit', 'asizor-sales-tax' ),
			'email_unconfirmed' => __( "the Asizor account email isn't confirmed yet", 'asizor-sales-tax' ),
			'revoked'           => __( 'the connection to Asizor needs renewing', 'asizor-sales-tax' ),
			'site_mismatch'     => __( "this site's address doesn't match the connected store", 'asizor-sales-tax' ),
			'blocked'           => __( 'this site blocks outgoing requests to Asizor', 'asizor-sales-tax' ),
			'rate_limited'      => __( 'Asizor asked the store to slow down', 'asizor-sales-tax' ),
			'rejected'          => __( 'Asizor declined the request', 'asizor-sales-tax' ),
		);
		return isset( $reasons[ $kind ] ) ? $reasons[ $kind ] : __( "Asizor couldn't be reached", 'asizor-sales-tax' );
	}

	/**
	 * Opens an incident (one notice, one email) or updates the open one without notifying again.
	 *
	 * @param string      $kind        Incident kind.
	 * @param string      $path        Fallback path used.
	 * @param string|null $upgrade_url Upgrade link from the API error body, if any.
	 */
	public static function open( $kind, $path, $upgrade_url = null ) {
		$upgrade_url = is_string( $upgrade_url ) && 0 === strpos( $upgrade_url, 'https://' ) ? esc_url_raw( $upgrade_url ) : null;
		$incident    = self::current();
		if ( null !== $incident ) {
			if ( $incident['kind'] !== $kind || $incident['fallback'] !== $path || $incident['upgrade_url'] !== $upgrade_url ) {
				$incident['kind']        = $kind;
				$incident['fallback']    = $path;
				$incident['upgrade_url'] = $upgrade_url;
				update_option( self::OPTION, $incident, false );
			}
			return;
		}

		$incident = array(
			'kind'              => $kind,
			'fallback'          => $path,
			'upgrade_url'       => $upgrade_url,
			'started_at'        => time(),
			'notified'          => false,
			self::DISMISS_FIELD => false,
		);
		if ( ! add_option( self::OPTION, $incident, '', 'no' ) ) {
			return; // Another request opened it a moment ago and sends the email.
		}
		$text = self::message( $incident );
		wp_mail(
			get_option( 'admin_email' ),
			__( "Asizor couldn't calculate tax at checkout", 'asizor-sales-tax' ),
			$text['body'] . ( $text['link'] ? "\n\n" . $text['link_label'] . ': ' . $text['link'] : '' )
		);
		$incident['notified'] = true;
		update_option( self::OPTION, $incident, false );
	}

	/**
	 * Closes the open incident after a successful calculation.
	 */
	public static function resolve_success() {
		if ( false !== get_option( self::OPTION, false ) ) {
			delete_option( self::OPTION );
		}
	}

	/**
	 * The open incident, or null.
	 *
	 * @return array|null
	 */
	public static function current() {
		$incident = get_option( self::OPTION, false );
		return is_array( $incident ) && isset( $incident['kind'] ) ? $incident : null;
	}

	/**
	 * The open incident's kind, or null (other notices stay quiet while it shows).
	 *
	 * @return string|null
	 */
	public static function current_kind() {
		$incident = self::current();
		return null === $incident ? null : $incident['kind'];
	}

	/**
	 * Plain-text message and its action link for an incident.
	 *
	 * @param array $incident Incident.
	 * @return array{body: string, link: string|null, link_label: string}
	 */
	public static function message( array $incident ) {
		$used   = array(
			Asizor_Fallback::LAST_GOOD   => __( 'your last known rates', 'asizor-sales-tax' ),
			Asizor_Fallback::STORE_RATES => __( 'your WooCommerce tax rates', 'asizor-sales-tax' ),
			Asizor_Fallback::ZERO        => __( 'no tax', 'asizor-sales-tax' ),
		);
		$action = self::action( $incident );
		$body   = sprintf(
			/* translators: 1: date and time, 2: what checkout uses, 3: why, 4: what to do. */
			__( 'Since %1$s, checkout has been using %2$s because %3$s. Orders are still going through. %4$s This notice clears itself once Asizor answers again.', 'asizor-sales-tax' ),
			wp_date( 'F j, g:i a', (int) $incident['started_at'] ),
			isset( $used[ $incident['fallback'] ] ) ? $used[ $incident['fallback'] ] : $used[ Asizor_Fallback::ZERO ],
			self::reason( $incident['kind'] ),
			$action['text']
		);
		return array(
			'body'       => $body,
			'link'       => $action['link'],
			'link_label' => $action['label'],
		);
	}

	/**
	 * Admin notice for the open incident: one per incident, dismissible until the next incident.
	 */
	public static function notice() {
		$incident = self::current();
		if ( null === $incident || ! empty( $incident[ self::DISMISS_FIELD ] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( 'site_mismatch' === $incident['kind'] ) {
			return; // Asizor_Site_Guard shows its own notice for this.
		}
		$text = self::message( $incident );
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong></p><p>%2$s</p><p>%3$s<a href="%4$s">%5$s</a></p></div>',
			esc_html__( "Asizor couldn't calculate tax at checkout", 'asizor-sales-tax' ),
			esc_html( $text['body'] ),
			$text['link'] ? sprintf( '<a class="button button-primary" href="%1$s">%2$s</a> ', esc_url( $text['link'] ), esc_html( $text['link_label'] ) ) : '',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=asizor_dismiss_incident' ), 'asizor_dismiss_incident' ) ),
			esc_html__( 'Dismiss', 'asizor-sales-tax' )
		);
	}

	/**
	 * Admin-post handler: hides the notice for the open incident.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You need permission to manage WooCommerce.', 'asizor-sales-tax' ), 403 );
		}
		check_admin_referer( 'asizor_dismiss_incident' );
		$incident = self::current();
		if ( null !== $incident ) {
			$incident[ self::DISMISS_FIELD ] = true;
			update_option( self::OPTION, $incident, false );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * What the merchant can do about an incident, with a link when there is one.
	 *
	 * @param array $incident Incident.
	 * @return array{text: string, link: string|null, label: string}
	 */
	private static function action( array $incident ) {
		$link = null;
		switch ( $incident['kind'] ) {
			case 'quota_reached':
			case 'fair_use_reached':
			case 'spend_cap_reached':
				$link = $incident['upgrade_url'];
				$text = $link ? __( 'Upgrade your plan to resume.', 'asizor-sales-tax' ) : __( 'Review your plan in your Asizor account to resume.', 'asizor-sales-tax' );
				return array(
					'text'  => $text,
					'link'  => $link,
					'label' => __( 'Upgrade plan', 'asizor-sales-tax' ),
				);
			case 'email_unconfirmed':
				$text = __( 'Confirm your email: open the message Asizor sent you and click the link.', 'asizor-sales-tax' );
				break;
			case 'revoked':
				return array(
					'text'  => __( 'Reconnect the store to resume.', 'asizor-sales-tax' ),
					'link'  => Asizor_OAuth::connect_url(),
					'label' => __( 'Reconnect', 'asizor-sales-tax' ),
				);
			case 'site_mismatch':
				$text = __( 'Connect this copy to Development, or reconnect from the live site.', 'asizor-sales-tax' );
				break;
			case 'blocked':
				$text = __( 'Allow api.asizor.com in WP_ACCESSIBLE_HOSTS.', 'asizor-sales-tax' );
				break;
			default:
				$text = __( "There's nothing you need to do.", 'asizor-sales-tax' );
		}
		return array(
			'text'  => $text,
			'link'  => $link,
			'label' => '',
		);
	}
}
