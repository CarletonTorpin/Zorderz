<?php
/**
 * Surveys: the app's own file, loaded as WordPress loads it. Which hooks it takes, what an in-place update does to its
 * tables, and which of its options stay on the site they belong to.
 *
 *   - Run batch has its request, and the daily sweep drops a batch nobody went on with;
 *   - an update adds the batches table's column for customers who could not be looked up, and forgets once every
 *     remembered "no e-mail" (it was written down before anybody was asked); a second start changes nothing;
 *   - a batch that is under way is never exported; the settings are.
 *
 * Standalone (its own PHP process): it records the hooks and stands in for the schema functions. Run:
 * php tests/unit/test-surveys-app-wiring.php
 */

$zsv220_wp = sys_get_temp_dir() . '/zsv220-wp-' . getmypid();
mkdir( $zsv220_wp . '/wp-admin/includes', 0700, true );
file_put_contents( $zsv220_wp . '/wp-admin/includes/upgrade.php', '<?php function dbDelta( $sql ) { $GLOBALS["zsv220_schema"][] = $sql; }' );
register_shutdown_function( static function () use ( $zsv220_wp ) {
	@unlink( $zsv220_wp . '/wp-admin/includes/upgrade.php' );
	foreach ( array( '/wp-admin/includes', '/wp-admin', '' ) as $d ) {
		@rmdir( $zsv220_wp . $d );
	}
} );
define( 'ABSPATH', $zsv220_wp . '/' );

$GLOBALS['zsv220_hooks'] = array();
function add_action( $hook, $cb, $prio = 10, $n = 1 ) { $GLOBALS['zsv220_hooks'][ $hook ][ $prio ][] = $cb; return true; }
function add_filter( $hook, $cb, $prio = 10, $n = 1 ) { return add_action( $hook, $cb, $prio, $n ); }
function hooked( string $hook ): array { $h = $GLOBALS['zsv220_hooks'][ $hook ] ?? array(); ksort( $h ); return $h ? array_merge( ...array_values( $h ) ) : array(); }
function apply_filters( $hook, $v = null, ...$r ) { foreach ( hooked( $hook ) as $cb ) { $v = $cb( $v, ...$r ); } return $v; }
function do_action( $hook, ...$r ) { foreach ( hooked( $hook ) as $cb ) { $cb( ...$r ); } }
function wp_next_scheduled( $hook ) { return $GLOBALS['zsv220_events'][ $hook ] ?? false; }
function wp_schedule_event( $ts, $every, $hook ) { $GLOBALS['zsv220_events'][ $hook ] = $ts; return true; }
function is_admin() { return true; }
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

error_reporting( E_ALL & ~E_DEPRECATED & ~E_WARNING );   // the bootstrap sets ABSPATH too
require __DIR__ . '/../bootstrap-unit.php';
error_reporting( E_ALL & ~E_DEPRECATED );
require __DIR__ . '/surveys-test-doubles.php';

$pass = 0; $fail = 0;
function ok( bool $c, string $m, $seen = null ): void {
	global $pass, $fail;
	if ( $c ) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m" . ( null === $seen ? '' : '  [' . substr( (string) json_encode( $seen ), 0, 400 ) . ']' ) . "\n"; }
}

/** The survey tables, with the schema questions an install asks. */
class ZSV220_Schema_DB extends ZSV220_DB {
	public function get_charset_collate() { return ''; }
	public function get_var( $p ) {
		$q = is_array( $p ) ? $p['q'] : (string) $p;
		return false !== strpos( $q, 'SHOW TABLES LIKE' ) ? $p['a'][0] : parent::get_var( $p );
	}
	public function get_results( $p, $out = null ) {
		$q = is_array( $p ) ? $p['q'] : (string) $p;
		return 0 === strpos( $q, 'SHOW COLUMNS FROM' ) ? array() : parent::get_results( $p, $out );
	}
}
$GLOBALS['zdz_test_options'] = array( 'zsv_db_version' => '2.12.0', 'zsv_batch_size' => 12 );
$GLOBALS['wpdb']             = $db = new ZSV220_Schema_DB();
$db->memory                  = array( 1001 => 'no_email', 1002 => 'created', 1003 => 'no_email', 1004 => 'excluded_company' );

