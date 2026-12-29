<?php
/**
 * Route Planner: where a trailer may stand, from the road map alone, and the schools near it.
 *
 *   - Homes leave by the nearer end of their street; the street just inside an entrance has every home behind it.
 *   - A spot keeps its distance from the cross street's edge at both ends, those just past a break in the map included.
 *   - Heading out, right and left are the right way round, and each side answers to its own place.
 *   - A major road, a street with no name and one whose kind the map does not say are never a place to stand.
 *   - A street that runs out of the box is not counted toward an entrance inside it.
 *   - Schools: only the kinds the business named, never a virtual one; a map that is down is said and not asked at once again.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-trailer.php';

final class RoutePlannerTrailerSpotsTest extends TestCase {

	protected function setUp(): void { ZDZ_Test_Rpt::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpt::close(); }

	/** The candidates of a box, by their road's id. */
	private function spots( $where, array $opts = array() ): array {
		$box = ZDZ_Test_Rpt::box( $where );
		return array_column( ZRP_Spots::candidates( ZDZ_Test_Rpt::roads_in( $box ), $opts + array( 'box' => $box ) )['candidates'], null, 'edge' );
	}

	public function test_the_street_inside_an_entrance_has_every_home_behind_it(): void {
		$c   = $this->spots( 'A' );
		$top = reset( $c );
		$this->assertSame( array( 101, 300, array( 501, 502, 503, 504, 505 ), true, 'Model Rd', 'Model Rd' ), array( $top['edge'], $top['pass'], $top['subs'], $top['at_entry'], $top['major'], $top['cross'] ) );
		$this->assertSame( array( 240, 180, 120, 60 ), array( $c[102]['pass'], $c[103]['pass'], $c[104]['pass'], $c[105]['pass'] ), 'fewer pass further in' );
		$this->assertCount( 4, $c[102]['subs'] );
		$this->assertSame( array( false, 'Example Pkwy' ), array( $c[102]['at_entry'], $c[102]['street'] ) );
		$this->assertSame( array( 120, true ), array( $c[201]['pass'], $c[201]['entrance'] !== $top['entrance'] ), 'another entrance, with its own homes' );
		$this->assertArrayNotHasKey( 106, $c, 'no homes beyond it' );
		$this->assertSame( array(), array_filter( $c, function ( $x ) { return 'major' === $x['kind']; } ) );
		$near = $this->spots( 'A', array( 'entrances' => true ) );
		$this->assertSame( array_keys( array_filter( $c, function ( $x ) { return $x['in_m'] <= ZRP_Spots::ENTRANCE_M; } ) ), array_keys( $near ) );
	}

	public function test_a_spot_is_clear_of_both_corners(): void {
		$c = $this->spots( 'A' )[101];
		$this->assertSame( array( 15.0, 6.0 ), array( $c['w_near'], $c['w_far'] ), 'half a major road at the entrance, half a local street at the far end' );
		foreach ( array( 50, 100 ) as $ft ) {
			$corner = $ft * ZRP_Spots::FT;
			$s      = ZRP_Spots::place( $c, $corner, 'right' );
			$from   = array( $s['lat'], $c['path'][0][1] );
			$front  = ZRP_Spots::dist( $c['path'][0], $from ) - ZRP_Spots::trailer_m() / 2 - 15;
			$back   = ZRP_Spots::dist( end( $c['path'] ), $from ) - ZRP_Spots::trailer_m() / 2 - 6;
			$this->assertGreaterThanOrEqual( $corner - 0.05, $front, "$ft ft past the main road's edge, measured on the map" );
			$this->assertGreaterThanOrEqual( $corner - 0.05, $back );
			$this->assertGreaterThanOrEqual( $corner - 0.01, $s['end_m'] );
		}
		$this->assertNull( ZRP_Spots::place( $c, 300 * ZRP_Spots::FT, 'right' ), 'a street 110 m long cannot keep 300 ft clear of both corners' );
		$short = array( 'path' => array( $c['path'][0], array( $c['path'][0][0] + 55 / 110540, $c['path'][0][1] ) ), 'len' => 55.0 ) + $c;
		$this->assertNull( ZRP_Spots::place( $short, 15.24, 'right' ) );
		$this->assertNotNull( ZRP_Spots::place( array( 'w_far' => 0.0 ) + $short, 15.24, 'right' ), 'with nothing crossing at its far end it fits' );
	}

	public function test_the_longest_trailer_entered_is_the_one_that_must_fit(): void {
		$this->assertSame( round( 20 * 0.3048, 3 ), round( ZRP_Spots::trailer_m(), 3 ) );
		$c = $this->spots( 'A' )[101];
		$a = ZRP_Spots::place( $c, 15.24, 'right' );
		$GLOBALS['zdz_test_options']['zrp_settings']['mkt_trailers']['big']['length_ft'] = 40;
		$this->assertGreaterThan( $a['in_m'] + 2, ZRP_Spots::place( $c, 15.24, 'right' )['in_m'], 'a longer one stands further in' );
		$GLOBALS['zdz_test_options']['zrp_settings']['mkt_trailers'] = array( 'a' => array( 'name' => 'A', 'active' => 1 ) );
		$this->assertSame( ZRP_Spots::TRAILER_M, ZRP_Spots::trailer_m(), 'no length entered: the least one' );
	}

	public function test_a_corner_just_past_a_break_in_the_map_counts(): void {
		// Long St is drawn in two pieces that meet 12 m in from Model Rd, where nothing crosses
		$s = array(
			ZDZ_Test_Rpt::seg( 1, 'Model Rd', 1, 2, array( 40.0, -90.01 ), array( 40.0, -90.0 ), 'major' ),
			ZDZ_Test_Rpt::seg( 2, 'Long St', 2, 3, array( 40.0, -90.0 ), array( 40.0 + 12 / 110540, -90.0 ), 'local' ),
			ZDZ_Test_Rpt::seg( 3, 'Long St', 3, 4, array( 40.0 + 12 / 110540, -90.0 ), array( 40.0 + 150 / 110540, -90.0 ), 'local', 60 ),
		);
		$c = array_column( ZRP_Spots::candidates( $s )['candidates'], null, 'edge' );
		$this->assertSame( array( 0.0, array( array( 12.0, 15.0 ) ) ), array( $c[3]['w_near'], $c[3]['behind'] ) );
		$p = ZRP_Spots::place( $c[3], 15.24, 'right' );
		$this->assertGreaterThanOrEqual( 15 + 15.24, 12 + $p['in_m'] - ZRP_Spots::trailer_m() / 2 + 0.05, 'measured from the main road, not from the break' );
	}

	public function test_right_and_left_answer_to_their_own_place(): void {
		$a = ZRP_Spots::place( $this->spots( 'A' )[101], 15.24, 'right' );
		$this->assertSame( array( 'west', 'EX', 270 ), array( $a['side'], $a['jur'], $a['heading'] ), 'heading out is south, so the right is west' );
		$this->assertLessThan( -90.0, $a['lng'] );
		$c = $this->spots( 'C' )[401];
		$r = ZRP_Spots::place( $c, 15.24, 'right' );
		$l = ZRP_Spots::place( $c, 15.24, 'left' );
		$this->assertSame( array( 'ST', 'west', 'NT', 'east' ), array( $r['jur'], $r['side'], $l['jur'], $l['side'] ) );
		// the same street drawn the other way round, its sides named the other way too: the same answer
		$flip = array_map( function ( $s ) { return 'Test Ave' === $s['name'] ? array( 'path' => array_reverse( $s['path'] ), 'fnode' => $s['tnode'], 'tnode' => $s['fnode'], 'left_jurisdiction' => $s['right_jurisdiction'], 'right_jurisdiction' => $s['left_jurisdiction'] ) + $s : $s; }, ZDZ_Test_Rpt::roads_in( ZDZ_Test_Rpt::box( 'C' ) ) );
		$f    = array_column( ZRP_Spots::candidates( $flip )['candidates'], null, 'edge' )[401];
		$this->assertSame( array( $r['jur'], $r['side'], $r['lat'], $r['lng'] ), array_values( array_intersect_key( array_merge( array_flip( array( 'jur', 'side', 'lat', 'lng' ) ), ZRP_Spots::place( $f, 15.24, 'right' ) ), array( 'jur' => 1, 'side' => 1, 'lat' => 1, 'lng' => 1 ) ) ) );
	}

	public function test_what_is_never_a_place_to_stand(): void {
		$with = function ( array $more ) {
			$s = array_map( function ( $x ) use ( $more ) { return 101 === $x['id'] ? $more + $x : $x; }, ZDZ_Test_Rpt::roads_in( ZDZ_Test_Rpt::box( 'A' ) ) );
			return array_column( ZRP_Spots::candidates( $s )['candidates'], null, 'edge' );
		};
		foreach ( array( 'private', 'alley', 'unpaved', '' ) as $kind ) {
			$c = $with( array( 'kind' => $kind ) );
			$this->assertArrayNotHasKey( 101, $c, "a road of kind \"$kind\"" );
			$this->assertSame( 240, $c[102]['pass'], 'though its homes still drive over it' );
		}
		$this->assertArrayNotHasKey( 101, $with( array( 'name' => '' ) ), 'one with no name' );
		$this->assertSame( array(), $with( array( 'kind' => 'walkway' ) )[102] ?? array(), 'nobody drives over a walkway: what is behind it has no way out' );
	}

	public function test_a_map_that_does_not_say_what_kind_a_road_is(): void {
		$bare = array_map( function ( $s ) { return array( 'kind' => '' ) + $s; }, ZDZ_Test_Rpt::roads_in( ZDZ_Test_Rpt::box( 'A' ) ) );
		$this->assertSame( array( array(), 'no_kinds' ), array( ZRP_Spots::candidates( $bare )['candidates'], ZRP_Spots::candidates( $bare )['why'] ) );
		$quiet = array_filter( ZDZ_Test_Rpt::roads_in( ZDZ_Test_Rpt::box( 'A' ) ), function ( $s ) { return 'major' !== $s['kind']; } );
		$this->assertSame( 'no_entrance', ZRP_Spots::candidates( $quiet )['why'] );
		$empty = array_map( function ( $s ) { return array( 'homes' => 0 ) + $s; }, ZDZ_Test_Rpt::roads() );
		$this->assertSame( 'none_passing', ZRP_Spots::candidates( $empty )['why'] );
		$this->assertTrue( ZRP_Spots::is_major( array( 'kind' => '', 'busy' => true ) ), 'of no known kind, but hard to cross' );
		$this->assertFalse( ZRP_Spots::is_major( array( 'kind' => 'local', 'busy' => true ) ) );
	}

	public function test_a_street_that_leaves_the_box_and_a_court_drawn_as_a_loop(): void {
		$s   = array(
			ZDZ_Test_Rpt::seg( 1, 'North Rd', 1, 2, array( 40.0, -90.005 ), array( 40.0, -90.0 ), 'major' ),
			ZDZ_Test_Rpt::seg( 2, 'Link St', 2, 3, array( 40.0, -90.0 ), array( 40.003, -90.0 ), 'local', 10 ),
			ZDZ_Test_Rpt::seg( 3, 'Link St', 3, 4, array( 40.003, -90.0 ), array( 40.006, -90.0 ), 'local', 10 ),
			ZDZ_Test_Rpt::seg( 4, 'Link St', 4, 5, array( 40.006, -90.0 ), array( 40.012, -90.0 ), 'local', 200 ),
		);
		$box = array( 'xmin' => -90.01, 'ymin' => 39.995, 'xmax' => -89.99, 'ymax' => 40.009 );
		$this->assertSame( array(), ZRP_Spots::candidates( $s, array( 'box' => $box ) )['candidates'], 'its 200 homes may leave by the end the map did not send' );
		$this->assertCount( 3, ZRP_Spots::candidates( $s )['candidates'] );
		$loop = array( $s[0], $s[1], $s[2], ZDZ_Test_Rpt::seg( 9, 'Loop Ct', 3, 3, array( 40.003, -90.0 ), array( 40.003, -89.999 ), 'local', 50 ) );
		$top  = ZRP_Spots::candidates( $loop )['candidates'][0];
		$this->assertSame( array( 2, 70 ), array( $top['edge'], $top['pass'] ), 'the homes of a court drawn as one loop leave by its node' );
	}

	/* ── schools ───────────────────────────────────────────────────────────────── */

	public function test_only_the_schools_families_drive_to(): void {
		$box = ZDZ_Test_Rpt::box( 'B' );
		$got = ZRP_Schools::in_box( $box );
		$this->assertSame( array( 'Example Elementary', 'Example Private Prep' ), array_column( $got, 'name' ), 'no virtual one, and no kind the business did not name; capitals made readable' );
		$this->assertSame( array( 'elementary', 'private' ), array_column( $got, 'kind' ) );
		ZRP_Schools::in_box( $box );
		$this->assertCount( 1, ZDZ_Test_Rpt::$posted, 'the same box is asked once a day' );
		$this->assertSame( array( 'POST', ZDZ_Test_Rpt::LAYER['url'], 'SCHNAME,SHORT,TYP' ), array( ZDZ_Test_Rpt::$posted[0][0], ZDZ_Test_Rpt::$posted[0][1], ZDZ_Test_Rpt::$posted[0][2]['outFields'] ), 'by the layer\'s own names' );
		$c = array_values( $this->spots( 'B', array( 'schools' => $got ) ) );
		$this->assertSame( array( 301, 'Example Elementary', 200 ), array( $c[0]['edge'], $c[0]['school']['name'], $c[0]['school']['pass'] ), 'every home\'s way to it runs past the entrance' );
		$this->assertLessThan( 120, $c[0]['school']['m'] );
	}

	public function test_a_school_map_that_is_down_is_said_and_left_alone_for_a_while(): void {
		ZDZ_Test_Rpt::$schools = null;
		$box = ZDZ_Test_Rpt::box( 'B' );
		$this->assertSame( 'schools_down', ZRP_Schools::in_box( $box )->get_error_code(), 'never an empty list' );
		$this->assertSame( 'schools_down', ZRP_Schools::in_box( $box )->get_error_code() );
		$this->assertCount( 1, ZDZ_Test_Rpt::$posted, 'not asked again at once' );
	}

	public function test_the_layer_is_checked_and_without_one_the_open_map_is_asked(): void {
		foreach ( array( 'http://maps.example.com/x/query', 'https://maps.example.com/x/query?token=1', 'javascript:alert(1)', array() ) as $bad ) {
			$this->assertSame( '', ZRP_Schools::clean_layer( array( 'url' => $bad ) )['url'] );
		}
		$l = ZRP_Schools::clean_layer( array( 'url' => 'https://maps.example.com/x/query', 'fields' => array( 'name' => "x' OR 1=1" ), 'kinds' => array( 'A' => 'elementary', 'B' => 'prison' ) ) );
		$this->assertSame( array( 'name', array( 'A' => 'elementary' ) ), array( $l['fields']['name'], $l['kinds'] ) );
		unset( $GLOBALS['zdz_test_options']['zrp_school_layer'] );
		$GLOBALS['zdz_test_options']['zdh_settings'] = array( 'osm_fallback' => 0 );
		if ( ! ZDH_Geo::osm_on() ) {
			$this->assertSame( array( '', 'no_source' ), array( ZRP_Schools::source(), ZRP_Schools::in_box( ZDZ_Test_Rpt::box( 'B' ) )->get_error_code() ), 'the open map turned off in Doorhangers\' settings' );
		}
		$GLOBALS['zdz_test_options']['zdh_settings'] = array( 'osm_fallback' => 1 );
		$this->assertSame( 'osm', ZRP_Schools::source() );
		$e = function ( $name, array $more ) { return $more + array( 'tags' => array( 'amenity' => 'school', 'name' => $name ) ); };
		ZDZ_Outbound::$transport = function ( $how, $method, $url, $args ) use ( $e ) {
			ZDZ_Test_Rpt::$posted[] = array( $method, $url, $args['body'] );
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'elements' => array( $e( 'Example Elementary', array( 'type' => 'way', 'center' => array( 'lat' => 40.001, 'lon' => -89.95 ) ) ), $e( 'Example Elementary', array( 'type' => 'node', 'lat' => 40.0015, 'lon' => -89.95 ) ), $e( 'Example Online School', array( 'type' => 'node', 'lat' => 40.001, 'lon' => -89.95 ) ) ) ) ) );
		};
		$got = ZRP_Schools::in_box( ZDZ_Test_Rpt::box( 'B' ) );
		$this->assertSame( array( array( 'Example Elementary', 'other' ) ), array_map( function ( $s ) { return array( $s['name'], $s['kind'] ); }, $got ), 'its gate and its grounds are one school' );
		$this->assertSame( ZDH_Geo::OVERPASS, ZDZ_Test_Rpt::$posted[0][1] );
	}
}
