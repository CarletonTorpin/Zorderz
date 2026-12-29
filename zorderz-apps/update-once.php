<?php
/**
 * After an update, one request does the work.
 *
 * New files over the old ones run no activation, so the first page load brings every app's tables up to date. On a site
 * with a few hundred thousand rows that takes some seconds, and in those seconds everybody's open pages go on asking. Each
 * of them would begin the same work beside the first: they hold each other up, write errors about columns that exist
 * already, and read tables that are half done. So the first one takes a lock, and the others are told to come back in a
 * moment (503, Retry-After), which every caller knows: an open page asks again, and a payment service sends its message again.
 *
 * The lock is the database's own (GET_LOCK): it is gone the moment the request that held it ends, however it ends, and the
 * next request goes on where that one stopped. A database without named locks uses a row of the options table, which counts
 * for ROW_S seconds.
 *
 * @package Zorderz\Apps
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Update_Once {

	const ROW   = 'zdz_apps_updating_lock';
	const ROW_S = 120;

	/** How long a command line waits for another request to finish, in seconds. */
	const CLI_WAIT = 30;

	/** How this request holds the lock: '' not, 'mysql', or 'row'. */
	private static $held = '';

	/** Is there update work at all? A site that never recorded a version is a first install, which nobody else is using. */
	public static function due( $stored, string $running ): bool {
		return is_string( $stored ) && '' !== $stored && $stored !== $running;
	}

	/** Called before the first app loads. Returns when this request may go on; else it answers and ends. */
	public static function begin( $stored, string $running ): void {
		if ( ! self::due( $stored, $running ) ) {
			return;
		}
		$cli = 'cli' === PHP_SAPI;
		if ( ! self::take( $cli ? self::CLI_WAIT : 0 ) && ! $cli ) {
			self::come_back();
		}
	}

	/** The work is done: the others may come in while this request goes on with its own page. */
	public static function end(): void {
		global $wpdb;
		if ( 'mysql' === self::$held ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name() ) );
		} elseif ( 'row' === self::$held ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::ROW ) );
		}
		self::$held = '';
	}

	/** A lock name is the whole database server's, so it says which site it is for. */
	private static function name(): string {
		global $wpdb;
		return 'zdz_update_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix );
	}

	private static function take( int $wait ): bool {
		global $wpdb;
		$got = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name(), $wait ) );
		if ( '1' === $got ) {
			self::$held = 'mysql';
			return true;
		}
		return '0' === $got ? false : self::take_row(); // any other answer: this database has no named locks
	}

	private static function take_row(): bool {
		global $wpdb;
		$now = time();
		$add = "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')";
		if ( ! $wpdb->query( $wpdb->prepare( $add, self::ROW, (string) $now ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a fixed statement over WordPress' own options table
			$old = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::ROW ) );
			if ( '' !== $old && abs( $now - (int) $old ) < self::ROW_S ) {
				return false;
			}
			// Left by a request that was stopped: whoever changes it first has it.
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, self::ROW, $old ) ) ) {
				return false;
			}
		}
		self::$held = 'row';
		return true;
	}

	/** To a browser a page that opens again by itself, to anything else a line of JSON. */
	private static function come_back(): void {
		$page = false !== strpos( (string) ( $_SERVER['HTTP_ACCEPT'] ?? '' ), 'text/html' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared, never printed
		$say  = 'Zorderz is being updated. This takes a moment.';
		if ( ! headers_sent() ) {
			status_header( 503 );
			nocache_headers();
			header( 'Retry-After: 5' );
			header( 'Content-Type: ' . ( $page ? 'text/html' : 'application/json' ) . '; charset=utf-8' );
		}
		if ( $page ) {
			echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="refresh" content="5"><title>Being updated</title>'
				. '<style>:root{color-scheme:light dark}body{font:18px/1.5 system-ui,sans-serif;display:grid;place-content:center;min-height:90vh;margin:0 24px;text-align:center}</style>'
				. '<p>' . esc_html( $say ) . '<br>This page opens again by itself.</p></html>';
		} else {
			echo wp_json_encode( array( 'success' => false, 'code' => 'zdz_updating', 'message' => $say, 'data' => array( 'status' => 503, 'message' => $say ) ) );
		}
		exit;
	}
}
