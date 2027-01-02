<?php
/**
 * ZEST_Any_Words - what somebody in a hurry types for a new estimate, made ready for the reader (ZEST_Typed_Estimate), so that
 * it always comes to something to look at. For whoever works alone: nobody else has to make sense of it, and what was read in
 * a hurry stands on the screen before anything is saved.
 *
 *   fix fence 200                                     a price without its sign, and that is said
 *   fix fence 200 dollars                             the sign as a word
 *   fix fence, $200 · fix fence [new line] $200       a price that stands by itself belongs to what stands before it
 *   2 lamps for Riley at 14 Elm St $95 each            whom and where
 *   Mike 7015550133 fix fence $200                    ten digits in a row are a phone number
 *   Riley Reed fix the fence 200                      as it is said to a phone: whose it is stands right before the work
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
	const DOES = '/\A(?:re)?(?:fix|repair|replace|install|hang|mount|paint|clean|build|remove|move|put|cut|mow|trim|wash|haul|patch|check|service|change|swap|set|add|make|deliver|do|tile|seal|caulk|unclog|assemble|screen|stain|sand|weld|wire|plumb|pour|dig|plant|prune|rake|sweep|tune|tow|sew|hem|print|design|write|edit|photograph|cook|bake|cater|drive|pick|drop|test|inspect|treat|spray|refinish|resurface|power|pressure|demo|frame|insulate|level|adjust|align|tighten|lubricate|grease|oil|sharpen|polish|detail|groom|walk|train|teach|tutor|organize|pack|unpack|load|unload|lay|snake|tear|rip|strip|scrape|flush|winterize|vacuum|shampoo|diagnose|troubleshoot|rekey|regrout|take(?=\s+(?:down|out|off|apart|away|up)\b))(?:s|ed|ing)?\b/iu';

	/** What stands before a number that is no price: a day, a time, a date. */
	const NO_PRICE = '/\b(?:by|on|in|before|until|till|since|after|under|over|aged?|to|about|around|between|january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sept?|oct|nov|dec)\.?\s*\z/iu';

	/** First names that are a thing where work follows right behind them: "art hang 50", "ivy trim 80", "April clean up 90". */
	const THINGS = '/\A(?:art|rose|ivy|holly|heather|amber|crystal|mercedes|lincoln|king|queen|iris|lily|violet|daisy|fern|rosemary|laurel|myrtle|hazel|ginger|basil|sage|willow|olive|ebony|scarlet|coral|jade|ruby|pearl|garnet|opal|sterling|mason|lane|cliff|glen|brook|april|june|august|porsche|kia|royce|harley|sandy|stormy|marina|viola|roman|dawn)\z/iu';

	/** A word behind "for" that is no name: "lights for Christmas". */
	const NO_NAME = '/\A(?:christmas|easter|halloween|thanksgiving|(?:mon|tues|wednes|thurs|fri|satur|sun)day|january|february|march|april|may|june|july|august|september|october|november|december|kitchen|bathroom|bedroom|garage|basement|attic|office|living|dining|front|back|both|all|each|free|the|a|an|my|our|me|you|us|them|him|her)\z/iu';

	/**
	 * @return array{ text:string, name:string, street:string, city:string, state:string, zip:string, sure:bool, tax:?array, off:float, deposit:?array, total:float, at:string[], rate:array<string,string>, priced:string[], message:bool, rest:string[] }
	 *         text: for the reader; name, street and so on: the customer's, where the words say so; tax: { name, percent }, percent 0: nobody
	 *         said how much; off: a percentage that comes off; deposit: { amount } or { percent } (ZEST_Typed_Sums); total: what they typed
	 *         that all of it comes to; at: where a price was read as the one of each ("hang 3 doors at 85"); rate: where nobody said how
	 *         many a price by the hour or the foot is for ("labor 60/hr"), the line in small letters and what to ask for ("hours");
	 *         priced: what was given the sign of a price, as it was typed, where the number could be what a place is called; message: these are a customer's own words; rest: what they
	 *         wrote beside the work
	 */
	public static function ready( string $typed ): array {
		$out  = array( 'text' => $typed, 'name' => '', 'street' => '', 'city' => '', 'state' => '', 'zip' => '', 'sure' => true, 'tax' => null, 'off' => 0.0, 'deposit' => null, 'total' => 0.0, 'at' => array(), 'rate' => array(), 'priced' => array(), 'message' => false, 'rest' => array() );
		$sign = self::sign();
		$text = self::as_a_list( self::phone_numbers( self::in_digits( self::without_codes( self::plain( $typed ) ) ) ) );
		$text = (string) preg_replace( '/(?<![\pL\d.,' . preg_quote( $sign, '/' ) . '])(\d[\d.,]*)' . preg_quote( $sign, '/' ) . '(?=[\s,;.]|\z)/u', $sign . '$1', $text );   // "200$ Riley"
		$text = (string) preg_replace( '/[ \t,]+(?:and[ \t]+|so[ \t]+)?(?:it|that|this)(?:[\'\x{2019}]?(?:s|ll)|[ \t]+(?:is|will|would))?[ \t]+(?:going[ \t]+to[ \t]+|gonna[ \t]+)?(?:be|cost|run)(?:[ \t]+(?:him|her|them|you))?(?:[ \t]+(?:about|around))?[ \t]+(?=(?:' . preg_quote( $sign, '/' ) . '[ \t]*)?\d)/iu', ' ', $text );   // "fix the gate for Riley Reed it's going to be 200"
		$of   = self::a_pair( $text ) ?? ZEST_Typed_Whose::set_apart( $text ) ?? self::before_a_street( $text );
		if ( $of ) {
			list( $out['name'], $text ) = $of;
		}
		$at   = ZEST_Typed_Address::take( $text, 0, '' !== $out['name'] );   // first of all: a town between the work and its price is no work
		$who  = '' === $out['name'] ? ZEST_Typed_Whose::apart( ZEST_Typed_Whose::front( $text, $at['street'] ), $at['text'] ) : null;
		$text = $who ? $who[1] : $at['text'];
		unset( $at['text'] );
		$out  = array_merge( $out, $at, $who ? array( 'name' => $who[0] ) : array() );
		$text = (string) preg_replace_callback( '/(?<![\pL\d.@\-])(tv|hvac|led|pvc|usb)(s?)(?![\pL\d@]|\.\pL)/u', static function ( array $m ): string { return strtoupper( $m[1] ) . $m[2]; }, $text );   // "TV mount" on the paper, however it was typed
		$text = (string) preg_replace( '/(?:' . preg_quote( $sign, '/' ) . '\s*|(?<![\pL\d.,' . preg_quote( $sign, '/' ) . ']))(\d[\d.,]*)\s*(?:' . self::spoken( $sign ) . ')\b/iu', $sign . '$1', $text );
		$text = (string) preg_replace( '/(?<![\pL\d.,\/' . preg_quote( $sign, '/' ) . '])(\d[\d.,]*)(\s*\/\s*|\s+per\s+)(?=(?:visit|hour|hr|day|week|wk|month|mo|year|yr|time|mow|cut|foot|ft|sq|yard|yd|room|window|door|screen|panel|person|head|load|trip|piece|item)\b)/iu', $sign . '$1$2', $text );   // "60/visit"
		$text = self::only_a_word( $text );
		$text = (string) preg_replace( '/\beach(?=\s+(?:other\s+)?(?:week|month|day|visit|time)\b)/iu', 'every', $text );   // "120 each week" is no price for each one
		$text = (string) preg_replace_callback( '/(?<=\pL\s)(?<!\bat\s)(\d{2,4}(?:\.\d\d)?)(?=\s+(?:every\s+(?:(?:other|two|three|\d)\s+)?(?:week|month|day|visit|time)s?|(?:a|per)\s+(?:week|month|day|visit|hour)|(?:bi-?)?(?:weekly|monthly))\b(?!\s+\pL+s\b))/iu', static function ( array $m ) use ( $sign ): string { return (float) $m[1] >= 15 ? $sign . $m[1] : $m[1]; }, $text );   // "mow lawn 45 every week"
		$text = (string) preg_replace( '/(?<=\pL)[ \t]+(\d{3}[\-.]\d{4})(?![\d\-])[ \t]*/u', ', $1, ', $text );   // a number without its area code between the words
		$text = (string) preg_replace( '/(' . preg_quote( $sign, '/' ) . '\s*\d[\d.,]*(?:\s*(?:each|ea|apiece|total))?)[.\s]+(?=' . ZEST_Typed_Estimate::PHONE . '(?!\d)|' . ZEST_Typed_Estimate::MAIL . ')/iu', '$1, ', $text );
		$text = self::a_price_ends( $text );
		$text = ZEST_Customer_Words::read( $text, $out );
		if ( ! $out['message'] ) {
			$text = self::said_what( $text );
			$text = (string) preg_replace( '/(' . ZEST_Typed_Estimate::PHONE . ')[ \t]*[\-\x{2013}:][ \t]+/iu', '$1, ', $text );   // "701 555 0133 - Jo - replace the lock"
			$text = (string) preg_replace( '/((?:\A|[\r\n,;]|(?<=\pL))[ \t]*)(' . ZEST_Typed_Estimate::PHONE . ')[ \t]+(?=\pL{2}|\d{1,3}(?:[.,]\d+)?[ \t]+\pL{2}|' . preg_quote( $sign, '/' ) . '|\d[\d.,]*[ \t]+(?:for|in)[ \t])/iu', '$1$2, ', $text );   // "Pat 701 555 0133 fix the sink 90", "... 7 hooks 12 each"
			$text = (string) preg_replace( '/(?<=\pL)[ \t]+(?=' . ZEST_Typed_Estimate::PHONE . '[ \t]*,)/iu', ', ', $text );
			$text = (string) preg_replace( '/(?<![\pL\d.@\-])(' . ZEST_Typed_Estimate::MAIL . ')(?:[ \t]*[\-\x{2013}:])?[ \t]+(?=[\pL\d' . preg_quote( $sign, '/' ) . '])/iu', '$1, ', $text );   // and the same for an email address
			$text = (string) preg_replace( '/(?<=[\pL\d])(?<!\bemail)(?<!\bmail)(?<!\bat)(?<!\bto)[ \t]+(?=' . ZEST_Typed_Estimate::MAIL . '[ \t]*(?:,|$))/imu', ', ', $text );
			$text = (string) preg_replace( '/(?<=[\pL\d])[ \t]+(?=' . ZEST_Typed_Estimate::PHONE . '[ \t]*$)/imu', ', ', $text );   // "... paint the gate 90 Riley Reed 701 555 0133"
			$head = (string) ( preg_split( '/[\r\n;]|,(?!(?<=\d,)\d)/', $text, 2 )[0] ?? '' );
			$of   = '' === $out['name'] ? self::before_the_work( trim( $head ) ) : null;
			if ( $of ) {
				$out['name'] = $of[0];
				$text        = $of[1] . substr( $text, strlen( $head ) );
			}
			$of = '' === $out['name'] ? ( ZEST_Typed_Whose::before_their_number( $text ) ?? self::behind_the_work( $text ) ) : null;
			if ( $of ) {
				list( $out['name'], $text ) = $of;
				$text                       = self::only_a_word( $text );
			}
			if ( '' !== $out['name'] . $out['street'] || 1 === preg_match( '/' . ZEST_Typed_Estimate::PHONE . '|' . ZEST_Typed_Estimate::MAIL . '/iu', $text ) ) {   // "Riley Reed 14 Elm St Fargo wants the fence painted 300"
				$text = (string) preg_replace( '/(?:\A|(?<=[,\r\n]))[\s,]*(?:(?:he|she|they)\s+)?(?:needs|wants|would\s+like|asked\s+for|asks\s+for|is\s+asking\s+for)\s+(?:(?:me|us)\s+)?(?:to\s+(?:have\s+)?)?(?:an?\s+|the\s+|some\s+)?(?=\pL|\d)/iu', ' ', $text );
				$text = ltrim( $text );
			}
			$of = '' === $out['name'] ? self::before_a_measure( $text ) : null;
			if ( $of ) {
				list( $out['name'], $text ) = $of;
			}
			$text = ZEST_Typed_Sums::take( self::so_many( self::a_price_ends( self::where_it_is( $text ) ) ), $out );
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
				$p = '' !== $out['name'] && 1 === preg_match( '/\A(?:(?:an?|new|the)\s+)*(?:estimate|quote|bid|invoice|price)s?(?:\s+for)?\z/iu', $p ) ? '' : $p;   // "new estimate for Riley Reed"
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
					$open = static function ( string $x ) use ( $sign ): bool { return self::may_take( $x ) && null === self::end_price( $x, $sign ); };   // "latch 60" has its price
					if ( $parts && $open( $parts[ count( $parts ) - 1 ] ) ) {
						$parts[ count( $parts ) - 1 ] .= ' ' . self::signed( $p, $sign );
						continue;
					}
					$last = $rows ? count( $rows ) - 1 : -1;
					if ( ! $parts && $last >= 0 && $rows[ $last ] && $open( $rows[ $last ][ count( $rows[ $last ] ) - 1 ] ) ) {
						$rows[ $last ][ count( $rows[ $last ] ) - 1 ] .= ' ' . self::signed( $p, $sign );
						continue;
					}
					if ( $all && preg_match( '/(\d[\d.,]*)\s*(?:total|altogether|for\s+(?:all|both|everything))\.?\z/iu', $p, $m ) ) {
						$out['total'] = (float) ZEST_Typed_Estimate::amount( rtrim( $m[1], '.,' ) );   // "gate 200, latch 60, total 260": what it comes to
						continue;
					}
					$p = $all ? self::signed( $p, $sign ) : $p;   // a price, and nobody said what for: that is asked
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
					$rows[ $r ][ $k ] = $with;
					if ( preg_match( '/\A(.*?)\s*\d[\d.,]*\s*(?:each|ea\.?|apiece|total)?\.?\z/isu', $p, $m ) && 1 === preg_match( ZEST_Typed_Estimate::LABEL, $m[1] ) ) {
						$out['priced'][] = $p;   // "clean unit 200"
					}
				}
			}
			$rows[ $r ] = implode( ', ', $rows[ $r ] );
		}
		$out['text'] = implode( "\n", $rows );
		return $out;
	}

	/** "Mr. and Mrs. Adeyemi": both of them, wherever they stand. @return string[]|null The name, and the words without it. */
	private static function a_pair( string $text ): ?array {
		if ( ! preg_match( '/[ \t,]*(?<![\pL])(?:for[ \t]+)?(Mr\.?[ \t]*(?:and|&)[ \t]*(?:Mrs|Ms)\.?[ \t]+\p{Lu}[\pL\'\x{2019}\-]+)[ \t]*[,:]?[ \t]*/u', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$rest = substr( $text, 0, (int) $m[0][1] ) . ', ' . substr( $text, (int) $m[0][1] + strlen( $m[0][0] ) );
		return array( $m[1][0], trim( $rest, " \t," ) );
	}

	/** "fix the gate for Riley Reed 60 an hour", "gutters for Bob and Sue 40 ft at 9 a foot": whose it is stands before a measure. @return string[]|null The name, and the words without it. */
	private static function before_a_measure( string $text ): ?array {
		$sign = preg_quote( self::sign(), '/' );
		if ( ! preg_match( '/\A([^\d,;\r\n]*\pL\s+for\s+\pL[^\d,;\r\n]*?)\s+((?:(?:at|@)\s+)?(?:' . $sign . '\s*)?\d[\d.,]*\s*(?:(?:\/|\bper\b|\ban?\b)\s*)?' . ZEST_Typed_Sums::unit() . '(?![\pL\d]).*)\z/isu', $text, $m ) ) {
			return null;
		}
		$of = self::ready( $m[1] . ' ' . self::sign() . '100' );   // as if it had one price
		return '' !== $of['name'] && preg_match( '/\A(.*\S)\s+' . $sign . '100\z/su', $of['text'], $w ) ? array( $of['name'], $w[1] . ' ' . $m[2] ) : null;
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
		return 1 === preg_match( self::DOES, trim( $p ) ) || 1 === preg_match( ZEST_Typed_Estimate::WORK, $p ) || 1 === preg_match( ZEST_Typed_Whose::NOUNS, $p );
	}

	/** Could these words be the customer's name, typed any way ("mike", "Riley Reed")? One or two of them, no number, and nothing to do. */
	public static function may_be_a_name( string $p ): bool {
		return 1 === preg_match( '/\A\pL[\pL.\'\x{2019}\-]+(?:\s+\pL[\pL.\'\x{2019}\-]*){0,2}\z/u', trim( $p ) ) && ! self::is_work( $p ) && 1 !== preg_match( self::NO_NAME, trim( $p ) ) && 1 !== preg_match( '/\b(?:(?:mon|tues|wednes|thurs|fri|satur|sun)day|every|each|weekly|monthly|daily|today|tomorrow|tonight|asap|soon|total|please|thanks|included|complimentary|free)\b/iu', $p );
	}

	/** "Riley Reed <riley@example.com>", as a mail program writes it: for WordPress that is a tag, and the address would be gone. Before sanitize_textarea_field(). */
	public static function mails( string $s ): string {
		$s = false === strpos( $s, '<' ) ? $s : (string) ( preg_replace( '/<\s*(?:mailto:)?([^<>\s@]{1,64}@[^<>\s@]{1,190})\s*>/i', ' $1 ', $s ) ?? $s );
		$me = function_exists( 'wp_get_current_user' ) ? trim( (string) ( wp_get_current_user()->first_name ?? '' ) ) : '';
		if ( '' !== $me && preg_match( '/\A\s*' . preg_quote( $me, '/' ) . '\s*[,!:.\-]+\s*(?=\pL)(?=.*(?<![\pL\'])(?:you|your|my|me|i|we|our|us)(?![\pL]))/isu', $s, $m ) ) {
			$s = 'Hi, ' . substr( $s, strlen( $m[0] ) );   // "Jo, the gate you fixed is stuck again": that is said to them, and is not the customer
		}
		if ( false !== stripos( $s, 'wrote:' ) ) {   // "On Fri, Jan 1, 2027 at 9:04 AM Riley Reed <riley@example.com> wrote:", and what they wrote behind a ">"
			$s = (string) ( preg_replace( '/^[ \t>]*On\b[^\r\n]{4,48}?\d{1,2}:\d{2}[^\pL\r\n]*(?:[AP]\.?M\.?(?![\pL]))?[,\h]*([^\r\n]*?)\s*wrote:/miu', 'From: $1', $s ) ?? $s );
		}
		return (string) ( preg_replace( array( '/^[ \t]*(?:>[ \t]?)+/m', '/^[ \t]*\[\d{1,2}[\/.]\d{1,2}[\/.]\d{2,4},[^\]\r\n]{3,16}\][ \t]*([^:\r\n]{2,40}):[ \t]*/mu' ), array( '', 'From: $1' . "\n" ), $s ) ?? $s );   // and "[1/1/27, 9:04 AM] Riley Reed: Hi, ..."
	}

	/** A number copied from a phone's contacts brings marks along that nobody sees, and spaces that do not break: without them it is a number again. */
	public static function plain( string $s ): string {
		return 1 === preg_match( '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FEFC}]/u', $s ) ? $s : (string) ( preg_replace( array( '/[\x{00AD}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]+/u', '/[\x{00A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', '/[\x{2010}-\x{2012}]/u' ), array( '', ' ', '-' ), $s ) ?? $s );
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

	/** "2 lamps 40 apiece. Trim the hedge 175": the period ends the price with it. */
	private static function a_price_ends( string $s ): string {
		return (string) preg_replace( '/(\pL[ \t]+(?:' . preg_quote( self::sign(), '/' ) . '[ \t]*)?\d(?:[\d.,]*\d)?(?:[ \t]*(?:each|ea|apiece|total))?)\.(?=[ \t]+(?:\pL|\d{1,3}[ \t]+\pL))/iu', '$1,', $s );
	}

	/** "hang 3 pictures 20 each in the hall and fix the sink 90 in the kitchen": where it is goes with the work, and each price stands at its end. */
	private static function where_it_is( string $s ): string {
		$sign  = preg_quote( self::sign(), '/' );
		$place = '(?:(?:upstairs|downstairs|outside|inside|outdoors|indoors)(?![\pL\'])|(?:in|at|on|over|under|by|near|behind|inside|outside|from|to|for|around|along|above|below|beside|next[ \t]+to|in[ \t]+front[ \t]+of)[ \t]+(?:the|my|our|his|her|their|your|an?)[ \t]+[^\d\r\n,;]*?\pL)';
		$end   = '(?=[ \t]*(?:[,;+&\r\n]|\.(?!\d)|\z)|[ \t]+(?:and|plus|then|also)[ \t][^,;\r\n]*\d|[ \t]+' . substr( self::DOES, 3, -3 ) . '[^,;\r\n]*\d)';
		return (string) preg_replace_callback( '/(?<before>(?:\A|(?<=[\d.,;\r\n]))[^\d\r\n,;]*\pL)(?<price>[ \t]+(?:' . $sign . '[ \t]*)?(?<n>\d(?:[\d.,]*\d)?)(?<each>[ \t]*(?:each|ea\.?|apiece)(?![\pL\']))?)[ \t]+(?<place>' . $place . ')' . $end . '/iu', static function ( array $m ): string {
			$v    = (float) ZEST_Typed_Estimate::amount( $m['n'] );
			$sure = '' !== ( $m['each'] ?? '' ) || false !== strpos( $m['price'], self::sign() );
			$work = trim( (string) preg_replace( '/\A\s*(?:(?:and|plus|then|also|[+&])\s+)+/iu', '', $m['before'] ) );
			if ( ( ! $sure && ( $v < 2 * self::LEAST || self::names_a_place( $work, $v ) ) ) || 1 === preg_match( self::NO_PRICE, $work ) || 1 === preg_match( '/\A(?:for|in)\s|(?:\A|\s)(?:at|for|x|of|the|an?|charge|quote|say|bill|ask|pay)\z/iu', $work ) || '' === $work || ( '' === ( $m['each'] ?? '' ) && ! self::is_work( $work ) ) ) {
				return $m[0];
			}
			return $m['before'] . ' ' . $m['place'] . $m['price'];
		}, $s );
	}

	/** "lamps 4 at 45", "outlets 3 @ 40", "hinges 7 x 160": how many stands behind the thing, and the price is the one of each. */
	private static function so_many( string $s ): string {
		$sign = preg_quote( self::sign(), '/' );
		return (string) preg_replace( '/((?:\A|[,;+&\r\n]|(?<=\d)|(?<=\bea|each|total)|\band|\bplus|\bthen)[ \t]*(?:(?!(?:and|plus|then|at|for)\b)\pL[\pL\'\x{2019}\-]*[ \t]+){0,4}\pL{2,}(?<![su])s)[ \t]+([2-9]|[1-9]\d)[ \t]*(?:(at|@)[ \t]*(' . $sign . '[ \t]*\d(?:[\d.,]*\d)?|[1-9]\d(?:[\d.,]*\d)?)|(?<=[ \t][2-9]|[ \t][2-9][ \t]|[ \t]1[0-2]|[ \t]1[0-2][ \t])[xX\x{D7}][ \t]*(' . $sign . '[ \t]*\d(?:[\d.,]*\d)?|(?:[2-9]\d|[1-9]\d\d)(?:[\d.,]*\d)?))(?![\d:%]|[ \t]*(?:\d(?!\d?[ \t]+\pL)|[(xX\x{D7}\/]|[ap]\.?m\b|each\b|ea\b|apiece\b|total\b|for\b|\(|' . ZEST_Typed_Estimate::MEASURE . '))/iu', '$1 $2 at $4$5 each', $s );
	}

	/** "220 flat", "450 installed", "90 cash": what a price says of itself is no work. What was done for it goes with the work: "door installed 450". */
	private static function only_a_word( string $s ): string {
		$sign = preg_quote( self::sign(), '/' );
		$n    = '(?<=[\pL\d)])[ \t]+(?:for[ \t]+|at[ \t]+)?(?:' . $sign . '[ \t]*\d(?:[\d.,]*\d)?|(?<![xX\x{D7}@][ \t])[1-9]\d(?:[\d.,]*\d)?)';
		$next = '(?=[ \t]*(?:[,;+&\r\n]|\.(?!\d)|\z)|[ \t]+(?:and|plus|then|also|for|total|[\d(+]|' . $sign . '|' . substr( self::DOES, 3, -3 ) . '\b|\p{Lu}))';
		$paid = static function ( array $m ): string { return self::signed( $m[1], self::sign() ) . ( $m['gap'] ?? '' ); };
		$s    = (string) preg_replace_callback( '/(' . $n . ')[ \t]+(?:flat(?:[ \t]+(?:rate|fee|price))?|even|all[ \t]+in|cash|complete)' . $next . '/u', $paid, $s );
		$s    = (string) preg_replace_callback( '/(' . $n . ')[ \t]+(?:flat|cash)(?<gap>[ \t]+)(?!(?:registers?|box(?:es)?|drawers?|counters?|machines?|roof(?:s|ing)?|tires?|panels?|bars?|screens?|irons?|work|stones?|boards?|sheets?|pieces?|heads?|washers?|tops?|beds?|files?|packs?|white|black|finish|paint|enamel|latex|stock|steel|wire|cables?|glass|tiles?|surfaces?|spots?|areas?|ones?|on|when|for|only)\b)(?=\p{Ll}{3}[^\r\n,;]*\d)/u', $paid, $s );
		return (string) preg_replace( '/(' . $n . ')[ \t]+(installed|delivered|assembled|(?:parts|labou?r)[ \t]+(?:and|&)[ \t]+(?:labou?r|parts|materials?)|(?:parts|labou?r|materials?|everything)[ \t]+included|includ(?:es|ing)[ \t]+(?:the[ \t]+)?(?:parts|labou?r|materials?|everything))' . $next . '/u', ' $2$1', $s );
	}

	/** "email riley@example.com", "call him at 701 555 0133", "text Riley 701 555 0133": what it is can be seen, and "email" is nobody's name. */
	private static function said_what( string $s ): string {
		$mail = '(?:(?:my|his|her|their)[ \t]+)?(?:e-?mail|mail|send[ \t]+(?:it[ \t]+)?to)(?:[ \t]+(?:is|at|to))?[ \t]*:?[ \t]*(?=' . ZEST_Typed_Estimate::MAIL . ')';
		$call = '(?:(?:my|his|her|their)[ \t]+)?(?:call|text|(?:cell|mobile|tel(?:ephone)?|phone|ph)(?:[ \t]*(?:phone|number|no))?|number)\.?(?:[ \t]+(?:is|at|(?:me|him|her|them)(?:[ \t]+at)?))?[ \t]*:?[ \t]*(?=' . ZEST_Typed_Estimate::PHONE . ')';
		$whom = '(?:call|text)[ \t]+(?=(?-i:\p{Lu}\p{Ll}+(?:[ \t]+\p{Lu}\p{Ll}+)?)[ \t]+' . ZEST_Typed_Estimate::PHONE . ')';
		return (string) preg_replace_callback( '/(\A|[\r\n]|\S)[ \t]*(?<![\pL\d])(?:' . $mail . '|' . $call . '|' . $whom . ')/iu', static function ( array $m ): string {
			return $m[1] . ( '' === trim( $m[1] ) ? '' : ( 1 === preg_match( '/[,;]/', $m[1] ) ? ' ' : ', ' ) );
		}, $s );
	}

	/** "(3) lamps 45 each", "Qty 3 lamps", "45.00 lamp", "lamp....45", "New customer Riley Reed": the way a list or a form is written. */
	private static function as_a_list( string $s ): string {
		$sign = self::sign();
		if ( preg_match_all( '/^[ \t]*(\d{1,2})[.)][ \t]+(?=\S)/m', $s, $m ) > 1 && range( 1, count( $m[1] ) ) === array_map( 'intval', $m[1] ) ) {
			$s = (string) preg_replace( '/^[ \t]*\d{1,2}[.)][ \t]+(?=\S)/m', '', $s );   // "1. fix the sink", "2. hang a door": nobody hangs two of them
		}
		$all = (array) preg_split( '/[ \t]+\/[ \t]+/', $s );
		if ( count( $all ) > 1 && ! array_filter( $all, static function ( string $x ): bool { return 1 !== preg_match( '/\A\s*\d{1,3}[ \t]+\pL/u', $x ) && 1 !== preg_match( self::DOES, trim( $x ) ); } ) ) {
			$s = implode( ', ', $all );   // "3 shelves / hang a door / mow lawn"
		}
		$much = '(?:' . preg_quote( $sign, '/' ) . '[ \t]*\d[\d.,]*(?:[ \t]*(?:each|ea\.?|apiece|a[ \t]piece))?|\d[\d.,]*[ \t]*(?:each|ea\.?|apiece|a[ \t]piece))';
		$s    = (string) preg_replace_callback( '/(\d[ \t]+)?(?<![\pL\d])(\pL[^\d,;\r\n' . preg_quote( $sign, '/' ) . ']*?\pL)[ \t]+(' . $much . '|(\d{2,4}(?:\.\d\d)?)(?=[ \t]*(?:x|\x{D7})[ \t]*\d{1,2}(?!\d)))[ \t,]*(?:\(?[ \t]*(?:x|\x{D7}|\*|times|qty\.?|quantity)[ \t:]*(\d{1,3})\)?|\((\d{1,3})\))(?=[ \t]*(?:[,;\r\n]|\.(?!\d)|\z|(?:and|plus|&|\+)[ \t]))/iu', static function ( array $m ) use ( $sign ): string {   // "hinge 25 each x 2", "latch 60 x 2"
			$q = (int) ( '' !== ( $m[5] ?? '' ) ? $m[5] : ( $m[6] ?? 0 ) );
			if ( $q < 2 || ( '' !== ( $m[4] ?? '' ) && ( $q > 12 || (float) $m[4] < 20 || 1 === preg_match( self::SIZED, $m[2] ) ) ) ) {
				return $m[0];
			}
			return ( '' !== $m[1] ? rtrim( $m[1] ) . ', ' : '' ) . $q . ' ' . $m[2] . ' ' . $sign . rtrim( (string) preg_replace( '/[^\d.,]+/u', '', $m[3] ), '.,' ) . ' each';
		}, $s );
		$s    = (string) preg_replace_callback( '/\A(\s*)(?i:(?:(?:this[ \t]+is[ \t]+)?(?:an?[ \t]+)?new[ \t]+)?(?:customer|client)[ \t]*(?:[:\-][ \t]*|is[ \t]+)?)(?=\p{Lu}\p{Ll}+(?:[ \t]+\p{Lu}|[ \t]*,|[ \t]+\(?\d{3}))(?=(\p{Lu}[\pL\'\x{2019}.\-]*(?:[ \t]+\p{Lu}[\pL\'\x{2019}.\-]*)*[ \t]*,)?)/u', static function ( array $m ): string {
			return $m[1] . ( '' !== ( $m[2] ?? '' ) ? 'customer: ' : '' );   // with a comma behind the name it says who it is, and nothing more needs to be said
		}, $s );
		$s    = (string) preg_replace( '/((?:\A|[,;\r\n]|[ \t](?:and|plus)[ \t])[ \t]*)(?:\((\d{1,3})\)|(?:qty|quantity)\b\.?[ \t]*:?[ \t]*(\d{1,3}))[ \t]+(?=\pL)/iu', '$1$2$3 ', $s );
		$s    = (string) preg_replace( '/(?<=[\pL\d])(?<!\d{3})(?:[ \t]*\([ \t]*(?:x[ \t]*)?(\d{1,3})[ \t]*(?:x|pcs?\.?|ea\.?)?[ \t]*\)|(?<=\pL)[ \t]+(?:[\x{D7}*]|(?:qty|quantity)\b\.?)[ \t]*:?[ \t]*(\d{1,3})|(?<=\pL)[ \t]+(\d{1,2})x)(?=[ \t]*(?:[,;\r\n]|\.(?!\d)|\z|(?:and|plus|&|\+)[ \t]))/iu', ' x $1$2$3', $s );   // "shelves (3)", "lamps qty 12", "hooks 10x"
		$s    = (string) preg_replace( '/(?<=\pL)[ \t]*(?:\.{2,}|\x{2026}+|_{2,})[ \t]*(?=(?:' . preg_quote( $sign, '/' ) . '[ \t]*)?\d)/u', ' ', $s );
		$s    = (string) preg_replace( '/(\d[\d.,]*(?:[ \t]*(?:each|ea\.?|apiece))?)[ \t]+(?:and|plus|&|\+)[ \t]+(?=\pL[^\d,;\r\n' . preg_quote( $sign, '/' ) . ']*?' . self::FREE . '[ \t]*(?:\z|[,;.\r\n]))/iu', '$1, ', $s );   // "fix gate 200 and fix latch free" are two things
		$n    = '(?:' . preg_quote( $sign, '/' ) . '[ \t]*)?(\d{2,}(?:[.,]\d+)*)[ \t]+(?!(?:' . ZEST_Typed_Estimate::MEASURE . '|' . ZEST_Typed_Sums::unit() . ')(?![\pL\d]))';
		if ( preg_match( '/\A[ \t]*' . $n . '(\pL+)(?<!s)(?!\pL)/u', $s, $m ) && 1 === preg_match( self::DOES, $m[2] ) && (float) ZEST_Typed_Estimate::amount( $m[1] ) >= 20 ) {   // "200 fix fence 90 paint gate": the price of each stands first. "12 lamps" is how many
			$s = (string) preg_replace_callback( '/(?<=\pL)[ \t]+(?:(?:and|plus|then|&|\+)[ \t]+)?(?=' . $n . '(\pL+)(?<!s)(?!\pL))/u', static function ( array $m ): string { return 1 === preg_match( self::DOES, $m[2] ) ? ', ' : $m[0]; }, $s );
		}
		$s = (string) preg_replace_callback( '/((?:\A|[;\r\n]|,(?!(?<=\d,)\d))[ \t]*)' . $n . '(\pL[^\d,;\r\n]*?)(?=[ \t]*(?:[,;\r\n]|\z))/u', static function ( array $m ) use ( $sign ): string {   // "150 tree trimming": nobody does 150 of them
			return (float) ZEST_Typed_Estimate::amount( $m[2] ) >= 20 && substr_count( trim( $m[3] ), ' ' ) < 3 && 1 === preg_match( '/(?:' . substr( ZEST_Typed_Whose::NOUNS, 1, strrpos( ZEST_Typed_Whose::NOUNS, '/' ) - 1 ) . '|(?<![\pL\d])(?:repair|service|removal|install|painting|cleaning|delivery)\z)(?<!s)/iu', trim( $m[3] ) ) ? $m[1] . $m[3] . ' ' . $sign . $m[2] : $m[0];
		}, $s );
		return (string) preg_replace( '/((?:\A|[;\r\n]|,(?!(?<=\d,)\d))[ \t]*)(\d[\d,]*\.\d\d)[ \t]+(?!(?:an?|per|each|ea|apiece|total|off|down|up|altogether|for[ \t]+(?:all|both|everything))(?!\pL))(?:for[ \t]+(?:(?:the|an?)[ \t]+)?)?(\pL[^\d,;\r\n]*?)(?=[ \t]*(?:[,;\r\n]|\z))/u', '$1$3 ' . str_replace( '$', '\\$', $sign ) . '$2', $s );
	}

	/** "two hundred dollars", "a hundred and twenty", "one fifty", "forty five each": a price in words as its digits. Small numbers stay: "two doors". */
	private static function in_digits( string $s ): string {
		$s = self::as_people_say( $s );
		static $is = null;
		if ( null === $is ) {
			$is = array_flip( array( '', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen' ) );
			foreach ( array( 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety' ) as $k => $w ) {
				$is[ $w ] = 20 + 10 * $k;
			}
			unset( $is[''] );
			$is += array( 'a' => 1, 'hundred' => 100, 'thousand' => 1000 );
		}
		$all = implode( '|', array_diff( array_keys( $is ), array( 'a' ) ) );
		return (string) preg_replace_callback( '/(?<![\pL\d.,\-])(?:(?:a|' . $all . ')(?:[ \t\-]+(?:and[ \t]+)?(?:' . $all . '))+|(?:twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety))(?![\pL\d\-])/iu', static function ( array $m ) use ( $is ): string {
			$sum = 0;
			$now = 0;
			foreach ( (array) preg_split( '/[ \t\-]+(?:and[ \t]+)?/iu', strtolower( $m[0] ) ) as $w ) {
				$n = $is[ $w ];
				if ( 1000 === $n ) {
					$sum += max( 1, $now ) * 1000;
					$now  = 0;
				} elseif ( 100 === $n ) {
					$now = max( 1, $now ) * 100;
				} else {
					$now = $n >= 20 && $now > 0 && $now < 10 ? $now * 100 + $n : $now + $n;   // "one fifty"
				}
			}
			$sum += $now;
			return $sum >= 20 ? (string) $sum : $m[0];
		}, $s );
	}

	/**
	 * "a couple of shelves", "an hour and a half", "2 1/2 hours", "twelve feet", "2.5k", "hundred bucks", "about 200": how many and how
	 * much, the way it is said. Nothing else is touched: "a couple" is a customer, "4k TV" a thing, and "about 200 sq ft" a size.
	 */
	private static function as_people_say( string $s ): string {
		$unit = ZEST_Typed_Sums::unit() . '(?![\pL\d])';
		$sign = preg_quote( self::sign(), '/' );
		$n    = array( 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'fifteen' => 15 );
		$is   = static function ( string $w ) use ( $n ): string { return (string) ( $n[ strtolower( $w ) ] ?? $w ); };
		$part = array( '1/2' => '.5', '1/4' => '.25', '3/4' => '.75', "\u{00BD}" => '.5', "\u{00BC}" => '.25', "\u{00BE}" => '.75' );
		$any  = '(?:' . implode( '|', array_keys( $n ) ) . ')';
		$s    = (string) preg_replace( '/(?<![\pL\d])(?:a[ \t]+)?couple(?:[ \t]+of)?[ \t]+(?=(?:\pL+[ \t]+){0,2}?\pL{2,}s(?![\pL]))/iu', '2 ', $s );
		$s    = (string) preg_replace( '/(?<![\pL\d])(?:an?[ \t]+)?hour[ \t]+and[ \t]+a[ \t]+half(?![\pL])/iu', '1.5 hours', $s );
		$s    = (string) preg_replace_callback( '/(?<![\pL\d.,])(' . $any . '|\d{1,2})[ \t]+and[ \t]+a[ \t]+half[ \t]+(?=' . $unit . ')/iu', static function ( array $m ) use ( $is ): string { return $is( $m[1] ) . '.5 '; }, $s );
		$s    = (string) preg_replace_callback( '/(?<![\pL\d.,\/' . $sign . '])(\d{1,3})?[ \t\-]*(1\/2|1\/4|3\/4|[\x{00BC}-\x{00BE}])[ \t]*(?=' . $unit . ')/u', static function ( array $m ) use ( $part ): string { return '' !== $m[1] ? $m[1] . $part[ $m[2] ] . ' ' : $m[0]; }, $s );
		$s    = (string) preg_replace_callback( '/(?<![\pL\d.,\/' . $sign . '])(1\/2|1\/4|3\/4|[\x{00BC}-\x{00BE}]|(?:a[ \t]+)?half(?:[ \t]+an?)?[ \t])[ \t]*(?=' . $unit . '[^\d,;\r\n]*(?:\bat|@|x)[ \t]*(?:' . $sign . '[ \t]*)?\d)/iu', static function ( array $m ) use ( $part ): string { return '0' . ( $part[ $m[1] ] ?? '.5' ) . ' '; }, $s );   // "1/2 hour at 60", "half an hour at 60"

		$s    = (string) preg_replace_callback( '/(?<![\pL\d.,\-])(' . $any . ')(?=[ \t]+' . $unit . '(?![ \t]*(?:,|\z|\r|\n)))/iu', static function ( array $m ) use ( $is ): string { return $is( $m[1] ); }, $s );   // "twelve feet of trim"
		$s    = (string) preg_replace_callback( '/(?<![\pL\d.,])(\d{1,2}(?:\.\d{1,2})?)[ \t]*k(?=[ \t]*(?:[,;\r\n]|\.(?!\d)|\z|(?:each|ea|total|and|plus|for|cash)(?![\pL])))/iu', static function ( array $m ): string { return (string) (int) round( 1000 * (float) $m[1] ); }, $s );
		$s    = (string) preg_replace( '/(?<![\pL\d])(?<!\ba[ \t])(?<!' . implode( '[ \t])(?<!', array_slice( array_keys( $n ), 0, 9 ) ) . '[ \t])hundred(?=[ \t]+(?:bucks?|dollars?)(?![\pL]))/iu', '100', $s );
		$s    = (string) preg_replace( '/(?<![\pL\d])(\d{2,5})[ \t]*-?ish(?![\pL])/iu', '$1', $s );
		$near = '(?:somewhere[ \t]+)?(?:about|around|approx\.?|approximately|roughly|maybe|probably|say|like|up[ \t]+to|no[ \t]+more[ \t]+than|not[ \t]+more[ \t]+than|at[ \t]+(?:the[ \t]+)?most|not[ \t]+over|starting[ \t]+(?:at|from)|starts[ \t]+(?:at|from)|from)';
		$s    = (string) preg_replace( array( '/(\d)[ \t]+or[ \t]+so(?![\pL])/iu', '/(\A|[,;\r\n][ \t]*)' . $near . '[ \t]+(?=(?:' . $sign . '[ \t]*)?\d{2}[\d.,]*[ \t]+for[ \t]+\pL)/iu' ), '$1', $s );
		return (string) preg_replace( '/(?<=[\pL\d)])([ \t]+)' . $near . '[ \t]+(?=(?:' . $sign . '[ \t]*)?\d{2}[\d.,]*(?:[ \t]*(?:each|ea\.?|apiece|total|dollars?|bucks?))?[ \t]*(?:[,;\r\n]|\.(?!\d)|\z|(?:and|plus|for)(?![\pL])))/iu', '$1', $s );   // "fix the gate about 200"
	}

	/** Ten digits in a row: a phone number as it is written where numbers have ten. */
	public static function phone_numbers( string $s ): string {
		if ( '$' !== self::sign() ) {
			return $s;
		}
		$s = (string) preg_replace( '/(?<![\pL\d.,$#@\-])\+?1[\s.\-]{0,2}(?=\(?[2-9]\d{2}\)?[\s.\-]{0,2}\d{3}[\s.\-]?\d{4}(?![\pL\d]))/u', '', $s );   // "+1 (701) 555-0133"
		$s = (string) preg_replace( '/(?<=\pL)([ \t]+\d[\d,]*(?:\.\d\d)?)[ \t]*[ \t\r\n][ \t]*(?=\(?[2-9]\d{2}\)?[\s.\-]\d{3}[\s.\-]\d{4}(?!\d))/u', '$1, ', $s );   // "fix sink 400 701 555 0133": the 400 is no country's code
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
		$reach = static function ( string $s ): bool { return ZEST_Typed_Estimate::is_phone( $s ) || 1 === preg_match( '/\A' . ZEST_Typed_Estimate::MAIL . '\z/u', $s ); };
		foreach ( $all as $i => $x ) {   // "fix the sink 90 riley, 701 555 0133"
			if ( $reach( $all[ $i + 1 ][2] ?? '' ) && preg_match( '/\A(.*\pL.*\s(?:' . preg_quote( self::sign(), '/' ) . '\s*)?\d[\d.,]*)\s+(\pL[\pL\'\-]+(?:\s+\pL[\pL\'\-]+)?)\z/su', $x[2], $m ) && self::may_be_a_name( $m[2] ) && ! ZEST_Typed_Whose::just_a_thing( $m[2] ) && self::has_price( $m[1] ) ) {
				$out['name']            = $m[2];
				$rows[ $x[0] ][ $x[1] ] = $m[1];
				return $rows;
			}
		}
		if ( ! array_filter( $all, static function ( array $x ): bool { return self::has_price( $x[2] ); } ) ) {
			return $rows;
		}
		foreach ( $all as $i => $x ) {
			$next = $all[ $i + 1 ][2] ?? '';
			if ( $reach( $next ) && ( ( self::may_be_a_name( $x[2] ) && ! ZEST_Typed_Whose::just_a_thing( $x[2] ) ) || ZEST_Typed_Whose::somebody_in_front( $x[2] ) ) ) {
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
	 * nor one that no price looks like. What is still taken for a code then is looked at once more: prices().
	 */
	public static function gates( $text ) {
		return is_string( $text ) && class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ? self::prices( (string) self::work_on_a_gate( $text ) ) : $text;
	}

	/** In "Book a visit" nobody says what a thing costs, and "gate 220" is what opens it. */
	public static $visit = false;

	/** What is sold by its size: "door 36 x 7" and "shelf 48 x 12" are no prices. */
	const SIZED = '/(?<![\pL])(?:doors?|windows?|screens?|gates?|panels?|boards?|shel(?:f|ves)|tiles?|rugs?|mats?|carpets?|glass|mirrors?|sheets?|plywood|drywall|beams?|posts?|lumber|trim|frames?|blinds?|shades?|curtains?|pipes?|ducts?|filters?|vents?|signs?|banners?|decks?|slabs?|pads?|sheds?|tables?|boxe?s?|planks?|studs?|joists?|openings?|walls?|ceilings?|floors?|rooms?|covers?|tarps?|canvas|poles?|rails?|steps?|stairs?)(?![\pL])/iu';

	/** Words that say it costs nothing more: "haul away included", "2 hinges - no charge", "fix the latch for free". */
	const FREE = '(?:\s*[,:\-\x{2013}]\s*|\s+)(?:is\s+)?(?:included|incl\.?|(?:for\s+)?free(?:\s+of\s+charge)?|(?:at\s+)?no\s+(?:extra\s+|additional\s+)?charge|n\/c|complimentary|on\s+the\s+house)';

	/** What may be said beside a code, and never beside a price. */
	const CODE_WORDS = '(?:codes?|pins?|combos?|combinations?|pass(?:codes?|words?)|enter|dial|punch|press|push|buzz(?:er)?|call\s?box|intercom|directory|dir|[#*])';

	/**
	 * "back gate 200 labor 65 an hour", "gate 200, latch 60", "200 for the gate": what ZDZ_Sealed would cut for a code, where the number
	 * is as round as money and nobody speaks of a code, gets its sign. "gate 4821" and "gate 0420" stay what they are. Not in a
	 * customer's message, where no price stands.
	 */
	private static function prices( string $text ): string {
		if ( self::$visit || ! class_exists( 'ZDZ_Sealed' ) || ! method_exists( 'ZDZ_Sealed', 'find' ) ) {
			return $text;
		}
		for ( $i = 0; $i < 4; $i++ ) {   // with one of them out of the way another can be one
			$all = self::prices_taken_for_codes( $text );
			if ( ! $all ) {
				break;
			}
			if ( 0 === $i ) {
				$is = array( 'name' => '', 'rest' => array(), 'message' => false );
				ZEST_Customer_Words::read( self::plain( $text ), $is );
				if ( $is['message'] ) {
					break;
				}
			}
			foreach ( array_reverse( $all ) as $at ) {
				$text = substr( $text, 0, $at ) . self::sign() . substr( $text, $at );
			}
		}
		return $text;
	}

	/** @return int[] Where such numbers begin. */
	private static function prices_taken_for_codes( string $text ): array {
		$out = array();
		foreach ( ZDZ_Sealed::find( $text ) as $hit ) {
			$span = substr( $text, (int) $hit[0], (int) $hit[1] );
			$rest = substr( $text, (int) $hit[0] + (int) $hit[1], 60 );
			$many = (int) preg_match_all( '/\d[\d.,]*/', $span, $m, PREG_OFFSET_CAPTURE );
			if ( false !== strpos( $span, self::sign() ) || 0 === $many || ( $many > 1 && 1 !== preg_match( '/\A[ \t]*(?:%|percent)|\A[ \t]+[A-Za-z]{3}/i', $rest ) ) ) {   // "new gate 90 8 lamps": the second one is how many; "back gate 45, 10% off"
				continue;
			}
			$n      = rtrim( $m[0][0][0], '.,' );
			$v      = (float) ZEST_Typed_Estimate::amount( $n );
			$before = substr( $text, max( 0, (int) $hit[0] - 60 ), min( 60, (int) $hit[0] ) );
			$does   = 'door' === ( $hit[2] ?? '' ) || 1 === preg_match( '/(?<![A-Za-z])(?:' . substr( self::DOES, 3, -3 ) . '|new)[ \t]+(?:[A-Za-z]+[ \t]+){0,3}\z/i', $before );   // "install a wood gate 1285"
			if ( '0' === $n[0] || $v < 20 || ( $v >= 1000 && 0.0 !== fmod( $v, $does ? 5.0 : 50.0 ) && 1 !== preg_match( '/\.\d\d\z|\d,\d{3}/', $n ) )
				|| ( ! in_array( (string) ( $hit[2] ?? '' ), array( 'gate', 'door', 'alarm' ), true ) && ( $v >= 1000 || 0.0 !== fmod( $v, 5.0 ) ) )
				|| 1 === preg_match( '/(?<![A-Za-z])' . self::CODE_WORDS . '(?![A-Za-z])/i', $span )
				|| 1 === preg_match( '/(?<![A-Za-z])' . self::CODE_WORDS . '(?![A-Za-z])[^A-Za-z\d,;\r\n]*(?:[A-Za-z\']+[^A-Za-z\d,;\r\n]+){0,2}\z/i', $before )
				|| 1 === preg_match( '/\A[^A-Za-z\d,;\r\n]*(?:[A-Za-z\']+[^A-Za-z\d,;\r\n]+){0,3}' . self::CODE_WORDS . '(?![A-Za-z])/i', $rest ) ) {
				continue;
			}
			$out[] = (int) $hit[0] + (int) $m[0][0][1];
		}
		return $out;
	}

	/** "[gate code sealed]": what opens a door is kept with the estimate (ZEST_Sealed). It is no work, and nothing a customer reads on it. */
	private static function without_codes( string $s ): string {
		if ( false === strpos( $s, ' sealed]' ) ) {
			return $s;
		}
		$does = substr( self::DOES, 3, -3 );
		$s    = (string) preg_replace_callback( '/(?<![\pL])((?:' . $does . '|new|an?)[ \t]+(?:(?:the|an?|my|new|old|back|front|side|rear|main|pool|wood(?:en)?|metal|iron|steel|vinyl|double|single)[ \t]+)*)\[(gate|alarm|door|lockbox|keypad) code sealed\]/iu', static function ( array $m ): string { return $m[1] . $m[2]; }, $s );   // "fix the gate 4521": what is fixed is said all the same, and its price is asked for
		$mark = '\[[^\[\]\r\n]{2,40} sealed\]';
		$tail = '(?:[ \t]+(?:(?:is|for|on|at|opens?|to)[ \t]+)?(?:(?:the|open)[ \t]+)*(?:(?:front|back|side|rear|main)[ \t]+)?(?:gate|entrance|lock[ \t]?box|key[ \t]?(?:pad|box|safe)|alarm|door|code)(?![\pL]))?';
		$side = '(?:(?:the|my|our|his|her|their|front|back|side|rear|main|pool|community|entry|entrance|access|code|is|at|with|use|enter|press|dial)[ \t]+)*';
		$s    = (string) preg_replace( '/(\A|[,;\r\n.])[ \t]*(?:(?:garage|gate|door|alarm|buzzer|call[ \t]?box|intercom)[ \t]+|' . substr( $side, 3, -2 ) . ')*' . $mark . $tail . '[ \t]*(?=\z|[,;\r\n.])/iu', '$1', $s );   // nothing else stands there
		$s    = (string) preg_replace( '/[ \t]*(?<![\pL])' . $side . $mark . $tail . '[ \t]*/iu', ', ', $s );
		return trim( (string) preg_replace( array( '/[ \t]*,(?:[ \t]*,)+/u', '/(?<=\A|[\r\n;])[ \t]*,[ \t]*/u', '/[ \t]*,[ \t]*(?=\z|[\r\n;])/u' ), array( ',', '', '' ), $s ) );
	}

	/** "fix the gate 200": work with a number at its end. */
	private static function work_on_a_gate( string $text ): string {
		if ( 1 !== preg_match( '/\b(?:gates?|locks?|door|lock\s?box|key\s?(?:pad|box|safe)|alarm|garage|pool|intercom|buzzer|call\s?box|padlock|entry|entrance|access|community)\b/iu', $text )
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
			if ( preg_match( '/\A(\s*\pL[^\d]*\pL)\s+(\d[\d.,]*)(\s+(?:for\s+)?\pL[\pL\'\-]+\s*(?:\z|(?:' . preg_quote( $sign, '/' ) . ')?\s*\d.*))\z/su', $bit, $m ) && 1 === preg_match( self::DOES, trim( $bit ) ) && $price( rtrim( $m[2], '.,' ) ) && (float) ZEST_Typed_Estimate::amount( rtrim( $m[2], '.,' ) ) >= 5 * self::LEAST && 1 !== preg_match( self::NO_PRICE, $m[1] ) && 1 !== preg_match( '/\A\s+(?:' . ZEST_Typed_Estimate::MEASURE . '|' . ZEST_Typed_Sums::unit() . '(?![\pL\d]))/iu', $m[3] ) ) {
				$bits[ $k ] = $m[1] . ' ' . $sign . $m[2] . $m[3];   // "fix gate 200 mike 14 elm st"
				$work       = false;
			} elseif ( preg_match( '/\A(.*\pL)(\s*[:\-=]?\s*)(\d[\d.,]*)((?:\s*(?:each|ea|apiece|total|dollars?|bucks?)|\s+for\s+\p{Lu}[\pL .]*)?\s*)\z/su', $bit, $m ) ) {
				$only = '/\A\s*(?:(?:the|a|an|front|back|side|rear|main|pool|community|garage|entry|entrance|access|alley|yard|white|black|north|south|east|west)\s+)*(?:gates?|locks?|door|lock\s?box|key\s?(?:pad|box|safe)|alarm|garage|pool|intercom|buzzer|call\s?box|padlock|entry|entrance|access|community)\s*(?:is|at|on|by)?\s*\z/iu';
				if ( $price( rtrim( $m[3], '.,' ) ) && '' !== $m[2] && 1 !== preg_match( $only, $m[1] ) && 1 !== preg_match( '/(?:\d\s*(?:x|\x{D7}|by)|(?<!\pL)(?:x|qty|quantity))\z/iu', $m[1] ) && ! self::names_a_place( $m[1], ZEST_Typed_Estimate::amount( rtrim( $m[3], '.,' ) ) ) && 1 !== preg_match( self::NO_PRICE, $m[1] ) && 1 !== preg_match( '/' . preg_quote( $sign, '/' ) . '/u', $m[1] ) ) {
					$bits[ $k ] = $m[1] . ( false !== strpos( $m[2], '=' ) ? ' = ' : ' ' ) . $sign . $m[3] . $m[4];   // "= 260" is what all of it comes to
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

	/**
	 * "Riley Reed fix the fence 200": whose it is, and the work; or null. Only what the lists of names know (ZDZ_Plain_Words) is
	 * somebody: "garage door fix 250" stays as it was typed. Behind a first and a last name with their capital letters the work may
	 * begin with any word ("Riley Reed fence repair 200").
	 *
	 * @return string[]|null
	 */
	private static function before_the_work( string $p ): ?array {
		if ( preg_match( '/\A(?:the\s+)?(?:customer|client|name)(?:\s*:|\s+is)?\s+(\D+)\z/iu', $p, $m ) && self::may_be_a_name( $m[1] ) ) {
			return array( $m[1], '' );   // "customer is Riley Reed"
		}
		$p = (string) preg_replace( '/\A(?:(?:please\s+)?(?:(?:i|we)\s+(?:need|want)\s+|(?:make|write|create|start)\s+(?:me\s+)?)?(?:(?:an?|new|the)\s+)*(?:estimate|quote|bid|price|invoice|job|customer|client)\s*(?::|\s+is)?\s+)?(?:for\s+)?(?=\S)/iu', '', $p );
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) || ! preg_match( '/\A((?:mr|mrs|ms|miss|dr)\.?\s+)?(?=\pL)(\S+(?:\s+\S+){1,})\z/isu', $p, $m ) ) {
			return null;
		}
		$w = (array) preg_split( '/\s+/u', $m[2] );
		for ( $n = min( 3, count( $w ) - 1 ); $n > 0; $n-- ) {
			$who  = array_slice( $w, 0, $n );
			$rest = (string) preg_replace( '/\A(?:to|for)\s+(?=\pL|\d)/iu', '', implode( ' ', array_slice( $w, $n ) ) );
			$does = 1 === preg_match( self::DOES, $rest );
			$tall = 2 === $n && 1 !== preg_match( '/\A(?:wants|needs|would|asked|asks|is|has|had|of|from|and|or|for|at|to|on|in|with|by|who|his|her|their)\b/iu', $rest ) && 1 === preg_match( '/\A\p{Lu}\p{Ll}\S*\s\p{Lu}\p{Ll}\S*\z/u', implode( ' ', $who ) ) && 1 === preg_match( '/\A(?:\p{Ll}{2}|\d{1,2}\s+\p{Ll}{2})/u', $rest );
			if ( ( ( $does || $tall ) && self::somebody( $who, '' !== $m[1] ) ) || ( $does && ZEST_Typed_Whose::begins( $who, $rest ) ) ) {
				return array( $m[1] . implode( ' ', $who ), $rest );
			}
		}
		return ZEST_Typed_Whose::right_before( $p );
	}

	/**
	 * "fix the gate 200 riley reed", "... 90 for mike": whose it is stands last, in any letters, and the words without it; or null. By the
	 * lists of names too.
	 *
	 * @return string[]|null
	 */
	private static function behind_the_work( string $text ): ?array {
		return self::behind_a_price( $text ) ?? self::at_the_end( $text );
	}

	/**
	 * "hang tv 120 over the fireplace Uncle Bob": with its capital letters, and with nothing behind it, somebody the lists know.
	 *
	 * @return string[]|null
	 */
	private static function at_the_end( string $text ): ?array {
		if ( 1 !== preg_match( '/\d/', $text ) || ! preg_match_all( '/(?<=[ \t])(\p{Ll}[\pL\'\x{2019}\-]*)[ \t]+((?:(?:Mr|Mrs|Ms|Miss|Dr)\.?[ \t]+)?\p{Lu}[\pL\'\x{2019}\-]+(?:[ \t]+(?:(?:&|and)[ \t]+)?\p{Lu}[\pL\'\x{2019}\-]*){0,4}(?:[ \t]+(?:family|residence|household))?)[ \t]*(?=[,;\r\n]|\z)/u', $text, $all, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $all[2] as $k => $who ) {
			if ( 1 !== preg_match( '/\A(?:the|an?|of|in|on|at|to|by|from|with|and|or|near|my|our|his|her|their|model|size|color|type|brand|room)\z/u', (string) $all[1][ $k ][0] ) && ZEST_Typed_Whose::surely( $who[0] ) ) {
				return array( $who[0], (string) preg_replace( '/[ \t]+(?:call|text|ask|contact|see|for)\z/u', '', rtrim( substr( $text, 0, (int) $who[1] ), " \t" ) ) . substr( $text, (int) $who[1] + strlen( $who[0] ) ) );
			}
		}
		return null;
	}

	/** @return string[]|null */
	private static function behind_a_price( string $text ): ?array {
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) || ! preg_match_all( '/(?:(?<=\d|%|\bea|each|piece|total|\boff|down|front|\btax|discount|parts|labor|labour|materials|delivery|\bcash|\bflat|installed|delivered|included)[ \t]+(?:for[ \t]+)?|[ \t]+for[ \t]+)((?:(?:mr|mrs|ms|miss|dr)\.?[ \t]+)?(?:\pL[\pL\'\x{2019}\-]+[ \t]+(?:&[ \t]+)?){0,3}\pL[\pL\'\x{2019}\-]+)(?=[ \t]*(?:[,;\r\n]|\z))/iu', $text, $all, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $all[1] as $k => $who ) {
			$first = (string) strtok( $who[0], " \t" );
			if ( ZEST_Typed_Whose::counts( substr( $text, 0, (int) $all[0][ $k ][1] ), $first ) ) {   // "delivery 30 miles", "trim 20 hedges": nobody is called so
				if ( $first === $who[0] ) {
					continue;
				}
				$who = array( ltrim( substr( $who[0], strlen( $first ) ) ), $who[1] + strlen( $who[0] ) - strlen( ltrim( substr( $who[0], strlen( $first ) ) ) ) );   // "4 faucets Riley Reed"
				if ( ! self::somebody( (array) preg_split( '/\s+/u', (string) preg_replace( '/\A(?:mr|mrs|ms|miss|dr)\.?\s+/iu', '', $who[0] ) ), 1 === preg_match( '/\A(?:mr|mrs|ms|miss|dr)\.?\s/iu', $who[0] ) ) && ! ZEST_Typed_Whose::surely( $who[0] ) ) {
					continue;
				}
				return array( $who[0], rtrim( (string) preg_replace( '/\s+for\s*\z/iu', '', substr( $text, 0, (int) $who[1] ) ) ) . substr( $text, (int) $who[1] + strlen( $who[0] ) ) );
			}
			if ( preg_match( '/(?<![\d.,\p{Sc}])(\d{1,2})[ \t]*\z/u', substr( $text, 0, (int) $all[0][ $k ][1] ), $m ) && (int) $m[1] < 2 * self::LEAST && 1 === preg_match( '/\A\p{Ll}\S*\z/u', $who[0] ) && false === stripos( (string) $all[0][ $k ][0], 'for' ) ) {
				continue;   // "paint the hall, 2 coats": so many of them
			}
			$said = (string) preg_replace( '/\A(?:(?:down|off|deposit|discount|tax|total|up|front|now|each|ea|apiece|piece|cash|flat|installed|delivered|included|upstairs|downstairs|outside|inside|outdoors|indoors|for)[ \t]+)+/iu', '', $who[0] );   // "$100 down Riley Reed"
			$name = (string) preg_replace( '/\A(?:mr|mrs|ms|miss|dr)\.?\s+/iu', '', $said );
			$for  = 1 === preg_match( '/\bfor[ \t]+/iu', substr( (string) $all[0][ $k ][0], 0, strlen( (string) $all[0][ $k ][0] ) - strlen( $who[0] ) ) );
			$paid = $for && 1 === preg_match( '/\pL{3}[ \t]+(?:for[ \t]+|at[ \t]+)?(?:' . preg_quote( self::sign(), '/' ) . '[ \t]*)?\d[\d.,]*(?:[ \t]*(?:each|ea\.?|apiece|total))?[ \t]*\z/iu', substr( $text, 0, (int) $all[0][ $k ][1] ) ) && ZEST_Typed_Whose::no_list_has( $said );   // "tile floor 305 for adeyemi"
			$left = substr( $text, 0, (int) $all[0][ $k ][1] );
			$tall = ! $for && 1 === preg_match( '/\A\p{Lu}\p{Ll}[\pL\'\x{2019}\-]*(?:\s+\p{Lu}\p{Ll}[\pL\'\x{2019}\-]*)?\z/u', $said ) && 1 === preg_match( '/\pL.*\d/su', $left ) && self::may_be_a_name( $said ) && ZEST_Typed_Whose::capital_says( $said, $left );   // "... 300 Pat Example"
			if ( $paid || $tall || self::somebody( (array) preg_split( '/\s+/u', $name ), $name !== $said ) || ZEST_Typed_Whose::is_meant( $said, $for ) ) {
				$left = substr( $text, 0, $said !== $who[0] ? (int) $who[1] + strlen( $who[0] ) - strlen( $said ) : (int) $all[0][ $k ][1] );
				return array( $said, (string) preg_replace( '/(?:\s+for)?\s*\z/iu', '', $left ) . substr( $text, (int) $who[1] + strlen( $who[0] ) ) );
			}
		}
		return null;
	}

	/**
	 * "fix the gate 200 riley reed 14 elm st", "... for the back door Mrs. Reed at 14 Elm St": a name right before the street, and the words
	 * without it; or null. At the beginning it stays where it is ("Riley Reed 14 Elm St ...").
	 *
	 * @return string[]|null
	 */
	private static function before_a_street( string $text ): ?array {
		$whole = ZEST_Typed_Whose::before_its_street( $text );   // all that stands there, from a comma or a price on, is somebody
		if ( $whole ) {
			return $whole;
		}
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) || ! preg_match( '/(?<=[\pL\d%,;])((?:[ \t]+(?!at[ \t])\pL[\pL\'\x{2019}\-]*\.?){1,4})[ \t]*,?[ \t]+(?:at[ \t]+)?(?=\d{1,6}[ \t]+(?:(?!(?:' . ZEST_Typed_Address::NOT_IN . ')[ \t])[\pL\d]+\.?[ \t]+){1,3}?(?:' . ZEST_Typed_Address::SURE . ')\b)/iu', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$w = (array) preg_split( '/[ \t]+/u', trim( $m[1][0] ) );
		for ( $n = min( 3, count( $w ) ); $n > 0; $n-- ) {
			$who    = array_slice( $w, -$n );
			$called = isset( $w[ count( $w ) - $n - 1 ] ) && 1 === preg_match( '/\A(?:mr|mrs|ms|miss|dr)\.?\z/iu', $w[ count( $w ) - $n - 1 ] );
			if ( self::somebody( $who, $called ) ) {
				$name = ( $called ? $w[ count( $w ) - $n - 1 ] . ' ' : '' ) . implode( ' ', $who );
				$from = (int) strrpos( substr( $text, 0, (int) $m[1][1] + strlen( $m[1][0] ) ), $called ? $w[ count( $w ) - $n - 1 ] : $who[0] );
				$line = (string) preg_replace( '/\A.*[\r\n]/su', '', substr( $text, 0, $from ) );
				if ( 1 !== preg_match( '/\d|\bfor\s*\z/iu', $line ) && 1 !== preg_match( '/(?<![\pL\d])' . substr( self::DOES, 3 ), $line ) ) {
					return null;   // nothing was said before it: it begins the line
				}
				return array( $name, (string) preg_replace( '/(?:\s+for)?\s*\z/iu', ' ', substr( $text, 0, $from ) ) . ltrim( substr( $text, (int) $m[1][1] + strlen( $m[1][0] ) ), ", \t" ) );
			}
		}
		return null;
	}

	/** One to three words: is that a person, by the lists of names? $called: "Mrs." stands before it. */
	public static function somebody( array $who, bool $called ): bool {
		foreach ( $who as $x ) {
			if ( 1 !== preg_match( '/\A\pL[\pL\'\x{2019}\-]*\.?\z/u', $x ) || 1 === preg_match( self::DOES, $x ) || 1 === preg_match( self::NO_NAME, $x ) || 1 === preg_match( '/\A(?:of|with|to|in|on|by|and|or|plus|at|for|from|this|that)\z/iu', $x ) || 1 === preg_match( '/\A' . ZEST_Typed_Sums::MONEY_FOR . '\z/iu', $x ) ) {
				return false;
			}
		}
		$end = (string) end( $who );
		if ( ( count( $who ) > 1 && 1 === preg_match( '/\A\p{Ll}/u', $end ) && ( self::is_work( $end ) || ( 3 === count( $who ) && 1 === preg_match( '/\A\p{Lu}/u', $who[1] ) ) ) ) || ( $called && count( $who ) > 1 && 1 === preg_match( '/\A\p{Ll}/u', $end ) && ZDZ_Plain_Words::is_listed( ZDZ_Private::norm( $end ) ) ) ) {
			return false;   // "Mark Wood sink repair", "mrs park sink repair": the sink is no name
		}
		$first = ZDZ_Private::norm( $who[0] );
		$last  = ZDZ_Private::norm( $end );
		if ( $called ) {
			return ZDZ_Plain_Words::is_a_name( $last ) || ZDZ_Plain_Words::only_a_surname( $last );
		}
		if ( ! ZDZ_Plain_Words::is_a_first_name( $first ) ) {
			return false;
		}
		$thing = 1 === preg_match( self::THINGS, $first );
		if ( 1 === count( $who ) ) {
			return ! $thing && ! ZDZ_Plain_Words::is_listed( $first );
		}
		return ZDZ_Plain_Words::only_a_surname( $last ) || ( ! $thing && ZDZ_Plain_Words::is_a_name( $last ) );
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
		if ( '' === $out['name'] && preg_match( '/(?<=\pL)\s+for\s+((\p{Lu}\p{Ll}[\pL\'\-]*)\s+(?:and|&)\s+(\p{Lu}\p{Ll}[\pL\'\-]*)(?:\s+\p{Lu}\p{Ll}[\pL\'\-]*)?)' . $end . '/u', $p, $m, PREG_OFFSET_CAPTURE ) && class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' )
			&& 1 !== preg_match( self::NO_NAME, $m[2][0] ) && 1 !== preg_match( self::NO_NAME, $m[3][0] ) && ! self::is_work( $m[2][0] ) && ! self::is_work( $m[3][0] ) && ( self::somebody( array( $m[2][0] ), false ) || self::somebody( array( $m[3][0] ), false ) ) ) {
			$out['name'] = $m[1][0];   // "paint the fence for Bob and Sue 200"
			$p           = trim( substr( $p, 0, (int) $m[0][1] ) . ' ' . substr( $p, (int) $m[0][1] + strlen( $m[0][0] ) ) );
		}
		if ( '' === $out['name'] && preg_match( '/(?<=\S)\s+for\s+(' . $who . ')' . $end . '/u', $p, $m, PREG_OFFSET_CAPTURE ) && 1 !== preg_match( self::NO_NAME, $m[1][0] )
			&& ( 1 === preg_match( '/\pL/u', substr( $p, 0, (int) $m[0][1] ) ) || self::only_a_price( substr( $p, 0, (int) $m[0][1] ) ) ) ) {
			$out['name'] = $m[1][0];
			$p           = trim( substr( $p, 0, (int) $m[0][1] ) . ' ' . substr( $p, (int) $m[0][1] + strlen( $m[0][0] ) ) );
		}
		if ( '' === $out['name'] && preg_match( '/(?<=[\pL\d])\s+for\s+(\p{Ll}[\pL\'\-]+(?:\s+\p{Ll}[\pL\'\-]+)?)' . $end . '/u', $p, $m, PREG_OFFSET_CAPTURE ) && class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' ) && self::somebody( (array) preg_split( '/\s+/u', $m[1][0] ), false ) ) {
			$out['name'] = $m[1][0];   // "fix gate 200 for riley": by the lists of names
			$p           = trim( substr( $p, 0, (int) $m[0][1] ) . ' ' . substr( $p, (int) $m[0][1] + strlen( $m[0][0] ) ) );
		}
		// "deck stain 850 Bob": a name behind the price
		if ( '' === $out['name'] && preg_match( '/\A(.*\pL.*\s(?:' . preg_quote( self::sign(), '/' ) . '\s*)?\d[\d.,]*(?:\s*(?:each|ea\.?|apiece|total))?)\s+(?:[\-\x{2013}]\s*)?(' . $who . ')\z/su', $p, $m ) && self::may_be_a_name( $m[2] ) && ZEST_Typed_Whose::capital_says( $m[2], $m[1] ) && self::has_price( $m[1] ) ) {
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

	/**
	 * Is the number $n behind these words what a place or a thing is called ("room 12", "unit 204", "sink in room 300", "faucet model 900"),
	 * and no price ("clean house 120", "tile floor 500", "paint the unit 200")?
	 */
	public static function names_a_place( string $words, ?float $n ): bool {
		if ( 1 !== preg_match( ZEST_Typed_Estimate::LABEL, $words, $m ) ) {
			return false;
		}
		$what = rtrim( strtolower( trim( $m[0] ) ), '.' );
		if ( null === $n || in_array( $what, array( 'no', 'nr', 'number', 'size', 'type', 'model', 'grade', 'schedule', 'class', 'version', 'route', 'hwy', 'highway', 'ste', 'apt', 'bldg' ), true )
			|| 1 === preg_match( '/(?:\A(?:the\s+)?|\b(?:in|at|on|for|from|to|inside|near|by)\s+(?:the\s+(?=room|unit|suite|apartment))?)\pL+\.?\s*\z/iu', $words ) ) {
			return true;
		}
		if ( 1 === preg_match( '/\b(?:the|an?|my|our|your|his|her|their|this|that)\s+(?:\pL+\s+){0,2}\pL+\.?\s*\z/iu', $words ) ) {
			return false;
		}
		if ( $n < 20 ) {
			return true;
		}
		return in_array( $what, array( 'apartment', 'unit', 'suite' ), true ) ? $n < 50 || fmod( $n, 5.0 ) > 0 : in_array( $what, array( 'job', 'order', 'estimate', 'invoice' ), true );
	}

	/** "fix fence 200" with its sign, or null: where the number may be something else, it stays a number. */
	private static function end_price( string $p, string $sign ): ?string {
		if ( 1 === preg_match( '/(?:\A|[+&]|\b(?:and|plus)\s)[^\d+&]*\pL\s+(?:x|\x{D7}|qty|quantity)\s+\d[\d.,]*(?:\s+[^\d]*)?\z/iu', $p ) ) {
			return null;   // "hang doors x 20 and trim the hedge": that is how many. "3 doors x 85" says what one costs
		}
		if ( self::may_take( $p ) && preg_match( '/\A(\d[\d.,]*)\s+(\pL.*[^\d\s])\z/su', $p, $m ) && 1 === preg_match( self::DOES, $m[2] ) && 1 !== preg_match( '/(?<![\pL\d])\d{2}/u', $m[2] ) && (float) ZEST_Typed_Estimate::amount( $m[1] ) >= 2 * self::LEAST ) {
			return $sign . $m[1] . ' ' . $m[2];   // "200 fix fence": nobody fixes two hundred of them
		}
		if ( self::may_take( $p ) && preg_match( '/\A([^\d]*\pL)\s+(\d[\d.,]*)(\s+(?:(?:(?:and|plus|with|on|by|next|this|before|after|every|please|pls|call|text|if|when|while|because|but|near|behind|so|she|he|they|who|(?:in|at|to|for|from|over|under|inside|outside|above|below|along|around|across|into|onto)\s+(?:the|my|our|his|her|their|your))(?!\pL)|in\s+(?=(?:hall(?:way)?|kitchen|bath(?:room)?|bedroom|basement|attic|garage|office|yard|living|dining|laundry)\b)(?=\s*))\s*[^\d]+?|thanks?|thx|please|today|tomorrow|tonight|asap|soon)(?:\s+(?:at\s+)?\d{1,2}(?::\d\d)?\s*[ap]\.?m\.?)?)\z/isu', $p, $m ) && (float) ZEST_Typed_Estimate::amount( $m[2] ) >= 2 * self::LEAST && ! self::names_a_place( $m[1], ZEST_Typed_Estimate::amount( $m[2] ) ) && 1 !== preg_match( self::NO_PRICE, $m[1] ) ) {
			return $m[1] . $m[3] . ' ' . $sign . $m[2];   // "fix the fence 200 and paint it"
		}
		if ( self::may_take( $p ) && preg_match( '/\A([^\d]*\pL)\s+(\d[\d.,]*)\s+(\pL[^\d]*|[1-9](?:st|nd|rd|th)\s+[^\d]+|(?:[1-9]|1[0-2])\s+\pL[^\d]*|\d{1,3}\s*' . ZEST_Typed_Estimate::MEASURE . '[^\d]*)\z/isu', $p, $m ) && ZEST_Typed_Run::is_paid( $m[1], rtrim( $m[2], '.,' ), $m[3] ) ) {
			return $m[1] . ' - ' . trim( $m[3] ) . ' ' . $sign . rtrim( $m[2], '.,' );   // "fix the gate 200 new latch": one price for all of it
		}
		if ( ! self::may_take( $p ) || 1 !== preg_match( '/\A(.*\pL.*?)(\s*[\-:=]?\s*)(\d[\d.,]*)(\s*(?:each|ea\.?|apiece|total|for\s+(?:all|both|everything)))?[.,]?\z/isu', $p, $m ) ) {
			return null;
		}
		$n = ZEST_Typed_Estimate::amount( $m[3] );
		if ( preg_match( '/(?<![\pL\d.,x\/\-])\d{3,}(?![\d\pL\/\-])(?!\s*' . ZEST_Typed_Estimate::MEASURE . '|\s+y(?:ea)?rs?\b|(?<=\D(?:19[5-9]\d)|\D(?:20[0-4]\d))\s+\pL)/iu', $m[1] ) ) {
			return null;   // "1500 down 500": two sums, and no telling which one it costs
		}
		if ( null === $n || ( $n < self::LEAST && 1 !== preg_match( '/\d\.\d\d\z/', $m[3] ) && 1 !== preg_match( '/\A\s*(?:each|ea|apiece)/iu', $m[4] ?? '' ) ) || ZEST_Typed_Estimate::is_phone( $m[3] ) || '' === $m[2]
			|| self::names_a_place( $m[1], $n ) || 1 === preg_match( self::NO_PRICE, $m[1] ) || ( $n < 13 && 1 === preg_match( '/\bat\z/iu', $m[1] ) ) || 1 === preg_match( '/#\s*\z/u', $m[1] ) || ( $n >= 1000 && 1 === preg_match( '/\b(?:' . ZEST_Typed_Address::STATES . ')\z/u', $m[1] ) ) || 1 === preg_match( '/\d\s*(?:x|\x{D7})\s*\z/iu', $m[1] . $m[2] ) || 1 === preg_match( '/\b(?:x|\x{D7})\z/iu', $m[1] ) ) {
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
