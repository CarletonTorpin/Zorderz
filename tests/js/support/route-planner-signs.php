<?php
/**
 * What the site answers to a page that circles zones and places yard signs: from the app's own classes and the small town of
 * tests/unit/support/route-planner-signs.php. The page's tests play the answers kept in route-planner-signs.json, and hold
 * their shape against this.
 *
 * It says { zones: {...}, signs: {...} }; signs is null where the search for places (Park the trailer) is not on the site.
 * Run: php tests/js/support/route-planner-signs.php > tests/js/support/route-planner-signs.json
 */
error_reporting( E_ALL & ~E_DEPRECATED );
ini_set( 'display_errors', 'stderr' );
$root = dirname( __DIR__, 3 );
require $root . '/tests/bootstrap-unit.php';
require $root . '/tests/unit/support/route-planner-signs.php';

$ann   = ZDZ_Test_RpSigns::ANN;
$owner = ZDZ_Test_RpSigns::OWNER;
$zones = function ( $cb, array $params = array() ) { return ZDZ_Test_RpSigns::call( 'ZRP_Zones', $cb, $params ); };
$ring  = function ( $r, $east, $north ) { return ZDZ_Test_RpSigns::ring( $r, $east, $north, 12 ); };

ZDZ_Test_RpSigns::open();
ZDZ_Test_RpSigns::town();
ZDZ_Test_RpSigns::zone( $owner, array( 'name' => 'Model Estates', 'team' => 1, 'goal' => 2, 'promote' => 'Lamp repair', 'poly' => $ring( 260, 60, 60 ) ) );
ZDZ_Test_RpSigns::zone( $ann, array( 'name' => 'Old mill', 'kind' => 'keepout', 'note' => 'The residents asked us not to', 'poly' => $ring( 200, 2000, 1500 ) ) );
ZDZ_Test_RpSigns::zone( $ann, array( 'name' => 'Quarry', 'poly' => $ring( 200, 2600, 30 ) ) );
ZDZ_Test_RpSigns::drop( $ann, array( array( 60, 240 ) ) );
ZDZ_Test_RpSigns::parked( $ann, 2600, 200 );
$out = array( 'zones' => array( 'list' => $zones( 'rest_list' ) ), 'signs' => null );
$new = array( 'poly' => $ring( 300, 700, 700 ), 'mpp' => 4.5 );
$out['zones']['shape']   = $zones( 'rest_name', $new + array( 'shape_only' => 1 ) );
$out['zones']['name']    = $zones( 'rest_name', $new );
$out['zones']['created'] = $zones( 'rest_create', $new + array( 'name' => 'New field', 'kind' => 'focus' ) );
$id = $out['zones']['created']['zone']['id'];
$out['zones']['deleted'] = $zones( 'rest_delete', array( 'id' => $id ) );
$out['zones']['removed'] = $zones( 'rest_list' )['removed'];
$out['zones']['undone']  = $zones( 'rest_undo', array( 'id' => $id ) );
$zones( 'rest_delete', array( 'id' => $id ) );
ZDZ_Test_Rpl::be( $owner );
$out['zones']['owner'] = $zones( 'rest_list' );

if ( class_exists( 'ZRP_Trailer' ) ) {
	foreach ( array( 'EX', 'NT', 'ST' ) as $j ) {
		ZDZ_Test_RpSigns::rule( $j );
	}
	ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( ZDZ_Test_RpSigns::HOME_A, 2750, 30 ), ZDZ_Test_RpSigns::home( ZDZ_Test_RpSigns::HOME_B, 1200, 30, '2025-12-20' ) );
	ZDZ_Test_RpSigns::$schools = array( array( 'Example Elementary', 2500, 300 ) );
	ZDZ_Test_Rpl::be( $ann );
	$pick = ZDZ_Test_RpSigns::find( $ann, array( 'count' => 3, 'where' => '', 'near' => array( 'schools' ) ) );
	$book = ZDZ_Test_RpSigns::book( $pick );
	$out['signs'] = array( 'boot' => ZRP_Sign_Find::boot( $ann ), 'ask' => $pick['search'], 'pick' => array_diff_key( $pick, array( 'ask' => 1, 'search' => 1 ) ), 'book' => $book );
}
// one answer a line
$parts = array();
foreach ( $out as $part => $answers ) {
	$lines = array();
	foreach ( (array) $answers as $name => $a ) {
		$lines[] = "\t\t" . json_encode( (string) $name ) . ': ' . json_encode( $a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	$parts[] = "\t" . json_encode( $part ) . ': ' . ( null === $answers ? 'null' : "{\n" . implode( ",\n", $lines ) . "\n\t}" );
}
echo "{\n" . implode( ",\n", $parts ) . "\n}\n";
