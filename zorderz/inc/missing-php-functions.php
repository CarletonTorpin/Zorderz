<?php
/**
 * PHP functions a server may lack, although WordPress itself runs there: the text functions of PHP's "mbstring" and
 * "ctype" parts, and set_time_limit(), which some shared hosts switch off.
 *
 * One call to a missing function stops a page dead. Each function below is defined only where PHP lacks it. The text ones
 * answer as PHP's own do for UTF-8 text, and are slower: where a host can switch on mbstring, that is still better.
 * Loaded before anything else of the theme.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** What the functions below do. A class of its own, so the tests can hold it against PHP's own functions. */
final class ZDZ_Text_Functions {

	/**
	 * Letter case, from Unicode: "first-last+difference" in code points ("first:last" is every second one).
	 */
	const LOWER = 'c0-d6+32 d8-de+32 100:12e+1 132:136+1 139:147+1 14a:176+1 178-121 179:17d+1 181+210 182:184+1 186+206 187+1 189-18a+205 18b+1 18e+79 18f+202 190+203 191+1 193+205 194+207'
		. ' 196+211 197+209 198+1 19c+211 19d+213 19f+214 1a0:1a4+1 1a6+218 1a7+1 1a9+218 1ac+1 1ae+218 1af+1 1b1-1b2+217 1b3:1b5+1 1b7+219 1b8+1 1bc+1 1c4+2 1c5+1 1c7+2 1c8+1 1ca+2'
		. ' 1cb:1db+1 1de:1ee+1 1f1+2 1f2:1f4+1 1f6-97 1f7-56 1f8:21e+1 220-130 222:232+1 23a+10795 23b+1 23d-163 23e+10792 241+1 243-195 244+69 245+71 246:24e+1 370:372+1 376+1'
		. ' 37f+116 386+38 388-38a+37 38c+64 38e-38f+63 391-3a1+32 3a3-3ab+32 3cf+8 3d8:3ee+1 3f4-60 3f7+1 3f9-7 3fa+1 3fd-3ff-130 400-40f+80 410-42f+32 460:480+1 48a:4be+1 4c0+15'
		. ' 4c1:4cd+1 4d0:52e+1 531-556+48 10a0-10c5+7264 10c7+7264 10cd+7264 13a0-13ef+38864 13f0-13f5+8 1c90-1cba-3008 1cbd-1cbf-3008 1e00:1e94+1 1e9e-7615 1ea0:1efe+1 1f08-1f0f-8'
		. ' 1f18-1f1d-8 1f28-1f2f-8 1f38-1f3f-8 1f48-1f4d-8 1f59:1f5f-8 1f68-1f6f-8 1f88-1f8f-8 1f98-1f9f-8 1fa8-1faf-8 1fb8-1fb9-8 1fba-1fbb-74 1fbc-9 1fc8-1fcb-86 1fcc-9'
		. ' 1fd8-1fd9-8 1fda-1fdb-100 1fe8-1fe9-8 1fea-1feb-112 1fec-7 1ff8-1ff9-128 1ffa-1ffb-126 1ffc-9 2126-7517 212a-8383 212b-8262 2132+28 2160-216f+16 2183+1 24b6-24cf+26'
		. ' 2c00-2c2f+48 2c60+1 2c62-10743 2c63-3814 2c64-10727 2c67:2c6b+1 2c6d-10780 2c6e-10749 2c6f-10783 2c70-10782 2c72+1 2c75+1 2c7e-2c7f-10815 2c80:2ce2+1 2ceb:2ced+1 2cf2+1'
		. ' a640:a66c+1 a680:a69a+1 a722:a72e+1 a732:a76e+1 a779:a77b+1 a77d-35332 a77e:a786+1 a78b+1 a78d-42280 a790:a792+1 a796:a7a8+1 a7aa-42308 a7ab-42319 a7ac-42315 a7ad-42305'
		. ' a7ae-42308 a7b0-42258 a7b1-42282 a7b2-42261 a7b3+928 a7b4:a7c2+1 a7c4-48 a7c5-42307 a7c6-35384 a7c7:a7c9+1 a7d0+1 a7d6:a7d8+1 a7f5+1 ff21-ff3a+32 10400-10427+40'
		. ' 104b0-104d3+40 10570-1057a+39 1057c-1058a+39 1058c-10592+39 10594-10595+39 10c80-10cb2+64 118a0-118bf+32 16e40-16e5f+32 1e900-1e921+34';
	const UPPER = 'b5+743 e0-f6-32 f8-fe-32 ff+121 101:12f-1 131-232 133:137-1 13a:148-1 14b:177-1 17a:17e-1 17f-300 180+195 183:185-1 188-1 18c-1 192-1 195+97 199-1 19a+163 19e+130'
		. ' 1a1:1a5-1 1a8-1 1ad-1 1b0-1 1b4:1b6-1 1b9-1 1bd-1 1bf+56 1c5-1 1c6-2 1c8-1 1c9-2 1cb-1 1cc-2 1ce:1dc-1 1dd-79 1df:1ef-1 1f2-1 1f3-2 1f5-1 1f9:21f-1 223:233-1 23c-1'
		. ' 23f-240+10815 242-1 247:24f-1 250+10783 251+10780 252+10782 253-210 254-206 256-257-205 259-202 25b-203 25c+42319 260-205 261+42315 263-207 265+42280 266+42308 268-209'
		. ' 269-211 26a+42308 26b+10743 26c+42305 26f-211 271+10749 272-213 275-214 27d+10727 280-218 282+42307 283-218 287+42282 288-218 289-69 28a-28b-217 28c-71 292-219 29d+42261'
		. ' 29e+42258 345+84 371:373-1 377-1 37b-37d+130 3ac-38 3ad-3af-37 3b1-3c1-32 3c2-31 3c3-3cb-32 3cc-64 3cd-3ce-63 3d0-62 3d1-57 3d5-47 3d6-54 3d7-8 3d9:3ef-1 3f0-86 3f1-80'
		. ' 3f2+7 3f3-116 3f5-96 3f8-1 3fb-1 430-44f-32 450-45f-80 461:481-1 48b:4bf-1 4c2:4ce-1 4cf-15 4d1:52f-1 561-586-48 10d0-10fa+3008 10fd-10ff+3008 13f8-13fd-8 1c80-6254'
		. ' 1c81-6253 1c82-6244 1c83-1c84-6242 1c85-6243 1c86-6236 1c87-6181 1c88+35266 1d79+35332 1d7d+3814 1d8e+35384 1e01:1e95-1 1e9b-59 1ea1:1eff-1 1f00-1f07+8 1f10-1f15+8'
		. ' 1f20-1f27+8 1f30-1f37+8 1f40-1f45+8 1f51:1f57+8 1f60-1f67+8 1f70-1f71+74 1f72-1f75+86 1f76-1f77+100 1f78-1f79+128 1f7a-1f7b+112 1f7c-1f7d+126 1fb0-1fb1+8 1fbe-7205'
		. ' 1fd0-1fd1+8 1fe0-1fe1+8 1fe5+7 214e-28 2170-217f-16 2184-1 24d0-24e9-26 2c30-2c5f-48 2c61-1 2c65-10795 2c66-10792 2c68:2c6c-1 2c73-1 2c76-1 2c81:2ce3-1 2cec:2cee-1 2cf3-1'
		. ' 2d00-2d25-7264 2d27-7264 2d2d-7264 a641:a66d-1 a681:a69b-1 a723:a72f-1 a733:a76f-1 a77a:a77c-1 a77f:a787-1 a78c-1 a791:a793-1 a794+48 a797:a7a9-1 a7b5:a7c3-1 a7c8:a7ca-1'
		. ' a7d1-1 a7d7:a7d9-1 a7f6-1 ab53-928 ab70-abbf-38864 ff41-ff5a-32 10428-1044f-40 104d8-104fb-40 10597-105a1-39 105a3-105b1-39 105b3-105b9-39 105bb-105bc-39 10cc0-10cf2-64'
		. ' 118c0-118df-32 16e60-16e7f-32 1e922-1e943-34';

