<?php
/**
 * An update's two uploads, the apps first: beside a theme that is too old none of the apps starts, and whoever asks for one
 * of them is told to come back (zorderz-apps/theme-match.php). Run: php tests/unit/test-apps-wait-for-theme.php
 *
 * @package Zorderz\Tests
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ZDZ_APPS_VERSION', '9.9.0' );
define( 'ZDZ_APPS_FILE', __FILE__ );

$GLOBALS['hooks'] = array();
$GLOBALS['said']  = array();
function add_filter( $hook, $do, $at = 10, $n = 1 ) { $GLOBALS['hooks'][ $hook ][] = $do; }
function add_action( $hook, $do, $at = 10, $n = 1 ) { add_filter( $hook, $do, $at, $n ); }
function register_deactivation_hook( $file, $do ) { add_filter( 'off', $do ); }
function register_activation_hook( $file, $do ) { add_filter( 'on', $do ); }
function wp_unschedule_hook( $hook ) { $GLOBALS['gone'][] = $hook; }
function flush_rewrite_rules() {}
function delete_option( $name ) { $GLOBALS['gone'][] = $name; }
function get_option( $name, $else = false ) { return array( 'rewrite_rules' => $GLOBALS['rules'] ?? '', 'template_root' => $GLOBALS['template_root'] ?? false )[ $name ] ?? $else; }
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function get_template_directory() { return $GLOBALS['theme']; }
function get_template() { return basename( $GLOBALS['theme'] ); }
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/zdz-content' );
function get_file_data( $file, $want ) { preg_match( '/^Version:\s*(\S+)/m', file_get_contents( $file ), $m ); return array( 'version' => $m[1] ?? '' ); }
function __( $s, $d = '' ) { return $s; }
function esc_html__( $s, $d = '' ) { return $s; }
function esc_html( $s ) { return $s; }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $s ) ); }
function nocache_headers() {}
function is_user_logged_in() { return $GLOBALS['in'] ?? true; }
function is_404() { return $GLOBALS['is_404'] ?? false; }
function wp_doing_ajax() { return $GLOBALS['ajax'] ?? false; }
function has_action( $hook ) { return in_array( $hook, $GLOBALS['answers'] ?? array(), true ); }
function wp_die( $s, $t = '', $a = array() ) { $GLOBALS['said'][] = array( $a['response'] ?? 200, $s ); }
function wp_send_json_error( $d, $status = 200 ) { $GLOBALS['said'][] = array( $status, $d['code'] ); }
function _get_cron_array() { return $GLOBALS['cron']; }
class WP_REST_Response {
	private $x;
	public function __construct( $data, $status = 200, $headers = array() ) { $this->x = array( $data, $status, $headers ); }
	public function get_data() { return $this->x[0]; }
	public function get_status() { return $this->x[1]; }
	public function headers() { return $this->x[2]; }
}
class Asked {
	private $r;
	public function __construct( $r ) { $this->r = $r; }
	public function get_route() { return $this->r; }
}

$bad  = 0;
$done = 0;
function is_same( $want, $got, $what ) {
	global $bad, $done;
	$done++;
	if ( $want !== $got ) {
		$bad++;
		echo "$what\n  expected " . json_encode( $want ) . "\n  got      " . json_encode( $got ) . "\n";
	}
}

/** A theme folder of this version; Zorderz' own, or another one. */
function theme( string $version, bool $ours = true ): string {
	$dir = sys_get_temp_dir() . '/zdz-theme-' . bin2hex( random_bytes( 6 ) );
	mkdir( $dir . '/inc', 0700, true );
	file_put_contents( $dir . '/style.css', "/*\nTheme Name: Any name\nVersion: $version\n*/" );
	if ( $ours ) {
		file_put_contents( $dir . '/inc/class-zdz-plugin-api.php', '<?php' );
	}
	register_shutdown_function( static function () use ( $dir ) {
		foreach ( array( '/inc/class-zdz-plugin-api.php', '/style.css' ) as $f ) {
			if ( is_file( $dir . $f ) ) {
				unlink( $dir . $f );
			}
		}
		rmdir( $dir . '/inc' );
		rmdir( $dir );
	} );
	return $dir;
}

