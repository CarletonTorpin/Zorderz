<?php
/**
 * Estimates: what a list says about a document (ZEST_Book), read from this site's own copies.
 *
 *   A row's facts: who sold it is the code on the line that names the salesperson; whoever typed the document in is
 *   marked as that; a bracket that is not a person's code names nobody; the main thing sold is the line with the most
 *   money on it, and says nothing about money to someone who may not see prices; an access code is never in a row.
 *   The invoice list: which invoices, how each stands (a deposit only where the business has a deposit limit), what is
 *   overdue, how old the copy is; an unreadable copy is never "nothing owed"; the app's own invoices beside it.
 *   Estimates made in the billing system: only those this app has no row for; the open ones within the window.
 *   The saved copy of one document: by id or by number, never for one deleted there, nothing made up.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-book-stubs.php';

final class EstimateBookTest extends TestCase {

	const TODAY = '2026-01-20';

	/** @var ZDZ_Test_EstBook_DB */
	private $db;

	protected function setUp(): void {
		$this->db = zdz_test_estbook_start();
	}

	protected function tearDown(): void {
		zdz_test_estbook_end();
	}

	private static function lines( array ...$rows ): array {
		return array_map( static function ( $r ) {
			return array( 'name' => $r[0], 'description' => $r[1] ?? '', 'qty' => (float) ( $r[2] ?? 1 ), 'rate' => (float) ( $r[3] ?? 0 ) );
		}, $rows );
	}

	/* ------------------------------------------------------------------ a row's facts */

	public function test_who_where_and_the_main_thing_sold(): void {
		$items = array(
			array( 'description' => 'Location', 'sub_description' => 'Springfield - (AB)', 'unit_price' => 0, 'quantity' => 1 ),
			array( 'description' => 'Widget 12x24', 'sub_description' => 'Black', 'unit_price' => 300, 'quantity' => 6 ),
			array( 'description' => 'Fitting', 'sub_description' => '', 'unit_price' => 200, 'quantity' => 1 ),
			array( 'description' => 'Tax and fitting included', 'sub_description' => '', 'unit_price' => 0, 'quantity' => 1 ),
		);
		$f = ZEST_Book::facts( ZEST_Book::lines_from_items( $items ), 'Submitted by: CD' );
		$this->assertSame( array( 'sp' => 'AB', 'entered' => false, 'area' => 'Springfield', 'item' => 'Widget 12x24', 'more' => 1, 'total' => 2000.0 ), $f );
		$this->assertSame( $f, ZEST_Book::facts( ZEST_Book::lines_from_items( json_encode( $items ) ), 'Submitted by: CD' ), 'the stored text reads the same as the items' );
	}

	public function test_a_line_written_in_the_billing_system_names_the_salesperson_too(): void {
		$f = ZEST_Book::facts( self::lines( array( 'Northtown - (AB) Scheduled', '', 1, 0 ), array( 'Widget', '', 1, 1900 ), array( 'Fitting', '', 1, 50 ) ) );
		$this->assertSame( array( 'AB', 'Northtown', 'Widget', 1, 1950.0 ), array( $f['sp'], $f['area'], $f['item'], $f['more'], $f['total'] ) );
		$f = ZEST_Book::facts( self::lines( array( 'Northtown - (AB) Widget', '', 1, 50 ) ) );
		$this->assertSame( '', $f['sp'], 'a line with a price is a thing sold, whatever stands in its brackets' );
	}

	public function test_a_pair_shows_both_codes(): void {
		$this->assertSame( 'AB/CD', ZEST_Book::facts( self::lines( array( 'Location', 'Springfield - (AB & CD)' ) ) )['sp'] );
		$this->assertSame( 'AB/CD', ZEST_Book::facts( self::lines( array( 'Location', 'Springfield - (AB/CD)' ) ) )['sp'] );
	}

	public function test_whoever_typed_it_in_is_said_to_be_that(): void {
		$f = ZEST_Book::facts( self::lines( array( 'Widget' ) ), "Submitted by: CD\nCall first" );
		$this->assertSame( array( 'CD', true ), array( $f['sp'], $f['entered'] ) );
		$f = ZEST_Book::facts( self::lines( array( 'Location', 'Springfield - (AB)' ), array( 'Widget' ) ), 'Submitted by: CD' );
		$this->assertSame( array( 'AB', false ), array( $f['sp'], $f['entered'] ) );
	}

	/** Words and shorthand in brackets are not people. */
	public function test_a_bracket_that_is_not_a_code_names_nobody(): void {
		$f = ZEST_Book::facts( self::lines( array( 'Location', 'Springfield - (TBD)' ), array( 'Widget' ) ) );
		$this->assertSame( array( '', 'Springfield' ), array( $f['sp'], $f['area'] ), 'a word that is never a person: no code, and the place is still read' );
		$f = ZEST_Book::facts( self::lines( array( 'Location', 'Springfield (gate on the left) - (AB)' ) ) );
		$this->assertSame( array( 'AB', 'Springfield' ), array( $f['sp'], $f['area'] ), 'directions in brackets are passed over' );
		$f = ZEST_Book::facts( self::lines( array( 'Widgets - (TBD)' ) ), 'Submitted by: CD' );
		$this->assertSame( array( 'CD', true, '', 'Widgets - (TBD)' ), array( $f['sp'], $f['entered'], $f['area'], $f['item'] ), 'a line at no charge that names nobody is a thing sold, not a place' );
		$f = ZEST_Book::facts( self::lines( array( 'Shelf - (CD) blue' ), array( 'Location', 'Springfield - (AB)' ) ) );
		$this->assertSame( array( 'AB', 'Springfield', 'Shelf - (CD) blue' ), array( $f['sp'], $f['area'], $f['item'] ), 'the location line is asked first, whatever the order of the lines' );
		$f = ZEST_Book::facts( self::lines( array( 'Location', 'Springfield - (blue)' ) ) );
		$this->assertSame( '', $f['sp'], 'a word typed as a word is not a code' );
	}

	/** A business's own shorthand joins the not-a-person words through its document conventions. */
	public function test_a_business_adds_its_own_words_that_are_never_a_person(): void {
		$lines = self::lines( array( 'Location', 'Springfield - (QX)' ) );
		$this->assertSame( 'QX', ZEST_Book::facts( $lines )['sp'] );
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'initials' => array( 'parse' => array( 'reserved_tokens' => array( 'qx' ) ) ) );
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( '', ZEST_Book::facts( $lines )['sp'] );
	}

	public function test_the_main_thing_says_nothing_about_money_to_someone_who_may_not_see_it(): void {
		$l = self::lines( array( 'Small widget', '', 1, 100 ), array( 'Large widget', '', 1, 900 ) );
		$this->assertSame( 'Large widget', ZEST_Book::facts( $l )['item'] );
		$this->assertSame( 'Small widget', ZEST_Book::facts( $l, '', false )['item'], 'the first real line, so the choice itself says nothing' );
	}

	public function test_small_shapes(): void {
		$this->assertSame( 'Made to size', ZEST_Book::facts( self::lines( array( '', 'Made to size', 1, 5 ) ) )['item'], 'a line with no name says what it is in its description' );
		$this->assertLessThanOrEqual( ZEST_Book::NAME_MAX, mb_strlen( ZEST_Book::facts( self::lines( array( str_repeat( 'Wídget ', 30 ) ) ) )['item'] ) );
		$this->assertSame( array( 'sp' => '', 'entered' => false, 'area' => '', 'item' => '', 'more' => 0, 'total' => 0.0 ), ZEST_Book::facts( array() ) );
		$this->assertSame( 'Deposit for widgets', ZEST_Book::facts( self::lines( array( 'Deposit for widgets', '', 1, 90 ) ) )['item'], 'on a deposit invoice the deposit is the thing billed' );
		foreach ( array( 'Location', 'Property location', 'Sales tax', 'VAT included', '[REVISION] new sizes' ) as $n ) {
			$this->assertTrue( ZEST_Book::is_admin_line( $n, 'x' ), $n );
		}
		$this->assertFalse( ZEST_Book::is_admin_line( 'Taxi sign' ) );
	}

	public function test_an_access_code_is_never_in_a_row(): void {
		$GLOBALS['zdz_test_options']['zdz_sealed_codes'] = '1';
		$f = ZEST_Book::facts( self::lines( array( 'Location', 'Springfield gate code 4821 - (AB)' ), array( 'Widget, gate code 4821', '', 1, 10 ) ) );
		$this->assertStringNotContainsString( '4821', json_encode( $f ) );
		$this->assertSame( 'AB', $f['sp'] );
	}

	/* ------------------------------------------------------------------ how an invoice stands */

	public function test_an_invoice_stands_as_its_own_figures_say(): void {
		$s = array( 'ZEST_Book', 'invoice_state' );
		ZEST_Book::$limit = array( 'rate_bp' => 1000, 'cap_cents' => 100000 );   // a tenth, never more than 1,000
		$this->assertSame( 'draft', $s( 2000, 2000, 0, 0 ), 'a draft is a draft whatever its figures' );
		$this->assertSame( 'unpaid', $s( 2000, 0, 2000, 3 ) );
		$this->assertSame( 'paid', $s( 2000, 2000, 0, 4 ) );
		$this->assertSame( 'unpaid', $s( 0, 0, 0, 2 ), 'an invoice for nothing is never paid' );
		$this->assertSame( 'deposit', $s( 2000, 200, 1800, 2 ) );
		$this->assertSame( 'deposit', $s( 2000.05, 200.01, 1800.04, 2 ), 'a cent of rounding is still a deposit' );
		$this->assertSame( 'part', $s( 2000, 200.02, 1799.98, 2 ), 'two cents more is not' );
		$this->assertSame( 'part', $s( 15000, 1500, 13500, 2 ), 'on a large invoice the fixed limit counts' );
	}

	public function test_without_a_deposit_limit_nothing_is_called_a_deposit(): void {
		ZEST_Book::$limit = array();
		$this->assertNull( ZEST_Book::deposit_cap( 1000 ) );
		$this->assertSame( 'part', ZEST_Book::invoice_state( 1000, 50, 950, 2 ) );
	}

	/** The business's own limit is read where it already sets it. */
	public function test_the_deposit_limit_is_the_businesss_own(): void {
		$GLOBALS['zdz_test_options']['zest_deposit_house_limit'] = array( 'percent' => 5 );   // stricter than any law here
		$this->assertSame( 50.0, ZEST_Book::deposit_cap( 1000 ) );
		$this->assertSame( array( 'deposit', 'part' ), array( ZEST_Book::invoice_state( 1000, 50, 950, 2 ), ZEST_Book::invoice_state( 1000, 60, 940, 2 ) ) );
	}

	/* ------------------------------------------------------------------ the invoice list */

	private function some_invoices(): void {
		ZEST_Book::$limit = array( 'rate_bp' => 1000 );
		$this->db->invoice( 1005, array( 'amount' => 1000, 'paid' => 100, 'outstanding' => 900 ), array( 'estimate' => 501, 'L' => array(
			array( 'n' => 'Location', 'd' => 'Springfield - (AB)', 'q' => 1, 'r' => 0 ), array( 'n' => 'Widget', 'd' => '', 'q' => 2, 'r' => 450 ), array( 'n' => 'Fitting', 'd' => '', 'q' => 1, 'r' => 100 ),
		) ) );
		$this->db->invoice( 1004, array( 'amount' => 200, 'outstanding' => 200, 'status' => 3, 'due_date' => '2026-01-19', 'inv_date' => '2025-12-19', 'rep_code' => 'CD', 'city' => 'Northtown' ) );
		$this->db->invoice( 1003, array( 'amount' => 200, 'paid' => 100, 'outstanding' => 100, 'due_date' => '2026-01-20', 'inv_date' => '2025-12-01', 'rep_code' => 'CD', 'rep_inferred' => 1 ) );
		$this->db->invoice( 1002, array( 'amount' => 50, 'paid' => 50, 'inv_date' => '2025-11-01', 'paid_date' => '2025-11-06', 'status' => 4 ) );
		$this->db->invoice( 1001, array( 'amount' => 500, 'paid' => 50, 'outstanding' => 450, 'inv_date' => '2023-05-01', 'due_date' => '2023-06-01' ) );
		$this->db->invoice( 1000, array( 'amount' => 500, 'paid' => 500, 'inv_date' => '2023-04-01' ) );                       // old and paid
		$this->db->invoice( 1006, array( 'amount' => 10, 'outstanding' => 10, 'vis_state' => 1 ) );                            // deleted
		$this->db->invoice( 1007, array( 'amount' => 10, 'outstanding' => 10, 'vis_state' => 2 ) );                            // archived
	}

	public function test_which_invoices_and_what_each_says(): void {
		$this->some_invoices();
		$r = ZEST_Book::invoices( self::TODAY );
		$this->assertTrue( $r['ok'] );
		$by = array_column( $r['rows'], null, 'id' );
		$this->assertSame( array( '1005', '1004', '1003', '1002', '1001' ), array_map( 'strval', array_keys( $by ) ), 'newest first; an old one only while it owes; deleted and archived ones never' );
		$this->assertSame( array( 'AB', 'Springfield', 'Widget', 1, 'deposit', 900.0, false, '501' ), array( $by['1005']['sp'], $by['1005']['area'], $by['1005']['item'], $by['1005']['more'], $by['1005']['state'], $by['1005']['owed'], $by['1005']['overdue'], $by['1005']['estimate'] ) );
		$this->assertSame( array( 'CD', 'Northtown', '', true, true ), array( $by['1004']['sp'], $by['1004']['area'], $by['1004']['item'], $by['1004']['seen'], $by['1004']['overdue'] ), 'no copy of its lines: the ledger\'s own code and town' );
		$this->assertSame( array( '', 'part', false ), array( $by['1003']['sp'], $by['1003']['state'], $by['1003']['overdue'] ), 'a code the ledger only guessed is nobody\'s; due today is not overdue' );
		$this->assertSame( array( 'paid', '2025-11-06' ), array( $by['1002']['state'], $by['1002']['paid_on'] ) );
		$this->assertTrue( $by['1001']['overdue'] );
		$this->assertSame( '2026-01-20T16:00:00Z', $r['as_of'] );
		$this->assertTrue( $r['lines'] && $r['copy'] );
		$this->assertSame( 0, $this->db->writes, 'looking writes nothing' );
	}

	public function test_an_unreadable_copy_is_never_nothing_owed(): void {
		$this->some_invoices();
		$this->db->broken = array( 'wp_zana_ledger_invoices' );
		$r = ZEST_Book::invoices( self::TODAY );
		$this->assertSame( array( false, 'read_failed', array() ), array( $r['ok'], $r['why'], $r['rows'] ) );
	}

	public function test_without_the_lines_the_list_still_comes_with_its_money(): void {
		$this->some_invoices();
		$this->db->broken = array( 'wp_zch_feed' );
		$r = ZEST_Book::invoices( self::TODAY );
		$this->assertTrue( $r['ok'] );
		$this->assertFalse( $r['lines'] );
		$this->assertSame( array( '', 900.0 ), array( $r['rows'][0]['item'], $r['rows'][0]['owed'] ) );
	}

	public function test_a_list_that_is_cut_keeps_every_invoice_that_owes(): void {
		$sql = array();
		for ( $i = 1; $i <= ZEST_Book::MAX_ROWS; $i++ ) {
			$sql[] = '(' . ( 20000 + $i ) . ",'x','2026-01-15',10,10,0,4)";
		}
		$this->db->in->query( 'INSERT INTO wp_zana_ledger_invoices (invoice_id, invoice_number, inv_date, amount, paid, outstanding, status) VALUES ' . implode( ',', $sql ) );
		$this->db->invoice( 1001, array( 'amount' => 500, 'outstanding' => 500, 'inv_date' => '2023-05-01' ) );
		$r = ZEST_Book::invoices( self::TODAY );
		$this->assertSame( array( true, false, ZEST_Book::MAX_ROWS ), array( $r['more'], $r['more_owed'], count( $r['rows'] ) ) );
		$this->db->in->query( 'UPDATE wp_zana_ledger_invoices SET outstanding = 10, status = 2' );
		$this->assertTrue( ZEST_Book::invoices( '2026-01-20' )['more_owed'], 'when even those that owe do not all fit, what is owed is "at least"' );
		$this->assertContains( '1001', array_column( $r['rows'], 'id' ), 'the oldest of all, and it owes' );
	}

	public function test_only_the_invoices_asked_for(): void {
		$this->some_invoices();
		$r = ZEST_Book::invoices( self::TODAY, array( '1000', 1005, "1004' OR 1=1", '1006' ) );
		$this->assertSame( array( '1005', '1000' ), array_column( $r['rows'], 'id' ), 'of any date; never a deleted one; anything but digits is nobody\'s id' );
		$this->assertSame( array(), ZEST_Book::invoices( self::TODAY, array( 'x' ) )['rows'] );
	}

	/** A business with no billing system has invoices too: the ones this app made. */
	public function test_the_apps_own_invoices(): void {
		$this->db->in->missing = array( 'wp_zana_ledger_invoices' );
		$this->assertSame( array( false, 'no_copy' ), array( ZEST_Book::invoices( self::TODAY )['ok'], ZEST_Book::invoices( self::TODAY )['why'] ) );
		$this->db->in->insert( 'wp_zest_invoices', array( 'invoice_number' => '1001', 'customer_name' => 'Morgan Example', 'salesperson' => 'AB', 'customer_city' => 'Springfield', 'items_json' => '[{"description":"Widget","sub_description":"","unit_price":100,"quantity":2}]',
			'total_amount' => 200, 'amount_paid' => 50, 'status' => 'partial', 'doc_date' => '2026-01-02', 'due_date' => '2026-01-10' ) );
		$this->db->in->insert( 'wp_zest_invoices', array( 'invoice_number' => '1002', 'total_amount' => 5, 'status' => 'void', 'doc_date' => '2026-01-03' ) );
		ZEST_Book::$limit = array();
		$r = ZEST_Book::invoices( self::TODAY );
		$this->assertSame( array( true, false, 1 ), array( $r['ok'], $r['copy'], $r['own'] ) );
		$o = $r['rows'][0];
		$this->assertSame( array( 'own1', 1, 'AB', 'Springfield', 'Widget', 150.0, 'part', true ), array( $o['id'], $o['row'], $o['sp'], $o['area'], $o['item'], $o['owed'], $o['state'], $o['overdue'] ) );
	}

	public function test_an_unreadable_copy_is_not_covered_by_the_apps_own_invoices(): void {
		$this->db->in->insert( 'wp_zest_invoices', array( 'invoice_number' => '1001', 'total_amount' => 200, 'status' => 'sent', 'doc_date' => '2026-01-02' ) );
		$this->db->broken = array( 'wp_zana_ledger_invoices' );
		$this->assertSame( array( false, 'read_failed' ), array( ZEST_Book::invoices( self::TODAY )['ok'], ZEST_Book::invoices( self::TODAY )['why'] ) );
	}

	/* ------------------------------------------------------------------ the Document desk's invoices */

	/** ZEST_Desk::invoices_for()'s answer with these rows. */
	private static function desk( array $rows, array $over = array() ): array {
		return $over + array( 'state' => 'read', 'rows' => array_map( static function ( $r ) {
			$r += array( 'id' => 'd_a', 'number' => 'DESK-I-0110-ABCD', 'customer' => 'Morgan Example', 'sp' => 'AB', 'issued' => '2026-01-10', 'due' => '', 'sent' => true, 'total' => 150000, 'paid' => 0, 'fb_id' => '', 'fb_number' => '', 'fb_at' => 0 );
			return $r + array( 'owed' => max( 0, $r['total'] - $r['paid'] ) );
		}, $rows ), 'paid_here' => array(), 'more' => false, 'unchecked' => 0 );
	}

	/** No billing system: the desk's three invoices are the list, and what they owe is what is owed. */
	public function test_the_desks_invoices_are_in_the_list(): void {
		$this->db->in->missing = array( 'wp_zana_ledger_invoices' );
		$r = ZEST_Book::with_desk( ZEST_Book::invoices( self::TODAY ), self::desk( array(
			array( 'id' => 'd_a', 'due' => '2026-01-15' ), array( 'id' => 'd_b', 'issued' => '2026-01-12', 'paid' => 50000 ), array( 'id' => 'd_c', 'sent' => false ),
			array( 'id' => 'd_d', 'issued' => '2024-01-01', 'paid' => 150000 ), array( 'id' => 'd_e', 'issued' => '2024-01-01' ),
		) ), self::TODAY );
		$this->assertSame( array( true, '', 4 ), array( $r['ok'], $r['why'], $r['desk'] ) );
		$by = array_column( $r['rows'], null, 'id' );
		$this->assertSame( array( 'deskd_b', 'deskd_a', 'deskd_c', 'deskd_e' ), array_keys( $by ), 'newest first; an old one only while it owes' );
		$this->assertSame( array( 'part', 1000.0, 'unpaid', true, 'draft' ), array( $by['deskd_b']['state'], $by['deskd_b']['owed'], $by['deskd_a']['state'], $by['deskd_a']['overdue'], $by['deskd_c']['state'] ) );
	}

	/** One that the billing system has is there once; one that went there after the copy was read is still the desk's. */
	public function test_an_invoice_in_both_places_stands_once(): void {
		$this->some_invoices();
		$list = ZEST_Book::invoices( self::TODAY );   // as of 2026-01-20 16:00 UTC
		$was  = count( $list['rows'] );
		$read = strtotime( '2026-01-20T16:00:00Z' );
		$r    = ZEST_Book::with_desk( $list, self::desk( array(
			array( 'id' => 'd_a', 'fb_id' => '1004', 'fb_at' => $read - 9000, 'total' => 20000, 'paid' => 5000 ),      // in the copy; its payment is not yet
			array( 'id' => 'd_b', 'fb_id' => 'manual', 'fb_number' => '1002', 'fb_at' => $read - 9000, 'paid' => 0 ),   // entered there by hand under that number
			array( 'id' => 'd_c', 'fb_id' => '2001', 'fb_at' => $read + 60 ),                                           // went there after the copy was read
			array( 'id' => 'd_d', 'fb_id' => '2002', 'fb_at' => $read - 9000 ),                                         // was there then, and is not listed: deleted there
			array( 'id' => 'd_e', 'issued' => '2026-01-19' ),                                                           // waits to be entered
		), array( 'paid_here' => array( '1005' => 60000, '1003' => 100 ) ) ), self::TODAY );
		$by = array_column( $r['rows'], null, 'id' );
		$this->assertSame( array( 2, $was + 2 ), array( $r['desk'], count( $r['rows'] ) ) );
		$this->assertArrayHasKey( 'deskd_c', $by );
		$this->assertArrayHasKey( 'deskd_e', $by );
		$this->assertSame( array( 50.0, 150.0, 'part', true ), array( $by['1004']['paid'], $by['1004']['owed'], $by['1004']['state'], $by['1004']['overdue'] ), 'a payment recorded at the desk counts at once' );
		$this->assertSame( array( 600.0, 400.0 ), array( $by['1005']['paid'], $by['1005']['owed'] ), 'on an invoice of the billing system too' );
		$this->assertSame( array( 100.0, 100.0 ), array( $by['1003']['paid'], $by['1003']['owed'] ), 'never less than the copy says' );
	}

	public function test_what_could_not_be_read_at_the_desk_is_never_nothing(): void {
		$this->some_invoices();
		$list = ZEST_Book::invoices( self::TODAY );
		$r    = ZEST_Book::with_desk( $list, array( 'state' => 'unread', 'rows' => array(), 'paid_here' => array() ), self::TODAY );
		$this->assertSame( array( 0, true, $list['rows'] ), array( $r['desk'], $r['more_owed'], $r['rows'] ), 'the totals are "at least"' );
		$this->assertSame( array( 0, false ), array( ZEST_Book::with_desk( $list, array( 'state' => 'none' ), self::TODAY )['desk'], ZEST_Book::with_desk( $list, array( 'state' => 'none' ), self::TODAY )['more_owed'] ) );
		$this->assertTrue( ZEST_Book::with_desk( $list, self::desk( array( array() ), array( 'more' => true ) ), self::TODAY )['more_owed'] );
		$this->db->broken = array( 'wp_zana_ledger_invoices' );
		$this->assertSame( array( false, 'read_failed', array() ), array_values( array_intersect_key( ZEST_Book::with_desk( ZEST_Book::invoices( self::TODAY ), self::desk( array( array() ) ), self::TODAY ), array( 'ok' => 1, 'why' => 1, 'rows' => 1 ) ) ), 'the desk\'s few never cover an unreadable copy' );
	}

	/* ------------------------------------------------------------------ estimates made in the billing system */

	public function test_only_the_estimates_this_app_has_no_row_for(): void {
		$this->db->estimate( array( 'billing_doc_id' => '501' ) );
		$this->db->ledger_estimate( 501 );
		$this->db->ledger_estimate( 601, array( 'rep_code' => 'ab', 'city' => 'Northtown', 'status_label' => 'viewed', 'mix' => '{"Widgets":100,"Fittings":300,"Other":5}' ) );
		$this->db->ledger_estimate( 602, array( 'est_date' => '2024-01-01' ) );                                   // too old to call open
		$this->db->ledger_estimate( 603, array( 'accepted' => 1, 'status_label' => 'accepted', 'vis_state' => 2 ) );   // won, then archived
		$this->db->ledger_estimate( 604, array( 'vis_state' => 2 ) );                                             // archived, never accepted
		$this->db->ledger_estimate( 605, array( 'vis_state' => 1 ) );                                             // deleted
		$this->db->ledger_estimate( 606, array( 'amount' => 0, 'rep_code' => 'TBD', 'est_date' => '2026-01-12' ) );
		$open = ZEST_Book::fb_estimates( true, 50, self::TODAY );
		$this->assertSame( array( 'fb606', 'fb601' ), array_column( $open['rows'], 'id' ) );
		$r = $open['rows'][1];
		$this->assertSame( array( true, '601', 3, 'AB', true, 'Northtown', 'Fittings', 2, false ), array( $r['fb_only'], $r['fb_estimate_id'], $r['fb_status'], $r['sp_code'], $r['sp_copy'], $r['area'], $r['main_item'], $r['more_items'], $r['is_stub'] ) );
		$this->assertSame( array( '', false, true ), array( $open['rows'][0]['sp_code'], $open['rows'][0]['sp_copy'], $open['rows'][0]['is_stub'] ) );
		$this->assertSame( array( 'fb606', 'fb603', 'fb601', 'fb602' ), array_column( ZEST_Book::fb_estimates( false, 50, self::TODAY )['rows'], 'id' ), 'any status: an archived one only when it was won; never a deleted one' );
		$this->assertTrue( ZEST_Book::fb_estimates( false, 2, self::TODAY )['more'] );
	}

	public function test_a_copy_that_is_missing_or_unreadable_is_said(): void {
		$this->db->in->missing = array( 'wp_zana_ledger_estimates' );
		$this->assertSame( 'no_copy', ZEST_Book::fb_estimates( true, 50, self::TODAY )['why'] );
		$this->db->in->missing = array();
		$this->db->broken      = array( 'wp_zana_ledger_estimates' );
		$this->assertSame( 'read_failed', ZEST_Book::fb_estimates( true, 50, self::TODAY )['why'] );
		$this->assertSame( array(), ZEST_Book::copy_states( array( '601' ) ) );
	}

	public function test_what_became_of_an_estimate(): void {
		$this->db->ledger_estimate( 501, array( 'invoiced' => 1, 'accepted' => 1 ) );
		$this->db->ledger_estimate( 502, array( 'vis_state' => 1, 'status_label' => 'something new' ) );
		$this->assertSame( array( 501 => array( 'st' => 6, 'vis' => 0 ), 502 => array( 'st' => 0, 'vis' => 1 ) ), ZEST_Book::copy_states( array( '501', '502', '503', 'x', "1' OR 1" ) ) );
	}

	/* ------------------------------------------------------------------ the saved copy of one document */

	public function test_a_saved_invoice(): void {
		$this->some_invoices();
		$d = ZEST_Book::saved_doc( 'invoice', '1005', '' );
		$this->assertSame( array( '1005', '501', 'Morgan Example', '1000', '100', '900', 'partial', '2026-02-10' ), array( $d['id'], $d['estimateid'], $d['organization'], $d['amount']['amount'], $d['paid']['amount'], $d['outstanding']['amount'], $d['v3_status'], $d['due_date'] ) );
		$this->assertSame( array( 'name' => 'Widget', 'description' => '', 'qty' => '2', 'unit_cost' => array( 'amount' => '450', 'code' => 'USD' ) ), $d['lines'][1] );
		$this->assertSame( array( 'at' => '2026-01-20T16:00:00Z', 'lines' => true, 'app' => false ), $d['_saved'] );
		$this->assertSame( array( '', '', '' ), array( $d['street'], $d['notes'], $d['terms'] ), 'what the copy does not hold is empty, not made up' );
		$this->assertNull( ZEST_Book::saved_doc( 'invoice', '1006', '' ), 'deleted there: no copy stands in' );
		$this->assertNull( ZEST_Book::saved_doc( 'invoice', '9999', '' ) );
	}

	public function test_a_document_is_found_by_exactly_its_number(): void {
		$this->db->invoice( 9, array( 'invoice_number' => '0001601' ) );
		$this->db->invoice( 10, array( 'invoice_number' => '11601' ) );
		$this->assertSame( '9', ZEST_Book::saved_doc( 'invoice', '', '1601' )['id'], 'zeros before it aside' );
		$this->assertNull( ZEST_Book::saved_doc( 'invoice', '', '601' ) );
		$this->assertNull( ZEST_Book::saved_doc( 'invoice', '', '%' ) );
	}

	public function test_a_saved_estimate_is_this_apps_own_row(): void {
		$this->db->estimate( array( 'updated_at' => '2026-01-19 09:30:00', 'customer_city' => 'Springfield' ) );
		$this->db->ledger_estimate( 501, array( 'status_label' => 'viewed' ) );
		$d = ZEST_Book::saved_doc( 'estimate', '501', '' );
		$this->assertSame( array( '501', '1001', 'Morgan', 'Example', 'Springfield', '200', 'viewed', 0 ), array( $d['id'], $d['estimate_number'], $d['fname'], $d['lname'], $d['city'], $d['amount']['amount'], $d['ui_status'], $d['vis_state'] ) );
		$this->assertSame( array( 'at' => '2026-01-19T09:30:00Z', 'lines' => true, 'app' => true ), $d['_saved'] );
		$this->assertSame( '501', ZEST_Book::saved_doc( 'estimate', '', '1001' )['id'] );
		$this->db->in->query( 'UPDATE wp_zana_ledger_estimates SET vis_state = 1' );
		$this->assertNull( ZEST_Book::saved_doc( 'estimate', '501', '' ), 'deleted in the billing system: the app\'s row does not stand in for it' );
	}

	/** The copies are written in the business's own currency. */
	public function test_the_currency_is_the_businesss(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency' => 'EUR' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( 'EUR', ZEST_Book::fb_lines( self::lines( array( 'Widget', '', 1, 5 ) ) )[0]['unit_cost']['code'] );
	}
}