	/** One letter that becomes two or more. */
	const LOWER_LONG = array( 'İ' => "i\u{0307}" );
	const UPPER_LONG = array( 'ß' => 'SS', 'ŉ' => 'ʼN', 'ǰ' => "J\u{030C}", 'ΐ' => "Ι\u{0308}\u{0301}", 'ΰ' => "Υ\u{0308}\u{0301}", 'և' => 'ԵՒ', 'ﬀ' => 'FF', 'ﬁ' => 'FI', 'ﬂ' => 'FL', 'ﬃ' => 'FFI', 'ﬄ' => 'FFL' );
	const TITLE_LONG = array( 'ß' => 'Ss', 'և' => 'Եւ', 'ﬀ' => 'Ff', 'ﬁ' => 'Fi', 'ﬂ' => 'Fl', 'ﬃ' => 'Ffi', 'ﬄ' => 'Ffl', 'Ǆ' => 'ǅ', 'ǅ' => 'ǅ', 'ǆ' => 'ǅ', 'Ǉ' => 'ǈ', 'ǈ' => 'ǈ', 'ǉ' => 'ǈ', 'Ǌ' => 'ǋ', 'ǋ' => 'ǋ', 'ǌ' => 'ǋ', 'Ǳ' => 'ǲ', 'ǲ' => 'ǲ', 'ǳ' => 'ǲ' );

