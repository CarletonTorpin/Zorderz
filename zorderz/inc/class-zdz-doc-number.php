<?php
/**
 * ZDZ_Doc_Number - what the number of an invoice or an estimate can look like. A business numbers its paper its own way:
 * "1042", "INV-7", "2026/0014", "A_12", "Nº 12", "RE 2026.0014". Every place that takes such a number asks here, so that
 * none of them reads one business's habit as everybody's.
 *
 *   self::ok( '2026/0014' )     true: 1 to 40 characters; letters and digits of any language, and between them a space or
 *                               one of . / _ - : # and the signs for "number"; at least one letter or digit. One with
 *                               spaces has a digit and at most three words: "see the paper file" is a sentence, and the first
 *                               is not only zeros
 *   self::bare( ' #0014 ' )     '0014': as somebody types it, without the # in front; '' when it is no number, or has no digit
 *   self::same( '0014', '14' )  true: zeros in front and capitals make no other document
 *   self::PART                  the same as a piece of a pattern, for a job's key ("est:2026/0014"); use it with /u
 *   self::TYPED                 a number inside a sentence that was typed ("open estimate 2026-0042 please"); its second
 *                               group, with /iu
 *   self::WORD                 one without spaces, as it stands on a line of a note ("Estimate #: 2026/0014"); with /u
 *
 * It never holds a quote, an angle bracket, an ampersand, a comma, or a backslash.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The theme and the apps both hold this file, word for word: the apps run beside another theme too.
if ( ! class_exists( 'ZDZ_Doc_Number', false ) ) {

	final class ZDZ_Doc_Number {

		const PART = '[\p{L}\p{N}№°. \/_:#-]{1,40}';

		/** A day, a phone number, or a price, which stand where a number could: never one of those. Put in front of a pattern. */
		const NO_DAY = '(?!\d{1,2}(?:\/\d{1,2}\/|-\d{1,2}-|\.\d{1,2}\.)(?:\d{4}|\d{2})\b|(?:19|20)\d{2}([.\/-])\d{1,2}\g{-1}\d{1,2}\b)';

		/**
		 * In a sentence it needs three digits in one of its parts, as the counts, times, and sizes beside it have not; and a
		 * day, a phone number ("555-0142"), or a price ("1250.50") is none. The number is the second group.
		 */
		const TYPED = self::NO_DAY . '(?!(?:\d{3}[.-])?\d{3}[.-]\d{4}\b|(?!(?:19|20)\d\d\.)\d+\.\d{2}\b)((?:[\p{L}]{1,6}[.\/_-]?)?(?:\d{3,10}(?:[.\/_-](?:\d{1,10}|\p{L}{1,3}\b)){0,3}|\d{1,2}(?:[.\/_-]\d{1,2})?[.\/_-]\d{3,10}))(?![\p{L}\p{N}]|[.\/_-][\p{L}\p{N}])';

		const WORD = '(?=\S*\p{N})[\p{L}\p{N}№](?:[\p{L}\p{N}.\/_#-]*[\p{L}\p{N}])?';

		public static function ok( $number ): bool {
			return ( is_string( $number ) || is_int( $number ) ) && trim( (string) $number ) === (string) $number
				&& 1 === preg_match( '/^(?=.*[\p{L}\p{N}])(?!0+ )(?:(?=[^ ]+$)|(?=.*\p{N})(?=[^ ]+(?: [^ ]+){1,2}$))' . self::PART . '$/uD', (string) $number );
		}

		public static function bare( $number ): string {
			$n = is_scalar( $number ) ? ltrim( trim( (string) $number ), '# ' ) : '';
			return self::ok( $n ) && 1 === preg_match( '/\p{N}/u', $n ) ? $n : '';
		}

		/** What of this text can stand in a number, for a text that has more in it; '' when that is none. */
		public static function clean( $number ): string {
			return self::bare( is_scalar( $number ) ? (string) preg_replace( '/[^\p{L}\p{N}№°. \/_:#-]+/u', '', (string) $number ) : '' );
		}

		/** How two of them are compared: no zeros in front, no capitals. '' for what is no number. */
		public static function key( $number ): string {
			$n = is_scalar( $number ) ? ltrim( trim( (string) $number ), '# ' ) : '';
			if ( ! self::ok( $n ) ) {
				return '';
			}
			return self::plain( function_exists( 'mb_strtolower' ) ? mb_strtolower( $n, 'UTF-8' ) : strtolower( $n ) );
		}

		/** Without the zeros in front ("0001042" is 1042); '' stays ''. */
		public static function plain( string $number ): string {
			$t = ltrim( $number, '0' );
			return '' === $t && '' !== $number ? '0' : $t;
		}

		public static function same( $a, $b ): bool {
			$k = self::key( $a );
			return '' !== $k && $k === self::key( $b );
		}
	}
}
