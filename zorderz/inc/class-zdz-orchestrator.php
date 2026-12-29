<?php
/**
 * What a typed ask on the home page is: a contact, a document, a commission, a stock question, a quick answer, or
 * something for the chat. Decided by rules, with no model asked, so it is quick and costs nothing.
 *
 * What can be answered in place comes back as data for a card, read through the registry's verbs; each verb's own app
 * decides who may see what. When it is not sure it says route 'chat', and the assistant takes the whole question.
 *
 * A contact card that shows a street address also carries the house's map point, when one is known and checked
 * (with_map_point()), so its map links land on the house wherever the device thinks it is.
 *
 * @package ZorderzTheme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Orchestrator {

	/**
	 * Classify a dashboard query and (for read verbs) resolve its data.
	 *
	 * @param string $query              The user's raw text.
	 * @param int    $requesting_user_id Acting user (defaults to current).
	 * @return array {
	 *     @type string $verb    'contact' | 'lookup' | 'chat'
	 *     @type string $route   'inline' (render a card) | 'chat' (hand off)
	 *     @type string $render  card | list | clarify | denied | message | error (when inline)
	 *     @type array  $result  the verb's answer (when inline)
	 *     @type string $query   the extracted subject/name (when applicable)
	 * }
	 */
	public static function classify( string $query, int $requesting_user_id = 0 ): array {
		// One plain space for any run of spaces, including a no-break space (U+00A0), which
		// JavaScript's \s matches and PCRE's (without /u) does not; client and server then read the same words.
		$raw = trim( (string) str_replace( "\xC2\xA0", ' ', $query ) );
		$raw = trim( (string) preg_replace( '/\s+/', ' ', $raw ) );
		// Dictation's slips put back, as the ask bar's router reads the ask, so the server and the bar classify the same
		// words. The bar sends the person's own words; the quick answer's look-ahead (mode=answer, quick()) reads them as
		// typed.
		if ( class_exists( 'ZDZ_Ask_Phrases' ) && method_exists( 'ZDZ_Ask_Phrases', 'repair_text' ) ) {
			$raw = trim( ZDZ_Ask_Phrases::repair_text( $raw ) );
		}
		$uid = $requesting_user_id > 0 ? $requesting_user_id : get_current_user_id();

		$fallback = array( 'verb' => 'chat', 'route' => 'chat' );
		if ( $raw === '' ) {
			return $fallback;
		}

		$lo = strtolower( $raw );

		// COMMISSION for a named salesperson.
		// Before the check for totals: "commission for Alex, May 2026" is a card. A person's name is needed, so totals
		// ("total commissions this month", "commission by rep") go to chat. The Commission app decides who may see it,
		// and never shows it on the shared device.
		$comm = self::detect_commission( $raw );
		if ( $comm !== null ) {
			if ( class_exists( 'ZCC_ZANA_Bridge' )
				&& method_exists( 'ZCC_ZANA_Bridge', 'commission_calc_for_zana' )
				&& ZCC_ZANA_Bridge::is_available() ) {
				$args = array( 'subject' => $comm['subject'], 'period' => $comm['period'] );
				// Through the registry when Commission registers its verb, so the ladder, the kiosk rule and the
				// identity overwrite apply; else the bridge directly.
				$res = self::run( 'commission.calc', $args, $uid, function ( $a ) {
					return ZCC_ZANA_Bridge::commission_calc_for_zana( $a );
				} );
				$launch = array();
				if ( ! empty( $res['success'] ) && empty( $res['denied'] ) && ! empty( $res['subject_uid'] ) ) {
					// "Open in Commission" opens on exactly this person and these dates.
					$launch = array( 'user_id' => (int) $res['subject_uid'], 'date_start' => (string) ( $res['date_start'] ?? '' ), 'date_end' => (string) ( $res['date_end'] ?? '' ) );
				}
				return array(
					'verb'           => 'commission',
					'route'          => 'inline',
					'render'         => self::commission_render_hint( $res ),
					'query'          => $comm['subject'],
					'focus'          => $comm['focus'] ?? '',
					'args'           => $args,
					'app'            => 'commission-calculator',
					'launch_options' => $launch,
					'result'         => $res,
					'secondary'      => self::detect_secondary( $raw, 'commission' ),
				);
			}
			return $fallback;
		}

		// STOCK for an item: "<item> available", "how much <item> do we have". Before the check for totals, which would
		// send "how much ..." to chat (and chat cannot read Stock). Quantities only.
		$item = ( class_exists( 'ZDZ_Ask_Phrases' ) && method_exists( 'ZDZ_Ask_Phrases', 'match_stock' ) ) ? ZDZ_Ask_Phrases::match_stock( $raw ) : '';
		if ( '' !== $item && class_exists( 'ZDZ_Capabilities' ) && ZDZ_Capabilities::get( 'stock.lookup' ) ) {
			$res = ZDZ_Capabilities::invoke( 'stock.lookup', array( 'query' => $item ) );
			// Only a list of items is a stock answer. A refusal (the shared device, no rights) or nothing matching goes
			// on as before: the shared device still reaches chat.
			if ( empty( $res['denied'] ) && ! empty( $res['items'] ) ) {
				return array(
					'verb'           => 'stock',
					'route'          => 'inline',
					'render'         => 'list',
					'query'          => $item,
					'args'           => array( 'query' => $item ),
					'app'            => 'stock',
					'launch_options' => array( 'query' => $item ),
					'result'         => $res,
				);
			}
			// Nothing in the stock list matches: not a stock question after all; it goes on as before.
		}

		// A QUICK ANSWER from stored data, shown under the ask bar as soon as it is known. Before the check for totals,
		// because these ARE the totals ("Alex's sales last 3 months", "how many leads in 2026"): the Analytics
		// app answers them by code from its ledger through the registry verb ask.quick. Anything it does not take goes
		// on as before.
		$quick = self::quick( $raw );
		if ( null !== $quick ) {
			return $quick;
		}

		// Totals, lists, and comparisons go to chat.
		if ( preg_match( '/\b(how many|how much|count|number of|list all|list the|total|revenue|sales|average|avg|compare|trend|ranking|conversion|pipeline|by (salesperson|rep|city|zip|source|product|type|month)|this (month|quarter|year|week)|last (month|quarter|year|week)|ytd|mtd|qtd|breakdown|top \d)\b/i', $lo ) ) {
			return $fallback;
		}

		// Writing an email goes to chat, where the draft card is ("email <Name> about X" asks for a letter, not for
		// <Name>'s address).
		if ( preg_match( '/\b(?:write|draft|compose|send|shoot|fire off)\s+(?:an?\s+)?(?:e-?mail|note|message)\b/i', $lo )
			|| preg_match( '/\bemail\s+[A-Za-z]/i', $lo ) && preg_match( '/\b(about|regarding|re:|confirm|tell|saying|letting|that|to let)\b/i', $lo ) ) {
			return $fallback;
		}

		// CONTACT: phone, email, address, "info", "who is".
		$contact_name = self::detect_contact( $raw );
		if ( $contact_name !== '' ) {
			if ( class_exists( 'ZDZ_Contact_Bridge' ) && ZDZ_Contact_Bridge::is_available() ) {
				// A lookup asks the connected services, so an answer is kept for 10 minutes, for this name and this
				// person (what one person may see is never handed to another).
				$c_key = 'zdz_contact_' . md5( strtolower( $contact_name ) . '|' . $uid );
				$res   = get_transient( $c_key );
				if ( ! is_array( $res ) || empty( $res['success'] ) ) {
					$res = self::run( 'contact.lookup', array( 'query' => $contact_name ), $uid, function ( $a ) {
						return ZDZ_Contact_Bridge::lookup_for_zana( $a );
					} );
					// A refusal is never cached; only an answer is.
					if ( is_array( $res ) && ! empty( $res['success'] ) && empty( $res['denied'] ) ) {
						set_transient( $c_key, $res, 10 * MINUTE_IN_SECONDS );
					}
				}
				// The house's map point goes with a street address the person is shown. Added after the cache, never kept in it.
				$res = self::with_map_point( is_array( $res ) ? $res : array(), $uid );
				return array(
					'verb'      => 'contact',
					'args'      => array( 'query' => $contact_name ),
					'app'       => '',
					'route'     => 'inline',
					'render'    => self::contact_render_hint( $res ),
					'query'     => $contact_name,
					'result'    => $res,
					'secondary' => self::detect_secondary( $raw, 'contact' ),
				);
			}
			// Nothing to look it up in: the chat takes it.
			return $fallback;
		}

		// DOCUMENT: an estimate or invoice for a named customer.
		$doc_name = self::detect_doc_lookup( $raw );
		if ( $doc_name !== '' ) {
			if ( class_exists( 'ZEST_ZANA_Bridge' ) && method_exists( 'ZEST_ZANA_Bridge', 'lookup_for_chat' ) ) {
				$res = self::run( 'estimate.lookup', array( 'customer' => $doc_name ), $uid, function ( $a ) {
					return ZEST_ZANA_Bridge::lookup_for_chat( $a );
				} );
				// The lookup reads the billing system's documents (its estimates and the stored copy of its invoices),
				// not the built-in invoices: "none found" is not an answer here, so the chat takes the question as before.
				// A refusal (the shared device, someone else's customer) still answers in the card.
				if ( empty( $res['documents'] ) && empty( $res['denied'] ) && empty( $res['not_yours'] ) && empty( $res['error'] ) ) {
					return $fallback;
				}
				// The Estimates bridge names each document's kind; the filter below and the Home Screen card read doc_type.
				if ( ! empty( $res['documents'] ) && is_array( $res['documents'] ) ) {
					foreach ( $res['documents'] as $i => $d ) {
						if ( is_array( $d ) && ! isset( $d['doc_type'] ) && isset( $d['kind'] ) ) {
							$res['documents'][ $i ]['doc_type'] = (string) $d['kind'];
						}
					}
				}
				// Asked for one kind only: that kind only.
				$want_est = (bool) preg_match( '/\b(estimate|estimates|quote|quotes|bid|bids|proposal)\b/i', $raw );
				$want_inv = (bool) preg_match( '/\b(invoice|invoices|bill|bills)\b/i', $raw );
				if ( $want_est xor $want_inv ) {
					$want_type = $want_est ? 'estimate' : 'invoice';
					if ( ! empty( $res['documents'] ) && is_array( $res['documents'] ) ) {
						$filtered = array_values( array_filter( $res['documents'], function ( $d ) use ( $want_type ) {
							return isset( $d['doc_type'] ) && strtolower( (string) $d['doc_type'] ) === $want_type;
						} ) );
						// The customer may only have the other kind: then all of it, not an empty card.
						if ( count( $filtered ) > 0 ) {
							$res['documents']    = $filtered;
							$res['filtered_type'] = $want_type;
						}
					}
				}
				return array(
					'verb'   => 'lookup',
					'args'   => array( 'customer' => $doc_name ),
					'app'    => 'estimate-creator',
					'route'  => 'inline',
					'render' => self::doc_render_hint( $res ),
					'query'  => $doc_name,
					'result' => $res,
				);
			}
			return $fallback;
		}

		// Everything else: the chat.
		return $fallback;
	}

	/**
	 * The quick answer for a question, or null. The Analytics app's `ask.quick` decides who may and what it can
	 * answer; the registry names the signed-in person and refuses the shared device. Only an answer comes
	 * back as an inline card -- a refusal or "not one of mine" is null, so the ask bar goes on as before.
	 */
	public static function quick( string $raw ): ?array {
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > 400 || ! class_exists( 'ZDZ_Capabilities' ) || ! ZDZ_Capabilities::get( 'ask.quick' ) ) {
			return null;
		}
		// A customer's documents or contact ("estimates for Robin", "invoices for Casey") stay the lookup's: a
		// customer's first name is often a salesperson's, and a town's name a customer's
		$doc = self::detect_doc_lookup( $raw );
		$is_period = (bool) preg_match( '/^(?:the\s+)?(?:this|last|past|previous|next)\s+(?:\d+\s+)?(?:days?|weeks?|months?|quarters?|years?)$|^(?:today|yesterday|ytd|20\d\d)$/i', trim( $doc ) );
		if ( ( '' !== $doc && ! $is_period ) || '' !== self::detect_contact( $raw ) ) {
			return null;
		}
		$res = ZDZ_Capabilities::invoke( 'ask.quick', array( 'question' => $raw ) );
		if ( ! is_array( $res ) || ! empty( $res['denied'] ) || empty( $res['answered'] ) || '' === trim( (string) ( $res['html'] ?? '' ) ) ) {
			return null;
		}
		return array(
			'verb'   => 'answer',
			'route'  => 'inline',
			'render' => 'answer',
			'query'  => $raw,
			'args'   => array( 'question' => $raw ),
			'app'    => 'sales-analytics',
			'result' => array(
				'kind' => (string) ( $res['kind'] ?? '' ),
				'html' => (string) $res['html'],
				'ms'   => (int) ( $res['ms'] ?? 0 ),
			),
		);
	}

	/** The most trade words the ask bar takes, and the longest one. */
	const QUICK_WORDS_MAX    = 50;
	const QUICK_WORD_MAX_LEN = 40;

	/**
	 * The business's own words that mark a typed question as one the quick answers may take (its goods,
	 * e.g. "lamp", "lamps"), as one pattern for the page (zdzData.askHint), or '' when it has none. Core adds no
	 * words: the page's own list covers sales, prices, documents, customers, leads and hours. The trade's words for things
	 * (ZDZ_Ask_Phrases::trade_words(), the catalog pack's vocabulary.things) count by themselves, with their plurals; a
	 * business adds more on the 'zdz_ask_quick_words' filter, each form listed as it is said. Only plain words survive
	 * (letters, digits, spaces, hyphens, apostrophes), so the result is a word list, never a pattern someone typed.
	 */
	public static function quick_hint_pattern(): string {
		$trade = class_exists( 'ZDZ_Ask_Phrases' ) && method_exists( 'ZDZ_Ask_Phrases', 'trade_alt' ) ? ZDZ_Ask_Phrases::trade_alt() : '';
		$words = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_ask_quick_words', array() ) : array();
		$words = is_array( $words ) ? $words : array();
		$clean = array();
		foreach ( $words as $w ) {
			if ( ! is_string( $w ) ) {
				continue;
			}
			$w = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $w ) ) );
			if ( mb_strlen( $w ) < 2 || mb_strlen( $w ) > self::QUICK_WORD_MAX_LEN || ! preg_match( "/^[\\p{L}\\p{N}][\\p{L}\\p{N} '\\-]*$/u", $w ) ) {
				continue;
			}
			$clean[ $w ] = true;
			if ( count( $clean ) >= self::QUICK_WORDS_MAX ) {
				break;
			}
		}
		if ( ! $clean && '' === $trade ) {
			return '';
		}
		// Longest first, so "floor lamp" is tried before "lamp". The edges are spaces and punctuation rather than \b,
		// which in JavaScript only sees ASCII letters (a word ending in "é" would never match).
		$list = array_keys( $clean );
		usort( $list, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ); } );
		if ( '' !== $trade ) {
			$list[] = $trade;
		}
		return '(?:^|[\\s"\'(,.;:!?])(' . implode( '|', $list ) . ')(?=$|[\\s"\'),.;:!?])';
	}

	/**
	 * One way to run a read verb. Through ZDZ_Capabilities when the verb is registered (the ladder, the
	 * kiosk rule, the signed-in person as the asker); else the bridge directly, with the same identity keys the
	 * registry would set, so an app that has not registered its verb still answers.
	 */
	private static function run( string $verb, array $args, int $uid, callable $direct ): array {
		if ( class_exists( 'ZDZ_Capabilities' ) && ZDZ_Capabilities::get( $verb ) ) {
			return ZDZ_Capabilities::invoke( $verb, $args );
		}
		$kiosk = class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid );
		$args += array( 'tier' => '', 'is_kiosk' => $kiosk, 'requesting_user_id' => $uid );
		$out = $direct( $args );
		return is_array( $out ) ? $out : array( 'success' => false, 'error' => 'No answer.' );
	}

	// ───────────────────────── the map point beside an address ─────────────────────────

	/** At most this many lookups of a new address a minute, across the site, for contact cards. */
	const MAP_GEO_PER_MIN = 20;

	/** A lookup that finds nothing after this many seconds pauses the cards' lookups for 10 minutes. */
	const MAP_GEO_SLOW_S = 2.0;

	/** The transient that holds that pause. */
	const MAP_GEO_PAUSE = 'zdz_map_geo_pause';

	/** The clock these three read: null for the real one, or a function that gives the time in seconds (tests). */
	public static $clock = null;

	private static function now(): float {
		return null === self::$clock ? microtime( true ) : (float) call_user_func( self::$clock );
	}

	/**
	 * The card's own address, as a map point: contact.map = { lat, lng }, for its map links (the page's zdzMapsUrl).
	 *
	 * Given only words, a map app looks them up near wherever the DEVICE thinks it is, and a device without GPS guesses
	 * that from its network, sometimes in another country. Given the point, it lands on the house.
	 *
	 * The point comes from ZDZ_Geocoder: its permanent cache first; on a miss, one lookup while the person waits (they
	 * asked for this address), only where the business has set a geocoder up, with the geocoder's own wait for an address
	 * that failed, a cap a minute across the site and a 10-minute pause after a slow failure. Never in Privacy View (the
	 * account is never sent a place), never on the shared device, and only beside a street address the bridge disclosed: a
	 * name-and-town card has none, so it gets none. Any 'map' the result carried is dropped first: only this writes it.
	 *
	 * It is sent only when what the geocoder MATCHED describes the card's address (point_agrees()). The pin carries that
	 * address as its label, so a point from a wrong match would put the right words on the wrong place and nobody could
	 * tell. With no match text to check (a provider that gives none), no point: the words are used.
	 *
	 * @param array $res A ZDZ_Contact_Bridge result.
	 * @param int   $uid The person asking.
	 * @return array The same result, with contact.map when there is a point to send.
	 */
	public static function with_map_point( array $res, int $uid ): array {
		if ( ! is_array( $res['contact'] ?? null ) ) {
			return $res;
		}
		unset( $res['contact']['map'] );
		$point = self::map_point( (string) ( $res['contact']['address'] ?? '' ), $uid );
		if ( null !== $point ) {
			$res['contact']['map'] = $point;
		}
		return $res;
	}

	/**
	 * The map point for a disclosed street address, or null. See with_map_point().
	 *
	 * @return array{lat:float,lng:float}|null
	 */
	private static function map_point( string $address, int $uid ): ?array {
		$address = trim( $address );
		if ( '' === $address || ! class_exists( 'ZDZ_Geocoder' ) ) {
			return null;
		}
		$who = array_unique( array( $uid, (int) get_current_user_id() ) );
		foreach ( $who as $u ) {
			if ( $u > 0 && ( ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $u ) ) || self::is_shared_device( $u ) ) ) {
				return null;
			}
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on() ) {
			return null;   // the account, asked before WordPress can say who is signed in
		}
		$p = ZDZ_Geocoder::lookup( $address );
		if ( ! $p && self::may_geocode_now( $address ) ) {
			$t0 = self::now();
			$p  = ZDZ_Geocoder::resolve( $address );
			if ( ! $p && self::now() - $t0 > self::MAP_GEO_SLOW_S ) {
				set_transient( self::MAP_GEO_PAUSE, 1, 10 * MINUTE_IN_SECONDS );   // slow and nothing: give it a rest
			}
		}
		if ( ! is_array( $p ) || ! isset( $p['lat'], $p['lng'] ) || ! self::point_agrees( $address, (string) ( $p['matched'] ?? '' ) ) ) {
			return null;
		}
		$lat = (float) $p['lat'];
		$lng = (float) $p['lng'];
		if ( ! is_finite( $lat ) || ! is_finite( $lng ) || abs( $lat ) > 90 || abs( $lng ) > 180 || ( 0.0 === $lat && 0.0 === $lng ) ) {
			return null;
		}
		return array( 'lat' => round( $lat, 6 ), 'lng' => round( $lng, 6 ) );
	}

	/** The shared device, by its capability, its role, or the hierarchy's word for it. */
	private static function is_shared_device( int $uid ): bool {
		return ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) )
			|| ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) && ZDZ_Hierarchy::is_kiosk( $uid ) );
	}

	/**
	 * May a card have a new address looked up now? Only where something could place it (the business has set a geocoder
	 * up), only for an address with a house number (a town alone would only be kept as a failure), and at most
	 * MAP_GEO_PER_MIN a minute across the site.
	 */
	private static function may_geocode_now( string $address ): bool {
		if ( ! method_exists( 'ZDZ_Geocoder', 'can_resolve' ) || ! ZDZ_Geocoder::can_resolve() || '' === self::house_number( self::address_parts( $address )[0] ?? '' ) ) {
			return false;
		}
		if ( get_transient( self::MAP_GEO_PAUSE ) ) {
			return false;   // a slow failure in the last 10 minutes
		}
		$key = 'zdz_map_geo_' . gmdate( 'YmdHi', (int) self::now() );
		$n   = (int) get_transient( $key );
		if ( $n >= self::MAP_GEO_PER_MIN ) {
			return false;
		}
		set_transient( $key, $n + 1, 2 * MINUTE_IN_SECONDS );
		return true;
	}

	/** Words to compare: upper case, letters and digits only, one space between. */
	private static function plain_words( string $s ): string {
		$s = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $s, 'UTF-8' ) : strtoupper( $s );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) );
	}

	/** An address at its commas, each part in plain_words(): the street line first. */
	private static function address_parts( string $address ): array {
		return array_values( array_filter( array_map( array( __CLASS__, 'plain_words' ), explode( ',', $address ) ), 'strlen' ) );
	}

	/** The house number of a street line in plain_words(): the digits it starts with or, where the country writes it last, ends with. */
	private static function house_number( string $street ): string {
		if ( preg_match( '/^(\d+)/', $street, $m ) ) {
			return $m[1];
		}
		return class_exists( 'ZDZ_Maps' ) && ZDZ_Maps::number_last() && preg_match( '/ (\d+)\p{L}?$/u', $street, $m ) ? $m[1] : '';
	}

	/**
	 * Could two street lines in plain_words() be one street? One word of its name must be in the other line, whole or,
	 * from five letters, cut short ("MUSTERSTR"). The last word only says what kind of street it is, so it does not count;
	 * a name with no word of three letters ("E ST") says nothing either way.
	 */
	private static function same_street( string $street, string $other ): bool {
		$words = explode( ' ', trim( (string) preg_replace( '/^\d+\p{L}?(?: \d+\p{L}?)? | \d+\p{L}?$/u', ' ', $street ) ) );
		if ( count( $words ) > 1 ) {
			array_pop( $words );
		}
		$words = array_filter( $words, static function ( $w ) { return mb_strlen( $w, 'UTF-8' ) >= 3; } );
		foreach ( $words as $w ) {
			foreach ( explode( ' ', $other ) as $o ) {
				if ( $w === $o || ( min( mb_strlen( $w, 'UTF-8' ), mb_strlen( $o, 'UTF-8' ) ) >= 5 && ( 0 === strpos( $w, $o ) || 0 === strpos( $o, $w ) ) ) ) {
					return true;
				}
			}
		}
		return ! $words;
	}

	/**
	 * Does the geocoder's match describe this address? The same house number, a street of that name, and the same postal
	 * code; with no postal code on the address, its town and then its region (the business's own when the address names
	 * none) must each be a part of the match beyond its street line: "CT" is also a court, and a street can be named after
	 * another town. Case and punctuation do not matter. No match text, no house number, or nothing to compare beyond the
	 * street: false (no point; the words are used).
	 *
	 * The postal code is read by its place, not its shape: the last group with digits after the street line ("12345",
	 * "AB1 2CD", "12345 Town"); the extra four digits of a ZIP+4 do not have to match.
	 */
	public static function point_agrees( string $address, string $matched ): bool {
		$m     = self::plain_words( $matched );
		$parts = self::address_parts( $address );
		$house = self::house_number( $parts[0] ?? '' );
		if ( '' === $m || '' === $house || ! preg_match( '/(?:^| )(\d+)/', $m, $first ) || $first[1] !== $house ) {
			return false;
		}
		// The match's own street line ("100 Example St", or "100" and "Example Street"), and what it says beyond it.
		$there = self::address_parts( $matched );
		$line  = $m;
		if ( count( $there ) > 1 ) {
			$n     = (int) array_key_first( preg_grep( '/\d/', $there ) );   // a building's name may stand before the number
			$n    += preg_match( '/^\d+\p{L}?$/u', $there[ $n ] ) ? 2 : 1;
			$line  = implode( ' ', array_slice( $there, 0, $n ) );
			$there = array_slice( $there, $n );
		} else {
			$there = array( (string) preg_replace( '/^\D*\d+/', '', $m ) );
		}
		if ( ! self::same_street( $parts[0], $line ) ) {
			return false;
		}
		$whole = 1 === count( $parts );                                   // written with no commas: only a code at the very end counts
		$rest  = $whole ? (string) preg_replace( '/^\S+ /', '', $parts[0] ) : implode( ' ', array_slice( $parts, 1 ) );
		$group = '\S*\d\S*(?: \S*\d\S*)?';
		if ( preg_match( $whole ? "/(?:^| )($group)$/u" : "/(?:^| )($group)(?=[^\d]*$)/u", $rest, $c ) ) {
			$code = (string) preg_replace( '/^(\d{5}) \d{4}$/', '$1', $c[1] );
			return strlen( str_replace( ' ', '', $code ) ) >= ( $whole ? 5 : 3 ) && false !== strpos( ' ' . implode( ' ', $there ) . ' ', ' ' . $code . ' ' );
		}
		$town   = $parts[1] ?? '';
		$region = $parts[2] ?? ( class_exists( 'ZDZ_Business_Profile' ) ? self::plain_words( (string) ZDZ_Business_Profile::get( 'contact.address.region', '' ) ) : '' );
		$there  = array_map( static function ( $p ) { return trim( (string) preg_replace( '/(?:^| )\S*\d\S*/u', '', $p ) ); }, $there );   // "ST 12345" is the region
		$at     = '' === $town ? false : array_search( $town, $there, true );
		return false !== $at && '' !== $region && in_array( $region, array_slice( $there, $at + 1 ), true );
	}

	// ───────────────────────── intent detection ─────────────────────────

	/**
	 * The customer's name in an ask for contact details, or '' when it is not one. Bears untidy typing. The page has
	 * the same rule for its preview; this one decides.
	 *
	 * @param string $s
	 * @return string
	 */
	public static function detect_contact( string $s ): string {
		$raw = $s;
		$info_term = '(?:contact|info|information|details?|number|phone|e-?mail|cell|address|card|reach)';
		$name_re   = '([A-Za-z][\w.\-]*(?:\s+[A-Za-z][\w.\-]*){0,3})';

		// The usual ways to ask.
		if ( preg_match( '/\b' . $info_term . '(?:\s+(?:info|information|details?|number|card))?\s+(?:for|on|of|about)\s+' . $name_re . '/i', $raw, $m ) ) {
			return self::clean_name( $m[1] );
		}
		if ( preg_match( '/\b' . $name_re . '(?:\'s|’s|s\')\s+' . $info_term . '\b/i', $raw, $m ) ) {
			return self::clean_name( $m[1] );
		}
		if ( preg_match( '/\bhow (?:do|can) i (?:reach|contact|get a hold of|call|email)\s+' . $name_re . '/i', $raw, $m ) ) {
			return self::clean_name( $m[1] );
		}
		if ( preg_match( '/^(?:who(?:\'s| is)|look up|lookup|pull up)\s+' . $name_re . '\??$/i', $raw, $m )
			&& ! preg_match( '/^(my|our|all|the|a|an|everyone|anyone)\b/i', $m[1] ) ) {
			return self::clean_name( $m[1] );
		}

		// Untidy typing: "devin example info/", "whats devin example phone".
		$norm = strtolower( $raw );
		$norm = preg_replace( '/[\'’;:\/\\\\?!.,]+/', ' ', $norm );
		$norm = preg_replace( '/\s+/', ' ', $norm );
		$norm = trim( $norm );

		if ( ! preg_match( '/\b' . $info_term . '\b/i', $norm ) ) {
			return '';
		}
		// Strip the info word + filler/question words; the remainder should be a name.
		$leftover = preg_replace( '/\b' . $info_term . '\b/i', ' ', $norm );
		$leftover = preg_replace( '/\b(what|whats|what s|who|whos|who s|is|are|the|a|an|me|my|our|give|get|find|show|pull|up|look|lookup|please|can|you|i|for|on|of|about|to|s)\b/i', ' ', $leftover );
		$leftover = trim( preg_replace( '/\s+/', ' ', $leftover ) );

		if ( $leftover !== '' && preg_match( '/^[a-z][a-z .\-]{1,40}$/i', $leftover ) ) {
			$toks = array_values( array_filter( explode( ' ', $leftover ) ) );
			if ( count( $toks ) >= 1 && count( $toks ) <= 4
				&& ! preg_match( '/^(everyone|anyone|someone|customer|customers|client|clients|them|people)$/i', $leftover ) ) {
				return self::clean_name( $leftover );
			}
		}
		return '';
	}

	/**
	 * The customer's name in an ask for their documents ("estimates for Robin"), or ''. The page has the same rule
	 * (detectLookupIntent).
	 *
	 * @param string $s
	 * @return string
	 */
	public static function detect_doc_lookup( string $s ): string {
		$lo = strtolower( $s );
		// A total is not one customer's documents.
		if ( preg_match( '/\b(how many|how much|total|average|avg|count|number of|by (salesperson|rep|city|source|product|type|month)|breakdown|compare|trend|ranking|top \d)\b/i', $lo ) ) {
			return '';
		}
		$nouns   = '(?:estimate|estimates|quote|quotes|bid|bids|invoice|invoices|bill|bills|job|jobs|work|paperwork|account)';
		$name_re = '([A-Za-z][\w.\-]*(?:\s+[A-Za-z][\w.\-]*){0,3})';

		// "<noun> for <Name>"
		if ( preg_match( '/\b' . $nouns . '\s+for\s+' . $name_re . '$/i', $s, $m ) ) {
			return self::clean_name( $m[1] );
		}
		// "pull up / show / find / open / look up <Name>'s <noun>"
		if ( preg_match( '/\b(?:pull up|pull|show me|show|find|open|look up|lookup|get)\s+' . $name_re . '(?:\'s|s\')\s+' . $nouns . '/i', $s, $m ) ) {
			return self::clean_name( $m[1] );
		}
		// "<Name>'s <noun>"
		if ( preg_match( '/^' . $name_re . '(?:\'s|s\')\s+' . $nouns . '\b/i', $s, $m ) ) {
			return self::clean_name( $m[1] );
		}
		// "show me / pull up / find the <Name> <noun>"
		if ( preg_match( '/\b(?:pull up|show me|show|find|open|look up|get)\s+(?:the\s+)?' . $name_re . '\s+' . $nouns . '\b/i', $s, $m )
			&& ! preg_match( '/^(my|our|all|any|recent|open|last|this)$/i', $m[1] ) ) {
			return self::clean_name( $m[1] );
		}
		return '';
	}

	/**
	 * Normalize an extracted name: strip leading interrogatives/fillers and stray
	 * possessive fragments, drop trailing connectors.
	 *
	 * @param string $s
	 * @return string
	 */
	public static function clean_name( string $s ): string {
		$name = trim( preg_replace( '/\s+/', ' ', $s ) );
		// What is left of "what's": "s Sam Example" is Sam Example.
		$name = preg_replace( '/^s\s+/i', '', $name );
		// Strip leading filler verbs/pronouns/determiners repeatedly.
		do {
			$before = $name;
			$name = preg_replace( '/^(?:get|give|grab|find|pull|look|show|me|us|the|a|an|my|our|up|to|for|of|please|can|you|i)\b\s*/i', '', $name );
		} while ( $name !== $before );
		// Drop trailing connector words swept in.
		$name = preg_replace( '/\s+\b(about|re|regarding|confirming|to confirm|and|for|that|when|tomorrow|today|asap)\b.*$/i', '', $name );
		if ( preg_match( '/^(what|who|when|where|why|how|is|are|was|were|do|does|did|could)\b/i', $name ) ) {
			$toks = explode( ' ', $name );
			$name = implode( ' ', array_slice( $toks, max( 0, count( $toks ) - 2 ) ) );
			$name = preg_replace( '/^(on|for|to|of|about|re)\s+/i', '', $name );
		}
		return trim( $name );
	}

	/**
	 * One person's commission: [ 'subject' => name, 'period' => phrase, 'focus' => section ], or null. Totals ("total
	 * commissions this month", "commission by rep") are not one person's and go to chat. Who may see it is the Commission
	 * app's to say.
	 *
	 * @param string $s
	 * @return array|null
	 */
	public static function detect_commission( string $s ) {
		// The rule is data in ZDZ_Ask_Phrases, run by the same steps app.js runs, so the page and the server agree.
		return class_exists( 'ZDZ_Ask_Phrases' ) ? ZDZ_Ask_Phrases::match_commission( $s ) : null;
	}

	// ───────────────────────── render hints ─────────────────────────

	/**
	 * Decide how the dashboard should render a contact result.
	 *
	 * @param array $res ZDZ_Contact_Bridge result.
	 * @return string
	 */
	private static function contact_render_hint( array $res ): string {
		$contact = is_array( $res['contact'] ?? null ) ? $res['contact'] : array();
		$has_detail = ! empty( $contact['phone'] ) || ! empty( $contact['email'] ) || ! empty( $contact['address'] );
		if ( ! empty( $res['error'] ) ) {
			return 'error';
		}
		if ( ! empty( $res['needs_clarify'] ) ) {
			return 'clarify';
		}
		if ( ! empty( $res['denied'] ) ) {
			return 'denied';
		}
		if ( $has_detail ) {
			return 'card';
		}
		return 'message';
	}

	/**
	 * Decide how the dashboard should render a document-lookup result.
	 *
	 * @param array $res ZEST_ZANA_Bridge::lookup_for_chat result, each document with doc_type.
	 * @return string
	 */
	private static function doc_render_hint( array $res ): string {
		if ( ! empty( $res['error'] ) ) {
			return 'error';
		}
		if ( ! empty( $res['needs_clarify'] ) ) {
			return 'clarify';
		}
		$docs = $res['documents'] ?? array();
		if ( empty( $docs ) ) {
			return 'message';
		}
		return count( $docs ) === 1 ? 'card' : 'list';
	}

	/**
	 * Decide how the dashboard renders a commission result.
	 *   error   - it could not be read
	 *   denied  - not theirs to see (the answer says so)
	 *   clarify - no such salesperson
	 *   card    - a figure to show
	 *
	 * @param array $res ZCC_ZANA_Bridge::commission_calc_for_zana result.
	 * @return string
	 */
	private static function commission_render_hint( array $res ): string {
		if ( ! empty( $res['error'] ) ) {
			return 'error';
		}
		if ( ! empty( $res['denied'] ) ) {
			return 'denied';
		}
		if ( empty( $res['success'] ) ) {
			return 'clarify'; // no subject matched / nothing to show
		}
		return 'card';
	}

	/**
	 * The second ask in "Devin's phone and Jordan's commission", or null: classify() answers one, and the page offers
	 * the other as a "+1 more" chip. The text is split at "and", "&", ";", and commas, and each part is read by the rules
	 * above; nothing is looked up until the chip is pressed.
	 *
	 * @param string $raw          The full user query.
	 * @param string $primary_verb The verb already resolved ('commission'|'contact'|'lookup').
	 * @return array|null { @type string $verb; @type string $query } or null.
	 */
	private static function detect_secondary( string $raw, string $primary_verb ) {
		// One ask: nothing to split.
		if ( ! preg_match( '/(?:\s+(?:and|&|plus|;)\s+|\s*,\s+)/i', $raw ) ) {
			return null;
		}
		$segments = preg_split( '/(?:\s+(?:and|&|plus|;)\s+|\s*,\s+)/i', $raw, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $segments ) || count( $segments ) < 2 ) {
			return null;
		}
		foreach ( $segments as $seg ) {
			$seg = trim( $seg );
			if ( $seg === '' ) { continue; }
			if ( $primary_verb !== 'commission' ) {
				$c = self::detect_commission( $seg );
				if ( $c !== null ) {
					return array( 'verb' => 'commission', 'query' => $seg );
				}
			}
			if ( $primary_verb !== 'contact' ) {
				$cn = self::detect_contact( $seg );
				if ( $cn !== '' ) {
					return array( 'verb' => 'contact', 'query' => $seg );
				}
			}
			if ( $primary_verb !== 'lookup' ) {
				$dn = self::detect_doc_lookup( $seg );
				if ( $dn !== '' ) {
					return array( 'verb' => 'lookup', 'query' => $seg );
				}
			}
		}
		return null;
	}
}
