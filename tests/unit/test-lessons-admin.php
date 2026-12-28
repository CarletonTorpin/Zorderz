<?php
/**
 * Lessons pages, the settings page: who may open and save it, and what a save does, with the app's own entry file and the
 * platform's real role and Privacy View classes.
 *
 *   - only an administrator, never an account in Privacy View; nothing without a valid nonce;
 *   - a blank box takes a page away and the app with it; an address that may not be used changes nothing, and the person
 *     is named in the notice; a person who is not on the form is not written to;
 *   - a page on a site named in the same save is accepted;
 *   - the form lists the staff, never the shared device or an account in Privacy View, and has no password box.
 *
 * Standalone (its own PHP process: it needs working hooks, and helpers that end a request).
 * Run: php tests/unit/test-lessons-admin.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );

$GLOBALS['zles_hooks'] = array();
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['zles_hooks'][ $hook ][] = array( $cb, $args ); return true; }
function add_action( ...$a ) { return add_filter( ...$a ); }
function apply_filters( $hook, $value = null, ...$rest ) {
	foreach ( $GLOBALS['zles_hooks'][ $hook ] ?? array() as $h ) {
		$value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $rest ), 0, $h[1] ) );
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['zles_hooks'][ $hook ] ?? array() as $h ) {
		call_user_func_array( $h[0], array_slice( $args, 0, $h[1] ) );
	}
}
/** The accounts, by role or by a key saved for them, as the two questions of the app ask. */
function get_users( $args = array() ) {
	$out = array();
	foreach ( $GLOBALS['zdz_test_user_roles'] as $id => $roles ) {
		if ( ( empty( $args['role__in'] ) || array_intersect( $roles, $args['role__in'] ) ) && ( empty( $args['meta_key'] ) || isset( $GLOBALS['zdz_test_user_meta'][ $id ][ $args['meta_key'] ] ) ) ) {
			$out[] = (object) array( 'ID' => (string) $id, 'display_name' => $GLOBALS['zdz_test_user_names'][ $id ] );
		}
	}
	return $out;
}
require __DIR__ . '/../bootstrap-unit.php';

final class ZLES_Test_End extends Exception {}
function wp_die( $message = '', $title = '', $args = array() ) { throw new ZLES_Test_End( 'refused ' . ( $args['response'] ?? 500 ) ); }
function check_admin_referer( $action = -1, $arg = '_wpnonce' ) {
	if ( 'nonce-' . $action !== ( $_POST[ $arg ] ?? '' ) ) {
		throw new ZLES_Test_End( 'nonce' );
	}
	return 1;
}
function wp_safe_redirect( $url, $status = 302 ) { throw new ZLES_Test_End( 'to ' . $url ); }
function wp_get_referer() { return $GLOBALS['zles_referer'] ?? false; }
function wp_nonce_field( $action = -1 ) { echo '<input type="hidden" name="_wpnonce" value="nonce-' . esc_attr( $action ) . '">'; }
function submit_button( $text = '' ) { echo '<button type="submit">' . esc_html( $text ) . '</button>'; }
function menu_page_url( $slug, $echo = true ) { return in_array( $slug, $GLOBALS['zles_menus'] ?? array(), true ) ? 'https://app.example.com/wp-admin/admin.php?page=' . $slug : ''; }
function add_submenu_page( ...$a ) { $GLOBALS['zles_added'] = $a; }
function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }
function update_user_meta( $uid, $key, $v ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['zdz_test_transients'][ $k ] ); return true; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function wp_parse_url( $u, $c = -1 ) { return -1 === $c ? parse_url( (string) $u ) : parse_url( (string) $u, $c ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_textarea( $s ) { return esc_html( $s ); }
function esc_url( $s, $protocols = null ) { return esc_html( $s ); }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }
function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }

const ALEX  = 81; // a technician
const SAM   = 83; // sales, with a page
const RILEY = 84; // the shared device, with something saved
const CASEY = 85; // owner
const BLAKE = 86; // administrator
const PV    = 88; // an account in Privacy View, with an administrator's role
const ROBIN = 89; // no staff role
const PAGE  = 'https://app.example.com/training/';

$GLOBALS['zdz_test_user_roles'] = array( ALEX => array( 'zdz_tech' ), SAM => array( 'zdz_sales' ), RILEY => array( 'zdz_general' ), CASEY => array( 'zdz_owner' ), BLAKE => array( 'administrator' ), PV => array( 'administrator' ), ROBIN => array( 'subscriber' ) );
$GLOBALS['zdz_test_user_names'] = array( ALEX => 'Alex', SAM => 'Sam <b>', RILEY => 'Riley', CASEY => 'Casey', BLAKE => 'Blake', PV => 'Assistant', ROBIN => 'Robin' );
$GLOBALS['zdz_test_user_meta']  = array( SAM => array( 'zles_page_url' => PAGE . 'sam' ), RILEY => array( 'zles_page_url' => PAGE . 'device' ), PV => array( 'zdz_privacy_view' => '1' ) );
$GLOBALS['zdz_test_options']    = array();

