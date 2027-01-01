<?php
/**
 * ZEST_Any_Words - what somebody in a hurry types for a new estimate, made ready for the reader (ZEST_Typed_Estimate), so that
 * it always comes to something to look at. For whoever works alone: nobody else has to make sense of it, and what was read in
 * a hurry stands on the screen before anything is saved.
 *
 *   fix fence 200                                     a price without its sign, and that is said
 *   fix fence 200 dollars                             the sign as a word
 *   fix fence, $200 · fix fence [new line] $200       a price that stands by itself belongs to what stands before it
 *   2 screens for Riley at 14 Elm St $95 each          whom and where
 *   Mike 7015550133 fix fence $200                    ten digits in a row are a phone number
 *   fix fence $200, tax 8%                            a tax is a tax and no line
 *   Hi, can you come fix my fence? Thanks, Mike 701-555-0133      a customer's own message, pasted in: the work, the name, and
 *                                                     the number. What it costs is asked beside the line
 *
 * The words are English; anything else goes through as it was typed. PURE: nothing is looked up, kept or sent.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Any_Words {

	/** Below this, a number at the end of the words may as well be how many. */
	const LEAST = 10;
	/** What work begins with, also where a phone wrote each word with a capital letter: "Fix Fence" is nobody's name. */
	const DOES = '/\A(?:re)?(?:fix|repair|replace|install|hang|mount|paint|clean|build|remove|move|put|cut|mow|trim|wash|haul|patch|check|service|change|swap|set|add|make|deliver|do|tile|seal|caulk|unclog|assemble|screen|stain|sand|weld|wire|plumb|pour|dig|plant|prune|rake|sweep|tune|tow|sew|hem|print|design|write|edit|photograph|cook|bake|cater|drive|pick|drop|test|inspect|treat|spray|refinish|resurface|power|pressure|demo|frame|insulate|level|adjust|align|tighten|lubricate|grease|oil|sharpen|polish|detail|groom|walk|train|teach|tutor|organize|pack|unpack|load|unload)(?:s|ed|ing)?\b/iu';

	/** What stands before a number that is no price: a day, a time, a date. */
	const NO_PRICE = '/\b(?:by|on|in|before|until|till|since|after|under|over|aged?|to|about|around|between|january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sept?|oct|nov|dec)\.?\s*\z/iu';

	/** A word behind "for" that is no name: "lights for Christmas". */
	const NO_NAME = '/\A(?:christmas|easter|halloween|thanksgiving|(?:mon|tues|wednes|thurs|fri|satur|sun)day|january|february|march|april|may|june|july|august|september|october|november|december|kitchen|bathroom|bedroom|garage|basement|attic|office|living|dining|front|back|both|all|each|free|the|a|an|my|our|me|you|us|them|him|her)\z/iu';

	/**
	 * @return array{ text:string, name:string, street:string, city:string, state:string, zip:string, sure:bool, tax:?array, priced:string[], message:bool, rest:string[] }
	 *         text: for the reader; name, street and so on: the customer's, where the words say so; tax: { name, percent };
	 *         priced: what was given the sign of a price, as it was typed; message: these are a customer's own words; rest: what they
	 *         wrote beside the work
	 */
	public static function ready( string $typed ): array {
		$out  = array( 'text' => $typed, 'name' => '', 'street' => '', 'city' => '', 'state' => '', 'zip' => '', 'sure' => true, 'tax' => null, 'priced' => array(), 'message' => false, 'rest' => array() );
		$sign = self::sign();
		$at   = ZEST_Typed_Address::take( self::phone_numbers( $typed ) );   // first of all: a town between the work and its price is no work
		$text = $at['text'];
		unset( $at['text'] );
		$out  = array_merge( $out, $at );
		$text = (string) preg_replace_callback( '/(?<![\pL\d.@\-])(tv|hvac|led|pvc|usb)(s?)(?![\pL\d@]|\.\pL)/u', static function ( array $m ): string { return strtoupper( $m[1] ) . $m[2]; }, $text );   // "TV mount" on the paper, however it was typed
		$text = (string) preg_replace( '/(?:' . preg_quote( $sign, '/' ) . '\s*|(?<![\pL\d.,' . preg_quote( $sign, '/' ) . ']))(\d[\d.,]*)\s*(?:' . self::spoken( $sign ) . ')\b/iu', $sign . '$1', $text );
		$text = (string) preg_replace( '/(?<![\pL\d.,\/' . preg_quote( $sign, '/' ) . '])(\d[\d.,]*)(\s*\/\s*|\s+per\s+)(?=(?:visit|hour|hr|day|week|month|time|mow|foot|ft|sq|yard|yd|room|window|door|screen|panel|person|head|load|trip|piece|item)\b)/iu', $sign . '$1$2', $text );   // "60/visit"
		$text = (string) preg_replace_callback( '/(?<=\pL\s)(?<!\bat\s)(\d{2,4}(?:\.\d\d)?)(?=\s+(?:every\s+(?:other\s+)?(?:week|month|day|visit|time)|(?:a|per)\s+(?:week|month|day|visit|hour)|(?:bi-?)?(?:weekly|monthly))\b(?!\s+\pL+s\b))/iu', static function ( array $m ) use ( $sign ): string { return (float) $m[1] >= 15 ? $sign . $m[1] : $m[1]; }, $text );   // "mow lawn 45 every week"
		$text = (string) preg_replace( '/(?<=\pL)[ \t]+(\d{3}[\-.]\d{4})(?![\d\-])[ \t]*/u', ', $1, ', $text );   // a number without its area code between the words
		$text = (string) preg_replace( '/(' . preg_quote( $sign, '/' ) . '\s*\d[\d.,]*(?:\s*(?:each|ea|apiece|total))?)[.\s]+(?=' . ZEST_Typed_Estimate::PHONE . '(?!\d)|' . ZEST_Typed_Estimate::MAIL . ')/iu', '$1, ', $text );
		$text = ZEST_Customer_Words::read( $text, $out );
		if ( ! $out['message'] ) {
			$text = (string) preg_replace( '/(' . ZEST_Typed_Estimate::PHONE . ')[ \t]*[\-\x{2013}:][ \t]+/iu', '$1, ', $text );   // "701 555 0133 - Jo - replace the lock"
			$text = (string) preg_replace( '/(?<!\bmr)(?<!\bms)(?<!\bdr)(?<!\bst)(?<!\brd)(?<!\bno)(?<!\bsq)(?<!\bft)(?<!\bin)(?<!\bea)(?<!\bmrs)(?<!\bave)(?<!\bapt)(?<=[\pL\d]{2})\.(?:[ \t]+(?=\S)|[ \t]*$)/imu', ', ', $text );   // "Fence. 200. Mike."
		}
		$text = (string) preg_replace( '/(?<=[\pL\d])[ \t]+(?=' . ZEST_Typed_Estimate::PHONE . '[ \t]*(?:[,.]|$))/imu', ', ', $text );   // "... 850 Bob 701-555-0133"
		$rows = array();
		foreach ( (array) preg_split( '/[\r\n;]+/', $text ) as $line ) {
			$parts = array();
			$all   = array();
			foreach ( (array) preg_split( '/,(?!(?<=\d,)\d)/', (string) $line ) as $p ) {
				$p = self::tax( trim( (string) $p ), $out );
				$p = '' !== $p ? self::whose( $p, $out ) : '';
				if ( '' !== $p ) {
					$all[] = $p;
				}
			}
			$each = array();
			foreach ( $all as $i => $p ) {
				$each = array_merge( $each, self::apart( $p, isset( $all[ $i + 1 ] ) && self::only_a_price( (string) preg_replace( '/(?:\s*[+&]\s*|\s+(?:and|plus)\s+).*\z/isu', '', $all[ $i + 1 ] ) ) ) );
			}
			foreach ( $each as $p ) {
				if ( self::only_a_price( $p ) ) {
					$all = array_merge( array(), ...array_merge( $rows, array( $parts ) ) );
					if ( count( $all ) > 1 && preg_match( '/(?:total|altogether|for\s+(?:all|both|everything))\.?\z/iu', $p ) && ! array_filter( $all, static function ( string $x ): bool { return ! self::may_take( $x ) || null !== self::end_price( $x, self::sign() ); } ) ) {
						$rows  = array();   // "paint the hall, 2 coats, $900 total": one job at one price
						$parts = array( implode( ' - ', $all ) . ' ' . (string) preg_replace( '/\s*(?:total|altogether|for\s+(?:all|both|everything))\.?\z/iu', '', self::signed( $p, $sign ) ) );
						continue;
					}
					if ( $parts && self::may_take( $parts[ count( $parts ) - 1 ] ) ) {
						$parts[ count( $parts ) - 1 ] .= ' ' . self::signed( $p, $sign );
						continue;
					}
					$last = $rows ? count( $rows ) - 1 : -1;
					if ( ! $parts && $last >= 0 && $rows[ $last ] && self::may_take( $rows[ $last ][ count( $rows[ $last ] ) - 1 ] ) ) {
						$rows[ $last ][ count( $rows[ $last ] ) - 1 ] .= ' ' . self::signed( $p, $sign );
						continue;
					}
				}
				$parts[] = $p;
			}
			if ( $parts ) {
				$rows[] = $parts;
			}
		}
		if ( 2 === count( array_merge( array(), ...$rows ) ) && self::only_a_price( (string) end( $rows )[ count( end( $rows ) ) - 1 ] ) && 1 === preg_match( '/\A[^\d@]*\pL[^\d@]*\z/u', $rows[0][0] ) ) {
			$rows = array( array( $rows[0][0] . ' ' . self::signed( (string) end( $rows )[ count( end( $rows ) ) - 1 ], $sign ) ) );   // two things in all, words and a price: they belong together, whatever the words are
		}
		if ( 1 === count( $rows ) && 1 === count( $rows[0] ) && self::only_a_price( $rows[0][0] ) ) {
			$rows[0][0] = self::signed( $rows[0][0], $sign );   // "200" and nothing else
		}
		$rows = self::beside_a_number( $rows, $out );
		foreach ( $rows as $r => $parts ) {
			foreach ( $parts as $k => $p ) {
				$with = self::end_price( $p, $sign );
				if ( null !== $with ) {
					$out['priced'][]  = $p;
					$rows[ $r ][ $k ] = $with;
				}
			}
			$rows[ $r ] = implode( ', ', $rows[ $r ] );
		}
		$out['text'] = implode( "\n", $rows );
		return $out;
	}

	/**
	 * The work in words that nothing was priced or found in: each a line that still needs its price. Never none: what says nothing
	 * at all gives one empty line to fill in.
	 *
	 * @param string $text What ready() gave.
	 * @return string[]
	 */
	public static function work( string $text, string $name = '' ): array {
		$out = array();
		foreach ( (array) preg_split( '/[\r\n;]+|,(?!(?<=\d,)\d)/', $text ) as $p ) {
			$p = (string) preg_replace( '/' . ZEST_Typed_Estimate::MAIL . '|' . ZEST_Typed_Estimate::PHONE . '/iu', ' ', (string) $p );
			$p = trim( (string) preg_replace( '/\s+/u', ' ', $p ), " \t,.;:!?-" );
			if ( '' === $p || 1 !== preg_match( '/\pL/u', $p ) || ( ZEST_Typed_Estimate::reads_like_a_name( $p ) && ! self::is_work( $p ) ) || ( '' !== $name && 0 === strcasecmp( $p, $name ) ) || 1 === preg_match( '/\A\pL{2}\s+\d{5}(?:-\d{4})?\z/u', $p ) ) {
				continue;
			}
			$out[] = $p;
		}
		return $out ? $out : array( '' );
	}

	/** Is it plainly something to do? */
	public static function is_work( string $p ): bool {
		return 1 === preg_match( self::DOES, trim( $p ) ) || 1 === preg_match( ZEST_Typed_Estimate::WORK, $p );
	}

	/** Could these words be the customer's name, typed any way ("mike", "Riley Reed")? One or two of them, no number, and nothing to do. */
	public static function may_be_a_name( string $p ): bool {
		return 1 === preg_match( '/\A\pL[\pL.\'\x{2019}\-]+(?:\s+\pL[\pL.\'\x{2019}\-]*){0,2}\z/u', trim( $p ) ) && ! self::is_work( $p ) && 1 !== preg_match( self::NO_NAME, trim( $p ) );
	}

	/** The sign money is written with here. */
	public static function sign(): string {
		$s = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'sign' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '$';
		return '' !== $s ? $s : '$';
	}

	/** What the sign is called. "Pounds" is a weight as well: nobody's price is made of it. */
	private static function spoken( string $sign ): string {
		return "\u{20AC}" === $sign ? 'euros?|eur' : ( "\u{00A3}" === $sign ? 'quid|gbp' : 'dollars?|bucks?|usd' );
	}

	/** Ten digits in a row: a phone number as it is written where numbers have ten. */
	private static function phone_numbers( string $s ): string {
		if ( '$' !== self::sign() ) {
			return $s;
		}
		return (string) preg_replace( '/(?<![\pL\d.,$#@\-])(?:\+?1[\s\-.]?)?([2-9]\d{2})(\d{3})(\d{4})(?![\pL\d@]|[.,]\d)/u', '$1-$2-$3', $s );
	}

	/** "mow the lawn 45 / sam / 701 555 0133": one word or two right before a number or an address, beside work with a price, is who it is for. */
	private static function beside_a_number( array $rows, array &$out ): array {
		if ( '' !== $out['name'] ) {
			return $rows;
		}
		$all = array();
		foreach ( $rows as $r => $parts ) {
			foreach ( $parts as $k => $p ) {
				$all[] = array( $r, $k, $p );
			}
		}
		if ( ! array_filter( $all, static function ( array $x ): bool { return self::has_price( $x[2] ); } ) ) {
			return $rows;
		}
		foreach ( $all as $i => $x ) {
			$next = $all[ $i + 1 ][2] ?? '';
			if ( self::may_be_a_name( $x[2] ) && '' !== $next && ( ZEST_Typed_Estimate::is_phone( $next ) || 1 === preg_match( '/\A' . ZEST_Typed_Estimate::MAIL . '\z/u', $next ) ) ) {
				$out['name'] = $x[2];
				unset( $rows[ $x[0] ][ $x[1] ] );
				$rows[ $x[0] ] = array_values( $rows[ $x[0] ] );
				return array_values( array_filter( $rows ) );
			}
		}
		return $rows;
	}

	/**
	 * "replace toilet 250 and faucet 90 each + trap $30" is three things, each with its price: read as one it would cost what the
	 * last of them costs. What has no price goes with what stands behind it ("mow and edge 150"). Where the last has none, all of it
	 * is one thing at one price ("fix the fence 200 and paint it"), unless its price is the next part ($more).
	 *
	 * @return string[]
	 */
	private static function apart( string $p, bool $more ): array {
		$out  = array();
		$open = '';
		foreach ( (array) preg_split( '/(\s*[+&]\s*|\s+(?:and|plus)\s+)/iu', $p, -1, PREG_SPLIT_DELIM_CAPTURE ) as $k => $seg ) {
			if ( 1 === $k % 2 ) {
				$open .= '' !== $open ? $seg : '';
				continue;
			}
			$open .= $seg;
			if ( self::has_price( $open ) ) {
				$out[] = trim( $open );
				$open  = '';
			}
		}
		if ( '' !== trim( $open ) ) {
			if ( ! $out || ! $more || ! self::may_take( trim( $open ) ) ) {
				return array( $p );
			}
			$out[] = trim( $open );
		}
		return $out;
	}

	/** Does a price end these words, with its sign or without? */
	private static function has_price( string $p ): bool {
		$sign = preg_quote( self::sign(), '/' );
		return self::only_a_price( $p ) || null !== self::end_price( $p, self::sign() )
			|| 1 === preg_match( '/\pL.*(?:' . $sign . '\s*\d[\d.,]*|\d[\d.,]*\s*' . $sign . ')\s*(?:each|ea\.?|apiece|total|(?:\/|per\s)\s*\pL+)?\z/isu', trim( $p ) );
	}

	/**
	 * zest_parse_input, before the codes are cut (ZDZ_Sealed): "fix the gate 200" names a price, "gate 2000" alone may be what opens
	 * one. A number gets its sign where it ends words that name work, or anything but the gate itself. Never where a code is spoken of,
	 * nor one that no price looks like.
	 */
	public static function gates( $text ) {
		if ( ! is_string( $text ) || ! class_exists( 'ZEST_Sheet' ) || ! ZEST_Sheet::alone()
			|| 1 !== preg_match( '/\b(?:gates?|locks?|door|lock\s?box|key\s?(?:pad|box|safe)|alarm|garage|pool|intercom|buzzer|call\s?box|padlock|entry|entrance|access|community)\b/iu', $text )
			|| 1 === preg_match( '/\b(?:codes?|pins?|combos?|combinations?|passcodes?|enter|dial|punch|press)\b|#\s*\d/iu', $text ) ) {
			return $text;
		}
		$sign = self::sign();
		$at   = ZEST_Typed_Address::take( $text );
		$no   = array( $at['zip'], (string) strtok( $at['street'], ' ' ) );   // "..., Fargo, ND 58102" ends with no price, and "at 300 Main St" has none
		$bits = (array) preg_split( '/([\r\n;]+|,(?!(?<=\d,)\d{3}\b)|\s*[+&]\s*|\s+(?:and|plus)\s+|(?<=[\pL\d])\.(?=\s|\z))/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$work = false;
		foreach ( $bits as $k => $bit ) {
			if ( 1 === $k % 2 ) {
				continue;
			}
			$price = static function ( string $n ) use ( $no ): bool {
				if ( in_array( $n, $no, true ) ) {
					return false;
				}
				$v = ZEST_Typed_Estimate::amount( $n );
				return null !== $v && $v >= self::LEAST && '0' !== $n[0] && ( $v < 1000 || 0.0 === fmod( $v, 5.0 ) );
			};
			if ( preg_match( '/\A(\s*\pL[^\d]*\pL)\s+(\d[\d.,]*)(\s+(?:for\s+)?\pL[\pL\'\-]+\s*(?:\z|\d.*))\z/su', $bit, $m ) && 1 === preg_match( self::DOES, trim( $bit ) ) && $price( rtrim( $m[2], '.,' ) ) && (float) ZEST_Typed_Estimate::amount( rtrim( $m[2], '.,' ) ) >= 5 * self::LEAST && 1 !== preg_match( self::NO_PRICE, $m[1] ) && 1 !== preg_match( '/\A\s+' . ZEST_Typed_Estimate::MEASURE . '/iu', $m[3] ) ) {
				$bits[ $k ] = $m[1] . ' ' . $sign . $m[2] . $m[3];   // "fix gate 200 mike 14 elm st"
				$work       = false;
			} elseif ( preg_match( '/\A(.*\pL)(\s*[:\-=]?\s*)(\d[\d.,]*)((?:\s*(?:each|ea|apiece|total|dollars?|bucks?)|\s+for\s+\p{Lu}[\pL .]*)?\s*)\z/su', $bit, $m ) ) {
				$only = '/\A\s*(?:(?:the|a|an|front|back|side|rear|main|pool|community|garage|entry|entrance|access|alley|yard|white|black|north|south|east|west)\s+)*(?:gates?|locks?|door|lock\s?box|key\s?(?:pad|box|safe)|alarm|garage|pool|intercom|buzzer|call\s?box|padlock|entry|entrance|access|community)\s*(?:is|at|on|by)?\s*\z/iu';
				if ( $price( rtrim( $m[3], '.,' ) ) && '' !== $m[2] && 1 !== preg_match( $only, $m[1] ) && 1 !== preg_match( '/\d\s*(?:x|\x{D7}|by)\z/iu', $m[1] ) && 1 !== preg_match( ZEST_Typed_Estimate::LABEL, $m[1] ) && 1 !== preg_match( self::NO_PRICE, $m[1] ) && 1 !== preg_match( '/' . preg_quote( $sign, '/' ) . '/u', $m[1] ) ) {
					$bits[ $k ] = $m[1] . ' ' . $sign . $m[3] . $m[4];
				}
				$work = false;
			} elseif ( $work && preg_match( '/\A(\s*)(\d[\d.,]*)((?:\s*(?:each|ea|apiece|total|dollars?|bucks?)|\s+for\s+\p{Lu}[\pL .]*)?\s*)\z/su', $bit, $m ) && $price( rtrim( $m[2], '.,' ) ) ) {
				$bits[ $k ] = $m[1] . $sign . $m[2] . $m[3];   // "fix the gate, 200"
				$work       = false;
			} else {
				$work = '' !== trim( $bit ) ? 1 === preg_match( self::DOES, trim( $bit ) ) : $work;
			}
		}
		return implode( '', $bits );
	}

	/** "tax 8%", "plus 8.25% sales tax": taken out of the words, and said apart. */
	private static function tax( string $p, array &$out ): string {
		$kind = '(?:(?:sales|use|state|local|city|county)\s+)?(?:tax(?:es)?|vat|gst|hst)';
		$n    = '(\d{1,2}(?:\.\d{1,4})?)\s*%';
		if ( preg_match( '/(?:\s*(?:\+|\bplus\b|\band\b|\bwith\b))?\s*(?:\b(' . $kind . ')\s*(?:of|at|is|:|=)?\s*\(?' . $n . '\)?|' . $n . '\s*(' . $kind . ')\b)\s*\z/iu', $p, $m ) ) {
			$percent = (float) ( '' !== ( $m[2] ?? '' ) ? $m[2] : $m[3] );
			$name    = strtolower( '' !== ( $m[1] ?? '' ) ? $m[1] : $m[4] );
			if ( $percent > 0 && $percent <= 30 ) {
				$out['tax'] = array( 'name' => in_array( $name, array( 'vat', 'gst', 'hst' ), true ) ? strtoupper( $name ) : ( in_array( $name, array( 'tax', 'taxes' ), true ) ? 'Sales tax' : ucfirst( $name ) ), 'percent' => $percent );
				return trim( substr( $p, 0, -strlen( $m[0] ) ) );
			}
		}
		return $p;
	}

	/** "... for Riley at 14 Elm St $95 each": the name and the street go to the customer, and out of the words. */
	private static function whose( string $p, array &$out ): string {
		$who = '(?:(?:Mr|Mrs|Ms|Miss|Dr)\.?\s+)?\p{Lu}\p{Ll}[\pL\'\-]*(?:\s+\p{Lu}\p{Ll}[\pL\'\-]*)?';
		$end = '(?=\s*(?:\z|' . preg_quote( self::sign(), '/' ) . '|@|\d[\d.,]*\s*(?:each|ea\b|\z)))';
		// "Quote for Pat Example: repaint the bedroom", "Pat wants a new fence"
		if ( '' === $out['name'] && ( preg_match( '/\A(?:(?:quote|estimate|bid|price|invoice|job|work)\s+)?for\s+(' . $who . ')\s*[:\-]\s*(?=\S)/u', lcfirst( $p ), $m ) || preg_match( '/\A(' . $who . ')\s+(?:wants|needs|would\s+like|asked\s+for|is\s+asking\s+for)\s+(?:(?:me|us)\s+)?(?:to\s+(?:have\s+)?)?(?:an?\s+|the\s+)?(?=\S)/u', $p, $m ) ) && ! self::is_work( $m[1] ) && 1 !== preg_match( self::NO_NAME, $m[1] ) ) {
			$out['name'] = $m[1];
			$p           = substr( $p, strlen( $m[0] ) );
		} elseif ( '' === $out['name'] && preg_match( '/\A(' . $who . ')\s*(?:[:\x{2013}]|\s-)\s+(.+)\z/su', $p, $m ) && self::may_be_a_name( $m[1] ) && ( 1 === preg_match( self::DOES, $m[2] ) || null !== self::end_price( $m[2], self::sign() ) ) ) {
			$out['name'] = $m[1];   // "Jo - replace the lock 95"
			$p           = $m[2];
		}
		if ( '' === $out['street'] && preg_match( '/\s+at\s+(\d[\d\-\/]*\pL?\s+(?:\pL[\pL.\'\-]*\s+){1,4}?' . ZEST_Typed_Estimate::STREET . '\b\.?(?:\s+(?:unit|apt|suite|ste|#)\.?\s*[\pL\d\-]+)?)' . $end . '/iu', $p, $m, PREG_OFFSET_CAPTURE ) ) {
			$out['street'] = trim( $m[1][0] );
			$p             = trim( substr( $p, 0, (int) $m[0][1] ) . ' ' . substr( $p, (int) $m[0][1] + strlen( $m[0][0] ) ) );
		}
		if ( '' === $out['name'] && preg_match( '/(?<=\S)\s+for\s+(' . $who . ')' . $end . '/u', $p, $m, PREG_OFFSET_CAPTURE ) && 1 !== preg_match( self::NO_NAME, $m[1][0] )
			&& ( 1 === preg_match( '/\pL/u', substr( $p, 0, (int) $m[0][1] ) ) || self::only_a_price( substr( $p, 0, (int) $m[0][1] ) ) ) ) {
			$out['name'] = $m[1][0];
			$p           = trim( substr( $p, 0, (int) $m[0][1] ) . ' ' . substr( $p, (int) $m[0][1] + strlen( $m[0][0] ) ) );
		}
		// "deck stain 850 Bob": a name behind the price
		if ( '' === $out['name'] && preg_match( '/\A(.*\pL.*\s(?:' . preg_quote( self::sign(), '/' ) . '\s*)?\d[\d.,]*)\s+(?:[\-\x{2013}]\s*)?(' . $who . ')\z/su', $p, $m ) && self::may_be_a_name( $m[2] ) && ( null !== self::end_price( $m[1], self::sign() ) || 1 === preg_match( '/' . preg_quote( self::sign(), '/' ) . '\s*\d[\d.,]*\z/u', $m[1] ) ) ) {
			$out['name'] = $m[2];
			$p           = $m[1];
		}
		return $p;
	}

	/** Nothing but a price: "$95 each", "200", "$200 total". */
	private static function only_a_price( string $p ): bool {
		return 1 === preg_match( '/\A(?:(?:for|at|@|=|:)\s*)?(' . preg_quote( self::sign(), '/' ) . ')?\s*(\d[\d.,]*)\s*(?:each|ea\.?|apiece|total|altogether|for\s+(?:all|both|everything))?\.?\z/iu', $p, $m )
			&& ( '' !== $m[1] || ( (float) ZEST_Typed_Estimate::amount( $m[2] ) >= self::LEAST && ! ZEST_Typed_Estimate::is_phone( $m[2] ) ) );
	}

	/** May a price be put behind these words? Not where one stands already, nor behind an address, a number or a name. */
	private static function may_take( string $p ): bool {
		return 1 === preg_match( '/\pL{2}/u', $p ) && 1 !== preg_match( '/' . preg_quote( self::sign(), '/' ) . '\s*\d|\d\s*' . preg_quote( self::sign(), '/' ) . '|@|\d{3}[\s.\-]\d{4}/u', $p )
			&& ( self::is_work( $p ) || ! ZEST_Typed_Estimate::reads_like_a_name( $p ) ) && 1 !== preg_match( '/\A\d[\d\-\/]*\pL?\s+.*\b' . ZEST_Typed_Estimate::STREET . '\.?\z/iu', $p );
	}

	private static function signed( string $p, string $sign ): string {
		return false !== strpos( $p, $sign ) ? $p : (string) preg_replace( '/\d/', $sign . '$0', $p, 1 );
	}

	/** "fix fence 200" with its sign, or null: where the number may be something else, it stays a number. */
	private static function end_price( string $p, string $sign ): ?string {
		if ( self::may_take( $p ) && preg_match( '/\A(\d[\d.,]*)\s+(\pL.*[^\d\s])\z/su', $p, $m ) && 1 === preg_match( self::DOES, $m[2] ) && (float) ZEST_Typed_Estimate::amount( $m[1] ) >= 2 * self::LEAST ) {
			return $sign . $m[1] . ' ' . $m[2];   // "200 fix fence": nobody fixes two hundred of them
		}
		if ( self::may_take( $p ) && preg_match( '/\A([^\d]*\pL)\s+(\d[\d.,]*)(\s+(?:and|plus|with)\s+[^\d]+)\z/su', $p, $m ) && (float) ZEST_Typed_Estimate::amount( $m[2] ) >= 2 * self::LEAST && 1 !== preg_match( ZEST_Typed_Estimate::LABEL, $m[1] ) && 1 !== preg_match( self::NO_PRICE, $m[1] ) ) {
			return $m[1] . $m[3] . ' ' . $sign . $m[2];   // "fix the fence 200 and paint it"
		}
		if ( ! self::may_take( $p ) || 1 !== preg_match( '/\A(.*\pL.*?)(\s*[\-:=]?\s*)(\d[\d.,]*)(\s*(?:each|ea\.?|apiece|total|for\s+(?:all|both|everything)))?[.,]?\z/isu', $p, $m ) ) {
			return null;
		}
		$n = ZEST_Typed_Estimate::amount( $m[3] );
		if ( preg_match( '/(?<![\pL\d.,x\/\-])\d{3,}(?![\d\pL\/\-])(?!\s*' . ZEST_Typed_Estimate::MEASURE . ')/iu', $m[1] ) ) {
			return null;   // "1500 down 500": two sums, and no telling which one it costs
		}
		if ( null === $n || ( $n < self::LEAST && 1 !== preg_match( '/\A\s*(?:each|ea|apiece)/iu', $m[4] ?? '' ) ) || ZEST_Typed_Estimate::is_phone( $m[3] ) || '' === $m[2]
			|| 1 === preg_match( ZEST_Typed_Estimate::LABEL, $m[1] ) || 1 === preg_match( self::NO_PRICE, $m[1] ) || ( $n < 13 && 1 === preg_match( '/\bat\z/iu', $m[1] ) ) || 1 === preg_match( '/#\s*\z/u', $m[1] ) || ( $n >= 1000 && 1 === preg_match( '/\b(?:' . ZEST_Typed_Address::STATES . ')\z/u', $m[1] ) ) || 1 === preg_match( '/\d\s*(?:x|\x{D7})\s*\z/iu', $m[1] . $m[2] ) || 1 === preg_match( '/\b(?:x|\x{D7})\z/iu', $m[1] ) ) {
			return null;
		}
		return $m[1] . ' ' . $sign . rtrim( $m[3], '.,' ) . ( $m[4] ?? '' );
	}

	/** "riley reed" as it is written on a paper; whoever typed one capital letter knows how it is written. */
	public static function as_a_name( string $s ): string {
		return 1 === preg_match( '/\p{Lu}|\d/u', $s ) ? $s : self::capital( $s );
	}

	public static function capital( string $s ): string {
		return function_exists( 'mb_convert_case' ) ? mb_convert_case( $s, MB_CASE_TITLE, 'UTF-8' ) : ucwords( $s );
	}
}
