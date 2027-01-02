<?php
/**
 * ZEST_Typed_Parts - what somebody typed in a hurry, part for part, where not every thing has its price.
 *
 *   3 shelves, hang a door, Riley Reed 701 555 0133        two things whose price is asked for, and the customer
 *   11 chairs                                              eleven of them, and no house number
 *   hang a door 90                                         beside one that has its price
 *   mow lawn Riley Reed                                    whose it is, behind the work
 *   labor 3 hours                                          three times what an hour costs, and that is asked for
 *   4 frames, 2 are 24x36, in white                        one thing, and more about it
 *
 * ZEST_Typed_Estimate::read() knows work by its price, or by the price list, and takes the lines above it for the customer's: right for a
 * team, whose list is full. Somebody who works alone often has neither, and "3 shelves" became an address. Here the words were made ready
 * first (ZEST_Any_Words::ready()): the street is out of them, often the name too, and each part stands by itself. So what is no number, no
 * email address, and no name is work.
 *
 * PURE but for the customers they wrote to before (ZEST_Usual::customer_called()).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Typed_Parts {

	/**
	 * @param array         $any     As ZEST_Any_Words::ready() says it.
	 * @param callable      $is_item ( string $words ): string, for ZEST_Typed_Estimate::phrase().
	 * @param callable|null $units   ( string $words ): string[], the same.
	 * @return array As ZEST_Typed_Estimate::read() says it.
	 */
	public static function read( array $any, callable $is_item, ?callable $units, int $uid ): array {
		$who  = array_fill_keys( ZEST_Typed_Estimate::FIELDS, '' );
		$all  = self::pieces( (string) $any['text'] );
		$told = '';
		foreach ( $all as $i => $x ) {
			if ( 'words' !== $x[0] ) {
				$who[ $x[0] ] = '' !== $who[ $x[0] ] ? $who[ $x[0] ] : $x[1];
				continue;
			}
			$town = preg_match( '/\A(.*\pL)[\s.]+(' . ZEST_Typed_Address::STATES . ')\s+(\d{5}(?:-\d{4})?)\z/u', $x[1], $m );   // "Fargo ND 58102"
			$code = ! $town && preg_match( '/\A(?:(\p{Lu}{2})\s+)?(\d{5}(?:-\d{4})?)\z/u', $x[1], $m ) && ( '' !== $any['street'] || '' !== $m[1] || ( $i > 0 && 'work' !== self::kind( $all[ $i - 1 ][1], $uid ) ) );
			if ( $town || $code ) {
				$who['city']  = $town ? $m[1] : $who['city'];
				$who['state'] = '' !== $m[ $town ? 2 : 1 ] ? $m[ $town ? 2 : 1 ] : $who['state'];
				$who['zip']   = $m[ $town ? 3 : 2 ];
				unset( $all[ $i ] );
			} elseif ( '' === (string) $any['street'] && '' === $who['street'] && 1 === preg_match( '/\A\d{1,6}\s+(?:[NSEW]\.?\s+)?\pL[\pL\'\-]*(?:\s+\pL[\pL\'\-]*)?(?<!s)\z/iu', $x[1] ) && 'town' === self::kind( (string) ( $all[ $i + 1 ][1] ?? '' ), $uid ) ) {
				$who['street'] = $x[1];   // "14 Elm, Fargo"
				unset( $all[ $i ] );
			}
		}
		$all = array_values( $all );
		$top = (array) preg_split( '/[\r\n;]+/', (string) $any['text'], 2 );
		$at  = '' === (string) $any['name'] ? self::whose( $all, $uid, isset( $top[1] ) && trim( $top[0] ) === ( $all[0][1] ?? '' ) ) : -1;
		if ( $at >= 0 ) {
			$who['name'] = self::name( $all[ $at ][1], $uid );
			$told        = 'maybe' === self::kind( $all[ $at ][1], $uid ) && ! self::beside( $all, $at ) ? $who['name'] : '';
			unset( $all[ $at ] );
		}
		$out = array();
		foreach ( $all as $x ) {
			if ( 'words' !== $x[0] ) {
				continue;
			}
			if ( '' === $who['city'] && '' === (string) $any['city'] && 1 !== preg_match( '/\d/', $x[1] ) && self::town( $x[1], $who ) ) {
				continue;
			}
			if ( '' === $who['name'] . $any['name'] ) {
				list( $x[1], $who['name'] ) = self::behind( $x[1], $uid );
			}
			$last = count( $out ) - 1;
			if ( $last >= 0 && self::is_more( $x[1] ) ) {
				$out[ $last ]['words'] .= ', ' . $x[1];
				continue;
			}
			foreach ( self::apart( $x[1] ) as $one ) {
				$got = ZEST_Typed_Estimate::in_part( self::plainly( $one, $part ), $is_item, $units );
				if ( $part > 0 && 1 === count( $got ) ) {
					$got[0]['qty'] = $part;   // "half an hour of labor"
				}
				$out = array_merge( $out, $got );
			}
		}
		return array( 'customer' => $who, 'phrases' => $out, 'left' => array(), 'named' => $told );
	}

	/** "2 are 24x36", "in white", "with brackets", "200 sq ft": more about what stands before it, and no work of its own. */
	private static function is_more( string $s ): bool {
		return false === strpos( $s, ZEST_Any_Words::sign() ) && ( 1 === preg_match( '/\A(?:(?:\d{1,3}|one|two|three|four|five|six|both|all|each|the\s+(?:rest|others?))\s+(?:are|is|were|was|have|has|needs?|in|with)|in|with|without|including|on|at|from)(?!\pL)\s*\S/iu', $s )
			|| ( 1 === preg_match( '/\A\d[\d.,]*\s*(' . ZEST_Typed_Sums::unit() . ')\z/iu', $s, $m ) && 1 !== preg_match( '/\A(?:h|d)/i', $m[1] ) ) );
	}

	/** The same words, where nothing says what it costs: "two doors" are 2, "a door" is a door, and "labor 3 hours" is three times what one costs. */
	private static function plainly( string $s, ?float &$part = null ): string {
		$part = 0.0;
		if ( false !== strpos( $s, ZEST_Any_Words::sign() ) || 1 === preg_match( '/(?<!\pL)(?:at|@)\s*\d/iu', $s ) ) {
			return $s;
		}
		$s = self::in_digits( $s );
		$s = (string) preg_replace( '/\Aan?\s+(?!(?:lot|few|bit|little|couple|pair|set|bunch|day|week|month|hour|half)\b)(?=\pL{2})/iu', '', $s );
		foreach ( ZEST_Own_Prices::counts( $s ) as list( $many, $unit, , $rest ) ) {
			if ( in_array( $unit, array( 'hour', 'day' ), true ) && 1 !== preg_match( '/\d/', $rest ) && $many > 0 ) {
				$part = floor( $many ) === $many ? 0.0 : $many;
				return ( '' !== $rest ? $rest : 'Labor' ) . ' (per ' . $unit . ')' . ( $part > 0 ? '' : ' x ' . $many );
			}
		}
		return $s;
	}

	/** "two doors" are 2 of them. */
	private static function in_digits( string $s ): string {
		return preg_match( '/\A(' . ZEST_Typed_Estimate::WORD_COUNT . ')\s+(?!(?:more|times?|last|of|off|side|by|and|or|to|' . ZEST_Typed_Estimate::WORD_COUNT . ')\b)(?=(\d)?)/iu', $s, $m )
			? ZEST_Typed_Estimate::WORDS[ strtolower( (string) preg_replace( '/\s+/', ' ', $m[1] ) ) ] . ( isset( $m[2] ) ? ' x ' : ' ' ) . substr( $s, strlen( $m[0] ) ) : $s;
	}

	/** Each part by itself: array( 'phone', 'email' or 'words', what it says ). @return array<int,string[]> */
	private static function pieces( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( '/[\r\n;]+|,(?!(?<=\d,)\d)/', $text ) as $p ) {
			$p = trim( (string) $p );
			if ( ZEST_Typed_Estimate::is_phone( $p ) ) {
				$out[] = array( 'phone', $p );
				continue;
			}
			$from = 0;
			preg_match_all( '/' . ZEST_Typed_Estimate::MAIL . '|' . ZEST_Typed_Estimate::PHONE . '(?:\s*(?:x|ext\.?)\s*\d{1,6}\b(?!\s*\pL))?(?!\d)/iu', $p, $m, PREG_OFFSET_CAPTURE );
			foreach ( $m[0] as list( $is, $at ) ) {
				$out[] = array( 'words', substr( $p, $from, $at - $from ) );
				$out[] = array( false !== strpos( $is, '@' ) ? 'email' : 'phone', trim( $is, " \t.'" ) );
				$from  = $at + strlen( $is );
			}
			$out[] = array( 'words', substr( $p, $from ) );
		}
		$out = array_map( static function ( array $x ): array { return array( $x[0], 'words' === $x[0] ? trim( $x[1], " \t,:!?" ) : $x[1] ); }, $out );
		return array_values( array_filter( $out, static function ( array $x ): bool { return 1 === preg_match( '/[\pL\d]/u', $x[1] ); } ) );
	}

	/**
	 * "hang a door and install shelves x 4", "3 shelves and a door": two things, where one of them says how many, and the other what to do
	 * or that it is one more. "Paint the hall and 2 doors", "2 doors and frames" stay one.
	 *
	 * @return string[]
	 */
	private static function apart( string $s ): array {
		$cut = (array) preg_split( '/(\s*[+&]\s*|\s+(?:and|plus)\s+)/iu', $s, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( count( $cut ) < 3 || false !== strpos( $s, ZEST_Any_Words::sign() ) ) {
			return array( $s );
		}
		$does = static function ( string $t ): bool { return 1 === preg_match( ZEST_Any_Words::DOES, $t ) && 1 !== preg_match( '/\A\pL+s(?!\pL)/u', $t ); };   // "frames" are a thing
		$tail = '/\A(.*\pL)\s+x\s+(\d{1,3})\z/isu';
		$time = '/(?<![\pL\d.,])\d+(?:[.,]\d+)?\s*(?:h(?:ou)?rs?|h|days?)(?![\pL\d])/iu';   // "labor 3 hours and materials": the hours are of one of them
		$out  = array( self::in_digits( (string) $cut[0] ) );
		for ( $i = 1; $i + 1 < count( $cut ); $i += 2 ) {
			$left  = (string) end( $out );
			$right = self::in_digits( (string) $cut[ $i + 1 ] );
			$many  = 1 === preg_match( '/\A\d{1,3}\s+\pL/u', $left ) || 1 === preg_match( $tail, $left );
			if ( 1 === preg_match( $time, $left ) || 1 === preg_match( $time, $right ) || ( $does( $right ) ? $many || 1 === preg_match( '/\A\S+\s+\d{1,3}\s+\pL/u', $right ) || 1 === preg_match( $tail, $right ) : ( 1 === preg_match( $tail, $left ) || ! $does( $left ) ) && ( 1 === preg_match( '/\A\d{1,3}\s+\pL/u', $right ) || 1 === preg_match( $tail, $right ) || ( $many && 1 === preg_match( '/\A(?:an?|one|the|some|new)\s/iu', $right ) ) ) ) ) {
				$out[] = $right;
			} else {
				$right                     = (string) preg_replace( $tail, '$2 $1', $right );   // "paint the hall and doors x 2": of the doors, not of all of it
				$out[ count( $out ) - 1 ] .= $cut[ $i ] . $right;
			}
		}
		return $out;
	}

	/** Which of them says whose it is: the surest, or -1. $top: the first one has a line for itself, above the others. */
	private static function whose( array $all, int $uid, bool $top ): int {
		$sure = array();
		foreach ( $all as $i => $x ) {
			$kind = 'words' === $x[0] ? self::kind( $x[1], $uid ) : 'work';
			$kind = 'town' === $kind ? 'work' : $kind;
			$n    = 'called' === $kind ? 6 : ( 'name' === $kind ? 4 : ( 'work' !== $kind && ( self::beside( $all, $i ) || ( $top && 0 === $i ) ) ? 3 : ( 'maybe' === $kind ? 1 : 0 ) ) );
			if ( $n > 0 ) {
				$sure[ $i ] = $n + ( 4 === $n && self::beside( $all, $i ) ? 1 : 0 );
			}
		}
		$best = $sure ? max( $sure ) : 0;
		$are  = array_keys( $sure, $best, true );
		return ! $are || ( 1 === $best && count( $are ) > 1 ) ? -1 : $are[0];   // two that are only written like names: neither is guessed
	}

	/** Does a phone number or an email address stand right beside this one? */
	private static function beside( array $all, int $i ): bool {
		return 'words' !== ( $all[ $i + 1 ][0] ?? 'words' ) || 'words' !== ( $all[ $i - 1 ][0] ?? 'words' );
	}

	/** 'called': they say so, or wrote to them before; 'name': nobody would say that of work; 'town'; 'maybe': it is written like a name; 'word': it may be one; 'work'. */
	private static function kind( string $s, int $uid ): string {
		if ( 1 === preg_match( '/\d/', $s ) || str_word_count( $s ) > 6 ) {
			return 'work';
		}
		if ( 1 === preg_match( ZEST_Typed_Estimate::SAYS_WHO, $s ) || '' !== ZEST_Usual::customer_called( $s, $uid ) ) {
			return 'called';
		}
		if ( ZEST_Typed_Whose::just_a_thing( $s ) ) {
			return 'work';
		}
		if ( ZEST_Typed_Whose::surely( $s ) && ! ZEST_Any_Words::is_work( $s ) ) {
			return 'name';
		}
		$who = array( 'state' => '' );
		if ( self::town( $s, $who ) ) {
			return 'town';
		}
		if ( ZEST_Typed_Estimate::reads_like_a_name( $s ) && ! ZEST_Any_Words::is_work( $s ) ) {
			return 'maybe';
		}
		return ZEST_Any_Words::may_be_a_name( $s ) ? 'word' : 'work';
	}

	/** "customer: Riley Reed" is Riley Reed, and "mike" is Mike Alvarez, where they wrote to him before. */
	private static function name( string $s, int $uid ): string {
		$s     = (string) preg_replace( ZEST_Typed_Estimate::SAYS_WHO, '', $s );
		$known = ZEST_Usual::customer_called( $s, $uid );
		return '' !== $known ? $known : $s;
	}

	/** "Fargo", "Fargo ND": the town, where no street stands before it. */
	private static function town( string $s, array &$who ): bool {
		$state = preg_match( '/\A(.*\pL)[\s.]+(' . ZEST_Typed_Address::STATES . ')\z/u', $s, $m ) ? $m[2] : '';
		$city  = '' !== $state ? $m[1] : $s;
		if ( ! ZEST_Typed_Address::is_town( $city ) ) {
			return false;
		}
		$who['city']  = $city;
		$who['state'] = '' !== $state ? $state : $who['state'];
		return true;
	}

	/** "mow lawn Riley Reed": array( the work, whose it is ), the second '' where nobody is named behind it. */
	private static function behind( string $s, int $uid ): array {
		$w = (array) preg_split( '/\s+/u', $s );
		for ( $n = min( 3, count( $w ) - 2 ); $n > 0; $n-- ) {
			$who  = implode( ' ', array_slice( $w, -$n ) );
			$work = implode( ' ', array_slice( $w, 0, -$n ) );
			if ( in_array( self::kind( $who, $uid ), array( 'called', 'name' ), true ) && ! ZEST_Typed_Whose::counts( $work, $who ) && ( ZEST_Any_Words::is_work( $work ) || 1 === preg_match( '/\d/', $work ) ) && 1 !== preg_match( '/(?<!\pL)(?:the|an?|my|his|her|their|our|your|of|with|and|or|in|on|at|from|new|old)\z/iu', $work ) ) {
				return array( (string) preg_replace( '/\s+for\z/iu', '', $work ), self::name( $who, $uid ) );
			}
		}
		return array( $s, '' );
	}
}
