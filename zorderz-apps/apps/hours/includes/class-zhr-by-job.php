<?php
/**
 * ZHR_By_Job - the hours of somebody who works alone, written down by their own jobs: "Start" on a job starts the clock, "Finish"
 * stops it. Nobody has to think of it twice, and every job knows how long it took.
 *
 * It is asked for once, in the moment somebody starts their first job (assets/by-job.js), and it stands in Hours as a switch. A
 * clock that somebody started by hand is theirs: a job neither starts a second one nor stops it.
 *
 * Whoever forgets "Finish" finds one question on home, and after the next "Start": when did you finish? As everywhere in Hours a
 * finish is never made up. Until it is answered no second clock can run, so the jobs of that time are kept with their own start and
 * finish, and written down with the answer. Nothing of a day is lost by not answering at once. The button that answers also says
 * whether the job itself is done, or goes on: else it would stand there as begun, with no "Start" for the next day (event zjob_over).
 *
 *   actions zjob_work_started ( $job, $user, $label ), zjob_work_finished ( $job, $user ), zjob_work_left ( $job, $user )   Jobs says them
 *   filter  zjob_work_took ( 0, $job )   the minutes that were written down for a job
 *
 * @package Zorderz\Hours
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZHR_By_Job {

	const OPTION = 'zhr_by_job';   // '1' yes, '0' no, '' nobody was asked
	const WAITS  = 'zhr_by_job_waits';   // user meta: jobs that were done while an older clock was open: [ { job, at, end, label } ]

	public static function init(): void {
		add_action( 'zjob_work_started', array( __CLASS__, 'started' ), 10, 3 );
		add_action( 'zjob_work_finished', array( __CLASS__, 'finished' ), 10, 2 );
		add_action( 'zjob_work_left', array( __CLASS__, 'finished' ), 10, 2 );
		add_filter( 'zjob_work_took', array( __CLASS__, 'took' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 30 );
		add_filter( 'zdz_home_day', array( __CLASS__, 'say' ), 35, 2 );
	}

	/** Is this a place where a job can keep the hours: one person, with Jobs? */
	public static function may( int $uid ): bool {
		return $uid > 0 && class_exists( 'ZDZ_Home_Start' ) && ZDZ_Home_Start::alone() && class_exists( 'ZJOB_Jobs' ) && zhr_user_can_use( $uid );
	}

	public static function state(): string {
		$v = (string) get_option( self::OPTION, '' );
		return in_array( $v, array( '0', '1' ), true ) ? $v : '';
	}

	private static function ref( int $job ): string {
		return 'job:' . $job;
	}

	public static function started( $job, $uid, $label = '' ): void {
		$job = (int) $job;
		$uid = (int) $uid;
		if ( $job <= 0 || '1' !== self::state() || ! self::may( $uid ) ) {
			return;
		}
		$label = mb_substr( sanitize_text_field( (string) $label ), 0, 190 );
		if ( self::forgotten( $uid ) ) {
			$all   = self::waits( $uid );
			$all[] = array( 'job' => $job, 'at' => time(), 'end' => 0, 'label' => $label );
			update_user_meta( $uid, self::WAITS, array_slice( $all, -40 ) );
			return;
		}
		$run = ZHR_DB::running( $uid );
		if ( $run && 0 === strpos( (string) $run['source_ref'], 'job:' ) && self::ref( $job ) !== (string) $run['source_ref'] ) {
			ZHR_Clock::stop( $uid, time(), array( null, null, null ), 'clock_out', (string) $run['source_ref'] );   // the next job begins: the one before is over, whatever was pressed
		}
		ZHR_Clock::start( $uid, time(), 'timer', self::ref( $job ), array( null, null, null ), $label );
	}

	public static function finished( $job, $uid ): void {
		$job = (int) $job;
		$uid = (int) $uid;
		if ( $job <= 0 || ! self::may( $uid ) ) {
			return;
		}
		if ( ! self::forgotten( $uid ) ) {
			ZHR_Clock::stop( $uid, time(), array( null, null, null ), 'route_finished', self::ref( $job ) );
			return;
		}
		$all = self::waits( $uid );   // the forgotten clock itself is asked about; a job that had to wait for it is over now
		foreach ( array_reverse( array_keys( $all ) ) as $i ) {
			if ( $job === (int) $all[ $i ]['job'] && 0 === (int) $all[ $i ]['end'] ) {
				$all[ $i ]['end'] = time();
				update_user_meta( $uid, self::WAITS, $all );
				break;
			}
		}
	}

	/* ------------------------------------------------------------------ a clock nobody stopped */

	/** The clock that still runs from an earlier day, or for more than 16 hours; or null. */
	private static function forgotten( int $uid ): ?array {
		$run = ZHR_DB::running( $uid );
		return $run && ZHR_Clock::asks_finish( $run, time() ) ? $run : null;
	}

	private static function waits( int $uid ): array {
		$all = get_user_meta( $uid, self::WAITS, true );
		return is_array( $all ) ? array_values( array_filter( $all, static function ( $w ) { return is_array( $w ) && isset( $w['job'], $w['at'], $w['end'] ); } ) ) : array();
	}

	/** Filter zdz_home_day: one line, until it is answered. */
	public static function say( $day, $uid = 0 ) {
		$run = is_array( $day ) && self::may( (int) $uid ) ? self::forgotten( (int) $uid ) : null;
		if ( $run ) {
			$job          = self::begun( $run );   // the same visit is not asked about twice
			$day['notes'] = array_values( array_filter( (array) ( $day['notes'] ?? array() ), static function ( $n ) use ( $job ) { return 0 === $job || 'late' !== ( $n['key'] ?? '' ) || $job !== (int) ( $n['open']['job'] ?? 0 ); } ) );
			$day['notes'][] = array( 'key' => 'clock_open', 'text' => self::asks( $run ), 'app' => ZHR_APP_ID, 'event' => 'zhr_finish', 'order' => 6 );
		}
		return $day;
	}

	/** The job whose "Start" that clock was, as long as the job is begun and not done; else 0. */
	private static function begun( array $run ): int {
		$job = 0 === strpos( (string) $run['source_ref'], 'job:' ) ? (int) substr( (string) $run['source_ref'], 4 ) : 0;
		$row = $job > 0 ? ZJOB_Jobs::get( $job ) : null;
		return $row && 'in_progress' === (string) $row['status'] ? $job : 0;
	}

	private static function asks( array $run ): string {
		$d = (string) $run['work_date'];
		if ( current_time( 'Y-m-d' ) === $d ) {
			return __( 'Your clock has run for more than 16 hours. When did you finish?', 'zorderz' );
		}
		return ZHR_Time::add_days( current_time( 'Y-m-d' ), -1 ) === $d ? __( 'Your clock still runs from yesterday. When did you finish?', 'zorderz' )
			/* translators: %s: a day such as "Tue Jan 5" */
			: sprintf( __( 'Your clock still runs from %s. When did you finish?', 'zorderz' ), ( new DateTimeImmutable( $d . ' 12:00:00', ZHR_Time::tz() ) )->format( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'D M j' ) : 'D M j' ) );
	}

	/** GET by-job/open: { open: null | { id, job, says } }; job: 0, or the one that is still begun. */
	public static function rest_open() {
		$run = self::forgotten( (int) get_current_user_id() );
		if ( ! $run ) {
			return rest_ensure_response( array( 'open' => null ) );
		}
		$since = ZHR_Time::time_words( (int) ZHR_Time::ts( $run['start_at'] ), current_time( 'Y-m-d' ) );
		$who   = trim( (string) $run['note'] );
		return rest_ensure_response( array( 'open' => array(
			'id'   => (int) $run['id'],
			'job'  => self::begun( $run ),
			/* translators: 1: when it was started, such as "9:00 am on Tue Jan 5", 2: a customer's name */
			'says' => '' !== $who ? sprintf( __( 'You started at %1$s (%2$s), and the clock is still running.', 'zorderz' ), $since, $who )
				/* translators: %s: when it was started */
				: sprintf( __( 'You started at %s, and the clock is still running.', 'zorderz' ), $since ),
		) ) );
	}

	/** POST by-job/finish { id, time }: the finish they typed. What was done since then is written down after it. */
	public static function rest_finish( WP_REST_Request $r ) {
		$uid = (int) get_current_user_id();
		$run = self::forgotten( $uid );
		if ( ! $run || (int) $run['id'] !== (int) $r->get_param( 'id' ) ) {
			return new WP_Error( 'finish_closed', __( 'That clock is stopped already.', 'zorderz' ), array( 'status' => 409 ) );
		}
		if ( ! ZHR_DB::lock( $uid ) ) {
			return new WP_Error( 'busy', __( 'Hours is busy with your clock. Try again in a moment.', 'zorderz' ), array( 'status' => 409 ) );
		}
		try {
			$got = ZHR_Clock::finish_locked( (int) $run['id'], (string) $r->get_param( 'time' ), $uid );
		} finally {
			ZHR_DB::unlock( $uid );
		}
		if ( is_wp_error( $got ) ) {   // nobody here has an office to ask
			$own = array(
				'finish_time'   => __( 'Type the time you finished.', 'zorderz' ),
				'finish_future' => __( 'That time has not come yet.', 'zorderz' ),
				'finish_before' => __( 'That is before you started, or more than 16 hours after it.', 'zorderz' ),
				'finish_long'   => __( 'That is before you started, or more than 16 hours after it.', 'zorderz' ),
			);
			return isset( $own[ $got->get_error_code() ] ) ? new WP_Error( $got->get_error_code(), $own[ $got->get_error_code() ], array( 'status' => 400 ) ) : $got;
		}
		$all = self::waits( $uid );
		delete_user_meta( $uid, self::WAITS );
		foreach ( $all as $i => $w ) {
			$end = (int) $w['end'] > 0 ? (int) $w['end'] : (int) ( $all[ $i + 1 ]['at'] ?? 0 );
			$on  = ZHR_Clock::start( $uid, (int) $w['at'], 'timer', self::ref( (int) $w['job'] ), array( null, null, null ), (string) ( $w['label'] ?? '' ) );
			if ( $end > 0 && ! is_wp_error( $on ) ) {
				ZHR_Clock::stop( $uid, $end, array( null, null, null ), 'route_finished', self::ref( (int) $w['job'] ) );
			}
		}
		/* translators: %s: hours and minutes, "7 h 30 min" */
		return rest_ensure_response( array( 'success' => true, 'says' => sprintf( __( 'Saved: %s.', 'zorderz' ), self::long( (int) $got['minutes'] ) ) ) );
	}

	/** "7 h 30 min" */
	private static function long( int $min ): string {
		/* translators: 1: hours, 2: minutes */
		return $min < 60 ? sprintf( __( '%d min', 'zorderz' ), $min ) : ( 0 === $min % 60 ? sprintf( __( '%d h', 'zorderz' ), intdiv( $min, 60 ) ) : sprintf( __( '%1$d h %2$d min', 'zorderz' ), intdiv( $min, 60 ), $min % 60 ) );
	}

	public static function took( $min, $job = 0 ): int {
		global $wpdb;
		$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( SUM( minutes ), 0 ) FROM ' . ZHR_DB::t_entries() . ' WHERE source_ref = %s AND end_at IS NOT NULL AND deleted_at IS NULL', self::ref( (int) $job ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		return max( (int) $min, $n );
	}

	/* ------------------------------------------------------------------ the question, and the switch */

	public static function routes(): void {
		$may = static function () { return self::may( (int) get_current_user_id() ); };
		register_rest_route( ZHR_REST::ns(), ZHR_REST::BASE . '/by-job', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_set' ), 'permission_callback' => $may ) );
		register_rest_route( ZHR_REST::ns(), ZHR_REST::BASE . '/by-job/open', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_open' ), 'permission_callback' => $may ) );
		register_rest_route( ZHR_REST::ns(), ZHR_REST::BASE . '/by-job/finish', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_finish' ), 'permission_callback' => $may ) );
	}

	/** { on, job }: job is the one that is being done while they say yes. */
	public static function rest_set( WP_REST_Request $r ) {
		$uid = (int) get_current_user_id();
		$on  = rest_sanitize_boolean( $r->get_param( 'on' ) );
		update_option( self::OPTION, $on ? '1' : '0' );
		$job = (int) $r->get_param( 'job' );
		$row = $on && $job > 0 ? ZJOB_Jobs::get( $job ) : null;
		if ( $row && (int) $row['assigned_user_id'] === $uid && 'in_progress' === (string) $row['status'] ) {
			self::started( $job, $uid, (string) $row['customer_name'] );
		}
		return rest_ensure_response( array( 'success' => true, 'on' => $on ) );
	}

	public static function assets(): void {
		$uid = (int) get_current_user_id();
		if ( is_admin() || ! self::may( $uid ) || ! wp_script_is( 'zdz-kit-js', 'registered' ) ) {
			return;
		}
		$at = ZHR_DIR . 'assets/by-job.js';
		wp_enqueue_script( 'zhr-by-job', ZHR_URL . 'assets/by-job.js', array( 'zdz-kit-js' ), ZHR_VERSION . '.' . (int) @filemtime( $at ), true );
		wp_localize_script( 'zhr-by-job', 'zhrByJob', array(
			'path'  => ZHR_REST::ns() . ZHR_REST::BASE . '/by-job',
			'ask'   => '' === self::state() ? '1' : '',
			'on'    => '1' === self::state() ? '1' : '',
			'title' => __( 'Keep track of your hours?', 'zorderz' ),
			'says'  => __( 'Start and Finish on a job write down the time. You do nothing extra.', 'zorderz' ),
			'why'   => __( 'So you see how long a job really took, and your hours are ready when somebody asks for them. You can change this in Hours.', 'zorderz' ),
			'yes'   => __( 'Yes', 'zorderz' ),
			'no'    => __( 'No', 'zorderz' ),
			'done'  => __( 'Your clock is running.', 'zorderz' ),
			'when'  => __( 'When did you finish?', 'zorderz' ),
			'at'    => __( 'I finished at', 'zorderz' ),
			'set'   => __( 'So your hours are right, and the ones after that are kept too.', 'zorderz' ),
			'first' => __( 'Type the time you finished.', 'zorderz' ),
			'later' => __( 'Later', 'zorderz' ),
			'save'  => __( 'Save', 'zorderz' ),
			'over'  => __( 'The job is done', 'zorderz' ),
			'goes'  => __( 'Not done yet', 'zorderz' ),
		) );
	}
}
