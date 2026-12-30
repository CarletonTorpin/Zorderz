<?php
/**
 * ZDZ_One_At_A_Time: two requests that look at something and then change it, one after the other.
 *
 * "Is there one? No. Then make one" is true for both of two requests that ask in the same moment: a press on two devices, or
 * somebody who sends a hundred at once on purpose. with() lets one of them do both steps before the other begins.
 *
 *   ZDZ_One_At_A_Time::with( 'zjob_whole_12', function () { look; change; return ...; }, $otherwise )
 *
 * The lock is one row in the options table, whose names are unique, so it works the same on MySQL, MariaDB and SQLite, and a
 * page that never changes anything pays nothing. Whoever cannot have it in time gets $otherwise, and nothing was done. Keep
 * what is inside short: no request to another service.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_One_At_A_Time {

	/** Named as a passing value of WordPress, so no backup or setup file takes it along. */
	const ROW   = '_transient_zdz_one_';
	const STALE = 20;   // seconds: a request that died inside gave nothing back

	/**
	 * @param mixed $otherwise the answer when the lock could not be had in $wait seconds
	 * @return mixed what $fn answered, or $otherwise
	 */
	public static function with( string $name, callable $fn, $otherwise = null, float $wait = 3.0 ) {
		$row  = self::ROW . md5( $name );
		$mine = self::take( $row );
		$end  = microtime( true ) + $wait;
		while ( '' === $mine && microtime( true ) < $end ) {
			usleep( 30000 );
			$mine = self::take( $row );
		}
		if ( '' === $mine ) {
			return $otherwise;
		}
		try {
			return $fn();
		} finally {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $row, $mine ) );   // only whoever holds it gives it back
		}
	}

	/** Its value when this request has it now, or ''. */
	private static function take( string $row ): string {
		global $wpdb;
		$val = time() . ':' . bin2hex( random_bytes( 8 ) );
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $row, $val ) ) ) {
			return $val;
		}
		$cur = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $row ) );
		if ( '' !== $cur && time() - (int) strtok( $cur, ':' ) > self::STALE
			&& 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $val, $row, $cur ) ) ) {
			return $val;
		}
		return '';
	}
}
