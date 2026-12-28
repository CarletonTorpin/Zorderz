<?php
/**
 * Route Planner: the settings of placing yard signs, typed in the business's own units and brought by an Identity Pack.
 *
 *   - A figure left as the form showed it stays exactly what was stored, in feet or metres, however often it is saved.
 *   - A place's size limit is never kept bigger than it was typed.
 *   - A pack brings the spacing alone; what it may not set is refused with the reason, and it never lets the Ai read.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-signs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

final class RoutePlannerPlacingSettingsTest extends TestCase {

	protected function setUp(): void { ZDZ_Test_RpSigns::open(); }
	protected function tearDown(): void { ZDZ_Test_RpSigns::close(); }

	public function test_a_distance_left_as_it_was_shown_never_drifts(): void {
		foreach ( array( 100, 299, 300, 301, 457, 2000 ) as $m ) {
			foreach ( array( true, false ) as $metric ) {
				$shown = ZRP_Sign_Find_Admin::shown_far( $m, $metric );
				$this->assertSame( $m, ZRP_Sign_Find_Admin::typed_far( (string) $shown, $m, $metric ), "$m metres, shown as $shown" );
			}
		}
		$this->assertSame( array( 300, 984 ), array( ZRP_Sign_Find_Admin::shown_far( 300, true ), ZRP_Sign_Find_Admin::shown_far( 300, false ) ) );
		$this->assertSame( array( 305, 450, 300, 300 ), array( ZRP_Sign_Find_Admin::typed_far( '1000', 300, false ), ZRP_Sign_Find_Admin::typed_far( '450', 300, true ), ZRP_Sign_Find_Admin::typed_far( '', 300, false ), ZRP_Sign_Find_Admin::typed_far( 'far', 300, true ) ) );
	}

	public function test_a_size_limit_is_never_kept_bigger_than_it_was_typed(): void {
		foreach ( array( 4.0, 2.0, 0.0, 3.5, 32.0 ) as $stored ) {
			foreach ( array( true, false ) as $metric ) {
				$this->assertSame( $stored, ZRP_Sign_Find_Admin::typed_area( (string) ZRP_Sign_Find_Admin::shown_area( $stored, $metric ), $stored, $metric ), 'left as shown' );
			}
		}
		$this->assertSame( 0.37, ZRP_Sign_Find_Admin::shown_area( 4.0, true ) );
		foreach ( array( '0.4' => 4.3, '0.38' => 4.0, '1' => 10.7 ) as $m2 => $sq_ft ) {
			$kept = ZRP_Sign_Find_Admin::typed_area( (string) $m2, 0.0, true );
			$this->assertSame( $sq_ft, $kept );
			$this->assertLessThanOrEqual( (float) $m2, $kept * 0.09290304 );
		}
		$this->assertSame( array( 4.5, 2.9, 4.0 ), array( ZRP_Sign_Find_Admin::typed_area( '4.5', 4.0, false ), ZRP_Sign_Find_Admin::typed_area( '2.99', 4.0, false ), ZRP_Sign_Find_Admin::typed_area( '', 4.0, false ) ) );
	}

	public function test_a_correction_takes_what_was_typed_and_leaves_the_rest(): void {
		$e    = array( 'person' => null, 'ai' => array( 'corner' => array( 'sq_ft' => 4.0 ), 'home' => array( 'sq_ft' => 6.0 ) ) );
		$form = function ( array $f ) { return function ( $k ) use ( $f ) { return (string) ( $f[ $k ] ?? '' ); }; };
		$c    = ZRP_Sign_Find_Admin::correction( $form( array( 'area_unit' => 'm2', 'corner' => 'Not_Allowed', 'permit' => '1', 'corner_days' => '14', 'corner_area' => '0.37', 'home' => 'allowed', 'home_area' => '0.3', 'section' => 'Section 1.2', 'url' => 'https://www.exampleton.gov/code', 'note' => 'Asked.' ) ), $e );
		$this->assertSame( array( 'corner' => 'not_allowed', 'permit' => 1, 'corner_days' => '14', 'corner_sq_ft' => 4.0, 'home' => 'allowed', 'home_days' => '', 'home_sq_ft' => 3.2, 'section' => 'Section 1.2', 'url' => 'https://www.exampleton.gov/code', 'note' => 'Asked.' ), $c );
		$c = ZRP_Sign_Find_Admin::correction( $form( array() ), array( 'person' => null, 'ai' => null ) );
		$this->assertSame( array( '', 0, 0.0 ), array( $c['corner'], $c['permit'], $c['corner_sq_ft'] ) );
	}

	/** One entry of this app's in a pack, previewed, applied and taken back as the platform does. */
	private function apply( $value ): array {
		ZDZ_Test_Rpl::filter( 'zrp_pack_entries', array( 'ZRP_Sign_Find_Admin', 'pack_entries' ) );
		$c = null;
		foreach ( ZRP_Pack::register( array() ) as $x ) {
			$c = array( 'marketing.yard_signs' ) === ( $x['paths']['rules'] ?? null ) ? $x : $c;
		}
		$this->assertNotNull( $c, 'rules.yml marketing.yard_signs is read' );
		$files = array( 'rules' => array( 'marketing' => array( 'yard_signs' => $value ) ) );
		$rows  = call_user_func( $c['preview'], $files );
		$kept  = call_user_func( $c['snapshot'], $files );
		call_user_func( $c['apply'], $files );
		return array( 'refused' => array_column( array_filter( $rows, function ( $r ) { return 'refused' === ( $r['kind'] ?? '' ); } ), 'path' ), 'undo' => function () use ( $c, $kept ) { call_user_func( $c['restore'], $kept ); } );
	}

	public function test_a_pack_brings_the_spacing_and_nothing_else(): void {
		$before = $GLOBALS['zdz_test_options']['zrp_settings'];
		$r = $this->apply( array( 'apart_m' => 450 ) );
		$this->assertSame( array( array(), 450 ), array( $r['refused'], ZRP_Sign_Find::spread() ) );
		$r['undo']();
		$this->assertSame( $before, $GLOBALS['zdz_test_options']['zrp_settings'], 'taken back exactly' );
		$this->assertSame( array( 'marketing.yard_signs.apart_m' ), $this->apply( array( 'apart_m' => 50 ) )['refused'] );
		$this->assertSame( array( 'marketing.yard_signs.apart_m' ), $this->apply( array( 'apart_m' => 'far' ) )['refused'] );
		$this->assertSame( array( 'marketing.yard_signs.read_rules' ), $this->apply( array( 'read_rules' => true ) )['refused'] );
		$this->assertSame( array( 'marketing.yard_signs' ), $this->apply( 300 )['refused'] );
		$this->assertSame( $before, $GLOBALS['zdz_test_options']['zrp_settings'], 'what is refused changes nothing' );
	}
}
