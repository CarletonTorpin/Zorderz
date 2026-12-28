<?php
/**
 * Schedule tables, step 1.13.0: who asked for another time (ZSCH_Time_Ask).
 *
 * One new table, wp_zsch_time_asks: a row for each time somebody asked for another time, or to have a visit taken off, for
 * a visit whose time somebody else set. Nothing else changes, and nothing but that class reads it.
 *
 *   appointment_id               the visit
 *   open_appt                    the visit's id while the ask is open, NULL once it is answered or taken back. UNIQUE: one
 *                                open ask a visit, also when two phones ask at the same moment
 *   kind                         'move' | 'cancel'
 *   start_utc/end_utc            the time asked for (NULL for 'cancel')
 *   was_start_utc/was_end_utc    the visit's time when it was asked
 *   note, answer                 what the one who asks and the one who answers wrote
 *   via                          'app' | 'jobs' | 'mailbox': where it was asked
 *   status                       'open' | 'yes' | 'no' | 'back' (taken back) | 'gone' (the visit was moved or taken off) | 'late' (it was over before anybody answered)
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Migrate_1_13_0 {

	public static function run(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;
		dbDelta( "CREATE TABLE {$p}zsch_time_asks (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			appointment_id bigint(20) unsigned NOT NULL,
			open_appt bigint(20) unsigned DEFAULT NULL,
			asked_by bigint(20) unsigned NOT NULL,
			kind varchar(8) NOT NULL DEFAULT 'move',
			start_utc datetime DEFAULT NULL,
			end_utc datetime DEFAULT NULL,
			was_start_utc datetime DEFAULT NULL,
			was_end_utc datetime DEFAULT NULL,
			note varchar(300) NOT NULL DEFAULT '',
			via varchar(8) NOT NULL DEFAULT 'app',
			status varchar(8) NOT NULL DEFAULT 'open',
			answered_by bigint(20) unsigned NOT NULL DEFAULT 0,
			answered_at datetime DEFAULT NULL,
			answer varchar(300) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_zsch_ask_open (open_appt),
			KEY idx_zsch_ask_appt (appointment_id, id),
			KEY idx_zsch_ask_status (status, was_end_utc),
			KEY idx_zsch_ask_who (asked_by, id)
		) {$charset};" );
	}
}
