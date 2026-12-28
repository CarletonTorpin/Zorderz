<?php
/**
 * Route Planner: zones circled on the map.
 *
 *   - A finger's stroke becomes the area the person meant: a way in and a run-on are cut away, two areas in one stroke are
 *     both kept, a hole is never made, and a point within 30 m of the line counts as inside.
 *   - The team's zones are drawn and changed by the admin tier; anyone who holds the app keeps their own; nobody sees
 *     someone else's own, and the shared device and an account in Privacy View see none.
 *   - A removed zone is kept with who and when, and comes back within 15 minutes.
 *   - A zone's name is heard in a sentence only where a place is said.
 *   - What stands in a zone, the goal it sets on My next, and what it says on a log's card.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-signs.php';

final class RoutePlannerZonesTest extends TestCase {

	const ANN   = ZDZ_Test_RpSigns::ANN;
	const BO    = ZDZ_Test_RpSigns::BO;
	const OWNER = ZDZ_Test_RpSigns::OWNER;

	protected function setUp(): void { ZDZ_Test_RpSigns::open(); }
	protected function tearDown(): void { ZDZ_Test_RpSigns::close(); }

	private function refused( $code, $status, $r ): void {
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array( $code, $status ), array( $r->get_error_code(), $r->get_error_data()['status'] ) );
		$this->assertNotSame( '', $r->get_error_message() );
	}

	private function call( $cb, array $params = array() ) { return ZDZ_Test_RpSigns::call( 'ZRP_Zones', $cb, $params ); }

	/** Which of the points a shape holds. */
	private function holds( $shape, array $points ): array {
		return array_map( function ( $p ) use ( $shape ) { return ZDZ_Test_RpSigns::holds( $shape, $p[0], $p[1] ); }, $points );
	}

	/* ── the shape ─────────────────────────────────────────────────────────────── */

	public function test_a_fingers_circle_is_kept_as_a_few_points_close_to_the_line_drawn(): void {
		$drawn = ZDZ_Test_RpSigns::ring( 300, 0, 0, 400, 0.04 );
		$g     = ZRP_Zones::clean( $drawn );
		$this->assertLessThanOrEqual( ZRP_Zones::MAX_POINTS, count( $g['poly'] ) );
		$this->assertEqualsWithDelta( M_PI * 300 * 300, $g['area_m2'], 0.05 * M_PI * 300 * 300 );
		$this->assertLessThan( 25, ZRP_Mkt::dist( $g['center'][0], $g['center'][1], 40.0, -90.0 ) );
		foreach ( $drawn as $p ) {
			$this->assertLessThan( 15, ZRP_Zones::edge_m( $g['poly'], $p[0], $p[1] ), 'every point drawn stands close to the shape kept' );
		}
	}

	public function test_a_very_long_stroke_is_thinned_and_never_cut_short(): void {
		$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::ring( 400, 0, 0, 5000 ) );
		$this->assertEqualsWithDelta( M_PI * 400 * 400, $g['area_m2'], 0.05 * M_PI * 400 * 400 );
		$shaky = array();
		for ( $i = 0; $i < 1200; $i++ ) {
			$a       = 2 * M_PI * $i / 1200;
			$r       = 2000 + ( $i % 2 ? -40 : 40 );
			$shaky[] = array( $r * cos( $a ), $r * sin( $a ) );
		}
		$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::stroke( $shaky ) );
		$this->assertLessThanOrEqual( ZRP_Zones::MAX_POINTS, count( $g['poly'] ), 'a shaky hand too' );
		$this->assertEqualsWithDelta( M_PI * 2000 * 2000, $g['area_m2'], 0.08 * M_PI * 2000 * 2000 );
	}

	public function test_a_stroke_closed_where_it_began_is_the_same_shape(): void {
		$ring   = ZDZ_Test_RpSigns::ring();
		$closed = array_merge( $ring, array( $ring[0], $ring[0] ) );
		$this->assertSame( ZRP_Zones::clean( $ring )['poly'], ZRP_Zones::clean( $closed )['poly'] );
		$this->assertSame( ZRP_Zones::clean( $ring )['poly'], ZRP_Zones::clean( json_encode( $ring ) )['poly'], 'sent as text or as a list' );
	}

	public function test_what_is_no_area_is_refused_in_words(): void {
		$dot = array( 40.0, -90.0 );
		foreach ( array( array(), 'nothing', null, array( $dot, $dot ), array( array( 'a', 'b' ), array( 91, 0 ), array( NAN, 1 ), array( 1 ), 7 ) ) as $none ) {
			$this->refused( 'shape', 400, ZRP_Zones::clean( $none ) );
		}
		$this->refused( 'small', 400, ZRP_Zones::clean( ZDZ_Test_RpSigns::stroke( array( array( 0, 0 ), array( 0, 100 ), array( 0, 200 ) ) ) ) );
		$this->refused( 'small', 400, ZRP_Zones::clean( ZDZ_Test_RpSigns::ring( 60 ) ) );
		$big = ZRP_Zones::clean( ZDZ_Test_RpSigns::ring( 8000 ) );
		$this->refused( 'big', 400, $big );
		$this->assertStringContainsString( ZRP_Mkt::far( ZRP_Zones::MAX_SPAN_M ), $big->get_error_message(), 'how big one may be, in the business\'s units' );
	}

	public function test_a_way_in_and_a_run_on_are_cut_away(): void {
		$c = array( 0, 0 );
		foreach ( array( 'to the start' => 360, '40 degrees past it' => 400, 'a little past it' => 365 ) as $how => $end ) {
			$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::lap( 500, 300, $end ) );
			$this->assertSame( array( true, false ), $this->holds( $g, array( $c, array( 700, 0 ) ) ), "a way in, then round $how" );
			$this->assertEqualsWithDelta( M_PI * 500 * 500, $g['area_m2'], 0.06 * M_PI * 500 * 500, $how );
		}
		$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::lap( 300, 40, 363, 0.0, 5.0 ) );
		$this->assertSame( array( true, false ), $this->holds( $g, array( $c, array( 336, 0 ) ) ), 'however short the way in was' );
	}

	public function test_a_finger_is_as_wide_as_the_screen_it_draws_on(): void {
		$st = ZDZ_Test_RpSigns::lap( 500, 600, 352 );
		$this->assertTrue( ZDZ_Test_RpSigns::holds( ZRP_Zones::clean( $st ), 800, 0 ), 'lifted a little short, with no scale known: the stroke as it was drawn' );
		$this->assertFalse( ZDZ_Test_RpSigns::holds( ZRP_Zones::clean( $st, 8.0 ), 800, 0 ), 'at 8 m a pixel that lift is 10 pixels off: the way in goes' );
		foreach ( array( 'abc', -5, 0, INF, NAN, null, array( 8 ) ) as $junk ) {
			$this->assertSame( ZRP_Zones::clean( $st ), ZRP_Zones::clean( $st, $junk ), 'a scale that is none counts as none' );
		}
	}

	public function test_a_stroke_begun_in_the_middle_keeps_the_whole_area(): void {
		foreach ( array( 'lifted short' => 340, 'run on' => 400 ) as $how => $end ) {
			$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::lap( 500, -1, $end ) );
			foreach ( range( 0, 345, 15 ) as $d ) {
				$this->assertTrue( ZDZ_Test_RpSigns::holds( $g, 400 * cos( deg2rad( $d ) ), 400 * sin( deg2rad( $d ) ) ), "$how: no slice cut out at $d degrees" );
			}
		}
	}

	public function test_two_areas_in_one_stroke_are_both_kept(): void {
		foreach ( array( array( 150, 1000, 400, 'edge', 0.0, 0.0 ), array( 150, 1000, 400, 'edge', 0.0, 8.0 ), array( 150, 1000, 400, 'middle', 0.0, 8.0 ), array( 100, 700, 300, 'edge', 56.0, 8.0 ) ) as $c ) {
			$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::two( $c[0], $c[1], $c[2], $c[3], $c[4] ), $c[5] );
			$this->assertSame( array( true, true ), $this->holds( $g, array( array( 0, 0 ), array( $c[0] + $c[1] + $c[2], 0 ) ) ), json_encode( $c ) );
		}
	}

	public function test_a_curl_or_a_hook_on_the_way_in_is_no_area_of_its_own(): void {
		$lap  = function ( $lead ) {
			$o = array();
			for ( $x = 500 + $lead; $x > 501; $x -= 20 ) {
				$o[] = array( $x, 0.0 );
			}
			for ( $d = 0; $d <= 365; $d += 2 ) {
				$o[] = array( 500 * cos( deg2rad( $d ) ), 500 * sin( deg2rad( $d ) ) );
			}
			return $o;
		};
		$curl = array( array( 1100.0, 0.0 ) );
		for ( $t = 15; $t <= 345; $t += 15 ) {
			$curl[] = array( 1125 + 25 * cos( deg2rad( 180 + $t ) ), 25 * sin( deg2rad( 180 + $t ) ) );
		}
		$hook = array();
		for ( $y = 0; $y <= 200; $y += 20 ) {
			$hook[] = array( 1100.0, $y );
		}
		for ( $k = 1; $k <= 10; $k++ ) {
			$hook[] = array( 1100 - 10 * $k, 200 - 20 * $k );
		}
		foreach ( array( 'curl' => array_merge( $curl, $lap( 600 ) ), 'hook' => array_merge( $hook, $lap( 480 ) ) ) as $what => $en ) {
			$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::stroke( $en ), 8.0 );
			$this->assertSame( array( true, false ), $this->holds( $g, array( array( 0, 0 ), array( 800, 60 ) ) ), $what );
		}
	}

	public function test_twice_round_or_a_figure_eight_makes_no_hole(): void {
		$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::lap( 500, 0, 720 ) );
		$this->assertTrue( ZDZ_Test_RpSigns::holds( $g, 0, 0 ), 'twice round: the middle stays inside' );
		$this->assertEqualsWithDelta( M_PI * 500 * 500, $g['area_m2'], 0.05 * M_PI * 500 * 500, 'and counts once' );
		$eight = array();
		for ( $i = 0; $i <= 120; $i++ ) {
			$a       = 2 * M_PI * $i / 120;
			$eight[] = array( 400 * sin( $a ), 400 * sin( $a ) * cos( $a ) );
		}
		$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::stroke( $eight ) );
		$this->assertSame( array( true, true, false ), $this->holds( $g, array( array( 250, 0 ), array( -250, 0 ), array( 0, 200 ) ) ), 'both loops, whichever way they wind' );
		$this->assertGreaterThan( 100000, $g['area_m2'], 'and they never cancel' );
	}

	public function test_too_small_is_judged_on_what_is_kept(): void {
		$this->refused( 'small', 400, ZRP_Zones::clean( ZDZ_Test_RpSigns::lap( 78, 0, 390, 0.0, 5.0 ) ) );
		$this->refused( 'small', 400, ZRP_Zones::clean( ZDZ_Test_RpSigns::lap( 78, 100, 390, 0.0, 5.0 ) ), 'a way in never lifts a block over the floor' );
		$g = ZRP_Zones::clean( ZDZ_Test_RpSigns::lap( 7000, 1400, 365, 0.0, 100.0 ), 64.0 );
		$this->assertSame( array( true, false ), $this->holds( $g, array( array( 0, 0 ), array( 7700, 0 ) ) ), 'nor does one make a wide area too wide' );
	}

	public function test_thirty_metres_from_the_line_counts_as_inside(): void {
		$sq = ZRP_Zones::clean( ZDZ_Test_RpSigns::stroke( array( array( 0, 0 ), array( 400, 0 ), array( 400, 400 ), array( 0, 400 ) ) ) );
		$this->assertSame( array( true, true, false ), $this->holds( $sq, array( array( 200, 200 ), array( 200, 420 ), array( 200, 445 ) ) ) );
		$p = ZDZ_Test_RpSigns::at( 200, 420 );
		$z = array( 'poly' => $sq['poly'], 'box' => $sq['box'] );
		$this->assertFalse( ZRP_Zones::inside( $z, $p[0], $p[1] ), 'without the grace, the line itself' );
		$this->assertFalse( ZRP_Zones::inside( $z, null, '' ) );
		$ring = ZRP_Zones::clean( ZDZ_Test_RpSigns::ring() );
		$this->assertFalse( ZDZ_Test_RpSigns::holds( $ring, 270, 270 ), 'the corner of a circle\'s box is not in the circle' );
	}

	/* ── drawing one ───────────────────────────────────────────────────────────── */

	public function test_anyone_draws_their_own_and_it_is_named_from_the_road(): void {
		ZDZ_Test_Rpl::roads();
		ZDZ_Test_Rpl::be( self::ANN );
		$r = $this->call( 'rest_create', array( 'poly' => ZDZ_Test_RpSigns::ring( 300, -30, 60 ), 'promote' => 'Lamp repair', 'goal' => 3 ) );
		$z = $r['zone'];
		$this->assertSame( array( 'Example Pkwy area, Exampleton', 'Exampleton', 'focus', false, true, true ), array( $z['name'], $z['city'], $z['kind'], $z['team'], $z['mine'], $z['can_edit'] ) );
		$this->assertSame( array( 'Lamp repair', 3, 0, 'AE' ), array( $z['promote'], $z['goal'], $z['out'], $z['by'] ) );
		$this->assertSame( 'Focus here · yours · promotes Lamp repair · 0 of 3 signs out', $z['words'] );
		$this->assertStringContainsString( 'look here first', $r['line'] );
		$this->assertStringContainsString( 'It promotes Lamp repair.', $r['line'] );
		$this->assertSame( 'New zone', ZRP_Zones::name_from( array() ) );
		$this->assertSame( 'Exampleton zone', ZRP_Zones::name_from( array( 'city' => 'Exampleton' ) ) );
	}

	public function test_a_business_with_no_lists_at_all_draws_zones(): void {
		$GLOBALS['zdz_test_options']['zrp_sign_designs'] = array();
		$GLOBALS['zdz_test_options']['zrp_settings']     = array();
		$z = ZDZ_Test_RpSigns::zone( self::ANN, array( 'kind' => 'keepout', 'note' => 'They asked us not to' ) );
		$this->assertSame( 'Keep out · yours · They asked us not to', $z['words'] );
		$list = $this->call( 'rest_list' );
		$this->assertSame( array( array(), array() ), array( $list['promotes'], $list['pins'] ) );
		$this->assertCount( 1, $list['zones'] );
	}

	public function test_team_zones_are_the_admin_tiers(): void {
		$this->refused( 'team', 403, ZDZ_Test_RpSigns::zone( self::ANN, array( 'team' => 1 ) ) );
		$t = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'team' => 'true', 'goal' => 2 ) );
		$this->assertTrue( $t['team'] );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->assertSame( array( $t['id'] ), array_column( $this->call( 'rest_list' )['zones'], 'id' ), 'everyone\'s searches use it' );
		foreach ( array( 'rest_update' => array( 'name' => 'Mine now' ), 'rest_delete' => array() ) as $cb => $p ) {
			$this->refused( 'team', 403, $this->call( $cb, $p + array( 'id' => $t['id'] ) ) );
		}
		$mine = ZDZ_Test_RpSigns::zone( self::ANN );
		$this->refused( 'team', 403, $this->call( 'rest_update', array( 'id' => $mine['id'], 'team' => 1 ) ) );
		$this->assertFalse( ZRP_Zones::get( $mine['id'] )['team'] );
	}

	public function test_a_keep_out_promotes_nothing_and_has_no_goal(): void {
		$z = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'kind' => 'keepout', 'name' => '  Model   Estates ', 'promote' => 'Lamp repair', 'goal' => 5, 'team' => true ) );
		$this->assertSame( array( 'Model Estates', '', 0 ), array( $z['name'], $z['promote'], $z['goal'] ) );
		$f = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'promote' => 'Lamp repair', 'goal' => 5 ) );
		$r = $this->call( 'rest_update', array( 'id' => $f['id'], 'kind' => 'keepout' ) );
		$this->assertSame( array( 'keepout', '', 0 ), array( $r['zone']['kind'], $r['zone']['promote'], $r['zone']['goal'] ), 'a focus zone turned into one loses both' );
		$this->assertStringContainsString( 'No spot inside', $r['line'] );
	}

	public function test_every_field_is_checked(): void {
		foreach ( array( array( 'goal', array( 'goal' => 150 ) ), array( 'goal', array( 'goal' => 2.5 ) ), array( 'goal', array( 'goal' => -1 ) ), array( 'goal', array( 'goal' => 'many' ) ), array( 'kind', array( 'kind' => 'maybe' ) ), array( 'promote', array( 'promote' => 'Free pizza' ) ) ) as $bad ) {
			$this->refused( $bad[0], 400, ZDZ_Test_RpSigns::zone( self::ANN, $bad[1] ) );
		}
		$this->assertSame( array(), ZRP_Zones::visible( self::ANN ), 'nothing was saved' );
		$z = ZDZ_Test_RpSigns::zone( self::ANN, array( 'promote' => 'Lamp repair' ) );
		$this->refused( 'name', 400, $this->call( 'rest_update', array( 'id' => $z['id'], 'name' => ' ' ) ) );
		ZDZ_Test_Rpl::set( 'trailer_signs', 'Rug cleaning' );
		$r = $this->call( 'rest_update', array( 'id' => $z['id'], 'promote' => 'Lamp repair', 'name' => 'Northtown West' ) );
		$this->assertSame( array( 'Northtown West', 'Lamp repair' ), array( $r['zone']['name'], $r['zone']['promote'] ), 'what it promoted before the list changed may stay' );
		$this->assertStringNotContainsString( 'promotes', $r['zone']['words'], 'but is not said any more' );
	}

	public function test_there_is_room_for_only_so_many(): void {
		global $wpdb;
		for ( $i = 0; $i < ZRP_Zones::MAX_MINE; $i++ ) {
			$wpdb->elsewhere( "INSERT INTO wp_zrp_zones (name, scope, user_id, poly, created_at, updated_at) VALUES ('n', 'mine', " . self::ANN . ", '[]', '2026-01-01 00:00:00', '2026-01-01 00:00:00')" );
		}
		$this->refused( 'enough', 409, ZDZ_Test_RpSigns::zone( self::ANN ) );
		$this->assertIsArray( ZDZ_Test_RpSigns::zone( self::BO ), 'a colleague has room of their own' );
	}

	public function test_a_days_writes_and_an_hours_drafts_are_counted_before_the_roads_are_read(): void {
		ZDZ_Test_Rpl::roads();
		$z = ZDZ_Test_RpSigns::zone( self::ANN );
		$this->assertSame( 1, get_transient( 'zrp_zone_w_' . self::ANN . '_20260105' ) );
		set_transient( 'zrp_zone_w_' . self::ANN . '_20260105', ZRP_Zones::MAX_WRITES );
		set_transient( 'zrp_zone_n_' . self::ANN . '_2026010516', ZRP_Zones::MAX_NAMES );
		$GLOBALS['zdz_test_rpl_roads_read'] = 0;
		$far = ZDZ_Test_RpSigns::ring( 300, 5000, 5000 );
		$this->refused( 'enough', 429, ZDZ_Test_RpSigns::zone( self::ANN, array( 'poly' => $far ) ) );
		$this->refused( 'enough', 429, $this->call( 'rest_update', array( 'id' => $z['id'], 'poly' => $far ) ) );
		$this->refused( 'enough', 429, $this->call( 'rest_delete', array( 'id' => $z['id'] ) ) );
		$this->refused( 'enough', 429, $this->call( 'rest_name', array( 'poly' => $far ) ) );
		$this->assertSame( 0, $GLOBALS['zdz_test_rpl_roads_read'] );
		$this->assertNotNull( ZRP_Zones::get( $z['id'] ) );
	}

	public function test_the_draft_shows_the_shape_that_save_will_keep(): void {
		ZDZ_Test_Rpl::roads();
		ZDZ_Test_Rpl::be( self::ANN );
		$st    = ZDZ_Test_RpSigns::lap( 500, 600, 352 );
		$draft = $this->call( 'rest_name', array( 'poly' => $st, 'mpp' => '8', 'shape_only' => 1 ) );
		$this->assertArrayNotHasKey( 'name', $draft );
		$this->assertSame( 0, $GLOBALS['zdz_test_rpl_roads_read'], 'the shape alone reads no roads' );
		$this->assertStringStartsWith( 'Example Pkwy area', $this->call( 'rest_name', array( 'poly' => $st, 'mpp' => '8' ) )['name'] );
		$z = $this->call( 'rest_create', array( 'poly' => $st, 'mpp' => '8' ) )['zone'];
		$this->assertEquals( $draft['poly'], $z['poly'] );
		$this->assertSame( $draft['size'], $z['size'] );
		$this->assertSame( array(), array_column( ZRP_Zones::removed_by( self::ANN ), 'id' ) );
	}

	/* ── who sees and changes one ──────────────────────────────────────────────── */

	public function test_nobody_sees_someone_elses_own(): void {
		$team = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'team' => 1, 'name' => 'All of us' ) );
		$ann  = ZDZ_Test_RpSigns::zone( self::ANN, array( 'name' => 'Ann only' ) );
		$bo   = ZDZ_Test_RpSigns::zone( self::BO, array( 'name' => 'Bo only' ) );
		$this->assertSame( array( $ann['id'], $team['id'] ), array_column( ZRP_Zones::visible( self::ANN ), 'id' ), 'their own first, then the team\'s' );
		$this->assertSame( array( $bo['id'], $team['id'] ), array_column( ZRP_Zones::visible( self::BO ), 'id' ) );
		foreach ( array( self::BO, self::OWNER ) as $other ) {
			ZDZ_Test_Rpl::be( $other );
			$this->refused( 'not_found', 404, $this->call( 'rest_update', array( 'id' => $ann['id'], 'name' => 'x' ) ) );
			$this->refused( 'not_found', 404, $this->call( 'rest_delete', array( 'id' => $ann['id'] ) ) );
		}
		$this->assertCount( 3, ZRP_Zones::all(), 'Settings lists every one' );
	}

	public function test_the_shared_device_and_an_account_in_privacy_view_have_none(): void {
		$z = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'team' => 1 ) );
		foreach ( array( 'kiosk' => ZDZ_Test_RpSigns::DEVICE, 'privacy_view' => ZDZ_Test_RpSigns::PV, 'signed_out' => 0 ) as $why => $uid ) {
			$this->assertSame( array(), ZRP_Zones::visible( $uid ), $why );
			$this->assertSame( array( 'on' => 0, 'list' => array(), 'team' => 0 ), ZRP_Zones::boot( $uid ), $why );
			$a = ZRP_Zones::from_capability( array( 'user_id' => $uid ) );
			$this->assertSame( array( false, true, $why ), array( $a['success'], $a['denied'], $a['reason'] ) );
			$this->assertArrayNotHasKey( 'zones', $a );
			$this->refused( 'not_found', 404, ZRP_Zones::undo( $z['id'], $uid ) );
			$this->assertSame( array(), ZRP_Zones::goal_items( $uid ) );
		}
		$this->assertSame( 'kiosk', ZRP_Zones::from_capability( array( 'user_id' => self::ANN, 'is_kiosk' => true ) )['reason'], 'whoever the shared device says it is' );
	}

	public function test_other_apps_read_shapes_only(): void {
		$z = ZDZ_Test_RpSigns::zone( self::ANN, array( 'promote' => 'Lamp repair', 'goal' => 2, 'note' => 'private words' ) );
		ZDZ_Test_RpSigns::zone( self::BO );
		$a = ZRP_Zones::from_capability( array( 'user_id' => self::ANN ) );
		$this->assertTrue( $a['success'] );
		$this->assertSame( array( array( 'id', 'name', 'kind', 'team', 'poly', 'box', 'promote', 'goal' ) ), array_map( 'array_keys', $a['zones'] ) );
		$this->assertSame( $z['id'], $a['zones'][0]['id'] );
		$far = array( 'xmin' => 10.0, 'ymin' => 10.0, 'xmax' => 11.0, 'ymax' => 11.0 );
		$this->assertSame( array(), ZRP_Zones::from_capability( array( 'user_id' => self::ANN, 'box' => $far ) )['zones'] );
		$this->assertCount( 1, ZRP_Zones::from_capability( array( 'user_id' => self::ANN, 'envelope' => $z['box'] ) )['zones'] );
		$d = ZRP_Zones::register_verb( array( 'other.verb' => array() ) );
		$this->assertSame( array( 'other.verb', 'routeplanner.zones' ), array_keys( $d ) );
		$this->assertSame( array( false, false, false ), array( $d['routeplanner.zones']['kiosk'], $d['routeplanner.zones']['side_effect'], $d['routeplanner.zones']['kiosk_bounded'] ) );
	}

	public function test_removed_is_kept_and_comes_back_for_fifteen_minutes(): void {
		$z = ZDZ_Test_RpSigns::zone( self::ANN );
		$r = $this->call( 'rest_delete', array( 'id' => $z['id'] ) );
		$this->assertSame( array( 'Removed: Northtown.', 900 ), array( $r['line'], $r['undo_s'] ) );
		$this->assertSame( array(), ZRP_Zones::visible( self::ANN ) );
		$this->assertSame( array( '2026-01-05 16:00:00', self::ANN ), array( ZRP_Zones::get( $z['id'] )['deleted_at'], ZRP_Zones::get( $z['id'] )['deleted_by'] ) );
		ZDZ_Test_Rpl::later( 600 );
		$this->assertSame( array( array( 'id' => $z['id'], 'name' => 'Northtown', 'left_s' => 300 ) ), $this->call( 'rest_list' )['removed'], 'the list offers it for as long as it can' );
		ZDZ_Test_Rpl::be( self::BO );
		$this->refused( 'not_found', 404, $this->call( 'rest_undo', array( 'id' => $z['id'] ) ) );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->assertSame( 'Back: Northtown.', $this->call( 'rest_undo', array( 'id' => $z['id'] ) )['line'] );
		$again = $this->call( 'rest_undo', array( 'id' => $z['id'] ) );
		$this->refused( 'back', 409, $again );
		$this->call( 'rest_delete', array( 'id' => $z['id'] ) );
		ZDZ_Test_Rpl::later( 901 );
		$this->refused( 'late', 409, $this->call( 'rest_undo', array( 'id' => $z['id'] ) ) );
		$this->assertSame( array(), $this->call( 'rest_list' )['removed'] );
	}

	public function test_only_who_removed_a_team_zone_or_the_admin_tier_brings_it_back(): void {
		$GLOBALS['zdz_test_user_roles'][4] = array( 'administrator' );
		$t = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'team' => 1 ) );
		$this->call( 'rest_delete', array( 'id' => $t['id'] ) );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->refused( 'not_yours', 403, $this->call( 'rest_undo', array( 'id' => $t['id'] ) ) );
		ZDZ_Test_Rpl::be( 4 );
		$this->assertTrue( $this->call( 'rest_undo', array( 'id' => $t['id'] ) )['ok'] );
	}

	public function test_settings_removes_anyones_and_only_for_the_admin_tier(): void {
		$z = ZDZ_Test_RpSigns::zone( self::ANN );
		$this->refused( 'admin', 403, ZRP_Zones::remove( $z['id'], self::BO ) );
		$this->assertSame( 'Northtown', ZRP_Zones::remove( $z['id'], self::OWNER )['name'] );
		$this->refused( 'not_found', 404, ZRP_Zones::remove( $z['id'], self::OWNER ) );
		$this->refused( 'not_yours', 403, ZRP_Zones::undo( $z['id'], self::ANN ) );
		$this->assertSame( $z['id'], ZRP_Zones::undo( $z['id'], self::OWNER )['id'] );
		$this->assertSame( self::ANN, ZRP_Zones::get( $z['id'] )['user_id'], 'it goes back to its owner' );
	}

	public function test_a_write_the_table_refuses_is_said_and_nothing_seems_done(): void {
		$z  = ZDZ_Test_RpSigns::zone( self::ANN );
		$no = '/^\s*(?:INSERT INTO|UPDATE)\W+wp_zrp_zones\b/';
		$GLOBALS['wpdb']->fail = $no;
		$this->refused( 'db', 500, $this->call( 'rest_create', array( 'poly' => ZDZ_Test_RpSigns::ring( 300 ) ) ) );
		$this->refused( 'db', 500, $this->call( 'rest_update', array( 'id' => $z['id'], 'name' => 'Quarry' ) ) );
		$this->refused( 'db', 500, $this->call( 'rest_delete', array( 'id' => $z['id'] ) ) );
		$this->refused( 'db', 500, ZRP_Zones::remove( $z['id'], self::OWNER ) );
		$GLOBALS['wpdb']->fail = '';
		$this->assertSame( array( 'Northtown' ), array_column( ZRP_Zones::visible( self::ANN ), 'name' ) );
		$this->call( 'rest_delete', array( 'id' => $z['id'] ) );
		$GLOBALS['wpdb']->fail = $no;
		$this->refused( 'db', 500, $this->call( 'rest_undo', array( 'id' => $z['id'] ) ) );
		$GLOBALS['wpdb']->fail = '';
		$this->assertSame( array( 'Northtown' ), array_column( $this->call( 'rest_list' )['removed'], 'name' ), 'its Undo is still offered' );
	}

	public function test_a_team_zone_made_ones_own_is_the_changers(): void {
		$GLOBALS['zdz_test_user_roles'][4] = array( 'administrator' );
		$t = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'team' => 1 ) );
		ZDZ_Test_Rpl::be( 4 );
		$r = $this->call( 'rest_update', array( 'id' => $t['id'], 'team' => 0 ) );
		$this->assertSame( array( false, true ), array( $r['zone']['team'], $r['zone']['mine'] ) );
		$this->assertSame( array(), ZRP_Zones::visible( self::OWNER ) );
	}

	/* ── a zone as a search's place ────────────────────────────────────────────── */

	public function test_a_name_is_heard_only_where_a_place_is_said(): void {
		$zs = array();
		foreach ( array( 'Northtown', 'Northtown 2', 'The Park', 'Example Rd area, Sampletown', 'Lake' ) as $i => $name ) {
			$zs[] = array( 'id' => $i + 1, 'name' => $name, 'kind' => 'focus' );
		}
		$zs[] = array( 'id' => 9, 'name' => 'Southtown', 'kind' => 'keepout' );
		$hear = function ( $place, $text = '' ) use ( $zs ) { return ZRP_Zones::named( $zs, $place, $text )['id'] ?? 0; };
		$this->assertSame( 1, $hear( '', 'park the trailer in Northtown' ) );
		$this->assertSame( 1, $hear( '', 'Northtown, two days' ), 'said first' );
		$this->assertSame( 1, $hear( '', 'six signs, the northtown zone' ) );
		$this->assertSame( 0, $hear( '', 'the flyers say Northtown wins' ), 'named, but not as a place' );
		$this->assertSame( 2, $hear( '', 'signs in Northtown 2' ), 'the longest name first' );
		$this->assertSame( 2, $hear( 'Northtown', 'signs in Northtown 2' ), 'the reader stopped short in the longer name' );
		$this->assertSame( 1, $hear( '', 'park it in Northtown 2 days' ), 'a number of days is not part of a name' );
		$this->assertSame( 4, $hear( '', 'signs near Example Rd' ), 'a name the app gave is said by its road' );
		$this->assertSame( 0, $hear( '', 'park the trailer near schools' ) );
		$this->assertSame( 0, $hear( '', 'put signs near the park' ), 'the reader\'s own word' );
		$this->assertSame( 3, $hear( '', 'put signs in the park' ) );
		$this->assertSame( 3, $hear( 'the park' ), 'typed as the place it is the zone' );
		$this->assertSame( 0, $hear( 'Sampletown', 'signs in Northtown and Sampletown' ), 'a real place heard wins' );
		$this->assertSame( 0, $hear( '', 'signs in Southtown' ), 'a Keep out is never searched' );
		$this->assertSame( 0, $hear( '', '' ) );
		$zs[] = array( 'id' => 12, 'name' => 'Écluse', 'kind' => 'focus' );
		$hear = function ( $place, $text = '' ) use ( $zs ) { return ZRP_Zones::named( $zs, $place, $text )['id'] ?? 0; };
		$this->assertSame( array( 12, 12, 12 ), array( $hear( 'écluse' ), $hear( 'ÉCLUSE' ), $hear( '', 'six signs in écluse' ) ), 'capitals of any alphabet' );
		$this->assertSame( 0, $hear( "\xC3\x28", "in \xC3\x28" ), 'text that is no text names nothing' );
	}

	public function test_a_zone_as_a_place_in_words(): void {
		$this->assertSame( array( 'Northtown zone', 'Our Zone', 'Example Rd area, Sampletown' ), array_map( array( 'ZRP_Zones', 'label' ), array( 'Northtown', 'Our Zone', 'Example Rd area, Sampletown' ) ) );
		$this->assertSame( array( 'kind' => 'zone', 'text' => 'Northtown', 'zone' => 5 ), ZRP_Zones::where_of( array( 'id' => 5, 'name' => 'Northtown' ) ) );
	}

	public function test_a_zone_is_searched_in_the_boxes_it_fills_most(): void {
		$g    = ZRP_Zones::clean( ZDZ_Test_RpSigns::ring( 300 ) );
		$one  = ZRP_Zones::tiles( $g, 4, 0.01, 0.013 );
		$this->assertCount( 1, $one, 'a zone that fits one box is one box' );
		$this->assertEqualsWithDelta( 40.0, $one[0]['center'][0], 0.001 );
		$wide = ZRP_Zones::clean( ZDZ_Test_RpSigns::stroke( array( array( 0, 0 ), array( 6000, 0 ), array( 6000, 6000 ), array( 5000, 6000 ), array( 5000, 1000 ), array( 0, 1000 ) ) ) );
		$all  = ZRP_Zones::tiles( $wide, 99, 0.01, 0.013 );
		$this->assertGreaterThan( 3, count( $all ) );
		$cover = array_column( $all, 'cover' );
		$sorted = $cover;
		rsort( $sorted );
		$this->assertSame( $sorted, $cover, 'the fullest first' );
		$this->assertGreaterThan( 0, min( $cover ), 'never a box it does not touch' );
		$this->assertCount( 2, ZRP_Zones::tiles( $wide, 2, 0.01, 0.013 ) );
	}

	public function test_a_map_shows_the_zones_near_it(): void {
		$z  = ZDZ_Test_RpSigns::zone( self::ANN );
		$zs = ZRP_Zones::visible( self::ANN );
		$this->assertSame( array( $z['id'] ), array_column( ZRP_Zones::overlay( $zs, array( $z['box'] ) ), 'id' ) );
		$this->assertSame( array(), ZRP_Zones::overlay( $zs, array( array( 'xmin' => 0, 'ymin' => 0, 'xmax' => 1, 'ymax' => 1 ) ) ) );
	}

	public function test_which_zones_a_point_stands_in(): void {
		$f = ZDZ_Test_RpSigns::zone( self::ANN );
		$k = ZDZ_Test_RpSigns::zone( self::ANN, array( 'kind' => 'keepout', 'poly' => ZDZ_Test_RpSigns::ring( 150 ) ) );
		$at = ZRP_Zones::at( ZRP_Zones::visible( self::ANN ), 40.0, -90.0 );
		$this->assertSame( array( array( $k['id'] ), array( $f['id'] ) ), array( array_column( $at['keepout'], 'id' ), array_column( $at['focus'], 'id' ) ) );
	}

	/* ── what stands in it ─────────────────────────────────────────────────────── */

	public function test_signs_and_trailers_standing_inside_are_counted(): void {
		$team = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'team' => 1, 'goal' => 6 ) );
		$own  = ZDZ_Test_RpSigns::zone( self::ANN, array( 'goal' => 6 ) );
		ZDZ_Test_RpSigns::drop( self::ANN, array( array( 0, 0 ), array( 0, 310 ), array( 0, 900 ) ) );
		ZDZ_Test_RpSigns::drop( self::BO, array( array( 100, 0 ) ) );
		$undone = ZDZ_Test_RpSigns::drop( self::ANN, array( array( 50, 50 ) ) );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->assertTrue( ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => $undone ) )['ok'] );
		ZRP_Zones::flush();
		$this->assertSame( 3, ZRP_Zones::signs_out( ZRP_Zones::get( $team['id'] ) ), 'the team\'s zone counts everyone\'s; one 10 m past the line; none undone' );
		$this->assertSame( 2, ZRP_Zones::signs_out( ZRP_Zones::get( $own['id'] ) ), 'one\'s own zone counts one\'s own' );
		ZDZ_Test_RpSigns::parked( self::ANN, -50, 0 );
		$row = $this->row( $team['id'] );
		$this->assertSame( array( 'Big trailer' ), $row['trailers'] );
		$this->assertStringContainsString( 'Big trailer parked here', $row['words'] );
		$this->assertSame( array( array( 'sign', 'sign', 'sign', 'sign', 'trailer' ), array( 'sign', 'trailer' ) ), array( $this->dots( self::OWNER ), array_values( array_unique( $this->dots( self::ANN ) ) ) ) );
		$this->assertCount( 4, $this->dots( self::ANN ), 'the map shows a person their own' );
	}

	private function row( $id, $uid = self::OWNER ): array { return ZRP_Zones::out( ZRP_Zones::get( $id ), $uid, true ); }

	private function dots( $uid ): array {
		$k = array_column( ZRP_Zones::pins( $uid ), 'k' );
		sort( $k );
		return $k;
	}

	public function test_the_map_opens_where_the_person_works(): void {
		$this->assertNull( ZRP_Zones::view_box( array(), self::ANN ), 'nothing says where' );
		ZDZ_Test_RpSigns::parked( self::ANN, 1000, 2000 );
		$at = ZDZ_Test_RpSigns::at( 1000, 2000 );
		$b  = ZRP_Zones::view_box( array(), self::ANN );
		$this->assertEqualsWithDelta( $at[0], $b['ymin'], 0.0001 );
		$z = ZDZ_Test_RpSigns::zone( self::ANN );
		$this->assertEqualsWithDelta( $z['box']['ymax'], ZRP_Zones::view_box( ZRP_Zones::visible( self::ANN ), self::ANN )['ymax'], 0.000001 );
	}

	/* ── My next, and a log's card ─────────────────────────────────────────────── */

	public function test_a_goal_not_met_is_a_next_step_for_whoever_keeps_it(): void {
		$own  = ZDZ_Test_RpSigns::zone( self::ANN, array( 'goal' => 2, 'name' => 'Ann\'s corner' ) );
		$team = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'team' => 1, 'goal' => 5, 'promote' => 'Lamp repair' ) );
		$this->assertSame( array( 'zone:' . $own['id'] ), array_column( ZRP_Zones::goal_items( self::ANN ), 'key' ), 'the team\'s goal is not hers' );
		$this->assertSame( array( 'zone:' . $team['id'] ), array_column( ZRP_Zones::goal_items( self::OWNER ), 'key' ) );
		$this->assertSame( array(), ZRP_Zones::goal_items( self::BO ) );
		$it = ZRP_Zones::goal_items( self::OWNER )[0];
		$this->assertSame( array( 'zone_goal', 'marketing', 'Northtown: 0 of 5 signs out', 'Keep 5 yard signs out in this team focus zone · Lamp repair' ), array( $it['step'], $it['kind'], $it['label'], $it['why'] ) );
		$this->assertSame( '', $it['project']['id'], 'no Project behind it' );
		$this->assertSame( array( 'route-planner', $team['id'] ), array( $it['start']['app'], $it['start']['options']['zone'] ) );
		$this->assertContains( 'zone:' . $own['id'], array_column( ZRP_Mkt::filter_my_next( array(), self::ANN ), 'key' ), 'it reaches My next' );
		ZDZ_Test_RpSigns::drop( self::ANN, array( array( 0, 0 ), array( 50, 0 ) ) );
		$this->assertSame( array(), ZRP_Zones::goal_items( self::ANN ), 'met: nothing to do' );
	}

	public function test_at_most_three_the_furthest_below_first_and_booked_signs_count(): void {
		global $wpdb;
		foreach ( array( 1, 9, 4, 6 ) as $goal ) {
			ZDZ_Test_RpSigns::zone( self::ANN, array( 'goal' => $goal, 'name' => 'Goal ' . $goal ) );
		}
		$this->assertSame( array( 'Goal 9: 0 of 9 signs out', 'Goal 6: 0 of 6 signs out', 'Goal 4: 0 of 4 signs out' ), array_column( ZRP_Zones::goal_items( self::ANN ), 'label' ) );
		$wpdb->elsewhere( "INSERT INTO wp_zrp_placements (id, kind, user_id, state, created_at, updated_at) VALUES (50, 'signs', " . self::ANN . ", 'planned', '2026-01-05 15:00:00', '2026-01-05 15:00:00')" );
		for ( $i = 0; $i < 6; $i++ ) {
			$wpdb->elsewhere( "INSERT INTO wp_zrp_signs (placement_id, user_id, state, plan_lat, plan_lng, created_at, updated_at) VALUES (50, " . self::ANN . ", 'planned', 40.0, -90.0, '2026-01-05 15:00:00', '2026-01-05 15:00:00')" );
		}
		ZRP_Zones::flush();
		$this->assertSame( array( 'Goal 9: 0 of 9 signs out, 6 booked' ), array_column( ZRP_Zones::goal_items( self::ANN ), 'label' ), 'the others have enough booked' );
	}

	public function test_a_log_inside_a_keep_out_is_said_and_never_refused(): void {
		$k = ZDZ_Test_RpSigns::zone( self::OWNER, array( 'team' => 1, 'kind' => 'keepout', 'name' => 'Model Estates', 'note' => 'They asked us not to' ) );
		$id = ZDZ_Test_RpSigns::drop( self::ANN, array( array( 0, 0 ) ) );
		$it = ZDZ_Test_Rpl::item( $id );
		$this->assertSame( 'out', $it['status'] );
		$this->assertSame( array( array( 'zone' => $k['id'], 'kind' => 'keepout', 'mark' => true, 'use_design' => '', 'line' => 'Inside Keep out: Model Estates (They asked us not to). Logged anyway.' ) ), $it['zones'] );
	}

	public function test_a_focus_zone_says_what_it_promotes_and_offers_the_design_that_does(): void {
		ZDZ_Test_RpSigns::zone( self::ANN, array( 'promote' => 'Lamp repair', 'goal' => 3 ) );
		$at = array( array( 40.0, -90.0 ) );
		$l  = ZRP_Zones::lines_for( $at, self::ANN, 'Rug cleaning', 'yard' );
		$this->assertSame( array( 'corner', 'In the Northtown focus zone, which promotes Lamp repair · 0 of 3 signs out.' ), array( $l[0]['use_design'], $l[0]['line'] ) );
		$this->assertSame( '', ZRP_Zones::lines_for( $at, self::ANN, 'lamp repair', 'corner' )[0]['use_design'], 'it promotes that already' );
		$this->assertSame( '', ZRP_Zones::lines_for( $at, self::ANN, 'Rug cleaning' )[0]['use_design'], 'a trailer has no design to change' );
		$this->assertSame( array(), ZRP_Zones::lines_for( $at, self::BO, 'Rug cleaning' ), 'the placer\'s zones, never someone else\'s' );
		$this->assertSame( array(), ZRP_Zones::lines_for( array( array( 41.0, -90.0 ) ), self::ANN, '' ) );
	}

	/* ── the page's start ──────────────────────────────────────────────────────── */

	public function test_the_page_starts_with_the_zones_and_so_does_the_trailers_part(): void {
		$z   = ZDZ_Test_RpSigns::zone( self::ANN, array( 'goal' => 2 ) );
		$row = array( 'id' => $z['id'], 'name' => 'Northtown', 'kind' => 'focus', 'team' => false, 'goal' => 2 );
		$b   = ZRP_Zones::filter_boot( array( 'vocab' => array(), 'trailer' => array( 'ready' => 1 ) ), self::ANN );
		$this->assertSame( array( 'on' => 1, 'team' => 0, 'list' => array( $row ) ), $b['zones'] );
		$this->assertSame( $b['zones'], $b['trailer']['zones'] );
		$b = ZRP_Zones::filter_boot( array(), self::OWNER );
		$this->assertSame( array( 1, array() ), array( $b['zones']['team'], $b['zones']['list'] ) );
		$this->assertArrayNotHasKey( 'trailer', $b );
	}

	public function test_before_its_table_is_there_nothing_breaks(): void {
		$GLOBALS['zdz_test_options']['zrp_db_version'] = '1.7.0';
		ZDZ_Test_Rpl::be( self::ANN );
		$this->assertSame( array( array(), null, array() ), array( ZRP_Zones::visible( self::ANN ), ZRP_Zones::get( 1 ), ZRP_Zones::all() ) );
		foreach ( array( 'rest_list', 'rest_create', 'rest_update', 'rest_delete', 'rest_undo' ) as $cb ) {
			$this->refused( 'not_ready', 503, $this->call( $cb, array( 'id' => 1 ) ) );
		}
		$this->assertSame( 0, ZRP_Zones::boot( self::ANN )['on'] );
	}

	public function test_a_size_in_the_units_the_business_uses(): void {
		$this->assertSame( '0.48 sq mi', ZRP_Zones::size_words( 1250000 ) );
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'units' => 'metric' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( '1.25 km²', ZRP_Zones::size_words( 1250000 ) );
	}
}
