<?php
/**
 * WP-CLI commands: wp asizor latency, wp asizor status.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Measures checkout-call latency from this host and shows the connection state.
 */
final class Asizor_CLI {

	/**
	 * Measures real round trips of the cart calculation call through the WordPress HTTP API.
	 *
	 * Prints count, errors, p50/p95/p99 in ms and the share of calls above 1.0, 1.5 and 2.0 s.
	 * Each call may take up to 10 s, so slow answers are measured rather than cut off.
	 *
	 * ## OPTIONS
	 *
	 * [--n=<count>]
	 * : Number of requests.
	 * ---
	 * default: 200
	 * ---
	 *
	 * [--api-url=<base>]
	 * : API base URL (without /v1). Used with --api-key. (Not --url: that is WP-CLI's global site URL.)
	 *
	 * [--api-key=<key>]
	 * : Send this API key instead of the store connection, to measure an API without connecting.
	 *
	 * ## EXAMPLES
	 *
	 *     wp asizor latency --n=200
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function latency( $args, $assoc_args ) {
		$n   = isset( $assoc_args['n'] ) ? max( 1, (int) $assoc_args['n'] ) : 200;
		$key = isset( $assoc_args['api-key'] ) ? (string) $assoc_args['api-key'] : '';
		if ( '' !== $key && empty( $assoc_args['api-url'] ) ) {
			WP_CLI::error( '--api-key needs --api-url.' );
		}
		if ( '' === $key && 'connected' !== Asizor_Connection::state() ) {
			WP_CLI::error( 'Connect the store first, or pass --api-url and --api-key.' );
		}
		$base   = '' !== $key ? untrailingslashit( (string) $assoc_args['api-url'] ) : '';
		$ms     = array();
		$errors = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$start  = hrtime( true );
			$result = '' !== $key
				? Asizor_Api_Client::send( 'POST', $base . '/v1/tax/sales/cart', self::sample_cart(), 10, array( 'x-api-key' => $key ) )
				: Asizor_Api_Client::request( 'POST', '/v1/tax/sales/cart', self::sample_cart(), 'admin' );
			$ms[]   = ( hrtime( true ) - $start ) / 1e6;
			if ( is_wp_error( $result ) ) {
				++$errors;
			}
		}
		$s = self::summarize( $ms, $errors );
		WP_CLI::line( sprintf( 'count %d  errors %d', $s['count'], $s['errors'] ) );
		WP_CLI::line( sprintf( 'p50 %.0f ms  p95 %.0f ms  p99 %.0f ms', $s['p50'], $s['p95'], $s['p99'] ) );
		WP_CLI::line( sprintf( 'over 1.0 s %.1f%%  over 1.5 s %.1f%%  over 2.0 s %.1f%%', $s['over_1000'], $s['over_1500'], $s['over_2000'] ) );
	}

	/**
	 * Shows the connection state (never tokens).
	 */
	public function status() {
		$connection = Asizor_Connection::get();
		WP_CLI::line( 'state: ' . Asizor_Connection::state() );
		WP_CLI::line( 'environment: ' . Asizor_Connection::environment() );
		WP_CLI::line( 'store: ' . ( isset( $connection['site_host'] ) ? $connection['site_host'] : '-' ) );
		WP_CLI::line( 'this site: ' . Asizor_Site_Guard::current_host() );
	}

	/**
	 * Latency statistics: nearest-rank percentiles and percentage of samples above each threshold.
	 *
	 * @param float[] $ms     Wall times in ms (errors included: a timeout is a slow checkout too).
	 * @param int     $errors Failed calls.
	 * @return array
	 */
	public static function summarize( array $ms, $errors ) {
		sort( $ms );
		$n    = count( $ms );
		$rank = function ( $p ) use ( $ms, $n ) {
			return $n ? (float) $ms[ (int) max( 0, ceil( $p / 100 * $n ) - 1 ) ] : 0.0;
		};
		$over = function ( $limit ) use ( $ms, $n ) {
			if ( ! $n ) {
				return 0.0;
			}
			$count = count(
				array_filter(
					$ms,
					function ( $v ) use ( $limit ) {
						return $v > $limit;
					}
				)
			);
			return round( 100 * $count / $n, 1 );
		};
		return array(
			'count'     => $n,
			'errors'    => (int) $errors,
			'p50'       => $rank( 50 ),
			'p95'       => $rank( 95 ),
			'p99'       => $rank( 99 ),
			'over_1000' => $over( 1000 ),
			'over_1500' => $over( 1500 ),
			'over_2000' => $over( 2000 ),
		);
	}

	/**
	 * A fixed two-line cart shipped to a Denver, CO address.
	 *
	 * @return array
	 */
	private static function sample_cart() {
		return array(
			'address'         => array(
				'line1'       => '1437 Bannock St',
				'city'        => 'Denver',
				'state'       => 'CO',
				'postal_code' => '80202',
				'country'     => 'US',
			),
			'nexus_states'    => array( 'CO' ),
			'lines'           => array(
				array(
					'id'       => 'li_1',
					'amount'   => '40.00',
					'quantity' => 2,
				),
				array(
					'id'       => 'li_2',
					'amount'   => '25.50',
					'quantity' => 1,
				),
			),
			'shipping_amount' => '5.00',
		);
	}
}
