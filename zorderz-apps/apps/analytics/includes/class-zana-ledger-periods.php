<?php
/**
 * ZANA_Ledger_Periods — the periods a question names, in the site's time zone. Pure (a clock and a zone are injected).
 *
 * One reader (read()) for everyone who asks, and one rule: every word about time is understood, or none of it is used. A
 * day is that day and never its month; a week, a season, a weekday, "ago" or a number beside a month that is no day of it
 * leaves the question unread.
 *
 * period_in() is for an answer given by code: "this year", "last month", "Q3 2025", "the last 90 days", "since 10 June",
 * "from 1 June to 7 June", "05/06/2026" as array( from Y-m-d, to Y-m-d, label ). It answers null when the question names
 * no period, and false when it names one that has no one reading here ("before June 2", "the first week of June"), one
 * still to come, or two: such a question goes to the chat's planner instead of being answered for a different period. A
 * period still running ends today and says "so far".
 *
 * named() is for figures that are handed over with their own dates written on them (the chat's data block): every period
 * a text names, two of them for a comparison, and none when unclear() says that one was not understood.
 *
 * month_window() is the home figures' month: its dates (for the ledger's date columns) and its edges in UTC (for the
 * CRM's UTC times).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Ledger_Periods {

	/** Injected in tests: unix "now" and the zone. */
	public static $now = null;
	public static $tz  = null;

	/** How far back a home-figures month may be asked for. */
	const MAX_MONTHS_BACK = 36;

	const MONTHS = array( 'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6, 'july' => 7,
		'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12, 'jan' => 1, 'feb' => 2, 'mar' => 3,
		'apr' => 4, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12 );

	const NUMBER_WORDS = array( 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8,
		'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'fourteen' => 14, 'fifteen' => 15, 'eighteen' => 18, 'twenty' => 20, 'thirty' => 30, 'sixty' => 60, 'ninety' => 90 );

	public static function tz(): DateTimeZone {
		if ( self::$tz instanceof DateTimeZone ) {
			return self::$tz;
		}
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	}

	public static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	/** A local calendar day, Y-m-d, $offset days from today. */
	public static function day( int $offset = 0 ): string {
		$d = new DateTime( '@' . self::now() );
		$d->setTimezone( self::tz() );
		if ( $offset ) {
			$d->modify( ( $offset > 0 ? '+' : '' ) . $offset . ' days' );
		}
		return $d->format( 'Y-m-d' );
	}

	public static function today(): string {
		return self::day();
	}

	/** The day the business's week begins, 1 = Monday to 7 = Sunday (Settings > General, "Week starts on"). */
	public static function week_start(): int {
		$d = function_exists( 'get_option' ) ? (int) get_option( 'start_of_week', 1 ) : 1;
		return $d >= 1 && $d <= 6 ? $d : ( 0 === $d ? 7 : 1 );
	}

	/** The first day of the week that a day is in. */
	public static function week_of( string $ymd ): string {
		$t = strtotime( $ymd . ' 12:00:00 UTC' );
		return gmdate( 'Y-m-d', $t - ( ( (int) gmdate( 'N', $t ) - self::week_start() + 7 ) % 7 ) * 86400 );
	}

	/** The week that a day is in, still running or whole: array( from, to, label ). */
	public static function week( string $ymd ): array {
		$from = self::week_of( $ymd );
		$t    = strtotime( $from . ' 12:00:00 UTC' );
		$to   = gmdate( 'Y-m-d', $t + 6 * 86400 );
		return self::today() <= $to ? array( $from, self::today(), 'this week (from ' . gmdate( 'l', $t ) . ')' ) : array( $from, $to, 'last week (' . gmdate( 'l', $t ) . ' to ' . gmdate( 'l', $t + 6 * 86400 ) . ')' );
	}

	/** The first day of a rolling window of $months months ending on $today (Aug 31 back 6 -> Mar 1). */
	public static function back( string $today, int $months ): string {
		$y  = (int) substr( $today, 0, 4 );
		$mo = (int) substr( $today, 5, 2 ) - $months;
		$d  = (int) substr( $today, 8, 2 );
		while ( $mo < 1 ) {
			$mo += 12;
			$y--;
		}
		$last = (int) gmdate( 't', gmmktime( 0, 0, 0, $mo, 1, $y ) );
		return gmdate( 'Y-m-d', gmmktime( 0, 0, 0, $mo, min( $d, $last ) + 1, $y ) );
	}

	/** A Y-m-d moved by whole months, the day clamped to the month's last. */
	public static function shift_months( string $ymd, int $months ): string {
		$y  = (int) substr( $ymd, 0, 4 );
		$mo = (int) substr( $ymd, 5, 2 ) + $months;
		while ( $mo < 1 ) {
			$mo += 12;
			$y--;
		}
		while ( $mo > 12 ) {
			$mo -= 12;
			$y++;
		}
		$d = min( (int) substr( $ymd, 8, 2 ), (int) gmdate( 't', gmmktime( 0, 0, 0, $mo, 1, $y ) ) );
		return sprintf( '%04d-%02d-%02d', $y, $mo, $d );
	}

	/** A Y-m-d moved by whole years (Feb 29 -> Feb 28). */
	public static function shift_year( string $ymd, int $years ): string {
		$y = (int) substr( $ymd, 0, 4 ) + $years;
		$m = (int) substr( $ymd, 5, 2 );
		$d = min( (int) substr( $ymd, 8, 2 ), (int) gmdate( 't', gmmktime( 0, 0, 0, $m, 1, $y ) ) );
		return sprintf( '%04d-%02d-%02d', $y, $m, $d );
	}

	/** The last day of a Y-m-d's month. */
	public static function month_end( string $ymd ): string {
		return gmdate( 'Y-m-t', strtotime( substr( $ymd, 0, 7 ) . '-01 00:00:00 UTC' ) );
	}

	public static function month_name( string $ymd ): string {
		return gmdate( 'F Y', strtotime( substr( $ymd, 0, 7 ) . '-01 00:00:00 UTC' ) );
	}

	/**
	 * The one period a text (lower case) names: array( from, to, label ), null for none, false when it says anything about
	 * time that read() did not understand, names a time still to come, or names more than one period.
	 *
	 * @return array|null|false
	 */
	public static function period_in( string $m ) {
		$r = self::read( $m );
		if ( $r['unclear'] || $r['loose'] || $r['ahead'] || count( $r['periods'] ) > 1 ) {
			return false;
		}
		return $r['periods'] ? array_slice( $r['periods'][0], 0, 3 ) : null;
	}

	/**
	 * Every period a text (lower case) names, each array( from, to, label ), in the order named: "march vs april" two,
	 * "from march to may" one, "since june" one that runs to today; more than two months (or years) one that covers them
	 * all, because the figures of it are given by month (by year). One that has not started is left out. A text with a
	 * word about time that was not understood names none: figures for the wrong days are worse than no figures.
	 */
	public static function named( string $m ): array {
		$r = self::read( $m );
		if ( $r['unclear'] ) {
			return array();
		}
		$out = $r['periods'];
		if ( count( $out ) > 2 ) {
			$kinds = array_unique( array_column( $out, 3 ) );
			if ( 1 !== count( $kinds ) || ! in_array( $kinds[0], array( 'month', 'year' ), true ) ) {
				return array();
			}
			$all = array( min( array_column( $out, 0 ) ), max( array_column( $out, 1 ) ), '' );
			$out = array( array( $all[0], $all[1], self::label( $all, true ) ) );
		}
		return array_map( function ( $p ) { return array_slice( $p, 0, 3 ); }, $out );
	}

	/** Does the text say anything about time (a period, one still to come, or something not understood)? */
	public static function says_when( string $m ): bool {
		$r = self::read( $m );
		return $r['unclear'] || $r['ahead'] || $r['periods'];
	}

	/** Does it say something about time that was not understood? Then no figure may be given as the answer to it. */
	public static function unclear( string $m ): bool {
		return self::read( $m )['unclear'];
	}

	/** The text without the words of the periods it names. What was not understood stays in it. */
	public static function without( string $m ): string {
		return self::read( $m )['rest'];
	}

	/* ─────────────────────────── the reader ─────────────────────────── */

	/** The words that join two times: "march and april", "may vs june", "better in may than in april". */
	const TIE = '/^\s*(?:,|and|or|&|to|-|through|thru|until|till|vs\.?|versus|than|against|(?:as )?compared? (?:to|with)|, ?(?:and|or))\s+(?:(?:in|on|the|for|during)\s+)*$/';

	/** "the difference between may and june" is two times, not the days between them. */
	const DIFFERENCE = '/\b(?:differ\w*|gap|chang\w*|compar\w*|split|growth) (?:in [\p{L} ]+ )?between (?:the )?$/u';

	/** @var array the last text read, and what was read in it */
	private static $last = array( '', array() );

	/**
	 * Everything a text says about time:
	 *   periods  what it names, in order: array( from, to, label, kind ), none of them later than today
	 *   unclear  it says something about time that has no one reading here: a week or another part of a month, a season, a
	 *            weekday, "ago", an open beginning ("before june"), a date that two countries read differently, a number
	 *            beside a month that is no day of it
	 *   loose    the same for the words that say something else as often ("since", "after", "late"), when none of them
	 *            belongs to a period that was read
	 *   ahead    it names a time still to come
	 *   rest     the text without the words of the periods
	 *
	 * A date written in figures is read the way the business writes its own (Business Profile, Locale: "05/06/2026" is
	 * 5 June or 6 May); where that says neither, only a date with one possible reading is read. A month or a day without a
	 * year is the latest one; beside one that says its year it takes that year; and where those two could both be meant,
	 * the text is unclear. "last june" said in June is last year's, said later in the year it is unclear.
	 */
	public static function read( string $text ): array {
		$key = $text . "\n" . self::today() . "\n" . self::day_order() . self::week_start();
		if ( $key !== self::$last[0] ) {
			self::$last = array( $key, self::read_now( $text ) );
		}
		return self::$last[1];
	}

	/** What the business's short date writes first: 'n' the month, 'j' the day, '' neither (the year, or not known). */
	private static function day_order(): string {
		$o = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::date_order() : 'n';
		return in_array( $o, array( 'n', 'j' ), true ) ? $o : '';
	}

	/** The text as the reader takes it: one kind of dash and quote, spaces single, "to now" as "to today", the verb "may" out of the way. */
	private static function prepared( string $m ): string {
		$m = function_exists( 'mb_strtolower' ) ? mb_strtolower( $m ) : strtolower( $m );
		$m = strtr( $m, array( "\u{2019}" => "'", "\u{2018}" => "'", '`' => "'", "\u{2013}" => ' - ', "\u{2014}" => ' , ', "\u{00A0}" => ' ', '~' => ' ', "\x02" => ' ', "\x03" => ' ' ) );
		$m = (string) preg_replace( array( '/[?!;]+/', '/["()\[\]*]+|(?<!\d):|:(?!\d)/' ), array( ' | ', ' ' ), $m );
		$mon = implode( '|', array_keys( self::MONTHS ) );
		$m = (string) preg_replace( array(
			'/\b(year|month|quarter|week)[ -]to[ -]date\b/',
			'/\b(?:up )?(?:to|until|till|thru|through) (?:right )?(?:now|date|(?:the )?present)\b/',
			'/(\b(?:still \p{L}+|as (?:of|at))) (?:today|now)\b/u',   // a state, not a day
			'/\b(?:the )?(?:month|year) of (?=(?:' . $mon . '|20\d\d)\b)/',
			'/\b(this|last) (week|month|quarter|year) (and|or|&|vs\.?|versus) (last|this)\b(?! (?:' . $mon . '|\p{L}*(?:day|week|month|quarter|year)s?)\b)/u',   // "this month and last"
			// a hyphen between two dates of one kind is "to"; the ones inside a date stay
			'/\b(' . $mon . ')-(?=(?:' . $mon . ')\b)/',
			'/\b(20\d\d)-(?=20\d\d\b)|\b(q[1-4])-(?=q[1-4]\b)|\b(\d{1,2}\/\d{1,2}(?:\/\d{2,4})?)-(?=\d{1,2}\/\d{1,2}\b)/',
			'/\s+/u',
		), array( '$1todate', 'to today', '$1', '', '$1 $2 $3 $4 $2', '$1 - ', '$1$2$3 - ', ' ' ), $m );
		$m = strtr( $m, array( 'yeartodate' => 'ytd', 'monthtodate' => 'mtd', 'quartertodate' => 'qtd', 'weektodate' => 'wtd' ) );
		// "may" is the month or the verb by its neighbours; between two words that settle neither it is not understood
		$m = (string) preg_replace_callback( '/(\b[\p{L}\p{N}\']+ )?\bmay\b(?= ([\p{L}\p{N}\']+)|)/u', function ( $x ) {
			$before = trim( $x[1] ?? '' );
			$after  = $x[2] ?? '';
			$noun   = preg_match( "/^(?:'s|\\d+\\w*|sales|revenue|turnover|figures?|numbers|results|totals?|invoices|estimates|quotes|jobs|orders|leads|income|and|or|vs|versus|to|than|compared?|was|were|is|had|has|did|does|look(?:s|ed)?|went|so|by|per|last|this|onwards?|until|till|through|thru|since|before|after|but|with|from|at|for|in|on|of|if|when|then|because|while)$/", $after );
			if ( preg_match( '/^(?:\d+\w*|in|during|of|for|since|until|till|from|before|after|last|next|past|early|late|mid|vs|versus|than|through|throughout|did|was|were|is|does)$/', $before ) ) {
				return $x[0];
			}
			if ( preg_match( '/^(?:i|we|you|they|he|she|who|there)$/', $before ) && ! $noun
				|| preg_match( '/^(?:i|we|you|they|he|she|it|be|not|have|also|still|even|need|want|get|see|ask|know|go|come|take|pay|sell|buy|add|use|send|call|help|cause|make|give|well)$/', $after ) ) {
				return substr( $x[0], 0, -3 ) . 'm~y';
			}
			return $noun || '' === $after || preg_match( '/^(?:about|and|or|to|by|our|my|your|the|total|gross|net|average|best|worst|every|each|all|between|sold|billed)$/', $before ) ? $x[0] : substr( $x[0], 0, -3 ) . 'm~q';
		}, $m );
		return ' ' . trim( $m ) . ' ';
	}

	/** Every time the text names, by its words: see the parts of the pattern. Each { at, end, kind, ... } before its year is settled. */
	private static function atoms( string $m ): array {
		$names = implode( '|', array_diff( array_keys( self::MONTHS ), array( 'mar' ) ) ) . '|(?<!del )mar';
		$mon   = function ( string $g ) use ( $names ) { return '(?<' . $g . '>' . $names . ')(?![\w~])\.?'; };
		$yr    = "20\\d\\d(?![\\d\\/]|-\\d|,\\d{3})|'\\d\\d(?!\\d)|this year|last year";
		$ys    = function ( string $g ) use ( $yr ) { return '(?:,? (?:(?:of|in) )?(?<' . $g . '>' . $yr . '))'; };
		$th    = '(?:st|nd|rd|th)';
		$to    = '(?:-|to|through|thru|until|till|and|&)';
		$no    = '(?![\d:\/\w]|,\d{3}|\.\d| ?(?:x|%|am|pm)\b| x \d)';   // a size, a sum, a clock: not a day
		$words = implode( '|', array_keys( self::NUMBER_WORDS ) );
		$ord   = array( 'first' => 1, '1st' => 1, 'second' => 2, '2nd' => 2, 'third' => 3, '3rd' => 3, 'fourth' => 4, '4th' => 4 );
		$rx    = '/(?<![\w\/.$€£¥#~]|\w-|\d,)(?:'
			// 2026-06-05 · 05/06/2026 · 06/2026 · 2026-06 · 5/6
			. '(?<iy>20\d\d)(?<is>[-\/.])(?<im>\d{1,2})\k<is>(?<id>\d{1,2})(?!\d)'
			. '|(?<na>\d{1,2})(?<ns>[-\/.])(?<nb>\d{1,2})\k<ns>(?<ny>20\d\d|\d\d)(?!\d)'
			. '|(?<xm>\d{1,2})[-\/.](?<xy>20\d\d)(?!\d)|(?<zy>20\d\d)[-\/](?<zm>\d{1,2})(?![\d\/]|-\w)'
			. '|(?<pa>\d{1,2})\/(?<pb>\d{1,2})(?![\d\/])'
			// june 1 to 7 · 1-7 june · 5th of june 2026 · june 5, 2026
			. '|' . $mon( 'fm' ) . ' (?:the )?(?<fa>\d{1,2})' . $th . '? ?(?<fj>' . $to . ') ?(?:the )?(?<fb>\d{1,2})' . $th . '?' . $no . '(?! (?:of )?(?:' . $names . ')\b)' . $ys( 'fy' ) . '?'
			. '|(?<ga>\d{1,2})' . $th . '? ?(?<gj>' . $to . ') ?(?:the )?(?<gb>\d{1,2})' . $th . '? (?:of )?' . $mon( 'gm' ) . $ys( 'gy' ) . '?'
			. '|(?<hd>\d{1,2})(?<ho>' . $th . ')?\.?(?: (?:day )?(?:of )?|-)' . $mon( 'hm' ) . '(?:' . $ys( 'hy' ) . '|-(?<hz>20\d\d|\d\d)(?!\d))?'
			. '|' . $mon( 'km' ) . ' (?:the )?(?<kd>\d{1,2})(?<ko>' . $th . ')?' . $no . $ys( 'ky' ) . '?'
			// 2025 june · last june · june 2025
			. '|(?<ly>20\d\d|this year|last year)(?:\'s)?,? (?:in )?' . $mon( 'lm' ) . '(?! (?:the )?(?:\d|\'\d|this year|last year))'
			. '|(?:(?<ql>this past|this|last|next|previous|past|coming) )?' . $mon( 'qm' ) . '(?:' . $ys( 'qy' ) . '|-(?<qz>20\d\d))?'
			// the first half of 2025 · 2025 q3 · the last quarter
			. '|(?<sy>20\d\d|this year|last year)(?:\'s)?[ -](?<sp>h[12]|q[1-4]|(?:first|second|third|fourth|1st|2nd|3rd|4th) (?:quarter|half))'
			. '|(?<rp>h[12]|q[1-4]|(?:first|second|third|fourth|1st|2nd|3rd|4th) (?:quarter|half)|(?:last|final) (?:quarter|half)(?= of (?:the year|20\d\d|this year|last year)))(?: ?[,\/-]? ?(?:of |in )?(?:the )?(?<ry>' . $yr . '|year))?'
			. '|(?<tq>(?:this|current|last|previous|prior) quarter|qtd)'
			// the last 30 days · this week · last month · today · 2025
			. '|(?:last|past|previous|prior|trailing|rolling) (?<vn>\d{1,3}|' . $words . ') (?<vu>day|week|month|year)s?|(?:last|past) (?<vf>fortnight)'
			. '|(?<w>(?:this |the )?past (?:week|month|year)|(?:this|current|last|previous|prior) (?:week|month|year)|ytd|mtd|wtd|today|yesterday)'
			. '|(?:(?:calendar )?year )?(?<yy>20\d\d)(?![\d\/]|-\d|-[a-z]|,\d{3}|\.\d)'
			. ')(?:\'s)?(?![\w~])/u';
		if ( ! preg_match_all( $rx, $m, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
			return array();
		}
		$cy   = (int) substr( self::today(), 0, 4 );
		$cm   = (int) substr( self::today(), 5, 2 );
		$year = function ( ?string $s ) use ( $cy ): int {
			$s = (string) $s;
			return '' === $s ? 0 : ( 'last year' === $s ? $cy - 1 : ( 'this year' === $s || 'year' === $s ? $cy : ( strlen( $s ) < 4 ? 2000 + (int) trim( $s, "'" ) : (int) $s ) ) );
		};
		$out  = array();
		$ways = array();   // the orders the dates in figures were read in
		foreach ( $hits as $h ) {
			$g    = array_map( function ( $x ) { return is_array( $x ) ? (string) $x[0] : ''; }, $h );
			$at   = (int) $h[0][1];
			$pre  = (string) substr( $m, 0, $at );
			$post = (string) substr( $m, $at + strlen( $g[0] ) );
			$a    = array( 'at' => $at, 'end' => $at + strlen( $g[0] ), 'kind' => 'day', 'y' => 0, 'mo' => 0, 'd' => 0, 'bad' => false, 'ahead' => false );
			// jobs, invoices …: "june 12 invoices" may be twelve of them
			$many = preg_match( '/^ (?:jobs|invoices|estimates|quotes|customers|clients|orders|leads|payments|people|pieces|units|items)\b/', $post ) && ! preg_match( '/\b(?:on|since|from|to|until|till|through|between|after|dated|of|and|-) (?:the )?$/', $pre );
			if ( '' !== $g['iy'] ) {
				$a = array_merge( $a, array( 'y' => (int) $g['iy'], 'mo' => (int) $g['im'], 'd' => (int) $g['id'] ) );
			} elseif ( '' !== $g['na'] || '' !== $g['pa'] ) {
				$x = (int) ( '' !== $g['na'] ? $g['na'] : $g['pa'] );
				$z = (int) ( '' !== $g['na'] ? $g['nb'] : $g['pb'] );
				if ( '' !== $g['pa'] ) {
					if ( max( $x, $z ) > 31 || min( $x, $z ) > 12 || preg_match( '/\d $/', $pre ) || preg_match( '/^ ?(?:-?inch|in\b(?! (?:' . $names . '|20\d\d)\b)|\'\'|ths?\b|mm\b|cm\b|of\b|full\b|cups?\b|oz\b|lbs?\b)/', $post ) ) {
						continue; // a fraction
					}
					$a['bad'] = ! preg_match( '/\b(?:on|since|from|to|until|till|through|thru|between|and|after|dated|vs\.?|versus) (?:the )?$|- $/', $pre ) && ! preg_match( '/^ (?:-|to|through|thru|until|till) \d/', $post );
				}
				$own      = '.' === $g['ns'] && 'n' === self::day_order() ? '' : self::day_order();   // "05.06.2026" is no month-first way to write a date
				$o        = $x === $z || $x > 12 ? 'j' : ( $z > 12 ? 'n' : $own );   // one reading only, else the business's own
				$short    = 2 === strlen( $g['ny'] );
				if ( $x !== $z ) {
					$ways[ $o ] = true;
				}
				$a['bad'] = $a['bad'] || '' === $o || ( $short && '' === self::day_order() );
				$a        = array_merge( $a, array( 'y' => $short ? 2000 + (int) $g['ny'] : (int) $g['ny'], 'mo' => 'j' === $o ? $z : $x, 'd' => 'j' === $o ? $x : $z ) );
			} elseif ( '' !== $g['xm'] || '' !== $g['zy'] ) {
				$a = array_merge( $a, array( 'kind' => 'month', 'y' => (int) ( $g['xy'] . $g['zy'] ), 'mo' => (int) ( $g['xm'] . $g['zm'] ) ) );
				if ( '' !== $g['zy'] && (int) $g['zm'] === ( $a['y'] + 1 ) % 100 ) {
					$a['bad'] = true;   // "2011-12": two years, or a December
				}
			} elseif ( '' !== $g['fm'] || '' !== $g['gm'] ) {
				$a        = array_merge( $a, array( 'kind' => 'days', 'y' => $year( $g['fy'] . $g['gy'] ), 'mo' => self::MONTHS[ $g['fm'] . $g['gm'] ], 'd' => (int) ( $g['fa'] . $g['ga'] ), 'd2' => (int) ( $g['fb'] . $g['gb'] ) ) );
				$a['bad'] = in_array( $g['fj'] . $g['gj'], array( 'and', '&' ), true ) && ! preg_match( '/\bbetween (?:the )?$/', $pre );   // two days, not the days between
			} elseif ( '' !== $g['hm'] ) {
				$a = array_merge( $a, array( 'y' => $year( $g['hy'] . $g['hz'] ), 'mo' => self::MONTHS[ $g['hm'] ], 'd' => (int) $g['hd'] ) );
				if ( preg_match( '/\b(?:top|best|biggest|largest) $/', $pre ) ) {
					$a = array_merge( $a, array( 'kind' => 'month', 'd' => 0, 'at' => (int) $h['hm'][1] ) );   // "our top 5 june customers"
				} elseif ( preg_match( '/\b(?:first|last|next|only|all|another|other|over|under|x) $/', $pre ) || ( $many && '' === $g['ho'] . $g['hy'] . $g['hz'] ) ) {
					$a['bad'] = true;
				}
			} elseif ( '' !== $g['km'] ) {
				$a        = array_merge( $a, array( 'y' => $year( $g['ky'] ), 'mo' => self::MONTHS[ $g['km'] ], 'd' => (int) $g['kd'] ) );
				$a['bad'] = '' === $g['ko'] . $g['ky'] && ( $many || preg_match( '/\bin $/', $pre ) );   // "in june 5 of them"
			} elseif ( '' !== $g['lm'] || '' !== $g['qm'] ) {
				$a = array_merge( $a, array( 'kind' => 'month', 'y' => $year( $g['ly'] . $g['qy'] . $g['qz'] ), 'mo' => self::MONTHS[ $g['lm'] . $g['qm'] ] ) );
				if ( '' !== $g['ql'] && ! $a['y'] ) {
					$now = $a['mo'] === $cm;
					if ( in_array( $g['ql'], array( 'next', 'coming' ), true ) ) {
						$a['ahead'] = true;
					} elseif ( 'this' === $g['ql'] ) {
						$a['y'] = $cy;
					} else {
						$a['y']   = $a['mo'] < $cm ? $cy : $cy - 1;
						$a['bad'] = 'this past' === $g['ql'] ? $now : $a['mo'] < $cm;   // "last march" said in june: this year's, or the one before?
					}
				}
			} elseif ( '' !== $g['sp'] || '' !== $g['rp'] ) {
				$w  = $g['sp'] . $g['rp'];
				$n  = preg_match( '/^[hq]([1-4])$/', $w, $x ) ? (int) $x[1] : ( $ord[ (string) strtok( $w, ' ' ) ] ?? 0 );
				$hf = 'h' === $w[0] || preg_match( '/half$/', $w );
				$n  = $n ? $n : ( $hf ? 2 : 4 );   // the last one of its year
				$a  = array_merge( $a, array( 'kind' => $hf ? 'half' : 'quarter', 'y' => $year( $g['sy'] . $g['ry'] ), 'mo' => $hf ? 6 * $n - 5 : 3 * $n - 2 ) );
				$a['bad'] = $n > ( $hf ? 2 : 4 ) || preg_match( '/^ of\b/', $post );   // "the first half of the month"
				if ( $hf && ! $a['y'] ) {
					$a['y']   = $cy;
					$a['own'] = true;   // no year was said
				}
			} elseif ( '' !== $g['tq'] ) {
				$q = (int) ceil( $cm / 3 ) - ( preg_match( '/^(?:last|previous|prior)/', $g['tq'] ) ? 1 : 0 );
				$a = array_merge( $a, array( 'kind' => 'quarter', 'y' => $q ? $cy : $cy - 1, 'mo' => 3 * ( $q ? $q : 4 ) - 2, 'rel' => true ) );
			} elseif ( '' !== $g['yy'] ) {
				$a        = array_merge( $a, array( 'kind' => 'year', 'y' => (int) $g['yy'] ) );
				$a['bad'] = 1 === preg_match( '/\b(?:invoice|estimate|quote|order|job|number|no\.?) $/', $pre );   // a document's number
			} else {
				$a = array_merge( $a, self::relative( $g, $pre ) );
			}
			if ( 'day' === $a['kind'] && preg_match( '/\b((?:mon|tues|wednes|thurs|fri|satur|sun)day),? (?:the )?$/', $pre, $x, PREG_OFFSET_CAPTURE ) ) {
				$a['wd'] = $x[1][0];   // "friday 5 june": part of the date, and it has to be right
				$a['at'] = (int) $x[1][1];
			}
			$out[] = $a;
		}
		if ( count( $ways ) > 1 ) {
			$out[0]['bad'] = true;   // "from 25/05/2026 to 05/06/2026" beside a month-first format: one text is written one way
		}
		return $out;
	}

	/** "the last 30 days", "this week", "last month", "today": the part of an atom that needs only the clock. */
	private static function relative( array $g, string $pre ): array {
		$today = self::today();
		$cy    = (int) substr( $today, 0, 4 );
		$fixed = function ( $from, $to, $label ) { return array( 'kind' => 'span', 'fixed' => array( $from, $to, $label ) ); };
		if ( '' !== $g['vf'] ) {
			return $fixed( self::day( -13 ), $today, 'the last 14 days' );
		}
		if ( '' !== $g['vn'] ) {
			$n    = is_numeric( $g['vn'] ) ? (int) $g['vn'] : self::NUMBER_WORDS[ $g['vn'] ];
			$days = 'day' === $g['vu'] ? $n : ( 'week' === $g['vu'] ? 7 * $n : 0 );
			return array( 'bad' => $n < 1 ) + $fixed( $days ? self::day( 1 - $days ) : self::back( $today, max( 1, 'month' === $g['vu'] ? $n : 12 * $n ) ), $today, 'the last ' . $n . ' ' . $g['vu'] . ( 1 === $n ? '' : 's' ) );
		}
		$w    = (string) preg_replace( array( '/^current/', '/^(?:previous|prior)/' ), array( 'this', 'last' ), $g['w'] );
		$last = array( 'bad' => 1 === preg_match( '/\b(?:in|over|within|during|for|across) the $/', $pre ) );   // "in the last month": the 30 days to today, or the calendar month?
		if ( preg_match( '/past (week|month|year)$/', $w, $r ) ) {
			return $fixed( 'week' === $r[1] ? self::day( -6 ) : self::back( $today, 'month' === $r[1] ? 1 : 12 ), $today, 'the past ' . $r[1] );
		}
		switch ( $w ) {
			case 'today':
				return $fixed( $today, $today, 'today' );
			case 'yesterday':
				return $fixed( self::day( -1 ), self::day( -1 ), 'yesterday' );
			case 'this week':
			case 'wtd':
				return $fixed( ...self::week( $today ) );
			case 'last week':
				return $last + $fixed( ...self::week( self::day( -7 ) ) );
			case 'this month':
			case 'mtd':
				return array( 'kind' => 'month', 'y' => $cy, 'mo' => (int) substr( $today, 5, 2 ), 'rel' => true );
			case 'last month':
				$f = self::shift_months( substr( $today, 0, 8 ) . '01', -1 );
				return $last + array( 'kind' => 'month', 'y' => (int) substr( $f, 0, 4 ), 'mo' => (int) substr( $f, 5, 2 ), 'rel' => true );
			case 'last year':
				return $last + array( 'kind' => 'year', 'y' => $cy - 1, 'rel' => true );
		}
		return array( 'kind' => 'year', 'y' => $cy, 'rel' => true );
	}

	/** An atom in a year, whole, past today or not: array( from, to, label ), or null for a day that is not in the calendar. */
	private static function placed( array $a, int $y ): ?array {
		if ( isset( $a['fixed'] ) ) {
			return $a['fixed'];
		}
		if ( 'year' === $a['kind'] ) {
			return array( $y . '-01-01', $y . '-12-31', (string) $y );
		}
		if ( $a['mo'] < 1 || $a['mo'] > 12 ) {
			return null;
		}
		$first = sprintf( '%04d-%02d-01', $y, $a['mo'] );
		switch ( $a['kind'] ) {
			case 'month':
				return array( $first, self::month_end( $first ), self::month_name( $first ) );
			case 'quarter':
				return array( $first, self::month_end( self::shift_months( $first, 2 ) ), 'Q' . (int) ceil( $a['mo'] / 3 ) . ' ' . $y );
			case 'half':
				return array( $first, self::month_end( self::shift_months( $first, 5 ) ), 'the ' . ( 1 === $a['mo'] ? 'first' : 'second' ) . ' half of ' . $y );
		}
		$b = $a['d2'] ?? $a['d'];
		if ( $b < $a['d'] || ! checkdate( $a['mo'], $a['d'], $y ) || ! checkdate( $a['mo'], $b, $y ) ) {
			return null;
		}
		$from = sprintf( '%04d-%02d-%02d', $y, $a['mo'], $a['d'] );
		return $a['d'] === $b ? array( $from, $from, self::day_name( $from ) ) : array( $from, sprintf( '%04d-%02d-%02d', $y, $a['mo'], $b ), '' );
	}

	/** The latest year in which an atom that says none has begun. */
	private static function latest( array $a ): int {
		$cy = (int) substr( self::today(), 0, 4 );
		for ( $y = $cy; $y > $cy - 9; $y-- ) {
			$p = self::placed( $a, $y );
			if ( $p && $p[0] <= self::today() ) {
				return $y;
			}
		}
		return $cy;
	}

	/** The year each atom that says none belongs to. False when there are two ways to read it. */
	private static function years( array &$at, array $gap, array $joined ): bool {
		$n    = count( $at );
		$key  = function ( array $a ) { return 100 * $a['mo'] + $a['d']; };
		$bare = function ( array $a ) { return ! $a['y'] && ! isset( $a['fixed'] ) && ! $a['ahead']; };
		$is_y = function ( array $a ) { return 'year' === $a['kind']; };
		if ( 2 === $n && $is_y( $at[0] ) !== $is_y( $at[1] ) && ( $bare( $at[0] ) || $bare( $at[1] ) )
			&& ! preg_match( '/\b(?:and|or|vs|versus|to|than|compar\w*|against|with|through|until|since|before|after|except|excluding|without|not|but|minus|plus)\b|[|&-]/', $gap[1] ) ) {
			$k             = $is_y( $at[0] ) ? 1 : 0;
			$at[ $k ]['y'] = $at[ 1 - $k ]['y'];   // "how were june sales in 2025"
			$at[ 1 - $k ]['kind'] = 'said';
			return true;
		}
		$years = count( array_filter( $at, $is_y ) );
		if ( $years && array_filter( $at, $bare ) ) {
			return false;   // "june vs 2025": this june, or 2025's?
		}
		for ( $i = 1; $years && $i < $n; $i++ ) {
			if ( $is_y( $at[ $i ] ) && empty( $at[ $i ]['rel'] ) && ! $is_y( $at[ $i - 1 ] ) && ! isset( $at[ $i - 1 ]['fixed'] ) && preg_match( '/^\s*(?:,|and|or|&|vs\.?|versus|than|against|to|-|compared? (?:to|with)) $/', $gap[ $i ] ) ) {
				return false;   // "june 2025 vs 2026"
			}
		}
		for ( $i = $n - 2; $i >= 0; $i-- ) {
			$b = $at[ $i + 1 ];
			if ( ! $bare( $at[ $i ] ) || ! $b['y'] || ! $b['mo'] ) {
				continue;
			}
			$flowed = $b['y'] - ( $key( $at[ $i ] ) > $key( $b ) ? 1 : 0 );
			if ( $key( $at[ $i ] ) === $key( $b ) ) {
				if ( self::latest( $at[ $i ] ) === $b['y'] && preg_match( self::TIE, $gap[ $i + 1 ] ) ) {
					return false;   // "june vs june 2026"
				}
			} elseif ( $joined[ $i + 1 ] || preg_match( self::TIE, $gap[ $i + 1 ] ) ) {
				$at[ $i ]['y'] = $flowed;                       // "march and april 2024"
			} elseif ( self::latest( $at[ $i ] ) !== $flowed ) {
				return false;
			}
		}
		for ( $i = 0; $i < $n; $i++ ) {
			if ( ! $bare( $at[ $i ] ) ) {
				continue;
			}
			$at[ $i ]['y'] = self::latest( $at[ $i ] );
			$a             = $i ? $at[ $i - 1 ] : null;
			if ( null === $a || isset( $a['fixed'] ) || ! $a['mo'] ) {
				continue;
			}
			if ( $joined[ $i ] ) {
				$at[ $i ]['y'] = $a['y'] + ( $key( $at[ $i ] ) < $key( $a ) ? 1 : 0 );   // the first one after the range begins
				$p = self::placed( $at[ $i ], $at[ $i ]['y'] );
				if ( empty( $a['said'] ) && $p && $p[0] > self::today() && ( $at[ $i ]['mo'] !== $a['mo'] || substr( self::today(), 0, 7 ) !== substr( $p[0], 0, 7 ) ) ) {
					return false;   // "march to october" said in june: this year's so far, or last year's?
				}
				continue;
			}
			if ( ! empty( $a['said'] ) && empty( $a['rel'] ) ) {
				if ( $a['y'] !== $at[ $i ]['y'] ) {
					return false;   // "march 2024 and april"
				}
				continue;
			}
			$apart = 12 * ( $at[ $i ]['y'] - $a['y'] ) + $at[ $i ]['mo'] - $a['mo'];
			if ( $at[ $i ]['y'] < $a['y'] && $apart < ( 'quarter' === $a['kind'] ? -3 : -1 ) ) {
				return false;   // "june and july" said in june: two summers, or one?
			}
		}
		return true;
	}

	private static function read_now( string $text ): array {
		$m      = self::prepared( $text );
		$today  = self::today();
		$at     = self::atoms( $m );
		$n      = count( $at );
		$bad    = '' === trim( $m ) && '' !== trim( $text );   // a text that is not UTF-8 says nothing that can be trusted
		$gap    = array();
		$joined = array_fill( 0, $n + 1, false );
		$touch  = array();   // two times with nothing between them
		$cut    = array();   // the words that were understood beside a period: [ at, end ]
		foreach ( $at as $i => $a ) {
			$gap[ $i ]        = (string) substr( $m, $i ? $at[ $i - 1 ]['end'] : 0, $a['at'] - ( $i ? $at[ $i - 1 ]['end'] : 0 ) );
			$at[ $i ]['said'] = ( $a['y'] > 0 && empty( $a['own'] ) ) || isset( $a['fixed'] );
			$bad              = $bad || $a['bad'];
		}
		for ( $i = 1; $i < $n; $i++ ) {
			$before = (string) substr( $m, 0, $at[ $i - 1 ]['at'] );
			if ( preg_match( '/^ (?:up )?(?:to|through|thru|until|till|-) (?:the |on |in )?$/', $gap[ $i ] ) ) {
				$joined[ $i ] = ! ( preg_match( '/^ to /', $gap[ $i ] ) && preg_match( '/\bcompar\w*\b[^|]*$/', $before ) && ! preg_match( '/\bfrom (?:the )?$/', $before ) );   // "compare may to june"
			} elseif ( preg_match( '/^ (?:and|&) (?:the )?$/', $gap[ $i ] ) && preg_match( '/\bbetween (?:the )?$/', $before ) && ! preg_match( self::DIFFERENCE, $before ) ) {
				$joined[ $i ] = true;
			} elseif ( ' ' === $gap[ $i ] || preg_match( '/^,? (?:of|in|during|on|from) (?:the )?$/', $gap[ $i ] ) ) {
				$touch[] = $i;
			}
			$bad = $bad || ( $joined[ $i ] && $joined[ $i - 1 ] );
		}
		$bad = $bad || ( $n && ! self::years( $at, $gap, $joined ) );
		foreach ( $touch as $i ) {
			$bad = $bad || ( 'said' !== $at[ $i ]['kind'] && 'said' !== $at[ $i - 1 ]['kind'] );   // "the last week in june"
		}
		$found = array();
		$ahead = false;
		for ( $i = 0; $i < $n && ! $bad; $i++ ) {
			if ( 'said' === $at[ $i ]['kind'] ) {
				continue;
			}
			$a    = $at[ $i ];
			$p    = $a['ahead'] ? array( '9999-01-01', '9999-01-31', '' ) : self::placed( $a, $a['y'] );
			$kind = $a['kind'];
			$from = (int) $a['at'];
			$last = $i;
			if ( $p && $joined[ $i + 1 ] ) {
				$b    = $at[ ++$i ];
				$last = $i;
				$q    = $b['ahead'] ? array( '9999-01-01', '9999-01-31', '' ) : self::placed( $b, $b['y'] );
				$two  = 'year' === $kind && 'year' === $b['kind'];
				if ( $two && $q[0] < $p[0] ) {
					list( $p, $q ) = array( $q, $p );
				}
				if ( isset( $b['wd'] ) && $q && gmdate( 'l', strtotime( $q[0] . ' 12:00:00 UTC' ) ) !== ucfirst( $b['wd'] ) ) {
					$q = null;
				}
				$p    = $q && $p[0] <= $q[1] && $p[0] <= $q[0] ? array( $p[0], $q[1], $two ? $p[2] . '–' . $q[2] : '' ) : null;
				$kind = $two ? 'years' : 'range';
				$cut[] = array( $a['end'], $b['at'] );
			}
			$pre  = (string) substr( $m, 0, $from );
			$post = (string) substr( $m, $at[ $last ]['end'], ( $last + 1 < $n ? $at[ $last + 1 ]['at'] : strlen( $m ) ) - $at[ $last ]['end'] );
			$rel  = preg_match( '/\b((?:on or|shortly|right|soon|just|long) (?:after|before)|since|after|before|until|till|by|prior to|up to|through|thru|to|from|between|as of|as at|(?:since|from|on|by|until|till|before|after|to) about|around|approx\.?|circa|approximately|roughly|(?:older|newer|later|earlier) than|each|every|starting|beginning|ending|except|excluding|counting|without|not|(?:any|every)thing but|besides|apart from|other than) (?:(?:the|in|on|at|for|with|from) )*$/', $pre, $r, PREG_OFFSET_CAPTURE ) ? $r[1][0] : '';
			$rel  = 'on or after' === $rel ? 'since' : $rel;
			$on   = preg_match( '/^,? (?:and |or )?(onwards?|forward|on(?= *(?:$|[|,.]))|later|after|before|earlier|since)\b/', $post, $w ) ? $w[0] : '';
			if ( '' !== $on && ! preg_match( '/^,? (?:and |or )?(?:onwards?|forward|on)$/', $on ) ) {
				$bad = $bad || 1 === preg_match( '/\b(?:and|or) /', $on );   // "june or later"
				$on  = '';
			}
			if ( '' !== $on ) {
				$cut[] = array( $at[ $last ]['end'], $at[ $last ]['end'] + strlen( $on ) );
				$rel   = in_array( $rel, array( '', 'from', 'since' ), true ) ? 'since' : 'before';
			} elseif ( in_array( $kind, array( 'range', 'years', 'days' ), true ) ) {
				$rel = in_array( $rel, array( 'from', 'between', 'since' ), true ) ? '' : $rel;
			} elseif ( 'between' === $rel && preg_match( self::DIFFERENCE, $pre ) ) {
				$rel = '';
			} elseif ( 'from' === $rel && ( 'day' !== $kind || isset( $a['fixed'] ) ) ) {
				$rel = '';   // "orders from may"; "from 5 june" alone is of that day, or since it
			} elseif ( 'to' === $rel && preg_match( '/\b(?:compar\w*|relative|next|close|equal|similar|versus|superior|inferior) (?:[\p{L}\p{N}\' ]+ )?to (?:the )?$/u', $pre ) ) {
				$rel = '';
			}
			if ( ! $p || ( isset( $a['wd'] ) && gmdate( 'l', strtotime( $p[0] . ' 12:00:00 UTC' ) ) !== ucfirst( $a['wd'] ) ) ) {
				$bad = true;
				break;
			}
			if ( 'since' === $rel ) {
				$p    = array( $p[0], '9999-12-31', 'since ' . ( in_array( $kind, array( 'day', 'month', 'quarter', 'half', 'year' ), true ) ? $p[2] : self::day_name( $p[0] ) ) );
				$kind = 'open';
			} elseif ( 'after' === $rel ) {
				$next = gmdate( 'Y-m-d', strtotime( $p[1] . ' 12:00:00 UTC' ) + 86400 );
				$p    = array( $next, '9999-12-31', 'since ' . ( 'year' === $kind ? substr( $next, 0, 4 ) : self::day_name( $next ) ) );
				$kind = 'open';
			} elseif ( '' !== $rel ) {
				$bad = true;   // no beginning, or not these days alone
				break;
			}
			if ( isset( $r[1][1] ) && in_array( $r[1][0], array( 'since', 'after', 'between', 'on or after' ), true ) ) {
				$cut[] = array( (int) $r[1][1], (int) $r[1][1] + strlen( $r[1][0] ) );
			}
			if ( $p[0] > $today ) {
				$ahead = true;
				continue;
			}
			$so_far = $p[1] >= $today && in_array( $kind, array( 'month', 'quarter', 'half', 'year', 'years' ), true );
			$p      = array( $p[0], min( $p[1], $today ), $p[2] . ( $so_far ? ' so far' : '' ), $kind );
			if ( '' === $p[2] ) {
				$p[2] = self::label( $p, true );
			}
			$found[ $p[0] . $p[1] ] = $p;
		}
		// what is left when the periods and the words that belong to them are taken out
		$left = $m;
		foreach ( $at as $a ) {
			$mark = in_array( $a['kind'], array( 'day', 'days', 'month' ), true ) ? "\x03" : "\x02";
			$left = substr_replace( $left, str_pad( $mark, $a['end'] - $a['at'], "\x01" ), $a['at'], $a['end'] - $a['at'] );
		}
		foreach ( $cut as $c ) {
			$left = substr_replace( $left, str_repeat( "\x01", max( 0, $c[1] - $c[0] ) ), $c[0], max( 0, $c[1] - $c[0] ) );
		}
		$left  = str_replace( "\x01", '', $left );
		$words = self::other_words( $left );
		$rest  = (string) preg_replace( '/\bm~y (?=(?:i|we)\b)/', ' ', $left );   // "may i see" is a request
		return array(
			'periods' => $bad || $words['unclear'] ? array() : array_values( $found ),
			'unclear' => $bad || $words['unclear'] || ( $words['by_year'] && array_filter( $at, function ( $a ) { return empty( $a['said'] ) && 'year' !== $a['kind']; } ) ),
			'loose'   => $words['loose'] || ( ! $n && ( $words['back'] || $words['season'] ) ),
			'ahead'   => $ahead || $words['ahead'],
			'rest'    => str_replace( array( "\x02", "\x03", 'm~y', 'm~q' ), array( ' ', ' ', 'may', 'may' ), $rest ),
		);
	}

	/**
	 * The words about time that are left beside the periods (\x03 stands for a day or a month, \x02 for any other): which of
	 * them narrow, move or question those periods. A breakdown ("by month"), a number of days that is measured ("how many
	 * days to pay") and a greeting do not.
	 */
	private static function other_words( string $m ): array {
		$any  = '[\x02\x03]';
		$unit = '(?:days?|weeks?|months?|quarters?|years?|periods?|dates?|windows?)';
		$in   = '(?:in|during|over|since|this|last|next|past|each|every|through|until|till|before|after|between|to|by|around|for|early|late|mid)';
		$time = '(?:spring|summer|autumn|fall|winter|christmas|xmas|easter|thanksgiving|black friday|cyber monday|new year(?:\'?s)?|holidays?|hanukkah|ramadan|diwali|halloween|boxing day|bank holiday|labou?r day|memorial day)';
		$by   = function ( string $u ) { return '\b(?:by|per|each|every|which|what|best|worst|busiest|slowest|strongest|weakest|biggest|top) (?:(?:single|calendar) )?' . $u . 's?\b|\b' . $u . '[ -](?:by|over|on|to)[ -]' . $u . '\b'; };
		$m    = (string) preg_replace( '/ +/', ' ', $m );
		$back = 0;
		$mine = 0;
		$m    = (string) preg_replace( '/\b(?:that|those) (?:same )?' . $unit . '\b|\ba (?:good|bad|great|poor|strong|weak|slow|quiet|busy|normal|typical|record|better|worse) ' . $unit . '\b/', ' ', $m, -1, $back );
		$m    = (string) preg_replace( '/' . $by( 'year' ) . '|\byearly\b|\bannual(?:ly)?\b|\byoy\b/', ' ', $m, -1, $mine );
		$m    = (string) preg_replace( array(
			'/' . $by( 'month' ) . '|\bmonthly\b|\bmom\b/',
			'/\bhow many days\b|\b(?:average|avg|mean|median|typical|fewest|most|number of) (?:number of )?days\b|\bdays? (?:to|it takes|it took|from invoice) (?:pay|payment|get paid|be paid|close|to pay|issue)\b|\b\d{1,3}\+? days? (?:late|overdue|past[ -]due|old|outstanding|or more)\b/',
			'/\b\d{1,3}[ -](?:day|week|month|year)s?[ -](?:warrant\w*|guarantee\w*|terms?|contracts?|old)\b/',
			'/\b(?:good (?:day|morning|afternoon|evening)|day[ -]to[ -]day|same[ -]day|24\/7|at the same time(?! ?' . $any . '))\b/',
			'/\btop \d{1,3}\b|\b\d+(?:[.,]\d+)? ?x ?\d+(?:[.,]\d+)?\b/',
		), ' ', $m );
		$soon  = 0;
		$m     = (string) preg_replace( '/ +/', ' ', $m );
		$m     = (string) preg_replace( '/\b(?:next|upcoming|coming) (?:(?:few|couple of|\d+|two|three|four|six) )?(?:' . $unit . '|seasons?|weekends?|spring|summer|autumn|fall|winter)\b|\btomorrow\b/', ' ', $m, -1, $soon );
		$week  = 'mon|tues|wednes|thurs|fri|satur|sun';
		$names = implode( '|', array_filter( array_keys( self::MONTHS ), function ( $x ) { return strlen( $x ) > 4; } ) ) . '|june|july';
		$count = '(?:' . implode( '|', array_keys( self::NUMBER_WORDS ) ) . '|first|second|third|(?:four|fif|six|seven|eigh|nin|ten|eleven|twelf|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twentie|thirtie)th)';
		$unclear = array(
			'\b(?:days?|daily|weeks?|weekly|weekends?|weekdays?|fortnight\w*|months?|quarters?|quarterly|years?|decades?|centur(?:y|ies)|seasons?|ago|lately|recent(?:ly)?|overnight|nightly|nights|midnight|midday|noon|tonight|(?:' . $week . ')days?)\b',
			'\b(?:this|last|at|every|each) (?:morning|afternoon|evening|night)s?\b|\b(?:on|last|this|since|until|by|every) (?:mon|tues?|wed|thu(?:rs?)?|fri|sat|sun)\b',
			'\b(?:last|past|next|previous|first|\d+|few|several) (?:(?:\d+|few|couple of) )?(?:hours?|hrs?|minutes?|mins?)\b|\b\d{1,2}(?::\d\d)? ?(?:am|pm|o\'clock)\b|\b\d{1,2}:\d\d\b',
			// a part of a period
			'\b(?:early|late|earlier|later|mid|middle)[ -]*(?:(?:of|in|on) )?(?:the )?' . $any . '|\b(?:beginning|start|end|close|rest|remainder|part|turn|opening|half|most) of (?:the )?' . $any . '|' . $any . ' ?-? ?(?:start|end)\b',
			'\b(?:at|by|since|until|till|from|near|towards?) (?:the )?(?:very )?(?:beginning|start|middle|end)\b|\b(?:first|second|last|other|latter) half\b|\bhalf[ -]year\w*',
			'\b' . $in . ' (?:the )?(?:(?:early|late|mid)[ -])?' . $time . '\b|\b(?:spring|summer|autumn|fall|winter) (?:of )?' . $any . '|\b(?:spring|summer|autumn|winter) (?:sales|revenue|months|figures|numbers|jobs|invoices)\b',
			'\bfiscal\b|\bfy ?\d*\b|\b(?:financial|tax|accounting|school|academic) ' . $any,
			'\bm~q\b|\b(?:since|before|until|after|from|by) (?:then|that)\b|\bever since\b|\bsince (?:i|we|you|they|he|she|it|the|our|my)\b|\bsame (?:period|time|point|stretch)\b|\b(?:this|that) time ' . $any,
			// a date that was not read
			'\b(?:' . $names . ')\b|\b\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4}\b|\b(?:on|since|from|until|before|after|to) \d{1,2}\.\d{1,2}\b|\b20\d\d[\/-]\d{1,2}\b',
			'(?:(?<![\d.,])\d{1,2}(?:st|nd|rd|th)?|\b' . $count . ') ?(?:,|and|or|&|\/)? ?(?:of )?\x03|\x03(?: ?(?:,|and|or|&|-|\/) ?| )(?:the )?(?:\d{1,2}(?:st|nd|rd|th|ish)?|' . $count . ')\b(?![%\/:.,]\d| ?%)|' . $any . ' or (?:so|thereabouts)\b',
			'\b(?:on|since|until|till|by|before|after|from|to|of) (?:the )?\d{1,2}(?:st|nd|rd|th)\b|\b(?:in|since|from|before|after|during|until|year) (?:1[89]|2[1-9])\d\d\b',
		);
		return array(
			'unclear' => 1 === preg_match( '/' . implode( '|', $unclear ) . '/', $m ),
			'season'  => 1 === preg_match( '/\b' . $time . '\b/', $m ),
			'loose'   => 1 === preg_match( '/\b(?:since|until|till|before|after|between|prior to|early|late|earlier|later|hours?|minutes?|morning|afternoon|evening|half|\d{1,2}(?:st|nd|rd|th))\b|\bnext\b(?! ?door)/', $m ),
			'ahead'   => $soon > 0,
			'by_year' => $mine > 0,
			'back'    => $back > 0,
		);
	}

	/** "June 5, 2026", or "5 June 2026" for a business that writes the day first. */
	public static function day_name( string $ymd ): string {
		return self::date( $ymd, 'F j, Y' );
	}

	/** A day in a textual format, in the order the business writes. */
	private static function date( string $ymd, string $format ): string {
		return gmdate( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( $format ) : $format, strtotime( $ymd . ' 12:00:00 UTC' ) );
	}

	/** "September 2026 (Sep 1 – Sep 30, 2026)"; with $dates_only just the dates. What is a date already is said once. */
	public static function label( array $p, bool $dates_only = false ): string {
		$b = self::date( $p[1], 'M j, Y' );
		$d = $p[0] === $p[1] ? $b : self::date( $p[0], substr( $p[0], 0, 4 ) === substr( $p[1], 0, 4 ) ? 'M j' : 'M j, Y' ) . ' – ' . $b;
		if ( $dates_only || '' === (string) $p[2] || $p[2] === $d || ( $p[0] === $p[1] && $p[2] === self::day_name( $p[0] ) ) ) {
			return $dates_only || '' === (string) $p[2] ? $d : (string) $p[2];
		}
		return $p[2] . ' (' . $d . ')';
	}

	/** "2026 so far", "September 2026", "June 5, 2026", "last 30 days (Sep 21 – Oct 20)". */
	public static function short( $p ): string {
		if ( null === $p ) {
			return 'all time';
		}
		if ( preg_match( '/^(?:20\d\d(?: so far)?|[A-Z][a-z]+ 20\d\d(?: so far)?|Q[1-4] 20\d\d(?: so far)?|today|yesterday)$/', (string) $p[2] ) ) {
			return (string) $p[2];
		}
		return (string) preg_replace( '/^the /', '', self::label( $p ) );
	}

	/** "in November 2026", "today", "on June 5, 2026", "from Jun 1 to Jun 7, 2026", "in the last 30 days (Oct 21 to Nov 19, 2026)". */
	public static function in_words( array $period ): string {
		$s = str_replace( ' – ', ' to ', self::short( $period ) );
		$s = str_replace( '–', ' to ', $s );
		if ( preg_match( '/^(?:today|yesterday|this week|last week|since )/', $s ) ) {
			return $s;
		}
		if ( $period[0] === $period[1] && $s === self::day_name( $period[0] ) ) {
			return 'on ' . $s;
		}
		if ( $period[2] === self::label( $period, true ) ) {
			return 'from ' . $s;
		}
		return preg_match( '/^(?:last \d|past |(?:first|second) half )/', $s ) ? 'in the ' . $s : 'in ' . $s;
	}

	/** A local day's edge as the UTC time the ledger stores for CRM times. */
	public static function utc_edge( string $ymd, bool $end = false ): string {
		$d = new DateTime( $ymd . ( $end ? ' 23:59:59' : ' 00:00:00' ), self::tz() );
		$d->setTimezone( new DateTimeZone( 'UTC' ) );
		return $d->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A calendar month in the site's time zone: { month, from, to, year_from, tz, from_utc, to_utc }, or { error }.
	 * '' = this month. A malformed month, a future month and one more than MAX_MONTHS_BACK back are refused.
	 */
	public static function month_window( string $month ): array {
		$tz  = self::tz();
		$utc = new DateTimeZone( 'UTC' );
		$now = ( new DateTimeImmutable( '@' . self::now() ) )->setTimezone( $tz );
		$cur = $now->format( 'Y-m' );
		if ( '' === $month ) {
			$month = $cur;
		}
		if ( ! preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/D', $month, $m ) ) {
			return array( 'error' => 'month must be YYYY-MM.' );
		}
		if ( $month > $cur ) {
			return array( 'error' => 'That month has not started yet.' );
		}
		$back = ( (int) substr( $cur, 0, 4 ) - (int) $m[1] ) * 12 + ( (int) substr( $cur, 5, 2 ) - (int) $m[2] );
		if ( $back > self::MAX_MONTHS_BACK ) {
			return array( 'error' => 'That month is too far back.' );
		}
		$start = new DateTimeImmutable( $month . '-01 00:00:00', $tz );
		$next  = $start->modify( 'first day of next month' );
		return array(
			'month'     => $month,
			'from'      => $start->format( 'Y-m-d' ),
			'to'        => $next->modify( '-1 day' )->format( 'Y-m-d' ),
			'year_from' => $start->format( 'Y' ) . '-01-01',
			'tz'        => $tz->getName(),
			'from_utc'  => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'to_utc'    => $next->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		);
	}
}
