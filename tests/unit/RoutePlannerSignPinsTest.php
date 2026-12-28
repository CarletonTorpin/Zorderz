<?php
/**
 * Route Planner: a booked drop of yard signs, placed pin to pin.
 *
 *   - Started, a photo at a pin places that sign; one away from every pin adds a sign of its own.
 *   - A corner's pin is reached from 25 metres and a home's from 50, and no photo ever places a home's sign from a corner.
 *   - The days of a pin hold for the sign put there, also when the pin was left off first.
 *   - Pins are left off only when no photo is on its way, and a drop with nothing placed is called off only when none may come.
 *   - Its step is there the evening before, and from the evening of its day it asks to finish.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-signs.php';

final class RoutePlannerSignPinsTest extends TestCase {

	const ANN    = ZDZ_Test_RpSigns::ANN;
	const BO     = ZDZ_Test_RpSigns::BO;
	const OWNER  = ZDZ_Test_RpSigns::OWNER;
	const OFFICE = ZDZ_Test_RpSigns::OFFICE;

	/* Booked for Tuesday, January 6, 9 am. */
	const TUE = '2026-01-06 09:00:00';

	protected function setUp(): void { ZDZ_Test_RpSigns::open(); }
	protected function tearDown(): void {
		$this->assertSame( array(), ZDZ_Test_RpSigns::held() );
		ZDZ_Test_RpSigns::close();
	}

	private function refused( $code, $status, $r ): void {
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array( $code, $status ), array( $r->get_error_code(), $r->get_error_data()['status'] ) );
		$this->assertNotSame( '', $r->get_error_message() );
	}

	/** A photo of a sign taken now by Ann for a drop, at metres east and north. */
	private function shoot( $id, $east, $north, array $more = array() ): int {
		$at = ZDZ_Test_RpSigns::at( $east, $north );
		return ZDZ_Test_Rpl::shoot( self::ANN, $id, 'sign', $at[0], $at[1], $more );
	}

	/** "state" of each row of a drop, by number. */
	private function states( $id ): array { return array_map( function ( $s ) { return $s['state']; }, ZDZ_Test_RpSigns::signs( $id ) ); }

	/** A drop of Ann's with these pins, started on its day. */
	private function placing( array $pins, array $more = array(), $camera = false ): int {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, $pins, $more );
		ZDZ_Test_Rpl::at( self::TUE );
		$this->assertIsArray( ZDZ_Test_RpSigns::started( self::ANN, $id, $camera ) );
		return $id;
	}

	/* ── Start ─────────────────────────────────────────────────────────────────── */

	public function test_started_a_photo_at_a_pin_places_that_sign_and_one_elsewhere_adds_one(): void {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 0, 30 ), array( 0, 500 ) ) );
		ZDZ_Test_Rpl::at( self::TUE );
		$r = ZDZ_Test_RpSigns::started( self::ANN, $id );
		$this->assertSame( 'Place the 2 signs: a photo at each pin. A photo away from every pin adds a sign.', $r['line'] );
		$this->assertSame( array( 'app' => 'route-planner', 'kind' => 'sign', 'ref' => 'p' . $id ), $r['camera'] );
		$this->assertTrue( $r['item']['placing'] );
		$this->assertSame( array( 'Place the signs', '0 of 2 placed' ), array( $r['item']['next']['label'], $r['item']['line'] ) );
		$this->assertSame( array( 1, 2 ), array_column( $r['item']['pins'], 'n' ) );

		$this->shoot( $id, 10, 30 );
		$s = ZDZ_Test_RpSigns::signs( $id );
		$this->assertSame( array( 1 => 'out', 2 => 'planned' ), $this->states( $id ) );
		$this->assertEqualsWithDelta( ZDZ_Test_RpSigns::at( 10, 30 )[1], (float) $s[1]['lng'], 1e-6, 'where the photo says it stands, not where it was planned' );
		$this->assertSame( array( '1', '2026-02-03 09:00:00' ), array( $s[1]['proof_ok'], $s[1]['due_at'] ) );

		$this->shoot( $id, 26, 500 );
		$this->assertSame( array( 1 => 'out', 2 => 'planned', 3 => 'out' ), $this->states( $id ), '26 metres from the second pin: a sign of its own' );
		$this->shoot( $id, 24, 500 );
		$this->assertSame( array( 1 => 'out', 2 => 'out', 3 => 'out' ), $this->states( $id ) );
		$it = ZDZ_Test_Rpl::item( $id );
		$this->assertArrayNotHasKey( 'pins', $it );
		$this->assertSame( array( 3, 0 ), array( $it['count']['total'], $it['count']['planned'] ) );
	}

	public function test_the_nearest_pin_takes_the_photo_and_a_pin_takes_one(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 20, 0 ) ) );
		$this->shoot( $id, 14, 0 );
		$this->assertSame( array( 1 => 'planned', 2 => 'out' ), $this->states( $id ) );
		$this->shoot( $id, 15, 0 );
		$this->assertSame( array( 1 => 'out', 2 => 'out' ), $this->states( $id ), 'the next photo there is the other pin\'s, still in reach' );
		$this->shoot( $id, 16, 0 );
		$this->assertSame( array( 1 => 'out', 2 => 'out', 3 => 'out' ), $this->states( $id ) );
	}

	public function test_who_starts_a_drop_and_when(): void {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 0, 30 ) ), array( 'booked_by' => self::OFFICE, 'plan_at' => '2026-01-08 09:00:00', 'plan_due' => '2026-02-05 09:00:00' ) );
		$this->refused( 'early', 409, ZDZ_Test_RpSigns::started( self::ANN, $id ) );
		ZDZ_Test_Rpl::at( '2026-01-07 09:00:00' );
		$this->refused( 'not_yours', 403, ZDZ_Test_RpSigns::started( self::OFFICE, $id ) );
		$this->refused( 'not_found', 404, ZDZ_Test_RpSigns::started( self::BO, $id ) );
		$this->assertSame( 'planned', ZRP_Mkt::get( $id )['state'] );
		$a = ZDZ_Test_RpSigns::started( self::ANN, $id );
		$b = ZDZ_Test_RpSigns::started( self::ANN, $id );
		$this->assertSame( array( $a['item'], $a['camera'], '' ), array( $b['item'], $b['camera'], $b['line'] ), 'pressed twice, the same answer' );
		$this->assertSame( array( '2026-01-07 09:00:00', '2026-01-08 09:00:00' ), array( ZRP_Mkt::get( $id )['created_at'], ZRP_Mkt::get( $id )['plan_at'] ) );
		$this->refused( 'not_booked', 409, ZDZ_Test_RpSigns::started( self::ANN, ZDZ_Test_Rpl::log( self::ANN, 'signs' )['id'] ) );
	}

	public function test_a_press_that_meets_a_calling_off_starts_nothing(): void {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 0, 30 ) ) );
		ZDZ_Test_Rpl::at( self::TUE );
		$GLOBALS['wpdb']->race = function ( $sql, $db ) use ( $id ) {
			if ( 0 === strpos( $sql, 'UPDATE wp_zrp_placements' ) ) {
				$db->race = null;
				$db->elsewhere( "UPDATE wp_zrp_placements SET state = 'undone' WHERE id = " . $id );
			}
		};
		$this->refused( 'changed', 409, ZDZ_Test_RpSigns::started( self::ANN, $id, true ) );
		$this->assertSame( 0, ZRP_Mkt::cam_since( $id ), 'and no camera is waited for' );
	}

	/* ── which pin a photo places ──────────────────────────────────────────────── */

	public function test_a_homes_pin_is_reached_from_farther_and_never_from_a_corner(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 80, 0, 'home' => ZDZ_Test_RpSigns::HOME_A ) ) );
		$at = function ( $east ) use ( $id ) {
			$p = ZDZ_Test_RpSigns::at( $east, 0 );
			return (int) ( ZRP_Sign_Find::pin_for( $id, $p[0], $p[1] )['n'] ?? 0 );
		};
		$this->assertSame( array( 1, 0, 2, 2, 0 ), array( $at( 24 ), $at( 28 ), $at( 41 ), $at( 129 ), $at( 131 ) ) );
		$this->assertSame( 0, $at( 39 ), 'in reach of the house, and nearer the corner: a sign of its own' );
		$this->shoot( $id, 0, 0 );
		$this->assertSame( 0, $at( 39 ), 'also once the corner\'s own sign stands' );
		$this->assertSame( 0, (int) ZRP_Sign_Find::pin_for( $id, null, null ) );

		$GLOBALS['wpdb']->fail = "/plan_kind <> 'home'/";
		$this->assertSame( 0, $at( 80 ), 'corners that cannot be read: never a home\'s sign on a guess' );
	}

	public function test_a_sign_at_a_home_keeps_the_homes_days_and_its_photo_is_its_takers_own(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 200, 0, 'home' => ZDZ_Test_RpSigns::HOME_A, 'days' => 10 ), array( 400, 0, 'home' => ZDZ_Test_RpSigns::HOME_B, 'days' => 28 ) ) );
		$a  = $this->shoot( $id, 230, 0 );
		$b  = $this->shoot( $id, 400, 0 );
		$c  = $this->shoot( $id, 0, 0 );
		$s  = ZDZ_Test_RpSigns::signs( $id );
		$this->assertSame( array( '2026-01-16 09:00:00', '2026-01-20 09:00:00', '2026-02-03 09:00:00' ), array( $s[2]['due_at'], $s[3]['due_at'], $s[1]['due_at'] ), 'ten days as booked; two weeks at a home; four at a corner' );
		$this->assertSame( array( ZDZ_Test_RpSigns::HOME_A, 'pin', '1' ), array( $s[2]['home_project'], $s[2]['home_by'], $s[2]['at_home'] ) );
		$this->assertSame( array( 'private', 'private', 'team' ), array( ZDZ_Test_Rpl::media( $a )['privacy'], ZDZ_Test_Rpl::media( $b )['privacy'], ZDZ_Test_Rpl::media( $c )['privacy'] ) );
	}

	public function test_a_photo_near_a_homes_pin_is_its_takers_own_whatever_sign_it_proves(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 80, 0, 'home' => ZDZ_Test_RpSigns::HOME_A ) ) );
		$m  = $this->shoot( $id, 38, 0 );
		$this->assertSame( array( 1 => 'planned', 2 => 'planned', 3 => 'out' ), $this->states( $id ) );
		$this->assertSame( 'private', ZDZ_Test_Rpl::media( $m )['privacy'], 'a sign of its own, 42 metres from the house' );
		$p = ZDZ_Test_RpSigns::at( 500, 0 );
		$this->assertFalse( ZRP_Sign_Find::near_home_pin( $id, $p[0], $p[1] ) );
		$GLOBALS['wpdb']->fail = '/plan_lat IS NOT NULL/';
		$this->assertTrue( ZRP_Sign_Find::near_home_pin( $id, $p[0], $p[1] ), 'unread counts as near' );
	}

	/* ── the pins left ─────────────────────────────────────────────────────────── */

	public function test_the_days_of_a_pin_left_off_hold_for_a_sign_put_there_later(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 0, 500, 'days' => 7 ) ) );
		$this->shoot( $id, 0, 0 );
		$r = ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' );
		$this->assertSame( 'Left off: 1 sign.', $r['line'] );
		$this->assertSame( array( 1 => 'out', 2 => 'undone' ), $this->states( $id ) );
		$this->shoot( $id, 10, 500 );
		$this->shoot( $id, 300, 500 );
		$s = ZDZ_Test_RpSigns::signs( $id );
		$this->assertSame( array( '2026-01-13 09:00:00', '2026-02-03 09:00:00' ), array( $s[3]['due_at'], $s[4]['due_at'] ), 'a week by the pin left off, and four weeks away from it' );
	}

	public function test_nothing_placed_and_nothing_coming_calls_the_drop_off(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 0, 500 ) ) );
		$r  = ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' );
		$this->assertSame( array( 'Left off: no sign was placed, so the drop is called off.', null ), array( $r['line'], $r['item'] ) );
		$p = ZRP_Mkt::get( $id );
		$this->assertSame( array( 'undone', self::TUE, (string) self::ANN ), array( $p['state'], $p['cancelled_at'], $p['cancelled_by'] ) );
		$this->assertSame( array( 1 => 'undone', 2 => 'undone' ), $this->states( $id ) );
		$this->refused( 'not_found', 404, ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' ) );
	}

	public function test_a_drop_stays_while_a_photo_may_come(): void {
		$id = $this->placing( array( array( 0, 0 ) ), array(), true );
		$this->assertGreaterThan( 0, ZRP_Mkt::cam_since( $id ), 'the camera is open for it' );
		$r = ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' );
		$this->assertSame( 'Left off: 1 sign. The drop stays: a photo may still come from the camera.', $r['line'] );
		$this->assertSame( 'out', ZRP_Mkt::get( $id )['state'] );
		$this->assertSame( 'Waiting for photos from the camera', $r['item']['waiting_cam'] );
		$this->refused( 'not_placing', 409, ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' ) );
		$this->shoot( $id, 5, 0 );
		$this->assertSame( array( 1 => 'undone', 2 => 'out' ), $this->states( $id ), 'the photo that came is a sign of the drop' );
	}

	public function test_photos_on_their_way_are_waited_for_and_those_that_landed_are_linked_first(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 0, 500 ) ) );
		ZDZ_Test_Rpl::post( 'rest_captures', array( 'id' => $id, 'uids' => array( 'capture-0001', 'capture-0002' ), 'role' => 'sign' ) );
		$at = ZDZ_Test_RpSigns::at( 0, 0 );
		ZDZ_Test_Rpl::photo( self::ANN, $at[0], $at[1], array( 'uid' => 'capture-0001', 'for' => ZRP_Mkt::cam( 'sign', 'p' . $id ) ) );
		$r = ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' );
		$this->refused( 'waiting', 409, $r );
		$this->assertStringStartsWith( '1 photo is still on its way', $r->get_error_message() );
		$this->assertSame( array( 1 => 'out', 2 => 'planned' ), $this->states( $id ), 'the one that landed placed its pin' );
		ZDZ_Test_Rpl::later( ZRP_Sign_Find::WAIT_S + 60 );
		$this->assertSame( 'Left off: 1 sign.', ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' )['line'], 'one that never came is not waited for longer' );
	}

	public function test_who_leaves_pins_off(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 0, 500 ) ), array( 'booked_by' => self::OFFICE ) );
		foreach ( array( self::OFFICE, self::BO ) as $u ) {
			ZDZ_Test_Rpl::be( $u );
			$this->refused( 'not_found', 404, ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' ) );
		}
		ZDZ_Test_Rpl::be( self::OWNER );
		$this->assertIsArray( ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => $id ), 'ZRP_Sign_Find' ) );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->refused( 'not_placing', 409, ZDZ_Test_RpSigns::press( 'rest_leave', array( 'id' => ZDZ_Test_Rpl::log( self::ANN, 'trailer' )['id'] ), 'ZRP_Sign_Find' ) );
	}

	public function test_a_drop_started_by_mistake_goes_back_to_booked_with_its_pins(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 0, 500 ) ) );
		$r  = ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => $id ) );
		$this->assertSame( 'Back to booked. Press Start when you are there.', $r['line'] );
		$this->assertSame( array( 'planned', array( 1 => 'planned', 2 => 'planned' ) ), array( ZRP_Mkt::get( $id )['state'], $this->states( $id ) ) );
		ZDZ_Test_RpSigns::started( self::ANN, $id );
		$this->shoot( $id, 0, 0 );
		$this->refused( 'placed', 409, ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => $id ) ) );
		$this->refused( 'booked_design', 409, ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => $id, 'design' => 'yard' ) ) );
	}

	/* ── another day, and called off ───────────────────────────────────────────── */

	public function test_moved_to_another_day_its_stay_is_the_same(): void {
		$id   = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 0, 0 ) ) );
		$move = function ( $day ) use ( $id ) { return ZDZ_Test_RpSigns::press( 'rest_move', array( 'id' => $id, 'day' => $day ) ); };
		$r    = $move( '2026-01-09' );
		$this->assertSame( 'Moved to Fri, Jan 9, 9 am.', $r['line'] );
		$this->assertSame( array( '2026-01-09 09:00:00', '2026-02-06 09:00:00' ), array( ZRP_Mkt::get( $id )['plan_at'], ZRP_Mkt::get( $id )['plan_due'] ) );
		$this->assertSame( 'Moved to Fri, Jan 9, 9 am.', $move( '2026-01-09' )['line'], 'the same day again is no failure' );
		$this->assertSame( 'Moved to today 5 pm.', $move( '2026-01-05' )['line'], 'it is four: today, at the next hour' );
		ZDZ_Test_Rpl::at( '2026-01-05 17:00:00' );
		foreach ( array( '2026-01-05', '2026-01-04', '2026-01-13', '2026-02-30', '' ) as $no ) {
			$this->refused( 'day', 400, $move( $no ) );
		}
		ZDZ_Test_Rpl::be( self::BO );
		$this->refused( 'not_found', 404, $move( '2026-01-09' ) );
	}

	public function test_called_off_its_signs_are_free_again(): void {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 0, 0 ), array( 0, 500 ) ) );
		$this->assertSame( array( 2, 1 ), array( ZRP_Signs::stock( 'corner' )['planned'], ZRP_Signs::stock( 'corner' )['free'] ) );
		$this->assertCount( 2, ZRP_Sign_Find::ours() );
		$r = ZDZ_Test_RpSigns::press( 'rest_cancel', array( 'id' => $id ) );
		$this->assertSame( 'Called off: the signs are free again.', $r['line'] );
		$this->assertSame( array( 0, 3 ), array( ZRP_Signs::stock( 'corner' )['planned'], ZRP_Signs::stock( 'corner' )['free'] ) );
		ZRP_Sign_Find::$ours = null;
		$this->assertSame( array(), ZRP_Sign_Find::ours() );
	}

	/* ── what counts as ours ───────────────────────────────────────────────────── */

	public function test_our_signs_are_those_that_stand_are_booked_or_stood_lately(): void {
		$a = ZDZ_Test_RpSigns::drop( self::ANN, array( array( 0, 0 ) ) );
		$b = ZDZ_Test_RpSigns::drop( self::ANN, array( array( 1000, 0 ) ) );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_signs SET state = 'back' WHERE placement_id = " . $b );
		ZDZ_Test_RpSigns::pins( self::BO, array( array( 2000, 0 ) ) );
		$see = function () {
			ZRP_Sign_Find::$ours = null;
			return array_map( function ( $o ) { return array( (int) round( ( $o['p'][1] - ZDZ_Test_RpSigns::LNG ) * 111320 * cos( deg2rad( ZDZ_Test_RpSigns::LAT ) ) ), $o['now'] ); }, ZRP_Sign_Find::ours() );
		};
		$this->assertEqualsCanonicalizing( array( array( 0, true ), array( 1000, false ), array( 2000, true ) ), $see() );
		ZDZ_Test_Rpl::later( 31 * 86400 );
		$this->assertEqualsCanonicalizing( array( array( 0, true ), array( 2000, true ) ), $see(), 'a month after it was placed, the one picked up counts no more' );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_placements SET state = 'undone' WHERE id = " . $a );
		$this->assertSame( array( array( 2000, true ) ), $see() );
	}

	/* ── the step ──────────────────────────────────────────────────────────────── */

	private function step( $uid = self::ANN ): ?array {
		ZDZ_Test_Rpl::be( $uid );
		$all = array_values( array_filter( ZRP_Mkt::filter_my_next( array(), $uid ), function ( $x ) { return 0 === strpos( $x['key'], 'mkt:' ); } ) );
		return $all[0] ?? null;
	}

	public function test_its_step_is_there_from_the_evening_before(): void {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 0, 0 ), array( 200, 0, 'home' => ZDZ_Test_RpSigns::HOME_A ), array( 0, 500 ) ), array( 'booked_by' => self::OFFICE, 'plan_where' => 'Example Rd & Model Pkwy +2 more' ) );
		$this->assertNull( $this->step(), 'four in the afternoon the day before' );
		ZDZ_Test_Rpl::at( '2026-01-05 17:00:00' );
		$s = $this->step();
		$this->assertSame( array( 'mkt:' . $id, 'signs_place', 'Place 3 signs · ask 1 homeowner first', false ), array( $s['key'], $s['step'], $s['label'], $s['overdue'] ) );
		$this->assertSame( 'Tue, Jan 6, 9 am · Example Rd & Model Pkwy +2 more, Exampleton', $s['why'] );
		$this->assertSame( array( 'id' => '', 'code' => 'Yard signs', 'customer' => 'Yard signs · Example Rd & Model Pkwy +2 more, Exampleton', 'city' => 'Exampleton' ), $s['project'] );
		$this->assertSame( array( 'app' => 'route-planner', 'options' => array( 'mkt' => $id, 'do' => 'drop' ), 'label' => 'Start' ), $s['start'] );
		$this->assertNull( $this->step( self::OFFICE ), 'the person placing them alone' );
		ZDZ_Test_Rpl::at( '2026-01-07 08:00:00' );
		$s = $this->step();
		$this->assertTrue( $s['overdue'] );
		$this->assertStringEndsWith( 'didn\'t happen? Start, move it or call it off', $s['why'] );
	}

	public function test_started_it_asks_for_the_rest_and_from_the_evening_to_finish(): void {
		$id = $this->placing( array( array( 0, 0 ), array( 200, 0, 'home' => ZDZ_Test_RpSigns::HOME_A ), array( 0, 500, 'where' => 'Example Rd & Second Ct' ) ) );
		$s  = $this->step();
		$this->assertSame( array( 'Place 3 signs', 'Next: Example Rd & Model Pkwy, Exampleton · ask 1 homeowner first' ), array( $s['label'], $s['why'] ) );
		$this->shoot( $id, 0, 0 );
		$s = $this->step();
		$this->assertSame( array( 'Place the other 2 signs', 'Next: Near Sample Ave, Exampleton (ask the homeowner first) · ask 1 homeowner first', false ), array( $s['label'], $s['why'], $s['overdue'] ) );
		ZDZ_Test_Rpl::at( '2026-01-06 17:59:00' );
		$this->assertFalse( ZRP_Sign_Find::evening_passed( ZRP_Mkt::get( $id ) ) );
		ZDZ_Test_Rpl::at( '2026-01-06 18:00:00' );
		$s = $this->step();
		$this->assertSame( array( '1 of 3 signs placed', true ), array( $s['label'], $s['overdue'] ) );
		$this->assertStringStartsWith( 'Place the rest or leave them off · next: ', $s['why'] );
		$this->assertTrue( ZDZ_Test_Rpl::item( $id )['left_off'] );
	}

	public function test_a_drop_started_a_day_late_has_that_day(): void {
		$id = ZDZ_Test_RpSigns::pins( self::ANN, array( array( 0, 0 ) ) );
		ZDZ_Test_Rpl::at( '2026-01-07 10:00:00' );
		ZDZ_Test_RpSigns::started( self::ANN, $id );
		$this->assertFalse( ZRP_Sign_Find::evening_passed( ZRP_Mkt::get( $id ) ) );
		ZDZ_Test_Rpl::at( '2026-01-07 18:00:00' );
		$this->assertTrue( ZRP_Sign_Find::evening_passed( ZRP_Mkt::get( $id ) ) );
	}

	/* ── what a business sets ──────────────────────────────────────────────────── */

	public function test_the_hours_distances_and_weights_are_the_businesss_own_within_reason(): void {
		$this->assertSame( array( 'start' => 9, 'last' => 17, 'evening' => 18 ), ZRP_Sign_Find::hours() );
		$this->assertSame( array( '2026-01-06', 9 ), ZRP_Sign_Find::day_for( '', '2026-01-05', 8 ) );
		$this->assertSame( array( '2026-01-05', 9 ), ZRP_Sign_Find::day_for( '2026-01-05', '2026-01-05', 6 ) );
		$this->assertSame( array( '2026-01-05', 17 ), ZRP_Sign_Find::day_for( '2026-01-05', '2026-01-05', 16 ) );
		$this->assertSame( array( '2026-01-06', 9 ), ZRP_Sign_Find::day_for( '2026-01-05', '2026-01-05', 17 ), 'too late today: tomorrow' );
		$this->assertSame( array( '2026-01-12', 9 ), ZRP_Sign_Find::day_for( '2026-01-12', '2026-01-05', 17 ) );
		$this->assertSame( array( '2026-01-06', 9 ), ZRP_Sign_Find::day_for( '2026-01-13', '2026-01-05', 17 ), 'eight days on is no day to book' );

		ZDZ_Test_Rpl::filter( 'zrp_sign_hours', function ( $h ) { return array( 'start' => 7, 'last' => 3, 'evening' => 'late' ); } );
		$this->assertSame( array( 'start' => 7, 'last' => 8, 'evening' => 18 ), ZRP_Sign_Find::hours() );
		ZDZ_Test_Rpl::filter( 'zrp_sign_hours', function () { return 'no'; } );
		$this->assertSame( 9, ZRP_Sign_Find::hours()['start'] );

		$this->assertSame( array( 10.0, 250.0 ), array( ZRP_Sign_Find::metres( 'in' ), ZRP_Sign_Find::metres( 'home_near' ) ) );
		ZDZ_Test_Rpl::filter( 'zrp_sign_metres', function ( $m ) { return array( 'in' => 0, 'home_near' => 99999, 'curb' => 'x' ); } );
		$this->assertSame( array( 1.0, 5000.0, 7.5 ), array( ZRP_Sign_Find::metres( 'in' ), ZRP_Sign_Find::metres( 'home_near' ), ZRP_Sign_Find::metres( 'curb' ) ) );

		ZDZ_Test_Rpl::filter( 'zrp_sign_weights', function ( $w ) { return array( 'homes' => 1, 'stop' => -5 ); } );
		$w = ZRP_Sign_Find::weights();
		$this->assertSame( array( 1.0, 0.0, 20.0 ), array( $w['homes'], $w['stop'], $w['fit'] ) );
	}

	public function test_the_spacing_is_a_setting_held_between_its_limits(): void {
		$this->assertSame( 300, ZRP_Sign_Find::spread() );
		foreach ( array( '450' => 450, '20' => 100, '99999' => 2000, 'far' => 300 ) as $typed => $m ) {
			$this->assertSame( $m, ZRP_Sign_Find::clean_settings( array( 'sign_spread_m' => $typed ) )['sign_spread_m'] );
		}
		$this->assertSame( array( 'other' => 1, 'sign_spread_m' => 300 ), ZRP_Sign_Find::default_settings( array( 'other' => 1 ) ) );
	}

	public function test_words(): void {
		$this->assertSame( array( '1 week', '4 weeks', '1 day', '10 days', '1 day' ), array_map( array( 'ZRP_Sign_Find', 'stay_words' ), array( 7, 28, 1, 10, 0 ) ) );
		$this->assertSame( array( '', ' · ask 1 homeowner first', ' · ask 3 homeowners first' ), array_map( array( 'ZRP_Sign_Find', 'ask_words' ), array( 0, 1, 3 ) ) );
		$this->assertSame( 'Do it · Tue, Jan 6, 9 am · 4 signs + 1 home to ask', ZRP_Sign_Find::do_it_words( 'Tue, Jan 6, 9 am', 4, 1 ) );
		$this->assertSame( 'Do it · Tue, Jan 6, 9 am · 2 homes to ask', ZRP_Sign_Find::do_it_words( 'Tue, Jan 6, 9 am', 0, 2 ) );
		$this->assertSame( 'Do it · Tue, Jan 6, 9 am · 0 signs', ZRP_Sign_Find::do_it_words( 'Tue, Jan 6, 9 am', 0, 0 ) );
	}
}
