<?php
/**
 * ZDZ_Postcode: a postal code, read the way the business's country writes one.
 *
 * Every app that takes, compares or stores a postal code asks here, so that "K1A 0B1", "SW1A 1AA", "01310-100" and
 * "62704-1234" each read as what they are. The country is the Business Profile's (locale.country); each method takes another
 * one as its last argument.
 *
 *   squeeze( text )   its letters and digits only: "K1A0B1"; in a ZIP country its digits only
 *   key( text )       the form a code is stored and compared in: squeeze(), and in a ZIP country the first five digits
 *   is_key( key )     is this a whole code, as key() writes one?
 *   code( text )      key() of a whole code, '' of anything else
 *   read( text )      the same, but the text must be written as a code is ("62704-1234" is, "6 2 7 0 4" is not)
 *   at_start( text ), at_end( text )   the code a text begins or ends with: array( key, what is left )
 *   show( key )       as people write it: "K1A 0B1"
 *   shape()           a regular expression for one inside other text, without delimiters or groups that count
 *   for_js()          the same rules for a page's script
 *
 * AREAS. A business that names an area by postal codes may outside a ZIP country name it by how its codes begin ("SW1", "75"):
 *   area( text )      the key of a whole code or of such a beginning, '' of anything else
 *   covers( area, key ), in_map( key, map )
 *
 * A country may have no postal codes to speak of: used() is false there, and an area is named by its place (place_key()).
 *
 * "ZIP country": the United States and the islands that use its codes.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Postcode {

	/** Where a code is five digits, with or without four more after a hyphen. */
	const ZIP_COUNTRIES = array( 'US', 'PR', 'GU', 'VI', 'AS', 'MP', 'FM', 'MH', 'PW' );

	/** How a code is written elsewhere, letters in capitals. A country that is not named here: OTHER. */
	const SHAPES = array(
		'AR' => '(?:[A-Z]\d{4}[A-Z]{3}|\d{4})',
		'BR' => '\d{5}-?\d{3}',
		'CA' => '[A-Z]\d[A-Z][ -]?\d[A-Z]\d',
		'CL' => '\d{3}-?\d{4}',
		'CZ' => '\d{3} ?\d{2}',
		'GB' => '(?:GIR ?0AA|[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2})',
		'GR' => '\d{3} ?\d{2}',
		'IE' => '(?:[A-Z]\d{2}|D6W) ?[A-Z\d]{4}',
		'IL' => '\d{5}(?:\d{2})?',
		'IN' => '\d{3} ?\d{3}',
		'JP' => '\d{3}-?\d{4}',
		'NL' => '\d{4} ?[A-Z]{2}',
		'PL' => '\d{2}-?\d{3}',
		'PT' => '\d{4}(?:-?\d{3})?',
		'SE' => '\d{3} ?\d{2}',
		'SK' => '\d{3} ?\d{2}',
		'TW' => '\d{3}(?:-?\d{2,3})?',
	);

	/** Countries whose codes are only digits, by how many. */
	const DIGITS = array(
		3 => array( 'IS', 'FO', 'LS', 'MG', 'OM', 'PG' ),
		4 => array( 'AF', 'AL', 'AM', 'AT', 'AU', 'BD', 'BE', 'BG', 'CH', 'CV', 'CY', 'DK', 'ET', 'GE', 'GL', 'HU', 'LI', 'LU', 'LV', 'MD', 'MK', 'MZ', 'NE', 'NO', 'NZ', 'PH', 'PY', 'SI', 'TN', 'VE', 'ZA' ),
		5 => array( 'BA', 'CR', 'CU', 'DE', 'DO', 'DZ', 'EE', 'EG', 'ES', 'FI', 'FR', 'GT', 'HR', 'ID', 'IQ', 'IT', 'JO', 'KE', 'KH', 'KR', 'KW', 'LA', 'LK', 'LT', 'MA', 'ME', 'MM', 'MN', 'MX', 'MY', 'NP', 'PE', 'PK', 'RS', 'SA', 'SN', 'TH', 'TR', 'UA', 'UY', 'ZM' ),
		6 => array( 'BY', 'CN', 'CO', 'EC', 'KG', 'KZ', 'NG', 'RO', 'RU', 'SG', 'TJ', 'TM', 'TT', 'UZ', 'VN' ),
	);

	/** Letters, digits and the hyphens or spaces between them, at least two of them digits. */
	const OTHER = '(?=(?:[A-Z -]*\d){2})[A-Z\d](?:[ -]?[A-Z\d]){2,9}';

	/** Countries where an address has no postal code, or where hardly anybody uses one (in some it names a post office box). */
	const NONE = array( 'AE', 'AG', 'AO', 'AW', 'BF', 'BI', 'BJ', 'BO', 'BS', 'BW', 'BZ', 'CD', 'CF', 'CG', 'CI', 'CM', 'DJ', 'DM', 'ER', 'FJ', 'GA', 'GD', 'GH',
		'GM', 'GQ', 'GY', 'HK', 'JM', 'KE', 'KI', 'KM', 'KN', 'KP', 'LC', 'ML', 'MO', 'MR', 'MW', 'NG', 'PA', 'QA', 'RW', 'SB', 'SC', 'SL', 'SO', 'SR', 'SS',
		'ST', 'SY', 'TD', 'TG', 'TL', 'TO', 'TT', 'TV', 'TZ', 'UG', 'VU', 'WS', 'YE', 'ZW' );

	/** The shortest beginning of a code that may name an area. */
	const SHORTEST_AREA = 2;

	/** The longest a code or a place may be where it is stored. */
	const MAX_KEY = 40;

	/** @var array{country:string, from:array, keys:array} The map as last asked, its keys written as key() writes one. */
	private static $keyed = array( 'country' => '', 'from' => array(), 'keys' => array() );

	/** @var string The country to read codes for in place of the business's, while an Identity Pack is looked at. */
	private static $as_in = '';

	/** The business's country, as a two-letter code. */
	public static function country(): string {
		if ( '' !== self::$as_in ) {
			return self::$as_in;
		}
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'country' ) ? strtoupper( (string) ZDZ_Business_Profile::country() ) : 'US';
	}

	/**
	 * Read codes as another country writes them until this is called with ''. A pack brings a business's country and its
	 * territories together, and the territories are checked before the country is saved.
	 */
	public static function as_in( string $country ): void {
		self::$as_in = 1 === preg_match( '/^[A-Za-z]{2}$/', $country ) ? strtoupper( $country ) : '';
	}

	private static function of( string $country ): string {
		return '' !== $country ? strtoupper( $country ) : self::country();
	}

	/** Is a code a ZIP there: five digits? */
	public static function zip( string $country = '' ): bool {
		return in_array( self::of( $country ), self::ZIP_COUNTRIES, true );
	}

	/** Do addresses there carry a postal code that people know? */
	public static function used( string $country = '' ): bool {
		$cc = self::of( $country );
		return (bool) apply_filters( 'zdz_postcode_used', ! in_array( $cc, self::NONE, true ), $cc );
	}

	/** What the business calls one, in the middle of a sentence: "ZIP code", "postcode". */
	public static function word(): string {
		if ( '' !== self::$as_in && 'US' !== self::$as_in ) {
			$w = (string) ZDZ_Business_Profile::postcode_label_for( self::$as_in );
			return in_array( $w, array( 'Postal code', 'Postcode' ), true ) ? strtolower( $w ) : $w;
		}
		$w = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'postcode_word' ) ? trim( (string) ZDZ_Business_Profile::postcode_word() ) : 'ZIP';
		return 'ZIP' === $w ? __( 'ZIP code', 'zorderz' ) : $w;
	}

	/** A sentence that says "ZIP", with what the business calls one in its place; as it is in a ZIP country. */
	public static function say( string $sentence ): string {
		return self::zip() ? $sentence : (string) preg_replace( '/\bZIP(?: code)?(s?)\b/', str_replace( array( '\\', '$' ), '', self::word() ) . '$1', $sentence );
	}

	/* ------------------------------------------------------------------ one code */

	/** A regular expression for a code inside other text: no delimiters, no counted groups, letters in either case. */
	public static function shape( string $country = '' ): string {
		$cc = self::of( $country );
		if ( self::zip( $cc ) ) {
			return '\d{5}(?:-\d{4})?';
		}
		$s = self::SHAPES[ $cc ] ?? '';
		foreach ( '' === $s ? self::DIGITS : array() as $n => $list ) {
			if ( in_array( $cc, $list, true ) ) {
				$s = '\d{' . $n . '}';
				break;
			}
		}
		return '(?i:' . ( '' !== $s ? $s : self::OTHER ) . ')';
	}

	public static function squeeze( $text, string $country = '' ): string {
		$text = is_scalar( $text ) ? (string) $text : '';
		return self::zip( $country ) ? (string) preg_replace( '/[^0-9]/', '', $text ) : strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $text ) );
	}

	public static function key( $text, string $country = '' ): string {
		$k = self::squeeze( $text, $country );
		return self::zip( $country ) ? substr( $k, 0, 5 ) : $k;
	}

	public static function is_key( $key, string $country = '' ): bool {
		$key = is_scalar( $key ) ? (string) $key : '';
		if ( self::zip( $country ) ) {
			return 1 === preg_match( '/^\d{5}\z/', $key );
		}
		return 1 === preg_match( '/^[A-Z0-9]+\z/', $key ) && 1 === preg_match( '/^' . self::shape( $country ) . '\z/', $key );
	}

	public static function code( $text, string $country = '' ): string {
		$k = self::key( $text, $country );
		return self::is_key( $k, $country ) ? $k : '';
	}

	public static function read( $text, string $country = '' ): string {
		$text = is_scalar( $text ) ? trim( (string) $text ) : '';
		return '' !== $text && 1 === preg_match( '/^' . self::shape( $country ) . '\z/', $text ) ? self::key( $text, $country ) : '';
	}

	/** @return array{0:string,1:string} the key, '' when the text does not begin with a code; and the rest of the text */
	public static function at_start( string $text, string $country = '' ): array {
		$re = self::zip( $country ) ? '/^\s*(\d{5})(?!\d)/' : '/^\s*(' . self::shape( $country ) . ')(?![A-Za-z0-9])/';
		if ( 1 === preg_match( $re, $text, $m ) ) {
			return array( self::key( $m[1], $country ), ltrim( substr( $text, strlen( $m[0] ) ) ) );
		}
		return array( '', $text );
	}

	/** @return array{0:string,1:string} the key, '' when the text does not end with a code; and what stands before it */
	public static function at_end( string $text, string $country = '' ): array {
		$re = self::zip( $country ) ? '/[\s,]*\b(\d{5})(?:-\d{4})?\s*$/' : '/(?:^|[\s,])[\s,]*(' . self::shape( $country ) . ')\s*$/';
		if ( 1 === preg_match( $re, $text, $m ) ) {
			return array( self::key( $m[1], $country ), rtrim( substr( $text, 0, -strlen( $m[0] ) ), " ,\t\r\n" ) );
		}
		return array( '', $text );
	}

	/** A key as people write it, for a screen or a map service: "K1A 0B1", "01310-100". A beginning stays as it is. */
	public static function show( $key, string $country = '' ): string {
		$key = is_scalar( $key ) ? (string) $key : '';
		$cc  = self::of( $country );
		if ( ! self::is_key( $key, $cc ) ) {
			return $key;
		}
		$cut = array( 'GB' => array( -3, ' ' ), 'CA' => array( 3, ' ' ), 'IE' => array( 3, ' ' ), 'NL' => array( 4, ' ' ), 'SE' => array( 3, ' ' ), 'CZ' => array( 3, ' ' ), 'SK' => array( 3, ' ' ), 'GR' => array( 3, ' ' ),
			'BR' => array( 5, '-' ), 'PT' => array( 4, '-' ), 'JP' => array( 3, '-' ), 'PL' => array( 2, '-' ) );
		if ( ! isset( $cut[ $cc ] ) || ( 'PT' === $cc && strlen( $key ) < 7 ) ) {
			return $key;
		}
		return substr( $key, 0, $cut[ $cc ][0] ) . $cut[ $cc ][1] . substr( $key, $cut[ $cc ][0] );
	}

	/**
	 * A code as the apps that keep addresses store it, compare it and ask a map for it: a ZIP's five digits (fewer when fewer
	 * were given), elsewhere the whole code the way people write it, '' when the text is none.
	 */
	public static function kept( $text ): string {
		return self::zip() ? self::key( $text ) : self::show( self::code( $text ) );
	}

	/* ------------------------------------------------------------------ areas */

	public static function area( $text, string $country = '' ): string {
		$text  = is_scalar( $text ) ? trim( (string) $text ) : '';
		$whole = self::read( $text, $country );
		if ( '' !== $whole || self::zip( $country ) ) {
			return $whole;
		}
		$k = self::squeeze( $text, $country );
		return strlen( $k ) >= self::SHORTEST_AREA && strlen( $k ) < 10 && 1 === preg_match( '/^[A-Za-z0-9 -]+\z/', $text ) && self::may_begin( $k, $country ) ? $k : '';
	}

	/** Could a code of the country begin like this? */
	private static function may_begin( string $k, string $country ): bool {
		$cc = self::of( $country );
		if ( 'GB' === $cc ) {
			return 1 === preg_match( '/^[A-Z]{1,2}(?:\d[A-Z\d]?\d?)?\z/', $k );
		}
		if ( 'CA' === $cc ) {
			return 1 === preg_match( '/^[A-Z]\d(?:[A-Z](?:\d[A-Z]?)?)?\z/', $k );
		}
		if ( 'IE' === $cc ) {
			return 1 === preg_match( '/^(?:[A-Z]\d{1,2}|D6W?)\z/', $k );
		}
		if ( isset( self::SHAPES[ $cc ] ) || self::shape( $cc ) !== '(?i:' . self::OTHER . ')' ) {
			return ctype_digit( $k ) && self::longest( $cc ) > strlen( $k );
		}
		return true;
	}

	/** How many letters and digits the country's longest code has. */
	private static function longest( string $cc ): int {
		foreach ( self::DIGITS as $n => $list ) {
			if ( ! isset( self::SHAPES[ $cc ] ) && in_array( $cc, $list, true ) ) {
				return $n;
			}
		}
		return array( 'BR' => 8, 'CL' => 7, 'IL' => 7, 'IN' => 6, 'JP' => 7, 'NL' => 6, 'PT' => 7, 'AR' => 8, 'TW' => 6 )[ $cc ] ?? 5;
	}

	/** Is a code of this area: the same one, or outside a ZIP country one that begins like it? */
	public static function covers( string $area, string $key, string $country = '' ): bool {
		return '' !== $area && '' !== $key && ( $area === $key || ( ! self::zip( $country ) && 0 === strncmp( $key, $area, strlen( $area ) ) ) );
	}

	/** The beginnings a code may be listed under, the longest (itself) first; in a ZIP country itself only. @return string[] */
	public static function under( string $key, string $country = '' ): array {
		$out = '' !== $key ? array( $key ) : array();
		for ( $n = strlen( $key ) - 1; ! self::zip( $country ) && $n >= self::SHORTEST_AREA; $n-- ) {
			$out[] = substr( $key, 0, $n );
		}
		return $out;
	}

	/** What a map (area => value) says about a key, or '': the longest area that covers it answers. */
	public static function in_map( string $key, array $map, string $country = '' ): string {
		$cc = self::of( $country );
		if ( isset( $map[ $key ] ) || self::zip( $cc ) ) {
			return isset( $map[ $key ] ) ? (string) $map[ $key ] : '';
		}
		if ( self::$keyed['country'] !== $cc || self::$keyed['from'] !== $map ) {
			$keys = array();
			foreach ( $map as $code => $value ) {
				$keys[ self::key( (string) $code, $cc ) ] = (string) $value;
			}
			self::$keyed = array( 'country' => $cc, 'from' => $map, 'keys' => $keys );
		}
		foreach ( self::under( $key, $cc ) as $start ) {
			if ( isset( self::$keyed['keys'][ $start ] ) ) {
				return self::$keyed['keys'][ $start ];
			}
		}
		return '';
	}

	/** The name of a place as areas are stored and compared by: small letters, single spaces, no accents. '' for no name. */
	public static function place_key( $name ): string {
		$s = is_scalar( $name ) ? (string) $name : '';
		$s = function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s;
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		$s = trim( (string) preg_replace( '/[^\p{L}\p{N}\'.]+/u', ' ', $s ), " .'" );
		$s = function_exists( 'mb_substr' ) ? mb_substr( $s, 0, self::MAX_KEY, 'UTF-8' ) : substr( $s, 0, self::MAX_KEY );
		return 1 === preg_match( '/\p{L}/u', $s ) ? rtrim( $s ) : '';
	}

	/* ------------------------------------------------------------------ an address line */

	/**
	 * A line "City, REGION POSTCODE" in parts: { city, state, postalCode }, each only when it is there.
	 *
	 *   US   "Springfield, IL 62704"    city, state, postalCode
	 *   GB   "Sampletown SW1A 1AA"      city, postalCode
	 */
	public static function parts( string $line, string $country = '' ): array {
		$line = trim( $line );
		$zip  = self::zip( $country );
		$out  = array();
		if ( '' === $line ) {
			return $out;
		}
		$code = $zip
			? '/\b(\d{5})(?:-\d{4})?\s*$/'
			: '/(?:^|[\s,])([A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}|[A-Z]\d[A-Z][ -]?\d[A-Z]\d|\d{4} ?[A-Z]{2}|\d{3}[ -]\d{2,4}|\d{5}-\d{3}|\d{4,6})\s*$/i';
		if ( preg_match( $code, $line, $m ) ) {
			$out['postalCode'] = $zip ? $m[1] : strtoupper( $m[1] );
			$line              = rtrim( substr( $line, 0, -strlen( $m[0] ) ), ', ' );
		}
		if ( preg_match( $zip ? '/[,\s]\s*([A-Z]{2})\s*$/' : '/,\s*([^,]+)$/u', $line, $m ) ) {
			$out['state'] = trim( $m[1] );
			$line         = rtrim( substr( $line, 0, -strlen( $m[0] ) ), ', ' );
		}
		if ( '' !== $line ) {
			$out['city'] = $line;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ a page's script */

	/**
	 * { digits: only digits count, re: a whole key, max: the most characters a box takes, take: how many of them a key keeps (0:
	 * all), word }. A script keeps what is typed as key() does and asks `re` whether it is whole.
	 */
	public static function for_js( string $country = '' ): array {
		$zip = self::zip( $country );
		$re  = $zip ? '^\d{5}$' : '^' . (string) preg_replace( '/^\(\?i:(.*)\)$/s', '(?:$1)', self::shape( $country ) ) . '$';
		return array(
			'digits' => $zip || 1 === preg_match( '/^\^\(\?:\\\\d\{\d\}\)\$$/', $re ),
			're'     => $re,
			'max'    => $zip ? 5 : 10,
			'take'   => $zip ? 5 : 0,
			'word'   => self::word(),
		);
	}
}
