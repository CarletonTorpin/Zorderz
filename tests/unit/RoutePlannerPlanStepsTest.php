<?php
/**
 * Route Planner: the ZIP code a phone is in, the check before a route is made, and what is listed afterwards.
 *
 *   - the phone's own point goes to nobody: houses are read in a box round a grid point, and only a ZIP code comes back;
 *   - a route whose day has gone by is refused, never made with no day on it;
 *   - each walk's parking corner and road segments go to Doorhangers for drawing, a bounded number of them;
 *   - the list says whose press a route was, and which routes Doorhangers itself has planned.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-hang.php';

final class RoutePlannerPlanStepsTest extends TestCase {

	const HERE = array( 'lat' => 40.00123, 'lng' => -90.00077 );

	protected function setUp(): void {
		ZDZ_Test_Rph::open();
		foreach ( array( ZDZ_Test_Rph::ANN, ZDZ_Test_Rph::BO ) as $uid ) {
			$GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_allowed_apps'] = array( 'route-planner', 'doorhangers' );
		}
	}
	protected function tearDown(): void { ZDZ_Test_Rph::close(); }

	private function near( array $answers, array $at = self::HERE, array &$asked = null ) {
		ZDZ_Test_Rph::verbs( array( ZRP_Plan::VERB_AREA => function () use ( &$answers ) { return array_shift( $answers ) ?? array( 'success' => true, 'houses' => array() ); } ), $asked );
		return ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_near' ), $at );
	}
	private function houses( array $zips, float $lat = 40.0012, float $lng = -90.0008 ): array {
		$out = array();
		foreach ( $zips as $i => $z ) {
			$out[] = array( 'lat' => $lat + $i * 0.0004, 'lng' => $lng, 'zip' => $z );
		}
		return array( 'success' => true, 'houses' => $out );
	}
	private function code_of( $r ): string { return is_wp_error( $r ) ? $r->get_error_code() : ''; }

	/* ── where the phone is ───────────────────────────────────────────────────────── */

	public function test_the_nearest_houses_say_the_zip_code(): void {
		$this->assertSame( array( 'ok' => true, 'zip' => '12345' ), $this->near( array( $this->houses( array( '12345-0001', '12345', '12346', '12346', '12346' ) ) ) ), 'the nearest count most, not the most' );
	}

	public function test_the_point_itself_goes_nowhere(): void {
		$r   = $this->near( array( $this->houses( array( '12345' ) ) ), self::HERE, $asked );
		$box = $asked[0][1]['envelope'];
		$mid = array( round( ( $box['ymin'] + $box['ymax'] ) / 2, 4 ), round( ( $box['xmin'] + $box['xmax'] ) / 2, 4 ) );
		$this->assertSame( array( 40.0, -90.0 ), $mid, 'the box stands round a grid point' );
		$text = json_encode( array( $asked, $r, $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_transients'], $GLOBALS['wpdb']->log ) );
		foreach ( array( '40.0012', '90.0007', '90.0008' ) as $part ) {
			$this->assertStringNotContainsString( $part, $text );
		}
	}

	public function test_no_houses_near_is_said_after_a_wider_look(): void {
		$this->assertSame( 'no_houses', $this->code_of( $this->near( array(), self::HERE, $asked ) ) );
		$this->assertCount( 2, $asked, 'one wider look, no more' );
		$this->assertGreaterThan( $asked[0][1]['envelope']['xmax'], $asked[1][1]['envelope']['xmax'] );
		$this->assertSame( '12346', $this->near( array( array( 'success' => true, 'houses' => array() ), $this->houses( array( '12346' ) ) ) )['zip'] );
	}

	public function test_a_point_that_is_no_point_and_a_map_that_does_not_answer(): void {
		foreach ( array( array(), array( 'lat' => 0, 'lng' => 0 ), array( 'lat' => 91, 'lng' => 0 ), array( 'lat' => 'x', 'lng' => 1 ), array( 'lat' => INF, 'lng' => 1 ) ) as $at ) {
			$this->assertSame( 'no_point', $this->code_of( $this->near( array(), $at, $asked ) ) );
			$this->assertSame( array(), $asked, 'nobody is asked' );
		}
		$r = $this->near( array( array( 'success' => false, 'message' => 'The address map is down.' ) ) );
		$this->assertSame( array( 'near', 'Your ZIP could not be found (The address map is down).' ), array( $r->get_error_code(), $r->get_error_message() ) );
		ZDZ_Test_Rph::verbs( array() );
		$this->assertSame( 'no_doorhangers', $this->code_of( ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_near' ), self::HERE ) ) );
	}

	/* ── the check, the press, the list ───────────────────────────────────────────── */

	private function send( array $more = array(), array &$got = null ) {
		$got = null;
		ZDZ_Test_Rpl::filter( 'zdh_plan_preview', function ( $x, $uid, $args ) use ( &$got ) { $got = $args; return array( 'ok' => true, 'token' => 'tok-1', 'summary' => array( 'houses' => 2 ) ); } );
		return ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_send' ), $more + array( 'walks' => array( array( 'a', 'b' ) ), 'streets' => array( 'Example Ln' ), 'zip' => '12345', 'date' => ZRP_Plan::today(), 'hours' => '9-11' ) );
	}

	public function test_a_day_gone_by_is_refused(): void {
		$yesterday = gmdate( 'Y-m-d', strtotime( ZRP_Plan::today() . ' 12:00:00 UTC' ) - 86400 );
		$r         = $this->send( array( 'date' => $yesterday ), $got );
		$this->assertSame( array( 'bad_date', null ), array( $this->code_of( $r ), $got ), 'Doorhangers is not even asked' );
		$this->assertSame( ZRP_Plan::today(), ( function () { $this->send( array(), $g ); return $g['due_by']; } )() );
		$this->send( array( 'date' => '' ), $got );
		$this->assertSame( '', $got['due_by'], 'no day at all is the person\'s own choice' );
	}

	public function test_where_to_park_and_the_loops_go_along_bounded(): void {
		$meta = array_fill( 0, 30, array( 'park' => array( 40.0, -90.0 ), 'm' => 900, 'private' => true ) );
		$this->send( array( 'walk_meta' => $meta, 'walk_segs' => array_merge( array( 7, '8', 'x', array( 1 ) ), range( 100, 900 ) ) ), $got );
		$this->assertCount( ZRP_Plan::MAX_WALKS, $got['walk_meta'] );
		$this->assertCount( 400, $got['walk_segs'] );
		$this->assertSame( array( 7, '8', 100 ), array_slice( $got['walk_segs'], 0, 3 ) );
		$this->send( array( 'walk_meta' => 'x', 'walk_segs' => 'y' ), $got );
		$this->assertSame( array( false, false ), array( isset( $got['walk_meta'] ), isset( $got['walk_segs'] ) ) );
	}

	public function test_the_list_says_whose_press_it_was(): void {
		$this->send();
		ZDZ_Test_Rpl::filter( 'zdh_plan_create', function () { return array( 'success' => true, 'id' => 41, 'houses' => 2, 'name' => 'Example Ln', 'due_by' => ZRP_Plan::today(), 'for' => array( 'id' => ZDZ_Test_Rph::BO ) ); } );
		$made = ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_create' ), array( 'token' => 'tok-1' ) );
		$row  = ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_sends' ) )['sends'][0];
		$this->assertSame( array( $made['logged'], ZDZ_Test_Rph::ANN, 'Ann Example', 'Bo Sample', 41, 'Example Ln', 2 ), array( $row['id'], $row['by_id'], $row['by'], $row['for'], $row['drop_id'], $row['name'], $row['houses'] ) );
		ZDZ_Test_Rpl::be( ZDZ_Test_Rph::BO );
		$this->assertSame( array(), ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_sends' ) )['sends'], 'somebody else\'s list is their own' );
	}

	public function test_the_routes_doorhangers_planned_itself(): void {
		$route = function ( $id, array $more = array() ) { return $more + array( 'id' => $id, 'status' => 'planned', 'source' => 'plan', 'name' => 'Example Ln', 'houses' => 40, 'planned_for' => '2026-01-09', 'est_min' => 60, 'assigned_name' => 'Ann Example', 'house_list' => array( '10 Example Ln' ) ); };
		$list  = array_merge( array( $route( 1, array( 'source' => 'routeplanner' ) ), $route( 2, array( 'status' => 'in_progress' ) ), $route( 3 ), 'x' ), array_map( $route, range( 10, 30 ) ) );
		ZDZ_Test_Rph::verbs( array( ZRP_Plan::VERB_ROUTES => function () use ( $list ) { return array( 'success' => true, 'routes' => $list ); } ), $asked );
		$got = ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_sends' ) )['planned'];
		$this->assertSame( array( 10, 3, 'mine' ), array( count( $got ), $got[0]['drop_id'], $asked[0][1]['scope'] ), 'neither what this app sent nor a route under way; ten at most' );
		$this->assertSame( array( 'drop_id', 'name', 'houses', 'date', 'hours', 'for', 'est_min' ), array_keys( $got[0] ), 'never a house' );
		ZDZ_Test_Rpl::be( ZDZ_Test_Rph::OWNER );
		ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_sends' ) );
		$this->assertSame( 'all', end( $asked )[1]['scope'] );
		ZDZ_Test_Rph::verbs( array( ZRP_Plan::VERB_ROUTES => function () { return array( 'success' => false, 'message' => 'x' ); } ) );
		$this->assertNull( ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_sends' ) )['planned'], 'not known is not "none"' );
		$GLOBALS['zdz_test_user_roles'][20] = array( 'zdz_mfg' );   // on the team, and not one of Doorhangers' people
		ZDZ_Test_Rph::verbs( array( ZRP_Plan::VERB_ROUTES => function () use ( $list ) { return array( 'success' => true, 'routes' => $list ); } ), $asked );
		ZDZ_Test_Rpl::be( 20 );
		$this->assertSame( array( null, array() ), array( ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_sends' ) )['planned'], $asked ), 'somebody without Doorhangers is told nothing of its routes' );
	}

	/* ── one clock and one set of choices ─────────────────────────────────────────── */

	public function test_the_page_is_told_the_choices_it_draws(): void {
		$b = ZRP_REST::plan_boot( ZDZ_Test_Rph::ANN, zrp_get_settings() );
		$this->assertSame( array( ZRP_Plan::HOURS, range( 8, 16 ), 600 ), array( $b['choices']['hours'], $b['choices']['start'], $b['check_secs'] ) );
		$this->assertGreaterThanOrEqual( 0, $b['day_secs'] );
		$this->assertLessThan( 86400, $b['day_secs'] );
		$this->assertSame( array( 1.0, 1.5, 2.0, 3.0, 4.0, 4.0 ), array_map( array( 'ZRP_Plan', 'nearest_hours' ), array( 0.2, 1.4, 2.5, 3.4, 3.6, 99 ) ), 'a tie goes to the shorter' );
	}

	public function test_an_hour_a_day_and_a_length_as_the_business_writes_them(): void {
		$this->assertSame( array( '9 am', '12 pm', '4 pm', '1.5', '2' ), array( ZRP_Words::hour( 9 ), ZRP_Words::hour( 12 ), ZRP_Words::hour( 16 ), ZRP_Words::length( 1.5 ), ZRP_Words::length( 2.0 ) ) );
		$this->assertSame( array( 'Sat, Jan 10', 'not a day' ), array( ZRP_Words::day( '2026-01-10' ), ZRP_Words::day( 'not a day' ) ) );
	}
}
