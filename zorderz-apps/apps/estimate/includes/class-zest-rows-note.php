<?php
/**
 * ZEST_Rows_Note - the measurement rows read from a photo when an estimate was updated: one note on that estimate's own lead in
 * the CRM, never a lead of its own.
 *
 *   queue( row, rows, who )  after the update was saved (ZEST_Dashboard::commit_update()): the rows are put away, so a save
 *                            never waits for the CRM. Nothing when no CRM is connected, or the estimate has no lead and none is
 *                            on its way
 *   run( key )               cron: the lead that is positively this estimate's (ZEST_Nutshell::estimate_lead_id()), then the
 *                            note. While the lead is still on its way, or the CRM does not take it, again on TRIES
 *
 * ONCE. The same rows of the same estimate wait once (they make the key), one run at a time has them (a named lock the database
 * drops if the run dies), and the lead is read before anything is written: a note that is there already, from a try whose answer
 * was lost, is not written again. A lead made after the update holds the updated estimate, so a row that stands in its own
 * measurement block is left out.
 *
 * What waits is an option of its own (zest_rows_note_<row>_<hash>, not autoloaded), taken away once the note is written or given
 * up. The heading and the labels are the prep app's contract (ZEST_Change_Note) and never translated. No price goes, and every
 * access code is cut before the rows are put away.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Rows_Note {

	const CRON = 'zest_rows_note';
	const KEPT = 'zest_rows_note_';   // + the row's id, "_" and a hash of the rows

	/** This note's name, in its first line. */
	const HEADING = 'READ FROM A PHOTO';

	/** Seconds until the first try, and until each one after it: as long as a lead may take to be made (ZEST_Desk_Lead::ROW_TRIES). */
	const FIRST_S = 30;
	const TRIES   = array( 900, 900, 3600, 10800, 43200, 86400, 86400 );

	const ROWS_MAX  = 100;
	const ROW_CHARS = 300;
	const KEEP_S    = 604800;   // nothing waits longer than a week

	/** @var callable|null tests: ( key, seconds ) in place of WordPress' own cron */
	public static $scheduler = null;

	public static function init(): void {
		add_action( self::CRON, array( __CLASS__, 'run' ) );
		add_action( 'zest_daily_sync', array( __CLASS__, 'sweep' ) );
	}

	/** An estimate was updated, with these rows read from a photo. Asks the CRM nothing and never throws: the save is done. */
	public static function queue( array $row, array $rows, int $uid ): void {
		$id = (int) ( $row['id'] ?? 0 );
		try {
			$rows = self::words( $rows );
			if ( $id <= 0 || ! $rows || ! ZEST_Nutshell::is_configured() || false !== ZEST_Estimate_Lead::is_test( $row ) ) {
				return;
			}
			if ( '' === ZEST_Crm_Lead::id( $row['crm_lead_id'] ?? '' ) && ! ZEST_Desk_Lead::on_its_way( $id ) ) {
				return;   // no lead anybody knows of
			}
			$key = $id . '_' . substr( hash( 'sha256', implode( "\n", $rows ) ), 0, 16 );
			$num = ltrim( trim( (string) ( $row['billing_doc_num'] ?? '' ) ), '#' );
			if ( add_option( self::KEPT . $key, array( 'num' => $num, 'at' => time(), 'uid' => $uid, 'tries' => 0, 'rows' => $rows ), '', false ) ) {
				self::schedule( $key, self::FIRST_S );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: queueing the measurement rows of estimate row ' . $id . ' for the CRM stopped on ' . get_class( $e ) . '.' );
		}
	}

	/** Each row as one line of the note: no price, no square bracket (it holds a size), no count sign, no access code. */
	private static function words( array $rows ): array {
		$out = array();
		foreach ( array_slice( array_filter( $rows, 'is_scalar' ), 0, self::ROWS_MAX ) as $r ) {
			$r = class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::cut( (string) $r ) : (string) $r;
			$r = class_exists( 'ZDZ_Answer_Authority' ) && method_exists( 'ZDZ_Answer_Authority', 'sanitize_outbound' ) ? (string) ZDZ_Answer_Authority::sanitize_outbound( $r ) : $r;
			$r = ZEST_Added_Measurements::row_words( $r, '' );
			$r = function_exists( 'mb_substr' ) ? mb_substr( $r, 0, self::ROW_CHARS, 'UTF-8' ) : substr( $r, 0, self::ROW_CHARS );
			if ( '' !== $r ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	private static function schedule( string $key, int $in ): void {
		if ( null !== self::$scheduler ) {
			call_user_func( self::$scheduler, $key, $in );
			return;
		}
		wp_schedule_single_event( time() + $in, self::CRON, array( $key ) );
	}

	/* ------------------------------------------------------------------ cron */

	/** One note that waits. */
	public static function run( $key ): void {
		global $wpdb;
		$key = is_string( $key ) && 1 === preg_match( '/^[1-9]\d{0,17}_[0-9a-f]{16}\z/', $key ) ? $key : '';
		if ( '' === $key ) {
			return;
		}
		$lock = self::KEPT . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $key );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( null !== $held && '0' === (string) $held ) {
			return;   // another run has it right now
		}
		try {
			self::post( $key );
		} finally {
			if ( '1' === (string) $held ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	private static function post( string $key ): void {
		$v = get_option( self::KEPT . $key );
		if ( ! is_array( $v ) || ! is_array( $v['rows'] ?? null ) ) {
			return;   // written, or given up
		}
		$id = (int) $key;
		try {
			$did = self::write( $id, $v );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: the measurement rows of estimate row ' . $id . ' did not reach the CRM (' . get_class( $e ) . ').' );
			$did = '';
		}
		$try = (int) ( $v['tries'] ?? 0 );
		if ( '' === $did && isset( self::TRIES[ $try ] ) ) {
			update_option( self::KEPT . $key, array( 'tries' => $try + 1 ) + $v, false );
			self::schedule( $key, self::TRIES[ $try ] );
			return;
		}
		delete_option( self::KEPT . $key );
		if ( 'done' !== $did ) {
			error_log( 'Zorderz Estimates: the measurement rows of estimate row ' . $id . ' are not on a CRM lead: ' . ( 'no_lead' === $did ? 'it has none' : 'given up after ' . ( $try + 1 ) . ' tries' ) . '.' );
		}
	}

	/** done (they are on the lead) | no_lead (none is this estimate's) | '' (nothing is known just now, or the CRM did not take them). */
	private static function write( int $id, array $v ): string {
		global $wpdb;
		$wpdb->last_error = '';
		$row              = ZEST_Access::row( $id );
		if ( null === $row ) {
			return '' === (string) $wpdb->last_error ? 'no_lead' : '';
		}
		if ( ! ZEST_Estimate_Lead::is_number( $row, (string) ( $v['num'] ?? '' ) ) ) {
			return 'no_lead';   // another estimate's row by now: never one customer's measurements on another's lead
		}
		$test = ZEST_Estimate_Lead::is_test( $row );
		$lead = false === $test ? ZEST_Nutshell::estimate_lead_id( $row ) : ( $test ? 0 : -1 );
		if ( $lead <= 0 ) {
			return 0 === $lead ? 'no_lead' : '';
		}
		$the = ZEST_Nutshell::client()->read_lead( $lead );
		if ( ! is_array( $the ) || ! $the ) {
			return '';
		}
		$bodies = ZEST_Added_Measurements::lead_note_bodies( $the );
		$rows   = self::not_in_a_later_block( $v['rows'], $bodies, ZEST_Change_Note::stamp( (int) $v['at'] ) );
		$note   = self::text( $rows, (string) $v['num'], (int) $v['at'], (int) $v['uid'] );
		foreach ( $rows ? $bodies : array() as $b ) {
			if ( ZEST_Change_Note::same_note( $b, $note ) ) {
				return 'done';
			}
		}
		return ! $rows || ZEST_Nutshell::add_lead_note( $lead, $note ) ? 'done' : '';
	}

	/** The rows without those that a measurement block written at $since or later holds. */
	private static function not_in_a_later_block( array $rows, array $bodies, string $since ): array {
		$there = '';
		foreach ( $bodies as $b ) {
			if ( ZEST_Added_Measurements::is_app_block( $b ) && preg_match( '/^(?:Note written|' . preg_quote( ZEST_Added_Measurements::ADDED_AT_LABEL, '/' ) . ')[: \t]*(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)/m', $b, $m ) && strcmp( $m[1], $since ) >= 0 ) {
				$there .= "\n" . $b;
			}
		}
		return array_values( array_filter( $rows, static function ( $r ) use ( $there ) {
			return '' === $there || false === strpos( $there, (string) $r );
		} ) );
	}

	/** The note. */
	private static function text( array $rows, string $number, int $at, int $uid ): string {
		$who = ZEST_Salesperson::initials_of( $uid );
		$out = array(
			ZEST_Change_Note::heading( self::HEADING ),
			'Estimate #: ' . $number,
			'Note written: ' . ZEST_Change_Note::stamp( $at ),
			'Read from a photo when the estimate was updated in the Estimates app, by ' . ( '' !== $who ? $who : 'user ' . $uid ) . ', ' . ZEST_Change_Note::when( $at ) . ':',
		);
		foreach ( $rows as $r ) {
			$out[] = "\u{2022} " . $r;
		}
		$out[] = '(Word for word, without prices. Check them against the photo.)';
		return implode( "\n", $out );
	}

	/** Twice a day: one whose cron event was lost gets a new one, and what has waited a week goes. */
	public static function sweep(): void {
		global $wpdb;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT 200", $wpdb->esc_like( self::KEPT ) . '%' ) ) as $name ) {
			$key = substr( (string) $name, strlen( self::KEPT ) );
			$v   = get_option( (string) $name );
			if ( ! is_array( $v ) || (int) ( $v['at'] ?? 0 ) < time() - self::KEEP_S ) {
				delete_option( (string) $name );
				error_log( 'Zorderz Estimates: the measurement rows of estimate row ' . (int) $key . ' waited a week for the CRM and are given up.' );
			} elseif ( ! wp_next_scheduled( self::CRON, array( $key ) ) ) {
				self::schedule( $key, self::FIRST_S );
			}
		}
	}

	/** Deactivation: nothing waits in cron. What was put away is taken up again by sweep() once the app is back. */
	public static function unschedule(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::CRON );
		}
	}
}
