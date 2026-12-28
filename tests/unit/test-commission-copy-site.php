<?php
/**
 * Commission's invoice copy on a whole site: the app's own file is loaded, its hooks fire, WP-Cron runs.
 *
 *   - installing and updating in place make the table and leave the copy off; an administrator's choice is kept;
 *   - a company data export leaves the copy behind, with all that is known about it;
 *   - while it is off a request reads nothing about it and nothing is scheduled;
 *   - switched on, the walk is one background event after another, never two, slower after five failures;
 *   - a count from the copy queues one check of itself, at most one every six hours, never while the ledger is due;
 *   - switching it off, or the app off, leaves no event behind;
 *   - the settings screen is an administrator's only, needs its nonce, and shows words, dates and how many.
 *
 * Standalone (its own PHP process): it stands in for WordPress's hooks, cron and screens. Run:
 * php tests/unit/test-commission-copy-site.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );

$GLOBALS['hooks'] = array();
$GLOBALS['cron']  = array();
$GLOBALS['made']  = array();
function did_action( $hook ) { return 0; }
function add_action( $hook, $cb, $prio = 10, $n = 1 ) {
	if ( empty( $GLOBALS['not_this_app'] ) ) {
		$GLOBALS['hooks'][ $hook ][ $prio ][] = array( $cb, $n );
	}
	return true;
}
function add_filter( $hook, $cb, $prio = 10, $n = 1 ) { return add_action( $hook, $cb, $prio, $n ); }
function remove_filter( ...$a ) { return true; }
function fire( bool $filter, string $hook, array $args ) {
	$hs = $GLOBALS['hooks'][ $hook ] ?? array();
	ksort( $hs );
	foreach ( $hs as $cbs ) {
		foreach ( $cbs as $c ) {
			$r = call_user_func_array( $c[0], array_slice( $args, 0, $c[1] ) );
			if ( $filter ) {
				$args[0] = $r;
			}
		}
	}
	return $filter ? $args[0] : null;
}
function do_action( $hook, ...$args ) { fire( false, $hook, $args ); }
function apply_filters( $hook, $value = null, ...$args ) { return fire( true, $hook, array_merge( array( $value ), $args ) ); }

function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; $GLOBALS['autoload'][ $k ] = $autoload; return true; }
function add_option( $k, $v = '', $d = '', $autoload = null ) { if ( array_key_exists( $k, $GLOBALS['zdz_test_options'] ) ) { return false; } return update_option( $k, $v, $autoload ); }
function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
function get_option( $k, $d = false ) { $GLOBALS['asked'][] = $k; return $GLOBALS['zdz_test_options'][ $k ] ?? $d; }
function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }

function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['cron'][] = array( 'at' => $at, 'hook' => $hook, 'args' => $args ); return true; }
function wp_next_scheduled( $hook, $args = array() ) {
	$at = array_column( array_filter( $GLOBALS['cron'], static function ( $e ) use ( $hook, $args ) { return $hook === $e['hook'] && $args === $e['args']; } ), 'at' );
	return $at ? min( $at ) : false;
}
function wp_clear_scheduled_hook( $hook, $args = array() ) { $GLOBALS['cron'] = array_values( array_filter( $GLOBALS['cron'], static function ( $e ) use ( $hook, $args ) { return $hook !== $e['hook'] || $args !== $e['args']; } ) ); }
function delete_transient( $k ) { return true; }
function wp_unschedule_hook( $hook ) { $GLOBALS['cron'] = array_values( array_filter( $GLOBALS['cron'], static function ( $e ) use ( $hook ) { return $hook !== $e['hook']; } ) ); }
function _get_cron_array() {
	$out = array();
	foreach ( $GLOBALS['cron'] as $e ) {
		$out[ $e['at'] ][ $e['hook'] ][ md5( serialize( $e['args'] ) ) ] = array( 'schedule' => false, 'args' => $e['args'] );
	}
	return $out;
}
function wp_doing_cron() { return ! empty( $GLOBALS['doing_cron'] ); }
function waiting( string $hook ): array { return array_values( array_filter( $GLOBALS['cron'], static function ( $e ) use ( $hook ) { return $hook === $e['hook']; } ) ); }
/** Run the one waiting event of this hook, as WP-Cron does: taken off the list, then fired. */
function run_event( string $hook ): void {
	$e = waiting( $hook )[0];
	$GLOBALS['cron']       = array_values( array_filter( $GLOBALS['cron'], static function ( $x ) use ( $e ) { return $x !== $e; } ) );
	$GLOBALS['doing_cron'] = true;
	ZCC_Copy_Check::$request_start = microtime( true );
	do_action( $hook, ...$e['args'] );
	$GLOBALS['doing_cron'] = false;
}

