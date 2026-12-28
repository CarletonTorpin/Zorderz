<?php
/**
 * What a customer reads of a Document desk document: the company, the paper, its money, the ways to pay, and never a
 * team field, an unescaped word or a figure that is not sure.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';

final class EstimateDeskPaperTest extends TestCase {

	const SALES = 2;
	const ID    = 'd_aaaaaaaaaaaaaaaaaaaa';

	protected function setUp(): void {
		zdz_test_deskcore_start( array( self::SALES => array( 'zdz_sales', 'BB', 'Jordan' ) ) );
	}

	protected function tearDown(): void {
		zdz_test_deskcore_end();
	}

	private function row( array $over = array() ): array {
		return $over + array(
			'id' => self::ID, 'kind' => 'invoice', 'number' => 'DESK-I-0105-R4HW', 'version' => 3, 'status' => 'draft', 'created_by' => self::SALES, 'total_cents' => 20000,
			'fb_state' => 'waiting', 'fb_id' => '', 'fb_note' => '', 'fb_checked' => 0, 'approved_at' => '', 'view_at' => '',
		);
	}

	private function body( array $over = array() ): array {
		return $over + array(
			'customer' => array( 'name' => 'Morgan Example', 'company' => 'Example Hall', 'email' => 'morgan@example.com', 'phone' => '555-0111', 'fax' => '555-0112', 'street' => '111 Main St', 'city' => 'Springfield', 'state' => 'ST', 'zip' => '00000', 'note' => 'likes blue' ),
			'lines'    => array( array( 'name' => 'Widget', 'description' => "Blue\n12x24", 'qty' => '2', 'rate_cents' => 10000 ) ),
			'notes'    => 'Thank you', 'terms' => 'Due upon completion', 'reference' => '00000-WI', 'issued' => '2026-01-05', 'due' => '2026-02-04',
			'for'      => array( 'id' => self::SALES, 'name' => 'Jordan', 'initials' => 'BB' ), 'made_by' => array( 'id' => self::SALES, 'name' => 'Jordan', 'initials' => 'BB' ),
		);
	}

	private function pay( int $cents, array $over = array() ): array {
		static $n = 0;
		$n++;
		return $over + array(
			'id' => 'p_' . str_pad( strtr( (string) $n, '0123456789', 'abcdefghij' ), 20, 'q', STR_PAD_LEFT ), 'doc_id' => self::ID, 'amount_cents' => $cents, 'paid_on' => '2026-01-06', 'method' => 'check', 'void' => 0,
			'created_by' => self::SALES, 'created_at' => '2026-01-06T10:00:00Z', 'fb_state' => 'waiting', 'fb_checked' => 0, 'fb_at' => '',
			'sealed' => ZEST_Docs_Gate::seal( array( 'check_no' => '4711', 'note' => 'in person', 'by_name' => 'Jordan' ) ),
		);
	}

	/** A private part of the desk. */
	private function inner( string $method, ...$args ) {
		$m = new ReflectionMethod( 'ZEST_Desk', $method );
		$m->setAccessible( true );
		return $m->invoke( null, ...$args );
	}

	private function profile( array $profile ): void {
		ZDZ_Business_Profile::set( $profile );
		ZDZ_Business_Profile::flush();
	}

	/** The business's logo for a white page. */
	private function logo( string $url ): void {
		$this->profile( array( 'identity' => array( 'trading_name' => 'Example Co' ), 'brand' => array( 'logo' => array( 'wide' => array( 'dark' => $url ) ) ) ) );
	}

	/* ---- the company ---- */

	public function test_the_company_is_the_business_profile_s(): void {
		$this->profile( array( 'identity' => array( 'trading_name' => 'Example Co' ), 'contact' => array( 'phone' => '555-0100', 'address' => array( 'street' => '1 Example Way', 'locality' => 'Northtown', 'region' => 'ST', 'postal' => '00001' ) ) ) );
		$this->assertSame( array( 'name' => 'Example Co', 'lines' => array( '1 Example Way', 'Northtown, ST  00001', '555-0100' ) ), ZEST_Desk::business(), 'the address with its postal code, then the phone' );
		$this->assertSame( 'Example Co', ZEST_Desk::logo_alt() );
	}

	public function test_a_business_that_typed_nothing_yet_still_has_a_paper(): void {
		$this->profile( array( 'identity' => array( 'trading_name' => '' ), 'contact' => array( 'phone' => '' ) ) );
		$this->assertSame( array(), array_filter( ZEST_Desk::business()['lines'], static function ( $l ) { return '' === trim( $l ); } ), 'no empty line' );
		$this->assertSame( '', ZEST_Desk::phone() );
		$html = ZEST_Desk::email_html( ZEST_Desk::customer_doc( $this->row(), $this->body() ), '', '', ZEST_Desk::business() );
		$this->assertStringContainsString( 'To pay, reply to this email or call us.', $html );
		$this->assertStringNotContainsString( 'call us at', $html );
	}

	public function test_only_a_safe_logo_address_is_used(): void {
		foreach ( array( 'https://app.example.com/logo.png' => 'https://app.example.com/logo.png', 'http://app.example.com/logo.png' => '', 'javascript:alert(1)' => '', '' => '' ) as $given => $used ) {
			$this->logo( $given );
			$this->assertSame( $used, ZEST_Desk::logo_url(), $given );
		}
	}

	/* ---- the document as its customer has it ---- */

	public function test_a_customer_is_given_no_team_field(): void {
		$doc = ZEST_Desk::customer_doc( $this->row( array( 'fb_note' => 'no_salesperson: x' ) ), $this->body(), array( $this->pay( 5000 ) ) );
		foreach ( array( 'for', 'for_implied', 'salesperson', 'by', 'ask_maker', 'changeable', 'customer_balance', 'fb_client', 'old', 'temp_number' ) as $k ) {
			$this->assertArrayNotHasKey( $k, $doc, $k );
		}
		$this->assertArrayNotHasKey( 'note', $doc['customer'] );
		$this->assertArrayNotHasKey( 'fax', $doc['customer'] );
		$all = json_encode( $doc );
		foreach ( array( 'Jordan', '4711', 'in person', 'likes blue', 'no_salesperson' ) as $private ) {
			$this->assertStringNotContainsString( $private, $all, $private );
		}
		$this->assertSame( array( array( 'amount_cents' => 5000, 'paid_on' => '2026-01-06', 'method' => 'check' ) ), $doc['received'] );
		$this->assertSame( array( '200.00', '50.00', '150.00' ), array( $doc['totals']['total'], $doc['totals']['paid'], $doc['totals']['due'] ) );
	}

	public function test_the_total_is_worked_out_from_the_lines_and_never_taken_from_the_store(): void {
		$log = ini_set( 'error_log', '/dev/null' );
		$doc = ZEST_Desk::customer_doc( $this->row( array( 'total_cents' => 1 ) ), $this->body() );
		ini_set( 'error_log', (string) $log );
		$this->assertSame( array( '200.00', '200.00' ), array( $doc['totals']['total'], $doc['totals']['due'] ) );
	}

	public function test_a_paper_says_what_its_customer_needs_and_escapes_it(): void {
		$evil = '<script>alert("1")</script>';
		$body = $this->body( array( 'notes' => $evil, 'terms' => $evil, 'reference' => $evil, 'lines' => array( array( 'name' => $evil, 'description' => $evil, 'qty' => '1', 'rate_cents' => 123456 ) ) ) );
		$body['customer'] = array( 'name' => $evil, 'company' => $evil . '2', 'street' => $evil, 'city' => $evil, 'state' => $evil, 'zip' => $evil, 'ship_street' => $evil, 'ship_city' => $evil, 'country' => $evil ) + $body['customer'];
		$html = ZEST_Desk::paper_html( ZEST_Desk::customer_doc( $this->row(), $body ), array( 'name' => $evil, 'lines' => array( $evil ) ), 'https://app.example.com/"><script>' );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertGreaterThan( 12, substr_count( $html, '&lt;script&gt;' ) );
		foreach ( array( '$1,234.56', 'Billed To', 'Ship To', 'Date of Issue', '01/05/2026', 'Invoice number', 'DESK-I-0105-R4HW', 'Due February 4, 2026', 'Amount Due (USD)' ) as $has ) {
			$this->assertStringContainsString( $has, $html, $has );
		}
	}

	public function test_an_estimate_s_paper_has_no_due_date_and_no_payments(): void {
		$doc  = ZEST_Desk::customer_doc( $this->row( array( 'kind' => 'estimate', 'number' => 'DESK-E-0105-R4HW' ) ), $this->body(), array( $this->pay( 5000 ) ) );
		$html = ZEST_Desk::paper_html( $doc, ZEST_Desk::business() );
		foreach ( array( 'Prepared For', 'Estimate Date', 'Estimate number', 'Estimate Total (USD)' ) as $has ) {
			$this->assertStringContainsString( $has, $html, $has );
		}
		foreach ( array( 'Due February', 'Amount Paid', 'Amount Due', 'Payments received' ) as $not ) {
			$this->assertStringNotContainsString( $not, $html, $not );
		}
		$this->assertArrayNotHasKey( 'received', $doc );
	}

	public function test_the_company_name_is_not_printed_twice_for_a_customer_who_is_one(): void {
		$body                        = $this->body();
		$body['customer']['name']    = 'Example  Hall';
		$body['customer']['company'] = 'EXAMPLE HALL';
		$sheet                       = $this->inner( 'pdf_sheet', ZEST_Desk::customer_doc( $this->row(), $body ) );
		$this->assertSame( array( 'Example  Hall', '111 Main St', 'Springfield, ST 00000' ), $sheet['to'] );
	}

	/** The billing system will give the number later, or nobody ever will: only the first is temporary. */
	public function test_a_number_is_called_temporary_only_when_another_is_to_come(): void {
		$doc = ZEST_Desk::customer_doc( $this->row(), $this->body() );
		$this->assertSame( ZEST_Desk::billing_connected(), $doc['temporary'] );
		$this->assertSame( '', ZEST_Desk::temp_note( array( 'temporary' => false ) + $doc ) );
		$this->assertStringStartsWith( 'This invoice number is temporary', ZEST_Desk::temp_note( array( 'temporary' => true ) + $doc ) );
		$this->assertStringStartsWith( 'This estimate number is temporary', ZEST_Desk::temp_note( array( 'temporary' => true, 'kind' => 'estimate' ) + $doc ) );
		$this->assertStringContainsString( 'Temporary invoice number', ZEST_Desk::paper_html( array( 'temporary' => true ) + $doc, ZEST_Desk::business() ) );
	}

	public function test_money_and_dates_are_written_as_the_business_writes_them(): void {
		$this->profile( array( 'identity' => array( 'trading_name' => 'Example Co' ), 'locale' => array( 'currency' => 'EUR', 'currency_sign' => '€', 'date_format' => 'j/n/Y', 'number_format' => '1.234,56' ) ) );
		$body = $this->body( array( 'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'rate_cents' => 123456 ) ) ) );
		$html = ZEST_Desk::paper_html( ZEST_Desk::customer_doc( $this->row(), $body ), ZEST_Desk::business() );
		foreach ( array( 'Amount Due (EUR)', '€1.234,56', '05/01/2026', 'Due 4 February 2026' ) as $has ) {
			$this->assertStringContainsString( $has, $html, $has );
		}
	}

	public function test_a_quantity_is_printed_with_the_business_s_own_decimal_mark(): void {
		$doc = ZEST_Desk::customer_doc( $this->row(), $this->body( array( 'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1.5', 'rate_cents' => 123456 ) ) ) ) );
		$this->assertSame( array( 'Widget', '', '$1,234.56', '1.5', '$1,851.84' ), $this->inner( 'pdf_sheet', $doc )['lines'][0] );
		$this->assertStringContainsString( '>1.5</td>', ZEST_Desk::paper_html( $doc, ZEST_Desk::business() ) );
		$this->profile( array( 'identity' => array( 'trading_name' => 'Example Co' ), 'locale' => array( 'currency' => 'EUR', 'currency_sign' => '€', 'number_format' => '1.234,56' ) ) );
		$this->assertSame( array( 'Widget', '', '€1.234,56', '1,5', '€1.851,84' ), $this->inner( 'pdf_sheet', $doc )['lines'][0] );
		$this->assertStringContainsString( '>1,5</td>', ZEST_Desk::paper_html( $doc, ZEST_Desk::business() ) );
		$this->assertSame( '1.5', $doc['lines'][0]['qty'], 'what is stored and sent keeps its point' );
	}

	/* ---- what is paid and owed ---- */

	public function test_while_only_the_desk_knows_of_an_invoice_its_own_figures_count(): void {
		$pays = array( $this->pay( 5000 ), $this->pay( 2500 ), $this->pay( 9999, array( 'void' => 1 ) ) );
		foreach ( array( 'waiting', 'sending', 'void' ) as $state ) {
			$b = ZEST_Desk::balance( $this->row( array( 'fb_state' => $state ) ), $this->body(), $pays );
			$this->assertSame( array( 'desk', 7500, 12500, 0, 0 ), array( $b['state'], $b['paid'], $b['due'], $b['before'], $b['other'] ), $state );
		}
		$this->assertSame( 0, ZEST_Desk::balance( $this->row(), $this->body(), array( $this->pay( 99999 ) ) )['due'], 'never less than nothing' );
	}

	/** No copy of the billing system's on this site says what it has: then no figure is told. */
	public function test_an_invoice_the_billing_system_may_have_is_never_told_a_guess(): void {
		foreach ( array( array( 'fb_state' => 'done', 'fb_id' => '501' ), array( 'fb_state' => 'done', 'fb_id' => 'manual' ), array( 'fb_state' => 'check' ), array( 'fb_state' => 'waiting', 'fb_checked' => 1 ), array( 'fb_state' => 'sending', 'fb_checked' => 1 ) ) as $over ) {
			$row = $this->row( $over );
			$b   = ZEST_Desk::balance( $row, $this->body(), array( $this->pay( 5000 ) ) );
			$this->assertSame( 'unsure', $b['state'], json_encode( $over ) );
			$this->assertContains( $b['why'], array( 'cannot', 'differs' ) );
			$doc = ZEST_Desk::customer_doc( $row, $this->body(), array( $this->pay( 5000 ) ) );
			$w   = ZEST_Desk::money_words( $doc );
			$this->assertSame( array( true, 'For your current balance, call us at 555-0100.', array(), '' ), array( $w['unsure'], $w['balance'], $w['how'], $w['note'] ) );
			$html = ZEST_Desk::paper_html( $doc, ZEST_Desk::business() );
			$this->assertStringNotContainsString( 'Amount Due', $html );
			$this->assertStringNotContainsString( '$150.00', $html );
			$this->assertStringContainsString( 'call us at <span style="white-space:nowrap;">555-0100</span>', $html );
			$this->assertNull( $this->inner( 'pdf_sheet', $doc )['big'] );
		}
	}

	public function test_what_was_received_is_listed_and_how_to_pay_only_while_something_is_owed(): void {
		$GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] = array( array( 'label' => 'Card:', 'text' => "call us\nat {phone}" ), array( 'label' => 'Check', 'text' => 'to Example Co' ) );
		$some = ZEST_Desk::money_words( ZEST_Desk::customer_doc( $this->row(), $this->body(), array( $this->pay( 2500, array( 'paid_on' => '2026-01-08' ) ), $this->pay( 5000, array( 'method' => 'card' ) ) ) ) );
		$this->assertSame( array( array( 'January 6, 2026', 'Card', '$50.00' ), array( 'January 8, 2026', 'Check', '$25.00' ) ), $some['rows'], 'oldest first, in the customer s words' );
		$this->assertSame( 'Balance due: $125.00', $some['balance'] );
		$this->assertSame( array( array( 'Card:', 'call us, at 555-0100' ), array( 'Check:', 'to Example Co' ) ), $some['how'] );
		$this->assertSame( 'Please put DESK-I-0105-R4HW on your payment.', $some['note'] );
		$all = ZEST_Desk::money_words( ZEST_Desk::customer_doc( $this->row(), $this->body(), array( $this->pay( 20000 ) ) ) );
		$this->assertSame( array( 'Paid in full. Thank you!', array(), '' ), array( $all['balance'], $all['how'], $all['note'] ) );
	}

	/* ---- the ways to pay ---- */

	public function test_how_to_pay_is_empty_until_the_business_writes_it(): void {
		$this->assertSame( array(), ZEST_Desk::how_to_pay() );
		$GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] = array( array( 'label' => 'Card', 'text' => 'call {phone}' ), array( 'label' => 'Check', 'text' => 'by post' ) );
		$this->profile( array( 'identity' => array( 'trading_name' => 'Example Co' ), 'contact' => array( 'phone' => '' ) ) );
		$this->assertSame( array( array( 'label' => 'Check', 'text' => 'by post' ) ), ZEST_Desk::how_to_pay(), 'without a phone, the row that needs one is not shown' );
	}

	/** @dataProvider rows_of_how_to_pay */
	public function test_rows_of_how_to_pay_are_checked( array $rows, string $why, int $kept ): void {
		$got = ZEST_Desk::check_pay_lines( $rows );
		$this->assertSame( array( $why, $kept ), array( $got['why'], count( $got['rows'] ) ) );
	}

	public static function rows_of_how_to_pay(): array {
		$row = static function ( $label, $text ): array { return array( 'label' => $label, 'text' => $text ); };
		return array(
			'empty rows are skipped'  => array( array( $row( '', '' ), $row( ' ', "\n" ), 'x', null, array() ), '', 0 ),
			'a label alone'           => array( array( $row( 'Card', '' ) ), 'empty', 0 ),
			'a text alone'            => array( array( $row( '', 'call us' ) ), 'empty', 0 ),
			'a long label'            => array( array( $row( str_repeat( 'x', 41 ), 'a' ) ), 'long', 0 ),
			'a long text'             => array( array( $row( 'Card', str_repeat( 'x', 301 ) ) ), 'long', 0 ),
			'too many'                => array( array_fill( 0, 7, $row( 'Card', 'call us' ) ), 'long', 6 ),
			'a text that is no text'  => array( array( $row( 'Card', array( 'x' ) ) ), 'empty', 0 ),
			'at the limits'           => array( array( $row( str_repeat( 'x', 40 ), str_repeat( 'y', 300 ) ) ), '', 1 ),
		);
	}

	public function test_a_way_to_pay_needs_a_sound_key_and_a_label(): void {
		$got = ZEST_Desk::clean_pay_methods( array(
			array( 'key' => 'transfer', 'label' => ' Bank  transfer ', 'number' => '1' ), array( 'key' => 'transfer', 'label' => 'again' ), array( 'key' => 'Card', 'label' => 'x' ), array( 'key' => '1card', 'label' => 'x' ),
			array( 'key' => str_repeat( 'a', 25 ), 'label' => 'x' ), array( 'key' => 'card', 'label' => '' ), array( 'key' => array( 'card' ), 'label' => 'x' ), 'card', array( 'key' => 'card', 'label' => 'Card', 'said' => 'By card', 'billing' => 'Credit Card' ),
		) );
		$this->assertSame( array(
			'transfer' => array( 'key' => 'transfer', 'label' => 'Bank transfer', 'said' => 'Bank transfer', 'number' => true, 'billing' => 'Bank transfer' ),
			'card'     => array( 'key' => 'card', 'label' => 'Card', 'said' => 'By card', 'number' => false, 'billing' => 'Credit Card' ),
		), $got );
		$this->assertSame( array(), ZEST_Desk::clean_pay_methods( 'phone' ) );
		$many = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$many[] = array( 'key' => 'k' . $i, 'label' => 'x' );
		}
		$this->assertCount( ZEST_Desk::PAY_METHODS_MAX, ZEST_Desk::clean_pay_methods( $many ) );
	}

	/** An app may take ways off or add its own; one that empties the list by mistake does not stop payments. */
	public function test_the_filter_over_the_ways_to_pay(): void {
		$this->assertSame( array( 'card', 'check', 'cash', 'transfer' ), array_keys( ZEST_Desk::pay_methods() ) );
		$GLOBALS['zdz_test_filters']['zest_desk_pay_methods'] = static function ( $rows ) { return array( $rows[1], array( 'key' => 'card', 'label' => 'Card' ) ); };
		$this->assertSame( array( 'check', 'card' ), array_keys( ZEST_Desk::pay_methods() ) );
		$GLOBALS['zdz_test_filters']['zest_desk_pay_methods'] = static function () { return null; };
		$this->assertSame( array( 'card', 'check', 'cash', 'transfer' ), array_keys( ZEST_Desk::pay_methods() ) );
	}

	/* ---- the PDF's sheet ---- */

	public function test_the_sheet_a_pdf_is_made_from(): void {
		$GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] = array( array( 'label' => 'Check', 'text' => 'to Example Co' ) );
		$s = $this->inner( 'pdf_sheet', ZEST_Desk::customer_doc( $this->row(), $this->body(), array( $this->pay( 5000 ) ) ) );
		$this->assertSame( array( 'title', 'noun', 'number', 'logo', 'biz', 'to_label', 'to', 'ship_label', 'ship', 'dates', 'refs', 'big', 'small', 'cols', 'lines', 'totals', 'totals_note', 'approved', 'pays_label', 'pays', 'balance', 'how_label', 'how', 'how_note', 'notes_label', 'notes', 'terms_label', 'terms' ), array_keys( $s ) );
		$this->assertSame( 'Invoice DESK-I-0105-R4HW from Example Co', $s['title'] );
		$this->assertSame( array( 'Morgan Example', 'Example Hall', '111 Main St', 'Springfield, ST 00000' ), $s['to'] );
		$this->assertSame( array( array( 'Date of Issue', '01/05/2026', false ), array( '', 'Due February 4, 2026', true ) ), $s['dates'] );
		$this->assertSame( array( array( 'Widget', "Blue\n12x24", '$100.00', '2', '$200.00' ) ), $s['lines'] );
		$this->assertSame( array( 'Amount Due (USD)', '$150.00' ), $s['big'] );
		$this->assertSame( array( '', '', array() ), array( $s['totals_note'], $s['logo'], $s['ship'] ) );
		$this->assertSame( array( array( 'January 6, 2026', 'Check', '$50.00' ) ), $s['pays'] );
		$this->assertStringNotContainsString( '4711', json_encode( $s ) );
		$e = $this->inner( 'pdf_sheet', ZEST_Desk::customer_doc( $this->row( array( 'kind' => 'estimate', 'approved_at' => '2026-01-07T12:00:00Z' ) ), $this->body() ) );
		$this->assertSame( array( 'Approved on January 7, 2026', array(), array(), '' ), array( $e['approved'], $e['pays'], $e['how'], $e['balance'] ) );
	}

	/** A logo is read from this server's own folders only, and only a picture the PDF can hold. */
	public function test_a_logo_file_never_leaves_its_folder(): void {
		$dir = sys_get_temp_dir() . '/zdz-desk-uploads-' . getmypid();
		$GLOBALS['zdz_test_uploads'] = $dir;   // every test file's uploads folder reads this
		$up  = wp_upload_dir( null, false );
		$this->assertSame( $dir, $up['basedir'] );
		$base   = str_replace( 'http://', 'https://', (string) $up['baseurl'] );
		$secret = $dir . '-secret.png';
		mkdir( $dir . '/a', 0700, true );
		$files = array( $dir . '/a/logo.png', $dir . '/a/logo.svg', $secret );
		foreach ( $files as $f ) {
			file_put_contents( $f, 'x' );
		}
		$got = array();
		foreach ( array( '/a/logo.png', '/a/logo.png?v=2', '/a/logo.svg', '/a/none.png', '/../' . basename( $secret ) ) as $p ) {
			$this->logo( $base . $p );
			$got[ $p ] = basename( $this->inner( 'logo_file' ) );
		}
		$this->logo( 'https://cdn.example.com/wp-content/uploads/a/logo.png' );
		$got['elsewhere'] = $this->inner( 'logo_file' );
		array_map( 'unlink', $files );
		rmdir( $dir . '/a' );
		rmdir( $dir );
		unset( $GLOBALS['zdz_test_uploads'] );
		$this->assertSame( array( '/a/logo.png' => 'logo.png', '/a/logo.png?v=2' => 'logo.png', '/a/logo.svg' => '', '/a/none.png' => '', '/../' . basename( $secret ) => '', 'elsewhere' => '' ), $got );
	}

	/* ---- nothing goes out that could not be checked ---- */

	public function test_when_the_gate_code_finder_fails_no_pdf_is_made_and_the_page_is_told(): void {
		$doc = ZEST_Desk::customer_doc( $this->row(), $this->body() );
		$this->assertTrue( ZEST_Desk::texts_checked() );
		$p = new ReflectionProperty( 'ZEST_Desk', 'unchecked' );
		$p->setAccessible( true );
		$p->setValue( null, true );
		$this->assertFalse( ZEST_Desk::texts_checked() );
		$this->assertSame( array( 'ok' => false, 'why' => 'error' ), ZEST_Desk::customer_pdf( $doc ) );
		ZEST_Desk::flush();
		$this->assertTrue( ZEST_Desk::texts_checked(), 'one request s failure is not the next one s' );
	}

	public function test_an_estimate_is_never_held_back_as_an_invoice_is(): void {
		$this->assertFalse( ZEST_Desk::invoice_held( $this->row( array( 'kind' => 'estimate' ) ), $this->body() ) );
	}
}
