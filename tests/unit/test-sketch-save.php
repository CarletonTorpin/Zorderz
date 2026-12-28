<?php
/**
 * The Sketch pad's save, and what is said when something fails, through its real handlers: a title keeps its quote marks, a
 * failure tells what to do and none of the server's own words, and somebody who was signed out reads that.
 *
 * Run: php tests/unit/test-sketch-save.php
 */
require __DIR__ . '/support/media-3d-site.php';
require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-roles.php';
if ( ! function_exists( 'zdz_team_file_post' ) ) {
	require dirname( __DIR__, 2 ) . '/zorderz-apps/team-files.php';
}
require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/sketch/app.php';

$log = tempnam( sys_get_temp_dir(), 'zsp' );
ini_set( 'error_log', $log );
$GLOBALS['zdz_test_user_roles']   = array( 7 => array( 'zdz_tech' ) );
$GLOBALS['zdz_test_current_user'] = 7;

$save = static function ( array $post = array(), bool $file = true ) {
	m3_photo( Media3d_Photo_Bytes::jpeg(), 'sketch.jpg' );
	$_FILES = $file ? array( 'image' => $_FILES['photo'] ) : array();
	$_POST  = $post + array( 'action' => 'zsp_save_sketch', 'nonce' => 'nonce-' . ZSP_NONCE, 'canvas_data' => addslashes( '[[{"x":1,"y":2}]]' ) );
	return m3_reply( 'zsp_ajax_save_sketch' );
};

$typed = 'door 36" wide, the owner\'s';
$r     = $save( array( 'title' => addslashes( $typed ) ) );   // WordPress puts a backslash before each quote mark
m3_ok( $r && $r->ok && $typed === ZDZ_User_Media::last()['title'], 'a title stays as it was typed', $r ? ( ZDZ_User_Media::last()['title'] ?? $r->data ) : null );
m3_ok( '[[{"x":1,"y":2}]]' === ZDZ_User_Media::last()['canvas_data'], 'and the drawing can be read again' );

$sorry = 'The sketch could not be saved. Please try again in a minute.';
ZDZ_User_Media::$fails = true;
$r = $save();
m3_ok( $r && ! $r->ok && $sorry === $r->data, 'a row that was not written', $r ? $r->data : null );
ZDZ_User_Media::$fails = false;
$r = $save( array(), false );
m3_ok( $r && ! $r->ok && 'The sketch did not arrive whole. Please try again in a minute.' === $r->data, 'no picture came with it', $r ? $r->data : null );

foreach ( array( 'zsp_save_sketch' => 'You are signed out. Sign in and save again.', 'zsp_load_sketch' => 'You are signed out. Please sign in again.' ) as $do => $words ) {
	$_POST = array( 'action' => $do );
	$r     = m3_reply( 'zsp_deny_nopriv' );
	m3_ok( $r && ! $r->ok && $words === $r->data && 403 === $r->status, 'signed out: ' . $do, $r ? $r->data : null );
}
$_POST = array( 'nonce' => 'nonce-' . ZSP_NONCE, 'media_id' => 999999 );
$r     = m3_reply( 'zsp_ajax_load_sketch' );
m3_ok( $r && 'That sketch is not there any more.' === $r->data, 'one that is gone', $r ? $r->data : null );

unlink( $log );
m3_done();
