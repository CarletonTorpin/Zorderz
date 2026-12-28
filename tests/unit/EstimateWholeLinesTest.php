<?php
/**
 * No line of an estimate is lost on its way through this app, and none is made that says nothing (ZEST_Whole_Lines); what of
 * a line may be written back to the billing system (ZEST_Billing_Doc::writable_lines()); and that a document which comes
 * without its lines is taken for no answer, never for a document that has none.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-freshbooks.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-billing-doc.php';

final class EstimateWholeLinesTest extends TestCase {

	private static function there( string $name, string $words = '', $price = '100.00' ): array {
		return array( 'name' => $name, 'description' => $words, 'qty' => '1', 'unit_cost' => array( 'amount' => $price, 'code' => 'USD' ) );
	}

	private static function here( string $name, string $words = '', $price = 100 ): array {
		return array( 'description' => $name, 'sub_description' => $words, 'quantity' => 1, 'unit_price' => $price );
	}

	protected function tearDown(): void {
		ZEST_Billing_Doc::$transport = null;
		ZEST_Billing_Doc::$account   = null;
	}

	public function test_a_line_is_whatever_has_a_name_words_or_a_price(): void {
		foreach ( array( array( 'Lamp', '', '0.00' ), array( '', 'As agreed', '0.00' ), array( '', '', '60.00' ), array( '', '', '-5.00' ) ) as $l ) {
			$this->assertFalse( ZEST_Whole_Lines::is_blank( self::there( ...$l ) ), implode( '|', $l ) );
			$this->assertFalse( ZEST_Whole_Lines::is_blank( self::here( ...$l ) ), implode( '|', $l ) );
		}
		$this->assertTrue( ZEST_Whole_Lines::is_blank( self::there( ' ', "\n", '0.00' ) ) );
		$this->assertTrue( ZEST_Whole_Lines::is_blank( array( 'description' => array( 'x' ), 'unit_price' => array( 5 ) ) ), 'and nothing that is no word and no number' );
	}

	public function test_a_new_price_without_words_is_said_and_one_that_stood_there_is_not(): void {
		$said = ZEST_Whole_Lines::wordless( array( self::here( 'Lamp' ), self::here( ' ', '', 60 ) ) );
		$this->assertStringContainsString( '60.00', $said );
		$this->assertStringContainsString( 'Write what it is', $said );
		$this->assertStringNotContainsString( '60', ZEST_Whole_Lines::wordless( array( self::here( '', '', 60 ) ), array(), false ), 'never to somebody who sees no prices' );
		$this->assertSame( '', ZEST_Whole_Lines::wordless( array( self::here( 'Lamp' ), self::here( '', '', 60 ) ), array( self::there( '', '', '60.00' ) ) ), 'it stood like that before' );
		$this->assertNotSame( '', ZEST_Whole_Lines::wordless( array( self::here( '', '', 60 ), self::here( '', '', 60 ) ), array( self::there( '', '', '60.00' ) ) ), 'one did, not two' );
		$this->assertSame( '', ZEST_Whole_Lines::wordless( array( self::here( '', 'As agreed', 60 ), self::here( '', '', 0 ), array( 'notes' => 'as last year' ) + self::here( '', '', 60 ) ) ), 'words, no price, or a note' );
	}

	public function test_names_that_all_went_at_once_are_noticed(): void {
		$had = array( self::there( 'Lamp' ), self::there( 'Shelf' ), self::there( 'Note', '', '0.00' ) );
		$this->assertTrue( ZEST_Whole_Lines::names_gone( array( self::here( '', 'white' ), self::here( '' ), self::here( 'Note', '', 0 ) ), $had ) );
		$this->assertFalse( ZEST_Whole_Lines::names_gone( array( self::here( '' ), self::here( 'Shelf' ) ), $had ), 'one is left' );
		$this->assertFalse( ZEST_Whole_Lines::names_gone( array( self::here( '' ) ), array( self::there( '', 'As agreed' ) ) ), 'there were none' );
		$this->assertFalse( ZEST_Whole_Lines::names_gone( array(), $had ), 'and none with a price' );
	}

	public function test_words_without_a_name_go_back_where_they_stood(): void {
		$there = array( self::there( 'Lamp', 'white' ), self::there( '', 'As agreed', '50.00' ), self::there( 'As agreed' ) );
		$sent  = array( self::there( 'Lamp', 'blue' ), self::there( 'As agreed', '', '55.00' ), self::there( 'As agreed' ) );
		$got   = ZEST_Whole_Lines::in_place( $sent, $there );
		$this->assertSame( array( array( 'Lamp', 'blue' ), array( '', 'As agreed' ), array( 'As agreed', '' ) ), array_map( static function ( $l ) { return array( $l['name'], $l['description'] ); }, $got ), 'one of them, once' );
		$this->assertSame( $sent, ZEST_Whole_Lines::in_place( $sent, array( self::there( 'Lamp' ) ) ) );
	}

	public function test_a_line_that_is_written_back_has_all_there_is_of_its_taxes(): void {
		$tax  = array( 'type' => 0, 'expenseid' => '0', 'taxName1' => 'VAT', 'taxAmount1' => '20', 'taxNumber1' => 'XX-1', 'taxName2' => 'City', 'taxAmount2' => '1', 'taxNumber2' => 'XX-2', 'compounded_tax' => true );
		$line = self::there( 'Lamp', 'white' ) + $tax;
		$this->assertEquals( array( $line ), ZEST_Billing_Doc::writable_lines( array( $line + array( 'lineid' => 3, 'amount' => array( 'amount' => '100.00' ), 'updated' => 'x' ) ) ) );
	}

	public function test_a_document_without_its_lines_is_no_answer(): void {
		$doc = array( 'id' => 55, 'estimate_number' => '1001' );
		ZEST_Billing_Doc::$account   = 'EXAMPLE1';
		ZEST_Billing_Doc::$transport = static function () use ( &$doc ) { return array( 'response' => array( 'result' => array( 'estimate' => $doc ) ) ); };
		$this->assertNull( ZEST_Billing_Doc::read( 'estimate', '55' ) );
		$this->assertSame( array( 'doc' => null, 'why' => 'down' ), ZEST_Billing_Doc::fetch_there( 'estimate', '55', '', 5, true ), 'for whoever would act on it' );
		$doc['lines'] = array();
		$this->assertSame( $doc, ZEST_Billing_Doc::read( 'estimate', '55' ), 'one that has none says so' );
		$this->assertSame( array( 'doc' => $doc, 'why' => '' ), ZEST_Billing_Doc::fetch_there( 'estimate', '55', '', 5, true ) );
	}
}
