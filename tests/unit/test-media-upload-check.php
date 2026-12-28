<?php
/**
 * Media's upload, run through its real handler: every photo added is judged by the photo check.
 *
 *   1  a clear mark of Ai: refused with a sentence that says why; the stored file is removed; nothing is saved;
 *   2  a real photo: saved, with its verdict kept beside it, still private;
 *   3  a photo with soft signs only, a graphic, and a photo while the check only records: all saved, with the verdict;
 *   4  nobody signed in, a bad nonce, and a file that is no image are refused before anything is stored;
 *   5  each check leaves one row in the log, with no file name;
 *   6  an account in Privacy View never reaches the app's own list: it is refused while Media is closed to it, and given a
 *      list of its own once an administrator opens it; its lock stands before every request's handler;
 *   7  the administrators' page: its two choices, saved only by an administrator with the page's nonce, and its counts.
 *
 * Run: php tests/unit/test-media-upload-check.php
 */
require __DIR__ . '/support/media-3d-site.php';
require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/app.php';

$b = 'Media3d_Photo_Bytes';
$GLOBALS['zdz_test_user_roles'] = array( 7 => array( 'zdz_tech' ) );
$GLOBALS['zdz_test_current_user'] = 7;

$upload = static function ( string $bytes, string $name = 'photo-1001.jpg', array $post = array() ) {
	$GLOBALS['m3_deleted'] = array();
	m3_photo( $bytes, $name );
	$_POST = $post + array( 'nonce' => 'nonce-' . ZML_NONCE, 'gps_lat' => '10.25', 'gps_lng' => '20.5', 'geo_source' => 'exif', 'time_source' => 'exif', 'captured_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) );
	return m3_reply( 'zml_ajax_upload' );
};
$ai   = $b::jpeg( $b::xmp( 'xmp:CreatorTool="Midjourney v6"' ) );
$heic = $b::heic( "\0Apple\0iPhone 17\0" );

$r = $upload( $ai );
m3_ok( $r && ! $r->ok && 0 === strpos( (string) $r->data, 'This doesn\'t look like a real photo' ) && false !== strpos( (string) $r->data, 'Midjourney' ), '1  a clear mark is refused, and the words say which tool', $r ? $r->data : null );
m3_ok( array( 300 ) === $GLOBALS['m3_deleted'] && ! $GLOBALS['m3_att'] && ! ZDZ_User_Media::$rows, '1  the stored file is removed and nothing is saved' );

// A file that is no picture, whatever it is called: trying again does not help, and the person is told so.
$r = $upload( 'not a picture at all' );
m3_ok( $r && ! $r->ok && false !== strpos( (string) $r->data, 'not a photo' ) && false === strpos( (string) $r->data, 'try again' ), '1  a file that is no photo is called that', (string) ( $r->data ?? '' ) );
$GLOBALS['m3_disk_full'] = true;
$r = $upload( $heic, 'IMG_1001.heic' );
m3_ok( $r && ! $r->ok && 'Upload failed. Please try again.' === $r->data, '1  a real photo that could not be kept: try again' );
$GLOBALS['m3_disk_full'] = false;

$r   = $upload( $heic, 'IMG_1001.heic' );
$row = ZDZ_User_Media::last();
m3_ok( $r && $r->ok && 'photo' === ( $row['meta']['provenance']['verdict'] ?? '' ) && 'Apple iPhone 17' === ( $row['meta']['provenance']['device'] ?? '' ), '2  a real photo is saved with its verdict', $row['meta']['provenance'] ?? null );
m3_ok( 'private' === $row['privacy'] && ! $GLOBALS['m3_deleted'], '2  and it is still private' );

$r = $upload( $b::jpeg(), 'photo-1002.jpg', array( 'gps_lat' => '', 'gps_lng' => '', 'time_source' => '' ) );
m3_ok( $r && $r->ok && 'doubtful' === ( ZDZ_User_Media::last()['meta']['provenance']['verdict'] ?? '' ), '3  soft signs only: saved, marked doubtful' );
$r = $upload( $b::png(), 'door-hanger.png', array( 'time_source' => '' ) );
m3_ok( $r && $r->ok && 'image' === ( ZDZ_User_Media::last()['meta']['provenance']['verdict'] ?? '' ), '3  a graphic: saved, marked an image' );
$GLOBALS['zdz_test_options']['zml_provenance_mode'] = 'record';
$r = $upload( $ai );
m3_ok( $r && $r->ok && 'not_a_photo' === ( ZDZ_User_Media::last()['meta']['provenance']['verdict'] ?? '' ) && ! $GLOBALS['m3_deleted'], '3  while the check only records, a clear mark is kept, marked not a photo' );

$had = count( $GLOBALS['m3_att'] );
$r   = $upload( $heic, 'IMG_1002.heic', array( 'nonce' => 'nope' ) );
m3_ok( $r && ! $r->ok && 403 === $r->status && $had === count( $GLOBALS['m3_att'] ), '4  a bad nonce: refused, nothing stored' );
$r = $upload( 'words', 'notes.pdf' );
m3_ok( $r && ! $r->ok && $had === count( $GLOBALS['m3_att'] ), '4  not an image: refused, nothing stored' );
$GLOBALS['zdz_test_current_user'] = 0;
$r = $upload( $heic, 'IMG_1003.heic' );
m3_ok( $r && ! $r->ok && $had === count( $GLOBALS['m3_att'] ), '4  nobody signed in: refused, nothing stored' );

$log = $GLOBALS['zdz_test_options']['zml_provenance_log'] ?? array();
m3_ok( 5 === count( $log ) && 'zdz-media' === $log[0]['a'] && false === strpos( json_encode( $log ), 'IMG_' ), '5  each check leaves one row, with no file name', count( $log ) );

/** An account in Privacy View: number 60. */
class Media3d_Account {
	public static function is_on( $uid = null ) { return 60 === ( null === $uid ? get_current_user_id() : (int) $uid ); }
}
class_alias( 'Media3d_Account', 'ZDZ_Privacy_View' );
$GLOBALS['zdz_test_user_roles'][60] = array( 'administrator' );
$list = static function ( int $uid ) { $GLOBALS['zdz_test_current_user'] = $uid; $_POST = array( 'nonce' => 'nonce-' . ZML_NONCE, 'scope' => 'all' ); return m3_reply( 'zml_ajax_list' ); };
$r = $list( 60 );
m3_ok( $r && ! $r->ok && 403 === $r->status && 'zdz_privacy_view' === ( $r->data['code'] ?? '' ), '6  closed: its list is refused, though it is an administrator', $r ? $r->data : null );
$GLOBALS['zdz_test_options']['zml_privacy_view_mode'] = 'look';
$r = $list( 60 );
m3_ok( ZML_Privacy_View::ready() ? $r->ok && true === $r->data['pv'] && false === $r->data['is_admin'] : 403 === $r->status, '6  opened: a list of its own, or still nothing where the app cannot make one', $r ? $r->data : null );
m3_ok( in_array( array( array( 'ZML_Privacy_View', 'guard' ), 1 ), $GLOBALS['m3_hooks']['admin_init'][0] ?? array(), true ), '6  the lock is asked first of all on admin_init' );

$GLOBALS['zdz_test_user_roles'][1] = array( 'administrator' );
$page = static function ( int $uid, array $post = array() ) {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$_POST = $post;
	ob_start();
	$r = m3_reply( array( 'ZML_Provenance', 'admin_page' ) );
	return array( $r, (string) ob_get_clean() );
};
$save = array( 'zml_prov_save' => '1', '_wpnonce' => 'nonce-zml_prov_save', 'mode' => 'record', 'soft' => 'proof' );
$GLOBALS['zdz_test_options']['zml_provenance_mode'] = 'reject';
m3_ok( '' === $page( 7, $save )[1] && 'reject' === ZML_Provenance::mode(), '7  anyone but an administrator is shown nothing, and changes nothing' );
m3_ok( null !== $page( 1, array( '_wpnonce' => 'nope' ) + $save )[0] && 'reject' === ZML_Provenance::mode(), '7  a bad nonce changes nothing' );
$html = $page( 1, $save )[1];
m3_ok( 'record' === ZML_Provenance::mode() && 'proof' === ZML_Provenance::soft_mode() && preg_match( '/value="record"\s+selected/', $html ) && preg_match( '/value="proof"\s+selected/', $html ), '7  an administrator saves both choices, and the page shows them' );
m3_ok( false !== strpos( $html, '5 photos checked.' ) && false === strpos( $html, 'IMG_' ), '7  it counts what was checked, and names no file' );
$page( 1, array( 'mode' => 'anything', 'soft' => 'anything' ) + $save );
m3_ok( 'reject' === ZML_Provenance::mode() && 'record' === ZML_Provenance::soft_mode(), '7  a word that is no choice is the default' );
m3_done();
