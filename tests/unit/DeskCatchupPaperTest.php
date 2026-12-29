<?php
/**
 * What goes on a document the desk sends, whose name is on it, what a new customer is made with, and "What will be sent".
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupPaperTest extends DeskCatchupCase {

	/** What the billing system got for one document. */
	private function sent( array $o = array(), string $number = 'DESK-E-0304-PPRA' ): array {
		DeskLine::doc( $number, $o );
		DeskLine::run();
		$kind = 'E' === $number[5] ? 'estimate' : 'invoice';
		$all  = DeskLineBooks::created( $kind . 's' );
		return $all ? $all[0]['data'][ $kind ] : array();
	}

	private static function line( string $name, string $description = '', int $cents = 0 ): array { return array( 'name' => $name, 'description' => $description, 'qty' => '1', 'rate_cents' => $cents ); }

	/** The preview of a document that waits. */
	private function plan( string $id, array $row = array() ): array { return ZEST_Desk_Catchup::plan_for( $row + DeskLine::row( $id ), DeskLineGate::unseal( DeskLineStore::$bodies[ $id ] ) ); }

	/* ─────────────────────────── a business that writes no codes ─────────────────────────── */

	public function test_by_default_the_lines_go_as_typed_and_the_notes_end_with_the_earlier_number(): void {
		$e = $this->sent();
		$this->assertSame( array( 'Widgets' ), array_column( $e['lines'], 'name' ) );
		$this->assertSame( "Ring the side bell\nEarlier number: DESK-E-0304-PPRA (SB)", $e['notes'], 'with its salesperson\'s code, which nothing else on it says' );
	}

	public function test_the_business_words_that_line_itself_or_writes_none(): void {
		foreach ( array( 'Was no. {number}' => "Ring the side bell\nWas no. DESK-E-0304-PPRA (SB)", '' => 'Ring the side bell' ) as $words => $notes ) {
			DeskLine::reset();
			$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'earlier_number_line' => $words ) );
			ZDZ_Doc_Conventions::flush();
			$this->assertSame( $notes, $this->sent()['notes'] );
		}
	}

	public function test_a_document_without_notes(): void {
		$this->assertSame( 'Earlier number: DESK-E-0304-PPRA (SB)', $this->sent( array( 'body' => array( 'notes' => '' ) ) )['notes'] );
	}

	public function test_the_line_it_wrote_itself_is_known_again(): void {
		$is = static function ( string $l ): bool {
			return ZEST_Desk_Catchup::is_own_note_line( $l );
		};
		$this->assertSame( array( true, true ), array( $is( 'Earlier number: DESK-E-0304-PPRA (SB)' ), $is( 'Earlier number: DESK-E-0304-PPRA (sb)' ) ), 'with a code behind it' );
		$this->assertSame( array( true, true, false, false, false ), array( $is( 'Earlier number: DESK-E-0304-PPRA' ), $is( ' earlier number: desk-i-0304-ppra ' ), $is( 'Earlier number: 1001' ), $is( 'Earlier number: DESK-E-0304-PPRA, and more' ), $is( '' ) ) );
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'earlier_number_line' => 'Was no. {number} (desk)' ) );
		ZDZ_Doc_Conventions::flush();
		$this->assertTrue( $is( 'Was no. DESK-E-0304-PPRA (desk)' ) );
		$this->assertTrue( $is( 'Earlier number: DESK-E-0304-PPRA' ), 'one written before the business worded it' );
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'earlier_number_line' => '' ) );
		ZDZ_Doc_Conventions::flush();
		$this->assertFalse( $is( '' ) );
	}

	/* ─────────────────────────── one that does ─────────────────────────── */

	public function test_the_location_line_first_and_the_salespersons_line_last(): void {
		DeskLine::writes_codes();
		$e = $this->sent();
		$this->assertSame( array( 'Location', 'Springfield (SB)', '1', '0.00' ), array( $e['lines'][0]['name'], $e['lines'][0]['description'], $e['lines'][0]['qty'], $e['lines'][0]['unit_cost']['amount'] ) );
		$this->assertSame( 'Widgets', $e['lines'][1]['name'] );
		$this->assertSame( "Ring the side bell\nEarlier number: DESK-E-0304-PPRA\nPrepared by: SB", $e['notes'] );
	}

	public function test_an_updated_site_words_both_as_it_did(): void {
		DeskLine::writes_codes( true );
		$e = $this->sent();
		$this->assertSame( array( 'Location', 'Springfield - (SB)' ), array( $e['lines'][0]['name'], $e['lines'][0]['description'] ) );
		$this->assertSame( "Ring the side bell\nEarlier number: DESK-E-0304-PPRA\nSubmitted by: SB", $e['notes'] );
	}

	/** @dataProvider for_whom */
	public function test_in_whose_name( array $body, string $code ): void {
		DeskLine::writes_codes();
		$e = $this->sent( array( 'body' => $body ) );
		if ( '' === $code ) {
			$this->assertSame( array(), $e, 'nobody to credit: nothing is sent' );
		} else {
			$this->assertStringContainsString( '(' . $code . ')', $e['lines'][0]['description'] );
			$this->assertStringContainsString( 'Prepared by: ' . $code, $e['notes'] );
		}
	}

	public static function for_whom(): array {
		return array(
			'chosen on the desk, over who made it'       => array( array( 'for' => array( 'uid' => 8 ) ), 'RD' ),
			'nobody was asked: who made it'              => array( array( 'for' => null ), 'SB' ),
			'one without a code is never taken for them' => array( array( 'for' => array( 'uid' => 99 ) ), '' ),
			'nobody was chosen'                          => array( array( 'for' => array( 'uid' => 0 ) ), '' ),
			'made by somebody without a code'            => array( array( 'for' => null, 'made_by' => array( 'id' => 99, 'name' => 'x' ) ), '' ),
		);
	}

	public function test_no_town_the_code_alone(): void {
		DeskLine::writes_codes();
		$this->assertSame( '(SB)', $this->sent( array( 'customer' => array( 'city' => '' ) ) )['lines'][0]['description'] );
	}

	/** @dataProvider typed_locations */
	public function test_a_typed_location_line_names_this_salesperson_and_keeps_its_words( string $name, string $typed, string $goes ): void {
		DeskLine::writes_codes();
		$e = $this->sent( array( 'lines' => array( self::line( $name, $typed ), self::line( 'Widgets', '', 12500 ) ) ) );
		$this->assertSame( array( $goes, 2 ), array( $e['lines'][0]['description'], count( $e['lines'] ) ) );
		$this->assertSame( '' === $typed && 'Location' !== $name ? 'Location' : $name, $e['lines'][0]['name'], 'its name stays as typed, unless the words were in it' );
	}

	public static function typed_locations(): array {
		return array(
			'its own code'                       => array( 'Location', 'Springfield - (SB)', 'Springfield - (SB)' ),
			'in small letters'                   => array( 'location', 'Springfield - (sb)', 'Springfield - (SB)' ),
			'somebody else\'s'                   => array( 'Location', 'Northtown - (RD) Tuesday', 'Northtown - (SB) Tuesday' ),
			'two people\'s'                      => array( 'Location', 'Northtown - (RD & SB)', 'Northtown - (SB)' ),
			'two people\'s, in words'            => array( 'Location', 'Northtown - ( rd and SB )', 'Northtown - (SB)' ),
			'two groups'                         => array( 'Location', 'Northtown (RD) (SB)', 'Northtown (SB)' ),
			'none'                               => array( 'Location', 'Northtown', 'Northtown - (SB)' ),
			'nobody\'s code'                     => array( 'Location', 'Northtown (rear)', 'Northtown rear - (SB)' ),
			'empty'                              => array( 'Location', '', 'Springfield (SB)' ),
			'all of it in the name'              => array( 'Location - Northtown (RD)', '', 'Northtown (SB)' ),
			'the name says where of what'        => array( 'Property location', 'Northtown (RD)', 'Northtown (SB)' ),
		);
	}

	public function test_a_business_with_its_own_brackets(): void {
		DeskLine::writes_codes();
		$GLOBALS['zdz_test_options']['zdz_document_conventions']['initials']                              = array( 'open' => '[', 'close' => ']' );
		$GLOBALS['zdz_test_options']['zdz_document_conventions']['estimate']['location_line']['format'] = '{locality} - [{initials}]{note_sep}{note}';
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( 'Northtown - [SB] Tuesday', $this->sent( array( 'lines' => array( self::line( 'Location', 'Northtown - [RD] Tuesday' ), self::line( 'Widgets', '', 12500 ) ) ) )['lines'][0]['description'] );
	}

	public function test_a_line_that_is_only_named_like_it_costs_what_it_costs(): void {
		DeskLine::writes_codes();
		$e = $this->sent( array( 'lines' => array( self::line( 'Location fee', 'two visits (RD)', 5000 ), self::line( 'Widgets', '', 12500 ) ) ) );
		$this->assertCount( 3, $e['lines'] );
		$this->assertSame( array( 'Location', 'Location fee' ), array( $e['lines'][0]['name'], $e['lines'][1]['name'] ) );
		$this->assertSame( '50.00', $e['lines'][1]['unit_cost']['amount'] );
	}

	public function test_a_typed_salespersons_line_is_kept_once_when_it_is_theirs(): void {
		DeskLine::writes_codes();
		$e = $this->sent( array( 'body' => array( 'notes' => "Hello\nsubmitted by: SB\nThanks\nSubmitted by: SB" ) ) );
		$this->assertSame( "Hello\nEarlier number: DESK-E-0304-PPRA\nsubmitted by: SB\nThanks", $e['notes'] );
	}

	public function test_somebody_elses_line_is_replaced(): void {
		DeskLine::writes_codes();
		$e = $this->sent( array( 'body' => array( 'notes' => "Hello\nSubmitted by: RD" ) ) );
		$this->assertSame( "Hello\nEarlier number: DESK-E-0304-PPRA\nPrepared by: SB", $e['notes'], 'also one worded as older papers have it' );
	}

	public function test_the_earlier_number_is_not_written_twice(): void {
		$e = $this->sent( array( 'body' => array( 'notes' => "Hello\nEarlier number: DESK-E-0304-PPRA" ) ) );
		$this->assertSame( 1, substr_count( $e['notes'], 'DESK-E-0304-PPRA' ) );
	}

	public function test_two_people_with_one_code_nothing_is_sent(): void {
		DeskLine::writes_codes();
		$GLOBALS['zdz_test_user_meta'][8]['zdz_user_initials'] = 'SB';
		ZEST_Salesperson::flush();
		$d = DeskLine::doc( 'DESK-E-0304-PPRB' );
		$p = $this->plan( $d );
		DeskLine::run();
		$this->assertChecked( $d, 'initials_shared' );
		$this->assertNothingWritten( 'estimates' );
		$this->assertContains( 'initials_shared', $p['problems'], 'and the preview says so before' );
	}

	public function test_a_document_that_names_somebody_else_where_nobody_writes_codes(): void {
		// The business writes no codes, yet somebody typed another salesperson's into the notes: Estimates would credit them.
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'provenance_line' => array( 'enabled' => false ) ) );
		ZDZ_Doc_Conventions::flush();
		$e = $this->sent( array( 'body' => array( 'notes' => "Hello\nSubmitted by: RD" ) ) );
		$this->assertStringNotContainsString( 'RD', $e['notes'] );
		$this->assertStringContainsString( 'Hello', $e['notes'] );
	}

	/* ─────────────────────────── the business's closing line ─────────────────────────── */

	public function test_the_closing_line_and_the_warranty_line_are_there_once(): void {
		DeskLinePaper::$closing  = 'All work included';
		DeskLinePaper::$warranty = 'Guaranteed for a year';
		$e = $this->sent();
		$this->assertSame( array( 'Widgets', 'All work included' ), array_column( $e['lines'], 'name' ) );
		$this->assertStringContainsString( "Guaranteed for a year\nEarlier number", $e['notes'] );
		DeskLine::reset();
		DeskLinePaper::$closing  = 'All work included';
		DeskLinePaper::$warranty = 'Guaranteed for a year';
		$i = $this->sent( array( 'lines' => array( self::line( 'Widgets', '', 12500 ), self::line( 'All work included' ) ), 'body' => array( 'notes' => 'Guaranteed for a year' ) ), 'DESK-I-0304-PPRC' );
		$this->assertSame( array( 'Widgets', 'All work included' ), array_column( $i['lines'], 'name' ) );
		$this->assertSame( 1, substr_count( $i['notes'], 'Guaranteed' ) );
	}

	/* ─────────────────────────── a new customer ─────────────────────────── */

	private function made_client( array $customer ): array {
		DeskLine::doc( 'DESK-E-0304-PPRD', array( 'customer' => $customer ) );
		DeskLine::run();
		return DeskLineBooks::created( 'users/clients' )[0]['data']['client'];
	}

	public function test_a_new_customer_has_everything_the_desk_was_told(): void {
		$this->assertEquals(
			array( 'fname' => 'Alex', 'lname' => 'Morgan', 'email' => 'alex.morgan@example.com', 'mob_phone' => '555-0100', 'p_street' => '1 Example Way, Unit 2', 'p_city' => 'Springfield', 'p_province' => 'NY', 'p_code' => '12345', 'p_country' => 'US', 'organization' => 'Example Co', 'home_phone' => '555-0101', 'bus_phone' => '555-0102', 'fax' => '555-0103', 's_street' => '2 Example Way', 's_street2' => 'Back', 's_city' => 'Northtown', 's_province' => 'NY', 's_code' => '12346', 's_country' => 'US', 'note' => 'Prefers mornings' ),
			array_filter( $this->made_client( array( 'company' => 'Example Co', 'street2' => 'Unit 2', 'phone_home' => '555-0101', 'phone_work' => '555-0102', 'fax' => '555-0103', 'ship_street' => '2 Example Way', 'ship_street2' => 'Back', 'ship_city' => 'Northtown', 'ship_state' => 'NY', 'ship_zip' => '12346', 'ship_country' => 'US', 'note' => 'Prefers mornings' ) ), 'strlen' )
		);
	}

	public function test_a_company_alone_is_not_given_a_persons_name(): void {
		$c = $this->made_client( array( 'name' => 'Example Co', 'first' => '', 'last' => '', 'company' => 'Example Co' ) );
		$this->assertSame( array( '', '', 'Example Co' ), array( $c['fname'], $c['lname'], $c['organization'] ) );
		$this->assertSame( 'Example Co', $GLOBALS['wpdb']->rows[1]['customer_name'] );
	}

	public function test_a_name_in_one_piece(): void {
		$c = $this->made_client( array( 'name' => 'Alex  de Morgan', 'first' => '', 'last' => '' ) );
		$this->assertSame( array( 'Alex', 'de Morgan' ), array( $c['fname'], $c['lname'] ) );
	}

	public function test_the_phone_goes_on_the_second_address_line_only_when_the_business_wants_it(): void {
		$this->assertSame( '', (string) ( $this->made_client( array() )['p_street2'] ?? '' ) );
		DeskLine::reset();
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'client_phone_second_line' => true ) );
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( '555-0100', $this->made_client( array() )['p_street2'] );
		DeskLine::reset();
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'client_phone_second_line' => true ) );
		ZDZ_Doc_Conventions::flush();
		$c = $this->made_client( array( 'phone' => 'ask for Sam' ) );
		$this->assertSame( array( '', 'ask for Sam' ), array( (string) ( $c['p_street2'] ?? '' ), $c['mob_phone'] ) );
	}

	public function test_a_refused_extra_detail_leaves_a_customer_with_the_usual_ones(): void {
		$d = DeskLine::doc( 'DESK-E-0304-PPRE', array( 'customer' => array( 'company' => 'Example Co', 'fax' => 'not a fax' ) ) );
		$this->fault( static function ( $m, $p, $q, $x ) {
			return isset( $x['client']['fax'] );
		}, 'before', DeskLineBooks::refusal( 422, 1005, 'fax' ) );
		DeskLine::run();
		$this->assertDone( $d );
		$this->assertCount( 1, DeskLineBooks::$clients );
		$c = array_values( DeskLineBooks::$clients )[0];
		$this->assertSame( array( 'Alex', 'Example Co' ), array( $c['fname'], $c['organization'] ) );
		$this->assertArrayNotHasKey( 'fax', $c );
		$this->assertCount( 1, DeskLine::notes( 'extra_fields_refused' ) );
	}

	public function test_made_and_yet_refused_it_is_found_and_not_made_again(): void {
		$d = DeskLine::doc( 'DESK-E-0304-PPRF', array( 'customer' => array( 'fax' => 'x' ) ) );
		$this->fault( static function ( $m, $p, $q, $x ) {
			return isset( $x['client']['fax'] );
		}, 'after', DeskLineBooks::refusal( 422, 1005, 'fax' ) );
		DeskLine::run();
		$this->assertDone( $d );
		$this->assertCount( 1, DeskLineBooks::$clients );
	}

	public function test_an_unclear_answer_to_the_full_one_is_never_followed_by_another(): void {
		$d = DeskLine::doc( 'DESK-E-0304-PPRG' );
		$this->create_fails( 'users/clients', 'before', DeskLineBooks::answered( 502, '' ) );
		DeskLine::run();
		$this->assertBack( $d, 'client_unknown' );
		$this->assertCount( 1, DeskLineBooks::created( 'users/clients' ) );
	}

	/* ─────────────────────────── the customer picked on the desk ─────────────────────────── */

	public function test_the_picked_customer_is_used_when_it_is_there(): void {
		DeskLineBooks::$clients[ 7001 ] = array( 'id' => 7001, 'vis_state' => 0, 'email' => 'other@example.com' );
		$d = DeskLine::doc( 'DESK-E-0304-PPRH', array( 'body' => array( 'fb_client' => '7001' ) ) );
		DeskLine::run();
		$this->assertSame( '7001', DeskLine::row( $d )['fb_client_id'] );
		$this->assertSame( array(), array_filter( DeskLineBooks::$asked, static function ( $q ) {
			return isset( $q['query']['search[email]'] );
		} ) );
		$this->assertSame( array(), DeskLineBooks::sent( 'users/clients' ) );
	}

	/** @dataProvider picked_and_gone */
	public function test_the_picked_customer_is_gone( ?array $there ): void {
		if ( null !== $there ) {
			DeskLineBooks::$clients[ 7001 ] = $there;
		}
		$d = DeskLine::doc( 'DESK-E-0304-PPRJ', array( 'body' => array( 'fb_client' => '7001' ) ) );
		DeskLine::run();
		$this->assertDone( $d );
		$this->assertNotSame( '7001', DeskLine::row( $d )['fb_client_id'], 'found by its email instead' );
	}

	public static function picked_and_gone(): array {
		return array( 'never there' => array( null ), 'deleted' => array( array( 'id' => 7001, 'vis_state' => 1, 'email' => 'alex.morgan@example.com' ) ) );
	}

	public function test_not_plainly_whether_the_picked_one_is_there(): void {
		$d = DeskLine::doc( 'DESK-E-0304-PPRK', array( 'body' => array( 'fb_client' => '7001' ) ) );
		$this->fault( static function ( $m, $p ) {
			return '/users/clients/7001' === $p;
		}, 'before', DeskLineBooks::answered( 404, '<html></html>' ) );
		DeskLine::run();
		$this->assertBack( $d, 'client_unknown' );
		$this->assertNothingWritten();
	}

	public function test_without_an_email_the_picked_one_is_enough(): void {
		DeskLineBooks::$clients[ 7001 ] = array( 'id' => 7001, 'vis_state' => 0, 'email' => '' );
		$d = DeskLine::doc( 'DESK-E-0304-PPRM', array( 'body' => array( 'fb_client' => '7001' ), 'customer' => array( 'email' => '' ) ) );
		DeskLine::run();
		$this->assertDone( $d );
	}

	/* ─────────────────────────── What will be sent ─────────────────────────── */

	public function test_the_preview_is_what_goes(): void {
		DeskLine::writes_codes();
		DeskLinePaper::$closing = 'All work included';
		$d = DeskLine::invoice( 'DESK-I-0304-PPRN', array( 'body' => array( 'due' => '2026-03-18' ) ) );
		DeskLine::pay( $d, 5000, 'card' );
		DeskLine::pay( $d, 2000, 'cash', array( 'void' => 1, 'fb_state' => 'void' ) );
		$p = $this->plan( $d );
		$this->assertSame( array( array(), array() ), array( DeskLineBooks::$asked, $p['problems'] ), 'the billing system is not asked' );
		$this->assertSame( array( 25000, 'Springfield (SB)', 'DESK-I-0304-PPRN', 'REF-1002', 14 ), array( $p['total_cents'], $p['location_line'], $p['po_create'], $p['po_final'], $p['due_offset_days'] ) );
		$this->assertSame( array( 'uid' => 7, 'name' => 'Sam Blake', 'initials' => 'SB', 'how' => 'for' ), $p['salesperson'] );
		$this->assertSame( array( array( 'amount_cents' => 5000, 'date' => '2026-03-04', 'type' => 'Credit Card' ) ), $p['payments'] );
		$this->assertSame( array( 'how' => 'by_email' ), $p['client'] );
		DeskLine::run();
		$i = DeskLineBooks::created( 'invoices' )[0]['data']['invoice'];
		$this->assertSame( array_column( $i['lines'], 'name' ), array_column( $p['lines'], 'name' ) );
		$this->assertStringEndsWith( $p['notes_tail'], $i['notes'] );
		$this->assertSame( array_filter( $p['customer_new'], 'strlen' ), array_filter( DeskLineBooks::created( 'users/clients' )[0]['data']['client'], 'strlen' ) );
	}

	public function test_the_preview_writes_nothing_anywhere(): void {
		$d       = DeskLine::doc( 'DESK-E-0304-PPRP' );
		$options = $GLOBALS['zdz_test_options'];
		$this->plan( $d );
		$this->assertSame( $options, $GLOBALS['zdz_test_options'] );
		$this->assertSame( array(), DeskLineBooks::$asked );
		$this->assertSame( array(), array_filter( DeskLineStore::$calls, static function ( $c ) {
			return 'doc.get' !== $c[0];
		} ) );
	}

	/** @dataProvider problems */
	public function test_the_preview_says_what_is_wrong( callable $so, string $problem ): void {
		list( $id, $row ) = $so();
		$this->assertContains( $problem, $this->plan( $id, $row )['problems'] );
	}

	public static function problems(): array {
		return array(
			'nobody to credit'                => array( static function () {
				return array( DeskLine::doc( 'DESK-E-0304-PRBA', array( 'body' => array( 'for' => array( 'uid' => 99 ) ) ) ), array() );
			}, 'no_salesperson' ),
			'nobody to find'                  => array( static function () {
				return array( DeskLine::doc( 'DESK-E-0304-PRBB', array( 'customer' => array( 'email' => '' ) ) ), array() );
			}, 'no_email_no_client' ),
			'not one of the desk\'s'          => array( static function () {
				return array( DeskLine::doc( 'DESK-E-0304-PRBC' ), array( 'number' => 'A-1001' ) );
			}, 'not_a_desk_document' ),
			'its estimate has not gone yet'   => array( static function () {
				$e = DeskLine::doc( 'DESK-E-0304-PRBD' );
				return array( DeskLine::invoice( 'DESK-I-0304-PRBE', array( 'row' => array( 'from_doc' => $e ), 'body' => array( 'from_doc' => $e ) ) ), array() );
			}, 'estimate_not_sent_yet' ),
			'it asks for too large a deposit' => array( static function () {
				DeskLinePaper::$blocking = array( 'x' );
				return array( DeskLine::doc( 'DESK-E-0304-PRBF' ), array() );
			}, 'deposit_over' ),
		);
	}

	public function test_too_large_a_deposit_is_only_a_warning(): void {
		DeskLinePaper::$blocking = array( 'x' );
		$d                       = DeskLine::doc( 'DESK-E-0304-PPRQ' );
		DeskLine::run();
		$this->assertDone( $d );
	}

	public function test_a_reference_like_a_temporary_number_is_not_promised(): void {
		$d = DeskLine::doc( 'DESK-E-0304-PPRR', array( 'body' => array( 'reference' => 'DESK-E-0304-PPRQ' ) ) );
		$this->assertSame( '', $this->plan( $d )['po_final'] );
	}

	public function test_an_older_document_shows_that_only_its_payments_and_approval_go(): void {
		$d = DeskLine::doc( DeskLineOld::linked_number( 'invoice', '6301' ), array( 'body' => array( 'old_fb' => array( 'kind' => 'invoice', 'id' => '6301', 'number' => '1001', 'client_id' => '4001' ) ) ) );
		$p = $this->plan( $d );
		$this->assertSame( array( array(), array(), null ), array( $p['lines'], $p['problems'], $p['salesperson'] ) );
		$this->assertStringContainsString( '#1001', $p['linked_note'] );
	}

	/* ─────────────────────────── gate codes ─────────────────────────── */

	/** The site's own code cutter, ready. */
	private function sealing(): void {
		require_once __DIR__ . '/support/estimate-stubs.php';
		ZDZ_Sealed::reset_state();
		ZEST_Sealed::reset();
		if ( ! ZEST_Sealed::on() ) {
			$this->markTestSkipped( 'Codes cannot be sealed in this process.' );
		}
		ZEST_Desk_Catchup::$parts['seal'] = 'ZEST_Sealed';
	}

	public function test_no_gate_code_leaves_the_site(): void {
		$this->sealing();
		$d = DeskLine::invoice( 'DESK-I-0304-SEAA', array(
			'body'     => array( 'notes' => 'Back yard, gate code is 4821, two widgets', 'terms' => 'lockbox code 7788', 'reference' => 'gate code 4821' ),
			'lines'    => array( self::line( 'Widgets, gate code 4821', 'the gate code is 4821', 12500 ) ),
			'customer' => array( 'note' => 'gate code 4821, prefers mornings' ),
		) );
		DeskLine::pay( $d, 12500, 'check', array(), '4821' );
		DeskLine::run();
		$this->assertDone( $d );
		$all = (string) json_encode( array_column( DeskLineBooks::sent( 'invoices' ), 'data' ) ) . json_encode( array_column( DeskLineBooks::sent( 'users/clients' ), 'data' ) );
		$this->assertStringNotContainsString( '4821', $all );
		$this->assertStringNotContainsString( '7788', $all );
		$this->assertStringContainsString( 'prefers mornings', $all );
		$this->assertStringContainsString( 'DESK-I-0304-SEAA', DeskLineBooks::created( 'invoices' )[0]['data']['invoice']['notes'], 'its number is no code' );
		$this->assertNotSame( array(), DeskLineBooks::changed( 'invoices', 'po_number' ) );
	}

	public function test_when_its_text_cannot_be_checked_for_codes_nothing_is_sent(): void {
		ZEST_Desk_Catchup::$parts['seal'] = 'DeskLineCutter';
		DeskLineCutter::$asked            = 0;
		DeskLineCutter::$from             = 1;
		$d = DeskLine::doc( 'DESK-E-0304-SEAB', array( 'customer' => array( 'note' => 'gate code 4821' ) ) );
		$r = DeskLine::run();
		$this->assertSame( 'error', $r['why'] );
		$this->assertBack( $d, 'codes_unchecked' );
		$this->assertNothingWritten( 'estimates' );
		$this->assertArrayNotHasKey( 'note', DeskLineBooks::created( 'users/clients' )[0]['data']['client'], 'the customer is made without the note' );
		$this->assertStringNotContainsString( '4821', $this->logged() . DeskLine::note( $d ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->made, 'and nothing is remembered as sent' );
		ZEST_Desk_Catchup::$parts['seal'] = '';
		DeskLine::later();
		$this->assertDone( $d );
		$this->assertCount( 1, DeskLineBooks::$clients );
	}

	public function test_a_reference_that_cannot_be_checked_is_not_written(): void {
		ZEST_Desk_Catchup::$parts['seal'] = 'DeskLineCutter';
		DeskLineCutter::$asked            = 0;
		DeskLineCutter::$from             = 6;   // the customer's note, a line's name and words, the notes and the terms come first
		$d = DeskLine::doc( 'DESK-E-0304-SEAC' );
		DeskLine::run();
		$this->assertDone( $d );
		$this->assertSame( array(), DeskLineBooks::changed( 'estimates', 'po_number' ) );
		$this->assertCount( 1, DeskLine::notes( 'reference_not_set' ) );
		$this->assertStringNotContainsString( '12345', DeskLine::notes( 'reference_not_set' )[0]['message'] );
	}

	/* ─────────────────────────── a suggestion for one that names nobody ─────────────────────────── */

	/** Territories, as its verb answers it. $row: what it says of the document; $asked: what it was told. */
	private function territories( ?array $row, &$asked = null ): void {
		if ( ! class_exists( 'ZDZ_Capabilities' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-capabilities.php';
		}
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = static function ( $caps ) use ( $row, &$asked ) {
			return null === $row ? $caps : $caps + array( 'territories.preview_route' => array(
				'callback' => static function ( $a ) use ( $row, &$asked ) {
					$asked = $a['stubs'];
					return array( 'success' => true, 'rows' => array( $row ) );
				},
				'tier' => 'staff', 'self_gated' => true, 'side_effect' => false, 'app' => '',
			) );
		};
		$GLOBALS['zdz_test_current_user'] = 7;
		ZDZ_Capabilities::flush();
	}

	private function suggested( array $customer = array() ): ?array {
		$d = DeskLine::doc( 'DESK-E-0304-SGGA', array( 'body' => array( 'for' => array( 'uid' => 0 ) ), 'customer' => $customer ) );
		$p = $this->plan( $d );
		unset( $GLOBALS['zdz_test_filters']['zdz_register_capabilities'] );
		ZDZ_Capabilities::flush();
		return $p['salesperson_suggest'];
	}

	public function test_the_business_territories_suggest_somebody_and_are_told_no_name(): void {
		$this->territories( array( 'change' => true, 'initials' => 'rd' ), $asked );
		$this->assertSame( array( 'uid' => 8, 'name' => 'Riley Devin', 'initials' => 'RD' ), $this->suggested() );
		$this->assertSame( array( array( 'ref' => 'desk', 'zip' => '12345', 'reference' => 'REF-1002', 'lines' => array() ) ), $asked );
	}

	/** @dataProvider no_suggestion */
	public function test_no_suggestion( ?array $row, array $customer = array() ): void {
		$this->territories( $row );
		$this->assertNull( $this->suggested( $customer ) );
	}

	public static function no_suggestion(): array {
		return array(
			'no such app'                       => array( null ),
			'no rule decides'                   => array( array( 'change' => false, 'initials' => 'RD' ) ),
			'somebody the desk does not know'   => array( array( 'change' => true, 'initials' => 'ZZ' ) ),
			'two people'                        => array( array( 'change' => true, 'initials' => 'SB & RD' ) ),
			'no postal code to ask with'        => array( array( 'change' => true, 'initials' => 'RD' ), array( 'zip' => '' ) ),
		);
	}

	public function test_a_run_never_takes_the_suggestion_by_itself(): void {
		$this->territories( array( 'change' => true, 'initials' => 'RD' ) );
		$d = DeskLine::doc( 'DESK-E-0304-SGGB', array( 'body' => array( 'for' => array( 'uid' => 0 ) ) ) );
		DeskLine::run();
		unset( $GLOBALS['zdz_test_filters']['zdz_register_capabilities'] );
		ZDZ_Capabilities::flush();
		$this->assertChecked( $d, 'no_salesperson' );
		$this->assertNothingWritten( 'estimates' );
	}

	/* ─────────────────────────── the CRM lead's customer ─────────────────────────── */

	public function test_the_leads_customer(): void {
		$c = ZEST_Desk_Catchup::lead_customer( array( 'customer' => array( 'first' => 'Alex', 'last' => 'Morgan', 'street' => '1 Example Way', 'street2' => 'Unit 2', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '12345', 'phone' => '', 'phone_home' => '555-0101', 'phone_work' => '555-0102', 'email' => ' alex.morgan@example.com ' ) ) );
		$this->assertSame( array( 'first_name' => 'Alex', 'last_name' => 'Morgan', 'street' => '1 Example Way, Unit 2', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '12345', 'phone' => '555-0101', 'email' => 'alex.morgan@example.com' ), $c );
		$this->assertSame( array( 'Example Co', '' ), array_slice( array_values( ZEST_Desk_Catchup::lead_customer( array( 'customer' => array( 'company' => 'Example Co' ) ) ) ), 0, 2 ) );
	}
}
