<?php
/**
 * Doorhangers' streets: what kind of road a segment is, how many homes are on it, what it is like to walk.
 *
 *   - A region's own codes are read once, with the region's own list; the app only ever sees a kind of road.
 *   - A field a region did not name is never asked for; an odd value is left empty, never passed on.
 *   - The open map's long roads are cut at their crossings, and its houses tied to their own street.
 *   - doorhangers.area_roads gives roads and counts, never a house, and an error is never an empty answer.
 *   - What the hub knows of a street is turned to run the way the segment is drawn; without the hub nothing changes.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/doorhangers-doubles.php';

final class DoorhangersStreetsTest extends ZDhW_Case {

	const BOX = array( 'xmin' => -100.004, 'ymin' => 39.998, 'xmax' => -99.996, 'ymax' => 40.004 );

	private static function by_id( $segments ): array {
		$out = array();
		foreach ( (array) $segments as $s ) {
			$out[ $s['id'] ] = $s;
		}
		return $out;
	}

	/* ── The region's own words, and the app's ─────────────────────────────────── */

	public function test_an_address_source_keeps_only_road_kinds_the_app_knows(): void {
		$s = ZDH_Geo::clean_source( array(
			'base'         => 'https://gis.example.com/x/',
			'road_kinds'   => array( 7 => 'private', 'n1' => 'local', 'X' => 'motorway', '<b>' => 'local', '' => 'local', 'Y' => array( 'local' ) ),
			'busy_classes' => array( 'a', 'A', 6, '; DROP', array(), '' ),
			'busy_speed'   => 400,
		) );
		$this->assertSame( array( 7 => 'private', 'N1' => 'local' ), $s['road_kinds'], 'codes in capitals; an unknown kind or an unreadable code is dropped' );
		$this->assertSame( array( 'A', '6' ), $s['busy_classes'] );
		$this->assertSame( 200, $s['busy_speed'] );
		$empty = ZDH_Geo::clean_source( array( 'base' => 'https://gis.example.com/x/' ) );
		$this->assertSame( array( array(), array(), 0 ), array( $empty['road_kinds'], $empty['busy_classes'], $empty['busy_speed'] ), 'nothing said, nothing assumed' );
	}

	public function test_a_road_is_told_by_the_regions_own_list_and_no_other(): void {
		$s = ZDH_Geo::clean_source( array( 'base' => 'https://gis.example.com/x/', 'road_kinds' => array( '3' => 'major', '5' => 'local', '7' => 'private' ), 'busy_classes' => array( 'K' ), 'busy_speed' => 35 ) );
		$this->assertSame( array( 'major', 1 ), ZDH_Geo::road_kind( '3', 'L', 25, $s ) );
		$this->assertSame( array( 'local', 0 ), ZDH_Geo::road_kind( '5', 'L', 50, $s ), 'a speed says nothing once a code is there' );
		$this->assertSame( array( 'local', 1 ), ZDH_Geo::road_kind( '5', 'k', null, $s ), 'busy by its road class, whatever its kind' );
		$this->assertSame( array( 'private', 0 ), ZDH_Geo::road_kind( '7', '', null, $s ) );
		$this->assertSame( array( '', 0 ), ZDH_Geo::road_kind( '9', '', null, $s ), 'a code the region did not explain is not known, never guessed' );
		$this->assertSame( array( '', 1 ), ZDH_Geo::road_kind( '', '', 40, $s ), 'with no code at all, its speed' );
		$this->assertSame( array( '', 0 ), ZDH_Geo::road_kind( '', '', 'x', $s ) );
		$none = ZDH_Geo::source_defaults();
		$this->assertSame( array( '', 0 ), ZDH_Geo::road_kind( '3', 'A', 60, $none ), 'no region set: nothing is known, nothing is busy' );
	}

	public function test_the_open_maps_roads_are_kinds_too(): void {
		$this->assertSame( array( 'major', 1 ), ZDH_Geo::osm_kind( 'primary' ) );
		$this->assertSame( array( 'ramp', 1 ), ZDH_Geo::osm_kind( 'primary_link' ) );
		$this->assertSame( array( 'collector', 0 ), ZDH_Geo::osm_kind( 'tertiary' ) );
		$this->assertSame( array( 'local', 0 ), ZDH_Geo::osm_kind( 'Residential' ) );
		$this->assertSame( array( 'private', 0 ), ZDH_Geo::osm_kind( 'residential', 'private' ) );
		$this->assertSame( array( 'major', 1 ), ZDH_Geo::osm_kind( 'primary', 'private' ), 'a busy road stays busy' );
		$this->assertSame( array( '', 0 ), ZDH_Geo::osm_kind( 'raceway' ) );
	}

	public function test_a_field_the_region_did_not_name_is_never_asked_for(): void {
		$GLOBALS['zdz_test_options'][ ZDH_Geo::SOURCE_OPTION ] = array( 'base' => 'https://gis.example.com/x/', 'layers' => array( 'roads' => 'Road_Lines' ), 'fields' => array( 'roads' => array( 'segment_class' => 'SEG_KIND', 'road_class' => 'SEG_KIND' ) ) );
		$asked = explode( ',', ZDH_Geo::out_fields( 'roads' ) );
		$this->assertContains( 'SEG_KIND', $asked );
		$this->assertSame( 1, count( array_keys( $asked, 'SEG_KIND', true ) ), 'a field that answers for two names is asked once' );
		foreach ( array( 'speed', 'length', 'subdivision', 'left_jurisdiction', '' ) as $k ) {
			$this->assertNotContains( $k, $asked, 'an unnamed field is not asked for: ' . $k );
		}
		$json = ZDH_Geo::canon( 'roads', array( 'features' => array( array( 'attributes' => array( 'seg_kind' => '3', 'speed' => 45, 'n' => 9 ) ) ) ) );
		$this->assertSame( array( 'road_class' => '3', 'segment_class' => '3' ), $json['features'][0]['attributes'], 'one field, both names; the rest dropped' );
	}

	public function test_a_segment_carries_its_kind_and_the_regions_own_words(): void {
		$segs = self::by_id( ZDH_Geo::segments_in_envelope( self::BOX ) );
		$oak  = $segs[501];
		$this->assertSame( array( 'local', 0, 'L', 'N1', 9101, 'SP', 'SP', 25, 400.4 ), array( $oak['kind'], $oak['busy'], $oak['road_class'], $oak['segment_class'], $oak['subdivision'], $oak['left_jurisdiction'], $oak['right_jurisdiction'], $oak['speed'], $oak['length_ft'] ) );
		$this->assertSame( array( 'collector', 1, 'NT' ), array( $segs[503]['kind'], $segs[503]['busy'], $segs[503]['right_jurisdiction'] ), 'a collector of a busy road class' );
		$this->assertSame( array( 'major', 1 ), array( $segs[505]['kind'], $segs[505]['busy'] ) );
		$elm = $segs[504];
		$this->assertSame( array( 'private', '', null, '', null, null ), array( $elm['kind'], $elm['road_class'], $elm['subdivision'], $elm['left_jurisdiction'], $elm['speed'], $elm['length_ft'] ), 'odd values are left empty, never passed on' );
	}

	/* ── The open map: roads cut at crossings, houses tied to their street ─────── */

	private static function way( $id, array $nodes, array $path, $name, $highway = 'residential' ): array {
		list( $kind, $busy ) = ZDH_Geo::osm_kind( $highway );
		return array( 'id' => $id, 'nodes' => $nodes, 'path' => $path, 'name' => $name, 'kind' => $kind, 'busy' => $busy, 'road_class' => $highway );
	}

	public function test_a_long_road_is_cut_where_another_crosses_it(): void {
		$oak = self::way( 9001, array( 1, 2, 3, 4 ), array( array( 40.0, -100.0 ), array( 40.001, -100.0 ), array( 40.002, -100.0 ), array( 40.003, -100.0 ) ), 'Oak St' );
		$elm = self::way( 9002, array( 8, 3, 9 ), array( array( 40.002, -100.001 ), array( 40.002, -100.0 ), array( 40.002, -99.999 ) ), 'Elm Ct' );
		$s   = ZDH_Geo::way_segments( array( $oak, $elm ) );
		$this->assertSame( array( array( 1, 3 ), array( 3, 4 ), array( 8, 3 ), array( 3, 9 ) ), array_map( function ( $x ) { return array( $x['fnode'], $x['tnode'] ); }, $s ) );
		$this->assertSame( 4, count( array_unique( array_column( $s, 'id' ) ) ), 'each piece has an id of its own' );
		$this->assertCount( 3, $s[0]['path'], 'a bend with no crossing stays inside its piece' );
		$again = ZDH_Geo::way_segments( array( $elm, $oak ) );
		$this->assertEqualsCanonicalizing( array_column( $s, 'id' ), array_column( $again, 'id' ), 'the same stretch has the same id in every answer' );
		$alone = ZDH_Geo::way_segments( array( $oak ) );
		$this->assertSame( array( 9001 ), array_column( $alone, 'id' ), 'an uncut road keeps its own id' );
		$this->assertLessThan( 2 ** 53, max( array_column( $s, 'id' ) ), 'an id a page can hold exactly' );
	}

	public function test_a_loop_that_meets_nothing_still_runs_between_two_corners(): void {
		$ring = self::way( 9003, array( 1, 2, 3, 4, 1 ), array( array( 40.0, -100.0 ), array( 40.001, -100.0 ), array( 40.001, -99.999 ), array( 40.0, -99.999 ), array( 40.0, -100.0 ) ), 'Model Cir' );
		$s    = ZDH_Geo::way_segments( array( $ring ) );
		$this->assertCount( 2, $s );
		foreach ( $s as $x ) {
			$this->assertNotSame( $x['fnode'], $x['tnode'], 'no segment ends where it began' );
		}
		$point = self::way( 9004, array( 1 ), array( array( 40.0, -100.0 ) ), 'Model Cir' );
		$this->assertSame( array(), ZDH_Geo::way_segments( array( $point ) ), 'one point is no road' );
		$bare = self::way( 9005, array(), array( array( 40.0, -100.0 ), array( 40.001, -100.0 ) ), 'Oak St' );
		$this->assertSame( array( null, null, 9005 ), array( ZDH_Geo::way_segments( array( $bare ) )[0]['fnode'], ZDH_Geo::way_segments( array( $bare ) )[0]['tnode'], ZDH_Geo::way_segments( array( $bare ) )[0]['id'] ), 'without its nodes: drawn, never cut' );
	}

	public function test_a_house_of_the_open_map_belongs_to_its_own_street(): void {
		$segs = ZDH_Geo::way_segments( array(
			self::way( 9001, array( 1, 2 ), array( array( 40.0, -100.0 ), array( 40.002, -100.0 ) ), 'Oak St' ),
			self::way( 9002, array( 3, 4 ), array( array( 40.0, -99.9995 ), array( 40.002, -99.9995 ) ), 'Elm Ct' ),
		) );
		$house = function ( $street, $lat, $lng ) { return array( 'street_key' => ZDH_DB::street_key( $street ), 'lat' => $lat, 'lng' => $lng, 'seg' => null ); };
		$got   = ZDH_Geo::tie_to_streets( array( $house( 'Oak Street', 40.001, -99.9996 ), $house( 'Oak St', 40.01, -100.0 ), $house( 'Elm Ct', null, null ), $house( 'Main Rd', 40.001, -100.0 ) ), $segs );
		$this->assertSame( array( 9001, null, null, null ), array_column( $got, 'seg' ), 'its own street even when another is nearer; too far, no point, or no such street: none' );
	}

	/* ── doorhangers.area_roads ────────────────────────────────────────────────── */

	public function test_area_roads_counts_homes_and_never_gives_a_house(): void {
		$this->map->counts = array( array( 'attributes' => array( 'ROAD_ID' => 501, 'N' => 40 ) ), array( 'attributes' => array( 'ROAD_ID' => 503, 'N' => 12 ) ), array( 'attributes' => array( 'ROAD_ID' => null, 'N' => 3 ) ), array( 'attributes' => array( 'ROAD_ID' => 504, 'N' => -2 ) ) );
		$r = $this->invoke( self::RILEY, 'doorhangers.area_roads', array( 'envelope' => self::BOX ) );
		$this->assertTrue( $r['success'], 'staff without Doorhangers may ask: nothing in it is a house' );
		$by = self::by_id( $r['segments'] );
		$this->assertSame( array( 40, 0, 12, 0, 0 ), array( $by[501]['homes'], $by[502]['homes'], $by[503]['homes'], $by[504]['homes'], $by[505]['homes'] ) );
		$this->assertSame( array( 'segments' => 5, 'homes' => 55, 'homes_on_segments' => 52, 'homes_without_segment' => 3 ), $r['counts'] );
		$this->assertSame( array( 'local', 'N1', 'SP' ), array( $by[501]['kind'], $by[501]['segment_class'], $by[501]['left_jurisdiction'] ) );
		$this->assertFalse( $r['truncated'] );
		$this->assertArrayNotHasKey( 'houses', $r );
		$this->assertStringNotContainsString( '"number"', json_encode( $r ) );
		$q = $this->map->questions( 'counts' );
		$this->assertCount( 1, $q );
		$this->assertSame( array( 'HOUSE_NO > 0', 'ROAD_ID', 'false' ), array( $q[0]['where'], $q[0]['groupByFieldsForStatistics'], $q[0]['returnGeometry'] ), 'one grouped count: no fields, no points' );
		$this->assertArrayNotHasKey( 'outFields', $q[0] );
		$this->assertSame( array(), $this->map->questions( 'addresses' ), 'not one house was asked for' );
	}

	public function test_area_roads_refuses_and_an_error_is_never_an_empty_answer(): void {
		foreach ( array( self::DEVICE, 0, self::CASEY ) as $uid ) {
			$r = $this->invoke( $uid, 'doorhangers.area_roads', array( 'envelope' => self::BOX ) );
			$this->assertTrue( ! empty( $r['denied'] ) && empty( $r['segments'] ), 'refused: ' . $uid );
		}
		$direct = ZDH_Area::roads_from_capability( array( 'user_id' => self::DEVICE, 'envelope' => self::BOX ) );
		$this->assertSame( array( true, 'kiosk' ), array( $direct['denied'], $direct['reason'] ), 'refused by the app itself too' );
		$ask = function ( $box ) { return $this->invoke( self::RILEY, 'doorhangers.area_roads', $box )['error'] ?? 'none'; };
		$this->assertSame( 'no_area', $ask( array() ) );
		$this->assertSame( 'too_big', $ask( array( 'envelope' => array( 'xmin' => -100.03, 'ymin' => 40, 'xmax' => -100, 'ymax' => 40.01 ) ) ) );
		$this->map->down = array( 'counts' );
		$this->assertSame( 'map_down', $ask( array( 'envelope' => self::BOX ) ), 'a refused count is not "no homes"' );
		$this->map->down = array( 'roads' );
		$this->assertSame( 'map_down', $ask( array( 'envelope' => self::BOX ) ) );
		$this->map->down  = array();
		$this->map->roads = array();
		$this->assertSame( 'no_roads', $ask( array( 'envelope' => self::BOX ) ) );
		$GLOBALS['zdz_test_options'][ ZDH_Geo::SOURCE_OPTION ] = array();
		$this->assertSame( 'no_source', $ask( array( 'envelope' => self::BOX ) ), 'no map of any sort is set' );
	}

	public function test_area_roads_stops_at_its_limit_and_says_so(): void {
		for ( $i = 0; $i < ZDH_Area::MAX_ROADS; $i++ ) {
			$this->map->roads[] = ZDhW_Map::road( 10000 + $i, 'OAK', 'ST', 100 + $i, 101 + $i, array( array( -100.0, 40.0 ), array( -100.0, 40.0001 ) ) );
		}
		$r = $this->invoke( self::RILEY, 'doorhangers.area_roads', array( 'envelope' => self::BOX ) );
		$this->assertSame( array( true, ZDH_Area::MAX_ROADS ), array( $r['truncated'], count( $r['segments'] ) ) );
	}

	public function test_area_roads_answers_from_a_sites_own_map_when_no_region_is_set(): void {
		$GLOBALS['zdz_test_options'][ ZDH_Geo::SOURCE_OPTION ] = array();
		$GLOBALS['zdz_test_filters']['zdh_address_provider']   = function () {
			$house = array( 'number' => '100', 'street' => 'Oak St', 'street_key' => 'oak st', 'lat' => 40.0, 'lng' => -100.0 );
			return array(
				'source'    => 'osm',
				'addresses' => array( $house + array( 'seg' => 7 ), $house + array( 'seg' => 7 ), $house + array( 'seg' => null ) ),
				'segments'  => array( array( 'id' => 7, 'name' => 'Oak St', 'path' => array( array( 40.0, -100.0 ), array( 40.001, -100.0 ) ), 'kind' => 'local', 'busy' => 0 ) ),
			);
		};
		$r = $this->invoke( self::RILEY, 'doorhangers.area_roads', array( 'envelope' => self::BOX ) );
		$this->assertTrue( $r['success'] );
		$this->assertSame( array( 'osm', 2, 3, 1 ), array( $r['source'], $r['segments'][0]['homes'], $r['counts']['homes'], $r['counts']['homes_without_segment'] ) );
		$this->assertStringNotContainsString( '"100"', json_encode( $r ), 'its houses were counted here and go no further' );
	}

	/* ── What a street is like to walk ─────────────────────────────────────────── */

	private static function fact( array $o = array() ): array {
		return $o + array( 'z0' => 100.0, 'z1' => 110.0, 'rise' => 10.0, 'fall' => 0.5, 'ta' => 1.3, 'tb' => 0.98, 'gmax' => 7.5, 'cl' => 2.0, 'cr' => -1.0, 'schools' => array( array( 'E', 90 ) ), 'sw' => 1, 'p0' => array( 40.0, -100.0 ), 'p1' => array( 40.001, -100.0 ) );
	}

	public function test_a_fact_runs_the_way_the_segment_is_drawn(): void {
		$as_is = ZDH_Walk_Facts::orient( self::fact(), array( array( 40.0, -100.0 ), array( 40.0005, -100.0 ), array( 40.001, -100.0 ) ) );
		$this->assertSame( array( 1.3, 100.0, 2.0 ), array( $as_is['ta'], $as_is['z0'], $as_is['cl'] ) );
		$this->assertArrayNotHasKey( 'p0', $as_is, 'the hub\'s own end points go no further' );
		$turned = ZDH_Walk_Facts::orient( self::fact(), array( array( 40.00101, -100.0 ), array( 39.99999, -100.0 ) ) );
		$this->assertSame( array( 0.98, 1.3, 110.0, 100.0, 0.5, 10.0, -1.0, 2.0 ), array( $turned['ta'], $turned['tb'], $turned['z0'], $turned['z1'], $turned['rise'], $turned['fall'], $turned['cl'], $turned['cr'] ), 'ends, climb, time and sides change places' );
		$this->assertSame( array( array( array( 'E', 90 ) ), 1 ), array( $turned['schools'], $turned['sw'] ), 'what is near it stays' );
		$one_side = ZDH_Walk_Facts::orient( array( 'cl' => 1.0, 'p0' => array( 40.0, -100.0 ), 'p1' => array( 40.001, -100.0 ) ), array( array( 40.001, -100.0 ), array( 40.0, -100.0 ) ) );
		$this->assertSame( array( 'cr' => 1.0 ), $one_side );
	}

	public function test_a_street_redrawn_since_loses_its_hill_and_keeps_what_is_near(): void {
		foreach ( array( 'both ends moved' => array( array( 40.01, -100.0 ), array( 40.02, -100.0 ) ), 'one end moved' => array( array( 40.0, -100.0 ), array( 40.002, -100.0 ) ) ) as $why => $path ) {
			$f = ZDH_Walk_Facts::orient( self::fact(), $path );
			$this->assertArrayNotHasKey( 'ta', $f, $why );
			$this->assertArrayNotHasKey( 'cl', $f, $why );
			$this->assertArrayHasKey( 'schools', $f, $why );
		}
		$this->assertNull( ZDH_Walk_Facts::orient( array( 'ta' => 1.2 ), array( array( 40.0, -100.0 ), array( 40.001, -100.0 ) ) ), 'a fact without its ends is no fact' );
		$this->assertNull( ZDH_Walk_Facts::orient( array( 'ta' => 1.2, 'p0' => array( 40.0, -100.0 ), 'p1' => array( 40.001, -100.0 ) ), array( array( 40.05, -100.0 ), array( 40.06, -100.0 ) ) ), 'nothing left without the hill' );
	}

	public function test_every_door_that_gives_out_streets_gives_their_facts_once_and_as_the_person(): void {
		$this->verb( 'charts.walk_facts', array( 'success' => true, 'ready' => true, 'facts' => array(
			501 => self::fact( array( 'p0' => array( 39.9999, -100.0001 ), 'p1' => array( 40.0010, -100.0001 ) ) ),
			503 => self::fact( array( 'p0' => array( 40.0021, -99.9985 ), 'p1' => array( 40.0021, -100.0001 ) ) ),   // walked the other way
			999 => self::fact(),
		) ) );
		$this->act_as( self::JORDAN );
		$area = self::by_id( self::data( ZDH_REST::find_in_area( new WP_REST_Request( array( 'envelope' => self::BOX ) ) ) )['segments'] );
		$this->assertSame( array( 1.3, 0.98 ), array( $area[501]['wf']['ta'], $area[503]['wf']['ta'] ), 'the second turned round' );
		$this->assertArrayNotHasKey( 'wf', $area[502] );
		$this->assertCount( 1, $this->verbs['charts.walk_facts']['asked'] );
		$asked = $this->verbs['charts.walk_facts']['asked'][0];
		$this->assertSame( self::JORDAN, $asked['user_id'] );
		$this->assertEqualsCanonicalizing( array( 501, 502, 503, 504, 505 ), $asked['segs'], 'only the ids of these segments' );
		$typed = self::by_id( self::data( ZDH_REST::find_addresses( new WP_REST_Request( array( 'streets' => array( array( 'name' => 'Oak St' ) ), 'zip' => '00001' ) ) ) )['segments'] );
		$this->assertSame( 1.3, $typed[501]['wf']['ta'] );
		$door = $this->invoke( self::JORDAN, 'doorhangers.area_houses', array( 'envelope' => self::BOX ) );
		$this->assertSame( 1.3, self::by_id( $door['segments'] )[501]['wf']['ta'] );
		$before = count( $this->verbs['charts.walk_facts']['asked'] );
		$look   = $this->invoke( self::JORDAN, 'doorhangers.area_houses', array( 'envelope' => self::BOX, 'facts' => false ) );
		$this->assertTrue( $look['success'] );
		$this->assertArrayNotHasKey( 'wf', self::by_id( $look['segments'] )[501] );
		$this->assertCount( $before, $this->verbs['charts.walk_facts']['asked'], 'a caller that only looks makes nobody wait' );
	}

	public function test_without_the_hub_a_street_is_planned_as_if_flat(): void {
		$ways = array(
			'not here'  => null,
			'not ready' => array( 'success' => true, 'ready' => false, 'facts' => array( 501 => self::fact() ) ),
			'refused'   => array( 'success' => true, 'denied' => true, 'ready' => true, 'facts' => array( 501 => self::fact( array( 'p0' => array( 39.9999, -100.0001 ), 'p1' => array( 40.0010, -100.0001 ) ) ) ) ),
			'down'      => array( 'success' => false, 'error' => 'hub_unavailable' ),
			'unreadable' => array( 'success' => true, 'ready' => true, 'facts' => 'x' ),
		);
		foreach ( $ways as $why => $answer ) {
			$this->verb( 'charts.walk_facts', $answer );
			$r = $this->invoke( self::JORDAN, 'doorhangers.area_houses', array( 'envelope' => self::BOX ) );
			$this->assertTrue( $r['success'], $why );
			$this->assertCount( 5, $r['segments'], $why );
			$this->assertStringNotContainsString( '"wf"', json_encode( $r['segments'] ), $why );
		}
	}

	public function test_only_the_regions_own_segments_are_asked_about(): void {
		$this->verb( 'charts.walk_facts', array( 'success' => true, 'ready' => true, 'facts' => array( 501 => self::fact() ) ) );
		$seg = array( array( 'id' => 501, 'path' => array( array( 40.0, -100.0 ), array( 40.001, -100.0 ) ) ) );
		$this->assertSame( $seg, ZDH_Walk_Facts::attach( $seg, 'osm' ), 'another map\'s ids are not the region\'s' );
		$this->assertSame( $seg, ZDH_Walk_Facts::attach( $seg, '' ) );
		$this->assertSame( array(), $this->verbs['charts.walk_facts']['asked'] );
		$this->assertArrayHasKey( 'wf', ZDH_Walk_Facts::attach( $seg, 'region' )[0] );
	}
}
