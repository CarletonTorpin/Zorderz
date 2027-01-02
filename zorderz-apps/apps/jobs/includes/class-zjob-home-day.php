<?php
/**
 * ZJOB_Home_Day: what Jobs says on the day at the top of the home screen (the theme's ZDZ_Home_Start), for the person who
 * looks at it: their own jobs.
 *
 *   visits   the jobs that have a time and are not done, with the address, the phone, and "Start", then "Finish"
 *   notes    the jobs whose time has gone by and are not finished, and the ones that have no time yet: one of them opens where its
 *            time is set
 *
 * Nothing is written by looking. "Start" is the Jobs app's own request, asked again on the server like any other press.
 *
 * It also tells Estimates which estimates work was begun on and which are finished (work_begun(), work_done()), and sets the
 * one rule that is different for somebody who said "Just me": a finish photo is welcome, not required.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Home_Day {

	/** How much of the work is said on one line. */
	const WHAT_MAX = 110;

	public static function init(): void {
		add_filter( 'zdz_home_day', array( __CLASS__, 'say' ), 10, 3 );
		add_filter( 'zdz_home_has_work', array( __CLASS__, 'has_work' ) );
		add_filter( 'zest_work_begun', array( __CLASS__, 'work_begun' ), 10, 2 );
		add_filter( 'zest_work_done', array( __CLASS__, 'work_done' ) );
		add_action( 'zdz_home_chosen', array( __CLASS__, 'chosen' ) );
	}

	/** Is there a job here at all? */
	public static function has_work( $has = false ): bool {
		if ( $has ) {
			return true;
		}
		global $wpdb;
		return (bool) $wpdb->get_var( 'SELECT id FROM ' . ZJOB_DB::table() . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
	}

	/** Set while the 0 in "Photos a finish needs" is "Just me"'s and nobody else's. */
	const PHOTOS_OFF = 'zjob_photos_off_alone';

	/**
	 * "Just me" on the home screen: nobody asks to see a photo of the work. A number the business chose stays. With a team the
	 * rule is as Zorderz ships it again, because then somebody signs the work off.
	 */
	public static function chosen( $who ): void {
		$rules = get_option( ZJOB_Rules::OPTION, array() );
		$rules = is_array( $rules ) ? $rules : array();
		if ( 'alone' === $who && ! isset( $rules['finish_photos'] ) ) {
			update_option( ZJOB_Rules::OPTION, array( 'finish_photos' => 0 ) + $rules );
			update_option( self::PHOTOS_OFF, '1', false );
		} elseif ( 'team' === $who && '1' === (string) get_option( self::PHOTOS_OFF, '' ) ) {
			if ( isset( $rules['finish_photos'] ) && 0 === (int) $rules['finish_photos'] ) {
				unset( $rules['finish_photos'] );
				update_option( ZJOB_Rules::OPTION, $rules );
			}
			delete_option( self::PHOTOS_OFF );
		}
	}

	/** Filter zest_work_done: the estimates whose jobs are all done, the newest 100. */
	public static function work_done( $done ): array {
		global $wpdb;
		$rows = $wpdb->get_col( 'SELECT estimate_id FROM ' . ZJOB_DB::table() . " WHERE estimate_id > 0 AND status <> 'cancelled' GROUP BY estimate_id HAVING SUM( CASE WHEN status = 'done' THEN 0 ELSE 1 END ) = 0 ORDER BY estimate_id DESC LIMIT 100" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		return array_merge( (array) $done, array_map( 'intval', (array) $rows ) );
	}

	/** Filter zest_work_begun: which of these estimates have a job that was not cancelled. */
	public static function work_begun( $begun, $ids = array() ): array {
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( ! $ids ) {
			return (array) $begun;
		}
		global $wpdb;
		$rows = $wpdb->get_col( 'SELECT DISTINCT estimate_id FROM ' . ZJOB_DB::table() . " WHERE status <> 'cancelled' AND estimate_id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app and int-cast ids
		return array_merge( (array) $begun, array_map( 'intval', (array) $rows ) );
	}

	/** Filter zdz_home_day. */
	public static function say( $day, $uid = 0, $now = 0 ) {
		$uid = (int) $uid;
		if ( ! is_array( $day ) || $uid <= 0 || ! ZDZ_Plugin_API::get_instance()->user_can_access_app( $uid, defined( 'ZJOB_APP_ID' ) ? ZJOB_APP_ID : 'jobs' ) || ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) ) {
			return $day;
		}
		$mine = array_filter( ZJOB_Jobs::list_for( $uid ), static function ( $r ) use ( $uid ) { return (int) $r['assigned_user_id'] === $uid; } );
		$got  = self::parts( $mine, (int) $now > 0 ? (int) $now : time() );
		$day['over'] = array_merge( (array) ( $day['over'] ?? array() ), $got['over'] );
		foreach ( $got['visits'] as $v ) {
			$pid = self::project_of( (int) $v['estimate_id'] );
			unset( $v['estimate_id'] );
			$v['open'] = '' !== $pid ? array( 'project_id' => $pid ) : array( 'job' => (int) $v['job'] );
			if ( empty( $v['started'] ) ) {
				$v['act'] = array(
					'label'  => __( 'Start', 'zorderz' ),
					'did'    => 'zjob_started',   // the event that says so on the page
					'action' => 'zjob_set_status',
					'data'   => array( 'nonce' => wp_create_nonce( ZJOB_NONCE ), 'id' => (int) $v['job'], 'status' => 'in_progress', 'expected' => 'open' ),
				);
			} else {
				$v['then'] = array( 'label' => __( 'Finish', 'zorderz' ), 'open' => array_filter( array( 'project_id' => $pid, 'bucket' => 'present', 'finish' => (int) $v['job'] ) ) );   // Jobs asks for the photo
			}
			$day['visits'][] = $v;
		}
		$alone = ZJOB_Book::on( $uid );   // one person knows their customers by name
		if ( $got['late'] > 0 ) {
			$who            = $alone && 1 === $got['late'] ? $got['overdue'] : array();
			$day['notes'][] = array(
				'key'   => 'late',
				/* translators: %d: how many jobs */
				'text'  => $who && '' !== $who['name'] ? sprintf( /* translators: %s: a customer's name */ __( 'The visit for %s is past its time. Finish it, or pick another day', 'zorderz' ), $who['name'] ) : sprintf( _n( '%d job is past its time. Finish it, or give it a new one', '%d jobs are past their time. Finish them, or give them a new one', $got['late'], 'zorderz' ), $got['late'] ),
				'app'   => 'jobs',
				'open'  => $who ? array( 'job' => $who['job'] ) : array( 'bucket' => 'present' ),
				'order' => 5,
			);
		}
		if ( $got['no_time'] > 0 ) {
			$one            = 1 === $got['no_time'] ? $got['untimed'] : array();
			$day['notes'][] = array(
				'key'   => 'no_time',
				/* translators: %d: how many jobs */
				'text'  => $alone && $one && '' !== $one['name'] ? sprintf( /* translators: %s: a customer's name */ __( 'The job for %s has no day yet', 'zorderz' ), $one['name'] ) : sprintf( _n( '%d job has no time yet', '%d jobs have no time yet', $got['no_time'], 'zorderz' ), $got['no_time'] ),
				'app'   => 'jobs',
				'open'  => array_filter( array( 'bucket' => 'present', 'project_id' => $one ? self::project_of( $one['estimate_id'] ) : '', 'set_time' => $one['job'] ?? 0 ) ),
				'order' => 10,
			);
		}
		return $day;
	}

	/**
	 * One person's jobs as the day shows them: { visits, late, overdue (the first of those: { job, name }), no_time, untimed (the first of those: { job, estimate_id, name }), over }. Two jobs on one visit (two lines of one
	 * estimate done together) are one visit. over: the visits whose jobs are all finished or cancelled, before their time was
	 * up: they stay on the calendar, and are not what comes next. One that was started without a time is what is being done
	 * now, for half a day like any other. PURE.
	 *
	 * @param array[] $rows the app's rows
	 */
	public static function parts( array $rows, int $now ): array {
		$out  = array( 'visits' => array(), 'late' => 0, 'overdue' => array(), 'no_time' => 0, 'untimed' => array() );
		$over = array();
		foreach ( $rows as $r ) {
			$st   = (string) ( $r['status'] ?? '' );
			$name = trim( (string) ( $r['customer_name'] ?? '' ) );
			$name = '' !== $name ? $name : trim( (string) ( $r['customer_business'] ?? '' ) );
			if ( 'open' !== $st && 'in_progress' !== $st ) {
				if ( (int) ( $r['scheduled_appt_id'] ?? 0 ) > 0 ) {
					$over[] = 'appt:' . (int) $r['scheduled_appt_id'];
				}
				continue;
			}
			$at      = self::utc( $r['scheduled_start_utc'] ?? '' );
			$started = 'in_progress' === $st;
			if ( 0 === $at && $started ) {
				$at = self::utc( $r['started_at'] ?? '' );
				$at = $at > 0 ? $at : self::utc( $r['updated_at'] ?? '' );
			}
			if ( 0 === $at ) {
				++$out['no_time'];
				$out['untimed'] = $out['untimed'] ? $out['untimed'] : array( 'job' => (int) ( $r['id'] ?? 0 ), 'estimate_id' => (int) ( $r['estimate_id'] ?? 0 ), 'name' => $name );
				continue;
			}
			$end = max( $at, self::utc( $r['scheduled_end_utc'] ?? '' ) );
			if ( $end <= $now && ! ( $started && $now - $end < 12 * 3600 ) ) {
				++$out['late'];
				$out['overdue'] = $out['overdue'] ? $out['overdue'] : array( 'job' => (int) ( $r['id'] ?? 0 ), 'name' => $name );
				continue;
			}
			$appt = (int) ( $r['scheduled_appt_id'] ?? 0 );
			$key  = $appt > 0 ? 'appt:' . $appt : 'job:' . (int) $r['id'];
			$what = self::what( (string) ( $r['notes'] ?? '' ) );
			if ( isset( $out['visits'][ $key ] ) ) {
				$out['visits'][ $key ]['what']    = self::clip( implode( ' · ', array_filter( array( $out['visits'][ $key ]['what'], $what ) ) ) );
				$out['visits'][ $key ]['started'] = $out['visits'][ $key ]['started'] || $started;
				continue;
			}
			$out['visits'][ $key ] = array(
				'key'         => $key,
				'job'         => (int) $r['id'],
				'estimate_id' => (int) ( $r['estimate_id'] ?? 0 ),
				'at'          => $at,
				'end'         => $end,
				'name'        => $name,
				'what'        => $what,
				'address'     => trim( (string) ( $r['customer_address'] ?? '' ) ),
				'phone'       => trim( (string) ( $r['customer_phone'] ?? '' ) ),
				'app'         => 'jobs',
				'started'     => $started,
			);
		}
		$out['over']   = array_values( array_diff( array_unique( $over ), array_keys( $out['visits'] ) ) );
		$out['visits'] = array_values( $out['visits'] );
		return $out;
	}

	/** The work in one line, out of a job's notes: its lines, without the sizes, the note for the job, and an email address. */
	public static function what( string $notes ): string {
		$say = array();
		foreach ( preg_split( '/\R/', $notes ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && ! preg_match( '/^(?:Size|Note|Email):/', $line ) ) {
				$say[] = $line;
			}
		}
		return self::clip( implode( ' · ', $say ) );
	}

	private static function clip( string $s ): string {
		return mb_strlen( $s ) > self::WHAT_MAX ? rtrim( mb_substr( $s, 0, self::WHAT_MAX - 1 ), " ,.;" ) . '…' : $s;
	}

	private static function utc( $v ): int {
		$v = (string) $v;
		return preg_match( '/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d/', $v ) ? (int) strtotime( $v . ' UTC' ) : 0;
	}

	/** The Project of an estimate, so the visit opens on its own jobs; '' when it has none. */
	public static function project_of( int $estimate_id ): string {
		try {
			return $estimate_id > 0 && class_exists( 'Zdz_Flow_Refs' ) && class_exists( 'Zjob_Project' )
				? (string) Zdz_Flow_Refs::get( 'estimate', Zjob_Project::entity_for( 'estimate' ), (string) $estimate_id ) : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
