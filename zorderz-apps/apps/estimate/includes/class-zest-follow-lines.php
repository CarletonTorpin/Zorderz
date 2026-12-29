<?php
/**
 * ZEST_Follow_Lines - the line under each open estimate, for Estimates' own lists and for other apps.
 *
 * ZEST_Follow_Clock says where an estimate stands; this class says it to a person: which of these estimates they may be
 * shown, and whether they may press the three buttons on each.
 *
 *   apply_filters( 'zdz_estimate_followups', array(), int $viewer, int[] $row_ids, bool $with_tap = true )
 *       { v: 1, rows: { row id: row() }, reach: ZEST_Reach::meta() }, or what it was given when it has nothing to say
 *       (switched off, the shared device, nobody). The asker has already decided its viewer may see the estimates.
 *       One that is deleted or decided in the billing system has no line.
 *   apply_filters( 'zdz_estimate_followups_due', null, int $viewer, bool $mine = false )
 *       the row ids due now: every one ($mine false: the asker narrows them to what its viewer may see), or only this
 *       person's to follow up; null when it has nothing to say
 *
 * A line holds no name, no address and no amount: it is the same for everyone who may see the estimate. The buttons
 * (`tap`) are only for the person the request is, only where they may record a follow-up, and never for an account in
 * Privacy View; each request checks all of it again. Nothing here writes, and nothing ever throws into the page it is
 * part of: a read that fails is "no line".
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Follow_Lines {

	public static function init(): void {
		add_filter( 'zdz_estimate_followups', array( __CLASS__, 'filter' ), 10, 4 );
		add_filter( 'zdz_estimate_followups_due', array( __CLASS__, 'due_filter' ), 10, 3 );
		add_filter( 'zest_book_rows', array( __CLASS__, 'book_rows' ), 10, 2 );
		foreach ( array( 'add_option_', 'update_option_' ) as $hook ) {
			add_action( $hook . ZEST_Follow_Clock::OPTION, array( __CLASS__, 'rhythm_changed' ), 10, 0 );
		}
	}

	/** The rhythm was saved: it is read again, and what is due is worked out again. */
	public static function rhythm_changed(): void {
		ZEST_Follow_Clock::reset();
		ZEST_Follow_Clock::forget_due();
	}

	private static function pv(): bool {
		return class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on();
	}

	/** May this viewer be told anything here? Switched on, a person, not the shared device, open to a Privacy View account. */
	private static function answers( int $viewer ): bool {
		return ZEST_Follow_Clock::on() && $viewer > 0 && ! ZEST_Access::is_kiosk( $viewer ) && ( ! self::pv() || ZEST_Privacy_View::open() );
	}

	private static function sees( array $row, int $uid ): bool {
		return ! method_exists( 'ZEST_Privacy_View', 'sees_row' ) || ZEST_Privacy_View::sees_row( $row, $uid );
	}

	/* ================================================================ the lines */

	/**
	 * Where each of these rows stands, for one person: { row id: { stage, due, on_list, line, back_on, number, tap } }.
	 *
	 * @param array[] $rows     this app's rows (ZEST_Follow_Clock::cols(), and items_json when taps are asked for)
	 * @param bool    $with_tap may draw buttons: else no ownership is worked out
	 * @param bool    $nonces   the page is another app's: hand it the nonces for these requests alone
	 */
	public static function for_rows( array $rows, int $uid, bool $with_tap = true, bool $nonces = false ): array {
		$by = array();
		foreach ( $rows as $r ) {
			if ( self::sees( $r, $uid ) ) {
				$by[ (int) $r['id'] ] = $r;
			}
		}
		$clock  = ZEST_Follow_Clock::for_rows( $by );
		$tap    = $with_tap && $clock && $uid > 0 && $uid === (int) get_current_user_id() && ! self::pv() && ! ZEST_Access::is_kiosk( $uid ) && ZEST_Followup_Ajax::has_app( $uid );
		$latest = $tap ? (array) ZEST_Followup::quiet( static function () use ( $clock ) {
			return ZEST_Followup::latest_map( array_keys( $clock ) );
		}, array() ) : array();
		$out    = array();
		foreach ( $clock as $id => $s ) {
			$l       = $latest[ $id ] ?? null;
			$may     = $tap && ! in_array( $s['stage'], array( 'closed', 'declined', 'draft' ), true )
				&& ZEST_Followup_Ajax::may_answer( $uid, $by[ $id ], ZEST_Followup::is_waiting( $l ) ? $l : null );
			$out[ $id ] = array(
				'stage'   => $s['stage'],
				'due'     => $s['due'],
				'on_list' => $s['on_list'],
				'line'    => $s['line'],
				'back_on' => $s['back_on'],
				'number'  => $s['number'],
				'tap'     => $may ? array( 'id' => $id, 'expect' => ZEST_Followup::token( $l ) )
					+ ( $nonces ? array( 'nonce' => wp_create_nonce( ZEST_Reach_Ajax::TAP_NONCE ), 'reach_nonce' => wp_create_nonce( ZEST_Reach_Ajax::REACH_NONCE ) ) : array() ) : null,
			);
		}
		return $out;
	}

	/** These estimates' rows; $lines: with their lines too (whose an estimate is can be written on its location line). */
	private static function read( array $ids, bool $lines ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', array_filter( $ids, 'is_scalar' ) ), static function ( $i ) {
			return $i > 0;
		} ) ) ), 0, ZEST_Follow_Clock::DUE_ROWS );
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			global $wpdb;
			$in   = implode( ',', $chunk );
			$rows = $wpdb->get_results( 'SELECT ' . ZEST_Follow_Clock::cols() . ( $lines ? ', items_json' : '' ) . ' FROM ' . ZEST_DB::estimates_table() . " WHERE id IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column names (cols()), the table name ($wpdb->prefix plus a fixed name) and int-cast ids
			$out  = array_merge( $out, is_array( $rows ) ? $rows : array() );
		}
		return $out;
	}

	/** Run a read whose failure is only "no line": said once in the log, never for an account in Privacy View. */
	private static function safely( callable $read, $default ) {
		try {
			return $read();
		} catch ( \Throwable $e ) {
			if ( ! self::pv() ) {
				error_log( 'Zorderz Estimates: where the open estimates stand could not be read (' . get_class( $e ) . ').' );
			}
			return $default;
		}
	}

	/** One of this app's lists: { row id: its line } for the newest row of each estimate on it; [] when switched off. */
	public static function for_list( array $rows, int $uid ): array {
		if ( self::pv() || ! self::answers( $uid ) ) {
			return array();   // the look-only list of an account in Privacy View is made elsewhere, from a list of fields
		}
		return (array) self::safely( static function () use ( $rows, $uid ) {
			$lines = self::for_rows( $rows, $uid );
			return array_intersect_key( $lines, array_flip( ZEST_Follow_Clock::newest_only( array_keys( $lines ), $rows ) ) );
		}, array() );
	}

	/**
	 * The overview of every estimate (filter zest_book_rows): each row of this app's own gets `follow`, its line or null.
	 * The billing system's own estimates (`fb_only`) have no row here to follow up.
	 */
	public static function book_rows( $rows, $uid = 0 ) {
		$uid = (int) $uid;
		if ( ! is_array( $rows ) || self::pv() || ! self::answers( $uid ) ) {
			return $rows;
		}
		$own = array_filter( $rows, static function ( $r ) {
			return is_array( $r ) && empty( $r['fb_only'] ) && is_int( $r['id'] ?? null );
		} );
		$at = self::safely( static function () use ( $own, $uid ) {
			return self::for_list( self::read( array_column( $own, 'id' ), true ), $uid );
		}, array() );
		foreach ( $own as $i => $r ) {
			$rows[ $i ]['follow'] = $at[ $r['id'] ] ?? null;
		}
		return $rows;
	}

	/** What a list's `followups` says beside who may do what: `reach`, the three buttons, when they are switched on. */
	public static function list_meta( int $uid ): array {
		return self::pv() || ! self::answers( $uid ) ? array() : array( 'reach' => ZEST_Reach::meta() );
	}

	/** One estimate's line as it stands now, after something was recorded on it; null when there is none. */
	public static function one( int $row_id, int $uid ): ?array {
		return ! self::answers( $uid ) ? null : self::safely( static function () use ( $row_id, $uid ) {
			return self::for_rows( self::read( array( $row_id ), true ), $uid )[ $row_id ] ?? null;
		}, null );
	}

	/* ================================================================ what other apps ask */

	public static function filter( $given, $viewer = 0, $row_ids = array(), $with_tap = true ) {
		$viewer = (int) $viewer;
		if ( ! is_array( $row_ids ) || ! self::answers( $viewer ) ) {
			return $given;
		}
		return self::safely( static function () use ( $given, $viewer, $row_ids, $with_tap ) {
			$rows  = self::read( $row_ids, (bool) $with_tap );
			$lines = self::for_rows( $rows, $viewer, (bool) $with_tap, true );
			foreach ( $lines && class_exists( 'ZEST_Last_Word' ) ? ZEST_Last_Word::look( $rows ) : array() as $id => $at ) {
				if ( '' !== $at['why'] && 'closed' !== ( $lines[ $id ]['stage'] ?? '' ) ) {
					unset( $lines[ $id ] );   // deleted or decided in the billing system: there is nobody to follow up
				}
			}
			return array( 'v' => 1, 'rows' => $lines, 'reach' => ZEST_Reach::meta() ) + ( is_array( $given ) ? $given : array() );
		}, $given );
	}

	public static function due_filter( $given, $viewer = 0, $mine = false ) {
		$viewer = (int) $viewer;
		if ( ! self::answers( $viewer ) ) {
			return $given;
		}
		return self::safely( static function () use ( $viewer, $mine ) {
			$ids = ZEST_Follow_Clock::due_ids();
			return $mine && $ids ? self::only_theirs( $ids, $viewer ) : $ids;
		}, $given );
	}

	/** Of these estimates, the ones that are this person's to follow up. */
	private static function only_theirs( array $ids, int $uid ): array {
		$latest = ZEST_Followup::latest_map( $ids );
		$off    = class_exists( 'ZEST_Access_Requests' ) ? array_map( 'intval', (array) ZEST_Access_Requests::revoked_rows( $uid ) ) : array();
		$theirs = array();
		foreach ( self::read( $ids, true ) as $r ) {
			$id = (int) $r['id'];
			if ( ! in_array( $id, $off, true ) && self::sees( $r, $uid ) && self::is_theirs( $r, $uid, $latest[ $id ] ?? null ) ) {
				$theirs[ $id ] = true;
			}
		}
		return array_values( array_filter( $ids, static function ( $id ) use ( $theirs ) {
			return isset( $theirs[ $id ] );
		} ) );
	}

	/**
	 * Asked of this person and still waiting; or the estimate names them as its salesperson; or they made it and it names
	 * nobody else. An administrator sees every estimate, but only these are theirs to follow up.
	 */
	private static function is_theirs( array $row, int $uid, ?array $latest ): bool {
		if ( ZEST_Followup::is_waiting( $latest ) && (int) $latest['sent_by'] > 0 && (int) $latest['sent_to'] === $uid ) {
			return true;
		}
		$people = (array) ZEST_Salesperson::for_row( $row )['salesperson_uids'];
		return $people ? in_array( $uid, $people, true ) : (int) ( $row['created_by'] ?? 0 ) === $uid;
	}
}
