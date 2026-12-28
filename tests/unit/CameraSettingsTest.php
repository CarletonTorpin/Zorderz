<?php
/**
 * The camera's one setting, "Who sees new photos": two words, private unless the business says otherwise, from
 * Zorderz → Settings or an Identity Pack (rules.yml media.new_photo_visibility).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
defined( 'ZCAM_VISIBILITY_OPTION' ) || define( 'ZCAM_VISIBILITY_OPTION', 'zcam_new_photo_visibility' );
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/camera/includes/class-zcam-settings.php';

final class CameraSettingsTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'][ ZCAM_VISIBILITY_OPTION ] );
	}

	public function test_anything_but_team_is_private(): void {
		$this->assertSame( 'team', ZCAM_Settings::clean( 'team' ) );
		foreach ( array( 'private', 'public', 'Team', '', null, 1, array( 'team' ) ) as $v ) {
			$this->assertSame( 'private', ZCAM_Settings::clean( $v ), json_encode( $v ) );
		}
	}

	public function test_the_pack_sets_it_and_refuses_any_other_word(): void {
		$path = 'media.new_photo_visibility';
		$plan = ZCAM_Settings::plan( array( $path => 'team' ) );
		$this->assertSame( array(), $plan['refused'] );
		$this->assertSame( array( array( 'option' => ZCAM_VISIBILITY_OPTION, 'key' => null, 'value' => 'team' ) ), $plan['writes'] );

		foreach ( array( 'public', 'everyone', true, array( 'team' ) ) as $bad ) {
			$plan = ZCAM_Settings::plan( array( $path => $bad ) );
			$this->assertSame( array(), $plan['writes'], json_encode( $bad ) );
			$this->assertSame( $path, $plan['refused'][0]['path'] );
		}
		$this->assertSame( array(), ZCAM_Settings::plan( array() )['writes'], 'a pack that does not say leaves it alone' );

		$GLOBALS['zdz_test_options'][ ZCAM_VISIBILITY_OPTION ] = 'team';
		$this->assertSame( array(), ZCAM_Settings::plan( array( $path => 'team' ) )['writes'], 'already so: nothing to write' );
	}

	public function test_it_is_registered_for_the_platform_to_preview_apply_and_put_back(): void {
		$c = ZCAM_Settings::pack_consumer( array( 'another' => array() ) );
		$this->assertArrayHasKey( 'another', $c );
		$this->assertSame( array( 'rules' ), $c['camera']['files'] );
		$this->assertSame( array( 'rules' => array( 'media.new_photo_visibility' ) ), $c['camera']['paths'] );
		$rows = $c['camera']['preview']( array( 'rules' => array( 'media' => array( 'new_photo_visibility' => 'team' ) ) ) );
		$this->assertSame( 'media.new_photo_visibility', $rows[0]['path'] );
	}
}
