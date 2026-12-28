<?php
/**
 * The list an account in Privacy View is given, made by the app's real reads over a real SQL engine.
 *
 *   1  closed until an administrator opens it: refused; opened: the team's photos, newest day first, and nothing that
 *      says whose they are or what they are called;
 *   2  page after page: every photo once, in order, whatever page it asks for; a place from another list ends it;
 *   3  Notes counts only drawings the whole team may see; a day; a kind; a request with a field it may not send is refused;
 *   4  every other request of the app is refused before its handler, and the handler has no way round.
 *
 * Run: php tests/unit/test-media-privacy-view-list.php
 */
define( 'DOING_AJAX', true );
require __DIR__ . '/support/media-harness.php';

$ZMH['roles']    = array( 7 => array( 'zdz_tech' ), 8 => array( 'zdz_sales' ), 20 => array( 'administrator' ), 60 => array( 'administrator' ), 61 => array( 'subscriber' ) );
$ZMH['names']    = array( 7 => 'Alex Sample', 8 => 'Jordan Sample', 20 => 'Morgan Sample', 60 => 'Assistant', 61 => 'Assistant Two' );
$ZMH['initials'] = array( 7 => 'AS', 8 => 'JS', 20 => 'MS', 60 => 'AA' );
$ZMH['pv']       = array( 60, 61 );
$ZMH['clock']    = strtotime( '2026-11-19 15:00:00 UTC' );
for ( $i = 1; $i <= 95; $i++ ) {
	$kind = 0 === $i % 10 ? 'estimate_photo' : ( 0 === $i % 9 ? 'video' : 'photo' );
	zmh_row( $i, $i % 2 ? 7 : 8, 0 === $i % 7 ? 'private' : ( 0 === $i % 5 ? 'public' : 'team' ), date( 'Y-m-d H:i:s', strtotime( '2026-08-01 08:00:00 UTC' ) + $i * 86400 ),
		array( 'media_type' => $kind, 'title' => 'Secret title ' . $i, 'description' => 0 === $i % 3 ? 'Secret note ' . $i : '', 'filename' => 'secret-' . $i . '.jpg', 'gps_lat' => 10.25, 'gps_lng' => 20.5, 'source_app' => 'zdz-camera', 'meta_json' => json_encode( array( 'tags' => array( 'secret tag' ) ) ) ) );
}
$want = array();
foreach ( range( 95, 1 ) as $i ) { if ( 0 !== $i % 7 && 0 !== $i % 10 ) { $want[] = $i; } }
$list = static function ( array $post = array(), int $uid = 60 ) { return zmh_call( 'zml_ajax_list', $uid, $post ); };

$r = $list();
zmh_ok( $r && ! $r->ok && 403 === $r->status, '1  closed: refused' );
$ZMH['options']['zml_privacy_view_mode'] = 'look';
zmh_ok( ZML_Privacy_View::ready() && ZML_Privacy_View::open(), '1  the app can make the list, and it is open' );
$r = $list( array( 'scope' => 'all' ) );
zmh_same( array_slice( $want, 0, 40 ), zmh_ids( $r ), '1  opened: the team\'s photos and clips, newest day first; no private one, no estimate sheet' );
zmh_ok( 'team' === $r->data['scope'] && true === $r->data['pv'] && false === $r->data['is_admin'], '1  never the administrators\' list, whatever its role' );
$text = json_encode( $r->data );
foreach ( array( 'ecret', '10.25', '"AS"', '"JS"', 'user_id' ) as $no ) { zmh_ok( false === strpos( $text, $no ), '1  the reply never says ' . $no ); }
zmh_same( array( 'public' ), array_values( array_unique( array_column( $list( array(), 61 )->data['items'], 'privacy' ) ) ), '1  an account that does not use the app: the public list' );

