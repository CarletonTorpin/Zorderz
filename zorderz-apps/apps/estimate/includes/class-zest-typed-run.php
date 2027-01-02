<?php
/**
 * ZEST_Typed_Run - what somebody says in one breath, without a comma, as the things it names, each with its price (ZEST_Typed_Sums):
 *
 *   fix fence 200 paint gate 90              what comes after a price begins the next thing
 *   fix fence 200 and then paint it 90       so does "and", and so does "then"
 *   200 for the gate 60 for the latch        the price first
 *   fix gate 200 and 45 for parts            both of them
 *   the gate is 200, the latch will be 60    "is" is no part of the gate
 *   gate 200 latch 60 total 260              what all of it comes to, and no thing of its own
 *
 * For whoever works alone. Where a number can be something else (a year, a size, how many there are, a room) the words stay together,
 * and the page asks. The words are English. PURE: nothing is looked up, kept or sent.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Typed_Run {

	/** Stands before what all of it comes to: "total 260", "for a total of $260", "= 260", "that's 260". */
	const IN_ALL = '(?:(?:so|and|for|makes?|that(?:[\'\x{2019}]?s|\s+is)|it(?:[\'\x{2019}]?s|\s+is))\s+)*(?:(?:an?|the|my)\s+)?(?:(?:grand|whole|full)\s+)?total(?:\s+(?:price|cost|is|of|will\s+be|would\s+be|comes\s+to))*\s*[:=]?|=|(?:all\s+together|altogether|in\s+all|all\s+in|comes\s+to|makes|that(?:[\'\x{2019}]?s|\s+is))\s*[:=]?';

	/** Behind "200 for ..." these name nothing that was done or sold. */
	const NO_THING = '/\A(?:each|every|all|both|everything|it|this|that|these|those|them|me|you|us|him|her|ones?|two|three|now|today|tomorrow|tonight|next|free|cash|sure|real|whole|entire|total|lot|deposit|tax(?:es)?|price|rest|balance|(?:mon|tues|wednes|thurs|fri|satur|sun)day|january|february|march|april|may|june|july|august|september|october|november|december)\b/iu';

	/** "the gate is 200" says what it costs. Behind these "is" says something else. */
	const NO_COST = 'there|here|it|that|this|these|those|they|what|which|who|he|she|we|you|i|total|price|cost|budget|deposit|number|phone|address|zip|code|house|street|unit|apartment|apt|room|suite|lot|age|size|height|width|length|depth|year|model|today|tomorrow|date|time|customer|name';

	/** No price stands right behind these, and none of them is what was done: "my 2008 van", "the 40 chairs". */
	const BEFORE_A_COUNT = '/\A(?:the|an?|my|our|your|his|her|their|this|that|these|those|all|both|of|with|to|in|on|by|and|or|plus|old|new|big|small|about|approx|approximately|around|over|under|each|every|no|nr|#)\z/iu';

	/** What goes on with the price before it: "$200 for the gate", "$200 total", "$500 down". */
	const GOES_ON = '/\A(?:for|and|plus|with|without|total|altogether|off|down|deposit|upfront|up|to|at|on|if|or|by|every|each|ea|apiece|weekly|biweekly|monthly|a|an|per|in|from|less|minus|now|due|then|dollars?|bucks?|usd|discount|credit|rebate|tax|extra|more|max|min|ish|or|x|\x{D7}|by)\z/iu';

	/** What a price may say of itself: "$45 each", "2.50 a square foot". */
	const TAIL = '(?:each|ea\.?|apiece|total|a\s+(?:piece|pop)|(?:\/|\bper\s|\ban?\s)\s*(?:(?:sq|square|lin|linear|lineal)\.?\s+)?\pL+)';

	/**
	 * The things in one part of a line, as they were typed or as the reader knows them; itself where it is one.
	 *
	 * @return string[]
	 */
	public static function apart( string $p ): array {
		$out = array();
		foreach ( explode( "\n", self::said( $p ) ) as $now ) {
			foreach ( array_merge( array(), ...array_map( array( __CLASS__, 'joined' ), self::then( $now ) ) ) as $bit ) {
				foreach ( self::run_on( $bit ) as $x ) {
					$x     = self::in_all( $x ) ?? self::what_is_done( $x );
					$out[] = (string) preg_replace( '/\A(?=\d[\d.,]*\s+for\s)/iu', ZEST_Any_Words::sign(), $x );   // "300 for ..." is never three hundred of them
				}
			}
		}
		return $out;
	}

	/** The same words without those that only say that a price comes: "the gate is 200", "it will be 60". What costs something that way begins on a new line. */
	private static function said( string $p ): string {
		$sign = preg_quote( ZEST_Any_Words::sign(), '/' );
		$n    = '(?:' . $sign . '\s*)?\d[\d.,]*(?![\d\/])';
		$not  = '(?!\s*(?:%|' . ZEST_Typed_Estimate::MEASURE . '|' . ZEST_Typed_Sums::unit() . '(?![\pL\d])|by\s|x\s*\d))';
		$p    = (string) preg_replace( '/(?<![\d.\pL])\.(\d{1,2})(?![\d.])/u', '0.$1', $p );   // "at .25"
		$it   = '(?:(?:it|that)(?:[\'\x{2019}]?s|\s+is|(?:[\'\x{2019}]ll|\s+will|\s+would)\s+be)|(?:the\s+)?price(?:\s+(?:is|will\s+be))?|(?:i\s+)?(?:(?:will|would)\s+)?(?:charge|quote|say)(?:\s+(?:him|her|them|you))?)';
		$p    = (string) preg_replace( '/\A\s*(?:(?:and|plus|then)\s+)*' . $it . '\s+(?=' . $n . $not . '(?:\s*' . self::TAIL . ')?\s*(?:\z|[+&]|(?:and|plus|then|also)\s|for\s+\pL))/iu', '', $p );   // "charge 200 for the gate"
		$is   = '(?:is|are|it[\'\x{2019}]?s|it\s+is|(?:it\s+)?(?:will|would|should)\s+be|costs?|runs?)\s+(?=' . $n . $not . '(?:\s|\z))';
		$bits = (array) preg_split( '/(?<=\S)(\s+(?:(?:and|plus|then|also|[+&])\s+)*)(?=(?:' . substr( ZEST_Any_Words::DOES, 3, -3 ) . '\s+)?(?:the|my|our|your|his|her)\s+(?:(?!(?:the|an?|my|our|your|his|her|for)\s)\pL+\s+){1,3}?' . $is . ')/iu', $p, -1, PREG_SPLIT_DELIM_CAPTURE );
		$p    = '';
		foreach ( $bits as $i => $x ) {
			$word = 1 === $i % 2 && 1 === preg_match( '/\d/', $p ) && preg_match( '/(\S+)\z/u', $p, $m ) ? $m[1] : 'the';
			$p   .= 1 === preg_match( self::BEFORE_A_COUNT, $word ) || 'for' === strtolower( $word ) || 1 === preg_match( ZEST_Any_Words::DOES, $word ) ? $x : "\n";   // "200 for the gate painting the hall is 60"
		}
		$p    = (string) preg_replace( '/(?<![\pL\d])(?!(?:' . self::NO_COST . ')\s)(\pL{2,})\s+' . $is . '(?=\d{2}[\d.,]*\s*(?:\z|[+&\n]|(?:and|plus|then|also|the|an?|my)\s|' . substr( ZEST_Any_Words::DOES, 3, -3 ) . '\b))/iu', '$1 ' . ZEST_Any_Words::sign(), $p );   // "the hinge is 15": surely a price
		return (string) preg_replace( '/(?<![\pL\d])(?!(?:' . self::NO_COST . ')\s)(\pL{2,})\s+' . $is . '/iu', '$1 ', $p );
	}

	/** "we're going to fix the gate for 200" is "fix the gate for 200" on the customer's paper. */
	private static function what_is_done( string $p ): string {
		$who = '(?:i|we)(?:[\'\x{2019}]?ll|\s+will|[\'\x{2019}]?(?:m|re)?\s+(?:(?:am|are)\s+)?(?:going\s+to|gonna)|\s+(?:need|want|have)\s+to|\s+can)|let[\'\x{2019}]?s|going\s+to|gonna|need\s+to';
		return (string) preg_replace( '/\A\s*(?:(?:ok|okay|alright|so|this\s+is|well|um+|uh+|and|then|also)\s+)*(?:' . $who . ')\s+(?:also\s+)?(?=(?:' . substr( ZEST_Any_Words::DOES, 3, -3 ) . '|put)\b.*\d)/isu', '', $p );
	}

	/** "fix the fence 200 then paint the gate 90": where "then" or "also" stands between two things that have a number each. @return string[] */
	private static function then( string $p ): array {
		$out  = array();
		$open = '';
		$bits = (array) preg_split( '/(\s+(?:(?:and|&|plus)\s+)?(?:then|also)\s+)/iu', (string) preg_replace( '/\A(?:(?:and|plus)\s+)?(?:then|also|finally)\s+(?=\S.*\d)/iu', '', trim( $p ) ), -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $bits as $i => $bit ) {
			if ( 1 === $i % 2 && 1 === preg_match( '/\d/', $open ) && 1 === preg_match( '/\d/', implode( '', array_slice( $bits, $i + 1 ) ) ) ) {
				$out[] = $open;
				$open  = '';
				continue;
			}
			$open .= $bit;
		}
		$out[] = $open;
		return $out;
	}

	/** "toilet 250 and faucet 90 + trap 30": where what stands before "and", "plus", "&" or "+" has its price, and a number comes after. @return string[] */
	private static function joined( string $p ): array {
		$out  = array();
		$open = '';
		$bits = (array) preg_split( '/(\s*[+&]\s*|\s+(?:and|plus)\s+)/iu', trim( $p ), -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $bits as $i => $bit ) {
			$rest = 1 === $i % 2 ? implode( '', array_slice( $bits, $i + 1 ) ) : '';
			if ( '' !== $rest && 1 === preg_match( '/\pL.*\d|\d.*\pL/su', $rest ) && 1 !== preg_match( '/\A(?:\d+\s+(?:\p{Sc}\s*)?\d|(?:19[5-9]\d|20[0-4]\d)\s+(?!(?:for|in|' . ZEST_Typed_Sums::MONEY_FOR . ')(?!\pL))\pL)/iu', $rest ) && self::holds( trim( $open ) ) ) {
				$out[] = trim( $open );
				$open  = '';
				continue;
			}
			$open .= $bit;
		}
		$out[] = trim( $open );
		return $out;
	}

	/** Do these words end with their price, or begin with it? */
	private static function holds( string $p ): bool {
		$sign  = preg_quote( ZEST_Any_Words::sign(), '/' );
		$first = self::first( $p );
		if ( null !== $first && '' === $first[1] ) {
			return true;
		}
		if ( ! preg_match( '/\A(.*?)(' . $sign . '\s*|(?<=\s))(\d[\d.,]*)(\s*' . self::TAIL . ')?\.?\z/isu', $p, $m ) || 1 !== preg_match( '/\pL{2}/u', $m[1] ) ) {
			return false;
		}
		return '' !== trim( $m[2] ) || '' !== trim( $m[4] ?? '' ) || self::ends_a_thing( (array) preg_split( '/\s+/u', trim( $m[1] ) ), rtrim( $m[3], '.,' ), '', 0.0 );
	}

	/** "total 260", "= 260" as the one way the reader knows: "$260 total"; or null. */
	private static function in_all( string $p ): ?string {
		$sign = preg_quote( ZEST_Any_Words::sign(), '/' );
		if ( ! preg_match( '/\A(?|(?:' . self::IN_ALL . ')\s*(?:' . $sign . '\s*)?(\d[\d.,]*)(?:\s*(?:total|altogether|all\s+together|in\s+all))?|(?:' . $sign . '\s*)?(\d[\d.,]*)\s*(?:(?:in\s+)?total|altogether|all\s+together|in\s+all|all\s+in))\.?\z/iu', $p, $m ) ) {
			return null;
		}
		$v = ZEST_Typed_Estimate::amount( rtrim( $m[1], '.,' ) );
		return null !== $v && $v >= ZEST_Any_Words::LEAST ? ZEST_Any_Words::sign() . rtrim( $m[1], '.,' ) . ' total' : null;
	}

	/**
	 * "200 for the gate 60 for the latch paint it 90": "gate $200" and "latch $60", and what is left of the words; or null where no price
	 * stands first, or for something else ("200 for Riley Reed", "60 for each one").
	 *
	 * @return array{ 0: string[], 1: string }|null
	 */
	private static function first( string $p ): ?array {
		$sign = ZEST_Any_Words::sign();
		$s    = preg_quote( $sign, '/' );
		$left = trim( $p );
		$out  = array();
		while ( '' !== $left && preg_match( '/\A(?:(?:[+&]|and|plus)\s+)*(' . $s . '\s*)?(\d[\d.,]*)\s+(?|(?:in\s+|for\s+(?:the\s+|some\s+)?)?((' . ZEST_Typed_Sums::MONEY_FOR . ')(?![\pL\d])(?!\s*(?:at|@|x|\x{D7}|each|ea|apiece|per)(?![\pL]))(?:\s.*)?)|for\s+(?:(?:the|all|both|an?|some|my|our|your|his|her|their)\s+)?((?:\d{1,2}\s+)?\pL.*)())\z/isu', $left, $m ) ) {
			$v     = ZEST_Typed_Estimate::amount( rtrim( $m[2], '.,' ) );
			$known = '' !== $m[4];
			list( $what, $more ) = self::up_to_the_next( $m[3], $m[4] );
			$many  = $known && 1 === preg_match( '/\A\s*(?:' . $s . '\s*)?\d[\d.,]*(?:\s*(?:each|ea|apiece|a\s+piece|per\s)|\s*(?:\z|[+&]|(?:and|plus)\s))/iu', $more );   // "12 parts 5 each"
			if ( $many || '' === $what || null === $v || $v <= 0 || ( '' === $m[1] && $v < ( $known ? 1 : 2 ) * ZEST_Any_Words::LEAST ) || 1 === preg_match( self::NO_THING, $what ) || ( 1 === preg_match( '/\A\p{Lu}\p{Ll}/u', $what ) && ZEST_Any_Words::may_be_a_name( $what ) ) ) {
				break;
			}
			$out[] = $what . ' ' . $sign . rtrim( $m[2], '.,' ) . ( 1 === preg_match( '/\A\d/', $what ) ? ' total' : '' );   // "255 for 3 doors"
			$left  = trim( (string) preg_replace( '/\A(?:(?:[+&]|and|plus)\s+)+/iu', '', trim( $more ) ) );
		}
		return $out ? array( $out, $left ) : null;
	}

	/**
	 * What a price that stands first is for: as far as something to do, or the next price that stands first. '' where a number comes that is
	 * neither. $known: a word that says it alone ("parts").
	 *
	 * @return string[] { what it is for, the words behind it }
	 */
	private static function up_to_the_next( string $words, string $known ): array {
		$w    = (array) preg_split( '/\s+/u', trim( $words ) );
		$sign = preg_quote( ZEST_Any_Words::sign(), '/' );
		$n    = count( $w );
		for ( $i = 1 === preg_match( '/\A\d/', $w[0] ) ? 2 : 1; $i < $n; $i++ ) {
			$rest = implode( ' ', array_slice( $w, $i ) );
			$price = '(?:' . $sign . '\s*)?\d[\d.,]*\s+(?:for\s+\pL|(?:in\s+)?' . ZEST_Typed_Sums::MONEY_FOR . '(?![\pL\d]))';
			if ( 1 === preg_match( ZEST_Any_Words::DOES, $rest ) && 1 !== preg_match( ZEST_Any_Words::DOES, implode( ' ', array_slice( $w, $i + 1 ) ) ) && 1 === preg_match( '/\d/', $rest ) && 1 !== preg_match( self::BEFORE_A_COUNT, $w[ $i - 1 ] ) && 1 !== preg_match( '/\A\S+\s+' . $price . '/iu', $rest ) ) {
				return array( implode( ' ', array_slice( $w, 0, $i ) ), $rest );   // "200 for the gate paint the fence 90", and not "200 for the TV mount 30 for the cable"
			}
			$count = 1 === preg_match( '/\A\d{1,2}\s+\pL{3}.*\d/su', $rest ) && 1 !== preg_match( '/\A\d+\s+(?:' . ZEST_Typed_Estimate::MEASURE . '|' . ZEST_Typed_Sums::unit() . '(?![\pL\d]))/iu', $rest );   // "200 for the gate 2 hinges 30"
			$count = $count || 1 === preg_match( '/\A\pL+\s+\d[\d.,]*\s*' . ZEST_Typed_Sums::unit() . '(?![\pL\d])\s*(?:at|@|x|\x{D7}|' . $sign . ')/iu', $rest );   // "200 for the gate mulch 3 yards at 45"
			$count = $count || ( 1 === preg_match( '/\A' . ZEST_Typed_Sums::MONEY_FOR . '\s.*\d/isu', $rest ) && 1 !== preg_match( self::BEFORE_A_COUNT, $w[ $i - 1 ] ) );   // "200 for the gate labor 3 hours at 35"
			if ( $count || 1 === preg_match( '/\A(?:' . $sign . ')?\d/u', $w[ $i ] ) ) {
				if ( $count || 1 === preg_match( '/\A' . $price . '/iu', $rest ) ) {
					return array( (string) preg_replace( '/\s*(?:[+&]|(?<!\pL)(?:and|plus))\z/iu', '', implode( ' ', array_slice( $w, 0, $i ) ) ), $rest );
				}
				return '' !== $known ? array( $known, trim( substr( trim( $words ), strlen( $known ) ) ) ) : array( '', '' );
			}
		}
		return array( implode( ' ', $w ), '' );
	}

	/**
	 * "fix fence 200 paint gate 90", as it is said to a phone. Only between words that begin with the work and end with a price, and only
	 * where the number can be nothing else: no year, no size, no count of what follows, no place. Else it stays together, and the page asks.
	 *
	 * @return string[]
	 */
	private static function run_on( string $p ): array {
		$sign = preg_quote( ZEST_Any_Words::sign(), '/' );
		$some = '(?:' . $sign . '\s*)?\d[\d.,]*\s*(?:%|percent)?';
		$paid = '(?:' . $sign . '\s*)?\d[\d.,]*(?:\s*' . self::TAIL . ')?';
		$told = '.*(?:' . $sign . '\s*)?\d[\d.,]*\s+(?:for\s+|in\s+|' . ZEST_Typed_Sums::MONEY_FOR . '(?![\pL\d])).*?';   // the price first
		if ( preg_match( '/\A((?=.*\pL).*?\d.*?)\s+((?:' . self::IN_ALL . ')\s*(?:' . $sign . '\s*)?\d[\d.,]*|(?:' . $sign . '\s*)?\d[\d.,]*\s+(?:(?:in\s+)?total|altogether|all\s+together|in\s+all|all\s+in))\.?\z/isu', $p, $m ) && null !== self::in_all( $m[2] ) && ! ( 1 === preg_match( '/\A\D*\d[\d.,]*\s+total\z/iu', $m[2] ) && self::waits( $m[1] ) ) ) {   // "gate 200 latch 60 total 260", and not "gate 200 paint hall 370 total"
			return array_merge( self::run_on( $m[1] ), array( $m[2] ) );
		}
		if ( preg_match( '/\A(.*' . $paid . '|' . $told . ')\s+((?:a\s+)?half\s+(?:down|up\s?front|now)\b.*|(?:with\s+)?' . $some . '\s*(?:down|up\s?front|deposit|off|discount)\b[^\d]*|(?:plus|\+)\s+(?:sales\s+)?tax\b[^\d]*|(?:less|minus|discount(?:\s+of)?|deposit(?:\s+of)?)\s+' . $some . ')\z/isu', $p, $m ) ) {   // "... paint gate 90 half down"
			return array_merge( self::run_on( $m[1] ), array( $m[2] ) );
		}
		if ( preg_match( '/\A(.*' . $paid . ')(\s+(?:for\s+)?(?-i:\p{Lu}\p{Ll}+(?:\s+\p{Lu}\p{Ll}+)?))\z/isu', $p, $m ) && 1 !== preg_match( '/\A\s+(?:each|total|apiece)\z/iu', $m[2] ) ) {   // "... paint gate 90 Riley Reed"
			$all = self::run_on( $m[1] );
			$all[ count( $all ) - 1 ] .= $m[2];
			return $all;
		}
		$first = self::first( $p );
		if ( null !== $first ) {
			return array_merge( $first[0], '' !== $first[1] ? self::run_on( $first[1] ) : array() );
		}
		if ( preg_match_all( '/\s+(?=(?:' . $sign . '\s*)?\d[\d.,]*\s+(?:for\s+\pL|(?:in\s+)?' . ZEST_Typed_Sums::MONEY_FOR . '(?![\pL\d])))/iu', $p, $all, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $all[0] as $at ) {   // "fix gate 200 60 for the latch"
				$left = substr( $p, 0, (int) $at[1] );
				$more = self::holds( $left ) ? self::first( substr( $p, (int) $at[1] ) ) : null;
				if ( null !== $more ) {
					return array_merge( self::run_on( $left ), $more[0], '' !== $more[1] ? self::run_on( $more[1] ) : array() );
				}
			}
		}
		$w    = (array) preg_split( '/\s+/u', $p );
		$n    = count( $w );
		$num  = '/\A(' . $sign . ')?(\d[\d.,]*)(\/\pL+\.?)?\z/u';
		$ends = '/(?:' . $sign . '\s*\d[\d.,]*|\s\d[\d.,]*)(?:\s*' . self::TAIL . ')?\.?\z/iu';
		if ( $n < 4 || 1 !== preg_match( '/\A(?:\d{1,3}\s+)?\pL/u', $p ) || 1 !== preg_match( $ends, $p ) || 1 === preg_match( '/' . ZEST_Typed_Estimate::PHONE . '|' . ZEST_Typed_Estimate::MAIL . '/iu', $p ) ) {
			return array( $p );
		}
		$last = preg_match( '/(\d[\d.,]*)\D*\z/u', $p, $m ) ? (float) ZEST_Typed_Estimate::amount( rtrim( $m[1], '.,' ) ) : 0.0;
		$out  = array();
		$from = 0;
		for ( $i = 1; $i < $n - 1; $i++ ) {
			if ( ! preg_match( $num, $w[ $i ], $m ) ) {
				continue;
			}
			$to  = $i;
			$sq  = '/\A\/?(?:sq|square|lin|linear|lineal)\.?\z/iu';
			$per = (string) ( $m[3] ?? '' );
			if ( 1 === preg_match( '/\A(?:each|ea\.?|apiece)\z/iu', $w[ $i + 1 ] ) || ( 1 === preg_match( '/\Atotal\z/iu', $w[ $i + 1 ] ) && 1 === preg_match( '/\A(?:\d{1,2} )?\pL/u', implode( ' ', array_slice( $w, $i + 2, 2 ) ) ) ) ) {
				$to = $i + 1;
			} elseif ( $i + 2 < $n && 1 === preg_match( '/\A(?:an?|per)\z/iu', $w[ $i + 1 ] ) && 1 === preg_match( '/\A\pL+\.?\z/u', $w[ $i + 2 ] ) ) {
				$to = $i + 2 + ( $i + 3 < $n && 1 === preg_match( $sq, $w[ $i + 2 ] ) ? 1 : 0 );   // "2.50 a square foot"
			} elseif ( 1 === preg_match( $sq, $per ) ) {
				$to = $i + 1;
			}
			$next = $w[ $to + 1 ] ?? '';
			$then = 1 === preg_match( '/\A\d{1,3}\z/', $next ) ? ( $w[ $to + 2 ] ?? '' ) : $next;   // "... 1 door 350"
			if ( 1 !== preg_match( '/\A\pL{2}/u', $then ) || 1 === preg_match( self::GOES_ON, $then ) ) {
				continue;
			}
			$had = array_slice( $w, $from, $i - $from );
			if ( '' === $m[1] . $per && $to === $i && ! self::ends_a_thing( $had, rtrim( $m[2], '.,' ), $next === $then ? implode( ' ', array_slice( $w, $to + 1, 3 ) ) : '', $last ) ) {
				continue;
			}
			if ( 1 !== preg_match( '/\pL{2}/u', implode( ' ', $had ) ) ) {
				continue;
			}
			$out[] = implode( ' ', array_slice( $w, $from, $to - $from + 1 ) );
			$from  = $to + 1;
			$i     = $to;
		}
		$last = implode( ' ', array_slice( $w, $from ) );
		if ( ! $out || 1 !== preg_match( '/\pL{2}.*\d/u', $last ) ) {
			return array( $p );
		}
		$out[] = $last;
		return $out;
	}

	/** "gate 200 paint the hall": what stands last has no price yet. */
	private static function waits( string $p ): bool {
		return 1 === preg_match( '/\A.*\d[\d.,]*(?:\s*' . self::TAIL . ')?(?<rest>[^\d]*)\z/isu', $p, $m ) && 1 === preg_match( '/\pL{2}/u', $m['rest'] )
			&& 1 !== preg_match( '/\A\s*(?:(?:and|plus|then|[+&])\s+)*(?:%|(?:for|in|plus|less|minus|with|off|down|up|half|deposit|tax|discount|percent|each|ea|apiece|total|' . ZEST_Typed_Sums::MONEY_FOR . ')(?![\pL\d]))/iu', $m['rest'] );
	}

	/** "fix the gate 200 new latch": surely the price of it, and not how many there are of what follows ("replace fence 150 pickets")? */
	public static function is_paid( string $had, string $typed, string $next ): bool {
		$w = (array) preg_split( '/\s+/u', trim( $had ) );
		$v = (float) ZEST_Typed_Estimate::amount( $typed );
		return $v >= 2 * ZEST_Any_Words::LEAST && count( $w ) > 1 && ZEST_Any_Words::is_work( $had ) && 1 !== preg_match( '/\A(?:19[5-9]\d|20[0-4]\d)\z/', $typed ) && 1 !== preg_match( ZEST_Any_Words::NO_PRICE, $had ) && 1 !== preg_match( self::GOES_ON, (string) strtok( $next, ' ' ) )
			&& 1 !== preg_match( '/\A(?!upstairs\b|downstairs\b|outdoors\b|indoors\b)\S*(?<![su])s\b/iu', $next ) && 1 !== preg_match( '/\A(?:miles?|minutes?|days?|weeks?|months?|years?|degrees?|psi|seat|story|stories|person|piece|gang|pole|tier|drawer)\b/iu', $next ) && self::ends_a_thing( $w, $typed, 1 === preg_match( '/\A\d/', $next ) ? '' : $next, 0.0 );
	}

	/** Is a number without its sign the price of the words before it? $next: the words that follow, or '' where another count does. $last: what stands at the end. */
	private static function ends_a_thing( array $had, string $typed, string $next, float $last ): bool {
		$v    = ZEST_Typed_Estimate::amount( $typed );
		$unit = ZEST_Typed_Sums::unit();
		if ( null === $v || $v <= 0 || ! $had || ( '' !== $next && 1 === preg_match( '/\A(?:' . ZEST_Typed_Estimate::MEASURE . '|' . $unit . '(?![\pL\d]))/iu', $next ) ) ) {
			return false;
		}
		if ( 1 === preg_match( '/(?:\A|\s)\d[\d.,]*\s*' . $unit . '\s+(?:(?:of\s+)?\pL+\s+){0,2}(?:at|@|x|\x{D7})\z/iu', implode( ' ', $had ) ) ) {
			return true;   // "300 sq ft at 2.50 haul away 120"
		}
		if ( $v < ZEST_Any_Words::LEAST ) {
			return false;
		}
		if ( 1 === preg_match( '/\A(?:at|@|x|\x{D7}|\*|for)\z/iu', (string) end( $had ) ) ) {
			$by = (string) array_pop( $had );
			if ( 1 === preg_match( '/(?:\A|\s)\d+(?:[.,]\d+)?\s*(?:\pL+\s+){0,2}?\pL+\.?\z/u', implode( ' ', $had ) ) ) {
				return true;   // "3 hours at 65 parts 42.50", "2 lamps at 95 1 door at 350"
			}
			if ( 1 !== preg_match( '/\A(?:at|for)\z/iu', $by ) ) {
				return false;   // "fence 6 x 80 300"
			}
		}
		$prev = (string) end( $had );
		if ( ( '' !== $next && $v < 2 * ZEST_Any_Words::LEAST ) || 1 !== preg_match( '/\pL{2}\z/u', $prev ) || 1 === preg_match( self::BEFORE_A_COUNT, $prev ) || ZEST_Any_Words::names_a_place( implode( ' ', $had ), $v )
			|| ( 1 === preg_match( ZEST_Any_Words::DOES, $prev ) && ( 1 === count( $had ) || 1 === preg_match( '/\A(?:and|plus|then|[+&])\z/iu', (string) $had[ count( $had ) - 2 ] ) ) ) ) {   // "hang 24 pictures 10 each", "repair 2008 van 300", "fix the sink and hang 23 hooks"
			return false;
		}
		return ( '' !== $next && 1 === preg_match( ZEST_Any_Words::DOES, $next ) )
			|| '' === $next || $v >= 100 || $v > $last || 1 !== preg_match( '/\A\S*(?<![su])s\b/iu', $next );   // "40 pickets 200" are forty of them, "dog 60 nails 15" are two things
	}
}
