<?php
/**
 * ZANA_Date_Window: the window of days that a question about a list names ("since the 5th", "June 5 to 12", "no older than 30
 * days", "before May"), or a plain "this cannot be read".
 *
 * ZANA_Ledger_Periods reads the periods that a figure is given for, and is asked first (ZANA_Billing_Gaps::window_from()). A
 * list may also have an open end, an age, or a day without its month, and this class reads those. A report about the wrong days
 * looks exactly like a report about the right ones, so it has three answers and no fourth: the window, "no date is named", or
 * "one is, and it cannot be read for sure" (then the caller says so and shows its usual window). It never takes the nearest
 * thing it knows.
 *
 * How: every date in the words becomes a sign («0», «1» ...) with its first and last day; then what stands around the signs is
 * read ("since «0»", "between «0» and «1»", "«0» or later"). A date counts only when the words right before and right after it
 * are ones known to stand there (BEFORE, AFTER): "around June 5", "not counting June", "spring 2026", or a typing mistake is
 * "cannot be read", and so is whatever date-like is left over elsewhere. A word belongs in BEFORE or AFTER only when it can
 * never turn a date round ("not", "except", "early").
 *
 * The business's own ways come in with the call: whether 6/5 is the 5th of June or the 6th of May, the day its week begins, its
 * towns (one may have a month in its name), and its products. Pure: words and a day in, days out.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Date_Window {

	const MONTHS = array( 'january' => 1, 'jan' => 1, 'february' => 2, 'feb' => 2, 'march' => 3, 'mar' => 3, 'april' => 4, 'apr' => 4, 'may' => 5, 'june' => 6, 'jun' => 6, 'july' => 7, 'jul' => 7,
		'august' => 8, 'aug' => 8, 'september' => 9, 'sept' => 9, 'sep' => 9, 'october' => 10, 'oct' => 10, 'november' => 11, 'nov' => 11, 'december' => 12, 'dec' => 12 );
	const NUMBERS = array( 'a' => 1, 'an' => 1, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'twelve' => 12, 'fourteen' => 14, 'fifteen' => 15, 'eighteen' => 18, 'twenty four' => 24, 'twenty' => 20, 'thirty' => 30, 'forty five' => 45, 'sixty' => 60, 'ninety' => 90 );
	const ORDINALS = array( 'first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8, 'ninth' => 9, 'tenth' => 10, 'eleventh' => 11, 'twelfth' => 12, 'thirteenth' => 13, 'fourteenth' => 14, 'fifteenth' => 15,
		'sixteenth' => 16, 'seventeenth' => 17, 'eighteenth' => 18, 'nineteenth' => 19, 'twentieth' => 20, 'twenty-first' => 21, 'twenty-second' => 22, 'twenty-third' => 23, 'twenty-fourth' => 24, 'twenty-fifth' => 25, 'twenty-sixth' => 26, 'twenty-seventh' => 27, 'twenty-eighth' => 28, 'twenty-ninth' => 29, 'thirtieth' => 30, 'thirty-first' => 31 );
	const DAYS = array( 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7 );

	/** Words for a time that name none ("half price", "same day service", "net 30 days"). */
	const NO_TIME  = '/\b(?:half\s+(?:products?|pieces?|units?|inch|dozen|price|off)|(?:products?|pieces?|units?|jobs?|feet|foot|inch(?:es)?|hours?)\s+and\s+a\s+half|\d+[\s-]*day\s+products?|net\s+\d+(?:\s+days?)?|(?:three|one|3|1)[\s-]quarters?(?:\s+inch)?|quarter[\s-](?:inch|turn)|(?:same|next)[\s-]day\s+(?:service|install\w*|repairs?|jobs?|delivery|appointments?)|late\s+(?:payers?|paying|fees?|payments?)|middle\s+(?:school|parts?|pieces?)|year[\s-]round|business\s+days?|day\s+to\s+day|for\s+(?:days|weeks|months|years|ages)|how\s+many\s+(?:days|weeks|months)(?:\s+(?:late|old|ago|overdue|has|have|did|do|does|since|it))*|(?:days|weeks|months)\s+(?:late|overdue)|(?:by|per|each|every)\s+(?:day|week|month|quarter|year)s?|since\s+(?:the\s+)?(?:customers?|clients?|they|he|she)\s+(?:\p{L}+\s+)?(?:signed|accepted|approved|said)|(?:until|till)\s+(?:i|we|you|they|it)\b|\d{1,2}(?:st|nd|rd|th)\s+(?:floor|story|storey|level|time|party|street|st|avenue|ave|crew|visit|call|quote|estimate|customer|job|set|coat|bedroom|unit|house)s?|(?:first|second|third|last|next)\s+(?:floor|story|time|estimate|quote|visit|job|customer|one|call|crew)s?)\b/u';

	/** What may stand right before a date (and its "since", "in", "between" ...), and right after it. Anything else: nobody can say what is meant. */
	const BEFORE = 'accepted approved signed sent written wrote made created dated won sold closed okayed estimate estimates quote quotes proposal proposals job jobs ones that which those these the our my all any every only just show list find me us out for and but then invoiced billed uninvoiced unbilled invoice invoices bill yet still is are was were been have has had do did does we i you they it customers customer clients report missing left open up see get got what how many much there go look check pull run give tell count total value of worth money revenue please hi hey claude ok so also now again work stuff window period time date dates range acceptances approvals acceptance approval everything anything something nothing accept approve sitting waiting product products unit units piece pieces item items installation installations install installs repair repairs delivery deliveries service services';
	/** ... and with a "since", an "in", or a "between" before the date, what may not stand before that: it says less than the date does ("not", "early in", "the week after"), or speaks of another day ("installed in May"). */
	const NOT_BEFORE = 'not never except excluding without than around about roughly nearly almost approximately early earlier late later mid middle week weeks day days month months year years quarter quarters first last second half part most rest long shortly soon outside apart besides minus other counting back meet met meeting meetings appointment appointments installed finished completed scheduled delivered ordered paid called met measured visited started ended done built due';
	const AFTER  = 'that which and but not never still without with no have has had havent hasnt hadnt were was is are arent isnt werent wasnt do does did dont didnt where who we i you they it there theres estimate estimates quote quotes proposal proposals job jobs ones accepted approved signed sent yet only please for by in from uninvoiced unbilled invoiced billed missing waiting sitting left over under above more less show list sorted sort grouped group as per each customers customer clients how what any all also our my the worth total totals value when because so if get got nothing none nobody awaiting pending needing acceptances approvals thanks thank top may might could should would or again written sold made';

	/** "up to a day" shows this many months before it. */
	const BACK = 18;

	/** @var array[] the dates found: { k, from, to, yr, in, name } */
	private $t = array();
	private $today;
	private $own;

	/** The orders the dates in figures of this text were read in: 'n' the month first, 'j' the day first. */
	private $ways = array();

	private function __construct( string $today, array $own ) {
		$this->today = $today;
		$this->own   = $own + array( 'order' => 'n', 'week' => 1, 'places' => array(), 'goods' => null );
	}

	/**
	 * @param string $text  the question, as typed
	 * @param string $today Y-m-d, the site's own day
	 * @param array  $own   the business's own ways: order ('n' = it writes the month first, 'j' = the day, '' = neither, or not
	 *                      known), week (the day its week begins: 1 = Monday ... 7 = Sunday), places (its towns, lower case),
	 *                      goods (fn( string $lower ): string, its products called "product")
	 * @return array{0:string,1:string,2:string}|false|null first day, last day, words for them; false: a date is named and cannot be
	 *         read for sure; null: none is named
	 */
	public static function read( $text, string $today, array $own = array() ) {
		$text = str_replace( array( "\u{2019}", "\u{2018}", "\u{2013}", "\u{2014}", "\u{2212}", "\u{00a0}", "\u{00ab}", "\u{00bb}", "\u{2192}" ), array( "'", "'", '-', ' - ', '-', ' ', ' ', ' ', '->' ), (string) $text ); // (« » are this reader's own signs)
		if ( strlen( $text ) > 4000 || ! preg_match( '//u', $text ) || ! preg_match( '/^\d{4}-\d\d-\d\d$/', $today ) ) {
			return null;
		}
		$w = new self( $today, $own );
		$m = $w->mark( $w->plain( self::without_names( $text ), (int) substr( $today, 0, 4 ) ) );
		return count( $w->ways ) > 1 ? false : $w->window( $m ); // ("from 25/5 to 6/5": one text is written one way)
	}

	/* ── 1: the words, without what is no date, and each date written one way ── */

	/** People and streets with the name of a month, a day, or a year in them, by their capitals: "for June Example", "March Lane", "2025 Sample Ave". */
	private static function without_names( string $t ): string {
		$mo = 'January|February|March|April|May|June|July|August|September|October|November|December';
		$st = 'St|Street|Ave|Avenue|Dr|Drive|Rd|Road|Ln|Lane|Way|Ct|Court|Pl|Place|Blvd|Cir|Circle|Ter|Terrace|Trl|Trail|Pkwy|Hwy';
		// "for June Example" is a person; "For June Never Invoiced" is a title, and in one nobody can tell a name by its capital
		$cap  = preg_match_all( '/\b\p{Lu}\p{L}{3,}/u', $t );
		$all  = preg_match_all( '/\b\p{L}{4,}/u', $t );
		$head = $all >= 5 && $cap >= 0.9 * $all;
		$word = array_flip( explode( ' ', self::BEFORE . ' ' . self::AFTER . ' to through or until since before after on at during between monday tuesday wednesday thursday friday saturday sunday ' . implode( ' ', array_keys( self::MONTHS ) ) ) );
		$t    = (string) preg_replace_callback( '/\b((?:[Ff]or|[Cc]ustomer|[Cc]lient|to|by|of)\s+)(?:Jan|April|May|June|August)\s+(\p{Lu}\p{Ll}+)/u', static function ( $r ) use ( $head, $word ) {
			return isset( $word[ strtolower( $r[2] ) ] ) ? $r[0] : $r[1] . ( $head ? self::CANNOT : '' );
		}, $t );
		$t    = (string) preg_replace( '/\b(?i:on|at|near|by)\s+(?:\d{1,5}\s+)?(?:[NSEW]\.?\s+)?(?:\p{Lu}[\p{L}\'.-]*\s+){1,3}(?:' . $st . ')\b\.?/u', ' ', $t ); // where it is, is no date: "since June 5 on Sample Drive"
		// "12 Sample St", "2025 Sample Ave"; never the day in "June 5 on Sample Drive", or the year in "in 2025 for Sample Court"
		$t    = (string) preg_replace_callback( '/(\b(?:(?i:' . implode( '|', array_keys( self::MONTHS ) ) . ')\.?,?\s+(?i:the\s+)?|(?i:in|since|from|during|of|before|after|until|through|to|and|year)\s+(?=20[0-4]\d\s)))?\b\d{1,5}\s+(?!(?i:on|at|by|for|near|in|from|to|or|and|with|not|never|until|estimates?|jobs?|quotes?|customers?|accepted|that|but)\b)(?:\p{L}[\p{L}\'.-]*\s+){1,3}(?:' . $st . ')\b\.?/u', static function ( $r ) {
			return '' !== ( $r[1] ?? '' ) ? $r[0] : ' ';
		}, $t );
		return (string) preg_replace( array(
			'/\b(Mrs?|Ms|Miss|Dr)\.?\s+(?:January|March|April|May|June|July|August)\b/u',
			"/\\b(?:Jan|April|May|June|August)\\s+\\p{Lu}\\p{Ll}+'s\\b/u",
			'/\b((?:[Ww]ritten|[Ss]old|[Mm]ade|[Dd]one|[Cc]reated|[Ee]ntered|[Dd]rawn|[Ss]ent|[Hh]andled|[Ww]on)\s+by\s+)(?:Jan|April|May|June|August)\b(?!\s+\d)/u',
			'/\b(?:' . $mo . '|(?:Mon|Fri|Sun)day|Summer|Spring|Winter)\s+(?:' . $st . ')\b\.?/u',
			'/\b(?:[Tt]he\s+)?(?:Weeks|Day|Days|Summers?|Winters?|' . $mo . ')\s+(?:family|residence|household|Construction|Builders|Homes|LLC|Inc|Properties|Inn|Hotel)\b/u',
		), array( '$1', '', '$1', ' ', ' ' ), $t );
	}

	/** What follows the number of a house ("2025 sample ave", in small letters too). */
	const STREET = "\\s+(?!(?:at|on|for|by|near|in|from|to|or|and|with|not|never|that|but|until|estimates?|jobs?|quotes?|customers?|accepted)\\b)(?:\\p{L}[\\p{L}'.-]*\\s+){1,3}(?:st|street|ave|avenue|dr|drive|rd|road|ln|lane|way|ct|court|pl|place|blvd|cir|circle|ter|terrace|trl|trail)\\b";
	/** Stands where nobody can read what was typed: left_over() finds it, and the answer says so. */
	const CANNOT = ' cannotread ';

	/** Small letters; short and mistyped forms written out; the ways to leave a side open written one way. */
	private function plain( string $t, int $this_year ): string {
		$mon = implode( '|', array_keys( self::MONTHS ) );
		$ord = implode( '|', array_keys( self::ORDINALS ) );
		$n   = '(?:\d{1,3}|' . implode( '|', array_keys( self::NUMBERS ) ) . ')';
		$m   = ' ' . ( function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t ) ) . ' ';
		foreach ( $this->own['places'] as $place ) { // (a town may have the name of a month in it)
			if ( '' !== (string) $place && false !== strpos( $m, (string) $place ) ) {
				$m = (string) preg_replace( '/(?<![\p{L}\p{N}])' . preg_quote( (string) $place, '/' ) . "(?:'s)?(?![\\p{L}\\p{N}])/u", ' ', $m );
			}
		}
		$m   = is_callable( $this->own['goods'] ) ? (string) call_user_func( $this->own['goods'], $m ) : $m;
		$m   = (string) preg_replace( array( '/[?!;:]+(?=\s)/', '/\bso\s+far\b/', "/\\bmay's\\b/", '/(?<=[a-z])\.(?=\s*$)/', '/\s*(?:-+>|=+>)\s*|(?<=\d)-\s*$/' ), array( ' , ', ' ', ' in may ', ' ', ' until ' ), $m ); // ("june 5 ->" and "6/5-": open, or cut off)
		$m   = (string) preg_replace( '/\s*[()\[\]]+\s*/', ' ; ', self::said_shortly( $m, $mon, $ord, $this_year ) ); // ("in may (12 estimates)": a bracket is a break of its own; the typed ";" are gone)
		// the day behind a month is taken by no rule about numbers ("june 10 and over 5k"), unless a size or an amount follows it ("in june 10 x 12 tables")
		$m   = (string) preg_replace( '~\b(' . $mon . ')\s+(\d{1,2})(?![\d/:]|[.,]\d)(?!\s*(?:"|\'\'|inch|in\.|ft\b|foot\b|feet\b|x\s*\d|%|percent\b|dollars\b|bucks\b|usd\b|k\b|or\s+(?:more|less)\b))~', '$1_$2_', $m );
		// numbers that are no dates: money, percent, an estimate's own number, a size
		$unit = '(?:days?|weeks?|months?|years?|quarters?|wks?|mos?|yrs?|hours?)\b';
		$m = (string) preg_replace( array( '/\$\s?\d[\d,]*(?:\.\d+)?k?/', '/\b\d+(?:\.\d+)?\s?(?:%|percent\b)/', '/#\s*\d+/',
			'/\b(?:estimates?|est|invoices?|inv|quotes?|numbers?|no\.?|jobs?|zip)\s*#?\s*(?!(?:19|20)\d\d\b)\d{3,7}(?:\s*(?:,|and|&|or)\s*#?\d{3,7})*\b/', '/\b(?<!\bno )(?<!\ban )(?<!\bany )(?<!without )(?:estimate|est|invoice|inv|quote|number|no\.?|job|zip)\s*#?\s*\d{3,7}\b(?!-\d)/',
			'~\b\d+(?:\s+\d+/\d+|/\d+)?\s*(?:"|\'\'|inch(?:es)?\b|in\.|ft\b|foot\b|feet\b|x\s*\d)~',
			'/\b\d[\d,.]*k?\s*(?:dollars|bucks|usd)\b/', '/(?<![\d\/.-])\b\d[\d,.]*k?\s+or\s+(?:more|less|over|under|up|higher|bigger)\b/', '/(?<![\d\/.-])\b(?!20(?:0[5-9]|[1-4]\d)\b)\d{3,}[\d,.]*k?\s+and\s+(?:more|over|up|higher|bigger)\b/',
			'/\b(?:over|under|above|below|exceeding|worth|(?:more|less|bigger|larger|smaller)\s+than|at\s+(?:least|most))\s+\d[\d,.]*k?\b(?!\s*' . $unit . ')/',
			'/\bbetween\s+(?!20[0-4]\d\b)\d{3,}[\d,.]*k?\s+and\s+\d[\d,.]*k?\b/', '/\bbetween\s+\d[\d,.]*k?\s+and\s+(?!20[0-4]\d\b)\d{3,}[\d,.]*k?\b/',
			'~(?<![\d/])(?:1/[2348]|[23]/[34]|[357]/8)\s+(?=(?:products?|units?|pieces?|items?|of\b|done|inch|cups?|yards?))~',
			'/(?<![\d\/.-])\b\d{1,4}\s+(?:products?|units?|pieces?|items?)\b(?:\s+or\s+(?:more|less|fewer)\b)?/', '/\b(?:biggest|largest|highest|newest|oldest|latest|smallest|lowest)\s+(?:ones\s+)?(?:first|on\s+top|at\s+the\s+top)\b/',
			self::NO_TIME ), ' , ', $m );
		$m = (string) preg_replace( '/\b(' . $mon . ')_(\d{1,2})_/', '$1 $2', $m );
		// months mistyped ("septmber", "febuary", "ocotber"), and run together ("june5th")
		$m = (string) preg_replace_callback( '/\b[jfasond][a-z]{4,10}\b/', static function ( $r ) {
			if ( isset( self::MONTHS[ $r[0] ] ) ) {
				return $r[0];
			}
			foreach ( array( 'january', 'february', 'august', 'september', 'october', 'november', 'december' ) as $name ) {
				if ( $name[0] === $r[0][0] && strlen( $r[0] ) >= 6 && levenshtein( $r[0], $name ) <= ( 'august' === $name ? 1 : 2 ) ) {
					return $name;
				}
			}
			return $r[0];
		}, $m );
		$day = array( 'mon' => 'monday', 'tue' => 'tuesday', 'tues' => 'tuesday', 'wed' => 'wednesday', 'weds' => 'wednesday', 'thu' => 'thursday', 'thur' => 'thursday', 'thurs' => 'thursday', 'fri' => 'friday', 'sat' => 'saturday', 'sun' => 'sunday' );
		$m = (string) preg_replace_callback( '/\b((?:last|this|past|on|since|from|by|before|after|until|till|to|through)\s+)(' . implode( '|', array_keys( $day ) ) . ')\b\.?(?=\s*(?:$|[,)]|(?:and|but|not|never|that|which|still|to|through|with|without)\b|-))/', static function ( $r ) use ( $day ) { return $r[1] . $day[ $r[2] ]; }, $m );
		$m = (string) preg_replace_callback( '/\b(' . $n . '|this|last|past|previous|next|current)\s+(mos?|mths?|wks?|yrs?|qtrs?)\b\.?/', static function ( $r ) {
			return $r[1] . ' ' . array( 'm' => 'month', 'w' => 'week', 'y' => 'year', 'q' => 'quarter' )[ $r[2][0] ] . ( 's' === substr( $r[2], -1 ) ? 's' : '' );
		}, $m );
		$m = (string) preg_replace( array(
			'/\b(' . $mon . ')(\d{1,2}(?:st|nd|rd|th)?)\b/',                                                             // june5, june5th
			'/\b(twenty|thirty)\s+(first|second|third|fourth|fifth|sixth|seventh|eighth|ninth)\b/',                       // twenty first
			'/\b(?:sinse|sicne|sence|sinc|snce|sincce)\b/', '/\b(?:befor|befroe|beofre)\b/', '/\b(?:aftr|afer|afetr)\b/', '/\b(?:betwen|beetween|btwn|bewteen)\b/',
			'/\bform\s+(?=(?:the\s+)?(?:' . $mon . '|\d{1,2}\/\d)\b)/', "/\\b(?:up\\s+(?:until|till?|til)|until|untill|untl|till|til)\\b|'til\\b/", '/\bthru\b/',
			'/\blast\s+night\b/', '/\bor\s+(?:so|thereabouts)\b/',
			// open at one end: "going back to", "as far back as", "no earlier than", "on or after"; "no later than", "on or before"
			'/\b(?:(?:going|go|goes|dating|dated|dates|date|reaching|looking|look|all\s+the\s+way)\s+)?back\s+(?:to|until|through)\b|\bas\s+far\s+back\s+as\b/',
			'/\b(?:no|not)\s+(?:older|more|over)\s+(?:than\s+)?(?=' . $n . '\s+' . $unit . ')/', '/\b(?:no|not)\s+(?:less|newer|under)\s+(?:than\s+)?(?=' . $n . '\s+' . $unit . ')/',
			'/\b(?:no|not)\s+(?:earlier|older|sooner)\s+than\b|\bnot\s+before\b|\bon\s+or\s+(?:after|since|later\s+than)\b/',
			'/\b(?:no|not)\s+(?:later|newer)\s+than\b|\bnot\s+(?:after|past)\b|\bon\s+or\s+(?:before|earlier\s+than|prior\s+to)\b/',
			'/(?<=\bto |\buntil |\bthrough |- |-)\s*(?:the\s+)?present(?:\s+(?:day|time))?\b/',
			// a range typed without spaces: "4/15/26-5/20/26"
			'~(?<![\d/.\-])(\d{1,2}/\d{1,2}(?:/(?:20)?\d\d)?)\s*-\s*(\d{1,2}/\d{1,2}(?:/(?:20)?\d\d)?)(?![\d/])~', '/(?<![\d\-])(20\d\d-\d\d-\d\d)\s*-\s*(20\d\d-\d\d-\d\d)(?![\d\-])/', '~(?<![\d/.\-])(\d{1,2}/\d{1,2}(?:/(?:20)?\d\d)?)-(?=[a-z])~',
			'/\s+/',
		), array( '$1 $2', '$1-$2', 'since', 'before', 'after', 'between', 'from ', 'until', 'through', 'yesterday', self::CANNOT, ' since ', ' newer than ', ' at least ', ' since ', ' through ', ' now ', '$1 - $2', '$1 - $2', '$1 - ', ' ' ), $m );
		return $m;
	}

	/** Dates in short or in other words, each written the way the rest of this reader knows; CANNOT where nobody can tell what is meant. Before anything that only looks like a number is taken out. */
	private static function said_shortly( string $m, string $mon, string $ord, int $this_year ): string {
		$ten  = array( 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90 );
		$unit = '(?:days?|weeks?|months?|quarters?|years?)';
		// the day right behind a month is part of the date, whatever stands behind it: "june 5th estimates", "since june second jobs"
		$m = (string) preg_replace( '/\b(' . $mon . ')\b\.?\s+(?:the\s+)?(\d{1,2})(?:st|nd|rd|th)\b/', '$1 $2', $m );
		$m = (string) preg_replace_callback( '/\b(' . $mon . ')\b\.?\s+(?:the\s+)?((?:twenty|thirty)[\s-](?:first|second|third|fourth|fifth|sixth|seventh|eighth|ninth)|' . $ord . ')\b(?!\s+(?:time|floor|story|half|quarter|week|month|party|visit|call)s?\b)/', static function ( $r ) { return $r[1] . ' ' . self::ORDINALS[ str_replace( ' ', '-', $r[2] ) ]; }, $m );
		// "last forty-five days", "one hundred days"
		$m = (string) preg_replace_callback( '/\b(' . implode( '|', array_keys( $ten ) ) . ')[\s-](one|two|three|four|five|six|seven|eight|nine)\b(?=\s+' . $unit . ')/', static function ( $r ) use ( $ten ) { return (string) ( $ten[ $r[1] ] + self::NUMBERS[ $r[2] ] ); }, $m );
		$m = (string) preg_replace( array(
			'/\b(\d{1,2})-(' . $mon . ')-((?:20)?\d\d)\b/',                                                                     // 5-jun-2026
			'/\b(' . $mon . ')\s+(\d{1,2})(\s*(?:-|to|through|thru|until|till|and)\s*(?:the\s+)?\d{1,2}),?\s+(20\d\d)\b/',      // june 1 through 7, 2025
			'/\b(last|past|previous)\s+fortnight\b/', '/\b(?:a|one)\s+fortnight\b/',
		), array( '$1 $2 $3', '$1 $2 $4$3', '$1 2 weeks', '2 weeks' ), $m );
		$small = '(?:just\s+|only\s+)?(?:the\s+)?';
		$years = implode( '|', range( $this_year - 2011, $this_year - 1999 ) ); // "june/25": a day, or a year?
		$m = (string) preg_replace( array(
			'/\b(?:one|a)\s+hundred(?=\s+' . $unit . ')/', "/\\b(20\\d\\d)'s\\b/", "/\\b((?:mon|tues|wednes|thurs|fri|satur|sun)day)'s(?=\\s+(?:\\p{L}+\\s+)?(?:accepted|approved|signed|estimates?|quotes?|approvals?)\\b)/u", '/(?<!\d)(20[0-4]\d)(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])(?!\d)/',
			'~\b(' . $mon . ')\s*/\s*(20\d\d)(?![\d/])~', '~\b(?:' . $mon . ')\s*/\s*(?:' . $years . ')(?![\d/])~', '~\b(' . $mon . ')\s*/\s*(\d{1,2})(?![\d/])~', '/\b(' . $mon . ')\s*,\s*(\d{1,2})(?=\s*(?:$|[,.]))/',  // since june/5; "june, 5" at the end
			'/\b(\d{1,2})(' . $mon . ')\b/', '/\b([1-4])q\s?(?:20)?(\d\d)\b/',                                        // 1may-15may; 1q26
			'/\b(?:approx|appx|approximately|abt|circa)\b\.?/', '/\bbeg\b\.?/', '/\bwk\b\.?\s+of\b/', '/\bbef\b\.?/', '/\baft\b\./', '/\bexcl?\b\./',
			// "back in may", "the entire month of may", "whole year 2025": in it
			'/(?<!come )(?<!comes )(?<!came )(?<!coming )(?<!got )(?<!get )(?<!call )(?<!called )(?<!heard )(?<!went )(?<!sent )\bback\s+(?=(?:in|on|during)\s)/',
			'/\b(?:(?:for|in|during)\s+)?(?:the\s+)?(?:entire|whole|full)\s+week\s+of\b/',
			'/\b(?:(?:for|in|during)\s+)?(?:the\s+)?(?:entire|whole|full)\s+(?:month\s+(?:of\s+)?(?=(?:' . $mon . ')\b)|year\s+(?:of\s+)?(?=(?:20\d\d|last\s+year|this\s+year)\b)|quarter\s+(?:of\s+)?(?=(?:q[1-4]|last\s+quarter|this\s+quarter)\b)|of\s+(?=(?:' . $mon . '|20\d\d|last|this|q[1-4])\b))/',
			'/\b(?:the\s+)?(?:entire|whole|full)\s+(week|month|quarter|year)\s+(?=(?:last|this)\s+\1\b)/', '/\bsigned\s+off\b/', '/\bbetween\s+(the\s+\d{1,2}(?:st|nd|rd|th))\s+and\s+(?=the\s+\d{1,2}(?:st|nd|rd|th)\b)/',
			// where we are is no date of an estimate: "i am off until monday", "i started here in may", "we meet on 6/12"
			"/\\b(?:we|i)(?:\\s+(?:am|are|was|were|will\\s+be|have\\s+been|started|start|works?|worked|moved|came|got)|'m|'re|'ve\\s+been|'ll\\s+be)\\s+(?:\\p{L}+\\s+){0,2}?(?:off|out|away|here|closed|gone|back|on\\s+vacation)\\s+(?=(?:on|in|at|until|till|through|since|from|by|for|this|next|last)\\b)|\\b(?:we|i)\\s+(?:meet|met|leave|left|return)\\s+(?=(?:on|at|in|until|this|next|last|\\d)|(?:{$mon})\\b)/u",
			'/\bas\s+well\s+as\b|\band\s+also\b|,\s*also\b(?=\s+(?:in\s+)?(?:' . $mon . ')\b)/',
			// today's list, and a list on some day: when it is asked, not what for
			"/\\b(?:today|tomorrow|this\\s+(?:morning|week|month)|(?:mon|tues|wednes|thurs|fri|satur|sun)day)'s\\s+(?:meeting|call|agenda|review)\\b|\\b(?:today|tomorrow|this\\s+morning)'s\\s+(?:list|report|check|run|numbers|work)\\b/",
			'/\bmarch\s+(?=(?:them|it|us|on\s+over|forward)\b|over\s+to\b)/', '/\b(?:until|till|til)\s+(?:someone|somebody|anyone|he|she|further\s+notice)\b/',
			'~\b(\d\d)/(?:(?<=50/)50|(?<=60/)40|(?<=40/)60|(?<=70/)30|(?<=30/)70|(?<=75/)25|(?<=25/)75|(?<=80/)20|(?<=20/)80|(?<=90/)10|(?<=10/)90)\b(?!/)~', // a 50/50 deposit
			'/\b(?:give|show|list|send|get|pull)\s+(?:me\s+|us\s+)?' . $small . '(?:last|first|top|latest|newest|oldest)\s+\d{1,3}(?=\s*(?:$|[,.]))/',    // "give me the last 5"
			// what nobody can read: another time than the one named, two ages, everything but one, "5 june estimates"
			'/\b(?:the\s+)?(?:this|same)\s+(?:exact\s+)?time\s+(?=(?:last|a)\s+(?:week|month|quarter|year)\b)/',
			'/\b(?:more|less|older|newer|over|under)\s+(?:than\s+)?\d{1,3}\s+(?:' . $unit . '\s+(?:(?:ago|old)\s+)?(?:,\s*)?(?:but|and)\s+(?:not\s+|no\s+)?(?:more|less|older|newer|over|under)\s+(?:than\s+)?\d{1,3}\b|(?:but|and)\s+(?:not\s+|no\s+)?(?:more|less|older|newer|over|under)\s+(?:than\s+)?\d{1,3}\s+' . $unit . ')/',
			'/\b(?:everything|anything|nothing|(?:all|any|every)\s+(?:\p{L}+\s+)?)\s*but\s+(?=(?:in\s+)?(?:' . $mon . '|20\d\d|last|this|q[1-4])\b)/u',
			'/\b(?:me|show|list|give|find|top|first|last|any|get|just|only)\s+(?:the\s+)?\d{1,2}\s+(?=(?:' . $mon . ')\b(?!\s+(?:20\d\d|\')))/',
			'/\bsat(?:urday)?s?\s*(?:and|&|\/|\+)\s*sun(?:day)?s?\b|\bhalf\s+(?:a|of\s+a)\s+(?:year|month|week)\b/',
			'/\b(?:last|past|previous)\s+(?:one|two|three|four|five|six|seven|eight|nine|ten|twelve|couple|few|\d{1,3})[\s-]+(?:or|to|and)[\s-]+(?:\p{L}+[\s-]+){1,2}' . $unit . '\b|\b(?:last|past|previous)\s+(?:one|two|three|four|five|six|seven|eight|nine|ten|twelve)\s+(?:full|calendar|whole|complete|business|working)\s+' . $unit . '\b/u',
		), array( '100', '$1', '$1', '$1-$2-$3', '$1 $2', self::CANNOT, '$1 $2', '$1 $2', '$1 $2', 'q$1 20$2', 'around', 'beginning', 'week of', 'before', 'after', 'excluding', '', 'week of', ' in ', '', 'signed', 'from $1 to ', self::CANNOT, ' and ', ' , ', ' , ', ' , ', ' , ', ' , ',
			self::CANNOT, self::CANNOT, self::CANNOT, self::CANNOT, self::CANNOT, self::CANNOT ), $m );
		// months mistyped by one letter or two that changed places ("jume", "apirl"), where a time is spoken of
		return (string) preg_replace_callback( '/\b(in|since|during|until|on|before|after|for)\s+([jmas][a-z]{3,5})\b/', static function ( $r ) use ( $mon ) {
			if ( preg_match( '/^(?:' . $mon . '|mary|maria|marie|marc|mark|marcy|marcia|marsh|jane|janet|janice|jude|judy|julie|julia|juli|juan|juno|jerry|march|make|made|more|most|main|mail|many|much|sale|sales|same|size|sun|some|spot|spec|spam|said|sent|shop|area|avery|autumn|august|account|accept|aprons?)$/', $r[2] ) ) {
				return $r[0];
			}
			foreach ( array( 'march', 'april', 'june', 'july', 'august', 'sept' ) as $name ) {
				$swap = false;
				for ( $i = 0; $i < strlen( $name ) - 1; $i++ ) {
					$swap = $swap || $r[2] === substr( $name, 0, $i ) . $name[ $i + 1 ] . $name[ $i ] . substr( $name, $i + 2 );
				}
				if ( $swap || ( 'sept' !== $name && 1 === levenshtein( $r[2], $name ) && ( 'for' !== $r[1] || ( strlen( $r[2] ) > 4 && in_array( $name, array( 'april', 'july', 'august' ), true ) ) ) ) ) { // ("for marci", "for junk removal": a name, or a thing)
					return self::CANNOT;
				}
			}
			return $r[0];
		}, $m );
	}

	/* ── 2: every date becomes a sign ── */

	private function mark( string $m ): string {
		$mon = '(?:' . implode( '|', array_keys( self::MONTHS ) ) . ')';
		$y4  = "20\\d\\d|'[1-4]\\d";
		$y   = "(?:,?\\s+(?:of\\s+)?(20\\d\\d\\b|'[1-4]\\d\\b|last\\s+year\\b|this\\s+year\\b))?";
		$th  = '(?:st|nd|rd|th)?';
		$n   = '(\d{1,3}|' . implode( '|', array_keys( self::NUMBERS ) ) . ')';
		$ord = implode( '|', array_keys( self::ORDINALS ) );
		$put = function ( $rx, callable $f ) use ( &$m ) {
			$x = preg_replace_callback( $rx, function ( $r ) use ( $f ) {
				$t = $f( array_map( 'trim', array_map( 'strval', $r ) ) );
				if ( null === $t ) {
					return $r[0];
				}
				$this->t[] = $t;
				return ' «' . ( count( $this->t ) - 1 ) . '» ';
			}, $m );
			$m = is_string( $x ) ? $x : $m;
		};
		$bad  = static function () { return array( 'k' => 'bad' ); };
		$age  = function ( $c, $u ) { $d = $this->ago( $c, $u ); return array( 'k' => 'roll', 'from' => $d, 'to' => $this->today, 'yr' => true, 'in' => 'since ' . $this->say( $d ), 'name' => '' ); }; // no older than that
		$roll = function ( $c, $u ) { $k = self::count_of( $c ); $u = rtrim( $u, 's' ); return array( 'in' => 'in the last ' . ( 1 === $k ? '' : $k . ' ' ) . $u . ( 1 === $k ? '' : 's' ), 'from' => $this->shift( $this->ago( $c, $u ), '+1 day' ) ) + array( 'k' => 'roll', 'to' => $this->today, 'yr' => true, 'name' => '' ); }; // as ZANA_Ledger_Periods counts them, today among them

		// "since the first of the year", "from the beginning of the month", "on the first of last month"
		$put( '/\b(?:the\s+)?(?:beginning|start|first(?:\s+day)?|1st)\s+of\s+(?:the|this)\s+(week|month|quarter|year)\b/', function ( $r ) { return $this->one_day( $this->relative( 0, $r[1] )['from'] ); } );
		$put( '/\b(?:the\s+)?(?:first(?:\s+day)?|1st)\s+of\s+last\s+(week|month|quarter|year)\b/', function ( $r ) { return $this->one_day( $this->relative( 1, $r[1] )['from'] ); } );
		// years and months in numbers: 2026-05, 5/2026, 2024/2025, 2024-25
		$put( '/(?<![\d\-])(20\d\d)-(0?[1-9]|1[0-2])(?![\d\-])/', function ( $r ) { return $this->month( (int) $r[2], (int) $r[1] ); } );
		$put( '~(?<![\d/.$\-])(0?[1-9]|1[0-2])/(20\d\d)(?![\d/])~', function ( $r ) { return $this->month( (int) $r[1], (int) $r[2] ); } );
		$put( '~(?<![\d$#.,/\-])(20\d\d)/(0[1-9]|1[0-2])(?![\d/\-])~', function ( $r ) { return (int) $r[2] > (int) substr( $r[1], 2 ) ? null : $this->month( (int) $r[2], (int) $r[1] ); } ); // 2025/06, and never 2011/12
		$put( '~(?<![\d$#.,/\-])(20\d\d)\s?[/\-]\s?((?:20)?\d\d)(?![\d/\-])~', function ( $r ) { $b = (int) ( 2 === strlen( $r[2] ) ? '20' . $r[2] : $r[2] ); return $b > (int) $r[1] && $b <= (int) substr( $this->today, 0, 4 ) + 1 ? $this->span( $r[1] . '-01-01', $b . '-12-31' ) : null; } );
		$put( '~(?<![\d\-/.])(20\d\d)([\-/.])(\d{1,2})\2(\d{1,2})(?![\d\-/])~', function ( $r ) { return $this->dated( (int) $r[1], (int) $r[3], (int) $r[4], true ); } );
		$put( '~(?<![\d/.\-])(\d{1,2})([/\-.])(\d{1,2})\2((?:20)?\d\d)(?![\d/])~', function ( $r ) { return $this->in_figures( (int) $r[1], $r[2], (int) $r[3], $r[4] ); } );
		$put( '/\b(' . $mon . ')\b\.?\s+(?:the\s+)?(\d{1,2})' . $th . '\b(?!\s*(?:%|percent|:))' . $y . '/', function ( $r ) { return $this->dated( $this->year_of( $r[3] ?? '' ), self::MONTHS[ $r[1] ], (int) $r[2], ! empty( $r[3] ) ); } );
		$put( '/\b(' . $mon . ')\b\.?\s+(?:the\s+)?(' . $ord . ')\b' . $y . '/', function ( $r ) { return $this->dated( $this->year_of( $r[3] ?? '' ), self::MONTHS[ $r[1] ], self::ORDINALS[ $r[2] ], ! empty( $r[3] ) ); } );
		$put( '/\b(\d{1,2})' . $th . '\s+(?:day\s+)?(?:of\s+)?(' . $mon . ')\b\.?' . $y . '/', function ( $r ) { return $this->dated( $this->year_of( $r[3] ?? '' ), self::MONTHS[ $r[2] ], (int) $r[1], ! empty( $r[3] ) ); } );
		$put( '/\b(' . $ord . ')\s+(?:day\s+)?of\s+(' . $mon . ')\b\.?' . $y . '/', function ( $r ) { return $this->dated( $this->year_of( $r[3] ?? '' ), self::MONTHS[ $r[2] ], self::ORDINALS[ $r[1] ], ! empty( $r[3] ) ); } );
		// 6/5; one that is a fraction as well ("3/4 yard of cloth", "2/3 done") only behind a word that says it is a date, and "24/7" never; 6-5 behind such a word
		$put( '~(?<![\d/.$])(?:(?<=\bon |\bsince |\bfrom |\bto |\bthrough |\buntil |\bbefore |\bafter |\bby |\bbetween |\d and |\bdated |\bstarting |- )|(?!(?:1/[2348]|[23]/[34]|[357]/8)\b))(\d{1,2})/(\d{1,2})(?![\d/])~', function ( $r ) { return '24/7' === $r[1] . '/' . $r[2] ? null : $this->in_figures( (int) $r[1], '/', (int) $r[2] ); } );
		$put( '/(?<=\bon |\bsince |\bfrom |\bthrough |\buntil |\bbefore |\bafter |\bdated )(\d{1,2})-(\d{1,2})(?![\d\-\/])(?!\s*(?:\p{L}*(?:jobs?|products?|customers?|estimates?|invoices?|people|units?|pieces?|items?)|days?|weeks?|months?|years?|%|percent|k\b|[ap]m)\b)/u', function ( $r ) { return $this->in_figures( (int) $r[1], '-', (int) $r[2] ); } );
		$put( '/\b(last|this|next|this\s+past)\s+(' . $mon . ')\b\.?(?!\s*(?:20\d\d|\d))/', function ( $r ) { return $this->month_by_word( $r[1], self::MONTHS[ $r[2] ] ); } );
		$put( '/\b(' . $mon . ')\b\.?,?\s+(?:of\s+)?((?:last|this)\s+year|\'[1-4]\d)\b/', function ( $r ) { return $this->month( self::MONTHS[ $r[1] ], $this->year_of( $r[2] ) ); } );
		// "not invoiced within 30 days": of being accepted, and no window that ends today
		$put( '/\b(?:not|never|\w+n\'t)\s+(?:\w+\s+){0,2}within\s+' . $n . '\s+(?:days?|weeks?|months?)\b/', $bad );
		// half a year, a quarter
		$put( "/\\b(?:h([12])|([12])h(?=\\s)|(?:the\\s+)?(first|second|1st|2nd|last|latter)\\s+half(?=\\s+of\\s+(?:the\\s+year|this\\s+year|last\\s+year|20\\d\\d)\\b))(?:\\s+(?:of\\s+)?(?:the\\s+year\\b|({$y4}|this\\s+year|last\\s+year)))?(?!\\d)/", function ( $r ) { return $this->half( '1' === $r[1] . ( $r[2] ?? '' ) || in_array( $r[3] ?? '', array( 'first', '1st' ), true ) ? 1 : 2, $r[4] ?? '' ); } );
		$put( '/\b(20\d\d)\s+q([1-4])\b/', function ( $r ) { return $this->quarter( (int) $r[2], $r[1] ); } );
		$put( "/\\bq([1-4])\\b(?:\\s+(?:of\\s+)?({$y4}|this\\s+year|last\\s+year)\\b)?/", function ( $r ) { return $this->quarter( (int) $r[1], $r[2] ?? '' ); } );
		$put( "/\\b(?:the\\s+)?last\\s+quarter\\s+of\\s+(?:the\\s+year\\b|({$y4}|this\\s+year|last\\s+year)\\b)/", function ( $r ) { return $this->quarter( 4, $r[1] ?? '' ); } );
		$put( "/\\b(first|second|third|fourth|1st|2nd|3rd|4th)\\s+quarter\\b(?:\\s+(?:of\\s+)?({$y4}|this\\s+year|last\\s+year)\\b)?/", function ( $r ) { return $this->quarter( array( 'f' => 1, '1' => 1, 's' => 2, '2' => 2, 't' => 3, '3' => 3, 'o' => 4, '4' => 4 )[ 'fourth' === $r[1] ? 'o' : $r[1][0] ], $r[2] ?? '' ); } );
		// ages, and spans that end today
		$u = '(days?|weeks?|months?|years?)';
		$put( '/\bbetween\s+' . $n . '\s+(?:' . $u . '\s+)?and\s+' . $n . '\s+' . $u . '(?:\s+(?:ago|old))?\b|\b(?:from\s+)?' . $n . '\s*(?:' . $u . '\s*)?(?:to|-)\s*' . $n . '\s+' . $u . '\s+(?:ago|old)\b/', function ( $r ) { $r = '' !== $r[1] ? $r : array_slice( $r, 4 ) + array( 0 => '' ); $a = $this->ago( $r[3], $r[4] ); $b = $this->ago( $r[1], '' !== $r[2] ? $r[2] : $r[4] ); return $a > $b ? array( 'k' => 'bad' ) : $this->span( $a, $b ); } );
		$put( '/\b(?:in\s+)?(?:older\s+than|more\s+than|over|at\s+least)\s+' . $n . '\s+' . $u . '(?:\s+(?:ago|old|back))?\b|\b' . $n . '\+?\s+' . $u . '(?:\s+(?:ago|old))?\s+(?:or|and)\s+(?:more|older|longer|earlier|over|up)\b|\b(\d{1,3})\+\s+' . $u . '(?:\s+(?:ago|old))?\b/', function ( $r ) { $v = array_values( array_filter( array_slice( $r, 1 ), 'strlen' ) ); $d = $this->ago( $v[0], $v[1] ); return array( 'k' => 'upto', 'from' => $d, 'to' => $d, 'yr' => true, 'in' => '', 'name' => $d ); } );
		$put( '/\b(?:(?:in|over|within|during|for|from)\s+)?(?:the\s+)?(?:last|past|previous)\s+' . $n . '\s+' . $u . '\b/', function ( $r ) use ( $roll ) { return $roll( $r[1], $r[2] ); } );
		$put( '/\b(?:within|less\s+than|under|newer\s+than)\s+' . $n . '\s+' . $u . '(?:\s+(?:ago|old))?\b/', function ( $r ) use ( $age ) { return $age( $r[1], $r[2] ); } );
		$put( '/\bwithin\s+(?:the\s+)?(?:last|past)\s+(week|month|year)\b/', function ( $r ) use ( $roll ) { return $roll( '1', $r[1] ); } );
		// "two weeks ago": that very day, or thereabouts? Only "since", "before", and the like make a day of it
		$put( '/\b' . $n . '\s+' . $u . '\s+ago\b/', function ( $r ) { $d = $this->ago( $r[1], $r[2] ); return ( 0 === strpos( $r[2], 'day' ) && self::count_of( $r[1] ) <= 7 ? array() : array( 'k' => 'about' ) ) + $this->one_day( $d ); } );
		$put( '/\bthis\s+past\s+(?:week|month|quarter|year)\b/', $bad );
		$put( '/\b(?:(?:in|over|within|during|throughout|for|from)\s+the\s+last|(?:(?:in|over|within|during|throughout)\s+)?the\s+past)\s+(week|month|year)\b(?!\s+of\b)|\bpast\s+(year)\b/', function ( $r ) use ( $roll ) { $u = '' !== ( $r[1] ?? '' ) ? $r[1] : $r[2];
			return $roll( 'year' === $u ? '12' : '1', 'year' === $u ? 'months' : $u ); } );
		// this and last ...
		$put( '/\b(this|last)\s+(week|month|quarter|year)\s+(?:and|or|&|plus)\s+(last|this)\b(?!\s+\p{L}*(?:week|month|quarter|year|' . $mon . '))/', function ( $r ) { return $r[1] === $r[3] ? array( 'k' => 'bad' ) : $this->span( $this->relative( 1, $r[2] )['from'], $this->relative( 0, $r[2] )['to'] ); } );
		$put( '/\bfor\s+the\s+(week|month|quarter|year)\b(?!\s+(?:of|before|after|that\s+(?:i|we|you|they|it|he|she|the|our|my)|when|ending|end|starting|to\s+date|and|20\d\d)\b)/', function ( $r ) { return $this->relative( 0, $r[1] ); } );
		$put( '/\b(this|current|last|past|previous)\s+(week|month|quarter|year)\b/', function ( $r ) { return $this->relative( in_array( $r[1], array( 'this', 'current' ), true ) ? 0 : 1, $r[2] ); } );
		$put( '/\b(week|month|quarter|year)[\s\-]+to[\s\-]+date\b|\b(w|m|q|y)td\b/', function ( $r ) { return $this->relative( 0, '' !== ( $r[1] ?? '' ) ? $r[1] : array( 'w' => 'week', 'm' => 'month', 'q' => 'quarter', 'y' => 'year' )[ $r[2] ] ); } );
		// "Friday, June 5": part of the date, and it has to be right
		$m = (string) preg_replace_callback( '/\b(' . implode( '|', array_keys( self::DAYS ) ) . ')\s*,?\s*(?:the\s+)?«(\d+)»/', function ( $r ) {
			$t = $this->t[ (int) $r[2] ];
			if ( 'day' !== $t['k'] || self::DAYS[ $r[1] ] !== (int) gmdate( 'N', strtotime( $t['from'] . ' UTC' ) ) ) {
				$this->t[] = array( 'k' => 'bad' );
				return '«' . ( count( $this->t ) - 1 ) . '»';
			}
			return '«' . $r[2] . '»';
		}, $m );
		// a weekday is the latest one ("last Friday" is never today); "Fridays" is none
		$put( '/\b(?:(last|this|this\s+past)\s+)?(' . implode( '|', array_keys( self::DAYS ) ) . ')\b(?!\')/', function ( $r ) { $b = ( (int) gmdate( 'N', strtotime( $this->today . ' UTC' ) ) - self::DAYS[ $r[2] ] + 7 ) % 7; return array( 'wd' => true ) + $this->one_day( $this->shift( $this->today, '-' . ( 0 === $b && '' !== ( $r[1] ?? '' ) ? 7 : $b ) . ' days' ) ); } );
		$put( '/\b(?:the\s+)?day\s+before\s+yesterday\b/', function () { return $this->one_day( $this->shift( $this->today, '-2 days' ) ); } );
		$put( '/\byesterday\b/', function () { $d = $this->shift( $this->today, '-1 day' ); return array( 'k' => 'day', 'rel' => true, 'from' => $d, 'to' => $d, 'yr' => true, 'in' => 'yesterday', 'name' => $this->say( $d ) ); } ); // ("from yesterday" is yesterday's)
		$put( "/\\btoday(?='s\\b)/", function () { return array( 'k' => 'day', 'from' => $this->today, 'to' => $this->today, 'yr' => true, 'in' => 'today', 'name' => $this->say( $this->today ) ); } );
		$put( '/\b(?:right\s+now|now|currently|(?:at\s+)?(?:this|the)\s+moment|the\s+present)\b/', function () { return array( 'soft' => true, 'k' => 'now', 'from' => $this->today, 'to' => $this->today, 'yr' => true, 'in' => 'today', 'name' => $this->say( $this->today ) ); } ); // (how it stands now, and never the day it was accepted)
		$put( '/\b(?:today|tonight|this\s+(?:morning|afternoon|evening))\b/', function () { return array( 'k' => 'now', 'from' => $this->today, 'to' => $this->today, 'yr' => true, 'in' => 'today', 'name' => $this->say( $this->today ) ); } );
		// a month and a year last: what is left of them. "may" is a month only behind a word that says so ("they may not be invoiced")
		$put( '/\b(' . str_replace( 'may|', '', $mon ) . ')\b\.?' . $y . '/', function ( $r ) { return $this->month( self::MONTHS[ $r[1] ], $this->year_of( $r[2] ?? '' ) ); } );
		$put( "/\\b(may)\\b(?:,?\\s+(?:of\\s+)?(20\\d\\d|'[1-4]\\d)\\b)/", function ( $r ) { return $this->month( 5, $this->year_of( $r[2] ) ); } );
		$put( '/(?<=\bin |\bof |\bfor |\bto |\bby |\bsince |\bfrom |\buntil |\bearly |\blate |\bmid |\bmid-|\bduring |\bafter |\bbefore |\bbetween |\bthrough |\bexcept |\bexcluding |\bcounting |\bwithout )(may)\b|(?<=, |- |\/ |\(|\band |\bor )(may)\b(?!\s+(?:i|we|you|they|it)\b|\s+(?:(?:not|never|still|also|just|even|yet)\s+){0,2}(?:be|have|get|need|want|include|contain)\b)|\b(may)(?=\s+(?:accepted|approved|signed|estimates?|quotes?|approvals?|acceptances?|jobs|ones|proposals?|orders)\b)/', function () { return $this->month( 5, 0 ); } );
		// "may & june", "june/may", "may thru june 5": beside another date it is the month; and so it is at the end ("never invoiced may"), or where no verb follows ("may never invoiced")
		$who  = '(?<!\bi )(?<!\bwe )(?<!\byou )(?<!\bthey )(?<!\bit )(?<!\bthat )(?<!\bwhich )(?<!\bwho )(?<!\bhe )(?<!\bshe )(?<!\bthere )';
		$verb = '(?!\s+(?:i|we|you|they|it)\b|\s+(?:(?:not|never|still|also|just|even|yet|well|only)\s+){0,2}(?:be|have|get|need|want|include|contain|owe|pay|come|go|show|apply)\b)';
		$may  = function () { return $this->month( 5, 0 ); };
		for ( $i = 0; $i < 3 && preg_match( '/\bmay\b/', $m ); $i++ ) {
			$put( '/«\d+»\s*(?:,\s*(?:(?:and|or)\s+)?|(?:and|or|plus|to|through|until)\s+|[&\/+\-]\s*)(?:in\s+)?\K\bmay\b' . $verb . '/', $may );
			$put( '/' . $who . '\bmay\b(?=\s*(?:,\s*(?:(?:and|or)\s+)?|(?:and|or|plus|to|through|until|up\s+to)\s+|[&\/+\-]\s*)(?:(?:in|the)\s+)?«\d+»)/', $may );
		}
		$put( '/' . $who . '\bmay\b(?=\s*(?:$|[,.;](?:\s|$)|onwards?\b|(?:and|or)\s+(?:later|after|newer|earlier|before)\b|only\b|(?:(?:but|and)\s+)?(?:never|not|still\s+not|not\s+yet|no|with\s+no|without)\s+(?:(?:yet|ever|been|an?|any)\s+){0,2}(?:invoiced|billed|turned|sent|converted|invoices?|bills?)\b))/', $may );
		// "since the 5th", "from the 5th to the 10th": the latest 5th there was; not where the month stands with the other one ("from the 1st to the 15th of May")
		$put( '/(?:«\d+»\s*(?:-|to|through|until|and|&|or|,)\s*(?:the\s+)?\d{1,2}(?:st|nd|rd|th)\b)(*SKIP)(*F)|(?<=\bsince the |\bweek of the |\bon the |\bfrom the |\bbefore the |\bafter the |\buntil the |\bthrough the |\bto the |\d - )(\d{1,2})(?:st|nd|rd|th)\b(?!\s*(?:-|to|through|until|and|&|or|,)\s*(?:the\s+)?«)(?!\s+(?:of|day)\b)(?!\s*(?:,|and|&|or)\s*(?:the\s+)?\d)/', function ( $r ) {
			$d = (int) $r[1];
			for ( $k = 0; $k < 3; $k++ ) { // (a 31st: not every month has one)
				$f = $this->shift( substr( $this->today, 0, 8 ) . '01', '-' . $k . ' months' );
				if ( $d >= 1 && $d <= (int) gmdate( 't', strtotime( $f . ' UTC' ) ) && sprintf( '%s%02d', substr( $f, 0, 8 ), $d ) <= $this->today ) {
					return $this->one_day( sprintf( '%s%02d', substr( $f, 0, 8 ), $d ) );
				}
			}
			return array( 'k' => 'bad' );
		} );
		// a year stands behind a word for a time, or before the estimates; elsewhere it is a number ("at 2025 ...", "over 2000")
		$put( "/(?:(?<=\\bin |\\bsince |\\bfrom |\\bduring |\\bbefore |\\bafter |\\bfor |\\bof |\\buntil |\\bto |\\bthrough |\\bbetween |\\byear |\\baccepted |\\bapproved |\\bsigned |\\ball |\\bdated |\\bexcept |\\bspring |\\bsummer |\\bfall |\\bautumn |\\bwinter |\\bearly |\\blate |\\bmid |\\bmid-|» and |» or |20\\d\\d and |20\\d\\d or |- |\\binvoiced |\\bbilled |\\bunbilled |\\buninvoiced |\\bestimates |\\bquotes |\\binvoice |\\binvoices |, |; )|(?=(?:20\\d\\d|'\\d\\d)\\s+(?:accepted|approved|signed|estimates?|quotes?)\\b)|(?=20\\d\\d\\s*(?:to|through|until|and|or)\\s+20\\d\\d\\b))(20\\d\\d|'[1-4]\\d)(?![\\d\\-\\/,.]\\d|\\d|\\s*(?:-|to)\\s*(?!20\\d\\d\\b)\\d{4,})(?!" . self::STREET . ")/u", function ( $r ) {
			$y = $this->year_of( $r[1] ); return $y < 2005 || $y > (int) substr( $this->today, 0, 4 ) + 1 ? null : array( 'k' => 'year', 'from' => $y . '-01-01', 'to' => $y . '-12-31', 'yr' => true, 'in' => 'in ' . $y, 'name' => (string) $y ); } );
		// when they are to be invoiced is not when they were accepted: "that need to be invoiced this week", "should we bill by Friday"
		$do = "(?:(?:needs?|needed|have|has|had|got|want|wants|ought|supposed|going|ready|left|due|still|trying|time|like|how)\\s+to|should|must|can|could|will|shall|let's|to|we'll|i'll|gotta)";
		$m  = (string) preg_replace( "/\\b{$do}\\s+(?:(?:i|we|you)\\s+)?(?:(?:please|still|also|really|just)\\s+)?(?:have\\s+been\\s+|be\\s+|get\\s+|send\\s+)?(?:invoiced?|bill(?:ed)?|invoices)\\s+(?:(?:them|it|these|those|out)\\s+)?(?:(?:by|on|before|for|in|at)\\s+)?(?:the\\s+)?(?:end\\s+of\\s+(?:the\\s+)?)?(?:«\\d+»|(?:this|next|coming)\\s+(?:«\\d+»|\\p{L}+)|tomorrow|asap|(?:day|week|month|quarter|year)\\b)/u", ' invoiced ', $m );
		return trim( (string) preg_replace( '/\s+/', ' ', preg_replace( "/(«\\d+»)\\s*'s\\b/", '$1', $m ) ) );
	}

	/* ── 3: what stands around the signs ── */

	/** @return array|false|null */
	private function window( string $m ) {
		if ( false !== strpos( $m, trim( self::CANNOT ) ) ) {
			return false;
		}
		foreach ( $this->t as $i => $t ) {
			if ( 'bad' === $t['k'] && false !== strpos( $m, "«{$i}»" ) ) {
				return false; // "13/45": nobody's date
			}
		}
		$m = (string) preg_replace_callback( '/(«\d+»)\s+to\s+date\b/', function ( $r ) { // "January to date"
			$this->t[] = array( 'k' => 'now', 'from' => $this->today, 'to' => $this->today, 'yr' => true, 'in' => 'today', 'name' => $this->say( $this->today ) );
			return $r[1] . ' to «' . ( count( $this->t ) - 1 ) . '»';
		}, $m );
		if ( preg_match( '/\b(?:ever|all[\s\-]time|any\s?time|of\s+all\s+time)\b/', $m ) && false === strpos( $this->without_now( $m ), '«' ) && ! $this->left_over( $m ) ) {
			return array( '1990-01-01', $this->today, 'at any time' );
		}
		$to  = '(?:-|to|and|through|until|up\s+to|\/)';
		$art = '(?:the\s+)?';
		$m   = $this->lists( $this->halves( $m, $art, $to ), $art );
		if ( null === $m ) {
			return false;
		}
		// "since june 5 but before june 10", "after may 1 and before june 1"
		if ( preg_match( '/\b(since|from|after|starting(?:\s+(?:on|from))?)\s+' . $art . '«(\d+)»\s*,?\s*(?:(?:and|but)\s+)?(before|until|through|up\s+to)\s+' . $art . '«(\d+)»/', $m, $r, PREG_OFFSET_CAPTURE ) && ( 'after' === $r[1][0] || 'before' === $r[3][0] ) ) {
			$one = array( 'day', 'about', 'month', 'quarter', 'year', 'week', 'half' );
			$a   = $this->t[ (int) $r[2][0] ];
			$b   = $this->t[ (int) $r[4][0] ];
			list( $a, $b ) = in_array( $a['k'], $one, true ) && in_array( $b['k'], $one, true ) ? $this->years_agree( $a, $b ) : array( false, false );
			if ( ! $a ) {
				return false;
			}
			$f = 'after' === $r[1][0] ? $this->shift( $a['to'], '+1 day' ) : $a['from'];
			$e = min( $this->today, 'before' === $r[3][0] ? $this->shift( $b['from'], '-1 day' ) : $b['to'] );
			$t = $this->span( $f, $e );
			return $f <= $e && $this->stands( $m, (int) $r[0][1], strlen( $r[0][0] ), true ) ? array( $t['from'], $t['to'], $t['in'] ) : false;
		}
		// two dates
		if ( preg_match( '/(?:\b(between|from|since|starting(?:\s+(?:on|from))?|dated|on|in|for|during|of)\s+)?' . $art . '«(\d+)»\s*(' . $to . '|or|&)\s*' . $art . '«(\d+)»/', $m, $r, PREG_OFFSET_CAPTURE ) ) {
			$a = $this->t[ (int) $r[2][0] ];
			$b = $this->t[ (int) $r[4][0] ];
			if ( ! in_array( $a['k'], array( 'day', 'about', 'month', 'quarter', 'year', 'week', 'half' ), true ) || ! in_array( $b['k'], array( 'day', 'about', 'month', 'quarter', 'year', 'week', 'half', 'now' ), true ) ) {
				return false;
			}
			list( $a, $b ) = $this->years_agree( $a, $b );
			if ( ! $a || in_array( $r[3][0], array( 'or', '&' ), true ) || ( 'and' === $r[3][0] && 'between' !== $r[1][0] ) ) {
				return false; // "on June 5 and June 20" is no range (one day right after the other is, lists())
			}
			if ( $a['from'] > $b['to'] || $a['from'] > $this->today ) {
				return false;
			}
			$t = $this->span( $a['from'], min( $this->today, $b['to'] ) );
			return $this->stands( $m, (int) $r[0][1], strlen( $r[0][0] ), ! in_array( (string) $r[1][0], array( '', 'of' ), true ) ) ? array( $t['from'], $t['to'], $t['in'] ) : false;
		}
		$m = $this->without_now( $m );
		if ( false === strpos( $m, '«' ) ) {
			return $this->left_over( $m ) ? false : null;
		}
		// one date
		if ( ! preg_match( '/(?:\b(since|from|starting(?:\s+(?:on|from|in|with))?|beginning(?:\s+(?:on|in|with))?|after|newer\s+than|later\s+than|before|prior\s+to|older\s+than|earlier\s+than|until|through|by|up\s+to|as\s+of|week\s+of|in|on|during|for|of|within)\s+)?(?:(?:the\s+)?(start|beginning|end)\s+of\s+)?' . $art . '(?:month\s+of\s+|year\s+)?«(\d+)»(?:\s*[,;]?\s*(?:(on(?:wards?)?(?!\s+(?:the|a|an|our|hold)\b)|forward|\+|(?:and|or|&)\s+(?:later|after|afterwards?|beyond|newer|since|on(?:wards?)?|forward|up))|((?:and|or|&)\s+(?:before|earlier|older|prior))))?(?![\p{L}])/u', $m, $r, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
			return false;
		}
		$t    = $this->t[ (int) $r[3][0] ];
		$how  = (string) preg_replace( '/\s+/', ' ', (string) $r[1][0] );
		$edge = (string) $r[2][0];
		$tail = (string) ( $r[4][0] ?? '' );
		$back = (string) ( $r[5][0] ?? '' );
		if ( ! $this->stands( $m, (int) $r[0][1], strlen( $r[0][0] ), ! in_array( $how, array( '', 'of' ), true ) ) ) {
			return false;
		}
		if ( 'upto' === $t['k'] ) {
			return '' === $how . $edge . $tail . $back ? $this->up_to( $t['to'] ) : false;
		}
		if ( 'roll' === $t['k'] ) {
			return '' !== $edge . $tail . $back || in_array( $how, array( 'before', 'prior to', 'older than', 'earlier than', 'until', 'by', 'after' ), true ) ? false : array( $t['from'], $t['to'], $t['in'] );
		}
		$after = in_array( $how, array( 'after', 'newer than', 'later than' ), true );
		$until = in_array( $how, array( 'until', 'through', 'by', 'up to', 'as of' ), true );
		$prior = in_array( $how, array( 'before', 'prior to', 'older than', 'earlier than' ), true );
		if ( ( '' !== $tail && ( $after || $until || $prior ) ) || ( '' !== $back && '' !== $how && ! in_array( $how, array( 'on', 'in', 'from' ), true ) ) || ( 'by' === $how && ! empty( $t['wd'] ) ) ) {
			return false; // "before June 5 and later"; "by Friday" is a day to come
		}
		$open  = '' !== $tail || 'since' === $how || 0 === strpos( $how, 'starting' ) || 0 === strpos( $how, 'beginning' ) || ( 'from' === $how && '' === $back && empty( $t['rel'] ) && ( in_array( $t['k'], array( 'day', 'about' ), true ) || in_array( $edge, array( 'start', 'beginning' ), true ) ) );
		$until = $until || '' !== $back;
		if ( '' !== $edge ) { // the start or the end of it is a day; alone ("at the end of June") it is a part, and nobody knows which
			if ( ! $open && ! $after && ! $until && ! $prior ) {
				return false;
			}
			$d = 'end' === $edge ? $t['to'] : $t['from'];
			$t = array( 'k' => 'day', 'from' => $d, 'to' => $d, 'name' => $this->say( $d ) ) + $t;
		}
		if ( $open ) {
			return $t['from'] > $this->today ? false : array( $t['from'], $this->today, 'since ' . $this->say( $t['from'] ) );
		}
		if ( $after ) {
			$from = $this->shift( $t['to'], '+1 day' );
			return $from > $this->today ? false : array( $from, $this->today, 'after ' . $t['name'] );
		}
		if ( $prior ) {
			return $this->up_to( $this->shift( $t['from'], '-1 day' ) );
		}
		if ( $until ) {
			return $this->up_to( $t['to'] );
		}
		if ( 'about' === $t['k'] ) {
			return false; // "two weeks ago"
		}
		if ( 'week of' === $how ) {
			if ( 'day' !== $t['k'] ) {
				return false;
			}
			$mo = $this->week_of( $t['from'] );
			return $mo > $this->today ? false : array( $mo, min( $this->today, $this->shift( $mo, '+6 days' ) ), 'in the week of ' . $this->say( $mo ) );
		}
		if ( $t['from'] > $this->today ) {
			return false;
		}
		return array( $t['from'], min( $this->today, $t['to'] ), $t['in'] );
	}

	/** Are the words right before and right after the date ones that may stand there, and does nothing else in the text name a time? $word: a "since", an "in", or the like is part of it. */
	private function stands( string $m, int $at, int $len, bool $word ): bool {
		static $before = null, $after = null, $not = null;
		$before = $before ?? array_flip( explode( ' ', self::BEFORE ) );
		$after  = $after ?? array_flip( explode( ' ', self::AFTER ) );
		$not    = $not ?? array_flip( explode( ' ', self::NOT_BEFORE ) );
		if ( preg_match( '/^\s*(?:and|or|to|through|until|[&,\/+-])\s*(?:in\s+)?may\b/', substr( $m, $at + $len ) ) ) {
			return false; // "accepted in April and May have not been billed": the month, or the verb?
		}
		$a = rtrim( substr( $m, 0, $at ), ' -' );
		$z = ltrim( substr( $m, $at + $len ), ' -' );
		if ( preg_match( "/([\\p{L}\\p{N}'«»-]+)$/u", $a, $w ) && ( $word ? isset( $not[ $w[1] ] ) : ! isset( $before[ str_replace( "'", '', $w[1] ) ] ) ) ) {
			return false;
		}
		if ( preg_match( "/^([\\p{L}\\p{N}'«»-]+)(?:\\s+([\\p{L}\\p{N}'«»-]+))?/u", $z, $w ) && ( ! isset( $after[ str_replace( array( "'", '-' ), '', $w[1] ) ] )
			|| ( 'or' === $w[1] && 'may' === ( $w[2] ?? '' ) ) || ( in_array( $w[1], array( 'and', 'or' ), true ) && preg_match( '/^(?:a|last|this|next|later|after|before|beyond|earlier|on|up|onward|since|older|newer|part|half|some|early|late|maybe|\d.*)$/', (string) ( $w[2] ?? '' ) ) ) ) ) {
			return false;
		}
		if ( preg_match( "/^,?\\s*(?:i|we)(?:'d|'m|'ll|\\s+(?:need|want|have\\s+to|must|should|would|will|am|are|meet|plan|got\\s+to|gotta))\\b/u", $z ) && ! preg_match( '/\b(?:accept\w*|approv\w*|signed|estimates?|quotes?|proposals?|invoiced?|billed|unbilled|uninvoiced|won|sold)\b/', $a ) ) {
			return false; // "this week i want to invoice ...": when he does, not when they said yes
		}
		$rest = $a . ' , ' . $z;
		return false === strpos( $this->without_now( $rest ), '«' ) && ! $this->left_over( $rest );
	}

	/** "June 5 to 12", "June 5-12", "the 1st to the 15th of May": both days as signs. Null: a number that makes no such day. */
	private function halves( string $m, string $art, string $to ) {
		if ( preg_match( '/«(\d+)»\s*(' . $to . ')\s*' . $art . '(\d{1,2})(?:st|nd|rd|th)?\b(?!\s*[:%\/])/', $m, $r ) && 'day' === $this->t[ (int) $r[1] ]['k'] && 'and' !== $r[2] || preg_match( '/\bbetween\s+' . $art . '«(\d+)»\s*(and)\s*' . $art . '(\d{1,2})(?:st|nd|rd|th)?\b/', $m, $r ) ) {
			$a = $this->t[ (int) $r[1] ];
			$b = $this->dated( (int) substr( $a['from'], 0, 4 ), (int) substr( $a['from'], 5, 2 ), (int) $r[3], true );
			if ( 'day' !== $a['k'] || 'bad' === $b['k'] || $b['from'] <= $a['from'] ) {
				return null;
			}
			$this->t[] = $b;
			return str_replace( $r[0], ( 0 === strpos( $r[0], 'between' ) ? 'between ' : '' ) . '«' . $r[1] . '» to «' . ( count( $this->t ) - 1 ) . '»', $m );
		}
		if ( preg_match( '/(?<![\d$»])(\d{1,2})(?:st|nd|rd|th)?\s*(' . $to . ')\s*' . $art . '«(\d+)»/', $m, $r ) && 'day' === $this->t[ (int) $r[3] ]['k'] && ( 'and' !== $r[2] || preg_match( '/\bbetween\b/', $m ) ) ) {
			$b = $this->t[ (int) $r[3] ];
			$a = $this->dated( (int) substr( $b['from'], 0, 4 ), (int) substr( $b['from'], 5, 2 ), (int) $r[1], true );
			if ( 'bad' === $a['k'] || $a['from'] >= $b['from'] ) {
				return null;
			}
			$this->t[] = $a;
			return str_replace( $r[0], '«' . ( count( $this->t ) - 1 ) . '» to «' . $r[3] . '»', $m );
		}
		return $m;
	}

	/** "May 5, 6 and 7", "June and July", "this month and last month": one span when they follow each other without a gap. Null: they do not. */
	private function lists( $m, string $art ) {
		if ( null === $m || preg_match( '/\bbetween\b/', $m ) ) {
			return $m;
		}
		$sep = '\s*(?:,\s*(?:and|or|&)?|and|or|&|plus)\s*';
		$big = array( 'week', 'month', 'quarter', 'half', 'year' );
		$m   = (string) preg_replace_callback( '/«(\d+)»\s*\/\s*(?=«(\d+)»)/', function ( $r ) use ( $big ) { return in_array( $this->t[ (int) $r[1] ]['k'], $big, true ) && in_array( $this->t[ (int) $r[2] ]['k'], $big, true ) ? '«' . $r[1] . '» and ' : $r[0]; }, $m ); // june/may
		$no  = '(?!\s*[:%\/]|\s+\p{L}*(?:product|unit|piece|item|job|estimate|more|other|day|week|month|year|customer|invoice|biggest|largest|highest|newest|oldest|latest|best|of\s+them|max|total))';
		if ( preg_match( '/«(\d+)»((?:' . $sep . $art . '\d{1,2}(?:st|nd|rd|th)?\b' . $no . ')+)/u', $m, $r ) && 'day' === $this->t[ (int) $r[1] ]['k'] ) {
			preg_match_all( '/\d+/', $r[2], $d );
			$a = $this->t[ (int) $r[1] ];
			$z = $a['from'];
			foreach ( $d[0] as $k ) {
				$z = $this->shift( $z, '+1 day' );
				if ( (int) $k !== (int) substr( $z, 8, 2 ) || substr( $z, 0, 7 ) !== substr( $a['from'], 0, 7 ) ) {
					return null;
				}
			}
			$this->t[] = $this->span( $a['from'], $z );
			$m = str_replace( $r[0], '«' . ( count( $this->t ) - 1 ) . '»', $m );
		}
		if ( preg_match( '/(?<![\d$»])\b\d{1,2}(?:st|nd|rd|th)?' . $sep . $art . '«(\d+)»/u', $m, $r ) && 'day' === $this->t[ (int) $r[1] ]['k'] && preg_match( '/\d(?:st|nd|rd|th)|\bon\s+(?:the\s+)?\d/', $m ) ) {
			return null; // "the 5th and 12th of June"
		}
		for ( $i = 0; $i < 6 && preg_match( '/«(\d+)»' . $sep . '(?:(?:in|on|from|during)\s+)?' . $art . '«(\d+)»/u', $m, $r ); $i++ ) {
			$a = $this->t[ (int) $r[1] ];
			$b = $this->t[ (int) $r[2] ];
			if ( ! in_array( $a['k'], array( 'day', 'week', 'month', 'quarter', 'half', 'year', 'span' ), true ) || ! in_array( $b['k'], array( 'day', 'week', 'month', 'quarter', 'half', 'year' ), true ) ) {
				break;
			}
			if ( 'span' !== $a['k'] ) {
				list( $a, $b ) = $this->years_agree( $a, $b );
			}
			if ( ! $a ) {
				return null;
			}
			if ( $this->shift( $a['to'], '+1 day' ) !== $b['from'] ) {
				if ( $this->shift( $b['to'], '+1 day' ) !== $a['from'] ) {
					return null;
				}
				list( $a, $b ) = array( $b, $a );
			}
			$this->t[] = $this->span( $a['from'], $b['to'] );
			$m = str_replace( $r[0], '«' . ( count( $this->t ) - 1 ) . '»', $m );
		}
		return $m;
	}

	/** A year said with one date of a range is the other one's too; without any, the second is never before the first. Falses: such a day does not exist. */
	private function years_agree( array $a, array $b ): array {
		if ( 'now' === $b['k'] || ( $a['yr'] && $b['yr'] ) ) {
			return array( $a, $b );
		}
		$move = function ( $t, $y ) { $w = $y - (int) substr( $t['from'], 0, 4 ); if ( ! $t || 0 === $w ) { return $t; }
			if ( ! checkdate( (int) substr( $t['from'], 5, 2 ), (int) substr( $t['from'], 8, 2 ), $y ) ) { return null; } // 29 February
			$t['from'] = sprintf( '%04d%s', $y, substr( $t['from'], 4 ) ); $t['to'] = 'month' === $t['k'] ? gmdate( 'Y-m-t', strtotime( $t['from'] . ' UTC' ) ) : sprintf( '%04d%s', (int) substr( $t['to'], 0, 4 ) + $w, substr( $t['to'], 4 ) ); return $t; };
		if ( $b['yr'] ) {
			$a = $move( $a, (int) substr( $b['from'], 0, 4 ) );
			$a = $a && $a['from'] > $b['to'] ? $move( $a, (int) substr( $b['from'], 0, 4 ) - 1 ) : $a;
		} else {
			$b = $move( $b, (int) substr( $a['from'], 0, 4 ) );
			$b = $b && $b['to'] < $a['from'] ? $move( $b, (int) substr( $a['from'], 0, 4 ) + 1 ) : $b;
		}
		return $a && $b ? array( $a, $b ) : array( false, false );
	}

	/** "today" and "now" say when it is asked ("still not invoiced as of today"), unless the estimates are today's ("accepted today", "from today"). */
	private function without_now( string $m ): string {
		return (string) preg_replace_callback( '/((?:\b(?:accepted|approved|signed|sent|written|wrote|made|created|dated|from|of|since|estimates?|quotes?)\s+)?)((?:\b(?:as\s+of|as\s+at|by|until|through|up\s+to|to|right)\s+)?)«(\d+)»/', function ( $r ) {
			$t = $this->t[ (int) $r[3] ];
			return 'now' !== $t['k'] || ( '' !== $r[1] && '' === $r[2] && empty( $t['soft'] ) ) ? $r[0] : $r[1] . ' ';
		}, $m );
	}

	/** Words for a time that no date was made of: "over the weekend", "a few weeks", "the 5th", "summer", "next month", "until". */
	private function left_over( string $m ): bool {
		$d = '(?:days?|weeks?|months?|quarters?|years?)';
		$o = implode( '|', array_keys( self::ORDINALS ) );
		// a year of ours that nothing says is one ("accepted estimates 2025"), and a day in numbers that nothing says is one ("never invoiced 6-5", "on 6.5")
		if ( preg_match_all( '/(?<![#$\d.,\/-])(?<!\bat )(?<!\bover )(?<!\bunder )(?<!\babout )\b(20\d\d)\b(?![.,\/-]?\d)(?!' . self::STREET . ')(?!\s*(?:\p{L}+\s+)?(?:products?|units?|pieces?|items?|people|series|model|dollars|bucks|feet|ft|sq)\b)/u', $m, $yr ) && array_filter( $yr[1], function ( $x ) { return (int) $x >= 2005 && (int) $x <= (int) substr( $this->today, 0, 4 ) + 1; } ) ) {
			return true;
		}
		if ( preg_match( '/\b(?:in|since|during)\s+20\d\d\b|\b(?:in|since|from|during)\s+(?:1\d|2\d)(?=\s*(?:$|[,.;]|(?:and|but|never|not|that|which)\b))|(?<![\d.\/-])(?:0?[1-9]|1[0-2])-(?:0?[1-9]|[12]\d|3[01])(?![\d\/-])(?=\s*(?:$|[,.;]|(?:and|but|not|never|still|without|with|that|which|or|to|through|until|no|yet)\b|-))|\bon\s+(?:0?[1-9]|[12]\d|3[01])\.(?:0?[1-9]|[12]\d|3[01])\b(?!\s*(?:%|percent|x\b|in\b|inch))/u', $m ) ) {
			return true;
		}
		return (bool) preg_match( '/\b(?:weekends?|weekdays?|(?:mon|tues|wednes|thurs|fri|satur|sun)days|earlier|ago|since|until|tomorrow|fiscal|fy\s?\d*|weeks?\s+\d{1,2}|(?:financial|tax|accounting|school|academic)\s+(?:year|quarter)|lately|recently|all\s+(?:day|week|month|quarter|year)(?!\s+long)'
			. '|(?:' . str_replace( array( 'may|', 'mar|' ), '', implode( '|', array_keys( self::MONTHS ) ) ) . ')'
			. '|(?:\d{1,3}|few|couple(?:\s+of)?|several|recent|these|those|some|many|this|last|past|next|coming|that|same|previous|current|first|second|third|fourth|final|other|whole)\s+(?:\p{L}+\s+)?' . $d
			. '|' . $d . '\s+(?:of|before|after|end|ending|starting|back)|(?:early|late|mid|middle|half|beginning|start|end)\s+(?:(?:in|of|the|this|last|that)\s+){0,3}' . $d
			. '|(?:last|past|previous)\s+(?:\p{L}+[\s-]+){1,3}' . $d
			. '|(?:for|in|during)\s+the\s+' . $d
			. '|(?:last|past|previous)\s+\d{1,3}(?!\s*(?:\p{L}+\s+)?(?:estimates?|jobs?|quotes?|ones|accepted|approved|customers?))'
			. '|(?:on|since|from|before|after|by|between|and)\s+the\s+(?:' . $o . ')(?!\s+(?:\p{L}+\s+)?(?:floor|story|estimate|quote|visit|job|customer|time|one|call|crew|party)s?\b)'
			. '|\d{1,2}(?:st|nd|rd|th)|christmas|thanksgiving|easter|halloween|new\s+year|(?:labor|memorial|veterans|presidents|mother\'?s|father\'?s|independence|valentine\'?s?)\s+day|(?:the|over|during|since|before|after)\s+holidays?|holidays'
			. '|(?:in|since|during|before|after|last|this|the|of|for|by|from|next|early|late)\s+(?:spring|summer|fall|autumn|winter)'
			. '|(?:en|de|desde|hasta|del)\s+(?:enero|febrero|marzo|abril|mayo|junio|julio|agosto|sept?iembre|octubre|noviembre|diciembre)|(?:este|esta|mes|semana|a\x{f1}o)\s+(?:mes|semana|a\x{f1}o|pasad[oa])|ayer|hoy)\b'
			. '|\b(?:in|on|since|from|to|before|after|by|between)\s+\d{1,2}[\/-]\d{1,2}\b/u', $m );
	}

	/* ── days ── */

	private function up_to( string $d ) {
		$d = min( $d, $this->today );
		return array( $this->back( $d ), $d, 'in the ' . self::BACK . ' months up to ' . $this->say( $d ) );
	}

	/** BACK months before a day; never a day that month does not have (31 December: 30 June). */
	private function back( string $d ): string {
		$k = (int) substr( $d, 0, 4 ) * 12 + (int) substr( $d, 5, 2 ) - 1 - self::BACK;
		$f = sprintf( '%04d-%02d', intdiv( $k, 12 ), $k % 12 + 1 );
		return $f . sprintf( '-%02d', min( (int) substr( $d, 8, 2 ), (int) gmdate( 't', strtotime( $f . '-01 UTC' ) ) ) );
	}

	private function shift( string $d, string $by ): string {
		return gmdate( 'Y-m-d', strtotime( $d . ' 12:00:00 UTC ' . $by ) );
	}

	/** "Jun 5, 2026", or "5 Jun 2026" for a business that writes the day first. */
	private function say( string $d ): string {
		return gmdate( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y', strtotime( $d . ' 12:00:00 UTC' ) );
	}

	private static function count_of( $x ): int {
		return max( 1, ctype_digit( (string) $x ) ? (int) $x : (int) ( self::NUMBERS[ (string) $x ] ?? 1 ) );
	}

	/** So many days, weeks, months, or years before today; a month ago is never a day that month does not have (31 May: 28 February). */
	private function ago( $n, $unit ): string {
		$n = self::count_of( $n );
		$u = rtrim( (string) $unit, 's' );
		if ( 'day' === $u || 'week' === $u ) {
			return $this->shift( $this->today, '-' . $n . ' ' . $u . 's' );
		}
		$k = (int) substr( $this->today, 0, 4 ) * 12 + (int) substr( $this->today, 5, 2 ) - 1 - $n * ( 'year' === $u ? 12 : 1 );
		$f = sprintf( '%04d-%02d', intdiv( $k, 12 ), $k % 12 + 1 );
		return $f . sprintf( '-%02d', min( (int) substr( $this->today, 8, 2 ), (int) gmdate( 't', strtotime( $f . '-01 UTC' ) ) ) );
	}

	private function one_day( string $d ): array {
		return array( 'k' => 'day', 'from' => $d, 'to' => $d, 'yr' => true, 'in' => 'on ' . $this->say( $d ), 'name' => $this->say( $d ) );
	}

	private function span( string $from, string $to ): array {
		$end = min( $to, $this->today );
		return array( 'k' => 'span', 'from' => $from, 'to' => $to, 'yr' => true, 'in' => 'from ' . $this->say( $from ) . ' to ' . $this->say( $end ), 'name' => $this->say( $end ) );
	}

	/** The year that is said with a date: 2025, '25, "last year", or none (0). */
	private function year_of( string $x ): int {
		$ty = (int) substr( $this->today, 0, 4 );
		return ctype_digit( $x ) ? (int) $x : ( 0 === strpos( $x, "'" ) ? 2000 + (int) substr( $x, 1 ) : ( 0 === strpos( $x, 'last' ) ? $ty - 1 : ( 0 === strpos( $x, 'this' ) ? $ty : 0 ) ) );
	}

	/**
	 * A date in figures, in the order the business writes its own; where that says neither, only one with a single reading
	 * (25/5). Nobody writes the month first with points ("5.6.2026").
	 */
	private function in_figures( int $a, string $sep, int $b, string $year = '' ): array {
		$own   = 'j' === $this->own['order'] ? 'j' : ( 'n' === $this->own['order'] && '.' !== $sep ? 'n' : '' );
		$order = $a === $b || $a > 12 ? 'j' : ( $b > 12 ? 'n' : $own );
		if ( '' === $order || ( 2 === strlen( $year ) && ! in_array( $this->own['order'], array( 'n', 'j' ), true ) ) ) {
			return array( 'k' => 'bad' ); // ("25/05/26" for one who writes the year first)
		}
		if ( $a !== $b ) {
			$this->ways[ $order ] = true;
		}
		$y = '' === $year ? 0 : (int) ( 2 === strlen( $year ) ? '20' . $year : $year );
		return 'j' === $order ? $this->dated( $y, $b, $a, $y > 0 ) : $this->dated( $y, $a, $b, $y > 0 );
	}

	/** A day; without a year the latest one that is not after today. */
	private function dated( int $y, int $mo, int $d, bool $yr ): array {
		if ( $mo < 1 || $mo > 12 || $d < 1 || ! checkdate( $mo, $d, $yr ? $y : 2024 ) ) {
			return array( 'k' => 'bad' );
		}
		if ( ! $yr ) {
			$y = (int) substr( $this->today, 0, 4 );
			while ( ! checkdate( $mo, $d, $y ) || sprintf( '%04d-%02d-%02d', $y, $mo, $d ) > $this->today ) {
				$y--; // (29 February: the last one there was)
			}
		}
		return array( 'yr' => $yr ) + $this->one_day( sprintf( '%04d-%02d-%02d', $y, $mo, $d ) );
	}

	/** A month; without a year the latest one that has begun. */
	private function month( int $mo, int $y ): array {
		$yr = $y > 0;
		$y  = $yr ? $y : (int) substr( $this->today, 0, 4 ) - ( $mo > (int) substr( $this->today, 5, 2 ) ? 1 : 0 );
		$f  = sprintf( '%04d-%02d-01', $y, $mo );
		$n  = gmdate( 'F Y', strtotime( $f . ' UTC' ) );
		return array( 'k' => 'month', 'from' => $f, 'to' => gmdate( 'Y-m-t', strtotime( $f . ' UTC' ) ), 'yr' => $yr, 'in' => 'in ' . $n, 'name' => $n );
	}

	/** "last June": the latest one that is over; "this June": this year's; "next June": nobody's estimates. */
	private function month_by_word( string $word, int $mo ): array {
		$y = (int) substr( $this->today, 0, 4 );
		if ( 'next' === $word ) {
			return array( 'k' => 'bad' );
		}
		return $this->month( $mo, 'this' === $word ? $y : $y - ( $mo >= (int) substr( $this->today, 5, 2 ) ? 1 : 0 ) );
	}

	/** A quarter; without a year the latest one that has begun. */
	private function quarter( int $q, string $year ): array {
		$y = $this->year_of( $year );
		$y = $y > 0 ? $y : (int) substr( $this->today, 0, 4 ) - ( 3 * $q - 2 > (int) substr( $this->today, 5, 2 ) ? 1 : 0 );
		$f = sprintf( '%04d-%02d-01', $y, 3 * $q - 2 );
		$e = gmdate( 'Y-m-t', strtotime( sprintf( '%04d-%02d-01', $y, 3 * $q ) . ' UTC' ) );
		return array( 'k' => 'quarter', 'from' => $f, 'to' => $e, 'yr' => '' !== $year, 'in' => 'in Q' . $q . ' ' . $y . ( $f <= $this->today && $e >= $this->today ? ' so far' : '' ), 'name' => 'Q' . $q . ' ' . $y );
	}

	/** The first or the second half of a year; without a year the latest one that has begun. */
	private function half( int $h, string $year ): array {
		$y = $this->year_of( $year );
		$y = $y > 0 ? $y : (int) substr( $this->today, 0, 4 ) - ( 2 === $h && (int) substr( $this->today, 5, 2 ) < 7 ? 1 : 0 );
		return array( 'k' => 'half', 'yr' => '' !== $year ) + $this->span( $y . ( 1 === $h ? '-01-01' : '-07-01' ), $y . ( 1 === $h ? '-06-30' : '-12-31' ) );
	}

	/** The first day of the week that a day is in, as the business begins its weeks. */
	private function week_of( string $d ): string {
		return $this->shift( $d, '-' . ( ( (int) gmdate( 'N', strtotime( $d . ' UTC' ) ) - (int) $this->own['week'] + 7 ) % 7 ) . ' days' );
	}

	private static function weekday( string $d ): string {
		return gmdate( 'l', strtotime( $d . ' UTC' ) );
	}

	/** This ($back 0) or the last ($back 1) week, month, quarter, or year. */
	private function relative( int $back, string $unit ): array {
		$y  = (int) substr( $this->today, 0, 4 );
		$mo = (int) substr( $this->today, 5, 2 );
		if ( 'week' === $unit ) {
			$f = $this->shift( $this->week_of( $this->today ), '-' . ( 7 * $back ) . ' days' );
			$e = $this->shift( $f, '+6 days' );
			return array( 'k' => 'week', 'from' => $f, 'to' => $e, 'yr' => true, 'in' => $back ? 'last week (' . self::weekday( $f ) . ' to ' . self::weekday( $e ) . ')' : 'this week (from ' . self::weekday( $f ) . ')', 'name' => $back ? 'last week' : 'this week' );
		}
		if ( 'quarter' === $unit ) {
			$n = intdiv( $mo - 1, 3 ) + 1 - $back;
			return $this->quarter( $n < 1 ? 4 : $n, (string) ( $n < 1 ? $y - 1 : $y ) );
		}
		if ( 'year' === $unit ) {
			return array( 'k' => 'year', 'from' => ( $y - $back ) . '-01-01', 'to' => ( $y - $back ) . '-12-31', 'yr' => true, 'in' => $back ? 'in ' . ( $y - 1 ) : 'this year', 'name' => (string) ( $y - $back ) );
		}
		$t = $this->month( $mo - $back < 1 ? 12 : $mo - $back, $mo - $back < 1 ? $y - 1 : $y );
		return array( 'in' => $back ? $t['in'] : 'this month' ) + $t;
	}
}