$seen = array();
$post = array();
$n    = 0;
do {
	$r    = $list( $post );
	$seen = array_merge( $seen, zmh_ids( $r ) );
	$post = array( 'cursor' => $r->data['cursor'], 'offset' => 0 );
} while ( $r->data['has_more'] && ++$n < 20 );
zmh_same( $want, $seen, '2  page after page: every photo once, in order' );
$first = $list();
zmh_same( array_slice( $want, 40, 40 ), zmh_ids( $list( array( 'cursor' => $first->data['cursor'], 'offset' => 3 ) ) ), '2  a page is read from its sealed place, not from the number sent beside it' );
zmh_same( array(), zmh_ids( $list( array( 'cursor' => $first->data['cursor'], 'media_type' => 'video' ) ) ), '2  a place in another list ends it' );
zmh_same( array(), zmh_ids( $list( array( 'cursor' => $first->data['cursor'] ), 61 ) ), '2  and so does another account\'s place' );
zmh_same( array_slice( $want, 0, 12 ), zmh_ids( $list( array( 'limit' => '12' ) ) ), '2  the home card\'s page is twelve' );
zmh_same( array_slice( $want, 0, 40 ), zmh_ids( $list( array( 'limit' => '1', 'offset' => '30' ) ) ), '2  no other page size, and no place it names itself' );

$videos = array_values( array_filter( $want, static function ( $i ) { return 0 === $i % 9; } ) );
zmh_same( $videos, zmh_ids( $list( array( 'media_type' => 'video' ) ) ), '3  the clips' );
$day = $list( array( 'when' => '2026-10-29' ) );
zmh_ok( array( 89 ) === zmh_ids( $day ) && '2026-10-29' === $day->data['items'][0]['day'] && true === $day->data['filtered'], '3  one day' );
$line = array( array( 'id' => 'k1aaaa', 'c' => 'r', 's' => 2, 'p' => array( 1, 1, 9, 9 ), 'k' => 'a', 'n' => 'Secret words' ) );
foreach ( array( 95 => 'team', 94 => 'private', 93 => 'people', 91 => 'team' ) as $id => $share ) {   // 91 is a private photo
	$ZMH['uid'] = $id % 2 ? 7 : 8;
	$ok = ZDZ_User_Media::save_layer( $id, $ZMH['uid'], $line, 0, '', $share, 'people' === $share ? array( 8, 60 ) : array() );
	zmh_ok( ! is_wp_error( $ok ), '3  a drawing is saved on ' . $id . ( is_wp_error( $ok ) ? ': ' . $ok->get_error_message() : '' ) );
}
$notes = $list( array( 'notes' => '1' ) );
zmh_same( array( 95 ), zmh_ids( $notes ), '3  Notes: only a photo it may see, with a drawing the whole team may see' );
zmh_ok( 1 === $notes->data['items'][0]['marks_n'] && 1 === $notes->data['items'][0]['notes_n'] && false === strpos( json_encode( $notes->data ), 'ecret' ), '3  that there is one is said, never its words' );
zmh_same( array( 0, 0 ), array( $list()->data['items'][1]['marks_n'], $list()->data['items'][2]['marks_n'] ), '3  a drawing kept by its maker, or shown to chosen people, is not even counted' );
foreach ( array( 'who' => 'AS', 'tag' => 'secret tag', 'priv' => '1', 'lat' => '10.25', 'forme' => '1', 'batch' => 'x' ) as $k => $v ) {
	$r = $list( array( $k => $v ) );
	zmh_ok( $r && ! $r->ok && 403 === $r->status, "3  a request with \"{$k}\" is refused, so it teaches nothing" );
}
foreach ( array( 'mine', 'shared' ) as $s ) { zmh_ok( array() === zmh_ids( $list( array( 'scope' => $s ) ) ), "3  {$s}: empty" ); }

$ZMH['uid'] = 60;
foreach ( array( 'zml_item', 'zml_upload', 'zml_save_note', 'zml_save_visibility', 'zml_delete', 'zml_rotate', 'zml_share', 'zml_recipients', 'zml_set_owner', 'zml_3d_begin', 'zml_3d_done' ) as $a ) {
	$_POST = $_REQUEST = array( 'action' => $a, 'nonce' => 'nonce-' . ZML_NONCE );
	$got   = null;
	try { ZML_Privacy_View::guard(); } catch ( ZMH_Reply $e ) { $got = $e; }
	zmh_ok( $got && ! $got->ok && 403 === $got->status, "4  {$a}: refused before its handler" );
}
zmh_same( array(), $ZMH['notices'], 'no PHP warning or notice in the whole run' );
zmh_done();
