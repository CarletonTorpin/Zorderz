<?php
/**
 * The camera's save, run through its real handler.
 *
 *   1  without Media nothing is checked and a photo saves as ever;
 *   2  the photo check is asked with the camera's own record; its verdict is kept with the photo;
 *   3  a clear mark of Ai: refused with a code and the words, the stored file removed, nothing saved, nobody told;
 *   4  what a photo is for (another app opened the camera): kept with the photo and handed to that app after the save, a
 *      Project's id whole and as text; one bad word drops all three; a listener that breaks never fails the save;
 *   5  who sees it: private until the business chooses, never 'public', always private on the shared device;
 *   6  the reply carries the photo server's addresses, and the same capture sent twice is one photo;
 *   7  the photo reader's line: who is shown it, its words and what it means; what it said goes with the photo;
 *   9  its name says when it was taken, on the phone's clock and never the server's;
 *   8  the settings row shows the choice as it is;
 *  10  the server's log says that a photo has a place, never which.
 *
 * Run: php tests/unit/test-camera-save.php
 */
require __DIR__ . '/support/media-3d-site.php';
require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-roles.php';
require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/camera/app.php';

$b = 'Media3d_Photo_Bytes';
$GLOBALS['zdz_test_user_roles']   = array( 7 => array( 'zdz_tech' ), 8 => array( 'zdz_sales' ), 30 => array( 'zdz_general' ), 31 => array( 'zdz_tech', 'zdz_general' ) );
$GLOBALS['zdz_test_current_user'] = 7;
$asked = array();
$fired = array();
add_filter( 'zdz_photo_provenance', static function ( $v, $att, $ctx ) use ( &$asked ) { $asked[] = $ctx; return $v; }, 1, 3 );
add_action( 'zcam_photo_for', static function ( ...$a ) use ( &$fired ) { $fired[] = $a; }, 10, 4 );

$shots = 0;
$shoot = static function ( string $bytes, array $post = array() ) use ( &$asked, &$fired, &$shots ) {
	$asked = array();
	$fired = array();
	$GLOBALS['m3_deleted'] = array();
	m3_photo( $bytes );
	$_POST = $post + array( 'nonce' => 'nonce-' . ZCAM_NONCE, 'capture_uid' => 'shot-' . ( ++$shots ), 'gps_lat' => '10.25', 'gps_lng' => '20.5', 'geo_source' => 'device_fallback', 'gps_accuracy' => '8', 'time_source' => 'device_clock', 'captured_at' => gmdate( 'Y-m-d H:i:s' ) );
	return m3_reply( 'zcam_ajax_save_photo' );
};
$plain = $b::jpeg();
$ai    = $b::jpeg( $b::xmp( 'xmp:CreatorTool="Midjourney v6"' ) );

$r = $shoot( 'not a picture at all' );
m3_ok( $r && ! $r->ok && false !== strpos( (string) $r->data, 'not a photo' ), '0  a file that is no photo is called that', (string) ( $r->data ?? '' ) );

/* 1 */
$r = $shoot( $plain );
m3_ok( $r && $r->ok && 1 === count( $asked ) && ! isset( ZDZ_User_Media::last()['meta']['provenance'] ), '1  without Media: asked, not judged, saved' );

require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-provenance.php';
ZML_Provenance::init();

/* 9 */
$GLOBALS['m3_tz'] = 'America/Chicago';
$shoot( $plain, array( 'captured_at' => '2026-05-10 15:45:09' ) );
m3_ok( 'Photo · May 10, 3:45 PM' === ZDZ_User_Media::last()['title'], '9  named after the moment it was taken', ZDZ_User_Media::last()['title'] );
$shoot( $plain, array( 'captured_at' => '' ) );
$near = array( wp_date( 'M j, g:i A' ), wp_date( 'M j, g:i A', time() - 60 ) );
m3_ok( in_array( str_replace( 'Photo · ', '', ZDZ_User_Media::last()['title'] ), $near, true ), '9  not known: now, on the business\'s clock', ZDZ_User_Media::last()['title'] );

