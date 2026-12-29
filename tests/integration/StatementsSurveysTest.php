<?php
/**
 * The statements of Surveys that a person's work goes through: somebody left out, a note passed on and ended, a review
 * recorded, the pages and the batches of the list, a follow-up that waits, a sync's order.
 *
 * @package Zorderz\Tests
 */

final class StatementsSurveysTest extends ZDZ_Database_Case {

	private static function ago( int $seconds ): string {
		return wp_date( 'Y-m-d H:i:s', time() - $seconds );
	}

	private function follow_up( array $more = array() ): int {
		return $this->put( ZSV_DB::LEADS_TABLE, $more + array( 'batch_id' => 1, 'first_name' => 'Alex', 'last_name' => 'Example', 'email' => 'alex@example.com', 'created_at' => self::ago( 3600 ), 'operator_status' => 'not_contacted' ) );
	}

	private function row( int $id ): array {
		return (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . ZSV_DB::leads_table() . ' WHERE id = ' . $id, ARRAY_A );
	}

	private static function crm(): object {
		return new class() {
			public $leads = 0;
			public function rpc_call( $m, $p = array() ) { return null; }
			public function rpc_outcome( $m, $p = array(), $t = 30 ) { return array( 'ok' => false, 'result' => null, 'code' => 0, 'error' => '' ); }
			public function add_note( $a ) { return null; }
			public function get_activities( $q ) { return null; }
			public function get_lead( $id, $rev = '0' ) { return null; }
			public function create_lead( $p ) { return array( 'id' => 9000 + ++$this->leads ); }
			public function resolve_won_outcome() { return null; }
		};
	}

	public function test_somebody_left_out(): void {
		$m = new ZSV_Survey_Manager( new stdClass(), null );
		$a = $this->follow_up();
		$b = $this->follow_up( array( 'email' => 'jordan@example.com', 'first_name' => 'Jordan' ) );
		$this->assertSame( 'none', ZSV_Exclusions::state( 'Alex@Example.com' ) );
		$r = $m->exclude_customer_with_reason( array( 'wp_lead_id' => $a, 'reason' => 'Handled by phone', 'permanent' => false ) );
		$this->assertTrue( $r['ok'], $r['message'] );
		$this->assertSame( array( 'held', 'excluded', 'not_contacted' ), array( ZSV_Exclusions::state( 'alex@example.com' ), $this->row( $a )['operator_status'], $this->row( $b )['operator_status'] ) );
		$this->assertSame( 'Handled by phone', ZSV_Exclusions::reason( 'alex@example.com' ) );
		$GLOBALS['wpdb']->query( 'UPDATE ' . ZSV_DB::exclusions_table() . " SET created_at = '" . self::ago( 86400 * 900 ) . "'" );
		$this->assertSame( 'lapsed', ZSV_Exclusions::state( 'alex@example.com' ) );
		$this->assertSame( 'jordan@example.com', ZSV_Exclusions::address_of( 'Jordan  Example' ) );
		$this->follow_up( array( 'email' => 'other@example.com', 'first_name' => 'Jordan' ) );
		$this->assertSame( '', ZSV_Exclusions::address_of( 'jordan example' ), 'two people of one name' );
	}

	public function test_a_note_passed_on_and_ended(): void {
		$from = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Casey Example' ) );
		$to   = self::factory()->user->create( array( 'role' => 'editor', 'display_name' => 'Robin Example' ) );
		$memo = new ReflectionProperty( 'ZDZ_Party', 'memo' );   // the roster is kept for a request, and each test is one
		$memo->setAccessible( true );
		$memo->setValue( null, array() );
		$lead = $this->follow_up();
		$one  = ZSV_Tasks::forward( $lead, $from, $to, "Call them \u{1F6AA}", false, true, 'press-0001' );
		$this->assertArrayNotHasKey( 'error', $one );
		$this->assertSame( $one['id'], ZSV_Tasks::forward( $lead, $from, $to, 'Call them', false, true, 'press-0001' )['id'], 'the same press' );
		$this->assertSame( array( array( $one['id'], "Call them \u{1F6AA}", 'Alex Example' ) ), array_map( static function ( $t ) { return array( $t['id'], $t['text'], $t['customer'] ); }, ZSV_Tasks::mine( $to ) ) );
		$this->assertArrayHasKey( 'error', ZSV_Tasks::complete( $one['id'], $to + 1000, '' ) );
		$this->assertArrayNotHasKey( 'error', ZSV_Tasks::complete( $one['id'], $to, 'Done' ) );
		$this->assertArrayHasKey( 'error', ZSV_Tasks::complete( $one['id'], $to, 'Again' ) );
		$all = ZSV_Tasks::for_lead( $lead, $to );
		$this->assertSame( array( 1, false, 'Done' ), array( count( $all ), $all[0]['open'], $all[0]['note'] ) );
		$task = array( ( new ZSV_Survey_Manager( new stdClass(), null ) ), $lead, 'not_contacted', 'The latch sticks.', $from );
		$this->assertGreaterThan( 0, ZSV_Tasks::from_call_note( ...$task ) );
		$this->assertSame( 0, ZSV_Tasks::from_call_note( ...$task ), 'one while one is open' );
	}

