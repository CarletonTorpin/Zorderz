<?php
/**
 * A database that knows one table: the sales an administrator gave to somebody by hand (ZCC_Rep_Overrides).
 *
 * @package Zorderz\Tests
 */
class ZCC_Test_Gifts {
	public $prefix    = 'wp_';
	public $insert_id = 0;
	/** @var array<int,array> invoice id => the row */
	public $rows = array();
	public function prepare( $sql, ...$a ) { return vsprintf( str_replace( '%s', "'%s'", $sql ), is_array( $a[0] ?? null ) ? $a[0] : $a ); }
	public function get_var( $sql ) {
		return false !== strpos( $sql, 'SHOW TABLES' ) ? 'wp_zcc_rep_overrides' : ( preg_match( '/rep_overrides WHERE invoice_id = (\d+)/', $sql, $m ) ? ( $this->rows[ (int) $m[1] ]['id'] ?? null ) : null );
	}
	public function get_results( $sql, $o = null ) { return false !== strpos( $sql, 'rep_overrides' ) ? array_values( $this->rows ) : array(); }
	public function insert( $t, $d, $f = null ) {
		if ( false !== strpos( $t, 'rep_overrides' ) ) { $this->rows[ (int) $d['invoice_id'] ] = $d + array( 'id' => count( $this->rows ) + 1 ); }
		return 1;
	}
	public function update( $t, $d, $w, $f = null, $g = null ) { $this->rows[ (int) $w['invoice_id'] ] = $d + $this->rows[ (int) $w['invoice_id'] ]; return 1; }
	public function delete( $t, $w, $f = null ) { unset( $this->rows[ (int) $w['invoice_id'] ] ); return 1; }
}