/* 2 */
$r   = $shoot( $plain, array( 'see_shown' => 'watch' ) );
$row = ZDZ_User_Media::last();
$ctx = $asked[0] ?? array();
m3_ok( $r && $r->ok && 'photo' === ( $row['meta']['provenance']['verdict'] ?? '' ) && 'camera' === ( $row['meta']['provenance']['source'] ?? '' ), '2  no EXIF and a fix to 8 m: a photo' );
m3_ok( array( 'source', 'app', 'user_id', 'mime', 'captured_at', 'time_source', 'gps_lat', 'gps_lng', 'geo_source', 'gps_accuracy', 'for', 'see_shown' ) === array_keys( $ctx ), '2  what the check is told', array_keys( $ctx ) );
m3_ok( 'camera' === $ctx['source'] && 'zdz-camera' === $ctx['app'] && 7 === $ctx['user_id'] && '8' === (string) $ctx['gps_accuracy'] && '' === $ctx['for'] && 'watch' === $ctx['see_shown'], '2  in the camera\'s own words', $ctx );

/* 3 */
$had = count( ZDZ_User_Media::$rows );
$r   = $shoot( $ai, array( 'for_app' => 'route-planner', 'for_kind' => 'sign', 'for_ref' => 'p12' ) );
m3_ok( $r && ! $r->ok && 'not_a_photo' === ( $r->data['code'] ?? '' ) && 0 === strpos( (string) ( $r->data['message'] ?? '' ), 'This doesn\'t look like a real photo' ), '3  a clear mark: a code and the words', $r ? $r->data : null );
m3_ok( 1 === count( $GLOBALS['m3_deleted'] ) && $had === count( ZDZ_User_Media::$rows ) && ! $fired, '3  the file is removed, nothing is saved, nobody is told' );
$GLOBALS['zdz_test_options']['zml_provenance_mode'] = 'record';
$r = $shoot( $ai );
m3_ok( $r && $r->ok && 'not_a_photo' === ( ZDZ_User_Media::last()['meta']['provenance']['verdict'] ?? '' ) && ! $GLOBALS['m3_deleted'], '3  while the check only records, it is kept and marked' );
unset( $GLOBALS['zdz_test_options']['zml_provenance_mode'] );

/* 4 */
$project = '01J8ZQ4T7M0000000000000001';
foreach ( array( 'p12', '1001', $project, 'project:' . $project ) as $ref ) {
	$r    = $shoot( $plain, array( 'for_app' => 'route-planner', 'for_kind' => 'trailer_start', 'for_ref' => $ref ) );
	$want = array( 'app' => 'route-planner', 'kind' => 'trailer_start', 'ref' => $ref );
	$id   = array_key_last( ZDZ_User_Media::$rows );
	m3_ok( $r && $r->ok && $want === ( ZDZ_User_Media::last()['meta']['for'] ?? null ), '4  kept with the photo, as text: ' . $ref, ZDZ_User_Media::last()['meta']['for'] ?? null );
	m3_ok( 1 === count( $fired ) && $id === $fired[0][0] && $want === $fired[0][1] && 7 === $fired[0][2] && 'photo' === ( $fired[0][3]['verdict'] ?? '' ), '4  told once, after the save: ' . $ref );
	m3_ok( 'route-planner' === ( $asked[0]['for'] ?? null ), '4  the check knows which app: ' . $ref );
}
$r = $shoot( $plain );
m3_ok( $r && $r->ok && ! isset( ZDZ_User_Media::last()['meta']['for'] ) && ! $fired, '4  a plain photo is for nothing' );
$good = array( 'for_app' => 'route-planner', 'for_kind' => 'sign', 'for_ref' => 'p12' );
foreach ( array( array( 'for_ref' => 'p12 OR 1' ), array( 'for_app' => 'Route"Planner' ), array( 'for_ref' => str_repeat( 'a', 41 ) ), array( 'for_kind' => 'trailer-start!' ), array( 'for_app' => array( 'x' ) ), array( 'for_ref' => "p12\n" ), array( 'for_kind' => '' ) ) as $bad ) {
	$r = $shoot( $plain, $bad + $good );
	m3_ok( $r && $r->ok && ! isset( ZDZ_User_Media::last()['meta']['for'] ) && ! $fired, '4  one bad word drops all three', $bad );
}
add_action( 'zcam_photo_for', static function () { throw new RuntimeException( 'a listener broke' ); }, 20 );
$r = $shoot( $plain, $good );
m3_ok( $r && $r->ok && 1 === count( $fired ), '4  a listener that breaks never fails the save' );

