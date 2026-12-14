<?php
/**
 * Asizor_Rate_Rows: upsert key, memoisation, ownership-scoped delete.
 *
 * @package Asizor_Sales_Tax
 */

use Brain\Monkey;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-rate-rows.php';

/**
 * In-memory stand-in for the woocommerce_tax_rates table.
 */
class Asizor_Fake_Wpdb {
	/**
	 * Table prefix.
	 *
	 * @var string
	 */
	public $prefix = 'wp_';

	/**
	 * Rows by id.
	 *
	 * @var array
	 */
	public $rows = array();

	/**
	 * Last insert id.
	 *
	 * @var int
	 */
	public $insert_id = 0;

	/**
	 * Number of SELECTs run.
	 *
	 * @var int
	 */
	public $selects = 0;

	/**
	 * Queries passed to query().
	 *
	 * @var string[]
	 */
	public $queries = array();

	/**
	 * Arguments of the last prepare().
	 *
	 * @var array
	 */
	private $last_args = array();

	public function prepare( $sql, ...$args ) {
		$this->last_args = $args;
		return $sql;
	}

	public function get_row( $sql ) {
		++$this->selects;
		list( $state, $name, $rate, $class ) = $this->last_args;
		foreach ( $this->rows as $id => $row ) {
			if ( 'US' === $row['tax_rate_country'] && $state === $row['tax_rate_state'] && $name === $row['tax_rate_name']
				&& $rate === $row['tax_rate'] && $class === $row['tax_rate_class'] ) {
				return (object) array(
					'tax_rate_id'       => $id,
					'tax_rate_priority' => $row['tax_rate_priority'],
				);
			}
		}
		return null;
	}

	public function insert( $table, $data ) {
		$this->insert_id                = count( $this->rows ) + 1;
		$this->rows[ $this->insert_id ] = $data;
		return 1;
	}

	public function update( $table, $data, $where ) {
		$this->rows[ $where['tax_rate_id'] ] = array_merge( $this->rows[ $where['tax_rate_id'] ], $data );
		return 1;
	}

	public function query( $sql ) {
		$this->queries[] = array( $sql, $this->last_args );
		return 2;
	}
}

/**
 * Tests for Asizor_Rate_Rows.
 */
class RateRowsTest extends TestCase {

	/**
	 * Object cache stand-in.
	 *
	 * @var array
	 */
	private $cache = array();

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		$GLOBALS['wpdb'] = new Asizor_Fake_Wpdb();
		$this->cache     = array();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'absint' )->alias(
			function ( $v ) {
				return abs( (int) $v );
			}
		);
		Functions\when( 'wp_cache_get' )->alias(
			function ( $key, $group ) {
				return isset( $this->cache[ $group ][ $key ] ) ? $this->cache[ $group ][ $key ] : false;
			}
		);
		Functions\when( 'wp_cache_set' )->alias(
			function ( $key, $value, $group ) {
				$this->cache[ $group ][ $key ] = $value;
				return true;
			}
		);
		WC_Cache_Helper::$invalidated = array();
	}

	protected function tear_down() {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tear_down();
	}

	public function test_inserts_one_row_per_label_and_rate_in_the_asizor_class() {
		$state = Asizor_Rate_Rows::ensure_row( 'co', 'Colorado State', '2.9', 1 );
		$city  = Asizor_Rate_Rows::ensure_row( 'CO', 'Denver City', '4.81', 3 );

		$this->assertNotSame( $state, $city );
		$row = $GLOBALS['wpdb']->rows[ $state ];
		$this->assertSame( 'CO', $row['tax_rate_state'] );
		$this->assertSame( '2.9000', $row['tax_rate'] );
		$this->assertSame( 'Colorado State', $row['tax_rate_name'] );
		$this->assertSame( 'asizor-sales-tax', $row['tax_rate_class'] );
		$this->assertSame( 0, $row['tax_rate_compound'] );
		$this->assertSame( 1, $row['tax_rate_shipping'] );
		$this->assertSame( array( 'taxes', 'taxes' ), WC_Cache_Helper::$invalidated );
	}

	public function test_same_key_reuses_the_row_and_a_rate_change_adds_one() {
		$first = Asizor_Rate_Rows::ensure_row( 'CO', 'Denver City', '4.81', 3 );
		$this->cache = array(); // A later request: no memo, found by SELECT.

		$this->assertSame( $first, Asizor_Rate_Rows::ensure_row( 'CO', 'Denver City', '4.8100', 3 ) );
		$this->assertNotSame( $first, Asizor_Rate_Rows::ensure_row( 'CO', 'Denver City', '4.91', 3 ) );
		$this->assertCount( 2, $GLOBALS['wpdb']->rows );
	}

	public function test_memoises_within_a_request() {
		Asizor_Rate_Rows::ensure_row( 'CO', 'Colorado State', '2.9', 1 );
		Asizor_Rate_Rows::ensure_row( 'CO', 'Colorado State', '2.9', 1 );
		Asizor_Rate_Rows::ensure_row( 'CO', 'Colorado State', '2.90', 1 );

		$this->assertSame( 1, $GLOBALS['wpdb']->selects );
	}

	public function test_priority_change_updates_the_existing_row() {
		$id          = Asizor_Rate_Rows::ensure_row( 'CO', 'Denver City', '4.81', 3 );
		$this->cache = array();

		$this->assertSame( $id, Asizor_Rate_Rows::ensure_row( 'CO', 'Denver City', '4.81', 4 ) );
		$this->assertSame( 4, $GLOBALS['wpdb']->rows[ $id ]['tax_rate_priority'] );
	}

	public function test_delete_all_is_scoped_to_the_asizor_class() {
		Functions\when( 'wp_cache_supports' )->justReturn( false );

		$this->assertSame( 2, Asizor_Rate_Rows::delete_all() );
		foreach ( $GLOBALS['wpdb']->queries as $query ) {
			$this->assertStringContainsString( 'tax_rate_class = %s', $query[0] );
			$this->assertSame( array( 'asizor-sales-tax' ), $query[1] );
		}
		$this->assertCount( 2, $GLOBALS['wpdb']->queries );
	}
}
