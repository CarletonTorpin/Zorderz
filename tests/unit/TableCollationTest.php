<?php
/**
 * A new table gets the collation of the tables that are there (table-collation.php); tests/integration/UpdateTest.php sees it on
 * a server. Here: the theme and the apps hold the same file, and no statement brings the connection's collation in.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class TableCollationTest extends TestCase {

	public function test_the_theme_and_the_apps_hold_the_same_files(): void {
		$root = dirname( __DIR__, 2 );
		$this->assertFileEquals( $root . '/zorderz-apps/table-collation.php', $root . '/zorderz/inc/table-collation.php' );
		$this->assertFileEquals( $root . '/zorderz-apps/class-zdz-doc-number.php', $root . '/zorderz/inc/class-zdz-doc-number.php' );
	}

	public function test_no_statement_casts_a_number_to_text(): void {
		$bad = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $dir ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/' . $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( 'php' !== $f->getExtension() || preg_match( '#/(?:tests|vendor|bundled)/#', (string) $f ) ) {
					continue;
				}
				foreach ( file( (string) $f ) as $i => $line ) {
					if ( preg_match( '/\bAS\s+CHAR\b|\bCONCAT\(\s*[`\w.{}$\[\]]+\s*\)/', $line ) && ! preg_match( '/^\s*\*/', $line ) ) {
						$bad[] = $f . ':' . ( $i + 1 );
					}
				}
			}
		}
		$this->assertSame( array(), $bad, 'CAST( … AS CHAR ) is refused beside a table of another collation: write CONCAT( …, "" )' );
	}
}
