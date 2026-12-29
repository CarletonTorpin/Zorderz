<?php
/**
 * A short price question answered by code from the published Price Book (ZANA_Price_Route):
 *
 *   - what is read as one, with the item and the count, and what is left to the model: two products, a customer, a date,
 *     what the business itself pays, a word the book does not know, a number that is no count, a bare name;
 *   - the price is the one an estimate line gets (ZDZ_Price_Book::match_line), totals made from whole cents and checked a
 *     second way;
 *   - no size: the book's own standard size, said as such, or the range over its sizes;
 *   - a price that is not for one piece is shown as it is and never multiplied; how a price was made is never shown;
 *   - someone who may not see prices gets one sentence and no figure; the shared device only its ask bar, only when an
 *     administrator switched it on, and never while Estimates hides prices;
 *   - "and for 5?" is the same item with a new count;
 *   - a whole chat turn: the price comes back and no model, and no research run, is ever asked.
 *
 * Made-up data: made-up bookcases, shelves, rope and a delivery, round numbers.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
require_once __DIR__ . '/PriceBookTest.php';   // the Item Engine's in-memory tables
$zdz_apr_dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-';
foreach ( array( 'ledger-rules', 'ledger-store', 'ledger-access', 'ledger-periods', 'ledger-figures', 'billing-gaps', 'identity', 'lead-sources', 'ledger-answers', 'quick-answers', 'price-route', 'research-gate', 'research-settings', 'research-store', 'research' ) as $zdz_apr_f ) {
	require_once $zdz_apr_dir . $zdz_apr_f . '.php';
}

final class AssistantPriceRouteTest extends TestCase {

	const SAM    = 61;   // sales staff
	const SHARED = 62;   // the shared device

	/** Bookcases, plain or carved, with a usual size, a wide one priced as two, a refinishing service, and a better finish for one style. */
	private static function first_pack(): array {
		$v = function ( $sku, array $attr, $w, $h, $label ) {
			return array( 'sku' => $sku, 'family' => 'example_bookcases', 'kind' => 'refinish' === ( $attr['work'] ?? '' ) ? 'refinish' : 'unit', 'brand' => 'Example',
				'model' => $attr['style'] ?? 'refinish', 'label' => $label, 'line_item' => 'Example ' . ucfirst( $attr['style'] ?? 'refinish' ) . ' Bookcase',
				'dims' => array( 'max_width_in' => $w, 'max_height_in' => $h ), 'attributes' => $attr, 'uom' => 'each' );
		};
		return array(
			'catalog' => array( 'price_book' => array(
				'families' => array( array(
					'key' => 'example_bookcases', 'label' => 'Example bookcases', 'brand' => 'Example', 'aliases' => array( 'example bookcase' ),
					'match' => array(
						'names'         => array( 'example' ),
						'generic_names' => array( 'single bookcase' ),
						'other_brands'  => array( 'otherco' ),
						'skip'          => array( 'included at no charge' ),
						'flags'         => array( 'upcharge' => array( 'custom colour' ) ),
						'vetoes'        => array( array( 'field' => 'name', 'words' => array( 'repair', 'service' ), 'reason' => 'Not a bookcase: priced by hand.' ) ),
						'not_in_book'   => array( 'folding' ),
						'kinds'         => array( array( 'when' => array( 'work' => 'refinish' ), 'kind' => 'refinish' ), array( 'when' => array(), 'kind' => 'unit' ) ),
						'selectors'     => array(
							array( 'key' => 'work', 'options' => array( 'refinish' => array( 'refinish' ) ), 'default' => 'new' ),
							array( 'key' => 'style', 'options' => array( 'plain' => array( 'plain' ), 'carved' => array( 'carved' ) ), 'default' => 'plain', 'applies_when' => array( 'work' => 'new' ), 'choice' => true ),
							array( 'key' => 'finish', 'options' => array( 'premium' => array( 'premium' ) ), 'default' => 'standard', 'fallback' => array( 'premium' => 'standard' ) ),
						),
						'pair'          => array( 'words' => array( 'pair', 'dbl' ), 'doubled_when' => array( 'work' => 'new' ) ),
						'single'        => array( 'max_width' => 50, 'max_pair_width' => 100, 'applies_when' => array( 'work' => 'new' ) ),
						'size'          => array( 'default_width' => 40, 'default_height' => 60 ),
						'fit'           => array( 'order' => array( 'width', 'height' ) ),
						'notes'         => array(
							array( 'when' => array( 'named:style' => false, 'work' => 'new' ), 'text' => 'No style named: priced as plain.' ),
							array( 'when' => array( 'forced_pair' => true ), 'text' => 'One {w}" wide is priced as two of {unit_width}".' ),
							array( 'when' => array( 'choice' => true ), 'text' => 'Both styles named: two options.' ),
							array( 'when' => array( 'size_assumed' => true ), 'text' => 'No size given: priced as the usual size.' ),
						),
					),
				) ),
				'variants' => array(
					$v( 'BC-PL-40-60', array( 'work' => 'new', 'style' => 'plain', 'finish' => 'standard' ), 40, 60, 'Plain bookcase 40 x 60' ),
					$v( 'BC-PL-40-100', array( 'work' => 'new', 'style' => 'plain', 'finish' => 'standard' ), 40, 100, 'Plain bookcase 40 x 100' ),
					$v( 'BC-PL-50-100', array( 'work' => 'new', 'style' => 'plain', 'finish' => 'standard' ), 50, 100, 'Plain bookcase 50 x 100' ),
					$v( 'BC-CV-40-60', array( 'work' => 'new', 'style' => 'carved', 'finish' => 'standard' ), 40, 60, 'Carved bookcase 40 x 60' ),
					$v( 'BC-RF-40-60', array( 'work' => 'refinish', 'finish' => 'standard' ), 40, 60, 'Refinish 40 x 60' ),
				),
			) ),
			'pricing' => array( 'price_book' => array(
				'version' => 'sample-1',
				'prices'  => array(
					array( 'sku' => 'BC-PL-40-60', 'price' => 100, 'double_price' => 190 ),
					array( 'sku' => 'BC-PL-40-100', 'price' => 120, 'double_price' => 230 ),
					array( 'sku' => 'BC-PL-50-100', 'price' => 140 ),
					array( 'sku' => 'BC-CV-40-60', 'price' => 150, 'double_price' => 290 ),
					array( 'sku' => 'BC-RF-40-60', 'price' => 40 ),
				),
			) ),
		);
	}

	/** Shelves in two materials with no standard size, rope by the foot, a delivery with a minimum, a gift wrap added to a price. */
	private static function second_pack(): array {
		$shelf = function ( $sku, $material, $w ) {
			return array( 'sku' => $sku, 'family' => 'sample_shelves', 'kind' => 'unit', 'label' => ucfirst( $material ) . ' shelf ' . $w . ' x 10', 'line_item' => ucfirst( $material ) . ' Shelf',
				'dims' => array( 'max_width_in' => $w, 'max_height_in' => 10 ), 'attributes' => array( 'material' => $material ), 'uom' => 'each' );
		};
		$fam   = function ( $key, $label, array $names, array $match = array(), array $aliases = array() ) {
			return array( 'key' => $key, 'label' => $label, 'brand' => '', 'aliases' => $aliases, 'match' => array( 'names' => $names ) + $match );
		};
		return array(
			'catalog' => array( 'price_book' => array(
				'families' => array(
					$fam( 'sample_shelves', 'Sample shelves', array( 'shelf', 'shelves' ), array(
						'selectors' => array( array( 'key' => 'material', 'options' => array( 'oak' => array( 'oak', 'solid oak' ), 'pine' => array( 'pine' ) ), 'default' => 'pine' ) ),
					), array( 'wall shelf' ) ),
					$fam( 'sample_rope', 'Sample rope', array( 'rope' ) ),
					$fam( 'sample_delivery', 'Delivery', array( 'delivery' ) ),
					$fam( 'sample_wrap', 'Gift wrap', array( 'gift wrap' ) ),
					$fam( 'sample_felt', 'Felt pad', array( 'felt' ) ),
				),
				'variants' => array(
					$shelf( 'SH-P-20', 'pine', 20 ), $shelf( 'SH-P-40', 'pine', 40 ), $shelf( 'SH-P-60', 'pine', 60 ),
					$shelf( 'SH-O-20', 'oak', 20 ), $shelf( 'SH-O-40', 'oak', 40 ), $shelf( 'SH-O-60', 'oak', 60 ),
					array( 'sku' => 'RP-1', 'family' => 'sample_rope', 'kind' => 'unit', 'label' => 'Rope', 'line_item' => '', 'dims' => array( 'max_width_in' => 9999 ), 'uom' => 'ft' ),
					array( 'sku' => 'DL-1', 'family' => 'sample_delivery', 'kind' => 'service', 'label' => 'Delivery', 'line_item' => 'Delivery', 'dims' => array( 'max_width_in' => 9999 ), 'uom' => 'each' ),
					array( 'sku' => 'GW-1', 'family' => 'sample_wrap', 'kind' => 'unit', 'label' => 'Gift wrap', 'line_item' => 'Gift wrap', 'dims' => array( 'max_width_in' => 9999 ), 'uom' => 'each', 'warning' => 'Paper only.' ),
					array( 'sku' => 'FP-1', 'family' => 'sample_felt', 'kind' => 'unit', 'label' => 'Felt pad', 'line_item' => 'Felt pad', 'dims' => array( 'max_width_in' => 9999 ), 'uom' => 'each' ),
				),
			) ),
			'pricing' => array( 'price_book' => array(
				'version' => 'sample-2',
				'prices'  => array(
					array( 'sku' => 'SH-P-20', 'price' => 20.5, 'basis' => 'range 20-60 by cost, round 5' ), array( 'sku' => 'SH-P-40', 'price' => 30, 'basis' => 'range 20-60 by cost, round 5' ), array( 'sku' => 'SH-P-60', 'price' => 60 ),
					array( 'sku' => 'SH-O-20', 'price' => 80 ), array( 'sku' => 'SH-O-40', 'price' => 90 ),   // the 60 has no list price
					array( 'sku' => 'RP-1', 'price' => 4.25 ),
					array( 'sku' => 'DL-1', 'price' => 75, 'basis' => 'a minimum' ),
					array( 'sku' => 'GW-1', 'price' => 15, 'basis' => 'add-on' ),
					array( 'sku' => 'FP-1', 'price' => 9, 'basis' => '9 per square foot' ),
				),
			) ),
			'costs'   => array( 'price_book' => array( 'costs' => array( array( 'sku' => 'SH-P-20', 'cost' => 11.11 ) ) ) ),
		);
	}

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_users'], $GLOBALS['zdz_test_user_meta'] );
		$GLOBALS['wpdb']                  = new ZDZ_Test_Pv_Wpdb();
		$GLOBALS['zdz_test_options']      = array( 'zdz_item_engine_schema' => 1 );
		$GLOBALS['zdz_test_user_roles']   = array( self::SAM => array( 'zdz_sales' ), self::SHARED => array( 'zdz_general' ) );
		$GLOBALS['zdz_test_current_user'] = self::SAM;
		$this->flush();
		ZDZ_Price_Book::pack_apply( self::first_pack(), 'example-business' );
		ZDZ_Price_Book::pack_apply( self::second_pack(), 'example-business' );
		$this->flush();
		ZANA_Price_Route::$may = null;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
		$this->flush();
		ZANA_Price_Route::$may    = null;
		ZANA_LLM_Client::$decoder = null;
		ZDZ_Core_LLM::set_instance( null );
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
	}

	private function flush(): void {
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		ZDZ_Business_Profile::flush();
		ZDZ_Capabilities::flush();
		ZDZ_Privacy_View::flush();
	}

	/** [ item, count ] as read, or null. */
	private static function read( string $q ): ?array {
		$p = ZANA_Price_Route::detect( $q );
		return null === $p ? null : array( $p['name'], $p['count'] );
	}

	private function say( string $q ): ?string {
		return ZANA_Price_Route::route( self::SAM, $q );
	}

	/* ── what is read ─────────────────────────────────────────────────────── */

	public function test_price_questions_are_read_with_their_item_and_count(): void {
		foreach ( array(
			'Example plain bookcase price for 3'                                       => array( 'Example Plain Bookcase', 3 ),
			'How much is an example carved bookcase?'                                   => array( 'Example Carved Bookcase', 1 ),
			'what do we charge for 3 example bookcases'                                => array( 'Example Plain Bookcase', 3 ),
			'3 example carved bookcases'                                                => array( 'Example Carved Bookcase', 3 ),
			'example carved bookcase prices for three'                                  => array( 'Example Carved Bookcase', 3 ),
			'example bookcase price x3'                                                => array( 'Example Plain Bookcase', 3 ),
			'3x example bookcase price'                                                => array( 'Example Plain Bookcase', 3 ),
			'price of 2 example carved bookcases'                                       => array( 'Example Carved Bookcase', 2 ),
			'Price check, no customer: what do we charge for an example carved bookcase?' => array( 'Example Carved Bookcase', 1 ),
			'What’s the price of an example bookcase 40x60?'                          => array( 'Example Plain Bookcase', 1 ),
			'oak shelf price for a dozen'                                          => array( 'Oak Shelf', 12 ),
			'solid oak shelves for 4'                                              => array( 'Oak Shelf', 4 ),
			'shelf rate'                                                           => array( 'Pine Shelf', 1 ),
			'wall shelf cost'                                                      => array( 'Pine Shelf', 1 ),
			'quote for 2 pine shelves 20" x 10"'                                   => array( 'Pine Shelf', 2 ),
			'rope price'                                                           => array( 'Rope', 1 ),
			'gift wraps price for 2'                                               => array( 'Gift wrap', 2 ),
		) as $q => $want ) {
			$this->assertSame( $want, self::read( $q ), $q );
		}
	}

	public function test_anything_else_is_left_to_the_model(): void {
		foreach ( array(
			'how much did we sell in example bookcases', 'example bookcase prices in 2025', 'what is our price increase', 'example bookcase and shelf prices',
			'price of the Northtown job', 'invoice 1001 example bookcase price', 'example bookcase price for Riley Example', 'how many example bookcases did we do last month',
			'example bookcase', 'oak shelf', 'example bookcase price for 3 and shelf for 2', 'price of 3 example bookcases and 2 shelves', 'example bookcase prices last month',
			'email me the example bookcase price', 'example bookcase price 2 3', 'example bookcase price for 1000', 'example bookcase price for 0', 'example bookcase #1001 price',
			'example bookcase price $300', 'price of a 20 inch shelf', 'example bookcase 20 price', 'who sells example bookcases', 'example folding bookcase price',
			'example bookcase repair price', 'example bookcase service cost', 'otherco example bookcase price', 'our cost for an example bookcase', 'what does an example bookcase cost us',
			'wholesale cost of a shelf', '3 x 40x60 example bookcase price', 'example bookcase 40x60 or 50x100 price', 'example bookcase price .5', 'example bookcase price -3',
			'example bookcase 300x300 price', 'example plain or carved bookcase price', 'example bookcase in custom colour price', 'felt price', 'mirror price',
			'single bookcase price', 'price', 'how much', 'price for 3', 'example bookcase price a/b', '[price] example bookcase', "example bookcase price\n| a | b |", '',
		) as $q ) {
			$this->assertNull( self::read( $q ), $q );
		}
		$this->assertNull( self::read( str_repeat( 'example bookcase ', 13 ) . 'price' ), 'a long message' );
	}

	public function test_no_book_means_no_answer_and_no_words_for_the_ask_bar(): void {
		$this->assertContains( 'price', ZANA_Price_Route::quick_words( array() ) );
		$this->assertContains( 'sample shelve', ZANA_Price_Route::quick_words( array() ) );
		$this->assertContains( 'wall shelf', ZANA_Price_Route::quick_words( array( 'kept' ) ) );
		$GLOBALS['wpdb'] = new ZDZ_Test_Pv_Wpdb();
		$this->flush();
		$this->assertNull( ZANA_Price_Route::detect( 'example bookcase price for 3' ) );
		$this->assertSame( array( 'kept' ), ZANA_Price_Route::quick_words( array( 'kept' ) ), 'an empty install asks nothing more' );
	}

	public function test_a_business_may_add_its_own_words(): void {
		$this->assertNull( self::read( 'cuanto cuesta example bookcase' ) );
		$GLOBALS['zdz_test_filters']['zana_price_words'] = function ( $w ) {
			return array( 'ask' => array_merge( $w['ask'], array( 'cuesta' ) ), 'filler' => array_merge( $w['filler'], array( 'Cuanto', 7 ) ) );
		};
		$this->assertSame( array( 'Example Plain Bookcase', 1 ), self::read( 'cuanto cuesta example bookcase' ) );
		$GLOBALS['zdz_test_filters']['zana_price_words'] = function () { return null; };
		$this->assertSame( array( 'Example Plain Bookcase', 1 ), self::read( 'example bookcase price' ) );
	}

	/* ── sizes ────────────────────────────────────────────────────────────── */

	public function test_a_size_is_the_estimates_size_and_is_shown_as_asked(): void {
		$this->assertSame( "**Example Plain Bookcase (40 x 90):** $120\nNo style named: priced as plain.", $this->say( 'example bookcase 40x90 price' ) );
		$this->assertSame( '**Example Carved Bookcase (3\' x 5\'):** $150', $this->say( 'example carved bookcase 3\'x5\' price' ) );
		$this->assertSame( '**Oak Shelf (20.5 x 10) × 2:** $180 (2 × $90)', $this->say( 'oak shelf 20 1/2 x 10 price for 2' ), 'a fraction is read; the next size up covers it' );
		$this->assertSame( '**Pine Shelf (500mm x 250mm):** $20.50', $this->say( 'pine shelf 500mm by 250mm price' ) );
		$this->assertNull( $this->say( 'oak shelf 60x10 price' ), 'no list price at that size: not guessed' );
		$this->assertNull( $this->say( 'oak shelf 70x10 price' ), 'nothing in the book covers it' );
	}

	public function test_without_a_size_the_standard_one_is_said_or_the_range_is(): void {
		$this->assertSame( "**Example Plain Bookcase (up to 40 x 60):** $100\nNo size given: priced as the usual size.", $this->say( 'example plain bookcase price' ), 'the book has a standard size' );
		$this->assertSame( "**Example Carved Bookcase:** $150\nNo size given: priced as the usual size.", $this->say( 'example carved bookcase price' ), 'one size, one price: nothing to add' );
		$this->assertSame( '**Pine Shelf:** $20.50 to $60, by size', $this->say( 'pine shelf price' ), 'the book has none' );
		$this->assertSame( '**Pine Shelf × 3:** $61.50 to $180 (3 × $20.50 to $60, by size)', $this->say( 'pine shelves price for 3' ) );
		$this->assertSame( "**Oak Shelf:** $80 to $90, by size\nSome sizes have no list price: those are priced by hand.", $this->say( 'oak shelf price' ) );
	}

	/* ── the answer ───────────────────────────────────────────────────────── */

	public function test_the_price_is_the_one_an_estimate_line_gets(): void {
		foreach ( array( '40x60', '40x100', '50x100' ) as $size ) {
			foreach ( array( 1, 2, 3, 7, 25 ) as $n ) {
				$line = ZDZ_Price_Book::match_line( 'example_bookcases', array( 'description' => 'Example plain bookcase', 'sub_description' => '', 'dimensions' => $size, 'quantity' => $n ) );
				$p    = ZANA_Price_Route::detect( 'example plain bookcase ' . $size . ' price for ' . $n );
				$this->assertSame( (int) round( 100 * $line['price'] ), $p['unit'], $size );
				$total = number_format( $line['price'] * $n );   // a second way
				$this->assertStringContainsString( ':** $' . $total . ( 1 === $n ? '' : ' (' . $n . ' × $' . number_format( $line['price'] ) . ')' ), ZANA_Price_Route::render( $p ) );
			}
		}
		$this->assertSame( 'sample-2', ZANA_Price_Route::detect( 'example bookcase price' )['version'], 'the book\'s version travels with the reading' );
	}

	public function test_a_pair_is_the_books_own_pair_price(): void {
		$this->assertSame( "**Example Plain Bookcase, a pair (80 x 60):** $190\nNo style named: priced as plain.", $this->say( 'pair example bookcase 80x60 price' ) );
		$this->assertSame( "**Example Plain Bookcase, a pair (60 x 60) × 2:** $380 (2 × $190)\nOne 60\" wide is priced as two of 30\".", $this->say( 'example plain bookcase 60x60 price for 2' ), 'wider than one: the book\'s own rule and note' );
		$this->assertNull( $this->say( 'pair example refinish 80x60 price' ), 'a pair the book prices as two: whose price is meant is not certain' );
	}

	public function test_a_price_that_is_not_for_one_is_never_multiplied(): void {
		$this->assertSame( '**Rope:** $4.25 per ft', $this->say( 'rope price for 10' ) );
		$this->assertSame( '**Delivery:** $75 minimum', $this->say( 'delivery price for 2' ) );
		$this->assertSame( "**Gift wrap:** +$15 (added to the item's price)\nPaper only.", $this->say( 'gift wrap price for 3' ) );
		$this->assertNull( $this->say( 'felt pad price for 3' ), 'its basis names a unit its row does not: not settled here' );
		foreach ( array( 'pine shelf 20x10 price', 'delivery price', 'gift wrap price' ) as $q ) {
			$t = (string) $this->say( $q );
			$this->assertStringNotContainsString( 'by cost', $t, 'how a price was made is never shown' );
			$this->assertStringNotContainsString( '11.11', $t );
			$this->assertStringNotContainsString( 'sample-2', $t );
		}
	}

	public function test_the_money_is_the_businesss(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency_sign' => '€', 'number_format' => '1.234,56' ) );
		ZDZ_Business_Profile::flush();
		$t = (string) $this->say( 'example plain bookcase 40x60 price for 25' );
		$this->assertSame( '**Example Plain Bookcase (40 x 60) × 25:** €2.500 (25 × €100)', $t );
		$this->assertTrue( ZANA_Price_Route::is_answer( $t ) );
		$this->assertSame( '**Pine Shelf (20 x 10):** €20,50', $this->say( 'pine shelf 20x10 price' ) );
	}

	/* ── who ──────────────────────────────────────────────────────────────── */

	public function test_someone_who_may_not_see_prices_gets_one_sentence_and_no_figure(): void {
		$GLOBALS['zdz_test_options']['zest_blind_pricing'] = 1;   // staff see no prices while it is on (no estimate app here)
		foreach ( array( 'example bookcase price for 3', 'pine shelf price', 'delivery price' ) as $q ) {
			$t = (string) $this->say( $q );
			$this->assertSame( ZANA_Price_Route::not_allowed(), $t, $q );
			$this->assertDoesNotMatchRegularExpression( '/\d/', $t );
		}
		$this->assertFalse( ZANA_Price_Route::is_answer( ZANA_Price_Route::not_allowed() ) );
		$GLOBALS['zdz_test_user_roles'][ self::SAM ] = array( 'administrator' );
		$this->assertStringContainsString( '$100', (string) $this->say( 'example plain bookcase price' ) );
	}

	public function test_the_ask_bar_and_the_shared_device(): void {
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities']  = array( 'ZANA_Quick_Answers', 'register' );
		$GLOBALS['zdz_test_filters']['zdz_capability_annotations'] = array( 'ZANA_Quick_Answers', 'annotate' );
		ZDZ_Capabilities::flush();
		$ask = function ( string $q ) { return ZDZ_Capabilities::invoke( 'ask.quick', array( 'question' => $q ) ); };
		$r   = ZANA_Quick_Answers::answer( 'example plain bookcase 40x60 price for 3', self::SAM );
		$this->assertSame( array( true, 'price', '**Example Plain Bookcase (40 x 60) × 3:** $300 (3 × $100)' ), array( $r['answered'], $r['kind'], $r['markdown'] ) );
		$this->assertSame( '<p><strong>Example Plain Bookcase (40 x 60) × 3:</strong> $300 (3 × $100)</p>', $r['html'] );

		$GLOBALS['zdz_test_current_user'] = self::SHARED;
		$this->assertSame( 'kiosk', $ask( 'example bookcase price' )['reason'], 'off until an administrator switches it on' );
		$GLOBALS['zdz_test_options'][ ZANA_Price_Route::SHARED_OPT ] = '1';
		ZDZ_Capabilities::flush();
		$r = $ask( 'example plain bookcase 40x60 price' );
		$this->assertSame( '**Example Plain Bookcase (40 x 60):** $100', $r['markdown'] ?? '' );
		foreach ( array( 'how many jobs last month', 'who owes us money', 'sales this year', 'example bookcase' ) as $q ) {
			$this->assertFalse( $ask( $q )['answered'], 'nothing else on the shared device: ' . $q );
		}
		$GLOBALS['zdz_test_options']['zest_blind_pricing'] = 1;
		ZDZ_Capabilities::flush();
		$this->assertArrayNotHasKey( 'markdown', $ask( 'example bookcase price' ), 'never while the estimate app hides prices' );

		$GLOBALS['zdz_test_current_user'] = self::SAM;
		$this->assertFalse( ZANA_Quick_Answers::answer( 'example bookcase price', self::SAM )['answered'], 'not shown prices: the ask bar offers the chat, which says so' );
	}

	public function test_the_shared_devices_chat(): void {
		$said = array( array( 'role' => 'user', 'content' => 'example plain bookcase 40x60 price' ), array( 'role' => 'assistant', 'content' => (string) ZANA_Price_Route::for_shared_chat( 'example plain bookcase 40x60 price' ) ) );
		$this->assertSame( '**Example Plain Bookcase (40 x 60):** $100', $said[1]['content'] );
		$this->assertStringContainsString( '$300', (string) ZANA_Price_Route::for_shared_chat( 'and for 3?', $said ) );
		$this->assertNull( ZANA_Price_Route::for_shared_chat( 'how many jobs last month', $said ) );
		$GLOBALS['zdz_test_options']['zest_blind_pricing'] = 1;
		$this->assertSame( ZANA_Price_Route::not_allowed(), ZANA_Price_Route::for_shared_chat( 'example plain bookcase 40x60 price' ), 'never while the estimate app hides prices' );
	}

	/* ── "and for 5?" ─────────────────────────────────────────────────────── */

	public function test_a_follow_up_is_the_same_item_with_a_new_count(): void {
		$h = array(
			array( 'role' => 'user', 'content' => 'example plain bookcase 40x60 price for 3' ),
			array( 'role' => 'assistant', 'content' => '**Example Plain Bookcase (40 x 60) × 3:** $300 (3 × $100)' ),
		);
		foreach ( array( 'and for 5?', 'what about five', '5', 'ok 5 of them', 'and what about for 5 then' ) as $q ) {
			$this->assertSame( '**Example Plain Bookcase (40 x 60) × 5:** $500 (5 × $100)', ZANA_Price_Route::route( self::SAM, $q, $h ), $q );
		}
		$h2 = array_merge( $h, array( array( 'role' => 'user', 'content' => 'and for 5?' ), array( 'role' => 'assistant', 'content' => '**Example Plain Bookcase (40 x 60) × 5:** $500 (5 × $100)' ) ) );
		$this->assertStringContainsString( '$1,000 (10 × $100)', (string) ZANA_Price_Route::route( self::SAM, 'and 10?', $h2 ), 'a follow-up of a follow-up' );
		foreach ( array( 'and for 5000?', 'and for 0?', 'thanks', 'and for Riley?', '2025' ) as $q ) {
			$this->assertNull( ZANA_Price_Route::route( self::SAM, $q, $h ), $q );
		}
		$h[1]['content'] = 'Example bookcases are popular.';
		$this->assertNull( ZANA_Price_Route::route( self::SAM, 'and for 5?', $h ), 'only right after a price answer' );
		$this->assertNull( ZANA_Price_Route::route( self::SAM, 'and for 5?', array() ) );
	}

	/* ── the words the book gives ─────────────────────────────────────────── */

	public function test_the_books_own_words_never_read_as_marks(): void {
		$p = ZANA_Price_Route::detect( 'example bookcase price' );
		$t = ZANA_Price_Route::render( array( 'name' => 'A *b* [x](y) <i>c</i>', 'notes' => array( "two\nlines #1" ) ) + $p );
		$this->assertStringContainsString( '**A \\*b\\* \\[x\\](y) c', $t );
		$this->assertStringContainsString( "\ntwo lines \\#1", $t );
	}

	public function test_the_familys_vocabulary_holds_what_it_reads_and_not_what_stops_a_price(): void {
		$re = ZDZ_Price_Book::vocabulary( 'example_bookcases' );
		foreach ( array( 'example', 'example bookcase', 'bookcases', 'carved', 'refinish', 'dbl', 'single bookcase' ) as $w ) {
			$this->assertSame( 1, preg_match( $re, $w ), $w );
		}
		foreach ( array( 'otherco', 'repair', 'folding', 'custom colour', 'included', 'mirror' ) as $w ) {
			$this->assertSame( 0, preg_match( $re, $w ), $w );
		}
		$this->assertSame( '', ZDZ_Price_Book::vocabulary( 'no_such_family' ) );
	}

	/* ── a whole turn ─────────────────────────────────────────────────────── */

	public function test_a_price_question_never_reaches_a_model_or_a_research_run(): void {
		ZDZ_Price_Book::published();   // read once, kept for the request
		$GLOBALS['wpdb'] = new Zdz_Test_Wpdb();
		$r               = new Zdz_Test_Router();
		$r->test_coder   = new Zdz_Test_Coder();
		$r->fake         = new ZDZ_LLM_Fake( array( ZDZ_LLM_Fake::answer( 'a model answered' ) ), array(), function () {} );
		ZDZ_Core_LLM::set_instance( $r );
		$out = ZANA_Chat::send( self::SAM, 0, 'Example plain bookcase 40x60 price for 3' );
		$this->assertTrue( $out['ok'] );
		$this->assertSame( array( '**Example Plain Bookcase (40 x 60) × 3:** $300 (3 × $100)', 'price' ), array( $out['answer'], $out['route'] ) );
		$this->assertStringNotContainsString( 'ZANA_RESEARCH', $out['answer'], 'no "Go deeper" under it' );
		$this->assertSame( array(), $r->fake->requests, 'no model was asked' );
		$this->assertTrue( $out['instant'], 'the page says it was worked out from the records' );
		$was                   = ZANA_Price_Route::$may;
		ZANA_Price_Route::$may = function () { return false; };
		$no                    = ZANA_Chat::send( self::SAM, 0, 'Example plain bookcase 40x60 price for 3' );
		ZANA_Price_Route::$may = $was;
		$this->assertSame( 'price', $no['route'] );
		$this->assertArrayNotHasKey( 'instant', $no, 'someone who is not shown prices was given none' );
		// the order the turn asks in: the price book before mail, pages and every other route
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-routes.php' );
		$at  = strpos( $src, 'ZANA_Price_Route::route( $uid, $message, $history )' );
		foreach ( array( 'ZANA_Mail_Reply_Route::route(', 'ZANA_Page_Nav::route(', 'ZANA_Mail_Route::plan(' ) as $later ) {
			$this->assertLessThan( strpos( $src, $later ), $at, $later );
		}
	}
}
