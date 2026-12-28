<?php
/**
 * Inbox tables, step 1.11.0: one message, one row, by the exact id.
 *
 * Microsoft's ids tell capital letters from small ones; a database column of words usually does not. Under the old unique
 * key (account_id, ms_message_id) a second message whose id differs from an older one only in the case of a letter counted
 * as read already, and was left out. The hash of the id (step 1.8.0) tells them apart, so it is the unique key now:
 *   wp_zib_messages  UNIQUE uq_msg_hash  (account_id, ms_message_hash), in place of uq_msg and idx_msg_hash
 *   wp_zib_seen      UNIQUE uq_seen_hash (account_id, ms_message_hash), in place of uq_seen and idx_msg_hash
 *
 * Only indexes change, so a large mailbox is not copied. An old key goes only when the new one stands. Where an old key was
 * replaced, the mail of the kept months is gone through once more: what was left out is read, the rest is known already.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Migrate_1_11_0 {

	public static function run(): void {
		global $wpdb;
		$replaced = false;
		foreach ( array( 'zib_messages' => 'uq_msg', 'zib_seen' => 'uq_seen' ) as $suffix => $old ) {
			$t   = $wpdb->prefix . $suffix;
			$new = $old . '_hash';
			if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) { // phpcs:ignore WordPress.DB
				continue;
			}
			$prev = $wpdb->suppress_errors( true );
			if ( ! self::has_index( $t, $new ) ) {
				$wpdb->query( "UPDATE {$t} SET ms_message_hash = MD5(ms_message_id) WHERE ms_message_hash = '' AND ms_message_id <> ''" ); // phpcs:ignore WordPress.DB
				$wpdb->query( "ALTER TABLE {$t} ADD UNIQUE KEY {$new} (account_id, ms_message_hash)" ); // phpcs:ignore WordPress.DB
			}
			if ( self::has_index( $t, $new ) ) {
				foreach ( array( $old, 'idx_msg_hash' ) as $key ) {
					if ( self::has_index( $t, $key ) ) {
						$wpdb->query( "ALTER TABLE {$t} DROP INDEX {$key}" ); // phpcs:ignore WordPress.DB
						$replaced = $replaced || $key === $old;
					}
				}
			} else {
				error_log( 'Zorderz Inbox: ' . $suffix . ' could not get its key on the exact message id; the next update tries again.' );
			}
			$wpdb->suppress_errors( $prev );
		}
		if ( $replaced ) {
			$wpdb->query( "UPDATE {$wpdb->prefix}zib_accounts SET backfill_status = 'pending', backfill_cursor = '' WHERE backfill_status = 'done'" ); // phpcs:ignore WordPress.DB
		}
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
