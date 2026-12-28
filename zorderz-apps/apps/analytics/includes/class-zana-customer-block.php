<?php
/**
 * ZANA_Customer_Block — what is on file for the customer a question names, for "What do we have on file for Alex
 * Example?", "What is Example Co's phone?", "Write Alex Example an email about their estimate."
 *
 *   1. whose name      asked(): a phrase that is about one customer, with a name written in capitals or, when that name is
 *                      surely on file, without. A first name alone, "her", or "yes" takes the customer the chat was
 *                      already talking about. Never somebody who works here, a town, or a product.
 *   2. which customer  matches(): the names on the site's own copy of the billing system, spelling forgiven. A name the
 *                      platform's own rule would not open a contact card for (ZDZ_Contact_Bridge::full_disclosure_ok) is
 *                      only ever a "Did you mean …?", and two customers of one name are a "Which one?": both are answered
 *                      here by rule (route()), so nobody's details stand under another person's name.
 *   3. what is on file  block(): asked of the apps through the platform's verbs (contact.lookup, estimate.lookup,
 *                      lead.lookup, survey.lookup), so each app decides what this person may see; the lines of the newest
 *                      documents from the document view (ZANA_Invoice_Doc), which decides the same for each document; the
 *                      CRM's leads and notes from the site's copy, for someone who may list every customer, or a
 *                      salesperson for a customer of their own (then without any amount).
 *
 * It goes to the model as fenced data: the Ai router codes names, phones, emails, and streets in it like in everything
 * else. A name the router's coder does not know and the person did not write is not written there at all. Never for the
 * shared device, Demo Mode, a totals-only account, or in Privacy View.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Customer_Block {

	/** Documents listed, how many of them with their lines, and lines of each. */
	const DOCS      = 12;
	const DOCS_FULL = 3;
	const LINES     = 25;

	/** Seconds after which no further document is read for its lines. */
	const DOC_SECONDS = 10;

	/** Notes from the CRM, and characters of one. */
	const NOTES      = 8;
	const NOTE_CHARS = 400;

	/** Names offered when more than one could be meant. */
	const OFFERED = 6;

	/** A first word that makes a phrase no name. */
	const NOT_FIRST = 'is|are|was|were|do|does|did|has|have|had|can|could|will|would|should|may|not|no|yes|about|with|from|the|a|an|my|our|your|his|her|their|its|this|that|these|those|all|every|each|any|anything|some|something|it|them|him|me|us|you|we|i|they|he|she|how|what|when|where|who|which|why|if|whether|and|or|of|to|for|in|on|at|by|emails?|mails?|messages?|invoices?|estimates?|quotes?|bids?|jobs?|customers?|clients?|leads?|projects?|photos?|pictures?|files?|documents?|routes?|orders?|payments?|reviews?|surveys?|people|person|someone|somebody|anyone|anybody|everyone|everybody|nobody|tomorrow|today|yesterday|tonight|next|last|new|old|open|unpaid|overdue|more|most|top|best|both|one|two|three|please|available|there|here|working|going|doing|being|sales|revenue|business|company|team|office|weather|schedule|calendar|time|price|prices';

	/** Injected in tests: callable( verb, args ) => the verb's answer; names on file; CRM rows; one document. */
	public static $invoke = null;
	public static $names  = null;
	public static $crm    = null;
	public static $doc    = null;
	/** Injected in tests: the names of the people who work here. */
	public static $team   = null;

	/** What route() worked out for this turn, for data_context(). */
	private static $turn = null;

	public static function init(): void {
		add_filter( 'zdz_analytics_data_context', array( __CLASS__, 'data_context' ), 18, 4 );
	}

	/* ─────────────────────────── whose name ─────────────────────────── */

	/** Lower case, no accents, words and single spaces only. */
	public static function norm( $s ): string {
		$s = str_replace( array( "\u{2019}", "\u{2018}" ), "'", (string) $s );
		$s = function_exists( 'zdz_remove_accents_safe' ) ? zdz_remove_accents_safe( $s ) : ( function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s );
		$s = (string) preg_replace( '/\'s\b/u', '', mb_strtolower( $s ) );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', str_replace( "'", '', $s ) ) );
	}

	/** The phrases a customer is asked about with; %N stands for the name. */
	private static function phrases(): array {
		$doc = '(?:e-?mails?(?: address)?|phones?(?: numbers?)?|cell|mobile|numbers?|address(?:es)?|contact(?: info(?:rmation)?| details)?|details|info|estimates?|quotes?|invoices?|bills?|jobs?|orders?|projects?|history|account|file|record|notes?|balance|surveys?|reviews?|city|town|last|latest|most recent|open|unpaid)';
		return array(
			'(?:on file|in (?:our|the) (?:records|system|files)|on record) (?:for|on|about) %N',
			'(?:what|anything|everything|all|whatever|info(?:rmation)?|details|records?|notes?|file|history) (?:(?:do|did|have) )?(?:(?:we|you|i) )?(?:(?:have|know|got|sell|sold) )?(?:for|on|about|of|with) %N',
			'%N\'s? ' . $doc,
			'(?:look up|lookup|pull up|search for|find(?: me)?|get me|bring up|check) (?:the )?(?:customer |client |contact )?%N',
			'(?:phone(?: number)?|number|e-?mail(?: address)?|address|contact(?: info(?:rmation)?| details)?|estimates?|quotes?|invoices?|jobs?|balance) (?:for|of|from) %N',
			'who(?: is|\'s) %N',
			'tell me (?:everything |all |more )?about %N',
			'(?:when|how often|how long ago) (?:did|have|was) (?:we|i) (?:last |first |ever )?(?:work(?:ed)? (?:with|for|at)|see[n]?|visit(?:ed)?|bill(?:ed)?|invoiced?|quoted?|talk(?:ed)? (?:to|with)|contact(?:ed)?|call(?:ed)?) %N',
			'(?:what|when|how much|how many|why|where) (?:did|does|has|have|is|was) %N (?:buy|bought|order|ordered|get|got|purchased?|spen[dt]|pay|paid|owe|owed|want(?:ed)?|ask(?:ed)?|need(?:ed)?|accept(?:ed)?|call(?:ed)?)',
			'(?:does|has|have|did|is|was) %N (?:still )?(?:owe|owed|paid|pay|accept(?:ed)?|sign(?:ed)?|buy|bought|order(?:ed)?|an? customer|left?|leave|get|got|approved?)',
			'(?:did|have|had) (?:we|i) (?:ever )?(?:sell|sold|bill|billed|invoice|invoiced|quote|quoted|do|done|install|installed)(?: anything| work| a job)? (?:to|for|with)? ?%N',
			'(?:write|draft|compose|send|prepare|type) (?:an? |the )?(?:short |quick |friendly |polite |check-in |follow-?up |thank[- ]you |new )*(?:e-?mail|letter|note|message|text|reply|reminder|follow-?up)? ?(?:to |for )%N',
			'(?:write|draft|send|drop) %N (?:an? |the )(?:[\p{L}-]+ ){0,3}(?:e-?mail|letter|note|message|text|reply|reminder|follow-?up)',
			'(?:e-?mail|write to|follow up with|reach out to|reply to|respond to|check in with|thank|remind) %N',
			'(?:customer|client|homeowner) (?:named |called )?%N',
		);
	}

	/**
	 * The customer a message is about: { name, sure, from } or null. sure: the name was written as a name in such a phrase, so
	 * that nothing found is worth saying; otherwise only a name on file counts. from: 'message' or 'chat' (the customer the
	 * chat was already talking about).
	 */
	public static function asked( string $message, array $history = array() ): ?array {
		$m = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( array( "\u{2019}", "\u{2018}" ), "'", $message ) ) );
		if ( '' === $m || strlen( $m ) > 1200 ) {
			return null;
		}
		$before = self::before( $history );
		$pick   = self::picked( $m, $before );
		if ( '' !== $pick ) {
			return array( 'name' => $pick, 'sure' => true, 'from' => 'chat' );
		}
		if ( preg_match( '/\b(?:how many (?:customers|clients|jobs|invoices|estimates)|top \d+|by (?:city|town|month|year|salesperson)|(?:all|every|each) (?:customers?|clients?|jobs?|invoices?))\b/iu', $m ) ) {
			return null;   // about many
		}
		$cap  = '(?-i:\p{Lu}[\p{L}\'.-]*(?:(?: (?:&|and|of|de|del|della|der|van|von|la|le|di|da|bin|al|el|st\.?)){1,3}(?= \p{Lu}))?(?: \p{Lu}[\p{L}\'.-]*(?:(?: (?:&|and|of|de|del|della|der|van|von|la|le|di|da|bin|al|el|st\.?)){1,3}(?= \p{Lu}))?){0,4})';
		$low  = '[\p{L}][\p{L}\'.-]*(?: [\p{L}][\p{L}\'.-]*){0,2}?';
		$loose = null;
		foreach ( array( array( $cap, true ), array( $low, false ) ) as $way ) {
			foreach ( self::phrases() as $p ) {
				$end = $way[1] ? '(?![\p{L}])' : '(?=\'s\b|$|[?.!,;:]| (?:about|regarding|re|and|on file|in our|in the|for|yet|again|please|still|an?|the|to|that|who|when|this|last|buy|bought|order|owe|paid|pay|spend|get|got|want|need|accept)\b)';
				$rx  = '/(?<![\p{L}])' . str_replace( '%N', '(' . $way[0] . ')' . $end, $p ) . '/iu';
				if ( ! preg_match_all( $rx, $m, $all, PREG_SET_ORDER ) ) {
					continue;
				}
				foreach ( $all as $hit ) {
					$n = self::name_of( $way[1] ? (string) $hit[1] : (string) preg_replace( '/^(?:(?:what|what\'s|is|are|was|were|and|do|does|did|has|have|can|you|me|please|get|find|show|give|the|of|for) )+/iu', '', (string) $hit[1] ) );
					if ( '' === $n ) {
						continue;
					}
					$full = self::carried( $n, $before );
					if ( '' !== $full ) {
						return array( 'name' => $full, 'sure' => true, 'from' => 'chat' );
					}
					if ( $way[1] ) {
						return array( 'name' => $n, 'sure' => true, 'from' => 'message' );
					}
					$loose = $loose ?? array( 'name' => $n, 'sure' => false, 'from' => 'message' );
				}
			}
		}
		if ( null !== $loose ) {
			return $loose;
		}
		// "what is her phone", "write them an email": the customer named last, when only one was
		if ( $before && preg_match( '/\b(?:her|his|their|him|them|she|he|they|this customer|that customer|the customer)\b/iu', $m ) && count( $before['last'] ) === 1 ) {
			return array( 'name' => $before['last'][0], 'sure' => false, 'from' => 'chat' );
		}
		return null;
	}

	/** A phrase's words as a name, or '' when it is none (a word that starts no name, a staff member, a town, a product word, a month). */
	private static function name_of( string $s ): string {
		$s = trim( (string) preg_replace( '/\'s?$/u', '', trim( $s, " .,'-" ) ) );
		$s = trim( (string) preg_replace( '/^(?:mr|mrs|ms|miss|dr)\.? /iu', '', $s ) );
		$n = self::norm( $s );
		if ( strlen( $n ) < 3 || preg_match( '/^(?:' . self::NOT_FIRST . ')\b/u', $n ) ) {
			return '';
		}
		$words = explode( ' ', $n );
		$not   = class_exists( 'ZANA_Name_Variants' ) ? ZANA_Name_Variants::not_names() : array();
		$plain = array_filter( $words, function ( $w ) use ( $not ) { return ! isset( $not[ $w ] ) && ! isset( ZANA_Ledger_Periods::MONTHS[ $w ] ); } );
		if ( ! $plain ) {
			return '';
		}
		foreach ( self::team() as $t ) {
			$tw = explode( ' ', $t );
			if ( $t === $n || ( 1 === count( $words ) && in_array( $n, $tw, true ) ) ) {
				return '';   // somebody who works here
			}
		}
		if ( isset( ZANA_Ledger_Answers::cities()[ $n ] ) ) {
			return '';
		}
		if ( class_exists( 'ZDZ_Business_Profile' ) && self::norm( ZDZ_Business_Profile::name() ) === $n ) {
			return '';
		}
		return $s;
	}

	/** @return string[] the people who work here, normalised */
	private static function team(): array {
		$names = is_array( self::$team ) ? self::$team : ( class_exists( 'ZANA_LLM_Client' ) ? ZANA_LLM_Client::team_names() : array() );
		return array_values( array_filter( array_map( array( __CLASS__, 'norm' ), $names ) ) );
	}

	/** The names the last messages were about: { offered: written in bold by the last answer, last: the newest message that names somebody, all }. */
	private static function before( array $history ): array {
		$h   = array_values( array_filter( array_slice( $history, -8 ), 'is_array' ) );
		$out = array( 'offered' => array(), 'last' => array(), 'all' => array() );
		if ( ! $h ) {
			return array();
		}
		$bold = function ( string $t ): array {
			preg_match_all( '/\*\*(\p{Lu}[\p{L}\'.&-]*(?: [\p{L}\'.&-]+){1,4})\*\*/u', str_replace( "\u{2019}", "'", $t ), $b );
			return array_values( array_unique( array_filter( $b[1], function ( $n ) { return '' !== self::name_of( $n ); } ) ) );
		};
		$last = end( $h );
		if ( 'assistant' === ( $last['role'] ?? '' ) && preg_match( '/\?\s*$/', trim( (string) ( $last['content'] ?? '' ) ) ) ) {
			$out['offered'] = $bold( (string) $last['content'] );
		}
		foreach ( array_reverse( $h ) as $x ) {
			$t     = (string) ( $x['content'] ?? '' );
			$found = 'assistant' === ( $x['role'] ?? '' ) ? $bold( $t ) : array_filter( array( self::asked( $t )['name'] ?? '' ) );
			foreach ( $found as $n ) {
				$out['all'][ $n ] = true;
			}
			if ( $found && ! $out['last'] ) {
				$out['last'] = array_values( $found );
			}
		}
		$out['all'] = array_keys( $out['all'] );
		return $out;
	}

	/** The name chosen from those the last answer offered ("yes", "the second one", "Alex", "Alex Example"), or ''. */
	private static function picked( string $m, array $before ): string {
		$o = (array) ( $before['offered'] ?? array() );
		if ( ! $o || strlen( $m ) > 80 ) {
			return '';
		}
		if ( 1 === count( $o ) && preg_match( '/^(?:yes|yep|yeah|yup|correct|right|exactly|sure|ok(?:ay)?|that\'s (?:him|her|them|the one|right|it)|that one)\b/iu', $m ) ) {
			return $o[0];
		}
		if ( preg_match( '/^(?:the )?(first|second|third|fourth|fifth|sixth|last)(?: one)?[.!]?$/iu', $m, $x ) ) {
			$i = array( 'first' => 0, 'second' => 1, 'third' => 2, 'fourth' => 3, 'fifth' => 4, 'sixth' => 5, 'last' => count( $o ) - 1 )[ strtolower( $x[1] ) ];
			return (string) ( $o[ $i ] ?? '' );
		}
		$n   = ' ' . self::norm( $m ) . ' ';
		$hit = array_values( array_filter( $o, function ( $x ) use ( $n ) { return false !== strpos( $n, ' ' . self::norm( $x ) . ' ' ); } ) );
		if ( ! $hit && str_word_count( $m ) <= 3 ) {
			$hit = array_values( array_filter( $o, function ( $x ) use ( $n ) { return in_array( trim( $n ), explode( ' ', self::norm( $x ) ), true ); } ) );
		}
		return 1 === count( $hit ) ? $hit[0] : '';
	}

	/** One name alone ("Alex") that an earlier message wrote in full: the full name, when only one fits; '' otherwise. */
	private static function carried( string $name, array $before ): string {
		$n = self::norm( $name );
		if ( false !== strpos( $n, ' ' ) ) {
			return '';
		}
		$fit = array_values( array_filter( (array) ( $before['all'] ?? array() ), function ( $x ) use ( $n ) {
			$w = explode( ' ', self::norm( $x ) );
			return count( $w ) > 1 && in_array( $n, $w, true );
		} ) );
		return 1 === count( $fit ) ? $fit[0] : '';
	}

	/* ─────────────────────────── which customer ─────────────────────────── */

	/** Names on the site's copy: { id, name, city, rep, last_doc } one for each customer, town, and salesperson of a document. */
	private static function names(): array {
		if ( is_array( self::$names ) ) {
			return self::$names;
		}
		global $wpdb;
		$out = array();
		if ( ! is_object( $wpdb ) ) {
			return $out;
		}
		foreach ( array( 'invoices' => 'inv_date', 'estimates' => 'est_date' ) as $k => $d ) {
			$rows = $wpdb->get_results( "SELECT customer_id AS id, customer_name AS name, city, rep_code AS rep, MAX({$d}) AS last_doc FROM " . ZANA_Ledger_Store::table( $k ) . " WHERE customer_name <> '' AND vis_state <> 1 GROUP BY customer_id, customer_name, city, rep_code LIMIT 80000", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table and column names.
			ZANA_Ledger_Figures::db_ok();
			$out = array_merge( $out, is_array( $rows ) ? $rows : array() );
		}
		return $out;
	}

	/**
	 * The customers on file a name could mean, as far as this person may be told: { tier: exact | strong | weak | none,
	 * who: [ { id, name, city, own, last } ] }, the newest first. exact: every word asked for is a word of the name; strong:
	 * the platform's contact card would open for it; weak: only sounds or looks like it.
	 */
	public static function matches( string $asked, array $ctx ): array {
		$none = array( 'tier' => 'none', 'who' => array() );
		$all  = ZANA_Ledger_Access::may( $ctx, 'list' );
		if ( ! $all && ! ZANA_Ledger_Access::may( $ctx, 'doc_own' ) ) {
			return $none;
		}
		$n = self::norm( $asked );
		$w = explode( ' ', $n );
		if ( '' === $n ) {
			return $none;
		}
		$who = array();
		foreach ( self::names() as $r ) {
			$own = $ctx['codes'] && ZANA_Ledger_Access::rep_matches( (string) ( $r['rep'] ?? '' ), $ctx['codes'] );
			if ( ! $all && ! $own ) {
				continue;
			}
			$c   = self::norm( $r['name'] ?? '' );
			$key = (int) ( $r['id'] ?? 0 ) > 0 ? '#' . (int) $r['id'] : $c;
			if ( '' === $c ) {
				continue;
			}
			if ( ! isset( $who[ $key ] ) ) {
				$tier = self::tier( $n, $w, $c, (string) $r['name'], $asked );
				if ( '' === $tier ) {
					$who[ $key ] = false;
				} else {
					$who[ $key ] = array( 'id' => (int) ( $r['id'] ?? 0 ), 'name' => trim( (string) $r['name'] ), 'city' => '', 'own' => false, 'last' => '', 'tier' => $tier );
				}
			}
			if ( ! $who[ $key ] ) {
				continue;
			}
			$who[ $key ]['own'] = $who[ $key ]['own'] || $own;
			if ( (string) ( $r['last_doc'] ?? '' ) > $who[ $key ]['last'] || '' === $who[ $key ]['city'] ) {
				$who[ $key ]['last'] = max( $who[ $key ]['last'], (string) ( $r['last_doc'] ?? '' ) );
				$who[ $key ]['city'] = '' !== (string) ( $r['city'] ?? '' ) ? ZANA_Ledger_Figures::city_label( $r['city'] ) : $who[ $key ]['city'];
			}
		}
		$who = array_values( array_filter( $who ) );
		foreach ( array( 'exact', 'strong', 'weak' ) as $tier ) {
			$t = array_values( array_filter( $who, function ( $x ) use ( $tier ) { return $tier === $x['tier']; } ) );
			if ( ! $t ) {
				continue;
			}
			// the whole name before a longer one that holds it
			if ( 'exact' === $tier ) {
				$same = array_values( array_filter( $t, function ( $x ) use ( $n ) { return self::norm( $x['name'] ) === $n; } ) );
				$t    = $same ? $same : $t;
			}
			usort( $t, function ( $a, $b ) { return strcmp( $b['last'], $a['last'] ); } );
			return array( 'tier' => $tier, 'who' => 'weak' === $tier ? array_slice( $t, 0, 2 ) : $t );
		}
		return $none;
	}

	/** How sure one name on file is the one asked for: exact | strong | weak | ''. */
	private static function tier( string $n, array $w, string $c, string $name, string $asked ): string {
		$cw = explode( ' ', $c );
		if ( $n === $c || ! array_diff( $w, $cw ) ) {
			return 'exact';
		}
		if ( ! class_exists( 'ZDZ_Name_Match' ) ) {
			return '';
		}
		$al = (string) end( $w );
		$cl = (string) end( $cw );
		// a cheap look first: this runs over every name on file
		if ( 1 === count( $w ) ) {
			$near = array_filter( $cw, function ( $x ) use ( $al ) { return strlen( $x ) > 3 && strlen( $al ) > 3 && $x[0] === $al[0] && ZDZ_Name_Match::name_close( $x, $al ); } );
			return $near ? 'weak' : '';
		}
		if ( $al !== $cl && ! ZDZ_Name_Match::sounds_like( $al, $cl ) ) {
			return '';
		}
		$first = count( $cw ) > 1 && ( ZDZ_Name_Match::first_names_equivalent( $w[0], $cw[0] ) || ZDZ_Name_Match::sounds_like( $w[0], $cw[0] ) );
		if ( class_exists( 'ZDZ_Contact_Bridge' ) && method_exists( 'ZDZ_Contact_Bridge', 'full_disclosure_ok' ) && ZDZ_Contact_Bridge::full_disclosure_ok( $asked, $name ) ) {
			return 'strong';
		}
		return $first || $al === $cl ? 'weak' : '';
	}

	/* ─────────────────────────── the turn ─────────────────────────── */

	/** The accounts nothing here is for. */
	private static function closed( array $ctx ): bool {
		return $ctx['privacy_view'] || in_array( ZANA_Ledger_Access::why_not( $ctx, 'leads' ), array( 'signed_out', 'kiosk', 'demo', 'access_level' ), true );
	}

	/** "Did you mean …?" or "Which one?" for a name that is not surely one customer; null, and the turn goes on, otherwise. */
	public static function route( int $uid, string $message, array $history = array() ): ?string {
		self::$turn = null;
		try {
			$ctx = ZANA_Ledger_Access::context( $uid );
			if ( self::closed( $ctx ) ) {
				return null;
			}
			$a = self::asked( $message, $history );
			if ( null === $a ) {
				return null;
			}
			$found = self::matches( $a['name'], $ctx );
			// one word that only looks like a name on file may be no customer's at all ("tell me about …"): the model says so
			$vague = 'weak' === $found['tier'] && false === strpos( self::norm( $a['name'] ), ' ' );
			if ( 'chat' !== $a['from'] && $a['sure'] && ! $vague ) {
				$ask = self::question( $a['name'], $found );
				if ( null !== $ask ) {
					return $ask;
				}
			}
			self::$turn = array( 'uid' => $uid, 'message' => $message, 'asked' => $a, 'found' => $found );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: a customer could not be looked for (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
		}
		return null;
	}

	/**
	 * The question a "Did you mean …?" or "Which one?" of ours was about, with the name that was chosen in it, when a message
	 * only answers that; null otherwise. The turn then runs as if it had been asked so (an email is written, a card is drawn).
	 */
	public static function resume( string $message, array $history ): ?string {
		$h = array_values( array_filter( $history, 'is_array' ) );
		$n = count( $h );
		if ( $n < 2 || 'assistant' !== ( $h[ $n - 1 ]['role'] ?? '' ) || 'user' !== ( $h[ $n - 2 ]['role'] ?? '' ) ) {
			return null;
		}
		$said = trim( (string) $h[ $n - 1 ]['content'] );
		$ours = '/^' . str_replace( array( '%1\$s', '%2\$s' ), '.+', preg_quote( __( 'I found no customer called "%1$s". Did you mean %2$s?', 'zorderz' ), '/' ) ) . '$/su';
		$list = __( 'Which one do you mean?', 'zorderz' );
		if ( ! preg_match( $ours, $said ) && $list !== substr( $said, -strlen( $list ) ) ) {
			return null;
		}
		$name = self::picked( trim( str_replace( "\u{2019}", "'", $message ) ), self::before( $h ) );
		$q    = str_replace( array( "\u{2019}", "\u{2018}" ), "'", (string) $h[ $n - 2 ]['content'] );
		$a    = '' !== $name ? self::asked( $q ) : null;
		$at   = null !== $a ? mb_stripos( $q, $a['name'] ) : false;
		return false === $at ? null : mb_substr( $q, 0, $at ) . $name . mb_substr( $q, $at + mb_strlen( $a['name'] ) );
	}

	/** What the person is asked before anything is said about a customer, or null when one customer is meant. */
	public static function question( string $asked, array $found ): ?string {
		$who  = (array) $found['who'];
		$line = function ( array $x ): string {
			$n = trim( (string) preg_replace( '/[<>\[\]*_`~\\\\|]/', '', $x['name'] ) );
			return '**' . $n . '**' . ( '' !== $x['city'] ? ' (' . $x['city'] . ')' : '' );
		};
		$asked = trim( (string) preg_replace( '/[<>\[\]*_`~\\\\|]/', '', $asked ) );
		if ( 'weak' === $found['tier'] && 1 === count( $who ) ) {
			/* translators: 1: the name that was asked for, 2: a customer's name and town */
			return sprintf( __( 'I found no customer called "%1$s". Did you mean %2$s?', 'zorderz' ), $asked, $line( $who[0] ) );
		}
		if ( 'none' === $found['tier'] || 1 === count( $who ) ) {
			return null;
		}
		$list = "\n\n- " . implode( "\n- ", array_map( $line, array_slice( $who, 0, self::OFFERED ) ) );
		$more = count( $who ) - self::OFFERED;
		if ( $more > 0 ) {
			/* translators: %d: how many more customers */
			$list .= "\n- " . sprintf( _n( 'and %d more', 'and %d more', $more, 'zorderz' ), $more );
		}
		return ( 'weak' === $found['tier']
			/* translators: %s: the name that was asked for */
			? sprintf( __( 'I found no customer called "%s". These names are close:', 'zorderz' ), $asked )
			/* translators: %s: the name that was asked for */
			: sprintf( __( 'More than one customer fits "%s":', 'zorderz' ), $asked ) )
			. $list . "\n\n" . __( 'Which one do you mean?', 'zorderz' );
	}

	/** The chat's data seam: what is on file for the customer this turn is about. */
	public static function data_context( $data, $message = '', $user_id = 0, $context = array() ) {
		$data    = is_array( $data ) ? $data : array();
		$context = is_array( $context ) ? $context : array();
		$uid     = (int) $user_id;
		if ( ! empty( $context['signals']['web'] ) || ( function_exists( 'get_current_user_id' ) && (int) get_current_user_id() !== $uid ) ) {
			return $data;   // the verbs answer the signed-in person, so nobody else is served
		}
		try {
			$ctx = ZANA_Ledger_Access::context( $uid );
			if ( self::closed( $ctx ) ) {
				return $data;
			}
			$t = self::$turn;
			if ( ! is_array( $t ) || $t['uid'] !== $uid || $t['message'] !== (string) $message ) {
				$a = self::asked( (string) $message, (array) ( $context['history'] ?? array() ) );
				$t = null === $a ? null : array( 'asked' => $a, 'found' => self::matches( $a['name'], $ctx ) );
			}
			self::$turn = null;
			if ( null === $t || ( ! $t['asked']['sure'] && ! in_array( $t['found']['tier'], array( 'exact', 'strong' ), true ) ) ) {
				return $data;
			}
			$text = self::block( $t['asked'], $t['found'], $ctx );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: what is on file for a customer could not be read (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return $data;
		}
		if ( '' === $text ) {
			return $data;
		}
		$data['text']             = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . $text );
		$data['records']          = true;   // an amount that is not in it is not on file (ZANA_Answer_Check)
		$data['verified_figures'] = array_merge( (array) ( $data['verified_figures'] ?? array() ), ZANA_Copy_First::figures_in( $text ) );
		return $data;
	}

	/** One verb's answer for the signed-in person; null when no app gives it or it failed. */
	public static function ask( string $verb, array $args ): ?array {
		if ( is_callable( self::$invoke ) ) {
			$r = call_user_func( self::$invoke, $verb, $args );
			return is_array( $r ) ? $r : null;
		}
		if ( ! class_exists( 'ZDZ_Capabilities' ) || ! ZDZ_Capabilities::get( $verb ) ) {
			return null;
		}
		$r = ZDZ_Capabilities::invoke( $verb, $args );
		return is_array( $r ) && ( ! array_key_exists( 'success', $r ) || ! empty( $r['success'] ) ) ? $r : null;
	}

	/** One line of a record: no line break, no fence, no code of ours. */
	private static function t( $s, int $max = 200 ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[⟦⟧]/u', '', is_scalar( $s ) ? (string) $s : '' ) ) );
		return mb_strlen( $s ) > $max ? rtrim( mb_substr( $s, 0, $max - 1 ) ) . '…' : $s;
	}

	/** Is every word of the customer's name in this one? */
	private static function same( string $name, string $who ): bool {
		return ! array_diff( explode( ' ', self::norm( $who ) ), explode( ' ', self::norm( $name ) ) );
	}

	/** What is on file for one customer, as the model reads it. */
	public static function block( array $asked, array $found, array $ctx ): string {
		$one   = in_array( $found['tier'], array( 'exact', 'strong' ), true ) ? $found['who'][0] : null;
		$who   = $one ? $one['name'] : $asked['name'];
		$query = $one && 'exact' === $found['tier'] ? $one['name'] : $asked['name'];   // a near spelling keeps the platform's own check of whose card it is
		$out   = array();
		$seen  = false;

		// ── the contact card ──
		$c       = self::ask( 'contact.lookup', array( 'query' => $query ) );
		$card    = is_array( $c['contact'] ?? null ) ? $c['contact'] : array();
		$surely  = $card && empty( $c['closest_match'] ) && self::same( (string) ( $card['name'] ?? '' ), $who );
		$closest = $card && ! empty( $c['closest_match'] ) ? (string) ( $card['name'] ?? '' ) : '';
		if ( $card && ! $one && '' === $closest && empty( $c['closest_match'] ) ) {
			$who    = (string) ( $card['name'] ?? $who );   // only the CRM knows them, and the platform's check calls it the same person
			$surely = true;
		}
		$mail = '';
		if ( $surely ) {
			$seen = true;
			$bits = array();
			foreach ( array( 'company' => 'company', 'phone' => 'phone', 'email' => 'email', 'address' => 'address', 'city' => 'town', 'zip' => 'postal code' ) as $k => $said ) {
				$v = self::t( $card[ $k ] ?? '' );
				if ( '' !== $v && ( ! in_array( $k, array( 'city', 'zip' ), true ) || false === stripos( (string) ( $card['address'] ?? '' ), $v ) ) ) {
					$bits[] = $said . ' ' . $v;
				}
			}
			$mail  = self::t( $card['email'] ?? '' );
			$out[] = 'Contact: ' . ( $bits ? implode( '; ', $bits ) : 'nothing but the name' ) . '.' . ( ! empty( $c['denied'] ) ? ' ' . self::t( $c['message'] ?? '', 300 ) : '' );
		}

		// ── estimates and invoices, the newest with their lines ──
		$d    = self::ask( 'estimate.lookup', array( 'customer' => $who ) );
		$docs = array_values( array_filter( (array) ( $d['documents'] ?? array() ), function ( $x ) use ( $who ) { return is_array( $x ) && self::same( (string) ( $x['customer'] ?? '' ), $who ); } ) );
		usort( $docs, function ( $a, $b ) { return strcmp( (string) ( $b['date'] ?? '' ), (string) ( $a['date'] ?? '' ) ); } );
		if ( $docs ) {
			$seen  = true;
			$out[] = '';
			$out[] = 'Estimates and invoices, newest first (' . count( $docs ) . ' found):';
			$t0    = microtime( true );
			foreach ( array_slice( $docs, 0, self::DOCS ) as $i => $x ) {
				$out[] = '- ' . ( 'invoice' === ( $x['kind'] ?? '' ) ? 'Invoice' : 'Estimate' ) . ' #' . self::t( $x['number'] ?? '', 40 ) . ', ' . self::t( $x['date'] ?? '', 20 )
					. ( '' !== self::t( $x['status'] ?? '' ) ? ', ' . self::t( $x['status'], 40 ) : '' ) . ( null !== ( $x['total'] ?? null ) ? ', ' . self::money( $x['total'] ) : '' );
				if ( $i < self::DOCS_FULL && microtime( true ) - $t0 < self::DOC_SECONDS ) {
					$out = array_merge( $out, self::doc_lines( $ctx, (string) $x['kind'], (string) $x['number'] ) );
				}
			}
		} elseif ( ! empty( $d['not_yours'] ) ) {
			$out[] = 'Estimates and invoices: ' . self::t( $d['message'] ?? '', 300 );
		}
		if ( $docs && (int) ( $d['withheld'] ?? 0 ) > 0 ) {
			$out[] = '- ' . (int) $d['withheld'] . ' more belong to another salesperson and are not shown to the asker.';
		}

		// ── the CRM ──
		$l     = self::ask( 'lead.lookup', array( 'customer' => $query ) );
		$leads = array_values( array_filter( (array) ( $l['leads'] ?? array() ), function ( $x ) use ( $who ) { return is_array( $x ) && self::same( ( $x['first_name'] ?? '' ) . ' ' . ( $x['last_name'] ?? '' ), $who ); } ) );
		foreach ( array_slice( $leads, 0, 3 ) as $x ) {
			$seen  = true;
			$out[] = 'In Leads: ' . implode( ', ', array_filter( array( self::t( $x['contact_status'] ?? '', 40 ), self::t( $x['nutshell_status'] ?? '', 40 ), self::t( $x['territory'] ?? '', 60 ), self::t( $x['work_summary'] ?? '', 300 ) ) ) ) . '.';
		}
		$crm = self::crm( $who, $one, $ctx );
		if ( $crm ) {
			$seen  = true;
			$out[] = '';
			$out   = array_merge( $out, $crm );
		}

		// ── the satisfaction survey ──
		$s = self::ask( 'survey.lookup', array( 'query' => '' !== $mail ? $mail : $who ) );
		if ( ! empty( $s['found'] ) && self::same( (string) ( $s['name'] ?? '' ), $who ) ) {
			$seen  = true;
			$say   = array( 'reviewed' => 'they left a review', 'invited' => 'the survey was sent, no review yet', 'confirmed_satisfied' => 'they said they were satisfied', 'pending' => 'not asked yet' );
			$out[] = 'Satisfaction survey: ' . ( $say[ (string) ( $s['outcome'] ?? '' ) ] ?? 'on file' ) . ( '' !== self::t( $s['date'] ?? '' ) ? ' (follow-up from ' . substr( self::t( $s['date'] ), 0, 10 ) . ')' : '' ) . '.';
		}

		$label = self::may_be_written( $who, $asked['name'] ) ? self::t( $who ) : self::t( $asked['name'] );
		if ( ! $seen ) {
			if ( ! $asked['sure'] ) {
				return '';
			}
			return "=== CUSTOMER RECORDS ===\n" . 'Looked for "' . self::t( $asked['name'] ) . '" in the contacts, estimates, invoices, leads, and surveys that this person may see: nothing is on file under that name.'
				. ( '' !== $closest && self::may_be_written( $closest, $asked['name'] ) ? ' The closest name on file is ' . self::t( $closest ) . ', who may be somebody else: ask "Did you mean ' . self::t( $closest ) . '?".' : '' )
				. ( $out ? "\n" . implode( "\n", $out ) : '' )
				. "\nIf the question is about a customer, say that nobody is on file under that name and ask for the spelling. Never make up a customer, an address, an estimate, or an amount.\n=== END OF CUSTOMER RECORDS ===";
		}
		return "=== CUSTOMER RECORDS: " . $label . " ===\n"
			. ( 'strong' === $found['tier'] ? 'The person asked for "' . self::t( $asked['name'] ) . "\", spelled a little differently: say which customer this is about.\n" : '' )
			. "Everything below is about this one customer and is what the asker may see. What is not here is not on file: say so, and never fill it in.\n"
			. implode( "\n", $out ) . "\n=== END OF CUSTOMER RECORDS ===";
	}

	/** May a name go into the data? When the person wrote it, or the Ai router's coder knows it and puts a code in its place. */
	private static function may_be_written( string $name, string $asked ): bool {
		if ( self::norm( $name ) === self::norm( $asked ) ) {
			return true;
		}
		if ( ! class_exists( 'ZDZ_Private' ) || ! class_exists( 'ZDZ_Core_LLM' ) ) {
			return false;
		}
		try {
			return ZDZ_Private::for( ZDZ_Core_LLM::CODER )->encode( $name ) !== $name;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function money( $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money( (float) $v ) : '$' . number_format( (float) $v, 2 );
	}

	/** The lines of one document, for somebody who may open it; amounts only for somebody who sees them. */
	private static function doc_lines( array $ctx, string $kind, string $number ): array {
		$r = is_callable( self::$doc ) ? call_user_func( self::$doc, (int) $ctx['user_id'], $kind, $number ) : ZANA_Invoice_Doc::open( (int) $ctx['user_id'], $kind, $number );
		if ( empty( $r['ok'] ) ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( (array) ( $r['doc']['lines'] ?? array() ), 0, self::LINES ) as $l ) {
			$what = trim( self::t( $l['name'] ?? '' ) . ( '' !== self::t( $l['description'] ?? '' ) ? ': ' . self::t( $l['description'], 300 ) : '' ), ': ' );
			if ( '' !== $what ) {
				$out[] = '    ' . $what . ( null !== ( $l['qty'] ?? null ) ? ' (quantity ' . $l['qty'] . ( null !== ( $l['amount'] ?? null ) ? ', ' . self::money( $l['amount'] ) : '' ) . ')' : '' );
			}
		}
		return $out;
	}

	/** The CRM's leads and notes for the customer, from the site's copy: for the company view, or a salesperson's own customer. */
	private static function crm( string $who, ?array $one, array $ctx ): array {
		$all = ZANA_Ledger_Access::may( $ctx, 'list' );
		if ( ! $all && ! ( $one && $one['own'] && ZANA_Ledger_Access::may( $ctx, 'list_own' ) ) ) {
			return array();
		}
		list( $leads, $notes ) = self::crm_rows( $who );
		$out   = array();
		$state = array( 0 => 'open', 1 => 'pending', 10 => 'won', 11 => 'lost', 12 => 'cancelled' );
		foreach ( array_slice( $leads, 0, 5 ) as $l ) {
			$out[] = '- CRM lead from ' . substr( (string) ( $l['created_at'] ?? '' ), 0, 10 ) . ': ' . ( $state[ (int) ( $l['status'] ?? 0 ) ] ?? 'open' )
				. ( '' !== self::t( $l['source'] ?? '' ) ? ', came from ' . self::t( $l['source'], 80 ) : '' ) . ( '' !== self::t( $l['assignee'] ?? '' ) ? ', handled by ' . self::t( $l['assignee'], 80 ) : '' );
		}
		foreach ( array_slice( $notes, 0, self::NOTES ) as $n ) {
			$b = self::t( class_exists( 'ZANA_Sealed' ) ? ZANA_Sealed::cut( (string) ( $n['body'] ?? '' ) ) : ( $n['body'] ?? '' ), self::NOTE_CHARS );
			if ( ! $all ) {
				$b = (string) preg_replace( '/\p{Sc}\s?\d[\d.,\']*(?:\s?[km]\b)?|\b\d[\d.,\']*\s?(?:\p{Sc}|dollars?|euros?|pounds?|bucks)/iu', '(an amount)', $b );
			}
			if ( '' !== $b ) {
				$out[] = '- CRM note, ' . substr( (string) ( $n['created_at'] ?? '' ), 0, 10 ) . ( '' !== self::t( $n['author'] ?? '' ) ? ', ' . self::t( $n['author'], 60 ) : '' ) . ': ' . $b;
			}
		}
		return $out ? array_merge( array( 'From the CRM:' ), $out ) : array();
	}

	/** [ leads, notes ] of the customer, newest first. */
	private static function crm_rows( string $who ): array {
		if ( is_callable( self::$crm ) ) {
			return call_user_func( self::$crm, $who );
		}
		global $wpdb;
		$words = explode( ' ', self::norm( $who ) );
		usort( $words, function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
		if ( strlen( $words[0] ) < 3 || ! is_object( $wpdb ) ) {
			return array( array(), array() );
		}
		$leads = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT lead_id, name, created_at, status, source, assignee FROM ' . ZANA_Ledger_Store::table( 'leads' ) . ' WHERE name LIKE %s ORDER BY created_at DESC LIMIT 200', '%' . $wpdb->esc_like( $words[0] ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table name.
		$leads = array_slice( array_values( array_filter( $leads, function ( $l ) use ( $who ) { return self::same( (string) $l['name'], $who ); } ) ), 0, 20 );
		if ( ! $leads ) {
			return array( array(), array() );
		}
		$ids   = array_map( 'intval', array_column( $leads, 'lead_id' ) );
		$notes = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT created_at, author, body FROM ' . ZANA_Ledger_Store::table( 'notes' ) . ' WHERE lead_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY created_at DESC LIMIT ' . (int) self::NOTES, $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table name, one placeholder for each id.
		return array( $leads, $notes );
	}
}
