<?php
/**
 * The life of one document's row in the sealed history (ZEST_History_Row): which version takes the place of which, what a mark,
 * an item that waits and the store's word make of each other in any order, and the two clocks that tell a change made through
 * this site.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';

final class HistoryRowTest extends TestCase {

	const A = '2026-02-01 08:00:00';
	const B = '2026-02-02 08:00:00';
	const C = '2026-02-03 08:00:00';

	/** A row, as the database answers one. */
	private static function row( array $over = array() ): array {
		return ZEST_History_Row::of( array_map( 'strval', $over + ZEST_History_Row::NONE ) );
	}

	/** The row after a change (null: nothing may change). */
	private static function after( array $r, ?array $set ): array {
		return self::row( ( $set ?? array() ) + $r );
	}

	/** What the store would say of this version while it has that one. */
	private static function said( string $r, int $grade, string $stamp ): array {
		return array( 'r' => $r, 'grade' => $grade, 'fb_updated' => $stamp );
	}
	private static function sent( array $over = array() ): array {
		return $over + array( 'grade' => 30, 'stamp' => self::B, 'has_lines' => 1, 'mark' => 'm', 'print' => 'p', 'codes' => 'AA', 'from' => 'box', 'rev' => 1, 'asked' => '' );
	}

	public function test_which_version_wins_is_the_gateways_rule(): void {
		$v = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/gateway/contract-vectors.json' ), true )['history']['wins'];
		$this->assertGreaterThanOrEqual( 16, count( $v ) );
		foreach ( $v as $i => $x ) {
			list( $hg, $hs, $ht ) = $x['held'];
			list( $g, $s, $t )    = $x['comes'];
			// at the same grade and stamp another text wins: whoever asks here has found first that the text differs
			$same = $g === $hg && $t === $ht && ( $g < 25 || $s === $hs );
			$this->assertSame( $x['wins'], ! $same && ZEST_History_Row::wins( $g, $s, $hg, $hs ), 'vector ' . $i );
		}
	}

	public function test_a_newer_text_takes_the_place_of_the_one_that_waits_and_never_the_other_way(): void {
		$r = self::after( self::row(), ZEST_History_Row::queue( self::row(), 30, self::B, 'm1', '', 5, 100 ) );
		$this->assertSame( array( 2, self::B, 30, 'm1', 1, 100 ), array( $r['want'], $r['item_stamp'], $r['item_grade'], $r['text_mark'], $r['rev'], $r['due_at'] ) );
		$this->assertNull( ZEST_History_Row::queue( $r, 30, self::A, 'm0', '', 5, 100 ), 'an older page' );
		$this->assertNull( ZEST_History_Row::queue( $r, 10, '', 'm0', '', 5, 100 ), 'Estimates\' own row' );
		$this->assertSame( self::C, ZEST_History_Row::queue( $r, 30, self::C, 'm2', '', 5, 100 )['item_stamp'] );
		$held = self::row( array( 'grade' => 30, 'stamp' => self::B, 'sent_at' => 50 ) );
		$this->assertNull( ZEST_History_Row::queue( $held, 30, self::A, 'm0', '', 5, 100 ), 'what the store has already is newer' );
	}

	public function test_a_change_heard_here_is_newer_than_a_page_that_left_before_it(): void {
		$r = self::row( array( 'grade' => 30, 'stamp' => self::B, 'sent_at' => 50, 'own_at' => 200, 'want' => 2, 'item_stamp' => self::B, 'item_grade' => 30 ) );
		$this->assertNull( ZEST_History_Row::queue( $r, 30, self::B, 'old', '', 150, 210 ), 'the same stamp, read before the change' );
		$this->assertNotNull( ZEST_History_Row::queue( $r, 30, self::B, 'new', '', 201, 210 ), 'read after it' );
		$this->assertNotNull( ZEST_History_Row::queue( $r, 30, self::C, 'new', '', 150, 210 ), 'a later stamp than anything here' );
		$this->assertNotNull( ZEST_History_Row::queue( $r, 30, self::B, 'answer', '', 0, 210 ), 'the answer to the change itself' );
		$bare = self::row( array( 'own_at' => 200 ) );
		$this->assertNotNull( ZEST_History_Row::queue( $bare, 30, self::B, 'old', '', 150, 210 ), 'where there is nothing at all, the older one goes first' );
	}

	public function test_a_mark_asks_for_the_newest_and_waits_behind_an_item(): void {
		$r = self::after( self::row(), ZEST_History_Row::mark( self::row(), self::B, 500 ) );
		$this->assertSame( array( 1, 500, self::B, 1 ), array( $r['want'], $r['due_at'], $r['item_stamp'], $r['rev'] ) );
		$r = self::after( $r, ZEST_History_Row::mark( $r, self::A, 300 ) );
		$this->assertSame( array( 300, self::B, 2 ), array( $r['due_at'], $r['item_stamp'], $r['rev'] ), 'sooner, and still the newer one' );
		$this->assertNull( ZEST_History_Row::unmark( $r, 1 ), 'an answer to the first mark does not take the second' );
		$this->assertSame( 0, ZEST_History_Row::unmark( $r, 2 )['want'] );
		$q = self::after( $r, ZEST_History_Row::queue( $r, 30, self::A, 'm', '', 5, 100 ) );
		$this->assertSame( self::B, $q['then_read'], 'an older text came: the newer one is still to be read' );
		$this->assertSame( '', ZEST_History_Row::queue( $r, 30, self::B, 'm', '', 5, 100 )['then_read'], 'the very one that was asked for' );
		$this->assertSame( array( 'then_read' => self::C ), ZEST_History_Row::mark( $q, self::C, 900 ) );
		$this->assertSame( array( 'then_read' => '-' ), ZEST_History_Row::mark( self::row( array( 'want' => 2 ) ), '', 900 ), 'its stamp is not known' );
	}

	public function test_the_stores_word_is_what_is_written_down(): void {
		$r = self::row( array( 'want' => 2, 'item_stamp' => self::B, 'item_grade' => 30, 'rev' => 1, 'text_mark' => 'm' ) );
		$n = self::after( $r, ZEST_History_Row::settle( $r, self::sent(), self::said( 'new', 30, self::B ), 700, 9000 ) );
		$this->assertSame( array( 30, self::B, 700, 0, 'p', 'AA', 1 ), array( $n['grade'], $n['stamp'], $n['sent_at'], $n['want'], $n['doc_print'], $n['codes'], $n['has_lines'] ) );
		$o = self::after( $r, ZEST_History_Row::settle( $r, self::sent(), self::said( 'older', 30, self::C ), 700, 9000 ) );
		$this->assertSame( array( 30, self::C, '', 0 ), array( $o['grade'], $o['stamp'], $o['doc_print'], $o['want'] ), 'the store has a newer one: its stamp, and nothing is claimed of its text' );
	}

	public function test_a_newer_errand_survives_the_answer_to_an_older_one(): void {
		$r = self::row( array( 'want' => 2, 'item_stamp' => self::C, 'item_grade' => 30, 'rev' => 2 ) );   // replaced while the first was on its way
		$n = self::after( $r, ZEST_History_Row::settle( $r, self::sent(), self::said( 'new', 30, self::B ), 700, 9000 ) );
		$this->assertSame( array( 2, self::C ), array( $n['want'], $n['item_stamp'] ), 'it still waits' );
		$r = self::row( array( 'want' => 2, 'item_stamp' => self::B, 'item_grade' => 30, 'rev' => 1, 'then_read' => self::C ) );
		$n = self::after( $r, ZEST_History_Row::settle( $r, self::sent(), self::said( 'new', 30, self::B ), 700, 9000 ) );
		$this->assertSame( array( 1, self::C, 9000 ), array( $n['want'], $n['item_stamp'], $n['due_at'] ), 'a version it was told of is read next' );
		$r = self::row( array( 'want' => 2, 'item_stamp' => self::B, 'item_grade' => 30, 'rev' => 1, 'own_at' => 600 ) );
		$n = self::after( $r, ZEST_History_Row::settle( $r, self::sent(), self::said( 'new', 30, self::B ), 700, 9000 ) );
		$this->assertSame( array( 1, 700 ), array( $n['want'], $n['due_at'] ), 'changed here, and nothing shows how it is: read now' );
	}

	public function test_a_change_that_came_with_its_own_lines_only_is_read_whole(): void {
		$r = self::row( array( 'want' => 2, 'item_stamp' => self::B, 'item_grade' => 25, 'rev' => 1 ) );
		$n = self::after( $r, ZEST_History_Row::settle( $r, self::sent( array( 'grade' => 25 ) ), self::said( 'new', 25, self::B ), 700, 9000 ) );
		$this->assertSame( '', $n['item_stamp'], 'its stamp counts as not asked for' );
	}

	public function test_what_was_set_aside_comes_back_only_with_something_new(): void {
		$r = self::row( array( 'want' => 1, 'rev' => 4, 'tries' => 2, 'item_stamp' => self::B ) );
		$this->assertNull( ZEST_History_Row::try_later( $r, 3, 3, 900 ), 'the mark has moved on' );
		$n = self::after( $r, ZEST_History_Row::try_later( $r, 4, 3, 900 ) );
		$this->assertSame( array( 3, 'unreadable' ), array( $n['want'], $n['why'] ), 'the third try was the last' );
		$n = self::after( $r, ZEST_History_Row::try_later( array( 'tries' => 0 ) + $r, 4, 3, 900 ) );
		$this->assertSame( array( 1, 1, 900 ), array( $n['want'], $n['tries'], $n['due_at'] ) );
		$this->assertNull( ZEST_History_Row::aside( self::row( array( 'want' => 2 ) ), 'm', '', 'text' ), 'never over a text that waits' );
		$gone = self::row( array( 'want' => 3, 'why' => 'not_found' ) );
		$sum  = self::sent( array( 'grade' => 0, 'from' => 'round' ) );
		$this->assertSame( 3, ZEST_History_Row::settle( $gone, $sum, self::said( 'new', 0, '' ), 700, 9000 )['want'], 'a summary does not answer what the billing system did not' );
		$this->assertSame( 0, ZEST_History_Row::settle( $gone, self::sent( array( 'from' => 'round' ) ), self::said( 'new', 30, self::B ), 700, 9000 )['want'], 'the whole document does' );
	}

	public function test_the_two_clocks(): void {
		$r = self::row( array( 'text_mark' => 'm', 'true_at' => 100 ) );
		$this->assertFalse( ZEST_History_Row::unseen( $r ) );
		$n = self::after( $r, ZEST_History_Row::changed_here( $r, '', 200 ) );
		$this->assertTrue( ZEST_History_Row::unseen( $n ), 'changed here, and no whole answer came' );
		$n = self::after( $r, ZEST_History_Row::changed_here( $r, 'm', 200 ) );
		$this->assertFalse( ZEST_History_Row::unseen( $n ), 'its whole answer is the text that is held' );
		$this->assertNull( ZEST_History_Row::true_as_of( $n, 150 ), 'never back' );
		$this->assertSame( array( 'true_at' => 300 ), ZEST_History_Row::true_as_of( $n, 300 ) );
	}

	/** Commission's copy of an invoice, stored at a time, beside a change made here at 1000. */
	public function test_when_commissions_copy_may_go(): void {
		$own  = self::row( array( 'own_at' => 1000, 'grade' => 30, 'stamp' => self::B, 'sent_at' => 900 ) );
		$seen = self::row( array( 'true_at' => 1000 ) + $own );
		$bare = self::row( array( 'own_at' => 1000 ) );
		$ask  = static function ( array $r, int $at, string $stamp, bool $round = false ): string { return ZEST_History_Row::copy_of( $r, $at, $stamp, 120, $round ); };
		$this->assertSame( 'send', $ask( self::row(), 5, self::A ), 'never changed here' );
		$this->assertSame( 'send', $ask( $own, 1121, self::B ), 'stored well after the change: it shows it' );
		$this->assertSame( 'ask', $ask( $own, 1100, self::B ), 'it may have left the billing system before the change' );
		$this->assertSame( 'hold', $ask( $seen, 500, self::B ), 'the store has the change; this is the text from before it' );
		$this->assertSame( 'send', $ask( $seen, 500, self::C ), 'a person changed it there after us' );
		$this->assertSame( array( 'ask_send', 'ask' ), array( $ask( $bare, 500, self::B, true ), $ask( $bare, 500, self::B ) ), 'the store has nothing of it: the comparison sends the older one first' );
	}
}
