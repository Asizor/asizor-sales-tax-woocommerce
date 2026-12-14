<?php
/**
 * Records WooCommerce orders and refunds into the Asizor ledger, always through Action Scheduler.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order lifecycle -> Action Scheduler -> /v1/transactions. Hooks only enqueue; the API is called from the
 * scheduled action, never inside the checkout request.
 */
final class Asizor_Recorder {

	/**
	 * Action Scheduler group.
	 */
	const GROUP = 'asizor';

	/**
	 * Statuses whose orders are recorded.
	 */
	const RECORDABLE = array( 'processing', 'completed', 'on-hold' );

	/**
	 * Wait before retry attempt 1..5, in seconds.
	 */
	const BACKOFF = array(
		1 => 60,
		2 => 300,
		3 => 900,
		4 => 3600,
		5 => 21600,
	);

	/**
	 * Error codes worth retrying (rate limit, server, network, token refresh in flight).
	 */
	const RETRYABLE = array( 'asizor_rate_limited', 'asizor_server', 'asizor_timeout', 'asizor_network', 'asizor_no_time', 'asizor_unauthorized', 'asizor_monthly_quota_exceeded', 'asizor_fair_use_exceeded', 'asizor_spend_cap_reached' );

	/**
	 * True while the recorder saves an order itself, so its own save does not re-record.
	 *
	 * @var bool
	 */
	private static $saving = false;

