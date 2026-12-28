<?php
/**
 * ZDZ_Price_Book: the priced catalog over the Item Engine, filled by an Identity Pack.
 *
 *   - Ships empty: an empty book answers null / [] / '' everywhere, and match_line() prices nothing.
 *   - Costs never leave the server for anyone below the admin rung (and never for Privacy View or an unknown role);
 *     the catalog the Item Engine publishes holds no cost at all.
 *   - match_line() reads a line's name, sub-line and size with the family's own vocabulary: family detection, vetoes,
 *     selectors with fallbacks, forced pairs, assumed sizes, two named choices, and the smallest covering variant.
 *   - The Item Engine's grid method prices a variant by SKU or by size.
 *   - The pack's catalog, pricing and costs files preview, apply and revert through the Identity Pack.
 *   - Every state of the book is kept once, with what changed; an earlier one comes back whole, and that can be undone.
 *
 * Made-up data: a made-up "Example" product family with round numbers.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/zdz-pb-no-content' );
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-pb-no-theme'; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
}
if ( ! function_exists( 'wp_roles' ) ) {
	function wp_roles() { return (object) array( 'role_names' => array() ); }
}

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-item-engine.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-privacy-view.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-price-book.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-price-book-versions.php';

/** Just enough of $wpdb for the Item Engine's two tables, in memory. */
final class ZDZ_Test_Pv_Wpdb {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $insert_id  = 0;
	public $t          = array( 'wp_zdz_items' => array(), 'wp_zdz_pricing_schemes' => array() );
	public function prepare( $q, ...$args ) {
		$args = ( 1 === count( $args ) && is_array( $args[0] ) ) ? $args[0] : $args;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$args ) {
			$v = array_shift( $args );
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $q );
	}
	public function get_charset_collate() { return ''; }
	public function query( $q ) { return true; }
	public function suppress_errors( $s = true ) { return false; }
	public function get_var( $q ) {
		if ( preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $q, $m ) ) {
			return isset( $this->t[ $m[1] ] ) ? $m[1] : null;
		}
		if ( preg_match( "/^SELECT id FROM `(\w+)` WHERE id = '(.*)'$/", $q, $m ) ) {
			return isset( $this->t[ $m[1] ][ stripslashes( $m[2] ) ] ) ? stripslashes( $m[2] ) : null;
		}
		if ( preg_match( '/^SELECT COUNT\(\*\) FROM `(\w+)`$/', $q, $m ) ) {
			return count( $this->t[ $m[1] ] ?? array() );
		}
		return null;
	}
	public function get_results( $q, $o = null ) {
		if ( preg_match( '/FROM `wp_zdz_price_book_versions` ORDER BY id DESC/', $q ) ) {
			return array_reverse( array_values( $this->t['wp_zdz_price_book_versions'] ?? array() ) );
		}
		return preg_match( '/^SELECT \* FROM `(\w+)`/', $q, $m ) ? array_values( $this->t[ $m[1] ] ?? array() ) : array();
	}
	public function get_row( $q, $o = null ) {
		if ( preg_match( '/FROM `wp_zdz_price_book_versions` (?:ORDER BY id DESC|WHERE id = (\d+))/', $q, $m ) ) {
			$v = $this->t['wp_zdz_price_book_versions'] ?? array();
			return isset( $m[1] ) ? ( $v[ $m[1] ] ?? null ) : ( $v ? end( $v ) : null );
		}
		if ( preg_match( "/^SELECT \* FROM `(\w+)` WHERE id = '(.*)'$/", $q, $m ) ) {
			return $this->t[ $m[1] ][ stripslashes( $m[2] ) ] ?? null;
		}
		return null;
	}
	public function get_col( $q ) { return array(); }
	public function insert( $table, $data ) {
		// A row with no id of its own gets the next number, as an auto-increment table gives it.
		$id                       = isset( $data['id'] ) ? (string) $data['id'] : (string) ( count( $this->t[ $table ] ?? array() ) + 1 );
		$this->t[ $table ][ $id ] = $data + ( 'wp_zdz_price_book_versions' === $table ? array( 'id' => $id ) : array() );
		$this->insert_id          = (int) $id;
		return 1;
	}
	public function update( $table, $data, $where ) {
		if ( ! isset( $this->t[ $table ][ (string) $where['id'] ] ) ) {
			return 0;
		}
		$this->t[ $table ][ (string) $where['id'] ] = array_merge( $this->t[ $table ][ (string) $where['id'] ], $data );
		return 1;
	}
	public function delete( $table, $where ) {
		$had = isset( $this->t[ $table ][ (string) $where['id'] ] );
		unset( $this->t[ $table ][ (string) $where['id'] ] );
		return $had ? 1 : 0;
	}
}

final class PriceBookTest extends TestCase {

	private $dir = '';

