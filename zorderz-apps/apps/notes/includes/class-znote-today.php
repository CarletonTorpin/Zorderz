<?php
/**
 * ZNOTE_Today - the reminders that come up for one person today, worked out on every read and never stored.
 *
 * FOR WHOM
 *   - the writer, for every reminder they wrote;
 *   - for a note shared on a job, each person who is ON that job, as the Jobs app says (zdz_notes_on_job_ids), and who
 *     may open it. Somebody who can only see the job reads the note there and is not reminded;
 *   - for a note shared at a yard sign, a trailer or a walk, the person that marketing is theirs, on its date.
 *
 * WHEN
 *   date          that day; the next morning again as "Yesterday" while Done was not pressed; then only where it is kept
 *   install_day   the day the calendar holds for the job, the same way; while it holds none, as next_visit
 *   next_visit    any day this person's own photos of that day put them at the job, from the day after it was set, until
 *                 they press Done
 *
 * Nobody is sent anything: reminders wait on the Today list of the home card. Done is per person.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Today {

	const MAX_ITEMS = 20;
	const MAX_ROWS  = 400;
	const KEEP_DAYS = 400;   // reminders written within this many days are looked at

	/** The site's day now, Y-m-d. */
	public static function today(): string {
		return ZNOTE_Notes::site_now( 'Y-m-d' );
	}

	/**
	 * Shared notes due for this person through one column, never the whole business's notes: null when they could not be read.
	 *
	 * @param string   $where The condition written out by the caller: "anchor_kind = 'project' AND anchor_id" or "mkt_ref".
	 * @param string[] $keys  Job ids or marketing keys, already checked.
	 * @param array    $since [ written since, today, yesterday ].
	 */
	private static function shared( string $where, array $keys, int $uid, array $since ): ?array {
		global $wpdb;
		$t     = ZNOTE_DB::notes();
		$marks = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- this app's own table name, a condition written out in for_user(), and one %s for each key
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE share = 'job' AND {$where} IN ({$marks}) AND author_id <> %d AND deleted_at IS NULL AND created_at >= %s
			 AND ( ( when_kind = 'date' AND when_date IN ( %s, %s ) ) OR when_kind IN ( 'install_day', 'next_visit' ) ) ORDER BY id DESC LIMIT %d",
			array_merge( $keys, array( $uid ), $since, array( self::MAX_ROWS ) )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return '' !== (string) $wpdb->last_error ? null : $rows;
	}

	/**
	 * Today's reminders for this person, most pressing first. ok false: they could not be read, which is never shown as an
	 * empty day.
	 *
	 * @return array{ok:bool,items:array,more:int}
	 */
	public static function for_user( int $uid ): array {
		global $wpdb;
		$failed = array( 'ok' => false, 'items' => array(), 'more' => 0 );
		if ( ! ZNOTE_DB::ready() || ! ZNOTE_Notes::may_use( $uid ) ) {
			return $failed;
		}
		$today = self::today();
		$yday  = ( new DateTimeImmutable( $today ) )->modify( '-1 day' )->format( 'Y-m-d' );
		$since = array( gmdate( 'Y-m-d H:i:s', ZNOTE_Notes::clock() - self::KEEP_DAYS * 86400 ), $today, $yday );
		$t     = ZNOTE_DB::notes();

		// Their own.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table name
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE author_id = %d AND deleted_at IS NULL AND created_at >= %s
			 AND ( ( when_kind = 'date' AND when_date IN ( %s, %s ) ) OR when_kind IN ( 'install_day', 'next_visit' ) ) ORDER BY id DESC LIMIT %d",
			$uid,
			$since[0],
			$since[1],
			$since[2],
			self::MAX_ROWS
		), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return $failed;
		}

		// Shared on a job they are on.
		$jobs = ZNOTE_Notes::project_ids( apply_filters( 'zdz_notes_on_job_ids', null, $uid ) );
		$more = $jobs ? self::shared( "anchor_kind = 'project' AND anchor_id", $jobs, $uid, $since ) : array();
		if ( null === $more ) {
			return $failed;
		}
		$rows = array_merge( $rows, $more );

		// Shared at marketing of their own. The apps are asked only when such a note is due at all (most days none is).
		$any = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE share = 'job' AND mkt_ref <> '' AND author_id <> %d AND deleted_at IS NULL AND created_at >= %s AND when_kind = 'date' AND when_date IN ( %s, %s ) LIMIT 1", $uid, $since[0], $since[1], $since[2] ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== (string) $wpdb->last_error ) {
			return $failed;
		}
		$keys = null !== $any ? ZNOTE_Mkt::mine_keys( $uid ) : array();
		$more = $keys ? self::shared( 'mkt_ref', $keys, $uid, $since ) : array();
		if ( null === $more ) {
			return $failed;
		}
		$seen = array_fill_keys( array_map( 'intval', array_column( $rows, 'id' ) ), true );
		foreach ( $more as $r ) {
			if ( ! isset( $seen[ (int) $r['id'] ] ) ) {   // a note on their job and at their sign comes up once
				$rows[] = $r;
			}
		}

		$own  = array_fill_keys( $keys, true );
		$done = ZNOTE_Notes::done_for( $uid, array_column( $rows, 'id' ) );
		$due  = array();
		foreach ( $rows as $r ) {
			$why = isset( $done[ (int) $r['id'] ] ) ? '' : self::due( $r, $uid, $today, $yday, $own );
			if ( '' !== $why ) {
				$due[] = array( $r, $why );
			}
		}
		$rank = array( 'today' => 0, 'here' => 1, 'yesterday' => 2 );
		usort( $due, static function ( $a, $b ) use ( $rank ) {
			return ( $rank[ $a[1] ] <=> $rank[ $b[1] ] ) ?: ( (int) $b[0]['id'] <=> (int) $a[0]['id'] );
		} );
		$items = array();
		foreach ( array_slice( $due, 0, self::MAX_ITEMS ) as $d ) {
			$items[] = ZNOTE_Notes::view( $d[0], $uid, false, array( 'due' => $d[1] ) );
		}
		return array( 'ok' => true, 'items' => $items, 'more' => max( 0, count( $due ) - self::MAX_ITEMS ) );
	}

	/**
	 * Why this reminder comes up for this person today: 'today', 'here', 'yesterday', or '' (not today).
	 *
	 * @param array<string,bool> $own_marketing The keys of the marketing that is this person's own.
	 */
	public static function due( array $r, int $uid, string $today, string $yday, array $own_marketing = array() ): string {
		$pid  = ZNOTE_Notes::job_of( $r );
		$p    = '' !== $pid ? ZNOTE_Notes::project( $pid, $uid ) : null;
		$kind = (string) $r['when_kind'];
		if ( (int) $r['author_id'] !== $uid ) {
			// Someone else's: shared, and either on a job this person is on, or at marketing of their own that they may
			// still see. Through marketing alone only a date counts: the install day and the next visit are the job's.
			if ( 'job' !== (string) $r['share'] ) {
				return '';
			}
			if ( null === $p || empty( $p['on_job'] ) ) {
				$ref = (string) ( $r['mkt_ref'] ?? '' );
				if ( 'date' !== $kind || '' === $ref || ! isset( $own_marketing[ $ref ] ) || ! ZNOTE_Mkt::may_see( $uid, $ref ) ) {
					return '';
				}
			}
		}
		if ( 'date' === $kind ) {
			return self::by_day( (string) $r['when_date'], $today, $yday );
		}
		if ( null === $p ) {
			return '';   // the install day and the next visit need the job, and one this person may open
		}
		if ( 'install_day' === $kind ) {
			$d = (string) ( $p['install_day'] ?? '' );
			if ( '' !== $d ) {
				return self::by_day( $d, $today, $yday );
			}
			$kind = 'next_visit';   // the calendar holds no day yet
		}
		if ( 'next_visit' === $kind ) {
			$set = ZNOTE_Notes::site_time( (string) ( ! empty( $r['when_set_at'] ) ? $r['when_set_at'] : $r['created_at'] ), 'Y-m-d' );
			if ( '' === $set || $set >= $today ) {
				return '';   // "the next time" is never the visit it was set on
			}
			return true === apply_filters( 'zdz_notes_at_project', null, $uid, $pid ) ? 'here' : '';
		}
		return '';
	}

	private static function by_day( string $d, string $today, string $yday ): string {
		if ( $d === $today ) {
			return 'today';
		}
		return $d === $yday ? 'yesterday' : '';
	}
}
