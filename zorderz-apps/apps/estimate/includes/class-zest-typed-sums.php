<?php
/**
 * ZEST_Typed_Sums - how somebody in a hurry says what work costs, made ready for the reader (ZEST_Any_Words, ZEST_Typed_Estimate):
 *
 *   3h x 65 · labor 2.5 hrs @ 60             hours at a rate
 *   paint fence 300 sq ft at 2.50            so many of a measure, each at a price
 *   hang 3 doors, 85 a piece · paint 3 rooms 250 a room       for each one
 *   install 40 ft of gutter 9 a foot · 2 yards of gravel 45 a yard       a price that says what one of them is
 *   labor 60/hr · sand the floor 3 per sq ft       and nobody said how many: the page asks
 *   fix gate 200, discount 20 · less $20 · 20 off       an amount that comes off
 *   fix gate 200, 10% off · less 10%         a part that comes off: worked out once every line has its price
 *   fix gate 200 plus tax                    a tax, and nobody said how much: the page asks
 *   deck 400, 100 down · half up front       a deposit: no line, and a sentence for the customer
 *   hang 3 doors at 85 · 3 doors for 255     "at" is for each one, and "for" is for all of them
 *
 * Where no comma stands between two things, ZEST_Typed_Run takes them apart first.
 *
 * For whoever works alone. The words are English; anything else goes through as it was typed. PURE: nothing is looked up, kept or sent.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Typed_Sums {

	/** What work is counted by, and what one of them is called: the first that fits. */
	const UNITS = array(
		'h(?:ou)?rs?|h'                                          => 'hour',
		'days?'                                                  => 'day',
		'sq(?:uare)?\.?\s*(?:ft|feet|foot)\.?|sqft|sf'           => 'sq ft',
		'sq(?:uare)?\.?\s*(?:yards?|yds?)\.?'                    => 'sq yd',
		'(?:lin(?:ear|eal)?\.?\s*)(?:ft|feet|foot)\.?|lf'        => 'linear ft',
		'feet|foot|ft\.?'                                        => 'ft',
		'cu(?:bic|\.)?\s*(?:yards?|yds?)\.?'                     => 'cubic yard',
		'yards?|yds?\.?'                                         => 'yard',
		'gallons?|gal\.?'                                        => 'gallon',
		'bags?'                                                  => 'bag',
		'sheets?'                                                => 'sheet',
		'loads?'                                                 => 'load',
		'bundles?'                                               => 'bundle',
		'miles?'                                                 => 'mile',
	);

	/** What a number before it costs, and never how many: "200 labor, 50 parts". */
	const MONEY_FOR = '(?:labou?r|work|parts|materials?|supplies|permits?|delivery|shipping|travel|mileage|fuel|gas|disposal|hauling|(?:trip|dump|service|delivery|permit|travel|setup|call)\s?(?:fees?|charges?|out)?)';

	/** A length or an area at this much is the price of all of it: "300 sq ft at 450". */
	const ALL_OF_IT = 100;

	/** What is carried or paid one by one: "3 loads at 140" is 140 for each. */
	const ONE_BY_ONE = array( 'hour', 'day', 'load', 'bag', 'sheet', 'bundle', 'gallon', 'yard', 'cubic yard' );

	/** And as many of a measure for less than this cannot be the price of all of it: "driveway 800 sq ft 0.25". */
	const ONE_OF_MANY = array( 50, 10 );

	/** So many of them and no word for the work: "30 miles at 0.70" is a line that says "Miles". */
	const BY_ITSELF = array( 'hour' => 'Hours', 'day' => 'Days', 'mile' => 'Miles', 'sq ft' => 'Square feet', 'sq yd' => 'Square yards', 'linear ft' => 'Linear feet', 'ft' => 'Feet', 'cubic yard' => 'Cubic yards', 'yard' => 'Yards', 'gallon' => 'Gallons', 'bag' => 'Bags', 'sheet' => 'Sheets', 'load' => 'Loads', 'bundle' => 'Bundles' );

	/**
	 * The same words, as the reader knows them. $out gets off: a percentage that comes off; deposit: { amount } or { percent }; tax: one
	 * without a number, where nobody said how much; rate: the lines of which nobody said how many, and what to ask for ("hours").
	 */
	public static function take( string $text, array &$out ): string {
		$lines   = (array) preg_split( '/([\r\n;]+)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$changed = false;
		foreach ( $lines as $i => $line ) {
			if ( 1 === $i % 2 ) {
				continue;
			}
			$keep = array();
			$one  = self::one_breath( $line );
			$new  = $one !== $line;
			foreach ( (array) preg_split( '/,(?!(?<=\d,)\d)/', $one ) as $p ) {
				$now = '' !== trim( $p ) ? array() : array( $p );
				foreach ( '' !== trim( $p ) ? ZEST_Typed_Run::apart( trim( $p ) ) : array() as $one ) {
					$now = array_merge( $now, self::part( $one, $out ) );
				}
				$new = $new || array( trim( $p ) ) !== array_map( 'trim', $now );
				foreach ( $now as $x ) {
					$keep[] = $x;
				}
			}
			if ( $new ) {
				$lines[ $i ] = implode( ', ', array_filter( array_map( 'trim', $keep ), 'strlen' ) );
				$changed     = true;
			}
		}
		return $changed ? trim( implode( '', $lines ) ) : $text;
	}

	/** "labor 65 an hour, about 3 hours" and "fence, 40 ft, 12 a foot": how many of them stands beside the price of one, and belongs to it. */
	private static function one_breath( string $line ): string {
		$sign = ZEST_Any_Words::sign();
		$s    = '(?:' . preg_quote( $sign, '/' ) . '\s*)?';
		foreach ( array_keys( self::UNITS ) as $unit ) {
			$price = $s . '(\d[\d.,]*)\s*(?:\/|\bper\b|\ban?\b)\s*(' . $unit . ')(?![\pL\d])';
			$many  = '(\d+(?:[.,]\d+)?)\s*(' . $unit . ')(?![\pL\d])';
			$line  = (string) preg_replace( '/(?<![\d.,])' . $price . '\s*,?\s*(?:(?:for|about|around|approx\.?|approximately|roughly|maybe|probably|x|times|say)\s+)*' . $many . '(?=\s*(?:\z|[,+&.]|(?:and|plus|then)\s))/iu', '$3 $4 at ' . str_replace( '$', '\\$', $sign ) . '$1 per $2', $line );
			$line  = (string) preg_replace( '/((?:\A|,|[+&]|(?<=\s)(?:and|plus|then)\s)\s*\pL[^\d,]*?)\s*,\s*' . $many . '\s*,?\s*(?=' . $price . ')/iu', '$1 $2 $3 ', $line );
			$line  = (string) preg_replace( '/(?<![\d.,])' . $many . '\s*,\s*(?=' . $price . ')/iu', '$1 $2 ', $line );
		}
		return $line;
	}

	/** "Paint fence (per sq ft)", 300 of them, as somebody says it: "Paint fence (300 sq ft)". '' where the words name no measure. */
	public static function measured( string $what, float $many ): string {
		if ( $many <= 0 || ! preg_match( '/\A(.*\S)\s+\(per ([a-z ]+)\)\z/su', $what, $m ) || ! in_array( $m[2], self::UNITS, true ) ) {
			return '';
		}
		$n = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $many, floor( $many ) === $many ? 0 : ( round( $many, 1 ) === $many ? 1 : 2 ) ) : (string) $many;   // "2.5 hours"
		return $m[1] . ' (' . $n . ' ' . $m[2] . ( 1.0 === $many || 1 === preg_match( '/(?:ft|yd)\z/', $m[2] ) ? '' : 's' ) . ')';
	}

	/** What counts the work ("hours", "sq ft"), for a pattern. */
	public static function unit(): string {
		return '(?:' . implode( '|', array_keys( self::UNITS ) ) . ')';
	}

	/** One thing between two commas, as what it comes to: itself, in other words, two of them, or nothing. @return string[] */
	private static function part( string $p, array &$out ): array {
		$sign = ZEST_Any_Words::sign();
		$s    = '(?:' . preg_quote( $sign, '/' ) . '\s*)?';
		if ( null === $out['tax'] && preg_match( '/\s*(?:\+|\b(?:plus|and|before|excluding|excl)\b\.?)\s*(?:the\s+|any\s+)?(?:sales\s+)?tax(?:es)?\s*\.?\z|\A\s*(?:sales\s+)?tax(?:es)?\s*\.?\z/iu', $p, $m ) && 1 !== preg_match( '/%/', $m[0] ) ) {
			$out['tax'] = array( 'name' => 'Sales tax', 'percent' => 0.0 );
			$p          = trim( substr( $p, 0, -strlen( $m[0] ) ) );
			if ( '' === $p ) {
				return array();
			}
		}
		$p    = self::deposit( $p, $out, $s );
		if ( '' === $p ) {
			return array();
		}
		$unit = self::unit();
		$p    = (string) preg_replace( '/\A' . $s . '(\d[\d.,]*)\s*(?:\/|\ban?\b|\bper\b)\s*' . $unit . '\s+(?:for|x|times)\s+(\d+(?:[.,]\d+)?)\s*(' . $unit . ')(?![\pL\d])\s*(?:(?:of|for)\s+)?([^\d]*)\z/iu', '$2 $3 $4 at ' . $sign . '$1', $p );   // "65 an hour for 3 hours"
		$p    = (string) preg_replace( '/\A(\d{1,3}\s+\pL[^\d]*\pL)\s+for\s+' . $s . '(\d[\d.,]*)\z/iu', '$1 ' . $sign . '$2 total', $p );   // "3 doors for 255"
		$p    = (string) preg_replace( '/\A(\d{1,3}\s+\pL(?:(?!\s(?:and|plus)\s)[^\d+&])*\pL)\s+(?:x|\x{D7}|\*)\s*' . $s . '(\d[\d.,]*)\z/iu', '$1 ' . $sign . '$2 each', $p );   // "3 doors x 85", and not "9 doors + lamps x 10"
		if ( ! $out['off'] && preg_match( '/(?:\A|[\s\-\x{2013}]+)(?:(?:less|minus|with|plus|and)\s+)?(?:a\s+)?(\d{1,2}(?:\.\d+)?)\s*(?:%|percent)\s*(?:off|(?:(?!off\b)\pL+\s+){0,2}discount)\b(?:\s+(?:for\s+\pL.*|(?:the\s+)?(?:total|price|whole\s+\pL+)|everything|all))?\s*\.?\z|(?:\A|\s+)(?:less|minus|(?:\pL+\s+)?discount(?:\s+of)?)\s*:?\s*(\d{1,2}(?:\.\d+)?)\s*(?:%|percent)(?:\s+for\s+\pL+(?:\s+\pL+)?)?\s*\z/iu', $p, $m, PREG_OFFSET_CAPTURE ) ) {
			$out['off'] = (float) ( '' !== ( $m[1][0] ?? '' ) ? $m[1][0] : $m[2][0] );
			$p          = trim( substr( $p, 0, (int) $m[0][1] ) );
			if ( '' === $p ) {
				return array();
			}
		}
		if ( preg_match( '/\A(.*\d.*?)\s+(?:minus|less)\s+' . $s . '(\d[\d.,]*)\z/isu', $p, $m ) ) {   // "fix the gate 200 minus 20"
			return array( $m[1], 'discount ' . $sign . $m[2] );
		}
		$p   = (string) preg_replace( '/\A(\d[\d.,]*)\s+off\z/iu', $sign . '$1 off', $p );
		$p   = (string) preg_replace( '/\Acredit\s+(?:of\s+)?' . $s . '(\d[\d.,]*)\z/iu', 'discount ' . $sign . '$1', $p );
		$p   = (string) preg_replace( '/\A((?:\pL+\s+)?(?:discount|rebate|coupon)(?:\s+of)?|less|minus)\s*:?\s*(\d[\d.,]*)\z/iu', '$1 ' . $sign . '$2', $p );   // also a small one: "discount 5"
		$p   = (string) preg_replace( '/(\d[\d.,]*)\s*(?:a\s+(?:piece|pop)|per\s+piece|\/\s*(?:pc|piece|ea|each))\b\.?(?=\s*(?:\z|[+&]|(?:and|plus)\s))/iu', '$1 each', $p );
		$p   = (string) preg_replace_callback( '/(\b\d{1,3}\s+(?:\pL+\s+){0,2}?)(\pL{3,}?)(e?s)\b(.*?\d[\d.,]*)\s*(?:\ban?\s|\bper\s|\/)\s*\2\b\.?(?=\s*(?:\z|[+&]|(?:and|plus)\s))/iu', static function ( array $m ) use ( $sign, $s ): string {
			return self::counted( trim( $m[0] ), $sign, $s ) !== trim( $m[0] ) ? $m[0] : $m[1] . $m[2] . $m[3] . $m[4] . ' each';   // a measure is counted below
		}, $p );
		$p   = (string) preg_replace_callback( '/(?<![\d.,])(\d[\d,]*)\s*(sq(?:uare)?\.?\s*(?:ft|feet|foot|yards?|yds?)\.?|sqft|sf|(?:lin(?:ear|eal)?\.?\s*)?(?:ft|feet|foot)\.?|lf|miles?)(?![\pL\d])((?:\s+\pL[^\d]*?)?)\s+' . $s . '(\d[\d.,]*)\z/iu', static function ( array $m ) use ( &$out, $p ): string {
			if ( (float) str_replace( ',', '', $m[1] ) < self::ONE_OF_MANY[0] || (float) ZEST_Typed_Estimate::amount( rtrim( $m[4], '.,' ) ) >= self::ONE_OF_MANY[1] || 1 === preg_match( '/(?:\A|\s)(?:at|x|\x{D7}|@|\*|for|total)\s*\z/iu', $m[3] ) ) {
				return $m[0];
			}
			$out['at'][] = $p;
			return $m[0] . ' per ' . $m[2];
		}, $p );
		$p   = (string) preg_replace_callback( '/\A([^\d]*\pL{2,})\s+(\d{1,3})\s+(?:(?:at|@|x|\x{D7})\s*)?' . $s . '(\d[\d.,]*)\s*(?:each|ea\.?|apiece)\z/iu', static function ( array $m ) use ( $sign ): string {
			return 1 === preg_match( ZEST_Any_Words::NO_PRICE, $m[1] ) || ZEST_Any_Words::names_a_place( $m[1], (float) $m[2] ) || (int) $m[2] < 2 ? $m[0] : $m[1] . ' x ' . $m[2] . ' ' . $sign . rtrim( $m[3], '.,' ) . ' each';   // "wash windows 12 at 8 each"
		}, $p );
		$p   = (string) preg_replace( '/\A(\pL.*\pL)\s+(?:for\s+)?(?:an?\s+)?total(?:\s+(?:of|is))?\s*[:=]?\s*' . $s . '(\d[\d.,]*)\z/isu', '$1 ' . $sign . '$2 total', $p );   // "hang 3 doors total 255"
		if ( preg_match( '/\A([^\d]*\pL(?<!\sx)\s+(\d{1,2})\s+((?:(?!\s(?:and|plus)\s)[^\d+&])*\pL))\s+(?:at|x|\x{D7}|\*)\s+(' . preg_quote( $sign, '/' ) . '\s*)?(\d[\d.,]*)\z/iu', $p, $m ) && (int) $m[2] > 1 && 1 !== preg_match( '/\A(?:' . ZEST_Typed_Estimate::MEASURE . '|' . $unit . '(?![\pL\d]))/iu', $m[3] )
			&& ( '' !== $m[4] || (float) ZEST_Typed_Estimate::amount( rtrim( $m[5], '.,' ) ) >= 13 || false !== strpos( rtrim( $m[5], '.,' ), '.' ) ) ) {   // "hang 3 doors at 85"; "at 9" may be the time
			$out['at'][] = $p;
			$p           = $m[1] . ' ' . $sign . rtrim( $m[5], '.,' ) . ' each';
		}
		$p   = (string) preg_replace( '/\A(.*\pL.*?)\s+(' . $s . '\d[\d.,]*\s*(?:\/|\bper\b|\ban?\b)\s*' . $unit . ')\s+(installed|delivered|hauled|spread)\s*\.?\z/iu', '$1 $3 $2', $p );   // "mulch 40 a yard delivered"
		$bit = (array) preg_split( '/(\s*[+&]\s*|\s+(?:and|plus)\s+)/iu', $p, -1, PREG_SPLIT_DELIM_CAPTURE );   // "labor 3h x 65 plus parts 18": what has a rate stands by itself
		$all = array( '' );
		foreach ( $bit as $i => $x ) {
			$last = count( $all ) - 1;
			if ( 1 === $i % 2 ) {
				$all[ $last ] .= '' !== $all[ $last ] ? $x : '';
				continue;
			}
			$rate = self::counted( trim( $x ), $sign, $s );
			$rate = $rate === trim( $x ) ? self::a_rate( $rate, $sign, $s, $out ) : $rate;
			if ( $rate === trim( $x ) ) {
				$all[ $last ] .= $x;
			} else {
				$all[ $last ] = (string) preg_replace( '/(?:\s*[+&]\s*|\s+(?:and|plus)\s+)\z/iu', '', $all[ $last ] );
				array_push( $all, $rate, '' );
			}
		}
		return count( $all ) > 1 ? array_values( array_filter( array_map( 'trim', $all ), 'strlen' ) ) : array( $p );
	}

	/** "labor 60/hr", "65 an hour for painting", "sand the floor 3 per sq ft", "clean windows 8 a window": nobody said how many, and that is asked. */
	private static function a_rate( string $p, string $sign, string $s, array &$out ): string {
		$much  = $s . '(\d[\d.,]*)\s*(?:\/|\bper\b|\ban?\b)\s*';
		$words = null;
		foreach ( self::UNITS as $unit => $one ) {
			if ( preg_match( '/\A(\pL.*?)\s*(?:[@:\-]|\b(?:at|for|is)\b)?\s*' . $much . '(?:' . $unit . ')\s*\.?\z/iu', $p, $m ) ) {
				list( , $words, $each ) = $m;
			} elseif ( preg_match( '/\A' . $much . '(?:' . $unit . ')(?:\s+(?:for|of|to)\s+(?:the\s+)?(\pL.*?))?\s*\.?\z/iu', $p, $m ) ) {
				list( , $each ) = $m;
				$words          = $m[2] ?? ( 'hour' === $one ? 'Labor' : '' );
			} else {
				continue;
			}
			$words = (string) preg_replace( '/\A(?:(?:and|plus|then|also)\s+)+/iu', '', $words );
			$words = '' !== $words ? $words . ' (per ' . $one . ')' : '';
			$many  = strtolower( self::BY_ITSELF[ $one ] );
			break;
		}
		if ( null === $words && preg_match( '/\A(\pL[^\d]*?(?<!\pL)(\pL{3,}?)(e?s)(?!\pL)[^\d]*?)\s*(?:\bat\b)?\s*' . $much . '\2\s*\.?\z/iu', $p, $m ) ) {
			list( , $words, $one, $s_, $each ) = $m;
			$words                             = (string) preg_replace( '/\A(?:(?:and|plus|then|also)\s+)+/iu', '', $words );
			$many                              = mb_strtolower( $one . $s_ );
		}
		if ( null === $words || 1 === preg_match( '/\d|' . preg_quote( $sign, '/' ) . '/u', $words ) || (float) ZEST_Typed_Estimate::amount( rtrim( $each, '.,' ) ) <= 0 ) {
			return $p;
		}
		if ( '' !== $words ) {
			$out['rate'][ mb_strtolower( $words ) ] = $many;
		}
		return trim( $words . ' ' . $sign . rtrim( $each, '.,' ) );
	}

	/** Nothing in these words is a number, apart from a size: "4x8 drywall", "2 in pipe". */
	private static function no_number( string $what ): bool {
		return 1 !== preg_match( '/\d/', (string) preg_replace( '/(?<![\d.,])\d+(?:[.,\/]\d+)?\s*(?:x\s*\d+(?:[.,\/]\d+)?(?:\s*x\s*\d+(?:[.,\/]\d+)?)?(?![\d\pL])|(?:in|inch(?:es)?|ft|foot|feet|mm|cm)(?![\pL\d])|["\x{201D}\x{2033}])/iu', '', $what ) );
	}

	/** "labor 3h x 65" is "Labor (per hour) x 3 $65 each". */
	private static function counted( string $p, string $sign, string $s ): string {
		foreach ( self::UNITS as $unit => $one ) {
			$n    = '(\d+(?:[.,]\d+)?)';
			$per  = '(?:\/|\bper\b|\ban?\b)\s*(?:' . $unit . ( false !== strpos( $one, 'ft' ) ? '|foot|ft\.?' : ( 'sq yd' === $one ? '|yards?|yd\.?' : '' ) ) . ')';
			$says = $s . '(\d[\d.,]*)\s*' . $per;   // "2 hrs 50 an hour" needs no word between
			$rate = '(?|(?:x|\x{D7}|\*|@|\bat\b)\s*' . $s . '(\d[\d.,]*)\s*(?:each|ea\.?|' . $per . ')?|' . $says . ')\s*\.?\z';
			if ( preg_match( '/\A(\pL.*?)[\s:\-]+' . $n . '\s*(?:' . $unit . ')(?![\pL])\s*' . $rate . '/iu', $p, $m ) ) {
				list( , $what, $many, $each ) = $m;
			} elseif ( preg_match( '/\A' . $n . '\s*(?:' . $unit . ')(?![\pL])\s+(?:of\s+|for\s+)?(?!(?:at|x|for)\s*' . $s . '\d)(\pL.*?)\s*' . $rate . '/iu', $p, $m ) && ( 1 !== preg_match( '/\d/', $m[2] ) || ( self::no_number( $m[2] ) && 1 === preg_match( '/' . $per . '\s*\.?\z/iu', $p ) ) ) ) {
				list( , $many, $what, $each ) = $m;
			} elseif ( preg_match( '/\A' . $n . '\s*(?:' . $unit . ')(?![\pL])\s*' . $rate . '/iu', $p, $m ) ) {
				list( , $many, $each ) = $m;
				$what                  = '';
			} elseif ( preg_match( '/\A(\pL[^\d]*?)\s+' . $n . '\s*(?:' . $unit . ')(?![\pL])\s+(?:of\s+)?(\pL.*?)\s*(?:@|\bat\b)?\s*' . $says . '\s*\.?\z/iu', $p, $m ) && self::no_number( $m[3] ) ) {
				list( , $what, $many, $rest, $each ) = $m;   // "install 40 ft of gutter 9 a foot"
				$what                               .= ' ' . $rest;
			} else {
				continue;
			}
			$what  = (string) preg_replace( '/\Aof\s+(?=\d)|\s+(?:for|about|around|approx\.?|approximately|roughly|of)\s*\z/iu', '', $what );   // "rent a lift for 2 days at 150 a day", "40 ft of 6 ft fence"
			$price = ZEST_Typed_Estimate::amount( rtrim( $each, '.,' ) );
			$count = (float) str_replace( ',', '.', $many );
			if ( null === $price || $price <= 0 || $count <= 0 || 1 === preg_match( '/' . preg_quote( $sign, '/' ) . '/u', $what ) ) {
				return $p;
			}
			if ( $price >= self::ALL_OF_IT && ! in_array( $one, self::ONE_BY_ONE, true ) && 1 !== preg_match( '/' . $per . '\s*\.?\z/iu', $p ) ) {
				return trim( $what . ' ' . $many . ' ' . $one . ( 'mile' === $one ? 's' : '' ) ) . ' ' . $sign . rtrim( $each, '.,' );
			}
			return ( '' !== $what ? trim( $what ) . ' (per ' . $one . ')' : self::BY_ITSELF[ $one ] ) . ' x ' . $many . ' ' . $sign . rtrim( $each, '.,' ) . ' each';
		}
		return $p;
	}

	/** "100 down", "deposit $100", "half up front", "the rest on completion": out of the words, and kept apart. What is left of them, or ''. */
	private static function deposit( string $p, array &$out, string $s ): string {
		$n    = $s . '(\d[\d.,]*)\s*(%|percent)?';
		$when = '(?:\s+(?:up\s?front|down|now|today|first|due|at\s+signing|to\s+(?:start|begin|book)|(?:before|when)\s+(?:i|we|work|you)\s*\pL*))*';
		if ( $out['deposit'] && preg_match( '/\A(?:(?:' . $s . '\d[\d.,]*|the\s+(?:rest|balance|remainder)|rest|balance|remainder)\s+)(?:is\s+)?(?:due\s+)?(?:on|at|when|after|upon)\b.*\z/iu', $p ) ) {
			return '';
		}
		if ( $out['deposit'] ) {
			return $p;
		}
		$half = '/\A(?:a\s+)?half\s+(?:of\s+it\s+)?(?:down|up\s?front|now|deposit)\b.*\z/iu';
		if ( preg_match( $half, $p ) ) {
			$out['deposit'] = array( 'percent' => 50.0 );
			return '';
		}
		$rest = '';
		if ( preg_match( '/\A(?:with\s+)?(?:an?\s+)?(?:deposit|down\s?payment)\s*(?:of|is|:)?\s*' . $n . '(?:' . $when . '|\s+for\s+(\pL.*))\z/iu', $p, $m ) ) {
			$rest = $m[3] ?? '';   // "deposit 100 for the deck repair 400"
		} elseif ( ! preg_match( '/\A(?:with\s+)?(?:an?\s+)?' . $n . '\s*(?:deposit|down(?:\s?payment)?|up\s?front|to\s+(?:start|begin|book))\b(?!\s*\d)(?:\s+(?:to\s+(?:start|begin|book)|now|first|please))?\.?\z/iu', $p, $m ) ) {
			return $p;
		}
		$v = ZEST_Typed_Estimate::amount( rtrim( $m[1], '.,' ) );
		if ( null === $v || $v <= 0 || ( '' !== ( $m[2] ?? '' ) && $v > 100 ) ) {
			return $p;
		}
		$out['deposit'] = '' !== ( $m[2] ?? '' ) ? array( 'percent' => $v ) : array( 'amount' => $v );
		return trim( $rest );
	}
}
