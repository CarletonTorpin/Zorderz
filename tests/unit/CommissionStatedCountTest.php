<?php
/**
 * How many pieces the words of an invoice line say (ZCC_Stated_Count), and what is counted, paid and costed by them.
 *
 *   - "6 x custom table lamps", "Total of 9 lamps", "(1) set of 3 lamps" on a line of quantity 1 are 6, 9 and 3.
 *   - A size, a price, a date, a "two story", a room number, what the item is for: never a count.
 *   - A heading at no price that says 17, above the priced line of the same item: 17, once.
 *   - "2 floor lamps, 3 desk lamps and a shelf": each its own, when the catalog knows all three. Otherwise, and whenever a
 *     line can be read two ways, it counts nothing and is listed for a person, on the count and on the paycheck.
 *   - The billing system gives a line's name and its text apart or as one: both read alike.
 *
 * A table lamp costs 20 a piece, a floor lamp 30, a desk lamp 10, a shelf 5. Pay per piece: 4, 6, 2, 1.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';

final class CommissionStatedCountTest extends TestCase {

	const FROM = '2026-01-01', TO = '2026-01-31';

	/** @var ZCC_Test_Billing */
	private $billing;

	protected function setUp(): void {
		$this->billing                    = ZCC_Test_World::set_up();
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$this->know( array( 'floor-lamp', 'table-lamp', 'desk-lamp', 'shelf', 'table', 'chandelier' ) );
		$GLOBALS['zdz_test_options']['zcc_cost_book']                = array( 'table-lamp' => array( 'cost_type' => 'per_unit', 'cost' => 20 ), 'floor-lamp' => array( 'cost_type' => 'per_unit', 'cost' => 30 ), 'desk-lamp' => array( 'cost_type' => 'per_unit', 'cost' => 10 ), 'shelf' => array( 'cost_type' => 'per_unit', 'cost' => 5 ) );
		$GLOBALS['zdz_test_options']['zdz_compensation_piece_rates'] = array_map( static function ( $r ) { return array( 'rate' => $r, 'unit' => 'per_item' ); }, array( 'table-lamp' => 4, 'floor-lamp' => 6, 'desk-lamp' => 2, 'shelf' => 1 ) );
		ZCC_Test_World::pay_as_worked_out();   // the arithmetic is asked here, not what waits (CommissionHeldTest)
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	/** The catalog holds these items, the longest names first, as the Item Engine tries them. */
	private function know( array $ids, array $more = array() ): void {
		$all = array(
			'rewiring' => array( 'lamp rewiring' ), 'chandelier' => array( '5 light chandelier' ), 'floor-lamp' => array( 'floor lamp' ), 'table-lamp' => array( 'table lamp' ), 'desk-lamp' => array( 'desk lamp' ), 'lampe' => array( 'tischlampe' ),
			'shelf' => array( 'shelves', array( 'value' => 'shelf', 'match_mode' => 'word_boundary' ) ), 'table' => array( 'table' ),
		);
		$GLOBALS['zcc_test_catalog'] = array();
		foreach ( array_intersect_key( $all, array_flip( $ids ) ) as $id => $aliases ) {
			$GLOBALS['zcc_test_catalog'][ $id ] = array( 'id' => $id, 'display_name' => ucwords( str_replace( '-', ' ', 'chandelier' === $id ? $aliases[0] : $id ) ), 'type' => 'rewiring' === $id ? 'service' : 'product', 'subtype' => '', 'aliases' => array_map( static function ( $a ) { return is_array( $a ) ? $a['value'] : $a; }, $aliases ), 'attributes' => array() ) + ( $more[ $id ] ?? array() );
		}
		$GLOBALS['zcc_test_catalog_version'] = ( $GLOBALS['zcc_test_catalog_version'] ?? 1 ) + 1;
		ZCC_Classifier::flush();
	}

	/** One invoice's lines, [ name, text, quantity, amount ]: its pieces, and 'look' => how many lines wait for a person. */
	private static function units( array ...$lines ): array {
		$norm = array();
		foreach ( $lines as $l ) {
			$norm[] = array( 'description' => trim( $l[0] . ' ' . $l[1] ), 'desc_head' => $l[0], 'desc_sub' => $l[1], 'qty' => $l[2], 'amount' => (float) $l[3] );
		}
		$u = ZCC_Classifier::invoice_units( $norm );
		return $u['units'] + ( $u['unmatched'] ? array( 'look' => $u['unmatched'] ) : array() );
	}

	/** One priced line of quantity 1. */
	private static function one( string $text ): array {
		return self::units( array( $text, '', 1, 900 ) );
	}

	private function invoice( array ...$lines ): void {
		$this->billing->docs = array();
		$this->billing->put( ZCC_Test_Billing::invoice( 1, '2026-01-10', array( 'date_paid' => '2026-01-12', 'lines' => $lines ) ) );
		ZCC_FreshBooks::flush_memo();
	}

	/* ── one item ────────────────────────────────────────────────────────── */

	public function counts_in_words(): array {
		$t = array(
			array( '6 X Custom table lamps', 6 ), array( '6x table lamps', 6 ), array( '6 x table lamp', 6 ), array( 'Table lamp x 6', 6 ), array( 'Table lamps x6', 6 ), array( 'Total of 9 table lamps', 9 ), array( '9 table lamps total', 9 ),
			array( '(1) set of 3 table lamps', 3 ), array( 'Set of 3 table lamps', 3 ), array( '2 sets of 3 table lamps', 6 ), array( '4 table lamps, oak, for 4 tables', 4 ), array( '4 table lamps ... for 4 tables', 4 ),
			array( '7 table lamps, 5/8 rods', 7 ), array( '7 table lamps, 12 x 24, 2-inch base, 28\' cord', 7 ), array( '3 12x24 table lamps', 3 ), array( 'Seven table lamps', 7 ), array( 'Six (6) table lamps', 6 ), array( '(6) table lamps', 6 ), array( 'Table lamps (6)', 6 ), array( 'Table lamps (6 pcs)', 6 ),
			array( '7 pcs table lamp', 7 ), array( '7 pieces of table lamps', 7 ), array( 'Table lamps: 7', 7 ), array( 'Table lamps: 7 pcs', 7 ), array( 'Table lamps: 7 (AL)', 7 ), array( '7 pcs table lamp (AL)', 7 ), array( 'Lot of 7 table lamps', 7 ), array( 'Supply and fit 7 table lamps', 7 ), array( '5 large white table lamps', 5 ), array( '5 painted table lamps', 5 ), array( '2 table lamps 60 watt', 2 ), array( '17 table lamps', 17 ), array( 'Supply 3 table lamps', 3 ), array( '3 table lamps, $300 per lamp', 3 ), array( '3 table lamps, installed May 5, 2026', 3 ),
			array( '3 table lamps, 2 coats of lacquer', 3 ), array( '2 trips, 3 table lamps', 3 ), array( 'Rooms 1, 2 and 3: 4 table lamps', 4 ), array( '1 table lamp', 1 ), array( '3 table lamps (2 white, 1 black)', 3 ), array( '3 table lamps without shades', 3 ), array( '3 table lamps not painted', 3 ),
			// a total and its breakdown, and two sorts
			array( '5 table lamps - 2 white table lamps and 3 black table lamps', 5 ), array( '5 table lamps, 2 white table lamps and 3 black table lamps', 5 ), array( '5 table lamps: 2 white lamps, 3 black lamps', 5 ), array( '2 white table lamps and 3 black table lamps', 5 ), array( '5 table lamps and 2 white table lamps', 7 ),
		);
		return array_combine( array_column( $t, 0 ), $t );
	}

	/** @dataProvider counts_in_words */
	public function test_a_count_in_words( string $text, int $n ): void {
		$this->assertSame( array( 'table-lamp' => $n ), self::one( $text ) );
	}

	public function no_counts(): array {
		$t = array( 'Table lamp', 'Table lamps', 'A table lamp', 'Table lamp 12 x 24', 'Table lamp 12x24x2"', '12 x 24 table lamps', '2-inch table lamps', 'Table lamps, 28\' cord', 'Table lamps 5/8', 'Table lamps 5/12/26', 'Table lamps 2026-05-12', 'May 5 table lamps', '5 June table lamps', 'June 5th table lamps',
			'Table lamps for a two story house', 'Two-story table lamps', 'two story table lamps', '3-light table lamps', '3 light table lamps', '4 wheel table lamps', '60 watt table lamps', '2 ton table lamps', 'Model 4 table lamps', '#4 table lamps', 'Option 2 table lamps', 'Side 4 table lamps', 'Series S 15 table lamps', '4-6 table lamps', '4 to 6 table lamps', 'Table lamps, payment 1 of 2',
			'$40 table lamps', '40 € table lamps', '1,200 table lamps', '500 table lamps', '100% oak table lamps', '3rd table lamps', 'One of a kind table lamps', 'Shades for 3 table lamps', 'To match 2 table lamps', 'Table lamps for 3 rooms', '3 x 12x24 table lamps', 'Pair of table lamps', '10 pack table lamps', 'Table lamps, 3 colors', 'Table lamps, call 555-010-0199',
			'Table lamps: 3, 4 and 5', 'Table lamps: 12 x 24', 'Lot 7 table lamps', '3 Victorian table lamps' /* a word it does not know: the quantity stands, as billed */ );
		return array_combine( $t, array_map( static function ( $x ) { return array( $x ); }, $t ) );
	}

	/** @dataProvider no_counts */
	public function test_what_is_no_count( string $text ): void {
		$this->assertSame( array( 'table-lamp' => 1 ), self::one( $text ) );
		$this->assertSame( array( 'table-lamp' => 3 ), self::units( array( $text, '', 3, 900 ) ), 'and the quantity stands' );
	}

	public function test_the_items_own_name_may_hold_a_number(): void {
		$this->assertSame( array( 'chandelier' => 1 ), self::one( '5 light chandelier' ) );
		$this->assertSame( array( 'chandelier' => 3 ), self::one( '3 5 light chandeliers' ) );
	}

	public function test_a_name_and_its_text_read_as_one_line(): void {
		foreach ( array(
			array( 'Table lamps', 'Total of 9 lamps', 9 ), array( 'Table lamp', '(1) set of 3 lamps', 3 ), array( 'Table lamps', '3 separate lamps: two side ones and one tall', 3 ), array( 'Table lamps', '4 lamps, white, for 4 tables', 4 ), array( '6 table lamps (AL)', '12 x 24, white', 6 ), array( 'Table lamps', '9 pieces', 9 ),
			array( 'Table lamp', 'the 3 lamps in the hall need bulbs', 1 ), array( 'Table lamp', 'with 3 shades', 1 ),
		) as list( $name, $text, $n ) ) {
			$this->assertSame( array( 'table-lamp' => $n ), self::units( array( $name, $text, 1, 900 ) ), $name . ' | ' . $text );
			$this->assertSame( array( 'table-lamp' => $n ), self::one( $name . ' ' . $text ), $name . ' ' . $text );
		}
	}

	public function test_names_in_another_language_and_words_of_ones_own(): void {
		$this->know( array( 'lampe' ) );
		$this->assertSame( array( 'lampe' => 6 ), self::one( '6 Tischlampen' ) );
		$this->assertSame( array( 'lampe' => 1 ), self::one( 'Sechs weiße Tischlampen' ) );
		$GLOBALS['zdz_test_filters']['zcc_number_words']     = static function () { return array( 'sechs' => 6 ); };
		$GLOBALS['zdz_test_filters']['zcc_describing_words'] = static function () { return array( 'weiße' ); };
		ZCC_Classifier::flush();
		$this->assertSame( array( 'lampe' => 6 ), self::one( 'Sechs weiße Tischlampen' ) );
	}

	public function test_the_quantity_first(): void {
		$this->assertSame( array( 'table-lamp' => 6 ), self::units( array( '6 table lamps', '', 6, 900 ) ), 'the number is written twice' );
		$this->assertSame( array( 'table-lamp' => 2 ), self::units( array( '6 table lamps', '', 2, 900 ) ), 'as billed' );
		$this->assertSame( array( 'table-lamp' => 8 ), self::units( array( '(4) table lamps', '', 2, 900 ) ), 'two packs of four' );
		$this->assertSame( array( 'table-lamp' => 6 ), self::units( array( 'Set of 3 table lamps', '', 2, 900 ) ), 'two sets of three' );
		$this->assertSame( array( 'table-lamp' => 3 ), self::units( array( 'Set of 3 table lamps', '', 3, 900 ) ), 'one set, its number written twice, or three sets: as billed' );
		$this->assertSame( array(), self::units( array( '6 table lamps', 'not taken', 0, 0 ) ), 'an option nobody took' );
		$this->assertSame( array( 'table-lamp' => 2.5 ), self::units( array( '6 table lamps', '', 2.5, 900 ) ) );
	}

	public function test_what_can_be_read_two_ways_waits_for_a_person(): void {
		foreach ( array( '5 table lamps, 2 white table lamps', '4 oak table lamps, 2 white table lamps and 2 black table lamps', '3 white table lamps. 2 black table lamps', '5 table lamps - 3 table lamps', '3 table lamps per room', '2 table lamps each side', '3 table lamps in each hall', '(2) oak, (3) pine table lamps', '(4) for the hall, table lamp x 2', '3 table lamps not included', '2 table lamps optional' ) as $t ) {
			$this->assertSame( array( 'look' => 1 ), self::one( $t ), $t );
		}
		$this->assertSame( array( 'table-lamp' => 5 ), self::units( array( '5 table lamps, 2 white table lamps', '', 5, 900 ) ), 'the quantity says it' );
	}

	/* ── a heading ───────────────────────────────────────────────────────── */

	public function test_a_name_said_again_in_the_text_counts_once(): void {
		foreach ( array(
			array( '3 table lamps', '3 table lamps', 3 ), array( '3 table lamps', '3 table lamps, oak, 12 x 24', 3 ), array( '6 x table lamps', '6 x table lamps, oak', 6 ), array( '3 table lamps', 'Three table lamps', 3 ),
			array( '3 white table lamps', '3 white table lamps', 3 ), array( '3 white table lamps', '3 table lamps', 3 ), array( '(3) table lamps', '(3) table lamps', 3 ), array( 'Set of 3 table lamps', 'Set of 3 table lamps', 3 ),
			array( 'Table lamps (3)', '3 table lamps', 3 ), array( '3 table lamps (AL)', '3 table lamps, oak', 3 ), array( '3 table lamps for the hall', '3 table lamps: oak, 12 x 24', 3 ), array( '5 table lamps', '2 white table lamps and 3 black table lamps', 5 ), array( '5 table lamps - 2 white table lamps and 3 black table lamps', '5 table lamps - 2 white table lamps and 3 black table lamps', 5 ),
		) as list( $name, $text, $n ) ) {
			$this->assertSame( array( 'table-lamp' => $n ), self::units( array( $name, $text, 1, 900 ) ), $name . ' | ' . $text );
		}
		$list = '2 floor lamps, 3 desk lamps and a shelf';
		$this->assertSame( array( 'floor-lamp' => 2, 'desk-lamp' => 3, 'shelf' => 1 ), self::units( array( $list, $list, 1, 900 ) ) );
		$this->invoice( array( '(3) table lamps (AL)', '(3) table lamps', 1, 900 ) );
		$this->assertSame( 12.0, self::pay()['paycheck']['total_pay'], 'three pieces at 4, not six' );
	}

	public function test_a_name_and_a_text_that_say_two_numbers_are_for_a_person(): void {
		foreach ( array( array( '5 table lamps', '3 table lamps' ), array( '5 table lamps (AL)', '3 table lamps' ), array( '2 white table lamps', '2 black table lamps' ), array( '2 table lamps for the hall', '2 table lamps for the den' ), array( '2 floor lamps, 3 desk lamps', '3 floor lamps, 3 desk lamps' ) ) as list( $name, $text ) ) {
			$this->assertSame( array( 'look' => 1 ), self::units( array( $name, $text, 1, 900 ) ), $name . ' | ' . $text );
		}
	}

	public function test_a_heading_at_no_price_counts_once(): void {
		foreach ( array( '17 table lamps', '(17) table lamps', 'Total of 17 table lamps' ) as $h ) {
			$this->assertSame( array( 'table-lamp' => 17 ), self::units( array( $h, 'see below', 1, 0 ), array( 'Table lamps', 'as agreed', 1, 1700 ) ), $h );
			$this->assertSame( array( 'table-lamp' => 17 ), self::units( array( $h, '', 1, 0 ), array( 'Table lamps', '', 17, 1700 ) ), $h . ', and the priced line says it again' );
			$this->assertSame( array( 'table-lamp' => 17 ), self::units( array( $h, '', 1, 0 ), array( '(17) table lamps', '', 1, 1700 ) ), $h . ', in words' );
			$this->assertSame( array( 'table-lamp' => 17 ), self::units( array( $h, '', 1, 0 ), array( 'Table lamps', 'white', 9, 900 ), array( 'Table lamps', 'black', 8, 800 ) ), $h . ', over two lines' );
		}
		$this->assertSame( array( 'table-lamp' => 16 ), self::units( array( '17 table lamps', '', 1, 0 ), array( 'Table lamps', '', 1, 1700 ), array( 'Table lamp', 'returned', 1, -100 ) ), 'one came back, at the price of one of the 17' );
		$this->assertSame( array( 'table-lamp' => 16, 'look' => 1 ), self::units( array( '(17) table lamps', '', 1, 0 ), array( '16 table lamps', '', 1, 1600 ) ), 'the priced line says 16: 16 were sold, not 33, and a person looks why' );
		$this->assertSame( array( 'table-lamp' => 5 ), self::units( array( '(2) table lamps', '', 1, 0 ), array( 'Table lamps', '', 3, 900 ) ), 'fewer than were sold: beside them, as before' );
	}

	public function test_a_heading_that_is_not_sure_is_for_a_person_when_no_line_says_a_number(): void {
		$sure = array( 'Table lamps', '', 1, 3400 );
		foreach ( array( 'Install 17 table lamps', '17 table lamps per floor', '5 table lamps, 2 white table lamps' ) as $t ) {
			$this->assertSame( array( 'table-lamp' => 1, 'look' => 1 ), self::units( array( $t, '', 1, 0 ), $sure ), $t );
			$this->assertSame( array( 'table-lamp' => 6 ), self::units( array( $t, '', 1, 0 ), array( 'Table lamps', '', 6, 3400 ) ), 'the priced line says it' );
			$this->assertSame( array(), self::units( array( $t, '', 1, 0 ) ), 'and at no price it only describes' );
		}
		foreach ( array( '17 table lamps, installed', 'Supply and install 17 table lamps' ) as $t ) {
			$this->assertSame( array( 'table-lamp' => 17 ), self::units( array( $t, '', 1, 0 ), $sure ), 'a heading like any other: it bills no work' );
		}
	}

	public function test_free_pieces_are_no_heading(): void {
		$this->assertSame( array( 'table-lamp' => 5 ), self::units( array( '(2) table lamps', 'replaced, no charge', 1, 0 ), array( 'Table lamps', '', 3, 900 ) ) );
		$this->assertSame( array( 'table-lamp' => 6 ), self::units( array( '(3) table lamps', 'free', 1, 0 ), array( 'Table lamps', '', 3, 900 ) ), 'three free ones on top of three' );
		$this->assertSame( array( 'table-lamp' => 5 ), self::units( array( 'Table lamps', '', 3, 900 ), array( '(2) table lamps', '', 1, 0 ) ), 'below the priced line, as ever' );
		$this->assertSame( array( 'table-lamp' => 3 ), self::units( array( 'Table lamps', '', 3, 900 ), array( '3 table lamps', 'white, left side', 1, 0 ) ), 'a description below it' );
		$this->assertSame( array(), self::units( array( '3 table lamps', 'to look at', 1, 0 ) ), 'nothing sold' );
		$this->assertSame( array( 'table-lamp' => 2 ), self::units( array( '(2) table lamps no charge', '', 1, 0 ) ), 'a number in brackets counts at no price, as ever' );
	}

	/* ── several items on one line ───────────────────────────────────────── */

	public function test_a_list_is_each_its_own(): void {
		foreach ( array( '2 floor lamps, 3 desk lamps and a shelf', "Living room\n2 floor lamps\n3 desk lamps\n1 shelf", '2 floor lamps & 3 desk lamps + one shelf', '2 floor lamps for the hall, 3 desk lamps for 3 rooms and an oak shelf', 'Supply and install: 2 floor lamps, 3 desk lamps, 1 shelf', '2 floor lamps; 1 white desk lamp and 2 black desk lamps; 1 shelf' ) as $t ) {
			$this->assertSame( array( 'floor-lamp' => 2, 'desk-lamp' => 3, 'shelf' => 1 ), self::one( $t ), $t );
		}
		$this->assertSame( array( 'floor-lamp' => 2, 'desk-lamp' => 3, 'shelf' => 1 ), self::units( array( 'Living room', '2 floor lamps, 3 desk lamps and a shelf', 1, 900 ) ), 'under a name of its own' );
		$this->assertSame( array( 'floor-lamp' => 2, 'desk-lamp' => 3 ), self::units( array( '2 floor lamps, 3 desk lamps', '', 5, 900 ) ), 'billed as five' );
	}

	public function test_a_list_with_something_the_catalog_does_not_know_is_one_line_for_a_person(): void {
		$list = '2 floor lamps, 3 desk lamps and a shelf';
		foreach ( array( array( 'floor-lamp', 'desk-lamp' ), array( 'floor-lamp' ), array( 'desk-lamp' ), array( 'shelf' ), array( 'desk-lamp', 'shelf' ), array() ) as $known ) {
			$this->know( $known );
			$this->assertSame( array( 'look' => 1 ), self::one( $list ), implode( ' ', $known ) );
		}
		$this->know( array( 'floor-lamp', 'desk-lamp', 'shelf' ) );
		foreach ( array( '2 stools and a shelf', '2 floor lamps, 3 wall lamps', 'Living room 2 floor lamps, 3 desk lamps', '3 desk lamps, floor lamp and 2 shelves', '2 shelves with 4 floor lamps', '2 floor lamps, 3 desk lamps per room', '2 floor lamps, 3 shelves not included' ) as $t ) {
			$this->assertSame( array( 'look' => 1 ), self::one( $t ), $t );
		}
		$this->assertSame( array( 'look' => 1 ), self::units( array( $list, '', 2, 900 ) ), 'two of each, or a mistake?' );
		$this->assertSame( array( 'floor-lamp' => 2 ), self::one( '2 floor lamps, 3 brackets' ), 'a detail that comes after the item' );
		$this->assertSame( array(), self::units( array( '2 stools and a shelf', '', 1, 0 ) ), 'at no price there is nothing to look at' );
	}

	public function test_a_service_and_what_it_is_done_to(): void {
		$this->know( array( 'rewiring', 'table-lamp' ) );
		$this->assertSame( array( 'rewiring' => 1 ), self::one( 'Lamp rewiring, 3 table lamps' ) );
	}

	public function test_work_on_pieces_another_line_sells_adds_none_of_its_own_number(): void {
		$this->assertSame( array( 'table-lamp' => 3 ), self::one( 'Supply and install 3 table lamps' ), 'the whole job on one line' );
		$this->assertSame( array( 'table-lamp' => 4 ), self::units( array( 'Table lamps', '', 3, 900 ), array( 'Supply and install 3 table lamps', '', 1, 150 ) ), 'one line, one piece, not three more' );
		$this->assertSame( array( 'table-lamp' => 3, 'look' => 1 ), self::units( array( 'Table lamps', '', 3, 900 ), array( 'Install 3 table lamps', '', 1, 150 ) ) );
		foreach ( array( '3 table lamps, installed', '3 table lamps, delivery included' ) as $t ) {
			$this->assertSame( array( 'table-lamp' => 3, 'look' => 1 ), self::units( array( 'Table lamps', '', 3, 900 ), array( $t, '', 1, 150 ) ), $t . ': the same three, or three more?' );
			$this->assertSame( array( 'table-lamp' => 3, 'look' => 1 ), self::units( array( $t, '', 1, 150 ), array( 'Table lamps', '', 3, 900 ) ), 'in either order' );
		}
		$this->assertSame( array( 'table-lamp' => 6 ), self::units( array( 'Table lamps', '', 3, 900 ), array( '3 table lamps, clean lines', '', 1, 900 ) ), 'no work is billed there' );
	}

	/** The lamps, and the work on them billed by the piece: one order, never paid twice. */
	public function test_work_billed_by_quantity_beside_the_sale_adds_no_pieces(): void {
		$sale = array( 'Table lamps (AL)', 'oak', 7, 1800 );
		foreach ( array( array( 'Table lamp installation', '', 7, 350 ), array( 'Table lamp installation (AL)', 'hall', 7, 350 ), array( 'Installation', 'table lamps', 7, 350 ), array( 'Labor to install table lamps', '', 1, 350 ), array( 'Install 7 new table lamps', '', 1, 350 ), array( 'Table lamp repair', '', 2, 90 ), array( 'Table lamps, installed', '', 2, 600 ) ) as $work ) {
			foreach ( array( array( $sale, $work ), array( $work, $sale ) ) as $lines ) {
				$this->assertSame( array( 'table-lamp' => 7, 'look' => 1 ), self::units( ...$lines ), $work[0] );
			}
			$this->invoice( $sale, $work );
			$this->assertSame( array( 28.0, array( 'unclear_number' ) ), array( self::pay()['paycheck']['total_pay'], array_column( self::pay()['review'], 'reason' ) ), $work[0] );
		}
		$work = array( 'Table lamp installation', '', 7, 350 );
		foreach ( array( '7 table lamps', '7 table lamps, installed', 'Supply and install 7 table lamps' ) as $t ) {
			$this->assertSame( array( 'table-lamp' => 7, 'look' => 1 ), self::units( array( $t, '', 1, 1800 ), $work ), $t );
		}
		foreach ( array( array( 'Supply and install table lamps', '', 2, 600 ), array( 'Refurbished table lamps', '', 2, 200 ), array( 'Table lamps, refurbished', '', 2, 200 ), array( 'Hanging table lamps', '', 2, 600 ), array( 'Table lamps, delivery included', '', 2, 600 ), array( 'Table lamps, parts and labor', '', 2, 600 ) ) as $more ) {
			$this->assertSame( array( 'table-lamp' => 9 ), self::units( $sale, $more ), $more[0] . ': these are sold as well' );
		}
		$this->assertSame( array( 'table-lamp' => 7 ), self::units( $work ), 'alone it stays as billed' );
		$this->assertSame( array( 'table-lamp' => 7, 'floor-lamp' => 2 ), self::units( $work, array( 'Floor lamps', '', 2, 600 ) ), 'and beside another item' );
		$this->know( array( 'rewiring', 'table-lamp' ) );
		$this->assertSame( array( 'table-lamp' => 7, 'rewiring' => 7 ), self::units( $sale, array( 'Lamp rewiring', '', 7, 350 ) ), 'a service of its own in the catalog is counted as that' );
	}

	public function test_two_lines_with_work_in_them_are_two_sales(): void {
		foreach ( array( 'Supply and install %d table lamps', '%d table lamps, installed' ) as $t ) {
			$this->assertSame( array( 'table-lamp' => 7 ), self::units( array( sprintf( $t, 3 ), 'hall', 1, 900 ), array( sprintf( $t, 4 ), 'den', 1, 1200 ) ), $t );
		}
	}

	/* ── a number of pieces that the line may not sell ───────────────────── */

	public function lines_that_may_not_sell(): array {
		$t = array(
			// payment in parts
			'Final payment, 7 table lamps', 'Final payment for 7 table lamps', '50% deposit, 7 table lamps', '7 table lamps, balance due', 'Balance: 7 table lamps', '7 table lamps, payment 1 of 2', '7 table lamps, part 1', '7 table lamps (50% now, 50% later)', 'Second half, 7 table lamps', '7 table lamps, 2nd half', '7 table lamps, half now', '7 table lamps, half down', 'Half payment, 7 table lamps',
			'7 table lamps, 1/2 now', '7 table lamps, ½ now', '7 table lamps, 1/2 on completion', '7 table lamps, 1/2', '7 table lamps, 1/3 down', '7 table lamps, partial', '7 table lamps, final (AL)', '7 table lamps, final bill', '7 table lamps, 30% on order', '7 table lamps, rest due', '7 table lamps, pre-payment', '7 table lamps, up-front', '7 table lamps, to start', '7 table lamps, closing', '7 table lamps, stage one', '7 table lamps, phase 2 (AL)', '7 table lamps, draw #2',
			'7 table lamps, balance', '7 table lamps, balance (AL)', '7 table lamps, balance on delivery', 'Balance for 7 table lamps', '7 table lamps, progress', '7 table lamps, progress payment', '7 table lamps - 4 now, 3 later',
			'Progress billing, 7 table lamps', '2nd instalment, 7 table lamps', 'Installment 2, 7 table lamps', '7 table lamps, installed, 50% deposit', '7 table lamps, delivered, payment 1 of 2', '7 table lamps shown, 1 delivered', '7 table lamps quoted, 4 taken', '7 table lamps, 3 returned', '7 table lamps less 2',
			// work that leads the line, or stands right before the number
			'Install 7 table lamps', 'Installation of 7 table lamps', 'Installation, 7 table lamps', 'Hall: install 7 table lamps', 'Install the 7 table lamps', 'Delivery of 7 table lamps', 'Delivery, 7 table lamps', 'Deliver 7 table lamps', 'Labor, 7 table lamps', 'Fit 7 table lamps', 'Fitting of 7 table lamps', 'Mount 7 table lamps', 'Hang 7 table lamps', 'Install 7 table lamps, New York', 'Install 7 table lamps for the New Leaf Cafe', 'New York: install 7 table lamps',
			'Repair 7 table lamps', 'Remove 7 table lamps', 'Clean 7 table lamps', 'Service 7 table lamps', 'Haul away 7 table lamps', 'Remove and haul away 7 table lamps', 'Move 7 table lamps', 'Rewire 7 table lamps', 'Re-anchor 7 table lamps', 'Restoration of 7 table lamps', 'Refurbish 7 table lamps', 'Replace 7 table lamps', 'Remove the old and install 7 new table lamps', 'Install: 2 floor lamps, 3 desk lamps, 1 shelf',
			// what was done to lamps that were there already
			'7 table lamps repaired', '7 repaired table lamps', '7 table lamps removed', '7 table lamps cleaned', '7 table lamps rewired', '7 table lamps, refinished', '7 table lamps - repair', '7 table lamps, warranty repair',
			// a second number of pieces, work alone, and pieces somebody else supplied
			'7 table lamps, 4 delivered', '7 table lamps ordered, 4 delivered', '7 table lamps, 4 more to be delivered', '7 table lamps, 2 installed', '2 floor lamps, 3 desk lamps, 50% deposit', '7 table lamps, repair only', '7 table lamps, labor only', 'Install 7 table lamps supplied by the owner', 'Customer supplied, install 7 table lamps' );
		return array_combine( $t, array_map( static function ( $x ) { return array( $x ); }, $t ) );
	}

	/** @dataProvider lines_that_may_not_sell */
	public function test_a_number_on_a_line_that_may_not_sell_is_for_a_person( string $text ): void {
		$this->assertSame( array( 'look' => 1 ), self::one( $text ) );
		$cut = strrpos( $text, ', ' );
		if ( false !== $cut && false === strpos( $text, 'floor' ) ) {
			$this->assertSame( array( 'look' => 1 ), self::units( array( substr( $text, 0, $cut ), substr( $text, $cut + 2 ), 1, 900 ) ), 'the name and its text apart' );
		}
	}

	public function test_a_line_that_sells_them_counts_whatever_is_done_with_them_as_well(): void {
		foreach ( array(
			'7 table lamps, installed', '7 table lamps installed', '7 table lamps, delivery included', '7 table lamps incl. installation', '7 table lamps with installation', '7 table lamps, delivered', '7 table lamps, delivered and installed in 2 trips', '7 table lamps for 3 rooms, installed May 5', '7 table lamps (AL), installed',
			'7 table lamps, clean lines', '7 table lamps, half round', '7 table lamps, parts and labor', '7 table lamps, service included', '7 refurbished table lamps', '7 table lamps, refurbished', 'Refurbished table lamps: 7', '7 replacement table lamps', '7 wall mounted table lamps', '7 table lamps with removable shades', '7 table lamps, Sampletown Beach', '7 table lamps for a restaurant', '7 table lamps, paid in full',
			'7 table lamps, as ordered', '7 table lamps ordered May 5', '7 table lamps, paid in full, no balance due', '7 table lamps for later pickup', '7 table lamps, balance weights included', '7 table lamps with counter balance', '7 table lamps, progress photos included', '7 table lamps, final sale', '7 table lamps, final color white', '7 table lamps, 1/2 inch base', '7 table lamps, 3 phase wiring', '7 table lamps, self closing lids', '7 table lamps for the rest home',
			'7 table lamps, repair kit included', '7 table lamps, easy to clean', '7 table lamps for kitchen remodel', 'Supply and install 7 table lamps, remove the old ones',
			'Supply and install 7 table lamps', 'Supply and fit 7 table lamps', 'Supply and delivery of 7 table lamps', 'Furnish and install 7 table lamps', 'New lighting: install 7 table lamps', 'Install 7 new table lamps', 'Remove the old and supply 7 table lamps', 'Sale of 7 table lamps', 'Supply of 7 table lamps',
		) as $t ) {
			$this->assertSame( array( 'table-lamp' => 7 ), self::one( $t ), $t );
		}
		foreach ( array( array( '7 table lamps', 'Installation included' ), array( 'Table lamps', '7 lamps, installed' ), array( '7 table lamps, installed', '7 table lamps, installed, oak' ) ) as list( $name, $text ) ) {
			$this->assertSame( array( 'table-lamp' => 7 ), self::units( array( $name, $text, 1, 900 ) ), $name . ' | ' . $text );
		}
		$this->assertSame( array( 'look' => 1 ), self::units( array( 'Installation', '7 table lamps', 1, 900 ) ), 'the name leads' );
		$this->know( array( 'rewiring', 'table-lamp' ) );
		$this->assertSame( array( 'rewiring' => 3 ), self::one( '3 x lamp rewiring' ), 'the work itself is what is sold: its own name says nothing' );
	}

	public function test_without_a_number_in_words_such_a_line_is_as_billed(): void {
		foreach ( array( 'Repair table lamp', 'Table lamp, 50% deposit', 'Table lamps, payment 1 of 2', 'Install table lamps', 'Table lamps, installed May 5', 'Delivery of table lamps' ) as $t ) {
			$this->assertSame( array( 'table-lamp' => 1 ), self::one( $t ), $t );
			$this->assertSame( array( 'table-lamp' => 7 ), self::units( array( $t, '', 7, 900 ) ), $t . ', seven billed' );
		}
		$this->assertSame( array( 'table-lamp' => 7 ), self::units( array( '7 table lamps, installed', '', 7, 900 ) ), 'the quantity says it' );
		$this->assertSame( array( 'table-lamp' => 7 ), self::one( '(7) table lamps, final payment' ), 'a number in brackets counts as it always has' );
	}

	public function test_what_is_taken_back_is_taken_back(): void {
		$sold = array( 'Table lamps', '', 7, 2100 );
		$this->assertSame( array( 'table-lamp' => 5 ), self::units( $sold, array( '2 table lamps', 'returned', -1, -600 ) ) );
		$this->assertSame( array( 'table-lamp' => 5 ), self::units( $sold, array( '2 table lamps', 'returned', 1, -600 ) ), 'at the price of a piece' );
		$this->assertSame( array( 'table-lamp' => 7 ), self::units( $sold, array( 'Deposit received, 7 table lamps', '', 1, -900 ) ), 'money off is no piece, and nothing to look at' );
		$this->assertSame( array( 'table-lamp' => 7, 'look' => 1 ), self::units( $sold, array( 'Repair of 7 table lamps', '', -1, -300 ) ) );
	}

	/** One order on two invoices: never counted twice, never paid twice. */
	public function test_one_order_billed_twice_is_paid_once_at_most(): void {
		$two = function ( array $a, array $b ): array {
			$this->billing->docs = array();
			foreach ( array( $a, $b ) as $i => $line ) {
				$this->billing->put( ZCC_Test_Billing::invoice( $i + 1, '2026-01-10', array( 'date_paid' => '2026-01-12', 'lines' => array( $line ) ) ) );
			}
			ZCC_FreshBooks::flush_memo();
			$p = self::pay();
			return array( $p['counts'], $p['paycheck']['total_pay'], array_unique( array_column( $p['review'], 'reason' ) ), count( $p['review'] ), count( self::commission()['flags'] ) );
		};
		$this->assertSame( array( array(), 0.0, array( 'unclear_number' ), 2, 2 ), $two( array( '50% deposit, 7 table lamps (AL)', '', 1, 900 ), array( 'Final payment, 7 table lamps (AL)', '', 1, 900 ) ) );
		$this->assertSame( array( array( 'table-lamp' => 7 ), 28.0, array( 'unclear_number' ), 1, 1 ), $two( array( 'Table lamps (AL)', '', 7, 1800 ), array( 'Installation of 7 table lamps (AL)', '', 1, 350 ) ) );
		$this->assertSame( array( array( 'table-lamp' => 7 ), 28.0, array( 'unclear_number' ), 1, 1 ), $two( array( '7 table lamps (AL)', '', 1, 1800 ), array( 'Delivery, 7 table lamps (AL)', '', 1, 90 ) ) );
		$beside = function ( string $work ): array {
			$this->invoice( array( 'Table lamps (AL)', '', 3, 900 ), array( $work, '', 1, 150 ) );
			return self::commission()['summary'];
		};
		$this->assertSame( $beside( 'Install 3 table lamps' ), $beside( '3 table lamps, installed' ), 'a line that waits costs what was billed' );
		$this->assertStringContainsString( 'may not sell them', ZCC_Attribution::reason_text( 'unclear_number' ) );
	}

	/** Two items by their own numbers, in no list: neither is left out in silence. */
	public function test_a_second_item_with_a_number_is_never_dropped(): void {
		foreach ( array( 'Table lamp x 2, floor lamp x 3', 'Table lamps (2), floor lamps (3)', 'Table lamps: 2, floor lamps: 3', '2 table lamps, floor lamp x 3' ) as $t ) {
			$this->assertSame( array( 'look' => 1 ), self::one( $t ), $t );
		}
		$this->assertSame( array( 'table-lamp' => 4 ), self::one( '4 table lamps, for 4 tables' ) );
	}

	public function test_a_list_returned(): void {
		$this->assertSame( array( 'table-lamp' => 1, 'shelf' => 2 ), self::units( array( 'Table lamps', '', 3, 900 ), array( 'Shelves', '', 3, 90 ), array( '2 table lamps and 1 shelf', 'returned', -1, -630 ) ) );
	}

	/* ── what follows from it ────────────────────────────────────────────── */

	private static function pay(): array {
		return ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO );
	}

	private static function commission(): array {
		return ZCC_Test_World::commission( ZCC_Test_World::ALEX, self::FROM, self::TO );
	}

	public function test_count_pay_and_cost_go_by_one_number(): void {
		$this->invoice( array( '6 x custom table lamps (AL)', '', 1, 900 ) );
		$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO, 'date_basis' => 'issued', 'also_paid' => true ) );
		$this->assertSame( array( 6, 6, 24.0 ), array( $t['units_total'], $t['paid_basis']['units_total'], self::pay()['paycheck']['total_pay'] ) );
		$s = self::commission()['summary'];
		$this->assertSame( array( 900.0, 120.0, 78.0 ), array( $s['gross_billed'], $s['total_cogs'], $s['total_commission'] ), '10% of 900 less six lamps at 20' );
	}

	public function test_a_price_in_brackets_is_no_number_of_pieces(): void {
		$this->invoice( array( 'Table lamp (240) (AL)', '', 1, 240 ) );
		$s = self::commission()['summary'];
		$this->assertSame( array( 20.0, 22.0, 4.0 ), array( $s['total_cogs'], $s['total_commission'], self::pay()['paycheck']['total_pay'] ), 'one lamp, not 240 of them' );
	}

	public function test_a_list_is_paid_and_costed_item_by_item(): void {
		$this->invoice( array( '2 floor lamps, 3 desk lamps and a shelf (AL)', '', 1, 900 ) );
		$p = self::pay();
		$this->assertSame( array( array( 'floor-lamp' => 2, 'desk-lamp' => 3, 'shelf' => 1 ), 19.0, array() ), array( $p['counts'], $p['paycheck']['total_pay'], $p['review'] ) );
		$c = self::commission();
		$this->assertSame( array( 95.0, 80.5, array() ), array( $c['summary']['total_cogs'], $c['summary']['total_commission'], $c['flags'] ) );
		$l = $c['invoices'][0]['lines'];
		$this->assertSame( array( 95.0, array() ), array( ZCC_Cost_Recheck::recheck_lines( $l )['new'], ZCC_Cost_Recheck::recheck_lines( $l )['changed'] ), 'a locked month is not said to have changed' );
		$GLOBALS['zdz_test_options']['zcc_cost_book']['shelf']['cost'] = 8;
		$this->assertSame( 98.0, ZCC_Cost_Recheck::recheck_lines( $l )['new'] );
	}

	public function test_a_list_whose_cost_cannot_be_told_apart_is_flagged(): void {
		$GLOBALS['zdz_test_options']['zcc_cost_book']['shelf'] = array( 'cost_type' => 'percent_of_billed', 'cost_percent' => 40 );
		$this->invoice( array( '2 floor lamps, 3 desk lamps and a shelf (AL)', '', 1, 900 ) );
		$f = self::commission()['flags'];
		$this->assertCount( 1, $f );
		$this->assertStringContainsString( 'several items for one price', $f[0]['reason'] );
	}

	public function test_a_line_read_two_ways_waits_on_the_paycheck_too(): void {
		$this->know( array( 'floor-lamp', 'desk-lamp' ) );
		$this->invoice( array( '2 floor lamps, 3 desk lamps and a shelf (AL)', '', 1, 900 ), array( 'Floor lamps', '', 2, 600 ) );
		$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO ) );
		$this->assertSame( array( array( 'floor-lamp' => 2 ), 1, 900.0 ), array( $t['counts'], $t['unclassified_lines'], $t['unclassified_amount'] ) );
		$this->assertStringContainsString( '1 line needs a look and is not counted.', $t['message'] );
		$p = self::pay();
		$this->assertSame( array( 12.0, array( array( 'unclear_number', 'floor-lamp' ), array( 'unclear_number', 'desk-lamp' ) ) ), array( $p['paycheck']['total_pay'], array_map( static function ( $r ) { return array( $r['reason'], $r['item_id'] ); }, $p['review'] ) ) );
		$this->assertStringContainsString( 'read two ways', ZCC_Attribution::reason_text( 'unclear_number' ) );
		$c = self::commission();
		$this->assertStringContainsString( 'read two ways', $c['flags'][0]['reason'] );
		$this->assertSame( 1500.0, $c['summary']['gross_billed'], 'what was billed is billed' );
	}

	public function test_a_heading_that_says_more_than_was_sold_is_on_the_paycheck_for_a_person(): void {
		$this->invoice( array( '(17) table lamps', '', 1, 0 ), array( 'Table lamps (AL)', '', 16, 1600 ) );
		$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO ) );
		$p = self::pay();
		$this->assertSame( array( array( 'table-lamp' => 16 ), 1, 64.0 ), array( $t['counts'], $t['unclassified_lines'], $p['paycheck']['total_pay'] ) );
		$this->assertSame( array( array( 'unclear_number', 'table-lamp' ) ), array_map( static function ( $r ) { return array( $r['reason'], $r['item_id'] ); }, $p['review'] ) );
		$this->assertStringContainsString( 'has no price and says more pieces', ZCC_Attribution::reason_text( 'unclear_number' ) );
	}

	public function test_any_words_at_all(): void {
		mt_srand( 7 );
		$bits = array( '3', '(4)', '12x24', '5/8', 'two', 'x', 'of', 'set', 'sets', 'total', 'table lamps', 'table lamp', 'floor lamps', 'shelf', 'shelves', 'and', ',', '-', ':', '(', ')', '.', "\n", '"', "'", '$40', '2-inch', '#4', 'for', 'per', 'white', 'a', '!', '~', '28\'', 'May', '99', '100', '&', '+', '/', "\xE9", 'é', '½', '0', '007', '—', '…' );
		for ( $i = 0; $i < 4000; $i++ ) {
			$t = '';
			for ( $k = mt_rand( 1, 9 ); $k > 0; $k-- ) {
				$t .= $bits[ mt_rand( 0, count( $bits ) - 1 ) ] . ( mt_rand( 0, 3 ) ? ' ' : '' );
			}
			foreach ( array( array( $t, '', 1, 900 ), array( 'Table lamp', $t, 1, 900 ), array( 'Table lamp', $t, 2, 0 ) ) as $l ) {
				foreach ( self::units( $l ) as $n ) {
					$this->assertTrue( is_int( $n ) && $n > 0 && $n <= 6000, $t );
				}
			}
		}
		mt_srand();
	}
}
