<?php
/**
 * The database's named locks (GET_LOCK, RELEASE_LOCK) on a site that runs on SQLite, which has none.
 *
 * Zorderz takes such a lock wherever two requests must not do one thing at once: an update of the tables, a clock that starts,
 * a change of an estimate. On SQLite the question was answered with neither yes nor no, so what waits for a yes never ran: a new
 * table of an update was not made, and Hours could not start a clock. SQLite is one file on one server, so a locked file beside it
 * is the same promise: one request has it, another waits as long as it said, and it is gone when its request ends, however it ends.
 *
 * The theme and the apps both hold this file, word for word (tests/unit/NamedLocksTest.php): either may be updated first.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zdz_named_lock' ) ) {

	/** On `query`: the answer to GET_LOCK( name, seconds ), RELEASE_LOCK( name ), and "is it mine?", where the database cannot give it. */
	function zdz_named_lock( $sql ) {
		global $wpdb;
		if ( ! is_string( $sql ) || ! is_a( $wpdb, 'WP_SQLite_DB' ) || ! preg_match( "/^\s*SELECT\s+(GET|RELEASE|IS_USED)_LOCK\(\s*'([^']+)'\s*(?:,\s*(\d+)\s*)?\)(\s*=\s*CONNECTION_ID\(\))?\s*$/i", $sql, $m ) || ( 'IS_USED' === strtoupper( $m[1] ) ) !== isset( $m[4] ) ) {
			return $sql;
		}
		$got = zdz_file_lock( $m[2], array( 'GET' => (int) ( $m[3] ?? 0 ), 'RELEASE' => null, 'IS_USED' => -1 )[ strtoupper( $m[1] ) ] );
		return null === $got ? $sql : 'SELECT ' . $got;
	}

	/**
	 * Take the lock within $wait seconds, or give it back ($wait null), or ask whether this request has it ($wait -1): 1 yes, 0 no,
	 * null where no file can be written. Taken twice by one request, it is given back twice, as the database does.
	 */
	function zdz_file_lock( string $name, ?int $wait ): ?int {
		static $held = array();
		$path = ( defined( 'FQDBDIR' ) && is_writable( FQDBDIR ) ? rtrim( FQDBDIR, '/' ) . '/' : get_temp_dir() ) . 'zdz-lock-' . md5( ABSPATH . '|' . $name );
		if ( -1 === $wait ) {
			return (int) isset( $held[ $path ] );
		}
		if ( null === $wait ) {
			if ( ! isset( $held[ $path ] ) ) {
				return 0;
			}
			if ( --$held[ $path ][1] < 1 ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- its own empty file; one that stays harms nobody
				fclose( $held[ $path ][0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				unset( $held[ $path ] );
			}
			return 1;
		}
		if ( isset( $held[ $path ] ) ) {
			++$held[ $path ][1];
			return 1;
		}
		$until = microtime( true ) + $wait;
		do {
			$file = @fopen( $path, 'c' ) ?: @fopen( $path, 'r' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a server without a place for it: as before
			if ( ! $file ) {
				return null;
			}
			if ( flock( $file, LOCK_EX | LOCK_NB ) ) {
				clearstatcache( true, $path );
				$there = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- taken away by the one who had it: then once more
				if ( $there && fstat( $file )['ino'] === $there['ino'] ) {
					$held[ $path ] = array( $file, 1 );
					return 1;
				}
			}
			fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( microtime( true ) >= $until ) {
				return 0;
			}
			usleep( 50000 );
		} while ( true );
	}

	add_filter( 'query', 'zdz_named_lock', PHP_INT_MIN );
}
