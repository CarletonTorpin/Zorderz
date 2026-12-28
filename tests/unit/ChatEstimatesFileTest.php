<?php
/**
 * The estimates of a span as a file (ZANA_Estimates_File): which spans it takes, what it is called while the copy lacks
 * years, and what the page says of how far the copy reaches. The rows themselves are held beside the chat's own figures on
 * real tables (StatementsFiguresTest).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-estimates-file.php';

final class ChatEstimatesFileTest extends TestCase {

	public function test_only_two_days_of_the_calendar_in_order_are_a_span(): void {
		$c = 'ZANA_Estimates_File';
		$this->assertSame( array( '2026-02-28', '', '', '', '', '' ), array( $c::day( ' 2026-02-28 ' ), $c::day( '2026-02-30' ), $c::day( '28/02/2026' ), $c::day( array( '2026-02-28' ) ), $c::day( "2026-02-28' OR 1" ), $c::day( '0000-01-01' ) ) );
		$this->assertSame( '', $c::why_not( '2017-01-01', '2026-12-31' ), 'ten years are one file' );
		$this->assertSame( '', $c::why_not( '2026-01-01', '2026-01-01' ) );
		$this->assertStringContainsString( 'after', $c::why_not( '2026-01-02', '2026-01-01' ) );
		$this->assertNotSame( '', $c::why_not( '', '2026-01-01' ) );
	}

	public function test_a_file_from_a_copy_that_lacks_years_says_so(): void {
		$c = 'ZANA_Estimates_File';
		$this->assertSame( 'estimates-2026-01-01-to-2026-03-31.csv', $c::file_name( '2026-01-01', '2026-03-31', $c::partial( array( 'complete' => true ) ) ) );
		$this->assertSame( 'estimates-2026-01-01-to-2026-03-31-partial.csv', $c::file_name( '2026-01-01', '2026-03-31', $c::partial( array() ) ) );
		$now  = strtotime( '2026-06-15 15:00:00 UTC' );
		$cov  = array( 'estimates' => array( 'rows' => 1200, 'complete' => true, 'loaded_from' => 2019, 'caught_up_at' => '2026-06-15 14:30:00' ) );
		$said = $c::reach_words( $cov, $now );
		$this->assertStringContainsString( '1,200', $said );
		$this->assertStringContainsString( '2019', $said );
		$this->assertStringContainsString( 'complete up to', $said );
		$this->assertStringContainsString( 'still being filled in', $said, 'the copy does not hold the days of every year yet' );
		$whole = $cov;
		$whole['estimates']['stages'] = $whole['invoices']['stages'] = true;
		$this->assertStringNotContainsString( 'still being filled in', $c::reach_words( $whole, $now ) );
		$cov['estimates']['complete'] = false;
		$this->assertStringContainsString( 'partial', $c::reach_words( $cov, $now ) );
		$this->assertStringContainsString( 'no copy', $c::reach_words( array(), $now ) );
	}

	public function test_a_row_has_a_cell_for_every_column(): void {
		$this->assertCount( count( ZANA_Estimates_File::COLUMNS ), ZANA_Estimates_File::cells( array(), 'USD' ) );
		$row = array_combine( ZANA_Estimates_File::COLUMNS, ZANA_Estimates_File::cells( array( 'estimate_id' => '7', 'amount' => '1234.5', 'vis_state' => '2', 'accepted' => '1', 'est_date' => '2026-03-01 00:00:00' ), 'USD' ) );
		$this->assertSame( array( 7, '1234.50', 1, 1, 0, '2026-03-01', 'USD' ), array( $row['estimate_id'], $row['amount'], $row['archived'], $row['accepted'], $row['invoiced'], $row['estimate_date'], $row['currency'] ) );
		$this->assertSame( array( '', 0, '', '', '' ), array( $row['accepted_date'], $row['invoices'], $row['first_invoice_number'], $row['first_invoice_date'], $row['first_invoice_paid_date'] ), 'what is not known is empty' );
	}
}
