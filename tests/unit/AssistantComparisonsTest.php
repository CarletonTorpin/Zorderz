<?php
/**
 * What the ledger's answers say when two periods are compared, when there is nothing to average, and beside the home
 * tile (ZANA_Ledger_Answers, ZANA_Home_Figures):
 *
 *   - "this month vs last month" gives both figures of what was asked: how many were accepted or are still open, the
 *     average, the invoices paid in full, the days to pay, the sales per customer; never the number of estimates in their
 *     place, never one period alone;
 *   - an average over nothing is no figure, in no currency;
 *   - counts are grouped the way the business writes its numbers;
 *   - the home tile, the ask bar and the chat give one figure for "this month" and "this year": up to today.
 *
 * Today is 15 June 2026. Made-up lamps and shelves in Springfield; round sums.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';

final class AssistantComparisonsTest extends TestCase {

	protected function setUp(): void {
		zdz_test_ldg_reset();
		zdz_test_ldg_as( 'owner' );
		$this->business();
		$estimates = array(   // June: 100, 200, 300, and 400 accepted. May: 1,000 and 3,000, both accepted
			self::estimate( 1, '2026-06-02', 100.0 ), self::estimate( 2, '2026-06-03', 200.0 ), self::estimate( 3, '2026-06-04', 300.0 ), self::estimate( 4, '2026-06-05', 400.0, true ),
			self::estimate( 5, '2026-05-02', 1000.0, true ), self::estimate( 6, '2026-05-03', 3000.0, true ),
		);
		$invoices  = array(
			self::invoice( 1, 11, '2026-05-20', 500.0, '2026-06-01' ), self::invoice( 2, 12, '2026-05-28', 400.0, '2026-06-05' ), self::invoice( 3, 12, '2026-06-02', 600.0, '2026-06-08' ),
			self::invoice( 4, 13, '2026-05-01', 300.0, '2026-05-11' ), self::invoice( 5, 14, '2026-04-20', 700.0, '2026-05-30' ),
			self::invoice( 6, 11, '2026-06-10', 200.0 ),
			self::invoice( 7, 15, '2026-06-28', 800.0 ),   // dated later this month
			self::invoice( 8, 11, '2025-06-10', 900.0, '2025-06-20' ),
		);
		$this->rows( $estimates, $invoices );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Business_Profile::flush();
	}

	private function business( array $locale = array() ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => $locale + array( 'date_format' => 'n/j/Y', 'number_format' => '1,234.56', 'currency' => 'USD', 'currency_sign' => '$' ) );
		ZDZ_Business_Profile::flush();
	}

	private function in_euros(): void {
		$this->business( array( 'date_format' => 'j.n.Y', 'number_format' => '1.234,56', 'currency' => 'EUR', 'currency_sign' => '€' ) );
	}

	private function rows( array $estimates, array $invoices, array $payments = array() ): void {
		ZANA_Ledger_Figures::$rows = function ( $kind ) use ( $estimates, $invoices, $payments ) { return array( 'estimates' => $estimates, 'invoices' => $invoices, 'payments' => $payments )[ $kind ] ?? array(); };
	}

	private static function estimate( int $id, string $day, float $amount, bool $won = false ): array {
		return array( 'id' => $id, 'estimate_number' => (string) ( 2000 + $id ), 'customer_id' => $id, 'customer_name' => 'Example ' . $id, 'city' => 'Springfield', 'zip' => '', 'd' => $day, 'amount' => $amount, 'accepted' => (int) $won, 'invoiced' => 0,
			'status_label' => $won ? 'accepted' : 'sent', 'vis_state' => 0, 'lead_source' => '', 'rep_code' => 'AB', 'mix' => '{}', 'brands' => '{}' );
	}

	private static function invoice( int $id, int $customer, string $day, float $amount, string $paid = '', array $more = array() ): array {
		return $more + array( 'id' => $id, 'invoice_number' => (string) ( 1000 + $id ), 'customer_id' => $customer, 'customer_name' => 'Example ' . $customer, 'city' => 'Springfield', 'zip' => '10001', 'd' => $day, 'due_date' => $day, 'paid_date' => '' !== $paid ? $paid : null,
			'amount' => $amount, 'paid' => '' !== $paid ? $amount : 0.0, 'outstanding' => '' !== $paid ? 0.0 : $amount, 'vis_state' => 0, 'status' => '' !== $paid ? 4 : 2, 'lead_source' => '', 'rep_code' => 'AB', 'mix' => '{"Lamps":' . ( $amount / 2 ) . '}', 'brands' => '{}' );
	}

	/** The answer's figure line in the ask bar (what stands under the title), or null when the question goes to the chat. */
	private static function ask( string $q ): ?string {
		$f = ZANA_Ledger_Answers::detect( $q );
		if ( null === $f ) {
			return null;
		}
		$lines = explode( "\n", ZANA_Ledger_Answers::quick( $f ) );
		return implode( "\n", array_slice( $lines, 2 ) );
	}

	public function test_two_periods_give_both_figures_of_what_was_asked(): void {
		foreach ( array(
			'how many estimates were accepted this month vs last month'      => '**1** vs **2** accepted (−50%) · $400 vs $4,000 · of 4 vs 2 estimates',
			'how many estimates are still open this month vs last month'     => '**3** vs **0** still open (new) · $600 vs $0 · of 4 vs 2 estimates',
			'average estimate this month vs last month'                      => 'Average estimate **$250** vs **$2,000** (−88%) · 4 vs 2 estimates',
			'how many estimates did we send this month vs last month'        => '**4** vs **2** estimates (+100%) · $1,000 vs $4,000 · turned into invoices 0% vs 0%',
			'value of estimates this month vs last month'                    => '**$1,000** vs **$4,000** (−75%) · 4 vs 2 estimates',
			'how many invoices were paid in full this month vs last month'   => '**3** vs **1** invoices paid in full (+200%) · $1,500 vs $300',   // by 15 May: the one of 11 May
			'how many invoices were paid in full in 2025 and 2026'           => '**0** vs **5** invoices paid in full (−100%) · $0 vs $2,500',   // both to 15 June
			'how long do customers take to pay this month vs last month'     => 'Customers took **9 days** vs **10 days** on average to pay in full (median 8 days vs 10 days), over 3 vs 1 invoices.',
			'sales per customer this month vs last month'                    => 'Per customer **$400** vs **$300** (+33%) · 2 vs 1 customers',
			'average job this month vs last month'                           => 'Average job **$400** vs **$300** (+33%) · 2 vs 1 jobs',
			'how many jobs this month vs last month'                         => '**2** vs **1** jobs (+100%)',
			'what share of sales was mirror sales this month vs last month'    => null,   // no such product line here: a word nobody knows
		) as $q => $want ) {
			$this->assertSame( $want, self::ask( $q ), $q );
		}
	}

	public function test_a_share_and_the_months_of_two_periods(): void {
		ZANA_Ledger_Answers::$categories = array( 'lamps' => 'Lamps', 'lamp' => 'Lamps' );
		$this->assertSame( '**50%** vs **50%** of all sales · $400 vs $150', self::ask( 'what share of sales was lamps this month vs last month' ) );
		$this->assertNull( self::ask( 'what percentage of our sales this month' ), 'the share of what?' );
		$a = (string) self::ask( 'sales by month this year vs last year' );
		$this->assertStringContainsString( '| Month | 2026 so far | same dates a year before (Jan 1 – Jun 15, 2025) |', $a );
		$this->assertStringContainsString( "| Apr | $700 | $0 |\n| May | $1,200 | $0 |\n| Jun | $800 | $900 |", $a, 'each month beside the same month of the other year' );
		$this->assertStringContainsString( '| May | 2 ($1,000) | 0 ($0) |', (string) self::ask( 'invoices paid by month this year vs last year' ) );
		$a = (string) self::ask( 'how many estimates were accepted by month this year vs last year' );
		$this->assertStringContainsString( '**3** vs **0** accepted (new)', $a );
		$this->assertStringContainsString( "| May | 2 | 0 |\n| Jun | 1 | 0 |", $a, 'the accepted ones, not all of them' );
		$this->assertStringContainsString( "| May | 0 | 0 |\n| Jun | 3 | 0 |", (string) self::ask( 'how many estimates are open by month this year vs last year' ) );
		$this->assertStringContainsString( "| May | $4,000 | $0 |\n| Jun | $400 | $0 |", (string) self::ask( 'value of accepted estimates by month 2026 vs 2025' ) );
		$this->assertStringContainsString( "| Apr | none | none |\n| May | $2,000 | none |\n| Jun | $400 | none |", (string) self::ask( 'average accepted estimate by month 2026 vs 2025' ), 'an average over nothing is no figure' );
	}

	/** "Accepted" and "still open" stay with the word beside them: their value, their average, and not that of every estimate. */
	public function test_the_value_and_the_average_are_of_the_estimates_asked_about(): void {
		foreach ( array(
			'value of accepted estimates this month vs last month'  => '**$400** vs **$4,000** (−90%) in accepted estimates · 1 vs 2, of 4 vs 2 in all',
			'value of open estimates this month vs last month'      => '**$600** vs **$0** (new) in open estimates · 3 vs 0, of 4 vs 2 in all',
			'average accepted estimate this month vs last month'    => 'Average accepted estimate **$400** vs **$2,000** (−80%) · 1 vs 2 accepted',
			'average open estimate this month vs last month'        => 'Average open estimate **$200** vs **none** · 3 vs 0 still open',
			'average accepted estimate this month'                  => 'Average accepted estimate **$400.00** over 1 of 4 estimates',
			'average open estimate last month'                      => '**No open estimates**, so there is no average.',
			'value of accepted estimates this month'                => '**1 accepted** of 4 estimates · $400.00',
			'average estimate this month'                           => 'Average estimate **$250.00** over 4 estimates',
		) as $q => $want ) {
			$this->assertSame( $want, self::ask( $q ), $q );
		}
	}

	/** A table holds what was asked for, the most of it first. */
	public function test_a_table_holds_what_was_asked_for(): void {
		$of = static function ( int $id, string $day, float $sum, bool $won, string $rep, string $town ) { return array( 'rep_code' => $rep, 'city' => $town ) + self::estimate( $id, $day, $sum, $won ); };
		ZANA_Ledger_Access::$reps = array( 'AB' => 'Alex Example', 'CD' => 'Casey Doe' );
		ZANA_Ledger_Access::flush();
		$this->rows( array( $of( 1, '2026-06-02', 5000.0, false, 'AB', 'Springfield' ), $of( 2, '2026-06-03', 100.0, true, 'AB', 'Springfield' ), $of( 3, '2026-06-04', 200.0, true, 'CD', 'Northtown' ), $of( 4, '2026-06-05', 300.0, true, 'CD', 'Northtown' ) ), array(
			array( 'rep_code' => 'AB' ) + self::invoice( 1, 1, '2026-06-02', 100.0 ), array( 'rep_code' => 'AB' ) + self::invoice( 2, 2, '2026-06-03', 100.0 ), array( 'rep_code' => 'AB' ) + self::invoice( 3, 3, '2026-06-03', 100.0 ), array( 'rep_code' => 'CD' ) + self::invoice( 4, 4, '2026-06-04', 250.0 ),
		) );
		$t = static function ( string $q ): string { return trim( (string) strstr( (string) self::ask( $q ), '| ' ) ); };
		$this->assertSame( "| Salesperson | Estimates | Accepted |\n|---|---:|---:|\n| Casey Doe | 2 ($500) | 2 (100%) |\n| Alex Example | 2 ($5,100) | 1 (50%) |", $t( 'which rep has the most accepted estimates this month' ) );
		$this->assertSame( "| Town | Estimates | Accepted |\n|---|---:|---:|\n| Northtown | 2 ($500) | $500 |\n| Springfield | 2 ($5,100) | $100 |", $t( 'value of accepted estimates by town this month' ) );
		$this->assertSame( "| Town | Estimates | Average | Invoiced |\n|---|---:|---:|---:|\n| Springfield | 2 ($5,100) | $2,550 | 0% |\n| Northtown | 2 ($500) | $250 | 0% |", $t( 'average estimate by town this month' ) );
		$this->assertSame( "| Salesperson | Sales | Jobs | Average job |\n|---|---:|---:|---:|\n| Casey Doe | $250 (45%) | 1 | $250 |\n| Alex Example | $300 (55%) | 3 | $100 |", $t( 'average job by rep this month' ) );
		$this->assertSame( "| Salesperson | Sales | Jobs |\n|---|---:|---:|\n| Alex Example | $300 (55%) | 3 |\n| Casey Doe | $250 (45%) | 1 |", $t( 'sales by rep this month' ), 'as it was' );
		$this->assertSame( "| Town | Estimates | Invoiced |\n|---|---:|---:|\n| Springfield | 2 ($5,100) | 0% |\n| Northtown | 2 ($500) | 0% |", $t( 'estimates by town this month' ), 'as it was' );
		$this->assertNull( self::ask( 'sales per customer by month this year' ), 'no table holds each month\'s customers: the chat answers' );
	}

	/** The same Monday to Sunday a year before: 52 weeks back, whatever the dates say. */
	public function test_a_week_is_compared_with_the_same_week_of_last_year(): void {
		ZANA_Ledger_Periods::$now = gmmktime( 15, 0, 0, 6, 17, 2026 );   // a Wednesday
		$p = static function ( string $q ): ?array { $f = ZANA_Ledger_Answers::detect( $q ); return $f ? array_map( static function ( $x ) { return $x[0] . ' ' . $x[1]; }, ZANA_Ledger_Answers::periods( $f ) ) : null; };
		foreach ( array( 'sales this week vs the same week last year', 'sales this week vs last year', 'how many estimates this week compared to the same week last year' ) as $q ) {
			$this->assertSame( array( '2026-06-15 2026-06-17', '2025-06-16 2025-06-18' ), $p( $q ), $q );
		}
		$this->assertSame( array( '2026-06-08 2026-06-14', '2025-06-09 2025-06-15' ), $p( 'sales last week vs the same week last year' ) );
		$this->assertSame( array( '2026-06-01 2026-06-07', '2025-06-02 2025-06-08' ), $p( 'how much did we sell from June 1 to June 7 vs the same week last year' ) );
		$this->assertSame( array( '2026-06-15 2026-06-17', '2026-06-08 2026-06-10' ), $p( 'sales this week vs last week' ), 'as it was' );
		$this->assertSame( array( '2026-06-01 2026-06-17', '2025-06-01 2025-06-17' ), $p( 'sales this month vs last year' ), 'as it was' );
		$this->assertNull( $p( 'sales vs the same week last year' ), 'of which week?' );
		$this->assertNull( $p( 'how much did we sell from June 2 to June 7 vs the same week last year' ) );
		// 10 June 2025 is in the week of 9 June, as 10 June 2026 is in the week of the 8th; 8 June 2025, a Sunday, is in the week before
		$this->rows( array(), array( self::invoice( 8, 11, '2025-06-10', 900.0, '2025-06-20' ), self::invoice( 9, 11, '2025-06-08', 70.0 ) ) );
		$this->assertSame( '**$0** vs **$900** (−100%) · 0 vs 1 jobs', self::ask( 'sales last week vs last year' ) );
	}

	/** "June sales by year" is the June of every year, up to today. */
	public function test_a_month_by_year_is_that_month_of_every_year(): void {
		$inv = array( self::invoice( 1, 1, '2024-06-20', 500.0 ), self::invoice( 2, 1, '2024-07-01', 9.0 ), self::invoice( 3, 1, '2025-06-01', 80.0 ), self::invoice( 4, 2, '2025-06-30', 20.0 ), self::invoice( 5, 2, '2025-05-31', 9.0 ), self::invoice( 6, 3, '2026-06-14', 70.0 ), self::invoice( 7, 3, '2026-06-28', 9.0 ), self::invoice( 8, 3, '2026-04-02', 30.0 ) );
		$this->rows( array( self::estimate( 1, '2025-06-02', 40.0, true ), self::estimate( 2, '2026-06-03', 60.0 ), self::estimate( 3, '2026-05-03', 9.0 ) ), $inv );
		foreach ( array( 'sales in june by year', 'june sales by year', 'sales this month by year', 'sales in june each year' ) as $q ) {
			$this->assertSame( "**$670.00** from 4 jobs\n\n| Year | Sales | Jobs |\n|---|---:|---:|\n| 2024 | $500 | 1 |\n| 2025 | $100 | 2 |\n| 2026 so far | $70 | 1 |", self::ask( $q ), $q );
		}
		$this->assertStringStartsWith( '**Sales · June of each year**', ZANA_Ledger_Answers::quick( ZANA_Ledger_Answers::detect( 'june sales by year' ) ) );
		$this->assertStringContainsString( "| 2025 | $109 | 3 |\n| 2026 so far | $100 | 2 |", (string) self::ask( 'sales in q2 by year' ), 'a quarter too' );
		$this->assertStringContainsString( '| 2025 | $9 | 1 |', (string) self::ask( 'sales in may by year' ), 'and a month that is over has no "so far"' );
		$this->assertStringContainsString( "| 2025 | 1 ($40) | 1 (100%) |\n| 2026 so far | 1 ($60) | 0 (0%) |", (string) self::ask( 'accepted estimates in june by year' ) );
		foreach ( array( 'sales this week by year', 'sales since march by year', 'sales in june 2026 by year', 'sales in june by year vs last year', 'invoices paid in june by year', 'how much is overdue in june by year', 'sales from june 1 to june 7 by year' ) as $q ) {
			$this->assertNull( ZANA_Ledger_Answers::detect( $q ), $q );
		}
		$this->assertStringContainsString( '| 2026 | $109 | 3 |', (string) self::ask( 'sales by year' ), 'as it was' );
	}

	/** Money owed is as things stand; the invoices made on a day are that day's. */
	public function test_owed_today_and_the_invoices_of_today(): void {
		$this->rows( array(), array( self::invoice( 1, 1, '2026-06-15', 60.0 ), self::invoice( 2, 2, '2026-06-14', 5.0 ), self::invoice( 3, 3, '2026-05-01', 3.0 ) ) );
		$this->assertSame( '**$68.00 still owed** on 3 invoices, $8.00 of it overdue', self::ask( 'how much are we owed today' ) );
		$this->assertSame( self::ask( 'how much are we owed' ), self::ask( 'how much are we owed today' ) );
		$this->assertSame( '**$8.00 overdue** on 2 invoices', self::ask( 'how much is overdue today' ) );
		$this->assertSame( '**$60.00 still owed** on 1 invoice', self::ask( 'unpaid invoices from today' ) );
		$this->assertSame( '**$60.00 still owed** on 1 invoice', self::ask( 'how much is due today' ) );
		$this->assertSame( '**$5.00 still owed** on 1 invoice, $5.00 of it overdue', self::ask( 'unpaid invoices from yesterday' ) );
		$this->assertNull( self::ask( 'how much were we owed yesterday' ), 'the copy knows what is owed now' );
	}

	public function test_a_comparison_code_cannot_give_goes_to_the_chat(): void {
		foreach ( array( 'how much is overdue this month vs last month', 'how many new customers this month vs last month', 'sales by town this month vs last month', "Alex's and Casey's sales this month vs last month", 'sales vs the same week last year', 'how much did we sell in may vs the same quarter last year' ) as $q ) {
			$this->assertNull( ZANA_Ledger_Answers::detect( $q ), $q );
		}
		$this->assertSame( 'year', ZANA_Ledger_Answers::detect( 'sales in may vs the same month last year' )['compare']['kind'] );
		$this->assertSame( self::ask( 'sales this month vs last month' ), self::ask( 'sales this month compared to the same days last month' ) );
		$this->assertNull( ZANA_Ledger_Answers::detect( 'how much are we owed today' )['period'], 'owed as things stand, not on what was invoiced today' );
	}

	public function test_two_things_asked_of_one_period_get_two_lines(): void {
		$this->assertSame( "**3 estimates still open** · $600.00\n**1 accepted** of 4 estimates · $400.00", self::ask( 'how many estimates were accepted and how many are still open this month' ) );
	}

	public function test_an_average_over_nothing_is_no_figure(): void {
		foreach ( array( false, true ) as $euros ) {
			$euros ? $this->in_euros() : $this->business();
			foreach ( array(
				'average job in march 2026'           => '**No jobs**, so there is no average.',
				'average estimate in march 2026'      => '**No estimates**, so there is no average.',
				'average sales per customer in march 2026' => '**No customers**, so there is no figure for one.',
			) as $q => $want ) {
				$this->assertSame( $want, self::ask( $q ), $q );
				$whole = ZANA_Ledger_Answers::answer( ZANA_Ledger_Answers::detect( $q ) );
				$this->assertDoesNotMatchRegularExpression( '/\$|0 jobs|€0/', $whole, $q );
			}
		}
		$this->assertSame( 'Average job **€700** vs **none** · 1 vs 0 jobs', self::ask( 'average job in april 2026 vs last year' ) );
		$this->assertSame( 'Customers took **none** vs **none** on average to pay in full, over 0 vs 0 invoices.', self::ask( 'how long do customers take to pay in march 2026 vs last year' ) );
	}

	public function test_sums_and_counts_are_written_the_businesss_way(): void {
		$many = array();
		for ( $i = 1; $i <= 1234; $i++ ) {
			$many[] = self::invoice( $i, $i, '2026-05-10', 10.0 );
		}
		$this->rows( array(), $many );
		$this->assertSame( '**1,234 jobs**', self::ask( 'how many jobs last month' ) );
		$this->in_euros();
		$this->assertSame( '**1.234 jobs**', self::ask( 'how many jobs last month' ) );
		$this->assertSame( '**€12.340,00** from 1.234 jobs', self::ask( 'how much did we sell last month' ) );
		$this->assertStringContainsString( 'Sales · 1 May – 10 May 2026', ZANA_Ledger_Answers::quick( ZANA_Ledger_Answers::detect( 'how much did we sell from 1 May to 10 May' ) ), 'and the dates' );
	}

	public function test_the_home_tile_and_the_answers_give_one_figure(): void {
		$pay = array( array( 'id' => 1, 'invoice_id' => 1, 'd' => '2026-06-01', 'amount' => 500.0, 'pay_type' => 'Check', 'vis_state' => 0 ), array( 'id' => 2, 'invoice_id' => 7, 'd' => '2026-06-20', 'amount' => 80.0, 'pay_type' => 'Check', 'vis_state' => 0 ) );
		$inv = array( self::invoice( 1, 11, '2026-06-02', 1000.0, '2026-06-02' ), self::invoice( 2, 12, '2026-06-14', 500.0 ), self::invoice( 3, 13, '2026-06-28', 800.0 ), self::invoice( 4, 14, '2026-02-10', 300.0, '2026-02-10' ) );
		$this->rows( array( self::estimate( 1, '2026-06-05', 100.0 ), self::estimate( 2, '2026-06-25', 100.0 ) ), $inv, $pay );
		ZANA_Ledger_Figures::$lead_rows = function () { return array(); };
		ZANA_Home_Figures::$notes       = function () { return array( 'leads' => array(), 'notes' => array() ); };
		$ok                             = array( 'complete' => true, 'last_ok' => '2026-06-15 14:30:00', 'rows' => 4, 'caught_up_at' => '2026-06-15 14:30:00', 'loaded_from' => 2024, 'ready' => true );
		ZANA_Home_Figures::$coverage    = array_fill_keys( array( 'invoices', 'estimates', 'payments', 'leads', 'notes' ), $ok );
		$tile = ZANA_Home_Figures::from_capability( array( 'user_id' => 7 ) );
		$this->assertSame( array( 1500.0, 2, 500.0 ), array( $tile['company']['revenue_mtd']['value'], $tile['company']['revenue_mtd']['invoices'], $tile['company']['revenue_mtd']['received']['value'] ), 'the invoice of 28 June counts from that day on' );
		$this->assertSame( array( 1800.0, 3 ), array( $tile['company']['revenue_ytd']['value'], $tile['company']['revenue_ytd']['invoices'] ) );
		$this->assertSame( 1, $tile['company']['estimates'] );
		$this->assertSame( array( '2026-06-01', '2026-06-15' ), array( $tile['window']['from'], $tile['window']['to'] ) );
		$this->assertSame( '**$1,500.00** from 2 jobs', self::ask( 'how much did we sell this month' ) );
		$this->assertSame( '**$1,800.00** from 3 jobs', self::ask( 'how much did we sell this year' ) );
		$this->assertStringContainsString( 'to today', $tile['definitions']['revenue_ytd'] );
		// a month that is over is whole, and the day the last one comes round it counts
		$may = ZANA_Home_Figures::from_capability( array( 'user_id' => 7, 'month' => '2026-05' ) );
		$this->assertSame( '2026-05-31', $may['window']['to'] );
		ZANA_Ledger_Periods::$now = ZANA_Home_Figures::$now = gmmktime( 15, 0, 0, 6, 28, 2026 );
		$this->assertSame( 2300.0, ZANA_Home_Figures::from_capability( array( 'user_id' => 7 ) )['company']['revenue_mtd']['value'] );
		// a salesperson's own counts end today as well
		zdz_test_ldg_as( 'sales' );
		ZANA_Ledger_Periods::$now = ZANA_Home_Figures::$now = gmmktime( 15, 0, 0, 6, 15, 2026 );
		$mine = ZANA_Home_Figures::from_capability( array( 'user_id' => 7 ) )['mine'];
		$this->assertSame( array( 2, 3, 1 ), array( $mine['invoices_mtd'], $mine['invoices_ytd'], $mine['estimates'] ) );
	}
}
