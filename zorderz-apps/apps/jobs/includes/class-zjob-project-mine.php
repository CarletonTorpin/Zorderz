<?php
/**
 * ZJOB_Project_Mine — the ties that make a Project a person's own besides making it or working one of its jobs.
 *
 *   confirmed   they are confirmed on one of its steps (ZJOB_Project_People); the salesperson's is the strongest;
 *   a photo     they added a photo to it, or to one of its jobs;
 *   the visit   they are on an appointment linked to it, from VISIT_DAYS ago onward.
 *
 * Used where a rule asks "is this theirs?" and seeing it through a permission's reach is not enough: a photo shown only
 * where it is relevant (ZJOB_Photo_Relevance), the houses a person has worked at (ZJOB_Installs). It opens nothing by
 * itself: who may open a Project is Zjob_Project_Visibility's. Never the shared device; a tie that cannot be read is no
 * tie.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Project_Mine {

	const MAX_IDS    = 2000;
	const VISIT_DAYS = 120;

	/** @var array<int,array<string,string>> person => [ project id => 'seller' | 'step' | 'photo' | 'visit' ], this request */
	private static $kinds = array();

	/** @var bool|null is the Scheduler's table there? */
	private static $calendar = null;

	public static function flush_memo(): void {
		self::$kinds    = array();
		self::$calendar = null;
	}

	/** This person's tie to a Project: 'seller' (its confirmed salesperson), 'other' (any other tie here) or ''. */
	public static function tie( int $uid, string $project_id ): string {
		$k = self::kind( $uid, $project_id );
		return 'seller' === $k ? 'seller' : ( '' !== $k ? 'other' : '' );
	}

	/** The strongest tie itself: 'seller', 'step', 'photo', 'visit' or ''. */
	public static function kind( int $uid, string $project_id ): string {
		return '' !== $project_id ? (string) ( self::kinds( $uid )[ $project_id ] ?? '' ) : '';
	}

	/** Every Project this person has such a tie to: [ project id => true ]. */
	public static function tied_ids( int $uid ): array {
		return array_fill_keys( array_map( 'strval', array_keys( self::kinds( $uid ) ) ), true );
	}

	/** [ project id => the strongest tie ]. Read once a request. */
	private static function kinds( int $uid ): array {
		if ( $uid <= 0 || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) ) {
			return array();
		}
		if ( ! isset( self::$kinds[ $uid ] ) ) {
			$out = array();
			foreach ( array( 'visits', 'photos', 'steps' ) as $what ) { // the weakest first: a stronger one replaces it
				try {
					$out = array_replace( $out, self::$what( $uid ) );
				} catch ( \Throwable $e ) {
					error_log( 'Zorderz Jobs: a person\'s Projects could not be read (' . $what . ', ' . get_class( $e ) . ').' );
				}
			}
			unset( $out[''] );
			self::$kinds[ $uid ] = $out;
		}
		return self::$kinds[ $uid ];
	}

	/** Confirmed on a step. */
	private static function steps( int $uid ): array {
		global $wpdb;
		$out = array();
		if ( ! class_exists( 'ZJOB_Project_People' ) || ! ZJOB_Project_People::ready() ) {
			return $out;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the owning class's table; values are placeholders.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT project_id, role FROM ' . ZJOB_Project_People::table() . ' WHERE user_id = %d AND ended_at IS NULL LIMIT %d', $uid, self::MAX_IDS ), ARRAY_A ) as $r ) {
			$pid         = (string) $r['project_id'];
			$out[ $pid ] = 'seller' === (string) $r['role'] || 'seller' === ( $out[ $pid ] ?? '' ) ? 'seller' : 'step';
		}
		return $out;
	}

	/** Added a photo to it, or to one of its jobs (a photo only suggested for a job is nobody's word). */
	private static function photos( int $uid ): array {
		global $wpdb;
		$out = array();
		if ( class_exists( 'ZJOB_Project_Media' ) && ZJOB_Project_Media::ready() ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the owning class's table; values are placeholders.
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT project_id FROM ' . ZJOB_Project_Media::table() . ' WHERE added_by = %d AND removed_at IS NULL LIMIT %d', $uid, self::MAX_IDS ) ) as $p ) {
				$out[ (string) $p ] = 'photo';
			}
		}
		if ( class_exists( 'ZJOB_Media' ) && ZJOB_Media::ready() ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the owning class's table; values are placeholders.
			$jobs = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT job_id FROM ' . ZJOB_Media::table() . " WHERE added_by = %d AND detached_at IS NULL AND confidence = 'confirmed' LIMIT %d", $uid, self::MAX_IDS ) );
			foreach ( (array) Zjob_Project::of_jobs( array_map( 'intval', $jobs ) ) as $p ) {
				$out[ (string) $p ] = 'photo';
			}
		}
		return $out;
	}

	/** On an appointment linked to it, or to one of its live jobs. */
	private static function visits( int $uid ): array {
		global $wpdb;
		$t = $wpdb->prefix . 'zsch_appointments'; // the Scheduler's own table
		if ( null === self::$calendar ) {
			self::$calendar = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
		}
		if ( ! self::$calendar ) {
			return array();
		}
		$floor = gmdate( 'Y-m-d H:i:s', time() - self::VISIT_DAYS * 86400 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name; values are placeholders.
		$appts = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE owner_user_id = %d AND deleted_at IS NULL AND status <> 'cancelled' AND start_utc >= %s ORDER BY start_utc DESC LIMIT 500", $uid, $floor ) ) );
		if ( class_exists( 'ZSCH_Participants' ) && method_exists( 'ZSCH_Participants', 'appointment_ids_for_participant' ) ) {
			$on = array_slice( array_values( array_filter( array_map( 'intval', (array) ZSCH_Participants::appointment_ids_for_participant( $uid ) ) ) ), 0, 1000 );
			if ( $on ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- a fixed table name; whole numbers only.
				$appts = array_merge( $appts, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE id IN (" . implode( ',', $on ) . ") AND deleted_at IS NULL AND status <> 'cancelled' AND start_utc >= %s", $floor ) ) ) );
			}
		}
		$appts = array_values( array_unique( array_filter( $appts ) ) );
		if ( ! $appts ) {
			return array();
		}
		$out = array();
		foreach ( (array) Zjob_Project::ref_owners( 'appointment', $appts ) as $p ) {
			$out[ (string) $p ] = 'visit';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; whole numbers only.
		$jobs = (array) $wpdb->get_col( 'SELECT id FROM ' . ZJOB_DB::table() . ' WHERE scheduled_appt_id IN (' . implode( ',', $appts ) . ") AND status IN ('open','in_progress','pending_close')" );
		foreach ( (array) Zjob_Project::of_jobs( array_map( 'intval', $jobs ) ) as $p ) {
			$out[ (string) $p ] = 'visit';
		}
		return $out;
	}
}
