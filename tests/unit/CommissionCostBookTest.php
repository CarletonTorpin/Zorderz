<?php
/**
 * The cost book: what can be typed and what is refused, what each kind of cost comes to, its history, the file it goes out
 * and comes in by, and the costs an Identity Pack brings and takes back.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-csv.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-cost-file.php';

final class CommissionCostBookTest extends TestCase {

	protected function setUp(): void {
		ZCC_Test_World::set_up();
		$GLOBALS['zdz_test_options']['zcc_cost_book'] = array_intersect_key( $GLOBALS['zdz_test_options']['zcc_cost_book'], array( 'widget-a' => 1 ) );
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$this->catalog( $GLOBALS['zcc_test_catalog'] );
	}

	protected function tearDown(): void {
		$this->catalog( null );
		ZCC_Test_World::tear_down();
	}

	/** The Item Engine answers with these items too (ZDZ_Item_Engine::all()). */
	private function catalog( ?array $items ): void {
		foreach ( (array) $items as $id => $it ) {
			$items[ $id ] = $it + array( 'type' => 'product', 'active' => true, 'negative_aliases' => array(), 'match_priority' => 0, 'countable' => true, 'sellable' => 'standalone', 'parent_item_id' => '' );
		}
		$cache = new ReflectionProperty( 'ZDZ_Item_Engine', 'items_cache' );
		$cache->setAccessible( true );
		$cache->setValue( null, $items );
	}

	/** The rows written into the history: [ item, how, was, now ] each. */
	private static function log(): array {
		$out = array();
		foreach ( $GLOBALS['wpdb']->written as $w ) {
			if ( 'insert' === $w[0] && 'wp_zcc_cost_log' === $w[1] ) {
				$out[] = array( $w[2]['item_id'], $w[2]['how'], $w[2]['was_json'], $w[2]['now_json'] );
			}
		}
		return $out;
	}

	private static function save( string $item, array $in ): string {
		$r = ZCC_Cost_Book::save( $item, $in, 9 );
		return $r['ok'] ? 'saved' : $r['error'];
	}

	public function test_each_kind_of_cost_comes_to_what_it_says(): void {
		$this->assertSame( 'saved', self::save( 'widget-a', array( 'kind' => 'each', 'cost' => '12.505' ) ) );
		$this->assertSame( 37.53, ZCC_Cost_Book::resolve_cost_detailed( 'widget-a', 3, 900 )['cost'], '12.51 three times' );
		$this->assertSame( 'saved', self::save( 'widget-b', array( 'kind' => 'percent', 'percent' => '40' ) ) );
		$this->assertSame( 360.0, ZCC_Cost_Book::resolve_cost_detailed( 'widget-b', 3, 900 )['cost'], '40% of 900' );
		$this->assertSame( 'saved', self::save( 'gadget', array( 'kind' => 'formula', 'formula' => 'width_in * height_in * cost', 'cost' => '0.03', 'w' => '20', 'h' => '10.5' ) ) );
		$this->assertSame( 20.16, ZCC_Cost_Book::resolve_cost_detailed( 'gadget', 2, 900, array( 'w' => 24, 'h' => 14 ) )['cost'], '24 x 14 x 0.03 is 10.08, twice' );
		$r = ZCC_Cost_Book::resolve_cost_detailed( 'gadget', 2, 900 );
		$this->assertSame( array( 12.6, true ), array( $r['cost'], $r['assumed'] ), '20 x 10.5 x 0.03 is 6.30, twice' );
		$this->assertSame( array( '$12.51 each', '40% of what is billed', 'width_in * height_in * cost, with cost = 0.03; usual size 20 x 10.5 in' ), array_map( array( 'ZCC_Cost_Book', 'words' ), array_values( array_replace( array( 'widget-a' => null, 'widget-b' => null, 'gadget' => null ), ZCC_Cost_Book::entries() ) ) ) );
	}

	public function test_a_cost_that_is_switched_off_is_not_charged_and_a_person_is_told(): void {
		self::save( 'widget-a', array( 'kind' => 'each', 'cost' => '100', 'off' => true ) );
		$billing = ZCC_FreshBooks::$client;
		$billing->put( ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'date_paid' => '2026-01-10', 'lines' => array( array( 'Widget A (AL)', '', 2, 1000 ) ) ) ) );
		$calc = ZCC_Test_World::commission( ZCC_Test_World::ALEX, '2026-01-01', '2026-01-31' );
		$this->assertSame( array( 0.0, 100.0 ), array( $calc['summary']['total_cogs'], $calc['summary']['total_commission'] ) );
		$this->assertStringContainsString( 'switched off', implode( ' ', array_column( $calc['flags'], 'reason' ) ) );
		$this->assertNull( ZCC_Cost_Book::resolve_cost_of_parts( array( 'widget-a' => 1 ) ) );
		$this->assertSame( '$100.00 each (switched off)', ZCC_Cost_Book::words( ZCC_Cost_Book::entries()['widget-a'] ) );
	}

	/** @dataProvider wrong */
	public function test_what_cannot_be_used_is_refused_and_nothing_changes( string $item, array $in, string $says ): void {
		$GLOBALS['zcc_test_catalog']['widget-b']['attributes']['non_commissionable'] = true;
		$was = ZCC_Cost_Book::entries();
		$this->assertStringContainsString( $says, self::save( $item, $in ) );
		$this->assertSame( array( $was, array() ), array( ZCC_Cost_Book::entries(), self::log() ) );
	}

	public function wrong(): array {
		$f = static function ( string $formula, array $more = array() ): array { return array( 'gadget', array( 'kind' => 'formula', 'formula' => $formula ) + $more ); };
		return array(
			'no such item'            => array( 'nothing', array( 'kind' => 'each', 'cost' => '1' ), 'no catalog item' ),
			'not commissionable'      => array( 'widget-b', array( 'kind' => 'each', 'cost' => '1' ), 'takes no cost' ),
			'no kind'                 => array( 'gadget', array( 'cost' => '1' ), 'Choose how' ),
			'below nothing'           => array( 'gadget', array( 'kind' => 'each', 'cost' => '-1' ), 'from 0 up' ),
			'nothing typed'           => array( 'gadget', array( 'kind' => 'each', 'cost' => '' ), 'from 0 up' ),
			'more than the whole'     => array( 'gadget', array( 'kind' => 'percent', 'percent' => '101' ), '100 at most' ),
			'no share'                => array( 'gadget', array( 'kind' => 'percent', 'percent' => '0' ), 'above 0' ),
			'no formula'              => array_merge( $f( '' ), array( 'Write the formula' ) ),
			'a word it cannot know'   => array_merge( $f( 'width_in * price' ), array( '"price"' ) ),
			'a sign without a number' => array_merge( $f( 'width_in * ' ), array( 'cannot be read' ) ),
			'two numbers and no sign' => array_merge( $f( 'width_in height_in' ), array( 'cannot be read' ) ),
			'a bracket left open'     => array_merge( $f( '(width_in * 2' ), array( 'cannot be read' ) ),
			'a decimal comma'         => array_merge( $f( 'width_in * 0,03' ), array( 'cannot be read' ) ),
			'comes to nothing'        => array_merge( $f( 'width_in * 0' ), array( 'comes to nothing' ) ),
			'cost without a number'   => array_merge( $f( 'width_in * cost' ), array( 'say what number' ) ),
			'half a size'             => array_merge( $f( 'width_in * height_in', array( 'w' => '10' ) ), array( 'two numbers above 0' ) ),
			'a size nobody asks for'  => array_merge( $f( 'quantity * 2', array( 'w' => '10', 'h' => '10' ) ), array( 'does not go by a size' ) ),
		);
	}

	public function test_formulas_that_can_be_used(): void {
		foreach ( array( '12.5', '( width_in + 2 ) * ( height_in + 2 ) * .03', 'width_in*height_in/144*cost', 'quantity * 2 + 1' ) as $f ) {
			$this->assertArrayHasKey( 'entry', ZCC_Cost_Book::check( array( 'attributes' => array() ), array( 'kind' => 'formula', 'formula' => $f, 'cost' => '1.5' ) ), $f );
		}
	}

	public function test_every_change_is_in_the_history_and_the_same_again_is_none(): void {
		self::save( 'widget-a', array( 'kind' => 'each', 'cost' => '100.00' ) );
		$this->assertSame( array(), self::log(), 'it cost 100 before' );
		self::save( 'widget-a', array( 'kind' => 'each', 'cost' => '110', 'source' => " Spring   list\n" ) );
		$this->assertSame( array( 'ok' => true ), ZCC_Cost_Book::remove( 'widget-a', 9 ) );
		$this->assertFalse( ZCC_Cost_Book::remove( 'widget-a', 9 )['ok'] );
		$this->assertSame( array(
			array( 'widget-a', 'screen', '{"cost_type":"per_unit","cost":100}', '{"cost_type":"per_unit","cost":110,"source":"Spring list"}' ),
			array( 'widget-a', 'screen', '{"cost_type":"per_unit","cost":110,"source":"Spring list"}', null ),
		), self::log() );
		$this->assertSame( array(), ZCC_Cost_Book::entries() );
	}

	/* ── the file ── */

	public function test_the_file_out_and_back_changes_nothing(): void {
		self::save( 'widget-b', array( 'kind' => 'formula', 'formula' => 'width_in * height_in * cost', 'cost' => '0.031', 'w' => '20', 'h' => '10.5', 'source' => '=1+1, "spring"' ) );
		$csv = ZCC_Cost_File::csv();
		$this->assertStringContainsString( '"gadget","Gadget","","","","","","","",""', $csv, 'an item without a cost is there to be filled in' );
		$this->assertStringContainsString( '"\'=1+1, ""spring"""', $csv, 'no formula of a spreadsheet' );
		$r = ZCC_Cost_File::read( $csv );
		$this->assertSame( array( array(), array(), 2, 1 ), array( $r['changes'], $r['errors'], $r['same'], $r['empty'] ) );
	}

	public function test_a_file_that_was_filled_in(): void {
		$r = ZCC_Cost_File::read( "item;cost;percent;formula;in_use;source\nwidget-a;110;;;;\nWidget B;;35 %;;no;Spring list\ngadget;;;width_in * height_in * 0.03;;\n;5;;;;\nwidget-a;1;;;;\nnothing;1;;;;\n" );
		$this->assertSame( array(
			'widget-a' => array( 'cost_type' => 'per_unit', 'cost' => 110.0 ),
			'widget-b' => array( 'cost_type' => 'percent_of_billed', 'cost_percent' => 35.0, 'source' => 'Spring list', 'off' => true ),
			'gadget'   => array( 'cost_type' => 'formula', 'cost_formula' => 'width_in * height_in * 0.03' ),
		), $r['changes'] );
		$this->assertSame( array( 'Row 6, widget-a: It is in the file twice.', 'Row 7, nothing: There is no catalog item with that id.' ), $r['errors'] );
		$this->assertSame( array( 'widget-a' ), array_keys( ZCC_Cost_Book::entries() ), 'nothing is written by reading' );
		$this->assertSame( 3, ZCC_Cost_Book::write( $r['changes'], 9, 'file' ) );
		$this->assertSame( array( 'file', 'file', 'file' ), array_column( self::log(), 1 ) );
	}

	public function test_a_file_with_decimal_commas_and_one_that_is_none(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'number_format' => '1.234,56', 'currency_sign' => '€' ) );
		ZDZ_Business_Profile::flush();
		$r = ZCC_Cost_File::read( "item;cost\ngadget;12,50\nwidget-b;a lot\n" );
		$this->assertSame( 12.5, $r['changes']['gadget']['cost'] );
		$this->assertStringContainsString( '"a lot" is not a number', $r['errors'][0] );
		ZCC_Cost_Book::write( $r['changes'], 9, 'file' );
		$this->assertStringContainsString( '"each","12,5"', ZCC_Cost_File::csv() );
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
		$this->assertStringContainsString( 'name the columns', ZCC_Cost_File::read( "a,b\n1,2" )['errors'][0] );
		$this->assertStringContainsString( 'not UTF-8', ZCC_Cost_File::read( "item\n\xff" )['errors'][0] );
	}

	/* ── an Identity Pack ── */

	public function test_a_pack_brings_costs_and_taking_it_back_leaves_what_changed_since(): void {
		$files = array(
			'costs'   => ZDZ_Identity_Pack::parse_yaml( "cost_book:\n  - { item: widget-a, cost: 90, source: \"Example supplier, spring list\" }\n  - { item: widget-b, percent: 40 }\n  - { item: new-thing, formula: width_in * height_in * cost, cost: 0.03, usual_size: [24, 14] }\n  - { item: gadget, cost: 5, in_use: false }\n  - { item: nowhere, cost: 5 }\n  - { item: gadget, cost: 6 }\n  - { item: widget-b, price: 6 }\n" ),
			'catalog' => array( 'items' => array( array( 'id' => 'new-thing', 'name' => 'New thing' ) ) ),
		);
		$rows = ZCC_Cost_File::pack_preview( $files );
		$this->assertSame( array( 'cost_book.widget-a', '$100.00 each', '$90.00 each' ), array( $rows[0]['path'], $rows[0]['from'], $rows[0]['to'] ) );
		$this->assertSame( array( 'width_in * height_in * cost, with cost = 0.03; usual size 24 x 14 in', '$5.00 each (switched off)' ), array( $rows[2]['to'], $rows[3]['to'] ) );
		$this->assertSame( array( 'cost_book.nowhere', 'cost_book.gadget', 'cost_book.widget-b' ), array_column( array_slice( $rows, 4 ), 'path' ) );
		$this->assertSame( array( 'refused' ), array_values( array_unique( array_column( array_slice( $rows, 4 ), 'kind' ) ) ) );

		$kept = ZCC_Cost_File::pack_snapshot( $files );
		$this->assertStringContainsString( '4 costs', ZCC_Cost_File::pack_apply( $files )[0] );
		$this->assertSame( 180.0, ZCC_Cost_Book::resolve_cost_detailed( 'widget-a', 2, 900 )['cost'] );
		self::save( 'widget-b', array( 'kind' => 'percent', 'percent' => '45' ) );
		$this->assertStringContainsString( 'widget-b', ZCC_Cost_File::pack_restore( $kept )[0] );
		$this->assertSame( array( 'widget-a', 'widget-b' ), array_keys( ZCC_Cost_Book::entries() ) );
		$this->assertSame( array( 100, 45.0 ), array( ZCC_Cost_Book::entries()['widget-a']['cost'], ZCC_Cost_Book::entries()['widget-b']['cost_percent'] ) );
		$this->assertSame( array(), ZCC_Cost_File::pack_preview( array( 'costs' => null, 'catalog' => array( 'items' => array() ) ) ) );
	}

	/** The size a line says, in inches: 25.4 mm are one inch. */
	public function test_sizes_with_the_unit_at_the_end(): void {
		$in = static function ( string $t ): array { return array_map( static function ( $s ) { return array( round( $s[0], 2 ), round( $s[1], 2 ) ); }, ZCC_Line_Size::in_text( $t ) ); };
		foreach ( array( 'Panel 254 x 127 cm', '254x127cm', '3 x 254x127 cm', '2 x 254 x 127 cm', '254 cm x 127 cm', '2540 mm x 1270 mm', '2540 x 1270 mm' ) as $t ) {
			$this->assertSame( array( array( 100.0, 50.0 ) ), $in( $t ), $t );
		}
		$this->assertSame( array( array( 24.0, 14.5 ) ), $in( '24 x 14 1/2' ) );
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'number_format' => '1.234,56', 'units' => 'metric' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( array( 10.0, 20.0 ) ), $in( 'Panel 25,4 x 50,8 cm, white' ) );
		$this->assertSame( array(), $in( 'Panel 25 x 50' ), 'centimetres or millimetres: nobody knows' );
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
	}

	public function test_a_usual_size_in_centimetres(): void {
		$r = ZCC_Cost_File::pack_read( array( 'costs' => array( 'cost_book' => array( array( 'item' => 'gadget', 'formula' => 'width_in * height_in * 0.03', 'usual_size' => '254 x 127 cm' ), array( 'item' => 'widget-a', 'formula' => 'width_in * 1', 'usual_size' => 'large' ) ) ) ) );
		$this->assertSame( array( 100.0, 50.0 ), array( $r['changes']['gadget']['cost_width_in'], $r['changes']['gadget']['cost_height_in'] ) );
		$this->assertSame( array( 'cost_book.widget-a' ), array_column( $r['refused'], 'path' ) );
	}
}
