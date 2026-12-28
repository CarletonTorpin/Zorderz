<?php
/**
 * Lists of the billing system: it passes over a parameter it does not know and gives the whole list, which looks like an
 * answer. So a list is asked for only with parameters it has, and one document is read by its own address.
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-freshbooks.php';

final class BillingQuestionsTest extends TestCase {

	public function test_what_a_list_may_be_asked_by(): void {
		foreach ( array(
			array(),
			array( 'page' => 2, 'per_page' => 100, 'sort' => 'client_id_asc' ),
			array( 'search[customerid]' => 7, 'search[date_min]' => '2026-01-01', 'include[]' => 'lines' ),
			array( 'include[]' => array( 'lines' ), 'include[0]' => 'invoices' ),
			array( 'search' => array( 'email' => 'alex@example.com' ), 'include' => array( 'lines' ) ),
		) as $ok ) {
			$this->assertTrue( ZDZ_Core_FreshBooks::may_ask( $ok ), json_encode( $ok ) );
		}
		foreach ( array( array( 'estimateid' => 7 ), array( 'search' => 'Alex Example' ), array( 'customerid' => 7, 'page' => 1 ), array( 'search[Name]' => 'x' ), array( 0 => 'x' ) ) as $no ) {
			$this->assertFalse( ZDZ_Core_FreshBooks::may_ask( $no ), json_encode( $no ) );
		}
	}

	/** Every place in Zorderz that asks for such a list, read in the code. */
	public function test_nobody_asks_by_something_that_is_passed_over(): void {
		$root  = dirname( __DIR__, 2 );
		$found = 0;
		foreach ( array( '/zorderz/inc', '/zorderz-apps/apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( 'php' !== $f->getExtension() || ! preg_match_all( '/->(?:get_invoices|get_clients|get_estimates|invoices_answer)\(\s*(?:array\(|\[)\s*(.{0,400})/s', (string) file_get_contents( $f->getPathname() ), $m ) ) {
					continue;
				}
				foreach ( $m[1] as $args ) {
					++$found;
					preg_match_all( "/'([^']+)'\s*=>/", (string) strstr( $args . ';', ';', true ), $k );
					foreach ( $k[1] as $key ) {
						$this->assertTrue( ZDZ_Core_FreshBooks::may_ask( array( $key => 'x' ) ), $f->getFilename() . ": $key" );
					}
				}
			}
		}
		$this->assertGreaterThan( 2, $found );
	}
}
