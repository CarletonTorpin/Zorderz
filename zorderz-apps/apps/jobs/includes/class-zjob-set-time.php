<?php
/**
 * ZJOB_Set_Time — who sets a job's time, and who asks for another one.
 *
 * THE BUSINESS SAYS WHICH (Settings, Zorderz Jobs, "Who sets the time"; rules.yml jobs.time_rule), in one of three ways:
 *
 *   'ask'     as it ships. Whoever does a job sets its time while nobody else has. A time somebody else set for them, or the
 *             app did, they see, with who set it, and ask for another one: it stays until somebody in charge says yes.
 *   'own'     whoever does a job sets its time and moves it, whoever set it. Always so where one person runs everything.
 *   'office'  only whoever is in charge sets a time, and books a visit for the work. Whoever does the job sees it, and asks
 *             for another one, also where they set it themselves before the business chose this.
 *
 * In all three: whoever made the job, or its Project, sets its time, and so does whoever is in charge of it (its maker, an
 * administrator, the crew lead of whoever does it) and whoever books visits for others (ZSCH_Booking::is_booker()). When a time somebody else set is over and the work is not done, the next
 * one is a new visit; the old one stays in the calendar where it was.
 *
 * THE INSTALL OF ITS PROJECT IS THE JOB'S TIME, TOO. "Book" in the Schedule puts the visit on the Project, so the card of a
 * job of it would say "Not scheduled", and a second time beside the first would be there to set. When whoever does the job
 * is on that visit, it is the job's time on every card (visit_for()): they ask about it, and whoever is in charge moves it.
 *
 * SIGNING A JOB OFF is another matter: ZJOB_Jobs::actor_can_close().
 *
 * The Schedule keeps the asks and has the same rule for every visit (ZSCH_Time_Ask). It asks here for what only Jobs knows:
 * which of the three it is (`zsch_time_rule`), whether a visit is for work of theirs (`zsch_visit_is_theirs`), whether a job
 * on it was given to them (`zsch_visit_is_for`), whether they are in charge of it (`zsch_may_change_visit`), whether it is for
 * work at all (`zsch_visit_is_work`), and whether they may book one for a Project (`zsch_may_book_work`). More than one
 * job can be done on one visit: moving it moves them all, so a yes is said only when it holds for every one of them.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Set_Time {

	const OPTION = 'zjob_time_rule';
	const ASK    = 'ask';
	const OWN    = 'own';
	const OFFICE = 'office';

	/** The stages in which a job still has a time to set. */
	const LIVE = array( 'open', 'in_progress' );

	/**
	 * What was read for a whole list (ahead(), for_cards()), and forgotten with it: 'jobs' visit id => the jobs on it, 'refs'
	 * visit id => the Projects it is booked for, 'of' job id => its Project, 'makers' Project => who made it, 'visits' visit
	 * id => its row, 'installs' Project => its install's visit id. Null: everything is read when it is asked.
	 */
	private static $held = null;

	public static function boot(): void {
		add_filter( 'zsch_time_rule', array( __CLASS__, 'schedule_rule' ) );
		add_filter( 'zsch_visit_is_theirs', array( __CLASS__, 'is_theirs' ), 10, 3 );
		add_filter( 'zsch_visit_is_for', array( __CLASS__, 'is_for' ), 10, 3 );
		add_filter( 'zsch_may_change_visit', array( __CLASS__, 'may_change' ), 10, 3 );
		add_filter( 'zsch_visit_is_work', array( __CLASS__, 'is_work' ), 10, 2 );
		add_filter( 'zsch_may_book_work', array( __CLASS__, 'may_book_work' ), 10, 4 );
		add_action( 'zsch_visits_ahead', array( __CLASS__, 'ahead' ) );
	}

	/* ------------------------------------------------------------------------------------- the business's choice */

	/** @return array<string,string> value => what it says on the settings page */
	public static function choices(): array {
		return array(
			self::ASK    => __( 'Whoever does the job, while nobody else has set one. A time somebody else set they ask to change, and somebody in charge says yes or no.', 'zorderz' ),
			self::OWN    => __( 'Whoever does the job, always: they also move a time somebody else set.', 'zorderz' ),
			self::OFFICE => __( 'Only somebody in charge, who also books the visits. Whoever does it can ask for another time.', 'zorderz' ),
		);
	}

	/** Which of the three holds here: one person who runs everything asks nobody. */
	public static function rule(): string {
		$rule = get_option( self::OPTION, '' );
		if ( ! is_string( $rule ) || ! in_array( $rule, array( self::ASK, self::OWN, self::OFFICE ), true ) ) {
			$rule = get_option( 'zjob_workers_may_self_schedule', false ) ? self::OWN : self::ASK;   // the checkbox it was before
		}
		/**
		 * May whoever a job is given to always set its time, whoever set it before? A site may say so in code.
		 *
		 * @param bool $own
		 */
		$own = (bool) apply_filters( 'zdz_job_workers_may_self_schedule', self::OWN === $rule || ZJOB_Jobs::solo() );
		return $own ? self::OWN : ( self::OWN === $rule ? self::ASK : $rule );
	}

	/** `zsch_time_rule`: the same choice in the Schedule's words. */
	public static function schedule_rule( $rule ) {
		return array( self::OWN => 'free', self::OFFICE => 'office' )[ self::rule() ] ?? $rule;
	}

	/* ------------------------------------------------------------------------------------------------ one job */

	/** Can times be asked for here: is the Schedule on? */
	public static function can_ask(): bool {
		return class_exists( 'ZSCH_Time_Ask' ) && class_exists( 'ZSCH_Appointments' );
	}

	/** In charge of the job: its maker, an administrator, or the crew lead of whoever does it. */
	public static function in_charge( int $actor, array $job ): bool {
		return ZJOB_Jobs::actor_can_schedule( $actor, $job );
	}

	/** Was the job given to this person? Never the shared device, nor somebody who is not to know of a test. */
	private static function does_it( int $actor, array $job ): bool {
		return $actor > 0 && $actor === (int) ( $job['assigned_user_id'] ?? 0 ) && ZJOB_Jobs::actor_can_manage( $actor, $job );
	}

	/** One visit that is still in the calendar, or null. */
	private static function visit( int $id ): ?array {
		if ( $id <= 0 || ! self::can_ask() ) {
			return null;
		}
		$row = self::$held['visits'][ $id ] ?? ZSCH_Appointments::get_raw( $id );
		return is_array( $row ) && empty( $row['deleted_at'] ) ? $row : null;
	}

	private static function over( array $visit ): bool {
		return strtotime( (string) ( $visit['end_utc'] ?? '' ) . ' UTC' ) < time();
	}

	/**
	 * The visit a job's time comes from: the job's own; or, when it has none to come, the install its Project is booked for, if
	 * whoever does the job is on that visit.
	 */
	private static function visit_for( array $job ): ?array {
		$own = self::visit( (int) ( $job['scheduled_appt_id'] ?? 0 ) );
		$who = (int) ( $job['assigned_user_id'] ?? 0 );
		if ( ( $own && ! self::over( $own ) ) || ! self::can_ask() || $who <= 0 ) {
			return $own;
		}
		$pid     = self::project_of( (int) ( $job['id'] ?? 0 ) );
		$install = '' !== $pid ? self::visit( self::$held['installs'][ $pid ] ?? Zjob_Appointment_Link::appointment_for( $pid ) ) : null;
		return $install && ! self::over( $install ) && ZSCH_Time_Ask::is_for( $who, $install ) ? $install : $own;
	}

	/** Does this person book visits for others in the Schedule? They set any time there, so they do here. */
	private static function books( int $actor ): bool {
		return class_exists( 'ZSCH_Booking' ) && ZSCH_Booking::is_booker( $actor );
	}

	/**
	 * Whose the job's time is, for this person: 'set', they set it themselves; 'ask', somebody else set it and they ask; '',
	 * neither. With the visit it is about.
	 *
	 * @return array{0:string,1:?array}
	 */
	private static function look( int $actor, array $job ): array {
		$charge = self::in_charge( $actor, $job );
		if ( ! in_array( (string) ( $job['status'] ?? '' ), self::LIVE, true ) || ( ! $charge && ! self::does_it( $actor, $job ) ) ) {
			return array( $charge ? 'set' : '', null );   // work that is done needs no other time
		}
		$first = $charge || self::OFFICE !== self::rule() || self::books( $actor ) || self::made( $actor, $job ) ? 'set' : '';   // while it has no time, or the one it had is over
		$visit = self::visit_for( $job );
		if ( null === $visit ) {
			return array( $first, null );
		}
		if ( ZSCH_Time_Ask::must_ask( $actor, $visit ) ) {
			return array( self::over( $visit ) ? $first : 'ask', $visit );
		}
		return array( ZSCH_Appointments::can_modify( $actor, $visit ) ? 'set' : '', $visit );
	}

	/** May this person set the job's time, move it, or clear it? */
	public static function may_set( int $actor, array $job ): bool {
		return 'set' === self::look( $actor, $job )[0];
	}

	/** Did somebody else set the time it has, so that this person asks for another one? */
	public static function may_ask( int $actor, array $job ): bool {
		return 'ask' === self::look( $actor, $job )[0];
	}

	/** The visit they have to ask about, or 0. */
	public static function asks_about( int $actor, array $job ): int {
		list( $state, $visit ) = self::look( $actor, $job );
		return 'ask' === $state ? (int) $visit['id'] : 0;
	}

	/**
	 * Is it a visit whose time somebody else set for this person, and which is over? The next time takes nothing from anybody:
	 * the old visit stays in the calendar as it was, and the job gets a new one (ZJOB_Scheduler).
	 */
	public static function used_up( int $actor, array $visit ): bool {
		return self::can_ask() && self::over( $visit ) && ZSCH_Time_Ask::must_ask( $actor, $visit );
	}

	/** One job as this person's screens show it, and as a new time for it is set (as_seen()). */
	public static function seen( int $viewer, array $job ): array {
		$visit = self::look( $viewer, $job )[1];
		return $visit ? self::as_seen( $job, $visit ) : $job;
	}

	/** Is the time it shows not the job's own, but that of the install its Project is booked for? */
	public static function is_of_project( int $viewer, array $job ): bool {
		return (int) self::seen( $viewer, $job )['scheduled_appt_id'] !== (int) ( $job['scheduled_appt_id'] ?? 0 );
	}

	/** The job with the install of its Project as its time, when that is where its time comes from. */
	private static function as_seen( array $job, array $visit ): array {
		if ( (int) $visit['id'] === (int) ( $job['scheduled_appt_id'] ?? 0 ) ) {
			return $job;
		}
		return array(
			'scheduled_appt_id'   => (int) $visit['id'],
			'scheduled_start_utc' => (string) $visit['start_utc'],
			'scheduled_end_utc'   => (string) $visit['end_utc'],
			'scheduled_tz'        => (string) ( $visit['time_zone'] ?? '' ),
		) + $job;
	}

	/**
	 * What the cards say about the time of each job of a list, read together.
	 *
	 * @param array[] $jobs
	 * @return array<int,array{can_schedule:bool,asks:bool,set_words:string,ask:?array,of_project:bool,job:array}> by job; `job`: as_seen()
	 */
	public static function for_cards( int $viewer, array $jobs ): array {
		$visits = array();
		$no_day = array();   // the jobs that have no time to come: their Project may
		foreach ( self::can_ask() ? $jobs : array() as $j ) {
			if ( ! in_array( (string) ( $j['status'] ?? '' ), self::LIVE, true ) ) {
				continue;
			}
			$appt = (int) ( $j['scheduled_appt_id'] ?? 0 );
			if ( $appt > 0 ) {
				$visits[] = $appt;
			}
			if ( $appt <= 0 || (string) ( $j['scheduled_end_utc'] ?? '' ) < gmdate( 'Y-m-d H:i:s' ) ) {
				$no_day[] = (int) $j['id'];
			}
		}
		$of       = $no_day && class_exists( 'Zjob_Project' ) ? Zjob_Project::of_jobs( $no_day ) : array();
		$of       = null === $of ? array() : $of + array_fill_keys( $no_day, '' );   // null: they could not be read together, so each is asked about by itself
		$pids     = array_values( array_filter( array_unique( $of ), 'strlen' ) );
		$installs = $pids ? Zjob_Appointment_Link::appointments_for( $pids ) : array();
		$makers   = $pids && self::OFFICE === self::rule() ? (array) Zjob_Project::makers( $pids ) : array();
		$visits   = array_values( array_unique( array_merge( $visits, array_filter( $installs ) ) ) );
		$open     = $visits ? ZSCH_Time_Ask::open_for_many( $visits ) : array();
		$rows     = $visits ? ZSCH_Time_Ask::ahead( $visits ) : array();
		$held       = self::$held ?? array();   // what ahead() has read; nothing where there is no visit yet
		self::$held = array( 'visits' => $rows, 'installs' => $installs, 'of' => ( $held['of'] ?? array() ) + $of, 'makers' => ( $held['makers'] ?? array() ) + $makers ) + $held;

		$out = array();
		foreach ( $jobs as $j ) {
			list( $state, $visit ) = self::look( $viewer, $j );
			$card = array( 'can_schedule' => 'set' === $state, 'asks' => 'ask' === $state, 'set_words' => '', 'ask' => null, 'of_project' => false, 'job' => $j );
			if ( $visit ) {
				$card['job']        = self::as_seen( $j, $visit );
				$card['of_project'] = (int) $visit['id'] !== (int) ( $j['scheduled_appt_id'] ?? 0 );
			}
			if ( 'ask' === $state ) {
				$card['set_words'] = ZSCH_Time_Ask::set_words( $visit, $viewer );
			}
			$ask = $visit ? $open[ (int) $visit['id'] ] ?? null : null;
			if ( $ask && ( (int) $ask['asked_by'] === $viewer || ZSCH_Time_Ask::may_answer( $viewer, $visit, $ask ) ) ) {
				$card['ask'] = ZSCH_Time_Ask::view( $ask, $visit, $viewer );
			}
			$out[ (int) $j['id'] ] = $card;
		}
		if ( $visits ) {
			ZSCH_Time_Ask::done();
		}
		self::$held = null;
		return $out;
	}

	/* ------------------------------------------------------------------------------------------- from a card */

	/**
	 * 'ask' for another time, take it 'back', say 'yes' or 'no'.
	 *
	 * @param array $in start_local, note, ask_id
	 * @return array{ok:bool,error:string} the error is a sentence
	 */
	public static function act( int $actor, int $job_id, string $op, array $in ): array {
		$no  = static function ( string $why ): array {
			return array( 'ok' => false, 'error' => $why );
		};
		$job = ZJOB_Jobs::get( $job_id );
		if ( ! $job || ! ZJOB_Jobs::actor_can_manage( $actor, $job ) || ! self::can_ask() ) {
			return $no( __( 'That job could not be found.', 'zorderz' ) );
		}
		list( $state, $visit ) = self::look( $actor, $job );
		if ( 'ask' === $op ) {
			if ( 'ask' !== $state ) {
				return $no( 'set' === $state ? __( 'You can set this time yourself. Open the job again.', 'zorderz' ) : __( 'Only the person who does the job can ask.', 'zorderz' ) );
			}
			// As long as it is planned for: an ask is for another time, not for a longer one.
			$when = ZJOB_Scheduler::window_utc( (string) ( $in['start_local'] ?? '' ), ZJOB_Scheduler::planned_minutes( $visit, $job ) );
			if ( null === $when ) {
				return $no( __( 'Pick a valid date and time.', 'zorderz' ) );
			}
			$res = ZSCH_Time_Ask::ask( $actor, (int) $visit['id'], 'move', $when[0], $when[1], (string) ( $in['note'] ?? '' ), 'jobs' );
		} else {
			$ask = $visit ? ZSCH_Time_Ask::open_for( (int) $visit['id'] ) : null;
			if ( ! $ask || (int) $ask['id'] !== (int) ( $in['ask_id'] ?? 0 ) ) {
				return $no( __( 'That is not open any more.', 'zorderz' ) );
			}
			$res = 'back' === $op ? ZSCH_Time_Ask::back( $actor, (int) $ask['id'] ) : ZSCH_Time_Ask::answer( $actor, (int) $ask['id'], 'yes' === $op, (string) ( $in['note'] ?? '' ) );
		}
		return empty( $res['success'] ) ? $no( (string) ( $res['error'] ?? __( 'That did not work. Try again.', 'zorderz' ) ) ) : array( 'ok' => true, 'error' => '' );
	}

	/** The job was given to somebody else: what the one before them had asked for goes with them. A yes would move the next one's time. */
	public static function handed_over( array $job, int $was, int $now ): void {
		if ( $was > 0 && $was !== $now && self::can_ask() ) {
			ZSCH_Time_Ask::drop_from( (int) ( $job['scheduled_appt_id'] ?? 0 ), $was );
		}
	}

	/** Did somebody else set this visit's time, so that this person asks for another one? For what else would change it: its link to a Project. */
	public static function is_anothers( int $actor, array $visit ): bool {
		return self::can_ask() && ZSCH_Time_Ask::must_ask( $actor, $visit );
	}

	/* ------------------------------------------------------------------------------------ what the Schedule asks */

	/**
	 * `zsch_visits_ahead`: the jobs and the Projects behind a whole list of visits, read together. An empty list: that list is
	 * done, and what was read for it is forgotten. A read that failed is no answer: each visit is asked about by itself then.
	 */
	public static function ahead( $ids ): void {
		global $wpdb;
		self::$held = null;
		$ids        = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
		if ( ! $ids || ! class_exists( 'Zjob_Project' ) ) {
			return;
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . ZJOB_DB::table() . ' WHERE scheduled_appt_id IN (' . implode( ',', $ids ) . ") AND status <> 'cancelled' ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table; whole numbers only
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return;
		}
		$of    = Zjob_Project::of_jobs( array_column( $rows, 'id' ) );
		$as    = Zjob_Project::ref_owners( Zjob_Appointment_Link::SYSTEM, $ids );
		$look  = Zjob_Project::ref_owners( Zjob_Appointment_Link::VISIT, $ids );
		$made  = null === $of || null === $as || null === $look ? null : Zjob_Project::makers( array_merge( array_values( $of ), array_values( $as ), array_values( $look ) ) );
		if ( null === $made ) {
			return;
		}
		$jobs = array_fill_keys( $ids, array() );
		foreach ( $rows as $r ) {
			$jobs[ (int) $r['scheduled_appt_id'] ][] = $r;
		}
		$refs = array();
		foreach ( $ids as $id ) {
			$refs[ $id ] = array_values( array_filter( array( $as[ $id ] ?? '', $look[ $id ] ?? '' ), 'strlen' ) );
		}
		self::$held = array( 'jobs' => $jobs, 'refs' => $refs, 'of' => $of, 'makers' => $made );
	}

	/** The jobs done on this visit; cancelled ones are none. @return array[] */
	private static function jobs_on( int $appt ): array {
		global $wpdb;
		if ( isset( self::$held['jobs'][ $appt ] ) ) {
			return self::$held['jobs'][ $appt ];
		}
		$rows = $appt > 0 ? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZJOB_DB::table() . " WHERE scheduled_appt_id = %d AND status <> 'cancelled' ORDER BY id ASC", $appt ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table
		return is_array( $rows ) ? $rows : array();
	}

	/** The Projects this visit is booked for. @return string[] */
	private static function projects_of( int $appt ): array {
		return self::$held['refs'][ $appt ] ?? array_values( array_filter( array( Zjob_Appointment_Link::project_for_appointment( $appt ), Zjob_Appointment_Link::visit_project_for( $appt ) ), 'strlen' ) );
	}

	/** The Project a job belongs to, '' for none. */
	private static function project_of( int $job_id ): string {
		return $job_id <= 0 || ! class_exists( 'Zjob_Project' ) ? '' : (string) ( self::$held['of'][ $job_id ] ?? Zjob_Project::of_job( $job_id ) );
	}

	private static function made_project( int $actor, string $pid ): bool {
		return $actor > 0 && '' !== $pid && $actor === (int) ( self::$held['makers'][ $pid ] ?? Zjob_Project::created_by( $pid ) );
	}

	/** Did this person make the job, or its Project? */
	private static function made( int $actor, array $job ): bool {
		return $actor > 0 && ( $actor === (int) ( $job['created_by'] ?? 0 ) || self::made_project( $actor, self::project_of( (int) $job['id'] ) ) );
	}

	/** `zsch_visit_is_theirs`: did this person make every job on the visit, or the Project it is booked for? */
	public static function is_theirs( $theirs, $row = array(), $actor = 0 ) {
		if ( true === $theirs || ! is_array( $row ) ) {
			return $theirs;
		}
		$jobs = self::jobs_on( (int) ( $row['id'] ?? 0 ) );
		foreach ( $jobs as $job ) {
			if ( ! self::made( (int) $actor, $job ) ) {
				return $theirs;
			}
		}
		foreach ( $jobs ? array() : self::projects_of( (int) ( $row['id'] ?? 0 ) ) as $pid ) {
			if ( self::made_project( (int) $actor, $pid ) ) {
				return true;
			}
		}
		return $jobs ? true : $theirs;
	}

	/** `zsch_visit_is_work`: is the visit for a job, or for a Project? */
	public static function is_work( $yes, $row = array() ) {
		$id = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
		return true === $yes || ( $id > 0 && ( self::jobs_on( $id ) || self::projects_of( $id ) ) ) ? true : $yes;
	}

	/** `zsch_may_book_work`: where only whoever is in charge sets times, may this person book a visit for that Project? */
	public static function may_book_work( $ok, $ns = '', $ref = '', $actor = 0 ) {
		return true === $ok || ( Zjob_Schedule_Context::NS === $ns && self::may_book( (int) $actor, (string) $ref ) ) ? true : $ok;
	}

	/** Always, but where only whoever is in charge sets times: then whoever books for others, made the Project, or is in charge of every job of it that is still to do. */
	public static function may_book( int $actor, string $pid ): bool {
		if ( self::OFFICE !== self::rule() || self::books( $actor ) || self::made_project( $actor, $pid ) ) {
			return true;
		}
		$live = array_filter( Zjob_Project::jobs_for( $pid ), static function ( $j ) {
			return in_array( (string) ( $j['status'] ?? '' ), self::LIVE, true );
		} );
		foreach ( $live as $job ) {
			if ( ! self::in_charge( $actor, (array) $job ) ) {
				return false;
			}
		}
		return (bool) $live;
	}

	/** `zsch_visit_is_for`: was a job on the visit given to this person? */
	public static function is_for( $yes, $row = array(), $actor = 0 ) {
		foreach ( true === $yes || ! is_array( $row ) ? array() : self::jobs_on( (int) ( $row['id'] ?? 0 ) ) as $job ) {
			if ( self::does_it( (int) $actor, $job ) ) {
				return true;
			}
		}
		return $yes;
	}

	/**
	 * `zsch_may_change_visit`: is this person in charge of every job on the visit, or do they do it and set its time (they made
	 * its Project; the business lets everybody move their own)? For a visit of a Project with no job on it: are they the crew
	 * lead of whoever goes?
	 */
	public static function may_change( $ok, $row = array(), $actor = 0 ) {
		$actor = (int) $actor;
		if ( true === $ok || ! is_array( $row ) || $actor <= 0 ) {
			return $ok;
		}
		$appt = (int) ( $row['id'] ?? 0 );
		$jobs = self::jobs_on( $appt );
		foreach ( $jobs as $job ) {
			if ( ! self::in_charge( $actor, $job ) && ! ( self::does_it( $actor, $job ) && ( self::OWN === self::rule() || self::made( $actor, $job ) ) ) ) {
				return $ok;
			}
		}
		if ( $jobs ) {
			return true;
		}
		$owner = (int) ( $row['owner_user_id'] ?? 0 );
		return $owner > 0 && $owner !== $actor && class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::can_oversee( $actor, $owner ) && self::projects_of( $appt ) ? true : $ok;
	}
}
