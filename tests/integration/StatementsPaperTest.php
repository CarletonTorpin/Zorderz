<?php
/**
 * The statements behind a business's paper: the number an invoice gets, taken once whoever else presses at the same moment,
 * an estimate that becomes an invoice with its customer's tax number, and the columns both have.
 *
 * @package Zorderz\Tests
 */

final class StatementsPaperTest extends ZDZ_Database_Case {

	private function invoice( string $number, array $more = array() ): int {
		return $this->put( 'zest_invoices', $more + array( 'invoice_number' => $number, 'items_json' => '[]', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'items_json' => '[{"description":"Widget","quantity":2,"unit_price":10}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	private static function row( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'zest_invoices' ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	private static function claims(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_zest\\_invno\\_%'" );
	}

	public function test_plain_numbers_go_on_as_they_were(): void {
		$this->assertSame( '1001', ZEST_Invoice_Numbers::take() );
		$this->assertSame( '1002', (string) get_option( ZEST_Invoice_Numbers::NEXT ) );
		$this->invoice( '1010' );
		$this->assertSame( '1011', ZEST_Doc_Renderer::next_invoice_number() );
		$this->invoice( '1020-A' );
		$this->assertSame( '1021', ZEST_Doc_Renderer::next_invoice_number(), 'a number brought in with letters after it counts, as it always did' );
	}

	public function test_a_number_somebody_is_taking_is_passed_over(): void {
		global $wpdb;
		update_option( ZEST_Invoice_Numbers::OPTION, array( 'template' => 'A-{NNN}', 'start' => 7 ) );
		$first = ZEST_Invoice_Numbers::take();
		$this->assertSame( array( 'A-007', 'A-008' ), array( $first, ZEST_Invoice_Numbers::take() ), 'neither has an invoice yet, and they are two' );
		$this->assertSame( 2, self::claims() );
		ZEST_Invoice_Numbers::done( $first, false );
		$this->assertSame( 'A-007', ZEST_Invoice_Numbers::take(), 'nothing came of the first: its number is free again, and no gap is left' );
		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = '5' WHERE option_name LIKE '\\_zest\\_invno\\_%'" );
		$this->assertSame( 'A-007', ZEST_Invoice_Numbers::take(), 'a request that died holds a number for an hour, not for ever' );
		$this->assertSame( 1, self::claims() );
	}

	public function test_a_template_counts_its_own_series(): void {
		$y = current_time( 'Y' );
		$this->invoice( '1001' );
		$this->invoice( ( $y - 1 ) . '-0040' );
		$this->invoice( $y . '-0011' );
		$this->invoice( $y . '-0011-B' );
		update_option( ZEST_Invoice_Numbers::OPTION, array( 'template' => '{YYYY}-{NNNN}', 'start' => 1 ) );
		$this->assertSame( $y . '-0012', ZEST_Invoice_Numbers::would_be() );
		$this->assertSame( 0, self::claims(), 'asked for the settings page: nothing is taken' );
		$id = ZEST_Doc_Renderer::convert_estimate_to_invoice( $this->estimate( array( 'customer_name' => 'Alex Rivera', 'customer_tax_no' => 'X 1' ) ) );
		$r  = self::row( $id );
		$this->assertSame( array( $y . '-0012', 'X 1', '20.00' ), array( $r['invoice_number'], $r['customer_tax_no'], number_format( (float) $r['total_amount'], 2, '.', '' ) ) );
		$this->assertSame( 0, self::claims(), 'the invoice holds it now' );
		$this->assertSame( array( $y . '-{NNNN}' => 12 ), get_option( ZEST_Invoice_Numbers::SERIES ) );
		$GLOBALS['wpdb']->delete( self::t( 'zest_invoices' ), array( 'id' => $id ) );
		$this->assertSame( $y . '-0013', ZEST_Invoice_Numbers::would_be(), 'a number that was out is not handed out again' );
		update_option( ZEST_Invoice_Numbers::OPTION, array( 'template' => '{YYYY}-{NNNN}', 'start' => 500 ) );
		$this->assertSame( $y . '-0500', ZEST_Invoice_Numbers::would_be() );
		delete_option( ZEST_Invoice_Numbers::OPTION );
		$this->assertSame( '1002', ZEST_Invoice_Numbers::would_be(), 'back to plain numbers: the year\'s are no plain number' );
	}

	public function test_a_customers_number_is_noted_on_a_document(): void {
		$e = $this->estimate();
		$this->assertTrue( ZEST_Doc_Renderer::set_customer_tax_no( 'estimate', $e, ' DE  111 ' ) );
		$this->assertTrue( ZEST_Doc_Renderer::set_customer_tax_no( 'estimate', $e, 'DE 111' ), 'the same again: MySQL changes no row, and it is kept all the same' );
		$i = ZEST_Doc_Renderer::convert_estimate_to_invoice( $e );
		$this->assertSame( 'DE 111', self::row( $i )['customer_tax_no'] );
		$this->assertTrue( ZEST_Doc_Renderer::set_customer_tax_no( 'invoice', $i, '' ) );
		$this->assertSame( '', self::row( $i )['customer_tax_no'] );
		$this->assertFalse( ZEST_Doc_Renderer::set_customer_tax_no( 'invoice', 999999, 'X' ) );
		$this->assertFalse( ZEST_Doc_Renderer::set_customer_tax_no( 'estimate', $this->estimate( array( 'pv_test' => 5 ) ), 'X' ), 'never a test estimate' );
	}

	public function test_an_invoice_is_due_when_the_business_says(): void {
		$due = static function ( int $id ): int { $r = self::row( $id ); return (int) round( ( strtotime( $r['due_date'] ) - strtotime( $r['doc_date'] ) ) / 86400 ); };
		$this->assertSame( 30, $due( ZEST_Doc_Renderer::convert_estimate_to_invoice( $this->estimate() ) ) );
		update_option( ZEST_Doc_Renderer::DUE_DAYS_OPT, '0' );
		$this->assertSame( 0, $due( ZEST_Doc_Renderer::convert_estimate_to_invoice( $this->estimate() ) ) );
		update_option( ZEST_Doc_Renderer::DUE_DAYS_OPT, '14' );
		$this->assertSame( 14, $due( ZEST_Doc_Renderer::convert_estimate_to_invoice( $this->estimate() ) ) );
	}
}
