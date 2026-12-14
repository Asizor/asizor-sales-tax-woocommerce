<?php
/**
 * Loads the store's past 24 months of orders into the Asizor ledger after connecting.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Newest first, 50 orders per Action Scheduler run, as origin backfill with refunds as entries. Stops when the
 * server reports the plan's storage allowance (403 transaction_limit_reached) and reports what it could not load.
 * The plugin counts nothing itself: the allowance is the server's.
 *
 * Progress lives in the option asizor_backfill: {status: running|complete|stopped_at_allowance|failed,
 * from, loaded, page, skipped_before}.
 */
final class Asizor_Backfill {

	/**
	 * Orders per batch.
	 */
	const BATCH = 50;

	/**
	 * Months of history loaded.
	 */
	const MONTHS = 24;

	/**
	 * Scheduled action.
	 */
	const HOOK = 'asizor_backfill_batch';

	/**
	 * Server code when the plan's storage allowance is reached.
	 */
	const LIMIT_CODE = 'transaction_limit_reached';

	/**
	 * Schedules page 1 once (no duplicate while a batch is pending).
	 */
	public static function on_connected() {
		if ( ! function_exists( 'as_enqueue_async_action' ) || as_has_scheduled_action( self::HOOK, null, Asizor_Recorder::GROUP ) ) {
			return;
		}
		update_option(
			'asizor_backfill',
			array(
				'status'         => 'running',
				'from'           => gmdate( 'Y-m-d', strtotime( '-' . self::MONTHS . ' months' ) ),
				'loaded'         => 0,
				'page'           => 1,
				'skipped_before' => null,
			),
			false
		);
		as_enqueue_async_action(
			self::HOOK,
			array(
				'page'    => 1,
				'attempt' => 0,
			),
			Asizor_Recorder::GROUP
		);
	}

	/**
	 * Scheduled action: loads one page of orders.
	 *
	 * @param int $page    Page (1-based).
	 * @param int $attempt Retry attempt for this page.
	 */
	public static function batch( $page, $attempt = 0 ) {
		$progress = get_option( 'asizor_backfill', array() );
		if ( ! is_array( $progress ) || ! isset( $progress['from'] ) ) {
			return;
		}
		// Paused while the site guard reports a Production address mismatch: try the page again later.
		if ( ! Asizor_Site_Guard::allows( Asizor_Connection::environment() ) ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, self::HOOK, self::args( $page, $attempt ), Asizor_Recorder::GROUP );
			return;
		}
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded' ),
				'date_created' => '>=' . $progress['from'],
				'orderby'      => 'date',
				'order'        => 'DESC',
				'limit'        => self::BATCH,
				'paged'        => (int) $page,
				'return'       => 'objects',
			)
		);
		foreach ( $orders as $order ) {
			if ( Asizor_Recorder::is_recorded( $order ) ) {
				continue; // Live recording (or an earlier backfill) already sent it.
			}
			$body = Asizor_Order_Payload::sale( $order, 'backfill' );
			if ( null === $body ) {
				continue;
			}
			$error = self::error_of( Asizor_Api_Client::request( 'POST', '/v1/transactions', $body, 'record' ) );
			if ( null === $error ) {
				$error = Asizor_Recorder::post_refunds( $order );
				if ( null !== $error && self::LIMIT_CODE === self::server_code( $error ) ) {
					$error = null; // The sale holds 100 refunds; the sale itself is loaded.
				}
			} elseif ( self::LIMIT_CODE === self::server_code( $error ) ) {
				self::finish( $progress, 'stopped_at_allowance', $body['date'] );
				return;
			}
			if ( null !== $error && in_array( $error->get_error_code(), Asizor_Recorder::RETRYABLE, true ) ) {
				update_option( 'asizor_backfill', $progress, false );
				if ( $attempt < 5 ) {
					as_schedule_single_action( time() + Asizor_Recorder::backoff( $attempt + 1, $error ), self::HOOK, self::args( $page, $attempt + 1 ), Asizor_Recorder::GROUP );
				} else {
					self::finish( $progress, 'failed', null );
				}
				return;
			}
			if ( null !== $error ) {
				continue; // Refused for this order only (e.g. invalid figures): the rest still load.
			}
			Asizor_Recorder::mark_recorded( $order, 'backfill' );
			Asizor_Recorder::save( $order );
			++$progress['loaded'];
		}
		if ( count( $orders ) < self::BATCH ) {
			self::finish( $progress, 'complete', null );
			return;
		}
		$progress['page'] = (int) $page + 1;
		update_option( 'asizor_backfill', $progress, false );
		as_enqueue_async_action( self::HOOK, self::args( $page + 1, 0 ), Asizor_Recorder::GROUP );
	}

	/**
	 * Stores the final status and reports it to the server.
	 *
	 * @param array       $progress       Progress so far.
	 * @param string      $status         complete, stopped_at_allowance or failed.
	 * @param string|null $skipped_before Date of the first order not loaded (stopped_at_allowance).
	 */
	private static function finish( array $progress, $status, $skipped_before ) {
		$backfill = array(
			'from'           => $progress['from'],
			'loaded'         => (int) $progress['loaded'],
			'skipped_before' => $skipped_before,
			'status'         => $status,
		);
		update_option( 'asizor_backfill', $backfill, false );
		Asizor_Api_Client::request( 'PUT', '/v1/store/settings', array( 'backfill' => $backfill ), 'record' );
	}

	/**
	 * Batch action arguments.
	 *
	 * @param int $page    Page.
	 * @param int $attempt Attempt.
	 * @return array
	 */
	private static function args( $page, $attempt ) {
		return array(
			'page'    => (int) $page,
			'attempt' => (int) $attempt,
		);
	}

	/**
	 * The error from an API result, or null on success.
	 *
	 * @param array|WP_Error $result Result.
	 * @return WP_Error|null
	 */
	private static function error_of( $result ) {
		return is_wp_error( $result ) ? $result : null;
	}

	/**
	 * The server's error code carried by an API error.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 */
	private static function server_code( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
	}
}
