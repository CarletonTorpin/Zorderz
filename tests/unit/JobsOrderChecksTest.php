<?php
/**
 * What stands beside a material order, by the business's own data: the checks before it is confirmed (ZJOB_Order_Checks),
 * what the supplier charges and who sees it (ZJOB_Order_Costs), the words of its notices (ZJOB_Order_Notices), and the
 * Identity Pack keys that carry them. Neutral forms and names only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/JobsRulesTest.php'; // its stand-ins and classes
$zjob_checks_inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-price-book.php';
foreach ( array( 'order-paper', 'visits', 'order-forms-admin', 'order-checks-admin' ) as $zjob_checks_f ) {
	require_once $zjob_checks_inc . 'class-zjob-' . $zjob_checks_f . '.php';
}
unset( $zjob_checks_inc, $zjob_checks_f );

final class JobsOrderChecksTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array( ZJOB_Project_Orders::OPT_FORMS => array( 'alpha' => self::ALPHA, 'beta' => array( 'takes' => array( 'words' => array( 'lamp' ), 'named' => array( 'beta' ) ), 'label' => 'Beta lamps', 'short' => 'Beta' ) + self::ALPHA ) );
		unset( $GLOBALS['zdz_test_filters'] );
		ZJOB_Project_Orders::flush_memo();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options'] = array();
		ZJOB_Project_Orders::flush_memo();
		self::book( null );
	}

	const ALPHA = array(
		'label'       => 'Alpha lamps',
		'family'      => 'example_lamps',
		'takes'       => array( 'words' => array( 'lamp' ), 'named' => array( 'alpha' ) ),
		'pair'        => array( 'words' => array( 'pair' ) ),
		'sizes'       => array( 'unit' => 'in', 'stock' => array( array( 'k' => 'S', 'w' => 12, 'h' => 24 ) ) ),
		'unit_fields' => array(
			array( 'k' => 'item', 'label' => 'Item', 'required' => true ),
			array( 'k' => 'wide', 'label' => 'Width', 'from' => 'width' ),
			array( 'k' => 'high', 'label' => 'Height', 'from' => 'height' ),
			array( 'k' => 'color', 'label' => 'Color', 'required' => true, 'from' => 'none' ),
			array( 'k' => 'bulbs', 'label' => 'Bulbs', 'from' => 'none' ),
			array( 'k' => 'qty', 'label' => 'Quantity', 'type' => 'number' ),
		),
		'part_fields' => array( array( 'k' => 'code', 'label' => 'Code' ), array( 'k' => 'what', 'label' => 'What' ), array( 'k' => 'qty', 'label' => 'Quantity', 'type' => 'number' ) ),
	);

	private static function row( array $over = array() ): array {
		static $n = 0;
		return $over + array( 'k' => 'u' . ( ++$n ), 'item' => 'Alpha lamp', 'wide' => '12', 'high' => '24', 'color' => 'White', 'bulbs' => '2', 'qty' => '1' );
	}

	/** The sentences about an order of these rows. */
	private static function why( array $body, array $own = array(), array $lines = array(), array $over = array(), array $others = array() ): array {
		$bad = array();
		$o   = $over + array( 'id' => 1, 'form' => 'alpha', 'status' => 'open', 'project_id' => '01J8ZQ4T7M0000000000000001', 'body' => $body + array( 'units' => array(), 'parts' => array(), 'notes' => '', 'kind' => 'new' ) );
		return array_column( ZJOB_Order_Checks::of( $o, $lines, ZJOB_Project_Orders::forms(), $others, ZJOB_Order_Checks::clean( $own, $bad ) ), 'why' );
	}

	/* ── what the form itself asks ───────────────────────────────────────── */

	public function test_the_form_itself_asks_for_what_is_missing(): void {
		$this->assertSame( array(), self::why( array( 'units' => array( self::row() ) ) ) );
		$this->assertSame( array( '2 lines have no size yet. Ask the seller for the measured sizes.', '1 line has nothing under "Color".' ), self::why( array( 'units' => array( self::row( array( 'wide' => '' ) ), self::row( array( 'high' => '', 'color' => '' ) ) ) ) ) );
		$this->assertSame( array(), self::why( array( 'units' => array( self::row( array( 'wide' => '' ) ) ) ), array(), array(), array( 'status' => 'ordered' ) ), 'an order that is placed has nothing to check' );
	}

	public function test_a_line_no_stock_size_covers_is_not_a_missing_size(): void {
		$f                  = self::ALPHA;
		$f['unit_fields'][] = array( 'k' => 'stock', 'label' => 'Stock size', 'type' => 'choice', 'options' => array( array( 'S', '12 x 24' ) ), 'from' => 'stock_size' );
		$GLOBALS['zdz_test_options'][ ZJOB_Project_Orders::OPT_FORMS ]['alpha'] = $f;
		ZJOB_Project_Orders::flush_memo();
		$lines = ZJOB_Order_Fill::lines_from( array( array( 'description' => 'Alpha lamp', 'dimensions' => '30 x 60' ), array( 'description' => 'Alpha lamp two' ) ) );
		$rows  = array( self::row( array( 'stock' => '', 'line' => 0, 'sig' => $lines[0]['sig'] ) ), self::row( array( 'stock' => '', 'line' => 1, 'sig' => $lines[1]['sig'] ) ) );
		$this->assertSame( array( '1 line has no size yet. Ask the seller for the measured size.', '1 line is larger than every stock size. Check the size, or order it on another form.' ), self::why( array( 'units' => $rows ), array(), $lines ) );
	}

	public function test_a_line_whose_maker_is_not_said_and_one_that_is_on_two_orders(): void {
		$lines = ZJOB_Order_Fill::lines_from( array( array( 'description' => 'Reading lamp' ), array( 'description' => 'Alpha lamp' ) ) );
		$rows  = array( self::row( array( 'line' => 0, 'sig' => $lines[0]['sig'] ) ), self::row( array( 'line' => 1, 'sig' => $lines[1]['sig'] ) ) );
		$other = array( 'id' => 2, 'form' => 'beta', 'status' => 'open', 'body' => array( 'units' => array( $rows[1] ) ) );
		$got   = self::why( array( 'units' => $rows ), array(), $lines, array(), array( $other ) );
		$this->assertCount( 2, $got );
		$this->assertStringContainsString( 'names no maker', strtolower( $got[0] ) );
		$this->assertSame( 'Also on the open order "Beta". Do not order it twice.', $got[1] );
		$this->assertSame( 'Ordered already, on the order "Beta". Do not order it twice.', self::why( array( 'units' => $rows ), array(), $lines, array(), array( array( 'status' => 'ordered' ) + $other ) )[1] );
	}

	/* ── the business's own ──────────────────────────────────────────────── */

	public function test_the_businesss_checks_look_where_they_say(): void {
		$unit = static function ( array $check, array $units, array $more = array(), array $lines = array() ): array {
			return self::why( $more + array( 'units' => $units ), array( $check + array( 'id' => 'x', 'say' => 'Look.', 'say_many' => 'Look at {n}.' ) ), $lines );
		};
		$this->assertSame( array( 'Look.' ), $unit( array( 'field' => 'bulbs', 'is' => 'over', 'value' => 3 ), array( self::row( array( 'bulbs' => '3 1/2' ) ), self::row() ) ) );
		$this->assertSame( array( 'Look at 2.' ), $unit( array( 'field' => 'bulbs', 'is' => 'under', 'value' => '3' ), array( self::row(), self::row() ) ) );
		$this->assertSame( array( 'Look.' ), $unit( array( 'field' => array( 'wide', 'high' ), 'is' => 'one_of', 'value' => array( '24' ) ), array( self::row() ) ) );
		$this->assertSame( array(), $unit( array( 'field' => 'bulbs', 'is' => 'not_one_of', 'value' => array( '2' ) ), array( self::row(), self::row( array( 'bulbs' => '' ) ) ) ), 'an empty field is not something else' );
		$this->assertSame( array( 'Look.' ), $unit( array( 'field' => 'color', 'words' => array( 'white' ) ), array( self::row() ) ) );
		$this->assertSame( array( 'Look.' ), $unit( array( 'on' => 'part', 'field' => 'code', 'is' => 'blank' ), array( self::row() ), array( 'parts' => array( array( 'k' => 'p1', 'what' => 'Clamp' ) ) ) ) );
		$this->assertSame( array( 'Look.' ), $unit( array( 'on' => 'order', 'words' => array( 'clamp' ), 'with' => array( 'steel' ) ), array( self::row() ), array( 'notes' => 'In steel', 'parts' => array( array( 'k' => 'p1', 'what' => 'Clamp' ) ) ) ) );
		$this->assertSame( array(), $unit( array( 'on' => 'order', 'words' => array( 'clamp' ), 'with' => array( 'steel' ) ), array( self::row() ), array( 'notes' => 'A clamp' ) ) );
		$lines = ZJOB_Order_Fill::lines_from( array( array( 'description' => 'Alpha lamp', 'sub_description' => 'with a dimmer' ), array( 'description' => 'Wall mount' ) ) );
		$on    = self::row( array( 'line' => 0, 'sig' => $lines[0]['sig'] ) );
		$this->assertSame( array( 'Look.' ), $unit( array( 'on' => 'sold', 'words' => array( 'dimmer' ) ), array( $on ), array(), $lines ) );
		$this->assertSame( array(), $unit( array( 'on' => 'sold', 'words' => array( 'wall' ) ), array( $on ), array(), $lines ), 'that line is not on this order' );
		$this->assertSame( array( 'Look.' ), $unit( array( 'on' => array( 'order', 'names' ), 'words' => array( 'wall' ) ), array( $on ), array(), $lines ) );
		$this->assertSame( array(), $unit( array( 'on' => 'names', 'words' => array( 'dimmer' ) ), array( $on ), array(), $lines ), 'only the names' );
		$this->assertSame( array(), $unit( array( 'on' => 'estimate', 'words' => array( 'wall' ) ), array(), array(), $lines ), 'nothing on the order yet' );
	}

	public function test_a_check_is_for_its_forms_and_kinds_and_steps_aside_for_a_better_one(): void {
		$a = array( 'id' => 'a', 'on' => 'order', 'words' => array( 'rush' ), 'say' => 'A' );
		$b = array( 'id' => 'b', 'on' => 'order', 'words' => array( 'rush' ), 'say' => 'B' );
		$o = array( 'units' => array( self::row() ), 'notes' => 'A rush' );
		$this->assertSame( array( 'A', 'B' ), self::why( $o, array( $a, $b ) ) );
		$this->assertSame( array( 'A' ), self::why( $o, array( $a, $b + array( 'unless' => 'a' ) ) ) );
		$this->assertSame( array( 'B' ), self::why( $o, array( $a + array( 'forms' => 'beta' ), $b + array( 'unless' => 'a' ) ) ) );
		$this->assertSame( array(), self::why( $o, array( $a + array( 'for' => array( 'warranty' ) ) ) ) );
		$this->assertSame( array( 'A' ), self::why( array( 'kind' => 'warranty' ) + $o, array( $a + array( 'for' => array( 'warranty' ) ) ) ) );
		$this->assertSame( array( 'A' ), self::why( $o, array( $a + array( 'for' => array( 'stock' ) ) ), array(), array( 'project_id' => 'stock' ) ) );
	}

	public function test_a_check_that_finds_something_else_is_a_new_check(): void {
		$of = static function ( array $units ): array {
			return ZJOB_Order_Checks::of( array( 'id' => 1, 'form' => 'alpha', 'status' => 'open', 'body' => array( 'units' => $units ) ), array(), ZJOB_Project_Orders::forms(), array(), array() );
		};
		$one = $of( array( self::row( array( 'wide' => '' ) ) ) );
		$two = $of( array( self::row( array( 'wide' => '' ) ), self::row( array( 'wide' => '' ) ) ) );
		$this->assertNotSame( $one[0]['key'], $two[0]['key'] );
		$done = array( 'checks_done' => array( $one[0]['key'] => array( 'state' => 'answered', 'note' => '10 x 40', 'by' => 7, 'at' => '2026-01-05 18:00:00' ) ) );
		$who  = static function ( int $id ): string {
			return 7 === $id ? 'Jordan' : '';
		};
		$this->assertSame( array( 'state' => 'answered', 'note' => '10 x 40', 'by' => 'Jordan', 'at' => '2026-01-05 18:00:00' ), ZJOB_Order_Checks::with_ticks( $one, $done, $who )[0]['done'] );
		$this->assertArrayNotHasKey( 'done', ZJOB_Order_Checks::with_ticks( $two, $done, $who )[0], 'a tick never hides news' );
		$this->assertArrayNotHasKey( 'done', ZJOB_Order_Checks::with_ticks( $one, array( 'checks_done' => array( $one[0]['key'] => array( 'state' => 'undone' ) ) ), $who )[0] );
	}

	public function test_a_check_that_cannot_be_used_is_named(): void {
		$bad = array();
		$got = ZJOB_Order_Checks::clean( array(
			array( 'id' => 'ok', 'on' => 'line', 'field' => 'color', 'is' => 'blank', 'say' => 'Color?' ),
			array( 'id' => 'ok', 'on' => 'order', 'words' => array( 'x' ), 'say' => 'Twice' ),
			array( 'id' => 'mute', 'on' => 'order', 'words' => array( 'x' ) ),
			array( 'id' => 'nowords', 'on' => 'sold', 'say' => 'S' ),
			array( 'id' => 'nonumber', 'field' => 'qty', 'is' => 'over', 'value' => 'many', 'say' => 'S' ),
			array( 'id' => 'two', 'on' => array( 'line', 'order' ), 'field' => 'qty', 'is' => 'blank', 'say' => 'S' ),
			'a word',
		), $bad );
		$this->assertSame( array( 'ok' ), array_column( $got, 'id' ) );
		$this->assertSame( array( 'ok', 'mute', 'nowords', 'nonumber', 'two', 'c7' ), array_keys( $bad ) );
		$this->assertSame( array( 80.5, 80.0, 0.25, 30.5, null, null ), array_map( array( 'ZJOB_Order_Checks', 'number' ), array( '80 1/2"', '80', '1/4', '30,5', 'none', '3 1/0x' ) ) );
	}

	public function test_the_boxes_on_the_page_make_the_same_checks(): void {
		$rows = ZJOB_Order_Checks_Admin::from_boxes( array(
			array( 'id' => 'height', 'on' => 'line', 'field' => 'high', 'is' => 'over', 'value' => '96', 'say' => 'Too high?', 'say_many' => '{n} too high?', 'forms' => 'alpha, beta', 'for' => 'new', 'words' => '', 'with' => '', 'unless' => '' ),
			array( 'id' => 'clamp', 'on' => 'order,sold,names', 'field' => '', 'is' => '', 'words' => 'clamp, bracket', 'say' => 'Is the clamp on it?', 'unless' => 'height' ),
			array( 'id' => 'gone', 'on' => 'line', 'say' => '' ),
		) );
		$bad  = array();
		$got  = ZJOB_Order_Checks::clean( $rows, $bad );
		$this->assertSame( array(), $bad );
		$this->assertSame( array( 'id' => 'height', 'forms' => array( 'alpha', 'beta' ), 'for' => array( 'new' ), 'on' => array( 'line' ), 'say' => 'Too high?', 'say_many' => '{n} too high?', 'field' => array( 'high' ), 'is' => 'over', 'value' => array( '96' ) ), $got[0] );
		$this->assertSame( array( array( 'order', 'sold', 'names' ), array( 'bracket', 'clamp' ), 'height' ), array( $got[1]['on'], $got[1]['words'], $got[1]['unless'] ) );
	}

	/* ── what the supplier charges ───────────────────────────────────────── */

	/** The live price book of these tests (null: none). */
	private static function book( ?array $items, array $costs = array() ): void {
		$p = new ReflectionProperty( 'ZDZ_Price_Book', 'pub' );
		$p->setAccessible( true );
		$p->setValue( null, null === $items ? null : array( 'version' => 'list-1', 'families' => array( 'example_lamps' => array( 'key' => 'example_lamps', 'label' => 'Lamps', 'brand' => '', 'aliases' => array(), 'price_rules' => array(), 'rules' => array(), 'prompt' => '', 'match' => array( 'names' => array( 'alpha' ), 'fit' => array( 'order' => array( 'width', 'height' ) ) ) ) ), 'items' => $items ) );
		if ( null !== $items ) {
			$GLOBALS['zdz_test_options'][ ZDZ_Price_Book::COSTS_OPT ] = array( 'items' => $costs );
		}
	}

	private static function lamp( string $sku, int $w, int $h ): array {
		return array( 'sku' => $sku, 'family' => 'example_lamps', 'kind' => 'unit', 'label' => $sku, 'dims' => array( 'max_width_in' => $w, 'max_height_in' => $h ), 'attributes' => array(), 'price' => 999.0, 'uom' => 'each' );
	}

	public function test_an_order_costs_what_the_price_book_says_per_line_and_in_total(): void {
		$form = ZJOB_Project_Orders::form( 'alpha' );
		$body = array( 'units' => array( self::row( array( 'k' => 'a', 'qty' => '3' ) ), self::row( array( 'k' => 'b', 'wide' => '20', 'high' => '40' ) ), self::row( array( 'k' => 'c', 'item' => 'Shelf' ) ) ), 'parts' => array( array( 'k' => 'p', 'code' => 'CL-1', 'qty' => '2' ), array( 'k' => 'q', 'code' => 'CL-9' ), array( 'k' => 'r', 'code' => 'TWO' ) ) );
		$this->assertNull( ZJOB_Order_Costs::of( $form, $body ), 'no price book: no line' );
		$items = array( 'S' => self::lamp( 'S', 12, 24 ), 'L' => self::lamp( 'L', 24, 48 ), 'P1' => array( 'kind' => 'part' ) + self::lamp( 'P1', 0, 0 ), 'P2' => array( 'kind' => 'part' ) + self::lamp( 'P2', 0, 0 ), 'P3' => array( 'kind' => 'part' ) + self::lamp( 'P3', 0, 0 ) );
		self::book( $items );
		$this->assertNull( ZJOB_Order_Costs::of( $form, $body ), 'a price book without costs: no line' );
		self::book( $items, array( 'S' => array( 'cost' => 10.5 ), 'L' => array( 'cost' => 20 ), 'P1' => array( 'cost' => 1.25, 'source' => array( 'item_code' => 'CL-1' ) ), 'P2' => array( 'cost' => 3, 'source' => array( 'item_code' => 'TWO' ) ), 'P3' => array( 'cost' => 4, 'source' => array( 'item_code' => 'TWO' ) ) ) );
		$c = ZJOB_Order_Costs::of( $form, $body );
		$this->assertSame( array( 'each' => 10.5, 'total' => 31.5, 'several' => false ), $c['units']['a'] );
		$this->assertSame( 20.0, $c['units']['b']['total'], 'the size as it stands on the order' );
		$this->assertSame( array( 'each' => null, 'total' => null, 'several' => false ), $c['units']['c'] );
		$this->assertSame( 2.5, $c['parts']['p']['total'] );
		$this->assertSame( array( null, false, null, true ), array( $c['parts']['q']['each'], $c['parts']['q']['several'], $c['parts']['r']['each'], $c['parts']['r']['several'] ), 'two costs for one code: said, never picked from' );
		$this->assertSame( array( 54.0, 3, 'list-1' ), array( $c['total'], $c['missing'], $c['source'] ) );
		$this->assertNull( ZJOB_Order_Costs::of( $form, array( 'units' => array( self::row( array( 'item' => 'Shelf' ) ) ) ) ), 'nothing of it is in the book' );
		$this->assertStringNotContainsString( '999', (string) json_encode( $c ), 'never a customer\'s price' );
	}

	public function test_how_a_row_reads_as_a_line_is_the_forms_to_say(): void {
		$f = ZJOB_Project_Orders::clean_form( array( 'cost' => array( 'family' => 'Example_Lamps', 'description' => 'Alpha {color} pair', 'sub_description' => '{bulbs} bulbs', 'dimensions' => '{wide} x {high}', 'part_field' => 'what' ) ) + self::ALPHA );
		$this->assertSame( array( 'description' => 'Alpha White', 'sub_description' => '2 bulbs', 'dimensions' => '12 x 24', 'quantity' => 1 ), ZJOB_Order_Costs::as_line( $f, self::row() ) );
		$this->assertSame( array( 'example_lamps', 'what' ), array( $f['cost']['family'], $f['cost']['part_field'] ) );
		$this->assertSame( '12" x 24"', ZJOB_Order_Costs::as_line( ZJOB_Project_Orders::form( 'alpha' ), self::row() )['dimensions'] );
	}

	/* ── the notices ─────────────────────────────────────────────────────── */

	public function test_what_a_notice_says(): void {
		$body  = array( 'units' => array( self::row( array( 'k' => 'a' ) ) ), 'parts' => array( array( 'k' => 'p', 'code' => 'CL-1' ) ) );
		$order = array( 'id' => 9, 'form' => 'alpha', 'po' => 'PO-1001', 'body' => $body, 'seller_ok' => array( 'by' => 5, 'body' => $body ), 'operator_ok' => array( 'by' => 7, 'body' => $body ) );
		$w     = static function ( string $e, array $more = array(), array $o = array() ) use ( $order ): string {
			return ZJOB_Order_Notices::words( $e, $o + $order, 'Alex', $more );
		};
		$this->assertSame( 'Alex confirmed the order "Alpha lamps" as sold: 2 lines. It waits to be checked.', $w( 'sold' ) );
		$this->assertSame( 'Alex checked the order "Alpha lamps": 2 lines. The seller has not confirmed it yet.', $w( 'checked' ) );
		$this->assertSame( 'Alex checked the order "Alpha lamps": 2 lines. It matches what Jordan confirmed.', $w( 'checked', array( 'other' => 'Jordan', 'diff' => array() ) ) );
		$other = $body;
		$other['units'][0]['wide'] = '13';
		$this->assertSame( 'Alex checked the order "Alpha lamps": 2 lines. It differs from what Jordan confirmed (theirs first, now this): Item 1 width: "13" -> "12".', $w( 'checked', array( 'other' => 'Jordan', 'diff' => ZJOB_Project_Orders::compare( 'alpha', $other, $body ) ) ) );
		$this->assertSame( 'The order "Alpha lamps" was placed on PO-1001: by phone by Sam, Mon Jan 5.', $w( 'ordered', array( 'via' => 'phone', 'placed_by' => 'Sam', 'day' => 'Mon Jan 5' ) ) );
		$this->assertStringContainsString( 'placed on no PO:', $w( 'ordered', array( 'via' => 'phone' ), array( 'po' => '' ) ) );
		$this->assertSame( 'Alex asks for shop stock (Alpha lamps): "We ran out".', $w( 'asked', array( 'why' => 'We ran out.' ) ) );
		$this->assertSame( 'Alex changed the shop-stock order "Alpha lamps" after it was approved. It needs your answer again.', $w( 'asked', array( 'changed' => true ) ) );
		$this->assertSame( 'Alex declined it: "Too many".', $w( 'declined', array( 'answer' => 'Too many' ) ) );
		$this->assertSame( 'Alex approved it. Its PO is PO-1001.', $w( 'approved' ) );
	}

	/* ── days ────────────────────────────────────────────────────────────── */

	public function test_the_day_an_order_was_placed(): void {
		$this->assertSame( array( '2026-02-28', '', '', '', '' ), array_map( static function ( $d ) {
			return ZJOB_Project_Orders::valid_day( $d, '2026-03-01' );
		}, array( '2026-02-28', '2026-02-29', '2026-03-02', '1999-12-31', 'yesterday' ) ) );
		$this->assertSame( '2026-01-05', ZJOB_Project_Orders::ordered_day( array( 'ordered_on' => '2026-01-05', 'ordered_at' => '2026-01-07 20:00:00' ) ) );
		$this->assertSame( '2026-01-07', ZJOB_Project_Orders::ordered_day( array( 'ordered_on' => null, 'ordered_at' => '2026-01-07 12:00:00' ) ), 'an order placed earlier has the day it was marked' );
	}

	/* ── the Identity Pack ───────────────────────────────────────────────── */

	public function test_a_pack_carries_the_checks_and_who_sees_costs(): void {
		$before = $GLOBALS['zdz_test_options'];
		$this->assertFalse( ZJOB_Project_Orders::rules()['operators_see_costs'], 'as it is until somebody says otherwise' );
		$files = array( 'rules' => array( 'jobs' => array( 'orders' => array( 'operators_see_costs' => true ), 'order_checks' => array( array( 'id' => 'color', 'field' => 'color', 'is' => 'blank', 'say' => 'Color?' ), array( 'id' => 'mute' ) ) ) ) );
		$kept  = ZJOB_Pack::snapshot( $files );
		$this->assertSame( array( 'rules.jobs.order_checks.mute' ), array_column( ZJOB_Pack::plan( $files )['refused'], 'path' ) );
		$this->assertContains( 'jobs.order_checks', array_column( ZJOB_Pack::preview( $files ), 'path' ) );
		$this->assertContains( 'jobs.orders', array_column( ZJOB_Pack::preview( $files ), 'path' ) );
		ZJOB_Pack::apply( $files );
		$this->assertTrue( ZJOB_Project_Orders::rules()['operators_see_costs'] );
		$this->assertSame( array( 'color' ), array_column( ZJOB_Order_Checks::all(), 'id' ) );
		ZJOB_Pack::restore( $kept );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'] );
		$plan = ZJOB_Pack::plan( array( 'rules' => array( 'jobs' => array( 'orders' => array( 'operators_see_costs' => 'yes', 'x' => 1 ) ) ) ) );
		$this->assertSame( array( 'rules.jobs.orders.operators_see_costs', 'rules.jobs.orders.x' ), array_column( $plan['refused'], 'path' ) );
		$this->assertArrayNotHasKey( ZJOB_Project_Orders::OPT_RULES, $plan['write'] );
	}
}
