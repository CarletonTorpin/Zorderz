<?php
/**
 * The two lists Prep reads from the billing system (ZPREP_Billing): what a row carries while jobs are checked against it, how
 * far back it looks, and an empty list the billing system did not answer for, which is not "nothing there".
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class PrepBillingListsTest extends TestCase {

	/** @var array */
	private static $seen;

	public static function setUpBeforeClass(): void {
		$out        = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/support/prep-billing-lists-run.php' ) . ' 2>&1' );
		self::$seen = json_decode( (string) $out, true ) ?? array( 'said' => $out );
	}

	public function test_with_the_check_off_the_lists_are_what_they_were(): void {
		$this->assertArrayHasKey( 'off', self::$seen, (string) ( self::$seen['said'] ?? '' ) );
		$c = self::$seen['off'];
		$this->assertSame( array( array( '1001' ), array( '51001' ), array( 'none', 'none' ), true, 2 ), array_values( $c['read'] ), 'one page of each, and no counts on a row' );
		$this->assertSame( $c['read'], $c['kept'], 'kept for a minute' );
	}

	public function test_while_jobs_are_checked_each_row_carries_its_pieces_and_the_look_back_is_longer(): void {
		$c = self::$seen['on'];
		$this->assertSame( array( '1001', '1002', '1003' ), $c['read']['estimates'], 'three pages at most' );
		$this->assertSame( array( 'total' => 2, 'types' => array( 'side' => 2 ), 'bundle' => false ), $c['read']['pieces'][0] );
		$this->assertCount( 4, $c['paths'] );
		$this->assertStringContainsString( 'page=3', $c['paths'][2] );
		$this->assertSame( $c['read'], $c['kept'] );
	}

	public function test_a_list_that_was_not_answered_for_says_so_also_when_it_is_read_again(): void {
		foreach ( array( 'an error', 'half read', 'silence' ) as $case ) {
			$this->assertFalse( self::$seen[ $case ]['read']['answered'], $case );
			$this->assertFalse( self::$seen[ $case ]['kept']['answered'], $case . ', from what was kept' );
			$this->assertSame( self::$seen[ $case ]['read']['asked'], self::$seen[ $case ]['kept']['asked'], 'and it is not asked again at once' );
		}
		$this->assertTrue( self::$seen['after']['kept']['answered'], 'until it answers' );
	}

	public function test_an_estimate_names_every_invoice_made_from_it_also_after_a_paid_one(): void {
		$this->assertSame( array(
			array( 'billed', array( 'auto-paid', 'sent' ) ), // paid from a saved card, and one still open: not paid in full
			array( 'billed', array( 'draft', 'autopaid', 'draft' ) ),
			array( 'ready', array( 'draft' ) ),
			array( 'ready', array() ),
		), self::$seen['linked'] ?? null );
	}
}
