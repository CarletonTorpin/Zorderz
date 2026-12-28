<?php
/**
 * Estimates: the sale form.
 *
 *   - facts(): one item per priced line with its $0 parts listed under the priced line above it; the app's location
 *     line is never a part; a deposit charge or a credit for money already paid leaves the price and the payments for
 *     the pen; the price column adds up to the contract price.
 *   - check_print(): the signing day must be close to today; the downpayment is the form's own figure or the pen, never
 *     another figure; the sheet's hash must match the estimate as it is now; the age question is required only where
 *     the job's legal packs ask it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';

final class EstimateSaleFormTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		ZEST_Deposit_Limit::reset();
		ZEST_Deposit_Limit::set( ZEST_Deposit_Limit::fold( array( array( 'fixed_cents' => 100000, 'percent' => 10, 'whole_dollars' => true ) ) ) );
		ZEST_Payment_Plan::set_config( array( 'deposit' => array( 'at_limit' => true ) ) );
	}

	protected function tearDown(): void {
		ZEST_Deposit_Limit::reset();
		ZEST_Payment_Plan::set_config( null );
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private static function doc( array $extra_lines = array() ): array {
		return array(
			'id'              => '501',
			'estimate_number' => '1001',
			'fname'           => 'Riley',
			'lname'           => 'Example',
			'street'          => '12 Example St',
			'street2'         => '555-555-0100',
			'city'            => 'Exampleton',
			'province'        => 'ZZ',
			'code'            => '00000',
			'amount'          => '5000.00',
			'notes'           => '',
			'lines'           => array_merge( array(
				array( 'name' => 'Location', 'description' => 'Exampleton - (AA)', 'qty' => '1', 'unit_cost' => array( 'amount' => '0' ) ),
				array( 'name' => 'Widget, large', 'description' => 'White', 'qty' => '2', 'unit_cost' => array( 'amount' => '2400.00' ) ),
				array( 'name' => 'Mounting kit', 'description' => '', 'qty' => '2', 'unit_cost' => array( 'amount' => '0' ) ),
				array( 'name' => 'Delivery', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '200.00' ) ),
			), $extra_lines ),
		);
	}

	public function test_facts_list_items_with_their_parts_and_add_up(): void {
		$f = ZEST_Sale_Form::facts( self::doc(), array( 'email' => 'riley@example.com', 'phone' => '555-555-0100', 'salesperson' => 'Alex', 'signing' => '2026-01-05', 'down' => 50000 ) );
		$this->assertCount( 2, $f['items'] );
		$this->assertSame( 'Widget, large', $f['items'][0]['what'] );
		$this->assertStringContainsString( 'Includes: Mounting kit (2).', $f['items'][0]['notes'] );
		$this->assertSame( '5,000.00', $f['contract'] );
		$this->assertSame( '500.00', $f['down'] );
		$this->assertSame( '4,500.00', $f['final'] );
		$this->assertSame( 0, $f['adjust_cents'] );
		$this->assertSame( 'Riley Example', $f['prepared'] );
		$this->assertSame( '12 Example St', $f['street'], 'a second street line that is only a phone is left out' );
	}

	public function test_a_deposit_charge_leaves_the_price_for_the_pen(): void {
		$doc = self::doc( array( array( 'name' => 'Deposit', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '500.00' ) ) ) );
		$dp  = ZEST_Sale_Form::downpayment( $doc );
		$this->assertTrue( $dp['locked'] );
		$f = ZEST_Sale_Form::facts( $doc, array( 'down' => 50000, 'signing' => '2026-01-05' ) );
		$this->assertSame( '', $f['contract'] );
		$this->assertSame( '', $f['down'] );
	}

	public function test_the_form_figure_is_the_deposit_within_the_limit(): void {
		$dp = ZEST_Sale_Form::downpayment( self::doc() );
		$this->assertSame( 50000, $dp['cap'] );
		$this->assertSame( 500000, $dp['contract'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $dp['seen'] );
	}

	public function test_check_print_takes_only_the_form_figure_or_the_pen(): void {
		$dp    = ZEST_Sale_Form::downpayment( self::doc() );
		$today = '2026-01-05';
		$ok    = ZEST_Sale_Form::check_print( $dp, array( 'signing' => $today, 'down' => '500', 'seen' => $dp['seen'] ), $today, false );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( 50000, $ok['extra']['down'] );
		$pen = ZEST_Sale_Form::check_print( $dp, array( 'signing' => $today, 'down' => '', 'seen' => $dp['seen'] ), $today, false );
		$this->assertTrue( $pen['ok'] );
		$this->assertNull( $pen['extra']['down'] );
		$this->assertSame( 'down', ZEST_Sale_Form::check_print( $dp, array( 'signing' => $today, 'down' => '2500', 'seen' => $dp['seen'] ), $today, false )['code'], 'half the price is refused' );
		$this->assertSame( 'down', ZEST_Sale_Form::check_print( $dp, array( 'signing' => $today, 'down' => 'abc', 'seen' => $dp['seen'] ), $today, false )['code'] );
		$this->assertSame( 'down', ZEST_Sale_Form::check_print( $dp, array( 'signing' => $today, 'seen' => $dp['seen'] ), $today, false )['code'], 'the figure must be sent, even empty' );
	}

	public function test_check_print_refuses_a_changed_estimate_and_a_far_signing_day(): void {
		$dp    = ZEST_Sale_Form::downpayment( self::doc() );
		$today = '2026-01-05';
		$this->assertSame( 'changed', ZEST_Sale_Form::check_print( $dp, array( 'signing' => $today, 'down' => '', 'seen' => 'deadbeefdeadbeef' ), $today, false )['code'] );
		$this->assertSame( 'signing', ZEST_Sale_Form::check_print( $dp, array( 'signing' => '2026-02-20', 'down' => '', 'seen' => $dp['seen'] ), $today, false )['code'] );
		$this->assertSame( 'signing', ZEST_Sale_Form::check_print( $dp, array( 'signing' => '2026-02-30', 'down' => '', 'seen' => $dp['seen'] ), $today, false )['code'] );
		$this->assertTrue( ZEST_Sale_Form::check_print( $dp, array( 'signing' => '2026-01-02', 'down' => '', 'seen' => $dp['seen'] ), $today, false )['ok'], 'three days back is fine' );
	}

	public function test_the_age_question_is_required_only_where_the_packs_ask_it(): void {
		$dp    = ZEST_Sale_Form::downpayment( self::doc() );
		$today = '2026-01-05';
		$in    = array( 'signing' => $today, 'down' => '', 'seen' => $dp['seen'] );
		$this->assertSame( 'older', ZEST_Sale_Form::check_print( $dp, $in, $today, true )['code'] );
		$this->assertTrue( ZEST_Sale_Form::check_print( $dp, $in + array( 'older' => 'no' ), $today, true )['ok'] );
		$this->assertTrue( ZEST_Sale_Form::check_print( $dp, $in, $today, false )['ok'] );
	}

	private static function form( array $fields, array $more = array() ): ?array {
		return ZEST_Sale_Paper::clean( $more + array( 'blank_url' => 'https://forms.example.com/form.pdf', 'sha256' => str_repeat( 'a', 64 ), 'fields' => $fields ) );
	}

	public function test_the_facts_go_in_the_boxes_the_business_chose(): void {
		$f = ZEST_Sale_Form::facts( self::doc(), array( 'signing' => '2026-01-05', 'down' => null ) );
		$w = ZEST_Sale_Paper::words( $f, self::form( array( 'BuyerName' => 'prepared', 'Item1' => 'items.0.what', 'Item2' => 'items.1.what', 'Item3' => 'items.2.what', 'Text1' => 'items.0.notes', 'Price' => 'contract', 'Day' => 'signing', 'By' => 'cancel_by', 'Nothing' => 'no_such' ) ) );
		$this->assertSame( array( 'Riley Example', 'Widget, large', '5,000.00' ), array( $w['fields']['BuyerName'], $w['fields']['Item1'], $w['fields']['Price'] ) );
		$this->assertStringContainsString( '2026', $w['fields']['Day'] );
		$this->assertStringNotContainsString( '2026-01-05', $w['fields']['Day'], 'the day as the business writes one' );
		$this->assertArrayNotHasKey( 'Nothing', $w['fields'], 'a fact there is none of is not kept' );
		$this->assertArrayNotHasKey( 'By', $w['fields'], 'a day that cannot be said is left for the pen' );
		$this->assertStringContainsString( 'last day to cancel', implode( ' ', $w['notes'] ) );
	}

	/** Facts with $n priced lines of 10.00 each, 1.60 tax and 5.00 off. */
	private static function many( int $n ): array {
		$items = array();
		for ( $i = 1; $i <= $n; $i++ ) { $items[] = array( 'what' => "Lamp {$i}", 'notes' => 'Black', 'qty' => '1', 'price' => '10.00', 'cents' => 1000 ); }
		return array( 'items' => $items, 'number' => '1001', 'tax_cents' => 160, 'discount_cents' => 500, 'adjust_cents' => 0, 'lines_cents' => 1000 * $n, 'contract' => ZEST_Sale_Form::money( 1000 * $n - 340 ) );
	}

	private static function rows( int $n, array $more = array() ): array {
		$out = $more;
		for ( $i = 0; $i < $n; $i++ ) { $out += array( "item_{$i}" => "items.{$i}.what", "amt_{$i}" => "items.{$i}.price" ); }
		return $out;
	}

	public function test_the_rows_of_the_form_come_to_the_contract_price(): void {
		$w = ZEST_Sale_Paper::words( self::many( 2 ), self::form( self::rows( 5 ) ) )['fields'];
		$this->assertSame( array( 'Lamp 1 - Black', '10.00', 'Tax', '1.60', 'Discount', '(5.00)' ), array( $w['item_0'], $w['amt_0'], $w['item_2'], $w['amt_2'], $w['item_3'], $w['amt_3'] ) );
		$this->assertArrayNotHasKey( 'item_4', $w );

		$w = ZEST_Sale_Paper::words( self::many( 2 ), self::form( self::rows( 5, array( 't' => 'tax', 'd' => 'discount', 'l' => 'lines' ) ) ) )['fields'];
		$this->assertSame( array( '1.60', '(5.00)', '20.00' ), array( $w['t'], $w['d'], $w['l'] ), 'a form with boxes of its own for them' );
		$this->assertArrayNotHasKey( 'item_2', $w );
	}

	public function test_more_lines_than_rows_are_never_left_out_silently(): void {
		$w = ZEST_Sale_Paper::words( self::many( 6 ), self::form( self::rows( 4 ) ) );
		$this->assertSame( array( 'Lamp 3 - Black', 'And 5 more: see estimate #1001', '26.60' ), array( $w['fields']['item_2'], $w['fields']['item_3'], $w['fields']['amt_3'] ) );
		$this->assertStringContainsString( 'Print the estimate too', implode( ' ', $w['notes'] ) );
	}

	public function test_letters_the_form_cannot_print_are_left_for_the_pen(): void {
		$w = ZEST_Sale_Paper::words( array( 'prepared' => "Riley \u{4E2D}", 'phone' => '555-0100' ), self::form( array( 'a' => 'prepared', 'b' => 'phone' ) ) );
		$this->assertSame( array( 'b' => '555-0100' ), $w['fields'] );
		$this->assertStringContainsString( 'name', $w['notes'][0] );
	}

	public function test_a_buyer_of_65_or_older_gets_their_own_form_or_none(): void {
		$own = self::form( array( 'a' => 'phone' ) );
		$this->assertSame( $own, ZEST_Sale_Paper::for_buyer( $own, false ) );
		$this->assertNull( ZEST_Sale_Paper::for_buyer( $own, true ), 'the usual one says too short a time' );
		$both = self::form( array( 'a' => 'phone' ), array( 'older' => array( 'file' => 'sale-form-0123456789abcdef.pdf', 'sha256' => str_repeat( 'b', 64 ), 'name' => 'older.pdf' ) ) );
		$it   = ZEST_Sale_Paper::for_buyer( $both, true );
		$this->assertSame( array( 'sale-form-0123456789abcdef.pdf', str_repeat( 'b', 64 ), array( 'a' => 'phone' ) ), array( $it['file'], $it['sha256'], $it['fields'] ) );
		$this->assertArrayNotHasKey( 'blank_url', $it );
	}

	public function test_only_a_form_that_can_be_checked_is_one(): void {
		$this->assertNull( ZEST_Sale_Paper::clean( array( 'blank_url' => 'http://forms.example.com/form.pdf', 'sha256' => str_repeat( 'a', 64 ), 'fields' => array() ) ) );
		$this->assertNull( ZEST_Sale_Paper::clean( array( 'blank_url' => 'https://forms.example.com/form.pdf', 'fields' => array( 'a' => 'phone' ) ) ), 'without its hash' );
		$this->assertNull( ZEST_Sale_Paper::clean( array( 'file' => '../wp-config.php', 'sha256' => str_repeat( 'a', 64 ), 'fields' => array( 'a' => 'phone' ) ) ), 'a file of its own name only' );
		$this->assertSame( array( 'a' => 'phone' ), self::form( array( 'a' => 'phone', 'b' => 'items.99.what', 'c' => 'password', '' => 'email' ) )['fields'] );
		$p = ZEST_Pack::plan( array( 'document-conventions' => array( 'estimate' => array( 'sale_form' => array( 'blank_url' => 'https://forms.example.com/form.pdf', 'sha256' => str_repeat( 'a', 64 ), 'fields' => array( 'a' => 'phone' ), 'older' => array( 'blank_url' => 'https://forms.example.com/older.pdf', 'sha256' => str_repeat( 'b', 64 ) ) ) ) ) ) );
		$this->assertSame( array(), $p['refused'] );
		$this->assertSame( str_repeat( 'b', 64 ), $p['writes']['zest_sale_form']['older']['sha256'] );
		$p = ZEST_Pack::plan( array( 'document-conventions' => array( 'estimate' => array( 'sale_form' => array( 'blank_url' => 'https://forms.example.com/form.pdf', 'sha256' => str_repeat( 'a', 64 ), 'fields' => array( 'a' => 'no such fact' ) ) ) ) ) );
		$this->assertCount( 1, $p['refused'] );
	}
}
