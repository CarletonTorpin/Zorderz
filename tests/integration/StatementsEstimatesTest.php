<?php
/**
 * Estimates' statements beside the desk's: the follow-up e-mails that go once, the notes about a changed line, what was
 * changed in the billing system itself, the estimates that exist only there, and which estimates are due.
 *
 * @package Zorderz\Tests
 */

final class StatementsEstimatesTest extends ZDZ_Database_Case {

	const NOW = 1772618400; // 2026-03-04 10:00:00 UTC

	public function set_up() {
		parent::set_up();
		ZEST_Reach::$now = self::NOW;
		ZEST_Follow_Clock::reset();
		ZEST_Salesperson::flush();   // whose code is whose is read once a request, and each test is one
		ZEST_Change_Note::$scheduler = function () {}; // no cron is started
	}

	public function tear_down() {
		ZEST_Reach::$now             = null;
		ZEST_Change_Note::$scheduler = null;
		ZEST_Follow_Clock::reset();
		parent::tear_down();
	}

	private static function ago( int $ago ): string {
		return gmdate( 'Y-m-d H:i:s', self::NOW - $ago );
	}

	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => self::ago( 86400 * 30 ) ) );
	}

	/* ── Who sold it ────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_person_behind_an_invoice_is_the_one_who_made_its_estimate(): void {
		$alex   = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$jordan = $this->person( 'Jordan Lee', 'zdz_sales', 'JL' );
		$typist = $this->person( 'Sam Hill', 'zdz_operator', 'SH' );
		$this->estimate( array( 'billing_doc_num' => '1001', 'billing_invoice_id' => '501', 'created_by' => $alex ) );
		$this->estimate( array( 'billing_doc_num' => '1002', 'billing_invoice_num' => '0000502', 'created_by' => $alex, 'salesperson' => 'JL' ) );
		$this->estimate( array( 'billing_doc_num' => '1003', 'created_by' => $typist ) );
		$this->estimate( array( 'billing_doc_num' => '1004', 'created_by' => $alex ) );
		$this->estimate( array( 'billing_doc_num' => '1004', 'created_by' => $jordan ) );
		$this->estimate( array( 'billing_doc_num' => '1005', 'created_by' => $jordan, 'pv_test' => 9 ) );
		$ask = static function ( string $n, string $e = '' ): array { return array( 'number' => $n, 'estimate_number' => $e ); };
		$got = ZEST_Salesperson::who_sold( array( 501 => $ask( '0000501' ), 502 => $ask( '0000502' ), 503 => $ask( '0000503', '1003' ), 504 => $ask( '0000504', '1004' ), 505 => $ask( '0000505', '1005' ), 506 => $ask( '' ), 507 => $ask( '0000507', '1001' ) ) );
		$this->assertSame( array( 'user_id' => $alex, 'name' => 'Alex Reed', 'code' => 'AR', 'estimate' => '1001' ), $got[501] );
		$this->assertSame( array( $jordan, 'JL', '1002' ), array( $got[502]['user_id'], $got[502]['code'], $got[502]['estimate'] ), 'the person it names, not the one who typed it' );
		$this->assertSame( $alex, $got[507]['user_id'], 'by the estimate\'s number' );
		$this->assertSame( array( 501, 502, 507 ), array_keys( $got ), 'nobody for one that somebody typed in for others, for two people, for a test, for one without an estimate' );
		$this->assertSame( array(), ZEST_Salesperson::who_sold( array() ) );
	}

	/* ── A follow-up e-mail ─────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_follow_up_goes_once(): void {
		$draft = function ( int $estimate, int $uid ): int {
			$id = ZEST_Reach::reserve( $estimate, $uid, 'email', str_repeat( 's', 30 ), str_repeat( "\u{00E9}", 90 ) );
			$this->assertGreaterThan( 0, $id );
			$this->assertTrue( ZEST_Reach::fill( $id, 'Your estimate', "Hello,\nit is \"ready\" \u{1F4D0}", 'a-model' ) );
			return $id;
		};
		$a = $draft( 7, 11 );
		$this->assertFalse( ZEST_Reach::fill( $a, 'Your estimate', 'other words', 'a-model' ), 'the words came once already' );
		$this->assertSame( array( 'draft', "Hello,\nit is \"ready\" \u{1F4D0}", str_repeat( "\u{00E9}", 80 ) ), array( ZEST_Reach::get( $a )['state'], ZEST_Reach::get( $a )['ai_body'], ZEST_Reach::get( $a )['first_name'] ) );
		$this->assertFalse( ZEST_Reach::recent_sent( 7, 'alex@example.com', 0 ) );
		$this->assertTrue( ZEST_Reach::claim( $a, 'Alex@Example.com' ) );
		$this->assertFalse( ZEST_Reach::claim( $a, 'Alex@Example.com' ), 'the second press' );
		$this->assertTrue( ZEST_Reach::own_open( 7, 11 )['going'] );
		$this->assertNull( ZEST_Reach::own_open( 7, 12 ) );
		ZEST_Reach::release( $a );
		$this->assertNull( ZEST_Reach::own_open( 7, 11 ) );
		$this->assertTrue( ZEST_Reach::claim( $a, 'Alex@Example.com' ), 'nothing went, so it can go' );
		$this->assertFalse( ZEST_Reach::resolve( $a, true ), 'on its way this moment: nobody says how it went yet' );
		$b = $draft( 8, 12 );
		$this->assertTrue( ZEST_Reach::recent_sent( 8, 'ALEX@example.com', $b ), 'the same address, for another estimate' );
		$this->assertTrue( ZEST_Reach::recent_sent( 7, 'sam@example.com', $b ), 'the same estimate, to another address' );
		$this->assertFalse( ZEST_Reach::recent_sent( 8, 'sam@example.com', $b ) );
		$this->assertSame( (string) $a, ZEST_Reach::other_going( 7, 0 )['id'] );
		$this->assertNull( ZEST_Reach::other_going( 7, $a ) );
		ZEST_Reach::settle( $a, 'lost', 'Your estimate', 'as it went', true );
		$this->assertSame( array( 'unsure', '1' ), array( ZEST_Reach::get( $a )['state'], ZEST_Reach::get( $a )['edited'] ) );
		$this->assertTrue( ZEST_Reach::resolve( $a, true ) );
		$this->assertFalse( ZEST_Reach::resolve( $a, false ), 'said already' );
		$this->assertTrue( ZEST_Reach::mark_mailed( $b, 12, 8, 'sam@example.com' ) );
		$this->assertFalse( ZEST_Reach::mark_mailed( $b, 12, 8, 'sam@example.com' ) );
		$this->assertSame( array( 1, 1, 0 ), array( ZEST_Reach::drafts_today( 11 ), ZEST_Reach::drafts_today( 12, $b ), ZEST_Reach::drafts_today( 12, $a ) ) );
		$this->assertSame( array( 7, 8 ), array_map( 'intval', array_column( ZEST_Reach::others( 'email', 7, true ), 'estimate_id' ) ), 'its own first' );
		$this->assertSame( array( 8 ), array_map( 'intval', array_column( ZEST_Reach::others( 'email', 7, false ), 'estimate_id' ) ) );
		$this->assertCount( 0, ZEST_Reach::others( 'text', 7, true ) );
	}

	/** An e-mail recorded as a try within a day counts, one that is older does not. */
	public function test_an_email_recorded_by_hand_counts(): void {
		$try = function ( int $estimate, int $ago ) {
			$this->put( 'zest_followups', array( 'estimate_id' => $estimate, 'state' => 'done', 'sent_at' => self::ago( $ago ), 'answered_at' => self::ago( $ago ), 'try_notes' => wp_json_encode( array( array( 'channel' => 'email', 'at' => self::ago( $ago ), 'by' => 1 ) ) ) ) );
		};
		$try( 7, 3600 );
		$try( 8, 86400 * 3 );
		$this->assertTrue( ZEST_Reach::mailed_recently( 7 ) );
		$this->assertFalse( ZEST_Reach::mailed_recently( 8 ) );
	}

	/* ── A changed line, told to the CRM ────────────────────────────────────────────────────────────────────── */

	public function test_a_saved_changes_note(): void {
		$c      = 'ZEST_Change_Note';
		$change = function ( string $batch, array $more = array() ) {
			return $this->put( 'zest_line_changes', $more + array( 'batch' => $batch, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'doc_kind' => 'estimate', 'billing_id' => '1001', 'doc_number' => '1001', 'change_type' => 'edit', 'field' => 'qty', 'before_text' => '1', 'after_text' => '2', 'before_amount' => '50.00', 'after_amount' => null, 'state' => 'saved' ) );
		};
		$lead = function ( string $batch ) { return array_values( array_unique( array_map( 'intval', $GLOBALS['wpdb']->get_col( 'SELECT crm_lead FROM ' . self::t( 'zest_line_changes' ) . " WHERE batch = '{$batch}' ORDER BY id" ) ) ) ); };
		$one  = $change( 'aa01' );
		$change( 'aa01' );
		$change( 'aa02', array( 'state' => 'failed' ) );
		$this->assertTrue( ZEST_Change_Note::queue( 'aa01' ) );
		$this->assertFalse( ZEST_Change_Note::queue( 'aa01' ), 'it waits already' );
		$this->assertFalse( ZEST_Change_Note::queue( 'aa02' ), 'a change that was not saved gets no note' );
		$this->assertSame( array( ZEST_Change_Note::QUEUED ), $lead( 'aa01' ) );
		$this->assertSame( ZEST_Change_Note::NO_LEAD, self::call( $c, 'post', 'aa01', true, '' ), 'no CRM here, so no lead' );
		$this->assertSame( array( ZEST_Change_Note::NO_LEAD ), $lead( 'aa01' ), 'both lines of the change' );
		$this->assertNull( self::call( $c, 'post', 'aa01', true, '' ), 'nothing is queued' );
		$this->assertNull( self::call( $c, 'post', 'aa01', true, 'refused' ), 'the CRM did not refuse it' );
		$this->assertSame( ZEST_Change_Note::NO_LEAD, self::call( $c, 'post', 'aa01', true, 'person' ), 'somebody pressed: it is looked at again' );
		$change( 'aa03', array( 'crm_lead' => ZEST_Change_Note::NO_LEAD ) );
		$change( 'aa04', array( 'crm_lead' => ZEST_Change_Note::POSTING ) );
		$change( 'aa05', array( 'crm_lead' => ZEST_Change_Note::REFUSED, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 * 8 ) ) );
		$change( 'aa06', array( 'crm_lead' => ZEST_Change_Note::QUEUED, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
		$this->assertSame( array( 'aa01', 'aa03', 'aa06' ), self::call( $c, 'untold_batches', 'estimate', '1001', 10 ), 'one on its way and one of last week are not among them' );
		$this->assertSame( array( 'aa01' ), self::call( $c, 'untold_batches', 'estimate', '1001', 1 ) );
		$change( 'aa08', array( 'billing_id' => 'row:41', 'change_type' => 'qty' ) );
		$saves = static function ( ...$of ): array { return array_column( ZEST_Billing_View::history( 'estimate', ...$of ), 'save' ); };
		$this->assertSame( array( 'aa08' ), $saves( 'row:41' ), 'an estimate that only this app has' );
		$this->assertSame( array( 'aa08', 'aa06', 'aa05', 'aa04', 'aa03', 'aa01', 'aa01' ), $saves( '1001', true, 'row:41' ), 'once the billing system has it, both parts of its list' );
		$row = array( 'id' => $one, 'doc_kind' => 'estimate', 'billing_id' => '1001' );
		$this->assertFalse( self::call( $c, 'later_noted', array( $row ) ) );
		$change( 'aa07', array( 'crm_lead' => 77 ) );
		$this->assertTrue( self::call( $c, 'later_noted', array( $row ) ) );
	}

	/* ── Changed in the billing system itself ───────────────────────────────────────────────────────────────── */

	/** A document as the billing system answers it. */
	private static function doc( string $qty, string $updated, array $more = array() ): array {
		return $more + array(
			'id'              => 1001,
			'estimateid'      => 1001,
			'estimate_number' => '1001',
			'vis_state'       => 0,
			'updated'         => $updated,
			'lines'           => array( array( 'lineid' => 1, 'name' => '12x24', 'description' => 'White', 'qty' => $qty, 'unit_cost' => array( 'amount' => '50.00', 'code' => 'USD' ), 'amount' => array( 'amount' => '50.00', 'code' => 'USD' ) ) ),
		);
	}

	public function test_a_change_made_elsewhere_is_noticed_once_and_told_once(): void {
		global $wpdb;
		update_option( ZEST_Outside_Watch::TABLE_OPT, ZEST_Outside_Watch::TABLE_VER );
		$see = function ( array $doc, int $later = 0 ) { return ZEST_Outside_Watch::consider( $doc, 'estimate', self::NOW + $later ); };
		$this->assertSame( 'new', $see( self::doc( '1', '2026-03-01 10:00:00' ) ) );
		$this->assertSame( 'same', $see( self::doc( '1', '2026-03-01 10:00:00' ), 60 ) );
		$this->assertSame( 'changed', $see( self::doc( '2', '2026-03-02 10:00:00' ), 120 ) );
		$this->assertSame( 'same', $see( self::doc( '2', '2026-03-02 10:00:00' ), 180 ) );
		$this->assertSame( 'stale', $see( self::doc( '1', '2026-03-01 10:00:00' ), 240 ), 'an answer from before the change' );
		$row = ZEST_Outside_Watch::row( 'estimate', '1001' );
		$this->assertCount( 1, json_decode( $row['pending'], true ) );
		// two reads see the next change at once: the copy they both read is there for one of them
		$this->assertSame( 1, $wpdb->update( ZEST_Outside_Watch::table(), array( 'hash' => str_repeat( 'a', 64 ) ), array( 'id' => $row['id'], 'hash' => $row['hash'] ) ) );
		$this->assertSame( 0, $wpdb->update( ZEST_Outside_Watch::table(), array( 'hash' => str_repeat( 'b', 64 ) ), array( 'id' => $row['id'], 'hash' => $row['hash'] ) ) );
		$wpdb->update( ZEST_Outside_Watch::table(), array( 'hash' => $row['hash'] ), array( 'id' => $row['id'] ) );

		$this->assertCount( 0, ZEST_Outside_Watch::due( self::NOW + 130, 10 ), 'not in its first minute' );
		$this->assertSame( array( $row['id'] ), array_column( ZEST_Outside_Watch::due( self::NOW + 300, 10 ), 'id' ) );
		$claimed = ZEST_Outside_Watch::claim( (int) $row['id'], self::NOW + 300 );
		$this->assertSame( '3', $claimed['note_state'] );
		$this->assertNull( ZEST_Outside_Watch::claim( (int) $row['id'], self::NOW + 301 ), 'a note is on its way' );
		$again = ZEST_Outside_Watch::claim( (int) $row['id'], self::NOW + 300 + ZEST_Outside_Watch::CLAIM_STALE + 1 );
		$this->assertSame( '2', $again['note_tries'], 'one that never came back is taken up again' );
		$this->assertSame( 'changed', $see( self::doc( '3', '2026-03-03 10:00:00' ), 1300 ), 'while the note is posted' );
		ZEST_Outside_Watch::mark_note( $again, 77, self::NOW + 1400 );
		$row = ZEST_Outside_Watch::row( 'estimate', '1001' );
		$this->assertSame( array( '1', '77', 1, 1 ), array( $row['note_state'], $row['note_lead'], count( json_decode( $row['pending'], true ) ), count( json_decode( $row['told'], true )['entries'] ) ), 'what came meanwhile still waits' );
		ZEST_Outside_Watch::mark_note( ZEST_Outside_Watch::claim( (int) $row['id'], self::NOW + 1500 ), ZEST_Outside_Watch::NO_LEAD, self::NOW + 1500 );
		$this->assertSame( '-1', ZEST_Outside_Watch::row( 'estimate', '1001' )['note_state'] );
		$this->assertCount( 0, ZEST_Outside_Watch::due( self::NOW + 1600, 10 ) );
		$this->assertCount( 1, ZEST_Outside_Watch::due( self::NOW + 1600 + ZEST_Outside_Watch::RETRY_EVERY, 10 ) );
		ZEST_Outside_Watch::app_maybe_wrote( 'estimate', '1001' );
		$this->assertSame( '1', ZEST_Outside_Watch::row( 'estimate', '1001' )['app_flag'] );
		ZEST_Outside_Watch::prune( self::NOW + 1600 );
		$this->assertNotNull( ZEST_Outside_Watch::row( 'estimate', '1001' ) );
		ZEST_Outside_Watch::prune( self::NOW + 86400 * ( ZEST_Outside_Watch::KEEP_DAYS + 1 ) );
		$this->assertNull( ZEST_Outside_Watch::row( 'estimate', '1001' ) );
	}

	/* ── Estimates that exist only in the billing system ────────────────────────────────────────────────────── */

	public function test_estimates_this_app_has_no_row_for(): void {
		$led = function ( int $id, string $day, array $more = array() ) {
			$this->put( 'zana_ledger_estimates', $more + array( 'estimate_id' => $id, 'estimate_number' => (string) $id, 'customer_name' => 'Alex Example', 'est_date' => $day, 'amount' => '100.00', 'mix' => '{"Lamps":80,"Other":20}', 'synced_at' => '2026-03-04 09:00:00' ) );
		};
		$led( 1001, '2026-03-01' );
		$led( 1002, '2026-03-02' );
		$led( 1003, '2026-03-02' );
		$led( 1004, '2026-03-03', array( 'accepted' => 1 ) );
		$led( 1005, '2026-03-03', array( 'vis_state' => 2, 'invoiced' => 1 ) );
		$led( 1006, '2026-03-03', array( 'vis_state' => 2 ) );
		$led( 1007, '2026-03-03', array( 'vis_state' => 1, 'invoiced' => 1 ) );
		$led( 1008, '2020-03-03' );
		$this->estimate( array( 'billing_doc_id' => '1001' ) );
		$this->estimate( array( 'billing_doc_id' => '' ) );
		$this->estimate( array( 'billing_doc_id' => 'not-a-number' ) );
		$got = ZEST_Book::fb_estimates( true, 50, '2026-03-04' );
		$this->assertTrue( $got['ok'], $got['why'] );
		$ids = function ( bool $open, int $limit = 50 ) { return array_map( 'intval', array_column( ZEST_Book::fb_estimates( $open, $limit, '2026-03-04' )['rows'], 'fb_estimate_id' ) ); };
		$this->assertSame( array( 1003, 1002 ), $ids( true ), 'open ones, the newest first' );
		$this->assertSame( array( 1005, 1004, 1003, 1002, 1008 ), $ids( false ), 'an archived one when it was won, never a deleted one' );
		$this->assertSame( array( 1005, 1004 ), $ids( false, 2 ) );
		$this->assertTrue( ZEST_Book::fb_estimates( false, 2, '2026-03-04' )['more'] );
		$led( 1009, '2026-03-01', array( 'customer_name' => "Sam O'Sample" ) );
		foreach ( array( "O'Sample", "O\u{2019}Sample", '1009' ) as $q ) {
			$this->assertSame( array( 1009 ), array_map( 'intval', array_column( ZEST_Book::fb_estimates( false, 50, '2026-03-04', $q )['rows'], 'fb_estimate_id' ) ), $q );
		}
	}

	/* ── Where an estimate stands ───────────────────────────────────────────────────────────────────────────── */

	/** Several rows of one estimate are read as one: by its id in the billing system, which is a text. */
	public function test_the_rows_of_one_estimate_are_read_as_one(): void {
		$this->estimate( array( 'billing_doc_id' => '1001', 'sent_at' => self::ago( 5000 ), 'billing_status' => 2, 'billing_status_at' => self::ago( 4000 ) ) );
		$this->estimate( array( 'billing_doc_id' => '1001', 'sent_at' => self::ago( 3000 ), 'billing_status' => 2, 'billing_status_at' => self::ago( 2000 ) ) );
		$this->estimate( array( 'billing_doc_id' => '01001', 'sent_at' => self::ago( 10 ), 'accepted_at' => self::ago( 5 ) ) );
		$this->estimate( array( 'billing_doc_id' => '1002', 'doc_type' => 'invoice' ) );
		$got = ZEST_Follow_Clock::siblings( array( '1001', '01001', '1002', '' ) );
		ksort( $got, SORT_STRING );
		$this->assertSame( array( '01001', '1001' ), array_map( 'strval', array_keys( $got ) ) );
		$this->assertSame( array( self::ago( 3000 ), false, 2, self::ago( 4000 ) ), array( $got['1001']['sent'], $got['1001']['closed'], $got['1001']['status'], $got['1001']['noticed'] ), 'the newest send, and when it was first noticed' );
		$this->assertTrue( $got['01001']['closed'] );
	}

	/** What the billing system says is kept only from the value that was read, and never lowered. */
	public function test_a_status_is_kept_from_the_value_that_was_read(): void {
		update_option( ZEST_Follow_Clock::OPTION, array( 'enabled' => true ) + ZEST_Follow_Clock::DEFAULTS );
		ZEST_Follow_Clock::reset();
		$id  = $this->estimate( array( 'billing_doc_id' => '1001', 'billing_status' => 1, 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
		$row = function () use ( $id ) { return $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . self::t( 'zest_estimates' ) . " WHERE id = {$id}", ARRAY_A ); };
		$was = $row();
		$this->assertSame( 1, ZEST_Follow_Clock::keep_status( array( $was ), array( 'status' => 2 ) ) );
		$this->assertSame( '2', $row()['billing_status'] );
		$this->assertNotEmpty( $row()['billing_status_at'] );
		$this->assertSame( 0, ZEST_Follow_Clock::keep_status( array( $was ), array( 'status' => 2 ) ), 'another pass read the row before this one wrote it' );
		$this->assertSame( 0, ZEST_Follow_Clock::keep_status( array( $row() ), array( 'status' => 1 ) ) );
	}

	/** The estimates that need somebody now. */
	public function test_what_is_due(): void {
		update_option( ZEST_Follow_Clock::OPTION, array( 'enabled' => true ) + ZEST_Follow_Clock::DEFAULTS );
		ZEST_Follow_Clock::reset();
		$days = function ( int $n ) { return gmdate( 'Y-m-d H:i:s', time() - 86400 * $n ); };
		$due  = $this->estimate( array( 'billing_doc_id' => '1001', 'billing_status' => 2, 'sent_at' => $days( 8 ), 'created_at' => $days( 9 ) ) );
		$two  = $this->estimate( array( 'billing_doc_id' => '1001', 'billing_status' => 2, 'sent_at' => $days( 8 ), 'created_at' => $days( 8 ) ) );
		$this->estimate( array( 'billing_doc_id' => '1002', 'billing_status' => 2, 'sent_at' => $days( 8 ), 'accepted_at' => $days( 1 ) ) );
		$this->estimate( array( 'billing_doc_id' => '1003', 'billing_status' => 2, 'sent_at' => $days( 0 ) ) );
		$this->estimate( array( 'billing_doc_id' => '1004', 'billing_status' => 2, 'sent_at' => $days( 8 ), 'status' => 'Converted' ) );
		$ids = ZEST_Follow_Clock::due_ids( gmdate( 'Y-m-d' ) );
		$this->assertSame( array( $two ), $ids, "only the newest row of an estimate ({$due} is its older one)" );
	}

	/** Which of them are open, by the last word on each. */
	public function test_the_last_word_on_an_estimate(): void {
		$led = function ( int $id, array $more = array() ) {
			$this->put( 'zana_ledger_estimates', $more + array( 'estimate_id' => $id, 'estimate_number' => (string) $id, 'customer_name' => 'Alex Example', 'est_date' => '2026-03-01', 'amount' => '100.00', 'mix' => '', 'synced_at' => '2026-03-04 09:00:00' ) );
		};
		$led( 1001 );
		$led( 1002, array( 'accepted' => 1 ) );
		$led( 1003, array( 'vis_state' => 1 ) );
		$says = ZEST_Book::says( array( '1001', '1002', '1003', '1004', 'x' ) );
		ksort( $says );
		$this->assertSame( array( 1001, 1002, 1003 ), array_map( 'intval', array_keys( $says ) ) );
		$this->assertSame( array( '2026-03-01', '2026-03-04 09:00:00', 5, 1 ), array( $says['1001']['date'], $says['1001']['at'], $says['1002']['st'], $says['1003']['vis'] ) );
		$old = $this->estimate( array( 'billing_doc_id' => '1001' ) );
		$new = $this->estimate( array( 'billing_doc_id' => '1001' ) );
		foreach ( array( '1002', '1003' ) as $b ) {
			$this->estimate( array( 'billing_doc_id' => $b ) );
		}
		$own  = $this->estimate();
		$rows = $GLOBALS['wpdb']->get_results( 'SELECT * FROM ' . self::t( 'zest_estimates' ) . ' ORDER BY id', ARRAY_A );
		$at   = ZEST_Last_Word::look( $rows );
		$this->assertSame( array( $new, 0 ), array( $at[ $old ]['older'], $at[ $new ]['older'] ) );
		$this->assertSame( array( $new, $own ), array_map( 'intval', array_column( ZEST_Last_Word::open_only( $rows ), 'id' ) ) );
	}

	/** What the billing system said is written down once, beside what is there. */
	public function test_what_the_billing_system_said_is_kept(): void {
		$say = function ( string $id, string $total, int $ago ) { ZEST_Last_Word::heard( array( $id => array( 'amount' => array( 'amount' => $total ), 'vis_state' => 0 ) ), self::NOW - $ago, 0 ); };
		$say( '1001', '120.50', 100 );
		$say( '1002', '80.00', 50 );
		$say( '1001', '90.00', 200 );
		$kept = get_option( ZEST_Last_Word::SAID );
		$this->assertSame( array( self::ago( 100 ), 120.5, 0 ), $kept['of'][1001], 'an earlier word changes nothing' );
		$this->assertSame( array( self::ago( 100 ), 80.0 ), array( $kept['since'], $kept['of'][1002][1] ) );
		$auto = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT autoload FROM ' . $GLOBALS['wpdb']->options . ' WHERE option_name = %s', ZEST_Last_Word::SAID ) );
		$this->assertContains( $auto, array( 'no', 'off' ), 'no page loads it by itself' );
	}

	/** A person's record of a month counts estimates, not how often one was saved. */
	public function test_an_estimate_says_whether_it_has_the_business_s_own_lines(): void {
		$id  = $this->estimate();
		$row = static function () use ( $id ): array { return (array) ZEST_Access::row( $id ); };
		$this->assertFalse( ZEST_Own_Lines::has( $row() ), 'one that nobody put them on has not' );
		ZEST_Own_Lines::got( $id );
		$this->assertTrue( ZEST_Own_Lines::has( $row() ) );
	}

	public function test_the_monthly_record_counts_estimates(): void {
		$alex = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$add  = function ( string $billing, array $more = array() ) use ( $alex ) {
			$this->estimate( $more + array( 'billing_doc_id' => $billing, 'created_by' => $alex, 'created_at' => current_time( 'mysql' ) ) );
		};
		$add( '1001' );
		$add( '1001' );
		$add( '1002' );
		$add( '' );
		$add( '' );
		$add( '1003', array( 'status' => 'imported' ) );
		$add( '1004', array( 'doc_type' => 'invoice' ) );
		ZDZ_Personal_Records::on_estimate_created( $alex );
		$this->assertSame( 4.0, (float) ZDZ_Personal_Records::get_records_for_user( $alex )['most_estimates_in_month']['record_value'], 'two in the billing system, two that are only here' );
	}
}
