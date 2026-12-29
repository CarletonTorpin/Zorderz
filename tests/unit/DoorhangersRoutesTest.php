<?php
/**
 * Doorhangers' routes: what a planner may say of a walk, what a saved route keeps, and whose it is.
 *
 *   - A planner sends houses, and beside them only where to park, a length and "through a private street"; anything else
 *     is dropped, and each fact lands on the walk it came from even when a walk drops out.
 *   - A planner names road segments by id; what is drawn is always the map's own road.
 *   - A saved route keeps the corners and the kind of each road, so the walk can be drawn and weighed again.
 *   - A route planned in the app is its maker's next step; only an administrator gives it to somebody else.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/doorhangers-doubles.php';

final class DoorhangersRoutesTest extends ZDhW_Case {

	/* ── What a planner may say of a walk ──────────────────────────────────────── */

	public function test_a_walks_facts_are_a_corner_a_length_and_a_private_flag_and_nothing_else(): void {
		$m = ZDH_Plan::clean_walk_meta( array(
			array( 'park' => array( 40.01234567, -100.12345678 ), 'len_m' => 1500.4, 'private' => 'true', 'evil' => '<script>' ),
			array( 'park' => array( 95, 0 ), 'len_m' => -3, 'private' => 'maybe' ),
			'x',
			array( 'len_m' => 999999, 'park' => array( 40.0 ) ),
		) );
		$this->assertSame( array( array( 'park' => array( 40.012346, -100.123457 ), 'len_m' => 1500, 'private' => 1 ), array( 'len_m' => 0 ), array(), array( 'len_m' => 200000 ) ), $m );
		$this->assertSame( array(), ZDH_Plan::clean_walk_meta( 'x' ) );
		$this->assertCount( ZDH_Plan::MAX_WALKS, ZDH_Plan::clean_walk_meta( array_fill( 0, 15, array() ) ) );
	}

	public function test_road_ids_are_whole_positive_numbers_once_each(): void {
		$this->assertSame( array( 5 => true, 7 => true ), ZDH_Plan::clean_seg_ids( array( 5, '7', 0, -2, 'x', 3.5, '12a', 5, array( 9 ) ) ) );
		$this->assertCount( ZDH_Plan::MAX_SEGS, ZDH_Plan::clean_seg_ids( range( 1, ZDH_Plan::MAX_SEGS + 100 ) ) );
		$this->assertSame( array(), ZDH_Plan::clean_seg_ids( '5,7' ) );
	}

	public function test_a_dropped_walk_does_not_shift_the_facts_of_the_next(): void {
		$skipped = 0;
		$orig    = null;
		$walks   = ZDH_Plan::clean_walks( array( array( '' ), array( 'a' ), array(), array( 'b', 'a' ) ), $skipped, $orig );
		$this->assertSame( array( array( 'a' ), array( 'b' ) ), $walks, 'a house is walked once' );
		$this->assertSame( array( 1, 3 ), $orig, 'each kept walk still knows its place in what was sent' );
	}

	/* ── The roads that are drawn ──────────────────────────────────────────────── */

	public function test_a_stretch_with_no_houses_between_two_with_houses_is_drawn(): void {
		$seg  = function ( $id, $f, $t ) { return array( 'id' => $id, 'name' => 'Oak St', 'path' => array( array( 40.0, -100.0 ), array( 40.001, -100.0 ) ), 'fnode' => $f, 'tnode' => $t ); };
		$segs = array( $seg( 11, 1, 2 ), $seg( 12, 2, 3 ), $seg( 13, 3, 4 ), $seg( 14, 4, 5 ), $seg( 15, 1, 9 ), $seg( 16, null, null ), array( 'name' => 'no id' ) );
		$ids  = function ( $keep ) use ( $segs ) { return array_column( ZDH_Plan::walk_segments( $segs, $keep ), 'id' ); };
		$this->assertSame( array( 11, 12, 13 ), $ids( array( 11 => true, 13 => true ) ), 'not one that leads away, nor one with no corners' );
		$this->assertSame( array( 11 ), $ids( array( 11 => true ) ) );
	}

	private function preview( array $walks, array $more = array(), array $streets = array( 'Oak St', 'Maple Ave' ) ): array {
		$this->act_as( self::JORDAN );
		$r = ZDH_Plan::preview( array( 'streets' => $streets, 'zip' => '00001', 'source' => 'routeplanner', 'walks' => $walks ) + $more, self::JORDAN );
		$this->assertTrue( $r['ok'], (string) ( $r['message'] ?? '' ) );
		return get_transient( 'zdh_plan_' . $r['token'] )['drop'];
	}
	private static function key( $number, string $street ): string {
		return ZDH_Plan::house_key( (string) $number, '', ZDH_DB::street_key( $street ), '00001' );
	}

	public function test_a_planned_route_keeps_each_walks_own_parking_corner(): void {
		$drop = $this->preview(
			array( array( self::key( 9999, 'Oak St' ) ), array( '' ), array( self::key( 300, 'Maple Ave' ), self::key( 302, 'Maple Ave' ) ), array( self::key( 100, 'Oak St' ) ) ),
			array( 'walk_meta' => array( array( 'park' => array( 40.5, -100.5 ), 'len_m' => 111, 'private' => true ), array( 'len_m' => 112 ), array( 'park' => array( 40.2, -100.2 ), 'len_m' => 222 ), array( 'len_m' => 333, 'private' => 1 ) ) )
		);
		$list = $drop['walks']['list'];
		$this->assertSame( array( 'Maple Ave', 'Oak St' ), array_column( $list, 'streets' ), 'a walk whose houses are not on the map drops out' );
		$this->assertSame( array( array( 40.2, -100.2 ), 222, false ), array( $list[0]['park'], $list[0]['len_m'], isset( $list[0]['private'] ) ), 'its own facts, not the dropped walk\'s' );
		$this->assertSame( array( false, 333, 1 ), array( isset( $list[1]['park'] ), $list[1]['len_m'], $list[1]['private'] ) );
		$this->assertSame( 2, $drop['walks']['v'] );
		$plain = $this->preview( array( array( self::key( 100, 'Oak St' ) ) ) );
		$this->assertArrayNotHasKey( 'v', $plain['walks'], 'a planner that says nothing of its walks saves them as before' );
	}

	public function test_a_loop_is_drawn_along_every_road_it_walks_and_only_as_the_map_has_it(): void {
		$walks = array( array( self::key( 100, 'Oak St' ), self::key( 300, 'Maple Ave' ) ) );
		$drawn = function ( $drop ) { return array_column( $drop['geometry']['segments'], 'id' ); };
		$this->assertSame( array( 501, 502, 503 ), $drawn( $this->preview( $walks ) ), 'the roads with houses, and the stretch that joins them' );
		$drop = $this->preview( $walks, array( 'walk_segs' => array( 501, 505, 777, '<b>' ) ) );
		$this->assertSame( array( 501, 502, 503, 505 ), $drawn( $drop ), 'a street the loop only crosses is read from the map; an id the map does not have is not drawn' );
		$main = $drop['geometry']['segments'][3];
		$this->assertSame( array( 'Main Rd', 'major', 1, 4, 6 ), array( $main['name'], $main['kind'], $main['busy'], $main['fnode'], $main['tnode'] ) );
		$this->assertArrayNotHasKey( 'busy', $drop['geometry']['segments'][0], 'an ordinary street says nothing more than it is' );
		$this->assertSame( array( 'id', 'name', 'path', 'fnode', 'tnode', 'kind' ), array_keys( $drop['geometry']['segments'][0] ) );
	}

	/* ── What a saved route keeps ──────────────────────────────────────────────── */

	private static function cleaned( string $method, $value ) {
		$m = new ReflectionMethod( 'ZDH_REST', $method );
		$m->setAccessible( true );
		return $m->invoke( null, $value );
	}

	public function test_a_saved_walk_keeps_its_corner_length_and_flag(): void {
		$w = self::cleaned( 'clean_walks', array( 'size' => 60, 'style' => 'loop', 'per_hour' => 40, 'v' => 2, 'list' => array(
			array( 'n' => 1, 'count' => 30, 'est_min' => 50, 'streets' => 'Oak St', 'status' => 'planned', 'park' => array( 40.0001234567, -100.1002345678 ), 'len_m' => 2450.7, 'private' => 1 ),
			array( 'n' => 2, 'count' => 20, 'est_min' => 35, 'streets' => 'Elm Ct', 'status' => 'planned', 'park' => array( 'x', 3 ), 'len_m' => -5 ),
		) ) );
		$this->assertSame( 2, $w['v'] );
		$this->assertSame( array( array( 40.000123, -100.100235 ), 2451, 1 ), array( $w['list'][0]['park'], $w['list'][0]['len_m'], $w['list'][0]['private'] ) );
		$this->assertSame( array( false, 0, false ), array( isset( $w['list'][1]['park'] ), $w['list'][1]['len_m'], isset( $w['list'][1]['private'] ) ) );
		$old = self::cleaned( 'clean_walks', array( 'size' => 60, 'style' => 'loop', 'per_hour' => 40, 'v' => 7, 'list' => array( array( 'n' => 1, 'count' => 5 ) ) ) );
		$this->assertArrayNotHasKey( 'v', $old );
		$this->assertArrayNotHasKey( 'len_m', $old['list'][0] );
	}

	public function test_a_saved_road_keeps_its_corners_and_its_kind_from_the_closed_list(): void {
		$path = array( array( 40.0, -100.0 ), array( 40.001, -100.0 ) );
		$g    = self::cleaned( 'clean_geometry', array( 'segments' => array(
			array( 'id' => 11, 'name' => 'Oak St', 'path' => $path, 'fnode' => '501', 'tnode' => 502, 'kind' => 'private', 'busy' => 0 ),
			array( 'id' => 12, 'name' => 'Main Rd', 'path' => $path, 'fnode' => 'x', 'kind' => '2; DROP', 'busy' => 'yes' ),
		) ) );
		$this->assertSame( array( 501, 502, 'private' ), array( $g['segments'][0]['fnode'], $g['segments'][0]['tnode'], $g['segments'][0]['kind'] ) );
		$this->assertSame( array( 'id', 'name', 'path', 'busy' ), array_keys( $g['segments'][1] ), 'a corner that is no number and a kind off the list are dropped' );
	}

	public function test_a_houses_parcel_number_is_read_under_both_names(): void {
		$house = array( 'number' => '100', 'street' => 'Oak St' );
		$got   = self::cleaned( 'clean_addresses', array(
			$house + array( 'parcel' => '12-34' ), $house + array( ZDH_DB::PARCEL_BEFORE => '56-78' ), $house + array( 'parcel' => '12-34', ZDH_DB::PARCEL_BEFORE => '56-78' ), $house,
		) );
		$this->assertSame( array( '12-34', '56-78', '12-34', '' ), array_column( $got, 'parcel' ) );
	}

	/* ── Whose route it is ─────────────────────────────────────────────────────── */

	private function save( int $uid, array $o = array() ): array {
		$this->act_as( $uid );
		$house = array( 'number' => '100', 'unit' => '', 'street' => 'Oak St', 'city' => 'Sampletown', 'state' => 'EX', 'zip' => '00001', 'lat' => 40.0, 'lng' => -100.0, 'source' => 'region', 'confidence' => 'verified', 'seg' => 501, 'parcel' => '', 'walk' => 1, 'walk_order' => 0 );
		$r     = self::data( ZDH_REST::save_drop( new WP_REST_Request( array(
			'drop'      => $o + array( 'method' => 'map', 'status' => 'planned', 'drop_date' => '2027-04-21', 'hanger_type' => 'Standard', 'city' => 'Sampletown', 'state' => 'EX', 'zip' => '00001', 'name' => 'Example', 'streets_summary' => 'Oak St' ),
			'addresses' => array( $house ), 'streets' => array(), 'geometry' => array( 'segments' => array() ), 'analysis' => array(),
		) ) ) );
		$this->assertIsArray( $r );
		$row = $this->db->get_row( $this->db->prepare( 'SELECT assigned_uid, due_by FROM ' . ZDH_DB::t_drops() . ' WHERE id = %d', $r['id'] ), ARRAY_A );
		return array( (int) $row['assigned_uid'], (string) $row['due_by'] );
	}

	public function test_a_route_planned_in_the_app_is_its_makers_on_its_day(): void {
		$GLOBALS['zdz_test_users'] = array_map( function ( $id ) { return (object) array( 'ID' => $id, 'display_name' => $GLOBALS['zdz_test_user_names'][ $id ], 'roles' => $GLOBALS['zdz_test_user_roles'][ $id ] ); }, array( self::ALEX, self::JORDAN, self::SAM, self::DEVICE ) );
		$this->assertSame( array( self::JORDAN, '2027-04-21' ), $this->save( self::JORDAN ) );
		$for_sam = array( 'delivered_by' => 'Sam Example', 'delivered_by_uid' => self::SAM );
		$this->assertSame( self::JORDAN, $this->save( self::JORDAN, $for_sam )[0], 'naming somebody else does not hand them the route' );
		$this->assertSame( self::SAM, $this->save( self::ALEX, $for_sam )[0], 'an administrator does hand it over' );
		$this->assertSame( self::ALEX, $this->save( self::ALEX, array( 'delivered_by' => 'Shop tablet', 'delivered_by_uid' => self::DEVICE ) )[0], 'never to the shared device' );
		$this->assertSame( array( 0, '' ), $this->save( self::JORDAN, array( 'status' => 'done', 'drop_date' => '2026-04-10' ) ), 'a route logged as delivered is nobody\'s next step' );
		$mine = ZDH_Plan::list_filter( null, self::JORDAN, 'mine' );
		$this->assertSame( array( '2027-04-21', '2027-04-21' ), array_column( $mine, 'due_by' ), 'the two routes Jordan planned are in Jordan\'s next steps, and not Sam\'s' );
	}
}
