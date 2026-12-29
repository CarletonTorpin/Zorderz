<?php
/**
 * A Document desk document with a tax, on its way to the billing system: each line goes with its tax, the total there is the
 * total here, a payment finds it, and its row in Estimates says the same. One whose prices have the tax inside waits for a
 * person: the billing system would add the tax once more.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-tax.php';

final class DeskTaxToBillingTest extends DeskCatchupCase {

	/** 2 x 125.00 with GST 5 and QST 9.975; a visit at 10.00 with none. 250.00 + 12.50 + 24.94 (24.9375) + 10.00 = 297.44 */
	private static function lines( array $more = array() ): array {
		return array(
			$more + array( 'name' => 'Widgets', 'description' => 'blue', 'qty' => '2', 'rate_cents' => 12500, 'tax' => array( array( 'GST', 5.0 ), array( 'QST', 9.975 ) ) ),
			array( 'name' => 'Visit', 'description' => '', 'qty' => '1', 'rate_cents' => 1000, 'tax' => array() ),
		);
	}

	public function test_each_line_goes_with_its_tax(): void {
		$d = DeskLine::doc( 'DESK-E-0304-TXAA', array( 'lines' => self::lines(), 'row' => array( 'total_cents' => 29744 ) ) );
		DeskLine::run();
		$this->assertDone( $d );
		$sent = DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['lines'];
		$this->assertSame( array( 'GST', '5', 'QST', '9.975' ), array( $sent[0]['taxName1'], $sent[0]['taxAmount1'], $sent[0]['taxName2'], $sent[0]['taxAmount2'] ) );
		$this->assertArrayNotHasKey( 'taxName1', $sent[1] );
		$this->assertArrayNotHasKey( 'tax', $sent[0], 'only what the billing system knows' );
		$row = array_values( $GLOBALS['wpdb']->rows )[0];
		$this->assertSame( 37.44, round( (float) $row['tax_amount'], 2 ), 'the row Estimates keeps of it' );
		$this->assertStringContainsString( '"tax":[["GST",5],["QST",9.975]]', $row['items_json'] );
	}

	public function test_the_total_an_administrator_is_shown_before_it_goes(): void {
		$d    = DeskLine::doc( 'DESK-E-0304-TXAB', array( 'lines' => self::lines(), 'row' => array( 'total_cents' => 29744 ) ) );
		$plan = ZEST_Desk_Catchup::plan_for( DeskLineStore::$docs[ $d ], (array) DeskLineGate::unseal( DeskLineStore::$bodies[ $d ] ) );
		$this->assertSame( 29744, $plan['total_cents'] );
	}

	public function test_a_payment_finds_its_invoice_by_the_same_total(): void {
		$d = DeskLine::invoice( 'DESK-I-0304-TXAC', array( 'lines' => self::lines(), 'row' => array( 'total_cents' => 29744 ) ) );
		$p = DeskLine::pay( $d, 29744 );
		DeskLine::run();
		DeskLine::later();
		$this->assertDone( $d );
		$this->assertDone( $p );
		$this->assertSame( '297.44', DeskLineBooks::created( 'payments' )[0]['data']['payment']['amount']['amount'] );
	}

	public function test_a_tax_inside_waits_for_a_person(): void {
		$d = DeskLine::doc( 'DESK-E-0304-TXAD', array( 'lines' => self::lines( array( 'tax_in' => true ) ) ) );
		DeskLine::run();
		$this->assertChecked( $d, 'tax_inside' );
		$this->assertSame( array(), DeskLineBooks::created( 'estimates' ) );
		$b = new ZEST_Desk_Billing_FreshBooks( new DeskLineBooks() );
		$n = $b->create_document( 'estimate', array( 'client_id' => '5000', 'po' => 'X', 'date' => '2026-03-04', 'lines' => array( array( 'name' => 'Widget', 'quantity' => '1', 'unit_price' => '119.00', 'tax' => array( array( 'VAT', 19 ) ), 'tax_in' => true ) ) ) );
		$this->assertSame( array( null, 'refused' ), array( $n, $b->last_outcome() ), 'nor by any other way' );
	}

	public function test_a_document_without_a_tax_goes_as_it_always_did(): void {
		DeskLine::doc( 'DESK-E-0304-TXAE' );
		DeskLine::run();
		$sent = DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['lines'][0];
		$this->assertSame( array( 'type', 'name', 'description', 'qty', 'unit_cost' ), array_keys( $sent ) );
		$this->assertArrayNotHasKey( 'tax_amount', array_values( $GLOBALS['wpdb']->rows )[0] );
	}
}
