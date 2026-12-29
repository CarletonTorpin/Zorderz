<?php
/**
 * The Document desk: one record for each older document, made once and done with the billing system's own id before
 * anything is emailed or paid.
 *
 *   - the number is the document's own, never a day's own number, never two documents' (one-to-one for whole-number ids);
 *   - pressing twice, two people at once, or an answer that is lost never makes a second record;
 *   - a record under that number that is another document's, or can't be opened, is never used;
 *   - the store's claim is respected: another request's is waited for, a dead one's is taken over, nothing is ever sent;
 *   - its body keeps the customer and the lines apart, so nothing that does not know older documents finds any to send;
 *   - what changed since, and what waits for a person, is said the same way in every list;
 *   - a customer's approval on the desk's page is recorded once, as theirs.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-old-stubs.php';

final class DeskOldRecordTest extends ZDZ_Test_DeskOld_Case {

	/* ── the number ──────────────────────────────────────────────────── */

	public function test_a_documents_number_is_its_own_and_never_a_days_number(): void {
		$seen = array();
		$bad  = array();
		$ids  = array_merge( range( 1, 300 ), array( 4400, 4401, 123456789, 987654321, 4063492400, 4063492401, 999999999999 ) );   // its one-to-one range ends at 4063492400
		foreach ( array( 'estimate' => 'E', 'invoice' => 'I' ) as $kind => $letter ) {
			foreach ( $ids as $id ) {
				$n = ZEST_Desk_Old::linked_number( $kind, (string) $id );
				if ( isset( $seen[ $n ] ) || ! ZEST_Docs_Gate::is_temp_number( $n ) || ! ZEST_Desk_Old::is_linked_number( $n ) || $n[5] !== $letter || ZEST_Docs_Gate::looks_like_code( $n ) ) {
					$bad[] = $kind . ' ' . $id . ' ' . $n;
				}
				$seen[ $n ] = true;
			}
		}
		$this->assertSame( array(), $bad );
		$this->assertCount( 2 * count( $ids ), $seen );
		$this->assertFalse( ZEST_Desk_Old::is_linked_number( 'DESK-E-0105-R4HW' ), 'a day\'s own number' );
		$this->assertFalse( ZEST_Desk_Old::is_linked_number( 'DESK-E-1231-R4HW' ) );
		$this->assertTrue( ZEST_Desk_Old::is_linked_number( 'DESK-E-0031-R4HW' ) );
		$this->assertFalse( ZEST_Desk_Old::is_linked_number( '1001' ) );
	}

	public function test_both_forms_of_a_number_are_told_the_one_in_use_first(): void {
		$bad = array();
		foreach ( range( 1, 200 ) as $id ) {
			$both = ZEST_Desk_Old::linked_numbers( 'estimate', (string) $id );
			if ( 2 !== count( array_unique( $both ) ) || ZEST_Desk_Old::linked_number( 'estimate', (string) $id ) !== $both[0] ) {
				$bad[] = $id;
			}
		}
		$this->assertSame( array(), $bad );
		$this->assertSame( array(), ZEST_Desk_Old::linked_numbers( 'estimate', 'not an id' ) );
		$this->assertSame( array(), ZEST_Desk_Old::linked_numbers( 'receipt', '5' ) );
		$this->assertSame( '', ZEST_Desk_Old::linked_number( 'estimate', '0' ) );
	}

	public function test_an_id_that_is_not_a_number_has_one_too(): void {
		$a = ZEST_Desk_Old::linked_numbers( 'invoice', 'inv_01HX-9' );
		$this->assertCount( 2, $a );
		$this->assertSame( $a, ZEST_Desk_Old::linked_numbers( 'invoice', 'inv_01HX-9' ) );
		$this->assertNotSame( $a, ZEST_Desk_Old::linked_numbers( 'invoice', 'inv_01HX-8' ) );
		$this->assertTrue( ZEST_Desk_Old::is_linked_number( $a[0] ) );
	}

	public function test_the_numbers_stay_as_they_are_for_good(): void {
		// a record is found again by its number alone: another number, and every record made so far is lost sight of
		foreach ( array(
			'estimate 1'          => array( 'DESK-E-1300-AAAA', 'DESK-E-5700-DDDD' ),
			'estimate 501'        => array( 'DESK-E-4400-YH4D', 'DESK-E-8800-5Y23' ),
			'invoice 901'         => array( 'DESK-I-1600-J55G', 'DESK-I-6000-799R' ),
			'estimate 4063492400' => array( 'DESK-E-4497-X299', 'DESK-E-8897-WK66' ),
			'estimate 4063492401' => array( 'DESK-E-3473-PGQ6', 'DESK-E-7873-4RBG' ),
			'invoice inv_01HX-9'  => array( 'DESK-I-1991-TRWJ', 'DESK-I-6391-ZJP7' ),
		) as $of => $numbers ) {
			$this->assertSame( $numbers, ZEST_Desk_Old::linked_numbers( ...explode( ' ', $of ) ), $of );
		}
	}

	/* ── made once ───────────────────────────────────────────────────── */

	public function test_the_record_is_made_and_done_with_the_billing_id_in_one_press(): void {
		$this->estimate();
		$r = $this->linked();
		$this->assertTrue( $r['ok'] );
		$this->assertTrue( $r['made'] );
		$this->assertSame( ZEST_Desk_Old::linked_number( 'estimate', '501' ), $r['number'] );
		$doc = $this->store->docs[ $r['id'] ];
		$this->assertSame( array( 'done', '501', '1001', '77', 22200 ), array( $doc['fb_state'], $doc['fb_id'], $doc['fb_number'], $doc['fb_client_id'], $doc['total_cents'] ) );
		$this->assertStringStartsWith( 's1:', $doc['body'], 'sealed' );
		$this->assertStringStartsWith( 's1:', $doc['label'] );
		$again = $this->linked();
		$this->assertSame( array( true, false, $r['id'] ), array( $again['ok'], $again['made'], $again['id'] ) );
		$this->assertCount( 1, $this->store->docs );
	}

	public function test_an_invoices_record_can_take_what_it_still_owed_and_no_more(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901', array( 'due_date' => '2026-02-01', 'estimateid' => '501' ) );
		$r = $this->linked( '901', 'invoice', self::CASEY );
		$this->assertTrue( $r['ok'] );
		$doc = $this->store->docs[ $r['id'] ];
		$this->assertSame( 20000, $doc['total_cents'] );
		$body = ZEST_Docs_Gate::unseal( $doc['body'] );
		$this->assertSame( '2026-02-01', $body['due'] );
		$this->assertSame( array( 22200, 2200, 20000, '501' ), array( $body['old_fb']['amount_cents'], $body['old_fb']['paid_before_cents'], $body['old_fb']['outstanding_cents'], $body['old_fb']['estimate_id'] ) );
		$label = ZEST_Docs_Gate::unseal( $doc['label'] );
		$this->assertSame( array( '2026-02-01', array( 'k' => 'i', 'id' => '901', 'n' => '2001', 't' => 22200, 'p' => 2200 ) ), array( $label['due'], $label['old'] ), 'the lists read the label alone' );
		$this->assertSame( array( 'kind' => 'invoice', 'id' => '901', 'number' => '2001', 'total' => 22200, 'before' => 2200 ), ZEST_Desk_Old::old_of_label( $label ), 'its whole total and what was paid before' );
		$this->assertNull( ZEST_Desk_Old::kept_print( $r['id'] ), 'an estimate\'s only' );
	}

	/** The desk's list says of an older invoice what the opened document says: its whole total, and all that was paid. */
	public function test_the_list_shows_an_older_invoices_whole_total(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901' );
		$r     = $this->linked( '901', 'invoice', self::CASEY );
		$label = ZEST_Docs_Gate::unseal( $this->store->docs[ $r['id'] ]['label'] );
		$draw  = new ReflectionMethod( 'ZEST_Desk', 'list_row' );
		$draw->setAccessible( true );
		$says  = static function ( int $here, array $label ) use ( $draw, $r ): array {
			$row = array( 'id' => $r['id'], 'kind' => 'invoice', 'number' => $r['number'], 'total_cents' => 20000, 'paid_cents' => $here, 'created_by' => 0 );
			$l   = $draw->invoke( null, $row, $label, ZEST_Desk_Old::old_of_label( $label ) );
			return array( $l['number'], $l['total'], $l['paid'], $l['due'], $l['total_owed'] );
		};
		$this->assertSame( array( '2001', '222.00', '22.00', '200.00', false ), $says( 0, $label ) );
		$this->assertSame( array( '2001', '222.00', '122.00', '100.00', false ), $says( 10000, $label ), 'paid on here' );
		$this->assertSame( array( '2001', '222.00', '222.00', '0.00', false ), $says( 20000, $label ) );
		unset( $label['old']['t'] );
		$this->assertSame( array( '2001', '200.00', '0.00', '200.00', true ), $says( 0, $label ), 'where only what was owed is known, the screen says "owed"' );
	}

	public function test_an_answer_that_is_lost_never_makes_a_second_record(): void {
		$this->estimate();
		foreach ( array( 'doc.create', 'fb.claim', 'fb.done' ) as $lost ) {
			$this->store->docs = array();
			$this->store->lose = array( $lost );
			$r                 = $this->linked();
			if ( empty( $r['ok'] ) ) {
				$this->assertSame( 'unreachable', $r['code'], $lost );
				$r = $this->linked_later();
			}
			$this->assertTrue( $r['ok'], $lost );
			$this->assertCount( 1, $this->store->docs, $lost );
			$this->assertSame( 'done', $this->store->docs[ $r['id'] ]['fb_state'] );
		}
	}

	public function test_a_make_or_an_end_whose_answer_is_lost_is_made_good_in_the_same_press(): void {
		$this->estimate();
		foreach ( array( 'doc.create', 'fb.done' ) as $lost ) {
			$this->store->docs  = array();
			$this->store->calls = array();
			$this->store->lose  = array( $lost );
			$this->assertTrue( $this->linked()['ok'], $lost );
			$this->assertCount( 1, $this->store->docs, $lost );
			$this->assertSame( 2, $this->store->asked( $lost ), $lost );
		}
	}

	public function test_a_store_that_falls_silent_at_any_step_is_said_and_the_next_press_finds_the_one_record(): void {
		$this->estimate();
		foreach ( array( array( 'doc.find', 1, 0 ), array( 'doc.create', 1, 0 ), array( 'doc.find', 3, 1 ), array( 'doc.get', 1, 1 ), array( 'fb.claim', 1, 1 ), array( 'fb.done', 1, 1 ), array( 'doc.get', 2, 1 ) ) as $at ) {
			list( $op, $nth, $made ) = $at;
			$this->store->docs       = array();
			$n                       = 0;
			$this->store->on         = static function ( $now, $args, $store ) use ( &$n, $op, $nth ) {
				$n          += $now === $op ? 1 : 0;
				$store->down = $n >= $nth;
			};
			$r    = $this->linked();
			$what = $op . ' ' . $nth;
			$this->assertSame( array( false, 'unreachable' ), array( $r['ok'], $r['code'] ), $what );
			$this->assertNotSame( '', $r['message'], $what );
			$this->assertCount( $made, $this->store->docs, $what );
			$this->store->on   = null;
			$this->store->down = false;
			$this->assertTrue( $this->linked_later()['ok'], $what );
			$this->assertSame( array( 'done' ), array_column( $this->store->docs, 'fb_state' ), $what );
		}
	}

	public function test_the_stores_own_refusal_is_what_is_said(): void {
		$this->estimate();
		foreach ( array( 'doc.create' => 'too_large', 'doc.find' => 'bad_signature', 'doc.get' => 'server_error', 'fb.claim' => 'bad_args' ) as $op => $code ) {
			$this->store->docs   = array();
			$this->store->refuse = array( $op => $code );
			$r                   = $this->linked();
			$this->assertSame( array( false, $code ), array( $r['ok'], $r['code'] ), $op );
			$this->assertSame( 0, $this->store->asked( 'fb.done' ), $op );
		}
		$this->store->refuse = array();
	}

	public function test_a_text_that_can_not_be_sealed_never_becomes_an_empty_record(): void {
		$this->estimate();
		$d = array( 'notes' => "\xB1\x31" ) + ZEST_Desk_Old::doc( self::ALEX, 'estimate', '501' );
		$this->assertSame( 'not_configured', ZEST_Desk_Old::link( self::ALEX, $d, 'morgan@example.com' )['code'] );
		$this->assertSame( 0, $this->store->asked( 'doc.create' ) );
	}

	/** The same press a moment later, with a claim that a lost answer left behind. */
	private function linked_later(): array {
		foreach ( $this->store->docs as $k => $d ) {
			$this->store->docs[ $k ]['fb_at'] = '2026-01-01T00:00:00Z';
		}
		$this->again();
		return $this->linked();
	}

	public function test_two_presses_at_once_make_one_record(): void {
		$this->estimate();
		$d               = ZEST_Desk_Old::doc( self::ALEX, 'estimate', '501' );
		$this->store->on = function ( $op, $args, $store ) use ( $d ) {
			if ( 'doc.create' === $op ) {
				$store->on = null;
				ZEST_Desk_Old::link( self::CASEY, $d, 'robin@example.com' );   // the other press gets there first
			}
		};
		$r = ZEST_Desk_Old::link( self::ALEX, $d, 'morgan@example.com' );
		$this->assertTrue( $r['ok'] );
		$this->assertFalse( $r['made'] );
		$this->assertCount( 1, $this->store->docs );
	}

	public function test_a_store_that_does_not_answer_makes_nothing(): void {
		$this->estimate();
		$this->store->down = true;
		$r                 = $this->linked();
		$this->assertSame( array( false, 'unreachable' ), array( $r['ok'], $r['code'] ) );
		$this->assertSame( 0, $this->store->asked( 'doc.create' ), 'first it must know there is none' );
		$this->assertNotSame( '', $r['message'] );
	}

	public function test_without_the_sealing_key_nothing_leaves(): void {
		$this->estimate();
		$d                   = ZEST_Desk_Old::doc( self::ALEX, 'estimate', '501' );
		ZEST_Docs_Gate::$key = 'short';
		$this->assertSame( 'not_configured', ZEST_Desk_Old::link( self::ALEX, $d, 'morgan@example.com' )['code'] );
		$this->assertCount( 0, $this->store->docs );
	}

	/* ── only its own ────────────────────────────────────────────────── */

	public function test_a_record_that_can_not_be_opened_is_not_used_and_no_other_is_made(): void {
		$this->estimate();
		$r                                    = $this->linked();
		$this->store->docs[ $r['id'] ]['body'] = 's1:' . base64_encode( str_repeat( 'x', 80 ) );
		$again                                = $this->linked();
		$this->assertSame( array( false, 'mismatch' ), array( $again['ok'], $again['code'] ) );
		$this->assertCount( 1, $this->store->docs );
	}

	public function test_another_documents_record_under_that_number_leaves_the_other_form(): void {
		$this->estimate();
		$r  = $this->linked();
		$id = $r['id'];
		// as if another document's record had this number
		$body                              = ZEST_Docs_Gate::unseal( $this->store->docs[ $id ]['body'] );
		$body['old_fb']['id']              = 'x_other';
		$this->store->docs[ $id ]['body']  = ZEST_Docs_Gate::seal( $body );
		$this->store->docs[ $id ]['fb_id'] = 'x_other';
		$again                             = $this->linked();
		$this->assertTrue( $again['ok'] );
		$this->assertTrue( $again['made'] );
		$this->assertSame( ZEST_Desk_Old::linked_numbers( 'estimate', '501' )[1], $again['number'] );
		$this->assertCount( 2, $this->store->docs );
		$third = $this->linked();
		$this->assertSame( $again['id'], $third['id'], 'found again under it' );
	}

	public function test_when_both_its_numbers_are_other_documents_nothing_is_made(): void {
		$this->estimate();
		foreach ( ZEST_Desk_Old::linked_numbers( 'estimate', '501' ) as $i => $number ) {
			$id                       = 'd_' . str_repeat( 'ab'[ $i ], 20 );
			$this->store->docs[ $id ] = array( 'id' => $id, 'kind' => 'estimate', 'number' => $number, 'status' => 'draft', 'fb_state' => 'done', 'fb_id' => 'x_' . $i, 'label' => '', 'body' => ZEST_Docs_Gate::seal( array( 'old_fb' => array( 'kind' => 'estimate', 'id' => 'x_' . $i ) ) ) );
		}
		$r = $this->linked();
		$this->assertSame( array( false, 'no_number' ), array( $r['ok'], $r['code'] ) );
		$this->assertSame( 0, $this->store->asked( 'doc.create' ) );
	}

	public function test_one_done_with_another_billing_id_or_void_is_not_used(): void {
		$this->estimate();
		$id = $this->linked()['id'];
		$this->store->docs[ $id ]['fb_id'] = '999';
		$this->assertSame( 'mismatch', $this->linked()['code'] );
		$this->store->docs[ $id ]['fb_id']  = '501';
		$this->store->docs[ $id ]['status'] = 'void';
		$this->assertSame( 'void', $this->linked()['code'] );
	}

	/* ── the claim ───────────────────────────────────────────────────── */

	public function test_another_requests_claim_is_waited_for_and_then_said(): void {
		$this->estimate();
		$id = $this->linked()['id'];
		$this->store->docs[ $id ] = array( 'fb_state' => 'sending', 'fb_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'fb_tries' => 9 ) + $this->store->docs[ $id ];
		$at                       = 0.0;
		ZEST_Desk_Old::$clock     = static function () use ( &$at ) {
			return $at;
		};
		ZEST_Desk_Old::$pause = static function () use ( &$at ) {
			$at += 0.5;
		};
		$r = $this->linked();
		$this->assertSame( array( false, 'busy' ), array( $r['ok'], $r['code'] ) );
		$this->assertGreaterThanOrEqual( ZEST_Desk_Old::LINK_WAIT_S, $at );

		$at                   = 0.0;
		ZEST_Desk_Old::$pause = function () use ( &$at, $id ) {
			$at += 0.5;
			$this->store->docs[ $id ]['fb_state'] = 'done';   // the other request finishes
		};
		$this->assertTrue( $this->linked()['ok'] );
	}

	public function test_a_dead_requests_claim_is_taken_over_through_check(): void {
		$this->estimate();
		$id = $this->linked()['id'];
		$this->store->docs[ $id ] = array( 'fb_state' => 'sending', 'fb_id' => '', 'fb_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 ), 'fb_tries' => 9 ) + $this->store->docs[ $id ];
		$r = $this->linked();
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 1, $this->store->asked( 'fb.stuck' ) );
		$this->assertSame( array( 'done', '501' ), array( $this->store->docs[ $id ]['fb_state'], $this->store->docs[ $id ]['fb_id'] ) );
	}

	/* ── the body ────────────────────────────────────────────────────── */

	public function test_the_body_keeps_customer_and_lines_apart_until_it_is_drawn(): void {
		$this->estimate( array( 'terms' => 'Net 30' ) );
		$r    = $this->linked();
		$body = ZEST_Docs_Gate::unseal( $this->store->docs[ $r['id'] ]['body'] );
		$this->assertSame( array( array(), array() ), array( $body['customer'], $body['lines'] ) );
		$this->assertSame( 0, $body['for']['uid'], 'an older document credits nobody here' );
		$view = ZEST_Desk_Old::view_body( $body );
		$this->assertSame( 'morgan@example.com', $view['customer']['email'] );
		$this->assertSame( 'Widget', $view['lines'][ count( $view['lines'] ) - 1 ]['name'] );
		$this->assertSame( 'Net 30', $view['terms'] );
		$old = ZEST_Desk_Old::old_of_body( $body );
		$this->assertSame( array( 'estimate', '501', '1001' ), array( $old['kind'], $old['id'], $old['number'] ) );
		$label = ZEST_Desk_Old::old_of_label( ZEST_Docs_Gate::unseal( $this->store->docs[ $r['id'] ]['label'] ) );
		$this->assertSame( array( 'kind' => 'estimate', 'id' => '501', 'number' => '1001' ), $label );
	}

	public function test_a_desk_document_of_its_own_stands_for_nothing_older(): void {
		$own = array( 'customer' => array( 'name' => 'Morgan' ), 'lines' => array( 1 ) );
		$this->assertNull( ZEST_Desk_Old::old_of_body( $own ) );
		$this->assertSame( $own, ZEST_Desk_Old::view_body( $own ) );
		foreach ( array( array( 'kind' => 'receipt', 'id' => '5' ), array( 'kind' => 'estimate', 'id' => '0' ), array( 'kind' => 'estimate', 'id' => 'a b' ), 'x' ) as $bad ) {
			$this->assertNull( ZEST_Desk_Old::old_of_body( array( 'old_fb' => $bad ) ) );
		}
		$this->assertNull( ZEST_Desk_Old::old_of_label( array( 'old' => array( 'k' => 'x', 'id' => '5' ) ) ) );
	}

	/* ── what the screens say ────────────────────────────────────────── */

	/** The states of one record as the lists read them. */
	private function state( string $kind = 'estimate', string $id = '501' ): array {
		$this->again();
		$s = ZEST_Desk_Old::desk_states( $kind, array( $id, '777' ) );
		$this->assertSame( array( $id ), array_map( 'strval', array_keys( $s ) ), 'no record, no entry' );
		return ZEST_Desk_Old::desk_extras( $kind, $s )[ $id ];
	}

	public function test_a_list_says_what_the_desk_has_and_what_changed_since(): void {
		$this->estimate();
		$id = $this->linked()['id'];
		$this->store->docs[ $id ] = array( 'emailed_at' => '2026-01-08T10:00:00Z', 'emailed_count' => 2, 'viewed_count' => 1, 'engaged_count' => 1 ) + $this->store->docs[ $id ];
		$s = $this->state();
		$this->assertSame( array( $id, 'done', 2, 2, '222.00', false, false, false, '' ), array( $s['id'], $s['fb_state'], $s['emailed_count'], $s['viewed'], $s['total'], $s['changed'], $s['est_accepted'], $s['approved_changed'], $s['fb_mark'] ) );
		$this->assertArrayNotHasKey( 'held', $s );
		$this->estimate( array( 'items_json' => self::items( 'AA', 111, 'Gadget' ) ) );
		$this->assertTrue( $this->state()['changed'], 'other lines at the same total' );
		$this->db->fail = array( '/FROM wp_zest_estimates/' );
		$this->assertFalse( $this->state()['changed'], 'what could not be read says nothing changed' );
		$this->db->fail    = array();
		$this->store->down = true;
		$this->assertNull( ZEST_Desk_Old::desk_states( 'estimate', array( '501' ) ) );
	}

	public function test_the_stores_list_is_read_page_by_page_until_all_are_found(): void {
		foreach ( array( '501', '502', '503' ) as $id ) {
			$this->estimate( array( 'billing_doc_id' => $id ) );
			$this->linked( $id );
		}
		$this->store->page = 1;   // newest first: 503, 502, 501
		foreach ( array( array( array( '503' ), 1 ), array( array( '502', '503' ), 2 ), array( array( '501' ), 3 ), array( array( '777' ), 3 ) ) as $x ) {
			$this->store->calls = array();
			$got                = array_map( 'strval', array_keys( ZEST_Desk_Old::desk_states( 'estimate', $x[0] ) ) );
			sort( $got );
			$this->assertSame( array_values( array_diff( $x[0], array( '777' ) ) ), $got );
			$this->assertSame( $x[1], $this->store->asked( 'doc.list' ), implode( ' ', $x[0] ) );
		}
	}

	public function test_an_approved_estimate_that_changed_waits_for_a_person(): void {
		$row = $this->estimate();
		$id  = $this->linked()['id'];
		$this->store->docs[ $id ] = array( 'approved_at' => '2026-01-08T10:00:00Z', 'fb_accept' => 'waiting' ) + $this->store->docs[ $id ];
		ZEST_Desk_Old::keep_seen( $id, 1, ZEST_Docs_Gate::unseal( $this->store->docs[ $id ]['body'] ) );
		$this->assertFalse( $this->state()['approved_changed'] );
		$this->assertSame( array( '501' => false ), ZEST_Desk_Old::approved_changed_of( array( '501' => $this->store->docs[ $id ] ) ) );

		$this->db->update( 'wp_zest_estimates', array( 'notes' => 'Bring the long ladder.' ), array( 'id' => $row ) );
		$s = $this->state();
		$this->assertTrue( $s['changed'] );
		$this->assertTrue( $s['approved_changed'] );
		$this->assertSame( array( '501' => true ), ZEST_Desk_Old::approved_changed_of( array( '501' => $this->store->docs[ $id ] ) ) );

		// accepted here before that change: it matters only while the billing system still waits to be told
		$this->db->update( 'wp_zest_estimates', array( 'status' => 'accepted', 'accepted_at' => '2026-01-08 10:01:00' ), array( 'id' => $row ) );
		$s = $this->state();
		$this->assertTrue( $s['est_accepted'] );
		$this->assertTrue( $s['approved_changed'] );
		$this->store->docs[ $id ]['fb_accept'] = 'done';
		$this->assertFalse( $this->state()['approved_changed'] );
		$this->store->docs[ $id ]['fb_note'] = 'changed_since';
		$this->assertTrue( $this->state()['approved_changed'], 'the desk\'s line found it changed' );
	}

	public function test_an_invoice_changed_when_its_balance_moved_for_another_reason_than_the_desks_payments(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901' );
		$id = $this->linked( '901', 'invoice', self::CASEY )['id'];
		$this->assertFalse( $this->state( 'invoice', '901' )['changed'] );
		$this->store->docs[ $id ]['paid_cents'] = 5000;
		$owes = function ( string $amount ) {
			$this->ledger_invoice( '901', array( 'outstanding' => $amount, 'paid' => (string) ( 222 - (float) $amount ) ) );
			$this->copy( '901', array( 'outstanding' => array( 'amount' => $amount ), 'paid' => array( 'amount' => (string) ( 222 - (float) $amount ) ) ) );
			return $this->state( 'invoice', '901' )['changed'];
		};
		$this->assertFalse( $owes( '150.00' ), 'the desk\'s own payment reached it' );
		$this->assertTrue( $owes( '100.00' ), 'another payment did too' );
		$this->assertTrue( $owes( '222.00' ), 'it owes more' );
	}

	/* ── the customer's own approval ─────────────────────────────────── */

	public function test_an_approval_on_the_desks_page_is_recorded_once_as_the_customers(): void {
		$row   = $this->estimate( array( 'created_by' => self::JORDAN, 'salesperson' => 'JJ', 'items_json' => self::items( 'JJ' ) ) );
		$entry = $this->db->one( 'wp_zest_estimates', 'id', $row );
		$this->assertTrue( ZEST_Accept_Watch::stamp( $entry, 'desk' ) );
		$now = $this->db->one( 'wp_zest_estimates', 'id', $row );
		$this->assertSame( array( 'accepted', 'desk', '0' ), array( $now['status'], $now['accepted_source'], $now['accepted_by'] ) );
		$this->assertNotSame( '', (string) $now['accepted_at'] );
		$this->assertFalse( ZEST_Accept_Watch::stamp( $entry, 'desk' ), 'once' );
		$d = ZEST_Accept_Watch::detail( $entry, 'desk', 0, false, false );
		$this->assertSame( array( 'customer', 'waiting', array( self::JORDAN ) ), array( $d['who'], $d['billing_state'], $d['salesperson_uids'] ) );
		$this->assertSame( array( 'unknown', 'accepted' ), array_values( array_intersect_key( ZEST_Accept_Watch::detail( $entry, 'watch', 0, false, false ), array( 'who' => 1, 'billing_state' => 1 ) ) ) );
		$this->assertSame( array( 'staff', 'manual' ), array_values( array_intersect_key( ZEST_Accept_Watch::detail( $entry, 'manual', self::ALEX, false, false ), array( 'who' => 1, 'billing_state' => 1 ) ) ) );
	}

	public function test_an_invoiced_estimate_stays_invoiced_when_its_approval_is_recorded(): void {
		$row   = $this->estimate( array( 'status' => 'converted' ) );
		$entry = $this->db->one( 'wp_zest_estimates', 'id', $row );
		$this->assertTrue( ZEST_Accept_Watch::stamp( $entry, 'desk' ) );
		$this->assertFalse( ZEST_Accept_Watch::stamp( $entry, 'desk' ) );
		$now = $this->db->one( 'wp_zest_estimates', 'id', $row );
		$this->assertSame( 'converted', $now['status'] );
		$this->assertNotNull( $now['accepted_at'] );
	}
}
