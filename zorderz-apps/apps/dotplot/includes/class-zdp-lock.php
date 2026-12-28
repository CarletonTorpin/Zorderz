<?php
/**
 * ZDP_Lock: one of a thing at a time, over all of a site's requests. A plot pressed twice, or open in two tabs, is read
 * once; the other press is told so.
 *
 * A lock is a row of the options table, added and taken over straight in the database (a cache in front of the options
 * must not answer for it). One left behind by a request that was cut off is taken over after TTL seconds.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDP_Lock {

	const TTL    = 30;
	const PREFIX = 'zdp_lock_';

	private static function name( string $what ): string {
		return self::PREFIX . md5( $what );
	}

	/** The lock's token, or '' when somebody else has it. */
	public static function take( string $what ): string {
		global $wpdb;
		$name  = self::name( $what );
		$token = time() . '|' . bin2hex( random_bytes( 6 ) );   // not a point: "1700000000.3e9" is a number of its own
		$add   = static function () use ( $wpdb, $name, $token ): bool {
			return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token ) );
		};
		if ( $add() ) {
			return $token;
		}
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $held ) {
			return $add() ? $token : ''; // let go between the two statements
		}
		if ( time() - (int) strtok( (string) $held, '|' ) < self::TTL ) {
			return '';
		}
		// Only from the very holder that was seen, so two that find it old do not both get it.
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $held ) ) ? $token : '';
	}

	/** Let go of it, if it is still ours. */
	public static function release( string $what, string $token ): void {
		global $wpdb;
		if ( '' !== $token ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::name( $what ), $token ) );
		}
	}
}
