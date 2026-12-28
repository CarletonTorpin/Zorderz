<?php
/**
 * The home screen of somebody who turned Leads and Surveys off: without a CRM there is nothing those tiles could count.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key = '', $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ( $single ? '' : array() ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-kpi-metrics.php';

final class HomeTilesOfKeptAppsTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_user_meta'] );
	}

	public function test_a_tile_goes_with_its_app(): void {
		if ( class_exists( 'ZDZ_Core_Nutshell', false ) && ( new ZDZ_Core_Nutshell() )->is_configured() ) {
			$this->markTestSkipped( 'another test connected a CRM' );
		}
		$all = ZDZ_KPI_Metrics::TILES;
		$this->assertSame( $all, ZDZ_KPI_Metrics::of_kept_apps( $all, 5 ), 'nothing was turned off' );
		$GLOBALS['zdz_test_user_meta'][5]['zdz_denied_apps'] = array( 'game', 'inbox' );
		$this->assertSame( $all, ZDZ_KPI_Metrics::of_kept_apps( $all, 5 ), 'other apps' );
		$GLOBALS['zdz_test_user_meta'][5]['zdz_denied_apps'] = array( 'leads', 'surveys' );
		$this->assertSame( array( 'ytd_revenue', 'mtd_revenue', 'estimates_mtd', 'google_reviews', 'website_reviews' ), ZDZ_KPI_Metrics::of_kept_apps( $all, 5 ) );
		$this->assertSame( $all, ZDZ_KPI_Metrics::of_kept_apps( $all, 6 ), 'for this person alone' );
	}
}