	public function test_a_review_by_hand_and_the_list(): void {
		$m   = new ZSV_Survey_Manager( new stdClass(), self::crm() );
		$one = $this->put( ZSV_DB::BATCHES_TABLE, array( 'batch_tag' => 'one', 'status' => 'completed', 'created_at' => self::ago( 86400 ) ) );
		$two = $this->put( ZSV_DB::BATCHES_TABLE, array( 'batch_tag' => 'two', 'status' => 'completed', 'created_at' => self::ago( 60 ) ) );
		$ids = array();
		for ( $i = 0; $i < 33; $i++ ) {
			$ids[] = $this->follow_up( array( 'batch_id' => $i < 3 ? $one : $two, 'email' => "a$i@example.com", 'operator_status' => $i < 2 ? 'satisfied' : 'left_vm', 'created_at' => self::ago( 7000 - $i ) ) );
		}
		$this->assertSame( array( 'won' => false ), $m->record_review( $ids[0], 'other', 'Casey Example' ) );
		$this->assertArrayHasKey( 'error', $m->record_review( $ids[0], 'other', 'Casey Example' ) );
		$p = array( ZSV_List::page(), ZSV_List::page( 0, false, 2 ), ZSV_List::page( $one ) );
		$this->assertSame( array( array( 30, 33, true ), array( 3, 33, false ), array( 3, 3, false ) ), array_map( static function ( $x ) { return array( count( $x['rows'] ), $x['total'], $x['more'] ); }, $p ) );
		$this->assertSame( array_reverse( $ids ), array_merge( array_column( $p[0]['rows'], 'id' ), array_column( $p[1]['rows'], 'id' ) ) );
		$b = array_column( ZSV_List::batches()['batches'], null, 'id' )[ $one ];
		$this->assertSame( array( 3, 0, 1, array( 'left_vm' => 1, 'satisfied' => 2 ) ), array( $b['follow_ups'], $b['emailed'], $b['reviewed'], array_replace( array( 'left_vm' => 0, 'satisfied' => 0 ), (array) $b['by'] ) ) );
		$c = ZSV_List::card( $ids[0], 1 );
		$this->assertSame( array( 'a0@example.com', true ), array( $c['email'], is_array( $c['review'] ) ) );
		$this->assertNull( ZSV_List::card( 999999, 1 ) );
	}

	public function test_a_follow_up_that_waits_is_marked_once(): void {
		$m    = new ZSV_Survey_Manager( new stdClass(), self::crm() );
		$late = $this->follow_up( array( 'crm_lead_id' => '7001', 'created_at' => self::ago( 86400 * 9 ) ) );
		$this->follow_up( array( 'crm_lead_id' => '7002', 'email' => 'b@example.com' ) );
		$this->follow_up( array( 'crm_lead_id' => '7003', 'email' => 'c@example.com', 'operator_status' => 'excluded', 'created_at' => self::ago( 86400 * 9 ) ) );
		$this->assertSame( 1, $m->auto_close_stale_leads()['escalated'] );
		$this->assertSame( 0, $m->auto_close_stale_leads()['escalated'] );
		$this->assertSame( array( $late ), array_column( ZSV_List::page( 0, true )['rows'], 'id' ) );
	}