function dbDelta( $sql ) {
	preg_match( '/CREATE TABLE (\S+)/', $sql, $m );
	$GLOBALS['made'][] = $m[1];
	if ( 'wp_zcc_invoice_copy' === $m[1] && ! $GLOBALS['wpdb']->get_var( "SHOW TABLES LIKE 'wp_zcc_invoice_copy'" ) ) {
		$GLOBALS['wpdb']->make_copy_table();
	}
}
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return esc_html( $s ); }
function esc_js( $s ) { return addslashes( (string) $s ); }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }
function esc_html_e( $s, $d = null ) { echo esc_html( $s ); }
function checked( $a, $b = true ) { if ( (string) $a === (string) $b ) { echo ' checked="checked"'; } }
function submit_button( $t = 'Save' ) { echo '<button>' . esc_html( $t ) . '</button>'; }
function wp_nonce_field( $a = -1 ) { echo '<input type="hidden" name="_wpnonce" value="nonce-' . esc_attr( $a ) . '">'; }
function check_admin_referer( $a = -1 ) { return ( $_POST['_wpnonce'] ?? '' ) === 'nonce-' . $a ? 1 : false; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function wp_die( $m = '' ) { throw new RuntimeException( 'died: ' . $m ); }
function wp_safe_redirect( $u ) { throw new RuntimeException( 'went to: ' . $u ); }
function human_time_diff( $from, $to = 0 ) { return (string) round( ( $to - $from ) / 3600 ) . ' hours'; }
function wp_date( $f, $t = null ) { return gmdate( $f, null === $t ? time() : $t ); }
function taxonomy_exists( $t ) { return false; }
function wp_parse_url( $u, $part = -1 ) { return parse_url( $u, $part ); }
function sanitize_title( $s ) { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }

/** The kernel's settings of a connected site (made-up values). */
final class ZDZ_Core_Settings {
	public static function secret_fields(): array { return array(); }
	public static function get_fb_client_id() { return 'example'; }
	public static function get_fb_client_secret() { return 'example'; }
	public static function get_fb_access_token() { return 'example'; }
	public static function get_fb_refresh_token() { return 'example'; }
	public static function get_fb_account_id() { return 'example'; }
}

// WordPress's own folder, holding the one file the migrations ask for (dbDelta() is above). The bootstrap names another
// folder; the first one named stands.
$wp = sys_get_temp_dir() . '/zcc-site-' . getmypid() . '/';
mkdir( $wp . 'wp-admin/includes', 0700, true );
file_put_contents( $wp . 'wp-admin/includes/upgrade.php', "<?php\n" );
register_shutdown_function( static function () use ( $wp ) {
	unlink( $wp . 'wp-admin/includes/upgrade.php' );
	rmdir( $wp . 'wp-admin/includes' );
	rmdir( $wp . 'wp-admin' );
	rmdir( $wp );
} );
define( 'ABSPATH', $wp );
set_error_handler( static function ( $no, $message ) { return false !== strpos( $message, 'ABSPATH' ); } );
require __DIR__ . '/../bootstrap-unit.php';
restore_error_handler();
// The app's own entry file defines its item helpers, so it is loaded first; the doubles then find everything there.
$GLOBALS['zdz_test_options'] = array();
require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/app.php';
$GLOBALS['not_this_app'] = true;   // the kernel's own hooks are not what this file is about
require __DIR__ . '/support/commission-copy-doubles.php';
$GLOBALS['not_this_app'] = false;

$pass = 0;
$fail = 0;
function ok( $yes, string $what ): void {
	global $pass, $fail;
	if ( $yes ) {
		$pass++;
	} else {
		$fail++;
		echo "FAILED: $what\n";
	}
}

/** The business's catalog, in the Item Engine's own table. */
function catalog( ZCC_Test_Copy_DB $db ): void {
	$db->sql( 'CREATE TABLE wp_zdz_items (id TEXT, type TEXT, subtype TEXT, display_name TEXT, aliases TEXT, negative_aliases TEXT, attributes TEXT,
		sellable TEXT, consumes TEXT, pricing_scheme_id TEXT, rules TEXT, external_refs TEXT, unit_noun_singular TEXT, unit_noun_plural TEXT,
		parent_item_id TEXT, match_priority INTEGER, countable INTEGER, active INTEGER, sort_order INTEGER)' );
	foreach ( $GLOBALS['zcc_test_catalog'] as $it ) {
		$db->sql( "INSERT INTO wp_zdz_items VALUES ('{$it['id']}', 'product', '{$it['subtype']}', '{$it['display_name']}', '[]', '[]', '{}', 'standalone', '{}', '', '[]', '{}', '', '', '', 50, 1, 1, 0)" );
	}
	ZDZ_Item_Engine::flush();
}
/** A connected site; nothing of Commission's own yet. */
function site( array $options = array() ): ZCC_Test_Billing {
	$b               = ZCC_Test_World::set_up();
	$GLOBALS['wpdb'] = new ZCC_Test_Copy_DB();
	$GLOBALS['zdz_test_options'] = $options + $GLOBALS['zdz_test_options'];
	catalog( $GLOBALS['wpdb'] );
	$GLOBALS['cron'] = array();
	$GLOBALS['made'] = array();
	ZCC_Invoice_Copy::$staging     = false;
	ZCC_Invoice_Copy::$ledger_here = true;
	ZCC_Invoice_Copy::$now         = ZCC_Test_Copy::T0;
	ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 );
	return $b;
}
/** One request: the app's plugins_loaded step (its tables), then init. Returns the options it asked for that are the copy's. */
function request(): array {
	foreach ( $GLOBALS['hooks']['plugins_loaded'][6] as $c ) {
		call_user_func( $c[0] );
	}
	$GLOBALS['asked'] = array();
	do_action( 'init' );
	return array_values( array_filter( $GLOBALS['asked'], static function ( $k ) { return false !== strpos( $k, 'zcc_invoice_copy' ) || 'zana_ledger_state' === $k; } ) );
}

