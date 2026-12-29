<?php
/**
 * Personal records: each person's all-time bests (RECORD_TYPES). About work done, never about money.
 *
 * An app that finishes something for a person says so with an action, and the count of the month or week is held
 * against their best:
 *   zdz_estimate_created, zdz_job_completed, zdz_client_created, zdz_survey_completed ( $user_id, $meta )
 * $meta may carry the count (`month_count` or `week_count`); without it the count is kept here. A daily task works out
 * the longest run of active days from the filter `zdz_user_active_dates`. GET /zorderz/v1/user-records reads them.
 *
 * Two events at the same moment make one row with the larger value: the write is one statement
 * (ON DUPLICATE KEY UPDATE with GREATEST).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Personal_Records {

	const RECORD_TYPES = array(
		'most_jobs_in_week',          // Most jobs completed in a single week
		'most_estimates_in_month',    // Most estimates created in one month
		'most_new_clients_in_month',  // Most new clients acquired in one month
		'longest_activity_streak',    // Longest consecutive days with activity
		'most_surveys_in_month',      // Most customer surveys completed in a month
	);

	public static function init(): void {
		add_action( 'zdz_estimate_created', array( __CLASS__, 'on_estimate_created' ), 10, 2 );
		add_action( 'zdz_job_completed', array( __CLASS__, 'on_job_completed' ), 10, 2 );
		add_action( 'zdz_client_created', array( __CLASS__, 'on_client_created' ), 10, 2 );
		add_action( 'zdz_survey_completed', array( __CLASS__, 'on_survey_completed' ), 10, 2 );
		add_action( 'zdz_personal_records_streak_tick', array( __CLASS__, 'recompute_all_streaks' ) );
		add_action( 'init', array( __CLASS__, 'schedule_streak_cron' ) );
	}

	public static function schedule_streak_cron(): void {
		if ( ! wp_next_scheduled( 'zdz_personal_records_streak_tick' ) ) {
			wp_schedule_event( strtotime( 'tomorrow 3:00am' ), 'daily', 'zdz_personal_records_streak_tick' );
		}
	}

	/* ── Race-safe UPSERT ────────────────────────────────────── */

	public static function try_record( int $user_id, string $record_type, float $value, ?string $achieved_at = null, array $context = array() ): void {
		if ( $user_id <= 0 || '' === $record_type || ! in_array( $record_type, self::RECORD_TYPES, true ) ) {
			return;
		}
		global $wpdb;
		$t = $wpdb->prefix . 'zdz_personal_records';

		$achieved_at  = $achieved_at ?: current_time( 'mysql', true );
		$context_json = wp_json_encode( $context );

		$sql = $wpdb->prepare(
			"INSERT INTO {$t} (user_id, record_type, record_value, achieved_at, context_json)
			 VALUES (%d, %s, %f, %s, %s)
			 ON DUPLICATE KEY UPDATE
			   achieved_at = IF(VALUES(record_value) > record_value, VALUES(achieved_at), achieved_at),
			   context_json = IF(VALUES(record_value) > record_value, VALUES(context_json), context_json),
			   record_value = GREATEST(record_value, VALUES(record_value))",
			$user_id, $record_type, $value, $achieved_at, $context_json
		);
		$wpdb->query( $sql );
	}

	public static function get_records_for_user( int $user_id ): array {
		global $wpdb;
		$t = $wpdb->prefix . 'zdz_personal_records';
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE user_id = %d", $user_id ),
			ARRAY_A
		) ?: array();
		$by_type = array();
		foreach ( $rows as $r ) { $by_type[ $r['record_type'] ] = $r; }
		return $by_type;
	}

	/* ── Event listeners: count the person's work in the current period, and offer it as a new best ── */

	/**
	 * An estimate was made.
	 * Counts the estimates this person made this calendar month: each once, however often it was saved (rows of one estimate
	 * share its id in the billing system), and none that was read in from a finished paper.
	 */
	public static function on_estimate_created( $user_id, $meta = array() ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) { return; }

		// The count the app passed, else this month's rows in the Estimates app's own table.
		$count = isset( $meta['month_count'] ) ? (int) $meta['month_count'] : null;
		if ( null === $count ) {
			global $wpdb;
			$table = $wpdb->prefix . 'zest_estimates';
			if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table ) {
				$real  = is_callable( array( 'ZEST_Privacy_View', 'real_sql' ) ) ? ZEST_Privacy_View::real_sql() : ''; // a test estimate of a Privacy View account is nobody's work
				$count = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(DISTINCT CASE WHEN billing_doc_id = '' THEN CONCAT('row ', id) ELSE billing_doc_id END) FROM {$table} WHERE created_by = %d AND created_at >= %s AND doc_type = 'estimate' AND status <> 'imported'{$real}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix plus a fixed name, $real one of the Estimates app's two fixed texts
					$user_id,
					current_time( 'Y-m-01 00:00:00' )   // created_at is the site's time
				) );
			}
		}
		if ( $count && $count > 0 ) {
			self::try_record( $user_id, 'most_estimates_in_month', (float) $count, current_time( 'mysql', true ), [
				'month' => current_time( 'Y-m' ),
				'trigger' => 'estimate_created',
			] );
		}
	}

	/**
	 * A job was finished. Counts jobs this week.
	 */
	public static function on_job_completed( $user_id, $meta = array() ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) { return; }

		$count = isset( $meta['week_count'] ) ? (int) $meta['week_count'] : null;
		if ( null === $count ) {
			// An app that knows the week's count passes it in $meta; without it the events themselves are counted.
			$week_key = 'zdz_pr_jobs_' . $user_id . '_' . current_time( 'oW' );
			$count = (int) get_transient( $week_key ) + 1;
			set_transient( $week_key, $count, 8 * DAY_IN_SECONDS );
		}
		if ( $count > 0 ) {
			self::try_record( $user_id, 'most_jobs_in_week', (float) $count, current_time( 'mysql', true ), [
				'week' => current_time( 'oW' ),
				'trigger' => 'job_completed',
			] );
		}
	}

	/**
	 * A new client was made in the billing system.
	 * Counts new clients this calendar month.
	 */
	public static function on_client_created( $user_id, $meta = array() ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) { return; }

		$count = isset( $meta['month_count'] ) ? (int) $meta['month_count'] : null;
		if ( null === $count ) {
			$month_key = 'zdz_pr_clients_' . $user_id . '_' . current_time( 'Ym' );
			$count = (int) get_transient( $month_key ) + 1;
			set_transient( $month_key, $count, 32 * DAY_IN_SECONDS );
		}
		if ( $count > 0 ) {
			self::try_record( $user_id, 'most_new_clients_in_month', (float) $count, current_time( 'mysql', true ), [
				'month' => current_time( 'Y-m' ),
				'trigger' => 'client_created',
			] );
		}
	}

	/**
	 * A survey was answered.
	 * Counts surveys completed this calendar month for the assigned user.
	 */
	public static function on_survey_completed( $user_id, $meta = array() ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) { return; }

		$count = isset( $meta['month_count'] ) ? (int) $meta['month_count'] : null;
		if ( null === $count ) {
			$month_key = 'zdz_pr_surveys_' . $user_id . '_' . current_time( 'Ym' );
			$count = (int) get_transient( $month_key ) + 1;
			set_transient( $month_key, $count, 32 * DAY_IN_SECONDS );
		}
		if ( $count > 0 ) {
			self::try_record( $user_id, 'most_surveys_in_month', (float) $count, current_time( 'mysql', true ), [
				'month' => current_time( 'Y-m' ),
				'trigger' => 'survey_completed',
			] );
		}
	}

	/* ── Streak cron (daily, not per-event) ──────────────────── */

	public static function recompute_all_streaks(): void {
		// Everyone, a page of 100 at a time.
		$page = 1;
		do {
			$batch = get_users( array( 'fields' => 'ID', 'number' => 100, 'paged' => $page ) );
			foreach ( $batch as $uid ) {
				$days = apply_filters( 'zdz_user_active_dates', array(), (int) $uid );
				if ( empty( $days ) ) { continue; }
				$streak = self::longest_streak( $days );
				if ( $streak > 0 ) {
					self::try_record( (int) $uid, 'longest_activity_streak', (float) $streak );
				}
			}
			$page++;
		} while ( count( $batch ) === 100 );
	}

	public static function longest_streak( array $dates ): int {
		if ( empty( $dates ) ) { return 0; }
		sort( $dates );
		$longest = 1;
		$current = 1;
		$prev    = strtotime( $dates[0] );
		for ( $i = 1; $i < count( $dates ); $i++ ) {
			$cur = strtotime( $dates[ $i ] );
			if ( $cur === $prev + DAY_IN_SECONDS ) {
				$current++;
				if ( $current > $longest ) { $longest = $current; }
			} elseif ( $cur > $prev + DAY_IN_SECONDS ) {
				$current = 1;
			}
			$prev = $cur;
		}
		return $longest;
	}
}

add_action( 'plugins_loaded', array( 'ZDZ_Personal_Records', 'init' ) );
