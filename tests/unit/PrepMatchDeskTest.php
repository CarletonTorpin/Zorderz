<?php
/**
 * The job check at work (ZPREP_Match_Desk): what each person's queue holds, who is stopped at a job and when, what happens to
 * the rows a reading gave, and the manager's presses.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-match-doubles.php';

final class PrepMatchDeskTest extends ZPrepMatch_Case {

	const TEAM   = array( self::JORDAN, self::SAM );
	const OFFICE = array( self::ALEX, self::CASEY );

	/** @var ZPrepMatch_Crm */
	private $crm;
	/** @var array the five jobs' estimates. */
	private $approved;

	protected function setUp(): void {
		parent::setUp();
		$this->kinds();
		$this->crm      = new ZPrepMatch_Crm( array( 105 => array( self::measured( array( 'Side panel' => 2 ), '1005' ) ) ) );
		$this->approved = array(
			self::est_row( '1001', '71', array( 'Side panel' => 2, 'Shelf' => 1 ) ),
			self::est_row( '1002', '72', array( 'Side panel' => 2 ) ),
			self::est_row( '1004', '74', array( 'Side panel' => 2 ) ),
			self::est_row( '1005', '75', array( 'Side panel' => 2 ) ),
		);
	}

	/**
	 * Five jobs: 1001 bills a shelf nobody measured; 1002 agrees; 1004 has a note a person wrote; 5005 came from an invoice, so
	 * it has no lead on its card; 5006 is only a possible job.
	 */
	private static function jobs(): array {
		return array(
			self::card( '1001', 101, array( self::measured( array( 'Side panel' => 2 ) ) ) ),
			self::card( '1002', 102, array( self::measured( array( 'Side panel' => 2 ), '1002' ) ) ),
			self::card( '1004', 104, array( self::measured( array( 'Side panel' => 2 ), '1004' ), 'The gate is on the left. - Alex' ) ),
			array( 'lead_id' => 0, 'customer' => 'Example Co', 'estimate_number' => '5005', 'billing_source' => 'invoice', 'billing_estimateid' => '75' ),
			array( 'lead_id' => 0, 'customer' => 'Sample Works', 'estimate_number' => '5006', 'billing_source' => 'invoice', 'billing_estimateid' => '', 'billing_possible' => true ),
		);
	}

	private function queue( int $uid, ?array $jobs = null, $approved = 'ours' ): array {
		return ZPREP_Match_Desk::queue_step(
			array( 'configured' => true, 'stage' => 'Ready', 'jobs' => $jobs ?? self::jobs(), 'trace' => array( '#1001 <- estimate #1001' ) ),
			'ours' === $approved ? $this->approved : $approved,
			array(),
			$uid,
			ZPREP_Dashboard::queue_mode( $uid ),
			$this->crm
		);
	}
	private static function numbers( array $q ): array {
		return array_column( $q['jobs'], 'estimate_number' );
	}
	private function by_number( array $q ): array {
		return array_column( $q['jobs'], null, 'estimate_number' );
	}
	/** The bill goes unread by the queue's kept row from now on: it was read long ago. */
	private function age_rows( int $seconds ): void {
		$this->db->statement( "UPDATE wp_zprep_match SET checked_at = '" . gmdate( 'Y-m-d H:i:s', time() - $seconds ) . "'" );
	}

	/* ------------------------------------------------------------------ the queue */

	public function test_switched_off_nothing_is_checked_said_or_written(): void {
		$tables = $this->db->deltas; // the ones made for the test
		foreach ( array( self::ALEX, self::JORDAN ) as $uid ) {
			$q = $this->queue( $uid );
			$this->assertSame( array( '1001', '1002', '1004', '5005', '5006' ), self::numbers( $q ) );
			$this->assertStringNotContainsString( 'match', json_encode( $q ) );
			$this->assertSame( array( 0, 0, 0 ), array_slice( array_column( $q['jobs'], 'cut_count' ), 0, 3 ), 'the cards are as they came' );
			$this->assertCount( 1, $q['trace'] );
		}
		$this->assertSame( array(), $this->crm->asked );
		$this->assertSame( $tables, $this->db->deltas, 'not even its table is made' );
	}

	public function test_a_manager_sees_each_answer(): void {
		$this->check_on();
		foreach ( self::OFFICE as $uid ) {
			$q  = $this->queue( $uid );
			$by = $this->by_number( $q );
			$this->assertSame( array( 'differs', 'matched', 'differs', 'matched' ), array( $by['1001']['match']['answer'], $by['1002']['match']['answer'], $by['1004']['match']['answer'], $by['5005']['match']['answer'] ) );
			$this->assertArrayNotHasKey( 'match', $by['5006'], 'a possible job is not checked' );
			$this->assertSame( array( 'The gate is on the left. - Alex' ), $by['1004']['match']['notes'] );
			$this->assertSame( array(), $by['1001']['match']['notes'] );
			$this->assertSame( array( true, true, false, 2, 2, 1 ), array( $q['match']['active'], $q['match']['answered'], $q['match']['hide'], $q['match']['matched'], $q['match']['waiting'], $q['match']['note_only'] ) );
			$this->assertSame( self::ALEX === $uid, $q['match']['may_hide'], 'the hiding is an administrator\'s to turn' );
			$this->assertStringNotContainsString( 'match_c', json_encode( $q ), 'the notes\' side travels on no card' );
			$this->assertSame( 2, $by['1002']['cut_count'], 'counted by the rule it is checked by' );
		}
	}

	public function test_while_nothing_is_hidden_the_shop_is_told_nothing(): void {
		$this->check_on();
		foreach ( self::TEAM as $uid ) {
			$q = $this->queue( $uid );
			$this->assertCount( 5, $q['jobs'] );
			$this->assertStringNotContainsString( 'match', json_encode( $q ) );
			$this->assertStringNotContainsString( 'gate', json_encode( $q ) );
		}
		$this->assertSame( array(), $this->crm->asked, 'and their queue makes no call to the CRM for it' );
	}

	public function test_a_card_with_no_lead_is_checked_against_the_lead_its_measurements_are_on(): void {
		$this->check_on();
		$this->queue( self::ALEX );
		$this->assertSame( array( '1005' ), $this->crm->asked );
		$this->queue( self::ALEX );
		$this->assertSame( array( '1005' ), $this->crm->asked, 'what was found is remembered for a while' );
		$kept = json_encode( $GLOBALS['zdz_test_transients'] );
		$this->assertStringNotContainsString( 'panel', $kept );
		$this->assertStringNotContainsString( 'Example', $kept );
	}

	public function test_waiting_jobs_can_be_kept_from_the_shop(): void {
		$this->check_on( array( 'hide' => true ) );
		$office = $this->queue( self::ALEX );
		$this->assertCount( 5, $office['jobs'] );
		foreach ( self::TEAM as $uid ) {
			$q = $this->queue( $uid );
			$this->assertSame( array( '1002', '5005', '5006' ), self::numbers( $q ), 'what matches, and a possible job as before' );
			$this->assertStringNotContainsString( 'match', json_encode( $q ) );
			$this->assertSame( array(), $q['trace'], 'which names jobs too' );
		}
		$v = $this->by_number( $office )['1004']['match'];
		$at = time();
		$this->assertSame( '', ZPREP_Match_Store::release( $v['key'], $v['release_fp'], self::ALEX, $at ) );
		$this->assertSame( array( '1002', '1004', '5005', '5006' ), self::numbers( $this->queue( self::JORDAN ) ) );
		$v = $this->by_number( $this->queue( self::CASEY ) )['1004']['match'];
		$this->assertSame( array( true, 'Alex', ZPREP_Match::day( $at ) ), array( $v['released'], $v['released_by'], $v['released_on'] ) );
	}

	public function test_somebody_working_only_jobs_given_to_them_is_not_narrowed(): void {
		$this->check_on( array( 'hide' => true ) );
		ZPREP_Assignments::create( self::ALEX, self::RILEY, 'lead:101', 'Example Co', '' );
		$this->assertSame( 'assignee', ZPREP_Dashboard::queue_mode( self::RILEY ) );
		$this->assertContains( '1001', self::numbers( $this->queue( self::RILEY ) ) );
	}

	public function test_every_press_of_the_box_has_its_handler(): void {
		$app = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/';
		preg_match_all( "/send\(ctx, '([a-z_]+)'/", (string) file_get_contents( $app . 'assets/js/match.js' ), $m );
		$posted = array_values( array_unique( $m[1] ) );
		sort( $posted );
		$this->assertSame( array( 'zprep_ai_notice_read', 'zprep_match_hide', 'zprep_match_release' ), $posted );
		preg_match_all( "/'wp_ajax_([a-z_]+)'/", (string) file_get_contents( $app . 'includes/class-zprep-match-desk.php' ), $m );
		$this->assertSame( array(), array_diff( $posted, $m[1] ) );
	}

	public function test_why_the_check_does_not_run(): void {
		$this->check_on();
		$q = $this->queue( self::ALEX, null, null );
		$this->assertSame( array( 'active' => false, 'why' => 'billing', 'hide' => false, 'may_hide' => true ), $q['match'] );
		$this->assertCount( 5, $q['jobs'] );
		$this->assertArrayNotHasKey( 'match', $this->queue( self::JORDAN, null, null ) );
		unset( $GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] );
		$this->assertSame( 'kinds', $this->queue( self::ALEX )['match']['why'] );
	}

	public function test_not_checked_is_never_matched(): void {
		$this->check_on( array( 'hide' => true ) );
		$this->queue( self::ALEX );
		$this->assertSame( array( '1002', '5006' ), self::numbers( $this->queue( self::JORDAN, null, null ) ), 'billing is not connected: what it last answered stands for a while' );
		$this->age_rows( 7300 );
		$this->assertSame( array( '5006' ), self::numbers( $this->queue( self::JORDAN, null, null ) ), 'and then nothing does' );

		// The check itself stops (its table is gone): the shop is sent no customer's job, the office gets the list and is told.
		$this->db->statement( 'DROP TABLE `wp_zprep_match`' );
		$GLOBALS['wpdb'] = new class() extends ZPrepIo_Sqlite_DB {
			public function get_results( $sql, $output = OBJECT ) { throw new RuntimeException( 'gone' ); }
		};
		$this->assertSame( array( '5006' ), self::numbers( $this->queue( self::JORDAN ) ) );
		$q = $this->queue( self::ALEX );
		$this->assertCount( 5, $q['jobs'] );
		$this->assertSame( 'failed', $q['match']['why'] );
		$this->check_on();
		$this->assertCount( 5, $this->queue( self::JORDAN )['jobs'], 'with nothing hidden, a check that stops stops nobody' );
	}

	public function test_a_few_leads_are_looked_up_each_time_and_every_card_gets_its_turn(): void {
		$this->check_on( array( 'hide' => true ) );
		$jobs = array();
		$this->approved   = array();
		$this->crm->leads = array();
		foreach ( range( 1, 5 ) as $n ) {
			$jobs[]                         = array( 'lead_id' => 0, 'customer' => 'Example ' . $n, 'estimate_number' => '510' . $n, 'billing_source' => 'invoice', 'billing_estimateid' => '9' . $n );
			$this->approved[]               = self::est_row( '110' . $n, '9' . $n, array( 'Side panel' => 2 ) );
			$this->crm->leads[ 200 + $n ]   = array( self::measured( array( 'Side panel' => 2 ), '110' . $n ) );
		}
		$this->assertCount( 3, $this->queue( self::JORDAN, $jobs )['jobs'] );
		$this->assertCount( 3, $this->crm->asked );
		$this->assertCount( 5, $this->queue( self::JORDAN, $jobs )['jobs'] );
		$this->assertCount( 5, array_unique( $this->crm->asked ) );

		// What was remembered runs out: every job stays in the list while three are looked up again.
		$GLOBALS['zdz_test_transients'] = array_intersect_key( $GLOBALS['zdz_test_transients'], array( 'zprep_match_looked' => 1 ) );
		$history = $this->db->get_var( 'SELECT GROUP_CONCAT(history) FROM wp_zprep_match' );
		$this->assertCount( 5, $this->queue( self::JORDAN, $jobs )['jobs'] );
		$this->assertSame( $history, $this->db->get_var( 'SELECT GROUP_CONCAT(history) FROM wp_zprep_match' ) );

		// A search that finds nothing for a job whose lead was found before is the CRM not answering, not the lead gone.
		$GLOBALS['zdz_test_transients'] = array();
		$this->crm->leads = array();
		$this->assertCount( 5, $this->queue( self::JORDAN, $jobs )['jobs'] );
		$this->crm->ready = false;
		$GLOBALS['zdz_test_transients'] = array();
		$this->assertCount( 5, $this->queue( self::JORDAN, $jobs )['jobs'] );
	}

	/* ------------------------------------------------------------------ opening a job */

	/** Open a job as $uid with these notes, and hand back the reply, as the read handler builds it. $rows: what the reader gave. */
	private function open( int $uid, array $notes, int $lead, string $card, array $rows, array $post = array() ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		$_POST = $post;
		try {
			$ctx    = ZPREP_Match_Desk::open( $notes, $lead, array( 'estimate_number' => $card ) );
			$parsed = ZPREP_Match_Desk::read( $ctx, array( 'measurements' => $rows ) );
			return ZPREP_Match_Desk::reply( $ctx, array( 'lead_id' => $lead, 'applied_adjustments' => true, 'parsed' => $parsed ) );
		} catch ( ZPrepIo_Stop $e ) {
			$this->assertFalse( $e->ok );
			$this->assertSame( array( 'message' => ZPREP_Match_Desk::waiting_message(), 'with_office' => true ), $e->data, 'one plain sentence: no count, no reason' );
			return array( 'stopped' => true );
		}
	}
	private static function read_rows( array $pieces ): array {
		$rows = array();
		foreach ( $pieces as $words => $qty ) {
			$rows[] = array( 'kind' => 'custom', 'qty' => $qty, 'width_in' => 12, 'height_in' => 24, 'shape' => 'rectangle', 'color' => 'grey', 'source_line' => $words . ' [12 x 24]', 'notes' => '' );
		}
		return $rows;
	}

	public function test_with_the_check_off_opening_a_job_is_as_it_was(): void {
		$rows  = self::read_rows( array( 'Something' => 2 ) );
		unset( $GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] );
		$reply = $this->open( self::JORDAN, array( 'Something [12 x 24] × 2' ), 101, '1001', $rows );
		$this->assertSame( array( 'lead_id' => 101, 'applied_adjustments' => true, 'parsed' => array( 'measurements' => $rows ) ), $reply );
		$this->assertSame( array( 'a note' ), ZPREP_Match_Desk::browser_notes( array( 'a note', array( 'not' => 'text' ), 7 ) ), 'only text is a note' );
		$this->assertNull( ZPREP_Match_Desk::browser_notes( 'a note' ) );
	}

	public function test_somebody_held_to_the_check_is_stopped_at_a_job_that_waits(): void {
		$this->check_on( array( 'hide' => true ) );
		$this->queue( self::ALEX );
		$waits  = array( self::measured( array( 'Side panel' => 2 ) ) );
		$ready  = array( self::measured( array( 'Side panel' => 2 ), '1002' ) );
		$rows   = self::read_rows( array( 'Side panel' => 2 ) );
		foreach ( self::TEAM as $uid ) {
			$this->assertArrayHasKey( 'stopped', $this->open( $uid, $waits, 101, '1001', $rows ) );
			$this->assertArrayNotHasKey( 'stopped', $this->open( $uid, $ready, 102, '1002', $rows ) );
		}
		foreach ( self::OFFICE as $uid ) {
			$this->assertArrayNotHasKey( 'stopped', $this->open( $uid, $waits, 101, '1001', $rows ), 'the office never is' );
		}
		// The number a browser sends is never the job's: its own measurements name it.
		$this->assertArrayHasKey( 'stopped', $this->open( self::JORDAN, $waits, 101, '1002', $rows ) );
		$this->assertArrayHasKey( 'stopped', $this->open( self::JORDAN, $ready, 0, '1002', $rows ), 'a job with no lead behind it' );
		$this->assertArrayHasKey( 'stopped', $this->open( self::JORDAN, array_merge( $ready, $waits ), 102, '1002, 1001', $rows ), 'several jobs as one sheet are opened one at a time' );
		$this->assertArrayHasKey( 'stopped', $this->open( self::JORDAN, $ready, 102, '1002', $rows, array( 'batch' => '1' ) ) );
		$GLOBALS['zdz_test_current_user'] = self::JORDAN;
		$this->assertNull( ZPREP_Match_Desk::browser_notes( $ready ), 'and their notes come from the CRM, not from the browser' );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$this->assertSame( $ready, ZPREP_Match_Desk::browser_notes( $ready ) );
	}

	public function test_the_rows_are_held_to_the_job_too(): void {
		$this->check_on( array( 'hide' => true ) );
		$this->queue( self::ALEX );
		$ready = array( self::measured( array( 'Side panel' => 2 ), '1002' ) );
		$this->assertArrayHasKey( 'stopped', $this->open( self::JORDAN, $ready, 102, '1002', self::read_rows( array( 'Side panel' => 1 ) ) ) );
		$this->assertNotContains( '1002', self::numbers( $this->queue( self::JORDAN ) ), 'and from then on it is out of the shop\'s list' );
		$v = $this->by_number( $this->queue( self::ALEX ) )['1002']['match'];
		$this->assertSame( array( 'Prep read 1 piece from the notes. The job should come to 2 pieces.' ), $v['diffs'] );
		$this->assertSame( array( true, true ), array( $v['read_known'], $v['can_release'] ) );
	}

	public function test_what_the_office_reads_is_kept_before_anything_is_hidden(): void {
		$this->check_on();
		$this->queue( self::ALEX );
		$this->open( self::JORDAN, array( self::measured( array( 'Side panel' => 2 ), '1002' ) ), 102, '1002', self::read_rows( array( 'Side panel' => 1 ) ) );
		$this->assertSame( 'differs', $this->by_number( $this->queue( self::ALEX ) )['1002']['match']['answer'] );
	}

	public function test_an_old_answer_is_asked_again_and_billing_not_answering_is_not_a_match(): void {
		$this->check_on( array( 'hide' => true ) );
		$this->queue( self::ALEX );
		$ready = array( self::measured( array( 'Side panel' => 2 ), '1002' ) );
		$rows  = self::read_rows( array( 'Side panel' => 2 ) );
		$asked = 0;
		ZPREP_Match_Desk::$lists = function () use ( &$asked ) { ++$asked; return array( $this->approved, array(), true ); };
		$this->open( self::JORDAN, $ready, 102, '1002', $rows );
		$this->assertSame( 0, $asked, 'the queue read the bill a moment ago' );
		$this->age_rows( 400 );
		$this->assertArrayNotHasKey( 'stopped', $this->open( self::JORDAN, $ready, 102, '1002', $rows ) );
		$this->assertSame( 1, $asked );

		ZPREP_Match_Desk::$lists = static function () { return array( array(), array(), false ); };
		$this->age_rows( 400 );
		$this->assertArrayNotHasKey( 'stopped', $this->open( self::JORDAN, $ready, 102, '1002', $rows ), 'a match under two hours old stands' );
		$this->assertArrayHasKey( 'stopped', $this->open( self::JORDAN, $ready, 102, '1002', self::read_rows( array( 'Side panel' => 5 ) ) ), 'and the rows are held to it' );
		$this->age_rows( 7300 );
		$this->assertArrayHasKey( 'stopped', $this->open( self::JORDAN, $ready, 102, '1002', $rows ) );
		$this->assertArrayNotHasKey( 'stopped', $this->open( self::ALEX, $ready, 102, '1002', $rows ) );
	}

	public function test_when_the_table_cannot_be_reached_only_somebody_held_to_the_check_waits(): void {
		$this->check_on( array( 'hide' => true ) );
		$GLOBALS['wpdb'] = new class() extends ZPrepIo_Sqlite_DB {
			public function get_results( $sql, $output = OBJECT ) { throw new RuntimeException( 'gone' ); }
			public function get_var( $sql ) { return false !== strpos( (string) $sql, 'zprep_match' ) ? 'wp_zprep_match' : null; }
		};
		ZPREP_Match_Store::$delta = static function () {};
		$ready = array( self::measured( array( 'Side panel' => 2 ), '1002' ) );
		$rows  = self::read_rows( array( 'Side panel' => 2 ) );
		$this->assertArrayHasKey( 'stopped', $this->open( self::JORDAN, $ready, 102, '1002', $rows ) );
		$this->assertArrayNotHasKey( 'stopped', $this->open( self::ALEX, $ready, 102, '1002', $rows ) );
	}

	public function test_a_card_is_tied_to_the_lead_the_office_opened_it_under(): void {
		$this->check_on( array( 'hide' => true ) );
		$this->approved = array(); // the invoice's estimate is not among those read, so the card says no estimate number
		$job   = array( array( 'lead_id' => 0, 'customer' => 'Example Co', 'estimate_number' => '5030', 'billing_source' => 'invoice', 'billing_estimateid' => '' ) );
		$inv   = array( self::inv_row( '5030', '', array( 'Side panel' => 2 ) ) );
		$notes = array( self::measured( array( 'Side panel' => 2 ), '1030' ) );
		$this->crm->leads = array( 130 => $notes );
		$queue = function ( int $uid ) use ( $job, $inv ): array {
			return ZPREP_Match_Desk::queue_step( array( 'configured' => true, 'stage' => 'Ready', 'jobs' => $job, 'trace' => array() ), array(), $inv, $uid, ZPREP_Dashboard::queue_mode( $uid ), $this->crm );
		};
		$v = $queue( self::ALEX )['jobs'][0]['match'];
		$this->assertSame( array( 'cant', false, true ), array( $v['answer'], $v['can_release'], $v['open_first'] ), 'not to be released before somebody opened it' );
		$rows = self::read_rows( array( 'Side panel' => 2 ) );
		$this->open( self::JORDAN, $notes, 130, '5030', $rows );
		$this->assertSame( array(), get_option( ZPREP_Match_Desk::LEADS_OPT, array() ), 'only the office\'s opening is remembered' );
		$this->open( self::ALEX, $notes, 130, '1030', $rows, array( 'origin_card' => '5030' ) );
		$this->assertSame( array( '5030' => 130, '1030' => 130 ), get_option( ZPREP_Match_Desk::LEADS_OPT ) );
		$v = $queue( self::ALEX )['jobs'][0]['match'];
		$this->assertSame( array( 'matched', 'est:1030' ), array( $v['answer'], $v['key'] ), 'from then on the card is checked against that lead' );
		$this->assertSame( array( 130 ), $this->crm->got );
	}

	/* ------------------------------------------------------------------ the rows */

	public function test_the_rows_are_brought_to_what_is_billed_and_a_piece_with_no_size_is_covered(): void {
		$this->check_on();
		$this->spare_sheet();
		$this->approved = array( self::est_row( '1001', '71', array( 'Side panel' => 3, 'Base panel' => 4, 'Shelf' => 2 ) ) );
		$notes = array( self::measured( array( 'Side panel' => 2 ) ) );
		$job   = array( self::card( '1001', 101, $notes ) );
		$this->assertSame( 8, $this->queue( self::JORDAN, $job )['jobs'][0]['cut_count'], 'three and four, and the sheet: on the card too, for everyone' );
		$read  = self::read_rows( array( 'Side panel' => 2 ) );
		$reply = $this->open( self::ALEX, $notes, 101, '1001', $read );
		$rows  = $reply['parsed']['measurements'];
		$this->assertSame( array( 'side', 'base', ZPREP_Kinds::SHEET ), array_column( $rows, 'kind' ) );
		$this->assertSame( array( 3, 4, 1 ), array_column( $rows, 'qty' ) );
		$this->assertSame( 'Quantities as billed on estimate #1001. Added: 4 at the standard size, as billed on estimate #1001. Added: one spare sheet, for 2 with no size on estimate #1001.', $reply['bill_said'] );
		$this->assertTrue( $reply['applied_adjustments'] );

		$shop = $this->open( self::JORDAN, $notes, 101, '1001', $read );
		$this->assertSame( array( 3, 4, 1 ), array_column( $shop['parsed']['measurements'], 'qty' ), 'the shop gets the same rows' );
		$this->assertArrayNotHasKey( 'bill_said', $shop );
		$this->assertStringNotContainsString( 'adjustment"', json_encode( $shop ) );
		$this->assertStringContainsString( 'On the estimate, not in the measurements', json_encode( $shop ), 'with the short reason under the row' );

		// The rows are not the job the check knows: the reader made one more, or already read what would be added.
		foreach ( array( array( 'Side panel' => 2, 'Shelf' => 1 ), array( 'Side panel' => 2, 'Base panel' => 4 ) ) as $other ) {
			$reply = $this->open( self::ALEX, $notes, 101, '1001', self::read_rows( $other ) );
			$this->assertSame( array( array_values( $other ), '' ), array( array_column( $reply['parsed']['measurements'], 'qty' ), $reply['bill_said'] ) );
		}
	}

	public function test_a_job_released_beside_a_line_with_a_minus_is_cut_as_the_question_said(): void {
		$this->check_on( array( 'hide' => true ) );
		$this->spare_sheet();
		$bill = static function ( array $minus ): array {
			$lines = array_merge( self::lines( array( 'Side panel' => 5, 'Base panel' => 4, 'Shelf' => 2 ) ), array( array( 'name' => $minus[0], 'description' => $minus[1], 'qty' => -1 ) ) );
			return array( self::est_row( '1001', '71', array(), array( 'pieces' => ZPREP_Match::tally_lines( $lines ) ) ) );
		};
		$this->approved = $bill( array( 'Side panel', 'paint damage' ) );
		$notes = array( self::measured( array( 'Side panel' => 3 ) ) );
		$job   = array( self::card( '1001', 101, $notes ) );
		$read  = self::read_rows( array( 'Side panel' => 3 ) );
		$cut   = function ( int $uid ) use ( $notes, $read ): array {
			$reply = $this->open( $uid, $notes, 101, '1001', $read );
			return isset( $reply['stopped'] ) ? $reply : array_column( $reply['parsed']['measurements'], 'qty', 'kind' );
		};
		$this->queue( self::ALEX, $job );
		$this->assertSame( array( 'stopped' => true ), $cut( self::JORDAN ), 'it waits for the office' );
		$this->assertSame( array( 'side' => 3, 'base' => 4, ZPREP_Kinds::SHEET => 1 ), $cut( self::ALEX ), 'the measured count stands; what else is short is covered' );
		$v = $this->queue( self::ALEX, $job )['jobs'][0]['match'];
		$this->assertSame( array( 'differs', true, true ), array( $v['answer'], $v['read_known'], $v['can_release'] ) );
		$this->assertCount( 1, $v['diffs'] );
		$this->assertStringContainsString( '3 more pieces are billed than the measurements give a size for. One sheet goes with the job', $v['diffs'][0], 'one side panel that is sure, and the two shelves' );
		$this->assertStringContainsString( 'If you release now, the job is made with 3 × Side panel, and the spare sheet goes with it. For 5, correct the measurements.', $v['diffs'][0] );

		$this->assertTrue( $this->press( 'ajax_release', self::CASEY, array( 'key' => $v['key'], 'release_fp' => $v['release_fp'] ) )->ok );
		$this->assertSame( array( 'side' => 3, 'base' => 4, ZPREP_Kinds::SHEET => 1 ), $cut( self::JORDAN ), 'what the question said is what the shop gets' );
		$this->approved = $bill( array( 'Credit', 'Side panel painted by the customer' ) );
		$this->assertTrue( $this->queue( self::ALEX, $job )['jobs'][0]['match']['released'], 'the line was worded anew, and no count changed' );
		$this->approved = $bill( array( 'Side panel', 'removed' ) );
		$this->assertFalse( $this->queue( self::ALEX, $job )['jobs'][0]['match']['released'], 'now one is taken off' );
		$this->assertSame( array( 'stopped' => true ), $cut( self::JORDAN ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_price_of_a_line_is_for_the_person_whose_list_it_is(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
		ZDZ_Data_Permissions::flush_cache();
		$this->check_on();
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_data_permissions']  = array( 'view_company_revenue' => 'allow' );
		$GLOBALS['zdz_test_user_meta'][ self::CASEY ]['zdz_data_permissions'] = array( 'view_company_revenue' => 'deny' );
		$line = static function ( string $d, int $q ): array { return array( 'name' => 'Side panel', 'description' => $d, 'qty' => $q, 'unit_cost' => array( 'amount' => '65.00', 'code' => 'USD' ) ); };
		$this->approved = array( self::est_row( '1001', '71', array(), array( 'pieces' => ZPREP_Match::tally_lines( array( $line( '', 3 ), $line( 'paint damage', -1 ) ) ) ) ) );
		$job = array( self::card( '1001', 101, array( self::measured( array( 'Side panel' => 3 ) ) ) ) );
		foreach ( array( self::ALEX => '"Side panel, paint damage" for -$65.00.', self::CASEY => '"Side panel, paint damage" that gives something back.' ) as $uid => $says ) {
			$GLOBALS['zdz_test_current_user'] = self::ALEX === $uid ? self::CASEY : self::ALEX; // not whose session runs it
			$this->assertStringContainsString( $says, $this->queue( $uid, $job )['jobs'][0]['match']['diffs'][0] );
		}
		ZDZ_Data_Permissions::flush_cache();
		$this->assertStringNotContainsString( 'paint', (string) $this->db->get_var( 'SELECT GROUP_CONCAT(bill_json) FROM wp_zprep_match' ), 'and its words are not kept' );
	}

	public function test_nothing_is_settled_for_a_job_that_is_not_surely_this_one(): void {
		$this->check_on();
		$this->approved = array( self::est_row( '1001', '71', array( 'Side panel' => 3 ) ) );
		$notes = array( self::measured( array( 'Side panel' => 2 ) ) );
		$this->queue( self::ALEX, array( self::card( '1001', 101, $notes ) ) );
		$qty = function ( array $notes, int $lead, string $card, array $post = array() ): int {
			return $this->open( self::ALEX, $notes, $lead, $card, self::read_rows( array( 'Side panel' => 2 ) ), $post )['parsed']['measurements'][0]['qty'];
		};
		$this->assertSame( 3, $qty( $notes, 101, '1001' ) );
		$this->assertSame( 2, $qty( $notes, 999, '1001' ), 'what is kept under the number is another lead\'s' );
		$this->assertSame( 2, $qty( array_merge( $notes, array( 'One more please' ) ), 101, '1001' ), 'a person\'s note' );
		$this->assertSame( 2, $qty( $notes, 101, '1001,1002' ), 'several jobs at once' );
		$this->assertSame( 2, $qty( array( self::measured( array( 'Side panel' => 2 ), '' ) ), 101, '1001' ), 'measurements that name no estimate' );
	}

	public function test_each_row_is_given_its_kind_its_size_and_the_size_it_is_cut_at(): void {
		$row   = static function ( string $line, $w, $h, array $over = array() ): array { return array_merge( array( 'kind' => 'something', 'qty' => 1, 'width_in' => $w, 'height_in' => $h, 'shape' => 'rectangle', 'color' => 'grey', 'source_line' => $line ), $over ); };
		$reply = $this->open( self::JORDAN, array( 'x' ), 101, '1001', array(
			$row( 'Desk top, front', 35, 15 ),
			$row( 'Table top', null, null, array( 'size_source' => 'standard', 'as_typed' => true, 'as_cut' => true ) ),
			$row( 'Side panel', '', '' ),
			$row( 'Side panel', 9, 9, array( 'size_source' => 'standard' ) ),
			$row( 'Shelf', null, null ),
			$row( 'Nothing known', 5, 5 ),
		) );
		list( $cap, $top, $side, $nine, $shelf, $other ) = $reply['parsed']['measurements'];
		$this->assertSame( array( 'top', 35, 15, true, 40.0, 20.0 ), array( $cap['kind'], $cap['width_in'], $cap['height_in'], $cap['as_cut'], $cap['cut_w_in'], $cap['cut_h_in'] ), 'the measured size stays beside the size it is cut at' );
		$this->assertSame( array( 40.0, 20.0, 'standard', 40.0 ), array( $top['width_in'], $top['height_in'], $top['size_source'], $top['cut_w_in'] ) );
		$this->assertArrayNotHasKey( 'as_typed', $top, 'a reader\'s row carries none of Prep\'s own marks in' );
		$this->assertSame( array( 'side', 12.0, 12.0, 'standard' ), array( $side['kind'], $side['width_in'], $side['height_in'], $side['size_source'] ) );
		$this->assertArrayNotHasKey( 'as_cut', $side );
		$this->assertArrayNotHasKey( 'size_source', $nine );
		$this->assertNull( $shelf['width_in'], 'it has no standard size' );
		$this->assertSame( 'something', $other['kind'] );
	}

	/* ------------------------------------------------------------------ the reader's notice */

	public function test_what_the_reader_held_back_is_kept_for_the_office(): void {
		$this->check_on();
		$notes = array( self::measured( array( 'Side panel' => 2 ), '1002' ) );
		$rows  = self::read_rows( array( 'Side panel' => 2 ) );
		$card  = array( self::card( '1002', 102, $notes ) );
		$see   = function ( int $uid ) use ( $card ): ?array { return $this->queue( $uid, $card )['jobs'][0]['ai_notice'] ?? null; };
		$said = array( 'check' => 'Not shown: "[NAME-1] wants 2"', 'withheld' => 2, 'hidden' => 1, 'words' => 0, 'via' => 'router' );
		ZPREP_Match_Desk::$reader = static function () use ( &$said ) { return array( $said, array( 'coded' => true ) ); };
		$this->open( self::JORDAN, $notes, 102, '1002', $rows );
		$this->assertNull( $see( self::JORDAN ), 'somebody in the shop is not told' );
		$n = $see( self::ALEX );
		$this->assertStringContainsString( 'was not shown 2 lines that may change a row, 1 number on a measurement line', $n['say'] );
		$this->assertStringNotContainsString( 'NAME', json_encode( $GLOBALS['zdz_test_options'][ ZPREP_Match_Notices::OPT ] ), 'never a word of it' );

		$said = array( 'check' => '', 'via' => 'router' );
		$this->open( self::JORDAN, $notes, 102, '1002', $rows );
		$this->assertNotNull( $see( self::ALEX ), 'what somebody else\'s browser sent never takes one away' );

		$press = function ( int $uid, string $mark ): ZPrepIo_Stop { return $this->press( 'ajax_notice_read', $uid, array( 'lead_id' => '102', 'est' => '1002', 'mark' => $mark ) ); };
		$this->assertFalse( $press( self::ALEX, str_repeat( 'a', 40 ) )->ok );
		$this->assertTrue( $press( self::ALEX, $n['mark'] )->ok );
		$this->assertNull( $see( self::ALEX ) );
		$said = array( 'check' => 'Not shown: "[NAME-7] wants 2"', 'withheld' => 2, 'hidden' => 1, 'via' => 'router' );
		$this->open( self::JORDAN, $notes, 102, '1002', $rows );
		$this->assertNull( $see( self::ALEX ), 'the same lines under other codes stay read' );
		$said['check'] = 'Not shown: "[NAME-7] wants 2", "and 3 more"';
		$this->open( self::JORDAN, $notes, 102, '1002', $rows );
		$this->assertNotNull( $see( self::ALEX ), 'and come back when they change' );
		$said = array( 'check' => '', 'via' => 'router' );
		$this->open( self::ALEX, $notes, 102, '1002', $rows );
		$this->assertNull( $see( self::ALEX ), 'a manager\'s own reading that held back nothing takes it away' );
		$this->assertSame( array(), $GLOBALS['zdz_test_options'][ ZPREP_Match_Notices::OPT ] );
	}

	/* ------------------------------------------------------------------ the presses */

	private function press( string $handler, int $uid, array $post, string $nonce = 'good' ): ZPrepIo_Stop {
		if ( ! zprepio_doubles_are_live( 'wp_send_json_error', 'wp_send_json_success', 'check_ajax_referer' ) ) {
			$this->markTestSkipped( 'another test file has defined the JSON replies' );
		}
		$GLOBALS['zdz_test_current_user'] = $uid;
		$_POST = $post + array( 'nonce' => $nonce );
		$level = ob_get_level();
		try {
			call_user_func( array( 'ZPREP_Match_Desk', $handler ) );
		} catch ( ZPrepIo_Stop $e ) {
			return $e;
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean(); // the request guard opens a buffer for its reply
			}
			while ( ob_get_level() < $level ) {
				ob_start(); // and closes the ones it finds
			}
		}
		$this->fail( 'it did not answer' );
	}

	public function test_only_a_manager_releases_a_job(): void {
		$this->check_on( array( 'hide' => true ) );
		$v    = $this->by_number( $this->queue( self::ALEX ) )['1001']['match'];
		$post = array( 'key' => $v['key'], 'release_fp' => $v['release_fp'] );
		foreach ( array( self::JORDAN, self::SAM, self::RILEY, self::DEVICE, 0 ) as $uid ) {
			foreach ( array( array( 'ajax_release', $post ), array( 'ajax_release', $post + array( 'undo' => '1' ) ), array( 'ajax_hide', array( 'on' => '0' ) ), array( 'ajax_notice_read', array( 'lead_id' => '101', 'mark' => str_repeat( 'a', 40 ) ) ) ) as $try ) {
				$r = $this->press( $try[0], $uid, $try[1] );
				$this->assertSame( array( false, 403 ), array( $r->ok, $r->status ), $try[0] . ' by ' . $uid );
			}
		}
		$this->assertSame( 403, $this->press( 'ajax_release', self::ALEX, $post, 'bad' )->status, 'nor a press without this page\'s nonce' );
		$this->assertTrue( ZPREP_Match::hide_on() );
		$this->assertNotContains( '1001', self::numbers( $this->queue( self::JORDAN ) ) );

		$this->assertTrue( $this->press( 'ajax_release', self::CASEY, $post )->ok );
		$this->assertContains( '1001', self::numbers( $this->queue( self::JORDAN ) ) );
		$this->assertTrue( $this->press( 'ajax_release', self::CASEY, $post + array( 'undo' => '1' ) )->ok );
		$this->assertNotContains( '1001', self::numbers( $this->queue( self::JORDAN ) ) );
	}

	public function test_a_press_on_an_old_screen_releases_nothing(): void {
		$this->check_on();
		$v = $this->by_number( $this->queue( self::ALEX ) )['1001']['match'];
		$this->approved[0] = self::est_row( '1001', '71', array( 'Side panel' => 2, 'Shelf' => 3 ) );
		$this->queue( self::ALEX );
		$r = $this->press( 'ajax_release', self::ALEX, array( 'key' => $v['key'], 'release_fp' => $v['release_fp'] ) );
		$this->assertSame( array( false, true ), array( $r->ok, $r->data['reload'] ) );
		$this->assertStringContainsString( 'changed since the list was loaded', $r->getMessage() );
		foreach ( array( array(), array( 'key' => $v['key'], 'release_fp' => 'short' ), array( 'key' => "'; --", 'release_fp' => $v['release_fp'] ), array( 'key' => array( 'x' ), 'release_fp' => array( 'y' ) ) ) as $bad ) {
			$this->assertFalse( $this->press( 'ajax_release', self::ALEX, $bad )->ok );
		}
	}

	public function test_only_an_administrator_turns_the_hiding_on(): void {
		$this->assertFalse( $this->press( 'ajax_hide', self::ALEX, array( 'on' => '1' ) )->ok, 'not while no job is checked' );
		$this->check_on( array( 'decide' => 'billing' ) );
		$this->assertSame( 403, $this->press( 'ajax_hide', self::CASEY, array( 'on' => '1' ) )->status, 'a manager by role may release, not change a setting' );
		$r = $this->press( 'ajax_hide', self::ALEX, array( 'on' => '1' ) );
		$this->assertSame( array( true, array( 'hide' => true ) ), array( $r->ok, $r->data ) );
		$this->assertSame( 'billing', ZPREP_Match::settings()['decide'], 'and nothing else about the check changes' );
		$this->press( 'ajax_hide', self::ALEX, array( 'on' => '0' ) );
		$this->assertFalse( ZPREP_Match::hide_on() );
	}
}
