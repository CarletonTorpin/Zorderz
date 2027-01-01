<?php
/**
 * ZJOB_Usual - what one person's jobs say by themselves, so that nobody has to set it up: the hour they usually begin, how long
 * they usually stay, and where a customer lives who was never asked for an address before the job.
 *
 *   filter zest_job_addresses ( array $found, int[] $estimate_ids )   estimate => the address on its job, for Estimates
 *
 * @package Zorderz\Jobs
 */

defined( 'ABSPATH' ) || exit;

final class ZJOB_Usual {

	const LAST = 6;   // the newest jobs with a time
	const SAME = 2;   // so many of them say the same before it counts

	public static function init(): void {
		add_filter( 'zest_job_addresses', array( __CLASS__, 'addresses' ), 10, 2 );
	}

	/**
	 * The hour and the length most of these jobs share, over what the business has set; what fewer than two share changes nothing. PURE.
	 *
	 * @param array $rows { scheduled_start_utc, scheduled_end_utc, scheduled_tz } of each, newest first
	 * @param array $set  { usual: "09:00", step, usual_min }
	 */
	public static function of( array $rows, array $set ): array {
		$hours = array();
		$stays = array();
		foreach ( array_slice( $rows, 0, self::LAST ) as $r ) {
			try {
				$utc = new DateTimeZone( 'UTC' );
				$at  = new DateTimeImmutable( (string) $r['scheduled_start_utc'], $utc );
				$end = '' !== (string) ( $r['scheduled_end_utc'] ?? '' ) ? new DateTimeImmutable( (string) $r['scheduled_end_utc'], $utc ) : null;
				$own = $at->setTimezone( '' !== (string) ( $r['scheduled_tz'] ?? '' ) ? new DateTimeZone( (string) $r['scheduled_tz'] ) : $utc )->format( 'H:i' );
			} catch ( \Exception $e ) {
				continue;
			}
			$hours[ $own ] = ( $hours[ $own ] ?? 0 ) + 1;
			$min           = $end ? intdiv( $end->getTimestamp() - $at->getTimestamp(), 60 ) : 0;
			if ( $min >= 15 && $min <= 720 ) {
				$stays[ $min ] = ( $stays[ $min ] ?? 0 ) + 1;
			}
		}
		$hour = self::most( $hours );
		$stay = self::most( $stays );
		return array_merge( $set, null !== $hour ? array( 'usual' => (string) $hour ) : array(), null !== $stay ? array( 'usual_min' => (int) $stay ) : array() );
	}

	/** What is there most often, the newest first among equals; null when nothing is there twice. */
	private static function most( array $n ) {
		if ( ! $n || max( $n ) < self::SAME ) {
			return null;
		}
		return array_search( max( $n ), $n, true );
	}

	/** What the sheet of a new job starts with, for whoever works alone. */
	public static function learned( array $set ): array {
		if ( ! class_exists( 'ZJOB_Jobs' ) || ! ZJOB_Jobs::solo() ) {
			return $set;
		}
		global $wpdb;
		return self::of( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT scheduled_start_utc, scheduled_end_utc, scheduled_tz FROM ' . ZJOB_DB::table() . " WHERE scheduled_start_utc IS NOT NULL AND status <> 'cancelled' ORDER BY id DESC LIMIT %d", self::LAST ), ARRAY_A ), $set ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ZJOB_DB::table() is a fixed name
	}

	/** Estimate => the address that stands on its job. Only for whoever works alone: a team's jobs are each their worker's. */
	public static function addresses( $found, $ids ): array {
		$found = is_array( $found ) ? $found : array();
		$ids   = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) ), 0, 300 );
		if ( ! $ids || ! class_exists( 'ZJOB_Jobs' ) || ! ZJOB_Jobs::solo() ) {
			return $found;
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT estimate_id, customer_address FROM ' . ZJOB_DB::table() . " WHERE customer_address <> '' AND estimate_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id ASC', $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a fixed name and one %d for each id
		foreach ( (array) $rows as $r ) {
			$found[ (int) $r['estimate_id'] ] = trim( (string) $r['customer_address'] );
		}
		return $found;
	}
}
