<?php
/**
 * Route Planner: the sentence on the front, read by a fixed table.
 *
 *   - One sentence fills what, how many, near what, how long, where, when and which sign; what is not said is not heard.
 *   - "No schools" is not schools; shopping and parks are heard and said back as not looked for.
 *   - A place is one the business works in, or a neighbourhood of it, or a capitalised name; an address gives only its ZIP.
 *   - Yard signs, door hangers and the survey are other jobs, and "plan 3 routes" is one only where the app has that pattern.
 *   - A date is read in the business's own order.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-trailer.php';

final class RoutePlannerTrailerAskTest extends TestCase {

	const TODAY = '2026-06-10';   // a Wednesday

	protected function setUp(): void { ZDZ_Test_Rpt::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpt::close(); }

	private function read( $text, $today = self::TODAY ): array { return ZRP_Trailer_Ask::read( $text, $today ); }

	public function test_one_sentence_fills_everything_it_says(): void {
		$r = $this->read( 'Find me three spots for the trailer, to show the lamp repair sign near schools and neighborhood entrances for two days.' );
		$this->assertSame( array( 'trailer', 3, array( 'schools', 'entrances' ), array( 'hours' => 48, 'weekend' => false ), 'Lamp repair' ), array( $r['what'], $r['count'], $r['near'], $r['stay'], $r['sign'] ) );
		$this->assertSame( array( '', '', array() ), array( $r['where']['kind'], $r['from'], $r['near_unsupported'] ) );
		$this->assertArrayNotHasKey( 'where', $r['heard'], 'no place said is not heard, so nothing is asked' );
		$this->assertArrayNotHasKey( 'when', $r['heard'] );
	}

	public function test_what_is_said_against_a_school_is_not_a_school(): void {
		foreach ( array( 'no schools', 'not near schools', 'away from schools', 'avoid any elementary school' ) as $say ) {
			$r = $this->read( "park the trailer near neighborhood entrances, $say, for 3 days in 00001" );
			$this->assertSame( array( array( 'entrances' ), array( 'schools' ), 72, 'zip', '00001' ), array( $r['near'], $r['not_near'], $r['stay']['hours'], $r['where']['kind'], $r['where']['text'] ), $say );
		}
		$r = $this->read( 'trailer by a park, near shopping' );
		$this->assertSame( array( array( 'shopping', 'parks' ), array() ), array( $r['near_unsupported'], $r['near'] ), 'heard, and said back as not looked for' );
		$this->assertSame( array(), $this->read( 'where can I park the trailer' )['near_unsupported'], '"park" is a verb here' );
	}

	public function test_how_long(): void {
		foreach ( array(
			'the trailer for a day'               => array( 24, false ),
			'the trailer for 5 hours'             => array( 5, false ),
			'the trailer for two days'            => array( 48, false ),
			'the trailer for a few days'          => array( 72, false ),
			'the trailer for 20 days'             => array( 168, false ),
			'leave the trailer over the weekend'  => array( 48, true ),
			'the trailer overnight'               => array( 24, false ),
		) as $say => $want ) {
			$this->assertSame( $want, array_values( (array) $this->read( $say )['stay'] ), $say );
		}
		$this->assertNull( $this->read( 'park the trailer' )['stay'] );
	}

	public function test_where(): void {
		foreach ( array(
			'park the trailer in Exampleton'               => array( 'place', 'Exampleton' ),
			'park the trailer near the city of northtown'  => array( 'place', 'Northtown' ),
			'the trailer around old town'                  => array( 'place', 'Old Town' ),   // a neighbourhood of a place on the list
			'the trailer in Mill Hill please'              => array( 'place', 'Mill Hill' ),   // any capitalised name after "in"
			'the trailer near 4100 Example Dr 00001'       => array( 'zip', '00001' ),
			'the trailer where 12000 homes pass'           => array( '', '' ),
			'the trailer for $10000 jobs'                  => array( '', '' ),
			'the trailer in Our best areas'                => array( '', '' ),
		) as $say => $want ) {
			$this->assertSame( $want, array_values( $this->read( $say )['where'] ), $say );
		}
	}

	public function test_other_jobs(): void {
		foreach ( array(
			'hang door hangers in Northtown'          => 'hangers',
			'six yard signs around 00001 for a month' => 'signs',
			'a drive-by survey of Exampleton'         => 'survey',
			'put the yard sign trailer out'           => 'trailer',
			'something nice please'                   => '',
			'plan 3 routes in 00001'                  => function_exists( 'zrp_hang_ask_row_re' ) ? 'hangers' : '',   // a job of the app only where a part of it plans routes from a sentence
		) as $say => $what ) {
			$this->assertSame( $what, $this->read( $say )['what'], $say );
		}
		$r = $this->read( 'six yard signs around 00001 for a month' );
		$this->assertSame( array( 6, 6, 28 ), array( $r['sign_count'], $r['sign_count_said'], $r['sign_days'] ) );
		$this->assertSame( array( 15, 40 ), array( $this->read( '40 yard signs' )['sign_count'], $this->read( '40 yard signs' )['sign_count_said'] ), 'held to the most one search places, and what was said is kept' );
		$this->assertSame( 0, $this->read( 'some yard signs' )['sign_count'], '"some" is no number of signs' );
		$this->assertSame( 4, $this->read( 'four corner signs' )['sign_count'], 'the business\'s own design counts too' );
	}

	public function test_when(): void {
		foreach ( array(
			'the trailer tomorrow'            => '2026-06-11',
			'the trailer today'               => '2026-06-10',
			'the trailer on Friday'           => '2026-06-12',
			'the trailer next wednesday'      => '2026-06-17',
			'the trailer on June 15'          => '2026-06-15',
			'the trailer on 15 June'          => '2026-06-15',
			'the trailer on 6/12'             => '2026-06-12',
			'the trailer on 15/6'             => '2026-06-15',   // no month 15: the other way round
			'the trailer on June 30'          => '',             // further ahead than the app plans
			'the trailer on 2/30'             => '',
			'the trailer at the mall mar 9pm' => '',             // an hour, no day
		) as $say => $want ) {
			$this->assertSame( $want, $this->read( $say )['from'], $say );
		}
		$this->assertSame( '2027-01-02', $this->read( 'the trailer on Jan 2', '2026-12-30' )['from'], 'over the new year' );
	}

	public function test_a_date_is_read_in_the_businesss_own_order(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'locale' => array( 'locale' => 'en_GB', 'country' => 'GB' ) );
		ZDZ_Business_Profile::flush();
		if ( ! ZRP_Trailer_Ask::day_first() ) {
			$this->markTestSkipped( 'this profile writes the month first' );
		}
		$this->assertSame( '2026-06-12', $this->read( 'the trailer on 12/6' )['from'] );
	}

	public function test_a_sign_is_heard_by_its_price_or_two_of_its_words(): void {
		ZDZ_Test_Rpl::set( 'trailer_signs', "Lamp repair for $40\nRug cleaning\nDeck repair" );
		$this->assertSame( 'Lamp repair for $40', $this->read( 'trailer for the 40 dollar repair' )['sign'] );
		$this->assertSame( 'Rug cleaning', $this->read( 'the trailer with rug cleaning on it' )['sign'] );
		$this->assertSame( '', $this->read( 'the trailer, repair something' )['sign'], 'one common word is not enough' );
		ZDZ_Test_Rpl::set( 'trailer_signs', '' );
		$this->assertSame( array( array(), '' ), array( ZRP_Trailer_Ask::signs(), $this->read( 'the trailer with rug cleaning on it' )['sign'] ), 'nothing on What we promote: nothing to hear' );
	}

	public function test_routes_are_a_job_only_with_the_apps_own_pattern(): void {
		if ( function_exists( 'zrp_hang_ask_row_re' ) ) {
			$this->assertTrue( ZRP_Trailer_Ask::plans_routes( 'plan 3 routes in 00001' ) );
		} else {
			$this->assertFalse( ZRP_Trailer_Ask::plans_routes( 'plan 3 routes in 00001' ), 'without it no sentence is one' );
		}
		$this->assertFalse( ZRP_Trailer_Ask::plans_routes( 'park the trailer' ) );
	}
}