require dirname( __DIR__, 2 ) . '/zorderz-apps/table-collation.php';
require dirname( __DIR__, 2 ) . '/zorderz-apps/theme-match.php';
$hooks = $GLOBALS['hooks'];

foreach ( array( ZDZ_APPS_OLDEST_THEME, '9.9.0', '10.0.0' ) as $t ) {
	$GLOBALS['theme'] = theme( $t );
	is_same( false, zdz_apps_wait_for_theme(), 'the apps start beside ' . $t );
}
// a host with a second folder for themes: WordPress knows of it only once the plugins have loaded
$there                    = theme( '9.9.0' );
$GLOBALS['theme']         = '/no/such/themes/' . basename( $there );
$GLOBALS['template_root'] = dirname( $there );
is_same( false, zdz_apps_wait_for_theme(), 'the folder that WordPress wrote down when the theme was switched on' );
$GLOBALS['template_root'] = false;
$GLOBALS['wp_theme_directories'] = array( dirname( $there ) );
is_same( false, zdz_apps_wait_for_theme(), 'a folder that the host names itself' );
$GLOBALS['wp_theme_directories'] = array();
is_same( $hooks, $GLOBALS['hooks'], 'and nothing is held back then' );

$GLOBALS['hooks'] = array();
$GLOBALS['theme'] = theme( '2.1.2' );
is_same( true, zdz_apps_wait_for_theme(), 'they wait beside a theme that is too old' );
$do = static function ( string $hook, ...$x ) { return ( $GLOBALS['hooks'][ $hook ][0] )( ...$x ); };

$GLOBALS['cron'] = array( 100 => array( 'zim_every_minute' => 1, 'wp_version_check' => 2, 'zoho_sync' => 3, 'zdz_step_sweep' => 4 ), 200 => array( 'zest_change_note' => 1 ), time() + 900 => array( 'wp_later' => 1 ) );
is_same( array( 100 => array( 'wp_version_check' => 2, 'zoho_sync' => 3 ) ), $do( 'pre_get_ready_cron_jobs' ), 'the apps\' work stays in the queue, WordPress\' own goes on' );

$GLOBALS['wp'] = (object) array( 'matched_query' => 'pagename=about&page=', 'public_query_vars' => array( 'pagename', 'page', 'zdz_manifest' ) );
$_GET          = array( 'zdz_x' => 1, 'utm_source' => 'mail' );
$do( 'template_redirect' );
is_same( array(), $GLOBALS['said'], 'a page that is there opens' );
foreach ( array( array( 'zagr_token=abc', array() ), array( 'zkv_shared=1', array() ), array( '', array( 'zest_desk_view' => 'abc' ) ) ) as $link ) {
	$GLOBALS['said']              = array();
	$GLOBALS['wp']->matched_query = $link[0];
	$_GET                         = $link[1];
	$do( 'template_redirect' );
	is_same( 503, $GLOBALS['said'][0][0] ?? 0, 'a customer\'s link is no page of WordPress, and no sign-in page either: ' . json_encode( $link ) );
}
$GLOBALS['said']              = array();
$GLOBALS['wp']->matched_query = '';
$_GET                         = array();
$GLOBALS['is_404'] = true;
$do( 'template_redirect' );
is_same( 503, $GLOBALS['said'][0][0] ?? 0, 'an app\'s page: come back' );

$none = new WP_REST_Response( array( 'code' => 'rest_no_route' ), 404 );
is_same( 503, $do( 'rest_post_dispatch', $none, null, new Asked( '/zorderz/v1/jobs' ) )->get_status(), 'an app\'s data: come back' );
is_same( $none, $do( 'rest_post_dispatch', $none, null, new Asked( '/other/v1/x' ) ), 'another plugin\'s address is not ours to speak for' );
$own = new WP_REST_Response( array( 'code' => 'not_found' ), 404 );
is_same( $own, $do( 'rest_post_dispatch', $own, null, new Asked( '/zorderz/v1/user' ) ), 'nor is an answer the theme gives itself' );

