<?php
/**
 * ZSCH_Past_Visits: has anybody been to these customers since? The read verb `schedule.visits_since`, for the chat's question
 * which finished work was never invoiced: most work is never marked done anywhere, but the visit is on the calendar.
 *
 * The caller names customers (a name, a street, a town, and the day after which a visit counts). The answer is, for each that a
 * finished appointment names, how many there were and which was the last. Read through ZSCH_Appointments::query(): what the person
 * who asks may see, and nothing else.
 *
 * WHAT NAMES A CUSTOMER
 *   address  the house number beside its street, in the title, the place, or the first lines of the notes. "1200 Oak Hill Ave" is
 *            not "1200 Oak Lake Blvd", and not one that stands with the town of another customer who is asked about
 *   name     the first and the last word of the name, with at most two words between ("Alex Example", "Example, Alex", "Alex and
 *            Robin Example"), and side by side when one of them is short ("Jo Example"); of a name of one word, that word and the town
 * A word that names nobody (Inc, Property, Family), and a name made only of the towns the customers are in, is no name.
 *
 * WHAT IS NO VISIT
 *   - one that was cancelled, declined, or only pencilled in, one that is not over yet, and one on or before the given day;
 *   - one booked as a look at the job (ZSCH_Visits::VISIT), or whose title says that it was to look or to sell (look_words():
 *     the business's own words, option `zsch_look_words`; the defaults are English). "Estimate 1042" is a document, not a look.
 *
 * The title is given only from the team's calendar or the person's own. Never for the shared device, nor in Privacy View.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Past_Visits {

	const VERB     = 'schedule.visits_since';
	const OPT_LOOK = 'zsch_look_words';

	/** Customers one question may name, and appointments one answer reads (the newest). */
	const MAX_WANTED = 500;
	const MAX_EVENTS = 6000;
	/** Days read at a time, and where ZSCH_Appointments::query() stops: a stretch that full is read again in halves. */
	const STRETCH = 28;
	const FULL    = 1000;

	const LOOK       = array( 'estimate', 'estimates', 'consult', 'consultation', 'measure', 'measuring', 'measurement', 'quote', 'quoting', 'bid', 'walkthrough', 'walk through', 'appraisal', 'sales call', 'presentation' );
	const NOBODY     = array( 'the', 'and', 'inc', 'llc', 'ltd', 'corp', 'company', 'property', 'properties', 'management', 'mgmt', 'group', 'home', 'homes', 'service', 'services', 'mrs', 'hoa', 'association', 'trust', 'family', 'residence', 'apartments', 'gmbh' );
	/** What a street is, after its name: written in full or short, it tells no two streets apart. */
	const STREET_KINDS = 'st|street|ave|av|avenue|rd|road|dr|drive|ln|lane|blvd|boulevard|ct|court|cir|circle|way|pl|place|ter|terrace|pkwy|parkway|hwy|highway|trl|trail|loop|sq|square|unit|apt|suite|ste';
	/** Words before a number that is not a house's. */
	const NO_STREET   = array( 'unit', 'suite', 'room', 'floor', 'building' );
	const NOT_A_VISIT = array( 'cancelled', 'canceled', 'tentative', 'declined', 'no_show', 'noshow' );

	/** Injected in tests: "now" (unix) and the reader (callable( $uid, $start_utc, $end_utc ) => rows|null). */
	public static $now  = null;
	public static $read = null;

	public static function register( $caps ) {
		$caps               = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = array(
			'verb'          => self::VERB,
			'provider'      => 'zsch',
			'app'           => defined( 'ZSCH_APP_ID' ) ? ZSCH_APP_ID : 'scheduler',
			'tier'          => 'staff',
			'needs_app'     => true,
			'callback'      => array( __CLASS__, 'from_capability' ),
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'summary'       => 'For customers that are named to it: whether a finished appointment on the calendar names them after a given day.',
		);
		return $caps;
	}

	/** The registry's call: { from: 'Y-m-d', wanted: [ { key, name, street, city, after } ] }. */
	public static function from_capability( $args ): array {
		$args = is_array( $args ) ? $args : array();
		$uid  = (int) ( $args['user_id'] ?? 0 );
		if ( $uid <= 0 || ! empty( $args['is_kiosk'] ) || ( function_exists( 'zsch_user_is_read_only' ) && zsch_user_is_read_only( $uid ) )
			|| ( function_exists( 'zsch_user_has_access' ) && ! zsch_user_has_access( $uid ) ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return array( 'success' => false, 'denied' => true, 'message' => __( 'That is not available on your account.', 'zorderz' ), 'verb' => self::VERB );
		}
		$from = ZSCH_My_Counts::day( $args['from'] ?? '' );
		$now  = null !== self::$now ? (int) self::$now : time();
		$rows = null === $from ? null : self::rows( $uid, (int) strtotime( $from . ' 00:00:00 UTC' ), $now );
		if ( null === $rows ) {
			return array( 'success' => false, 'message' => __( 'The calendar could not be read just now.', 'zorderz' ), 'verb' => self::VERB );
		}
		$wanted = array_slice( array_values( array_filter( is_array( $args['wanted'] ?? null ) ? $args['wanted'] : array(), 'is_array' ) ), 0, self::MAX_WANTED );
		return array( 'success' => true, 'verb' => self::VERB, 'cut' => count( $rows ) > self::MAX_EVENTS ) + self::match( self::visits( $rows, $uid, $now ), $wanted );
	}

	/** The calendar as this person may see it, each appointment once, back from now until MAX_EVENTS; null when it could not be read. */
	private static function rows( int $uid, int $from, int $to ): ?array {
		$out  = array();
		$step = self::STRETCH * 86400;
		while ( $to > $from && count( $out ) <= self::MAX_EVENTS ) {
			$start = max( $from, $to - $step );
			$rows  = self::read( $uid, gmdate( 'Y-m-d H:i:s', $start ), gmdate( 'Y-m-d H:i:s', $to ) );
			if ( null === $rows ) {
				return null;
			}
			if ( count( $rows ) >= self::FULL && $step > 86400 ) {
				$step = max( 86400, intdiv( $step, 2 ) );
				continue;
			}
			foreach ( $rows as $r ) {
				$out[ ( $r['id'] ?? '' ) . '|' . ( $r['start_utc'] ?? '' ) ] = $r;
			}
			$to = $start;
		}
		return array_values( $out );
	}

	private static function read( int $uid, string $start, string $end ): ?array {
		if ( is_callable( self::$read ) ) {
			return call_user_func( self::$read, $uid, $start, $end );
		}
		global $wpdb;
		$rows = ZSCH_Appointments::query( $uid, $start, $end, array( 'scope' => 'all' ) );
		return is_array( $rows ) && empty( $wpdb->last_error ) ? $rows : null;
	}

	/* ------------------------------------------------------------------ what was a visit */

	/** The words in a title that mean a look or a sale: the business's own, else the defaults. @return string[] */
	public static function look_words(): array {
		$own = get_option( self::OPT_LOOK, null );
		return is_array( $own ) ? self::clean_words( $own ) : self::LOOK;
	}

	/** At most 40 words of 2 to 40 characters, lower case, each once. PURE. */
	public static function clean_words( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : preg_split( '/[,\r\n]+/', is_scalar( $raw ) ? (string) $raw : '' ) as $w ) {
			$w = is_scalar( $w ) ? self::fold( (string) $w ) : '';
			if ( strlen( $w ) >= 2 && strlen( $w ) <= 40 && count( $out ) < 40 ) {
				$out[ $w ] = $w;
			}
		}
		return array_values( $out );
	}

	/** Words in lower case without accents, apart by one space. PURE. */
	public static function fold( string $s ): string {
		$s = function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s;
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) );
	}

	/** Does this title say that somebody went to look or to sell? A word right before a document's number names the document. PURE. */
	public static function is_look( string $title, array $words ): bool {
		$any = implode( '|', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, $words ) );
		return '' !== $any && 1 === preg_match( '/(?<![\p{L}\p{N}])(?:' . $any . ')(?![\p{L}\p{N}])(?! \d{3})/u', self::fold( $title ) );
	}

	/** The finished visits among these appointments, the newest first: [ { day, title, text } ]. */
	private static function visits( array $rows, int $uid, int $now ): array {
		$look = self::look_words();
		$out  = array();
		usort( $rows, static function ( $a, $b ) { return strcmp( (string) ( $b['start_utc'] ?? '' ), (string) ( $a['start_utc'] ?? '' ) ); } );
		foreach ( array_slice( $rows, 0, self::MAX_EVENTS ) as $r ) {
			$end   = ZSCH_My_Counts::ts( $r['end_utc'] ?? '' );
			$start = ZSCH_My_Counts::ts( $r['start_utc'] ?? '' );
			$title = (string) ( $r['title'] ?? '' );
			if ( ! empty( $r['busy_only'] ) || null === $start || ( $end ?? $start ) > $now || 'visit' === (string) ( $r['kind'] ?? '' )
				|| in_array( strtolower( (string) ( $r['status'] ?? '' ) ), self::NOT_A_VISIT, true ) || self::is_look( $title, $look ) ) {
				continue;
			}
			$out[] = array(
				'day'   => self::day_of( $start ),
				'title' => 'shared' === (string) ( $r['scope'] ?? '' ) || (int) ( $r['owner_user_id'] ?? 0 ) === $uid ? $title : '',
				'text'  => ' ' . self::fold( $title . ' ' . ( $r['location'] ?? '' ) . ' ' . mb_substr( (string) ( $r['body'] ?? '' ), 0, 400, 'UTF-8' ) ) . ' ',
			);
		}
		return $out;
	}

	/** The day on the calendar's own clock. */
	private static function day_of( int $t ): string {
		$zone = class_exists( 'ZSCH_Settings' ) && method_exists( 'ZSCH_Settings', 'default_tz' ) ? (string) ZSCH_Settings::default_tz() : 'UTC';
		try {
			return ( new DateTime( '@' . $t ) )->setTimezone( new DateTimeZone( $zone ) )->format( 'Y-m-d' );
		} catch ( \Exception $e ) {
			return gmdate( 'Y-m-d', $t );
		}
	}

	/* ------------------------------------------------------------------ who was visited */

	/**
	 * What to look for, for one customer: { number, house: how the house stands in a text, who: two words that name them, name:
	 * how the two stand in a text, or '' }, or null when there is nothing to look for. $towns: every word of the towns of all of them. PURE.
	 */
	public static function matcher( string $name, string $street, string $city, array $towns ): ?array {
		$house  = '';
		$number = '';
		$st     = self::fold( $street );
		if ( preg_match( '/(?:^| )(\d{2,6}) (?:(?:[nsew]|north|south|east|west) )?(\p{L}{3,})(?: (?!(?:' . self::STREET_KINDS . ')(?: |$))(\p{L}{2,}))?/u', $st, $m ) ) {
			$number = $m[1];
			$house  = '/ ' . $number . ' (?:(?:[nsew]|north|south|east|west) )?' . $m[2] . ( isset( $m[3] ) ? ' ' . $m[3] : '' ) . ' /u';
		} elseif ( preg_match( '/^(?:[\p{L} ]+ )?(\p{L}{4,}) (\d{1,5}\p{L}?)(?: |$)/u', $st, $m ) && ! in_array( $m[1], self::NO_STREET, true ) ) { // the number after the street
			$number = $m[2];
			$house  = '/ ' . $m[1] . ' ' . $number . ' /u';
		}
		$words = array_values( array_filter( explode( ' ', self::fold( $name ) ), static function ( $w ) {
			return '' !== $w && ! ctype_digit( $w ) && ! in_array( $w, self::NOBODY, true );
		} ) );
		$long  = array_filter( $words, static function ( $w ) { return strlen( $w ) >= 3; } );
		$who   = array();
		$name  = '';
		if ( array_diff( $long, $towns ) ) {
			if ( count( $words ) >= 2 ) { // both, however short one is: "Jo Example" is not every Example
				$who   = array( $words[0], $words[ count( $words ) - 1 ] );
				$short = min( strlen( $who[0] ), strlen( $who[1] ) );
				$name  = '/ (?:' . $who[0] . ' ' . ( $short >= 3 ? '(?:[\p{L}\p{N}]+ ){0,2}' : '' ) . $who[1] . '|' . $who[1] . ' ' . $who[0] . ') /u';
				$who   = $short >= 2 ? $who : array(); // an initial is no name
			} elseif ( strlen( $words[0] ) >= 7 && '' !== self::fold( $city ) ) {
				$who = array( $words[0], self::fold( $city ) );
			}
		}
		return '' === $house && ! $who ? null : array( 'number' => $number, 'house' => $house, 'who' => $who, 'name' => $name );
	}

	/**
	 * { matches: [ key => the last visit { day, title, why: address | name } and their count ], nothing: the keys there was nothing
	 * to look for } PURE.
	 *
	 * @param array $visits visits(), the newest first
	 */
	public static function match( array $visits, array $wanted ): array {
		$cities = array_values( array_unique( array_filter( array_map( static function ( $w ) { return self::fold( (string) ( $w['city'] ?? '' ) ); }, $wanted ), 'strlen' ) ) );
		$towns  = explode( ' ', implode( ' ', $cities ) );
		$towns = array_values( array_unique( array_filter( $towns, 'strlen' ) ) );
		$out   = array( 'matches' => array(), 'nothing' => array() );
		foreach ( $wanted as $w ) {
			$key = (string) ( $w['key'] ?? '' );
			$m   = self::matcher( (string) ( $w['name'] ?? '' ), (string) ( $w['street'] ?? '' ), (string) ( $w['city'] ?? '' ), $towns );
			if ( null === $m ) {
				$out['nothing'][] = $key;
				continue;
			}
			$city = self::fold( (string) ( $w['city'] ?? '' ) );
			$away = static function ( string $text ) use ( $city, $cities ): bool { // it stands with another of these towns, and not with theirs
				return '' !== $city && false === strpos( $text, ' ' . $city . ' ' ) && (bool) array_filter( $cities, static function ( $c ) use ( $text ) { return false !== strpos( $text, ' ' . $c . ' ' ); } );
			};
			foreach ( $visits as $v ) {
				if ( $v['day'] <= (string) ( $w['after'] ?? '' ) ) {
					break; // the older ones are before it too
				}
				$why = '' !== $m['house'] && false !== strpos( $v['text'], ' ' . $m['number'] . ' ' ) && preg_match( $m['house'], $v['text'] ) && ! $away( $v['text'] ) ? 'address' : '';
				if ( '' === $why && $m['who'] && false !== strpos( $v['text'], ' ' . $m['who'][0] . ' ' ) && false !== strpos( $v['text'], ' ' . $m['who'][1] . ' ' ) && ( '' === $m['name'] || preg_match( $m['name'], $v['text'] ) ) ) {
					$why = 'name';
				}
				if ( '' !== $why ) {
					$out['matches'][ $key ] = $out['matches'][ $key ] ?? array( 'count' => 0, 'day' => $v['day'], 'title' => $v['title'], 'why' => $why );
					$out['matches'][ $key ]['count']++;
				}
			}
		}
		return $out;
	}
}
