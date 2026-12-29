<?php
/**
 * One count for one question: over some hundred made-up invoices in every shape, each reader of Commission gives the
 * number of ZCC_Classifier::invoice_units(), on both date bases.
 *
 *   sold    the verb commission.units ('issued'), its months, and the home tiles (items.sold_counts)
 *   paid    the verb ('paid', and beside a sold count), its months, the company's piece tally, a piece worker's paycheck
 *
 * And each invoice alone gives its share: nothing is counted only because of what else is in the period.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
require_once __DIR__ . '/support/commission-random-invoices.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-items-sold.php';

final class CommissionOneCountTest extends TestCase {

	const FROM = '2026-03-01', TO = '2026-03-31';

	/** @var ZCC_Test_Billing */
	private $billing;

	protected function setUp(): void {
		$this->billing                    = ZCC_Test_World::set_up();
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$GLOBALS['zdz_test_options']['zdz_compensation_piece_rates']['gadget'] = array( 'rate' => 2, 'unit' => 'per_item' );
		ZCC_Items_Sold::$now              = strtotime( self::TO . ' 20:00:00 UTC' );
	}

	protected function tearDown(): void {
		ZCC_Items_Sold::$now = null;
		ZCC_Test_World::tear_down();
	}

	private static function sorted( array $counts ): array {
		ksort( $counts );
		return array_map( array( 'ZCC_Classifier', 'units_number' ), $counts );
	}

	/** The one rule over these invoices. */
	private static function rule( array $raws ): array {
		$sum = array();
		foreach ( $raws as $raw ) {
			foreach ( ZCC_Classifier::invoice_units( ZCC_FreshBooks::normalize_invoice( $raw )['lines'] )['units'] as $id => $n ) {
				$sum[ $id ] = ( $sum[ $id ] ?? 0 ) + $n;
			}
		}
		return self::sorted( $sum );
	}

	/** @param array $off What was paid off, which is what pay goes by; a job paid in part waits. */
	private function check( array $sold, array $paid, array $off, string $why ): void {
		ZCC_FreshBooks::flush_memo();
		$ask = array( 'date_start' => self::FROM, 'date_end' => self::TO );
		$t   = ZCC_ZANA_Bridge::unit_counts_for_zana( $ask + array( 'date_basis' => 'issued', 'also_paid' => true, 'parts' => array( array( 'from' => self::FROM, 'to' => self::TO ) ) ) );
		$this->assertSame( $sold, self::sorted( $t['counts'] ), 'sold: ' . $why );
		$this->assertSame( $sold, self::sorted( $t['parts'][0]['counts'] ), 'sold, as a part: ' . $why );
		$this->assertSame( $sold, self::sorted( ZCC_Items_Sold::refresh()['counts'] ), 'the home tiles: ' . $why );
		$this->assertSame( $paid, self::sorted( $t['paid_basis']['counts'] ), 'paid, beside it: ' . $why );
		$this->assertSame( $paid, self::sorted( $t['paid_basis']['parts'][0]['counts'] ), 'paid, as a part: ' . $why );
		$this->assertSame( $paid, self::sorted( ZCC_ZANA_Bridge::unit_counts_for_zana( $ask )['counts'] ), 'paid: ' . $why );
		$this->assertSame( $paid, self::sorted( ZCC_Installer_Pay::count_units( 'ALL', self::FROM, self::TO )['counts'] ), 'the tally: ' . $why );
		$pay = ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO );
		$all = $pay['counts'];
		foreach ( $pay['withheld'] as $id => $n ) {   // the words of a line and its quantity say two numbers: these pieces are counted, and wait
			$all[ $id ] = ( $all[ $id ] ?? 0 ) + $n;
		}
		$this->assertSame( $off, self::sorted( $all ), 'the paycheck, with what waits: ' . $why );
	}

	public function test_every_reader_gives_the_one_number(): void {
		$all = ZCC_Random_Invoices::make( 500, 21, '2026-02-01', 90 );
		$this->billing->put( ...$all );
		$in   = static function ( string $d ): bool { return $d >= self::FROM && $d <= self::TO; };
		$sold = array_filter( $all, static function ( $i ) use ( $in ) { return 1 !== $i['vis_state'] && 1 !== $i['status'] && $in( $i['create_date'] ); } );
		$paid = array_filter( $all, static function ( $i ) use ( $in ) { return 1 !== $i['vis_state'] && in_array( $i['v3_status'], array( 'paid', 'auto-paid', 'partial' ), true ) && $in( $i['date_paid'] ?: $i['create_date'] ); } );
		$this->assertGreaterThan( 80, count( $sold ) );
		$this->assertGreaterThan( 80, count( $paid ) );
		$off = array_filter( $paid, static function ( $i ) { return 'partial' !== $i['v3_status']; } );
		$this->assertLessThan( count( $paid ), count( $off ) );
		$this->check( self::rule( $sold ), self::rule( $paid ), self::rule( $off ), 'the month' );
		$sum = self::rule( $sold );
		$this->assertSame( array( 'gadget', 'widget-a', 'widget-b' ), array_keys( $sum ) );
	}

	public function test_each_invoice_alone(): void {
		foreach ( ZCC_Random_Invoices::make( 220, 22, self::FROM, 28 ) as $inv ) {
			$inv = array( 'v3_status' => 'paid', 'status' => 4, 'vis_state' => 0, 'date_paid' => $inv['create_date'] ) + $inv;
			$this->billing->docs = array( 1 => $inv );
			$one = self::rule( array( $inv ) );
			$this->check( $one, $one, $one, json_encode( array_map( static function ( $l ) { return array( $l['name'], $l['description'], $l['qty'], $l['amount']['amount'] ); }, $inv['lines'] ) ) );
		}
	}

	/** An invoice that was made and never sent is no sale, on the home tiles as in the chat; nor is one dated later this month yet. */
	public function test_the_home_tiles_call_sold_what_the_chat_calls_sold(): void {
		ZCC_Items_Sold::$now = strtotime( '2026-03-15 12:00:00 UTC' );
		$line = array( array( 'Widget A', '', 2, 600 ) );
		$this->billing->put(
			ZCC_Test_Billing::invoice( 1, '2026-03-03', array( 'v3_status' => 'sent', 'status' => 2, 'lines' => $line ) ),
			ZCC_Test_Billing::invoice( 2, '2026-03-04', array( 'v3_status' => 'created', 'status' => 1, 'lines' => $line ) ),
			ZCC_Test_Billing::invoice( 3, '2026-03-20', array( 'v3_status' => 'sent', 'status' => 2, 'lines' => $line ) )
		);
		$s = ZCC_Items_Sold::refresh();
		$this->assertSame( array( array( 'widget-a' => 2 ), 1 ), array( $s['counts'], $s['invoices'] ) );
		$this->assertSame( array( 'widget-a' => 2 ), ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => '2026-03-01', 'date_end' => '2026-03-15', 'date_basis' => 'issued' ) )['counts'] );
		ZCC_Items_Sold::$now = strtotime( '2026-03-20 12:00:00 UTC' );
		ZCC_FreshBooks::flush_memo();
		$this->assertSame( array( 'widget-a' => 4 ), ZCC_Items_Sold::refresh()['counts'], 'from its day on' );
	}
}
