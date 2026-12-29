<?php
/**
 * Every export for a spreadsheet writes its cells through ZDZ_Csv, so a typed name or note never runs as a formula.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class CsvGuardTest extends TestCase {

	public function test_a_cell_a_spreadsheet_would_run_becomes_text(): void {
		foreach ( array( '=1+1', '=HYPERLINK("https://example.com","Lamp")', '@SUM(A1)', '+cmd|x', '-2+3', '-$5.00', '- two lamps', '+1 555 0100', "\t=1", "\r=1", "\n=1", '  =1+1', "\u{00A0}=1+1", "\u{FF1D}1+1", "\u{FF20}SUM(A1)", "=\xff", "\x00=1+1", "\x01 @SUM(A1)", "\x00=\xff" ) as $typed ) {
			$this->assertSame( "'" . $typed, ZDZ_Csv::cell( $typed ), bin2hex( $typed ) );
			$this->assertSame( $typed, ZDZ_Csv::read( ZDZ_Csv::cell( $typed ) ), 'and an import reads it back: ' . bin2hex( $typed ) );
		}
	}

	public function test_one_that_was_typed_with_an_apostrophe_keeps_it(): void {
		foreach ( array( "'=1+1", "''-5 off", "' +more", "'@home", "'-5" ) as $typed ) {
			$out = ZDZ_Csv::cell( $typed );
			$this->assertSame( "'", $out[0] );
			$this->assertSame( $typed, ZDZ_Csv::read( $out ), 'back as it was typed: ' . $typed );
		}
		$this->assertSame( "'quoted' words", ZDZ_Csv::cell( "'quoted' words" ), 'and one that hides no sign is left alone' );
		$this->assertSame( "'quoted' words", ZDZ_Csv::read( "'quoted' words" ) );
	}

	public function test_words_and_numbers_stay_as_they_are(): void {
		foreach ( array( '', 'Pat Example', '12" x 24"', '-5', '+5', '-12.50', '-12,50', '-1.234,50', '1e3', '-42.50000,-75.10000', '42.5, -75.1', "it's", "'quoted", 'a=b', 'x@example.com', "Jos\u{00E9}", "\xff" ) as $v ) {
			$this->assertSame( $v, ZDZ_Csv::cell( $v ) );
			$this->assertSame( $v, ZDZ_Csv::read( $v ) );
		}
		$this->assertSame( array( '', '-7', '0.5', '1', '0', '' ), array_map( array( 'ZDZ_Csv', 'cell' ), array( null, -7, 0.5, true, false, array( 1 ) ) ) );
	}

	public function test_a_typed_quote_after_a_backslash_does_not_end_the_cell(): void {
		$sly = 'x\\",=1+1,"';
		$fh  = fopen( 'php://memory', 'w+' );
		ZDZ_Csv::put( $fh, array( 'who' => $sly, 'n' => 3, 'f' => '=1+1' ) );
		rewind( $fh );
		$this->assertSame( array( $sly, '3', "'=1+1" ), fgetcsv( $fh, 0, ',', '"', '' ) );
		fclose( $fh );
		$this->assertSame( '"x\\"",=1+1,""","3","\'=1+1"' . "\r\n", ZDZ_Csv::line( array( $sly, 3, '=1+1' ) ) );
	}

	/** An export that writes its own cells is one that forgets the guard. */
	public function test_every_export_goes_through_it(): void {
		$root  = dirname( __DIR__, 2 );
		$files = 0;
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $top ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $top, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				$p = str_replace( '\\', '/', $f->getPathname() );
				if ( 'php' !== $f->getExtension() || preg_match( '#/(tests|vendor|bundled)/#', $p ) || str_ends_with( $p, '/inc/class-zdz-csv.php' ) ) {
					continue;
				}
				$src = (string) file_get_contents( $p );
				$rel = substr( $p, strlen( $root ) + 1 );
				$this->assertDoesNotMatchRegularExpression( '/\bfputcsv\s*\(/', $src, "$rel writes its own cells: use ZDZ_Csv::put()" );
				$files += preg_match( '/ZDZ_Csv::(put|line|cell)\(/', $src );
			}
		}
		$this->assertGreaterThanOrEqual( 8, $files );
	}
}
