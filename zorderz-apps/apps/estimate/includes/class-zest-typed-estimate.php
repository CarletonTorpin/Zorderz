<?php
/**
 * ZEST_Typed_Estimate - what somebody typed for a new estimate, taken apart without an Ai: the customer's own lines, and one
 * phrase per item with its quantity and its price (ZEST_Estimate_Engine::parse_catalog() finds the items).
 *
 *   Avery Example, avery@example.com, 555 0100 200      the customer: the lines above the first item, and any line with an
 *   14 Example Lane, Fargo, ND 58102                  email address or a phone number
 *   3 clipboards                                      a quantity, then the item
 *   2.5 pencils, 1,200 answer sheets                  several on a line; a comma between digits belongs to the number
 *   10 x calculator · calculator x 10 · two calculators     the same with other marks
 *   1 1/2 hours of tutoring                           a fraction counts before what is counted (an hour, a day, the item's unit)
 *   65 inch screen, 24x36 board, 24in ruler           a size: there is one. Several with a size: 2 24x36 boards
 *   12 feet of ribbon, ribbon 12 ft                   a length counts only where the item is sold by the foot; else it is a size
 *   ribbon $40 · 3 hooks at $4 each · $15 for tape    a typed price: of one, unless it says "total" or "for all"
 *   discount $20, $15 off, -$10                       money coming off: never a charge, and told to the person
 *
 * Quantities and prices are read in the business's own number format and currency sign (Business Profile, Locale); the words for
 * measures and money off are English. What can be read in two ways is not guessed: its phrase is left out, and the person is
 * told. PURE: nothing is looked up, kept or sent.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Typed_Estimate {

	/** The customer's fields, in the order the customer search writes them. */
	const FIELDS = array( 'name', 'email', 'phone', 'street', 'city', 'state', 'zip' );

	/** Measures, as they are written: what each word means. A number before one of them is a size, or a quantity of an item sold by it. */
	const MEASURES = array(
		'inch' => 'inch', 'inches' => 'inch', 'in' => 'inch', '"' => 'inch', "\u{201D}" => 'inch', "\u{2033}" => 'inch',
		'foot' => 'foot', 'feet' => 'foot', 'ft' => 'foot', "'" => 'foot', "\u{2019}" => 'foot', "\u{2032}" => 'foot',
		'yard' => 'yard', 'yards' => 'yard', 'yd' => 'yard', 'yds' => 'yard',
		'mm' => 'mm', 'cm' => 'cm', 'm' => 'm', 'meter' => 'm', 'meters' => 'm', 'metre' => 'm', 'metres' => 'm',
		'sqft' => 'sqft', 'squarefoot' => 'sqft', 'squarefeet' => 'sqft', 'sqyd' => 'sqyd', 'squareyard' => 'sqyd', 'squareyards' => 'sqyd', 'sqm' => 'sqm', 'squaremeter' => 'sqm', 'squaremeters' => 'sqm', 'squaremetre' => 'sqm', 'squaremetres' => 'sqm',
		'gallon' => 'gallon', 'gallons' => 'gallon', 'gal' => 'gallon', 'lb' => 'lb', 'lbs' => 'lb', 'pound' => 'lb', 'pounds' => 'lb', 'kg' => 'kg',
		'watt' => 'watt', 'watts' => 'watt', 'amp' => 'amp', 'amps' => 'amp', 'volt' => 'volt', 'volts' => 'volt',
	);

	/** A measure as a pattern. What is only letters ends where the word ends. */
	const MEASURE = '(?:(?:sq(?:uare)?\.?\s*)(?:foot|feet|ft|yards?|yd|met(?:er|re)s?|m)\b\.?|(?:inch(?:es)?|foot|feet|ft|yards?|yds?|mm|cm|met(?:er|re)s?|m|gallons?|gal|lbs?|pounds?|kg|watts?|amps?|volts?)\b\.?|in\b\.?|["\x{201D}\x{2033}]|[\'\x{2019}\x{2032}](?!\pL))';

	/** Fractions somebody can type with one key. */
	const FRACTIONS = array( "\u{00BC}" => 0.25, "\u{00BD}" => 0.5, "\u{00BE}" => 0.75 );

	/** Numbers people write as a word before an item. */
	const WORDS = array( 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'a dozen' => 12, 'dozen' => 12 );

	/** More than this many of one thing is not written "13 x 80 inch ...": the first number is a side. */
	const MOST_BEFORE_SIZE = 12;

	/**
	 * @param string        $text    What was typed.
	 * @param callable      $is_item ( string $words ): bool, whether an item of the catalog is meant.
	 * @param callable|null $units   ( string $words ): string[], the words the item these name is counted in ("hour", "hours", "per foot").
	 * @return array{ customer:array<string,string>, phrases:array<int,array>, left:string[] }
	 *         phrases: the items asked for, each as phrase() says it; left: words that are neither.
	 */
	public static function read( string $text, callable $is_item, ?callable $units = null ): array {
		$out  = array( 'customer' => array_fill_keys( self::FIELDS, '' ), 'phrases' => array(), 'left' => array() );
		$top  = true;   // above the first item
		$head = array();
		foreach ( array_merge( array(), ...array_map( array( __CLASS__, 'after_contact' ), (array) preg_split( '/[\r\n;]+/', $text ) ) ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			$phrases = array_map( static function ( string $p ) use ( $is_item, $units ): array { return self::phrase( $p, $is_item, $units ); }, self::parts( $line ) );
			$found   = array_filter( $phrases, static function ( $p ) use ( $is_item ) { return $p['money'] || $is_item( $p['words'] ); } );
			$theirs  = '' !== self::email_in( $line ) || array_filter( self::parts( $line ), array( __CLASS__, 'is_phone' ) )
				|| ( $top && preg_match( '/,\s*\pL[\pL .]{0,30}\s+\d{4,6}(?:-\d{3,4})?\z/u', $line ) );   // an address: "..., ND 58102"
			if ( $theirs || ( $top && ! $found ) ) {
				$head[] = $line;
				continue;
			}
			$top = false;
			foreach ( $phrases as $p ) {
				$out['phrases'][] = $p;
			}
		}
		$who             = self::customer( $head );
		$out['customer'] = $who['customer'];
		$out['left']     = $who['left'];
		return $out;
	}

	/**
	 * A line on which something follows a phone number or an email address is two: "701-555-0133. 2 lamps $41.30". It ends after
	 * them where a sentence does, or where a count begins.
	 */
	private static function after_contact( string $line ): array {
		$phone  = '(?:\b(?:tel|telephone|phone|mobile|cell|ph)\b[.:\s]*)?(?<![\d\pL.\-])(?:\+?\d{1,3}[\s.\-]?)?\(?\d{3}\)?[\s.\-]?\d{3}[\s.\-]\d{4}';
		$mail   = '[^\s,;<>()"]+@[^\s,;<>()"]+\.\pL{2,}';
		$abroad = '(?<![\d\pL$.\-])\+[\d\s()\/\-]{7,22}\d';
		$short  = '(?:\A|,)\s*(?:\d[\s()\/\-]{0,2}){6,14}\d(?=\s*[.:]\s)';   // without its area code: only where the sentence ends after it
		$parts  = preg_split( '/(?:' . $phone . '|' . $mail . '|' . $abroad . '|' . $short . ')\K(?:\s*[.:]\s+(?=\S)|\s+(?=\d+(?:[.,]\d+)?\s+\pL))/iu', $line );
		return is_array( $parts ) ? $parts : array( $line );
	}

	/** A line's parts: apart at its commas, but not at one that stands between two digits ("1,200", "2,5"). */
	private static function parts( string $line ): array {
		return array_values( array_filter( array_map( 'trim', (array) preg_split( '/,(?!(?<=\d,)\d)/', $line ) ), 'strlen' ) );
	}

	/** A whole or decimal number as a pattern, with the marks between its digits. */
	private static function figure(): string {
		return '\d[\d.,\'\x{2019}]*' . ( ' ' === self::group_mark() ? '(?:[ \x{A0}\x{202F}]\d{3}(?!\d))*' : '' );
	}

	/**
	 * One item phrase:
	 *   text    as it was typed
	 *   words   without its quantity and its price
	 *   qty     1 when none is typed, null when it cannot be read in one way
	 *   sized   a number at its beginning was read as a size, so there is one
	 *   money   is an amount of money typed on it (one that cannot be read, too)?
	 *   price   what one costs, or null: none is typed, or it cannot be read in one way (money is true then)
	 *   each    the price says of itself that it is for one
	 *   off     money coming off: '', 'sure', or 'maybe' (its words can also name a thing that is sold: "shut-off valve $45")
	 */
	public static function phrase( string $text, ?callable $is_item = null, ?callable $units = null ): array {
		$text = trim( (string) preg_replace( '/\A\s*[*\x{2022}\x{00B7}]\s*|\A\s*-\s+(?=\pL|\d)/u', '', $text ) );   // a list's own mark
		$out  = array( 'text' => $text, 'words' => $text, 'qty' => 1.0, 'sized' => false, 'money' => false, 'price' => null, 'each' => false, 'off' => '' );
		$m    = self::money_in( $text );
		if ( $m ) {
			$out['money'] = true;
			$out['price'] = $m['price'];
			$out['each']  = $m['each'];
			$out['words'] = $m['words'];
		}
		$out['off'] = self::off( $text, $m );
		if ( 'sure' === $out['off'] ) {
			return $out;
		}
		$n            = self::count_of( $out['words'], $m ? $m['unit'] : '', $is_item, $units, $out['money'] );
		$out['words'] = $n['words'];
		$out['qty']   = $n['qty'];
		$out['sized'] = $n['sized'];
		if ( null !== $out['price'] && null !== $out['qty'] && $m['all'] && 1.0 !== $out['qty'] ) {   // "3 shelves $90 total": 30 each, when that comes out even
			$one          = round( $out['price'] / $out['qty'], 2 );
			$out['price'] = abs( $one * $out['qty'] - $out['price'] ) < 0.001 ? $one : null;
			$out['each']  = true;
		} elseif ( null !== $out['price'] && null !== $out['qty'] && $out['qty'] < 1 && ! $out['each'] ) {   // "1/2 day $200" costs 200
			$out['words'] = trim( $m['words'] );
			$out['qty']   = 1.0;
		}
		return $out;
	}

	/**
	 * The amount of money in a phrase, null when there is none: { price (null: two amounts, or one that cannot be read), each,
	 * all (it is for all of them together), unit (what it is for: "foot" in "$2 per foot"), minus, words (the phrase without it) }.
	 */
	private static function money_in( string $text ): ?array {
		$fig  = self::figure();
		$sign = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'sign' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '$';
		$sign = preg_quote( '' !== $sign ? $sign : '$', '/' );
		$dash = '\-\x{2212}\x{2013}';
		$tail = '(?<tail>\s*(?:\beach\b|\bea\b\.?|\bapiece\b|\ba\s+piece\b|\b(?:in\s+)?total\b|\baltogether\b|\bfor\s+(?:all|both|the\s+lot|everything)\b(?:\s+(?:of\s+them|\d+))?|(?:\/|\bper\s+)\s*(?<unit>\pL+)|\ban?\s+(?<by>\pL+)(?=\s*\z)))?';
		$lead = '(?<lead>\A\s*|\s*(?<![\pL\d])(?:@|at|for)\s*|\s*[:=]\s*|\s+[' . $dash . '\x{2014}]\s+|\s*\(\s*|\s*)';
		$with = '(?<!\pL)(?<minus>[' . $dash . ']\s*)?(?:' . $sign . '\s*(?<neg>[' . $dash . '])?\s*(?<a>' . $fig . ')|(?<b>' . $fig . ')\s*' . $sign . '(?![\pL\d]))';
		if ( ! preg_match_all( '/' . $lead . $with . $tail . '/iu', $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			// without a sign only where the words say that it is a price: "3 hooks @ 4", "at 4 each"
			if ( ! preg_match_all( '/(?<lead>\s*@\s*)(?<minus>)(?<neg>)(?<a>' . $fig . ')(?<b>)(?:' . $tail . ')(?=\s*\z)/iu', $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE )
				&& ! preg_match_all( '/(?<lead>\s*\bat\s+)(?<minus>)(?<neg>)(?<a>' . $fig . ')(?<b>)(?<tail>\s*(?:\beach\b|\bea\b\.?|\bapiece\b|\ba\s+piece\b|(?:\/|\bper\s+)\s*(?<unit>\pL+)))(?=\s*\z)/iu', $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				return null;
			}
		}
		$m    = $all[0];
		$get  = static function ( string $k ) use ( $m ): string { return isset( $m[ $k ] ) && $m[ $k ][1] >= 0 ? (string) $m[ $k ][0] : ''; };
		$from = (int) $m[0][1];
		$to   = $from + strlen( (string) $m[0][0] );
		$typed = '' !== $get( 'a' ) ? $get( 'a' ) : $get( 'b' );
		$rest  = substr( $text, $to );
		$price = 1 === count( $all ) && 1 !== preg_match( '/\A\s*(?:[' . $dash . ']|to\b)\s*\d|\A[\pL\d]/iu', $rest ) ? self::amount( $typed ) : null;   // "$40-60", "$40k"
		$tail  = strtolower( trim( $get( 'tail' ) ) );
		$unit  = strtolower( '' !== $get( 'unit' ) ? $get( 'unit' ) : $get( 'by' ) );
		$whole = 1 === preg_match( '/total|altogether|\Afor\b/', $tail );
		$minus = '' !== trim( $get( 'minus' ) ) || '' !== trim( $get( 'neg' ) );
		$start = substr( $text, 0, $from );
		if ( '' === trim( $start ) ) {   // "$40 for materials"
			$rest = (string) preg_replace( '/\A\s*(?:worth\s+of|for|of|in)\s+/i', '', $rest );
		}
		$words = trim( (string) preg_replace( array( '/\(\s*\)/', '/\s+/u' ), array( ' ', ' ' ), $start . ' ' . ltrim( $rest, ')' ) ), " \t\n\r:=,-" );
		return array( 'price' => $price, 'each' => ( '' !== $tail && ! $whole ) || 0 === strpos( ltrim( $get( 'lead' ) ), '@' ), 'all' => $whole, 'unit' => $unit, 'minus' => $minus, 'words' => $words, 'before' => trim( $start ), 'after' => trim( $rest ) );
	}

	/** An amount as typed: "40", "1,200.50" ("1.200,50" where the business writes so); null when it is none or has two readings. */
	public static function amount( string $typed ): ?float {
		$s = rtrim( trim( $typed ), '.,' );
		$s = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'read_number' ) ? ZDZ_Business_Profile::read_number( $s, 2, true ) : $s;
		if ( null === $s ) {
			return null;
		}
		$s = preg_match( '/\A\d{1,3}(?:,\d{3})+(?:\.\d+)?\z/', $s ) ? str_replace( ',', '', $s ) : $s;
		return preg_match( '/\A\d{1,13}(?:\.\d{1,2})?\z/', $s ) ? (float) $s : null;
	}

	/** Is this money coming off? '' no; 'sure'; 'maybe': one of its words says so, but a thing that is sold can have that word too. */
	private static function off( string $text, ?array $m ): string {
		if ( ! $m && 1 !== preg_match( '/\d\s*%|\A\s*(?:less|minus|discount|[\-\x{2212}\x{2013}])\s*\d/iu', $text ) ) {
			return '';   // no amount: "TV mount less the bracket" is work
		}
		if ( ( $m && $m['minus'] ) || preg_match( '/\b(?:discount|refund|coupon|rebate)(?:s|ed)?\b|\A\s*(?:less|minus|[\-\x{2212}\x{2013}]\s*\d)/iu', $text )
			|| ( $m && ( preg_match( '/\b(?:less|minus)\z/i', $m['before'] ) || preg_match( '/\A(?:off|credit)\b/i', $m['after'] ) ) ) || preg_match( '/%\s*off\b/i', $text ) ) {
			return 'sure';
		}
		return preg_match( '/\b(?:off|credit|less|minus|deposit)\b/i', $text ) ? 'maybe' : '';
	}

	/**
	 * How many of what: { words, qty, sized }.
	 *
	 * @param string $by What its typed price is for ("foot", "hour"), or ''.
	 */
	private static function count_of( string $text, string $by, ?callable $is_item, ?callable $units, bool $money ): array {
		$fig  = self::figure();
		$frac = '\d{1,3}(?:\s+|-)\d{1,2}\/\d{1,2}|\d{1,2}\/\d{1,2}|\d{0,3}\s?[\x{BC}-\x{BE}]';
		$one  = static function ( string $words, ?float $qty = 1.0, bool $sized = false ): array { return array( 'words' => trim( $words ), 'qty' => $qty, 'sized' => $sized ); };
		$text = trim( $text );
		if ( 1 !== preg_match( '/\pL/u', $text ) ) {
			return $one( $text );
		}
		// "two shelves": a word that is a number, before something that is sold or has a price
		if ( preg_match( '/\A(a dozen|dozen|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)\s+(?=\pL)/i', $text, $m ) ) {
			$rest = substr( $text, strlen( $m[0] ) );
			$of   = (string) preg_replace( '/\Aof\s+/i', '', $rest );
			if ( ! self::is_whole_name( $text, $units, $is_item ) && ( $money || ( $is_item && $is_item( $of ) ) ) ) {
				$text = self::WORDS[ strtolower( $m[1] ) ] . ' ' . $rest;
			}
		}
		// a price for each foot, hour ...: the number that stands before that word is how many ("fix the fence 3 hours at $45/hour")
		if ( '' !== $by && preg_match( '/(?<![\d\pL\/.,])(' . $frac . '|' . $fig . ')\s*(\pL+)\b\s*(?:of\b\s*)?/iu', $text, $m, PREG_OFFSET_CAPTURE ) && self::same_unit( $m[2][0], array( $by ) ) ) {
			$left = trim( substr( $text, 0, (int) $m[0][1] ) . ' ' . substr( $text, (int) $m[0][1] + strlen( $m[0][0] ) ) );
			$many = self::value( $m[1][0] );
			return $one( '' !== $left ? $left : $m[2][0], false === $many ? null : $many );
		}
		// two or three numbers with an x between them: "24x36 mirror", "24 x 36 mirror"
		$side = '(?:' . $frac . '|' . $fig . ')';
		if ( preg_match( '/\A(' . $side . ')(\s*' . self::MEASURE . ')?(\s*)(?:x|\x{D7})(\s*)(' . $side . ')([\s\-]*' . self::MEASURE . ')?(\s*(?:x|\x{D7})\s*' . $side . '(?:\s*' . self::MEASURE . ')?)?(?=\s|\z)/iu', $text, $m ) ) {
			$first = self::value( $m[1] );
			$few   = null !== $first && $first <= self::MOST_BEFORE_SIZE && '' === trim( $m[2] );
			$tail  = (string) ( $m[7] ?? '' );
			if ( $few && '' !== $m[4] && '' !== $tail && ! preg_match( '/\A\s/', $tail ) ) {
				return $one( substr( $text, strlen( $m[1] . ( $m[2] ?? '' ) . $m[3] ) + strlen( self::cross( $text, strlen( $m[1] . $m[2] . $m[3] ) ) ) ), $first );   // "2 x 24x36 mirrors"
			}
			if ( $few && '' !== trim( $m[6] ?? '' ) && '' === $tail ) {
				if ( '-' === substr( ltrim( $m[6] ), 0, 1 ) || ( '' === $m[3] && '' !== $m[4] ) ) {
					return $one( substr( $text, strlen( $m[1] . $m[2] . $m[3] ) + strlen( self::cross( $text, strlen( $m[1] . $m[2] . $m[3] ) ) ) ), $first );   // "3 x 65-inch TV mount", "3x 65 inch TV mount"
				}
				return $one( $text, null );   // "3 x 7 ft door": three of them, or a size
			}
			return $one( $text, 1.0, true );
		}
		// a number and a measure: how many of an item that is sold by it, else a size
		if ( preg_match( '/\A(' . $frac . '|' . $fig . ')(?:\s*|-)(' . self::MEASURE . ')\s*(?:of\b\s*)?(.*)\z/isu', $text, $m ) && '' !== trim( $m[3] ) ) {
			$sold = $units ? (array) $units( $m[3] ) : array();
			return self::same_unit( $m[2], $sold ) ? $one( $m[3], self::value( $m[1] ) ) : $one( $text, 1.0, true );
		}
		// a fraction counts before what is counted; before anything else it is a size ("5/8 board")
		if ( preg_match( '/\A(' . $frac . ')\s*(?:of\s+|(?=\pL))((?:an?\s+)?(\pL+).*)\z/isu', $text, $m ) ) {
			$half = self::value( $m[1] );
			$what = strtolower( $m[3] );
			if ( false === $half ) {
				return $one( $text );   // "24/7 labor"
			}
			$mine = $units ? (array) $units( $m[2] ) : array();
			return preg_match( '/\A(?:hours?|hrs?|days?|weeks?|months?)\z/', $what ) || in_array( $what, array_map( 'strtolower', $mine ), true ) ? $one( $m[2], $half ) : $one( $text, 1.0, true );
		}
		if ( preg_match( '/\A(' . $fig . ')\s*(?:(?:x|\x{D7}|of)\s+|\s)(\S.*)\z/isu', $text, $m ) && preg_match( '/\pL/u', $m[2] ) ) {
			return $one( $m[2], self::quantity( $m[1] ) );
		}
		if ( preg_match( '/\A(.*\pL.*?)\s*(?:\bx|\x{D7})\s*(' . $fig . ')\z/isu', $text, $m ) && ! preg_match( '/\d\s*' . self::MEASURE . '?\z/iu', $m[1] ) ) {   // but "mirror 24 x 36" is a size
			return $one( $m[1], self::quantity( $m[2] ) );
		}
		// "labor 3 hours", "ribbon 12 ft": at the end, in what the item is sold by
		if ( $units && preg_match( '/\A(\D*\pL\D*?)[\s:\-]+(' . $frac . '|' . $fig . ')\s*(' . self::MEASURE . '|\pL+\.?)\z/isu', $text, $m ) && self::same_unit( $m[3], (array) $units( $m[1] ) ) ) {
			$many = self::value( $m[2] );
			return $one( $m[1], false === $many ? null : $many );
		}
		return $one( $text );
	}

	/**
	 * Is there a number in what is left of a phrase that was read as nothing: no size, no part of a word ("2x4", "B12"), and not in
	 * the item's own name? "hang 3 shelves" is one shelf as far as it was read, and the person has to know. $sold: the words the item
	 * is counted in; a length of what is sold by the foot is no size ("2 rooms 12 ft ribbon").
	 */
	public static function has_unread_number( string $words, string $name, array $sold = array() ): bool {
		if ( $sold && preg_match( '/(?<![\pL\d])\d[\d.,\/]*[\s\-]*(' . self::MEASURE . ')/iu', $words, $m ) && self::same_unit( $m[1], $sold ) ) {
			return true;
		}
		$side = '\d[\d.,\/]*(?:\s*' . self::MEASURE . ')?';
		$rest = (string) preg_replace( array( '/' . $side . '(?:\s*(?:x|\x{D7})\s*' . $side . ')+/iu', '/\d[\d.,\/]*[\s\-]*' . self::MEASURE . '/iu', '/[\pL\d.\-]*(?:\pL[\-.]?\d|\d\pL)[\pL\d.\-]*/u' ), ' ', $words );
		preg_match_all( '/\d+/', $rest, $n );
		$said = $n[0];
		if ( preg_match_all( '/(?<!\pL)(two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|dozen)(?!\pL)/i', $rest, $n ) ) {
			$said = array_merge( $said, $n[0] );
		}
		foreach ( $said as $x ) {
			if ( 1 !== preg_match( '/(?<![\pL\d])' . $x . '(?![\pL\d])/iu', $name ) ) {
				return true;
			}
		}
		return false;
	}

	/** The "x" that stands at $at, with the blanks after it. */
	private static function cross( string $text, int $at ): string {
		return preg_match( '/\A(?:x|\x{D7})\s*/iu', substr( $text, $at ), $m ) ? $m[0] : '';
	}

	/** Does the item these words name begin with a number itself ("Two coats of paint")? */
	private static function is_whole_name( string $text, ?callable $units, ?callable $is_item ): bool {
		return null !== $is_item && $is_item( $text ) && ! $is_item( (string) preg_replace( '/\A(?:a\s+)?\pL+\s+/u', '', $text ) );
	}

	/** Do a typed measure and one of these words ("feet", "per foot", "Gutter guard, per foot") mean the same? */
	private static function same_unit( string $typed, array $words ): bool {
		$plain = static function ( string $w ): string {
			$w = strtolower( (string) preg_replace( '/[\s.]+/u', '', $w ) );
			return self::MEASURES[ $w ] ?? (string) preg_replace( array( '/\Ahrs?\z/', '/s\z/' ), array( 'hour', '' ), $w );
		};
		$t = $plain( $typed );
		foreach ( $words as $w ) {
			$w = is_scalar( $w ) ? trim( (string) $w ) : '';
			if ( '' !== $w && ( $plain( $w ) === $t || ( preg_match( '/\b(?:per|by the)\s+((?:sq(?:uare)?\.?\s*)?\pL+)/i', $w, $m ) && $plain( $m[1] ) === $t ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** A number that may be a fraction: 1.5 for "1 1/2", "1-1/2" and "1.5"; false for what is no fraction ("24/7"); null for one that is not exact, or cannot be read. */
	private static function value( string $typed ) {
		$s = trim( $typed );
		if ( preg_match( '/\A(\d{0,3})\s?([\x{BC}-\x{BE}])\z/u', $s, $m ) ) {
			return (float) $m[1] + self::FRACTIONS[ $m[2] ];
		}
		if ( preg_match( '/\A(?:(\d{1,3})(?:\s+|-))?(\d{1,2})\/(\d{1,2})\z/', $s, $m ) ) {
			if ( (int) $m[3] <= (int) $m[2] || 0 === (int) $m[2] ) {
				return false;
			}
			$part = (int) $m[2] / (int) $m[3];
			return abs( round( $part, 2 ) - $part ) < 0.000001 ? (float) $m[1] + $part : null;
		}
		return self::quantity( $s );
	}

	private static function group_mark(): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money_marks' ) ? (string) preg_replace( '/[\x{A0}\x{202F}]/u', ' ', (string) ( ZDZ_Business_Profile::money_marks()['group'] ?? ',' ) ) : ',';
	}

	/** A quantity as typed: "3", "2.5", "1,200" ("2,5" and "1 200" where the business writes so); null when it is none, is zero, or has two readings. */
	public static function quantity( string $typed ): ?float {
		$s = rtrim( trim( $typed ), '.,' );
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'read_number' ) ) {
			$plain = ZDZ_Business_Profile::read_number( $s, 4, false );
			$s     = null === $plain && preg_match( '/[\'\x{2019}\s]/u', $s ) ? ZDZ_Business_Profile::read_number( $s, 4, true ) : $plain;
		}
		if ( null === $s ) {
			return null;
		}
		$s = preg_match( '/\A\d{1,3}(?:,\d{3})+(?:\.\d+)?\z/', $s ) ? str_replace( ',', '', $s ) : $s;
		return preg_match( '/\A\d{1,6}(?:\.\d{1,4})?\z/', $s ) && (float) $s > 0 ? (float) $s : null;
	}

	/* ------------------------------------------------------------------ the customer */

	private static function email_in( string $s ): string {
		return preg_match( '/[^\s,;<>()"]+@[^\s,;<>()"]+\.[^\s,;<>()"]+/u', $s, $m ) ? $m[0] : '';
	}

	/** Is this part a phone number: seven digits or more and nothing but what is written between them (a US ZIP+4 is none)? */
	public static function is_phone( string $s ): bool {
		$s = (string) preg_replace( '/\A(?:tel|telephone|phone|mobile|cell|ph)\b[.:\s]*/i', '', trim( $s ) );
		return 1 === preg_match( '/\A\+?[\d\s().\/\-]{7,24}(?:(?:x|ext\.?)\s*\d{1,6})?\z/i', $s )
			&& strlen( (string) preg_replace( '/\D/', '', $s ) ) >= 7 && 1 !== preg_match( '/\A\d{5}-\d{4}\z/', $s );
	}

	/**
	 * The customer in these lines: an email address and a phone number wherever they stand; of what is left the first part
	 * without a digit is the name, a last part with digits is the postal code ("ND 58102" too), and between them stand the
	 * street, the town and the region. { customer, left: parts there is no place for }.
	 */
	private static function customer( array $lines ): array {
		$c     = array_fill_keys( self::FIELDS, '' );
		$parts = array();
		foreach ( $lines as $line ) {
			$mail = self::email_in( $line );
			if ( '' !== $mail ) {
				$c['email'] = '' === $c['email'] ? trim( $mail, ".'" ) : $c['email'];
				$line       = str_replace( $mail, ',', $line );
			}
			foreach ( self::parts( $line ) as $p ) {
				if ( self::is_phone( $p ) ) {
					$c['phone'] = '' === $c['phone'] ? $p : $c['phone'];
				} elseif ( preg_match( '/\A(\D*\pL\D*?)\s+(\+?[\d(][\d\s().\/\-]{8,}\d)\z/u', $p, $m ) && self::is_phone( $m[2] ) && strlen( (string) preg_replace( '/\D/', '', $m[2] ) ) >= 10 ) {
					$parts[]    = trim( $m[1] );   // "Avery Example 555-010-0200"
					$c['phone'] = '' === $c['phone'] ? $m[2] : $c['phone'];
				} elseif ( preg_match( '/[\pL\d]/u', $p ) ) {
					$parts[] = trim( $p, " \t<>()" );
				}
			}
		}
		if ( $parts && 1 !== preg_match( '/\d/', $parts[0] ) ) {
			$c['name'] = trim( (string) preg_replace( '/\A(?:customer|client|name|for)\s*[:\-]\s*/i', '', (string) array_shift( $parts ) ) );
		}
		$last = $parts ? (string) end( $parts ) : '';
		if ( preg_match( '/\A(\pL[\pL .]{0,30})\s+(\d{4,6}(?:-\d{3,4})?)\z/u', $last, $m ) ) {   // "ND 58102"
			$c['zip'] = $m[2];
			array_pop( $parts );
			$parts[] = trim( $m[1] );
		} elseif ( preg_match( '/\A(?=.*\d)[A-Z0-9]{2,5}(?:[ \-]?[A-Z0-9]{2,5})?\z/i', $last ) && ( '' !== $c['name'] || count( $parts ) > 1 ) ) {
			$c['zip'] = $last;
			array_pop( $parts );
		}
		$parts = array_values( $parts );
		$left  = array();
		foreach ( $parts as $k => $p ) {   // a part with digits is a street only beside a town, a region or a postal code
			if ( preg_match( '/\d/', $p ) && ( '' !== $c['zip'] || count( $parts ) > $k + 1 ) ) {
				$c['street'] = $p;
				$c['name']   = implode( ', ', array_filter( array_merge( array( $c['name'] ), array_slice( $parts, 0, $k ) ), 'strlen' ) );   // "Example School, attn A. Reed"
				$parts       = array_slice( $parts, $k + 1 );
				break;
			}
		}
		foreach ( $parts as $p ) {
			if ( preg_match( '/\d/', $p ) && '' !== $c['street'] && '' === $c['city'] ) {
				$c['street'] .= ', ' . $p;   // "Unit 4"
				continue;
			}
			$to = preg_match( '/\d/', $p ) ? '' : ( '' === $c['city'] ? 'city' : ( '' === $c['state'] ? 'state' : '' ) );
			if ( '' === $to ) {
				$left[] = $p;
			} else {
				$c[ $to ] = $p;
			}
		}
		return array( 'customer' => $c, 'left' => $left );
	}
}
