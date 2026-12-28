<?php
/**
 * The Document desk's older invoices: what one looks like opened, its money, and the list.
 *
 *   - it is read from Commission's whole copy, else from the ledger and the charts' feed; a copy that is there and can't be
 *     read is never taken as "no copy";
 *   - its money is trusted only while the site's two copies agree about it; a payment is taken only on what is owed;
 *   - what a customer's page may rely on (fb_balance()) and how old it is;
 *   - the list keeps the last months and whatever is still owed; a search looks at every date.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-old-stubs.php';

final class DeskOldInvoicesTest extends ZDZ_Test_DeskOld_Case {

	private function doc( string $id = '901', int $uid = self::CASEY ): ?array {
		$this->again();
		return ZEST_Desk_Old::doc( $uid, 'invoice', $id );
	}

	private function why( string $purpose, string $id = '901' ): string {
		$d = $this->doc( $id );
		$this->assertIsArray( $d );
		return ZEST_Desk_Old::refusal( $d, $purpose )['code'] ?? '';
	}

	/* ── the document ────────────────────────────────────────────────── */

	public function test_an_invoice_opens_from_commissions_copy_with_the_billing_systems_own_figures(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901', array(
			'estimateid' => '501', 'po_number' => '00001-W', 'terms' => 'Net 30', 'notes' => 'Lockbox code 4821 at the side.', 'due_date' => '2026-02-01', 'discount_total' => array( 'amount' => '-10.00' ),
			'amount' => array( 'amount' => '232.40' ), 'outstanding' => array( 'amount' => '210.40' ),
			'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '2', 'unit_cost' => array( 'amount' => '111.00' ), 'amount' => array( 'amount' => '222.00' ) ), array( 'name' => '', 'description' => 'Delivery', 'qty' => '1', 'unit_cost' => array( 'amount' => '0' ), 'amount' => array( 'amount' => '0' ) ), array( 'name' => '', 'description' => '' ) ),
		) );
		$this->ledger_invoice( '901', array( 'outstanding' => '210.40' ) );
		$d = $this->doc();
		$this->assertSame( array( 23240, 2200, 21040, 22200, 1000, 1040 ), array( $d['amount_cents'], $d['paid_cents'], $d['outstanding_cents'], $d['subtotal_cents'], $d['discount_cents'], $d['adjust_cents'] ) );
		$this->assertSame( array( 'Widget', 'Delivery' ), array_column( $d['lines'], 'name' ), 'an empty line is left out; one with no name is named by its words' );
		$this->assertSame( array( '2026-01-05', '2026-02-01', 'Net 30', '00001-W', '501' ), array( $d['issued'], $d['due'], $d['terms'], $d['reference'], $d['estimate_id'] ) );
		$this->assertStringNotContainsString( '4821', $d['notes'] );
		$this->assertSame( 'part', $d['status'] );
		$this->assertTrue( $d['overdue'] );
		$this->assertTrue( $d['open'] );
		$this->assertSame( 'invoice_copy', $d['source'] );
		$this->assertFalse( $d['stale'] );
	}

	public function test_a_line_with_a_price_alone_is_shown(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901', array( 'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '2', 'unit_cost' => array( 'amount' => '81.00' ), 'amount' => array( 'amount' => '162.00' ) ), array( 'name' => '', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '60.00' ), 'amount' => array( 'amount' => '60.00' ) ), array( 'name' => '', 'description' => '' ) ) ) );
		$d = $this->doc();
		$this->assertSame( array( array( 'Widget', 16200 ), array( '', 6000 ) ), array_map( static function ( $l ) { return array( $l['name'], $l['amount_cents'] ); }, $d['lines'] ), 'without it the lines would not come to the total' );
		$this->assertSame( 22200, $d['subtotal_cents'] );
	}

	public function test_a_phone_on_the_second_address_line_is_the_phone_and_the_own_country_is_not_printed(): void {
		$this->ledger_invoice( '901' );
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'contact' => array( 'address' => array( 'country' => 'United States' ) ) );
		$this->copy( '901', array( 'street2' => '(555) 555-0101', 'country' => 'United States' ) );
		$c = $this->doc()['customer'];
		$this->assertSame( array( '(555) 555-0101', '', '' ), array( $c['phone'], $c['street2'], $c['country'] ) );
		$this->copy( '901', array( 'street2' => 'Unit 200', 'country' => 'Canada' ) );
		$c = $this->doc()['customer'];
		$this->assertSame( array( '', 'Unit 200', 'Canada' ), array( $c['phone'], $c['street2'], $c['country'] ) );
	}

	public function test_without_a_whole_copy_the_ledger_and_the_feed_stand_in(): void {
		$this->ledger_invoice( '901' );
		$this->assertNull( $this->doc(), 'no copy of it at all' );
		ZDZ_Test_DeskOld_Book::$saved['901'] = array( 'invoice_number' => '2001', 'customerid' => '77', 'amount' => array( 'amount' => '222' ), 'paid' => array( 'amount' => '222' ), 'outstanding' => array( 'amount' => '0' ), 'lines' => array(), 'vis_state' => 0, '_saved' => array( 'at' => '2026-01-06T00:00:00Z' ) );
		$d = $this->doc();
		$this->assertSame( 'ledger_feed', $d['source'] );
		$this->assertSame( 'paid', $d['status'] );
		$this->assertSame( 'no_lines', $this->why( 'send' ) );
		$this->assertSame( 'nothing_owed', $this->why( 'pay' ) );
	}

	/* ── its money ───────────────────────────────────────────────────── */

	public function test_an_owing_invoice_may_be_sent_again_and_paid_on(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901' );
		ZDZ_Test_DeskOld_Bridge::$caught_up = time() - 3600;
		$this->assertSame( '', $this->why( 'send' ) );
		$this->assertSame( '', $this->why( 'pay' ) );
	}

	/** What an invoice owes is never told, or paid on, from a copy older than a day, or of an age nobody knows. */
	public function test_an_old_copy_of_the_billing_system_sends_nothing_and_takes_no_payment(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901' );
		$day = gmmktime( 12, 0, 0, 1, 7, 2026 );
		foreach ( array( $day => 'copy_old', time() - 86500 => 'copy_old', time() - 86000 => '', time() - 60 => '', time() + 900 => 'copy_old' ) as $at => $why ) {
			ZDZ_Test_DeskOld_Bridge::$caught_up = $at;
			$this->assertSame( array( $why, $why ), array( $this->why( 'send' ), $this->why( 'pay' ) ), gmdate( 'c', $at ) );
			$this->assertSame( '' === $why, ZEST_Desk_Old::fb_balance( '901' )['fresh'], 'the customer\'s page goes by the same rule' );
		}
		ZDZ_Test_DeskOld_Bridge::$caught_up = $day;
		$this->assertStringStartsWith( 'This site\'s copy of the billing system is from January 7, 2026, so what is owed on this invoice may have changed since. Nothing was sent or recorded.', ZEST_Desk_Old::refusal( $this->doc(), 'send' )['message'] );
		$this->assertSame( 'copy_old', ZEST_Desk_Old::refusal( array( 'as_of' => '' ) + $this->doc(), 'pay' )['code'], 'of no known age' );
		$this->assertSame( 'nothing_owed', ZEST_Desk_Old::refusal( array( 'outstanding_cents' => 0 ) + $this->doc(), 'pay' )['code'] );
	}

	public function test_when_the_two_copies_disagree_about_money_neither_is_trusted(): void {
		$this->ledger_invoice( '901', array( 'outstanding' => '150.00', 'paid' => '72.00' ) );
		$this->copy( '901' );
		$this->assertSame( 'stale', $this->why( 'send' ) );
		$this->assertSame( 'stale', $this->why( 'pay' ) );
		$unread = true;
		$this->assertNull( ZEST_Desk_Old::fb_balance( '901', $unread ) );
		$this->assertFalse( $unread, 'they were read: they disagree' );
	}

	public function test_a_copy_that_can_not_be_read_or_checked_refuses(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901' );
		$this->db->fail = array( '/FROM wp_zana_ledger_invoices WHERE invoice_id/' );
		$this->assertSame( 'unchecked', $this->why( 'pay' ) );
		$this->db->fail = array();
		ZDZ_Test_DeskOld_Bridge::$copies['901'] = array( '_bad' => true );
		ZDZ_Test_DeskOld_Book::$saved['901']    = array( 'invoice_number' => '2001', 'amount' => array( 'amount' => '222' ), 'outstanding' => array( 'amount' => '222' ), 'lines' => array( array( 'name' => 'Widget', 'qty' => 2, 'unit_cost' => array( 'amount' => 111 ) ) ) );
		$this->assertSame( 'unchecked', $this->why( 'send' ), 'a copy that is there and broken is not "no copy"' );
		$this->assertSame( 'unchecked', $this->why( 'pay' ) );
	}

	public function test_one_deleted_in_the_billing_system_is_not_there(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901', array( '_vis' => 1 ) );
		$this->assertNull( $this->doc() );
		$this->assertNull( ZEST_Desk_Old::fb_balance( '901' ) );
		$this->assertSame( 'deleted', ZEST_Desk_Old::refusal( ZEST_Desk_Old::inv_copy( '901' ), 'pay' )['code'] );
	}

	public function test_what_a_page_may_say_is_owed_and_how_old_that_is(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901' );
		$b = ZEST_Desk_Old::fb_balance( '901' );
		$this->assertSame( array( 22200, 2200, 20000, true ), array( $b['total'], $b['paid'], $b['owed'], $b['whole'] ) );
		$this->assertSame( 1767600000, $b['read_at'], 'when the copy was stored, while nothing says when the last whole read began' );
		ZDZ_Test_DeskOld_Bridge::$caught_up = 1767700000;
		$this->assertSame( 1767700000, ZEST_Desk_Old::fb_balance( '901' )['read_at'] );
		$unread = false;
		ZDZ_Test_DeskOld_Bridge::$copies = null;
		$this->again();
		$this->assertNull( ZEST_Desk_Old::fb_balance( '901', $unread ) );
		$this->assertTrue( $unread );
		$this->assertNull( ZEST_Desk_Old::fb_balance( '999', $unread ) );
	}

	/* ── the list ────────────────────────────────────────────────────── */

	public function test_the_list_keeps_the_last_months_and_whatever_is_owed(): void {
		$long_ago = '2020-01-05';
		$this->ledger_invoice( '901' );
		$this->ledger_invoice( '902', array( 'inv_date' => $long_ago, 'invoice_number' => '1801' ) );
		$this->ledger_invoice( '903', array( 'inv_date' => $long_ago, 'invoice_number' => '1802', 'outstanding' => '0.00', 'paid' => '222.00' ) );
		$this->ledger_invoice( '904', array( 'invoice_number' => '2002', 'vis_state' => 1 ) );
		$r = ZEST_Desk_Old::invoices( self::CASEY );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( '901', '902' ), array_column( $r['rows'], 'fb_id' ) );
		$this->assertSame( array( '222.00', '22.00', '200.00' ), array( $r['rows'][0]['total'], $r['rows'][0]['paid'], $r['rows'][0]['owed'] ) );
		$this->assertSame( array( '903' ), array_column( ZEST_Desk_Old::invoices( self::CASEY, '1802' )['rows'], 'fb_id' ), 'a search looks at every date' );
	}

	public function test_a_salesperson_searches_only_their_own(): void {
		foreach ( array( '901' => 'AA', '902' => 'JJ' ) as $id => $code ) {
			$this->ledger_invoice( (string) $id, array( 'rep_code' => $code, 'invoice_number' => (string) ( 1100 + $id ), 'inv_date' => '2020-01-05', 'outstanding' => '0.00' ) );
			$this->copy( (string) $id );
		}
		$this->assertSame( array( '901' ), array_column( ZEST_Desk_Old::invoices( self::ALEX, 'morgan' )['rows'], 'fb_id' ) );
		$this->assertSame( array(), ZEST_Desk_Old::invoices( self::ALEX )['rows'], 'old and paid: not in the list' );
	}

	public function test_no_ledger_here_is_said_and_a_failed_check_is_not_that(): void {
		$this->db->fail = array( '/SHOW TABLES/' );
		$this->assertSame( 'read_failed', ZEST_Desk_Old::invoices( self::CASEY )['why'] );
		$this->db->fail = array();
		$this->db->drop( 'wp_zana_ledger_invoices' );
		$this->assertSame( 'no_copy', ZEST_Desk_Old::invoices( self::CASEY )['why'] );
		ZEST_Desk_Old::$book = 'ZDZ_Test_DeskOld_Nobody';
		$this->assertSame( 'no_copy', ZEST_Desk_Old::invoices( self::CASEY )['why'] );
	}

	public function test_a_failed_read_anywhere_on_the_way_is_said(): void {
		$this->estimate();
		$this->ledger_invoice( '901', array( 'rep_code' => 'AA' ) );
		$this->copy( '901' );
		foreach ( array( '/FROM wp_zch_feed/', '/rep_code = /', '/SELECT DISTINCT billing_doc_id/', '/ORDER BY \( outstanding/' ) as $broken ) {
			$this->again();
			$this->db->fail = array( $broken );
			$r              = ZEST_Desk_Old::invoices( self::ALEX );
			$this->assertSame( 'read_failed', $r['why'], $broken );
			$this->assertSame( array(), $r['rows'] );
		}
	}

	public function test_the_feed_leads_to_an_invoice_by_its_estimate_and_by_a_code_on_its_lines(): void {
		$this->estimate();
		$feed = function ( string $id, string $est, string $code ) {
			$this->ledger_invoice( $id, array( 'invoice_number' => $id ) );
			$this->db->insert( 'wp_zch_feed', array( 'invoice_id' => $id, 'invoice_number' => $id, 'estimate_id' => $est, 'row_json' => (string) json_encode( array( 'L' => array( array( 'n' => 'Location', 'd' => 'Springfield - (' . $code . ')' ) ) ) ) ) );
			ZDZ_Test_DeskOld_Book::$saved[ $id ] = array( 'invoice_number' => $id, 'estimateid' => $est, 'amount' => 10, 'paid' => 0, 'outstanding' => 10, 'lines' => array( array( 'name' => 'Location', 'description' => 'Springfield - (' . $code . ')' ) ) );
		};
		$feed( '901', '501', 'KK' );
		$feed( '902', '', 'aa' );
		$feed( '903', '', 'JJ' );
		$this->assertEqualsCanonicalizing( array( '901', '902' ), array_column( ZEST_Desk_Old::invoices( self::ALEX )['rows'], 'fb_id' ) );
	}

	/* ── what an invoice owes now ────────────────────────────────────── */

	public function test_what_is_owed_now_leaves_out_what_can_not_be_trusted(): void {
		$this->ledger_invoice( '901' );
		$this->copy( '901' );
		ZDZ_Test_DeskOld_Bridge::$copies['902'] = array( '_bad' => true );
		ZDZ_Test_DeskOld_Book::$saved['902']    = array( 'invoice_number' => '2002', 'outstanding' => 5, 'lines' => array() );
		$this->assertSame( array( '901' => array( 'owed' => 20000 ) ), ZEST_Desk_Old::inv_now( array( '901', '902', '903' ) ) );
		ZDZ_Test_DeskOld_Bridge::$copies = null;
		$this->assertNull( ZEST_Desk_Old::inv_now( array( '901' ) ) );
	}
}
