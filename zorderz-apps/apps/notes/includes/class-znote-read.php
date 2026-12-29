<?php
/**
 * ZNOTE_Read - the optional reader: works out from a note's words when it matters, after the note is saved.
 *
 * OFF until an administrator turns it on (Zorderz, Settings, "Read notes to set reminders"). On, a note's words go to the
 * business's own Charts hub and nowhere else, through one filter:
 *
 *   apply_filters( 'zdz_charts_note_read', null, int $writer, array( text, origin, on_job, install_day, when_now, written ) )
 *       -> array( 'when' => none|date|install_day|next_visit, 'date' => 'Y-m-d', 'for_crew' => bool )   what it made of it
 *       -> array( 'sent' => false )                                                                      nothing was reached
 *       -> anything else                                                                                 it answered, but not usefully
 *
 * THE WRITER NEVER WAITS. A saved or edited note is marked 'queued' and read once the reply has gone back to the phone (at
 * the end of the same request where the server can do that, else by a scheduled job a minute later). A read first claims
 * the note for LEASE_S, so no note is read twice at once. A hub that could not be reached costs the note nothing: it waits
 * and is asked again for up to two days. An answer that failed is tried TRIES times. Either way the note is unchanged.
 *
 * WHAT IS DONE WITH THE ANSWER is decided here, never on the hub:
 *   when      set only where nobody chose: over the ask bar's own guess, over an earlier reading, or where there is no
 *             time at all. A time a person chose or said is never changed, and "none" never clears one. What it replaced
 *             is kept, so Undo puts it back.
 *   for_crew  only a suggestion to the writer, on a "Just you" note on a job. Sharing is the writer's press; "Keep it to
 *             me" is remembered.
 * Only the writer is ever shown any of it. A Privacy View account's notes are never read.
 *
 * read_json: t failed tries, h a hash of the words that were queued, q when, o the mark of the reader holding it, c the
 * crew suggestion stands, k "keep it to me" was said, p the time that was replaced { k, d, b }.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Read {

	/** off | on: may an administrator's hub read notes? */
	const MODE_OPTION = 'znote_reader_mode';

	const CRON    = 'znote_read_queue';
	const TRIES   = 3;         // answers that failed, then the note is left alone
	const PER_RUN = 5;         // notes one scheduled run reads at most
	const RUN_S   = 25;        // ... and for no longer than this
	const AFTER_S = 60;        // the scheduled job leaves a new note this long to the request that saved it
	const LEASE_S = 300;       // how long a claim lasts before another run may take the note
	const WAIT_S  = 300;       // the hub was not reached: asked again after this, and not counted as a try
	const HORIZON = 172800;    // ... for up to two days after it was queued

	/** @var array<int,bool> notes to read at the end of this request */
	private static $soon = array();

	/** Set in tests: fn(): bool, "the reply has gone and this request may go on". */
	public static $finish = null;

	public static function init(): void {
		add_action( self::CRON, array( __CLASS__, 'run_queue' ) );
	}

	/** Is the reader on? Only an administrator turns it on. */
	public static function on(): bool {
		return 'on' === get_option( self::MODE_OPTION, 'off' );
	}

	/** Would this person's notes be read? */
	private static function reads( int $uid ): bool {
		return self::on() && ! ZNOTE_Notes::privacy_view( $uid );
	}

	private static function at( int $unix ): string {
		return gmdate( 'Y-m-d H:i:s', $unix );
	}

	private static function hash( string $body ): string {
		return substr( hash( 'sha256', $body ), 0, 16 );
	}

	/** read_json as an array; empty for anything else. */
	public static function state( $json ): array {
		$j = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return is_array( $j ) ? $j : array();
	}

	/** May the reader set this note's time? Never over a person's; with nobody's name on it, only while there is none. */
	public static function may_set( array $r ): bool {
		$by = (string) ( $r['when_by'] ?? '' );
		return 'guess' === $by || 'charts' === $by || ( '' === $by && 'none' === (string) ( $r['when_kind'] ?? 'none' ) );
	}

	/**
	 * The reading columns for a note with these words: queued when the reader is on, else none. $was is its read_json now;
	 * $moved: it is on another job, so a suggestion about the last one, and "Keep it to me" said there, go.
	 */
	public static function queued_cols( int $uid, string $body, array $was = array(), bool $moved = false ): array {
		$j = array();
		if ( isset( $was['p'] ) ) {
			$j['p'] = $was['p'];
		}
		if ( ! $moved && ! empty( $was['k'] ) ) {
			$j['k'] = 1;
		}
		if ( ! self::reads( $uid ) ) {
			return array( 'read_state' => 'none', 'read_json' => $j ? wp_json_encode( $j ) : null, 'read_after' => null );
		}
		if ( ! $moved && ! empty( $was['c'] ) ) {
			$j['c'] = 1;   // a standing suggestion stays until the new reading says otherwise
		}
		$now = ZNOTE_Notes::clock();
		$j  += array( 't' => 0, 'h' => self::hash( $body ), 'q' => $now );
		return array( 'read_state' => 'queued', 'read_json' => wp_json_encode( $j ), 'read_after' => self::at( $now + self::AFTER_S ) );
	}

	/** Read this note after the reply, or, failing that, by the scheduled job. */
	public static function soon( int $id ): void {
		$r = self::on() ? ZNOTE_Notes::row( $id ) : null;
		if ( ! $r || 'queued' !== (string) $r['read_state'] ) {
			return;
		}
		if ( ! self::$soon ) {
			add_action( 'shutdown', array( __CLASS__, 'after_reply' ), 99 );
		}
		self::$soon[ $id ] = true;
		self::schedule( ZNOTE_Notes::clock() + self::AFTER_S + 5 );
	}

	/** The scheduled job runs at $when at the latest. */
	private static function schedule( int $when ): void {
		$next = wp_next_scheduled( self::CRON );
		if ( $next && $next <= $when ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON );
		}
		wp_schedule_single_event( $when, self::CRON );
	}

	/** Can the rest of this request run once the phone has its reply? */
	private static function finish(): bool {
		if ( is_callable( self::$finish ) ) {
			return (bool) call_user_func( self::$finish );
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			return (bool) fastcgi_finish_request();
		}
		if ( function_exists( 'litespeed_finish_request' ) ) {
			return (bool) litespeed_finish_request();
		}
		return false;   // the reply would wait: the scheduled job reads it instead
	}

	/** The end of the request that saved the note. */
	public static function after_reply(): void {
		$ids        = array_keys( self::$soon );
		self::$soon = array();
		if ( ! $ids || ! self::finish() ) {
			return;
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		foreach ( $ids as $id ) {
			self::read_one( (int) $id );
		}
	}

	/** The scheduled job: the notes whose time has come, soonest first, for a few seconds at most; then the next run. */
	public static function run_queue(): void {
		global $wpdb;
		if ( ! ZNOTE_DB::ready() ) {
			return;
		}
		$t = ZNOTE_DB::notes();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table name
		if ( ! self::on() ) {
			$wpdb->query( "UPDATE {$t} SET read_state = 'none', read_after = NULL WHERE read_state IN ( 'queued', 'reading' )" );   // turned off: nothing waits to be sent
			return;
		}
		$t0  = ZNOTE_Notes::clock();
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$t} WHERE deleted_at IS NULL AND read_state IN ( 'queued', 'reading' ) AND ( read_after IS NULL OR read_after <= %s ) ORDER BY read_after ASC, id ASC LIMIT %d",
			self::at( $t0 ),
			self::PER_RUN
		) );
		foreach ( (array) $ids as $id ) {
			if ( ZNOTE_Notes::clock() - $t0 >= self::RUN_S ) {
				break;
			}
			self::read_one( (int) $id, false );
		}
		$soonest = $wpdb->get_var( "SELECT MIN( COALESCE( read_after, created_at ) ) FROM {$t} WHERE deleted_at IS NULL AND read_state IN ( 'queued', 'reading' )" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $soonest ) {
			$at = strtotime( $soonest . ' UTC' );
			self::schedule( max( ZNOTE_Notes::clock() + 60, false === $at ? 0 : $at ) );
		}
	}

	/**
	 * Take the note to read it, in one statement. $own: the request that saved it may take a queued note at once;
	 * otherwise its time must have come. A claim another reader holds is taken only once it has run out.
	 *
	 * @return string This reader's mark, or '' when the note was not free.
	 */
	private static function claim( int $id, bool $own ): string {
		global $wpdb;
		$t   = ZNOTE_DB::notes();
		$now = self::at( ZNOTE_Notes::clock() );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table name
		$n = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET read_state = 'reading', read_after = %s WHERE id = %d AND deleted_at IS NULL
			 AND ( ( read_state = 'queued' AND ( %d = 1 OR read_after IS NULL OR read_after <= %s ) ) OR ( read_state = 'reading' AND read_after <= %s ) )",
			self::at( ZNOTE_Notes::clock() + self::LEASE_S ),
			$id,
			$own ? 1 : 0,
			$now,
			$now
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 !== (int) $n ) {
			return '';
		}
		$r      = ZNOTE_Notes::row( $id );
		$j      = self::state( $r['read_json'] ?? '' );
		$j['o'] = bin2hex( random_bytes( 6 ) );
		ZNOTE_Notes::put( $id, array( 'read_json' => wp_json_encode( $j ) ) );
		return $j['o'];
	}

	/** Give the note back to the queue, to be asked about at $when ($tried: the hub answered with a failure). */
	private static function release( int $id, array $j, int $when, bool $tried ): string {
		unset( $j['o'] );
		if ( $tried ) {
			$j['t'] = (int) ( $j['t'] ?? 0 ) + 1;
		}
		$now  = ZNOTE_Notes::clock();
		$left = ( $tried && $j['t'] >= self::TRIES ) || $now - (int) ( $j['q'] ?? $now ) >= self::HORIZON;
		ZNOTE_Notes::put( $id, array( 'read_state' => $left ? 'failed' : 'queued', 'read_json' => wp_json_encode( $j ), 'read_after' => $left ? null : self::at( $when ) ) );
		if ( $left ) {
			return 'failed';
		}
		self::schedule( max( $when, $now + 60 ) );
		return $tried ? 'retry' : 'wait';
	}

	/** Read one note and apply the answer by the rules above. Returns what was done, for tests. */
	public static function read_one( int $id, bool $own = true ): string {
		if ( ! self::on() ) {
			return 'off';
		}
		$mark = self::claim( $id, $own );
		if ( '' === $mark ) {
			$r = ZNOTE_Notes::row( $id );
			return $r && in_array( (string) $r['read_state'], array( 'queued', 'reading' ), true ) ? 'busy' : 'not_queued';
		}
		$r   = ZNOTE_Notes::row( $id );
		$j   = self::state( $r['read_json'] ?? '' );
		$uid = (int) $r['author_id'];
		$now = ZNOTE_Notes::clock();
		if ( ! self::reads( $uid ) || ( $j['h'] ?? '' ) !== self::hash( (string) $r['body'] ) ) {
			// The writer's account may no longer be read, or the words changed without being queued again: start from what is there.
			ZNOTE_Notes::put( $id, self::queued_cols( $uid, (string) $r['body'], $j ) );
			return 'changed';
		}
		if ( $now - (int) ( $j['q'] ?? $now ) >= self::HORIZON ) {
			return self::release( $id, $j, $now, false );
		}
		$pid = ZNOTE_Notes::job_of( $r );
		$p   = '' !== $pid ? ZNOTE_Notes::project( $pid, $uid ) : null;
		$got = has_filter( 'zdz_charts_note_read' ) ? apply_filters( 'zdz_charts_note_read', null, $uid, array(
			'text'        => (string) $r['body'],
			'origin'      => (string) $r['origin'],
			'on_job'      => null !== $p,
			'install_day' => $p ? (string) ( $p['install_day'] ?? '' ) : '',
			'when_now'    => (string) $r['when_kind'],
			'written'     => ZNOTE_Notes::site_time( (string) $r['created_at'], 'Y-m-d H:i' ),
		) ) : array( 'sent' => false );   // nobody to ask: nothing is counted
		$r2 = ZNOTE_Notes::row( $id );   // the writer may have changed it meanwhile
		$j2 = self::state( $r2['read_json'] ?? '' );
		if ( ! $r2 || 'reading' !== (string) $r2['read_state'] || ( $j2['o'] ?? '' ) !== $mark ) {
			return 'changed';   // removed, or new words were queued: that reading is the one that counts
		}
		if ( ( $j2['h'] ?? '' ) !== self::hash( (string) $r2['body'] ) ) {
			ZNOTE_Notes::put( $id, self::queued_cols( $uid, (string) $r2['body'], $j2 ) );
			return 'changed';
		}
		$now = ZNOTE_Notes::clock();
		if ( is_array( $got ) && false === ( $got['sent'] ?? null ) ) {
			return self::release( $id, $j2, $now + self::WAIT_S, false );
		}
		if ( ! is_array( $got ) || ! isset( $got['when'] ) ) {
			return self::release( $id, $j2, $now + 120 * ( (int) ( $j2['t'] ?? 0 ) + 1 ), true );
		}
		$did  = array();
		$kind = (string) $got['when'];
		$date = 'date' === $kind ? (string) ( $got['date'] ?? '' ) : '';
		if ( 'none' !== $kind && self::may_set( $r2 ) && ( $kind !== (string) $r2['when_kind'] || $date !== (string) ( $r2['when_date'] ?? '' ) ) ) {
			$set = ZNOTE_Notes::set_when( $uid, $id, $kind, $date, 'charts' );
			if ( ! empty( $set['ok'] ) ) {
				$did[] = 'when';
				if ( 'charts' !== (string) $r2['when_by'] ) {   // the time before the reader first set one, for Undo
					$j2['p'] = array( 'k' => (string) $r2['when_kind'], 'd' => (string) ( $r2['when_date'] ?? '' ), 'b' => (string) $r2['when_by'] );
				}
			}
		}
		$r3 = ZNOTE_Notes::row( $id ) ?: $r2;
		unset( $j2['o'], $j2['c'] );
		if ( ! empty( $got['for_crew'] ) && empty( $j2['k'] ) && 'me' === (string) $r3['share'] && null !== $p ) {
			$j2['c'] = 1;
			$did[]   = 'crew';
		}
		ZNOTE_Notes::put( $id, array( 'read_state' => 'done', 'read_json' => wp_json_encode( $j2 ), 'read_after' => null ) );
		return $did ? implode( '+', $did ) : 'nothing';
	}

	/** The writer chose who sees the note: the suggestion is answered, and "Keep it to me" is remembered. */
	public static function crew_answered( int $id, string $share ): void {
		$r = ZNOTE_Notes::row( $id );
		$j = self::state( $r['read_json'] ?? '' );
		if ( isset( $j['c'] ) ) {
			unset( $j['c'] );
			if ( 'me' === $share ) {
				$j['k'] = 1;
			}
			ZNOTE_Notes::put( $id, array( 'read_json' => wp_json_encode( $j ) ) );
		}
	}

	/** The writer set the time themselves: what the reader replaced is no longer there to put back. */
	public static function when_set_by_person( int $id ): void {
		$r = ZNOTE_Notes::row( $id );
		$j = self::state( $r['read_json'] ?? '' );
		if ( isset( $j['p'] ) ) {
			unset( $j['p'] );
			ZNOTE_Notes::put( $id, array( 'read_json' => $j ? wp_json_encode( $j ) : null ) );
		}
	}

	/** What the page is told, for the note's writer only: is it still being read, did it set the time (and what Undo puts back), does the crew suggestion stand. */
	public static function view_bits( array $r ): array {
		$j   = self::state( $r['read_json'] ?? '' );
		$set = 'charts' === (string) ( $r['when_by'] ?? '' ) && 'none' !== (string) $r['when_kind'];
		$was = array( 'kind' => 'none', 'date' => '' );
		$p   = $set && is_array( $j['p'] ?? null ) ? $j['p'] : array();
		$k   = (string) ( $p['k'] ?? '' );
		if ( 'date' === $k && ZNOTE_Notes::valid_day( (string) ( $p['d'] ?? '' ) ) ) {
			$was = array( 'kind' => 'date', 'date' => (string) $p['d'] );
		} elseif ( 'install_day' === $k || 'next_visit' === $k ) {
			$was = array( 'kind' => $k, 'date' => '' );
		}
		return array(
			'reading'  => self::on() && in_array( (string) ( $r['read_state'] ?? '' ), array( 'queued', 'reading' ), true ),
			'set_when' => $set,
			'was'      => $was,
			'crew'     => ! empty( $j['c'] ) && 'me' === (string) $r['share'] && 'project' === (string) $r['anchor_kind'],
		);
	}
}
