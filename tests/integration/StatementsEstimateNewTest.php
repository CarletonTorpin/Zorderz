<?php
/**
 * The statements of New estimate, against a real database: a reading in the queue, found again by its press, taken once,
 * kept, noticed when it stopped, one after the other in its group, and cleared away; and which estimates of a customer still
 * wait for their prices.
 *
 * @package Zorderz\Tests
 */

final class StatementsEstimateNewTest extends ZDZ_Database_Case {

	const KEY = '0123456789abcdef0123456789abcdef';

	public function set_up() {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'nothing_leaves' ), 1 );   // the worker is called by a request of the site's own
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'nothing_leaves' ), 1 );
		parent::tear_down();
	}

	public function nothing_leaves() {
		return new WP_Error( 'off', 'No request in a test.' );
	}

	private function job( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zest_parse_jobs WHERE id = %d", $id ), ARRAY_A );
	}

	private function set( int $id, array $to ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'zest_parse_jobs', $to, array( 'id' => $id ) );
	}

	private function ago( int $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', (int) strtotime( current_time( 'mysql' ) . ' UTC' ) - $seconds );
	}

	private function read( int $uid, array $more = array(), string $key = '' ): int {
		$id = ZEST_Readings::put( $uid, "two lamps, 1/2\" black\nfor Morgan's house", array(), $more + array( 'user_id' => $uid ), $key )['id'];
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private function done( int $id ): int {
		$this->set( $id, array( 'status' => 'done', 'result_json' => (string) wp_json_encode( array( 'ok' => true, 'estimate' => array( 'customer' => array( 'name' => 'Morgan Example' ), 'line_items' => array( array( 'description' => 'Lamp', 'quantity' => 2, 'unit_price' => 40 ) ) ), 'rejected' => array() ) ) ) );
		return $id;
	}

	public function test_a_press_finds_its_reading_again_and_only_its_own(): void {
		$alex = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$sam  = $this->person( 'Sam Hill', 'zdz_sales', 'SH' );
		$id   = $this->read( $alex, array(), self::KEY );
		$this->assertSame( array( 'id' => $id, 'new' => false ), ZEST_Readings::put( $alex, 'two lamps', array(), array(), self::KEY ) );
		$this->assertNotSame( $id, ZEST_Readings::put( $sam, 'two lamps', array(), array(), self::KEY )['id'], 'the same letters of somebody else are another press' );
		$this->assertNotSame( $id, $this->read( $alex ), 'without a key every one is new' );
		$this->assertSame( "two lamps, 1/2\" black\nfor Morgan's house", $this->job( $id )['input_text'] );
		$this->assertNull( ZEST_Readings::one( $id, $sam ) );
		$this->assertSame( (string) $id, (string) ZEST_Readings::one( $id, $alex )['id'] );
	}

	public function test_one_reading_is_taken_by_one_press(): void {
		$alex = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$id   = $this->done( $this->read( $alex ) );
		$this->assertTrue( ZEST_Readings::keep( $id, $alex, array( 'line_items' => array( array( 'description' => 'Lamp', 'quantity' => 3, 'unit_price' => 40 ) ) ) ) );
		$this->assertSame( 'yours', ZEST_Readings::claim( $id, $alex )['state'] );
		$this->assertSame( 'busy', ZEST_Readings::claim( $id, $alex )['state'] );
		$this->assertFalse( ZEST_Readings::keep( $id, $alex, array( 'line_items' => array() ) ), 'nothing is changed under a press' );
		ZEST_Readings::back( $id, $alex );
		$this->assertSame( 'yours', ZEST_Readings::claim( $id, $alex )['state'], 'nothing was made: it can be pressed again' );
		ZEST_Readings::has_row( $id, $alex, 41 );
		ZEST_Readings::made( $id, $alex, 41 );
		$this->assertSame( array( 'state' => 'made', 'row' => 41 ), ZEST_Readings::claim( $id, $alex ) );
		$this->assertSame( array(), ZEST_Readings::mine( $alex ) );
		$this->assertSame( 3, json_decode( $this->job( $id )['result_json'], true )['estimate']['line_items'][0]['quantity'] );
	}

	public function test_what_nobody_works_on_any_more_is_noticed_and_what_is_old_goes(): void {
		$alex = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$run  = $this->read( $alex );
		$this->set( $run, array( 'status' => 'running', 'updated_at' => $this->ago( 2000 ) ) );
		$half = $this->done( $this->read( $alex ) );
		$this->set( $half, array( 'status' => 'making', 'updated_at' => $this->ago( 2000 ) ) );
		$old = $this->done( $this->read( $alex ) );
		$this->set( $old, array( 'created_at' => $this->ago( 8 * 86400 ) ) );
		$this->assertSame( array( array( $half, 'done' ), array( $run, 'error' ) ), array_map( static function ( $r ) { return array( $r['job'], $r['status'] ); }, ZEST_Readings::mine( $alex ) ) );
		ZEST_Background::cleanup_stale();
		$this->assertSame( array(), $this->job( $old ) );
		$this->assertNotSame( array(), $this->job( $half ) );
	}

	public function test_an_update_closes_what_was_read_before_it_and_nothing_else(): void {
		$alex = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$old  = $this->done( $this->read( $alex ) );
		$new  = $this->done( $this->read( $alex, array(), self::KEY ) );
		$file = $this->done( $this->read( $alex, array( 'mode' => 'import' ) ) );
		$test = $this->done( $this->read( $alex, array( '_pv_test' => 1 ) ) );
		ZEST_DB::close_old_readings( '1.32.0' );
		$this->assertSame( array( 'used', 'done', 'done', 'done' ), array( $this->job( $old )['status'], $this->job( $new )['status'], $this->job( $file )['status'], $this->job( $test )['status'] ) );
	}

	public function test_several_are_read_one_after_the_other(): void {
		$alex  = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$group = array( 'group' => 'abcdef0123456789' );
		$a     = $this->read( $alex, $group );
		$b     = $this->read( $alex, $group );
		$other = $this->read( $alex, array( 'group' => 'abcdef0123456780' ) );
		$this->assertSame( $a, ZEST_Readings::next_of( $alex, $group['group'] ) );
		$this->assertTrue( ZEST_Readings::its_turn( $other, $alex, 'abcdef0123456780' ), 'another group does not wait for this one' );
		$this->set( $a, array( 'status' => 'running', 'updated_at' => $this->ago( 5 ) ) );
		$this->assertSame( 0, ZEST_Readings::next_of( $alex, $group['group'] ), 'one at a time' );
		$this->set( $a, array( 'updated_at' => $this->ago( 2000 ) ) );
		$this->assertSame( $b, ZEST_Readings::next_of( $alex, $group['group'] ), 'one that died does not hold up the rest' );
		$this->assertSame( 0, ZEST_Readings::next_of( $alex, "x' OR 1=1" ) );
	}

	public function test_the_photos_of_a_group_that_are_on_an_estimate_already(): void {
		$alex   = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$jordan = $this->person( 'Jordan Lee', 'zdz_sales', 'JL' );
		$group  = 'abcdef0123456789';
		$has    = static function ( string $url, string $group ): array { return array( 'group' => $group, 'pool' => array( $url ), 'given' => array( $url ) ); };
		$this->set( $this->read( $alex, $has( 'https://example.com/a%b_c.jpg', $group ) ), array( 'status' => 'used' ) );
		$this->done( $this->read( $alex, $has( 'https://example.com/waits.jpg', $group ) ) );
		$this->set( $this->read( $alex, $has( 'https://example.com/other.jpg', 'abcdef0123456780' ) ), array( 'status' => 'used' ) );
		$this->set( $this->read( $jordan, $has( 'https://example.com/theirs.jpg', $group ) ), array( 'status' => 'used' ) );
		$made = new ReflectionMethod( 'ZEST_Reading_Photos', 'on_made' );
		$made->setAccessible( true );
		$this->assertSame( array( 'https://example.com/a%b_c.jpg' ), $made->invoke( null, $group, $alex ) );
		$this->assertSame( array(), $made->invoke( null, "x' OR 1=1", $alex ) );
	}

	public function test_which_estimates_of_a_customer_wait_for_their_prices(): void {
		$alex = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$put  = function ( array $more ) use ( $alex ): int {
			return $this->put( 'zest_estimates', $more + array( 'customer_name' => 'Morgan Example', 'customer_email' => 'morgan@example.com', 'billing_cust_id' => '77', 'items_json' => '[{"description":"Visit","unit_price":0,"quantity":1}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'doc_type' => 'estimate', 'status' => 'created', 'created_by' => $alex, 'salesperson' => 'AR', 'created_at' => $this->ago( 86400 ) ) );
		};
		$one  = $put( array( 'billing_doc_num' => '1001' ) );
		$put( array( 'billing_doc_num' => '1002', 'sent_at' => $this->ago( 60 ) ) );
		$put( array( 'billing_doc_num' => '1003', 'created_at' => $this->ago( 200 * 86400 ) ) );
		$put( array( 'billing_doc_num' => '1004', 'items_json' => '[{"description":"Lamp","unit_price":40,"quantity":1}]' ) );
		$put( array( 'billing_doc_num' => '1005', 'customer_email' => 'casey@example.com', 'billing_cust_id' => '78' ) );
		$this->assertSame( array( $one ), array_column( ZEST_Picked::waiting( $alex, array( 'client' => '77' ) ), 'id' ) );
		$this->assertSame( array( $one ), array_column( ZEST_Picked::waiting( $alex, array( 'email' => 'Morgan@Example.com' ) ), 'id' ) );
		$this->assertSame( array(), ZEST_Picked::waiting( $alex, array() ) );
	}
}
