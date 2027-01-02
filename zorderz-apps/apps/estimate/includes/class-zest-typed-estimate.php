<?php
/**
 * ZEST_Typed_Estimate - what somebody typed for a new estimate, taken apart without an Ai: the customer's own lines, and one
 * phrase per item with its quantity and its price (ZEST_Estimate_Engine::parse_catalog() finds the items).
 *
 *   Avery Example, avery@example.com, 555 0100 200      the customer: the lines above the first item, and any line with an
 *   14 Example Lane, Fargo, ND 58102                  email address or a phone number
 *   lamp $40, 2 rugs $15, Avery Example, avery@example.com     both on one line: what has a price or a count is an item
 *   lamp $40 for Avery Example                        a name alone: taken when it is the only one, and told to the person
 *   3 clipboards                                      a quantity, then the item
 *   2.5 pencils, 1,200 answer sheets                  several on a line; a comma between digits belongs to the number
 *   10 x calculator · calculator x 10 · two calculators     the same with other marks
 *   1 1/2 hours of tutoring                           a fraction counts before what is counted (an hour, a day, the item's unit)
 *   65 inch screen, 24x36 board, 24in ruler           a size: there is one. Several with a size: 2 24x36 boards
 *   12 feet of ribbon, ribbon 12 ft                   a length counts only where the item is sold by the foot; else it is a size
 *   ribbon $40 · 3 hooks at $4 each · $15 for tape    a typed price: of one, unless it says "total" or "for all"
 *   lamp $40 and 2 rugs $15 · lamp $40 + 2 rugs $15   two things joined by a word, each with its price, are two items
 *   2 rugs and a lamp $40                             one price for two things is not guessed; "$40 total" is for all of it
 *   hang 2 shelves $45 each                           a count after a first word, where the price is for each one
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

	/** The same words as a pattern, and a count or an article at the beginning: what stands after it is a thing of its own. */
	const WORD_COUNT = '(?:a\s+dozen|dozen|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)';

	/** Words a number belongs to that counts nothing: "room 4 TV mount". */
	const LABEL = '/\b(?:room|apt|apartment|unit|suite|ste|floor|level|bldg|building|lot|house|no|nr|number|phase|step|stage|zone|bay|route|hwy|highway|size|type|model|grade|schedule|class|version|step|line|page|job|order|estimate|invoice)\.?\s*\z/iu';

	/** More than this many of one thing is not written "13 x 80 inch ...": the first number is a side. */
	const MOST_BEFORE_SIZE = 12;

	/** More than this, and a number between words is no count: "ND 58102 TV mount". */
	const MOST_INSIDE = 500;

	/** An email address, and a phone number with its area code, where other words stand around them. */
	const MAIL  = '[^\s,;<>()"]+@[^\s,;<>()"]+\.\pL{2,}';
	const PHONE = '(?:\b(?:tel|telephone|phone|mobile|cell|ph)\b[.:\s]*)?(?<![\d\pL\p{Sc}.\-])(?:\+?\d{1,3}[\s.\-]?)?\(?\d{3}\)?[\s.\-]?\d{3}[\s.\-]\d{4}';

	/** Words in front of the customer's name: "Customer: Avery Example". */
	const SAYS_WHO = '/\A(?:customer|client|name|for)\s*[:\-]\s*/i';

	/** The last word of work, also where each word has a capital letter: "Drywall Repair" is nobody's name. */
	const WORK = '/\b(?:repairs?|install(?:ation|ed|s)?|replacement|removal|cleaning|painting|plumbing|flooring|roofing|mounting|wiring|tiling|hauling|assembly|delivery|services?|visit|labou?r|materials?|supplies|parts|work|fee|charge|hours?|doors?|windows?|floors?|fences?|gates?|sinks?|faucets?|toilets?|shelf|shelves|lamps?|fans?)\.?\s*\z/i';

	/** What the street of an address ends with. */
	const STREET = '(?:street|st|road|rd|avenue|ave|boulevard|blvd|lane|ln|drive|dr|court|ct|circle|cir|place|pl|plaza|terrace|ter|trail|trl|way|parkway|pkwy|highway|hwy|square|sq|alley|loop|row|hill|crescent|close)';

	/**
	 * @param string        $text    What was typed.
	 * @param callable      $is_item ( string $words ): string, the id of the item of the catalog that is meant, or ''.
	 * @param callable|null $units   ( string $words ): string[], the words the item these name is counted in ("hour", "hours", "per foot").
	 * @param bool          $names   may a name without an email address or a phone number be the customer's?
	 * @return array{ customer:array<string,string>, phrases:array<int,array>, left:string[], named:string }
	 *         phrases: the items asked for, each as phrase() says it; left: words that are neither; named: the customer's name when
	 *         only its capital letters say that it is one.
	 */
	public static function read( string $text, callable $is_item, ?callable $units = null, bool $names = true ): array {
		$out   = array( 'customer' => array_fill_keys( self::FIELDS, '' ), 'phrases' => array(), 'left' => array(), 'named' => '' );
		$top   = true;   // above the first item
		$head  = array();
		$maybe = array();   // phrases that name somebody: which one => { name, what the phrase is without it }
		foreach ( array_merge( array(), ...array_map( array( __CLASS__, 'after_contact' ), (array) preg_split( '/[\r\n;]+/', $text ) ) ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			$both    = self::both_on( $line, $is_item, $units );
			$parts   = $both ? $both['items'] : self::parts( $line );
			$phrases = array();
			foreach ( $parts as $p ) {
				foreach ( self::things( $p, $is_item ) as $thing ) {
					$phrases[] = self::phrase( $thing['text'], $is_item, $units, $thing['price'] );
				}
			}
			if ( $both ) {
				$head[] = implode( ', ', $both['theirs'] );
			} else {
				$found  = array_filter( $phrases, static function ( $p ) use ( $is_item ) { return $p['money'] || $is_item( $p['words'] ); } );
				$theirs = '' !== self::email_in( $line ) || array_filter( $parts, array( __CLASS__, 'is_phone' ) )
					|| ( $top && ! array_filter( array_column( $phrases, 'money' ) ) && preg_match( '/,\s*\pL[\pL .]{0,30}\s+\d{4,6}(?:-\d{3,4})?\z/u', $line ) );   // an address: "..., ND 58102"
				if ( $theirs || ( $top && ! $found ) ) {
					$head[] = $line;
					continue;
				}
			}
			$top = false;
			foreach ( $phrases as $k => $p ) {
				$whose = self::for_whom( $p['text'], null !== $both );
				if ( ! $whose && ! $both && ( 0 === $k || count( $phrases ) - 1 === $k ) && ! $p['money'] && self::is_name( $p['text'] ) && ! $is_item( $p['words'] ) ) {
					$whose = array( $p['text'], '' );   // "2 rugs $15, Avery Example"
				}
				if ( $whose ) {
					$maybe[ count( $out['phrases'] ) ] = $whose;
				}
				$out['phrases'][] = $p;
			}
		}
		$who             = self::customer( $head );
		$out['customer'] = $who['customer'];
		$out['left']     = $who['left'];
		if ( $names && '' === $out['customer']['name'] && 1 === count( array_unique( array_column( $maybe, 0 ) ) ) ) {   // two names: neither is guessed
			foreach ( $maybe as $at => $whose ) {
				$out['named'] = trim( (string) preg_replace( self::SAYS_WHO, '', $whose[0] ) );
				if ( '' === $whose[1] ) {
					unset( $out['phrases'][ $at ] );
				} else {
					$out['phrases'][ $at ] = self::phrase( $whose[1], $is_item, $units );
				}
			}
			$out['customer']['name'] = $out['named'];
			$out['phrases']          = array_values( $out['phrases'] );
		}
		return $out;
	}

	/**
	 * A line that has items and the customer on it: { items, theirs }, the parts of each in their order; null when it is only one of
	 * the two. The customer's are an email address, a phone number, an address, and what stands with them. An item here has a price, or
	 * is known by a name from the price list, and then it also has a count ("2 rugs"), or is plainly no name beside one ("rug cleaning,
	 * Avery Example, avery@example.com"). What is neither, between the items and the name, stays with the items: there it is told.
	 */
	private static function both_on( string $line, callable $is_item, ?callable $units ): ?array {
		$cut   = (string) preg_replace( '/' . self::MAIL . '|' . self::PHONE . '(?:\s*(?:x|ext\.?)\s*\d{1,6}\b(?!\s*\pL))?(?!\d)/iu', ',$0,', $line );
		$parts = array_values( array_filter( self::parts( $cut ), static function ( string $p ): bool { return 1 === preg_match( '/[\pL\d]/u', $p ); } ) );
		$is    = array();
		foreach ( $parts as $k => $p ) {
			$is[ $k ] = '' !== self::email_in( $p ) || self::is_phone( $p ) ? 'theirs' : ( self::money_in( $p ) || '' !== self::off( $p, null ) ? 'item' : '' );
		}
		foreach ( self::address_in( $parts, $is, $is_item ) as $k ) {
			$is[ $k ] = 'theirs';
		}
		if ( ! in_array( 'theirs', $is, true ) ) {
			return null;
		}
		$names = array_keys( array_filter( $parts, static function ( string $p ): bool { return self::is_name( $p ); } ) );
		foreach ( $parts as $k => $p ) {
			if ( '' !== $is[ $k ] ) {
				continue;
			}
			if ( self::is_street( $p, $is_item, false ) ) {
				$is[ $k ] = 'theirs';
			} elseif ( preg_match( '/\b(?:llc|inc|ltd|corp|co|gmbh)\.?\z/i', $p ) || ! $is_item( self::phrase( $p, $is_item, $units )['words'] ) ) {
				continue;
			} elseif ( preg_match( '/\A(?:\d|(?:a dozen|dozen|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)\s)|\s(?:x|\x{D7})\s*\d+\z/iu', $p ) ) {
				$is[ $k ] = 'item';
			} elseif ( array_diff( $names, array( $k ) ) && ! preg_match( '/\d/', $p ) && ( 0 === $k || preg_match( '/(?<![\pL\d])\p{Ll}/u', $p ) ) && ! in_array( $k, $names, true ) ) {
				$is[ $k ] = 'item';
			}
		}
		if ( ! in_array( 'item', $is, true ) ) {
			return null;
		}
		$name = $names ? min( $names ) : -1;
		foreach ( array( array_keys( $parts ), array_reverse( array_keys( $parts ) ) ) as $way ) {
			foreach ( $way as $k ) {
				$beside = 'item' === ( $is[ $k - 1 ] ?? '' ) || 'item' === ( $is[ $k + 1 ] ?? '' );
				if ( '' === $is[ $k ] && ! self::is_name( $parts[ $k ] ) && ( preg_match( '/\d/', $parts[ $k ] ) ? 1 === preg_match( '/\A\d[\d.,\/\sx]*(?!(?:st|nd|rd|th)\b)\p{Ll}{2,}/u', $parts[ $k ] ) : $beside && $k < $name ) ) {
					$is[ $k ] = 'item';   // "3 hooks" without a price, "fix the gate" before the name
				}
			}
		}
		$out = array( 'items' => array(), 'theirs' => array() );
		foreach ( $parts as $k => $p ) {
			$out[ 'item' === $is[ $k ] ? 'items' : 'theirs' ][] = $p;
		}
		return $out;
	}

	/** Which of these parts are an address: from its street, or from its town where there is only "ND 58102", to its postal code. */
	private static function address_in( array $parts, array $is, callable $is_item ): array {
		foreach ( $parts as $k => $p ) {
			if ( '' !== $is[ $k ] || 1 !== preg_match( '/\A(?:\pL[\pL .]{0,30}\s+)?\d{4,6}(?:-\d{3,4})?\z/u', $p ) ) {
				continue;
			}
			for ( $i = $k - 1; $i >= max( 0, $k - 4 ) && '' === $is[ $i ]; $i-- ) {
				if ( self::is_street( $parts[ $i ], $is_item, true ) ) {
					return range( $i, $k );
				}
			}
			if ( preg_match( '/\A\p{Lu}{2}\s+\d{5}(?:-\d{4})?\z/u', $p ) ) {
				return $k > 0 && '' === $is[ $k - 1 ] && ! preg_match( '/\d/', $parts[ $k - 1 ] ) && ! self::is_name( $parts[ $k - 1 ] ) && ! $is_item( $parts[ $k - 1 ] ) ? array( $k - 1, $k ) : array( $k );
			}
		}
		return array();
	}

	/** A house number and a street? $near: a postal code follows it. An item can have a street's word, too: "2 loop hooks". */
	private static function is_street( string $p, callable $is_item, bool $near ): bool {
		if ( 1 !== preg_match( '/\A\d[\d\-\/]*\pL?\s+(?:[NSEW]{1,2}\.?\s+)?\pL/u', $p ) ) {
			return false;
		}
		$word = 1 === preg_match( '/\s' . self::STREET . '\b\.?(?:\s+(?:[NSEW]{1,2}\b\.?|(?:unit|apt|suite|ste|#)\.?\s*[\pL\d\-]+))*\z/iu', $p );
		return $near ? $word || ! $is_item( $p ) : $word && ( ! $is_item( $p ) || 1 === preg_match( '/\A\S+\s+\p{Lu}.*\s\p{Lu}/u', $p ) );
	}

	/** The things of one part, each as phrase() says it: for ZEST_Typed_Parts, where it is known already that a part is work. @return array<int,array> */
	public static function in_part( string $part, callable $is_item, ?callable $units = null ): array {
		return array_map( static function ( array $t ) use ( $is_item, $units ): array { return self::phrase( $t['text'], $is_item, $units, $t['price'] ); }, self::things( $part, $is_item ) );
	}

	/** is_name(), for ZEST_Any_Words. */
	public static function reads_like_a_name( string $s ): bool {
		return self::is_name( $s );
	}

	/** Words that read like somebody's name: two or more with a capital letter and not all of capitals ("Avery Example", "Dr. A. van Example"). */
	private static function is_name( string $s ): bool {
		$words = (array) preg_split( '/\s+/u', trim( (string) preg_replace( self::SAYS_WHO, '', trim( $s ) ) ), -1, PREG_SPLIT_NO_EMPTY );
		$big   = 0;
		foreach ( $words as $w ) {
			if ( preg_match( '/\A\p{Lu}(?:\.|[\pL\p{M}\x{27}\x{2019}\-]*\.?)\z/u', $w ) && ! preg_match( '/\A\p{Lu}{2,}\z/u', $w ) ) {
				++$big;
			} elseif ( 1 !== preg_match( '/\A(?:and|&|of|de|del|della|der|den|di|da|dos|du|la|le|van|von|ter|bin|al|el|y)\z/u', $w ) ) {
				return false;
			}
		}
		return $big >= 2 && count( $words ) <= 6 && 1 !== preg_match( self::WORK, $s );
	}

	/**
	 * Whom an item's phrase is for: { name, the phrase without it }, or null. "2 rugs $15 for Avery Example"; where the customer stands
	 * on the same line also without the "for": "2 rugs $15 Avery Example, avery@example.com".
	 */
	private static function for_whom( string $text, bool $beside ): ?array {
		$name = preg_match( '/\A(.*\S)\s+for\s+(\p{Lu}.*)\z/su', $text, $m ) ? array( trim( $m[2] ), trim( $m[1] ) ) : null;
		if ( ! $name && $beside ) {
			$m    = self::money_in( $text );
			$name = $m && '' !== $m['after'] && '' !== $m['before'] ? array( $m['after'], trim( substr( $text, 0, -strlen( $m['after'] ) ) ) ) : null;
		}
		if ( ! $name || ! self::is_name( $name[0] ) ) {
			return null;
		}
		$m = self::money_in( $name[1] );
		return preg_match( '/\pL/u', $m ? $m['words'] : $name[1] ) ? $name : null;   // "$40 for Example Paint" is an item
	}

	/**
	 * A line on which something follows a phone number or an email address is two: "701-555-0133. 2 lamps $41.30". It ends after
	 * them where a sentence does, or where a count begins.
	 */
	private static function after_contact( string $line ): array {
		$abroad = '(?<![\d\pL$.\-])\+[\d\s()\/\-]{7,22}\d';
		$short  = '(?:\A|,)\s*(?:\d[\s()\/\-]{0,2}){6,14}\d(?=\s*[.:]\s)';   // without its area code: only where the sentence ends after it
		$parts  = preg_split( '/(?:' . self::PHONE . '|' . self::MAIL . '|' . $abroad . '|' . $short . ')\K(?:\s*[.:]\s+(?=\S)|\s+(?=\d+(?:[.,]\d+)?\s+\pL))/iu', $line );
		return is_array( $parts ) ? $parts : array( $line );
	}

	/** A line's parts: apart at its commas, but not at one that stands between two digits ("1,200", "2,5"). */
	private static function parts( string $line ): array {
		return array_values( array_filter( array_map( 'trim', (array) preg_split( '/,(?!(?<=\d,)\d)/', $line ) ), 'strlen' ) );
	}

	/**
	 * The things on one part of a line that "and", "plus", "&" or "+" joins: each { text, price: '', 'all' or 'two' }.
	 *   lamp $40 and 2 rugs $15      two things: each has its price
	 *   2 rugs and 3 hooks           two things: each has a count, or is in the price list
	 *   supply and hang the lamp $40, door and frame $200      one thing: one price, and nothing says that there are two
	 *   2 rugs and a lamp $40        'two': for the lamp, or for all of it? Not guessed
	 *   2 rugs and a lamp $40 total  'all': one price for all of it
	 */
	private static function things( string $part, callable $is_item ): array {
		$part = (string) preg_replace( '/\A(?:(?:and|plus)\s+|[&+]\s*)(?=\S)/iu', '', $part );
		$cut  = preg_split( '/(\s+(?:and|plus|with)\s+|\s+[&+]\s*|(?<=\d)\s*\+\s*(?=[\pL\d]))(?=\S)/iu', $part, -1, PREG_SPLIT_DELIM_CAPTURE );
		$one  = array( array( 'text' => $part, 'price' => '' ) );
		if ( ! is_array( $cut ) || count( $cut ) < 3 ) {
			return $one;
		}
		$paid  = static function ( string $t ): bool { return null !== self::money_in( $t ); };
		$named = static function ( string $t ): bool { $m = self::money_in( $t ); return 1 === preg_match( '/\pL/u', (string) preg_replace( '/\A(?:between|from|about|around)\z/i', '', $m ? $m['words'] : $t ) ); };   // "between $40 and $60"
		$segs  = array( $cut[0] );
		$marks = array();
		for ( $i = 1; $i + 1 < count( $cut ); $i += 2 ) {
			$last  = count( $segs ) - 1;
			$apart = $named( $cut[ $i + 1 ] ) && $named( $segs[ $last ] ) && ( 'with' !== strtolower( trim( $cut[ $i ] ) ) || ( $paid( $segs[ $last ] ) && $paid( $cut[ $i + 1 ] ) ) );
			if ( $apart ) {
				$segs[]  = $cut[ $i + 1 ];
				$marks[] = $cut[ $i ];
			} else {
				$segs[ $last ] .= $cut[ $i ] . $cut[ $i + 1 ];   // "$15 and $20", "a door with a window"
			}
		}
		if ( 1 === count( $segs ) ) {
			return $one;
		}
		$ids   = array_map( static function ( string $t ) use ( $is_item ) { $m = self::money_in( $t ); return $is_item( $m ? $m['words'] : $t ); }, $segs );
		$m     = self::money_in( $part );
		$whole = $is_item( $m ? $m['words'] : $part );
		if ( $whole && ! in_array( $whole, $ids, true ) ) {
			return $one;   // the price list has "Door and frame"
		}
		$glue   = static function ( int $from, int $to ) use ( $segs, $marks ): string {
			$t = $segs[ $from ];
			for ( $k = $from + 1; $k <= $to; $k++ ) {
				$t .= $marks[ $k - 1 ] . $segs[ $k ];
			}
			return $t;
		};
		$counts = array_map( array( __CLASS__, 'is_counted' ), $segs );
		// Without a price: apart where something that is counted or in the price list follows something that is.
		$bare = static function ( int $from, int $to ) use ( $glue, $counts, $ids ): array {
			$out = array();
			for ( $k = $from + 1; $k <= $to; $k++ ) {
				if ( ( $counts[ $k ] || ( $ids[ $k ] && $ids[ $k ] !== $ids[ $k - 1 ] ) ) && ( $counts[ $k - 1 ] || $ids[ $k - 1 ] ) ) {
					$out[] = array( 'text' => $glue( $from, $k - 1 ), 'price' => '' );
					$from  = $k;
				}
			}
			$out[] = array( 'text' => $glue( $from, $to ), 'price' => '' );
			return $out;
		};
		$out  = array();
		$from = 0;
		$end  = count( $segs ) - 1;
		foreach ( $segs as $k => $seg ) {
			$m = self::money_in( $seg );
			if ( ! $m ) {
				continue;
			}
			$group = range( $from, $k );
			$known = array_filter( array_intersect_key( $ids, array_flip( $group ) ) );
			$many  = count( $known ) === count( $group ) && count( array_unique( $known, SORT_REGULAR ) ) === count( $group );   // each of them is something else that is sold
			$later = array_filter( array_slice( $counts, $from + 1, $k - $from ) );
			if ( 1 === count( $group ) ) {
				$out[] = array( 'text' => $seg, 'price' => '' );
			} elseif ( $m['all'] ) {
				$out[] = array( 'text' => $glue( $from, $k ), 'price' => 'all' );
			} elseif ( $m['each'] && ( $counts[ $k ] || $many ) ) {
				$out   = array_merge( $out, $bare( $from, $k - 1 ) );
				$out[] = array( 'text' => $seg, 'price' => '' );
			} elseif ( ( $later && ( $counts[ $from ] || $many ) ) || ( $counts[ $from ] && $ids[ $from ] && $ids[ $k ] !== $ids[ $from ] ) ) {
				$out[] = array( 'text' => $glue( $from, $k ), 'price' => 'two' );
			} else {
				$out[] = array( 'text' => $glue( $from, $k ), 'price' => $many ? 'all' : '' );
			}
			$from = $k + 1;
		}
		if ( 0 === $from ) {
			return $bare( 0, $end );
		}
		for ( $k = $from; $k <= $end; $k++ ) {   // behind the last price: "lamp $40 and 2 rugs", but "lamp $40 and the shade"
			if ( $counts[ $k ] || $ids[ $k ] ) {
				return array_merge( $out, $bare( $k, $end ) );
			}
			$out[ count( $out ) - 1 ]['text'] .= $marks[ $k - 1 ] . $segs[ $k ];
		}
		return $out;
	}

	/** Does it have a count, or begin with a size or an article, like a thing of its own: "2 rugs", "a lamp", "65 inch screen", "rugs x 2", "hang 2 rugs $15 each"? */
	private static function is_counted( string $text ): bool {
		$m = self::money_in( $text );
		if ( self::count_behind( $m ? $m['words'] : $text ) || ( $m && $m['each'] && self::count_inside( $m['words'], true, null ) ) ) {
			return true;
		}
		return 1 === preg_match( '/\A\s*(?:\d|' . self::WORD_COUNT . '\s|(?:an?|another)\s)/iu', $text );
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
	 *   inside  its quantity stands after another word: "hang 2 shelves $45 each"
	 *   one     'all': its price is for all it names; 'two': one price for two things, so there is no telling what one costs
	 *
	 * @param string $one What things() says of its price.
	 */
	public static function phrase( string $text, ?callable $is_item = null, ?callable $units = null, string $one = '' ): array {
		$text = trim( (string) preg_replace( '/\A\s*[*\x{2022}\x{00B7}]\s*|\A\s*-\s+(?=\pL|\d)/u', '', $text ) );   // a list's own mark
		$out  = array( 'text' => $text, 'words' => $text, 'qty' => 1.0, 'sized' => false, 'money' => false, 'price' => null, 'each' => false, 'off' => '', 'inside' => false, 'one' => $one );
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
		if ( '' !== $one ) {
			$out['price'] = 'two' === $one ? null : $out['price'];
			$out['each']  = false;
			return $out;
		}
		$n             = self::count_of( $out['words'], $m ? $m['unit'] : '', $is_item, $units, $out['money'], $out['each'] );
		$out['words']  = $n['words'];
		$out['qty']    = $n['qty'];
		$out['sized']  = $n['sized'];
		$out['inside'] = $n['inside'] ?? false;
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
		if ( '' === trim( $start ) ) {   // "$40 for materials", "$45 x 3 hooks"
			$rest = (string) preg_replace( array( '/\A\s*(?:worth\s+of|for|of|in)\s+/i', '/\A\s*(?:x|\x{D7})\s*(?=\d)/iu' ), '', $rest );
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
	 * @param string $by   What its typed price is for ("foot", "hour"), or ''.
	 * @param bool   $each Does its typed price say that it is for each one?
	 */
	private static function count_of( string $text, string $by, ?callable $is_item, ?callable $units, bool $money, bool $each = false ): array {
		$fig  = self::figure();
		$frac = '\d{1,3}(?:\s+|-)\d{1,2}\/\d{1,2}|\d{1,2}\/\d{1,2}|\d{0,3}\s?[\x{BC}-\x{BE}]';
		$one  = static function ( string $words, ?float $qty = 1.0, bool $sized = false ): array { return array( 'words' => trim( $words ), 'qty' => $qty, 'sized' => $sized ); };
		$size = static function ( string $words ) use ( $one ): array {   // there is one of a size, unless a count stands behind it: "24x36 frames (5)"
			$n = self::count_behind( $words );
			return $n ? $one( $n['words'], $n['qty'] ) : $one( $words, 1.0, true );
		};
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
			return $size( $text );
		}
		// a number and a measure: how many of an item that is sold by it, else a size
		if ( preg_match( '/\A(' . $frac . '|' . $fig . ')(?:\s*|-)(' . self::MEASURE . ')\s*(?:of\b\s*)?(.*)\z/isu', $text, $m ) && '' !== trim( $m[3] ) ) {
			$sold = $units ? (array) $units( $m[3] ) : array();
			return self::same_unit( $m[2], $sold ) ? $one( $m[3], self::value( $m[1] ) ) : $size( $text );
		}
		// a fraction counts before what is counted; before anything else it is a size ("5/8 board")
		if ( preg_match( '/\A(' . $frac . ')\s*(?:of\s+|(?=\pL))((?:an?\s+)?(\pL+).*)\z/isu', $text, $m ) ) {
			$half = self::value( $m[1] );
			$what = strtolower( $m[3] );
			if ( false === $half ) {
				return $one( $text );   // "24/7 labor"
			}
			$mine = $units ? (array) $units( $m[2] ) : array();
			return preg_match( '/\A(?:hours?|hrs?|days?|weeks?|months?)\z/', $what ) || in_array( $what, array_map( 'strtolower', $mine ), true ) ? $one( $m[2], $half ) : $size( $text );
		}
		if ( preg_match( '/\A(' . $fig . ')\s*(?:(?:x|\x{D7}|of)\s+|\s)(\S.*)\z/isu', $text, $m ) && preg_match( '/\pL/u', $m[2] ) ) {
			return $one( $m[2], self::quantity( $m[1] ) );
		}
		$n = self::count_behind( $text );
		if ( $n ) {
			return $one( $n['words'], $n['qty'] );
		}
		// "labor 3 hours", "ribbon 12 ft": at the end, in what the item is sold by
		if ( $units && preg_match( '/\A(\D*\pL\D*?)[\s:\-]+(' . $frac . '|' . $fig . ')\s*(' . self::MEASURE . '|\pL+\.?)\z/isu', $text, $m ) && self::same_unit( $m[3], (array) $units( $m[1] ) ) ) {
			$many = self::value( $m[2] );
			return $one( $m[1], false === $many ? null : $many );
		}
		$in   = $each || ! $money ? self::count_inside( $text, $each, $is_item ) : null;
		$text = $money ? (string) preg_replace( '/\Aan?\s+(?=\pL{2})/iu', '', $text ) : $text;   // "a lamp $40" is a lamp
		return $in ? $one( $in['words'], $in['qty'] ) + array( 'inside' => true ) : $one( $text );
	}

	/** A count at the end: "hooks x 3", "hooks (3)", but not "mirror 24 x 36": { words, qty }, or null. */
	private static function count_behind( string $text ): ?array {
		$fig = self::figure();
		if ( ( preg_match( '/\A(.*\pL.*?)\s*(?:\bx|\x{D7})\s*(' . $fig . ')\z/isu', $text, $m ) && ! preg_match( '/\d\s*' . self::MEASURE . '?\z/iu', $m[1] ) )
			|| ( preg_match( '/\A(.*\pL.*?)\s*\(\s*(' . $fig . ')\s*(?:x|pcs?\.?|ea\.?)?\s*\)\z/isu', $text, $m ) && ! preg_match( '/\A[\d\s.,x]+\z/i', $m[1] ) ) ) {
			return array( 'words' => $m[1], 'qty' => self::quantity( $m[2] ) );
		}
		return null;
	}

	/**
	 * A count after a first word: "hang 2 shelves $45 each", and without a price where the price list has what is counted ("hang 2
	 * shelves"). Only where it is the one number there, and no size and no room: { words, qty }, or null.
	 */
	private static function count_inside( string $text, bool $each, ?callable $is_item ): ?array {
		$plain = (string) preg_replace_callback( '/\d[\d.,\/]*(?:\s*' . self::MEASURE . ')?(?:\s*(?:x|\x{D7})\s*\d[\d.,\/]*(?:\s*' . self::MEASURE . ')?)+|\d[\d.,\/]*[\s\-]*' . self::MEASURE . '|[\pL\d.\-]*(?:\pL[\-.]?\d|\d\pL)[\pL\d.\-]*/iu', static function ( array $m ): string {
			return str_repeat( '_', strlen( $m[0] ) );
		}, $text );   // as long as it was: sizes and "B12" are no counts
		if ( 1 !== preg_match_all( '/(?<![\pL\d])(?:\d[\d.,\/]*|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)(?![\pL\d])/iu', $plain, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$at     = (int) $m[0][0][1];
		$typed  = (string) $m[0][0][0];
		$before = rtrim( substr( $text, 0, $at ) );
		$after  = ltrim( substr( $text, $at + strlen( $typed ) ) );
		if ( ! preg_match( '/\pL/u', $before ) || ! preg_match( '/\A(?:\pL{2}|_)/u', ltrim( substr( $plain, $at + strlen( $typed ) ) ) ) || preg_match( '/[#\-]\z/', $before ) || preg_match( self::LABEL, $before ) ) {
			return null;
		}
		$qty = self::WORDS[ strtolower( $typed ) ] ?? self::quantity( $typed );
		if ( null === $qty || $qty > self::MOST_INSIDE || floor( $qty ) !== (float) $qty || ( ! $each && ( ! $is_item || ! $is_item( $after ) || $is_item( $before ) ) ) ) {
			return null;
		}
		return array( 'words' => $before . ' ' . $after, 'qty' => (float) $qty );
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
			$c['name'] = trim( (string) preg_replace( self::SAYS_WHO, '', (string) array_shift( $parts ) ) );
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
