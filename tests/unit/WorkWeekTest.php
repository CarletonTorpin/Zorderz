<?php
/**
 * When the business works, day by day (ZDZ_Work_Week): Zorderz, Settings, "When we work".
 *
 *   - until the week is filled in, the home screen, Schedule, Prep, and Estimates each keep the hours they had;
 *   - filled in, all four ask the one week: a break at midday is no working time, a short Saturday is short;
 *   - the form changes nothing it did not change, and says what it cannot read;
 *   - an Identity Pack writes the week beside or in place of the days, the start and the end.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-for-you.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/scheduler/includes/class-zsch-suggest.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-upcoming.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-outside-watch.php';

final class WorkWeekTest extends TestCase {

	const WEEK = array( 1 => array( array( '09:00', '14:00' ), array( '17:00', '20:00' ) ), 6 => array( array( '10:00', '13:00' ) ) );

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private function store( $v ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_For_You::OPT_HOURS ] = $v;
	}

	/** The free-time finder's stretches of a day, as text. */
	private static function bounds( string $day ): array {
		$m = new ReflectionMethod( 'Zsch_Suggest', 'day_bounds' );
		$m->setAccessible( true );
		$utc = new DateTimeZone( 'UTC' );
		return array_map( static function ( $b ) { return $b[0]->format( 'd H:i' ) . ' - ' . $b[1]->format( 'd H:i' ); }, $m->invoke( null, new DateTime( $day, $utc ), Zsch_Suggest::business_hours(), $utc ) );
	}

	/* ── until it is filled in ── */

	public function test_until_it_is_filled_in_each_keeps_its_own_hours(): void {
		$this->assertFalse( ZDZ_Work_Week::is_set() );
		$this->assertNull( ZDZ_Work_Week::days() );
		$this->assertSame( ZDZ_For_You::CORE_HOURS, ZDZ_For_You::default_hours() );
		$this->assertSame( array( 'days' => array( 1, 2, 3, 4, 5 ), 'start' => '08:00', 'end' => '17:00' ), Zsch_Suggest::business_hours() );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6, 7 ), ZPREP_Upcoming::working_days() );
		// the one stretch an earlier pack wrote says nothing about the shop's days either
		$this->store( array( 'days' => array( 1, 2 ), 'start' => '07:00', 'end' => '15:00' ) );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6, 7 ), ZPREP_Upcoming::working_days() );
		$this->assertSame( array( 'days' => array( 1, 2 ), 'start' => '07:00', 'end' => '15:00' ), Zsch_Suggest::business_hours() );
	}

	/* ── filled in ── */

	public function test_all_four_ask_the_one_week(): void {
		$this->store( array( 'week' => self::WEEK ) );
		$h = ZDZ_For_You::default_hours();
		$this->assertSame( array( 'days' => array( 1, 6 ), 'start' => '09:00', 'end' => '20:00', 'week' => self::WEEK ), $h );
		$this->assertSame( array( 'work', 'off', 'work', 'off', 'off' ), array_map( static function ( $c ) use ( $h ) { return ZDZ_For_You::mode_at( $h, $c[0], $c[1] ); }, array( array( 1, 600 ), array( 1, 900 ), array( 1, 1100 ), array( 6, 900 ), array( 2, 600 ) ) ) );
		$this->assertSame( array( '01 09:00 - 01 14:00', '01 17:00 - 01 20:00' ), self::bounds( '2026-06-01' ), 'no free time is offered in the break' );
		$this->assertSame( array( '06 10:00 - 06 13:00' ), self::bounds( '2026-06-06' ) );
		$this->assertSame( array( 1, 6 ), ZPREP_Upcoming::working_days() );
		$in = static function ( string $at ) use ( $h ) { return ZEST_Outside_Watch::in_hours( (int) strtotime( $at . ' UTC' ), $h, new DateTimeZone( 'UTC' ) ); };
		$this->assertSame( array( true, false, true, false ), array( $in( '2026-06-01 13:59' ), $in( '2026-06-01 14:00' ), $in( '2026-06-06 10:00' ), $in( '2026-06-06 13:00' ) ) );
	}

	public function test_an_apps_own_choice_stands_before_the_week(): void {
		$this->store( array( 'week' => self::WEEK ) );
		$GLOBALS['zdz_test_options'][ ZPREP_Upcoming::DAYS_OPT ] = array( 2, 3 );
		$this->assertSame( array( 2, 3 ), ZPREP_Upcoming::working_days() );
		$GLOBALS['zdz_test_filters']['zsch_business_hours'] = static function ( $h ) { return array( 'start' => '07:00' ) + $h; };
		$this->assertSame( array( 'days' => array( 1, 6 ), 'start' => '07:00', 'end' => '20:00' ), Zsch_Suggest::business_hours(), 'a filter that knows one stretch is not overruled by the week' );
	}

	public function test_a_stretch_past_midnight_belongs_to_the_day_it_starts_on(): void {
		$this->store( array( 'week' => array( 5 => array( array( '22:00', '06:00' ) ) ) ) );
		$h = ZDZ_For_You::default_hours();
		$this->assertSame( array( '22:00', '06:00' ), array( $h['start'], $h['end'] ) );
		$this->assertSame( array( 'work', 'work', 'off', 'off' ), array( ZDZ_For_You::mode_at( $h, 5, 1380 ), ZDZ_For_You::mode_at( $h, 6, 60 ), ZDZ_For_You::mode_at( $h, 6, 360 ), ZDZ_For_You::mode_at( $h, 5, 60 ) ) );
		$this->assertSame( array( '05 22:00 - 06 06:00' ), self::bounds( '2026-06-05' ) );
		$this->assertSame( array( '00:00', '23:59' ), array_values( array_slice( ZDZ_Work_Week::envelope( array( 1 => array( array( '08:00', '12:00' ) ), 5 => array( array( '20:00', '09:00' ) ) ) ), 1 ) ), 'no one stretch holds all of it: the whole day' );
	}

	public function test_a_week_that_cannot_be_read_is_none(): void {
		foreach ( array( array( 1 => array( array( '09:00' ) ) ), array( 8 => array( array( '09:00', '10:00' ) ) ), array( 1 => array( array( '09:00', '14:00' ), array( '13:00', '18:00' ) ) ), array( 1 => array( array( '22:00', '02:00' ), array( '23:00', '23:30' ) ) ),
			array( 1 => array( array( '08:00', '09:00' ), array( '10:00', '11:00' ), array( '12:00', '13:00' ) ) ), array( 1 => array( array( '9', '10' ) ) ), array( 1 => array() ), 'all week' ) as $bad ) {
			$this->assertNull( ZDZ_Work_Week::clean( $bad ), json_encode( $bad ) );
		}
		$this->assertSame( array( 2 => array( array( '08:00', '12:00' ), array( '13:00', '17:00' ) ) ), ZDZ_Work_Week::clean( array( 'Tuesday' => array( array( '13:00', '17:00' ), array( '8:00', '12:00' ) ) ) ), 'in any order' );
	}

	/* ── the form ── */

	private static function form( array $week ): array {
		$out = array( 'form' => '1', 'week' => array() );
		for ( $d = 1; $d <= 7; $d++ ) {
			for ( $n = 0; $n < 2; $n++ ) {
				$out['week'][ $d ][ $n ] = array( 'from' => $week[ $d ][ $n ][0] ?? '', 'to' => $week[ $d ][ $n ][1] ?? '' );
			}
		}
		return $out;
	}

	public function test_the_form_stores_the_week_and_nothing_it_did_not_change(): void {
		$this->assertSame( self::WEEK, ZDZ_Work_Week::sanitize( self::form( self::WEEK ) )['week'] );
		$this->assertSame( array(), ZDZ_Work_Week::sanitize( self::form( array() ) ), 'all of it empty: not filled in' );
		$plain = array( 'days' => array( 1, 2 ), 'start' => '07:00', 'end' => '15:00' );
		$this->store( $plain );
		$this->assertSame( $plain, ZDZ_Work_Week::sanitize( self::form( ZDZ_Work_Week::of_plain( $plain ) ) ), 'other settings saved on the same page fill in no week' );
		$this->assertSame( $plain, ZDZ_Work_Week::sanitize( self::form( array( 1 => array( array( '07:00', '' ) ) ) ) ), 'a start without an end: as it was' );
		$this->assertSame( $plain, ZDZ_Work_Week::sanitize( $plain ), 'what a pack stores passes as it is' );
		$this->assertSame( $plain, ZDZ_Work_Week::sanitize( null ), 'a form without the row takes nothing away' );
	}

	/* ── an Identity Pack ── */

	public function test_a_pack_gives_a_day_its_own_stretches(): void {
		$plan = static function ( $v ) { return ZDZ_Identity_Pack::plan_work_hours( array( 'work_hours.default' => $v ) ); };
		$p    = $plan( array( 'days' => array( 'monday', 'tuesday' ), 'start' => '09:00', 'end' => '17:00', 'week' => array( 'saturday' => array( array( '09:00', '13:00' ) ), 'tuesday' => array() ) ) );
		$this->assertSame( array(), $p['refused'] );
		$this->assertSame( array( 1 => array( array( '09:00', '17:00' ) ), 6 => array( array( '09:00', '13:00' ) ) ), $p['writes'][0]['value']['week'] );
		$this->assertSame( $p['writes'][0]['value'], ZDZ_For_You::sanitize_hours( $p['writes'][0]['value'] ), 'stored, it reads the same' );
		$this->assertSame( self::WEEK, $plan( array( 'week' => array( 'monday' => self::WEEK[1], 'saturday' => array( '10:00', '13:00' ) ) ) )['writes'][0]['value']['week'] );
		foreach ( array( array( 'week' => 'always' ), array( 'week' => array( 'someday' => array( array( '09:00', '10:00' ) ) ) ), array( 'days' => array( 1 ), 'week' => array( 'monday' => array( array( '09:00', '10:00' ) ) ) ) ) as $bad ) {
			$p = $plan( $bad );
			$this->assertSame( array(), $p['writes'], json_encode( $bad ) );
			$this->assertSame( 'work_hours.default.week', $p['refused'][0]['path'] );
		}
	}
}
