<?php
/**
 * The chat's answer to "which finished jobs have no invoice?": what it says of each state the Jobs app gives, what it never
 * says when the copy of the billing system is behind, what it leaves for the company view, and who gets none of it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}

final class LedgerFinishedJobsTest extends TestCase {

	const ASK = 'which jobs are done but not invoiced';

	protected function setUp(): void {
		zdz_test_ldg_reset();
		zdz_test_ldg_as( 'owner' );
		ZANA_Billing_Gaps::$deleted = function () { return array(); };
		$this->accepted( array() );
	}

	protected function tearDown(): void {
		ZANA_Billing_Gaps::$jobs          = null;
		ZANA_Billing_Gaps::$deleted       = null;
		ZANA_Billing_Gaps::$estimates     = null;
		ZANA_Billing_Gaps::$customer_docs = null;
		ZANA_Billing_Gaps::$visits        = null;
		ZANA_Billing_Gaps::$places        = null;
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'] );
	}

	/** The copy of the billing system was read whole this many minutes ago. */
	private function copy( int $minutes ): void {
		$at = gmdate( 'Y-m-d H:i:s', (int) ZANA_Billing_Gaps::$now - 60 * $minutes );
		$GLOBALS['zdz_test_options']['zana_ledger_state'] = array( 'invoices' => array( 'done' => 1, 'last_ok' => $at ), 'estimates' => array( 'done' => 1, 'last_ok' => $at ) );
	}

	private static function line( string $state, array $more = array() ): array {
		return array_merge( array( 'customer' => 'Alex Reed', 'code' => 'P-1', 'kinds' => array( 'Lamps' ), 'done' => '2026-06-10 10:00:00', 'open_parts' => 0, 'estimate' => '2001', 'invoice' => '', 'state' => $state, 'est_gone' => false ), $more );
	}

	private function jobs( array $groups, array $more = array() ): void {
		$r = array_merge( array( 'success' => true, 'scanned' => count( $groups ), 'truncated' => false, 'hidden' => 0, 'as_of' => gmdate( 'Y-m-d H:i:s', (int) ZANA_Billing_Gaps::$now - 1200 ), 'groups' => $groups ), $more );
		ZANA_Billing_Gaps::$jobs = function () use ( $r ) { return $r; };
	}

	/** Accepted estimates that were never invoiced: [ id, customer, day, amount ], and what the calendar answers for them. */
	private function accepted( array $rows, $visits = null, array $invoices = array() ): void {
		$rows = array_map( static function ( $r ) {
			return array( 'estimate_id' => $r[0], 'estimate_number' => (string) ( 3000 + $r[0] ), 'customer_id' => $r[0], 'customer_name' => $r[1], 'city' => 'Springfield', 'est_date' => $r[2], 'accepted_date' => null, 'amount' => $r[3], 'rep_code' => 'AL', 'vis_state' => 0 );
		}, $rows );
		$this->asked                      = array();
		ZANA_Billing_Gaps::$estimates     = function ( $from, $to, $codes ) use ( $rows ) { $this->asked['codes'] = $codes; return $rows; };
		ZANA_Billing_Gaps::$customer_docs = function () use ( $invoices ) { return array( 'invoices' => $invoices, 'linked' => array() ); };
		ZANA_Billing_Gaps::$places        = function () { return array( '1' => array( 'street' => '12 Sample St', 'city' => 'Springfield', 'accepted' => '2026-04-20' ) ); };
		ZANA_Billing_Gaps::$visits        = function ( $from, $wanted ) use ( $visits ) { $this->asked += array( 'from' => $from, 'wanted' => $wanted ); return $visits; };
	}

	/** @var array what the calendar was asked */
	private $asked = array();

	public function test_accepted_work_that_the_calendar_says_was_visited(): void {
		$this->copy( 20 );
		$this->jobs( array( self::line( 'none', array( 'estimate' => '3009' ) ) ) );
		$this->accepted(
			array( array( 1, 'Robin Lee', '2026-04-10', 400 ), array( 2, 'Casey Example', '2026-04-12', 90 ), array( 3, '', '2026-04-14', 10 ), array( 4, 'Billed Later', '2026-04-01', 50 ), array( 9, 'Alex Reed', '2026-04-01', 50 ) ),
			array( 'success' => true, 'cut' => false, 'matches' => array( '0' => array( 'count' => 3, 'day' => '2026-05-04', 'title' => 'Deliver [lamps](x)', 'why' => 'address' ) ), 'nothing' => array( '2' ) ),
			array( 4 => array( array( '2026-04-20', 50 ) ), 2 => array( array( '2025-11-02', 80 ) ) )
		);
		$a = ZANA_Billing_Gaps::jobs_answer( 7, self::ASK );
		$this->assertStringContainsString( '**Accepted and visited since, but not invoiced: 1**', $a );
		$this->assertStringContainsString( "- **Robin Lee** \u{00b7} estimate #3001 of Apr 10, 2026 \u{00b7} $400.00 \u{00b7} visited May 4, 2026 (Deliver lamps(x)), found by the address, 2 more visits", $a );
		$this->assertStringContainsString( '**Accepted, not invoiced, and no visit found: 2**', $a );
		$this->assertStringContainsString( 'last invoiced Nov 2, 2025', $a );
		$this->assertStringContainsString( 'no earlier invoice' . " \u{00b7} " . 'no street or name to look for', $a );
		$this->assertStringNotContainsString( 'Billed Later', $a, 'the customer was invoiced since' );
		$this->assertSame( 1, substr_count( $a, 'Alex Reed' ), 'the finished job names that estimate already' );
		$this->assertStringContainsString( 'as far as you can see it', $a );
		$this->assertSame( array( 'key' => '0', 'name' => 'Robin Lee', 'street' => '12 Sample St', 'city' => 'Springfield', 'after' => '2026-04-20' ), $this->asked['wanted'][0], 'the day it was accepted here, when that is later' );
		$this->assertSame( array( '2026-04-12', array() ), array( $this->asked['from'], $this->asked['codes'] ) );
	}

	public function test_who_is_told_of_visited_work_and_when_nothing_is_said(): void {
		$one = array( array( 1, 'Robin Lee', '2026-04-10', 400 ) );
		$yes = array( 'success' => true, 'cut' => true, 'matches' => array( '0' => array( 'count' => 1, 'day' => '2026-05-04', 'title' => '', 'why' => 'name' ) ), 'nothing' => array() );
		$this->copy( 20 );
		$this->jobs( array( self::line( 'invoiced' ) ) );
		$this->accepted( $one, $yes );
		zdz_test_ldg_as( 'sales' );
		$a = ZANA_Billing_Gaps::jobs_answer( 7, self::ASK );
		$this->assertStringContainsString( 'visited May 4, 2026, found by the name', $a );
		$this->assertStringContainsString( 'Only the newest appointments were read', $a );
		$this->assertNotSame( array(), $this->asked['codes'], 'a salesperson: their own codes only' );
		zdz_test_ldg_as( 'owner' );
		foreach ( array( null, array( 'success' => false ), array( 'success' => true, 'denied' => true ) ) as $no ) {
			$this->accepted( $one, $no );
			$a = ZANA_Billing_Gaps::jobs_answer( 7, self::ASK );
			$this->assertStringNotContainsString( 'Robin Lee', $a, 'without a calendar nobody can say who was visited' );
			$this->assertStringContainsString( 'ask which accepted estimates were never invoiced', $a );
		}
		$this->accepted( $one, $yes );
		$this->copy( 300 );
		$this->assertStringNotContainsString( 'Robin Lee', ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ), 'an old copy never says that there is no invoice' );
		$this->copy( 20 );
		$this->assertStringNotContainsString( 'Robin Lee', ZANA_Billing_Gaps::jobs_answer( 7, 'which completed jobs had their invoice deleted', 'deleted' ) );
		ZANA_Billing_Gaps::$jobs = function () { return array( 'success' => false, 'reason' => 'unknown' ); };
		$this->assertStringContainsString( 'Robin Lee', ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ), 'a site without the Jobs app has a calendar' );
		$this->jobs( array( self::line( 'invoiced' ) ) );
		zdz_test_ldg_as( 'tech' );
		$a = ZANA_Billing_Gaps::jobs_answer( 7, self::ASK );
		$this->assertStringNotContainsString( 'Robin Lee', $a );
	}

	public function test_each_state_has_its_own_list(): void {
		$this->copy( 20 );
		$this->jobs( array(
			self::line( 'none', array( 'open_parts' => 2 ) ),
			self::line( 'gone', array( 'customer' => 'Jordan Example', 'estimate' => '2002', 'invoice' => '1009' ) ),
			self::line( 'no_estimate', array( 'customer' => 'Example Co', 'estimate' => '' ) ),
			self::line( 'invoiced', array( 'customer' => 'Paid Up' ) ),
			self::line( 'marked' ),
		), array( 'hidden' => 3 ) );
		$a = ZANA_Billing_Gaps::jobs_answer( 7, self::ASK );
		$this->assertStringContainsString( '**Finished, no invoice yet: 1**', $a );
		$this->assertStringContainsString( "- **Alex Reed** \u{00b7} P-1 \u{00b7} Lamps \u{00b7} done", $a );
		$this->assertStringContainsString( 'estimate #2001 was not made into an invoice', $a );
		$this->assertStringContainsString( '2 more parts not done yet', $a );
		$this->assertStringContainsString( 'invoice #1009 was deleted (estimate #2002)', $a );
		$this->assertStringContainsString( '**Finished, with no estimate: 1**', $a );
		$this->assertStringNotContainsString( 'Paid Up', $a, 'one that was invoiced is not a gap' );
		$this->assertStringContainsString( '1 more is marked as invoiced', $a );
		$this->assertStringContainsString( '3 more are on work whose billing is shown only to the people on it', $a );
		$this->assertStringContainsString( 'read 20 minutes ago', $a );
	}

	public function test_a_copy_that_is_behind_never_says_not_invoiced(): void {
		$this->copy( 300 );
		ZANA_Billing_Gaps::$deleted = function () { throw new LogicException( 'not asked while the copy is behind' ); };
		$this->jobs( array( self::line( 'unknown' ), self::line( 'invoiced' ) ) );
		$a = ZANA_Billing_Gaps::jobs_answer( 7, self::ASK );
		$this->assertStringContainsString( 'can\'t tell right now which finished jobs have no invoice', $a );
		$this->assertStringNotContainsString( 'no invoice yet', $a );
		$this->assertStringNotContainsString( 'Alex Reed', $a );
		$this->assertStringContainsString( 'left out until the billing copy is up to date', $a );
	}

	public function test_what_is_said_when_there_is_nothing_to_list(): void {
		$this->copy( 20 );
		$this->jobs( array( self::line( 'invoiced' ) ) );
		$this->assertStringContainsString( 'Every finished job you can see has its invoice.', ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ) );
		$this->jobs( array( self::line( 'invoiced' ) ), array( 'hidden' => 1 ) );
		$this->assertStringContainsString( 'whose billing you can see', ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ) );
		$this->jobs( array(), array( 'scanned' => 4, 'hidden' => 4 ) );
		$this->assertStringContainsString( 'shown only to the people on it', ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ), 'and not "every one has its invoice"' );
		$this->jobs( array() );
		$this->assertStringContainsString( 'don\'t see any finished jobs', ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ) );
	}

	public function test_deleted_invoices_of_other_estimates_are_the_company_views(): void {
		$this->copy( 20 );
		$this->jobs( array( self::line( 'gone', array( 'estimate' => '2002', 'invoice' => '1009' ) ) ) );
		ZANA_Billing_Gaps::$deleted = function () {
			return array( array( 'customer_name' => 'Morgan Hill', 'estimate_number' => '2002', 'invoice_number' => '1009', 'est_date' => '2026-05-01' ), array( 'customer_name' => 'Robin Lee', 'estimate_number' => '2003', 'invoice_number' => '1010', 'est_date' => '2026-05-02' ) );
		};
		$a = ZANA_Billing_Gaps::jobs_answer( 7, 'which completed jobs had their invoice deleted', 'deleted' );
		$this->assertStringContainsString( '**Other estimates whose invoice was deleted: 1**', $a );
		$this->assertStringContainsString( 'Robin Lee', $a );
		$this->assertStringNotContainsString( 'Morgan Hill', $a, 'listed among the finished jobs already' );
		zdz_test_ldg_as( 'sales' );
		$a = ZANA_Billing_Gaps::jobs_answer( 7, 'which completed jobs had their invoice deleted', 'deleted' );
		$this->assertStringNotContainsString( 'Robin Lee', $a );
		$this->assertStringContainsString( 'shown to the company view only', $a );
	}

	public function test_a_customers_name_cannot_write_the_answer(): void {
		$this->copy( 20 );
		$this->jobs( array( self::line( 'none', array( 'customer' => "Alex **Reed**\n# [press](https://example.com)" ) ) ) );
		$a = ZANA_Billing_Gaps::jobs_answer( 7, self::ASK );
		$this->assertStringNotContainsString( "\n# ", $a );
		$this->assertStringNotContainsString( '](https', $a );
	}

	public function test_what_the_list_is_not_narrowed_by_is_said(): void {
		$this->assertSame( array(), ZANA_Billing_Gaps::not_narrowed( self::ASK ) );
		$this->assertCount( 2, ZANA_Billing_Gaps::not_narrowed( 'which of my jobs finished last month have no invoice' ) );
	}

	public function test_who_gets_no_list_and_what_the_chat_does_without_the_jobs_app(): void {
		$this->copy( 20 );
		$this->jobs( array( self::line( 'none' ) ) );
		zdz_test_ldg_as( 'pv_owner' );
		$this->assertSame( ZANA_Ledger_Access::refusal_text( 'privacy_view' ), ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ) );
		zdz_test_ldg_as( 'kiosk' );
		$this->assertNull( ZANA_Copy_First::route( 7, self::ASK ) );
		zdz_test_ldg_as( 'owner' );
		$this->assertSame( 'billing_gaps', ZANA_Copy_First::route( 7, self::ASK )['kind'] );
		ZANA_Billing_Gaps::$jobs = function () { return array( 'success' => false, 'reason' => 'unknown' ); };
		$this->assertSame( '', ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ) );
		$this->assertNull( ZANA_Copy_First::route( 7, self::ASK ), 'the chat answers another way' );
		ZANA_Billing_Gaps::$jobs = function () { return array( 'success' => false, 'denied' => true, 'message' => 'Not on your account.' ); };
		$this->assertSame( 'Not on your account.', ZANA_Billing_Gaps::jobs_answer( 7, self::ASK ) );
	}
}
