<?php
/**
 * Doorhangers, "Check an address": what is said about a house that got none, and a state that is written out.
 *
 * Run: php tests/unit/test-doorhangers-lookup.php
 *
 * @package Zorderz\Tests
 */

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
function apply_filters( $n, $v ) { return $v; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function zdh_area_defaults() { return array( 'city' => 'Exampleton', 'state' => 'North Example', 'county' => '', 'zip' => '10001' ); }

/** One walk on file: 101 and 109 of a street, and whatever is known of that street. */
class Lookup_Db {
	public $prefix = 'wp_';
	public $street;
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $q, ...$a ) { return array( $q, isset( $a[0] ) && is_array( $a[0] ) ? $a[0] : $a ); }
	public function get_results( $q, $as = '' ) {
		list( $sql, $args ) = $q;
		if ( false !== strpos( $sql, 's.coverage' ) ) {
			return $this->street ? array( $this->street ) : array();
		}
		if ( false !== strpos( $sql, 'a.delivered = 1' ) ) {
			return preg_match( '/^(101|109)\b/', (string) $args[0], $m ) ? array( array( 'id' => 1, 'full_address' => $m[1] . ' Oak Avenue', 'unit' => '' ) ) : array();
		}
		return array();
	}
}

$root = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/doorhangers/';
require $root . 'includes/class-zdh-db.php';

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
function status( string $number, ?array $street ): string {
	$GLOBALS['wpdb']         = new Lookup_Db();
	$GLOBALS['wpdb']->street = $street ? $street + array( 'street' => 'Oak Avenue', 'city' => '', 'zip' => '10001', 'drop_id' => 1 ) : null;
	return ZDH_DB::lookup_parsed( '', $number, 'Oak Avenue', '', '', false )['status'];
}

$walked = array( 'coverage' => 'partial', 'low_number' => 101, 'high_number' => 117, 'address_count' => 2 );   // the odd side, house by house
$range  = array( 'coverage' => 'partial', 'low_number' => 101, 'high_number' => 117, 'address_count' => 0 );   // a printed sheet with no list of houses
$whole  = array( 'coverage' => 'full', 'low_number' => 101, 'high_number' => 117, 'address_count' => 9 );
same( 'delivered', status( '101', $walked ), 'a house on the walk' );
same( 'street_partial', status( '106', $walked ), 'across the street, where nobody hung: not likely' );
same( 'street_partial', status( '105', $walked ), 'left off when the walk was confirmed: not likely' );
same( 'likely', status( '105', $range ), 'inside a range whose houses are not known' );
same( 'likely', status( '105', $whole ), 'a street covered end to end' );
same( 'street_partial', status( '300', $whole ), 'past the end of it' );
same( 'none', status( '105', null ), 'a street nobody walked' );

// A state as it is kept. The function is cut out of app.php, which needs a whole site to load.
$app = (string) file_get_contents( $root . 'app.php' );
same( 1, preg_match( '/^function zdh_state_text\(.*?^}/ms', $app, $m ), '(zdh_state_text is there)' );
eval( $m[0] ); // sentinel:allow one function of this repository's own app.php, run in a test process
same( array( 'ND', 'NSW', 'North Dakota', 'Niedersachsen', '' ), array_map( 'zdh_state_text', array( ' nd', 'nsw', 'North Dakota', 'Niedersachsen', '' ) ), 'a code in capitals, a name whole' );
same( 2, substr_count( (string) file_get_contents( $root . 'includes/class-zdh-db.php' ), 'state varchar(60)' ), 'and both tables have room for it' );

echo $fail ? "$fail of $n checks failed\n" : "$n checks ok\n";
exit( $fail ? 1 : 0 );
