<?php
/**
 * Asizor_Cache: canonical key, fresh transient + memo, capped last-good store.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-category-map.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-cart-request.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-cache.php';

/**
 * Tests for Asizor_Cache.
 */
class CacheTest extends TestCase {

	private $options;
	private $transients;
	private $memo;
	private $transient_reads;
	private $autoload;

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		$this->options         = array();
		$this->transients      = array();
		$this->memo            = array();
		$this->transient_reads = 0;
		$this->autoload        = null;
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				$this->options[ $name ] = $value;
				$this->autoload         = $autoload;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $k ) {
				++$this->transient_reads;
				return isset( $this->transients[ $k ] ) ? $this->transients[ $k ][0] : false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl ) {
				$this->transients[ $k ] = array( $v, $ttl );
				return true;
			}
		);
		Functions\when( 'wp_cache_get' )->alias(
			function ( $k, $group ) {
				return isset( $this->memo[ $group ][ $k ] ) ? $this->memo[ $group ][ $k ] : false;
			}
		);
		Functions\when( 'wp_cache_set' )->alias(
			function ( $k, $v, $group ) {
				$this->memo[ $group ][ $k ] = $v;
				return true;
			}
		);
	}

	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}

	private function body() {
		return array(
			'address'         => array(
				'state'       => 'CO',
				'postal_code' => '80202',
				'country'     => 'US',
			),
			'lines'           => array(
				array(
					'id'       => 'aaa',
					'amount'   => '40.00',
					'quantity' => 2,
					'taxable'  => true,
					'category' => 'clothing',
				),
			),
			'shipping_amount' => '5.00',
		);
	}

	private function key( $body, $ship_from = array( 'postal_code' => '80301' ), $date = '2026-12-12' ) {
		return Asizor_Cache::key( $body, $ship_from, $date );
	}

	public function test_key_shape_and_key_order_independence() {
		$key = $this->key( $this->body() );
		$this->assertMatchesRegularExpression( '/^asizor_cart_[0-9a-f]{40}$/', $key );

		$shuffled            = array_reverse( $this->body(), true );
		$shuffled['address'] = array_reverse( $shuffled['address'], true );
		$shuffled['lines'][0] = array_reverse( $shuffled['lines'][0], true );
		$this->assertSame( $key, $this->key( $shuffled ) );
	}

	public function test_tax_relevant_changes_change_the_key() {
		$base = $this->key( $this->body() );
		$mut  = array(
			'quantity' => array( 'lines', 0, 'quantity', 3 ),
			'amount'   => array( 'lines', 0, 'amount', '41.00' ),
			'category' => array( 'lines', 0, 'category', 'books' ),
			'taxable'  => array( 'lines', 0, 'taxable', false ),
			'zip'      => array( 'address', null, 'postal_code', '80203' ),
		);
		foreach ( $mut as $label => $m ) {
			$body = $this->body();
			if ( null === $m[1] ) {
				$body[ $m[0] ][ $m[2] ] = $m[3];
			} else {
				$body[ $m[0] ][ $m[1] ][ $m[2] ] = $m[3];
			}
			$this->assertNotSame( $base, $this->key( $body ), $label );
		}
		$body                    = $this->body();
		$body['shipping_amount'] = '6.00';
		$this->assertNotSame( $base, $this->key( $body ), 'shipping' );
		$body                   = $this->body();
		$body['exemption_code'] = 'resale';
		$this->assertNotSame( $base, $this->key( $body ), 'exemption' );
		$this->assertNotSame( $base, $this->key( $this->body(), array( 'postal_code' => '80302' ) ), 'ship_from' );
		$this->assertNotSame( $base, $this->key( $this->body(), array( 'postal_code' => '80301' ), '2026-12-13' ), 'date' );
	}

	public function test_no_change_cart_edit_gives_the_same_key() {
		// A product rename or other non-tax edit leaves the request body, and so the key, unchanged.
		$this->assertSame( $this->key( $this->body() ), $this->key( $this->body() ) );
	}

	public function test_defaults_read_ship_from_settings_and_today() {
		$this->options['asizor_settings'] = array(
			'ship_from' => array(
				'line1'       => ' 1 Pearl  St ',
				'state'       => 'co',
				'postal_code' => '80301',
				'country'     => 'US',
			),
		);
		$normalized = array(
			'line1'       => '1 Pearl St',
			'state'       => 'CO',
			'postal_code' => '80301',
			'country'     => 'US',
		);
		$this->assertSame( $this->key( $this->body(), $normalized, gmdate( 'Y-m-d' ) ), Asizor_Cache::key( $this->body() ) );
	}

	public function test_fresh_round_trip_six_hours_and_memo() {
		$this->assertNull( Asizor_Cache::get_fresh( 'asizor_cart_x' ) );
		Asizor_Cache::set_fresh( 'asizor_cart_x', array( 'totals' => array( 'tax' => '4.12' ) ) );

		$this->assertSame( 6 * 3600, $this->transients['asizor_cart_x'][1] );
		$this->memo = array(); // New request.
		$reads      = $this->transient_reads;
		Asizor_Cache::get_fresh( 'asizor_cart_x' );
		Asizor_Cache::get_fresh( 'asizor_cart_x' );
		$this->assertSame( array( 'totals' => array( 'tax' => '4.12' ) ), Asizor_Cache::get_fresh( 'asizor_cart_x' ) );
		$this->assertSame( $reads + 1, $this->transient_reads );
	}

	public function test_errors_are_never_cached() {
		Asizor_Cache::set_fresh( 'asizor_cart_x', null );
		Asizor_Cache::remember_good( 'asizor_cart_x', 'error' );
		$this->assertSame( array(), $this->transients );
		$this->assertArrayNotHasKey( 'asizor_last_good', $this->options );
	}

	public function test_last_good_is_an_unautoloaded_option() {
		$this->assertNull( Asizor_Cache::last_good( 'k1' ) );
		Asizor_Cache::remember_good( 'k1', array( 'tax' => '1.00' ) );

		$this->assertSame( array( 'tax' => '1.00' ), Asizor_Cache::last_good( 'k1' ) );
		$this->assertFalse( $this->autoload );
		$this->assertIsInt( $this->options['asizor_last_good']['k1']['stored_at'] );
	}

	public function test_last_good_caps_at_200_evicting_the_oldest() {
		$entries = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$entries[ "k{$i}" ] = array(
				'stored_at' => 1000 + $i,
				'response'  => array( 'n' => $i ),
			);
		}
		$entries['k0']['stored_at']        = 5000; // k0 refreshed recently; k1 is now the oldest.
		$this->options['asizor_last_good'] = $entries;

		Asizor_Cache::remember_good( 'new', array( 'n' => 'new' ) );

		$this->assertCount( 200, $this->options['asizor_last_good'] );
		$this->assertNull( Asizor_Cache::last_good( 'k1' ) );
		$this->assertSame( array( 'n' => 0 ), Asizor_Cache::last_good( 'k0' ) );
		$this->assertSame( array( 'n' => 'new' ), Asizor_Cache::last_good( 'new' ) );
	}

	public function test_same_second_ties_keep_the_newest_write() {
		$now     = time();
		$entries = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$entries[ "k{$i}" ] = array(
				'stored_at' => $now,
				'response'  => array( 'n' => $i ),
			);
		}
		$this->options['asizor_last_good'] = $entries;

		Asizor_Cache::remember_good( 'new', array( 'n' => 'new' ) );

		$this->assertSame( array( 'n' => 'new' ), Asizor_Cache::last_good( 'new' ) );
		$this->assertCount( 200, $this->options['asizor_last_good'] );
	}
}
