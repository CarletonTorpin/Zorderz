<?php
/**
 * A small WordPress for the standalone Receipts scripts (test-receipts-*.php): posts and their meta, options, filters,
 * people, transients and the uploads folder, all in memory. A JSON reply or a wp_die() ends the handler by throwing.
 * Each script runs in its own process, so nothing here meets another test. Not a test file itself.
 *
 * @package Zorderz\Tests
 */

if ( 'cli' !== PHP_SAPI && ! defined( 'ZRCPT_TEST_SERVER' ) ) {
	exit;
}
error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
ini_set( 'error_log', '/dev/null' );
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/team-files.php';

class ZRCPT_Test_WP {
	public static $posts      = array();
	public static $meta       = array();
	public static $options    = array();
	public static $filters    = array();
	public static $transients = array();
	public static $users      = array();
	public static $user_meta  = array();
	public static $uid        = 0;
	public static $caps       = array();   // user id => caps
	public static $nonce_ok   = true;
	public static $ajax       = false;
	public static $admin      = false;
	public static $cron       = false;
	public static $next_id    = 5000;
	public static $mail       = array();
	public static $http       = array();
	public static $web        = null;      // a script may answer for a provider: ( method, address, args ) => array( code, body )
	public static $uploads    = '';
	public static $pass       = 0;
	public static $fail       = 0;

	public static function post( int $id, array $meta = array(), array $fields = array() ): void {
		self::$posts[ $id ] = new WP_Post( $fields + array( 'ID' => $id ) );
		self::$meta[ $id ]  = $meta;
	}
	/** Run a handler; array( 'ok'|'error'|'die'|'none', data ). */
	public static function run( callable $fn ): array {
		$level = ob_get_level();
		ob_start();
		$out = array( 'none', null );
		try {
			$fn();
		} catch ( ZRCPT_Test_Json $j ) {
			$out = array( $j->ok ? 'ok' : 'error', $j->data );
		} catch ( ZRCPT_Test_Die $d ) {
			$out = array( 'die', $d->getMessage() );
		}
		while ( ob_get_level() > $level ) { // a handler may have ended or opened buffers of its own
			ob_end_clean();
		}
		return $out;
	}
	/** One request to a provider: noted, and answered by $web; without it there is no web. */
	public static function web( string $method, $url, $args ) {
		self::$http[] = $url;
		return self::$web ? call_user_func( self::$web, $method, (string) $url, (array) $args ) : new WP_Error( 'http', 'no web in tests' );
	}
}
class ZRCPT_Test_Json extends Exception {
	public $ok;
	public $data;
	public function __construct( $ok, $data ) { $this->ok = $ok; $this->data = $data; parent::__construct( 'json' ); }
}
class ZRCPT_Test_Die extends Exception {}

function check( $ok, string $label, $shown = null ): void {
	if ( $ok ) {
		ZRCPT_Test_WP::$pass++;
		return;
	}
	ZRCPT_Test_WP::$fail++;
	echo 'FAIL  ' . $label . ( null === $shown ? '' : ' -- ' . json_encode( $shown, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) ) . "\n";
}
function finish(): void {
	echo ZRCPT_Test_WP::$pass . ' passed, ' . ZRCPT_Test_WP::$fail . " failed\n";
	exit( ZRCPT_Test_WP::$fail ? 1 : 0 );
}

