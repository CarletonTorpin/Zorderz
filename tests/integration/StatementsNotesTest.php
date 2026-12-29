<?php
/**
 * The statements of Notes (a reminder nobody else chose, a note read by one reader at a time, the lists) and of Prep's
 * check of a job against its bill (one row a job, a release that a later check outruns).
 *
 * @package Zorderz\Tests
 */

final class StatementsNotesTest extends ZDZ_Database_Case {

	const NOW = 1772618400; // 2026-03-04 10:00:00 UTC
	const JOB = '01J8ZQ4T7M0000000000000001';

	/** Now, as the tests move it. */
	private $now = self::NOW;

	public function set_up() {
		parent::set_up();
		$this->now           = self::NOW;
		ZNOTE_Notes::$clock = function () { return $this->now; };
		ZNOTE_Notes::flush_memo();
	}

	public function tear_down() {
		ZNOTE_Notes::$clock = null;
		ZNOTE_Notes::flush_memo();
		parent::tear_down();
	}

	private function note( int $uid, array $more = array() ): int {
		return $this->put( 'zdz_notes', $more + array( 'author_id' => $uid, 'body' => "a note \u{1F4DD}", 'created_at' => gmdate( 'Y-m-d H:i:s', self::NOW - 60 ), 'updated_at' => gmdate( 'Y-m-d H:i:s', self::NOW - 60 ) ) );
	}

