<?php
/**
 * What Prep keeps about each job's check (ZPREP_Match_Store): the answers and their history, a release and what takes it
 * back, what stands when the billing system does not answer, and what Prep has seen of a bill over time. The queries run on a
 * real SQL engine.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-match-doubles.php';

final class PrepMatchStoreTest extends ZPrepMatch_Case {

	/** @var int */
	private $now;

	protected function setUp(): void {
		parent::setUp();
		$this->kinds();
		$this->check_on( array( 'decide' => 'office' ) ); // a count that differs waits, so there is something to release
		$this->now = (int) strtotime( self::MEASURED ) + 10 * self::DAY;
	}

	/** Check these cards against these estimates and keep the answers, as the queue does. */
	private function check( array $jobs, array $approved, int $now, bool $answered = true, array $invoices = array() ): array {
		$ix     = ZPREP_Match::index_lists( $approved, $invoices );
		$first  = ZPREP_Match::check_cards( $jobs, $ix, $answered, array(), array(), $now );
		$stored = ZPREP_Match_Store::rows_for( array_column( $first, 'key' ) );
		$checks = ZPREP_Match::check_cards( $jobs, $ix, $answered, $stored, array(), $now );
		foreach ( $checks as $i => $c ) {
			ZPREP_Match_Store::keep( $c, $stored[ $c['key'] ] ?? null, ZPREP_Match::doc_for( $jobs[ $i ], $jobs[ $i ]['match_c'], $ix ), $now, $answered, $jobs[ $i ] );
		}
		return $checks;
	}
	private function kept( string $key = 'est:1001' ): ?array {
		return ZPREP_Match_Store::rows_for( array( $key ) )[ $key ] ?? null;
	}
	private static function job( int $side = 2, array $notes = array() ): array {
		return self::card( '1001', 7, array_merge( array( self::measured( array( 'Side panel' => $side ) ) ), $notes ) );
	}
	private static function est( int $side = 3, array $over = array() ): array {
		return self::est_row( '1001', '77', array( 'Side panel' => $side ), $over );
	}

	public function test_the_table_is_made_on_first_use_and_a_failed_try_is_not_repeated_at_once(): void {
		$this->assertSame( array(), ZPREP_Match_Store::rows_for( array( 'est:1001' ) ) );
		$this->assertSame( ZPREP_Match_Store::DB_SCHEMA, get_option( ZPREP_Match_Store::SCHEMA_OPT ) );
		$this->assertContains( 'bill_json', $this->db->columns( 'wp_zprep_match' ) );
		$this->assertContains( 'job_key', $this->db->indexes( 'wp_zprep_match' ) );

		unset( $GLOBALS['zdz_test_options'][ ZPREP_Match_Store::SCHEMA_OPT ] );
		$this->db->statement( 'DROP TABLE `wp_zprep_match`' );
		$tries                    = 0;
		ZPREP_Match_Store::$delta = static function () use ( &$tries ) { ++$tries; };
		$this->assertFalse( ZPREP_Match_Store::ready() );
		$this->assertFalse( ZPREP_Match_Store::ready() );
		$this->assertSame( 1, $tries );
	}

	public function test_an_answer_is_kept_once_and_written_again_only_when_something_moved(): void {
		$c   = $this->check( array( self::job() ), array( self::est() ), $this->now )[0];
		$row = $this->kept();
		$this->assertSame( array( 'differs', 'count', '7', $c['release_fp'], '', '-1' ), array( $row['answer'], $row['codes'], $row['lead_id'], $row['release_fp'], $row['released_fp'], $row['rows_total'] ) );
		$all = json_encode( $row );
		foreach ( array( 'Example', 'panel', 'Springfield' ) as $word ) {
			$this->assertStringNotContainsString( $word, $all, 'numbers, counts and fingerprints only' );
		}
		$this->check( array( self::job() ), array( self::est() ), $this->now + 60 );
		$this->assertSame( $row, $this->kept(), 'the same answer a minute later writes nothing' );
		$this->check( array( self::job() ), array( self::est() ), $this->now + 600 );
		$again = $this->kept();
		$this->assertNotSame( $row['checked_at'], $again['checked_at'] );
		$this->assertSame( array( $row['changed_at'], $row['history'] ), array( $again['changed_at'], $again['history'] ), 'later it only says it was asked again' );
		$this->check( array( self::job( 3 ) ), array( self::est() ), $this->now + 700 );
		$moved = $this->kept();
		$this->assertSame( 'matched', $moved['answer'] );
		$this->assertSame( array( 'differs', 'matched' ), array_column( json_decode( $moved['history'], true ), 'a' ) );
		$this->assertSame( '1', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zprep_match' ) );
	}

	public function test_a_release_is_of_the_record_as_it_stood(): void {
		$c = $this->check( array( self::job() ), array( self::est() ), $this->now )[0];
		$this->assertFalse( $c['ok'] );
		$this->assertSame( 'moved', ZPREP_Match_Store::release( 'est:1001', str_repeat( 'a', 40 ), 1, $this->now ) );
		$this->assertSame( 'gone', ZPREP_Match_Store::release( 'est:1002', $c['release_fp'], 1, $this->now ) );
		$this->assertSame( '', ZPREP_Match_Store::release( 'est:1001', $c['release_fp'], 1, $this->now ) );
		$history = json_decode( $this->kept()['history'], true );
		$this->assertSame( array( 'released', 1, 'count' ), array( end( $history )['a'], end( $history )['u'], end( $history )['c'] ) );

		$c = $this->check( array( self::job() ), array( self::est() ), $this->now + 60 )[0];
		$this->assertSame( array( 'differs', true, true, 1 ), array( $c['answer'], $c['released'], $c['ok'], $c['released_by'] ), 'it still differs, and it may be made' );

		foreach ( array(
			'a count changed on the bill'      => array( self::job(), self::est( 4 ) ),
			'measurements changed'             => array( self::job( 1 ), self::est() ),
			'a person wrote a note'            => array( self::job( 2, array( 'One more please' ) ), self::est() ),
			'the estimate was invoiced unread' => array( self::job(), self::est( 3, array( 'invoice_statuses' => array( 'sent' ) ) ) ),
		) as $what => $now_is ) {
			$c = ZPREP_Match::check_cards( array( $now_is[0] ), ZPREP_Match::index_lists( array( $now_is[1] ), array() ), true, array( 'est:1001' => $this->kept() ), array(), $this->now + 90 )[0];
			$this->assertSame( array( false, false ), array( $c['released'], $c['ok'] ), $what );
		}

		$this->assertSame( '', ZPREP_Match_Store::release( 'est:1001', '', 1, $this->now + 120, true ) );
		$this->assertSame( array( '', '0' ), array( $this->kept()['released_fp'], $this->kept()['released_by'] ) );
		$history = json_decode( $this->kept()['history'], true );
		$this->assertSame( 'took back', end( $history )['a'] );
	}

	public function test_a_job_nobody_could_open_is_not_released(): void {
		$job            = self::job();
		$job['match_c'] = ZPREP_Match::lead_side( array( 'Call first' ) );
		$c              = $this->check( array( $job ), array( self::est() ), $this->now )[0];
		$this->assertFalse( ZPREP_Match::can_release( $c ) );
		$this->assertSame( 'moved', ZPREP_Match_Store::release( 'est:1001', $c['release_fp'], 1, $this->now ) );
	}

	public function test_what_prep_read_is_held_against_the_record_it_was_read_from(): void {
		$c = $this->check( array( self::job( 3 ) ), array( self::est() ), $this->now )[0];
		$this->assertTrue( $c['ok'] );
		$this->assertFalse( $c['read_known'] );
		ZPREP_Match_Store::keep_rows( 'est:1001', $c['fp'], 2 );
		$c = $this->check( array( self::job( 3 ) ), array( self::est() ), $this->now + 60 )[0];
		$this->assertSame( array( array( 'rows' ), true ), array( $c['codes'], $c['read_known'] ) );
		$c = $this->check( array( self::job( 3, array( 'Call first' ) ) ), array( self::est() ), $this->now + 120 )[0];
		$this->assertSame( array( array( 'note' ), false ), array( $c['codes'], $c['read_known'] ), 'once the record moves, the old reading is not held against it' );
	}

	public function test_while_billing_does_not_answer_a_fresh_answer_stands_and_an_old_one_does_not(): void {
		$this->check( array( self::job( 3 ) ), array( self::est() ), $this->now );
		$row   = $this->kept();
		$later = function ( int $s, array $notes = array() ): array { return $this->check( array( self::job( 3, $notes ) ), array(), $this->now + $s, false )[0]; };
		$c     = $later( 3600 );
		$this->assertSame( array( 'matched', true, true ), array( $c['answer'], $c['ok'], $c['kept'] ) );
		$this->assertSame( $row, $this->kept(), 'and nothing is written about it' );
		$this->assertSame( 'cant', $later( 3600, array( 'Call first' ) )['answer'], 'it does not stand for notes that have moved since' );

		$this->check( array( self::job( 3 ) ), array( self::est() ), $this->now + 3700 );
		$row = $this->kept();
		$this->assertSame( 'cant', $later( 3700 + 7300 )['answer'], 'over two hours old: not checked' );
		$this->assertSame( array( 'cant', $row['checked_at'], $row['bill_json'] ), array( $this->kept()['answer'], $this->kept()['checked_at'], $this->kept()['bill_json'] ), 'when billing last answered, and what it said, stay known' );
		$this->assertTrue( $this->check( array( self::job( 3 ) ), array( self::est() ), $this->now + 12000 )[0]['ok'], 'until it answers again' );

		$GLOBALS['zdz_test_filters']['zprep_match_grace_seconds'] = static function () { return 60; };
		$this->assertSame( 'cant', $later( 12000 + 90 )['answer'] );
	}

	public function test_a_check_the_billing_system_was_not_asked_for_never_makes_a_job_matched(): void {
		$this->check( array( self::job() ), array( self::est() ), $this->now );
		$row  = $this->kept();
		$doc  = ZPREP_Match::doc_side( array( 'estimate_number' => '1001' ), ZPREP_Match::index_lists( array( self::est() ), array() ) );
		$side = self::job( 3 )['match_c'];
		$c    = ZPREP_Match::check_one( $doc, $side, true, $row, 'est:1001', '1001', 7, $this->now + 60 );
		$this->assertSame( 'matched', $c['answer'] );
		ZPREP_Match_Store::keep( $c, $row, $doc, $this->now + 60, false );
		$this->assertSame( 'differs', $this->kept()['answer'] );
		// Nor does it make a row where there is none, or say the billing system answered later than it did.
		ZPREP_Match_Store::keep( array( 'key' => 'est:1009' ) + $c, null, $doc, $this->now, false );
		$this->assertNull( $this->kept( 'est:1009' ) );
		$c = ZPREP_Match::check_one( $doc, self::job( 2, array( 'Call first' ) )['match_c'], true, $row, 'est:1001', '1001', 7, $this->now + 900 );
		ZPREP_Match_Store::keep( $c, $row, $doc, $this->now + 900, false );
		$this->assertSame( array( 'count,note', $row['checked_at'], $row['bill_json'] ), array( $this->kept()['codes'], $this->kept()['checked_at'], $this->kept()['bill_json'] ) );
	}

	public function test_prep_remembers_since_when_the_bill_says_what_it_says(): void {
		$this->check_on();
		$t0  = (int) strtotime( '2026-11-08T12:00:00Z' );
		$est = static function ( int $n ): array { return self::est( $n, array( 'created_at' => '2026-11-07', 'updated' => '' ) ); };
		$old = self::card( '1001', 7, array( self::measured( array( 'Side panel' => 3 ), '1001', array( 'written' => '2026-11-07T12:00:00Z' ) ) ) );
		$this->check( array( $old ), array( $est( 3 ) ), $t0 );
		$seen = function (): array { return json_decode( $this->kept()['bill_json'], true )['seen']; };
		$this->assertSame( array( $t0, 0 ), array( $seen()['since'], $seen()['prev'] ) );

		// Measured again two days later, two of them: the bill said three before that, so the measurements are the newer record.
		$t1 = $t0 + 3 * self::DAY;
		$c  = $this->check( array( self::job() ), array( $est( 3 ) ), $t1 )[0];
		$this->assertSame( array( 'matched', 'notes' ), array( $c['answer'], $c['took'] ) );
		$this->assertSame( $t0, $seen()['since'], 'and it has said so since the first day' );

		// Then the bill goes to four: now the bill is.
		$t2 = $t1 + self::DAY;
		$c  = $this->check( array( self::job() ), array( $est( 4 ) ), $t2 )[0];
		$this->assertSame( array( 'bill', array( 'side' => 4 ) ), array( $c['took'], $c['plan'] ) );
		$this->assertStringContainsString( 'its count changed after the measurements were written', $c['follows'][0] );
		$this->assertSame( array( $t2, $t1 ), array( $seen()['since'], $seen()['prev'] ) );
		$c = $this->check( array( self::job() ), array( $est( 4 ) ), $t2 + self::DAY )[0];
		$this->assertStringContainsString( 'its count changed after', $c['follows'][0], 'still, the day after' );

		// Invoiced with the same lines: another document, not another count. That it changed before is still known.
		$inv = self::inv_row( '5001', '77', array( 'Side panel' => 4 ), array( 'created_at' => '2026-11-14', 'updated' => '' ) );
		$this->check( array( self::job() ), array( $est( 4 ) ), $t2 + 2 * self::DAY, true, array( $inv ) );
		$this->assertSame( $t1, $seen()['prev'] );
	}

	public function test_a_job_not_checked_for_long_leaves_the_table(): void {
		$this->check( array( self::job() ), array( self::est() ), $this->now );
		ZPREP_Match_Store::prune( $this->now + 100 * self::DAY );
		$this->assertNotNull( $this->kept() );
		ZPREP_Match_Store::prune( $this->now + 300 * self::DAY );
		$this->assertNotNull( $this->kept(), 'asked once a day at most' );
		delete_transient( 'zprep_match_pruned' );
		ZPREP_Match_Store::prune( $this->now + 300 * self::DAY );
		$this->assertNull( $this->kept() );
	}

	public function test_the_kept_answer_for_an_estimate_number(): void {
		$this->check( array( self::job() ), array( self::est() ), $this->now );
		$this->assertSame( array( 'paper' => 'estimate', 'number' => '1001' ), ZPREP_Match::read_paper( null, '1001' ) );
		$this->assertNull( ZPREP_Match::read_paper( null, '1002' ) );
		$s = ZPREP_Match::status_of( '1001' );
		$this->assertSame( array( 'differs', array( 'count' ), false, false, false ), array( $s['answer'], $s['codes'], $s['released'], $s['ready_to_cut'], $s['hidden'] ) );
		$this->check_on( array( 'decide' => 'office', 'hide' => true ) );
		$this->assertTrue( ZPREP_Match::status_of( '1001' )['hidden'] );
		ZPREP_Match_Store::release( 'est:1001', $this->kept()['release_fp'], 1, $this->now );
		$this->assertSame( array( true, false ), array( ZPREP_Match::status_of( '1001' )['ready_to_cut'], ZPREP_Match::status_of( '1001' )['hidden'] ) );
		$this->assertNull( ZPREP_Match::status_of( '55555' ) );
		$GLOBALS['zdz_test_options'][ ZPREP_Match::OPT ] = array();
		$this->assertNull( ZPREP_Match::status_of( '1001' ) );
	}
}