require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/surveys/app.php';
foreach ( array( 'ZSV_Billing', 'ZSV_Copies', 'ZSV_Sources', 'ZSV_Batch', 'ZSV_Send_Once', 'ZSV_Survey_Manager' ) as $c ) {
	ok( class_exists( $c ), "$c is there with the app" );
}
do_action( 'plugins_loaded' );

ok( array( array( 'ZSV_Dashboard', 'ajax_run_batch' ) ) === hooked( 'wp_ajax_zsv_run_batch' ), 'Run batch has its request' );
ok( array() === hooked( 'wp_ajax_nopriv_zsv_run_batch' ), 'and none for somebody who is not signed in' );
ok( array( array( 'ZSV_Auto_Closer', 'run' ), array( 'ZSV_Batch', 'tidy' ) ) === hooked( ZSV_Auto_Closer::CRON_HOOK ), 'a batch nobody went on with is dropped with the daily sweep, after it' );

$sql = implode( "\n", $GLOBALS['zsv220_schema'] ?? array() );
ok( 5 === count( $GLOBALS['zsv220_schema'] ?? array() ) && 1 === preg_match( '/CREATE TABLE wp_zdz_survey_batches \([^;]*\blookup_failed int\(11\) DEFAULT 0 NOT NULL,/', $sql ), 'an update in place gives the batches table its new column' );
ok( array( 1002 => 'created', 1004 => 'excluded_company' ) === $db->memory, 'every remembered "no e-mail" is forgotten, nothing else is', $db->memory );
ok( ZSV_DB::DB_VERSION === get_option( 'zsv_db_version' ), 'and the version is kept' );
$db->memory[1005] = 'no_email';   // the billing system's own word, since
$GLOBALS['zsv220_schema'] = array();
ZSV_DB::maybe_upgrade();
ok( array() === $GLOBALS['zsv220_schema'] && isset( $db->memory[1005] ), 'the next start changes nothing' );
ZSV_DB::install();
ok( isset( $db->memory[1005] ), 'nor does switching the app off and on again' );

// ── what is remembered about an invoice ────────────────────────────────────
$db->memory = array();
foreach ( array( 'no_email', 'lookup_failed', 'capacity_cap', 'duplicate_customer', 'create_failed' ) as $i => $code ) {
	ZSV_DB::disposition( $code, array( 'invoice_id' => 2001 + $i ) );
}
ok( array( 2001 => 'no_email', 2005 => 'create_failed' ) === $db->memory, 'what belongs to one batch is not remembered against the invoice', $db->memory );
ok( array( 2001 => 'no_email', 2005 => 'create_failed' ) === ZSV_DB::known_dispositions( array( 2001, 2002, 2005, 2005, 0, -3 ) ) && array() === ZSV_DB::known_dispositions( array() ), 'and what is can be read back' );
$db->broken = array( 'SELECT invoice_id, disposition' );
ok( array() === ZSV_DB::known_dispositions( array( 2001 ) ), 'when it cannot be read, nothing is known' );

// ── what stays on this site ────────────────────────────────────────────────
$patterns = apply_filters( 'zdz_export_non_portable_option_patterns', array() );
$stays    = static function ( string $option ) use ( $patterns ): bool {
	foreach ( $patterns as $p ) {
		if ( preg_match( $p, $option ) ) {
			return true;
		}
	}
	return false;
};
ok( $stays( ZSV_Batch::STATE_OPTION ) && $stays( ZSV_Batch::ITEMS_OPTION ), 'a batch under way, with its invoices, is not exported' );
foreach ( array( 'zsv_batch_size', 'zsv_copies_first', 'zsv_copy_max_age_days', 'zsv_once_per_address_days' ) as $o ) {
	ok( ! $stays( $o ), "$o is a setting like any other" );
}

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