/* ── installing, and updating in place ── */

site();
zcc_activate();
ok( array( 'wp_zcc_commission_ledger', 'wp_zcc_audit_log', 'wp_zcc_rep_overrides', 'wp_zcc_cost_log', 'wp_zcc_invoice_copy' ) === $GLOBALS['made'], 'a new site gets every table' );
ok( 'off' === $GLOBALS['zdz_test_options']['zcc_invoice_copy'], 'and the copy is off' );
ok( ZCC_DB_VERSION === $GLOBALS['zdz_test_options']['zcc_db_version'] && ZCC_Invoice_Copy::ready(), 'at today\'s schema' );
$GLOBALS['made'] = array();
request();
ok( array() === $GLOBALS['made'], 'the next request makes nothing' );

site( array( 'zcc_db_version' => '1.0.0' ) );
request();
ok( in_array( 'wp_zcc_invoice_copy', $GLOBALS['made'], true ) && ZCC_Invoice_Copy::ready() && ZCC_Invoice_Copy::off(), 'an update in place adds the table, off' );
site( array( 'zcc_db_version' => '1.0.0', 'zcc_invoice_copy' => 'on' ) );
request();
ok( 'on' === $GLOBALS['zdz_test_options']['zcc_invoice_copy'], 'an administrator\'s choice is kept' );
foreach ( array( '1.0.0', '1.1.0' ) as $v ) {
	site( array( 'zcc_db_version' => $v ) );
	request();
	ok( ZCC_Stated_Count::WORK_AGAIN_BEFORE === ZCC_Reading::words( 'work_again' ), "an update from $v keeps counting the work done again that was counted" );
}
site( array( 'zcc_db_version' => '1.1.0', 'zcc_work_again' => array( 'rekey' ) ) );
request();
ok( array( 'rekey' ) === ZCC_Reading::words( 'work_again' ), 'and what the business wrote stands' );
site();
zcc_activate();
request();
ok( array() === ZCC_Reading::words( 'work_again' ), 'a new site starts without any' );

