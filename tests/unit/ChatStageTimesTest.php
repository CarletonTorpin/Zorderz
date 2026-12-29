<?php
/**
 * How long the steps from an estimate to its payment take, and how the copy comes to hold the days it needs.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-copy-age.php';
require_once ZANA_DIR . 'includes/class-zana-billing-down.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';

final class ChatStageTimesTest extends TestCase {

	protected function setUp(): void {
		zdz_test_ldg_reset();
		ZANA_Stage_Times::$held = true;
		ZANA_Stage_Times::$docs = function () {
			return array(
				'estimates' => array(
					array( 'id' => 1, 'made' => '2026-01-01', 'accepted' => '2026-01-05' ),   // two invoices, both paid
					array( 'id' => 2, 'made' => '2026-02-01', 'accepted' => '2026-02-03' ),   // two invoices, one open
					array( 'id' => 3, 'made' => '2026-03-10', 'accepted' => '2026-03-01' ),   // a date typed later: no step
					array( 'id' => 4, 'made' => '2025-05-01', 'accepted' => '2025-05-11' ),
					array( 'id' => 5, 'made' => '2026-04-01', 'accepted' => null ),
				),
				'invoices'  => array(
					array( 'estimate_id' => 1, 'issued' => '2026-01-10', 'paid' => '2026-01-20' ),
					array( 'estimate_id' => 1, 'issued' => '2026-01-07', 'paid' => '2026-02-04' ),
					array( 'estimate_id' => 2, 'issued' => '2026-02-05', 'paid' => '2026-02-06' ),
					array( 'estimate_id' => 2, 'issued' => '2026-02-07', 'paid' => null ),
					array( 'estimate_id' => 0, 'issued' => '2026-02-01', 'paid' => '2026-02-01' ),
				),
			);
		};
		zdz_test_ldg_as( 'owner' );
	}

	protected function tearDown(): void {
		ZANA_Stage_Times::$held = null;
		ZANA_Stage_Times::$docs = null;
		zdz_test_ldg_reset();
	}

	public function test_each_step_is_measured_on_its_own_documents(): void {
		$f = ZANA_Stage_Times::in_period( ZANA_Stage_Times::steps(), array( '2026-01-01', '2026-06-15', '' ) );
		$this->assertSame( array( 2, 3.0 ), array( $f['made_accepted']['n'], (float) $f['made_accepted']['avg'] ), '4 and 2 days; the one typed later left out' );
		$this->assertSame( array( 2, 2.0 ), array( $f['accepted_invoiced']['n'], (float) $f['accepted_invoiced']['avg'] ), 'to the first invoice made from it' );
		$this->assertSame( array( 4, 9.75 ), array( $f['invoiced_paid']['n'], $f['invoiced_paid']['avg'] ), '10, 28, 1, and 0 days' );
		$this->assertSame( array( 1, 30.0 ), array( $f['accepted_paid']['n'], (float) $f['accepted_paid']['avg'] ), 'to the last invoice paid; none while one is open' );
		$this->assertSame( array( 1, 34.0 ), array( $f['made_paid']['n'], (float) $f['made_paid']['avg'] ) );
	}

	public function test_the_answer(): void {
		$a = (string) ZANA_Stage_Times::route( 'How long does it take from estimate to payment this year?', 7 );
		$this->assertStringContainsString( '| Estimate made to accepted | 3 days | 3 days | 2 |', $a );
		$this->assertStringContainsString( 'keeps no day on which the work was done', $a );
		$a = (string) ZANA_Stage_Times::route( 'average days to close by year', 7 );
		$this->assertStringContainsString( '| 2025 | 10 days (1) |', $a );
		$a = (string) ZANA_Stage_Times::route( 'days from estimate to acceptance 2026 vs 2025', 7 );
		$this->assertStringContainsString( '3 days (2) | 10 days (1)', $a );
		ZANA_Stage_Times::$held = false;
		$this->assertStringContainsString( 'still being read', (string) ZANA_Stage_Times::route( 'How long does it take from estimate to payment?', 7 ) );
	}

	/** @dataProvider questions */
	public function test_which_questions( string $q, bool $asks, bool $whole ): void {
		$this->assertSame( $asks, ZANA_Stage_Times::asks( $q ), $q );
		$this->assertSame( $whole, null !== ZANA_Stage_Times::detect( $q ), $q );
	}

	public static function questions(): array {
		$out = array();
		foreach ( array(
			array( 'How long do estimates take to be accepted?', true, true ),
			array( 'What is our sales cycle?', true, true ),
			array( 'when do quotes turn into invoices', true, true ),
			array( 'average time from estimate to payment for Alex Example', true, false ),
			array( 'time between acceptance and installation', false, false ),
			array( 'revenue by month', false, false ),
			array( 'how many estimates were accepted this year', false, false ),
			array( 'how long has Example Co been a customer', false, false ),
		) as $r ) {
			$out[ $r[0] ] = $r;
		}
		return $out;
	}

	public function test_only_for_company_rights_and_the_model_is_told_the_same(): void {
		foreach ( array( 'sales', 'tech', 'kiosk', 'demo' ) as $who ) {
			zdz_test_ldg_as( $who );
			$this->assertNull( ZANA_Stage_Times::route( 'What is our sales cycle?', 7 ), $who );
			$this->assertArrayNotHasKey( 'text', ZANA_Stage_Times::data_context( array(), 'What is our sales cycle?', 7 ), $who );
		}
		zdz_test_ldg_as( 'owner' );
		$d = ZANA_Stage_Times::data_context( array(), 'average time from estimate to payment for Alex Example, and why?', 7 );
		$this->assertStringContainsString( '- Estimate made to paid in full: average 34 days', $d['text'] );
		$this->assertTrue( $d['records'] );
	}

	/* ─────────────────────────── the copy ─────────────────────────── */

	public function test_the_copy_keeps_the_days_and_reads_older_documents_again_once(): void {
		ZANA_Stage_Times::$held = null;
		$this->assertSame( '2026-02-03', ZANA_Ledger::estimate_row( array( 'estimateid' => 2, 'create_date' => '2026-02-01', 'accepted_date' => '2026-02-03 10:00:00' ) )['accepted_date'] );
		$this->assertNull( ZANA_Ledger::estimate_row( array( 'estimateid' => 2, 'create_date' => '2026-02-01' ) )['accepted_date'] );
		$this->assertSame( 12, ZANA_Ledger::invoice_row( array( 'invoiceid' => 1, 'estimateid' => '12', 'create_date' => '2026-02-01' ) )['estimate_id'] );

		$fb                     = new ZDZ_Test_Ldg_FB();
		$fb->docs['invoices']   = array( array( 'invoiceid' => 1, 'estimateid' => 5, 'create_date' => '2026-02-01', 'amount' => array( 'amount' => '10' ), 'status' => 2, 'lines' => array(), 'updated' => '2026-02-01 00:00:00' ) );
		$fb->docs['estimates']  = array( array( 'estimateid' => 5, 'create_date' => '2026-01-01', 'accepted_date' => '2026-01-09', 'amount' => array( 'amount' => '10' ), 'ui_status' => 'accepted', 'lines' => array(), 'updated' => '2026-02-01 00:00:00' ) );
		ZANA_Ledger::$fb        = $fb;
		ZANA_Ledger::sync( 25 );
		$s = ZANA_Ledger::state();
		$this->assertTrue( $s['invoices']['done'] && $s['estimates']['done'] );
		$this->assertFalse( ZANA_Ledger::stages_pending( $s ), 'a history read whole by this version has them' );

		// a copy made before it kept them
		foreach ( array( 'invoices', 'estimates' ) as $k ) {
			$s[ $k ]['stages_v'] = '';
		}
		$GLOBALS['zdz_test_options'][ ZANA_Ledger::STATE_OPTION ]     = $s;
		ZANA_Ledger::$store->rows['estimates'][5]['accepted_date']    = null;
		ZANA_Ledger::$store->rows['invoices'][1]['estimate_id']       = 0;
		$this->assertTrue( ZANA_Ledger::stages_pending( ZANA_Ledger::state() ) );
		$this->assertFalse( ZANA_Ledger::relabel_pending( ZANA_Ledger::state() ), 'the labels are as good as they were: nothing else waits' );
		$this->assertFalse( ZANA_Ledger::coverage()['estimates']['stages'] );
		$calls = count( $fb->calls );
		ZANA_Ledger::sync( 25 );
		$this->assertSame( '2026-01-09', ZANA_Ledger::$store->rows['estimates'][5]['accepted_date'] );
		$this->assertSame( 5, ZANA_Ledger::$store->rows['invoices'][1]['estimate_id'] );
		$this->assertTrue( ZANA_Ledger::coverage()['estimates']['stages'] && ZANA_Ledger::coverage()['invoices']['stages'] );
		$walk  = count( $fb->calls ) - $calls;
		$calls = count( $fb->calls );
		ZANA_Ledger::sync( 25 );
		$this->assertLessThan( $walk, count( $fb->calls ) - $calls, 'once: the next pass reads only what changed' );
	}
}
