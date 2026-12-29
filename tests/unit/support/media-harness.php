<?php
/**
 * A small site for Media's standalone test scripts (tests/unit/test-media-*.php), each of which runs in its own process:
 * the WordPress functions Media calls, a real SQL engine (SQLite in memory) behind $wpdb, the theme's real media,
 * drawing, people and role classes, and Media's real app file. The alert router and the share grants are stand-ins that
 * record what they are asked.
 *
 * Globals: ZMH['roles'] [ id => [ role, ... ] ], ZMH['names'], ZMH['initials'], ZMH['uid'] (who is signed in),
 * ZMH['options'], ZMH['transients'], ZMH['cron'] [ hook => [ time, recurrence ] ], ZMH['sent'] (notices), ZMH['email_on'],
 * ZMH['clock'] (unix, the site's now), ZMH['filters'], ZMH['pv'] (Privacy View accounts), ZMH['demo'] (Demo Mode on),
 * ZMH['files'] [ attachment id => path ], ZMH['editor'] (what the image editor was asked), ZMH['size'] (what it reads).
 *
 * @package Zorderz\Tests
 */

if ( 'cli' !== PHP_SAPI ) { http_response_code( 404 ); exit; }
error_reporting( E_ALL & ~E_DEPRECATED );
ini_set( 'display_errors', '1' );
ini_set( 'error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null' );

// WordPress's folder, for this process only: the admin files the upload handler loads are empty here.
define( 'ZMH_DIR', sys_get_temp_dir() . '/zmh-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) ) );
define( 'ABSPATH', ZMH_DIR . '/' );
mkdir( ZMH_DIR . '/wp-admin/includes', 0700, true );
foreach ( array( 'file', 'media', 'image', 'upgrade' ) as $zmh_f ) { file_put_contents( ZMH_DIR . '/wp-admin/includes/' . $zmh_f . '.php', '<?php' ); }
register_shutdown_function( static function () {
	foreach ( array( '/wp-admin/includes', '/wp-admin', '' ) as $d ) {
		foreach ( glob( ZMH_DIR . $d . '/*' ) ?: array() as $f ) { if ( is_file( $f ) ) { unlink( $f ); } }
		rmdir( ZMH_DIR . $d );
	}
} );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );
define( 'OBJECT', 'OBJECT' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ZDZ_REST_NS', 'zorderz/v1' );

if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', PDO::getAvailableDrivers(), true ) ) {
	echo "this script needs PHP's SQLite driver (pdo_sqlite)\n";
	exit( 1 );
}

$GLOBALS['ZMH'] = array(
	'roles' => array(), 'names' => array(), 'initials' => array(), 'uid' => 0,
	'options' => array( 'zdz_media_schema' => 6, 'blogname' => 'Example Co' ),
	'transients' => array(), 'cron' => array(), 'sent' => array(), 'email_on' => array(), 'clock' => 0, 'filters' => array(),
	'grants' => array(), 'demo' => false, 'files' => array(), 'editor' => array(), 'size' => array( 'width' => 640, 'height' => 480 ), 'notices' => array(),
);
set_error_handler( static function ( $no, $msg, $file, $line ) {
	if ( error_reporting() & $no ) { $GLOBALS['ZMH']['notices'][] = basename( (string) $file ) . ':' . $line . ' ' . $msg; }
	return false;
} );

