<?php
/**
 * ZDZ_Money_Text - the amounts of money that stand in a line of words.
 *
 * One reader for everything that must know a price from a measurement: the notes that go to the shop without prices, the
 * public page that never shows one, the check of what a document's wording asks for. It knows the business's own sign and
 * currency code (Business Profile -> Locale) and "$", on either side of the figure, and the four ways of grouping one:
 *
 *   "$1,250.00"   "£ 450"   "1.250,00 €"   "kr 1 250,00"   "1 250,00 kr"   "R450"   "GBP 1,250"   "CHF 1'250.50"
 *
 * A MEASUREMENT IS NEVER MONEY. "12 x 24 €450" holds one amount, and "24" is not it. A sign or a code written in letters
 * is a word of its own, in its own letter case ("SHELVER 3" and "R 12 x 24" hold no rand). Where a figure stands on both
 * sides of a sign, the one that touches it is meant; else the one on the side the currency is written on, unless that one
 * belongs to a size.
 *
 * Pure but for the profile it reads.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Money_Text {

	/** A blank inside a line: space, tab, the no-break and the thin ones. */
	const BLANK = '[ \t\x{00A0}\x{2009}\x{202F}]';

	/** What a price is given per, straight after it ("$4.50/sq ft"), and the dash that stands for no cents ("450,-"). */
	const TAIL = '(?:[,.:]?[\x{2013}-]{1,2}(?![\p{L}\p{N}]))?(?:[ \t]*\/[ \t]*(?:ft|sq[ \t]?ft|sf|lf|ea|each|unit|roll|m|m2|m\x{00B2}|pcs?|st|stk)(?![\p{L}\p{N}]))?';

	/** Currencies usually written after the figure; the euro is one of them where the decimal mark is a comma. */
	const AFTER = '/^(?:SEK|NOK|DKK|ISK|PLN|CZK|HUF|BGN|UAH|VND|R(?:ON|SD|UB))\z/';

	/** The signs and codes looked for when every currency counts, whatever the business bills in. */
	const ANY_SIGNS = array( '€', '£', '¥', '₹', '₩', '₪', '₱', '₦', '₺', '฿', '₫' );
	const ANY_CODES = array( 'USD', 'CAD', 'AUD', 'NZD', 'GBP', 'EUR' );

	/** A currency as a word after its figure ("2,000 pounds"): read only where a reader is after money, for a pound is a weight too. */
	const WORDS = array( 'GBP' => 'pounds', 'EUR' => 'euros?', 'ZAR' => 'rands?', 'INR' => 'rupees?', 'SEK' => 'kronor|kronas?', 'NOK' => 'kroner', 'DKK' => 'kroner', 'CHF' => 'francs?', 'JPY' => 'yen', 'BRL' => 'reais' );

	/* ================================================================== the business's money */

	/** { sign, code, point, spaced: thousands stand apart with a space, after: written after the figure }. */
	private static function mine(): array {
		$has  = class_exists( 'ZDZ_Business_Profile' );
		$sign = $has ? (string) preg_replace( '/^\s+|\s+$/u', '', ZDZ_Business_Profile::sign() ) : '$';
		$code = $has ? strtoupper( trim( (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) ) : 'USD';
		$form = $has ? ZDZ_Business_Profile::NUMBER_FORMATS[ ZDZ_Business_Profile::number_pattern() ] : array( '.', ',' );
		return array(
			'sign'   => '' !== $sign ? $sign : '$',
			'code'   => 1 === preg_match( '/^[A-Z]{3}\z/', $code ) ? $code : '',
			'point'  => $form[0],
			'spaced' => "\u{00A0}" === $form[1],
			'after'  => 1 === preg_match( self::AFTER, $code ) || ( 'EUR' === $code && ',' === $form[0] ),
		);
	}

	/** Is every amount here written as "$1,234.50"? Then nothing about it needs to be read another way. */
	private static function plain_dollars( array $my ): bool {
		return '$' === $my['sign'] && '.' === $my['point'];
	}

	/** The signs as one pattern (a word in letters is a word of its own). */
	private static function signs( array $my, bool $any ): string {
		$all = array_merge( array( $my['sign'], '$', $my['code'] ), $any ? self::ANY_SIGNS : array(), $any ? self::ANY_CODES : array() );
		$all = array_values( array_unique( array_filter( $all, 'strlen' ) ) );
		usort( $all, static function ( $a, $b ) {
			return strlen( $b ) <=> strlen( $a );   // "R$" before "$"
		} );
		$dash = 'kr' === $my['sign'] ? '[:,]-(?!' . self::BLANK . '*kr)|' : '';   // "450:-" is money by itself
		return $dash . implode( '|', array_map( static function ( $s ) {
			return ( preg_match( '/^\p{L}/u', $s ) ? '(?<!\p{L})' : '' ) . preg_quote( $s, '/' ) . ( preg_match( '/\p{L}\z/u', $s ) ? '(?!\p{L})' : '' );
		}, $all ) );
	}

	/* ================================================================== finding them */

	/**
	 * Every amount in $text, in order: [ { at, length (bytes, its sign and what it is per included), cents, exact: cents
	 * were written } ]. $any: the signs and codes of the other common currencies count too.
	 */
	public static function find( string $text, bool $any = false ): array {
		$my = self::mine();
		if ( 1 !== preg_match( '//u', $text ) || ! preg_match_all( '/' . self::signs( $my, $any ) . '/u', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out  = array();
		$from = 0;   // nothing before here is free any more
		foreach ( $m[0] as $hit ) {
			list( $sign, $at ) = $hit;
			$end = $at + strlen( $sign );
			if ( $at < $from ) {
				continue;
			}
			$word   = 1 === preg_match( '/\p{L}/u', $sign );
			$dollar = '$' === $sign && self::plain_dollars( $my );
			$a      = self::figure_after( $text, $end, $word, $my );
			$b      = self::figure_before( $text, $from, $at, $word, $my );
			if ( 1 === preg_match( '/^[:,]-/', $sign ) ) {
				$a = null;   // it only ever ends a figure
				$b = null !== $b && $b['touches'] ? $b : null;
			}
			if ( $dollar && null !== $b && ( null !== $a || ! $b['touches'] ) ) {
				$b = null;   // dollars stand before their figure
			}
			$use = null !== $a && null !== $b ? ( self::before_wins( $a, $b, $my['after'] ) ? $b : $a ) : ( $a ?? $b );
			if ( null === $use ) {
				continue;
			}
			$start = min( $at, $use['at'] );
			$stop  = max( $end, $use['at'] + strlen( $use['figure'] ) );
			if ( preg_match( '/\G' . self::TAIL . '/u', $text, $t, 0, $stop ) ) {
				$stop += strlen( $t[0] );
			}
			$out[] = array( 'at' => $start, 'length' => $stop - $start ) + self::value( $use['figure'] );
			$from  = $stop;
		}
		return $out;
	}

	/** The figure in the business's own grouping: blanks stand between thousands only where they are the custom, or before cents. */
	private static function figure( array $my ): string {
		$blank = self::BLANK;
		$cents = self::plain_dollars( $my ) ? '' : "[1-9]\\d{0,2}(?:{$blank}\\d{3})+[.,]\\d{2}(?!\\d)|";
		$group = $my['spaced'] ? "[1-9]\\d{0,2}(?:{$blank}\\d{3}(?!\\d))+(?:[.,]\\d{1,2}(?!\\d))?|" : '';
		return "(?:{$cents}{$group}\\d+(?:['\\x{2019}]\\d{3}(?!\\d))*(?:[.,]\\d+)*)";
	}

	/** Is this what stands beside a size: "x 24", a unit of length? */
	private static function size_follows( string $rest ): bool {
		return 1 === preg_match( '/^' . self::BLANK . '*(?:[xX\x{00D7}]' . self::BLANK . '*\d|["\'\x{2032}\x{2033}\x{201D}]|(?:mm|cm|m|in|inch(?:es)?|ft)(?![\p{L}\p{N}\/]))/u', $rest );
	}

	private static function size_precedes( string $head ): bool {
		return 1 === preg_match( '/\d["\'\x{2032}\x{2033}\x{201D}]?' . self::BLANK . '*[xX\x{00D7}]' . self::BLANK . '*\z/u', $head );
	}

	/** @return array{at:int, figure:string, touches:bool, cents:bool}|null */
	private static function figure_after( string $text, int $end, bool $word, array $my ): ?array {
		if ( ! preg_match( '/\G(' . self::BLANK . '*)(' . self::figure( $my ) . ')/u', $text, $m, 0, $end ) ) {
			return null;
		}
		$fig  = $m[2];
		$at   = $end + strlen( $m[1] );
		$rest = substr( $text, $at + strlen( $fig ) );
		if ( self::size_follows( $rest ) ) {
			if ( preg_match( '/^((?:.*\D)?\d{3})' . self::BLANK . '\d{3}\z/u', $fig, $c ) ) {
				$fig = $c[1];   // "R 450 900 x 1200": the last figure is the size's
			} elseif ( $word && ! preg_match( '/\d\D\d{3}[.,]\d{2}\z/', $fig ) ) {
				return null;    // "R 12 x 24", "R 12.5 x 24"; "R 1 250,00 x 2" is money
			}
		}
		return array( 'at' => $at, 'figure' => $fig, 'touches' => '' === $m[1], 'cents' => self::has_cents( $fig ) );
	}

	/** @return array{at:int, figure:string, touches:bool, cents:bool}|null */
	private static function figure_before( string $text, int $from, int $at, bool $word, array $my ): ?array {
		$first = max( $from, $at - 60 );
		$near  = (string) preg_replace( '/^[\x80-\xBF]+/', '', substr( $text, $first, $at - $first ) );
		if ( ! preg_match( '/(?<![\p{L}\p{N}.,#\/])(' . self::figure( $my ) . ')((?:[,.:]-)?' . self::BLANK . '*)\z/u', $near, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$fig  = $m[1][0];
		$gap  = $m[2][0];
		$head = substr( $near, 0, $m[1][1] );
		if ( self::size_precedes( $head ) ) {
			if ( ! preg_match( '/^\d{1,3}' . self::BLANK . '(\d.*)\z/u', $fig, $c ) ) {
				return null;    // "12 x 24 €": the size's own figure
			}
			$fig = $c[1];       // "12 x 24 450 kr": the first figure is the size's
		}
		$cents = self::has_cents( $fig );
		if ( $word && ! $cents && 1 === preg_match( '/\G\p{L}(?!\p{L}|\p{S})/u', $text, $c, 0, $at ) ) {
			return null;        // "24 R white": one letter after a plain figure is no currency
		}
		return array( 'at' => $at - strlen( $gap ) - strlen( $fig ), 'figure' => $fig, 'touches' => '' === $gap, 'cents' => $cents );
	}

	/** Of a figure on each side of a sign, is it the one before it? */
	private static function before_wins( array $a, array $b, bool $after ): bool {
		if ( $a['touches'] !== $b['touches'] ) {
			return $b['touches'];
		}
		return $a['cents'] !== $b['cents'] ? $b['cents'] : $after;
	}

	private static function has_cents( string $figure ): bool {
		return 1 === preg_match( '/[.,]\d{1,2}\z/', $figure );
	}

	/** A figure as written, however it is grouped: a mark before one or two last digits is the decimal one. { cents, exact } */
	private static function value( string $figure ): array {
		$exact = self::has_cents( $figure );
		$parts = $exact ? (array) preg_split( '/[.,](?=\d{1,2}\z)/', $figure ) : array( $figure, '' );
		$whole = substr( (string) preg_replace( '/\D/', '', (string) $parts[0] ), 0, 13 );
		return array( 'cents' => (int) $whole * 100 + (int) str_pad( (string) ( $parts[1] ?? '' ), 2, '0' ), 'exact' => $exact );
	}

	/** The amount a figure stands for, in hundredths ("1.234,50", "1,234.50" and "1 234.50" are all 123450). */
	public static function cents( string $figure ): int {
		return preg_match( '/\d(?:.*\d)?/s', $figure, $m ) ? self::value( $m[0] )['cents'] : 0;
	}

	/* ================================================================== what is made of them */

	/**
	 * $text without its prices ("Shelf 12 x 24 @ £450.00 white" is "Shelf 12 x 24 white"); a text without any comes back as
	 * it is. Lines stay lines: nothing is ever joined across a line end.
	 */
	public static function without( string $text, bool $any = false ): string {
		$found = self::find( $text, $any );
		for ( $i = count( $found ) - 1; $i >= 0; $i-- ) {
			$head = substr( $text, 0, $found[ $i ]['at'] );
			$tail = substr( $text, $found[ $i ]['at'] + $found[ $i ]['length'] );
			$head = (string) preg_replace( '/' . self::BLANK . '*[@=]?' . self::BLANK . '*\z/u', '', $head );
			$tail = (string) preg_replace( '/^' . self::BLANK . '+/u', '', $tail );
			if ( '(' === substr( $head, -1 ) && ')' === substr( $tail, 0, 1 ) ) {
				$head = rtrim( substr( $head, 0, -1 ), " \t" );
				$tail = ltrim( substr( $tail, 1 ), " \t" );
			}
			$text = $head . ( '' === $tail || preg_match( '/^[\r\n,.;:!?)\]]/', $tail ) || preg_match( '/[(\[]\z/', $head ) ? '' : ' ' ) . $tail;
		}
		return $text;
	}

	/**
	 * $text with every amount written as "$1,234.50" and, for a business that writes a decimal comma, its bare figures too
	 * ("2.500 deposit" is "2,500 deposit", "12,5%" is "12.5%"): for a reader that knows that one form. For reading only.
	 */
	public static function as_dollars( string $text ): string {
		$my = self::mine();
		if ( self::plain_dollars( $my ) ) {
			return $text;
		}
		$out  = '';
		$from = 0;
		if ( isset( self::WORDS[ $my['code'] ] ) ) {   // "2,000 pounds" is "2,000 GBP"
			$text = (string) ( preg_replace( '/(?<=\d)(' . self::BLANK . '*)(?:' . self::WORDS[ $my['code'] ] . ')(?!\p{L})/iu', '$1' . $my['code'], $text ) ?? $text );
		}
		foreach ( self::find( $text ) as $f ) {
			$out .= self::with_points( substr( $text, $from, $f['at'] - $from ), $my ) . '$' . number_format( $f['cents'] / 100, $f['exact'] ? 2 : 0, '.', ',' );
			$from = $f['at'] + $f['length'];
		}
		return $out . self::with_points( substr( $text, $from ), $my );
	}

	/** Bare figures of a decimal-comma business, with a point: thousands that are marked, and one or two decimals. */
	private static function with_points( string $text, array $my ): string {
		if ( ',' !== $my['point'] ) {
			return $text;
		}
		$out = preg_replace_callback( '/(?<![\p{L}\p{N}.,\/#-])(?:[1-9]\d{0,2}(?:\.\d{3})+(?:,\d{1,2})?|\d+,\d{1,2})(?![.,]?\d)/u', static function ( $m ) {
			return strtr( $m[0], array( '.' => ',', ',' => '.' ) );
		}, $text );
		return is_string( $out ) ? $out : $text;
	}

	/**
	 * A pattern (bytes, no groups, no delimiters) for an amount as the app itself writes one, now or before the business
	 * chose another currency or number format: a sign, then a figure properly grouped in one of the four ways, cents or none.
	 */
	public static function written(): string {
		$signs = array( '$' );
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$signs = array_merge( array( ZDZ_Business_Profile::sign() ), array_values( ZDZ_Business_Profile::CURRENCY_SIGNS ), $signs );
		}
		$signs = array_map( static function ( $s ) {
			return preg_quote( $s, '/' );
		}, array_unique( $signs ) );
		$apart = array( ',', '\.', '(?: |\xC2\xA0|\xE2\x80\xAF)', '(?:\'|\xE2\x80\x99)' );
		return '(?:' . implode( '|', $signs ) . '|[A-Z]{3} )(?:0|' . implode( '|', array_map( static function ( $mark ) {
			return '[1-9][0-9]{0,2}(?:' . $mark . '[0-9]{3})+';
		}, $apart ) ) . '|[1-9][0-9]{0,2})(?:[.,][0-9]{2})?(?![0-9])';
	}
}
