<?php
/**
 * Jobs' statements about a customer's house, a logged repair, what was added lately, and the paper kept here: the ones that
 * compare a number with the text of a reference, take a day apart, or write the same row twice.
 *
 * @package Zorderz\Tests
 */

final class StatementsJobsHomesTest extends ZDZ_Database_Case {

	/** @var int an administrator */
	private $boss;

	public function set_up() {
		parent::set_up();
		self::forget();
		$this->boss = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Morgan Example' ) );
	}

	public function tear_down() {
		self::forget();
		parent::tear_down();
	}

	private static function forget(): void {
		foreach ( array( 'ZJOB_Project_Locate', 'ZJOB_Photo_Relevance', 'ZJOB_Media', 'ZJOB_Project_Media', 'ZJOB_Part_Homes', 'ZJOB_Repair_Log' ) as $class ) {
			$class::flush_memo();
		}
	}

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $ago );
	}

	/** An estimate and its Project. */
	private function quote( string $street, array $more = array() ): array {
		$e = $this->put( 'zest_estimates', $more + array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => self::utc( 86400 * 20 ), 'customer_name' => 'Alex Reed', 'customer_street' => $street, 'customer_city' => 'Springfield', 'customer_zip' => '62701', 'billing_cust_id' => '77' ) );
		$p = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e, 'created_by' => $this->boss ) );
		ZJOB_Project_Locate::refresh( $p );
		return array( $e, $p );
	}

	private function photo( int $uid, string $at, array $more = array() ): int {
		return $this->put( 'zdz_user_media', $more + array( 'user_id' => $uid, 'media_type' => 'photo', 'filename' => 'a.jpg', 'file_url' => 'https://example.com/a.jpg', 'source_app' => 'zdz-camera', 'privacy' => 'private', 'created_at' => $at, 'updated_at' => $at, 'captured_at' => $at ) );
	}

	public function test_one_customers_projects_places_and_invoices(): void {
		global $wpdb;
		add_filter( 'zjob_project_client', $by_estimate = static function ( $c, $pid ) use ( $wpdb ) {
			$e = ZJOB_Project_Refs::all( (string) $pid, 'estimate' );
			return $e ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT billing_cust_id FROM {$wpdb->prefix}zest_estimates WHERE id = %d", (int) $e[0] ) ) : $c;
		}, 5, 2 );
		list( $e1, $a ) = $this->quote( '12 Example Street', array( 'doc_number' => '1001' ) );
		list( , $b )    = $this->quote( '12 Example St', array( 'doc_number' => '1002' ) );
		list( , $c )    = $this->quote( '80 Example Avenue', array( 'doc_number' => '1003' ) );
		$this->quote( '12 Example Street', array( 'doc_number' => '1004', 'billing_cust_id' => '78' ) );
		$this->put( 'zest_invoices', array( 'invoice_number' => 'INV-9', 'source_estimate_id' => $e1, 'customer_zip' => '62701', 'total_amount' => 500, 'amount_paid' => 200, 'status' => 'sent', 'doc_date' => '2026-10-02', 'items_json' => '[]', 'notes' => '', 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
		wp_set_current_user( $this->boss );
		$see  = static function ( string $pid ): ?array {
			self::forget();
			return ZJOB_Part_Homes::detail( Zjob_Project::get( $pid ), array(), get_current_user_id(), array() );
		};
		$d    = $see( $a );
		$tabs = array_column( $d['tabs'], 'id' );
		sort( $tabs );
		$want = array( $a, $b );
		sort( $want );
		$this->assertSame( $want, $tabs, 'the same customer at the same street; not another customer there' );
		$this->assertContains( 'Estimate 1001', array_column( $d['tabs'], 'name' ) );
		$this->assertSame( array( $c ), array_column( $d['places'], 'id' ) );
		$this->assertSame( array( 'INV-9' ), array_column( (array) $d['invoices'], 'number' ) );

		$this->assertTrue( ZJOB_Part_Homes::split( $b, true, $this->boss ) );
		$this->assertTrue( ZJOB_Part_Homes::split( $b, true, $this->boss ), 'a second press' );
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Part_Homes::table() ) );
		$this->assertSame( array(), $see( $a )['tabs'] );
		$this->assertTrue( $see( $b )['split'] );
		$this->assertTrue( ZJOB_Part_Homes::split( $b, false, $this->boss ) );
		$this->assertTrue( ZJOB_Part_Homes::split( $b, false, $this->boss ) );
		$this->assertCount( 2, $see( $a )['tabs'] );
		remove_filter( 'zjob_project_client', $by_estimate, 5 );
	}

	public function test_a_repair_is_kept_and_joined(): void {
		update_option( ZJOB_Repair_Log::OPTION, 1 );
		$this->assertTrue( ZJOB_Repair_Log::current(), 'the table has every column' );
		$today = substr( (string) current_time( 'mysql' ), 0, 10 );
		$mine  = $this->photo( $this->boss, $today . ' 00:00:00' );
		$this->photo( $this->boss, gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) - 86400 ) . ' 23:59:59' );
		wp_set_current_user( $this->boss );
		$this->assertSame( array( $mine ), array_column( ZJOB_Repair_Log::photos_today( $this->boss )['photos'], 'media_id' ), 'from the first second of the day' );
		list( , $home ) = $this->quote( '12 Example Street' );
		$in  = array( 'media_ids' => array( $mine ), 'street' => '12 Example St, Springfield', 'customer' => 'Alex Reed', 'what' => "It's 100% loose", 'token' => 'abcdefgh0001' );
		$one = ZJOB_Repair_Log::log_photos( $this->boss, $in );
		$this->assertIsArray( $one );
		$this->assertSame( $one, ZJOB_Repair_Log::log_photos( $this->boss, $in ), 'the same press sent twice' );
		$rec = ZJOB_Repair_Log::records( array( $one['project_id'], $home ) );
		$this->assertSame( array( $one['project_id'] ), array_map( 'strval', array_keys( $rec ) ) );
		$this->assertSame( "It's 100% loose", $rec[ $one['project_id'] ]['said'] );
		self::forget();
		$this->assertNotSame( '', ZJOB_Repair_Log::photos_today( $this->boss )['photos'][0]['on'], 'the photo says which repair it is on' );
		$this->assertContains( $home, array_column( ZJOB_Repair_Log::join_options( $one['project_id'], $rec[ $one['project_id'] ] ), 'id' ) );
		$this->assertTrue( ZJOB_Repair_Log::join( $one['project_id'], $home, $this->boss ) );
		$this->assertTrue( ZJOB_Repair_Log::join( $one['project_id'], $home, $this->boss ), 'a second press changes no row, and is no failure' );
		$this->assertSame( array( $one['project_id'] => $home ), ZJOB_Repair_Log::joined() );
	}

	public function test_what_was_added_lately(): void {
		$other = self::factory()->user->create( array( 'role' => 'subscriber', 'display_name' => 'Sam Example' ) );
		$old   = $this->photo( $other, self::utc( 7200 ) );
		$new   = $this->photo( $this->boss, self::utc( 3600 ) );
		wp_set_current_user( $this->boss );
		$all = ZJOB_Part_Activity::recent( $this->boss );
		$this->assertSame( array( $new, $old ), array_column( $all['items'], 'media_id' ) );
		$this->assertSame( array( 'Morgan Example', 'Sam Example' ), array_column( $all['people'], 'name' ), 'who added something last comes first' );
		$this->assertSame( array( $old ), array_column( ZJOB_Part_Activity::recent( $this->boss, $other )['items'], 'media_id' ) );
		wp_set_current_user( $other );
		$this->assertSame( array( $old ), array_column( ZJOB_Part_Activity::recent( $other, $this->boss )['items'], 'media_id' ), 'their own, whatever is asked' );
	}

	public function test_the_paper_kept_here(): void {
		$long = self::utc( 86400 * 200 );
		list( $a )    = $this->quote( '1 Example Lane', array( 'doc_number' => '1', 'status' => 'accepted' ) );
		list( $b )    = $this->quote( '2 Example Lane', array( 'doc_number' => '2', 'status' => 'accepted', 'created_at' => $long, 'accepted_at' => self::utc( 60 ) ) );
		$this->quote( '3 Example Lane', array( 'doc_number' => '3', 'status' => 'accepted', 'created_at' => $long, 'accepted_at' => $long ) );
		$this->quote( '4 Example Lane', array( 'doc_number' => '4', 'status' => 'sent' ) );
		$i = $this->put( 'zest_invoices', array( 'invoice_number' => 'INV-1', 'source_estimate_id' => $a, 'status' => 'sent', 'items_json' => '[]', 'notes' => '', 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
		$this->assertSame( array( $b, $a ), array_column( ZJOB_Paperwork::read_estimates( 50 ), 'id' ), 'said yes to, written or accepted lately' );
		$this->assertSame( array( array( $i, $a ) ), array_map( static function ( $d ) { return array( $d['id'], $d['from'] ); }, ZJOB_Paperwork::read_invoices( 50 ) ) );
	}
}