/* ── the company data export ── */

ok( ! ZDZ_Data_Portability::is_importable_table( 'zcc_invoice_copy' ) && ZDZ_Data_Portability::is_importable_table( 'zcc_commission_ledger' ), 'the export leaves the copy behind, and nothing else of Commission\'s' );
foreach ( array( 'db', 'walk', 'dirty', 'hb', 'hook', 'autopaid', 'lock', 'answers', 'shadow', 'rechecks' ) as $k ) {
	ok( ZDZ_Data_Portability::is_non_portable_option( 'zcc_invoice_copy_' . $k ), 'so what is known about it (' . $k . ') stays too' );
}
ok( ! ZDZ_Data_Portability::is_non_portable_option( 'zcc_invoice_copy' ), 'the switch travels' );

/* ── off ── */

$b = site();
zcc_activate();
$GLOBALS['wpdb']->log = array();
ok( array( 'zcc_invoice_copy' ) === array_values( array_unique( request() ) ), 'off: a request reads the switch and nothing else about it' );
do_action( 'zana_ledger_sync' );
do_action( 'zana_ledger_fb_items', 'invoices', array( ZCC_Test_Billing::invoice( 1, '2026-01-05' ) ) );
ok( array() === $GLOBALS['wpdb']->log && array() === $GLOBALS['cron'], 'no query, no event' );

/* ── the walk, one event after another ── */

ZCC_Test_World::january( $b );
ok( ZCC_Invoice_Copy::set_switch( 'shadow' )['ok'] && 1 === count( waiting( 'zcc_invoice_copy_walk' ) ), 'switched on: one walk event waits' );
ok( abs( waiting( 'zcc_invoice_copy_walk' )[0]['at'] - time() - 120 ) <= 2, 'in two minutes' );
request();
request();
ok( 1 === count( waiting( 'zcc_invoice_copy_walk' ) ), 'more requests do not add another' );
do_action( 'zcc_invoice_copy_walk' );
ok( array() === $b->asked, 'fired outside WP-Cron it reads nothing' );
ZCC_Invoice_Copy::$max_requests = 1;
$steps = 0;
while ( waiting( 'zcc_invoice_copy_walk' ) && $steps < 200 ) {
	ok( 1 === count( $GLOBALS['cron'] ), 'never two waiting' );
	run_event( 'zcc_invoice_copy_walk' );
	$steps++;
}
ok( count( $b->asked ) === $steps && 14 === count( $GLOBALS['wpdb']->ids() ), 'every step reads one window, and all of them everything' );
ok( '' === ZCC_Invoice_Copy::why_code() && array() === $GLOBALS['cron'], 'the walk ends, and the copy is trusted' );
ZCC_Invoice_Copy::$max_requests = null;

do_action( 'zana_ledger_fb_items', 'invoices', array( ZCC_Test_Billing::invoice( 60, '2026-02-09', array( 'date_paid' => '2026-02-09' ) ) ) );
ok( 15 === count( $GLOBALS['wpdb']->ids() ), 'the ledger\'s next page is kept' );

