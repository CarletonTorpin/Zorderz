<?php
/**
 * ZJOB_Book - a visit that somebody who works alone books before there is an estimate: a customer calls, and wants them to come
 * and look, or to fix something small.
 *
 * It is a job like any other, without an estimate behind it, so it stands on home with "Start", "Directions", and "Call", on the
 * schedule, and in Jobs. Once it is finished the next step is asked for, in one question: an estimate, the invoice, or nothing.
 *
 *   zjob_book    who, where, what, and when: makes the job and gives it its time. A time that is taken is asked about once
 *   zjob_move    another day or time for a job, asked about in the same way; and who it is for, where, and what, put right
 *   zjob_pause   the day is over and the work is not: its hours stop, and it waits for its next day
 *   zjob_free    what stands there already, as a question, for a screen that sets a time by itself (estimate-bridge.js)
 *   zjob_off     the visit does not take place: off the calendar too, and the words for the customer
 *   zjob_tell    the words for a customer who gave an email address and no number, sent from here
 *   zjob_visit   the customer of a job, and what it is about, for whoever goes on from there
 *   zjob_billed  the estimate that was written for work that is done already, so that its next step is the invoice
 *   zjob_settled nothing comes after a visit: home stops asking
 *   filter zest_visit_people ( array $rows )   the customers that only a visit knows yet, for Estimates
 *   filter zest_visit_of ( null, $estimate )   the work of an estimate: { job, when, done, started }, for its own page
 *   actions zest_customer_saved, zest_taken_off   the estimate's customer was put right, or the estimate went off the lists: its job follows
 *
 * The screen is assets/js/book.js, which every other screen opens with the event zjob_book.
 *
 * @package Zorderz\Jobs
 */

defined( 'ABSPATH' ) || exit;

final class ZJOB_Book {

	const MAIL = 'Email: ';   // a line of the job's notes: a job has no box for it
	const OPEN = 'zjob_visits_open';   // option: visits that are done while nobody has said what comes next: { job id: when it was done }

	public static function init(): void {
		add_action( 'wp_ajax_zjob_book', array( __CLASS__, 'ajax_book' ) );
		add_action( 'wp_ajax_zjob_move', array( __CLASS__, 'ajax_move' ) );
		add_action( 'wp_ajax_zjob_free', array( __CLASS__, 'ajax_free' ) );
		add_action( 'wp_ajax_zjob_off', array( __CLASS__, 'ajax_off' ) );
		add_action( 'wp_ajax_zjob_pause', array( __CLASS__, 'ajax_pause' ) );
		add_action( 'wp_ajax_zjob_tell', array( __CLASS__, 'ajax_tell' ) );
		add_action( 'wp_ajax_zjob_visit', array( __CLASS__, 'ajax_visit' ) );
		add_action( 'wp_ajax_zjob_billed', array( __CLASS__, 'ajax_billed' ) );
		add_action( 'wp_ajax_zjob_settled', array( __CLASS__, 'ajax_settled' ) );
		add_action( 'zjob_work_finished', array( __CLASS__, 'finished' ), 20, 2 );
		add_action( 'zjob_work_started', array( __CLASS__, 'settled' ), 20 );   // it goes on after all
		add_action( 'wp_ajax_zjob_of_estimates', array( __CLASS__, 'ajax_of_estimates' ) );
		add_filter( 'zest_visit_people', array( __CLASS__, 'people' ) );
		add_filter( 'zest_visit_of', array( __CLASS__, 'of_estimate' ), 10, 2 );
		add_action( 'zest_customer_saved', array( __CLASS__, 'customer_saved' ), 10, 2 );
		add_action( 'zest_taken_off', array( __CLASS__, 'taken_off' ), 10, 2 );
		add_filter( 'zdz_home_day', array( __CLASS__, 'say' ), 30, 2 );
		add_filter( 'zdz_business_so_far', array( __CLASS__, 'so_far' ), 10, 2 );
		add_filter( 'zcam_photo_job', array( __CLASS__, 'photo_job' ), 10, 3 );
		add_filter( 'zcam_photo_job_words', array( __CLASS__, 'photo_words' ), 10, 3 );
		add_filter( 'zsch_appointment_jobs', array( __CLASS__, 'of_appointments' ), 10, 3 );
	}

