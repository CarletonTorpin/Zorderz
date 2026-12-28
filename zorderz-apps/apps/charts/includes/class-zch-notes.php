<?php
/**
 * The door from the Notes app to the hub's note reader (op note_read).
 *
 *   filter  zdz_charts_note_read( null, $user_id, $note ) -> { when, date, for_crew } | { sent: false } | null
 *           $note: text, origin, on_job, install_day (Y-m-d or ''), when_now, written (Y-m-d H:i, site time)
 *
 * The sealed block is notes_only: note_read and health, nothing of the business's records, whatever Charts access the
 * person has or lacks. The Notes app decides whose note is read (its writer's, after the writer's reply has gone) and
 * what may be done with the answer. The text goes to the business's own hub and nowhere else, nothing here keeps it,
 * and the audit line never holds it.
 *
 * Two kinds of "no answer", which the Notes app treats differently, so a hub that is asleep costs a note nothing:
 *   { sent: false }  the hub was not asked, or not reached: none connected here, resting after no answer (5 minutes) or
 *                    after a hub that does not read notes (an hour), busy with another note. Nothing about this note:
 *                    the Notes app waits and asks again, and does not count it.
 *   null             the hub read it and could not answer (its model failed, the note was refused, the answer was not of
 *                    the shape). The Notes app counts a try.
 * Neither changes anything: the note stays as its writer left it.
 *
 * Never an account in Privacy View: its own note is never read (null); somebody else's note, while it is the one signed
 * in, is { sent: false }, so that note waits and keeps its tries. The hub is not asked either way.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_Notes {
	const CALLER          = 'app:znotes';
	const SKIP_AFTER_FAIL = 300;
	const HEALTH_WAIT     = 6;
	const MAX_CHARS       = 1000;
	const KINDS           = array( 'none', 'date', 'install_day', 'next_visit' );
	const ORIGINS         = array( 'home', 'project', 'mine', 'camera', 'route', 'ask' );
	const NOT_SENT        = array( 'sent' => false );
	const BUSY            = array( 'notes_busy', 'rate_limited' );
	/** The hub's own refusals (it does not know the op, the block, or has reading switched off): never one note's fault. */
	const HUBS_FAULT      = array( 'bad_request', 'forbidden', 'notes_off' );

	/** Every kind of space trimmed, as the hub trims. */
	public static function trim( string $s ): string {
		$t = preg_replace( '/^[\s\p{Z}\x{85}]+|[\s\p{Z}\x{85}]+$/u', '', $s );
		return null === $t ? trim( $s ) : $t;
	}

	/** The access block for the hub: note_read and health only. */
	public static function block(): array {
		return ZCH_Door::block( self::CALLER, 'notes_only', array( 'note_read' ) );
	}

	private static function day( $s ): string {
		return is_string( $s ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $s ) && checkdate( (int) substr( $s, 5, 2 ), (int) substr( $s, 8, 2 ), (int) substr( $s, 0, 4 ) ) ? $s : '';
	}

	/** The note as it is sent: known keys only. Null when there is nothing to read. */
	public static function clean( $note ): ?array {
		if ( ! is_array( $note ) ) {
			return null;
		}
		$text = is_string( $note['text'] ?? null ) ? self::trim( $note['text'] ) : '';
		if ( '' === $text || mb_strlen( $text ) > self::MAX_CHARS ) {
			return null;
		}
		$on_job  = true === ( $note['on_job'] ?? null );
		$written = is_scalar( $note['written'] ?? null ) ? (string) $note['written'] : '';
		return array(
			'text'        => $text,
			'origin'      => in_array( $note['origin'] ?? '', self::ORIGINS, true ) ? (string) $note['origin'] : 'home',
			'on_job'      => $on_job,
			'install_day' => $on_job ? self::day( $note['install_day'] ?? '' ) : '',
			'when_now'    => in_array( $note['when_now'] ?? '', self::KINDS, true ) ? (string) $note['when_now'] : 'none',
			'written'     => preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $written ) ? $written : '',
		);
	}

	/** The hub's answer, held to the shape: a note that is not on a job has no job day and no crew. */
	public static function answer( array $d, array $note ): array {
		$when = in_array( $d['when'] ?? '', self::KINDS, true ) ? (string) $d['when'] : 'none';
		$date = 'date' === $when ? self::day( $d['date'] ?? '' ) : '';
		if ( 'date' === $when && '' === $date ) {
			$when = 'none';
		}
		if ( ! $note['on_job'] && in_array( $when, array( 'install_day', 'next_visit' ), true ) ) {
			$when = 'none';
		}
		return array( 'when' => $when, 'date' => $date, 'for_crew' => $note['on_job'] && true === ( $d['for_crew'] ?? null ) );
	}

	/** The filter. */
	public static function read( $prev, $uid = 0, $note = array() ) {
		if ( null !== $prev ) {
			return $prev;
		}
		$uid = (int) $uid;
		if ( ZCH_Access::privacy_view( $uid ) ) {
			return null;
		}
		if ( ZCH_Door::privacy_view() ) {
			return self::NOT_SENT;
		}
		$n = self::clean( $note );
		if ( $uid <= 0 || null === $n ) {
			return null;
		}
		if ( ZCH_Door::resting( 'zch_notes_fail', self::SKIP_AFTER_FAIL ) || ZCH_Door::resting( 'zch_notes_off', ZCH_Door::OFF_FOR ) ) {
			return self::NOT_SENT;
		}
		$client = ZCH_Door::client();
		if ( ! $client ) {
			return self::NOT_SENT;
		}
		if ( null !== ZCH_Door::ready( $client, 'notes', 'notes', self::block(), 'wp_' . $uid, self::HEALTH_WAIT ) ) {
			return self::NOT_SENT;
		}
		$reply = $client->call( 'note_read', array( 'note' => $n, 'access' => self::block() ), 'wp_' . $uid, wp_date( 'Y-m-d' ) );
		$code  = $reply['error']['code'] ?? null;
		ZCH_Store::audit( 'note_read', ! empty( $reply['ok'] ), $code, null, $client->last_ms, null, self::CALLER );
		if ( 'hub_unavailable' === $code ) {
			ZCH_Door::wake( 'zch_notes_ready' );
			ZCH_Door::rest( 'zch_notes_fail' );
			return self::NOT_SENT;
		}
		if ( in_array( $code, self::HUBS_FAULT, true ) ) {
			ZCH_Door::wake( 'zch_notes_ready' );
			ZCH_Door::rest( 'zch_notes_off' );
			return self::NOT_SENT;
		}
		if ( in_array( $code, self::BUSY, true ) ) {
			return self::NOT_SENT;
		}
		if ( empty( $reply['ok'] ) || ! is_array( $reply['data'] ?? null ) ) {
			return null;
		}
		return self::answer( $reply['data'], $n );
	}
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'zdz_charts_note_read', array( 'ZCH_Notes', 'read' ), 10, 3 );
}
