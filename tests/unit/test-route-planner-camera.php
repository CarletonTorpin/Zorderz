<?php
/**
 * Route Planner's logs with the camera and the photo check themselves: the camera's real save, Media's real check and its
 * photo reader, and the logs those make.
 *
 *   - A photo taken for a log reaches it once it is saved, by the page's key or by the log's number, as the person's own.
 *   - Whether it is proof is the photo check's answer alone: no check on the site, a photo the check doubts where the
 *     business refuses those, or a picture that is no photo is linked and never counts.
 *   - Somebody else's photo, and a photo taken for another app, link to nothing.
 *   - The photo reader leaves a photo taken for a log alone. One taken in the camera itself is read, and becomes a log only
 *     when the check takes it as proof and the camera had said that photos are acted on.
 *
 * Standalone (its own PHP process), because the unit suite's stand-ins keep one callback a hook.
 * Run: php tests/unit/test-route-planner-camera.php
 */

$zdz_test_rpc_apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
if ( ! is_file( $zdz_test_rpc_apps . 'camera/includes/zcam-capture.php' ) || ! is_file( $zdz_test_rpc_apps . 'media/inc/class-zml-provenance.php' ) ) {
	echo "Nothing to check: this needs a camera that says what a photo is for, and Media's photo check.\n";
	exit( 0 );
}

/* The camera's save loads three of WordPress's own files; here they are empty, in a folder that goes at the end. */
$zdz_test_rpc_dir = sys_get_temp_dir() . '/zdz-rpc-' . getmypid();
mkdir( $zdz_test_rpc_dir . '/wp-admin/includes', 0700, true );
foreach ( array( 'file', 'media', 'image' ) as $zdz_test_rpc_f ) {
	file_put_contents( $zdz_test_rpc_dir . '/wp-admin/includes/' . $zdz_test_rpc_f . '.php', "<?php\n" );
}
register_shutdown_function( function () use ( $zdz_test_rpc_dir ) {
	array_map( 'unlink', array_merge( glob( $zdz_test_rpc_dir . '/*.jpg' ), glob( $zdz_test_rpc_dir . '/wp-admin/includes/*.php' ) ) );
	array_map( 'rmdir', array( $zdz_test_rpc_dir . '/wp-admin/includes', $zdz_test_rpc_dir . '/wp-admin', $zdz_test_rpc_dir ) );
} );
define( 'ABSPATH', $zdz_test_rpc_dir . '/' );

require __DIR__ . '/support/route-planner-hooks.php';

/** What the camera's page is sent. */
class ZDZ_Test_Rpc_Reply extends Exception {
	public $ok;
	public $data;
	public function __construct( $ok, $data ) { parent::__construct( 'reply' ); $this->ok = $ok; $this->data = $data; }
}
function wp_send_json_success( $data = null, $status = 200 ) { throw new ZDZ_Test_Rpc_Reply( true, $data ); }
function wp_send_json_error( $data = null, $status = 200 ) { throw new ZDZ_Test_Rpc_Reply( false, $data ); }
function wp_verify_nonce( $n, $a = -1 ) { return 'n-' . $a === $n ? 1 : false; }
function check_ajax_referer( $a = -1, $arg = false, $die = true ) { return wp_verify_nonce( $_POST[ $arg ] ?? '', $a ); }
function register_rest_route( $ns, $path, $args ) {}
function zml_is_kiosk( int $uid ): bool { return ZDZ_Test_Rpl::DEVICE === $uid; }
function wp_next_scheduled( $h ) { return false; }
function wp_date( $f, $ts = null, $tz = null ) { return gmdate( $f, null === $ts ? time() : (int) $ts ); }
function wp_schedule_event( $t, $r, $h ) { return true; }
function get_temp_dir() { return sys_get_temp_dir() . '/'; }
/** The image editor the reader's copy is made with: it hands the picture back as it is. */
class ZDZ_Test_Rpc_Editor {
	private $path;
	public function __construct( $path ) { $this->path = $path; }
	public function get_size() { return array( 'width' => 640, 'height' => 480 ); }
	public function set_quality( $q ) { return true; }
	public function save( $file, $mime ) { copy( $this->path, $file ); return array( 'path' => $file ); }
}
function wp_get_image_editor( $path ) { return new ZDZ_Test_Rpc_Editor( $path ); }

