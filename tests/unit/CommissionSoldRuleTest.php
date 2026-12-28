<?php
/**
 * What counts as sold, and what is paid for it.
 *
 *   - One rule (ZCC_Classifier::invoice_units()) says how many pieces an invoice sold; the count verb, a piece worker's
 *     paycheck and the home tiles all give its number.
 *   - A line is a tip, a fee, a refund or a discount only when it says so in whole words, a discount only when it takes
 *     money off. A line that names a catalog item and still reads as one of these is listed for a person.
 *   - An option at quantity 0 and a line that only describes the job are no pieces; what came back is taken off; fractions
 *     are kept, in the count, in the pay and in the cost.
 *   - A salesperson code two people share is said, on the settings page and to the person it pays.
 *
 * Widget A costs 100 a piece, pays the piece worker 15 a piece and the salesperson 10% of (billed less cost).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-items-sold.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-salesperson-code.php';

final class CommissionSoldRuleTest extends TestCase {

	const FROM = '2026-01-01', TO = '2026-01-31';

	/** @var ZCC_Test_Billing */
	private $billing;

	protected function setUp(): void {
		$this->billing                    = ZCC_Test_World::set_up();
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		ZCC_Test_World::pay_as_worked_out();   // the arithmetic is asked here, not what waits (CommissionHeldTest)
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	/** One paid invoice of January with these lines ([ name, text, quantity, amount ], …). */
	private function invoice( array $lines, int $id = 1 ): void {
		$this->billing->put( ZCC_Test_Billing::invoice( $id, '2026-01-10', array( 'date_paid' => '2026-01-12', 'lines' => $lines ) ) );
		ZCC_FreshBooks::flush_memo();
	}

	/** Widget A by every reader of the same invoices: [ sold, paid, home tile, on the paycheck ]. */
	private function by_every_reader(): array {
		$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO, 'date_basis' => 'issued', 'also_paid' => true ) );
		$i = ZCC_Items_Sold::counts_from( ZCC_FreshBooks::get_invoices( self::FROM, self::TO ), self::FROM, self::TO );
		$p = ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO );
		return array( $t['counts']['widget-a'] ?? 0, $t['paid_basis']['counts']['widget-a'] ?? 0, $i['widget-a'] ?? 0, $p['counts']['widget-a'] ?? 0 );
	}

	private static function piece_pay(): float {
		return ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO )['paycheck']['total_pay'];
	}

	private static function commission(): array {
		return ZCC_Test_World::commission( ZCC_Test_World::ALEX, self::FROM, self::TO );
	}

	/* ── the count, by every reader alike ────────────────────────────────── */

	public function lines_and_pieces(): array {
		$three = array( 'Widget A (AL)', '', 3, 900 );
		return array(
			'three sold'                                              => array( array( $three ), 3, 45.0 ),
			'one returned: quantity -1'                               => array( array( $three, array( 'Widget A', 'returned', -1, -300 ) ), 2, 30.0 ),
			'two returned'                                            => array( array( $three, array( 'Widget A', 'returned', -2, -600 ) ), 1, 15.0 ),
			'one returned: quantity 1 at the price below zero'        => array( array( $three, array( 'Widget A', 'returned', 1, -300 ) ), 2, 30.0 ),
			'the return stands before the sale'                       => array( array( array( 'Widget A', 'returned', 1, -300 ), $three ), 2, 30.0 ),
			'one credited in full'                                    => array( array( $three, array( 'Widget A', 'credit, one came back', 1, -300 ) ), 2, 30.0 ),
			'one refunded in full'                                    => array( array( $three, array( 'Widget A', 'refund', 1, -300 ) ), 2, 30.0 ),
			'a price lowered is no return'                            => array( array( $three, array( 'Widget A', 'goodwill', 1, -30 ) ), 3, 45.0 ),
			'a discount is no return'                                 => array( array( $three, array( 'Discount', 'Widget A, one free', 1, -300 ) ), 3, 45.0 ),
			'more came back than was sold'                            => array( array( array( 'Widget A', 'returned', -2, -600 ) ), 0, 0.0 ),
			'an option nobody took'                                   => array( array( $three, array( 'Widget A', 'larger, not taken', 0, 0 ) ), 3, 45.0 ),
			'a pack nobody took'                                      => array( array( $three, array( '(4) Widget A', 'not taken', 0, 0 ) ), 3, 45.0 ),
			'only an option nobody took'                              => array( array( array( 'Widget A', 'not taken', 0, 0 ) ), 0, 0.0 ),
			'a line with no price that only describes'                => array( array( $three, array( 'Widget A', 'white, left side', 1, 0 ) ), 3, 45.0 ),
			'a line with no price that says how many'                 => array( array( $three, array( '(2) Widget A', 'replaced, no charge', 1, 0 ) ), 5, 75.0 ),
			'a line with no price and a quantity of two'              => array( array( $three, array( 'Widget A', 'replaced', 2, 0 ) ), 5, 75.0 ),
			'packs of four'                                           => array( array( array( '(4) Widget A', '', 2, 2400 ) ), 8, 120.0 ),
			'a pack of four returned'                                 => array( array( array( '(4) Widget A', '', 2, 2400 ), array( '(4) Widget A', 'returned', -1, -1200 ) ), 4, 60.0 ),
			'one of a pack returned, at the price of one'             => array( array( array( '(4) Widget A', '', 1, 1200 ), array( 'Widget A', 'returned', 1, -300 ) ), 3, 45.0 ),
			'two and a half'                                          => array( array( array( 'Widget A', '', 2.5, 750 ) ), 2.5, 37.5 ),
			'a half now'                                              => array( array( array( 'Widget A', '', 0.5, 150 ) ), 0.5, 7.5 ),
			'less than a half'                                        => array( array( array( 'Widget A', '', 0.4, 120 ) ), 0.4, 6.0 ),
			'a size is no count'                                      => array( array( array( 'Widget A', '(12x24) (50%) ($600)', 3, 900 ) ), 3, 45.0 ),
			'words that hold "tip", "credit", "refund", "reduction"'  => array( array( array( 'Widget A', 'multiple shelves', 1, 300 ), array( 'Widget A', 'stippled', 1, 300 ), array( 'Widget A', 'by an accredited fitter', 1, 300 ), array( 'Widget A', 'noise reduction', 1, 300 ), array( 'Widget A', 'non-refundable', 1, 300 ) ), 5, 75.0 ),
		);
	}

	/** @dataProvider lines_and_pieces */
	public function test_every_reader_gives_the_same_number_and_the_pay_follows_it( array $lines, $pieces, float $pay ): void {
		$this->invoice( $lines );
		$this->assertSame( array( $pieces, $pieces, $pieces, $pieces ), $this->by_every_reader() );
		$this->assertSame( $pay, self::piece_pay() );
	}

	/** The table the Charts hub's tests read too (hub/tests/test_billing_csv.py): one invoice, one answer. */
	public function test_the_website_and_the_hub_count_alike(): void {
		$table = json_decode( (string) file_get_contents( __DIR__ . '/support/sold-rule.json' ), true );
		$this->assertGreaterThan( 20, count( $table['cases'] ) );
		foreach ( $table['cases'] as $c ) {
			$lines = array_map( static function ( $l ) {
				return array( 'description' => trim( 'Widget A ' . $l['text'] ), 'desc_head' => 'Widget A', 'desc_sub' => $l['text'], 'qty' => $l['qty'], 'amount' => (float) $l['amount'] );
			}, $c['lines'] );
			$this->assertEquals( $c['units'], ZCC_Classifier::units_number( ZCC_Classifier::invoice_units( $lines )['units']['widget-a'] ?? 0 ), $c['name'] );
		}
	}

	/** The rows whose lines say a number in their words, name several items or stand under a heading; the hub's tests read them too. */
	public function test_the_website_and_the_hub_read_words_alike(): void {
		$table = json_decode( (string) file_get_contents( __DIR__ . '/support/sold-rule.json' ), true );
		$this->assertGreaterThan( 35, count( $table['said'] ) );
		$this->assertGreaterThan( 10, count( $table['jobs'] ) );
		$this->rows( $table['catalog'], $table['said'] );
		$this->rows( $table['job_catalog'], $table['jobs'] );
	}

	private function rows( array $catalog, array $cases ): void {
		usort( $catalog, static function ( $a, $b ) { return strlen( $b['name'] ) - strlen( $a['name'] ); } );   // the longest name wins
		$GLOBALS['zcc_test_catalog'] = array();
		foreach ( $catalog as $c ) {
			$GLOBALS['zcc_test_catalog'][ $c['id'] ] = array( 'id' => $c['id'], 'display_name' => $c['name'], 'type' => empty( $c['service'] ) ? 'product' : 'service', 'subtype' => '', 'aliases' => $c['words'], 'unit_noun_plural' => $c['unit'] ?? '', 'attributes' => ( empty( $c['priced_elsewhere'] ) ? array() : array( 'cost_on_zero_lines' => true ) ) + ( empty( $c['on_job'] ) ? array() : array( 'on_job' => $c['on_job'] ) ) );
		}
		ZCC_Classifier::flush();
		foreach ( $cases as $c ) {
			$GLOBALS['zdz_test_options']['zcc_work_again'] = $c['work_again'] ?? array();
			ZCC_Classifier::flush();
			$u = ZCC_Classifier::invoice_units( array_map( static function ( $l ) {
				return array( 'description' => trim( $l['name'] . ' ' . $l['text'] ), 'desc_head' => $l['name'], 'desc_sub' => $l['text'], 'qty' => $l['qty'], 'amount' => (float) $l['amount'] );
			}, $c['lines'] ) );
			$this->assertEquals( array( $c['units'], $c['look'] ?? 0 ), array( $u['units'], count( $u['unclear'] ) ), $c['name'] );
		}
	}

	/** What a site that already ran had before it could say which work done again it sells is what an update leaves it with. */
	public function test_an_update_keeps_what_was_counted(): void {
		$GLOBALS['zcc_test_catalog'] = array( 'lock' => array( 'id' => 'lock', 'display_name' => 'Door lock', 'type' => 'product', 'subtype' => '', 'aliases' => array( 'door lock', 'door locks' ), 'attributes' => array() ) );
		$count = static function ( string $text ): array {
			ZCC_Classifier::flush();
			$u = ZCC_Classifier::invoice_units( array( array( 'description' => $text, 'desc_head' => $text, 'desc_sub' => '', 'qty' => 1, 'amount' => 90.0 ) ) );
			return array( $u['units']['lock'] ?? 0, count( $u['unclear'] ) );
		};
		foreach ( ZCC_Stated_Count::WORK_AGAIN_BEFORE as $verb ) {
			$ing = preg_replace( array( '/e$/', '/([^aeiou][ao])([pt])$/' ), array( '', '$1$2$2' ), $verb ) . 'ing';   // retiling, repotting, rekeying
			foreach ( array( ucfirst( $verb ) . ' 3 door locks' => 1, ucfirst( $ing ) . ' of 3 door locks' => 1, "3 door locks, $ing" => 3, 'Hall: ' . $verb . ' 3 door locks' => 1 ) as $text => $n ) {   // such a verb before the number: the quantity stands, as billed
				unset( $GLOBALS['zdz_test_options']['zcc_work_again'] );
				$this->assertSame( array( 0, 1 ), $count( $text ), "a new site asks: $text" );
				ZCC_Reading::keep_work_again();
				$this->assertSame( array( $n, 0 ), $count( $text ), "a site that ran goes on counting: $text" );
			}
		}
		$this->assertSame( array( 0, 1 ), $count( 'Repair 3 door locks' ) );
		$this->assertSame( array( 0, 1 ), $count( 'Rebuild 3 door locks' ), 'work that is no trade\'s own word is asked about' );
		$GLOBALS['zdz_test_options']['zcc_work_again'] = array();
		ZCC_Reading::keep_work_again();
		$this->assertSame( array(), ZCC_Reading::words( 'work_again' ), 'what the business said stands' );
	}

	/** The words both sides read numbers by. One changed here alone fails here; one changed in the hub alone fails in its tests. */
	public function test_the_website_and_the_hub_have_the_same_words(): void {
		$words = json_decode( (string) file_get_contents( __DIR__ . '/support/sold-rule.json' ), true )['words'];
		$bare  = static function ( string $pattern ): string { return str_replace( '\\/', '/', (string) preg_replace( '~^/|/i?$~', '', $pattern ) ); };
		$this->assertSame( $words['EXTRA'], $bare( ZCC_Classifier::EXTRA ) );
		$this->assertSame( $words['NOT_SOLD'], $bare( ZCC_Stated_Count::NOT_SOLD ) );
		unset( $words['EXTRA'], $words['NOT_SOLD'] );
		foreach ( $words as $name => $value ) {
			$this->assertSame( $value, constant( 'ZCC_Stated_Count::' . $name ), $name );
		}
	}

	public function test_a_sum_is_rounded_once(): void {
		foreach ( array( 1, 2, 3 ) as $id ) {
			$this->invoice( array( array( 'Widget A', '', '0.3333', 100 ) ), $id );
		}
		$this->assertSame( array( 1, 1, 1, 1 ), $this->by_every_reader(), 'a third on each of three invoices' );
		$this->assertSame( 15.0, self::piece_pay() );
	}

	public function test_an_item_priced_on_another_line_counts_its_own_lines(): void {
		$GLOBALS['zcc_test_catalog']['widget-a']['attributes'] = array( 'cost_on_zero_lines' => true );
		$this->invoice( array( array( 'Whole kitchen', 'as quoted', 1, 2000 ), array( 'Widget A', 'oak', 1, 0 ) ) );
		$this->assertSame( array( 1, 1, 1, 1 ), $this->by_every_reader() );
	}

	/* ── what the answer says ────────────────────────────────────────────── */

	public function test_the_answer_names_the_jobs_a_piece_was_on_and_what_it_left_out(): void {
		$this->invoice( array( array( 'Widget A', '', 3, 900 ), array( 'Widget A', 'returned', -1, -300 ) ), 1 );
		$this->invoice( array( array( 'Gadget', '', 1, 100 ) ), 2 );
		$this->invoice( array( array( 'Service visit', '', 1, 90 ) ), 3 );
		$this->invoice( array( array( 'Widget B', '', 1, 40 ), array( 'Widget A', 'tip for the crew', 1, 20 ), array( 'Discount', '', 1, -50 ), array( 'Credit card fee', '', 1, 12 ) ), 4 );
		$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO, 'date_basis' => 'issued' ) );
		$this->assertSame( array( 3, 2, 1, 90.0, 1, 1 ), array( $t['units_total'], $t['job_count'], $t['unclassified_lines'], $t['unclassified_amount'], $t['returned'], $t['booked_as_money'] ), 'a discount and a card fee are no lines to look at; two jobs had a piece' );
		$this->assertSame( '3 units across 2 jobs invoiced in 2026-01-01 to 2026-01-31. 1 unit was taken back and is left out. 1 line names an item but reads as a fee, a tip or a refund, so it is not counted. 1 line needs a look and is not counted.', $t['message'] );
	}

	public function test_a_plain_count_says_no_more_than_it_did(): void {
		$this->invoice( array( array( 'Widget A', '', 3, 900 ) ) );
		$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO, 'date_basis' => 'issued' ) );
		$this->assertSame( '3 units across 1 job invoiced in 2026-01-01 to 2026-01-31.', $t['message'] );
		foreach ( array( 'returned', 'returned_more', 'booked_as_money' ) as $k ) {
			$this->assertArrayNotHasKey( $k, $t );
		}
	}

	public function test_the_paycheck_says_what_it_left_out(): void {
		$this->invoice( array( array( 'Widget A', '', 3, 900 ), array( 'Widget A', 'returned', -1, -300 ), array( 'Widget A', 'white', 1, 0 ), array( 'Widget B', 'returned', -1, -10 ) ) );
		$p = ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO );
		$this->assertCount( 3, $p['count_notes'] );
		$this->assertStringContainsString( 'not counted: 1.', $p['count_notes'][0] );
		$this->assertStringContainsString( 'not subtracted here: 1.', $p['count_notes'][1] );
		$this->assertStringContainsString( 'names an item at no price', $p['count_notes'][2] );
		$this->billing->docs = array();
		$this->invoice( array( array( 'Widget A', '', 3, 900 ) ) );
		$this->assertSame( array(), ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO )['count_notes'] );
	}

	/* ── what is money and no sale ───────────────────────────────────────── */

	public function words(): array {
		$out = array();
		foreach ( array(
			// a line that adds money: [ name, text, kind or '' ]
			array( 'Multiple-shelf unit', '', '' ), array( 'Stippled lamp', '', '' ), array( 'Noise reduction panel', '', '' ), array( 'Accredited inspection', '', '' ),
			array( 'Tipi', '', '' ), array( 'Antipasti platter', '', '' ), array( 'Consulting', '6 hours', '' ), array( 'Credit check', '', '' ), array( 'Anti-tip bracket', '', '' ),
			array( 'Brass tip', '', '' ), array( 'Tip-resistant shelf', '', '' ), array( 'Non-refundable deposit', '', '' ), array( 'Discount', 'typed without its minus', '' ),
			array( 'Tip', '', 'gratuity' ), array( 'Tips', '', 'gratuity' ), array( 'Tip:', '', 'gratuity' ), array( 'tip', 'for Alex', 'gratuity' ), array( 'Tip for Alex', '', 'gratuity' ), array( 'Tip 15%', '', 'gratuity' ),
			array( 'Thank you', 'tip', 'gratuity' ), array( 'Extra', 'a tip for the installers', 'gratuity' ), array( 'Gratuity 18%', '', 'gratuity' ), array( 'Gratuities', '', 'gratuity' ),
			array( 'Credit card fee', '', 'card_fee' ), array( 'Credit-card fees', '', 'card_fee' ), array( 'Processing Fees', '', 'card_fee' ), array( 'CC fee 3%', '', 'card_fee' ),
			array( 'Refund', '', 'refund' ), array( 'Refunds', '', 'refund' ), array( 'Deposit refunded', '', 'refund' ), array( 'Over-payment', '', 'refund' ), array( 'Overpayments', '', 'refund' ),
			array( 'Setup payment', '', '' ), array( 'Reimbursable', 'travel', 'pass_through' ),
		) as $w ) {
			$out[ trim( $w[0] . ' ' . $w[1] ) ] = array( $w[0], $w[1], 80.0, $w[2] );
		}
		foreach ( array( 'Discount' => 'discount', 'Discounts' => 'discount', 'Discounted' => 'discount', 'Store credit' => 'discount', 'Coupon' => 'discount', 'Price adjustment' => 'discount', 'Refund' => 'refund', 'Discontinued lamp' => '', 'Accreditation' => '' ) as $w => $kind ) {
			$out[ $w . ', money off' ] = array( $w, '', -80.0, $kind );
		}
		return $out;
	}

	/** @dataProvider words */
	public function test_a_word_inside_a_word_is_not_that_word( string $name, string $text, float $amount, string $kind ): void {
		$k = ZDZ_Compensation::classify_ledger_kind( trim( $name . ' ' . $text ), $amount, $name );
		$this->assertSame( $kind, (string) ( $k['kind'] ?? '' ) );
	}

	public function test_a_business_adds_words_of_its_own(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Compensation::OPT_LEDGER_KINDS ] = array(
			'pass_through' => array( 'words' => array( 'consulting' ) ),
			'discount'     => array( 'aliases' => array( 'rabatt', '割引' ) ),
		);
		$this->assertSame( 'pass_through', ZDZ_Compensation::classify_ledger_kind( 'Consulting, 6 hours', 900.0 )['kind'] );
		$this->assertSame( 'pass_through', ZDZ_Compensation::classify_ledger_kind( 'Reimbursable travel', 9.0 )['kind'], 'words stand beside those there are' );
		$this->assertSame( 'discount', ZDZ_Compensation::classify_ledger_kind( 'Rabatt 10%', -9.0 )['kind'] );
		$this->assertSame( 'discount', ZDZ_Compensation::classify_ledger_kind( '春の割引セール', -9.0 )['kind'], 'a script without spaces has no whole words' );
		$this->assertNull( ZDZ_Compensation::classify_ledger_kind( 'Rabatt 10%', 9.0 ), 'still a deduction only' );
	}

	public function test_text_that_is_no_utf8_is_still_read(): void {
		$this->assertSame( 'refund', ZDZ_Compensation::classify_ledger_kind( "Refund \xE9 la carte", 5.0 )['kind'] );
		$this->assertSame( 'gratuity', ZDZ_Compensation::classify_ledger_kind( "Tip \xE9", 5.0, 'Tip' )['kind'] );
	}

	/* ── commission ──────────────────────────────────────────────────────── */

	public function commissions(): array {
		return array(
			// lines, billed, cost, commission
			'plain'                                    => array( array( array( 'Widget A (AL)', 'white', 3, 900 ) ), 900.0, 300.0, 60.0 ),
			'"multiple": was billed 0, commission 0'   => array( array( array( 'Widget A (AL)', 'multiple shelves', 3, 900 ) ), 900.0, 300.0, 60.0 ),
			'"noise reduction": was cost 0'            => array( array( array( 'Widget A (AL)', 'noise reduction', 3, 900 ) ), 900.0, 300.0, 60.0 ),
			'consulting: was 0'                        => array( array( array( 'Consulting (AL)', '6 hours', 6, 900 ) ), 900.0, 0.0, 90.0 ),
			'two and a half: was the cost of three'    => array( array( array( 'Widget A (AL)', '', 2.5, 900 ) ), 900.0, 250.0, 65.0 ),
			'an option nobody took'                    => array( array( array( 'Widget A (AL)', '', 3, 900 ), array( 'Widget A', 'not taken', 0, 0 ) ), 900.0, 300.0, 60.0 ),
			'a discount'                               => array( array( array( 'Widget A (AL)', '', 3, 900 ), array( 'Discount', '', 1, -100 ) ), 800.0, 300.0, 50.0 ),
			'a tip and a card fee are never paid on'   => array( array( array( 'Widget A (AL)', '', 3, 900 ), array( 'Tip', '', 1, 50 ), array( 'Credit card fee', '', 1, 30 ) ), 900.0, 300.0, 60.0 ),
		);
	}

	/** @dataProvider commissions */
	public function test_commission_is_on_what_was_sold( array $lines, float $billed, float $cost, float $commission ): void {
		$this->invoice( $lines );
		$s = self::commission()['summary'];
		$this->assertSame( array( $billed, $cost, $commission ), array( $s['gross_billed'], $s['total_cogs'], $s['total_commission'] ) );
	}

	public function test_a_sale_read_as_a_tip_is_never_silent(): void {
		$this->invoice( array( array( 'Tip (AL)', 'Widget A, with thanks', 3, 900 ) ) );
		$f = self::commission()['flags'];
		$this->assertCount( 1, $f );
		$this->assertSame( 'warning', $f[0]['severity'] );
		$this->assertStringContainsString( 'names "Widget A"', $f[0]['reason'] );
		$p = ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO );
		$this->assertSame( array( array( 'booked_as_money', 'widget-a', 3 ) ), array_map( static function ( $r ) { return array( $r['reason'], $r['item_id'], $r['units'] ); }, $p['review'] ) );
		$this->assertStringContainsString( 'pays nobody', ZCC_Attribution::reason_text( 'booked_as_money' ) );
	}

	public function test_money_given_back_for_an_item_is_listed_and_leaves_its_cost_to_a_person(): void {
		$this->invoice( array( array( 'Widget A (AL)', '', 3, 900 ), array( 'Widget A', 'returned', -1, -300 ) ) );
		$al = self::commission();
		$this->assertSame( array( 600.0, 300.0, 30.0 ), array( $al['summary']['gross_billed'], $al['summary']['total_cogs'], $al['summary']['total_commission'] ) );
		$this->assertCount( 1, $al['flags'] );
		$this->assertStringContainsString( 'takes $300.00 off', $al['flags'][0]['reason'] );
		$this->assertStringContainsString( 'says $100.00', $al['flags'][0]['reason'] );
	}

	public function test_a_plain_discount_and_a_plain_fee_are_not_listed(): void {
		$this->invoice( array( array( 'Widget A (AL)', '', 3, 900 ), array( 'Discount', '', 1, -50 ), array( 'Credit card fee', '', 1, 12 ), array( 'Discount', 'none', 1, 0 ) ) );
		$this->assertSame( array(), self::commission()['flags'] );
	}

	/* ── one code, two people ────────────────────────────────────────────── */

	private static function both_have_al(): void {
		$GLOBALS['zdz_test_user_meta'][ ZCC_Test_World::JORDAN ]['zdz_party_code'] = 'al';
		ZDZ_Compensation::flush_code_cache();
	}

	public function test_a_code_two_people_have_is_said(): void {
		$this->invoice( array( array( 'Widget A (AL)', '', 1, 1000 ) ) );
		$this->assertSame( array(), ZDZ_Compensation::shared_codes() );
		$ask = array( 'subject' => (string) ZCC_Test_World::JORDAN, 'period' => '2026-01' );
		$GLOBALS['zdz_test_users'][ ZCC_Test_World::JORDAN ] = (object) array( 'ID' => ZCC_Test_World::JORDAN, 'display_name' => 'Jordan Example' );
		$GLOBALS['zdz_test_users'][ ZCC_Test_World::ALEX ]   = (object) array( 'ID' => ZCC_Test_World::ALEX, 'display_name' => 'Alex Example' );
		$this->assertArrayNotHasKey( 'notice', ZCC_ZANA_Bridge::commission_calc_for_zana( $ask ) );

		self::both_have_al();
		$this->assertSame( array( 'AL' => array( ZCC_Test_World::ALEX, ZCC_Test_World::JORDAN ) ), ZDZ_Compensation::shared_codes() );
		$this->assertCount( 1, ZDZ_Compensation::shared_code_notices() );
		$this->assertCount( 1, ZDZ_Compensation::shared_code_notices( ZCC_Test_World::JORDAN ) );
		$this->assertSame( array(), ZDZ_Compensation::shared_code_notices( ZCC_Test_World::SAM ) );
		$r = ZCC_ZANA_Bridge::commission_calc_for_zana( $ask );
		$this->assertSame( 0.0, $r['amount'] );
		$this->assertStringContainsString( 'AL is used by', $r['notice'], 'the second person\'s 0 is explained to the payer' );
	}

	public function test_a_code_of_ones_own_settles_it(): void {
		self::both_have_al();
		$GLOBALS['zdz_test_user_meta'][ ZCC_Test_World::ALEX ]['zl_salesperson_code'] = 'ALX';
		ZDZ_Compensation::flush_code_cache();
		$this->assertSame( array(), ZDZ_Compensation::shared_codes() );
		$this->assertSame( array( ZCC_Test_World::JORDAN, ZCC_Test_World::ALEX ), array( ZDZ_Compensation::plan_by_code( 'AL' )['party_id'], ZDZ_Compensation::plan_by_code( 'alx' )['party_id'] ) );
	}

	public function test_a_code_of_ones_own_changes_nothing_where_nobody_shares(): void {
		$GLOBALS['zdz_test_user_meta'][ ZCC_Test_World::ALEX ]['zl_salesperson_code'] = 'ALX';
		ZDZ_Compensation::flush_code_cache();
		$this->assertSame( ZCC_Test_World::ALEX, ZDZ_Compensation::plan_by_code( 'AL' )['party_id'] );
		$this->assertNull( ZDZ_Compensation::plan_by_code( 'ALX' ) );
	}

	/* ── small rules ─────────────────────────────────────────────────────── */

	public function test_the_quantity_of_a_line_is_kept_as_billed(): void {
		$raw = array( 'id' => 1, 'lines' => array() );
		foreach ( array( '3', '2.5', '0', '-1', '0.4', '', null, 'two' ) as $q ) {
			$raw['lines'][] = array( 'name' => 'Lamp', 'qty' => $q, 'amount' => array( 'amount' => '10.00' ) );
		}
		unset( $raw['lines'][6]['qty'] );
		$this->assertSame( array( 3, 2.5, 0, -1, 0.4, 1, 1, 1 ), array_column( ZCC_FreshBooks::normalize_invoice( $raw )['lines'], 'qty' ), 'a line that states none is one' );
	}

	public function test_a_fraction_is_written_the_way_the_business_writes_it(): void {
		$this->assertSame( array( '3', '2.5', '0.33' ), array_map( array( 'ZCC_Classifier', 'units_text' ), array( 3.0, 2.5, 1 / 3 ) ) );
		$this->assertSame( array( 3, 2.5, 1 ), array_map( array( 'ZCC_Classifier', 'units_number' ), array( 3.0, 2.5, 0.9999 ) ) );
		$e = ZDZ_Item_Engine::add_count( ZDZ_Item_Engine::add_count( ZDZ_Item_Engine::new_counts(), 'lamp', 2.5 ), 'lamp', 0.5 );
		$this->assertSame( 3, $e['counts']['lamp'] );
	}
}
