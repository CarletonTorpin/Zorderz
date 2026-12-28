<?php
/**
 * ZNOTE_Names - whose job a reminder's words name: a customer, a street, or nobody.
 *
 * A reminder that names a job must never land on another one, so every way of saying a customer counts: two letters ("the
 * Wu job"), any alphabet, two people, a title or a family, a name with no "job" behind it ("everyone at Rivera's to ..."),
 * a house number and one word. What only says what a job is like ("the next job", "the small job", "today's install") names
 * nobody. In between lie words that may be either. They are never taken for certain; ZNOTE_Remind asks:
 *
 *   weak    an everyday word written with a capital: "the Small job" may be somebody's name
 *   low     nothing says that it is a name: it has no capital ("the brown house"), or the whole sentence is in capitals
 *   maybe   nobody's, unless a job of theirs is called so: what the business sells, and places anybody goes
 *
 * More ways to mean another job than the one where somebody stands:
 *   elsewhere()         another job in plain words, where a place is said: "the next job", "tomorrow's job"
 *   tells_of_another()  the same in what a whole sentence tells: "our next stop needs the long ladder"
 *   number_in()         a job, an invoice, an estimate, or an order by its number
 *   people_in()         a customer in the middle of a sentence: "load the doors for Mrs. Rivera", "Rivera's gate code changed"
 *
 * WHOSE WORDS. English words that any trade shares are here. The business's own come from its settings: its trade's words
 * for things (ZDZ_Ask_Phrases), the names in its catalog, its Price Book, and its lists (ZDZ_Outside_Ai), the words its
 * visits or jobs go by after a name ("the Rivera walkthrough": catalog.yml vocabulary.visit_words), its towns, and the
 * shops its people go to (ZNOTE_Pack). Whether an everyday word is somebody's surname too is asked of ZDZ_Plain_Words.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Names {

	/** Nobody's name, however it is written. */
	const NEVER = 'my|our|your|his|her|their|this|that|these|those|the|a|an|next|last|same|other|whole|both|each|every|any|all|some|another'
		. '|today|tomorrow|tonight|yesterday|monday|tuesday|wednesday|thursday|friday|saturday|sunday|mon|tues?|weds?|thu|thurs?|fri|sat|sun'
		. '|week|weekend|month|morning|afternoon|evening|night|noon|it|there|here|home|everyone|everybody|us|me|we|you|he|she|they|him|them'
		. '|jobs?|projects?|am|pm|tv|ac|hr|hoa|ok|so|up|no|go|do|is|be|as|if';

	/** What a job is like, where on a building it is, and whose house in general: a name only when it has a capital, and then it is asked about. */
	const PLAIN = 'new|old|first|second|third|big|small|little|large|long|short|early|late|right|left|wrong|correct|main|best|worst|good|bad|easy|hard|quick|rush'
		. '|current|previous|one|two|three|custom|standard|security|warranty|service|repairs?|callback|measure|measurements?|estimate|quote|paint|painting'
		. '|install|installs|installation|finish|finished|unfinished|completed|done|started|scheduled|upcoming|following|nearby|empty|vacant|double|single|story|storey|rough'
		. '|front|back|side|corner|end|top|bottom|upstairs|downstairs|inside|outside|indoors|outdoors|guest|beach|vacation|rental|model'
		. '|kitchen|bathroom|bedroom|office|hallway|stairs|landing|floors?|ground|ceiling|doors?|windows?|walls?|basement|cellar|attic|loft|roof|garage|barn|shed|porch'
		. '|patio|balcony|courtyard|deck|garden|yard|pool|driveway|fence|gate'
		. '|neighbou?rs?|clients?|customers?|homeowners?|owners?|tenants?|landlord|builder|contractor|manager|property|apartment|condo'
		. '|house|place|site|street|road|store|shop|depot|supplier|warehouse|work|lunch|team|crew';

	/** Places anybody goes, errands, and days people keep: a name only when a job is called so ("at Unit 4", "at the church"). */
	const ERRANDS = 'unit|suite|apt|apartment|building|bldg|highway|hwy|freeway|motorway|insurance|restaurant|hotel|military|bank|airport|hospital|clinic|pharmacy'
		. '|doctor|dentist|church|school|library|gym|post office|lunchtime|christmas|xmas|thanksgiving|easter|halloween|hanukkah|diwali|ramadan|eid|passover|juneteenth';

	/** What is said after "on", "at", or "for" that is no place of a customer's ("everyone on duty", "at lunch", "for now"). */
	const NO_PLACE = 'duty|call|break|way|trucks?|van|ladder|clock|phone|board|time|least|once|real|sure|now|later|again|please|breakfast|lunch|dinner|meeting|route'
		. '|list|schedule|calendar|radio|sharp|exactly|about|around|o\'?clock|minutes?|mins?|hours?|hrs?|days?|people|guys|men|or|and|to|zoom|teams|slack|whatsapp|text|email|coffee'
		. '|gas|parking|pick|pickup|delivery|loading|water|tools|materials|safety|training|standby|shift|arrival';

	/** A name never starts with a verb: "go to fix Rivera's house" names Rivera, not "fix Rivera". */
	const VERBS = 'fix|call|bring|check|go|take|get|grab|pick|drop|send|order|measure|install|clean|look|ask|tell|see|visit|stop|swing|head|drive|return|finish|start|use|move'
		. '|swap|replace|repair|text|email|meet|leave|put|set|show|seal|paint|cut';

	/** Behind the first name of one of us these are no place of a customer's: "everyone on Alex's crew", "at Alex's truck". */
	const OF_OURS = 'crew|team|guys|trucks?|van';

	/** Months, which have a capital and are nobody. */
	const MONTHS = 'january|february|march|april|may|june|july|august|september|october|november|december';

	/** How many people of one sentence are looked up. */
	const PEOPLE = 5;

	/** Joining words: a name never runs across one, so "bring the screws to the Rivera job" is never a job called "screws to the Rivera". */
	const JOINERS = 'the|to|at|for|on|with|of|a|an|my|our|in|from|by|or';

	/** The paper and the work that go by a number. */
	const NUMBERED = 'work order|purchase order|re-?order|job sheet|job card|job|project|invoice|estimate|order|quote|bid|case|ticket|account|contract|claim|permit|service call|inv|est|wo|po|acct';

	/** What work is done on: a job, where another one than here is said ("the next kitchen", "the Rivera garage is open"). */
	const WORKED_ON = 'kitchens?|bath(?:room)?s?|garages?|yards?|gardens?|roofs?|decks?|pools?|driveways?|basements?|offices?|stores?|shops?|clinics?|church|school|restaurants?|hotel|buildings?|warehouse|signs?|places?|houses?|homes?|propert(?:y|ies)|apartments?|condos?|flats?|units?|porch|patio|fence|exterior|interior|remodel|addition|move|estate';

	/** Who may be a customer though no name is said: "the school wants us out by two". Not one's own shop or supplier, nor a room of a house. */
	const ESTABLISHMENTS = 'cafe|café|bistro|pizzeria|deli|grocery|supermarket|chapel|kindergarten|university|convention center|stadium|arena|restaurant|bakery|bookstore|drugstore|florist|butcher|car wash|gas station|fairgrounds?|playground|airport|campground|cemetery|funeral home|(?:senior|community|rec|day ?care) center|town hall|fair|diner|brewery|winery|school|preschool|daycare|college|church|temple|mosque|synagogue|parish|hotel|motel|hospital|clinic|dentist|pharmacy|salon|barber|museum|cinema|bank|dry cleaners?|laundromat|courthouse|city hall|fire station|police station|nursing home|golf course|bowling alley|(?:park|school|water|fire) district|school board|city council|skating rink|dealership|mall|plaza|high.?rise|tower';

	/** The same behind a name ("the Rotary club"): alone these may be a thing or a room. */
	const NAMED_PLACES = 'club|bar|pub|inn|spa|gym|studio|library|gallery|theater|theatre|center|centre|lodge|marina|farm|ranch|factory|laundry|laundromat|condos?|condominiums?|apartments|complex|association|hoa|storefront|office park';

	/** Makes and kinds of things that have a capital and are nobody ("the French doors", "the Phillips screws"). A customer called so is still found. */
	const MAKES = 'french|dutch|english|german|swiss|italian|spanish|japanese|chinese|mexican|canadian|persian|roman|victorian|tudor|phillips|allen|torx|robertson'
		. '|milwaukee|makita|dewalt|bosch|hilti|ryobi|festool|dremel|stanley|sawzall|kohler|moen|delta|andersen|pella|marvin|ikea|maytag|honda|toyota|ford|kia|subaru|kubota|ryder|penske|uhaul'
		. '|sharpie|wi-?fi|romex|bluetooth|teflon|velcro|plexiglas|plexiglass|formica|corian|trex|sheetrock|tyvek|bondo|loctite|youtube|sonos|shopvac|grainger|ferguson|lowes|craigslist|instagram|gmail|excel';

	/** What only a person does, or is told of one; the second list also fits a thing ("the gate is open"). */
	const PERSON_DID = 'wants?|called|calls|says|said|asked|asks|emailed|texted|wrote|paid|pays|approved|cancell?ed|likes?|hates?|picked|picks|chose|decided|agreed|refused|complained|complains|insists|requested|confirmed|prefers?|thinks?|bought|tips|gave|gives|told|tells|sent|sends|lets?|hired|booked|expects?|allows?|requires?|offered|promised|left|takes?|took|hopes?|pays?';
	const HAPPENED   = 'is|was|has|had|needs?|needed|will|won\'t|moved|changed|gets?|got|isn\'t|doesn\'t|can|can\'t|would|lives?|starts?|closes?|opens?|owes?|still|never|always|only|already|may|might|should|must|are|were|have|do(?:es)?|did|goes|comes?';

	/** What one does with a person on a visit ("next time I see Mrs. Rivera"). */
	const SEE = '(?:see|meet with|meet|visit|call|phone|run into|talk to|speak to|speak with|talk with|with|in|inside)';

	/** "Mrs.", "Mr. and Mrs.": what stands behind it is a name, however it is written. protect() has joined two of them. */
	const TITLE = '(?:(?:mr|mrs|ms|mx|miss|mister|dr|doctor|prof|professor|rev|reverend|se[nñ]ora?)[.\x{2024}]?(?:_and_|_n_| and | & | )(?=\S))+';

	/** A house number. */
	const NUMBER = '\d{1,6}[a-z]?';

	/** One word of a name, in any alphabet. */
	const WORD = '\p{L}[\w.\x{2024}\p{M}\'\-]*';

	/** The same with a capital first; an alphabet that has none counts as written with one. */
	const CAPITAL = '(?-i:[\p{Lu}\p{Lt}\p{Lo}])[\w.\x{2024}\p{M}\'\-]*';

	/** Do capital letters say nothing in this sentence (sentence() looks)? */
	private static $shout = false;

	/** @var array<string,string> the business's words as patterns, read once for each sentence */
	private static $words = array();

	private static function re( string $src ): string {
		return '~(*UCP)' . $src . '~iu';
	}

	/** Is $w, whole, one of these words? */
	private static function is( string $words, string $w ): bool {
		return 1 === preg_match( self::re( '^(?:' . $words . ')(?:\'s?)?$' ), $w );
	}

	/* ------------------------------------------------------------------------------------------- the business's own words */

	/** The words a job goes by after its customer's name; the business's own are one word each. */
	private static function own_job_words(): string {
		if ( isset( self::$words['jobs'] ) ) {
			return self::$words['jobs'];
		}
		$out = array();
		foreach ( class_exists( 'ZDZ_Outside_Ai' ) ? array_keys( ZDZ_Outside_Ai::visits() ) : array() as $w ) {
			if ( preg_match( '/\A[a-z]{3,30}\z/', (string) $w ) ) {
				$out[] = $w . ( 's' === substr( $w, -1 ) ? '' : 's?' );
			}
		}
		return self::$words['jobs'] = implode( '|', $out );
	}

	/** The words a job is called by where nothing else is said ("everyone on this job"), for the openings; the page reads them too. */
	public static function job_words(): string {
		$own = self::own_job_words();
		return 'job|project|house|site|install' . ( '' !== $own ? '|' . $own : '' );
	}

	/**
	 * What stands behind a name: "job", "house", "install", or the business's own word for it. "Place", "home", "site", and
	 * "property" inside a longer name end nothing ("the Rivera Property Management job", "the Rivera Place HOA job").
	 */
	public static function thing(): string {
		$own  = self::own_job_words();
		$day  = '(?:mon|tues|wednes|thurs|fri|satur|sun)day|today|tomorrow|tonight|next|this';
		$goes = '(?! (?:management|managers?|mgmt|hoa)\b)(?!(?: (?!(?:' . $day . ')\b)' . self::CAPITAL . '){1,3} (?:jobs?|projects?|house|install|installation)\b)';
		return '(?:job ?sites?|jobs?|projects?|house|install|installation' . ( '' !== $own ? '|' . $own : '' ) . '|(?:place|site|home|property)' . $goes . ')';
	}

	/** Places people go that are never a job, with the business's own from ZNOTE_Pack. */
	public static function places(): string {
		$own = array_map( static function ( $w ) { return (string) preg_replace( "/'s$/", "(?:'s)?", $w ); }, ZNOTE_Pack::words( 'places' ) );
		return ( $own ? implode( '|', $own ) . '|' : '' ) . 'store|shop|office|yard|depot|supplier|warehouse';
	}

	/** The trade's words for things ("boiler", "radiator"), as alternatives; '' for none. */
	private static function trade(): string {
		if ( ! isset( self::$words['trade'] ) ) {
			self::$words['trade'] = class_exists( 'ZDZ_Ask_Phrases' ) && method_exists( 'ZDZ_Ask_Phrases', 'trade_alt' ) ? ZDZ_Ask_Phrases::trade_alt() : '';
		}
		return self::$words['trade'];
	}

	/** An everyday word that says no name by itself. */
	private static function is_plain( string $w ): bool {
		$trade = self::trade();
		return self::is( self::NEVER . '|' . self::PLAIN . ( '' !== $trade ? '|' . $trade : '' ), $w );
	}

	/** A word as the lists hold it: small letters, no accents. */
	public static function key( string $w ): string {
		return class_exists( 'ZDZ_Private' ) ? (string) ZDZ_Private::norm( $w ) : mb_strtolower( trim( $w ) );
	}

	/** Only words: each in the lists of everyday words, and one at least nobody's surname ("water heater"). Without those lists, none are. */
	private static function only_words( string $n ): bool {
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! method_exists( 'ZDZ_Plain_Words', 'only_a_word' ) ) {
			return false;
		}
		$one = false;
		foreach ( preg_split( '/[\s\-]+/u', $n, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$k = self::key( $w );
			if ( ! ZDZ_Plain_Words::is_listed( $k ) ) {
				return false;
			}
			$one = $one || ZDZ_Plain_Words::only_a_word( $k );
		}
		return $one;
	}

	/** An everyday word, whatever else it may be. Without the lists, none is known. */
	private static function is_listed( string $w ): bool {
		return class_exists( 'ZDZ_Plain_Words' ) && ZDZ_Plain_Words::is_listed( self::key( $w ) );
	}

	/** A name many people have. Without the lists, any word may be one. */
	private static function is_a_name( string $w ): bool {
		return ! class_exists( 'ZDZ_Plain_Words' ) || ! method_exists( 'ZDZ_Plain_Words', 'is_a_name' ) || ZDZ_Plain_Words::is_a_name( self::key( $w ) );
	}

	/**
	 * A town the business works in: known without a capital, and where "in" says a place ("everyone in Springfield"). One
	 * that is an everyday word too ("Reading") needs its capital.
	 */
	private static function is_town( string $n ): bool {
		$k = self::key( $n );
		return '' !== $k && class_exists( 'ZDZ_Outside_Ai' ) && isset( ZDZ_Outside_Ai::towns()[ $k ] )
			&& ( ( ! self::$shout && preg_match( '/\p{Lu}/u', $n ) ) || ! class_exists( 'ZDZ_Plain_Words' ) || ! ZDZ_Plain_Words::is_listed( $k ) );
	}

	/** Does this word name nobody here: an everyday word, or one of what the business sells? One that is a surname too may ("Brown"). */
	private static function is_ours( string $w ): bool {
		if ( 1 === preg_match( '/^(?:[\d#&.\-]+|\p{Lu}\.?)$/u', $w ) || self::is_plain( $w ) || self::is( self::ERRANDS, $w ) ) {   // "Unit 4", "Building C"
			return true;
		}
		$sold = class_exists( 'ZDZ_Outside_Ai' ) ? ZDZ_Outside_Ai::trade() : array();
		return isset( $sold[ self::key( $w ) ] ) && ! self::is_a_name( $w );
	}

	/** These words without the ones in front that name nobody, places anybody goes among them; '' when nothing is left. */
	private static function after_ours( string $n ): string {
		$errand = '^(?:' . self::ERRANDS . '|' . self::places() . ')(?:\'s)?(?= |$)';
		while ( '' !== $n ) {
			$next = trim( (string) preg_replace( self::re( $errand ), '', $n, 1, $cut ) );
			if ( 0 === $cut ) {
				$w = (string) strtok( $n, ' ' );
				if ( ! self::is_ours( $w ) ) {
					return $n;
				}
				$next = trim( substr( $n, strlen( $w ) ) );
			}
			$n = $next;
		}
		return '';
	}

	/** The customer in "Rivera boiler" and "kitchen Rivera": the words left without ours at both ends; '' when that is nobody, or a street. */
	private static function core( string $name ): string {
		$n = preg_match( '/^\d/', $name ) || preg_match( self::re( ' (?:' . self::street_ends() . ')$' ), $name ) ? '' : self::after_ours( $name );
		while ( preg_match( '/^(\S.*) (\S+)$/u', $n, $m ) && self::is_ours( $m[2] ) ) {
			$n = $m[1];
		}
		return $n;
	}

	/* ------------------------------------------------------------------------------------------- one name */

	/** The sentence these names are in: in capitals from end to end, or Written Like This, a capital letter says nothing. */
	public static function sentence( string $t ): void {
		self::$words = array();
		self::$shout = ! preg_match( '/\p{Ll}/u', $t )
			|| ( preg_match_all( '/\p{L}+/u', $t ) > 5 && ! preg_match( '/(?<![\p{L}\p{M}\p{N}\'])\p{Ll}/u', $t ) );
	}

	/** Does a capital letter say something in this sentence? */
	public static function capitals_count(): bool {
		return ! self::$shout;
	}

	/** One or more words of a name, each with a capital: "Alex Rivera", "Rivera & Carter". */
	public static function capitals( int $more = 3 ): string {
		return self::CAPITAL . '(?: (?:[&+] )?' . self::CAPITAL . '){0,' . $more . '}';
	}

	/**
	 * What must not end a sentence or part a name: the full stop of a title, and the "and" between two titles or two names
	 * ("Alex and Sam Rivera"). plain() puts them back.
	 */
	public static function protect( string $s ): string {
		$title = '(?:mr|mrs|ms|mx|dr|prof|rev)';
		$s     = (string) preg_replace( self::re( '\b(' . $title . '|st)\.(?=\s(?:\p{L}|&))' ), "$1\u{2024}", $s );
		$s     = (string) preg_replace(
			array( self::re( '\b(' . $title . '\x{2024}?) and (?=' . $title . '\b)' ), self::re( '\b(' . $title . '\x{2024}?) & (?=' . $title . '\b)' ) ),
			array( '$1_and_', '$1_n_' ),
			$s
		);
		$name = '(?!(?:' . self::NEVER . ')\b)' . self::CAPITAL;
		return self::$shout ? $s : (string) preg_replace( self::re( '(?<=\s|^)(' . $name . ') and (?=' . $name . ')' ), '$1_and_', $s );
	}

	/** Words that went through protect(), as they were said. */
	public static function plain( string $s ): string {
		return str_replace( array( "\u{2024}", '_and_', '_n_' ), array( '.', ' and ', ' & ' ), $s );
	}

	/** The name alone, as Jobs looks for one: no title in front, no "'s", "family", or "residence" behind. */
	private static function bare( string $n ): string {
		$n = trim( (string) preg_replace( '/\'s?$/iu', '', trim( $n ) ) );
		$n = (string) preg_replace( self::re( '^' . self::TITLE ), '', $n );
		$n = (string) preg_replace( '/(?<=\S)\s+(?:family|residence)(?:\'s)?$/iu', '', $n );
		return self::plain( trim( (string) preg_replace( '/\'s?$/iu', '', $n ) ) );
	}

	/** Two letters, or one where one letter is a word. */
	private static function has_letters( string $n ): bool {
		return 1 === preg_match( '/\p{L}\p{M}*\p{L}|\p{Lo}/u', $n );
	}

	/** Does this say a name, for all these lists can tell? */
	private static function says_a_name( string $n ): bool {
		$first = (string) strtok( $n, ' ' );
		return self::has_letters( $n ) && ! self::is_plain( $n ) && ! self::is_plain( $first ) && ! self::is( self::VERBS, $first );
	}

	/**
	 * The name in these words: [ name, low, maybe ], or null. Everyday words in front of one are passed over ("the old Rivera
	 * house").
	 *
	 * @param bool $job    Is it said with "job" or "project" behind it?
	 * @param bool $titled Is there a title in front?
	 */
	public static function name_in( string $n, bool $job = false, bool $titled = false ): ?array {
		if ( $titled && self::has_letters( $n ) ) {
			return array( 'name' => $n, 'low' => false, 'maybe' => false );
		}
		$cut = false;
		while ( ! self::says_a_name( $n ) && preg_match( '/^(\S+)\s+(\S.*)$/u', $n, $w ) && self::is_plain( $w[1] ) ) {
			$n   = $w[2];
			$cut = true;
			if ( preg_match( self::re( '^' . self::TITLE ), $n ) ) {
				return self::name_in( self::bare( $n ), $job, true );   // "the old Mrs. Rivera house"
			}
		}
		if ( ! self::says_a_name( $n ) ) {
			return null;
		}
		$ours = '' === self::after_ours( $n );
		$low  = ( self::$shout || ! preg_match( '/[\p{Lu}\p{Lt}\p{Lo}]/u', $n ) ) && ! self::is_town( $n );
		return array( 'name' => $n, 'low' => $low || $ours, 'maybe' => $ours || ( $low && ! self::is_surname( $n ) && ( $cut || ! $job || self::only_words( $n ) ) ) );
	}

	/** Is this a house number and a street, or its first word: "1001 Example Lane", "9 Cedar"; not "2 car garage", "4 boilers", "8 sharp"? */
	public static function is_street( string $n ): bool {
		if ( ! preg_match( self::re( '^' . self::NUMBER . ' ((\p{L}[\w.\p{M}\'\-]*)(?: \p{L}[\w.\'\-]*){0,4})$' ), $n, $m ) ) {
			return false;
		}
		return 1 === preg_match( self::re( ' (?:' . self::street_ends() . ')\.?$' ), $n )
			|| ( ! self::is_ours( $m[2] ) && ! self::is( self::NO_PLACE, $m[2] ) && ( preg_match( '/[\p{Lu}\p{Lt}\p{Lo}]/u', $m[1] ) || ! self::only_words( $m[1] ) ) );
	}

	/** Is this no place of a customer's, though it is said like one ("on duty", "on Safety Training")? "Van Example" is a name. */
	private static function is_no_place( array $x ): bool {
		$words = explode( ' ', $x['name'] );
		if ( ! self::is( self::NO_PLACE, array_shift( $words ) ) ) {
			return false;
		}
		return $x['low'] || ! array_filter( $words, static function ( $w ) { return ! self::is_ours( $w ) && ! self::is( self::NO_PLACE, $w ); } );
	}

	/** A row find_job() and place_said() answer with. */
	public static function row( string $name, string $m, array $more = array() ): array {
		return $more + array( 'name' => $name, 'm' => $m, 'weak' => false, 'low' => false, 'maybe' => false );
	}

	/** Is this certainly a name? */
	public static function sure( ?array $job ): bool {
		return null !== $job && ! $job['weak'] && ! $job['low'] && ! $job['maybe'];
	}

	/* ------------------------------------------------------------------------------------------- in a sentence */

	/** The ends of street names, with the region's own. */
	private static function street_ends(): string {
		$ends = 'st|street|rd|road|ave|avenue|ln|lane|dr|drive|ct|court|way|pl|place|blvd|boulevard|cir|circle|ter|terrace|trl|trail|hwy|highway|pkwy|parkway|loop|row|run|close|crescent|square|sq|cres';
		$more = class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'street_end_words' ) ? ZDZ_Sealed::street_end_words() : array();
		foreach ( $more as $w ) {
			$ends .= '|' . preg_quote( (string) $w, '~' );
		}
		return $ends;
	}

	/**
	 * A job named with "job", "house", or a street's whole name: [ name => the name or street, m => the words that say it,
	 * weak, low, maybe ], or null. The first certain name wins; else the first that may be one.
	 */
	public static function find_job( string $s ): ?array {
		$thing = self::thing();
		$wd    = '(?!(?:' . self::JOINERS . '|and|about)\b)' . self::WORD;
		$nm    = '((?:\d{1,2}(?:st|nd|rd|th) )?(?:' . self::NUMBER . ' )?' . $wd . '(?:(?: and | & | \+ | )' . $wd . '){0,4}?)';   // "the 2nd Rivera job" is a count, not a day
		$room  = '\bthe ' . $nm . '(?:\'s)? (?:' . self::WORKED_ON . ')(?=\s*(?:$|[,.;:!?]|(?:' . self::JOINERS . '|and|so|today|tomorrow|tonight|this|next|first|after|before|until|when|' . self::HAPPENED . '|' . self::PERSON_DID . ')\b))';
		$small = '^\W*(' . $wd . '(?: ' . $wd . '){0,2}?)(?:\'s)? ' . $thing . '\b';   // at the start, in small letters: "stone job 7am tomorrow"
		$pats  = array(
			// a street, with its town: "at 1001 Example Lane, Springfield"
			'\b(?:at|on|for|to|over at|out at) (' . self::NUMBER . ' \p{L}[\w.\'\-]*(?: \p{L}[\w.\'\-]*){0,3}? (?:' . self::street_ends() . ')\.?)(?:, ' . self::capitals( 2 ) . '(?=\s+(?:to|that)\s|\s*(?:[,.;:]|$)))?(?=\s|$|[,.;:])',
			// "on the Rivera job", "at the Alex Rivera house", "for Rivera's install"
			'\b(?:on|at|for|about|over at|out at|to) (?:the )?' . $nm . '(?:\'s)? ' . $thing . '\b',
			// "the Rivera job" with no word before it
			'\bthe ' . $nm . '(?:\'s)? ' . $thing . '\b',
			// "at Rivera's", "at the Riveras'"
			'\b(?:at|over at|out at|to) (?:the )?(' . $wd . '(?: (?:[&+] )?' . self::CAPITAL . '){0,3}?(?: family)?)(?:\'s\b|(?<=s)\'(?=\s|$|[,.;:]))',
			// right at the start, with a capital: "in Rivera's house", "everyone, Rivera job, bring the ladder", "the 14 Example job"
			'^\W*(?:(?:on|at|for|in|inside|doing) )?(?:the )?((?:' . self::NUMBER . ' )?' . self::capitals() . '?)(?:\'s)? ' . $thing . '\b',
			$small,
			// "the Rivera kitchen", "the dental office", where that is all: not "the Rivera kitchen faucet"
			$room,
		);
		$weak = null;
		$low  = null;
		foreach ( $pats as $p ) {
			if ( ! preg_match_all( self::re( $p ), $s, $all, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $all as $m ) {
				$said = (string) preg_replace( '/^\d{1,2}(?:st|nd|rd|th) /i', '', $m[1] );
				$n    = self::bare( $said );
				if ( self::is_first_name( $n ) && preg_match( self::re( preg_quote( $m[0], '~' ) . ' (?:' . self::OF_OURS . ')\b' ), $s ) ) {
					continue;
				}
				if ( preg_match( self::re( '\s(?:' . self::JOINERS . ')\s' ), ' ' . $n . ' ' ) || preg_match( self::re( ' (?:is|are|was|were|has|have|had|will|wants?|needs?) ' ), " $n " ) || ( $small === $p && preg_match( '/\p{Lu}/u', $n ) ) ) {   // "when I'm home"
					continue;
				}
				if ( self::is_street( $n ) ) {
					return self::row( $n, $m[0] );
				}
				$n = (string) preg_replace( '/^' . self::NUMBER . ' /i', '', $n );   // "the 2 car garage job"
				$x = self::name_in( $n, 1 === preg_match( '/ (?!place|site|home|property|house|install)\S+$/iu', $m[0] ), 1 === preg_match( self::re( '^' . self::TITLE ), $said ) );
				if ( null !== $x && ! ( $x['low'] && self::is_no_place( $x ) ) ) {   // "on the way home"
					$x['maybe'] = $x['maybe'] || ( $room === $p && ( $x['low'] || self::is_listed( $x['name'] ) ) );
					$x          = self::row( $x['name'], $m[0], $x );
					if ( self::sure( $x ) ) {
						return $x;
					}
					$low = $low ?? $x;   // one that is certain may still come
				} elseif ( null === $x && null === $weak && ! self::$shout && preg_match( '/^\p{Lu}\p{L}/u', $n ) && ! self::is( self::NEVER, (string) strtok( $n, ' ' ) ) ) {
					$trade = self::trade();
					$weak  = self::row( $n, $m[0], array( 'weak' => true, 'maybe' => $room === $p || ( '' !== $trade && self::is( $trade, (string) strtok( $n, ' ' ) ) ) ) );
				}
			}
		}
		return $weak ?? $low;
	}

	/**
	 * A customer or a street said without "job" or "house" behind it: "everyone on Rivera to ...", "next time I'm at 9
	 * Example".
	 *
	 * @param string   $s     Only the words between the opening and "to", or a visit's own.
	 * @param callable $days  callable( string $words ): string[], the words in them that say a day or an hour.
	 * @param bool     $visit A visit's: whom they will see counts too ("next time I see Mrs. Rivera").
	 */
	public static function place_said( string $s, callable $days, bool $visit = false ): ?array {
		$at = '(?:over at|out at|on|at|for|to|in|doing|working|finishing|starting|painting' . ( $visit ? '|past|near|by|' . self::SEE : '' ) . ')';
		if ( ! preg_match_all( self::re( '\b' . $at . ' ((?:the day after tomorrow\b|(?!\b(?:on|at|for|to|with|in|by|before|after|when|who|that|and|so)\b)[^,.;:])+)' ), $s, $all, PREG_SET_ORDER ) ) {
			return null;
		}
		$low = null;
		foreach ( array_reverse( $all ) as $m ) {
			if ( preg_match( self::re( '^(.+)\'s? (?:' . self::OF_OURS . ')\b' ), $m[1], $w ) && self::is_first_name( $w[1] ) ) {
				continue;
			}
			$said = array_filter( $days( ' ' . $m[0] . ' ' ), 'strlen' );
			$of   = trim( (string) preg_replace( '/\s*\binstall(?:ation)? day\b/iu', '', $m[0] ) );   // "on the Rivera install day": read() has taken those two words
			$x    = trim( str_ireplace( $said[0] ?? "\n", ' ', trim( substr( $of, strlen( $m[0] ) - strlen( $m[1] ) ) ) ) );
			$x    = self::bare( (string) preg_replace( array( '/^the /iu', self::re( '(?:\'s)?\s*\b' . self::thing() . '\s*$' ) ), '', $x ) );
			if ( self::is_street( $x ) ) {
				return self::row( $x, self::up_to( $of, $x, $said ) );
			}
			$y = ' ' . $m[0] . ' ';
			foreach ( $said as $d ) {
				$y = str_ireplace( $d, ' ', $y );
			}
			$y   = (string) preg_replace( '/\binstall(?:ation)? day\b/iu', ' ', $y );
			$y   = trim( (string) preg_replace( self::re( '^\s*(?:' . $at . '\s+)?(?:(?:the|this|that|our|my|his|her|their|your)\s+)?' ), '', $y ) ); // phpcs:ignore PHPCompatibility.ParameterValues.RemovedPCREModifiers.Removed -- re() adds the delimiters and its modifiers, i and u
			$y   = trim( (string) preg_replace( self::re( '(?:\'s)?\s*\b' . self::thing() . '\s*$' ), '', $y ) );
			$mr  = 1 === preg_match( self::re( '^' . self::TITLE ), $y );
			$y   = self::bare( $y );
			$n   = preg_match( '/^\p{L}/u', $y ) ? self::name_in( $y, false, $mr ) : null;
			$see = 1 === preg_match( self::re( '^' . self::SEE . '\b' ), $m[0] );
			if ( null === $n && ! self::$shout && preg_match( '/^\p{Lu}\p{L}+$/u', $y ) && ! self::is( self::NEVER . '|' . self::NO_PLACE . '|' . self::VERBS, $y ) ) {
				$low = $low ?? self::row( $y, self::up_to( $of, $y, $said ), array( 'weak' => true, 'maybe' => true ) );   // "at Small to ...": a word, or the Smalls when a job is called so
				continue;
			}
			if ( null === $n || self::is_no_place( $n ) || ( $n['low'] && $see )   // "next time I'm in town", "when I see a leak"
				|| ( ! $visit && preg_match( '/^in\b/iu', $m[0] ) && ! self::is_town( $n['name'] ) && ( $n['low'] || self::is_listed( $n['name'] ) ) ) ) {
				continue;
			}
			if ( preg_match( self::re( ' (?:day|eve)$' ), $n['name'] ) ) {
				$n['maybe'] = true;   // "everyone on Boxing Day to ..."
			}
			$n = self::row( $n['name'], self::up_to( $of, $n['name'], $said ), $n );
			if ( ! $n['maybe'] ) {
				return $n;
			}
			$low = $low ?? $n;
		}
		return $low;
	}

	/** These words without a day or an hour right behind the name: that is the reminder's, and read() still has to find it ("at Mrs. Rivera's tomorrow to ..."). */
	private static function up_to( string $words, string $name, array $days ): string {
		foreach ( $days as $d ) {
			$i     = stripos( $words, trim( $d ) );
			$words = false !== $i && false !== stripos( self::plain( substr( $words, 0, $i ) ), $name ) ? rtrim( substr( $words, 0, $i ) ) : $words;
		}
		return $words;
	}

	/* ------------------------------------------------------------------------------------------- another job, without a name */

	/** A day other than today, as one says it of work. */
	const OTHER_DAY = '(?:(?:next |this |last )?(?:tomorrow|yesterday|(?:mon|tues|wednes|thurs|fri|satur|sun)day)(?: (?:morning|afternoon|evening|night))?|next week|last week|next month|(?:this |the )?weekend)';

	/**
	 * Another job in plain words, where a place is said: "on the next job", "at tomorrow's job", "the job next door". The words
	 * that say it, or ''. "For today's install" is this one.
	 */
	public static function elsewhere( string $place ): string {
		$day  = self::OTHER_DAY;
		$num  = '(?:\d{1,3}\b|(?:two|three|four|five|six)\b)(?! (?:hours?|minutes?|mins?|days?|people|guys|men)\b)';
		$job  = '(?:' . self::thing() . '|stop|visit|customer|client|appointment|delivery|call|drop|drop-?off|run|route|load|address|venue|event|party|gig)';
		$at   = '(?:(?:over at|out at|on|at|in|for|doing|working|to|from) )?(?:(?:the|this|that|my|our|your|his|her|their) )?';
		$pats = array(
			'(?:(?:very )?(?:other|next|last|previous|new|early|late|earlier|later|first|second|third|fourth|\d{1,2}(?:st|nd|rd|th)|following|upcoming|another|different)) (?:' . self::WORD . ' )?(?:' . $job . '|' . self::WORKED_ON . '|one)\b(?! (?:time|to do|of the (?:day|night)|here|in here)\b)',
			$day . '\'s (?!(?:weather|rain|wind|heat|forecast|meeting|lunch|schedule|traffic|delivery|shipment)\b)' . self::WORD,
			$day . ' (?:(?:first|second|last) )?(?:' . $job . '|one)\b',
			$job . ' (?:(?:right )?next door|(?:down|up) the (?:road|street|block|hill)|(?:across|over) the (?:street|road|way)|around the corner|(?:for |on |from )?' . $day . '|(?:after|before|behind|beside|across from) (?:this|that|next|ours|mine)|we (?:did|do|are doing|have|start|started|finished))\b',
			'(?<=the )one (?:(?:for |on |at |from )?' . $day . '|(?:after|before) (?:this|that|lunch|noon))\b',
			'(?:jobs?|stops?|houses?|doors) (?:from now|later|over|away|down|up)\b',
			'(?:lot|stop|house) (?:#|number |no\.? )?' . $num,
			'(?:more|other) (?:stops|jobs|houses|customers)\b',
			'(?:guy|lady|man|woman|couple|people|folks|family|customer|client)s? (?:from|on|(?:that )?we (?:saw|met|had|did|visited)) ' . $day . '\b',
			'(?:job|project) (?:by|near|behind|beside|next to|off|past|up|in|on|at|over (?:by|on|in)|out (?:by|on|past)) (?:the )?+(?!(?:an?|left|right|board|list|sheet|trucks?|van|schedule|calendar|books|market|hold|time|track|way|back|front|side|phone|end|today|tonight|this|that|it|\d\S*|' . $day . ')\b)' . self::WORD,
		);
		foreach ( $pats as $p ) {
			if ( preg_match( self::re( '(?:^\s*|(?<=\s))' . $at . $p ), $place, $m ) ) {
				return trim( $m[0] );
			}
		}
		return '';
	}

	/** Is what to do about another job, though none is named: "pick the stretcher up from the last house", "call the people we did last Thursday"? */
	public static function has_to_do_with_another( string $s ): bool {
		return 1 === preg_match( self::re( '\bfrom (?:the|our) (?:other|next|last|previous|first) (?:job|house|stop|customer|project)\b'
			. '|\b(?:guy|lady|man|woman|couple|people|folks|family|customer|client|house|job|place|' . self::ESTABLISHMENTS . ')s? (?:(?:that )?we (?:saw|met|had|did|visited|finished|quoted)|from) (?:on )?' . self::OTHER_DAY . '\b' ), $s );
	}

	/**
	 * Is a sentence that tells something about another job, though none is named: "the next stop needs a ladder", "our two
	 * o'clock has a dog", "building C is next", "the paint is for the other house", "after this we go to Bayport"? What it says
	 * of this one ("the second coat is dry") is none of these.
	 */
	public static function tells_of_another( string $s ): bool {
		$verb = '(?:' . self::PERSON_DID . '|' . self::HAPPENED . ')';
		$hour = '(?:\d{1,2}(?::\d\d| ?o\'?clock| ?[ap]m)|(?:one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)(?: thirty| o\'?clock))';
		if ( self::has_to_do_with_another( $s ) ) {
			return true;
		}
		$part = '(?:' . self::thing() . '|stop|customer|client|appointment|call|visit|one)';
		if ( preg_match( self::re( '^\W*(?:(?:the|our|my|a|that|one|two|three|' . self::OTHER_DAY . '(?:\'s)?|lot|stop|house)(?!\S)(?:.*? ' . $verb . '\b|(?: [^\s,.;]+){1,5}))' ), $s, $m ) && '' !== self::elsewhere( $m[0] ) ) {
			return true;
		}
		if ( preg_match( self::re( ' (?:at|for|on|to|from|in) (?=(?:the|our) (?:other|next|last|previous|second|third) |' . self::OTHER_DAY . '\'s )[^,.;]*' ), $s, $m ) && '' !== self::elsewhere( $m[0] ) ) {
			return true;
		}
		return 1 === preg_match( self::re( '^\W*(?:our|the) (?:' . $hour . '(?: ' . $part . ')?|(?:morning|afternoon|evening) ' . $part . ') ' . $verb . '\b'
				. '|\b(?:is|are|goes) next\b(?! (?:to|week|month|year|time|door|(?:mon|tues|wednes|thurs|fri|satur|sun)day)\b)'
				. '|(?:next door|across the (?:street|road)) (?:wants?|needs?|asked|asks)\b'
				. '|^[^,.;]*\b(?:downtown|uptown|across town|the other side of town)\b'
				. '|\bour ' . self::OTHER_DAY . ' (?!(?:meeting|lunch|breakfast|schedule|delivery)\b)\p{L}'
				. '|\b(?:job|house|place|stop|customer|one) (?:(?:before|after|behind|beside) (?:this|ours)\b|(?:before|earlier|after)\W*$)'
				. '|\b(?:more|other) (?:stops|jobs|houses|customers)\b'
				. '|\b(?:different|another|separate) (?:customer|client|job|house|project)\b|^\W*the one in (?:the (?:city|country|suburbs|village)|town)\b|^\W*the one we (?:lost|did|missed|skipped|started|finished|postponed|moved)\b'
				. '|\b(?:is|are|goes|go) (?:for|to|from) the (?!(?:' . self::NEVER . '|' . self::PLAIN . ')\b)' . self::WORD . ' (?:job|project)\b'
				. '|^\W*the one\b.* (?:is|starts|comes) (?:on )?' . self::OTHER_DAY . '\W*$|^\W*' . self::OTHER_DAY . ' is (?:the|our|a) (?:' . self::WORD . ' )?(?:one|job|house|customer)\b'
				. '|\b' . self::OTHER_DAY . ' we(?:\'re| are|\'ll be| will be) at (?!\d|it\b|this\b|the same\b)' ), $s );
	}

	/**
	 * A job by its number, or by the number of its paper: [ name => the number, m => the words that say it ], or null. The
	 * number is read as ZDZ_Doc_Number does: "job 1042", "invoice INV-1042", "estimate 2026/0014", "#1042".
	 *
	 * @param bool $place Only words that say a place: "on 1042" is a number too.
	 */
	public static function number_in( string $s, bool $place = false ): ?array {
		if ( ! class_exists( 'ZDZ_Doc_Number' ) ) {
			return null;
		}
		$own   = self::own_job_words();
		$kind  = '(?:' . self::NUMBERED . ( '' !== $own ? '|' . $own : '' ) . ')';
		$no    = '(?:(?: (?:number|num|no|nr)\.?|\.)? ?[#:№]? ?| ?# ?)';
		$at    = '(?:\b(?:on|at|for|of|about|to|in|from) (?:the )?)?';
		$clock = '(?!\d{1,2}(?::\d\d)? ?(?:am|pm|a\.m|p\.m|o\'?clock)\b)' . ZDZ_Doc_Number::NO_DAY;
		$pats  = array(
			$at . '\b' . $kind . $no . $clock . '(' . ZDZ_Doc_Number::WORD . ')(?![\p{L}\p{N}])',
			$at . '(?<![\p{L}\p{N}&])#(?=\S*\d{3})()(' . ZDZ_Doc_Number::WORD . ')(?![\p{L}\p{N}])',
		);
		if ( $place ) {
			$pats[] = '^\s*(?:on|at|for|doing|to) (?:the )?' . str_replace( '\g{-1}', '\g{1}', ZDZ_Doc_Number::TYPED ) . '(?=\s*(?:$|[,:;]|(?:to|that|today|tomorrow|tonight|on|at|this|next|(?:mon|tues|wednes|thurs|fri|satur|sun)day|install)\b))';
		}
		foreach ( $pats as $i => $p ) {
			if ( ! preg_match_all( self::re( $p ), $s, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $all as $m ) {
				$n     = rtrim( (string) end( $m )[0], '.' );
				$words = $m[0][0];
				$after = (string) substr( $s, $m[0][1] + strlen( $words ) );
				$verb  = 0 === $i && preg_match( '/^(?:order|invoice|estimate|quote|bid)\b/i', $words );
				if ( '' === ZDZ_Doc_Number::bare( $n )
					|| ( preg_match( self::re( '^\d{1,6}[a-z]?$' ), $n ) && preg_match( self::re( '^ (?-i:\p{Lu})\S*' ), $after ) && self::is_street( $n . rtrim( $after ) ) )   // "the job 14 Cedar"
					|| ( $verb && ! preg_match( self::re( '^\s*(?:$|[,:;.]|(?:to|that|today|tomorrow|day|' . self::HAPPENED . ')\b)' ), $after ) ) ) {   // "order 12 hinges"
					continue;
				}
				$of = preg_match( self::re( '\b(?:(invoice|inv)|estimate|est|quote|bid)\b' ), $words, $w ) ? ( isset( $w[1] ) ? 'invoice' : 'estimate' ) : 'number';
				return self::row( $n, $words ) + array( 'of' => $of );
			}
		}
		return null;
	}

	/**
	 * The people a sentence speaks of, beside any place it says: rows [ name, titled, plain, aside, more ], the surest first,
	 * at most PEOPLE.
	 * titled: "Mrs. Rivera", a customer whoever that is. plain: it is said as one says a person ("Rivera's", "Rivera called").
	 * aside: as one says a colleague too ("ask for Sam", "everyone and Sam"). more: what else the name may be ("tailors", of
	 * "the tailor shop").
	 *
	 * @param bool $typed A note somebody typed: its first word has a capital anyway ("Glass is cracked").
	 * @param bool $tells It says how something is, not what to do: "the school closes at five", not "stop at the school".
	 */
	public static function people_in( string $s, bool $typed = false, bool $tells = true ): array {
		$out = array();
		$add = static function ( string $said, bool $titled, bool $plain, bool $sure = false, bool $aside = true, string $more = '' ) use ( &$out ) {
			$n   = self::bare( $said );
			$did = $sure && ! self::is( self::NEVER . '|' . self::VERBS . '|' . self::MONTHS, $n );   // "Church approved the layout"
			while ( ! $did && preg_match( '/^(\S+) (\S.*)$/u', $n, $w ) && ( self::is_plain( $w[1] ) || self::is( self::VERBS . '|' . self::NO_PLACE, $w[1] ) ) ) {
				$n = $w[2];
			}
			$n = $titled || $did || '' === self::core( $n ) ? $n : self::core( $n );
			$low = ! preg_match( '/[\p{Lu}\p{Lt}\p{Lo}]/u', $n );
			if ( ! self::has_letters( $n ) || ( isset( $out[ self::key( $n ) . $n ] ) && ( ! $titled || $out[ self::key( $n ) . $n ]['titled'] ) ) || ( $low && ! $titled && ! $did && self::only_words( $n ) ) || ( ! $titled && ! $did && ( self::is_plain( $n ) || self::is( self::VERBS . '|' . self::NO_PLACE . '|' . self::MONTHS, $n ) || '' === self::after_ours( $n ) ) ) ) {
				return;
			}
			$out[ self::key( $n ) . $n ] = array( 'name' => $n, 'titled' => $titled, 'plain' => $titled || $plain, 'aside' => $aside, 'more' => $more );
		};
		if ( ! $typed ) {
			foreach ( self::streets_in( $s ) as $x ) {
				$out[ 'street ' . self::key( $x ) ] = array( 'name' => $x, 'titled' => true, 'plain' => true, 'aside' => false, 'more' => '', 'street' => true );
			}
		}
		$did  = '(?:' . self::PERSON_DID . ')';
		$word = '(?!(?:' . self::JOINERS . '|and|about|that)\b)' . self::WORD;
		preg_match_all( self::re( '\b' . self::TITLE . '(' . ( self::$shout ? $word : '(?:' . self::capitals( 1 ) . '|' . $word . ')' ) . ')' ), $s, $all );
		foreach ( $all[1] as $x ) {
			$add( $x, true, true );
		}
		if ( ! $typed ) {
			self::said_of_somebody( $s, $tells, $word, $did, $add );
		}
		$end = '(?=\s*(?:$|[,.;:!?]|(?:to|and|so|today|tomorrow|tonight|on|at|by|this|next|before|after|(?:mon|tues|wednes|thurs|fri|satur|sun)day)\b))';
		preg_match_all( self::re( '(?:(?<=\s)|^)(' . $word . '(?: ' . self::CAPITAL . ')?)(?:\'s|(?<=s)\')(?= \S)' ), $s, $all );
		foreach ( $all[1] as $x ) {
			$add( $x, false, true );   // "Rivera's gate code"
		}
		preg_match_all( self::re( '\b(?:for|at|to|from|with|call|about) (' . $word . '(?: ' . $word . ')?)' . $end ), $s, $all );
		foreach ( $all[1] as $x ) {
			$add( $x, false, false );   // "the key for Rivera", in any letters
		}
		if ( ! self::$shout ) {
			preg_match_all( self::re( '(?<![\p{L}\p{N}\'\-])(' . self::capitals() . ')(\s*:| \p{L}+\s*:| ' . $did . '\b| (?:' . self::HAPPENED . ')\b)?' ), $s, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
			foreach ( $all as $m ) {
				$next  = trim( (string) ( $m[2][0] ?? '' ) );
				$first = $typed && preg_match( '/(?:^|[.!?:])\W*$/u', substr( $s, 0, $m[1][1] ) );   // "Glass is cracked", "Stone counter chipped"
				if ( $first && ! preg_match( '/ /', $m[1][0] ) && ! preg_match( self::re( '(?::|^' . $did . ')$' ), $next ) ) {
					continue;
				}
				$who = array_filter( explode( ' ', self::bare( $m[1][0] ) ), static function ( $w ) { return ! self::is_unknown( $w ) && ! self::is( self::street_ends(), $w ); } );
				$sam = self::is_first_name( self::bare( $m[1][0] ) );
				$add( $m[1][0], ! $typed && $tells && ! $who && ! $sam, '' !== $next, ! $typed && ! $first && 1 === preg_match( self::re( '^' . $did . '$' ), $next ),
					1 === preg_match( self::re( '\b(?:and|or|except|but|not|with|without|ask|for|tell|call|text|help|see|from|to|by|at) $' ), substr( $s, 0, $m[1][1] ) ) );
			}
		}
		$out = array_values( $out );
		usort( $out, static function ( $a, $b ) { return array( $b['titled'], $b['plain'] ) <=> array( $a['titled'], $a['plain'] ); } );
		return array_slice( $out, 0, self::PEOPLE );
	}

	/** What is counted or measured behind a number of three figures and more: "at 3500 psi". */
	const MEASURED = 'percent|psi|rpm|watts?|volts?|amps?|degrees?|feet|foot|ft|lbs?|pounds?|kilos?|kg|dollars|bucks|euros?|grit|btus?|gallons?|liters?|miles?|hours?|hrs?|am|pm|people|pieces|each|per|square|sq|linear|total|or|and|to|on|for|by|in|is|if|when|with|until|today|tomorrow|tonight';

	/**
	 * The streets a sentence speaks of: "we start at 1450 Cedar", "1450 Cedar Road has a dog", "we are on Cedar Road". A place,
	 * whoever lives there.
	 *
	 * @return string[]
	 */
	private static function streets_in( string $s ): array {
		$ends = '(?:' . self::street_ends() . ')';
		$out  = array();
		if ( ! self::$shout ) {
			preg_match_all( self::re( '\b(?:at|to|from|near|on|by|for|of) (\d{1,6}[a-z]? ' . self::capitals( 2 ) . ')' ), $s, $all );
			$out = $all[1];
			preg_match_all( self::re( '\b(?:at|to|from|near|on|off|down|along) (' . self::CAPITAL . '(?: ' . self::CAPITAL . '){0,2} (?-i:\p{Lu})\p{L}*)\b' ), $s, $all );
			foreach ( $all[1] as $x ) {
				$first = (string) strtok( $x, ' ' );
				$out[] = preg_match( self::re( ' ' . $ends . '$' ), $x ) && ! self::is_ours( $first ) && ! self::is( self::NO_PLACE . '|' . self::MAKES, $first ) ? '0 ' . $x : '';   // the number is only for is_street()
			}
		}
		preg_match_all( self::re( '(?<![\p{L}\p{N}])(\d{2,6}[a-z]? \p{L}[\w.\'\-]*(?: \p{L}[\w.\'\-]*)?? ' . $ends . ')(?![\p{L}\p{N}])' ), $s, $all );   // in small letters too
		$out = array_merge( $out, $all[1] );
		if ( ! self::$shout ) {
			preg_match_all( self::re( '(?<![\p{L}\p{N}#])(\d{3,6} (?-i:\p{Lu})[\p{L}\'\-]+(?<!s))(?![\p{L}\p{N}])' ), $s, $all );   // "next stop 1450 Cedar"
			$out = array_merge( $out, $all[1] );
		}
		preg_match_all( self::re( '\b(?:at|to) (\d{3,6} (?!(?:' . self::MEASURED . ')\b)\p{L}{3,}(?<!s))(?![\p{L}\p{N}])' ), $s, $all );
		foreach ( $all[1] as $x ) {
			$out[] = self::is_ours( (string) substr( $x, strpos( $x, ' ' ) + 1 ) ) ? '' : '=' . $x;
		}
		$got = array();
		foreach ( array_filter( $out, 'strlen' ) as $x ) {
			$sure = '=' === $x[0];
			$x    = self::bare( ltrim( $x, '=' ) );
			$w    = explode( ' ', $x );
			if ( ( $sure || self::is_street( $x ) ) && ! self::is( self::MAKES, $w[1] ) && ! ( 2 === count( $w ) && strlen( $w[0] ) < 2 && self::is_first_name( $w[1] ) ) ) {
				$x                    = 0 === strpos( $x, '0 ' ) ? substr( $x, 2 ) : $x;
				$got[ self::key( $x ) ] = $x;
			}
		}
		foreach ( $got as $k => $x ) {   // "1450 Cedar Road", and not "1450 Cedar" or "Cedar Road" beside it
			foreach ( $got as $k2 => $y ) {
				if ( $k !== $k2 && false !== strpos( ' ' . $k2 . ' ', ' ' . $k . ' ' ) ) {
					unset( $got[ $k ] );
				}
			}
		}
		return array_values( $got );
	}

	/**
	 * The people of a sentence that was said, beside those it names as people are named: a customer by what they are, a name that
	 * no list knows, a word of a business's name. $add takes each (people_in()).
	 */
	private static function said_of_somebody( string $s, bool $tells, string $word, string $did, callable $add ): void {
		// Though no name is said: "the hospital job", "the school wants us out", "the paint is for the bank".
		$who = '((?:' . self::CAPITAL . ' (?=(?:' . self::NAMED_PLACES . '|' . self::ESTABLISHMENTS . ')\b))?(?:' . self::ESTABLISHMENTS . '|(?<=\S )(?:' . self::NAMED_PLACES . ')))';
		preg_match_all( self::re( '\bthe ' . $who . ' ' . self::thing() . '\b' . ( $tells ? '|^\W*the (?:' . self::WORD . ' )?(' . self::NAMED_PLACES . ') (?:(?:people|folks|lady|owner|manager)\b|' . $did . '|opens?|closes?|is (?:open|closed)|(?:only )?allows?)\b|^\W*the ' . $who . ' (?:(?:wing|annex|people|folks|lady|owner|manager|lobby|gym|kitchen|roof|parking lot|addition|entrance) )?(?:' . $did . '|' . self::HAPPENED . '|\p{L}+s (?:from|at|on|by|until|till|before|after))\b|(?<=\S )(?:for|to|at) the ' . $who . '\b' : '' ) ), $s, $all, PREG_SET_ORDER );
		foreach ( $all as $m ) {
			$add( (string) end( $m ), true, true );
		}
		if ( ! self::$shout ) {   // a name no list knows, as one says a customer or a place: "we go to Bayport", "swing by the Quigley place", "the Quigley safe is heavy"
			$caps = '(' . self::capitals( 2 ) . ')';
			$said = '\b(?:go(?:es|ing)?|belongs?|head(?:s|ed|ing)?|driv(?:es?|ing)|mov(?:es?|ing)) (?:on |over |out |back )?to (?:the )?' . $caps
				. '|\b(?:start|starting|finish|finishing|doing|wrap up|wrapping up|visit|visiting|check|check on|measure|measuring|clean up|cleaning up|lock|lock up|at) (?:up |on |with |at )?(?:the )?' . $caps
				. '|\b(?:swing|stop|drop|run|come|go) (?:by|over at|off at) (?:the )?' . $caps . '|\b(?:for|from) (?:the )?' . $caps . '(?! \d)'
				. ( ! $tells ? '' : '|\bthe ' . $caps . ' (?-i:\p{Ll})|\b(?:at|in|on|by|near|off) (?:the )?' . $caps );
			preg_match_all( self::re( $said ), $s, $all, PREG_SET_ORDER );
			foreach ( $all as $m ) {
				$x   = (string) preg_replace( '/ (?:Mon|Tues|Wednes|Thurs|Fri|Satur|Sun)day$/u', '', self::bare( (string) end( $m ) ) );   // "we start Rivera Monday"
				$n   = explode( ' ', (string) preg_replace( self::re( ' (?:' . self::street_ends() . ')$' ), '', $x ) );
				$sam = preg_match( '/^(?:for|from) /i', $m[0] ) && self::is_first_name( implode( ' ', $n ) );   // "wait for Sam": a colleague
				if ( ! $sam && ! array_filter( $n, static function ( $w ) { return ! self::is_unknown( $w ); } ) ) {
					$add( $x, true, true );
				}
			}
		}
		if ( preg_match( self::re( '^\W*(' . $word . ') (?:' . $did . '|' . self::HAPPENED . ')\b' ), $s, $m ) && ! self::is( self::NEVER . '|' . self::PLAIN . '|nobody|someone|somebody|who|whoever', $m[1] ) ) {
			$add( $m[1], false, true, true, false );   // "waters wants the oven done": without "the", somebody
		}
		// "The fairgrounds gave us gate 6", "the tire shop has a forklift": a word of a business's name, and nobody's.
		if ( $tells && preg_match( self::re( '^\W*the (' . $word . ') (?:(' . self::ESTABLISHMENTS . '|' . self::NAMED_PLACES . '|shop|store|office|company|people|place) (?:' . $word . ' )?)?(?:(?:' . $did . '|' . self::HAPPENED . ')\b|\p{L}+s (?:the|an?|its?|us|our|at|by|on|from|for|until|till|before|after|to|up|down|in|' . $word . ' (?:at|on|by|from|until|till))\b)' ), $s, $m )
			&& ( ! empty( $m[2] ) || self::is( self::ESTABLISHMENTS . '|' . self::NAMED_PLACES, $m[1] ) || ( ! self::is_ours( $m[1] ) && class_exists( 'ZDZ_Plain_Words' ) && method_exists( 'ZDZ_Plain_Words', 'only_a_word' ) && ZDZ_Plain_Words::only_a_word( self::key( $m[1] ) ) ) ) ) {
			$add( $m[1], false, true, true, true, empty( $m[2] ) ? '' : $m[1] . 's' );
		}
		if ( $tells && ! self::$shout && preg_match_all( self::re( '\b(?:at the|(?:' . self::WORKED_ON . '|' . self::ESTABLISHMENTS . '|job|one) (?:on|off|by)) (?!(?:' . self::NEVER . '|' . self::MONTHS . ')\b)(' . self::capitals( 2 ) . ')|\b(?:is|are|was|were) for (' . self::capitals( 2 ) . ')\W*$' ), $s, $all, PREG_SET_ORDER ) ) {
			foreach ( $all as $m ) {
				$x = (string) end( $m );
				$add( $x, ! self::is( self::MAKES, $x ) && ! self::is_first_name( $x ) && '' !== self::after_ours( $x ), true );   // "at the Meridian", "the shop on Hemlock", "it was for Hemlock"
			}
		}
	}

	/** By the lists alone, is this somebody's name and nothing else: a surname that is no word and no first name, or a name in letters English has not? */
	public static function surely_somebody( string $n ): bool {
		$w = (string) preg_replace( '/^.* /u', '', $n );
		$k = self::key( $w );
		return 1 === preg_match( '/^(?-i:\p{Lu}|\p{Lo})/u', $n ) && ! self::is_listed( $w ) && ! self::is( self::MAKES, $w )
			&& ( ( class_exists( 'ZDZ_Plain_Words' ) && method_exists( 'ZDZ_Plain_Words', 'only_a_surname' ) && ZDZ_Plain_Words::only_a_surname( $k ) ) || 1 === preg_match( '/[^\x00-\x7F]/', $w ) )
			&& ! preg_match( self::re( ' (?:' . self::street_ends() . ')$' ), $n );
	}

	/** Is a place said here that no list knows ("when we get to Bayport")? "At Unit 4" is none. */
	public static function some_place( string $s ): bool {
		preg_match_all( self::re( '(?<=\s)(?!I\'|(?:mon|tues|wednes|thurs|fri|satur|sun)day)' . self::CAPITAL ), $s, $all );
		return ! self::$shout && (bool) array_filter( $all[0], array( __CLASS__, 'is_unknown' ) );
	}

	/** Is it a surname and nothing else by the public lists ("henderson"), however it is written? */
	public static function is_surname( string $n ): bool {
		return class_exists( 'ZDZ_Plain_Words' ) && method_exists( 'ZDZ_Plain_Words', 'only_a_surname' ) && ZDZ_Plain_Words::only_a_surname( self::key( (string) preg_replace( '/^.* /u', '', $n ) ) );
	}

	/** Is this a word that no list knows, nor the business: most likely a name? "GFCI" is none. */
	private static function is_unknown( string $w ): bool {
		return mb_strlen( $w ) > 2 && ! preg_match( '/^\p{Lu}+$/u', $w ) && ! self::is_ours( $w ) && ! self::is_listed( $w ) && ! self::is( self::MONTHS . '|' . self::MAKES, $w );
	}

	/** One word, and a first name by the public lists: a colleague may be meant. */
	public static function is_first_name( string $n ): bool {
		$n = (string) preg_replace( "/'s?$/", '', $n );
		return false === strpos( $n, ' ' ) && class_exists( 'ZDZ_Plain_Words' ) && method_exists( 'ZDZ_Plain_Words', 'is_a_first_name' ) && ZDZ_Plain_Words::is_a_first_name( self::key( $n ) );
	}

	/** Is this only the first name of a customer called so ("Sam", of Sam Rivera)? A colleague may be called the same. */
	public static function is_first_name_of( string $n, string $customer ): bool {
		return ! preg_match( '/ /', $n ) && preg_match( self::re( '^' . preg_quote( $n, '~' ) . ' (?![&+]).*\S$' ), $customer )
			&& ( ! class_exists( 'ZDZ_Plain_Words' ) || ! method_exists( 'ZDZ_Plain_Words', 'is_a_first_name' ) || ZDZ_Plain_Words::is_a_first_name( self::key( $n ) ) )
			&& ! preg_match( self::re( '(?<![\p{L}\p{N}])' . preg_quote( $n, '~' ) . '$' ), $customer );
	}

	/* ------------------------------------------------------------------------------------------- is it this job? */

	/**
	 * A name as it was said, then as a job may have it: of two people the family's, without the "s" or "es" of more than one
	 * of them, and without a thing beside it ("the Rivera boiler job").
	 */
	public static function spellings( string $name ): array {
		$all = array( $name );
		if ( preg_match( '/ (?:and|&|\+) .* (\p{L}{2,})$/iu', $name, $m ) ) {
			$all[] = $m[1];
		}
		if ( preg_match( '/^(.*\p{L}{3})s$/iu', $name, $m ) && ! preg_match( '/ss$/i', $name ) ) {
			$all[] = $m[1];
			if ( preg_match( '/^(.*\p{L}{3})e$/iu', $m[1], $e ) ) {
				$all[] = $e[1];
			}
		}
		if ( preg_match( '/ (?:and|&) /iu', $name ) ) {
			$all[] = (string) preg_replace_callback( '/ (and|&) /iu', static function ( $w ) { return '&' === $w[1] ? ' and ' : ' & '; }, $name );
		}
		$core  = self::core( $name );
		$all[] = self::has_letters( $core ) && ! preg_match( '/\p{Lu}/u', str_replace( $core, '', $name ) ) ? $core : '';
		return array_values( array_unique( array_filter( $all, 'strlen' ) ) );
	}

	/**
	 * What else to look for when nothing goes by any of these: "Rivera" for "the Rivera Church job", both for "the Rivera and
	 * Carter jobs". Only to offer: it may be somebody else.
	 */
	public static function also( string $name ): array {
		$all = array_merge( array( self::core( $name ) ), (array) preg_split( '/ (?:and|&|\+) /iu', $name ) );
		return array_values( array_diff( array_filter( $all, static function ( $n ) { return self::has_letters( $n ); } ), self::spellings( $name ) ) );
	}

	/** Does one of these names or streets hold the name, as whole words ("Map" is not Maple Way)? */
	public static function is_one_of( array $called, string $name ): bool {
		foreach ( self::spellings( $name ) as $n ) {
			$re = '/(?<![\p{L}\p{N}])' . preg_quote( $n, '/' ) . '(?![\p{L}\p{N}])/iu';
			foreach ( $called as $x ) {
				if ( preg_match( $re, (string) $x ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
