<?php
/**
 * Payments received by method: the sums, the words people use for a method, who may be told, and when the copy cannot say.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-copy-age.php';
require_once ZANA_DIR . 'includes/class-zana-billing-down.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';

final class ChatPayMethodsTest extends TestCase {

	protected function setUp(): void {
		zdz_test_ldg_reset();
		$pay = array();
		foreach ( array( array( '2026-06-02', 100.0, 'Check' ), array( '2026-06-03', 50.5, 'Visa' ), array( '2026-06-04', 49.5, 'MasterCard' ), array( '2026-06-05', 200.0, 'Bank Transfer' ), array( '2026-06-06', 75.0, 'Credit' ), array( '2026-05-06', 10.0, 'Cash' ), array( '2024-05-06', 1.0, '' ) ) as $i => $p ) {
			$pay[] = array( 'id' => $i + 1, 'invoice_id' => 1, 'd' => $p[0], 'amount' => $p[1], 'pay_type' => $p[2], 'vis_state' => 0 );
		}
		$pay[] = array( 'id' => 99, 'invoice_id' => 1, 'd' => '2026-06-02', 'amount' => 9999.0, 'pay_type' => 'Check', 'vis_state' => 1 );
		ZANA_Ledger_Figures::$rows  = function ( $kind ) use ( $pay ) { return 'payments' === $kind ? $pay : array(); };
		ZANA_Pay_Methods::$coverage = array( 'complete' => true, 'last_ok' => '2026-06-15 14:30:00', 'loaded_from' => 2024 );
		zdz_test_ldg_as( 'owner' );
	}

	protected function tearDown(): void {
		ZANA_Pay_Methods::$coverage = null;
		unset( $GLOBALS['zdz_test_options'][ ZANA_Pay_Methods::OPTION ] );
		zdz_test_ldg_reset();
	}

	private function said( string $q ): string {
		return (string) ZANA_Pay_Methods::route( $q, 7 );
	}

	public function test_by_method_adds_up_and_leaves_credits_apart(): void {
		$a = $this->said( 'Payments by method this month' );
		$this->assertStringContainsString( '**$400.00** in 4 payments', $a );
		$this->assertStringContainsString( '| Bank Transfer | $200.00 (50%) | 1 |', $a );
		$this->assertStringContainsString( '| Check | $100.00 (25%) | 1 |', $a, 'a deleted payment is not counted' );
		$this->assertStringContainsString( 'Not counted: 1 credit applied to invoices, $75.00', $a );
		$this->assertStringNotContainsString( '| Credit ', $a );
		$this->assertStringContainsString( '(no method written)', $this->said( 'payments by method all time' ) );
	}

	public function test_a_method_by_the_word_people_use(): void {
		$this->assertStringContainsString( '**$100.00 by card** in 2 payments (25% of $400.00 received)', $this->said( 'How much came in by card in June?' ) );
		$this->assertStringContainsString( '**2 payments by card**', $this->said( 'how many card payments did we get this month' ) );
		$this->assertStringContainsString( '**$100.00 by check**', $this->said( 'how much did customers pay by check this month' ) );
		$this->assertStringContainsString( 'No payment by cash is on file', $this->said( 'cash payments this month' ) );
	}

	public function test_a_business_names_its_methods(): void {
		$GLOBALS['zdz_test_options'][ ZANA_Pay_Methods::OPTION ] = ZANA_Pay_Methods::sanitize( "Quick pay = Bank Transfer\nnonsense\n = \nquick pay = Bank Transfer" );
		$this->assertSame( 'quick pay = Bank Transfer', $GLOBALS['zdz_test_options'][ ZANA_Pay_Methods::OPTION ] );
		$this->assertStringContainsString( '**$200.00 by quick pay**', $this->said( 'how much came in by quick pay this month' ) );
		$this->assertStringContainsString( '| quick pay (Bank Transfer) |', $this->said( 'payments by method this month' ) );
	}

	/** @dataProvider others */
	public function test_other_questions_are_left_alone( string $q ): void {
		$this->assertNull( ZANA_Pay_Methods::detect( $q ), $q );
	}

	public static function others(): array {
		$out = array();
		foreach ( array( 'how much did we pay in commissions this month', 'which invoices are paid', 'payments from Alex Example this month', 'where is the card reader', 'cash', 'how many jobs did we sell', 'payments by card in the first week of June or so', 'when do we pay our vendors' ) as $q ) {
			$out[ $q ] = array( $q );
		}
		return $out;
	}

	public function test_who_may_be_told_and_when_the_copy_may_say(): void {
		foreach ( array( 'sales', 'tech', 'kiosk', 'demo' ) as $who ) {
			zdz_test_ldg_as( $who );
			$this->assertSame( '', $this->said( 'payments by method this month' ), $who );
			$this->assertArrayNotHasKey( 'text', ZANA_Pay_Methods::data_context( array(), 'compare our payments this month with last month', 7 ), $who );
		}
		zdz_test_ldg_as( 'owner' );
		$this->assertStringContainsString( 'Check: $100.00 in 1', ZANA_Pay_Methods::data_context( array(), 'write a note about the payments this month', 7 )['text'] );
		ZANA_Pay_Methods::$coverage = array( 'complete' => false, 'last_ok' => '2026-06-15 14:30:00', 'loaded_from' => 2026 );
		$this->assertNotSame( '', $this->said( 'payments by method this month' ) );
		$this->assertSame( '', $this->said( 'payments by method in 2024' ), 'days the copy does not hold yet' );
		$this->assertSame( '', $this->said( 'payments by method all time' ) );
		ZANA_Pay_Methods::$coverage = array( 'complete' => true, 'last_ok' => '2026-06-15 02:30:00', 'loaded_from' => 2024 );
		$this->assertSame( '', $this->said( 'payments by method this month' ), 'an old copy' );
	}
}