/* 5 */
$seen = static function ( int $uid ) use ( $shoot, $plain ) {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$shoot( $plain );
	$GLOBALS['zdz_test_current_user'] = 7;
	return ZDZ_User_Media::last()['privacy'];
};
m3_ok( 'private' === $seen( 7 ), '5  private until the business chooses' );
$GLOBALS['zdz_test_options'][ ZCAM_VISIBILITY_OPTION ] = 'team';
m3_ok( 'team' === $seen( 7 ) && 'team' === $seen( 8 ), '5  everyone who is signed in, once it chose so' );
m3_ok( 'private' === $seen( 30 ) && 'private' === $seen( 31 ), '5  never on the shared device' );
m3_ok( 'private' === zcam_capture_privacy( 0 ) && 'private' === zcam_capture_privacy( 999 ), '5  nobody, and an account that is not there: private' );
$answer = null;
add_filter( 'zcam_capture_privacy', static function ( $p ) use ( &$answer ) { return null === $answer ? $p : $answer; } );
$answer = 'private';
m3_ok( 'private' === $seen( 7 ), '5  a filter may keep one person\'s photos private' );
foreach ( array( 'public', array( 'team' ), 7, '' ) as $answer ) {
	m3_ok( 'team' === zcam_capture_privacy( 7 ), '5  any other answer is ignored', $answer );
}
$answer = 'team';
m3_ok( 'private' === zcam_capture_privacy( 30 ), '5  and it cannot open the shared device\'s photos' );
$answer = null;
$GLOBALS['zdz_test_options'][ ZCAM_VISIBILITY_OPTION ] = 'public';
m3_ok( 'private' === $seen( 7 ), '5  a stored word that is neither: private' );
unset( $GLOBALS['zdz_test_options'][ ZCAM_VISIBILITY_OPTION ] );

/* 6 */
$r  = $shoot( $plain, array( 'capture_uid' => 'twice' ) );
$id = (int) $r->data['media_id'];
m3_ok( 'https://app.example.com/?zdz_media=' . $id . '&t=token' === $r->data['file_url'] && $r->data['file_url'] . '&s=thumb' === $r->data['thumbnail_url'], '6  the photo server\'s addresses', $r->data );
$had = count( ZDZ_User_Media::$rows );
$r   = $shoot( $plain, array( 'capture_uid' => 'twice' ) + $good );
m3_ok( $r->ok && $id === $r->data['media_id'] && true === ( $r->data['duplicate'] ?? false ) && $had === count( ZDZ_User_Media::$rows ) && ! $asked && ! $fired, '6  sent twice, it is one photo, judged and told once' );
$own = array( 'file_url' => 'https://app.example.com/a.jpg', 'thumbnail_url' => 'https://app.example.com/a-300.jpg' );
m3_ok( $own === zcam_reply_addresses( 9999, $own['file_url'], $own['thumbnail_url'] ), '6  a row that does not read back: the file\'s own addresses' );
m3_ok( $own['file_url'] === zcam_reply_addresses( 0, $own['file_url'], '' )['thumbnail_url'], '6  with no thumbnail the file serves as both' );

