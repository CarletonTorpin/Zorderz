<?php
/**
 * The Item Engine's page as an administrator uses it: its forms are printed, posted as a browser posts them, and what the
 * database holds afterwards is compared with what it held before.
 *
 * @package Zorderz\Tests
 */

final class StatementsItemFormTest extends ZDZ_Database_Case {

	const ITEM = array(
		'id' => 'test-shelf', 'display_name' => 'Test "Shelf" & more', 'aliases' => array( 'test shelf', array( 'value' => 'ts', 'match_mode' => 'exact' ) ), 'negative_aliases' => array( 'bookshelf' ),
		'unit_noun_singular' => 'shelf', 'unit_noun_plural' => 'shelves', 'match_priority' => 61, 'sort_order' => 7, 'countable' => true, 'rules' => array( 'one rule' ),
		'attributes'    => array( 'brand' => 'Example <b>', 'stock' => array( 'par' => 20, 'reorder_point' => '5', 'bin' => array( 'row' => 3 ) ), 'fragile' => false, 'work_roles' => array( 'saw', 'glue' ), 'dims' => array( 'w' => 12.5 ) ),
		'consumes'      => array( array( 'item_id' => 'test-board', 'qty_per_unit' => 2.5, 'uom' => 'sheet', 'waste' => 0.1 ), array( 'item_id' => 'subtype:glue', 'qty_per_unit' => 1 ), array( 'item_id' => 'gone-by-now', 'qty_per_unit' => 1, 'uom' => 'each' ) ),
		'external_refs' => array( 'billing' => 1001, 'crm' => array( 'a' => 1 ) ),
	);

	public function set_up() {
		parent::set_up();
		wp_set_current_user( $this->person( 'Alex Example', 'administrator' ) );
		$this->assertTrue( ZDZ_Item_Engine::save_item( array( 'id' => 'test-board', 'display_name' => 'Test Board', 'unit_noun_singular' => 'sheet' ) ) );
		$this->assertTrue( ZDZ_Item_Engine::save_item( self::ITEM ) );
	}

	public function tear_down() {
		$_GET  = array();
		$_POST = array();
		ZDZ_Item_Engine::flush();
		parent::tear_down();
	}

	/** The next request: what the page's class kept for the last one is gone. */
	private static function next_request(): void {
		foreach ( array( 'notices', 'draft' ) as $kept ) {
			$p = new ReflectionProperty( 'ZDZ_Item_Engine_Admin', $kept );
			$p->setAccessible( true );
			$p->setValue( null, array() );
		}
		ZDZ_Item_Engine::flush();
	}

	/** The page, with these words in its address. */
	private function page( array $query = array() ): string {
		self::next_request();
		$_GET = $query;
		ob_start();
		ZDZ_Item_Engine_Admin::render();
		return (string) ob_get_clean();
	}

	/** What a browser would post for one of the page's forms: name => value, in the order of the boxes. */
	private static function boxes( string $html, string $action ): array {
		$doc = new DOMDocument();
		@$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- names of newer elements
		$x    = new DOMXPath( $doc );
		$form = $x->query( '//form[.//input[@name="zdz_ie_action" and @value="' . $action . '"]]' )->item( 0 );
		$out  = array();
		foreach ( $x->query( './/input|.//textarea|.//select', $form ) as $b ) {
			$name = $b->getAttribute( 'name' );
			if ( '' === $name || ( 'checkbox' === $b->getAttribute( 'type' ) && ! $b->hasAttribute( 'checked' ) ) || 'submit' === $b->getAttribute( 'type' ) ) {
				continue;
			}
			if ( 'select' === $b->nodeName ) {
				$picked = $x->query( './/option[@selected]', $b );
				$value  = ( $picked->length ? $picked->item( 0 ) : $x->query( './/option', $b )->item( 0 ) )->getAttribute( 'value' );
			} else {
				$value = 'textarea' === $b->nodeName ? $b->textContent : $b->getAttribute( 'value' );
			}
			$out[ $name ] = $value;
		}
		return $out;
	}

