<?php
/**
 * What a street is like to walk (ZCH_Walk, the registry verb charts.walk_facts): who may ask, which ids go, how each fact is
 * checked, and when a set is kept.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once __DIR__ . '/support/charts-doors-doubles.php';
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook, $cb = false ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/doorhangers/app.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/route-planner/app.php';

final class ChartsWalkDoorTest extends TestCase {

	const FACT = array( 'z0' => 120.5, 'z1' => 131.0, 'rise' => 10.5, 'fall' => 0.0, 'ta' => 1.38, 'tb' => 0.97, 'gmax' => 9.5, 'cl' => 2.5, 'cr' => -1.0, 'schools' => array( array( 'E', 120 ), array( 'H', 380 ) ), 'church' => 60, 'sw' => 1, 'p0' => array( 10.0, 20.0 ), 'p1' => array( 10.0, 20.002 ) );

	/** @var ZDZ_Test_Doors_Hub */
	private $hub;

	protected function setUp(): void {
		$this->hub = new ZDZ_Test_Doors_Hub( array( $this, 'answer' ) );
		zdz_test_doors_start( $this->hub );
	}
	protected function tearDown(): void { zdz_test_doors_stop(); }

	public function answer( string $op, array $body ): array {
		$all = array(
			1001 => self::FACT,
			1002 => array( 'ta' => 9.0 ) + self::FACT,                       // a hill out of range.
			1003 => array( 'schools' => array( array( 'X', 10 ), array( 'M', 900 ), array( 'E', 50 ), array( 'E', 60 ) ), 'church' => 200, 'shop' => 12, 'sw' => 3, 'p0' => array( 10.0, 20.0 ), 'p1' => array( 10.0, 20.001 ) ),
			1004 => array( 'church' => 20 ),                                 // no first point.
			5555 => self::FACT,                                              // never asked.
		);
		$facts = array_intersect_key( $all, array_flip( array_merge( $body['segs'], array( 5555 ) ) ) );
		return array( 'ok' => true, 'data' => array( 'ready' => true, 'built' => '2026-12-18T05:00:00Z', 'facts' => $facts ) );
	}
	private function ask( $segs, array $more = array() ): array { return ZCH_Walk::from_capability( $more + array( 'user_id' => 1, 'segs' => $segs ) ); }
	private function kept(): array { return preg_grep( '/^zch_wf_/', array_keys( $GLOBALS['zdz_test_transients'] ) ); }

	public function test_who_may_ask(): void {
		$GLOBALS['zdz_test_user_roles'][6] = array( 'subscriber' );
		$GLOBALS['zdz_test_user_meta'][6]  = array( 'zdz_denied_apps' => array( 'doorhangers', 'route-planner' ) );
		foreach ( array( 'kiosk' => array( 'is_kiosk' => true ), 'signed_out' => array( 'user_id' => 0 ), 'no_app' => array( 'user_id' => 6 ), 'privacy_view' => array( 'user_id' => 3 ) ) as $why => $who ) {
			$this->assertSame( $why, $this->ask( array( 1001 ), $who )['reason'] );
		}
		$this->assertSame( 'kiosk', $this->ask( array( 1001 ), array( 'user_id' => 5 ) )['reason'], 'the shared device by its role' );
		$GLOBALS['zdz_test_current_user'] = 3;
		$this->assertSame( 'privacy_view', $this->ask( array( 1001 ) )['reason'], 'whatever id is named' );
		$this->assertSame( 0, $this->hub->spoken() );
		$d = ZCH_Walk::descriptors()['charts.walk_facts'];
		$this->assertSame( array( 'viewer', false, false, false ), array( $d['tier'], $d['side_effect'], $d['kiosk'], $d['chat'] ) );
	}

	public function test_which_ids_go(): void {
		$this->ask( array( 1001, '1002', 1001, 0, -4, true, 'x', 1003, 1004, 1.5 ) );
		$call = $this->hub->calls[0];
		$this->assertSame( array( 1001, 1002, 1003, 1004 ), $call['body']['segs'] );
		$this->assertSame( array( 'walk_facts', 6, ZCH_Walk::block() ), array( $call['op'], $call['timeout'], $call['body']['access'] ) );
		$this->assertCount( 1500, ZCH_Walk::clean_ids( range( 1, 1500 ) ) );
		$this->assertSame( 'too_many', $this->ask( range( 1, 1501 ) )['error'] );
		$this->assertSame( 'no_segments', $this->ask( '1001' )['error'] );
		$this->assertSame( array( true, array() ), array( $this->ask( array() )['success'], $this->ask( array() )['facts'] ) );
		$this->assertCount( 1, $this->hub->calls );
	}

	public function test_each_fact_is_checked_and_the_hill_together(): void {
		$r = $this->ask( array( 1001, 1002, 1003, 1004 ) );
		$this->assertSame( array( true, '2026-12-18T05:00:00Z' ), array( $r['ready'], $r['built'] ) );
		$this->assertSame( array( 1001, 1002, 1003 ), array_keys( $r['facts'] ), 'only what was asked, and only with a first and a last point' );
		$this->assertEquals( self::FACT, $r['facts'][1001] );
		$this->assertSame( array( 'schools', 'church', 'sw', 'p0', 'p1' ), array_keys( $r['facts'][1002] ) );
		$this->assertSame( array( 'schools' => array( array( 'E', 50 ) ), 'shop' => 12, 'p0' => array( 10.0, 20.0 ), 'p1' => array( 10.0, 20.001 ) ), $r['facts'][1003] );
		$row = (array) $GLOBALS['wpdb']->rows[0][1];
		$this->assertSame( array( 'walk_facts', 4 ), array( $row['op'], $row['rows_out'] ) );
		$this->assertStringNotContainsString( '1001', zdz_test_doors_audit() );
	}

	public function test_a_point_far_outside_the_business_s_region_is_not_a_road_of_it(): void {
		$globe = array( -90.0, 90.0, -180.0, 180.0 );
		$this->assertSame( $globe, ZCH_Walk::box(), 'no region set up: anywhere' );
		$this->assertNotNull( ZCH_Walk::clean_fact( self::FACT, $globe ) );
		$this->assertNull( ZCH_Walk::clean_fact( array( 'p1' => array( 10.0, 181.0 ) ) + self::FACT, $globe ) );
		$this->assertNull( ZCH_Walk::clean_fact( array( 'z0' => 'high' ) + array( 'p0' => self::FACT['p0'], 'p1' => self::FACT['p1'] ), $globe ), 'nothing left to say' );
		$GLOBALS['zdz_test_options'][ ZDH_Geo::SOURCE_OPTION ] = array( 'bbox' => array( 19.0, 9.0, 21.0, 11.0 ) );
		$this->assertSame( array( 8.75, 11.25, 18.75, 21.25 ), ZCH_Walk::box() );
		$this->assertNotNull( ZCH_Walk::clean_fact( self::FACT ) );
		$this->assertNull( ZCH_Walk::clean_fact( array( 'p0' => array( 40.0, 20.0 ) ) + self::FACT ) );
	}

	public function test_a_set_is_kept_a_day_once_the_hub_has_built_its_facts(): void {
		$first = $this->ask( array( 1001, 1002 ) );
		$again = $this->ask( array( 1002, 1001 ) );
		$this->assertCount( 1, $this->hub->calls, 'the same set in another order' );
		$this->assertTrue( $again['cached'] );
		$this->assertSame( $first['facts'], $again['facts'] );
		foreach ( array( array( 'ready' => true, 'built' => '' ), array( 'ready' => true, 'built' => 'yesterday' ), array( 'ready' => false, 'built' => '2026-12-18T05:00:00Z' ) ) as $d ) {
			$GLOBALS['zdz_test_transients'] = array();
			$this->hub->answer              = array( 'ok' => true, 'data' => $d + array( 'facts' => array( 1001 => self::FACT ) ) );
			$r = $this->ask( array( 1001 ) );
			$this->assertTrue( $r['success'] );
			$this->assertSame( $d['ready'] ? 1 : 0, count( $r['facts'] ) );
			$this->assertSame( array(), $this->kept() );
		}
	}

	public function test_a_hub_that_cannot_say(): void {
		$this->hub->answer = zdz_test_doors_error( 'hub_unavailable' );
		$this->assertSame( 'hub_unavailable', $this->ask( array( 1001 ) )['error'] );
		$this->assertSame( 'hub_unavailable', $this->ask( array( 1001 ) )['error'] );
		$this->assertCount( 1, $this->hub->calls, 'a plan does not wait twice for a hub that is asleep' );
		foreach ( array( 'bad_request' => 'hub_too_old', 'forbidden' => 'hub_too_old', 'walkfacts_off' => 'hub_off', 'internal' => 'hub_error' ) as $code => $why ) {
			zdz_test_doors_start( $this->hub );
			$this->hub->answer = zdz_test_doors_error( $code );
			$this->assertSame( $why, $this->ask( array( 1001 ) )['error'] );
			$this->assertFalse( ZCH_Hub_Client::backed_off(), 'it answered' );
		}
		ZCH_Store::$settings = array( 'charts_per_minute' => 0 );
		$this->assertSame( 'rate_limited', $this->ask( array( 1001 ) )['error'] );
		ZCH_Hub_Client::$instead = false;
		$this->assertSame( 'hub_unavailable', $this->ask( array( 1001 ) )['error'] );
	}
}