$zdz_test_rpc_level = error_reporting( 0 );   // the bootstrap would name ABSPATH again
require __DIR__ . '/../bootstrap-unit.php';
error_reporting( $zdz_test_rpc_level );
require __DIR__ . '/support/route-planner-photos.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-roles.php';
require $zdz_test_rpc_apps . 'camera/app.php';
require $zdz_test_rpc_apps . 'media/inc/class-zml-provenance.php';
zdz_test_rps_database();
ZML_Provenance::init();
ZML_See::init();

$ok  = 'zdz_test_rps_ok';
$ann = ZDZ_Test_Rpl::ANN;
$bo  = ZDZ_Test_Rpl::BO;

/** The site, with Media's own answer to "is this proof?" in place, and its reader's table. */
$site = function () {
	ZDZ_Test_Rpp::open();
	$GLOBALS['wpdb'] = new ZDZ_Test_Rps_DB( dirname( __DIR__, 2 ) );
	zdz_test_rps_take_hooks( array( 'zdz_photo_as_proof' ) );
	$GLOBALS['wpdb']->elsewhere( preg_replace( array( '/ unsigned/', '/bigint\(20\) NOT NULL AUTO_INCREMENT/', '/,\s*PRIMARY KEY\s+\(id\)/', '/UNIQUE KEY media_id \(media_id\)/', '/,\s*KEY state \(state\)/', '/\) ;$/' ), array( '', 'INTEGER PRIMARY KEY AUTOINCREMENT', '', 'UNIQUE (media_id)', '', ')' ), ZML_See::schema_sql() ) );
	$GLOBALS['zdz_test_options']['zml_see_db'] = ZML_See::DB_VER;
	return $GLOBALS['wpdb'];
};

