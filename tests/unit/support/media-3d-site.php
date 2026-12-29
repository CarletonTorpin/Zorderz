<?php
/**
 * A small site for scripts that run Media's and Camera's real request handlers from start to end.
 *
 * Only for a script run on its own (one PHP process each; StandaloneScriptsTest starts them): it defines WordPress
 * functions the unit suite leaves to each test file, so it must never be loaded in the suite's own process.
 *
 *   hooks        are kept and run, in order of priority;
 *   a JSON reply throws Media3d_Reply, so a script reads what the browser would be sent;
 *   attachments  are rows in $GLOBALS['m3_att'] with the real bytes on disk, and what is kept beside them in 'm3_meta';
 *   photos       are kept by a stand-in ZDZ_User_Media, which gives every stored one the photo server's kind of address;
 *   a nonce      for an action is the word "nonce-" and the action;
 *   the clock    keeps what is scheduled in $GLOBALS['m3_cron'], and the menu the administrators' pages in 'm3_pages'.
 *
 * Everything else comes from the suite's own bootstrap, and reads the same globals.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

$GLOBALS['m3_dir'] = sys_get_temp_dir() . '/zdz-m3-' . getmypid();
@mkdir( $GLOBALS['m3_dir'] . '/wp-admin/includes', 0700, true );
foreach ( array( 'file', 'media', 'image' ) as $m3_w ) {
	file_put_contents( $GLOBALS['m3_dir'] . '/wp-admin/includes/' . $m3_w . '.php', "<?php\n" );   // the handlers require these
}
register_shutdown_function( static function () {
	$all = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $GLOBALS['m3_dir'], FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $all as $f ) {
		$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
	}
	rmdir( $GLOBALS['m3_dir'] );
} );
define( 'ABSPATH', $GLOBALS['m3_dir'] . '/' );
foreach ( array( 'ARRAY_A' => 'ARRAY_A', 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800 ) as $m3_c => $m3_v ) {
	define( $m3_c, $m3_v );
}

/* ── hooks ── */
$GLOBALS['m3_hooks'] = array();
if ( ! function_exists( 'wp_date' ) ) {
	function get_date_from_gmt( $s, $f = 'Y-m-d H:i:s' ) { return ( new DateTimeImmutable( $s, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( $GLOBALS['m3_tz'] ?? 'UTC' ) )->format( $f ); }
	function wp_date( $f, $ts = null, $tz = null ) { return ( new DateTimeImmutable( '@' . ( null === $ts ? time() : (int) $ts ) ) )->setTimezone( $tz ? $tz : new DateTimeZone( $GLOBALS['m3_tz'] ?? 'UTC' ) )->format( $f ); }
}
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['m3_hooks'][ $hook ][ (int) $priority ][] = array( $cb, (int) $args ); return true; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { return add_filter( $hook, $cb, $priority, $args ); }
function has_filter( $hook, $cb = false ) { return ! empty( $GLOBALS['m3_hooks'][ $hook ] ); }
function has_action( $hook, $cb = false ) { return has_filter( $hook, $cb ); }
function apply_filters( $hook, $value = null, ...$rest ) {
	$at = $GLOBALS['m3_hooks'][ $hook ] ?? array();
	ksort( $at );
	foreach ( $at as $row ) {
		foreach ( $row as $h ) {
			$value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $rest ), 0, max( 1, $h[1] ) ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$rest ) {
	$at = $GLOBALS['m3_hooks'][ $hook ] ?? array();
	ksort( $at );
	foreach ( $at as $row ) {
		foreach ( $row as $h ) {
			call_user_func_array( $h[0], array_slice( $rest, 0, $h[1] ) );
		}
	}
}

/* ── replies and nonces ── */
final class Media3d_Reply extends Exception {
	public $ok;
	public $data;
	public $status;
	public function __construct( bool $ok, $data, int $status ) {
		parent::__construct( 'reply' );
		$this->ok     = $ok;
		$this->data   = $data;
		$this->status = $status;
	}
}
function wp_send_json_success( $data = null, $status = null ) { throw new Media3d_Reply( true, $data, (int) ( $status ?: 200 ) ); }
function wp_send_json_error( $data = null, $status = null ) { throw new Media3d_Reply( false, $data, (int) ( $status ?: 200 ) ); }
function wp_create_nonce( $action = -1 ) { return 'nonce-' . $action; }
function wp_verify_nonce( $nonce, $action = -1 ) { return 'nonce-' . $action === $nonce ? 1 : false; }
function check_ajax_referer( $action = -1, $arg = false, $die = true ) {
	$ok = wp_verify_nonce( $_REQUEST[ $arg ?: '_ajax_nonce' ] ?? ( $_POST[ $arg ?: '_ajax_nonce' ] ?? '' ), $action );
	if ( ! $ok && $die ) {
		throw new Media3d_Reply( false, 'bad nonce', 403 );
	}
	return $ok;
}

/* ── who is signed in ── */
function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
function is_user_logged_in() { return get_current_user_id() > 0; }
function get_user_meta( $uid, $key = '', $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }
function update_user_meta( $uid, $key, $value ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $value; return true; }

/* ── options and transients ── */
function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $d = '', $autoload = null ) {
	if ( isset( $GLOBALS['zdz_test_options'][ $k ] ) ) {
		return false;
	}
	$GLOBALS['zdz_test_options'][ $k ] = $v;
	return true;
}
function delete_option( $k ) { $had = isset( $GLOBALS['zdz_test_options'][ $k ] ); unset( $GLOBALS['zdz_test_options'][ $k ] ); return $had; }
function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['zdz_test_transients'][ $k ] ); return true; }