/** What an AJAX handler answered: nothing after it runs, as in WordPress. */
final class ZMH_Reply extends Exception {
	public $ok; public $data; public $status;
	public function __construct( bool $ok, $data, int $status ) { parent::__construct( 'reply' ); $this->ok = $ok; $this->data = $data; $this->status = $status; }
}
class WP_Error {
	private $c; private $m; private $d;
	public function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; $this->d = $d; }
	public function get_error_code() { return $this->c; }
	public function get_error_message() { return $this->m; }
	public function get_error_data() { return $this->d; }
}
class WP_User {
	public $ID; public $roles; public $display_name; public $user_login; public $user_email;
	public function __construct( int $id ) {
		$this->ID           = $id;
		$this->roles        = $GLOBALS['ZMH']['roles'][ $id ] ?? array();
		$this->display_name = $GLOBALS['ZMH']['names'][ $id ] ?? '';
		$this->user_login   = 'user' . $id;
		$this->user_email   = 'user' . $id . '@example.com';
	}
	public function exists() { return $this->ID > 0; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }

function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['ZMH']['filters'][ $h ][ $p ][] = array( $cb, $n ); return true; }
function add_action( $h, $cb, $p = 10, $n = 1 ) { return add_filter( $h, $cb, $p, $n ); }
function remove_all_filters( $h ) { unset( $GLOBALS['ZMH']['filters'][ $h ] ); }
function has_filter( $h, $cb = false ) { return ! empty( $GLOBALS['ZMH']['filters'][ $h ] ); }
function apply_filters( $h, $v = null, ...$r ) {
	$all = $GLOBALS['ZMH']['filters'][ $h ] ?? array();
	ksort( $all );
	foreach ( $all as $cbs ) {
		foreach ( $cbs as $c ) { $v = call_user_func_array( $c[0], array_slice( array_merge( array( $v ), $r ), 0, max( 1, (int) $c[1] ) ) ); }
	}
	return $v;
}
function do_action( $h, ...$r ) {
	$all = $GLOBALS['ZMH']['filters'][ $h ] ?? array();
	ksort( $all );
	foreach ( $all as $cbs ) {
		foreach ( $cbs as $c ) { call_user_func_array( $c[0], array_slice( $r, 0, (int) $c[1] ) ); }
	}
}

function get_current_user_id() { return (int) $GLOBALS['ZMH']['uid']; }
function is_user_logged_in() { return $GLOBALS['ZMH']['uid'] > 0; }
function get_userdata( $id ) { return isset( $GLOBALS['ZMH']['roles'][ (int) $id ] ) ? new WP_User( (int) $id ) : false; }
function wp_get_current_user() { return new WP_User( isset( $GLOBALS['ZMH']['roles'][ $GLOBALS['ZMH']['uid'] ] ) ? (int) $GLOBALS['ZMH']['uid'] : 0 ); }
function get_users( $a = array() ) {
	$out = array();
	foreach ( $GLOBALS['ZMH']['roles'] as $id => $roles ) {
		if ( ! empty( $a['role__in'] ) && ! array_intersect( $roles, (array) $a['role__in'] ) ) { continue; }
		$out[] = new WP_User( (int) $id );
	}
	return $out;
}
function user_can( $id, $cap ) {
	$r = $GLOBALS['ZMH']['roles'][ is_object( $id ) ? (int) $id->ID : (int) $id ] ?? array();
	if ( 'manage_options' === $cap ) { return in_array( 'administrator', $r, true ); }
	if ( 'zdz_is_shared_device' === $cap ) { return false; }
	return 'zdz_access_app' === $cap && array() !== array_diff( $r, array( 'subscriber' ) );
}
function current_user_can( $cap ) { return user_can( $GLOBALS['ZMH']['uid'], $cap ); }
function get_user_meta( $u, $k, $s = false ) { return 'zdz_user_initials' === $k ? ( $GLOBALS['ZMH']['initials'][ (int) $u ] ?? '' ) : ( $s ? '' : array() ); }

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['ZMH']['options'] ) ? $GLOBALS['ZMH']['options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['ZMH']['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['ZMH']['options'][ $k ] ); return true; }
function get_transient( $k ) { return $GLOBALS['ZMH']['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['ZMH']['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['ZMH']['transients'][ $k ] ); return true; }
function wp_next_scheduled( $h ) { return $GLOBALS['ZMH']['cron'][ $h ][0] ?? false; }
function wp_schedule_event( $t, $r, $h ) { $GLOBALS['ZMH']['cron'][ $h ] = array( $t, $r ); return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['ZMH']['cron'][ $h ] ); return 1; }