/** A small whole JPEG; $mark: a segment before its picture. */
$jpeg  = function ( $mark = '' ) { return "\xFF\xD8" . $mark . "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\x5A\xA5\x5A\xA5\xFF\xD9"; };
$xmp   = "http://ns.adobe.com/xap/1.0/\0" . '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF><rdf:Description xmp:CreatorTool="Midjourney v6"/></rdf:RDF></x:xmpmeta>';
$drawn = $jpeg( "\xFF\xE1" . pack( 'n', strlen( $xmp ) + 2 ) . $xmp );
$shots = 0;
/** The shutter: the camera's page sends the photo, and its real handler saves it. The reply. */
$shoot = function ( $uid, $lat, $lng, array $post = array(), $bytes = null ) use ( $zdz_test_rpc_dir, $jpeg, &$shots ) {
	$shots++;
	$file = $zdz_test_rpc_dir . '/' . $shots . '.jpg';
	file_put_contents( $file, $bytes ?? $jpeg() );
	ZDZ_Test_Rpl::$file       = $file;
	ZDZ_Test_Rpl::$attachment = 500 + $shots;
	ZDZ_Test_Rpl::be( $uid );
	ZML_See::$now        = ZRP_Mkt::now();
	ZML_Provenance::$now = ZRP_Mkt::now();
	$_FILES = array( 'photo' => array( 'name' => 'photo.jpg', 'size' => filesize( $file ), 'error' => 0, 'tmp_name' => $file ) );
	$_POST  = $post + array( 'nonce' => 'n-' . ZCAM_NONCE, 'capture_uid' => 'shot-' . $shots, 'gps_lat' => (string) $lat, 'gps_lng' => (string) $lng, 'geo_source' => 'device_fallback', 'gps_accuracy' => '8', 'time_source' => 'device_clock', 'captured_at' => ZRP_Mkt::local( ZRP_Mkt::now(), 'Y-m-d H:i:s' ), 'see_shown' => 'on' );
	try {
		zcam_ajax_save_photo();
	} catch ( ZDZ_Test_Rpc_Reply $r ) {
		return $r;
	}
	throw new RuntimeException( 'the camera sent no reply' );
};
/** What the Route Planner's page hands the camera, as the camera's own page sends it on. */
$for   = function ( $kind, $ref, $app = 'route-planner' ) { return array( 'for_app' => $app, 'for_kind' => $kind, 'for_ref' => $ref ); };
$signs = function () { return (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_zrp_signs' ); };
$is    = function ( $sid ) { $s = ZRP_Mkt::sign( $sid ); return array( (int) $s['media_id'], (int) $s['proof_ok'], (int) $s['see'] ); };

/* ── a photo taken for a log ─────────────────────────────────────────────────── */

$db = $site();
$ok( 'the camera can carry what a photo is for', ZRP_Mkt::camera_ready() );
ZDZ_Test_Rpl::be( $ann );
$drop = ZDZ_Test_Rpl::post( 'rest_log', array( 'kind' => 'signs', 'client' => 'abcdefgh1234' ) )['item']['id'];
$one  = $shoot( $ann, 40.0, -90.0, $for( 'sign', 'cabcdefgh1234' ) );
$ok( 'by the page\'s key: a sign of that drop, proven, the person\'s own', array( $one->ok, (int) ZRP_Mkt::sign( 1 )['placement_id'], $is( 1 ) ), array( true, $drop, array( $one->data['media_id'], 1, 0 ) ) );
$two = $shoot( $ann, 40.001, -90.0, $for( 'sign', 'p' . $drop ) );
$ok( 'and by the log\'s number', $is( 2 ), array( $two->data['media_id'], 1, 0 ) );
$ok( 'its history is a press, not a photo that was read', ZDZ_Test_Rpl::history(), array( "logged hand $ann 0 0", "sign_logged hand $ann 1 " . $one->data['media_id'], "sign_logged hand $ann 2 " . $two->data['media_id'] ) );
$ok( 'and the photo reader never reads one', $db->get_var( 'SELECT COUNT(*) FROM wp_zml_see' ), '0' );
$t = ZDZ_Test_Rpl::log( $ann, 'trailer', array( 'trailer' => 'big' ) )['id'];
$shoot( $ann, 40.1, -90.0, $for( 'trailer_start', 'p' . $t ) );
ZDZ_Test_Rpl::later( 7200 );
$shoot( $ann, 40.2, -90.0, $for( 'trailer_end', 'p' . $t ) );
$p = ZRP_Mkt::get( $t );
$ok( 'a trailer\'s two', array( $p['state'], $p['start_ok'], $p['end_ok'], $p['see_start'], $p['see_end'] ), array( 'back', '1', '1', '0', '0' ) );
$had = $signs();
$r   = $shoot( $bo, 40.3, -90.0, $for( 'sign', 'p' . $drop ) );
$ok( 'somebody else\'s photo is saved and links to nothing', array( $r->ok, $signs() ), array( true, $had ) );
$r = $shoot( $ann, 40.3, -90.0, $for( 'sign', 'p' . $drop, 'jobs' ) );
$ok( 'nor does one taken for another app', array( $r->ok, $signs() ), array( true, $had ) );

/* ── what counts is the photo check's answer ─────────────────────────────────── */

remove_all_filters( 'zdz_photo_as_proof' );
$r = $shoot( $ann, 40.002, -90.0, $for( 'sign', 'p' . $drop ) );
$ok( 'no answer from the check: linked, and no proof, though its verdict was a photo', array( $is( 3 ), ZRP_Mkt::media_meta( ZDZ_User_Media::get_by_id( $r->data['media_id'] ) )['provenance']['verdict'] ), array( array( $r->data['media_id'], 0, 0 ), 'photo' ) );
add_filter( 'zdz_photo_as_proof', array( 'ZML_Provenance', 'filter_proof' ), 10, 2 );
$rough = array( 'gps_accuracy' => '400' );
$GLOBALS['zdz_test_options']['zml_provenance_soft'] = 'proof';
$shoot( $ann, 40.003, -90.0, $for( 'sign', 'p' . $drop ) + $rough );
$ok( 'one it doubts, where the business refuses those: why is said', array( $is( 4 )[1], ZRP_Mkt::sign( 4 )['proof_why'] ), array( 0, 'This photo can\'t be used as proof: Location only good to 400 m. Take one in the app\'s camera.' ) );
$GLOBALS['zdz_test_options']['zml_provenance_soft'] = 'record';
$shoot( $ann, 40.004, -90.0, $for( 'sign', 'p' . $drop ) + $rough );
$ok( '... and where it only keeps the doubt, it counts', $is( 5 )[1], 1 );
$r = $shoot( $ann, 40.005, -90.0, $for( 'sign', 'p' . $drop ), $drawn );
$ok( 'a picture made by Ai is refused by the camera, and no log hears of it', array( $r->ok, $r->data['code'], $signs() ), array( false, 'not_a_photo', 5 ) );
$GLOBALS['zdz_test_options']['zml_provenance_mode'] = 'record';
$shoot( $ann, 40.006, -90.0, $for( 'sign', 'p' . $drop ), $drawn );
$ok( '... where the check only records, it is linked and is no proof', $is( 6 )[1], 0 );
unset( $GLOBALS['zdz_test_options']['zml_provenance_mode'] );

/* ── a photo taken in the camera itself ──────────────────────────────────────── */

$form = array( 'what' => 'yard_sign', 'standing' => 'in_the_ground', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'neither' );
/** The reader's next run, which sees a sign of ours; then what Media keeps of that photo: "logged", "nothing/why", or "" for not acted on. */
$read = function ( $r ) use ( $form ) {
	ZDZ_Test_Rpl::later( 300 );
	ZML_See::$now = ZRP_Mkt::now();
	ZDZ_Test_Rpl::be( 0 );
	remove_all_filters( 'zdz_see_read' );
	add_filter( 'zdz_see_read', function () use ( $form ) { return array( 'form' => $form, 'words_found' => array( 'example co' ), 'reader_ver' => 'test-1', 'model' => 'test', 'ms' => 5 ); } );
	do_action( ZML_See::HOOK );
	$x = $GLOBALS['wpdb']->get_row( 'SELECT s.acted, s.acted_why FROM wp_zml_see s JOIN wp_zdz_user_media m ON m.wp_attachment_id = s.media_id WHERE m.id = ' . (int) $r->data['media_id'], ARRAY_A );
	return $x ? trim( $x['acted'] . '/' . $x['acted_why'], '/' ) : 'not read';
};
$site();
$ok( 'with this camera, On is On', array( ZML_See::uses()['sign'], ZML_See::uses()['trailer'] ), array( 'on', 'on' ) );
$r = $shoot( $ann, 40.0, -90.0 );
$ok( 'a photo of our sign becomes its taker\'s log, not confirmed yet', array( $read( $r ), (int) ZRP_Mkt::sign( 1 )['user_id'], $is( 1 ) ), array( 'logged', $ann, array( $r->data['media_id'], 1, 1 ) ) );
$GLOBALS['zdz_test_options']['zml_provenance_soft'] = 'proof';
$ok( 'one the check does not take as proof logs nothing', array( $read( $shoot( $ann, 40.1, -90.0, $rough ) ), $signs() ), array( 'nothing/no_proof', 1 ) );
unset( $GLOBALS['zdz_test_options']['zml_provenance_soft'] );
remove_all_filters( 'zdz_photo_as_proof' );
$ok( 'and without the check none does', array( $read( $shoot( $ann, 40.2, -90.0 ) ), $signs() ), array( 'nothing/no_proof', 1 ) );
add_filter( 'zdz_photo_as_proof', array( 'ZML_Provenance', 'filter_proof' ), 10, 2 );
foreach ( array( 'watch', 'none' ) as $shown ) {
	$ok( "the camera had not said that photos are acted on ($shown): read, and nothing done", array( $read( $shoot( $ann, 40.3, -90.0, array( 'see_shown' => $shown ) ) ), $signs() ), array( '', 1 ) );
}

zdz_test_rps_done();
