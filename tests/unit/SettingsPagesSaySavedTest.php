<?php
/**
 * A settings page tells the person that it saved, or why something was not kept.
 *
 * WordPress prints those words by itself on a page under its own Settings menu, and on no other. So a page elsewhere
 * that saves through options.php prints every message (settings_errors() with no group: "Settings saved." is in a group
 * of its own), and a page under Settings prints none, or each would stand there twice.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class SettingsPagesSaySavedTest extends TestCase {

	/** Each PHP file of the theme and the apps, without its tests. @return array<string,string> path => code */
	private static function files(): array {
		$root = dirname( __DIR__, 2 );
		$out  = array();
		foreach ( array( $root . '/zorderz/inc', $root . '/zorderz-apps/apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				$p = str_replace( $root . '/', '', (string) $f );
				if ( 'php' === $f->getExtension() && false === strpos( $p, '/tests/' ) && false === strpos( $p, '/vendor/' ) ) {
					$out[ $p ] = (string) file_get_contents( (string) $f );
				}
			}
		}
		return $out;
	}

	public function test_every_page_outside_the_settings_menu_prints_its_messages(): void {
		$seen = 0;
		foreach ( self::files() as $path => $code ) {
			if ( ! preg_match( '/action="options\.php"/', $code ) || false !== strpos( $code, 'add_options_page(' ) ) {
				continue;
			}
			++$seen;
			$this->assertSame( 1, preg_match( '/\bsettings_errors\(\s*\);/', $code ), $path . ' saves through options.php and says nothing about it' );
		}
		$this->assertGreaterThan( 7, $seen );
	}

	public function test_no_page_under_the_settings_menu_prints_them_a_second_time(): void {
		foreach ( self::files() as $path => $code ) {
			if ( false !== strpos( $code, 'add_options_page(' ) && false === strpos( $code, 'add_submenu_page(' ) && false === strpos( $code, 'add_menu_page(' ) ) {
				$this->assertDoesNotMatchRegularExpression( '/(?<!get_)(?<!function )\bsettings_errors\(/', $code, $path . ' is under Settings, where WordPress prints them' );
			}
		}
	}

	public function test_every_menu_icon_is_one_wordpress_has(): void {
		// The names of WordPress's icon font that the menus use; a name it does not have leaves an empty place.
		$has = array( 'archive', 'book-alt', 'chart-bar', 'format-chat', 'groups', 'image-crop', 'media-document', 'money-alt', 'shield-alt', 'smartphone', 'yes-alt' );
		foreach ( self::files() as $path => $code ) {
			preg_match_all( '/[\'"]dashicons-([a-z0-9-]+)[\'"]/', $code, $m );
			foreach ( $m[1] as $icon ) {
				$this->assertContains( $icon, $has, $path );
			}
		}
	}
}
