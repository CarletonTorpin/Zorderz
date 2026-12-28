<?php
/**
 * ZRP_Hang -- say it once: "three door-hanger routes in Port Marlow on Saturday from 9" is read whole and the Plan tab plans it.
 *
 *   ask bar       zdz_ask_launch_rows: a whole sentence that plans routes opens this app with the sentence (the launch option
 *                 `ask`); "plan routes" and "route planner" open it as they stand
 *   POST ask      { text, cut? } -> { ok, route: 'plan' | 'survey' | 'choose', where, read, plan }: the sentence box on Start.
 *                 With the trailer's front on the page, its own route is asked, and that one calls answer()
 *   answer()      what the Plan tab is to do with a door-hanger sentence: the form's values, the chips said back, and in plain
 *                 words what was not used or needs an answer first
 *
 * The reading is ZRP_Hang_Ask's fixed table and the ranking ZRP_Hang_Rank's; nothing here asks a model, and nothing is kept: a
 * sentence is read and forgotten. This file also brings the parts of the feature that stand on their own: gate codes on file
 * (ZRP_Gates), codes from invoices (ZRP_Invoice_Codes), and the settings and pack keys (ZRP_Hang_Admin).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ZRP_DIR . 'includes/class-zrp-words.php';
require_once ZRP_DIR . 'includes/class-zrp-hang-rank.php';
require_once ZRP_DIR . 'includes/zrp-hang-names.php';
require_once ZRP_DIR . 'includes/class-zrp-hang-ask.php';
require_once ZRP_DIR . 'includes/class-zrp-gates.php';
require_once ZRP_DIR . 'includes/class-zrp-invoice-codes.php';
require_once ZRP_DIR . 'includes/class-zrp-hang-admin.php';

class ZRP_Hang {

	/** The most characters of a sentence that are looked at. The reader reads the first ZRP_Words::MAX_CHARS; a thing ruled out after them is still seen. */
	const MAX_LOOK = 2000;

	public static function boot() {
		add_filter( 'zdz_ask_launch_rows', array( __CLASS__, 'launch_rows' ) );
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'verbs' ), 20 );
		add_action( 'zrp_rest_routes', array( __CLASS__, 'routes' ) );
		add_filter( 'zrp_boot', array( __CLASS__, 'boot_answer' ), 10, 2 );
		ZRP_Hang_Admin::boot();
	}

	public static function verbs( $caps ) {
		$caps = is_array( $caps ) ? $caps : array();
		$d    = ZRP_Gates::descriptor();
		$caps[ $d['verb'] ] = $d;
		return $caps;
	}

	public static function routes( $may ) {
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/ask', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_ask' ), 'permission_callback' => $may ) );
		ZRP_Invoice_Codes::routes();
	}

	/** For the page's first answer: may this person bring in codes from invoices here? */
	public static function boot_answer( $out, $uid = 0 ) {
		$out                  = is_array( $out ) ? $out : array();
		$out['invoice_codes'] = ZRP_Codes::ready() && zrp_user_is_admin( (int) $uid ) && ZRP_Invoice_Codes::available() ? 1 : 0;
		return $out;
	}

	/* ------------------------------------------------------------------ the ask bar */

	/** Can the ask bar match a row anywhere in a sentence, and hand the sentence to the app? */
	private static function bar_passes_ask() {
		return class_exists( 'ZDZ_Ask_Phrases' ) && method_exists( 'ZDZ_Ask_Phrases', 'can' ) && true === ZDZ_Ask_Phrases::can( 'anywhere' ) && true === ZDZ_Ask_Phrases::can( 'pass' );
	}

	/** The sentence row first, for somebody who can open the app; then "plan routes", with a day that was said; then the app's own names. */
	public static function launch_rows( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		$row  = array( 'ids' => array( ZRP_APP_ID ), 'require_verb' => false, 'ctx' => '', 'key' => '', 'icon' => 'route', 'cc' => '#009E73' );
		$re   = zrp_hang_ask_row_re();
		if ( '' !== $re && self::bar_passes_ask() && zrp_user_can_use( get_current_user_id() ) ) {
			$rows[] = array( 're' => $re, 'verb' => 'Plan routes in', 'anywhere' => true, 'pass' => 'ask' ) + $row;
		}
		$rows[] = array( 're' => '\bplan (?:(?:\d+|one|two|three|four|five|some|a few) )?(?:door[- ]?hang(?:er|ing)s? )?routes?\b', 'verb' => 'Plan', 'ctx' => 'period', 'key' => 'when' ) + $row;
		// with no "open" in front, the bar looks at the first 14 characters only: "drive-by surve" is enough
		$rows[] = array( 're' => '\b(route planner|drive-?by surve(?:y|$)|survey drive|neighbou?rhood survey|street survey)\b', 'verb' => 'Open' ) + $row;
		return $rows;
	}

	/* ------------------------------------------------------------------ POST ask */

	/** Does the sentence speak of a drive-by survey, and of nothing to hang? */
	private static function is_survey( $text ) {
		return (bool) preg_match( '/\b(?:drive[- ]?by|survey)\b/i', $text );
	}

	/** Is the sentence a door-hanger plan: hangers or flyers named, or the ask bar's own pattern for "plan three routes"? */
	private static function is_hangers( $text ) {
		$t = trim( zrp_said_fix( $text ) );
		if ( preg_match( '/\b(?:door[- ]?hang(?:er|ers|ing)|hang(?:ing)? (?:some )?(?:door )?hangers|flyers|fliers)\b/', $t ) ) {
			return true;
		}
		$re = zrp_hang_ask_row_re();
		return '' !== $re && preg_match( '/\b(?:routes?|walks?)\b/', $t ) && 1 === @preg_match( '/' . str_replace( '/', '\/', $re ) . '/i', $t );   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a business's own pattern (filter) may not compile; then the sentence is not one
	}

	/** The sentence box where no trailer stands on Start: a plan, a survey, or "choose" when the words name neither. */
	public static function rest_ask( WP_REST_Request $req ) {
		$text = $req->get_param( 'text' );
		$text = is_string( $text ) ? trim( mb_substr( $text, 0, self::MAX_LOOK ) ) : '';
		if ( '' === $text ) {
			return new WP_Error( 'empty', __( 'Say or type what to plan, "three door-hanger routes on Saturday" for example.', 'zorderz' ), array( 'status' => 400 ) );
		}
		$cut = ! empty( $req->get_param( 'cut' ) );
		if ( self::is_hangers( $text ) ) {
			return rest_ensure_response( self::answer( get_current_user_id(), $text, ZRP_Plan::today(), array( 'what' => 'hangers', 'where' => array( 'kind' => '', 'text' => '' ) ), self::zones(), $cut ) );
		}
		return rest_ensure_response( array( 'ok' => true, 'route' => self::is_survey( $text ) ? 'survey' : 'choose' ) );
	}

	private static function zones() {
		return class_exists( 'ZRP_Zones' ) && method_exists( 'ZRP_Zones', 'visible' ) ? (array) ZRP_Zones::visible( get_current_user_id() ) : array();
	}

	/* ------------------------------------------------------------------ what a sentence asks the Plan tab to do */

	/**
	 * `plan` = { area, count, date, start, hours, for, product, wishes, later, go, hold, asks, where_note, near_ok, day_open, ask_who,
	 * chips [ { k, text } : only what was said ], unread [ the person's own words that were not used ], unread_more, notes }. `go` only
	 * with a place and nothing in the way: a day that cannot be planned or was turned round ("not tomorrow") is asked about, never
	 * moved, and a number, a day or an hour left unread holds the plan too (`hold`: day | where | words). `asks` are the notes that
	 * ask the person for something, `where_note` the one that asks where.
	 *
	 * Who a route may be planned for is the Plan tab's own list (ZRP_REST::plan_boot). The name of a focus zone is that zone, by
	 * the zones' own rule; zones do not steer door-hanger routes, so the plan is made in the zone's town, and says so.
	 *
	 * $read: what the front's reader made of the sentence, passed back. $zs: the zones this person's searches use. $cut: the caller
	 * had to shorten the sentence (the ask bar hands over 300 characters at most).
	 */
	public static function answer( $uid, $text, $today, array $read, array $zs, $cut = false ) {
		$text   = mb_substr( (string) $text, 0, self::MAX_LOOK );   // any text may come: the time this takes stays short
		$boot   = ZRP_REST::plan_boot( (int) $uid, zrp_get_settings() );
		$people = (array) ( $boot['people'] ?? array() );
		$h      = ZRP_Hang_Ask::read( $text, $today, array( 'people' => $people, 'me' => (int) $uid ) );
		$low    = mb_strtolower( (string) preg_replace( '/[\x{2018}\x{2019}]/u', "'", ZRP_Words::utf8( $text ) ) );
		$ruled  = self::ruled_out( $h, $low, $people );
		if ( isset( $ruled['day'] ) ) {
			$h['date'] = '';
		}
		if ( isset( $ruled['for'] ) ) {
			$h['for'] = null;
		}
		if ( isset( $ruled['where'] ) ) {
			$h['where'] = array( 'kind' => '', 'text' => '' );
		}
		$z = self::zone_said( $h, $text, $zs );   // may change $h: a zone's own name is not a word that was not used
		$n = self::notes_of( $h, $z, $ruled );
		// a sentence longer than is read (here, or by the ask bar before it was handed over): what its end said is not known
		// ("... but not tomorrow"), so the plan waits for a press
		$cut = $cut || ! empty( $h['cut'] );
		if ( $cut ) {
			self::ask_first( $n, __( 'That was a long sentence, and its end was not read. Check the form, then Plan routes.', 'zorderz' ), 'words' );
		}
		$from_zone = self::product_of_zone( $h, $z['zone'], $n );
		if ( $h['later'] ) {
			$n['notes'][] = ZRP_Hang_Rank::not_yet( (array) $h['later'] );
		}
		$plan = array(
			'area'        => mb_substr( $n['area'], 0, 80 ),
			'count'       => (int) $h['count'],
			'date'        => (string) $h['date'],
			'start'       => $h['start'],
			'hours'       => $h['hours'],
			'for'         => $h['for'] ? (string) $h['for']['name'] : '',
			'product'     => $h['product'] ? (string) $h['product']['slug'] : '',
			'wishes'      => array_values( array_map( 'strval', $h['wishes'] ) ),
			'later'       => array_values( array_map( 'strval', $h['later'] ) ),
			'go'          => '' === $n['hold'],
			'hold'        => $n['hold'],
			'asks'        => $n['asks'],
			'where_note'  => $n['where_note'],
			// no place said and nothing else to ask: the page may use the ZIP the phone is in (plan/near)
			'near_ok'     => '' !== $n['where_note'] && 'where' === $n['hold'] && array( $n['where_note'] ) === $n['asks'] && ! $h['doubt'] && ! $cut,
			'day_open'    => isset( $ruled['day'] ) || in_array( 'day_two', $h['notes'], true ),   // the day said was ruled out: the page leaves the Day field empty
			'ask_who'     => array_intersect( array( 'who_two', 'who_more' ), $h['notes'] ) || isset( $ruled['for'] ),   // the page asks who, and checks nothing for "you" meanwhile
			'chips'       => self::chips( $h, $z['where'], $from_zone ),
			'unread'      => array_values( array_map( 'strval', $h['unread'] ) ),
			'unread_more' => (int) $h['unread_more'],
			'notes'       => $n['notes'],
		);
		return array( 'ok' => true, 'route' => 'plan', 'where' => $read['where'] ?? array( 'kind' => '', 'text' => '' ), 'read' => $read, 'plan' => $plan );
	}

	/** Lower case, letters, digits and apostrophes only, one space between words. */
	private static function plain( $s ) {
		return trim( (string) preg_replace( '/\s+/', ' ', preg_replace( '/[^a-z0-9\' ]+/', ' ', mb_strtolower( (string) $s ) ) ) );
	}

	/** The walker's name as it was said ("nicolas" for Nicholas), else their first name. */
	private static function name_said( array $h ) {
		return '' !== (string) ( $h['who_heard'] ?? '' ) ? (string) $h['who_heard'] : mb_strtolower( (string) strtok( (string) ( $h['for']['name'] ?? '' ), ' ' ) );
	}

	/**
	 * A thing ruled out or corrected AFTER it was said ("saturday is a no", "northtown is out", "for Sam, no wait, Terry"): day, for,
	 * where => what was said. Only the value right before those words is taken off the form, and the plan waits and says which. (A
	 * thing ruled out BEFORE it is said, "done with northtown", is turned round by the reader itself.) A second day or place said
	 * is asked about by itself.
	 */
	private static function ruled_out( array $h, $low, array $people ) {
		$ruled = array();
		if ( preg_match_all( "/\\b(?:is out|are out|'s out|is a no|'s a no|is done|'s done|was done|is off|'s off|is finished|is no good|'s no good|'s a bust|is a bust|'s off the table|is off the table|'s been done|has been done)\\b/u", $low, $mm, PREG_OFFSET_CAPTURE ) ) {
			$said = array(
				'day'   => '' !== $h['date'] ? self::plain( preg_replace( '/^(?:on|for|by|this|next)\s+/', '', mb_strtolower( (string) $h['day_said'] ) ) ) : '',
				'for'   => $h['for'] ? self::name_said( $h ) : '',
				'where' => mb_strtolower( (string) $h['where']['text'] ),
			);
			foreach ( $mm[0] as $hit ) {
				// the value said right before them, an adverb at most between ("northtown really is out"); "Sam is off" with Sam not
				// the walker rules out nothing
				$lead = trim( (string) preg_replace( '/\s+(?:really|definitely|totally|now|also|too|just)$/', '', self::plain( substr( $low, 0, (int) $hit[1] ) ) ) );
				foreach ( $said as $kind => $v ) {
					if ( '' !== $v && preg_match( '/(?:^|\s)' . preg_quote( $v, '/' ) . '$/u', $lead ) ) {
						$ruled[ $kind ] = 'day' === $kind ? (string) $h['day_said'] : ( 'for' === $kind ? (string) $h['for']['name'] : (string) $h['where']['text'] );
					}
				}
			}
		}
		if ( $h['for'] && self::walker_changed( $h, $low, $people ) ) {
			$ruled['for'] = (string) $h['for']['name'];
		}
		return $ruled;
	}

	/** Words that may follow a correcting word and are no name ("for Sam, actually make them short"). */
	const NO_NAME = 'make|makes|them|it|its|this|that|these|those|the|a|an|to|for|on|in|at|by|with|and|or|but|so|then|is|are|was|be|works?|better|best|short|long|shorter|longer|more|less|fewer|ones?|late|notice|time|again|please|today|tomorrow|tonight|morning|afternoon|evening|week|weekend|next|day|days|[a-z]*day|sat|sun|mon|tue|tues|wed|thu|thur|thurs|fri|one|two|three|four|five|six|\d+|we|i|you|they|he|she|lets|let|do|go|start|plan|route|routes|walk|walks|zip|area|place|town|city|instead|also|too|just|really|no|not|yes|ok|okay|sure|thanks|mean|meant|wait';

	/** Surnames that are ordinary words too: one of these after a first name is no surname ("for sam early"). */
	const WORD_NAMES = '[a-z]*day|today|tomorrow|tonight|morning|afternoon|evening|early|late|later|soon|now|park|ride|hill|hills|lane|street|road|way|wood|woods|green|brown|white|black|young|king|long|short|best|bell|day|may|june|march|april|august|rose|price|cash|hall|wall|field|fields|ford|bush|stone|rich|west|east|north|south|small|little|hunt|walker|walk|page|post|cook|baker|miller';

	/**
	 * Was the walker changed after the name was said? Another person on the list named after them, another person's surname right
	 * after the first name ("for nicolas example" with Nicholas Test and Nicolas Example), or a correcting word and a name ("for Sam in
	 * Northtown, actually Pat"), whether that name is on the list or not. Then who walks it is asked.
	 */
	private static function walker_changed( array $h, $low, array $people ) {
		$name = self::name_said( $h );
		$at   = '' === $name ? false : mb_strpos( $low, $name );
		if ( false === $at ) {
			return false;
		}
		$after  = mb_substr( $low, $at + mb_strlen( $name ) );
		$last   = function ( $full ) { return mb_strtolower( trim( (string) strrchr( ' ' . trim( (string) $full ), ' ' ) ) ); };
		$places = null;
		foreach ( $people as $p ) {
			$first = mb_strtolower( (string) strtok( (string) ( $p['name'] ?? '' ), ' ' ) );
			if ( '' !== $first && $first !== $name && preg_match( '/\b' . preg_quote( $first, '/' ) . '\b/u', $after ) ) {
				return true;
			}
			$sur = $last( $p['name'] ?? '' );
			if ( mb_strlen( $sur ) < 2 || $sur === $last( $h['for']['name'] ) || ! preg_match( '/^\s*' . preg_quote( $sur, '/' ) . '\b/u', $after ) || preg_match( '/^(?:' . self::WORD_NAMES . ')$/', $sur ) ) {
				continue;
			}
			$places = null === $places ? ZRP_Hang_Ask::places() : $places;
			if ( ! isset( $places[ $sur ] ) ) {
				return true;
			}
		}
		return (bool) preg_match( '/\b(?:actually|i mean|i meant|no wait|scratch that|nah|make that|make it|or rather|rather|sorry|correction|nope|oops)\b[\s,\-]+(?:it\'?s\s+|for\s+)?(?!(?:' . self::NO_NAME . ')\b)[a-z]{2,}/u', $after );
	}

	/** Words that turn the zone's name round, or that only lead into it, right before it: a pattern. */
	private static function zone_turned( $name ) {
		return '/\b(?:' . ZRP_Hang_Ask::NOT . ')\s+(?:(?:in|on|for|near|around|by|of|the|this)\s+){0,3}' . preg_quote( mb_strtolower( (string) $name ), '/' ) . '(?:\s+zone)?/u';
	}

	/**
	 * The focus zone a sentence means, if any: { zone, where: how the place is said back, area: what the Where box gets, note, asks,
	 * also: the label of a zone said beside a place }. $h is changed: the zone's own name is no word that was not used, and a zone
	 * that was turned round ("not in the Pine Ridge zone") goes among those that may have mattered.
	 */
	private static function zone_said( array &$h, $text, array $zs ) {
		$area = (string) $h['where']['text'];
		$out  = array( 'zone' => null, 'where' => $area, 'area' => $area, 'note' => '', 'asks' => false, 'also' => '' );
		if ( ! $zs || ! class_exists( 'ZRP_Zones' ) ) {
			return $out;
		}
		$kind = (string) $h['where']['kind'];
		$low  = mb_strtolower( $text );
		$zone = ZRP_Zones::named( $zs, 'place' === $kind ? $area : '', $text );
		$turn = '';
		if ( $zone && preg_match( self::zone_turned( $zone['name'] ), $low, $m ) ) {
			$turn = $m[0];
			$zone = null;
		}
		if ( $zone && 'zip' !== $kind ) {
			$out['zone']  = $zone;
			$out['where'] = ZRP_Zones::label( $zone['name'] );
			$out['area']  = trim( (string) ( $zone['city'] ?? '' ) );
			$out['asks']  = '' === $out['area'];
			$out['note']  = '' !== $out['area']
				/* translators: 1: a town, 2: a zone, "Pine Ridge zone" */
				? sprintf( __( 'Zones do not steer door-hanger routes yet: planned near %1$s, the town of the %2$s.', 'zorderz' ), $out['area'], $out['where'] )
				/* translators: 1: a zone, "Pine Ridge zone", 2: what the business calls a postal code ("ZIP") */
				: sprintf( __( 'The %1$s has no town marked on it yet. Say the town or the %2$s.', 'zorderz' ), $out['where'], ZRP_Plan::postcode() );
			// the zone's own name is not a word that was not used, nor is its number one that may have mattered ("Block 9"); what else stood
			// beside it still is ("near 4100 Example Dr in the Pine Ridge zone")
			$name        = mb_strtolower( (string) $zone['name'] );
			$rest        = function ( $u ) use ( $name ) {
				$u = mb_strtolower( (string) $u );
				$u = false !== strpos( $name, $u ) ? '' : str_replace( $name, ' ', $u );
				return trim( (string) preg_replace( '/\s+/', ' ', preg_replace( '/\b(?:the|zone|in|near|around)\b/', ' ', $u ) ) );
			};
			$turned      = array_map( $rest, $h['turned'] );   // a wish turned round ("no big lots") still holds the plan
			$h['unread'] = array_values( array_filter( array_map( $rest, $h['unread'] ), 'strlen' ) );
			$h['doubt']  = array_values( array_filter( array_map( $rest, $h['doubt'] ), function ( $d ) use ( $turned ) { return '' !== $d && ( in_array( $d, $turned, true ) || ZRP_Hang_Ask::may_matter( $d ) ); } ) );
			$h['notes']  = array_values( array_diff( $h['notes'], array( 'place_guess' ) ) );   // the zone is the place: nothing was guessed
		}
		// "the Pine Ridge zone and Northtown", or a ZIP and a zone: which was meant is asked. The sentence is looked through on its own:
		// given the place, named() only finds a zone called after it
		if ( '' === $turn && '' !== (string) $h['where']['text'] && ( 'zip' === $kind || ( ! $zone && 'place' === $kind ) ) ) {
			$also = 'zip' === $kind && $zone ? $zone : ZRP_Zones::named( $zs, '', $text );
			if ( $also && false === strpos( mb_strtolower( (string) $also['name'] ), mb_strtolower( (string) $h['where']['text'] ) ) && ! preg_match( self::zone_turned( $also['name'] ), $low ) ) {
				$out['also'] = ZRP_Zones::label( $also['name'] );
			}
		}
		if ( '' !== $turn ) {
			foreach ( array( 'unread', 'doubt' ) as $k ) {
				$h[ $k ] = array_values( array_unique( array_merge( array( $turn ), $h[ $k ] ) ) );   // said back once
			}
			if ( 'place' === $kind && '' !== $area && false !== strpos( $turn, mb_strtolower( $area ) ) ) {
				$out['area']  = '';   // the reader took the zone's name for a place, and it was ruled out
				$out['where'] = '';
			}
		}
		return $out;
	}

	/** A note that needs an answer first: said, listed among those that ask, and the plan waits (a day before a place before words). */
	private static function ask_first( array &$n, $words, $hold ) {
		$n['notes'][] = $words;
		$n['asks'][]  = $words;
		if ( '' === $n['hold'] || ( 'day' === $hold && 'day' !== $n['hold'] ) ) {
			$n['hold'] = $hold;
		}
	}

	/** The notes in plain words, and why the plan does not start by itself: { notes, asks, hold, area, where_note }. */
	private static function notes_of( array $h, array $z, array $ruled ) {
		$n    = array( 'notes' => array(), 'asks' => array(), 'hold' => '', 'area' => $z['area'], 'where_note' => '' );
		$zone = $z['zone'];
		$said = (string) $h['where']['text'];
		$day  = (string) $h['day_said'];
		$two  = false;   // two places were said
		if ( '' !== $z['note'] ) {
			$n['notes'][] = $z['note'];
			if ( $z['asks'] ) {
				$n['asks'][] = $z['note'];
			}
		}
		$codes = '' !== $z['also'] ? array_merge( $h['notes'], array( 'zone_and_place' ) ) : $h['notes'];
		foreach ( $codes as $code ) {
			switch ( $code ) {
				case 'count_max':
					/* translators: 1: the most routes a plan has, 2: how many were asked for */
					$n['notes'][] = sprintf( __( '%1$d routes at a time is the most: %1$d planned, not %2$d.', 'zorderz' ), ZRP_Plan::MAX_COUNT, (int) $h['count_said'] );
					break;
				case 'one_place':
					$places = array_values( array_filter( array_map( 'strval', array_merge( array( $said ), $h['more_places'] ) ), 'strlen' ) );
					self::ask_first( $n, count( $places ) > 1
						/* translators: %s: the places, "Northtown and Exampleton" */
						? sprintf( __( 'Places said: %s. One place at a time: put the one you want in the Where box, then Plan routes.', 'zorderz' ), ZRP_Hang_Rank::listed( $places ) )
						: __( 'More than one place was said. Put the one you want in the Where box, then Plan routes.', 'zorderz' ), 'where' );
					$n['area'] = '';   // the Where box is left empty: the first place said may be the one taken back
					$two       = true;
					break;
				case 'zip_and_place':
					/* translators: 1: a ZIP code, 2: a place */
					self::ask_first( $n, sprintf( __( 'Both %1$s and %2$s were said. Put the one you want in the Where box, then Plan routes.', 'zorderz' ), $said, ZRP_Hang_Rank::listed( $h['more_places'] ) ), 'where' );
					$n['area'] = '';
					$two       = true;
					break;
				case 'zone_and_place':
					/* translators: 1: a zone, "Pine Ridge zone", 2: a place */
					self::ask_first( $n, sprintf( __( 'Both the %1$s and %2$s were said. Check the Where box, then Plan routes.', 'zorderz' ), $z['also'], $said ), 'where' );
					break;
				case 'place_glued':
					if ( ! $zone ) {
						/* translators: 1: a place, 2: the words it stood in */
						self::ask_first( $n, sprintf( __( '“%1$s” was said as part of “%2$s”. Check the Where box, then Plan routes.', 'zorderz' ), $said, $h['glued'] ), 'where' );
					}
					break;
				case 'place_guess':
					if ( ! $zone ) {
						/* translators: %s: a place as it was said */
						self::ask_first( $n, sprintf( __( 'Is “%s” the place? It is not one this app knows. Check the Where box, then Plan routes.', 'zorderz' ), $said ), 'where' );
					}
					break;
				case 'day_mismatch':
					/* translators: %s: a day as it was said */
					self::ask_first( $n, sprintf( __( 'The day said (“%s”) names a weekday that is not that date. Pick the day, then Plan routes.', 'zorderz' ), $day ), 'day' );
					break;
				case 'day_out_of_range':
					/* translators: 1: a day as it was said, 2: how many days ahead a plan may be */
					self::ask_first( $n, sprintf( __( 'The day said (“%1$s”) has gone by, or is more than %2$d days ahead. Pick the day, then Plan routes.', 'zorderz' ), $day, ZRP_Plan::MAX_AHEAD ), 'day' );
					break;
				case 'day_two':
					$other = (string) $h['day_two'];
					self::ask_first( $n, '' === $other || mb_strtolower( $day ) === mb_strtolower( $other )
						/* translators: %s: a day as it was said */
						? sprintf( __( 'The day (“%s”) was said more than once, with other words. Pick the day, then Plan routes.', 'zorderz' ), $day )
						/* translators: 1 and 2: two days as they were said */
						: sprintf( __( 'Two days were said (“%1$s” and “%2$s”). Pick the day, then Plan routes.', 'zorderz' ), $day, $other ), 'day' );
					break;
				case 'day_unread':
					/* translators: %s: a day as it was said */
					self::ask_first( $n, sprintf( __( 'The day said (“%s”) is not a day on the calendar. Pick the day, then Plan routes.', 'zorderz' ), $day ), 'day' );
					break;
				case 'day_not':
					/* translators: %s: a day turned round as it was said, "not tomorrow" */
					self::ask_first( $n, sprintf( __( 'You said “%s”. Pick the day you do want, then Plan routes.', 'zorderz' ), $day ), 'day' );
					break;
				case 'who_more':
					/* translators: %s: the words that named them */
					$n['notes'][] = sprintf( __( 'More than one person was named (“%s”). Pick who walks it on the route\'s card.', 'zorderz' ), $h['who_said'] );
					break;
				case 'who_two':
					$n['notes'][] = __( 'More than one person has that first name. Pick who walks it on the route\'s card.', 'zorderz' );
					break;
				case 'start_moved':
					/* translators: three hours of the day */
					$n['notes'][] = sprintf( __( 'Walks start between %1$s and %2$s: %3$s used.', 'zorderz' ), ZRP_Words::hour( ZRP_Plan::START_MIN ), ZRP_Words::hour( ZRP_Plan::START_MAX ), ZRP_Words::hour( $h['start'] ) );
					break;
				case 'start_hour':
					/* translators: %s: an hour of the day */
					$n['notes'][] = sprintf( __( 'Walks start on the hour: %s used.', 'zorderz' ), ZRP_Words::hour( $h['start'] ) );
					break;
				case 'hours_max':
					/* translators: %s: a number of hours */
					$n['notes'][] = sprintf( __( 'A walk is %1$s hours at most: %1$s hours used.', 'zorderz' ), ZRP_Words::length( ZRP_Plan::MAX_HOURS ) );
					break;
				case 'hours_near':
					/* translators: 1: the lengths there are, "1, 1.5, 2, 3, or 4", 2: the one that is used */
					$n['notes'][] = sprintf( 1.0 === (float) $h['hours'] ? __( 'Walks are %1$s hours long: %2$s hour used.', 'zorderz' ) : __( 'Walks are %1$s hours long: %2$s hours used.', 'zorderz' ), ZRP_Hang_Rank::listed( array_map( array( 'ZRP_Words', 'length' ), ZRP_Plan::HOURS ), 'or' ), ZRP_Words::length( $h['hours'] ) );
					break;
			}
		}
		if ( isset( $ruled['day'] ) ) {
			$was = $n['hold'];
			/* translators: %s: a day as it was said */
			self::ask_first( $n, sprintf( __( 'You said “%s”, then ruled it out or changed it. Pick the day you want, then Plan routes.', 'zorderz' ), $ruled['day'] ), 'day' );
			$n['hold'] = 'where' === $was ? 'where' : $n['hold'];
		}
		if ( isset( $ruled['for'] ) ) {
			/* translators: %s: a person's name */
			$n['notes'][] = sprintf( __( 'You said “%s”, then ruled it out or changed it. Pick who walks it on the route\'s card.', 'zorderz' ), $ruled['for'] );
		}
		if ( '' === $n['area'] && ! $zone && ! $two ) {
			$off = isset( $ruled['where'] ) ? $ruled['where'] : self::place_ruled( $h['unread'] );
			if ( '' !== $off ) {
				/* translators: 1: a place as it was said, 2: what the business calls a postal code ("ZIP") */
				self::ask_first( $n, sprintf( __( '“%1$s” was said with words that may rule it out, so no place is planned. Say the town or the %2$s you want, or type it in the box below.', 'zorderz' ), $off, ZRP_Plan::postcode() ), 'where' );
			} else {
				self::ask_first( $n, sprintf( /* translators: %s: what the business calls a postal code ("ZIP") */ __( 'Where? Say the town or the %s, or type it in the box below.', 'zorderz' ), ZRP_Plan::postcode() ), 'where' );
				$n['where_note'] = end( $n['notes'] );
			}
		} elseif ( '' === $n['area'] && '' === $n['hold'] ) {
			$n['hold'] = 'where';
		}
		// a number, a day or an hour among the words that were not used may have mattered ("2 for Sam", "near 4100 Example Dr",
		// "yesterday"): the plan waits for a press rather than start on a guess
		if ( $h['doubt'] && '' === $n['hold'] ) {
			/* translators: %s: the words, each in quotation marks */
			self::ask_first( $n, sprintf( __( 'Not understood, and it may matter: %s. Check the form, then Plan routes.', 'zorderz' ), '“' . implode( '”, “', array_map( 'strval', $h['doubt'] ) ) . '”' ), 'words' );
		}
		return $n;
	}

	/** The place among the words that were not used, in a phrase that starts with words that turn round what follows ("done with northtown"); '' when none. */
	private static function place_ruled( array $unread ) {
		$places = null;
		foreach ( $unread as $u ) {
			$u = mb_strtolower( (string) $u );
			if ( ! preg_match( '/^(?:' . ZRP_Hang_Ask::NOT . ')\b/u', $u ) ) {
				continue;
			}
			$first = preg_match( '/' . ZRP_Hang_Ask::zip_re() . '/', $u, $m, PREG_OFFSET_CAPTURE ) ? array( $m[1][1], ZDZ_Postcode::kept( $m[1][0] ) ) : null;
			$places = null === $places ? ZRP_Hang_Ask::places() : $places;
			foreach ( $places as $k => $p ) {
				if ( mb_strlen( (string) $k ) >= 4 && preg_match( '/\b' . preg_quote( (string) $k, '/' ) . '\b/u', $u, $m, PREG_OFFSET_CAPTURE ) && ( null === $first || $m[0][1] < $first[0] ) ) {
					$first = array( $m[0][1], (string) $p['name'] );
				}
			}
			if ( $first ) {
				return (string) $first[1];
			}
		}
		return '';
	}

	/** With no product said, the one the focus zone promotes (only the zone that is the place planned). Was it taken from there? */
	private static function product_of_zone( array &$h, $zone, array &$n ) {
		$slug = ! $h['product'] && $zone ? ZRP_Hang_Rank::product_of_text( ZRP_Zones::promotes( $zone ) ) : '';
		if ( '' === $slug ) {
			return false;
		}
		$h['product'] = array( 'slug' => $slug, 'label' => (string) ZRP_Hang_Ask::products()[ $slug ]['label'] );
		/* translators: 1: a product, 2: a zone, "Pine Ridge zone" */
		$n['notes'][] = sprintf( __( 'Planned for %1$s, which the %2$s promotes.', 'zorderz' ), $h['product']['label'], ZRP_Zones::label( $zone['name'] ) );
		return true;
	}

	/** What was understood, only what was said: [ { k, text, key? } ]. A product the zone gave was not said: its note says where it came from. */
	private static function chips( array $h, $where, $from_zone ) {
		$chips = array();
		$add   = function ( $k, $text, $more = array() ) use ( &$chips ) { $chips[] = array( 'k' => $k ) + $more + array( 'text' => (string) $text ); };
		if ( $h['count_said'] ) {
			/* translators: %d: how many routes */
			$add( 'count', sprintf( _n( '%d route', '%d routes', (int) $h['count'], 'zorderz' ), (int) $h['count'] ) );
		}
		if ( '' !== (string) $where ) {
			$add( 'area', $where );
		}
		if ( '' !== $h['date'] ) {
			$add( 'date', ZRP_Words::day( $h['date'] ) );
		}
		if ( null !== $h['hours'] || null !== $h['start'] ) {
			$add( null !== $h['hours'] ? 'hours' : 'start', implode( ' ', array_filter( array(
				/* translators: %s: a number of hours */
				null !== $h['hours'] ? sprintf( __( '%s h', 'zorderz' ), ZRP_Words::length( $h['hours'] ) ) : '',
				/* translators: %s: an hour of the day */
				null !== $h['start'] ? sprintf( __( 'from %s', 'zorderz' ), ZRP_Words::hour( $h['start'] ) ) : '',
			), 'strlen' ) ) );
		}
		if ( $h['for'] ) {
			/* translators: %s: a person's name */
			$add( 'for', sprintf( __( 'for %s', 'zorderz' ), $h['for']['name'] ) );
		}
		if ( $h['product'] && ! $from_zone ) {
			$add( 'product', $h['product']['label'] );
		}
		$known = ZRP_Hang_Rank::wishes();
		foreach ( $h['wishes'] as $k ) {
			$add( 'wish', $known[ $k ][0], array( 'key' => (string) $k ) );
		}
		return $chips;
	}
}
