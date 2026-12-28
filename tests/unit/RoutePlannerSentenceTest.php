<?php
/**
 * Route Planner: a door-hanger sentence, read by a fixed table and never by a model.
 *
 *   - how many, where, which day, from what hour, how long, for whom, what for: each from the person's own words;
 *   - a number, a day or an hour that was not understood is said back, and the plan waits for a press;
 *   - a price, a count of hangers or a house number is never a ZIP code, and a street is never the place;
 *   - what a phone's dictation writes for "two routes" is two routes;
 *   - places, products, state words and the order of day and month are the business's own; Core knows none;
 *   - the ask bar hands over such a sentence whole, and never a question, a message or a route to a job.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-hang.php';

final class RoutePlannerSentenceTest extends TestCase {

	const PEOPLE = array( array( 'id' => 21, 'name' => 'Sam Example' ), array( 'id' => 22, 'name' => 'Pat Sample' ), array( 'id' => 23, 'name' => 'Nicholas Test' ) );

	protected function setUp(): void { ZDZ_Test_Rph::open(); }
	protected function tearDown(): void { ZDZ_Test_Rph::close(); }

	/** What was read, in one line: "3 | place:Northtown | 2026-01-10 | 9 | 2 | Sam Example | mailboxes | owners". */
	private function said( string $text, array $ctx = array() ): string {
		$r = ZDZ_Test_Rph::read( $text, $ctx + array( 'people' => self::PEOPLE ) );
		return implode( ' | ', array( $r['count'], implode( ':', $r['where'] ), $r['date'], (string) $r['start'], (string) $r['hours'], $r['for']['name'] ?? '', $r['product']['slug'] ?? '', implode( ',', $r['wishes'] ) ) );
	}

	/* ── what is said ─────────────────────────────────────────────────────────────── */

	public function sentences(): array {
		return array(
			array( "let's do three door-hanger routes in Port Marlow on Saturday from 9 for storm lamps", '3 | place:Port Marlow | 2026-01-10 | 9 |  |  | storm_lamps | ' ),
			array( 'plan 2 routes in 12345 tomorrow', '2 | zip:12345 | 2026-01-08 |  |  |  |  | ' ),
			array( 'a couple of routes near Fort May Heights next week, big lots', '2 | place:Fort May Heights | 2026-01-12 |  |  |  |  | lot_size' ),
			array( '3 two-hour routes in Northtown on Friday from 9 to 12', '3 | place:Northtown | 2026-01-09 | 9 | 3 |  |  | ' ),
			array( 'two routes in Northtown for Sam tomorrow at 10', '2 | place:Northtown | 2026-01-08 | 10 |  | Sam Example |  | ' ),
			array( 'one route in Port Marlow done by 5 today', '1 | place:Port Marlow | 2026-01-07 | 15 |  |  |  | ' ),
			array( 'two 90 minute routes near our customers in Exampleton for mailboxes on the 19th', '2 | place:Exampleton | 2026-01-19 |  | 1.5 |  | mailboxes | near_customers' ),
			array( 'door hangers for garden benches, older homes first, Port Marlow, day after tomorrow, noon', '3 | place:Port Marlow | 2026-01-09 | 12 |  |  | garden_benches | older_homes' ),
			array( 'three routes in Northtown this weekend from noon for 90 minutes', '3 | place:Northtown | 2026-01-10 | 12 | 1.5 |  |  | ' ),
			array( 'routes in fort may 9 am friday', '3 | place:Fort May | 2026-01-09 | 9 |  |  |  | ' ),
			array( 'two or three routes in Northtown first thing Monday', '3 | place:Northtown | 2026-01-12 | 8 |  |  |  | ' ),
			array( 'two routes in Northtown a week from Friday, half a day', '2 | place:Northtown | 2026-01-16 |  | 4 |  |  | ' ),
		);
	}

	/** @dataProvider sentences */
	public function test_a_sentence_is_read_whole( string $text, string $want ): void {
		$this->assertSame( $want, $this->said( $text ) );
		$r = ZDZ_Test_Rph::read( $text, array( 'people' => self::PEOPLE ) );
		$this->assertSame( array( array(), array(), array() ), array( $r['unread'], $r['doubt'], $r['notes'] ), 'nothing left over' );
	}

	public function dictated(): array {
		return array(
			array( "let's do to door hanger rotes in Port Marlow", 2 ),
			array( 'so um plan for routes in Fort May', 4 ),
			array( 'do tree routs in Northtown', 3 ),
			array( 'okay to dour hangers routes near Exampleton', 2 ),
			array( 'five roots in Northtown', 5 ),
		);
	}

	/** @dataProvider dictated */
	public function test_dictations_spellings_are_the_words_themselves( string $text, int $count ): void {
		$r = ZDZ_Test_Rph::read( $text );
		$this->assertSame( array( $count, array() ), array( $r['count'], $r['unread'] ) );
	}

	public function test_a_name_dictated_another_way_is_the_person_and_a_sound_alike_is_not(): void {
		$who = function ( $text, array $people = self::PEOPLE ) { $r = ZDZ_Test_Rph::read( $text, array( 'people' => $people ) ); return array( $r['for']['id'] ?? 0, $r['notes'] ); };
		$this->assertSame( array( 23, array() ), $who( 'two routes in Northtown for Nicolas tomorrow' ), 'the same name, spelled another way' );
		$this->assertSame( array( 0, array( 'who_two' ) ), $who( 'two routes in Northtown for Nicolas', array_merge( self::PEOPLE, array( array( 'id' => 24, 'name' => 'Nicolas Sample' ) ) ) ), 'both spellings are on the list: the page asks' );
		$this->assertSame( array( 0, array( 'who_more' ) ), $who( 'two routes in Northtown for Sam and Pat' ) );
		$this->assertSame( array( 0, array() ), $who( 'two routes in Northtown not for Sam' ) );
		$this->assertSame( array( 0, array() ), $who( 'two routes in Northtown for Kim' ), 'nobody of that name: never a guess' );
		$this->assertSame( 0, $who( 'two routes in Northtown for Sam', array() )[0], 'somebody who may not plan for others' );
		$this->assertNull( ZDZ_Test_Rph::read( 'two routes in Northtown for Sam', array( 'people' => self::PEOPLE, 'me' => 21 ) )['for'], 'their own name is themselves' );
	}

	/* ── what is not understood is said back ──────────────────────────────────────── */

	public function test_five_digits_that_are_not_a_zip_code(): void {
		foreach ( array( 'two routes in Northtown for $12345', 'hang 12345 door hangers in Northtown', 'two routes in Northtown over 12345', 'two routes in Northtown near 12345 Example Dr', 'two routes in Northtown job #12345' ) as $text ) {
			$r = ZDZ_Test_Rph::read( $text );
			$this->assertSame( 'Northtown', $r['where']['text'], $text );
			$this->assertNotSame( array(), $r['doubt'], $text . ': the number may have mattered' );
		}
		$this->assertSame( '12345', ZDZ_Test_Rph::read( 'two routes in 12345-0001' )['where']['text'] );
	}

	public function test_a_street_is_not_the_place(): void {
		$r = ZDZ_Test_Rph::read( 'two routes on Maple Falls Blvd tomorrow' );
		$this->assertSame( array( '', array( 'maple falls blvd' ) ), array( $r['where']['text'], $r['doubt'] ) );
	}

	public function test_two_places_or_two_zip_codes_are_asked_about(): void {
		$r = ZDZ_Test_Rph::read( 'two routes in Northtown and Exampleton' );
		$this->assertSame( array( array( 'one_place' ), array( 'Exampleton' ) ), array( $r['notes'], $r['more_places'] ) );
		$this->assertSame( array( '12346' ), ZDZ_Test_Rph::read( 'two routes in 12345, actually 12346' )['more_places'] );
	}

	public function test_a_day_that_cannot_be_planned_is_never_moved(): void {
		$day = function ( $text, array $ctx = array() ) { $r = ZDZ_Test_Rph::read( $text, $ctx ); return array( $r['date'], $r['notes'] ); };
		$this->assertSame( array( '', array( 'day_not' ) ), $day( 'two routes in Northtown not tomorrow' ) );
		$this->assertSame( array( '', array( 'day_unread' ) ), $day( 'two routes in Northtown on Feb 30' ) );
		$this->assertSame( array( '', array( 'day_two' ) ), $day( 'two routes in Northtown on Saturday, nah Sunday' ) );
		$this->assertSame( array( '', array( 'day_out_of_range' ) ), $day( 'two routes in Northtown on December 1' ) );
	}

	public function test_day_and_month_in_the_businesss_own_order(): void {
		$this->assertSame( '2026-02-03', ZDZ_Test_Rph::read( 'two routes in Northtown on 2/3' )['date'] );
		$this->assertSame( '2026-03-02', ZDZ_Test_Rph::read( 'two routes in Northtown on 2/3', array( 'day_first' => true ) )['date'] );
	}

	public function test_hours_the_form_does_not_offer(): void {
		$r = ZDZ_Test_Rph::read( 'two routes in Northtown on Saturday at 6 am for 7 hours' );
		$this->assertSame( array( 8, 4.0, array( 'hours_max', 'start_moved' ) ), array( $r['start'], $r['hours'], $r['notes'] ) );
		$this->assertSame( array( '2 for each walker' ), ZDZ_Test_Rph::read( 'three routes at 2 for each walker in Northtown' )['doubt'], 'a count, not an hour' );
	}

	public function test_a_wish_turned_round_is_no_wish(): void {
		foreach ( array( 'no big lots', 'without big lots', 'low hazard risk', 'not near our customers' ) as $said ) {
			$r = ZDZ_Test_Rph::read( 'two routes in Northtown, ' . $said . ', on Friday' );
			$this->assertNotContains( 'lot_size', $r['wishes'], $said );
			$this->assertNotContains( 'hazard_zone', $r['wishes'], $said );
			$this->assertNotContains( 'near_customers', $r['wishes'], $said );
		}
		$this->assertSame( array( 'no big lots' ), ZDZ_Test_Rph::read( 'two routes in Northtown, no big lots' )['doubt'] );
	}

	public function test_a_wish_with_its_own_not_turns_nothing_else_round(): void {
		$all = array(
			'three routes in Northtown not hung lately on Saturday at 9' => '3 | place:Northtown | 2026-01-10 | 9 |  |  |  | not_hung',
			'three routes not hung lately in Northtown for Sam tomorrow' => '3 | place:Northtown | 2026-01-08 |  |  | Sam Example |  | not_hung',
			'two routes not hung lately with big lots in Northtown'      => '2 | place:Northtown |  |  |  |  |  | lot_size,not_hung',
			"two routes where we don't have customers in 12345 on Friday for storm lamps" => '2 | zip:12345 | 2026-01-09 |  |  |  | storm_lamps | few_customers',
		);
		foreach ( $all as $text => $want ) {
			$this->assertSame( $want, $this->said( $text ) );
			$this->assertSame( array(), ZDZ_Test_Rph::read( $text, array( 'people' => self::PEOPLE ) )['unread'], $text );
		}
		foreach ( array( 'not hung lately but not on Saturday', 'we never hang on Saturday' ) as $said ) {   // a "not" that is no part of a wish
			$r = ZDZ_Test_Rph::read( 'three routes in Northtown ' . $said );
			$this->assertSame( array( '', array( 'day_not' ) ), array( (string) $r['date'], $r['notes'] ), $said );
		}
	}

	public function test_an_hour_stands_before_a_wish_and_never_before_a_count(): void {
		foreach ( array( 'at 9 near our customers' => 'near_customers', 'from 9 with big lots' => 'lot_size', 'at 9 not hung lately' => 'not_hung', 'around 9 avoid apartments' => 'single_family' ) as $said => $wish ) {
			$r = ZDZ_Test_Rph::read( 'three routes in Northtown on Saturday ' . $said );
			$this->assertSame( array( 9, array( $wish ), array() ), array( $r['start'], $r['wishes'], $r['unread'] ), $said );
		}
		foreach ( array( 'at 2 homes', 'at 9 older homes', 'about 2 with big lots', 'at 2 with 40 houses each', 'not at 9 near our customers' ) as $said ) {
			$r = ZDZ_Test_Rph::read( 'three routes in Northtown on Saturday ' . $said );
			$this->assertNull( $r['start'], $said );
			$this->assertNotSame( array(), $r['doubt'], $said . ': said back, and the plan waits' );
		}
	}

	public function test_what_charts_cannot_rank_by_is_heard_as_such(): void {
		$r = ZDZ_Test_Rph::read( 'two routes in Northtown, over 55 homeowners, next to open land, on Monday' );
		$this->assertSame( array( array( 'owners' ), array( 'Over 55 and retired', 'Next to open land or the hills' ), array() ), array( $r['wishes'], $r['later'], $r['doubt'] ), 'its 55 is no number left over' );
	}

	public function test_a_long_sentence_says_that_its_end_was_not_read(): void {
		$long = 'two routes in Northtown ' . str_repeat( 'please and thank you ', 40 );
		$this->assertTrue( ZDZ_Test_Rph::read( $long )['cut'] );
		$this->assertFalse( ZDZ_Test_Rph::read( 'two routes in Northtown' )['cut'] );
	}

	/* ── the business's own words ─────────────────────────────────────────────────── */

	public function test_core_knows_no_place_no_product_and_no_state(): void {
		foreach ( array( 'zrp_jurisdictions', 'zrp_hang_products', 'zrp_hang_weights' ) as $o ) {
			unset( $GLOBALS['zdz_test_options'][ $o ] );
		}
		ZDZ_Test_Rpl::filter( 'zdh_known_places', function () { return array(); } );
		$this->assertSame( array( array(), array(), array(), array() ), array( ZRP_Hang_Ask::places(), ZRP_Hang_Ask::products(), zrp_hang_rank_weights(), zrp_hang_wish_keys() ) );
		$r = ZDZ_Test_Rph::read( 'two routes in Port Marlow for storm lamps tomorrow' );
		$this->assertSame( array( 'Port Marlow', array( 'place_guess' ), null, array( 'storm lamps' ) ), array( $r['where']['text'], $r['notes'], $r['product'], $r['unread'] ), 'a capitalised place is taken, and asked about' );
		$this->assertSame( array( '12345', 2 ), array( ZDZ_Test_Rph::read( 'two routes in 12345' )['where']['text'], ZDZ_Test_Rph::read( 'two routes in 12345' )['count'] ) );
	}

	public function test_places_that_doorhangers_knows_and_the_words_for_the_state(): void {
		ZDZ_Test_Rpl::filter( 'zdh_known_places', function () { return array( 'pine ridge', 'northtown' ); } );
		ZDZ_Test_Rpl::filter( 'zdh_state_words', function () { return array( 'tx', 'texas' ); } );
		$r = ZDZ_Test_Rph::read( 'two routes in pine ridge, tx tomorrow' );
		$this->assertSame( array( 'Pine Ridge', array(), array() ), array( $r['where']['text'], $r['notes'], $r['unread'] ) );
	}

	public function test_an_accent_is_the_same_place(): void {
		$GLOBALS['zdz_test_options']['zrp_jurisdictions']['PE'] = array( 'name' => 'Peña Hills', 'search' => 'Town of Peña Hills' );
		$this->assertSame( 'Peña Hills', ZDZ_Test_Rph::read( 'two routes in pena hills' )['where']['text'] );
	}

	public function test_a_product_row_is_cleaned(): void {
		$rows = zrp_clean_hang_products( array( 'Bad Key!' => array( 'label' => 'Mailboxes', 'words' => array( 'MAILBOXES', 'ab', '(.*)', str_repeat( 'x', 41 ), array( 'x' ) ), 'charts' => 'Not a key!' ), 'none' => array( 'label' => 'No words' ), 'x' => 'x' ) );
		$this->assertSame( array( 'badkey' => array( 'label' => 'Mailboxes', 'words' => array( 'mailboxes' ), 'charts' => '' ) ), $rows );
	}

	/* ── the ask bar ──────────────────────────────────────────────────────────────── */

	/** What the ask bar's own interpreter hands over for this ask, with the rows this app adds: "<app>: <the sentence, or ''>". */
	private function launch( string $ask ): string {
		ZDZ_Test_Rpl::filter( 'zdz_ask_launch_rows', array( 'ZRP_Hang', 'launch_rows' ) );
		$m = ZDZ_Ask_Phrases::match_launch( $ask );
		return is_array( $m ) ? $m['id'] . ': ' . ( $m['ask'] ?? '' ) : '';
	}

	public function test_a_whole_sentence_is_handed_over(): void {
		foreach ( array( "let's do three door-hanger routes in Port Marlow", 'plan 3 routes in 12345', 'hang some door hangers in Northtown Saturday', 'give me two walks near Exampleton', 'schedule three routes for Saturday',
			'to door hanger rotes in Fort May', 'Sam can walk three routes in Northtown', 'door hanger routes in Northtown' ) as $ask ) {
			$this->assertSame( 'route-planner: ' . $ask, $this->launch( $ask ) );
		}
		$this->assertSame( array( 'route-planner: ', 'route-planner: ' ), array( $this->launch( 'open route planner' ), $this->launch( 'drive-by survey' ) ), 'the app by its own names, with nothing to read' );
	}

	public function test_a_question_a_message_and_a_route_to_a_job_are_not_ours(): void {
		$re = '/' . str_replace( '/', '\/', zrp_hang_ask_row_re() ) . '/i';
		foreach ( array( 'how many door hangers did we hang', 'where should we hang door hangers', 'tell Sam to plan three routes', 'remind me to do two routes', "show me today's routes", 'plan a route to the Example job',
			'schedule a walk with Sam', 'three routes in Northtown are done', 'do a walk-through at 9', 'make for loops' ) as $ask ) {
			$this->assertSame( 0, preg_match( $re, $ask ), $ask );
			$this->assertNotSame( 'route-planner: ' . $ask, $this->launch( $ask ), $ask );
		}
	}

	public function test_the_sentence_row_is_for_those_who_can_open_the_app(): void {
		$with = function ( int $uid ) { ZDZ_Test_Rpl::be( $uid ); return (bool) array_filter( ZRP_Hang::launch_rows( array() ), function ( $r ) { return 'ask' === ( $r['pass'] ?? '' ); } ); };
		$this->assertSame( array( true, false, false ), array( $with( ZDZ_Test_Rph::ANN ), $with( ZDZ_Test_Rph::DEVICE ), $with( 0 ) ) );
		$this->assertCount( 2, ZRP_Hang::launch_rows( null ), 'the plain words still open it' );
		ZDZ_Test_Rpl::be( ZDZ_Test_Rph::ANN );
		ZDZ_Test_Rpl::filter( 'zrp_hang_ask_row_re', function () { return ''; } );
		$this->assertFalse( $with( ZDZ_Test_Rph::ANN ), 'a business may switch the row off' );
	}

	/* ── POST ask ─────────────────────────────────────────────────────────────────── */

	public function test_the_box_says_what_the_sentence_is_about(): void {
		$route = function ( $text ) { $r = ZDZ_Test_Rph::post( array( 'ZRP_Hang', 'rest_ask' ), array( 'text' => $text ) ); return is_wp_error( $r ) ? $r->get_error_code() : $r['route']; };
		$this->assertSame( array( 'plan', 'plan', 'survey', 'choose', 'empty' ), array( $route( 'three routes in Northtown' ), $route( 'flyers around Fort May' ), $route( 'start a drive-by survey' ), $route( 'hello there' ), $route( '  ' ) ) );
	}
}
