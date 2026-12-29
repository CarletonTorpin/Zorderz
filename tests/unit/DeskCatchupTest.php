<?php
/**
 * The Document desk's line to the billing system (ZEST_Desk_Catchup): what goes, in which order, and what it takes for
 * anything to go at all. The guards against sending anything twice have their own file (DeskCatchupNeverTwiceTest).
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupTest extends DeskCatchupCase {

	/* ─────────────────────────── off, or not set up ─────────────────────────── */

	public function test_switched_off_asks_nobody_anything(): void {
		$GLOBALS['zdz_test_options']['zest_desk_catchup'] = 'off';
		$d = DeskLine::doc( 'DESK-E-0304-R4HW' );
		$r = DeskLine::run();
		$this->assertSame( array( false, 'off' ), array( $r['ran'], $r['why'] ) );
		$this->assertSame( array( array(), array() ), array( DeskLineBooks::$asked, DeskLineStore::$calls ) );
		$this->assertSame( 'waiting', DeskLine::state( $d ) );
	}

	public function test_it_is_off_until_somebody_turns_it_on(): void {
		unset( $GLOBALS['zdz_test_options']['zest_desk_catchup'] );
		$this->assertFalse( ZEST_Desk_Catchup::on() );
		$this->assertSame( 'off', DeskLine::run()['why'] );
	}

	public function test_without_a_gateway_nothing_is_asked(): void {
		DeskLineGate::$configured = false;
		DeskLine::doc( 'DESK-E-0304-K7QN' );
		$this->assertSame( 'not_configured', DeskLine::run()['why'] );
		$this->assertSame( array(), DeskLineBooks::$asked );
	}

	public function test_a_copy_of_the_site_sends_nothing(): void {
		ZEST_Desk_Catchup::$copy = true;
		$d = DeskLine::doc( 'DESK-E-0304-K7QN' );
		$this->assertSame( 'site_copy', DeskLine::run()['why'] );
		$this->assertSame( 'site_copy', ZEST_Desk_Catchup::send_one( $d )['code'] );
		$this->assertSame( array( array(), array() ), array( DeskLineBooks::$asked, DeskLineStore::$calls ) );
	}

	public function test_no_billing_system_connected(): void {
		ZEST_Desk_Catchup::$factory = static function () {
			return null;
		};
		$d = DeskLine::doc( 'DESK-E-0304-K7QN' );
		$this->assertFalse( ZEST_Desk_Catchup::available() );
		$this->assertSame( '', ZEST_Desk_Catchup::billing_label() );
		$this->assertSame( 'missing', ZEST_Desk_Catchup::sign_in()['state'] );
		$this->assertSame( 'no_billing', DeskLine::run()['why'] );
		$this->assertSame( 'no_billing', ZEST_Desk_Catchup::send_one( $d )['code'] );
		$this->assertSame( 0, DeskLine::row( $d )['fb_tries'] );
	}

	public function test_a_billing_system_that_cannot_be_set_up_is_none(): void {
		ZEST_Desk_Catchup::$factory = static function () {
			throw new RuntimeException( 'a secret in the message' );
		};
		$this->assertFalse( ZEST_Desk_Catchup::available() );
		$this->assertSame( array( '', 'no_billing' ), array( ZEST_Desk_Catchup::billing_label(), DeskLine::run()['why'] ) );
		$this->assertStringNotContainsString( 'secret', $this->logged() );
		$this->assertSame( array(), DeskLineBooks::$asked );
	}

	/** @dataProvider sign_ins */
	public function test_a_sign_in_in_doubt_sends_nothing( $state, string $why ): void {
		ZEST_Desk_Catchup::$sign_in_probe = static function () use ( $state ) {
			return array( 'state' => $state );
		};
		$d = DeskLine::doc( 'DESK-E-0304-K7QN' );
		$r = DeskLine::run();
		$this->assertSame( array( false, $why ), array( $r['ran'], $r['why'] ) );
		$one = ZEST_Desk_Catchup::send_one( $d );
		$this->assertSame( array( false, $why ), array( $one['ok'], $one['code'] ) );
		$this->assertNotSame( '', $one['note'] );
		$this->assertSame( array( array(), array() ), array( DeskLineBooks::$asked, DeskLineStore::$calls ), 'checked before anything is asked or claimed' );
	}

	public static function sign_ins(): array {
		return array( array( 'due', 'sign_in_due' ), array( 'reconnect', 'sign_in_reconnect' ), array( 'missing', 'sign_in_missing' ), array( 'anything else', 'sign_in_missing' ), array( null, 'sign_in_missing' ) );
	}

	/* ─────────────────────────── an estimate ─────────────────────────── */

	public function test_an_estimate_is_made_as_the_desk_has_it(): void {
		$d = DeskLine::doc( 'DESK-E-0304-R4HW' );
		$r = DeskLine::run();
		$this->assertSame( array( 1, '' ), array( $r['done'], $r['why'] ) );
		$this->assertDone( $d );
		$made = DeskLineBooks::created( 'estimates' );
		$this->assertCount( 1, $made );
		$e = $made[0]['data']['estimate'];
		$this->assertSame( 'DESK-E-0304-R4HW', $e['po_number'], 'its temporary number is in the reference field when it is made' );
		$this->assertSame( array( 'type' => 0, 'name' => 'Widgets', 'description' => 'Two widgets, blue', 'qty' => '2', 'unit_cost' => array( 'amount' => '125.00', 'code' => 'USD' ) ), $e['lines'][0] );
		$this->assertSame( array( '2026-03-04', 'Due upon completion', "Ring the side bell\nEarlier number: DESK-E-0304-R4HW (SB)" ), array( $e['create_date'], $e['terms'], $e['notes'] ) );
		$client = array_values( DeskLineBooks::$clients )[0];
		$this->assertSame( array( 'Alex', 'Morgan', 'alex.morgan@example.com', $e['customerid'] ), array( $client['fname'], $client['lname'], $client['email'], $client['id'] ) );
		$this->assertSame( array( '5001', '9000', '5000' ), array( DeskLine::row( $d )['fb_id'], DeskLine::row( $d )['fb_number'], DeskLine::row( $d )['fb_client_id'] ), 'the store learns the id, the number and the customer' );
	}

	/** The desk's page shows a price as it was typed, and so it goes, whatever Estimates does with its prices. */
	public function test_a_price_of_the_desk_is_never_rounded(): void {
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'rounding' => array( 'price' => array( 'increment' => 50, 'mode' => 'ceil' ) ) );
		ZDZ_Doc_Conventions::flush();
		DeskLine::doc( 'DESK-E-0304-R4HW', array( 'lines' => array( array( 'name' => 'Widgets', 'description' => '', 'qty' => '1.5', 'rate_cents' => 12630 ) ), 'row' => array( 'total_cents' => 18945 ) ) );
		DeskLine::run();
		$line = DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['lines'][0];
		$this->assertSame( array( '1.5', '126.30' ), array( $line['qty'], $line['unit_cost']['amount'] ) );
	}

	public function test_a_total_that_the_billing_system_works_out_otherwise_is_told(): void {
		$told = static function (): array {
			return array_values( array_filter( ZEST_Desk_Catchup::admin_notes(), static function ( $n ) { return 'total_differs' === $n['code']; } ) );
		};
		DeskLine::doc( 'DESK-E-0304-K7QP' );
		DeskLine::run();
		$this->assertSame( array(), $told(), 'the same on both sides: nothing to tell' );
		$d                    = DeskLine::doc( 'DESK-E-0304-R4HW' );
		$total                = (int) DeskLine::row( $d )['total_cents'];
		DeskLineBooks::$fault = static function ( $method, $path, $query, $data ) use ( $total ) {
			return 'POST' === $method && false !== strpos( $path, 'estimates' ) ? array( 'after', DeskLineBooks::answered( 200, array( 'response' => array( 'result' => array( 'estimate' => array( 'id' => '5077', 'estimateid' => '5077', 'estimate_number' => '9077', 'amount' => array( 'amount' => number_format( $total / 100 + 20, 2, '.', '' ), 'code' => 'USD' ) ) + $data['estimate'] ) ) ) ) ) : null;
		};
		DeskLine::run();
		DeskLineBooks::$fault = null;
		$this->assertDone( $d );
		$this->assertCount( 1, $told() );
		foreach ( array( '#9077', number_format( $total / 100 + 20, 2 ), number_format( $total / 100, 2 ), 'DESK-E-0304-R4HW' ) as $word ) {
			$this->assertStringContainsString( $word, $told()[0]['message'] );
		}
		$this->assertStringNotContainsString( 'Morgan', $told()[0]['message'], 'numbers, never a customer' );
	}

	public function test_the_same_customer_again_is_found_not_made_again(): void {
		DeskLine::doc( 'DESK-E-0304-R4HW' );
		DeskLine::doc( 'DESK-E-0304-K7QP' );
		DeskLine::run();
		$this->assertCount( 1, DeskLineBooks::$clients );
		$this->assertCount( 2, DeskLineBooks::$estimates );
	}

	public function test_an_invoice_is_a_draft_and_nobody_is_ever_emailed(): void {
		$sent  = DeskLine::invoice( 'DESK-I-0304-AB2C' );
		$never = DeskLine::doc( 'DESK-I-0304-AB2D', array( 'customer' => array( 'email' => 'casey.robin@example.com' ) ) );
		$p     = DeskLine::pay( $sent, 25000, 'cash' );
		DeskLine::run();
		$this->assertDone( $sent );
		$this->assertDone( $never );
		$this->assertDone( $p );
		foreach ( DeskLineBooks::created( 'invoices' ) as $q ) {
			$this->assertArrayNotHasKey( 'status', $q['data']['invoice'] );
			$this->assertMatchesRegularExpression( '/\ADESK-I-/', $q['data']['invoice']['po_number'] );
		}
		$all = (string) json_encode( array_column( DeskLineBooks::$asked, 'data' ) );
		foreach ( array( 'action_email', 'email_recipients', '"send_client_notification":true' ) as $word ) {
			$this->assertStringNotContainsString( $word, $all );
		}
	}

	public function test_the_oldest_goes_first(): void {
		$b = DeskLine::doc( 'DESK-E-0304-NEW2', array( 'row' => array( 'created_at' => '2026-03-03T10:00:00Z' ) ) );
		$a = DeskLine::doc( 'DESK-E-0304-MD22', array( 'row' => array( 'created_at' => '2026-03-02T10:00:00Z' ) ) );
		DeskLine::run();
		$this->assertSame( array( 'DESK-E-0304-MD22', 'DESK-E-0304-NEW2' ), array_map( static function ( $q ) {
			return $q['data']['estimate']['po_number'];
		}, DeskLineBooks::created( 'estimates' ) ) );
		$this->assertDone( $a );
		$this->assertDone( $b );
	}

	/* ─────────────────────────── an outage, a refusal ─────────────────────────── */

	public function test_never_reached_goes_back_on_the_line_and_the_run_stops(): void {
		$a = DeskLine::doc( 'DESK-E-0304-NS7A' );
		$b = DeskLine::doc( 'DESK-E-0304-NS7B' );
		$this->create_fails( 'estimates', 'before', DeskLineBooks::curl( 7 ) );
		$r = DeskLine::run();
		$this->assertSame( array( 'billing_down', 1 ), array( $r['why'], $r['back'] ) );
		$this->assertBack( $a, 'not_sent' );
		$this->assertStringContainsString( 'client=5000@v1', DeskLine::note( $a ), 'the customer it found is kept for the next try' );
		$this->assertSame( array( 'waiting', 0 ), array( DeskLine::state( $b ), DeskLine::row( $b )['fb_tries'] ) );
		$this->all_well();
		DeskLine::later();
		$this->assertDone( $a );
		$this->assertDone( $b );
		$this->assertCount( 2, DeskLineBooks::$estimates );
		$this->assertCount( 1, DeskLineBooks::$clients );
	}

	public function test_too_many_requests_goes_back_too(): void {
		$a = DeskLine::doc( 'DESK-E-0304-R429' );
		$this->create_fails( 'estimates', 'before', DeskLineBooks::answered( 429, array( 'response' => array( 'errors' => array( array( 'message' => 'Too many requests' ) ) ) ) ) );
		$this->assertSame( 'billing_down', DeskLine::run()['why'] );
		$this->assertBack( $a, 'not_sent' );
	}

	public function test_a_refusal_waits_for_a_person_and_the_line_goes_on(): void {
		$a = DeskLine::doc( 'DESK-E-0304-R422' );
		$b = DeskLine::doc( 'DESK-E-0304-R42B' );
		$this->fault( static function ( $m, $path, $q, $data ) {
			return 'POST' === $m && 'DESK-E-0304-R422' === ( $data['estimate']['po_number'] ?? '' );
		}, 'before', DeskLineBooks::refusal( 422, 1004, 'email', 'Alex Morgan alex.morgan@example.com is not valid' ) );
		DeskLine::run();
		$this->assertChecked( $a, 'refused' );
		$this->assertDone( $b );
		$note = DeskLine::note( $a );
		$this->assertStringContainsString( 'HTTP 422, errno 1004, field email', $note );
		foreach ( array( 'alex.morgan', 'Morgan', 'not valid' ) as $word ) {
			$this->assertStringNotContainsStringIgnoringCase( $word, $note, 'codes only: its sentence can echo a customer\'s value' );
		}
	}

	public function test_an_outage_takes_nothing_off_the_line(): void {
		$a                    = DeskLine::doc( 'DESK-E-0304-DWNX' );
		DeskLineBooks::$fault = static function () {
			return array( 'before', DeskLineBooks::answered( 503, '<html>Maintenance</html>' ) );
		};
		$r = DeskLine::run();
		$this->assertSame( 'billing_down', $r['why'] );
		$this->assertSame( array( 'waiting', 0 ), array( DeskLine::state( $a ), DeskLine::row( $a )['fb_tries'] ) );
		$this->assertSame( array(), DeskLineStore::calls( 'fb.claim' ) );
		$this->assertCount( 1, DeskLineBooks::$asked, 'one short read' );
		$this->assertSame( array( 'GET', true ), array( DeskLineBooks::$asked[0]['method'], DeskLineBooks::$asked[0]['wait'] <= 8 ) );
	}

	public function test_a_store_that_does_not_answer_stops_the_run(): void {
		DeskLine::doc( 'DESK-E-0304-STDN' );
		DeskLineStore::$down = true;
		$this->assertSame( 'store_unreachable', DeskLine::run()['why'] );
		$this->assertNothingWritten();
	}

	/* ─────────────────────────── the same refusal again and again ─────────────────────────── */

	public function test_the_second_refusal_alike_stops_the_run_and_the_third_run_so_turns_the_line_off(): void {
		$ids = array();
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H' ) as $x ) {
			$ids[] = DeskLine::doc( 'DESK-E-0304-SME' . $x );
		}
		$this->create_fails( 'estimates', 'before', DeskLineBooks::refusal( 422, 9001, 'account' ) );
		$r = DeskLine::run();
		$this->assertSame( array( 'billing_refusing', false ), array( $r['why'], $r['paused'] ) );
		$this->assertChecked( $ids[0], 'refused', 'the first: perhaps only this one' );
		$this->assertBack( $ids[1], 'billing_refusing', 'the second, refused alike: not the document\'s fault' );
		$this->assertSame( 0, DeskLine::row( $ids[2] )['fb_tries'] );
		DeskLine::later();
		$r = DeskLine::later();
		$this->assertTrue( $r['paused'] );
		$this->assertFalse( ZEST_Desk_Catchup::on() );
		$this->assertCount( 1, DeskLine::notes( 'catchup_paused' ) );
		$this->assertSame( 'off', DeskLine::later()['why'] );
	}

	public function test_two_different_refusals_do_not_stop_it(): void {
		$a = DeskLine::doc( 'DESK-E-0304-DFFA' );
		$b = DeskLine::doc( 'DESK-E-0304-DFFB' );
		$c = DeskLine::doc( 'DESK-E-0304-DFFC' );
		$n = 0;
		DeskLineBooks::$fault = static function ( $m, $path ) use ( &$n ) {
			return 'POST' === $m && false !== strpos( $path, '/estimates' ) && ++$n <= 2 ? array( 'before', DeskLineBooks::refusal( 422, 1000 + $n ) ) : null;
		};
		$this->assertSame( '', DeskLine::run()['why'] );
		$this->assertChecked( $a, 'refused' );
		$this->assertChecked( $b, 'refused' );
		$this->assertDone( $c );
	}

	public function test_a_create_that_went_through_in_between_starts_the_count_again(): void {
		$ids = array( DeskLine::doc( 'DESK-E-0304-BTWA' ), DeskLine::doc( 'DESK-E-0304-BTWB' ), DeskLine::doc( 'DESK-E-0304-BTWC' ) );
		$this->fault( static function ( $m, $path, $q, $data ) {
			return 'POST' === $m && isset( $data['estimate'] ) && 'DESK-E-0304-BTWB' !== $data['estimate']['po_number'];
		}, 'before', DeskLineBooks::refusal() );
		$this->assertSame( '', DeskLine::run()['why'] );
		$this->assertChecked( $ids[0], 'refused' );
		$this->assertDone( $ids[1] );
		$this->assertChecked( $ids[2], 'refused' );
	}

	public function test_a_run_that_was_not_stopped_so_starts_the_streak_again(): void {
		$GLOBALS['zdz_test_options']['zest_desk_write_streak'] = 2;
		DeskLine::run();
		$this->assertSame( 0, DeskLine::option( 'zest_desk_write_streak' ) );
		$GLOBALS['zdz_test_options']['zest_desk_write_streak'] = 2;
		$this->fault( static function () {
			return true;
		}, 'before', DeskLineBooks::curl( 7 ) );
		DeskLine::later();
		$this->assertSame( 2, DeskLine::option( 'zest_desk_write_streak' ), 'an outage says nothing either way' );
		ZEST_Desk_Catchup::set( true );
		$this->assertSame( 0, DeskLine::option( 'zest_desk_write_streak' ), 'turned on by a person: from the start' );
	}

	/* ─────────────────────────── one at a time, inside its time ─────────────────────────── */

	public function test_another_run_holds_the_line(): void {
		$a = DeskLine::doc( 'DESK-E-0304-QCKX' );
		$GLOBALS['zdz_test_options']['zest_desk_catchup_lock'] = time() . ':another';
		$this->assertSame( 'busy', DeskLine::run()['why'] );
		$this->assertSame( time() . ':another', DeskLine::option( 'zest_desk_catchup_lock' ), 'its lock is left alone' );
		$this->assertSame( array(), DeskLineBooks::$asked );
		$GLOBALS['zdz_test_options']['zest_desk_catchup_lock'] = ( time() - 400 ) . ':dead';
		DeskLine::run();
		$this->assertDone( $a, 'a lock older than three minutes was left by a run that died' );
		$this->assertNull( DeskLine::option( 'zest_desk_catchup_lock' ) );
	}

	public function test_a_run_gives_back_only_its_own_lock(): void {
		DeskLine::doc( 'DESK-E-0304-CQAN' );
		DeskLineBooks::$fault = static function ( $m ) {
			$GLOBALS['zdz_test_options']['zest_desk_catchup_lock'] = '1:another';
			return null;
		};
		DeskLine::run();
		$this->assertSame( '1:another', DeskLine::option( 'zest_desk_catchup_lock' ) );
	}

	public function test_it_stops_taking_new_ones_in_time_and_finishes_the_one_it_has(): void {
		$ids = array();
		foreach ( array( 2, 3, 4, 5, 6, 7, 8 ) as $x ) {
			$ids[] = DeskLine::doc( 'DESK-E-0304-BUD' . $x );
		}
		DeskLineBooks::$slow = 2.0;
		$r                   = DeskLine::run();
		$this->assertSame( 'budget', $r['why'] );
		$this->assertGreaterThanOrEqual( 1, $r['done'] );
		$this->assertLessThan( 7, $r['done'] );
		$this->assertNotContains( 'sending', array_map( array( 'DeskLine', 'state' ), $ids ) );
		$this->assertLessThanOrEqual( 45.01, DeskLine::$now - 1000.0 );
	}

	public function test_slow_answers_never_carry_it_past_its_end(): void {
		$ids = array();
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F' ) as $x ) {
			$ids[] = DeskLine::invoice( 'DESK-I-0304-' . $x . 'TTT', array( 'row' => array( 'fb_tries' => 1, 'fb_checked' => 1 ) ) );
		}
		DeskLineStore::$lag   = 0.3;
		DeskLineBooks::$slow  = 0.4;
		DeskLineBooks::$fault = static function () {
			if ( DeskLine::$now - 1000.0 >= 19.0 ) {
				DeskLineBooks::$slow = 9.9;
			}
			return null;
		};
		DeskLine::run();
		$this->assertLessThanOrEqual( 45.01, DeskLine::$now - 1000.0 );
		$this->assertLessThanOrEqual( 10, max( array_column( DeskLineBooks::$asked, 'wait' ) ) );
		$this->assertLessThanOrEqual( 5, max( DeskLine::$waits['store'] ) );
		foreach ( DeskLineBooks::$asked as $q ) {
			$this->assertLessThanOrEqual( 1045.01 - $q['at'] - 8.0, $q['wait'], 'every wait ends before the run does, less a store call and the margin' );
		}
		$this->assertSame( array(), array_intersect( array( 'sending', 'check' ), array_map( array( 'DeskLine', 'state' ), $ids ) ), 'nothing is left half done for want of time' );
	}

	public function test_the_run_counts_from_the_start_of_the_request_it_is_in(): void {
		$a = DeskLine::doc( 'DESK-E-0304-REQA' );
		ZEST_Desk_Catchup::$request_start = 970.0;   // other jobs ran first, for thirty seconds
		$this->assertSame( 'budget', DeskLine::run()['why'] );
		$this->assertSame( 0, DeskLine::row( $a )['fb_tries'] );
		$this->assertSame( array(), DeskLineBooks::$asked, 'too little time to claim anything: not even a question' );
		$this->assertSame( array(), DeskLineStore::calls( 'fb.stuck' ) );
	}

	public function test_too_little_time_left_after_the_first_question_claims_nothing(): void {
		$a                    = DeskLine::doc( 'DESK-E-0304-CQAM' );
		DeskLineBooks::$fault = static function ( $m, $path, $q ) {
			DeskLine::$now += isset( $q['search[email]'] ) ? 0 : 21.0;
			return null;
		};
		$this->assertSame( 'budget', DeskLine::run()['why'] );
		$this->assertSame( array( 'waiting', 0 ), array( DeskLine::state( $a ), DeskLine::row( $a )['fb_tries'] ) );
	}

	public function test_a_create_starts_only_with_its_whole_wait_left(): void {
		$a                    = DeskLine::doc( 'DESK-E-0304-TQAQ' );
		DeskLineBooks::$fault = static function ( $m, $path, $q ) {
			DeskLine::$now += isset( $q['search[email]'] ) ? 31.0 : 0;
			return null;
		};
		DeskLine::run();
		$this->assertBack( $a, 'out_of_time' );
		$this->assertNothingWritten( 'estimates' );
	}

	public function test_the_store_is_not_asked_for_more_of_the_line_late_in_a_run(): void {
		DeskLine::doc( 'DESK-E-0304-QGAT' );
		$late                 = '';
		DeskLineBooks::$fault = static function ( $m, $path ) use ( &$late ) {
			if ( 'POST' === $m && '' === $late && false !== strpos( $path, '/estimates' ) ) {
				DeskLine::$now = 1025.0;
				$late          = DeskLine::doc( 'DESK-E-0304-QGAU' );
			}
			return null;
		};
		$this->assertSame( 'budget', DeskLine::run()['why'] );
		$this->assertCount( 1, DeskLineStore::calls( 'fb.queue' ) );
		$this->assertSame( 'waiting', DeskLine::state( $late ) );
	}

	public function test_after_a_late_write_only_the_calls_that_still_fit_are_made(): void {
		$i                    = DeskLine::invoice( 'DESK-I-0304-RRRR' );
		DeskLineStore::$lag   = 4.9;
		DeskLineBooks::$fault = static function ( $m, $path, $q ) {
			if ( isset( $q['search[email]'] ) ) {
				DeskLine::$now = 1027.0;
			} elseif ( 'POST' === $m && false !== strpos( $path, '/invoices' ) ) {
				DeskLine::$now += 9.9;
			}
			return null;
		};
		DeskLine::run();
		$this->assertDone( $i );
		$this->assertLessThanOrEqual( 1045.01, DeskLine::$now );
	}

	public function test_switched_off_during_a_run_takes_no_more(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SWAA' );
		$b = DeskLine::doc( 'DESK-E-0304-SWAB' );
		DeskLineBooks::$fault = static function ( $m, $path ) {
			if ( 'POST' === $m && false !== strpos( $path, '/estimates' ) ) {
				$GLOBALS['zdz_test_options']['zest_desk_catchup'] = 'off';
			}
			return null;
		};
		$this->assertSame( 'off', DeskLine::run()['why'] );
		$this->assertDone( $a );
		$this->assertSame( 'waiting', DeskLine::state( $b ) );
	}

	/* ─────────────────────────── what the line shows, and what it is ─────────────────────────── */

	public function test_a_text_this_site_cannot_unlock_stops_the_run_and_the_third_time_waits_for_a_person(): void {
		$a = DeskLine::doc( 'DESK-E-0304-KEYX', array( 'sealed' => 's1:not-one-of-ours' ) );
		$b = DeskLine::doc( 'DESK-E-0304-KEYY' );
		$this->assertSame( 'unseal_failed', DeskLine::run()['why'] );
		$this->assertBack( $a, 'cannot_unlock' );
		$this->assertSame( 'waiting', DeskLine::state( $b ) );
		$this->assertNothingWritten();
		DeskLine::later();
		DeskLine::later();
		$this->assertChecked( $a, 'cannot_unlock' );
	}

	public function test_what_is_not_a_desk_document_never_goes(): void {
		$a = DeskLine::doc( 'DESK-E-0304-QDD3', array( 'row' => array( 'number' => 'A-1001' ) ) );
		$c = DeskLine::doc( 'DESK-I-0304-MXMX', array( 'row' => array( 'kind' => 'estimate' ) ) );
		$b = DeskLine::doc( 'DESK-E-0304-QDD2' );
		DeskLine::run();
		$this->assertChecked( $a, 'not_a_desk_document' );
		$this->assertChecked( $c, 'not_a_desk_document', 'an estimate with an invoice\'s number' );
		$this->assertDone( $b );
		$this->assertCount( 1, DeskLineBooks::$estimates + DeskLineBooks::$invoices );
	}

	public function test_what_goes_is_the_text_the_claim_answered(): void {
		$a = DeskLine::doc( 'DESK-E-0304-VER2' );
		DeskLineStore::$shown_body[ $a ] = DeskLineGate::seal( array( 'kind' => 'estimate', 'number' => 'DESK-E-0304-VER2', 'customer' => array( 'name' => 'Alex Morgan', 'email' => 'alex.morgan@example.com' ), 'lines' => array( array( 'name' => 'An older line', 'qty' => '1', 'rate_cents' => 100 ) ), 'for' => array( 'uid' => 7 ) ) );
		DeskLine::run();
		$this->assertSame( 'Widgets', DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['lines'][0]['name'] );
	}

	public function test_a_document_whose_text_the_store_lost_is_passed_over(): void {
		$a                       = DeskLine::doc( 'DESK-E-0304-NBDY' );
		$b                       = DeskLine::doc( 'DESK-E-0304-WBDY' );
		DeskLineStore::$no_body = array( $a );
		$r                       = DeskLine::run();
		$this->assertSame( 0, DeskLine::row( $a )['fb_tries'] );
		$this->assertDone( $b );
		$this->assertSame( 'missing_body', $r['why'] );
		$this->assertStringContainsString( '1 document(s) skipped', $this->logged() );
	}

	public function test_every_change_carries_the_claims_own_number(): void {
		DeskLine::doc( 'DESK-E-0304-TRYA' );
		$i = DeskLine::invoice( 'DESK-I-0304-TRYB' );
		DeskLine::pay( $i, 100000, 'cash' );
		DeskLine::doc( 'DESK-E-0304-TRYC', array( 'customer' => array( 'email' => 'riley.devin@example.com' ), 'body' => array( 'for' => array( 'uid' => 99 ) ) ) );
		DeskLine::run();
		$n = 0;
		foreach ( DeskLineStore::$calls as $c ) {
			if ( in_array( $c[0], array( 'fb.done', 'fb.back', 'fb.check' ), true ) ) {
				$this->assertGreaterThan( 0, (int) ( $c[1]['tries'] ?? 0 ), $c[0] );
				$n++;
			}
		}
		$this->assertGreaterThanOrEqual( 4, $n );
	}

	/* ─────────────────────────── nobody to credit, nobody to find ─────────────────────────── */

	public function test_without_a_salesperson_it_waits_in_check_by_hand_and_takes_no_place_on_the_line(): void {
		DeskLine::writes_codes();
		$none = array();
		foreach ( array( 'A', 'B', 'C', 'D', 'E', 'F' ) as $x ) {
			$none[] = DeskLine::doc( 'DESK-E-0304-NSP' . $x, array( 'body' => array( 'for' => array( 'uid' => 99 ) ) ) );
		}
		$ok = DeskLine::doc( 'DESK-E-0304-NSPQ' );
		$r  = DeskLine::run();
		$this->assertDone( $ok );
		$this->assertSame( 6, $r['no_salesperson'] );
		foreach ( $none as $id ) {
			$this->assertChecked( $id, 'no_salesperson' );
		}
		$this->assertCount( 1, DeskLineBooks::$estimates );
		// An administrator chooses one and presses Send again: whatever a person sends again is looked up first.
		$GLOBALS['zdz_test_options']['zest_desk_for_override'] = array( $none[0] => 8 );
		DeskLine::again( $none[0] );
		DeskLineBooks::$asked = array();
		DeskLine::later();
		$this->assertDone( $none[0] );
		$paths = array_map( static function ( $q ) {
			return $q['method'] . ' ' . $q['path'] . ( isset( $q['query']['search[po_number]'] ) ? ' by number' : '' );
		}, DeskLineBooks::$asked );
		$this->assertLessThan( array_search( 'POST /estimates/estimates', $paths, true ), array_search( 'GET /estimates/estimates by number', $paths, true ) );
		$this->assertCount( 2, DeskLineBooks::$estimates );
		$this->assertStringContainsString( '(RD)', (string) json_encode( DeskLineBooks::created( 'estimates' )[0]['data'] ), 'in the name of the person chosen' );
	}

	public function test_a_list_of_salespeople_that_cannot_be_read_is_nobodys_fault(): void {
		$a                    = DeskLine::doc( 'DESK-E-0304-NPPE' );
		DeskLinePeople::$list = false;
		for ( $i = 0; $i < 5; $i++ ) {
			$r = DeskLine::later();
			$this->assertSame( 'no_people', $r['why'] );
		}
		$this->assertSame( array( 'waiting', 0 ), array( DeskLine::state( $a ), DeskLine::row( $a )['fb_tries'] ) );
		DeskLinePeople::$list = null;
		DeskLine::later();
		$this->assertDone( $a );
	}

	public function test_without_an_email_it_is_left_where_it_is(): void {
		$a = DeskLine::doc( 'DESK-E-0304-NMAY', array( 'customer' => array( 'email' => '' ) ) );
		$b = DeskLine::doc( 'DESK-E-0304-HMAY' );
		$r = DeskLine::run();
		$this->assertSame( array( 'waiting', 0, 1 ), array( DeskLine::state( $a ), DeskLine::row( $a )['fb_tries'], $r['no_email'] ) );
		$this->assertDone( $b );
		$one = ZEST_Desk_Catchup::send_one( $a );
		$this->assertSame( array( false, 'no_email' ), array( $one['ok'], $one['code'] ) );
		$this->assertSame( 0, DeskLine::row( $a )['fb_tries'], 'never claimed, so its email can still be typed' );
	}

	public function test_documents_without_an_email_hold_nobody_else_up(): void {
		$ids = array();
		foreach ( range( 0, 19 ) as $i ) {
			$ids[] = DeskLine::doc( 'DESK-E-0304-' . substr( 'ABCDEFGHJKMNPQRSTUVW', $i, 1 ) . 'NM2', array( 'customer' => array( 'email' => '' ) ) );
		}
		$this->assertSame( 'no_email', DeskLine::run()['why'], 'nothing else is there' );
		DeskLine::later();
		$this->assertCount( 1, DeskLine::notes( 'no_email' ), 'said once' );
		$behind = array();
		foreach ( range( 0, 6 ) as $i ) {
			$behind[] = DeskLine::doc( 'DESK-E-0304-' . substr( 'ABCDEFGH', $i, 1 ) . 'BHD' );
		}
		$last = DeskLine::doc( 'DESK-E-0304-NMAZ', array( 'customer' => array( 'email' => '' ) ) );
		DeskLine::later();
		foreach ( $behind as $id ) {
			$this->assertDone( $id );
		}
		$this->assertSame( array( 'waiting', 0 ), array( DeskLine::state( $last ), DeskLine::row( $last )['fb_tries'] ) );
		foreach ( array( 0, 1 ) as $i ) {   // their emails are typed
			DeskLineStore::$bodies[ $ids[ $i ] ] = DeskLineStore::$bodies[ $behind[ $i ] ];
		}
		DeskLine::later();
		$this->assertDone( $ids[0] );
		$this->assertSame( array(), DeskLine::notes( 'no_email' ), 'and the note goes when the front of the line moves again' );
	}

	/* ─────────────────────────── the schedule, the log, the last run ─────────────────────────── */

	public function test_the_job_is_on_the_schedule_exactly_while_the_line_is_on(): void {
		ZEST_Desk_Catchup::set( false );
		$this->assertFalse( wp_next_scheduled( ZEST_Desk_Catchup::HOOK ) );
		ZEST_Desk_Catchup::set( true );
		$this->assertNotFalse( wp_next_scheduled( ZEST_Desk_Catchup::HOOK ) );
		$this->assertSame( 'zest_desk_5min', $GLOBALS['zdz_test_cron'][ ZEST_Desk_Catchup::HOOK ][0]['every'] );
		$this->assertSame( 300, ZEST_Desk_Catchup::register_schedule( array() )['zest_desk_5min']['interval'] );
		ZEST_Desk_Catchup::set( false );
		$this->assertFalse( wp_next_scheduled( ZEST_Desk_Catchup::HOOK ) );
	}

	public function test_log_lines_and_the_last_run_name_nobody(): void {
		DeskLine::doc( 'DESK-E-0304-G7G2' );
		$i = DeskLine::invoice( 'DESK-I-0304-G7G3' );
		DeskLine::pay( $i, 25000, 'check', array(), '1234' );
		DeskLine::doc( 'DESK-E-0304-G7G4', array( 'body' => array( 'for' => array( 'uid' => 99 ) ) ) );
		DeskLine::run();
		$log  = $this->logged();
		$last = (string) json_encode( ZEST_Desk_Catchup::last() );
		$this->assertStringContainsString( 'done 3', $log );
		foreach ( array( 'Morgan', 'example.com', '555-0100', 'Example Way', 'Sam', '1234' ) as $word ) {
			$this->assertStringNotContainsStringIgnoringCase( $word, $log );
			$this->assertStringNotContainsStringIgnoringCase( $word, $last );
		}
		$this->assertSame( 3, ZEST_Desk_Catchup::last()['done'] );
	}

	public function test_a_note_keeps_no_address_and_no_phone_number_but_whole_marks(): void {
		$n = $this->call( 'note', 'twin found: alex.morgan@example.com, 555-010-0199. client=5555550101@v2 twin=5555550100' );
		$this->assertSame( 'twin found: [email], [number]. client=5555550101@v2 twin=5555550100', $n );
		foreach ( array( '+44 20 7946 0000', '020 7946 0000', '(02) 5550 0123', '(555) 010-0199', '5550100199' ) as $phone ) {
			$this->assertSame( 'call [number].', $this->call( 'note', 'call ' . $phone . '.' ), $phone );
		}
		$this->assertSame( 'refused (HTTP 422, errno 1004) as #5550100199', $this->call( 'note', 'refused (HTTP 422, errno 1004) as #5550100199' ), 'codes and document numbers stay' );
		$long = $this->call( 'note', 'unknown: ' . str_repeat( 'words ', 80 ) . 'client=inv-9876543210@v3 twin=9300 twin=9302' );
		$this->assertLessThanOrEqual( 280, strlen( $long ) );
		$this->assertStringEndsWith( ' client=inv-9876543210@v3 twin=9300 twin=9302', $long, 'ids are text, and never cut' );
		$many = $this->call( 'note', 'x client=1@v1 ' . implode( ' ', array_map( static function ( $i ) {
			return 'twin=' . ( 100000000000 + $i );
		}, range( 1, 40 ) ) ) );
		$this->assertLessThanOrEqual( 280, strlen( $many ) );
		$this->assertStringStartsWith( 'x client=1@v1 twin=', $many );
		$this->assertStringEndsWith( 'twin=100000000040', $many, 'the newest are kept' );
		$this->assertSame( 1, preg_match( '//u', $this->call( 'note', str_repeat( 'é', 200 ) ) ), 'cut on a whole letter' );
	}
}