#[AllowDynamicProperties]
class WP_Post {
	public $ID;
	public $post_type         = 'zrcpt_receipt';
	public $post_title        = '';
	public $post_name         = '';
	public $post_status       = 'publish';
	public $post_author       = 0;
	public $post_parent       = 0;
	public $post_date         = '2026-03-02 10:00:00';
	public $post_date_gmt     = '2026-03-02 10:00:00';
	public $post_modified_gmt = '2026-03-02 10:00:00';
	public function __construct( $a ) {
		foreach ( (array) $a as $k => $v ) { $this->$k = $v; }
	}
}
class WP_Error {
	private $c;
	private $m;
	private $d;
	public function __construct( $c = '', $m = '', $d = '' ) { $this->c = $c; $this->m = $m; $this->d = $d; }
	public function get_error_code() { return $this->c; }
	public function get_error_message() { return $this->m; }
	public function get_error_data() { return $this->d; }
}
class WP_Query {
	public $posts       = array();
	public $found_posts = 0;
	public function __construct( $args ) {
		$ids = array_keys( ZRCPT_Test_WP::$posts );
		sort( $ids );
		if ( 'DESC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) ) {
			$ids = array_reverse( $ids );
		}
		$ids = array_values( array_filter( $ids, static function ( $id ) use ( $args ) {
			$p = ZRCPT_Test_WP::$posts[ $id ];
			foreach ( array( 'post_type', 'post_status' ) as $k ) {
				if ( ! empty( $args[ $k ] ) && 'any' !== $args[ $k ] && ! in_array( $p->$k, (array) $args[ $k ], true ) ) { return false; }
			}
			if ( 'any' === ( $args['post_status'] ?? '' ) && 'trash' === $p->post_status ) { return false; } // 'any' is any but the trash
			// like WordPress: an empty name adds no filter
			if ( '' !== (string) ( $args['name'] ?? '' ) && $p->post_name !== $args['name'] ) { return false; }
			if ( ! empty( $args['author'] ) && (int) $p->post_author !== (int) $args['author'] ) { return false; }
			if ( ! empty( $args['meta_key'] ) && ! isset( ZRCPT_Test_WP::$meta[ $id ][ $args['meta_key'] ] ) ) { return false; }
			$rel  = 'AND';
			$hits = array();
			foreach ( (array) ( $args['meta_query'] ?? array() ) as $k => $q ) {
				if ( 'relation' === $k ) { $rel = $q; continue; }
				$have   = ZRCPT_Test_WP::$meta[ $id ][ $q['key'] ] ?? null;
				$cmp    = $q['compare'] ?? ( array_key_exists( 'value', $q ) ? '=' : 'EXISTS' );
				$list   = null === $have ? array() : ( is_array( $have ) && isset( $have['__many'] ) ? $have['__many'] : array( $have ) );
				$lower  = static function ( $x ) { return is_scalar( $x ) ? strtolower( (string) $x ) : ''; }; // the database compares without regard to case
				$same   = (bool) array_intersect( array_map( $lower, (array) ( $q['value'] ?? '' ) ), array_map( $lower, $list ) ); // '=' and 'IN'
				$hits[] = 'NOT EXISTS' === $cmp ? ! $list : ( 'EXISTS' === $cmp ? (bool) $list : $same );
			}
			return ! $hits || ( 'OR' === $rel ? in_array( true, $hits, true ) : ! in_array( false, $hits, true ) );
		} ) );
		$this->found_posts = count( $ids );
		$n                 = (int) ( $args['posts_per_page'] ?? 10 );
		$ids               = $n < 0 ? $ids : array_slice( $ids, 0, $n );
		$this->posts       = 'ids' === ( $args['fields'] ?? '' ) ? $ids : array_map( 'get_post', $ids );
	}
	public function have_posts() { return (bool) $this->posts; }
	public function set_404() {}
}

/* hooks */
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { ZRCPT_Test_WP::$filters[ $hook ][ $prio ][] = $cb; return true; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { return add_filter( $hook, $cb, $prio, $args ); }
function remove_filter( $hook, $cb, $prio = 10 ) {
	ZRCPT_Test_WP::$filters[ $hook ][ $prio ] = array_values( array_filter( ZRCPT_Test_WP::$filters[ $hook ][ $prio ] ?? array(), static function ( $x ) use ( $cb ) { return $x !== $cb; } ) );
	return true;
}
function has_filter( $hook, $cb = false ) { return (bool) array_filter( ZRCPT_Test_WP::$filters[ $hook ] ?? array() ); }
function apply_filters( $hook, $value = null, ...$rest ) {
	$by = ZRCPT_Test_WP::$filters[ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $cb ) { $value = $cb( $value, ...$rest ); }
	}
	return $value;
}
function do_action( $hook, ...$rest ) { apply_filters( $hook, $rest[0] ?? null, ...array_slice( $rest, 1 ) ); }
function add_shortcode( ...$a ) {}
function register_post_type( $t, $a = array() ) { $GLOBALS['zrcpt_test_types'][ $t ] = $a; }
function add_rewrite_rule( ...$a ) {}
function flush_rewrite_rules() {}
function register_setting( ...$a ) {}
function add_settings_section( ...$a ) {}
function add_settings_field( ...$a ) {}
function add_submenu_page( $parent, $title, $menu, $cap, $slug, $cb = null ) { $GLOBALS['zrcpt_test_menus'][] = $slug; return $slug; }

