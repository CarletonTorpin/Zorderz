<?php
/**
 * Estimates: sizes kept apart from the words (ZEST_Sizes), and the way of an estimate through the app with them: the
 * reading, the prices, the customer's paper, the lead for the shop, and a change. And the same way for a business that set
 * nothing, which gets every line, total, and word as they were read.
 *
 * Every price is worked out by hand in the test's own words. Made-up data.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
}

/**
 * In processes of their own: the classes loaded here are ones other tests look for.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class EstimateSizesTest extends TestCase {

	/** What the Ai is asked, in order. */
	private $asked;

	protected function setUp(): void {
		$inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/';
		require_once $inc . 'interface-zest-ai-provider.php';
		foreach ( array( 'catalog', 'engine', 'dashboard', 'doc-renderer', 'crm-lead', 'estimate-lead' ) as $f ) {
			require_once $inc . 'class-zest-' . $f . '.php';
		}
		foreach ( array( 'business-profile', 'doc-conventions', 'doc-preservation', 'rule-governance', 'price-book', 'price-book-packages' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'] = array( 'zest_sizes_on_paper' => 'team_only', 'zest_size_names' => array( '60x40 cotton', '2 1/2 inch base' ) );
		$GLOBALS['zdz_test_filters'] = array();
		ZEST_Sizes::flush();
		ZDZ_Doc_Conventions::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private static function line( string $name, string $sub = '', $qty = 1, $price = 0, array $more = array() ): array {
		return array( 'description' => $name, 'sub_description' => $sub, 'quantity' => $qty, 'unit_price' => $price ) + $more;
	}

	/** An engine whose Ai answers these, one after the other (an array: as JSON). */
	private function engine( ...$answers ): ZEST_Estimate_Engine {
		$this->asked = new ArrayObject();
		$ai          = new class( $answers, $this->asked ) implements ZEST_AI_Provider {
			private $say;
			private $asked;
			public function __construct( array $say, ArrayObject $asked ) { $this->say = $say; $this->asked = $asked; }
			public function is_configured(): bool { return true; }
			public function complete( array $messages, array $opts = array() ): array {
				$this->asked[] = implode( "\n\n", array_column( $messages, 'content' ) );
				$a             = array_shift( $this->say );
				return array( 'ok' => null !== $a, 'text' => is_array( $a ) ? (string) json_encode( $a ) : (string) $a, 'error' => null === $a ? 'nothing more to say' : '' );
			}
			public function parse_json( string $text ): ?array { $d = json_decode( $text, true ); return is_array( $d ) ? $d : null; }
		};
		return new ZEST_Estimate_Engine( $ai );
	}

	/** The lines as the billing system gets them: "name | text | quantity | price". */
	private static function sent( array $items ): array {
		$m = new ReflectionMethod( 'ZEST_FreshBooks', 'desk_lines' );
		$m->setAccessible( true );
		return array_map( 'implode', array_fill( 0, count( $items ), ' | ' ), $m->invoke( null, ZEST_Sizes::paper( $items ) ) );
	}

	/** What the shop reads on the lead: the numbered rows and what stands under them. */
	private static function lead( array $items ): array {
		$m = new ReflectionMethod( 'ZEST_Estimate_Lead', 'item' );
		$m->setAccessible( true );
		$note = ZEST_Crm_Lead::note_text( array( 'items' => array_map( static function ( $l ) use ( $m ) { return $m->invoke( null, $l ); }, $items ) ) );
		return array_slice( explode( "\n", $note ), array_search( '-- LINE ITEMS (with measurements) --', explode( "\n", $note ), true ) + 1 );
	}

	/* ------------------------------------------------------------------ words */

	public function test_sizes_come_out_of_the_words(): void {
		$cases = array(
			'white, 36" x 48" (kitchen)'  => array( '36" x 48"', 'white, (kitchen)' ),
			'33 1/2 x 22 1/2'             => array( '33 1/2 x 22 1/2', '' ),
			"2' 6\" by 80\", oak"         => array( "2' 6\" by 80\"", 'oak' ),
			'600mm x 1200mm oak'          => array( '600mm x 1200mm', 'oak' ),
			'1.2 m x 2 m'                 => array( '1.2 m x 2 m', '' ),
			'10 W x 20 H, black'          => array( '10 W x 20 H', 'black' ),
			'36 x 48 in, black'           => array( '36 x 48 in', 'black' ),
			'Size: 24x36, white'          => array( '24x36', 'white' ),
			'white at 24 x 36, black'     => array( '24 x 36', 'white, black' ),
			'(4x22) cut to fit'           => array( '4x22', 'cut to fit' ),
			'Tray [24" x 36"]'            => array( '24" x 36"', 'Tray' ),
			'kitchen 24 x 36 - white'     => array( '24 x 36', 'kitchen - white' ),
			'one is 48 inches, one 24x36' => array( '48 inches, 24x36', 'one is, one' ),
		);
		foreach ( $cases as $text => $want ) {
			$this->assertSame( $want, array( implode( ', ', ZEST_Sizes::in_words( $text ) ), ZEST_Sizes::without( $text ) ), $text );
		}
	}

	public function test_what_is_no_size_stays_letter_for_letter(): void {
		foreach ( array( 'Silver base, 60x40 cotton - left side of the desk', 'Silver base, 60 X 40 Cotton', 'Brass 2 1/2 inch base , left', '$45 x 2', '#10 x 2 screws', 'call 555-0199', '12/3/2027', '3 in 1 tool', '90% opacity', 'M12x30 bolt', "the 1990's look", 'Model 7', '120 sq ft', '15 min', '2 of them', '  two  spaces ' ) as $t ) {
			$this->assertSame( $t, ZEST_Sizes::without( $t ), $t );
			$this->assertSame( array(), ZEST_Sizes::in_words( $t ), $t );
		}
	}

	public function test_a_size_in_a_name_of_the_catalog_is_part_of_the_name(): void {
		$GLOBALS['zdz_test_options']['zest_size_names'] = array();
		$GLOBALS['zdz_test_filters']['zdz_item_kinds']  = static function () { return array( 'lumber', 'tray' ); };
		$GLOBALS['zdz_test_filters']['zdz_item_get']    = static function ( $none, $id ) {
			return 'lumber' === $id ? array( 'id' => 'lumber', 'display_name' => '2x4 lumber', 'aliases' => array( array( 'value' => '2x4 stud' ) ) ) : array( 'id' => 'tray', 'display_name' => 'Tray', 'aliases' => array( '4x22' ) );
		};
		ZEST_Sizes::flush();
		$this->assertSame( '2 x 4 lumber, treated', ZEST_Sizes::without( '2 x 4 lumber, 8 ft long, treated' ) );
		$this->assertSame( 'a 2x4 stud', ZEST_Sizes::without( 'a 2x4 stud' ) );
		$this->assertSame( 'Tray', ZEST_Sizes::without( 'Tray 4x22' ), 'a bare size that people say for an item is a size all the same' );
	}

	public function test_a_size_moves_to_its_own_field_and_none_is_lost(): void {
		$got = ZEST_Sizes::settle( array(
			self::line( 'Widget 24x36', 'white, with a 4 ft cord' ),
			self::line( 'Widget', 'white, 24" x 36"', 1, 0, array( 'dimensions' => '24 x 36' ) ),
			self::line( 'Widget', 'white', 1, 0, array( 'dimensions' => array( 24, 36 ) ) ),
			self::line( '24x36' ),
			self::line( 'Location', 'Springfield, 1200 ft from the road' ),
			self::line( 'Discount on 24x36', '', 1, -20 ),
		) );
		$this->assertSame( array( 'Widget', 'white, with a cord', '24x36, 4 ft' ), array( $got[0]['description'], $got[0]['sub_description'], $got[0]['dimensions'] ) );
		$this->assertSame( array( 'white', '24 x 36' ), array( $got[1]['sub_description'], $got[1]['dimensions'] ), 'said twice, kept once' );
		$this->assertSame( '24 x 36', $got[2]['dimensions'] );
		$this->assertSame( array( '24x36', '24x36' ), array( $got[3]['description'], $got[3]['dimensions'] ), 'a line is never left without a name' );
		$this->assertArrayNotHasKey( 'dimensions', $got[4] );
		$this->assertArrayNotHasKey( 'dimensions', $got[5] );
		$this->assertSame( $got, ZEST_Sizes::settle( $got ), 'once more changes nothing' );
	}

	public function test_two_lines_of_one_name_are_told_apart(): void {
		$items = array( self::line( 'Widget 24x36', 'white', 2, 80 ), self::line( 'Gadget', '', 1, 10 ), self::line( 'widget', '', 1, 90, array( 'dimensions' => '30x36' ) ), self::line( 'Location', '' ), self::line( 'Location', '' ) );
		$this->assertSame( array( 'Widget | white (Set 1) | 2 | 80.00', 'Gadget |  | 1 | 10.00', 'widget | (Set 2) | 1 | 90.00', 'Location |  | 1 | 0.00', 'Location |  | 1 | 0.00' ), self::sent( $items ) );
		$again = ZEST_Sizes::read_back( array( array( 'name' => 'Widget', 'description' => 'white (Set 1)' ), array( 'name' => 'Widget', 'description' => '(Set 12)' ) ) );
		$this->assertSame( array( 'white', '' ), array_column( $again, 'description' ), 'read back from the billing system, it is not numbered twice' );
		$tail = 'white - ' . ZEST_Price_Book_Lines::tail( 1, 'left' );
		$this->assertSame( $tail, ZEST_Sizes::paper( array( self::line( 'Widget', $tail ), self::line( 'Widget', 'white - ' . ZEST_Price_Book_Lines::tail( 2, 'right' ) ) ) )[0]['sub_description'], 'two options are told apart by their own words' );
	}

	public function test_a_set_number_is_put_on_once_however_often_an_estimate_is_saved(): void {
		foreach ( array( 'team', 'paper' ) as $notes ) {   // a line's note is not printed, and is
			$GLOBALS['zdz_test_options'][ ZEST_Sizes::NOTES_OPT ] = $notes;
			$items = array( self::line( 'Widget', 'white', 1, 80, array( 'notes' => 'left of the desk' ) ), self::line( 'Widget', '', 1, 90, array( 'notes' => 'for the hall' ) ) );
			$first = null;
			for ( $save = 0; $save < 4; $save++ ) {
				$there = array_map( static function ( $l ) { return array( 'name' => $l['description'], 'description' => ZEST_Sizes::customer_text( $l ), 'quantity' => 1, 'unit_price' => $l['unit_price'] ); }, ZEST_Sizes::paper( $items ) );
				$first = $first ?? $there;
				$this->assertSame( $first, $there, "save {$save}, notes {$notes}" );
				foreach ( ZEST_Sizes::read_back( $there, $items ) as $k => $l ) {
					$items[ $k ]['sub_description'] = 'paper' === $notes ? $items[ $k ]['sub_description'] : $l['description'];
					$this->assertStringNotContainsString( '(Set', $l['description'] );
				}
			}
		}
		foreach ( array( 'white (Set 1)' => 'white', 'white (Set 1) (Set 1) (Set 2)' => 'white', '(Set 2) - left of the desk' => 'left of the desk', 'white (Set 1) - left of the desk' => 'white - left of the desk', 'in a (Set 2) of its own' => 'in a (Set 2) of its own', '' => '' ) as $text => $want ) {
			$this->assertSame( $want, ZEST_Sizes::without_set( $text ), $text );
		}
	}

	public function test_a_set_that_somebody_typed_on_the_only_line_of_a_name_stays(): void {
		$items = array( self::line( 'Widget', 'white (Set 2)', 1, 80 ), self::line( 'Gadget', '', 1, 10 ) );
		$this->assertSame( 'white (Set 2)', ZEST_Sizes::paper( $items )[0]['sub_description'] );
		$there = array( array( 'name' => 'Widget', 'description' => 'white (Set 2)' ), array( 'name' => 'Gadget', 'description' => '' ) );
		$this->assertSame( $there, ZEST_Sizes::read_back( $there, $items ) );
		$two = array( self::line( 'Widget', 'white', 1, 80 ), self::line( 'Widget', 'blue', 1, 80 ) );
		$this->assertSame( 'white', ZEST_Sizes::read_back( $there, $two )[0]['description'], 'where this app has two of the name, the other one just went: the number is its own' );
	}

	/* ------------------------------------------------------------------ from the notes to the paper and the shop */

	private static function read_lines(): array {
		return array( 'customer' => array( 'name' => 'Alex Example', 'email' => 'alex@example.com' ), 'line_items' => array(
			self::line( 'Widget', 'white, 60x40 cotton', 2, 80, array( 'dimensions' => '24 x 36', 'confidence' => 95, 'notes' => 'match existing color, 24x36' ) ),
			self::line( 'Widget 30x40', 'white, 60x40 cotton', 1, 95, array( 'confidence' => 95 ) ),
		) );
	}

	public function test_the_way_of_a_size_from_the_notes_to_the_shop_and_never_to_the_paper(): void {
		$r     = $this->engine( self::read_lines() )->parse( 'two widgets 24 x 36, one 30x40' );
		$items = $r['estimate']['line_items'];
		$this->assertStringContainsString( '"dimensions":""', $this->asked[0] );
		$this->assertStringContainsString( '60x40 cotton', $this->asked[0], 'the Ai knows the names' );
		// 2 x 80 + 95 = 255, as before
		$this->assertSame( array( 'Widget | white, 60x40 cotton (Set 1) | 2 | 80.00', 'Widget | white, 60x40 cotton (Set 2) | 1 | 95.00' ), self::sent( $items ) );
		$this->assertSame( array(
			"1. Widget - white, 60x40 cotton [24 x 36] \u{00D7} 2", '   Price: $80.00 each', '   Note: match existing color',
			"2. Widget - white, 60x40 cotton [30x40] \u{00D7} 1", '   Price: $95.00 each',
		), self::lead( $items ), 'the shop has every size' );
		$own = ZEST_Doc_Renderer::from_estimate_row( array( 'id' => 1, 'items_json' => json_encode( $items ), 'created_at' => '2027-01-02 03:04:05' ) )['items'];
		$this->assertSame( array( 'white, 60x40 cotton (Set 1)', 'white, 60x40 cotton (Set 2)' ), array_column( $own, 'sub_description' ), 'the app\'s own printed estimate too' );
		$this->assertSame( array( array(), array() ), array( array_column( $own, 'dimensions' ), preg_grep( '/24 x 36|30x40/', array_map( 'json_encode', $own ) ) ) );
		$brought = ZEST_Doc_Renderer::from_estimate_row( array( 'id' => 1, 'doc_number' => '1001', 'items_json' => json_encode( array( self::line( 'Widget 24x36' ) ) ), 'created_at' => '2027-01-02 03:04:05' ) )['items'];
		$this->assertSame( 'Widget 24x36', $brought[0]['description'], 'a finished paper that was brought in reads as it did' );
	}

	public function test_a_change_keeps_the_sizes_it_does_not_name(): void {
		$row_items = array( self::line( 'Widget', 'white', 2, 80, array( 'dimensions' => '24 x 36' ) ), self::line( 'Gadget', '', 1, 10, array( 'dimensions' => '5 x 5', 'side' => array( 'text' => 'Handle: left' ) ) ) );
		$there     = array( array( 'name' => 'Widget', 'description' => 'white', 'qty' => '2', 'unit_cost' => array( 'amount' => '80.00' ) ), array( 'name' => 'Gadget', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '10.00' ) ) );
		$prior     = ZEST_Sizes::keep( Zdz_Doc_Preservation::normalize_provider_items( ZEST_Sizes::read_back( $there ) ), $row_items, array( 'dimensions' ) );
		$this->assertSame( array( '24 x 36', '5 x 5' ), array_column( $prior, 'dimensions' ) );
		// the Ai changes a count and leaves a size in the words of a new line
		$r = $this->engine( array( 'line_items' => array( self::line( 'Widget', 'white', 3, 80 ), self::line( 'Gadget', '', 1, 10 ), self::line( 'Widget', 'black, 10x12', 1, 40 ) ) ) )->apply_modification( $prior, 'three widgets, and a black one 10x12' );
		$this->assertStringContainsString( '"dimensions":"24 x 36"', $this->asked[0], 'the Ai sees what was measured' );
		$items = ZEST_Sizes::keep( $r['line_items'], $row_items );
		$this->assertSame( array( '24 x 36', '5 x 5', '10x12' ), array_map( static function ( $l ) { return $l['dimensions'] ?? ''; }, $items ) );
		$two = array( self::line( 'Widget', 'white', 1, 0, array( 'dimensions' => '24 x 36' ) ), self::line( 'Widget', 'white', 1, 0, array( 'dimensions' => '30 x 40' ) ) );
		$this->assertArrayNotHasKey( 'dimensions', ZEST_Sizes::keep( array( self::line( 'Widget', 'white' ) ), $two )[0], 'one of two went, and nobody can tell which: no size rather than a wrong one' );
		$this->assertSame( 'Handle: left', $items[1]['side']['text'] );
		// 3 x 80 + 10 + 40 = 290
		$this->assertSame( array( 'Widget | white (Set 1) | 3 | 80.00', 'Gadget |  | 1 | 10.00', 'Widget | black (Set 2) | 1 | 40.00' ), self::sent( $items ) );
	}

	public function test_photographed_sizes_go_to_the_field_the_team_reads(): void {
		$prior = array( self::line( 'Widget', 'white', 2, 80 ) );
		$r     = $this->engine( 'kitchen 24 x 36', array( 'line_items' => array( self::line( 'Widget', 'white', 2, 80, array( 'dimensions' => '24 x 36' ) ) ) ) )->apply_modification( $prior, 'add the measurements', array(), array( 'https://example.com/note.jpg' ) );
		$this->assertStringContainsString( 'into the matching line\'s "dimensions" WITHOUT', $this->asked[1] );
		$this->assertSame( array( '24 x 36', 'white', 80 ), array( $r['line_items'][0]['dimensions'], $r['line_items'][0]['sub_description'], $r['line_items'][0]['unit_price'] ) );
	}

	public function test_a_price_by_area_uses_the_size_only_where_sizes_are_kept_apart(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-item-engine.php';
		// 24 x 36 inches: 864 square inches, 6 square feet; 0.5574 square metres
		$this->assertEqualsWithDelta( 6.0, ZDZ_Item_Engine::area_in( 24, 36, 'sq_ft' ), 1e-9 );
		$this->assertEqualsWithDelta( 0.5574, ZDZ_Item_Engine::area_in( 24, 36, 'm2' ), 1e-4 );
		$this->assertNull( ZDZ_Item_Engine::area_in( 24, 36, 'panel' ) );
		$scheme = array( 'id' => 'glass', 'method' => 'per_area', 'expression' => '', 'params' => array( 'rate' => 12, 'area_basis' => 'sq_ft', 'min_charge' => 50 ) );
		$this->assertSame( 72.0, ZDZ_Item_Engine::resolve_price( $scheme, array( 'qty' => 1, 'area' => 6.0 ) )['amount'], '6 square feet at 12' );
		$this->assertSame( 50.0, ZDZ_Item_Engine::resolve_price( $scheme, array( 'qty' => 1 ) )['amount'], 'without a size the least it charges, as it was' );
	}

	/* ------------------------------------------------------------------ warnings */

	public function test_a_size_outside_what_an_item_is_made_in_is_said(): void {
		$GLOBALS['zdz_test_filters']['zdz_item_classify'] = static function ( $n, $t ) { return false !== stripos( $t, 'table' ) ? 'table' : null; };
		$GLOBALS['zdz_test_filters']['zdz_item_get']      = static function ( $n, $id ) { return array( 'id' => $id, 'display_name' => 'Table', 'attributes' => array( 'min_w' => 20, 'max_w' => 48, 'max_h' => 96 ) ); };
		$this->assertSame( array(), ZEST_Sizes::outside( array( self::line( 'Table', '', 1, 0, array( 'dimensions' => '48 x 96' ) ), self::line( 'Table', 'white' ), self::line( 'Rug', '300 x 300' ) ) ) );
		$this->assertSame( array(
			'Hall table: 60" x 80" is outside the sizes Table is made in (20" to 48" wide, up to 96" high).',
			'Table: 80" x 36" is outside the sizes Table is made in (20" to 48" wide, up to 96" high). Turned round it fits: check which is the width.',
		), ZEST_Sizes::outside( array( self::line( 'Hall table', '60 x 80' ), self::line( 'Table', '', 1, 0, array( 'dimensions' => '80 x 36' ) ) ) ) );
	}

	public function test_photos_of_two_customers_say_whose_was_not_read(): void {
		$two = self::read_lines() + array( 'other_customers' => array( array( 'name' => 'Jordan Sample', 'summary' => 'two gates' ), 'Sam' ) );
		$r   = $this->engine( 'notes', $two )->parse_vision( array( 'https://example.com/a.jpg' ) );
		$this->assertStringContainsString( 'other_customers', $this->asked[1] );
		$this->assertCount( 1, preg_grep( '/more than one customer.*Jordan Sample, two gates; Sam\./', $r['warnings'] ) );
		$this->engine( self::read_lines() )->parse( 'typed' );
		$this->assertStringNotContainsString( 'other_customers', $this->asked[0], 'asked only of photos' );
	}

	public function test_words_that_contradict_each_other_are_said_in_a_sentence(): void {
		$GLOBALS['zdz_test_filters']['zdz_item_detect_conflicts'] = static function () {
			return array( 'conflicts' => array( array( 'trait_a' => 'folding', 'trait_b' => 'fixed', 'span' => 2, 'reason' => 'A folding table has no fixed top.' ), array( 'trait_a' => 'folding', 'trait_b' => 'fixed', 'span' => 2, 'reason' => 'A folding table has no fixed top.' ) ), 'needs_review' => true );
		};
		$want = 'Check what is meant: "folding" and "fixed" do not go together on one item. A folding table has no fixed top.';
		$r    = $this->engine( self::read_lines() )->parse( 'a folding fixed table' );
		$this->assertTrue( $r['needs_review'] );
		$this->assertSame( array( $want ), array_values( preg_grep( '/Check what/', $r['warnings'] ) ) );
		$this->assertNotContains( 'product_conflict', $r['warnings'] );
		$this->assertContains( $want, $this->engine( array( 'line_items' => array( self::line( 'Table' ) ) ) )->apply_modification( array( self::line( 'Table' ) ), 'make it folding' )['warnings'] );

		$refs = function (): array {
			$made    = $this->engine( array( 'reference' => 'PO 7', 'customer' => array( 'zip' => '10001' ) ) + self::read_lines() )->parse( 'a folding fixed table' );
			$changed = $this->engine( array( 'line_items' => array( self::line( 'Table' ) ) ) )->apply_modification( array( self::line( 'Table' ) ), 'make it folding', array( 'zip' => '10001' ) );
			return array( $made['estimate']['reference'], $changed['reference'] ?? null );
		};
		$this->assertSame( array( 'PO 7', null ), $refs(), 'the reference is left as it stands' );
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::KEPT ] = ZDZ_Doc_Conventions::PATTERNS_BEFORE;
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( array( '10001', '10001' ), $refs(), 'one by a template says the postal code alone' );
	}

	/* ------------------------------------------------------------------ the note of a line */

	public function test_a_lines_note_is_printed_under_it_where_the_business_wants_that(): void {
		$items = array( self::line( 'Widget', 'white', 1, 80, array( 'notes' => 'Match existing color. Priced at $80.00 from the guide' ) ), self::line( 'Gadget', '', 1, 10, array( 'notes' => 'left of the desk' ) ), self::line( 'Rug', '', 1, 10, array( 'notes' => 'OUT_OF_SCOPE: no rugs' ) ) );
		$this->assertSame( array( 'white', '', '' ), array_map( array( 'ZEST_Sizes', 'customer_text' ), $items ), 'as before until then' );
		$GLOBALS['zdz_test_options']['zest_line_notes'] = 'paper';
		$this->assertSame( array( 'white - Match existing color.', 'left of the desk', '' ), array_map( array( 'ZEST_Sizes', 'customer_text' ), $items ), 'and never what the Ai remarks on its reading' );
		$this->assertSame( 'white - left of the desk', ZEST_Sizes::customer_text( self::line( 'Gadget', 'white - left of the desk', 1, 1, array( 'notes' => 'left of the desk' ) ) ), 'once' );
		$r = $this->engine( array( 'line_items' => array( self::line( 'Widget', '', 1, 80, array( 'flag' => 'oak or ash?' ) ) ) ) )->parse( 'a widget' );
		$this->assertContains( 'Widget: oak or ash?', $r['warnings'], 'what it is unsure of goes to the person' );
		$this->assertArrayNotHasKey( 'flag', $r['estimate']['line_items'][0] );
	}

	public function test_measurements_are_read_with_the_sizes_apart_whatever_the_paper_shows(): void {
		$GLOBALS['zdz_test_options'] = array( ZEST_Sizes::NAMES_OPT => array( '60x40 cotton' ) );
		$read = function (): array { return $this->engine( self::read_lines() )->parse( 'two widgets 24 x 36, one 30x40', array( 'is_operator_mode' => true, 'is_new_estimate' => false, 'measure' => true ) ); };
		$items = ZEST_Sizes::apart( $read )['estimate']['line_items'];
		$this->assertStringContainsString( '"dimensions":""', $this->asked[0] );
		$rows = ZEST_Added_Measurements::note_item_lines( $items );
		$this->assertStringContainsString( "[24 x 36] \u{00D7} 2", $rows[0] );
		$this->assertStringContainsString( "[30x40] \u{00D7} 1", $rows[1], 'the size only the words had' );
		$this->assertFalse( ZEST_Sizes::team_only(), 'and the paper is as it was' );
		$read();
		$this->assertStringNotContainsString( 'dimensions', $this->asked[0] );
		try {
			ZEST_Sizes::apart( static function () { throw new RuntimeException( 'gone' ); } );
		} catch ( RuntimeException $e ) {
			$this->assertFalse( ZEST_Sizes::team_only() );
		}
	}

	/* ------------------------------------------------------------------ nothing set, nothing changed */

	public function test_a_business_that_set_nothing_gets_the_same_lines_totals_and_words(): void {
		$GLOBALS['zdz_test_options'] = array();
		$ai    = self::read_lines();
		$r     = $this->engine( $ai )->parse( 'two widgets 24 x 36, one 30x40' );
		$items = $r['estimate']['line_items'];
		$this->assertSame( $ai['line_items'], $items, 'the lines as they were read' );
		$this->assertSame( array( 'Widget | white, 60x40 cotton | 2 | 80.00', 'Widget 30x40 | white, 60x40 cotton | 1 | 95.00' ), self::sent( $items ) );
		$this->assertSame( array(), $r['warnings'] );
		foreach ( array( 'dimensions', 'Team only', 'team only', 'flag', 'One price', 'other_customers' ) as $new ) {
			$this->assertStringNotContainsString( $new, $this->asked[0], 'the Ai is asked as before' );
		}
		$this->assertSame( $items, ZEST_Sizes::paper( ZEST_Sizes::settle( $items ) ) );
		$change = $this->engine( array( 'line_items' => $ai['line_items'] ) )->apply_modification( $items, 'nothing' );
		$this->assertSame( $ai['line_items'], $change['line_items'] );
		$this->assertStringContainsString( 'matching line\'s "sub_description" WITHOUT', $this->asked[0] );
		$this->assertStringNotContainsString( 'Sizes', $this->asked[0] );
	}
}
