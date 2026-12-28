<?php
/**
 * One count, split by date: `parts` of the verb commission.units.
 *
 *   - Each month's number is the one the month has when it is asked for by itself, on either date basis, from the billing
 *     system or from the copy; the parts of a period add up to its total.
 *   - Nothing more is read for them, and without `parts` an answer is what it was, to the byte.
 *   - All or nothing: a part that is no part of the period, or one that cannot be counted, and there are none. The total
 *     never depends on it.
 *   - `undated` holds what no month holds.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
require_once __DIR__ . '/support/commission-random-invoices.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-coverage.php';

final class CommissionCountPartsTest extends TestCase {

	const FROM = '2025-10-01', TO = '2026-04-30';
	const BOTH = array( 'date_start' => self::FROM, 'date_end' => self::TO, 'date_basis' => 'issued', 'also_paid' => true );

	/** @var ZCC_Test_Billing */
	private $billing;

	private function site( string $switch ): void {
		list( $this->billing ) = ZCC_Test_Copy::set_up( $switch );
		$GLOBALS['zdz_test_filters']['zcc_payment_lookback_days'] = static function () { return 400; };   // a month asked alone looks as far back as the whole period does
	}

	protected function setUp(): void {
		$this->site( 'off' );
	}

	protected function tearDown(): void {
		ZCC_Test_Copy::tear_down();
	}

	private static function ask( array $payload ): array {
		return ZCC_ZANA_Bridge::unit_counts_for_zana( $payload );
	}

	private static function months(): array {
		$out = array();
		foreach ( array( '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04' ) as $m ) {
			$out[] = array( 'from' => $m . '-01', 'to' => gmdate( 'Y-m-t', strtotime( $m . '-01' ) ) );
		}
		return $out;
	}

	/** A paid month holds an invoice paid later than the look-back: said, because that month asked alone does not find it. */
	public function test_a_paid_month_that_can_differ_from_itself_asked_alone_is_said(): void {
		unset( $GLOBALS['zdz_test_filters']['zcc_payment_lookback_days'] );
		$this->billing->docs = array();
		$put = function ( int $id, string $made, string $paid, string $item ): void {
			$this->billing->put( ZCC_Test_Billing::invoice( $id, $made, array( 'date_paid' => $paid, 'lines' => array( array( $item . ' (AL)', '', 2, 200 ) ) ) ) );
			ZCC_FreshBooks::flush_memo();
		};
		$april = array( 'date_start' => '2026-04-01', 'date_end' => '2026-04-30' );
		$ask   = static function ( array $more = array() ): array { return self::ask( $more + array( 'parts' => self::months() ) + self::BOTH ); };
		$put( 1, '2026-02-10', '2026-04-20', 'Widget A' );   // 50 days before April: April asked alone finds it
		$t = $ask();
		$this->assertArrayNotHasKey( 'parts_note', $t['paid_basis'], 'every month is as it is asked alone' );
		$put( 2, '2026-01-10', '2026-04-20', 'Widget A' );
		$t = $ask();
		$this->assertSame( array( 4, 2, 'paid_longer_look_back' ), array( $t['paid_basis']['parts'][6]['units_total'], self::ask( $april )['units_total'], $t['paid_basis']['parts_note'] ) );
		$this->assertArrayNotHasKey( 'parts_note', $t, 'what was sold goes by the invoice date: nothing is looked back for' );
		$this->assertArrayNotHasKey( 'parts_note', $ask( array( 'parts' => array() ) )['paid_basis'] );
		ZCC_FreshBooks::flush_memo();
		$this->assertSame( 'paid_longer_look_back', $ask( array( 'date_basis' => 'paid' ) )['parts_note'], 'the paid count asked for by itself' );
		ZCC_FreshBooks::flush_memo();
		$this->assertArrayNotHasKey( 'parts_note', $ask( array( 'date_basis' => 'paid', 'kinds' => 'widget-b' ) ), 'none of those asked for is on it' );
	}

	private static function bare( array $r ): array {
		unset( $r['parts'], $r['undated'], $r['paid_basis']['parts'], $r['paid_basis']['undated'] );
		return $r;
	}

	/** What a part must say, out of the answer of the same span asked for by itself. */
	private static function own( array $r ): array {
		return array_intersect_key( $r, array_flip( array( 'date_basis', 'counts', 'units_total', 'job_count', 'unclassified_lines', 'unclassified_amount', 'returned', 'returned_more', 'booked_as_money', 'message' ) ) );
	}

	/** Every month against itself, asked alone; and the sums. */
	private function check_months(): void {
		$t = self::ask( self::BOTH + array( 'parts' => self::months() ) );
		$this->assertTrue( $t['success'] );
		$this->assertSame( array( 7, 7 ), array( count( $t['parts'] ), count( $t['paid_basis']['parts'] ) ) );
		$this->assertArrayNotHasKey( 'undated', $t, 'an invoice without its date is not sold in any month' );
		$sum = array( array(), array() );
		foreach ( self::months() as $i => $m ) {
			ZCC_FreshBooks::flush_memo();
			$one = self::ask( array( 'date_start' => $m['from'], 'date_end' => $m['to'] ) + self::BOTH );
			$this->assertSame( $m + self::own( $one ), $t['parts'][ $i ], 'sold in ' . $m['from'] );
			$this->assertSame( $m + self::own( $one['paid_basis'] ), $t['paid_basis']['parts'][ $i ], 'paid in ' . $m['from'] );
			foreach ( array( $t['parts'][ $i ], $t['paid_basis']['parts'][ $i ] ) as $k => $p ) {
				foreach ( $p['counts'] as $id => $n ) {
					$sum[ $k ][ $id ] = ( $sum[ $k ][ $id ] ?? 0 ) + $n;
				}
			}
		}
		$this->assertEquals( $t['counts'], $sum[0], 'the sold months add up to the total' );
		$this->assertEquals( $t['paid_basis']['counts'], $sum[1], 'the paid months too' );
		$this->assertGreaterThan( 100, $t['units_total'] );
	}

	public function test_each_month_is_the_month_asked_alone_and_the_months_add_up(): void {
		$this->billing->put( ...ZCC_Random_Invoices::make( 300, 11, self::FROM, 210 ) );
		$this->check_months();
	}

	public function test_from_the_copy_too(): void {
		$this->site( 'on' );
		$this->billing->put( ...ZCC_Random_Invoices::make( 300, 12, self::FROM, 210 ) );
		ZCC_Test_Copy::walk();
		$this->billing->fail = 'down';
		$this->check_months();
		$this->assertSame( 'copy', self::ask( self::BOTH )['source'] );
	}

	public function test_nothing_more_is_read_and_nothing_else_changes(): void {
		$this->billing->put( ...ZCC_Random_Invoices::make( 250, 13, self::FROM, 210 ) );
		$plain                = self::ask( self::BOTH );
		$asked                = $this->billing->asked;
		$this->billing->asked = array();
		ZCC_FreshBooks::flush_memo();
		$with = self::ask( self::BOTH + array( 'parts' => self::months() ) );
		$this->assertSame( $asked, $this->billing->asked );
		$this->assertSame( $plain, self::bare( $with ), 'beside the parts the answer is the same, key for key' );
		foreach ( array( null, array(), 'all', array( 'from' => self::FROM, 'to' => self::TO ) ) as $none ) {
			$this->assertSame( json_encode( $plain ), json_encode( self::ask( self::BOTH + array( 'parts' => $none ) ) ) );
		}
	}

	public function test_parts_may_overlap_and_keep_their_order(): void {
		ZCC_Test_World::january( $this->billing );
		$jan = array( 'from' => '2026-01-01', 'to' => '2026-01-31' );
		$p   = self::ask( array( 'date_start' => '2025-12-01', 'date_end' => '2026-02-28', 'parts' => array( array( 'from' => '2026-02-01', 'to' => '2026-02-28' ), $jan, array( 'from' => '2025-12-01', 'to' => '2026-02-28' ), $jan ) ) );
		$this->assertSame( array( 2, 15, 17, 15 ), array_column( $p['parts'], 'units_total' ) );
		$this->assertSame( array( 17, 'paid' ), array( $p['units_total'], $p['date_basis'] ) );
		$this->assertSame( '15 units across 7 jobs in 2026-01-01 to 2026-01-31. 1 line needs a look and is not counted.', $p['parts'][1]['message'] );
	}

	public function test_what_has_no_date_to_go_by_is_in_no_month(): void {
		$line = array( array( 'Widget A', '', 2, 600 ) );
		$this->billing->put( ZCC_Test_Billing::invoice( 1, '2026-01-10', array( 'date_paid' => '2026-02-03', 'lines' => $line ) ), ZCC_Test_Billing::invoice( 2, '2026-01-12', array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 100, 'lines' => $line ) ) );
		$ask = array( 'date_start' => '2026-01-01', 'date_end' => '2026-02-28', 'date_basis' => 'issued', 'also_paid' => true, 'parts' => array( array( 'from' => '2026-01-01', 'to' => '2026-01-31' ), array( 'from' => '2026-02-01', 'to' => '2026-02-28' ) ) );
		$t   = self::ask( $ask );
		$this->assertSame( array( 4, 0 ), array_column( $t['parts'], 'units_total' ) );
		$this->assertSame( array( 2, 2 ), array_column( $t['paid_basis']['parts'], 'units_total' ), 'no paid date: its invoice date, as when the month is asked for alone' );
		$this->assertArrayNotHasKey( 'undated', $t['paid_basis'] );

		// one whose invoice has no date either
		ZCC_FreshBooks::$client = new class( $this->billing ) {
			private $b;
			public function __construct( $b ) { $this->b = $b; }
			public function get_invoices( array $p ) {
				$r = $this->b->get_invoices( $p );
				$r['response']['result']['invoices'][] = array( 'create_date' => '', 'date_paid' => '' ) + ZCC_Test_Billing::invoice( 3, '2026-01-20', array( 'v3_status' => 'partial', 'lines' => array( array( 'Widget A', '', 5, 900 ) ) ) );
				return $r;
			}
		};
		ZCC_FreshBooks::flush_memo();
		$t = self::ask( $ask )['paid_basis'];
		$this->assertSame( array( 9, array( 2, 2 ), 5 ), array( $t['units_total'], array_column( $t['parts'], 'units_total' ), $t['undated']['units_total'] ) );
		$this->assertArrayNotHasKey( 'from', $t['undated'] );
	}

	public function test_all_or_nothing(): void {
		ZCC_Test_World::january( $this->billing );
		$ask  = array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31' );
		$week = array( 'from' => '2026-01-01', 'to' => '2026-01-07' );
		foreach ( array(
			'before the period' => array( 'from' => '2025-12-31', 'to' => '2026-01-07' ), 'after it' => array( 'from' => '2026-01-20', 'to' => '2026-02-01' ), 'the wrong way round' => array( 'from' => '2026-01-07', 'to' => '2026-01-01' ),
			'no day' => array( 'from' => '2026-01-01', 'to' => '2026-01-32' ), 'half of one' => array( 'from' => '2026-01-01' ), 'a word' => 'January', 'a list' => array( 'from' => array( '2026-01-01' ), 'to' => '2026-01-07' ), 'a stray space' => array( 'from' => ' 2026-01-01', 'to' => '2026-01-07' ),
		) as $why => $bad ) {
			$t = self::ask( $ask + array( 'parts' => array( $week, $bad ) ) );
			$this->assertSame( array( true, 15, false ), array( $t['success'], $t['units_total'], isset( $t['parts'] ) ), $why );
		}
		$this->assertCount( 120, self::ask( $ask + array( 'parts' => array_fill( 0, 120, $week ) ) )['parts'] );
		$this->assertArrayNotHasKey( 'parts', self::ask( $ask + array( 'parts' => array_fill( 0, 121, $week ) ) ) );
	}

	public function test_a_failed_read_has_no_parts(): void {
		$this->billing->fail = 'no_list';
		$t = self::ask( self::BOTH + array( 'parts' => self::months() ) );
		$this->assertSame( array( false, true, false ), array( $t['success'], $t['fetch_failed'], isset( $t['parts'] ) ) );
	}

	public function test_the_shared_device_gets_none(): void {
		$t = self::ask( self::BOTH + array( 'is_kiosk' => true, 'parts' => self::months() ) );
		$this->assertSame( array( true, false, array() ), array( $t['denied'], isset( $t['parts'] ), $this->billing->asked ) );
	}

	public function test_the_checks_compare_the_count_and_not_its_parts(): void {
		$this->site( 'shadow' );
		ZCC_Test_Copy::trusted( $this->billing );
		$ask = array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31', 'date_basis' => 'issued', 'also_paid' => true, 'parts' => array( array( 'from' => '2026-01-01', 'to' => '2026-01-15' ) ) );
		$this->assertCount( 1, self::ask( $ask )['paid_basis']['parts'] );
		$this->assertSame( array( 'commission.units' => 'same' ), ZCC_Copy_Check::run_queued() );
	}
}