	/** Windows-1252's 0x80 to 0x9F; its other bytes are the code points of the same number. */
	const CP1252 = array( 0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021, 0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152, 0x8E => 0x017D, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A, 0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178 );

	/** @var array<string,array<string,string>> */
	private static $maps = array();

	/** The letters of one table with what each becomes. @return array<string,string> */
	private static function map( string $which ): array {
		if ( isset( self::$maps[ $which ] ) ) {
			return self::$maps[ $which ];
		}
		$out = 'lower' === $which ? self::LOWER_LONG : self::UPPER_LONG;
		foreach ( explode( ' ', 'lower' === $which ? self::LOWER : self::UPPER ) as $r ) {
			preg_match( '/^([0-9a-f]+)(?:([-:])([0-9a-f]+))?([+-]\d+)$/', $r, $m );
			$last = '' === $m[3] ? hexdec( $m[1] ) : hexdec( $m[3] );
			for ( $c = hexdec( $m[1] ); $c <= $last; $c += ':' === $m[2] ? 2 : 1 ) {
				$out[ self::chr( $c ) ] = self::chr( $c + (int) $m[4] );
			}
		}
		self::$maps[ $which ] = $out;
		return $out;
	}

	/** a to z and A to Z alone, whatever the server's language is set to. */
	private static function ascii( string $s, bool $lower ): string {
		return $lower ? strtr( $s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' ) : strtr( $s, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' );
	}

	private static function plain( string $s ): bool {
		return ! preg_match( '/[\x80-\xFF]/', $s );
	}

	public static function lower( string $s ): string {
		return self::ascii( self::plain( $s ) ? $s : strtr( self::scrub( $s ), self::map( 'lower' ) ), true );
	}

	public static function upper( string $s ): string {
		return self::ascii( self::plain( $s ) ? $s : strtr( self::scrub( $s ), self::map( 'upper' ) ), false );
	}

