<?php
/**
 * ZPREP_Install_Fallback: the day a job is planned for, read from the text of its estimate or invoice.
 *
 * The Jobs app owns the install date, by the appointment it belongs to. Where it has none, a billing document often says
 * the day in words, on a line of its own:
 *
 *     Northtown, scheduled 1/6
 *     Install Tue 1/6/26, 10 am
 *     Appointment 2026-01-06
 *
 * A date counts only after a word that says what it is for (scheduled, install, appointment), so a measurement, a phone
 * number or the document's own date is never taken for it. 1/6 is read in the business's own order of day and month
 * (Business Profile). What is found is a guess, and is marked as one (`source` => 'estimate').
 *
 * Pure apart from that setting and the site's time zone.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class ZPREP_Install_Fallback {

	/** Flatten CRM notes (string, or array of note objects) to plain text. */
	public static function flatten_notes( $notes ): string {
		if ( is_string( $notes ) ) return $notes;
		if ( is_array( $notes ) ) {
			$parts = [];
			foreach ( $notes as $n ) {
				if ( is_string( $n ) )      $parts[] = $n;
				elseif ( is_array( $n ) )   $parts[] = (string) ( $n['body'] ?? $n['note'] ?? $n['text'] ?? '' );
			}
			return implode( "\n", $parts );
		}
		return '';
	}

	/**
	 * Parse a scheduled install date (+ optional time) out of estimate/invoice text.
	 *
	 * @return array{date:string,hour:?int,minute:int}|null  date is Y-m-d.
	 */
	public static function parse( $text, ?int $ref_ts = null ): ?array {
		$text = self::flatten_notes( $text );
		if ( $text === '' ) return null;

		// "Scheduled" says it most plainly, so the whole document is searched for that first, and
		// only then for "install" and "appointment": a note about a change ("Rev 2: installation
		// moved to the back, 8/13") must not win over the line that gives the day.
		return self::parse_anchored( $text, '/\bsched/i', false, $ref_ts )
			?? self::parse_anchored( $text, '/\b(install(?:ation)?|appt|appointment)/i', true, $ref_ts );
	}

	/**
	 * One anchored scan of the text: the first line matching $anchor that yields a
	 * date wins. $skip_rev also leaves out a note about a revision, whose date is the change's.
	 *
	 * @return array{date:string,hour:?int,minute:int}|null
	 */
	private static function parse_anchored( string $text, string $anchor, bool $skip_rev, ?int $ref_ts = null ): ?array {
		$months    = 'jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec';
		$day_first = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_order' ) && 'j' === ZDZ_Business_Profile::date_order();

		foreach ( preg_split( '/[\r\n]+/', $text ) as $line ) {
			if ( ! preg_match( $anchor, $line, $km, PREG_OFFSET_CAPTURE ) ) continue;
			// The labour, a tax or a receipt: a line that only has the word on it.
			if ( preg_match( '/installation (included|of|receipt)|\btax(?:es)? and installation|receipt\s*[-:]/i', $line ) ) continue;
			if ( $skip_rev && preg_match( '/\brev(?:ision)?\.?\s*\d*\s*[:.\-]|\b(?:revised|restored)\b/i', $line ) ) continue;

			// Only what comes after the word.
			$tail = substr( $line, (int) $km[0][1] );

			$date = null;
			if ( preg_match( '/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/', $tail, $m ) ) {
				$date = self::ymd( (int) $m[1], (int) $m[2], (int) $m[3] );
			} elseif ( preg_match( $day_first ? '#\b(0?[1-9]|[12]\d|3[01])[/.\-](0?[1-9]|1[0-2])(?:[/.\-](\d{2,4}))?\b#' : '#\b(0?[1-9]|1[0-2])[/\-](0?[1-9]|[12]\d|3[01])(?:[/\-](\d{2,4}))?\b#', $tail, $m ) ) {
				$mo = (int) $m[ $day_first ? 2 : 1 ]; $day = (int) $m[ $day_first ? 1 : 2 ];
				if ( isset( $m[3] ) && $m[3] !== '' ) {
					$yr = (int) $m[3];
					if ( $yr < 100 ) $yr += 2000;
				} else {
					$yr = self::year_for( $mo, $day, $ref_ts ); // no year written ("8/4")
				}
				$date = self::ymd( $yr, $mo, $day );
			} elseif ( preg_match( '/\b(' . $months . ')[a-z]*\.?\s+(\d{1,2})(?:st|nd|rd|th)?(?:,?\s*(\d{4}))?/i', $tail, $m ) ) {
				$mo   = (int) date( 'n', (int) strtotime( $m[1] . ' 1 2000' ) );
				$yr   = ( isset( $m[3] ) && $m[3] !== '' ) ? (int) $m[3] : self::year_for( $mo, (int) $m[2], $ref_ts );
				$date = self::ymd( $yr, $mo, (int) $m[2] );
			}
			if ( ! $date ) continue;

			$hour = null; $minute = 0;
			if ( preg_match( '/\b(\d{1,2})(?::(\d{2}))?\s*(a\.?m\.?|p\.?m\.?)/i', $tail, $t ) ) {
				$hour = (int) $t[1] % 12;
				if ( stripos( ltrim( $t[3] ), 'p' ) === 0 ) $hour += 12;
				$minute = ( isset( $t[2] ) && $t[2] !== '' ) ? (int) $t[2] : 0;
			}
			return [ 'date' => $date, 'hour' => $hour, 'minute' => $minute ];
		}
		return null;
	}

	/**
	 * The year for a date written without one ("Scheduled 10/7").
	 *
	 * With $ref_ts (the date of the billing document the line was read from — the later of
	 * its issue and update dates): the document's own year, rolled forward one year if that
	 * lands more than 60 days BEFORE the document (a December invoice saying "Sched 1/12"
	 * means next January). A scheduled date is written for a job that is coming up, so it
	 * never sits months before the paper it is written on.
	 *
	 * Without $ref_ts (text with no document date, such as CRM notes): this year, rolled
	 * forward if that is more than 180 days past.
	 */
	public static function year_for( int $mo, int $day, ?int $ref_ts = null, ?int $now = null ): int {
		if ( $ref_ts !== null && $ref_ts > 0 ) {
			$yr    = (int) gmdate( 'Y', $ref_ts );
			$guess = mktime( 12, 0, 0, $mo, $day, $yr );
			if ( $guess && $guess < $ref_ts - 60 * 86400 ) $yr++;
			return $yr;
		}
		$now   = $now ?? time();
		$yr    = (int) gmdate( 'Y', $now );
		$guess = mktime( 12, 0, 0, $mo, $day, $yr );
		if ( $guess && $guess < $now - 180 * 86400 ) $yr++;
		return $yr;
	}

	private static function ymd( int $y, int $mo, int $d ): ?string {
		if ( $mo < 1 || $mo > 12 || $d < 1 || $d > 31 ) return null;
		$ts = mktime( 0, 0, 0, $mo, $d, $y );
		return $ts ? gmdate( 'Y-m-d', $ts ) : null;
	}

	/**
	 * Wrap a parsed date into the same {state,start_utc,tz,spread,source} envelope
	 * entry the widget draws for a real install date. Stored at the
	 * scheduled LOCAL time (or local midnight when no time is written) → UTC, so the
	 * widget's atLocalMidnight() heuristic shows a time only when there is one.
	 */
	public static function from_text( $text, ?int $ref_ts = null ): ?array {
		$p = self::parse( $text, $ref_ts );
		if ( ! $p ) return null;
		try {
			$tz   = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			$time = ( $p['hour'] === null ) ? '00:00:00' : sprintf( '%02d:%02d:00', $p['hour'], $p['minute'] );
			$dt   = new DateTime( $p['date'] . ' ' . $time, $tz );
			$name = $tz->getName();
			$dt->setTimezone( new DateTimeZone( 'UTC' ) );
			return [
				'state'     => 'scheduled',
				'start_utc' => $dt->format( 'Y-m-d H:i:s' ),
				'tz'        => $name,
				'spread'    => false,
				'source'    => 'estimate',
				'date'      => $p['date'],
				'has_time'  => $p['hour'] !== null,
			];
		} catch ( Exception $e ) {
			return null;
		}
	}
}
