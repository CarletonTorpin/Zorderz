<?php
/**
 * ZNOTE_Remind - a reminder said or typed in the ask bar, read and saved at once.
 *
 * read() is pure: the words in, what they mean out: who it is for, when (a day, the install day, the next visit, or not
 * said), the job named by its customer or street, and the reminder's own words with all of that taken off. No Ai: a fixed
 * table, so the same words always mean the same thing and the sheet can say exactly what was understood.
 *
 * save() then uses the note's own rules (ZNOTE_Notes::add, set_share, set_when), so nothing here can do what the Note
 * sheet could not. It is saved at once, with Undo, or not at all: a step that fails takes the reminder back off.
 *
 * WHICH JOB, in order: one named in the words (zdz_notes_find_projects: only jobs this person may open); else where the
 * phone is or their own recent photos (zdz_notes_project_candidates), taken only when no other job was named; else, only
 * when the reminder needs a job (everyone on it, the install day, the next visit), their own jobs as choices, and nothing
 * is saved until one is pressed.
 * A PLACE NEVER OUTVOTES A NAME. A job that was named and not found is another one than the job where the phone is: that one
 * is offered, never taken. The same goes for a number, for another job in plain words ("the next stop"), and, for everyone,
 * for somebody else in the middle of a sentence: one question is cheap, the wrong crew is not. Words that fit more than one job, or that may be no name at all (ZNOTE_Names), are asked about
 * too, never decided. A Privacy View account has no place and no search by name (a code must never confirm a guessed name),
 * so it saves reminders on no job.
 *
 * WORDS. English. The words every trade shares are here; the rest is the business's own: what people call this app from
 * its Business Profile, who its crew is from ZNOTE_Pack, the order of a date written in figures (3/12) from the Business
 * Profile. What counts as a customer's name is ZNOTE_Names' to say.
 *
 * The page asks the same opening patterns (for_js()) to know when to offer the row; this class decides. Those patterns
 * use only what PCRE and JavaScript share.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-znote-names.php';

class ZNOTE_Remind {

	const MAX_IN = 500;   // characters of an ask that are read: a paste is not a reminder

	/** Before "to", these lead to a place, not to what to do. */
	const ON_THE_WAY = 'go(?:es|ing)?|gets?|comes?|coming|drives?|driving|heads?|headed|heading|back|over|out';

	/** Pattern flags: the page's own are 'i'. */
	private static function re( string $src ): string {
		return '~' . $src . '~iu';
	}

	/* ------------------------------------------------------------------------------------------- how a reminder opens */

	/** What people put in front of a request, said or typed ("ok so", "hey <the business's name>", "can you please"). */
	private static function lead(): string {
		$called = 'assistant|bot|zorderz';
		if ( class_exists( 'ZDZ_Ask_Actions' ) && method_exists( 'ZDZ_Ask_Actions', 'wake_words' ) ) {
			$own = ZDZ_Ask_Actions::wake_words();
			if ( '' !== $own ) {
				$called = $own . '|' . $called;
			}
		}
		return '^(?:(?:ok(?:ay)?|alright|all right|so|hey|hi|yo|um+|uh+|please|pls|quick(?:ly)?|real quick)[\s,.!:-]+'
			. '|(?:hey\s+)?(?:' . $called . ')[\s,.!:-]+'
			. '|(?:can|could|would|will)\s+(?:you|u)\s+(?:please\s+|pls\s+)?'
			. '|i(?:\s+(?:need|want|would like)|\'d like)\s+(?:you\s+)?to\s+|go ahead and\s+)';
	}

	/** Whoever is meant by "everyone": the people on the job. */
	private static function crew(): string {
		$who = 'crew|team|staff|guys|workers|helpers|technicians|techs|installers|painters|movers|carpenters|roofers|framers|fitters|tilers|masons|plumbers|electricians|landscapers|gardeners|cleaners|drivers|glaziers|welders|finishers|mechanics|(?:field|install|pool|tile|paint|roofing|fence|deck|cleaning|moving|demo|framing|plumbing|electrical|drywall|finish|trim|night|warehouse|window|gutter|carpet|flooring|hvac|electric|garage|tree|concrete) (?:crew|team|guys)';
		$own = ZNOTE_Pack::words( 'crew_words' );
		if ( $own ) {
			$who = implode( '|', $own ) . '|' . $who;
		}
		return '(?:everyone|everybody|every one|all of us|us all|us|the (?:whole )?(?:' . $who . ')|' . $who
			. '|whoever(?: (?:goes|is going|is on it|is on the job|goes out))?)';
	}

	/**
	 * A question that starts like a reminder belongs to the chat: "remind me what the gate code is", "remind me where the
	 * ladder is". "Remind me when I'm back there to ..." is still a reminder.
	 */
	const ASKS = '^remind (?:me|myself|us) (?:what|where|how|who|whom|whose|which|whether|if|why|when(?! (?:i|we|you|someone|somebody|anyone|they|the crew)\b))\b';

	/**
	 * The openings, most specific first: [ pattern, who, note only ]. Each is anchored at the start (after lead()), so
	 * "how do I set a reminder" or "did you remind me" is never one.
	 */
	public static function openers(): array {
		$crew = self::crew();
		$set  = '^(?:set|add|make|create|put in|schedule|leave)(?: me)? (?:a |an |up a )?(?:new |quick )?';
		return array(
			array( $set . 'reminder (?:for|to) ' . $crew . '\b', 'job', false ),
			array( $set . 'reminders?\b(?: for (?:me|myself))?', 'me', false ),
			array( '^(?:new |quick )?reminder (?:for|to) ' . $crew . '\b', 'job', false ),
			array( '^(?:new |quick )?reminder\b(?: for (?:me|myself))?', 'me', false ),
			array( '^remind (?:me|myself)\b', 'me', false ),
			// "on the House job" is Mr. House's
			array( '^remind ' . $crew . '\b(?: (?:on|at|for) (?:the|this|that) (?:' . ZNOTE_Names::job_words() . ')\b(?! (?:' . ZNOTE_Names::job_words() . '|day)\b))?', 'job', false ),
			array( '^(?:do not|don\'?t|dont) let me forget\b', 'me', false ),
			array( '^(?:note to self|memo to self|self note)\b', 'me', true ),
		);
	}

	/** The opening patterns for the page: { lead, asks, openers: [ [ pattern, who ] ] }. */
	public static function for_js(): array {
		return array(
			'lead'    => self::lead(),
			'asks'    => self::ASKS,
			'openers' => array_map( static function ( $o ) { return array( $o[0], $o[1] ); }, self::openers() ),
		);
	}

	/** The ask with what people put in front of a request taken off, and curly quotes made plain. */
	public static function tidy( string $s ): string {
		$s    = str_replace( array( "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", '`' ), array( "'", "'", '"', '"', "'" ), $s );
		$s    = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $s ) ), 0, self::MAX_IN );
		$lead = self::re( self::lead() );
		for ( $i = 0; $i < 3; $i++ ) {
			$s = trim( (string) preg_replace( $lead, '', $s ) );
		}
		return trim( (string) preg_replace( '/[?!.\s]+$/u', '', $s ) );
	}

	/** Does the ask open as a reminder? */
	public static function is_reminder( string $text ): bool {
		return null !== self::opening( self::tidy( $text ) );
	}

	/** @return array|null [ who, note only, the words after the opening, the opening's own ] */
	private static function opening( string $t ): ?array {
		if ( preg_match( self::re( self::ASKS ), $t ) ) {
			return null;
		}
		foreach ( self::openers() as $o ) {
			if ( preg_match( self::re( $o[0] ), $t, $m ) ) {
				return array( $o[1], $o[2], (string) substr( $t, strlen( $m[0] ) ), $m[0] );
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------------------------------- days */

	const MONTH = 'january|jan|february|feb|march|mar|april|apr|may|june|jun|july|jul|august|aug|september|sept|sep|october|oct|november|nov|december|dec';
	const NUMS  = array( 'a' => 1, 'an' => 1, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'a couple' => 2, 'a couple of' => 2, 'couple' => 2, 'couple of' => 2, 'a few' => 3, 'few' => 3 );

	private static function day( string $today, int $plus ): string {
		return ( new DateTimeImmutable( $today ) )->modify( sprintf( '%+d days', $plus ) )->format( 'Y-m-d' );
	}

	/** 1 (Monday) to 7 (Sunday). */
	private static function dow( string $ymd ): int {
		return (int) ( new DateTimeImmutable( $ymd ) )->format( 'N' );
	}

	/** The next such weekday after today: a week on when it is today. */
	private static function coming( string $today, int $n ): string {
		$d = ( $n - self::dow( $today ) + 7 ) % 7;
		return self::day( $today, 0 === $d ? 7 : $d );
	}

	/** That weekday in next week (weeks start on Monday): "next Friday" said on a Wednesday is nine days on. */
	private static function in_next_week( string $today, int $n ): string {
		return self::day( $today, ( 8 - self::dow( $today ) ) + ( $n - 1 ) );
	}

	/** A month and a day: this year's, or the next year that has it when this year's is past. '' when there is no such day. */
	private static function month_day( string $today, int $m, int $d, int $y = 0 ): string {
		if ( $m < 1 || $m > 12 || $d < 1 || $d > 31 ) {
			return '';
		}
		if ( $y > 0 ) {
			$y += $y < 100 ? 2000 : 0;
			return checkdate( $m, $d, $y ) ? sprintf( '%04d-%02d-%02d', $y, $m, $d ) : '';
		}
		$ty = (int) substr( $today, 0, 4 );
		for ( $k = 0; $k <= 8; $k++ ) {
			$s = checkdate( $m, $d, $ty + $k ) ? sprintf( '%04d-%02d-%02d', $ty + $k, $m, $d ) : '';
			if ( '' !== $s && $s >= $today ) {
				return $s;
			}
		}
		return '';
	}

	/** 1 to 12 from a month's name, whole or short. */
	private static function month( string $w ): int {
		return 1 + (int) array_search( strtolower( substr( $w, 0, 3 ) ), array( 'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec' ), true );
	}

	/** 1 (Monday) to 7 from a weekday's name, whole or short. */
	private static function weekday( string $w ): int {
		return 1 + (int) array_search( strtolower( substr( $w, 0, 3 ) ), array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ), true );
	}

	/** "3", "three", "a couple" as a number; 0 when it is none. */
	private static function count_of( string $w ): int {
		$w = strtolower( trim( $w ) );
		return ctype_digit( $w ) ? (int) $w : (int) ( self::NUMS[ $w ] ?? 0 );
	}

	/** A date in figures, "3/12", the way the business writes it: day first when it does, else month first. */
	private static function in_figures( string $today, string $a, string $b, string $y, string $order ): string {
		return 'j' === $order ? self::month_day( $today, (int) $b, (int) $a, (int) $y ) : self::month_day( $today, (int) $a, (int) $b, (int) $y );
	}

	/** The order the business writes a date in: 'n' month first, 'j' day first, 'Y' year first. */
	private static function date_order(): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_order' ) ? (string) ZDZ_Business_Profile::date_order() : 'n';
	}

	/**
	 * The day words in $s: [ date => Y-m-d ('' when they name no real day), m => the words matched ], or null.
	 */
	private static function find_day( string $s, string $today, string $order ): ?array {
		$few   = '\d{1,3}|a couple(?: of)?|couple(?: of)?|a few|few|a|an|one|two|three|four|five|six|seven|eight|nine|ten';
		$part  = '(?: (?:morning|afternoon|evening|night))?';
		$the   = '(?:,? the \d{1,2}(?:st|nd|rd|th))?';
		$long  = 'monday|tuesday|wednesday|thursday|friday|saturday|sunday';
		$short = 'mon|tues?|weds?|thurs?|thu|fri|sat|sun';
		$on    = static function ( int $plus ) use ( $today ) { return self::day( $today, $plus ); };
		$rules = array(
			array( '\b(?:on |by )?(?:the )?day after (?:tomorrow|tmrw|tmr)\b', static function () use ( $on ) { return $on( 2 ); } ),
			array( '\b(?:by |on )?(?:tomorrow|tmrw|tmr|tomorow|tommorow|tommorrow)(?: (?:morning|afternoon|evening|night|am|pm))?\b', static function () use ( $on ) { return $on( 1 ); } ),
			array( '\b(?:later )?(?:today|tonight)\b|\bthis (?:morning|afternoon|evening)\b|\b(?:by |at )?(?:the )?end of (?:the )?day\b|\beod\b|\blater on\b|\blater\b(?! (?:this|next) (?:week|month))', static function () use ( $today ) { return $today; } ),
			// the same day: "in an hour", "in 30 minutes", "after lunch"
			array( '\bin (?:a|an|one|\d{1,3}|half an?|a few|a couple(?: of)?|couple(?: of)?|two|three|four|five|six) (?:hours?|hrs?|minutes?|mins?)\b', static function () use ( $today ) { return $today; } ),
			array( '\b(?:a )?week from (?:today|now)\b|\bin (?:a|one|1) week\b', static function () use ( $on ) { return $on( 7 ); } ),
			array( '\bin (' . $few . ') (days?|weeks?)\b', static function ( $m ) use ( $on ) {
				$n = self::count_of( $m[1] );
				return $n > 0 ? $on( $n * ( 0 === stripos( $m[2], 'week' ) ? 7 : 1 ) ) : '';
			} ),
			array( '\b(?:by |at )?(?:the )?end of (?:the |this )?week\b|\b(?:later )?this week\b', static function () use ( $today, $on ) { return $on( max( 0, 5 - self::dow( $today ) ) ); } ),
			array( '\b(?:on |over |this |the )?weekend\b', static function () use ( $today, $on ) { return $on( max( 0, 6 - self::dow( $today ) ) ); } ),
			array( '\bnext week\b', static function () use ( $today ) { return self::in_next_week( $today, 1 ); } ),
			array( '\b(?:by |at )?(?:the )?end of (?:the |this )?month\b', static function () use ( $today ) { return ( new DateTimeImmutable( $today ) )->format( 'Y-m-t' ); } ),
			array( '\bnext month\b', static function () use ( $today ) { return ( new DateTimeImmutable( substr( $today, 0, 8 ) . '01' ) )->modify( '+1 month' )->format( 'Y-m-d' ); } ),
			// A weekday, whole or short (short only after on / by / this / next: "sat" and "sun" are words too), with its part of
			// the day ("Monday morning") and a date beside it ("Friday the 5th") taken off with it.
			array( '\b(?:on |by )?next (' . $long . '|' . $short . ')\.?\b' . $part . $the, static function ( $m ) use ( $today ) { return self::in_next_week( $today, self::weekday( $m[1] ) ); } ),
			array( '(?<!last )\b(?:(?:on|by|this|this coming|coming) (' . $short . ')\.?|(?:on |by |this |this coming |coming )?(' . $long . '|tues|weds|thurs))\b' . $part . $the, static function ( $m ) use ( $today ) {
				return self::coming( $today, self::weekday( '' !== ( $m[1] ?? '' ) ? $m[1] : $m[2] ) );
			} ),
			array( '\b(?:on |by )?(?:the )?(' . self::MONTH . ')\.? (\d{1,2})(?:st|nd|rd|th)?\b(?:,? (\d{4}))?', static function ( $m ) use ( $today ) { return self::month_day( $today, self::month( $m[1] ), (int) $m[2], (int) ( $m[3] ?? 0 ) ); } ),
			array( '\b(?:on |by )?(?:the )?(\d{1,2})(?:st|nd|rd|th)? (?:of )?(' . self::MONTH . ')\b(?:,? (\d{4}))?', static function ( $m ) use ( $today ) { return self::month_day( $today, self::month( $m[2] ), (int) $m[1], (int) ( $m[3] ?? 0 ) ); } ),
			array( '\b(?:on |by |due )?(\d{4})-(\d{1,2})-(\d{1,2})\b', static function ( $m ) use ( $today ) { return self::month_day( $today, (int) $m[2], (int) $m[3], (int) $m[1] ); } ),
			// A date in figures only after "on" / "by" / "due", or with a year: a 1/2 inch screw is never a day.
			array( '\b(?:on|by|due) (\d{1,2})/(\d{1,2})(?:/(\d{2}|\d{4}))?(?=\s*(?:$|[,.;!?]|(?:to|and|at|for|so|please|then|or)\b))', static function ( $m ) use ( $today, $order ) { return self::in_figures( $today, $m[1], $m[2], $m[3] ?? '', $order ); } ),
			array( '\b(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})\b', static function ( $m ) use ( $today, $order ) { return self::in_figures( $today, $m[1], $m[2], $m[3], $order ); } ),
			array( '\b(?:in|by|early|this) (january|february|march|april|may|june|july|august|september|october|november|december)\b(?! \d)', static function ( $m ) use ( $today ) { return self::month_day( $today, self::month( $m[1] ), 1 ); } ),
			array( '\b(?:on|by) the (\d{1,2})(?:st|nd|rd|th)\b|\bthe (\d{1,2})(?:st|nd|rd|th)(?=\s*$|[,.;])', static function ( $m ) use ( $today ) {
				$d     = (int) ( '' !== ( $m[1] ?? '' ) ? $m[1] : $m[2] );
				$first = new DateTimeImmutable( substr( $today, 0, 8 ) . '01' );
				$s     = $first->format( 'Y-m-' ) . sprintf( '%02d', $d );
				if ( $d > (int) $first->format( 't' ) || $s < $today ) {
					$first = $first->modify( '+1 month' );
					$s     = $d >= 1 && $d <= (int) $first->format( 't' ) ? $first->format( 'Y-m-' ) . sprintf( '%02d', $d ) : '';
				}
				return $s;
			} ),
			array( '\b(?:after|before) lunch\b', static function () use ( $today ) { return $today; } ),   // the last: "Friday after lunch" is Friday
		);
		foreach ( $rules as $r ) {
			if ( preg_match( self::re( $r[0] ), $s, $m ) ) {
				return array( 'date' => (string) call_user_func( $r[1], $m ), 'm' => $m[0] );
			}
		}
		return null;
	}

	/** An hour said ("at 3pm", "by noon", "in the morning"): [ hour => 0..23, open => am or pm not said, m => the words ] or null. */
	private static function find_time( string $s ): ?array {
		preg_match_all( self::re( '\b(?:at|by|around|before|after) (\d{1,2})(?::(\d{2}))? ?(am|pm|a\.m\.|p\.m\.|o\'?clock)?(?=\s|$|[,.;])' ), $s, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $all as $x ) {
			$m = array_column( $x, 0 );
			if ( '' === ( $m[2] ?? '' ) . ( $m[3] ?? '' ) && self::counts_things( (string) substr( $s, 0, $x[0][1] ), $m[0], (string) substr( $s, $x[0][1] + strlen( $m[0] ) ) ) ) {
				continue;
			}
			$h     = (int) $m[1];
			$ap    = strtolower( str_replace( '.', '', (string) ( $m[3] ?? '' ) ) );
			$clock = '' === $ap && '' !== ( $m[2] ?? '' ) && $h > 12;   // "at 14:00"
			$open  = 'am' !== $ap && 'pm' !== $ap && ! $clock;
			if ( $h > 23 || ( '' === $ap && ! $clock && ( $h < 1 || $h > 12 ) ) ) {
				continue;   // "at 45 Cedar Road at 3pm" has an hour all the same
			}
			if ( 'pm' === $ap && $h < 12 ) {
				$h += 12;
			} elseif ( 'am' === $ap && 12 === $h ) {
				$h = 0;
			}
			return array( 'hour' => $h, 'open' => $open, 'm' => $m[0] );
		}
		$words = array( 'noon' => 12, 'midday' => 12, 'lunch' => 12, 'lunchtime' => 12, 'in the morning' => 8, 'first thing' => 7, 'first thing in the morning' => 7, 'in the afternoon' => 14, 'in the evening' => 18 );
		if ( preg_match( self::re( '\b(first thing in the morning|first thing|in the morning|in the afternoon|in the evening)\b|\b(?:at|by|around|before) (noon|midday|lunchtime|lunch)\b' ), $s, $m ) ) {
			return array( 'hour' => $words[ strtolower( '' !== ( $m[1] ?? '' ) ? $m[1] : $m[2] ) ], 'open' => false, 'm' => $m[0] );
		}
		return null;
	}

	/** A bare number that is no hour: "look at 12 doors", "after 2 coats", "cut it 36 by 12"; right behind "remind me" it is one ("at 9 meds"). */
	private static function counts_things( string $before, string $said, string $after ): bool {
		$things = '/^ (?:(?!(?:this|us|is|was|as|his|has|yes|always|plus|pls|across|unless|sometimes|perhaps|its|mrs|(?:mon|tues|wednes|thurs|fri|satur|sun)days?|tues|weds|thurs|boys|guys|folks|fellas|girls|ladies|gents|thanks|cheers)\b)\p{L}+s|feet|foot|inch|people|men|percent|more|other|different)\b/iu';
		return ( preg_match( $things, $after ) && ( '' !== trim( $before ) || preg_match( '/^\s*(?:after|before)\b/iu', $said ) || preg_match( '/^ (?-i:\p{Lu})/u', $after ) ) )
			|| ( 0 === stripos( ltrim( $said ), 'by' ) && preg_match( '/\d ?(?:["\']|in|inch|inches|ft|feet|foot|cm|mm|m)? $/iu', $before ) && ! preg_match( '/\b(?:suite|unit|apt|apartment|room|rm|building|bldg|floor|gate|lot|number|no\.?|space|bay|door) ?#?\d+ $/iu', $before ) )   // "out of suite 200 by 6"
			|| ( preg_match( '/\bat (\d{1,2})\s*$/iu', $said, $m ) && preg_match( '/\p{L}/u', $before ) && preg_match( '/^ (?-i:\p{Lu})[\p{L}\'\-]+/u', $after, $w ) && ZNOTE_Names::is_street( $m[1] . $w[0] ) && ! ZNOTE_Names::is_first_name( ltrim( $w[0] ) ) );   // "we're at 9 Quarry"
	}

	/** The day an hour alone means: today when it is still to come, else tomorrow. "At 7" said at 3 pm is 7 this evening. */
	private static function day_of_hour( array $tm, string $today, int $hour ): string {
		$h = (int) $tm['hour'];
		if ( $tm['open'] ) {
			$pm = 12 === $h ? 12 : $h + 12;
			$h  = $h > $hour && $h >= 7 ? $h : ( $pm > $hour ? $pm : ( $h < 7 ? $pm : $h ) );
		}
		return $h > $hour ? $today : self::day( $today, 1 );
	}

	/* ------------------------------------------------------------------------------------------- the job */

	/** "Next time I'm at the store", "when I'm back home": a place, not a visit to a job ("at the Rivera office" is one). */
	private static function not_a_visit(): string {
		$own = ZNOTE_Pack::words( 'places' );
		return '\b(?:(?:at|to|get|go|am|i\'?m|im|back|are|we\'?re) home|(?:at|to) (?:work|lunch)|the (?:' . ZNOTE_Names::places() . ')'
			. ( $own ? '|(?:at|to) (?:' . implode( '|', $own ) . ')' : '' ) . ')\b';
	}

	/* ------------------------------------------------------------------------------------------- the reading */

	/**
	 * What a reminder's words mean. Pure: the same words, day, hour and date order always read the same.
	 *
	 * @param string $text  The ask as typed or said.
	 * @param string $today The site's day, Y-m-d.
	 * @param int    $hour  The site's hour now, 0 to 23.
	 * @param string $order How a date in figures is written ('n' or 'j'); '' asks the Business Profile.
	 * @return array|null null when it does not open as a reminder. Otherwise:
	 *   who 'me' | 'job'; note_only ("note to self": no reminder unless a time is said);
	 *   when 'date' | 'install_day' | 'next_visit' | '' (nothing said); date Y-m-d;
	 *   bad_day (a day that is not on the calendar, "Feb 30"); unclear (a day word that was not understood);
	 *   at_time (an hour was said); hour_said (its words, "at 9", or ''); name (the job named, '' for none);
	 *   weak, low, maybe (how far that is a name at all: ZNOTE_Names); number (what the name is the number of: 'number' for a job, 'estimate', 'invoice', or '');
	 *   elsewhere (another job was said without a name: "the next job"); people (ZNOTE_Names::people_in(), when no job is named); told (all that was said behind the opening);
	 *   body (the reminder's words with the rest taken off); body_named (the same, keeping the job's name: used when no
	 *   job by that name is found).
	 * @param bool   $doubtful False: words that may be no name (weak or maybe) are read as none.
	 */
	public static function read( string $text, string $today, int $hour = 12, string $order = '', bool $doubtful = true ): ?array {
		$t    = self::tidy( $text );
		$open = self::opening( $t );
		if ( null === $open ) {
			return null;
		}
		ZNOTE_Names::sentence( $t );
		$open[2] = self::on_their_way( $open[2], $open[3] );
		$order = '' !== $order ? $order : self::date_order();
		list( $who, $note_only, $rest, $opening ) = $open;
		$out = array( 'who' => $who, 'note_only' => $note_only, 'when' => '', 'date' => '', 'bad_day' => false, 'unclear' => false, 'at_time' => false, 'hour_said' => '', 'name' => '', 'weak' => false, 'low' => false, 'maybe' => false, 'number' => '', 'elsewhere' => false, 'people' => array(), 'told' => '', 'body' => '', 'body_named' => '' );
		// The "to" or "that" right after the opening joins it to the reminder; it is not a place ("remind me to fix ...").
		$tells = ! preg_match( '/^[\s:,\-\x{2013}\x{2014}]*(?:to\s|(?:on|at|for|in|over|out)\s.*\sto\s)/iu', $rest );   // it says how something is, not what to do
		$fact  = 1 === preg_match( '/^[\s:,\-\x{2013}\x{2014}]*that\s/iu', $rest );   // "that the Rivera install moved to Friday" says something: kept as it was said
		$rest  = (string) preg_replace( '/^[\s:,\-\x{2013}\x{2014}]*(?:to|that)\s+/iu', ' ', $rest, 1, $direct );
		$told  = ZNOTE_Names::protect( $rest );
		$fact  = $fact ? $told : '';
		$rest  = self::days_apart( $told );
		$words = static function ( string $w ) use ( $today, $order ): array {   // the words in $w that say a day or an hour
			return array( (string) ( self::find_day( $w, $today, $order )['m'] ?? '' ), (string) ( self::find_time( $w )['m'] ?? '' ),
				preg_match( self::re( '\b\d{1,2}(?::\d\d)? ?(?:am|pm|a\.m\.|p\.m\.)(?=\s)' ), $w, $h ) ? $h[0] : '' );
		};
		$front = $direct ? '' : self::before_the_words( $rest, 'job' === $who ? $opening : '', $words );   // "everyone ON RIVERA to call": the place, before what to do
		$ahead = '' !== $front ? trim( $words( " $front " )[0] ) : '';
		$ahead = '' !== $ahead && ! preg_match( '/^(?:on |for |at )?the \d{1,2}(?:st|nd|rd|th) \p{L}/iu', trim( $front ) ) ? " $front " : '';   // "FRIDAY to load the truck for next Monday": the day in front is when to remind; "the 2nd Rivera job" is no day
		if ( '' === $fact && '' !== $front && preg_match( '/^\s*' . preg_quote( $front, '/' ) . '[\s,:;\-\x{2013}\x{2014}]*\sthat\s+(.+)$/isu', $rest, $m ) ) {
			$fact  = $m[1];   // "everyone at Rivera that the gate code changed"
			$ahead = ' ' . $front . ' ';
			$days  = $words( $ahead );
			$ahead = '' !== $days[0] . $days[1] ? $ahead : '';   // "on Thursday that the inspection is tomorrow": Thursday is when to remind
		}
		$s   = ' ' . $rest . ' ';
		$cut = static function ( string $words ) use ( &$s ) {
			$i = stripos( $s, $words );
			if ( false !== $i ) {
				$s = substr( $s, 0, $i ) . ' ' . substr( $s, $i + strlen( $words ) );
			}
		};

		// The visit: "next time I'm at the Rivera house", "when I'm back there". The job may be named inside it.
		$visit = '';
		$ends  = '(?=\s(?:to|and|so|that)\s|\s[\-\x{2013}\x{2014}]+\s|[,.;]|\s*$)';
		if ( preg_match( self::re( '\b(?:the )?next (?:time|visit|trip)\b(?:[^,.;]{0,30}? (?:' . self::ON_THE_WAY . '|talks?|speaks?) to\b(?! (?:' . ZNOTE_Names::VERBS . ')\b))?[^,.;]*?' . $ends ), $s, $m )
			|| preg_match( self::re( '\bwhen (?:i\'?m|i am|im|we\'?re|we are|i get|we get|i go|we go|you\'?re|you are|someone\'?s|anyone\'?s|they\'?re|they are)(?: back)? (?:there|out there|over there|on ?site|back|at [^,.;]+?|to [^,.;]+?)' . $ends ), $s, $m ) ) {
			if ( ! preg_match( self::re( self::not_a_visit() ), $m[0] ) ) {
				$visit       = $m[0];
				$out['when'] = 'next_visit';
				$cut( $visit );
			}
		}
		if ( '' === $visit && preg_match( self::re( '\bwhen (?:i|we|you|they|someone|somebody) (?:next )?' . ZNOTE_Names::SEE . '\b[^,.;]*?(?=\s(?:to|and|so|that)\s|[,.;])' ), $s, $m )
			&& ZNOTE_Names::sure( ZNOTE_Names::place_said( $m[0], $words, true ) ) ) {
			$visit       = $m[0];   // "when I see Mrs. Rivera", never "when I see a leak"
			$out['when'] = 'next_visit';
			$cut( $visit );
		}
		if ( '' === $out['when'] && preg_match( self::re( '\b(?:on |for |at )?(?:the )?(?:day of (?:the )?install(?:ation)?|install(?:ation)? day)\b|\bwhen (?:we|they|you|i) (?:install|do the install|go to install|go install)(?: it| them)?\b|\b(?:on|at|for) the install\b' ), $s, $m ) ) {
			$out['when'] = 'install_day';
			$cut( $m[0] );
		}

		// A job named, inside the visit's words or anywhere else. A certain name goes before one that may be none.
		$better = static function ( ?array $had, ?array $new ) { return null === $had || ZNOTE_Names::sure( $new ) ? $new : $had; };
		$job    = ZNOTE_Names::find_job( '' !== $visit ? $visit : $s );
		$to_be = trim( str_ireplace( array_filter( '' !== $front ? $words( " $front " ) : array(), 'strlen' ), ' ', " $front " ) );
		if ( '' === $visit && ZNOTE_Names::sure( $job ) && (int) stripos( $s, $job['m'] ) > strlen( $front ) && preg_match( self::re( '^(?:over at|out at|on|at|for|in|doing|working|(?:' . self::ON_THE_WAY . ')\b.* to)\s' ), $to_be ) ) {   // the place said first is where they are to be: "everyone AT RIVERA to bring the ladder from the Blake job"
			$first = ZNOTE_Names::find_job( ' ' . $front . ' ' );
			$first = ZNOTE_Names::sure( $first ) ? $first : ZNOTE_Names::place_said( $front, $words );
			$job   = ZNOTE_Names::sure( $first ) && ( 'job' === $who || preg_match( '/^\s*(?:over |out )?(?:at|on) /i', $first['m'] ) ) ? $first : $job;
		}
		if ( '' !== $visit && ! ZNOTE_Names::sure( $job ) ) {
			$job = $better( $job, ZNOTE_Names::find_job( $s ) );
		}
		if ( ! ZNOTE_Names::sure( $job ) ) {   // or its place alone: "everyone on Rivera to ...", "next time I'm at Rivera's"
			$place = 'job' !== $who && '' !== $visit ? $visit : $front;
			$said  = '' !== $place ? ZNOTE_Names::place_said( $place, $words, '' !== $visit && $place === $visit ) : null;
			// Just for them, and no visit: only a certain name, and only where they will be ("at Rivera to ...", not "for Alex to ...").
			if ( 'job' === $who || '' !== $out['when'] || ( ZNOTE_Names::sure( $said ) && preg_match( '/^(?:over |out )?(?:at|on) /i', $said['m'] ) ) ) {
				$job = $better( $job, $said );
			}
		}
		// Another job, by a number, or in plain words where a place is said ("on the next job"). "On the job" went with the opening.
		$at    = 'job' === $who && preg_match( self::re( ' (?:' . ZNOTE_Names::job_words() . ')$' ), $opening ) ? 'the job ' : '';
		$at    = '' !== $visit ? (string) preg_replace( self::re( '^.*?(?=\b(?:at|on|to|in) |$)' ), '', $visit ) : trim( $at . ltrim( $front ) ); // phpcs:ignore PHPCompatibility.ParameterValues.RemovedPCREModifiers.Removed -- re() adds the delimiters and its modifiers, i and u
		$other = '' !== $at ? ZNOTE_Names::number_in( $at, true ) : null;
		if ( ! ZNOTE_Names::sure( $job ) ) {
			$other = $other ?? ZNOTE_Names::number_in( $s );
			$there = null === $other && '' !== $at ? ZNOTE_Names::elsewhere( $at ) : '';
			if ( '' !== $there ) {
				$other            = ZNOTE_Names::row( '', $there );
				$out['elsewhere'] = true;
			} elseif ( null === $other && 'job' === $who && ( null === $job || ! $doubtful ) ) {   // the words stay: they are what the reminder says
				$out['elsewhere'] = '' !== $visit ? ZNOTE_Names::some_place( $visit ) : ( $tells ? ZNOTE_Names::tells_of_another( $told ) : ZNOTE_Names::has_to_do_with_another( $told ) );
			}
		}
		if ( null !== $other ) {
			$out['number'] = $other['of'] ?? '';
			$job           = $other;
		}
		// Without a capital, and not where the place is said, it says what for: "bring the drill for the concrete job".
		$inside = null !== $job && $job['low'] && ! ZNOTE_Names::is_surname( $job['name'] ) && '' === $visit && ( '' === $front || false === stripos( $front, trim( $job['m'] ) ) );
		if ( null !== $job ) {
			$job['maybe'] = $job['maybe'] || $inside;
			$job          = ! $doubtful && ( $job['weak'] || $job['maybe'] ) ? null : $job;
		}
		$named = '';
		if ( null !== $job ) {
			foreach ( array( 'name', 'weak', 'low', 'maybe' ) as $k ) {
				$out[ $k ] = $job[ $k ];
			}
			// "call about the warranty job" keeps its words, and so do "take a photo of the Rivera house" and "that the Rivera
			// job is off": without them the reminder would only say "Call", "Take a photo of", or "Is off".
			if ( null !== $other && false === stripos( $s, $job['m'] ) ) {   // "on the job 1042", "on the job next door"; a day there is still to be read
				$left     = (string) preg_replace( '/^the job /i', '', $job['m'] );
				$job['m'] = '' !== $job['name'] ? $job['name'] : ( self::find_day( " $left ", $today, $order ) ? $job['m'] : $left );
			}
			$i     = stripos( $s, $job['m'] );
			$in_it = false !== $i && ( $inside || ( '' !== $out['number'] && ! preg_match( '/^(?:on|at|for|to|of|in|from) /i', $other['m'] ) && '' === $at ) || preg_match( '/^the\b/iu', $job['m'] ) )
				&& ( preg_match( '/\p{L}/u', substr( $s, 0, $i ) ) || ! preg_match( '/^\s*(?:(?:to|that)\b|[^\p{L}\p{N}\s]|$)/iu', substr( $s, $i + strlen( $job['m'] ) ) ) );
			$in_it = $in_it || ( false !== $i && preg_match( '/\'s$/iu', $job['m'] )   // "look at Mrs. Rivera's gate", "at Rivera's side door to ring twice"
				&& preg_match( '/^\s+(?!(?:' . ZNOTE_Names::VERBS . '|the|a|an|to|that|and|at|on|for|with|by|before|after|so|today|tomorrow|tonight|next|this|when|if|please|about|in|first)\b)(?-i:\p{Ll})/iu', substr( $s, $i + strlen( $job['m'] ) ) ) );
			$in_it = $in_it || ( false !== $i && '' === trim( substr( $s, 0, $i ) ) && ! preg_match( '/^\W*(?:on|at|for|to|in|over at|out at) /iu', $job['m'] )
				&& preg_match( self::re( '^\s*(?:' . ZNOTE_Names::HAPPENED . '|' . ZNOTE_Names::PERSON_DID . ')\b' ), substr( $s, $i + strlen( $job['m'] ) ) ) );   // "Rivera's install is tomorrow"
			$in_it = $in_it || ( false !== $i && preg_match( self::re( '(?:\'re|\'m|\b(?:am|is|are|was|were|be))\s*$' ), substr( $s, 0, $i ) ) );   // "we're at the Riveras, bring the drill"
			if ( ! preg_match( '/^about\b/iu', $job['m'] ) && ! $in_it && ( false !== $i || '' !== $visit || null !== $other ) ) {
				$cut( $job['m'] );
				$named = ZNOTE_Names::plain( trim( (string) preg_replace( self::re( '^(?:on|at|for|to|of|over at|out at|past|near|by|' . ZNOTE_Names::SEE . ')\s+' ), '', $other['m'] ?? $job['m'] ) ) ); // phpcs:ignore PHPCompatibility.ParameterValues.RemovedPCREModifiers.Removed -- re() adds the delimiters and its modifiers, i and u
			}
		} elseif ( '' !== $visit && ZNOTE_Names::capitals_count() && preg_match( '/(?<=\s)(?!I\'|(?:Mon|Tues|Wednes|Thurs|Fri|Satur|Sun)day)\p{Lu}\p{L}{2,}/u', $visit ) ) {
			$named = ZNOTE_Names::plain( trim( $visit ) );   // somebody is named in a way that was not understood: the words stay on the reminder
		}

		// An hour, then a day.
		$tm = '' !== $ahead ? self::find_time( $ahead ) : null;
		$tm = null === $tm && ( '' === $ahead || '' === $fact ) ? self::find_time( $s ) : $tm;
		if ( null !== $tm ) {
			$out['at_time']   = true;
			$out['hour_said'] = trim( $tm['m'], " \t\n,.;" );
			$cut( $tm['m'] );
		}
		if ( '' === $out['when'] ) {
			$dy = self::find_day( '' !== $ahead ? $ahead : $s, $today, $order );
			if ( null === $dy && null !== $job && '' === $ahead ) {
				// One in front of the name went with it: "the Friday Rivera job". "The 2nd Rivera job" counts jobs, not days.
				$dy = self::find_day( '' !== $job['name'] ? (string) stristr( $job['m'], $job['name'], true ) : ' ' . $job['m'] . ' ', $today, $order );
				$dy = null !== $dy && preg_match( '/^\W*(?:on |for |at )?(?:the )?\d{1,2}(?:st|nd|rd|th)\W*$/iu', $dy['m'] ) ? null : $dy;
			}
			if ( null !== $dy ) {
				$s   = (string) preg_replace( '/' . preg_quote( $dy['m'], '/' ) . '\'s\b/iu', $dy['m'] . ' the', $s, 1 );   // "for today's install": today, for the install
				$has = '' !== $ahead && ! preg_match( '/\b(?:every|each) /iu', $ahead ) ? null : self::day_told( $s, $dy, $today );
				if ( null !== $has ) {
					$s = $has;   // "the install moved to Friday", "Rivera is tomorrow": without its day it would say nothing
				} else {
					$cut( $dy['m'] );
					if ( '' === $out['hour_said'] && preg_match( '/\b(?:(morning|afternoon|evening)|tonight|(?:after|before) lunch)\b/iu', $dy['m'], $w ) ) {
						$out['hour_said'] = '' !== ( $w[1] ?? '' ) ? 'in the ' . strtolower( $w[1] ) : strtolower( $w[0] );   // "Monday afternoon": the note has the day, its words the part of it
					} elseif ( '' === $out['hour_said'] && preg_match( '/\b(?:after|before) lunch\b/iu', $s, $w ) ) {
						$out['hour_said'] = strtolower( $w[0] );   // "Friday after lunch"
						$cut( $w[0] );
					}
				}
				$out['bad_day'] = '' === $dy['date'];
				$out['when']    = '' === $dy['date'] ? '' : 'date';
				$out['date']    = $dy['date'];
			} elseif ( null !== $tm ) {
				$out['when'] = 'date';
				$out['date'] = self::day_of_hour( $tm, $today, $hour );
			}
		}
		if ( preg_match( self::re( '\b(?:in|within) (?:a|an|\d{1,3}) (?:hours?|minutes?|mins?)\b|\b(?:after|before) lunch\b' ), $t ) ) {
			$out['at_time'] = true;   // read as today: say that notes come up by the day
		}
		// A weekday's short name or an hour still in the words was not understood: ask, never "no day was said".
		$out['unclear']    = '' === $out['when'] && ! $out['bad_day'] && (bool) preg_match( self::re( '\b(?:mon|tues?|weds?|thurs?|thu|fri)\b|\b\d{1,2} ?(?:(?:am|pm)\b|[ap]\.m\.)' ), $s );
		if ( '' !== $named && '' !== $front ) {   // "everyone going to Rivera to call": the way there goes with the place
			$s = (string) preg_replace( self::re( '^\s*(?:(?:' . self::ON_THE_WAY . '|working|on the way)\s+)+(?=to\s)' ), ' ', $s ); // phpcs:ignore PHPCompatibility.ParameterValues.RemovedPCREModifiers.Removed -- re() adds the delimiters and its modifiers, i and u
		}
		if ( '' !== $fact ) {
			$s                = '' !== $ahead ? ' ' . $fact . ' ' : self::days_by_name( ' ' . $fact . ' ', $today );   // read on the day that was asked for, its "tomorrow" is the one meant
			$out['hour_said'] = false !== stripos( $s, $out['hour_said'] ) ? '' : $out['hour_said'];
			$named            = '' !== $out['name'] && false !== stripos( ZNOTE_Names::plain( $s ), $out['name'] ) ? '' : $named;
		}
		$out['body']       = self::words_left( $s );
		$out['body_named'] = '' !== $named && '' !== $out['body'] ? $out['body'] . ' (' . $named . ')' : $out['body'];
		$out['people']     = '' === $out['name'] ? ZNOTE_Names::people_in( $told, false, $tells ) : array();
		$out['told']       = ZNOTE_Names::plain( $told );
		return $out;
	}

	/**
	 * "Whoever is going TO RIVERA to ...": the opening took the word that makes it a place. "Everyone who is going to Rivera", "the
	 * crew that is at Rivera": who they are is no part of what to do.
	 */
	private static function on_their_way( string $rest, string $opening ): string {
		$rest = (string) preg_replace( '/^(?:\'s| is| will be) (?=(?:at|on|going|heading|headed|working)\b)/iu', ' ', $rest );   // "whoever's going to"
		if ( preg_match( '/\bwhoever (?:goes|is going)$/iu', $opening ) && preg_match( '/^\s+to\s+(?:(?-i:\p{Lu}|\p{Lo})|\d|(?:the|mr|mrs|ms|miss|dr)\b)/iu', $rest ) ) {
			return ' going' . $rest;
		}
		return (string) preg_replace(
			array(
				'/^\s+(?:that|who)(?:\'s|\'re| is| are| will be| works?) (?=(?:at|on|for|with|in|going|heading|headed|doing|working)\b)/iu',
				'/^\s+(?:that|who) (?:goes|go|will go|drives?) (?=(?:to|back|over|out)\b)/iu',
				'/^\s*@\s*(?=\S)/u',
			),
			array( ' ', ' going ', ' at ' ),
			$rest
		);
	}

	/** Behind these a day is what is told ("moved to Friday", "is tomorrow"), not when to remind. */
	const LEADS_TO_A_DAY = '(?:is|are|was|were|be|isn\'t|aren\'t|not|moved|moves|moving|changed|pushed|postponed|rescheduled|delayed|bumped|until|till|til|from|since|starts?|ends?|opens?|closes?|closed|open|off|and|or|between|through|due|expires?|expiring|comes?|coming|arrives?|arriving|leaves?|leaving)(?: (?:back to|up to|out to|on|for|to|until|till|by|from))?';

	/** These words with the day they tell of still in them; null when the day only says when to remind. */
	private static function day_told( string $s, array $dy, string $today ): ?string {
		$i = stripos( $s, $dy['m'] );
		if ( '' === $dy['date'] || false === $i ) {
			return null;
		}
		$before = substr( $s, 0, $i );
		$told   = preg_match( '/\p{L}.*\b' . self::LEADS_TO_A_DAY . '\s*$/isu', $before )
			|| preg_match( '/\b(?:every|each)\s*$/iu', $before )   // "every Friday": a note comes up once, and its words still say it
			|| ( '' === trim( $before ) && preg_match( '/^\s+(?:is|are|was|will be|isn\'t|won\'t)\b/iu', substr( $s, $i + strlen( $dy['m'] ) ) ) );   // "Monday is a holiday"
		return $told ? self::days_by_name( $s, $today ) : null;
	}

	/** "Tomorrow" as the day it is: a note is read later than it is written. */
	private static function days_by_name( string $s, string $today ): string {
		return (string) preg_replace_callback( '/\b(?:the )?day after (?:tomorrow|tmrw|tmr)\b|\b(?:tomorrow|tmrw|tmr|tomorow|tommorow|tommorrow)\b/iu', static function ( $w ) use ( $today ) {
			return ( new DateTimeImmutable( $today ) )->modify( false !== stripos( $w[0], 'after' ) ? '+2 days' : '+1 day' )->format( 'l' );
		}, $s );
	}

	/** "Friday's Rivera install" is the Friday Rivera install, "this coming Friday" this Friday: so a day can be told from a name. */
	private static function days_apart( string $s ): string {
		$day = '(?:mon|tues|wednes|thurs|fri|satur|sun)day';
		return (string) preg_replace(
			array(
				self::re( '\b(?:this|the) coming (?=' . $day . '\b)' ),
				self::re( '(?<!day before )(?<!day after )\b(?:the |this )?((?:next )?(?:today|tonight|tomorrow|' . $day . '))\'s (?=(?:(?!(?:' . ZNOTE_Names::JOINERS . '|that|and|about)\b)' . ZNOTE_Names::WORD . ' ){1,4}' . ZNOTE_Names::thing() . '\b)' ),
			),
			array( 'this ', 'the $1 ' ),
			$s
		);
	}

	/**
	 * The words between the opening and what to do, where a place is said: "everyone ON RIVERA to call", "the crew AT RIVERA,
	 * bring boots". '' for none. An opening that has "on the job" in it leaves the name bare ("everyone on the job Rivera to
	 * call"): the words get their "on" back.
	 *
	 * @param string   $opening The opening of a reminder for everyone, '' for any other.
	 * @param callable $days    The words in some words that say a day or an hour.
	 */
	private static function before_the_words( string &$rest, string $opening, callable $days ): string {
		$name = ZNOTE_Names::capitals();
		if ( '' !== $opening && ZNOTE_Names::capitals_count() && preg_match( self::re( ' (?:' . ZNOTE_Names::job_words() . ')$' ), $opening )
			&& preg_match( self::re( '^\s*(?:(?:with|of) )?((' . $name . ') (?:to|that)\s.*)$' ), $rest, $w )
			&& null !== ZNOTE_Names::name_in( $w[2] ) && ! array_filter( $days( ' ' . $w[2] . ' ' ), 'strlen' ) ) {
			$rest = ' on ' . $w[1];
		}
		if ( preg_match( '/^\s*(.{2,120}?)(?:(?<!\bgoing|\bheaded|\bheading|\bdriving|\bcoming|\bdue|\bover|\bout|\bback)\s+(?:to(?!\s(?:the \d|next\b|tomorrow\b|(?:mon|tues|wednes|thurs|fri|satur|sun)day\b))|that)\s|\s*[,:;]\s(?!(?<=\d,\s)\d{4}\b)|\s+[\-\x{2013}\x{2014}]+\s)/iu', $rest, $m ) ) {   // "everyone GOING TO RIVERA to call"
			return $m[1];
		}
		return ZNOTE_Names::capitals_count() && preg_match( self::re( '^\s*((?:over at|out at|on|at|for|doing|(?:' . self::ON_THE_WAY . ') to) (?:the )?(?:' . ZNOTE_Names::NUMBER . ' )?' . $name . '(?: family)?)(?= (?-i:\p{Ll}))' ), $rest, $m ) ? $m[1] : '';
	}

	/** What is left, as a reminder's words: "to" and stray joiners off the ends, a capital first. */
	private static function words_left( string $s ): string {
		$s = trim( (string) preg_replace( array( '/\s+/u', '/ (?=[,;.!?](?:\s|$))/u' ), array( ' ', '' ), ZNOTE_Names::plain( $s ) ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$s = trim( (string) preg_replace( '/^(?:[:,;\-\x{2013}\x{2014}]+|(?:to|that|about|of|for|and|so|please)\b)\s*/iu', '', $s ) );
			$s = trim( (string) preg_replace( '/\s*(?:[:,;\-\x{2013}\x{2014}]+|\b(?:and|to|so|please|thanks|thank you|ok|okay)\b)$/iu', '', $s ) );
		}
		if ( '' === $s || ! function_exists( 'mb_strtoupper' ) ) {
			return ucfirst( $s );
		}
		return mb_strtoupper( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 );
	}

	/* ------------------------------------------------------------------------------------------- saving */

	/** Is this job (one the person may open) called by these words: its customer, business, or street? Nothing is searched. */
	private static function is_called( string $pid, int $uid, string $name ): bool {
		$w = self::names_of( $pid, $uid );
		return ZNOTE_Names::is_one_of( array_merge( $w['names'], $w['streets'] ), $name );
	}

	/** What a job is called: [ names (the customer's whole one first), streets ]. */
	private static function names_of( string $pid, int $uid ): array {
		$w = apply_filters( 'zdz_notes_project_words_to_code', null, $pid, $uid );
		return array( 'names' => array_values( (array) ( $w['names'] ?? array() ) ), 'streets' => array_values( (array) ( $w['streets'] ?? array() ) ) );
	}

	/**
	 * The jobs of theirs that go by this name: [ jobs, how ]. how: 'certain' (there is one, and it is called just so), 'some',
	 * 'part' (they go by a part of it: "the Rivera Church job"), 'none', or 'unread' (Jobs did not look: its daily limit, or a
	 * list that could not be read). With $number, $name is that of a job ('number') or of its paper ('estimate', 'invoice').
	 */
	private static function called( string $name, int $uid, string $number = '' ): array {
		$find = static function ( string $n ) use ( $uid, $number ): ?array {
			$raw = '' !== $number ? apply_filters( 'zdz_notes_find_projects', null, $uid, $n, $number ) : apply_filters( 'zdz_notes_find_projects', null, $uid, $n );
			return is_array( $raw ) ? ZNOTE_Notes::offered( $raw, $uid, array( 'named', 'mine' ) ) : null;
		};
		if ( '' !== $number ) {
			$jobs = $find( $name );
			return array( (array) $jobs, null === $jobs ? 'unread' : ( ! $jobs ? 'none' : ( 1 === count( $jobs ) && $jobs[0]['sure'] ? 'certain' : 'some' ) ) );
		}
		foreach ( ZNOTE_Names::spellings( $name ) as $n ) {
			$jobs = $find( $n );
			if ( null === $jobs ) {
				return array( array(), 'unread' );
			}
			if ( $jobs ) {
				$whole = $n === $name || ! preg_match( '/ (?:and|&|\+) /i', $name );   // of two people only the family's name was found
				return array( $jobs, $whole && 1 === count( $jobs ) && $jobs[0]['sure'] ? 'certain' : 'some' );
			}
		}
		$jobs = array();
		foreach ( ZNOTE_Names::also( $name ) as $n ) {
			$jobs = self::and_more( $jobs, (array) $find( $n ) );
		}
		return array( $jobs, $jobs ? 'part' : 'none' );
	}

	/**
	 * The jobs of theirs whose customers a sentence speaks of (ZNOTE_Names::people_in()) and that are none of $here; null when
	 * it speaks of nobody else. A first name alone says little: a colleague may be called so. $strict: somebody whom no job of
	 * theirs belongs to counts too ("Mrs. Quigley", "Quigley's gate"), for a reminder that others would get on the wrong job.
	 */
	private static function spoken_of( int $uid, array $people, string $told, array $here, bool $strict ): ?array {
		$jobs  = array();
		$other = false;
		$team  = $people && class_exists( 'ZDZ_Ask_Context' ) ? ' ' . implode( ' ', ZDZ_Ask_Context::team_names() ) . ' ' : '';
		foreach ( $people as $p ) {
			foreach ( $here as $c ) {
				if ( self::is_called( $c['id'], $uid, $p['name'] ) || ZNOTE_Names::key( $c['city'] ) === ZNOTE_Names::key( $p['name'] ) ) {
					continue 2;
				}
			}
			if ( ! empty( $p['street'] ) ) {
				$jobs  = self::and_more( $jobs, self::called( $p['name'], $uid )[0] );
				$other = true;
				continue;
			}
			$staff  = ! $p['titled'] && false !== strpos( $team, ' ' . ZNOTE_Names::key( $p['name'] ) . ' ' );
			$theirs = array_values( array_filter( self::called( $p['name'], $uid )[0], static function ( $c ) use ( $uid, $p, $strict, $staff ) {
				$names = self::names_of( $c['id'], $uid )['names'];
				return ( ZNOTE_Names::is_one_of( $names, $p['name'] ) || ( '' !== $p['more'] && ZNOTE_Names::is_one_of( $names, $p['more'] ) ) ) && ( $p['plain'] || ( $strict && ! $staff && ! $p['aside'] ) || ! ZNOTE_Names::is_first_name_of( $p['name'], (string) ( $names[0] ?? '' ) ) );
			} ) );
			$other  = $other || $theirs || ( $strict && ( $p['titled'] || ( ! $staff && ZNOTE_Names::surely_somebody( $p['name'] ) ) ) );
			$jobs   = self::and_more( $jobs, $theirs );
		}
		if ( $other ) {
			return $jobs;
		}
		// In small letters, or by a street: Jobs looks through the whole sentence ("harbor view needs the bucket truck").
		$raw = '' !== $told ? apply_filters( 'zdz_notes_find_projects', null, $uid, $told, 'said' ) : null;
		$any = array();   // "ask for Alex": as one says a colleague
		foreach ( $people as $p ) {
			$any[ ZNOTE_Names::key( $p['name'] ) ] = $p['aside'] && ! $p['plain'];
		}
		$raw = array_filter( is_array( $raw ) ? $raw : array(), static function ( $c ) use ( $here, $uid, $team, $strict, $any ) {
			$said = is_string( $c['said'] ?? null ) ? $c['said'] : '';
			$one  = false === strpos( $said, ' ' );
			return '' !== $said && ( $strict || preg_match( '/[\p{Lu}\p{Lo}]/u', $said ) ) && ! ( $one && ( false !== strpos( $team, ' ' . ZNOTE_Names::key( $said ) . ' ' ) || ( ! empty( $any[ ZNOTE_Names::key( (string) preg_replace( "/'s?$/", '', $said ) ) ] ) && ZNOTE_Names::is_first_name( $said ) ) ) )
				&& ! array_filter( $here, static function ( $h ) use ( $c, $uid, $said ) { return $h['id'] === ( $c['id'] ?? '' ) || self::is_called( $h['id'], $uid, $said ); } );
		} );
		$jobs = ZNOTE_Notes::offered( $raw, $uid, array( 'named', 'mine' ) );
		return $jobs ? $jobs : null;
	}

	/**
	 * For a note that was only written near a job: the jobs of theirs that its own words name ("the Rivera job needs two
	 * more", "Job 1042 is done", "Rivera called"), none when no job of theirs is called so; null when no job is named, or one
	 * of $here.
	 */
	public static function jobs_named( int $uid, string $text, array $here ): ?array {
		$t = str_replace( array( "\u{2018}", "\u{2019}" ), "'", mb_substr( $text, 0, self::MAX_IN ) );
		$t = trim( (string) preg_replace( array( '/(?<=[\p{L}\p{N}])\s*\n\s*/u', '/\s+/u' ), array( '. ', ' ' ), $t ) );   // a line is a sentence
		ZNOTE_Names::sentence( $t );
		$t  = ZNOTE_Names::protect( $t );
		$no = ZNOTE_Names::number_in( $t );
		if ( null !== $no ) {
			$jobs = self::called( $no['name'], $uid, $no['of'] )[0];
			return array_intersect( array_column( $here, 'id' ), array_column( $jobs, 'id' ) ) ? null : $jobs;
		}
		$job = ZNOTE_Names::find_job( $t );
		if ( null !== $job && ! $job['weak'] && ! ZNOTE_Names::sure( $job ) && preg_match( self::re( ZNOTE_Names::thing() . '$' ), $job['m'] ) ) {
			$jobs = array_filter( self::called( $job['name'], $uid )[0], static function ( $c ) use ( $uid, $job ) { return self::is_called( $c['id'], $uid, $job['name'] ); } );   // "the rivera job", when there is one
			return ! $jobs || array_intersect( array_column( $here, 'id' ), array_column( $jobs, 'id' ) ) ? null : array_values( $jobs );
		}
		if ( ! ZNOTE_Names::sure( $job ) || ! preg_match( self::re( '(?:^\W*(?:\w+ )?(?:the )?' . ZNOTE_Names::NUMBER . ' | ' . ZNOTE_Names::thing() . '$)' ), $job['m'] ) ) {
			return self::spoken_of( $uid, ZNOTE_Names::people_in( $t, true ), ZNOTE_Names::plain( $t ), $here, false );
		}
		foreach ( $here as $c ) {
			if ( self::is_called( $c['id'], $uid, $job['name'] ) ) {
				return null;
			}
		}
		return self::called( $job['name'], $uid )[0];
	}

	/** These jobs and more of them, each once, at most three. */
	public static function and_more( array $jobs, array $more ): array {
		foreach ( $more as $c ) {
			if ( count( $jobs ) < 3 && ! in_array( $c['id'], array_column( $jobs, 'id' ), true ) ) {
				$jobs[] = $c;
			}
		}
		return $jobs;
	}

	private static function no( string $error ): array {
		return array( 'ok' => false, 'error' => $error );
	}

	/** Why these words cannot be a reminder, or ''. */
	private static function refusal( ?array $r ): string {
		if ( null === $r ) {
			return __( 'Start with "Remind me to …" and say what.', 'zorderz' );
		}
		if ( $r['bad_day'] ) {
			return __( 'That day is not on the calendar. Say it another way, or set the day in Notes.', 'zorderz' );
		}
		if ( $r['unclear'] ) {
			/* translators: %s: a short date as the business writes it, e.g. "Dec 3" */
			return sprintf( __( 'I could not tell which day. Say it like "tomorrow", "Friday" or "%s".', 'zorderz' ), ZNOTE_Notes::day_words( substr( ZNOTE_Today::today(), 0, 4 ) . '-12-03', 'M j' ) );
		}
		if ( 'date' === $r['when'] && ! ZNOTE_Notes::valid_day( $r['date'] ) ) {
			return __( 'Notes can remind you from today up to two years ahead.', 'zorderz' );
		}
		return '';
	}

	/**
	 * Read the words and save the reminder. $in: words, project_id (the job choice that was pressed, '' for none), lat /
	 * lng / acc (the phone's fix).
	 *
	 * @return array { ok, error? }; saved: { saved: true, id, said, lines, ask }; a job must be chosen first:
	 *               { saved: false, need: 'job', choices, words, who, lines }.
	 */
	public static function save( int $uid, array $in ): array {
		if ( ! ZNOTE_DB::ready() ) {
			return self::no( __( 'Notes are not set up yet. Try again in a minute.', 'zorderz' ) );
		}
		if ( ! ZNOTE_Notes::may_use( $uid ) ) {
			return self::no( __( 'Notes are not available on this account.', 'zorderz' ) );
		}
		$today = ZNOTE_Today::today();
		$read  = static function ( bool $doubtful = true ) use ( $in, $today ) {
			return self::read( (string) ( $in['words'] ?? '' ), $today, (int) ZNOTE_Notes::site_now( 'G' ), '', $doubtful );
		};
		$r     = $read();
		$why   = self::refusal( $r );
		if ( '' !== $why ) {
			return self::no( $why );
		}
		$pv        = ZNOTE_Notes::privacy_view( $uid );
		$point     = $pv ? null : ZNOTE_Notes::point( $in );
		$pid       = (string) ( $in['project_id'] ?? '' );
		$lines     = array();
		$offer     = array();
		$needs     = 'job' === $r['who'] || in_array( $r['when'], array( 'install_day', 'next_visit' ), true );
		$unsettled = false;   // a job was named and more than one, or one not certainly, fits: ask first, whoever it is for
		$other     = false;   // a job was named, and the one where the phone is does not go by that name
		$unread    = false;   // a job was named, and nobody could look for it
		$doubt     = $r['weak'] || ( $r['low'] && $needs );   // somebody's name, or only a word: it never decides
		$here      = static function () use ( $uid, $point ): array {
			return ZNOTE_Notes::offered( apply_filters( 'zdz_notes_project_candidates', null, $uid, $point ), $uid );
		};
		if ( '' === $pid && ( ( $pv && ( $doubt || $r['maybe'] ) ) || ( $r['weak'] && ! $needs ) ) ) {
			$r     = $read( false );   // nothing hangs on it: as if it were no name ("remind me tomorrow to finish the Small job")
			$doubt = false;
		}

		if ( '' !== $pid ) {
			if ( null === ZNOTE_Notes::project( $pid, $uid ) ) {
				return self::no( __( 'That job is not one you can open.', 'zorderz' ) );
			}
			$why = 'chosen';   // the choice is the answer: nothing is searched again
		} elseif ( $needs && ! $pv && ! ZNOTE_Notes::jobs_answer() ) {
			return self::no( __( 'There are no jobs to keep notes on here yet. A reminder can be for you, on a day: "Remind me tomorrow to …".', 'zorderz' ) );
		} elseif ( ! $pv ) {
			if ( '' !== $r['name'] ) {
				list( $named, $how ) = self::called( $r['name'], $uid, $r['number'] );
				if ( $r['maybe'] && $named ) {   // a part of a word is no reason to ask ("the way", and Holloway)
					$named = array_values( array_filter( $named, static function ( $c ) use ( $uid, $r ) { return self::is_called( $c['id'], $uid, $r['name'] ); } ) );
					$how   = $named ? $how : 'none';
				}
				if ( 'none' === $how && $r['maybe'] ) {
					$r     = $read( false );   // no job of theirs is called so: it was no name ("at the garden", "at Unit 4")
					$doubt = false;
				} elseif ( 'certain' === $how && ! $doubt ) {
					$pid = $named[0]['id'];
					$why = 'named';
				} elseif ( $named ) {
					$offer     = $doubt || 'part' === $how ? self::and_more( $named, $here() ) : $named;
					$unsettled = true;
					if ( 'certain' === $how && 1 === count( $offer ) ) {   // a doubtful word, and they are nowhere near another job: that one
						$pid   = $offer[0]['id'];
						$why   = 'named';
						$offer = array();
					}
				} elseif ( 'unread' === $how ) {   // Jobs did not look, or not at all of them: never "none"
					$unread = ! $r['maybe'];
				} elseif ( 'none' === $how ) {
					/* translators: %s: the customer or street the person said */
					$lines['none'] = sprintf( __( 'No job of yours matched "%s".', 'zorderz' ), $r['name'] );
				}
			}
			if ( '' === $pid && ! $offer ) {
				$cands = $here();
				$told  = '' === $r['name'] && ! $r['elsewhere'] ? self::spoken_of( $uid, $r['people'], $r['told'], $cands, $needs ) : null;
				$other = null !== $told || ( $cands && ( $r['elsewhere'] || '' !== $r['number'] || ( '' !== $r['name'] && ! self::is_called( $cands[0]['id'], $uid, $r['name'] ) ) ) );
				if ( ! $other && 1 === count( $cands ) && $cands[0]['sure'] ) {
					$pid = $cands[0]['id'];
					$why = $cands[0]['why'];
					unset( $lines['none'] );
				} else {
					$offer = self::and_more( (array) $told, $cands );   // a job was named and this is not it, or it is not certain: offered, never taken
				}
			}
		}

		if ( '' === $pid && ( $needs || $unsettled ) ) {
			if ( $pv ) {
				return self::no( __( 'In Privacy View a reminder from the ask bar is kept on no job. Open a Project marked as a test to add a note there.', 'zorderz' ) );
			}
			if ( ! $offer || $other ) {   // the one where they are is most likely not the one they named: their own too
				$offer = self::and_more( $offer, ZNOTE_Notes::offered( apply_filters( 'zdz_notes_find_projects', null, $uid, '' ), $uid, array( 'mine', 'named' ) ) );
			}
			if ( $unread ) {
				/* translators: %s: the customer or street the person said */
				$lines['none'] = sprintf( __( 'Not all your jobs could be looked through for "%s" just now. If it is not listed here, open the Project and add the reminder there.', 'zorderz' ), $r['name'] );
			}
			return array(
				'ok'      => true,
				'saved'   => false,
				'need'    => 'job',
				'choices' => ZNOTE_Notes::told_apart( $offer, $uid ),
				'words'   => '' !== $r['body'] && ! $r['low'] ? $r['body'] : $r['body_named'],   // a word that may be no name is shown with the rest
				'who'     => $r['who'],
				'lines'   => array_values( $lines ),
			);
		}

		if ( '' === $pid && $unread ) {
			/* translators: %s: the customer or street the person said */
			$lines['none'] = sprintf( __( 'Not all your jobs could be looked through for "%s" just now, so this is on no job. To keep it with the job, open the Project and add it there.', 'zorderz' ), $r['name'] );
		}

		// The job's own name comes off the words once the note is on that job; else it stays, so nothing said is lost.
		$on_it = 'named' === $why || ( '' !== $pid && ( $r['elsewhere'] || ( '' !== $r['name'] && self::is_called( $pid, $uid, $r['name'] ) ) ) );
		$body  = $on_it ? $r['body'] : $r['body_named'];
		if ( '' === $body ) {
			return self::no( __( 'Say what to be reminded of: "Remind me to …".', 'zorderz' ) );
		}
		if ( '' !== $r['hour_said'] ) {
			$body .= ' (' . $r['hour_said'] . ')';   // a note comes up by the day, so the hour is kept in its words
		}
		$add = ZNOTE_Notes::add( $uid, array(
			'body'       => $body,
			'origin'     => 'ask',
			'project_id' => $pid,
			'lat'        => $point ? $point['lat'] : null,
			'lng'        => $point ? $point['lng'] : null,
			'acc'        => $point ? $point['acc'] : null,
			'_why'       => $why,
			'_no_guess'  => true,   // which job was decided above
		) );
		if ( empty( $add['ok'] ) ) {
			return $add;
		}
		$id   = (int) $add['id'];
		$kind = $r['when'];
		$date = $r['date'];
		$by   = '' !== $kind ? 'said' : 'guess';
		if ( '' === $kind ) {
			if ( $r['note_only'] ) {
				$kind = 'none';
			} elseif ( '' !== $pid ) {
				$kind = 'install_day';   // on a job and no time said: the install day, or, with none on the calendar, the next time there
			} else {
				$kind          = 'date';
				$date          = self::day( $today, 1 );
				$lines['when'] = __( 'No day was said, so: tomorrow.', 'zorderz' );
			}
		}
		$steps = array(
			'job' === $r['who'] ? ZNOTE_Notes::set_share( $uid, $id, 'job' ) : array( 'ok' => true ),
		);
		if ( ! empty( $steps[0]['ok'] ) && 'none' !== $kind ) {
			$steps[] = ZNOTE_Notes::set_when( $uid, $id, $kind, $date, $by );
		}
		foreach ( $steps as $res ) {
			if ( empty( $res['ok'] ) ) {
				ZNOTE_Notes::remove( $uid, $id );   // nothing half set
				return self::no( (string) $res['error'] );
			}
		}
		if ( $r['at_time'] ) {
			$lines[] = __( 'Notes come up on your Today list by the day, not at an hour.', 'zorderz' );
		}
		if ( 'job' === $r['who'] ) {
			$ref     = (string) ( ZNOTE_Notes::row( $id )['mkt_ref'] ?? '' );
			$lines[] = '' !== $ref
				/* translators: %s: a kind of marketing, e.g. "trailer" */
				? sprintf( __( 'Everyone on the job sees it on the Project; it is on the card for the %s too. Nobody is sent a message.', 'zorderz' ), ZNOTE_Mkt::word( ZNOTE_Mkt::kind_of( $ref ) ) )
				: __( 'Everyone on the job sees it on the Project. Nobody is sent a message.', 'zorderz' );
		}
		return array( 'ok' => true, 'saved' => true, 'id' => $id, 'said' => $add['said'], 'lines' => array_values( $lines ), 'ask' => '' !== $pid ? array() : ZNOTE_Notes::told_apart( $offer, $uid ) );
	}
}
