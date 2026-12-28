<?php
/**
 * An item that is another item when the rest of the invoice says so (ZCC_Job_Rules): the count, the pay per piece, and the
 * cost follow the item the line became. tests/unit/support/sold-rule.json, `jobs`, holds the counting itself.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';

final class CommissionJobRulesTest extends TestCase {

	private $billing;

	protected function setUp(): void {
		$this->billing = ZCC_Test_World::set_up();
		ZCC_Test_World::pay_as_worked_out();   // the arithmetic is asked here, not what waits (CommissionHeldTest)
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	private function rule( string $item, array $rows ): void {
		$GLOBALS['zcc_test_catalog'][ $item ]['attributes']['on_job'] = $rows;
		ZCC_Classifier::flush();
	}

	private function sale( array $lines ): void {
		$this->billing->put( ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'date_paid' => '2026-01-10', 'lines' => $lines ) ) );
		ZCC_FreshBooks::flush_memo();
	}

	/** Widget A costs 100 and pays 15 a piece; Widget B costs 40 here and pays 5. Alex earns 10% of what is left. */
	public function test_cost_pay_and_count_follow_the_item_a_line_became(): void {
		$GLOBALS['zdz_test_options']['zcc_cost_book']['widget-b'] = array( 'cost_type' => 'per_unit', 'cost' => 40 );
		$lines = array( array( 'Widget A (AL)', '', 2, 1000 ), array( 'Beside the pond', '', 1, 0 ) );
		$this->sale( $lines );
		$pay = static function (): float { return (float) ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, '2026-01-01', '2026-01-31', null )['paycheck']['total_pay']; };
		// 1000 less 2 x 100 is 800, a tenth is 80; 2 x 15 is 30.
		$this->assertSame( array( 80.0, 30.0 ), array( ZCC_Test_World::commission( ZCC_Test_World::ALEX, '2026-01-01', '2026-01-31' )['summary']['total_commission'], $pay() ) );

		$this->rule( 'widget-a', array( array( 'says' => array( 'pond' ), 'is' => 'widget-b' ) ) );
		ZCC_Ledger::memory( true );
		// 1000 less 2 x 40 is 920, a tenth is 92; 2 x 5 is 10.
		$calc = ZCC_Test_World::commission( ZCC_Test_World::ALEX, '2026-01-01', '2026-01-31' );
		$this->assertSame( array( 92.0, 10.0 ), array( $calc['summary']['total_commission'], $pay() ) );
		$this->assertSame( array( 'widget-b', 2 ), array( $calc['invoices'][0]['lines'][0]['item_id'], $calc['invoices'][0]['lines'][0]['quantity'] ) );
	}

	/** A month that was locked as Widget A stays at what was paid, whatever the rule says since. */
	public function test_a_locked_month_does_not_move(): void {
		$this->sale( array( array( 'Widget A (AL)', '', 2, 1000 ), array( 'Beside the pond', '', 1, 0 ) ) );
		ZCC_Test_World::commission( ZCC_Test_World::ALEX, '2026-01-01', '2026-01-31' );
		ZCC_Ledger::finalize_invoices( ZCC_Test_World::ALEX, array( 1 ), ZCC_Test_World::ADMIN );
		$this->rule( 'widget-a', array( array( 'says' => array( 'pond' ), 'is' => 'gadget' ) ) );
		$calc = ZCC_Test_World::commission( ZCC_Test_World::ALEX, '2026-01-01', '2026-01-31' );
		$this->assertSame( array( 80.0, 'finalized', 'widget-a' ), array( $calc['summary']['total_commission'], $calc['invoices'][0]['ledger_status'], $calc['invoices'][0]['lines'][0]['item_id'] ) );
	}

	public function test_an_item_marked_not_commissionable_is_that_too_for_the_line_that_became_it(): void {
		$GLOBALS['zcc_test_catalog']['gadget']['attributes']['non_commissionable'] = true;
		$this->rule( 'widget-a', array( array( 'says' => 'pond, lake', 'is' => 'gadget' ) ) );
		$this->sale( array( array( 'Widget A (AL)', 'for the lake', 1, 1000 ) ) );
		$this->assertSame( 0.0, ZCC_Test_World::commission( ZCC_Test_World::ALEX, '2026-01-01', '2026-01-31' )['summary']['total_commission'] );
	}

	public function test_a_place_of_the_business_says_nothing_about_the_job(): void {
		$this->rule( 'widget-a', array( array( 'says' => array( 'lake' ), 'is' => 'widget-b' ) ) );
		$lines = array( array( 'description' => 'Widget A for Sampletown Lake', 'desc_head' => 'Widget A', 'desc_sub' => 'for Sampletown Lake', 'qty' => 1, 'amount' => 500.0 ) );
		$this->assertSame( array( 'widget-b' => 1 ), ZCC_Classifier::invoice_units( $lines )['units'] );
		$GLOBALS['zdz_test_options']['zcc_places'] = array( 'Sampletown Lake' );
		ZCC_Places::flush();
		$this->assertSame( array( 'widget-a' => 1 ), ZCC_Classifier::invoice_units( $lines )['units'] );
	}

	public function test_what_is_kept_of_a_row(): void {
		$this->assertSame( array( array( 'says' => array( 'pond', 'big lake' ), 'is' => 'widget-b' ) ), ZCC_Job_Rules::clean( array(
			array( 'says' => ' Pond , pond,, <b>Big   Lake</b>', 'is' => 'Widget B' ),
			array( 'says' => '', 'is' => 'widget-b' ),
			array( 'says' => 'pond', 'is' => '' ),
			'nonsense',
		) ) );
		$this->assertSame( array(), ZCC_Job_Rules::clean( 'pond' ) );
		foreach ( array( 'Two ponds here' => true, 'POND' => true, 'pondering' => false, 'by the big-lakes' => false ) as $text => $said ) {
			$this->assertSame( $said, ZCC_Job_Rules::says( $text, array( 'pond' ) ), $text );
		}
		$this->assertTrue( ZCC_Job_Rules::says( 'by the big-lakes', array( 'big lake' ) ) );
	}
}