	private function note_row( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZNOTE_DB::notes() . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/* ── Notes ──────────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_note_from_its_words_to_its_end(): void {
		$uid = $this->person( 'Riley Park' );
		$r   = ZNOTE_Notes::add( $uid, array( 'body' => "Bring the \"long\" ladder \u{1FA9C}\n\n\nand it's done", '_no_guess' => true ) );
		$this->assertTrue( $r['ok'], (string) wp_json_encode( $r ) );
		$id = $r['id'];
		$this->assertSame( "Bring the \"long\" ladder \u{1FA9C}\n\nand it's done", $this->note_row( $id )['body'] );
		$this->assertTrue( ZNOTE_Notes::edit( $uid, $id, 'Bring both' )['ok'] );
		$day = ZNOTE_Today::today();
		$this->assertTrue( ZNOTE_Notes::set_when( $uid, $id, 'date', $day )['ok'] );
		$this->assertSame( array( 'date', $day, 'person' ), array( $this->note_row( $id )['when_kind'], $this->note_row( $id )['when_date'], $this->note_row( $id )['when_by'] ) );
		$this->assertCount( 1, ZNOTE_Today::for_user( $uid )['items'] );
		$this->assertTrue( ZNOTE_Notes::set_done( $uid, $id, true )['ok'] );
		$this->assertTrue( ZNOTE_Notes::set_done( $uid, $id, true )['ok'], 'pressed again' );
		$this->assertSame( array( $id => true ), ZNOTE_Notes::done_for( $uid, array( $id, $id + 1 ) ) );
		$this->assertTrue( ZNOTE_Notes::set_when( $uid, $id, 'none' )['ok'] );
		$this->assertNull( $this->note_row( $id )['when_date'] );
		$this->assertSame( array(), ZNOTE_Notes::done_for( $uid, array( $id ) ), 'a new time is a new reminder' );
		$this->assertCount( 1, ZNOTE_Notes::mine( $uid )['items'] );
		$this->assertTrue( ZNOTE_Notes::remove( $uid, $id )['ok'] );
		$this->assertCount( 0, ZNOTE_Notes::mine( $uid )['items'] );
		$this->assertGreaterThanOrEqual( 4, (int) $this->value( 'SELECT COUNT(*) FROM ' . ZNOTE_DB::log() . ' WHERE note_id = %d', $id ) );
	}

	/** "Tell the people on it": the newest time each note's people were told, and nothing for the others. */
	public function test_when_the_people_of_a_job_were_told(): void {
		$uid = $this->person( 'Riley Park' );
		$a   = $this->note( $uid );
		$b   = $this->note( $uid );
		foreach ( array( array( $a, 'tell', self::NOW - 86400 * 2 ), array( $a, 'tell', self::NOW - 86400 ), array( $a, 'share', self::NOW ), array( $b, 'share', self::NOW ) ) as $l ) {
			$this->put( 'zdz_note_log', array( 'note_id' => $l[0], 'user_id' => $uid, 'action' => $l[1], 'logged_at' => gmdate( 'Y-m-d H:i:s', $l[2] ) ) );
		}
		$told = ZNOTE_Notes::told_on( array( $a, $b, 0 ) );
		$this->assertSame( array( $a ), array_keys( $told ) );
		$this->assertStringContainsString( '3', $told[ $a ] );
		$this->assertSame( array(), ZNOTE_Notes::told_on( array() ) );
	}

	/** The reader sets a time only while nobody chose one, checked in the statement that writes it. */
	public function test_the_reader_never_sets_over_a_person(): void {
		$uid = $this->person( 'Riley Park' );
		$day = ZNOTE_Today::today();
		$id  = $this->note( $uid );
		$this->assertTrue( ZNOTE_Notes::set_when( $uid, $id, 'date', $day, 'charts' )['ok'] );
		$this->assertSame( array( 'date', $day, 'charts' ), array( $this->note_row( $id )['when_kind'], $this->note_row( $id )['when_date'], $this->note_row( $id )['when_by'] ) );
		$this->assertTrue( ZNOTE_Notes::set_when( $uid, $id, 'none', '', 'charts' )['ok'] );
		$this->assertSame( array( 'none', null ), array( $this->note_row( $id )['when_kind'], $this->note_row( $id )['when_date'] ), 'no day is no day, never an empty one' );
		foreach ( array( 'person', 'said' ) as $by ) {
			$other = $this->note( $uid );
			$this->assertTrue( ZNOTE_Notes::set_when( $uid, $other, 'date', $day, $by )['ok'] );
			$this->assertFalse( ZNOTE_Notes::set_when( $uid, $other, 'none', '', 'charts' )['ok'] );
			$this->assertSame( $day, $this->note_row( $other )['when_date'] );
		}
	}

	public function test_one_reader_at_a_time(): void {
		$at    = function ( int $in ) { return gmdate( 'Y-m-d H:i:s', self::NOW + $in ); };
		$id    = $this->note( 5, array( 'read_state' => 'queued', 'read_after' => $at( 120 ), 'read_json' => '{"t":0,"h":"x"}' ) );
		$claim = function ( int $id, bool $own ) { return self::call( 'ZNOTE_Read', 'claim', $id, $own ); };
		$this->assertSame( '', $claim( $id, false ), 'its time has not come' );
		$mark = $claim( $id, true );
		$this->assertNotSame( '', $mark, 'the request that saved it may take it at once' );
		$this->assertSame( '', $claim( $id, true ), 'somebody is reading it' );
		$this->now = self::NOW + ZNOTE_Read::LEASE_S + 1;
		$again     = $claim( $id, false );
		$this->assertNotSame( '', $again, 'that reader ran out of time' );
		$this->assertNotSame( $mark, $again );
		$gone = $this->note( 5, array( 'read_state' => 'queued', 'deleted_at' => $at( 0 ) ) );
		$this->assertSame( '', $claim( $gone, true ) );
		if ( ! ZNOTE_Read::on() ) {
			ZNOTE_Read::run_queue();
			$this->assertSame( array( 'none', null ), array( $this->note_row( $id )['read_state'], $this->note_row( $id )['read_after'] ), 'turned off: nothing waits' );
		}
	}

	/** Shared notes of a job and of a marketing item, and what is due today. */
	public function test_notes_kept_with_something(): void {
		$n     = 'ZNOTE_Notes';
		$uid   = $this->person( 'Riley Park' );
		$today = ZNOTE_Today::today();
		$on    = array( 'anchor_kind' => 'project', 'anchor_id' => self::JOB, 'share' => 'job' );
		$one   = $this->note( $uid + 1, $on + array( 'when_kind' => 'date', 'when_date' => $today ) );
		$mine  = $this->note( $uid, array( 'share' => 'me' ) + $on );
		$this->note( $uid + 1, array( 'share' => 'me' ) + $on );
		$this->note( $uid + 1, array( 'anchor_id' => strtolower( self::JOB ), 'share' => 'me' ) + $on );
		$mkt   = $this->note( $uid + 1, array( 'share' => 'job', 'mkt_ref' => 'sign:111', 'when_kind' => 'date', 'when_date' => $today ) );
		$ids   = function ( array $rows ) { return array_map( 'intval', array_column( $rows, 'id' ) ); };
		$kept  = self::call( $n, 'kept_with', 'project', self::JOB, $uid );
		$this->assertSame( array( array( $mine, $one ), 0 ), array( $ids( $kept['items'] ), $kept['more'] ), 'the newest first, and nobody\'s own' );
		$this->assertSame( array( $mkt ), $ids( self::call( $n, 'kept_with', 'mkt', 'sign:111', $uid )['items'] ) );
		$since = array( gmdate( 'Y-m-d H:i:s', self::NOW - 86400 ), $today, $today );
		$this->assertSame( array( $one ), $ids( self::call( 'ZNOTE_Today', 'shared', "anchor_kind = 'project' AND anchor_id", array( self::JOB, 'x' ), $uid, $since ) ) );
		$this->assertSame( array( $mkt ), $ids( self::call( 'ZNOTE_Today', 'shared', 'mkt_ref', array( 'sign:111' ), $uid, $since ) ) );
	}

	/* ── Prep: a job held to its bill ───────────────────────────────────────────────────────────────────────── */

	public function test_a_job_is_checked_and_released(): void {
		global $wpdb;
		$check = function ( string $release_fp, array $codes = array( 'qty' ) ): array {
			return array( 'key' => 'e1001', 'est_number' => '1001', 'lead_id' => 7, 'answer' => 'differs', 'codes' => $codes, 'fp' => 'f1', 'lead_fp' => 'l1', 'release_fp' => $release_fp, 'people' => 1 );
		};
		$row = function () { return ZPREP_Match_Store::rows_for( array( 'e1001', 'e1002' ) )['e1001'] ?? null; };
		ZPREP_Match_Store::keep( $check( 'r1' ), null, array(), self::NOW );
		$this->means_fault( '/Duplicate entry|UNIQUE constraint/i' ); // two requests make the same row: the second is refused, and nobody hears of it
		ZPREP_Match_Store::keep( $check( 'r9' ), null, array(), self::NOW );
		$this->assertSame( 'r1', $row()['release_fp'] );
		$codes = array_values( array_filter( array( 'qty', 'count', 'size', 'color' ), function ( $c ) { return ZPREP_Match::can_release( array( 'key' => 'e1001', 'codes' => array( $c ) ) ); } ) );
		$this->assertNotEmpty( $codes, 'a code a manager may release' );
		ZPREP_Match_Store::keep( $check( 'r2', array( $codes[0] ) ), $row(), array(), self::NOW + 60 );
		$this->assertSame( array( 'r2', $codes[0], '2026-03-04 10:01:00' ), array( $row()['release_fp'], $row()['codes'], $row()['changed_at'] ) );
		$this->assertSame( 'moved', ZPREP_Match_Store::release( 'e1001', 'r1', 3, self::NOW + 70 ), 'the manager was shown an older one' );
		$this->assertSame( 'gone', ZPREP_Match_Store::release( 'e1002', 'r1', 3, self::NOW + 70 ) );
		$this->assertSame( '', ZPREP_Match_Store::release( 'e1001', 'r2', 3, self::NOW + 80 ) );
		$this->assertSame( array( 'r2', '3', '2026-03-04 10:01:20' ), array( $row()['released_fp'], $row()['released_by'], $row()['released_at'] ) );
		$this->assertSame( '', ZPREP_Match_Store::release( 'e1001', '', 3, self::NOW + 90, true ) );
		$this->assertSame( array( '', null ), array( $row()['released_fp'], $row()['released_at'] ) );
		ZPREP_Match_Store::keep_rows( 'e1001', 'n1', 12 );
		$this->assertSame( array( '12', 'n1' ), array( $row()['rows_total'], $row()['rows_fp'] ) );
		delete_transient( 'zprep_match_pruned' );
		$wpdb->update( ZPREP_Match_Store::table_name(), array( 'checked_at' => '2020-01-01 00:00:00' ), array( 'job_key' => 'e1001' ) );
		ZPREP_Match_Store::prune( self::NOW );
		$this->assertNull( $row() );
	}
}
