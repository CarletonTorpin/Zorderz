<?php
/**
 * Inbox tables, step 1.10.0: the indexes wp_zib_messages is read by.
 *
 * All guarded + idempotent
 * (information_schema-checked ALTERs, as in 1.7.0). InnoDB runs ADD/DROP
 * KEY in-place (ALGORITHM=INPLACE) so these do not rebuild or lock the table.
 *
 *   1. ADD KEY idx_enrich_ver (enrich_ver)
 *        The enrichment backfill scans `WHERE enrich_ver < N AND body_enc <> '' ORDER BY received_at
 *        DESC LIMIT 40` on EVERY 10-minute cron tick, cross-owner. Without a key that is a full-table scan
 *        144×/day, just to return zero rows once everything is enriched.
 *
 *   2. ADD KEY idx_owner_folder_recv (owner_user_id, folder_hash, received_at, id)
 *        For a list by folder: `WHERE owner_user_id=? AND folder_hash=? ORDER BY received_at DESC`. It
 *        serves the filter AND the sort.
 *
 *   3. DROP KEY ft_zib_search (subject, snippet, parties_text)
 *        Every MATCH() in the gatekeeper reads ft_zib_all (5 columns, step 1.3.0). A second, narrower FULLTEXT index
 *        would only slow every INSERT and enrich UPDATE.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Migrate_1_10_0 {

	public static function run(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'zib_messages';

		// Defensive: messages table must exist (1.1.0 runs first).
		if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) { // phpcs:ignore WordPress.DB
			return;
		}

		self::add_key( $t, 'idx_enrich_ver', '(enrich_ver)' );
		self::add_key( $t, 'idx_owner_folder_recv', '(owner_user_id, folder_hash, received_at, id)' );
		self::drop_key( $t, 'ft_zib_search' );
	}

	/** ADD KEY once (skip if present). $name/$cols are code literals, never user input. */
	private static function add_key( string $table, string $name, string $cols ): void {
		global $wpdb;
		if ( self::has_index( $table, $name ) ) {
			return;
		}
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( "ALTER TABLE {$table} ADD KEY {$name} {$cols}" ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $prev );
	}

	/** DROP KEY once (skip if already gone). */
	private static function drop_key( string $table, string $name ): void {
		global $wpdb;
		if ( ! self::has_index( $table, $name ) ) {
			return;
		}
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX {$name}" ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $prev );
	}

	private static function has_index( string $table, string $name ): bool {
		global $wpdb;
		$have = $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(1) FROM information_schema.STATISTICS
			 WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s',
			$table,
			$name
		) ); // phpcs:ignore WordPress.DB
		return (int) $have > 0;
	}
}
