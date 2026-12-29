<?php
/**
 * Billing on a Project, with made-up data and no database: what may be claimed from the invoices that are known, what the
 * screen says of one, which number a material order's PO goes by, whose estimates a person may bring in from the billing
 * system and how a document there becomes an estimate, and which finished jobs have no invoice.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

$zjob_bill_inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-doc-conventions.php';
require_once $zjob_bill_inc . 'class-zjob-installed-counts.php';
require_once $zjob_bill_inc . 'parts/class-zjob-part-billing.php';
require_once $zjob_bill_inc . 'class-zjob-project-refs.php';
require_once $zjob_bill_inc . 'class-zjob-project-orders.php';

final class JobsBillingTest extends TestCase {

	/** One invoice as ZJOB_Part_Billing::read() has it. */
	private static function inv( string $id, array $more = array() ): array {
		return array_merge( array( 'key' => 'b' . $id, 'id' => $id, 'own' => false, 'number' => '', 'issued' => '', 'due_on' => '', 'paid_on' => '', 'sent_on' => '', 'amount' => null, 'paid' => null, 'due' => null,
			'draft' => false, 'seen' => false, 'vis' => 0, 'client' => '', 'twice' => false ), $more );
	}

	private static function project( array $live, array $more = array() ): array {
		return array_merge( array( 'estimates' => 1, 'live' => $live, 'gone' => array(), 'marked' => false, 'none' => false, 'billed' => true, 'client' => '', 'as_of' => '2026-06-15 14:00:00', 'refs' => array() ), $more );
	}

	/* ── What is claimed ── */

	public function test_nothing_is_claimed_that_is_not_known() {
		$this->assertNull( ZJOB_Part_Billing::sum( self::project( array() ) ), 'the copy could not tell: no "not invoiced"' );
		$f = ZJOB_Part_Billing::sum( self::project( array(), array( 'none' => true ) ) );
		$this->assertSame( array( false, 0, false, null, '2026-06-15 14:00:00' ), array( $f['invoiced'], $f['invoices'], $f['paid'], $f['due'], $f['as_of'] ) );
		$f = ZJOB_Part_Billing::sum( self::project( array(), array( 'marked' => true ) ) );
		$this->assertSame( array( true, 0, false, null ), array( $f['invoiced'], $f['invoices'], $f['paid'], $f['due'] ), 'invoiced, and not which: neither paid nor due is said' );
	}

	public function test_a_deposit_and_a_balance_are_one_bill() {
		$one = self::inv( '7', array( 'number' => '1001', 'issued' => '2026-05-02', 'amount' => 500.0, 'paid' => 500.0, 'due' => 0.0, 'paid_on' => '2026-05-09' ) );
		$two = self::inv( '9', array( 'number' => '1014', 'issued' => '2026-06-01', 'amount' => 700.0, 'paid' => 100.0, 'due' => 600.0 ) );
		$f   = ZJOB_Part_Billing::sum( self::project( array( $one, $two ) ) );
		$this->assertSame( array( true, 2, false, 600.0, '2026-05-02', '' ), array( $f['invoiced'], $f['invoices'], $f['paid'], $f['due'], $f['invoiced_on'], $f['paid_on'] ) );
		$two = array_merge( $two, array( 'paid' => 700.0, 'due' => 0.0, 'paid_on' => '2026-06-20' ) );
		$f   = ZJOB_Part_Billing::sum( self::project( array( $one, $two ) ) );
		$this->assertSame( array( true, 0.0, '2026-06-20' ), array( $f['paid'], $f['due'], $f['paid_on'] ), 'paid on the day the last one was' );
	}

	public function test_a_draft_is_no_invoice_and_one_made_twice_is_added_up_once() {
		$draft = self::inv( '7', array( 'draft' => true, 'amount' => 90.0, 'paid' => 0.0, 'due' => 90.0 ) );
		$this->assertNull( ZJOB_Part_Billing::sum( self::project( array( $draft ) ) ) );
		$this->assertFalse( ZJOB_Part_Billing::sum( self::project( array( $draft ), array( 'none' => true ) ) )['invoiced'] );
		$bill = self::inv( '8', array( 'amount' => 90.0, 'paid' => 0.0, 'due' => 90.0 ) );
		$own  = self::inv( 'own3', array( 'own' => true, 'twice' => true, 'amount' => 90.0, 'paid' => 0.0, 'due' => 90.0 ) );
		$f    = ZJOB_Part_Billing::sum( self::project( array( $bill, $own ) ) );
		$this->assertSame( array( 1, 90.0 ), array( $f['invoices'], $f['due'] ) );
	}

	public function test_an_invoice_known_by_its_number_alone_is_never_said_to_be_paid() {
		$known = self::inv( '7', array( 'amount' => 90.0, 'paid' => 90.0, 'due' => 0.0 ) );
		$f     = ZJOB_Part_Billing::sum( self::project( array( $known, self::inv( '8', array( 'number' => '1002' ) ) ) ) );
		$this->assertSame( array( true, 2, false ), array( $f['invoiced'], $f['invoices'], $f['paid'] ) );
		$this->assertNull( ZJOB_Part_Billing::sum( self::project( array( self::inv( '8' ) ) ) )['due'] );
	}

	/* ── The screen ── */

	public function test_where_the_money_of_one_invoice_stands() {
		$r = self::inv( '7', array( 'amount' => 100.0, 'paid' => 0.0, 'due' => 100.0, 'due_on' => '2026-06-10' ) );
		$this->assertSame( 'overdue', ZJOB_Part_Billing::state( $r, '2026-06-11' ) );
		$this->assertSame( 'unpaid', ZJOB_Part_Billing::state( $r, '2026-06-10' ), 'due today is not late' );
		$this->assertSame( 'part', ZJOB_Part_Billing::state( array_merge( $r, array( 'paid' => 40.0, 'due' => 60.0 ) ), '2026-06-10' ) );
		$this->assertSame( 'paid', ZJOB_Part_Billing::state( array_merge( $r, array( 'paid' => 100.0, 'due' => 0.0 ) ), '2026-07-01' ) );
		$this->assertSame( 'draft', ZJOB_Part_Billing::state( array_merge( $r, array( 'draft' => true ) ), '2026-07-01' ) );
		$this->assertSame( '', ZJOB_Part_Billing::state( self::inv( '7' ), '2026-07-01' ) );
	}

	public function test_the_rows_are_newest_first_with_what_was_paid_and_when() {
		$rows = ZJOB_Part_Billing::rows(
			array(
				self::inv( '7', array( 'number' => '1001', 'issued' => '2025-12-02', 'amount' => 500.0, 'paid' => 500.0, 'due' => 0.0, 'sent_on' => '2025-12-03' ) ),
				self::inv( '9', array( 'number' => '10<b>14', 'issued' => '2025-12-20', 'amount' => 700.0, 'paid' => 0.0, 'due' => 700.0, 'due_on' => '2025-12-30', 'seen' => true ) ),
				self::inv( '11' ),
			),
			array( 'b7' => array( array( 'at' => '2025-12-09', 'a' => 600.0 ), array( 'at' => '2025-12-01', 'a' => -100.0 ) ) ),
			'2026-01-05'
		);
		$this->assertSame( array( '', 'overdue', 'paid' ), array_column( $rows, 'state' ) );
		$this->assertSame( array(), $rows[0]['money'], 'no amount is made up for one that is known by name alone' );
		$this->assertSame( 'Invoice 10b14', $rows[1]['title'], 'a number is letters, digits, spaces, and hyphens' );
		$this->assertStringContainsString( 'the customer has opened it', $rows[1]['word'] );
		$this->assertCount( 3, $rows[2]['events'] );
		$this->assertStringContainsString( 'taken back', $rows[2]['events'][0]['what'] );
		$this->assertSame( 'Sent', $rows[2]['events'][1]['what'] );
		$this->assertStringContainsString( '2025', $rows[2]['note'], 'a day of another year says its year' );
		$this->assertCount( ZJOB_Part_Billing::SHOW, ZJOB_Part_Billing::rows( array_fill( 0, 30, self::inv( '7' ) ), array(), '2026-01-05' ) );
	}

	public function test_what_stands_where_there_is_no_invoice() {
		$this->assertSame( 'Not invoiced yet.', ZJOB_Part_Billing::say( self::project( array(), array( 'none' => true ) ) ) );
		$this->assertSame( 'Its invoice was deleted.', ZJOB_Part_Billing::say( self::project( array(), array( 'none' => true, 'gone' => array( self::inv( '7', array( 'vis' => 1 ) ) ) ) ) ) );
		$this->assertStringContainsString( 'not up to date', ZJOB_Part_Billing::say( self::project( array() ) ) );
		$this->assertSame( '', ZJOB_Part_Billing::say( self::project( array(), array( 'billed' => false ) ) ), 'nobody here could know: nothing is said' );
		$this->assertStringContainsString( 'Invoiced in the billing system', ZJOB_Part_Billing::say( self::project( array(), array( 'marked' => true ) ) ) );
	}

	/* ── The PO's number ── */

	public function test_the_numbers_a_po_can_go_by() {
		$a = self::inv( '7', array( 'number' => '0001001' ) );
		$this->assertSame( array( '0001001' ), array_values( ZJOB_Part_Billing::numbers( array( $a, self::inv( '8', array( 'number' => '1001' ) ) ) ) ), 'zeros in front make no other number' );
		$this->assertCount( 2, ZJOB_Part_Billing::numbers( array( $a, self::inv( '8', array( 'number' => '1002' ) ) ) ) );
		$this->assertSame( array( '1002' ), array_values( ZJOB_Part_Billing::numbers( array( array_merge( $a, array( 'draft' => true ) ), self::inv( '8', array( 'number' => '1002' ) ) ) ) ), 'a draft does not count beside a sent one' );
		$this->assertSame( array( '0001001' ), array_values( ZJOB_Part_Billing::numbers( array( array_merge( $a, array( 'draft' => true ) ) ) ) ) );
		$this->assertSame( array(), ZJOB_Part_Billing::numbers( array( self::inv( '9' ) ) ) );
	}

	public function test_a_pack_says_whether_everybody_sees_the_supplier_invoices() {
		$clean = new ReflectionMethod( 'ZJOB_Project_Orders', 'clean_po' );
		$clean->setAccessible( true );
		$this->assertSame( 'everyone', $clean->invoke( null, array( 'supplier_invoices_shown_to' => 'everyone' ) )['bills'] ?? null );
		$this->assertSame( 'desk', $clean->invoke( null, array( 'supplier_invoices_shown_to' => 'desk' ) )['bills'] ?? null );
		$this->assertArrayNotHasKey( 'bills', $clean->invoke( null, array( 'supplier_invoices_shown_to' => 'the world' ) ), 'a word that is neither leaves the setting alone' );
	}

	/* ── An estimate of the billing system ── */

	public function test_whose_estimates_somebody_may_bring_in() {
		$this->assertTrue( ZJOB_Billing_Offers::code_fits( null, '' ), 'whoever sees every Project' );
		$this->assertTrue( ZJOB_Billing_Offers::code_fits( array( 'QX' ), 'ZZ / qx' ) );
		$this->assertFalse( ZJOB_Billing_Offers::code_fits( array( 'QX' ), 'QXA' ) );
		$this->assertFalse( ZJOB_Billing_Offers::code_fits( array( 'QX' ), '' ) );
		$this->assertFalse( ZJOB_Billing_Offers::code_fits( array(), 'QX' ) );
	}

	public function test_a_document_becomes_an_estimate_with_its_own_total() {
		$as = ZJOB_Billing_Offers::as_estimate(
			array( 'estimate_number' => '2001', 'customer_name' => 'Alex Reed', 'city' => '', 'est_date' => '2026-05-01', 'rep_code' => 'QX/ZZ' ),
			array( 'estimate_number' => '2001', 'create_date' => '2026-05-02', 'fname' => 'Alex', 'lname' => 'Reed', 'organization' => 'Alex Reed', 'street' => '1 Sample Ln', 'city' => 'Springfield', 'province' => 'AB', 'code' => '11111',
				'discount_value' => '10', 'amount' => array( 'amount' => '195.00', 'code' => 'USD' ),
				'lines' => array( array( 'name' => 'Lamp', 'description' => 'Tall', 'qty' => '2', 'unit_cost' => array( 'amount' => '100.00' ) ), 'nonsense' ) )
		);
		$this->assertSame( array( '2001', '2026-05-02', 'Alex Reed', '', 'QX & ZZ' ), array( $as['number'], $as['date'], $as['customer']['name'], $as['customer']['org'], $as['salesperson'] ) );
		$this->assertSame( array( 'percent', 10.0, 15.0 ), array( $as['discount_type'], $as['discount_value'], $as['tax'] ), '200, less 10%, and what is left of the total is tax' );
		$this->assertSame( '1 Sample Ln', $as['customer']['street'] );
		$this->assertCount( 1, $as['items'] );
	}

	public function test_the_customers_street_is_not_taken_for_a_job_in_another_town() {
		$doc = array( 'fname' => 'Alex', 'street' => '1 Sample Ln', 'city' => 'Springfield', 'province' => 'AB', 'code' => '11111', 'lines' => array() );
		$as  = ZJOB_Billing_Offers::as_estimate( array( 'city' => 'Northtown' ), $doc );
		$this->assertSame( array( '', 'Northtown', '', '' ), array( $as['customer']['street'], $as['customer']['city'], $as['customer']['state'], $as['customer']['zip'] ) );
		$this->assertSame( '1 Sample Ln', ZJOB_Billing_Offers::as_estimate( array( 'city' => 'springfield' ), $doc )['customer']['street'] );
		$this->assertSame( 0, $as['tax'], 'no total, no tax made up' );
		$line = static function ( string $t ) use ( $doc ): array {
			return ZJOB_Billing_Offers::as_estimate( array( 'city' => 'Springfield' ), array( 'lines' => array( array( 'name' => 'Location', 'description' => $t ) ) ) + $doc );
		};
		$this->assertSame( array( 'Northtown', '', 'QX' ), array( $line( 'Northtown (QX)' )['customer']['city'], $line( 'Northtown (QX)' )['customer']['street'], $line( 'Northtown (QX)' )['salesperson'] ) );
		$this->assertSame( array( 'Springfield', '1 Sample Ln' ), array( $line( '1 Sample Ln, Springfield (QX)' )['customer']['city'], $line( '1 Sample Ln, Springfield (QX)' )['customer']['street'] ), 'an address is not a town' );
		$this->assertSame( array( 'Springfield', '' ), array( $line( '8 Other Road, Springfield' )['customer']['city'], $line( '8 Other Road, Springfield' )['customer']['street'] ), 'the job is on another street' );
	}

	public function test_where_an_estimate_stands_in_a_word() {
		$this->assertSame( 'Invoiced', ZJOB_Billing_Offers::status_word( array( 'invoiced' => 1, 'accepted' => 1 ) ) );
		$this->assertSame( 'Accepted', ZJOB_Billing_Offers::status_word( array( 'accepted' => 1 ) ) );
		$this->assertSame( 'Opened by the customer', ZJOB_Billing_Offers::status_word( array( 'status_label' => 'Viewed' ) ) );
		$this->assertSame( 'Quote', ZJOB_Billing_Offers::status_word( array( 'status_label' => 'anything else' ) ) );
	}

	/* ── Finished jobs ── */

	public function test_an_estimates_jobs_are_one_line() {
		$job = static function ( int $id, int $est, string $kind, string $done, array $more = array() ): array {
			return array_merge( array( 'id' => $id, 'component' => $kind, 'customer_name' => 'Alex Reed', 'customer_business' => '', 'estimate_id' => $est, 'created_by' => 5, 'assigned_user_id' => 6, 'closed_at' => $done, 'worker_done_at' => null, 'updated_at' => $done ), $more );
		};
		$out = ZJOB_Billing_Gaps::group(
			array( $job( 1, 11, 'a', '2026-06-10 10:00:00' ), $job( 2, 11, 'b', '2026-06-09 10:00:00' ), $job( 3, 0, 'a', '2026-06-08 10:00:00' ), $job( 4, 0, 'a', '2026-06-07 10:00:00', array( 'customer_name' => '', 'customer_business' => 'Example Co' ) ) ),
			array( 1 => 'P1', 2 => 'P1', 3 => 'P2', 4 => '' ),
			array( 'P1' => array( 'id' => 'P1', 'participants' => array() ), 'P2' => array( 'id' => 'P2', 'participants' => array() ) ),
			array( 'P2' => array( 12, 13 ) )
		);
		$this->assertSame( array( 'e11', 'e12', 'j4' ), array_keys( $out ), 'a job without an estimate of its own goes by its Project\'s first' );
		$this->assertSame( array( 'a', 'b' ), $out['e11']['kinds'] );
		$this->assertSame( '2026-06-10 10:00:00', $out['e11']['done'] );
		$this->assertSame( 'Example Co', $out['j4']['customer'] );
		$this->assertSame( array( 5, 6 ), $out['j4']['project']['participants'], 'a job on no Project is its maker\'s and its worker\'s' );
		$this->assertSame( array(), $out['e11']['project']['participants'] );
	}
}
