<?php
/**
 * ZSCH_Dotplot_Source: appointments, as dots by day (Dot Plot), for the people whose they are.
 *
 * WHAT COUNTS is what schedule.my_counts counts (ZSCH_My_Counts): an appointment is a person's when they own it, on either
 * calendar, or are on it; one that repeats counts on every day it happens; one that runs over midnight counts on each of its
 * days. A day is the Scheduler's own.
 *
 * WHO SEES WHAT is the calendar's rule: it is read as the viewer (ZSCH_Appointments::query()), so an administrator's plot holds
 * everybody's, and anybody else's holds the team calendar, their own, and those they are on.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Dotplot_Source {

	/** So many days are read at a time: query() gives 1,000 rows at most. */
	const STEP = 14;

	public static function sources( $sources ) {
		$sources   = is_array( $sources ) ? $sources : array();
		$sources[] = array(
			'key'      => 'calendar.appointments',
			'label'    => __( 'Appointment', 'zorderz' ),
			'entities' => array( 'party' ),
			'marks'    => array( 'count' => array( __CLASS__, 'count' ), 'may' => array( __CLASS__, 'may' ) ),
		);
		return $sources;
	}

	/** Only somebody who has the Scheduler. @param array $ctx ZDP_Access::of() */
	public static function may( array $ctx ): bool {
		return function_exists( 'zsch_user_has_access' ) && zsch_user_has_access( (int) $ctx['viewer'] );
	}

	/** @return array|null null when the calendar could not be read */
	public static function count( array $q, array $mark ): ?array {
		global $wpdb;
		try {
			$zone = new DateTimeZone( (string) ZSCH_Settings::default_tz() );
		} catch ( \Exception $e ) {
			$zone = wp_timezone();
		}
		$utc  = new DateTimeZone( 'UTC' );
		$keys = array_flip( array_map( 'intval', $q['keys'] ) );
		$day  = new DateTimeImmutable( $q['from'] . ' 00:00:00', $zone );
		$end  = ( new DateTimeImmutable( $q['to'] . ' 00:00:00', $zone ) )->modify( '+1 day' );
		$sum  = array();
		while ( $day < $end ) {
			$next = min( $end, $day->modify( '+' . self::STEP . ' days' ) );
			$rows = ZSCH_Appointments::query( (int) $q['viewer'], $day->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $next->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), array( 'scope' => 'all' ) );
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				return null;
			}
			foreach ( self::by_day( $rows, $day, $next, $keys ) as $at => $n ) {
				$sum[ $at ] = ( $sum[ $at ] ?? 0 ) + $n;
			}
			$day = $next;
		}
		return array( 'rows' => ZDP_Marks::rows_of( $sum ) );
	}

	/**
	 * [ 'person|day' => n ] of these rows, as ZSCH_Appointments::query() shapes them, for the days from $day up to $next (out).
	 * The same three rules as ZSCH_My_Counts::mine() and tally(). $keys: the people asked about, as keys. PURE.
	 */
	public static function by_day( array $rows, DateTimeImmutable $day, DateTimeImmutable $next, array $keys ): array {
		$sum  = array();
		$seen = array();
		foreach ( $rows as $r ) {
			$a = ZSCH_My_Counts::ts( $r['start_utc'] ?? '' );
			if ( null === $a || isset( $seen[ ( $r['id'] ?? '' ) . '|' . $a ] ) ) {
				continue; // two rows of one occurrence are one
			}
			$seen[ ( $r['id'] ?? '' ) . '|' . $a ] = true;
			$b     = max( $a, (int) ZSCH_My_Counts::ts( $r['end_utc'] ?? '' ) );
			$whose = array_intersect_key( $keys, array_flip( array_merge( array( (int) ( $r['owner_user_id'] ?? 0 ) ), array_map( 'intval', (array) ( $r['participant_ids'] ?? array() ) ) ) ) );
			for ( $d = $day; $whose && $d < $next && $d->getTimestamp() <= $b; $d = $d->modify( '+1 day' ) ) {
				$from = $d->getTimestamp();
				if ( $a < $d->modify( '+1 day' )->getTimestamp() && ( $b > $from || ( $b === $a && $a >= $from ) ) ) {
					foreach ( array_keys( $whose ) as $uid ) {
						$at         = $uid . '|' . $d->format( 'Y-m-d' );
						$sum[ $at ] = ( $sum[ $at ] ?? 0 ) + 1;
					}
				}
			}
		}
		return $sum;
	}
}
add_filter( 'zdz_report_sources', array( 'ZSCH_Dotplot_Source', 'sources' ) );