	/** For one person, who may make jobs, and only with a calendar to put them on. */
	public static function on( int $uid ): bool {
		return $uid > 0 && class_exists( 'ZJOB_Jobs' ) && ZJOB_Jobs::solo() && ZJOB_Jobs::user_can_hand_off( $uid )
			&& class_exists( 'ZJOB_Scheduler' ) && ZJOB_Scheduler::available()
			&& ! ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() );
	}

	/** Filter zdz_home_day: the button beside "New estimate", and the visits that are done and wait for what comes next. */
	public static function say( $day, $uid = 0 ) {
		if ( is_array( $day ) && self::on( (int) $uid ) ) {
			$day['buttons'][] = array( 'label' => __( 'Book a visit', 'zorderz' ), 'event' => 'zjob_book' );
			foreach ( self::unanswered( (int) $uid ) as $id => $who ) {
				/* translators: %s: a customer's name */
				$day['notes'][] = array( 'key' => 'next_' . $id, 'text' => sprintf( __( 'The visit for %s is done. What comes next?', 'zorderz' ), $who ), 'app' => 'jobs', 'open' => array( 'job' => $id ), 'event' => 'zjob_next', 'order' => 7 );
			}
		}
		return $day;
	}

	/* ------------------------------------------------------------------ a visit that is done, and then? */

	private static function open_ones(): array {
		$all = get_option( self::OPEN, array() );
		return is_array( $all ) ? $all : array();
	}

	/** Action zjob_work_finished. What comes next is asked right there; whoever is called away finds the question on home. */
	public static function finished( $id, $uid = 0 ): void {
		$job = self::on( (int) $uid ) ? ZJOB_Jobs::get( (int) $id ) : null;
		if ( $job && 0 === (int) $job['estimate_id'] ) {   // work from an estimate is asked about by Estimates: its invoice
			update_option( self::OPEN, array_slice( array( (int) $id => time() ) + self::open_ones(), 0, 20, true ), false );
		}
	}

	public static function settled( $id ): void {
		$all = self::open_ones();
		if ( isset( $all[ (int) $id ] ) ) {
			unset( $all[ (int) $id ] );
			update_option( self::OPEN, $all, false );
		}
	}

	/** { job id: whose visit it was }, the newest three of the last 30 days. An estimate that was written for them since is an answer. */
	private static function unanswered( int $uid ): array {
		$out = array();
		foreach ( self::open_ones() as $id => $when ) {
			$job = (int) $when > time() - 30 * 86400 && count( $out ) < 3 ? ZJOB_Jobs::get( (int) $id ) : null;
			$who = $job ? (string) ( ( $job['customer_name'] ?? '' ) ?: ( $job['customer_phone'] ?? '' ) ) : '';
			if ( '' !== $who && $uid === (int) $job['assigned_user_id'] && 0 === (int) $job['estimate_id'] && in_array( (string) $job['status'], array( 'done', 'pending_close' ), true )
				&& ! apply_filters( 'zest_written_for', false, (string) $job['customer_name'], (string) $job['customer_phone'], wp_date( 'Y-m-d H:i:s', (int) $when ) ) ) {
				$out[ (int) $id ] = $who;
			}
		}
		return $out;
	}

	public static function ajax_settled(): void {
		$uid = self::asked();
		self::settled( (int) self::mine( $uid )['id'] );
		wp_send_json_success( array( 'ok' => true ) );
	}

	/** Filter zdz_business_so_far: the work that is done. */
	public static function so_far( $rows, $uid = 0 ) {
		global $wpdb;
		$n = ZJOB_Jobs::solo() && (int) $uid > 0 ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_DB::table() . " WHERE status = 'done'" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		if ( is_array( $rows ) && $n > 0 ) {
			$rows[] = array( 'key' => 'done', 'says' => number_format_i18n( $n ), 'label' => _n( 'job done', 'jobs done', $n, 'zorderz' ), 'app' => 'jobs', 'open' => array( 'bucket' => 'past' ), 'order' => 25 );
		}
		return $rows;
	}

	/* ------------------------------------------------------------------ what is asked for */

	private static function asked(): int {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( ! self::on( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This is not open to you.', 'zorderz' ) ), 403 );
		}
		return $uid;
	}

	private static function typed( string $k, int $most ): string {
		$is = isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- asked() checked the nonce
		return mb_substr( trim( class_exists( 'ZEST_Any_Words' ) ? ZEST_Any_Words::plain( $is ) : $is ), 0, $most );   // a number out of a phone's contacts has marks in it that nobody sees
	}

	/** "2027-01-05 10:00", or ''. PURE. */
	public static function moment( string $s ): string {
		if ( 1 !== preg_match( '/\A(\d{4})-(\d\d)-(\d\d)[ T]([01]\d|2[0-3]):([0-5]\d)\z/', $s, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return "$m[1]-$m[2]-$m[3] $m[4]:$m[5]";
	}

	/** What goes into the job's notes: the work on the first line, as on a job from an estimate. PURE. */
	public static function notes( string $what, string $email ): string {
		return trim( $what . ( '' !== $email ? "\n" . self::MAIL . $email : '' ) );
	}

	/** Is this the work itself ("Fix the back gate"), and not the reason to come by ("Look at the back gate", "Estimate for a fence")? PURE. */
	public static function is_work( string $what ): bool {
		return '' !== trim( $what ) && 1 !== preg_match( '/\A\s*(?:take\s+a\s+)?(?:look|see|check|measure?|inspect|come?|visit|meet|talk|discuss|quote?|price?|estimat\w*|give|free)(?:s|ing|ion)?\b/i', $what );
	}

	/** And back: { what, email }. PURE. */
	public static function parts( string $notes ): array {
		$out = array( 'what' => array(), 'email' => '' );
		foreach ( preg_split( '/\R/', $notes ) as $line ) {
			$line = trim( $line );
			if ( 0 === strpos( $line, self::MAIL ) ) {
				$out['email'] = trim( substr( $line, strlen( self::MAIL ) ) );
			} elseif ( '' !== $line ) {
				$out['what'][] = $line;
			}
		}
		$out['what'] = implode( "\n", $out['what'] );
		return $out;
	}

	/** The day, the time, and how long, as they were picked: { start, minutes }. */
	private static function asked_time(): array {
		$start = self::moment( self::typed( 'start_local', 20 ) );
		if ( '' === $start ) {
			wp_send_json_error( array( 'message' => __( 'Pick a day and a time.', 'zorderz' ), 'field' => 'day' ), 400 );
		}
		return array( $start, max( 15, min( 1440, (int) self::typed( 'duration_min', 6 ) ) ) );
	}

	/** What stands there already is said once, as a question. $but: the job that is moved. */
	private static function ask_first( int $uid, string $start, int $min, int $but = 0 ): void {
		$there = '1' !== self::typed( 'sure', 1 ) ? self::taken( $uid, $start, $min, $but ) : '';
		if ( '' !== $there ) {
			wp_send_json_error( array( 'message' => $there, 'taken' => true ), 409 );
		}
	}

	/** zjob_free { start_local, duration_min }: { asks: a question, or '' }. */
	public static function ajax_free(): void {
		$uid                 = self::asked();
		list( $start, $min ) = self::asked_time();
		wp_send_json_success( array( 'asks' => self::taken( $uid, $start, $min ) ) );
	}

	/** zjob_move { id, how, start_local, duration_min, sure } and, where they stood on the screen, { name, phone, address, what }. moved: it has another time now. */
	public static function ajax_move(): void {
		$uid                 = self::asked();
		$job                 = self::mine( $uid );
		list( $start, $min ) = self::asked_time();
		$codes               = '';
		$who                 = self::put_right( $job, $codes );
		$had                 = '' !== (string) $job['scheduled_start_utc'] ? self::local( $job, 'Y-m-d H:i' ) . '/' . self::minutes( $job ) : '';
		$moved               = $had !== $start . '/' . $min;
		if ( $moved ) {
			self::ask_first( $uid, $start, $min, (int) $job['id'] );
		}
		if ( $who ) {
			self::write( (int) $job['id'], $who );
		}
		if ( $moved || $who ) {   // the calendar has the name and the address too
			$set = ZJOB_Jobs::set_schedule( (int) $job['id'], $start, $min, $uid );
			if ( empty( $set['ok'] ) ) {
				wp_send_json_error( array( 'message' => __( 'That did not save. Try again.', 'zorderz' ) ), 400 );
			}
		}
		if ( $who ) {
			if ( (int) $job['estimate_id'] > 0 ) {
				/** One person put the customer of a job right: its estimate has the same customer. @param int $estimate @param array $who { name, phone, address }, what changed @param int $uid */
				do_action( 'zjob_customer_changed', (int) $job['estimate_id'], array_filter( array( 'name' => $who['customer_name'] ?? null, 'phone' => $who['customer_phone'] ?? null, 'address' => $who['customer_address'] ?? null ), static function ( $v ) { return null !== $v; } ), $uid );
			}
		}
		$note = self::keep_way_in( (int) $job['id'], $codes );
		$job  = (array) ZJOB_Jobs::get( (int) $job['id'] );
		wp_send_json_success( self::booked( $job, self::how() ) + array( 'moved' => $moved, 'note' => $note ) );
	}

	/**
	 * What they typed about a visit, and what opens the gate or the door: that is kept with the job, and shown by its button (ZJOB_Sealed).
	 *
	 * @return array{0:string,1:string}
	 */
	private static function way_in( string $what ): array {
		if ( ! class_exists( 'ZJOB_Sealed' ) || ! class_exists( 'ZDZ_Sealed' ) || ! method_exists( 'ZDZ_Sealed', 'apart' ) ) {
			return array( $what, '' );
		}
		list( $work, $codes ) = ZDZ_Sealed::apart( $what );
		return array( $work, implode( "\n", $codes ) );
	}

	/** The code is kept, under its job. What to say where it could not be, or ''. */
	private static function keep_way_in( int $job, string $codes ): string {
		if ( '' === $codes || $job <= 0 ) {
			return '';
		}
		list( , $lost ) = ZJOB_Sealed::keep_all( array( $codes ), array( 'job', (string) $job ) );
		return $lost > 0 ? __( 'The code was not kept: this site cannot lock it away yet. Write it down.', 'zorderz' ) : '';
	}

	/** What was put right on a job, as its columns: only what changed. The work itself only where no estimate says it. $codes: what opens the gate, where that was typed. */
	private static function put_right( array $job, string &$codes ): array {
		$set = array();
		foreach ( array( 'name' => array( 'customer_name', 190 ), 'phone' => array( 'customer_phone', 48 ), 'address' => array( 'customer_address', 250 ) ) as $k => $c ) {
			if ( isset( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- asked() checked the nonce
				$v = str_replace( array( "\r", "\n" ), ' ', self::typed( $k, $c[1] ) );
				if ( $v !== (string) $job[ $c[0] ] ) {
					$set[ $c[0] ] = $v;
				}
			}
		}
		if ( '' === ( $set['customer_name'] ?? (string) $job['customer_name'] ) . ( $set['customer_phone'] ?? (string) $job['customer_phone'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Type who it is for: a name or a phone number.', 'zorderz' ), 'field' => 'name' ), 400 );
		}
		if ( isset( $_POST['what'] ) && 0 === (int) $job['estimate_id'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
			$was                = self::parts( (string) $job['notes'] );
			list( $now, $codes ) = self::way_in( self::typed( 'what', 500 ) );
			if ( $now !== $was['what'] ) {
				$set['notes'] = self::notes( $now, $was['email'] );
			}
		}
		return $set;
	}

	private static function write( int $id, array $set ): void {
		global $wpdb;
		$wpdb->update( ZJOB_DB::table(), $set + array( 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the app's own table
	}

	/** How long a job has on the calendar; 0 without a time. */
	private static function minutes( array $job ): int {
		return '' !== (string) ( $job['scheduled_start_utc'] ?? '' ) ? (int) round( ( strtotime( (string) $job['scheduled_end_utc'] . ' UTC' ) - strtotime( (string) $job['scheduled_start_utc'] . ' UTC' ) ) / 60 ) : 0;
	}

	/** zjob_pause { id }: enough for today. The job is to do again, and its hours stop here; the page asks for the next day. */
	public static function ajax_pause(): void {
		$uid = self::asked();
		$job = self::mine( $uid );
		$did = 'in_progress' === (string) $job['status'] ? ZJOB_Jobs::change_status( (int) $job['id'], 'open', $uid, 'in_progress' ) : array();
		if ( empty( $did['ok'] ) ) {
			wp_send_json_error( array( 'message' => __( 'That did not save. Try again.', 'zorderz' ) ), 409 );
		}
		wp_send_json_success( self::brief( $job ) );
	}

	/**
	 * zjob_tell { id, how, to, text }: the words for a customer who can't be texted, by this site's own email. They were read and may
	 * have been changed; where they go is the address the job has, and no other.
	 */
	public static function ajax_tell(): void {
		$uid  = self::asked();
		$job  = self::mine( $uid );
		$to   = self::mail_of( $job );
		$text = self::typed( 'text', 2000 );
		if ( '' === $to || 0 !== strcasecmp( $to, self::typed( 'to', 190 ) ) || '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'That did not go out. Look at the customer, then try again.', 'zorderz' ) ), 409 );
		}
		$key = 'zjob_told_' . (int) $job['id'];
		if ( get_transient( $key ) === md5( $text ) ) {   // pressed twice
			/* translators: %s: an email address */
			wp_send_json_success( array( 'message' => sprintf( __( 'Sent to %s.', 'zorderz' ), $to ) ) );
		}
		$when  = self::when( $job );
		/* translators: %s: a day and a time */
		$about = 'off' === self::typed( 'how', 8 ) ? __( 'Your visit is cancelled', 'zorderz' ) : ( '' !== $when ? sprintf( __( 'Your visit on %s', 'zorderz' ), $when ) : __( 'Your visit', 'zorderz' ) );
		$sent  = ZEST_Own_Mail::words( $to, $about, $text, $uid );
		if ( empty( $sent['ok'] ) ) {
			wp_send_json_error( array( 'message' => $sent['error'] ), 502 );
		}
		set_transient( $key, md5( $text ), MINUTE_IN_SECONDS );
		/* translators: %s: an email address */
		wp_send_json_success( array( 'message' => sprintf( __( 'Sent to %s.', 'zorderz' ), $to ) ) );
	}

	/** The customer's email address, as the visit or its estimate has it, where this site can send to it; or ''. */
	private static function mail_of( array $job ): string {
		if ( ! class_exists( 'ZEST_Own_Mail' ) || ! class_exists( 'ZEST_Own_Invoice' ) || ! ZEST_Own_Invoice::here() ) {
			return '';
		}
		/** The email address of an estimate's customer. @param string $mail '' @param int $estimate */
		$mail = (int) ( $job['estimate_id'] ?? 0 ) > 0 ? (string) apply_filters( 'zest_mail_of', '', (int) $job['estimate_id'] ) : '';
		$mail = '' !== $mail ? $mail : self::parts( (string) ( $job['notes'] ?? '' ) )['email'];
		return is_email( $mail ) ? $mail : '';
	}

	/* ------------------------------------------------------------------ the estimate a job belongs to */

	/** Filter zest_visit_of: the work of one estimate, for somebody who works alone. */
	public static function of_estimate( $is, $estimate = 0 ) {
		if ( (int) $estimate <= 0 || ! self::on( (int) get_current_user_id() ) ) {
			return $is;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZJOB_DB::table() . " WHERE estimate_id = %d AND status <> 'cancelled' ORDER BY id ASC LIMIT 1", (int) $estimate ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		return $row ? array( 'job' => (int) $row['id'], 'when' => self::when( $row ), 'done' => 'done' === (string) $row['status'], 'started' => 'in_progress' === (string) $row['status'] ) : $is;
	}

	/** Action zest_customer_saved: the customer was put right on the estimate. Their job has the same name, number, and address; one that has none of its own keeps what it has. */
	public static function customer_saved( $estimate, $who = array() ): void {
		$who = is_array( $who ) ? $who : array();
		if ( (int) $estimate <= 0 || ! ZJOB_Jobs::solo() ) {
			return;
		}
		$set = array();
		foreach ( array( 'name' => 'customer_name', 'phone' => 'customer_phone', 'address' => 'customer_address' ) as $k => $c ) {
			if ( isset( $who[ $k ] ) && '' !== trim( (string) $who[ $k ] ) ) {
				$set[ $c ] = trim( (string) $who[ $k ] );
			}
		}
		global $wpdb;
		foreach ( $set ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZJOB_DB::table() . ' WHERE estimate_id = %d', (int) $estimate ), ARRAY_A ) : array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
			if ( array_diff_assoc( $set, array_intersect_key( $r, $set ) ) ) {
				self::write( (int) $r['id'], $set );
				$at = in_array( (string) $r['status'], array( 'open', 'in_progress' ), true ) && (int) $r['scheduled_appt_id'] > 0 ? self::local( $r, 'Y-m-d H:i' ) : '';
				if ( '' !== $at ) {
					ZJOB_Jobs::set_schedule( (int) $r['id'], $at, self::minutes( $r ), (int) get_current_user_id() );   // the same time; the calendar has the name and the address too
				}
			}
		}
	}

	const AWAY = 'zjob_taken_off';   // option: jobs whose estimate is off the lists: { job id: the status it had }

	/** Action zest_taken_off: the estimate went off the lists, or came back, and its job with it. Nothing is deleted. */
	public static function taken_off( $estimate, $back = false ): void {
		$uid = (int) get_current_user_id();
		if ( (int) $estimate <= 0 || ! self::on( $uid ) ) {
			return;
		}
		global $wpdb;
		$all = get_option( self::AWAY, array() );
		$all = is_array( $all ) ? $all : array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, status, scheduled_appt_id, scheduled_start_utc FROM ' . ZJOB_DB::table() . ' WHERE estimate_id = %d ORDER BY id ASC', (int) $estimate ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
			$id = (int) $r['id'];
			if ( $back && isset( $all[ $id ] ) && 'cancelled' === (string) $r['status'] ) {
				self::write( $id, array( 'status' => in_array( $all[ $id ], ZJOB_Jobs::STATUSES, true ) ? $all[ $id ] : 'open' ) );
				unset( $all[ $id ] );
			} elseif ( ! $back && 'cancelled' !== (string) $r['status'] ) {
				if ( 'in_progress' === (string) $r['status'] ) {
					ZJOB_Jobs::change_status( $id, 'open', $uid );   // its clock stops as it does everywhere
				}
				if ( (int) $r['scheduled_appt_id'] > 0 && 'done' !== (string) $r['status'] ) {
					ZJOB_Jobs::clear_schedule( $id, $uid );   // nobody goes there
				}
				$all[ $id ] = 'done' === (string) $r['status'] ? 'done' : 'open';
				self::write( $id, array( 'status' => 'cancelled' ) );
			}
		}
		update_option( self::AWAY, array_slice( $all, -200, null, true ), false );
	}

	/** zjob_off { id }: off the calendar, and the job is cancelled. tell: the words, where the customer still expects somebody. */
	public static function ajax_off(): void {
		$uid   = self::asked();
		$job   = self::mine( $uid );
		$ahead = strtotime( (string) $job['scheduled_start_utc'] . ' UTC' ) > time();
		$say   = self::brief( $job ) + array( 'tell' => $ahead ? self::told( $job, 'off' ) : '' );
		$did   = in_array( (string) $job['status'], array( 'open', 'in_progress' ), true ) ? ZJOB_Jobs::change_status( (int) $job['id'], 'cancelled', $uid, (string) $job['status'] ) : array();
		if ( empty( $did['ok'] ) ) {
			wp_send_json_error( array( 'message' => __( 'That did not save. Try again.', 'zorderz' ) ), 409 );
		}
		if ( (int) $job['scheduled_appt_id'] > 0 ) {
			ZJOB_Jobs::clear_schedule( (int) $job['id'], $uid );
		}
		wp_send_json_success( $say );
	}

	public static function ajax_book(): void {
		$uid   = self::asked();
		$name  = self::typed( 'name', 190 );
		$phone = self::typed( 'phone', 48 );
		$email = sanitize_email( self::typed( 'email', 190 ) );
		$where = str_replace( array( "\r", "\n" ), ' ', self::typed( 'address', 250 ) );
		if ( '' === $name && '' === $phone ) {
			wp_send_json_error( array( 'message' => __( 'Type who it is for: a name or a phone number.', 'zorderz' ), 'field' => 'name' ), 400 );
		}
		list( $start, $min )  = self::asked_time();
		list( $what, $codes ) = self::way_in( self::typed( 'what', 500 ) );
		$note                 = '';
		if ( 0 === self::just_made( $uid, $name, $phone, $start ) ) {   // pressed twice: the time is taken by this very visit
			self::ask_first( $uid, $start, $min );
		}
		$make = static function () use ( $uid, $name, $phone, $what, $email, $where, $start, $min, $codes, &$note ) {
			$same = self::just_made( $uid, $name, $phone, $start );
			if ( $same > 0 ) {
				return $same;   // pressed twice, or the answer got lost on the way
			}
			$id = ZJOB_Jobs::create( array(
				'component'        => self::kind(),
				'customer_name'    => $name,
				'customer_phone'   => $phone,
				'customer_address' => $where,
				'assigned_user_id' => $uid,
				'notes'            => self::notes( $what, $email ),
			), $uid );
			$note = self::keep_way_in( (int) $id, $codes );
			if ( $id > 0 ) {
				$set = ZJOB_Jobs::set_schedule( $id, $start, $min, $uid );
				if ( empty( $set['ok'] ) ) {
					return -$id;
				}
			}
			return $id;
		};
		$id = (int) ( class_exists( 'ZDZ_One_At_A_Time' ) ? ZDZ_One_At_A_Time::with( 'zjob_book_' . $uid, $make, 0 ) : $make() );
		if ( 0 === $id ) {
			wp_send_json_error( array( 'message' => __( 'That did not save. Try again.', 'zorderz' ) ), 400 );
		}
		if ( $id < 0 ) {
			wp_send_json_error( array( 'message' => __( 'It is saved, but its time could not be set. Set it in Jobs.', 'zorderz' ), 'id' => -$id ), 400 );
		}
		self::settled( (int) self::typed( 'after', 12 ) );   // the one they come back for is answered
		$job = (array) ZJOB_Jobs::get( $id );
		wp_send_json_success( self::booked( $job ) + array( 'note' => $note ) );
	}

	/** The kind a visit has. Once prices are on the list the kinds are the things that are sold, and a visit to look at a gate is none of them. */
	private static function kind(): string {
		return 'service';
	}

	/** What one person's job is called, on the calendar and on its page: after the work, never after a kind they did not choose. */
	public static function called( array $job ): string {
		$what = class_exists( 'ZJOB_Home_Day' ) ? ZJOB_Home_Day::what( (string) ( $job['notes'] ?? '' ) ) : '';
		if ( '' !== $what ) {
			return mb_strlen( $what ) > 80 ? rtrim( mb_substr( $what, 0, 79 ), ' ,.;·' ) . '…' : $what;
		}
		return (int) ( $job['estimate_id'] ?? 0 ) > 0 && function_exists( 'zjob_component_label' ) ? zjob_component_label( (string) ( $job['component'] ?? '' ) ) : __( 'Visit', 'zorderz' );
	}

	/** What the page needs to tell the customer: { id, when, name, phone, email }. */
	public static function brief( array $job ): array {
		return array( 'id' => (int) ( $job['id'] ?? 0 ), 'when' => self::when( $job ), 'name' => (string) ( $job['customer_name'] ?? '' ), 'first' => self::first( $job, 'for_you' ), 'phone' => (string) ( $job['customer_phone'] ?? '' ), 'email' => self::mail_of( $job ) );
	}

	/** What the customer is called: 'name' for "Hi ...,", where '' is an answer too, and 'for_you' for the owner's own page. */
	private static function first( array $job, string $how ): string {
		$name = trim( (string) ( $job['customer_name'] ?? '' ) );
		return class_exists( 'ZEST_Greeting' ) ? ZEST_Greeting::$how( $name ) : trim( (string) preg_replace( '/\s.*\z/su', '', $name ) );
	}

	/** It has a day: the same, with the words for the customer, so that the page can show them at once. */
	public static function booked( array $job, string $how = '' ): array {
		return self::brief( $job ) + array( 'text' => self::told( $job, $how ) );
	}

	/**
	 * zjob_of_estimates { ids: "4,7" }: where each of these estimates stands, so that its button says what it does:
	 * { at: { id: { job: its job, or 0, yes: '' | 'yes' | 'billed' | 'no' | 'unsent' | 'off' } } }.
	 */
	public static function ajax_of_estimates(): void {
		self::asked();
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', explode( ',', self::typed( 'ids', 1200 ) ) ) ) ) ), 0, 120 );
		$at  = array();
		if ( $ids ) {
			$yes = (array) apply_filters( 'zest_said_yes', array(), $ids );
			global $wpdb;
			$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$jobs = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT estimate_id, MIN( id ) AS job FROM ' . ZJOB_DB::table() . " WHERE estimate_id IN ( $in ) AND status <> 'cancelled' GROUP BY estimate_id", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app, and one placeholder for each id
			$jobs = array_map( 'intval', array_column( $jobs, 'job', 'estimate_id' ) );
			foreach ( $ids as $id ) {
				$at[ $id ] = array( 'job' => $jobs[ $id ] ?? 0, 'yes' => (string) ( $yes[ $id ] ?? '' ) );
			}
		}
		wp_send_json_success( array( 'at' => (object) $at ) );
	}

	/** The same visit, made in the last two minutes: its id, or 0. */
	private static function just_made( int $uid, string $name, string $phone, string $start ): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, scheduled_start_utc, scheduled_tz FROM ' . ZJOB_DB::table() . " WHERE created_by = %d AND estimate_id = 0 AND customer_name = %s AND customer_phone = %s AND status <> 'cancelled' AND created_at >= %s ORDER BY id DESC LIMIT 3", $uid, $name, $phone, gmdate( 'Y-m-d H:i:s', time() - 120 ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		foreach ( (array) $rows as $r ) {
			if ( self::local( $r, 'Y-m-d H:i' ) === $start ) {
				return (int) $r['id'];
			}
		}
		return 0;
	}

	/** What stands on the calendar at that time already, as a question; or ''. $but: a job that is no reason. */
	private static function taken( int $uid, string $start, int $min, int $but = 0 ): string {
		try {
			$tz   = new DateTimeZone( ZJOB_Scheduler::default_tz() );
			$from = new DateTimeImmutable( $start, $tz );
		} catch ( \Exception $e ) {
			return '';
		}
		$a = $from->getTimestamp();
		$b = $a + 60 * $min;
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT customer_name, notes, scheduled_start_utc, scheduled_end_utc, scheduled_tz FROM ' . ZJOB_DB::table() . " WHERE assigned_user_id = %d AND status IN ( 'open', 'in_progress' ) AND scheduled_start_utc < %s AND scheduled_end_utc > %s AND id <> %d ORDER BY scheduled_start_utc ASC LIMIT 1", $uid, gmdate( 'Y-m-d H:i:s', $b ), gmdate( 'Y-m-d H:i:s', $a ), $but ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		if ( ! $rows ) {
			return self::away( $uid, $from, $min );
		}
		$who = trim( (string) $rows[0]['customer_name'] );
		$who = '' !== $who ? $who : ZJOB_Home_Day::what( (string) $rows[0]['notes'] );
		/* translators: 1: a customer's name, 2: a time such as "10:00 AM" */
		return sprintf( __( 'You have %1$s at %2$s then. Book it anyway?', 'zorderz' ), $who, self::local( $rows[0], self::clock() ) );
	}

	/** Time of their own, or a day off, as the Schedule has it: as a question; or ''. A visit that is over stands in nobody's way. */
	private static function away( int $uid, DateTimeImmutable $from, int $min ): string {
		if ( ! class_exists( 'ZSCH_Booking' ) || ! method_exists( 'ZSCH_Booking', 'free_at' ) || ! class_exists( 'ZSCH_Visits' ) ) {
			return '';
		}
		try {
			$to   = $from->modify( '+' . $min . ' minutes' );
			$utc  = static function ( DateTimeImmutable $d ): string { return $d->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ); };
			$rows = ZSCH_Appointments::busy_rows_for( array( $uid ), $utc( $from ), $utc( $to ) );
			$jobs = self::of_appointments( array(), array_column( $rows, 'id' ), $uid, true );
			$own  = array_values( array_filter( $rows, static function ( $r ) use ( $jobs ) { return ! isset( $jobs[ (int) $r['id'] ] ); } ) );
			$is   = ZSCH_Booking::free_at( array( $uid ), $from->format( 'Y-m-d H:i' ), $to->format( 'Y-m-d H:i' ) )[ $uid ] ?? array();
			$clock = static function ( string $at ) use ( $from ): string { return ( new DateTimeImmutable( $at, new DateTimeZone( 'UTC' ) ) )->setTimezone( $from->getTimezone() )->format( 'H:i' ); };
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs, is that time free: ' . $e->getMessage() );
			return '';
		}
		if ( 'off' === ( $is['state'] ?? '' ) ) {
			/* translators: %s: a day such as "Tuesday, January 5" */
			return sprintf( __( 'You have %s off. Book it anyway?', 'zorderz' ), wp_date( self::days( 'l, F j' ), $from->getTimestamp(), $from->getTimezone() ) );
		}
		if ( $own ) {
			$when = ! empty( $own[0]['is_all_day'] ) ? ZSCH_Visits::range_label( '00:00', '24:00' ) : ZSCH_Visits::range_label( $clock( (string) $own[0]['start_utc'] ), $clock( (string) $own[0]['end_utc'] ) );
		} elseif ( ! $rows && 'busy' === ( $is['state'] ?? '' ) ) {   // a calendar that is connected
			$when = ZSCH_Visits::range_label( (string) $is['start'], (string) $is['end'] );
		} else {
			return '';
		}
		/* translators: %s: times such as "1 to 2 PM", or "all day" */
		return sprintf( __( 'You are busy then (%s). Book it anyway?', 'zorderz' ), $when );
	}

	/** Which job is an appointment the time of? For the calendar of one person, where a press on a visit opens the job. */
	public static function of_appointments( $jobs, $ids, $uid, bool $cancelled = false ) {
		$jobs = is_array( $jobs ) ? $jobs : array();
		$ids  = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( ! $ids || ! self::on( (int) $uid ) ) {
			return $jobs;
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, scheduled_appt_id FROM ' . ZJOB_DB::table() . " WHERE scheduled_appt_id IN ( $in )" . ( $cancelled ? '' : " AND status <> 'cancelled'" ) . ' ORDER BY id ASC', $ids ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app, and one placeholder for each id
			$jobs[ (int) $r['scheduled_appt_id'] ] = (int) $r['id'];
		}
		return $jobs;
	}

	/* ------------------------------------------------------------------ the time in words */

	private static function clock(): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'time_format' ) ? (string) ZDZ_Business_Profile::time_format() : 'g:i A';
	}

	/** A day's format as the business writes its dates. */
	private static function days( string $format ): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? (string) ZDZ_Business_Profile::date_text( $format ) : $format;
	}

	/** A job's start on its own clock. */
	private static function local( array $job, string $format ): string {
		$s = (string) ( $job['scheduled_start_utc'] ?? '' );
		if ( '' === $s ) {
			return '';
		}
		try {
			$tz = new DateTimeZone( '' !== (string) ( $job['scheduled_tz'] ?? '' ) ? (string) $job['scheduled_tz'] : ZJOB_Scheduler::default_tz() );
			$at = new DateTimeImmutable( $s, new DateTimeZone( 'UTC' ) );
			return function_exists( 'wp_date' ) ? (string) wp_date( $format, $at->getTimestamp(), $tz ) : $at->setTimezone( $tz )->format( $format );
		} catch ( \Exception $e ) {
			return '';
		}
	}

	private static function when( array $job ): string {
		/* translators: 1: a day such as "Tuesday, January 5", 2: a time such as "10:00 AM" */
		return '' === (string) ( $job['scheduled_start_utc'] ?? '' ) ? '' : sprintf( __( '%1$s at %2$s', 'zorderz' ), self::local( $job, self::days( 'l, F j' ) ), self::local( $job, self::clock() ) );
	}

	/** What is told about the visit: '' it is booked, 'moved', or 'on' (the work goes on that day). */
	private static function how(): string {
		$how = self::typed( 'how', 8 );
		return in_array( $how, array( 'moved', 'on' ), true ) ? $how : '';
	}

	/** What the customer is told, for the phone's own Messages. Nothing goes out from here. $how: '' it is booked, 'moved', 'on' (the work goes on that day), or 'off'. */
	private static function told( array $job, string $how = '' ): string {
		$first = self::first( $job, 'name' );
		$us    = class_exists( 'ZDZ_Setup' ) && ZDZ_Setup::named() && class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : '';
		$me    = trim( (string) ( wp_get_current_user()->first_name ?? '' ) );
		/* translators: 1: the owner's first name, 2: the business */
		$us    = '' !== $us && '' !== $me && false === mb_stripos( $us, $me ) ? sprintf( __( '%1$s from %2$s', 'zorderz' ), $me, $us ) : $us;
		$when  = self::when( $job );
		/* translators: %s: the customer's first name */
		$hi = '' !== $first ? sprintf( __( 'Hi %s,', 'zorderz' ), $first ) : __( 'Hi,', 'zorderz' );
		if ( 'off' === $how ) {
			/* translators: 1: the business, 2: a day and a time */
			$is = '' !== $us ? sprintf( __( 'this is %1$s. Your visit on %2$s is cancelled.', 'zorderz' ), $us, $when )
				/* translators: %s: a day and a time */
				: sprintf( __( 'your visit on %s is cancelled.', 'zorderz' ), $when );
			return $hi . ' ' . $is . "\n" . __( 'If you would like another day, just answer here.', 'zorderz' );
		}
		if ( 'on' === $how ) {
			/* translators: 1: the business, 2: a day and a time */
			$is = '' !== $us ? sprintf( __( 'this is %1$s. I will be back on %2$s.', 'zorderz' ), $us, $when )
				/* translators: %s: a day and a time */
				: sprintf( __( 'I will be back on %s.', 'zorderz' ), $when );
			return $hi . ' ' . $is . "\n" . __( 'If that does not work, just answer here.', 'zorderz' );
		}
		if ( 'moved' === $how ) {
			/* translators: 1: the business, 2: a day and a time */
			$is = '' !== $us ? sprintf( __( 'this is %1$s. Your visit is now on %2$s.', 'zorderz' ), $us, $when )
				/* translators: %s: a day and a time */
				: sprintf( __( 'your visit is now on %s.', 'zorderz' ), $when );
		} else {
			/* translators: 1: the business, 2: a day and a time */
			$is = '' !== $us ? sprintf( __( 'this is %1$s. Your visit is booked for %2$s.', 'zorderz' ), $us, $when )
				/* translators: %s: a day and a time */
				: sprintf( __( 'your visit is booked for %s.', 'zorderz' ), $when );
		}
		$at = trim( (string) ( $job['customer_address'] ?? '' ) );
		return $hi . ' ' . $is . ( '' !== $at ? "\n" . $at : '' ) . "\n" . __( 'If that does not work, just answer here.', 'zorderz' );
	}

	/* ------------------------------------------------------------------ going on from a visit */

	/** One of their own jobs, or nothing. */
	private static function mine( int $uid ): array {
		$job = ZJOB_Jobs::get( (int) self::typed( 'id', 12 ) );
		if ( ! $job || (int) $job['assigned_user_id'] !== $uid ) {
			wp_send_json_error( array( 'message' => __( 'That job is not there any more.', 'zorderz' ) ), 404 );
		}
		return $job;
	}

	/** "1 h 20 min", or '' where nobody writes the hours down. */
	private static function took( int $id ): string {
		$min = (int) apply_filters( 'zjob_work_took', 0, $id );
		if ( $min < 1 ) {
			return '';
		}
		/* translators: 1: hours, 2: minutes */
		return $min < 60 ? sprintf( __( '%d min', 'zorderz' ), $min ) : ( 0 === $min % 60 ? sprintf( __( '%d h', 'zorderz' ), intdiv( $min, 60 ) ) : sprintf( __( '%1$d h %2$d min', 'zorderz' ), intdiv( $min, 60 ), $min % 60 ) );
	}

	public static function ajax_visit(): void {
		$uid = self::asked();
		$job = self::mine( $uid );
		$p   = self::parts( (string) $job['notes'] );
		$at  = class_exists( 'ZEST_Usual' ) ? ZEST_Usual::address_parts( (string) $job['customer_address'] ) : array( 'street' => (string) $job['customer_address'] );
		wp_send_json_success( array(
			'id'       => (int) $job['id'],
			'work'     => self::is_work( $p['what'] ) ? $p['what'] : '',
			'estimate' => (int) $job['estimate_id'],
			'bill'     => (int) $job['estimate_id'] > 0 ? apply_filters( 'zest_bill_of', null, (int) $job['estimate_id'] ) : null,
			'person'   => array( 'name' => (string) $job['customer_name'], 'phone' => (string) $job['customer_phone'], 'email' => '' !== $p['email'] ? $p['email'] : self::mail_of( $job ) ) + $at,
			'address'  => (string) $job['customer_address'],
			'what'     => $p['what'],
			'when'     => self::when( $job ),
			'day'      => self::local( $job, 'Y-m-d' ),
			'time'     => self::local( $job, 'H:i' ),
			'min'      => self::minutes( $job ),
			'text'     => self::told( $job, self::how() ),
			'done'     => 'done' === (string) $job['status'],
			'took'     => self::took( (int) $job['id'] ),
		) );
	}

	/** The estimate was written after the work: the visit is its job, and it is done. */
	public static function ajax_billed(): void {
		$uid = self::asked();
		$job = self::mine( $uid );
		$est = (int) self::typed( 'estimate_id', 12 );
		if ( (int) $job['estimate_id'] > 0 || $est <= 0 || ! apply_filters( 'zest_may_open', false, $est, $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'That did not save. Try again.', 'zorderz' ) ), 400 );
		}
		global $wpdb;
		$wpdb->update( ZJOB_DB::table(), array( 'estimate_id' => $est, 'estimate_line_sig' => ZJOB_Jobs::WHOLE, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $job['id'], 'estimate_id' => 0 ), array( '%d', '%s', '%s' ), array( '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the app's own table
		wp_send_json_success( array( 'id' => (int) $job['id'] ) );
	}

	/* ------------------------------------------------------------------ a photo taken while a job goes on */

	/** Filter zcam_photo_job: the one job this person has started, for a photo of today. Two at once: nobody knows which. */
	public static function photo_job( $job, $uid = 0, $taken = '' ): int {
		if ( (int) $job > 0 || (int) $uid <= 0 || ! ZJOB_Jobs::solo() ) {
			return (int) $job;
		}
		$at = '' !== (string) $taken ? strtotime( (string) $taken ) : false;
		if ( $at && abs( time() - $at ) > 16 * HOUR_IN_SECONDS ) {   // the clock of a phone may be of another zone
			return 0;
		}
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . ZJOB_DB::table() . " WHERE assigned_user_id = %d AND status = 'in_progress' ORDER BY id DESC LIMIT 2", (int) $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		return 1 === count( $ids ) ? (int) $ids[0] : 0;
	}

	/** Filter zcam_photo_job_words. */
	public static function photo_words( $words, $job = 0, $uid = 0 ): string {
		$row  = (int) $job > 0 && ZJOB_Jobs::solo() ? ZJOB_Jobs::get( (int) $job ) : null;
		$name = $row && (int) $row['assigned_user_id'] === (int) $uid ? trim( (string) $row['customer_name'] ) : '';
		/* translators: %s: a customer's name */
		return '' !== $name ? sprintf( __( 'Saved to the job for %s.', 'zorderz' ), $name ) : (string) $words;
	}

	/* ------------------------------------------------------------------ the customers a visit knows */

	/**
	 * Filter zest_visit_people: the customers of visits, newest first, as Estimates keeps its own (ZEST_Usual::people()), each
	 * with what the visit was. Only where one person works.
	 */
	public static function people( $rows ): array {
		$rows = is_array( $rows ) ? $rows : array();
		if ( ! class_exists( 'ZJOB_Jobs' ) || ! ZJOB_Jobs::solo() ) {
			return $rows;
		}
		global $wpdb;
		$jobs = (array) $wpdb->get_results( 'SELECT id, estimate_id, customer_name, customer_phone, customer_address, notes, status, created_at, scheduled_start_utc, scheduled_tz FROM ' . ZJOB_DB::table() . " WHERE status <> 'cancelled' AND customer_name <> '' ORDER BY id DESC LIMIT 300", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		foreach ( $jobs as $j ) {
			$p      = self::parts( (string) $j['notes'] );
			$rows[] = array(
				'name'     => (string) $j['customer_name'],
				'phone'    => (string) $j['customer_phone'],
				'email'    => $p['email'],
				'address'  => (string) $j['customer_address'],
				'job'      => (int) $j['id'],
				'estimate' => (int) $j['estimate_id'],
				'what'     => ZJOB_Home_Day::what( $p['what'] ),
				'status'   => (string) $j['status'],
				'when'     => self::local( $j, self::days( 'M j' ) ),
				'at'       => '' !== (string) $j['scheduled_start_utc'] ? (string) $j['scheduled_start_utc'] : (string) $j['created_at'],
			);
		}
		return $rows;
	}

	/* ------------------------------------------------------------------ the screen */

	public static function assets( int $uid ): void {
		if ( ! self::on( $uid ) ) {
			return;
		}
		wp_enqueue_script( 'zjob-book', ZJOB_URL . 'assets/js/book.js', array( 'zjob-nav' ), zjob_asset_ver( 'assets/js/book.js' ), true );
		wp_localize_script( 'zjob-book', 'zjobBook', array( 'text' => self::words() ) );
	}

	public static function words(): array {
		return array(
			'title'     => __( 'Book a visit', 'zorderz' ),
			'who'       => __( 'Who is it for?', 'zorderz' ),
			'whoLike'   => __( 'Riley Reed, or paste their message', 'zorderz' ),
			'known'     => __( 'Somebody you know?', 'zorderz' ),
			'phone'     => __( 'Phone', 'zorderz' ),
			'address'   => __( 'Address', 'zorderz' ),
			'what'      => __( 'What is it about?', 'zorderz' ),
			'whatLike'  => __( 'Look at the back door', 'zorderz' ),
			'optional'  => __( 'optional', 'zorderz' ),
			'day'       => __( 'Day', 'zorderz' ),
			'time'      => __( 'Time', 'zorderz' ),
			'long'      => __( 'How long', 'zorderz' ),
			/* translators: %s: 30 or 45 */
			'mins'      => __( '%s minutes', 'zorderz' ),
			'hour'      => __( '1 hour', 'zorderz' ),
			/* translators: %s: a number such as "1.5" */
			'hours'     => __( '%s hours', 'zorderz' ),
			'cancel'    => __( 'Cancel', 'zorderz' ),
			'book'      => __( 'Book it', 'zorderz' ),
			'anyway'    => __( 'Book it anyway', 'zorderz' ),
			'own'       => __( 'Block time for yourself', 'zorderz' ),
			'whenGo'    => __( 'When do you go?', 'zorderz' ),
			'noDay'     => __( 'No day yet', 'zorderz' ),
			'change'    => __( 'Change the visit', 'zorderz' ),
			'save'      => __( 'Save', 'zorderz' ),
			'saved'     => __( 'Saved.', 'zorderz' ),
			'goOn'      => __( 'When do you go on?', 'zorderz' ),
			/* translators: %s: a length of time, "1 h 20 min" */
			'soFar'     => __( '%s so far.', 'zorderz' ),
			/* translators: %s: a day and a time */
			'moved'     => __( 'Moved to %s', 'zorderz' ),
			'dayGone'   => __( 'It has no day now.', 'zorderz' ),
			'off'       => __( 'The visit is cancelled.', 'zorderz' ),
			'past'      => __( 'That time is over. Pick another one.', 'zorderz' ),
			'failed'    => __( 'That did not save. Try again.', 'zorderz' ),
			/* translators: %s: a day and a time */
			'booked'    => __( 'Booked for %s', 'zorderz' ),
			/* translators: %s: the customer's first name */
			'tell'      => __( 'Tell %s?', 'zorderz' ),
			'tellThem'  => __( 'Tell the customer?', 'zorderz' ),
			/* translators: %s: the customer's first name */
			'whyName'   => __( 'So your text to %s says who is coming.', 'zorderz' ),
			'whyNameAny' => __( 'So your text says who is coming.', 'zorderz' ),
			/* translators: %s: the customer's first name */
			'whyMail'   => __( 'So your email to %s says who is coming.', 'zorderz' ),
			'tellSays'  => __( 'Messages opens with these words. You press send there.', 'zorderz' ),
			'open'      => __( 'Open Messages', 'zorderz' ),
			/* translators: %s: an email address */
			'mailSays'  => __( 'It goes to %s by email.', 'zorderz' ),
			'mail'      => __( 'Send it', 'zorderz' ),
			'done'      => __( 'Done', 'zorderz' ),
			'notNow'    => __( 'Not now', 'zorderz' ),
			'finished'  => __( 'Finished', 'zorderz' ),
			/* translators: %s: a customer's name */
			'nextFor'   => __( 'What comes next for %s?', 'zorderz' ),
			'next'      => __( 'What comes next?', 'zorderz' ),
			'estimate'  => __( 'Write the estimate', 'zorderz' ),
			'estimateSays' => __( 'You looked at it, and they want a price.', 'zorderz' ),
			'bill'      => __( 'Make the invoice', 'zorderz' ),
			'billSays'  => __( 'The work is done, and they can pay.', 'zorderz' ),
			'nothing'   => __( 'Nothing more', 'zorderz' ),
			'again'     => __( 'Book another visit', 'zorderz' ),
			'againSays' => __( 'You have to come back.', 'zorderz' ),
			'billNow'   => __( 'Make the invoice now?', 'zorderz' ),
			'sendNow'   => __( 'Send the invoice now?', 'zorderz' ),
			'sendIt'    => __( 'Send the invoice', 'zorderz' ),
			'didPay'    => __( 'Did they pay?', 'zorderz' ),
			'notYet'    => __( 'Not yet', 'zorderz' ),
			'record'    => __( 'Record a payment', 'zorderz' ),
			/* translators: %s: an amount of money */
			'toCome'    => __( '%s is still to come.', 'zorderz' ),
			'allPaid'   => __( 'It is done, and it is paid.', 'zorderz' ),
			'add'       => __( 'Add something first', 'zorderz' ),
			'later'     => __( 'Later', 'zorderz' ),
			/* translators: %s: a length of time, "1 h 20 min" */
			'took'      => __( 'It took %s.', 'zorderz' ),
		);
	}
}
