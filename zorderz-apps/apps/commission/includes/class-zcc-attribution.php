<?php
/**
 * ZCC_Attribution — whose sale, whose job: the one place pay asks "who is this money for?".
 *
 * Commission and piece-rate pay go only to the person a sale or a job is attributed to. An
 * invoice with nobody, or with people its records disagree on, is a REVIEW ITEM: nobody is
 * paid on it until a person settles it. It is never given to the owner, the asker, the
 * "closest" person or a default.
 *
 * SALE (commission), in order:
 *   1. The codes on the document ("(AB)", "(AB/CD)"), each resolved to a configured plan
 *      (ZDZ_Compensation::plan_by_code). Reserved place/source tokens are never people. Two or
 *      more resolved codes make a shared job, split by ZCC_Split.
 *   2. A rep override row (ZCC_Rep_Overrides) — a person's explicit assignment — when the
 *      document has no code that resolves, or to settle a disagreement (below). It wins over the
 *      codes on the document too, when they are the very ones the administrator read as they
 *      gave the sale away; with other codes the sale waits (ZCC_Held).
 *   3. A recorded assignment from another app (the estimate's salesperson, a confirmed
 *      Territories decision), answered on the `zcc_attribution_people` filter. Used when there
 *      is no document code and no override; exactly one person is required.
 *      The salesperson of the estimate the invoice was made from is such a record when the business
 *      says so (ZDZ_Compensation::attribution()['source'] is `code_or_estimate`; every site starts
 *      with `code`). Of it: who has no pay plan is paid nothing, and an invoice a month locked for
 *      somebody else is not given on by itself. Words in brackets that are no code of anybody's and
 *      are not written in capitals, "(new)", do not stand in the way of it.
 *   If the document names people and a recorded assignment names only others, the records
 *   disagree: a review item, unless an override row settles it. If it names only
 *   some of the people who are recorded, it is paid by the document, and waits (ZCC_Held).
 *
 * INSTALL (piece-rate pay):
 *   1. The job's confirmed installer(s), answered on `zcc_attribution_people` with role
 *      'install' (the Jobs app's confirmed installer, a Territories install decision). Two
 *      installers are paid only when each entry says which items are theirs (`items`);
 *      otherwise the job is a review item.
 *   2. With no recorded installer the job is a review item (the mode `per_job`, which every site
 *      starts with). In the mode `company_wide` it goes to its piece worker when there is no
 *      doubt who that is, and is a review item otherwise (never split, never paid twice).
 *   Team Roles, when in use (at least one mark exists), must mark the installer "Can" install
 *   each item; units of an item they are not marked for are withheld for review
 *   (ZCC_Installer_Pay). With no marks at all the check is skipped and the pay screen says so.
 *
 * An inferred person (bare initials in prose, a guess) is never payable here.
 *
 * Each `zcc_attribution_people` answer is a list of [ 'user_id' => int, 'source' => string,
 * 'items' => string[] (optional, install only) ].
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Attribution {

	/**
	 * Tests install a callable( int $invoice_id ) => string override code, or { code, user_id, over },
	 * here. Production leaves it null and reads ZCC_Rep_Overrides.
	 *
	 * @var callable|null
	 */
	public static $override_lookup = null;

	/** Tests install a callable( array $asks ) => array here, in place of ZEST_Salesperson::who_sold(). @var callable|null */
	public static $who_sold = null;

	/** How many invoices are asked about at once. */
	const ASK = 500;

	/** @var array<int,int> invoice id => the salesperson of the estimate behind it, 0 for nobody. Read by ready(). */
	private static $made = [];

	/** @var array<int,int[]> invoice id => the people a month locked it for. Read by ready(). */
	private static $locked = [];

	/** Forget what was read (tests). */
	public static function flush(): void {
		self::$made   = [];
		self::$locked = [];
	}

	/** Does an invoice without a code belong to the salesperson of its estimate here? */
	public static function by_estimate(): bool {
		return class_exists( 'ZDZ_Compensation' ) && 'code_or_estimate' === ( ZDZ_Compensation::attribution()['source'] ?? 'code' );
	}

	/**
	 * Who this invoice's money is for, in one role.
	 *
	 * @param array  $inv  A normalised invoice (ZCC_FreshBooks::normalize_invoice()).
	 * @param string $role 'sale' | 'install'.
	 * @return array{ role:string, status:string, people:int[], items:array, codes:string[],
	 *   unresolved_codes:string[], source:string, reason:string, recorded:int[] }
	 *   status: one | shared | none | ambiguous. Only one and shared pay anyone.
	 *   recorded: whom other records name for a sale that goes by the codes on the document.
	 */
	public static function resolve( array $inv, string $role = 'sale' ): array {
		$role = 'install' === $role ? 'install' : 'sale';
		$out  = [
			'role'             => $role,
			'status'           => 'none',
			'people'           => [],
			'items'            => [],
			'codes'            => [],
			'unresolved_codes' => [],
			'source'           => '',
			'reason'           => '',
			'recorded'         => [],
		];
		$external = self::external( $inv, $role );

		if ( 'install' === $role ) {
			return self::resolve_install( $out, $external );
		}

		// 1. The document's codes.
		$reserved = class_exists( 'ZDZ_Compensation' ) ? array_map( 'strtoupper', (array) ( ZDZ_Compensation::attribution()['reserved_tokens'] ?? [] ) ) : [];
		$codes    = class_exists( 'ZCC_Split' ) ? ZCC_Split::normalize_codes( (array) ( $inv['salesperson_codes'] ?? [] ) ) : [];
		$codes    = array_values( array_diff( $codes, $reserved ) );
		if ( self::by_estimate() && isset( $inv['codes_in_capitals'] ) ) {
			$codes = array_values( array_filter( $codes, static function ( $c ) use ( $inv ) { return in_array( $c, $inv['codes_in_capitals'], true ) || self::party_for_code( $c ) > 0; } ) );
		}
		$doc      = [];
		$doc_codes = [];
		foreach ( $codes as $c ) {
			$pid = self::party_for_code( $c );
			if ( $pid > 0 ) {
				if ( ! in_array( $pid, $doc, true ) ) {
					$doc[] = $pid;
				}
				$doc_codes[] = $c;
			} else {
				$out['unresolved_codes'][] = $c;
			}
		}
		$out['codes'] = $doc_codes;

		// 2. A person's override row.
		$given    = self::given( (int) ( $inv['invoice_id'] ?? 0 ) );
		$override = $given['user_id'];
		$nobody   = $override > 0 && empty( ZDZ_Compensation::get_plan( $override )['configured'] );   // whom it was given to has no pay plan any more

		// 3. A recorded assignment from another app.
		$ext = array_values( array_unique( array_column( $external, 'user_id' ) ) );

		if ( $doc ) {
			if ( $override > 0 && '' !== $given['over'] && ZCC_Rep_Overrides::over( $codes ) === $given['over'] ) {
				if ( $nobody ) {
					$out['reason'] = 'given_without_plan';
					return $out;
				}
				return self::one( $out, $override, 'override', 'override_settles' );
			}
			if ( $ext && ! array_intersect( $doc, $ext ) ) {
				if ( $override > 0 && ! $nobody ) {
					return self::one( $out, $override, 'override', 'override_settles' );
				}
				$out['status'] = 'ambiguous';
				$out['people'] = array_values( array_unique( array_merge( $doc, $ext ) ) );
				$out['reason'] = 'document_disagrees';
				return $out;
			}
			$out['status'] = count( $doc ) > 1 ? 'shared' : 'one';
			$out['people'] = $doc;
			$out['source'] = 'document_code';
			$out['reason'] = $out['unresolved_codes'] ? 'some_codes_unknown' : '';
			$out['recorded'] = $ext;
			return $out;
		}
		if ( $nobody ) {
			$out['reason'] = 'given_without_plan';
			return $out;
		}
		if ( $override > 0 ) {
			return self::one( $out, $override, 'override', '' );
		}
		if ( $codes ) {
			$out['reason'] = 'unknown_code';
			return $out;
		}
		if ( 1 === count( $ext ) ) {
			$from = (string) ( $external[0]['source'] ?? 'recorded' );
			if ( 'estimate' === $from ) {
				if ( empty( ZDZ_Compensation::get_plan( (int) $ext[0] )['configured'] ) ) {
					$out['reason'] = 'estimate_without_plan';
					return $out;
				}
				$others = array_diff( self::$locked[ (int) ( $inv['invoice_id'] ?? 0 ) ] ?? [], $ext );
				if ( $others ) {
					$out['status'] = 'ambiguous';
					$out['people'] = array_values( array_merge( $ext, $others ) );
					$out['reason'] = 'locked_for_another';
					return $out;
				}
			}
			return self::one( $out, (int) $ext[0], $from, '' );
		}
		if ( count( $ext ) > 1 ) {
			$out['status'] = 'ambiguous';
			$out['people'] = $ext;
			$out['reason'] = 'several_people';
			return $out;
		}
		$out['reason'] = 'no_attribution';
		return $out;
	}

	private static function resolve_install( array $out, array $external ): array {
		$people = [];
		$items  = [];
		$all_have_items = true;
		foreach ( $external as $e ) {
			$uid = (int) $e['user_id'];
			if ( ! in_array( $uid, $people, true ) ) {
				$people[] = $uid;
			}
			if ( empty( $e['items'] ) ) {
				$all_have_items = false;
			} else {
				$items[ $uid ] = array_values( array_unique( array_merge( $items[ $uid ] ?? [], (array) $e['items'] ) ) );
			}
		}
		if ( 1 === count( $people ) ) {
			$out          = self::one( $out, $people[0], (string) ( $external[0]['source'] ?? 'recorded' ), '' );
			$out['items'] = $items;
			return $out;
		}
		if ( count( $people ) > 1 ) {
			if ( $all_have_items ) {
				$out['status'] = 'shared';
				$out['people'] = $people;
				$out['items']  = $items;
				$out['source'] = (string) ( $external[0]['source'] ?? 'recorded' );
				return $out;
			}
			$out['status'] = 'ambiguous';
			$out['people'] = $people;
			$out['reason'] = 'several_installers';
			return $out;
		}
		$mode = class_exists( 'ZDZ_Compensation' ) ? (string) ( ZDZ_Compensation::piece_rate_eligibility()['mode'] ?? '' ) : '';
		if ( 'company_wide' === $mode ) {
			$workers = self::piece_workers();
			if ( 1 === count( $workers ) ) {
				return self::one( $out, $workers[0], 'only_piece_worker', '' );
			}
			if ( count( $workers ) > 1 ) {
				$out['status'] = 'ambiguous';
				$out['people'] = $workers;
				$out['reason'] = 'several_piece_workers';
				return $out;
			}
		}
		$out['reason'] = 'no_installer';
		return $out;
	}

	private static function one( array $out, int $pid, string $source, string $reason ): array {
		$out['status'] = 'one';
		$out['people'] = [ $pid ];
		$out['source'] = $source;
		$out['reason'] = $reason;
		return $out;
	}

	/** Does this resolution pay this person? Only `one` and `shared`, and only someone named. */
	public static function pays( array $res, int $party_id ): bool {
		return $party_id > 0 && in_array( $res['status'] ?? '', [ 'one', 'shared' ], true )
			&& in_array( $party_id, array_map( 'intval', (array) ( $res['people'] ?? [] ) ), true );
	}

	/**
	 * Split invoices into the ones attributed to this person (sale) and the review items.
	 * An invoice attributed by override or a recorded assignment is handed to the engine with
	 * no document codes, so it is that one person's solo sale.
	 *
	 * @return array{ matched:array, review:array }
	 */
	public static function partition( array $invoices, int $party_id ): array {
		$matched = [];
		$review  = [];
		self::ready( $invoices );
		foreach ( $invoices as $inv ) {
			if ( ! is_array( $inv ) ) {
				continue;
			}
			$res = self::resolve( $inv, 'sale' );
			if ( in_array( $res['status'], [ 'none', 'ambiguous' ], true ) ) {
				$review[] = self::review_row( $inv, $res );
				continue;
			}
			if ( ! self::pays( $res, $party_id ) ) {
				continue;
			}
			if ( 'document_code' !== $res['source'] ) {
				$inv['salesperson_codes'] = [];
			}
			$inv['attribution'] = $res;
			$matched[]          = $inv;
		}
		return [ 'matched' => $matched, 'review' => $review ];
	}

	/** A review item: ids, the number, the reason and the people involved — never a customer's details. */
	public static function review_row( array $inv, array $res ): array {
		return [
			'invoice_id'     => (int) ( $inv['invoice_id'] ?? 0 ),
			'invoice_number' => (string) ( $inv['invoice_number'] ?? '' ),
			'estimate_number' => (string) ( $inv['estimate_number'] ?? '' ),
			'role'           => (string) $res['role'],
			'status'         => (string) $res['status'],
			'reason'         => (string) $res['reason'],
			'month'          => substr( ZCC_FreshBooks::day_of( $inv, 'paid' ), 0, 7 ),
			'people'         => array_map( 'intval', (array) $res['people'] ),
			'codes'          => array_values( array_merge( (array) $res['codes'], (array) $res['unresolved_codes'] ) ),
		];
	}

	/** What each review reason means, for the screens. */
	public static function reason_text( string $reason ): string {
		$t = [
			'no_attribution'        => __( 'It names no salesperson: nobody is paid until a person says whose sale it is.', 'zorderz' ),
			'unknown_code'          => __( 'The code on it belongs to nobody with a pay plan: nobody is paid until a person says whose sale it is.', 'zorderz' ),
			'document_disagrees'    => __( 'The invoice code and the recorded salesperson are different people: nobody is paid until a person says whose sale it is.', 'zorderz' ),
			'estimate_without_plan' => __( 'No salesperson code, and whoever the estimate names has no pay plan: nobody is paid until a person settles it.', 'zorderz' ),
			'locked_for_another'    => __( 'The estimate names somebody else now than when a month was locked with this sale: nobody else is paid on it until a person settles it.', 'zorderz' ),
			'several_people'        => __( 'More than one person is recorded for this sale: nobody is paid until a person settles it.', 'zorderz' ),
			'no_installer'          => __( 'No installer is recorded for this job: its units are not counted until one is.', 'zorderz' ),
			'several_installers'    => __( 'Two installers are recorded without saying whose items are whose: the units are not counted until a person settles it.', 'zorderz' ),
			'several_piece_workers' => __( 'More than one piece worker could have done this job: its units are not counted until an installer is recorded.', 'zorderz' ),
			'booked_as_money'       => __( 'A line names this item but was read as a fee, a tip or a refund, so it counts no piece and pays nobody. If it is a sale, word the line without that term.', 'zorderz' ),
			'unclear_number'        => __( 'A line counts no piece of this item: how many it sells can be read two ways, it may not sell them (a deposit, a balance, a delivery, an installation, a repair), it names something that is not in the catalog as well, or it has no price and says more pieces than the priced lines sell. Word the lines so that they say one number, or set the quantity.', 'zorderz' ),
			'check_count'           => __( 'What a line sold, or how many, is not sure, so its pieces wait until an administrator lets them count, or not.', 'zorderz' ),
			'given_without_plan'    => __( 'An administrator gave it to somebody who has no pay plan any more: nobody is paid until a person says whose sale it is.', 'zorderz' ),
			'to_lock'               => __( 'It is settled, and its month is over without it. Open that month in Commission and lock it, again if it was locked before: then it is in it.', 'zorderz' ),
			'in_question'           => __( 'Something about this sale is in question, so nothing is paid on it until an administrator has looked at it.', 'zorderz' ),
			'not_marked'            => __( 'The installer is not marked able to install this item in Team Roles: those units are held for review.', 'zorderz' ),
		];
		return $t[ $reason ] ?? __( 'Needs a person to look.', 'zorderz' );
	}

	/** The party a short code resolves to through a configured plan, or 0. */
	private static function party_for_code( string $code ): int {
		if ( ! class_exists( 'ZDZ_Compensation' ) ) {
			return 0;
		}
		$plan = ZDZ_Compensation::plan_by_code( $code );
		return is_array( $plan ) ? (int) ( $plan['party_id'] ?? 0 ) : 0;
	}

	/**
	 * What an administrator said of this sale by hand.
	 *
	 * @return array{code:string,user_id:int,over:string,by_code:bool} user_id 0: nothing, or a code that nobody has (any more);
	 *         by_code: only a code was kept, so the person is whoever has it now
	 */
	public static function given( int $invoice_id ): array {
		$row = null;
		if ( $invoice_id > 0 && is_callable( self::$override_lookup ) ) {
			$row = call_user_func( self::$override_lookup, $invoice_id );
		} elseif ( $invoice_id > 0 && isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && class_exists( 'ZCC_Rep_Overrides' ) ) {
			$row = ZCC_Rep_Overrides::given( $invoice_id );
		}
		$row  = is_array( $row ) ? $row : [ 'code' => $row ];
		$code = ZDZ_Compensation::code_key( $row['code'] ?? '' );
		$uid  = (int) ( $row['user_id'] ?? 0 );
		return [ 'code' => $code, 'user_id' => $uid > 0 ? $uid : ( '' !== $code ? self::party_for_code( $code ) : 0 ), 'over' => (string) ( $row['over'] ?? '' ), 'by_code' => $uid <= 0 ];
	}

	/** The code of whom a sale was given to by hand, the one they have now; '' when it was given to nobody. */
	private static function override_code( int $invoice_id ): string {
		$given = self::given( $invoice_id );
		$now   = $given['by_code'] ? '' : ZDZ_Compensation::code_key( ZDZ_Compensation::get_plan( $given['user_id'] )['code'] ?? '' );
		return '' !== $now ? $now : $given['code'];
	}

	/** Configured piece workers' party ids. */
	private static function piece_workers(): array {
		if ( ! class_exists( 'ZDZ_Compensation' ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) ZDZ_Compensation::all_plans() as $p ) {
			if ( ! empty( $p['is_piece_worker'] ) && (int) ( $p['party_id'] ?? 0 ) > 0 ) {
				$out[] = (int) $p['party_id'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** The recorded people another app answers for this invoice, cleaned. */
	private static function external( array $inv, string $role ): array {
		$raw = apply_filters( 'zcc_attribution_people', [], $inv, $role );
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $e ) {
			if ( ! is_array( $e ) || (int) ( $e['user_id'] ?? 0 ) <= 0 ) {
				continue;
			}
			$out[] = [
				'user_id' => (int) $e['user_id'],
				'source'  => sanitize_key( (string) ( $e['source'] ?? 'recorded' ) ),
				'items'   => array_values( array_filter( array_map( 'sanitize_key', (array) ( $e['items'] ?? [] ) ), 'strlen' ) ),
			];
		}
		return $out;
	}

	/**
	 * Read who made the estimates behind these invoices, and whom a month locked them for, in a few queries for all of them.
	 * resolve() reads by itself what was not read here. Nothing is read while only a code on the invoice counts.
	 *
	 * @param array $invoices Normalised invoices.
	 */
	public static function ready( array $invoices ): void {
		if ( ! self::by_estimate() ) {
			return;
		}
		$ask = [];
		foreach ( $invoices as $inv ) {
			$id = is_array( $inv ) ? (int) ( $inv['invoice_id'] ?? 0 ) : 0;
			if ( $id > 0 && ! isset( self::$made[ $id ] ) ) {
				$ask[ $id ] = [ 'number' => (string) ( $inv['invoice_number'] ?? '' ), 'estimate_number' => (string) ( $inv['estimate_number'] ?? '' ) ];
			}
		}
		$who = self::$who_sold ?? ( class_exists( 'ZEST_Salesperson' ) && method_exists( 'ZEST_Salesperson', 'who_sold' ) ? [ 'ZEST_Salesperson', 'who_sold' ] : null );
		foreach ( $who ? array_chunk( $ask, self::ASK, true ) : [] as $some ) {
			try {
				$got = (array) call_user_func( $who, $some );
			} catch ( \Throwable $e ) {
				$got = [];   // nobody is named, so the sale waits for a person
			}
			foreach ( $some as $id => $x ) {
				self::$made[ $id ] = (int) ( $got[ $id ]['user_id'] ?? 0 );
			}
			self::$locked = ZCC_Ledger::locked_for( array_keys( array_filter( array_intersect_key( self::$made, $some ) ) ) ) + self::$locked;
		}
	}

	/** ready() for invoices as the billing system has them. */
	public static function ready_docs( array $docs ): void {
		self::ready( ! self::by_estimate() ? [] : array_map( static function ( $d ) {
			$d = is_array( $d ) ? $d : [];
			return [ 'invoice_id' => (int) ( $d['id'] ?? $d['invoiceid'] ?? 0 ), 'invoice_number' => (string) ( $d['invoice_number'] ?? '' ), 'estimate_number' => (string) ( $d['estimate_number'] ?? '' ) ];
		}, $docs ) );
	}

	/** The estimate's answer on `zcc_attribution_people`: its salesperson, where the business counts that. */
	public static function estimate_people( $people, $inv, $role ) {
		$people = is_array( $people ) ? $people : [];
		$id     = is_array( $inv ) ? (int) ( $inv['invoice_id'] ?? 0 ) : 0;
		if ( 'sale' !== $role || $id <= 0 || ! self::by_estimate() ) {
			return $people;
		}
		if ( ! isset( self::$made[ $id ] ) ) {
			self::ready( [ $inv ] );
		}
		if ( ! empty( self::$made[ $id ] ) ) {
			$people[] = [ 'user_id' => self::$made[ $id ], 'source' => 'estimate' ];
		}
		return $people;
	}

	/**
	 * The code of whoever an invoice without one belongs to, for a list that keeps codes (the sales figures of the chat and of
	 * the home screen): the one a person gave it to, else, where the business counts more than two to four letters from A to
	 * Z on the invoice, Commission's own answer. '' when it waits for a person.
	 *
	 * @param array $doc The invoice as the billing system has it.
	 */
	public static function given_code( int $invoice_id, array $doc = [] ): string {
		$code = self::override_code( $invoice_id );
		if ( '' !== $code || ! $doc || ! self::says_more() ) {
			return $code;
		}
		$res   = self::resolve( ZCC_FreshBooks::normalize_invoice( $doc ), 'sale' );
		$codes = [];
		foreach ( in_array( $res['status'], [ 'one', 'shared' ], true ) ? $res['people'] : [] as $uid ) {
			$codes[] = ZDZ_Compensation::code_key( ZDZ_Compensation::get_plan( (int) $uid )['code'] ?? '' );
		}
		return implode( '/', array_filter( $codes, 'strlen' ) );
	}

	/** Does an invoice belong to somebody here by more than two to four letters from A to Z in brackets on it? */
	private static function says_more(): bool {
		return self::by_estimate() || 'letters' !== ( ZDZ_Compensation::attribution()['codes'] ?? 'letters' );
	}

	/** What the answers go by, for a list that has to be read again when it changes; '' as every site starts. */
	public static function version(): string {
		$a = ZDZ_Compensation::attribution();
		return self::says_more() ? $a['source'] . '.' . $a['codes'] : '';
	}

	/**
	 * The Territories answer on `zcc_attribution_people`: a decision a person or the estimate
	 * app confirmed (confirmed_user_id), for the estimate this invoice carries, the latest one,
	 * never a test and never a shadow guess. Stage 'stub' answers the sale, 'install' the job.
	 */
	public static function territories_people( $people, $inv, $role ) {
		$people = is_array( $people ) ? $people : [];
		if ( ! class_exists( 'ZTER_DB' ) || ! is_array( $inv ) ) {
			return $people;
		}
		$doc = trim( (string) ( $inv['estimate_number'] ?? '' ) );
		if ( '' === $doc ) {
			$doc = trim( (string) ( $inv['reference'] ?? '' ) );
		}
		if ( ! ZDZ_Doc_Number::ok( $doc ) ) {
			return $people;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return $people;
		}
		$stage = 'install' === $role ? 'install' : 'stub';
		$row   = $wpdb->get_row( $wpdb->prepare(
			'SELECT confirmed_user_id, confirmed_people FROM ' . ZTER_DB::t( 'decisions' ) . ' WHERE stage = %s AND is_test = 0 AND confirmed_user_id > 0 AND ( estimate_number = %s OR applied_doc = %s ) ORDER BY id DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ZTER_DB::t( 'decisions' ) is $wpdb->prefix plus a fixed table name
			$stage, $doc, $doc
		), ARRAY_A );
		if ( is_array( $row ) ) {
			// The latest confirmed decision only. A pair names both people (with no items each),
			// which the resolver treats as a review item rather than paying one of them for all.
			$ids = array_filter( array_map( 'intval', explode( ',', (string) ( $row['confirmed_people'] ?? '' ) ) ) );
			$ids = $ids ? $ids : [ (int) $row['confirmed_user_id'] ];
			foreach ( array_unique( $ids ) as $id ) {
				$people[] = [ 'user_id' => (int) $id, 'source' => 'territories' ];
			}
		}
		return $people;
	}
}
