<?php
/**
 * One document as the sealed history keeps it (ZEST_History_Body), out of every door it comes through: FreshBooks' own answer
 * (ZEST_History_FreshBooks), Estimates' row, the ledger's summary. What is cut, what is refused, what stays readable, and how a
 * number is found again without being kept.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
require_once __DIR__ . '/support/desk-core-doubles.php';

final class HistoryBodyTest extends TestCase {

	const AT = '2026-02-05T10:00:00Z';

	/** @var ZEST_History_FreshBooks */
	private $fb;

	protected function setUp(): void {
		zdz_test_deskcore_start( array( 1 => array( 'administrator', 'OW', 'Alex' ) ) );
		$this->fb = new ZEST_History_FreshBooks( new stdClass() );
	}
	protected function tearDown(): void { zdz_test_deskcore_end(); }

	private static function money( float $v ): array { return array( 'amount' => number_format( $v, 2, '.', '' ), 'code' => 'USD' ); }
	private static function doc( array $over = array() ): array {
		return $over + array(
			'estimateid' => 501, 'estimate_number' => '0016', 'customerid' => 77, 'fname' => 'Morgan', 'lname' => 'Example', 'organization' => 'Example Co', 'street' => '1 Example Street', 'street2' => '555-0100', 'city' => 'Exampleville',
			'create_date' => '2026-02-01', 'updated' => '2026-02-03 09:00:00', 'ui_status' => 'Sent', 'currency_code' => 'usd', 'amount' => self::money( 211.0 ), 'discount_total' => self::money( -10.0 ), 'notes' => 'Thank you', 'terms' => 'Net 30', 'po_number' => 'PO-1',
			'lines' => array( array( 'name' => 'Widget', 'description' => 'blue', 'qty' => '2.00', 'unit_cost' => self::money( 100.0 ), 'amount' => self::money( 200.0 ), 'taxName1' => 'Sales tax', 'taxAmount1' => '10.5' ), array( 'name' => '', 'description' => '' ) ),
		);
	}
	private function body( array $doc, string $kind = 'estimate', ?array $sent = null ): array {
		$b = $this->fb->read( $kind, $doc, $sent );
		$this->assertTrue( $b['ok'], json_encode( $b ) );
		return $b['body'];
	}
	private static function wire( array $body, array $people = array() ): array { return ZEST_History_Body::wire( $body, 'walk', array(), $people, '12345678', self::AT ); }

	public function test_the_billing_systems_own_estimate(): void {
		$b = $this->body( self::doc() );
		$this->assertSame( array( '501', '0016', '77', 30, '2026-02-03 09:00:00' ), array( $b['fb_id'], $b['number'], $b['client_id'], $b['grade'], $b['fb_updated'] ) );
		$this->assertSame( array( 'Morgan Example', '555-0100', '' ), array( $b['customer']['name'], $b['customer']['phone'], $b['customer']['street2'] ), 'a second address line that is a phone number is the phone' );
		$this->assertSame( array( array( 'name' => 'Widget', 'description' => 'blue', 'qty' => '2', 'rate_cents' => 10000, 'amount_cents' => 20000, 'taxes' => array( array( 'Sales tax', '10.5' ) ) ) ), $b['lines'], 'and a line that says nothing is none' );
		$this->assertSame( array( 20000, 21100, 1000, 1100, 'sent', 'USD' ), array( $b['subtotal_cents'], $b['amount_cents'], $b['discount_cents'], $b['adjust_cents'], $b['status'], $b['currency'] ) );
	}

	public function test_an_invoice_keeps_its_money_and_the_estimate_it_was_made_from(): void {
		$b = $this->body( array( 'invoiceid' => 9001, 'invoice_number' => '77', 'estimateid' => 501, 'v3_status' => 'partial', 'paid' => self::money( 50.0 ), 'outstanding' => self::money( 161.0 ), 'due_date' => '2026-03-01', 'date_paid' => '0000-00-00', 'vis_state' => 2 ) + self::doc(), 'invoice' );
		$this->assertSame( array( '9001', '501', 'partial', 5000, 16100, '2026-03-01', '', 2 ), array( $b['fb_id'], $b['estimate_id'], $b['status'], $b['paid_cents'], $b['outstanding_cents'], $b['due'], $b['paid_on'], $b['vis_state'] ) );
	}

	public function test_a_part_of_an_answer_is_never_a_document(): void {
		$no = function ( array $d, ?array $sent = null ): string { return (string) ( $this->fb->read( 'estimate', $d, $sent )['why'] ?? 'ok' ); };
		$this->assertSame( 'partial', $no( array( 'updated' => '' ) + self::doc() ), 'no stamp' );
		$this->assertSame( 'partial', $no( array( 'lines' => array() ) + self::doc() ), 'no lines beside a total' );
		$this->assertSame( 'ok', $no( array( 'lines' => array(), 'amount' => self::money( 0 ) ) + self::doc() ), 'none, and nothing to pay: that is the document' );
		$this->assertSame( 'no_id', $no( array( 'estimateid' => '' ) + self::doc() ) );
		$this->assertSame( 'temp_number', $no( array( 'estimate_number' => 'DESK-E-0105-R4HW' ) + self::doc() ), 'the desk\'s own is in the desk\'s store' );
		$b = $this->body( array( 'lines' => null ) + self::doc(), 'estimate', self::doc()['lines'] );
		$this->assertSame( array( 25, 'Widget' ), array( $b['grade'], $b['lines'][0]['name'] ), 'an answer without lines, with those that were sent' );
	}

	/** Estimates' own row, and what the ledger knows of it. */
	public function test_estimates_row_and_the_ledgers_summary(): void {
		$row = array( 'id' => 5, 'billing_doc_id' => '501', 'billing_doc_num' => '16', 'customer_name' => 'Morgan Example', 'items_json' => '[{"description":"Widget","sub_description":"blue","unit_price":100,"quantity":2}]', 'notes' => 'Hi', 'terms' => '', 'reference' => '', 'status' => 'sent', 'created_at' => '2026-02-01 10:00:00' );
		$led = array( 'estimate_id' => 501, 'estimate_number' => '16', 'customer_id' => 77, 'customer_name' => 'Morgan Example', 'city' => 'Exampleville', 'est_date' => '2026-02-01', 'amount' => '200.00', 'status_label' => 'viewed', 'accepted' => 0, 'invoiced' => 0, 'vis_state' => 0, 'fb_updated' => '2026-02-03 09:00:00' );
		$b   = ZEST_History_Body::from_row( $row, $led )['body'];
		$this->assertSame( array( 10, '', 20000, 'viewed', 'Widget', '77' ), array( $b['grade'], $b['fb_updated'], $b['amount_cents'], $b['status'], $b['lines'][0]['name'], $b['client_id'] ) );
		$b = ZEST_History_Body::from_row( $row, array( 'amount' => '250.00' ) + $led )['body'];
		$this->assertSame( array( 25000, array(), '', 0 ), array( $b['amount_cents'], $b['lines'], $b['notes'], $b['lines_kept'] ), 'changed there since: this row\'s words are not the document\'s any more' );
		$this->assertSame( 'no_total', ZEST_History_Body::from_row( array( 'items_json' => '' ) + $row, null )['why'] );
		$s = ZEST_History_Body::from_ledger( array( 'accepted' => 1 ) + $led )['body'];
		$this->assertSame( array( 0, 'accepted', 20000, 'Exampleville', 'Morgan Example' ), array( $s['grade'], $s['status'], $s['amount_cents'], $s['customer']['city'], $s['customer']['name'] ) );
	}

	public function test_what_goes_into_a_readable_column(): void {
		$lines = array( array( 'name' => 'Location - Exampleville (AA/ZZ)', 'description' => '', 'qty' => '1', 'unit_cost' => self::money( 0 ) ), self::doc()['lines'][0] );
		$w     = self::wire( $this->body( array( 'lines' => $lines, 'ui_status' => 'Something New' ) + self::doc() ), array( 'AA' => true ) );
		$i     = $w['item'];
		$this->assertSame( array( 'AA', 'other', 21100, '2026-02-01', null ), array( $i['codes'], $i['status'], $i['total_cents'], $i['issued'], $i['due'] ), 'a code that is nobody\'s here is not told, nor a word the store does not know' );
		$plain = json_encode( array_diff_key( $i, array( 'body' => 1, 'label' => 1 ) ) );
		foreach ( array( 'Morgan', 'Example', '0016', 'PO-1', 'Thank' ) as $x ) {
			$this->assertStringNotContainsString( $x, $plain );
		}
		$this->assertStringStartsWith( 's1:', $i['body'] );
		$this->assertSame( 'Something New', ucwords( ZEST_Docs_Gate::unseal( $i['body'] )['status'] ), 'the sealed text has it as it is' );
	}

	public function test_access_codes_are_cut_before_anything_is_locked(): void {
		$w = self::wire( $this->body( array( 'notes' => 'Gate code: 4821', 'po_number' => 'lockbox 9377' ) + self::doc() ) );
		$b = ZEST_Docs_Gate::unseal( $w['item']['body'] );
		$this->assertStringNotContainsString( '4821', json_encode( $b ) );
		$this->assertStringNotContainsString( '9377', json_encode( $b ) );
	}

	public function test_the_same_document_through_two_doors_is_the_same(): void {
		$a = self::wire( $this->body( self::doc() ) );
		$b = ZEST_History_Body::wire( $this->body( self::doc() ), 'http', array( 'email' => 'morgan@example.com', 'phone' => '555-0199' ), array(), '12345678', '2026-02-06T10:00:00Z' );
		$this->assertSame( $a['print'], $b['print'], 'the customer list\'s details and the door do not count' );
		$x = ZEST_Docs_Gate::unseal( $b['item']['body'] )['customer'];
		$this->assertSame( array( 'morgan@example.com', '555-0100' ), array( $x['email'], $x['phone'] ), 'only what the document itself lacks is taken from the list' );
		$c = self::wire( $this->body( array( 'notes' => 'Another' ) + self::doc() ) );
		$this->assertNotSame( $a['print'], $c['print'] );
	}

	public function test_a_document_past_the_limits_is_a_summary_that_says_so(): void {
		$many = array_fill( 0, ZEST_History_Body::MAX_LINES + 1, self::doc()['lines'][0] );
		foreach ( array( array( 'lines' => $many ), array( 'notes' => str_repeat( 'word ', 5000 ) ) ) as $over ) {
			$w = self::wire( $this->body( $over + self::doc() ) );
			$b = ZEST_Docs_Gate::unseal( $w['item']['body'] );
			$this->assertSame( array( 0, 1, array(), 21100 ), array( $w['item']['has_lines'], $b['over'], $b['lines'], $b['amount_cents'] ), 'never cut quietly' );
			$this->assertLessThanOrEqual( ZEST_History_Body::MAX_LABEL, strlen( $w['item']['label'] ) );
		}
	}

	public function test_a_number_is_found_however_it_is_typed_and_never_kept(): void {
		$k = ZEST_History_Body::number_key( '0016' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}\z/', $k );
		foreach ( array( '16', '#16', ' # 0016', '000016' ) as $n ) {
			$this->assertSame( $k, ZEST_History_Body::number_key( $n ), $n );
		}
		$this->assertSame( ZEST_History_Body::number_key( 'INV-0007a' ), ZEST_History_Body::number_key( 'inv-7A' ) );
		$this->assertNotSame( $k, ZEST_History_Body::number_key( '160' ) );
		$this->assertSame( '', ZEST_History_Body::number_key( ' # ' ) );
		ZEST_Docs_Gate::$key = base64_encode( str_repeat( "\x02", 32 ) );
		$this->assertNotSame( $k, ZEST_History_Body::number_key( '0016' ), 'only this site\'s key finds it' );
	}

	public function test_the_check_code_is_the_one_the_gateways_script_says(): void {
		$v = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/gateway/contract-vectors.json' ), true );
		ZEST_Docs_Gate::$key = $v['derived_key']['sealing_key'];
		$this->assertSame( $v['history']['check_code'], ZEST_Docs_Gate::key_code() );
		ZEST_Docs_Gate::$key = 'not a key';
		$this->assertSame( '', ZEST_Docs_Gate::key_code() );
	}

	public function test_only_its_two_lists_are_ever_read(): void {
		$there = 'https://api.freshbooks.com/accounting/account/ex/';
		foreach ( array( 'estimates/estimates?page=1' => true, 'estimates/estimates/501?include[]=lines' => true, 'invoices/invoices/9001' => true, 'invoices/invoices' => false, 'users/clients' => false, 'estimates/estimates/501/x' => false ) as $p => $may ) {
			$this->assertSame( $may, $this->fb->may_ask( $there . $p ), $p );
		}
		foreach ( array( 'http://api.freshbooks.com/accounting/account/ex/estimates/estimates', 'https://api.freshbooks.com.example.com/accounting/account/ex/estimates/estimates', 'https://api.freshbooks.com/auth/oauth/token' ) as $u ) {
			$this->assertFalse( $this->fb->may_ask( $u ), $u );
		}
	}

	public function test_a_stamp_and_a_day_are_real_ones(): void {
		$this->assertSame( array( '2026-02-28 10:00:00', '', '', '' ), array_map( array( 'ZEST_History_Body', 'stamp' ), array( '2026-02-28T10:00:00Z', '2026-02-30 10:00:00', '2026-02-28', null ) ) );
		$this->assertSame( array( '2026-02-28', '', '', '' ), array_map( array( 'ZEST_History_Body', 'day' ), array( '2026-02-28', '2026-02-30', '0000-00-00', '20260228' ) ) );
	}
}