	/** Every word with a capital first and small letters after; "o'clock" is one word, as it is to PHP. */
	public static function title( string $s ): string {
		return (string) preg_replace_callback(
			"/([\\p{Lu}\\p{Ll}\\p{Lt}\\x{24B6}-\\x{24E9}\\x{2160}-\\x{217F}])((?:[\\p{Lu}\\p{Ll}\\p{Lt}\\p{Mn}\\p{Me}\\p{Cf}\\p{Lm}\\p{Sk}\\x{24B6}-\\x{24E9}\\x{2160}-\\x{217F}'.:]|\\x{00B7}|\\x{2018}|\\x{2019}|\\x{2024}|\\x{2027})*)/u",
			static function ( array $m ): string {
				return ( self::TITLE_LONG[ $m[1] ] ?? self::upper( $m[1] ) ) . self::lower( $m[2] );
			},
			self::scrub( $s )
		);
	}

	public static function valid( string $s ): bool {
		return 1 === preg_match( '//u', $s );
	}

	/** The text with a "?" for every piece that is not UTF-8. */
	public static function scrub( string $s ): string {
		if ( self::valid( $s ) ) {
			return $s;
		}
		return (string) preg_replace_callback(
			'/((?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})++)'
			. '|\xE0[\xA0-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]|\xED[\x80-\x9F]|\xF0[\x90-\xBF][\x80-\xBF]?|[\xF1-\xF3][\x80-\xBF]{1,2}|\xF4[\x80-\x8F][\x80-\xBF]?|./s',
			static function ( array $m ): string {
				return $m[1] ?? '?';
			},
			$s
		);
	}

	/** @return string[] */
	private static function letters( string $s ): array {
		return (array) preg_split( '//u', self::scrub( $s ), -1, PREG_SPLIT_NO_EMPTY );
	}

	public static function len( string $s ): int {
		return self::plain( $s ) ? strlen( $s ) : (int) preg_match_all( '/./su', self::scrub( $s ) );
	}

	/** Where the letter with this number begins, in bytes; the text's end when it has no such letter. */
	private static function byte( string $s, int $letter ): int {
		if ( $letter <= 0 ) {
			return 0;
		}
		$at = 0;
		for ( $end = strlen( $s ); $letter > 0 && $at < $end; --$letter ) {
			$b   = ord( $s[ $at ] );
			$at += $b < 0xC0 ? 1 : ( $b < 0xE0 ? 2 : ( $b < 0xF0 ? 3 : 4 ) );
		}
		return min( $at, strlen( $s ) );
	}

	public static function sub( string $s, int $start, ?int $length = null ): string {
		if ( ! self::plain( $s ) ) {
			$s = self::scrub( $s );
		}
		$n     = $start < 0 || ( null !== $length && $length < 0 ) ? self::len( $s ) : 0;
		$start = $start < 0 ? max( 0, $n + $start ) : $start;
		$from  = self::byte( $s, $start );
		if ( null === $length ) {
			return substr( $s, $from );
		}
		$length = $length < 0 ? max( 0, $n + $length - $start ) : $length;
		$rest   = substr( $s, $from );
		return substr( $rest, 0, self::byte( $rest, $length ) );
	}

	/** At most this many bytes from this byte on, no letter cut in two. */
	public static function cut( string $s, int $start, ?int $length = null ): string {
		$all   = strlen( $s );
		$start = $start < 0 ? max( 0, $all + $start ) : $start;
		if ( $start > $all ) {
			return '';
		}
		$length = null === $length ? $all : $length;
		$length = $length < 0 ? max( 0, $all - $start + $length ) : $length;
		$back   = static function ( int $at ) use ( $s, $all ): int {
			while ( $at > 0 && $at < $all && 0x80 === ( ord( $s[ $at ] ) & 0xC0 ) ) {
				--$at;
			}
			return $at;
		};
		$start  = $back( $start );
		return substr( $s, $start, max( 0, $back( min( $all, $start + $length ) ) - $start ) );
	}

