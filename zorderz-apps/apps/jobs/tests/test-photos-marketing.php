<?php
/**
 * "Photos taken here" around a sign, a trailer or a walk: which photos, for whom, and why each is there.
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/photos-kit.php';

$S1 = array( 40.0, -100.0 );        // sign 1, at a corner
$S2 = away( $S1, 0, 300 );          // sign 2
$A_AT = array( 40.4, -100.4 );
place( '1 Sample Ln, Springfield, NY 10001', $A_AT );
list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '1 Sample Ln', array( 'doc_number' => '1001' ) );
list( $eB, $B ) = quote( JORDAN, 'Riley Sampleford', '3 Sample Ln', array( 'doc_number' => '1002' ) );
const IN  = '2026-10-10 12:00:00';
const OUT = '2026-10-20 12:00:00';
$N               = array();
$N['proof']      = photo( ALEX, away( $S1, 1 ), '2026-10-09 08:00:00', array( 'source_app' => 'zdz-route-planner', 'meta' => array( 'mkt' => array( 'role' => 'sign' ) ) ) ); // before the span: it is the proof
$N['mine']       = photo( ALEX, away( $S1, 12 ), IN );
$N['mine near']  = photo( ALEX, away( $S2, 3 ), IN );
$N['of A']       = photo( SAM, away( $S1, 20 ), IN );                                 // a photo of Alex's own sale
$N['of B']       = photo( SAM, away( $S1, 21 ), IN );                                 // of somebody else's
$N['of none']    = photo( SAM, away( $S1, 22 ), IN, array( 'privacy' => 'team' ) );
$N['late']       = photo( ALEX, away( $S1, 4 ), OUT );
$N['too far']    = photo( ALEX, away( $S1, 80 ), IN );
$N['their sign'] = photo( JORDAN, away( $S1, 5 ), IN, array( 'meta' => array( 'for' => array( 'app' => 'route-planner', 'kind' => 'sign' ) ) ) );
$N['pick-up']    = photo( ALEX, away( $S1, 6 ), IN, array( 'meta' => array( 'for' => array( 'app' => 'route-planner', 'kind' => 'trailer_end' ) ) ) );
$N['never']      = photo( ALEX, away( $S1, 7 ), IN );
$N['never wp']   = photo( ALEX, away( $S1, 7 ), IN, array( 'wp_attachment_id' => 77 ) );
$N['no photo']   = photo( ALEX, away( $S1, 8 ), IN, array( 'meta' => array( 'provenance' => array( 'verdict' => 'not_a_photo' ) ) ) );
$N['paper']      = photo( ALEX, away( $S1, 8 ), IN, array( 'media_type' => 'document', 'filename' => 'list.pdf' ) );
$N['home sign']  = photo( SAM, away( $S1, 9 ), IN, array( 'privacy' => 'team' ) );
foreach ( array( array( $A, $N['of A'] ), array( $B, $N['of B'] ), array( $A, $N['home sign'] ) ) as $l ) {
	$wpdb->insert( 'wp_zdz_project_media', array( 'project_id' => $l[0], 'media_id' => $l[1], 'how' => 'own', 'added_by' => SAM, 'added_at' => '2026-10-11 09:00:00' ) );
}
planner_says( array( $N['home sign'] => array( 'project' => $A, 'kind' => 'home_sign' ) ) );

$SAYS = array(
	'signs:60'   => array(
		'key'      => 'signs:60',
		'app'      => 'route-planner',
		'spans'    => array(
			array( 'name' => 'sign 1', 'at' => array( $S1[0], $S1[1], 30 ), 'from' => '2026-10-10 00:00:00', 'to' => '2026-10-12 00:00:00' ),
			array( 'name' => 'sign 2', 'at' => array( $S2[0], $S2[1], 30 ), 'from' => '2026-10-10 00:00:00', 'to' => '2026-10-12 00:00:00' ),
		),
		'proof'    => array( $N['proof'] ),
		'never'    => array( $N['never'] ),
		'never_wp' => array( 77 ),
	),
	'hangers:61' => array( 'key' => 'hangers:61', 'app' => 'doorhangers', 'spans' => array( array( 'name' => 'the north side', 'box' => array( $S1[0] - 0.001, $S1[1] - 0.001, $S1[0] + 0.001, $S1[1] + 0.001 ), 'from' => '2026-10-10 00:00:00', 'to' => '2026-10-12 00:00:00' ) ) ),
	'signs:62'   => array( 'key' => 'signs:62', 'app' => 'route-planner', 'never_unread' => true, 'spans' => array() ),
	'signs:63'   => array( 'key' => 'signs:63', 'app' => 'route-planner' ),
	'signs:64'   => array( 'key' => 'signs:60' ), // an answer about another item
);
add_filter( 'zdz_marketing_where', static function ( $prev, $uid, $key ) {
	return in_array( $uid, array( ALEX, MORGAN, VIEWER, DEVICE ), true ) ? ( $GLOBALS['SAYS'][ $key ] ?? $prev ) : $prev;
}, 10, 3 );

section( 'Who may ask' );
ok( ZJOB_Marketing_Photos::may_see( MORGAN ) && ! ZJOB_Marketing_Photos::may_see( ALEX ), 'until there is a marketing page here, only who runs the business' );
if ( ! class_exists( 'ZJOB_Marketing' ) ) { // declared here, not before
	class ZJOB_Marketing { public static function may_see( $uid ) { return in_array( $uid, array( ALEX, JORDAN, MORGAN, VIEWER, DEVICE ), true ); } }
}
ok( ZJOB_Marketing_Photos::may_see( ALEX ) && ! ZJOB_Marketing_Photos::may_see( SAM ), 'then whoever that page is open to' );
ok( ! ZJOB_Marketing_Photos::may_see( VIEWER ) && ! ZJOB_Marketing_Photos::may_see( DEVICE ), 'never a Privacy View account or the shared device, whatever it says' );
$req = static function ( int $u, $key, string $nonce = 'good' ): Answer {
	return ask( array( 'ZJOB_Marketing_Photos', 'ajax' ), $u, array( 'key' => $key ), $nonce );
};
same( array( 200, 403, 403, 403, 404, 404, 404, 404 ), array( $req( ALEX, 'signs:60' )->code_, $req( ALEX, 'signs:60', 'bad' )->code_, $req( SAM, 'signs:60' )->code_, $req( VIEWER, 'signs:60' )->code_, $req( JORDAN, 'signs:60' )->code_, $req( ALEX, 'signs:62' )->code_, $req( ALEX, 'signs:64' )->code_, $req( ALEX, "signs:60' OR 1" )->code_ ),
	'refused: no nonce, no marketing, Privacy View; nothing for an item its app does not answer for, one whose list of photos to keep out is not known, an answer about another item, no key' );
$k = array( 'ZJOB_Marketing_Photos', 'valid_key' );
ok( 'trailer:12' === $k( 'trailer:12' ) && '' === $k( 'pvtest:1' ) && '' === $k( 'signs:0' ) && '' === $k( 'signs:1x' ) && '' === $k( array() ) && '' === $k( str_repeat( 'a', 50 ) . ':1' ), 'what is a key' );

section( 'Which photos' );
$who = static function ( int $u, string $key ) use ( $req, $N ): array {
	$back = array_flip( $N );
	return array_map( static function ( $i ) use ( $back ) {
		return $back[ $i ];
	}, array_column( $req( $u, $key )->data['items'], 'media_id' ) );
};
same( array( 'proof', 'mine near', 'mine', 'of A' ), $who( ALEX, 'signs:60' ), 'its proof first, then the nearest: one\'s own and those of one\'s own Projects; nobody else\'s' );
same( array( 'proof', 'mine near', 'home sign', 'mine', 'of A', 'of B', 'of none' ), array_values( array_diff( $who( MORGAN, 'signs:60' ), array( 'their sign' ) ) ), 'who runs the business: all that were taken there' );
$i = $req( ALEX, 'signs:60' )->data['items'];
ok( 'Proof' === $i[0]['why'] && true === $i[0]['proof'] && '3 m from sign 2' === $i[1]['why'] && '12 m from sign 1' === $i[2]['why'], 'each says why it is there', array_column( $i, 'why' ) );
ok( false === strpos( json_encode( $i ), 'gps' ) && false === strpos( json_encode( $i ), 'raw-' ) && false === strpos( json_encode( $i ), 'uploads' ), 'no place and no file address in the answer' );
$i = $req( ALEX, 'hangers:61' )->data['items'];
ok( $i && 'In the area of the north side' === $i[0]['why'] && null === $i[0]['distance_m'], 'a walk has an area, not a distance', $i[0] ?? null );
ok( ! in_array( 'too far', $who( ALEX, 'signs:60' ), true ) && ! in_array( 'late', $who( ALEX, 'signs:60' ), true ), 'not one taken out of reach or after it was picked up' );
$r = $req( ALEX, 'signs:63' )->data;
ok( array() === $r['items'] && '' !== $r['reason'], 'nothing to match yet is said', $r['reason'] );
ZDZ_Business_Profile::$metric = false;
same( '40 ft from sign 1', $req( ALEX, 'signs:60' )->data['items'][2]['why'], 'in the business\'s own units' );
ZDZ_Business_Profile::$metric = true;

section( 'When something cannot be read' );
$wpdb->fail = 'wp_zdz_project_media';
$r          = $req( ALEX, 'signs:60' )->data;
same( array( 'proof', 'mine near', 'mine' ), array_map( static function ( $x ) use ( $N ) {
	return array_search( $x['media_id'], $N, true );
}, $r['items'] ), 'whose the others are is not known: its proof and one\'s own' );
ok( ! empty( $r['unchecked'] ) && false !== strpos( $r['reason'], 'its proof and your own' ), 'and it is said', $r['reason'] );
$wpdb->fail = 'gps_lat BETWEEN';
$r          = $req( ALEX, 'signs:60' )->data;
ok( array() === $r['items'] && 'The photos could not be read just now.' === $r['reason'], 'the photos unread: said', $r['reason'] );
$wpdb->fail = '';
add_filter( 'zdz_marketing_where', static function () { throw new RuntimeException( 'x' ); }, 20, 3 );
same( 404, $req( ALEX, 'signs:60' )->code_, 'an app that fails: nothing is shown' );

section( 'What an answer may say' );
$ok_span = array( 'name' => "sign <b>1</b>", 'at' => array( 40, -100, 30 ), 'from' => '2026-10-10 00:00:00', 'to' => '2026-10-12 00:00:00' );
$cut     = null;
$sp      = ZJOB_Marketing_Photos::spans_of( array( 'spans' => array( $ok_span,
	array( 'at' => array( 40, -100, 5000 ) ) + $ok_span,                                     // too wide
	array( 'at' => array( 0, 0, 30 ) ) + $ok_span,                                           // no place
	array( 'at' => array( 40, -100 ) ) + $ok_span,
	array( 'from' => '2026-10-13 00:00:00' ) + $ok_span,                                     // ends before it begins
	array( 'to' => 'x' ) + $ok_span,
	array( 'at' => null, 'box' => array( 30, -110, 50, -90 ) ) + $ok_span,                   // half a country
	'x',
) ), $cut );
ok( 1 === count( $sp ) && 'sign 1' === $sp[0]['name'] && false === $cut, 'only places and times that make sense', $sp );
ZJOB_Marketing_Photos::spans_of( array( 'spans' => array_fill( 0, 70, $ok_span ) ), $cut );
ok( true === $cut, 'and only so many' );
same( array( 5, 7 ), ZJOB_Marketing_Photos::ids_of( array( 5, '7', '5', -1, 'x', 1.5, null, '9999999999999' ) ), 'only photo numbers' );

finish();
