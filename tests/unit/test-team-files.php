<?php
/**
 * The team's files are private media items under names nobody can guess: zorderz/inc/class-zdz-team-files.php,
 * zorderz-apps/team-files.php, and every upload road. (What a visitor is told: test-visitor-door.php.)
 *
 * Run: php tests/unit/test-team-files.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
$ROOT = dirname( __DIR__, 2 );
$fail = 0;
$n    = 0;
function check( $ok, string $what ): void {
	global $fail, $n;
	$n++;
	if ( ! $ok ) {
		$fail++;
		echo "FAIL $what\n";
	}
}

/* ------------------------------------------------------------------ a small WordPress */

final class TF_WP {
	public static $user    = 0;
	public static $filters = array();
	public static $options = array();
	public static $mods    = array();
	public static $cron    = array();
	public static $trans   = array();
}
/** $wpdb over SQLite in memory. */
final class TF_DB {
	public $prefix = 'wp_', $posts = 'wp_posts', $postmeta = 'wp_postmeta', $last_error = '', $broken = false;
	public $db;
	public function __construct() {
		$this->db = new PDO( 'sqlite::memory:' );
		$this->db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->db->query( "CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_parent INTEGER DEFAULT 0, post_content TEXT DEFAULT '' )" );
		$this->db->query( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
		$this->db->query( "CREATE TABLE wp_zdz_user_media ( id INTEGER PRIMARY KEY, wp_attachment_id INTEGER DEFAULT 0, media_type TEXT DEFAULT 'photo', file_url TEXT DEFAULT '', meta_json TEXT DEFAULT '' )" );
	}
	public function prepare( $q, ...$a ) {
		$a = 1 === count( $a ) && is_array( $a[0] ) ? $a[0] : $a;
		$i = 0;
		return preg_replace_callback( '/%([ds])/', function ( $m ) use ( $a, &$i ) { $v = $a[ $i++ ]; return 'd' === $m[1] ? (string) (int) $v : $this->db->quote( (string) $v ); }, $q );
	}
	public function esc_like( $s ) { return $s; }
	private function rows( $q, $mode ) {
		$this->last_error = '';
		if ( $this->broken ) { $this->last_error = 'gone away'; return array(); }
		if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'/", $q, $m ) ) { return PDO::FETCH_NUM === $mode ? array( array( $m[1] ) ) : array(); }
		return $this->db->query( $q )->fetchAll( $mode );
	}
	public function get_var( $q ) { $r = $this->rows( $q, PDO::FETCH_NUM ); return $r ? $r[0][0] : null; }
	public function get_col( $q ) { return array_column( $this->rows( $q, PDO::FETCH_NUM ), 0 ); }
	public function get_results( $q, $o = '' ) { return $this->rows( $q, PDO::FETCH_ASSOC ); }
	public function update( $t, $set, $where, $f = null, $wf = null ) {
		$s = array(); $w = array();
		foreach ( $set as $k => $v ) { $s[] = $k . '=' . $this->db->quote( (string) $v ); }
		foreach ( $where as $k => $v ) { $w[] = $k . '=' . $this->db->quote( (string) $v ); }
		$done = $this->db->query( "UPDATE $t SET " . implode( ',', $s ) . ' WHERE ' . implode( ' AND ', $w ) );
		return $done ? $done->rowCount() : false;
	}
}
function add_filter( $h, $cb, $p = 10, $n = 1 ) { TF_WP::$filters[ $h ][] = array( $cb, $n ); return true; }
function add_action( $h, $cb, $p = 10, $n = 1 ) { return add_filter( $h, $cb, $p, $n ); }
function apply_filters( $h, $v, ...$a ) { foreach ( TF_WP::$filters[ $h ] ?? array() as $f ) { $v = call_user_func_array( $f[0], array_slice( array_merge( array( $v ), $a ), 0, $f[1] ) ); } return $v; }
function current_user_can( $c ) { return 1 === TF_WP::$user; }
function __( $s, $d = '' ) { return $s; }
function esc_sql( $s ) { return str_replace( "'", "''", $s ); }
function get_option( $k, $d = false ) { return TF_WP::$options[ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { TF_WP::$options[ $k ] = $v; return true; }
function delete_option( $k ) { unset( TF_WP::$options[ $k ] ); return true; }
function get_transient( $k ) { return TF_WP::$trans[ $k ] ?? false; }
function set_transient( $k, $v, $t ) { TF_WP::$trans[ $k ] = $v; return true; }
function get_theme_mod( $k ) { return TF_WP::$mods[ $k ] ?? false; }
function get_theme_mods() { return TF_WP::$mods; }
function get_post_types( $a ) { return array( 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment' ); }
function get_post_type( $id ) { global $wpdb; return $wpdb->get_var( 'SELECT post_type FROM wp_posts WHERE ID=' . (int) $id ) ?? false; }
function get_post_field( $f, $id ) { global $wpdb; return (string) $wpdb->get_var( "SELECT $f FROM wp_posts WHERE ID=" . (int) $id ); }
function attachment_url_to_postid( $u ) { global $wpdb; return (int) $wpdb->get_var( 'SELECT post_id FROM wp_postmeta WHERE meta_key=\'_wp_attached_file\' AND meta_value=' . $wpdb->db->quote( (string) preg_replace( '#^.*/uploads/#', '', $u ) ) ); }
function clean_post_cache( $id ) {}
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_doing_ajax() { return false; }
function wp_next_scheduled( $h ) { return in_array( $h, TF_WP::$cron, true ); }
function wp_schedule_single_event( $t, $h ) { TF_WP::$cron[] = $h; return true; }
function wp_clear_scheduled_hook( $h ) { TF_WP::$cron = array_values( array_diff( TF_WP::$cron, array( $h ) ) ); }

$wpdb = new TF_DB();
require $ROOT . '/zorderz-apps/team-files.php';
require $ROOT . '/zorderz/inc/class-zdz-team-files.php';

/* ------------------------------------------------------------------ names and the media item's own fields */

$a = zdz_team_file_name( 'Lamp for Pat Example 12 Sample Lane.JPG' );
check( 1 === preg_match( '/^zdz-[0-9a-f]{32}\.jpg$/', $a ), 'a stored name is random and keeps the ending: ' . $a );
check( $a !== zdz_team_file_name( 'Lamp for Pat Example 12 Sample Lane.JPG' ), 'never the same twice' );
check( 1 === preg_match( '/^zdz-[0-9a-f]{32}\.heic$/', zdz_team_file_name_cb( '/up', 'IMG_1.heic', '.heic' ) ), 'as WordPress calls it' );
check( 1 === preg_match( '/^zdz-[0-9a-f]{32}\.png$/', zdz_team_file_name_cb( '/up', 'IMG_1', '.png' ) ), 'and when the name comes without its ending' );
check( 1 === preg_match( '/^zdz-[0-9a-f]{32}$/', zdz_team_file_name( 'x.p h p' ) ), 'a strange ending is dropped' );
check( 'private' === zdz_team_file_post( array( 'post_status' => 'inherit', 'post_title' => 'A' ) )['post_status'] && 'A' === zdz_team_file_post( array( 'post_title' => 'A' ) )['post_title'], 'private whatever the app says, its title kept' );
$o = zdz_team_file_overrides( array( 'mimes' => array( 'png' => 'image/png' ), 'unique_filename_callback' => 'other' ) );
check( 'zdz_team_file_name_cb' === $o['unique_filename_callback'] && false === $o['test_form'] && isset( $o['mimes'] ), 'the overrides' );

/* ------------------------------------------------------------------ every upload road (read in the source) */

$roads = 0;
$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $ROOT, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $f ) {
	$p = str_replace( '\\', '/', $f->getPathname() );
	if ( ! preg_match( '#^' . preg_quote( $ROOT, '#' ) . '/(zorderz|zorderz-apps)/#', $p ) || 'php' !== $f->getExtension() || preg_match( '#/(tests|vendor|bundled)/#', $p ) || str_ends_with( $p, '/zorderz-apps/team-files.php' ) ) {
		continue;
	}
	$src = '';   // the code without its comments
	foreach ( token_get_all( (string) file_get_contents( $p ) ) as $t ) {
		$src .= is_array( $t ) ? ( in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? '' : $t[1] ) : $t;
	}
	if ( ! preg_match_all( '/(?<![\w>:\'"])(media_handle_upload|media_handle_sideload|wp_insert_attachment|wp_handle_upload|wp_handle_sideload)\s*(\((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|(?2))*+\))/', $src, $m, PREG_SET_ORDER ) ) {
		continue;
	}
	foreach ( $m as $call ) {
		$roads++;
		$where = substr( $p, strlen( $ROOT ) + 1 ) . ': ' . $call[1];
		$args  = $call[2];
		if ( 0 === strpos( $call[1], 'media_' ) || 'wp_insert_attachment' === $call[1] ) {
			check( str_contains( $args, 'zdz_team_file_post(' ) || 1 === preg_match( "/'post_status'\\s*=>\\s*'private'/", $args ), "$where stores a private media item" );
		}
		// The name: random by the helpers, by the app's own callback, or made just before (the paper's pages and the chat).
		$own = array( 'class-zagr-paper.php' => 'self::random_name(', 'class-zim-attachments.php' => 'bin2hex( random_bytes( 16 ) )', 'class-zdz-setup.php' => 'bin2hex( random_bytes( 16 ) )' )[ basename( $p ) ] ?? '';
		if ( 'wp_insert_attachment' !== $call[1] ) {
			check( str_contains( $args, 'zdz_team_file_overrides(' ) || str_contains( $args, 'zdz_team_file_name(' ) || str_contains( $args, 'unique_filename_callback' ) || ( str_contains( $args, '$file_array' ) && str_contains( $src, 'zdz_team_file_name(' ) ) || ( '' !== $own && str_contains( $src, $own ) ), "$where stores it under a random name" );
		}
	}
}
check( $roads >= 17, "the upload roads were found ($roads)" );
check( str_contains( (string) file_get_contents( $ROOT . '/zorderz/inc/class-zdz-user-media.php' ), 'ZDZ_Team_Files::keep( $att_id )' ), 'the media store sees to it for every plugin' );

/* ------------------------------------------------------------------ the files stored before */

$wpdb->db->query( 'DELETE FROM wp_posts' );
$item = static function ( int $id, string $file, string $status = 'inherit' ) use ( $wpdb ) {
	$wpdb->db->query( "INSERT INTO wp_posts ( ID, post_type, post_status ) VALUES ( $id, 'attachment', '$status' )" );
	$wpdb->db->query( "INSERT INTO wp_postmeta ( post_id, meta_key, meta_value ) VALUES ( $id, '_wp_attached_file', '$file' )" );
};
$row = static function ( int $att, string $url = '', string $meta = '' ) use ( $wpdb ) { $wpdb->db->query( "INSERT INTO wp_zdz_user_media ( wp_attachment_id, file_url, meta_json ) VALUES ( $att, '$url', '$meta' )" ); };
$st  = static function ( int $id ) { return get_post_field( 'post_status', $id ); };
$item( 10, '2026/12/lamp.jpg' );            $row( 10 );                                          // a photo
$item( 11, '2026/12/clip.mp4' );            $row( 11, '', '{"poster_attachment_id":12}' );       // a clip and its still
$item( 12, '2026/12/poster.jpg' );
$item( 13, '2026/12/shelf.jpg' );           $row( 0, 'https://example.com/wp-content/uploads/2026/12/shelf.jpg' );   // a row without a number
$item( 14, '2026/12/table.jpg' );           $row( 14 );                                          // on a published page, at a smaller size
$item( 15, '2026/12/table-2.jpg' );         $row( 15 );                                          // beside it, on no page
$item( 16, '2026/12/logo.png' );            $row( 16 );                                          // the site's logo
$item( 17, '2026/12/icon.png' );            $row( 17 );                                          // named by the theme's settings
$item( 18, '2026/12/cover.jpg' );           $row( 18 );                                          // a published page's picture
$item( 19, '2026/12/wall.jpg' );            $row( 19 );                                          // in a gallery
$item( 20, '2026/12/draft.jpg' );           $row( 20 );                                          // on a draft only
$item( 21, '2026/12/screenshot.jpg' );                                                           // an app's own, without a row
$item( 22, '2026/12/brochure.jpg' );                                                             // nobody's: uploaded in wp-admin
$item( 23, '2026/12/chat.jpg', 'private' );
$wpdb->db->query( "INSERT INTO wp_posts ( ID, post_type, post_status, post_content ) VALUES
	( 100, 'page', 'publish', '<img src=\"https://example.com/wp-content/uploads/2026/12/table-300x225.jpg\">' ),
	( 101, 'post', 'publish', '[gallery columns=\"2\" ids=\"5, 19\"]' ),
	( 102, 'page', 'draft', 'https://example.com/wp-content/uploads/2026/12/draft.jpg' ),
	( 103, 'page', 'publish', '' )" );
$wpdb->db->query( "INSERT INTO wp_postmeta ( post_id, meta_key, meta_value ) VALUES ( 103, '_thumbnail_id', '18' )" );
TF_WP::$mods = array( 'custom_logo' => 16, 'header_image' => 'https://example.com/wp-content/uploads/2026/12/icon.png' );
add_filter( 'zdz_team_file_ids', static function ( $mine, $ids ) { return array_merge( $mine, array_intersect( array( 21, 999 ), $ids ) ); }, 10, 2 );

$wpdb->broken = true;
$s = ZDZ_Team_Files::run();
check( 0 === $s['done'] && 0 === $s['set'] && ZDZ_Team_Files::pending(), 'a database that does not answer finishes nothing' );
$wpdb->broken = false;
ZDZ_Team_Files::schedule();
check( array( 'zdz_team_files_step' ) === TF_WP::$cron, 'the walk is on the clock' );
$s = ZDZ_Team_Files::run();
foreach ( array( 10, 11, 12, 13, 15, 20, 21, 23 ) as $id ) {
	check( 'private' === $st( $id ), "item $id is private" );
}
foreach ( array( 14 => 'on a page', 16 => 'the logo', 17 => 'the theme\'s picture', 18 => 'a page\'s cover', 19 => 'in a gallery', 22 => 'the site\'s own upload' ) as $id => $why ) {
	check( 'inherit' === $st( $id ), "item $id stays: $why" );
}
check( $s['done'] > 0 && 7 === $s['set'] && 5 === $s['kept'] && array() === TF_WP::$cron && ! ZDZ_Team_Files::pending(), 'it finished, and says what it did: ' . json_encode( $s ) );

$item( 30, '2026/12/old.jpg' ); $row( 30 );
ZDZ_Team_Files::run();
check( 'inherit' === $st( 30 ), 'a finished walk does nothing more' );
ZDZ_Team_Files::again();
check( ZDZ_Team_Files::pending() && ZDZ_Team_Files::run()['done'] && 'private' === $st( 30 ), 'after the company\'s data came in, everything is walked again' );

for ( $i = 200; $i < 460; $i++ ) { $item( $i, "2026/12/many-$i.jpg" ); $row( $i ); }
ZDZ_Team_Files::again();
$m = new ReflectionMethod( 'ZDZ_Team_Files', 'batch_of_rows' ); $m->setAccessible( true );
$one = $m->invoke( null, ZDZ_Team_Files::state() );
check( 'private' === $st( 200 ) && 'inherit' === $st( 459 ) && $one['rows'] > 0, 'one batch does its share and keeps its place' );
ZDZ_Team_Files::run();
check( 'private' === $st( 459 ), 'the next one goes on from there' );

TF_WP::$user = 1; TF_WP::$trans = array(); ZDZ_Team_Files::again();
ZDZ_Team_Files::run_from_admin();
check( ! ZDZ_Team_Files::pending(), 'without WP-Cron an administrator\'s page does it' );
ZDZ_Team_Files::again(); ZDZ_Team_Files::run_from_admin();
check( ZDZ_Team_Files::pending(), 'once a minute' );
TF_WP::$user = 7; TF_WP::$trans = array(); ZDZ_Team_Files::run_from_admin();
check( ZDZ_Team_Files::pending(), 'and nobody else\'s does' );

$item( 40, '2026/12/other-plugin.jpg' ); ZDZ_Team_Files::keep( 40 );
check( 'private' === $st( 40 ), 'a plugin\'s photo kept in the media store is private too' );
ZDZ_Team_Files::keep( 14 ); ZDZ_Team_Files::keep( 100 ); ZDZ_Team_Files::keep( 0 );
check( 'inherit' === $st( 14 ) && 'publish' === $st( 100 ), 'but nothing a page shows, and no page' );
check( ZDZ_Team_Files::is_team_file( 10 ) && ZDZ_Team_Files::is_team_file( 21 ) && ! ZDZ_Team_Files::is_team_file( 23 ) && ! ZDZ_Team_Files::is_team_file( 22 ), 'whose file it is' );

echo $fail ? "$fail of $n checks failed\n" : "OK, $n checks\n";
exit( $fail ? 1 : 0 );
