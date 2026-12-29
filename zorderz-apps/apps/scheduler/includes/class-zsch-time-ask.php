<?php
/**
 * ZSCH_Time_Ask — "may I have another time?"
 *
 * Whoever a visit is for sees its time. When somebody else set that time, they do not move it: they ask for another one,
 * and somebody in charge says yes or no.
 *
 * THE RULE, in one place: must_ask( $actor, $row ). True only for somebody the visit is for (is_for(): the person whose
 * calendar it stands on, a helper, or the one a job gave it to), when it is on the team's calendar, somebody else set the
 * time it has now (set_by(): whoever moved it last, else whoever made it; or the app), it is for no job or Project they
 * made (the Jobs app answers `zsch_visit_is_theirs`), and they neither book for others (ZSCH_Booking::is_booker()) nor are
 * in charge of the job behind it (`zsch_may_change_visit`). For everybody else ZSCH_Appointments::can_modify() decides, and
 * a person's own appointments stay their own.
 *
 * The business may have it otherwise (rule(); the Jobs app's setting "Who sets the time" answers `zsch_time_rule`). 'free':
 * people move their own visits whoever set them; a business of one never asks anybody. 'office': only whoever is in charge
 * sets the time of work. Then a visit of a job, of a Project, or booked with Book is asked about whoever set it, and such
 * work is booked by nobody else (may_book()).
 *
 * WHAT IS NOT ASKED ABOUT HERE (cannot_ask()): a repeating appointment, a visit over several days, and one that is over.
 * Its time stays all the same, and the refusal says whom to speak to.
 *
 * WHAT HAPPENS. ZSCH_Appointments::update() and ::delete() refuse such a change with the code `zsch_must_ask`, whoever
 * calls them: the calendar, the week, a job's card. ask() writes down the time they would like, with a word why; the visit
 * keeps its time. Whoever may answer (may_answer()) reads who asks, both times and the reason, and says yes or no. Yes moves
 * the visit, or takes it off, in the name of the person who says it. Either way whoever asked is told, and may take it back
 * until then.
 *
 * ONE OPEN ASK A VISIT. Asking again replaces one's own. When the visit is moved or taken off in the meantime, the ask
 * is closed by itself ('gone') and never applied to a visit that is no longer the one they saw. One that nobody answered
 * before the visit was over is closed as that ('late').
 *
 * REST, under the Schedule's base: GET asks, POST events/<id>/ask, POST asks/<id>/answer, POST asks/<id>/back.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Time_Ask {

	const CODE         = 'zsch_must_ask';
	const ALERT_ASKED  = 'schedule_time_asked';
	const ALERT_ANSWER = 'schedule_time_answered';

	const NOTE_MAX  = 300;
	const OVER_H    = 12;    // an ask nobody answered is closed so many hours after the visit's end
	const OPEN_MAX  = 200;   // open asks one look goes through, the soonest visits first
	const LIST_MAX  = 50;
	const DAYS_TOLD = 2;     // how long an answer stands on the page of whoever asked

	/** Injected in tests: "now" as a unix time. */
	public static $now = null;

	/** What was read for a whole list (ahead()): the visits' rows, their helpers, who moved each last. Null: one by one. */
	private static $ahead = null;

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'zsch_appointment_updated', array( __CLASS__, 'on_updated' ), 20, 2 );
		add_action( 'zsch_appointment_deleted', array( __CLASS__, 'on_deleted' ), 20, 2 );
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_types' ) );
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zsch_time_asks';
	}

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	private static function utc( ?int $unix = null ): string {
		return gmdate( 'Y-m-d H:i:s', null === $unix ? self::now() : $unix );
	}

	private static function fail( string $why, string $code = '' ): array {
		return array( 'success' => false, 'error' => $why ) + ( '' !== $code ? array( 'code' => $code ) : array() );
	}

	private static function not_sent(): string {
		return __( 'That was not sent. Try again in a minute.', 'zorderz' );
	}

	private static function closed(): string {
		return __( 'That is not open any more.', 'zorderz' );
	}

	/* ------------------------------------------------------------------------------------------------ the rule */

	/** 'ask', a time somebody else set is asked about; 'free', nobody asks; 'office', only whoever is in charge sets the time of work. */
	public static function rule(): string {
		$rule = apply_filters( 'zsch_time_rule', 'ask' );
		return in_array( $rule, array( 'free', 'office' ), true ) ? $rule : 'ask';
	}

	/** Is anything asked about here? Not where everybody moves their own visits. */
	public static function on(): bool {
		return 'free' !== self::rule();
	}

	/** Must this person ask before the visit's time is changed, or the visit is taken off? */
	public static function must_ask( $actor_id, array $row ): bool {
		$actor_id = (int) $actor_id;
		if ( $actor_id <= 0 || 'shared' !== (string) ( $row['calendar_scope'] ?? '' ) || (int) ( $row['pv_test'] ?? 0 ) > 0 || ! self::on() ) {
			return false;   // somebody's own calendar; a test visit is its two people's
		}
		if ( self::books( $actor_id ) || ! self::is_for( $actor_id, $row ) || self::in_charge( $actor_id, $row )
			|| ( self::set_by( $row ) === $actor_id && ( 'office' !== self::rule() || ! self::is_work( $row ) ) ) ) {
			return false;
		}
		/**
		 * Did this person make the job, or the Project, the visit is for? The Jobs app answers.
		 *
		 * @param bool  $theirs
		 * @param array $row      the raw appointment row
		 * @param int   $actor_id
		 */
		return true !== apply_filters( 'zsch_visit_is_theirs', false, $row, $actor_id );
	}

	/** Is it a visit for work: booked with Book, or for a job or a Project? Anything else on the team's calendar is its maker's own. */
	private static function is_work( array $row ): bool {
		return '' !== (string) ( $row['visit_kind'] ?? '' )
			/** Is this visit for a job or a Project? The Jobs app answers. */
			|| true === apply_filters( 'zsch_visit_is_work', false, $row );
	}

	/** May this person book a visit for work: always, but where only whoever is in charge sets times. */
	public static function may_book( int $actor_id, string $ns, string $ref ): bool {
		return 'office' !== self::rule() || self::books( $actor_id )
			/** In charge of the work a visit is to be booked for? The Jobs app answers for a Project. */
			|| true === apply_filters( 'zsch_may_book_work', false, $ns, $ref, $actor_id );
	}

	/** Why such a booking is refused. */
	public static function not_yours_to_book(): string {
		return __( 'Whoever is in charge books these visits here. Ask them for a time.', 'zorderz' );
	}

	/** Whoever books for others moves any visit. */
	private static function books( int $actor_id ): bool {
		return ZSCH_Appointments::viewer_is_admin( $actor_id ) || ZSCH_Booking::is_booker( $actor_id );
	}

	/** Is the visit for this person: on their calendar, as a helper, or because a job gave it to them? */
	public static function is_for( $actor_id, array $row ): bool {
		$actor_id = (int) $actor_id;
		if ( $actor_id <= 0 ) {
			return false;
		}
		return (int) ( $row['owner_user_id'] ?? 0 ) === $actor_id || in_array( $actor_id, self::helpers( $row ), true )
			/** The person a job gave the work to, when the visit stands on somebody else's calendar. The Jobs app answers. */
			|| true === apply_filters( 'zsch_visit_is_for', false, $row, $actor_id );
	}

	/** Who else is on the visit, beside whom it stands on. @return int[] */
	private static function helpers( array $row ): array {
		$id = (int) ( $row['id'] ?? 0 );
		if ( isset( self::$ahead['rows'][ $id ] ) ) {
			return self::$ahead['on'][ $id ] ?? array();
		}
		return array_map( 'intval', ZSCH_Participants::user_ids_for( $id ) );
	}

	/** In charge of the job the visit is for: who made it, the crew lead of whoever does it. The Jobs app answers. */
	private static function in_charge( int $actor_id, array $row ): bool {
		return true === apply_filters( 'zsch_may_change_visit', false, $row, $actor_id );
	}

	/**
	 * Read once, for a whole list, what the rule asks of each visit: its row, its helpers, who moved it last. The Jobs app
	 * reads its own side on `zsch_visits_ahead`. done() ends it: nothing is remembered longer than the list it was read for,
	 * so no change is ever answered from memory.
	 *
	 * @param int[]                 $ids
	 * @param array<int,array>|null $rows the visits' raw rows by id, where the caller has them
	 * @param array<int,int[]>|null $on   their helpers, the same
	 * @return array<int,array> visit id => its raw row
	 */
	public static function ahead( array $ids, ?array $rows = null, ?array $on = null ): array {
		global $wpdb;
		self::done();
		$ids = self::ids( $ids );
		if ( ! $ids ) {
			return array();
		}
		$rows = $rows ?? ZSCH_Appointments::get_raw_many( $ids );
		$fine = '' === (string) $wpdb->last_error;
		$on   = $on ?? ZSCH_Participants::map_for( $ids );
		$fine = $fine && '' === (string) $wpdb->last_error;
		$log  = ZSCH_Identity::log_table();
		$in   = implode( ',', $ids );   // whole numbers only
		$last = $wpdb->get_results( "SELECT l.appointment_id, l.actor_id, l.actor_type FROM `{$log}` l INNER JOIN ( SELECT MAX( id ) AS id FROM `{$log}` WHERE appointment_id IN ( {$in} ) AND field IN ( 'start_utc', 'end_utc' ) GROUP BY appointment_id ) m ON m.id = l.id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name; whole numbers only
		if ( ! $fine || ! is_array( $last ) || '' !== (string) $wpdb->last_error ) {
			return $rows;   // a read that failed is no answer: each visit is asked about by itself
		}
		self::$ahead = array( 'rows' => $rows, 'on' => $on, 'last' => array_column( $last, null, 'appointment_id' ) );
		/** The visits a list is about to ask about; an empty array: the list is done. */
		do_action( 'zsch_visits_ahead', $ids );
		return $rows;
	}

	/** The list is done: what was read for it is forgotten. */
	public static function done(): void {
		if ( null !== self::$ahead ) {
			self::$ahead = null;
			do_action( 'zsch_visits_ahead', array() );
		}
	}

	/** @return int[] positive, each once */
	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $i ) {
			return $i > 0;
		} ) ) );
	}

	/**
	 * Who set the time the visit has now: whoever moved it last (the change log), else whoever made it. 0: the app. What came
	 * out of the owner's own mailbox, the visit or its last move, is the owner's.
	 */
	public static function set_by( array $row ): int {
		global $wpdb;
		$id = (int) ( $row['id'] ?? 0 );
		if ( isset( self::$ahead['rows'][ $id ] ) ) {
			$last = self::$ahead['last'][ $id ] ?? null;
		} else {
			$log  = ZSCH_Identity::log_table();
			$last = $id > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT actor_id, actor_type FROM `{$log}` WHERE appointment_id = %d AND field IN ( 'start_utc', 'end_utc' ) ORDER BY id DESC LIMIT 1", $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
		}
		if ( ! is_array( $last ) ) {
			return (int) ( $row['created_by'] ?? 0 ) ?: (int) ( $row['owner_user_id'] ?? 0 );   // nobody made it here: it was read out of a mailbox
		}
		return 'sync' === (string) $last['actor_type'] ? (int) ( $row['owner_user_id'] ?? 0 ) : (int) $last['actor_id'];
	}

	/**
	 * Who may say yes or no: whoever may change the visit without asking, is not the one who asks, and has a say about them:
	 * somebody who books for others, whoever is in charge of the job, and the visit's own lead when a helper asks. (Somebody
	 * whose job was given to somebody else may have the visit on their calendar still: they answer nobody.) An ask of somebody
	 * who is no longer on the visit is nobody's to answer.
	 */
	public static function may_answer( $actor_id, array $row, array $ask ): bool {
		$actor_id = (int) $actor_id;
		$asker    = (int) $ask['asked_by'];
		if ( $actor_id <= 0 || $actor_id === $asker || ! ZSCH_Appointments::can_modify( $actor_id, $row ) || self::must_ask( $actor_id, $row ) || ! self::is_for( $asker, $row ) ) {
			return false;
		}
		return self::books( $actor_id ) || self::in_charge( $actor_id, $row )
			|| ( (int) $row['owner_user_id'] === $actor_id && in_array( $asker, self::helpers( $row ), true ) );
	}

	/** "Kay Office set this time.", or that somebody did; and to whoever set it themselves, who may not any more, whose it is. */
	public static function set_words( array $row, int $viewer_id = 0 ): string {
		$set = self::set_by( $row );
		if ( $viewer_id > 0 && $set === $viewer_id ) {
			return __( 'Whoever is in charge sets the times here.', 'zorderz' );
		}
		$by = self::name( $set );
		/* translators: %s: a person's name */
		return '' !== $by ? sprintf( __( '%s set this time.', 'zorderz' ), $by ) : __( 'This time was set for you.', 'zorderz' );
	}

	/** What a refused change says: who set the time, and what to do. */
	public static function refusal( array $row, bool $cancel = false, int $actor_id = 0 ): array {
		$no = self::cannot_ask( $row );
		return self::fail( '' !== $no ? $no : self::set_words( $row, $actor_id ) . ' ' . ( $cancel
			? __( 'You can ask to have the visit taken off.', 'zorderz' )
			: __( 'You can ask for another one. Until somebody says yes, it stays.', 'zorderz' ) ), self::CODE );
	}

	/** Why another time for this visit cannot be asked for here, in a sentence that says what to do; '' when it can. */
	private static function cannot_ask( array $row ): string {
		if ( self::repeats( $row ) ) {
			return self::series_words( $row );
		}
		if ( self::moment( (string) $row['end_utc'] ) < self::now() ) {
			return __( 'That visit is over, so its time stays.', 'zorderz' );
		}
		if ( self::spans( $row ) ) {
			$by = self::name( self::set_by( $row ) );
			return '' !== $by
				/* translators: %s: a person's name */
				? sprintf( __( 'A visit over several days is changed by whoever is in charge: ask %s.', 'zorderz' ), $by )
				: __( 'A visit over several days is changed by whoever is in charge.', 'zorderz' );
		}
		return '';
	}

	/** Does the visit run over several days, by the business's clock? */
	private static function spans( array $row ): bool {
		return self::local( (string) $row['start_utc'], 'Y-m-d' ) !== self::local( (string) $row['end_utc'], 'Y-m-d' );
	}

	/* ------------------------------------------------------------------------------------------------ asking */

	/**
	 * Ask for another time, or to have the visit taken off. Nothing about the visit changes.
	 *
	 * @param int    $actor_id  the person the visit is for
	 * @param int    $appt_id
	 * @param string $kind      'move' | 'cancel'
	 * @param string $start_utc 'Y-m-d H:i:s', for 'move'
	 * @param string $end_utc   the same
	 * @param string $note      why, in a few words; needed when they want it taken off
	 * @param string $via       'app' | 'jobs' | 'mailbox'
	 * @return array{success:bool,error?:string,ask?:array}
	 */
	public static function ask( $actor_id, $appt_id, string $kind, string $start_utc = '', string $end_utc = '', $note = '', string $via = 'app' ): array {
		global $wpdb;
		$actor_id = (int) $actor_id;
		$row      = ZSCH_Appointments::get_raw( (int) $appt_id );
		if ( ! $row || ! ZSCH_Appointments::can_view( $actor_id, $row ) ) {
			return self::fail( __( 'That visit is not there any more.', 'zorderz' ) );
		}
		if ( ! zsch_user_can_write( $actor_id ) ) {
			return self::fail( __( 'Your account cannot book visits.', 'zorderz' ) );
		}
		if ( ! self::must_ask( $actor_id, $row ) ) {
			return self::fail( ZSCH_Appointments::can_modify( $actor_id, $row )
				? __( 'You can change this visit yourself.', 'zorderz' )
				: __( 'Only somebody the visit is for can ask.', 'zorderz' ) );
		}
		$no = 'mailbox' === $via && ! self::repeats( $row ) && self::spans( $row ) ? '' : self::cannot_ask( $row );   // a mailbox moves a visit as long as it is
		if ( '' !== $no ) {
			return self::fail( $no );
		}
		$kind = 'cancel' === $kind ? 'cancel' : 'move';
		$note = self::words( $note );
		$s = $e = null;
		if ( 'move' === $kind ) {
			$s = self::moment( $start_utc );
			$e = self::moment( $end_utc );
			if ( null === $s || null === $e || $e <= $s ) {
				return self::fail( __( 'Pick a day, a start, and an end after it.', 'zorderz' ) );
			}
			if ( $s < self::now() - 15 * MINUTE_IN_SECONDS ) {
				return self::fail( __( 'That time has passed. Pick a later one.', 'zorderz' ) );
			}
			if ( $s > self::now() + ( ZSCH_Visits::ahead_days() + 1 ) * DAY_IN_SECONDS ) {
				return self::fail( __( 'That day is too far ahead.', 'zorderz' ) );
			}
			if ( self::utc( $s ) === (string) $row['start_utc'] && self::utc( $e ) === (string) $row['end_utc'] ) {
				return self::fail( __( 'That is the time it has already.', 'zorderz' ) );
			}
		} elseif ( '' === $note && 'mailbox' !== $via ) {
			return self::fail( __( 'Say in a few words why it should be taken off.', 'zorderz' ) );
		}

		// Asking again replaces one's own open ask. Two of a crew do not ask for two times.
		$open = self::open_for( (int) $row['id'] );
		if ( $open && (int) $open['asked_by'] !== $actor_id ) {
			if ( self::is_for( (int) $open['asked_by'], $row ) ) {
				$who  = self::name( (int) $open['asked_by'] );
				$want = 'move' === $open['kind'] ? self::when( $open['start_utc'], $open['end_utc'] ) : null;
				/* translators: %s: a person's name */
				return self::fail( sprintf( __( '%s has asked already.', 'zorderz' ), '' !== $who ? $who : __( 'Somebody', 'zorderz' ) ) . ( $want ? ' ' . $want['label'] . '.' : '' ) );
			}
			self::close( $open, 'gone', 0 );   // whoever asked is not on the visit any more
		}
		$t = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE `{$t}` SET status = 'back', open_appt = NULL, answered_at = %s WHERE open_appt = %d", self::utc(), (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
		$ok = $wpdb->insert( $t, array(
			'appointment_id' => (int) $row['id'],
			'open_appt'      => (int) $row['id'],
			'asked_by'       => $actor_id,
			'kind'           => $kind,
			'start_utc'      => null !== $s ? self::utc( $s ) : null,
			'end_utc'        => null !== $e ? self::utc( $e ) : null,
			'was_start_utc'  => (string) $row['start_utc'],
			'was_end_utc'    => (string) $row['end_utc'],
			'note'           => $note,
			'via'            => in_array( $via, array( 'app', 'jobs', 'mailbox' ), true ) ? $via : 'app',
			'status'         => 'open',
			'created_at'     => self::utc(),
		) );
		$ask = $ok ? self::get( (int) $wpdb->insert_id ) : null;
		if ( ! $ask ) {
			return self::fail( self::not_sent() );
		}
		self::tell_who_answers( $ask, $row );
		return array( 'success' => true, 'ask' => self::view( $ask, $row, $actor_id ) );
	}

	/** Whoever asked takes it back. */
	public static function back( $actor_id, $ask_id ): array {
		$ask = self::get( (int) $ask_id );
		if ( ! $ask || (int) $ask['asked_by'] !== (int) $actor_id ) {
			return self::fail( self::closed() );
		}
		return self::take( $ask, 'back', 0 ) ? array( 'success' => true ) : self::fail( __( 'It is answered already.', 'zorderz' ) );
	}

	/* --------------------------------------------------------------------------------------------- answering */

	/**
	 * Yes or no. The ask is taken first, by one update that only one request can win, so two people who press at the same moment
	 * do not both answer; when the change itself then fails, it is open again.
	 *
	 * @return array{success:bool,error?:string,ask?:array}
	 */
	public static function answer( $actor_id, $ask_id, bool $yes, $words = '' ): array {
		global $wpdb;
		$actor_id = (int) $actor_id;
		$ask      = self::get( (int) $ask_id );
		$row      = $ask ? ZSCH_Appointments::get_raw( (int) $ask['appointment_id'] ) : null;
		if ( ! $ask || ! $row || ! self::may_answer( $actor_id, $row, $ask ) ) {
			return self::fail( self::closed() );
		}
		if ( 'open' !== $ask['status'] ) {
			$by = self::name( (int) $ask['answered_by'] );
			if ( '' === $by || ! in_array( $ask['status'], array( 'yes', 'no' ), true ) ) {
				return self::fail( self::closed() );
			}
			/* translators: %s: a person's name */
			return self::fail( sprintf( 'yes' === $ask['status'] ? __( '%s has said yes already.', 'zorderz' ) : __( '%s has said no already.', 'zorderz' ), $by ) );
		}
		if ( $yes && self::moment( (string) $row['end_utc'] ) < self::now() ) {
			return self::fail( __( 'That visit is over. Say no, or book a new one.', 'zorderz' ) );
		}
		if ( $yes && 'move' === $ask['kind'] && self::moment( (string) $ask['start_utc'] ) < self::now() - 15 * MINUTE_IN_SECONDS ) {
			return self::fail( __( 'The time that was asked for has passed. Say no, or set another time yourself.', 'zorderz' ) );
		}
		if ( ! self::take( $ask, $yes ? 'yes' : 'no', $actor_id, self::words( $words ) ) ) {
			return self::fail( self::closed() );
		}
		if ( $yes ) {
			try {
				$from  = self::local( (string) $ask['start_utc'], 'H:i' );
				$whole = ! empty( $row['is_all_day'] ) && '00:00' === $from && '23:59' === self::local( (string) $ask['end_utc'], 'H:i' );   // whole days, moved in a mailbox
				$res   = 'cancel' === $ask['kind']
					? ZSCH_Appointments::delete( $actor_id, (int) $row['id'] )
					: ZSCH_Appointments::update( $actor_id, (int) $row['id'], array(
						'start_local' => self::local( (string) $ask['start_utc'], $whole ? 'Y-m-d' : 'Y-m-d H:i:s' ),
						'end_local'   => self::local( (string) $ask['end_utc'], $whole ? 'Y-m-d' : 'Y-m-d H:i:s' ),
						'time_zone'   => ZSCH_Settings::default_tz(),
						'is_all_day'  => $whole,   // where a time was asked for, the hours of an all-day visit would be thrown away
						'_source'     => 'book',
					) );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Scheduler: a time that was agreed to could not be set (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$res = array();
			}
			if ( empty( $res['success'] ) ) {
				$t = self::table();
				$wpdb->query( $wpdb->prepare( "UPDATE `{$t}` SET status = 'open', open_appt = %d, answered_by = 0, answered_at = NULL, answer = '' WHERE id = %d", (int) $row['id'], (int) $ask['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
				return self::fail( ! empty( $res['error'] ) ? (string) $res['error'] : __( 'The visit could not be changed. Try again in a minute.', 'zorderz' ) );
			}
		}
		$ask = self::get( (int) $ask['id'] ) ?: $ask;
		self::tell_asker( $ask, $row );
		return array( 'success' => true, 'ask' => self::view( $ask, ZSCH_Appointments::get_raw( (int) $row['id'] ) ?: $row, $actor_id ) );
	}

	/** Close an open ask in one update; false when somebody was first. */
	private static function take( array $ask, string $status, int $by, string $words = '' ): bool {
		global $wpdb;
		$t = self::table();
		return 1 === (int) $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
			"UPDATE `{$t}` SET status = %s, open_appt = NULL, answered_by = %d, answered_at = %s, answer = %s WHERE id = %d AND status = 'open'", // phpcs:ignore WordPress.DB.PreparedSQL
			$status, $by, self::utc(), $words, (int) $ask['id']
		) );
	}

	private static function close( array $ask, string $status, int $by ): void {
		self::take( $ask, $status, $by );
	}

	/* -------------------------------------------------------------------------------- what happens meanwhile */

	/** Somebody moved the visit: an open ask for it is over. When it was moved to the time that was asked for, that was a yes. */
	public static function on_updated( $appt_id, $payload = array() ): void {
		$ask = self::open_for( (int) $appt_id );   // (the one a yes is just carrying out is not open any more: answer() takes it first)
		$now = $ask ? ZSCH_Appointments::get_raw( (int) $appt_id ) : null;
		if ( ! $now || ( (string) $now['start_utc'] === (string) $ask['was_start_utc'] && (string) $now['end_utc'] === (string) $ask['was_end_utc'] ) ) {
			return;
		}
		$as_asked = 'move' === $ask['kind'] && (string) $now['start_utc'] === (string) $ask['start_utc'] && (string) $now['end_utc'] === (string) $ask['end_utc'];
		self::settle( $ask, $as_asked ? 'yes' : 'gone', (int) ( is_array( $payload ) ? ( $payload['actor'] ?? 0 ) : 0 ), $now );
	}

	/** Somebody took the visit off. */
	public static function on_deleted( $appt_id, $payload = array() ): void {
		$ask = self::open_for( (int) $appt_id );
		if ( $ask ) {
			self::settle( $ask, 'cancel' === $ask['kind'] ? 'yes' : 'gone', (int) ( is_array( $payload ) ? ( $payload['actor'] ?? 0 ) : 0 ), ZSCH_Appointments::get_raw( (int) $appt_id ) ?: array() );
		}
	}

	private static function settle( array $ask, string $status, int $actor, array $row ): void {
		if ( self::take( $ask, $status, $actor ) && $actor !== (int) $ask['asked_by'] ) {
			self::tell_asker( self::get( (int) $ask['id'] ) ?: $ask, $row );
		}
	}

	/** Somebody is not on this visit's work any more (their job went to somebody else): what they asked for goes with them. */
	public static function drop_from( int $appt_id, int $user_id ): void {
		$ask = self::open_for( $appt_id );
		if ( $ask && $user_id > 0 && (int) $ask['asked_by'] === $user_id ) {
			self::close( $ask, 'back', 0 );
		}
	}

	/**
	 * The copy in the owner's own mailbox was moved, or cancelled there: that is asking, too. True when it is taken care of here
	 * and nothing may be written to the visit.
	 */
	public static function from_mailbox( int $owner_id, array $row, string $start_utc, string $end_utc, bool $cancelled ): bool {
		global $wpdb;
		if ( ! self::must_ask( $owner_id, $row ) || ( ! $cancelled && (string) $row['start_utc'] === $start_utc && (string) $row['end_utc'] === $end_utc ) ) {
			return false;   // theirs to change, or only other words of the copy changed
		}
		$t    = self::table();
		$last = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE appointment_id = %d ORDER BY id DESC LIMIT 1", (int) $row['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
		$same = is_array( $last ) && (string) $last['was_start_utc'] === (string) $row['start_utc']
			&& ( $cancelled ? 'cancel' === $last['kind'] : ( (string) $last['start_utc'] === $start_utc && (string) $last['end_utc'] === $end_utc ) );
		if ( ! $same ) {   // a mailbox is read every few minutes: once is asked, and what was answered is not asked again
			self::ask( $owner_id, (int) $row['id'], $cancelled ? 'cancel' : 'move', $start_utc, $end_utc, '', 'mailbox' );
		}
		return true;
	}

	/* ----------------------------------------------------------------------------------------------- reading */

	public static function get( int $id ): ?array {
		global $wpdb;
		$t = self::table();
		$r = $id > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE id = %d", $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
		return is_array( $r ) ? $r : null;
	}

	/** The open ask for one visit, or null. */
	public static function open_for( int $appt_id ): ?array {
		return self::open_for_many( array( $appt_id ) )[ $appt_id ] ?? null;
	}

	/** @return array<int,array> visit id => its open ask. A read that fails is none. */
	public static function open_for_many( array $appt_ids ): array {
		global $wpdb;
		$ids = self::ids( $appt_ids );
		if ( ! $ids ) {
			return array();
		}
		$t    = self::table();
		$rows = $wpdb->get_results( "SELECT * FROM `{$t}` WHERE open_appt IN ( " . implode( ',', $ids ) . ' )', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name; whole numbers only
		return array_column( is_array( $rows ) ? $rows : array(), null, 'appointment_id' );
	}

	/**
	 * What waits: `to_answer`, the open asks this person may answer, the soonest visit first; `mine`, their own open ones, and
	 * those answered in the last days.
	 */
	public static function lists( $viewer_id ): array {
		global $wpdb;
		$viewer_id = (int) $viewer_id;
		$out       = array( 'success' => true, 'to_answer' => array(), 'mine' => array() );
		if ( $viewer_id <= 0 || ! zsch_user_can_write( $viewer_id ) || self::in_privacy_view( $viewer_id ) ) {
			return $out;
		}
		$t = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE `{$t}` SET status = 'late', open_appt = NULL, answered_at = %s WHERE status = 'open' AND was_end_utc < %s", self::utc(), self::utc( self::now() - self::OVER_H * HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
		$open = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE status = 'open' ORDER BY was_start_utc ASC, id ASC LIMIT %d", self::OPEN_MAX ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
		if ( ! is_array( $open ) || '' !== (string) $wpdb->last_error ) {
			return self::fail( __( 'What is asked could not be read just now.', 'zorderz' ) );
		}
		$rows = self::ahead( array_column( $open, 'appointment_id' ) );
		foreach ( $open as $ask ) {
			$row = $rows[ (int) $ask['appointment_id'] ] ?? ZSCH_Appointments::get_raw( (int) $ask['appointment_id'] );
			if ( ! $row || ! empty( $row['deleted_at'] ) || ! self::is_for( (int) $ask['asked_by'], $row ) ) {
				self::close( $ask, 'gone', 0 );   // the visit is gone, or whoever asked is not on it any more
			} elseif ( (int) $ask['asked_by'] === $viewer_id ) {
				$out['mine'][] = self::view( $ask, $row, $viewer_id );
			} elseif ( count( $out['to_answer'] ) < self::LIST_MAX && self::may_answer( $viewer_id, $row, $ask ) ) {
				$out['to_answer'][] = self::view( $ask, $row, $viewer_id );
			}
		}
		self::done();
		$told = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
			"SELECT * FROM `{$t}` WHERE asked_by = %d AND status IN ( 'yes', 'no', 'gone', 'late' ) AND answered_at > %s ORDER BY id DESC LIMIT 10", // phpcs:ignore WordPress.DB.PreparedSQL
			$viewer_id, self::utc( self::now() - self::DAYS_TOLD * DAY_IN_SECONDS )
		), ARRAY_A );
		foreach ( (array) $told as $ask ) {
			$out['mine'][] = self::view( $ask, ZSCH_Appointments::get_raw( (int) $ask['appointment_id'] ) ?: array(), $viewer_id );
		}
		return $out;
	}

	/**
	 * What the sheet, the week and the calendar say about one visit: `asks`, this person asks for another time and does not move
	 * it; `set_words`, who set it; `stays`, it is not theirs to move and cannot be asked about here either, with the reason;
	 * `ask`, the open one, for whoever asked and whoever may answer.
	 */
	public static function parts( int $viewer_id, array $row, ?array $open ): array {
		$out = array( 'asks' => false, 'set_words' => '', 'stays' => '', 'ask' => null );
		if ( ! zsch_user_can_write( $viewer_id ) || self::in_privacy_view( $viewer_id ) ) {
			return $out;
		}
		if ( self::must_ask( $viewer_id, $row ) ) {
			$out['stays'] = self::cannot_ask( $row );
			if ( '' === $out['stays'] ) {
				$out['asks']      = true;
				$out['set_words'] = self::set_words( $row, $viewer_id );
			}
		}
		if ( $open && ( (int) $open['asked_by'] === $viewer_id || self::may_answer( $viewer_id, $row, $open ) ) ) {
			$out['ask'] = self::view( $open, $row, $viewer_id );
		}
		return $out;
	}

	/**
	 * The calendar's rows (ZSCH_Appointments::query()): `asks` and `set_words`, or `stays`, on each visit that is not theirs to move. Only the
	 * team's visits they are on are looked at: nearly every row of a month is somebody else's.
	 */
	public static function mark( array $rows, $viewer_id ): array {
		$viewer_id = (int) $viewer_id;
		if ( $viewer_id <= 0 || ! zsch_user_can_write( $viewer_id ) || self::books( $viewer_id ) || ! self::on() ) {
			return $rows;
		}
		$own = array();
		foreach ( $rows as $i => $r ) {
			if ( is_array( $r ) && 'shared' === (string) ( $r['scope'] ?? '' ) && empty( $r['busy_only'] ) && empty( $r['repeats'] ) && empty( $r['is_instance'] ) && empty( $r['is_override'] )
				&& ( (int) ( $r['owner_user_id'] ?? 0 ) === $viewer_id || in_array( $viewer_id, array_map( 'intval', (array) ( $r['participant_ids'] ?? array() ) ), true ) ) ) {
				$own[ $i ] = (int) $r['id'];
			}
		}
		$raws = self::ahead( $own );
		foreach ( $own as $i => $id ) {
			$parts = isset( $raws[ $id ] ) ? self::parts( $viewer_id, $raws[ $id ], null ) : array();
			if ( ! empty( $parts['asks'] ) || ! empty( $parts['stays'] ) ) {
				$rows[ $i ] = array( 'asks' => $parts['asks'], 'set_words' => $parts['set_words'], 'stays' => $parts['stays'] ) + $rows[ $i ];
			}
		}
		self::done();
		return $rows;
	}

	/** One ask as a person reads it. Never more than the visit itself shows them. */
	public static function view( array $ask, array $row, $viewer_id ): array {
		$viewer_id = (int) $viewer_id;
		$place     = $row ? ZSCH_Booking::place_line( $row, $viewer_id ) : array( 'place' => '', 'project_id' => '' );
		return array(
			'id'          => (int) $ask['id'],
			'appt_id'     => (int) $ask['appointment_id'],
			'kind'        => (string) $ask['kind'],
			'status'      => (string) $ask['status'],
			'who'         => self::name( (int) $ask['asked_by'] ),
			'place'       => $place['place'],
			'project_id'  => $place['project_id'],
			'was'         => self::when( $ask['was_start_utc'], $ask['was_end_utc'] ),
			'wants'       => 'move' === $ask['kind'] ? self::when( $ask['start_utc'], $ask['end_utc'] ) : null,
			'note'        => (string) $ask['note'],
			'mine'        => (int) $ask['asked_by'] === $viewer_id,
			'can_answer'  => 'open' === $ask['status'] && $row && self::may_answer( $viewer_id, $row, $ask ),
			'answered_by' => self::name( (int) $ask['answered_by'] ),
			'answer'      => (string) $ask['answer'],
		);
	}

	/** Two moments in UTC on the business's clock: { date, start, end, label }, or null. */
	public static function when( $start_utc, $end_utc ): ?array {
		if ( null === self::moment( (string) $start_utc ) || null === self::moment( (string) $end_utc ) ) {
			return null;
		}
		$d   = self::local( (string) $start_utc, 'Y-m-d' );
		$to  = self::local( (string) $end_utc, 'Y-m-d' );
		$s   = self::local( (string) $start_utc, 'H:i' );
		$e   = self::local( (string) $end_utc, 'H:i' );
		$all = '00:00' === $s && '23:59' === $e;
		if ( $d !== $to ) {
			$clock = static function ( string $at ) use ( $all ): string {
				return $all ? '' : ', ' . ZSCH_Visits::clock( (int) substr( $at, 0, 2 ) * 60 + (int) substr( $at, 3, 2 ) );
			};
			/* translators: 1: the first day of a visit, with the time it starts at, 2: the last day, with the time it ends at */
			$label = sprintf( __( '%1$s to %2$s', 'zorderz' ), ZSCH_Visits::day_label( $d ) . $clock( $s ), ZSCH_Visits::day_label( $to ) . $clock( $e ) );
		} else {
			$label = ZSCH_Visits::day_label( $d ) . ', ' . ( $all ? __( 'all day', 'zorderz' ) : ZSCH_Visits::range_label( $s, $e ) );
		}
		return array( 'date' => $d, 'start' => $s, 'end' => $e, 'label' => $label );
	}

	private static function local( string $utc, string $format ): string {
		return ( new DateTime( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( ZSCH_Settings::default_tz() ) )->format( $format );
	}

	/** 'Y-m-d H:i:s' in UTC as a unix time, or null. */
	private static function moment( string $utc ): ?int {
		$d = DateTime::createFromFormat( '!Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );
		return $d && $d->format( 'Y-m-d H:i:s' ) === $utc ? $d->getTimestamp() : null;
	}

	private static function words( $s ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( is_scalar( $s ) ? (string) $s : '' ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, self::NOTE_MAX, 'UTF-8' ) : substr( $s, 0, self::NOTE_MAX );
	}

	public static function name( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : false;
		return $u ? (string) $u->display_name : '';
	}

	private static function repeats( array $row ): bool {
		return '' !== trim( (string) ( $row['rrule'] ?? '' ) ) || '' !== trim( (string) ( $row['series_uid'] ?? '' ) );
	}

	/** Whom to ask about a repeating appointment: it is changed by whoever made it. */
	public static function series_words( array $row ): string {
		$by = self::name( (int) ( $row['created_by'] ?? 0 ) );
		return '' !== $by
			/* translators: %s: a person's name */
			? sprintf( __( 'A repeating appointment is changed by whoever made it: ask %s.', 'zorderz' ), $by )
			: __( 'A repeating appointment is changed by whoever made it.', 'zorderz' );
	}

	private static function in_privacy_view( int $uid ): bool {
		return class_exists( 'ZSCH_Privacy_View' ) && ZSCH_Privacy_View::is_on( $uid );
	}

	/* ----------------------------------------------------------------------------------------------- telling */

	public static function alert_types( $router ): void {
		if ( ! is_object( $router ) || ! method_exists( $router, 'register_type' ) ) {
			return;
		}
		$router->register_type( self::ALERT_ASKED, array(
			'label'            => __( 'Somebody asks for another time', 'zorderz' ),
			'description'      => __( 'Somebody would like another time for a visit that was set for them, or to have it taken off.', 'zorderz' ),
			'default_channels' => array( 'in_app', 'push' ),
			'source_plugin'    => 'scheduler',
			'category'         => 'jobs',
			'given'            => true,   // it waits for this very person, or is about their own visit: also told to the field and the shop
		) );
		$router->register_type( self::ALERT_ANSWER, array(
			'label'            => __( 'Your other time: yes or no', 'zorderz' ),
			'description'      => __( 'Somebody answered when you asked for another time for a visit.', 'zorderz' ),
			'default_channels' => array( 'in_app', 'push' ),
			'source_plugin'    => 'scheduler',
			'category'         => 'jobs',
			'given'            => true,   // it waits for this very person, or is about their own visit: also told to the field and the shop
		) );
	}

	/**
	 * Whom to tell: whoever set the time, whoever made the visit, and the asker's crew lead, each when they may answer; and the
	 * administrators. Never the shared device, never an account in Privacy View.
	 *
	 * @return int[]
	 */
	public static function who_answers( array $ask, array $row ): array {
		$ids = array( self::set_by( $row ), (int) ( $row['created_by'] ?? 0 ) );
		if ( class_exists( 'ZDZ_Hierarchy' ) ) {
			$ids[] = (int) ZDZ_Hierarchy::get_lead( (int) $ask['asked_by'] );
		}
		foreach ( ZSCH_Availability::team_members() as $m ) {
			if ( ZSCH_Appointments::viewer_is_admin( (int) $m['user_id'] ) ) {
				$ids[] = (int) $m['user_id'];
			}
		}
		return array_values( array_filter( array_unique( $ids ), static function ( $id ) use ( $ask, $row ) {
			return $id > 0 && self::may_answer( $id, $row, $ask ) && ! self::in_privacy_view( $id );
		} ) );
	}

	private static function send( string $type, int $to, string $title, string $message, string $push, array $ask ): void {
		if ( ! class_exists( 'ZDZ_Alert_Router' ) ) {
			return;
		}
		try {
			ZDZ_Alert_Router::send( $type, $to, $title, $message, array(
				'plugin'    => 'scheduler',
				'source_id' => (int) $ask['id'],
				'sender_id' => (int) $ask['asked_by'],
				'url'       => home_url( '/?zsch_page=1&zsch_asks=1' ),
				'push_body' => $push,   // a locked phone shows neither a place nor a name of a customer
			) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Scheduler: an alert about another time was not sent (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	private static function quoted( string $words ): string {
		/* translators: %s: what somebody wrote */
		return '' !== $words ? ' ' . sprintf( __( '"%s"', 'zorderz' ), $words ) : '';
	}

	private static function tell_who_answers( array $ask, array $row ): void {
		foreach ( self::who_answers( $ask, $row ) as $uid ) {
			$v    = self::view( $ask, $row, $uid );
			$off  = 'cancel' === $v['kind'];
			$who  = '' !== $v['who'] ? $v['who'] : __( 'Somebody', 'zorderz' );
			$was  = (string) ( $v['was']['label'] ?? '' );
			/* translators: 1: day and times asked for, 2: day and times it has */
			$what = $off ? $was . '.' : sprintf( __( '%1$s instead of %2$s.', 'zorderz' ), (string) ( $v['wants']['label'] ?? '' ), $was );
			self::send(
				self::ALERT_ASKED,
				$uid,
				/* translators: %s: a person's name */
				sprintf( $off ? __( '%s asks to have a visit taken off', 'zorderz' ) : __( '%s asks for another time', 'zorderz' ), $who ),
				( '' !== $v['place'] ? $v['place'] . ': ' : '' ) . $what . self::quoted( $v['note'] ) . ' ' . __( 'Open the Schedule to say yes or no.', 'zorderz' ),
				__( 'Tap to say yes or no.', 'zorderz' ),
				$ask
			);
		}
	}

	private static function tell_asker( array $ask, array $row ): void {
		$v   = self::view( $ask, $row, (int) $ask['asked_by'] );
		$off = 'cancel' === $ask['kind'];
		$by  = '' !== $v['answered_by'] ? $v['answered_by'] : __( 'Somebody', 'zorderz' );
		$was = (string) ( $v['was']['label'] ?? '' );
		if ( 'yes' === $ask['status'] ) {
			$title = $off ? __( 'The visit is taken off', 'zorderz' ) : __( 'Yes to your other time', 'zorderz' );
			/* translators: %s: a person's name */
			$say = $off ? sprintf( __( '%s took it off.', 'zorderz' ), $by )
				/* translators: 1: a person's name, 2: day and times */
				: sprintf( __( '%1$s said yes to %2$s.', 'zorderz' ), $by, (string) ( $v['wants']['label'] ?? '' ) );
		} elseif ( 'no' === $ask['status'] ) {
			$title = $off ? __( 'The visit stays', 'zorderz' ) : __( 'The time stays', 'zorderz' );
			/* translators: 1: a person's name, 2: day and times */
			$say = sprintf( __( '%1$s said no. It stays at %2$s.', 'zorderz' ), $by, $was );
		} else {
			$now   = $row && empty( $row['deleted_at'] ) ? self::when( $row['start_utc'] ?? '', $row['end_utc'] ?? '' ) : null;
			$title = __( 'The visit has changed', 'zorderz' );
			$say   = $now
				/* translators: 1: a person's name, 2: day and times */
				? sprintf( __( '%1$s moved it to %2$s. What you asked for is closed. Ask again if you need to.', 'zorderz' ), $by, $now['label'] )
				/* translators: %s: a person's name */
				: sprintf( __( '%s took it off.', 'zorderz' ), $by );
		}
		self::send( self::ALERT_ANSWER, (int) $ask['asked_by'], $title, ( '' !== $v['place'] ? $v['place'] . ': ' : '' ) . $say . self::quoted( $v['answer'] ), __( 'Tap to see it.', 'zorderz' ), $ask );
	}

	/* -------------------------------------------------------------------------------------------------- REST */

	public static function routes(): void {
		if ( ! defined( 'ZDZ_REST_NS' ) || ! class_exists( 'ZSCH_REST' ) ) {
			return;
		}
		foreach ( array(
			'/asks'                         => array( 'GET', 'rest_lists' ),
			'/events/(?P<id>\d+)/ask'       => array( 'POST', 'rest_ask' ),
			'/asks/(?P<id>\d+)/answer'      => array( 'POST', 'rest_answer' ),
			'/asks/(?P<id>\d+)/back'        => array( 'POST', 'rest_back' ),
		) as $path => $r ) {
			register_rest_route( ZDZ_REST_NS . ZSCH_REST::ROUTE_BASE, $path, array(
				'methods'             => $r[0],
				'callback'            => array( __CLASS__, $r[1] ),
				'permission_callback' => array( 'ZSCH_REST', 'can_write' ),
			) );
		}
	}

	public static function rest_lists() {
		return ZSCH_Booking::read( static function ( $uid ) {
			return self::lists( $uid );
		} );
	}

	/** Fields: kind, and for 'move' the day and two times of the business's clock (date, start, end); note; was, the time the sheet showed. */
	public static function rest_ask( $req ) {
		$id   = (int) $req['id'];
		$kind = 'cancel' === $req['kind'] ? 'cancel' : 'move';
		$when = 'move' === $kind ? ZSCH_Booking::check_when( $req['date'] ?? '', $req['start'] ?? '', $req['end'] ?? '' ) : array( 'start_local' => '', 'end_local' => '' );
		$note = $req['note'];
		$was  = $req['was'];
		return ZSCH_Booking::write( static function ( $uid ) use ( $id, $kind, $when, $note, $was ) {
			if ( is_string( $when ) ) {
				return self::fail( $when );
			}
			$row = ZSCH_Appointments::get_raw( $id );
			/* translators: %s: day and times */
			$moved = $row && ZSCH_Appointments::can_view( $uid, $row ) ? ZSCH_Booking::moved_meanwhile( $row, $was, __( 'Somebody moved this visit just now: it is on %s. Ask again if you still want another time.', 'zorderz' ) ) : null;
			if ( $moved ) {
				return $moved;
			}
			$utc = static function ( $local ) {
				return '' !== $local ? ZSCH_Booking::local_to_utc( $local ) : '';
			};
			return self::ask( $uid, $id, $kind, $utc( $when['start_local'] ), $utc( $when['end_local'] ), $note );
		} );
	}

	public static function rest_answer( $req ) {
		$id   = (int) $req['id'];
		$yes  = $req['yes'];
		$note = $req['note'];
		return ZSCH_Booking::write( static function ( $uid ) use ( $id, $yes, $note ) {
			if ( ! in_array( $yes, array( true, false, 1, 0, '1', '0', 'true', 'false' ), true ) ) {
				return self::fail( __( 'Say yes or no.', 'zorderz' ) );   // nothing is no answer
			}
			return self::answer( $uid, $id, rest_sanitize_boolean( $yes ), $note );
		} );
	}

	public static function rest_back( $req ) {
		$id = (int) $req['id'];
		return ZSCH_Booking::write( static function ( $uid ) use ( $id ) {
			return self::back( $uid, $id );
		} );
	}
}