$GLOBALS['said'] = array();
$_REQUEST        = array( 'action' => 'zjob_list' );
$do( 'admin_init' );
is_same( array(), $GLOBALS['said'], 'a page of wp-admin opens' );
$GLOBALS['ajax'] = true;
$do( 'admin_init' );
is_same( array( array( 503, 'zdz_updating' ) ), $GLOBALS['said'], 'an app\'s button: come back' );
$GLOBALS['answers'] = array( 'wp_ajax_zdz_save_theme' );
foreach ( array( 'zdz_save_theme', 'heartbeat', array( 'x' ) ) as $action ) {
	$_REQUEST = array( 'action' => $action );
	$do( 'admin_init' );
}
is_same( 1, count( $GLOBALS['said'] ), 'what somebody answers goes on' );

$GLOBALS['gone'] = array();
$do( 'off' );
is_same( array( 'zim_every_minute', 'zest_change_note' ), $GLOBALS['gone'], 'turned off while they wait: their work goes, the theme\'s and other plugins\' stays' );
$GLOBALS['gone'] = array();
$do( 'on' );
is_same( array( 'zdz_apps_version' ), $GLOBALS['gone'], 'turned on while they wait: all of a first start is still to come' );

$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/zorderz-apps.php' );
is_same( true, false !== strpos( $src, 'if ( zdz_apps_wait_for_theme() ) {' ) && strpos( $src, 'zdz_apps_wait_for_theme()' ) < strpos( $src, 'ZDZ_Update_Once::begin(' ), 'asked before an app loads and before the update takes its lock' );

// ── beside another theme, or none: WordPress changes to its own when the active one's folder is missing ──
foreach ( array( theme( '9.9.0', false ), sys_get_temp_dir() . '/zdz-no-such-theme' ) as $dir ) {
	$GLOBALS['hooks'] = array();
	$GLOBALS['ajax']  = $GLOBALS['is_404'] = false;
	$GLOBALS['theme'] = $dir;
	$GLOBALS['rules'] = array( '^agreement/([^/]+)/?$' => 'index.php?zagr_token=$matches[1]', '^receipt/([^/]+)/?$' => 'index.php?zrcpt_receipt_path=$matches[1]', '^manifest$' => 'index.php?zdz_manifest=1', 'news/?$' => 'index.php?post_type=news' );
	is_same( true, zdz_apps_wait_for_theme(), 'the apps wait, whatever version that theme has' );
	is_same( array( 100 => array( 'wp_version_check' => 2, 'zoho_sync' => 3 ) ), $do( 'pre_get_ready_cron_jobs' ), 'a reminder that is due stays due' );
	is_same( array( '^agreement/([^/]+)/?$', '^receipt/([^/]+)/?$', 'about/?$' ), array_keys( $do( 'rewrite_rules_array', array( 'about/?$' => 'index.php?pagename=about' ) ) ), 'WordPress writes its list of addresses anew after a change of theme: the customers\' links stay on it' );
	$GLOBALS['said'] = array();
	$GLOBALS['wp']   = (object) array( 'matched_query' => '', 'public_query_vars' => array( 'pagename', 'post_type' ) );
	$GLOBALS['is_404'] = true;
	$do( 'template_redirect' );
	is_same( array(), $GLOBALS['said'], 'a page that is not there is that website\'s own matter' );
	$GLOBALS['wp']->matched_query = 'zagr_token=abc';
	$do( 'template_redirect' );
	is_same( array( 503, 'This page is not available at the moment. Please try again later. Nothing is lost.' ), $GLOBALS['said'][0] ?? null, 'a customer\'s link says that it is closed for now, and speaks of no update' );
}

echo $bad ? "$bad of $done checks failed\n" : "$done checks passed\n";
exit( $bad ? 1 : 0 );