/* options, transients, meta, posts */
function get_option( $k, $d = false ) { return ZRCPT_Test_WP::$options[ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) {
	$was = ZRCPT_Test_WP::$options[ $k ] ?? null;
	ZRCPT_Test_WP::$options[ $k ] = $v;
	if ( null !== $was && $was !== $v ) { do_action( "update_option_$k", $was, $v ); }
	return true;
}
function add_option( $k, $v = '', $d = '', $a = null ) { if ( isset( ZRCPT_Test_WP::$options[ $k ] ) ) { return false; } ZRCPT_Test_WP::$options[ $k ] = $v; return true; }
function delete_option( $k ) { do_action( 'delete_option', $k ); unset( ZRCPT_Test_WP::$options[ $k ] ); return true; }
function get_transient( $k ) { return ZRCPT_Test_WP::$transients[ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { ZRCPT_Test_WP::$transients[ $k ] = $v; return true; }
function delete_transient( $k ) { unset( ZRCPT_Test_WP::$transients[ $k ] ); return true; }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function get_post_meta( $id, $key = '', $single = false ) {
	$v    = ZRCPT_Test_WP::$meta[ (int) $id ][ $key ] ?? null;
	$many = is_array( $v ) && isset( $v['__many'] ) ? $v['__many'] : ( null === $v ? array() : array( $v ) );
	return $single ? ( $many[0] ?? '' ) : $many;
}
function update_post_meta( $id, $key, $value ) { ZRCPT_Test_WP::$meta[ (int) $id ][ $key ] = wp_unslash( $value ); return true; }
function add_post_meta( $id, $key, $value, $unique = false ) {
	$have                                      = get_post_meta( $id, $key, false );
	$have[]                                    = wp_unslash( $value );
	ZRCPT_Test_WP::$meta[ (int) $id ][ $key ] = array( '__many' => $have );
	return true;
}
function delete_post_meta( $id, $key ) { unset( ZRCPT_Test_WP::$meta[ (int) $id ][ $key ] ); return true; }
function get_post( $id ) { return $id instanceof WP_Post ? $id : ( ZRCPT_Test_WP::$posts[ (int) $id ] ?? null ); }
function get_post_type( $id = null ) { $p = get_post( $id ); return $p ? $p->post_type : false; }
function get_the_title( $id ) { $p = get_post( $id ); return $p ? $p->post_title : ''; }
function get_posts( $args ) { return ( new WP_Query( $args + array( 'posts_per_page' => 5 ) ) )->posts; }
function get_page_by_path( $slug, $o = OBJECT, $type = 'page' ) {
	foreach ( ZRCPT_Test_WP::$posts as $p ) { if ( $p->post_name === $slug && in_array( $p->post_type, (array) $type, true ) ) { return $p; } }
	return null;
}
function get_permalink( $id ) {
	$p = get_post( $id );
	return $p ? (string) apply_filters( 'post_type_link', home_url( '/?post_type=' . $p->post_type . '&p=' . $p->ID ), $p ) : false;
}
function wp_insert_post( $a, $err = false ) {
	$id = ++ZRCPT_Test_WP::$next_id;
	ZRCPT_Test_WP::post( $id, array(), $a );
	ZRCPT_Test_WP::$posts[ $id ]->guid = (string) get_permalink( $id ); // like WordPress: the address, as it is told while the post is made
	return $id;
}
function get_the_guid( $id ) { $p = get_post( $id ); return (string) apply_filters( 'get_the_guid', $p->guid ?? '', (int) $id ); }
function wp_doing_cron() { return ZRCPT_Test_WP::$cron; }
function wp_update_post( $a, $err = false ) {
	foreach ( $a as $k => $v ) { ZRCPT_Test_WP::$posts[ (int) $a['ID'] ]->$k = $v; }
	return (int) $a['ID'];
}
function wp_delete_post( $id, $force = false ) { $p = get_post( $id ); unset( ZRCPT_Test_WP::$posts[ (int) $id ], ZRCPT_Test_WP::$meta[ (int) $id ] ); return $p ? $p : false; }
function wp_get_attachment_url( $id ) { $f = (string) get_post_meta( $id, '_wp_attached_file', true ); return '' === $f ? false : home_url( '/wp-content/uploads/' . $f ); }
function attachment_url_to_postid( $url ) {
	foreach ( array_keys( ZRCPT_Test_WP::$meta ) as $id ) { if ( wp_get_attachment_url( $id ) === $url ) { return $id; } }
	return 0;
}
function wp_tempnam( $f = '' ) { return (string) tempnam( ZRCPT_Test_WP::$uploads . '/2026/03', 'tmp-' ); }
function media_handle_sideload( $file, $parent = 0, $title = null, $data = array() ) {
	$id = ++ZRCPT_Test_WP::$next_id;
	@unlink( $file['tmp_name'] );
	ZRCPT_Test_WP::post( $id, array( '_wp_attached_file' => '2026/03/' . $file['name'] ), array( 'post_type' => 'attachment', 'post_status' => $data['post_status'] ?? 'inherit', 'post_title' => (string) $title, 'post_parent' => $parent, 'post_author' => ZRCPT_Test_WP::$uid ) );
	return $id;
}
function wp_get_attachment_metadata( $id ) { return ZRCPT_Test_WP::$meta[ (int) $id ]['_wp_attachment_metadata'] ?? array(); }
function get_attached_file( $id ) { $f = (string) get_post_meta( $id, '_wp_attached_file', true ); return '' === $f ? false : ZRCPT_Test_WP::$uploads . '/' . $f; }
function wp_upload_dir() { return array( 'basedir' => ZRCPT_Test_WP::$uploads, 'baseurl' => home_url( '/wp-content/uploads' ), 'error' => false ); }

/* people */
function get_current_user_id() { return ZRCPT_Test_WP::$uid; }
function is_user_logged_in() { return ZRCPT_Test_WP::$uid > 0; }
function user_can( $u, $cap, ...$a ) { $id = is_object( $u ) ? $u->ID : (int) $u; return in_array( $cap, ZRCPT_Test_WP::$caps[ $id ] ?? array(), true ); }
function current_user_can( $cap, ...$a ) { return user_can( ZRCPT_Test_WP::$uid, $cap, ...$a ); }
function get_userdata( $id ) { return isset( ZRCPT_Test_WP::$users[ (int) $id ] ) ? (object) ( ZRCPT_Test_WP::$users[ (int) $id ] + array( 'ID' => (int) $id ) ) : false; }
function get_user_meta( $id, $k, $single = false ) { return ZRCPT_Test_WP::$user_meta[ (int) $id ][ $k ] ?? ''; }

/* the request */
function check_ajax_referer( $a, $q = false, $die = true ) { if ( ! ZRCPT_Test_WP::$nonce_ok ) { if ( $die ) { throw new ZRCPT_Test_Die( '-1' ); } return false; } return 1; }
function wp_verify_nonce( $n, $a = -1 ) { return ZRCPT_Test_WP::$nonce_ok ? 1 : false; }
function wp_create_nonce( $a ) { return 'nonce'; }
function wp_send_json_success( $d = null, $code = null ) { throw new ZRCPT_Test_Json( true, $d ); }
function wp_send_json_error( $d = null, $code = null ) { throw new ZRCPT_Test_Json( false, $d ); }
function wp_die( $m = '', $t = '', $a = array() ) { throw new ZRCPT_Test_Die( (string) ( is_wp_error( $m ) ? $m->get_error_message() : $m ) ); }
function wp_doing_ajax() { return ZRCPT_Test_WP::$ajax; }
function is_admin() { return ZRCPT_Test_WP::$admin; }
function get_query_var( $k ) { return $GLOBALS['zrcpt_test_vars'][ $k ] ?? ''; }
function is_singular( $t = '' ) { return false; }
function status_header( $c ) { $GLOBALS['zrcpt_test_status'] = $c; if ( 'cli' !== PHP_SAPI ) { http_response_code( $c ); } }
function nocache_headers() { if ( ! headers_sent() ) { header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' ); } }
function get_query_template( $t ) { return ''; }

/* words and addresses */
function __( $s, $d = '' ) { return $s; }
function _n( $a, $b, $n, $d = '' ) { return 1 === (int) $n ? $a : $b; }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function esc_attr__( $s, $d = '' ) { return esc_attr( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_js( $s ) { return addslashes( (string) $s ); }
function esc_url( $u ) { $u = (string) $u; return preg_match( '#^\s*(javascript|data|vbscript):#i', $u ) ? '' : str_replace( array( '"', "'", '<', '>' ), array( '%22', '%27', '%3C', '%3E' ), $u ); }
function esc_url_raw( $u ) { return esc_url( $u ); }
function map_deep( $v, $fn ) { return is_array( $v ) ? array_map( static function ( $x ) use ( $fn ) { return map_deep( $x, $fn ); }, $v ) : $fn( $v ); }
function sanitize_text_field( $s ) { return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_key( $s ) { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_email( $s ) { return trim( (string) $s ); }
function sanitize_file_name( $s ) { return (string) preg_replace( '/[^A-Za-z0-9._\-]/', '-', (string) $s ); }
function sanitize_title( $s ) { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function is_email( $e ) { return filter_var( (string) $e, FILTER_VALIDATE_EMAIL ); }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function absint( $n ) { return abs( (int) $n ); }
function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
function wp_json_encode( $d, $o = 0, $n = 512 ) { return json_encode( $d, $o, $n ); }
function wp_parse_url( $u, $c = -1 ) { return -1 === $c ? parse_url( (string) $u ) : parse_url( (string) $u, $c ); }
function wp_parse_args( $a, $d = array() ) { return array_merge( (array) $d, is_array( $a ) ? $a : array() ); }
function wp_basename( $p ) { return basename( (string) $p ); }
function add_query_arg( $a, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $a ); }
function plugin_basename( $f ) { return trim( (string) preg_replace( '|/+|', '/', str_replace( '\\', '/', (string) $f ) ), '/' ); }
function home_url( $p = '' ) { return 'https://app.example.com' . $p; }
function site_url( $p = '' ) { return 'https://app.example.com' . $p; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function get_bloginfo( $k = '' ) { return 'Example Co'; }
function plugin_dir_path( $f ) { return rtrim( dirname( $f ), '/' ) . '/'; }
function plugin_dir_url( $f ) { return 'https://app.example.com/wp-content/plugins/zorderz-apps/apps/' . basename( dirname( $f ) ) . '/'; }
function wp_salt( $s = 'auth' ) { return 'zorderz-test-salt-' . $s; }
function current_time( $t, $g = 0 ) { return 'timestamp' === $t ? time() : gmdate( 'Ymd' === $t || 'Y-m-d' === $t ? $t : 'Y-m-d H:i:s' ); }
function wp_date( $f, $t = null ) { return gmdate( $f, null === $t ? time() : $t ); }
function mysql2date( $f, $d ) { $t = strtotime( (string) $d ); return $t ? gmdate( $f, $t ) : ''; }

/* nothing here reaches the web (ZRCPT_Test_WP::web()) */
function wp_mail( $to, $subject, $body, $headers = array() ) { ZRCPT_Test_WP::$mail[] = compact( 'to', 'subject', 'body', 'headers' ); return true; }
function wp_safe_remote_get( $u, $a = array() ) { return ZRCPT_Test_WP::web( 'GET', $u, $a ); }
function wp_remote_get( $u, $a = array() ) { return ZRCPT_Test_WP::web( 'GET', $u, $a ); }
function wp_remote_post( $u, $a = array() ) { return ZRCPT_Test_WP::web( 'POST', $u, $a ); }
function wp_remote_request( $u, $a = array() ) { return ZRCPT_Test_WP::web( (string) ( $a['method'] ?? 'GET' ), $u, $a ); }
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? (int) $r[0] : 0; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) $r[1] : ''; }
function get_temp_dir() { return $GLOBALS['zrcpt_test_temp'] ?? ABSPATH; } // unless a script says otherwise, inside the web site: nothing is kept there
function wp_delete_file( $f ) { @unlink( $f ); }
function remove_accents( $s ) { return strtr( (string) $s, array( 'Ł' => 'L', 'ó' => 'o', 'ź' => 'z', 'é' => 'e' ) ); }

/** An uploads folder of this process's own, removed when it ends. */
function zrcpt_test_uploads(): string {
	$dir = sys_get_temp_dir() . '/zrcpt-test-' . getmypid();
	@mkdir( $dir . '/2026/03', 0700, true );
	ZRCPT_Test_WP::$uploads = $dir;
	register_shutdown_function( static function () use ( $dir ) {
		foreach ( glob( $dir . '/2026/03/*' ) as $f ) { @unlink( $f ); }
		@rmdir( $dir . '/2026/03' );
		@rmdir( $dir . '/2026' );
		@rmdir( $dir );
	} );
	return $dir;
}