$root = dirname( __DIR__, 2 );
foreach ( array( 'user-roles', 'hierarchy', 'privacy-view', 'plugin-api' ) as $c ) {
	require_once $root . '/zorderz/inc/class-zdz-' . $c . '.php';
}
require_once $root . '/zorderz/inc/interface-zdz-app.php';
require $root . '/zorderz-apps/apps/lessons/app.php';

$pass = 0; $fail = 0;
function ok( bool $c, string $m, $why = null ): void {
	global $pass, $fail;
	if ( $c ) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m" . ( null === $why ? '' : '   [' . substr( (string) json_encode( $why ), 0, 400 ) . ']' ) . "\n"; }
}
function page_of( int $uid ): string { return (string) get_user_meta( $uid, 'zles_page_url', true ); }
/** One save by one person: how many changed, or how it ended. */
function save( int $uid, array $urls, $hosts = null, string $nonce = 'nonce-zles_save_pages' ) {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$_POST = array( '_wpnonce' => $nonce, 'zles_url' => $urls ) + ( null === $hosts ? array() : array( 'zles_hosts' => $hosts ) );
	try {
		return ZLES_Admin::handle_save();
	} catch ( ZLES_Test_End $e ) {
		return $e->getMessage();
	} finally {
		$_POST = array();
	}
}
/** The settings page as one person gets it. */
function screen( int $uid ): string {
	$GLOBALS['zdz_test_current_user'] = $uid;
	ob_start();
	try {
		ZLES_Admin::render();
	} catch ( ZLES_Test_End $e ) {
		ob_end_clean();
		return $e->getMessage();
	}
	return (string) ob_get_clean();
}

echo "== who may save\n";
foreach ( array( ALEX, SAM, CASEY, RILEY, PV, ROBIN, 0 ) as $uid ) {
	ok( 'refused 403' === save( $uid, array( ALEX => PAGE ), 'videos.example.com' ) && 'refused 403' === screen( $uid ), "user $uid: refused, page and save" );
}
ok( 'nonce' === save( BLAKE, array( ALEX => PAGE ), null, 'nonce-old' ), 'no valid nonce: nothing' );
ok( '' === page_of( ALEX ) && array() === ZLES_Pages::more_hosts(), 'and nothing was written by any of them' );

echo "== what a save does\n";
$may = function ( $uid ) { return in_array( 'zdz-lessons', apply_filters( 'zdz_extra_allowed_apps', array(), $uid ), true ); };
ok( ! $may( ALEX ) && $may( SAM ), 'before: the one with a page has the app' );
$n = save( BLAKE, array( ALEX => ' ' . PAGE . 'alex ', SAM => '', CASEY => 'https://example.org/x', RILEY => PAGE . 'changed', PV => PAGE, ROBIN => PAGE, 999 => PAGE, 'x' => PAGE, BLAKE => array( PAGE ) ) );
ok( 2 === $n, 'one set, one taken away', $n );
ok( PAGE . 'alex' === page_of( ALEX ) && '' === page_of( SAM ), 'as typed, without the spaces round it' );
ok( $may( ALEX ) && ! $may( SAM ) && $may( (object) array( 'ID' => ALEX ) ), 'the app goes with the page (a user object is read by its id)' );
ok( array( 'yes' => 1, 'zdz-lessons' => 1 ) === array_count_values( apply_filters( 'zdz_extra_allowed_apps', array( 'yes', 'zdz-lessons' ), ALEX ) ), 'given once, beside what others gave' );
ok( PAGE . 'device' === page_of( RILEY ) && '' === page_of( PV ) && '' === page_of( ROBIN ) && ! isset( $GLOBALS['zdz_test_user_meta'][999] ) && ! isset( $GLOBALS['zdz_test_user_meta'][0] ), 'nobody who is not on the form is written to' );
$html = screen( BLAKE );
ok( false !== strpos( $html, 'Not saved for: Casey. A lessons page must start with https:// and be on app.example.com, www.app.example.com.' ), 'the refused one is named', $GLOBALS['zdz_test_transients'] ?? null );
ok( false === strpos( screen( BLAKE ), 'Not saved for' ), 'once' );
ok( 0 === save( BLAKE, array( ALEX => PAGE . 'alex' ) ), 'the same again: nothing changed' );
$n = save( BLAKE, array( CASEY => 'https://videos.example.org/1001' ), "videos.example.org\r\nhttps://Training.example.org/x, not_a_site" );
ok( 2 === $n && 'https://videos.example.org/1001' === page_of( CASEY ) && array( 'videos.example.org', 'training.example.org' ) === ZLES_Pages::more_hosts(), 'a page on a site named in the same save', array( $n, ZLES_Pages::more_hosts() ) );
ok( false !== strpos( screen( BLAKE ), 'one too many: not_a_site.' ), 'what is no site is said' );
ok( 1 === save( BLAKE, array(), '' ) && array() === ZLES_Pages::more_hosts(), 'an empty box: no other site' );
$html = screen( BLAKE );
ok( 1 === substr_count( $html, 'Not in use: this address may not be a lessons page.' ) && false !== strpos( $html, 'videos.example.org/1001' ), 'a page left on it is shown as not in use, not lost', $html );
ok( '' === ZLES_Pages::url_for( CASEY ), 'and opens nothing' );
$GLOBALS['zdz_test_user_meta'][ ROBIN ]['zles_page_url'] = PAGE . 'robin'; // someone who has a page and no staff role any more
ok( false !== strpos( screen( BLAKE ), '>Robin</label>' ) && 1 === save( BLAKE, array( ROBIN => '' ) ), 'someone who has a page is on the form whatever their role, so it can be taken away' );

