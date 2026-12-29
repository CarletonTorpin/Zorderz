<?php
/**
 * Stored names that changed (ZDZ_Rename_Migration), and the theme's own table step.
 *
 * Standalone: no WordPress, no network. Run: php tests/unit/test-stored-names.php
 *
 *   - a site that ran the last VERSION runs again on this one and carries the rows added since;
 *   - a value under the current name is never written over, and the earlier copy stays;
 *   - running it again changes nothing;
 *   - user meta comes across whole, backslashes included; a scheduled job keeps its time and its rhythm;
 *   - a dry run writes nothing; cleanup() drops the earlier copies only where the current name is there;
 *   - the goals and records tables are made once.
 */

error_reporting( E_ALL & ~E_DEPRECATED );
define( 'ABSPATH', sys_get_temp_dir() . '/zdz-stored-names-' . getmypid() . '/' );
@mkdir( ABSPATH . 'wp-admin/includes', 0700, true );
file_put_contents( ABSPATH . 'wp-admin/includes/upgrade.php', '<?php // dbDelta() is the stand-in below' );

$GLOBALS['opt']   = array();
$GLOBALS['meta']  = array();   // uid => key => value
$GLOBALS['cron']  = array();   // hook => array( when, rhythm )
$GLOBALS['map']   = array();
$GLOBALS['hooks'] = array();
$GLOBALS['made']  = array();

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opt'] ) ? $GLOBALS['opt'][ $k ] : $d; }
function add_option( $k, $v, $deprecated = '', $autoload = null ) { if ( null !== get_option( $k, null ) ) { return false; } update_option( $k, $v ); return true; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opt'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opt'][ $k ] ); return true; }
function add_action( $h, $f, $p = 10, $n = 1 ) { $GLOBALS['hooks'][ $h ][] = $f; return true; }
function apply_filters( $h, $v ) { return 'zdz_rename_map' === $h ? array_replace_recursive( $v, $GLOBALS['map'] ) : $v; }
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function maybe_unserialize( $v ) { $x = is_string( $v ) ? @unserialize( $v ) : false; return false === $x ? $v : $x; } // sentinel:allow a stand-in for WordPress' own function, fed by this test alone
function get_user_meta( $u, $k, $single = false ) { return $GLOBALS['meta'][ $u ][ $k ] ?? ''; }
function update_user_meta( $u, $k, $v ) { $GLOBALS['meta'][ $u ][ $k ] = wp_unslash( $v ); return true; }
function get_users( $a = array() ) { return array(); }
function wp_roles() { return new class { public $role_names = array(); public function is_role( $r ) { return false; } public function get_role( $r ) { return null; } }; }
function wp_next_scheduled( $h ) { return $GLOBALS['cron'][ $h ][0] ?? false; }
function wp_get_schedule( $h ) { return $GLOBALS['cron'][ $h ][1] ?? false; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['cron'][ $h ] ); }
function wp_schedule_event( $t, $r, $h ) { $GLOBALS['cron'][ $h ] = array( $t, $r ); return true; }
function wp_schedule_single_event( $t, $h ) { $GLOBALS['cron'][ $h ] = array( $t, '' ); return true; }
function dbDelta( $sql ) { $GLOBALS['made'][] = $sql; }

$GLOBALS['wpdb'] = new class {
	public $prefix   = 'wp_';
	public $usermeta = 'wp_usermeta';
	public function prepare( $q, ...$a ) { return array( $q, $a ); }
	public function get_charset_collate() { return ''; }
	public function get_var( $q ) { return null; }
	public function get_blog_prefix() { return 'wp_'; }
	public function get_results( $q ) {
		$out = array();
		foreach ( $GLOBALS['meta'] as $u => $keys ) {
			foreach ( $keys as $k => $v ) {
				if ( $k === $q[1][0] ) { $out[] = (object) array( 'user_id' => $u, 'meta_value' => is_array( $v ) ? serialize( $v ) : $v ); }
			}
		}
		return $out;
	}
	public function delete( $t, $w ) { foreach ( $GLOBALS['meta'] as $u => $k ) { unset( $GLOBALS['meta'][ $u ][ $w['meta_key'] ] ); } }
};

require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-rename-migration.php';
require dirname( __DIR__, 2 ) . '/zorderz/db/migrate-goals-and-records.php';

