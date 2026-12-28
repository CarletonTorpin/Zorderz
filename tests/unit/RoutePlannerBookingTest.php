<?php
/**
 * Route Planner: a trailer booked ahead.
 *
 *   - One trailer, one place: a booking may not overlap another, nor a parking that still holds the trailer.
 *   - Dropped off, a booking becomes a log like any other, only for whoever places it, only near its day, and never while
 *     the trailer stands somewhere else.
 *   - Moved or called off by the person it is for, whoever booked it, or the admin tier; called off is kept, with who.
 *   - Who may be told whose a trailer is, and where, goes by tier; where one was left after a pick-up is never said.
 *   - A trailer is called what the business wrote, and a business with none is told so.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-signs.php';

final class RoutePlannerBookingTest extends TestCase {

	const ANN    = ZDZ_Test_RpSigns::ANN;
	const BO     = ZDZ_Test_RpSigns::BO;
	const OWNER  = ZDZ_Test_RpSigns::OWNER;
	const OFFICE = ZDZ_Test_RpSigns::OFFICE;
	const TECH   = ZDZ_Test_RpSigns::TECH;

	/* Now is Monday, January 5, 4 pm. */
	const TUE = '2026-01-06 09:00:00';
	const WED = '2026-01-07 09:00:00';
	const THU = '2026-01-08 09:00:00';
	const FRI = '2026-01-09 09:00:00';

	protected function setUp(): void { ZDZ_Test_RpSigns::open(); }
	protected function tearDown(): void {
		$this->assertSame( array(), ZDZ_Test_RpSigns::held(), 'no lock is kept after an answer' );
		ZDZ_Test_RpSigns::close();
	}

	private function refused( $code, $status, $r ): void {
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array( $code, $status ), array( $r->get_error_code(), $r->get_error_data()['status'] ) );
		$this->assertNotSame( '', $r->get_error_message() );
	}

	private function ts( $utc ): int { return ZRP_Mkt::ts( $utc ); }
	private function clash( $key, $from, $to, $not = 0, $before = 0 ): int { return (int) ( ZRP_Book::clash( $key, $this->ts( $from ), $this->ts( $to ), $not, $before )['id'] ?? 0 ); }

	/* ── one trailer, one place ────────────────────────────────────────────────── */

	public function test_a_booking_holds_its_trailer_and_no_other(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
		$this->assertSame( $id, $this->clash( 'big', self::WED, self::FRI ) );
		$this->assertSame( 0, $this->clash( 'demo', self::WED, self::FRI ), 'another trailer is free' );
		$this->assertSame( 0, $this->clash( 'big', self::THU, self::FRI ), 'back at nine, out again at nine' );
		$this->assertSame( 0, $this->clash( 'big', '2026-01-05 10:00:00', self::TUE ) );
		$this->assertSame( 0, $this->clash( 'big', self::WED, self::FRI, $id ), 'the booking being moved never stands in its own way' );
		$this->assertSame( 0, $this->clash( 'big', self::WED, self::FRI, 0, $id ), 'and only an earlier one counts after a write' );
		$two = ZDZ_Test_RpSigns::booking( self::BO, 'big', self::WED, self::FRI );
		$this->assertSame( $id, $this->clash( 'big', self::WED, self::FRI, $two, $two ), 'two that met: the lower id stands' );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->assertTrue( ZDZ_Test_RpSigns::press( 'rest_cancel', array( 'id' => $id ) )['ok'] );
		$this->assertSame( $two, $this->clash( 'big', self::TUE, self::THU ), 'one called off holds nothing' );
	}

	public function test_a_parking_holds_its_trailer_for_as_long_as_it_is_out(): void {
		$id = ZDZ_Test_RpSigns::parked( self::ANN, 0, 0 );
		$this->assertSame( $id, $this->clash( 'big', self::TUE, self::WED ), 'until it is due back' );
		$this->assertSame( 0, $this->clash( 'big', '2026-01-07 16:00:00', self::THU ) );
		ZDZ_Test_Rpl::at( '2026-01-12 16:00:00' );
		$this->assertSame( $id, $this->clash( 'big', '2026-01-12 15:00:00', '2026-01-13 09:00:00' ), 'overdue: until it is back' );
		$this->assertSame( 0, $this->clash( 'big', '2026-01-12 17:00:00', '2026-01-13 09:00:00' ), 'but a booking for later may be made' );
		ZDZ_Test_Rpl::be( self::ANN );
		ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => $id ) );
		ZDZ_Test_Rpl::later( 60 );
		$this->assertSame( 0, $this->clash( 'big', '2026-01-12 16:00:30', '2026-01-13 09:00:00' ), 'picked up, its photo still to come: free' );
	}

	public function test_a_log_never_proven_holds_its_trailer_two_days_and_a_dropped_booking_its_stay(): void {
		$it = ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$this->assertSame( $it['id'], $this->clash( 'big', '2026-01-07 09:00:00', self::THU ) );
		ZDZ_Test_Rpl::at( '2026-01-07 16:00:00' );
		$this->assertSame( 0, $this->clash( 'big', '2026-01-07 09:00:00', self::THU ), 'after two days it holds nothing' );
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'demo', '2026-01-07 15:00:00', '2026-01-11 15:00:00' );
		$this->assertTrue( isset( ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) )['camera'] ) );
		$this->assertSame( $id, $this->clash( 'demo', '2026-01-11 09:00:00', '2026-01-11 12:00:00' ), 'its four booked days, with no photo yet' );
	}

	public function test_a_day_the_clocks_change_or_a_booking_with_no_time_breaks_nothing(): void {
		$this->assertNull( ZRP_Book::window( array( 'state' => 'planned', 'plan_at' => null, 'plan_due' => null ) ) );
		$this->assertNull( ZRP_Book::window( array( 'state' => 'planned', 'plan_at' => self::WED, 'plan_due' => self::TUE ) ) );
		$this->assertNull( ZRP_Book::window( array( 'state' => 'back' ) ) );
		$this->assertNull( ZRP_Book::window( array( 'state' => 'undone' ) ) );
	}

	/* ── said to whom ──────────────────────────────────────────────────────────── */

	public function test_why_a_trailer_is_not_free_goes_by_who_asks(): void {
		$b = ZRP_Mkt::get( ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU ) );
		$this->assertSame( 'Big trailer is booked Tue, Jan 6, 9 am to Thu, Jan 8, 9 am (AE).', ZRP_Book::clash_words( $b, 'big', self::BO ) );
		$this->assertSame( 'Big trailer is booked then.', ZRP_Book::clash_words( $b, 'big', self::TECH ), 'the viewer tier: not whose, not when' );
		ZDZ_Test_Rpl::roads();
		$o = ZRP_Mkt::get( ZDZ_Test_RpSigns::parked( self::BO, -10, 55, array( 'trailer' => 'demo' ) ) );
		$this->assertSame( 'Demo trailer is out at Example Pkwy & Model Rd until Wed, Jan 7, 4 pm (BS).', ZRP_Book::clash_words( $o, 'demo', self::OWNER ) );
		$this->assertSame( 'Demo trailer is out then.', ZRP_Book::clash_words( $o, 'demo', self::TECH ) );
		$this->assertStringContainsString( '(BS)', ZRP_Book::clash_words( $o, 'demo', self::BO ), 'their own, always' );
		ZDZ_Test_Rpl::set( 'mkt_trailers', array( 'big' => array( 'name' => 'THE Rig 2', 'active' => 1 ) ) );
		$this->assertStringStartsWith( 'THE Rig 2 is booked', ZRP_Book::clash_words( $b, 'big', self::BO ), 'a name exactly as it was written' );
		$this->assertStringStartsWith( 'Trailer is out', ZRP_Book::clash_words( $o, 'demo', self::BO ), 'one no longer on the list' );
	}

	public function test_trailers_now_by_tier(): void {
		ZDZ_Test_Rpl::roads();
		$id = ZDZ_Test_RpSigns::parked( self::ANN, -10, 55 );
		ZDZ_Test_RpSigns::booking( self::ANN, 'demo', self::TUE, self::THU );
		$now = function ( $uid ) { return array_column( ZRP_Book::now_for( $uid ), null, 'key' ); };
		$this->assertSame( array( 'big', 'demo' ), array_map( 'strval', array_keys( $now( self::OWNER ) ) ), 'the ones that are on' );
		foreach ( array( self::OWNER, self::BO, self::ANN ) as $staff ) {
			$a = $now( $staff );
			$this->assertSame( array( 'out', 'AE', 'Example Pkwy & Model Rd' ), array( $a['big']['state'], $a['big']['who'], $a['big']['where'] ) );
			$this->assertSame( array( 'booked', 'Tue, Jan 6, 9 am' ), array( $a['demo']['state'], $a['demo']['next']['at'] ) );
		}
		$v = $now( self::TECH );
		$this->assertSame( array( 'out', '', '' ), array( $v['big']['state'], $v['big']['who'], $v['big']['since'] ), 'the viewer tier: that it stands there, not whose' );
		$this->assertArrayNotHasKey( 'where', $v['big'] );
		$this->assertNotNull( $v['big']['pin'] );
		$this->assertSame( array( 'back', null ), array( $v['demo']['state'], $v['demo']['next'] ), 'and nothing of a booking' );
		ZDZ_Test_Rpl::be( self::ANN );
		ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => $id ) );
		$this->assertSame( array( 'moving', null ), array( $now( self::BO )['big']['state'], $now( self::BO )['big']['pin'] ), 'picked up: never where it went' );
		$this->assertSame( 'away', $now( self::TECH )['big']['state'] );
		foreach ( array( 0, ZDZ_Test_RpSigns::DEVICE, ZDZ_Test_RpSigns::PV ) as $none ) {
			$this->assertSame( array( '', array() ), array( ZRP_Book::tier( $none ), ZRP_Book::now_for( $none ) ) );
		}
		$this->assertSame( array( 'admin', 'staff', 'staff', 'viewer' ), array_map( array( 'ZRP_Book', 'tier' ), array( self::OWNER, self::ANN, self::OFFICE, self::TECH ) ) );
	}

	public function test_who_may_book_for_others(): void {
		foreach ( array( self::OWNER => true, self::ANN => true, self::OFFICE => true, self::TECH => false, ZDZ_Test_RpSigns::DEVICE => false, ZDZ_Test_RpSigns::PV => false, 0 => false ) as $uid => $may ) {
			$this->assertSame( $may, ZRP_Book::may_book_for_others( $uid ), "person $uid" );
		}
		ZDZ_Test_Rpl::filter( 'zrp_booker_roles', function () { return array( 'zdz_tech' ); } );
		$this->assertSame( array( false, true, true ), array( ZRP_Book::may_book_for_others( self::ANN ), ZRP_Book::may_book_for_others( self::TECH ), ZRP_Book::may_book_for_others( self::OWNER ) ), 'a business sets its own' );
		ZDZ_Test_Rpl::filter( 'zrp_booker_roles', function () { return 'zdz_sales'; } );
		$this->assertFalse( ZRP_Book::may_book_for_others( self::ANN ), 'an answer that is no list opens it to nobody' );
	}

	public function test_what_the_page_needs_to_book(): void {
		$GLOBALS['zdz_test_user_meta'][ self::ANN ][ ZRP_Mkt::META_TR ] = 'demo';
		$o = ZRP_Book::options( self::ANN );
		$this->assertSame( array( 1, array( array( 'key' => 'big', 'name' => 'Big trailer' ), array( 'key' => 'demo', 'name' => 'Demo trailer' ) ), 'demo', 1 ), array( $o['on'], $o['trailers'], $o['trailer'], $o['tow'] ) );
		$who = array_column( $o['people'], 'who', 'id' );
		$this->assertSame( 'CO', $who[ self::OFFICE ] );
		$this->assertArrayNotHasKey( ZDZ_Test_RpSigns::DEVICE, $who );
		$this->assertArrayNotHasKey( ZDZ_Test_RpSigns::PV, $who );
		$this->assertSame( array(), ZRP_Book::options( self::TECH )['people'], 'one who books only for themselves is given no names' );
		ZDZ_Test_Rpl::set( 'mkt_trailers', array() );
		$this->assertSame( array( 'on' => 0 ), ZRP_Book::options( self::OWNER ), 'a business with no trailers' );
		$this->assertSame( array(), ZRP_Book::now_for( self::OWNER ) );
	}

	/* ── what a booking looks like ─────────────────────────────────────────────── */

	public function test_a_booking_is_in_coming_up_and_counts_as_nothing_out(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::THU, '2026-01-10 09:00:00', array( 'booked_by' => self::OFFICE ) );
		$it = ZDZ_Test_Rpl::item( $id );
		$this->assertSame( array( 'planned', 'coming', 'Big trailer', 'Example Pkwy & Model Rd', 'Exampleton', '2026-01-08T09:00', '2026-01-10T09:00' ), array( $it['status'], $it['section'], $it['title'], $it['where'], $it['city'], $it['placed_at'], $it['due_at'] ) );
		$this->assertSame( 'Booked by CO · back Sat, Jan 10, 9 am', $it['line'] );
		$this->assertSame( array( 'do' => 'open', 'label' => 'Move or call it off', 'role' => '' ), $it['next'], 'too early to drop off' );
		$this->assertSame( array( 'undo' => true, 'drop' => false, 'move' => true, 'cancel' => true ), array_intersect_key( $it['can'], array( 'undo' => 1, 'drop' => 1, 'move' => 1, 'cancel' => 1 ) ) );
		$this->assertSame( array( 'by' => 'CO', 'for' => 'AE', 'at' => 'today 4 pm', 'day' => '2026-01-08' ), $it['booked'] );
		$list = ZRP_Mkt::listing( self::ANN );
		$this->assertSame( array( 'trailers_out' => 0, 'signs_out' => 0, 'to_finish' => 0, 'overdue' => 0 ), $list['week'] );
		$this->assertSame( array( $id ), array_column( ZRP_Mkt::listing( self::OFFICE )['items'], 'id' ), 'whoever booked it sees it too' );
		$this->assertSame( array(), ZRP_Mkt::listing( self::BO )['items'] );
		$this->assertSame( array(), ZRP_Mkt::filter_here( array(), array( 'lat' => 40.0, 'lng' => -90.0 ) ), 'nothing stands there yet' );
		$this->assertSame( array(), ZRP_Mkt::filter_where( null, self::ANN, 'trailer:' . $id )['spans'], 'so no photo or note is filed by it' );
	}

	public function test_from_a_day_before_it_can_be_dropped_off_and_a_missed_one_says_so(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
		$this->assertSame( array( 'do' => 'drop', 'label' => 'Drop it off', 'role' => 'start' ), ZDZ_Test_Rpl::item( $id )['next'] );
		$this->assertTrue( ZDZ_Test_Rpl::item( $id )['can']['drop'] );
		$this->assertFalse( ZDZ_Test_Rpl::item( $id, self::OFFICE )['can']['drop'] );
		ZDZ_Test_Rpl::at( '2026-01-07 08:00:00' );
		$it = ZDZ_Test_Rpl::item( $id );
		$this->assertSame( array( true, 'Didn\'t happen? Drop it off, move it or call it off.' ), array( $it['overdue'], $it['line'] ) );
	}

	public function test_a_booked_drop_of_signs_says_how_many(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, '', self::TUE, self::FRI, array( 'kind' => 'signs', 'design' => 'corner' ) );
		$it = ZDZ_Test_Rpl::item( $id );
		$this->assertStringStartsWith( 'Booked · ', $it['line'] );
		$this->assertStringContainsString( '0 signs', $it['line'] );
		$this->assertSame( array( 'Corner sign', 'Yard signs', 'Start' ), array( $it['design_name'], $it['title'], $it['next']['label'] ) );
		$this->assertSame( 'up to Fri, Jan 9', $it['due'] );
	}

	/* ── My next ───────────────────────────────────────────────────────────────── */

	public function test_the_drop_off_is_a_next_step_from_the_evening_before(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU, array( 'booked_by' => self::OFFICE ) );
		$this->assertSame( array(), ZRP_Mkt::filter_my_next( array(), self::ANN ), 'not yet, at four' );
		ZDZ_Test_Rpl::at( '2026-01-05 17:00:00' );
		$d = ZRP_Mkt::filter_my_next( array(), self::ANN );
		$this->assertCount( 1, $d );
		$this->assertSame( array( 'mkt:' . $id, 'trailer_drop', 'Drop off Big trailer', 'Tue, Jan 6, 9 am · Example Pkwy & Model Rd, Exampleton', '2026-01-06 09:00:00', '2026-01-06', false ), array( $d[0]['key'], $d[0]['step'], $d[0]['label'], $d[0]['why'], $d[0]['when'], $d[0]['due_by'], $d[0]['overdue'] ) );
		$this->assertSame( '', $d[0]['project']['id'], 'no Project behind it' );
		$this->assertSame( array( 'app' => 'route-planner', 'options' => array( 'mkt' => $id, 'do' => 'drop' ), 'label' => 'Drop it off' ), $d[0]['start'] );
		$this->assertSame( array(), ZRP_Mkt::filter_my_next( array(), self::OFFICE ), 'the person who booked it for her has no step' );
		$this->assertContains( 'trailer_drop', ZRP_Mkt::filter_group_steps( array() ) );
		ZDZ_Test_Rpl::at( '2026-01-07 09:00:00' );
		$d = ZRP_Mkt::filter_my_next( array(), self::ANN );
		$this->assertTrue( $d[0]['overdue'] );
		$this->assertStringContainsString( 'didn\'t happen?', $d[0]['why'] );
	}

	public function test_the_step_says_when_the_trailer_still_stands_somewhere(): void {
		ZDZ_Test_Rpl::roads();
		$out = ZDZ_Test_RpSigns::parked( self::BO, -10, 55 );
		ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
		ZDZ_Test_RpSigns::booking( self::TECH, 'big', self::TUE, self::THU );
		ZDZ_Test_Rpl::at( '2026-01-05 18:00:00' );
		$this->assertStringContainsString( 'still out at Example Pkwy & Model Rd: it has to be picked up first', ZRP_Mkt::filter_my_next( array(), self::ANN )[0]['why'] );
		$this->assertStringContainsString( 'still out elsewhere: it has to be picked up first', ZRP_Mkt::filter_my_next( array(), self::TECH )[0]['why'], 'the viewer tier is not told where' );
		$this->assertSame( $out, (int) ZRP_Book::out_elsewhere( array( 'id' => 0, 'trailer' => 'big' ) )['id'] );
		$this->assertNull( ZRP_Book::out_elsewhere( array( 'id' => $out, 'trailer' => 'big' ) ) );
	}

	/* ── Drop it off ───────────────────────────────────────────────────────────── */

	public function test_dropped_off_it_is_a_log_like_any_other_with_its_history(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
		ZDZ_Test_Rpl::later( 3600 );
		ZDZ_Test_Rpl::be( self::ANN );
		$r = ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) );
		$this->assertSame( array( 'app' => 'route-planner', 'kind' => 'trailer_start', 'ref' => 'p' . $id ), $r['camera'] );
		$this->assertSame( 'Big trailer: take the photo where it stands.', $r['line'] );
		$this->assertSame( array( 'incomplete', 'now' ), array( $r['item']['status'], $r['item']['section'] ) );
		$this->assertSame( array( 'out', '2026-01-05 17:00:00', null ), array( ZRP_Mkt::get( $id )['state'], ZRP_Mkt::get( $id )['created_at'], ZRP_Mkt::get( $id )['lat'] ), 'no place until its photo' );
		$again = ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) );
		$this->assertSame( array( $id, $r['camera'], '' ), array( $again['item']['id'], $again['camera'], $again['line'] ), 'pressed twice: the same log, the camera again' );
		$at = ZDZ_Test_RpSigns::at( 400, 0 );
		ZDZ_Test_Rpl::shoot( self::ANN, $id, 'trailer_start', $at[0], $at[1] );
		$it = ZDZ_Test_Rpl::item( $id );
		$this->assertSame( array( 'out', 400 ), array( $it['status'], $it['off_plan_m'] ) );
		$this->assertStringContainsString( 'from the booked spot', $it['line'], 'said, never refused' );
		$this->assertSame( '2026-01-07T17:00', $it['due_at'], 'its booked stay, from when it was really placed' );
		$this->assertNull( ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) )['camera'], 'nothing left to photograph' );
		$this->assertSame( array( 'dropped_off', 'photo' ), array_map( function ( $l ) { return explode( ' ', $l )[0]; }, ZDZ_Test_Rpl::history( $id ) ) );
	}

	public function test_who_drops_it_off_and_when(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::THU, self::FRI, array( 'booked_by' => self::OFFICE ) );
		foreach ( array( self::ANN => array( 'early', 409 ), self::OFFICE => array( 'not_yours', 403 ), self::BO => array( 'not_found', 404 ) ) as $uid => $no ) {
			ZDZ_Test_Rpl::be( $uid );
			$this->refused( $no[0], $no[1], ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) ) );
		}
		ZDZ_Test_Rpl::at( '2026-01-07 10:00:00' );
		$other = ZDZ_Test_RpSigns::parked( self::BO, 0, 0 );
		ZDZ_Test_Rpl::be( self::ANN );
		$no = ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) );
		$this->refused( 'still_out', 409, $no );
		$this->assertSame( $other, $no->get_error_data()['other'] );
		ZDZ_Test_Rpl::be( self::BO );
		ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => $other ) );
		ZDZ_Test_Rpl::later( 60 );
		ZDZ_Test_Rpl::set( 'mkt_trailers', array( 'big' => array( 'name' => 'Big trailer', 'active' => 0 ), 'demo' => array( 'name' => 'Demo trailer', 'active' => 1 ) ) );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->refused( 'not_this_trailer', 409, ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) ) );
		$this->assertSame( 'planned', ZRP_Mkt::get( $id )['state'] );
		ZDZ_Test_Rpl::set( 'mkt_trailers', array( 'big' => array( 'name' => 'Big trailer', 'active' => 1 ) ) );
		ZDZ_Test_Rpl::be( self::OWNER );
		$this->assertSame( 'incomplete', ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) )['item']['status'], 'an owner may, for her' );
		$this->assertSame( (string) self::ANN, ZRP_Mkt::get( $id )['user_id'] );
	}

	public function test_a_booking_that_changed_in_the_same_moment_is_not_dropped_off(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
		$p  = ZRP_Mkt::get( $id );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_placements SET state = 'undone' WHERE id = $id" );
		$this->refused( 'changed', 409, ZRP_Book::drop_now( $p, self::ANN ) );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_placements SET state = 'out' WHERE id = $id" );
		$this->assertSame( 'out', ZRP_Book::drop_now( $p, self::ANN )['state'], 'a second press finds it out' );
		$this->refused( 'changed', 409, ZRP_Book::drop_now( $p, self::ANN, true ) );
		$this->refused( 'not_booked', 409, ZRP_Book::drop_now( ZRP_Mkt::get( $id ), self::ANN ) );
	}

	public function test_undone_it_goes_back_to_booked_unless_someone_took_the_days(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
		ZDZ_Test_Rpl::be( self::ANN );
		ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) );
		$r = ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => $id ) );
		$this->assertSame( array( 'planned', 'Back to booked. Drop it off when you are there.' ), array( $r['item']['status'], $r['line'] ) );
		ZDZ_Test_RpSigns::press( 'rest_drop', array( 'id' => $id ) );
		ZDZ_Test_RpSigns::booking( self::BO, 'big', self::WED, self::THU );
		$this->refused( 'booked', 409, ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => $id ) ) );
		$this->assertSame( 'out', ZRP_Mkt::get( $id )['state'], 'so it stays dropped off' );
	}

	public function test_a_parking_is_due_back_before_the_next_booking_of_its_trailer(): void {
		ZDZ_Test_RpSigns::booking( self::BO, 'big', self::TUE, self::THU );
		$id = ZDZ_Test_RpSigns::parked( self::ANN, 0, 0 );
		$this->assertSame( array( self::TUE, 'next booking' ), array( ZRP_Mkt::get( $id )['due_at'], ZRP_Mkt::get( $id )['due_why'] ) );
		$this->assertSame( array( 5, 'last' ), ZRP_Book::cap_due( array( 'kind' => 'signs' ), 1, 5, 'last' ), 'a drop of signs is not capped' );
		ZDZ_Test_Rpl::at( '2026-01-20 09:00:00' );
		$row = array( 'id' => 99, 'kind' => 'trailer', 'trailer' => 'big' );
		$due = $this->ts( '2026-01-22 09:00:00' );
		$this->assertSame( array( $due, 'default' ), ZRP_Book::cap_due( $row, $this->ts( '2026-01-05 09:00:00' ), $due, 'default' ), 'a booking already missed caps nothing' );
	}

	/* ── Call it off, and change ───────────────────────────────────────────────── */

	public function test_called_off_is_kept_with_who_and_when(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU, array( 'booked_by' => self::OFFICE ) );
		ZDZ_Test_Rpl::be( self::BO );
		$this->refused( 'not_found', 404, ZDZ_Test_RpSigns::press( 'rest_cancel', array( 'id' => $id ) ) );
		ZDZ_Test_Rpl::be( self::OFFICE );
		$r = ZDZ_Test_RpSigns::press( 'rest_cancel', array( 'id' => $id ) );
		$this->assertSame( array( true, 'Called off: Big trailer is free then.' ), array( $r['ok'], $r['line'] ) );
		$p = ZRP_Mkt::get( $id );
		$this->assertSame( array( 'undone', '2026-01-05 16:00:00', (string) self::OFFICE ), array( $p['state'], $p['cancelled_at'], $p['cancelled_by'] ) );
		$this->refused( 'not_found', 404, ZDZ_Test_RpSigns::press( 'rest_cancel', array( 'id' => $id ) ) );
		$this->assertSame( 'called_off hand ' . self::OFFICE . ' 0 0', ZDZ_Test_Rpl::history( $id )[0] );
	}

	public function test_whoever_booked_it_may_change_it_only_while_they_book_for_others(): void {
		$p = ZRP_Mkt::get( ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU, array( 'booked_by' => self::OFFICE ) ) );
		$this->assertSame( array( true, true, true, false ), array_map( function ( $u ) use ( $p ) { return ZRP_Book::may_plan( $p, $u ); }, array( self::ANN, self::OFFICE, self::OWNER, self::BO ) ) );
		$GLOBALS['zdz_test_user_roles'][ self::OFFICE ] = array( 'zdz_tech' );
		$this->assertFalse( ZRP_Book::may_plan( $p, self::OFFICE ) );
		$this->assertFalse( ZRP_Book::may_plan( array( 'state' => 'out' ) + $p, self::ANN ) );
	}

	public function test_a_booking_moves_to_another_trailer_only_when_that_one_is_free(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
		ZDZ_Test_RpSigns::booking( self::BO, 'demo', self::WED, self::FRI );
		ZDZ_Test_Rpl::be( self::ANN );
		$no = ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => $id, 'trailer' => 'demo' ) );
		$this->refused( 'booked', 409, $no );
		$this->assertStringContainsString( 'Demo trailer is booked', $no->get_error_message() );
		$this->assertSame( 'big', ZRP_Mkt::get( $id )['trailer'] );
	}

	public function test_one_booking_press_at_a_time(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
		$this->assertTrue( ZRP_Book::lock( 'trailers' ) );
		$this->assertTrue( ZRP_Book::held( 'trailers' ) );
		ZRP_Book::unlock( 'trailers' );
		$this->assertFalse( ZRP_Book::held( 'trailers' ) );
		$name = '';
		foreach ( $GLOBALS['wpdb']->log as $sql ) {
			$name = preg_match( "/GET_LOCK\( '([^']+)'/", $sql, $m ) ? $m[1] : $name;
		}
		$this->assertLessThanOrEqual( 64, strlen( $name ), 'as long as MySQL lets a lock\'s name be' );
		ZDZ_Test_RpSigns::$taken[ $name ] = true;
		$this->assertFalse( ZRP_Book::lock( 'trailers' ) );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->refused( 'busy', 409, ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => $id, 'trailer' => 'demo' ) ) );
		ZRP_Book::unlock( 'trailers' );
		$GLOBALS['wpdb']->is_mysql = false;
		$this->assertTrue( ZRP_Book::lock( 'trailers' ), 'a database with no such lock carries on' );
		$this->assertFalse( ZRP_Book::held( 'trailers' ) );
	}

	/* ── is a spot fresh ───────────────────────────────────────────────────────── */

	public function test_a_spot_used_lately_or_soon_is_not_fresh(): void {
		$this->assertNull( ZRP_Book::recent_here( 40.0, -90.0 ) );
		ZDZ_Test_RpSigns::parked( self::ANN, 0, 0 );
		ZDZ_Test_Rpl::later( 5 * 86400 );
		$near = ZDZ_Test_RpSigns::at( 250, 0 );
		$far  = ZDZ_Test_RpSigns::at( 350, 0 );
		$this->assertSame( array( 'days' => 5 ), ZRP_Book::recent_here( $near[0], $near[1] ) );
		$this->assertNull( ZRP_Book::recent_here( $far[0], $far[1] ) );
		ZDZ_Test_Rpl::later( 1 );
		ZDZ_Test_RpSigns::booking( self::BO, 'demo', '2026-01-12 09:00:00', '2026-01-13 09:00:00' );
		$this->assertSame( array( 'booked' => 'Mon, Jan 12, 9 am' ), ZRP_Book::recent_here( $near[0], $near[1] ), 'a booking there counts for more' );
		ZDZ_Test_Rpl::later( 40 * 86400 );
		$this->assertNull( ZRP_Book::recent_here( $near[0], $near[1] ), 'a month on, it is fresh again' );
		$this->assertNull( ZRP_Book::recent_here( null, '' ) );
	}

	/* ── days, and what is not there yet ───────────────────────────────────────── */

	public function test_a_day_is_one_of_the_next_seven_on_the_sites_calendar(): void {
		$this->assertSame( '2026-01-05', ZRP_Book::day_in_reach( '2026-01-05', 7 ) );
		$this->assertSame( '2026-01-12', ZRP_Book::day_in_reach( '2026-01-12', 7 ) );
		foreach ( array( '2026-01-04', '2026-01-13', '', 'saturday', '2026-1-6', "2026-01-06\n", '2026-02-30' ) as $bad ) {
			$this->refused( 'day', 400, ZRP_Book::day_in_reach( $bad, 7 ) );
		}
	}

	public function test_a_business_with_no_trailers_is_told_so(): void {
		if ( ! class_exists( 'ZRP_Trailer' ) ) {
			$this->refused( 'not_ready', 503, ZDZ_Test_RpSigns::press( 'rest_book' ) );
			$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU );
			ZDZ_Test_Rpl::be( self::ANN );
			$this->refused( 'not_ready', 503, ZDZ_Test_RpSigns::press( 'rest_move', array( 'id' => $id, 'day' => '2026-01-08' ) ) );
			return;
		}
		ZDZ_Test_Rpl::set( 'mkt_trailers', array() );
		$this->refused( 'no_trailers', 409, ZDZ_Test_RpSigns::press( 'rest_book' ) );
	}

	public function test_the_same_press_and_a_days_bookings_are_counted(): void {
		$id = ZDZ_Test_RpSigns::booking( self::ANN, 'big', self::TUE, self::THU, array( 'client_ref' => 'abcdefgh12345678' ) );
		$this->assertSame( (string) $id, ZRP_Book::same_press( self::ANN, 'abcdefgh12345678' )['id'] );
		$this->assertNull( ZRP_Book::same_press( self::BO, 'abcdefgh12345678' ) );
		$this->assertNull( ZRP_Book::same_press( self::ANN, '' ) );
		$this->assertSame( array( 'abcdefgh12345678', '', '', '' ), array_map( function ( $k ) { return ZRP_Book::press_key( new WP_REST_Request( array( 'client' => $k ) ) ); }, array( 'abcdefgh12345678', 'short', "abcdefgh\n", array( 'x' ) ) ) );
		for ( $i = 0; $i < ZRP_Book::MAX_DAY; $i++ ) {
			$this->assertNull( ZRP_Book::day_room( self::ANN ) );
			ZRP_Book::count_one( self::ANN );
		}
		$this->refused( 'enough', 429, ZRP_Book::day_room( self::ANN ) );
		$this->assertNull( ZRP_Book::day_room( self::BO ) );
	}

	public function test_booking_for_someone_else_is_asked_first(): void {
		$who = function ( $uid, $for ) { return ZRP_Book::who_for( new WP_REST_Request( array( 'for' => $for ) ), $uid ); };
		$this->assertSame( array( self::TECH, self::ANN, self::ANN ), array( $who( self::TECH, null ), $who( self::ANN, '' ), $who( self::OFFICE, self::ANN ) ) );
		$this->refused( 'not_for_others', 403, $who( self::TECH, self::ANN ) );
	}

	/* ── Do it and Move it, with the trailer's own search on the site ───────────── */

	/** A spot's card kept from a search of $uid's, as the search keeps it, its place's rules written by the owner, and a calm week. */
	private function card( $uid = self::ANN, array $more = array(), array $rule = array() ): array {
		ZDZ_Test_RpSigns::needs( $this, 'ZRP_Trailer', 'ZRP_Rules' );
		$this->assertTrue( ZRP_Rules::set_person( 'EX', self::OWNER, $rule + array( 'street' => 'allowed', 'max_hours' => 72, 'overnight' => 'allowed', 'section' => 'Section 1.10', 'url' => 'https://www.exampleton.gov/code' ) ) );
		$GLOBALS['zdz_test_transients']['zrp_tr_search1_cards'] = array( 'uid' => $uid, 'cards' => array( 'a0-11' => $more + array( 'id' => 'a0-11', 'lat' => ZDZ_Test_RpSigns::LAT, 'lng' => ZDZ_Test_RpSigns::LNG, 'where' => 'Example Rd & Model Pkwy', 'jur' => 'EX', 'day' => '2026-01-06', 'start' => 9, 'hours' => 48, 'end' => '2026-01-08 09:00', 'sign' => 'Rug cleaning', 'schools' => false ) ) );
		$this->weather();
		ZDZ_Test_Rpl::be( $uid );
		return array( 'ask' => 'search1', 'card' => 'a0-11' );
	}

	/** The forecast at the spot: calm for a week from Monday, but for the gusts given by day; false: none can be read. */
	private function weather( $gusts = array() ): void {
		$t = array();
		$g = array();
		for ( $h = 0; $h < 8 * 24; $h++ ) {
			$at  = strtotime( '2026-01-05 00:00:00 UTC' ) + $h * 3600;
			$t[] = gmdate( 'Y-m-d\TH:00', $at );
			$g[] = is_array( $gusts ) ? ( $gusts[ gmdate( 'Y-m-d', $at ) ] ?? 8 ) : 8;
		}
		$key = 'zrp_wx_' . md5( ZRP_Weather::cell( ZDZ_Test_RpSigns::LAT, ZDZ_Test_RpSigns::LNG ) );
		if ( false === $gusts ) {
			unset( $GLOBALS['zdz_test_transients'][ $key ] );
			$GLOBALS['zdz_test_transients']['zrp_wx_down'] = 'unreachable';
			return;
		}
		$GLOBALS['zdz_test_transients'][ $key ] = array( 'hourly' => array( 'time' => $t, 'wind_gusts_10m' => $g ), 'daily' => array( 'time' => array() ), 'tz' => 'UTC' );
	}

	private function book( array $card, array $more = array() ) { return ZDZ_Test_RpSigns::press( 'rest_book', $more + $card ); }
	private function rows(): array { return $GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_zrp_placements ORDER BY id', ARRAY_A ); }

	public function test_do_it_books_the_spot_for_the_person_who_pressed(): void {
		$card = $this->card();
		$b    = $this->book( $card, array( 'client' => 'press000001' ) );
		$this->assertIsArray( $b, is_wp_error( $b ) ? $b->get_error_message() : '' );
		$this->assertSame( 'Booked: Big trailer, Tue, Jan 6, 9 am at Example Rd & Model Pkwy. It is on your My next and in Projects, Marketing.', $b['line'] );
		$p = $this->rows()[0];
		$this->assertSame( array( 'trailer', 'big', 'planned', '8', '8', self::TUE, self::THU, 'Example Rd & Model Pkwy', 'EX', 'Exampleton', '48', 'Rug cleaning', null ), array( $p['kind'], $p['trailer'], $p['state'], $p['user_id'], $p['booked_by'], $p['plan_at'], $p['plan_due'], $p['plan_where'], $p['plan_jur'], $p['plan_city'], $p['plan_hours'], $p['promoting'], $p['lat'] ) );
		$this->assertContains( 'booked hand 8 0 0', ZDZ_Test_Rpl::history( (int) $p['id'] ) );
		$again = $this->book( $card, array( 'client' => 'press000001' ) );
		$this->assertSame( array( (int) $p['id'], '' ), array( $again['item']['id'], $again['line'] ) );
		$this->assertCount( 1, $this->rows(), 'the same press sent twice is one booking' );
	}

	public function test_a_busy_trailer_gives_way_to_a_free_one_unless_it_was_asked_for(): void {
		$card = $this->card();
		ZDZ_Test_RpSigns::booking( self::BO, 'big', self::WED, self::FRI );
		$e = $this->book( $card, array( 'trailer' => 'big' ) );
		$this->refused( 'booked', 409, $e );
		$this->assertSame( array( 'key' => 'demo', 'name' => 'Demo trailer' ), $e->get_error_data()['alt'] );
		$this->assertStringEndsWith( 'Demo trailer is free then.', $e->get_error_message() );
		$b = $this->book( $card );
		$this->assertStringContainsString( 'Booked: Demo trailer', $b['line'] );
		$this->assertStringContainsString( 'Big trailer is busy then.', $b['line'] );
		$this->refused( 'booked', 409, $this->book( $card ) );
		$this->refused( 'trailer_off', 409, $this->book( $card, array( 'trailer' => 'old' ) ) );
		$this->refused( 'trailer', 400, $this->book( $card, array( 'trailer' => 'none' ) ) );
	}

	public function test_booked_for_someone_else_and_who_may(): void {
		$card = $this->card( self::OFFICE );
		$b    = $this->book( $card, array( 'for' => self::ANN, 'trailer' => 'big' ) );
		$this->assertStringStartsWith( 'Booked for AE: Big trailer, Tue, Jan 6, 9 am', $b['line'] );
		$this->assertSame( array( '8', '20' ), array( $this->rows()[0]['user_id'], $this->rows()[0]['booked_by'] ) );
		$this->refused( 'no_tow', 403, $this->book( $card, array( 'for' => ZDZ_Test_RpSigns::DEVICE ) ) );
		$card = $this->card( self::TECH );
		$this->refused( 'not_for_others', 403, $this->book( $card, array( 'for' => self::ANN ) ) );
	}

	public function test_the_rules_as_they_stand_now_decide(): void {
		$card = $this->card();
		foreach ( array( array( array( 'street' => 'not_allowed' ), 'not_bookable' ), array( array( 'street' => 'unclear' ), 'not_bookable' ), array( array( 'street' => 'allowed', 'max_hours' => 24 ), 'rule_changed' ), array( array( 'max_hours' => 72, 'overnight' => 'not_allowed', 'from' => '', 'to' => '' ), 'rule_changed' ) ) as $x ) {
			ZRP_Rules::set_person( 'EX', self::OWNER, $x[0] );
			$this->refused( $x[1], 409, $this->book( $card ) );
		}
		$this->assertSame( array(), $this->rows() );
		$this->refused( 'gone', 410, $this->book( array( 'ask' => 'search2', 'card' => 'a0-11' ) ) );
		$this->refused( 'no_card', 400, $this->book( array( 'ask' => 'search1', 'card' => 'a0-12' ) ) );
		$card = $this->card();
		ZDZ_Test_Rpl::at( self::TUE );
		$this->refused( 'past', 409, $this->book( $card ) );
		ZDZ_Test_Rpl::be( self::BO );
		$this->refused( 'gone', 410, $this->book( $card ) );
	}

	public function test_two_presses_in_the_same_moment_the_first_stands(): void {
		$card  = $this->card();
		$first = "INSERT INTO wp_zrp_placements (kind, trailer, user_id, state, plan_at, plan_due, booked_by, created_at, updated_at) VALUES ('trailer', 'big', 9, 'planned', '" . self::WED . "', '" . self::FRI . "', 9, '2026-01-05 16:00:00', '2026-01-05 16:00:00')";
		$GLOBALS['wpdb']->race = function ( $sql, $db ) use ( $first ) {
			if ( 0 === strpos( $sql, 'INSERT INTO `wp_zrp_placements`' ) ) {
				$db->race = null;
				$db->elsewhere( $first );
			}
		};
		$e = $this->book( $card, array( 'trailer' => 'big' ) );
		$this->refused( 'booked', 409, $e );
		$this->assertStringStartsWith( 'Just booked: Big trailer is booked Wed, Jan 7', $e->get_error_message() );
		$this->assertSame( array( 'planned', 'undone' ), array_column( $this->rows(), 'state' ) );
	}

	public function test_moved_to_a_day_that_works_and_told_why_one_does_not(): void {
		$card = $this->card();
		$id   = $this->book( $card )['item']['id'];
		$move = function ( $day ) use ( $id ) { return ZDZ_Test_RpSigns::press( 'rest_move', array( 'id' => $id, 'day' => $day ) ); };
		$this->assertSame( 'Moved to Thu, Jan 8, 9 am.', $move( '2026-01-08' )['line'] );
		$this->assertSame( array( self::THU, '2026-01-10 09:00:00' ), array( ZRP_Mkt::get( $id )['plan_at'], ZRP_Mkt::get( $id )['plan_due'] ) );
		$this->weather( array( '2026-01-07' => 35 ) );
		$e = $move( '2026-01-07' );
		$this->refused( 'no_day', 409, $e );
		$this->assertSame( 'Gusts over 20 mph that day. Thu, Jan 8, 9 am works.', $e->get_error_message() );
		$e = $move( '2026-01-12' );
		$this->assertStringStartsWith( 'There is no forecast for that day yet.', $e->get_error_message() );
		$e = $move( '2026-01-05' );
		$this->assertStringStartsWith( 'Its drop-off time today has passed.', $e->get_error_message() );
		$this->refused( 'day', 400, $move( '2026-02-01' ) );
		$this->weather( false );
		$e = $move( '2026-01-09' );
		$this->assertStringStartsWith( 'The forecast could not be read just now.', $e->get_error_message() );
		$this->assertSame( self::THU, ZRP_Mkt::get( $id )['plan_at'], 'it stays where it was' );

		$this->weather();
		ZDZ_Test_RpSigns::booking( self::BO, 'big', self::FRI, '2026-01-11 09:00:00' );
		$this->refused( 'booked', 409, $move( '2026-01-09' ) );
		ZRP_Rules::set_person( 'EX', self::OWNER, array( 'street' => 'not_allowed' ) );
		$this->refused( 'not_bookable', 409, $move( '2026-01-06' ) );
		ZDZ_Test_Rpl::be( self::BO );
		$this->refused( 'not_found', 404, $move( '2026-01-06' ) );
	}

	public function test_a_move_that_meets_another_booking_goes_back(): void {
		$first = ZDZ_Test_RpSigns::booking( self::BO, 'big', self::TUE, self::WED );
		$card  = $this->card( self::ANN, array( 'day' => '2026-01-08', 'end' => '2026-01-10 09:00' ) );
		$id    = $this->book( $card, array( 'trailer' => 'big' ) )['item']['id'];
		$GLOBALS['wpdb']->race = function ( $sql, $db ) use ( $first ) {
			if ( 0 === strpos( $sql, 'UPDATE wp_zrp_placements SET plan_at' ) ) {
				$db->race = null;
				$db->elsewhere( "UPDATE wp_zrp_placements SET plan_at = '" . self::FRI . "', plan_due = '2026-01-10 09:00:00' WHERE id = {$first}" );
			}
		};
		$this->refused( 'booked', 409, ZDZ_Test_RpSigns::press( 'rest_move', array( 'id' => $id, 'day' => '2026-01-09' ) ) );
		$this->assertSame( array( self::THU, '2026-01-10 09:00:00', '48' ), array( ZRP_Mkt::get( $id )['plan_at'], ZRP_Mkt::get( $id )['plan_due'], ZRP_Mkt::get( $id )['plan_hours'] ) );
	}
}
