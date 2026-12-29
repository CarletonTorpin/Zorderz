<?php
/**
 * Inbox tables, step 1.8.0: a hash of the message id.
 *
 * On both tables that hold a message id, so finding a message does not depend on the raw id fitting an index:
 *   wp_zib_messages.ms_message_hash char(32)  = md5(ms_message_id)
 *   wp_zib_seen.ms_message_hash     char(32)  = md5(ms_message_id)
 *   + non-unique KEY (account_id, ms_message_hash) on each (dedup lookups are index-served).
 *
 * Microsoft's immutable ids are longer than the usual ones and have no documented ceiling; an md5 is always 32
 * characters. Only additive: the column, a NON-unique index (until step 1.11.0 has made the unique one), and the hash of
 * the rows there already.
 *
 * Idempotent, guarded ALTERs (information_schema), as in 1.7.0.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Migrate_1_8_0 {

	public static function run(): void {
		global $wpdb;
		foreach ( array( 'zib_messages', 'zib_seen' ) as $suffix ) {
			$t = $wpdb->prefix . $suffix;
			if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) { // phpcs:ignore WordPress.DB
				continue;
			}
			self::add_column( $t, 'ms_message_hash', "char(32) NOT NULL DEFAULT '' AFTER ms_message_id" );
			// Backfill existing rows once (cheap after: the WHERE matches nothing on later runs).
			$wpdb->query( "UPDATE {$t} SET ms_message_hash = MD5(ms_message_id) WHERE ms_message_hash = '' AND ms_message_id <> ''" ); // phpcs:ignore WordPress.DB
			if ( ! self::has_index( $t, 'zib_messages' === $suffix ? 'uq_msg_hash' : 'uq_seen_hash' ) ) {
				self::add_key( $t, 'idx_msg_hash', '(account_id, ms_message_hash)' );
			}
		}
	}

	/** ADD COLUMN once. $col/$def are code literals (never user input). */
	private static function add_column( string $table, string $col, string $def ): void {
		global $wpdb;
		$have = $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(1) FROM information_schema.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
			$table,
			$col
		) ); // phpcs:ignore WordPress.DB
		if ( (int) $have > 0 ) {
			return;
		}
		// suppress_errors: a slipped race / stale information_schema would log a harmless "Duplicate
		// column" (the column exists). Silence it: the guard handles the normal case.
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$col} {$def}" ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $prev );
	}

	/** ADD KEY once. */
	private static function add_key( string $table, string $name, string $cols ): void {
		global $wpdb;
		if ( self::has_index( $table, $name ) ) {
			return;
		}
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( "ALTER TABLE {$table} ADD KEY {$name} {$cols}" ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $prev );
	}

	private static function has_index( string $table, string $name ): bool {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(1) FROM information_schema.STATISTICS
			 WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s',
			$table,
			$name
		) ) > 0; // phpcs:ignore WordPress.DB
	}
}
