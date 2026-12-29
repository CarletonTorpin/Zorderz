<?php
/**
 * ZNOTE_Notes - a note, the job it is about, who it is for and when it comes up.
 *
 * THE RULES
 *   - The words are saved first, as the writer's. Everything after (which job, who, when) can only fail into "the
 *     writer's note, on no job", never into a lost one.
 *   - The writer, the time and who may read are decided here, on the server. Nothing a page sends names a person.
 *   - "Just you" (share 'me') is read by its writer only: no role opens it, an administrator's included. "Everyone on the
 *     job" (share 'job') is read by whoever may open that job, as the Jobs app answers it (zdz_notes_project), asked again
 *     on every read. Nobody is notified of either, unless the writer ticks "Tell the people on it" on a shared note: then
 *     Jobs sends each of them a message from the writer (tell()). Who that is, is Jobs' to say.
 *   - Which job: certain when the note is written from one (and only if the writer may open it); else Jobs offers the jobs
 *     at the property the writer is at (zdz_notes_project_candidates). A sure one is taken, with its reason shown; two or
 *     three are offered as "Which job?", and so are they and another job that the words name; none leaves the note on no
 *     job. Never a guess.
 *   - On a job the words keep only what a note there may keep: Jobs takes amounts out and seals codes
 *     (zdz_notes_clean_for_project), and the writer is told. When Jobs does not answer, nothing is saved on a job.
 *   - A note may also carry the marketing it was written at (ZNOTE_Mkt), beside the job and never instead of it.
 *     "Everyone" is then also whoever may see that item.
 *   - A missing note and one this person may not read get the same answer.
 *   - The shared device never has notes. A Privacy View account has them only as ZNOTE_Privacy_View allows.
 *
 * A job's id is TEXT here ('' for none): it is checked by project_id(), compared as text, and never made a number.
 * With no app answering for jobs, Notes still works: notes and dated reminders for yourself.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Notes {

	const MAX_LENGTH = 1000;
	const SHARES     = array( 'me', 'job' );
	const WHENS      = array( 'none', 'date', 'install_day', 'next_visit' );
	const ORIGINS    = array( 'home', 'project', 'mine', 'camera', 'route', 'ask', 'mkt' );   // where it was started: 'ask' the ask bar, 'mkt' a marketing item's card
	const WHYS       = array( 'named', 'chosen', 'here', 'photos' );                           // why the ask bar put it on a job
	const WHEN_BYS   = array( 'person', 'said', 'guess', 'charts' );                           // who set when it comes up
	const PAGE       = 40;
	const ON_ANCHOR  = 100;
	const AHEAD_DAYS = 730;

	/** Set in tests: the clock, in unix seconds. */
	public static $clock = null;

	/** @var array<string,?array> this request's answers from Jobs, by person and job */
	private static $memo = array();

	/** Could the note last asked for, or the job it is on, not be read? */
	private static $unread = false;

	/* ------------------------------------------------------------------------------------------- the clock */

	public static function clock(): int {
		return is_callable( self::$clock ) ? (int) call_user_func( self::$clock ) : time();
	}

	/** Now, as it is stored (UTC). */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s', self::clock() );
	}

	public static function tz(): DateTimeZone {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	}

	/** Now, in the site's own time. */
	public static function site_now( string $format ): string {
		return ( new DateTimeImmutable( '@' . self::clock() ) )->setTimezone( self::tz() )->format( $format );
	}

	/** A stored (UTC) time in the site's own time, in this format; '' when it cannot be read. */
	public static function site_time( string $utc, string $format ): string {
		if ( '' === $utc ) {
			return '';
		}
		try {
			return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( self::tz() )->format( $format );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/* ------------------------------------------------------------------------------------------- who */

	/** The shared device, or this request running as it (demo mode): never a person here. */
	public static function is_kiosk( int $uid ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active() && get_current_user_id() === $uid ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			return true;
		}
		$u = get_userdata( $uid );
		return $u && in_array( 'zdz_general', (array) $u->roles, true );
	}

	/** Is this an account in Privacy View? When that cannot be asked, yes: the stricter answer. */
	public static function privacy_view( int $uid ): bool {
		return ZNOTE_Privacy_View::on( $uid );
	}

	public static function is_admin( int $uid ): bool {
		if ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_admin' ) ) {
			return (bool) ZDZ_Hierarchy::is_admin( $uid );
		}
		return $uid > 0 && user_can( $uid, 'manage_options' );
	}

	/** May this person use Notes at all? Signed in, not the shared device, and the platform says they hold the app. */
	public static function may_use( int $uid ): bool {
		if ( $uid <= 0 || self::is_kiosk( $uid ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) {
			return (bool) ZDZ_Plugin_API::user_can_access_app( $uid, ZNOTE_APP_ID );
		}
		return false;
	}

	/** Does an app answer for jobs here? Without one, a note is on no job and a reminder is for a day. */
	public static function jobs_answer(): bool {
		return (bool) has_filter( 'zdz_notes_project' );
	}

	/** Does any app make use of where a note is written? Only then is the phone asked, and only then is it kept. */
	public static function places_used(): bool {
		return has_filter( 'zdz_notes_project_candidates' ) || has_filter( 'zdz_marketing_here' );
	}

	/* ------------------------------------------------------------------------------------------- sentences */

	/** One answer for a note that is missing and for one this person may not read; another when it could not be read just now. */
	public static function gone(): string {
		return self::$unread ? __( 'That note could not be read just now. Try again in a minute.', 'zorderz' ) : __( 'That note is not there any more.', 'zorderz' );
	}

	/** Is gone() only for now? */
	public static function unread(): bool {
		return self::$unread;
	}

	private static function no( string $error ): array {
		return array( 'ok' => false, 'error' => $error );
	}

	private static function not_saved(): array {
		return self::no( __( 'That could not be saved. Try again.', 'zorderz' ) );
	}

	private static function no_such_job(): array {
		return self::no( __( 'That job is not one you can open.', 'zorderz' ) );
	}

	private static function not_in_pv(): array {
		return self::no( __( 'Not available in Privacy View.', 'zorderz' ) );
	}

	/* ------------------------------------------------------------------------------------------- the job, through the Jobs app */

	public static function flush_memo(): void {
		self::$memo = array();
		ZNOTE_Mkt::flush_memo();
	}

	/** A job's id as text; '' for anything that is not one. Never a number: a cast would quietly name another job. */
	public static function project_id( $v ): string {
		if ( ! is_string( $v ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $v ) ) {
			return '';
		}
		if ( class_exists( 'Zdz_Ulid' ) && method_exists( 'Zdz_Ulid', 'is_valid' ) && ! Zdz_Ulid::is_valid( $v ) ) {
			return '';
		}
		return $v;
	}

	/** Ids of jobs, checked; no repeats. */
	public static function project_ids( $list ): array {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $v ) {
			$id = self::project_id( $v );
			if ( '' !== $id ) {
				$out[ 'p' . $id ] = $id;   // a prefix, so PHP never turns a key into a number
			}
		}
		return array_values( $out );
	}

	/** What a note may know about this job for this person; null when they may not open it, or no app answers for jobs. */
	public static function project( string $pid, int $uid ): ?array {
		$pid = self::project_id( $pid );
		if ( '' === $pid || $uid <= 0 ) {
			return null;
		}
		$k = $uid . '|' . $pid;
		if ( ! array_key_exists( $k, self::$memo ) ) {
			$p = self::asked( static function () use ( $pid, $uid ) { return apply_filters( 'zdz_notes_project', null, $pid, $uid ); } );
			if ( null === $p && self::$unread ) {
				return null;   // not read is not "not theirs": asked again the next time
			}
			self::$memo[ $k ] = ( is_array( $p ) && $pid === ( $p['id'] ?? null ) ) ? $p : null;   // an answer about any other job is no answer
		}
		return self::$memo[ $k ];
	}

	/** What another app answers; when that is nothing because its tables could not be read, unread() says so. */
	private static function asked( callable $ask ) {
		global $wpdb;
		if ( is_object( $wpdb ) ) {
			$wpdb->last_error = '';
		}
		$got          = $ask();
		self::$unread = null === $got && is_object( $wpdb ) && '' !== (string) $wpdb->last_error;
		return $got;
	}

	/** Which job a stored note is on; '' for none. */
	public static function job_of( array $r ): string {
		return 'project' === (string) $r['anchor_kind'] ? (string) $r['anchor_id'] : '';
	}

	/** The words as a note on that job may keep them. No answer is a refusal: a job never holds words its rules have not seen. */
	private static function clean_for_project( string $text, string $pid ): array {
		$c = apply_filters( 'zdz_notes_clean_for_project', null, $text, $pid );
		if ( ! is_array( $c ) || ! isset( $c['text'] ) ) {
			return array( 'ok' => false );
		}
		return array( 'ok' => true, 'text' => (string) $c['text'], 'amounts' => ! empty( $c['amounts'] ), 'sealed' => ! empty( $c['sealed'] ) );
	}

	/* ------------------------------------------------------------------------------------------- reading */

	public static function row( int $id ): ?array {
		global $wpdb;
		self::$unread = false;
		if ( $id <= 0 || ! ZNOTE_DB::ready() ) {
			return null;
		}
		$t = ZNOTE_DB::notes();
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d AND deleted_at IS NULL", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table name
		self::$unread = ! is_array( $r ) && '' !== (string) $wpdb->last_error;
		return is_array( $r ) ? $r : null;
	}

	/**
	 * May this person read this note? Its writer, always. A shared one: whoever may open its job, and whoever may see the
	 * marketing it is kept with, as the app that owns each answers now.
	 */
	public static function may_read( array $row, int $uid ): bool {
		if ( $uid <= 0 || ! empty( $row['deleted_at'] ) ) {
			return false;
		}
		if ( (int) $row['author_id'] === $uid ) {
			return true;
		}
		if ( 'job' !== (string) $row['share'] ) {
			return false;
		}
		$pid = self::job_of( $row );
		if ( '' !== $pid && null !== self::project( $pid, $uid ) ) {
			return true;
		}
		return '' !== (string) ( $row['mkt_ref'] ?? '' ) && ZNOTE_Mkt::may_see( $uid, (string) $row['mkt_ref'] );
	}

	/* ------------------------------------------------------------------------------------------- words */

	/** Plain text as typed: control characters out, at most one blank line in a row, trimmed. */
	public static function words( string $s ): string {
		$s = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s );
		$s = str_replace( "\r", '', $s );
		$s = (string) preg_replace( "/\n{3,}/", "\n\n", $s );
		return self::trim( $s );
	}

	/** Trim every kind of space (no-break, ideographic, a line separator), not only the plain ones. */
	public static function trim( string $s ): string {
		$t = preg_replace( '/^[\s\p{Z}\x{85}]+|[\s\p{Z}\x{85}]+$/u', '', $s );
		return null === $t ? trim( $s ) : $t;
	}

	/** Check new words; on a job, as a note there may keep them. */
	private static function prepare_words( string $raw, string $pid ): array {
		$text = self::words( $raw );
		if ( '' === $text ) {
			return self::no( __( 'Write something first.', 'zorderz' ) );
		}
		if ( mb_strlen( $text ) > self::MAX_LENGTH ) {
			/* translators: %d: the longest a note may be, in characters */
			return self::no( sprintf( __( 'That is longer than %d characters.', 'zorderz' ), self::MAX_LENGTH ) );
		}
		$said = array();
		if ( '' !== $pid ) {
			$c = self::clean_for_project( $text, $pid );
			if ( empty( $c['ok'] ) ) {
				return self::no( __( 'Notes on a job cannot be saved just now. Try again in a minute.', 'zorderz' ) );
			}
			$text = self::trim( $c['text'] );
			if ( '' === $text ) {
				return self::no( __( 'Amounts are not kept on a job, and there was nothing else to save.', 'zorderz' ) );
			}
			if ( $c['amounts'] ) {
				$said[] = __( 'Amounts are not kept on a job, so they were taken out.', 'zorderz' );
			}
			if ( $c['sealed'] ) {
				$said[] = __( 'A code was sealed with the job; it is not shown in the note.', 'zorderz' );
			}
		}
		return array( 'ok' => true, 'text' => $text, 'said' => $said );
	}

	/* ------------------------------------------------------------------------------------------- writing */

	private static function log_it( int $note_id, int $uid, string $action, ?string $was = null ): void {
		global $wpdb;
		$wpdb->insert( ZNOTE_DB::log(), array(
			'note_id'   => $note_id,
			'user_id'   => $uid,
			'logged_at' => self::now(),
			'action'    => $action,
			'was'       => $was,
		) );
	}

	/** The phone's fix as sent; anything that is not one is dropped. */
	public static function point( array $in ): ?array {
		$lat = isset( $in['lat'] ) && is_numeric( $in['lat'] ) ? (float) $in['lat'] : null;
		$lng = isset( $in['lng'] ) && is_numeric( $in['lng'] ) ? (float) $in['lng'] : null;
		$acc = isset( $in['acc'] ) && is_numeric( $in['acc'] ) ? (float) $in['acc'] : null;
		if ( null === $lat || null === $lng || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ( 0.0 === $lat && 0.0 === $lng ) ) {
			return null;
		}
		if ( null !== $acc && ( $acc < 0 || $acc > 100000 ) ) {
			$acc = null;
		}
		return array( 'lat' => round( $lat, 7 ), 'lng' => round( $lng, 7 ), 'acc' => null === $acc ? null : round( $acc, 1 ) );
	}

	/**
	 * Add a note. $in: body, origin, project_id (written on a job; '' for none), mkt_key (written from a marketing item's
	 * card), lat / lng / acc (the phone's fix, if any). Two more only ZNOTE_Remind passes, never a page: _why (why the ask
	 * bar chose that job) and _no_guess (which job was already decided, so where the phone is is not looked at again).
	 *
	 * @return array{ok:bool,error?:string,id?:int,ask?:array,said?:array}
	 */
	public static function add( int $uid, array $in ): array {
		global $wpdb;
		if ( ! ZNOTE_DB::ready() ) {
			return self::no( __( 'Notes are not set up yet. Try again in a minute.', 'zorderz' ) );
		}
		if ( ! self::may_use( $uid ) ) {
			return self::no( __( 'Notes are not available on this account.', 'zorderz' ) );
		}
		$origin = in_array( (string) ( $in['origin'] ?? '' ), self::ORIGINS, true ) ? (string) $in['origin'] : 'home';
		$pv     = self::privacy_view( $uid );
		$point  = $pv || ! self::places_used() ? null : self::point( $in );   // a Privacy View account's place is never kept
		$pid    = (string) ( $in['project_id'] ?? '' );
		$why    = '';
		$ask    = array();

		if ( '' !== $pid ) {
			if ( null === self::project( $pid, $uid ) ) {   // also for an id that is not one: never quietly "on no job"
				return self::no_such_job();
			}
			if ( $pv && ! ZNOTE_Privacy_View::may_write_on( $pid, $uid ) ) {
				return self::no( ZNOTE_Privacy_View::only_tests() );
			}
			$why = in_array( (string) ( $in['_why'] ?? '' ), self::WHYS, true ) ? (string) $in['_why'] : 'opened';
		} elseif ( ! $pv && empty( $in['_no_guess'] ) ) {   // Privacy View: never put on a job by where it was written (that reads where houses are)
			$cands = self::offered( apply_filters( 'zdz_notes_project_candidates', null, $uid, $point ), $uid );
			$named = $cands ? ZNOTE_Remind::jobs_named( $uid, (string) ( $in['body'] ?? '' ), $cands ) : null;
			if ( 1 === count( $cands ) && $cands[0]['sure'] && null === $named ) {
				$pid = $cands[0]['id'];
				$why = $cands[0]['why'];
			} else {
				$ask = ZNOTE_Remind::and_more( (array) $named, $cands );   // two or three, one Jobs is not sure of, or another one is named: "Which job?"
			}
		}

		// The marketing it was written at, beside the job: certain from the item's own card, else what is out right there.
		$mkt   = array( 'mkt_ref' => '', 'mkt_why' => '', 'mkt_m' => null );
		$given = isset( $in['mkt_key'] ) && is_string( $in['mkt_key'] ) ? $in['mkt_key'] : '';
		if ( '' !== $given ) {
			$key = ZNOTE_Mkt::valid_key( $given );
			if ( $pv || '' === $key || ! ZNOTE_Mkt::may_see( $uid, $key ) ) {
				return self::no( __( 'That is not one you can open.', 'zorderz' ) );
			}
			$mkt = array( 'mkt_ref' => $key, 'mkt_why' => 'opened', 'mkt_m' => null );
		} elseif ( ! $pv && null !== $point ) {
			$h = ZNOTE_Mkt::here( $point, $uid );
			if ( $h ) {
				$mkt = array( 'mkt_ref' => $h['key'], 'mkt_why' => 'here', 'mkt_m' => $h['m'] );
			}
		}

		$w = self::prepare_words( (string) ( $in['body'] ?? '' ), $pid );
		if ( empty( $w['ok'] ) && '' !== $pid && ! in_array( $why, array( 'opened', 'chosen', 'named' ), true ) ) {
			// The job was only suggested and its words could not be checked: keep the note, as the writer's, on no job. A
			// job the person opened, chose or named is refused instead: a note is never moved off it quietly.
			$pid = '';
			$why = '';
			$w   = self::prepare_words( (string) ( $in['body'] ?? '' ), '' );
		}
		if ( empty( $w['ok'] ) ) {
			return $w;
		}
		$now = self::now();
		$ok  = $wpdb->insert( ZNOTE_DB::notes(), array(
			'author_id'   => $uid,
			'body'        => $w['text'],
			'anchor_kind' => '' !== $pid ? 'project' : '',
			'anchor_id'   => $pid,
			'anchor_why'  => $why,
			'share'       => 'me',
			'when_kind'   => 'none',
			'when_date'   => null,
			'when_by'     => '',
			'origin'      => $origin,
			'lat'         => $point ? $point['lat'] : null,
			'lng'         => $point ? $point['lng'] : null,
			'acc'         => $point ? $point['acc'] : null,
			'created_at'  => $now,
			'updated_at'  => $now,
		) + $mkt + ZNOTE_Read::queued_cols( $uid, $w['text'] ) );
		if ( ! $ok ) {
			return self::not_saved();
		}
		$id = (int) $wpdb->insert_id;
		self::log_it( $id, $uid, 'add' );
		ZNOTE_Read::soon( $id );
		return array( 'ok' => true, 'id' => $id, 'ask' => self::told_apart( $ask, $uid ), 'said' => $w['said'] );
	}

	/**
	 * The jobs an app offered, checked again here: each one this person may open, no repeats, at most three.
	 *
	 * @param mixed    $cands What the app answered.
	 * @param string[] $whys  The reasons this asker knows; the first is used for any other.
	 */
	public static function offered( $cands, int $uid, array $whys = array( 'photos', 'here' ) ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $cands ) ? $cands : array() as $c ) {
			$id = is_array( $c ) ? self::project_id( $c['id'] ?? null ) : '';
			$p  = '' !== $id && ! in_array( $id, $seen, true ) ? self::project( $id, $uid ) : null;
			if ( null === $p ) {
				continue;
			}
			$seen[] = $id;
			$out[]  = array(
				'id'    => $id,
				'label' => (string) ( $p['label'] ?? '' ),
				'city'  => (string) ( $p['city'] ?? '' ),
				'why'   => in_array( $c['why'] ?? '', $whys, true ) ? (string) $c['why'] : $whys[0],
				'test'  => ! empty( $p['test'] ),
				'sure'  => true === ( $c['sure'] ?? null ),
			);
			if ( count( $out ) >= 3 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * offered()'s jobs for a question that shows them side by side: each gets `apart`, what tells it from another of them at
	 * the same address (or from nothing, where it has no address). That is its customer, else the day it is installed, else
	 * its code; '' where the address says enough.
	 * An account in Privacy View is given no name.
	 */
	public static function told_apart( array $jobs, int $uid ): array {
		$by = array();
		foreach ( $jobs as $i => $c ) {
			$jobs[ $i ]['apart'] = '';
			$by[ mb_strtolower( $c['label'] . '|' . $c['city'] ) ][] = $i;
		}
		foreach ( $by as $at => $same ) {
			$ways = array_fill_keys( count( $same ) > 1 || '|' === $at ? array( 'name', 'day', 'code' ) : array(), array() );
			foreach ( $ways ? $same : array() as $i ) {
				$p     = (array) self::project( $jobs[ $i ]['id'], $uid );
				$names = self::privacy_view( $uid ) ? null : apply_filters( 'zdz_notes_project_words_to_code', null, $jobs[ $i ]['id'], $uid );
				$day   = (string) ( $p['install_day'] ?? '' );
				$ways['name'][ $i ] = (string) ( $names['names'][0] ?? '' );
				$ways['day'][ $i ]  = '' !== $day ? self::day_words( $day, 'M j, Y' ) : __( 'no install day yet', 'zorderz' );
				$ways['code'][ $i ] = (string) ( $p['code'] ?? '' );
			}
			foreach ( $ways as $say ) {
				if ( count( array_unique( array_filter( $say, 'strlen' ) ) ) === count( $same ) ) {
					foreach ( $say as $i => $x ) {
						$jobs[ $i ]['apart'] = $x;
					}
					break;
				}
			}
		}
		return $jobs;
	}

	/** The writer's own note, for a change only the writer may make. */
	private static function own( int $id, int $uid ): array {
		$r = self::row( $id );
		if ( ! $r || ! self::may_use( $uid ) || ! self::may_read( $r, $uid ) ) {
			return self::no( self::gone() );
		}
		if ( (int) $r['author_id'] !== $uid ) {
			return self::no( __( 'Only the person who wrote it can change it.', 'zorderz' ) );   // one they may read
		}
		if ( self::privacy_view( $uid ) && ! ZNOTE_Privacy_View::may_write_on( self::job_of( $r ), $uid ) ) {
			return self::no( ZNOTE_Privacy_View::only_tests() );
		}
		return array( 'ok' => true, 'row' => $r );
	}

	private static function save( int $id, array $set ): bool {
		global $wpdb;
		$set['updated_at'] = self::now();
		return false !== $wpdb->update( ZNOTE_DB::notes(), $set, array( 'id' => $id ) );
	}

	/** ZNOTE_Read's own columns and no others; updated_at is left alone (the note itself has not changed). */
	public static function put( int $id, array $set ): bool {
		global $wpdb;
		$set = array_intersect_key( $set, array_flip( array( 'read_state', 'read_json', 'read_after' ) ) );
		return $set && false !== $wpdb->update( ZNOTE_DB::notes(), $set, array( 'id' => $id ) );
	}

	/** Put the note on a job, or, with '', on none. The writer only, and only a job they may open. */
	public static function set_anchor( int $uid, int $id, string $pid ): array {
		if ( self::privacy_view( $uid ) ) {
			return self::not_in_pv();
		}
		$o = self::own( $id, $uid );
		if ( empty( $o['ok'] ) ) {
			return $o;
		}
		$r    = $o['row'];
		$was  = self::job_of( $r );
		$text = (string) $r['body'];
		$said = array();
		if ( '' === $pid ) {
			$set = array( 'anchor_kind' => '', 'anchor_id' => '', 'anchor_why' => '' );
			if ( '' === (string) ( $r['mkt_ref'] ?? '' ) ) {
				$set['share'] = 'me';   // nothing left for "everyone" to mean; with marketing it still has readers, fewer than before
			}
			if ( in_array( $r['when_kind'], array( 'install_day', 'next_visit' ), true ) ) {
				$set['when_kind'] = 'none';   // those need a job
			}
		} else {
			if ( null === self::project( $pid, $uid ) ) {
				return self::no_such_job();
			}
			$w = self::prepare_words( $text, $pid );
			if ( empty( $w['ok'] ) ) {
				return $w;
			}
			$text = $w['text'];
			$said = $w['said'];
			$set  = array( 'anchor_kind' => 'project', 'anchor_id' => $pid, 'body' => $text );
			if ( $was !== $pid ) {
				$set['anchor_why'] = 'chosen';
				$set['share']      = 'me';   // moved to another job, it is the writer's until they share it there
			}
		}
		$moved = $was !== $pid;
		$again = $moved || $text !== (string) $r['body'];   // on another job, or with words its rules changed, it is read again
		if ( $again ) {
			$set += ZNOTE_Read::queued_cols( $uid, $text, ZNOTE_Read::state( $r['read_json'] ?? '' ), $moved );
		}
		if ( ! self::save( $id, $set ) ) {
			return self::not_saved();
		}
		// Words the job's rules changed are not kept in the history: they would hold the very code the job just sealed.
		self::log_it( $id, $uid, 'anchor', '' === $was ? '' : 'project:' . $was );
		if ( $again ) {
			ZNOTE_Read::soon( $id );
		}
		return array( 'ok' => true, 'said' => $said );
	}

	/**
	 * "Just you" or "Everyone on the job". The writer only. Sharing needs a job the writer may open now, or, on no job, a
	 * note kept with marketing. On a job the writer can no longer open, sharing stays refused, marketing or not: it would
	 * reach that job's people too.
	 */
	public static function set_share( int $uid, int $id, string $share ): array {
		if ( ! in_array( $share, self::SHARES, true ) ) {
			return self::no( __( 'Choose who the note is for.', 'zorderz' ) );
		}
		$o = self::own( $id, $uid );
		if ( empty( $o['ok'] ) ) {
			return $o;
		}
		$r    = $o['row'];
		$pid  = self::job_of( $r );
		$open = '' !== $pid ? null !== self::project( $pid, $uid ) : '' !== (string) ( $r['mkt_ref'] ?? '' );
		if ( 'job' === $share && ! $open ) {
			return self::no( __( 'Choose the job first.', 'zorderz' ) );
		}
		if ( ! self::save( $id, array( 'share' => $share ) ) ) {
			return self::not_saved();
		}
		self::log_it( $id, $uid, 'share', (string) $r['share'] );
		ZNOTE_Read::crew_answered( $id, $share );
		return array( 'ok' => true );
	}

	/** Can the people on a job be told of a note at all (an app answers for that, and messages can be sent)? */
	public static function can_tell( int $uid ): bool {
		return ! self::privacy_view( $uid ) && true === apply_filters( 'zdz_notes_can_tell', false );
	}

	/**
	 * "Tell the people on it": the writer's own note, shared with a job they may open now. Jobs sends the messages; the note's
	 * history keeps that it was done. said: what came of it, in words.
	 */
	public static function tell( int $uid, int $id ): array {
		if ( ! self::can_tell( $uid ) ) {
			return self::privacy_view( $uid ) ? self::not_in_pv() : self::no( __( 'Messages cannot be sent from here.', 'zorderz' ) );
		}
		$o = self::own( $id, $uid );
		if ( empty( $o['ok'] ) ) {
			return $o;
		}
		$r   = $o['row'];
		$pid = self::job_of( $r );
		if ( 'job' !== (string) $r['share'] || '' === $pid || null === self::project( $pid, $uid ) ) {
			return self::no( __( 'Share it with everyone on the job first.', 'zorderz' ) );
		}
		$t = apply_filters( 'zdz_notes_tell_people', null, $uid, $pid, (string) $r['body'] );
		if ( ! is_array( $t ) ) {
			return self::no( __( 'The people on this job could not be told just now. The note is shared all the same.', 'zorderz' ) );
		}
		$told = (int) ( $t['told'] ?? 0 );
		if ( $told > 0 ) {
			self::log_it( $id, $uid, 'tell', (string) $told );
			/* translators: %d: how many people */
			return array( 'ok' => true, 'said' => array( sprintf( _n( 'Told %d person in Messages.', 'Told %d people in Messages.', $told, 'zorderz' ), $told ) ) );
		}
		if ( (int) ( $t['lately'] ?? 0 ) > 0 ) {
			return array( 'ok' => true, 'said' => array( __( 'They had a message from you about this job a few minutes ago, so no other was sent.', 'zorderz' ) ) );
		}
		return array( 'ok' => true, 'said' => array( (int) ( $t['people'] ?? 0 ) > 0 ? __( 'No message could be sent to the people on this job.', 'zorderz' ) : __( 'Nobody else is on this job yet, so nobody was told.', 'zorderz' ) ) );
	}

	/**
	 * "Copy to the CRM": the writer's own note, shared with a job they may open now, on the lead of one of its jobs. Jobs asks
	 * whether they may work on that job, and writes it; the note's history keeps that it was done.
	 */
	public static function copy_crm( int $uid, int $id, int $job_id ): array {
		if ( self::privacy_view( $uid ) ) {
			return self::not_in_pv();
		}
		$o = self::own( $id, $uid );
		if ( empty( $o['ok'] ) ) {
			return $o;
		}
		$r   = $o['row'];
		$pid = self::job_of( $r );
		if ( 'job' !== (string) $r['share'] || '' === $pid || null === self::project( $pid, $uid ) ) {
			return self::no( __( 'Share it with everyone on the job first.', 'zorderz' ) );
		}
		/** Copy a shared note to the CRM: null when no app does, else { ok, error }. */
		$t = $job_id > 0 ? apply_filters( 'zdz_notes_copy_to_crm', null, $uid, $pid, $job_id, (string) $r['body'] ) : null;
		if ( ! is_array( $t ) || empty( $t['ok'] ) ) {
			return self::no( is_array( $t ) ? __( 'The CRM did not take it. The note is here all the same. Try again later.', 'zorderz' ) : __( 'This job has nothing in the CRM to write it on.', 'zorderz' ) );
		}
		self::log_it( $id, $uid, 'crm', (string) $job_id );
		return array( 'ok' => true, 'said' => array( __( 'Copied to the CRM.', 'zorderz' ) ) );
	}

	/** On which day were these notes last told of ('tell') or copied to the CRM ('crm')? [ note id => "Dec 3" ] */
	public static function told_on( array $note_ids, string $what = 'tell' ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $note_ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$t   = ZNOTE_DB::log();
		$out = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- this app's own table name and one %d for each note
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT note_id, MAX( logged_at ) AS told FROM {$t} WHERE action = %s AND note_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY note_id', array_merge( array( $what ), $ids ) ), ARRAY_A ) as $r ) {
			$out[ (int) $r['note_id'] ] = self::when_written( (string) $r['told'] );
		}
		return $out;
	}

	/** The writer's own shared notes on a job, of these rows: the ones that may have been told of. */
	private static function tellable( array $rows, int $uid ): array {
		return array_column( array_filter( $rows, static function ( $r ) use ( $uid ) {
			return (int) $r['author_id'] === $uid && 'job' === $r['share'] && '' !== self::job_of( $r );
		} ), 'id' );
	}

	/**
	 * "Not about this": the writer takes the marketing off the note. Only taking off: a note is put on marketing where it
	 * is written, or from the item's card. With no job left either, it is the writer's alone again.
	 */
	public static function set_mkt( int $uid, int $id, string $key ): array {
		if ( self::privacy_view( $uid ) ) {
			return self::not_in_pv();
		}
		if ( '' !== $key ) {
			return self::no( __( 'Open the sign, trailer or walk and add the note there.', 'zorderz' ) );
		}
		$o = self::own( $id, $uid );
		if ( empty( $o['ok'] ) ) {
			return $o;
		}
		$r = $o['row'];
		if ( '' === (string) ( $r['mkt_ref'] ?? '' ) ) {
			return array( 'ok' => true );
		}
		$set = array( 'mkt_ref' => '', 'mkt_why' => '', 'mkt_m' => null );
		if ( '' === self::job_of( $r ) ) {
			$set['share'] = 'me';
		}
		if ( ! self::save( $id, $set ) ) {
			return self::not_saved();
		}
		self::log_it( $id, $uid, 'mkt', (string) $r['mkt_ref'] );
		return array( 'ok' => true );
	}

	/** A real calendar day, from yesterday to AHEAD_DAYS ahead (the site's days). */
	public static function valid_day( string $d ): bool {
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $d, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return false;
		}
		$today = new DateTimeImmutable( ZNOTE_Today::today() );
		return $d >= $today->modify( '-1 day' )->format( 'Y-m-d' ) && $d <= $today->modify( '+' . self::AHEAD_DAYS . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * When it comes up: never, on a day, on the install day, or the next time at the job. The writer only. $by says who
	 * set it: 'person' (the note's own choices, Undo), 'said' or 'guess' (the ask bar: words said, or its own default),
	 * 'charts' (the optional reader, which never sets over 'person' or 'said').
	 */
	public static function set_when( int $uid, int $id, string $kind, string $date = '', string $by = 'person' ): array {
		if ( ! in_array( $by, self::WHEN_BYS, true ) ) {
			$by = 'person';
		}
		if ( ! in_array( $kind, self::WHENS, true ) ) {
			return self::no( __( 'Choose when it should come up.', 'zorderz' ) );
		}
		$o = self::own( $id, $uid );
		if ( empty( $o['ok'] ) ) {
			return $o;
		}
		$r = $o['row'];
		if ( 'date' !== $kind ) {
			$date = '';
		} elseif ( ! self::valid_day( $date ) ) {
			return self::no( __( 'Choose a day from today on.', 'zorderz' ) );
		}
		if ( in_array( $kind, array( 'install_day', 'next_visit' ), true ) && null === self::project( self::job_of( $r ), $uid ) ) {
			return self::no( __( 'Choose the job first.', 'zorderz' ) );
		}
		global $wpdb;
		$now = self::now();   // "the next time" counts from when it was set
		$was = (string) $r['when_kind'] . ( $r['when_date'] ? ' ' . $r['when_date'] : '' );
		if ( 'charts' === $by ) {
			// Written only if nobody chose a time while the note was being read, checked in the same statement.
			$t = ZNOTE_DB::notes();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table name
			$n = $wpdb->query( $wpdb->prepare(
				"UPDATE {$t} SET when_kind = %s, when_date = NULLIF( %s, '' ), when_set_at = %s, when_by = 'charts', updated_at = %s
				 WHERE id = %d AND deleted_at IS NULL AND ( when_by IN ( 'guess', 'charts' ) OR ( when_by = '' AND when_kind = 'none' ) )",
				$kind,
				$date,
				$now,
				$now,
				$id
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 1 !== (int) $n ) {
				return self::no( 'taken' );
			}
			self::log_it( $id, 0, 'when_charts', $was );   // not the writer's doing; Done, where it was pressed, stays
			return array( 'ok' => true );
		}
		if ( ! self::save( $id, array( 'when_kind' => $kind, 'when_date' => '' === $date ? null : $date, 'when_set_at' => $now, 'when_by' => $by ) ) ) {
			return self::not_saved();
		}
		// A changed time is a new reminder: Done pressed on the old one no longer hides it from anyone.
		$wpdb->delete( ZNOTE_DB::done(), array( 'note_id' => $id ) );
		self::log_it( $id, $uid, 'when', $was );
		ZNOTE_Read::when_set_by_person( $id );
		return array( 'ok' => true );
	}

	/** New words. The writer only; the earlier words are kept in the history. */
	public static function edit( int $uid, int $id, string $body ): array {
		$o = self::own( $id, $uid );
		if ( empty( $o['ok'] ) ) {
			return $o;
		}
		$r = $o['row'];
		$w = self::prepare_words( $body, self::job_of( $r ) );
		if ( empty( $w['ok'] ) ) {
			return $w;
		}
		if ( $w['text'] === (string) $r['body'] ) {
			return array( 'ok' => true, 'said' => $w['said'] );
		}
		$set = array( 'body' => $w['text'], 'edited_at' => self::now() ) + ZNOTE_Read::queued_cols( $uid, $w['text'], ZNOTE_Read::state( $r['read_json'] ?? '' ) );
		if ( ! self::save( $id, $set ) ) {
			return self::not_saved();
		}
		self::log_it( $id, $uid, 'edit', (string) $r['body'] );
		ZNOTE_Read::soon( $id );
		return array( 'ok' => true, 'said' => $w['said'] );
	}

	/** Remove (hide): the writer's own, or, for an administrator, a shared note they can read. */
	public static function remove( int $uid, int $id ): array {
		$r = self::row( $id );
		if ( ! $r || ! self::may_use( $uid ) || ! self::may_read( $r, $uid ) ) {
			return self::no( self::gone() );
		}
		$mine = (int) $r['author_id'] === $uid;
		$pv   = self::privacy_view( $uid );
		if ( ! $mine && ( $pv || 'job' !== $r['share'] || ! self::is_admin( $uid ) ) ) {
			return self::no( __( 'Only the person who wrote it can remove it.', 'zorderz' ) );
		}
		if ( $pv && ! ZNOTE_Privacy_View::may_write_on( self::job_of( $r ), $uid ) ) {
			return self::no( ZNOTE_Privacy_View::only_tests() );
		}
		if ( ! self::save( $id, array( 'deleted_at' => self::now(), 'deleted_by' => $uid ) ) ) {
			return self::no( __( 'That could not be removed. Try again.', 'zorderz' ) );
		}
		self::log_it( $id, $uid, 'remove' );
		return array( 'ok' => true );
	}

	/** Done (or not) on a reminder, for this person only. */
	public static function set_done( int $uid, int $id, bool $done ): array {
		global $wpdb;
		$r = self::row( $id );
		if ( ! $r || ! self::may_use( $uid ) || ! self::may_read( $r, $uid ) ) {
			return self::no( self::gone() );
		}
		if ( self::privacy_view( $uid ) && ! ZNOTE_Privacy_View::may_change( $r, $uid ) ) {
			return self::no( ZNOTE_Privacy_View::only_tests() );   // Done is a change too
		}
		$t = ZNOTE_DB::done();
		if ( ! $done ) {
			$wpdb->delete( $t, array( 'note_id' => $id, 'user_id' => $uid ) );
		} elseif ( null === $wpdb->get_var( $wpdb->prepare( "SELECT note_id FROM {$t} WHERE note_id = %d AND user_id = %d", $id, $uid ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table name
			$wpdb->insert( $t, array( 'note_id' => $id, 'user_id' => $uid, 'done_at' => self::now() ) );
		}
		return array( 'ok' => true );
	}

	/** Which of these notes has this person marked Done? [ note id => true ] */
	public static function done_for( int $uid, array $note_ids ): array {
		global $wpdb;
		$note_ids = array_values( array_filter( array_map( 'intval', $note_ids ) ) );
		if ( ! $note_ids ) {
			return array();
		}
		$t     = ZNOTE_DB::done();
		$marks = implode( ',', array_fill( 0, count( $note_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- this app's own table name and one %d for each note
		$got = (array) $wpdb->get_col( $wpdb->prepare( "SELECT note_id FROM {$t} WHERE user_id = %d AND note_id IN ({$marks})", array_merge( array( $uid ), $note_ids ) ) );
		return array_fill_keys( array_map( 'intval', $got ), true );
	}

	/* ------------------------------------------------------------------------------------------- lists */

	/** The writer's own notes, newest first; ok false when they could not be read. */
	public static function mine( int $uid, int $page = 1 ): array {
		global $wpdb;
		if ( ! ZNOTE_DB::ready() || ! self::may_use( $uid ) ) {
			return array( 'ok' => false, 'items' => array(), 'more' => false );
		}
		$t    = ZNOTE_DB::notes();
		$page = max( 1, $page );
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE author_id = %d AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table name
			$uid,
			self::PAGE + 1,
			( $page - 1 ) * self::PAGE
		), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return array( 'ok' => false, 'items' => array(), 'more' => false );
		}
		return array( 'ok' => true, 'items' => self::views( array_slice( $rows, 0, self::PAGE ), $uid ), 'more' => count( $rows ) > self::PAGE );
	}

	/** Notes kept with one job or one marketing item: everyone's shared ones and this person's own, newest first; null when they could not be read. */
	private static function kept_with( string $kind, string $key, int $uid ): ?array {
		global $wpdb;
		$t   = ZNOTE_DB::notes();
		$one = 'mkt' === $kind ? 'mkt_ref = %s' : "anchor_kind = 'project' AND anchor_id = %s";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- this app's own table name and one of the two conditions written out above
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$one} AND deleted_at IS NULL AND ( share = 'job' OR author_id = %d )", $key, $uid ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$one} AND deleted_at IS NULL AND ( share = 'job' OR author_id = %d ) ORDER BY created_at DESC, id DESC LIMIT %d", $key, $uid, self::ON_ANCHOR ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return array( 'items' => self::views( $rows, $uid ), 'more' => max( 0, $total - count( $rows ) ) );
	}

	/** The notes on a job this person may open. ok false: not theirs, or missing; failed: they could not be read. */
	public static function for_project( int $uid, string $pid ): array {
		self::$unread = false;
		$p            = self::project( $pid, $uid );
		if ( ! ZNOTE_DB::ready() || ! self::may_use( $uid ) || null === $p ) {
			return array( 'ok' => false, 'failed' => self::$unread );
		}
		$got = self::kept_with( 'project', $pid, $uid );
		if ( null === $got ) {
			return array( 'ok' => false, 'failed' => true );
		}
		$pv    = self::privacy_view( $uid );
		$label = (string) ( $p['label'] ?? '' );
		return array(
			'ok'      => true,
			'label'   => $pv ? ZNOTE_Privacy_View::street( $label ) : $label,
			'can_add' => ! $pv || ZNOTE_Privacy_View::may_write_on( $pid, $uid ),
		) + $got;
	}

	/** The notes kept with one marketing item this person may see (its own card). Missing and not theirs get one answer. */
	public static function for_mkt( int $uid, string $key ): array {
		$key = ZNOTE_Mkt::valid_key( $key );
		if ( '' === $key || ! ZNOTE_DB::ready() || ! self::may_use( $uid ) || self::privacy_view( $uid ) ) {
			return array( 'ok' => false );
		}
		$w = self::asked( static function () use ( $uid, $key ) { return ZNOTE_Mkt::where( $uid, $key ); } );
		if ( null === $w ) {
			return array( 'ok' => false, 'failed' => self::$unread );
		}
		$got = self::kept_with( 'mkt', $key, $uid );
		if ( null === $got ) {
			return array( 'ok' => false, 'failed' => true );
		}
		return array( 'ok' => true, 'label' => (string) ( $w['label'] ?? '' ), 'kind' => ZNOTE_Mkt::kind_of( $key ), 'can_add' => true ) + $got;
	}

	/* ------------------------------------------------------------------------------------------- what a page is sent */

	/** A person's initials as the platform shows them, never a name; '?' for someone with none. */
	public static function initials( int $uid ): string {
		if ( class_exists( 'ZDZ_Person_Color' ) && method_exists( 'ZDZ_Person_Color', 'for_user' ) ) {
			$c = ZDZ_Person_Color::for_user( $uid );
			if ( is_array( $c ) && ! empty( $c['initials'] ) ) {
				return (string) $c['initials'];
			}
		}
		$i = (string) get_user_meta( $uid, 'zdz_user_initials', true );
		if ( '' !== $i ) {
			return mb_strtoupper( mb_substr( $i, 0, 3 ) );
		}
		// Nobody has given them initials: the first letters of their name, so a note never reads "From ?".
		$u = get_userdata( $uid );
		$i = '';
		foreach ( $u ? preg_split( '/\s+/u', trim( (string) $u->display_name ), -1, PREG_SPLIT_NO_EMPTY ) : array() as $w ) {
			$i .= mb_strlen( $i ) < 2 ? mb_strtoupper( mb_substr( $w, 0, 1 ) ) : '';
		}
		return '' !== $i ? $i : '?';
	}

	/** A site day (Y-m-d) written the business's way: "Thu, Dec 3", "Thu 3 Dec". */
	public static function day_words( string $ymd, string $format = 'D, M j' ): string {
		try {
			$utc  = new DateTimeZone( 'UTC' );
			$noon = new DateTimeImmutable( $ymd . ' 12:00:00', $utc );
		} catch ( \Throwable $e ) {
			return $ymd;
		}
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ) {
			$format = (string) ZDZ_Business_Profile::date_text( $format );
		}
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $noon->getTimestamp(), $utc ) : $noon->format( $format );
	}

	/** The site's day of a stored time, in words. */
	public static function when_written( string $utc ): string {
		$day = self::site_time( $utc, 'Y-m-d' );
		return '' === $day ? '' : self::day_words( $day, 'M j' );
	}

	/** Words for when a note comes up; '' when it does not. */
	public static function when_words( array $row, ?array $p ): string {
		switch ( (string) $row['when_kind'] ) {
			case 'date':
				/* translators: %s: a day, e.g. "Thu, Dec 3" */
				return sprintf( __( 'On %s', 'zorderz' ), self::day_words( (string) $row['when_date'] ) );
			case 'install_day':
				$d = $p ? (string) ( $p['install_day'] ?? '' ) : '';
				if ( '' !== $d ) {
					/* translators: %s: a day, e.g. "Thu, Dec 3" */
					return sprintf( __( 'On the install day, %s', 'zorderz' ), self::day_words( $d ) );
				}
				return __( 'On the install day (not on the calendar: the next time you are there)', 'zorderz' );
			case 'next_visit':
				return __( 'The next time you are at this job', 'zorderz' );
			default:
				return '';
		}
	}

	/** Each row as the page is sent it, for this viewer. */
	public static function views( array $rows, int $uid ): array {
		$done = self::done_for( $uid, array_column( $rows, 'id' ) );
		$own  = self::tellable( $rows, $uid );
		$told = self::told_on( $own );
		$crm  = self::told_on( $own, 'crm' );
		$out  = array();
		foreach ( $rows as $r ) {
			$id    = (int) $r['id'];
			$out[] = self::view( $r, $uid, isset( $done[ $id ] ), array_filter( array( 'told' => $told[ $id ] ?? '', 'crm' => $crm[ $id ] ?? '' ), 'strlen' ) );
		}
		return $out;
	}

	/**
	 * One note as the page is sent it: only what this viewer may know. No name; the street only of a job they may open. Why a
	 * note is on a job is its writer's: "where you were" and "from your photos there" say where they have been.
	 */
	public static function view( array $r, int $uid, bool $done = false, array $extra = array() ): array {
		$mine   = (int) $r['author_id'] === $uid;
		$pid    = self::job_of( $r );
		$p      = '' !== $pid ? self::project( $pid, $uid ) : null;
		$anchor = null;
		if ( $p ) {
			$anchor = array( 'kind' => 'project', 'id' => $pid, 'label' => (string) ( $p['label'] ?? '' ), 'city' => (string) ( $p['city'] ?? '' ), 'why' => $mine ? (string) $r['anchor_why'] : '' );
		} elseif ( '' !== $pid ) {
			$anchor = array( 'kind' => 'project', 'id' => '', 'label' => '', 'city' => '', 'why' => '', 'closed' => true );
		}
		$pv         = self::privacy_view( $uid );
		$may_change = $mine && ( ! $pv || ZNOTE_Privacy_View::may_write_on( $pid, $uid ) );
		$fix        = '';
		if ( $mine && ( null !== $r['lat'] || self::places_used() ) ) {
			$fix = null === $r['lat'] ? 'none' : ( is_numeric( $r['acc'] ) && (float) $r['acc'] <= ZNOTE_Mkt::good_acc() ? 'good' : 'vague' );
		}
		$out = $extra + array(
			'id'         => (int) $r['id'],
			'body'       => (string) $r['body'],
			'author_id'  => (int) $r['author_id'],
			'author'     => $mine ? __( 'You', 'zorderz' ) : self::initials( (int) $r['author_id'] ),
			'mine'       => $mine,
			'share'      => (string) $r['share'],
			'when'       => array( 'kind' => (string) $r['when_kind'], 'date' => (string) ( $r['when_date'] ?? '' ), 'words' => self::when_words( $r, $p ) ),
			'anchor'     => $anchor,
			'mkt'        => $pv ? null : ZNOTE_Mkt::view( $r, $uid ),
			'written'    => self::when_written( (string) $r['created_at'] ),
			'edited'     => ! empty( $r['edited_at'] ),
			'done'       => $done,
			'fix'        => $fix,
			'can_edit'   => $may_change,
			'can_remove' => $may_change || ( ! $pv && 'job' === $r['share'] && self::is_admin( $uid ) ),
		);
		if ( $mine ) {
			$out['charts'] = ZNOTE_Read::view_bits( $r );   // what the reader made of it: its writer's to see, nobody else's
		}
		return $pv ? ZNOTE_Privacy_View::code_view( $out, $uid ) : $out;
	}
}
