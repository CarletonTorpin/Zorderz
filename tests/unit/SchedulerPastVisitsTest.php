<?php
/**
 * Which customers the calendar says were visited since: what names a customer, what is no visit, whose titles are told, who is
 * refused, and that a full calendar is read whole.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) { return array_merge( (array) $defaults, (array) $args ); }
}

$zsch_inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/scheduler/includes/';
require_once $zsch_inc . 'class-zsch-settings.php';
require_once $zsch_inc . 'class-zsch-my-counts.php';
require_once $zsch_inc . 'class-zsch-past-visits.php';

final class SchedulerPastVisitsTest extends TestCase {

	/** @var array the stretches that were read */
	private $read = array();

	protected function setUp(): void {
		ZSCH_Past_Visits::$now             = strtotime( '2026-06-10 12:00:00 UTC' );
		$GLOBALS['zdz_test_user_roles'][7] = array( 'zdz_sales' );
		$GLOBALS['zdz_test_user_caps'][7]  = array( 'zdz_access_app' );
	}

	protected function tearDown(): void {
		ZSCH_Past_Visits::$now  = null;
		ZSCH_Past_Visits::$read = null;
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_caps'] );
	}

	private static function appt( int $id, string $day, string $title, array $more = array() ): array {
		return $more + array( 'id' => $id, 'owner_user_id' => 8, 'scope' => 'shared', 'title' => $title, 'body' => '', 'location' => '', 'start_utc' => $day . 'T15:00:00Z', 'end_utc' => $day . 'T16:00:00Z', 'status' => 'confirmed', 'kind' => '', 'busy_only' => false );
	}

	private function ask( array $rows, array $wanted, array $more = array() ): array {
		$this->read             = array();
		ZSCH_Past_Visits::$read = function ( $uid, $a, $b ) use ( $rows ) {
			$this->read[] = array( $a, $b );
			return array_values( array_filter( $rows, static function ( $r ) use ( $a, $b ) {
				return ZSCH_My_Counts::ts( $r['start_utc'] ) < strtotime( $b . ' UTC' ) && ZSCH_My_Counts::ts( $r['end_utc'] ) > strtotime( $a . ' UTC' );
			} ) );
		};
		return ZSCH_Past_Visits::from_capability( $more + array( 'user_id' => 7, 'from' => '2026-04-01', 'wanted' => $wanted ) );
	}

	private static function who( string $name, string $street = '', string $after = '2026-05-01', string $city = 'Springfield' ): array {
		return array( 'key' => $name, 'name' => $name, 'street' => $street, 'city' => $city, 'after' => $after );
	}

	public function test_the_address_or_the_name_names_a_customer(): void {
		$rows = array(
			self::appt( 1, '2026-05-04', 'Deliver lamps', array( 'location' => '12 N. Sample Street, Springfield' ) ),
			self::appt( 2, '2026-05-06', 'Lamps for Robin P. Lee' ),
			self::appt( 3, '2026-05-08', 'Back to 12 Sample St' ),
			self::appt( 4, '2026-05-09', 'Exampleton, Springfield' ),
			self::appt( 5, '2026-05-10', 'Musterweg 7' ),
		);
		$a = $this->ask( $rows, array( self::who( 'Casey Example', '12 Sample St.' ), self::who( 'Robin Lee' ), self::who( 'Exampleton Inc' ), self::who( 'Riley Example', 'Musterweg 7' ), self::who( 'Morgan Example', '112 Sample St' ), self::who( 'Sam' ), self::who( 'Springfield' ) ) );
		$this->assertTrue( $a['success'] );
		$this->assertSame( array( 'count' => 2, 'day' => '2026-05-08', 'title' => 'Back to 12 Sample St', 'why' => 'address' ), $a['matches']['Casey Example'], 'the last one, and how many' );
		$this->assertSame( array( 'name', 'name', 'address' ), array( $a['matches']['Robin Lee']['why'], $a['matches']['Exampleton Inc']['why'], $a['matches']['Riley Example']['why'] ) );
		$this->assertArrayNotHasKey( 'Morgan Example', $a['matches'] );
		$this->assertSame( array( 'Sam', 'Springfield' ), $a['nothing'], 'a short name alone, and the name of a town, are nothing to look for' );
	}

	public function test_somebody_elses_visit_is_not_theirs(): void {
		$rows = array(
			self::appt( 1, '2026-05-04', 'Lamps, Morgan Exampleton', array( 'location' => 'Springfield' ) ),
			self::appt( 2, '2026-05-05', 'Crew: Alex and Sam', array( 'body' => 'for Robin Exampleton' ) ),
			self::appt( 3, '2026-05-06', 'Shelves', array( 'location' => '1200 Oak Hill Street, Springfield' ) ),
			self::appt( 4, '2026-05-07', 'Shelves', array( 'location' => '45 Sample Road, Northtown' ) ),
		);
		$ask  = function ( array ...$who ) use ( $rows ): array {
			$a = $this->ask( $rows, $who );
			return array( array_map( 'strval', array_keys( $a['matches'] ) ), $a['nothing'] );
		};
		$this->assertSame( array( array(), array() ), $ask( self::who( 'Jo Exampleton' ) ), 'a short first name is a name: this one is Morgan\'s' );
		$this->assertSame( array( array(), array( 'J. Exampleton' ) ), $ask( self::who( 'J. Exampleton' ) ), 'an initial is none' );
		$this->assertSame( array( array(), array() ), $ask( self::who( 'Alex Exampleton' ) ), 'a first name here and a surname there are two people' );
		$this->assertSame( array( array(), array() ), $ask( self::who( 'Casey Example', '1200 Oak Lake St' ) ), 'another street that begins the same' );
		$this->assertSame( array( array( 'Casey Example' ), array() ), $ask( self::who( 'Casey Example', '1200 Oak Hill St' ) ) );
		$north = array( 'city' => 'Northtown' ) + self::who( 'Riley Example', '45 Sample Rd' );
		$this->assertSame( array( array( 'Riley Example' ), array() ), $ask( self::who( 'Casey Example', '45 Sample Rd' ), $north ), 'the same street in the other town' );
	}

	public function test_what_is_no_visit(): void {
		$at   = array( 'location' => '12 Sample St' );
		$wants = array( self::who( 'Casey Example', '12 Sample St' ) );
		$one  = function ( string $day, string $title, array $more = array() ) use ( $at, $wants ): bool {
			return isset( $this->ask( array( self::appt( 1, $day, $title, $more + $at ) ), $wants )['matches']['Casey Example'] );
		};
		$this->assertTrue( $one( '2026-05-02', 'Deliver' ) );
		$this->assertFalse( $one( '2026-05-01', 'Deliver' ), 'the day it was accepted' );
		$this->assertFalse( $one( '2026-06-10', 'Deliver' ), 'not over yet' );
		foreach ( array( 'cancelled', 'tentative', 'declined', 'no_show' ) as $status ) {
			$this->assertFalse( $one( '2026-05-04', 'Deliver', array( 'status' => $status ) ), $status );
		}
		$this->assertFalse( $one( '2026-05-04', 'Look at the porch', array( 'kind' => 'visit' ) ) );
		$this->assertFalse( $one( '2026-05-04', 'Deliver', array( 'busy_only' => true ) ) );
		$this->assertFalse( $one( '2026-05-04', 'Estimate: porch' ) );
		$this->assertTrue( $one( '2026-05-04', 'Deliver estimate 1042' ), 'a document is no visit to look' );
		$GLOBALS['zdz_test_options'][ ZSCH_Past_Visits::OPT_LOOK ] = array( 'Besichtigung' );
		$this->assertFalse( $one( '2026-05-04', 'Besichtigung, 1. Stock' ), 'the business\'s own words' );
		$this->assertTrue( $one( '2026-05-04', 'Estimate: porch' ) );
	}

	public function test_a_title_is_told_from_the_teams_calendar_and_ones_own(): void {
		$say = function ( array $more ): string {
			return $this->ask( array( self::appt( 1, '2026-05-04', 'Lamps, Robin Lee', $more ) ), array( self::who( 'Robin Lee' ) ) )['matches']['Robin Lee']['title'];
		};
		$this->assertSame( 'Lamps, Robin Lee', $say( array() ) );
		$this->assertSame( 'Lamps, Robin Lee', $say( array( 'scope' => 'personal', 'owner_user_id' => 7 ) ) );
		$this->assertSame( '', $say( array( 'scope' => 'personal' ) ) );
	}

	public function test_refusals_and_a_calendar_that_does_not_answer(): void {
		$this->assertFalse( $this->ask( array(), array(), array( 'is_kiosk' => true ) )['success'] );
		$this->assertFalse( $this->ask( array(), array(), array( 'user_id' => 0 ) )['success'] );
		$this->assertSame( array(), $this->read );
		$this->assertFalse( $this->ask( array(), array(), array( 'from' => 'May' ) )['success'] );
		ZSCH_Past_Visits::$read = static function () { return null; };
		$this->assertFalse( ZSCH_Past_Visits::from_capability( array( 'user_id' => 7, 'from' => '2026-04-01', 'wanted' => array() ) )['success'], 'not "nobody was visited"' );
	}

	public function test_a_full_calendar_is_read_in_shorter_stretches(): void {
		$rows = array( self::appt( 1, '2026-05-20', 'Robin Lee', array( 'start_utc' => '2026-05-13T10:00:00Z', 'end_utc' => '2026-05-13T14:00:00Z' ) ) );
		for ( $i = 2; $i < 1202; $i++ ) {
			$rows[] = self::appt( $i, gmdate( 'Y-m-d', strtotime( '2026-05-15 UTC' ) + 86400 * ( $i % 24 ) ), 'Somebody' );
		}
		$a = $this->ask( $rows, array( self::who( 'Robin Lee' ) ) );
		$this->assertSame( 1, $a['matches']['Robin Lee']['count'], 'one that lies across two stretches counts once' );
		$this->assertFalse( $a['cut'] );
		$this->assertGreaterThan( 4, count( $this->read ) );
	}

	public function test_the_words_and_their_limits(): void {
		$this->assertSame( array( 'estimate', 'walk through' ), ZSCH_Past_Visits::clean_words( "Estimate, walk-through\nx, estimate" ) );
		$this->assertSame( ZSCH_Past_Visits::LOOK, ZSCH_Past_Visits::clean_words( implode( ', ', ZSCH_Past_Visits::LOOK ) ), 'the defaults come back from the box as they went in' );
	}
}