function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $s ) { return is_string( $s ) ? trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( $s ) ) ) : ''; }
function sanitize_textarea_field( $s ) { return is_string( $s ) ? trim( strip_tags( $s ) ) : ''; }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._\-]/', '-', (string) $s ); }
function esc_url_raw( $u ) { return (string) $u; }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function __( $s, $d = null ) { return $s; }
function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }
function esc_attr__( $s, $d = null ) { return esc_attr( $s ); }
function esc_html_e( $s, $d = null ) { echo esc_html( $s ); }
function esc_attr_e( $s, $d = null ) { echo esc_attr( $s ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function absint( $n ) { return abs( (int) $n ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_parse_args( $a, $d = array() ) { return array_merge( (array) $d, (array) $a ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function is_email( $e ) { return false !== strpos( (string) $e, '@' ) ? $e : false; }
function wp_salt( $s = 'auth' ) { return 'media-test-salt-' . $s; }
function wp_timezone() { return new DateTimeZone( (string) ( $GLOBALS['ZMH']['tz'] ?? 'UTC' ) ); }
function current_time( $t, $gmt = 0 ) { return ( new DateTimeImmutable( '@' . ( $GLOBALS['ZMH']['clock'] ?: time() ) ) )->setTimezone( wp_timezone() )->format( 'mysql' === $t ? 'Y-m-d H:i:s' : (string) $t ); }
function home_url( $p = '/' ) { return 'https://app.example.com' . ( '' === (string) $p ? '' : '/' . ltrim( (string) $p, '/' ) ); }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . ltrim( (string) $p, '/' ); }
function add_query_arg( $a, $b = null, $c = null ) {
	$args = is_array( $a ) ? $a : array( $a => $b );
	$url  = (string) ( is_array( $a ) ? $b : $c );
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
}
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_dir_url( $f ) { return 'https://app.example.com/wp-content/plugins/zorderz-apps/apps/media/'; }
function wp_max_upload_size() { return 1048576; }
function register_deactivation_hook( ...$a ) { return true; }
function wp_create_nonce( $a = -1 ) { return 'nonce-' . $a; }
function wp_verify_nonce( $n, $a = -1 ) { return 'nonce-' . $a === $n ? 1 : false; }
function wp_nonce_field( $a = -1, $n = '_wpnonce', $r = true, $echo = true ) { $h = '<input type="hidden" name="' . esc_attr( $n ) . '" value="nonce-' . esc_attr( $a ) . '">'; if ( $echo ) { echo $h; } return $h; }
function check_ajax_referer( $a = -1, $arg = false, $die = true ) { if ( 'nonce-' . $a !== ( $_POST[ (string) $arg ] ?? '' ) ) { throw new ZMH_Reply( false, 'bad nonce', 403 ); } return 1; }
function wp_send_json_success( $d = null, $s = 200 ) { throw new ZMH_Reply( true, $d, (int) $s ); }
function wp_send_json_error( $d = null, $s = 200 ) { throw new ZMH_Reply( false, $d, (int) $s ); }
function rest_ensure_response( $r ) { return $r; }
function get_bloginfo( $k = 'name' ) { return 'name' === $k ? (string) $GLOBALS['ZMH']['options']['blogname'] : ''; }
function get_locale() { return 'en_US'; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }
function get_template_directory_uri() { return 'https://app.example.com/theme'; }
function get_temp_dir() { return ZMH_DIR . '/'; }
function menu_page_url( $slug, $echo = true ) { return in_array( $slug, array( 'zdz-core-settings', 'zml-photo-reader' ), true ) ? admin_url( 'admin.php?page=' . $slug ) : ''; }
function add_submenu_page( ...$a ) { $GLOBALS['ZMH']['menu'][] = $a; return 'hook'; }
function wp_check_filetype( $n ) { return array( 'type' => preg_match( '/\.(jpe?g)$/i', (string) $n ) ? 'image/jpeg' : false, 'ext' => 'jpg' ); }
function wp_generate_uuid4() { return '00000000-0000-4000-8000-000000000000'; }
function wp_get_attachment_url( $id ) { return 'https://app.example.com/up/' . (int) $id . '.jpg'; }
function wp_get_attachment_image_url( $id, $s ) { return wp_get_attachment_url( $id ); }
function get_post_mime_type( $id ) { return isset( $GLOBALS['ZMH']['files'][ (int) $id ] ) ? 'image/jpeg' : false; }
function get_post_meta( $id, $key = '', $single = false ) { $v = $GLOBALS['ZMH']['post_meta'][ (int) $id ][ $key ] ?? null; return $single ? (string) $v : ( null === $v ? array() : array( $v ) ); }
function wp_delete_attachment( $id, $force = false ) { unset( $GLOBALS['ZMH']['files'][ (int) $id ] ); do_action( 'delete_attachment', $id, null ); return true; }
function wp_get_original_image_path( $id ) { return $GLOBALS['ZMH']['files'][ (int) $id ] ?? false; }
function get_attached_file( $id ) { return $GLOBALS['ZMH']['files'][ (int) $id ] ?? false; }
function media_handle_upload( ...$a ) { return zmh_att(); }
function wp_get_image_editor( $path ) { return is_file( $path ) ? new ZMH_Editor( $path ) : new WP_Error( 'no_file', 'No file.' ); }

/** An image editor that keeps the original's metadata in what it writes, as some servers' do. */
final class ZMH_Editor {
	private $path;
	public function __construct( string $path ) {
		if ( ! empty( $GLOBALS['ZMH']['crash'] ) && $GLOBALS['ZMH']['crash'] === $path ) { throw new Error( 'out of memory in the copy' ); }
		$this->path                  = $path;
		$GLOBALS['ZMH']['editor'] = array( 'open' );
	}
	public function maybe_exif_rotate() { $GLOBALS['ZMH']['editor'][] = 'upright'; return true; }
	public function get_size() { return $GLOBALS['ZMH']['size']; }
	public function resize( $w, $h, $crop = false ) { $GLOBALS['ZMH']['editor'][] = "resize {$w}x{$h}" . ( $crop ? ' crop' : '' ); return true; }
	public function set_quality( $q ) { $GLOBALS['ZMH']['editor'][] = 'quality ' . $q; return true; }
	public function save( $file, $mime ) { file_put_contents( $file, file_get_contents( $this->path ) ); return array( 'path' => $file, 'mime-type' => $mime ); }
}
/** One JPEG segment. */
function zmh_seg( int $code, string $payload ): string { return "\xFF" . chr( $code ) . pack( 'n', strlen( $payload ) + 2 ) . $payload; }
/** The bytes of a whole, tiny JPEG: a JFIF header, whatever segments are given, a table, and one scan. */
function zmh_jpeg( string $segments = '' ): string {
	return "\xFF\xD8" . zmh_seg( 0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0" ) . $segments . zmh_seg( 0xDB, "\0" . str_repeat( "\x10", 64 ) ) . zmh_seg( 0xDA, "\x01\x01\0\0\x3F\0" ) . "\x12\xFF\0\x34\xFF\xD0\x56" . "\xFF\xD9";
}
/** A photo on disk: its attachment id. */
function zmh_att( string $bytes = '' ): int {
	static $n = 500;
	$n++;
	$path = ZMH_DIR . '/a' . $n . '.jpg';
	file_put_contents( $path, '' !== $bytes ? $bytes : zmh_jpeg() );
	$GLOBALS['ZMH']['files'][ $n ] = $path;
	return $n;
}

/** The alert router, standing in: it records what it is asked to send and refuses the shared device as the real one does. */
final class ZDZ_Alert_Router {
	public static function get_instance() { return new self(); }
	public function resolve_channels( $type, $uid, $prefs = true ) { return in_array( $uid, $GLOBALS['ZMH']['email_on'], true ) ? array( 'in_app', 'push', 'email' ) : array( 'in_app', 'push' ); }
	public static function send( string $type, int $to, string $title, string $message, array $source = array() ): array {
		if ( ZDZ_Hierarchy::is_kiosk( $to ) ) { return array(); }
		$GLOBALS['ZMH']['sent'][] = compact( 'type', 'to', 'title', 'message', 'source' );
		return array( 'in_app' );
	}
}
/** Share grants, standing in: [ viewer => [ media id, ... ] ]. */
final class ZDZ_Media_Share {
	public static function is_kiosk( int $uid ): bool { return $uid <= 0 || ! get_userdata( $uid ) || ZDZ_Hierarchy::is_kiosk( $uid ); }
	public static function viewer_has_grant( int $viewer, int $media ): bool { return in_array( $media, $GLOBALS['ZMH']['grants'][ $viewer ] ?? array(), true ); }
}
/** The Privacy View account, standing in: the ids in ZMH['pv']. */
final class ZDZ_Privacy_View {
	public static function is_on( $uid = null ) { return in_array( null === $uid ? get_current_user_id() : (int) $uid, $GLOBALS['ZMH']['pv'] ?? array(), true ); }
}

/** Demo Mode, standing in: ZMH['demo']. */
final class ZDZ_Kiosk_Demo {
	public static function is_active() { return (bool) $GLOBALS['ZMH']['demo']; }
}

/** $wpdb over an in-memory SQLite database: the calls Media and the media classes make. */
final class ZMH_DB {
	public $prefix = 'wp_'; public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta'; public $last_error = ''; public $last_query = ''; public $insert_id = 0; public $pdo;
	/** Every statement run, in order. */
	public $log = array();
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT );
	}
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; }
		$i = 0;
		return preg_replace_callback( '/%[sdf]/', function ( $m ) use ( &$i, $a ) {
			$v = $a[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? sprintf( '%.7F', (float) $v ) : $this->pdo->quote( (string) $v ) );
		}, $q );
	}
	public function esc_like( $t ) { return addcslashes( (string) $t, '_%\\' ); }
	/** MySQL reads a backslash in LIKE as an escape; SQLite is told to. */
	private static function like( string $q ): string { return preg_replace( "/(LIKE\s+'(?:[^']|'')*\\\\(?:[^']|'')*')/i", "$1 ESCAPE '\\\\'", $q ); }
	public function get_charset_collate() { return ''; }
	private function run( $q ) {
		$this->log[]      = $this->last_query = (string) $q;
		$this->last_error = '';
		$q  = str_replace( array( 'BINARY marks_json', 'BINARY meta_json', 'INSERT IGNORE' ), array( 'marks_json', 'meta_json', 'INSERT OR IGNORE' ), (string) $q );
		$q  = self::like( $q );
		if ( preg_match( "/^\s*SHOW TABLES (LIKE\s+'(?:[^']|'')*'.*)$/is", $q, $m ) ) { $q = "SELECT name FROM sqlite_master WHERE type = 'table' AND name {$m[1]}"; }
		$st = $this->pdo->query( $q );
		if ( ! $st ) { $this->last_error = implode( ' ', array_map( 'strval', $this->pdo->errorInfo() ) ); }
		return $st;
	}
	// a failed read is an empty array, and last_error says why, as in WordPress
	public function get_results( $q, $o = 'OBJECT' ) { $st = $this->run( $q ); return $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : array(); }
	public function get_row( $q, $o = 'OBJECT' ) { $r = $this->get_results( $q ); return $r ? $r[0] : null; }
	public function get_col( $q, $n = 0 ) { return array_map( function ( $r ) { return array_values( $r )[0]; }, $this->get_results( $q ) ); }
	public function get_var( $q ) { $r = $this->get_row( $q ); return $r ? array_values( $r )[0] : null; }
	public function query( $q ) { $st = $this->run( $q ); return $st ? $st->rowCount() : false; }
	private function lit( $v ) { return null === $v ? 'NULL' : ( is_int( $v ) || is_float( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) ); }
	public function insert( $t, $data, $f = null ) {
		$st = $this->run( "INSERT INTO {$t} (" . implode( ', ', array_keys( $data ) ) . ') VALUES (' . implode( ', ', array_map( array( $this, 'lit' ), array_values( $data ) ) ) . ')' );
		if ( ! $st ) { return false; }
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return 1;
	}
	public function update( $t, $data, $where, $f = null, $wf = null ) {
		$pair = function ( $k, $v ) { return $k . ' = ' . $this->lit( $v ); };
		return $this->query( "UPDATE {$t} SET " . implode( ', ', array_map( $pair, array_keys( $data ), $data ) ) . ' WHERE ' . implode( ' AND ', array_map( $pair, array_keys( $where ), $where ) ) );
	}
	public function delete( $t, $where, $wf = null ) {
		return $this->query( "DELETE FROM {$t} WHERE " . implode( ' AND ', array_map( function ( $k, $v ) { return $k . ' = ' . $this->lit( $v ); }, array_keys( $where ), $where ) ) );
	}
	/** The columns a table has now. */
	public function columns( string $t ): array { return array_column( $this->pdo->query( "PRAGMA table_info({$t})" )->fetchAll( PDO::FETCH_ASSOC ), 'name' ); }
}
$GLOBALS['wpdb'] = $wpdb = new ZMH_DB();

/** dbDelta() for one CREATE TABLE: makes the table, or adds the columns an existing one lacks. */
function dbDelta( $sql ) {
	global $wpdb;
	if ( ! preg_match( '/CREATE TABLE\s+(\S+)\s*\((.*)\)[^)]*$/s', $sql, $m ) ) { return array(); }
	$cols = array(); $keys = array();
	foreach ( preg_split( '/,\s*\n/', trim( $m[2] ) ) as $line ) {
		$line = trim( $line );
		if ( 0 === stripos( $line, 'PRIMARY KEY' ) ) { continue; }
		if ( preg_match( '/^(UNIQUE\s+)?KEY\s+(\w+)\s*\(([^)]*)\)/i', $line, $k ) ) { $keys[] = array( '' !== $k[1], $k[2], $k[3] ); continue; }
		if ( ! preg_match( '/^(\w+)\s+(.*)$/s', $line, $c ) ) { continue; }
		$auto          = false !== stripos( $c[2], 'AUTO_INCREMENT' );
		$cols[ $c[1] ] = $auto ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
			: ( preg_match( '/INT/i', $c[2] ) ? 'INTEGER' : 'TEXT' ) . ( preg_match( "/DEFAULT\s+('(?:[^']|'')*'|-?[0-9.]+)/i", $c[2], $d ) ? ' DEFAULT ' . $d[1] : '' );
	}
	$have = $wpdb->columns( $m[1] );
	if ( ! $have ) {
		$wpdb->pdo->query( "CREATE TABLE {$m[1]} (" . implode( ', ', array_map( function ( $n, $t ) { return $n . ' ' . $t; }, array_keys( $cols ), $cols ) ) . ')' );
		foreach ( $keys as $k ) { $wpdb->pdo->query( 'CREATE ' . ( $k[0] ? 'UNIQUE ' : '' ) . "INDEX {$m[1]}__{$k[1]} ON {$m[1]} ({$k[2]})" ); }
		return array();
	}
	foreach ( array_diff_key( $cols, array_flip( $have ) ) as $n => $t ) { $wpdb->pdo->query( "ALTER TABLE {$m[1]} ADD COLUMN {$n} {$t}" ); }
	return array();
}

$zmh_root = dirname( __DIR__, 3 );
$wpdb->pdo->query( "CREATE TABLE wp_zdz_user_media ( id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, file_url TEXT NOT NULL DEFAULT '', thumbnail_url TEXT NOT NULL DEFAULT '', filename TEXT DEFAULT '', title TEXT NOT NULL DEFAULT 'Untitled', description TEXT, media_type TEXT NOT NULL DEFAULT 'photo', source_app TEXT NOT NULL DEFAULT '', source_ref TEXT DEFAULT '', privacy TEXT NOT NULL DEFAULT 'private', wp_attachment_id INTEGER DEFAULT 0, captured_at TEXT NULL, gps_lat REAL NULL, gps_lng REAL NULL, meta_json TEXT NULL, marks_json TEXT NULL, share_token TEXT DEFAULT 'token-token-token-token-0', created_at TEXT NOT NULL, updated_at TEXT NULL )" );
foreach ( array( 'user-roles', 'hierarchy', 'capabilities', 'party', 'media-marks', 'user-media', 'business-profile' ) as $zmh_c ) {
	require_once $zmh_root . '/zorderz/inc/class-zdz-' . $zmh_c . '.php';
}
require_once $zmh_root . '/zorderz-apps/team-files.php';
require_once $zmh_root . '/zorderz-apps/apps/media/app.php';

$GLOBALS['zmh_pass'] = 0;
$GLOBALS['zmh_fail'] = 0;
function zmh_ok( $c, string $l ): void {
	if ( $c ) { $GLOBALS['zmh_pass']++; return; }
	$GLOBALS['zmh_fail']++;
	echo 'FAIL  ' . $l . "\n";
}
function zmh_same( $want, $got, string $l ): void { zmh_ok( $want === $got, $l . '; got ' . json_encode( $got ) . ', want ' . json_encode( $want ) ); }
function zmh_done(): void {
	echo $GLOBALS['zmh_pass'] . ' passed, ' . $GLOBALS['zmh_fail'] . " failed\n";
	exit( $GLOBALS['zmh_fail'] || ! $GLOBALS['zmh_pass'] ? 1 : 0 );
}
/** One media record. $extra overrides any column. */
function zmh_row( int $id, int $uid, string $privacy, string $at, array $extra = array() ): int {
	global $wpdb;
	$wpdb->insert( 'wp_zdz_user_media', array_merge( array( 'id' => $id, 'user_id' => $uid, 'file_url' => 'https://app.example.com/f' . $id . '.jpg', 'title' => 'Photo ' . $id, 'media_type' => 'photo', 'source_app' => 'zdz-camera', 'privacy' => $privacy, 'created_at' => $at ), $extra ) );
	return $id;
}
/** Call one of Media's AJAX handlers as $uid. */
function zmh_call( string $fn, int $uid, array $post = array() ): ?ZMH_Reply {
	$GLOBALS['ZMH']['uid'] = $uid;
	$_POST = array_merge( array( 'nonce' => 'nonce-' . ZML_NONCE ), $post );
	try { $fn(); } catch ( ZMH_Reply $r ) { return $r; }
	return null;
}
function zmh_ids( ?ZMH_Reply $r ): array { return array_map( function ( $i ) { return $i['id']; }, $r && $r->ok ? ( $r->data['items'] ?? array() ) : array() ); }
