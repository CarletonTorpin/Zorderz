<?php
/**
 * A door-hanger sentence, read by a fixed table and never by a model: the same words always mean the same thing, and the page
 * says exactly what it understood ("let's do three door-hanger routes in Port Marlow on Saturday from 9 for storm lamps").
 *
 *   count     three routes, 3 walks, a couple of routes (2), a few (3), a route (1), a dozen, "two or three routes"
 *             (the larger); 1 to ZRP_Plan::MAX_COUNT (more is said, and the most planned)
 *   where     a ZIP code; a place the business names (places()), with or without in / around / near; a capitalised place
 *             after in / around / near; else the words after in / around / near, which Charts knows or asks about. One place:
 *             a second one said is named as left out. A place before a street word ("Maple Falls Blvd") is a street, not the
 *             place. A focus zone's name is the caller's to match.
 *   day       today, tomorrow, the day after tomorrow, a weekday (the coming one), this weekend (Saturday), next weekend,
 *             next week (Monday), in 3 days, a week from Friday, 12/19 (or 19/12 where the business writes the day first),
 *             Dec 19, the 19th: today to ZRP_Plan::MAX_AHEAD days ahead. A day outside that, or "not tomorrow", is said,
 *             never moved or guessed.
 *   from      from 9, at 9, 9 am, 9:30 (the hour), 3 in the afternoon, noon; the morning (9), early (8), the afternoon
 *             (1 pm); "9 to 12" is from 9 for 3 hours; "done by 5" ends at 5. Held to the hours the form offers.
 *   hours     two hours, 2 hrs, an hour and a half, 1 1/2 hours, 90 minutes, half a day, "3 two-hour routes": the nearest
 *             length the form offers (ZRP_Plan::HOURS)
 *   who       "for <a person who holds Doorhangers>", only from the names the caller hands in
 *   product   what the hangers are for, by the business's own product words (zrp_hang_product_words)
 *   wishes    what the routes should be ranked for ("big lots", "near our customers"), by ZRP_Hang_Rank's fixed lists; and
 *             what Charts cannot rank by yet ("over 55"), heard and said as such
 *   unread    whatever is left, in the person's own words, so the page can say what it did not use
 *
 * No clock (the caller gives today) and no request. Nothing is kept: the sentence is read and forgotten. The limits are
 * ZRP_Plan's; the calendar's words are ZRP_Words'.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Hang_Ask {

	const MAX_CHARS = ZRP_Words::MAX_CHARS;

	/** How many phrases that were not used are said back (the rest are counted). */
	const MAX_UNREAD = 6;

	private static $NUM = array( 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12 );

	/** Is "5/12" the 5th of December here? Set for each sentence by read(). */
	private static $day_first = false;

	/** What a route is called ("three door-hanger routes", "2 walks", "a route"). */
	const NOUN = '(?:routes?|walks?|runs?|loops?)';

	/** Counted as routes only behind a real number ("three areas", "2 options"; never "a nice neighborhood"). */
	const NOUN_LOOSE = '(?:drops?|drop ?offs?|options?|choices?|areas?|neighbou?rhoods?)';

	/** After a number, these say it is not an hour and not a count of routes ("10 to 12 streets each", "9 houses"). One list for every hour pattern. */
	const NOT_HOURS = '(?:routes?|walks?|runs?|loops?|drops?|drop ?offs?|options?|choices?|areas?|neighbou?rhoods?|hours?|hrs?|minutes?|mins?|days?|weeks?|months?|miles?|houses?|homes?|doors?|people|streets?|blocks?|guys|walkers|flyers?|fliers?|hangers?|%|percent)';

	/** Words that may stand between the number and the noun. */
	const ADJ = '(?:door ?hang(?:er|ers|ar|ars|ing)|hangers?|hangars?|hanging|flyers?|fliers?|walking|canvass(?:ing)?|' . ZRP_HANG_ADJ_WORDS . ')';

	/** A length said between the number and the noun: "two 2 hr routes", "two 90 minute routes", "two half day routes". */
	const LEN = '(?:(?:\d(?:\.\d)?|one|two|three|four|an?) (?:hours?|hrs?)|\d{2,3} (?:minutes?|mins?)|half(?: a)? day|hour long)';

	/** A word of place. */
	const PREP = '(?:in and around|over in|out in|up in|down in|in|around|near|by|of|at|through|across|inside|within|toward|towards)';

	/** Street words that are nearly always a street when left over (not "way", "place", "court"): an address was said. */
	const STREET_SURE = 'blvd|boulevard|st|street|rd|road|ave|avenue|dr|drive|ln|lane|hwy|highway|pkwy|parkway|ct|cir|circle|ter|terrace|trl|trail|corridor';

	/** After a place's name, these make it a street ("Maple Falls Blvd", "Northtown Way"), not the place. */
	const STREET = '(?:blvd|boulevard|st|street|rd|road|ave|avenue|av|dr|drive|way|ln|lane|hwy|highway|pkwy|parkway|ct|court|pl|place|cir|circle|ter|terrace|trl|trail|corridor)';

	/** Before a day, a place or a person, these turn it round ("not tomorrow", "anywhere but Northtown", "not for Sam"). */
	const NOT = '(?:no more|nothing in|nothing near|nothing around|nothing|keep clear of|keep clear|clear of|stay clear of|stay clear|hold off on|hold off|been to|been|enough of|enough|through with|done with|finished with|finished|sick of|tired of|not|never|no|don\'t|dont|do not|can\'t|cant|cannot|won\'t|wont|shouldn\'t|except|excluding|but|but not|other than|anywhere but|anything but|any day but|instead of|rather than|outside of|outside|away from|stay out of|keep out of|stay away from|stay out|keep out|stay away|nowhere near|nowhere|leave out|minus|apart from|aside from|skip|skipping|avoid|avoiding)';

	/**
	 * Five digits that stand as a ZIP code (the one group), with or without its last four: never a price, a job number, a sum
	 * ("over 75000"), a count of things ("10000 door hangers") or the number of a house ("12345 Example St").
	 */
	const ZIP = '(?<![\d$#\/])(?<!\d[.,-])(?<!\bover )(?<!\bunder )(?<!\babove )(?<!\bbelow )(?<!\bthan )(?<!\bworth )(\d{5})(?:-\d{4})?(?![\d\/-]|[.,:]\d)(?!\s*(?:%|percent\b|dollars?\b|bucks\b|miles?\b|km\b|feet\b|ft\b|sq\b|square\b|people\b|steps?\b|postcards?\b|mailers?\b))(?!\s*(?:door\s+)?(?:hang[ae]rs?|fl[iy]ers?)\b(?!\s+' . self::NOUN . '\b))(?!\s*(?:[a-z\']+\s+){0,2}' . self::STREET . '\b)';

	/**
	 * A postal code in a sentence (the one group), as the business's country writes one. Outside a ZIP country one of letters and
	 * digits is plain; one of digits only is read under the same rules as a ZIP, and one of four digits is not a year or an hour.
	 */
	public static function zip_re() {
		if ( ZDZ_Postcode::zip() ) {
			return self::ZIP;
		}
		$shape = '(' . ZDZ_Postcode::shape() . ')';
		if ( empty( ZDZ_Postcode::for_js()['digits'] ) ) {
			return '(?<![\w$#\/.,-])' . $shape . '(?![\w\/-]|[.,:]\d)';
		}
		return str_replace( '(\d{5})(?:-\d{4})?', '(?:(?<=\bin )|(?<=\bnear )|(?<=\baround )|(?<=\bcode )|(?!20[2-4]\d(?!\d)))(?<!\bat )' . $shape, self::ZIP );
	}

	/** The weekdays' short names, where a day plainly stands ("fri 9am", "3 routes northtown sat"). The whole names are ZRP_Words::WEEKDAYS. */
	const ABBR = 'mon|tues|tue|wed|thurs|thur|thu|fri|sat|sun';

	/** A part of the day, with or without early / mid / late ("early afternoon", "mid-morning", "evening"). */
	const POD = '(?:(?:early|late|mid)(?: |-)?(?:in the )?)?(?:mornings?|afternoons?|evenings?)';

	/** The hour a part of the day starts at: the morning 9 (early 8, mid 10, late 11), the afternoon 1 pm (mid 2, late 3), the evening 4 pm. */
	private static function part_hour( $s ) {
		$mod = preg_match( '/\b(early|late|mid)\b/', (string) $s, $x ) ? $x[1] : '';
		if ( false !== strpos( (string) $s, 'morning' ) ) {
			return 'early' === $mod ? 8 : ( 'mid' === $mod ? 10 : ( 'late' === $mod ? 11 : 9 ) );
		}
		if ( false !== strpos( (string) $s, 'afternoon' ) ) {
			return 'mid' === $mod ? 14 : ( 'late' === $mod ? 15 : 13 );
		}
		return 16;
	}

	/** Lower case, plain quotes and dashes, "door-hanger" -> "door hanger", a comma or a full stop as its own word. */
	public static function norm( $text ) {
		$raw = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', ZRP_Words::utf8( $text ) ) ), 0, self::MAX_CHARS );
		$t   = mb_strtolower( str_replace( array( "\u{2019}", "\u{2018}", '`' ), "'", $raw ) );
		$t   = ZRP_Words::fold( $t );   // "Peña" and "Pena" are one place
		$t   = zrp_said_fix( $t );   // "rotes", "to door hanger routes", "dour hanger", and the business's own towns and products
		$t   = preg_replace_callback( "/\\b([a-z]+)'s\\b(?!\\s+(?:done|out|finished|over|off|covered|full|been|hung|walked|taken|booked|closed|gone|already|not|no|is|was)\\b)/", function ( $x ) {   // a place dictation wrote with 's: "fort may's", "exampleton's" (never "northtown's done")
			$w = self::place_words();
			return isset( $w[ $x[1] . 's' ] ) ? $x[1] . 's' : ( isset( $w[ $x[1] ] ) ? $x[1] : $x[0] );
		}, $t );
		$t   = (string) preg_replace( '/[\x{2010}-\x{2015}]/u', '-', $t );
		$t   = preg_replace( '/\b([ap])\.\s?m\b\.?/', '$1m', $t );            // a.m. / p.m., before a full stop is read as the end of a thought
		$t   = preg_replace( '/\b(jan|feb|mar|apr|jun|jul|aug|sept?|oct|nov|dec)\.(?=\s*\d)/', '$1', $t );   // "Dec. 19"
		$t   = preg_replace( '/\b(\d{1,2}(?:st|nd|rd|th)?),\s*(20\d{2})\b/', '$1 $2', $t );                  // "December 19th, 2026"
		$t   = preg_replace( '/\b(20\d{2})-(0?[1-9]|1[0-2])-(0?[1-9]|[12]\d|3[01])\b/', self::$day_first ? '$3/$2/$1' : '$2/$3/$1', $t );     // 2026-12-19
		$t   = preg_replace( '/\b(on|for|by)\s+' . ( self::$day_first ? '([12]\d|3[01]|0?[1-9])-(1[0-2]|0?[1-9])' : '(1[0-2]|0?[1-9])-([12]\d|3[01]|0?[1-9])' ) . '\b(?!\s*(?:am|pm|:|-|hours?|hrs?))/', '$1 $2/$3', $t );   // "on 12-19" is a day, never hours
		$t   = preg_replace( '/\bgood (?:morning|afternoon|evening|day)\b/', ' ', $t );                        // a greeting says nothing about the hour
		$hw  = 'one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve';
		$t   = preg_replace_callback( '/\b(at|from|by|around|about|starting|until|till|to)\s+(' . $hw . ')\b(?!\s+(?:' . self::NOUN . '|' . self::NOT_HOURS . '|' . self::ADJ . '|more|of|or|and)\b)/', function ( $x ) { return $x[1] . ' ' . self::$NUM[ $x[2] ]; }, $t );   // "at eight"
		$t   = preg_replace_callback( '/\b(' . $hw . ')(?=\s*(?:-|to|till|until)\s*(?:noon|\d+|' . $hw . ')\b(?!\s+(?:' . self::NOUN . '|' . self::NOT_HOURS . ')))/', function ( $x ) { return (string) self::$NUM[ $x[1] ]; }, $t );   // "nine to noon"
		$t   = preg_replace( '/(?<=[a-z0-9])-(?=[a-z])/', ' ', $t );         // door-hanger, two-hour, 3-hour, drop-off (not 9-12, not 9am-1pm)
		$t   = preg_replace( '/[?!;"()\[\]{}|]+/', ' ', $t );
		$t   = preg_replace( '/,(?!\d)/', ' , ', $t );                        // a comma ends a thought, unless it is "1,000"
		$t   = preg_replace( '/\.(?=\s|$)/', ' , ', $t );                     // so does a full stop
		return ' ' . trim( preg_replace( '/\s+/', ' ', $t ) ) . ' ';
	}

	/** "three" / "3" / "a couple of" / "a few" / "a dozen" / "a" -> a number, or null. */
	private static function number( $w ) {
		$w = trim( (string) $w );
		if ( '' === $w ) {
			return null;
		}
		if ( is_numeric( $w ) ) {
			return (float) $w;
		}
		if ( isset( self::$NUM[ $w ] ) ) {
			return (float) self::$NUM[ $w ];
		}
		if ( preg_match( '/^(?:a )?couple(?: of)?$/', $w ) ) {
			return 2.0;
		}
		if ( preg_match( '/^(?:a )?few$|^several$/', $w ) ) {
			return 3.0;
		}
		if ( preg_match( '/^(?:a )?dozen$/', $w ) ) {
			return 12.0;
		}
		if ( 'a' === $w || 'an' === $w || 'another' === $w ) {
			return 1.0;
		}
		return null;
	}

	private static function num_re() {
		return '(?:\d{1,3}(?:\.\d)?|' . implode( '|', array_keys( self::$NUM ) ) . '|a dozen|dozen|a couple of|a couple|couple of|couple|a few|few|several)';
	}

	/**
	 * Take the first match of $re out of $t (a bar is left where it stood, so nothing is read across it). $m gets the
	 * groups ('' for one that took no part) and, under 'before', the text that stood before the match.
	 */
	private static function take( &$t, $re, &$m = null ) {
		if ( ! preg_match( $re, $t, $m, PREG_OFFSET_CAPTURE ) ) {
			$m = null;
			return false;
		}
		$before = substr( $t, 0, $m[0][1] );
		$t      = $before . ' | ' . substr( $t, $m[0][1] + strlen( $m[0][0] ) );
		$t      = preg_replace( '/ +/', ' ', $t );
		$m      = array_map( function ( $g ) { return is_array( $g ) ? ( -1 === $g[1] ? '' : $g[0] ) : (string) $g; }, $m );
		$m      = $m + array_fill( 0, 10, '' );
		$m['before'] = $before;
		return true;
	}

	/**
	 * Is "N to M" (or "between N and M") a span of hours? "and" only after "between"; and with no am or pm, only where an hour
	 * can stand next: the end, a comma, a day, the morning, "hours" ("9 to 12 on Saturday"), never before a thing counted
	 * ("at 2 and 3 parks", "2 to 3 neighborhoods").
	 */
	private static function range_ok( $t, array $m ) {
		$all   = (string) $m[0][0];
		$after = substr( (string) $t, (int) $m[0][1] + strlen( $all ) );
		if ( preg_match( '/\d\s*and\s*(?:noon|\d)/', $all ) && ! preg_match( '/^between\b/', ltrim( $all ) ) ) {
			return false;
		}
		if ( preg_match( '/am|pm|noon/', $all ) ) {
			return true;
		}
		return (bool) preg_match( '/^\s*(?:$|[|,.;]|(?:am|pm|on|in|for|at|this|next|tomorrow|today|tonight|[a-z]*day|the|hours?|hrs?|o\'?clock|please|then|so|sharp|and|walking|each|every|with|near|around|by|or)\b)/', $after );
	}

	/**
	 * First names a phone's dictation writes another way than the person does: each entry is every true spelling of ONE name, as
	 * a pattern. A sound-alike that is another name ("Tim" for Tom) or an ordinary word ("same", "paid") is never here, or
	 * the wrong person would be picked. Read only where a name stands ("for X", "have X walk", "X can walk"), only when nobody
	 * on the list was named, and only when the spelling heard is nobody's own name on the list. Two listed people who share a
	 * name's spellings, or a second name after it ("for Pat and Sam"): nobody is chosen and the page asks who.
	 */
	const NAME_SPELLINGS = array( 'aa?rr?on', 'al(?:a|la|le)n', 'anne?', 'br[iy]an', 'caitlin|kaitlyn|katelyn', '[ck]arl', '[ck]athy', 'ch?ristina', 'denn?is', 'eri[ck]', '(?:geo|je)ff?',
		'(?:geo|je)ff(?:rey|ery)', 'isabel(?:le)?', 'jod(?:y|ie?)', 'joh?n', 'joh?nathan', 'kat(?:y|ie|ey)', 'kirsten|kiersten', 'krist[ie]n', 'lori|laurie', 'linds[ae]y',
		'mar[ck]', 'matt?hew', 'megh?an', 'nath[ae]n', 'nich?olas', 'phill?ip', 'racha?el', 'sarah?', 'sean|sha[uw]n', 'sherr[iy]', 'ste(?:v|ph)en', 'th?eresa', 'terr[iy]',
		'trace?y' );

	/** Which name of the table a first name is a spelling of (its place in the table), or null. */
	private static function name_group( $name ) {
		static $seen = array();
		$name = (string) $name;
		if ( ! array_key_exists( $name, $seen ) ) {
			$seen[ $name ] = null;
			foreach ( self::NAME_SPELLINGS as $i => $re ) {
				if ( preg_match( '/^(?:' . $re . ')$/', $name ) ) {
					$seen[ $name ] = $i;
					break;
				}
			}
		}
		return $seen[ $name ];
	}

	/**
	 * Is what follows "and" a wish, not a second person ("for sam and homeowners", "for sam and the older homes")? Dictation
	 * leaves out the comma, and the wishes are read after the person.
	 */
	private static function wish_after( $rest ) {
		static $re = null;
		if ( null === $re ) {
			$alts = array();
			foreach ( array_merge( ZRP_Hang_Rank::wishes(), ZRP_Hang_Rank::later() ) as $row ) {
				if ( isset( $row[1] ) && '' !== (string) $row[1] ) {
					$alts[] = '(?:' . $row[1] . ')';
				}
			}
			$re = '/^\s*(?:and|or|&|\+)\s+' . ZRP_Hang_Rank::LEAD . '(?:' . implode( '|', $alts ) . ')\b/u';
		}
		return (bool) preg_match( $re, (string) $rest );
	}

	/** Does a listed first name, or a spelling of one, stand right before "and" / "or" ("sam and | nicolas can walk")? */
	private static function name_before( $before, array $firsts ) {
		return preg_match( '/\b([a-z\']+)\s+(?:and|or|&|\+)\s*$/', (string) $before, $b ) && ( isset( $firsts[ $b[1] ] ) || null !== self::name_group( $b[1] ) );
	}

	/** Is another listed person's first name a spelling of the same name ("Nicolas" and "Nicholas" both listed)? */
	private static function same_name_listed( $first, array $firsts ) {
		$group = self::name_group( $first );
		foreach ( null === $group ? array() : array_keys( $firsts ) as $n ) {
			if ( (string) $n !== (string) $first && self::name_group( $n ) === $group ) {
				return true;
			}
		}
		return false;
	}

	private static function who_spelled( &$t, array $people, array $firsts, $who, array &$out, array &$kept ) {
		$listed = array();
		$words  = array();   // every word of a listed full name: what was heard may be somebody's surname, never a first name then
		foreach ( $people as $p ) {
			$group = self::name_group( $p['first'] );
			if ( null !== $group ) {
				$listed[ $group ][ $p['first'] ][] = $p;
			}
			foreach ( preg_split( '/\s+/', $p['full'] ) as $x ) {
				$words[ $x ] = true;
			}
		}
		if ( ! $listed ) {
			return null;
		}
		$re = '/\b' . $who . '\s+([a-z]{2,})\b(?!\')|\b(?:have|let)\s+([a-z]{2,})\s+(?:walk|hang|do|take|run)\b|\b([a-z]{2,})\s+(?:can|could|will|should|is going to)\s+(?:walk|hang|do|take|run)\b/u';
		if ( ! preg_match_all( $re, $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $all as $mm ) {
			$w = '';
			foreach ( array( 1, 2, 3 ) as $g ) {
				if ( isset( $mm[ $g ] ) && -1 !== $mm[ $g ][1] && '' !== $mm[ $g ][0] ) {
					$w = $mm[ $g ][0];
					break;
				}
			}
			$group = '' === $w || isset( $firsts[ $w ] ) || isset( $words[ $w ] ) ? null : self::name_group( $w );
			if ( null === $group || ! isset( $listed[ $group ] ) ) {
				continue;
			}
			$cands  = $listed[ $group ];
			$before = substr( $t, 0, $mm[0][1] );
			$after  = substr( $t, $mm[0][1] + strlen( $mm[0][0] ) );
			if ( '' !== self::negated( $before ) || preg_match( '/\b(\d{1,3}|' . implode( '|', array_keys( self::$NUM ) ) . ')\s*$/', $before ) ) {
				return null;   // "not for Nicolas", "2 for Nicolas": left as said
			}
			if ( self::name_before( $before, $firsts ) ) {
				$out['notes'][]  = 'who_more';   // "sam and nicolas can walk them": two people, the card asks
				$out['who_said'] = trim( $mm[0][0] );
				return null;
			}
			if ( count( $cands ) > 1 || count( reset( $cands ) ) > 1 ) {
				$out['notes'][] = 'who_two';   // two listed people spell that name: the page asks who
				return null;
			}
			if ( preg_match( '/^\s*(?:and|or|&|\+)\s+([a-z\']+)/', $after, $tw ) && ! self::wish_after( $after ) && ( isset( $firsts[ $tw[1] ] ) || null !== self::name_group( $tw[1] ) || ! preg_match( '/^(?:make|makes|then|also|please|have|let|get|do|keep|send|plan|start|try|give|use|put|walk|walks|in|on|at|for|with|to|from|near|around|by|tomorrow|today|tonight|this|next|[a-z]*day|morning|afternoon|evening|it|them|each|all|two|three|four|five|make)$/', $tw[1] ) ) ) {
				// "for Nicolas and Sam": more than one person, as typed: nobody is chosen and the card asks
				$kept[]          = trim( trim( $mm[0][0] ) . ' ' . trim( $tw[0] ) );
				$t               = preg_replace( '/ +/', ' ', $before . ' | ' . substr( $after, strlen( $tw[0] ) ) );
				$out['notes'][]  = 'who_more';
				$out['who_said'] = end( $kept );
				return null;
			}
			$t = preg_replace( '/ +/', ' ', $before . ' | ' . $after );
			$out['who_heard'] = $w;   // the name as it was said
			$ps = reset( $cands );
			return $ps[0];
		}
		return null;
	}

	/** The words that turn the next thing round, when they stand right before it ("... but not | tomorrow"); else ''. */
	private static function negated( $before ) {
		if ( ! preg_match( '/\b(' . self::NOT . ')\s+((?:[a-z\']+\s+){0,3})$/', (string) $before, $n ) ) {
			return '';   // "don't go to | northtown", "not on | saturday": never across a bar or a comma
		}
		if ( in_array( $n[1], array( 'but', 'no' ), true ) && '' !== trim( $n[2] ) ) {
			// "but" and "no" turn round only what stands right after them ("but | tomorrow"): "but have
			// Sam walk them" names Sam. Unless what follows is itself a turning word ("but not | tomorrow")
			$inner = self::negated( (string) $n[2] );
			return '' === $inner ? '' : $n[1] . ' ' . $inner;
		}
		// a wish may hold its own turning word: "not hung lately | on saturday" asks for Saturday
		return self::ends_in_wish( (string) $before, trim( $n[0] ) ) ? '' : trim( $n[0] );
	}

	/** Whether the turning words the text ends in are a whole wish, or its end ("not hung lately", "where we don't have customers"). */
	private static function ends_in_wish( $before, $neg ) {
		foreach ( ZRP_Hang_Rank::wishes() as $row ) {
			if ( preg_match( '/\b(?:' . $row[1] . ')\s+$/u', $before, $w ) && strlen( trim( $w[0] ) ) >= strlen( $neg ) ) {
				return true;
			}
		}
		return false;
	}

	/** Put back a thing that was turned round, with its "not", among the words that were not used. */
	private static function keep_not( &$t, array &$kept, $neg, $said ) {
		$kept[] = trim( $neg . ' ' . trim( (string) $said ) );
		// the "not" itself goes with it: it must not be left over twice, nor turn the next thing round
		$t = preg_replace( '/\b' . preg_quote( $neg, '/' ) . '\s*\|/', ' | ', $t, 1 );
	}

	/** The nearest length the Plan form offers (ZRP_Plan::HOURS). */
	private static function hours_of( $h ) {
		$all  = ZRP_Plan::HOURS;
		$best = $all[0];
		$d    = 99.0;
		foreach ( $all as $o ) {
			if ( abs( $o - $h ) < $d - 1e-9 ) {
				$d    = abs( $o - $h );
				$best = $o;
			}
		}
		return (float) $best;
	}

	/** An hour said (with am / pm or without) as 0..23, or null. Without one: 6-11 the morning, 12 noon, 1-5 the afternoon. */
	private static function clock( $h, $ampm ) {
		$h = (int) $h;
		if ( $h < 1 || $h > 23 ) {
			return null;
		}
		$ampm = strtolower( (string) $ampm );
		if ( 'pm' === $ampm ) {
			return $h < 12 ? $h + 12 : $h;
		}
		if ( 'am' === $ampm ) {
			return 12 === $h ? 0 : $h;
		}
		if ( $h >= 6 ) {
			return $h;       // 6..23
		}
		return $h + 12;      // 1..5: the afternoon
	}

	/**
	 * What the sentence says. $today: the site's Y-m-d. $ctx:
	 *   people     [ { id, name } ]: who this person may plan a route for (the admin tier: whoever holds Doorhangers; otherwise
	 *              empty, and "for <name>" is left unread)
	 *   me         this person's own id (their own name said is "me")
	 *   day_first  is "5/12" the 5th of December? As the business writes dates when not given
	 * Returns count, count_said, where { kind zip|place, text }, more_places [], date (Y-m-d or ''), day_said, day_two, start
	 * (int or null), hours (float or null), for ({ id, name } or null), product ({ slug, label } or null), wishes [], later [],
	 * turned [], unread [up to MAX_UNREAD phrases], unread_more (how many more there were), doubt [the phrases that may have
	 * mattered: may_matter()], cut (the sentence was longer than MAX_CHARS), glued, who_said, who_heard, notes [code words],
	 * heard { slot: true }.
	 */
	public static function read( $text, $today, array $ctx = array() ) {
		self::$day_first   = isset( $ctx['day_first'] ) ? (bool) $ctx['day_first'] : ZRP_Words::day_first();
		self::$places      = null;
		self::$place_words = null;
		self::$fillers     = null;
		$full = trim( (string) preg_replace( '/\s+/u', ' ', ZRP_Words::utf8( $text ) ) );
		$raw  = mb_substr( $full, 0, self::MAX_CHARS );
		$t    = self::norm( $raw );
		$whole_said = $t;   // the whole sentence as read, for the wishes' last check
		$out  = array( 'cut' => mb_strlen( $full ) > self::MAX_CHARS,   // the sentence was longer than is read: its end was not
			'count' => 3, 'count_said' => 0, 'where' => array( 'kind' => '', 'text' => '' ), 'more_places' => array(), 'date' => '', 'day_said' => '',
			'start' => null, 'hours' => null, 'for' => null, 'product' => null, 'wishes' => array(), 'later' => array(), 'turned' => array(), 'unread' => array(), 'unread_more' => 0, 'glued' => '', 'doubt' => array(), 'notes' => array(), 'heard' => array(), 'who_said' => '', 'day_two' => '' );
		$N    = self::num_re();
		$kept = array();   // things turned round by a "not", put back among the words that were not used
		$maxc = (int) ZRP_Plan::MAX_COUNT;
		$lo   = (int) ZRP_Plan::START_MIN;
		$hi   = (int) ZRP_Plan::START_MAX;

		// ---- a ZIP (before any number is read as something else)
		$code = self::zip_re();
		$word = ZDZ_Postcode::zip() ? 'zip(?:\s*code)?' : '(?:zip|post(?:al)?)(?:\s*code)?';
		if ( self::take( $t, '/\b(?:(?:in|around|near|by|for|at|of)\s+)?(?:the\s+)?(?:' . $word . '\s+)?' . $code . '(?:\s+' . $word . '\b)?/', $m ) ) {
			$neg = self::negated( $m['before'] );
			if ( '' !== $neg ) {
				self::keep_not( $t, $kept, $neg, trim( $m[0] ) );   // "anywhere but 12345"
			} else {
				$out['where'] = array( 'kind' => 'zip', 'text' => ZDZ_Postcode::kept( $m[1] ) );
				// a second ZIP ("12345, actually 12346"): which was meant is asked, both named
				if ( preg_match( '/' . $code . '/', $t, $z2, PREG_OFFSET_CAPTURE ) && $z2[1][0] !== $m[1] && '' === self::negated( substr( $t, 0, $z2[0][1] ) ) ) {
					$out['more_places'] = array( ZDZ_Postcode::kept( $z2[1][0] ) );
					$out['notes'][]     = 'one_place';
					$t                  = substr( $t, 0, $z2[0][1] ) . ' | ' . substr( $t, $z2[0][1] + strlen( $z2[0][0] ) );
				}
			}
		}

		// ---- the business's places said plainly, before any number or month word in them or beside them is read as
		// something else ("Fort May 9 am" is not the 9th of May)
		$found = array();
		$glued = array();
		self::take_known( $t, $found, $kept, false, $glued );

		// ---- how many: "three door-hanger routes", "2 walks", "a couple of routes", "3 two-hour routes"
		$said_len = '';
		$mid      = '((?:(?:' . self::LEN . '|' . self::ADJ . ')\s+){0,4})';
		$or       = '(?:(?:or|to)\s+(' . $N . ')\s+)?';
		$counted  = false;
		if ( self::take( $t, '/\b(' . $N . '|an?|another)\s+' . $or . $mid . self::NOUN . '\b/', $m ) ) {
			$counted = true;   // "three door-hanger routes", "a route", "two or three walks"
		} elseif ( self::take( $t, '/\b' . $mid . '(routes?|walks)\b/', $m ) ) {
			// the job's own words with no number ("door hanger routes port marlow"); one route said is one. "walk" alone
			// is what someone does ("have Sam walk door hangers"), never one walk
			$said_len = $m[1];
			if ( 'route' === $m[2] ) {
				$out['count']      = 1;
				$out['count_said'] = 1;
				$out['heard']['count'] = true;
			}
		} elseif ( self::take( $t, '/\b(' . $N . ')\s+' . $or . $mid . self::NOUN_LOOSE . '\b/', $m ) ) {
			$counted = true;   // "three areas", "2 options": only behind a real number
		}
		if ( $counted ) {
			$n = self::number( $m[1] );
			if ( '' !== $m[2] && null !== self::number( $m[2] ) ) {
				$n = max( (float) $n, self::number( $m[2] ) );   // "two or three routes", "2 to 4 routes": the larger, to pick from
			}
			if ( null !== $n && $n >= 1 ) {
				$out['count_said'] = (int) min( 999, round( $n ) );
				$out['count']      = max( 1, min( $maxc, (int) round( $n ) ) );
				$out['heard']['count'] = true;
				if ( $n > $maxc ) {
					$out['notes'][] = 'count_max';
				}
			}
			$said_len = $m[3];
		}
		if ( '' !== $said_len ) {
			$hv = null;
			if ( preg_match( '/\b(\d(?:\.\d)?|one|two|three|four|an?) (?:hours?|hrs?)\b/', $said_len, $h ) ) {
				$hv = self::number( $h[1] );
			} elseif ( preg_match( '/\b(\d{2,3}) (?:minutes?|mins?)\b/', $said_len, $h ) ) {
				$hv = (int) $h[1] / 60;
			} elseif ( preg_match( '/\bhalf(?: a)? day\b/', $said_len ) ) {
				$hv = (float) ZRP_Plan::MAX_HOURS;
			} elseif ( preg_match( '/\bhour long\b/', $said_len ) ) {
				$hv = 1.0;   // "three hour-long routes": three routes of an hour each
			}
			if ( null !== $hv ) {
				self::set_hours( $out, $hv );
			}
		}

		// ---- "9 to 12", "from 9 to noon", "9am-1pm": from, and how long. Without am or pm, only hours a walk can
		// start at, and never "12-19" (a date).
		$clk = '(\d{1,2})(?::(\d{2}))?\s*(am|pm)?';
		if ( preg_match( '/\b(from\s+|between\s+)?' . $clk . '\s*(?:-|to|till|til|until|through|thru|and)\s*(?:(noon)|' . $clk . ')\b(?!\s*' . self::NOT_HOURS . ')(?!\s*(?:[a-z\']+\s+){0,2}' . self::STREET . '\b)/', $t, $m, PREG_OFFSET_CAPTURE ) && self::range_ok( $t, $m ) ) {
			$g    = array_map( function ( $x ) { return -1 === $x[1] ? '' : $x[0]; }, $m ) + array_fill( 0, 9, '' );
			$lead = '' !== trim( $g[1] );
			$mark = '' !== $g[4] || '' !== $g[5] || '' !== $g[8];
			$a    = self::clock( $g[2], $g[4] );
			$b    = '' !== $g[5] ? 12 : self::clock( $g[6], $g[8] );
			if ( null !== $a && null !== $b && '' === $g[4] && '' === $g[8] && '' === $g[5] && $b <= $a && $b + 12 <= 23 ) {
				$b += 12;   // "9 to 1": one in the afternoon
			}
			$am   = '' !== $g[3] ? (int) $g[3] / 60 : 0;
			$bm   = '' !== $g[7] ? (int) $g[7] / 60 : 0;
			$bare = ! $mark && '' === $g[5] && (int) $g[6] > 12;   // "12-19", "9 to 17": not a walk's hours as people say them
			$ok   = null !== $a && null !== $b && ! $bare && ( $b + $bm ) > ( $a + $am ) && ( $b + $bm ) - ( $a + $am ) <= 8
				&& ( $lead || $mark || ( $a >= $lo && $a <= $hi ) );
			if ( $ok ) {
				$t = substr( $t, 0, $m[0][1] ) . ' | ' . substr( $t, $m[0][1] + strlen( $m[0][0] ) );
				self::set_start( $out, $a, $lo, $hi );
				self::set_hours( $out, ( $b + $bm ) - ( $a + $am ) );
			}
		}

		// ---- how long each walk is
		if ( empty( $out['heard']['hours'] ) ) {
			$tail = '(?:\s+(?:each|apiece|a piece|per (?:route|walk)|long|of walking|or so))?';
			$lead = '(?<!\bin )(?<!\bwithin )(?:(?:for|about|around|roughly|maybe)\s+)*';   // "in 2 hours", "within 10 minutes of the shop": when or where, not how long
			$hv   = null;
			if ( self::take( $t, '/\b' . $lead . '(?:an?|one|1)\s+(?:hour and a half|and a half hours?|1\/2 (?:hours?|hrs?))\b' . $tail . '|\b' . $lead . 'hour and a half\b' . $tail . '/' ) ) {
				$hv = 1.5;
			} elseif ( self::take( $t, '/\b' . $lead . '(?:(?:a |the )?half (?:a |of a )?day|1\/2 (?:a )?day)\b' . $tail . '/' ) ) {
				$hv = (float) ZRP_Plan::MAX_HOURS;
			} elseif ( self::take( $t, '/\b' . $lead . '(\d) 1\/2\s*(?:hours?|hrs?)\b' . $tail . '/', $m ) ) {
				$hv = (int) $m[1] + 0.5;
			} elseif ( self::take( $t, '/\b' . $lead . '(?:1\/2|half)(?: an?)? (?:hour|hr)\b' . $tail . '/' ) ) {
				$hv = 0.5;
			} elseif ( self::take( $t, '/\b' . $lead . '(' . $N . '|an?)(\s+and a half)?\s*(?:hours?|hrs?)\b' . $tail . '/', $m ) ) {
				$hv = self::number( $m[1] );
				$hv = null === $hv ? null : $hv + ( '' !== trim( $m[2] ) ? 0.5 : 0 );
			} elseif ( self::take( $t, '/\b' . $lead . '(\d{2,3})\s*(?:minutes?|mins?)\b' . $tail . '/', $m ) ) {
				$hv = (int) $m[1] / 60;
			}
			if ( null !== $hv ) {
				self::set_hours( $out, $hv );
			}
		}

		// ---- the day
		$part = '';
		$day  = self::take_day( $t, $today, $part, $said, $note, $kept );
		if ( '' !== $said ) {
			$out['day_said'] = (string) preg_replace( '/\s+([,.;])/', '$1', $said );   // as said: "on saturday, the 19th"
		}
		if ( '' !== $day ) {
			$out['date'] = $day;
			$out['heard']['day'] = true;
			// a second day said ("saturday, nah sunday", "tomorrow at 9, actually friday", "saturday,
			// the 19th is out"): which was meant is the person's to say. No day goes on the form, and both are said back
			$wd2 = implode( '|', ZRP_Words::WEEKDAYS );
			$fix = '(?:actually|i mean|i meant|no wait|wait|scratch that|nah|nope|make that|make it|or rather|rather|change that to|change it to|correction|oops|sorry|er|um)';
			if ( preg_match( '/\b' . $fix . '\b[\s,]*(?:to\s+|for\s+|on\s+|it\s+)?((?:the\s+)?(?:' . self::ABBR . '|weekend|week|day after(?: tomorrow)?|next [a-z]+|this [a-z]+|today|tomorrow|tonight|(?:' . $wd2 . ')s?))\b/', $t, $d2 ) ) {
				$out['date']      = '';
				$out['day_two']   = trim( $d2[1] );
				$out['notes'][]   = 'day_two';
				$out['heard']['day'] = false;
			} elseif ( preg_match( '/\b(?:today|tomorrow|tonight|(?:' . $wd2 . ')s?(?!\')|\d{1,2}\/\d{1,2}|the \d{1,2}(?:st|nd|rd|th)|(?:' . ZRP_Words::MONTHS . ')[a-z]*\.?\s+\d{1,2}(?:st|nd|rd|th)?)\b/', $t, $d2 ) ) {
				$out['date']      = '';
				$out['day_two']   = trim( $d2[0] );
				$out['notes'][]   = 'day_two';
				$out['heard']['day'] = false;
			}
		} elseif ( '' !== $note ) {
			$out['notes'][] = $note;
		}

		// ---- from what hour
		$end = null;   // "done by 5", "by noon": when the walking ends
		if ( empty( $out['heard']['start'] ) ) {
			$st   = null;
			$m    = null;
			$bare = false;   // an hour said with no am or pm
			$not  = '(?!\s*' . self::NOT_HOURS . ')(?!\s*(?:[a-z\']+\s+){0,2}' . self::STREET . '\b)';   // never a count ("10 streets"), never an address ("9 Example Ct")
			// "at 2" stands as an hour; "at 2 locations", "at 2 and 3 parks", "at 3 for each walker" do not
			$pnames  = implode( '|', array_filter( array_map( function ( $x ) { $f = strtolower( strtok( trim( (string) ( $x['name'] ?? '' ) ), ' ' ) ); return preg_match( '/^[a-z\']{2,}$/', $f ) ? preg_quote( $f, '/' ) : ''; }, (array) ( $ctx['people'] ?? array() ) ) ) );   // the people on the list, by first name
			$goods   = implode( '|', array_map( function ( $w ) { return str_replace( ' ', '\s+', preg_quote( $w, '/' ) ); }, array_merge( array(), ...array_values( array_column( self::products(), 'words' ) ) ) ) );   // what the hangers are for
			$wished  = implode( '|', array_merge( array_column( ZRP_Hang_Rank::later(), 1 ), array_column( ZRP_Hang_Rank::wishes(), 1 ) ) );   // what the person wishes for
			$daywd   = '(?:tomorrow|today|tonight|this|next|[a-z]*day|the morning|the afternoon|the evening|the dot)';
			$hour_at = '(?=\s*(?:$|\||,|o\'?clock|then|please|so|sharp|tomorrow|today|tonight|this|next|[a-z]*day)\b|\s*$|\s*[|,]'
				. '|\s*(?:to|till|until|and|or)\s+\d{1,2}(?::\d{2})?\s*(?:am|pm|o\'?clock)?\s*(?:$|[|,]|' . $daywd . '\b)'
				. '|\s*for\s+(?:an?|\d(?:\.\d)?|one|two|three|four|half)\s+(?:hours?|hrs?|half|day)\b'
				. '|\s*(?:in|on|with)\s+' . $daywd . '\b'
				. '|\s*or so\b|\s*and\s+(?:an?|\d(?:\.\d)?|one|two|three|four|half)\s+(?:hours?|hrs?)\b|\s*and\s*\|'
				. ( '' !== $pnames ? '|\s*(?:for|with)\s+(?:' . $pnames . ')\b' : '' )   // "at 9 for Sam", "at 9 with Sam", "at 9 or so"
				. ( '' !== $goods ? '|\s*(?:for|with|about|selling|to sell|pushing|promoting)\s+(?:the\s+|our\s+|some\s+)?(?:' . $goods . ')\b' : '' )   // "from 9 for storm lamps"
				// "at 9 near our customers", "from 9 not hung lately": a joining word, then a whole wish; never "at 2 homes", nor "about 2 with big lots"
				. '|(?<=\bat \d|\bat \d\d|\bat \d:\d\d|\bat \d\d:\d\d|\bfrom \d|\bfrom \d\d|\bfrom \d:\d\d|\bfrom \d\d:\d\d|\baround \d|\baround \d\d|\baround \d:\d\d|\baround \d\d:\d\d)'
				. '(?=\s*(?:with|in|near|by|around|close|next|beside|along|where|prefer[a-z]*|favou?r(?:ing)?|focus(?:ed|ing)?|target(?:ing)?|aim(?:ing)?|mostly|mainly|only|not|never|no|avoid|skip|away|haven\'t|havent)\b)'
				. '\s*' . ZRP_Hang_Rank::LEAD . '(?:' . $wished . ')(?![a-z0-9]))';
			$hr   = '(\d{1,2})(?::(\d{2}))?';
			if ( self::take( $t, '/\b(?:(?:done|finished|finish|finishing|wrapped up|wrap up|back|out|ending|ends?)\s+)?(?:by|until|till|til)\s+(?:(noon|midday|lunch)|' . $hr . '\s*(am|pm)?)\b' . $not . '/', $m ) ) {
				$end = '' !== $m[1] ? 12 : self::clock( $m[2], $m[4] );   // a deadline is when it ends, never when it starts
			} elseif ( self::take( $t, '/\bbefore (?:noon|lunch|midday)\b/', $m ) ) {
				$end = 12;   // $m kept: "never before noon" is turned round below
			} elseif ( self::take( $t, '/\b(?:(?:starting|start|from|at|around|about)\s+)*' . $hr . '\s*(?:o\'?clock\s+)?(?:in the |this |that )?(morning|afternoon|evening)\b/', $m ) ) {
				$st = self::clock( $m[1], 'morning' === $m[3] ? 'am' : 'pm' );
				self::minutes_note( $out, $m[2] );
			} elseif ( self::take( $t, '/\b(?:(?:starting|start|from|at|around|about)\s+)+(?:about\s+|around\s+)?' . $hr . '(?:\s*(am|pm)\b|\s*o\'?clock\b|\b' . $hour_at . ')' . $not . '/', $m ) ) {
				$mark = 'am' === $m[3] || 'pm' === $m[3] ? $m[3] : '';
				$st   = self::clock( $m[1], $mark );
				$bare = '' === $mark;
				self::minutes_note( $out, $m[2] );
			} elseif ( self::take( $t, '/\b' . $hr . '\s*(am|pm)\b/', $m ) ) {
				$st = self::clock( $m[1], $m[3] );
				self::minutes_note( $out, $m[2] );
			} elseif ( self::take( $t, '/\b(\d{1,2}):(\d{2})\b' . $not . '/', $m ) ) {
				$st   = self::clock( $m[1], '' );   // "10:00": a time of day, said with its minutes
				$bare = true;
				self::minutes_note( $out, $m[2] );
			} elseif ( self::take( $t, '/\b(?:at |around |from |past )?(?:noon|midday)\b/', $m ) ) {
				$st = 12;
			} elseif ( self::take( $t, '/\bafter lunch\b/', $m ) ) {
				$st = 13;
			}
			// an hour said with no am or pm, on a day said with "afternoon", "evening" or "tonight", is that part of the day
			if ( null !== $st && $bare && $st < 12 && preg_match( '/afternoon|evening|tonight/', $part ) ) {
				$st += 12;
			}
			if ( null === $st && null === $end ) {
				// the part of the day: said with the day ("Saturday morning", "tomorrow early afternoon"), else on its own
				if ( '' !== $part && 'tonight' !== $part ) {
					$st = self::part_hour( $part );
				} elseif ( self::take( $t, '/\b(?:first thing(?: in the morning)?|bright and early)\b/' ) ) {
					$st = 8;
				} elseif ( self::take( $t, '/\b(?:in the |the |that |during the )?' . self::POD . '\b/', $m ) ) {
					$neg = self::negated( $m['before'] );
					if ( '' !== $neg ) {
						self::keep_not( $t, $kept, $neg, trim( $m[0] ) );   // "not in the morning"
					} else {
						$st = self::part_hour( $m[0] );
					}
				} elseif ( self::take( $t, '/\bearly\b/' ) ) {
					$st = 8;
				}
			}
			if ( ( null !== $st || null !== $end ) && is_array( $m ) && isset( $m['before'] ) ) {
				$neg = self::negated( $m['before'] );
				if ( '' !== $neg ) {
					self::keep_not( $t, $kept, $neg, trim( $m[0] ) );   // "never at 8", "not before noon": no hour is read
					$st  = null;
					$end = null;
				}
			}
			if ( null !== $st ) {
				self::set_start( $out, $st, $lo, $hi );
			}
		}
		if ( null !== $end && empty( $out['heard']['start'] ) ) {
			$len = null !== $out['hours'] ? (float) $out['hours'] : 2.0;
			self::set_start( $out, (int) floor( $end - $len ), $lo, $hi );
		}

		// ---- who walks it: only a name the caller handed in
		$people = array();
		foreach ( (array) ( $ctx['people'] ?? array() ) as $p ) {
			$name = trim( (string) ( $p['name'] ?? '' ) );
			if ( '' === $name || empty( $p['id'] ) ) {
				continue;
			}
			$people[] = array( 'id' => (int) $p['id'], 'name' => $name, 'full' => mb_strtolower( $name ), 'first' => mb_strtolower( (string) strtok( $name, ' ' ) ) );
		}
		$firsts = array_count_values( array_map( function ( $p ) { return $p['first']; }, $people ) );
		usort( $people, function ( $a, $b ) { return mb_strlen( $b['full'] ) - mb_strlen( $a['full'] ); } );
		$who = '(?:for|assign(?:ed)?(?: it| them| these| those)? to|give(?: it| them| these| those)? to)';
		$hit = null;
		$who_settled = false;   // the name said was read one way or another (turned round, some, two, more)
		foreach ( array( 'full', 'first' ) as $pass ) {   // a whole name wins over a first name, whoever is listed first
			foreach ( $people as $p ) {
				$nm = $p[ $pass ];
				if ( mb_strlen( $nm ) < 2 ) {
					continue;
				}
				$q  = preg_quote( $nm, '/' );
				// "for Sam", "have Sam walk them", "Sam can walk": never "Sam's house", "let Sam know", "like Sam's routes"
				$re = '/\b' . $who . '\s+' . $q . '\b(?!\')|\bgive\s+' . $q . '\s+(?=(?:' . $N . ')\s|\|)|\b(?:have|let)\s+' . $q . '\s+(?:walk|hang|do|take|run)\b|\b' . $q . '\s+(?:can|could|will|should|is going to|to)\s+(?:walk|hang|do|take|run)\b/u';
				if ( ! self::take( $t, $re, $m ) ) {
					continue;
				}
				$neg = self::negated( $m['before'] );
				if ( 'but' === $neg ) {
					$neg = '';   // "but have Sam walk them", "but for Sam": a plain "but" names Sam; "anyone but Sam" is in NOT whole
				}
				if ( '' !== $neg ) {
					self::keep_not( $t, $kept, $neg, $m[0] );   // "not for Sam"
					$who_settled = true;
					break 2;
				}
				if ( preg_match( '/\b(\d{1,3}|' . implode( '|', array_keys( self::$NUM ) ) . ')\s*$/', $m['before'], $part_n ) ) {
					$kept[] = trim( $part_n[1] . ' ' . trim( $m[0] ) );   // "2 for Sam": some of them, which this cannot plan
					$t      = preg_replace( '/\b' . preg_quote( $part_n[1], '/' ) . '\s*\|/', ' | ', $t, 1 );
					$who_settled = true;
					break 2;
				}
				if ( self::name_before( $m['before'], $firsts ) && preg_match( '/^\s*' . preg_quote( $nm, '/' ) . '\s+(?:can|could|will|should|is going to|to)\b/', $m[0] ) ) {
					// "nicholas and sam can walk them": two people, nobody chosen, the card asks
					$out['notes'][]  = 'who_more';
					$out['who_said'] = trim( $m[0] );
					$who_settled     = true;
					break 2;
				}
				if ( 'first' === $pass && self::same_name_listed( $p['first'], $firsts ) ) {
					// "for nicolas" with Nicolas and Nicholas both listed: dictation writes either name the same way,
					// so the card asks who (the whole name said still picks the one)
					$out['notes'][] = 'who_two';
					$who_settled    = true;
					break 2;
				}
				if ( 'first' === $pass && ( $firsts[ $p['first'] ] ?? 0 ) > 1 ) {
					$out['notes'][] = 'who_two';   // two people share that first name: the page asks who
					$who_settled = true;
					break 2;
				}
				$bar  = strlen( rtrim( $m['before'] ) ) + 2;   // just past the bar the name left (take() leaves " | " and folds the spaces)
				if ( preg_match( '/^\s*(?:and|or|&|\+)\s+([a-z\']+)/', substr( $t, $bar ), $tw ) && ! self::wish_after( substr( $t, $bar ) ) && ( isset( $firsts[ $tw[1] ] ) || ! preg_match( '/^(?:make|makes|then|also|please|have|let|get|do|keep|send|plan|start|try|give|use|put|walk|walks|in|on|at|for|with|to|from|near|around|by|tomorrow|today|tonight|this|next|[a-z]*day|morning|afternoon|evening|it|them|each|all|two|three|four|five|make)$/', $tw[1] ) ) ) {   // a second name, not "and make them short"
					// "for Sam and Pat": more than one person named. Nobody is chosen, the words are said back, and the
					// route's card asks who walks it
					$kept[] = trim( trim( $m[0] ) . ' ' . trim( $tw[0] ) );
					$t      = substr( $t, 0, $bar ) . substr( $t, $bar + strlen( $tw[0] ) );
					$out['notes'][] = 'who_more';
					$out['who_said'] = end( $kept );
					$who_settled = true;
					break 2;
				}
				$hit = $p;
				break 2;
			}
		}
		if ( ! $hit && ! $who_settled && $people ) {
			$hit = self::who_spelled( $t, $people, $firsts, $who, $out, $kept );   // "for Nicolas", dictated for Nicholas
		}
		if ( $hit && (int) ( $ctx['me'] ?? 0 ) !== $hit['id'] ) {
			$out['for'] = array( 'id' => $hit['id'], 'name' => $hit['name'] );
			$out['heard']['for'] = true;
		}
		self::take( $t, '/\bfor (?:me|myself|us|ourselves)\b/' );

		// ---- what the hangers are for: the product said first; a second one said stays in the words that were not used
		$lead_p = '(?:(?:for|about|on|with|to sell|selling|sell|pushing|push|promot(?:e|ing)|advertis(?:e|ing)|focus(?:ed|ing)? on)\s+)?(?:the\s+|our\s+|some\s+)?';
		$tail_p = '\b(?:\s+(?:door\s+)?(?:hangers?|flyers?|fliers?))?';
		$first  = null;
		foreach ( self::products() as $slug => $row ) {
			$alts = implode( '|', array_map( function ( $w ) { return str_replace( ' ', '\s+', preg_quote( $w, '/' ) ); }, $row['words'] ) );
			if ( '' !== $alts && preg_match( '/\b' . $lead_p . '(?:' . $alts . ')' . $tail_p . '/u', $t, $pm, PREG_OFFSET_CAPTURE ) && ( null === $first || $pm[0][1] < $first['at'] ) ) {
				$first = array( 'at' => $pm[0][1], 'len' => strlen( $pm[0][0] ), 'slug' => (string) $slug, 'label' => (string) $row['label'] );
			}
		}
		if ( $first ) {
			$t = preg_replace( '/ +/', ' ', substr( $t, 0, $first['at'] ) . ' | ' . substr( $t, $first['at'] + $first['len'] ) );
			$out['product'] = array( 'slug' => $first['slug'], 'label' => $first['label'] );
			$out['heard']['product'] = true;
			// the same product said again in other words ("for storm lamps, with storm lights") is that
			// product, not words left over; another product said still is
			$same = self::products()[ $first['slug'] ]['words'] ?? array();
			$alts = implode( '|', array_map( function ( $w ) { return str_replace( ' ', '\s+', preg_quote( $w, '/' ) ); }, $same ) );
			for ( $guard = 0; '' !== $alts && $guard < 3 && self::take( $t, '/\b' . $lead_p . '(?:' . $alts . ')' . $tail_p . '/u', $sm ); $guard++ ) {
				if ( '' !== ( $sneg = self::negated( $sm['before'] ) ) ) {
					self::keep_not( $t, $kept, $sneg, trim( $sm[0] ) );
				}
			}
		}

		// ---- what the person wishes for ("big lots", "near our customers", "older homeowners"), by
		// ZRP_Hang_Rank's fixed lists; before the place, so "near our customers" is never read as a place. The ones
		// Charts holds no figure for yet are heard and said back as not ranked yet, never left as words "not used"
		// (and "over 55" never reads as a number that may have mattered). A wish turned round ("not big lots") is put
		// back among the words not used, with its "not": that may have mattered, so the plan waits.
		// A wish is only taken when its own thought (between commas) holds nothing else that is not
		// understood: "low hazard risk", "big lots are bad", "small lots over big lots" are never the wish. The wish is
		// marked in the text (|~|, |~~|, ...: no word, so nothing else reads it) and settled once the place is read.
		$turned = array();
		$wfound = array();   // each wish or "later" heard: type, key, label, also, said
		$lists = array();
		foreach ( ZRP_Hang_Rank::later() as $k => $row ) {
			$lists[] = array( 'later', $k, $row[1], $row[0], (array) ( $row[2] ?? array() ) );
		}
		foreach ( ZRP_Hang_Rank::wishes() as $k => $row ) {
			$lists[] = array( 'wish', $k, $row[1], $row[0], array() );
		}
		foreach ( $lists as $one ) {
			$re = '/\b' . ZRP_Hang_Rank::LEAD . '(?:' . $one[2] . ')(?![a-z0-9])(?!\s+(?:' . self::STREET_SURE . ')\b)' . ZRP_Hang_Rank::TAIL . '/u';
			for ( $guard = 0; $guard < 4 && preg_match( $re, $t, $wmo, PREG_OFFSET_CAPTURE ); $guard++ ) {
				$said   = $wmo[0][0];
				$before = substr( $t, 0, $wmo[0][1] );
				$after  = substr( $t, $wmo[0][1] + strlen( $said ) );
				$neg    = self::negated( $before );
				// a turning word right before the wish turns it round too: "without big lots",
				// "no big lots", "out of hazard zones", "low hazard risk", "too many older homes"; a "but" alone does not
				// ("but not near our customers" is few customers yet, as it reads without it)
				$near_neg = false;   // a turning word right before the wish, from this list: no gap to weigh
				if ( '' === $neg && preg_match( '/\b(without|no|less|fewer|hardly any|not so many|not too many|too|so|none of(?: the)?|none|zero|besides|nix|ditch|off|out of|far from|lay off|stay off|pass on|low|lower|minimal|little|safe from|hate|too much|so much|(?:too|so) much (?:for|of)(?: the)?|let go of|give up(?: on)?|out with(?: the)?|out)\s+$/', $before, $nm ) ) {
					$neg      = $nm[1];
					$near_neg = true;
				} elseif ( '' === $neg && preg_match( '/\bno\s+((?:[a-z\']+\s+){1,3})$/', $before, $nm ) && ! self::may_matter( $nm[1] ) ) {
					$neg      = trim( $nm[0] );   // "no areas with big lots": "no" a few words back still turns it round
					$near_neg = true;
				} elseif ( 'but' === $neg ) {
					$neg    = '';
					$before = (string) preg_replace( '/\bbut\s*$/', ' ', $before );   // the "but" goes with the wish it stood right before
				}
				// a turning word counts for a wish only when it stands right before it: "but not sunday
				// with big lots" turns Sunday round, not big lots; "nothing but big lots", "not only big lots" are wishes
				if ( '' !== $neg && ! $near_neg ) {
					$gap = trim( (string) preg_replace( '/^(?:(?:' . self::NOT . ')(?![a-z\'])\s+)*(?:' . self::NOT . ')(?![a-z\'])\s*/', '', $neg ) );   // whole words: "skipping" is not "skip" + "ping"
					if ( preg_match( '/^nothing but$/', $neg ) || ( 'not' === $neg && 0 === strpos( trim( $said ), 'only ' ) ) ) {
						$before = (string) preg_replace( '/\b' . preg_quote( $neg, '/' ) . '\s*$/', ' ', $before );   // "nothing but", "not only" mean the wish: the words right before it go with it
						$neg    = '';
					} elseif ( '' !== $gap && self::may_matter( $gap ) ) {   // the wish stands only when the words between may have mattered themselves ("but not sunday | with big lots"): those hold the plan
						$neg = '';
					}
				}
				if ( '' !== $neg ) {
					$t        = (string) preg_replace( '/ +/', ' ', preg_replace( '/\b' . preg_quote( $neg, '/' ) . '\s*$/', ' ', $before ) . ' | ' . $after );
					$kept[]   = trim( $neg . ' ' . trim( $said ) );
					$turned[] = end( $kept );   // a wish turned round may have mattered, whatever word turned it
					$out['turned'][] = end( $kept );   // the caller's own list of what may have mattered keeps these too
					continue;
				}
				$wfound[] = array( 'type' => $one[0], 'key' => $one[1], 'label' => $one[3], 'also' => false !== strpos( $said, 'owner' ) ? $one[4] : array(), 'said' => trim( $said ), 'dropped' => false );   // "older homeowners" is homeowners too; "over 55" alone is not
				$t = (string) preg_replace( '/ +/', ' ', $before . ' |' . str_repeat( '~', count( $wfound ) ) . '| ' . $after );
			}
		}

		// ---- where: the business's places said at the end or before a day ("3 routes juniper saturday"), then a
		// capitalised place, then the words after in / around / near
		self::take_known( $t, $found, $kept, true, $glued );
		if ( '' === $out['where']['kind'] ) {
			if ( $found ) {
				ksort( $found );
				$names              = array_values( array_unique( $found ) );
				$out['where']       = array( 'kind' => 'place', 'text' => $names[0] );
				$out['more_places'] = array_slice( $names, 1, 4 );
				if ( isset( $glued[ $names[0] ] ) ) {
					$out['glued']   = $glued[ $names[0] ];   // said as part of a longer name: the caller asks before planning it
					$out['notes'][] = 'place_glued';
				}
			} else {
				self::take_guess( $t, ZRP_Words::said( $raw ), $out, $kept );
			}
		} elseif ( $found ) {
			ksort( $found );
			$out['more_places'] = array_slice( array_values( array_unique( $found ) ), 0, 4 );   // a ZIP and a place: which was meant is asked
			$out['notes'][]     = 'zip_and_place';
		}
		if ( '' !== $out['where']['kind'] ) {
			$out['heard']['where'] = true;
		}
		if ( $out['more_places'] && 'zip' !== $out['where']['kind'] ) {
			$out['notes'][] = 'one_place';
		}

		// ---- the wishes heard, settled now the place is read. A thought (between commas) that
		// holds a wish and also words that are not understood ("low", "are bad", "small lots over") is not the wish: what
		// was said there goes back among the words not used, whole, and the plan waits for a press.
		if ( $wfound ) {
			// only the words right beside a wish are weighed: up to three on each side, never across a comma, a
			// thing already read (a bar) or "for", "at", "by" ("Port Marlow with homeowners | for the evening" keeps the
			// wish). A word there that is not quiet, a quiet word that turns a wish round when it comes after it ("too" is "also" there; "big lots
			// out", "big lots next time", "big lots can go"), or words there that may have mattered ("are out", "some other
			// day") and the wish is not taken: those words and the wish go back, whole, among the words not used.
			$quiet = array_flip( array_merge( self::fillers(), explode( '|', ZRP_Hang_Rank::QUIET ) ) );
			$late  = array_flip( array( 'out', 'so', 'much', 'next', 'time', 'other', 'go', 'gone', 'gotta', 'up', 'later' ) );
			$stop  = array( 'for' => 1, 'at' => 1, 'by' => 1 );
			$parts = explode( ',', $t );
			foreach ( $parts as $pi => $part ) {
				if ( ! preg_match( '/\|~+\|/', $part ) ) {
					continue;
				}
				$tok = preg_split( '/\s+/', trim( (string) preg_replace( '/\|(~+)\|/', ' {$1} ', str_replace( '|', ' | ', preg_replace( '/\|(~+)\|/', '#$1#', $part ) ) ) ) );
				$tok = array_values( array_filter( array_map( function ( $w ) { return preg_match( '/^#(~+)#$/', $w, $m ) ? '{' . strlen( $m[1] ) . '}' : $w; }, (array) $tok ), 'strlen' ) );
				$n   = count( $tok );
				foreach ( $tok as $i => $w ) {
					if ( ! preg_match( '/^\{(\d+)\}$/', $w, $mk ) ) {
						continue;
					}
					$fi   = (int) $mk[1] - 1;
					$side = array( 'before' => array(), 'after' => array() );
					for ( $j = $i - 1, $k = 0; $j >= 0 && $k < 3 && '|' !== $tok[ $j ] && ! preg_match( '/^\{\d+\}$/', $tok[ $j ] ) && ! isset( $stop[ $tok[ $j ] ] ); $j--, $k++ ) {
						$side['before'][ $j ] = $tok[ $j ];
					}
					for ( $j = $i + 1, $k = 0; $j < $n && $k < 3 && '|' !== $tok[ $j ] && ! preg_match( '/^\{\d+\}$/', $tok[ $j ] ) && ! isset( $stop[ $tok[ $j ] ] ); $j++, $k++ ) {
						$side['after'][ $j ] = $tok[ $j ];
					}
					ksort( $side['before'] );
					$near = array_merge( array_values( $side['before'] ), array_values( $side['after'] ) );
					$odd  = (bool) array_filter( $near, function ( $x ) use ( $quiet ) { return ! isset( $quiet[ $x ] ) || 'much' === $x || 'gotta' === $x; } )   // "too much of the older homes"
						|| (bool) array_filter( $side['after'], function ( $x ) use ( $late ) { return isset( $late[ $x ] ); } )
						|| ( $near && self::may_matter( implode( ' ', $near ) ) );
					if ( $odd ) {
						$wfound[ $fi ]['dropped'] = true;
						$whole           = trim( implode( ' ', $side['before'] ) . ' ' . $wfound[ $fi ]['said'] . ' ' . implode( ' ', $side['after'] ) );
						$kept[]          = $whole;
						$turned[]        = $whole;
						$out['turned'][] = $whole;
					}
					foreach ( array_keys( $side['before'] + $side['after'] ) as $j ) {
						$tok[ $j ] = '|';   // said back with the wish, or quiet beside it: never said back again on its own
					}
					$tok[ $i ] = '|';
				}
				$parts[ $pi ] = ' ' . implode( ' ', $tok ) . ' ';
			}
			$t = (string) preg_replace( '/ +/', ' ', preg_replace( '/\|~+\||\{\d+\}/', ' | ', implode( ',', $parts ) ) );
			// a sentence that puts something off ("big lots, next time", "for another day", "at some point") or
			// takes something back ("scratch that", "wait no", "nope", "big lots, out") anywhere: no wish in it is taken;
			// each goes back among the words not used, and the plan waits for a press
			if ( preg_match( '/' . ZRP_Hang_Rank::OFF . '/u', $whole_said ) ) {
				foreach ( $wfound as $fi => $f ) {
					if ( ! $f['dropped'] ) {
						$wfound[ $fi ]['dropped'] = true;
						$kept[]          = $f['said'];
						$turned[]        = $f['said'];
						$out['turned'][] = $f['said'];
					}
				}
			}
			foreach ( $wfound as $f ) {
				if ( $f['dropped'] ) {
					continue;
				}
				if ( 'later' === $f['type'] ) {
					if ( ! in_array( $f['label'], $out['later'], true ) ) {
						$out['later'][] = $f['label'];
					}
					$out['heard']['later'] = true;
					foreach ( $f['also'] as $also ) {
						$out['wishes'][] = $also;
					}
				} else {
					$out['wishes'][] = $f['key'];
				}
			}
			$out['wishes'] = ZRP_Hang_Rank::clean_wishes( $out['wishes'] );   // the list's own order, each once
			if ( $out['wishes'] ) {
				$out['heard']['wishes'] = true;
			}
		}

		// ---- what is left, in the person's own words; and which of it may have mattered
		$all                = array_values( array_unique( array_merge( $kept, self::leftover( $t ) ) ) );
		$out['unread']      = array_slice( $all, 0, self::MAX_UNREAD );
		$out['unread_more'] = max( 0, count( $all ) - self::MAX_UNREAD );   // how many more phrases were not used than are said back
		$out['doubt']       = array_slice( array_values( array_unique( array_merge( array_intersect( $turned, $all ), array_filter( $all, array( __CLASS__, 'may_matter' ) ) ) ) ), 0, self::MAX_UNREAD );   // of all of them, not only the ones said back; and a wish turned round ("no big lots")
		return $out;
	}

	/**
	 * Words that were not used and may have changed the plan: a number (in digits or in words), a word that speaks of a day, a
	 * week, a month or an hour, or a word that turns something round ("near 4100 Example Dr", "two for Sam", "thursday next
	 * week", "don't have Sam walk them"). The caller holds the plan for a press rather than start on a guess. "may" alone is
	 * not a month here: it is mostly the verb.
	 */
	const TURN = 'not|never|nowhere|don\'t|dont|can\'t|cant|cannot|won\'t|wont|without|except|excluding|skip|avoid|instead|rather|minus|forget|doesn\'t|doesnt|didn\'t|isn\'t|is out|are out|is done|are done|s done|was done|were done|is a no|s a no|s out|is no good|s no good|s off|s been done|is a bust|s a bust|off the table|re done|done with|through with|finished with|been to|enough of|same as|was last|were last|last (?:[a-z]*day|week|weekend|month|time|one)|no wait|scratch that|i mean|actually|stay home|been there|enough already|nothing there|done that|finished that|been doing|mean|anyone but|anybody but|anything but|anywhere but|other than|but not|no (?:' . self::NOUN . '|days?|weekends?|mornings?|afternoons?|evenings?|[a-z]*days?)';   // "no" only before a day or a route: "no Sundays", never "no problem"

	public static function may_matter( $words ) {
		$mon = array_diff( explode( '|', ZRP_Words::MONTHS ), array( 'may' ) );
		$ord = 'second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth|eleventh|twelfth|[a-z]+teenth|twentieth|thirtieth|twenty[a-z]*|thirty[a-z]*';   // "first" is mostly "first, ..."; "the 1st" is read as a day
		return (bool) preg_match( '/\d|\b(?:[a-z]*day(?:\'s)?|tomorrow|tonight|weekend|weekday|nights?|weeks?|months?|years?|mornings?|afternoons?|evenings?|noon|midnight|hours?|minutes?|asap|soon|later|earlier|following|after|before|until|till|end|late|middle|beginning|half|couple|few|several|dozen|christmas|thanksgiving|easter|halloween|eve|holidays?|' . self::STREET_SURE . '|'
			. implode( '|', array_keys( self::$NUM ) ) . '|' . $ord . '|' . self::ABBR . '|' . implode( '|', $mon ) . '|' . self::TURN . ')\b/', (string) $words )
			|| (bool) preg_match( '/^\W*(?:no|nothing)\W*$/', (string) $words );   // a "no" or "nothing" standing alone ("for Sam, no, Pat") turns something round
	}

	private static function set_hours( array &$out, $h ) {
		$out['hours'] = self::hours_of( (float) $h );
		$out['heard']['hours'] = true;
		if ( (float) $h > (float) ZRP_Plan::MAX_HOURS + 1e-9 ) {
			if ( ! in_array( 'hours_max', $out['notes'], true ) ) {
				$out['notes'][] = 'hours_max';
			}
		} elseif ( abs( (float) $h - $out['hours'] ) > 1e-9 && ! in_array( 'hours_near', $out['notes'], true ) ) {
			$out['notes'][] = 'hours_near';   // "45 minutes", "2.5 hours": the nearest length the form offers is used, and it says so
		}
	}

	/** "9:30": walks start on the hour, so the minutes are dropped, and it says so. */
	private static function minutes_note( array &$out, $min ) {
		if ( '' !== (string) $min && (int) $min > 0 && ! in_array( 'start_hour', $out['notes'], true ) ) {
			$out['notes'][] = 'start_hour';
		}
	}

	private static function set_start( array &$out, $h, $lo, $hi ) {
		$out['start'] = max( $lo, min( $hi, (int) $h ) );
		$out['heard']['start'] = true;
		if ( (int) $h !== $out['start'] && ! in_array( 'start_moved', $out['notes'], true ) ) {
			$out['notes'][] = 'start_moved';
		}
	}

	/* ------------------------------------------------------------------ the day */

	/**
	 * Takes a day out of $t. Returns Y-m-d, or '' (then $note says why when a day WAS said). $part: morning | afternoon |
	 * evening when said with the day ("Saturday morning"). $said: the words. A day turned round ("not tomorrow") is put
	 * back in $kept with its "not", and $note is day_not: no day is guessed in its place.
	 */
	private static function take_day( &$t, $today, &$part, &$said, &$note, array &$kept ) {
		$part = '';
		$said = '';
		$note = '';
		$base = strtotime( $today . ' 12:00:00 UTC' );
		if ( ! $base ) {
			return '';
		}
		$lead = '(?:(?:on|for|by|come|starting|this coming|coming)\s+)?';
		$pod  = '(?:\s+(?:in the\s+)?' . self::POD . ')?';
		$wd   = implode( '|', ZRP_Words::WEEKDAYS );
		$abbr = self::ABBR;
		$wk   = '(' . $wd . '|' . $abbr . ')';
		$few  = '(\d{1,2}|an?|' . implode( '|', array_keys( self::$NUM ) ) . ')';   // never "a few" or "a couple of": which day that is, is a guess
		$mon  = ZRP_Words::MONTHS;
		$notc = '(?!\s*(?:am|pm|:\d|o\'?clock))';   // "Jan 9 am" is nine in the morning, not the 9th
		$wdp  = '(?:(?:' . $wd . '|' . $abbr . ')\.?\s*,?\s+)?';   // a weekday said before a date goes with it ("Saturday the 19th", "Sat 12/19"); the date decides
		$day  = null;
		$m    = null;
		if ( self::take( $t, '/\b' . $lead . '(?:the )?day after tomorrow' . $pod . '\b/', $m ) ) {
			$day = $base + 2 * 86400;
		} elseif ( self::take( $t, '/\b' . $few . ' (days?|weeks?) from (now|today|tomorrow|(?:this |next )?' . $wk . ')\b' . $pod . '/', $m ) ) {
			$n   = (int) self::number( $m[1] );
			$day = ( 'now' === $m[3] ? $base : self::anchor( $m[3], $base ) ) + max( 1, $n ) * ( 'w' === $m[2][0] ? 7 : 1 ) * 86400;
		} elseif ( self::take( $t, '/\bin ' . $few . ' (days?|weeks?)\b(?: time)?/', $m ) ) {
			$n   = (int) self::number( $m[1] );
			$day = $base + max( 1, $n ) * ( 'w' === $m[2][0] ? 7 : 1 ) * 86400;
		} elseif ( self::take( $t, '/\b' . $lead . 'tomorrow' . $pod . '\b/', $m ) ) {
			$day = $base + 86400;
		} elseif ( self::take( $t, '/\b' . $lead . '(?:today|tonight|(?:right )?now)' . $pod . '\b|\bthis ' . self::POD . '\b/', $m ) ) {
			$day = $base;
		} elseif ( self::take( $t, '/\b' . $lead . $wk . '\.?\s+(?:of\s+)?next week\b' . $pod . '|\bnext week(?:\s+on)?\s+' . $wk . '\b\.?' . $pod . '/', $m ) ) {
			// "Thursday next week", "next week Thursday": that weekday of the week after this one (Monday to Sunday)
			$w    = '' !== $m[1] ? $m[1] : $m[2];
			$mon0 = $base + ( ( 8 - (int) gmdate( 'w', $base ) ) % 7 ?: 7 ) * 86400;   // the coming Monday
			$day  = $mon0 + ( ( self::weekday_no( $w ) + 6 ) % 7 ) * 86400;
		} elseif ( self::take( $t, '/\b' . $lead . $wdp . ( self::$day_first ? '([12]\d|3[01]|0?[1-9])\/(1[0-2]|0?[1-9])' : '(1[0-2]|0?[1-9])\/([12]\d|3[01]|0?[1-9])' ) . '(?:\/(\d{4}|\d{2}))?\b(?!\s*(?:day|hours?|hrs?|an?\b))/', $m ) ) {
			$day = self::dated( (int) $m[ self::$day_first ? 2 : 1 ], (int) $m[ self::$day_first ? 1 : 2 ], $m[3], $base );
		} elseif ( self::take( $t, '/\b' . $lead . $wdp . '(' . $mon . ')\b\.? (?:the )?(\d{1,2})(?:st|nd|rd|th)?\b' . $notc . '(?:,? (\d{4}))?/', $m ) ) {
			$day = self::dated( ZRP_Words::month_no( $m[1] ), (int) $m[2], $m[3], $base );
		} elseif ( self::take( $t, '/\b' . $lead . $wdp . '(?:the )?(\d{1,2})(?:st|nd|rd|th)? (?:of )?(' . $mon . ')\b(?:,? (\d{4}))?/', $m ) ) {
			$day = self::dated( ZRP_Words::month_no( $m[2] ), (int) $m[1], $m[3], $base );
		} elseif ( self::take( $t, '/\b' . $lead . $wdp . 'the (\d{1,2})(?:st|nd|rd|th)\b(?!\s+' . self::STREET . '\b)/', $m ) ) {
			// the coming one: this month's; next month's once this month's has gone by. A month that has no such day
			// ("the 31st", said in November) is not walked past: the day is asked about
			$d  = (int) $m[1];
			$y  = (int) gmdate( 'Y', $base );
			$mo = (int) gmdate( 'n', $base );
			if ( checkdate( $mo, $d, $y ) ) {
				$ts = strtotime( sprintf( '%04d-%02d-%02d 12:00:00 UTC', $y, $mo, $d ) );
				if ( $ts >= $base ) {
					$day = $ts;
				} else {
					$mm = $mo % 12 + 1;
					$yy = $y + ( 12 === $mo ? 1 : 0 );
					$day = checkdate( $mm, $d, $yy ) ? strtotime( sprintf( '%04d-%02d-%02d 12:00:00 UTC', $yy, $mm, $d ) ) : null;
				}
			}
		} elseif ( self::take( $t, '/\b' . $lead . '(?:(this|next)\s+)?(' . $wd . ')s?(?!\')' . $pod . '\b|\b(?:on|for|this|next|by)\s+(' . $abbr . ')\b\.?' . $pod . '|\b(' . $abbr . ')\b\.?(?:(?=\s*(?:$|\||,|\d{1,2}(?::\d{2})?\s*(?:am|pm)\b|at\s+\d|from\s+\d))|\s+' . self::POD . '\b)/', $m ) ) {
			// a short name on its own only where a day plainly stands: at the end, before a comma, an hour or a part of
			// the day ("3 routes northtown sat", "fri 9am", "sat morning"); never "Sun City", "we sat down"
			$w   = '' !== $m[2] ? $m[2] : ( '' !== $m[3] ? $m[3] : $m[4] );
			$day = self::anchor( $w, $base );
		} elseif ( self::take( $t, '/\b(?:(?:on|for|over|during|by)\s+)?next weekend\b/', $m ) ) {
			// the weekend after the coming one; said on a Sunday, the coming Saturday
			$w   = (int) gmdate( 'w', $base );
			$day = 0 === $w ? $base + 6 * 86400 : self::saturday( $base ) + 7 * 86400;
		} elseif ( self::take( $t, '/\b(?:(?:on|for|over|during|by)\s+)?(?:this |the )?weekend\b/', $m ) ) {
			$day = self::saturday( $base );               // Saturday; on a weekend, today
		} elseif ( self::take( $t, '/\b(?:early |sometime |some time )?next week\b/', $m ) ) {
			$w   = (int) gmdate( 'w', $base );
			$day = $base + ( ( 8 - $w ) % 7 ?: 7 ) * 86400;   // the coming Monday
		}
		if ( null === $m ) {
			return '';
		}
		$said = trim( (string) $m[0] );
		$neg  = self::negated( $m['before'] );
		if ( '' !== $neg ) {
			self::keep_not( $t, $kept, $neg, $said );   // "not tomorrow": no day is read, and none is put in its place
			$said = trim( $neg . ' ' . $said );
			$note = 'day_not';
			return '';
		}
		if ( preg_match( '/\bthe\s+last\s+$/', (string) $m['before'] ) ) {
			self::keep_not( $t, $kept, 'the last', $said );   // "the last Saturday of the month": which one is not read here, so none is put on the form
			return '';
		}
		if ( preg_match( '/\blast\s+$/', (string) $m['before'] ) ) {
			self::keep_not( $t, $kept, 'last', $said );   // "last Saturday" has gone by: never the coming one
			$said = 'last ' . $said;
			$note = 'day_out_of_range';
			return '';
		}
		$part = preg_match( '/\b' . self::POD . '\b|\btonight\b/', $said, $pp ) ? $pp[0] : '';
		// a weekday said with a date that is another weekday ("Saturday the 20th"): which was meant is not known
		if ( null !== $day && preg_match( '/^(?:(?:on|for|by|come|starting|this coming|coming)\s+)?(' . $wd . '|' . $abbr . ')\b.*?\d/', $said, $sw ) && self::weekday_no( $sw[1] ) !== (int) gmdate( 'w', $day ) ) {
			$note = 'day_mismatch';
			return '';
		}
		if ( null === $day ) {
			$note = 'day_unread';
			return '';
		}
		if ( $day < $base || $day > $base + (int) ZRP_Plan::MAX_AHEAD * 86400 ) {
			$note = 'day_out_of_range';
			return '';
		}
		return gmdate( 'Y-m-d', $day );
	}

	/** 0 (Sunday) to 6 for a weekday's whole or short name. */
	private static function weekday_no( $w ) {
		foreach ( ZRP_Words::WEEKDAYS as $i => $name ) {
			if ( 0 === strpos( $name, substr( trim( (string) $w ), 0, 3 ) ) ) {
				return $i;
			}
		}
		return 0;
	}

	/** today / tomorrow / a weekday (the coming one) as a noon timestamp. */
	private static function anchor( $w, $base ) {
		$w = trim( (string) preg_replace( '/^(?:this|next)\s+/', '', trim( (string) $w ) ) );
		if ( 'today' === $w ) {
			return $base;
		}
		if ( 'tomorrow' === $w ) {
			return $base + 86400;
		}
		foreach ( ZRP_Words::WEEKDAYS as $i => $name ) {
			if ( 0 === strpos( $name, substr( $w, 0, 3 ) ) ) {
				return $base + ZRP_Words::weekday_ahead( $i, $base ) * 86400;
			}
		}
		return $base;
	}

	/** The coming Saturday; on a Saturday or a Sunday, today. */
	private static function saturday( $base ) {
		$w = (int) gmdate( 'w', $base );
		return $base + ( 0 === $w || 6 === $w ? 0 : ( 6 - $w ) ) * 86400;
	}

	/** A month and a day, with the year when one was said ("12/19/2027" is 2027's), else the coming one; null when there is no such day. */
	private static function dated( $mo, $d, $y, $base ) {
		$y = trim( (string) $y );
		if ( '' === $y ) {
			return ZRP_Words::month_day( (int) $mo, (int) $d, $base );
		}
		$yy = (int) $y < 100 ? 2000 + (int) $y : (int) $y;
		return $mo >= 1 && checkdate( (int) $mo, (int) $d, $yy ) ? strtotime( sprintf( '%04d-%02d-%02d 12:00:00 UTC', $yy, $mo, $d ) ) : null;
	}

	/* ------------------------------------------------------------------ the place */

	/** Every word of four letters or more in the business's place names ("marlow", "exampleton", "falls"). */
	private static $place_words = null;
	private static $places      = null;
	private static function place_words() {
		if ( null === self::$place_words ) {
			self::$place_words = array();
			foreach ( array_keys( self::known() ) as $k ) {
				foreach ( preg_split( '/[^a-z]+/', (string) $k ) as $w ) {
					if ( strlen( $w ) >= 4 ) {
						self::$place_words[ $w ] = true;
					}
				}
			}
		}
		return self::$place_words;
	}

	/** places(), asked once for each sentence. */
	private static function known() {
		if ( null === self::$places ) {
			self::$places = self::places();
		}
		return self::$places;
	}

	/**
	 * Every place this business names, lower case and without accents => { name (as a card says it), city }: the places whose
	 * rules it works by (zrp_trailer_jurisdictions), the neighborhoods inside them (zrp_trailer_places) and the places
	 * Doorhangers keeps addresses for. Longest first. A `city` is heard anywhere in the sentence; a one-word place that is not
	 * one only where a place plainly stands, for it may be an ordinary word ("crest").
	 */
	public static function places() {
		$out = array();
		$add = function ( $name, $city ) use ( &$out ) {
			$name = trim( (string) preg_replace( '/\s+/u', ' ', (string) $name ) );
			$k    = mb_strtolower( ZRP_Words::fold( $name ) );
			if ( strlen( $k ) < 3 || isset( $out[ $k ] ) || preg_match( '/[^a-z0-9 .\'-]|^unincorporated$/', $k ) ) {
				return;   // "Example County (unincorporated)" is an area on paper, not a name people say
			}
			$out[ $k ] = array( 'name' => $name, 'city' => $city );
		};
		foreach ( zrp_trailer_jurisdictions() as $j ) {
			$add( $j['name'], true );
		}
		$more = function_exists( 'zrp_trailer_places' ) ? array_keys( zrp_trailer_places() ) : array();
		foreach ( class_exists( 'ZDH_DB' ) && method_exists( 'ZDH_DB', 'known_places' ) ? array_merge( $more, (array) ZDH_DB::known_places() ) : $more as $name ) {
			$add( preg_replace_callback( '/\b(\d+)([a-z])\b/', function ( $x ) { return $x[1] . strtoupper( $x[2] ); }, ucwords( mb_strtolower( (string) $name ) ) ), false );
		}
		uksort( $out, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ) ?: strcmp( (string) $a, (string) $b ); } );
		return $out;
	}

	/**
	 * The business's places in $t, put in $found (position => name) and taken out.
	 *   first ($late false, before any number or day is read): with a word of place before them; a city, or a place of more
	 *     than one word, on its own. Then the places joined to one found ("... and Exampleton").
	 *   then ($late true, once the day and the hour are out): a one-word place on its own where a place stands: at the end,
	 *     before a bar or a comma ("3 routes juniper saturday").
	 * Never a place right before a street word ("Maple Falls Blvd in Fort May" is Fort May). A place turned round ("anywhere
	 * but Northtown") is put back in $kept with its "not".
	 */
	private static function take_known( &$t, array &$found, array &$kept, $late, array &$glued = array() ) {
		$places = self::known();
		$street = '(?!\s+' . self::STREET . '\b)';
		$n0     = count( $found );
		foreach ( $late ? array( false ) : array( true, false ) as $with ) {
			foreach ( $places as $k => $p ) {
				$one = ! $p['city'] && false === strpos( $k, ' ' );   // a one-word place that is not a city ("crest", "juniper")
				if ( ! $with && $one !== (bool) $late ) {
					continue;
				}
				$q  = str_replace( ' ', '\s+', preg_quote( $k, '/' ) );
				$re = $with
					? '/\b' . self::PREP . '\s+(?:the\s+)?(?:city of\s+|town of\s+)?' . $q . '\b' . $street . '/u'
					: '/\b(?:the\s+)?(?:city of\s+|town of\s+)?' . $q . '\b' . $street . ( $one ? '(?=\s*(?:$|\||,|and\b|or\b))' : '' ) . '/u';
				$guard = 0;
				while ( $guard++ < 6 && preg_match( $re, $t, $m, PREG_OFFSET_CAPTURE ) ) {
					$before = substr( $t, 0, $m[0][1] );
					$t      = $before . ' | ' . substr( $t, $m[0][1] + strlen( $m[0][0] ) );
					$neg    = self::negated( $before );
					if ( '' !== $neg ) {
						self::keep_not( $t, $kept, $neg, trim( $m[0][0] ) );
						continue;
					}
					$found[ $m[0][1] + ( $late ? 50000 : 0 ) ] = $p['name'];
					// a known name inside a longer one ("new northtown", "port marlow county", "fort may heights"): said back
					$g = self::glued( $before, substr( $t, strlen( $before ) + 3 ), $with );
					if ( '' !== $g ) {
						$glued[ $p['name'] ] = trim( str_replace( '{}', trim( $m[0][0] ), $g ) );
					}
				}
			}
		}
		if ( count( $found ) > $n0 || ( ! $late && $found ) ) {
			// "... and Exampleton", "... or Northtown": the places joined to one found, each named as left out (round and round
			// until none is left: "Port Marlow and Northtown or Sampletown")
			$nth = 0;
			do {
				$again = false;
				foreach ( $places as $k => $p ) {
					$q = str_replace( ' ', '\s+', preg_quote( $k, '/' ) );
					while ( $nth < 8 && preg_match( '/\|\s*(?:,\s*)?(?:and|or|&|plus)?\s*(?:(?:in|around|near)\s+)?' . $q . '\b' . $street . '/u', $t, $m, PREG_OFFSET_CAPTURE ) ) {
						$found[ 100000 + ( $nth++ ) + ( $late ? 50000 : 0 ) ] = $p['name'];
						$t     = substr( $t, 0, $m[0][1] ) . ' | ' . substr( $t, $m[0][1] + strlen( $m[0][0] ) );
						$again = true;
					}
				}
			} while ( $again && $nth < 8 );
		}
	}

	/**
	 * When the words right beside a known place make it part of a longer name ("new northtown", "northtown heights", "the
	 * mill quarter of port marlow"), the phrase with {} where the place stood; else ''. A word beside it that only joins,
	 * fills or says a day, an hour or a number is no part of the name.
	 */
	private static function glued( $before, $after, $with ) {
		$fill  = array_flip( array_diff( self::fillers(), array( 'of' ) ) );
		$plain = function ( $w ) use ( $fill ) { return '' === $w || isset( $fill[ $w ] ) || self::may_matter( $w ) || preg_match( '/^(?:' . self::PREP . '|the|city|town|area|zip|each|neighbou?rhoods?|all|only|again|also|if|when|while|where|who|which|is|are|was|were|be|please)$/', $w ); };
		$b = $with ? '' : ( preg_match( '/([a-z\']+)\s*$/', $before, $x ) && ! preg_match( '/[|,]\s*$/', $before ) ? $x[1] : '' );
		$a = preg_match( '/^\s*([a-z\']+)/', $after, $y ) ? $y[1] : '';
		$gb = ! $plain( $b );
		// after it, only a word that carries a name on ("northtown heights", "port marlow county", "fort may heights"): any other
		// word ("selling", "between") is the rest of the sentence
		$ga = (bool) preg_match( '/^(?:county|heights|estates|ranch|hills?|valley|beach|park|village|del|de|la|el|las|los|lake|point|terrace|country|highlands|springs|grove|knolls|ridge|canyon|creek|gardens|square|center|plaza|north|south|east|west|oaks|glen|meadows|shores|bay|island|harbor|station|crossing|downtown|of)$/', $a );
		return $gb || $ga ? ( $gb ? $b . ' ' : '' ) . '{}' . ( $ga ? ' ' . $a : '' ) : '';
	}

	/** None of the business's places was said: a capitalised place after in / around / near, else the words after them. */
	private static function take_guess( &$t, $raw, array &$out, array &$kept ) {
		$wd  = implode( '|', array_map( 'ucfirst', ZRP_Words::WEEKDAYS ) );
		$mon = implode( '|', array_map( 'ucfirst', ZRP_Words::month_names() ) );
		// a capitalised place after in / around / near, as the person wrote it
		if ( preg_match( '/\b(?:in|around|near)\s+((?:\p{Lu}[\p{Ll}0-9\']+)(?:\s+\p{Lu}[\p{Ll}0-9\']+){0,3})(?![\p{L}\'])/u', $raw, $m ) ) {
			$p = trim( $m[1] );
			$last = mb_strtolower( (string) preg_replace( '/^.*\s/u', '', $p ) );
			if ( ! preg_match( '/^(?:I|We|The|A|An|Our|My|This|That|Neighborhoods?|Schools?|Places?|Areas?|' . $mon . '|' . $wd . ')\b/', $p )
				&& ! preg_match( '/^' . self::STREET . '$/', $last ) && false === strpos( $p, "'" ) ) {   // never a street ("Maple Falls Blvd") or someone's ("Sam's")
				$q = str_replace( ' ', '\s+', preg_quote( mb_strtolower( $p ), '/' ) );
				if ( self::take( $t, '/\b(?:in|around|near)\s+' . $q . '\b(?!\s+' . self::STREET . '\b)/u', $g ) ) {
					$neg = self::negated( $g['before'] );
					if ( '' !== $neg ) {
						self::keep_not( $t, $kept, $neg, $g[0] );
						return;
					}
					$out['where']   = array( 'kind' => 'place', 'text' => $p );
					$out['notes'][] = 'place_guess';   // not a place this reader knows: the caller asks before planning it
					return;
				}
			}
		}
		// else the words after in / around / near: Charts knows the place, or asks which was meant. Never words that
		// are plainly something else: a customer, a job, a month, a day, a thing.
		$stop = '(?:the|a|an|my|our|your|me|us|him|her|them|neighbou?rhoods?|communities|community|subdivisions?|developments?|zones?|walking|distance|spanish|english|this|that|these|those|it|them|order|case|general|total|addition|particular|fact|time|person|line|mind|front|back|place|places|area|areas|town|here|there|which|where|what|we|i|you|they|he|she|some|any|all|each|every|one|two|three|four|five|six|seven|eight|nine|ten|case|past|existing|current|other|new|old|customers?|clients?|jobs?|installs?|work|homes?|houses?|schools?|parks?|churches|stores?|' . implode( '|', ZRP_Words::month_names() ) . '|' . implode( '|', ZRP_Words::WEEKDAYS ) . '|today|tomorrow|tonight|mornings?|afternoons?|evenings?|weeks?|months?|days?|hours?|minutes?|\d)';
		if ( preg_match( '/\b(?:in|around|near)\s+(?!' . $stop . '\b)([a-z][a-z\']+(?:\s+(?!(?:for|on|at|by|with|and|or|from|this|next|that|where|who|which|to|so|but|then|please|thanks|' . self::STREET . ')\b)[a-z][a-z\']+){0,2})\b(?!(?:\s+[a-z\']+){0,2}\s+' . self::STREET . '\b)/u', $t, $m, PREG_OFFSET_CAPTURE ) ) {
			$before = substr( $t, 0, $m[0][1] );
			$p      = trim( $m[1][0] );
			$t      = $before . ' | ' . substr( $t, $m[0][1] + strlen( $m[0][0] ) );
			$neg    = self::negated( $before );
			if ( '' !== $neg ) {
				self::keep_not( $t, $kept, $neg, trim( $m[0][0] ) );
				return;
			}
			$out['where']   = array( 'kind' => 'place', 'text' => ucwords( $p ) );
			$out['notes'][] = 'place_guess';
		}
	}

	/* ------------------------------------------------------------------ products, and what is left */

	/** slug => { label, words, charts }: the business's product words, longest first (zrp_hang_product_words). */
	public static function products() {
		$out = array();
		foreach ( zrp_hang_product_words() as $slug => $row ) {
			$words = array_values( array_unique( array_filter( array_map( function ( $w ) { return mb_strtolower( trim( (string) $w ) ); }, (array) ( $row['words'] ?? array() ) ), 'strlen' ) ) );
			usort( $words, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ); } );
			if ( $words && '' !== (string) ( $row['label'] ?? '' ) ) {
				$out[ (string) $slug ] = array( 'label' => (string) $row['label'], 'words' => $words, 'charts' => (string) ( $row['charts'] ?? '' ) );
			}
		}
		return $out;
	}

	/** Words that ask, join or fill, and say nothing on their own. */
	const FILLER = 'let|lets|let\'s|us|do|plan|planning|schedule|make|making|set|up|line|map|out|create|build|get|give|find|show|need|want|wants|would|like|love|to|can|could|will|you|we|i|i\'d|i\'ll|i\'m|im|me|my|our|please|pls|thanks|thank|some|a|an|the|of|and|or|for|in|on|at|around|near|by|with|go|going|gonna|hang|hanging|put|new|um|uh|okay|ok|so|hey|hi|about|that|this|these|those|is|are|be|should|it|them|there|then|also|just|maybe|probably|really|kind|sort|well|now|door|doors|hanger|hangers|flyers|fliers|route|routes|walk|walks|each|per|help|start|starting|from|have|has|got|gotta|wanna|how|if|here|ahead|plus|too|more|next|time|day|days|week|total';

	private static $fillers = null;

	/** FILLER's words, and those of the business's own state or region ("in Northtown, TX"). Read once for each sentence. */
	private static function fillers() {
		if ( null === self::$fillers ) {
			self::$fillers = array_merge( explode( '|', self::FILLER ), ZRP_Words::state_words() );
		}
		return self::$fillers;
	}

	/** What is left between the bars, in the person's own words. A number left over is said: it may have mattered. */
	private static function leftover( $t ) {
		$fill = array_flip( self::fillers() );
		$out  = array();
		foreach ( preg_split( '/\s*(?:\||,)\s*/', $t ) as $piece ) {
			$w = array_values( array_filter( explode( ' ', trim( $piece ) ), 'strlen' ) );
			while ( $w && isset( $fill[ $w[0] ] ) ) {
				array_shift( $w );
			}
			while ( $w && isset( $fill[ $w[ count( $w ) - 1 ] ] ) ) {
				array_pop( $w );
			}
			$real = array_filter( $w, function ( $x ) use ( $fill ) { return ! isset( $fill[ $x ] ) && preg_match( '/[a-z0-9]{2,}|\d/', $x ); } );
			if ( $real ) {
				$out[] = implode( ' ', $w );
			} elseif ( self::may_matter( trim( $piece ) ) ) {
				$out[] = trim( $piece );   // "a week from now": every word a filler word, and still it said something about the day
			}
		}
		return array_values( array_unique( $out ) );
	}
}
