<?php
/**
 * The Item Engine's forms: stored lists and maps as rows, and back.
 *
 *   - a form that is saved untouched stores exactly what was there, whatever it holds;
 *   - what a row cannot show is kept, and named;
 *   - what cannot be read is said with the words that were typed, and is never dropped in silence.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-item-form.php';

final class ItemFormTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'] );
		ZDZ_Business_Profile::flush();
	}

	/** What the browser posts back when nobody touches the form. */
	private static function untouched( array $open ): array {
		return array( 'box' => $open['boxes'], 'row' => array_merge( $open['rows'], array( array( 'was' => '', 'name' => '', 'kind' => 'text', 'value' => '' ) ) ), 'kept' => str_replace( "\n", "\r\n", ZDZ_Item_Form::kept_text( $open['kept'] ) ) );
	}

	private static function facts( array $post, array $stored, ?array &$why = null ): array {
		$why = array();
		return ZDZ_Item_Form::close_facts( $post, $stored, $why );
	}

	private static function made( $rows, array $stored, ?array &$why = null, array $drop = array() ): array {
		$why = array();
		return ZDZ_Item_Form::close_made( $rows, $drop, $stored, 'shelf', static function ( $id ) { return 'board' === $id ? 'sheet' : ''; }, $why );
	}

	private static function price( array $post, array $stored, ?array &$why = null ): array {
		$why = array();
		return ZDZ_Item_Form::close_price( $post, $stored, $why );
	}

	/* ── untouched is unchanged ───────────────────────────────────────── */

	public function test_facts_saved_untouched_are_what_they_were(): void {
		$all = array(
			array(),
			array( 'brand' => '', 'bench_payable' => false ),
			array( 'stock' => array( 'par' => 20, 'reorder_point' => '5', 'bin' => array( 'row' => 3 ) ), 'sku' => 1001, 'unit_cost' => 2.0, 'cost' => '4.50' ),
			array( 'stock' => array( 'reorder_point' => 0.3333, 'par' => null ), 'work_roles' => array( 'saw', 'glue' ), 'dims' => array( 'w' => 12 ), 'note' => "two\nlines", 'nothing' => null, 'empty' => array() ),
			array( 'stock' => 'many', 'unit_cost' => 'ask', 'sku' => array( 'A', 'B, C' ), ' odd ' => 1, '7' => 'seven' ),
			array( 'stock' => array(), 'name with "quotes" <b>' => '<i>as it is</i>', 'big' => 12345678901234, 'tiny' => 0.000001, 'yes' => true ),
		);
		foreach ( $all as $stored ) {
			$stored = json_decode( json_encode( $stored, JSON_PRESERVE_ZERO_FRACTION ), true );
			$this->assertSame( $stored, self::facts( self::untouched( ZDZ_Item_Form::open_facts( $stored ) ), $stored, $why ), json_encode( $stored ) );
			$this->assertSame( array(), $why );
			$this->assertSame( $stored, self::facts( array(), array(), $why ) + $stored, 'a form that sends none of it adds nothing' );
		}
	}

	public function test_prices_and_materials_saved_untouched_are_what_they_were(): void {
		$prices = array(
			array(), array( 'amount' => 100 ), array( 'rate' => 3, 'area_basis' => 'sq_ft', 'min_charge' => 50 ), array( 'rate' => 75, 'is_minimum' => true ), array( 'markup' => 2, 'waste' => 1.1 ),
			array( 'axis' => 'qty', 'tiers' => array( array( 'up_to' => 5, 'amount' => 30, 'label' => 'few' ), array( 'up_to' => null, 'amount' => 20.0 ) ) ),
			array( 'tiers' => array( array( 'up_to' => null, 'amount' => 20 ), array( 'up_to' => 5, 'amount' => 30 ) ) ),
			array( 'tiers' => array( array( 'up_to' => 'some', 'amount' => 30 ) ), 'variants' => array( array( 'sku' => 'A' ) ) ), array( 'tiers' => array() ), array( 'tiers' => 'none' ),
		);
		foreach ( $prices as $stored ) {
			$open = ZDZ_Item_Form::open_price( $stored );
			$post = self::untouched( $open );
			if ( null !== $open['steps'] ) {
				$post['step'] = array_merge( $open['steps'], array( array( 'was' => '', 'up_to' => '', 'amount' => '' ) ) );
			}
			$this->assertSame( $stored, self::price( $post, $stored, $why ), json_encode( $stored ) );
			$this->assertSame( array(), $why );
		}
		$made = array( array( 'item_id' => 'board', 'qty_per_unit' => '2', 'uom' => 'sheet', 'waste' => 0.1 ), array( 'item_id' => 'subtype:glue', 'qty_per_unit' => 1 ), array( 'item_id' => 'screw', 'qty_per_unit' => 4.0 ), 'text', array( 'item_id' => 'tape', 'qty_per_unit' => 'some' ) );
		$open = ZDZ_Item_Form::open_made( $made );
		$this->assertSame( array( 1, 3, 4 ), array_keys( $open['kept'] ), 'a whole group, words, and an amount nobody can count have no row' );
		$this->assertSame( $made, self::made( array_merge( $open['rows'], array( array( 'was' => '', 'item_id' => '', 'qty' => '', 'uom' => '' ) ) ), $made, $why ) );
		$this->assertSame( array(), $why );
	}

	/* ── changes ──────────────────────────────────────────────────────── */

	public function test_the_boxes_of_an_item(): void {
		$stored = array( 'brand' => 'Example', 'stock' => array( 'par' => 20, 'reorder_point' => 5, 'bin' => 'A' ) );
		$got    = self::facts( array( 'box' => array( 'stock.par' => ' 30 ', 'stock.reorder_point' => '', 'sku' => 'S-1', 'unit_cost' => '2.5' ), 'row' => ZDZ_Item_Form::open_facts( $stored )['rows'] ), $stored, $why );
		$this->assertSame( array(), $why );
		$this->assertEquals( array( 'brand' => 'Example', 'stock' => array( 'bin' => 'A', 'par' => 30 ), 'sku' => 'S-1', 'unit_cost' => 2.5 ), $got );
		$this->assertSame( 30, $got['stock']['par'], 'a number is stored as a number' );
		$this->assertSame( array( 'par' => 7 ), self::facts( array( 'box' => array( 'stock.par' => '7' ) ), array() )['stock'], 'the first level makes the map' );
		$this->assertSame( array(), self::facts( array( 'box' => array( 'stock.par' => '' ) ), array( 'stock' => array( 'par' => 7 ) ) ), 'the last one takes it away' );
		self::facts( array( 'box' => array( 'stock.par' => 'many', 'unit_cost' => '-1' ) ), array(), $why );
		$this->assertCount( 2, $why );
		$this->assertStringContainsString( '"many" is not a number', $why[0] );
	}

	public function test_the_rows_of_a_map(): void {
		$stored = array( 'brand' => 'Example', 'fragile' => true, 'dims' => array( 'w' => 12 ), 'weight' => 3 );
		$rows   = ZDZ_Item_Form::open_facts( $stored )['rows'];
		$rows[0]['value'] = 'Other';            // changed
		$rows[1]['name']  = 'breaks';           // another name
		unset( $rows[2] );                      // taken out
		$rows[] = array( 'was' => '', 'name' => 'colours', 'kind' => 'list', 'value' => 'red, blue ,' );
		$rows[] = array( 'was' => '', 'name' => 'pieces', 'kind' => 'number', 'value' => '4' );
		$rows[] = array( 'was' => '', 'name' => 'flat', 'kind' => 'yesno', 'value' => 'No' );
		$this->assertSame( array( 'brand' => 'Other', 'dims' => array( 'w' => 12 ), 'breaks' => true, 'colours' => array( 'red', 'blue' ), 'pieces' => 4, 'flat' => false ), self::facts( array( 'row' => $rows ), $stored, $why ) );
		$this->assertSame( array(), $why );
	}

	public function test_what_cannot_be_read_is_said(): void {
		$cases = array(
			array( array( 'was' => '', 'name' => '', 'kind' => 'text', 'value' => 'lost?' ), 'lost?' ),
			array( array( 'was' => '', 'name' => 'pieces', 'kind' => 'number', 'value' => 'a few' ), 'a few' ),
			array( array( 'was' => '', 'name' => 'flat', 'kind' => 'yesno', 'value' => 'perhaps' ), 'perhaps' ),
			array( array( 'was' => '', 'name' => 'brand', 'kind' => 'text', 'value' => 'x' ), 'brand is there twice' ),
			array( array( 'was' => '', 'name' => 'dims', 'kind' => 'text', 'value' => 'x' ), 'dims is there twice' ),
			array( array( 'was' => '', 'name' => 'sku', 'kind' => 'text', 'value' => 'x' ), 'sku is there twice' ),
		);
		$stored = array( 'brand' => 'Example', 'dims' => array( 'w' => 12 ) );
		foreach ( $cases as list( $row, $words ) ) {
			self::facts( array( 'row' => array_merge( ZDZ_Item_Form::open_facts( $stored )['rows'], array( $row ) ) ), $stored, $why );
			$this->assertCount( 1, $why, $words );
			$this->assertStringContainsString( $words, $why[0] );
		}
	}

	public function test_the_part_kept_as_text(): void {
		$stored = array( 'brand' => 'Example', 'dims' => array( 'w' => 12 ) );
		$rows   = ZDZ_Item_Form::open_facts( $stored )['rows'];
		$this->assertSame( array( 'brand' => 'Example', 'dims' => array( 'w' => 14 ) ), self::facts( array( 'row' => $rows, 'kept' => '{"dims":{"w":14}}' ), $stored, $why ) );
		$this->assertSame( array( 'brand' => 'Example' ), self::facts( array( 'row' => $rows, 'kept' => '' ), $stored, $why ), 'emptied on purpose' );
		$this->assertSame( array(), $why );
		$this->assertSame( $stored, self::facts( array( 'row' => $rows ), $stored, $why ), 'not sent at all: kept' );
		foreach ( array( '{"dims":', '[1,2]', '"words"', '{"brand":"Other"}' ) as $bad ) {
			self::facts( array( 'row' => $rows, 'kept' => $bad ), $stored, $why );
			$this->assertCount( 1, $why, $bad );
		}
	}

	public function test_what_an_item_is_made_of(): void {
		$stored = array( array( 'item_id' => 'board', 'qty_per_unit' => 2, 'uom' => 'sheet', 'waste' => 0.1 ), array( 'item_id' => 'subtype:glue', 'qty_per_unit' => 1 ), array( 'item_id' => 'screw', 'qty_per_unit' => 4, 'uom' => 'each' ) );
		$rows   = ZDZ_Item_Form::open_made( $stored )['rows'];
		$rows[0]['qty'] = '2.5';
		unset( $rows[1] );
		$rows[] = array( 'was' => '', 'item_id' => '@self', 'qty' => '1', 'uom' => '' );
		$rows[] = array( 'was' => '', 'item_id' => 'board', 'qty' => '1', 'uom' => '' );
		$this->assertSame( array(
			array( 'item_id' => 'board', 'qty_per_unit' => 2.5, 'uom' => 'sheet', 'waste' => 0.1 ),
			array( 'item_id' => 'subtype:glue', 'qty_per_unit' => 1 ),
			array( 'item_id' => 'shelf', 'qty_per_unit' => 1, 'uom' => 'each' ),
			array( 'item_id' => 'board', 'qty_per_unit' => 1, 'uom' => 'sheet' ),
		), self::made( $rows, $stored, $why ), 'what a row does not show of an entry stays with it; an empty unit is the item\'s own' );
		$this->assertSame( array(), $why );
		$this->assertSame( array( $stored[0], $stored[2] ), self::made( ZDZ_Item_Form::open_made( $stored )['rows'], $stored, $why, array( '1' ) ), 'ticked to go' );
		foreach ( array( array( 'item_id' => 'board', 'qty' => '' ), array( 'item_id' => 'board', 'qty' => '0' ), array( 'item_id' => 'board', 'qty' => 'two' ), array( 'item_id' => '', 'qty' => '3' ) ) as $bad ) {
			self::made( array( $bad ), array(), $why );
			$this->assertCount( 1, $why, json_encode( $bad ) );
		}
		$this->assertSame( array(), self::made( 'text', array(), $why ) );
		$this->assertSame( $stored, self::made( null, $stored, $why ), 'no rows sent at all: nothing was taken out' );
	}

	/** A row that was opened on an entry that is no longer in its place is a new row, and never takes on another entry's rest. */
	public function test_a_row_of_an_entry_that_moved(): void {
		$now = array( array( 'item_id' => 'tape', 'qty_per_unit' => 1, 'uom' => 'roll', 'waste' => 0.5 ) );
		$this->assertSame( array( array( 'item_id' => 'board', 'qty_per_unit' => 2, 'uom' => 'sheet' ) ), self::made( array( array( 'was' => '0:board', 'item_id' => 'board', 'qty' => '2', 'uom' => 'sheet' ) ), $now, $why ) );
	}

	public function test_the_numbers_of_a_price(): void {
		$stored = array( 'axis' => 'qty', 'tiers' => array( array( 'up_to' => 5, 'amount' => 30, 'label' => 'few' ), array( 'up_to' => null, 'amount' => 20 ) ) );
		$rows   = ZDZ_Item_Form::open_price( $stored )['steps'];
		$rows[] = array( 'was' => '', 'up_to' => '2', 'amount' => '40' );
		$got    = self::price( array( 'box' => array( 'min' => '15' ), 'step' => $rows ), $stored, $why );
		$this->assertSame( array(), $why );
		$this->assertSame( array( array( 'up_to' => 2, 'amount' => 40 ), array( 'up_to' => 5, 'amount' => 30, 'label' => 'few' ), array( 'up_to' => null, 'amount' => 20 ) ), $got['tiers'], 'the lowest step first, or it would never be reached' );
		$this->assertSame( 15, $got['min'] );
		$rows[] = array( 'was' => '', 'up_to' => '', 'amount' => '10' );
		self::price( array( 'step' => $rows ), $stored, $why );
		$this->assertStringContainsString( 'Only one step can be open', $why[0] );
		self::price( array( 'step' => array( array( 'up_to' => '5', 'amount' => '' ) ) ), array(), $why );
		$this->assertCount( 1, $why );
		$this->assertSame( array( 'markup' => 2 ), self::price( array( 'row' => array( array( 'was' => '', 'name' => 'markup', 'kind' => 'number', 'value' => '2' ) ) ), array(), $why ) );
		$odd = array( 'tiers' => array( array( 'up_to' => 'some', 'amount' => 1 ) ) );
		$this->assertSame( $odd, self::price( array( 'step' => array( array( 'up_to' => '5', 'amount' => '1' ) ), 'row' => array() ), $odd, $why ), 'steps that cannot be shown have no rows, and stay' );
	}

	/** A business that writes 2,5 types 2,5. */
	public function test_a_decimal_comma(): void {
		$GLOBALS['zdz_test_options'] = array( ZDZ_Business_Profile::OPTION => array( 'locale' => array( 'number_format' => '1.234,56' ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( '2,5', ZDZ_Item_Form::show( 2.5 ) );
		$this->assertSame( 2.5, ZDZ_Item_Form::number( '2,5' ) );
		$stored = array( 'unit_cost' => 2.5 );
		$this->assertSame( $stored, self::facts( self::untouched( ZDZ_Item_Form::open_facts( $stored ) ), $stored ) );
	}

	/* ── words ────────────────────────────────────────────────────────── */

	public function test_a_price_in_words(): void {
		$this->assertSame( 'Rate 25 · Never less than 25 · Usually not more than 40', ZDZ_Item_Form::said( array( 'rate' => 25, 'min' => 25, 'max' => 40 ) ) );
		$this->assertSame( 'The steps go by qty · up to 5: 30, above: 20', ZDZ_Item_Form::said( array( 'axis' => 'qty', 'tiers' => array( array( 'up_to' => 5, 'amount' => 30 ), array( 'up_to' => null, 'amount' => 20 ) ) ) ) );
		$this->assertSame( 'markup 2 · variants', ZDZ_Item_Form::said( array( 'markup' => 2, 'variants' => array( array( 'sku' => 'A' ) ) ) ) );
	}

	public function test_an_alias_keeps_its_own_way_of_matching(): void {
		$stored = array( 'shelf', array( 'value' => 'ab', 'match_mode' => 'exact' ) );
		$this->assertSame( array( array( 'value' => 'ab', 'match_mode' => 'exact' ), 'board' ), ZDZ_Item_Form::close_aliases( "ab\r\n\r\n board ", $stored ) );
	}
}