$pass = 0;
$fail = 0;
function ok( $c, $m ) { global $pass, $fail; if ( $c ) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

/* a site that ran version 2, and a release that adds rows */
$GLOBALS['opt'] = array( 'zdz_rename_migration_version' => 2, 'example_old' => 'kept', 'example_both_old' => 'earlier', 'example_both' => 'current', 'zdz_rename_migration_lock' => 0 );
$GLOBALS['meta'] = array(
	7 => array( 'example_meta_old' => '{"path":"C:\\\\shelf"}', 'zdz_allowed_apps' => array( 'example-old-app', 'jobs' ) ),
	8 => array( 'example_meta_old' => 'a', 'example_meta' => 'b' ),
);
$GLOBALS['cron'] = array( 'example_tick_old' => array( 500, 'hourly' ), 'example_once_old' => array( 900, '' ) );
$GLOBALS['map']  = array(
	'options'   => array( 'example_old' => 'example_new', 'example_both_old' => 'example_both', 'example_never' => 'example_nothing' ),
	'user_meta' => array( 'example_meta_old' => 'example_meta' ),
	'cron'      => array( 'example_tick_old' => 'example_tick', 'example_once_old' => 'example_once' ),
	'app_ids'   => array( 'example-old-app' => 'example-app' ),
);
$before = array( $GLOBALS['opt'], $GLOBALS['meta'], $GLOBALS['cron'] );
ZDZ_Rename_Migration::maybe_run();
ok( ZDZ_Rename_Migration::VERSION >= 3 && ZDZ_Rename_Migration::VERSION === get_option( 'zdz_rename_migration_version' ), 'a site at version 2 runs again' );
ok( 'kept' === get_option( 'example_new' ) && 'kept' === get_option( 'example_old' ), 'an option is copied and the earlier one kept' );
ok( 'current' === get_option( 'example_both' ), 'a value under the current name is never written over' );
ok( ! array_key_exists( 'example_nothing', $GLOBALS['opt'] ), 'nothing stored, nothing made' );
ok( $GLOBALS['meta'][7]['example_meta'] === $before[1][7]['example_meta_old'], 'user meta comes across whole, backslashes included' );
ok( 'b' === $GLOBALS['meta'][8]['example_meta'], 'user meta under the current name stays' );
ok( array( 'example-app', 'jobs' ) === $GLOBALS['meta'][7]['zdz_allowed_apps'], 'a person\'s grant names the current app id' );
ok( array( 'example_tick' => array( 500, 'hourly' ), 'example_once' => array( 900, '' ) ) === $GLOBALS['cron'], 'a job keeps its time and its rhythm' );
ok( ! get_option( 'zdz_rename_migration_lock' ), 'the lock is given back' );

$state = array( $GLOBALS['opt'], $GLOBALS['meta'], $GLOBALS['cron'] );
ZDZ_Rename_Migration::maybe_run();
ok( $state === array( $GLOBALS['opt'], $GLOBALS['meta'], $GLOBALS['cron'] ), 'at the current version nothing runs' );
$GLOBALS['opt']['zdz_rename_migration_version'] = 0;
ZDZ_Rename_Migration::maybe_run();
$again = $GLOBALS['opt'];
unset( $again['zdz_rename_migration_report'], $state[0]['zdz_rename_migration_report'] );
ok( $again === $state[0] && $GLOBALS['meta'] === $state[1] && $GLOBALS['cron'] === $state[2], 'run again from the start, it changes nothing' );

ZDZ_Rename_Migration::cleanup();
ok( ! array_key_exists( 'example_old', $GLOBALS['opt'] ) && 'kept' === get_option( 'example_new' ), 'cleanup drops the earlier copy' );
ok( ! isset( $GLOBALS['meta'][7]['example_meta_old'] ) && isset( $GLOBALS['meta'][7]['example_meta'] ), 'cleanup drops the earlier user meta' );

/* the theme's own table step */
$GLOBALS['opt'] = array();
foreach ( $GLOBALS['hooks']['admin_init'] as $f ) { $f(); }
ok( 2 === count( $GLOBALS['made'] ) && array( 'zdz_goals_records_schema' => 1 ) === $GLOBALS['opt'], 'goals and records: made on the first admin request, and the option says so' );
foreach ( $GLOBALS['hooks']['admin_init'] as $f ) { $f(); }
ok( 2 === count( $GLOBALS['made'] ), 'and then left alone' );

/* a dry run, in the end because the switch is a constant */
define( 'ZDZ_RENAME_DRY_RUN', true );
list( $GLOBALS['opt'], $GLOBALS['meta'], $GLOBALS['cron'] ) = $before;
ZDZ_Rename_Migration::maybe_run();
$dry = $GLOBALS['opt'];
ok( in_array( 'Complete.', (array) $dry['zdz_rename_migration_report'], true ), 'a dry run writes its report' );
unset( $dry['zdz_rename_migration_report'], $before[0]['zdz_rename_migration_lock'] );
ok( $dry === $before[0] && $GLOBALS['meta'] === $before[1] && $GLOBALS['cron'] === $before[2], 'and nothing else' );

unlink( ABSPATH . 'wp-admin/includes/upgrade.php' );
rmdir( ABSPATH . 'wp-admin/includes' );
rmdir( ABSPATH . 'wp-admin' );
rmdir( ABSPATH );
echo $fail ? "$fail failed, $pass passed\n" : "OK ($pass checks)\n";
exit( $fail ? 1 : 0 );
