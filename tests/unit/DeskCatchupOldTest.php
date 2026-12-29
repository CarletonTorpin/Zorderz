<?php
/**
 * Documents that began in the billing system and were sent again from the desk: never made a second time, never changed;
 * only their payments, their approval and their mark as sent go.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupOldTest extends DeskCatchupCase {

	/** A desk record of the billing system's document $id. */
	private function linked( string $kind, int $id, array $row = array(), array $is = array(), array $o = array() ): string {
		$all = $kind . 's';
		if ( ! isset( DeskLineBooks::${$all}[ $id ] ) ) {
			DeskLineBooks::${$all}[ $id ] = array( 'id' => $id, $kind . '_number' => '000' . $id, 'vis_state' => 0, 'status' => 'invoice' === $kind ? 1 : 2, 'customerid' => 4001, 'create_date' => '2025-11-02', 'amount' => array( 'amount' => '1000.00', 'code' => 'USD' ), 'po_number' => 'an older reference' );
		}
		return DeskLine::doc( DeskLineOld::linked_number( $kind, (string) $id ), array(
			'row'  => $row + array( 'created_at' => '2026-03-01T10:00:00Z' ),
			'body' => array( 'old_fb' => $is + array( 'kind' => $kind, 'id' => (string) $id, 'number' => '000' . $id, 'client_id' => '4001', 'paid_before_cents' => 0 ), 'for' => array( 'uid' => 0 ) ),
		) + $o );
	}

	private function linked_done( string $kind, int $id, array $row = array(), array $is = array() ): string {
		return $this->linked( $kind, $id, $row + array( 'fb_state' => 'done', 'fb_id' => (string) $id, 'fb_number' => '000' . $id, 'fb_client_id' => '4001' ), $is );
	}

	private function marks(): array { return DeskLineBooks::changed( 'invoices', 'action_mark_as_sent' ); }

	private function entry( string $doc ): array { return (array) ( DeskLine::option( ZEST_Desk_Catchup::OLD_MARKS )[ $doc ] ?? array() ); }

	/* ─────────────────────────── never made again ─────────────────────────── */

	public function test_it_is_recorded_done_with_the_id_it_has_and_nothing_is_sent(): void {
		$i = $this->linked( 'invoice', 6301 );
		$e = $this->linked( 'estimate', 5101, array( 'fb_tries' => 2, 'fb_checked' => 1 ) );
		$r = DeskLine::run();
		$this->assertDone( $i );
		$this->assertDone( $e, 'on a later try too: it says itself which document it is' );
		$this->assertSame( array( '6301', '0006301', '4001' ), array( DeskLine::row( $i )['fb_id'], DeskLine::row( $i )['fb_number'], DeskLine::row( $i )['fb_client_id'] ) );
		$this->assertSame( 2, $r['found'] );
		$this->assertCount( 1, DeskLineBooks::$asked, 'the run\'s own first question and no other' );
		$this->assertSame( array(), $GLOBALS['wpdb']->rows, 'no row is built for it' );
		$this->assertSame( array(), DeskLineLead::$told, 'and no lead' );
	}

	public function test_send_now_records_it_too(): void {
		$i = $this->linked( 'invoice', 6302 );
		$r = ZEST_Desk_Catchup::send_one( $i );
		$this->assertTrue( $r['ok'], (string) json_encode( $r ) );
		$this->assertStringContainsString( '0006302', $r['note'] );
		$this->assertNothingWritten();
	}

	/** @dataProvider not_plainly_which */
	public function test_not_plainly_which_document_it_stands_for( callable $o ): void {
		$i = $this->linked( 'invoice', 6303 );
		$o( $i );
		DeskLine::run();
		$this->assertChecked( $i, 'linked_mismatch' );
		$this->assertNothingWritten();
	}

	public static function not_plainly_which(): array {
		$text = static function ( callable $f ) {
			return static function ( $i ) use ( $f ) {
				DeskLineStore::$bodies[ $i ] = DeskLineGate::seal( $f( DeskLineGate::unseal( DeskLineStore::$bodies[ $i ] ) ) );
			};
		};
		return array(
			'its text names another document'      => array( $text( static function ( $b ) {
				$b['old_fb']['id'] = '6999';
				return $b;
			} ) ),
			'its text names an estimate'           => array( $text( static function ( $b ) {
				$b['old_fb']['kind'] = 'estimate';
				return $b;
			} ) ),
			'its text says nothing, its number does' => array( $text( static function ( $b ) {
				unset( $b['old_fb'] );
				return $b;
			} ) ),
			'its text says it, its number does not' => array( static function ( $i ) {
				DeskLineStore::$docs[ $i ]['number'] = 'DESK-I-0304-PQRS';
			} ),
		);
	}

	/** Without the class for older documents such a record is known by its text, or by its number alone. */
	public function test_without_the_desks_part_for_older_documents_it_is_not_made_either(): void {
		$parts = ZEST_Desk_Catchup::$parts;
		ZEST_Desk_Catchup::$parts['old'] = 'No_Such_Class';
		$i = $this->linked( 'invoice', 6305 );
		$j = DeskLine::doc( 'DESK-E-0000-ABCD' );
		$k = DeskLine::doc( 'DESK-E-1331-ABCD' );
		$n = DeskLine::doc( 'DESK-E-1231-ABCD' );
		DeskLine::run();
		ZEST_Desk_Catchup::$parts = $parts;
		$this->assertChecked( $i, 'linked_mismatch' );
		$this->assertChecked( $j, 'linked_mismatch' );
		$this->assertChecked( $k, 'linked_mismatch', 'a month no year has' );
		$this->assertDone( $n );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	public function test_an_older_number_of_the_same_document_is_still_its_number(): void {
		$i = $this->linked( 'invoice', 6306 );
		DeskLineOld::$also[] = 'DESK-I-0000-ZZZZ';
		DeskLineStore::$docs[ $i ]['number'] = 'DESK-I-0000-ZZZZ';
		DeskLine::run();
		$this->assertDone( $i );
	}

	public function test_a_number_the_store_cannot_take_is_left_out(): void {
		$i = $this->linked( 'invoice', 6304, array(), array( 'number' => 'No. 6304 (old)' ) );
		DeskLine::run();
		$this->assertDone( $i );
		$this->assertSame( array( '6304', null ), array( DeskLine::row( $i )['fb_id'], DeskLine::row( $i )['fb_number'] ) );
	}

	/* ─────────────────────────── its payments ─────────────────────────── */

	public function test_a_payment_goes_on_the_older_invoice(): void {
		$i = $this->linked_done( 'invoice', 6310 );
		$p = DeskLine::pay( $i, 50000 );
		DeskLine::run();
		$this->assertDone( $p );
		$made = DeskLineBooks::created( 'payments' )[0]['data']['payment'];
		$this->assertSame( array( 6310, '500.00', false ), array( $made['invoiceid'], $made['amount']['amount'], $made['send_client_notification'] ) );
		$this->assertNothingWritten( 'invoices/invoices' );
		$this->assertNotSame( array(), array_filter( DeskLineBooks::$asked, static function ( $q ) {
			return 'GET' === $q['method'] && '/payments/payments' === $q['path'];
		} ), 'an older invoice may carry payments of its own' );
	}

	public function test_its_record_and_its_payment_in_one_run(): void {
		$i = $this->linked( 'invoice', 6311 );
		$p = DeskLine::pay( $i, 50000 );
		DeskLine::run();
		$this->assertDone( $i );
		$this->assertDone( $p );
		$this->assertCount( 1, DeskLineBooks::$payments );
	}

	/** @dataProvider earlier_money */
	public function test_money_that_was_there_before_it_came_onto_the_desk( string $date, int $before, string $state ): void {
		$i = $this->linked_done( 'invoice', 6312, array(), array( 'paid_before_cents' => $before ) );
		DeskLineBooks::$payments[ 8001 ] = array( 'id' => 8001, 'vis_state' => 0, 'invoiceid' => 6312, 'amount' => array( 'amount' => '500.00' ), 'date' => $date, 'type' => 'Check', 'note' => '' );
		$p = DeskLine::pay( $i, 50000 );
		DeskLine::run();
		$this->assertSame( $state, DeskLine::state( $p ), DeskLine::note( $p ) );
		if ( 'check' === $state ) {
			$this->assertSame( 'maybe_entered_by_hand', DeskLine::code( $p ) );
			$this->assertStringContainsString( 'twin=8001', DeskLine::note( $p ) );
			if ( $before > 0 ) {
				$this->assertStringContainsString( '500.00', DeskLine::note( $p ) );
			}
		}
	}

	public static function earlier_money(): array {
		return array(
			'paid long before'               => array( '2025-11-10', 50000, 'done' ),
			'paid since'                     => array( '2026-03-02', 0, 'check' ),
			'on the day it came'             => array( '2026-03-01', 50000, 'check' ),
			'a payment that names no day'    => array( '', 50000, 'check' ),
		);
	}

	public function test_a_desk_invoice_of_its_own_has_no_such_day(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PQRT' );
		DeskLine::run();
		$fid = (int) DeskLine::row( $i )['fb_id'];
		DeskLineBooks::$payments[ 8001 ] = array( 'id' => 8001, 'vis_state' => 0, 'invoiceid' => $fid, 'amount' => array( 'amount' => '50.00' ), 'date' => '2025-11-10', 'type' => 'Check', 'note' => '' );
		$p = DeskLine::pay( $i, 5000 );
		DeskLine::later();
		$this->assertChecked( $p, 'maybe_entered_by_hand' );
	}

	public function test_never_more_than_it_owes(): void {
		$i = $this->linked_done( 'invoice', 6313 );
		$p = DeskLine::pay( $i, 100001 );
		DeskLine::run();
		$this->assertChecked( $p, 'over_outstanding' );
	}

	public function test_an_unreadable_record_sends_nothing(): void {
		$i = $this->linked_done( 'invoice', 6314 );
		$p = DeskLine::pay( $i, 5000 );
		DeskLineStore::$fault = static function ( $op ) {
			return 'doc.get' === $op ? 'body_missing' : null;
		};
		$this->assertSame( 'store_unreachable', DeskLine::run()['why'] );
		$this->assertBack( $p, 'record_unread' );
		DeskLineStore::$fault        = null;
		DeskLineStore::$bodies[ $i ] = 's1:not-one-of-ours';
		DeskLine::later();
		$this->assertBack( $p, 'cannot_unlock' );
		$this->assertNothingWritten();
	}

	/* ─────────────────────────── its approval ─────────────────────────── */

	public function test_an_approval_marks_the_older_estimate_and_changes_nothing_else(): void {
		$GLOBALS['wpdb']->rows[1] = array( 'id' => 1, 'billing_doc_id' => '5110', 'billing_doc_num' => '0005110', 'status' => 'sent', 'accepted_at' => null, 'billing_cust_id' => '4001', 'billing_invoice_id' => '' );
		DeskLineOld::$row_id      = 1;
		$e = $this->linked_done( 'estimate', 5110, array( 'approved_at' => '2026-03-04T10:00:00Z', 'fb_accept' => 'waiting' ) );
		DeskLine::run();
		$this->assertSame( 'done', DeskLine::row( $e )['fb_accept'] );
		foreach ( DeskLineBooks::sent() as $q ) {
			$this->assertSame( array( 'ui_status' ), array_keys( $q['data']['estimate'] ) );
		}
		$this->assertCount( 1, DeskLineWatch::$stamped );
		$this->assertTrue( DeskLineOld::$compared[0][3], 'compared as one of the billing system\'s own' );
	}

	public function test_a_date_the_mark_moved_is_told_and_not_changed_back(): void {
		$this->linked_done( 'estimate', 5111, array( 'approved_at' => '2026-03-04T10:00:00Z', 'fb_accept' => 'waiting' ) );
		$this->moves_date( 'ui_status' );
		DeskLine::run();
		$this->assertSame( '2026-12-18', DeskLineBooks::$estimates[5111]['create_date'] );
		$this->assertCount( 1, DeskLine::notes( 'date_moved' ) );
		$this->assertSame( array(), DeskLineBooks::changed( 'estimates', 'create_date' ) );
	}

	public function test_without_a_row_none_is_built(): void {
		$e = $this->linked_done( 'estimate', 5112, array( 'approved_at' => '2026-03-04T10:00:00Z', 'fb_accept' => 'waiting' ) );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::ROW_PENDING ] = array( $e => array( 'fb_id' => '5112', 'number' => 'x', 'tries' => 0, 'at' => DeskLine::$now ) );
		DeskLine::run();
		DeskLine::later();
		$this->assertSame( 'done', DeskLine::row( $e )['fb_accept'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->rows );
		$this->assertSame( array(), DeskLine::option( ZEST_Desk_Catchup::ROW_PENDING ) );
	}

	/* ─────────────────────────── the stamp within minutes ─────────────────────────── */

	private function approved_old( int $id = 5120, array $row = array() ): string {
		$GLOBALS['wpdb']->rows[1] = array( 'id' => 1, 'billing_doc_id' => (string) $id, 'billing_doc_num' => '', 'status' => 'sent', 'accepted_at' => null, 'billing_cust_id' => '', 'billing_invoice_id' => '' );
		$GLOBALS['wpdb']->rows[2] = array( 'id' => 2 ) + $GLOBALS['wpdb']->rows[1];
		DeskLineOld::$row_id      = 2;
		return $this->linked_done( 'estimate', $id, $row + array( 'approved_at' => '2026-03-04T10:00:00Z', 'fb_accept' => 'waiting' ) );
	}

	public function test_an_approval_is_stamped_without_the_line_and_without_the_billing_system(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::OPTION ] = 'off';
		$this->approved_old();
		ZEST_Desk_Catchup::old_accept( '5120', 0 );
		$this->assertSame( array( array( 2, 'desk', 0 ) ), DeskLineWatch::$stamped, 'the very row that holds what was approved' );
		$this->assertSame( array(), DeskLineBooks::$asked );
		ZEST_Desk_Catchup::old_accept( '5120', 0 );
		$this->assertCount( 1, DeskLineWatch::$stamped );
		$this->assertArrayNotHasKey( ZEST_Desk_Catchup::OLD_ACCEPT_HOOK, $GLOBALS['zdz_test_cron'] );
	}

	/** @dataProvider no_stamp */
	public function test_no_stamp( callable $so ): void {
		$d = $this->approved_old();
		$so( $d );
		ZEST_Desk_Catchup::old_accept( '5120', 0 );
		$this->assertSame( array(), DeskLineWatch::$stamped );
		$this->assertArrayNotHasKey( ZEST_Desk_Catchup::OLD_ACCEPT_HOOK, $GLOBALS['zdz_test_cron'], 'and it is not tried again' );
	}

	public static function no_stamp(): array {
		return array(
			'nobody approved it'              => array( static function ( $d ) {
				DeskLineStore::$docs[ $d ]['approved_at'] = null;
			} ),
			'no desk record of it'            => array( static function ( $d ) {
				unset( DeskLineStore::$docs[ $d ] );
			} ),
			'its record names another'        => array( static function ( $d ) {
				$b                           = DeskLineGate::unseal( DeskLineStore::$bodies[ $d ] );
				$b['old_fb']['id']           = '1';
				DeskLineStore::$bodies[ $d ] = DeskLineGate::seal( $b );
			} ),
			'voided'                          => array( static function ( $d ) {
				DeskLineStore::$docs[ $d ]['status'] = 'void';
			} ),
			'changed since it was approved'   => array( static function () {
				DeskLineOld::$row_same = false;
			} ),
			'the billing system has it no more' => array( static function ( $d ) {
				DeskLineStore::$docs[ $d ] = array_merge( DeskLineStore::$docs[ $d ], array( 'fb_accept' => 'failed', 'fb_note' => 'not_found' ) );
			} ),
			'another request is at it'        => array( static function () {
				$GLOBALS['zdz_test_options'][ '_zest_desk_old_accept_' . md5( '5120' ) ] = time() . ':another';
			} ),
		);
	}

	public function test_a_store_that_does_not_answer_is_asked_again_five_times(): void {
		$this->approved_old();
		DeskLineStore::$down = true;
		foreach ( array( 0, 1, 2, 3 ) as $try ) {
			$GLOBALS['zdz_test_cron'] = array();
			ZEST_Desk_Catchup::old_accept( '5120', $try );
			$this->assertSame( array( '5120', $try + 1 ), $GLOBALS['zdz_test_cron'][ ZEST_Desk_Catchup::OLD_ACCEPT_HOOK ][0]['args'] );
		}
		$GLOBALS['zdz_test_cron'] = array();
		ZEST_Desk_Catchup::old_accept( '5120', 4 );
		$this->assertSame( array(), $GLOBALS['zdz_test_cron'] );
		$this->assertArrayNotHasKey( '_zest_desk_old_accept_' . md5( '5120' ), $GLOBALS['zdz_test_options'], 'its lock is given back' );
	}

	public function test_an_id_that_is_none_asks_nothing(): void {
		foreach ( array( '', 'a b', array(), null, str_repeat( '1', 65 ) ) as $id ) {
			ZEST_Desk_Catchup::old_accept( $id );
		}
		$this->assertSame( array(), DeskLineStore::$calls );
	}

	/* ─────────────────────────── marking older draft invoices sent ─────────────────────────── */

	public function test_paid_in_full_it_is_marked_whether_or_not_it_was_emailed(): void {
		$i = $this->linked_done( 'invoice', 6401, array( 'emailed_at' => '2026-03-04T10:00:00Z' ) );
		$j = $this->linked_done( 'invoice', 6402 );
		foreach ( array( $i => '6401', $j => '6402' ) as $d => $fid ) {
			DeskLineBooks::$payments[ 8000 + (int) $fid ] = array( 'id' => 8000 + (int) $fid, 'vis_state' => 0, 'invoiceid' => (int) $fid, 'amount' => array( 'amount' => '1000.00' ), 'date' => '2026-03-04', 'type' => 'Check', 'note' => '' );
			$this->assertTrue( ZEST_Desk_Catchup::old_mark_add( (string) $d, $fid, '000' . $fid, (string) $d === $i ) );
		}
		$this->assertSame( 2, DeskLine::run()['marked'] );
		$this->assertCount( 2, $this->marks() );
		$this->assertCount( 2, DeskLineBooks::sent(), 'nothing else is written to them' );
		$this->assertSame( array( $i => 'marked', $j => 'marked' ), ZEST_Desk_Catchup::old_marks_view() );
		DeskLine::later( 90000 );
		$this->assertCount( 2, $this->marks() );
	}

	public function test_owing_it_follows_the_same_rules(): void {
		$i = $this->linked_done( 'invoice', 6403, array( 'emailed_at' => '2026-03-04T10:00:00Z' ) );
		$j = $this->linked_done( 'invoice', 6404 );
		ZEST_Desk_Catchup::old_mark_add( $i, '6403', '6403', true );
		ZEST_Desk_Catchup::old_mark_add( $j, '6404', '6404', false );
		$this->assertSame( 2, DeskLine::run()['left_draft'] );
		$this->assertSame( array( 'owing_off', 'not_emailed' ), array( $this->entry( $i )['why'], $this->entry( $j )['why'] ) );
		$this->assertSame( array( $i => 'draft', $j => 'draft' ), ZEST_Desk_Catchup::old_marks_view() );
		$this->owing();
		DeskLineBooks::$reads = array( 'late_reminders' => array( array( 'enabled' => false ) ) );
		DeskLine::later();
		$this->assertCount( 1, $this->marks() );
		$this->assertStringEndsWith( '/6403', $this->marks()[0]['path'] );
		// Emailed from the desk now: it no longer waits for that.
		DeskLineStore::$docs[ $j ]['emailed_at'] = '2026-03-05T10:00:00Z';
		$this->assertFalse( ZEST_Desk_Catchup::old_mark_add( $j, '6404', '6404', true ) );
		DeskLine::later();
		$this->assertCount( 2, $this->marks() );
	}

	public function test_with_reminders_on_it_stays_a_draft_and_is_let_be_after_five_looks(): void {
		$i = $this->linked_done( 'invoice', 6405, array( 'emailed_at' => '2026-03-04T10:00:00Z' ) );
		ZEST_Desk_Catchup::old_mark_add( $i, '6405', '6405', true );
		$this->owing();
		DeskLineBooks::$reads = array( 'late_reminders' => array( array( 'enabled' => true ) ) );
		for ( $n = 0; $n < 9; $n++ ) {
			DeskLine::later( 20000 );
		}
		$this->assertCount( 0, $this->marks() );
		$this->assertSame( array( 'dropped', 'reminders_on' ), array( $this->entry( $i )['done'], $this->entry( $i )['dropped_for'] ) );
		$this->assertSame( array( $i => 'draft' ), ZEST_Desk_Catchup::old_marks_view() );
	}

	/** @dataProvider not_a_draft_to_mark */
	public function test_nothing_is_written_to_it( callable $so, string $done, string $view ): void {
		$i = $this->linked_done( 'invoice', 6406, array( 'emailed_at' => '2026-03-04T10:00:00Z' ) );
		ZEST_Desk_Catchup::old_mark_add( $i, '6406', '6406', true );
		$so( $i );
		DeskLine::run();
		$this->assertNothingWritten();
		$this->assertSame( $done, $this->entry( $i )['done'] ?? '' );
		$this->assertSame( $view, ZEST_Desk_Catchup::old_marks_view()[ $i ] ?? '' );
	}

	public static function not_a_draft_to_mark(): array {
		return array(
			'a person sent it there'           => array( static function () {
				DeskLineBooks::$invoices[6406]['status'] = 2;
			}, 'sent_already', 'marked' ),
			'it is deleted there'              => array( static function () {
				DeskLineBooks::$invoices[6406]['vis_state'] = 1;
			}, 'dropped', '' ),
			'voided on the desk'               => array( static function ( $i ) {
				DeskLineStore::$docs[ $i ] = array_merge( DeskLineStore::$docs[ $i ], array( 'status' => 'void', 'fb_state' => 'void' ) );
			}, 'dropped', '' ),
			'its record names another'         => array( static function ( $i ) {
				$b                           = DeskLineGate::unseal( DeskLineStore::$bodies[ $i ] );
				$b['old_fb']['id']           = '1';
				DeskLineStore::$bodies[ $i ] = DeskLineGate::seal( $b );
			}, 'dropped', '' ),
			'a payment of it is not there yet' => array( static function ( $i ) {
				DeskLine::pay( $i, 5000, 'check', array( 'fb_state' => 'check', 'fb_checked' => 1 ) );
			}, '', '' ),
		);
	}

	public function test_one_whose_payment_hides_its_state_is_marked_once_and_no_more(): void {
		$i = $this->linked_done( 'invoice', 6407, array( 'emailed_at' => '2026-03-04T10:00:00Z' ) );
		DeskLineBooks::$invoices[6407]['v3_status'] = 'paid';
		DeskLineBooks::$payments[8407] = array( 'id' => 8407, 'vis_state' => 0, 'invoiceid' => 6407, 'amount' => array( 'amount' => '1000.00' ), 'date' => '2026-03-04', 'type' => 'Check', 'note' => '' );
		ZEST_Desk_Catchup::old_mark_add( $i, '6407', '6407', true );
		$this->fault( static function ( $m, $p, $q, $d ) {
			return isset( $d['invoice']['action_mark_as_sent'] );
		}, 'before', DeskLineBooks::refusal() );
		for ( $n = 0; $n < 6; $n++ ) {
			DeskLine::later( 20000 );
		}
		$this->assertCount( 1, $this->marks() );
		$this->assertCount( 1, DeskLine::notes( 'mark_unclear' ) );
		$this->assertCount( 1, $this->dates() );
	}

	public function test_a_mark_that_landed_unanswered_is_not_sent_again_and_its_date_is_only_told(): void {
		$i = $this->linked_done( 'invoice', 6408, array( 'emailed_at' => '2026-03-04T10:00:00Z' ) );
		DeskLineBooks::$payments[8408] = array( 'id' => 8408, 'vis_state' => 0, 'invoiceid' => 6408, 'amount' => array( 'amount' => '1000.00' ), 'date' => '2026-03-04', 'type' => 'Check', 'note' => '' );
		ZEST_Desk_Catchup::old_mark_add( $i, '6408', '6408', true );
		$this->moves_date( 'action_mark_as_sent', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->assertArrayNotHasKey( $i, ZEST_Desk_Catchup::old_marks_view(), 'it may read as sent: the desk says neither' );
		$this->all_well();
		DeskLine::later( 1000 );
		$this->assertCount( 1, $this->marks() );
		$this->assertSame( 'marked', $this->entry( $i )['done'] );
		$this->assertSame( array( '2025-11-02', '2026-12-18' ), array( $this->dates()[0]['knew'], $this->dates()[0]['now'] ) );
		$this->assertSame( '2026-12-18', DeskLineBooks::$invoices[6408]['create_date'] );
	}

	public function test_ten_are_looked_at_in_a_run_and_waiting_ones_rest(): void {
		foreach ( range( 1, 12 ) as $n ) {
			$d = $this->linked_done( 'invoice', 6500 + $n, array( 'emailed_at' => '2026-03-04T10:00:00Z' ) );
			ZEST_Desk_Catchup::old_mark_add( $d, (string) ( 6500 + $n ), '', true );
		}
		$this->assertSame( 10, DeskLine::run()['left_draft'] );
		$this->assertSame( 2, DeskLine::later()['left_draft'] );
	}

	public function test_the_list_keeps_five_hundred_the_finished_ones_go_first(): void {
		$p = array();
		foreach ( range( 1, 500 ) as $n ) {
			$p[ 'd_' . str_pad( (string) $n, 20, '0', STR_PAD_LEFT ) ] = array( 'fb_id' => (string) $n, 'number' => (string) $n, 'at' => 1.0, 'emailed' => true, 'tries' => 0 ) + ( 300 === $n ? array( 'done' => 'marked' ) : array() );
		}
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::OLD_MARKS ] = $p;
		$this->assertTrue( ZEST_Desk_Catchup::old_mark_add( 'd_' . str_repeat( 'a', 20 ), '7001', '7001', true ) );
		$this->assertCount( 0, DeskLine::notes( 'not_marked_sent' ), 'the finished one went, and nobody needs to know' );
		$this->assertTrue( ZEST_Desk_Catchup::old_mark_add( 'd_' . str_repeat( 'b', 20 ), '7002', '7002', true ) );
		$this->assertCount( 1, DeskLine::notes( 'not_marked_sent' ) );
		$this->assertCount( 500, DeskLine::option( ZEST_Desk_Catchup::OLD_MARKS ) );
	}

	public function test_an_entry_a_person_adds_while_a_run_is_at_it_stays(): void {
		$i   = $this->linked_done( 'invoice', 6409, array( 'emailed_at' => '2026-03-04T10:00:00Z' ) );
		$new = 'd_' . str_repeat( 'c', 20 );
		ZEST_Desk_Catchup::old_mark_add( $i, '6409', '6409', true );
		DeskLineBooks::$fault = static function ( $m, $p ) use ( $new ) {
			if ( '/invoices/invoices/6409' === $p ) {
				ZEST_Desk_Catchup::old_mark_add( $new, '6410', '6410', true );
			}
			return null;
		};
		DeskLine::run();
		$this->assertArrayHasKey( $new, DeskLine::option( ZEST_Desk_Catchup::OLD_MARKS ) );
		$this->assertSame( 'owing_off', $this->entry( $i )['why'] );
	}

	public function test_only_a_desk_record_with_a_billing_id_goes_on_the_list(): void {
		foreach ( array( array( 'x', '1' ), array( 'd_' . str_repeat( 'a', 20 ), 'a b' ), array( 'd_' . str_repeat( 'a', 20 ), '' ) ) as $bad ) {
			$this->assertFalse( ZEST_Desk_Catchup::old_mark_add( $bad[0], $bad[1], '', true ) );
		}
		$this->assertNull( DeskLine::option( ZEST_Desk_Catchup::OLD_MARKS ) );
	}
}