	/** Post a form; where the browser is sent next. */
	private function post( array $boxes ): string {
		parse_str( implode( '&', array_map( static function ( $k, $v ) { return rawurlencode( $k ) . '=' . rawurlencode( $v ); }, array_keys( $boxes ), $boxes ) ), $post );
		$_POST    = wp_slash( $post );
		$_REQUEST = $_POST;
		$stop     = static function ( $to ) { throw new RuntimeException( $to ); };
		add_filter( 'wp_redirect', $stop );
		self::next_request();
		try {
			ZDZ_Item_Engine_Admin::handle_post();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop );
			$_POST    = array();
			$_REQUEST = array();
			ZDZ_Item_Engine::flush();
		}
		$this->fail( 'nothing was posted' );
	}

	private function row( string $table, string $id ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( $table ) . ' WHERE id = %s', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is one of two names in this file
		unset( $row['updated_at'], $row['created_at'] );
		return $row;
	}

	public function test_an_item_saved_untouched_is_what_it_was(): void {
		$was  = $this->row( 'zdz_items', 'test-shelf' );
		$html = $this->page( array( 'edit_item' => 'test-shelf' ) );
		$this->assertStringContainsString( 'Kept as it is, because a row cannot show it: stock, dims.', $html );
		$this->assertStringContainsString( 'subtype:glue', $html );
		$this->assertStringContainsString( 'gone-by-now (not among the products in use)', $html );
		$this->assertStringNotContainsString( 'Example <b>', $html );
		$boxes = self::boxes( $html, 'save_item' );
		$this->assertStringNotContainsString( 'edit_item', $this->post( $boxes ) );
		$this->assertSame( $was, $this->row( 'zdz_items', 'test-shelf' ), 'also the way an alias matches, and the place in the list' );
		$this->assertStringContainsString( 'Item saved.', $this->page() );
	}

	public function test_what_is_typed_is_what_stock_reads(): void {
		$boxes = self::boxes( $this->page( array( 'edit_item' => 'test-shelf' ) ), 'save_item' );
		$boxes['item[fact][box][stock.par]'] = '30';
		$boxes['item[made][0][qty]']         = '3';
		$boxes['item[made][1][item_id]']     = '';
		$boxes['item[made][1][qty]']         = '';
		$boxes['item[made][2][item_id]']     = '@self';
		$boxes['item[made][2][qty]']         = '1';
		$this->post( $boxes );
		$it = ZDZ_Item_Engine::get( 'test-shelf' );
		$this->assertSame( array( 'bin' => array( 'row' => 3 ), 'reorder_point' => '5', 'par' => 30 ), $it['attributes']['stock'] );
		$this->assertSame( array( 'test-board' => 6.0, 'test-shelf' => 2.0 ), array_column( ZSTOCK_Catalog::resolve_consumption( 'Test shelf', 2 ), 'quantity', 'item_id' ) );
		$this->assertCount( 3, $it['consumes'], 'the group it cannot show is still there' );
	}

	public function test_what_cannot_be_saved_is_shown_again(): void {
		$was   = $this->row( 'zdz_items', 'test-shelf' );
		$boxes = self::boxes( $this->page( array( 'edit_item' => 'test-shelf' ) ), 'save_item' );
		$boxes['item[fact][box][unit_cost]'] = 'about four';
		$boxes['item[display_name]']         = 'A new name';
		$to = $this->post( $boxes );
		$this->assertStringContainsString( 'edit_item=test-shelf', $to );
		$this->assertStringContainsString( '#item-form', $to );
		$this->assertSame( $was, $this->row( 'zdz_items', 'test-shelf' ), 'nothing of it was saved' );
		$html = $this->page( array( 'edit_item' => 'test-shelf' ) );
		$this->assertStringContainsString( 'about four&quot; is not a number', str_replace( '&#8220;', '&quot;', $html ) );
		$again = self::boxes( $html, 'save_item' );
		$this->assertSame( array( 'about four', 'A new name' ), array( $again['item[fact][box][unit_cost]'], $again['item[display_name]'] ) );
		$this->assertStringNotContainsString( 'about four', $this->page( array( 'edit_item' => 'test-shelf' ) ), 'once' );
		$again['item[fact][box][unit_cost]'] = '4';
		$this->post( $again );
		$it = ZDZ_Item_Engine::get( 'test-shelf' );
		$this->assertSame( array( 'A new name', 4 ), array( $it['display_name'], $it['attributes']['unit_cost'] ) );
	}

	public function test_somebody_else_was_there_first(): void {
		$boxes = self::boxes( $this->page( array( 'edit_item' => 'test-shelf' ) ), 'save_item' );
		$it    = ZDZ_Item_Engine::get( 'test-shelf' );
		$it['attributes']['brand'] = 'Another';
		ZDZ_Item_Engine::save_item( $it );
		$boxes['item[display_name]'] = 'Mine';
		$this->post( $boxes );
		$this->assertSame( array( 'Another', self::ITEM['display_name'] ), array( ZDZ_Item_Engine::get( 'test-shelf' )['attributes']['brand'], ZDZ_Item_Engine::get( 'test-shelf' )['display_name'] ) );
		$html = $this->page( array( 'edit_item' => 'test-shelf' ) );
		$this->assertStringContainsString( 'Somebody changed it while you had it open', $html );
		$this->post( self::boxes( $html, 'save_item' ) );
		$this->assertSame( 'Mine', ZDZ_Item_Engine::get( 'test-shelf' )['display_name'], 'saved again on purpose' );
	}

	public function test_a_new_item_does_not_take_the_place_of_another(): void {
		$boxes = self::boxes( $this->page(), 'save_item' );
		$boxes['item[display_name]'] = 'Test Board';
		$this->post( $boxes );
		$this->assertSame( 'sheet', ZDZ_Item_Engine::get( 'test-board' )['unit_noun_singular'] );
		$this->assertStringContainsString( 'There is already one with the id test-board', $this->page() );
		$boxes['item[id]'] = 'test-board-2';
		$this->post( $boxes );
		$this->assertSame( array( array(), array(), array() ), array( ZDZ_Item_Engine::get( 'test-board-2' )['attributes'], ZDZ_Item_Engine::get( 'test-board-2' )['consumes'], ZDZ_Item_Engine::get( 'test-board-2' )['external_refs'] ) );
		unset( $boxes['item[whole]'] );
		$boxes['item[id]'] = 'test-board-3';
		$this->post( $boxes );
		$this->assertNull( ZDZ_Item_Engine::get( 'test-board-3' ), 'a form of which a part is missing' );
	}

	public function test_a_price(): void {
		$scheme = array( 'id' => 'test-steps', 'name' => 'Test steps', 'method' => 'tiered', 'currency' => 'EUR', 'cloned_from' => 'test-old', 'params' => array( 'axis' => 'qty', 'tiers' => array( array( 'up_to' => 5, 'amount' => 30.5 ), array( 'up_to' => null, 'amount' => 20 ) ), 'zones' => array( 'a' => 1 ) ) );
		$this->assertTrue( ZDZ_Item_Engine::save_scheme( $scheme ) );
		$was   = $this->row( 'zdz_pricing_schemes', 'test-steps' );
		$html  = $this->page( array( 'edit_scheme' => 'test-steps' ) );
		$this->assertStringContainsString( 'up to 5: 30.5, above: 20', $html );
		$boxes = self::boxes( $html, 'save_scheme' );
		$this->post( $boxes );
		$this->assertSame( $was, $this->row( 'zdz_pricing_schemes', 'test-steps' ), 'also the currency and what it was cloned from, which have no box' );
		$boxes['scheme[price][step][2][up_to]']  = '2';
		$boxes['scheme[price][step][2][amount]'] = '40';
		$this->post( $boxes );
		$this->assertSame( array( 40.0, 30.5, 20.0 ), array_map( static function ( $n ) { return ZDZ_Item_Engine::resolve_price( 'test-steps', array( 'qty' => $n ) )['amount']; }, array( 1, 4, 9 ) ) );
		$boxes = self::boxes( $this->page(), 'save_scheme' );
		$boxes['scheme[name]']                  = 'Test markup';
		$boxes['scheme[method]']                = 'formula';
		$boxes['scheme[expression]']            = 'cost * markup';
		$boxes['scheme[price][row][0][name]']   = 'markup';
		$boxes['scheme[price][row][0][value]']  = '1.5';
		$this->post( $boxes );
		$this->assertSame( 15.0, ZDZ_Item_Engine::resolve_price( 'test-markup', array( 'cost' => 10 ) )['amount'] );
	}
}
