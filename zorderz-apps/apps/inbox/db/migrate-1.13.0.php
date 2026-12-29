<?php
/**
 * Inbox tables, step 1.13.0: the folders of a mailbox.
 *
 *   wp_zib_folders  one row per mail folder of a mailbox: what it is called, whether it is read, and how far. Microsoft
 *                   tells what changed folder by folder, never for a whole mailbox, so each folder has a place of its own
 *                   (delta_cursor for new mail, backfill_* for the kept months, second_look_at for the look that finds
 *                   what was missed). Empty until every folder is read (ZIB_Folders).
 *   wp_zib_accounts folders_at (when the list of folders was read), turn_at (when this mailbox last had its turn), and
 *                   wait_until (Microsoft asked to be left alone until then). All times are UTC.
 *
 * folder_hash = md5( ms_folder_id ) is the unique key: the ids are long and have no documented length.
 *
 * Additive and idempotent. A site from before may have the table already, without its newest column.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Migrate_1_13_0 {

	public static function run(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;

		// backfill_status = 'pending' | 'running' | 'done'
		dbDelta( "CREATE TABLE {$p}zib_folders (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			account_id bigint(20) unsigned NOT NULL,
			ms_folder_id text NOT NULL,
			folder_hash char(32) NOT NULL DEFAULT '',
			parent_ms_id varchar(255) NOT NULL DEFAULT '',
			display_name varchar(255) NOT NULL DEFAULT '',
			well_known varchar(64) NOT NULL DEFAULT '',
			total_items int(11) NOT NULL DEFAULT 0,
			is_tracked tinyint(1) NOT NULL DEFAULT 1,
			excluded_reason varchar(64) NOT NULL DEFAULT '',
			delta_cursor mediumtext NULL,
			backfill_status varchar(16) NOT NULL DEFAULT 'pending',
			backfill_cursor text NULL,
			last_synced_at datetime DEFAULT NULL,
			second_look_at datetime DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_folder (account_id, folder_hash),
			KEY idx_tracked (account_id, is_tracked)
		) {$charset};" );

		$accounts = $p . 'zib_accounts';
		if ( $accounts === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $accounts ) ) ) { // phpcs:ignore WordPress.DB
			foreach ( array( 'folders_at', 'turn_at', 'wait_until' ) as $col ) {
				self::add_column( $accounts, $col, 'datetime DEFAULT NULL' );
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
		$prev = $wpdb->suppress_errors( true ); // two pages may upgrade at once: "Duplicate column" says it is there
		$wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$col} {$def}" ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $prev );
	}
}
