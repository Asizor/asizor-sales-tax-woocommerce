<?php
/**
 * Asizor_Store_Status: cached GET /v1/store/status with a stale fallback.
 *
 * @package Asizor_Sales_Tax
 */

/**
 * Tests for Asizor_Store_Status.
 */
class StoreStatusTest extends WpTestCase {

	protected function set_up() {
		parent::set_up();
		$this->connect();
	}

	private function status_body() {
		return array(
			'organization' => array(
				'id'   => 'org-1',
				'name' => 'Shop',
			),
			'calculation'  => array(
				'state'       => 'ok',
				'upgrade_url' => null,
			),
			'nexus'        => array( 'states' => array() ),
		);
	}

	public function test_miss_fetches_with_the_admin_context_and_caches_for_15_minutes() {
		$this->responses[] = $this->json_response( 200, $this->status_body() );

		$status = Asizor_Store_Status::get();

		$this->assertSame( 'org-1', $status['organization']['id'] );
		$this->assertFalse( $status['stale'] );
		$this->assertCount( 1, $this->http );
		list( $method, $url, $args ) = $this->http[0];
		$this->assertSame( 'GET', $method );
		$this->assertSame( 'https://api.asizor.com/v1/store/status', $url );
		$this->assertSame( 10.0, $args['timeout'] ); // The admin context.
		$this->assertSame( 900, $this->transients['asizor_store_status'][1] );
		$this->assertFalse( $this->autoload['asizor_last_status'] ); // Never autoloaded.

		// Second read is served from the transient.
		$this->assertSame( 'org-1', Asizor_Store_Status::get()['organization']['id'] );
		$this->assertCount( 1, $this->http );
	}

	public function test_api_error_returns_the_last_status_flagged_stale() {
		$this->options['asizor_last_status'] = array(
			'status'     => $this->status_body(),
			'fetched_at' => 1700000000,
		);
		$this->responses[]                   = $this->json_response( 503, array( 'error' => array( 'code' => 'unavailable' ) ) );

		$status = Asizor_Store_Status::get();

		$this->assertTrue( $status['stale'] );
		$this->assertSame( 1700000000, $status['fetched_at'] );
		$this->assertSame( 'org-1', $status['organization']['id'] );
	}

	public function test_api_error_with_nothing_stored_returns_null_and_backs_off() {
		$this->assertNull( Asizor_Store_Status::get() );
		$this->assertNull( Asizor_Store_Status::get() );
		$this->assertCount( 1, $this->http ); // The failure is remembered for 5 minutes.
		$this->assertSame( 300, $this->transients['asizor_store_status'][1] );
	}

	public function test_flush_forgets_the_cached_status() {
		$this->responses[] = $this->json_response( 200, $this->status_body() );
		Asizor_Store_Status::get();
		Asizor_Store_Status::flush();
		$this->assertArrayNotHasKey( 'asizor_store_status', $this->transients );
	}
}
