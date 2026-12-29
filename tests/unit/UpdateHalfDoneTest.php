<?php
/**
 * An update is two uploads. While only one of them is in, an administrator is told which file is missing, and a signed-in
 * person's home page says that the update is not finished instead of stopping with an error (zorderz-apps/theme-match.php,
 * ZDZ_Apps_AutoInstall::version_notice()).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/theme-match.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-apps-autoinstall.php';

final class UpdateHalfDoneTest extends TestCase {

	public function test_the_apps_know_when_the_theme_is_behind(): void {
		$this->assertSame( 'too_old', zdz_apps_theme_behind( '2.1.2', '2.2.0', '2.2.0' ) );
		$this->assertSame( 'too_old', zdz_apps_theme_behind( '1.10.2', '2.0.0', '2.0.0' ) );
		$this->assertSame( 'older', zdz_apps_theme_behind( '2.2.0', '2.2.1', '2.2.0' ), 'a fix behind: said, and the home page opens' );
		$this->assertSame( 'older', zdz_apps_theme_behind( '2.2.0', '2.4.0', '2.2.0' ), 'a release behind that they run beside: the same' );
		$this->assertSame( 'too_old', zdz_apps_theme_behind( '2.2.9', '2.4.0', '2.3.0' ) );
		foreach ( array( '2.2.0', '2.2.1', '2.3.0', '' ) as $theme ) {
			$this->assertSame( '', zdz_apps_theme_behind( $theme, '2.2.0', '2.2.0' ), "theme '$theme'" );
		}
	}

	public function test_the_apps_say_which_theme_they_need(): void {
		$this->assertSame( 1, preg_match( '/^ \* Version:\s+([0-9.]+)/m', (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/zorderz-apps.php' ), $v ) );
		$this->assertTrue( version_compare( ZDZ_APPS_OLDEST_THEME, $v[1], '<=' ), 'never a theme that is not out yet' );
		$this->assertTrue( version_compare( ZDZ_APPS_OLDEST_THEME, '2.2.0', '>=' ), 'the apps use what the theme of 2.2.0 brought' );
	}

	public function test_the_theme_knows_when_the_apps_are_behind(): void {
		$this->assertTrue( ZDZ_Apps_AutoInstall::apps_behind( '2.1.2', '2.2.0' ) );
		$this->assertTrue( ZDZ_Apps_AutoInstall::apps_behind( '2.2.0', '2.2.1' ) );
		$this->assertFalse( ZDZ_Apps_AutoInstall::apps_behind( '2.2.0', '2.2.0' ) );
		$this->assertFalse( ZDZ_Apps_AutoInstall::apps_behind( '2.3.0', '2.2.0' ), 'the apps speak for themselves then' );
		$this->assertFalse( ZDZ_Apps_AutoInstall::apps_behind( '', '2.2.0' ), 'no apps: another notice' );
	}

	public function test_both_notices_are_wired(): void {
		$root = dirname( __DIR__, 2 );
		$this->assertStringContainsString( "require_once ZDZ_APPS_DIR . 'theme-match.php';", (string) file_get_contents( $root . '/zorderz-apps/zorderz-apps.php' ) );
		$this->assertStringContainsString( "array( __CLASS__, 'version_notice' )", (string) file_get_contents( $root . '/zorderz/inc/class-zdz-apps-autoinstall.php' ) );
	}
}
