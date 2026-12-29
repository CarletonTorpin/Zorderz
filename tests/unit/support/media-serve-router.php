<?php
/**
 * The media door on PHP's own web server, for ThemeMediaServeTest: WordPress as it stands at template_redirect, in the
 * few functions the door uses, over a folder of files and one JSON file of rows (named in ZDZ_SERVE_DIR's state.json).
 *
 * @package Zorderz\Tests
 */

define( 'ABSPATH', '/nonexistent/' );
define( 'ARRAY_A', 'ARRAY_A' );
$dir   = (string) getenv( 'ZDZ_SERVE_DIR' );
$state = json_decode( (string) @file_get_contents( $dir . '/state.json' ), true );
if ( ! $state || ! isset( $_GET['zdz_media'] ) ) {
	http_response_code( 204 );
	return;
}
$GLOBALS['serve'] = $state + array( 'dir' => $dir );

function add_action() {}
function apply_filters( $n, $v ) { return $v; }
function __( $s ) { return $s; }
function absint( $n ) { return abs( (int) $n ); }
function wp_unslash( $v ) { return $v; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function status_header( $s ) { http_response_code( $s ); }
function get_current_user_id() { return (int) $GLOBALS['serve']['user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function user_can() { return false; }
function get_userdata() { return false; }
function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $s ); }
function wp_get_upload_dir() { return array( 'basedir' => $GLOBALS['serve']['dir'] . '/uploads', 'baseurl' => 'https://app.example.com/wp-content/uploads' ); }
function wp_check_filetype( $p ) {
	$types = array( 'jpg' => 'image/jpeg', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf' );
	return array( 'type' => $types[ strtolower( pathinfo( (string) $p, PATHINFO_EXTENSION ) ) ] ?? false );
}
function get_attached_file( $id ) {
	$f = $GLOBALS['serve']['files'][ $id ] ?? '';
	return '' === $f ? '' : $GLOBALS['serve']['dir'] . '/uploads/' . $f;
}
function image_get_intermediate_size( $id, $size ) {
	$f = $GLOBALS['serve']['sizes'][ $id ][ $size ] ?? '';
	return '' === $f ? false : array( 'path' => $f );
}

final class Zdz_Test_Serve_Db {
	public $prefix = 'wp_';
	public function prepare( $sql, $id ) { return (int) $id; }
	public function get_row( $id ) { return $GLOBALS['serve']['rows'][ $id ] ?? null; }
}
$GLOBALS['wpdb'] = new Zdz_Test_Serve_Db();
$root = dirname( __DIR__, 3 );
require $root . '/zorderz/inc/class-zdz-file-stream.php';
require $root . '/zorderz/inc/class-zdz-user-media.php';
ob_start();
echo 'WRITTEN-ABOVE-IT';
ZDZ_User_Media::maybe_serve();
echo 'NOT-SERVED';
