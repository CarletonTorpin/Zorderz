<?php
/**
 * ZSCH_Book_Assets — the page files of the booking sheet and the week board, and
 * the words and settings they read.
 *
 *   zsch-visits-js        what they share: one way to ask the server, and days and
 *                         times written as the server writes them (ZSCHVisits)
 *   zsch-book-js          the booking sheet (ZSCHBook)
 *   zsch-schedule-button  the listener behind every `data-zdz-schedule` button
 *   zsch-board-js         the week by person (ZSCHBoard), loaded with the Schedule
 *
 * The sheet and the listener load on every page of the app for a signed-in person
 * who may book, because a job, a Project or the week may ask for them. Who may be
 * booked, which times are free and where the visit is are always the server's
 * answer; nothing here is a permission. The shared device never gets them. An
 * account in Privacy View gets them only while an administrator has opened booking
 * to it, and asks through admin-ajax with its own nonce.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Book_Assets {

	/** Hook once, after the theme has registered its own scripts (10). */
	public static function boot(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 21 );
	}

	/** Does this person get the booking sheet and the launch buttons? */
	public static function should_load( $uid = 0 ): bool {
		if ( is_admin() || ! is_user_logged_in() ) {
			return false;
		}
		$uid = $uid ? (int) $uid : (int) get_current_user_id();
		if ( ! zsch_user_has_access( $uid ) || ! zsch_user_can_write( $uid ) ) {
			return false;
		}
		return ! self::in_privacy_view( $uid ) || 'book' === ZSCH_Privacy_View::mode();
	}

	private static function in_privacy_view( int $uid ): bool {
		return class_exists( 'ZSCH_Privacy_View' ) && ZSCH_Privacy_View::is_on( $uid );
	}

	public static function enqueue(): void {
		if ( ! self::should_load() ) {
			return;
		}
		self::shared();
		wp_enqueue_style( 'zsch-book-css', ZSCH_PLUGIN_URL . 'assets/css/book.css', array(), self::ver( 'assets/css/book.css' ) );
		wp_enqueue_script( 'zsch-book-js', ZSCH_PLUGIN_URL . 'assets/js/book.js', array( 'zsch-visits-js' ), self::ver( 'assets/js/book.js' ), true );
		wp_enqueue_script( 'zsch-schedule-button', ZSCH_PLUGIN_URL . 'assets/js/schedule-button.js', array( 'zsch-visits-js', 'zsch-book-js' ), self::ver( 'assets/js/schedule-button.js' ), true );
	}

	/** The week board's files, asked for by the Schedule as it draws itself. */
	public static function enqueue_board(): void {
		self::shared();
		wp_enqueue_style( 'zsch-board-css', ZSCH_PLUGIN_URL . 'assets/css/board.css', array(), self::ver( 'assets/css/board.css' ) );
		wp_enqueue_script( 'zsch-board-js', ZSCH_PLUGIN_URL . 'assets/js/board.js', array( 'zsch-visits-js' ), self::ver( 'assets/js/board.js' ), true );
	}

	/** The platform's kit (requests, the sheet, toasts), for a page of ours the theme does not put it on. */
	public static function enqueue_kit(): void {
		if ( wp_script_is( 'zdz-kit-js', 'enqueued' ) || ! file_exists( get_template_directory() . '/assets/js/zdz-kit.js' ) ) {
			return;
		}
		foreach ( array( 'css', 'js' ) as $kind ) {
			$file = '/assets/' . $kind . '/zdz-kit.' . $kind;
			$ver  = (string) @filemtime( get_template_directory() . $file );
			if ( 'css' === $kind ) {
				wp_enqueue_style( 'zdz-kit-css', get_template_directory_uri() . $file, array(), $ver );
			} else {
				wp_enqueue_script( 'zdz-kit-js', get_template_directory_uri() . $file, array(), $ver, true );
			}
		}
		wp_add_inline_script( 'zdz-kit-js', 'window.zdzData=Object.assign(' . wp_json_encode( array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) ) ) . ',window.zdzData||{});', 'before' );
	}

	/** The shared file and its data, once on a page. */
	private static function shared(): void {
		if ( wp_script_is( 'zsch-visits-js', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_script( 'zsch-visits-js', ZSCH_PLUGIN_URL . 'assets/js/visits.js', array(), self::ver( 'assets/js/visits.js' ), true );
		wp_localize_script( 'zsch-visits-js', 'zschVisits', self::page_data( (int) get_current_user_id() ) );
	}

	/** A file's address changes whenever the file does, so no cache keeps an old one. */
	public static function ver( string $file ): string {
		$at = ZSCH_PLUGIN_DIR . $file;
		return ZSCH_VERSION . ( file_exists( $at ) ? '.' . filemtime( $at ) : '' );
	}

	/** Everything the two pages read that is not an answer to a request. */
	public static function page_data( int $uid ): array {
		$pv = self::in_privacy_view( $uid );
		return ZSCH_Visits::page_data() + array(
			'me'       => $uid,
			'tz'       => ZSCH_Settings::default_tz(),
			'home'     => esc_url_raw( home_url( '/' ) ),
			'crew_max' => ZSCH_Booking::MAX_CREW,
			'words'    => self::words(),
			'restUrl'  => $pv ? '' : ZSCH_REST::base_url(),
			'nonce'    => $pv ? '' : wp_create_nonce( 'wp_rest' ),
			'pv'       => $pv,
			'pvNonce'  => $pv ? wp_create_nonce( ZSCH_Privacy_View::NONCE ) : '',
		);
	}

	/** The words of the sheet and the board, in the site's language. */
	public static function words(): array {
		return array(
			// both
			'close'          => __( 'Close', 'zorderz' ),
			'done'           => __( 'Done', 'zorderz' ),
			'failed'         => __( 'That did not work. Try again.', 'zorderz' ),
			'odd'            => __( 'The server sent something unexpected. Try again.', 'zorderz' ),
			'no_kit'         => __( 'The Schedule cannot reach the server from this page. Reload it and try again.', 'zorderz' ),
			'pv_closed'      => __( 'Not available in Privacy View.', 'zorderz' ),
			'no_editor'      => __( 'The calendar could not be opened from here.', 'zorderz' ),
			'am'             => __( 'AM', 'zorderz' ),
			'pm'             => __( 'PM', 'zorderz' ),
			'midnight'       => __( 'midnight', 'zorderz' ),
			'all_day'        => __( 'all day', 'zorderz' ),
			/* translators: 1: start time or first day, 2: end time or last day ("2 to 4 PM", "Nov 23 to 29") */
			'to'             => __( '%1$s to %2$s', 'zorderz' ),
			/* translators: %s: times ("Busy 9 to 10 AM") */
			'busy'           => __( 'Busy %s', 'zorderz' ),
			'off'            => __( 'Off', 'zorderz' ),
			'free'           => __( 'Free', 'zorderz' ),
			/* translators: %s: a person's name */
			'you'            => __( '%s (you)', 'zorderz' ),
			'book'           => __( 'Book', 'zorderz' ),
			'move'           => __( 'Move', 'zorderz' ),

			// the sheet
			'getting'        => __( 'Getting the job\'s details…', 'zorderz' ),
			'no_job'         => __( 'That job could not be opened for booking.', 'zorderz' ),
			'gone'           => __( 'That visit is not there any more.', 'zorderz' ),
			'move_title'     => __( 'Move this visit', 'zorderz' ),
			'already_title'  => __( 'Already booked', 'zorderz' ),
			'booked_title'   => __( 'Booked', 'zorderz' ),
			'moved_title'    => __( 'Moved', 'zorderz' ),
			'cancelled_title' => __( 'Cancelled', 'zorderz' ),
			/* translators: 1: day, 2: times */
			'booked_for'     => __( 'Booked for %1$s, %2$s.', 'zorderz' ),
			/* translators: 1: day, 2: times */
			'already_yours'  => __( 'Already booked for %1$s, %2$s. You can move it.', 'zorderz' ),
			/* translators: 1: day, 2: times, 3: a person's initials */
			'already_theirs' => __( 'Already booked for %1$s, %2$s, with %3$s.', 'zorderz' ),
			/* translators: 1: day, 2: times */
			'already'        => __( 'Already booked for %1$s, %2$s.', 'zorderz' ),
			/* translators: %s: day and time */
			'suggested'      => __( 'Suggested: %s', 'zorderz' ),
			'who'            => __( 'Who', 'zorderz' ),
			'day'            => __( 'Day', 'zorderz' ),
			'time'           => __( 'Time', 'zorderz' ),
			'start'          => __( 'Start', 'zorderz' ),
			'end'            => __( 'End', 'zorderz' ),
			'note'           => __( 'Note (optional)', 'zorderz' ),
			'note_hint'      => __( 'For the crew, not the customer', 'zorderz' ),
			'pick_day'       => __( 'Or pick a day', 'zorderz' ),
			'lead'           => __( 'Lead', 'zorderz' ),
			'helper'         => __( 'Helper', 'zorderz' ),
			'installs'       => ZSCH_Visits::person_label(),
			'nobody'         => __( 'There is nobody on the team you can book.', 'zorderz' ),
			'crew_pick'      => __( 'Pick who goes.', 'zorderz' ),
			'crew_first'     => __( 'The first one picked leads; the others help.', 'zorderz' ),
			'lead_gone'      => ZSCH_Booking::lead_gone(),
			'lead_gone_ask'  => __( 'Whoever it was booked for is no longer on the Schedule. An administrator can cancel it, so that it can be booked again for somebody else.', 'zorderz' ),
			'crew_handover'  => __( 'To hand this visit to someone else, cancel it and book again.', 'zorderz' ),
			/* translators: %s: a number of hours ("2.5 h busy") */
			'hours_busy'     => __( '%s h busy', 'zorderz' ),
			'day_off'        => __( 'Marked as a day off.', 'zorderz' ),
			'unread'         => __( 'Busy times could not be read just now.', 'zorderz' ),
			/* translators: %s: times */
			'clash'          => __( 'This overlaps busy time (%s). You can still book it.', 'zorderz' ),
			'clash_off'      => __( 'That is a day off. You can still book it.', 'zorderz' ),
			'passed'         => __( 'That time has passed. You can still book it.', 'zorderz' ),
			/* translators: 1: how long the visit is ("2 hours"), 2: a time ("8 AM") */
			'no_room'        => __( 'There is no room for %1$s after %2$s that day.', 'zorderz' ),
			/* translators: %1$s: how long the visit is ("2 hours") */
			'no_room_today'  => __( 'There is no room left for %1$s today.', 'zorderz' ),
			/* translators: %d: a number of minutes */
			'n_minutes'      => __( '%d minutes', 'zorderz' ),
			'one_hour'       => __( '1 hour', 'zorderz' ),
			/* translators: %s: a number of hours, more than one ("2", "2.5") */
			'n_hours'        => __( '%s hours', 'zorderz' ),
			'need_day'       => __( 'Pick a day.', 'zorderz' ),
			'need_end'       => __( 'The end has to be after the start.', 'zorderz' ),
			'booking'        => __( 'Booking…', 'zorderz' ),
			'moving'         => __( 'Moving…', 'zorderz' ),
			'not_booked'     => __( 'That was not booked. Try again.', 'zorderz' ),
			'not_moved'      => __( 'That was not moved. Try again.', 'zorderz' ),
			'overlap'        => __( 'This overlaps time on a connected calendar.', 'zorderz' ),
			'undo'           => __( 'Undo', 'zorderz' ),
			'undone'         => __( 'Undone. The visit is removed.', 'zorderz' ),
			'cancel'         => __( 'Cancel visit', 'zorderz' ),
			'cancel_sure'    => __( 'Yes, cancel this visit', 'zorderz' ),
			'cancelled'      => __( 'Visit cancelled.', 'zorderz' ),
			'not_cancelled'  => __( 'That was not cancelled. Try again.', 'zorderz' ),
			'more'           => __( 'More options', 'zorderz' ),
			'which'          => __( 'Which job?', 'zorderz' ),
			'which_hint'     => __( 'Find it by the customer, the street or the Project code.', 'zorderz' ),
			'find'           => __( 'Find a job', 'zorderz' ),
			'searching'      => __( 'Searching…', 'zorderz' ),
			'no_match'       => __( 'No jobs match that.', 'zorderz' ),
			'no_projects'    => __( 'Projects are not set up here, so there is no job to pick.', 'zorderz' ),
			'is_booked'      => __( 'already booked', 'zorderz' ),

			// asking for another time (the sheet, the week, and above the calendar)
			'somebody'       => __( 'Somebody', 'zorderz' ),
			'answer'         => __( 'Answer', 'zorderz' ),
			'ask_title'      => __( 'Ask for another time', 'zorderz' ),
			/* translators: 1: day, 2: times */
			'ask_stays'      => __( 'It is booked for %1$s, %2$s. Until somebody says yes to another time, it stays.', 'zorderz' ),
			'ask_go'         => __( 'Ask for this time', 'zorderz' ),
			'ask_off'        => __( 'Ask to have it taken off', 'zorderz' ),
			'ask_off_why'    => __( 'Say in a few words why it should be taken off.', 'zorderz' ),
			'ask_same'       => __( 'Pick another day, or another time.', 'zorderz' ),
			'ask_why'        => __( 'Why (optional)', 'zorderz' ),
			'ask_why_hint'   => __( 'For whoever says yes or no', 'zorderz' ),
			/* translators: %s: times */
			'ask_clash'      => __( 'This overlaps busy time (%s). You can still ask.', 'zorderz' ),
			'ask_clash_off'  => __( 'That is a day off. You can still ask.', 'zorderz' ),
			'ask_passed'     => __( 'That time has passed.', 'zorderz' ),
			'asking'         => __( 'Asking…', 'zorderz' ),
			'ask_sent_title' => __( 'Asked', 'zorderz' ),
			/* translators: 1: the day and times asked for, 2: the day and times it has */
			'ask_sent'       => __( 'You asked for %1$s. Until somebody says yes, it stays at %2$s.', 'zorderz' ),
			'ask_sent_off'   => __( 'You asked to have the visit taken off. Until somebody says yes, it stays.', 'zorderz' ),
			'ask_crew_saved' => __( 'Who goes is saved. The time stays as it is.', 'zorderz' ),
			/* translators: 1: a person's name, 2: day and times */
			'ask_wants'      => __( '%1$s asks for %2$s', 'zorderz' ),
			/* translators: %s: a person's name */
			'ask_wants_off'  => __( '%s asks to have this visit taken off', 'zorderz' ),
			/* translators: %s: day and times */
			'ask_instead'    => __( 'instead of %s', 'zorderz' ),
			/* translators: %s: day and times */
			'ask_yours'      => __( 'You asked for %s', 'zorderz' ),
			'ask_yours_off'  => __( 'You asked to have this visit taken off', 'zorderz' ),
			/* translators: %s: day and times */
			'ask_until'      => __( 'Until somebody says yes, it stays at %s.', 'zorderz' ),
			'ask_yes'        => __( 'Yes', 'zorderz' ),
			'ask_no'         => __( 'No', 'zorderz' ),
			'ask_no_why'     => __( 'Why not (optional)', 'zorderz' ),
			'ask_say_no'     => __( 'Say no', 'zorderz' ),
			'ask_back'       => __( 'Take it back', 'zorderz' ),
			/* translators: %s: day and times */
			'ask_was_back'   => __( 'Taken back. It stays at %s.', 'zorderz' ),
			/* translators: 1: day and times, 2: a person's name */
			'ask_moved'      => __( 'Moved to %1$s. %2$s is told.', 'zorderz' ),
			/* translators: %s: a person's name */
			'ask_taken_off'  => __( 'The visit is taken off. %s is told.', 'zorderz' ),
			/* translators: 1: day and times, 2: a person's name */
			'ask_kept'       => __( 'It stays at %1$s. %2$s is told.', 'zorderz' ),
			/* translators: %s: day and times */
			'ask_got'        => __( 'Yes: %s', 'zorderz' ),
			'ask_got_off'    => __( 'Yes: the visit is taken off', 'zorderz' ),
			/* translators: %s: day and times */
			'ask_not'        => __( 'No: it stays at %s', 'zorderz' ),
			'ask_not_off'    => __( 'No: the visit stays', 'zorderz' ),
			'ask_gone'       => __( 'The visit has changed. What you asked for is closed.', 'zorderz' ),
			'ask_late'       => __( 'Nobody answered before the visit.', 'zorderz' ),
			'ask_return'     => __( 'Back', 'zorderz' ),
			/* translators: %s: a person's name */
			'ask_by_yes'     => __( '%s said yes', 'zorderz' ),
			/* translators: %s: a person's name */
			'ask_by_no'      => __( '%s said no', 'zorderz' ),

			// the board
			'loading'        => __( 'Loading the week…', 'zorderz' ),
			'not_loaded'     => __( 'The week could not be loaded.', 'zorderz' ),
			'prev_week'      => __( 'Previous week', 'zorderz' ),
			'next_week'      => __( 'Next week', 'zorderz' ),
			'prev_day'       => __( 'Previous day', 'zorderz' ),
			'next_day'       => __( 'Next day', 'zorderz' ),
			'this_week'      => __( 'This week', 'zorderz' ),
			'add'            => __( '+ Book', 'zorderz' ),
			'people'         => __( 'People', 'zorderz' ),
			'no_team'        => __( 'Nobody on the team to show.', 'zorderz' ),
			'former'         => __( 'No longer on the Schedule', 'zorderz' ),
			'unassigned'     => __( 'Not assigned', 'zorderz' ),
			'hint'           => __( 'Suggested', 'zorderz' ),
			'confirm'        => __( 'Confirm', 'zorderz' ),
			'not_right'      => __( 'Not right', 'zorderz' ),
			'not_hidden'     => __( 'That could not be hidden.', 'zorderz' ),
			/* translators: %s: a person's initials */
			'with'           => __( 'with %s', 'zorderz' ),
			'the_crew'       => __( 'the crew', 'zorderz' ),
			'test'           => __( 'Test', 'zorderz' ),
			/* translators: %d: a number of jobs */
			'needs'          => __( 'Needs a day (%d)', 'zorderz' ),
			/* translators: %s: a day */
			'sold'           => __( 'sold %s', 'zorderz' ),
		);
	}
}
