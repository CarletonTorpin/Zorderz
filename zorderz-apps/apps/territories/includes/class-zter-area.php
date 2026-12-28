<?php
/**
 * ZTER_Area — what a territory is made of: postal codes, or places.
 *
 * A territory, a zone and a rule list the areas they are about. An area is
 *
 *   a postal code                as the business's country writes one (ZDZ_Postcode): five digits in the United States, "K1A 0B1"
 *                                in Canada. Outside the United States it may also be how codes begin ("K1A", "SW1", "75"), which
 *                                stands for all of them; of two lists that hold a code, the one that says more of it is meant
 *   the name of a place          where addresses carry no postal code, or because the business chose it (Settings, "A territory is made of";
 *                                territories.yml `settings.areas_by`). It is compared without case and accents, and the
 *                                place of a job is its town
 *
 * Both are kept in the same columns and lists, which are called `zip` for that reason; no other class has to know which it is.
 *
 * @package Zorderz\Territories
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZTER_Area {

	const CHOICES = array( 'postcode', 'place' );

	/** @var string A choice to read by in place of the setting, while an Identity Pack that brings one is looked at. */
	private static $planned = '';

	/** Read areas by this choice until it is called again ('' = the setting). Answers what it was. */
	public static function planned( $by ) {
		$was           = self::$planned;
		self::$planned = in_array( $by, self::CHOICES, true ) ? $by : '';
		return $was;
	}

	/** Are areas named by place? The business's choice, else by whether its country has postal codes that people use. */
	public static function by_place() {
		$s  = get_option( 'zter_settings', array() );
		$by = '' !== self::$planned ? self::$planned : ( is_array( $s ) ? (string) ( $s['areas_by'] ?? '' ) : '' );
		return in_array( $by, self::CHOICES, true ) ? 'place' === $by : ! ZDZ_Postcode::used();
	}

	/** Five digits and nothing else? Then every word and rule of the app is the one for ZIP codes. */
	public static function zip() {
		return ! self::by_place() && ZDZ_Postcode::zip();
	}

	/** One area as it is kept, or ''. */
	public static function clean( $z ) {
		if ( self::by_place() ) {
			return ZDZ_Postcode::place_key( $z );
		}
		$k = ZDZ_Postcode::area( $z );
		return '00000' === $k ? '' : $k;
	}

	/** Where a job is: its postal code, or its town where areas are places. */
	public static function of_job( $zip, $place = '' ) {
		return self::clean( self::by_place() ? $place : $zip );
	}

	/** The code a reference begins with ("10001-Example"), or ''. */
	public static function of_reference( $ref ) {
		return self::by_place() ? '' : self::clean( ZDZ_Postcode::show( ZDZ_Postcode::at_start( (string) $ref )[0] ) );
	}

	/** A typed list in its parts: commas, semicolons and new lines separate, and spaces too where no area has one. */
	public static function split( $raw ) {
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( self::zip() ) {
			return preg_split( '/[\s,;]+/', (string) $raw );
		}
		$out = array();
		foreach ( preg_split( '/[,;\r\n]+/', (string) $raw ) as $part ) {
			$part = trim( $part );
			// "K1A 0B1" is one code, "75001 75002" are two
			$out = '' === $part || self::by_place() || '' !== self::clean( $part ) ? array_merge( $out, array( $part ) ) : array_merge( $out, preg_split( '/\s+/', $part ) );
		}
		return $out;
	}

	/** The areas a job's area is found under, itself first. */
	public static function under( $area ) {
		return self::by_place() ? array( (string) $area ) : ZDZ_Postcode::under( (string) $area );
	}

	/** Does a list of areas hold this one? */
	public static function in_list( $area, array $list ) {
		return '' !== (string) $area && (bool) array_intersect( self::under( $area ), array_map( 'strval', $list ) );
	}

	/** Have two lists anything in common? */
	public static function meet( array $a, array $b ) {
		foreach ( $a as $x ) {
			if ( self::in_list( $x, $b ) ) {
				return true;
			}
		}
		foreach ( $b as $x ) {
			if ( self::in_list( $x, $a ) ) {
				return true;
			}
		}
		return false;
	}

	/** An area as people write it. */
	public static function show( $area ) {
		if ( ! self::by_place() ) {
			return ZDZ_Postcode::show( $area );
		}
		return function_exists( 'mb_convert_case' ) ? mb_convert_case( (string) $area, MB_CASE_TITLE, 'UTF-8' ) : ucwords( (string) $area );
	}

	/** { one, many } of what the business calls an area: "postcode", "postcodes"; "place", "places". */
	public static function names() {
		if ( self::by_place() ) {
			return array( __( 'place', 'zorderz' ), __( 'places', 'zorderz' ) );
		}
		$w = ZDZ_Postcode::word();
		return array( $w, preg_match( '/(?:s|x)$/i', $w ) ? $w : $w . 's' );
	}

	/** A sentence of this app, which says "ZIP", in the business's word for it. */
	public static function words( $s ) {
		if ( self::zip() ) {
			return $s;
		}
		list( $one, $many ) = self::names();
		return strtr( (string) $s, array( 'five-digit ZIP codes or three-digit ZIP prefixes' => $many, 'five-digit ZIP codes' => $many, 'five-digit ZIP code' => $one, 'ZIP codes' => $many, 'ZIP code' => $one, 'ZIPs' => $many, 'ZIP' => $one ) );
	}

	/** What the page's script needs to read and say an area as this class does. */
	public static function for_js() {
		list( $one, $many ) = self::names();
		return array( 'zip' => self::zip(), 'place' => self::by_place(), 'one' => $one, 'many' => $many, 'begins' => ! self::by_place() && ! self::zip() );
	}
}
