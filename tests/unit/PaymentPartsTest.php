<?php
/**
 * A payment schedule of two to six payments: what each comes to (worked out by hand here), what the deposit limit takes off
 * what is asked before the work, how the notes say it and know it again, what the agreement prints, and the screen and the
 * pack that set it. A business with a deposit and the rest keeps the schedule it had.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
foreach ( array( 'doc-renderer', 'pack', 'paper-settings', 'desk-settings', 'desk-pack' ) as $zdz_parts_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_parts_f . '.php';
}
unset( $zdz_parts_f );

final class PaymentPartsTest extends TestCase {

	const THREE = array( array( 'percent' => 30, 'when' => 'approve' ), array( 'percent' => 40, 'when' => 'start' ), array( 'percent' => 30, 'when' => 'done' ) );

	protected function setUp(): void {
		zdz_test_deskpg_reset();
		$GLOBALS['zdz_test_filters'] = array( 'zagr_agreement_pack' => static function () { return 'none'; } );
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'contact' => array( 'phone' => '555-0142' ) );
		ZDZ_Business_Profile::flush();
		ZEST_Terms_Note::reset();
	}

	protected function tearDown(): void {
		zdz_test_deskpg_forget();
		ZEST_Terms_Note::reset();
		foreach ( array( 'options', 'transients', 'filters' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
	}

	private static function use_parts( array $parts, array $more = array() ): void {
		$got = ZEST_Payment_Plan::check_parts( $parts );
		self::assertSame( '', $got['why'] );
		ZEST_Payment_Plan::set_config( $more + array( 'every' => true, 'parts' => $got['parts'] ) );
	}

	private static function doc( int $cents, string $notes = '', array $more = array() ): array {
		return $more + array( 'fname' => 'Alex', 'lname' => 'Rivera', 'province' => '', 'notes' => $notes, 'terms' => '', 'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => number_format( $cents / 100, 2, '.', '' ), 'code' => 'USD' ) ) ) );
	}

	private static function sums( array $plan ): array {
		return array_column( $plan['parts'], 'cents' );
	}

	/* ── what each payment comes to ───────────────────────────────────── */

	public function test_thirty_forty_thirty(): void {
		self::use_parts( self::THREE );
		$p = ZEST_Payment_Plan::build( self::doc( 100000 ) );   // 1,000.00: 300, 400, 300
		$this->assertSame( array( true, true, array( 30000, 40000, 30000 ) ), array( $p['in_scope'], $p['ok'], self::sums( $p ) ), implode( '; ', $p['why'] ) );
		$this->assertSame( array( 70000, 30000, 100000, '2' ), array( $p['deposit_cents'], $p['balance_cents'], $p['total_cents'], $p['version'] ), 'before the work, and the rest' );
		$p = ZEST_Payment_Plan::build( self::doc( 9999 ) );     // 99.99: 29.997 is 30.00, 39.996 is 40.00, and the rest 29.99
		$this->assertSame( array( 3000, 4000, 2999 ), self::sums( $p ), 'the odd cent is in the last payment, and they add up' );
		$p = ZEST_Payment_Plan::build( self::doc( 0 ) );
		$this->assertFalse( $p['in_scope'], 'an estimate without a price has no schedule' );
	}

	public function test_an_amount_never_goes_over_the_price(): void {
		self::use_parts( array( array( 'fixed_cents' => 50000, 'when' => 'approve' ), array( 'percent' => 50, 'when' => 'half' ), array( 'rest' => true, 'when' => 'done' ) ) );
		$this->assertSame( array( 50000, 100000, 50000 ), self::sums( ZEST_Payment_Plan::build( self::doc( 200000 ) ) ) );
		$this->assertSame( array( 50000, 30000 ), self::sums( ZEST_Payment_Plan::build( self::doc( 80000 ) ) ), '800: 500, then half would be 400 and only 300 is left; nothing is left for a third' );
		$this->assertSame( array( 30000 ), self::sums( ZEST_Payment_Plan::build( self::doc( 30000 ) ) ) );
	}

	public function test_the_limit_stands_over_everything_asked_before_the_work(): void {
		self::use_parts( self::THREE );
		ZEST_Deposit_Limit::set( array( 'rate_bp' => 1000, 'cap_cents' => 100000, 'whole' => true ) );   // ten percent, at most 1,000, in whole dollars
		$p = ZEST_Payment_Plan::build( self::doc( 500050 ) );   // 5,000.50: at most 500 before the work. 30 percent is over it, so 500, nothing at the start, and the rest 4,500.50
		$this->assertSame( array( 50000, 450050 ), self::sums( $p ) );
		$this->assertSame( array( true, 50000, 450050 ), array( $p['ok'], $p['deposit_cents'], $p['balance_cents'] ) );
		$this->assertSame( array( 'approve', 'done' ), array_column( $p['parts'], 'when' ) );
		self::use_parts( array( array( 'percent' => 5, 'when' => 'sign' ), array( 'percent' => 40, 'when' => 'start' ), array( 'percent' => 25, 'when' => 'half' ), array( 'rest' => true, 'when' => 'done' ) ) );
		$p = ZEST_Payment_Plan::build( self::doc( 100000 ) );   // 1,000: 50 at signing, 50 more is all the limit leaves at the start, 250 when half is done, the rest 650
		$this->assertSame( array( 5000, 5000, 25000, 65000 ), self::sums( $p ) );
		$this->assertSame( 10000, $p['deposit_cents'] );
		$this->assertSame( 10000, ZEST_Payment_Plan::deposit_for( 100000, 100000 ) );
		self::use_parts( array( array( 'percent' => 50, 'when' => 'approve' ), array( 'rest' => true, 'when' => 'start' ) ) );
		$this->assertFalse( ZEST_Payment_Plan::build( self::doc( 100000 ) )['ok'], 'everything before the work, where the law allows a tenth: no schedule at all' );
		ZEST_Deposit_Limit::set( ZEST_Deposit_Limit::none() );
		$this->assertTrue( ZEST_Payment_Plan::build( self::doc( 100000 ) )['ok'], 'where nothing limits it, a business may be paid before' );
	}

	public function test_a_deposit_and_the_rest_stay_as_they_were(): void {
		ZEST_Payment_Plan::set_config( array( 'groups' => array( array( 'id' => 'widgets', 'names' => array( 'widget' ) ) ), 'deposit' => array( 'percent' => 10 ) ) );
		$p = ZEST_Payment_Plan::build( self::doc( 100000 ) );
		$this->assertArrayNotHasKey( 'parts', $p );
		$this->assertSame( array( 10000, 90000, '1', true ), array( $p['deposit_cents'], $p['balance_cents'], $p['version'], ZEST_Payment_Plan::needs_agreement() ) );
		$this->assertSame( "PAYMENT SCHEDULE\n\nDeposit - \$100, due when you sign your agreement.\nWe place your order after your cancellation period ends.\n\nFinal payment - \$900, due when the work is done.\n\nTotal: \$1,000", ZEST_Terms_Note::render( $p, '' ) );
		$this->assertSame( array( 'deposit_cents', 'balance_cents', 'total_cents', 'plan_version' ), array_keys( ZEST_Terms_Note::parts( self::doc( 100000 ), $p, '1001', '2026-11-02' )[1] ), 'and what is signed is the same, key for key' );
	}

	public function test_a_word_of_any_alphabet_names_the_work(): void {
		ZEST_Payment_Plan::set_config( array( 'groups' => array( array( 'id' => 'k', 'names' => array( 'Küche' ) ) ), 'deposit' => array( 'percent' => 10 ) ) );
		$this->assertSame( 'k', ZEST_Payment_Plan::family( 'Neue KÜCHE, weiß', '' ) );
		$this->assertSame( '', ZEST_Payment_Plan::family( 'Küchenbank', '' ), 'a longer word is another one' );
		$this->assertSame( '', ZEST_Payment_Plan::clean_name( 'a|b' ) );
	}

	/* ── what may be typed ────────────────────────────────────────────── */

	public function test_payments_that_cannot_be(): void {
		foreach ( array(
			array( array( 'percent' => 30, 'when' => 'approve' ) ),
			array( array( 'percent' => 30, 'when' => 'approve' ), array( 'percent' => 60, 'when' => 'done' ) ),
			array( array( 'percent' => 80, 'when' => 'approve' ), array( 'percent' => 40, 'when' => 'half' ), array( 'rest' => true, 'when' => 'done' ) ),
			array( array( 'percent' => 30, 'when' => 'someday' ), array( 'rest' => true, 'when' => 'done' ) ),
			array( array( 'percent' => 30, 'fixed_cents' => 100, 'when' => 'approve' ), array( 'rest' => true, 'when' => 'done' ) ),
			array( array( 'when' => 'approve' ), array( 'rest' => true, 'when' => 'done' ) ),
			array( array( 'percent' => 30, 'when' => 'approve', 'words' => 'at {amount}' ), array( 'rest' => true, 'when' => 'done' ) ),
			array_fill( 0, 7, array( 'percent' => 10, 'when' => 'half' ) ),
		) as $i => $bad ) {
			$got = ZEST_Payment_Plan::check_parts( $bad );
			$this->assertNotSame( '', $got['why'], (string) $i );
			$this->assertSame( array(), $got['parts'] );
		}
		$this->assertSame( array( 'parts' => array(), 'why' => '' ), ZEST_Payment_Plan::check_parts( array() ) );
	}

	/* ── the notes ────────────────────────────────────────────────────── */

	public function test_the_notes_say_each_payment_and_know_their_own_again(): void {
		self::use_parts( array( array( 'percent' => 30, 'when' => 'approve' ), array( 'percent' => 40, 'when' => 'half', 'words' => 'when the pipes are in.' ), array( 'rest' => true, 'when' => 'done' ) ) );
		$plan  = ZEST_Payment_Plan::build( self::doc( 123450 ) );   // 1,234.50: 370.35, 493.80, 370.35
		$block = ZEST_Terms_Note::render( $plan, ZEST_Terms_Note::phone_line() );
		$this->assertSame( "PAYMENT SCHEDULE\n\nPayment 1 - \$370.35, due when you approve this estimate.\nPayment 2 - \$493.80, due when the pipes are in.\nPayment 3 - \$370.35, due when the work is done.\n\nTotal: \$1,234.50\n\nQuestions about your payments? Call 555-0142.", $block );
		$notes = ZEST_Terms_Note::put( 'Thank you.', $block );
		$this->assertTrue( ZEST_Terms_Note::has_block( $notes ) );
		$this->assertFalse( ZEST_Terms_Note::lookalike( $notes ) );
		$this->assertNotNull( ZEST_Terms_Note::valid_block( self::doc( 123450, $notes ) ) );
		$this->assertNull( ZEST_Terms_Note::valid_block( self::doc( 123451, $notes ) ), 'another price: out of date' );
		$this->assertSame( 'Thank you.', ZEST_Terms_Note::take_out( $notes ) );
		$this->assertSame( array( 37035, 'Notes', 'Payment 1 - $370.35, due when you approve this estimate.' ), ZEST_Terms_Note::sale_form_part( $block, self::doc( 123450, $block, array( 'fname' => 'Test', 'lname' => 'Customer' ) ) )[1] );
		self::use_parts( self::THREE );
		$this->assertTrue( ZEST_Terms_Note::has_block( $notes ), 'the payments were changed since: the block is still the app\'s own' );
		ZEST_Payment_Plan::set_config( array( 'every' => true, 'deposit' => array( 'percent' => 10 ) ) );
		$two = ZEST_Terms_Note::put( $notes, ZEST_Terms_Note::render( ZEST_Payment_Plan::build( self::doc( 123450 ) ), '' ) );
		$this->assertSame( 1, substr_count( $two, 'PAYMENT SCHEDULE' ), 'and is replaced, whichever of the two it is' );
		$this->assertStringContainsString( 'Deposit - $123.45', $two );
		$this->assertTrue( ZEST_Terms_Note::lookalike( "PAYMENT SCHEDULE\n\nHalf now, half later." ), 'a schedule typed by hand stays a person\'s own' );
	}

	public function test_the_desk_asks_agreements_only_about_an_agreement(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Paper::SCHEDULE ]  = 'on';
		$GLOBALS['zdz_test_options'][ ZEST_Terms_Note::MODE_OPTION ] = 'on';
		$GLOBALS['zdz_test_options'][ ZAGR_Settings::OPT_MODE ]    = 'off';
		self::use_parts( self::THREE );
		$this->assertTrue( ZEST_Desk_Paper::schedule_wanted( self::doc( 100000 ) ) );
		self::use_parts( array( array( 'percent' => 30, 'when' => 'sign' ), array( 'rest' => true, 'when' => 'done' ) ) );
		$this->assertFalse( ZEST_Desk_Paper::schedule_wanted( self::doc( 100000 ) ), 'it speaks of signing an agreement there is none of' );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Paper::SCHEDULE ] = 'off';
		self::use_parts( self::THREE );
		$this->assertFalse( ZEST_Desk_Paper::schedule_wanted( self::doc( 100000 ) ), 'the desk\'s own switch' );
	}

	/* ── the agreement ────────────────────────────────────────────────── */

	private static function request( array $schedule ): array {
		$doc = array( 'number' => '1001', 'date' => '2026-11-02', 'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'amount_cents' => 100000 ) ), 'contract_cents' => 100000, 'tax_cents' => 0, 'discount_cents' => 0 );
		$sp  = array( 'name' => 'Jordan Example', 'registration' => '' );
		return ZAGR_Document::check( array( 'estimate_id' => 9, 'client_id' => 3, 'is_test' => true, 'language_ok' => true, 'buyer' => array( 'name' => 'Casey Example', 'email' => 'casey@example.com', 'address_lines' => array( '1 Example Street', 'Springfield, IL 62701' ) ),
			'document' => $doc, 'schedule' => $schedule, 'salesperson' => $sp, 'doc_hash' => ZAGR_Document::doc_hash( $doc, $schedule, $sp ) ) );
	}

	public function test_an_agreement_prints_the_payments_and_checks_them(): void {
		$GLOBALS['zdz_test_filters']['zagr_agreement_pack'] = static function () { return 'us-federal'; };
		ZEST_Deposit_Limit::set( ZEST_Deposit_Limit::none() );   // a job whose state is known, and sets no limit
		self::use_parts( array( array( 'percent' => 10, 'when' => 'sign' ), array( 'percent' => 40, 'when' => 'start' ), array( 'rest' => true, 'when' => 'done' ) ) );
		$s   = ZEST_Terms_Note::parts( self::doc( 100000 ), ZEST_Payment_Plan::build( self::doc( 100000 ) ), '1001', '2026-11-02' )[1];
		$got = self::request( $s );
		$this->assertTrue( $got['ok'], (string) $got['message'] );
		$this->assertSame( array( 50000, 50000 ), array( $s['deposit_cents'], $s['balance_cents'] ) );
		$this->assertSame( array( array( 'Payment 1', 'When you sign your agreement', 10000 ), array( 'Payment 2', 'When the work begins', 40000 ), array( 'Payment 3', 'When the work is done', 50000 ) ), ZAGR_Document::schedule_rows( $got['req']['schedule'] ) );
		$this->assertSame( 10000, ZAGR_Document::due_on_signing( $s ), 'what the office collects at the signature' );
		$this->assertSame( 700, ZAGR_Document::due_on_signing( array( 'deposit_cents' => 700 ) ) );
		foreach ( array( 'amount_cents' => 10001, 'when' => 'later', 'due' => ' ' ) as $k => $v ) {
			$bad                  = $s;
			$bad['parts'][0][ $k ] = $v;
			$this->assertFalse( self::request( $bad )['ok'], $k );
		}
		$old = array( 'document' => $got['req']['document'], 'schedule' => array( 'deposit_cents' => 10000, 'balance_cents' => 90000, 'total_cents' => 100000, 'plan_version' => '1' ), 'families' => array(), 'facts' => array( 'lead' => array() ), 'packs' => array( 'us-federal' ), 'answers' => array() );
		$new = array( 'schedule' => $got['req']['schedule'] ) + $old;
		$h   = ZAGR_Document::change_summary_html( $old, $new );
		$this->assertStringContainsString( '<td><strong>Payment 2 (When the work begins)</strong></td><td>$900</td><td>$400</td>', $h );
		$this->assertStringContainsString( '<td><strong>Payment 3 (When the work is done)</strong></td><td>$0</td><td>$500</td>', $h );
		$this->assertStringContainsString( '<strong>Deposit</strong>', ZAGR_Document::change_summary_html( $old, $old ) );
	}

	/* ── the screen, the pack, and the desk's limits ──────────────────── */

	public function test_the_form_makes_a_schedule(): void {
		$form = array( 'form' => '1', 'every' => '1', 'groups' => array( array( 'id' => '', 'label' => '', 'names' => '' ) ), 'parts' => array(
			array( 'amount' => '30', 'unit' => 'percent', 'when' => 'approve', 'words' => '' ), array( 'amount' => '1,250.50', 'unit' => 'money', 'when' => 'start', 'words' => 'on the first day' ), array( 'amount' => '', 'unit' => 'percent', 'when' => 'done', 'words' => '' ), array( 'amount' => '7', 'unit' => 'percent', 'when' => '' ),
		) );
		$got = ZEST_Paper_Settings::clean_schedule( $form );
		$this->assertSame( array( 'groups' => array(), 'deposit' => array(), 'parts' => array( array( 'percent' => 30, 'when' => 'approve' ), array( 'fixed_cents' => 125050, 'when' => 'start', 'words' => 'on the first day' ), array( 'rest' => true, 'when' => 'done' ) ), 'every' => true ), $got );
		$this->assertSame( $got, ZEST_Paper_Settings::clean_schedule( $got ), 'what the app or a pack writes passes as it is' );
		$this->assertSame( array(), ZEST_Paper_Settings::clean_schedule( array( 'form' => '1', 'parts' => array( array( 'amount' => '', 'when' => '' ) ) ) ), 'nothing typed is no schedule' );

		$GLOBALS['zdz_test_options'][ ZEST_Payment_Plan::OPT ] = $was = array( 'groups' => array( array( 'id' => 'rugs', 'label' => 'Rugs', 'names' => array( 'rug' ), 'price_book_family' => 'rug_family' ) ), 'deposit' => array( 'at_limit' => true ) );
		$same = array( 'form' => '1', 'groups' => array( array( 'id' => 'rugs', 'label' => 'Rugs', 'names' => 'rug', 'price_book_family' => 'rug_family' ), array( 'id' => '', 'label' => 'Wall lamps', 'names' => 'Lamp, sconce' ) ), 'parts' => array() );
		$now  = ZEST_Paper_Settings::clean_schedule( $same );
		$this->assertSame( $was['deposit'], $now['deposit'], 'the pack\'s deposit rule stays while no payments are typed' );
		$this->assertSame( $was['groups'][0], $now['groups'][0] );
		$this->assertSame( array( 'id' => 'wall-lamps', 'label' => 'Wall lamps', 'names' => array( 'lamp', 'sconce' ), 'price_book_family' => '' ), $now['groups'][1] );
		foreach ( array(
			array( 'parts' => array( array( 'amount' => '30', 'when' => 'approve' ) ) ),
			array( 'parts' => array( array( 'amount' => '12,50', 'unit' => 'money', 'when' => 'approve' ), array( 'amount' => '', 'when' => 'done' ) ) ),
			array( 'groups' => array( array( 'names' => 'rug|lamp' ) ) ),
		) as $bad ) {
			$this->assertSame( $was, ZEST_Paper_Settings::clean_schedule( $bad + array( 'form' => '1' ) ), 'nothing is changed' );
		}
	}

	public function test_a_pack_gives_payments_and_the_desks_switch_and_limits(): void {
		$p = ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'payment_schedule' => array( 'every' => true, 'parts' => self::THREE ) ) ) ) );
		$this->assertSame( array(), $p['refused'] );
		$this->assertCount( 3, $p['writes']['zest_payment_schedule']['parts'] );
		$this->assertTrue( $p['writes']['zest_payment_schedule']['every'] );
		$p = ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'payment_schedule' => array( 'groups' => array( array( 'id' => 'rugs', 'names' => array( 'rug' ) ) ), 'deposit' => array( 'at_limit' => true ) ) ) ) ) );
		$this->assertSame( array( 'groups', 'deposit' ), array_keys( $p['writes']['zest_payment_schedule'] ), 'a pack as they were writes what it wrote' );
		$this->assertCount( 1, ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'payment_schedule' => array( 'every' => true, 'parts' => array( array( 'percent' => 10, 'when' => 'done' ) ) ) ) ) ) )['refused'] );

		$w = array_column( ZEST_Desk_Pack::plan_words( array( 'desk.payment_schedule' => true, 'desk.limits' => array( 'emails_hour' => 200 ) ) )['writes'], 'value', 'option' );
		$this->assertSame( array( ZEST_Desk_Paper::SCHEDULE => 'on', ZEST_Desk::LIMITS_OPT => array( 'emails_hour' => 200 ) ), $w );
		$bad = ZEST_Desk_Pack::plan_words( array( 'desk.payment_schedule' => 'always', 'desk.limits' => array( 'emails_hour' => 201 ) ) );
		$this->assertSame( array( array(), 2 ), array( $bad['writes'], count( $bad['refused'] ) ) );
	}

	/** Estimates made in the billing system itself, sent again: a pack may allow it; turning the history on is a person's, with the key in hand. */
	public function test_a_pack_says_whether_estimates_of_the_billing_system_are_sent_again(): void {
		$w = static function ( $v ): array { return ZEST_Desk_Pack::plan_words( array( 'desk.history_resend' => $v ) ); };
		foreach ( array( array( true, 'on' ), array( 'on', 'on' ), array( false, 'off' ), array( 'off', 'off' ) ) as $x ) {
			$this->assertSame( array( 'zest_history_resend' => $x[1] ), array_column( $w( $x[0] )['writes'], 'value', 'option' ) );
		}
		$this->assertSame( array( array(), 1 ), array( $w( 'yes' )['writes'], count( $w( 'yes' )['refused'] ) ) );
		$p = ZEST_Desk_Pack::plan_words( array( 'desk.history' => 'on', 'desk.history_mode' => 'on' ) );
		$this->assertSame( array(), $p['writes'] );
	}

	public function test_the_desks_limits_have_a_fixed_highest(): void {
		$this->assertSame( array( 15, 60, 60 ), array( ZEST_Desk::limit( 'emails_hour' ), ZEST_Desk::limit( 'emails_day' ), ZEST_Desk::limit( 'lines' ) ) );
		$GLOBALS['zdz_test_options'][ ZEST_Desk::LIMITS_OPT ] = array( 'emails_hour' => 200, 'emails_day' => 5000, 'lines' => 100 );
		$this->assertSame( array( 200, 60, 100 ), array( ZEST_Desk::limit( 'emails_hour' ), ZEST_Desk::limit( 'emails_day' ), ZEST_Desk::limit( 'lines' ) ), 'a number over the highest is not used, wherever it came from' );
		$this->assertSame( array( 'emails_hour' => 200, 'emails_day' => 300 ), ZEST_Desk_Settings::clean_limits( array( 'emails_hour' => '999', 'emails_day' => '300', 'lines' => '60' ) ), 'out of range: as it was; the usual number is kept as none' );
	}
}