/* 7 */
m3_ok( array() === zcam_see_config( 7 ), '7  no photo reader: the page is told nothing' );
/** Media's photo reader, as far as the camera asks it. (Named here for the site only once a case needs it there.) */
class Media3d_See {
	public static $on     = true;
	public static $acting = false;
	public static $words  = 'Photos you take here are read by the business\'s own computer.';
	public static function reader_on(): bool { return self::$on; }
	public static function acting(): bool { return self::$acting; }
	public static function sentence() { return self::$words instanceof Closure ? ( self::$words )() : self::$words; }
}
class_alias( 'Media3d_See', 'ZML_See' );
m3_ok( array( 'seeLine' => ZML_See::$words, 'seeMode' => 'watch' ) === zcam_see_config( 7 ), '7  the reader\'s own words, and that it only reads', zcam_see_config( 7 ) );
ZML_See::$acting = true;
m3_ok( 'on' === zcam_see_config( 7 )['seeMode'], '7  said outright when a photo may be acted on' );
ZML_See::$words = "  One <b>line</b>\n  with   spaces  ";
m3_ok( 'One line with spaces' === zcam_see_config( 7 )['seeLine'], '7  one line of plain text' );
ZML_See::$words = str_repeat( 'é', 250 );
m3_ok( 200 === mb_strlen( zcam_see_config( 7 )['seeLine'] ), '7  at most 200 characters' );
foreach ( array( '', '   ', '<br>', null, array( 'x' ), static function () { throw new RuntimeException( 'broken' ); } ) as $w ) {
	ZML_See::$words = $w;
	$c              = zcam_see_config( 7 );
	m3_ok( '' !== ( $c['seeLine'] ?? '' ) && 'One line' !== ( $c['seeLine'] ?? '' ), '7  nothing usable: a plain sentence of the camera\'s own', $c );
}
ZML_See::$words = 'Words.';
m3_ok( array() === zcam_see_config( 30 ) && array() === zcam_see_config( 31 ) && array() === zcam_see_config( 0 ) && array() === zcam_see_config( 999 ), '7  never the shared device, nobody, or an account that is not there' );
ZML_See::$on = false;
m3_ok( array() === zcam_see_config( 7 ), '7  the reader is off: nothing' );
ZML_See::$on = true;
foreach ( array( 'on' => 'on', 'watch' => 'watch', 'none' => 'none', 'ON' => '', 'on<b>' => '' ) as $sent => $kept ) {
	$shoot( $plain, array( 'see_shown' => $sent ) );
	m3_ok( $kept === ( $asked[0]['see_shown'] ?? null ), '7  the check is told what the line said: ' . $sent, $asked[0]['see_shown'] ?? null );
}
$shoot( $plain, array( 'see_shown' => array( 'on' ) ) );
m3_ok( '' === ( $asked[0]['see_shown'] ?? null ), '7  an array is no word' );
$shoot( $plain );
m3_ok( '' === ( $asked[0]['see_shown'] ?? null ), '7  the page did not say (a retry sent by the service worker)' );
/** An account in Privacy View. */
class Media3d_Account {
	public static function is_on( $uid = null ) { return 8 === (int) $uid; }
}
class_alias( 'Media3d_Account', 'ZDZ_Privacy_View' );
m3_ok( array() === zcam_see_config( 8 ) && array() !== zcam_see_config( 7 ), '7  never an account in Privacy View' );
/** A device in Demo Mode. */
class Media3d_Demo {
	public static function is_active(): bool { return true; }
}
class_alias( 'Media3d_Demo', 'ZDZ_Kiosk_Demo' );
m3_ok( array() === zcam_see_config( 7 ) && 'private' === zcam_capture_privacy( 7 ), '7  never in Demo Mode, and a photo taken there is private' );

/* 10 */
$log = (string) tempnam( sys_get_temp_dir(), 'zcam' );
$was = ini_set( 'error_log', $log );
$r   = $shoot( $plain );
ini_set( 'error_log', (string) $was );
$said = (string) file_get_contents( $log );
unlink( $log );
m3_ok( $r && $r->ok && false !== strpos( $said, 'gps=yes' ) && false === strpos( $said, '10.25' ) && false === strpos( $said, '20.5' ), '10  the log says that a photo has a place, never which', $said );
m3_ok( 0 === preg_match( '/gps=[^\n]{0,8}\\$gps_/', (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/camera/app.php' ) ), '10  of a clip neither' );

/* 8 */
foreach ( array( 'team' => 'team', 'private' => 'private', 'anything' => 'private' ) as $kept => $shown ) {
	$GLOBALS['zdz_test_options']['zcam_new_photo_visibility'] = $kept;
	ob_start();
	ZCAM_Settings::row();
	$html = (string) ob_get_clean();
	m3_ok( 1 === substr_count( $html, ' selected=' ) && preg_match( '/value="' . $shown . '"\s+selected/', $html ) && false !== strpos( $html, 'name="zcam_new_photo_visibility"' ), '8  "' . $kept . '" shows as ' . $shown );
}
m3_done();