	public function test_a_customer_with_two_jobs(): void {
		$m = new ZSV_Survey_Manager( new stdClass(), self::crm() );
		$r = $m->create_survey_lead(
			array( 'first_name' => 'Riley', 'last_name' => 'Example', 'email' => 'riley@example.com', 'city' => 'Springfield', 'amount' => 420.0, 'work_description' => 'Repair; Installation', 'category' => 'Repair' ),
			5,
			null,
			array( 'jobs' => array( array( 'id' => 1, 'number' => 'A-1', 'day' => 'Mar 1', 'work' => 'Repair', 'amount' => 120 ), array( 'id' => 2, 'number' => 'A-2', 'day' => 'Mar 2', 'work' => 'Installation', 'amount' => 300 ) ), 'contact' => 31, 'picked' => true, 'unscreened' => true )
		);
		$this->assertTrue( $r['ok'], (string) ( $r['reason'] ?? '' ) );
		$row = $this->row( $r['wp_lead_id'] );
		$this->assertSame( array( '9001', '31', 'A-1, A-2', '2', '1', '1', '420.00' ), array( $row['crm_lead_id'], $row['crm_contact_id'], $row['invoice_refs'], $row['job_count'], $row['picked'], $row['unscreened'], number_format( (float) $row['total_amount'], 2, '.', '' ) ) );
	}

	/** What the follow-ups have on record, in one question for all: a batch goes by it before it asks the CRM. */
	public function test_who_was_surveyed_before(): void {
		$m  = new ZSV_Survey_Manager( new stdClass(), null );
		$at = static function ( int $days ): string { static $said = array(); return $said[ $days ] = $said[ $days ] ?? self::ago( $days * 86400 ); };   // one moment, asked for twice
		$a  = $this->follow_up( array( 'email' => 'Alex@Example.com', 'batch_id' => 4, 'created_at' => $at( 500 ), 'email_sent_at' => $at( 300 ) ) );
		$this->follow_up( array( 'email' => 'alex@example.com', 'batch_id' => 5, 'created_at' => $at( 700 ) ) );
		$this->follow_up( array( 'email' => 'jordan@example.com', 'created_at' => $at( 500 ), 'email_sent_at' => $at( 400 ) ) );
		$had = ZSV_Send_Once::on_record( array( 'alex@example.com ', 'JORDAN@example.com', 'nobody@example.com', '' ) );
		$this->assertSame( array( 'alex@example.com', 'jordan@example.com' ), array_keys( $had ) );
		$this->assertSame( array( $at( 300 ), 4, 4, false ), array( $had['alex@example.com']['sent'], $had['alex@example.com']['sent_batch'], $had['alex@example.com']['made_batch'], $had['alex@example.com']['excluded'] ) );
		$this->assertSame( array( true, false, false ), array( $m->recently_surveyed( array( 'email' => 'alex@example.com' ) ), $m->recently_surveyed( array( 'email' => 'jordan@example.com' ) ), $m->recently_surveyed( array( 'email' => 'nobody@example.com' ) ) ) );
		$this->assertSame( array( true, true ), array( ZSV_Picks::before( $had['alex@example.com'] )['ask'], ZSV_Picks::before( $had['alex@example.com'] )['emailed'] ) );
		$this->assertFalse( ZSV_Picks::before( $had['jordan@example.com'] )['ask'] );
		ZSV_Send_Once::unrecorded_add( $a, $at( 2 ) );
		$this->assertSame( $at( 2 ), ZSV_Send_Once::on_record( array( 'alex@example.com' ) )['alex@example.com']['sent'], 'an email whose time the row would not take' );
		ZSV_Send_Once::unrecorded_forget( $a );
	}

	public function test_a_name_with_any_apostrophe(): void {
		$this->follow_up( array( 'first_name' => 'Shay', 'last_name' => "O\u{2019}Sample", 'email' => 'shay@example.com' ) );
		$this->follow_up( array( 'first_name' => 'Robin', 'last_name' => "O'Sample", 'email' => 'robin@example.com' ) );
		foreach ( array( "'", "\u{2019}" ) as $a ) {
			$this->assertSame( array( 'shay@example.com', 'robin@example.com' ), array( ZSV_Exclusions::address_of( "Shay O{$a}Sample" ), ZSV_Exclusions::address_of( "robin o{$a}sample" ) ) );
		}
	}
}
