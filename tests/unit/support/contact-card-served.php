<?php
/**
 * One contact card as the server gives it, in a PHP of its own (ContactMapPointTest.php): the real classifier with a
 * stand-in customer record and a stand-in geocoder, asked twice. Prints JSON: both cards, what the ten-minute cache holds,
 * and how often each stand-in was asked.
 *
 *   php tests/unit/support/contact-card-served.php [without]     "without": a site with no geocoder class at all
 */
define( 'ABSPATH', '/' );
define( 'MINUTE_IN_SECONDS', 60 );
$GLOBALS['T'] = array();
$GLOBALS['N'] = array( 'record' => 0, 'lookup' => 0, 'resolve' => 0 );
function get_transient( $k ) { return $GLOBALS['T'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['T'][ $k ] = $v; return true; }
function get_current_user_id() { return 7; }
class ZDZ_Contact_Bridge {
	public static function is_available() { return true; }
	public static function lookup_for_zana( array $a ) {
		$GLOBALS['N']['record']++;
		return array( 'success' => true, 'denied' => false, 'contact' => array( 'name' => 'Alex Example', 'phone' => '555-0142', 'address' => '100 Example St, Springfield, ST 12345', 'city' => 'Springfield' ) );
	}
}
if ( 'without' !== ( $argv[1] ?? '' ) ) {
	class ZDZ_Geocoder {
		private static $kept = null;
		public static function can_resolve() { return true; }
		public static function lookup( $a ) { $GLOBALS['N']['lookup']++; return self::$kept; }
		public static function resolve( $a ) {
			$GLOBALS['N']['resolve']++;
			self::$kept = array( 'lat' => 12.3456781, 'lng' => -98.7654321, 'provider' => 'unit', 'matched' => '100 EXAMPLE ST, SPRINGFIELD, ST, 12345' );
			return self::$kept;
		}
	}
}
require dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-orchestrator.php';
$ask    = "what is Alex Example's address";
$first  = ZDZ_Orchestrator::classify( $ask, 7 );
$second = ZDZ_Orchestrator::classify( $ask, 7 );
$kept   = null;
foreach ( $GLOBALS['T'] as $k => $v ) {
	$kept = 0 === strpos( $k, 'zdz_contact_' ) ? $v : $kept;
}
echo json_encode( array( 'first' => $first, 'second' => $second, 'kept' => $kept, 'asked' => $GLOBALS['N'] ) );