echo "== the page\n";
foreach ( array( 'Alex', 'Blake', 'Casey', 'Sam &lt;b&gt;' ) as $name ) {
	ok( false !== strpos( $html, '>' . $name . '</label>' ), "lists $name" );
}
ok( strpos( $html, '>Alex<' ) < strpos( $html, '>Blake<' ) && strpos( $html, '>Casey<' ) < strpos( $html, '>Sam ' ), 'by name' );
ok( false === strpos( $html, 'Riley' ) && false === strpos( $html, 'Assistant' ) && false === strpos( $html, 'Robin' ), 'never the shared device, an account in Privacy View or someone outside the team' );
ok( false === stripos( $html, 'type="password' ) && false !== strpos( $html, 'name="_wpnonce" value="nonce-zles_save_pages"' ) && false !== strpos( $html, 'admin-post.php' ), 'no password box; its nonce; the one place it is sent to' );
$_GET = array( 'zles_saved' => '1' );
ok( false !== strpos( screen( BLAKE ), 'Saved. 1 change.' ), 'what the last save did' );
$_GET = array();

echo "== where it is\n";
ok( isset( $GLOBALS['zles_hooks']['admin_post_zles_save_pages'] ) && ! isset( $GLOBALS['zles_hooks']['admin_post_nopriv_zles_save_pages'] ), 'signed in only' );
do_action( 'admin_menu' );
ok( 'users.php' === $GLOBALS['zles_added'][0], 'under Users when Zorderz has no menu here', $GLOBALS['zles_added'] );
$GLOBALS['zles_menus'] = array( 'zdz-core-settings' );
do_action( 'admin_menu' );
ok( array( 'zdz-core-settings', 'manage_options', 'zles-pages' ) === array( $GLOBALS['zles_added'][0], $GLOBALS['zles_added'][3], $GLOBALS['zles_added'][4] ), 'under Zorderz, for administrators' );
$GLOBALS['zles_referer'] = 'https://app.example.com/wp-admin/admin.php?page=zles-pages&zles_saved=9';
$GLOBALS['zdz_test_current_user'] = BLAKE;
$_POST = array( '_wpnonce' => 'nonce-zles_save_pages', 'zles_url' => array( ALEX => '' ) );
$end = '';
try { do_action( 'admin_post_zles_save_pages' ); } catch ( ZLES_Test_End $e ) { $end = $e->getMessage(); }
ok( 'to https://app.example.com/wp-admin/admin.php?page=zles-pages&zles_saved=1' === $end, 'and back to the page it came from', $end );

echo "== the platform's own door\n";
do_action( 'after_setup_theme' );
$apps = apply_filters( 'zdz_register_apps', array() );
ok( array( 'zdz-lessons' ) === array_keys( $apps ) && $apps['zdz-lessons'] instanceof \Zorderz\Widget_App_Interface, 'one app, registered with the theme' );
save( BLAKE, array( ALEX => PAGE ) );
$door = function ( $uid ) { return ZDZ_Plugin_API::user_can_access_app( $uid, 'zdz-lessons' ); };
ok( $door( ALEX ) && $door( BLAKE ) && ! $door( SAM ) && ! $door( RILEY ) && ! $door( PV ) && ! $door( ROBIN ), 'the people with a page and the admin tier; nobody else' );
$GLOBALS['zdz_test_user_meta'][ ALEX ]['zdz_denied_apps'] = array( 'zdz-lessons' );
ok( ! $door( ALEX ), 'an administrator can still take the app away from one person' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
