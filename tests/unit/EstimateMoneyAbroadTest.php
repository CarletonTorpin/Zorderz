<?php
/**
 * Estimates and the Document desk for a business outside the United States:
 *
 *   - a payment schedule the app wrote is known again in any currency and number format, so the estimate can be sent;
 *   - the law of one country's deposit limit holds nobody in another one, only the business's own limit does;
 *   - the reader of deposit wording finds an amount written the business's way as surely as one written in dollars.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-doc-renderer.php';

final class EstimateMoneyAbroadTest extends TestCase {

	protected function setUp(): void {
		zdz_test_deskpg_reset();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_filters'] );
		zdz_test_deskpg_forget();
	}

	private static function business( string $country, string $currency, string $format ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array(
			'contact' => array( 'address' => array( 'country' => $country ) ),
			'locale'  => array( 'currency' => $currency, 'number_format' => $format, 'currency_sign' => '' ),
		);
		ZDZ_Business_Profile::flush();
		ZEST_Deposit_Limit::reset();
	}

	/** @return array<string,array{0:string,1:string,2:string,3:string}> country, currency, number format, 1,234.50 in it */
	public function businesses(): array {
		return array(
			'United States' => array( 'US', 'USD', '1,234.56', '$1,234.50' ),
			'Britain'       => array( 'GB', 'GBP', '1,234.56', '£1,234.50' ),
			'Germany'       => array( 'DE', 'EUR', '1.234,56', '€1.234,50' ),
			'France'        => array( 'FR', 'EUR', '1 234,56', "€1\u{00A0}234,50" ),
			'Sweden'        => array( 'SE', 'SEK', '1 234,56', "kr1\u{00A0}234,50" ),
			'Switzerland'   => array( 'CH', 'CHF', "1'234.56", "CHF 1\u{2019}234.50" ),
			'South Africa'  => array( 'ZA', 'ZAR', '1 234,56', "R1\u{00A0}234,50" ),
			'Brazil'        => array( 'BR', 'BRL', '1.234,56', 'R$1.234,50' ),
			'Emirates'      => array( 'AE', 'AED', '1,234.56', 'AED 1,234.50' ),
		);
	}

	private static function estimate( string $notes, string $terms = 'Due upon completion', int $rate = 123450 ): array {
		return ZEST_Desk_Paper::fb_doc( 'estimate', 'DESK-E-0105-ABCD', array(
			'customer' => array( 'name' => 'Alex Rivera', 'first' => 'Alex', 'last' => 'Rivera', 'street' => '100 Example Way', 'city' => 'Springfield', 'state' => '', 'zip' => '' ),
			'lines'    => array( zdz_test_deskpg_line( 'Lamp', $rate, '2', 'White' ) ),
			'notes'    => $notes,
			'terms'    => $terms,
		) );
	}

	/** @dataProvider businesses */
	public function test_an_estimate_with_a_payment_schedule_can_be_sent( string $country, string $currency, string $format, string $money ): void {
		self::business( $country, $currency, $format );
		ZEST_Payment_Plan::set_config( array( 'groups' => array( array( 'id' => 'lamps', 'names' => array( 'lamp' ) ) ), 'deposit' => array( 'fixed_cents' => 12350 ) ) );
		$this->assertSame( $money, ZEST_Payment_Plan::money( 123450 ), 'the schedule writes amounts as every other page does' );
		$this->assertSame( ZEST_Deposit_Limit::money( 123450 ), ZEST_Payment_Plan::money( 123450 ) );

		list( $notes, $terms ) = ZEST_Desk_Paper::schedule_notes( 'Thank you.', '', self::estimate( 'Thank you.' ) );
		$this->assertStringContainsString( ZDZ_Business_Profile::money( 2469, 0 ), $notes );
		$this->assertTrue( ZEST_Terms_Note::has_block( $notes ), 'the app knows its own block' );
		$this->assertFalse( ZEST_Terms_Note::lookalike( $notes ) );
		$this->assertSame( ZEST_Terms_Note::TERMS, $terms );
		$this->assertNull( ZEST_Desk_Paper::schedule_refusal( self::estimate( $notes, $terms ) ) );
		$this->assertSame( array( $notes, $terms ), ZEST_Desk_Paper::schedule_notes( $notes, $terms, self::estimate( $notes, $terms ) ), 'saved again: one block still' );
		$this->assertNull( ZEST_Desk_Paper::schedule_refusal( self::estimate( str_replace( "\u{00A0}", ' ', $notes ), $terms ) ), 'a plain space between thousands is the same amount' );
		$this->assertSame( 'schedule_stale', ZEST_Desk_Paper::schedule_refusal( self::estimate( $notes, $terms, 200000 ) )[0], 'another price: out of date' );
		$this->assertSame( 'Thank you.', ZEST_Terms_Note::take_out( $notes ) );
	}

	/** A business that changes its currency or its number format: the block it wrote before is still the app's own, and is put right. */
	public function test_a_block_from_before_a_change_of_currency_is_the_apps_own(): void {
		ZEST_Payment_Plan::set_config( array( 'groups' => array( array( 'id' => 'lamps', 'names' => array( 'lamp' ) ) ), 'deposit' => array( 'percent' => 10 ) ) );
		foreach ( $this->businesses() as $from => $a ) {
			self::business( $a[0], $a[1], $a[2] );
			list( $notes, $terms ) = ZEST_Desk_Paper::schedule_notes( '', '', self::estimate( '' ) );
			self::business( 'IE', 'EUR', '1,234.56' );
			$this->assertTrue( ZEST_Terms_Note::has_block( $notes ), $from );
			list( $now, $t ) = ZEST_Desk_Paper::schedule_notes( $notes, $terms, self::estimate( $notes, $terms ) );
			$this->assertStringContainsString( '€2,469', $now, $from );
			$this->assertNull( ZEST_Desk_Paper::schedule_refusal( self::estimate( $now, $t ) ), $from );
		}
		// what 2.1 wrote for a decimal comma: a point before the cents
		self::business( 'DE', 'EUR', '1.234,56' );
		$old = str_replace( '€2.469', '€2.469.50', ZEST_Desk_Paper::schedule_notes( '', '', self::estimate( '' ) )[0] );
		$this->assertTrue( ZEST_Terms_Note::has_block( $old ) );
		$this->assertFalse( ZEST_Terms_Note::has_block( str_replace( 'when the work is done', 'when the work is finished', $old ) ), 'other words are a person\'s' );
	}

	/* ── whose law ───────────────────────────────────────────────────── */

	public function test_one_countrys_deposit_law_holds_nobody_in_another(): void {
		foreach ( $this->businesses() as $name => $b ) {
			self::business( $b[0], $b[1], $b[2] );
			foreach ( array( '', 'CA', 'TX' ) as $region ) {   // "CA" is a province's code elsewhere
				$limit = ZEST_Deposit_Limit::for_region( $region );
				if ( 'US' !== $b[0] ) {
					$this->assertSame( ZEST_Deposit_Limit::none(), $limit, "$name $region" );
				} else {
					$this->assertSame( 'TX' === $region ? null : 100000, $limit['cap_cents'], "$name $region" );
				}
			}
			$found = ZEST_Desk_Paper::findings( 'estimate', 'DESK-E-0105-ABCD', self::body( 'Deposit: 25% due when you sign.' ) );
			$this->assertSame( 'US' === $b[0] ? 1 : 0, count( $found['blocking'] ), $name );
		}
		self::business( 'PR', 'USD', '1,234.56' );
		$this->assertSame( 100000, ZEST_Deposit_Limit::for_region( '' )['cap_cents'], 'Puerto Rico is under the packs of the United States' );
	}

	private static function body( string $notes ): array {
		return array( 'customer' => array( 'name' => 'Alex Rivera', 'state' => '' ), 'lines' => array( zdz_test_deskpg_line( 'Lamp', 400000 ) ), 'notes' => $notes, 'terms' => '' );
	}

	/** The business's own limit (25% of 4,000) sees an amount in any currency, on either side of its sign. */
	public function test_the_businesss_own_limit_reads_its_own_money(): void {
		$own = array(
			'United States' => array( 'over' => array( '$2,000', 'USD 2,000', '$2k', '$2,000.00' ), 'within' => array( '$1,000', '$999.99' ) ),
			'Britain'       => array( 'over' => array( '£2,000', 'GBP 2,000', '£ 2000', '£2k', '2,000 pounds', '£1,000.01' ), 'within' => array( '£1,000', '£999.99' ) ),
			'Germany'       => array( 'over' => array( '€2.000', '2.000 €', '2.000,50 EUR', '€2000', '€ 2.000,-', '1.000,01 €' ), 'within' => array( '1.000 €', '€999,99', '200,50 €' ) ),
			'France'        => array( 'over' => array( '2 000 €', "2\u{202F}000,50 €", '€2 000' ), 'within' => array( '1 000 €', '999,99 €' ) ),
			'Sweden'        => array( 'over' => array( '2 000 kr', 'kr 2 000', 'kr2000', '2 000:-' ), 'within' => array( '1 000 kr', 'kr 999,99' ) ),
			'Switzerland'   => array( 'over' => array( "CHF 2'000", "2\u{2019}000 CHF" ), 'within' => array( 'CHF 1000' ) ),
			'South Africa'  => array( 'over' => array( 'R2 000', 'R 2 000,00', 'ZAR 2000' ), 'within' => array( 'R 1 000', 'R999,99' ) ),
			'Brazil'        => array( 'over' => array( 'R$ 2.000,00' ), 'within' => array( 'R$ 1.000,00' ) ),
			'Emirates'      => array( 'over' => array( 'AED 2,000' ), 'within' => array( 'AED 1,000' ) ),
		);
		$GLOBALS['zdz_test_options']['zest_deposit_house_limit'] = array( 'percent' => 25 );
		$GLOBALS['zdz_test_filters']['zagr_agreement_pack']      = static function () { return 'none'; };
		foreach ( $this->businesses() as $name => $b ) {
			self::business( $b[0], $b[1], $b[2] );
			ZAGR_Pack::forget();
			foreach ( array( 'Deposit: %s due when you sign.', 'A deposit of %s is required to start.', '%s deposit', 'Deposit when you sign: %s', '%s is due at signing' ) as $words ) {
				foreach ( $own[ $name ] as $side => $amounts ) {
					foreach ( $amounts as $a ) {
						$text  = sprintf( $words, $a );
						$found = ZEST_Desk_Paper::findings( 'estimate', 'DESK-E-0105-ABCD', self::body( $text ) );
						$this->assertSame( 'over' === $side ? 1 : 0, count( $found['blocking'] ), "$name: $text" );
						if ( 'over' === $side ) {
							$this->assertSame( $text, rtrim( $found['findings'][0]['words'], '.' ) . ( '.' === substr( $text, -1 ) ? '.' : '' ), 'the words quoted are the person\'s own' );
						}
					}
				}
			}
		}
	}

	/** Fix writes the business's own sentence, knows it again, and measures it against the price of the day. */
	public function test_fix_writes_and_knows_its_own_sentence(): void {
		$GLOBALS['zdz_test_options']['zest_deposit_house_limit'] = array( 'percent' => 25 );
		$GLOBALS['zdz_test_filters']['zagr_agreement_pack']      = static function () { return 'none'; };
		foreach ( $this->businesses() as $name => $b ) {
			self::business( $b[0], $b[1], $b[2] );
			ZAGR_Pack::forget();
			list( $text, $removed, $wrote ) = ZEST_Deposit_Rule::fix( 'Deposit: 50% due when you sign.', 493800 );
			$this->assertSame( 'Deposit: ' . $b[3] . ', due when you approve this estimate. Balance due upon completion.', $text, $name );
			$this->assertSame( array(), ZEST_Deposit_Rule::find( $text, 493800 ), "$name: at the limit is within it" );
			$this->assertCount( 1, ZEST_Deposit_Rule::find( $text, 493600 ), "$name: a cent over is over" );
			$this->assertSame( array( $text, array(), '' ), ZEST_Deposit_Rule::fix( $text, 493800 ), "$name: fixing twice changes nothing" );
		}
	}

	/* ── prices out, measurements whole ──────────────────────────────── */

	/** The blocks that go to the shop and to the CRM: no price in any currency, and no size without its width. */
	public function test_a_measurement_note_loses_its_prices_and_no_figure_else(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-added-measurements.php';
		foreach ( $this->businesses() as $name => $b ) {
			self::business( $b[0], $b[1], $b[2] );
			$this->assertSame( 'SHELVER 3 [12" x 24"] WHITE', ZEST_Added_Measurements::strip_money( 'SHELVER 3 [12" x 24"] WHITE' ), $name );
			$this->assertSame( 'LAMP 12 x 24 WHITE', ZEST_Added_Measurements::strip_money( 'LAMP 12 x 24 WHITE' ), $name );
			$this->assertSame( 'Shelf 12 x 24, oak', ZEST_Added_Measurements::strip_money( "Shelf 12 x 24 @ {$b[3]}, oak" ), $name );
			$rows = ZEST_Added_Measurements::note_item_lines( array( array( 'description' => "TABLE 300 x 500 {$b[3]}", 'sub_description' => 'R 12 x 24', 'quantity' => 2 ) ) );
			$this->assertStringContainsString( 'TABLE 300 x 500', $rows[0], $name );
			$this->assertStringContainsString( 'R 12 x 24', $rows[0], $name );
			$this->assertStringNotContainsString( '234', $rows[0], $name );
		}
	}

	/* ── Estimates' own paper ────────────────────────────────────────── */

	private static function text( array $doc ): string {
		$html = ZEST_Doc_Renderer::render_html( $doc + array( 'number' => '1001', 'date' => '2026-06-01', 'due_date' => '2026-07-01', 'customer' => array( 'lines' => array( 'Alex Rivera' ) ),
			'items' => array( array( 'kind' => 'item', 'description' => 'Lamp', 'quantity' => 2.5, 'unit_price' => 1234.5 ) ), 'company' => array( 'name' => 'Example Co' ) ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( str_replace( '<', ' <', substr( $html, (int) strpos( $html, '<body>' ) ) ) ), ENT_QUOTES ) ) );
	}

	public function test_the_paper_names_and_writes_the_businesss_currency(): void {
		$want = array(
			'United States' => array( '$1,234.50 2.5 $3,086.25', 'Estimate Total (USD) $3,086.25', 'Subtotal 3,086.25' ),
			'Britain'       => array( '£1,234.50 2.5 £3,086.25', 'Estimate Total (GBP) £3,086.25', 'Subtotal 3,086.25' ),
			'Germany'       => array( '€1.234,50 2,5 €3.086,25', 'Estimate Total (EUR) €3.086,25', 'Subtotal 3.086,25' ),
			'Sweden'        => array( 'kr1 234,50 2,5 kr3 086,25', 'Estimate Total (SEK) kr3 086,25', 'Subtotal 3 086,25' ),
		);
		foreach ( $want as $name => $parts ) {
			$b = $this->businesses()[ $name ];
			self::business( $b[0], $b[1], $b[2] );
			$paper = self::text( array( 'kind' => 'estimate' ) );
			foreach ( $parts as $part ) {
				$this->assertStringContainsString( $part, $paper, $name );
			}
			$invoice = self::text( array( 'kind' => 'invoice', 'amount_paid' => 86.25 ) );
			$this->assertStringContainsString( 'Amount Due (' . $b[1] . ') ' . (string) preg_replace( '/\s+/u', ' ', ZDZ_Business_Profile::money( 3000 ) ), $invoice, $name );
			$this->assertSame( 'US' === $b[0], false !== strpos( $invoice, 'USD' ), $name );
		}
		self::business( 'JP', 'JPY', '1,234.56' );
		$paper = self::text( array( 'kind' => 'estimate', 'items' => array( array( 'kind' => 'item', 'description' => 'Lamp', 'quantity' => 2.5, 'unit_price' => 333 ) ) ) );
		$this->assertStringContainsString( '¥333 2.5 ¥833 Subtotal 833', $paper );
		$this->assertStringContainsString( 'Estimate Total (JPY) ¥833', $paper );
	}

	/** Each line is rounded by itself, then added: a paper's total is the sum of its lines, and the Document desk's total. */
	public function test_a_papers_total_is_the_sum_of_its_lines(): void {
		self::business( 'US', 'USD', '1,234.56' );
		$t = ZEST_Doc_Renderer::compute_totals( array( array( 'unit_price' => 85.21, 'quantity' => 3.25 ), array( 'unit_price' => 53.83, 'quantity' => 1.75 ) ) );
		$this->assertSame( 371.13, $t['total'] );
		$row = array( 'items_json' => json_encode( array( array( 'description' => 'Lamp', 'unit_price' => 85.21, 'quantity' => 3.25 ), array( 'description' => 'Shelf', 'unit_price' => 53.83, 'quantity' => 1.75 ) ) ), 'discount_type' => 'none', 'customer_name' => 'Alex Rivera' );
		$this->assertSame( 371.13, ZEST_Doc_Renderer::row_total( $row ) );
		mt_srand( 11 );
		for ( $i = 0; $i < 3000; $i++ ) {
			$items = array();
			$desk  = 0;
			for ( $k = mt_rand( 2, 6 ); $k > 0; $k-- ) {
				$q       = mt_rand( 1, 400 ) / ( array( 1, 4, 8, 100 )[ $k % 4 ] );
				$c       = mt_rand( 1, 99999 );
				$items[] = array( 'unit_price' => $c / 100, 'quantity' => $q );
				$desk   += ZEST_Docs_Gate::line_cents( rtrim( rtrim( number_format( $q, 4, '.', '' ), '0' ), '.' ), $c );
			}
			$this->assertSame( $desk, (int) round( ZEST_Doc_Renderer::compute_totals( $items )['total'] * 100 ), json_encode( $items ) );
		}
		$off = ZEST_Doc_Renderer::compute_totals( array( array( 'line_total' => 250.0 ) ), 'percent', 10 );
		$this->assertSame( array( 25.0, 225.0 ), array( $off['discount_amount'], $off['total'] ) );
		$this->assertSame( '7.5% Discount', ZEST_Doc_Renderer::compute_totals( array( array( 'line_total' => 10 ) ), 'percent', 7.5 )['discount_label'] );
		$this->assertSame( 400.0, ZEST_Doc_Renderer::compute_totals( array( array( 'line_total' => 400.0, 'unit_price' => 100, 'quantity' => 1 ) ) )['total'], 'a lot\'s own stated amount stands' );
	}

	/** A currency without cents: the schedule states whole amounts that add up. */
	public function test_a_schedule_in_a_currency_without_cents(): void {
		self::business( 'JP', 'JPY', '1,234.56' );
		ZEST_Payment_Plan::set_config( array( 'groups' => array( array( 'id' => 'lamps', 'names' => array( 'lamp' ) ) ), 'deposit' => array( 'percent' => 33 ) ) );
		$doc  = array( 'lines' => array( array( 'name' => 'Lamp', 'description' => '', 'qty' => '2.5', 'unit_cost' => array( 'amount' => '333.00' ), 'taxName1' => 'Tax', 'taxAmount1' => '10' ) ) );
		$plan = ZEST_Payment_Plan::build( $doc );
		$this->assertSame( array( 83300, 8300, 91600 ), array( $plan['pretax_cents'], $plan['tax_cents'], $plan['total_cents'] ) );
		$this->assertSame( array( 27400, 64200 ), array( $plan['deposit_cents'], $plan['balance_cents'] ) );
		$this->assertSame( '¥274', ZEST_Payment_Plan::money( $plan['deposit_cents'] ) );
	}

	/** The form for the signing: its figures as the business writes them, and the one a person types read the same way. */
	public function test_the_sale_forms_down_payment_is_typed_the_businesss_way(): void {
		$dp    = array( 'cap' => 123450, 'locked' => false, 'seen' => 'x', 'contract' => 500000 );
		$typed = static function ( string $down ) use ( $dp ) {
			$r = ZEST_Sale_Form::check_print( $dp, array( 'signing' => '2026-01-05', 'down' => $down, 'seen' => 'x' ), '2026-01-05', false );
			return $r['ok'] ? $r['extra']['down'] : $r['message'];
		};
		foreach ( $this->businesses() as $name => $b ) {
			self::business( $b[0], $b[1], $b[2] );
			$this->assertSame( 123450, $typed( ZEST_Sale_Form::money( 123450 ) ), "$name: the figure the sheet fills in" );
			$this->assertSame( 123450, $typed( $b[3] ), $name );
		}
		self::business( 'DE', 'EUR', '1.234,56' );
		$this->assertSame( '1.234,50', ZEST_Sale_Form::money( 123450 ) );
		$this->assertSame( 'Write the downpayment as a figure, like 500,00, or leave it empty to write it by hand.', $typed( '1,234.50' ), 'two readings: neither' );
	}
}
