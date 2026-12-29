<?php
/**
 * ZEST_Outside_Pass - the 15-minute pass of the watch for changes made in the billing system itself: read, compare, and
 * post what is due. The rules, the table and the words are ZEST_Outside_Watch's.
 *
 *   changed    what the billing system says changed since the day before the last good pass: the ordinary list and the
 *              archived one (an estimate is often archived once it is won), lines included, read to their end
 *   round      one page a pass of everything dated in the last SWEEP_DAYS, by a cursor that goes round the same lists: it
 *              gives a document its first copy before anything changes on it, and catches what the list above missed
 *   notes      only with the second switch on: at most MAX_NOTES a pass, each to the lead that is positively the
 *              estimate's, and never to one that has no measurements yet
 *
 * No read starts after BUDGET_S seconds and each waits at most CALL_S. One pass at a time (a named lock). The log gets
 * numbers only, never a name, a document's number or a word of a line.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Outside_Pass {

	const HOOK       = 'zest_outside_watch_pass';
	const SCHEDULE   = 'zest_15min';
	const BUDGET_S   = 15;
	const CALL_S     = 8;
	const LIST_SANE  = 5;     // a changed list is read to its end, up to this many pages; a longer one was not filtered at all
	const SWEEP_DAYS = 120;
	const MAX_NOTES  = 2;

	/** The four lists, in turn: [ kind, archived? ]. */
	const LISTS = array( array( 'estimate', false ), array( 'estimate', true ), array( 'invoice', false ), array( 'invoice', true ) );

	public static function init(): void {
		ZEST_Outside_Watch::boot();
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		if ( ! ZEST_Outside_Watch::is_on() ) {
			if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::HOOK ) ) {
				self::unschedule();
			}
			return;
		}
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) );
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 120, self::SCHEDULE, self::HOOK );
		}
	}

	public static function register_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::SCHEDULE ] ) ) {
			// a plain string: this filter can run before translations are loaded
			$schedules[ self::SCHEDULE ] = array( 'interval' => 900, 'display' => 'Every 15 minutes (Estimates)' );
		}
		return $schedules;
	}

	public static function unschedule(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/** Cron. */
	public static function run(): void {
		$now = ZEST_Outside_Watch::now();
		if ( ! ZEST_Outside_Watch::is_on() || ! ZEST_Billing_Doc::available() || ! ZEST_Outside_Watch::in_hours( $now, ZEST_Outside_Watch::hours(), function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) ) ) {
			return;
		}
		global $wpdb;
		$lock = 'zest_outside_' . md5( (string) $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;   // another pass is running
		}
		try {
			if ( ZEST_Outside_Watch::ensure_table() ) {
				self::pass( $now );
			} else {
				error_log( 'Zorderz Estimates: the watch for changes made in billing could not make its table; nothing was read.' );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** One pass. Returns what it counted. */
	public static function pass( int $now ): array {
		$t0    = microtime( true );
		$left  = static function () use ( $t0 ): bool { return microtime( true ) - $t0 < self::BUDGET_S; };
		$state = ZEST_Outside_Watch::state();
		$n     = array_fill_keys( array( 'reads', 'failed', 'long', 'new', 'same', 'quiet', 'stale', 'changed', 'skip', 'error', 'told', 'untold' ), 0 );
		$take  = static function ( array $items, string $kind ) use ( &$n ): void {
			foreach ( $items as $doc ) {
				++$n[ ZEST_Outside_Watch::consider( $doc, $kind, ZEST_Outside_Watch::now() ) ];
			}
		};

		// 1. What changed since the day before the last good pass. A pass that could not read a list to its end, for any
		//    reason, does not move "the last good pass".
		$since  = ZEST_Billing_Doc::day_before( $state['last_ok'] > 0 ? min( $state['last_ok'], $now ) : $now - 86400 );
		$all_ok = true;
		foreach ( self::LISTS as $list ) {
			for ( $page = 1; $page <= self::LIST_SANE; $page++ ) {
				if ( ! $left() ) {
					$all_ok = false;
					break 2;
				}
				$res = ZEST_Billing_Doc::list_page( $list[0], array( 'updated_min' => $since ), $page, $list[1], self::CALL_S );
				++$n['reads'];
				if ( null === $res ) {
					++$n['failed'];
					$all_ok = false;
					break;
				}
				$take( $res['items'], $list[0] );
				if ( $res['pages'] > self::LIST_SANE ) {
					++$n['long'];   // the billing system did not honour the filter: the first page is taken, the round carries the rest
					$all_ok = false;
					break;
				}
				if ( $page >= $res['pages'] ) {
					break;
				}
			}
		}
		if ( $all_ok ) {
			$state['last_ok'] = $now;
		}

		// 2. The round: one page.
		if ( $left() ) {
			$li  = $state['list'] % count( self::LISTS );
			$res = ZEST_Billing_Doc::list_page( self::LISTS[ $li ][0], array( 'date_min' => gmdate( 'Y-m-d', $now - self::SWEEP_DAYS * 86400 ) ), $state['page'], self::LISTS[ $li ][1], self::CALL_S );
			++$n['reads'];
			if ( null === $res ) {
				++$n['failed'];
			} else {
				$take( $res['items'], self::LISTS[ $li ][0] );
				$done          = $state['page'] >= $res['pages'] || ! $res['items'];
				$state['page'] = $done ? 1 : $state['page'] + 1;
				$state['list'] = $done ? ( $li + 1 ) % count( self::LISTS ) : $li;
			}
		}
		if ( $now - $state['pruned'] > 86400 ) {
			ZEST_Outside_Watch::prune( $now );
			$state['pruned'] = $now;
		}
		// Saved BEFORE any note is posted: finding a lead can be slow, and a pass cut short there must not lose its place.
		ZEST_Outside_Watch::save_state( $state );

		// 3. The notes that are due.
		foreach ( ZEST_Outside_Watch::notes_on() ? ZEST_Outside_Watch::due( $now, self::MAX_NOTES ) : array() as $row ) {
			if ( ! $left() ) {
				break;
			}
			$lead = self::post_one( (int) $row['id'], ZEST_Outside_Watch::now() );
			if ( 0 !== $lead ) {
				++$n[ $lead > 0 ? 'told' : 'untold' ];
			}
		}
		if ( $n['changed'] || $n['failed'] || $n['long'] || $n['error'] || $n['told'] || $n['untold'] ) {
			$say = array();
			foreach ( $n as $k => $v ) {
				$say[] = $k . ' ' . $v;
			}
			error_log( 'Zorderz Estimates: changes made in billing: ' . implode( ', ', $say ) . ', ' . round( microtime( true ) - $t0, 1 ) . ' s' );
		}
		return $n;
	}

	/**
	 * Post one document's waiting change to its estimate's CRM lead. The row is claimed first, so a pass and a person never
	 * both post it. Only to a lead that already holds measurements: on one that has none, this note could be taken for them.
	 *
	 * @return int the lead written (> 0), NO_LEAD, NO_MEAS, REFUSED (not just now), or 0: another has it
	 */
	public static function post_one( int $row_id, int $now ): int {
		$row = ZEST_Outside_Watch::claim( $row_id, $now );
		if ( ! $row ) {
			return 0;
		}
		try {
			$lead = self::post( $row, $now );
		} catch ( \Throwable $e ) {
			$lead = ZEST_Outside_Watch::REFUSED;
		}
		ZEST_Outside_Watch::mark_note( $row, $lead, $now );
		return $lead;
	}

	private static function post( array $row, int $now ): int {
		$kind    = (string) $row['doc_kind'];
		$entries = json_decode( (string) $row['pending'], true );
		$est     = 'invoice' === $kind && '' === (string) $row['est_id'] ? array( 'number' => '' ) : ZEST_Change_Note::estimate_of( $kind, (string) $row['billing_id'], (string) $row['doc_number'] );
		if ( null === $est ) {
			return ZEST_Outside_Watch::REFUSED;   // the billing system did not say: not "no lead"
		}
		if ( '' === $est['number'] || ! is_array( $entries ) || ! $entries ) {
			return ZEST_Outside_Watch::NO_LEAD;
		}
		$lead = ZEST_Change_Note::lead_of( $est );
		if ( $lead <= 0 ) {
			return 0 === $lead ? ZEST_Outside_Watch::NO_LEAD : ZEST_Outside_Watch::REFUSED;
		}
		$client = ZEST_Nutshell::client();
		$the    = $client && method_exists( $client, 'read_lead' ) ? $client->read_lead( $lead ) : null;
		if ( ! is_array( $the ) || ! $the ) {
			return ZEST_Outside_Watch::REFUSED;
		}
		$note = ZEST_Outside_Watch::note_text( $kind, (string) $row['doc_number'], $est['number'], $entries, $now );
		$has  = false;
		foreach ( ZEST_Added_Measurements::lead_note_bodies( $the ) as $body ) {
			$body = (string) $body;
			$has  = $has || ZEST_Added_Measurements::is_app_block( $body );
			if ( self::same_note( $body, $note ) ) {
				return $lead;   // an earlier try reached the CRM though its answer never came: not posted twice
			}
		}
		if ( ! $has ) {
			return ZEST_Outside_Watch::NO_MEAS;
		}
		return ZEST_Nutshell::add_lead_note( $lead, $note ) ? $lead : ZEST_Outside_Watch::REFUSED;
	}

	/** The same note: every line of it is there. */
	private static function same_note( string $body, string $note ): bool {
		foreach ( explode( "\n", $note ) as $l ) {
			if ( '' !== trim( $l ) && false === strpos( $body, trim( $l ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** "Tell the CRM again": this document's outside change, now. */
	public static function post_now( string $kind, string $id ): void {
		$row = ZEST_Outside_Watch::notes_on() ? ZEST_Outside_Watch::row( $kind, $id ) : null;
		if ( $row && in_array( (int) $row['note_state'], array( ZEST_Outside_Watch::WAITING, ZEST_Outside_Watch::NO_LEAD, ZEST_Outside_Watch::NO_MEAS, ZEST_Outside_Watch::REFUSED ), true ) ) {
			self::post_one( (int) $row['id'], ZEST_Outside_Watch::now() );
		}
	}
}
