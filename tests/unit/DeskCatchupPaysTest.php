<?php
/**
 * The Document desk's payments in the billing system: recorded once each, never more than is owed, never on top of the same
 * money entered by hand, and nobody is written to.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupPaysTest extends DeskCatchupCase {

	/** An invoice that is in the billing system, and in the store as done. Returns [ its desk id, its billing id ]. */
	private function there( string $number = 'DESK-I-0304-PAYA', array $o = array() ): array {
		$d = DeskLine::invoice( $number, $o );
		DeskLine::run();
		$this->assertDone( $d );
		DeskLineBooks::$asked = array();
		return array( $d, (int) DeskLine::row( $d )['fb_id'] );
	}

	/** Money in the billing system that the desk did not record. */
	private function by_hand( int $invoice, string $amount, string $date = '2026-03-03', string $note = 'by hand' ): int {
		$id                             = DeskLineBooks::$next++;
		DeskLineBooks::$payments[ $id ] = array( 'id' => $id, 'vis_state' => 0, 'invoiceid' => $invoice, 'amount' => array( 'amount' => $amount, 'code' => 'USD' ), 'date' => $date, 'type' => 'Check', 'note' => $note );
		return $id;
	}

	/* ─────────────────────────── the plain way ─────────────────────────── */

	public function test_an_invoice_and_its_payments_go_in_one_run(): void {
		$i  = DeskLine::invoice( 'DESK-I-0304-PAYA' );
		$p1 = DeskLine::pay( $i, 10000, 'check', array(), '1234' );
		$p2 = DeskLine::pay( $i, 10000, 'card' );
		$p3 = DeskLine::pay( $i, 5000, 'cash' );
		$r  = DeskLine::run();
		$this->assertSame( 4, $r['done'] );
		$made = array_column( array_column( DeskLineBooks::created( 'payments' ), 'data' ), 'payment' );
		$this->assertSame( array( 'Check', 'Credit Card', 'Cash' ), array_column( $made, 'type' ) );
		$this->assertSame( array( '100.00', '100.00', '50.00' ), array_column( array_column( $made, 'amount' ), 'amount' ) );
		$this->assertSame( array( false, false, false ), array_column( $made, 'send_client_notification' ) );
		$fid = (int) DeskLine::row( $i )['fb_id'];
		$this->assertSame( array( $fid, $fid, $fid ), array_column( $made, 'invoiceid' ) );
		foreach ( array( $p1, $p2, $p3 ) as $n => $p ) {
			$this->assertDone( $p );
			$this->assertStringContainsString( '(document desk ' . $p . ')', $made[ $n ]['note'], 'its own id is how a second try finds it' );
			$this->assertStringContainsString( 'DESK-I-0304-PAYA', $made[ $n ]['note'] );
			$this->assertSame( DeskLine::row( $p )['fb_id'], (string) array_keys( DeskLineBooks::$payments )[ $n ] );
		}
		$this->assertStringContainsString( 'check 1234', $made[0]['note'] );
		$this->assertStringNotContainsString( 'check 1234', $made[1]['note'] . $made[2]['note'] );
	}

	public function test_two_payments_of_one_second_go_in_the_order_they_were_taken(): void {
		$i   = DeskLine::invoice( 'DESK-I-0304-PAYK' );
		$at  = array( 'created_at' => '2026-03-04T12:00:00Z' );
		$one = DeskLine::pay( $i, 1000, 'cash', $at );
		$two = DeskLine::pay( $i, 2000, 'cash', $at );
		DeskLine::run();
		$this->assertDone( $one );
		$this->assertDone( $two );
		$this->assertSame( array( '10.00', '20.00' ), array_column( array_column( DeskLineBooks::$payments, 'amount' ), 'amount' ) );
	}

	public function test_a_payment_waits_for_its_invoice(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYB' );
		$p = DeskLine::pay( $i, 5000 );
		$this->create_fails( 'invoices', 'before', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->assertChecked( $i, 'unknown' );
		$this->all_well();
		DeskLine::later();
		$this->assertSame( 'waiting', DeskLine::state( $p ) );
		$this->assertNothingWritten( 'payments' );
	}

	public function test_a_payment_that_was_taken_back_is_not_recorded(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYC' );
		DeskLine::pay( $i, 5000, 'check', array( 'void' => 1, 'fb_state' => 'void' ) );
		DeskLine::run();
		$this->assertNothingWritten( 'payments' );
	}

	public function test_the_payments_note_names_its_document_without_another_question(): void {
		list( $i ) = $this->there();
		DeskLine::pay( $i, 5000 );
		DeskLineStore::$calls = array();
		DeskLine::later();
		$this->assertStringContainsString( 'DESK-I-0304-PAYA', DeskLineBooks::created( 'payments' )[0]['data']['payment']['note'] );
	}

	public function test_it_names_nobody_and_carries_no_customers_words(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYD' );
		DeskLine::pay( $i, 5000, 'check', array( 'sealed' => DeskLineGate::seal( array( 'check_no' => '12 34; paid by Alex Morgan at 1 Example Way', 'note' => 'Alex says hello', 'by_name' => 'Riley Devin' ) ) ) );
		DeskLine::run();
		$note = DeskLineBooks::created( 'payments' )[0]['data']['payment']['note'];
		foreach ( array( 'Alex says', 'Riley', ';;', ' at ' ) as $w ) {
			$this->assertStringNotContainsString( $w, $note );
		}
		$this->assertMatchesRegularExpression( '/check [0-9A-Za-z\-]{1,20}\z/', $note );
	}

	/** @dataProvider not_sendable */
	public function test_what_cannot_be_recorded_as_it_is_waits_for_a_person( array $row ): void {
		list( $i ) = $this->there();
		$p         = DeskLine::pay( $i, 5000, 'check', $row );
		DeskLine::later();
		$this->assertChecked( $p, 'not_sendable' );
		$this->assertNothingWritten( 'payments' );
	}

	public static function not_sendable(): array {
		return array( 'a way of paying nobody set up' => array( array( 'method' => 'barter' ) ), 'no date' => array( array( 'paid_on' => '' ) ), 'an impossible date' => array( array( 'paid_on' => '2026-02-31' ) ), 'no amount' => array( array( 'amount_cents' => 0 ) ) );
	}

	/* ─────────────────────────── never twice ─────────────────────────── */

	/** @dataProvider answers */
	public function test_what_becomes_of_a_payment_for_each_answer( string $when, array $answer, string $state, string $code ): void {
		list( $i ) = $this->there();
		$p         = DeskLine::pay( $i, 5000 );
		$q         = DeskLine::pay( $i, 2000 );
		$this->create_fails( 'payments', $when, $answer );
		DeskLine::later();
		$this->assertSame( array( $state, $code ), array( DeskLine::state( $p ), DeskLine::code( $p ) ), DeskLine::note( $p ) );
		$this->all_well();
		for ( $n = 0; $n < 3; $n++ ) {
			DeskLine::later();
		}
		if ( 'check' === $state ) {
			$this->assertChecked( $p, $code, 'no run touches it again' );
			DeskLine::again( $p, 'pay' );
			DeskLine::later();
		}
		$this->assertDone( $p );
		$this->assertDone( $q );
		$this->assertSame( array( '20.00', '50.00' ), $this->amounts(), 'once each' );
	}

	public static function answers(): array {
		return array(
			'never reached'                     => array( 'before', DeskLineBooks::curl( 7 ), 'waiting', 'not_sent' ),
			'too many requests'                 => array( 'before', DeskLineBooks::answered( 429, '' ), 'waiting', 'not_sent' ),
			'recorded, and the answer got lost' => array( 'after', DeskLineBooks::curl( 28 ), 'check', 'unknown' ),
			'recorded, answered with a page'    => array( 'after', DeskLineBooks::answered( 502, '<html></html>' ), 'check', 'unknown' ),
			'recorded, answered without an id'  => array( 'after', DeskLineBooks::answered( 200, array( 'response' => array( 'result' => array( 'payment' => array( 'date' => '2026-03-04' ) ) ) ) ), 'check', 'unknown' ),
			'not recorded, no answer'           => array( 'before', DeskLineBooks::curl( 28 ), 'check', 'unknown' ),
			'its own refusal'                   => array( 'before', DeskLineBooks::refusal( 422, 1012, 'type' ), 'check', 'refused' ),
		);
	}

	private function amounts(): array {
		$a = array_column( array_column( DeskLineBooks::$payments, 'amount' ), 'amount' );
		sort( $a );
		return $a;
	}

	public function test_send_again_finds_the_payment_by_its_own_id(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYE' );
		$p = DeskLine::pay( $i, 5000 );
		$this->create_fails( 'payments', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->assertChecked( $p, 'unknown' );
		$this->all_well();
		DeskLine::again( $p, 'pay' );
		$r = DeskLine::later();
		$this->assertDone( $p );
		$this->assertSame( 1, $r['found'] );
		$this->assertCount( 1, DeskLineBooks::created( 'payments' ) );
	}

	public function test_an_id_that_only_begins_alike_is_another_payment(): void {
		list( $i, $fid ) = $this->there();
		$p               = DeskLine::pay( $i, 5000 );
		$this->by_hand( $fid, '50.00', '2026-03-04', 'Recorded on the Document desk (document desk ' . $p . 'x)' );
		DeskLine::later();
		$this->assertDone( $p );
		$this->assertCount( 2, DeskLineBooks::$payments );
	}

	public function test_a_run_that_dies_after_recording_it(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYF' );
		$p = DeskLine::pay( $i, 5000 );
		DeskLineStore::$before = static function ( $op, $a ) {
			if ( 'fb.done' === $op && 'pay' === $a['kind'] ) {
				throw new RuntimeException( 'the host ended the request' );
			}
		};
		DeskLine::run();
		$this->assertSame( 'sending', DeskLine::state( $p ) );
		$this->swept();
		$this->assertSame( 'check', DeskLine::state( $p ) );
		$this->assertStringStartsWith( 'interrupted', DeskLine::note( $p ) );
		DeskLine::again( $p, 'pay' );
		DeskLine::later();
		$this->assertDone( $p );
		$this->assertCount( 1, DeskLineBooks::$payments );
	}

	public function test_the_store_put_back_to_an_earlier_copy_records_nothing_again(): void {
		list( $i ) = $this->there();
		$p         = DeskLine::pay( $i, 5000 );
		$before    = DeskLineStore::$pays;
		DeskLine::later();
		$this->assertDone( $p );
		$id = (string) array_key_first( DeskLineBooks::$payments );
		DeskLineBooks::$payments[ $id ]['note'] = 'a person changed the note';
		DeskLineStore::$pays                    = $before;
		DeskLine::later();
		$this->assertDone( $p );
		$this->assertSame( $id, DeskLine::row( $p )['fb_id'], 'known by its id' );
		$this->assertCount( 1, DeskLineBooks::$payments );
		// Taken back in the billing system by a person, and the store put back once more: a person looks.
		DeskLineBooks::$payments[ $id ]['vis_state'] = 1;
		DeskLineStore::$pays                         = $before;
		DeskLine::later();
		$this->assertChecked( $p, 'tried_before' );
		$this->assertCount( 1, DeskLineBooks::$payments );
	}

	public function test_put_back_after_a_try_nobody_heard_of(): void {
		list( $i ) = $this->there();
		$p         = DeskLine::pay( $i, 5000 );
		$before    = DeskLineStore::$pays;
		$this->create_fails( 'payments', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::later();
		$this->all_well();
		DeskLineStore::$pays = $before;
		DeskLine::later();
		$this->assertChecked( $p, 'tried_before' );
		$this->assertCount( 1, DeskLineBooks::$payments );
	}

	public function test_when_it_cannot_note_what_it_sends_nothing_is_recorded(): void {
		list( $i ) = $this->there();
		$p         = DeskLine::pay( $i, 5000 );
		$GLOBALS['wpdb']->fail = 'INSERT INTO wp_zest_desk_made';
		$this->assertSame( 'no_record', DeskLine::later()['why'] );
		$this->assertBack( $p, 'no_record' );
		$this->assertNothingWritten( 'payments' );
		// It cannot be read any more in the middle of a run.
		$GLOBALS['wpdb']->fail = '';
		DeskLineBooks::$fault  = static function () {
			$GLOBALS['wpdb']->fail = 'SELECT state, bill_id';
			return null;
		};
		$this->assertSame( 'no_record', DeskLine::later()['why'] );
		$this->assertBack( $p, 'no_record' );
		$this->assertNothingWritten( 'payments' );
		$this->all_well();
		$GLOBALS['wpdb']->fail = '';
		DeskLine::later();
		$this->assertDone( $p );
	}

	/* ─────────────────────────── money that may be the same ─────────────────────────── */

	public function test_the_same_amount_entered_by_hand_waits_for_a_person(): void {
		list( $i, $fid ) = $this->there();
		$p               = DeskLine::pay( $i, 5000 );
		$hand            = $this->by_hand( $fid, '50.00' );
		DeskLine::later();
		$this->assertChecked( $p, 'maybe_entered_by_hand' );
		$this->assertStringContainsString( 'twin=' . $hand, DeskLine::note( $p ) );
		$this->assertNothingWritten( 'payments' );
		// A person says it is not that one: Send again passes it over. A second one like it waits again.
		DeskLine::again( $p, 'pay' );
		$hand2 = $this->by_hand( $fid, '50.00', '2026-03-04' );
		DeskLine::later();
		$this->assertChecked( $p, 'maybe_entered_by_hand' );
		$this->assertStringContainsString( 'twin=' . $hand . ' twin=' . $hand2, DeskLine::note( $p ) );
		DeskLine::again( $p, 'pay' );
		DeskLine::later();
		$this->assertDone( $p );
		$this->assertCount( 3, DeskLineBooks::$payments );
	}

	public function test_what_a_person_has_seen_is_remembered_when_it_goes_back_later(): void {
		list( $i, $fid ) = $this->there();
		$p               = DeskLine::pay( $i, 5000 );
		$hand            = $this->by_hand( $fid, '50.00' );
		DeskLine::later();
		DeskLine::again( $p, 'pay' );
		$this->create_fails( 'payments', 'before', DeskLineBooks::curl( 7 ) );
		DeskLine::later();
		$this->assertBack( $p, 'not_sent' );
		$this->assertStringContainsString( 'twin=' . $hand, DeskLine::note( $p ) );
		$this->all_well();
		DeskLine::later();
		$this->assertDone( $p );
	}

	public function test_another_amount_is_no_reason_to_wait(): void {
		list( $i, $fid ) = $this->there();
		$this->by_hand( $fid, '49.99' );
		$p = DeskLine::pay( $i, 5000 );
		DeskLine::later();
		$this->assertDone( $p );
	}

	public function test_one_taken_back_there_is_no_twin(): void {
		list( $i, $fid )                                     = $this->there();
		DeskLineBooks::$payments[ $this->by_hand( $fid, '50.00' ) ]['vis_state'] = 1;
		$p                                                   = DeskLine::pay( $i, 5000 );
		DeskLine::later();
		$this->assertDone( $p );
	}

	public function test_two_desk_payments_of_one_amount_are_two_payments(): void {
		list( $i ) = $this->there();
		$p         = DeskLine::pay( $i, 5000 );
		$q         = DeskLine::pay( $i, 5000 );
		DeskLine::later();
		$this->assertDone( $p );
		$this->assertDone( $q );
		$this->assertCount( 2, DeskLineBooks::$payments );
	}

	public function test_what_is_another_desk_payment_already_is_no_twin(): void {
		// The first was entered by hand and a person said so on the desk; the second, of the same amount, is another one.
		list( $i, $fid ) = $this->there();
		$hand            = $this->by_hand( $fid, '50.00' );
		DeskLine::pay( $i, 5000, 'check', array( 'fb_state' => 'done', 'fb_id' => (string) $hand ) );
		$q = DeskLine::pay( $i, 5000 );
		DeskLine::later();
		$this->assertDone( $q );
	}

	/** @dataProvider unread_lists */
	public function test_when_the_payments_cannot_be_read_nothing_is_recorded( callable $so ): void {
		list( $i, $fid ) = $this->there();
		$this->by_hand( $fid, '10.00' );
		$p = DeskLine::pay( $i, 5000 );
		$so();
		DeskLine::later();
		$this->assertBack( $p, 'lookup_failed' );
		$this->assertNothingWritten( 'payments' );
	}

	public static function unread_lists(): array {
		return array(
			'no answer'                       => array( static function () {
				DeskLineBooks::$fault = static function ( $m, $path ) {
					return 'GET' === $m && '/payments/payments' === $path ? array( 'before', DeskLineBooks::curl( 28 ) ) : null;
				};
			} ),
			'more pages of them'              => array( static function () {
				DeskLineBooks::$pages = 2;
			} ),
			'payments of another invoice too' => array( static function () {
				DeskLineBooks::$unfiltered       = true;
				DeskLineBooks::$payments[ 8800 ] = array( 'id' => 8800, 'vis_state' => 0, 'invoiceid' => 4242, 'amount' => array( 'amount' => '1.00' ), 'date' => '2026-03-01', 'type' => 'Cash', 'note' => '' );
			} ),
		);
	}

	public function test_never_more_than_is_owed(): void {
		list( $i, $fid ) = $this->there();
		$this->by_hand( $fid, '240.00' );
		$p = DeskLine::pay( $i, 5000 );
		DeskLine::later();
		$this->assertChecked( $p, 'over_outstanding' );
		$this->assertNothingWritten( 'payments' );
	}

	public function test_an_invoice_that_is_gone_there(): void {
		list( $i, $fid ) = $this->there();
		$p               = DeskLine::pay( $i, 5000 );
		DeskLineBooks::$invoices[ $fid ]['vis_state'] = 1;
		DeskLine::later();
		$this->assertChecked( $p, 'invoice_gone' );
		$q = DeskLine::pay( $i, 5000 );
		unset( DeskLineBooks::$invoices[ $fid ] );
		DeskLine::later();
		$this->assertChecked( $q, 'invoice_gone' );
		$this->assertNothingWritten( 'payments' );
	}

	/* ─────────────────────────── an invoice made a moment ago, or found ─────────────────────────── */

	public function test_an_invoice_made_this_moment_is_not_searched(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYG' );
		DeskLine::pay( $i, 5000 );
		DeskLine::run();
		$this->assertSame( array(), array_filter( DeskLineBooks::$asked, static function ( $q ) {
			return 'GET' === $q['method'] && '/payments/payments' === $q['path'];
		} ), 'nothing can be on it yet' );
	}

	public function test_an_invoice_found_again_is_searched_first(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYH' );
		$p = DeskLine::pay( $i, 5000 );
		$this->create_fails( 'invoices', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		$hand = $this->by_hand( (int) array_key_first( DeskLineBooks::$invoices ), '50.00' );
		DeskLine::again( $i );
		DeskLine::later();
		$this->assertDone( $i );
		$this->assertChecked( $p, 'maybe_entered_by_hand' );
		$this->assertStringContainsString( 'twin=' . $hand, DeskLine::note( $p ) );
	}

	public function test_an_invoice_left_without_its_payments_is_searched_on_the_next_run(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYJ' );
		$p = DeskLine::pay( $i, 5000 );
		DeskLineBooks::$fault = static function ( $m, $path ) {
			if ( 'POST' === $m && false !== strpos( $path, '/invoices' ) ) {
				DeskLine::$now += 28;   // no time for a payment after it
			}
			return null;
		};
		DeskLine::run();
		$this->assertDone( $i );
		$this->assertSame( 'waiting', DeskLine::state( $p ) );
		$this->all_well();
		$this->by_hand( (int) DeskLine::row( $i )['fb_id'], '50.00' );
		DeskLine::later();
		$this->assertChecked( $p, 'maybe_entered_by_hand' );
	}

	/* ─────────────────────────── an invoice a person entered by hand ─────────────────────────── */

	/** A desk invoice a person entered in the billing system as #1001, a payment of it, and what the billing system has. */
	private function hand_entered( array $there, array $o = array() ): string {
		$i = DeskLine::invoice( 'DESK-I-0304-HNDA', array( 'row' => array( 'fb_state' => 'done', 'fb_id' => 'manual', 'fb_number' => '1001' ) ) + $o );
		foreach ( $there as $n => $inv ) {
			$id                             = 6000 + $n;
			DeskLineBooks::$invoices[ $id ] = $inv + array( 'id' => $id, 'invoice_number' => '1001', 'vis_state' => 0, 'status' => 1, 'customerid' => 5000, 'fname' => 'Alex', 'lname' => 'Morgan', 'organization' => '', 'po_number' => '', 'amount' => array( 'amount' => '250.00', 'code' => 'USD' ) );
		}
		return DeskLine::pay( $i, 5000 );
	}

	/** @dataProvider by_hand_plain */
	public function test_a_payment_goes_on_the_hand_entered_invoice_that_is_plainly_this_one( array $inv, ?int $client ): void {
		if ( null !== $client ) {
			DeskLineBooks::$clients[ $client ] = array( 'id' => $client, 'vis_state' => 0, 'email' => 'alex.morgan@example.com' );
		}
		$p = $this->hand_entered( array( $inv ) );
		DeskLine::run();
		$this->assertDone( $p );
		$this->assertSame( 6000, DeskLineBooks::created( 'payments' )[0]['data']['payment']['invoiceid'] );
		$this->assertNothingWritten( 'invoices' );
	}

	public static function by_hand_plain(): array {
		return array(
			'its total and its customer\'s name'            => array( array( 'fname' => 'ALEX', 'lname' => ' Morgan ' ), null ),
			'its total, and the company has the name'       => array( array( 'fname' => 'A', 'lname' => 'M', 'organization' => 'alex  morgan' ), null ),
			'its total and the same customer by email'     => array( array( 'fname' => 'A.', 'lname' => 'M.', 'customerid' => 7100 ), 7100 ),
			'the desk\'s number in its reference, whatever else' => array( array( 'po_number' => 'DESK-I-0304-HNDA', 'fname' => 'Other', 'amount' => array( 'amount' => '99.00' ) ), null ),
		);
	}

	/** @dataProvider by_hand_unclear */
	public function test_a_hand_entered_invoice_that_is_not_plainly_this_one( array $there, string $code, ?callable $so = null ): void {
		DeskLineBooks::$clients[ 7100 ] = array( 'id' => 7100, 'vis_state' => 0, 'email' => 'alex.morgan@example.com' );
		$p                              = $this->hand_entered( $there );
		if ( $so ) {
			$so();
		}
		DeskLine::run();
		$this->assertSame( $code, DeskLine::code( $p ), DeskLine::note( $p ) );
		$this->assertSame( 'lookup_failed' === $code ? 'waiting' : 'check', DeskLine::state( $p ) );
		$this->assertNothingWritten( 'payments' );
	}

	public static function by_hand_unclear(): array {
		$u = 'manual_invoice_unclear';
		return array(
			'none has the number'         => array( array(), $u ),
			'two have it'                 => array( array( array(), array() ), $u ),
			'the one that has it is gone' => array( array( array( 'vis_state' => 1 ) ), $u ),
			'another total'               => array( array( array( 'amount' => array( 'amount' => '251.00' ) ) ), $u ),
			'another customer'            => array( array( array( 'fname' => 'Casey', 'lname' => 'Robin', 'customerid' => 7200 ) ), $u ),
			'the number is not searched for' => array( array( array( 'invoice_number' => '1002' ) ), $u, static function () {
				DeskLineBooks::$unfiltered = true;
			} ),
			'the search fails'            => array( array( array() ), 'lookup_failed', static function () {
				DeskLineBooks::$fault = static function ( $m, $path, $q ) {
					return isset( $q['search[invoice_number]'] ) ? array( 'before', DeskLineBooks::curl( 28 ) ) : null;
				};
			} ),
			'the customer search fails'   => array( array( array( 'fname' => 'A.', 'customerid' => 7100 ) ), 'lookup_failed', static function () {
				DeskLineBooks::$fault = static function ( $m, $path, $q ) {
					return isset( $q['search[email]'] ) ? array( 'before', DeskLineBooks::curl( 28 ) ) : null;
				};
			} ),
		);
	}

	public function test_no_time_left_for_the_hand_entered_one(): void {
		$p = $this->hand_entered( array( array( 'fname' => 'A.', 'customerid' => 7100 ) ) );
		DeskLineBooks::$fault = static function ( $m, $path, $q ) {
			DeskLine::$now += isset( $q['search[invoice_number]'] ) ? 39 : 0;
			return null;
		};
		$r = DeskLine::run();
		$this->assertBack( $p, 'out_of_time' );
		$this->assertSame( 'budget', $r['why'] );
	}
}
