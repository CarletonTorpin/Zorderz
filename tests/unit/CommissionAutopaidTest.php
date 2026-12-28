<?php
/**
 * Commission: an invoice the billing system collected by itself, from a saved card, is a paid invoice.
 *
 *   - Its text status ("autopaid" or "auto-paid") reads as "paid" at both pay gates: the one invoices pass when they are
 *     read, and the one the commission engine applies.
 *   - Commission, piece-rate pay, the unit tally and a locked month count it exactly as a paid invoice with the same
 *     dates, on the day it was paid, and show it as paid.
 *   - Nothing else becomes payable: a draft, a sent invoice and a failed collection still pay nobody, and a call that
 *     asks for part-paid invoices only does not get it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';

final class CommissionAutopaidTest extends TestCase {

	/** @var ZCC_Test_Billing */
	private $billing;

	protected function setUp(): void {
		$this->billing = ZCC_Test_World::set_up();
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	/** Two January invoices for Alex; the second carries this status and was paid on this day. */
	private function january( string $status, string $paid_on = '2026-01-20' ): void {
		$this->billing->docs = array();
		$this->billing->put(
			ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'date_paid' => '2026-01-10', 'lines' => array( array( 'Widget A (AL)', 'install', 1, 500 ) ) ) ),
			ZCC_Test_Billing::invoice( 2, '2026-01-06', array( 'date_paid' => $paid_on, 'v3_status' => $status, 'status' => 5, 'lines' => array( array( 'Widget A (AL)', 'install', 2, 700 ), array( 'Widget B', '', 3, 90 ) ) ) )
		);
		ZCC_FreshBooks::flush_memo();
	}

	public function test_the_status_words_read_as_paid(): void {
		foreach ( array( 'autopaid', 'auto-paid', ' AutoPaid ', 'paid', 'PAID' ) as $w ) {
			$this->assertSame( 'paid', ZDZ_Compensation::pay_word( $w ) );
			$this->assertTrue( ZCC_FreshBooks::is_payable_status( array( 'v3_status' => $w ), array(), array( 'paid', 'partial' ), 0.005 ), $w );
			$this->assertTrue( ZCC_Calc_Engine::is_payable_status( array( 'v3_status' => $w ) ), $w );
		}
		foreach ( array( 'draft', 'sent', 'viewed', 'overdue', 'failed', 'retry', 'auto', 'unpaid', '' ) as $w ) {
			$this->assertSame( $w, ZDZ_Compensation::pay_word( $w ), 'any other word stays itself' );
			$this->assertFalse( ZCC_FreshBooks::is_payable_status( array( 'v3_status' => $w ), array(), array( 'paid', 'partial' ), 0.005 ), $w );
			$this->assertFalse( ZCC_Calc_Engine::is_payable_status( array( 'v3_status' => $w ) ), $w );
		}
		$this->assertFalse( ZCC_FreshBooks::is_payable_status( array( 'v3_status' => 'autopaid' ), array(), array( 'partial' ), 0.005 ), 'a call for part-paid invoices only' );
	}

	public function test_it_is_paid_commission_exactly_as_a_paid_one(): void {
		$figures = array();
		foreach ( array( 'paid', 'autopaid', 'auto-paid' ) as $status ) {
			$this->january( $status );
			ZCC_Ledger::memory( true );
			$c = ZCC_Test_World::commission( ZCC_Test_World::ALEX, '2026-01-01', '2026-01-31' );
			$this->assertSame( array( 'paid', 'paid' ), array_column( $c['invoices'], 'payment_status' ), 'shown as paid' );
			$figures[ $status ] = $c['summary'];
		}
		// 10% of (500 - 100) and of (790 - 200)
		$this->assertSame( 99.0, $figures['paid']['total_commission'] );
		$this->assertSame( $figures['paid'], $figures['autopaid'] );
		$this->assertSame( $figures['paid'], $figures['auto-paid'] );
	}

	public function test_piece_pay_the_tally_and_a_locked_month_count_it(): void {
		$this->january( 'autopaid' );
		$sam = ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, '2026-01-01', '2026-01-31' );
		$this->assertSame( array( 'widget-a' => 3, 'widget-b' => 3 ), $sam['counts'] );
		$this->assertSame( 60.0, $sam['paycheck']['total_pay'] );

		$all = ZCC_Installer_Pay::count_units( 'ALL', '2026-01-01', '2026-01-31' );
		$this->assertSame( 6, $all['units_total'] );
		$this->assertSame( 2, $all['invoice_count'] );

		$lock = ZCC_Month_Lock::answer( ZCC_Test_World::ADMIN, ZCC_Test_World::ALEX, '2026-01' );
		$this->assertTrue( $lock['ok'] );
		$this->assertSame( 99.0, $lock['commission'] );
		$this->assertSame( 2, $lock['invoices'] );
	}

	public function test_it_counts_on_the_day_it_was_paid(): void {
		$this->january( 'autopaid', '2026-02-02' );
		$this->assertSame( array( 1 ), array_column( ZCC_FreshBooks::get_invoices( '2026-01-01', '2026-01-31' ), 'invoice_id' ) );
		$this->assertSame( array( 2 ), array_column( ZCC_FreshBooks::get_invoices( '2026-02-01', '2026-02-28' ), 'invoice_id' ) );
	}

	public function test_a_month_locked_before_never_changes(): void {
		$this->january( 'sent' );   // the card was not collected yet when the month was locked
		$this->assertSame( 40.0, ZCC_Month_Lock::answer( ZCC_Test_World::ADMIN, ZCC_Test_World::ALEX, '2026-01' )['commission'] );
		$this->january( 'autopaid' );
		$rec = ZCC_Ledger::get_month_lock( ZCC_Test_World::ALEX, '2026-01' );
		$this->assertSame( 40.0, (float) $rec['commission'], 'the locked figure stands' );
		$this->assertSame( 1, (int) $rec['invoices'] );
	}
}
