<?php
/**
 * The Document desk's paper: one paper, the same one Estimates writes.
 *
 *   - the closing line: whatever the document conventions end an estimate with, last and once; a $0 variant replaced; a
 *     priced line that reads like it never dropped; the same lines Estimates' own code writes;
 *   - the warranty line: once; the email prints it without its address, and a person's own words exactly as typed;
 *   - the deposit: read against the limit of the job's own state, the shipping address first; what each person can do
 *     about it in the refusal;
 *   - fill-ins a price list leaves; the payment schedule only when all three switches want it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-doc-renderer.php';

final class DeskPaperTest extends TestCase {

	const CLOSING  = 'Delivery and Setup Included';
	const WARRANTY = 'https://www.example.com/warranty/widgets';

	protected function setUp(): void {
		zdz_test_deskpg_reset();
	}

	protected function tearDown(): void {
		zdz_test_deskpg_forget();
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_filters'] );
	}

	private static function l( string $name, int $cents = 0, string $qty = '1', string $desc = '' ): array {
		return zdz_test_deskpg_line( $name, $cents, $qty, $desc );
	}

	/** The closing line as an Identity Pack sets it. */
	private function closing( $value = null ): void {
		ZEST_Pack::apply( array( 'document-conventions' => array( 'estimate' => array( 'closing_line' => $value ?? array( 'text' => self::CLOSING, 'variants' => array( 'delivery setup' ) ) ) ) ) );
	}

	private static function body( string $notes, ?array $lines = null, array $customer = array() ): array {
		return array(
			'customer' => $customer + array( 'name' => 'Alex Rivera', 'first' => 'Alex', 'last' => 'Rivera', 'company' => '', 'street' => '100 Example Way', 'city' => 'Springfield', 'state' => 'CA', 'zip' => '00000' ),
			'lines'    => $lines ?? array( self::l( 'Widget', 630000 ) ),
			'notes'    => $notes,
			'terms'    => 'Due upon completion',
		);
	}

	/* ── the closing line ────────────────────────────────────────────── */

	public function test_no_closing_line_set_means_nothing_is_added_and_nothing_is_one(): void {
		$lines = array( self::l( 'Widget', 100 ), self::l( self::CLOSING ) );
		$this->assertSame( '', ZEST_Desk_Paper::tax_line_name() );
		$this->assertSame( $lines, ZEST_Desk_Paper::tax_line( $lines ) );
		$this->assertFalse( ZEST_Desk_Paper::is_tax_line( $lines[1] ) );
		$this->assertSame( -1, ZEST_Desk_Paper::priced_tax_line( array( self::l( self::CLOSING, 500 ) ) ) );
	}

	public function test_the_closing_line_is_the_one_estimates_writes_in_the_same_place(): void {
		$this->closing();
		$cases = array(
			'one priced line'            => array( self::l( 'Widget', 12500, '2', 'New' ) ),
			'only $0 lines'              => array( self::l( 'Location', 0, '1', 'Springfield - (AA)' ), self::l( 'Widget', 0 ) ),
			'only $0 lines, one closing' => array( self::l( 'Widget', 0 ), self::l( self::CLOSING, 0 ) ),
			'qty 0 with a price'         => array( self::l( 'Widget', 12500, '0' ) ),
			'a discount alone'           => array( self::l( 'Discount', -5000 ) ),
			'a discount and a price'     => array( self::l( 'Discount', -5000 ), self::l( 'Gadget', 30000 ) ),
			'in the middle'              => array( self::l( 'A', 100 ), self::l( self::CLOSING, 0 ), self::l( 'B', 200 ) ),
			'already last'               => array( self::l( 'A', 100 ), self::l( self::CLOSING, 0 ) ),
			'"&" and a short word'       => array( self::l( 'Delivery & setup incl.', 0 ), self::l( 'A', 100 ) ),
			'"+"'                        => array( self::l( 'A', 100 ), self::l( 'delivery+setup', 0 ) ),
			'"/" and capitals'           => array( self::l( 'A', 100 ), self::l( 'DELIVERY/SETUP', 0 ) ),
			'spaces'                     => array( self::l( 'A', 100 ), self::l( '  delivery   and   setup  ', 0 ) ),
			'two of them'                => array( self::l( 'Delivery and setup', 0 ), self::l( 'A', 100 ), self::l( 'Delivery & Setup Included', 0 ) ),
			'a different line'           => array( self::l( 'A', 100 ), self::l( 'Delivery (second floor)', 775 ) ),
			'the words in another order' => array( self::l( 'A', 100 ), self::l( 'Setup delivery', 0 ) ),
			'in the description only'    => array( self::l( 'A', 100, '1', 'delivery and setup' ) ),
			'no lines'                   => array(),
			'letters past ASCII'         => array( self::l( 'Étoile', 100 ), self::l( 'Délivery and setup', 0 ), self::l( strtoupper( self::CLOSING ), 0 ) ),
		);
		foreach ( $cases as $name => $in ) {
			$as_items = array_map( static function ( $l ) {
				return array( 'description' => $l['name'], 'sub_description' => $l['description'], 'unit_price' => $l['rate_cents'] / 100, 'quantity' => $l['qty'] );
			}, $in );
			$want = array_map( static function ( $i ) {
				return array( (string) $i['description'], (string) $i['sub_description'], (string) $i['quantity'], (int) round( 100 * $i['unit_price'] ) );
			}, ZDZ_Doc_Conventions::apply_trailing_lines( $as_items ) );
			$got = array_map( 'array_values', ZEST_Desk_Paper::tax_line( $in ) );
			$this->assertSame( array_values( $want ), array_values( $got ), $name );
			$this->assertSame( ZEST_Desk_Paper::tax_line( $in ), ZEST_Desk_Paper::tax_line( ZEST_Desk_Paper::tax_line( $in ) ), $name . ': twice is once' );
		}
		$out = ZEST_Desk_Paper::tax_line( array( self::l( 'A', 100 ) ) );
		$this->assertSame( array( 'name' => self::CLOSING, 'description' => '', 'qty' => '1', 'rate_cents' => 0 ), end( $out ) );
		$this->assertSame( self::CLOSING, ZEST_Desk_Paper::tax_line_name() );
	}

	public function test_a_priced_line_that_reads_like_the_closing_one_is_the_persons_own(): void {
		$this->closing();
		$priced = array( self::l( 'Widget', 12500, '4' ), self::l( 'Delivery & setup', 8000, '1', 'Two people' ) );
		$this->assertSame( $priced, ZEST_Desk_Paper::tax_line( $priced ), 'nothing dropped, nothing added, the total unchanged' );
		$this->assertSame( 1, ZEST_Desk_Paper::priced_tax_line( $priced ) );
		$credit = array( self::l( 'Widget', 12500 ), self::l( 'Delivery and setup credit', -5000 ) );
		$this->assertSame( $credit, ZEST_Desk_Paper::tax_line( $credit ) );
		$this->assertSame( 1, ZEST_Desk_Paper::priced_tax_line( $credit ) );
		$this->assertSame( -1, ZEST_Desk_Paper::priced_tax_line( array( self::l( 'A', 100 ), self::l( 'Delivery & setup', 0 ) ) ) );
	}

	public function test_a_closing_line_may_be_written_on_every_estimate(): void {
		$this->closing( array( 'text' => 'Prices good for 30 days', 'only_if' => 'always' ) );
		$this->assertCount( 2, ZEST_Desk_Paper::tax_line( array( self::l( 'Widget', 0 ) ) ) );
	}

	public function test_a_pattern_that_cannot_be_read_matches_nothing(): void {
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'trailing' => array( array( 'id' => 'closing_note', 'text' => 'Setup included', 'price' => 0, 'normalize_variants' => array( '([' ) ) ) ) );
		ZDZ_Doc_Conventions::flush();
		$this->assertFalse( ZEST_Desk_Paper::is_tax_line( self::l( 'Widget' ) ) );
		$this->assertTrue( ZEST_Desk_Paper::is_tax_line( self::l( ' setup INCLUDED ' ) ) );
	}

	public function test_the_packs_closing_line_is_checked_and_a_revert_puts_it_back(): void {
		$plan = static function ( $v ) {
			return ZEST_Pack::plan( array( 'document-conventions' => array( 'estimate' => array( 'closing_line' => $v ) ) ) );
		};
		$p = $plan( 'Setup included' );
		$this->assertSame( 'Setup included', $p['doc']['trailing'][0]['text'] );
		$this->assertSame( 'has_priced_line', $p['doc']['trailing'][0]['only_if'] );
		$this->assertSame( array(), $plan( '' )['doc']['trailing'], '"" = no closing line' );
		foreach ( array( 'Setup [Color] included', '<b>Setup</b>', "Two\nlines", 5, null, array(), array( 'text' => 'Setup included', 'variants' => array( 'set' ) ), array( 'text' => 'Setup included', 'variants' => 'setup included' ),
			array( 'text' => 'Setup included', 'only_if' => 'sometimes' ), array( 'text' => 'Setup included', 'price' => 5 ), str_repeat( 'x', 101 ), '123' ) as $bad ) {
			$p = $plan( $bad );
			$this->assertArrayNotHasKey( 'trailing', $p['doc'], json_encode( $bad ) );
			$this->assertSame( 'estimate.closing_line', $p['refused'][0]['path'], json_encode( $bad ) );
		}
		$kept = ZEST_Pack::snapshot();
		$this->closing();
		$this->assertSame( self::CLOSING, ZEST_Desk_Paper::tax_line_name() );
		ZEST_Pack::restore( $kept );
		$this->assertSame( '', ZEST_Desk_Paper::tax_line_name() );
	}

	public function test_both_layouts_of_the_closing_line_read_from_a_pack_file(): void {
		foreach ( array(
			"estimate:\n  closing_line: \"Delivery included\"\n  customer_link_days: 60\n" => 1,
			"estimate:\n  closing_line:\n    text: \"Delivery included\"\n    variants: [ \"delivery incl\", \"free delivery\" ]\n    only_if: has_priced_line\n  customer_link_days: 60\n" => 3,
		) as $yaml => $patterns ) {
			$p = ZEST_Pack::plan( array( 'document-conventions' => ZDZ_Identity_Pack::parse_yaml( $yaml ) ) );
			$this->assertSame( array(), $p['refused'], $yaml );
			$this->assertSame( 'Delivery included', $p['doc']['trailing'][0]['text'] );
			$this->assertCount( $patterns, $p['doc']['trailing'][0]['normalize_variants'] );
			$this->assertSame( 60, $p['writes'][ ZEST_Pack::LINK_DAYS_OPT ] );
		}
	}

	public function test_the_packs_link_days_are_checked(): void {
		foreach ( array( 7 => true, 90 => true, 365 => true, 6 => false, 366 => false, '90' => true ) as $days => $ok ) {
			$p = ZEST_Pack::plan( array( 'document-conventions' => array( 'estimate' => array( 'customer_link_days' => $days ) ) ) );
			$this->assertSame( $ok, isset( $p['writes'][ ZEST_Pack::LINK_DAYS_OPT ] ), (string) $days );
		}
		$p = ZEST_Pack::plan( array( 'document-conventions' => array( 'estimate' => array( 'customer_link_days' => 'ninety' ) ) ) );
		$this->assertSame( 'estimate.customer_link_days', $p['refused'][0]['path'] );
		$this->assertContains( ZEST_Pack::LINK_DAYS_OPT, ZEST_Pack::OPTIONS, 'a revert puts it back' );
	}

	/** The names printed at the top of a document: the business's own list, else those of its "How to pay" rows, else none. */
	public function test_the_ways_to_pay_a_document_names(): void {
		$O   = ZEST_Doc_Renderer::PAY_NAMES_OPT;
		$opt = &$GLOBALS['zdz_test_options'];
		unset( $opt[ $O ], $opt['zest_desk_how_to_pay'] );
		$this->assertSame( array(), ZEST_Doc_Renderer::pay_names(), 'a new site names none' );
		$opt['zest_desk_how_to_pay'] = array( array( 'label' => 'Card', 'text' => 'call us' ) );
		$this->assertSame( array( 'Card' ), ZEST_Doc_Renderer::pay_names() );
		$opt[ $O ] = array( 'Bank transfer', 'Cash' );
		$this->assertSame( array( 'Bank transfer', 'Cash' ), ZEST_Doc_Renderer::pay_names() );
		$this->assertSame( array( 'Bank transfer', 'Cash' ), ZEST_Doc_Renderer::company_block()['payment'] );
		$this->assertSame( array( 'Card', 'Bank transfer' ), ZEST_Doc_Renderer::clean_pay_names( " Card ,Bank  transfer,, Card,\n" ), 'as the settings page sends them' );
		$this->assertSame( array(), ZEST_Doc_Renderer::clean_pay_names( null ) );
		$this->assertCount( 10, ZEST_Doc_Renderer::clean_pay_names( range( 1, 20 ) ) );
		unset( $opt[ $O ], $opt['zest_desk_how_to_pay'] );

		// The Business Profile's own list wins, as a form, a pack, or a setup file leaves it there.
		$opt[ $O ] = array( 'Bank transfer' );
		$opt['zdz_business_profile'] = array( 'documents' => array( 'payment_methods' => array( 'Check', ' Cash ', 'Card', '' ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( 'Check', 'Cash', 'Card' ), ZEST_Doc_Renderer::pay_names() );
		$opt['zdz_business_profile'] = array( 'documents' => array( 'payment_methods' => array() ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( 'Bank transfer' ), ZEST_Doc_Renderer::pay_names(), 'empty: the list of the Settings page' );
		unset( $opt[ $O ], $opt['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();

		$plan = static function ( $v ): array { return ZEST_Pack::plan( array( 'document-conventions' => array( 'estimate' => array( 'pay_names' => $v ) ) ) ); };
		$this->assertSame( array( 'Card', 'Cash' ), $plan( array( 'Card', 'Cash' ) )['writes'][ $O ] );
		foreach ( array( array(), 'Card', array( 'Card', 'Card' ), array( '' ) ) as $bad ) {
			$this->assertSame( 'estimate.pay_names', $plan( $bad )['refused'][0]['path'] );
		}
		$this->assertSame( $O, ZEST_Pack::PAY_NAMES_OPT );
		$this->assertContains( $O, ZEST_Pack::OPTIONS, 'a revert puts it back' );
	}

	/* ── the warranty line ───────────────────────────────────────────── */

	private function warranty_book( string $line = 'Full widget warranty included - {url}', array $more = array() ): void {
		zdz_test_deskpg_book( array( 'widgets' => array( 'names' => array( 'widget' ), 'warranty_url' => self::WARRANTY, 'warranty_line' => $line ) ) + $more );
	}

	public function test_the_warranty_line_goes_in_the_notes_once(): void {
		$this->warranty_book();
		$w = 'Full widget warranty included - ' . self::WARRANTY;
		$this->assertSame( $w, ZEST_Desk_Paper::warranty( '', array( self::l( 'Widget', 95000 ) ) ) );
		$this->assertSame( "Call first\n\n" . $w, ZEST_Desk_Paper::warranty( "Call first  \n", array( self::l( 'Widget', 95000 ) ) ) );
		$this->assertSame( "Call first\n\n" . $w, ZEST_Desk_Paper::warranty( "Call first\n\n" . $w, array( self::l( 'Widget', 95000 ) ) ) );
		$this->assertSame( "Call first  \n", ZEST_Desk_Paper::warranty( "Call first  \n", array( self::l( 'Gadget', 100 ) ) ), 'no such product: byte for byte' );
	}

	public function test_the_email_prints_the_warranty_line_without_its_address(): void {
		$this->warranty_book();
		$u  = self::WARRANTY;
		$nb = "\u{00A0}";
		$is = 'Full widget warranty included';
		foreach ( array(
			// the app's own line
			array( "$is - $u", $is ),
			array( "Call first\n\n$is - $u", "Call first\n\n$is" ),
			array( "$is \u{2013} $u", $is ),
			array( "$is \u{2014} $u  ", $is ),
			array( "$is: $u", $is ),
			array( "$is{$nb}- $u", $is ),
			array( "$is -{$nb}$u", $is ),
			array( "$is{$nb}\u{2013}{$nb}$u{$nb}", $is ),
			array( strtoupper( "$is - $u" ), strtoupper( $is ) ),
			array( "  $is - $u", "  $is" ),
			array( "$is - $u/", $is ),
			array( "$is - $u.", $is ),
			array( "$is - example.com/warranty/widgets", $is ),
			array( "One  \n$is - $u\nThree  ", "One  \n$is\nThree  " ),
			array( "One\r\n$is - $u\r\nThree\r\n", "One\r\n$is\nThree\r\n" ),
			// what a person typed on after its address goes on the next line, as typed
			array( "$is - $u for 10 years", "$is\nfor 10 years" ),
			array( "$is - {$u}Thanks", "$is\nThanks" ),
			array( "$is - $u. Call us.", "$is\nCall us." ),
			array( "$is - $u/ A note", "$is\nA note" ),
			array( "$is - $u{$nb}more words", "$is\nmore words" ),
			array( "One\r\n$is - $u Two\r\nThree", "One\r\n$is\nTwo\r\nThree" ),
			array( "$is - $u or $u", "$is\nor $u" ),
			array( "$is - $u see https://example.com/more", "$is\nsee https://example.com/more" ),
			// a person's own words: as typed, their addresses with them
			array( "See $u for details", "See $u for details" ),
			array( "Our warranty ($u)", "Our warranty ($u)" ),
			array( "Warranty: $u", "Warranty: $u" ),
			array( "Read it here:$u today.", "Read it here:$u today." ),
			array( "$u explains the warranty.", "$u explains the warranty." ),
			array( "Typed first: $is - $u more", "Typed first: $is - $u more" ),
			array( "$is - $u/details", "$is - $u/details" ),
			array( "$is - $u-pro", "$is - $u-pro" ),
			array( "Bytes \xC3\x28 - $u", "Bytes \xC3\x28 - $u" ),
			array( "No address  \n\n  here ", "No address  \n\n  here " ),
			array( '', '' ),
		) as $c ) {
			$this->assertSame( $c[1], ZEST_Desk_Paper::email_notes( $c[0] ), $c[0] );
		}
	}

	public function test_the_email_reads_each_familys_own_wording(): void {
		$this->warranty_book( 'Ten year warranty (see {url}).' );
		$this->assertSame( 'Ten year warranty', ZEST_Desk_Paper::email_notes( 'Ten year warranty (see ' . self::WARRANTY . ').' ) );
		$this->warranty_book( 'Warranty details: {url} (10 years)' );
		$this->assertSame( 'Warranty details (10 years)', ZEST_Desk_Paper::email_notes( 'Warranty details: ' . self::WARRANTY . ' (10 years)' ) );
		$this->assertSame( "Warranty details\nand thanks", ZEST_Desk_Paper::email_notes( 'Warranty details: ' . self::WARRANTY . ' and thanks' ) );
		$this->warranty_book( '{url} is your warranty page' );
		$this->assertSame( 'is your warranty page', ZEST_Desk_Paper::email_notes( self::WARRANTY . ' is your warranty page' ) );
		$this->assertSame( self::WARRANTY . ' explains it.', ZEST_Desk_Paper::email_notes( self::WARRANTY . ' explains it.' ), 'a person\'s sentence that starts with the address' );
		$this->warranty_book( '' );
		$this->assertSame( 'Widgets warranty', ZEST_Desk_Paper::email_notes( 'Widgets warranty: ' . self::WARRANTY ), 'the app\'s default wording' );
		// two families, one page's address the start of the other's, the same words
		$this->warranty_book( 'Warranty included: {url}', array( 'gadgets' => array( 'names' => array( 'gadget' ), 'warranty_url' => self::WARRANTY . '-pro', 'warranty_line' => 'Warranty included: {url}' ) ) );
		$this->assertSame( "Warranty included\nWarranty included\nplus one", ZEST_Desk_Paper::email_notes( 'Warranty included: ' . self::WARRANTY . '-pro' . "\n" . 'Warranty included: ' . self::WARRANTY . ' plus one' ) );
		zdz_test_deskpg_book( array( 'widgets' => array( 'names' => array( 'widget' ) ) ) );
		$this->assertSame( 'Warranty: ' . self::WARRANTY, ZEST_Desk_Paper::email_notes( 'Warranty: ' . self::WARRANTY ), 'no warranty page: nothing to take out' );
	}

	/* ── the billing shape ───────────────────────────────────────────── */

	public function test_the_billing_shape(): void {
		$doc = ZEST_Desk_Paper::fb_doc( 'estimate', 'DESK-E-0105-ABCD', self::body( 'A note', array( self::l( 'Widget', 95000, '2', 'Plain' ) ), array( 'company' => 'Example Co' ) ) );
		$this->assertSame( array( 'estimate_number', 'notes', 'terms', 'lines', 'fname', 'lname', 'organization', 'province' ), array_keys( $doc ) );
		$this->assertSame( array( array( 'name' => 'Widget', 'description' => 'Plain', 'qty' => '2', 'unit_cost' => array( 'amount' => '950.00', 'code' => 'USD' ) ) ), $doc['lines'] );
		$this->assertSame( array( 'Alex', 'Rivera', 'Example Co', 'CA' ), array( $doc['fname'], $doc['lname'], $doc['organization'], $doc['province'] ) );
		$inv = ZEST_Desk_Paper::fb_doc( 'invoice', 'DESK-I-1219-ABCD', array( 'customer' => array( 'name' => 'Sam Robin Example', 'ship_street' => '5 Example Way', 'ship_state' => 'TX' ) ), '7711' );
		$this->assertSame( array( 'DESK-I-1219-ABCD', 'Sam', 'Robin Example', '7711', 'TX', array() ), array( $inv['invoice_number'], $inv['fname'], $inv['lname'], $inv['estimateid'], $inv['s_province'], $inv['lines'] ) );
		$this->assertArrayNotHasKey( 'estimate_number', $inv );
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'locale' => array( 'currency' => 'EUR' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( 'EUR', ZEST_Desk_Paper::fb_doc( 'estimate', '', self::body( '' ) )['lines'][0]['unit_cost']['code'] );
	}

	/* ── the deposit ─────────────────────────────────────────────────── */

	public function test_an_ask_over_the_limit_is_found_with_the_limit_said(): void {
		$r = ZEST_Desk_Paper::findings( 'estimate', 'DESK-E-0105-ABCD', self::body( "Call first\n50% deposit due at signing" ) );
		$this->assertSame( '$630', $r['limit'] );
		$this->assertCount( 1, $r['blocking'] );
		$this->assertSame( array( 'Notes', '50% deposit due at signing', true, true ), array( $r['findings'][0]['where'], $r['findings'][0]['words'], $r['findings'][0]['sure'], $r['findings'][0]['fixable'] ) );
		$maybe = ZEST_Desk_Paper::findings( 'estimate', '', self::body( 'Payment of 50% is needed for us to start' ) );
		$this->assertCount( 1, $maybe['findings'] );
		$this->assertSame( array(), $maybe['blocking'], 'a possible ask warns and blocks nothing' );
		$none = ZEST_Desk_Paper::findings( 'estimate', '', self::body( 'Thank you' ) );
		$this->assertSame( array( array(), array(), '$630' ), array( $none['findings'], $none['blocking'], $none['limit'] ), 'nothing asked: the limit still said' );
	}

	public function test_the_limit_is_the_jobs_own_states(): void {
		$ask = '50% deposit due at signing';
		$in  = static function ( array $c ) use ( $ask ) {
			return ZEST_Desk_Paper::findings( 'estimate', '', self::body( $ask, null, $c ) );
		};
		$this->assertCount( 1, $in( array( 'state' => 'CA' ) )['blocking'] );
		$this->assertSame( array( array(), '' ), array( $in( array( 'state' => 'TX' ) )['blocking'], $in( array( 'state' => 'TX' ) )['limit'] ), 'a state with no limit' );
		$this->assertCount( 1, $in( array( 'state' => '' ) )['blocking'], 'a job whose state is not known: the strictest that could apply' );
		$this->assertCount( 1, $in( array( 'state' => 'TX', 'ship_street' => '5 Example Way', 'ship_state' => 'CA' ) )['blocking'], 'the work is done where it ships' );
		$this->assertCount( 1, $in( array( 'state' => 'CA', 'ship_street' => '5 Example Way', 'ship_state' => 'TX' ) )['blocking'], 'two states: the stricter of the two' );
		$this->assertCount( 1, $in( array( 'state' => 'TX', 'ship_street' => '5 Example Way', 'ship_state' => '' ) )['blocking'], 'shipping to a state that is not known' );
		$this->assertCount( 0, $in( array( 'state' => 'TX', 'ship_state' => 'CA' ) )['blocking'], 'no shipping address: its state is left over, and not read' );
		$GLOBALS['zdz_test_options']['zest_deposit_house_limit'] = array( 'percent' => 25 );
		$this->assertCount( 1, $in( array( 'state' => 'TX' ) )['blocking'], 'the business\'s own limit holds everywhere' );
		$this->assertCount( 1, $in( array( 'state' => 'TX', 'ship_street' => '5 Example Way', 'ship_state' => 'NV' ) )['blocking'] );
		unset( $GLOBALS['zdz_test_options']['zest_deposit_house_limit'] );
		$in( array( 'state' => 'CA' ) );
		$this->assertCount( 0, $in( array( 'state' => 'TX' ) )['blocking'], 'one document\'s limit is never another\'s' );
	}

	public function test_an_invoice_is_measured_on_the_estimate_it_was_made_from(): void {
		$inv = self::body( '', array( self::l( '50% Deposit', 300000 ) ) );
		$r   = ZEST_Desk_Paper::findings( 'invoice', 'DESK-I-1219-ABCD', $inv, 600000 );
		$this->assertSame( '$600', $r['limit'] );
		$this->assertCount( 1, $r['blocking'] );
		$this->assertFalse( $r['blocking'][0]['fixable'] );
		$r = ZEST_Desk_Paper::findings( 'invoice', 'DESK-I-1219-ABCD', $inv );
		$this->assertSame( '', $r['limit'], 'its estimate not known: only what is over at any price' );
		$this->assertCount( 1, $r['blocking'] );
		$own = ZEST_Desk_Paper::findings( 'invoice', '', self::body( '50% deposit due' ), 100000 );
		$this->assertSame( '$630', $own['limit'], 'an invoice with its own priced work is its own job' );
		$this->assertFalse( $own['blocking'][0]['fixable'], 'only an estimate\'s wording is the app\'s to fix' );
		$this->assertSame( 630000, ZEST_Desk_Paper::job_pretax( 'estimate', self::body( '', array( self::l( 'Widget', 630000 ), self::l( 'Deposit', 50000 ) ) ) ) );
		$this->assertSame( 0, ZEST_Desk_Paper::job_pretax( 'invoice', $inv ) );
	}

	public function test_the_message_above_the_document_is_read_by_the_same_rule(): void {
		$b = self::body( '' );
		$r = ZEST_Desk_Paper::message_findings( 'Please send a 50% deposit to start.', 'estimate', '', $b );
		$this->assertCount( 1, $r['blocking'] );
		$this->assertSame( array( 'Message', false, '$630' ), array( $r['blocking'][0]['where'], $r['blocking'][0]['fixable'], $r['limit'] ) );
		$this->assertSame( array(), ZEST_Desk_Paper::message_findings( 'Thanks for your time.', 'estimate', '', $b )['findings'] );
		$this->assertSame( array( 'findings' => array(), 'blocking' => array(), 'limit' => '' ), ZEST_Desk_Paper::message_findings( "  \n", 'estimate', '', $b ) );
	}

	public function test_gate_codes_are_cut_from_the_words_quoted(): void {
		$r = ZEST_Desk_Paper::findings( 'estimate', '', self::body( '50% deposit due at signing, gate code 4321' ) );
		$this->assertCount( 1, $r['blocking'] );
		$this->assertStringNotContainsString( '4321', json_encode( $r ) );
		$this->assertStringNotContainsString( '4321', ZEST_Desk_Paper::refusal( $r['blocking'], 'estimate', '1001' ) );
	}

	public function test_the_refusal_says_what_this_person_can_do(): void {
		$r = ZEST_Desk_Paper::findings( 'estimate', '1001', self::body( '50% deposit due at signing' ) );
		$t = ZEST_Desk_Paper::refusal( $r['blocking'], 'estimate', '1001' );
		$this->assertStringStartsWith( 'Estimate #1001 asks for a deposit over', $t );
		$this->assertStringContainsString( ', so it was not sent. Notes: "50% deposit due at signing" (50% is over the 10% limit).', $t );
		$this->assertStringEndsWith( 'Edit it and press "Fix the deposit wording", then send it again.', $t );
		foreach ( array(
			'hand'     => 'Edit it and change the deposit wording, then send it again.',
			'message'  => 'Change the deposit wording in your message, then send it again.',
			'old'      => 'It can\'t be sent again as it is, and its wording can\'t be changed on the desk. Change it in Estimates.',
			'approved' => 'it can\'t be emailed as it is. Make a new one with the wording changed.',
			'locked'   => 'it can\'t be emailed as it is. Make a new one with the wording changed.',
			'others'   => 'Ask an administrator or the office to change it, then send it again.',
		) as $as => $end ) {
			$this->assertStringEndsWith( $end, ZEST_Desk_Paper::refusal( $r['blocking'], 'estimate', '1001', $as ), $as );
		}
		$this->assertStringEndsWith( 'Ask Jordan Lee, who made it, or an administrator or the office, to change it, then send it again.', ZEST_Desk_Paper::refusal( $r['blocking'], 'estimate', '1001', 'others', " Jordan \n Lee " ) );
		$line = ZEST_Desk_Paper::findings( 'invoice', '12', self::body( '', array( self::l( '50% Deposit', 300000 ) ) ) );
		$this->assertStringEndsWith( 'Edit it and change the deposit wording, then send it again.', ZEST_Desk_Paper::refusal( $line['blocking'], 'invoice', '12' ), 'a priced line is changed by hand' );
		$this->assertStringStartsWith( 'Invoice #12 asks', ZEST_Desk_Paper::refusal( $line['blocking'], 'invoice', '12' ) );
		foreach ( array( '', 'hand', 'message', 'old', 'approved', 'locked', 'others' ) as $as ) {
			$this->assertSame( 0, preg_match( '/[\x{2013}\x{2014}]/u', ZEST_Desk_Paper::refusal( $r['blocking'], 'estimate', '1001', $as ) ) );
		}
	}

	public function test_with_end_keeps_the_first_sentence(): void {
		$t = 'Estimate #1001 has a payment schedule that is out of date, so it was not sent. Save it again.';
		$this->assertSame( 'Estimate #1001 has a payment schedule that is out of date, so it was not sent. Ask Casey.', ZEST_Desk_Paper::with_end( $t, 'Ask Casey.' ) );
		$this->assertSame( $t, ZEST_Desk_Paper::with_end( $t, '' ) );
		$this->assertSame( 'Another sentence.', ZEST_Desk_Paper::with_end( 'Another sentence.', 'Ask Casey.' ) );
		$this->assertSame( '', ZEST_Desk_Paper::state_end( '' ) );
		$this->assertSame( '', ZEST_Desk_Paper::state_end( 'hand' ) );
	}

	/* ── a price list's fill-ins ─────────────────────────────────────── */

	public function test_a_fill_in_left_in_a_line_is_found(): void {
		$lines = array( self::l( 'Widget', 100, '1', 'Plain, 12x24' ), self::l( 'Gadget', 100, '1', 'Paint: [Color], plug [round or flat]' ) );
		$this->assertSame( array( 1, '[Color]' ), ZEST_Desk_Paper::placeholder( $lines ) );
		$set = ZEST_Desk_Paper::fill_ins( array( 'Gadget [Color]', 'Trim [Round  or Flat]', null, 5 ) );
		$this->assertSame( array( '[color]' => true, '[round or flat]' => true ), $set );
		$this->assertSame( array( 1, '[Color]' ), ZEST_Desk_Paper::placeholder( $lines, $set ) );
		$this->assertSame( array( 1, '[round or flat]' ), ZEST_Desk_Paper::placeholder( $lines, array( '[round or flat]' => true ) ), 'only the price list\'s own' );
		$this->assertNull( ZEST_Desk_Paper::placeholder( $lines, array() ), 'a bracket a person typed is their own words' );
		foreach ( array( '[1/2 inch]', '[]', '[ Color ]', "[Two\nlines]", '[' . str_repeat( 'a', 41 ) . ']', 'Color]' ) as $t ) {
			$this->assertNull( ZEST_Desk_Paper::placeholder( array( self::l( 'Widget', 1, '1', $t ) ) ), $t );
		}
		$this->assertSame( array( 0, '[Größe]' ), ZEST_Desk_Paper::placeholder( array( self::l( 'Widget [Größe]' ) ) ) );
		$this->assertSame( array( 0, '[Color]' ), ZEST_Desk_Paper::placeholder( array( self::l( "Widget \xC3\x28 [Color]" ) ) ), 'bytes that are not valid UTF-8 hide nothing' );
	}

	/* ── the payment schedule ────────────────────────────────────────── */

	private function switches( string $desk, string $estimates, string $agreements ): void {
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Paper::SCHEDULE ]   = $desk;
		$GLOBALS['zdz_test_options']['zest_payment_notes_mode']     = $estimates;
		$GLOBALS['zdz_test_options'][ ZAGR_Settings::OPT_MODE ]     = $agreements;
		ZEST_Payment_Plan::set_config( array(
			'groups'  => array( array( 'id' => 'widgets', 'label' => 'Widgets', 'names' => array( 'widget' ) ) ),
			'deposit' => array( 'at_limit' => true ),
		) );
	}

	private static function est( string $notes, string $terms = 'Due upon completion', ?array $lines = null, string $first = 'Alex' ): array {
		$b          = self::body( $notes, $lines ?? array( self::l( 'Widget', 600000 ) ), array( 'first' => $first ) );
		$b['terms'] = $terms;
		return ZEST_Desk_Paper::fb_doc( 'estimate', 'DESK-E-0105-ABCD', $b );
	}

	public function test_the_schedules_own_switch(): void {
		foreach ( array( 'on' => 'on', ' TEST ' => 'test', 'yes' => 'off', '' => 'off', 'off' => 'off', 'On' => 'on' ) as $v => $want ) {
			$GLOBALS['zdz_test_options'][ ZEST_Desk_Paper::SCHEDULE ] = $v;
			$this->assertSame( $want, ZEST_Desk_Paper::schedule_mode(), $v );
		}
		unset( $GLOBALS['zdz_test_options'][ ZEST_Desk_Paper::SCHEDULE ] );
		$this->assertSame( 'off', ZEST_Desk_Paper::schedule_mode(), 'off until it is turned on' );
	}

	public function test_a_schedule_only_when_all_three_switches_want_it(): void {
		$GLOBALS['zdz_test_options']['zest_test_fixture'] = 'Test Customer';
		$test = self::est( '', '', null, 'Test Customer' );
		$real = self::est( '' );
		foreach ( array(
			array( 'off', 'on', 'on', false, false ),
			array( 'test', 'test', 'test', true, false ),
			array( 'test', 'on', 'on', true, false ),
			array( 'on', 'test', 'on', true, false ),
			array( 'on', 'on', 'test', true, false ),
			array( 'on', 'on', 'on', true, true ),
			array( 'on', 'off', 'on', false, false ),
			array( 'on', 'on', 'off', false, false ),
		) as $c ) {
			$this->switches( $c[0], $c[1], $c[2] );
			$this->assertSame( array( $c[3], $c[4] ), array( ZEST_Desk_Paper::schedule_wanted( $test ), ZEST_Desk_Paper::schedule_wanted( $real ) ), implode( '/', array_slice( $c, 0, 3 ) ) );
		}
	}

	public function test_the_schedule_goes_in_the_notes_and_the_terms_follow(): void {
		$this->switches( 'on', 'on', 'on' );
		list( $notes, $terms ) = ZEST_Desk_Paper::schedule_notes( 'Call first', '', self::est( 'Call first' ) );
		$this->assertStringStartsWith( "Call first\n\n", $notes );
		$this->assertTrue( ZEST_Terms_Note::has_block( $notes ) );
		$this->assertStringContainsString( '$600', $notes, 'the deposit sits at the limit of the job\'s own state' );
		$this->assertSame( ZEST_Terms_Note::TERMS, $terms );
		$this->assertSame( array( $notes, $terms ), ZEST_Desk_Paper::schedule_notes( $notes, $terms, self::est( $notes, $terms ) ), 'twice is once' );
		$this->assertNull( ZEST_Desk_Paper::schedule_refusal( self::est( $notes, $terms ) ), 'as it should read: it may go' );

		$other = array( self::l( 'Gadget', 60000 ) );
		$this->assertSame( array( 'Call first', 'Due upon completion' ), ZEST_Desk_Paper::schedule_notes( $notes, $terms, self::est( $notes, $terms, $other ) ), 'out of scope: the block taken out, the Terms back' );
		$this->assertSame( array( 'Call first', 'Net 30' ), ZEST_Desk_Paper::schedule_notes( 'Call first', 'Net 30', self::est( 'Call first', 'Net 30', $other ) ), 'terms a person typed are theirs' );
		$GLOBALS['zdz_test_options']['zest_default_terms'] = 'Due on receipt';
		$this->assertSame( 'Due on receipt', ZEST_Desk_Paper::schedule_notes( $notes, $terms, self::est( $notes, $terms, $other ) )[1] );
	}

	public function test_why_an_estimate_is_not_sent_for_its_schedule(): void {
		$this->switches( 'on', 'on', 'on' );
		list( $notes, $terms ) = ZEST_Desk_Paper::schedule_notes( 'Call first', '', self::est( 'Call first' ) );
		$other = array( self::l( 'Gadget', 60000 ) );
		$code  = static function ( array $doc ) {
			$r = ZEST_Desk_Paper::schedule_refusal( $doc );
			return $r ? $r[0] : null;
		};
		$this->assertSame( 'schedule_extra', $code( self::est( $notes, $terms, $other ) ) );
		$this->assertSame( 'schedule_extra', $code( self::est( '', $terms, $other ) ), 'its Terms alone' );
		$this->assertNull( $code( self::est( '', 'Net 30', $other ) ) );
		$this->assertSame( 'schedule_hand_edited', $code( self::est( "Call first\n\n" . ZEST_Terms_Note::words()['heading'] . "\nDeposit - \$500 at signing\ntyped by hand", $terms ) ) );
		$this->assertSame( 'schedule_bad', $code( self::est( '', $terms, array( self::l( 'Widget', 600000 ), self::l( 'Deposit', 50000 ) ) ) ) );
		$this->assertSame( 'schedule_stale', $code( self::est( 'Call first', $terms ) ), 'missing' );
		$this->assertSame( 'schedule_stale', $code( self::est( $notes ) ), 'its Terms are not the schedule\'s' );
		$this->assertSame( 'schedule_stale', $code( self::est( $notes, $terms, array( self::l( 'Widget', 700000 ) ) ) ), 'its figures are out of date' );
		$r = ZEST_Desk_Paper::schedule_refusal( self::est( 'Call first', $terms ) );
		$this->assertStringStartsWith( 'Estimate #DESK-E-0105-ABCD ', $r[1] );
		$this->assertStringEndsWith( 'so it was not sent. Ask Casey.', ZEST_Desk_Paper::with_end( $r[1], 'Ask Casey.' ) );
	}

	public function test_the_schedules_deposit_is_the_limit_of_the_jobs_own_state(): void {
		$this->switches( 'on', 'on', 'on' );
		ZEST_Payment_Plan::set_config( array( 'groups' => array( array( 'id' => 'widgets', 'names' => array( 'widget' ) ) ), 'deposit' => array( 'percent' => 50 ) ) );
		$b = static function ( string $state ) {
			$doc = ZEST_Desk_Paper::fb_doc( 'estimate', '1001', self::body( '', array( self::l( 'Widget', 600000 ) ), array( 'state' => $state ) ) );
			return ZEST_Desk_Paper::schedule_notes( '', '', $doc )[0];
		};
		$this->assertStringContainsString( '$3,000', $b( 'TX' ), 'no limit there: the business\'s own half' );
		$this->assertStringNotContainsString( '$3,000', $b( 'CA' ) );
		$this->assertStringContainsString( '$600', $b( 'CA' ), 'never over the limit' );
	}
}
