<?php
/**
 * Receipts: a receipt is built on this site from the job's own facts (ZRCPT_Receipt_Builder).
 *
 *   - the words: the count with its unit word, by kind, where the work was, the date and the business; a job with no
 *     count gets a receipt that gives none, and the reviewer is told;
 *   - what was done: the names of the invoice's lines, never a price, a discount, a link, a phone number, an email
 *     address or an access code;
 *   - the material cards: shown for the receipt's own item or an item a line names; a note may add a detail to such an
 *     item, never an item;
 *   - what no receipt is made without (a date, a photo, a street that gives the page a name of its own), said in plain
 *     sentences, with one log line of codes;
 *   - the business's own sentences: known keys, known placeholders, never a false "paid".
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/class-zrcpt-sanitize.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/class-zrcpt-writer.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/class-zrcpt-receipt-builder.php';

final class ReceiptsBuilderTest extends TestCase {

	private const OPTIONS = array( 'zrcpt_wording', 'zrcpt_cards', 'zrcpt_line_words' );

	protected function setUp(): void {
		$this->tearDown();
	}

	protected function tearDown(): void {
		foreach ( self::OPTIONS as $o ) {
			unset( $GLOBALS['zdz_test_options'][ $o ] );
		}
		foreach ( array( 'zrcpt_receipt_cards', 'zrcpt_receipt_wording', 'zrcpt_paperwork_words' ) as $f ) {
			unset( $GLOBALS['zdz_test_filters'][ $f ] );
		}
	}

	/** A looked-up job, changed by $over. */
	private static function job( array $over = array() ): array {
		return $over + array(
			'heading'      => 'Completed Work',
			'install_date' => 'March 3rd, 2026',
			'address'      => '12 Example Lane, Springfield, ZZ 00000',
			'count'        => 12,
			'count_words'  => '12 lamps',
			'units'        => 'lamps',
			'lines'        => array(
				array( 'name' => 'Table lamps', 'description' => 'For the study', 'qty' => '12' ),
				array( 'name' => 'Discount', 'description' => 'For a returning customer', 'qty' => '1' ),
			),
			'photo_urls'   => array( 'https://example.com/a.jpg', 'https://example.com/b.jpg' ),
		);
	}

	private static function html( array $over = array() ): string {
		$r = ZRCPT_Receipt_Builder::build( self::job( $over ) );
		self::assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_code() : '' );
		return (string) base64_decode( $r['html_base64'] );
	}

	/* ── the record ───────────────────────────────────────────────────────── */

	public function test_a_looked_up_job_becomes_a_receipt(): void {
		$r = ZRCPT_Receipt_Builder::build( self::job() );
		$this->assertSame( '12 Example Lane', $r['address_short'] );
		$this->assertSame( '12 Example Lane, Springfield, ZZ 00000', $r['address_full'], 'the whole address is kept with the record: it tells two houses apart' );
		$this->assertSame( '12-example-lane', $r['vanity_slug'] );
		$this->assertSame( 'March 3rd, 2026', $r['install_date'] );
		$this->assertSame( '12 lamps', $r['unit_summary'] );
		$this->assertSame( 12, $r['total_units'] );
		$this->assertSame( 2, $r['photo_count'] );

		$html = (string) base64_decode( $r['html_base64'] );
		$this->assertStringContainsString( 'Completed for this job: 12 lamps.', $html );
		$this->assertStringContainsString( 'On March 3rd, 2026,', $html );
		$this->assertStringContainsString( '<li>Table lamps</li>', $html );
		$this->assertStringNotContainsString( 'Discount', $html );
		$this->assertStringNotContainsString( 'ZZ 00000', $html, 'only the street is printed' );
		$this->assertStringContainsString( 'This document is a receipt for the work completed at this address.', $html );
	}

	public function test_the_same_facts_give_the_same_bytes(): void {
		$this->assertSame( self::html(), self::html(), 'an approval is bound to the page: building it again changes nothing' );
	}

	/* ── the count ────────────────────────────────────────────────────────── */

	public function test_no_count_gives_none_and_says_so(): void {
		$r    = ZRCPT_Receipt_Builder::build( self::job( array( 'count' => 0, 'count_words' => '' ) ) );
		$html = (string) base64_decode( $r['html_base64'] );
		$this->assertStringContainsString( 'The work for this job is complete.', $html );
		$this->assertStringNotContainsString( 'Completed for this job', $html );
		$this->assertDoesNotMatchRegularExpression( '/\b[01] lamps?\b/', $html, 'no invented count' );
		$this->assertSame( '', $r['unit_summary'] );
		$w = ZRCPT_Receipt_Builder::warnings( $r, false );
		$this->assertCount( 1, $w );
		$this->assertStringContainsString( 'No count was found', $w[0] );
		$this->assertSame( array(), ZRCPT_Receipt_Builder::warnings( array( 'total_units' => 3 ), false ) );
		$this->assertSame( array( 'Check the count.' ), ZRCPT_Receipt_Builder::warnings( array( 'total_units' => 0 ), true, array( 'Check the count.', '' ) ), 'a picture brings its own checks' );
	}

	public function test_the_count_by_kind_and_where_the_work_was(): void {
		$w = ZRCPT_Receipt_Builder::words_for( self::job( array( 'parts' => array( '8 lamps', '4 shelves' ) ) ) );
		$this->assertSame( 'Completed for this job: 8 lamps and 4 shelves.', $w['headline'] );
		$this->assertSame( '8 lamps and 4 shelves', $w['unit_summary'] );

		$GLOBALS['zdz_test_options']['zrcpt_line_words'] = array(
			array( 'match' => array( 'study' ), 'say' => 'the study' ),
			array( 'match' => 'office, workroom', 'say' => 'the office' ),
			array( 'match' => array( 'kitchen' ), 'say' => 'the kitchen' ),
		);
		$w = ZRCPT_Receipt_Builder::words_for( self::job() );
		$this->assertSame( 'Completed for this job: 12 lamps (the study).', $w['headline'] );
		$two = self::job();
		$two['lines'][0]['description'] = 'For the study and the office';
		$this->assertSame( 'Completed for this job: 12 lamps (the study and the office).', ZRCPT_Receipt_Builder::words_for( $two )['headline'] );

		$GLOBALS['zdz_test_options']['zrcpt_wording'] = array(
			'headline_where_one' => '{business}: {count}, {where}.',
			'headline_where'     => 'Placed in {where}: {count}.',
		);
		$this->assertSame( ': 12 lamps, the study.', ZRCPT_Receipt_Builder::words_for( self::job() )['headline'] );
		$this->assertSame( 'Placed in the study and the office: 12 lamps.', ZRCPT_Receipt_Builder::words_for( $two )['headline'] );
	}

	public function test_a_paperwork_line_says_nothing_about_where(): void {
		$GLOBALS['zdz_test_options']['zrcpt_line_words'] = array( array( 'match' => array( 'kitchen' ), 'say' => 'the kitchen' ) );
		$j            = self::job();
		$j['lines'][] = array( 'name' => 'Discount', 'description' => 'kitchen lamps left out' );
		$this->assertSame( 'Completed for this job: 12 lamps.', ZRCPT_Receipt_Builder::words_for( $j )['headline'] );
	}

	public function test_fewer_photos_than_units_is_explained_in_the_businesss_words_and_only_when_it_is_so(): void {
		$this->assertSame( 'Tap a photo to see it larger.', ZRCPT_Receipt_Builder::words_for( self::job() )['photos_note'], 'no sentence of its own to begin with' );
		$GLOBALS['zdz_test_options']['zrcpt_wording'] = array( 'photos_fewer' => 'There are fewer photos than {units}.' );
		$this->assertStringContainsString( 'fewer photos than lamps', ZRCPT_Receipt_Builder::words_for( self::job() )['photos_note'] );
		$this->assertStringNotContainsString( 'fewer photos', ZRCPT_Receipt_Builder::words_for( self::job( array( 'count' => 2 ) ) )['photos_note'] );
		$this->assertStringNotContainsString( 'fewer photos', ZRCPT_Receipt_Builder::words_for( self::job( array( 'count' => 0 ) ) )['photos_note'] );
	}

	/* ── what was done ────────────────────────────────────────────────────── */

	/** @return array<string,array{0:string,1:string}> */
	public function public_texts(): array {
		return array(
			'plain'               => array( 'Table lamps', 'Table lamps' ),
			'a size stays'        => array( 'Lamps 12x24', 'Lamps 12x24' ),
			'a price goes'        => array( 'Lamps $1,234.50 each', 'Lamps each' ),
			'a named currency'    => array( 'Lamps 1,234.50 EUR', 'Lamps' ),
			'after its figure'    => array( 'Lamps 1.234,50 € each', 'Lamps each' ),
			'a link goes'         => array( 'Lamps https://example.com/x?y=1', 'Lamps' ),
			'a phone goes'        => array( 'Lamps, call (555) 555-0123', 'Lamps, call' ),
			'a short phone goes'  => array( 'Lamps 555-0123', 'Lamps' ),
			'an email goes'      => array( 'Lamps for alex@example.com', 'Lamps for' ),
			'markup goes'         => array( '<b>Lamps</b>', 'Lamps' ),
			'a coded detail'      => array( 'Lamps for ⟦c:12⟧', '' ),
			'a number alone'      => array( '12', '' ),
			'nothing'             => array( '   ', '' ),
		);
	}

	/** @dataProvider public_texts */
	public function test_a_lines_words_on_a_public_page( string $in, string $out ): void {
		$this->assertSame( $out, ZRCPT_Receipt_Builder::public_text( $in ) );
	}

	/** Never a price, in the business's own currency either, however its thousands stand apart. */
	public function test_a_price_in_the_businesss_own_money_goes(): void {
		$own = static function ( string $currency, string $format ): void {
			$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency' => $currency, 'number_format' => $format, 'currency_sign' => '' ) );
			ZDZ_Business_Profile::flush();
		};
		$own( 'SEK', '1 234,56' );
		$this->assertSame( 'Lamps 12x24 fitted', ZRCPT_Receipt_Builder::public_text( 'Lamps 12x24 1 250,00 kr fitted' ) );
		$this->assertSame( 'Lamps 12x24 fitted', ZRCPT_Receipt_Builder::public_text( 'Lamps 12x24 kr 1 250,00 fitted' ) );
		$own( 'ZAR', '1 234,56' );
		$this->assertSame( 'LAMPOR 12 x 24', ZRCPT_Receipt_Builder::public_text( 'LAMPOR 12 x 24 R 1 250,00' ) );
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
	}

	public function test_an_access_code_keeps_its_line_off_the_page(): void {
		if ( ! class_exists( 'ZDZ_Sealed' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
		}
		$this->assertSame( '', ZRCPT_Receipt_Builder::public_text( 'Lamps, gate code 4821' ) );
		$this->assertSame( 'Lamps by the gate', ZRCPT_Receipt_Builder::public_text( 'Lamps by the gate' ) );
	}

	public function test_which_lines_are_work(): void {
		$lines = array(
			array( 'name' => 'Table lamps', 'description' => 'Tax included.' ),
			array( 'name' => 'Taxi stand cover' ),
			array( 'name' => 'Tax' ),
			array( 'name' => 'Taxes and fees' ),
			array( 'name' => 'Receipt - Link', 'description' => 'https://example.com/receipt/x/' ),
			array( 'name' => 'Location: upstairs' ),
			array( 'name' => 'Lamp not fitted', 'unit_cost' => array( 'amount' => '-40.00' ) ),
			array( 'name' => 'Table lamps', 'description' => 'A second line of the same thing' ),
			array( 'name' => '', 'description' => '(4) shelves. White. Ring twice.' ),
			'Delivery',
		);
		$this->assertSame( array( 'Table lamps', 'Taxi stand cover', '(4) shelves.', 'Delivery' ), ZRCPT_Receipt_Builder::work_items( $lines ) );
		$many = array_map( static function ( $n ) { return array( 'name' => 'Kind ' . chr( 65 + $n ) . chr( 65 + $n ) ); }, range( 0, 19 ) );
		$this->assertCount( ZRCPT_Receipt_Builder::MAX_LINES, ZRCPT_Receipt_Builder::work_items( $many ) );
	}

	public function test_the_lines_can_be_left_off(): void {
		$html = self::html( array( 'list_lines' => false ) );
		$this->assertStringNotContainsString( 'Table lamps', $html );
		$this->assertStringContainsString( '12 lamps', $html );
	}

	/* ── the material cards ───────────────────────────────────────────────── */

	private static function cards(): array {
		return array(
			array(
				'title'          => 'Reading lamp',
				'always'         => true,
				'url'            => 'https://example.com/lamp',
				'badge'          => 'New this year',
				'documents'      => array( array( 'name' => 'Care sheet', 'note' => 'Two pages' ), 'Drawing' ),
				'specifications' => array( array( 'label' => 'Material', 'value' => 'Linen' ), array( 'label' => '', 'value' => 'dropped' ) ),
			),
			array(
				'title' => 'Oak shelf',
				'item'  => 'shelf_oak',
				'match' => array( 'oak' ),
				'about' => 'Oiled by hand.',
				'pairs' => array(
					array( 'match' => array( 'silver bracket' ), 'rows' => array( array( 'label' => 'Bracket', 'value' => 'Silver', 'url' => 'https://example.com/bracket' ) ) ),
					array( 'assume' => array( 'corner' ), 'rows' => array( array( 'label' => 'Shape', 'value' => 'Quarter round' ) ) ),
				),
			),
		);
	}

	public function test_a_card_shows_for_what_the_lines_name_never_for_a_note(): void {
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = self::cards();
		$titles = static function ( array $over ): array {
			return array_column( ZRCPT_Receipt_Builder::words_for( self::job( $over ) )['cards'], 'title' );
		};
		$this->assertSame( array( 'Reading lamp' ), $titles( array() ) );
		$this->assertSame( array( 'Reading lamp' ), $titles( array( 'notes' => 'Asked about a oak shelf' ) ), 'a note never adds an item' );
		$this->assertSame( array( 'Reading lamp', 'Oak shelf' ), $titles( array( 'item' => 'shelf_oak' ) ) );
		$this->assertSame( array( 'Reading lamp', 'Oak shelf' ), $titles( array( 'items' => array( array( 'id' => 'shelf_oak', 'label' => 'Shelf' ) ) ) ) );
		$this->assertSame( array( 'Reading lamp', 'Oak shelf' ), $titles( array( 'lines' => array( array( 'name' => 'Oak shelf' ) ) ) ) );
	}

	public function test_what_goes_with_a_material(): void {
		$cards = array_filter( array_map( array( 'ZRCPT_Receipt_Builder', 'card' ), self::cards() ) );
		$rows  = static function ( string $lines, string $notes ) use ( $cards ): array {
			foreach ( ZRCPT_Receipt_Builder::pick_cards( $cards, '', array(), $lines, $notes ) as $c ) {
				if ( 'Oak shelf' === $c['title'] ) {
					return array_column( $c['specifications'], 'value' );
				}
			}
			return array( 'not shown' );
		};
		$this->assertSame( array(), $rows( 'Oak shelf', '' ) );
		$this->assertSame( array( 'Silver' ), $rows( 'Oak shelf', 'fit the silver bracket' ), 'a note adds a detail to an item a line names' );
		$this->assertSame( array( 'Quarter round' ), $rows( 'Corner oak shelf', '' ), 'assumed from the line itself' );
		$this->assertSame( array(), $rows( 'Oak shelf', 'a corner one' ), 'an assumption is never made from a note' );
		$this->assertSame( array( 'not shown' ), $rows( 'Table lamps', 'oak with a silver bracket' ) );
	}

	public function test_the_cards_on_the_page(): void {
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = self::cards();
		$html = self::html( array( 'lines' => array( array( 'name' => 'Oak shelf' ) ) ) );
		$this->assertStringContainsString( 'completed this work with Reading lamp and Oak shelf.', $html );
		$this->assertStringContainsString( '<a href="https://example.com/lamp" target="_blank" rel="noopener nofollow">Reading lamp</a>', $html );
		foreach ( array( 'New this year', 'Care sheet', 'Two pages', 'Drawing', 'Linen', 'Oiled by hand.' ) as $t ) {
			$this->assertStringContainsString( $t, $html );
		}
		$clean = ZRCPT_Sanitize::clean( $html );
		$this->assertStringContainsString( 'Care sheet', $clean, 'the cards survive the receipt sanitizer' );
		$this->assertStringContainsString( 'href="#gallery"', $clean, 'and so does the link down to the photos' );
		$this->assertStringContainsString( 'id="gallery"', $clean );
	}

	public function test_an_item_without_a_card_is_named(): void {
		$w = ZRCPT_Receipt_Builder::words_for( self::job( array( 'items' => array(
			array( 'id' => 'lamp', 'label' => 'Lamp', 'own' => true ),
			array( 'id' => 'sealant', 'label' => 'Clear sealant', 'own' => false ),
		) ) ) );
		$this->assertSame( array( 'What was done', 'Also used on this job' ), array_column( $w['sections'], 'heading' ) );
		$this->assertSame( array( 'Clear sealant' ), $w['sections'][1]['items'], 'what the receipt is about is not "also used"' );
	}

	/** @return array<string,array{0:mixed,1:string}> */
	public function bad_cards(): array {
		return array(
			'not a map'      => array( 'Lamp', 'A map' ),
			'no title'       => array( array( 'always' => true ), 'title' ),
			'never shown'    => array( array( 'title' => 'Lamp' ), 'when it is shown' ),
			'a script link'  => array( array( 'title' => 'Lamp', 'always' => true, 'url' => 'javascript:alert(1)' ), 'web address' ),
			'an empty pair'  => array( array( 'title' => 'Lamp', 'always' => true, 'pairs' => array( array( 'rows' => array( array( 'label' => 'a', 'value' => 'b' ) ) ) ) ), 'pair' ),
			'a long list'    => array( array( 'title' => 'Lamp', 'match' => array_map( static function ( $n ) { return 'word' . $n; }, range( 1, 41 ) ) ), 'At most' ),
		);
	}

	/** @dataProvider bad_cards */
	public function test_a_card_that_cannot_be_read_says_why( $raw, string $why_part ): void {
		$why = '';
		$this->assertNull( ZRCPT_Receipt_Builder::card( $raw, $why ) );
		$this->assertStringContainsString( $why_part, $why );
	}

	public function test_a_knowledge_source_may_answer_with_cards(): void {
		$GLOBALS['zdz_test_filters']['zrcpt_receipt_cards'] = static function ( $cards ) {
			return array_merge( (array) $cards, array( array( 'title' => 'From a knowledge source', 'always' => true ), 'not a card' ) );
		};
		$this->assertSame( array( 'From a knowledge source' ), array_column( ZRCPT_Receipt_Builder::configured_cards(), 'title' ) );
	}

	/* ── the business's own sentences ─────────────────────────────────────── */

	public function test_the_businesss_sentences_are_used_and_filled(): void {
		$GLOBALS['zdz_test_options']['zrcpt_wording'] = array(
			'headline'    => 'Delivered today: {count}.',
			'warranty'    => 'Bring a lamp back within a month of {date}.',
			'thanks'      => 'Thank you for choosing {business}!',
			'photos_link' => 'Look at all {photos} pictures',
			'footer_note' => '',
			'nonsense'    => 'never read',
		);
		$html = self::html();
		$this->assertStringContainsString( 'Delivered today: 12 lamps.', $html );
		$this->assertStringContainsString( '<h2>Warranty</h2><p>Bring a lamp back within a month of March 3rd, 2026.</p>', $html );
		$this->assertStringContainsString( 'Thank you for choosing', $html );
		$this->assertStringContainsString( 'Look at all <span class="photo-count">2</span> pictures', $html, 'the number stands alone: removing a photo rewrites it' );
		$this->assertStringNotContainsString( 'This document is a receipt', $html, 'an emptied sentence is not printed' );
	}

	public function test_a_sentence_is_checked(): void {
		$why = '';
		$this->assertSame( 'Done: {count}', ZRCPT_Receipt_Builder::sentence( 'headline', '  Done:   {count} ', $why ) );
		$this->assertNull( ZRCPT_Receipt_Builder::sentence( 'headline', 'Done: {price}', $why ) );
		$this->assertStringContainsString( '{price}', $why );
		$this->assertNull( ZRCPT_Receipt_Builder::sentence( 'photos_hint', 'Tap {count}', $why ) );
		$this->assertNull( ZRCPT_Receipt_Builder::sentence( 'no_such_key', 'x', $why ) );
		$this->assertNull( ZRCPT_Receipt_Builder::sentence( 'headline', str_repeat( 'a', 401 ), $why ) );
		$this->assertNull( ZRCPT_Receipt_Builder::sentence( 'headline', array( 'a' ), $why ) );
		$this->assertNull( ZRCPT_Receipt_Builder::sentence( 'unpaid_invoice_heading', 'Paid in full', $why ), 'an unconfirmed invoice is never called paid' );
		$this->assertSame( 'Your bill', ZRCPT_Receipt_Builder::sentence( 'unpaid_invoice_heading', 'Your bill' ) );
		$this->assertSame( 'Paid, thank you', ZRCPT_Receipt_Builder::sentence( 'paid_invoice_heading', 'Paid, thank you' ) );
		foreach ( array_keys( ZRCPT_Receipt_Builder::wording_defaults() ) as $key ) {
			$this->assertArrayHasKey( $key, ZRCPT_Receipt_Builder::WORDING );
			$this->assertNotNull( ZRCPT_Receipt_Builder::sentence( $key, ZRCPT_Receipt_Builder::wording_defaults()[ $key ], $why ), "$key: $why" );
		}
		$this->assertSame( array_keys( ZRCPT_Receipt_Builder::WORDING ), array_keys( ZRCPT_Receipt_Builder::wording_defaults() ) );
	}

	public function test_a_customers_words_are_never_read_as_a_template(): void {
		$this->assertSame( 'At {date} Lane', ZRCPT_Receipt_Builder::fill( 'At {address}', array( 'address' => '{date} Lane', 'date' => 'never' ) ) );
		$this->assertSame( 'Done: 3 units.', ZRCPT_Receipt_Builder::fill( 'Done: {count} ({where}).', array( 'count' => '3 units', 'where' => '' ) ) );
		$this->assertSame( 'Travaux : 3', ZRCPT_Receipt_Builder::fill( 'Travaux : {count}', array( 'count' => '3' ) ), 'the business\'s own spacing stays' );
	}

	public function test_the_invoice_panels_labels(): void {
		$this->assertSame( 'Your Invoice', ZRCPT_Receipt_Builder::section_text( 'Your Invoice', 'unpaid_invoice_heading' ) );
		$GLOBALS['zdz_test_options']['zrcpt_wording'] = array( 'open_invoice_label' => 'See the bill' );
		$this->assertSame( 'See the bill', ZRCPT_Receipt_Builder::section_text( 'Open invoice online', 'open_invoice_label' ) );
		$this->assertSame( '#f4f4f4', ZRCPT_Receipt_Builder::section_text( '#f4f4f4', 'fullsize_gallery_bg' ) );
	}

	public function test_no_words_from_a_business_reach_the_page_as_markup(): void {
		$GLOBALS['zdz_test_options']['zrcpt_wording'] = array( 'thanks' => 'Thanks <script>alert(1)</script>' );
		$html = self::html( array( 'address' => '12 <img src=x onerror=alert(1)> Lane, Springfield', 'colour' => '"><b>x' ) );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( 'Material color: &quot;&gt;&lt;b&gt;x.', $html );
	}

	public function test_joining(): void {
		$this->assertSame( '', ZRCPT_Receipt_Builder::join( array( '', '' ) ) );
		$this->assertSame( 'a', ZRCPT_Receipt_Builder::join( array( 'a' ) ) );
		$this->assertSame( 'a and b', ZRCPT_Receipt_Builder::join( array( 'a', 'b' ) ) );
		$this->assertSame( 'a, b and c', ZRCPT_Receipt_Builder::join( array( 'a', 'b', 'c' ) ) );
	}

	/* ── what no receipt is made without ──────────────────────────────────── */

	/** @return array<string,array{0:array,1:string,2:string,3:string}> */
	public function refusals(): array {
		return array(
			'no date'                  => array( array( 'install_date' => ' ' ), 'zrcpt_no_date', 'install_date', 'Type the date' ),
			'no photo'                 => array( array( 'photo_urls' => array( '' ) ), 'zrcpt_no_photos', 'photos', 'No photos were found' ),
			'no address'               => array( array( 'address' => '' ), 'zrcpt_no_address', 'address', 'in the billing system' ),
			'a street with no name'    => array( array( 'address' => '--, Springfield' ), 'zrcpt_no_address', 'address_slug', 'in the billing system' ),
			'a picture, no address'    => array( array( 'address' => '', 'picture' => true ), 'zrcpt_no_address', 'address', 'try a clearer picture' ),
			'a picture, only a road'   => array( array( 'address' => 'Ranch Road, Springfield', 'picture' => true ), 'zrcpt_no_address', 'house_number', 'try a clearer picture' ),
		);
	}

	/** @dataProvider refusals */
	public function test_a_receipt_is_refused_plainly( array $over, string $code, string $why, string $says ): void {
		$e = ZRCPT_Receipt_Builder::build( self::job( $over ) );
		$this->assertInstanceOf( WP_Error::class, $e );
		$this->assertSame( $code, $e->get_error_code() );
		$this->assertStringContainsString( $says, ZRCPT_Receipt_Builder::refusal( $e ) );
		$this->assertSame( "ZRCPT 9.9 refused: path=generate kind=$code why=$why user=7", ZRCPT_Receipt_Builder::refusal_line( 'generate', $e, 7, '9.9' ) );
	}

	public function test_a_looked_up_road_without_a_number_is_still_a_receipt(): void {
		$this->assertIsArray( ZRCPT_Receipt_Builder::build( self::job( array( 'address' => 'Ranch Road, Springfield' ) ) ) );
	}

	public function test_a_fault_is_a_refusal_with_a_reference_never_a_fatal_error(): void {
		$e = ZRCPT_Receipt_Builder::build( self::job( array( 'lines' => array( new stdClass() ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $e );
		$this->assertSame( 'zrcpt_build_error', $e->get_error_code() );
		$this->assertMatchesRegularExpression( '/^error_line_\d+$/', $e->get_error_data()['why'] );
		$this->assertStringContainsString( 'zrcpt_build_error', ZRCPT_Receipt_Builder::refusal( $e ) );
	}

	public function test_the_log_line_carries_codes_only(): void {
		$e = new WP_Error( 'zrcpt_read_refused', 'Alex Example, 12 Example Lane', array( 'why' => "zdz_llm_guard\nAlex Example 555-0123" ) );
		$l = ZRCPT_Receipt_Builder::refusal_line( 'generate', $e, 7, '9.9' );
		$this->assertStringNotContainsString( 'Example Lane', $l );
		$this->assertStringNotContainsString( "\n", $l );
		$this->assertStringNotContainsString( '-', $l );
	}
}
