<?php
/**
 * Commission: the statement. Which invoices stand in it for any days, what a month at a time means, who sees what of it, and
 * what the home bar card, the lock, and the invoice sheet take from it. Every amount was worked out by hand.
 *
 * Made-up people, items, rates, and amounts (tests/unit/support/commission-doubles.php). Today is 20 March 2026.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-rest.php';

/**
 * In processes of their own: they need the permission service, and other tests check what Commission does without it.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CommissionStatementTest extends TestCase {

	const ALEX = ZCC_Test_World::ALEX, JORDAN = ZCC_Test_World::JORDAN, SAM = ZCC_Test_World::SAM, ADMIN = ZCC_Test_World::ADMIN;

	/** @var ZCC_Test_Billing */
	private $b;

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';
		$this->b = ZCC_Test_World::set_up();
	}

	protected function tearDown(): void {
		ZCC_Invoice_View::$read = null;
		ZDZ_Business_Profile::flush();
		ZCC_Test_World::tear_down();
	}

	/** An invoice made and paid on one day, 'Widget B' without a cost. $code goes on the line. */
	private function sale( int $id, string $day, string $code, float $amount, array $more = array() ): void {
		$this->b->put( ZCC_Test_Billing::invoice( $id, $day, $more + array( 'date_paid' => $day, 'lines' => array( array( "Widget B ($code)", '', 1, $amount ) ) ) ) );
		ZCC_FreshBooks::flush_memo();
	}

	private function ask( int $uid, array $payload ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		ZDZ_Capabilities::flush();
		return ZCC_ZANA_Bridge::commission_calc_for_zana( $payload + array( 'statement' => true ) );
	}

	private static function numbers( array $calc ): array {
		return array_column( $calc['invoices'], 'invoice_number' );
	}

	/* ── a month at a time ───────────────────────────────────────────────── */

	public function test_a_quarter_is_the_sum_of_its_months_and_tiers_begin_again_on_the_first(): void {
		$this->sale( 1, '2026-01-10', 'JO', 3000 );
		$this->sale( 2, '2026-02-10', 'JO', 3000 );
		$this->sale( 3, '2026-02-20', 'JO', 500 );
		$sum = static function ( string $from, string $to ): float { return ZCC_Statement::work_out( self::JORDAN, $from, $to )['summary']['total_commission']; };
		// 2,000 at 5% and 1,000 at 7% is 170; in February the 500 more is at 7% = 35.
		$this->assertSame( array( 170.0, 205.0, 0.0 ), array( $sum( '2026-01-01', '2026-01-31' ), $sum( '2026-02-01', '2026-02-28' ), $sum( '2026-03-01', '2026-03-20' ) ) );
		$q = ZCC_Statement::work_out( self::JORDAN, '2026-01-01', '2026-03-31' );
		$this->assertSame( 375.0, $q['summary']['total_commission'] );
		$this->assertSame( array( '1001', '1002', '1003' ), self::numbers( $q ) );
		$this->assertSame( array( '2026-01', '2026-02', '2026-02' ), array_column( $q['invoices'], 'month' ), 'each filed under its own month' );
		$this->assertCount( 1, ZCC_Ledger::get_period( self::JORDAN, '2026-01' ) );
		$this->assertCount( 2, ZCC_Ledger::get_period( self::JORDAN, '2026-02' ) );
	}

	public function test_a_locked_month_stands_in_a_longer_period_at_what_was_paid(): void {
		$this->sale( 1, '2026-01-10', 'AL', 1000 );
		$this->sale( 2, '2026-02-10', 'AL', 1000 );
		$this->assertSame( 100.0, ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-01-31' )['summary']['total_commission'] );
		ZCC_Ledger::finalize_invoices( self::ALEX, array( 1 ), 9 );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_comp_rate_percent'] = 20;   // a new rate moves February, not January
		$s = ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-02-28' )['summary'];
		$this->assertSame( array( 300.0, 1, 100.0, 1, 200.0 ), array( $s['total_commission'], $s['locked_count'], $s['locked_commission'], $s['open_count'], $s['open_commission'] ) );
	}

	public function test_a_week_shows_the_amounts_of_its_month(): void {
		$this->sale( 1, '2026-02-03', 'JO', 1500 );
		$this->sale( 2, '2026-02-17', 'JO', 1500 );
		// The month: 75 for the first, then 500 at 5% and 1,000 at 7% = 95.
		$first  = ZCC_Statement::work_out( self::JORDAN, '2026-02-01', '2026-02-14' );
		$second = ZCC_Statement::work_out( self::JORDAN, '2026-02-15', '2026-02-28' );
		$this->assertSame( array( array( 75.0 ), array( 95.0 ) ), array( array_column( $first['invoices'], 'commission_amount' ), array_column( $second['invoices'], 'commission_amount' ) ) );
		$this->assertCount( 2, ZCC_Ledger::get_period( self::JORDAN, '2026-02' ) );
	}

	public function test_an_invoice_without_any_day_is_counted_once_in_a_longer_period(): void {
		$this->b->put( ZCC_Test_Billing::invoice( 1, '', array( 'create_date' => '', 'lines' => array( array( 'Widget B (AL)', '', 1, 100 ) ) ) ) );
		$client = new class( $this->b ) {   // the billing system lists it whatever dates are asked for
			private $b;
			public function __construct( $b ) { $this->b = $b; }
			public function get_invoices( array $p ) { return $this->b->get_invoices( array( 'page' => $p['page'] ?? 1 ) ); }
		};
		ZCC_FreshBooks::$client = $client;
		$this->assertSame( 10.0, ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-03-20' )['summary']['total_commission'] );
	}

	public function test_base_pay_is_the_months_and_no_longer_periods(): void {
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_comp_base_pay'] = 1500;
		$this->sale( 1, '2026-02-03', 'AL', 1000 );
		$s = ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' )['summary'];
		$this->assertSame( array( 1500.0, 1600.0 ), array( $s['base_pay'], $s['total_pay'] ) );
		$s = ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-02-28' )['summary'];
		$this->assertSame( array( null, null ), array( $s['base_pay'], $s['total_pay'] ) );
	}

	public function test_a_failed_read_is_no_figure_of_nothing(): void {
		$this->b->fail = 'down';
		$a = $this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-02' ) );
		$this->assertArrayNotHasKey( 'amount', $a );
		$this->assertStringContainsString( 'could not be loaded', $a['error'] );
	}

	/* ── which invoices ──────────────────────────────────────────────────── */

	public function test_the_kinds_of_invoices_that_can_be_asked_for(): void {
		foreach ( array( '' => 'paid,partial', 'paid,partial' => 'paid,partial', ' Partial , PAID' => 'paid,partial', 'paid' => 'paid', 'partial' => 'partial', 'sent' => 'sent', 'ALL' => 'all', 'draft' => '', 'paid,sent' => '' ) as $said => $is ) {
			$this->assertSame( $is, ZCC_Statement::which( $said ), $said );
		}
		$this->sale( 1, '2026-02-03', 'JO', 1500 );
		$this->sale( 2, '2026-02-10', 'JO', 1500, array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 900 ) );
		$this->sale( 3, '2026-02-12', 'JO', 800, array( 'v3_status' => 'sent', 'status' => 2, 'owed' => 800, 'date_paid' => '' ) );
		$this->sale( 4, '2026-02-13', 'AL', 800, array( 'v3_status' => 'sent', 'status' => 2, 'owed' => 800, 'date_paid' => '' ) );
		$get = function ( string $show ): array {
			$c = ZCC_Statement::work_out( self::JORDAN, '2026-02-01', '2026-02-28', $show );
			return array( array_combine( self::numbers( $c ), array_column( $c['invoices'], 'commission_amount' ) ), array_column( $c['waiting'], 'invoice_number' ) );
		};
		// The second one is 500 at 5% and 1,000 at 7% whichever kind is shown: the tiers have run through the first.
		$this->assertSame( array( array( 1001 => 75.0, 1002 => 95.0 ), array() ), $get( 'paid,partial' ) );
		$this->assertSame( array( array( 1001 => 75.0 ), array() ), $get( 'paid' ) );
		$this->assertSame( array( array( 1002 => 95.0 ), array() ), $get( 'partial' ) );
		$this->assertSame( array( array(), array( '1003' ) ), $get( 'sent' ), 'not paid yet: named, and worth nothing' );
		$this->assertSame( array( array( 1001 => 75.0, 1002 => 95.0 ), array( '1003' ) ), $get( 'all' ) );
		$this->assertStringContainsString( 'not one Commission can show', $this->ask( self::ADMIN, array( 'subject' => 'JO', 'period' => '2026-02', 'status' => 'draft' ) )['error'] );
	}

	/* ── paid in parts ───────────────────────────────────────────────────── */

	/** Invoice 1: 1,000 without a cost, made on 5 November 2025; its whole commission is 100. */
	private function paid_so_far( float $owed, string $paid_on = '' ): void {
		$this->sale( 1, '2025-11-05', 'AL', 1000, $owed > 0 ? array( 'v3_status' => 'partial', 'status' => 8, 'owed' => $owed, 'date_paid' => $paid_on ) : array( 'date_paid' => $paid_on ) );
	}

	public function test_the_rest_of_an_old_invoice_is_found_and_locked_once(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['part_paid'] = 'share';
		$GLOBALS['zdz_test_current_user'] = self::ADMIN;
		$this->paid_so_far( 700 );
		$november = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2025-11' );
		$this->assertSame( array( true, 30.0, 1 ), array( $november['ok'], $november['commission'], $november['invoices'] ) );

		// 200 more in February: no day is given, and the invoice is far older than what February's read looks back to.
		$this->paid_so_far( 500 );
		$calc = ZCC_Statement::work_out( self::ALEX, '2025-12-01', '2025-12-31' );
		$this->assertSame( array( 20.0, 1 ), array( $calc['summary']['total_commission'], $calc['summary']['open_count'] ), 'the first month that is open' );
		$this->assertContains( array( 'one', 1 ), $this->b->asked, 'read for itself' );
		$december = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2025-12' );
		$this->assertSame( array( true, 20.0, 1, 1 ), array( $december['ok'], $december['commission'], $december['invoices'], $december['locked_now'] ) );

		// Paid in full on 9 February.
		$this->paid_so_far( 0, '2026-02-09' );
		$this->assertSame( 50.0, ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' )['summary']['total_commission'] );
		$this->assertSame( 50.0, ZCC_Statement::work_out( self::ALEX, '2026-02-08', '2026-02-14' )['summary']['total_commission'] );
		$this->assertSame( 0.0, ZCC_Statement::work_out( self::ALEX, '2026-02-15', '2026-02-28' )['summary']['total_commission'] );
		$this->assertSame( 50.0, ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' )['commission'] );
		$all = ZCC_Statement::work_out( self::ALEX, '2025-11-01', '2026-03-20' );
		$this->assertSame( array( 100.0, 3, 0 ), array( $all['summary']['total_commission'], $all['summary']['locked_count'], $all['summary']['open_count'] ), '30, 20, and 50: the whole of it, once' );
		// Pressing Lock again on an earlier month finds nothing new, and its record stays.
		$again = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2025-11' );
		$this->assertSame( array( true, 0, 30.0 ), array( $again['ok'], $again['locked_now'], $again['commission'] ) );
	}

	public function test_a_month_is_not_locked_while_a_part_paid_invoice_cannot_be_read(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['part_paid'] = 'share';
		$this->paid_so_far( 700 );
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2025-11' );
		$this->sale( 2, '2026-02-10', 'AL', 1000 );
		$client = new class( $this->b ) {   // lists answer, a single invoice does not
			private $b;
			public function __construct( $b ) { $this->b = $b; }
			public function get_invoices( array $p ) { return $this->b->get_invoices( $p ); }
			public function account() { return 'acct1'; }
			public function api_request() { return null; }
		};
		ZCC_FreshBooks::$client = $client;
		$calc = ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' );
		$this->assertTrue( $calc['unread'] );
		$this->assertStringContainsString( 'may be missing here', implode( ' ', array_column( $calc['flags'], 'reason' ) ) );
		$a = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$this->assertFalse( $a['ok'] );
		$this->assertStringContainsString( 'nothing was locked', $a['message'] );
		$this->assertNull( ZCC_Ledger::get_month_lock( self::ALEX, '2026-02' ) );
	}

	public function test_many_part_paid_invoices_are_read_with_one_list(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['part_paid'] = 'share';
		$some = function ( float $owed ): void {
			for ( $i = 1; $i <= 5; $i++ ) {
				$this->sale( $i, '2025-10-0' . $i, 'AL', 1000, array( 'v3_status' => 'partial', 'status' => 8, 'owed' => $owed, 'date_paid' => '' ) );
			}
		};
		$some( 500 );
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2025-10' );
		$some( 400 );
		$this->b->asked = array();
		// Ten more of each hundred: five times 10% of 100.
		$this->assertSame( 50.0, ZCC_Statement::work_out( self::ALEX, '2025-11-01', '2025-11-30' )['summary']['total_commission'] );
		$this->assertSame( array(), array_filter( $this->b->asked, static function ( $a ) { return 'one' === $a[0]; } ) );
	}

	/* ── paid long after it was made ─────────────────────────────────────── */

	private static function late_flags( array $c ): array {
		return array_values( array_filter( $c['flags'], static function ( $f ) { return 'Paid very late' === ( $f['description'] ?? '' ); } ) );
	}

	public function test_an_invoice_paid_long_after_it_was_made_is_in_the_month_it_was_paid(): void {
		$GLOBALS['zdz_test_current_user'] = self::ADMIN;
		$this->sale( 1, '2025-06-01', 'AL', 1000, array( 'date_paid' => '2026-02-19' ) );
		$this->sale( 2, '2025-06-02', 'JO', 1000, array( 'date_paid' => '2026-02-19' ) );
		$this->sale( 3, '2026-02-02', 'AL', 500 );
		$this->b->asked = array();
		$c = ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' );
		$this->assertSame( array( 150.0, array( '1001', '1003' ), array() ), array( $c['summary']['total_commission'], self::numbers( $c ), self::late_flags( $c ) ) );
		$this->assertSame( array( array( 'one', 1 ), array( 'one', 2 ) ), array_values( array_filter( $this->b->asked, static function ( $a ) { return 'one' === $a[0]; } ) ), 'only what the list did not have is read for itself' );
		$this->assertSame( 0.0, ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-01-31' )['summary']['total_commission'] );
		$q = ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-03-20' );
		$this->assertSame( array( 150.0, array() ), array( $q['summary']['total_commission'], self::late_flags( $q ) ), 'a longer period says the same, and has nothing to explain' );
		$a = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$this->assertSame( array( true, 150.0, 2 ), array( $a['ok'], $a['commission'], $a['invoices'] ) );
	}

	public function test_a_payment_on_an_old_invoice_that_is_not_paid_off_brings_nothing(): void {
		$this->sale( 1, '2025-06-01', 'AL', 1000, array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 400, 'date_paid' => '' ) );
		$this->sale( 2, '2025-06-01', 'AL', 1000, array( 'v3_status' => 'overdue', 'status' => 2, 'owed' => 400, 'date_paid' => '' ) );
		$this->sale( 3, '2025-06-01', 'AL', 1000, array( 'date_paid' => '2026-02-07' ) );
		$this->b->docs[3]['vis_state'] = 1;   // deleted since
		$this->sale( 4, '2025-06-01', 'AL', 1000 );
		$this->b->docs[4]['date_paid'] = '2026-03-02';   // the rest came in March
		foreach ( array( 1, 2, 4 ) as $id ) {
			$this->b->payments[] = array( 'invoiceid' => $id, 'date' => '2026-02-10', 'vis_state' => 0 );
		}
		$this->b->payments[] = array( 'invoiceid' => 99, 'date' => '2026-02-10', 'vis_state' => 0 );   // there is no such invoice any more
		$this->assertSame( array(), self::numbers( ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' ) ) );
		$this->assertSame( array( '1004' ), self::numbers( ZCC_Statement::work_out( self::ALEX, '2026-03-01', '2026-03-20' ) ) );
	}

	public function test_a_month_is_not_locked_while_the_payments_cannot_be_read(): void {
		$GLOBALS['zdz_test_current_user'] = self::ADMIN;
		$this->sale( 1, '2025-06-01', 'AL', 1000, array( 'date_paid' => '2026-02-19' ) );
		$this->sale( 3, '2026-02-02', 'AL', 500 );
		foreach ( array( 'HTTP 503', 'all' ) as $say ) {   // no answer; an answer that did not keep to the days
			$this->b->payments_say = $say;
			$this->b->payments     = array( array( 'invoiceid' => 1, 'date' => '2024-01-01', 'vis_state' => 0 ) );
			ZCC_FreshBooks::flush_memo();
			$c = ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' );
			$this->assertSame( array( 50.0, true ), array( $c['summary']['total_commission'], $c['unread'] ), $say );
			$this->assertStringContainsString( 'could not be read just now', self::late_flags( $c )[0]['reason'] );
			$a = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
			$this->assertSame( array( false, true ), array( $a['ok'], false !== strpos( $a['message'], 'nothing was locked' ) ), $say );
		}
	}

	public function test_a_site_that_may_not_read_payments_is_told_and_can_go_on(): void {
		$GLOBALS['zdz_test_current_user'] = self::ADMIN;
		$this->sale( 3, '2026-02-02', 'AL', 500 );
		$this->b->payments_say = 'HTTP 403';
		$c = ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' );
		$this->assertSame( array( false, 'info' ), array( $c['unread'], self::late_flags( $c )[0]['severity'] ) );
		$this->assertStringContainsString( 'more than 75 days', self::late_flags( $c )[0]['reason'] );
		$this->assertTrue( ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' )['ok'] );
	}

	public function test_where_everybody_pays_late_the_invoices_are_read_as_a_list(): void {
		for ( $i = 1; $i <= ZCC_FreshBooks::LATE_MAX + 5; $i++ ) {
			$this->sale( $i, '2025-10-01', 'AL', 100, array( 'date_paid' => '2026-02-10' ) );
		}
		$this->sale( 200, '2022-10-01', 'AL', 100, array( 'date_paid' => '2026-02-10' ) );   // older than the list goes
		$this->b->asked = array();
		$c = ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' );
		$this->assertSame( ZCC_FreshBooks::LATE_MAX + 6, $c['summary']['invoice_count'] );
		$this->assertSame( array( array( 'one', 200 ) ), array_values( array_filter( $this->b->asked, static function ( $a ) { return 'one' === $a[0]; } ) ) );
	}

	public function test_half_paid_and_past_its_day_is_listed_and_earns_nothing(): void {
		$due = array( 'v3_status' => 'overdue', 'status' => 2, 'owed' => 250, 'date_paid' => '' );
		$this->sale( 1, '2026-02-03', 'AL', 500, $due );
		$this->sale( 2, '2026-02-04', 'JO', 500, $due );
		$this->sale( 3, '2026-02-05', 'AL', 500, array( 'owed' => 500 ) + $due );   // nothing paid on it
		$this->sale( 4, '2026-01-05', 'AL', 500, $due );   // January's
		foreach ( array( 'paid,partial' => array( '1001' ), 'partial' => array( '1001' ), 'paid' => array(), 'all' => array( '1001', '1003' ) ) as $show => $is ) {
			$c = ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28', $show );
			$this->assertSame( array( 0.0, $is ), array( $c['summary']['total_commission'], array_column( $c['waiting'], 'invoice_number' ) ), $show );
		}
		$this->assertSame( array( 'part', 'unpaid' ), array_column( $c['waiting'], 'why' ) );
		$a = $this->ask( self::ALEX, array( 'period' => '2026-02' ) );
		$this->assertSame( array( '1001', 250.0, 500.0, 'part' ), array_map( static function ( $k ) use ( $a ) { return $a['statement']['waiting'][0][ $k ]; }, array( 'invoice_number', 'owed', 'total', 'why' ) ) );
	}

	public function test_an_invoice_only_the_longer_look_back_finds_is_told(): void {
		$this->b->payments_say = 'HTTP 403';   // otherwise its payment names it
		$this->sale( 1, '2026-01-02', 'AL', 1000, array( 'date_paid' => '2026-03-19' ) );   // 76 days after it was made
		$this->sale( 2, '2025-12-10', 'AL', 1000, array( 'date_paid' => '2026-03-19' ) );
		$c = ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-03-20' );
		$this->assertSame( array( '1002' ), array_values( array_column( array_filter( $c['flags'], static function ( $f ) { return 'Paid very late' === ( $f['description'] ?? '' ); } ), 'invoice' ) ) );
	}

	public function test_the_rest_of_an_invoice_with_a_locked_share_is_found_by_its_month_however_late(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['part_paid'] = 'share';
		$this->sale( 1, '2025-11-10', 'AL', 1000, array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 600, 'date_paid' => '' ) );
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2025-11' );
		$this->sale( 1, '2025-11-10', 'AL', 1000, array( 'date_paid' => '2026-03-19' ) );   // 129 days after it was made
		$this->assertSame( 60.0, ZCC_Statement::work_out( self::ALEX, '2026-03-01', '2026-03-20' )['summary']['total_commission'], 'March by itself has the rest' );
		$c = ZCC_Statement::work_out( self::ALEX, '2025-11-01', '2026-03-20' );
		$this->assertSame( 100.0, $c['summary']['total_commission'] );
		$this->assertNotContains( 'Paid very late', array_column( $c['flags'], 'description' ), 'so nobody is told that it does not' );
	}

	/* ── who sees what ───────────────────────────────────────────────────── */

	private function shared_month(): void {
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_comp_base_pay'] = 1500;
		$this->b->put(
			ZCC_Test_Billing::invoice( 1, '2026-02-03', array( 'date_paid' => '2026-02-05', 'lines' => array( array( 'Widget A (AL)', 'install', 2, 1000 ), array( 'Tip', '', 1, 25 ) ) ) ),
			ZCC_Test_Billing::invoice( 2, '2026-02-04', array( 'date_paid' => '2026-02-06', 'v3_status' => 'partial', 'status' => 8, 'owed' => 100, 'lines' => array( array( 'Widget B (AL/JO)', '', 1, 400 ) ) ) ),
			ZCC_Test_Billing::invoice( 3, '2026-02-04', array( 'date_paid' => '2026-02-06', 'lines' => array( array( 'Widget B', '', 1, 70 ) ) ) )
		);
		ZCC_FreshBooks::flush_memo();
	}

	public function test_a_salesperson_sees_their_figure_and_no_cost_until_the_business_says_so(): void {
		$this->shared_month();
		$a = $this->ask( self::ALEX, array( 'period' => '2026-02' ) );
		// 1,000 less two costs of 100 (the tip does not count): 80. Half of 10% of 400: 20.
		$this->assertSame( 100.0, $a['amount'] );
		$this->assertSame( array( false, false ), array( $a['costs_shown'], $a['statement']['costs'] ) );
		$bare = $a;
		unset( $bare['costs_shown'], $bare['statement']['costs'] );
		$said = json_encode( $bare );
		foreach ( array( '"cost"', '"costs"', '"net"', 'total_cogs', 'cogs', 'net_commissionable', '"how"', 'shares', 'base_pay', 'total_pay', 'locked', 'ledger_status', 'review_count', 'flags"', 'product_split' ) as $never ) {
			$this->assertStringNotContainsString( $never, $said, $never );
		}
		$s = $a['statement'];
		$this->assertSame( array( '1001', 'paid', '2026-02-05', 'paid', 80.0, null ), array( $s['invoices'][0]['number'], $s['invoices'][0]['status'], $s['invoices'][0]['date'], $s['invoices'][0]['date_is'], $s['invoices'][0]['commission'], $s['invoices'][0]['owed'] ) );
		$this->assertSame( array( 'partial', 100.0, 20.0 ), array( $s['invoices'][1]['status'], $s['invoices'][1]['owed'], $s['invoices'][1]['commission'] ) );

		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['statement']['costs'] = 'everyone';
		$s = $this->ask( self::ALEX, array( 'period' => '2026-02' ) )['statement'];
		$this->assertSame( array( true, 200.0, 800.0, 200.0 ), array( $s['costs'], $s['invoices'][0]['costs'], $s['invoices'][0]['net'], $s['invoices'][0]['lines'][0]['cost'] ) );
		$this->assertSame( array( '2 x $100.00 = $200.00.' ), $s['invoices'][0]['lines'][0]['how'] );
		$this->assertSame( array( array( 'AL', 20.0, true ), array( 'JO', 20.0, false ) ), array_map( static function ( $x ) { return array( $x['code'], $x['amount'], $x['own'] ); }, $s['invoices'][1]['shared']['shares'] ) );
		foreach ( array( 'base_pay', 'total_pay', 'locked', 'open', 'flags' ) as $never ) {
			$this->assertArrayNotHasKey( $never, $s, 'still the payer\'s: ' . $never );
		}
		$this->assertArrayNotHasKey( 'locked', $s['invoices'][0] );
	}

	public function test_nobody_sees_costs_in_privacy_view_or_somebody_elses_through_that_setting(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['statement']['costs'] = 'everyone';
		$this->assertTrue( ZCC_Visibility::may_see_statement_costs( self::ALEX, self::ALEX ) );
		$this->assertFalse( ZCC_Visibility::may_see_statement_costs( self::ALEX, self::JORDAN ) );
		$this->assertFalse( ZCC_Visibility::may_see_statement_costs( 0, 0 ) );
		$this->assertFalse( ZCC_Visibility::may_see_statement_costs( ZCC_Test_World::SHARED, ZCC_Test_World::SHARED ) );
		$this->assertFalse( ZCC_Visibility::may_see_costs( self::ALEX ), 'only the statement: no other cost on the site' );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ][ ZDZ_Privacy_View::META ] = '1';
		ZDZ_Privacy_View::flush();
		$this->assertFalse( ZCC_Visibility::may_see_statement_costs( self::ALEX, self::ALEX ) );
	}

	public function test_the_payer_reads_the_whole_of_it(): void {
		$this->shared_month();
		$a = $this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-02' ) );
		$s = $a['statement'];
		$this->assertSame( array( 1500.0, 1600.0 ), array( $s['base_pay'], $s['total_pay'] ) );
		$this->assertSame( array( array( 'count' => 0, 'commission' => 0.0 ), array( 'count' => 2, 'commission' => 100.0 ) ), array( $s['locked'], $s['open'] ) );
		$this->assertFalse( $s['invoices'][0]['locked'] );
		$this->assertSame( array( 'billed' => 1400.0, 'discount' => 0.0, 'card_fees' => 0.0, 'commission' => 100.0, 'costs' => 200.0, 'net' => 1200.0 ), $s['sums'] );
		$this->assertSame( array( '10%', 'What is left after costs', 2 ), array( $s['rate'], $s['earns_on'], $s['count'] ) );
		$this->assertSame( 1, $a['review_count'], 'the sale nobody is named for' );
		$this->assertSame( array( '#', '1003' ), array( '#', $a['review'][0]['invoice_number'] ) );
		$this->assertTrue( $a['lock']['can_lock'] );
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$s = $this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-02' ) )['statement'];
		$this->assertSame( array( 'count' => 2, 'commission' => 100.0 ), $s['locked'] );
		$this->assertSame( array( true, 'paid', '2026-02-05', 'Widget A (AL) install' ), array( $s['invoices'][0]['locked'], $s['invoices'][0]['status'], $s['invoices'][0]['date'], $s['invoices'][0]['lines'][0]['text'] ), 'a locked row still says how and when it was paid' );
	}

	/** A locked month still answers "why did I get half?", with the shares as they were when it was locked. */
	public function test_a_locked_month_keeps_who_had_which_share(): void {
		$this->shared_month();
		$open = $this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-02' ) )['statement']['invoices'];
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['splits']['pool_rate_policy'] = 'own';   // a choice made later moves nothing
		$s = $this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-02' ) )['statement']['invoices'];
		$this->assertTrue( $s[1]['locked'] );
		$drop = static function ( array $x ) { foreach ( $x['shares'] as $i => $r ) { unset( $x['shares'][ $i ]['name'] ); } return $x; };
		$this->assertEquals( $drop( $open[1]['shared'] ), $drop( $s[1]['shared'] ) );
		$this->assertSame( array( 20.0, 20.0 ), array( $s[1]['commission'], (float) $s[1]['shared']['shares'][1]['amount'] ) );
		$this->assertArrayNotHasKey( 'shared', $s[0], 'a sale of one person says nothing' );
		$this->assertArrayNotHasKey( 'shares_lost', $s[0] );
		$strip = ZCC_Statement::strip( self::ALEX, '1002', array( 'costs' => true ) );
		$this->assertCount( 2, $strip['rows'][0]['shared']['shares'] );
		$this->assertArrayNotHasKey( 'shared', ZCC_Statement::strip( self::ALEX, '1002', array() )['rows'][0], 'only with the costs, as on the statement' );
	}

	/** A row from before the shares were kept says that they were not, and its figures are the ones that were paid. */
	public function test_an_older_locked_row_says_that_the_shares_were_not_kept(): void {
		$this->shared_month();
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-02' ) );
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$mem = new ReflectionProperty( 'ZCC_Ledger', 'mem' );
		$mem->setAccessible( true );
		$mem->setValue( null, array_map( static function ( $r ) { unset( $r['split_json'] ); return $r; }, $mem->getValue() ) );
		$a = $this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-02' ) );
		$s = $a['statement']['invoices'];
		$this->assertStringContainsString( 'was not kept yet', $s[1]['shares_lost'] );
		$this->assertSame( array( 100.0, 20.0 ), array( $a['amount'], $s[1]['commission'] ) );
		$this->assertArrayNotHasKey( 'shares_lost', $s[0] );
		$row = array( 'net_attributed' => 50, 'net_commissionable' => 100 );
		$this->assertTrue( ZCC_Split::of_row( $row )['shares_lost'], 'its figures say so where the invoice is not at hand' );
		$this->assertFalse( ZCC_Split::of_row( array( 'share_to' => 0.5 ) + $row )['shares_lost'], 'a part of an invoice says nothing by them' );
		$this->assertNull( ZCC_Split::keep( array( 'lines' => array() ) ) );
	}

	/** The card on the home screen reads these names (zorderz/assets/js/app.js, renderInlineCommission()). */
	public function test_the_home_bar_card_gets_what_it_draws(): void {
		$this->shared_month();
		$b = $this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-02' ) )['breakdown'];
		$this->assertSame( array( array( 'number' => '1001', 'customer' => 'Example Customer', 'date' => '2026-02-03', 'commission' => 80.0 ), array( 'number' => '1002', 'customer' => 'Example Customer', 'date' => '2026-02-04', 'commission' => 20.0 ) ), $b['jobs'] );
		$this->assertSame( array( 2, '10%', 1200.0, 2 ), array( $b['job_count'], $b['rate'], $b['net'], $b['invoice_count'] ) );
		$this->assertSame( array( array( 'label' => 'Widget', 'net' => 1200.0 ) ), $b['product_split'] );
		$b = $this->ask( self::ALEX, array( 'period' => '2026-02' ) )['breakdown'];
		$this->assertSame( array( 2, '10%' ), array( count( $b['jobs'] ), $b['rate'] ) );
		$this->assertArrayNotHasKey( 'net', $b );
		$this->assertArrayNotHasKey( 'product_split', $b );
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/assets/js/app.js' );
		foreach ( array( 'b.jobs', 'b.job_count', 'b.rate', 'b.net', 'b.invoice_count', 'b.product_split', 'j.number', 'j.customer', 'j.commission', 'p.label', 'p.net' ) as $name ) {
			$this->assertStringContainsString( $name, $js );
		}
	}

	public function test_an_empty_month_says_yet_only_while_it_runs(): void {
		$this->assertStringEndsWith( ' in February 2026.', $this->said( 'February 2026' ) );
		$this->assertStringEndsWith( ' yet.', $this->said( 'this month' ) );
	}

	private function said( string $period ): string {
		return $this->ask( self::ADMIN, array( 'subject' => (string) self::ALEX, 'period' => $period ) )['message'];
	}

	/* ── the pay sheet, the locked months, the invoice sheet ─────────────── */

	public function test_the_payer_opens_a_piece_workers_pay_for_any_days(): void {
		$GLOBALS['zdz_test_user_roles'][ self::SAM ] = array( 'zdz_mfg' );
		ZCC_Test_World::january( $this->b );
		$GLOBALS['zdz_test_current_user'] = self::ADMIN;
		$p = ZCC_REST::pay( new WP_REST_Request( array( 'subject' => self::SAM, 'date_start' => '2026-01-01', 'date_end' => '2026-01-31' ) ) )->get_data();
		// 7 of widget B at 5 and 6 of widget A at 15 (the hand count of CommissionCountsTest); 2 more of A are on a job paid in part.
		$this->assertSame( array( 125.0, self::SAM, '2026-01-01', '2026-01-31' ), array( $p['paycheck']['total_pay'], $p['subject_uid'], $p['date_start'], $p['date_end'] ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		ZDZ_Capabilities::flush();
		$this->assertTrue( is_wp_error( ZCC_REST::pay( new WP_REST_Request( array( 'subject' => self::SAM ) ) ) ), 'nobody else may' );
	}

	private function sams( string $from, string $to ): array {
		ZCC_FreshBooks::flush_memo();
		$p = ZCC_Installer_Pay::run_paycheck_for_party( self::SAM, $from, $to );
		return array( $p['counts'], $p['waiting'] ? array_column( $p['waiting']['invoices'], 'units', 'invoice_number' ) : null );
	}

	public function test_a_job_is_on_one_paycheck_the_one_with_the_day_it_was_paid_off(): void {
		$GLOBALS['zdz_test_user_roles'][ self::SAM ] = array( 'zdz_mfg' );
		$two  = array( 'lines' => array( array( 'Widget A', '', 2, 600 ) ) );
		$part = array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 300 );
		$put  = function ( int $id, string $made, array $o ) use ( $two ): void { $this->b->put( ZCC_Test_Billing::invoice( $id, $made, $o + $two ) ); };

		$put( 1, '2026-01-10', $part );
		$this->assertSame( array( array(), array( 1001 => 2 ) ), $this->sams( '2026-01-01', '2026-01-31' ), 'half paid: listed, not counted' );
		$put( 1, '2026-01-10', array( 'v3_status' => 'overdue', 'status' => 2 ) + $part );
		$this->assertSame( array( array(), array( 1001 => 2 ) ), $this->sams( '2026-01-01', '2026-01-31' ), 'and past its day' );
		$this->assertSame( array( array(), null ), $this->sams( '2026-02-01', '2026-02-28' ) );
		$put( 1, '2026-01-10', array( 'date_paid' => '2026-02-20' ) );
		$this->assertSame( array( array(), null ), $this->sams( '2026-01-01', '2026-01-31' ) );
		$this->assertSame( array( array( 'widget-a' => 2 ), null ), $this->sams( '2026-02-01', '2026-02-28' ), 'paid off' );

		// Paid off after nine months, and dated for a day two months after it was paid: on the paycheck of that day, too.
		$put( 2, '2025-05-10', array( 'date_paid' => '2026-02-21' ) );
		$put( 3, '2026-04-25', array( 'date_paid' => '2026-02-21' ) );
		$this->assertSame( array( array( 'widget-a' => 6 ), null ), $this->sams( '2026-02-01', '2026-02-28' ) );

		// Weekly paychecks over eleven weeks: each job on exactly one.
		$sum = 0;
		for ( $t = strtotime( '2026-01-05 UTC' ); $t < strtotime( '2026-03-20 UTC' ); $t += 7 * 86400 ) {
			$sum += array_sum( $this->sams( gmdate( 'Y-m-d', $t ), gmdate( 'Y-m-d', $t + 6 * 86400 ) )[0] );
		}
		$this->assertSame( 6, $sum );
	}

	public function test_a_paycheck_that_may_be_short_says_so(): void {
		$GLOBALS['zdz_test_user_roles'][ self::SAM ] = array( 'zdz_mfg' );
		$GLOBALS['zdz_test_current_user']            = self::ADMIN;
		$this->b->put( ZCC_Test_Billing::invoice( 1, '2026-02-03', array( 'date_paid' => '2026-02-05', 'lines' => array( array( 'Widget A', '', 2, 600 ) ) ) ) );
		$ask = function ( string $say ): array {
			$this->b->payments_say = $say;
			ZCC_FreshBooks::flush_memo();
			return ZCC_REST::pay( new WP_REST_Request( array( 'subject' => self::SAM, 'date_start' => '2026-02-01', 'date_end' => '2026-02-28' ) ) )->get_data();
		};
		$this->assertSame( array( '', 30.0 ), array( $ask( '' )['short'], $ask( '' )['paycheck']['total_pay'] ) );
		$this->assertStringContainsString( 'again in a minute', $ask( 'HTTP 503' )['short'] );
		$this->assertStringContainsString( 'more than 75 days', $ask( 'HTTP 403' )['short'] );
		$this->assertSame( 30.0, $ask( 'HTTP 503' )['paycheck']['total_pay'], 'what was read is counted' );
	}

	public function test_the_list_of_locked_months_is_the_payers(): void {
		$this->sale( 1, '2026-01-10', 'AL', 1000 );
		$this->sale( 2, '2026-02-10', 'AL', 500 );
		$GLOBALS['zdz_test_current_user'] = self::ADMIN;
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-01' );
		ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' );
		$m = ZCC_REST::locked( new WP_REST_Request( array( 'user_id' => self::ALEX ) ) )->get_data()['months'];
		$this->assertSame( array( array( 'February 2026', 0, 0.0 ), array( 'January 2026', 1, 100.0 ) ), array_map( static function ( $x ) { return array( $x['name'], $x['locked'], $x['commission'] ); }, $m ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		ZDZ_Capabilities::flush();
		$this->assertTrue( is_wp_error( ZCC_REST::locked( new WP_REST_Request( array( 'user_id' => self::ALEX ) ) ) ) );
	}

	public function test_under_the_invoice_sheet_stands_what_commission_holds(): void {
		$this->shared_month();
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'brand' => array( 'name' => 'Example Co' ), 'contact' => array( 'phone' => '555 0100', 'address' => array( 'street' => '1 Example Street', 'locality' => 'Sampletown', 'region' => 'ST', 'postal' => '00000' ) ) );
		ZDZ_Business_Profile::flush();
		ZCC_Statement::work_out( self::ALEX, '2026-02-01', '2026-02-28' );
		$a = ZCC_Invoice_View::answer( self::ADMIN, '1001', 'commission', self::ALEX );
		$r = $a['strip']['rows'][0];
		$this->assertSame( array( 'February 2026', 1000.0, 200.0, 800.0, 80.0, false ), array( $r['month'], $r['billed'], $r['costs'], $r['net'], $r['commission'], $r['locked'] ) );
		$this->assertSame( array( '1 Example Street', 'Sampletown, ST  00000', '555 0100' ), $a['doc']['business']['lines'] );
		$own = ZCC_Invoice_View::answer( self::ALEX, '1001', 'commission' )['strip'];
		$this->assertSame( array( 'month', 'billed', 'commission', 'part', 'lines' ), array_values( array_intersect( array( 'month', 'billed', 'costs', 'net', 'commission', 'part', 'locked', 'lines' ), array_keys( $own['rows'][0] ) ) ), 'their own, without the costs or the lock' );
		ZCC_Invoice_View::$read = static function () { throw new RuntimeException( 'down' ); };
		$a = ZCC_Invoice_View::answer( self::ADMIN, '1001', 'commission', self::ALEX );
		$this->assertSame( array( false, 80.0 ), array( $a['ok'], $a['strip']['commission'] ), 'also when the billing system does not answer' );
		$this->assertNull( ZCC_Invoice_View::answer( self::ADMIN, '1003', 'review' )['strip'] );
	}
}
