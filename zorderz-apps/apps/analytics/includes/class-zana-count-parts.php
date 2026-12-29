<?php
/**
 * ZANA_Count_Parts — each month's own count beside the count of a longer period.
 *
 * One total for October and November holds neither month's number, and nobody may split it or add months up. So the
 * counting verb is asked for the parts together with the total (`parts`: a list of { from, to } inside the period), and
 * counts each by its own rules.
 *
 *   for_period()  which parts belong to a period:
 *                   one month, or a part of one                     none
 *                   2 to 24 months                                  each month
 *                   up to 72 months, when months are asked about    each month
 *                   two calendar years or more                      each year
 *                   when quarters are asked about                   each quarter
 *   checked()     the parts that came back, or null: they are shown only when all of them are there and each kind of part
 *                 (the months, the quarters, the years) adds up to the total, item by item. On the paid side an invoice
 *                 without a date belongs to no month (`undated`) and is counted in beside them
 *
 * Pure: no read here. An app that does not know `parts` answers without them, and then only the total is given.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Count_Parts {

	const MONTHS       = 24;    // a period of so many months is given by month without being asked
	const MONTHS_ASKED = 72;    // ... and when months are asked about
	const MOST         = 120;   // what the counting verb takes at once

	/**
	 * The parts of a period, in order: { from, to, unit: month | quarter | year, label }.
	 *
	 * @param array    $period array( from, to, label )
	 * @param string[] $by     what the question asks it by: 'month', 'quarter', 'year'
	 */
	public static function for_period( array $period, array $by = array() ): array {
		$from   = (string) ( $period[0] ?? '' );
		$to     = (string) ( $period[1] ?? '' );
		$ymd    = '/^\d{4}-\d{2}-\d{2}$/';
		$months = preg_match( $ymd, $from ) && preg_match( $ymd, $to ) && $from <= $to ? self::split( $from, $to, 'month' ) : array();
		$n      = count( $months );
		if ( $n < 2 ) {
			return array();
		}
		$years    = self::split( $from, $to, 'year' );
		$quarters = in_array( 'quarter', $by, true ) ? self::split( $from, $to, 'quarter' ) : array();
		$out      = array_merge(
			$n <= ( in_array( 'month', $by, true ) ? self::MONTHS_ASKED : self::MONTHS ) ? $months : array(),
			count( $quarters ) > 1 ? $quarters : array(),
			count( $years ) > 1 ? $years : array()
		);
		return count( $out ) > self::MOST ? ( count( $years ) > 1 && count( $years ) <= self::MOST ? $years : array() ) : $out;
	}

	/** A period cut at the calendar's own edges. The first and the last part may be shorter, and say so. */
	private static function split( string $from, string $to, string $unit ): array {
		$out = array();
		for ( $at = $from; $at <= $to; $at = gmdate( 'Y-m-d', strtotime( $end . ' 00:00:00 UTC' ) + 86400 ) ) {
			$y     = (int) substr( $at, 0, 4 );
			$m     = (int) substr( $at, 5, 2 );
			$first = 'month' === $unit ? $m : ( 'quarter' === $unit ? 3 * intdiv( $m - 1, 3 ) + 1 : 1 );
			$last  = $first + array( 'month' => 0, 'quarter' => 2, 'year' => 11 )[ $unit ];
			$start = sprintf( '%04d-%02d-01', $y, $first );
			$end   = ZANA_Ledger_Periods::month_end( sprintf( '%04d-%02d-01', $y, $last ) );
			$stop  = min( $end, $to );
			$name  = 'month' === $unit ? ZANA_Ledger_Periods::month_name( $start ) : ( 'quarter' === $unit ? 'Q' . ( intdiv( $first - 1, 3 ) + 1 ) . ' ' . $y : (string) $y );
			if ( $at !== $start || ( $stop !== $end && ZANA_Ledger_Periods::today() !== $stop ) ) {
				$name .= ' (' . str_replace( ' – ', ' to ', ZANA_Ledger_Periods::label( array( $at, $stop, '' ), true ) ) . ')';
			} elseif ( $stop !== $end ) {
				$name .= ' so far';
			}
			$out[] = array( 'from' => $at, 'to' => $stop, 'unit' => $unit, 'label' => $name );
		}
		return $out;
	}

	/** The parts as the verb takes them. */
	public static function payload( array $parts ): array {
		return array_map( function ( $p ) { return array( 'from' => $p['from'], 'to' => $p['to'] ); }, array_values( $parts ) );
	}

	/**
	 * The parts of one side of a reply (by invoice date, or by the date paid) in the order asked, or null when they may not
	 * be shown: one is missing, stands for other days, or a kind of them does not add up to the total of the same side.
	 *
	 * @param array $side  the reply, or its block of the other date basis: counts, units_total, parts, undated
	 * @param array $asked for_period()
	 * @return array[]|null the reply's own part for each
	 */
	public static function checked( array $side, array $asked ): ?array {
		$parts = is_array( $side['parts'] ?? null ) ? array_values( $side['parts'] ) : array();
		if ( ! $asked || count( $parts ) !== count( $asked ) || ! is_array( $side['counts'] ?? null ) ) {
			return null;
		}
		$loose = is_array( $side['undated'] ?? null ) ? $side['undated'] : array();
		$sums  = array();
		foreach ( array_values( $asked ) as $i => $a ) {
			$p = $parts[ $i ];
			if ( ! is_array( $p ) || ! is_array( $p['counts'] ?? null ) || $a['from'] !== ( $p['from'] ?? $a['from'] ) || $a['to'] !== ( $p['to'] ?? $a['to'] ) ) {
				return null;
			}
			$sums[ $a['unit'] ]   = $sums[ $a['unit'] ] ?? array( self::numbers( $loose ) );
			$sums[ $a['unit'] ][] = self::numbers( $p );
		}
		$total = self::numbers( $side );
		foreach ( $sums as $of_unit ) {
			$sum = array();
			foreach ( $of_unit as $one ) {
				foreach ( $one as $k => $n ) {
					$sum[ $k ] = ( $sum[ $k ] ?? 0 ) + $n;
				}
			}
			foreach ( $total + $sum as $k => $x ) {
				if ( abs( ( $total[ $k ] ?? 0 ) - ( $sum[ $k ] ?? 0 ) ) > 0.011 ) {
					return null;
				}
			}
		}
		return $parts;
	}

	/** A count's numbers by item, its own total among them when it gives one. */
	private static function numbers( array $c ): array {
		$out = array();
		foreach ( (array) ( $c['counts'] ?? array() ) as $id => $n ) {
			$out[ 'item ' . $id ] = is_scalar( $n ) ? (float) $n : 0.0;
		}
		return $out + ( isset( $c['units_total'] ) && is_scalar( $c['units_total'] ) ? array( 'total' => (float) $c['units_total'] ) : array() );
	}
}
