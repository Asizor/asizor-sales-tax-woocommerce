<?php
/**
 * Dashboard widget (sketch 045 C + B bars): one quiet line until a state is getting close or over.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the server's nexus verdicts from Asizor_Store_Status::get(); it decides nothing itself.
 * Guideline 11: dismissible per user, and it hides itself once nothing needs attention after it showed a callout.
 */
final class Asizor_Dashboard_Widget {

	const ID           = 'asizor_dashboard_widget';
	const DISMISSED    = 'asizor_widget_dismissed';
	const HAD_CALLOUT  = 'asizor_widget_had_callout';
	const APP_URL      = 'https://app.asizor.com/';
	const DISCLAIMER   = 'Informational only; verify with your tax professional';
	const ACTIONABLE   = array( 'missing_retail', 'missing_gross', 'missing_taxable', 'missing_transactions' );
	const ROLLING      = array( 'rolling_12_months', 'preceding_12_months', 'twelve_months_ending_last_completed_quarter', 'prior_4_sales_tax_quarters' );
	const CALLOUT_KIND = array( 'exceeded', 'approaching' );

	/**
	 * Hooked on wp_dashboard_setup: adds the widget for store managers unless dismissed or self-dismissed.
	 */
	public static function register() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$status = Asizor_Store_Status::get();
		$user   = get_current_user_id();
		$hash   = self::attention_hash( $status );
		if ( get_user_meta( $user, self::DISMISSED, true ) === $hash ) {
			return;
		}
		$quiet = null !== $status && array() === self::attention( $status );
		if ( $quiet && get_user_meta( $user, self::HAD_CALLOUT, true ) ) {
			return; // Resolved: it showed a callout before and nothing needs attention now.
		}
		if ( null !== $status && ! $quiet && self::callouts( $status ) ) {
			update_user_meta( $user, self::HAD_CALLOUT, 1 );
		}
		wp_add_dashboard_widget( self::ID, __( 'Sales tax · Asizor', 'asizor-sales-tax' ), array( __CLASS__, 'render' ) );
	}

	/**
	 * Loads the stylesheet on the dashboard.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( 'index.php' === $hook ) {
			wp_enqueue_style( 'asizor-sales-tax-admin', plugins_url( 'assets/admin.css', ASIZOR_ST_DIR . 'asizor-sales-tax.php' ), array(), ASIZOR_ST_VERSION );
		}
	}

	/**
	 * Widget callback.
	 */
	public static function render() {
		self::render_status( Asizor_Store_Status::get() );
	}

	/**
	 * What needs the owner: states close or over, and states Asizor can't judge for a reason the owner can fix.
	 *
	 * @param array|null $status Store status.
	 * @return string[] "CODE:status" entries, sorted.
	 */
	public static function attention( $status ) {
		$out = array();
		foreach ( self::states( $status ) as $v ) {
			if ( in_array( $v['status'], self::CALLOUT_KIND, true ) || self::actionable( $v ) ) {
				$out[] = $v['state'] . ':' . $v['status'];
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Identifies the attention set (dismissal lasts until it changes).
	 *
	 * @param array|null $status Store status.
	 * @return string
	 */
	public static function attention_hash( $status ) {
		return null === $status ? 'unreachable' : md5( implode( ',', self::attention( $status ) ) );
	}

	/**
	 * Renders the widget body for a status (null when Asizor never answered).
	 *
	 * @param array|null $status Store status.
	 */
	public static function render_status( $status ) {
		echo '<div class="asizor-widget">';
		if ( null === $status ) {
			echo '<p class="asizor-unreachable">' . esc_html__( "Asizor couldn't be reached just now, so your tax status isn't available. It tries again in a few minutes.", 'asizor-sales-tax' ) . '</p>';
			self::footer( null, true );
			echo '</div>';
			return;
		}
		if ( ! empty( $status['stale'] ) ) {
			printf(
				'<p class="asizor-unreachable">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: date and time of the last update. */
						__( "Asizor couldn't be reached just now. This shows the last update, from %s.", 'asizor-sales-tax' ),
						wp_date( 'F j, g:i a', (int) $status['fetched_at'] )
					)
				)
			);
		}

		$callouts   = self::callouts( $status );
		$unknown    = array_values( array_filter( self::states( $status ), array( __CLASS__, 'actionable' ) ) );
		$non_quiet  = $callouts || $unknown || ! empty( $status['stale'] );
		$calculates = isset( $status['calculation']['state'] ) && 'ok' === $status['calculation']['state'];

		if ( ! $callouts && ! $unknown ) {
			echo '<p class="asizor-quiet">' . esc_html(
				$calculates
					? __( 'Tax: nothing needs you. Asizor is calculating at checkout.', 'asizor-sales-tax' )
					: __( 'Tax: nothing needs you.', 'asizor-sales-tax' )
			) . '</p>';
		}
		foreach ( $callouts as $v ) {
			self::callout( $v, $status );
		}
		if ( $unknown ) {
			self::unknown_line( $unknown );
		}
		if ( $callouts ) {
			printf(
				'<p class="asizor-basis">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: date the order data starts from. */
						__( "Based on orders Asizor recorded or loaded from %s. Marketplace sales aren't counted unless you record them.", 'asizor-sales-tax' ),
						self::date( isset( $status['nexus']['data_from'] ) ? $status['nexus']['data_from'] : '' )
					)
				)
			);
		}
		self::footer( $status, $non_quiet );
		echo '</div>';
	}

	/**
	 * Admin-ajax handler: hides the widget for this user until the attention set changes.
	 */
	public static function handle_dismiss() {
		check_ajax_referer( 'asizor_dismiss_widget' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You need permission to manage WooCommerce.', 'asizor-sales-tax' ), 403 );
		}
		update_user_meta( get_current_user_id(), self::DISMISSED, self::attention_hash( Asizor_Store_Status::get() ) );
		if ( wp_get_referer() ) {
			wp_safe_redirect( wp_get_referer() );
			exit;
		}
		wp_send_json_success();
	}

	/**
	 * Verdict arrays from the status.
	 *
	 * @param array|null $status Store status.
	 * @return array[]
	 */
	private static function states( $status ) {
		if ( ! is_array( $status ) || ! isset( $status['nexus']['states'] ) || ! is_array( $status['nexus']['states'] ) ) {
			return array();
		}
		return array_values(
			array_filter(
				$status['nexus']['states'],
				function ( $v ) {
					return is_array( $v ) && isset( $v['state'], $v['status'] ) && is_string( $v['state'] );
				}
			)
		);
	}

	/**
	 * Whether an indeterminate verdict is one the owner can fix (missing order data, not a missing official source).
	 *
	 * @param array $v Verdict.
	 * @return bool
	 */
	private static function actionable( $v ) {
		return 'indeterminate' === $v['status'] && isset( $v['reason'] ) && in_array( $v['reason'], self::ACTIONABLE, true );
	}

	/**
	 * States close or over, over first, then by percent.
	 *
	 * @param array $status Store status.
	 * @return array[]
	 */
	private static function callouts( $status ) {
		$list = array_values(
			array_filter(
				self::states( $status ),
				function ( $v ) {
					return in_array( $v['status'], self::CALLOUT_KIND, true );
				}
			)
		);
		usort(
			$list,
			function ( $a, $b ) {
				if ( $a['status'] !== $b['status'] ) {
					return 'exceeded' === $a['status'] ? -1 : 1;
				}
				return (float) $b['percent'] <=> (float) $a['percent'];
			}
		);
		return $list;
	}

	/**
	 * One state's callout.
	 *
	 * @param array $v      Verdict.
	 * @param array $status Store status.
	 */
	private static function callout( array $v, array $status ) {
		$over    = 'exceeded' === $v['status'];
		$name    = Asizor_Store_Status::state_name( $v['state'] );
		$percent = isset( $v['percent'] ) ? (float) $v['percent'] : 0.0;
		$rule    = isset( $v['rule'] ) && is_array( $v['rule'] ) ? $v['rule'] : array();

		printf(
			'<div class="asizor-callout%1$s"><p class="asizor-callout-head"><span class="%2$s">%3$s</span> · %4$s</p>',
			$over ? ' asizor-over' : '',
			$over ? 'asizor-st-over' : 'asizor-st-close',
			esc_html( $over ? __( '■ Over', 'asizor-sales-tax' ) : __( '▲ Getting close', 'asizor-sales-tax' ) ),
			esc_html( $name )
		);

		$measure = self::measure( $v );
		if ( $measure ) {
			printf(
				'<p>%1$s %2$s</p>',
				esc_html(
					sprintf(
						/* translators: 1: measured amount, 2: threshold. */
						__( '%1$s of %2$s in', 'asizor-sales-tax' ),
						$measure[0],
						$measure[1]
					)
				),
				self::period( isset( $rule['period'] ) ? $rule['period'] : '', isset( $v['window'] ) ? $v['window'] : array() ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in period().
			);
		}

		printf(
			'<progress class="asizor-bar" value="%1$s" max="100" aria-label="%2$s"></progress>',
			esc_attr( (string) round( min( $percent, 100 ) ) ),
			esc_attr(
				sprintf(
					/* translators: 1: state name, 2: percent. */
					__( '%1$s: %2$s%% of its threshold', 'asizor-sales-tax' ),
					$name,
					self::number( $percent )
				)
			)
		);

		$source = Asizor_Store_Status::https_url( isset( $rule['source']['url'] ) ? $rule['source']['url'] : null );
		if ( $source ) {
			$host = wp_parse_url( $source, PHP_URL_HOST );
			printf(
				'<p class="asizor-source">%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a>%4$s</p>',
				esc_html__( 'Source:', 'asizor-sales-tax' ),
				esc_url( $source ),
				esc_html( (string) $host ),
				empty( $rule['effective_from'] ) ? '' : esc_html(
					sprintf(
						/* translators: %s: date the rule took effect. */
						__( ' (effective %s)', 'asizor-sales-tax' ),
						self::date( $rule['effective_from'] )
					)
				)
			);
		}

		if ( $over ) {
			$filing = Asizor_Store_Status::https_url( isset( $status['filing_url'] ) ? $status['filing_url'] : null );
			printf(
				'<p>%1$s%2$s</p>',
				esc_html(
					sprintf(
						/* translators: %s: state name. */
						__( '%s usually expects sellers past this threshold to register. ', 'asizor-sales-tax' ),
						$name
					)
				),
				$filing ? self::filing_link( $filing, $status ) : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in filing_link().
			);
		}
		echo '</div>';
	}

	/**
	 * The filing link with the server's referral disclosure beside it.
	 *
	 * @param string $url    https filing URL.
	 * @param array  $status Store status.
	 * @return string HTML.
	 */
	private static function filing_link( $url, array $status ) {
		return sprintf(
			'<a href="%1$s" target="_blank" rel="noopener">%2$s</a> <span class="asizor-disclosure">%3$s</span>',
			esc_url( $url ),
			esc_html__( 'Need filing help?', 'asizor-sales-tax' ),
			esc_html( isset( $status['filing_disclosure'] ) ? (string) $status['filing_disclosure'] : '' )
		);
	}

	/**
	 * The "Can't tell yet" line for states missing order data.
	 *
	 * @param array[] $unknown Indeterminate, actionable verdicts.
	 */
	private static function unknown_line( array $unknown ) {
		$words  = array(
			'missing_retail'       => __( 'retail sales amounts', 'asizor-sales-tax' ),
			'missing_gross'        => __( 'gross sales amounts', 'asizor-sales-tax' ),
			'missing_taxable'      => __( 'taxable sales amounts', 'asizor-sales-tax' ),
			'missing_transactions' => __( 'order counts', 'asizor-sales-tax' ),
		);
		$groups = array();
		foreach ( $unknown as $v ) {
			$groups[ $v['reason'] ][] = Asizor_Store_Status::state_name( $v['state'] );
		}
		$parts = array();
		foreach ( $groups as $reason => $names ) {
			$parts[] = sprintf(
				/* translators: 1: state names, 2: what is missing. */
				__( '%1$s (some months have no %2$s)', 'asizor-sales-tax' ),
				implode( ', ', $names ),
				$words[ $reason ]
			);
		}
		printf(
			'<p class="asizor-unknown">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: states and the reason. */
					__( "Can't tell yet for: %s. Record or load those orders and Asizor can check.", 'asizor-sales-tax' ),
					implode( '; ', $parts )
				)
			)
		);
	}

	/**
	 * Footer: disclaimer in every non-quiet state, the Asizor link, and Dismiss.
	 *
	 * @param array|null $status    Store status.
	 * @param bool       $non_quiet Whether anything but the quiet line shows.
	 */
	private static function footer( $status, $non_quiet ) {
		echo '<p class="asizor-widget-foot">';
		if ( $non_quiet ) {
			printf( '<span class="asizor-disclaimer">%s.</span> ', esc_html( isset( $status['disclaimer'] ) && is_string( $status['disclaimer'] ) ? rtrim( $status['disclaimer'], '.' ) : self::DISCLAIMER ) );
		}
		printf(
			'<a href="%1$s" target="_blank" rel="noopener">%2$s</a> · <a href="%3$s">%4$s</a></p>',
			esc_url( self::store_url( $status ) ),
			esc_html__( 'Open Asizor', 'asizor-sales-tax' ),
			esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=asizor_dismiss_widget' ), 'asizor_dismiss_widget', '_ajax_nonce' ) ),
			esc_html__( 'Dismiss', 'asizor-sales-tax' )
		);
	}

	/**
	 * The store's Where you owe tax page (app.asizor.com/orgs/{org}/store) when the status names the
	 * organization, else the app home.
	 *
	 * @param array|null $status Store status.
	 * @return string
	 */
	public static function store_url( $status ) {
		$org = isset( $status['organization']['id'] ) ? $status['organization']['id'] : null;
		if ( ! is_string( $org ) || ! preg_match( '/^[A-Za-z0-9_-]+$/', $org ) ) {
			return self::APP_URL;
		}
		return self::APP_URL . 'orgs/' . $org . '/store';
	}

	/**
	 * Measured and threshold, formatted: dollars when the verdict has sales, else counts.
	 *
	 * @param array $v Verdict.
	 * @return array{0: string, 1: string}|null
	 */
	private static function measure( array $v ) {
		if ( isset( $v['sales']['measured'], $v['sales']['threshold'] ) ) {
			return array( self::money( $v['sales']['measured'] ), self::money( $v['sales']['threshold'] ) );
		}
		if ( isset( $v['transactions']['measured'], $v['transactions']['threshold'] ) ) {
			return array(
				self::number( $v['transactions']['measured'] ),
				sprintf(
					/* translators: %s: order count. */
					__( '%s orders', 'asizor-sales-tax' ),
					self::number( $v['transactions']['threshold'] )
				),
			);
		}
		return null;
	}

	/**
	 * The rule's period in words; rolling periods carry the exact window in a title.
	 *
	 * @param string $period Rule period.
	 * @param array  $window Window {from, to}.
	 * @return string HTML.
	 */
	private static function period( $period, $window ) {
		$words = array(
			'current_or_prior_calendar_year' => __( 'this or last calendar year', 'asizor-sales-tax' ),
			'prior_calendar_year'            => __( 'last calendar year', 'asizor-sales-tax' ),
			'current_calendar_year'          => __( 'this calendar year', 'asizor-sales-tax' ),
			'twelve_months_ending_sept_30'   => __( 'the 12 months to September 30', 'asizor-sales-tax' ),
		);
		if ( in_array( $period, self::ROLLING, true ) ) {
			$title = is_array( $window ) && isset( $window['from'], $window['to'] ) ? $window['from'] . ' to ' . $window['to'] : '';
			return sprintf( '<span title="%1$s">%2$s</span>', esc_attr( $title ), esc_html__( 'the last 12 months', 'asizor-sales-tax' ) );
		}
		return esc_html( isset( $words[ $period ] ) ? $words[ $period ] : __( 'the measuring period', 'asizor-sales-tax' ) );
	}

	/**
	 * USD amount, no currency conversion: whole dollars without cents.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		$amount = (float) $amount;
		return '$' . number_format( $amount, floor( $amount ) === $amount ? 0 : 2 );
	}

	/**
	 * A number with at most one decimal.
	 *
	 * @param mixed $n Number.
	 * @return string
	 */
	private static function number( $n ) {
		$n = (float) $n;
		return number_format( $n, floor( $n ) === $n ? 0 : 1 );
	}

	/**
	 * An ISO date in words.
	 *
	 * @param string $iso Y-m-d.
	 * @return string
	 */
	private static function date( $iso ) {
		$ts = is_string( $iso ) ? strtotime( $iso . ' 00:00:00 UTC' ) : false;
		return false === $ts ? (string) $iso : wp_date( 'F j, Y', $ts, new DateTimeZone( 'UTC' ) ); // A calendar date, not a moment.
	}
}
