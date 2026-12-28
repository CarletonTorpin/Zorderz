<?php
/**
 * ZSCH_Participants — an event carries a REAL party, not a typed email.
 *
 * Before this, a calendar event's "attendees" were a JSON string of email
 * addresses that had never produced an invitation (the app-level Graph mailbox
 * app was never configured, so `attendees[]` went nowhere). A participant is now
 * a real staff account (a `ZDZ_Party`), stored in wp_zsch_participants.
 *
 * WHAT A PARTICIPANT IS (three consequences, all realized here or by consumers):
 *   1. SEES the event — including an owner's personal (private) event. That is a
 *      DISCLOSURE, so adding a participant is gated as an EDIT (can_modify), and
 *      the disclosure is BOUNDED to the added party: ZSCH_Appointments::query()
 *      folds in events the viewer participates in (participant-scoped, never a
 *      blanket "make it public to the whole team").
 *   2. COUNTS AS BUSY — in Zsch_Suggest::open_slots() (and, as consumers adopt it,
 *      the team grid + chat availability lookup).
 *   3. Is a real PARTY — the picker is ZDZ_Party::selectable_people() (active,
 *      emailable, NON-kiosk, non-inactive). A device is NEVER a party
 *      (may_be_added() refuses the kiosk); the owner is never a participant row
 *      (you cannot remove yourself).
 *
 * TWO ACTIONS, DELIBERATELY LEFT UNWIRED: zsch_participant_added / _removed fire
 * with zero subscribers. "Being on an appointment is not being assigned to a job."
 *
 * IDOR: every mutating call RE-GATES per object (re-reads the appointment, re-runs
 * can_modify) — a client-supplied appointment id or user id is never trusted.
 *
 * NO MONEY: a participant row carries an id and a timestamp — never a figure.
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Participants {

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zsch_participants';
	}

	/* ===================================================================
	 * ELIGIBILITY — a device is never a party.
	 * =================================================================== */

	/**
	 * May this user be ADDED as a participant? The kiosk (a shared device) is
	 * refused, and the candidate must be in the authoritative selectable roster
	 * (ZDZ_Party — active, emailable, non-kiosk, non-inactive). Fail-closed.
	 *
	 * @param int $user_id
	 * @return bool
	 */
	public static function may_be_added( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		// A device is never a party — even before the roster check.
		if ( function_exists( 'zsch_user_is_read_only' ) && zsch_user_is_read_only( $user_id ) ) {
			return false;
		}
		// Must be a selectable Party (the roster already excludes kiosk + inactive).
		if ( class_exists( 'ZDZ_Party' ) && is_callable( array( 'ZDZ_Party', 'selectable_people' ) ) ) {
			foreach ( ZDZ_Party::selectable_people( array( 'include_self' => true ) ) as $p ) {
				if ( (int) ( $p['id'] ?? 0 ) === $user_id ) {
					return true;
				}
			}
			return false; // a real user who is not a selectable party (no email / inactive) — refuse.
		}
		// Party model unavailable — fall back to "a real, existing account".
		return function_exists( 'get_userdata' ) ? (bool) get_userdata( $user_id ) : false;
	}

	/**
	 * Everybody may_be_added() says yes to, in one read of the roster: { id, name, initials }. For the picker; adding asks again.
	 *
	 * @return array<int,array{id:int,name:string,initials:string}>
	 */
	public static function addable(): array {
		$rows = array();
		if ( class_exists( 'ZDZ_Party' ) && is_callable( array( 'ZDZ_Party', 'selectable_people' ) ) ) {
			$rows = ZDZ_Party::selectable_people( array( 'include_self' => true ) );
		} elseif ( class_exists( 'ZSCH_Availability' ) ) {
			foreach ( ZSCH_Availability::team_members() as $m ) {
				$rows[] = array( 'id' => $m['user_id'], 'name' => $m['name'] );
			}
		}
		$out = array();
		foreach ( $rows as $p ) {
			$uid = (int) ( $p['id'] ?? 0 );
			if ( $uid > 0 && ! ( function_exists( 'zsch_user_is_read_only' ) && zsch_user_is_read_only( $uid ) ) ) {
				$name  = (string) ( $p['name'] ?? '' );
				$out[] = array( 'id' => $uid, 'name' => $name, 'initials' => (string) ( $p['initials'] ?? '' ) ?: self::initials( $name ) );
			}
		}
		return $out;
	}

	/* ===================================================================
	 * WRITE — add / remove. Gated as an EDIT (IDOR re-gate per object).
	 * =================================================================== */

	/**
	 * Add one or more participants to an appointment.
	 *
	 * Gated as an EDIT: the actor must be able to MODIFY the appointment
	 * (can_modify) — because adding a participant DISCLOSES the event to them.
	 * Each candidate is re-checked with may_be_added(). The owner is silently
	 * skipped (already implicitly on it). Adding a participant to a personal
	 * event PROMOTES its disclosure to the added party (participant-scoped
	 * visibility) — never a blanket public flip.
	 *
	 * @param int   $actor    the acting user.
	 * @param int   $appt_id  the appointment.
	 * @param int[] $user_ids candidate party ids.
	 * @return array{ok:bool,error?:string,added?:int[],skipped?:int[]}
	 */
	public static function add( int $actor, int $appt_id, array $user_ids ): array {
		global $wpdb;
		$appt_id = (int) $appt_id;
		if ( $actor <= 0 || $appt_id <= 0 ) {
			return array( 'ok' => false, 'error' => 'bad_args' );
		}
		// IDOR RE-GATE per object: re-read the appointment and re-run the edit gate.
		$appt = self::appointment_raw( $appt_id );
		if ( null === $appt ) {
			return array( 'ok' => false, 'error' => 'no_appointment' );
		}
		if ( ! self::can_modify( $actor, $appt ) ) {
			return array( 'ok' => false, 'error' => 'forbidden' );
		}
		/* On a test visit (ZSCH_PV_Test), everyone added is one of the two it is for:
		 * anyone else would see it in full. One outside: refused, nobody added. */
		$two = self::test_two( $appt );
		if ( null !== $two && array_diff( array_filter( array_map( 'intval', $user_ids ) ), $two ) ) {
			return array( 'ok' => false, 'error' => 'test_visit' );
		}

		$owner_id = (int) ( $appt['owner_user_id'] ?? 0 );
		$added    = array();
		$skipped  = array();
		foreach ( array_values( array_unique( array_map( 'intval', $user_ids ) ) ) as $uid ) {
			if ( $uid <= 0 || $uid === $owner_id ) {
				$skipped[] = $uid; // the owner is never a row (implicitly on it).
				continue;
			}
			if ( ! self::may_be_added( $uid ) ) {
				$skipped[] = $uid; // kiosk / not a selectable party.
				continue;
			}
			// Idempotent revive-or-insert on UNIQUE(appointment, user).
			$existing = $wpdb->get_row(
				$wpdb->prepare( 'SELECT id, removed_at FROM ' . self::table() . ' WHERE appointment_id = %d AND user_id = %d', $appt_id, $uid ),
				ARRAY_A
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( is_array( $existing ) ) {
				if ( null !== ( $existing['removed_at'] ?? null ) ) {
					$wpdb->update(
						self::table(),
						array( 'removed_at' => null, 'added_by' => $actor, 'added_at' => self::now() ),
						array( 'id' => (int) $existing['id'] ),
						array( '%s', '%d', '%s' ),
						array( '%d' )
					); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					$added[] = $uid;
				}
				// already active → no-op (not counted as newly added).
				continue;
			}
			$ok = $wpdb->insert(
				self::table(),
				array(
					'appointment_id' => $appt_id,
					'user_id'        => $uid,
					'added_by'       => $actor,
					'added_at'       => self::now(),
					'removed_at'     => null,
				),
				array( '%d', '%d', '%d', '%s', '%s' )
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( $ok ) {
				$added[] = $uid;
			}
		}

		foreach ( $added as $uid ) {
			// Heard by ZSCH_Writeback only: "on an appointment" is not "assigned to a job".
			if ( function_exists( 'do_action' ) ) {
				do_action( 'zsch_participant_added', $appt_id, $uid, $actor );
			}
		}

		return array( 'ok' => true, 'added' => $added, 'skipped' => array_values( array_filter( $skipped ) ) );
	}

	/**
	 * Remove one participant (soft — keeps the row, so a re-add is a revive). The
	 * copy in their own calendar is taken out by ZSCH_Writeback, which hears of it
	 * from the action below. Gated as an edit (IDOR re-gate). The owner is not a row, so there is nothing to
	 * remove for them.
	 *
	 * @param int $actor
	 * @param int $appt_id
	 * @param int $user_id
	 * @return array{ok:bool,error?:string}
	 */
	public static function remove( int $actor, int $appt_id, int $user_id ): array {
		global $wpdb;
		$appt_id = (int) $appt_id;
		$user_id = (int) $user_id;
		if ( $actor <= 0 || $appt_id <= 0 || $user_id <= 0 ) {
			return array( 'ok' => false, 'error' => 'bad_args' );
		}
		$appt = self::appointment_raw( $appt_id );
		if ( null === $appt ) {
			return array( 'ok' => false, 'error' => 'no_appointment' );
		}
		if ( ! self::can_modify( $actor, $appt ) ) {
			return array( 'ok' => false, 'error' => 'forbidden' );
		}
		$wpdb->update(
			self::table(),
			array( 'removed_at' => self::now() ),
			array( 'appointment_id' => $appt_id, 'user_id' => $user_id, 'removed_at' => null ),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( function_exists( 'do_action' ) ) {
			do_action( 'zsch_participant_removed', $appt_id, $user_id, $actor );
		}
		return array( 'ok' => true );
	}

	/* ===================================================================
	 * READ
	 * =================================================================== */

	/**
	 * Active participant user ids for an appointment (owner excluded — it is never
	 * a row). Ints from the DB.
	 *
	 * @param int $appt_id
	 * @return int[]
	 */
	public static function participant_ids( int $appt_id ): array {
		global $wpdb;
		$appt_id = (int) $appt_id;
		if ( $appt_id <= 0 ) {
			return array();
		}
		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT user_id FROM ' . self::table() . ' WHERE appointment_id = %d AND removed_at IS NULL', $appt_id )
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Same as participant_ids(); the name the series writes use when they copy
	 * or merge a crew onto another row.
	 *
	 * @param int $appt_id
	 * @return int[]
	 */
	public static function user_ids_for( int $appt_id ): array {
		return self::participant_ids( $appt_id );
	}

	/**
	 * Active participant ids for MANY appointments in one read — the batched
	 * form query() uses so a page of 1000 rows is one query, not 1000.
	 *
	 * @param int[] $appt_ids
	 * @return array<int,int[]> appointment id => participant user ids
	 */
	public static function map_for( array $appt_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $appt_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in   = implode( ',', $chunk ); // ints from the caller's own rows, cast above
			$rows = $wpdb->get_results(
				'SELECT appointment_id, user_id FROM ' . self::table() . " WHERE appointment_id IN ({$in}) AND removed_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- self::table() is $wpdb->prefix plus a fixed name; $in is a list of ints cast above.
				ARRAY_A
			);
			foreach ( (array) $rows as $r ) {
				$out[ (int) $r['appointment_id'] ][] = (int) $r['user_id'];
			}
		}
		return $out;
	}

	/**
	 * The appointment ids a user is an active participant of (for the query()
	 * visibility fold-in and the busy overlay). Optionally window-bounded via a
	 * caller join; here we return the id set (bounded by LIMIT for safety).
	 *
	 * @param int $user_id
	 * @return int[]
	 */
	public static function appointment_ids_for_participant( int $user_id ): array {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return array();
		}
		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT appointment_id FROM ' . self::table() . ' WHERE user_id = %d AND removed_at IS NULL LIMIT 2000', $user_id )
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	/** Is this user an active participant of the appointment? */
	public static function is_participant( int $appt_id, int $user_id ): bool {
		return in_array( (int) $user_id, self::participant_ids( (int) $appt_id ), true );
	}

	/**
	 * Present the current participants for the UI: id / name / initials
	 * (email stays server-side, matching ZDZ_Party's privacy posture), and how
	 * the copy in their own calendar stands: 'off' without one, else 'pending',
	 * 'synced', 'error', or 'orphan' (they deleted it). Never which calendar.
	 * The owner is not included (it is shown by the UI separately as "you"/owner).
	 *
	 * @param int $appt_id
	 * @return array<int,array{user_id:int,name:string,initials:string,writeback:string}>
	 */
	public static function list_for( int $appt_id ): array {
		$out    = array();
		$copies = class_exists( 'ZSCH_Writeback' ) ? ( ZSCH_Writeback::states_map( array( $appt_id ) )[ $appt_id ] ?? array() ) : array();
		foreach ( self::participant_ids( (int) $appt_id ) as $uid ) {
			$name = '';
			if ( function_exists( 'get_userdata' ) ) {
				$u = get_userdata( $uid );
				$name = $u ? (string) $u->display_name : '';
			}
			$out[] = array(
				'user_id'  => $uid,
				'name'     => $name,
				'initials' => self::initials( $name, (int) $uid ),
				'writeback' => $copies[ $uid ] ?? 'off',
			);
		}
		return $out;
	}

	/** How the copy in the own calendar of whoever the appointment belongs to stands: the states of list_for(). */
	public static function owner_state( int $appt_id ): string {
		$row = is_callable( array( 'ZSCH_Appointments', 'get_raw' ) ) ? ZSCH_Appointments::get_raw( $appt_id ) : null;
		$uid = $row ? (int) ( is_array( $row ) ? ( $row['owner_user_id'] ?? 0 ) : ( $row->owner_user_id ?? 0 ) ) : 0;
		return $uid > 0 && class_exists( 'ZSCH_Writeback' ) ? (string) ( ZSCH_Writeback::states_map( array( $appt_id ) )[ $appt_id ][ $uid ] ?? 'off' ) : 'off';
	}

	/**
	 * Busy intervals contributed by a user's participations in a UTC window — an
	 * event you are ON counts against your free time. Reads the LOCAL appointment
	 * rows (no network). Returns [ {start_utc,end_utc} ] in 'Y-m-d H:i:s'.
	 *
	 * A repeating appointment is expanded across the window the same way the
	 * calendar read expands it (ZSCH_Appointments::window_where() and
	 * expand_window()), so a participant is busy at EVERY occurrence, not only
	 * the first. An occurrence moved by an override counts at its new time; a
	 * cancelled one does not count. An override carries its own participant
	 * list, so an occurrence counts only when this user is on the row it came
	 * from (see busy_from_rows()).
	 *
	 * @param int    $user_id
	 * @param string $start_utc 'Y-m-d H:i:s'
	 * @param string $end_utc
	 * @return array<int,array{start_utc:string,end_utc:string}>
	 */
	public static function busy_for( int $user_id, string $start_utc, string $end_utc ): array {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return array();
		}
		$appt   = $wpdb->prefix . 'zsch_appointments';
		$part   = self::table();
		$expand = is_callable( array( 'ZSCH_Appointments', 'window_where' ) )
			&& is_callable( array( 'ZSCH_Appointments', 'expand_window' ) );

		if ( $expand ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $part and $appt are $wpdb->prefix plus fixed names; window_where() returns fixed SQL with %s placeholders; every value is a placeholder.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT a.* FROM {$part} p
					 INNER JOIN {$appt} a ON a.id = p.appointment_id
					 WHERE p.user_id = %d AND p.removed_at IS NULL
					   AND a.deleted_at IS NULL
					   AND " . ZSCH_Appointments::window_where( 'a.' ) . '
					 ORDER BY a.start_utc ASC LIMIT 1000',
					$user_id,
					$end_utc,
					$start_utc,
					$end_utc,
					$start_utc
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = is_array( $rows ) ? $rows : array();
			$mine = array_map( 'intval', array_column( $rows, 'id' ) );
			return self::busy_from_rows( ZSCH_Appointments::expand_window( $rows, $start_utc, $end_utc ), $mine, $start_utc, $end_utc );
		}

		/* An older appointment model without the window helpers: the stored rows
		 * as they are (a series counts at its first occurrence only). */
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.start_utc, a.end_utc
				 FROM {$part} p
				 INNER JOIN {$appt} a ON a.id = p.appointment_id
				 WHERE p.user_id = %d AND p.removed_at IS NULL
				   AND a.deleted_at IS NULL
				   AND a.start_utc < %s AND a.end_utc > %s
				 ORDER BY a.start_utc ASC LIMIT 1000",
				$user_id,
				$end_utc,
				$start_utc
			),
			ARRAY_A
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = is_array( $rows ) ? $rows : array();
		return self::busy_from_rows( $rows, array_map( 'intval', array_column( $rows, 'id' ) ), $start_utc, $end_utc );
	}

	/**
	 * The busy intervals among a set of occurrences: those that came from a row
	 * this user is on ($mine), are not cancelled, and overlap the window. PURE.
	 *
	 * The id test matters for overrides: expansion fetches every override of a
	 * series so a moved occurrence is suppressed at its old slot, but a person
	 * taken off one occurrence is not on that override's row and is free then.
	 *
	 * @param array  $occurrences rows (expanded or plain) with id/start_utc/end_utc.
	 * @param int[]  $mine        appointment ids this user is an active participant of.
	 * @param string $start_utc
	 * @param string $end_utc
	 * @return array<int,array{start_utc:string,end_utc:string}>
	 */
	public static function busy_from_rows( array $occurrences, array $mine, string $start_utc, string $end_utc ): array {
		$mine = array_fill_keys( array_map( 'intval', $mine ), true );
		$out  = array();
		$seen = array();
		foreach ( $occurrences as $r ) {
			if ( ! is_array( $r ) || empty( $mine[ (int) ( $r['id'] ?? 0 ) ] ) ) {
				continue;
			}
			if ( 'cancelled' === (string) ( $r['status'] ?? '' ) ) {
				continue;
			}
			$s = (string) ( $r['start_utc'] ?? '' );
			$e = (string) ( $r['end_utc'] ?? '' );
			if ( '' === $s || '' === $e || strcmp( $s, $end_utc ) >= 0 || strcmp( $e, $start_utc ) <= 0 ) {
				continue;
			}
			$key = $s . '|' . $e;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'start_utc' => $s,
				'end_utc'   => $e,
			);
		}
		usort( $out, static function ( $a, $b ) {
			return strcmp( $a['start_utc'], $b['start_utc'] );
		} );
		return $out;
	}

	/* ===================================================================
	 * INTERNAL
	 * =================================================================== */

	/**
	 * The edit gate. Uses ZSCH_Appointments::can_modify() through is_callable so
	 * this holds even if the scheduler model is older — fail-closed. This is the
	 * same gate attach() double-checks (a shared calendar disclosure).
	 */
	private static function can_modify( int $actor, array $appt ): bool {
		if ( ! is_callable( array( 'ZSCH_Appointments', 'can_modify' ) ) ) {
			return false;
		}
		return (bool) ZSCH_Appointments::can_modify( $actor, $appt );
	}

	/**
	 * The two people a test visit is for, or null for any other appointment.
	 * Without ZSCH_PV_Test a marked row is for nobody.
	 *
	 * @return int[]|null
	 */
	private static function test_two( array $appt ): ?array {
		if ( ! class_exists( 'ZSCH_PV_Test' ) ) {
			return empty( $appt['pv_test'] ) ? null : array();
		}
		$pv = ZSCH_PV_Test::of( $appt );
		return $pv > 0 ? ZSCH_PV_Test::two( $pv ) : null;
	}

	/** The raw appointment row, or null (guarded). */
	private static function appointment_raw( int $appt_id ) {
		if ( ! class_exists( 'ZSCH_Appointments' ) || ! is_callable( array( 'ZSCH_Appointments', 'get_raw' ) ) ) {
			return null;
		}
		$raw = ZSCH_Appointments::get_raw( $appt_id );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		// A deleted event is not modifiable.
		if ( ! empty( $raw['deleted_at'] ) ) {
			return null;
		}
		return $raw;
	}

	private static function initials( string $name, int $uid = 0 ): string {
		if ( class_exists( 'ZDZ_Salesperson_Code' ) ) {
			return ZDZ_Salesperson_Code::shown( $uid, $name );
		}
		$parts = preg_split( '/\s+/', trim( $name ) );
		$ini   = '';
		foreach ( (array) $parts as $p ) {
			if ( '' === $p ) {
				continue;
			}
			$ini .= strtoupper( mb_substr( $p, 0, 1 ) );
			if ( strlen( $ini ) >= 2 ) {
				break;
			}
		}
		return '' !== $ini ? $ini : '?';
	}

	private static function now(): string {
		return function_exists( 'current_time' ) ? (string) current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
	}
}