	/** @return int|false */
	public static function pos( string $s, string $what, int $offset = 0, bool $last = false ) {
		$n = self::len( $s );
		if ( abs( $offset ) > $n ) {
			throw new ValueError( 'mb_' . ( $last ? 'strrpos' : 'strpos' ) . '(): Argument #3 ($offset) must be contained in argument #1 ($haystack)' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- PHP's own words, no text of a person's
		}
		if ( $last ) {
			$at = $offset < 0 ? strrpos( $s, $what, max( -strlen( $s ), self::byte( $s, $n + $offset ) - strlen( $s ) ) ) : strrpos( $s, $what, self::byte( $s, $offset ) );
		} else {
			$at = strpos( $s, $what, self::byte( $s, $offset < 0 ? $n + $offset : $offset ) );
		}
		return false === $at ? false : self::len( substr( $s, 0, $at ) );
	}

	/** @return string[] */
	public static function split( string $s, int $length = 1 ): array {
		if ( $length < 1 ) {
			throw new ValueError( 'mb_str_split(): Argument #2 ($length) must be greater than 0' );
		}
		$l = self::letters( $s );
		return 1 === $length ? $l : array_map( 'implode', array_chunk( $l, $length ) );
	}

	/** A code point's letter; '' where there is none. */
	public static function chr( int $c ): string {
		if ( $c < 0 || $c > 0x10FFFF || ( $c >= 0xD800 && $c <= 0xDFFF ) ) {
			return '';
		}
		if ( $c < 0x80 ) {
			return chr( $c );
		}
		if ( $c < 0x800 ) {
			return chr( 0xC0 | $c >> 6 ) . chr( 0x80 | $c & 0x3F );
		}
		if ( $c < 0x10000 ) {
			return chr( 0xE0 | $c >> 12 ) . chr( 0x80 | $c >> 6 & 0x3F ) . chr( 0x80 | $c & 0x3F );
		}
		return chr( 0xF0 | $c >> 18 ) . chr( 0x80 | $c >> 12 & 0x3F ) . chr( 0x80 | $c >> 6 & 0x3F ) . chr( 0x80 | $c & 0x3F );
	}

	/** A valid letter's code point. */
	public static function ord( string $l ): int {
		$b = ord( $l[0] );
		if ( $b < 0x80 ) {
			return $b;
		}
		$c = $b & ( $b < 0xE0 ? 0x1F : ( $b < 0xF0 ? 0x0F : 0x07 ) );
		for ( $i = 1, $n = strlen( $l ); $i < $n; $i++ ) {
			$c = $c << 6 | ord( $l[ $i ] ) & 0x3F;
		}
		return $c;
	}

	/**
	 * Text from one encoding to another. UTF-8, ISO-8859-1, and Windows-1252 are known here; any other goes through PHP's
	 * iconv. Where that is missing too, letters past ASCII become "?".
	 */
	public static function convert( string $s, string $to, string $from = 'UTF-8' ): string {
		$known = array( 'UTF-8' => 'utf-8', 'UTF8' => 'utf-8', 'ISO-8859-1' => 'latin', 'ISO8859-1' => 'latin', 'LATIN1' => 'latin', 'WINDOWS-1252' => 'cp1252', 'CP1252' => 'cp1252', 'ASCII' => 'ascii', 'US-ASCII' => 'ascii' );
		$f     = $known[ strtoupper( $from ) ] ?? '';
		$t     = $known[ strtoupper( $to ) ] ?? '';
		if ( '' === $f || '' === $t ) {
			$r = function_exists( 'iconv' ) ? @iconv( $from, $to . '//IGNORE', $s ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an encoding it does not know says so in a notice
			return is_string( $r ) ? $r : (string) preg_replace( '/[\x80-\xFF]+/', '?', $s );
		}
		if ( 'utf-8' === $f ) {
			$s = self::scrub( $s );
		} else {
			$s = (string) preg_replace_callback(
				'/[\x80-\xFF]/',
				static function ( array $m ) use ( $f ): string {
					$b = ord( $m[0] );
					return 'ascii' === $f ? '?' : self::chr( 'cp1252' === $f ? ( self::CP1252[ $b ] ?? $b ) : $b );
				},
				$s
			);
		}
		if ( 'utf-8' === $t ) {
			return $s;
		}
		$far = 'cp1252' === $t ? array_flip( self::CP1252 ) : array();
		return (string) preg_replace_callback(
			'/[^\x00-\x7F]/u',
			static function ( array $m ) use ( $t, $far ): string {
				$c = self::ord( $m[0] );
				if ( isset( $far[ $c ] ) ) {
					return chr( $far[ $c ] );
				}
				return $c <= 0xFF && ( 'latin' === $t || ( 'cp1252' === $t && ! isset( self::CP1252[ $c ] ) ) ) ? chr( $c ) : '?';
			},
			$s
		);
	}

	/** Letters as "&#233;", where the map (first, last, offset, mask; as often as needed) covers them. */
	public static function entities( string $s, array $map, bool $hex = false ): string {
		$out = '';
		foreach ( self::letters( $s ) as $l ) {
			$c = self::ord( $l );
			foreach ( array_chunk( $map, 4 ) as $r ) {
				if ( 4 === count( $r ) && $c >= $r[0] && $c <= $r[1] ) {
					$n = ( $c + $r[2] ) & $r[3];
					$l = $hex ? '&#x' . strtoupper( dechex( $n ) ) . ';' : '&#' . $n . ';';
					break;
				}
			}
			$out .= $l;
		}
		return $out;
	}

	/** ctype_*(): does the text have at least one byte, and only bytes of this kind? A number below 256 is one byte, as in PHP. */
	public static function only( string $kind, $v ): bool {
		if ( is_int( $v ) ) {
			$v = $v >= -128 && $v < 256 ? chr( $v < 0 ? $v + 256 : $v ) : (string) $v;
		}
		return is_string( $v ) && 1 === preg_match( '/^[' . $kind . ']+$/D', $v );
	}
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionNameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- PHP's own names, only where PHP has not got them
if ( ! defined( 'MB_CASE_UPPER' ) ) {
	define( 'MB_CASE_UPPER', 0 );
	define( 'MB_CASE_LOWER', 1 );
	define( 'MB_CASE_TITLE', 2 );
}
if ( ! function_exists( 'mb_strlen' ) ) {
	function mb_strlen( $string, $encoding = null ) { return ZDZ_Text_Functions::len( (string) $string ); }
}
if ( ! function_exists( 'mb_substr' ) ) {
	function mb_substr( $string, $start, $length = null, $encoding = null ) { return ZDZ_Text_Functions::sub( (string) $string, (int) $start, null === $length ? null : (int) $length ); }
}
if ( ! function_exists( 'mb_strtolower' ) ) {
	function mb_strtolower( $string, $encoding = null ) { return ZDZ_Text_Functions::lower( (string) $string ); }
}
if ( ! function_exists( 'mb_strtoupper' ) ) {
	function mb_strtoupper( $string, $encoding = null ) { return ZDZ_Text_Functions::upper( (string) $string ); }
}
if ( ! function_exists( 'mb_convert_case' ) ) {
	function mb_convert_case( $string, $mode, $encoding = null ) {
		return MB_CASE_TITLE === $mode ? ZDZ_Text_Functions::title( (string) $string ) : ( MB_CASE_LOWER === $mode ? ZDZ_Text_Functions::lower( (string) $string ) : ZDZ_Text_Functions::upper( (string) $string ) );
	}
}
if ( ! function_exists( 'mb_strpos' ) ) {
	function mb_strpos( $haystack, $needle, $offset = 0, $encoding = null ) { return ZDZ_Text_Functions::pos( (string) $haystack, (string) $needle, (int) $offset ); }
}
if ( ! function_exists( 'mb_strrpos' ) ) {
	function mb_strrpos( $haystack, $needle, $offset = 0, $encoding = null ) { return ZDZ_Text_Functions::pos( (string) $haystack, (string) $needle, (int) $offset, true ); }
}
if ( ! function_exists( 'mb_stripos' ) ) {
	function mb_stripos( $haystack, $needle, $offset = 0, $encoding = null ) { return ZDZ_Text_Functions::pos( ZDZ_Text_Functions::lower( (string) $haystack ), ZDZ_Text_Functions::lower( (string) $needle ), (int) $offset ); }
}
if ( ! function_exists( 'mb_strcut' ) ) {
	function mb_strcut( $string, $start, $length = null, $encoding = null ) { return ZDZ_Text_Functions::cut( (string) $string, (int) $start, null === $length ? null : (int) $length ); }
}
if ( ! function_exists( 'mb_str_split' ) ) {
	function mb_str_split( $string, $length = 1, $encoding = null ) { return ZDZ_Text_Functions::split( (string) $string, (int) $length ); }
}
if ( ! function_exists( 'mb_check_encoding' ) ) {
	function mb_check_encoding( $value = null, $encoding = null ) { return ZDZ_Text_Functions::valid( (string) $value ); }
}
if ( ! function_exists( 'mb_scrub' ) ) {
	function mb_scrub( $string, $encoding = null ) { return ZDZ_Text_Functions::scrub( (string) $string ); }
}
if ( ! function_exists( 'mb_convert_encoding' ) ) {
	function mb_convert_encoding( $string, $to_encoding, $from_encoding = null ) { return ZDZ_Text_Functions::convert( (string) $string, (string) $to_encoding, is_string( $from_encoding ) ? $from_encoding : 'UTF-8' ); }
}
if ( ! function_exists( 'mb_encode_numericentity' ) ) {
	function mb_encode_numericentity( $string, $map, $encoding = null, $hex = false ) { return ZDZ_Text_Functions::entities( (string) $string, (array) $map, (bool) $hex ); }
}
if ( ! function_exists( 'mb_chr' ) ) {
	function mb_chr( $codepoint, $encoding = null ) { $c = ZDZ_Text_Functions::chr( (int) $codepoint ); return '' === $c ? false : $c; }
}
if ( ! function_exists( 'mb_ord' ) ) {
	function mb_ord( $string, $encoding = null ) { return ZDZ_Text_Functions::ord( ZDZ_Text_Functions::sub( (string) $string, 0, 1 ) ); }
}
if ( ! function_exists( 'set_time_limit' ) ) {
	/** Switched off by the host: the work keeps the time the server gives it. */
	function set_time_limit( $seconds ) { return false; }
}
if ( ! function_exists( 'ctype_digit' ) ) {
	function ctype_digit( $text ) { return ZDZ_Text_Functions::only( '0-9', $text ); }
}
if ( ! function_exists( 'ctype_alpha' ) ) {
	function ctype_alpha( $text ) { return ZDZ_Text_Functions::only( 'A-Za-z', $text ); }
}
if ( ! function_exists( 'ctype_alnum' ) ) {
	function ctype_alnum( $text ) { return ZDZ_Text_Functions::only( 'A-Za-z0-9', $text ); }
}
if ( ! function_exists( 'ctype_upper' ) ) {
	function ctype_upper( $text ) { return ZDZ_Text_Functions::only( 'A-Z', $text ); }
}
if ( ! function_exists( 'ctype_lower' ) ) {
	function ctype_lower( $text ) { return ZDZ_Text_Functions::only( 'a-z', $text ); }
}
if ( ! function_exists( 'ctype_xdigit' ) ) {
	function ctype_xdigit( $text ) { return ZDZ_Text_Functions::only( 'A-Fa-f0-9', $text ); }
}
if ( ! function_exists( 'ctype_space' ) ) {
	function ctype_space( $text ) { return ZDZ_Text_Functions::only( '\x09-\x0D\x20', $text ); }
}
if ( ! function_exists( 'ctype_punct' ) ) {
	function ctype_punct( $text ) { return ZDZ_Text_Functions::only( '\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E', $text ); }
}
// phpcs:enable