/* ── words ── */
function absint( $n ) { return abs( (int) $n ); }
function _n( $one, $many, $n, $domain = null ) { return 1 === (int) $n ? $one : $many; }
function sanitize_textarea_field( $s ) { return is_scalar( $s ) ? trim( strip_tags( (string) $s ) ) : ''; }
function sanitize_file_name( $s ) { return (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', (string) $s ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_generate_uuid4() { return sprintf( '%08d-0000-4000-8000-000000000000', ++$GLOBALS['m3_n'] ); }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_timezone_string() { return 'UTC'; }
function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
$GLOBALS['m3_n'] = 0;

/* ── what a settings screen is written with ── */
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }
function esc_attr__( $s, $d = null ) { return esc_html( $s ); }
function esc_html_e( $s, $d = null ) { echo esc_html( $s ); }
function wp_nonce_field( $action, $name = '_wpnonce' ) { echo '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">'; }
function check_admin_referer( $action = -1, $arg = '_wpnonce' ) {
	if ( ! wp_verify_nonce( $_REQUEST[ $arg ] ?? '', $action ) ) {
		throw new Media3d_Reply( false, 'bad nonce', 403 );
	}
	return 1;
}
function checked( $a, $b = true, $show = true ) { $out = $a === $b ? " checked='checked'" : ''; if ( $show ) { echo $out; } return $out; }
function selected( $a, $b = true, $show = true ) { $out = $a === $b ? " selected='selected'" : ''; if ( $show ) { echo $out; } return $out; }

/* ── attachments ── */
$GLOBALS['m3_att']     = array();
$GLOBALS['m3_made']    = 0;
$GLOBALS['m3_deleted'] = array();
function wp_check_filetype( $name, $mimes = null ) {
	$types = array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'heic' => 'image/heic', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf' );
	$ext   = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
	return array( 'ext' => isset( $types[ $ext ] ) ? $ext : false, 'type' => $types[ $ext ] ?? false );
}
/** What a file is by its first bytes: WordPress asks this too, and refuses a picture that is none. */
function wp_check_filetype_and_ext( $file, $name, $mimes = null ) {
	$is = wp_check_filetype( $name );
	return 0 === strpos( (string) file_get_contents( $file, false, null, 0, 20 ), 'not a picture' ) ? array( 'ext' => false, 'type' => false, 'proper_filename' => false ) : $is + array( 'proper_filename' => false );
}
function media_handle_upload( $field, $post_id = 0, $post = array(), $overrides = array() ) {
	if ( ! wp_check_filetype_and_ext( $_FILES[ $field ]['tmp_name'], $_FILES[ $field ]['name'] )['type'] || ! empty( $GLOBALS['m3_disk_full'] ) ) {
		return new WP_Error( 'upload_error', 'Sorry, you are not allowed to upload this file type.' );
	}
	$id   = 300 + $GLOBALS['m3_made']++;   // as in WordPress, a number is never given twice
	$name = (string) $_FILES[ $field ]['name'];
	$path = $GLOBALS['m3_dir'] . '/att-' . $id . '.' . pathinfo( $name, PATHINFO_EXTENSION );
	copy( $_FILES[ $field ]['tmp_name'], $path );
	$GLOBALS['m3_att'][ $id ] = array( 'path' => $path, 'mime' => wp_check_filetype( $name )['type'] );
	return $id;
}
function get_attached_file( $id ) { return $GLOBALS['m3_att'][ (int) $id ]['path'] ?? ''; }
function get_post_mime_type( $id = null ) { return $GLOBALS['m3_att'][ (int) $id ]['mime'] ?? false; }
function wp_get_attachment_url( $id ) { return 'https://app.example.com/wp-content/uploads/att-' . (int) $id . '.jpg'; }
function wp_get_attachment_image_url( $id, $size = 'medium' ) { return 'https://app.example.com/wp-content/uploads/att-' . (int) $id . '-300x225.jpg'; }
function wp_delete_attachment( $id, $force = false ) {
	do_action( 'delete_attachment', (int) $id );   // as WordPress does: told first, while its details are still there
	@unlink( (string) get_attached_file( $id ) );
	unset( $GLOBALS['m3_att'][ (int) $id ], $GLOBALS['m3_meta'][ (int) $id ] );
	$GLOBALS['m3_deleted'][] = (int) $id;
	return true;
}

$GLOBALS['m3_meta'] = array();
function get_post_meta( $id, $key = '', $single = false ) { return $GLOBALS['m3_meta'][ (int) $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $v ) { $GLOBALS['m3_meta'][ (int) $id ][ $key ] = $v; return true; }
function delete_post_meta( $id, $key ) { unset( $GLOBALS['m3_meta'][ (int) $id ][ $key ] ); return true; }
/** The ids of the attachments that carry one value: the only question asked of it here. */
function get_posts( $q = array() ) {
	$out = array();
	foreach ( $GLOBALS['m3_meta'] as $id => $meta ) {
		if ( ( $meta[ $q['meta_key'] ?? '' ] ?? null ) === ( $q['meta_value'] ?? '' ) ) {
			$out[] = $id;
		}
	}
	return $out;
}

/* ── the clock and the administrators' pages ── */
$GLOBALS['m3_cron']  = array();
$GLOBALS['m3_pages'] = array();
function wp_next_scheduled( $hook ) { return $GLOBALS['m3_cron'][ $hook ] ?? false; }
function wp_schedule_event( $at, $every, $hook ) { $GLOBALS['m3_cron'][ $hook ] = $at; return true; }
function wp_clear_scheduled_hook( $hook ) { $had = isset( $GLOBALS['m3_cron'][ $hook ] ); unset( $GLOBALS['m3_cron'][ $hook ] ); return (int) $had; }
function menu_page_url( $slug, $show = true ) { return 'zdz-core-settings' === $slug ? 'https://app.example.com/wp-admin/admin.php?page=' . $slug : ''; }
function add_submenu_page( $parent, $title, $name, $cap, $slug, $cb = null ) { $GLOBALS['m3_pages'][ $slug ] = array( 'parent' => $parent, 'title' => $title, 'cap' => $cap ); return $slug; }

/* ── the suite's bootstrap: what is defined above stands; ABSPATH is the one thing it would define again ── */
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-core-settings.php';   // the real one: it opens a stored credential
$m3_level = error_reporting( 0 );
require dirname( __DIR__, 2 ) . '/bootstrap-unit.php';
error_reporting( $m3_level );
require_once __DIR__ . '/media-3d-photos.php';
$GLOBALS['wpdb'] = new ZDZ_Test_Empty_DB();

/** The photo store: keeps what it is given, and hands stored photos back with the photo server's kind of address. */
class ZDZ_User_Media {
	const TABLE = 'zdz_user_media';
	public static $rows  = array();
	public static $fails = false;   // the next save does not go through
	public static function save( array $args ) {
		if ( self::$fails ) {
			return null;
		}
		$id = 41 + count( self::$rows );
		self::$rows[ $id ] = $args + array( 'privacy' => 'private' );
		return array( 'id' => $id, 'title' => $args['title'] ?? '', 'file_url' => $args['file_url'] ?? '', 'thumbnail_url' => $args['thumbnail_url'] ?? '' );
	}
	public static function get_by_id( int $id ) {
		if ( ! isset( self::$rows[ $id ] ) ) {
			return null;
		}
		$at = 'https://app.example.com/?zdz_media=' . $id . '&t=token';
		return array( 'id' => $id, 'file_url' => $at, 'thumbnail_url' => $at . '&s=thumb', 'meta_json' => json_encode( self::$rows[ $id ]['meta'] ?? array() ) ) + self::$rows[ $id ];
	}
	/** A person who uses the app: anyone here with a role that is not a plain subscriber's. */
	public static function uses_app( int $uid ): bool {
		$roles = (array) ( $GLOBALS['zdz_test_user_roles'][ $uid ] ?? array() );
		return (bool) array_diff( $roles, array( 'subscriber' ) );
	}
	public static function get_by_source_ref( int $uid, string $ref ) {
		foreach ( self::$rows as $id => $row ) {
			if ( (int) $row['user_id'] === $uid && ( $row['source_ref'] ?? '' ) === $ref ) {
				return self::get_by_id( $id );
			}
		}
		return null;
	}
	public static function rotate_photo( int $id, int $uid, int $cw ) { return array( 'turned' => $id, 'cw' => $cw ); }
	public static function last(): array { return self::$rows ? end( self::$rows ) : array(); }
}

/* ── the script's own part ── */
$GLOBALS['m3_pass'] = 0;
$GLOBALS['m3_fail'] = 0;
function m3_ok( $cond, string $what, $got = null ): void {
	if ( $cond ) {
		$GLOBALS['m3_pass']++;
		return;
	}
	$GLOBALS['m3_fail']++;
	echo 'FAIL  ' . $what . ( null !== $got ? '  got ' . json_encode( $got ) : '' ) . "\n";
}
/** Run a request handler as the signed-in person; the reply, or null when it sent none. */
function m3_reply( callable $handler ): ?Media3d_Reply {
	$_REQUEST = $_GET + $_POST;
	try {
		$handler();
	} catch ( Media3d_Reply $r ) {
		return $r;
	}
	return null;
}
/** Put a photo in the request, as a form post would. */
function m3_photo( string $bytes, string $name = 'photo-1001.jpg' ): void {
	$ext    = (string) pathinfo( $name, PATHINFO_EXTENSION );
	$_FILES = array( 'photo' => array( 'name' => $name, 'tmp_name' => Media3d_Photo_Bytes::file( $bytes, $ext ), 'size' => strlen( $bytes ), 'error' => UPLOAD_ERR_OK, 'type' => (string) wp_check_filetype( $name )['type'] ) );
}
function m3_done(): void {
	Media3d_Photo_Bytes::clean();
	echo 'RESULT: ' . $GLOBALS['m3_pass'] . ' passed, ' . $GLOBALS['m3_fail'] . " failed\n";
	exit( $GLOBALS['m3_fail'] ? 1 : 0 );
}