	/** A made-up family: plain and carved styles, a repaint service, a premium finish for one style, one part. */
	public static function pack_files() {
		$v = function ( $sku, array $attr, $w, $h, $label ) {
			return array( 'sku' => $sku, 'family' => 'example_shelves', 'kind' => 'repaint' === ( $attr['work'] ?? '' ) ? 'repaint' : 'unit', 'brand' => 'Example',
				'model' => $attr['style'] ?? 'repaint', 'label' => $label, 'line_item' => 'Example ' . ucfirst( $attr['style'] ?? 'repaint' ) . ' Shelf',
				'dims' => array( 'max_width_in' => $w, 'max_height_in' => $h ), 'attributes' => $attr, 'uom' => 'each' );
		};
		$catalog = array( 'price_book' => array(
			'families' => array( array(
				'key'     => 'example_shelves',
				'label'   => 'Example shelves',
				'brand'   => 'Example',
				'aliases' => array( 'example shelf' ),
				'prompt'  => "Write the style (plain or carved) and the size as W x H.",
				'match'   => array(
					'names'         => array( 'example' ),
					'generic_names' => array( 'single shelf' ),
					'other_brands'  => array( 'otherco' ),
					'skip'          => array( 'included at no charge' ),
					'flags'         => array( 'upcharge' => array( 'custom colour' ) ),
					'vetoes'        => array( array( 'field' => 'name', 'words' => array( 'repair', 'service' ), 'reason' => 'Not a shelf: priced by hand.' ) ),
					'not_in_book'   => array( 'floating' ),
					'kinds'         => array( array( 'when' => array( 'work' => 'repaint' ), 'kind' => 'repaint' ), array( 'when' => array(), 'kind' => 'unit' ) ),
					'selectors'     => array(
						array( 'key' => 'work', 'options' => array( 'repaint' => array( 'repaint' ) ), 'default' => 'new' ),
						array( 'key' => 'style', 'options' => array( 'plain' => array( 'plain' ), 'carved' => array( 'carved' ) ), 'default' => 'plain', 'applies_when' => array( 'work' => 'new' ), 'choice' => true ),
						array( 'key' => 'finish', 'options' => array( 'premium' => array( 'premium' ) ), 'default' => 'standard', 'fallback' => array( 'premium' => 'standard' ) ),
					),
					'pair'          => array( 'words' => array( 'pair', 'twin' ), 'doubled_when' => array( 'work' => 'new' ) ),
					'single'        => array( 'max_width' => 30, 'max_pair_width' => 60, 'applies_when' => array( 'work' => 'new' ) ),
					'size'          => array( 'default_width' => 20, 'default_height' => 40 ),
					'fit'           => array( 'order' => array( 'width', 'height' ) ),
					'notes'         => array(
						array( 'when' => array( 'named:style' => false, 'work' => 'new' ), 'text' => 'No style named: priced as plain.' ),
						array( 'when' => array( 'forced_pair' => true ), 'text' => 'A {w}" shelf is two units of {unit_width}".' ),
						array( 'when' => array( 'forced_pair' => true ), 'text' => 'Each is {leaf}" wide.' ),
						array( 'when' => array( 'from:finish' => 'premium' ), 'text' => 'No premium finish here: priced as standard.' ),
						array( 'when' => array( 'choice' => true ), 'text' => 'Both styles named: two options.' ),
						array( 'when' => array( 'size_assumed' => true ), 'text' => 'No size given: priced as the usual size.' ),
						array( 'when' => array( 'upcharge' => true ), 'text' => 'A custom colour is extra.' ),
						array( 'when' => array( 'other_brand' => true ), 'text' => 'The sub-line also names {other}; check.' ),
						array( 'when' => array( 'pair' => true, 'work' => 'repaint', 'priced' => true ), 'text' => 'A pair of repaints is two repaints.' ),
					),
					'labels'        => array( 'finish' => array( 'standard' => 'the standard finish' ) ),
					'reasons'       => array( 'no_fit:unit' => 'No shelf covers {w}" x {h}" in {finish} - price by hand.' ),
				),
			) ),
			'variants' => array(
				$v( 'EX-PL-20-40', array( 'work' => 'new', 'style' => 'plain', 'finish' => 'standard' ), 20, 40, 'Plain shelf 20 x 40' ),
				$v( 'EX-PL-20-60', array( 'work' => 'new', 'style' => 'plain', 'finish' => 'standard' ), 20, 60, 'Plain shelf 20 x 60' ),
				$v( 'EX-PL-30-60', array( 'work' => 'new', 'style' => 'plain', 'finish' => 'standard' ), 30, 60, 'Plain shelf 30 x 60' ),
				$v( 'EX-PLP-20-40', array( 'work' => 'new', 'style' => 'plain', 'finish' => 'premium' ), 20, 40, 'Plain shelf, premium finish' ),
				$v( 'EX-CV-20-40', array( 'work' => 'new', 'style' => 'carved', 'finish' => 'standard' ), 20, 40, 'Carved shelf 20 x 40' ),
				$v( 'EX-RP-20-40', array( 'work' => 'repaint', 'finish' => 'standard' ), 20, 40, 'Repaint 20 x 40' ),
				array( 'sku' => 'EX-PART-1', 'family' => 'example_shelves', 'kind' => 'part', 'label' => 'Bracket kit', 'uom' => 'each' ),
			),
		) );
		$pricing = array( 'price_book' => array(
			'version'  => 'example-1',
			'families' => array( array( 'key' => 'example_shelves', 'price_rules' => array( 'Plain shelf' => '100 each' ),
				'rules' => array( array( 'id' => 'example-free-repaint', 'kind' => 'entitlement', 'applies_to_kind' => 'repaint', 'text' => 'One repaint free within 100 days.', 'price' => 0, 'window_days' => 100, 'max_uses' => 1 ) ) ) ),
			'prices'   => array(
				array( 'sku' => 'EX-PL-20-40', 'price' => 100, 'double_price' => 190 ),
				array( 'sku' => 'EX-PL-20-60', 'price' => 120, 'double_price' => 230 ),
				array( 'sku' => 'EX-PL-30-60', 'price' => 140 ),
				array( 'sku' => 'EX-PLP-20-40', 'price' => 130 ),
				array( 'sku' => 'EX-CV-20-40', 'price' => 150, 'double_price' => 290 ),
				array( 'sku' => 'EX-RP-20-40', 'price' => 40 ),
			),
		) );
		$costs = array( 'price_book' => array(
			'families' => array( array( 'key' => 'example_shelves', 'source' => array( 'title' => 'Example supplier list' ) ) ),
			'costs'    => array(
				array( 'sku' => 'EX-PL-20-40', 'cost' => 50 ), array( 'sku' => 'EX-PL-20-60', 'cost' => 60 ), array( 'sku' => 'EX-PL-30-60', 'cost' => 70 ),
				array( 'sku' => 'EX-PLP-20-40', 'cost' => 65 ), array( 'sku' => 'EX-CV-20-40', 'cost' => 80 ), array( 'sku' => 'EX-RP-20-40', 'cost' => 35 ),
				array( 'sku' => 'EX-PART-1', 'cost' => 7.5 ),
			),
		) );
		return array( 'catalog' => $catalog, 'pricing' => $pricing, 'costs' => $costs );
	}

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new ZDZ_Test_Pv_Wpdb();
		$GLOBALS['zdz_test_options'] = array( 'zdz_item_engine_schema' => 1 );
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		ZDZ_Privacy_View::flush();
		ZDZ_Business_Profile::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_roles'],
			$GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_current_user'] );
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		ZDZ_Capabilities::flush();
		ZDZ_Privacy_View::flush();
		if ( '' !== $this->dir ) {
			foreach ( (array) glob( $this->dir . '/example-business/*' ) as $f ) {
				unlink( $f );
			}
			@rmdir( $this->dir . '/example-business' );
			@rmdir( $this->dir );
		}
	}

	private function load_book() {
		$msgs = ZDZ_Price_Book::pack_apply( self::pack_files(), 'example-business' );
		$this->assertMatchesRegularExpression( '/^Price book applied: 1 family, 7 items\./', $msgs[0] );
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
	}

	private static function line( $desc, $sub = '', $dims = '' ) {
		return ZDZ_Price_Book::match_line( 'example_shelves', array( 'description' => $desc, 'sub_description' => $sub, 'dimensions' => $dims ) );
	}

	/* ── an empty book ─────────────────────────────────────────────────── */

	public function test_an_empty_book_answers_nothing(): void {
		$this->assertNull( ZDZ_Price_Book::published() );
		$this->assertSame( '', ZDZ_Price_Book::version() );
		$this->assertNull( ZDZ_Price_Book::item( 'EX-PL-20-40' ) );
		$this->assertNull( ZDZ_Price_Book::price( 'EX-PL-20-40' ) );
		$this->assertNull( ZDZ_Price_Book::cost( 'EX-PL-20-40' ) );
		$this->assertSame( array(), ZDZ_Price_Book::items( 'example_shelves' ) );
		$this->assertNull( ZDZ_Price_Book::family( 'example_shelves' ) );
		$this->assertSame( '', ZDZ_Price_Book::prompt_block( 'example_shelves' ) );
		$this->assertFalse( ZDZ_Price_Book::is_family_line( 'example_shelves', 'Example shelf', '' ) );
		$m = self::line( 'Example shelf', '', '20x40' );
		$this->assertFalse( $m['matched'] );
		$this->assertNull( $m['price'] );
	}

	/* ── lookups and costs ─────────────────────────────────────────────── */

	public function test_lookups_by_item_and_kind(): void {
		$this->load_book();
		$this->assertSame( 'example-1', ZDZ_Price_Book::version() );
		$this->assertSame( 100.0, ZDZ_Price_Book::price( 'EX-PL-20-40' ) );
		$this->assertNull( ZDZ_Price_Book::price( 'EX-PART-1' ), 'no customer price: quote by hand' );
		$this->assertSame( array( 'EX-PART-1' ), array_keys( ZDZ_Price_Book::items( 'example_shelves', array( 'part' ) ) ) );
		$this->assertCount( 7, ZDZ_Price_Book::items( 'example_shelves' ) );
		$this->assertSame( 'Example shelves', ZDZ_Price_Book::family( 'example_shelves' )['label'] );
		$this->assertSame( 100, ZDZ_Price_Book::rule( 'example_shelves', 'example-free-repaint' )['window_days'] );
		$this->assertSame( array( 'Plain shelf' => '100 each' ), ZDZ_Price_Book::price_rules( 'example_shelves' ) );
	}

	public function test_costs_are_never_in_the_catalog_and_hidden_below_admin(): void {
		$this->load_book();
		foreach ( ZDZ_Price_Book::published()['items'] as $it ) {
			$this->assertArrayNotHasKey( 'cost', $it, 'the live book carries prices only' );
		}
		$stored = json_encode( $GLOBALS['wpdb']->t );
		$this->assertStringNotContainsString( '"cost"', $stored, 'no cost is written into the Item Engine (its catalog is readable by every signed-in user)' );
		$this->assertStringNotContainsString( 'Example supplier list', $stored );
		$this->assertSame( 50.0, ZDZ_Price_Book::cost( 'EX-PL-20-40' ), 'server-side cost of goods' );

		$GLOBALS['zdz_test_user_roles'] = array( 1 => array( 'administrator' ), 2 => array( 'zdz_sales' ), 3 => array( 'zdz_tech' ), 4 => array( 'some_plugin_role' ), 5 => array( 'zdz_owner' ) );
		$GLOBALS['zdz_test_user_meta']  = array( 5 => array( 'zdz_privacy_view' => '1' ) );
		$this->assertSame( 50.0, ZDZ_Price_Book::cost_visible( 'EX-PL-20-40', 1 ), 'an administrator sees the cost' );
		$this->assertNull( ZDZ_Price_Book::cost_visible( 'EX-PL-20-40', 2 ), 'staff rung: no cost' );
		$this->assertNull( ZDZ_Price_Book::cost_visible( 'EX-PL-20-40', 3 ), 'viewer rung: no cost' );
		$this->assertNull( ZDZ_Price_Book::cost_visible( 'EX-PL-20-40', 4 ), 'an unknown role: no cost' );
		$this->assertNull( ZDZ_Price_Book::cost_visible( 'EX-PL-20-40', 5 ), 'never in Privacy View, even for an owner' );
		$this->assertNull( ZDZ_Price_Book::cost_visible( 'EX-PL-20-40', 0 ) );
		$this->assertArrayNotHasKey( 'cost', ZDZ_Price_Book::item_for( 'EX-PL-20-40', 2 ) );
		$this->assertSame( 50.0, ZDZ_Price_Book::item_for( 'EX-PL-20-40', 1 )['cost'] );
		$this->assertNull( ZDZ_Price_Book::cost( 'EX-NOT-THERE' ) );
	}

	public function test_prompt_block_holds_prices_never_costs(): void {
		$this->load_book();
		$p = ZDZ_Price_Book::prompt_block( 'example_shelves' );
		$this->assertStringContainsString( 'Plain shelf: 100 each', $p );
		$this->assertStringContainsString( 'One repaint free within 100 days.', $p );
		$this->assertStringContainsString( 'Write the style (plain or carved)', $p );
		$this->assertStringNotContainsString( '50', $p );
		$this->assertStringNotContainsString( 'supplier', $p );
	}

	/* ── matching ──────────────────────────────────────────────────────── */

	public function test_which_lines_are_the_familys(): void {
		$this->load_book();
		$this->assertTrue( ZDZ_Price_Book::is_family_line( 'example_shelves', 'Example Shelf', '' ) );
		$this->assertFalse( ZDZ_Price_Book::is_family_line( 'example_shelves', 'Otherco Example Shelf', '' ), 'another brand in the name' );
		$this->assertTrue( ZDZ_Price_Book::is_family_line( 'example_shelves', 'Single Shelf', 'White Example' ), 'a generic name with the brand in the sub-line' );
		$this->assertFalse( ZDZ_Price_Book::is_family_line( 'example_shelves', 'Single Shelf', 'Otherco replaces an Example' ) );
		$this->assertFalse( ZDZ_Price_Book::is_family_line( 'example_shelves', 'Table', 'Example' ) );
	}

	public function test_a_line_is_priced_by_style_and_size(): void {
		$this->load_book();
		$m = self::line( 'Example shelf', '', '20x40' );
		$this->assertTrue( $m['matched'] );
		$this->assertSame( 'EX-PL-20-40', $m['sku'] );
		$this->assertSame( 100.0, $m['price'] );
		$this->assertContains( 'No style named: priced as plain.', $m['assumed'] );
		$m = self::line( 'Example carved shelf', '', '20" x 40"' );
		$this->assertSame( 'EX-CV-20-40', $m['sku'] );
		$this->assertNotContains( 'No style named: priced as plain.', $m['assumed'] );
		$this->assertSame( 'EX-PL-20-60', self::line( 'Example shelf 20 x 50' )['sku'], 'the smallest covering height' );
		$this->assertSame( 'EX-PL-30-60', self::line( 'Example shelf', '', '25x50' )['sku'] );
	}

	public function test_a_wide_shelf_becomes_two_units_or_is_refused(): void {
		$this->load_book();
		$m = self::line( 'Example shelf', '', '40x40' );
		$this->assertTrue( $m['double'] );
		$this->assertTrue( $m['forced_pair'] );
		$this->assertSame( 'EX-PL-20-40', $m['sku'] );
		$this->assertSame( 190.0, $m['price'], 'the pair price' );
		$this->assertContains( 'A 40" shelf is two units of 20".', $m['assumed'] );
		$this->assertContains( 'Each is 20" wide.', $m['assumed'], 'a note written before 2.2 names the width another way' );
		$m = self::line( 'Example shelf', '', '70x40' );
		$this->assertNull( $m['price'] );
		$this->assertMatchesRegularExpression( '/70/', $m['reason'] );
		$p = self::line( 'Twin Example shelf', '', '36x40' );
		$this->assertSame( 190.0, $p['price'] );
		$this->assertArrayNotHasKey( 'forced_pair', $p, 'a pair that was asked for is not forced' );
	}

	public function test_assumptions_fallbacks_and_vetoes(): void {
		$this->load_book();
		$m = self::line( 'Example shelf' );
		$this->assertSame( 'EX-PL-20-40', $m['sku'] );
		$this->assertContains( 'No size given: priced as the usual size.', $m['assumed'] );
		$m = self::line( 'Example carved shelf premium', '', '20x40' );
		$this->assertSame( 'EX-CV-20-40', $m['sku'], 'no premium carved: falls back to standard' );
		$this->assertContains( 'No premium finish here: priced as standard.', $m['assumed'] );
		$this->assertSame( 'EX-PLP-20-40', self::line( 'Example plain shelf premium', '', '20x40' )['sku'] );
		$r = self::line( 'Example shelf repair' );
		$this->assertSame( 'other', $r['kind'] );
		$this->assertNull( $r['price'] );
		$this->assertSame( 'Not a shelf: priced by hand.', $r['reason'] );
		$n = self::line( 'Example floating shelf', '', '20x40' );
		$this->assertTrue( $n['matched'] );
		$this->assertNull( $n['price'] );
		$f = self::line( 'Example repaint', '', '20x40' );
		$this->assertSame( 'EX-RP-20-40', $f['sku'], 'the style does not apply to a repaint' );
		$this->assertSame( 'repaint', $f['kind'] );
		$this->assertSame( 40.0, $f['price'] );
		$this->assertFalse( self::line( 'Example repaint', 'Included at no charge' )['matched'], 'a line the system wrote is not re-priced' );
		$this->assertContains( 'A custom colour is extra.', self::line( 'Example shelf', 'custom colour', '20x40' )['assumed'] );
		$this->assertContains( 'The sub-line also names Otherco; check.', self::line( 'Example shelf', 'replaces an otherco', '20x40' )['assumed'] );
	}

	public function test_reasons_and_notes_follow_the_familys_words(): void {
		$this->load_book();
		$m = self::line( 'Example shelf', '', '20x90' );
		$this->assertSame( 'No shelf covers 20" x 90" in the standard finish - price by hand.', $m['reason'], 'a reason per kind, a value in the family\'s words' );
		$this->assertContains( 'A pair of repaints is two repaints.', self::line( 'Example repaint pair', '', '30x40' )['assumed'] );
		$this->assertNotContains( 'A pair of repaints is two repaints.', self::line( 'Example repaint pair', '', '30x90' )['assumed'], 'a note that needs a price waits for one' );
	}

	public function test_notes_are_never_read(): void {
		$this->load_book();
		$m = ZDZ_Price_Book::match_line( 'example_shelves', array( 'description' => 'Example shelf', 'dimensions' => '20x40', 'notes' => 'pair, floating, repair' ) );
		$this->assertSame( 100.0, $m['price'] );
		$this->assertFalse( $m['double'] );
	}

	public function test_two_choices_named_split_into_options(): void {
		$this->load_book();
		$m = self::line( 'Example shelf, plain or carved', '', '20x40' );
		$this->assertTrue( $m['both_choices'] );
		$this->assertSame( 'style', $m['choice_key'] );
		$this->assertSame( array( 'EX-PL-20-40', 'EX-CV-20-40' ), array( $m['options'][0]['sku'], $m['options'][1]['sku'] ) );
		$this->assertSame( array( 100.0, 150.0 ), array( $m['options'][0]['price'], $m['options'][1]['price'] ) );
		$this->assertSame( 'Both styles named: two options.', $m['assumed'][0] );
		$this->assertSame( 'Example Plain Shelf', $m['options'][0]['line_item'] );
	}

	public function test_sizes_are_read_in_any_common_form(): void {
		$this->assertSame( array( 10.5, 20.0 ), ZDZ_Price_Book::parse_wh( '10-1/2" x 20"' ) );
		$this->assertSame( array( 10.0, 20.0 ), ZDZ_Price_Book::parse_wh( '20" H x 10" W' ), 'labels win over order' );
		$this->assertSame( array( 12.0, 30.0 ), ZDZ_Price_Book::parse_wh( "1' x 2'6\"" ) );
		$this->assertSame( array( 10.0, 20.0 ), ZDZ_Price_Book::parse_wh( '10 by 20' ) );
		$this->assertEquals( 20.0, ZDZ_Price_Book::parse_wh( '254mm x 508mm' )[1] );
		$this->assertSame( array( null, null ), ZDZ_Price_Book::parse_wh( '0 x 20' ), 'a zero side is a missing size' );
		$this->assertSame( array( null, null ), ZDZ_Price_Book::parse_wh( 'no size here' ) );
	}

	public function test_the_item_engine_grid_prices_by_sku_or_size(): void {
		$this->load_book();
		$scheme = ZDZ_Item_Engine::pricing_scheme( 'price-book-example-shelves' );
		$this->assertSame( 'grid', $scheme['method'] );
		$this->assertSame( 120.0, ZDZ_Item_Engine::resolve_price( $scheme, array( 'sku' => 'EX-PL-20-60' ) )['amount'] );
		$this->assertSame( 230.0, ZDZ_Item_Engine::resolve_price( $scheme, array( 'sku' => 'EX-PL-20-60', 'pair' => true ) )['amount'] );
		$this->assertSame( 100.0, ZDZ_Item_Engine::resolve_price( $scheme, array( 'width_in' => 15, 'height_in' => 35, 'attributes' => array( 'style' => 'plain', 'finish' => 'standard', 'work' => 'new' ) ) )['amount'] );
		$q = ZDZ_Item_Engine::resolve_price( $scheme, array( 'sku' => 'EX-PART-1' ) );
		$this->assertTrue( $q['quote_only'] );
		$this->assertNull( $q['amount'] );
	}

	/* ── validation ─────────────────────────────────────────────────────── */

	public function test_validation_refuses_bad_rows_and_flags_margins(): void {
		list( $errors, $warnings, $clean ) = ZDZ_Price_Book::validate_family( array(
			'family'   => array( 'key' => 'example_shelves' ),
			'variants' => array(
				array( 'sku' => 'bad sku', 'kind' => 'unit' ),
				array( 'sku' => 'EX-A', 'kind' => 'unit', 'price' => -1 ),
				array( 'sku' => 'EX-B', 'kind' => 'unit', 'price' => 10, 'cost' => 20 ),
				array( 'sku' => 'EX-B', 'kind' => 'unit' ),
			),
		) );
		$this->assertNull( $clean );
		$this->assertCount( 3, $errors );
		$this->assertContains( 'EX-B: price is below cost.', $warnings );
		list( $errors, $warnings ) = ZDZ_Price_Book::validate_family( array( 'family' => array( 'key' => 'example_shelves' ), 'variants' => array( array( 'sku' => 'EX-C', 'kind' => 'unit', 'price' => 100, 'cost' => 90 ) ) ) );
		$this->assertSame( array(), $errors );
		$this->assertSame( array( 'EX-C: thin margin.' ), $warnings );
		list( $errors ) = ZDZ_Price_Book::validate_family( array( 'family' => array( 'key' => 'Bad Key' ), 'variants' => array() ) );
		$this->assertCount( 2, $errors );
	}

	public function test_a_rule_keeps_what_earns_it_and_the_words_its_line_carries(): void {
		$fam = array( 'key' => 'example_shelves', 'rules' => array(
			array( 'id' => 'free-visit', 'kind' => 'entitlement', 'price' => 0, 'window_days' => 100, 'max_uses' => 1,
				'qualifying_min' => '250.5', 'qualifying_kinds' => array( 'unit', '', array( 'x' ), 'service' ), 'line_text' => '  At no charge  ', 'fallback_sku' => 'EX-A' ),
			array( 'id' => 'no-minimum', 'kind' => 'entitlement', 'qualifying_min' => 'lots', 'fallback_sku' => 'bad sku' ),
			array( 'id' => 'below-zero', 'kind' => 'entitlement', 'qualifying_min' => -5, 'line_text' => str_repeat( 'w', 200 ) ),
			array( 'id' => 'X', 'kind' => 'entitlement' ),
		) );
		list( $errors, , $clean ) = ZDZ_Price_Book::validate_family( array( 'family' => $fam, 'variants' => array( array( 'sku' => 'EX-A', 'kind' => 'unit', 'price' => 100 ) ) ) );
		$this->assertSame( array(), $errors );
		$rules = $clean['family']['rules'];
		$this->assertCount( 3, $rules, 'a rule with a bad id is dropped' );
		$this->assertSame( 250.5, $rules[0]['qualifying_min'] );
		$this->assertSame( array( 'unit', 'service' ), $rules[0]['qualifying_kinds'], 'kinds are words; empty and non-words are dropped' );
		$this->assertSame( 'At no charge', $rules[0]['line_text'] );
		$this->assertSame( 'EX-A', $rules[0]['fallback_sku'] );
		$this->assertNull( $rules[1]['qualifying_min'], 'no number: no minimum (and so nothing is earned)' );
		$this->assertSame( '', $rules[1]['fallback_sku'], 'only a SKU-shaped fallback is kept' );
		$this->assertSame( 0.0, $rules[2]['qualifying_min'], 'never below zero' );
		$this->assertLessThanOrEqual( 120, strlen( $rules[2]['line_text'] ) );
	}

	public function test_a_price_or_cost_for_an_unknown_sku_refuses_the_pack(): void {
		$files = self::pack_files();
		$files['pricing']['price_book']['prices'][] = array( 'sku' => 'EX-TYPO', 'price' => 5 );
		$book = ZDZ_Price_Book::pack_book( $files );
		$this->assertNotEmpty( $book['errors'] );
		$this->assertSame( 'price book NOT applied: ' . $book['errors'][0], ZDZ_Price_Book::pack_apply( $files, 'x' )[0] );
		$this->assertNull( ZDZ_Price_Book::published(), 'nothing written' );
		$this->assertNull( ZDZ_Price_Book::pack_book( array( 'knowledge' => array() ) ), 'no price_book block: not this consumer\'s' );
	}

	/* ── the Identity Pack: preview, apply, revert ─────────────────────── */

	public function test_pack_previews_applies_and_reverts_through_the_identity_pack(): void {
		$this->dir = sys_get_temp_dir() . '/zdz-pb-packs-' . getmypid();
		@mkdir( $this->dir . '/example-business', 0700, true );
		foreach ( self::pack_files() as $stem => $data ) {
			file_put_contents( $this->dir . '/example-business/' . $stem . '.json', json_encode( $data ) );
		}
		file_put_contents( $this->dir . '/example-business/pack.json', json_encode( array( 'label' => 'Example (test)' ) ) );
		$dir = $this->dir;
		$GLOBALS['zdz_test_filters']['zdz_identity_pack_paths']     = function () use ( $dir ) { return array( $dir ); };
		$GLOBALS['zdz_test_filters']['zdz_identity_pack_consumers'] = function ( $c ) { return ZDZ_Price_Book::pack_consumer( ZDZ_Privacy_View::pack_consumer( $c ) ); };

		$packs = ZDZ_Identity_Pack::discover();
		$this->assertSame( array(), $packs['example-business']['unsupported'], 'catalog, pricing and costs are read now' );

		$p     = ZDZ_Identity_Pack::preview( 'example-business' );
		$paths = array_column( $p['changes'], 'path' );
		$this->assertContains( 'price_book.items', $paths );
		$this->assertSame( array(), $p['errors'] );
		$this->assertNull( ZDZ_Price_Book::published(), 'a preview writes nothing' );

		$r = ZDZ_Identity_Pack::apply( 'example-business', true );
		$this->assertTrue( $r['ok'] );
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		$this->assertSame( 100.0, ZDZ_Price_Book::price( 'EX-PL-20-40' ) );
		$this->assertSame( 50.0, ZDZ_Price_Book::cost( 'EX-PL-20-40' ) );

		$v = ZDZ_Identity_Pack::revert();
		$this->assertTrue( $v['ok'] );
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		$this->assertNull( ZDZ_Price_Book::published(), 'revert takes the book away again' );
		$this->assertArrayNotHasKey( ZDZ_Price_Book::COSTS_OPT, $GLOBALS['zdz_test_options'] );
		$this->assertArrayNotHasKey( ZDZ_Price_Book::VERSION_OPT, $GLOBALS['zdz_test_options'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->t['wp_zdz_items'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->t['wp_zdz_pricing_schemes'] );
	}

	public function test_revert_restores_a_book_that_was_there_before(): void {
		$this->load_book();
		$GLOBALS['zdz_test_options'][ ZDZ_Price_Book::COSTS_OPT ]['items']['EX-PL-20-40']['cost'] = 55;
		ZDZ_Price_Book::pack_snapshot();
		$files = self::pack_files();
		$files['pricing']['price_book']['prices'][0]['price'] = 105;
		ZDZ_Price_Book::pack_apply( $files, 'example-business' );
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		$this->assertSame( 105.0, ZDZ_Price_Book::price( 'EX-PL-20-40' ) );
		$this->assertSame( 50.0, ZDZ_Price_Book::cost( 'EX-PL-20-40' ) );
		ZDZ_Price_Book::pack_restore( null );
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		$this->assertSame( 100.0, ZDZ_Price_Book::price( 'EX-PL-20-40' ), 'the earlier price is back' );
		$this->assertSame( 55.0, ZDZ_Price_Book::cost( 'EX-PL-20-40' ), 'and the earlier cost' );
	}

	/* ── versions ─────────────────────────────────────────────────────── */

	/** What a page load does at its end, with everything read anew. */
	private static function end_of_request(): void {
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		ZDZ_Price_Book_Versions::look();
		ZDZ_Price_Book_Versions::mark( '' );
	}

	/** [ how, changed ] of each version, oldest first. */
	private static function kept(): array {
		return array_map( static function ( $r ) { return array( $r['how'], json_decode( $r['changed'], true ) ); }, array_reverse( ZDZ_Price_Book_Versions::rows() ) );
	}

	public function test_each_state_of_the_book_is_kept_once_and_comes_back_whole(): void {
		self::end_of_request();
		$this->assertSame( array(), ZDZ_Price_Book_Versions::rows(), 'no book, no version' );
		$this->load_book();
		self::end_of_request();
		self::end_of_request();
		$this->assertSame( array( array( 'pack', array() ) ), self::kept(), 'one state, one version' );

		// one item changed in the catalog
		$scheme = ZDZ_Item_Engine::pricing_scheme( 'price-book-example-shelves' );
		$scheme['params']['variants'][0]['price'] = 115;
		ZDZ_Item_Engine::save_scheme( $scheme );
		self::end_of_request();
		// something in the catalog that is no part of the book
		ZDZ_Item_Engine::save_item( array( 'id' => 'other-thing', 'display_name' => 'Other thing' ) );
		self::end_of_request();
		$this->assertSame( array( 'items', array( 'price' => 1 ) ), self::kept()[1] );
		$this->assertCount( 2, self::kept(), 'the other thing changed no price' );

		// a pack over it: another price, an item gone, a cost
		$files = self::pack_files();
		$files['pricing']['price_book']['prices'][1]['price'] = 125;
		array_pop( $files['catalog']['price_book']['variants'] );
		array_pop( $files['costs']['price_book']['costs'] );
		$files['costs']['price_book']['costs'][0]['cost'] = 51;
		ZDZ_Price_Book::pack_snapshot();
		ZDZ_Price_Book::pack_apply( $files, 'second' );
		self::end_of_request();
		$this->assertSame( array( 'pack', array( 'price' => 2, 'removed' => 1, 'cost' => 1 ) ), self::kept()[2] );
		$this->assertSame( 'second', ZDZ_Price_Book_Versions::rows()[0]['note'] );

		// the second version again: prices, the item, and its cost
		$this->assertSame( '', ZDZ_Price_Book_Versions::bring_back( 2 ) );
		self::end_of_request();
		$this->assertSame( array( 115.0, 120.0, 50.0, 7.5 ), array( (float) ZDZ_Price_Book::price( $scheme['params']['variants'][0]['sku'] ), (float) ZDZ_Price_Book::price( 'EX-PL-20-60' ),
			(float) ZDZ_Price_Book::cost( 'EX-PL-20-40' ), (float) ZDZ_Price_Book::cost( 'EX-PART-1' ) ) );
		$this->assertNotNull( ZDZ_Item_Engine::all()['other-thing'] ?? null, 'the rest of the catalog is left alone' );
		$rows = ZDZ_Price_Book_Versions::rows();
		$this->assertSame( array( 4, 'back' ), array( count( $rows ), $rows[0]['how'] ), 'and that is a version as well' );

		// which can be taken back like any other
		$this->assertSame( '', ZDZ_Price_Book_Versions::bring_back( 3 ) );
		$this->assertSame( 51.0, (float) ZDZ_Price_Book::cost( 'EX-PL-20-40' ) );
		$this->assertNotSame( '', ZDZ_Price_Book_Versions::bring_back( 3 ), 'the one in use' );
		$this->assertNotSame( '', ZDZ_Price_Book_Versions::bring_back( 99 ), 'none' );
	}

	public function test_the_jobs_sold_at_one_price_belong_to_the_book(): void {
		$this->load_book();
		self::end_of_request();
		$GLOBALS['zdz_test_options']['zdz_price_book_packages'] = array( array( 'id' => 'job', 'name' => 'A whole job' ) );
		ZDZ_Price_Book_Versions::touched();
		self::end_of_request();
		$this->assertSame( array( 'items', array( 'whole' => 1 ) ), self::kept()[1] );
		$this->assertSame( '', ZDZ_Price_Book_Versions::bring_back( 1 ) );
		$this->assertArrayNotHasKey( 'zdz_price_book_packages', $GLOBALS['zdz_test_options'] );
	}

	public function test_a_damaged_copy_is_never_put_back(): void {
		$this->load_book();
		self::end_of_request();
		$GLOBALS['wpdb']->t['wp_zdz_price_book_versions'][1]['body'] = str_replace( '"price":100', '"price":1', $GLOBALS['wpdb']->t['wp_zdz_price_book_versions'][1]['body'] );
		$this->assertNull( ZDZ_Price_Book_Versions::one( 1 ) );
		$this->assertNotSame( '', ZDZ_Price_Book_Versions::bring_back( 1 ) );
		$this->assertSame( 100.0, (float) ZDZ_Price_Book::price( 'EX-PL-20-40' ) );
	}

	public function test_a_cost_is_named_only_to_those_who_may_see_costs(): void {
		$this->assertSame( '2 prices, 1 cost', ZDZ_Price_Book_Versions::in_words( array( 'price' => 2, 'cost' => 1 ), true ) );
		$this->assertSame( '2 prices', ZDZ_Price_Book_Versions::in_words( array( 'price' => 2, 'cost' => 1 ), false ) );
	}

	public function test_privacy_view_reads_the_books_product_words(): void {
		$this->load_book();
		ZDZ_Privacy_View::flush();
		$terms = ZDZ_Privacy_View::product_terms();
		$this->assertArrayHasKey( 'example', $terms['words'] );
		$this->assertArrayHasKey( 'carved', $terms['words'] );
	}
}
