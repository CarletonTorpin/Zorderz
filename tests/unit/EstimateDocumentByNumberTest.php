<?php
/**
 * Estimates asks the billing system for a document by the whole number a person typed. It was asked by the number's digits
 * alone: "INV-1042" opened document 1042, which can be another customer's, and "2026/0014" was never found.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-followup-stubs.php';

final class EstimateDocumentByNumberTest extends TestCase {

	/** @var string[] what the billing system was asked */
	private $asked = array();

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		zdz_test_estfu_flush();
		$this->asked               = array();
		ZEST_Billing_Doc::$account = 'acct1';
		// It answers with whatever is near, as a search does.
		ZEST_Billing_Doc::$transport = function ( $method, $path ) {
			$this->asked[] = rawurldecode( (string) substr( $path, (int) strpos( $path, 'number]=' ) + 8 ) );
			$docs          = array();
			foreach ( array( 1 => '0001042', 2 => 'INV-1042', 3 => '2026/0014', 4 => '20260014' ) as $id => $n ) {
				$docs[] = array( 'id' => $id, 'estimate_number' => $n, 'invoice_number' => $n, 'vis_state' => 0 );
			}
			return array( 'response' => array( 'result' => array( 'estimates' => $docs, 'invoices' => $docs ) ) );
		};
	}

	protected function tearDown(): void {
		zdz_test_estfu_teardown();
	}

	public function test_the_document_with_exactly_that_number(): void {
		foreach ( array( '1042' => 1, '#0001042' => 1, 'inv-1042' => 2, '2026/0014' => 3, '20260014' => 4, '2026-0014' => 0, '104' => 0 ) as $typed => $id ) {
			foreach ( array( 'estimate', 'invoice' ) as $kind ) {
				$this->assertSame( $id, (int) ( ZEST_Billing_Doc::find_by_number( $kind, (string) $typed )['id'] ?? 0 ), "$kind $typed" );
				$this->assertSame( $id, (int) ( ZEST_Billing_Doc::fetch_there( $kind, '', (string) $typed )['doc']['id'] ?? 0 ), "$kind $typed, fetched" );
			}
		}
		$this->assertSame( array( '1042', 'inv-1042', '2026/0014', '20260014', '2026-0014', '104' ), array_values( array_unique( $this->asked ) ) );
	}

	public function test_what_is_no_number_is_not_asked(): void {
		foreach ( array( '', '#', '0', 'the blue one', "1' OR '1" ) as $typed ) {
			$this->assertNull( ZEST_Billing_Doc::find_by_number( 'estimate', $typed ), $typed );
		}
		$this->assertSame( array(), $this->asked );
	}
}
