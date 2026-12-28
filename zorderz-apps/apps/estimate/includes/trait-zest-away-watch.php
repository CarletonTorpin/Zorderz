<?php
/**
 * ZEST_Away_Watch - what is unfinished is finished by itself: a save whose request ended half way, a document that lags
 * behind its row, one that was voided with its row and came back, an approval to hand over, what follows a save.
 *
 * It runs every few minutes while the switch is on or anything is unfinished, a moment after something was taken over, and
 * at the start of every run of the desk's line.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Away_Watch {

	/** The job is on the schedule while it has anything to look after. */
	public static function sync_schedule(): void {
		$want = self::minds();
		$next = wp_next_scheduled( self::TEND );
		if ( $want && ! $next && class_exists( 'ZEST_Desk_Catchup' ) ) {
			wp_schedule_event( time() + 60, ZEST_Desk_Catchup::SCHEDULE, self::TEND );
		} elseif ( ! $want && $next ) {
			wp_clear_scheduled_hook( self::TEND );
		}
	}

	/** On a plugin that is switched off nothing runs. */
	public static function unschedule(): void {
		foreach ( array( self::TEND, self::ACCEPTED ) as $hook ) {
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $hook );
			} else {
				wp_clear_scheduled_hook( $hook );
			}
		}
	}

	/** Something is unfinished: looked after in half a minute, not only at the next round. */
	public static function soon(): void {
		if ( ! get_option( self::OPEN ) ) {
			update_option( self::OPEN, '1', true );
		}
		if ( ! wp_next_scheduled( self::TEND, array( 'soon' ) ) ) {
			wp_schedule_single_event( time() + 30, self::TEND, array( 'soon' ) );
		}
	}

	/** The records in one of these states, the longest untouched first. */
	private static function in_state( string $where, int $limit ): array {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$where} ORDER BY changed_at ASC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table and this file's own fixed conditions
		return array_values( array_filter( array_map( array( __CLASS__, 'shape_of' ), is_array( $rows ) ? $rows : array() ) ) );
	}

	/**
	 * The records of the documents that stand for a row, as many as one round looks at: first those whose row was changed since,
	 * then the longest unlooked at. Where there is no billing system they stand for good, and there are more every day.
	 */
	private static function standing(): array {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT a.* FROM {$t} a LEFT JOIN " . ZEST_DB::estimates_table() . " e ON e.id = a.row_id WHERE a.state = 'waits' ORDER BY CASE WHEN e.updated_at >= a.changed_at THEN 0 ELSE 1 END, a.changed_at LIMIT %d", self::STAND_MAX ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own tables
		return array_values( array_filter( array_map( array( __CLASS__, 'shape_of' ), is_array( $rows ) ? $rows : array() ) ) );
	}

	/** These read as their rows do: to the end of the line, when there are more than one round looks at. */
	private static function looked_at( array $ids ): void {
		if ( count( $ids ) < self::STAND_MAX / 2 ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET changed_at = %s WHERE row_id IN ( ' . implode( ', ', array_map( 'intval', $ids ) ) . ' )', self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table, whole numbers
	}

	/** One round, within $seconds. Never two at a time. */
	public static function tend( $seconds = self::TEND_S ): void {
		$until = microtime( true ) + ( is_numeric( $seconds ) ? (float) $seconds : self::TEND_S );
		if ( ! self::goes_on() ) {
			return;
		}
		ZEST_Desk_Catchup::locked( 'zest_away_tend_lock', static function () use ( $until ) {
			self::flush();
			self::round( $until );
		}, 120, 0.0, true );
	}

	private static function round( float $until ): void {
		$late = static function () use ( $until ): bool {
			return microtime( true ) >= $until;
		};
		// a save whose request ended before it was known where the estimate is, and one whose document could not be made
		foreach ( self::in_state( "state = 'saving' AND ( note <> '' OR changed_at < '" . gmdate( 'Y-m-d H:i:s', time() - self::SAVE_S ) . "' )", 20 ) as $r ) {
			if ( $late() ) {
				return;
			}
			$row = ZEST_Access::row( (int) $r['row_id'] );
			if ( 'into' === (string) $r['kind'] && null !== $row ) {
				self::follow( (int) $r['row_id'] );
			} elseif ( null === $row || '' !== (string) $row['billing_doc_id'] || 'void' === (string) $row['status'] ) {
				self::keep( (int) $r['row_id'], array( 'state' => 'done' ) );
			} else {
				self::take( (int) $r['row_id'], (int) $r['made_by'], (bool) (int) $r['maybe'] );
			}
		}
		// what follows a save (its CRM lead, its photos), where the request ended before it came to that
		foreach ( self::in_state( "rest = 1 AND began_at < '" . gmdate( 'Y-m-d H:i:s', time() - self::SAVE_S ) . "'", 20 ) as $r ) {
			if ( $late() ) {
				return;
			}
			$row_id = (int) $r['row_id'];
			ZEST_Dashboard::finish_save( $row_id, (int) $r['made_by'], static function () use ( $row_id ) {
				self::whole( $row_id );
			} );
		}
		// documents that lag behind their rows
		$same = array();
		foreach ( self::standing() as $r ) {
			if ( $late() ) {
				break;
			}
			$row = ZEST_Access::row( (int) $r['row_id'] );
			if ( null !== $row && ! self::is_fresh( $row, $r ) ) {
				self::follow( (int) $r['row_id'] );
			} else {
				$same[] = (int) $r['row_id'];
			}
		}
		self::looked_at( $same );
		if ( $late() ) {
			return;
		}
		// taken off the lists, and put back since
		foreach ( self::in_state( "state = 'void' AND row_id IN ( SELECT id FROM " . ZEST_DB::estimates_table() . " WHERE status <> 'void' )", 20 ) as $r ) {
			if ( $late() ) {
				return;
			}
			if ( 'into' !== (string) $r['kind'] ) {
				self::take( (int) $r['row_id'], (int) $r['made_by'], false );
			} elseif ( self::keep( (int) $r['row_id'], array( 'state' => 'saving', 'doc_id' => '', 'number' => self::free_number() ) ) ) {
				self::follow( (int) $r['row_id'] );
			}
		}
		foreach ( self::in_state( "note = 'rebind'", 20 ) as $r ) {
			if ( $late() ) {
				return;
			}
			self::rebind( $r );
		}
		if ( ! ZEST_Later::any() && ! self::in_state( self::UNDONE, 1 ) && get_option( self::OPEN ) ) {
			delete_option( self::OPEN );
			self::sync_schedule();
		}
	}
}
