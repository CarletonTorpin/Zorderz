<?php
/**
 * ZJOB_Job_History — what happened to a job, as the opened job tells it: one line each, oldest first.
 *
 * WRITTEN where the change is logged (ZJOB_Jobs::audit()): write() turns the logged change into the sentence a person
 * reads and keeps it in the job's own history (ZJOB_Events), as it was said at the time. Photos, appointments, notes and
 * the shop's part write their own lines there. A sentence names no customer; an access code in a reason is cut.
 *
 * READ by the opened job: lines_of(). A job from before its history was kept has lines too: they are read from the times
 * the job itself keeps (made, scheduled, on the way, finished, closed) and from the activity log, never written anew, and
 * each only where the history has no line of that kind.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Job_History {

	const MAX = 200;

	/** A name for a sentence; somebody whose account is gone is still somebody. */
	private static function person( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? (string) $u->display_name : __( 'someone who left', 'zorderz' );
	}

	private static function when( string $utc ): string {
		return class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::when_words( $utc ) : $utc;
	}

	/** A person's own words in a sentence: one line, without an access code, at most 160 characters. */
	private static function said( $words ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', is_scalar( $words ) ? (string) $words : '' ) );
		$s = class_exists( 'ZJOB_Sealed' ) ? (string) ZJOB_Sealed::cut( $s ) : $s;
		return function_exists( 'mb_strlen' ) && mb_strlen( $s, 'UTF-8' ) > 160 ? rtrim( mb_substr( $s, 0, 159, 'UTF-8' ) ) . '…' : $s;
	}

	/** "3 photos, location verified" for a finished part. */
	private static function proof( int $photos, bool $verified ): string {
		/* translators: %d: how many photos */
		$n = $photos > 0 ? sprintf( _n( '%d photo', '%d photos', $photos, 'zorderz' ), $photos ) : __( 'without a photo', 'zorderz' );
		return $n . ', ' . ( $verified ? __( 'location verified', 'zorderz' ) : __( 'location not verified', 'zorderz' ) );
	}

	/** The sentence for a change as it is logged, or '' for one that says nothing about this job. */
	public static function words( string $action, array $c ): string {
		switch ( $action ) {
			case 'job_created':
				/* translators: %s: a person */
				return ZJOB_Jobs::solo() ? __( 'Job made.', 'zorderz' ) : sprintf( __( 'Job made and given to %s.', 'zorderz' ), self::person( (int) ( $c['assignee'] ?? 0 ) ) );
			case 'job_reassigned':
				/* translators: %s: a person */
				return sprintf( __( 'Given to %s.', 'zorderz' ), self::person( (int) ( $c['new_assignee'] ?? 0 ) ) );
			case 'job_status':
				$said = array(
					'open'        => __( 'Opened again.', 'zorderz' ),
					'in_progress' => __( 'Started.', 'zorderz' ),
					'done'        => __( 'Marked done, without the finish of whoever did the work.', 'zorderz' ),
					'cancelled'   => __( 'Cancelled.', 'zorderz' ),
				);
				return $said[ (string) ( $c['status'] ?? '' ) ] ?? '';
			case 'job_eta':
				if ( 'running_late' === ( $c['eta'] ?? '' ) ) {
					return __( 'Running late.', 'zorderz' );
				}
				return empty( $c['started'] ) ? __( 'On the way.', 'zorderz' ) : __( 'On the way. The job has started.', 'zorderz' );
			case 'job_scheduled':
				$when = self::when( (string) ( $c['start_utc'] ?? '' ) );
				/* translators: %s: a day and time */
				return '' !== $when ? sprintf( __( 'Scheduled for %s.', 'zorderz' ), $when ) : __( 'Scheduled.', 'zorderz' );
			case 'job_unscheduled':
				return __( 'Taken off the calendar. It waits for a time again.', 'zorderz' );
			case 'job_worker_complete':
				/* translators: %s: such as "3 photos, location verified" */
				return sprintf( __( 'Marked their part complete: %s.', 'zorderz' ), self::proof( count( (array) ( $c['media_ids'] ?? array() ) ), ! empty( $c['verified'] ) ) );
			case 'job_finish_undone':
				return __( 'Took back that it was finished.', 'zorderz' );
			case 'job_closed':
				return __( 'Signed off and closed.', 'zorderz' );
			case 'job_auto_closed':
				/* translators: %d: days */
				return sprintf( _n( 'Closed by itself: nobody signed it off in %d day.', 'Closed by itself: nobody signed it off in %d days.', ZJOB_Jobs::close_max_days(), 'zorderz' ), ZJOB_Jobs::close_max_days() );
			case 'job_self_attested':
				/* translators: %s: what the person wrote */
				return sprintf( __( 'Closed without a second person, with this statement: "%s"', 'zorderz' ), self::said( $c['reason'] ?? '' ) );
			case 'job_close_extended':
				$days = (int) ( $c['days'] ?? 0 );
				/* translators: 1: days, 2: the reason the person wrote */
				return sprintf( _n( '%1$d more day to sign it off. Reason: %2$s', '%1$d more days to sign it off. Reason: %2$s', $days, 'zorderz' ), $days, self::said( $c['reason'] ?? '' ) );
		}
		return '';
	}

	/** Keep one line for a logged change. Never breaks the change. @return int the line, or 0 */
	public static function write( int $actor_id, string $action, array $context ): int {
		$job = (int) ( $context['job_id'] ?? 0 );
		if ( $job <= 0 || ! class_exists( 'ZJOB_Events' ) ) {
			return 0;
		}
		try {
			$words = self::words( $action, $context );
			return '' === $words ? 0 : ZJOB_Events::record( $job, $action, array( 'summary' => $words, 'actor_id' => $actor_id, 'context' => $context ) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: a history line for job ' . $job . ' was not written (' . get_class( $e ) . ').' );
			return 0;
		}
	}

	/* ── reading ────────────────────────────────────────────────────────────────────────────────────────── */

	/** A stored moment as a unix time: $site, one kept on the site's clock, as events and notes are; else UTC. 0 for none. */
	public static function ts( $at, bool $site ): int {
		$at = (string) $at;
		if ( '' === $at || 0 === strpos( $at, '0000-00-00' ) ) {
			return 0;
		}
		try {
			return ( new DateTimeImmutable( $at, $site && function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * What the job's own times say: { type, at (unix), by, words }, for the kinds the history has no line of.
	 *
	 * @param array<string,bool> $has the kinds of line the history holds
	 */
	public static function from_times( array $job, array $has ): array {
		$out  = array();
		$doer = (int) ( $job['assigned_user_id'] ?? 0 );
		$add  = static function ( array $kinds, string $type, $at, int $by, array $context ) use ( &$out, $has ) {
			$t = self::ts( $at, false );
			if ( $t && ! array_intersect_key( $has, array_flip( $kinds ) ) ) {
				$out[] = array( 'type' => $type, 'at' => $t, 'by' => $by, 'words' => self::words( $type, $context ) );
			}
		};
		$add( array( 'job_created' ), 'job_created', $job['created_at'] ?? '', (int) ( $job['created_by'] ?? 0 ), array( 'assignee' => $doer ) );
		if ( '' !== (string) ( $job['scheduled_start_utc'] ?? '' ) ) {
			$add( array( 'job_scheduled' ), 'job_scheduled', $job['scheduled_at'] ?? '', (int) ( $job['scheduled_by'] ?? 0 ), array( 'start_utc' => (string) $job['scheduled_start_utc'] ) );
		}
		$late = 'running_late' === (string) ( $job['eta_status'] ?? '' );
		if ( ! $late || '' === (string) ( $job['started_at'] ?? '' ) || (string) $job['started_at'] !== (string) ( $job['eta_at'] ?? '' ) ) {
			$add( array( 'job_eta' ), 'job_eta', $job['started_at'] ?? '', $doer, array( 'eta' => 'on_my_way', 'started' => true ) );
		}
		if ( $late ) {
			$add( array( 'job_eta' ), 'job_eta', $job['eta_at'] ?? '', $doer, array( 'eta' => 'running_late' ) );
		}
		$add( array( 'job_worker_complete' ), 'job_worker_complete', $job['worker_done_at'] ?? '', $doer, array( 'media_ids' => array_filter( (array) json_decode( (string) ( $job['finish_media_ids'] ?? '' ), true ) ), 'verified' => 1 === (int) ( $job['finish_verified'] ?? 0 ) ) );
		if ( 'done' === (string) ( $job['status'] ?? '' ) ) {
			$how  = (string) ( $job['assurance_level'] ?? '' );
			$type = 0 === strpos( $how, 'single_party_attested' ) ? 'job_self_attested' : ( 0 === strpos( $how, 'system_auto' ) || 0 === (int) ( $job['closed_by'] ?? 0 ) ? 'job_auto_closed' : ( 'manager_marked' === $how ? 'job_status' : 'job_closed' ) );
			$add( array( 'job_closed', 'job_auto_closed', 'job_self_attested', 'job_done' ), $type, $job['closed_at'] ?? '', (int) ( $job['closed_by'] ?? 0 ), array( 'status' => 'done', 'reason' => (string) ( $job['attestation_reason'] ?? '' ) ) );
		}
		return $out;
	}

	/** What only the activity log knows of an older job: that it was given to somebody else, was moved on, or got more time. */
	private static function from_log( int $job ): array {
		global $wpdb;
		if ( ! class_exists( 'ZJOB_User_Log' ) || ! isset( $wpdb ) ) {
			return array();
		}
		$like = '%' . $wpdb->esc_like( '"job_id":' . $job ) . '%';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, action, meta, created_at FROM ' . ZJOB_User_Log::table() . " WHERE app_id = %s AND action IN ('job_reassigned','job_close_extended','job_status') AND meta LIKE %s ORDER BY id ASC LIMIT 100", 'jobs', $like ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$c = json_decode( (string) $r['meta'], true );
			$t = self::ts( $r['created_at'], false );
			if ( ! is_array( $c ) || $job !== (int) ( $c['job_id'] ?? 0 ) || ! $t || ( 'job_status' === $r['action'] && 'done' === ( $c['status'] ?? '' ) ) ) {
				continue; // 12 is in 120 too; a close stands in the job's own times
			}
			$words = self::words( (string) $r['action'], $c );
			if ( '' !== $words ) {
				$out[] = array( 'type' => (string) $r['action'], 'at' => $t, 'by' => (int) $r['user_id'], 'words' => $words );
			}
		}
		return $out;
	}

	/**
	 * A job's history for the page: { words, by, when }, oldest first, the newest MAX of them. The caller has asked whether
	 * this person may open the job.
	 */
	public static function lines_of( array $job ): array {
		$id   = (int) ( $job['id'] ?? 0 );
		$rows = $id > 0 && class_exists( 'ZJOB_Events' ) ? ZJOB_Events::for_job( $id, array( 'limit' => self::MAX, 'order' => 'DESC' ) ) : array();
		$all  = array();
		$has  = array();
		foreach ( array_reverse( $rows ) as $i => $r ) {
			$type         = (string) $r['event_type'];
			$has[ $type ] = true;
			if ( 'job_status' === $type && 'done' === ( $r['context']['status'] ?? '' ) ) {
				$has['job_done'] = true;
			}
			$all[] = array( 'type' => $type, 'at' => self::ts( $r['created_at'], true ), 'by' => (int) $r['actor_id'], 'words' => (string) $r['summary'] );
		}
		if ( count( $rows ) < self::MAX ) {
			$old = self::from_times( $job, $has );
			$all = array_merge( $old, empty( $has['job_created'] ) ? self::from_log( $id ) : array(), $all );
		}
		// A time set in Jobs moves the appointment, and the calendar says so as well: said once, by whoever did it.
		$own = array();
		foreach ( $all as $l ) {
			if ( 'job_scheduled' === $l['type'] || 'job_unscheduled' === $l['type'] ) {
				$own[] = $l['at'];
			}
		}
		$all = array_filter( $all, static function ( $l ) use ( $own ) {
			return ! in_array( $l['type'], array( 'job_schedule_synced', 'job_schedule_cleared' ), true ) || ! array_filter( $own, static function ( $at ) use ( $l ) {
				return abs( $at - $l['at'] ) <= 5;
			} );
		} );
		$n = 0;
		foreach ( $all as &$l ) {
			$l['n'] = $n++;
		}
		unset( $l );
		usort( $all, static function ( $a, $b ) {
			return $a['at'] <=> $b['at'] ?: $a['n'] <=> $b['n'];
		} );
		return array_map( static function ( $l ) {
			return array(
				'type'  => $l['type'],
				'words' => $l['words'],
				'by'    => $l['by'] > 0 ? self::person( $l['by'] ) : __( 'By itself', 'zorderz' ),
				'when'  => $l['at'] ? self::when_said( $l['at'] ) : '',
			);
		}, array_slice( $all, -self::MAX ) );
	}

	/** A moment in words, with its year when that is not this one: "Fri Nov 27, 2 PM", "Fri Nov 27 2025, 2 PM". */
	public static function when_said( int $ts ): string {
		$words = self::when( gmdate( 'Y-m-d H:i:s', $ts ) );
		$year  = function_exists( 'wp_date' ) ? (string) wp_date( 'Y', $ts ) : gmdate( 'Y', $ts );
		$this_ = function_exists( 'wp_date' ) ? (string) wp_date( 'Y' ) : gmdate( 'Y' );
		return $year === $this_ ? $words : ( false !== strpos( $words, ',' ) ? (string) preg_replace( '/,/', ' ' . $year . ',', $words, 1 ) : $words . ' ' . $year );
	}
}
