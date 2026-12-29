<?php
/**
 * Commission: the days a period in words means. Words that are not understood are refused with a sentence, by every door
 * that takes a period, and are never answered for this month.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-rest.php';

final class CommissionPeriodTest extends TestCase {

	const TODAY = '2026-05-20';

	/** @var ZCC_Test_Billing */
	private $b;

	protected function setUp(): void {
		$this->b = ZCC_Test_World::set_up();
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	public function words(): array {
		$rows = array();
		foreach ( array(
			array( array( '', 'this month', 'this_month', 'mtd', 'MTD', 'month to date', 'this month so far', 'This Month.', 'current month' ), '2026-05-01', '2026-05-20', 'May 2026' ),
			array( array( 'last month', 'last_month', 'the last month', 'previous month', 'for last month' ), '2026-04-01', '2026-04-30', 'April 2026' ),
			array( array( 'May 2026', 'may of 2026', '2026-05', '2026-5', 'in May 2026', 'the month of May 2026' ), '2026-05-01', '2026-05-31', 'May 2026' ),
			array( array( 'February', 'feb', 'Feb 2026', 'Feb. 2026' ), '2026-02-01', '2026-02-28', 'February 2026' ),
			array( array( 'December', 'dec 2025', '2025-12' ), '2025-12-01', '2025-12-31', 'December 2025' ),
			array( array( 'Q1', 'q1 2026', 'first quarter', '1st quarter of 2026', 'Q1 this year', '2026 Q1', 'quarter 1', 'last quarter' ), '2026-01-01', '2026-03-31', 'Q1 2026' ),
			array( array( 'Q3', 'third quarter', 'Q3 2025', 'Q3 last year' ), '2025-07-01', '2025-09-30', 'Q3 2025' ),
			array( array( 'this quarter', 'quarter to date', 'qtd' ), '2026-04-01', '2026-05-20', 'Q2 2026 so far' ),
			array( array( 'this year', 'ytd', 'YTD', 'year to date', 'year so far' ), '2026-01-01', '2026-05-20', '2026 so far' ),
			array( array( 'last year', '2025', 'the year 2025', 'in 2025' ), '2025-01-01', '2025-12-31', '2025' ),
		) as $case ) {
			foreach ( $case[0] as $said ) {
				$rows[ '"' . $said . '"' ] = array( $said, $case[1], $case[2], $case[3] );
			}
		}
		return $rows;
	}

	/** @dataProvider words */
	public function test_the_words_people_use( string $said, string $from, string $to, string $label ): void {
		$this->assertSame( array( 'date_start' => $from, 'date_end' => $to, 'label' => $label ), ZCC_Period::read( $said, self::TODAY ) );
	}

	public function test_a_quarter_in_the_first_quarter_goes_back_a_year(): void {
		$this->assertSame( array( '2025-10-01', '2025-12-31', 'Q4 2025' ), array_values( ZCC_Period::read( 'last quarter', '2026-02-10' ) ) );
		$this->assertSame( array( '2025-12-01', '2025-12-31', 'December 2025' ), array_values( ZCC_Period::read( 'last month', '2026-01-31' ) ) );
		$this->assertSame( array( '2024-02-01', '2024-02-29', 'February 2024' ), array_values( ZCC_Period::read( '2024-02', '2026-01-31' ) ) );
	}

	/** Every door: the chat and the home bar, a count, the pay sheet, and the coverage tab. */
	public function test_words_nobody_understands_are_refused_and_nothing_is_read(): void {
		ZCC_Test_World::january( $this->b );
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		foreach ( array( 'banana', 'next month', 'fiscal year', '2026-13', 'Mai 2026', 'the other week' ) as $said ) {
			$this->assertNull( ZCC_Period::read( $said, self::TODAY ), $said );
			$a = ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => 'AL', 'period' => $said ) );
			$this->assertFalse( $a['success'], $said );
			$this->assertArrayNotHasKey( 'amount', $a, $said );
			$this->assertNotSame( '', $a['error'], $said );
			$this->assertNotSame( '', ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'period' => $said ) )['error'], $said );
			foreach ( array( 'calculate', 'coverage' ) as $route ) {
				$r = ZCC_REST::$route( new WP_REST_Request( array( 'period' => $said ) ) );
				$this->assertTrue( is_wp_error( $r ), "$route $said" );
			}
			$this->assertTrue( is_wp_error( ZCC_REST::pay( new WP_REST_Request( array( 'period' => $said, 'subject' => ZCC_Test_World::SAM ) ) ) ), $said );
		}
		$this->assertSame( array(), $this->b->asked, 'not one invoice was read for a guess' );
		$this->assertStringContainsString( '"banana"', ZCC_Period::refusal( 'banana' ) );
		$this->assertSame( array(), ZCC_Ledger::get_period( ZCC_Test_World::ALEX, gmdate( 'Y-m' ) ) );
	}

	public function test_the_home_bars_words_give_that_months_money(): void {
		ZCC_Test_World::january( $this->b );
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$a = ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => 'AL', 'period' => 'January 2026' ) );
		$this->assertSame( array( true, 107.5, 'January 2026', '2026-01-01', '2026-01-31' ), array( $a['success'], $a['amount'], $a['period'], $a['date_start'], $a['date_end'] ) );
	}

	public function test_two_dates_must_be_two_days_in_order(): void {
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		foreach ( array( array( '2026-01-01', '' ), array( '2026-02-30', '2026-03-01' ), array( '2026-03-02', '2026-03-01' ), array( array( 'x' ), '2026-03-01' ) ) as $d ) {
			$this->assertTrue( is_wp_error( ZCC_REST::calculate( new WP_REST_Request( array( 'subject' => 'AL', 'date_start' => $d[0], 'date_end' => $d[1] ) ) ) ) );
		}
		$this->assertSame( array(), $this->b->asked );
	}
}
