<?php
/**
 * Route Planner: the last good forecast is kept for while the weather service does not answer.
 *
 *   - A good answer is kept half an hour as the forecast, and twelve hours as the last one.
 *   - While the service is down that one is used, and says when it was read; after a failure it is not asked again at once.
 *   - One older than twelve hours is no forecast; neither is none at all.
 *   - A walk planned on an older forecast says so.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-trailer.php';

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) { return isset( $GLOBALS['zdz_test_rpt_get'] ) ? call_user_func( $GLOBALS['zdz_test_rpt_get'], $url, $args ) : new WP_Error( 'off', 'no network in a test' ); }
}

final class RoutePlannerForecastTest extends TestCase {

	/** @var string[] */
	private $asked = array();

	protected function setUp(): void {
		ZDZ_Test_Rpl::open();
		$this->asked = array();
		$this->answer( $this->sky() );
	}
	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_rpt_get'] );
		ZDZ_Test_Rpl::close();
	}

	private function answer( $body, $code = 200 ): void {
		$asked = &$this->asked;
		$GLOBALS['zdz_test_rpt_get'] = function ( $url ) use ( $body, $code, &$asked ) {
			$asked[] = $url;
			return null === $body ? new WP_Error( 'http', 'timed out' ) : array( 'response' => array( 'code' => $code ), 'body' => json_encode( $body ) );
		};
	}

	/** Two calm days. */
	private function sky(): array {
		$out = array( 'timezone' => 'UTC', 'hourly' => array( 'time' => array(), 'precipitation_probability' => array(), 'precipitation' => array(), 'wind_speed_10m' => array(), 'wind_gusts_10m' => array() ), 'daily' => array( 'time' => array(), 'precipitation_sum' => array( 0, 0 ) ) );
		foreach ( array( 0, 1 ) as $d ) {
			$day = gmdate( 'Y-m-d', time() + $d * 86400 );
			$out['daily']['time'][] = $day;
			for ( $h = 0; $h < 24; $h++ ) {
				$out['hourly']['time'][]                      = $day . sprintf( 'T%02d:00', $h );
				$out['hourly']['precipitation_probability'][] = 0;
				$out['hourly']['precipitation'][]             = 0;
				$out['hourly']['wind_speed_10m'][]            = 3;
				$out['hourly']['wind_gusts_10m'][]            = 8;
			}
		}
		return $out;
	}

	private function skip_with_another_network(): void {
		if ( __FILE__ !== ( new ReflectionFunction( 'wp_remote_get' ) )->getFileName() ) {
			$this->markTestSkipped( 'another suite stands in for the network here' );
		}
	}

	/** Half an hour later: the forecast has gone, the last one has not. */
	private function later(): void { unset( $GLOBALS['zdz_test_transients'][ 'zrp_wx_' . md5( ZRP_Weather::cell( 40.0, -90.0 ) ) ], $GLOBALS['zdz_test_transients']['zrp_wx_down'] ); }

	public function test_the_last_good_forecast_stands_in(): void {
		$this->skip_with_another_network();
		$good = ZRP_Weather::forecast( 40.0, -90.0 );
		$this->assertArrayNotHasKey( 'stale', $good );
		$this->assertArrayNotHasKey( 'at', $good );
		ZRP_Weather::forecast( 40.001, -90.001 );
		$this->assertCount( 1, $this->asked, 'near by is the same square' );
		$this->later();
		$this->answer( null );
		$err = '';
		$old = ZRP_Weather::forecast( 40.0, -90.0, $err );
		$this->assertSame( 'unreachable', $err, 'and it is said that the service did not answer' );
		$this->assertSame( $good['hourly'], $old['hourly'] );
		$this->assertEqualsWithDelta( time(), $old['stale'], 5 );
		ZRP_Weather::forecast( 40.0, -90.0 );
		$this->assertCount( 2, $this->asked, 'asked once more, and then not again at once' );
		$walk = ZRP_Weather::for_walk( 40.0, -90.0, gmdate( 'Y-m-d', time() + 86400 ), 10, 2 );
		$this->assertSame( array( 'ok', $old['stale'] ), array( $walk['status'], $walk['stale'] ), 'a walk planned on it says how old it is' );
	}

	public function test_a_bad_answer_is_no_forecast_either(): void {
		$this->skip_with_another_network();
		ZRP_Weather::forecast( 40.0, -90.0 );
		$this->later();
		$this->answer( array( 'error' => true ), 500 );
		$this->assertArrayHasKey( 'stale', ZRP_Weather::forecast( 40.0, -90.0 ) );
	}

	public function test_an_old_one_or_none_is_no_forecast(): void {
		$GLOBALS['zdz_test_transients']['zrp_wx_down'] = 'unreachable';
		$err = '';
		$this->assertNull( ZRP_Weather::forecast( 40.0, -90.0, $err ) );
		$this->assertSame( 'unreachable', $err );
		$key = 'zrp_wx_last_' . md5( ZRP_Weather::cell( 40.0, -90.0 ) );
		$sky = $this->sky();
		$GLOBALS['zdz_test_transients'][ $key ] = $sky + array( 'at' => time() - ZRP_Weather::LAST_S + 60 );
		$this->assertSame( time() - ZRP_Weather::LAST_S + 60, ZRP_Weather::forecast( 40.0, -90.0 )['stale'] );
		$GLOBALS['zdz_test_transients'][ $key ] = $sky + array( 'at' => time() - ZRP_Weather::LAST_S - 60 );
		$this->assertNull( ZRP_Weather::forecast( 40.0, -90.0 ) );
		$this->assertSame( 'error', ZRP_Weather::for_walk( 40.0, -90.0, gmdate( 'Y-m-d' ), 10, 2 )['status'] );
		$this->assertNull( ZRP_Weather::forecast( 0, 0 ), 'no place, no forecast' );
	}

	public function test_a_wind_is_said_in_the_businesss_units(): void {
		$this->assertSame( array( '20 mph', '18.6 mph' ), array( ZRP_Weather::wind( 20 ), ZRP_Weather::wind( 18.6 ) ) );
	}
}
