<?php
/**
 * A new table gets the collation of the Zorderz tables that are already there.
 *
 * WordPress gives a new table the collation of its connection. On a site that was moved from one host to another, or whose
 * server was updated, that is often not the one its tables came with, and MySQL and MariaDB refuse to compare a text of one
 * with a text of the other ("Illegal mix of collations"). An update's new table would then stand beside the old ones, and
 * every list that joins the two would be empty.
 *
 * The theme and the apps both hold this file, word for word (tests/unit/TableCollationTest.php): either may be updated first.
 *
 * In a statement, a number that is compared with a text is written as CONCAT( id, '' ), never as CAST( id AS CHAR ): that
 * has the connection's collation, and it is refused the same way. (SQLite reads CONCAT( id ) as the number again.)
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zdz_new_table_collation' ) ) {

	/** How the names of Zorderz' own tables, options, background jobs, and buttons begin. Another plugin's can begin with a z too. */
	define( 'ZDZ_OWN_NAMES', 'z(?:dz|est|ana|l|sch|job|rp|ib|kv|ch|agr|sv|ic|prep|im|stock|sm|rcpt|ro|ml|dh|cc|ter|aw|hr|dp|note|g|cam|mi|sp)_' );

	/** On `query`: a CREATE TABLE of one of Zorderz' tables, with the collation most of the others have. */
	function zdz_new_table_collation( $sql ) {
		global $wpdb;
		if ( ! is_string( $sql ) || 0 !== strncasecmp( ltrim( $sql ), 'CREATE TABLE', 12 )
			|| ! preg_match( '/^\s*CREATE\s+TABLE\s+(?:IF NOT EXISTS )?`?' . preg_quote( $wpdb->prefix, '/' ) . ZDZ_OWN_NAMES . '/i', $sql )
			|| ! preg_match( '/(\)[^()]*CHARACTER SET (\w+) COLLATE )(\w+)([^()]*)$/i', $sql, $m ) ) {
			return $sql;
		}
		static $has = array();
		if ( ! isset( $has[ $wpdb->prefix ] ) ) {
			$quiet                  = $wpdb->suppress_errors( true );
			$has[ $wpdb->prefix ] = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s GROUP BY TABLE_COLLATION ORDER BY COUNT(*) DESC LIMIT 1', $wpdb->esc_like( $wpdb->prefix . 'zdz_' ) . '%' ) );
			$wpdb->suppress_errors( $quiet );
		}
		$is = $has[ $wpdb->prefix ];
		return 0 === stripos( $is, $m[2] . '_' ) ? substr( $sql, 0, -strlen( $m[0] ) ) . $m[1] . $is . $m[4] : $sql;
	}

	add_filter( 'query', 'zdz_new_table_collation', PHP_INT_MIN );   // first: whatever counts the statements sees its own question before the table, not inside it
}
