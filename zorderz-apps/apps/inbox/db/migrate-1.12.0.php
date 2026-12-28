<?php
/**
 * Inbox tables, step 1.12.0: one fresh look at each mailbox.
 *
 * No table changes. Once per site, ids noted as indexed whose message is not in the index are forgotten (a message that
 * could not be stored was noted all the same), and every mailbox reads the months it keeps again: what is there already is
 * skipped.
 *
 * Nothing that was left out on purpose comes back by this. An id noted as 'excluded' (the owner's choice of what to index)
 * or 'removed' is not touched. A message that somebody deleted, archived, or marked as spam before ids were noted as
 * 'removed' is not in Inbox or Sent any more, the two folders this reads again; and whatever is read again passes the
 * owner's choice of today first.
 *
 * The delta starts anew too, because one that is under way keeps the fields it was started with, and read or
 * unread is among them only now (ZIB_Graph::MSG_SELECT).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Migrate_1_12_0 {

	const OPT_DONE = 'zib_fresh_look';

	public static function run(): void {
		if ( '1' === (string) get_option( self::OPT_DONE, '' ) ) {
			return;
		}
		global $wpdb;
		$msg  = $wpdb->prefix . 'zib_messages';
		$seen = $wpdb->prefix . 'zib_seen';
		foreach ( array( $msg, $seen, $wpdb->prefix . 'zib_accounts' ) as $t ) {
			if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) { // phpcs:ignore WordPress.DB
				return;
			}
		}
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( "DELETE FROM {$seen} WHERE decision = 'indexed' AND NOT EXISTS ( SELECT 1 FROM {$msg} m WHERE m.account_id = {$seen}.account_id AND m.ms_message_hash = {$seen}.ms_message_hash )" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "UPDATE {$wpdb->prefix}zib_accounts SET delta_inbox_cursor = '', delta_sent_cursor = '', backfill_cursor = '', backfill_status = 'pending'" ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $prev );
		update_option( self::OPT_DONE, '1', false );
	}
}
