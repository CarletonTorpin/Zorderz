<?php
/**
 * ZEST_Exact: a part of a sum of money, in whole numbers, exact at any sum a business writes.
 *
 * A sum is kept in hundredths. Where a unit of money is small, an ordinary order is a number of twelve digits, and that number
 * times a percent and a discount is more than a whole number holds: it came out below zero. Here a sum is never multiplied as a
 * whole: it is taken apart into full parts and a rest, and the rest is worked out digit by digit.
 *
 *   round( 95000000000, 10, 100 )   10 of 100 parts of it, half a hundredth goes up (away from nothing)
 *   floor( ... )                    the same, what is over falls away
 *   parts( $sum, [ [ 9000, 10000 ], [ 19000, 100000 ] ] )   one part of another, as [ whole, what is over ]: several of them are added up
 *                                   and rounded once (settle())
 *
 * Exact up to 400,000,000,000,000,000 hundredths. Pure.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Exact {

	/** $a x $num / $den, all of them 0 or more, as [ whole, rest ]: the rest is still to be divided by $den. */
	private static function divide( int $a, int $num, int $den ): array {
		if ( $den <= 0 ) {
			return array( 0, 0 );
		}
		$whole = intdiv( $a, $den ) * $num;
		$a     = $a % $den;
		$more  = 0;
		$rest  = 0;
		foreach ( str_split( (string) $num ) as $digit ) {   // as on paper: $a times each digit, the first one first
			$rest  = $rest * 10 + $a * (int) $digit;
			$more  = $more * 10 + intdiv( $rest, $den );
			$rest  = $rest % $den;
		}
		return array( $whole + $more, $rest );
	}

	public static function floor( int $a, int $num, int $den ): int {
		return ( $a < 0 ? -1 : 1 ) * self::divide( abs( $a ), max( 0, $num ), $den )[0];
	}

	/** Rounded once, to whole $unit hundredths (100 where the currency has no cents). */
	public static function round( int $a, int $num, int $den, int $unit = 1 ): int {
		return self::settle( ...array_merge( self::parts( $a, array( array( $num, $den ) ) ), array( $unit ) ) );
	}

	/**
	 * $a, of it $by[0][0] of $by[0][1] parts, of these $by[1][0] of $by[1][1], and so on: [ whole hundredths, what is over, below 1 ],
	 * both below zero for a sum below zero.
	 */
	public static function parts( int $a, array $by ): array {
		$sign = $a < 0 ? -1 : 1;
		$a    = abs( $a );
		$over = 0.0;
		foreach ( $by as list( $num, $den ) ) {
			$num          = max( 0, $num );
			list( $a, $r ) = self::divide( $a, $num, $den );
			$over         = $den > 0 ? $over * $num / $den + $r / $den : 0.0;
			$a           += (int) floor( $over );
			$over        -= floor( $over );
		}
		return array( $sign * $a, $sign * $over );
	}

	/** Whole hundredths and what is over, as one sum to whole $unit, half up (away from nothing). */
	public static function settle( int $whole, float $over, int $unit = 1 ): int {
		$more   = (int) floor( $over );
		$whole += $more;
		$over  -= $more;   // 0 or more now
		if ( $whole < 0 && $over > 0 ) {
			++$whole;
			$over -= 1;
		}
		$sign = $whole < 0 || $over < 0 ? -1 : 1;
		$left = abs( $whole ) % $unit;
		return $sign * $unit * ( intdiv( abs( $whole ), $unit ) + ( 2 * ( $left + abs( $over ) ) >= $unit - 0.000000001 ? 1 : 0 ) );
	}
}