	/**
	 * Registers the lifecycle hooks and the scheduled actions (connected stores only).
	 */
	public static function register() {
		foreach ( self::RECORDABLE as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'enqueue_record' ), 10, 1 );
		}
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'enqueue_void' ), 10, 1 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'enqueue_void' ), 10, 1 );
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'enqueue_void' ), 10, 1 );
		add_action( 'wp_trash_post', array( __CLASS__, 'enqueue_void' ), 10, 1 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'enqueue_refund' ), 10, 2 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'on_update' ), 10, 1 );
		add_action( 'asizor_record_order', array( __CLASS__, 'record_order' ), 10, 2 );
		add_action( 'asizor_void_order', array( __CLASS__, 'void_order' ), 10, 2 );
		add_action( 'asizor_record_refund', array( __CLASS__, 'record_refund' ), 10, 3 );
	}

	/**
	 * Status moved to processing, completed or on-hold.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function enqueue_record( $order_id ) {
		self::enqueue( 'asizor_record_order', array( 'order_id' => (int) $order_id ) );
	}

	/**
	 * Cancelled, failed or trashed: void it if it was recorded (wp_trash_post passes any post ID).
	 *
	 * @param int $order_id Order or post ID.
	 */
	public static function enqueue_void( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && ! is_a( $order, 'WC_Order_Refund' ) && self::is_recorded( $order ) ) {
			self::enqueue( 'asizor_void_order', array( 'order_id' => (int) $order_id ) );
		}
	}

	/**
	 * A refund was created.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public static function enqueue_refund( $order_id, $refund_id ) {
		self::enqueue(
			'asizor_record_refund',
			array(
				'order_id'  => (int) $order_id,
				'refund_id' => (int) $refund_id,
			)
		);
	}

	/**
	 * An order was saved: an admin edit of a recorded, still recordable order re-records it (replace semantics).
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_update( $order_id ) {
		if ( self::$saving ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order && self::is_recorded( $order ) && in_array( $order->get_status(), self::RECORDABLE, true ) ) {
			self::enqueue_record( $order_id );
		}
	}

	/**
	 * Scheduled action: records (or re-records) an order.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Retry attempt (0 = first try).
	 */
	public static function record_order( $order_id, $attempt = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! in_array( $order->get_status(), self::RECORDABLE, true ) || ! self::guard( $order ) ) {
			return;
		}
		$origin = 'backfill' === $order->get_meta( '_asizor_origin' ) ? 'backfill' : 'live';
		$body   = Asizor_Order_Payload::sale( $order, $origin );
		if ( null === $body ) {
			return;
		}
		$result = Asizor_Api_Client::request( 'POST', '/v1/transactions', $body, 'record' );
		if ( self::handle_error( $result, $order, 'asizor_record_order', array( 'order_id' => (int) $order_id ), $attempt ) ) {
			return;
		}
		self::mark_recorded( $order, $origin );
		self::save( $order );
		// Refunds made before the sale reached the ledger would otherwise be lost; the same refund_id replaces.
		self::post_refunds( $order );
	}

	/**
	 * Posts every refund of a recorded order. Stops at the first error and returns it.
	 *
	 * @param WC_Order $order Order.
	 * @return WP_Error|null
	 */
	public static function post_refunds( $order ) {
		foreach ( $order->get_refunds() as $refund ) {
			$body = Asizor_Order_Payload::refund( $refund );
			if ( null === $body ) {
				continue;
			}
			$result = Asizor_Api_Client::request( 'POST', '/v1/transactions/' . rawurlencode( (string) $order->get_id() ) . '/refunds', $body, 'record' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return null;
	}

	/**
	 * Scheduled action: voids a recorded order.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Retry attempt.
	 */
	public static function void_order( $order_id, $attempt = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::is_recorded( $order ) || in_array( $order->get_status(), self::RECORDABLE, true ) || ! self::guard( $order ) ) {
			return;
		}
		$result = Asizor_Api_Client::request( 'PATCH', '/v1/transactions/' . rawurlencode( (string) $order_id ), array( 'status' => 'voided' ), 'record' );
		if ( is_wp_error( $result ) && 404 !== self::status( $result ) && self::handle_error( $result, $order, 'asizor_void_order', array( 'order_id' => (int) $order_id ), $attempt ) ) {
			return;
		}
		// Not recorded any more: a later admin save must not revive it; a status back to processing records it again.
		$order->delete_meta_data( '_asizor_recorded_at' );
		$order->delete_meta_data( '_asizor_recorded_to' );
		$order->update_meta_data( '_asizor_voided_at', time() );
		self::save( $order );
	}

	/**
	 * Scheduled action: posts a refund under its sale (the same refund_id replaces).
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 * @param int $attempt   Retry attempt.
	 */
	public static function record_refund( $order_id, $refund_id, $attempt = 0 ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund || ! self::is_recorded( $order ) || ! self::guard( $order ) ) {
			return;
		}
		$body = Asizor_Order_Payload::refund( $refund );
		if ( null === $body ) {
			return;
		}
		$result = Asizor_Api_Client::request( 'POST', '/v1/transactions/' . rawurlencode( (string) $order_id ) . '/refunds', $body, 'record' );
		$args   = array(
			'order_id'  => (int) $order_id,
			'refund_id' => (int) $refund_id,
		);
		self::handle_error( $result, $order, 'asizor_record_refund', $args, $attempt );
	}

	/**
	 * Whether the order is recorded in the connected environment.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_recorded( $order ) {
		return '' !== (string) $order->get_meta( '_asizor_recorded_at' )
			&& Asizor_Connection::environment() === $order->get_meta( '_asizor_recorded_to' );
	}

	/**
	 * Marks the order recorded (the caller saves it).
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $origin live or backfill.
	 */
	public static function mark_recorded( $order, $origin ) {
		$order->update_meta_data( '_asizor_recorded_at', time() );
		$order->update_meta_data( '_asizor_recorded_to', Asizor_Connection::environment() );
		$order->update_meta_data( '_asizor_origin', $origin );
		$order->delete_meta_data( '_asizor_record_skipped' );
	}

	/**
	 * Saves an order without triggering a re-record.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function save( $order ) {
		self::$saving = true;
		try {
			$order->save();
		} finally {
			self::$saving = false;
		}
	}

	/**
	 * HTTP status carried by an API error (0 when none).
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	public static function status( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Seconds to wait before a retry attempt (the server's Retry-After when it asks for longer).
	 *
	 * @param int      $attempt Attempt about to be scheduled (1..5).
	 * @param WP_Error $error   Error.
	 * @return int
	 */
	public static function backoff( $attempt, $error ) {
		$data  = $error->get_error_data();
		$retry = is_array( $data ) && isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 0;
		return max( self::BACKOFF[ $attempt ], $retry );
	}

	/**
	 * Pauses recording while the site guard reports a Production address mismatch.
	 *
	 * @param WC_Order $order Order.
	 * @return bool True when the call may go out.
	 */
	private static function guard( $order ) {
		if ( Asizor_Site_Guard::allows( Asizor_Connection::environment() ) ) {
			return true;
		}
		$order->update_meta_data( '_asizor_record_skipped', 'site_mismatch' );
		self::save( $order );
		return false;
	}

	/**
	 * Handles an API result: retries with backoff, or leaves an order note on a terminal failure.
	 *
	 * @param array|WP_Error $result  API result.
	 * @param WC_Order       $order   Order.
	 * @param string         $hook    Scheduled action to retry.
	 * @param array          $args    Its arguments (without the attempt).
	 * @param int            $attempt Attempt that just ran.
	 * @return bool True when the result was an error.
	 */
	private static function handle_error( $result, $order, $hook, array $args, $attempt ) {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}
		if ( 'asizor_site_mismatch' === $result->get_error_code() ) {
			$order->update_meta_data( '_asizor_record_skipped', 'site_mismatch' );
			self::save( $order );
			return true;
		}
		$next = (int) $attempt + 1;
		if ( in_array( $result->get_error_code(), self::RETRYABLE, true ) ) {
			if ( $next <= 5 ) {
				as_schedule_single_action( time() + self::backoff( $next, $result ), $hook, array_merge( $args, array( 'attempt' => $next ) ), self::GROUP );
				return true;
			}
			$order->add_order_note( __( "Asizor couldn't record this order; it will be included next time the order changes.", 'asizor-sales-tax' ) );
			self::save( $order );
			return true;
		}
		$data    = $result->get_error_data();
		$message = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : $result->get_error_message();
		$order->add_order_note(
			sprintf(
				/* translators: %s: the reason Asizor gave. */
				__( 'Asizor did not record this order: %s', 'asizor-sales-tax' ),
				sanitize_text_field( $message )
			)
		);
		self::save( $order );
		return true;
	}

	/**
	 * Enqueues an async action once (no duplicate while one with the same arguments is pending).
	 *
	 * @param string $hook Hook.
	 * @param array  $args Arguments.
	 */
	private static function enqueue( $hook, array $args ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
			return;
		}
		as_enqueue_async_action( $hook, $args, self::GROUP );
	}
}
