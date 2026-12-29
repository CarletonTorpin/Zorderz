<?php
/**
 * WordPress's hooks as it runs them (by priority, then in the order they were added), for the Route Planner's standalone
 * scripts, each of which runs in its own process. Load it first: the shared bootstrap's stand-ins keep one callback a hook.
 *
 * With it: a script's own checks (zdz_test_rps_ok), a site with every hook the app added as it loaded, and a database that
 * has MySQL's named locks and INSERT IGNORE.
 *
 * @package Zorderz\Tests
 */

if ( 'cli' !== PHP_SAPI ) { http_response_code( 404 ); exit; }
error_reporting( E_ALL & ~E_DEPRECATED );
set_error_handler( function ( $no, $msg, $file, $line ) {
	if ( error_reporting() & $no ) {
		throw new ErrorException( $msg, 0, $no, $file, $line );
	}
	return true;
} );

$GLOBALS['zdz_test_rps_hooks'] = array();
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['zdz_test_rps_hooks'][ $hook ][ $priority ][] = array( $cb, $args ); return true; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { return add_filter( $hook, $cb, $priority, $args ); }
function has_filter( $hook, $cb = false ) { return ! empty( $GLOBALS['zdz_test_rps_hooks'][ $hook ] ); }
function remove_all_filters( $hook ) { unset( $GLOBALS['zdz_test_rps_hooks'][ $hook ] ); }
function apply_filters( $hook, $value = null, ...$more ) {
	$by = $GLOBALS['zdz_test_rps_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			$value = call_user_func_array( $x[0], array_slice( array_merge( array( $value ), $more ), 0, $x[1] ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	$by = $GLOBALS['zdz_test_rps_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			call_user_func_array( $x[0], array_slice( $args, 0, $x[1] ) );
		}
	}
}

$zdz_test_rps_checks = 0;
$zdz_test_rps_failed = 0;
function zdz_test_rps_ok( $what, $is, $want = true ) {
	global $zdz_test_rps_checks, $zdz_test_rps_failed;
	$zdz_test_rps_checks++;
	if ( $is !== $want ) {
		$zdz_test_rps_failed++;
		echo 'FAILED: ' . $what . "\n  got:  " . json_encode( $is ) . "\n  want: " . json_encode( $want ) . "\n";
	}
}
function zdz_test_rps_done() {
	global $zdz_test_rps_checks, $zdz_test_rps_failed;
	echo ( $zdz_test_rps_checks - $zdz_test_rps_failed ) . ' of ' . $zdz_test_rps_checks . " checks passed\n";
	exit( $zdz_test_rps_failed ? 1 : 0 );
}

/** Call once the harness is loaded: a database that also answers GET_LOCK and INSERT IGNORE, as MySQL does. */
function zdz_test_rps_database() {
	class ZDZ_Test_Rps_DB extends ZDZ_Test_Rpl_DB {
		/** True, or $dbh a connection to MySQL: this database has named locks. $theirs: names someone else holds; $mine: how often this connection holds each. */
		public $is_mysql = false;
		public $theirs   = array();
		public $mine     = array();
		public function query( $sql ) {
			if ( preg_match( "/^SELECT (GET|RELEASE)_LOCK\(\s*'([^']+)'/", $sql, $m ) ) {
				return $this->named( 'GET' === $m[1], $m[2] );
			}
			return parent::query( preg_replace( '/^\s*INSERT IGNORE/', 'INSERT OR IGNORE', $sql ) );
		}
		public function get_var( $sql ) {
			return preg_match( '/^SELECT (GET|RELEASE)_LOCK\(/', $sql ) ? $this->query( $sql ) : parent::get_var( $sql );
		}
		private function named( $take, $name ) {
			if ( ! $this->is_mysql && ! isset( $this->dbh ) ) {
				return null;
			}
			if ( ! $take ) {
				$this->mine[ $name ] = ( $this->mine[ $name ] ?? 0 ) - 1;
				return '1';
			}
			if ( ! empty( $this->theirs[ $name ] ) ) {
				return '0';
			}
			$this->mine[ $name ] = ( $this->mine[ $name ] ?? 0 ) + 1;
			return '1';
		}
	}
}

/** Every hook but those a test sets itself, as the harness set them up. */
function zdz_test_rps_take_hooks( array $keep = array() ) {
	foreach ( array_diff_key( $GLOBALS['zdz_test_filters'], array_flip( array_merge( array( 'query', 'zrp_default_settings', 'zrp_clean_settings', 'zdz_see_act' ), $keep ) ) ) as $hook => $cb ) {
		remove_all_filters( $hook );
		add_filter( $hook, $cb, 10, 9 );
	}
}
