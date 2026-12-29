<?php
/**
 * Zorderz Scheduler: participants, and the map of copies written to connected calendars.
 *
 * Idempotent; dbDelta handles schema diffs. The map is made while the copies are off too
 * (`zsch_writeback_enabled`, 'no' by default): the readers that keep a copy from counting
 * as busy time look in it.
 *
 * TABLE INVENTORY:
 *   wp_zsch_participants    an appointment carries REAL party accounts, not a JSON
 *                           string of typed emails. One row per (appointment, user);
 *                           soft `removed_at`. The OWNER is never a row (you cannot
 *                           remove yourself — the owner is included by every reader
 *                           implicitly). UNIQUE(appointment, user) makes re-adding a
 *                           removed party a revive, never a duplicate.
 *   wp_zsch_writeback_map   one row per copy (ZSCH_Writeback): appointment x calendar x day of a
 *                           series ('' for an appointment that does not repeat). It holds the
 *                           provider's id of the entry, what the entry says (content_hash, so
 *                           that nothing is sent when nothing changed), and where it stands:
 *                             pending     to be written, or written again
 *                             synced      the entry is there and says what it should
 *                             cancelling  to be taken out
 *                             error       given up after several tries
 *                             orphan      the person deleted the entry: it is never made again
 *                           It is also how the readers know a copy when they meet one.
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Migrate_1_9_0 {

	public static function run() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;

		// ── participants ───────────────────────────────────────────────
		// A calendar event carries real staff accounts. Soft `removed_at`
		// (removing a party keeps the row, so a re-add is a revive). The owner
		// is NEVER stored here; every reader folds the owner in implicitly.
		dbDelta( "CREATE TABLE {$p}zsch_participants (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			appointment_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			added_by bigint(20) unsigned NOT NULL DEFAULT 0,
			added_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			removed_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_part_identity (appointment_id, user_id),
			KEY idx_part_appt (appointment_id),
			KEY idx_part_user (user_id, removed_at)
		) {$charset};" );

		// ── copies in people's own calendars ──────────────────────────
		// UNIQUE idx_wb_copy: an appointment (or one day of a series) has one copy in a calendar,
		// however often it is asked for.
		//   rev       goes up with every wish, so an answer that comes back late cannot settle a
		//             row that has been asked for something else since.
		//   sent_at   a new entry was sent for and no answer has come: it may be there already.
		self::make_way_for_the_map( $p . 'zsch_writeback_map' );
		dbDelta( "CREATE TABLE {$p}zsch_writeback_map (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			appointment_id bigint(20) unsigned NOT NULL,
			occurrence varchar(32) NOT NULL DEFAULT '',
			feed_id bigint(20) unsigned NOT NULL,
			target_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			external_event_id varchar(191) NOT NULL DEFAULT '',
			etag varchar(191) NOT NULL DEFAULT '',
			content_hash char(40) NOT NULL DEFAULT '',
			state varchar(16) NOT NULL DEFAULT 'pending',
			rev int(10) unsigned NOT NULL DEFAULT 0,
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			sent_at datetime DEFAULT NULL,
			last_pushed_at datetime DEFAULT NULL,
			next_attempt_at datetime DEFAULT NULL,
			last_error varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_wb_copy (appointment_id, feed_id, occurrence),
			KEY idx_wb_extid (external_event_id),
			KEY idx_wb_feed (feed_id, state),
			KEY idx_wb_user (target_user_id),
			KEY idx_wb_queue (state, next_attempt_at)
		) {$charset};" );
	}

	/**
	 * The map as an older version made it knew no days of a series, and its key would refuse a second one. That key goes,
	 * and the statement after this adds the days and the new key. Only a table that shows its columns and lacks the new
	 * one: a database that does not answer changes nothing.
	 */
	private static function make_way_for_the_map( string $table ): void {
		global $wpdb;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the table's name is $wpdb->prefix plus a fixed name, the keys' names are the two below
		$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
		if ( ! in_array( 'feed_id', $columns, true ) || in_array( 'occurrence', $columns, true ) ) {
			return;
		}
		$keys = array_column( (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A ), 'Key_name' );
		foreach ( array_intersect( array( 'idx_wb_copy', 'idx_wb_state' ), $keys ) as $key ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$key}`" );
		}
		// phpcs:enable
	}
}
