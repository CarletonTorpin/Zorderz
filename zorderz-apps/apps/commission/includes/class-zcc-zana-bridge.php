<?php
/**
 * ZCC_ZANA_Bridge — cross-app capability provider for analytics + the chat
 * orchestrator.
 *
 * The theme orchestrator (ZDZ_Orchestrator) calls this to render an inline
 * commission card or a unit tally, addressing this class by its canonical
 * ZCC_ZANA_Bridge name.
 *
 * SAFETY: the shared kiosk HARD-REFUSES any figure; the tier gate
 * (ZDZ_Data_Permissions) is checked BEFORE any computation; the amount is
 * OMITTED from the return when the caller's tier does not permit it. A person's
 * figure counts ONLY the invoices attributed to them (ZCC_Attribution); an
 * invoice nobody can be named for is a review item, never added to whoever asked.
 * Who sees costs, base pay, and what is locked is ZCC_Visibility's to say; the
 * answer leaves out what the person asking may not see. It writes only the person's draft ledger
 * rows and the audit row, never a locked month.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_ZANA_Bridge {

	public static function is_available(): bool {
		return class_exists( 'ZCC_Calc_Engine' )
			&& class_exists( 'ZCC_FreshBooks' )
			&& class_exists( 'ZDZ_Compensation' )
			&& ZCC_FreshBooks::is_connected();
	}

	/* ==================================================================
	 * COMMISSION FIGURE
	 * ================================================================== */

	/**
	 * One person's commission for a period: the verb `commission.calc`.
	 *
	 * @param array $payload { subject: a name, a code, a user id, or "me"; period: words ZCC_Period reads, or date_start and
	 *                         date_end; status: one of ZCC_Statement::SHOW; statement: true for the whole of it, invoice by
	 *                         invoice, as the app's page draws it }
	 */
	public static function commission_calc_for_zana( array $payload ): array {
		$result = [ 'success' => false, 'subject' => '', 'period' => '', 'denied' => false, 'message' => '', 'error' => '', 'source' => 'zcc_bridge' ];

		if ( ! self::is_available() ) {
			$result['error'] = 'Commission calculator is not active or FreshBooks is not connected.';
			return $result;
		}

		$requesting_uid = self::resolve_requesting_uid( $payload );

		// KIOSK = HARD REFUSE.
		if ( self::resolve_is_kiosk( $payload, $requesting_uid ) ) {
			$result['success'] = true;
			$result['denied']  = true;
			$result['message'] = "Commission figures aren't available on the shared device. Sign in on your own device.";
			return $result;
		}

		// Resolve subject.
		$subject_raw = trim( (string) ( $payload['subject'] ?? '' ) );
		$subject     = self::resolve_subject( $subject_raw, $requesting_uid );
		if ( empty( $subject['party_id'] ) ) {
			$result['success'] = true;
			$result['message'] = self::who_is_meant( $subject_raw, $subject['near'] ?? [], self::authorize( $requesting_uid, false )['allowed'] );
			return $result;
		}
		$subject_uid       = (int) $subject['party_id'];
		$result['subject'] = (string) $subject['display_name'];
		$is_self           = ( $subject_uid === $requesting_uid );

		// TIER GATE — before any computation.
		$gate = self::authorize( $requesting_uid, $is_self );
		if ( ! $gate['allowed'] ) {
			$result['subject'] = $is_self ? $result['subject'] : $subject_raw;   // as it was typed: a part of a name is not completed for them
			$result['success'] = true;
			$result['denied']  = true;
			$result['message'] = $gate['message'];
			return $result;
		}

		$bad  = self::bad_dates( $payload );
		$show = ZCC_Statement::which( $payload['status'] ?? '' );
		if ( '' === $bad && '' === $show ) {
			$bad = __( 'That kind of invoice is not one Commission can show. Say paid, part-paid, sent, or all.', 'zorderz' );
		}
		if ( '' !== $bad ) {
			$result['error'] = $bad;
			return $result;
		}
		$window           = self::resolve_period( $payload );
		$result['period'] = $window['label'];

		try {
			$calc = ZCC_Statement::work_out( $subject_uid, $window['date_start'], $window['date_end'], $show );
		} catch ( \Throwable $e ) {
			if ( 'fetch_failed' === $e->getMessage() ) {
				$result['error'] = __( 'The invoices could not be loaded just now. Try again in a minute.', 'zorderz' );
				return $result;
			}
			error_log( 'ZCC bridge: calculation failed (' . get_class( $e ) . ')' );
			$result['error'] = __( 'Could not complete the commission calculation.', 'zorderz' );
			return $result;
		}
		if ( class_exists( 'ZCC_Review' ) ) {
			ZCC_Review::note( (array) ( $calc['review'] ?? [] ) );
			ZCC_Review::note_held( $subject_uid, $calc );
		}

		$summary = $calc['summary'] ?? [];
		$amount  = (float) ( $summary['total_commission'] ?? 0 );

		if ( class_exists( 'ZCC_Audit' ) ) {
			$result['audit_id'] = ZCC_Audit::log_calculation( $calc, $requesting_uid, $subject_uid, $window['date_start'], $window['date_end'], 'paid,partial' === $show ? '' : $show );
		}

		$pay_admin = ZCC_Visibility::is_pay_admin( $requesting_uid );
		$costs     = ZCC_Visibility::may_see_statement_costs( $requesting_uid, $subject_uid );
		$shown     = ZCC_Visibility::shape_calc( $calc, $costs, $pay_admin );
		$see       = [ 'costs' => $costs, 'pay_admin' => $pay_admin, 'items' => ZCC_Visibility::may_see_costs( $requesting_uid ), 'decide' => user_can( $requesting_uid, 'manage_options' ) && ZCC_Visibility::may_see_costs( $requesting_uid ) ];

		$result['success']     = true;
		$result['amount']      = round( $amount, 2 );
		$result['subject_uid'] = $subject_uid;              // set only after the tier gate
		$result['date_start']  = $window['date_start'];
		$result['date_end']    = $window['date_end'];
		$result['status']      = $show;
		$billed                = 'billed' === ( $calc['plan']['base'] ?? 'net' );
		$rate                  = 'unconfigured' === ( $summary['commission_rate'] ?? '' ) ? __( 'No pay plan', 'zorderz' ) : (string) ( $summary['commission_rate'] ?? '' );
		$rate                  = '' !== $rate ? $rate : ZDZ_Compensation::structure_label( (string) ( $calc['plan']['structure'] ?? '' ) );
		if ( $billed ) {
			/* translators: 1: a rate, 2: an amount, 3: a number */
			$result['basis'] = sprintf( __( '%1$s on %2$s billed, invoices: %3$d', 'zorderz' ), $rate, self::money( ( $summary['gross_billed'] ?? 0 ) - ( $summary['total_discounts'] ?? 0 ) ), (int) ( $summary['invoice_count'] ?? 0 ) );
		} else {
			$result['basis'] = $costs
				? sprintf( /* translators: 1: a rate, 2: an amount, 3: a number */ __( '%1$s on %2$s net, invoices: %3$d', 'zorderz' ), $rate, self::money( $summary['net_commissionable'] ?? 0 ), (int) ( $summary['invoice_count'] ?? 0 ) )
				: sprintf( /* translators: 1: a rate, 2: a number */ __( '%1$s, invoices: %2$d', 'zorderz' ), $rate, (int) ( $summary['invoice_count'] ?? 0 ) );
		}
		$result['breakdown']   = self::build_breakdown( $shown, $costs, $rate );
		$result['costs_shown'] = $costs;
		if ( ! empty( $payload['statement'] ) ) {
			$result['statement'] = ZCC_Statement::shape( $calc, $subject_uid, $see );
			if ( ! $result['statement']['invoices'] && ! $result['statement']['waiting'] && ! $result['statement']['held'] && ! $calc['refused'] ) {
				$code                         = (string) ( $calc['plan']['code'] ?? '' );
				$result['statement']['empty'] = ZCC_Statement::nothing( $result['subject'] . ( '' !== $code ? ' (' . $code . ')' : '' ), $show, $window['date_end'] );
			}
		}
		if ( $pay_admin ) {
			// How many invoices name nobody is about the whole company, so it is the payer's to know.
			$result['review_count'] = count( $calc['review'] );
			$result['review']       = array_map( function ( $r ) {
				return $r + [ 'why' => ZCC_Attribution::reason_text( (string) $r['reason'] ) ];
			}, $calc['review'] );
			if ( $costs ) {
				$result['flags'] = $calc['flags'] ?? [];
			}
		}
		// Sales in question are in none of the figures above. Each reader is told of them what is theirs to know.
		if ( $calc['held'] ) {
			$result['held'] = array_map( static function ( $r ) { return array_diff_key( $r, [ 'settle' => 1 ] ); }, ZCC_Held::rows( $calc['held'], $see ) );
		}
		$shared = class_exists( 'ZDZ_Compensation' ) && method_exists( 'ZDZ_Compensation', 'shared_codes' ) ? array_filter( ZDZ_Compensation::shared_codes(), static function ( $ids ) use ( $subject_uid ) {
			return in_array( $subject_uid, $ids, true );
		} ) : [];
		// A plan that cannot pay anything says so beside its $0; a figure of nothing never stands alone.
		$said = array_filter( [ class_exists( 'ZDZ_Compensation' ) && method_exists( 'ZDZ_Compensation', 'plan_gap' ) ? ZDZ_Compensation::plan_gap( (array) ( $calc['plan'] ?? [] ) ) : '' ], 'strlen' );
		if ( $shared ) {
			// The payer reads who the others are; the person themselves, that their figure depends on it.
			$said[] = $pay_admin ? implode( ' ', ZDZ_Compensation::shared_code_notices( $subject_uid ) )
				/* translators: %s: a salesperson code */
				: sprintf( __( 'The salesperson code %s is used by somebody else as well. Sales with it are not in this figure: they wait until an administrator has said whose they are. For the next ones, ask for a code of your own.', 'zorderz' ), implode( ', ', array_keys( $shared ) ) );
		}
		if ( $said ) {
			$result['notice'] = implode( ' ', $said );
		}
		if ( class_exists( 'ZCC_Month_Lock' ) ) {
			$result['lock'] = ZCC_Month_Lock::block( $subject_uid, $result['subject'], $window['date_start'], $window['date_end'], $show, (array) ( $calc['ledger_stats'] ?? [] ), $summary, $pay_admin, $calc['held'] );
		}
		if ( 0 === (int) ( $summary['invoice_count'] ?? 0 ) ) {
			$result['message'] = $window['date_end'] >= current_time( 'Y-m-d' )
				/* translators: 1: a person, 2: a period */
				? sprintf( __( 'No commission for %1$s in %2$s yet.', 'zorderz' ), $result['subject'], $window['label'] )
				/* translators: 1: a person, 2: a period */
				: sprintf( __( 'No commission for %1$s in %2$s.', 'zorderz' ), $result['subject'], $window['label'] );
		} else {
			/* translators: 1: a person, 2: an amount, 3: a period */
			$result['message'] = sprintf( __( '%1$s earned %2$s in %3$s.', 'zorderz' ), $result['subject'], self::money( $amount ), $window['label'] );
		}
		$result['held_note'] = ZCC_Held::beside( $calc );
		$result['message']   = trim( $result['message'] . ' ' . $result['held_note'] );
		return $result;
	}

	/* ==================================================================
	 * UNIT TALLY  (item-keyed counts for analytics)
	 * ================================================================== */

	/**
	 * How many units, company-wide, in a period: the verb `commission.units`.
	 *
	 * WHAT IT COUNTS. `date_basis` 'paid' (the default): paid and part-paid invoices, by the day they were paid, the basis
	 * pay uses. 'issued': every invoice DATED in the period except drafts, which is what was sold; with `also_paid` the paid
	 * count comes beside it as `paid_basis`. `kinds` names catalog items or subtypes; without it, the items that earn a
	 * piece rate. The result says the basis it really used, and `error` whenever nothing was counted.
	 *
	 * WHERE IT READS. The billing system, live, unless an administrator lets counts be answered from the invoice copy
	 * (ZCC_Invoice_Copy) and the copy is trusted; the same counters then read the same windows from it. `source` is 'copy' or
	 * 'live', and `source_why` says why it was live: 'off' | 'shadow' | 'untrusted' | 'recent' | 'error'.
	 *
	 * WHILE THE BILLING SYSTEM IS DOWN. `stale_ok` true means "I will show how old it is". Then, and only for what was SOLD
	 * ('issued'), a copy whose one fault is its age (ZCC_Invoice_Copy::stale_from()) answers when the billing system could
	 * not be read; `billing_down` true says that it has just failed the asker, so the copy is asked before it is tried again.
	 * Such an answer has `stale` true and `complete_up_to` (unix: the copy holds the billing system up to then), and
	 * `paid_waits` true when the paid count was asked for too: that is the count pay is worked out on, and pay never comes
	 * from an old copy. Commission and pay per piece do not know these keys.
	 *
	 * PARTS. `parts`, a list of { from, to } inside the period (PARTS_MAX at most; months, quarters, years): the same count for
	 * each, in the same order, each invoice given to its parts by the one date the count goes by, so a part follows every
	 * rule the whole does and nothing is read again. All or nothing. On the paid side `undated` is the count of the invoices
	 * with no date to go by, when there are any: they are in every paid count, and in no part. (An invoice with no paid date
	 * goes by its invoice date, here as in the whole.) `paid_basis` has its own `parts` and `undated`. A paid count reads the
	 * invoices issued up to so many days before its period, and the whole period begins before most of its parts. So a part
	 * can hold an invoice paid very late that the same month asked for by itself, or its paycheck, does not find: then
	 * `parts_note` 'paid_longer_look_back' stands beside the paid parts, and only then.
	 *
	 * WHO MAY ASK through the registry: administrators, and staff who may see other people's data (Data permissions,
	 * view_others_data), because the count is the whole company's.
	 *
	 * @param array $payload { date_start + date_end (Y-m-d) | period, date_basis, also_paid, kinds, parts, stale_ok, billing_down,
	 *                         is_kiosk, requesting_user_id, tier }
	 */
	public static function unit_counts_for_zana( array $payload ): array {
		$verb = 'commission.units';
		$uid  = self::resolve_requesting_uid( $payload );
		if ( self::resolve_is_kiosk( $payload, $uid ) ) {
			return [ 'success' => true, 'denied' => true, 'message' => __( "Sales tallies aren't available on the shared device.", 'zorderz' ) ] + self::blank_count();
		}
		if ( ! self::may_count( $uid, $payload ) ) {
			return [ 'success' => true, 'denied' => true, 'message' => __( "Counts for the whole company aren't available on your account.", 'zorderz' ) ] + self::blank_count();
		}
		$plan = self::plan( $payload );
		if ( isset( $plan['error'] ) ) {
			return $plan;   // nothing to count, wherever it is read
		}
		$run = static function () use ( $plan ) {
			return self::count_plan( $plan );
		};
		$why = class_exists( 'ZCC_Invoice_Copy' ) && class_exists( 'ZCC_Copy_Check' ) ? ZCC_Invoice_Copy::may_answer() : 'off';
		if ( 'off' === $why ) {
			return self::stamp( $run(), 'live', 'off' );   // nothing about the copy is read, noted or compared
		}

		$window = $plan['window'];
		if ( '' === $why && ZCC_Invoice_Copy::recent_window( $window['date_start'], $window['date_end'] ) ) {
			$why = 'recent';
		}
		if ( '' === $why ) {
			try {
				$res = ZCC_FreshBooks::with_source( 'copy', $run );
			} catch ( \Throwable $e ) {
				$res = [];
			}
			if ( ! empty( $res['success'] ) && ( ! isset( $res['paid_basis'] ) || ! empty( $res['paid_basis']['success'] ) ) ) {
				$res = self::stamp( $res, 'copy', '' );
				ZCC_Copy_Check::note_answer( $verb, 'copy', '', [
					'date_start'         => $window['date_start'],
					'date_end'           => $window['date_end'],
					'date_basis'         => $res['date_basis'],   // what was counted, so the re-check counts the same
					'also_paid'          => isset( $res['paid_basis'] ),
					'kinds'              => $payload['kinds'] ?? '',
					'requesting_user_id' => $uid,
				] );
				return $res;
			}
			$why = 'error';
			error_log( 'ZCC bridge: the invoice copy could not answer a count, so the billing system is read instead.' );
		}

		// May an old copy stand in for a billing system that cannot be read? Then the time it is complete up to; else null.
		$old = $plan['issued'] && self::yes( $payload, 'stale_ok' ) ? ZCC_Invoice_Copy::stale_from( $why, $window['date_start'] ) : null;
		if ( null !== $old && self::yes( $payload, 'billing_down' ) ) {
			$res = self::stale_answer( $verb, $plan, $old );
			if ( null !== $res ) {
				return $res;
			}
		}

		$t0   = microtime( true );
		$prev = ZCC_FreshBooks::begin_recording();
		try {
			$res = $run();
		} finally {
			$reads = ZCC_FreshBooks::end_recording( $prev );
		}
		if ( null !== $old && ! $res['success'] ) {   // a sold count that came is kept, though the paid one beside it failed
			$from_copy = self::stale_answer( $verb, $plan, $old );
			if ( null !== $from_copy ) {
				return $from_copy;
			}
		}
		$bare = static function () use ( $plan ) {
			return self::count_plan( [ 'parts' => [] ] + $plan );   // a check compares the count itself; its parts are the same invoices
		};
		ZCC_Copy_Check::shadow_later( $verb, self::without_parts( $res ), $reads, microtime( true ) - $t0, $bare, [ 'basis' => $res['date_basis'], 'from' => $window['date_start'], 'to' => $window['date_end'] ] );
		ZCC_Copy_Check::note_answer( $verb, 'live', $why );
		return self::stamp( $res, 'live', $why );
	}

	/**
	 * One count, from wherever this scope reads (ZCC_FreshBooks::with_source()). Who may ask, and where to read, are the
	 * caller's decisions: unit_counts_for_zana() for a person, ZCC_Copy_Check for its comparisons, which show it to nobody.
	 */
	public static function recount( string $verb, array $payload ): array {
		if ( 'commission.units' !== $verb ) {
			return [ 'error' => __( 'Unknown count.', 'zorderz' ) ] + self::blank_count();
		}
		$plan = self::plan( $payload );
		return isset( $plan['error'] ) ? $plan : self::count_plan( $plan );
	}

	/** The most parts one count is split into: six years of months with their quarters and years, and room. */
	const PARTS_MAX = 120;

	/** What a count says of itself where it stands inside another answer: the paid count beside a sold one, and each part. */
	const INNER_KEYS = [ 'date_basis', 'counts', 'units_total', 'job_count', 'unclassified_lines', 'unclassified_amount', 'returned', 'returned_more', 'booked_as_money', 'message' ];

	/**
	 * What a plan() asks for, from wherever this scope reads.
	 *
	 * @param string $reach The day an old copy reaches (Y-m-d): no parts when one begins after it and by today.
	 */
	private static function count_plan( array $plan, string $reach = '' ): array {
		if ( ! class_exists( 'ZCC_FreshBooks' ) || ! class_exists( 'ZCC_Installer_Pay' ) || ! ZCC_FreshBooks::can_read() ) {
			return [ 'error' => __( 'Commission is not active, or the billing system is not connected.', 'zorderz' ), 'fetch_failed' => true ] + self::blank_count();
		}
		$count = static function ( array $basis ) use ( $plan, $reach ): array {
			$whole = self::one_count( $plan['window'], $basis + $plan['opts'] );
			return $whole + self::count_parts( $plan, $basis, $whole, $reach );
		};
		if ( ! $plan['issued'] ) {
			return $count( [] );
		}
		$sold = $count( [ 'date_basis' => 'issued' ] );
		if ( $plan['also_paid'] && $sold['success'] && 'issued' === $sold['date_basis'] ) {
			$sold['paid_basis'] = self::paid_part( $count( [] ), $sold );
		}
		return $sold;
	}

	/**
	 * The same count for each part of the period just counted ($whole), from the invoices just read: { parts, undated?,
	 * parts_note? }, or nothing at all when none were asked for or one could not be made. The whole never depends on it.
	 */
	private static function count_parts( array $plan, array $basis, array $whole, string $reach ): array {
		if ( ! $plan['parts'] || ! $whole['success'] ) {
			return [];
		}
		foreach ( '' !== $reach ? $plan['parts'] : [] as $p ) {
			if ( $p['from'] > $reach && $p['from'] <= ZCC_Invoice_Copy::day_at( ZCC_Invoice_Copy::now() ) ) {
				return [];   // an old copy knows nothing of that part, and 0 would be a guess
			}
		}
		$issued = 'issued' === $whole['date_basis'];
		$w      = $plan['window'];
		$list   = $issued ? ZCC_FreshBooks::get_sold_invoices( $w['date_start'], $w['date_end'] ) : ZCC_FreshBooks::get_invoices( $w['date_start'], $w['date_end'] );   // as just read: nothing is asked again
		if ( '' !== ZCC_FreshBooks::last_error() ) {
			return [];
		}
		$days = array_map( static function ( array $inv ) use ( $issued ): string {
			return ZCC_FreshBooks::day_of( $inv, $issued ? 'issued' : 'paid' );
		}, $list );
		$some = static function ( callable $in, string $label ) use ( $plan, $basis, $list, $days, $w ): ?array {
			$r = self::one_count( [ 'label' => $label ] + $w, [ 'invoices' => array_values( array_intersect_key( $list, array_filter( $days, $in ) ) ) ] + $basis + $plan['opts'] );
			return $r['success'] ? array_intersect_key( $r, array_flip( self::INNER_KEYS ) ) : null;
		};
		$out = [ 'parts' => [] ];
		foreach ( $plan['parts'] as $p ) {
			$one = $some( static function ( string $d ) use ( $p ): bool { return '' !== $d && $d >= $p['from'] && $d <= $p['to']; }, ZCC_Period::span( $p['from'], $p['to'] ) );
			if ( null === $one ) {
				return [];
			}
			$out['parts'][] = $p + $one;
		}
		if ( ! $issued && in_array( '', $days, true ) ) {
			$none = $some( static function ( string $d ): bool { return '' === $d; }, $w['label'] );
			if ( null === $none ) {
				return [];
			}
			$out['undated'] = $none;
		}
		if ( ! $issued ) {
			// A paid period reads the invoices issued from so many days before it. The whole period began earlier than most of its
			// parts, so a part can hold an invoice paid very late that the same span asked for by itself does not find.
			$back = ZCC_Coverage::lookback_days() * 86400;
			$late = [];
			foreach ( $plan['parts'] as $p ) {
				$first = gmdate( 'Y-m-d', (int) strtotime( $p['from'] . ' 00:00:00 UTC' ) - $back );
				foreach ( $days as $i => $d ) {
					$made = substr( trim( (string) ( $list[ $i ]['date_completed'] ?? '' ) ), 0, 10 );
					if ( '' !== $d && $d >= $p['from'] && $d <= $p['to'] && '' !== $made && $made < $first ) {
						$late[ $i ] = $list[ $i ];
					}
				}
			}
			$r = $late ? self::one_count( [ 'label' => '' ] + $w, [ 'invoices' => array_values( $late ) ] + $basis + $plan['opts'] ) : [ 'counts' => [], 'unclassified_lines' => 0 ];
			if ( $r['counts'] || $r['unclassified_lines'] ) {
				$out['parts_note'] = 'paid_longer_look_back';
			}
		}
		return $out;
	}

	private static function without_parts( array $r ): array {
		unset( $r['parts'], $r['undated'], $r['parts_note'], $r['paid_basis']['parts'], $r['paid_basis']['undated'], $r['paid_basis']['parts_note'] );
		return $r;
	}

	/**
	 * What was sold, from an old copy, because the billing system could not be read: marked with how far the copy reaches.
	 * Null when the copy could not count it either. The paid count is not made: it waits for the billing system. Never
	 * checked again later: the asker says how old it is.
	 */
	private static function stale_answer( string $verb, array $plan, int $upto ): ?array {
		try {
			$res = ZCC_FreshBooks::with_source( 'copy', static function () use ( $plan, $upto ) {
				return self::count_plan( [ 'also_paid' => false ] + $plan, ZCC_Invoice_Copy::day_at( $upto ) );
			} );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! $res['success'] || 'issued' !== $res['date_basis'] ) {
			return null;
		}
		$res['stale']          = true;
		$res['complete_up_to'] = $upto;
		if ( $plan['also_paid'] ) {
			$res['paid_waits'] = true;
		}
		ZCC_Copy_Check::note_answer( $verb, 'stale' );
		return self::stamp( $res, 'copy', '' );
	}

	/**
	 * May this person be given the whole company's count? `tier` is the registry's own stamp (ZDZ_Capabilities::invoke()
	 * overwrites whatever a caller sends); a caller without one has made its own check (ZCC_REST::can_access()).
	 */
	private static function may_count( int $uid, array $payload ): bool {
		$tier = (string) ( is_scalar( $payload['tier'] ?? null ) ? $payload['tier'] : '' );
		return in_array( $tier, [ '', 'admin' ], true )
			|| ( class_exists( 'ZDZ_Data_Permissions' ) && ZDZ_Data_Permissions::can( $uid, 'view_others_data' ) );
	}

	/** Is a payload's yes/no key a yes? */
	private static function yes( array $payload, string $k ): bool {
		return is_scalar( $payload[ $k ] ?? null ) && in_array( strtolower( trim( (string) $payload[ $k ] ) ), [ '1', 'true', 'yes' ], true );
	}

	/** What a payload asks for: { window, opts, issued, also_paid, parts }; or a whole answer with its `error`, when it asks for nothing countable. */
	private static function plan( array $payload ): array {
		$word = static function ( string $k ) use ( $payload ): string {
			return is_scalar( $payload[ $k ] ?? null ) ? strtolower( trim( (string) $payload[ $k ] ) ) : '';
		};
		$bad = self::bad_dates( $payload );
		if ( '' !== $bad ) {
			return [ 'error' => $bad ] + self::blank_count();
		}
		$out = [ 'window' => self::resolve_period( $payload ), 'opts' => [], 'issued' => 'issued' === $word( 'date_basis' ), 'also_paid' => self::yes( $payload, 'also_paid' ) ];
		$out['parts'] = self::clean_parts( $payload['parts'] ?? null, $out['window'] );
		if ( '' !== $word( 'kinds' ) ) {
			$kinds = ZCC_Installer_Pay::resolve_kinds( $word( 'kinds' ) );
			if ( $kinds['unknown'] ) {
				/* translators: %s: the words asked about */
				return [ 'period' => $out['window']['label'], 'error' => sprintf( __( 'Nothing in the catalog is called "%s", so nothing was counted.', 'zorderz' ), implode( ', ', $kinds['unknown'] ) ) ] + self::blank_count();
			}
			$out['opts']['item_ids'] = $kinds['item_ids'];
		}
		return $out;
	}

	/** The parts a payload names, each { from, to } inside the period; none when one of them is not, or there are too many. */
	private static function clean_parts( $parts, array $window ): array {
		$out = [];
		foreach ( is_array( $parts ) && count( $parts ) <= self::PARTS_MAX ? $parts : [] as $p ) {
			$from = is_array( $p ) && is_string( $p['from'] ?? null ) ? $p['from'] : '';
			$to   = is_array( $p ) && is_string( $p['to'] ?? null ) ? $p['to'] : '';
			if ( '' === $from || '' === $to || '' !== self::bad_dates( [ 'date_start' => $from, 'date_end' => $to ] ) || $from < $window['date_start'] || $to > $window['date_end'] ) {
				return [];
			}
			$out[] = [ 'from' => $from, 'to' => $to ];
		}
		return $out;
	}

	private static function blank_count(): array {
		return [ 'success' => false, 'period' => '', 'counts' => [], 'counts_v2' => [], 'units_total' => 0, 'job_count' => 0, 'unclassified_lines' => 0, 'unclassified_amount' => 0.0, 'denied' => false, 'message' => '', 'error' => '', 'source' => 'live', 'date_basis' => 'paid' ];
	}

	/** Count one window on one basis. */
	private static function one_count( array $window, array $opts ): array {
		$result = [ 'period' => $window['label'] ] + self::blank_count();
		try {
			$counted = ZCC_Installer_Pay::count_units( 'ALL', $window['date_start'], $window['date_end'], null, $opts );
		} catch ( \Throwable $e ) {
			error_log( 'ZCC bridge: a unit count stopped (' . get_class( $e ) . ')' );
			$result['error'] = __( 'The units could not be counted just now. Try again in a minute.', 'zorderz' );
			return $result;
		}
		if ( ! empty( $counted['errors'] ) ) {
			$result['error'] = __( 'The units could not be counted:', 'zorderz' ) . ' ' . implode( '; ', (array) $counted['errors'] );
			if ( ! empty( $counted['fetch_failed'] ) ) {
				$result['fetch_failed'] = true;
			}
			return $result;
		}

		$result['counts']              = array_map( [ 'ZCC_Classifier', 'units_number' ], $counted['counts'] ?? [] );
		$result['counts_v2']           = $counted['counts_v2'] ?? [];
		$result['units_total']         = ZCC_Classifier::units_number( $counted['units_total'] ?? array_sum( $result['counts'] ) );
		$result['job_count']           = (int) ( $counted['invoice_count'] ?? 0 );
		$result['unclassified_lines']  = (int) ( $counted['unclassified_lines'] ?? 0 );
		$result['unclassified_amount'] = round( (float) ( $counted['unclassified_amount'] ?? 0 ), 2 );
		$result['date_basis']          = 'issued' === ( $counted['date_basis'] ?? '' ) ? 'issued' : 'paid';   // as counted, never merely as asked
		$result['success']             = true;
		$many = static function ( $n ): int { return (int) ceil( abs( (float) $n ) ); };   // for the plural: 1.5 is "units"
		$said = [
			sprintf(
				'issued' === $result['date_basis']
					/* translators: 1: units ("3 units"), 2: jobs ("2 jobs"), 3: the period */
					? __( '%1$s across %2$s invoiced in %3$s.', 'zorderz' )
					/* translators: 1: units ("3 units"), 2: jobs ("2 jobs"), 3: the period */
					: __( '%1$s across %2$s in %3$s.', 'zorderz' ),
				/* translators: %s: a number */
				sprintf( _n( '%s unit', '%s units', $many( $result['units_total'] ), 'zorderz' ), ZCC_Classifier::units_text( $result['units_total'] ) ),
				/* translators: %s: a number */
				sprintf( _n( '%s job', '%s jobs', $result['job_count'], 'zorderz' ), (string) $result['job_count'] ),
				$window['label']
			),
		];
		// What the count left out, only when there was some: what came back, and lines that name an item and were read as money.
		$back = ZCC_Classifier::units_number( array_sum( (array) ( $counted['returned'] ?? [] ) ) );
		if ( $back > 0 ) {
			$result['returned'] = $back;
			/* translators: %s: a number */
			$said[] = sprintf( _n( '%s unit was taken back and is left out.', '%s units were taken back and are left out.', $many( $back ), 'zorderz' ), ZCC_Classifier::units_text( $back ) );
		}
		$more = ZCC_Classifier::units_number( array_sum( (array) ( $counted['returned_more'] ?? [] ) ) );
		if ( $more > 0 ) {
			$result['returned_more'] = $more;
			/* translators: %s: a number */
			$said[] = sprintf( _n( '%s unit was taken back on an invoice that did not sell it, so it is not subtracted.', '%s units were taken back on an invoice that did not sell them, so they are not subtracted.', $many( $more ), 'zorderz' ), ZCC_Classifier::units_text( $more ) );
		}
		if ( (int) ( $counted['booked_as_money'] ?? 0 ) > 0 ) {
			$result['booked_as_money'] = (int) $counted['booked_as_money'];
			/* translators: %s: a number */
			$said[] = sprintf( _n( '%s line names an item but reads as a fee, a tip or a refund, so it is not counted.', '%s lines name an item but read as a fee, a tip or a refund, so they are not counted.', $result['booked_as_money'], 'zorderz' ), (string) $result['booked_as_money'] );
		}
		if ( $result['unclassified_lines'] > 0 ) {
			/* translators: %s: a number */
			$said[] = sprintf( _n( '%s line needs a look and is not counted.', '%s lines need a look and are not counted.', $result['unclassified_lines'], 'zorderz' ), (string) $result['unclassified_lines'] );
		}
		$result['message'] = implode( ' ', $said );
		return $result;
	}

	/** The paid count as it stands beside a sold one: its own numbers, and whether they differ. */
	private static function paid_part( array $paid, array $sold ): array {
		if ( ! $paid['success'] ) {
			return [ 'success' => false, 'date_basis' => 'paid', 'error' => $paid['error'] ];
		}
		$out = [ 'success' => true ] + array_intersect_key( $paid, array_flip( self::INNER_KEYS ) );
		$out['differs'] = $out['counts'] != $sold['counts'] || $out['units_total'] !== $sold['units_total']; // the same items in another order do not differ
		return $out + array_intersect_key( $paid, [ 'parts' => 1, 'undated' => 1, 'parts_note' => 1 ] );
	}

	/** Where the answer came from; why, when it was read live. */
	private static function stamp( array $r, string $source, string $why ): array {
		$r['source'] = $source;
		if ( 'live' === $source ) {
			$r['source_why'] = $why;
		}
		return $r;
	}

	/* ==================================================================
	 * HELPERS
	 * ================================================================== */

	private static function resolve_requesting_uid( array $payload ): int {
		$session = (int) get_current_user_id();
		return $session > 0 ? $session : (int) ( $payload['requesting_user_id'] ?? 0 );
	}

	private static function resolve_is_kiosk( array $payload, int $uid ): bool {
		if ( ! empty( $payload['is_kiosk'] ) ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) ) {
			return (bool) ZDZ_Hierarchy::is_kiosk( $uid );
		}
		return false;
	}

	/**
	 * What to ask when a name is nobody's for sure. A commission is never worked out for a guess: the names it could be are
	 * offered, to somebody who may ask about other people.
	 */
	private static function who_is_meant( string $typed, array $near, bool $may_know ): string {
		if ( '' === $typed ) {
			return __( 'Whose commission should I calculate?', 'zorderz' );
		}
		if ( ! $near || ! $may_know ) {
			/* translators: %s: a name as somebody typed it */
			return sprintf( __( 'I couldn’t match "%s" to anybody with a compensation plan. Say their full name.', 'zorderz' ), $typed );
		}
		if ( 1 === count( $near ) ) {
			/* translators: 1: a name as somebody typed it, 2: a person */
			return sprintf( __( 'Nobody is called "%1$s" here. Did you mean %2$s?', 'zorderz' ), $typed, $near[0] );
		}
		/* translators: 1: a name as somebody typed it, 2: names of people */
		return sprintf( __( 'More than one person could be "%1$s": %2$s. Who do you mean?', 'zorderz' ), $typed, implode( ', ', $near ) );
	}

	/** Names offered for one that was mistyped or misheard. */
	const NEAR = 5;

	/** The people a mistyped name could mean: each of its words sounds like, or begins, a word of theirs. Names, in the roster's order. */
	private static function near( string $typed, array $people ): array {
		$words = static function ( string $s ): array {
			return array_values( array_filter( (array) preg_split( '/[^\p{L}\p{N}\']+/u', mb_strtolower( $s ) ), 'strlen' ) );
		};
		$asked = $words( $typed );
		$out   = [];
		foreach ( $asked && class_exists( 'ZDZ_Name_Match' ) ? $people : [] as $p ) {
			$name = trim( (string) ( $p['name'] ?? '' ) );
			$own  = $words( $name );
			$hits = 0;
			foreach ( $asked as $a ) {
				foreach ( $own as $i => $o ) {
					$short = min( mb_strlen( $a ), mb_strlen( $o ) );
					if ( $a === $o || ( $short >= 3 && ZDZ_Name_Match::sounds_like( $a, $o ) ) || ( count( $asked ) > 1 && $hits && 1 === $short && mb_substr( $a, 0, 1 ) === mb_substr( $o, 0, 1 ) ) ) {
						unset( $own[ $i ] );
						$hits++;
						break;
					}
				}
			}
			if ( count( $asked ) === $hits && ! empty( ZDZ_Compensation::get_plan( (int) ( $p['id'] ?? 0 ) )['configured'] ) ) {
				$out[] = $name;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, self::NEAR );
	}

	/** Map a name / code / "me" to a party id + display name via the roster + Compensation; `near`: names it could be, when it is nobody's for sure. */
	private static function resolve_subject( string $raw, int $requesting_uid ): array {
		$raw = trim( (string) preg_replace( '/[\'’]s$/u', '', trim( $raw ) ) );   // "Jordan's"
		if ( $raw === '' || in_array( strtolower( $raw ), [ 'me', 'self', 'my' ], true ) ) {
			$u = get_userdata( $requesting_uid );
			return [ 'party_id' => $requesting_uid, 'display_name' => $u ? $u->display_name : '' ];
		}
		// A user id ("Open in Commission" sends one).
		if ( ctype_digit( $raw ) && (int) $raw > 0 ) {
			$u = get_userdata( (int) $raw );
			return $u ? [ 'party_id' => (int) $raw, 'display_name' => (string) ( $u->display_name ?? '' ) ] : [ 'party_id' => 0, 'display_name' => '' ];
		}
		// A short code?
		if ( class_exists( 'ZDZ_Compensation' ) && ZDZ_Compensation::is_code( $raw ) ) {
			$plan = ZDZ_Compensation::plan_by_code( $raw );
			if ( $plan ) {
				return [ 'party_id' => (int) $plan['party_id'], 'display_name' => (string) $plan['display_name'] ];
			}
		}
		// A display name via the party roster: an exact name wins; otherwise exactly one
		// partial match. Two or more partial matches are never guessed between.
		if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			$needle  = strtolower( $raw );
			$partial = [];
			$people  = (array) ZDZ_Party::selectable_people();
			foreach ( $people as $p ) {
				$name = strtolower( trim( (string) ( $p['name'] ?? '' ) ) );
				if ( '' === $name ) {
					continue;
				}
				if ( $name === $needle ) {
					return [ 'party_id' => (int) ( $p['id'] ?? 0 ), 'display_name' => (string) ( $p['name'] ?? '' ) ];
				}
				if ( strpos( $name, $needle ) !== false ) {
					$partial[] = $p;
				}
			}
			if ( 1 === count( $partial ) ) {
				return [ 'party_id' => (int) ( $partial[0]['id'] ?? 0 ), 'display_name' => (string) ( $partial[0]['name'] ?? '' ) ];
			}
			$names = array_column( array_filter( $partial, static function ( $p ) { return ! empty( ZDZ_Compensation::get_plan( (int) ( $p['id'] ?? 0 ) )['configured'] ); } ), 'name' );
			return [ 'party_id' => 0, 'display_name' => '', 'near' => $names ? array_slice( $names, 0, self::NEAR ) : self::near( $raw, $people ) ];
		}
		return [ 'party_id' => 0, 'display_name' => '' ];
	}

	/** Tier gate via ZDZ_Data_Permissions. Own vs others; plus run permission. */
	private static function authorize( int $uid, bool $is_self ): array {
		if ( ! class_exists( 'ZDZ_Data_Permissions' ) ) {
			$ok = user_can( $uid, 'manage_options' ) && ( $is_self || ! ( class_exists( 'ZCC_Visibility' ) && ZCC_Visibility::emulating() ) );
			return [ 'allowed' => $ok, 'message' => 'Not permitted.' ];
		}
		if ( ! ZDZ_Data_Permissions::can( $uid, 'run_commission_calculation' ) ) {
			return [ 'allowed' => false, 'message' => "You don't have permission to run commission calculations." ];
		}
		if ( ! $is_self && class_exists( 'ZCC_Visibility' ) && ZCC_Visibility::emulating() ) {
			return [ 'allowed' => false, 'message' => "Another rep's commission isn't shown while you preview the app as another role." ];
		}
		$perm = $is_self ? 'view_own_commission' : 'view_others_commissions';
		if ( ! ZDZ_Data_Permissions::can( $uid, $perm ) ) {
			return [ 'allowed' => false, 'message' => $is_self ? "You don't have access to your commission details." : "You don't have access to another rep's commission details." ];
		}
		return [ 'allowed' => true, 'message' => '' ];
	}

	/** '' when the payload names two real days in order, a period ZCC_Period can read, or neither; else why not, for the person asking. */
	private static function bad_dates( array $payload ): string {
		$days = [];
		foreach ( [ 'date_start', 'date_end' ] as $k ) {
			$v = $payload[ $k ] ?? '';
			$v = is_scalar( $v ) ? trim( (string) $v ) : '?';
			if ( '' !== $v ) {
				$days[] = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : '';
			}
		}
		if ( $days && ( 2 !== count( $days ) || in_array( '', $days, true ) || $days[0] > $days[1] ) ) {
			return __( 'The dates must be two days written YYYY-MM-DD, the first one no later than the second.', 'zorderz' );
		}
		$p = is_scalar( $payload['period'] ?? '' ) ? trim( (string) ( $payload['period'] ?? '' ) ) : '?';
		if ( $days || '' === $p || null !== ZCC_Period::read( $p, current_time( 'Y-m-d' ) ) ) {
			return '';
		}
		return preg_match( '/^\d{4}-(\d{2})$/D', $p, $m ) && ( (int) $m[1] < 1 || (int) $m[1] > 12 ) ? __( 'That month does not exist.', 'zorderz' ) : ZCC_Period::refusal( $p );
	}

	/** The days a payload asks for, once bad_dates() found nothing: { date_start, date_end, label }. Without a period, this month. */
	private static function resolve_period( array $payload ): array {
		if ( ! empty( $payload['date_start'] ) && ! empty( $payload['date_end'] ) ) {
			$from = trim( (string) $payload['date_start'] );
			$to   = trim( (string) $payload['date_end'] );
			return [ 'date_start' => $from, 'date_end' => $to, 'label' => ZCC_Period::span( $from, $to ) ];
		}
		$said = trim( (string) ( $payload['period'] ?? '' ) );
		return ZCC_Period::read( '' !== $said ? $said : 'this_month', current_time( 'Y-m-d' ) );
	}

	/**
	 * What stands behind a figure, for the card on the home screen and the chat. The card draws `jobs` (the largest commission
	 * first) with `job_count`, `rate`, `net`, `invoice_count`, and `product_split`; net and product_split name what is left
	 * after costs, so they are there only for whoever may see costs.
	 */
	private static function build_breakdown( array $calc, bool $costs, string $rate ): array {
		$rows    = [];
		$jobs    = [];
		$product = [];
		foreach ( (array) ( $calc['invoices'] ?? [] ) as $inv ) {
			$rows[] = [
				'invoice_number'    => $inv['invoice_number'] ?? '',
				'customer_name'     => $inv['customer_name'] ?? '',
				'date'              => $inv['date_completed'] ?? '',
				'gross_billed'      => (float) ( $inv['gross_billed'] ?? 0 ),
				'commission_amount' => (float) ( $inv['commission_amount'] ?? 0 ),
			] + ( isset( $inv['ledger_status'] ) ? [ 'ledger_status' => (string) $inv['ledger_status'] ] : [] );
			$jobs[] = [ 'number' => (string) ( $inv['invoice_number'] ?? '' ), 'customer' => (string) ( $inv['customer_name'] ?? '' ), 'date' => (string) ( $inv['date_completed'] ?? '' ), 'commission' => round( (float) ( $inv['commission_amount'] ?? 0 ), 2 ) ];
			foreach ( $costs ? (array) ( $inv['lines'] ?? [] ) : [] as $l ) {
				if ( ! empty( $l['commissionable'] ) ) {
					$label             = self::product_label( (array) $l );
					$product[ $label ] = ( $product[ $label ] ?? 0 ) + (float) ( $l['net'] ?? $l['amount'] ?? 0 );
				}
			}
		}
		usort( $jobs, static function ( $a, $b ) { return $b['commission'] <=> $a['commission']; } );
		arsort( $product );
		$split = [];
		foreach ( $product as $label => $net ) {
			if ( abs( $net ) >= 0.005 ) {
				$split[] = [ 'label' => (string) $label, 'net' => round( $net, 2 ) ];
			}
		}
		$sum = (array) ( $calc['summary'] ?? [] );
		return [ 'invoices' => $rows, 'summary' => $sum, 'jobs' => $jobs, 'job_count' => count( $jobs ), 'rate' => $rate, 'invoice_count' => (int) ( $sum['invoice_count'] ?? count( $rows ) ) ]
			+ ( $costs ? [ 'net' => round( (float) ( $sum['net_commissionable'] ?? 0 ), 2 ), 'product_split' => $split ] : [] );
	}

	/** What a line sold, by the catalog's kinds (subtypes), else by the item's name. */
	private static function product_label( array $line ): string {
		$kind = trim( (string) ( $line['subtype'] ?? '' ) );
		if ( '' !== $kind ) {
			return ucfirst( str_replace( [ '_', '-' ], ' ', $kind ) );
		}
		$item = zcc_item_get( (string) ( $line['item_id'] ?? '' ) );
		return is_array( $item ) ? (string) ( $item['display_name'] ?? $item['name'] ?? $line['item_id'] ) : __( 'Other', 'zorderz' );
	}

	private static function money( $n ): string {
		$sign = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency_sign', '$' ) : '$';
		return $sign . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( (float) $n, 2 ) : number_format( (float) $n, 2 ) );
	}

	/* ── Format specs the orchestrator/bot reads to learn the verbs ── */

	const PERIOD_WORDS = 'string: "2026-05", "May 2026", "this month", "last month", "Q3", "last quarter", "this year", "last year", "2025", or month, quarter, or year to date ("ytd")';

	public static function get_format_spec(): array {
		return [
			'marker'      => ( defined( 'ZCC_CALC_MARKER' ) ? ZCC_CALC_MARKER : '[ZCC_CALC]' ) . '{json}[/ZCC_CALC]',
			'deprecated'  => [],
			'payload'     => [ 'subject' => 'string: a name, a code, or "me"', 'period' => self::PERIOD_WORDS, 'status' => 'string, optional: "paid,partial" (the default, what pay goes by) | "paid" | "partial" | "sent" (not paid yet: earns nothing) | "all"' ],
			'side_effect' => false,
			'kiosk'       => false,
			'notes'       => 'Read-only. A period nobody can read is answered with an error, never with another period. Hard-refuses on the shared device. Own vs others is tier-gated; the amount is omitted when the tier does not permit it.',
		];
	}

	public static function get_capability_descriptor(): array {
		return [ 'id' => 'commission.calc', 'label' => __( 'Commission calculation', 'zorderz' ), 'read_only' => true, 'kiosk_forbidden' => true, 'format' => self::get_format_spec() ];
	}

	public static function get_units_format_spec(): array {
		return [
			'marker'      => '[ZCC_UNITS]{json}[/ZCC_UNITS]',
			'deprecated'  => [],
			'payload'     => [
				'period'     => self::PERIOD_WORDS,
				'date_start' => 'string, optional: YYYY-MM-DD, with date_end, instead of a period',
				'date_end'   => 'string, optional: YYYY-MM-DD',
				'kinds'      => 'string, optional: a comma list of catalog item ids or subtypes, or "all" for every countable item; without it, the items that earn a piece rate',
				'date_basis' => 'string, optional: "paid" (the default: paid and part-paid invoices by the day they were paid) or "issued" (every invoice dated in the period except drafts: what was sold)',
				'also_paid'  => 'bool, optional: with "issued", the paid count too, as paid_basis',
				'parts'      => 'list, optional: { from, to } as YYYY-MM-DD inside the period, at most 120: the same count for each (months, say), without reading anything again',
			],
			'returns'     => [
				'counts'     => 'item id => units (a whole number, or a fraction to two decimals), with units_total and job_count, the invoices a unit was counted on',
				'returned'   => 'only when some came back: how many were taken off (returned_more: came back on an invoice that did not sell them, not taken off)',
				'booked_as_money' => 'only when there are some: lines that name an item but read as a fee, a tip or a refund, and are not counted',
				'date_basis' => 'the basis the count really used; word the answer from this one',
				'paid_basis' => 'with "issued" and also_paid: the paid count, and differs when it is not the same',
				'parts'      => 'only when asked for, in the same order, each with from, to and the count\'s own fields; undated beside it: paid invoices with no date to go by, in no part; parts_note "paid_longer_look_back" beside paid parts when one of them holds an invoice paid so late that the same span asked for by itself would not find it. paid_basis has its own',
				'source'     => '"copy" (the site\'s own copy of the invoices) or "live"; when live, source_why',
				'error'      => 'not empty when nothing was counted: say so, never 0',
			],
			'side_effect' => false,
			'kiosk'       => false,
			'notes'       => 'Read-only company-wide unit tally, item-keyed (item_keyed_v2).',
		];
	}

	public static function get_units_capability_descriptor(): array {
		return [
			'id'              => 'commission.units',
			'label'           => __( 'Sales unit tally', 'zorderz' ),
			'provider'        => 'commission-calculator',
			'summary'         => 'How many of each catalog item the whole company sold, or was paid for, in a period.',
			'min_tier'        => 'staff',   // and, below the administrators, only with the right to see others' data (may_count())
			'read_only'       => true,
			'kiosk_forbidden' => true,
			'format'          => self::get_units_format_spec(),
		];
	}
}
