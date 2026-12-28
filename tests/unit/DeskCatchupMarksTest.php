<?php
/**
 * Marking invoices as sent: only when paid in full, or owing with the business's say-so and every late reminder plainly
 * off. No mark can make the billing system write to a customer.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupMarksTest extends DeskCatchupCase {

	private const OFF = array( array( 'reminderid' => 1, 'enabled' => false ), array( 'reminderid' => 2, 'enabled' => false ) );

	private function reminders( $list ): void { DeskLineBooks::$reads = null === $list ? array() : array( 'late_reminders' => $list ); }

	/** The marks that went out. */
	private function marks(): array { return DeskLineBooks::changed( 'invoices', 'action_mark_as_sent' ); }

	/** The invoice's late reminders were read. */
	private function asked_reminders(): int {
		return count( array_filter( DeskLineBooks::$asked, static function ( $q ) {
			return 'late_reminders' === ( $q['query']['include[]'] ?? '' );
		} ) );
	}

	private function marks_fail( string $when, array $answer ): void {
		$this->fault( static function ( $m, $path, $q, $d ) {
			return 'PUT' === $m && isset( $d['invoice']['action_mark_as_sent'] );
		}, $when, $answer );
	}

	private function balance_fails( array $answer ): void {
		$this->fault( static function ( $m, $path, $q ) {
			return 'GET' === $m && 1 === preg_match( '#^/invoices/invoices/\d+$#', $path ) && ! isset( $q['include[]'] );
		}, 'before', $answer );
	}

	/** An emailed invoice paid in full. */
	private function paid( string $number = 'DESK-I-0304-MRKA', array $o = array() ): string {
		$i = DeskLine::invoice( $number, array( 'body' => array( 'reference' => '' ) ) + $o );
		DeskLine::pay( $i, 25000 );
		return $i;
	}

	/* ─────────────────────────── paid in full ─────────────────────────── */

	public function test_paid_in_full_is_marked_sent_and_nobody_is_emailed(): void {
		$i = $this->paid();
		$r = DeskLine::run();
		$this->assertSame( array( 1, 0 ), array( $r['marked'], $r['left_draft'] ) );
		$this->assertCount( 1, $this->marks() );
		$this->assertSame( array( 'invoice' => array( 'action_mark_as_sent' => true ) ), $this->marks()[0]['data'], 'that and nothing else' );
		$this->assertSame( 0, $this->asked_reminders(), 'nothing is owed, so nothing can be asked for' );
		$this->assertSame( array(), ZEST_Desk_Catchup::left_drafts() );
		$this->assertDone( $i );
		DeskLine::later();
		$this->assertCount( 1, $this->marks() );
	}

	public function test_paid_in_full_but_never_emailed_is_marked_too(): void {
		$i = DeskLine::doc( 'DESK-I-0304-MRKB' );
		DeskLine::pay( $i, 25000 );
		$this->assertSame( 1, DeskLine::run()['marked'] );
	}

	public function test_it_is_marked_only_once_its_payments_are_there(): void {
		$i = $this->paid();
		$this->create_fails( 'payments', 'before', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->assertDone( $i );
		$this->all_well();
		DeskLine::later();
		$this->assertCount( 0, $this->marks(), 'a payment of it waits for a person' );
		$p = array_key_first( DeskLineStore::$pays );
		DeskLine::again( $p, 'pay' );
		DeskLine::later();
		$this->assertDone( $p );
		$this->assertCount( 1, $this->marks() );
	}

	public function test_a_payment_that_stays_out_for_a_week_ends_the_wait(): void {
		$i = $this->paid();
		$this->create_fails( 'payments', 'before', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		DeskLine::later( 6 * 86400 );
		$this->assertCount( 0, DeskLine::notes( 'not_marked_sent' ) );
		DeskLine::later( 2 * 86400 );
		$this->assertCount( 1, DeskLine::notes( 'not_marked_sent' ) );
		$this->assertSame( array(), DeskLine::option( ZEST_Desk_Catchup::MARK_SENT ) );
	}

	/* ─────────────────────────── still owing ─────────────────────────── */

	public function test_owing_stays_a_draft_until_the_business_says_otherwise(): void {
		$this->reminders( self::OFF );
		$i = DeskLine::invoice( 'DESK-I-0304-MRKC' );
		$r = DeskLine::run();
		$this->assertSame( array( 0, 1 ), array( $r['marked'], $r['left_draft'] ) );
		$this->assertSame( 0, $this->asked_reminders() );
		$fid = DeskLine::row( $i )['fb_id'];
		$this->assertSame( 'owing_off', ZEST_Desk_Catchup::left_drafts()[ $fid ]['why'] );
		DeskLine::later();
		$this->assertCount( 0, $this->marks() );
		// The business says so: the next run reads its reminders, all plainly off, and marks it.
		$this->owing();
		$this->assertSame( 1, DeskLine::later()['marked'] );
		$this->assertSame( array(), ZEST_Desk_Catchup::left_drafts() );
		$this->assertSame( 1, $this->asked_reminders() );
	}

	/** @dataProvider reminders_not_off */
	public function test_owing_with_reminders_that_are_not_plainly_off_is_never_marked( $list ): void {
		$this->owing();
		$this->reminders( $list );
		$i = DeskLine::invoice( 'DESK-I-0304-MRKD' );
		for ( $n = 0; $n < 9; $n++ ) {
			DeskLine::later();
		}
		$this->assertCount( 0, $this->marks() );
		$this->assertDone( $i );
		$this->assertCount( 1, DeskLine::notes( 'reminders_on' ), 'said once' );
		$this->assertSame( array(), ZEST_Desk_Catchup::left_drafts(), 'and after five more looks it is let be' );
		$this->assertSame( 6, $this->asked_reminders() );
	}

	public static function reminders_not_off(): array {
		return array(
			'one is on'                 => array( array( array( 'enabled' => false ), array( 'enabled' => true ) ) ),
			'an empty list'             => array( array() ),
			'no list at all'            => array( null ),
			'one that does not say'     => array( array( array( 'enabled' => false ), array( 'reminderid' => 3 ) ) ),
			'one that says it in words' => array( array( array( 'enabled' => 'no' ) ) ),
			'not a list'                => array( array( 'odd' ) ),
		);
	}

	public function test_reminders_that_cannot_be_read_are_asked_again_later(): void {
		$this->owing();
		$this->reminders( self::OFF );
		$i = DeskLine::invoice( 'DESK-I-0304-MRKE' );
		$this->fault( static function ( $m, $path, $q ) {
			return isset( $q['include[]'] );
		}, 'before', DeskLineBooks::answered( 502, '' ) );
		DeskLine::run();
		$this->assertCount( 0, $this->marks() );
		$this->assertArrayHasKey( $i, DeskLine::option( ZEST_Desk_Catchup::MARK_SENT ) );
		$this->all_well();
		DeskLine::later( 1000 );
		$this->assertCount( 1, $this->marks() );
	}

	public function test_owing_and_never_emailed_stays_a_draft_whatever_the_business_says(): void {
		$this->owing();
		$this->reminders( self::OFF );
		$i = DeskLine::doc( 'DESK-I-0304-MRKF' );
		DeskLine::run();
		$fid = DeskLine::row( $i )['fb_id'];
		$this->assertSame( 'not_emailed', ZEST_Desk_Catchup::left_drafts()[ $fid ]['why'] );
		$this->assertCount( 1, DeskLine::notes( 'not_emailed' ) );
		$this->assertSame( array( 0, 0 ), array( count( $this->marks() ), $this->asked_reminders() ) );
		// Paid in full later: the look after its rest marks it.
		DeskLine::pay( $i, 25000 );
		DeskLine::later( 1000 );
		$this->assertCount( 1, $this->marks() );
		$this->assertSame( array(), ZEST_Desk_Catchup::left_drafts() );
	}

	public function test_two_drafts_at_most_are_looked_at_again_in_a_run(): void {
		$this->reminders( self::OFF );
		foreach ( array( 'A', 'B', 'C' ) as $x ) {
			DeskLine::invoice( 'DESK-I-0304-MRG' . $x );
		}
		DeskLine::run();
		$this->assertCount( 3, ZEST_Desk_Catchup::left_drafts() );
		$this->owing();
		$this->assertSame( array( 2, 1 ), array( DeskLine::later()['marked'], count( ZEST_Desk_Catchup::left_drafts() ) ) );
		$this->assertSame( 1, DeskLine::later()['marked'] );
	}

	public function test_a_draft_that_a_person_sent_there_is_let_be(): void {
		$i   = DeskLine::doc( 'DESK-I-0304-MRKH' );
		DeskLine::run();
		$fid = (int) DeskLine::row( $i )['fb_id'];
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::MARK_SENT ] = array( $i => array( 'fb_id' => (string) $fid, 'tries' => 0, 'at' => DeskLine::$now ) );
		DeskLineBooks::$invoices[ $fid ]['status']                    = 2;
		$this->assertSame( 1, DeskLine::later()['marked'], 'it reads as sent already' );
		$this->assertCount( 0, $this->marks(), 'and nothing is written' );
	}

	/* ─────────────────────────── not plainly answered ─────────────────────────── */

	public function test_a_balance_that_cannot_be_read_is_tried_five_times_and_never_marked_blind(): void {
		$i = $this->paid();
		DeskLineBooks::$fault = static function ( $m, $path, $q ) {
			static $n = 0;
			return 'GET' === $m && 1 === preg_match( '#^/invoices/invoices/\d+$#', $path ) && ++$n > 1 ? array( 'before', DeskLineBooks::answered( 502, '' ) ) : null;
		};
		DeskLine::run();
		$asked = count( DeskLineBooks::$asked );
		DeskLine::later();
		$this->assertSame( 1, count( DeskLineBooks::$asked ) - $asked, 'it rests: only the run\'s own first question' );
		foreach ( array( 1000, 2000, 4000, 8000 ) as $s ) {
			DeskLine::later( $s );
		}
		$this->assertCount( 0, $this->marks() );
		$this->assertCount( 1, DeskLine::notes( 'not_marked_sent' ) );
		$this->assertSame( 'unclear', array_values( ZEST_Desk_Catchup::left_drafts() )[0]['why'] );
		// Once it answers and shows the invoice paid in full, it is marked after all.
		$this->all_well();
		DeskLine::later( 20000 );
		$this->assertCount( 1, $this->marks() );
		$this->assertSame( array(), ZEST_Desk_Catchup::left_drafts() );
	}

	public function test_a_mark_that_was_not_plainly_answered_is_looked_at_before_another(): void {
		$i = $this->paid();
		$this->marks_fail( 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$e = DeskLine::option( ZEST_Desk_Catchup::MARK_SENT )[ $i ];
		$this->assertSame( array( true, '2026-03-04' ), array( $e['unsure'], $e['pre'] ) );
		$this->all_well();
		$this->assertSame( 1, DeskLine::later( 1000 )['marked'], 'it landed: it reads as sent' );
		$this->assertCount( 1, $this->marks(), 'and is not sent again' );
	}

	public function test_a_mark_that_did_not_land_goes_again(): void {
		$this->paid();
		$this->marks_fail( 'before', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		$this->assertSame( 1, DeskLine::later( 1000 )['marked'] );
		$this->assertCount( 2, $this->marks() );
	}

	public function test_when_a_payment_hides_whether_it_landed_there_is_one_more_mark_and_no_more(): void {
		$i   = $this->paid();
		$this->marks_fail( 'before', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$fid = (int) DeskLine::row( $i )['fb_id'];
		DeskLineBooks::$invoices[ $fid ]['v3_status'] = 'paid';
		for ( $n = 0; $n < 6; $n++ ) {
			DeskLine::later( 20000 );
		}
		$this->assertCount( 2, $this->marks() );
		$this->assertCount( 1, DeskLine::notes( 'mark_unclear' ) );
		$this->assertSame( 'mark_unclear', $this->dates()[0]['why'] );
	}

	public function test_a_mark_that_is_refused_five_times_stops_for_good(): void {
		$i = $this->paid();
		$this->marks_fail( 'before', DeskLineBooks::refusal( 422, 2003, 'action_mark_as_sent' ) );
		for ( $n = 0; $n < 12; $n++ ) {
			DeskLine::later( 20000 );
		}
		$this->assertCount( 5, $this->marks() );
		$this->assertCount( 1, DeskLine::notes( 'not_marked_sent' ) );
		$this->assertSame( array(), ZEST_Desk_Catchup::left_drafts() );
		$this->assertSame( array(), DeskLine::option( ZEST_Desk_Catchup::MARK_SENT ) );
	}

	public function test_a_billing_system_that_is_not_reached_costs_no_try(): void {
		$i = $this->paid();
		$this->marks_fail( 'before', DeskLineBooks::curl( 7 ) );
		for ( $n = 0; $n < 8; $n++ ) {
			DeskLine::later( 20000 );
		}
		$this->assertSame( 0, DeskLine::option( ZEST_Desk_Catchup::MARK_SENT )[ $i ]['tries'] );
		$this->all_well();
		$this->assertSame( 1, DeskLine::later()['marked'] );
	}

	/* ─────────────────────────── a run that dies, a document that is no longer it ─────────────────────────── */

	public function test_an_invoice_to_mark_is_noted_before_it_is_recorded_done(): void {
		$i = $this->paid();
		DeskLineStore::$fault = static function ( $op, $a ) {
			return 'fb.done' === $op && 'doc' === $a['kind'] ? 'unreachable' : null;
		};
		DeskLine::run();
		$this->assertArrayHasKey( $i, DeskLine::option( ZEST_Desk_Catchup::MARK_SENT ) );
		$this->assertCount( 0, $this->marks() );
		DeskLineStore::$fault = null;
		DeskLine::later();
		$this->assertCount( 0, $this->marks(), 'the store does not say done: nothing is written to it' );
		DeskLine::later( 1000 );
		DeskLine::again( $i );
		DeskLine::later();
		$this->assertDone( $i );
		$this->assertCount( 1, $this->marks() );
		$this->assertCount( 1, DeskLineBooks::$invoices );
	}

	/** @dataProvider no_longer_ours */
	public function test_an_invoice_that_is_no_longer_the_one_is_not_marked( callable $so ): void {
		$i = $this->paid();
		$this->marks_fail( 'before', DeskLineBooks::curl( 7 ) );
		DeskLine::run();
		$this->all_well();
		$so( $i );
		$n = count( $this->marks() );
		DeskLine::later( 1000 );
		$this->assertCount( $n, $this->marks() );
		$this->assertCount( 1, DeskLine::notes( 'not_marked_sent' ) );
		$this->assertSame( array(), DeskLine::option( ZEST_Desk_Catchup::MARK_SENT ) );
	}

	public static function no_longer_ours(): array {
		return array(
			'voided on the desk'       => array( static function ( $i ) {
				DeskLineStore::$docs[ $i ] = array_merge( DeskLineStore::$docs[ $i ], array( 'status' => 'void', 'fb_state' => 'void' ) );
			} ),
			'gone from the store'      => array( static function ( $i ) {
				unset( DeskLineStore::$docs[ $i ] );
			} ),
			'done as another document' => array( static function ( $i ) {
				DeskLineStore::$docs[ $i ]['fb_id'] = '4242';
			} ),
		);
	}

	/* ─────────────────────────── its date ─────────────────────────── */

	public function test_a_mark_that_moves_the_date_has_it_put_back(): void {
		$i = $this->paid();
		$this->moves_date( 'action_mark_as_sent' );
		DeskLine::run();
		$fid = (int) DeskLine::row( $i )['fb_id'];
		$this->assertSame( '2026-03-04', DeskLineBooks::$invoices[ $fid ]['create_date'] );
		$puts = DeskLineBooks::changed( 'invoices', 'create_date' );
		$this->assertSame( array( array( 'invoice' => array( 'create_date' => '2026-03-04' ) ) ), array_column( $puts, 'data' ), 'the date and nothing else' );
	}

	public function test_a_date_that_moved_with_an_unclear_mark_is_shown_and_not_touched(): void {
		$i = $this->paid();
		$this->moves_date( 'action_mark_as_sent', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		DeskLine::later( 1000 );
		$fid = (int) DeskLine::row( $i )['fb_id'];
		$this->assertSame( '2026-12-18', DeskLineBooks::$invoices[ $fid ]['create_date'], 'a person may have moved it' );
		$this->assertSame( array(), DeskLineBooks::changed( 'invoices', 'create_date' ) );
		$this->assertCount( 1, $this->dates() );
		$this->assertSame( array( 'invoice', 'DESK-I-0304-MRKA', (string) $fid, '2026-03-04', '2026-12-18', 'unclear_write' ), array_slice( array_values( $this->dates()[0] ), 0, 6 ) );
	}
}
