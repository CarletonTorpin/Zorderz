<?php
/**
 * One upload, the theme, installs the apps and turns them on (ZDZ_Apps_AutoInstall). WordPress keeps the list of plugins it
 * read once in a page load; when it read it before the apps were copied in, turning them on fails with "The plugin does not
 * have a valid header". So the list is read afresh right before each try.
 */

use PHPUnit\Framework\TestCase;

final class FirstInstallTest extends TestCase {

	public function test_the_list_of_plugins_is_read_afresh_before_the_apps_are_turned_on(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-apps-autoinstall.php' );
		$this->assertSame( 2, substr_count( $src, '= activate_plugin(' ) );
		$this->assertSame( 2, preg_match_all( '/wp_clean_plugins_cache\( false \);[^\n]*\n\s*\$\w+ = activate_plugin\(/', $src ) );
	}

	/** SQLite is one of the three databases a site may run on, and its WordPress plugin has none of these. */
	public function test_no_statement_uses_what_only_a_database_server_knows(): void {
		$known = array(
			'class-zjob-geo-backfill.php', // places for photos of old estimates, once: without it they have none
		);
		$found = array();
		foreach ( array( '/zorderz', '/zorderz-apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				$path = strtr( $f->getPathname(), '\\', '/' );
				if ( 'php' !== $f->getExtension() || preg_match( '#/(?:vendor|tests|bundled)/#', $path ) || in_array( basename( $path ), $known, true ) ) {
					continue;
				}
				foreach ( token_get_all( (string) file_get_contents( $path ) ) as $t ) {
					if ( is_array( $t ) && in_array( $t[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ), true ) && preg_match( '/\b(TIMESTAMPDIFF|SUBSTRING_INDEX|FIND_IN_SET|TIME_TO_SEC|JSON_EXTRACT)\s*\(|GROUP_CONCAT\([^)]*ORDER BY/', $t[1], $m ) ) {
						$found[] = basename( $path ) . ':' . $t[2] . ' ' . $m[0];
					}
				}
			}
		}
		$this->assertSame( array(), $found );
	}
}
