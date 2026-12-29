<?php
/**
 * Zdz_Inference — the platform-wide, CRON-ONLY, SIDE-EFFECT-FREE advisory service.
 *
 * It answers one question — "what does the paperwork suggest for a schedule?" — as a
 * human-confirmed SUGGESTION, never an auto-booking. It uses the billing and
 * CRM connections, the confidence tiers of ZDZ_Answer_Authority, and the Party roster;
 * Jobs, Projects, Prep, and the scheduler's date pre-fill read it.
 *
 * WHAT ALWAYS HOLDS
 *
 *   ZERO WRITES TO SOURCE-OF-TRUTH DATA. The service reads, infers, and
 *     records its inferences in its OWN store/tier; it never mutates a lead / estimate
 *     / job / customer record and never calls a provider write (no FreshBooks
 *     create/update, no Nutshell editLead/newLead/addNote). Every write in this
 *     class goes through the single private method store_inference(), and that
 *     method writes ONLY non-autoloaded `zdz_infer_*` options. The one other write is
 *     the diagnostic's once-a-day marker (a `zdz_infer_diag_*` transient, see diag()).
 *
 *   NO CUSTOMER TEXT IN THE LOG. Free text read from a document (a customer's name, a
 *     street, a town) never reaches debug.log: a diagnostic logs a line's SHAPE
 *     (shape(): each word as its first letter and length), and of a document the stored
 *     hint keeps only ids, dates, codes and counts.
 *
 *   CRON-ONLY NETWORK. cron_tick() is the ONLY method that reads a source or reaches
 *     the model. Every interactive read (infer / for_estimate / for_invoice / for_lead)
 *     is `get_option` only — NO network on an interactive path, ever. A cache miss
 *     returns an empty envelope (authority = UNKNOWN), never a fetch.
 *
 *   TIER_INFERRED AT MINT. Every minted envelope is stamped
 *     ZDZ_Answer_Authority::TIER_INFERRED by mint_envelope(); a consumer cannot promote
 *     a guess to a fact. Any surface that STATES an inferred date is expected to route
 *     it through ZDZ_Answer_Authority::gate(), where `scheduled`/`booked` are governed
 *     outcome verbs (honest output) — this producer never states anything itself.
 *
 *   NO PRIVATE MODEL CLIENT. When a parser wants the model it goes through the
 *     shared gateway (ZDZ_Core_Poe) resolved by ZDZ_Model_Registry — via
 *     Zdz_Inference::gateway(). This file issues no direct HTTP call: source
 *     reads go through the billing and CRM adapters. Network work runs under the
 *     request guard / breaker (Zdz_Sweep → Zdz_Request_Guard → Zdz_Service_Breaker)
 *     when present, and degrades to a bounded, breaker-aware loop when absent.
 *
 * WHAT A BUSINESS SUPPLIES. Whether its paperwork names the day at all, and in which words: the reader of dates
 * (Zdz_Inference_Dates, `install_date`) is one parser on the filter `zdz_inference_parser`, there only while the business has
 * switched it on; with none, nothing is inferred and no source is read. Beside it: who answers to which initials
 * (`zdz_infer_initials_map`), which lead a document belongs to (`zdz_infer_lead_map`), and the sources
 * (`zdz_inference_sources`). The billing system's estimates and invoices are registered here and read nothing until its
 * credentials exist; an app that keeps documents of its own adds them on that filter.
 *
 * A HINT LASTS AS LONG AS ITS PAPER SAYS SO. Each run reads the documents of the last while again (window_days()) and
 * keeps exactly the hints it found: a day that was taken off a document, or a document that is gone, is gone here after
 * the next run. A source that could not be read whole takes nothing away. And a hint nobody has confirmed for HINT_MAX_AGE
 * is not given out, so a run that stands still never leaves an old day on a screen.
 *
 * THE LATER PAPER WINS. An invoice is written after the estimate it was made from, so the day on the invoice answers for
 * that estimate too.
 *
 * WHAT THE CRM SAYS BESIDE IT. For a hint whose lead is known without a search, the run also reads that lead: the name
 * the customer has there, whose lead it is, and the first day an activity of the lead has. It is laid beside the hint
 * (crm_beside()) and never changes it. These two names are kept in the hint, on this site, and never reach a log.
 *
 * No table of its own: the hints are non-autoloaded options.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Zdz_Inference', false ) ) :

class Zdz_Inference {

	/** The cron hook this service self-registers (the ONLY network entry point). */
	const CRON_HOOK = 'zdz_inference_cron';

	/** Non-autoloaded index of every inference key written ({scope:id} => option_name). */
	const INDEX_OPTION = 'zdz_infer_keys';

	/** Transient prefix of the diagnostic's once-a-day marker (one per source + document). */
	const DIAG_PREFIX = 'zdz_infer_diag_';

	/** What the last run found: { status, at, read, hints, crm } (numbers and document counts, no names). */
	const LAST_OPTION = 'zdz_infer_last_run';

	/** A hint older than this, in seconds, is not given out: whatever read the paperwork has stopped. */
	const HINT_MAX_AGE = 21600;

	/** What the CRM says of a lead is read again after this many seconds. */
	const CRM_EVERY = 21600;

	/** Diagnostic lines this tick may still write (null = not started; see diag()). */
	private static $diag_left = null;

	/** Sources whose documents could not all be read in this run: key => true. */
	private static $cut = array();

	/** True while an administrator's own press runs the reader (run_now()). */
	private static $asked = false;

	// ─────────────────────────────────────────────────────────────────
	// BOUNDS, each with a filter. All bound the CRON path only.
	// ─────────────────────────────────────────────────────────────────

	/** How many documents of one source a run reads at most. */
	public static function max_docs(): int {
		return max( 1, (int) apply_filters( 'zdz_inference_max_docs', 2000 ) );
	}

	/** How many leads a run reads in the CRM at most. */
	public static function max_crm_reads(): int {
		return max( 0, (int) apply_filters( 'zdz_inference_max_crm_reads', 100 ) );
	}

	/** How many days back a document may be dated to be read. */
	public static function window_days(): int {
		$days = class_exists( 'Zdz_Inference_Dates' ) ? Zdz_Inference_Dates::settings()['days'] : 60;
		return max( 1, min( 3650, (int) apply_filters( 'zdz_inference_window_days', $days ) ) );
	}

	/** Max diagnostic lines a tick may log (keeps a noisy account from flooding). */
	public static function diag_budget(): int {
		return max( 0, (int) apply_filters( 'zdz_inference_diag_budget', 5 ) );
	}

	// ─────────────────────────────────────────────────────────────────
	// PUBLIC CONTRACT (every consumer class_exists-guards this class)
	// ─────────────────────────────────────────────────────────────────

	/**
	 * Generic cache resolver — GET_OPTION ONLY, never a network call. A miss returns an
	 * empty envelope (authority = UNKNOWN); it is not a fetch.
	 *
	 * @param array $args ['scope'=>string,'id'=>string|int]
	 * @return array The inference envelope (always shaped; see mint_envelope()).
	 */
	public static function infer( array $args ): array {
		$scope = isset( $args['scope'] ) ? sanitize_key( (string) $args['scope'] ) : '';
		$id    = isset( $args['id'] ) ? (string) $args['id'] : '';
		if ( '' === $scope || '' === $id ) {
			return self::empty_envelope( $scope, $id );
		}

		$stored = get_option( self::store_key( $scope, $id ), null );
		$at     = is_array( $stored ) ? (int) ( $stored['cached_at'] ?? 0 ) : 0;
		if ( is_array( $stored ) && ! empty( $stored ) && ( $at <= 0 || time() - $at <= self::HINT_MAX_AGE ) ) {
			// Defensive re-stamp: anything drawn from the inference store IS inferred,
			// so a consumer can never read back an un-tagged (launderable) hint.
			if ( empty( $stored['authority'] ) ) {
				$stored['authority'] = self::tier_inferred();
			}
			return $stored;
		}
		return self::empty_envelope( $scope, $id );
	}

	/**
	 * The scheduled-date hint for an estimate of the billing system. GET_OPTION ONLY.
	 *
	 * @param string   $num    Its id there, or its number (never a CRM search).
	 * @param int|null $viewer Reserved: the reader whose surface will STATE the hint (that
	 *                         surface routes it through ZDZ_Answer_Authority::gate()).
	 * @return array
	 */
	public static function for_estimate( string $num, ?int $viewer = null ): array {
		return self::by_id_or_number( 'estimate', $num );
	}

	/** The scheduled-date hint for an invoice of the billing system, by its id or its number. GET_OPTION ONLY. */
	public static function for_invoice( string $num, ?int $viewer = null ): array {
		return self::by_id_or_number( 'invoice', $num );
	}

	private static function by_id_or_number( string $scope, string $num ): array {
		$e = self::infer( array( 'scope' => $scope, 'id' => $num ) );
		return '' !== $e['date'] ? $e : self::infer( array( 'scope' => $scope . '_no', 'id' => self::number_key( $num ) ) );
	}

	/** A document's number without the zeros in front of it ("0001001" and "1001" are one). PURE. */
	public static function number_key( string $num ): string {
		$num = trim( $num );
		$cut = ltrim( $num, '0' );
		return '' !== $cut ? $cut : $num;
	}

	/** Which of these documents have a hint: the 'scope:id' refs among $refs that one is kept for. One option read. */
	public static function known( array $refs ): array {
		$index = get_option( self::INDEX_OPTION, array() );
		return is_array( $index ) ? array_values( array_filter( array_map( 'strval', $refs ), static function ( $r ) use ( $index ) {
			return isset( $index[ $r ] );
		} ) ) : array();
	}

	/**
	 * What the CRM says beside a hint, as facts for a screen: { name, owner, date, agrees }, each '' when it says nothing.
	 * `agrees`: 'yes' when the CRM's day is the paper's, 'no' when it is another, '' without one.
	 */
	public static function crm_beside( array $env ): array {
		$day = (string) ( $env['crm_date'] ?? '' );
		return array(
			'name'   => (string) ( $env['crm_name'] ?? '' ),
			'owner'  => (string) ( $env['crm_owner'] ?? '' ),
			'date'   => $day,
			'agrees' => '' === $day ? '' : ( $day === (string) ( $env['date'] ?? '' ) ? 'yes' : 'no' ),
		);
	}

	/** The scheduled-date hint for a CRM lead. GET_OPTION ONLY. */
	public static function for_lead( int $lead_id, ?int $viewer = null ): array {
		return self::infer( array( 'scope' => 'lead', 'id' => (string) $lead_id ) );
	}

	/**
	 * Resolve staff initials to a user id. Never a guess.
	 *
	 *   1. the business's own map (`zdz_infer_initials_map`, 'AB' => user_id), and the short code on each person's profile:
	 *      the one person they name. A code that two people hold names nobody;
	 *   2. else the one person of ZDZ_Party::selectable_people() whose name has these initials;
	 *   3. else 0. Two people with the same initials: 0, and a logged disposition.
	 *
	 * @param string $initials
	 * @return int user id, or 0 when unmapped / ambiguous / unknown.
	 */
	public static function resolve_assignee( string $initials ): int {
		$key = self::initials_key( $initials );
		if ( '' === $key ) {
			return 0;
		}
		$told = array();
		$map  = apply_filters( 'zdz_infer_initials_map', array() );
		foreach ( is_array( $map ) ? $map : array() as $k => $uid ) {
			if ( self::initials_key( (string) $k ) === $key && (int) $uid > 0 ) {
				$told[] = (int) $uid;
			}
		}
		$people = class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ? (array) ZDZ_Party::selectable_people() : array();
		$named  = array();
		foreach ( $people as $person ) {
			$uid = (int) ( $person['id'] ?? 0 );
			if ( $uid <= 0 ) {
				continue;
			}
			foreach ( function_exists( 'get_user_meta' ) ? array( 'zdz_user_initials', 'zdz_salesperson_initials' ) : array() as $meta ) {
				if ( self::initials_key( (string) get_user_meta( $uid, $meta, true ) ) === $key ) {
					$told[] = $uid;
				}
			}
			if ( self::initials_key( (string) ( $person['initials'] ?? '' ) ) === $key ) {
				$named[] = $uid;
			}
		}
		foreach ( array( $told, $named ) as $who ) {
			$who = array_values( array_unique( $who ) );
			if ( 1 === count( $who ) ) {
				return $who[0];
			}
			if ( $who ) {
				self::log_disposition( 'assignee_ambiguous', array( 'candidates' => count( $who ) ) );
				return 0; // never a guess
			}
		}
		return 0;
	}

	/** Letters only, in capitals, of any alphabet. PURE. */
	private static function initials_key( string $s ): string {
		$s = (string) preg_replace( '/[^\p{L}]+/u', '', $s );
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $s, 'UTF-8' ) : strtoupper( $s );
	}

	/**
	 * THE ONLY NETWORK METHOD. Reads each registered source whose parser is there, runs the parser over its documents,
	 * lays the CRM's own word beside what was found (by a lead that is known locally, never a CRM search), and keeps
	 * exactly the hints found, each stamped TIER_INFERRED. Network work runs under the request guard/breaker when
	 * present; it refuses to run off a cron context (the network is cron-only) except on an administrator's own press.
	 *
	 * With no parser nothing is read, and hints kept from before are dropped.
	 */
	public static function cron_tick(): void {
		if ( ! self::is_cron_context() ) {
			error_log( '[Zdz_Inference] cron_tick invoked off a cron context — refusing (network is cron-only).' );
			return;
		}

		$parsers = self::parsers();
		$sources = array_filter( $parsers ? self::sources() : array(), static function ( $src ) use ( $parsers ) {
			return isset( $parsers[ $src['parser'] ] ) && is_callable( $parsers[ $src['parser'] ] );
		} );
		self::$diag_left = self::diag_budget(); // each tick gets its own diagnostic budget
		self::$cut       = array();

		$found = array(); // 'scope:id' => [ the hint, how firmly it answers for that document ]
		$whole = array(); // source key => were all its documents read?
		$read  = 0;
		foreach ( $sources as $src ) {
			$n                    = 0;
			$whole[ $src['key'] ] = self::walk_source( $src, $parsers[ $src['parser'] ], $found, $n );
			$read                += $n;
		}
		if ( ! $sources && ! get_option( self::INDEX_OPTION, array() ) ) {
			return;
		}
		$crm   = self::beside_from_crm( $found );
		$hints = self::keep( $found, $whole );
		if ( $sources ) {
			update_option( self::LAST_OPTION, array(
				'status' => in_array( false, $whole, true ) ? 'part' : 'ok',
				'at'     => time(),
				'read'   => $read,
				'hints'  => $hints,
				'crm'    => $crm,
			), false );
		}
	}

	/** Read the paperwork now, for an administrator who asked for it (whoever calls has checked that). */
	public static function run_now(): void {
		self::$asked = true;
		try {
			self::cron_tick();
		} finally {
			self::$asked = false;
		}
	}

	/** What the last run found (LAST_OPTION), or null when there was none. */
	public static function last_run(): ?array {
		$l = get_option( self::LAST_OPTION, null );
		return is_array( $l ) && ! empty( $l['at'] ) ? $l : null;
	}

	/**
	 * A ready-to-use shared gateway bound to the inference model slot, for a parser that
	 * wants model help turning unstructured text into a structured hint. The parser MUST
	 * use this (or ZDZ_Model_Registry::gateway() directly) — never a private client. Returns null if the registry/gateway is unavailable (degrade).
	 *
	 * @return ZDZ_Core_Poe|null
	 */
	public static function gateway() {
		if ( ! class_exists( 'ZDZ_Model_Registry' ) ) {
			return null;
		}
		$slot = (string) apply_filters( 'zdz_inference_model_slot', 'planner' );
		return ZDZ_Model_Registry::gateway( $slot );
	}

	// ─────────────────────────────────────────────────────────────────
	// SOURCES AND PARSERS
	// ─────────────────────────────────────────────────────────────────

	/**
	 * The registered inference sources. Each descriptor:
	 *   [ 'key'    => string  (also the cache scope, e.g. 'estimate'),
	 *     'provider'=> string (a Connections id, e.g. 'freshbooks' — the breaker key),
	 *     'reader' => callable(int $limit): array   (its documents; throws when they cannot be read, and calls
	 *                 Zdz_Inference::cut() when there are more than it gives),
	 *     'id_of'  => callable(array $doc): string  (the local document id),
	 *     'number_of' => callable(array $doc): string (optional: its number, which finds the hint too),
	 *     'answers_for' => callable(array $doc): string[] (optional: other documents, as 'scope:id', this one is the
	 *                 later word on: an invoice for the estimate it was made from),
	 *     'parser' => string  (a `zdz_inference_parser` slug) ]
	 *
	 * The estimate and invoice sources read the billing system; the filter adds to them or replaces them.
	 *
	 * @return array<int,array>
	 */
	public static function sources(): array {
		$defaults = self::default_sources();
		$sources  = apply_filters( 'zdz_inference_sources', $defaults );
		if ( ! is_array( $sources ) ) {
			return array();
		}
		$out = array();
		foreach ( $sources as $src ) {
			if ( is_array( $src ) && ! empty( $src['key'] ) && ! empty( $src['reader'] ) && is_callable( $src['reader'] ) ) {
				$src['key']    = sanitize_key( (string) $src['key'] );
				$src['parser'] = isset( $src['parser'] ) ? (string) $src['parser'] : '';
				$out[]         = $src;
			}
		}
		return $out;
	}

	/**
	 * The registered parsers: slug => callable(array $doc, array $identity): array.
	 * A parser returns a partial hint ['date','time','tz','assignee','confidence','basis'] or
	 * an empty array. The reader of dates (Zdz_Inference_Dates) adds itself while the business has it on.
	 *
	 * @return array<string,callable>
	 */
	public static function parsers(): array {
		$parsers = apply_filters( 'zdz_inference_parser', array() );
		return is_array( $parsers ) ? $parsers : array();
	}

	/**
	 * What a parser is handed beside the document: which source it is from, and whatever a filter adds.
	 *
	 * @param array $src The source descriptor.
	 * @return array
	 */
	public static function identity_bundle( array $src ): array {
		$b = apply_filters( 'zdz_inference_identity', array(), $src );
		return array( 'source' => (string) $src['key'], 'tz_default' => self::tz_name() ) + ( is_array( $b ) ? $b : array() );
	}

	/** The site's time zone, by name. */
	private static function tz_name(): string {
		$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : null;
		return (string) apply_filters( 'zdz_inference_tz_default', $tz instanceof DateTimeZone ? $tz->getName() : 'UTC' );
	}

	// ─────────────────────────────────────────────────────────────────
	// CRON INTERNALS (network; guard/breaker-wrapped; the only writers of the store)
	// ─────────────────────────────────────────────────────────────────

	/**
	 * Read a source's documents and parse each, into $found. Prefers the shared
	 * sweep (lock + wall-clock budget + reserve-next-call + breaker + starved-pass log);
	 * degrades to a bounded, breaker-aware loop when the sweep is absent.
	 *
	 * @param array    $src    The source descriptor.
	 * @param callable $parser The resolved parser callable.
	 * @param array    $found  Filled: 'scope:id' => [ hint, firmness ].
	 * @param int      $n      Filled: documents read.
	 * @return bool Were all its documents read? Only then does a hint that was not found again go.
	 */
	private static function walk_source( array $src, callable $parser, array &$found, int &$n ): bool {
		$service = 'inference:' . ( isset( $src['provider'] ) ? (string) $src['provider'] : (string) $src['key'] );
		$limit   = self::max_docs();
		$ok      = false;
		$source  = static function ( $batch ) use ( $src, &$ok ) {
			$docs = self::read_docs( $src, (int) $batch );
			$ok   = null !== $docs;
			return $docs ?? array();
		};
		$work = static function ( $doc ) use ( $src, $parser, &$found, &$n ) {
			$n++;
			self::process_doc( $src, $doc, $parser, $found );
		};
		$left = 0;

		if ( class_exists( 'Zdz_Sweep' ) ) {
			$r    = Zdz_Sweep::run( 'zdz_inference_' . $src['key'], $source, $work, array( 'service' => $service, 'batch_limit' => $limit ) );
			$left = (int) ( $r['deferred'] ?? 0 );
		} else {
			// ── Degrade: a bounded, breaker-aware loop (no sweep helper present). ──
			foreach ( $source( $limit ) as $doc ) {
				if ( $left > 0 || ( class_exists( 'Zdz_Service_Breaker' ) && Zdz_Service_Breaker::is_open( $service ) ) ) {
					$left++;
					continue;
				}
				$work( $doc );
			}
		}
		return $ok && 0 === $left && empty( self::$cut[ $src['key'] ] );
	}

	/** A reader says that a source has more documents than it gave. */
	public static function cut( string $source_key ): void {
		self::$cut[ $source_key ] = true;
	}

	/**
	 * A source's documents (a Connections read — never a private client), or null when they could not be read.
	 *
	 * @return array<int,array>|null
	 */
	private static function read_docs( array $src, int $limit ): ?array {
		if ( empty( $src['reader'] ) || ! is_callable( $src['reader'] ) ) {
			return null;
		}
		try {
			$docs = call_user_func( $src['reader'], max( 1, $limit ) );
		} catch ( \Throwable $e ) {
			error_log( '[Zdz_Inference] source "' . (string) $src['key'] . '" reader failed: ' . $e->getMessage() );
			return null;
		}
		if ( ! is_array( $docs ) ) {
			return null;
		}
		$docs = array_values( array_filter( $docs, 'is_array' ) );
		if ( count( $docs ) > $limit ) {
			self::cut( (string) $src['key'] );
		}
		return array_slice( $docs, 0, max( 1, $limit ) );
	}

	/** How firmly a hint answers for a document: by its number, by its id, or as the later word on it. */
	const BY_NUMBER = 1;
	const BY_ID     = 2;
	const LATER     = 3;

	/**
	 * Run the parser over one document; a dated hint is minted (TIER_INFERRED) and put in $found, under every document it
	 * answers for. A pure read: nothing is stored here.
	 */
	private static function process_doc( array $src, array $doc, callable $parser, array &$found ): void {
		$id = self::doc_id( $src, $doc );
		if ( '' === $id ) {
			return;
		}

		try {
			$hint = call_user_func( $parser, $doc, self::identity_bundle( $src ) );
		} catch ( \Throwable $e ) {
			error_log( '[Zdz_Inference] parser "' . (string) $src['parser'] . '" failed on ' . (string) $src['key'] . ' #' . $id . ': ' . $e->getMessage() );
			return;
		}
		if ( ! is_array( $hint ) || empty( $hint['date'] ) ) {
			// No date read — nothing to record (a blank is read, not inferred). A parser that
			// expected a date and found none says so in 'diag' (+ the free text it read in
			// 'diag_text'), so "report what you failed to read" is one bounded, name-free line.
			if ( is_array( $hint ) && ! empty( $hint['diag'] ) && is_string( $hint['diag'] ) ) {
				self::diag(
					(string) $src['key'],
					$id,
					$hint['diag'],
					( isset( $hint['diag_text'] ) && is_array( $hint['diag_text'] ) ) ? $hint['diag_text'] : array()
				);
			}
			return;
		}

		$env  = self::mint_envelope( $hint, (string) $src['key'], $id );
		$refs = array( $src['key'] . ':' . $id => self::BY_ID );
		$num  = self::number_key( self::ask( $src, 'number_of', $doc, '' ) );
		if ( '' !== $num ) {
			$refs[ $src['key'] . '_no:' . $num ] = self::BY_NUMBER;
		}
		foreach ( (array) self::ask( $src, 'answers_for', $doc, array() ) as $r ) {
			if ( is_string( $r ) && 1 === preg_match( '/\A[a-z0-9_]+:.+\z/', $r ) ) {
				$refs[ $r ] = self::LATER;
			}
		}
		foreach ( $refs as $ref => $firm ) {
			if ( ! isset( $found[ $ref ] ) || $firm > $found[ $ref ][1] ) {
				$found[ $ref ] = array( $env, $firm );
			}
		}
	}

	/** What a source says of a document through one of its optional callables. */
	private static function ask( array $src, string $what, array $doc, $none ) {
		if ( ! isset( $src[ $what ] ) || ! is_callable( $src[ $what ] ) ) {
			return $none;
		}
		try {
			$v = call_user_func( $src[ $what ], $doc );
		} catch ( \Throwable $e ) {
			return $none;
		}
		return gettype( $v ) === gettype( $none ) ? $v : $none;
	}

	/**
	 * Lay the CRM's own word beside each hint whose lead is known: the customer's name there, whose lead it is, and the
	 * first day an activity of the lead has. Read, never written; at most max_crm_reads() leads a run, and what is known of
	 * a lead already is used again for CRM_EVERY. The lead comes from `zdz_infer_lead_map` ( array, string[] $refs ),
	 * 'scope:id' => lead id: never a search in the CRM.
	 *
	 * @param array $found 'scope:id' => [ hint, firmness ], changed in place.
	 * @return int hints the CRM said something about
	 */
	private static function beside_from_crm( array &$found ): int {
		$map = $found ? apply_filters( 'zdz_infer_lead_map', array(), array_keys( $found ) ) : array();
		if ( ! is_array( $map ) || ! $map ) {
			return 0;
		}
		$known = array(); // lead id => what is kept of it
		$ask   = array();
		foreach ( $found as $ref => $f ) {
			$lead = (int) ( $map[ $ref ] ?? 0 );
			if ( $lead <= 0 ) {
				continue;
			}
			$was = get_option( 'zdz_infer_' . md5( (string) $ref ), null );
			if ( is_array( $was ) && $lead === (int) ( $was['crm_lead_id'] ?? 0 ) && time() - (int) ( $was['crm_at'] ?? 0 ) < self::CRM_EVERY ) {
				$known[ $lead ] = array_intersect_key( $was, array_flip( self::CRM_KEYS ) );
			} else {
				$ask[ $lead ] = $lead;
			}
		}
		$ask = array_slice( array_values( array_diff_key( $ask, $known ) ), 0, self::max_crm_reads() );
		$ns  = $ask && class_exists( 'ZDZ_Core_Nutshell' ) ? new ZDZ_Core_Nutshell() : null;
		if ( $ns && method_exists( $ns, 'is_configured' ) && $ns->is_configured() ) {
			$source = static function () use ( $ask ) {
				return $ask;
			};
			$work = static function ( $lead ) use ( $ns, &$known ) {
				$k = self::read_lead( $ns, (int) $lead );
				if ( $k ) {
					$known[ (int) $lead ] = $k;
				}
			};
			if ( class_exists( 'Zdz_Sweep' ) ) {
				Zdz_Sweep::run( 'zdz_inference_crm', $source, $work, array( 'service' => 'nutshell', 'batch_limit' => count( $ask ) ) );
			} else {
				array_map( $work, $ask );
			}
		}
		$n = 0;
		foreach ( $found as $ref => $f ) {
			$lead = (int) ( $map[ $ref ] ?? 0 );
			if ( isset( $known[ $lead ] ) ) {
				$found[ $ref ][0] = array_merge( $f[0], $known[ $lead ] );
				$n++;
			}
		}
		return $n;
	}

	/** What a hint keeps of the CRM. */
	const CRM_KEYS = array( 'crm_lead_id', 'crm_at', 'crm_name', 'crm_owner', 'crm_date' );

	/** One lead, read only: what is kept of it, or null when it could not be read. */
	private static function read_lead( $ns, int $lead_id ): ?array {
		try {
			$lead = $ns->get_lead( $lead_id, 'REV_NEWEST' );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_array( $lead ) ? array(
			'crm_lead_id' => $lead_id,
			'crm_at'      => time(),
			'crm_name'    => self::name_in( $lead['contacts'][0] ?? null ),
			'crm_owner'   => self::name_in( isset( $lead['assignee'][0] ) ? $lead['assignee'][0] : ( $lead['assignee'] ?? null ) ),
			'crm_date'    => self::activity_day( $ns, $lead_id ),
		) : null;
	}

	/** The name in a CRM record, whichever of its shapes it comes in; '' for none. PURE. */
	private static function name_in( $record ): string {
		$n = is_array( $record ) ? ( $record['name'] ?? '' ) : '';
		$n = is_array( $n ) ? ( $n['displayName'] ?? ( $n['display'] ?? '' ) ) : $n;
		$n = is_scalar( $n ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $n ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $n, 0, 120 ) : substr( $n, 0, 120 );
	}

	/** The first day an activity of this lead has ('Y-m-d' on the site's clock), or ''. One that does not name the lead is passed over. */
	private static function activity_day( $ns, int $lead_id ): string {
		if ( ! method_exists( $ns, 'get_activities' ) ) {
			return '';
		}
		try {
			$acts = $ns->get_activities( array( 'query' => array( 'leadId' => $lead_id ), 'limit' => 25 ) );
		} catch ( \Throwable $e ) {
			return '';
		}
		$first = '';
		foreach ( is_array( $acts ) ? $acts : array() as $a ) {
			if ( ! is_array( $a ) || ! self::names_lead( $a, $lead_id ) ) {
				continue;
			}
			$raw = '';
			foreach ( array( 'scheduledTime', 'startTime', 'dueTime', 'logTime', 'date' ) as $k ) {
				if ( ! empty( $a[ $k ] ) && is_scalar( $a[ $k ] ) ) {
					$raw = trim( (string) $a[ $k ] );
					break;
				}
			}
			try {
				$day = '' === $raw ? '' : ( new DateTimeImmutable( ctype_digit( $raw ) ? '@' . $raw : $raw, new DateTimeZone( self::tz_name() ) ) )->setTimezone( new DateTimeZone( self::tz_name() ) )->format( 'Y-m-d' );
			} catch ( \Throwable $e ) {
				$day = '';
			}
			if ( '' !== $day && ( '' === $first || $day < $first ) ) {
				$first = $day;
			}
		}
		return $first;
	}

	/** Does an activity say that it is of this lead? PURE. */
	private static function names_lead( array $a, int $lead_id ): bool {
		$ids = array( $a['leadId'] ?? 0, is_array( $a['lead'] ?? null ) ? ( $a['lead']['id'] ?? 0 ) : 0 );
		foreach ( array( is_array( $a['links'] ?? null ) ? ( $a['links']['leads'] ?? null ) : null, $a['leads'] ?? null ) as $set ) {
			foreach ( is_array( $set ) ? $set : array() as $v ) {
				$ids[] = is_array( $v ) ? ( $v['id'] ?? 0 ) : $v;
			}
		}
		return in_array( $lead_id, array_map( 'intval', array_filter( $ids, 'is_scalar' ) ), true );
	}

	/**
	 * Mint a full envelope from a parser's partial hint. TIER_INFERRED is ENFORCED here
	 * and cannot be overridden by a caller — a guess never launders into a fact.
	 */
	private static function mint_envelope( array $hint, string $scope, string $id ): array {
		$date     = isset( $hint['date'] ) ? (string) $hint['date'] : '';
		$time     = isset( $hint['time'] ) ? (string) $hint['time'] : '';
		$tz       = ( isset( $hint['tz'] ) && '' !== (string) $hint['tz'] )
			? (string) $hint['tz']
			: self::tz_name();
		$initials = isset( $hint['assignee'] ) ? (string) $hint['assignee'] : '';

		return array(
			'date'             => $date,
			'time'             => $time,
			'start_utc'        => self::compute_start_utc( $date, $time, $tz ),
			'tz'               => $tz,
			'assignee'         => $initials,
			'assignee_user_id' => ( '' !== $initials ) ? self::resolve_assignee( $initials ) : 0,
			'source'           => $scope,
			'doc'              => $id,
			'confidence'       => isset( $hint['confidence'] ) ? (string) $hint['confidence'] : '',
			'basis'            => isset( $hint['basis'] ) ? (string) $hint['basis'] : '',
			'authority'        => self::tier_inferred(), // ENFORCED — never a caller value.
			'cached_at'        => time(),
		);
	}

	/** The shape returned on a miss: everything empty, authority UNKNOWN, cached_at 0. */
	private static function empty_envelope( string $scope, string $id ): array {
		return array(
			'date'             => '',
			'time'             => '',
			'start_utc'        => null,
			'tz'               => self::tz_name(),
			'assignee'         => '',
			'assignee_user_id' => 0,
			'source'           => $scope,
			'confidence'       => '',
			'basis'            => '',
			'authority'        => self::tier_unknown(),
			'cached_at'        => 0,
		);
	}

	/**
	 * Keep exactly what was found. A hint that was not found again goes, unless the source it came from could not be read
	 * whole: then it stays as it was (HINT_MAX_AGE lets it lapse), and a hint of a lesser paper does not take its place.
	 *
	 * @param array $found 'scope:id' => [ hint, firmness ]
	 * @param array $whole source key => were all its documents read?
	 * @return int documents that have a hint now
	 */
	private static function keep( array $found, array $whole ): int {
		$was  = get_option( self::INDEX_OPTION, array() );
		$drop = array();
		foreach ( array_map( 'strval', array_keys( is_array( $was ) ? $was : array() ) ) as $ref ) {
			$old  = get_option( 'zdz_infer_' . md5( $ref ), null );
			$from = is_array( $old ) ? (string) ( $old['source'] ?? '' ) : '';
			if ( is_array( $old ) && isset( $whole[ $from ] ) && ! $whole[ $from ] ) {
				if ( ! isset( $found[ $ref ] ) || ( $from !== $found[ $ref ][0]['source'] && $found[ $ref ][1] < self::LATER ) ) {
					$found[ $ref ] = array( null, self::LATER ); // its own source could not say: as it was
				}
			} elseif ( ! isset( $found[ $ref ] ) ) {
				$drop[] = $ref;
			}
		}
		self::store_inference( $found, $drop, is_array( $was ) ? $was : array() );
		$docs = array();
		foreach ( $found as $f ) {
			if ( $f[0] ) {
				$docs[ $f[0]['source'] . ':' . $f[0]['doc'] ] = true;
			}
		}
		return count( $docs );
	}

	/**
	 * THE ONE WRITE METHOD (the zero-writes chokepoint). Writes ONLY non-autoloaded
	 * `zdz_infer_*` options: the hints, the index of them, and the hints that went. There is no
	 * other persistence in this class, and this method touches no source-of-truth store.
	 *
	 * @param array    $found 'scope:id' => [ hint or null (leave the stored one), firmness ]
	 * @param string[] $drop  the 'scope:id' of each hint that goes
	 * @param array    $was   the index as it stands
	 */
	private static function store_inference( array $found, array $drop, array $was ): void {
		$cap = max( 1, (int) apply_filters( 'zdz_inference_index_cap', 20000 ) );
		$new = array();
		foreach ( array_slice( $found, 0, $cap, true ) as $ref => $f ) {
			$new[ $ref ] = 'zdz_infer_' . md5( (string) $ref );
			if ( $f[0] ) {
				update_option( 'zdz_infer_' . md5( (string) $ref ), $f[0], false ); // non-autoloaded (no per-request bloat)
			}
		}
		foreach ( $drop as $ref ) {
			delete_option( 'zdz_infer_' . md5( $ref ) );
		}
		if ( $new !== $was ) {
			update_option( self::INDEX_OPTION, $new, false );
		}
	}

	// ─────────────────────────────────────────────────────────────────
	// HELPERS
	// ─────────────────────────────────────────────────────────────────

	/** Canonical, collision-resistant, non-guessable-shape store key for a hint. */
	private static function store_key( string $scope, string $id ): string {
		return 'zdz_infer_' . md5( $scope . ':' . $id );
	}

	/** Extract the local document id via the source's id_of, else common id fields. */
	private static function doc_id( array $src, array $doc ): string {
		if ( isset( $src['id_of'] ) && is_callable( $src['id_of'] ) ) {
			try {
				return (string) call_user_func( $src['id_of'], $doc );
			} catch ( \Throwable $e ) {
				return '';
			}
		}
		foreach ( array( 'estimateid', 'invoiceid', 'id', 'number', 'num' ) as $f ) {
			if ( isset( $doc[ $f ] ) && '' !== (string) $doc[ $f ] ) {
				return (string) $doc[ $f ];
			}
		}
		return '';
	}

	/** Resolve date+time (in tz) to a UTC unix timestamp, or null when unparseable. */
	private static function compute_start_utc( string $date, string $time, string $tz ): ?int {
		if ( '' === $date ) {
			return null;
		}
		try {
			$zone = new DateTimeZone( '' !== $tz ? $tz : 'UTC' );
			$spec = $date . ( ( '' !== $time ) ? ( ' ' . $time ) : ' 00:00' );
			$dt   = new DateTime( $spec, $zone );
			return $dt->getTimestamp();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** TIER_INFERRED, degrading to the literal tier string if the gate class is absent. */
	private static function tier_inferred(): string {
		return class_exists( 'ZDZ_Answer_Authority' ) ? ZDZ_Answer_Authority::TIER_INFERRED : 'inferred';
	}

	/** TIER_UNKNOWN, degrading to the literal tier string if the gate class is absent. */
	private static function tier_unknown(): string {
		return class_exists( 'ZDZ_Answer_Authority' ) ? ZDZ_Answer_Authority::TIER_UNKNOWN : 'unknown';
	}

	/**
	 * One diagnostic line for a document the parser could not date, bounded twice:
	 *
	 *   - at most diag_budget() lines per cron tick, and only a line actually written uses
	 *     the budget (a document already reported today costs nothing);
	 *   - each source + document at most once a DAY (a transient marker), because the same
	 *     undated documents come back on every tick and a line repeated every few minutes
	 *     drowns the log it is meant to inform.
	 *
	 * The message is the parser's own (it must hold ids, codes and counts only). Free text
	 * read from the document goes in $free_text and is logged as its shape(), never as what
	 * it says — a customer's name or street never reaches debug.log.
	 *
	 * @param string   $source_key The source descriptor key.
	 * @param string   $doc_id     The document id within that source.
	 * @param string   $message    What was expected and not found (no free text).
	 * @param string[] $free_text  Label => text the parser read (logged as shapes).
	 * @return bool True when a line was written.
	 */
	public static function diag( string $source_key, string $doc_id, string $message, array $free_text = array() ): bool {
		if ( null === self::$diag_left ) {
			self::$diag_left = self::diag_budget();
		}
		if ( self::$diag_left <= 0 ) {
			return false;
		}
		$seen = self::DIAG_PREFIX . md5( $source_key . '|' . $doc_id );
		if ( function_exists( 'get_transient' ) && get_transient( $seen ) ) {
			return false;
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $seen, 1, defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 );
		}
		$parts = array();
		foreach ( $free_text as $label => $text ) {
			$label   = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $label ) );
			$parts[] = ( '' !== $label ? $label . '=' : '' ) . '"' . self::shape( (string) $text ) . '"';
		}
		self::$diag_left--;
		error_log( sprintf(
			'[Zdz_Inference] %s #%s produced no date: %s%s (logged once a day per document)',
			sanitize_key( $source_key ),
			preg_replace( '/[^A-Za-z0-9_.:-]/', '', $doc_id ),
			trim( preg_replace( '/\s+/', ' ', $message ) ),
			$parts ? ' | ' . implode( ' ', $parts ) : ''
		) );
		return true;
	}

	/**
	 * What a free-text line LOOKS like, without what it SAYS, for a diagnostic that must not
	 * put a customer's name in debug.log. Each word becomes its first letter and its length
	 * ("Alex Jordan, Oak Street" -> "A4 J6, O3 S6"); punctuation, digits and a short code in
	 * parentheses ("(AB)") stay, because those are what a parser keys on. Pure.
	 *
	 * @param string $s
	 * @return string
	 */
	public static function shape( string $s ): string {
		$out = preg_replace_callback(
			'/\(([A-Z]{1,4})\)|(\p{L})(\p{L}*)/u',
			static function ( $m ) {
				if ( isset( $m[1] ) && '' !== $m[1] ) {
					return $m[0];
				}
				$word = $m[2] . $m[3];
				return $m[2] . ( function_exists( 'mb_strlen' ) ? mb_strlen( $word, 'UTF-8' ) : strlen( $word ) );
			},
			$s
		);
		return is_string( $out ) ? $out : '';
	}

	/** Nothing silent: every drop/ambiguity is a logged disposition. */
	private static function log_disposition( string $code, array $detail = array() ): void {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'zdz_disposition', 'inference', array_merge( array( 'code' => $code ), $detail ) );
		}
		error_log( '[Zdz_Inference] ' . $code . ' ' . wp_json_encode( $detail ) );
	}

	/**
	 * Is this a cron (or explicitly-permitted maintenance) context? The network path
	 * runs ONLY here; an interactive request can never trigger a source read.
	 */
	private static function is_cron_context(): bool {
		if ( self::$asked ) {
			return true;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return true;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		return (bool) apply_filters( 'zdz_inference_force_tick', false );
	}

	/**
	 * The billing system's estimates and invoices, read through its adapter; nothing is read until credentials exist, nor
	 * while no parser answers to `install_date`.
	 *
	 * @return array<int,array>
	 */
	private static function default_sources(): array {
		return array(
			array(
				'key'       => 'estimate',
				'provider'  => 'freshbooks',
				'parser'    => 'install_date',
				'reader'    => array( __CLASS__, 'read_estimates' ),
				'id_of'     => static function ( $doc ) {
					return (string) ( $doc['estimateid'] ?? ( $doc['id'] ?? '' ) );
				},
				'number_of' => static function ( $doc ) {
					return (string) ( $doc['estimate_number'] ?? '' );
				},
			),
			array(
				'key'         => 'invoice',
				'provider'    => 'freshbooks',
				'parser'      => 'install_date',
				'reader'      => array( __CLASS__, 'read_invoices' ),
				'id_of'       => static function ( $doc ) {
					return (string) ( $doc['invoiceid'] ?? ( $doc['id'] ?? '' ) );
				},
				'number_of'   => static function ( $doc ) {
					return (string) ( $doc['invoice_number'] ?? '' );
				},
				'answers_for' => static function ( $doc ) {
					$from = (string) preg_replace( '/\D+/', '', (string) ( $doc['estimateid'] ?? '' ) );
					return '' !== trim( $from, '0' ) ? array( 'estimate:' . $from ) : array();
				},
			),
		);
	}

	/**
	 * The billing system's estimates of the last while that the customer said yes to: a quote nobody accepted has no day to
	 * suggest. Inert without credentials.
	 *
	 * @return array<int,array>
	 */
	public static function read_estimates( int $limit ): array {
		return array_values( array_filter( self::read_billing( 'estimates', $limit ), static function ( $doc ) {
			if ( class_exists( 'ZEST_FreshBooks' ) && method_exists( 'ZEST_FreshBooks', 'reads_accepted' ) ) {
				return ZEST_FreshBooks::reads_accepted( $doc );
			}
			return in_array( strtolower( (string) ( $doc['ui_status'] ?? '' ) ), array( 'accepted', 'invoiced' ), true );
		} ) );
	}

	/**
	 * The billing system's invoices of the last while. Inert without credentials.
	 *
	 * @return array<int,array>
	 */
	public static function read_invoices( int $limit ): array {
		return self::read_billing( 'invoices', $limit );
	}

	/** Every page of a list, dated window_days() back at most, deleted documents left out. Throws when a page cannot be read. */
	private static function read_billing( string $list, int $limit ): array {
		$fb = class_exists( 'ZDZ_Core_FreshBooks' ) ? new ZDZ_Core_FreshBooks() : null;
		if ( ! $fb || ! method_exists( $fb, 'list_page' ) || ! $fb->is_configured() ) {
			return array();
		}
		$key    = 'estimates' === $list ? 'estimate' : 'invoice';
		$search = apply_filters( 'zdz_inference_source_query', array( 'date_min' => gmdate( 'Y-m-d', time() - self::window_days() * 86400 ) ), $key );
		$out    = array();
		$page   = 1;
		do {
			if ( $page > 1 && class_exists( 'Zdz_Request_Guard' ) && ! Zdz_Request_Guard::can_afford( null ) ) {
				self::cut( $key ); // the rest waits for the next run
				break;
			}
			$got = $fb->list_page( $list, is_array( $search ) ? $search : array(), $page );
			foreach ( $got['items'] as $doc ) {
				if ( is_array( $doc ) && 1 !== (int) ( $doc['vis_state'] ?? 0 ) ) {
					$out[] = $doc;
				}
			}
			if ( $page < (int) $got['pages'] && count( $out ) >= $limit ) {
				self::cut( $key );
				error_log( '[Zdz_Inference] more ' . $list . ' than a run reads (' . (int) $limit . '); the rest is not looked at.' );
				break;
			}
			$page++;
		} while ( $page <= (int) $got['pages'] );
		return $out;
	}

	// ─────────────────────────────────────────────────────────────────
	// SELF-BOOT (cron only)
	// ─────────────────────────────────────────────────────────────────

	public static function boot(): void {
		// Schedule the maintenance tick (recurrence filterable; WP built-in default).
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
		// Register the cron handler — the ONLY network entry point.
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_tick' ) );
	}

	/** Ensure the advisory tick is scheduled (idempotent). Never runs on a request path. */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$recurrence = (string) apply_filters( 'zdz_inference_cron_recurrence', 'hourly' );
			wp_schedule_event( time() + 300, $recurrence, self::CRON_HOOK );
		}
	}
}

Zdz_Inference::boot();

endif;
