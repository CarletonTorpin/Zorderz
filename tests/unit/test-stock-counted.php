<?php
/**
 * Stock: an item that somebody counted is counted, and is called low when it is. The stock rows go through the real
 * catalog view and the real engine, as the app's page reads them.
 *
 * Run: php tests/unit/test-stock-counted.php
 *
 * @package Zorderz\Tests
 */

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

function __( $s ) { return $s; }
function apply_filters( $name, $v ) { return $v; }
function current_time() { return '2026-01-05 09:00:00'; }
function get_current_user_id() { return 1; }

class ZDZ_Item_Engine {
	private static function item( $id, $name, $reorder, $par ) {
		return array( 'id' => $id, 'display_name' => $name, 'subtype' => 'paper', 'unit_noun_singular' => 'pack', 'attributes' => array( 'stock' => array( 'reorder_point' => $reorder, 'par' => $par ) ) );
	}
	public static function all( $filter = array() ) {
		return array( 'pads' => self::item( 'pads', 'Pads', 10, 30 ), 'pens' => self::item( 'pens', 'Pens', 5, 20 ), 'tape' => self::item( 'tape', 'Tape', 5, 20 ), 'clips' => self::item( 'clips', 'Clips', 5, 20 ) );
	}
	public static function get( $id ) { return self::all()[ $id ] ?? null; }
	public static function subtypes() { return array( array( 'slug' => 'paper', 'label' => 'Paper' ) ); }
	public static function is_empty() { return false; }
}
class ZSTOCK_DB {
	public static function stock_table() { return 'wp_zstock_stock'; }
	public static function orders_table() { return 'wp_zstock_supplier_orders'; }
}
class ZSTOCK_Orders {
	public static function is_kiosk( $u ) { return false; }
}
class Stock_Rows {
	public $rows = array(
		array( 'item_id' => 'pads', 'current_stock' => '4', 'par_level' => null, 'reorder_point' => null, 'counted_at' => '2026-01-04 10:00:00' ), // counted, low
		array( 'item_id' => 'pens', 'current_stock' => '40', 'par_level' => null, 'reorder_point' => null, 'counted_at' => '2026-01-04 10:00:00' ), // counted, enough
		array( 'item_id' => 'tape', 'current_stock' => '0', 'par_level' => '9', 'reorder_point' => '3', 'counted_at' => null ),                      // a level was set, nobody counted
		array( 'item_id' => 'gone', 'current_stock' => '0', 'par_level' => null, 'reorder_point' => null, 'counted_at' => '2026-01-04 10:00:00' ), // counted, and taken out of the catalog
	);
	public function prepare( $q, ...$a ) { return $a ? (string) $a[0] : $q; }
	public function get_var( $q ) { return 'wp_zstock_stock' === $q ? $q : null; } // no orders table here
	public function get_col( $q ) { return array_column( $this->rows, 'item_id' ); }
	public function get_results( $q, $as = '' ) { return $this->rows; }
}
$GLOBALS['wpdb'] = new Stock_Rows();

$dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/';
require $dir . 'class-zstock-catalog.php';
require $dir . 'class-zstock-engine.php';

$fail = 0;
$n    = 0;
function same( $want, $got, string $what ): void {
	global $fail, $n;
	++$n;
	if ( $want !== $got ) {
		++$fail;
		echo 'FAIL ', $what, "\n  want ", var_export( $want, true ), "\n  got  ", var_export( $got, true ), "\n";
	}
}

$s    = ZSTOCK_Engine::get_stock_summary();
$seen = array_column( $s['all_items'], 'counted', 'id' );
same( array( 'pads' => true, 'pens' => true, 'tape' => false, 'clips' => false, 'gone' => true ), $seen, 'who was counted' );
same( 2, $s['uncounted_count'], 'two are not counted yet' );
same( array( 'pads', 'gone' ), array_column( $s['low_stock_items'], 'id' ), 'a counted item at or under its level is low' );
same( 2, $s['low_stock_count'], 'and is in the number' );
same( array( 'pads' ), array_values( array_intersect( array_column( ZSTOCK_Engine::calculate_reorder_needs(), 'id' ), array( 'pads', 'pens', 'tape', 'clips' ) ) ), 'the list to order from' );

echo $fail ? "$fail of $n checks failed\n" : "$n checks ok\n";
exit( $fail ? 1 : 0 );
