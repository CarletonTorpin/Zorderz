<?php
/**
 * The Marketing side of Projects with the Doorhangers app's own answers: a route planned, due, overdue, being walked and
 * finished arrives in its section, with its words and its way back into Doorhangers, and only for whoever may see it.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/doorhangers-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-hierarchy.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-my-next.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-marketing.php';

final class JobsMarketingDoorhangersTest extends ZDhW_Case {

	/** @var int */
	private $now;

	protected function setUp(): void {
		parent::setUp();
		$this->now = (int) strtotime( '2026-04-14 15:00:00 UTC' );
		ZDH_Mkt::$now        = $this->now;
		ZJOB_Marketing::$now = $this->now;
		unset( $GLOBALS['wp_filter'] );
		$GLOBALS['zdz_test_filters']['zdz_marketing_items'] = array( 'ZDH_Mkt', 'filter_items' );
		$GLOBALS['zdz_test_filters']['zdz_extra_allowed_apps'] = function ( $apps ) { return array_merge( (array) $apps, array( 'projects', 'doorhangers' ) ); }; // all of them hold both
	}
	protected function tearDown(): void {
		ZDH_Mkt::$now        = null;
		ZJOB_Marketing::$now = null;
		parent::tearDown();
	}

	private function drop( array $f ): int {
		$this->db->insert( ZDH_DB::t_drops(), $f + array( 'created_at' => '2026-03-01 09:00:00', 'created_by' => self::ALEX, 'status' => 'planned', 'method' => 'map', 'name' => '', 'streets_summary' => 'Oak St', 'city' => 'Sampletown', 'zip' => '00001', 'address_count' => 40, 'assigned_uid' => self::JORDAN, 'delivered_by_uid' => 0, 'service' => 'Example service' ) );
		return $this->db->insert_id;
	}

	public function test_routes_arrive_in_their_sections_for_whoever_may_see_them(): void {
		$soon = $this->drop( array( 'drop_date' => '2026-04-20' ) );
		$due  = $this->drop( array( 'drop_date' => '2026-04-14' ) );
		$late = $this->drop( array( 'due_by' => '2026-04-10' ) );
		$walk = $this->drop( array( 'status' => 'in_progress', 'started_at' => '2026-04-14 14:00:00', 'delivered_by_uid' => self::JORDAN ) );
		$done = $this->drop( array( 'status' => 'done', 'finished_at' => '2026-04-12 16:00:00', 'quantity' => 38, 'delivered_by_uid' => self::JORDAN ) );
		$old  = $this->drop( array( 'status' => 'done', 'finished_at' => '2025-12-12 16:00:00', 'quantity' => 30, 'delivered_by_uid' => self::JORDAN ) );
		$his  = $this->drop( array( 'drop_date' => '2026-04-21', 'assigned_uid' => self::SAM ) );
		$key  = function ( int ...$ids ) { return array_map( function ( $i ) { return 'hangers:' . $i; }, $ids ); };

		$got = ZJOB_Marketing::for_viewer( self::JORDAN );
		$this->assertSame( $key( $late, $due, $walk, $soon, $done ), array_column( $got['items'], 'key' ), 'overdue, due today, being walked; then what is coming; then done' );
		$by = array_column( $got['items'], null, 'key' );
		$this->assertSame( array( 'overdue', '40 houses · not walked' ), array( $by[ 'hangers:' . $late ]['status'], $by[ 'hangers:' . $late ]['line'] ) );
		$this->assertSame( array( 'walking', array( 'total' => 40, 'hung' => 0 ), array( 'do' => 'open', 'label' => 'Resume in Doorhangers' ) ), array( $by[ 'hangers:' . $walk ]['status'], $by[ 'hangers:' . $walk ]['count'], $by[ 'hangers:' . $walk ]['next'] ) );
		$this->assertSame( array( '38 hung', '2026-04-12', array( 'app' => 'doorhangers', 'options' => array( 'drop_id' => $done ) ) ), array( $by[ 'hangers:' . $done ]['line'], $by[ 'hangers:' . $done ]['back_at'], $by[ 'hangers:' . $done ]['open'] ) );
		$this->assertSame( '2026-04-13', $got['week_start'], 'so the walk of the 12th was last week' );

		$this->assertSame( $key( $done, $old ), array_slice( array_column( ZJOB_Marketing::for_viewer( self::JORDAN, true )['items'], 'key' ), -2 ), 'what is older comes when it is asked for' );
		$this->assertContains( 'hangers:' . $his, array_column( ZJOB_Marketing::for_viewer( self::ALEX )['items'], 'key' ), 'an administrator sees a colleague\'s' );
		$this->assertSame( $key( $his ), array_column( ZJOB_Marketing::for_viewer( self::SAM )['items'], 'key' ), 'a colleague only their own' );
		$this->assertSame( array(), ZJOB_Marketing::for_viewer( self::DEVICE )['items'] );
	}
}
