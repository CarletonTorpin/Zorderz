<?php
/**
 * The catalog out of an Identity Pack (ZDZ_Item_Pack): what the preview says is what the tables hold afterwards, a field the
 * pack does not name stays, and taking the pack back leaves the catalog as it was.
 *
 * @package Zorderz\Tests
 */

final class StatementsCatalogPackTest extends ZDZ_Database_Case {

	const PACK = <<<'YAML'
subtypes:
  - { id: test-home, name: "Home & hall" }
  - { id: test-visits, name: Visits, type: service }
  - { id: test-odd, type: neither }
items:
  - id: test-lamp
    name: Test lamp
    subtype: test-home
    words: [bedside lamp, night lamp]
    not_words: [lamp shade]
    unit: [lamp, lamps]
    counted: true
    priority: 70
    facts: { brand: Example Brand, on_job: [{ says: [pond], is: test-pond-lamp }] }
  - name: Test pond lamp
    made_of: [{ item: test-bulb, qty: 2 }]
  - id: test-visit
    name: Test visit
    type: service
    subtype: test-visits
    colour: red
  - id: test-shelf
    words: [rack]
    facts: { cost: 12, brand: Other Brand }
  - id: test-nameless
YAML;

	public function set_up() {
		parent::set_up();
		ZDZ_Item_Engine::save_item( array( 'id' => 'test-shelf', 'display_name' => 'Test shelf', 'subtype' => 'test-home', 'subtype_label' => 'At home', 'aliases' => array( 'shelf' ), 'countable' => true, 'attributes' => array( 'fragile' => true ) ) );
	}

	public function tear_down() {
		ZDZ_Item_Engine::flush();
		parent::tear_down();
	}

	private static function files(): array {
		return array( 'catalog' => ZDZ_Identity_Pack::parse_yaml( self::PACK ) );
	}

	private static function labels(): array {
		return array_intersect_key( array_column( ZDZ_Item_Engine::subtypes(), 'label', 'slug' ), array( 'test-home' => 1, 'test-visits' => 1 ) );
	}

	public function test_it_comes_and_goes(): void {
		$before = ZDZ_Item_Engine::get( 'test-shelf' );
		$rows   = ZDZ_Item_Pack::preview( self::files() );
		$to     = array_column( $rows, 'to', 'path' );
		$this->assertSame( 'Test lamp · product · test-home · bedside lamp, night lamp · counted', $to['items.test-lamp'] );
		$this->assertSame( array( 'Home & hall (product)', '["rack"]' ), array( $to['subtypes.test-home'], $to['items.test-shelf.words'] ) );
		$refused = array_column( array_filter( $rows, static function ( $r ) { return 'refused' === ( $r['kind'] ?? '' ); } ), 'why', 'path' );
		$this->assertSame( array( 'subtypes.test-odd', 'items.test-visit.colour', 'items.test-shelf.facts', 'items.test-nameless' ), array_keys( $refused ) );
		$this->assertStringContainsString( 'costs.yml', $refused['items.test-shelf.facts'] );

		$kept = ZDZ_Item_Pack::snapshot( self::files() );
		$this->assertStringContainsString( '4 items', ZDZ_Item_Pack::apply( self::files() )[0] );
		$lamp = ZDZ_Item_Engine::get( 'test-lamp' );
		$this->assertSame( array( 'lamp', 'lamps', true, 70, array( 'lamp shade' ) ), array( $lamp['unit_noun_singular'], $lamp['unit_noun_plural'], $lamp['countable'], $lamp['match_priority'], $lamp['negative_aliases'] ) );
		$this->assertSame( array( array( 'says' => array( 'pond' ), 'is' => 'test-pond-lamp' ) ), ZCC_Job_Rules::of( $lamp ) );
		$this->assertSame( array( array( 'item_id' => 'test-bulb', 'qty_per_unit' => 2, 'uom' => 'each' ) ), ZDZ_Item_Engine::get( 'test-pond-lamp' )['consumes'] );
		$shelf = ZDZ_Item_Engine::get( 'test-shelf' );
		$this->assertSame( array( 'Test shelf', true, array( 'fragile' => true, 'brand' => 'Other Brand' ), array( 'rack' ) ), array( $shelf['display_name'], $shelf['countable'], $shelf['attributes'], $shelf['aliases'] ), 'what the pack does not name stays' );
		$this->assertEquals( array( 'test-home' => 'Home & hall', 'test-visits' => 'Visits' ), self::labels() );
		$this->assertSame( array( 'refused' ), array_values( array_unique( array_map( static function ( $r ) { return $r['kind'] ?? 'change'; }, ZDZ_Item_Pack::preview( self::files() ) ) ) ), 'a second time there is nothing to do' );

		ZDZ_Item_Engine::save_item( array( 'display_name' => 'Test visit, long' ) + ZDZ_Item_Engine::get( 'test-visit' ) );
		$this->assertSame( array( 'Changed since, so left as they are: test-visit.' ), ZDZ_Item_Pack::restore( $kept ) );
		$this->assertSame( array( $before, null, null ), array( ZDZ_Item_Engine::get( 'test-shelf' ), ZDZ_Item_Engine::get( 'test-lamp' ), ZDZ_Item_Engine::get( 'test-pond-lamp' ) ) );
		$this->assertSame( 'At home', self::labels()['test-home'] );
	}

	public function test_a_pack_without_items_touches_nothing(): void {
		foreach ( array( array(), array( 'items' => '' ), array( 'vocabulary' => array() ) ) as $cat ) {
			$this->assertSame( array( array(), array() ), array( ZDZ_Item_Pack::preview( array( 'catalog' => $cat ) ), ZDZ_Item_Pack::apply( array( 'catalog' => $cat ) ) ) );
		}
		$this->assertSame( 'refused', ZDZ_Item_Pack::preview( array( 'catalog' => array( 'items' => 'lamps' ) ) )[0]['kind'] );
	}
}
