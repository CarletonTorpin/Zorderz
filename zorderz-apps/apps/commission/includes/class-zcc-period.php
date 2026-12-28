<?php
/**
 * ZCC_Period: the days a period in words means.
 *
 * Commission is asked for in words from the home bar and the chat ("last month", "May 2026", "Q3", "this year"). A figure for
 * another period than the one that was meant looks as right as the right one, so words that are not understood are refused
 * with a sentence (refusal()); they are never answered for this month instead.
 *
 * What is read here, whatever other apps the site has: a month by name or as YYYY-MM, a quarter, a year, this and last of
 * each, and "to date". A month or a quarter without a year is the newest one that has begun ("December" asked in March is last
 * December). "This ..." ends today; a named period runs to its own last day. Anything else is asked of the reader of
 * periods in Analytics, when that app is there ("the last 90 days", "since 10 June", "from March to May").
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Period {

	const MONTHS = [
		'january' => 1, 'jan' => 1, 'february' => 2, 'feb' => 2, 'march' => 3, 'mar' => 3, 'april' => 4, 'apr' => 4, 'may' => 5, 'june' => 6, 'jun' => 6,
		'july' => 7, 'jul' => 7, 'august' => 8, 'aug' => 8, 'september' => 9, 'sep' => 9, 'sept' => 9, 'october' => 10, 'oct' => 10, 'november' => 11, 'nov' => 11, 'december' => 12, 'dec' => 12,
	];

	const ORDER = [ 'first' => 1, '1st' => 1, 'second' => 2, '2nd' => 2, 'third' => 3, '3rd' => 3, 'fourth' => 4, '4th' => 4 ];

	/**
	 * The days these words mean, or null when they are not understood. No words at all is this month.
	 *
	 * @param string $said  "last month", "may 2026", "2026-05", "Q3", "this_year" ...
	 * @param string $today Y-m-d; '' is the site's own day.
	 * @return array{date_start:string,date_end:string,label:string}|null
	 */
	public static function read( string $said, string $today = '' ): ?array {
		$today = '' !== $today ? $today : (string) current_time( 'Y-m-d' );
		$year  = (int) substr( $today, 0, 4 );
		$month = (int) substr( $today, 5, 2 );
		$plain = trim( strtolower( $said ), " \t\n\r.,;:!?" );
		if ( preg_match( '/^(\d{4})-(\d{1,2})$/D', $plain, $m ) ) {
			return checkdate( (int) $m[2], 1, (int) $m[1] ) ? self::months( (int) $m[1], (int) $m[2], 1 ) : null;
		}
		$words = trim( (string) preg_replace( '/[\s_,.-]+/', ' ', $plain ) );
		$words = (string) preg_replace( '/^(?:(?:in|for|during|over|of) )?(?:the )?(?:(?:month|quarter|year) of )?/', '', $words );
		$words = (string) preg_replace( '/^(?:current|present) /', 'this ', (string) preg_replace( '/^(?:previous|prior|past) (?=(?:month|quarter|year)$)/', 'last ', $words ) );
		$words = (string) preg_replace( '/^(?:this )?(month|quarter|year) (?:to date|so far)$/', 'this $1', $words );

		switch ( $words ) {
			case '':
			case 'this month':
			case 'mtd':
				return self::to_date( $year, $month, $today, self::month_name( $year, $month ) );
			case 'last month':
				return self::months( $year, $month - 1, 1 );
			case 'this quarter':
			case 'qtd':
				$q = (int) ceil( $month / 3 );
				/* translators: 1: the number of a quarter, 2: a year */
				return self::to_date( $year, 3 * $q - 2, $today, sprintf( __( 'Q%1$d %2$d so far', 'zorderz' ), $q, $year ) );
			case 'last quarter':
				return self::quarter( $year, (int) ceil( $month / 3 ) - 1 );
			case 'this year':
			case 'ytd':
				/* translators: %d: a year */
				return self::to_date( $year, 1, $today, sprintf( __( '%d so far', 'zorderz' ), $year ) );
			case 'last year':
				return self::whole_year( $year - 1 );
		}
		if ( preg_match( '/^(?:year )?((?:19|20)\d\d)$/D', $words, $m ) ) {
			return self::whole_year( (int) $m[1] );
		}
		if ( preg_match( '/^([a-z]+)(?: (?:of )?((?:19|20)\d\d))?$/D', $words, $m ) && isset( self::MONTHS[ $m[1] ] ) ) {
			$n = self::MONTHS[ $m[1] ];
			return self::months( isset( $m[2] ) ? (int) $m[2] : ( $n > $month ? $year - 1 : $year ), $n, 1 );
		}
		$q = $y = 0;
		if ( preg_match( '/^(?:q ?([1-4])|(' . implode( '|', array_keys( self::ORDER ) ) . ') quarter|quarter ([1-4]))(?: (?:of )?(?:(this|last) year|((?:19|20)\d\d)))?$/D', $words, $m ) ) {
			$q = (int) ( ( $m[1] ?? '' ) ?: ( ( $m[3] ?? '' ) ?: ( self::ORDER[ $m[2] ?? '' ] ?? 0 ) ) );
			$y = (int) ( $m[5] ?? 0 );
			$y = $y ?: ( 'last' === ( $m[4] ?? '' ) ? $year - 1 : ( 'this' === ( $m[4] ?? '' ) ? $year : 0 ) );
		} elseif ( preg_match( '/^((?:19|20)\d\d) q ?([1-4])$/D', $words, $m ) ) {
			list( , $y, $q ) = array_map( 'intval', $m );
		}
		if ( $q ) {
			return self::quarter( $y ?: ( 3 * $q - 2 > $month ? $year - 1 : $year ), $q );
		}
		if ( class_exists( 'ZANA_Ledger_Periods' ) && method_exists( 'ZANA_Ledger_Periods', 'period_in' ) ) {
			$text = str_replace( '_', ' ', $plain );
			$p    = ZANA_Ledger_Periods::period_in( $text );
			// It finds a period among other words. A word it left over could be the one that matters ("fiscal year 2026", a month in
			// another language), so then nothing was understood.
			$left = is_array( $p ) ? trim( (string) preg_replace( '/\b(?:in|for|during|over|of|the|from|to|and|between)\b|[^\p{L}\p{N}]+/u', ' ', ZANA_Ledger_Periods::without( $text ) ) ) : '?';
			if ( '' === $left && self::is_day( (string) ( $p[0] ?? '' ) ) && self::is_day( (string) ( $p[1] ?? '' ) ) ) {
				return [ 'date_start' => (string) $p[0], 'date_end' => (string) $p[1], 'label' => '' !== (string) ( $p[2] ?? '' ) ? (string) $p[2] : self::span( (string) $p[0], (string) $p[1] ) ];
			}
		}
		return null;
	}

	/** What to say of words that read() did not understand. */
	public static function refusal( string $said ): string {
		/* translators: %s: the words somebody used for a period */
		return sprintf( __( 'I don\'t know which days "%s" means, so nothing was worked out. Say a month ("May 2026"), "last month", a quarter ("Q3"), "this year", a year, or two dates.', 'zorderz' ), mb_substr( trim( $said ), 0, 60 ) );
	}

	/** A calendar day that exists, written YYYY-MM-DD. */
	public static function is_day( string $d ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** Two days as a period is called: "2026-01-01 to 2026-01-31". */
	public static function span( string $from, string $to ): string {
		/* translators: 1: a date, 2: a date */
		return sprintf( __( '%1$s to %2$s', 'zorderz' ), $from, $to );
	}

	/** "May 2026", in the site's language. */
	public static function month_name( int $year, int $month ): string {
		$ts = gmmktime( 12, 0, 0, $month, 1, $year );
		return function_exists( 'wp_date' ) ? (string) wp_date( 'F Y', $ts, new DateTimeZone( 'UTC' ) ) : gmdate( 'F Y', $ts );
	}

	/** The months a period touches, "YYYY-MM" each, the earliest first. */
	public static function months_in( string $from, string $to ): array {
		$out = [];
		for ( $m = substr( $from, 0, 7 ); $m <= substr( $to, 0, 7 ) && count( $out ) < 240; $m = gmdate( 'Y-m', gmmktime( 12, 0, 0, (int) substr( $m, 5, 2 ) + 1, 1, (int) substr( $m, 0, 4 ) ) ) ) {
			$out[] = $m;
		}
		return $out;
	}

	/** The last day of a "YYYY-MM". */
	public static function month_end( string $month ): string {
		return gmdate( 'Y-m-t', gmmktime( 12, 0, 0, (int) substr( $month, 5, 2 ), 1, (int) substr( $month, 0, 4 ) ) );
	}

	/** Whole months from the first of one ( $month may be 0 or below: a month of the year before). */
	private static function months( int $year, int $month, int $n, string $label = '' ): array {
		$first = gmmktime( 12, 0, 0, $month, 1, $year );
		$last  = gmmktime( 12, 0, 0, $month + $n, 0, $year );
		return [ 'date_start' => gmdate( 'Y-m-d', $first ), 'date_end' => gmdate( 'Y-m-d', $last ), 'label' => '' !== $label ? $label : self::month_name( (int) gmdate( 'Y', $first ), (int) gmdate( 'n', $first ) ) ];
	}

	/** A quarter; 0 is the last one of the year before. */
	private static function quarter( int $year, int $q ): array {
		if ( $q < 1 ) {
			$year--;
			$q = 4;
		}
		/* translators: 1: the number of a quarter, 2: a year */
		return self::months( $year, 3 * $q - 2, 3, sprintf( __( 'Q%1$d %2$d', 'zorderz' ), $q, $year ) );
	}

	private static function whole_year( int $year ): array {
		return self::months( $year, 1, 12, (string) $year );
	}

	/** From the first of a month to today. */
	private static function to_date( int $year, int $month, string $today, string $label ): array {
		return [ 'date_start' => sprintf( '%04d-%02d-01', $year, $month ), 'date_end' => $today, 'label' => $label ];
	}
}
