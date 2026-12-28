<?php
/**
 * Commission: what an invoice earns, by the rules a business chooses. Every amount here was worked out by hand; the sum is
 * in the comment beside it.
 *
 *   - An item marked not commissionable earns nothing.
 *   - A plan earns on what is left after costs, or on what was billed.
 *   - A part-paid invoice earns all of its commission, its paid share, or nothing until it is paid. What is paid after a month
 *     was locked is a line in an open month, and never paid twice.
 *   - A shared sale goes by one rate, or each at their own.
 *   - A cost that goes by a size takes the size from the line, says so, and is never silently nothing.
 *   - Least amounts and tiers, typed on a screen or brought by a pack.
 *
 * Made-up people, items, rates, and amounts (tests/unit/support/commission-doubles.php).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';

final class CommissionPayRulesTest extends TestCase {

	const ALEX = ZCC_Test_World::ALEX, JORDAN = ZCC_Test_World::JORDAN;

	/** @var ZCC_Test_Billing */
	private $b;

	protected function setUp(): void {
		$this->b = ZCC_Test_World::set_up();
		$GLOBALS['zcc_test_catalog']['extra'] = array( 'id' => 'extra', 'display_name' => 'Extra', 'subtype' => 'extra', 'aliases' => array( 'extra' ), 'attributes' => array( 'non_commissionable' => true ) );
		$GLOBALS['zcc_test_catalog']['panel'] = array( 'id' => 'panel', 'display_name' => 'Panel', 'subtype' => 'panel', 'aliases' => array( 'panel' ), 'attributes' => array() );
		ZCC_Test_World::pay_as_worked_out();   // the arithmetic is asked here, not what waits (CommissionHeldTest)
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	/** A paid invoice of 10 March 2026. $lines: [ words, amount, quantity ]. */
	private function inv( int $id, string $code, array $lines, array $more = array() ): array {
		return ZCC_FreshBooks::normalize_invoice( ZCC_Test_Billing::invoice( $id, '2026-03-02', $more + array(
			'date_paid' => '2026-03-10',
			'po_number' => "($code)",
			'lines'     => array_map( static function ( $l ) { return array( $l[0], '', $l[2] ?? 1, $l[1] ); }, $lines ),
		) ) );
	}

	private function calc( array $invoices, int $who = self::ALEX, string $month = '2026-03' ): array {
		ZDZ_Compensation::flush_code_cache();
		return ZCC_Calc_Engine::calculate( ZCC_Attribution::partition( $invoices, $who )['matched'], $who, $month );
	}

	private function plan( int $who, array $meta ): void {
		$GLOBALS['zdz_test_user_meta'][ $who ] = $meta + $GLOBALS['zdz_test_user_meta'][ $who ];
	}

	private static function reasons( array $calc ): string {
		return implode( ' | ', array_column( $calc['flags'], 'reason' ) );
	}

	/* ── an item that earns nothing ──────────────────────────────────────── */

	public function test_an_item_marked_not_commissionable_earns_nothing(): void {
		$GLOBALS['zdz_test_options']['zcc_cost_book']['widget-b'] = array( 'cost_type' => 'per_unit', 'cost' => 20 );
		$c = $this->calc( array( $this->inv( 1, 'AL', array( array( 'Widget B', 100 ), array( 'Extra', 300 ) ) ) ) );
		// 100 billed less 20 of cost is 80; 10% of 80 is 8. (With the 300 it would be 38.)
		$this->assertSame( array( 100.0, 20.0, 80.0, 8.0 ), array( $c['summary']['gross_billed'], $c['summary']['total_cogs'], $c['summary']['net_commissionable'], $c['summary']['total_commission'] ) );
		$line = $c['invoices'][0]['lines'][1];
		$this->assertSame( array( 300.0, false ), array( $line['amount'], $line['commissionable'] ), 'the line is still there to read' );
		$this->assertStringContainsString( 'earns nothing', $line['how']['steps'][0] );
	}

	public function test_a_locked_row_that_counted_such_a_line_stays_as_it_was_paid(): void {
		ZCC_Ledger::upsert_entry( self::ALEX, '2026-03', array( 'invoice_id' => 1, 'invoice_number' => '1001', 'gross_billed' => 400, 'total_cogs' => 20, 'net_commissionable' => 380, 'commission_amount' => 38 ) );
		ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), 9 );
		$c = $this->calc( array( $this->inv( 1, 'AL', array( array( 'Widget B', 100 ), array( 'Extra', 300 ) ) ) ) );
		$this->assertSame( 38.0, $c['summary']['total_commission'] );
	}

	/* ── what a plan earns on ────────────────────────────────────────────── */

	public function test_a_plan_can_earn_on_what_was_billed(): void {
		$inv = $this->inv( 1, 'AL', array( array( 'Widget A', 1000, 2 ), array( 'Discount', -50 ) ) );
		$c   = $this->calc( array( $inv ) );
		// 1,000 less 50 off less two costs of 100: 750; 10%.
		$this->assertSame( array( 750.0, 75.0 ), array( $c['invoices'][0]['net_commissionable'], $c['summary']['total_commission'] ), 'after costs, unless the plan says otherwise' );
		$this->plan( self::ALEX, array( 'zdz_comp_base' => 'billed' ) );
		$c = $this->calc( array( $inv ) );
		// 1,000 less 50 off: 950; 10%. The costs are still told.
		$this->assertSame( array( 200.0, 750.0, 95.0 ), array( $c['invoices'][0]['total_cogs'], $c['invoices'][0]['net_commissionable'], $c['summary']['total_commission'] ) );
	}

	public function test_tiers_run_through_what_was_billed_when_the_plan_earns_on_that(): void {
		$this->plan( self::JORDAN, array( 'zdz_comp_base' => 'billed' ) );
		$c = $this->calc( array( $this->inv( 1, 'JO', array( array( 'Widget A', 1500, 5 ) ) ), $this->inv( 2, 'JO', array( array( 'Widget A', 1000, 5 ) ) ) ), self::JORDAN );
		// 1,500 at 5% = 75. Then 500 at 5% and 500 at 7% = 25 + 35.
		$this->assertSame( array( 75.0, 60.0 ), array_column( $c['invoices'], 'commission_amount' ) );
	}

	/* ── a part-paid invoice ─────────────────────────────────────────────── */

	private function choose( string $part_paid ): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['part_paid'] = $part_paid;
	}

	/** 1,000 billed, two costs of 100, so 800 is left and the whole commission is 80. $owed of the 1,000 is still owed. */
	private function part_paid( float $owed, string $paid_on = '' ): array {
		return $this->inv( 1, 'AL', array( array( 'Widget A', 1000, 2 ) ), $owed > 0 ? array( 'v3_status' => 'partial', 'status' => 8, 'owed' => $owed, 'date_paid' => $paid_on ) : array( 'date_paid' => $paid_on ) );
	}

	public function test_a_part_paid_invoice_earns_all_its_share_or_nothing(): void {
		$inv = $this->part_paid( 700 );
		$this->assertSame( 80.0, $this->calc( array( $inv ) )['summary']['total_commission'], 'all of it, unless the business says otherwise' );
		$this->choose( 'share' );
		$c = $this->calc( array( $inv ) );
		// 300 of 1,000 are paid: 30% of 1,000, 200, 800, and 80.
		$i = $c['invoices'][0];
		$this->assertSame( array( 300.0, 60.0, 240.0, 24.0 ), array( $i['gross_billed'], $i['total_cogs'], $i['net_commissionable'], $i['commission_amount'] ) );
		$this->assertSame( array( 1000.0, 200.0, 800.0, 80.0 ), array( $i['full']['gross_billed'], $i['full']['total_cogs'], $i['full']['net_commissionable'], $i['full']['commission_amount'] ), 'and the whole invoice beside it' );
		$this->choose( 'none' );
		$c = $this->calc( array( $inv ) );
		$this->assertSame( array( 0.0, 0 ), array( $c['summary']['total_commission'], $c['summary']['invoice_count'] ) );
		$this->assertSame( array( array( 'invoice_id' => 1, 'invoice_number' => '1001' ) ), $c['waiting'], 'it is named as waiting, never dropped without a word' );
		$this->assertSame( 80.0, $this->calc( array( $this->part_paid( 0, '2026-03-10' ) ) )['summary']['total_commission'], 'paid in full: all of it' );
	}

	public function test_the_rest_follows_in_an_open_month_and_the_parts_come_to_the_whole(): void {
		$this->choose( 'share' );
		// A third paid: 333.33 of 1,000. 33.333% of 80 is 26.67.
		$first = $this->part_paid( 666.67 );
		$this->assertSame( 26.67, $this->calc( array( $first ) )['summary']['total_commission'] );
		$this->assertSame( 1, ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), 9 ) );
		ZCC_Ledger::record_month_lock( self::ALEX, '2026-03', array( 'by' => 9, 'commission' => 26.67 ) );
		ZCC_Month_Lock::$now_month = '2026-05';

		$this->assertSame( 26.67, $this->calc( array( $first ) )['summary']['total_commission'], 'nothing new was paid: March stays, with one row' );
		$this->assertSame( array(), $this->calc( array( $first ), self::ALEX, '2026-04' )['invoices'] );

		// 800 of it is paid by April, and the billing system gives no day: 80% of 80 is 64, less the 26.67 that is locked.
		$more = $this->part_paid( 200 );
		$c    = $this->calc( array( $more ), self::ALEX, '2026-04' );
		$this->assertSame( array( 37.33, 1, 0.33333, 0.8 ), array( $c['summary']['total_commission'], $c['invoices'][0]['part_no'], $c['invoices'][0]['share_from'], $c['invoices'][0]['share_to'] ) );
		$this->assertSame( 26.67, $this->calc( array( $more ) )['summary']['total_commission'], 'the locked month never moves' );
		$again = $this->calc( array( $more ), self::ALEX, '2026-05' );
		$this->assertSame( array( 0.0, array() ), array( $again['summary']['total_commission'], $again['invoices'] ), 'and the rest is in one month only' );
		$this->assertStringContainsString( 'in April 2026', self::reasons( $again ) );

		// April is locked too; the last 200 come in May, on a day the billing system names.
		$this->calc( array( $more ), self::ALEX, '2026-04' );
		ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), 9 );
		$done = $this->part_paid( 0, '2026-05-04' );
		$c    = $this->calc( array( $done ), self::ALEX, '2026-05' );
		$this->assertSame( 16.0, $c['summary']['total_commission'] );   // 80 less 64
		ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), 9 );
		$parts = ZCC_Ledger::parts_for_invoices( self::ALEX, array( 1 ) )[1];
		$this->assertSame( array( 26.67, 37.33, 16.0 ), array_column( $parts, 'commission_amount' ) );
		$this->assertSame( 80.0, round( array_sum( array_column( $parts, 'commission_amount' ) ), 2 ), 'to the cent, whatever the shares' );
		foreach ( array( '2026-04', '2026-05', '2026-06' ) as $month ) {
			$new = array_filter( $this->calc( array( $done ), self::ALEX, $month )['invoices'], static function ( $i ) { return 'draft' === $i['ledger_status']; } );
			$this->assertSame( array(), $new, 'nothing is left to pay' );
		}
	}

	/** Shares and amounts that divide badly: whatever is paid in whatever steps, the rows add up to the commission. */
	public function test_parts_always_add_up_to_the_whole(): void {
		$this->choose( 'share' );
		mt_srand( 20260310 );
		for ( $n = 0; $n < 60; $n++ ) {
			ZCC_Ledger::memory( true );
			$GLOBALS['zdz_test_options'] = array_filter( $GLOBALS['zdz_test_options'], static function ( $k ) { return 0 !== strpos( $k, 'zcc_month_lock_' ); }, ARRAY_FILTER_USE_KEY );
			$total = mt_rand( 10100, 999999 ) / 100;
			$owed  = $total;
			$whole = round( ( $total - 100 ) * 0.10, 2 );
			$got   = 0.0;
			ZCC_Month_Lock::$now_month = '2026-12';
			for ( $m = 3; $m <= 12 && $owed > 0; $m++ ) {
				$owed  = 12 === $m || mt_rand( 0, 3 ) === 0 ? 0.0 : round( $owed * mt_rand( 5, 95 ) / 100, 2 );
				$month = sprintf( '2026-%02d', $m );
				$inv   = $this->inv( 1, 'AL', array( array( 'Widget A', $total ) ), $owed > 0 ? array( 'v3_status' => 'partial', 'status' => 8, 'owed' => $owed, 'date_paid' => '' ) : array( 'date_paid' => $month . '-15' ) );
				$got  += $this->calc( array( $inv ), self::ALEX, $month )['summary']['total_commission'];
				ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), 9 );
				ZCC_Ledger::record_month_lock( self::ALEX, $month, array( 'by' => 9 ) );
			}
			$this->assertSame( $whole, round( $got, 2 ), "$total" );
		}
	}

	public function test_tiers_run_through_the_share_that_is_paid(): void {
		$this->choose( 'share' );
		$half = $this->inv( 1, 'JO', array( array( 'Widget B', 3000 ) ), array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 1500, 'date_paid' => '' ) );
		$next = $this->inv( 2, 'JO', array( array( 'Widget B', 1000 ) ) );
		$c    = $this->calc( array( $half, $next ), self::JORDAN );
		// Half of 3,000 is 1,500 at 5% = 75; then 500 at 5% and 500 at 7%.
		$this->assertSame( array( 75.0, 60.0 ), array_column( $c['invoices'], 'commission_amount' ) );
	}

	public function test_a_payment_taken_back_moves_nothing_and_is_told(): void {
		$this->choose( 'share' );
		$this->calc( array( $this->part_paid( 200 ) ) );
		ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), 9 );
		$c = $this->calc( array( $this->part_paid( 700 ) ) );
		$this->assertSame( 64.0, $c['summary']['total_commission'] );
		$this->assertStringContainsString( 'What was locked stands', self::reasons( $c ) );
	}

	public function test_a_share_nobody_can_say_earns_nothing_and_is_told(): void {
		$this->choose( 'share' );
		$inv                 = $this->part_paid( 700 );
		$inv['outstanding']  = 0.0;
		$c                   = $this->calc( array( $inv ) );
		$this->assertSame( 0.0, $c['summary']['total_commission'] );
		$this->assertStringContainsString( 'does not say how much is still owed', self::reasons( $c ) );
	}

	public function test_an_invoice_locked_whole_before_the_choice_was_made_is_not_paid_again(): void {
		$this->calc( array( $this->part_paid( 700 ) ) );
		ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), 9 );
		$this->choose( 'share' );
		ZCC_Month_Lock::$now_month = '2026-05';
		foreach ( array( $this->part_paid( 100 ), $this->part_paid( 0, '2026-04-02' ) ) as $inv ) {
			$this->assertSame( array(), $this->calc( array( $inv ), self::ALEX, '2026-04' )['invoices'] );
		}
	}

	/* ── a shared sale ───────────────────────────────────────────────────── */

	public function test_a_shared_sale_goes_by_one_rate_or_each_at_their_own(): void {
		$this->plan( self::JORDAN, array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 6 ) );
		$inv  = $this->inv( 1, 'AL/JO', array( array( 'Widget A', 1000, 2 ) ) );   // 800 is left
		$both = function () use ( $inv ): array {
			return array( $this->calc( array( $inv ) )['summary']['total_commission'], $this->calc( array( $inv ), self::JORDAN )['summary']['total_commission'] );
		};
		$rate = static function ( string $policy ): void { $GLOBALS['zdz_test_options']['zdz_compensation_settings']['splits']['pool_rate_policy'] = $policy; };
		$this->assertSame( array( 40.0, 40.0 ), $both(), 'the highest rate, 10% of 800, in halves' );
		$rate( 'min' );
		$this->assertSame( array( 24.0, 24.0 ), $both(), '6% of 800, in halves' );
		$rate( 'average' );
		$this->assertSame( array( 32.0, 32.0 ), $both(), '8% of 800, in halves' );
		$rate( 'own' );
		$this->assertSame( array( 40.0, 24.0 ), $both(), '10% and 6%, each of their own 400' );
		$c = $this->calc( array( $inv ) )['invoices'][0]['split'];
		$this->assertSame( array( 'own', null, 64.0 ), array( $c['policy'], $c['pool_rate'], $c['pool_amount'] ) );
	}

	public function test_each_at_their_own_rate_pays_tiers_by_the_month(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['splits']['pool_rate_policy'] = 'own';
		$alone  = $this->inv( 1, 'JO', array( array( 'Widget B', 1800 ) ) );
		$shared = $this->inv( 2, 'AL/JO', array( array( 'Widget B', 1000 ) ) );
		$c      = $this->calc( array( $alone, $shared ), self::JORDAN );
		// 1,800 at 5% = 90. Jordan's half of 1,000 is 500: 200 at 5% and 300 at 7% = 10 + 21.
		$this->assertSame( array( 90.0, 31.0 ), array_column( $c['invoices'], 'commission_amount' ) );
		$this->assertSame( array( 'JO' => 31.0, 'AL' => 50.0 ), array( 'JO' => $c['invoices'][1]['split']['target']['commission_amount'], 'AL' => $c['invoices'][1]['split']['shares'][0]['commission_amount'] ) );
		$this->assertSame( 50.0, $this->calc( array( $alone, $shared ) )['summary']['total_commission'], 'Alex: 10% of the other half' );
	}

	public function test_a_shared_sale_with_tiers_and_one_rate_says_what_that_means(): void {
		$c = $this->calc( array( $this->inv( 1, 'AL/JO', array( array( 'Widget B', 1000 ) ) ) ), self::JORDAN );
		$this->assertSame( 50.0, $c['summary']['total_commission'], '10% of 1,000, in halves: the only rate there is' );
		$this->assertStringContainsString( 'Paid by tiers: JO', self::reasons( $c ) );
	}

	/** One earns on what is left, the other on what was billed: the higher of the two whole commissions is divided. */
	public function test_a_shared_sale_of_two_plans_that_earn_on_different_things(): void {
		$this->plan( self::JORDAN, array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 9, 'zdz_comp_base' => 'billed' ) );
		$c = $this->calc( array( $this->inv( 1, 'AL/JO', array( array( 'Widget A', 1000, 2 ) ) ) ) );
		// Alex: 10% of 800 = 80. Jordan: 9% of 1,000 = 90. Half of 90 each.
		$this->assertSame( 45.0, $c['summary']['total_commission'] );
	}

	/* ── a cost that goes by the size ────────────────────────────────────── */

	private function panel( array $book ): void {
		$GLOBALS['zdz_test_options']['zcc_cost_book']['panel'] = $book + array( 'cost_type' => 'formula', 'cost_formula' => 'width_in * height_in * 0.03' );
	}

	public function test_a_cost_by_the_size_takes_the_size_from_the_line(): void {
		$this->panel( array() );
		$c = $this->calc( array( $this->inv( 1, 'AL', array( array( 'Panel 24 x 14', 150, 3 ) ) ) ) );
		// 24 x 14 = 336; at 0.03 each is 10.08; three are 30.24. 150 less that is 119.76; 10% is 11.98.
		$this->assertSame( array( 30.24, 119.76, 11.98 ), array( $c['summary']['total_cogs'], $c['summary']['net_commissionable'], $c['summary']['total_commission'] ) );
		$l = $c['invoices'][0]['lines'][0];
		$this->assertSame( 'size', $l['how']['kind'] );
		$this->assertStringContainsString( '24 x 14 in, from the invoice line', $l['how']['steps'][0] );
		$this->assertStringContainsString( '3 x $10.08 = $30.24', implode( ' ', $l['how']['steps'] ) );
		$this->assertSame( array( 24.0, 14.0 ), $l['size'], 'the row keeps it' );
	}

	public function test_a_cost_by_the_size_without_a_size_is_never_silently_nothing(): void {
		$this->panel( array() );
		$c = $this->calc( array( $this->inv( 1, 'AL', array( array( 'Panel', 150 ) ) ) ) );
		$this->assertSame( array( 0.0, 15.0 ), array( $c['summary']['total_cogs'], $c['summary']['total_commission'] ) );
		$this->assertStringContainsString( 'Write the size on the invoice line', self::reasons( $c ) );
		$this->panel( array( 'cost_width_in' => 20, 'cost_height_in' => 10 ) );
		$c = $this->calc( array( $this->inv( 1, 'AL', array( array( 'Panel', 150 ) ) ) ) );
		$this->assertSame( array( 6.0, 14.4 ), array( $c['summary']['total_cogs'], $c['summary']['total_commission'] ), 'the usual size: 200 at 0.03' );
		$this->assertStringContainsString( 'usual size', self::reasons( $c ) );
	}

	public function test_a_locked_row_is_compared_by_the_size_it_says(): void {
		$lines = static function ( string $text, float $cost, array $more = array() ): array { return array( $more + array( 'description' => $text, 'amount' => 150.0, 'cogs' => $cost, 'commissionable' => true, 'category' => 'product', 'item_id' => 'panel', 'quantity' => 1 ) ); };
		$this->panel( array() );
		$this->assertSame( array( 0.0, 10.08 ), array_values( array_intersect_key( ZCC_Cost_Recheck::recheck_lines( $lines( 'Panel 24 x 14', 0.0 ) ), array( 'old' => 1, 'new' => 1 ) ) ), 'it was locked without a cost' );
		$this->assertSame( array(), ZCC_Cost_Recheck::recheck_lines( $lines( 'Panel', 7.5 ) )['changed'], 'no size to go by: nothing to compare' );
		$this->assertSame( 3.0, ZCC_Cost_Recheck::recheck_lines( $lines( 'Panel', 7.5, array( 'size' => array( 10, 10 ) ) ) )['new'], 'the size it was costed by' );
	}

	/* ── least amounts, and tiers ────────────────────────────────────────── */

	public function test_a_least_amount_goes_with_the_part_that_is_paid(): void {
		$this->plan( self::ALEX, array( 'zdz_comp_minimum_party' => '1' ) );
		ZDZ_Compensation::save_product_minimums( array( array( 'item_subtype' => 'widget', 'min_job_gross' => 500, 'min_commission' => 100 ) ) );
		$c = $this->calc( array( $this->inv( 1, 'AL', array( array( 'Widget B', 600 ), array( 'Gadget', 200 ) ) ) ) );
		// 10% of 800 is 80; the widgets are 600 of 800, so 60 of it: raised to 100. With the 20 on the rest, 120.
		$this->assertSame( 120.0, $c['summary']['total_commission'] );
		$this->assertStringContainsString( 'raised to the least amount of $100.00', self::reasons( $c ) );
		$this->choose( 'share' );
		$c = $this->calc( array( $this->inv( 2, 'AL', array( array( 'Widget B', 600 ), array( 'Gadget', 200 ) ), array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 600, 'date_paid' => '' ) ) ) );
		$this->assertSame( 30.0, $c['summary']['total_commission'], 'a quarter is paid: a quarter of 120' );
	}

	public function test_tiers_as_they_are_typed(): void {
		$this->assertSame(
			array( array( 'ceiling' => 1000.0, 'rate' => 4.0 ), array( 'ceiling' => 5000.0, 'rate' => 6.5 ), array( 'ceiling' => null, 'rate' => 8.0 ) ),
			ZDZ_Compensation::clean_tiers( array( array( 'ceiling' => '', 'rate' => '8' ), array( 'ceiling' => '5000', 'rate' => '6.5' ), array( 'ceiling' => '', 'rate' => '' ), array( 'ceiling' => '1000', 'rate' => '4' ), 'nonsense', array( 'ceiling' => '-5', 'rate' => '50' ) ) ),
			'the lowest first, the one without an end last, empty rows left out'
		);
		$this->assertSame( 'Tiered: 5% / 7%', ZDZ_Compensation::plan_rates( ZDZ_Compensation::get_plan( self::JORDAN ) ) );
		$this->assertSame( '10%', ZDZ_Compensation::plan_rates( ZDZ_Compensation::get_plan( self::ALEX ) ) );
	}
}