ZCC_Invoice_Copy::$now += 10;
ZCC_Invoice_Copy::mark_dirty( 'write' );
ok( 1 === count( waiting( 'zcc_invoice_copy_walk' ) ), 'something that was not kept starts another walk' );
$b->fail = 'down';
ZCC_Invoice_Copy::$now += 120;
for ( $i = 1; $i <= 5; $i++ ) {
	run_event( 'zcc_invoice_copy_walk' );
	ok( abs( waiting( 'zcc_invoice_copy_walk' )[0]['at'] - time() - ( $i < 5 ? 120 : 3600 ) ) <= 2, 'step ' . $i . ' failed: the next one ' . ( $i < 5 ? 'soon' : 'in an hour' ) );
}
$b->fail = '';
$b->put( ZCC_Test_Billing::invoice( 60, '2026-02-09', array( 'date_paid' => '2026-02-09' ) ) );
run_event( 'zcc_invoice_copy_walk' );
ok( '' === ZCC_Invoice_Copy::why_code() && ! waiting( 'zcc_invoice_copy_walk' ), 'and it recovers' );

/* ── a count from the copy, and its check ── */

$january = array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31', 'date_basis' => 'issued', 'kinds' => 'widget-a' );
$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
ZCC_Invoice_Copy::set_switch( 'on' );
ok( 'copy' === ZCC_ZANA_Bridge::unit_counts_for_zana( $january )['source'], 'a count comes from the copy' );
$e = waiting( 'zcc_invoice_copy_recheck' );
ok( 1 === count( $e ) && abs( $e[0]['at'] - time() - 60 ) <= 2, 'and queues one check of itself, a minute later' );
ok( array( 'commission.units', array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31', 'date_basis' => 'issued', 'also_paid' => false, 'kinds' => 'widget-a', 'requesting_user_id' => ZCC_Test_World::ADMIN ) ) === $e[0]['args'], 'which knows the dates, the basis, the items and who asked, and no figure' );
ZCC_ZANA_Bridge::unit_counts_for_zana( $january );
ok( 1 === count( waiting( 'zcc_invoice_copy_recheck' ) ), 'another count does not queue a second' );
wp_schedule_single_event( time() - 5, 'zana_ledger_sync' );
run_event( 'zcc_invoice_copy_recheck' );
ok( array( 'ledger_due' => 1 ) === $GLOBALS['zdz_test_options'][ ZCC_Copy_Check::RECHECK_OPTION ]['skipped'], 'the ledger\'s own pass goes first' );
wp_clear_scheduled_hook( 'zana_ledger_sync' );
ZCC_ZANA_Bridge::unit_counts_for_zana( $january );
run_event( 'zcc_invoice_copy_recheck' );
ok( array( 'runs' => 1, 'same' => 1 ) === $GLOBALS['zdz_test_options'][ ZCC_Copy_Check::RECHECK_OPTION ]['totals'], 'then it is counted live, and it is the same' );
ZCC_ZANA_Bridge::unit_counts_for_zana( $january );
ok( ! waiting( 'zcc_invoice_copy_recheck' ), 'no other within six hours' );
ZCC_Invoice_Copy::$now += 21600;
ZCC_Test_Copy::ledger( ZCC_Invoice_Copy::$now );
ZCC_ZANA_Bridge::unit_counts_for_zana( $january );
ok( 1 === count( waiting( 'zcc_invoice_copy_recheck' ) ), 'one after them' );

/* ── the settings screen ── */

function screen( int $uid ): string {
	$GLOBALS['zdz_test_current_user'] = $uid;
	ob_start();
	ZCC_Copy_Admin::render();
	return (string) ob_get_clean();
}
$h = screen( ZCC_Test_World::ADMIN );
ok( 3 === substr_count( $h, 'type="radio"' ) && 1 === preg_match( '/value="on"\s+checked/', $h ), 'three choices, and the one in force' );
ok( false !== strpos( $h, 'Counts come from the copy.' ) && false !== strpos( $h, '<td>15</td>' ), 'what counts read now, and how many invoices are held' );
ok( false !== strpos( $h, 'The same' ) && false !== strpos( $h, 'Jan 1, 2026 to Jan 31, 2026' ), 'the last checks' );
foreach ( array( 'Example', 'Customer', 'Widget', '1001', '500.00', "\u{2013}", "\u{2014}", 'FreshBooks' ) as $x ) {
	ok( false === strpos( $h, $x ), 'the screen never shows ' . $x );
}
foreach ( array( 'table', 'tr', 'td', 'th', 'p', 'form' ) as $t ) {
	ok( preg_match_all( '/<' . $t . '[ >]/', $h ) === substr_count( $h, '</' . $t . '>' ), 'balanced <' . $t . '>' );
}
ok( '' === screen( ZCC_Test_World::STAFF ) && '' === screen( ZCC_Test_World::SHARED ), 'nobody but an administrator sees it' );
$GLOBALS['zdz_test_user_meta'][ ZCC_Test_World::ADMIN ]['zdz_privacy_view'] = '1';
ok( '' === screen( ZCC_Test_World::ADMIN ), 'and never in Privacy View' );
unset( $GLOBALS['zdz_test_user_meta'][ ZCC_Test_World::ADMIN ]['zdz_privacy_view'] );

function press( string $action, array $post, int $uid ): string {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$_POST = $post;
	try {
		do_action( 'admin_post_' . $action );
	} catch ( RuntimeException $e ) {
		return rawurldecode( $e->getMessage() );
	} finally {
		$_POST = array();
	}
	return '';
}
do_action( 'init' );   // ZCC_Admin wires its buttons here
$good = array( '_wpnonce' => 'nonce-zcc_copy_switch', 'copy' => 'off' );
ok( 'died: Forbidden' === press( 'zcc_copy_switch', $good, ZCC_Test_World::STAFF ), 'a salesperson cannot switch it' );
ok( 'died: Forbidden' === press( 'zcc_copy_switch', array( 'copy' => 'off' ), ZCC_Test_World::ADMIN ), 'nor a page elsewhere' );
ok( ! ZCC_Invoice_Copy::off(), 'and nothing changed' );
ok( 'died: Forbidden' === press( 'zcc_copy_forget', array(), ZCC_Test_World::ADMIN ), 'deleting needs its own nonce' );
ok( false !== strpos( press( 'zcc_copy_forget', array( '_wpnonce' => 'nonce-zcc_copy_forget' ), ZCC_Test_World::ADMIN ), 'Switch the invoice copy off first.' ), 'and the copy off' );
ZCC_Invoice_Copy::mark_dirty( 'write' );
ok( 2 === count( $GLOBALS['cron'] ), 'a walk and a check are waiting' );
ok( false !== strpos( press( 'zcc_copy_switch', $good, ZCC_Test_World::ADMIN ), 'tab=copy&zcc_msg=Saved.' ), 'an administrator switches it off' );
ok( ZCC_Invoice_Copy::off() && array() === $GLOBALS['cron'], 'and no event is left' );
$h = screen( ZCC_Test_World::ADMIN );
ok( false !== strpos( $h, '15 invoices from before are still stored.' ) && false !== strpos( $h, 'zcc_copy_forget' ), 'what is still stored can be deleted' );
ok( false !== strpos( press( 'zcc_copy_forget', array( '_wpnonce' => 'nonce-zcc_copy_forget' ), ZCC_Test_World::ADMIN ), 'were deleted' ) && array() === $GLOBALS['wpdb']->ids(), 'and is' );
ok( false === strpos( screen( ZCC_Test_World::ADMIN ), 'zcc_copy_forget' ), 'then the button is gone' );

/* ── the app switched off ── */

ZCC_Invoice_Copy::set_switch( 'on' );
while ( waiting( 'zcc_invoice_copy_walk' ) ) {
	run_event( 'zcc_invoice_copy_walk' );
}
ZCC_Invoice_Copy::$now += 10;
ZCC_Test_Copy::ledger( ZCC_Invoice_Copy::$now );
$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
ZCC_ZANA_Bridge::unit_counts_for_zana( $january );
ok( 1 === count( $GLOBALS['cron'] ), 'a check is waiting' );
zcc_deactivate();
ok( array() === $GLOBALS['cron'] && 'dirty' === ZCC_Invoice_Copy::why_code(), 'the app off: no event left, and the copy is not trusted when it comes back' );

/* ── through the kernel's own reader: an answer without a list is a failed read, never an empty page ── */

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-freshbooks.php';
function wp_remote_request( $url, $args ) {
	parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
	$GLOBALS['sent'][] = $q;
	if ( ! empty( $GLOBALS['no_list'] ) ) {
		return array( 'code' => 200, 'body' => '{"response":{"result":{"page":1,"pages":0,"total":0}}}' );
	}
	return array( 'code' => 200, 'body' => json_encode( $GLOBALS['billing']->get_invoices( array(
		'search[date_min]' => $q['search']['date_min'], 'search[date_max]' => $q['search']['date_max'], 'page' => $q['page'],
	) ) ) );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

$GLOBALS['billing'] = site();
ZCC_Test_World::january( $GLOBALS['billing'] );
ZCC_FreshBooks::$client = null;
zcc_activate();
ZCC_Invoice_Copy::set_switch( 'on' );
$GLOBALS['no_list'] = true;
run_event( 'zcc_invoice_copy_walk' );
$w = ZCC_Invoice_Copy::walk();
ok( 1 === count( $GLOBALS['sent'] ) && 'no_answer' === $w['last_error'] && 'loading' === ZCC_Invoice_Copy::why_code() && ZCC_Invoice_Copy::EARLIEST === $w['from'], 'the walk stays where it was' );
$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
$a = ZCC_ZANA_Bridge::unit_counts_for_zana( $january );
ok( ! $a['success'] && true === $a['fetch_failed'] && '' !== $a['error'], 'and a count says it could not be read' );
$GLOBALS['no_list'] = false;
$GLOBALS['sent']    = array();
run_event( 'zcc_invoice_copy_walk' );
ok( '' === ZCC_Invoice_Copy::why_code() && 13 === count( $GLOBALS['wpdb']->ids() ), 'then it reads on to the end' );
ok( array( '100' ) === array_values( array_unique( array_column( $GLOBALS['sent'], 'per_page' ) ) ) && array( 'lines' ) === $GLOBALS['sent'][0]['include'], 'a full page a request, lines and all' );
ok( array( null, '2', '1' ) === array_values( array_unique( array_map( static function ( $q ) { return $q['search']['vis_state'] ?? null; }, $GLOBALS['sent'] ) ) ), 'the main list, then archived, then deleted ones' );
$GLOBALS['sent'] = array();
$a = ZCC_ZANA_Bridge::unit_counts_for_zana( $january );
$l = ZCC_FreshBooks::with_source( 'live', static function () { return ZCC_Installer_Pay::count_units( '', '2026-01-01', '2026-01-31', null, array( 'date_basis' => 'issued', 'item_ids' => array( 'widget-a' ) ) ); } );
ok( 'copy' === $a['source'] && $a['units_total'] > 0 && $a['counts'] === $l['counts'], 'a count from the copy is the count the billing system gives' );

/* ── wp-config.php has the last word ── */

define( 'ZCC_INVOICE_COPY', false );
ok( ZCC_Invoice_Copy::off(), 'ZCC_INVOICE_COPY = false keeps it off' );
$r = ZCC_Invoice_Copy::set_switch( 'on' );
ok( ! $r['ok'] && false !== strpos( $r['error'], 'ZCC_INVOICE_COPY' ), 'and the screen says so' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
