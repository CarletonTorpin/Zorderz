<?php
/**
 * Zorderz Scheduler: booked visits and test visits.
 *
 * Idempotent and ADDITIVE ONLY: two columns with a default and one key on
 * wp_zsch_appointments. Existing rows take the defaults, so no appointment made
 * before this migration becomes a booked visit or a test visit.
 *
 * visit_kind
 *   'install' or 'visit' on an appointment made with Book (ZSCH_Booking), empty
 *   on every other one. The on-screen words for the two kinds are the
 *   business's own (ZSCH_Visits), so a rule about bookings reads this column and
 *   never the title. Written by the server only: no request field carries it.
 *
 * pv_test + KEY idx_zsch_pv_test
 *   The user id of the Privacy View account on a test visit, 0 on every other
 *   appointment. Written only by ZSCH_PV_Test::create(), in the insert that
 *   makes the visit.
 *
 * THE OPTION. `zsch_pv_test_col` is 1 once a DESCRIBE that ANSWERED shows the
 * column, and is lowered to 0 only by a DESCRIBE that answered and did not show
 * it. One that did not answer (an error, no column list) leaves the option as it
 * was: a 0 written then would close test visits over a hiccup, and a 1 written
 * then would open them over a guess. ZSCH_PV_Test::ready() reads the option,
 * never the version. record_column() is asked again by zsch_maybe_upgrade() on a
 * later request while the option is not 1.
 *
 * Registered in zsch_activate(), zsch_maybe_upgrade() and
 * ZSCH_Appointments::migrate_once(); its columns are listed in
 * zsch_tables_exist() so an update made by overwriting the folder self-heals.
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Migrate_1_11_0 {

	/** The same name as ZSCH_PV_Test::COL_OPTION (this file runs before the classes are loaded). */
	const OPTION = 'zsch_pv_test_col';

	public static function run() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;

		/* Byte-compatible with migrate-1.10.0's statement apart from the two added
		 * columns and the added key. Keep it that way: dbDelta diffs this against
		 * the live table, and a cosmetic difference makes it "fix" a correct
		 * column on every run. The columns are last, where dbDelta's ALTER puts
		 * them on an existing table, so a new install and an upgraded one have the
		 * same column order. */
		dbDelta( "CREATE TABLE {$p}zsch_appointments (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			owner_user_id bigint(20) unsigned NOT NULL,
			calendar_scope varchar(16) NOT NULL DEFAULT 'personal',
			title varchar(255) NOT NULL DEFAULT '',
			body text NULL,
			location varchar(255) NOT NULL DEFAULT '',
			start_utc datetime NOT NULL,
			end_utc datetime NOT NULL,
			duration varchar(32) NOT NULL DEFAULT '',
			is_all_day tinyint(1) NOT NULL DEFAULT 0,
			time_zone varchar(64) NOT NULL DEFAULT 'UTC',
			status varchar(16) NOT NULL DEFAULT 'confirmed',
			busy_status varchar(16) NOT NULL DEFAULT 'busy',
			color varchar(16) NOT NULL DEFAULT '',
			attendees text NULL,
			client_request_id varchar(64) DEFAULT NULL,
			uid varchar(191) DEFAULT NULL,
			sequence int(10) unsigned NOT NULL DEFAULT 0,
			job_id varchar(64) DEFAULT NULL,
			rrule varchar(512) NOT NULL DEFAULT '',
			rdate text NULL,
			exdate text NULL,
			recurrence_id varchar(32) NOT NULL DEFAULT '',
			series_uid varchar(191) DEFAULT NULL,
			related_to varchar(191) DEFAULT NULL,
			series_until_utc datetime DEFAULT NULL,
			override_key char(32) DEFAULT NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_modified datetime DEFAULT NULL,
			deleted_at datetime DEFAULT NULL,
			visit_kind varchar(16) NOT NULL DEFAULT '',
			pv_test bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_zsch_idem (owner_user_id, client_request_id),
			UNIQUE KEY idx_zsch_uid (uid),
			UNIQUE KEY idx_zsch_override (override_key),
			KEY idx_owner_start (owner_user_id, start_utc),
			KEY idx_scope_start (calendar_scope, start_utc),
			KEY idx_zsch_job (job_id),
			KEY idx_zsch_series (series_uid),
			KEY idx_zsch_live_series (rrule(8), series_until_utc),
			KEY idx_deleted (deleted_at),
			KEY idx_zsch_pv_test (pv_test)
		) {$charset};" );

		self::record_column();
	}

	/**
	 * Write the option from a DESCRIBE, when the DESCRIBE answered: 1 with the
	 * column, 0 without. Not answered: the option is left as it was.
	 *
	 * @return bool|null what the DESCRIBE said, or null when it did not answer
	 */
	public static function record_column() {
		$seen = self::column_seen();
		if ( null === $seen ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Zorderz Scheduler: could not tell whether pv_test is on the appointments table; asked again on a later request.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			return null;
		}
		$now = $seen ? 1 : 0;
		if ( (int) get_option( self::OPTION, -1 ) !== $now ) {
			update_option( self::OPTION, $now, true );
		}
		return $seen;
	}

	/** Does a DESCRIBE of the appointments table that answered show pv_test? null when it did not answer. */
	private static function column_seen() {
		global $wpdb;
		$table            = $wpdb->prefix . 'zsch_appointments';
		$wpdb->last_error = '';
		$cols             = $wpdb->get_col( 'DESCRIBE `' . str_replace( '`', '', $table ) . '`', 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- the table name is $wpdb->prefix plus a fixed name; DESCRIBE takes no placeholder
		if ( ! is_array( $cols ) || empty( $cols ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return in_array( 'pv_test', array_map( 'strval', $cols ), true );
	}
}
