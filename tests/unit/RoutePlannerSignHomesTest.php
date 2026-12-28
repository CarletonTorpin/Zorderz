<?php
/**
 * Route Planner: a yard sign at a customer's home, and what the homeowner said.
 *
 *   - A yes or a no is saved on the pin, then written by Jobs on the Project; when Jobs cannot, the pin is as it was.
 *   - A no is about the home: it takes the pin off, or makes a sign that stands due now, on every drop that has that home,
 *     and never touches the house next door.
 *   - A no can be saved whatever became of the pin, by whoever still sees the drop, and the home is never offered again.
 *   - A sign put on the lawn before the no, its photo landing after it, is that home's sign and due now.
 *   - A Project's id and Jobs' name for a home are text, compared whole.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-signs.php';

final class RoutePlannerSignHomesTest extends TestCase {

	const ANN    = ZDZ_Test_RpSigns::ANN;
	const BO     = ZDZ_Test_RpSigns::BO;
	const OWNER  = ZDZ_Test_RpSigns::OWNER;
	const OFFICE = ZDZ_Test_RpSigns::OFFICE;
	const A      = ZDZ_Test_RpSigns::HOME_A;
	const B      = ZDZ_Test_RpSigns::HOME_B;
	const C      = ZDZ_Test_RpSigns::HOME_C;

	const TUE = '2026-01-06 09:00:00';

	protected function setUp(): void {
		ZDZ_Test_RpSigns::open();
		ZDZ_Test_RpSigns::jobs();
	}
	protected function tearDown(): void { ZDZ_Test_RpSigns::close(); }

	private function refused( $code, $status, $r ): void {
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array( $code, $status ), array( $r->get_error_code(), $r->get_error_data()['status'] ) );
		$this->assertNotSame( '', $r->get_error_message() );
	}

	/** One row of a drop as "state answer". */
	private function row( $id, $n ): string {
		$s = ZDZ_Test_RpSigns::signs( $id )[ $n ];
		return trim( $s['state'] . ' ' . $s['plan_ok'] );
	}

	private function shoot( $id, $east, $north, array $more = array(), $uid = self::ANN ): int {
		$at = ZDZ_Test_RpSigns::at( $east, $north );
		return ZDZ_Test_Rpl::shoot( $uid, $id, 'sign', $at[0], $at[1], $more );
	}

	/** A drop for Ann with a corner and a customer's home, and whatever else. */
	private function drop( array $home = array(), array $more = array() ): int { return ZDZ_Test_RpSigns::pins( self::ANN, array( array( 0, 0 ), $home + array( 200, 0, 'home' => self::A ) ), $more ); }

	private function start( $id ): void {
		ZDZ_Test_Rpl::at( self::TUE );
		$this->assertIsArray( ZDZ_Test_RpSigns::started( self::ANN, $id ) );
	}

	/** Call while Jobs writes the answer: something another request does at that moment. */
	private function meanwhile( callable $fn, $answer = array( 'ok' => true, 'note_id' => 1 ) ): void {
		ZDZ_Test_RpSigns::$says = function ( $a ) use ( $fn, $answer ) {
			ZDZ_Test_RpSigns::$says = null;
			$fn();
			return $answer;
		};
	}

	/* ── yes and no ────────────────────────────────────────────────────────────── */

	public function test_a_yes_is_saved_and_the_pin_waits_for_its_sign(): void {
		$id = $this->drop( array( 'key' => 'h:12 Sample Avenue, a name of any length at all' ) );
		$this->assertSame( array( 1, ' · ask 1 homeowner first' ), array( ZRP_Sign_Find::asking( $id ), ZRP_Sign_Find::ask_words( 1 ) ) );
		$r = ZDZ_Test_RpSigns::said( $id, 2, 'yes' );
		$this->assertSame( 'Saved on the Project: the homeowner said yes. Place that sign when you are there.', $r['line'] );
		$this->assertSame( array( array( 'project_id' => self::A, 'answer' => 'yes', 'user_id' => self::ANN, 'asked' => true, 'was' => '' ) ), ZDZ_Test_RpSigns::$told );
		$s = ZDZ_Test_RpSigns::signs( $id )[2];
		$this->assertSame( array( 'planned', 'yes', (string) self::ANN, '2026-01-05 16:00:00' ), array( $s['state'], $s['plan_ok'], $s['plan_ok_by'], $s['plan_ok_at'] ) );
		$this->assertSame( array( 'project' => self::A, 'ok' => 'yes' ), $r['item']['pins'][1]['home'] );
		$this->assertArrayNotHasKey( 'home', $r['item']['pins'][0] );
		$this->assertSame( 0, ZRP_Sign_Find::asking( $id ) );
		$this->refused( 'answered', 409, ZDZ_Test_RpSigns::said( $id, 2, 'yes' ) );
		$this->refused( 'answer', 400, ZDZ_Test_RpSigns::said( $id, 2, 'maybe' ) );
		$this->refused( 'not_found', 404, ZDZ_Test_RpSigns::said( $id, 1, 'yes' ) );
		$this->assertCount( 1, ZDZ_Test_RpSigns::$told, 'one line on the Project' );
	}

	public function test_a_no_takes_the_pin_off_and_the_home_is_never_offered_again(): void {
		$id = $this->drop();
		$r  = ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		$this->assertSame( 'Saved on the Project: the homeowner said no. That home is off the drop and will not be offered again.', $r['line'] );
		$this->assertSame( array( 'planned', 'undone no' ), array( $this->row( $id, 1 ), $this->row( $id, 2 ) ) );
		$this->assertSame( array( 1 ), array_column( $r['item']['pins'], 'n' ) );
		$no = ZRP_Sign_Find::refused();
		$at = ZDZ_Test_RpSigns::at( 200, 0 );
		$this->assertTrue( ZRP_Sign_Homes::said_no( $no, self::A, '', null, null ), 'by its Project' );
		$this->assertTrue( ZRP_Sign_Homes::said_no( $no, '', ZRP_Sign_Homes::key( 'p:' . self::A ), null, null ), 'by the home' );
		$this->assertTrue( ZRP_Sign_Homes::said_no( $no, self::B, 'other', $at[0], $at[1] ), 'by where it stands: the same house under another Project' );
		$far = ZDZ_Test_RpSigns::at( 226, 0 );
		$this->assertFalse( ZRP_Sign_Homes::said_no( $no, self::B, 'other', $far[0], $far[1] ) );
		$this->refused( 'answered', 409, ZDZ_Test_RpSigns::said( $id, 2, 'no' ) );
		$this->refused( 'answered', 409, ZDZ_Test_RpSigns::said( $id, 2, 'yes' ) );
	}

	public function test_a_no_that_leaves_a_booked_drop_empty_calls_it_off_and_its_card_says_why(): void {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 200, 0, 'home' => self::A ) ) );
		$r  = ZDZ_Test_RpSigns::said( $id, 1, 'no' );
		$this->assertStringEndsWith( 'The drop had no other sign, so it is called off.', $r['line'] );
		$this->assertSame( array( 'called_off', 'Called off today 4 pm: the homeowner said no (Near Sample Ave)' ), array( $r['item']['status'], $r['item']['line'] ) );
		$p = ZRP_Mkt::get( $id );
		$this->assertSame( array( 'undone', '2026-01-05 16:00:00', (string) self::ANN ), array( $p['state'], $p['cancelled_at'], $p['cancelled_by'] ) );
		$this->assertContains( 'called_off hand ' . self::ANN . ' 0 0', ZDZ_Test_Rpl::history( $id ), 'and its history says who' );
	}

	public function test_a_drop_with_a_pin_booked_meanwhile_is_not_called_off(): void {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 200, 0, 'home' => self::A ) ) );
		$GLOBALS['wpdb']->race = function ( $sql, $db ) use ( $id ) {
			if ( false !== strpos( $sql, 'NOT EXISTS' ) && 0 === strpos( $sql, 'UPDATE' ) ) {
				$db->race = null;
				$db->elsewhere( "INSERT INTO wp_zrp_signs (placement_id, n, user_id, state, created_at, updated_at) VALUES ({$id}, 2, 8, 'planned', '2026-01-05 16:00:00', '2026-01-05 16:00:00')" );
			}
		};
		$r = ZDZ_Test_RpSigns::said( $id, 1, 'no' );
		$this->assertStringNotContainsString( 'called off', $r['line'] );
		$this->assertSame( 'planned', ZRP_Mkt::get( $id )['state'] );
	}

	public function test_a_no_makes_a_sign_that_stands_due_now(): void {
		$id = $this->drop();
		$this->start( $id );
		$this->shoot( $id, 200, 0 );
		$this->shoot( $id, 0, 0 );
		ZDZ_Test_Rpl::later( 7200 );
		$r = ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		$this->assertSame( 'Saved on the Project: the homeowner said no. Pick that sign up; the home will not be offered again.', $r['line'] );
		$this->assertSame( 'out no', $this->row( $id, 2 ) );
		$this->assertSame( '2026-01-06 11:00:00', ZDZ_Test_RpSigns::signs( $id )[2]['due_at'] );
		$this->assertSame( '2026-01-06 11:00:00', ZRP_Mkt::get( $id )['due_at'], 'and so is the drop' );
		$this->assertSame( 1, $r['item']['count']['due'] );
	}

	public function test_a_no_never_puts_off_a_sign_already_due(): void {
		$id = $this->drop();
		$this->start( $id );
		$this->shoot( $id, 200, 0 );
		ZDZ_Test_Rpl::later( 20 * 86400 );
		ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		$this->assertSame( '2026-01-20 09:00:00', ZDZ_Test_RpSigns::signs( $id )[2]['due_at'], 'its two weeks were over before the no' );
	}

	public function test_a_yes_taken_back_says_so(): void {
		$id = $this->drop();
		ZDZ_Test_RpSigns::said( $id, 2, 'yes' );
		ZDZ_Test_Rpl::be( self::OWNER );
		$r = ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		$this->assertStringStartsWith( 'Saved on the Project: the homeowner changed their mind and said no.', $r['line'] );
		$this->assertSame( array( 'yes', false, self::OWNER ), array( ZDZ_Test_RpSigns::$told[1]['was'], ZDZ_Test_RpSigns::$told[1]['asked'], ZDZ_Test_RpSigns::$told[1]['user_id'] ), 'recorded by someone who did not ask' );
	}

	/* ── when Jobs cannot write it ─────────────────────────────────────────────── */

	public function test_an_answer_jobs_does_not_write_is_not_kept(): void {
		$id  = $this->drop();
		$was = ZDZ_Test_RpSigns::signs( $id )[2];
		foreach ( array(
			array( null, 'no_jobs', 503, 'It could not be saved on the Project just now. Try again.' ),
			array( array( 'ok' => false, 'code' => 'not_yours', 'message' => 'That Project is not yours to open.' ), 'not_saved', 403, 'That Project is not yours to open.' ),
			array( array( 'ok' => false, 'code' => 'gone', 'message' => '' ), 'not_saved', 409, 'It could not be saved on the Project just now. Try again.' ),
		) as $x ) {
			foreach ( array( 'yes', 'no' ) as $ans ) {
				ZDZ_Test_RpSigns::$says = function () use ( $x ) { return $x[0]; };
				$r = ZDZ_Test_RpSigns::said( $id, 2, $ans );
				$this->refused( $x[1], $x[2], $r );
				$this->assertSame( $x[3], $r->get_error_message() );
				$now = ZDZ_Test_RpSigns::signs( $id )[2];
				$this->assertSame( array( $was['state'], '', null, null ), array( $now['state'], $now['plan_ok'], $now['plan_ok_by'], $now['plan_ok_at'] ) );
			}
		}
		ZDZ_Test_RpSigns::$says = function () { throw new RuntimeException( 'down' ); };
		$this->refused( 'no_jobs', 503, ZDZ_Test_RpSigns::said( $id, 2, 'no' ) );
		$this->assertSame( 'planned', $this->row( $id, 2 ) );
		unset( $GLOBALS['zdz_test_filters']['zjob_sign_home_answer'] );
		$this->refused( 'no_jobs', 503, ZDZ_Test_RpSigns::said( $id, 2, 'no' ) );
		$this->assertSame( array(), ZRP_Sign_Find::refused()['x'], 'and nothing is refused by an answer nobody has' );
	}

	public function test_a_yes_that_could_not_be_taken_back_is_the_yes_again_with_who_and_when(): void {
		$id = $this->drop();
		$this->start( $id );
		$this->shoot( $id, 200, 0 );
		$due = ZDZ_Test_RpSigns::signs( $id )[2]['due_at'];
		ZDZ_Test_RpSigns::said( $id, 2, 'yes' );
		ZDZ_Test_Rpl::later( 3600 );
		ZDZ_Test_Rpl::be( self::OWNER );
		ZDZ_Test_RpSigns::$says = function () { return null; };
		$this->refused( 'no_jobs', 503, ZDZ_Test_RpSigns::said( $id, 2, 'no' ) );
		$s = ZDZ_Test_RpSigns::signs( $id )[2];
		$this->assertSame( array( 'out', 'yes', (string) self::ANN, self::TUE, $due ), array( $s['state'], $s['plan_ok'], $s['plan_ok_by'], $s['plan_ok_at'], $s['due_at'] ) );
		$this->assertSame( $due, ZRP_Mkt::get( $id )['due_at'] );
	}

	public function test_a_photo_that_lands_while_a_no_fails_keeps_its_sign_and_its_days(): void {
		$id = $this->drop();
		$this->start( $id );
		$this->meanwhile( function () use ( $id ) { $this->shoot( $id, 200, 0, array( 'captured_at' => '2026-01-06 08:59:00' ) ); }, null );
		$this->refused( 'no_jobs', 503, ZDZ_Test_RpSigns::said( $id, 2, 'no' ) );
		$s = ZDZ_Test_RpSigns::signs( $id )[2];
		$this->assertSame( array( 'out', '' ), array( $s['state'], $s['plan_ok'] ) );
		$this->assertSame( '2026-01-20 08:59:00', $s['due_at'], 'two weeks from its photo, not now' );
		$this->assertCount( 2, ZDZ_Test_RpSigns::signs( $id ), 'and it is the home\'s own pin' );
	}

	public function test_a_photo_that_lands_while_a_no_is_written_is_due_now(): void {
		$id = $this->drop();
		$this->start( $id );
		$this->meanwhile( function () use ( $id ) { $this->shoot( $id, 200, 0, array( 'captured_at' => '2026-01-06 08:59:00' ) ); } );
		$r = ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		$this->assertStringContainsString( 'Pick that sign up', $r['line'] );
		$this->assertSame( array( 'out no', self::TUE ), array( $this->row( $id, 2 ), ZDZ_Test_RpSigns::signs( $id )[2]['due_at'] ) );
	}

	public function test_two_answers_at_once_the_first_stands(): void {
		$id = $this->drop();
		$GLOBALS['wpdb']->race = function ( $sql, $db ) {
			if ( false !== strpos( $sql, 'SET plan_ok' ) ) {
				$db->race = null;
				$db->elsewhere( "UPDATE wp_zrp_signs SET plan_ok = 'yes', plan_ok_by = 9, plan_ok_at = '2026-01-05 16:00:00' WHERE plan_kind = 'home'" );
			}
		};
		$this->refused( 'answered', 409, ZDZ_Test_RpSigns::said( $id, 2, 'no' ) );
		$this->assertSame( 'planned yes', $this->row( $id, 2 ) );
		$this->assertSame( array(), ZDZ_Test_RpSigns::$told, 'Jobs is asked by the press that won, once' );
	}

	/* ── a no is about the home ────────────────────────────────────────────────── */

	public function test_a_no_reaches_the_same_home_on_every_drop_and_no_other_home(): void {
		$here  = $this->drop();
		$other = ZDZ_Test_RpSigns::pins( self::BO, array( array( 200, 0, 'home' => self::A ), array( 0, 900 ) ) );            // the same Project
		$alone = ZDZ_Test_RpSigns::pins( self::BO, array( array( 200, 0, 'home' => self::C, 'key' => 'p:' . self::A ) ) );   // the same home, a newer Project
		$next  = ZDZ_Test_RpSigns::pins( self::BO, array( array( 201.7, 0, 'home' => self::B ), array( 0, 900 ) ) );         // the house next door
		$r     = ZDZ_Test_RpSigns::said( $here, 2, 'no' );
		$this->assertSame( 'Saved on the Project: the homeowner said no. That home is off the drop and will not be offered again. It was booked on 2 other drops too, and is off them. 1 of them had no other sign and is called off.', $r['line'] );
		$this->assertSame( array( 'undone no', 'undone no', 'planned' ), array( $this->row( $other, 1 ), $this->row( $alone, 1 ), $this->row( $next, 1 ) ) );
		$this->assertSame( array( 'planned', 'undone', 'planned' ), array( ZRP_Mkt::get( $other )['state'], ZRP_Mkt::get( $alone )['state'], ZRP_Mkt::get( $next )['state'] ) );
		$this->assertCount( 1, ZDZ_Test_RpSigns::$told, 'one line on the Project, not three' );
		ZDZ_Test_Rpl::be( self::BO );
		$this->assertStringContainsString( 'the homeowner said no', ZRP_Mkt::called_off_item( ZRP_Mkt::get( $alone ), self::BO )['line'], 'whoever was to place it reads why' );
		$this->assertIsArray( ZDZ_Test_RpSigns::said( $next, 1, 'yes' ), 'a neighbour\'s yes is the neighbour\'s' );
	}

	public function test_the_same_point_is_the_same_home_and_a_metre_away_is_not(): void {
		$here = $this->drop();
		$same = ZDZ_Test_RpSigns::pins( self::BO, array( array( 200.1, 0, 'home' => self::B ) ) );
		$near = ZDZ_Test_RpSigns::pins( self::BO, array( array( 201, 0, 'home' => self::C ) ) );
		ZDZ_Test_RpSigns::said( $here, 2, 'no' );
		$this->assertSame( array( 'undone no', 'planned' ), array( $this->row( $same, 1 ), $this->row( $near, 1 ) ) );
	}

	public function test_project_ids_that_differ_in_their_last_letter_are_two_customers(): void {
		$here = $this->drop();
		$two  = ZDZ_Test_RpSigns::pins( self::BO, array( array( 600, 0, 'home' => self::B ), array( 0, 900 ) ) );
		ZDZ_Test_RpSigns::said( $here, 2, 'no' );
		$this->assertSame( 'planned', $this->row( $two, 1 ) );
		$this->assertSame( array( self::A => true ), ZRP_Sign_Find::refused()['p'] );
	}

	public function test_a_sign_of_its_own_at_that_home_is_due_now_too(): void {
		$here = $this->drop();
		$mine = ZDZ_Test_RpSigns::drop( self::BO, array( array( 205, 0 ), array( 700, 0 ), array( 1000, 0 ) ) );
		$GLOBALS['wpdb']->elsewhere( 'UPDATE wp_zrp_signs SET at_home = 1, home_project = \'' . self::A . "' WHERE placement_id = {$mine} AND n = 1" );
		$GLOBALS['wpdb']->elsewhere( 'UPDATE wp_zrp_signs SET at_home = 1, home_project = \'' . self::B . "' WHERE placement_id = {$mine} AND n = 2" );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_signs SET at_home = 1 WHERE placement_id = {$mine} AND n = 3" );
		$due = array_column( ZDZ_Test_RpSigns::signs( $mine ), 'due_at', 'n' );
		ZDZ_Test_Rpl::later( 60 );
		ZDZ_Test_Rpl::be( self::ANN );
		$r = ZDZ_Test_RpSigns::said( $here, 2, 'no' );
		$this->assertStringEndsWith( 'A sign of ours at that home is due to be picked up now.', $r['line'] );
		$this->assertSame( array( 1 => '2026-01-05 16:01:00' ) + $due, array_column( ZDZ_Test_RpSigns::signs( $mine ), 'due_at', 'n' ), 'not another customer\'s, nor one nobody said whose it is' );
		$this->assertSame( '', ZDZ_Test_RpSigns::signs( $mine )[1]['plan_ok'], 'its own answer was never asked' );
	}

	public function test_a_yes_is_refused_where_that_home_said_no_on_another_drop(): void {
		$one = $this->drop();
		ZDZ_Test_RpSigns::said( $one, 2, 'no' );
		$two = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 200, 0, 'home' => self::A ), array( 201.7, 0, 'home' => self::B ) ) );
		$this->refused( 'said_no', 409, ZDZ_Test_RpSigns::said( $two, 1, 'yes' ) );
		$this->assertIsArray( ZDZ_Test_RpSigns::said( $two, 2, 'yes' ), 'the neighbour said no such thing' );
		$three = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 900, 0, 'home' => self::C ) ) );
		$GLOBALS['wpdb']->fail = "/plan_ok = 'no'/";
		$this->refused( 'busy', 503, ZDZ_Test_RpSigns::said( $three, 1, 'yes' ) );
	}

	public function test_a_no_after_a_yes_on_another_drop_is_a_changed_mind_and_a_neighbours_yes_is_not(): void {
		$one = $this->drop();
		$two = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 200, 0, 'home' => self::A ), array( 200, 0, 'home' => self::B ) ) );
		ZDZ_Test_RpSigns::said( $two, 2, 'yes' );
		ZDZ_Test_RpSigns::said( $one, 2, 'no' );
		$this->assertSame( '', end( ZDZ_Test_RpSigns::$told )['was'], 'another customer at the same point said that yes' );

		ZDZ_Test_RpSigns::open();
		ZDZ_Test_RpSigns::jobs();
		$one = $this->drop();
		$two = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 200, 0, 'home' => self::A ) ) );
		ZDZ_Test_RpSigns::said( $two, 1, 'yes' );
		ZDZ_Test_RpSigns::said( $one, 2, 'no' );
		$this->assertSame( 'yes', end( ZDZ_Test_RpSigns::$told )['was'] );
		$this->assertSame( 'undone no', $this->row( $two, 1 ) );
	}

	/* ── a no at any time ──────────────────────────────────────────────────────── */

	public function test_a_no_is_saved_whatever_became_of_the_pin_and_a_yes_is_not(): void {
		$id = $this->drop();
		$this->start( $id );
		$this->shoot( $id, 0, 0 );
		$this->shoot( $id, 200, 0 );
		foreach ( array( 'back', 'missing' ) as $state ) {
			$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_signs SET state = '{$state}' WHERE plan_kind = 'home'" );
			$r = ZDZ_Test_RpSigns::said( $id, 2, 'yes' );
			$this->refused( 'gone', 409, $r );
			$this->assertSame( 'That sign is not out any more: only a no can be saved on it now.', $r->get_error_message() );
			$r = ZDZ_Test_RpSigns::said( $id, 2, 'no' );
			$this->assertSame( 'Saved on the Project: the homeowner said no. That home will not be offered again.', $r['line'] );
			$this->assertSame( $state . ' no', $this->row( $id, 2 ), 'the answer alone' );
			$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_signs SET plan_ok = '' WHERE plan_kind = 'home'" );
		}
	}

	public function test_a_home_left_off_stays_on_the_card_until_its_no(): void {
		$id = $this->drop();
		$this->start( $id );
		$this->shoot( $id, 0, 0 );
		$r = ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' );
		$this->assertSame( array( array( 'id' => (int) ZDZ_Test_RpSigns::signs( $id )[2]['id'], 'n' => 2, 'where' => 'Near Sample Ave', 'city' => 'Exampleton', 'removed' => false, 'home' => array( 'project' => self::A, 'ok' => '' ) ) ), $r['item']['homes_off'] );
		$this->refused( 'gone', 409, ZDZ_Test_RpSigns::said( $id, 2, 'yes' ) );
		$r = ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		$this->assertSame( array(), $r['item']['homes_off'] );
		$this->assertTrue( ZRP_Sign_Find::no_took( $id ) );
	}

	public function test_a_drop_called_off_still_takes_a_no_from_those_who_see_it(): void {
		$id = $this->drop( array(), array( 'booked_by' => self::OFFICE ) );
		ZDZ_Test_Rpl::be( self::OFFICE );
		$r = ZDZ_Test_RpSigns::press( 'rest_cancel', array( 'id' => $id ) );
		$this->assertSame( 'Called off: the signs are free again. Its customer\'s home stays in Done, where a homeowner\'s no can still be saved.', $r['line'] );
		$this->assertCount( 1, $r['item']['homes_off'] );
		ZDZ_Test_Rpl::be( self::BO );
		$this->refused( 'not_found', 404, ZDZ_Test_RpSigns::said( $id, 2, 'no' ) );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->refused( 'not_found', 404, ZDZ_Test_RpSigns::said( $id, 2, 'yes' ) );
		ZDZ_Test_Rpl::be( self::OFFICE );
		ZDZ_Test_Rpl::later( 86400 );
		$r = ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		$this->assertNull( $r['item'], 'nothing is left to ask, so its card goes' );
		$this->assertSame( array( 'undone no', 'undone' ), array( $this->row( $id, 2 ), ZRP_Mkt::get( $id )['state'] ) );
	}

	public function test_homes_said_no_to_on_another_drop_are_not_asked_about_again(): void {
		$old = $this->drop();
		ZDZ_Test_RpSigns::press( 'rest_cancel', array( 'id' => $old ) );
		$this->assertCount( 1, ZRP_Sign_Find::homes_off( $old ) );
		$GLOBALS['wpdb']->elsewhere( "INSERT INTO wp_zrp_signs (placement_id, n, user_id, state, plan_kind, plan_ok, plan_project, plan_home, created_at, updated_at) VALUES (999, 1, 9, 'undone', 'home', 'no', '" . self::A . "', '', '2026-01-05 16:00:00', '2026-01-05 16:00:00')" );
		$this->assertSame( array(), ZRP_Sign_Find::homes_off( $old ) );
		$this->assertCount( 1, ZRP_Sign_Find::homes_off( $old, null ), 'a list that could not be read hides none' );
	}

	/* ── a photo that lands after the no ───────────────────────────────────────── */

	public function test_a_sign_put_there_before_the_no_is_that_homes_and_due_now(): void {
		$id = $this->drop();
		$this->start( $id );
		ZDZ_Test_Rpl::later( 600 );
		ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		ZDZ_Test_Rpl::later( 600 );
		$this->shoot( $id, 210, 0, array( 'captured_at' => '2026-01-06 09:05:00' ) );
		$s = ZDZ_Test_RpSigns::signs( $id );
		$this->assertSame( array( 'out no', '2026-01-06 09:20:00', 2 ), array( $this->row( $id, 2 ), $s[2]['due_at'], count( $s ) ), 'taken before the no, landed after it' );
	}

	public function test_a_sign_put_up_after_the_no_is_one_of_its_own(): void {
		$id = $this->drop();
		$this->start( $id );
		ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		ZDZ_Test_Rpl::later( 600 );
		$this->shoot( $id, 210, 0 );
		$this->assertSame( array( 'undone no', 'out' ), array( $this->row( $id, 2 ), $this->row( $id, 3 ) ) );
	}

	public function test_a_photo_with_no_time_of_its_own_counts_for_two_hours_after_the_no(): void {
		$id = $this->drop();
		$this->start( $id );
		ZDZ_Test_RpSigns::said( $id, 2, 'no' );
		$at  = ZDZ_Test_RpSigns::at( 200, 0 );
		$now = function ( $known, $when ) use ( $id, $at ) { return (int) ( ZRP_Sign_Find::no_pin_for( $id, $at[0], $at[1], $when, $known )['n'] ?? 0 ); };
		$no  = ZRP_Mkt::now();
		ZDZ_Test_Rpl::later( ZRP_Sign_Find::WAIT_S );
		$this->assertSame( array( 2, 2, 0 ), array( $now( false, 0 ), $now( true, $no - 1 ), $now( true, $no ) ) );
		ZDZ_Test_Rpl::later( 1 );
		$this->assertSame( array( 0, 2 ), array( $now( false, 0 ), $now( true, $no - 1 ) ) );
		$c = ZDZ_Test_RpSigns::at( 251, 0 );
		$this->assertNull( ZRP_Sign_Find::no_pin_for( $id, $c[0], $c[1], $no - 1 ), 'out of the house\'s reach' );
		$GLOBALS['wpdb']->fail = "/plan_kind <> 'home'/";
		$this->assertSame( 0, $now( true, $no - 1 ), 'corners that cannot be read: not on a guess' );
	}

	/* ── what Jobs says ────────────────────────────────────────────────────────── */

	public function test_homes_as_jobs_offers_them_and_an_answer_that_is_none(): void {
		ZDZ_Test_RpSigns::$homes = array(
			ZDZ_Test_RpSigns::home( self::A, 0, 0 ),
			ZDZ_Test_RpSigns::home( self::B, 30, 0, 'soon', array( 'street' => ' Example St ', 'home' => 'h:any text' ) ),
			ZDZ_Test_RpSigns::home( '../x', 0, 0 ),
			ZDZ_Test_RpSigns::home( self::C, 0, 0, '2025-11-10', array( 'lat' => null ) ),
			ZDZ_Test_RpSigns::home( self::C, 900, 0 ),
		);
		$pts = array( array( ZDZ_Test_RpSigns::LAT, ZDZ_Test_RpSigns::LNG ) );
		$this->assertNull( ZRP_Sign_Homes::at( $pts, 40 ), 'Jobs is not there' );
		ZDZ_Test_RpSigns::town();
		$r = ZRP_Sign_Homes::at( $pts, 40 );
		$this->assertSame( array( self::A, self::B ), array_column( $r['homes'], 'project' ) );
		$this->assertSame( array( ZRP_Sign_Homes::key( 'h:any text' ), '' ), array( $r['homes'][1]['home'], $r['homes'][1]['finished'] ) );
		$this->assertSame( 'Example St', $r['homes'][1]['street'] );
		$this->assertSame( 24, strlen( ZRP_Sign_Homes::key( 'p:' . self::A ) ) );
		$this->assertSame( array( 'homes' => array(), 'cut' => false ), ZRP_Sign_Homes::at( array(), 40 ) );
	}

	public function test_counts_are_numbers_for_every_point_or_nothing(): void {
		$pts = array( array( 40.0, -90.0 ), array( 40.01, -90.0 ) );
		$this->assertNull( ZRP_Sign_Homes::counts( $pts ), 'Jobs could not say' );
		ZDZ_Test_RpSigns::$counts = function ( $lat ) { return $lat > 40.005 ? 2 : -1; };
		$this->assertSame( array( 'n' => array( 0, 2 ), 'm' => 400, 'days' => 90 ), ZRP_Sign_Homes::counts( $pts ) );
		foreach ( array( array( 'success' => true, 'counts' => array( 1 ) ), array( 'success' => true, 'denied' => true, 'counts' => array( 1, 1 ) ), 'no', null ) as $bad ) {
			ZDZ_Test_Rpl::filter( 'zjob_sign_home_counts', function () use ( $bad ) { return $bad; } );
			$this->assertNull( ZRP_Sign_Homes::counts( $pts ) );
		}
		ZDZ_Test_Rpl::filter( 'zjob_sign_home_counts', function () { throw new RuntimeException( 'down' ); } );
		$this->assertNull( ZRP_Sign_Homes::counts( $pts ) );
	}

	public function test_a_homes_words_are_its_street_alone(): void {
		$this->assertSame( array( 'Near Sample Ave', 'A customer\'s home' ), array( ZRP_Sign_Homes::where( 'Sample Ave' ), ZRP_Sign_Homes::where( '' ) ) );
		$this->assertSame( array( 'The customer\'s home (Near Sample Ave)', 'The customer\'s home', 'The customer\'s home' ), array_map( array( 'ZRP_Sign_Homes', 'label' ), array( 'Near Sample Ave', 'A customer\'s home', '' ) ) );
	}
}
