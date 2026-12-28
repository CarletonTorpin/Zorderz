<?php
/**
 * Route Planner: "Park the trailer", from the sentence to the cards.
 *
 *   - The day is the first that keeps gusts under the limit for the whole stay, fits the place's rule and, with schools asked,
 *     is a school day; where a rule says nothing clear about the night, the trailer comes back the same day.
 *   - A search looks where it was asked to, else in the ranker's first neighbourhoods; a chip changes only its own thing.
 *   - The cards stand at different entrances and apart; a side whose place lets no trailer stand is never used; a place still
 *     being read is shown and waits; one nobody read is shown and not offered.
 *   - Every reason says where it comes from. What a card stands for is kept for the person who asked, and nobody else.
 *   - An address is never kept or sent on.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-trailer.php';

final class RoutePlannerTrailerTest extends TestCase {

	const ANN   = ZDZ_Test_Rpl::ANN;
	const BO    = ZDZ_Test_Rpl::BO;
	const OWNER = ZDZ_Test_Rpl::OWNER;
	const ASK   = 'Find me three spots for the trailer, to show the lamp repair sign near schools and neighborhood entrances for two days.';

	protected function setUp(): void { ZDZ_Test_Rpt::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpt::close(); }

	private function refused( $code, $status, $r ): void {
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array( $code, $status ), array( $r->get_error_code(), $r->get_error_data()['status'] ) );
		$this->assertNotSame( '', $r->get_error_message() );
	}

	/** Exampleton lets a trailer stand, Sampletown does not; Northtown is not read yet. */
	private function places(): void {
		ZDZ_Test_Rpt::read( 'EX' );
		ZDZ_Test_Rpt::read( 'ST', array( 'street' => ZDZ_Test_Rpt::says( 'Section 10.40', 1, array( 'verdict' => 'not_allowed', 'says' => 'No mobile billboards.' ) ) ), 'Section 10.40 bans parking a mobile billboard on any street.', array( array( 'url' => 'https://rules.example.org/10.40', 'title' => 'Sampletown 10.40' ) ) );
	}

	private function cards( array $pick ): array { return array_column( array_merge( $pick['spots'], $pick['spares'] ), null, 'id' ); }

	/* ── the day ───────────────────────────────────────────────────────────────── */

	/** The day chosen: two days asked for, no schools, a place whose rules say nothing of the night, from tomorrow. */
	private function day( array $over = array(), array $rule = array(), $first = null, $now = null ): array {
		$set  = $over + array( 'near' => array( 'entrances' ), 'stay' => array( 'hours' => 48, 'weekend' => false ) );
		$rule = $rule + array( 'name' => 'Exampleton', 'max_hours' => 72, 'stay_stated' => false, 'overnight' => 'none_found', 'night' => array( '', '' ), 'section' => '', 'street' => 'allowed', 'wait' => false );
		return ZRP_Trailer::choose_day( ZDZ_Test_Rpt::om(), $set, $rule, $first ?? ZDZ_Test_Rpt::day( 1 ), array( 'gust' => 20, 'evening' => 20 ), $now );
	}

	public function test_gusts_over_the_limit_in_the_stay_move_the_day(): void {
		ZDZ_Test_Rpt::$gusts = array( ZDZ_Test_Rpt::day( 1 ) => 21, ZDZ_Test_Rpt::day( 2 ) => 20 );
		$d = $this->day();
		$this->assertSame( array( ZDZ_Test_Rpt::day( 2 ), 9, 48, 20, ZDZ_Test_Rpt::day( 4 ) . ' 09:00' ), array( $d['day'], $d['start'], $d['hours'], $d['gust'], $d['end'] ), 'exactly the limit is not over it' );
		ZDZ_Test_Rpt::$gusts = array( ZDZ_Test_Rpt::day( 3 ) => 25 );
		$this->assertSame( ZDZ_Test_Rpt::day( 4 ), $this->day()['day'], 'a windy second day counts too' );
		for ( $i = 0; $i < 16; $i++ ) {
			ZDZ_Test_Rpt::$gusts[ ZDZ_Test_Rpt::day( $i ) ] = 31;
		}
		$this->assertSame( array( '', 'gusts' ), array( $this->day()['day'], $this->day()['why'] ) );
	}

	public function test_with_schools_a_school_day_before_the_school_run(): void {
		$with = array( 'near' => array( 'schools', 'entrances' ) );
		$fri  = ZDZ_Test_Rpt::next( 5 );
		$d    = $this->day( $with, array(), ZDZ_Test_Rpt::day( $fri ) );
		$this->assertSame( array( ZDZ_Test_Rpt::day( $fri ), 7, true ), array( $d['day'], $d['start'], $d['schools'] ) );
		ZDZ_Test_Rpt::$gusts = array( ZDZ_Test_Rpt::day( $fri ) => 30 );
		$this->assertSame( 1, ZDZ_Test_Rpt::weekday( $this->day( $with, array( 'overnight' => 'unclear' ), ZDZ_Test_Rpt::day( $fri ) )['day'] ), 'never a Saturday' );
		$monday = ZDZ_Test_Rpt::day( ZDZ_Test_Rpt::next( 1 ) );
		ZDZ_Test_Rpt::$gusts = array();
		$GLOBALS['zdz_test_options'][ ZDH_Walk_Rules::OPTION ] = array( 'closed' => array( array( 'date' => $monday ) ), 'hours' => array( 'E' => array( array( 525, 560 ) ), 'M' => array( array( 540, 560 ) ), 'H' => array(), 'O' => array( array( 900, 960 ) ) ) );
		$d = $this->day( $with, array(), $monday );
		$this->assertSame( array( 2, 8 ), array( ZDZ_Test_Rpt::weekday( $d['day'] ), $d['start'] ), 'Doorhangers\' own days off, and the hour before its earliest drop-off' );
		$GLOBALS['zdz_test_options'][ ZDH_Walk_Rules::OPTION ]['closed'] = array( array( 'from' => ZDZ_Test_Rpt::day( 0 ), 'to' => ZDZ_Test_Rpt::day( 20 ) ) );
		$this->assertSame( 'no school day', $this->day( $with )['why'] );
	}

	public function test_a_weekend_starts_on_a_saturday(): void {
		$d = $this->day( array( 'near' => array( 'schools' ), 'stay' => array( 'hours' => 48, 'weekend' => true ) ) );
		$this->assertSame( array( 6, false, 9 ), array( ZDZ_Test_Rpt::weekday( $d['day'] ), $d['schools'], $d['start'] ) );
	}

	public function test_a_places_longest_stay(): void {
		$three = array( 'stay' => array( 'hours' => 72, 'weekend' => false ) );
		$this->assertSame( array( 72, '' ), array( $this->day( $three )['hours'], $this->day( $three )['cut'] ) );
		$d = $this->day( $three, array( 'max_hours' => 48, 'stay_stated' => true, 'section' => 'Section 1.2' ) );
		$this->assertSame( array( 48, 'the rules of Exampleton give 48 h at most, Section 1.2' ), array( $d['hours'], $d['cut'] ) );
		$d = $this->day( array( 'stay' => array( 'hours' => 96, 'weekend' => false ) ) );
		$this->assertSame( array( 72, 'no stay limit was found for Exampleton, so 72 h at most' ), array( $d['hours'], $d['cut'] ) );
	}

	public function test_no_trailer_at_night_brings_it_back_in_the_evening(): void {
		$ban = function ( $from, $to, $hours = 48 ) { return $this->day( array( 'stay' => array( 'hours' => $hours, 'weekend' => false ) ), array( 'overnight' => 'not_allowed', 'night' => array( $from, $to ), 'section' => 'Section 1.2' ) ); };
		$this->assertSame( array( 11, 'the rules of Exampleton let no trailer stand on its streets 1 am to 5 am, Section 1.2' ), array( $ban( '1:00', '5:00' )['hours'], $ban( '1:00', '5:00' )['cut'] ), 'back by 8 pm, not at 1 am' );
		$this->assertSame( 11, $ban( '0:00', '5:00', 16 )['hours'] );
		$this->assertSame( 9, $ban( '18:00', '5:00' )['hours'], 'the banned hours start before the evening' );
		$this->assertSame( array( 5, '' ), array( $ban( '1:00', '5:00', 5 )['hours'], $ban( '1:00', '5:00', 5 )['cut'] ), 'a short stay is not cut' );
		$this->assertStringContainsString( 'overnight', $ban( '', '' )['cut'] );
		foreach ( array( array( '8:00', '18:00' ), array( '0:00', '24:00' ) ) as $h ) {
			$d = $ban( $h[0], $h[1] );
			$this->assertSame( array( '', 'banned', 0 ), array( $d['day'], $d['why'], $d['hours'] ), 'the drop-off hour itself is one of them' );
		}
	}

	public function test_a_rule_that_says_nothing_clear_of_the_night_brings_it_back_the_same_day(): void {
		foreach ( array(
			'the rules of Exampleton are not clear on overnight, so back the same day' => array( 'overnight' => 'unclear' ),
			'back the same day until the rules of Exampleton are read'                 => array( 'overnight' => 'unclear', 'street' => 'not_read', 'wait' => true ),
			'the rules of Exampleton are not read, so back the same day'               => array( 'overnight' => 'unclear', 'street' => 'not_read' ),
		) as $cut => $rule ) {
			$this->assertSame( array( 11, $cut ), array( $this->day( array(), $rule )['hours'], $this->day( array(), $rule )['cut'] ) );
		}
		$this->assertSame( 48, $this->day( array(), array( 'overnight' => 'allowed' ) )['hours'] );
	}

	public function test_an_hour_already_past_is_never_chosen_and_no_forecast_is_no_day(): void {
		$today = ZDZ_Test_Rpt::day( 0 );
		$this->assertSame( ZDZ_Test_Rpt::day( 1 ), $this->day( array(), array(), $today, array( $today, 13 ) )['day'] );
		$this->assertSame( $today, $this->day( array(), array(), $today, array( $today, 6 ) )['day'] );
		$this->assertSame( 'no forecast', $this->day( array(), array(), ZDZ_Test_Rpt::day( 20 ) )['why'] );
		$set = array( 'near' => array(), 'stay' => array( 'hours' => 24, 'weekend' => false ) );
		$this->assertSame( 'forecast down', ZRP_Trailer::choose_day( null, $set, array( 'name' => 'X', 'max_hours' => 72, 'stay_stated' => false, 'overnight' => 'allowed' ), $today, array( 'gust' => 20, 'evening' => 20 ) )['why'] );
		$om = ZDZ_Test_Rpt::om();
		$om['hourly']['wind_gusts_10m'][40] = null;
		$this->assertNull( ZRP_Trailer::gusts( $om, ZDZ_Test_Rpt::day( 1 ), 9, 24 ), 'an hour with no figure is no forecast for the stay' );
	}

	/* ── the whole search ──────────────────────────────────────────────────────── */

	public function test_one_sentence_gives_three_spots_and_a_spare(): void {
		$this->places();
		ZDZ_Test_Rpl::set( 'trailer_spread_m', 800 );
		list( $a, $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$this->assertSame( array( 'trailer', '3 spots · schools + entrances · 2 days · Lamp repair', array( 'Example Heights', 'Sample Park', 'Test Meadows' ) ), array( $a['route'], $a['says'], array_column( $a['areas'], 'name' ) ), 'a neighbourhood too close to another shares its area' );
		$asked = ZDZ_Test_Rpt::$asked['charts.prospect'][0];
		$this->assertSame( array( array( 'how_many' => 8, 'spread' => true, 'exclude' => array( 'hung_within_days' => null ) ), 'route-planner' ), array( $asked['recipe'], $asked['app'] ), 'door hangers lately are not held against a place' );
		$this->assertSame( array( 'NT' => 'Northtown' ), $a['waiting'], 'a town\'s rules are asked for as soon as the search names it' );
		$this->assertSame( array( 'a1-301', 'a0-101', 'a2-401' ), array_column( $p['spots'], 'id' ), 'the school by its entrance puts the second first' );
		$this->assertSame( array( 'a2-451' ), array_column( $p['spares'], 'id' ) );
		$scores = array_column( $p['spots'], 'score' );
		$this->assertTrue( $scores[0] > $scores[1] && $scores[1] > $scores[2] && $scores[0] <= 100 && $scores[2] > 0 );
		$all = array_values( $this->cards( $p ) );
		foreach ( $all as $i => $x ) {
			foreach ( array_slice( $all, $i + 1 ) as $y ) {
				$this->assertGreaterThanOrEqual( 800, ZRP_Spots::dist( array( $x['lat'], $x['lng'] ), array( $y['lat'], $y['lng'] ) ), 'apart (Quarry Ln is too near, and the rest of Example Pkwy is the same entrance)' );
			}
			foreach ( $x['reasons'] as $r ) {
				$this->assertSame( 'curb' === $r['k'], '' === $r['src'], 'every reason but the reminder says where it comes from' );
			}
		}
		$this->assertEqualsCanonicalizing( array( 'EX', 'NT', 'ST' ), array_keys( $p['rules'] ), 'every place seen, for the page\'s line' );
		$this->assertArrayNotHasKey( 'doorhangers.area_houses', ZDZ_Test_Rpt::$asked, 'no house is ever asked for' );
	}

	public function test_what_a_card_says(): void {
		$this->places();
		list( , $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$c = $this->cards( $p );
		$a = $c['a0-101'];
		$this->assertSame( array( 'Example Pkwy, just inside the entrance from Model Rd', 'the west side', 300, 5, 'ready', '60 ft', 'Lamp repair', '' ), array( $a['title'], $a['side'], $a['pass'], $a['subs'], $a['state'], $a['clear'], $a['sign'], $a['off'] ) );
		$this->assertSame( array( 'The way in and out for 5 subdivisions: about 300 homes drive past here.', 'No school within 0.5 mi of this spot.', 'Census, for the whole ZIP: 72% owner-occupied, 41% built before 1980.', 'No trailer here yet.' ), array_slice( array_column( $a['reasons'], 'text' ), 0, 4 ) );
		$b = $c['a1-301'];
		$this->assertStringContainsString( 'Example Elementary is 200 ft from here: for about 200 homes the way to it runs past this spot', $b['reasons'][1]['text'] );
		$this->assertStringContainsString( 'Days without school are not set', $b['reasons'][1]['text'], 'said, never guessed' );
		$this->assertSame( 'Example school map', $b['reasons'][1]['src'] );
		$this->assertSame( array( 7, 13, true ), array( $b['start'], $b['hours'], ZRP_Trailer::school_day( $b['day'] ) ) );
		$this->assertSame( 'Do it · ' . ZRP_Trailer::when( $b['day'], 7 ), $b['button'] );
		$this->assertSame( 'back by 8 pm (the rules of Exampleton let no trailer stand on its streets 1 am to 5 am, Section 45.21) · before the school run', $b['under'] );
		$this->assertSame( ZDZ_Test_Rpt::PAGE, $b['rule']['url'], 'the page its rule is on' );
		$n = $c['a2-401'];
		$this->assertSame( array( 'NT', 'the east side', 'reading', true, 'Waits until the rules of Northtown are read.' ), array( $n['rule']['jur'], $n['side'], $n['state'], $n['rule']['wait'], $n['off'] ), 'on the side whose place does not forbid it' );
	}

	public function test_a_spot_unlocks_when_its_places_rules_are_read(): void {
		$this->places();
		list( $a, $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$this->assertSame( array( 'NT' => 'Northtown' ), $p['waiting'] );
		ZDZ_Test_Rpt::$router->script = ZDZ_Test_Rpt::answers();
		ZRP_Rules::run( 'NT' );
		$p = ZDZ_Test_Rpt::call( 'pick', array( 'ask' => $a['ask'] ) );
		$this->assertSame( array( 'ready', array() ), array( $this->cards( $p )['a2-401']['state'], $p['waiting'] ) );
		ZRP_Rules::set_person( 'NT', self::OWNER, array( 'street' => 'not_allowed', 'section' => 'Section 9.9' ) );
		$p = ZDZ_Test_Rpt::call( 'pick', array( 'ask' => $a['ask'] ) );
		$this->assertArrayNotHasKey( 'a2-401', $this->cards( $p ), 'neither side lets it stand' );
		$this->assertNotEmpty( preg_grep( '/^Northtown: its rules let no sign trailer stand on a street .*Section 9\.9\. Spots on its streets are left out\.$/', $p['notes'] ) );
	}

	public function test_a_place_nobody_read_is_shown_and_never_offered(): void {
		ZDZ_Test_Rpl::set( 'trailer_read_rules', 0 );
		list( $a, $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$this->assertSame( array(), $a['waiting'] );
		foreach ( $this->cards( $p ) as $c ) {
			$this->assertSame( array( 'unclear', false ), array( $c['state'], $c['rule']['bookable'] ) );
			$this->assertStringContainsString( 'nobody has read the rules of', $c['off'] );
			$this->assertStringContainsString( 'rules not read yet', $c['rule']['line'] );
		}
		$this->assertSame( array(), ZDZ_Test_Rpt::$router->calls );
	}

	public function test_a_card_keeps_its_facts_for_the_person_who_asked(): void {
		$this->places();
		list( $a, $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$kept = get_transient( 'zrp_tr_' . $a['ask'] . '_cards' );
		$this->assertSame( self::ANN, $kept['uid'] );
		foreach ( $this->cards( $p ) as $id => $c ) {
			$f = $kept['cards'][ $id ];
			$this->assertSame( array( 'id', 'lat', 'lng', 'where', 'jur', 'day', 'start', 'hours', 'end', 'sign', 'schools' ), array_keys( $f ) );
			$this->assertSame( array( $c['lat'], $c['lng'], $c['rule']['jur'], $c['day'], $c['start'], $c['hours'], $c['sign'] ), array( $f['lat'], $f['lng'], $f['jur'], $f['day'], $f['start'], $f['hours'], $f['sign'] ) );
		}
		$this->assertSame( 'Example Pkwy & Model Rd', $kept['cards']['a0-101']['where'] );
		ZDZ_Test_Rpl::be( self::BO );
		foreach ( array( 'pick', 'area' ) as $route ) {
			$this->refused( 'gone', 410, ZDZ_Test_Rpt::call( $route, array( 'ask' => $a['ask'], 'key' => 'a0' ) ) );
		}
		ZDZ_Test_Rpl::be( self::ANN );
		$this->refused( 'gone', 410, ZDZ_Test_Rpt::call( 'pick', array( 'ask' => 'none' ) ) );
		$this->refused( 'gone', 410, ZDZ_Test_Rpt::call( 'pick', array( 'ask' => array( 'x' ) ) ) );
		$this->refused( 'no_area', 400, ZDZ_Test_Rpt::call( 'area', array( 'ask' => $a['ask'], 'key' => 'a9' ) ) );
		$GLOBALS['zdz_test_transients'][ 'zrp_tr_' . $a['ask'] ]['mode'] = 'signs';
		$this->refused( 'gone', 410, ZDZ_Test_Rpt::call( 'pick', array( 'ask' => $a['ask'] ) ) );
	}

	public function test_a_chip_changes_only_its_own_thing_and_the_button_runs_it_again(): void {
		ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$a = ZDZ_Test_Rpt::call( 'ask', array( 'near' => array( 'entrances', 'nonsense', array( 1 ) ) ) );
		$this->assertSame( array( array( 'entrances' ), 48, 'Lamp repair' ), array( $a['set']['near'], $a['set']['stay']['hours'], $a['set']['sign'] ) );
		$a = ZDZ_Test_Rpt::call( 'ask', array( 'weekend' => 1 ) );
		$this->assertSame( array( 'the weekend', array( 'entrances' ) ), array( $a['set']['stay']['label'], $a['set']['near'] ) );
		$a = ZDZ_Test_Rpt::call( 'ask', array( 'hours' => 72, 'weekend' => 0, 'count' => 99, 'sign' => 'Not on the list', 'where' => 'Northtown' ) );
		$this->assertSame( array( '3 days', 5, 'Lamp repair', array( 'kind' => 'place', 'text' => 'Northtown' ) ), array( $a['set']['stay']['label'], $a['set']['count'], $a['set']['sign'], $a['set']['where'] ) );
		$this->assertSame( 'Northtown', end( ZDZ_Test_Rpt::$asked['charts.prospect'] )['recipe']['near'] );
		$a = ZDZ_Test_Rpt::call( 'ask' );
		$this->assertSame( '5 spots · entrances · 3 days · Northtown · Lamp repair', $a['says'] );
		$this->assertSame( $a['says'], ZRP_Trailer::front_says( self::ANN ), 'what the button says is what it runs' );
		$this->assertSame( '3 spots · schools + entrances · 2 days · Rug cleaning', ZRP_Trailer::front_says( self::BO ), 'each person their own' );
		$this->assertSame( array( 'kind' => '', 'text' => '' ), ZDZ_Test_Rpt::call( 'ask', array( 'where' => ' ' ) )['set']['where'], 'an empty place is anywhere' );
		list( , $p ) = ZDZ_Test_Rpt::search( array( 'near' => array() ) );
		$this->assertStringContainsString( 'busiest streets', $p['says'] );
		foreach ( $p['spots'] as $c ) {
			$this->assertNotContains( 'school', array_column( $c['reasons'], 'k' ), 'schools not asked for: not said, and not scored' );
		}
	}

	public function test_an_address_is_never_kept(): void {
		$this->refused( 'where', 400, ZDZ_Test_Rpt::call( 'ask', array( 'where' => '4100 Example Dr' ) ) );
		$a = ZDZ_Test_Rpt::call( 'ask', array( 'where' => '4100 Example Dr 00001' ) );
		$this->assertSame( array( 'kind' => 'zip', 'text' => '00001' ), $a['set']['where'] );
		$a = ZDZ_Test_Rpt::call( 'ask', array( 'text' => 'park the trailer near 4100 Example Dr 00001' ) );
		$this->assertStringNotContainsString( 'Example Dr', json_encode( array( $a, $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'], ZDZ_Test_Rpt::$asked ) ) );
	}

	public function test_other_jobs_go_where_they_are_done(): void {
		$ask = function ( $text ) { return ZDZ_Test_Rpt::call( 'ask', array( 'text' => $text ) ); };
		$this->assertSame( 'survey', $ask( 'a drive-by survey' )['route'] );
		$this->assertSame( 'choose', $ask( 'hello there' )['route'] );
		if ( ! class_exists( 'ZRP_Hang' ) ) {
			$this->assertSame( array( 'plan', 'Northtown' ), array( $ask( 'hang door hangers in Northtown' )['route'], $ask( 'hang door hangers in Northtown' )['where']['text'] ) );
		}
		if ( ! class_exists( 'ZRP_Sign_Find' ) ) {
			$this->assertSame( 'choose', $ask( 'six yard signs in Northtown' )['route'] );
			$this->assertNotSame( '', $ask( 'six yard signs in Northtown' )['note'] );
		}
		$this->assertArrayNotHasKey( 'charts.prospect', ZDZ_Test_Rpt::$asked, 'nothing was searched for' );
		$r = $ask( 'near schools please' );
		$this->assertSame( array( 'trailer', array( 'schools' ) ), array( $r['route'], $r['set']['near'] ), 'no job named, but something of the trailer\'s heard' );
	}

	public function test_without_a_trailer_nothing_is_searched_for(): void {
		$GLOBALS['zdz_test_options']['zrp_settings']['mkt_trailers'] = array( 'old' => array( 'name' => 'Old trailer', 'active' => 0 ) );
		$this->refused( 'no_trailers', 409, ZDZ_Test_Rpt::call( 'ask' ) );
		$r = ZDZ_Test_Rpt::call( 'ask', array( 'text' => 'park the trailer' ) );
		$this->assertSame( array( 'choose', 'No trailer is set up on this site yet.' ), array( $r['route'], $r['note'] ) );
		$this->assertArrayNotHasKey( 'trailer', ZRP_Trailer::filter_boot( array(), self::ANN ), 'and the page keeps its own front' );
		ZDZ_Test_Rpl::filter( 'zrp_front_offers', function () { return true; } );
		$this->assertSame( 0, ZRP_Trailer::filter_boot( array(), self::ANN )['trailer']['park'], 'another part may offer something on it' );
	}

	public function test_what_the_page_starts_with(): void {
		$b = ZRP_Trailer::filter_boot( array( 'x' => 1 ), self::ANN );
		$this->assertSame( array( 1, 1, 1, 1, 1 ), array( $b['x'], $b['trailer']['park'], $b['trailer']['ready'], $b['trailer']['rules'], $b['trailer']['schools'] ) );
		$this->assertSame( array( 'Rug cleaning', 'Lamp repair' ), $b['trailer']['signs'] );
		ZDZ_Test_Rpt::without( 'doorhangers.area_roads' );
		$this->assertSame( 0, ZRP_Trailer::filter_boot( array(), self::ANN )['trailer']['ready'], 'no road map: no spots' );
		ZDZ_Test_Rpt::open();
		ZDZ_Test_Rpt::without( 'charts.prospect' );
		$this->assertSame( class_exists( 'ZRP_Zones' ) ? ZRP_Trailer::filter_boot( array(), self::ANN )['trailer']['ready'] : 0, ZRP_Trailer::filter_boot( array(), self::ANN )['trailer']['ready'] );
		$this->refused( 'no_ranker', 503, ZDZ_Test_Rpt::call( 'ask' ) );
	}

	public function test_a_ranker_that_refuses_or_asks_back_is_said(): void {
		ZDZ_Test_Rpt::$rank = array( 'success' => false, 'error' => 'clarify', 'message' => 'Which Northtown?' );
		$this->refused( 'clarify', 400, ZDZ_Test_Rpt::call( 'ask' ) );
		$this->assertSame( 'Which Northtown?', ZDZ_Test_Rpt::call( 'ask' )->get_error_message() );
		ZDZ_Test_Rpt::$rank = array( 'success' => true, 'denied' => true, 'message' => 'Not on your account.' );
		$this->refused( 'ranker_refused', 502, ZDZ_Test_Rpt::call( 'ask' ) );
		ZDZ_Test_Rpt::$rank = array( 'rows' => array( array( 'name' => 'Nowhere' ), 'x' ) );
		$this->refused( 'no_rows', 404, ZDZ_Test_Rpt::call( 'ask' ) );
	}

	public function test_a_map_that_did_not_answer(): void {
		$this->places();
		ZDZ_Test_Rpl::set( 'trailer_spread_m', 800 );
		$a = ZDZ_Test_Rpt::call( 'ask', array( 'text' => self::ASK ) );
		$this->refused( 'map_down', 502, ZDZ_Test_Rpt::call( 'pick', array( 'ask' => $a['ask'] ) ) );
		ZDZ_Test_Rpt::call( 'area', array( 'ask' => $a['ask'], 'key' => 'a0' ) );
		$p = ZDZ_Test_Rpt::call( 'pick', array( 'ask' => $a['ask'] ) );
		$this->assertSame( array( 'a0-101' ), array_keys( $this->cards( $p ) ) );
		$this->assertContains( 'The road map did not answer for Sample Park.', $p['notes'] );
	}

	public function test_the_forecast_down_or_old_is_said_on_the_card(): void {
		$this->places();
		ZDZ_Test_Rpt::forecast( null );
		list( $a, $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$this->assertSame( array( true, 'no_day', 'The forecast could not be read' ), array( $p['forecast_down'], $p['spots'][0]['state'], $p['spots'][0]['button'] ) );
		$at  = time() - 7200;
		$old = ZDZ_Test_Rpt::om() + array( 'stale' => $at );
		ZDZ_Test_Rpt::forecast( $old );
		$p = ZDZ_Test_Rpt::call( 'pick', array( 'ask' => $a['ask'] ) );
		$this->assertFalse( $p['forecast_down'] );
		$this->assertStringContainsString( 'From the forecast read ' . ZRP_Mkt::words( $at ), $p['spots'][0]['reasons'][4]['text'] );
	}

	public function test_schools_that_were_not_checked_are_never_said_to_be_missing(): void {
		$this->places();
		ZDZ_Test_Rpt::$schools = null;
		list( , $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$this->assertContains( 'The school map did not answer: schools were not checked here.', $p['notes'] );
		foreach ( $p['spots'] as $c ) {
			$this->assertSame( 'The school map did not answer: schools were not checked here.', array_column( $c['reasons'], 'text', 'k' )['school'] );
		}
	}

	public function test_schools_are_asked_for_a_little_beyond_the_area(): void {
		$box = ZDZ_Test_Rpt::box( 'B' );
		ZRP_Trailer::area_spots( $box );
		$g = json_decode( ZDZ_Test_Rpt::$posted[0][2]['geometry'], true );
		foreach ( array( ZRP_Spots::dist( array( $box['ymin'], $box['xmin'] ), array( $g['ymin'], $box['xmin'] ) ), ZRP_Spots::dist( array( $box['ymin'], $box['xmax'] ), array( $box['ymin'], $g['xmax'] ) ) ) as $m ) {
			$this->assertEqualsWithDelta( 800, $m, 15 );
		}
	}

	public function test_a_site_with_no_school_map(): void {
		$GLOBALS['zdz_test_options']['zrp_school_layer'] = array();
		$GLOBALS['zdz_test_options']['zdh_settings']     = array( 'osm_fallback' => 0 );
		if ( '' !== ZRP_Schools::source() ) {
			$this->markTestSkipped( 'the open street map answers for schools in this run' );
		}
		$a = ZDZ_Test_Rpt::call( 'ask', array( 'near' => array( 'schools', 'entrances' ) ) );
		$this->assertSame( array( array( 'entrances' ), array( 'No school map is set for this site, so schools are not part of this search.' ) ), array( $a['set']['near'], $a['notes'] ) );
	}

	public function test_the_kept_map_is_only_for_someone_the_roads_verb_would_answer(): void {
		$box = ZDZ_Test_Rpt::box( 'A' );
		ZRP_Trailer::area_spots( $box );
		ZRP_Trailer::area_spots( $box );
		$this->assertCount( 1, ZDZ_Test_Rpt::$asked['doorhangers.area_roads'], 'the same box is not asked again' );
		foreach ( array( 0, ZDZ_Test_Rpl::DEVICE ) as $u ) {
			ZDZ_Test_Rpl::be( $u );
			ZDZ_Capabilities::flush();
			$this->assertInstanceOf( WP_Error::class, ZRP_Trailer::area_spots( $box ), "not for $u" );
			$this->assertFalse( ZRP_REST::may(), 'who reaches no route at all' );
		}
		ZDZ_Test_Rpl::be( ZDZ_Test_Rpl::PV );
		$this->assertFalse( ZRP_REST::may() );
	}

	/* ── what other apps know of a street ──────────────────────────────────────── */

	public function test_the_surveys_tags_and_door_hangers_lately(): void {
		$this->places();
		$tag = function ( $label, $level = 'street' ) { return array( 'label' => $label, 'level' => $level, 'notes' => 1 ); };
		ZDZ_Test_Rpt::$tags = array( array( 'street' => 'Example Pkwy', 'street_key' => 'example pkwy', 'tags' => array( 'corner_lots' => $tag( 'Corner lots' ), 'hoa_gated' => $tag( 'HOA / gated community' ), 'solar' => $tag( 'Solar roof', 'seen' ) ) ), array( 'street' => 'Sample Way', 'street_key' => 'sample way', 'tags' => array( 'no_solicit_signs' => $tag( 'No-solicitation' ) ) ) );
		ZDZ_Test_Rpt::$hung = array(
			array( 'street' => 'Example Pkwy', 'date' => ZDZ_Test_Rpt::day( -5 ), 'status' => 'done' ),
			array( 'street' => 'Example Pkwy', 'date' => ZDZ_Test_Rpt::day( -9 ), 'status' => 'done' ),
			array( 'street' => 'Sample Way', 'date' => ZDZ_Test_Rpt::day( 0 ), 'status' => 'planned' ),
			array( 'street' => 'Test Ave', 'date' => ZDZ_Test_Rpt::day( 0 ), 'status' => 'in_progress' ),
		);
		list( , $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$say = array_map( function ( $c ) { return array_column( $c['reasons'], 'text', 'k' ); }, $this->cards( $p ) );
		$this->assertSame( 'Seen on the survey: Corner lots, on Example Pkwy.', $say['a0-101']['survey'], 'what speaks for the street: a gate does not, and neither does what was seen at one house' );
		$this->assertArrayNotHasKey( 'survey', $say['a1-301'] );
		$this->assertSame( 'No trailer here yet. Door hangers went on Example Pkwy 5 days ago.', $say['a0-101']['fresh'] );
		$this->assertSame( array( 'No trailer here yet.', 'No trailer here yet.' ), array( $say['a1-301']['fresh'], $say['a2-401']['fresh'] ), 'a route only planned, or not finished, is not said to have been walked' );
		$c = $this->cards( $p )['a0-101'];
		$this->assertSame( array( 1.0, 0.5 ), array( $c['parts']['survey'], $c['parts']['fresh'] ) );
	}

	public function test_the_score(): void {
		$all  = array( 'homes' => 1.0, 'schools' => 1.0, 'fit' => 1.0, 'survey' => 1.0, 'fresh' => 1.0, 'weather' => 1.0 );
		$with = array( 'near' => array( 'schools' ) );
		$this->assertSame( array( 100, 0, 35, 25 ), array( ZRP_Trailer::total( $all, $with ), ZRP_Trailer::total( array(), $with ), ZRP_Trailer::total( array( 'homes' => 1.0 ), $with ), ZRP_Trailer::total( array( 'schools' => 1.0 ), $with ) ) );
		$this->assertSame( array( 100, 0 ), array( ZRP_Trailer::total( $all, array( 'near' => array() ) ), ZRP_Trailer::total( array( 'schools' => 1.0 ), array( 'near' => array() ) ) ), 'schools weigh nothing unless they were asked for' );
		$fit = function ( $row, $meta = array() ) { return ZRP_Trailer::fit_of( $row, $meta ); };
		$this->assertSame( array( 0.5, array() ), array( $fit( array() )['score'], $fit( array() )['words'] ), 'nothing known: even' );
		$this->assertSame( array( 0.6, 0.55 ), array( $fit( array( 'mix' => 60 ) )['score'], $fit( array( 'mix' => 60, 'ingredients' => array( 'owners' => array( 'score' => 50 ) ) ) )['score'] ) );
		$this->assertSame( array( '72% owner-occupied', '40% older homes' ), $fit( array( 'ingredients' => array( 'owners' => array( 'value' => 0.72 ), 'older_homes' => array( 'value' => 40 ) ) ) )['words'] );
	}

	/* ── a map that does not say whose street it is ────────────────────────────── */

	public function test_a_map_that_names_no_place(): void {
		$c = array( 'left_jurisdiction' => '', 'right_jurisdiction' => '', 'edge' => 1 );
		$this->assertSame( $c, ZRP_Trailer::with_place( $c ), 'nobody\'s, until the business says' );
		ZDZ_Test_Rpl::set( 'rules_default_place', 'ex' );
		$this->assertSame( array( 'EX', 'EX', true ), array_values( array_intersect_key( ZRP_Trailer::with_place( $c ), array( 'left_jurisdiction' => 1, 'right_jurisdiction' => 1, 'assumed' => 1 ) ) ) );
		$border = array( 'left_jurisdiction' => 'NT', 'right_jurisdiction' => '', 'edge' => 1 );
		$this->assertSame( $border, ZRP_Trailer::with_place( $border ), 'a code on one side only is a border: the other stays unknown' );
		ZDZ_Test_Rpl::set( 'rules_default_place', 'ZZ' );
		$this->assertSame( $c, ZRP_Trailer::with_place( $c ), 'a place on no list is no place' );
		ZDZ_Test_Rpl::filter( 'zrp_spot_jurisdiction', function ( $code, $cand ) { return 1 === $cand['edge'] ? 'nt' : $code; } );
		$this->assertSame( 'NT', ZRP_Trailer::with_place( $c )['left_jurisdiction'] );
	}

	public function test_its_cards_say_that_the_map_did_not(): void {
		$this->places();
		$plain = $GLOBALS['zdz_test_filters']['zdz_register_capabilities'];
		ZDZ_Test_Rpl::filter( 'zdz_register_capabilities', function ( $x ) use ( $plain ) {
			$v = $plain( $x );
			$v['doorhangers.area_roads']['callback'] = function ( $a ) {
				return array( 'success' => true, 'segments' => array_map( function ( $s ) { return array( 'left_jurisdiction' => '', 'right_jurisdiction' => '' ) + $s; }, ZDZ_Test_Rpt::roads_in( $a['envelope'] ) ) );
			};
			return $v;
		} );
		ZDZ_Capabilities::flush();
		list( , $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$this->assertSame( array( array( 'unclear', 'Not offered: it is not known whose rules hold here.' ), array() ), array( array( $p['spots'][0]['state'], $p['spots'][0]['off'] ), $p['rules'] ) );
		ZDZ_Test_Rpl::set( 'rules_default_place', 'EX' );
		list( , $p ) = ZDZ_Test_Rpt::search( array( 'text' => self::ASK ) );
		$this->assertSame( array( 'ready', true ), array( $p['spots'][0]['state'], $p['spots'][0]['rule']['assumed'] ) );
		$this->assertStringContainsString( 'does not say whose street this is. It is taken to be in Exampleton', array_column( $p['spots'][0]['reasons'], 'text', 'k' )['place'] );
	}

	/* ── settings ──────────────────────────────────────────────────────────────── */

	public function test_settings_are_held_to_their_limits(): void {
		$s = ZRP_Trailer::clean_settings( array( 'trailer_gust_mph' => 500, 'trailer_evening' => 3, 'trailer_spread_m' => 'x', 'trailer_rules_cap_usd' => 99, 'trailer_reread_days' => 1, 'trailer_read_rules' => 'on', 'rules_default_place' => "ex'; DROP", 'rules_region_words' => array( 'x' ), 'other' => 5 ) );
		$this->assertSame( array( 100, 12, 500, 5.0, 7, 1, 0, '', '', 5 ), array( $s['trailer_gust_mph'], $s['trailer_evening'], $s['trailer_spread_m'], $s['trailer_rules_cap_usd'], $s['trailer_reread_days'], $s['trailer_read_rules'], $s['trailer_read_ahead'], $s['rules_default_place'], $s['rules_region_words'], $s['other'] ) );
		$this->assertSame( array( 'gust' => 20, 'evening' => 20, 'spread' => 500 ), ZRP_Trailer::settings() );
		ZDZ_Test_Rpl::set( 'trailer_gust_mph', 18.64 );
		$this->assertSame( 18.6, ZRP_Trailer::settings()['gust'] );
	}

	public function test_an_area_is_as_wide_anywhere(): void {
		foreach ( array( 0, 25, 33, -35 ) as $lat ) {
			$this->assertEqualsWithDelta( 1165, ZRP_Trailer::half_lng( $lat ) * 111320 * cos( deg2rad( $lat ) ), 1 );
		}
		foreach ( array( 45, 60, 89 ) as $lat ) {
			$this->assertLessThanOrEqual( 0.026, 2 * ZRP_Trailer::half_lng( $lat ), 'and never wider than the roads verb answers' );
		}
	}
}
