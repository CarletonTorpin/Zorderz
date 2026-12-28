<?php
/**
 * ZRP_Trailer_Ask -- the sentence on the front, read by a fixed table and never by a model: the same words always mean the
 * same thing, and the page shows what was understood.
 *
 *   what      "park the trailer", "the sign" -> trailer; "yard signs" -> signs; "door hangers" -> hangers; "survey",
 *             "drive-by" -> survey. A command to plan routes with no other job named is door hangers too (plans_routes())
 *   count     three, 3, a few (3), a couple (2): 1 to 5 spots
 *   near      schools; entrances (way in, main road, central street, subdivisions). "No schools", "not near schools" and
 *             "away from schools" are not schools. Shopping, parks, churches and busy roads are heard and said back as not
 *             looked for: the app has no map of them
 *   where     a ZIP; "in / around / near" a place the business works in (zrp_trailer_jurisdictions(), zrp_trailer_places());
 *             else a capitalised name after "in" or "around"
 *   stay      a day, a day or two, two days, a few days, the weekend, N hours, N days: up to a week
 *   when      today, tomorrow, a weekday, 12/5, Dec 5, 5 December: the first day the app may choose from
 *   sign      one of the lines of What we promote: its price, or two of its words in a row
 *
 * For yard signs it also hears how many ("six yard signs": sign_count, 1 to 15) and how long ("for a month", "two weeks":
 * sign_days, 1 to 28). Whoever finds their places reads those; the trailer's own answers keep their own limits.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Trailer_Ask {

	const MAX_COUNT     = 5;
	const MAX_DAYS      = 7;
	const MAX_CHARS     = 600;
	const MAX_SIGNS     = 15;
	const MAX_SIGN_DAYS = 28;

	/** The weekdays, Sunday first (as gmdate( 'w' ) counts). */
	const WEEKDAYS = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );

	/** Month words, whole words only: "mar" and "march", never the start of a place's name. */
	const MONTHS = 'january|jan|february|feb|march|mar|april|apr|may|june|jun|july|jul|august|aug|september|sept|sep|october|oct|november|nov|december|dec';

	private static $NUM = array( 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'half a dozen' => 6, 'a dozen' => 12, 'dozen' => 12, 'a couple of' => 2, 'a couple' => 2, 'couple of' => 2, 'a few' => 3, 'few' => 3, 'some' => 3 );

	/** What the trailer may promote: What we promote, one list with the logs. It may be empty. */
	public static function signs() {
		return class_exists( 'ZRP_Mkt' ) ? ZRP_Mkt::promote() : array();
	}

	/** A pattern for a number, in digits or in words. */
	private static function num_re() {
		return '(\d{1,2}|' . implode( '|', array_map( function ( $w ) { return preg_quote( $w, '/' ); }, array_keys( self::$NUM ) ) ) . ')';
	}

	private static function num( $word, $else ) {
		return is_numeric( $word ) ? (int) $word : ( self::$NUM[ $word ] ?? $else );
	}

	/**
	 * What a sentence says. $today: the site's Y-m-d. Returns what, count, near (kinds), not_near (kinds), near_unsupported
	 * (kinds heard and not looked for), where { kind, text }, stay { hours, weekend } or null, from (Y-m-d or ''), sign,
	 * sign_count, sign_count_said, sign_days, and heard (slot => true for each one the words filled).
	 */
	public static function read( $text, $today ) {
		$raw = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) ), 0, self::MAX_CHARS );
		$t   = ' ' . mb_strtolower( str_replace( array( "\u{2019}", "\u{2018}" ), "'", $raw ) ) . ' ';
		$t   = (string) preg_replace( '/[\x{2010}-\x{2015}]/u', '-', $t );
		$num = self::num_re();
		$out = array( 'what' => self::what( $t ), 'count' => 3, 'near' => array(), 'not_near' => array(), 'near_unsupported' => array(), 'where' => array( 'kind' => '', 'text' => '' ),
			'stay' => null, 'from' => '', 'sign' => '', 'heard' => array(), 'sign_count' => 0, 'sign_count_said' => 0, 'sign_days' => 0 );
		if ( '' !== $out['what'] ) {
			$out['heard']['what'] = true;
		}

		// how many: "three possible places", "3 spots"; and signs counted, "six yard signs" ("some signs" is no number)
		$signs = null;
		if ( preg_match( '/\b' . $num . '\s+(?:(?:potential|possible|good|different|great|likely|legal|new|more)\s+){0,2}(?:places?|spots?|locations?|options?|choices?|areas?|sites?)\b/', $t, $m ) ) {
			$signs                 = self::num( $m[1], 3 );
			$out['count']          = max( 1, min( self::MAX_COUNT, $signs ) );
			$out['heard']['count'] = true;
		}
		if ( preg_match( '/\b' . $num . '\s+(?:more\s+)?(?:(?:' . self::sign_kinds() . ')\s+)?signs?\b/', $t, $m ) && 'some' !== $m[1] ) {
			$signs = self::num( $m[1], 3 );
		}
		if ( $signs > 0 ) {
			$out['sign_count_said']     = $signs;
			$out['sign_count']          = max( 1, min( self::MAX_SIGNS, $signs ) );
			$out['heard']['sign_count'] = true;
		}

		self::read_near( $t, $out );
		$out['where'] = self::where( $t, $raw );
		if ( '' !== $out['where']['kind'] ) {
			$out['heard']['where'] = true;
		}
		$out['stay'] = self::read_stay( $t );
		if ( $out['stay'] ) {
			$out['heard']['stay'] = true;
		}
		$out['sign_days'] = self::read_sign_days( $t );
		if ( $out['sign_days'] ) {
			$out['heard']['sign_days'] = true;
		}
		$out['from'] = self::read_day( $t, $today );
		if ( '' !== $out['from'] ) {
			$out['heard']['when'] = true;
		}
		foreach ( self::signs() as $sign ) {
			if ( self::sign_said( $t, $sign ) ) {
				$out['sign']          = $sign;
				$out['heard']['sign'] = true;
				break;
			}
		}
		return $out;
	}

	/** Which job: trailer, signs, hangers, survey, or '' when none is named. */
	private static function what( $t ) {
		if ( preg_match( '/\b(?:yard|lawn)[- ]?signs?\b(?![- ]?trailer)/', $t ) ) {
			return 'signs';
		}
		if ( preg_match( '/\b(?:sign[- ]?trailer|(?:the|my|our|a) trailer|trailers?|(?:the|our|my) sign\b(?! up)|billboard)\b/', $t ) ) {
			return 'trailer';
		}
		if ( preg_match( '/\b(?:door[- ]?hang(?:er|ers|ing)|hang(?:ing)? (?:some )?(?:door )?hangers|flyers|fliers)\b/', $t ) ) {
			return 'hangers';
		}
		if ( preg_match( '/\b(?:drive[- ]?by|survey)\b/', $t ) ) {
			return 'survey';
		}
		if ( preg_match( '/\bsigns\b/', $t ) ) {
			return 'signs';
		}
		return self::plans_routes( $t ) ? 'hangers' : '';
	}

	/** The words that may stand before "signs" when they are counted: what kind they are, and the business's own designs. */
	private static function sign_kinds() {
		$words = array( 'yard', 'lawn', 'street', 'corner' );
		foreach ( class_exists( 'ZRP_Signs' ) ? ZRP_Signs::designs( true ) : array() as $d ) {
			foreach ( preg_split( '/[^\pL\pN]+/u', mb_strtolower( (string) $d['name'] ) ) as $w ) {
				if ( mb_strlen( $w ) >= 3 && 'sign' !== rtrim( $w, 's' ) && ! isset( self::$NUM[ $w ] ) ) {
					$words[] = $w;
				}
			}
		}
		return implode( '|', array_map( function ( $w ) { return preg_quote( $w, '/' ); }, array_unique( $words ) ) );
	}

	/** Schools (unless said against) and entrances; and what was heard that the app does not look for. */
	private static function read_near( $t, array &$out ) {
		$against = '/\b(?:no|not near|not by|not close to|away from|avoid(?:ing)?|without|far from|stay away from|keep away from)\s+(?:any\s+|the\s+|an?\s+)?(?:elementary\s+|middle\s+|high\s+|primary\s+|junior\s+high\s+)?schools?\b/';
		if ( preg_match( $against, $t ) ) {
			$out['not_near'][] = 'schools';
		} elseif ( preg_match( '/\b(?:schools?|elementary|middle school|high school|junior high|campus(?:es)?)\b/', $t ) ) {
			$out['near'][] = 'schools';
		}
		if ( preg_match( '/\b(?:entrances?|entry|entries|way in|ways in|main (?:road|street|drag)|central street|core street|collector|leads? to (?:all|them|the)|subdivisions?|sub-?(?:developments?|divisions?)|neighbou?rhood entrances?|in and out)\b/', $t ) ) {
			$out['near'][] = 'entrances';
		}
		$others = array(
			'shopping'   => '/\b(?:shopping|stores?|malls?|plazas?|grocer(?:y|ies)|supermarkets?)\b/',
			'parks'      => '/\b(?:near|by|at|next to|close to|beside)\s+(?:a\s+|the\s+)?parks\b|\b(?:near|by|next to|close to|beside)\s+(?:a\s+|the\s+)park\b/',   // "park the trailer" is a verb
			'churches'   => '/\bchurch(?:es)?\b/',
			'busy roads' => '/\b(?:busy (?:roads?|streets?)|heavy traffic|lots of traffic)\b/',
		);
		foreach ( $others as $k => $re ) {
			if ( preg_match( $re, $t ) ) {
				$out['near_unsupported'][] = $k;
			}
		}
		if ( $out['near'] || $out['not_near'] ) {
			$out['heard']['near'] = true;
		}
	}

	/** A ZIP, one of the business's places or neighbourhoods, or a capitalised name after "in" or "around". */
	private static function where( $t, $raw ) {
		if ( preg_match( ZDZ_Postcode::zip() ? '/(?<![\d$.,#-])\b(\d{5})\b(?![\d,.]*\d)(?!\s*(?:homes|houses|doors|people)\b)/' : '/' . ZRP_Hang_Ask::zip_re() . '/', $t, $m ) ) {
			return array( 'kind' => 'zip', 'text' => ZDZ_Postcode::kept( $m[1] ) );
		}
		$names = array();
		foreach ( zrp_trailer_jurisdictions() as $j ) {
			$names[] = $j['name'];
		}
		$names = array_unique( array_map( 'strval', array_merge( $names, array_keys( zrp_trailer_places() ) ) ) );
		usort( $names, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ); } );
		foreach ( $names as $n ) {
			if ( preg_match( '/\b(?:in|around|near|by|of)\s+(?:the\s+)?(?:(?:city|town|village) of\s+)?' . preg_quote( mb_strtolower( $n ), '/' ) . '(?![\pL\pN])/u', $t ) ) {
				return array( 'kind' => 'place', 'text' => $n );
			}
		}
		if ( preg_match( '/\b(?:in|around)\s+((?:\p{Lu}\p{Ll}+)(?:\s+\p{Lu}\p{Ll}+){0,3})\b/u', $raw, $m ) && ! preg_match( '/^(?:I|We|The|A|Our|My|This|That|Neighbou?rhoods?|Schools?|Places?|Areas?)\b/', $m[1] ) ) {
			return array( 'kind' => 'place', 'text' => trim( $m[1] ) );
		}
		return array( 'kind' => '', 'text' => '' );
	}

	/** How long the trailer stays: { hours, weekend }, or null when it is not said. */
	private static function read_stay( $t ) {
		if ( preg_match( '/\bweekend\b/', $t ) ) {
			return array( 'hours' => 48, 'weekend' => true );
		}
		if ( preg_match( '/\b(?:a|one|1) day or (?:two|2)\b|\b(?:one|1) or (?:two|2) days\b|\bday or two\b/', $t ) ) {
			return array( 'hours' => 48, 'weekend' => false );
		}
		if ( preg_match( '/\b(\d{1,2})\s*(?:hours?|hrs?)\b/', $t, $m ) && (int) $m[1] > 0 ) {
			return array( 'hours' => min( 24 * self::MAX_DAYS, (int) $m[1] ), 'weekend' => false );
		}
		if ( preg_match( '/\b' . self::num_re() . '\s+days?\b/', $t, $m ) ) {
			return array( 'hours' => 24 * max( 1, min( self::MAX_DAYS, self::num( $m[1], 2 ) ) ), 'weekend' => false );
		}
		if ( preg_match( '/\b(?:for )?(?:a|one|the) (?:full |whole )?day\b|\ball day\b|\bovernight\b/', $t ) ) {
			return array( 'hours' => 24, 'weekend' => false );
		}
		return null;
	}

	/** How many days yard signs stay, 1 to MAX_SIGN_DAYS; 0 when it is not said. */
	private static function read_sign_days( $t ) {
		$d = 0;
		if ( preg_match( '/\b(?:a|one|1)\s+month\b|\bmonth[- ]long\b/', $t ) ) {
			$d = 28;
		} elseif ( preg_match( '/\b' . self::num_re() . '\s+weeks?\b/', $t, $m ) ) {
			$d = 7 * self::num( $m[1], 1 );
		} elseif ( preg_match( '/\b(?:a|one|the)\s+(?:full\s+|whole\s+)?week\b/', $t ) ) {
			$d = 7;
		} elseif ( preg_match( '/\b' . self::num_re() . '\s+days?\b/', $t, $m ) ) {
			$d = self::num( $m[1], 0 );
		}
		return $d > 0 ? min( self::MAX_SIGN_DAYS, $d ) : 0;
	}

	/** Does the sentence name this line of What we promote: its price, or two of its words in a row? */
	public static function sign_said( $t, $sign ) {
		$s    = mb_strtolower( (string) $sign );
		$cash = '[$\x{20ac}\x{a3}]';
		if ( preg_match( '/' . $cash . '\s?(\d+)/u', $s, $m ) && preg_match( '/(?:' . $cash . '\s?' . $m[1] . '\b|\b' . $m[1] . ' (?:dollars?|euros?|pounds?|bucks)\b)/u', $t ) ) {
			return true;
		}
		$w    = array_values( array_filter( preg_split( '/[^\pL\pN]+/u', $s ), function ( $x ) { return mb_strlen( $x ) >= 3 && ! is_numeric( $x ); } ) );
		$flat = ' ' . trim( (string) preg_replace( '/[^\pL\pN]+/u', ' ', $t ) ) . ' ';
		for ( $i = 0; $i + 1 < count( $w ); $i++ ) {
			if ( false !== mb_strpos( $flat, ' ' . $w[ $i ] . ' ' . $w[ $i + 1 ] . ' ' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is the sentence a command to plan routes or walks ("plan 3 routes in 00001", "2 walks near Exampleton")? The shape is
	 * the top bar's own pattern, one for both doors; where the app has none, no sentence is one.
	 */
	public static function plans_routes( $t ) {
		$re = function_exists( 'zrp_hang_ask_row_re' ) ? (string) zrp_hang_ask_row_re() : '';
		$t  = trim( (string) $t );
		$t  = function_exists( 'zrp_said_fix' ) ? (string) zrp_said_fix( $t ) : $t;
		if ( '' === $re || ! preg_match( '/\b(?:routes?|walks?)\b/', $t ) ) {
			return false;
		}
		return 1 === @preg_match( '/' . str_replace( '/', '\/', $re ) . '/i', $t ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the pattern may come from a filter; one that does not compile reads as "no"
	}

	/** The twelve months' whole names, from MONTHS. */
	public static function month_names() {
		return array_values( array_filter( explode( '|', self::MONTHS ), function ( $w ) { return 'may' === $w || ( strlen( $w ) > 3 && 'sept' !== $w ); } ) );
	}

	/** 1 to 12 for a month word, 0 for anything else. */
	public static function month_no( $w ) {
		return (int) array_search( substr( strtolower( (string) $w ), 0, 3 ), array( 1 => 'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec' ), true );
	}

	/** Days from $base (a noon timestamp) to the coming weekday $want (0 Sunday); said on that weekday, it is next week's. */
	public static function weekday_ahead( $want, $base ) {
		$ahead = ( (int) $want - (int) gmdate( 'w', $base ) + 7 ) % 7;
		return 0 === $ahead ? 7 : $ahead;
	}

	/** Does the business write the day before the month ("5/12" for 5 December)? */
	public static function day_first() {
		$f = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_format' ) ? strtolower( (string) ZDZ_Business_Profile::date_format() ) : 'n/j/y';
		return (int) strcspn( $f, 'jd' ) < (int) strcspn( $f, 'nm' );
	}

	/** today, tomorrow, a weekday, 12/5, Dec 5 or 5 December -> Y-m-d within MAX_DAYS of today, else ''. */
	public static function read_day( $t, $today ) {
		$base = strtotime( $today . ' 12:00:00 UTC' );
		if ( ! $base ) {
			return '';
		}
		$day  = null;
		$tail = '(?!\s*(?:am|pm|a\.m|p\.m|:\d))';   // an hour is not a day of the month
		if ( preg_match( '/\btomorrow\b/', $t ) ) {
			$day = $base + 86400;
		} elseif ( preg_match( '/\btoday\b|\bthis morning\b/', $t ) ) {
			$day = $base;
		} elseif ( preg_match( '/\b(' . implode( '|', self::WEEKDAYS ) . ')\b/', $t, $m ) ) {
			$day = $base + self::weekday_ahead( array_search( $m[1], self::WEEKDAYS, true ), $base ) * 86400;   // "next Tuesday" is the coming one: the app plans a week ahead
		} elseif ( preg_match( '/\b(\d{1,2})\/(\d{1,2})\b/', $t, $m ) ) {
			list( $mo, $d ) = self::day_first() ? array( (int) $m[2], (int) $m[1] ) : array( (int) $m[1], (int) $m[2] );
			$day = $mo > 12 && $d <= 12 ? self::month_day( $d, $mo, $base ) : self::month_day( $mo, $d, $base );
		} elseif ( preg_match( '/\b(' . self::MONTHS . ')\b\.? (\d{1,2})(?:st|nd|rd|th)?\b' . $tail . '/', $t, $m ) ) {
			$day = self::month_day( self::month_no( $m[1] ), (int) $m[2], $base );
		} elseif ( preg_match( '/\b(\d{1,2})(?:st|nd|rd|th)? (?:of )?(' . self::MONTHS . ')\b/', $t, $m ) ) {
			$day = self::month_day( self::month_no( $m[2] ), (int) $m[1], $base );
		}
		if ( null === $day || $day < $base || $day > $base + self::MAX_DAYS * 86400 ) {
			return '';
		}
		return gmdate( 'Y-m-d', $day );
	}

	/** The next such month and day on or after $base (this year or next) as a noon timestamp, or null when there is none. */
	public static function month_day( $mo, $d, $base ) {
		$y = (int) gmdate( 'Y', $base );
		foreach ( array( $y, $y + 1 ) as $yy ) {
			if ( checkdate( max( 0, (int) $mo ), max( 0, (int) $d ), $yy ) ) {
				$ts = strtotime( sprintf( '%04d-%02d-%02d 12:00:00 UTC', $yy, $mo, $d ) );
				if ( $ts >= $base ) {
					return $ts;
				}
			}
		}
		return null;
	}
}
