<?php
/**
 * The words every sentence reader of this app shares: the weekdays and the months, which day "Friday" is, how a business
 * writes "5/12", and a spoken sentence with dictation's slips put back. One list for each, so two readers never disagree
 * about what a word means; and how a day, an hour and a length are written back. Nothing is stored here.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Words {

	/** The longest sentence that is read; what comes after it is not, and the page says so. */
	const MAX_CHARS = 600;

	/** The weekdays, Sunday first, as PHP's date( 'w' ) counts them. */
	const WEEKDAYS = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );

	/** Month words, whole words only: "mar" and "march", never the start of "Marlow". */
	const MONTHS = 'january|jan|february|feb|march|mar|april|apr|may|june|jun|july|jul|august|aug|september|sept|sep|october|oct|november|nov|december|dec';

	/** The twelve months' whole names, "january" to "december": for a list of words that speak of a day. */
	public static function month_names() {
		return array_values( array_filter( explode( '|', self::MONTHS ), function ( $w ) { return 'may' === $w || ( strlen( $w ) > 3 && 'sept' !== $w ); } ) );
	}

	/** 1 to 12 for a month word, 0 for anything else. */
	public static function month_no( $w ) {
		return (int) array_search( substr( strtolower( (string) $w ), 0, 3 ), array( 1 => 'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec' ), true );
	}

	/** Days from $base (a noon timestamp) to the coming weekday $want (0 Sunday). "Saturday" said on a Saturday is the next one. */
	public static function weekday_ahead( $want, $base ) {
		$ahead = ( (int) $want - (int) gmdate( 'w', $base ) + 7 ) % 7;
		return 0 === $ahead ? 7 : $ahead;
	}

	/** The next such month and day on or after $base (this year or next) as a noon timestamp, or null when there is no such day. */
	public static function month_day( $mo, $d, $base ) {
		$y = (int) gmdate( 'Y', $base );
		foreach ( array( $y, $y + 1 ) as $yy ) {
			if ( checkdate( (int) $mo, (int) $d, $yy ) ) {
				$ts = strtotime( sprintf( '%04d-%02d-%02d 12:00:00 UTC', $yy, $mo, $d ) );
				if ( $ts >= $base ) {
					return $ts;
				}
			}
		}
		return null;
	}

	/** Does the business write the day before the month, so that "5/12" is the 5th of December? (Business Profile, Locale.) */
	public static function day_first() {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_order' ) && 'j' === ZDZ_Business_Profile::date_order();
	}

	/** Text that is not UTF-8 is read with its broken bytes dropped, never refused. */
	public static function utf8( $text ) {
		$text = (string) $text;
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		return $text;
	}

	/** Letters without their accents, so "Peña" said by a phone and "Pena" in a list are one place. */
	public static function fold( $text ) {
		$text = (string) $text;
		return function_exists( 'remove_accents' ) ? (string) remove_accents( $text )
			: strtr( $text, array( 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
				'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N' ) );
	}

	/**
	 * The sentence with dictation's slips put back, as the ask bar puts them back: Core's own list and the business's
	 * (voice.yml `ask.dictation`: how a phone writes its towns and products). Nothing else changes.
	 */
	public static function said( $text ) {
		$text = (string) $text;
		if ( class_exists( 'ZDZ_Ask_Phrases' ) && method_exists( 'ZDZ_Ask_Phrases', 'repair_text' ) ) {
			$text = (string) ZDZ_Ask_Phrases::repair_text( $text );
		}
		return $text;
	}

	/** "Sat, Dec 19" for a Y-m-d, with day and month in the business's order; the text as it came when it is not a day. */
	public static function day( $ymd ) {
		$ts = preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', (string) $ymd ) ? ZRP_Mkt::local_ts( $ymd . ' 12:00:00' ) : 0;
		return $ts ? ZRP_Mkt::day_words( $ts ) : (string) $ymd;
	}

	/** "9 am", or "09:00" where the business reads a 24-hour clock. */
	public static function hour( $h ) {
		$h = (int) $h;
		$f = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'time_format' ) ? (string) ZDZ_Business_Profile::time_format() : 'g:i a';
		return preg_match( '/a/i', $f ) ? ( $h % 12 ?: 12 ) . ( $h < 12 ? ' am' : ' pm' ) : sprintf( '%02d:00', $h );
	}

	/** A walk's length as it is written: "2", "1.5" (with the business's decimal sign). */
	public static function length( $hours ) {
		$places = abs( (float) $hours - round( (float) $hours ) ) < 0.05 ? 0 : 1;
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'number' ) ? (string) ZDZ_Business_Profile::number( (float) $hours, $places ) : number_format( (float) $hours, $places );
	}

	/** The words for the business's own state or region ("three routes in Northtown, TX"), one word each: Doorhangers' list. */
	public static function state_words() {
		$out = array();
		foreach ( class_exists( 'ZDH_DB' ) && method_exists( 'ZDH_DB', 'state_words' ) ? (array) ZDH_DB::state_words() : array() as $w ) {
			foreach ( preg_split( '/[^a-z0-9]+/', mb_strtolower( self::fold( (string) $w ) ) ) as $x ) {
				if ( strlen( $x ) >= 2 ) {
					$out[ $x ] = $x;
				}
			}
		}
		return array_values( $out );
	}
}
