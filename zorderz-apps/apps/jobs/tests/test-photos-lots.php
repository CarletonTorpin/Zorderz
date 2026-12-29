<?php
/**
 * Which house a photo is of: the property lot it stands on, the photographer's own day, and the hourly pass that places
 * the photos nobody filed.
 *
 * The street in these tests runs east to west. Its even houses stand on the north side, on lots 20 m wide that begin
 * 10 m from the middle of the road, and every address's point is in the road in front of its house, as map services
 * often give it.
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/photos-kit.php';

$O = array( 40.0, -100.0 );
/** A place on the street: metres east and north of its corner. */
function at( float $east, float $north ): array {
	return away( $GLOBALS['O'], $north, $east );
}
/** What the region's layer has: number => [ from, to (metres east), from, to (metres north), more ]. */
$LAYER = array(
	'38' => array( -20, 0, 10, 40 ),
	'40' => array( 0, 20, 10, 40 ),
	'42' => array( 20, 40, 10, 40 ),
	'44' => array( 40, 60, 10, 40 ),
);
$CONF = array(
	'label'        => 'Sample lots',
	'url'          => 'https://maps.example.com/lots/0/query',
	'fields'       => array( 'lot' => 'LOT_ID', 'number' => 'HOUSE', 'street' => 'ROAD', 'suffix' => 'KIND', 'postcode' => 'POST', 'units' => 'HOMES' ),
	'bbox'         => array( 39.9, 40.1, -100.1, -99.9 ),
	'street_types' => array( 'la' => 'ln' ),
);
$ASKED = array(); // every request the layer got
$MODE  = 'ok';
/** The layer's answer to one request. */
function layer( string $url, array $q ): ?string {
	$GLOBALS['ASKED'][] = array( $url, $q );
	if ( 'down' === $GLOBALS['MODE'] ) {
		return null;
	}
	if ( 'error' === $GLOBALS['MODE'] ) {
		return '{"error":{"code":500}}';
	}
	list( $w, $s, $e, $n ) = array_map( 'floatval', explode( ',', $q['geometry'] ) );
	$out                   = array();
	foreach ( 'empty' === $GLOBALS['MODE'] ? array() : $GLOBALS['LAYER'] as $num => $l ) {
		$a = at( $l[0], $l[2] );
		$b = at( $l[1], $l[3] );
		if ( $a[0] > $n || $b[0] < $s || $a[1] > $e || $b[1] < $w ) {
			continue;
		}
		$out[] = array(
			'attributes' => ( $l[4] ?? array() ) + array( 'LOT_ID' => 'S-' . $num, 'HOUSE' => (int) $num, 'ROAD' => 'SAMPLE', 'KIND' => 'LA', 'POST' => '10001', 'HOMES' => 1 ),
			'geometry'   => array( 'rings' => array( array( array( $a[1], $a[0] ), array( $b[1], $a[0] ), array( $b[1], $b[0] ), array( $a[1], $b[0] ), array( $a[1], $a[0] ) ) ) ),
		);
	}
	$from = (int) $q['resultOffset'];
	$page = $GLOBALS['PAGE'] ?? 2000;
	return json_encode( array( 'features' => array_slice( $out, $from, $page ) ) + ( count( $out ) > $from + $page ? array( 'exceededTransferLimit' => true ) : array() ) );
}
function set_layer( $conf ): void {
	$GLOBALS['options'][ ZJOB_Parcels::OPTION ] = $conf;
	ZJOB_Parcels::on_source_changed();
	$GLOBALS['ASKED'] = array();
}
function lots_kept(): int {
	return (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_zdz_parcels' );
}
ZJOB_Parcels::init();
ZJOB_Parcels::$fetch = 'layer';

section( 'The region\'s layer' );
ok( ! ZJOB_Parcels::available() && null === ZJOB_Parcels::ensure( 40.0, -100.0, 200, true ) && ! $ASKED, 'none set up: nothing is asked of anybody' );
ok( null !== ZJOB_Parcels::clean( $CONF ), 'an address and three fields make a layer' );
foreach ( array(
	'not https'              => array( 'url' => 'http://maps.example.com/lots/0/query' ),
	'not a query address'    => array( 'url' => 'https://maps.example.com/lots/0' ),
	'something added to it'  => array( 'url' => 'https://maps.example.com/lots/0/query?where=1' ),
	'no lot number'          => array( 'fields' => array( 'number' => 'HOUSE', 'street' => 'ROAD' ) ),
	'a field that is no name' => array( 'fields' => array( 'lot' => 'LOT_ID', 'number' => 'HOUSE', 'street' => 'ROAD) OR (1=1' ) ),
	'nonsense'               => array( 'url' => array( 'x' ), 'fields' => 'x' ),
) as $what => $bad ) {
	same( null, ZJOB_Parcels::clean( $bad + $CONF ), 'not a layer: ' . $what );
}
$c = ZJOB_Parcels::clean( array( 'bbox' => array( 41, 40, 0, 1 ), 'street_types' => array( 'av' => 'ave', 'x y' => 'st', 'k' => array() ), 'label' => "A <b>layer</b>\n" ) + $CONF );
same( str_repeat( "\u{00E9}", 120 ), ZJOB_Parcels::clean( array( 'label' => str_repeat( "\u{00E9}", 200 ) ) + $CONF )['label'], 'a long name is cut between two letters' );
ok( null === $c['bbox'] && array( 'av' => 'ave' ) === $c['street_types'] && false === strpos( $c['label'], '<' ), 'an extent the wrong way round, odd spellings and markup are left out', $c );
set_layer( $CONF );
ok( ZJOB_Parcels::available(), 'set up' );

section( 'Setting it up: the settings screen and the Identity Pack' );
$SAID = array();
function add_settings_error( $s, $code, $m, $t = 'error' ) { $GLOBALS['SAID'][] = $code; }
function check_admin_referer( $a ) { if ( 'zjob_property_lots' !== $a || 'good' !== ( $_POST['_wpnonce'] ?? '' ) ) { throw new Answer( false, 'bad nonce', 403 ); } return 1; }
function wp_die( $m = '' ) { throw new Answer( false, $m, 403 ); }
class ZJOB_Project_Orders {
	const OPT_FORMS = 'zjob_order_forms';
	const OPT_PO    = 'zjob_order_po';
	const OPT_RULES = 'zjob_order_rules';
	public static function flush_memo() {}
}
require_once $zjob . 'class-zjob-parcels-admin.php';
require_once $zjob . 'class-zjob-sign-homes.php'; // the pack writes its numbers too
require_once $zjob . 'class-zjob-ask-finished.php'; // and this setting
require_once $zjob . 'class-zjob-pack.php';
$save = static function ( int $uid, array $post, string $nonce = 'good' ): string {
	$GLOBALS['me']   = $uid;
	$GLOBALS['SAID'] = array();
	$_POST           = $post + array( '_wpnonce' => $nonce );
	try {
		ZJOB_Parcels_Admin::maybe_save();
	} catch ( Answer $a ) {
		$GLOBALS['SAID'][] = 'stopped';
	}
	$_POST         = array();
	$GLOBALS['me'] = 0;
	ZJOB_Parcels::flush_memo();
	return implode( ',', $GLOBALS['SAID'] );
};
$GLOBALS['options'][ ZJOB_Parcels::OPTION ] = array();
$json = json_encode( $CONF + array( 'and' => 'more' ) );
$GLOBALS['people'][99] = array( 'Admin Example', array( 'administrator' ) );
same( array( 'stopped', 'stopped', 'lots_bad' ), array( $save( ALEX, array( 'zjob_lots_action' => 'save', 'zjob_lots' => $json ) ), $save( 99, array( 'zjob_lots_action' => 'save', 'zjob_lots' => $json ), 'bad' ), $save( 99, array( 'zjob_lots_action' => 'save', 'zjob_lots' => '{"url":"http://x"}' ) ) ), 'refused: not an administrator, no nonce, not a layer' );
ok( ! ZJOB_Parcels::available() && 'lots_saved' === $save( 99, array( 'zjob_lots_action' => 'save', 'zjob_lots' => $json ) ) && ZJOB_Parcels::available() && ! isset( $GLOBALS['options'][ ZJOB_Parcels::OPTION ]['and'] ), 'saved, and only what is known of it' );
$boxes = array( 'label' => 'Example lots', 'url' => $CONF['url'], 'fields' => $CONF['fields'] + array( 'order' => 'not a name' ), 'bbox' => array( 'south' => '39,5', 'north' => '40.5', 'west' => '-100.5', 'east' => '-99.5' ), 'street_types' => "avn = ave\nroad\n Bvd. = blvd" );
same( 'lots_saved,lots_left', implode( ',', array_reverse( explode( ',', $save( 99, array( 'zjob_lots_action' => 'save', 'zjob_lots' => $boxes ) ) ) ) ), 'typed in boxes: saved, and what could not be read is named' );
$c = $GLOBALS['options'][ ZJOB_Parcels::OPTION ];
same( array( $CONF['url'], $CONF['fields']['lot'], '', array( 39.5, 40.5, -100.5, -99.5 ), array( 'avn' => 'ave', 'bvd' => 'blvd' ) ), array( $c['url'], $c['fields']['lot'], $c['fields']['order'], $c['bbox'], $c['street_types'] ), 'as the layer is kept' );
same( 'lots_bad', $save( 99, array( 'zjob_lots_action' => 'save', 'zjob_lots' => array( 'fields' => array( 'street' => '' ) ) + $boxes ) ), 'a needed field left empty' );
ok( 'lots_removed' === $save( 99, array( 'zjob_lots_action' => 'remove' ) ) && ! ZJOB_Parcels::available(), 'and switched off again' );
$pack = array( 'territories' => array( 'property_lots' => $CONF ) );
$kept = ZJOB_Pack::snapshot( $pack );
$rows = ZJOB_Pack::preview( $pack );
ok( 1 === count( $rows ) && 'territories' === $rows[0]['file'] && 'property_lots' === $rows[0]['path'] && false !== strpos( $rows[0]['to'], $CONF['url'] ), 'a pack says what it would set, and to what address', $rows );
ZJOB_Pack::apply( $pack );
ZJOB_Parcels::flush_memo();
ok( ZJOB_Parcels::available(), 'applied' );
ZJOB_Pack::restore( $kept );
ZJOB_Parcels::flush_memo();
ok( ! ZJOB_Parcels::available() && ! array_key_exists( ZJOB_Parcels::OPTION, $GLOBALS['options'] ), 'and put back to not set at all' );
$bad = ZJOB_Pack::plan( array( 'territories' => array( 'property_lots' => array( 'url' => 'https://maps.example.com/x' ) ) ) );
ok( ! $bad['write'] && 'territories.property_lots' === $bad['refused'][0]['path'], 'one that is no layer is refused, and said' );
set_layer( $CONF );

section( 'What is asked, and what is kept' );
$from_layer = new ReflectionMethod( 'ZJOB_Parcels', 'lot_from' );
$from_layer->setAccessible( true );
$long = $from_layer->invoke( null, array( 'attributes' => array( 'LOT_ID' => 'S-9', 'HOUSE' => 9, 'ROAD' => str_repeat( 'é', 80 ) ), 'geometry' => array( 'rings' => array( array( array( -100.0, 40.0 ), array( -99.999, 40.0 ), array( -99.999, 40.001 ) ) ) ) ) );
same( str_repeat( 'é', 64 ), $long['street'], 'a street name longer than its column is cut between two letters, never inside one' );
ok( true === ZJOB_Parcels::ensure( 40.0, -100.0, 60, true ) && 4 === lots_kept(), 'the lots around a point are read and kept', lots_kept() );
ok( count( $ASKED ) <= ZJOB_Parcels::MAX_FETCH && $ASKED[0][0] === $CONF['url'], 'in a few requests to that address', count( $ASKED ) );
$q = $ASKED[0][1];
same( array( 'where', 'geometry', 'geometryType', 'inSR', 'spatialRel', 'outFields', 'returnGeometry', 'outSR', 'geometryPrecision', 'orderByFields', 'resultOffset', 'resultRecordCount', 'f' ), array_keys( $q ), 'only these are sent' );
ok( '1=1' === $q['where'] && 1 === preg_match( '/^-?\d+\.\d{6}(,-?\d+\.\d{6}){3}$/', $q['geometry'] ) && 'LOT_ID,HOUSE,ROAD,KIND,POST,HOMES' === $q['outFields'], 'a box of coordinates and the names of the fields, nothing else', $q );
$n = count( $ASKED );
flush_all();
ok( true === ZJOB_Parcels::ensure( 40.0, -100.0, 60, true ) && $n === count( $ASKED ), 'a second time: from what is kept' );
$wpdb->query( "UPDATE wp_zdz_parcel_cells SET fetched_at = '2020-01-01 00:00:00', tried_at = '2020-01-01 00:00:00'" );
flush_all();
ZJOB_Parcels::ensure( 40.0, -100.0, 60, true );
ok( count( $ASKED ) > $n, 'read again when it is old' );
$LAYER_WAS = $LAYER;
unset( $LAYER['44'] );
$wpdb->query( "UPDATE wp_zdz_parcel_cells SET fetched_at = '2020-01-01 00:00:00', tried_at = '2020-01-01 00:00:00'" );
flush_all();
ZJOB_Parcels::ensure( 40.0, -100.0, 60, true );
same( 3, lots_kept(), 'a lot the layer no longer has is dropped' );
$LAYER = $LAYER_WAS;
$MODE  = 'empty';
$wpdb->query( "UPDATE wp_zdz_parcel_cells SET fetched_at = '2020-01-01 00:00:00', tried_at = '2020-01-01 00:00:00'" );
flush_all();
ZJOB_Parcels::ensure( 40.0, -100.0, 60, true );
same( 3, lots_kept(), '"no lots" where lots are known is not believed' );
$MODE = 'ok';

set_layer( $CONF );
ok( 0 === lots_kept(), 'another layer: what the last one said is forgotten' );
foreach ( array( 'down', 'error' ) as $m ) {
	set_layer( $CONF );
	$MODE = $m;
	same( false, ZJOB_Parcels::ensure( 40.0, -100.0, 60, true ), 'the layer is ' . $m . ': it did not give them' );
	$n = count( $ASKED );
	flush_all();
	ok( null === ZJOB_Parcels::ensure( 40.0, -100.0, 60, true ) && $n === count( $ASKED ), 'and it is not asked again for an hour' );
	$wpdb->query( "UPDATE wp_zdz_parcel_cells SET tried_at = '2020-01-01 00:00:00'" );
	$MODE = 'ok';
	flush_all();
	ok( true === ZJOB_Parcels::ensure( 40.0, -100.0, 60, true ), 'then it is' );
}
set_layer( $CONF );
same( null, ZJOB_Parcels::ensure( 40.0, -100.0, 60, false ), 'a page only looks at what is kept' );
ok( ! $ASKED, 'and asks nobody' );
$PAGE = 3;
ok( true === ZJOB_Parcels::ensure( 40.0, -100.0, 60, true ) && 4 === lots_kept(), 'more lots than one answer holds: page by page' );
set_layer( $CONF );
$PAGE = 1; // three pages are not enough for a whole box
ZJOB_Parcels::$budget = 50;
ZJOB_Parcels::ensure( 40.0, -100.0, 60, true );
ok( count( $ASKED ) > 4 && count( $ASKED ) < 60, 'more than the pages one box may have: a cell at a time, and no further', count( $ASKED ) );
unset( $PAGE, $GLOBALS['PAGE'] );
set_layer( $CONF );
ZJOB_Parcels::$budget = 1;
ZJOB_Parcels::ensure( 40.0, -100.0, 700, true );
same( 1, count( $ASKED ), 'one press reads only so many boxes' );
ZJOB_Parcels::$budget = ZJOB_Parcels::MAX_FETCH;
set_layer( $CONF );
ZJOB_Parcels::$deadline = 0.0;
ZJOB_Parcels::ensure( 40.0, -100.0, 60, true );
same( 0, count( $ASKED ), 'and waits only so long' );
ZJOB_Parcels::$deadline = ZJOB_Parcels::DEADLINE;

section( 'The request itself' );
class ZDZ_Outbound {
	public static $calls = array();
	public static function send( ...$a ) { self::$calls[] = $a; return array( 'code' => 200, 'body' => layer( $a[1], $a[2]['body'] ) ); }
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
set_layer( $CONF );
ZJOB_Parcels::$fetch = null;
ok( true === ZJOB_Parcels::ensure( 40.0, -100.0, 60, true ), 'through the platform\'s own safe call' );
$c = ZDZ_Outbound::$calls[0];
ok( 'POST' === $c[0] && false === strpos( $c[1], '?' ) && false === $c[3] && 2 === $c[4] && $c[2]['timeout'] <= ZJOB_Parcels::TIMEOUT, 'the place goes in the body, never in the address; no private address; two redirects at most', array( $c[0], $c[1], $c[3], $c[4], $c[2]['timeout'] ) );
ZJOB_Parcels::$fetch = 'layer';

section( 'Where a point is' );
flush_all();
$lots = ZJOB_Parcels::lots_near( 40.0, -100.0, 200 );
$in   = static function ( float $e, float $n, ?float $acc ) use ( $lots ): array {
	$p = at( $e, $n );
	$r = ZJOB_Parcels::locate( $p[0], $p[1], $acc, $lots );
	return array( $r['in'][0] ?? '', $r['sure'] );
};
same( array( 'S40', true ), $in( 10, 25, 5.0 ), 'the middle of a lot' );
same( array( 'S40', false ), $in( 18, 25, 5.0 ), 'two metres from the line' );
same( array( 'S40', false ), $in( 10, 25, 9.0 ), 'a fix no better than the way to the edge' );
same( array( 'S40', true ), $in( 10, 25, null ), 'no stated error: only well inside' );
same( array( 'S40', false ), $in( 6, 25, null ), 'and not six metres from the edge' );
same( array( '', false ), $in( 10, 2, 3.0 ), 'in the road' );
$sq = static function ( float $a, float $b ): array {
	return array( at( $a, $a ), at( $b, $a ), at( $b, $b ), at( $a, $b ) );
};
$p = at( 15, 15 );
ok( null === ZJOB_Parcels::inside( $p[0], $p[1], array( $sq( 0, 30 ), $sq( 10, 20 ) ) ) && null !== ZJOB_Parcels::inside( $p[0], $p[1], array( $sq( 0, 30 ) ) ), 'a hole in a lot is not in it' );
$p = at( 10, 0 );
ok( abs( 10.0 - ZJOB_Parcels::distance_to( $p[0], $p[1], $lots['S40'] ) ) < 0.2, 'how far a point is from a lot', ZJOB_Parcels::distance_to( $p[0], $p[1], $lots['S40'] ) );

section( 'An address against the lots' );
$of = static function ( string $a ) use ( $lots ): array {
	return ZJOB_Parcels::lots_of_address( $a, $lots );
};
foreach ( array(
	array( '40 Sample Ln, Springfield, NY 10001', array( 'S40' ), 'as it is written' ),
	array( '40 SAMPLE LANE', array( 'S40' ), 'the street word written out' ),
	array( '40 Sample La', array( 'S40' ), 'the region\'s own spelling' ),
	array( '40 Sample Ln Apt 2', array( 'S40' ), 'with a unit' ),
	array( '40 Sample St', array(), 'another kind of street' ),
	array( '40 Sample Hollow Ln', array(), 'a longer street name' ),
	array( '40 Sample Ln, Northtown, NY 10002', array(), 'another postcode' ),
	array( '41 Sample Ln', array(), 'a number no lot has' ),
	array( '40 1/2 Sample Ln', array(), 'a fraction the lot does not carry' ),
	array( 'Sample Ln', array(), 'no number' ),
) as $t ) {
	same( $t[1], $of( $t[0] ), $t[2] );
}
ok( '40 Sample Ln' === ZJOB_Parcels::bare( '40A Sample Ln' ) && '40 Sample Ln' === ZJOB_Parcels::bare( '40 1/2 Sample Ln' ) && '40 Sample Ln' === ZJOB_Parcels::bare( '40 Sample Ln' ), 'a number without its letter or fraction' );
ok( ZJOB_Parcels::between( '39A Sample Ln', $lots['S40'], $lots ) === false && ! ZJOB_Parcels::between( '42 Sample Ln', $lots['S40'], $lots ), 'the other side of the road and the next lot are not between' );
ok( ZJOB_Parcels::extra_words( '40 Sample Ln Apt 2', $lots['S40'] ) && ZJOB_Parcels::extra_words( '40 Sample Ln, rear cottage', $lots['S40'] ) && ! ZJOB_Parcels::extra_words( '40 Sample Ln, Springfield, NY 10001', $lots['S40'] ), 'an address that says more than its lot: several homes on it' );

section( 'Told apart by the lot: two neighbours, one worker, one morning' );
$GLOBALS['tz'] = 'UTC';
const DAY = '2026-10-14';
$AD  = array( '40' => '40 Sample Ln, Springfield, NY 10001', '42' => '42 Sample Ln, Springfield, NY 10001', '38' => '38 Sample Ln, Springfield, NY 10001' );
place( $AD['40'], at( 14, 0 ) ); // both points are in the road, the first one slid towards the other house
place( $AD['42'], at( 30, 0 ) );
place( $AD['38'], at( -10, 0 ) );
list( $e40, $P40 ) = quote( ALEX, 'Casey Exampleton', '40 Sample Ln', array( 'doc_number' => '1001' ) );
list( $e42, $P42 ) = quote( JORDAN, 'Riley Sampleford', '42 Sample Ln', array( 'doc_number' => '1002' ) );
ZJOB_Project_Locate::refresh( $P40 );
ZJOB_Project_Locate::refresh( $P42 );
$visit = array( 'scheduled_start_utc' => DAY . ' 09:00:00', 'scheduled_end_utc' => DAY . ' 11:00:00', 'scheduled_tz' => 'UTC' );
$n40   = 0;
/** The photos [ east, north, time, accuracy ] of one worker on that morning; what the matcher says of the first, looking for number 40's. */
function morning( array $photos, array $more40 = array(), array $more42 = array() ): string {
	global $wpdb, $e40, $e42, $AD, $visit;
	$wpdb->query( 'DELETE FROM wp_zdz_jobs' );
	$wpdb->query( 'DELETE FROM wp_zdz_job_media' );
	$wpdb->query( 'DELETE FROM wp_zdz_user_media' );
	$j   = job( $e40, ALEX, SAM, 'Casey Exampleton', $AD['40'], $more40 + $visit );
	job( $e42, JORDAN, SAM, 'Riley Sampleford', $AD['42'], $more42 + $visit );
	$ids = array();
	foreach ( $photos as $p ) {
		$ids[] = photo( $p[4] ?? SAM, at( $p[0], $p[1] ), DAY . ' ' . $p[2], array( 'meta' => array( 'gps_accuracy' => $p[3] ) ) );
	}
	flush_all();
	ZJOB_Media::find_candidates( ZJOB_Handoff::get( $j ) );
	$r = $wpdb->get_row( $wpdb->prepare( 'SELECT match_method, confidence FROM wp_zdz_job_media WHERE job_id = %d AND media_id = %d', $j, $ids[0] ), ARRAY_A );
	return $r ? $r['match_method'] . ' ' . $r['confidence'] : 'none';
}
same( 'schedule confirmed', morning( array( array( 15, 25, '10:00:00', 3.0 ) ) ), 'well inside this lot: this house\'s, though half way between the two points' );
same( 'schedule suggested', morning( array( array( 25, 25, '10:00:00', 3.0 ) ) ), 'well inside the neighbour\'s: a person says' );
$GLOBALS['options'][ ZJOB_Parcels::OPTION ] = array();
same( 'schedule suggested', morning( array( array( 21, 25, '10:00:00', 3.0 ) ) ), 'without lots the same photo as the first, near enough: a person says' );
$GLOBALS['options'][ ZJOB_Parcels::OPTION ] = $CONF;
same( 'schedule suggested', morning( array( array( 19, 25, '10:00:00', 12.0 ) ) ), 'at the line, with a vague fix and nothing else to go by: a person says' );
same( 'schedule confirmed', morning( array( array( 19, 25, '10:00:00', 12.0 ), array( 10, 25, '09:55:00', 3.0 ), array( 11, 24, '10:04:00', 3.0 ) ) ), 'the same person stood at this house just before and just after: this one\'s' );
same( 'schedule suggested', morning( array( array( 19, 25, '10:00:00', 12.0 ), array( 10, 25, '09:55:00', 3.0 ), array( 30, 24, '10:04:00', 3.0 ) ) ), 'at this house before and at the neighbour\'s after: a person says' );
same( 'schedule suggested', morning( array( array( 19, 25, '10:00:00', 12.0 ), array( 10, 25, '09:20:00', 3.0 ), array( 11, 24, '10:40:00', 3.0 ) ) ), 'photos forty minutes away say nothing' );
same( 'schedule suggested', morning( array( array( 19, 25, '10:00:00', 12.0 ), array( 10, 25, '09:55:00', 3.0, ROBIN ), array( 11, 24, '10:04:00', 3.0, ROBIN ) ) ), 'nor do somebody else\'s' );
$LAYER['40'][4] = array( 'HOMES' => 2 );
set_layer( $CONF );
same( 'schedule suggested', morning( array( array( 15, 25, '10:00:00', 3.0 ) ) ), 'two homes on this lot: the lot does not say which' );
$LAYER = $LAYER_WAS;
set_layer( $CONF );
$MODE = 'down';
same( 'schedule suggested', morning( array( array( 21, 25, '10:00:00', 3.0 ) ) ), 'the layer down: by the hours and the distances, as with none' );
$MODE = 'ok';
set_layer( $CONF );
same( 'schedule confirmed', morning( array( array( 25, 25, '10:00:00', 3.0 ) ), array(), array( 'scheduled_start_utc' => '2026-11-20 09:00:00', 'scheduled_end_utc' => '2026-11-20 11:00:00' ) ), 'the neighbour due another month: nobody else\'s visit it could be' );

section( 'The hourly pass: photos nobody filed' );
$wpdb->query( 'DELETE FROM wp_zdz_jobs' );
$wpdb->query( 'DELETE FROM wp_zdz_job_media' );
$wpdb->query( 'DELETE FROM wp_zdz_user_media' );
$j40 = job( $e40, ALEX, SAM, 'Casey Exampleton', $AD['40'] );
$j42 = job( $e42, JORDAN, ROBIN, 'Riley Sampleford', $AD['42'] );
ZJOB_Photo_Places::$now = strtotime( '2026-11-01 00:00:00 UTC' );
$place_of = static function ( int $mid ) use ( $wpdb ): string {
	$r = $wpdb->get_row( $wpdb->prepare( 'SELECT project_id, how, tries FROM wp_zdz_photo_places WHERE media_id = %d', $mid ), ARRAY_A );
	$w = array( $GLOBALS['P40'] => '40', $GLOBALS['P42'] => '42', '' => '-' );
	return $r ? $r['how'] . ' ' . $w[ $r['project_id'] ] : 'waiting';
};
$fix = static function ( float $acc, array $more = array() ): array {
	return array( 'meta' => $more + array( 'gps_accuracy' => $acc ) );
};
$p1 = photo( SAM, at( 15, 25 ), DAY . ' 10:00:00', $fix( 3.0 ) );   // on 40's lot
$p2 = photo( SAM, at( 25, 25 ), DAY . ' 10:01:00', $fix( 3.0 ) );   // on 42's
$p3 = photo( QUINN, at( 50, 25 ), DAY . ' 10:02:00', $fix( 3.0 ) ); // on 44's: nobody's Project
$p4 = photo( SAM, at( 12, 3 ), DAY . ' 10:03:00', $fix( 5.0 ) );    // in the road before 40, by who works there
$p5 = photo( QUINN, at( 12, 3 ), DAY . ' 10:04:00', $fix( 5.0 ) );  // the same, by somebody with no part in it
$p6 = photo( SAM, at( 15, 25 ), DAY . ' 10:05:00', $fix( 3.0, array( 'for' => array( 'app' => 'route-planner', 'kind' => 'sign' ) ) ) );
$p7 = photo( SAM, at( 15, 25 ), DAY . ' 10:06:00', $fix( 3.0 ) );
$wpdb->insert( 'wp_zdz_project_media', array( 'project_id' => $P42, 'media_id' => $p7, 'how' => 'own', 'added_by' => SAM, 'added_at' => '2026-10-15 09:00:00' ) );
$p8 = photo( SAM, at( 15, 25 ), '2026-10-30 10:00:00', $fix( 3.0 ) ); // two days old
flush_all();
$n = ZJOB_Photo_Places::sweep();
same( 7, $n, 'the photos a week old are decided, the younger one waits' );
same( array( 'lot 40', 'lot 42', 'none -', 'none -', 'none -', 'linked -', 'linked -', 'waiting' ), array_map( $place_of, array( $p1, $p2, $p3, $p4, $p5, $p6, $p7, $p8 ) ), 'on a Project\'s lot: that Project\'s; on no Project\'s lot, or in the road between two homes: nobody\'s; said already: left alone' );
same( 0, ZJOB_Photo_Places::sweep(), 'decided once' );
$wpdb->query( "UPDATE wp_zdz_photo_places SET decided_at = '2026-01-01 00:00:00'" );
same( 3, ZJOB_Photo_Places::sweep(), 'what nothing bore out is asked about again a day later' );
$wpdb->query( "UPDATE wp_zdz_photo_places SET decided_at = '2026-01-01 00:00:00', tries = " . ZJOB_Photo_Places::MAX_TRIES . " WHERE how = 'none'" );
same( 0, ZJOB_Photo_Places::sweep(), 'a few times, then no more' );

section( 'What a placement changes' );
planner_says( array() );
$sees = static function ( string $pid, int $uid, int $mid ): bool {
	flush_all();
	return in_array( $mid, ids( ZJOB_Project_Photos::near_project( Zjob_Project::get( $pid ), $uid, 60 ) ), true );
};
ok( $sees( $P40, ALEX, $p1 ) && $sees( $P40, QUINN, $p1 ), 'on its own Project it shows as before' );
ok( ! $sees( $P42, QUINN, $p1 ) && ! $sees( $P42, ROBIN, $p1 ), 'on the neighbour\'s it no longer does' );
ok( $sees( $P42, ALEX, $p1 ) && $sees( $P42, SAM, $p1 ) && $sees( $P42, MORGAN, $p1 ), 'but for the people of its own Project and whoever took it' );
flush_all();
ok( array( $P42 ) === ZJOB_Photo_Relevance::links( array( $p7 ) )[ $p7 ]['projects'] && ZJOB_Photo_Relevance::links( array( $p1 ) )[ $p1 ]['placed'], 'a person\'s word stands before a placement' );
$wpdb->insert( 'wp_zdz_project_media', array( 'project_id' => $P42, 'media_id' => $p1, 'how' => 'own', 'added_by' => SAM, 'added_at' => '2026-11-15 09:00:00' ) );
flush_all();
same( array( $P42 ), ZJOB_Photo_Relevance::links( array( $p1 ) )[ $p1 ]['projects'], 'also when it comes later' );
$named = static function ( string $pid, int $uid ): array {
	flush_all();
	return ids( ZJOB_Project_Photos::named_project( Zjob_Project::get( $pid ), $uid, 60 ) );
};
$p9  = photo( SAM, at( 15, 25 ), DAY . ' 10:07:00', array( 'privacy' => 'team' ) + $fix( 3.0, array( 'tags' => array( 'Riley Sampleford' ) ) ) );  // on 40's lot, and tagged with 42's customer
$p10 = photo( SAM, at( 15, 25 ), DAY . ' 10:08:00', array( 'privacy' => 'team', 'description' => 'Panels for Riley Sampleford' ) + $fix( 3.0 ) );
$p11 = photo( SAM, at( 15, 25 ), DAY . ' 10:09:00', array( 'privacy' => 'team' ) + $fix( 3.0, array( 'tags' => array( 'Riley Sampleford' ) ) ) );
$wpdb->insert( 'wp_zdz_project_media', array( 'project_id' => $P40, 'media_id' => $p11, 'how' => 'own', 'added_by' => SAM, 'added_at' => '2026-10-15 09:00:00' ) );
flush_all();
$then                    = ZJOB_Photo_Places::$now;
ZJOB_Photo_Places::$now = strtotime( '2026-12-01 00:00:00 UTC' );
ZJOB_Photo_Places::sweep();
ZJOB_Photo_Places::$now = $then;
same( array( 'lot 40', 'lot 40', 'linked -' ), array_map( $place_of, array( $p9, $p10, $p11 ) ), 'where they were taken' );
same( array( $p9, $p10 ), array_values( array_intersect( array( $p9, $p10, $p11 ), $named( $P42, ROBIN ) ) ), 'a photo that names the customer shows on their Project, wherever it was taken; one a person put on another Project does not' );

section( 'By nearness alone, with no layer of lots' );
$GLOBALS['options'][ ZJOB_Parcels::OPTION ] = array();
$again = static function ( array $photos ) use ( $wpdb, $place_of ): array {
	$wpdb->query( 'DELETE FROM wp_zdz_photo_places' );
	$wpdb->query( 'DELETE FROM wp_zdz_user_media' );
	unset( $GLOBALS['options'][ ZJOB_Photo_Places::OPT_MARK ] );
	$ids = array();
	foreach ( $photos as $p ) {
		$ids[] = photo( $p[2], at( $p[0], $p[1] ), DAY . ' 10:00:00', array( 'meta' => array( 'gps_accuracy' => 4.0 ) ) );
	}
	flush_all();
	ZJOB_Photo_Places::sweep();
	return array_map( $place_of, $ids );
};
same( array( 'near 40', 'none -', 'none -', 'none -' ), $again( array( array( 6, 2, SAM ), array( 6, 2, QUINN ), array( 22, 5, SAM ), array( 14, -45, SAM ) ) ), 'close to one address, clearly nearer than any other, by someone who worked there; else nobody\'s' );

section( 'Who a house was sold to since' );
$GLOBALS['options'][ ZJOB_Parcels::OPTION ] = $CONF;
$wpdb->query( "UPDATE wp_zdz_work_items SET created_at = '2024-01-01 09:00:00'" );
$wpdb->query( "UPDATE wp_zdz_jobs SET created_at = '2024-01-02 09:00:00'" );
$wpdb->query( "UPDATE wp_zest_estimates SET created_at = '2024-01-01 09:00:00'" );
ZJOB_Project_Locate::refresh( $P40 );
ZJOB_Project_Locate::refresh( $P42 );
same( array( 'none -', 'lot 40' ), $again( array( array( 12, 25, QUINN ), array( 12, 25, SAM ) ) ), 'a Project begun over a year before the photo: only with its taker\'s own work on it' );

section( 'When something cannot be read' );
$wpdb->query( 'DELETE FROM wp_zdz_photo_places' );
unset( $GLOBALS['options'][ ZJOB_Photo_Places::OPT_MARK ] );
foreach ( array( 'wp_zdz_project_media', 'wp_zdz_parcel_cells', 'wp_zjob_project_places', 'wp_zdz_job_media' ) as $t ) {
	$wpdb->fail = $t;
	flush_all();
	ZJOB_Photo_Places::sweep();
	$wpdb->fail = '';
	same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zdz_photo_places' ), $t . ' unread: every photo waits for the next pass' );
}
flush_all();
same( 2, ZJOB_Photo_Places::sweep(), 'which then decides about each of them' );
$wpdb->fail = 'wp_zdz_photo_places';
flush_all();
same( null, ZJOB_Photo_Relevance::links( array( (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zdz_user_media' ) ) ), 'the placements unread: whose a photo is is not known' );
$wpdb->fail = '';
$ran = 0;
add_filter( 'zjob_property_lots', static function ( $x ) use ( &$ran ) {
	$ran++;
	return $x;
} );
flush_all();
ZJOB_Photo_Places::cron();
ok( $ran > 0, 'the hourly event runs it' );

finish();
