<?php
/**
 * Inbox tables, step 1.9.0: read or unread.
 *
 * Adds ONE column to the message index so the Mail list can bold unread mail:
 *   wp_zib_messages.is_read tinyint(1) NOT NULL DEFAULT 1
 *
 * WHY DEFAULT 1 (read): rows indexed before this column have no captured Graph isRead.
 * Defaulting them to READ means an upgrade never suddenly bolds the entire mailbox. Genuinely-unread
 * mail is bold once the person marks it unread in the app (ZIB_Gatekeeper::owner_mark_read()).
 *
 * Idempotent, guarded ALTER (information_schema), as in 1.7.0 and 1.8.0.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Migrate_1_9_0 {

	public static function run(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'zib_messages';
		if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) { // phpcs:ignore WordPress.DB
			return;
		}
		self::add_column( $t, 'is_read', "tinyint(1) NOT NULL DEFAULT 1 AFTER importance" );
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
}
