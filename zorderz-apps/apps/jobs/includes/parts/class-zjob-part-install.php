<?php
/**
 * ZJOB_Part_Install — "Mark installed": a person's word, with the day, that the work of a Project is finished, and Undo.
 *
 * WHAT IT IS FOR. Work that was done without a job in the app could never leave the open list. The mark ticks "Installed" on
 * the progress bar, on the card and in My next. The Project's own state follows its jobs and does not change.
 *
 * WHO MAY (can_mark()): whoever sees all the company's work, whoever is tied to this Project (they sold it, made it, or made or
 * work one of its jobs), and anybody on a team the Project belongs to. Never the shared device, never an account in Privacy View.
 * Somebody who only leads the crew, or may read every Project, sees the mark and does not make it.
 *
 * THE DAY is a real one, not after today by the site's calendar. A press carries what the screen showed (`expect`,
 * ZJOB_Project_Marks::token()): a screen that is out of date changes nothing and says so. A Project that was closed out as
 * finished keeps its mark until an administrator reopens it.
 *
 *   zjob_project_mark_installed   { project_id, on: 'Y-m-d' | 'undo', expect }
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-zjob-project-marks.php';
require_once dirname( __DIR__ ) . '/class-zjob-stage-rules.php';

class ZJOB_Part_Install {

	const FIRST_DAY = '2000-01-01';

	public static function init(): void {
		add_action( 'wp_ajax_zjob_project_mark_installed', array( __CLASS__, 'ajax' ) );
		// No _nopriv variant.
		ZJOB_Project_Parts::add( 'install', array( 'detail' => array( __CLASS__, 'detail' ) ) );
	}

	/** May this person mark this Project finished, or take the mark back? */
	public static function can_mark( int $uid, array $project, array $jobs ): bool {
		if ( $uid <= 0 || ! ZJOB_Project_Marks::ready() || ! ZJOB_My_Next::is_person( $uid ) || ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) ) {
			return false;
		}
		return in_array( Zjob_Project_Visibility::relationship( $uid, $project, false ), array( Zjob_Project_Visibility::REL_ALL, Zjob_Project_Visibility::REL_RELATED ), true )
			|| self::on_its_team( $uid, $project, $jobs );
	}

	/** Is the Project one of a team this person is on? */
	private static function on_its_team( int $uid, array $project, array $jobs ): bool {
		if ( ! class_exists( 'ZJOB_Part_Teams' ) || ! is_callable( array( 'ZJOB_Part_Teams', 'of_person' ) ) ) {
			return false;
		}
		$mine = array_column( ZJOB_Part_Teams::of_person( $uid ), 'key' );
		return $mine && array_intersect( $mine, array_column( ZJOB_Part_Teams::of_project( $project, $jobs ), 'key' ) );
	}

	/** A day somebody may record: a real one, not after today, not before FIRST_DAY; else ''. PURE. */
	public static function valid_day( string $day, string $today ): string {
		return 1 === preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && $day <= $today && $day >= self::FIRST_DAY ? $day : '';
	}

	/** Today by the site's calendar. */
	public static function today(): string {
		return (string) current_time( 'Y-m-d' );
	}

	/** What finished work was not given: the refusal under the day's field. */
	public static function day_words(): string {
		return __( 'Pick the day the work was done, not a day to come.', 'zorderz' );
	}

	/** The mark in words, '' without one: "Marked installed Fri Nov 27 by Alex". */
	public static function said( array $row ): string {
		if ( '' === $row['installed_on'] ) {
			return '';
		}
		$word = ZJOB_Stage_Rules::lower( ZJOB_Stage_Rules::finished_word() );
		$day  = ZJOB_Part_Stage::day_said( $row['installed_on'] );
		$by   = ZJOB_Accept_Notice::first_name_of( (int) $row['installed_by'] );
		/* translators: 1: what finished work is called, such as "installed", 2: a day, 3: a first name */
		return '' !== $by ? sprintf( __( 'Marked %1$s %2$s by %3$s', 'zorderz' ), $word, $day, $by ) : sprintf( /* translators: 1: what finished work is called, such as "installed", 2: a day */ __( 'Marked %1$s %2$s', 'zorderz' ), $word, $day );
	}

	/**
	 * What an opened Project gets: { said, can_mark, can_undo, today, token, words }, or null when there is neither a mark nor
	 * somebody who may make one. A finished or closed Project is not offered the button.
	 */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $visible );
		$pid  = (string) ( $project['id'] ?? '' );
		$row  = ZJOB_Project_Marks::row( $pid );
		$may  = self::can_mark( $uid, $project, $jobs );
		$open = '' === $row['installed_on'];
		$out  = array(
			'said'     => self::said( $row ),
			'can_mark' => $may && $open && '' === $row['closed_reason'] && 'cancelled' !== $row['agr_state'] && ! ZJOB_My_Next::is_installed( (string) ( $project['state'] ?? '' ), $jobs ),
			'can_undo' => $may && ! $open && 'finished' !== ZJOB_Stage_Rules::means( $row['closed_reason'] ),
		);
		if ( '' === $out['said'] && ! $out['can_mark'] ) {
			return null;
		}
		return $out + array(
			'today' => self::today(),
			'token' => ZJOB_Project_Marks::token( (string) ( $project['state'] ?? '' ), $row ),
			'words' => array(
				'mark'   => ZJOB_Stage_Rules::mark_words(),
				/* translators: %s: what finished work is called, such as "Installed" */
				'day'    => sprintf( __( '%s on', 'zorderz' ), ZJOB_Stage_Rules::finished_word() ),
				'badDay' => self::day_words(),
				'save'   => __( 'Save', 'zorderz' ),
				'cancel' => __( 'Cancel', 'zorderz' ),
				'undo'   => __( 'Undo', 'zorderz' ),
				'saving' => __( 'Saving', 'zorderz' ),
			),
		);
	}

	/**
	 * Mark, or with 'undo' take the mark back: true, or [ message, status code ] for the refusal.
	 *
	 * @param string $on     'Y-m-d' or 'undo'
	 * @param string $expect the token the screen carried
	 * @return true|array{0:string,1:int}
	 */
	public static function mark( string $project_id, string $on, string $expect, int $uid ) {
		$project = '' !== $project_id ? Zjob_Project::get( $project_id ) : null;
		if ( ! $project || ! Zjob_Project_Visibility::may_view_project( $uid, $project ) ) {
			return array( __( 'That project is not available.', 'zorderz' ), 404 ); // one answer for a missing Project and a hidden one
		}
		if ( ! self::can_mark( $uid, $project, Zjob_Project::jobs_for( $project_id ) ) ) {
			return array( __( 'Who sold it, who works on it, their team and an administrator can mark this one.', 'zorderz' ), 403 );
		}
		$day = 'undo' === $on ? '' : self::valid_day( $on, self::today() );
		if ( 'undo' !== $on && '' === $day ) {
			return array( self::day_words(), 400 );
		}
		if ( null === ZJOB_Project_Marks::parse_token( $expect ) ) {
			return array( __( 'This screen is out of date. Reload the app and try again.', 'zorderz' ), 409 );
		}
		if ( '' === $day && 'finished' === ZJOB_Stage_Rules::means( ZJOB_Project_Marks::row( $project_id )['closed_reason'] ) ) {
			return array( __( 'This project is closed out as finished. An administrator can reopen it first.', 'zorderz' ), 409 );
		}
		$done = ZJOB_Project_Marks::change( $project_id, $expect, '' === $day
			? array( 'installed_on' => null, 'installed_by' => 0, 'installed_at' => null )
			: array( 'installed_on' => $day, 'installed_by' => $uid, 'installed_at' => current_time( 'mysql', true ) ), $uid, '' === $day ? 'install_undo' : 'install_mark', $day );
		if ( 'stale' === $done ) {
			return array( ZJOB_Project_Marks::stale_words(), 409 );
		}
		if ( 'ok' !== $done ) {
			return array( __( 'That could not be saved. Try again.', 'zorderz' ), 500 );
		}
		ZJOB_Part_Stage::refresh( array( $project_id ) );
		if ( '' !== $day ) { // taking one back is not counted
			ZJOB_Project_Marks::count( 'project_marked_installed', $project_id );
		}
		return true;
	}

	public static function ajax(): void {
		$uid = ZJOB_Projects_Ajax::gate();
		$in  = static function ( string $k ): string {
			return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		};
		$r = self::mark( $in( 'project_id' ), $in( 'on' ), $in( 'expect' ), $uid );
		if ( true !== $r ) {
			wp_send_json_error( array( 'message' => $r[0] ), $r[1] );
		}
		wp_send_json_success( array( 'id' => $in( 'project_id' ) ) );
	}
}
