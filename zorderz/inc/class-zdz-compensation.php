<?php
/**
 * ZDZ_Compensation — the Compensation Core service.
 *
 * The single authority for HOW people are paid: commission structures and tiers,
 * shared-job split policies, piece rates, minimums per kind of product, ledger
 * kinds that earn nothing, what a part-paid invoice earns, the payability gate, and
 * the attribution-precedence contract. Every consumer (the Commission
 * app, its piece-rate pay, its bridge to Analytics) reads its settings from here.
 *
 * What the code decides: which structures, split policies, and ledger kinds there
 * are, how a tier is worked out, and the safety floor (never pay commission on
 * refunded or non-sale money; never trust a provider's own "paid" filter).
 *
 * What the business decides: every rate, tier ceiling, piece rate, minimum,
 * and each person's plan. They are kept in wp_options and in user
 * meta, and none exists until an administrator or an Identity Pack sets it. A
 * person with no plan is `configured => false`: callers flag it and pay nothing,
 * and no rate is ever assumed.
 *
 *   - The per-party short code is read from ZDZ_Party under the key `initials`
 *     (NOT `code`) and matched case-insensitively.
 *
 * Self-boots via ::init() at file end, like the other Core services.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Compensation {

	/* ==================================================================
	 * STRUCTURES, POLICIES, FLAGS
	 * ================================================================== */

	/**
	 * Commission structures. Which one a person has, and its figures, are the
	 * person's plan.
	 */
	const STRUCTURES = [ 'flat_rate', 'tiered', 'per_job_bonus', 'salary_only', 'piece_rate', 'formula' ];

	/**
	 * Shared-job split policies.
	 *   full      — no division; on a shared job it is pooled equally.
	 *   equal     — 1/N of the pool.
	 *   weight    — this rep's weight ÷ Σ weights of reps present.
	 *   own_share — a literal percent of the pool.
	 */
	const SPLIT_POLICIES = [ 'full', 'equal', 'weight', 'own_share' ];

	/**
	 * How the money of a shared sale is worked out before it is divided.
	 *   max, min, average, first   one rate for the sale, out of the rates of the people on it
	 *   own                        nobody shares a rate: each earns their own rate on their own part of the sale
	 */
	const POOL_RATE_POLICIES = [ 'max', 'min', 'average', 'first', 'own' ];

	/** What a plan's percentage is of: what is left of a sale after its costs, or what was billed. */
	const BASES = [ 'net', 'billed' ];

	/**
	 * What an invoice that is paid in part earns: all of its commission at once, the share that was paid, or nothing until
	 * it is paid in full. Commission only: pay by the piece counts a job once, on the day it is paid off.
	 */
	const PART_PAID = [ 'all', 'share', 'none' ];

	/** What happens to a sale whose commission is in question: it waits until a person looks at it, or it is paid as worked out. */
	const IN_QUESTION = [ 'wait', 'pay' ];

	/** Whom a commission statement shows the costs behind it: administrators, or everybody who may see the figure. */
	const STATEMENT_COSTS = [ 'administrators', 'everyone' ];

	/** The most steps a tiered plan can have. */
	const MAX_TIERS = 20;

	/** Pay-period cadences a plan may declare (labels only; the calendar drives finalisation). */
	const PAY_PERIODS = [ 'weekly', 'biweekly', 'semimonthly', 'monthly' ];

	/** The three independent flags a ledger kind carries (see ledger_kinds()). */
	const LEDGER_FLAGS = [ 'counts_toward_revenue', 'counts_toward_commission', 'counts_toward_units' ];

	/* ==================================================================
	 * OPTION KEYS  — absent until the business sets them.
	 * ================================================================== */

	const OPT_SETTINGS     = 'zdz_compensation_settings';      // settings, merged over the defaults below
	const OPT_PIECE_RATES  = 'zdz_compensation_piece_rates';   // item_id => { rate, unit }
	const OPT_MINIMUMS     = 'zdz_compensation_minimums';      // the least a sale of a kind of product pays
	const OPT_LEDGER_KINDS = 'zdz_compensation_ledger_kinds';  // the business's additions to the ledger kinds

	/** Per-party plan is stored in user meta under these keys. */
	const META_STRUCTURE   = 'zdz_comp_structure';
	const META_RATE        = 'zdz_comp_rate_percent';
	const META_BASE_PAY    = 'zdz_comp_base_pay';
	const META_BONUS       = 'zdz_comp_bonus_per_job';
	const META_TIERS       = 'zdz_comp_tiers';
	const META_PAY_PERIOD  = 'zdz_comp_pay_period';
	const META_BASE        = 'zdz_comp_base';                  // what the percentage is of (BASES)
	const META_SPLIT_POL   = 'zdz_comp_split_policy';
	const META_SPLIT_WT    = 'zdz_comp_split_weight';
	const META_SPLIT_OWN   = 'zdz_comp_split_own_share';
	const META_MIN_PARTY   = 'zdz_comp_minimum_party';         // opt-in: the product minimums apply to this person
	const META_IS_PIECE    = 'zdz_comp_is_piece_worker';       // paid per piece

	/** Request-level cache of the code → plan map. */
	private static $code_map = null;

	/** @var array<string,int[]> Codes more than one person answers to, read with $code_map. */
	private static $shared_codes = [];

	/** @var array<string,int[]>|null Codes typed on profiles => who has them, once a request. */
	private static $typed = null;

	/* ==================================================================
	 * BOOT
	 * ================================================================== */

	public static function init(): void {
		// Publish the mechanism enums + resolved config to any consumer that
		// prefers a filter to a class dependency (mirrors the Item Engine style).
		add_filter( 'zdz_compensation_structures', function ( $pre ) {
			return $pre ?: self::STRUCTURES;
		} );
		add_filter( 'zdz_compensation_split_policies', function ( $pre ) {
			return $pre ?: self::SPLIT_POLICIES;
		} );

		// Surface comp fields on the WP user profile for an admin who configures
		// per-party plans there. The Commission app also has its own settings UI.
		add_action( 'show_user_profile', [ __CLASS__, 'render_admin_fields' ] );
		add_action( 'edit_user_profile', [ __CLASS__, 'render_admin_fields' ] );
		add_action( 'personal_options_update', [ __CLASS__, 'save_admin_fields' ] );
		add_action( 'edit_user_profile_update', [ __CLASS__, 'save_admin_fields' ] );

		// An Identity Pack's compensation file fills the plans, piece rates, minimums and
		// mechanism settings through the pack's preview → confirm → snapshot → revert flow.
		add_filter( 'zdz_identity_pack_consumers', [ __CLASS__, 'pack_consumer' ] );
	}

	/* ==================================================================
	 * IDENTITY PACK — compensation.yml
	 *
	 *   plans:            [ { party: { initials | email | login }, structure, rate_percent,
	 *                         tiers: [ { ceiling, rate } ], base: net | billed, base_pay, bonus_per_job,
	 *                         pay_period, split_policy, split_weight, split_own_share,
	 *                         minimum_party, is_piece_worker, code } ]
	 *   piece_rates:      [ { item, rate, unit } ]
	 *   product_minimums: [ { id, item_subtype, min_job_gross, min_commission,
	 *                         applies_to_structures, applies_to_parties: [ party refs ] } ]
	 *   ledger_words:     { pass_through: [ words ], discount: [ … ] }   the business's own words, beside Core's, for a line
	 *                       that is no sale; the kinds are those of ledger_kinds()
	 *   settings:         { payability: { part_paid: all | share | none, in_question: wait | pay, statuses, money_tolerance },
	 *                       splits: { pool_rate_policy: max | min | average | first | own },
	 *                       attribution: { source: code | code_or_estimate, codes: letters | any, reserved_tokens: [ words ] },
	 *                       piece_rate_eligibility: { mode: per_job | company_wide, estimate: true | false },
	 *                       statement: { costs: administrators | everyone } }   (merged over the safe Core defaults)
	 *
	 * A party is named by initials (the roster's short code), e-mail or login. A person the site
	 * does not have is SKIPPED and said so: a plan is never given to someone else. The preview
	 * names how many plans change, never a rate. Nothing is written until the pack is applied;
	 * revert puts back every plan, rate and setting as it was (a plan the pack added is removed).
	 * ================================================================== */

	const PACK_SNAPSHOT = 'zdz_compensation_pack_snapshot';

	/** The plan fields a pack may set, in save_plan()'s words. */
	const PACK_PLAN_KEYS = [ 'structure', 'rate_percent', 'tiers', 'base_pay', 'bonus_per_job', 'pay_period', 'base', 'split_policy', 'split_weight', 'split_own_share', 'minimum_party', 'is_piece_worker' ];

	/** Every per-party meta key a plan uses (for snapshot and restore). */
	const PACK_META = [ 'zdz_comp_structure', 'zdz_comp_rate_percent', 'zdz_comp_base_pay', 'zdz_comp_bonus_per_job', 'zdz_comp_tiers', 'zdz_comp_pay_period', 'zdz_comp_base', 'zdz_comp_split_policy', 'zdz_comp_split_weight', 'zdz_comp_split_own_share', 'zdz_comp_minimum_party', 'zdz_comp_is_piece_worker', 'zdz_party_code' ];

	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : [];
		$consumers['compensation'] = [
			'files'    => [ 'compensation' ],
			'preview'  => [ __CLASS__, 'pack_preview' ],
			'apply'    => [ __CLASS__, 'pack_apply' ],
			'snapshot' => [ __CLASS__, 'pack_snapshot' ],
			'restore'  => [ __CLASS__, 'pack_restore' ],
		];
		return $consumers;
	}

	/**
	 * A pack's party reference → a user id, or 0. Exactly one person must match: two people
	 * with the same initials is no match.
	 *
	 * @param mixed      $ref    { initials | email | login } or a bare initials string.
	 * @param array|null $roster Tests pass [ [id, initials], … ]; null reads ZDZ_Party.
	 */
	public static function pack_party( $ref, ?array $roster = null ): int {
		if ( is_string( $ref ) ) {
			$ref = [ 'initials' => $ref ];
		}
		if ( ! is_array( $ref ) ) {
			return 0;
		}
		if ( ! empty( $ref['email'] ) && function_exists( 'get_user_by' ) ) {
			$u = get_user_by( 'email', (string) $ref['email'] );
			return $u ? (int) $u->ID : 0;
		}
		if ( ! empty( $ref['login'] ) && function_exists( 'get_user_by' ) ) {
			$u = get_user_by( 'login', (string) $ref['login'] );
			return $u ? (int) $u->ID : 0;
		}
		$ini = self::code_key( $ref['initials'] ?? '' );
		if ( '' === $ini ) {
			return 0;
		}
		if ( null === $roster ) {
			$roster = ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) ? (array) ZDZ_Party::selectable_people() : [];
		}
		$hits = [];
		foreach ( $roster as $p ) {
			if ( self::code_key( $p['initials'] ?? '' ) === $ini ) {
				$hits[ (int) ( $p['id'] ?? $p['user_id'] ?? 0 ) ] = true;
			}
		}
		unset( $hits[0] );
		return 1 === count( $hits ) ? (int) array_key_first( $hits ) : 0;
	}

	/**
	 * What a compensation file would do: [ plans => [ user_id => plan fields ], skipped =>
	 * [ reason strings ], piece_rates, product_minimums, ledger_words, settings ] (null when absent).
	 */
	public static function pack_read( $file, ?array $roster = null ): array {
		$file = is_array( $file ) ? $file : [];
		$out  = [ 'plans' => [], 'skipped' => [], 'piece_rates' => null, 'product_minimums' => null, 'ledger_words' => null, 'settings' => null ];
		foreach ( (array) ( $file['plans'] ?? [] ) as $i => $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$uid = self::pack_party( $p['party'] ?? '', $roster );
			if ( $uid <= 0 ) {
				$out['skipped'][] = sprintf( 'plan %d: no one on this site matches its party, skipped', (int) $i + 1 );
				continue;
			}
			if ( isset( $out['plans'][ $uid ] ) ) {
				$out['skipped'][] = sprintf( 'plan %d: the same person has two plans, the second skipped', (int) $i + 1 );
				continue;
			}
			$plan = array_intersect_key( $p, array_flip( self::PACK_PLAN_KEYS ) );
			if ( isset( $plan['structure'] ) && ! in_array( $plan['structure'], self::STRUCTURES, true ) ) {
				$out['skipped'][] = sprintf( 'plan %d: unknown structure, skipped', (int) $i + 1 );
				continue;
			}
			if ( isset( $p['code'] ) ) {
				$plan['code'] = self::code_key( $p['code'] );
			}
			$out['plans'][ $uid ] = $plan;
		}
		if ( isset( $file['piece_rates'] ) && is_array( $file['piece_rates'] ) ) {
			$rates = [];
			foreach ( $file['piece_rates'] as $r ) {
				if ( is_array( $r ) && '' !== sanitize_key( (string) ( $r['item'] ?? '' ) ) ) {
					$rates[ sanitize_key( (string) $r['item'] ) ] = [ 'rate' => $r['rate'] ?? 0, 'unit' => $r['unit'] ?? 'per_item' ];
				}
			}
			$out['piece_rates'] = $rates;
		}
		if ( isset( $file['product_minimums'] ) && is_array( $file['product_minimums'] ) ) {
			$rules = [];
			foreach ( $file['product_minimums'] as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$ids = [];
				foreach ( (array) ( $r['applies_to_parties'] ?? [] ) as $ref ) {
					$id = self::pack_party( $ref, $roster );
					if ( $id > 0 ) {
						$ids[] = $id;
					} else {
						$out['skipped'][] = 'a product minimum names someone this site does not have; that person is left out of it';
					}
				}
				if ( ! $ids && ! empty( $r['applies_to_parties'] ) ) {
					$out['skipped'][] = 'a product minimum is for people this site does not have, skipped';   // without a name it would count for everybody
					continue;
				}
				$r['applies_to_parties'] = $ids;
				$rules[] = $r;
			}
			$out['product_minimums'] = $rules;
		}
		if ( isset( $file['ledger_words'] ) && is_array( $file['ledger_words'] ) ) {
			$out['ledger_words'] = [];
			$kinds               = self::ledger_kinds();
			foreach ( $file['ledger_words'] as $kind => $words ) {
				$words = array_values( array_unique( array_filter( array_map( static function ( $w ) {
					return is_scalar( $w ) ? trim( (string) $w ) : '';
				}, is_array( $words ) ? $words : [ $words ] ), static function ( $w ) {
					return strlen( $w ) >= 3 && strlen( $w ) <= 80;
				} ) ) );
				if ( ! isset( $kinds[ $kind ] ) || ! $words ) {
					$out['skipped'][] = sprintf( 'ledger_words.%s: one of %s, with a list of words, skipped', sanitize_key( (string) $kind ), implode( ', ', array_keys( $kinds ) ) );
					continue;
				}
				$out['ledger_words'][ $kind ] = array_slice( $words, 0, 100 );
			}
		}
		if ( isset( $file['settings'] ) && is_array( $file['settings'] ) ) {
			$allowed = array_flip( [ 'payability', 'splits', 'attribution', 'piece_rate_eligibility', 'statement' ] );
			$out['settings'] = array_filter( array_intersect_key( $file['settings'], $allowed ), 'is_array' );
			foreach ( [ 'source' => self::SALE_SOURCES, 'codes' => self::CODE_KINDS ] as $k => $known ) {
				if ( isset( $out['settings']['attribution'][ $k ] ) && ! in_array( $out['settings']['attribution'][ $k ], $known, true ) ) {
					unset( $out['settings']['attribution'][ $k ] );
					$out['skipped'][] = sprintf( 'settings.attribution.%s: one of %s, skipped', $k, implode( ', ', $known ) );
				}
			}
		}
		return $out;
	}

	public static function pack_preview( array $files ) {
		$r    = self::pack_read( $files['compensation'] ?? null );
		$rows = [];
		$new  = 0;
		foreach ( array_keys( $r['plans'] ) as $uid ) {
			if ( '' === (string) get_user_meta( $uid, self::META_STRUCTURE, true ) ) {
				$new++;
			}
		}
		$rows[] = [ 'file' => 'compensation', 'path' => 'plans', 'from' => (string) count( self::all_plans() ), 'to' => sprintf( '%s: %d new, %d changed (amounts on each person\'s profile)', sprintf( _n( '%d plan', '%d plans', count( $r['plans'] ), 'zorderz' ), count( $r['plans'] ) ), $new, count( $r['plans'] ) - $new ) ];
		if ( null !== $r['piece_rates'] ) {
			$rows[] = [ 'file' => 'compensation', 'path' => 'piece_rates', 'from' => (string) count( self::piece_rates() ), 'to' => sprintf( _n( '%d item', '%d items', count( $r['piece_rates'] ), 'zorderz' ), count( $r['piece_rates'] ) ) ];
		}
		if ( null !== $r['product_minimums'] ) {
			$rows[] = [ 'file' => 'compensation', 'path' => 'product_minimums', 'from' => (string) count( self::product_minimums() ), 'to' => sprintf( _n( '%d rule', '%d rules', count( $r['product_minimums'] ), 'zorderz' ), count( $r['product_minimums'] ) ) ];
		}
		if ( $r['ledger_words'] ) {
			$rows[] = [ 'file' => 'compensation', 'path' => 'ledger_words', 'from' => '', 'to' => implode( '; ', array_map( static function ( $k, $w ) { return $k . ': ' . implode( ', ', $w ); }, array_keys( $r['ledger_words'] ), $r['ledger_words'] ) ) ];
		}
		if ( null !== $r['settings'] ) {
			$rows[] = [ 'file' => 'compensation', 'path' => 'settings', 'from' => '', 'to' => implode( ', ', array_keys( $r['settings'] ) ) ];
		}
		foreach ( array_slice( $r['skipped'], 0, 10 ) as $why ) {
			$rows[] = [ 'file' => 'compensation', 'path' => 'plans.skipped', 'from' => '', 'to' => $why ];
		}
		return $rows;
	}

	public static function pack_apply( array $files, $slug = '' ) {
		$r   = self::pack_read( $files['compensation'] ?? null );
		$msg = [];
		foreach ( $r['plans'] as $uid => $plan ) {
			$code = $plan['code'] ?? null;
			unset( $plan['code'] );
			self::save_plan( (int) $uid, $plan );
			if ( null !== $code && preg_match( '/^[\p{L}\p{N}]{1,4}$/u', $code ) ) {
				update_user_meta( (int) $uid, 'zdz_party_code', $code );
			}
		}
		$msg[] = 'compensation: ' . sprintf( _n( '%d plan', '%d plans', count( $r['plans'] ), 'zorderz' ), count( $r['plans'] ) ) . ' set';
		if ( null !== $r['piece_rates'] ) {
			self::save_piece_rates( $r['piece_rates'] );
			$msg[] = 'compensation: ' . sprintf( _n( '%d piece rate', '%d piece rates', count( $r['piece_rates'] ), 'zorderz' ), count( $r['piece_rates'] ) );
		}
		if ( null !== $r['product_minimums'] ) {
			self::save_product_minimums( $r['product_minimums'] );
			$msg[] = 'compensation: ' . sprintf( _n( '%d product minimum', '%d product minimums', count( $r['product_minimums'] ), 'zorderz' ), count( $r['product_minimums'] ) );
		}
		if ( $r['ledger_words'] ) {
			$own = get_option( self::OPT_LEDGER_KINDS, [] );
			$own = is_array( $own ) ? $own : [];
			foreach ( $r['ledger_words'] as $kind => $words ) {
				$own[ $kind ] = [ 'words' => $words ] + (array) ( $own[ $kind ] ?? [] );
			}
			update_option( self::OPT_LEDGER_KINDS, $own, false );
			$msg[] = sprintf( 'compensation: words for %s', implode( ', ', array_keys( $r['ledger_words'] ) ) );
		}
		if ( null !== $r['settings'] ) {
			self::save_settings( $r['settings'] );
			$msg[] = 'compensation: settings merged';
		}
		foreach ( $r['skipped'] as $why ) {
			$msg[] = 'compensation: ' . $why;
		}
		self::flush_code_cache();
		return $msg;
	}

	/** Everything a compensation apply may change, kept in its own option (it can be large). */
	public static function pack_snapshot() {
		$people = [];
		foreach ( (array) get_users( [ 'fields' => [ 'ID' ], 'number' => -1 ] ) as $u ) {
			$row = [];
			foreach ( self::PACK_META as $k ) {
				$v = get_user_meta( (int) $u->ID, $k, true );
				if ( '' !== $v && null !== $v && false !== $v ) {
					$row[ $k ] = $v;
				}
			}
			$people[ (int) $u->ID ] = $row;
		}
		update_option( self::PACK_SNAPSHOT, [
			'people'   => $people,
			'rates'    => get_option( self::OPT_PIECE_RATES, null ),
			'minimums' => get_option( self::OPT_MINIMUMS, null ),
			'settings' => get_option( self::OPT_SETTINGS, null ),
			'ledger'   => get_option( self::OPT_LEDGER_KINDS, null ),
		], false );
		return [ 'kept' => self::PACK_SNAPSHOT, 'people' => count( $people ) ];
	}

	public static function pack_restore( $kept ) {
		$snap = get_option( self::PACK_SNAPSHOT, null );
		if ( ! is_array( $snap ) ) {
			return;
		}
		foreach ( (array) ( $snap['people'] ?? [] ) as $uid => $row ) {
			foreach ( self::PACK_META as $k ) {
				if ( array_key_exists( $k, (array) $row ) ) {
					update_user_meta( (int) $uid, $k, $row[ $k ] );
				} else {
					delete_user_meta( (int) $uid, $k );
				}
			}
		}
		foreach ( [ 'rates' => self::OPT_PIECE_RATES, 'minimums' => self::OPT_MINIMUMS, 'settings' => self::OPT_SETTINGS, 'ledger' => self::OPT_LEDGER_KINDS ] as $k => $opt ) {
			if ( ! array_key_exists( $k, $snap ) ) {
				continue; // a snapshot that says nothing of it
			}
			if ( null === ( $snap[ $k ] ?? null ) ) {
				delete_option( $opt );
			} else {
				update_option( $opt, $snap[ $k ], false );
			}
		}
		self::flush_code_cache();
	}

	/* ==================================================================
	 * SETTINGS  — how the working-out behaves. No rate and no amount here.
	 *
	 * A business narrows or extends the defaults with the settings option or the
	 * filters; nobody may weaken the safety floor.
	 * ================================================================== */

	private static function settings(): array {
		$stored = get_option( self::OPT_SETTINGS, [] );
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}
		return $stored;
	}

	/**
	 * Keep settings an administrator chose on a screen: { section => { key => value } }. A section keeps the keys that are
	 * not named here; a null takes a key out, so its default holds again.
	 */
	public static function save_settings( array $changes ): void {
		$all = self::settings();
		foreach ( $changes as $section => $keys ) {
			$now = is_array( $all[ $section ] ?? null ) ? $all[ $section ] : [];
			foreach ( (array) $keys as $k => $v ) {
				if ( null === $v ) {
					unset( $now[ $k ] );
				} else {
					$now[ $k ] = $v;
				}
			}
			$all[ $section ] = $now;
		}
		update_option( self::OPT_SETTINGS, $all, false );
	}

	/**
	 * Payability gate. SAFETY FLOOR: commission is earned only on money that
	 * actually changed hands, and the provider's own status filter is never
	 * trusted (it can let a draft through). Tolerance 0.005 and the status set
	 * [paid, partial] are declared ONCE here, so every consumer agrees on what
	 * "paid" means.
	 */
	public static function payability(): array {
		$s = self::settings()['payability'] ?? [];
		$out = [
			'statuses'              => is_array( $s['statuses'] ?? null ) && $s['statuses'] ? array_map( 'strval', $s['statuses'] ) : [ 'paid', 'partial' ],
			'money_tolerance'       => isset( $s['money_tolerance'] ) ? (float) $s['money_tolerance'] : 0.005,
			'part_paid'             => in_array( $s['part_paid'] ?? '', self::PART_PAID, true ) ? $s['part_paid'] : 'all',
			'in_question'           => in_array( $s['in_question'] ?? '', self::IN_QUESTION, true ) ? $s['in_question'] : 'wait',
			// The floor: NEVER trust the provider's filter, regardless of config.
			'trust_provider_filter' => false,
			'status_source'         => [ 'v3_status', 'status' ], // string status is authoritative; never hand-map an integer code
		];
		return (array) apply_filters( 'zdz_compensation_payability', $out );
	}

	/** The words a billing system may use for an invoice it collected by itself, from a saved card. Such an invoice is paid. */
	const AUTOPAID_WORDS = [ 'autopaid', 'auto-paid' ];

	/** The billing system's own numbers for a paid invoice: 4 paid, 5 collected by itself from a saved card. */
	const PAID_STATUS_CODES = [ 4, 5 ];

	/** An invoice's text status as the payability gate reads it: lower case, and "paid" for one collected automatically. */
	public static function pay_word( string $status ): string {
		$w = strtolower( trim( $status ) );
		return in_array( $w, self::AUTOPAID_WORDS, true ) ? 'paid' : $w;
	}

	/**
	 * Does this status word say the invoice is paid in full? The one answer for the whole site: Commission, Charts, Prep,
	 * Receipts and Leads all ask here, so an invoice collected from a saved card is paid on every screen.
	 *
	 * @param mixed $status A text status ("paid", "autopaid", "auto-paid", "sent" …).
	 */
	public static function is_paid_word( $status ): bool {
		return is_scalar( $status ) && 'paid' === self::pay_word( (string) $status );
	}

	/** Every word that says paid, for a list a filter may extend or a query. */
	public static function paid_words(): array {
		return array_merge( [ 'paid' ], self::AUTOPAID_WORDS );
	}

	/** Shared-job split mechanics. */
	public static function split_settings(): array {
		$s   = self::settings()['splits'] ?? [];
		$out = [
			'pool_rate_policy'       => in_array( $s['pool_rate_policy'] ?? '', self::POOL_RATE_POLICIES, true ) ? $s['pool_rate_policy'] : 'max',
			'on_full_policy_conflict'=> 'degrade_to_equal',
			'on_over_allocation'     => 'scale_down_with_warning',
			'on_under_allocation'    => 'leave_unallocated_to_house',
			'cent_allocation'        => 'largest_remainder',
		];
		return (array) apply_filters( 'zdz_compensation_split_settings', $out );
	}

	/**
	 * Whom a commission statement shows the costs and what is left after them: 'administrators' (every site starts so), or
	 * 'everyone' who may see that figure, so a salesperson reads the costs behind their own. The shared device and an account
	 * in Privacy View never do (ZCC_Visibility).
	 */
	public static function statement_costs(): string {
		$v = (string) ( self::settings()['statement']['costs'] ?? '' );
		$v = (string) apply_filters( 'zdz_compensation_statement_costs', in_array( $v, self::STATEMENT_COSTS, true ) ? $v : 'administrators' );
		return 'everyone' === $v ? $v : 'administrators';
	}

	/**
	 * Whose sale an invoice is when it carries no code: `code`, which every site starts with: nobody's, until a person gives
	 * it to somebody; `code_or_estimate`: the salesperson's of the estimate it was made from.
	 */
	const SALE_SOURCES = [ 'code', 'code_or_estimate' ];

	/**
	 * What counts as a code in brackets on an invoice: `letters`, which every site starts with: two to four letters from A to
	 * Z; `any`: besides those, one to four letters of any alphabet or digits, where somebody here has exactly that code.
	 */
	const CODE_KINDS = [ 'letters', 'any' ];

	/**
	 * Attribution-precedence contract. SAFETY FLOOR: an inferred rep is NEVER
	 * payable (only a real document code, an explicit override row, or a person
	 * another part of the platform has on record pays), and an unresolvable share
	 * on a shared job pays zero-and-flags, never full rate.
	 */
	public static function attribution(): array {
		$s     = self::settings()['attribution'] ?? [];
		$codes = in_array( $s['codes'] ?? '', self::CODE_KINDS, true ) ? $s['codes'] : 'letters';
		$out   = [
			'precedence'                  => [ 'document_code', 'override_row', 'inference' ],
			'inferred_is_payable'         => false,
			'source'                      => in_array( $s['source'] ?? '', self::SALE_SOURCES, true ) ? $s['source'] : 'code',
			'codes'                       => $codes,
			'code_format'                 => 'any' === $codes ? '/^[\p{L}\p{N}]{1,4}$/u' : '/^[A-Z]{2,4}$/',
			'override_requires_plan'      => true,
			'unresolvable_share_on_shared'=> 'pay_zero_and_flag',
			// Tokens that look like codes but are places or sources, never people: the
			// business's own. With none, every token is held against the plans.
			'reserved_tokens'             => is_array( $s['reserved_tokens'] ?? null ) ? array_values( array_filter( array_map( [ __CLASS__, 'code_key' ], $s['reserved_tokens'] ), 'strlen' ) ) : [],
		];
		return (array) apply_filters( 'zdz_compensation_attribution', $out );
	}

	/** A code as codes are compared: no spaces around it, in the capitals of its own alphabet. */
	public static function code_key( $code ): string {
		$c = is_scalar( $code ) ? trim( (string) $code ) : '';
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $c, 'UTF-8' ) : strtoupper( $c );
	}

	/**
	 * Is a word in brackets on an invoice a salesperson's code? Two to four letters from A to Z are one, whoever has it. With
	 * the setting `any`, one to four letters of any alphabet or digits are one too where somebody here has exactly that code. A
	 * single letter from A to Z has to be typed on somebody's profile for that: "(A)" stands on many an invoice, and it is all
	 * the initials of somebody with one name are.
	 */
	public static function is_code( string $word ): bool {
		$c = self::code_key( $word );
		if ( 1 === preg_match( '/^[A-Z]{2,4}$/', $c ) ) {
			return true;
		}
		if ( 'any' !== self::attribution()['codes'] || 1 !== preg_match( '/^[\p{L}\p{N}]{1,4}$/u', $c ) ) {
			return false;
		}
		return isset( self::typed_codes()[ $c ] ) || ( null !== self::plan_by_code( $c ) && ! preg_match( '/^[A-Z]$/', $c ) );
	}

	/**
	 * The codes typed on people's profiles: code => who has it.
	 *
	 * @return array<string,int[]>
	 */
	private static function typed_codes(): array {
		if ( null === self::$typed ) {
			self::$typed = [];
			$keys        = class_exists( 'ZDZ_Salesperson_Code' ) ? [ ZDZ_Salesperson_Code::SHORT_KEY, ZDZ_Salesperson_Code::BILLING_KEY, ZDZ_Salesperson_Code::PROFILE_KEY, ZDZ_Salesperson_Code::PARTY_KEY ] : [ 'zdz_party_code' ];
			$any         = [ 'relation' => 'OR' ];
			foreach ( $keys as $k ) {
				$any[] = [ 'key' => $k, 'compare' => 'EXISTS' ];
			}
			$people = (array) get_users( [ 'fields' => 'ID', 'number' => 500, 'meta_query' => $any ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- once a request, and only with the setting `any`
			foreach ( $people as $id ) {
				$id = (int) ( is_object( $id ) ? ( $id->ID ?? 0 ) : $id );
				if ( $id <= 0 || ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $id ) ) ) {
					continue;
				}
				foreach ( $keys as $k ) {
					$c = self::code_key( get_user_meta( $id, $k, true ) );
					if ( '' !== $c && ! in_array( $id, self::$typed[ $c ] ?? [], true ) ) {
						self::$typed[ $c ][] = $id;
					}
				}
			}
		}
		return self::$typed;
	}

	/**
	 * People with a plan whose code does not count on an invoice as things are: code => their name. For the settings page,
	 * which offers the setting that makes them count.
	 */
	public static function unread_codes(): array {
		$out = [];
		foreach ( self::all_plans() as $plan ) {
			$c = self::code_key( $plan['code'] ?? '' );
			if ( '' !== $c && ! self::is_code( $c ) ) {
				$out[ $c ] = (string) ( $plan['display_name'] ?? $c );
			}
		}
		return $out;
	}

	/* ==================================================================
	 * PIECE RATES  — the business's own, keyed by ITEM ID, so a count and its
	 * rate always mean the same catalog item.
	 * ================================================================== */

	/**
	 * The full piece-rate table: item_id => { rate:float, unit:string }. The Item
	 * Engine supplies the item ids.
	 *
	 * @return array<string,array{rate:float,unit:string}>
	 */
	public static function piece_rates(): array {
		$raw = get_option( self::OPT_PIECE_RATES, [] );
		if ( ! is_array( $raw ) ) {
			$raw = [];
		}
		$out = [];
		foreach ( $raw as $item_id => $row ) {
			$item_id = sanitize_key( (string) $item_id );
			if ( $item_id === '' || ! is_array( $row ) ) {
				continue;
			}
			$out[ $item_id ] = [
				'rate' => max( 0.0, round( (float) ( $row['rate'] ?? 0 ), 2 ) ),
				'unit' => (string) ( $row['unit'] ?? 'per_item' ),
			];
		}
		return (array) apply_filters( 'zdz_compensation_piece_rates', $out );
	}

	/** The piece-rate modes. `per_job` (Core default): a job pays only the person recorded on it. */
	const PIECE_RATE_MODES = [ 'per_job', 'company_wide' ];

	/**
	 * Who a job's piece-rate pay goes to.
	 *
	 * `mode`: `per_job` pays a person only for jobs recorded for them (a job with nobody recorded
	 * is a review item). `company_wide`, a setting a business chooses, pays a job with nobody
	 * recorded as well, as long as it can only be one person's. An unknown value reads as
	 * `per_job`.
	 */
	public static function piece_rate_eligibility(): array {
		$s    = self::settings()['piece_rate_eligibility'] ?? [];
		$mode = (string) ( $s['mode'] ?? 'per_job' );
		$out  = [
			'mode'     => in_array( $mode, self::PIECE_RATE_MODES, true ) ? $mode : 'per_job',
			'estimate' => ! empty( $s['estimate'] ),
		];
		return (array) apply_filters( 'zdz_compensation_piece_rate_eligibility', $out );
	}

	/**
	 * Is nobody paid by the piece here? A business can work out what the work would come to, to learn from, and pay people
	 * another way. Every page that shows such a sum then calls it an estimate, never somebody's pay. The sums are the same.
	 */
	public static function piece_is_estimate(): bool {
		return ! empty( self::piece_rate_eligibility()['estimate'] );
	}

	/**
	 * Save the piece-rate table. Only accepts item ids the Item Engine knows (or
	 * any id when the engine is absent/empty). Writes only what an admin submits.
	 */
	public static function save_piece_rates( array $rows ): bool {
		$clean = [];
		foreach ( $rows as $item_id => $row ) {
			$item_id = sanitize_key( (string) $item_id );
			if ( $item_id === '' ) {
				continue;
			}
			$rate = isset( $row['rate'] ) && is_numeric( $row['rate'] ) ? max( 0.0, round( (float) $row['rate'], 2 ) ) : 0.0;
			$unit = sanitize_key( (string) ( $row['unit'] ?? 'per_item' ) ) ?: 'per_item';
			$clean[ $item_id ] = [ 'rate' => $rate, 'unit' => $unit ];
		}
		return update_option( self::OPT_PIECE_RATES, $clean, false );
	}

	/* ==================================================================
	 * MINIMUM COMMISSION BY KIND OF PRODUCT  — the business's own rules.
	 *
	 * A rule belongs to one product SUBTYPE: a job of that kind that comes to
	 * `min_job_gross` or more pays at least `min_commission`. It applies only to
	 * the people and structures the rule names.
	 * ================================================================== */

	/**
	 * @return array<int,array{id:string,item_subtype:string,min_job_gross:float,
	 *   min_commission:float,applies_to_structures:string[],applies_to_parties:int[]}>
	 */
	public static function product_minimums(): array {
		$raw = get_option( self::OPT_MINIMUMS, [] );
		if ( ! is_array( $raw ) ) {
			$raw = [];
		}
		$out = [];
		foreach ( $raw as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['item_subtype'] ) ) {
				continue;
			}
			$out[] = [
				'id'                    => sanitize_key( (string) ( $rule['id'] ?? $rule['item_subtype'] ) ),
				'item_subtype'          => sanitize_key( (string) $rule['item_subtype'] ),
				'min_job_gross'         => max( 0.0, (float) ( $rule['min_job_gross'] ?? 0 ) ),
				'min_commission'        => max( 0.0, (float) ( $rule['min_commission'] ?? 0 ) ),
				'applies_to_structures' => is_array( $rule['applies_to_structures'] ?? null ) ? array_values( array_map( 'strval', $rule['applies_to_structures'] ) ) : [ 'flat_rate', 'tiered' ],
				'applies_to_parties'    => is_array( $rule['applies_to_parties'] ?? null ) ? array_values( array_map( 'intval', $rule['applies_to_parties'] ) ) : [],
			];
		}
		return (array) apply_filters( 'zdz_compensation_product_minimums', $out );
	}

	public static function save_product_minimums( array $rules ): bool {
		$clean = [];
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['item_subtype'] ) ) {
				continue;
			}
			$clean[] = [
				'id'                    => sanitize_key( (string) ( $rule['id'] ?? $rule['item_subtype'] ) ),
				'item_subtype'          => sanitize_key( (string) $rule['item_subtype'] ),
				'min_job_gross'         => max( 0.0, (float) ( $rule['min_job_gross'] ?? 0 ) ),
				'min_commission'        => max( 0.0, (float) ( $rule['min_commission'] ?? 0 ) ),
				'applies_to_structures' => array_values( array_map( 'strval', (array) ( $rule['applies_to_structures'] ?? [ 'flat_rate', 'tiered' ] ) ) ),
				'applies_to_parties'    => array_values( array_map( 'intval', (array) ( $rule['applies_to_parties'] ?? [] ) ) ),
			];
		}
		return update_option( self::OPT_MINIMUMS, $clean, false );
	}

	/* ==================================================================
	 * LEDGER KINDS  — money rows that are not things you sell.
	 *
	 * The kind SET and its flags are a Core safety mechanism (a refund or a
	 * processing fee must never earn commission). A business adds its own words
	 * and kinds with the option or the filter.
	 *
	 * How a kind is recognised (classify_ledger_kind()):
	 *   aliases          words found anywhere in the line, always as whole words: "tip" is not in "multiple".
	 *   name_aliases     words with an everyday second meaning (the tip of a pole). They count when the line is named
	 *                    so, when it starts so and then says who or how much, or beside one of the `beside` words.
	 *   beside           beginnings of words: "install" stands for installed, installer, installation.
	 *   only_below_zero  the kind is a deduction: a line that adds money is never one ("noise reduction", 900.00).
	 *   return_aliases   aliases that can also mean that a piece came back (ZCC_Classifier::invoice_units()).
	 * ================================================================== */

	public static function ledger_kinds(): array {
		$core = [
			'discount' => [
				'label'                    => __( 'Discount / credit', 'zorderz' ),
				'sign'                     => 'negative',
				'only_below_zero'          => true,
				'counts_toward_revenue'    => true,
				'counts_toward_commission' => true,   // a discount reduces the commissionable base
				'counts_toward_units'      => false,
				'aliases'                  => [ 'discount', 'credit', 'price adjustment', 'reduction', 'coupon' ],
				'return_aliases'           => [ 'credit' ],
			],
			'card_fee' => [
				'label'                    => __( 'Card processing fee', 'zorderz' ),
				'sign'                     => 'positive',
				'counts_toward_revenue'    => false,
				'counts_toward_commission' => false,  // SAFETY: a collected fee is not a sale
				'counts_toward_units'      => false,
				'aliases'                  => [ 'credit card', 'cc fee', 'card processing', 'processing fee', 'convenience fee' ],
			],
			'refund' => [
				'label'                    => __( 'Refund / overpayment', 'zorderz' ),
				'sign'                     => 'negative',
				'counts_toward_revenue'    => false,
				'counts_toward_commission' => false,  // SAFETY: money returned is never commissionable
				'counts_toward_units'      => false,
				'aliases'                  => [ 'refund', 'overpayment', 'over payment', 'reimbursement' ],
				'return_aliases'           => [ 'refund' ],
			],
			'gratuity' => [
				'label'                    => __( 'Gratuity / tip', 'zorderz' ),
				'sign'                     => 'positive',
				'counts_toward_revenue'    => false,
				'counts_toward_commission' => false,
				'counts_toward_units'      => false,
				'aliases'                  => [ 'gratuity', 'gratuities' ],
				'name_aliases'             => [ 'tip', 'tips' ],
				'beside'                   => [ 'install', 'thank', 'crew', 'driver' ],
			],
			'pass_through' => [
				'label'                    => __( 'Pass-through / non-sale payment', 'zorderz' ),
				'sign'                     => 'positive',
				'counts_toward_revenue'    => false,
				'counts_toward_commission' => false,
				'counts_toward_units'      => false,
				'aliases'                  => [ 'reimbursable' ],
			],
		];

		$own = get_option( self::OPT_LEDGER_KINDS, [] );
		if ( is_array( $own ) ) {
			foreach ( $own as $key => $def ) {
				$key = sanitize_key( (string) $key );
				if ( $key !== '' && is_array( $def ) ) {
					$core[ $key ] = array_merge( $core[ $key ] ?? [], $def );
					if ( ! empty( $def['words'] ) && is_array( $def['words'] ) ) { // the business's words, beside those there are
						$core[ $key ]['aliases'] = array_merge( (array) ( $core[ $key ]['aliases'] ?? [] ), array_values( $def['words'] ) );
					}
				}
			}
		}
		return (array) apply_filters( 'zdz_compensation_ledger_kinds', $core );
	}

	/**
	 * Classify a line as a ledger kind, or null when it is ordinary product/service revenue. Longest-alias-wins, so
	 * "credit card processing" beats a bare "credit". Reads the words alone.
	 *
	 * @param string     $description The line's words: its name, then its text.
	 * @param float|null $amount      What the line bills; null when it is not known (then `only_below_zero` is not asked).
	 * @param string     $name        The line's name alone ("Tip"), when it is known.
	 * @return array|null { kind:string, def:array, alias:string } or null
	 */
	public static function classify_ledger_kind( string $description, ?float $amount = null, string $name = '' ): ?array {
		$text = trim( $description );
		if ( $text === '' ) {
			return null;
		}
		$best     = null;
		$best_len = 0;
		foreach ( self::ledger_kinds() as $kind => $def ) {
			if ( null !== $amount && $amount > -0.005 && ! empty( $def['only_below_zero'] ) ) {
				continue;
			}
			$found = [];
			foreach ( (array) ( $def['aliases'] ?? [] ) as $alias ) {
				if ( self::says( $text, (string) $alias ) ) {
					$found[] = trim( (string) $alias );
				}
			}
			foreach ( (array) ( $def['name_aliases'] ?? [] ) as $alias ) {
				if ( self::is_named( $text, $name, (string) $alias, (array) ( $def['beside'] ?? [] ) ) ) {
					$found[] = trim( (string) $alias );
				}
			}
			foreach ( $found as $alias ) {
				if ( strlen( $alias ) > $best_len ) {
					$best     = [ 'kind' => $kind, 'def' => $def, 'alias' => strtolower( $alias ) ];
					$best_len = strlen( $alias );
				}
			}
		}
		return $best;
	}

	/**
	 * Does the text say this word or phrase, as whole words? "Discounts" and "discounted" say "discount"; a longer word it
	 * only stands inside never does. A word of a script written without spaces is looked for as it stands.
	 */
	private static function says( string $text, string $alias ): bool {
		$alias = trim( $alias );
		if ( '' === $alias ) {
			return false;
		}
		if ( 1 === preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $alias ) ) {
			return false !== strpos( $text, $alias );
		}
		return 1 === preg_match( '/(?<![\p{L}\p{N}])' . self::phrase_re( $alias ) . '(?:s|es|ed)?(?![\p{L}\p{N}])/iu', self::readable( $text ) );
	}

	/** A `name_aliases` word: the line's whole name, its first word before "for Alex" or an amount, or beside a `beside` word. */
	private static function is_named( string $text, string $name, string $alias, array $beside ): bool {
		$alias = trim( $alias );
		if ( '' === $alias ) {
			return false;
		}
		$re   = self::phrase_re( $alias );
		$text = self::readable( $text );
		if ( 1 === preg_match( '/^\s*' . $re . '\s*[:.]?\s*$/iu', self::readable( '' !== trim( $name ) ? $name : $text ) ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^\s*' . $re . '(?:\s*[:;,.!(]|\s+\p{Pd}\s|\s+(?:for|to|from)\b|\s*\p{Sc}?\s*\d+(?:[.,]\d+)?\s*%)/iu', $text ) ) {
			return true;
		}
		$near = implode( '|', array_filter( array_map( static function ( $w ) {
			return preg_quote( trim( (string) $w ), '/' );
		}, $beside ), 'strlen' ) );
		return '' !== $near && 1 === preg_match( '/(?<![\p{L}\p{N}])' . $re . '(?![\p{L}\p{N}])/iu', $text )
			&& 1 === preg_match( '/(?<![\p{L}\p{N}])(?:' . $near . ')/iu', $text );
	}

	/** The pattern of a phrase: its words with any spaces or hyphens between them. */
	private static function phrase_re( string $phrase ): string {
		return implode( '[\s\-]+', array_map( static function ( $w ) {
			return preg_quote( $w, '/' );
		}, (array) preg_split( '/[\s\-]+/', trim( $phrase ), -1, PREG_SPLIT_NO_EMPTY ) ) );
	}

	/** Text a pattern can read: bytes that are no UTF-8 would make every match fail, and a fee would pass for a sale. */
	private static function readable( string $s ): string {
		return 1 === preg_match( '//u', $s ) ? $s : (string) preg_replace( '/[\x80-\xFF]/', ' ', $s );
	}

	/* ==================================================================
	 * PER-PARTY PLANS
	 *
	 * Reads a party's plan from user meta. A party nobody set a plan for returns
	 * `configured => false` and no rate: the caller flags it and pays nothing.
	 * ================================================================== */

	/**
	 * @param int $party_id A ZDZ_Party / WP user id.
	 * @return array The plan. `configured` is false until an admin sets one.
	 */
	public static function get_plan( int $party_id ): array {
		$structure = (string) get_user_meta( $party_id, self::META_STRUCTURE, true );
		$configured = ( $structure !== '' );

		$rate_raw = get_user_meta( $party_id, self::META_RATE, true );
		$tiers_raw = get_user_meta( $party_id, self::META_TIERS, true );

		$split_policy = get_user_meta( $party_id, self::META_SPLIT_POL, true );
		if ( ! in_array( $split_policy, self::SPLIT_POLICIES, true ) ) {
			$split_policy = 'full';
		}
		$split_wt_raw  = get_user_meta( $party_id, self::META_SPLIT_WT, true );
		$split_own_raw = get_user_meta( $party_id, self::META_SPLIT_OWN, true );

		return [
			'party_id'          => $party_id,
			'display_name'      => self::party_display_name( $party_id ),
			'configured'        => $configured,
			// no default rate or structure
			'structure'         => $configured ? $structure : '',
			'rate_percent'      => ( $rate_raw === '' || $rate_raw === false ) ? null : (float) $rate_raw,
			'base_pay'          => (float) ( get_user_meta( $party_id, self::META_BASE_PAY, true ) ?: 0 ),
			'bonus_per_job'     => (float) ( get_user_meta( $party_id, self::META_BONUS, true ) ?: 0 ),
			'tiers'             => is_array( $tiers_raw ) ? $tiers_raw : [],
			'pay_period'        => (string) ( get_user_meta( $party_id, self::META_PAY_PERIOD, true ) ?: '' ),
			// after costs, until somebody says otherwise
			'base'              => 'billed' === get_user_meta( $party_id, self::META_BASE, true ) ? 'billed' : 'net',
			'code'              => self::party_code( $party_id ),
			'split_policy'      => $split_policy,
			'split_weight'      => ( $split_wt_raw === '' || $split_wt_raw === false ) ? 1.0 : max( 0.0, (float) $split_wt_raw ),
			'split_own_share'   => ( $split_own_raw === '' || $split_own_raw === false ) ? 0.0 : max( 0.0, min( 100.0, (float) $split_own_raw ) ),
			'minimum_party'     => get_user_meta( $party_id, self::META_MIN_PARTY, true ) === '1',
			'is_piece_worker'   => get_user_meta( $party_id, self::META_IS_PIECE, true ) === '1',
		];
	}

	/**
	 * What keeps a plan from paying anything: no plan, or one without the figure it pays by. '' when nothing is missing
	 * (a salary, and pay per piece, earn no commission on purpose).
	 */
	public static function plan_gap( array $plan ): string {
		$has = static function ( $v ): bool {
			return is_numeric( $v ) && (float) $v > 0;
		};
		$rates = array_column( array_filter( (array) ( $plan['tiers'] ?? [] ), 'is_array' ), 'rate' );
		if ( empty( $plan['configured'] ) ) {
			return __( 'No pay plan is set for this person, so no commission is worked out. An administrator sets one on the person\'s profile, under Compensation plan.', 'zorderz' );
		}
		switch ( (string) ( $plan['structure'] ?? '' ) ) {
			case 'flat_rate':
			case 'formula':
				return $has( $plan['rate_percent'] ?? null ) ? '' : __( 'This person\'s pay plan has no commission rate yet, so no commission is worked out. An administrator adds it on the person\'s profile, under Compensation plan.', 'zorderz' );
			case 'per_job_bonus':
				return $has( $plan['bonus_per_job'] ?? null ) ? '' : __( 'This person\'s pay plan has no bonus per job yet, so no commission is worked out. An administrator adds it on the person\'s profile, under Compensation plan.', 'zorderz' );
			case 'tiered':
				return array_filter( $rates, $has ) ? '' : __( 'This person\'s pay plan is Tiered, but it has no tiers, so no commission is worked out. An administrator types them on the person\'s profile, under Compensation plan.', 'zorderz' );
		}
		return '';
	}

	/** Save a party's plan. Admin action; validates the enums. */
	public static function save_plan( int $party_id, array $data ): bool {
		if ( $party_id <= 0 ) {
			return false;
		}
		if ( array_key_exists( 'structure', $data ) ) {
			$structure = in_array( $data['structure'], self::STRUCTURES, true ) ? $data['structure'] : '';
			update_user_meta( $party_id, self::META_STRUCTURE, $structure );
		}
		if ( array_key_exists( 'rate_percent', $data ) ) {
			$r = $data['rate_percent'];
			update_user_meta( $party_id, self::META_RATE, ( $r === '' || $r === null ) ? '' : max( 0.0, min( 100.0, (float) $r ) ) );
		}
		if ( array_key_exists( 'base_pay', $data ) ) {
			update_user_meta( $party_id, self::META_BASE_PAY, max( 0.0, (float) $data['base_pay'] ) );
		}
		if ( array_key_exists( 'bonus_per_job', $data ) ) {
			update_user_meta( $party_id, self::META_BONUS, max( 0.0, (float) $data['bonus_per_job'] ) );
		}
		if ( array_key_exists( 'pay_period', $data ) ) {
			$pp = in_array( $data['pay_period'], self::PAY_PERIODS, true ) ? $data['pay_period'] : '';
			update_user_meta( $party_id, self::META_PAY_PERIOD, $pp );
		}
		if ( array_key_exists( 'base', $data ) ) {
			update_user_meta( $party_id, self::META_BASE, in_array( $data['base'], self::BASES, true ) ? $data['base'] : 'net' );
		}
		if ( array_key_exists( 'split_policy', $data ) ) {
			$sp = in_array( $data['split_policy'], self::SPLIT_POLICIES, true ) ? $data['split_policy'] : 'full';
			update_user_meta( $party_id, self::META_SPLIT_POL, $sp );
		}
		if ( array_key_exists( 'split_weight', $data ) ) {
			update_user_meta( $party_id, self::META_SPLIT_WT, max( 0.0, (float) $data['split_weight'] ) );
		}
		if ( array_key_exists( 'split_own_share', $data ) ) {
			update_user_meta( $party_id, self::META_SPLIT_OWN, max( 0.0, min( 100.0, (float) $data['split_own_share'] ) ) );
		}
		if ( array_key_exists( 'tiers', $data ) && is_array( $data['tiers'] ) ) {
			update_user_meta( $party_id, self::META_TIERS, self::clean_tiers( $data['tiers'] ) );
		}
		if ( array_key_exists( 'minimum_party', $data ) ) {
			update_user_meta( $party_id, self::META_MIN_PARTY, ! empty( $data['minimum_party'] ) ? '1' : '0' );
		}
		if ( array_key_exists( 'is_piece_worker', $data ) ) {
			update_user_meta( $party_id, self::META_IS_PIECE, ! empty( $data['is_piece_worker'] ) ? '1' : '0' );
		}
		self::$code_map = null;
		return true;
	}

	/**
	 * Tiers as they are kept: { ceiling: float|null, rate: 0 to 100 }, the lowest ceiling first and the one without a ceiling
	 * last, because the working-out walks them in that order. A row that says nothing is left out; of two rows with one
	 * ceiling the later stands.
	 *
	 * @param array $rows { ceiling, rate } each; an empty ceiling is "everything above".
	 */
	public static function clean_tiers( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$ceiling = is_array( $row ) && is_numeric( $row['ceiling'] ?? null ) ? round( (float) $row['ceiling'], 2 ) : null;
			$rate    = is_array( $row ) && is_numeric( $row['rate'] ?? null ) ? max( 0.0, min( 100.0, (float) $row['rate'] ) ) : null;
			if ( ( null === $ceiling && null === $rate ) || ( null !== $ceiling && $ceiling <= 0 ) ) {
				continue;
			}
			$out[ null === $ceiling ? 'above' : sprintf( '%015.2f', $ceiling ) ] = [ 'ceiling' => $ceiling, 'rate' => (float) $rate ];
		}
		$above = $out['above'] ?? null;
		unset( $out['above'] );
		ksort( $out, SORT_STRING );
		$out = array_slice( array_values( $out ), 0, self::MAX_TIERS - ( $above ? 1 : 0 ) );
		return $above ? array_merge( $out, [ $above ] ) : $out;
	}

	/** The rates of a plan in a few words: "10%", "Tiered: 5% / 7%", "$25.00 a job"; '' when the plan pays by neither. */
	public static function plan_rates( array $plan ): string {
		$pct = static function ( $n ): string {
			$n = rtrim( rtrim( number_format( (float) $n, 3, '.', '' ), '0' ), '.' );
			return ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? ZDZ_Business_Profile::typed_number( $n ) : $n ) . '%';
		};
		switch ( empty( $plan['configured'] ) ? '' : (string) ( $plan['structure'] ?? '' ) ) {
			case 'flat_rate':
			case 'formula':
				return $pct( $plan['rate_percent'] ?? 0 );
			case 'tiered':
				$rates = array_map( $pct, array_column( array_filter( (array) ( $plan['tiers'] ?? [] ), 'is_array' ), 'rate' ) );
				/* translators: %s: the percentages of the steps, "5% / 7%" */
				return $rates ? sprintf( __( 'Tiered: %s', 'zorderz' ), implode( ' / ', $rates ) ) : __( 'Tiered', 'zorderz' );
			case 'per_job_bonus':
				$sum = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( (float) ( $plan['bonus_per_job'] ?? 0 ), 2 ) : number_format( (float) ( $plan['bonus_per_job'] ?? 0 ), 2 );
				/* translators: %s: an amount */
				return sprintf( __( '%s a job', 'zorderz' ), $sum );
		}
		return '';
	}

	/**
	 * All configured plans (parties whose structure meta is set). Used by the
	 * split engine and the admin roster.
	 */
	public static function all_plans(): array {
		$plans = [];
		$users = get_users( [
			'meta_key'     => self::META_STRUCTURE,
			'meta_compare' => 'EXISTS',
			'fields'       => [ 'ID' ],
			'number'       => -1,
		] );
		if ( function_exists( 'cache_users' ) ) {
			cache_users( array_map( static function ( $u ) { return (int) $u->ID; }, (array) $users ) ); // one read for everyone's plan
		}
		foreach ( $users as $u ) {
			$plan = self::get_plan( (int) $u->ID );
			if ( $plan['configured'] ) {
				$plans[] = $plan;
			}
		}
		return (array) apply_filters( 'zdz_compensation_all_plans', $plans );
	}

	/**
	 * Resolve a salesperson short code to a configured plan, or null.
	 *
	 * The code comes from the party roster: ZDZ_Party publishes it under the key
	 * `initials` (NOT `code`), matched CASE-INSENSITIVELY. A
	 * request-level cache avoids re-scanning parties for every invoice.
	 */
	public static function plan_by_code( string $code ): ?array {
		$code = self::code_key( $code );
		if ( $code === '' ) {
			return null;
		}
		self::read_codes();
		return self::$code_map[ $code ] ?? null;
	}

	/**
	 * Codes two or more people with a plan answer to: code => their party ids, the one its invoices count for first.
	 * Empty when every code is one person's.
	 *
	 * @return array<string,int[]>
	 */
	public static function shared_codes(): array {
		self::read_codes();
		return self::$shared_codes;
	}

	/**
	 * Who answers to each code: code => party ids, several where it is shared. Where a code typed on a profile counts
	 * beside the initials, everybody who has typed it is among them, also when it counts for nobody because two have.
	 */
	public static function code_people(): array {
		self::read_codes();
		$out = self::$shared_codes + array_map( static function ( $plan ) { return [ (int) ( $plan['party_id'] ?? 0 ) ]; }, self::$code_map );
		if ( 'any' === self::attribution()['codes'] ) {
			$have = array_flip( array_map( 'intval', array_column( self::all_plans(), 'party_id' ) ) );
			foreach ( self::typed_codes() as $code => $ids ) {
				$ids = array_filter( array_map( 'intval', $ids ), static function ( $id ) use ( $have ) { return isset( $have[ $id ] ); } );
				if ( $ids ) {
					$out[ $code ] = array_values( array_unique( array_merge( $out[ $code ] ?? [], $ids ) ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Who answers to which code. Where two people have the same one (the same initials), whoever has a code of their own
	 * on their profile, another one, answers to that and leaves the shared one to the rest. If two are still left, such an
	 * invoice counts for the first, as it can only be read one way, and shared_codes() says so: Commission then has it wait
	 * for a person before anything is paid (ZCC_Held).
	 */
	private static function read_codes(): void {
		if ( self::$code_map !== null ) {
			return;
		}
		$by = [];
		foreach ( self::all_plans() as $plan ) {
			$code = self::code_key( $plan['code'] ?? '' );
			if ( $code !== '' ) {
				$by[ $code ][] = $plan;
			}
		}
		$moved = [];
		foreach ( $by as $code => $plans ) {
			foreach ( count( $plans ) > 1 ? $plans : [] as $i => $plan ) {
				$own = class_exists( 'ZDZ_Salesperson_Code' ) ? self::code_key( ZDZ_Salesperson_Code::get( (int) ( $plan['party_id'] ?? 0 ) ) ) : '';
				if ( $own !== '' && $own !== (string) $code && count( $by[ $code ] ) > 1 ) {
					$plan['code'] = $own;
					$moved[]      = $plan;
					unset( $by[ $code ][ $i ] );
				}
			}
		}
		foreach ( $moved as $plan ) {
			$by[ $plan['code'] ][] = $plan;
		}
		self::$code_map     = [];
		self::$shared_codes = [];
		foreach ( $by as $code => $plans ) {
			$plans                            = array_values( $plans );
			self::$code_map[ (string) $code ] = $plans[0];
			if ( count( $plans ) > 1 ) {
				self::$shared_codes[ (string) $code ] = array_map( 'intval', array_column( $plans, 'party_id' ) );
			}
		}
		if ( 'any' !== self::attribution()['codes'] ) {
			return;
		}
		// A code typed on a profile is that person's too, beside the initials of their name, where only one person has it.
		$plans = array_column( array_merge( [], ...array_values( $by ) ), null, 'party_id' );
		foreach ( self::typed_codes() as $code => $ids ) {
			if ( 1 === count( $ids ) && isset( $plans[ $ids[0] ] ) && ! isset( self::$code_map[ (string) $code ] ) ) {
				self::$code_map[ (string) $code ] = $plans[ $ids[0] ];
			}
		}
	}

	/**
	 * What to tell an administrator about codes in use twice, one sentence each; about one person's code only when
	 * $party_id is given. Names people, so only for somebody who may see the others' plans.
	 *
	 * @return string[]
	 */
	public static function shared_code_notices( int $party_id = 0 ): array {
		$out = [];
		foreach ( self::code_people() as $code => $ids ) {
			if ( count( $ids ) < 2 || ( $party_id > 0 && ! in_array( $party_id, $ids, true ) ) ) {
				continue;
			}
			$names = array_map( [ __CLASS__, 'party_display_name' ], $ids );
			$out[] = sprintf(
				/* translators: 1: a salesperson code, 2: the people who have it */
				__( 'The salesperson code %1$s is used by %2$s. An invoice that carries it waits until an administrator says whose sale it is, under Settings, Commission, Review. Settle those first; then give one of them a Salesperson Code of their own on their user profile (two to four letters), and write that code on their invoices from then on.', 'zorderz' ),
				$code,
				implode( ', ', $names )
			);
		}
		return $out;
	}

	/** Drop the request-level code→plan cache (after a save, or between tests). */
	public static function flush_code_cache(): void {
		self::$code_map     = null;
		self::$shared_codes = [];
		self::$typed        = null;
	}

	/* ==================================================================
	 * THE ROSTER  — names and codes come from ZDZ_Party.
	 * ================================================================== */

	/**
	 * A party's short code. Reads ZDZ_Party's published roster and takes the
	 * `initials` key; without an entry there, the person's own meta
	 * `zdz_party_code`.
	 */
	private static function party_code( int $party_id ): string {
		if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			foreach ( (array) ZDZ_Party::selectable_people() as $person ) {
				if ( (int) ( $person['id'] ?? $person['user_id'] ?? 0 ) === $party_id ) {
					// The roster publishes the short code under 'initials', not 'code'.
					return self::code_key( $person['initials'] ?? '' );
				}
			}
		}
		$meta = get_user_meta( $party_id, 'zdz_party_code', true );
		return self::code_key( $meta );
	}

	private static function party_display_name( int $party_id ): string {
		$u = get_userdata( $party_id );
		return $u ? $u->display_name : (string) $party_id;
	}

	/* ==================================================================
	 * LABELS
	 * ================================================================== */

	public static function structure_label( string $structure ): string {
		$labels = [
			'flat_rate'     => __( 'Flat rate', 'zorderz' ),
			'tiered'        => __( 'Tiered', 'zorderz' ),
			'per_job_bonus' => __( 'Per-job bonus', 'zorderz' ),
			'salary_only'   => __( 'Salary only', 'zorderz' ),
			'piece_rate'    => __( 'Piece rate', 'zorderz' ),
			'formula'       => __( 'Formula', 'zorderz' ),
		];
		return $labels[ $structure ] ?? ucfirst( str_replace( '_', ' ', $structure ) );
	}

	public static function split_policy_label( string $policy ): string {
		$labels = [
			'full'      => __( 'Full rate alone, an equal share of a shared sale', 'zorderz' ),
			'equal'     => __( 'Equal share (1/N)', 'zorderz' ),
			'weight'    => __( 'Weighted share', 'zorderz' ),
			'own_share' => __( 'Own fixed share %', 'zorderz' ),
		];
		return $labels[ $policy ] ?? ucfirst( str_replace( '_', ' ', $policy ) );
	}

	/** What the percentage of a plan is of, for the profile. */
	public static function base_label( string $base ): string {
		return 'billed' === $base ? __( 'What was billed', 'zorderz' ) : __( 'What is left after costs', 'zorderz' );
	}

	/* ==================================================================
	 * WP USER-PROFILE ADMIN FIELDS  (an admin may set a plan here too)
	 * ================================================================== */

	public static function render_admin_fields( $user ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$p = self::get_plan( (int) $user->ID );
		?>
		<h2><?php esc_html_e( 'Compensation plan', 'zorderz' ); ?></h2>
		<?php foreach ( self::shared_code_notices( (int) $user->ID ) as $notice ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( $notice ); ?></p></div>
		<?php endforeach; ?>
		<p class="description"><?php esc_html_e( 'Nothing here is set until you set it: a person without a plan earns nothing and is flagged for review, never paid at a default rate.', 'zorderz' ); ?></p>
		<table class="form-table">
			<tr>
				<th><label for="zdz_comp_structure"><?php esc_html_e( 'Structure', 'zorderz' ); ?></label></th>
				<td>
					<select name="zdz_comp_structure" id="zdz_comp_structure">
						<option value=""><?php esc_html_e( '(not configured)', 'zorderz' ); ?></option>
						<?php foreach ( self::STRUCTURES as $val ) : ?>
							<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $p['structure'], $val ); ?>><?php echo esc_html( self::structure_label( $val ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_comp_rate"><?php esc_html_e( 'Commission rate (%)', 'zorderz' ); ?></label></th>
				<td><input type="number" name="zdz_comp_rate" id="zdz_comp_rate" value="<?php echo esc_attr( $p['rate_percent'] === null ? '' : $p['rate_percent'] ); ?>" step="0.01" min="0" max="100" class="small-text">
				<p class="description"><?php esc_html_e( 'For a flat rate. A tiered plan goes by the table below.', 'zorderz' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Tiers', 'zorderz' ); ?></th>
				<td>
					<table class="widefat striped" style="max-width:420px">
						<thead><tr><th scope="col" style="display:table-cell;width:auto;padding:8px 10px"><?php esc_html_e( 'Up to, in one month', 'zorderz' ); ?></th><th scope="col" style="display:table-cell;width:auto;padding:8px 10px"><?php esc_html_e( 'Rate (%)', 'zorderz' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( array_pad( array_slice( array_values( $p['tiers'] ), 0, self::MAX_TIERS ), min( self::MAX_TIERS, count( $p['tiers'] ) + 3 ), [] ) as $i => $tier ) : ?>
							<tr>
								<td style="display:table-cell"><input type="number" name="zdz_comp_tiers[<?php echo (int) $i; ?>][ceiling]" value="<?php echo esc_attr( isset( $tier['ceiling'] ) ? (string) $tier['ceiling'] : '' ); ?>" step="0.01" min="0" class="regular-text" style="width:12em" aria-label="<?php esc_attr_e( 'Up to, in one month', 'zorderz' ); ?>"></td>
								<td style="display:table-cell"><input type="number" name="zdz_comp_tiers[<?php echo (int) $i; ?>][rate]" value="<?php echo esc_attr( isset( $tier['rate'] ) ? (string) $tier['rate'] : '' ); ?>" step="0.01" min="0" max="100" class="small-text" aria-label="<?php esc_attr_e( 'Rate (%)', 'zorderz' ); ?>"></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p class="description"><?php esc_html_e( 'For a tiered plan. The first rate holds up to the first amount, the next one for what is above it, and so on; it starts again every month. Leave the amount empty in the last row: that rate holds for everything above. Empty both boxes to take a row out.', 'zorderz' ); ?></p>
					<?php $last = $p['tiers'] ? end( $p['tiers'] ) : null; ?>
					<?php if ( $last && null !== ( $last['ceiling'] ?? null ) ) : ?>
						<div class="notice notice-warning inline"><p><?php
						/* translators: %s: an amount */
						echo esc_html( sprintf( __( 'The last row ends at %s, so nothing is earned on what is above it in a month. Add a row with a rate and no amount.', 'zorderz' ), class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( (float) $last['ceiling'], 2 ) : (string) $last['ceiling'] ) ); ?></p></div>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_comp_base"><?php esc_html_e( 'Earned on', 'zorderz' ); ?></label></th>
				<td>
					<select name="zdz_comp_base" id="zdz_comp_base">
						<?php foreach ( self::BASES as $val ) : ?>
							<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $p['base'], $val ); ?>><?php echo esc_html( self::base_label( $val ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'What a percentage is of: what is left of a sale after the costs in the cost book, or all that was billed, less discounts. Card fees, tips, and refunds are never part of either. A change counts for every month that is not locked yet.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_comp_base_pay"><?php esc_html_e( 'Base pay per period', 'zorderz' ); ?></label></th>
				<td><input type="number" name="zdz_comp_base_pay" id="zdz_comp_base_pay" value="<?php echo esc_attr( $p['base_pay'] ); ?>" step="1" min="0" class="small-text"></td>
			</tr>
			<tr>
				<th><label for="zdz_comp_bonus"><?php esc_html_e( 'Bonus per job', 'zorderz' ); ?></label></th>
				<td><input type="number" name="zdz_comp_bonus" id="zdz_comp_bonus" value="<?php echo esc_attr( $p['bonus_per_job'] ); ?>" step="1" min="0" class="small-text"></td>
			</tr>
			<tr>
				<th><label for="zdz_comp_split_policy"><?php esc_html_e( 'Shared-job split', 'zorderz' ); ?></label></th>
				<td>
					<select name="zdz_comp_split_policy" id="zdz_comp_split_policy" aria-describedby="zdz_comp_split_how">
						<?php foreach ( self::SPLIT_POLICIES as $val ) : ?>
							<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $p['split_policy'], $val ); ?>><?php echo esc_html( self::split_policy_label( $val ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description" id="zdz_comp_split_how"><?php esc_html_e( 'This person\'s part of a sale that names two or more salespeople. At which rate a shared sale is paid is set for everybody, under Settings, Commission, Pay rules.', 'zorderz' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_comp_split_weight"><?php esc_html_e( 'Split weight', 'zorderz' ); ?></label></th>
				<td><input type="number" name="zdz_comp_split_weight" id="zdz_comp_split_weight" value="<?php echo esc_attr( $p['split_weight'] ); ?>" step="1" min="0" class="small-text"></td>
			</tr>
			<tr>
				<th><label for="zdz_comp_split_own"><?php esc_html_e( 'Own share (%)', 'zorderz' ); ?></label></th>
				<td><input type="number" name="zdz_comp_split_own" id="zdz_comp_split_own" value="<?php echo esc_attr( $p['split_own_share'] ); ?>" step="1" min="0" max="100" class="small-text"></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Product minimums', 'zorderz' ); ?></th>
				<td><label><input type="checkbox" name="zdz_comp_min_party" value="1" <?php checked( $p['minimum_party'] ); ?>> <?php esc_html_e( 'The minimum-commission rules by kind of product apply to this person', 'zorderz' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Piece worker', 'zorderz' ); ?></th>
				<td><label><input type="checkbox" name="zdz_comp_is_piece" value="1" <?php checked( $p['is_piece_worker'] ); ?>> <?php echo esc_html( self::piece_is_estimate() ? __( 'Works by the piece, not on commission (sees what the work would come to, as an estimate)', 'zorderz' ) : __( 'Paid per piece, not by commission (sees a "My pay" panel)', 'zorderz' ) ); ?></label></td>
			</tr>
		</table>
		<?php
	}

	public static function save_admin_fields( int $user_id ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::save_plan( $user_id, [
			'structure'         => isset( $_POST['zdz_comp_structure'] ) ? sanitize_text_field( wp_unslash( $_POST['zdz_comp_structure'] ) ) : '',
			'rate_percent'      => isset( $_POST['zdz_comp_rate'] ) ? sanitize_text_field( wp_unslash( $_POST['zdz_comp_rate'] ) ) : '',
			'base_pay'          => isset( $_POST['zdz_comp_base_pay'] ) ? sanitize_text_field( wp_unslash( $_POST['zdz_comp_base_pay'] ) ) : 0,
			'bonus_per_job'     => isset( $_POST['zdz_comp_bonus'] ) ? sanitize_text_field( wp_unslash( $_POST['zdz_comp_bonus'] ) ) : 0,
			'split_policy'      => isset( $_POST['zdz_comp_split_policy'] ) ? sanitize_text_field( wp_unslash( $_POST['zdz_comp_split_policy'] ) ) : 'full',
			'split_weight'      => isset( $_POST['zdz_comp_split_weight'] ) ? sanitize_text_field( wp_unslash( $_POST['zdz_comp_split_weight'] ) ) : 1,
			'split_own_share'   => isset( $_POST['zdz_comp_split_own'] ) ? sanitize_text_field( wp_unslash( $_POST['zdz_comp_split_own'] ) ) : 0,
			'base'              => isset( $_POST['zdz_comp_base'] ) ? sanitize_key( wp_unslash( $_POST['zdz_comp_base'] ) ) : 'net', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress has checked the profile form's own nonce before this hook runs
			'minimum_party'     => ! empty( $_POST['zdz_comp_min_party'] ),
			'is_piece_worker'   => ! empty( $_POST['zdz_comp_is_piece'] ),
		] + ( isset( $_POST['zdz_comp_tiers'] ) && is_array( $_POST['zdz_comp_tiers'] ) ? [ // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress has checked the profile form's own nonce before this hook runs
			'tiers'             => array_map( static function ( $row ) {
				return is_array( $row ) ? array_map( static function ( $v ) { return is_scalar( $v ) ? sanitize_text_field( (string) $v ) : ''; }, $row ) : [];
			}, wp_unslash( $_POST['zdz_comp_tiers'] ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- the nonce as above; every value of every row is sanitized in this line; clean_tiers() keeps numbers only
		] : [] ) );
	}
}

ZDZ_Compensation::init();
