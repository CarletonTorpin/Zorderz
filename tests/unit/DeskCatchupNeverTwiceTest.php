<?php
/**
 * The Document desk's line never makes a document twice in the billing system, and never sends again by itself what may
 * already be there: only a person's "Send again" does, and that looks its number up first.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupNeverTwiceTest extends DeskCatchupCase {

	/* ─────────────────────────── what each answer to a create means ─────────────────────────── */

	/** @dataProvider answers */
	public function test_what_becomes_of_it_for_each_answer( array $answer, string $state, string $code, string $why ): void {
		$a = DeskLine::doc( 'DESK-E-0304-ANSA' );
		$b = DeskLine::doc( 'DESK-E-0304-ANSB' );
		$this->create_fails( 'estimates', 'before', $answer );
		$r = DeskLine::run();
		$this->assertSame( array( $state, $code, $why ), array( DeskLine::state( $a ), DeskLine::code( $a ), $r['why'] ), DeskLine::note( $a ) );
		if ( 'billing_down' === $why ) {
			$this->assertSame( array( 'waiting', 0 ), array( DeskLine::state( $b ), DeskLine::row( $b )['fb_tries'] ), 'nothing more is sent in this run' );
		}
		if ( 'unknown' === $code ) {
			$this->all_well();
			$sent = count( DeskLineBooks::created( 'estimates' ) );
			for ( $i = 0; $i < 3; $i++ ) {
				DeskLine::later();
			}
			$this->assertChecked( $a, 'unknown', 'no run touches it again' );
			$this->assertDone( $b );
			$this->assertSame( $sent + 1, count( DeskLineBooks::created( 'estimates' ) ) );
		}
	}

	public static function answers(): array {
		$b = array( 'DeskLineBooks', 'answered' );
		return array(
			'the name could not be found'         => array( DeskLineBooks::curl( 6 ), 'waiting', 'not_sent', 'billing_down' ),
			'no connection'                       => array( DeskLineBooks::curl( 7 ), 'waiting', 'not_sent', 'billing_down' ),
			'too many requests'                   => array( $b( 429, '' ), 'waiting', 'not_sent', 'billing_down' ),
			'its sign-in was refused twice'       => array( array( 'stage' => 'sign_in_refused', 'code' => 401, 'body' => '', 'reason' => '' ), 'waiting', 'not_sent', 'billing_down' ),
			'no sign-in at all'                   => array( array( 'stage' => 'no_sign_in', 'code' => 0, 'body' => '', 'reason' => '' ), 'waiting', 'not_sent', 'billing_down' ),
			'its own refusal'                     => array( DeskLineBooks::refusal( 422 ), 'check', 'refused', 'billing_refusing' ),
			'no answer in time'                   => array( DeskLineBooks::curl( 28 ), 'check', 'unknown', 'billing_down' ),
			'the connection broke off'            => array( DeskLineBooks::curl( 77 ), 'check', 'unknown', 'billing_down' ),
			'a server error'                      => array( $b( 500, array( 'message' => 'oops' ) ), 'check', 'unknown', 'billing_down' ),
			'a gateway error page'                => array( $b( 502, '<html><body>Bad Gateway</body></html>' ), 'check', 'unknown', 'billing_down' ),
			'it gave up waiting for the request'  => array( $b( 408, '' ), 'check', 'unknown', 'billing_down' ),
			'the same, in its own words'          => array( DeskLineBooks::refusal( 408 ), 'check', 'unknown', 'billing_down' ),
			'a page nobody knows'                 => array( $b( 404, '<html>Not here</html>' ), 'check', 'unknown', 'billing_down' ),
			'a refusal without its error number'  => array( $b( 400, array( 'message' => 'Bad request' ) ), 'check', 'unknown', 'billing_down' ),
			'a redirect'                          => array( $b( 302, '' ), 'check', 'unknown', 'billing_down' ),
			'fine, but no document in it'         => array( $b( 200, array( 'response' => array( 'result' => array() ) ) ), 'check', 'unknown', 'billing_down' ),
			'fine, but the document has no id'    => array( $b( 201, array( 'response' => array( 'result' => array( 'estimate' => array( 'estimate_number' => '1001' ) ) ) ) ), 'check', 'unknown', 'billing_down' ),
			'fine, but not something to read'     => array( $b( 200, 'not json' ), 'check', 'unknown', 'billing_down' ),
			'fine, with an error of its own in it' => array( $b( 200, array( 'response' => array( 'errors' => array( array( 'errno' => 0, 'message' => 'odd' ) ) ) ) ), 'check', 'unknown', 'billing_down' ),
		);
	}

	public function test_no_web_page_ends_up_in_a_note(): void {
		$a = DeskLine::doc( 'DESK-E-0304-HTMX' );
		$this->create_fails( 'estimates', 'before', DeskLineBooks::answered( 502, '<html><body><h1>Bad Gateway</h1></body></html>' ) );
		DeskLine::run();
		$this->assertStringNotContainsString( '<', DeskLine::note( $a ) );
		$this->assertStringNotContainsStringIgnoringCase( 'gateway', DeskLine::note( $a ) );
	}

	/* ─────────────────────────── the answer that got lost ─────────────────────────── */

	public function test_an_answer_that_got_lost_waits_for_a_person(): void {
		$a = DeskLine::doc( 'DESK-E-0304-GNEA' );
		$b = DeskLine::doc( 'DESK-E-0304-GNEB' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		$r = DeskLine::run();
		$this->assertSame( array( 1, 'billing_down' ), array( $r['check'], $r['why'] ) );
		$this->assertChecked( $a, 'unknown' );
		$this->all_well();
		for ( $i = 0; $i < 4; $i++ ) {
			DeskLine::later( 1000 );
		}
		$this->assertChecked( $a, 'unknown' );
		$this->assertDone( $b );
		$this->assertCount( 2, DeskLineBooks::$estimates, 'one each' );
	}

	public function test_send_again_finds_it_by_its_number_and_makes_nothing(): void {
		$a = DeskLine::doc( 'DESK-E-0304-FNDA' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		DeskLine::again( $a );
		$r = DeskLine::later();
		$this->assertDone( $a );
		$this->assertSame( 1, $r['found'] );
		$this->assertCount( 1, DeskLineBooks::created( 'estimates' ) );
		$this->assertSame( (string) array_key_first( DeskLineBooks::$estimates ), DeskLine::row( $a )['fb_id'] );
		$look = array_values( array_filter( DeskLineBooks::$asked, static function ( $q ) {
			return isset( $q['query']['search[po_number]'] );
		} ) )[0];
		$this->assertSame( array( 'search[po_number]' => 'DESK-E-0304-FNDA', 'per_page' => 100, 'page' => 1 ), $look['query'], 'by its number alone: its customer may have been changed there' );
	}

	public function test_send_again_makes_it_once_when_it_is_plainly_not_there(): void {
		$a = DeskLine::doc( 'DESK-E-0304-NVRA' );
		$this->create_fails( 'estimates', 'before', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		DeskLine::again( $a );
		DeskLine::later();
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	/** @dataProvider unclear_searches */
	public function test_a_search_that_does_not_plainly_say_no_makes_nothing( callable $there, string $code ): void {
		$a = DeskLine::doc( 'DESK-E-0304-SRCH' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		$there( (int) array_key_first( DeskLineBooks::$estimates ) );
		$n = count( DeskLineBooks::$estimates );
		DeskLine::again( $a );
		DeskLine::later();
		$this->assertCount( $n, DeskLineBooks::$estimates, 'nothing was made' );
		$this->assertSame( $code, DeskLine::code( $a ), DeskLine::note( $a ) );
	}

	public static function unclear_searches(): array {
		return array(
			'two carry its number'                     => array( static function ( $id ) {
				DeskLineBooks::$estimates[ 7000 ] = array( 'id' => 7000, 'estimate_number' => '9100' ) + DeskLineBooks::$estimates[ $id ];
			}, 'lookup_unclear' ),
			'it carries the number with more after it' => array( static function ( $id ) {
				DeskLineBooks::$estimates[ $id ]['po_number'] = 'DESK-E-0304-SRCH (rev)';
			}, 'lookup_unclear' ),
			'the search is ignored'                    => array( static function ( $id ) {
				DeskLineBooks::$unfiltered                  = true;
				DeskLineBooks::$estimates[ $id ]['po_number'] = 'something else';
			}, 'lookup_unclear' ),
			'it is ignored, and all it shows is deleted' => array( static function ( $id ) {
				DeskLineBooks::$unfiltered    = true;
				DeskLineBooks::$estimates[ $id ] = array( 'po_number' => 'something else', 'vis_state' => 1 ) + DeskLineBooks::$estimates[ $id ];
			}, 'lookup_unclear' ),
			'there are more pages of them'             => array( static function ( $id ) {
				DeskLineBooks::$pages                         = 2;
				DeskLineBooks::$estimates[ $id ]['po_number'] = 'something else';
			}, 'lookup_failed' ),
			'the search does not answer'               => array( static function () {
				DeskLineBooks::$fault = static function ( $m, $path, $q ) {
					return isset( $q['search[po_number]'] ) ? array( 'before', DeskLineBooks::curl( 28 ) ) : null;
				};
			}, 'lookup_failed' ),
			'the search answers with a page'           => array( static function () {
				DeskLineBooks::$fault = static function ( $m, $path, $q ) {
					return isset( $q['search[po_number]'] ) ? array( 'before', DeskLineBooks::answered( 200, '<html>Maintenance</html>' ) ) : null;
				};
			}, 'lookup_failed' ),
		);
	}

	public function test_a_search_that_fails_three_times_waits_for_a_person(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SRCF' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		DeskLineBooks::$fault = static function ( $m, $path, $q ) {
			return isset( $q['search[po_number]'] ) ? array( 'before', DeskLineBooks::curl( 28 ) ) : null;
		};
		DeskLine::again( $a );
		DeskLine::later();
		$this->assertBack( $a, 'lookup_failed' );
		DeskLine::later();
		$this->assertChecked( $a, 'lookup_failed', 'the third try in all' );
		$this->assertCount( 1, DeskLineBooks::created( 'estimates' ) );
	}

	public function test_one_deleted_there_is_not_taken_for_it(): void {
		$a = DeskLine::doc( 'DESK-E-0304-DEYT' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		DeskLineBooks::$estimates[ array_key_first( DeskLineBooks::$estimates ) ]['vis_state'] = 1;
		DeskLine::again( $a );
		DeskLine::later();
		$this->assertCount( 2, DeskLineBooks::$estimates );
		$this->assertDone( $a, 'a person sent it again, and what is there was deleted: it is made' );
		$this->assertSame( (string) array_key_last( DeskLineBooks::$estimates ), DeskLine::row( $a )['fb_id'] );
	}

	/* ─────────────────────────── a run that dies ─────────────────────────── */

	public function test_a_run_that_dies_after_making_it_never_leads_to_a_second_one(): void {
		$a = DeskLine::doc( 'DESK-E-0304-DEAD' );
		$this->dies_before_done();
		$this->assertSame( 'error', DeskLine::run()['why'] );
		$this->assertSame( 'sending', DeskLine::state( $a ) );
		$this->assertCount( 1, DeskLineBooks::$estimates );
		// While it is "sending" no run takes it; after fifteen minutes it is a person's to look at.
		DeskLineStore::$before = null;
		DeskLine::later( 300 );
		$this->assertSame( 'sending', DeskLine::state( $a ) );
		$r = DeskLine::later( 700 );
		$this->assertSame( 1, $r['stuck'] );
		$this->assertSame( 'check', DeskLine::state( $a ) );
		$this->assertStringStartsWith( 'interrupted', DeskLine::note( $a ) );
		DeskLine::later();
		$this->assertSame( 'check', DeskLine::state( $a ) );
		// Send again, with the customer search failing: it is found by its number, which needs no customer.
		DeskLineBooks::$fault = static function ( $m, $path, $q ) {
			return isset( $q['search[email]'] ) ? array( 'before', DeskLineBooks::curl( 28 ) ) : null;
		};
		DeskLine::again( $a );
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertCount( 1, DeskLineBooks::$estimates );
		$this->assertCount( 1, DeskLineBooks::$clients );
	}

	public function test_a_run_that_dies_before_it_sent_anything(): void {
		$a = DeskLine::doc( 'DESK-E-0304-DEAE' );
		DeskLineBooks::$fault = static function ( $m, $path ) {
			if ( 'POST' === $m && false !== strpos( $path, '/estimates' ) ) {
				throw new RuntimeException( 'the host ended the request' );
			}
			return null;
		};
		DeskLine::run();
		$this->all_well();
		$this->swept();
		$this->assertSame( 'check', DeskLine::state( $a ) );
		DeskLine::again( $a );
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	public function test_the_sweep_keeps_the_customer_it_had_found(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SWPA' );
		$this->create_fails( 'estimates', 'before', DeskLineBooks::curl( 7 ) );
		DeskLine::run();
		$this->all_well();
		$this->dies_before_done();
		DeskLine::later();
		$this->swept();
		$this->assertStringContainsString( 'client=5000@v1', DeskLine::note( $a ) );
	}

	/* ─────────────────────────── two at once ─────────────────────────── */

	public function test_another_claim_has_it_now(): void {
		$a                    = DeskLine::doc( 'DESK-E-0304-TWNA' );
		$b                    = DeskLine::doc( 'DESK-E-0304-TWNB' );
		DeskLineStore::$fault = static function ( $op, $args ) use ( $a ) {
			return 'fb.done' === $op && $a === $args['id'] ? 'bad_state' : null;
		};
		DeskLine::run();
		$this->assertSame( 'sending', DeskLine::state( $a ), 'left as the other claim has it' );
		$this->assertDone( $b );
		foreach ( DeskLineStore::$calls as $c ) {
			$this->assertFalse( in_array( $c[0], array( 'fb.back', 'fb.check' ), true ) && $a === $c[1]['id'], 'and not moved' );
		}
		$this->assertStringContainsString( 'DESK-E-0304-TWNA is another claim\'s now', $this->logged() );
	}

	public function test_one_already_claimed_is_not_taken(): void {
		$a = DeskLine::doc( 'DESK-E-0304-CEAM' );
		DeskLineStore::$before = static function ( $op ) use ( $a ) {
			if ( 'fb.claim' === $op ) {
				DeskLineStore::$docs[ $a ]['fb_state'] = 'sending';
			}
		};
		DeskLine::run();
		$this->assertNothingWritten( 'estimates' );
	}

	public function test_the_store_does_not_record_it(): void {
		$a                    = DeskLine::doc( 'DESK-E-0304-NREC' );
		DeskLineStore::$fault = static function ( $op ) {
			return 'fb.done' === $op ? 'unreachable' : null;
		};
		$r = DeskLine::run();
		$this->assertSame( array( 'store_unreachable', 'sending' ), array( $r['why'], DeskLine::state( $a ) ) );
		DeskLineStore::$fault = null;
		DeskLine::later( 1000 );
		$this->assertSame( 'check', DeskLine::state( $a ) );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	/* ─────────────────────────── this site's own record ─────────────────────────── */

	public function test_the_store_put_back_to_an_earlier_copy_makes_nothing_again(): void {
		$a = DeskLine::doc( 'DESK-E-0304-BACK' );
		$before = array( DeskLineStore::$docs, DeskLineStore::$bodies );
		DeskLine::run();
		$this->assertDone( $a );
		DeskLineBooks::$estimates[5001]['po_number'] = 'changed by hand';
		list( DeskLineStore::$docs, DeskLineStore::$bodies ) = $before;
		$r = DeskLine::later();
		$this->assertDone( $a );
		$this->assertSame( 1, $r['found'] );
		$this->assertCount( 1, DeskLineBooks::$estimates, 'known by its id, whatever its number says by now' );
		$this->assertSame( '5001', DeskLine::row( $a )['fb_id'] );
	}

	public function test_put_back_and_deleted_there_waits_for_a_person_who_can_have_it_made_again(): void {
		$a = DeskLine::doc( 'DESK-E-0304-BACD' );
		$before = array( DeskLineStore::$docs, DeskLineStore::$bodies );
		DeskLine::run();
		DeskLineBooks::$estimates[5001]['vis_state'] = 1;
		list( DeskLineStore::$docs, DeskLineStore::$bodies ) = $before;
		DeskLine::later();
		$this->assertChecked( $a, 'tried_before' );
		$this->assertStringContainsString( '#9000', DeskLine::note( $a ) );
		$this->assertCount( 1, DeskLineBooks::$estimates );
		DeskLine::again( $a );
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertCount( 2, DeskLineBooks::$estimates );
	}

	public function test_put_back_after_a_try_nobody_heard_of(): void {
		$a = DeskLine::doc( 'DESK-E-0304-BACE' );
		$before = array( DeskLineStore::$docs, DeskLineStore::$bodies );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		list( DeskLineStore::$docs, DeskLineStore::$bodies ) = $before;
		DeskLine::later();
		$this->assertChecked( $a, 'tried_before', 'the store says it was never tried; this site knows better' );
		DeskLine::again( $a );
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	public function test_when_it_cannot_note_what_it_sends_nothing_is_sent(): void {
		$a = DeskLine::doc( 'DESK-E-0304-NBKK' );
		$GLOBALS['wpdb']->fail = 'INSERT INTO wp_zest_desk_made';
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertSame( 'no_record', DeskLine::later()['why'] );
			$this->assertBack( $a, 'no_record', 'the site\'s own trouble, never the document\'s' );
		}
		$this->assertNothingWritten( 'estimates' );
		$GLOBALS['wpdb']->fail = '';
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	public function test_when_it_cannot_read_what_it_has_sent_nothing_is_even_claimed(): void {
		$a = DeskLine::doc( 'DESK-E-0304-NBKM' );
		$GLOBALS['wpdb']->fail = 'SELECT state, bill_id';
		$r = DeskLine::run();
		$this->assertSame( array( false, 'no_record' ), array( $r['ran'], $r['why'] ) );
		$this->assertSame( array( false, 'no_record' ), array_values( array_intersect_key( ZEST_Desk_Catchup::send_one( $a ), array( 'ok' => 1, 'code' => 1 ) ) ) );
		$this->assertSame( array( array(), array(), 0 ), array( DeskLineBooks::$asked, DeskLineStore::$calls, DeskLine::row( $a )['fb_tries'] ) );
		// It goes away in the middle of a run: the one it has just claimed goes back.
		$GLOBALS['wpdb']->fail = '';
		DeskLineBooks::$fault  = static function () {
			$GLOBALS['wpdb']->fail = 'SELECT state, bill_id';
			return null;
		};
		$this->assertSame( 'no_record', DeskLine::later()['why'] );
		$this->assertBack( $a, 'no_record' );
		$this->assertNothingWritten( 'estimates' );
		$this->all_well();
		$GLOBALS['wpdb']->fail = '';
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	public function test_a_number_that_does_not_fit_the_record_is_left_out_of_it(): void {
		$long = str_repeat( 'Estimate no. ', 6 ) . '1001';
		$a    = DeskLine::doc( 'DESK-E-0304-NBKN' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::answered( 200, array( 'response' => array( 'result' => array( 'estimate' => array( 'id' => 5001, 'estimate_number' => $long, 'create_date' => '2026-03-04' ) ) ) ) ) );
		DeskLine::run();
		$this->assertDone( $a );
		$this->assertSame( array( 'made', '5001', '', '5000' ), array_values( array_intersect_key( $GLOBALS['wpdb']->made[ $a ], array_flip( array( 'state', 'bill_id', 'bill_number', 'client_id' ) ) ) ) );
		$this->assertSame( array( '5001', null ), array( DeskLine::row( $a )['fb_id'], DeskLine::row( $a )['fb_number'] ) );
	}

	public function test_nothing_is_remembered_of_what_plainly_was_not_made(): void {
		$a = DeskLine::doc( 'DESK-E-0304-FRGT' );
		foreach ( array( DeskLineBooks::curl( 7 ), DeskLineBooks::refusal() ) as $answer ) {
			$this->create_fails( 'estimates', 'before', $answer );
			DeskLine::later();
			$this->assertSame( array(), $GLOBALS['wpdb']->made );
		}
		$this->assertChecked( $a, 'refused' );
	}

	/* ─────────────────────────── the customer ─────────────────────────── */

	public function test_the_customer_is_never_made_twice(): void {
		$a = DeskLine::doc( 'DESK-E-0304-CSTA' );
		$this->create_fails( 'users/clients', 'after', DeskLineBooks::curl( 28 ) );
		$r = DeskLine::run();
		$this->assertSame( 'billing_down', $r['why'] );
		$this->assertBack( $a, 'client_unknown' );
		$this->assertNothingWritten( 'estimates' );
		$this->all_well();
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertCount( 1, DeskLineBooks::$clients, 'looked for by email again before one is made' );
	}

	/** @dataProvider unclear_customers */
	public function test_a_customer_search_that_does_not_plainly_say_no_makes_no_customer( array $answer ): void {
		$a = DeskLine::doc( 'DESK-E-0304-CSTB' );
		$this->fault( static function ( $m, $path, $q ) {
			return isset( $q['search[email]'] );
		}, 'before', $answer );
		DeskLine::run();
		$this->assertBack( $a, 'client_unknown' );
		DeskLine::later();
		DeskLine::later();
		$this->assertChecked( $a, 'client_unknown', 'the third time a person looks' );
		$this->assertNothingWritten();
	}

	public static function unclear_customers(): array {
		return array(
			'no answer in time'    => array( DeskLineBooks::curl( 28 ) ),
			'an error page'        => array( DeskLineBooks::answered( 502, '<html></html>' ) ),
			'a page in good order' => array( DeskLineBooks::answered( 200, '<html></html>' ) ),
		);
	}

	public function test_an_email_there_in_other_letters_is_the_same_customer_and_is_never_changed(): void {
		DeskLineBooks::$clients[ 7001 ] = array( 'id' => 7001, 'vis_state' => 0, 'fname' => 'A.', 'lname' => 'Morgan', 'email' => 'Alex.Morgan@Example.com' );
		$a                              = DeskLine::doc( 'DESK-E-0304-CSTC' );
		DeskLine::run();
		$this->assertDone( $a );
		$this->assertSame( '7001', DeskLine::row( $a )['fb_client_id'] );
		$this->assertSame( array(), DeskLineBooks::sent( 'users/clients' ) );
	}

	public function test_a_customer_set_aside_there_is_still_the_customer_a_deleted_one_is_not(): void {
		DeskLineBooks::$clients[ 7001 ] = array( 'id' => 7001, 'vis_state' => 2, 'fname' => 'Alex', 'lname' => 'Morgan', 'email' => 'alex.morgan@example.com' );
		$a                              = DeskLine::doc( 'DESK-E-0304-CSTD' );
		DeskLine::run();
		$this->assertSame( '7001', DeskLine::row( $a )['fb_client_id'] );
		DeskLineBooks::$clients[ 7001 ]['vis_state'] = 1;
		$b                                           = DeskLine::doc( 'DESK-E-0304-CSTE' );
		DeskLine::later();
		$this->assertDone( $b );
		$this->assertNotSame( '7001', DeskLine::row( $b )['fb_client_id'] );
	}

	public function test_the_customer_found_belongs_to_that_text_only(): void {
		$a = DeskLine::doc( 'DESK-E-0304-CSTF' );
		$this->create_fails( 'estimates', 'before', DeskLineBooks::curl( 7 ) );
		DeskLine::run();
		$this->assertStringContainsString( 'client=5000@v1', DeskLine::note( $a ) );
		// Edited on the desk since: another customer.
		$this->all_well();
		DeskLineStore::$docs[ $a ]['version'] = 2;
		$t                                    = DeskLineGate::unseal( DeskLineStore::$bodies[ $a ] );
		$t['customer']                        = array( 'name' => 'Casey Robin', 'email' => 'casey.robin@example.com' ) + $t['customer'];
		DeskLineStore::$bodies[ $a ]          = DeskLineGate::seal( $t );
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertSame( 'casey.robin@example.com', DeskLineBooks::$clients[ (int) DeskLine::row( $a )['fb_client_id'] ]['email'] );
	}

	/* ─────────────────────────── a person beside the line ─────────────────────────── */

	public function test_what_a_person_entered_by_hand_is_left_alone(): void {
		$a = DeskLine::doc( 'DESK-E-0304-HAND' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		DeskLineStore::$docs[ $a ] = array_merge( DeskLineStore::$docs[ $a ], array( 'fb_state' => 'done', 'fb_id' => 'manual', 'fb_number' => '9000' ) );
		$this->all_well();
		DeskLineBooks::$asked = array();
		DeskLine::later();
		$this->assertNothingWritten();
	}

	public function test_send_now_and_the_job_share_one_lock(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNDN' );
		$GLOBALS['zdz_test_options']['zest_desk_catchup_lock'] = time() . ':the job';
		$r = ZEST_Desk_Catchup::send_one( $a );
		$this->assertSame( array( false, 'busy' ), array( $r['ok'], $r['code'] ) );
		$this->assertNothingWritten();
	}

	public function test_send_now_does_not_send_what_is_not_waiting(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNDP' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		$r = ZEST_Desk_Catchup::send_one( $a );
		$this->assertFalse( $r['ok'] );
		$this->assertChecked( $a, 'unknown' );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}
}
