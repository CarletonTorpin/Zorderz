<?php
/**
 * ZCC_Calc_Engine: the commission arithmetic, all of it.
 *
 * No Ai and nothing random: the same invoices and the same plan give the same
 * figure, to the smallest unit of the currency.
 *
 * What it reads, and where from:
 *   - the plan (structure, rate, tiers, what it earns on, split policy) from
 *     ZDZ_Compensation::get_plan();
 *   - line classification from ZCC_Classifier (Item Engine + ledger kinds);
 *   - COGS from ZCC_Cost_Book (Item Engine);
 *   - product-minimum rules from ZDZ_Compensation::product_minimums();
 *   - the payability gate + attribution contract from ZDZ_Compensation.
 *
 * SAFETY: an UNCONFIGURED plan is never paid at a default rate — it computes $0
 * and raises a loud disposition. A ledger-kind line (refund, fee, …) is booked
 * non-commissionable per its flags. An unresolvable share on a shared job pays
 * zero-and-flags. A locked (finalized) row is never recomputed or rewritten: its
 * month is closed, and an invoice locked under another month is left out of
 * this one (a partly paid invoice can show in two months; it is paid once).
 * A location line and a line billed $0 carry no cost. A line of an item marked not
 * commissionable is listed and earns nothing: neither its price nor a cost is counted.
 * Whether a line sold new goods, how many, and what it holds on top, is read by the price as well from the month the
 * business names (ZCC_Goods). The day an invoice was paid says which costs of the cost book count for it.
 *
 * AN INVOICE PAID IN PART earns what the business chose (ZDZ_Compensation::PART_PAID):
 * all of its commission at once, the share that was paid, or nothing until it is paid.
 * With the share, what is paid after a month was locked follows as a line of its own in
 * a month that is still open. Each row of the ledger says from which share of the
 * invoice to which it goes (ZCC_Ledger), and the amount of a row is the commission of
 * the whole invoice up to the one, less the commission up to the other, each rounded:
 * so the rows of an invoice come to its commission, to the cent, whatever the shares.
 *
 * A SALE WITH SOMETHING IN QUESTION IS HELD (ZCC_Held): it is worked out, and then left out of the figure, the tiers, and the
 * ledger until the question is gone or a person has decided. A flag that is such a question carries its word in `ask`.
 *
 * The caller passes only the invoices attributed to this party
 * (ZCC_Attribution::partition); this engine does not decide who sold what. A month at
 * a time: a longer period is asked of ZCC_Statement, which puts the months together.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zcc-reading.php';     // the business's words
require_once __DIR__ . '/class-zcc-line-size.php';   // the size a line says
require_once __DIR__ . '/class-zcc-goods.php';       // new goods, or work on goods that are there
require_once __DIR__ . '/class-zcc-material-cost.php';
require_once __DIR__ . '/class-zcc-split.php';
require_once __DIR__ . '/class-zcc-ledger.php';
require_once __DIR__ . '/class-zcc-month-lock.php';
require_once __DIR__ . '/class-zcc-held.php';        // sales that wait for a person
require_once __DIR__ . '/class-zcc-shared-code.php'; // codes that are, or were, those of two people

class ZCC_Calc_Engine {

	/** Up to this part of what else sells an item, a line read as a fee or a tip that names it is as small as one. */
	const A_FEE = 0.2;

	/**
	 * A what-if run (ZCC_Material_Cost::report_row) must not touch the ledger: no locked
	 * rows read (so the comparison covers the whole month), no draft rows written, and no sale held.
	 */
	public static $no_ledger = false;

	/**
	 * Calculate one month's commission for one party.
	 *
	 * @param array  $invoices   Normalised invoices attributed to the party: all of the month, because tiers run through it.
	 * @param string $period_key The month, "YYYY-MM"; '' is this one.
	 * @return array { invoices, summary, plan, flags, ledger_stats, period_key, waiting, held, refused }
	 *   waiting: part-paid invoices that earn nothing until they are paid in full: rows of { invoice_id, invoice_number }
	 *   held:    sales with something in question, which are in none of the figures: rows of { invoice_id, invoice_number,
	 *            customer_name, date, billed, commission: as it was worked out, questions: flags, asked, part: a month
	 *            has locked an earlier part of it } (ZCC_Held)
	 *   refused: sales that somebody decided to pay this person nothing on: the same rows without the last four
	 */
	public static function calculate( array $invoices, int $party_id, string $period_key = '' ): array {
		$plan  = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::get_plan( $party_id ) : [ 'configured' => false ];
		$flags = [];

		if ( empty( $plan['configured'] ) ) {
			// Nothing silent: surface the missing plan, pay nothing.
			ZCC_Audit::log( 'unconfigured_plan', [ 'party_id' => $party_id ] );
		}
		$gap = class_exists( 'ZDZ_Compensation' ) && method_exists( 'ZDZ_Compensation', 'plan_gap' ) ? ZDZ_Compensation::plan_gap( $plan ) : '';
		if ( '' !== $gap ) {
			$flags[] = [ 'reason' => $gap, 'severity' => 'warning' ];
		}

		if ( $period_key === '' ) {
			$period_key = current_time( 'Y-m' ); // WP timezone
		}

		usort( $invoices, function ( $a, $b ) {
			return strcmp( $a['date_completed'] ?? '', $b['date_completed'] ?? '' );
		} );

		$use_ledger    = class_exists( 'ZCC_Ledger' ) && ! self::$no_ledger;
		$processed     = [];
		$waiting       = [];
		$on_hold       = [];
		$refused       = [];
		$running_total = 0.0;
		$ledger_stats  = [ 'inserted' => 0, 'updated' => 0, 'locked' => 0, 'skipped' => 0, 'locked_elsewhere' => 0 ];
		$by_id         = [];
		foreach ( $invoices as $i ) {
			$by_id[ (int) ( $i['invoice_id'] ?? 0 ) ] = $i;
		}
		unset( $by_id[0] );

		// What was locked before, of the invoices asked about: how much of each, and in which months.
		$locked = [];
		foreach ( $use_ledger ? ZCC_Ledger::parts_for_invoices( $party_id, array_keys( $by_id ) ) : [] as $iid => $rows ) {
			$rows = array_values( array_filter( $rows, static function ( $r ) { return 'finalized' === $r['status']; } ) );
			if ( $rows ) {
				$locked[ $iid ] = [ 'upto' => max( array_column( $rows, 'share_to' ) ), 'months' => array_column( $rows, 'period_key' ), 'parts' => count( $rows ) ];
			}
		}

		if ( $use_ledger ) {
			ZCC_Shared_Code::note();
		}
		$held = $use_ledger ? ZCC_Ledger::locked_shares( array_keys( $by_id ) ) : [];   // whose month holds which of them, and who shared it then

		// Finalized rows contribute to the tiered running total at their locked value.
		foreach ( $use_ledger ? ZCC_Ledger::get_period( $party_id, $period_key ) : [] as $le ) {
			if ( ( $le['status'] ?? '' ) !== 'finalized' ) {
				continue;
			}
			$running_total += ( isset( $le['net_attributed'] ) && $le['net_attributed'] !== null && $le['net_attributed'] !== '' )
				? (float) $le['net_attributed'] : (float) $le['net_commissionable'];
			// A locked row is never changed. If today's cost rules would cost it differently,
			// it is listed for a person to look at, with the old and the new figure.
			if ( class_exists( 'ZCC_Cost_Recheck' ) ) {
				$recheck = ZCC_Cost_Recheck::flag_for_entry( $le );
				if ( $recheck ) {
					$flags[] = $recheck;
				}
			}
			$now         = $by_id[ (int) $le['invoice_id'] ] ?? [];   // when it was paid and what is owed on it are today's facts, no figures of the row
			$processed[] = [
				'invoice_number'    => $le['invoice_number'],
				'invoice_id'        => (int) $le['invoice_id'],
				'customer_name'     => $le['customer_name'],
				'location'          => (string) ( $now['location'] ?? '' ),
				'date_completed'    => $le['date_completed'],
				'date_paid'         => (string) ( $now['date_paid'] ?? '' ),
				'payment_status'    => $now ? self::resolve_pay_status( $now ) : '',
				'outstanding'       => $now ? (float) ( $now['outstanding'] ?? 0 ) : null,
				'lines'             => json_decode( $le['detail_json'] ?? '[]', true ) ?: [],
				'gross_billed'      => (float) $le['gross_billed'],
				'total_cogs'        => (float) $le['total_cogs'],
				'net_commissionable'=> (float) $le['net_commissionable'],
				'commission_amount' => (float) $le['commission_amount'],
				'share_from'        => (float) ( $le['share_from'] ?? 0 ),
				'share_to'          => (float) ( $le['share_to'] ?? 1 ),
				'part_no'           => (int) ( $le['part_no'] ?? 0 ),
				'ledger_status'     => 'finalized',
			] + ZCC_Split::of_row( $le, (array) ( $now['salesperson_codes'] ?? [] ) );
		}

		foreach ( $invoices as $inv ) {
			$inv_id = (int) ( $inv['invoice_id'] ?? 0 );
			$number = $inv['invoice_number'] ?? '';
			$was    = $locked[ $inv_id ] ?? null;
			$here   = $was && in_array( $period_key, $was['months'], true );
			// Payability re-checked at fetch; belt-and-suspenders here too.
			$pays   = self::is_payable_status( $inv );
			$upto   = $pays ? self::earned_share( $inv ) : 0.0;
			$from   = $was ? (float) $was['upto'] : 0.0;
			if ( null === $upto ) {
				$flags[] = [ 'invoice' => $number, 'description' => __( 'Part-paid', 'zorderz' ), 'amount' => 0, 'reason' => __( 'The billing system calls this invoice part-paid and does not say how much is still owed, so its share cannot be worked out. It earns nothing until it does.', 'zorderz' ), 'severity' => 'warning' ];
				$upto    = 0.0;
			}
			$people = array_map( 'intval', (array) ( $inv['attribution']['people'] ?? [] ) );
			sort( $people );
			$then   = $held[ $inv_id ][ $party_id ]['with'] ?? [];
			$other  = $then && $people && $then !== $people;   // locked for them when other people shared it
			if ( $was && $upto <= $from ) {
				if ( $other ) {
					$flags[] = [ 'invoice' => $number, 'description' => __( 'Locked with other shares', 'zorderz' ), 'amount' => 0, 'reason' => sprintf( /* translators: %s: an amount */ __( 'The invoice names other people now than when it was locked for this person at %s, so their share would be another one today. What was locked stands; a person decides whether anything has to be settled.', 'zorderz' ), self::money_text( $held[ $inv_id ][ $party_id ]['sum'] ) ), 'severity' => 'warning' ];
				}
				if ( $here ) {
					$ledger_stats['locked']++;
				} else {   // paid, or given out, in another month: left out of this one
					$ledger_stats['locked_elsewhere']++;
					$flags[] = [ 'invoice' => $number, 'description' => __( 'Locked in another month', 'zorderz' ), 'amount' => 0, 'reason' => sprintf( /* translators: %s: a month */ __( 'This invoice is already locked in %s and is left out here, so it is paid once.', 'zorderz' ), ZCC_Month_Lock::month_name( max( $was['months'] ) ) ), 'severity' => 'info' ];
				}
				if ( $pays && $from < 1 && $upto > 0 && $upto < $from - 0.0005 ) {
					$flags[] = [ 'invoice' => $number, 'description' => __( 'Part-paid', 'zorderz' ), 'amount' => 0, 'reason' => __( 'Less of this invoice is paid now than when a month was locked with it (a payment taken back?). What was locked stands; a person decides whether anything has to be settled.', 'zorderz' ), 'severity' => 'warning' ];
				}
				continue;
			}
			if ( ! $pays ) {
				continue;
			}
			if ( $upto <= 0 ) {
				$waiting[] = [ 'invoice_id' => $inv_id, 'invoice_number' => $number ];
				continue;
			}
			if ( $was ) {
				$home = self::home_month( $inv, $party_id, max( $was['months'] ) );
				if ( $home !== $period_key ) {
					$ledger_stats[ $here ? 'locked' : 'locked_elsewhere' ]++;
					$flags[] = [ 'invoice' => $number, 'description' => __( 'Paid in parts', 'zorderz' ), 'amount' => 0, 'reason' => sprintf( /* translators: 1: a month, 2: a month */ __( 'A part of this invoice is locked in %1$s. What was paid since then is a line of its own in %2$s.', 'zorderz' ), ZCC_Month_Lock::month_name( max( $was['months'] ) ), ZCC_Month_Lock::month_name( $home ) ), 'severity' => 'info' ];
					continue;
				}
			}
			$result = self::process_invoice( $inv, $plan, $running_total, $party_id, $from, $upto );
			if ( $use_ledger && $inv_id ) {
				$whose           = self::whose( $inv, $party_id, $held[ $inv_id ] ?? [], $was && $other ? $then : [] );
				$result['flags'] = array_merge( $result['flags'], array_values( array_filter( $whose, static function ( $f ) { return empty( $f['ask'] ); } ) ) );   // only worth knowing
				$asks            = ZCC_Held::questions( $result, $plan, array_values( array_filter( $whose, static function ( $f ) { return ! empty( $f['ask'] ); } ) ) );
				$stand           = $asks || ZCC_Held::moves( $result, $plan ) ? ZCC_Held::stands( ZCC_Held::key( $party_id, $inv_id ), $asks, $number ) : [ 'questions' => [] ];
				if ( $stand['questions'] && 'pay' !== ( $stand['said']['say'] ?? '' ) ) {
					ZCC_Ledger::drop_draft( $party_id, $inv_id );   // one from before it was in question
					$row = [
						'invoice_id'     => $inv_id,
						'invoice_number' => $number,
						'customer_name'  => (string) ( $inv['customer_name'] ?? '' ),
						'date'           => ZCC_FreshBooks::day_of( $inv, 'paid' ),
						'payment_status' => self::resolve_pay_status( $inv ),
						'billed'         => (float) $result['gross_billed'],
					];
					if ( null === $stand['said'] ) {
						$on_hold[] = $row + [
							'commission' => (float) $result['commission_amount'],
							'questions'  => $stand['questions'],
							'asked'      => $stand['asked'],
							'part'       => (bool) $was,
							'shared'     => count( $people ) > 1,
							'codes'      => array_merge( (array) ( $inv['attribution']['codes'] ?? [] ), (array) ( $inv['attribution']['unresolved_codes'] ?? [] ) ),
							'by_tiers'   => 'tiered' === ( $plan['structure'] ?? '' ) && empty( $result['product_minimum'] ) && ( ! $result['is_shared'] || ! empty( $result['split']['target']['by_tiers'] ) ) ? (float) $result['net_attributed'] : null,
						];
					} else {
						$refused[] = $row;
						$flags[]   = ZCC_Held::left_out( $number, $stand['said'] );
					}
					continue;
				}
				if ( $stand['questions'] ) {
					$more            = array_filter( $stand['questions'], static function ( $a ) use ( $result ) { return ! in_array( $a, $result['flags'], true ); } );
					$result['flags'] = ZCC_Held::settled( array_merge( array_values( $more ), $result['flags'] ), $stand['questions'], $stand['said'] );
				}
			}
			$result['part_no']       = $was ? $was['parts'] : 0;
			$result['locked_before'] = $was ? array_values( array_unique( $was['months'] ) ) : [];
			$result['ledger_status'] = 'draft';
			$processed[]             = $result;
			$running_total          += $result['net_attributed'] ?? $result['net_commissionable'];
			if ( ! empty( $result['flags'] ) ) {
				$flags = array_merge( $flags, $result['flags'] );
			}
			if ( $use_ledger && $inv_id ) {
				$action = ZCC_Ledger::upsert_entry( $party_id, $period_key, $result );
				if ( isset( $ledger_stats[ $action ] ) ) {
					$ledger_stats[ $action ]++;
				}
			}
		}

		usort( $processed, function ( $a, $b ) {
			return strcmp( $a['date_completed'] ?? '', $b['date_completed'] ?? '' );
		} );
		foreach ( $on_hold as $i => $h ) {   // by tiers, what the month's figure grows by when this sale comes into it
			if ( null !== $h['by_tiers'] ) {
				$on_hold[ $i ]['commission'] = self::apply_tiered( $h['by_tiers'], $plan, $running_total );
			}
		}

		return [
			'invoices'     => $processed,
			'summary'      => self::build_summary( $processed, $plan ),
			'plan'         => $plan,
			'flags'        => $flags,
			'ledger_stats' => $ledger_stats,
			'period_key'   => $period_key,
			'waiting'      => $waiting,
			'held'         => $on_hold,
			'refused'      => $refused,
		];
	}

	/**
	 * What is not clear about whose sale it is, as flags; one without `ask` is only worth knowing.
	 *
	 * @param array $locked Whom a month locked it for: one invoice of ZCC_Ledger::locked_shares().
	 * @param int[] $then   Who shared it when a part of it was locked for this person, if that is not who shares it now.
	 */
	private static function whose( array $inv, int $party_id, array $locked, array $then ): array {
		$out    = [];
		$row    = [ 'invoice' => (string) ( $inv['invoice_number'] ?? '' ), 'amount' => 0, 'severity' => 'warning' ];
		$people = array_map( 'intval', (array) ( $inv['attribution']['people'] ?? [] ) );
		$names = static function ( array $ids, array $sums = [] ): string {
			$of = array_map( static function ( $uid ) use ( $sums ) {
				$name = (string) ( ZDZ_Compensation::get_plan( (int) $uid )['display_name'] ?? '' );
				return ( (string) $uid !== $name ? $name : __( 'somebody who has left', 'zorderz' ) ) . ( isset( $sums[ $uid ] ) ? ' (' . self::money_text( $sums[ $uid ] ) . ')' : '' );
			}, $ids );
			return implode( ', ', array_filter( $of, 'strlen' ) ) ?: __( 'somebody else', 'zorderz' );
		};
		$q = ZCC_Held::locked_question( $locked, $party_id, $people );
		if ( $q ) {
			$out[] = $row + [
				'ask'         => $q['ask'],
				'who'         => $q['who'],
				'description' => __( 'Locked for somebody else', 'zorderz' ),
				/* translators: %s: a person and an amount, or several */
				'reason'      => sprintf( __( 'A month is locked with this sale for %s, and now it counts for somebody else, or for other shares. Nobody else is paid on it until an administrator decides whose sale it is.', 'zorderz' ), $names( $q['others'], array_column( array_map( static function ( $uid, $l ) { return [ $uid, $l['sum'] ]; }, array_keys( $locked ), $locked ), 1, 0 ) ) ),
			];
		}
		if ( $then ) {
			$out[] = $row + [
				'ask'         => 'locked_otherwise',
				'who'         => implode( '+', $then ) . '>' . implode( '+', $people ),
				'description' => __( 'Locked with other shares', 'zorderz' ),
				/* translators: %s: an amount */
				'reason'      => sprintf( __( 'A part of this sale is locked for this person at %s, when the invoice named other people. What was paid since goes by the shares of today, so the two together can be too much or too little.', 'zorderz' ), self::money_text( $locked[ $party_id ]['sum'] ?? 0.0 ) ),
			];
		}
		$source = (string) ( $inv['attribution']['source'] ?? '' );
		$given  = ZCC_Attribution::given( (int) ( $inv['invoice_id'] ?? 0 ) );
		$settle = count( $people ) > 1 ? __( 'Write the code of everybody who shared it on the invoice.', 'zorderz' ) : __( 'Say whose sale it is under Settings, Commission, Review.', 'zorderz' );
		if ( 'document_code' !== $source && ! ( 'override' === $source && $given['by_code'] ) ) {
			return $out;   // a person, or a record of who sold it, says whose it is
		}
		if ( 'document_code' === $source && '' !== $given['code'] && [ $given['user_id'] ] !== $people ) {
			$out[] = $row + [
				'ask'         => 'given_to_other',
				'who'         => $given['user_id'] > 0 ? (string) $given['user_id'] : $given['code'],
				'description' => __( 'Given to somebody else', 'zorderz' ),
				/* translators: %s: a person, or a salesperson code */
				'reason'      => sprintf( __( 'An administrator gave this sale to %s by hand, and the invoice does not say the same now.', 'zorderz' ), $given['user_id'] > 0 ? $names( [ $given['user_id'] ] ) : $given['code'] ) . ' ' . $settle,
			];
		}
		$left = array_values( array_diff( array_map( 'intval', (array) ( $inv['attribution']['recorded'] ?? [] ) ), $people ) );
		if ( $left ) {
			sort( $left );
			$out[] = $row + [
				'ask'         => 'records_differ',
				'who'         => implode( ',', $left ),
				'description' => __( 'Recorded for somebody else too', 'zorderz' ),
				/* translators: %s: a person, or several */
				'reason'      => sprintf( __( 'Who sold it is recorded elsewhere, and that names %s as well. The invoice does not, so who gets which share is not known. Write everybody’s code on the invoice, or put the record right.', 'zorderz' ), $names( $left ) ),
			];
		}
		$known = array_map( [ 'ZDZ_Compensation', 'code_key' ], 'override' === $source ? [ $given['code'] ] : (array) ( $inv['attribution']['codes'] ?? [] ) );
		foreach ( $known as $code ) {
			$also = $party_id === (int) ( ZDZ_Compensation::plan_by_code( $code )['party_id'] ?? 0 ) ? ZCC_Shared_Code::others( $code, $party_id, substr( (string) ( $inv['date_completed'] ?? '' ), 0, 10 ) ) : [];
			if ( $also ) {
				$out[] = $row + [
					'ask'         => 'code_of_two',
					'who'         => $code . ':' . implode( ',', $also ),
					'description' => __( 'A code of two people', 'zorderz' ),
					/* translators: 1: a salesperson code, 2: a person, or several */
					'reason'      => sprintf( __( 'The code %1$s is that of %2$s, or was when the invoice was made, so whose sale it is cannot be told.', 'zorderz' ), $code, $names( $also ) ) . ' ' . $settle . ' ' . __( 'For the next ones, give one of them a Salesperson Code of their own on their profile, and write it on their invoices.', 'zorderz' ),
				];
			}
		}
		if ( 'override' === $source ) {
			return $out;
		}
		$nobodys = array_map( [ 'ZDZ_Compensation', 'code_key' ], (array) ( $inv['attribution']['unresolved_codes'] ?? [] ) );
		$beside  = [];
		foreach ( (array) ( $inv['codes_together'] ?? [] ) as $group ) {
			$beside = array_merge( $beside, array_intersect( $group, $known ) ? array_intersect( $group, $nobodys ) : [] );
		}
		// One that stands somewhere else on the invoice is asked about when it is somebody of the team, whom this sale may be of
		// as well. Of others only a remark is made, and of no word in brackets that is longer or shorter than the codes here.
		$lone = array_values( array_diff( array_intersect( $nobodys, (array) ( $inv['codes_in_capitals'] ?? [] ) ), $beside ) );
		$team = array_intersect( $lone, ZCC_FreshBooks::roster_initials() );
		if ( $team ) {
			$out[] = $row + [
				'ask'         => 'unknown_beside',
				'who'         => implode( ',', $team ),
				'description' => __( 'Somebody without a pay plan', 'zorderz' ),
				/* translators: %s: a salesperson code, or several */
				'reason'      => sprintf( __( 'The invoice names %s as well: somebody of the team who has no pay plan, so who gets which share is not known. Give them a pay plan, or list the code under Settings, Commission, Pay rules, "In brackets, but nobody’s code".', 'zorderz' ), implode( ', ', $team ) ),
			];
		}
		if ( $lone && ! $beside && ! $team ) {
			$long = array_map( 'mb_strlen', array_map( 'strval', array_column( ZDZ_Compensation::all_plans(), 'code' ) ) );
			$lone = array_filter( $lone, static function ( $c ) use ( $long ) { return in_array( mb_strlen( $c ), $long, true ); } );
		}
		if ( $lone && ! $beside && ! $team ) {
			$out[] = [ 'severity' => 'info' ] + $row + [
				'description' => __( 'A code nobody has', 'zorderz' ),
				/* translators: %s: a salesperson code, or several */
				'reason'      => sprintf( __( 'The invoice has %s in brackets too, and nobody has that code, so all of the sale counts for those it names. If that is a salesperson, give them the code; if not, list it under Settings, Commission, Pay rules, "In brackets, but nobody’s code".', 'zorderz' ), implode( ', ', $lone ) ),
			];
		}
		if ( $beside ) {
			$beside = array_values( array_unique( $beside ) );
			$out[]  = $row + [
				'ask'         => 'unknown_beside',
				'who'         => implode( ',', $beside ),
				'description' => __( 'A code nobody has', 'zorderz' ),
				/* translators: %s: a salesperson code */
				'reason'      => sprintf( __( 'The invoice names %s beside this person, and nobody with a pay plan has that code, so who gets which share is not known. Give the code to somebody on their profile, or list it under Settings, Commission, Pay rules, "In brackets, but nobody’s code".', 'zorderz' ), implode( ', ', $beside ) ),
			];
		}
		return $out;
	}

	/* ==================================================================
	 * INVOICES PAID IN PART
	 * ================================================================== */

	/**
	 * How much of its commission a payable invoice has earned by now, 0 to 1, by the business's choice; null when it is
	 * part-paid and nobody says how much of it.
	 */
	public static function earned_share( array $inv ): ?float {
		if ( 'partial' !== self::resolve_pay_status( $inv ) ) {
			return 1.0;
		}
		$choice = class_exists( 'ZDZ_Compensation' ) ? (string) ( ZDZ_Compensation::payability()['part_paid'] ?? 'all' ) : 'all';
		if ( 'share' !== $choice ) {
			return 'none' === $choice ? 0.0 : 1.0;
		}
		$total = (float) ( $inv['total_amount'] ?? 0 );
		$owed  = (float) ( $inv['outstanding'] ?? 0 );
		if ( $total <= 0 || $owed <= 0 ) {
			return null;
		}
		return round( max( 0.0, min( 1.0, ( $total - $owed ) / $total ) ), ZCC_Ledger::SHARE_PLACES );
	}

	/**
	 * The month a further part of an invoice belongs to, once a part of it is locked: the first month that is still open,
	 * from the month it was paid in on, when the billing system gives such a day, else from the month after the locked one.
	 *
	 * @param string $last The newest month that locked a part, "YYYY-MM".
	 */
	public static function home_month( array $inv, int $party_id, string $last ): string {
		$paid = substr( ZCC_FreshBooks::day_of( $inv, 'paid' ), 0, 7 );
		if ( $paid > $last ) {
			$last = gmdate( 'Y-m', gmmktime( 12, 0, 0, (int) substr( $paid, 5, 2 ) - 1, 1, (int) substr( $paid, 0, 4 ) ) );
		}
		return ZCC_Ledger::open_month( $party_id, $last, ZCC_Month_Lock::now_month() );
	}

	/**
	 * Process one invoice through classify → COGS → net → commission → minimum.
	 *
	 * @param float $from The share of its commission that a month locked before (0: none).
	 * @param float $upto The share it has earned by now (1: all of it).
	 */
	private static function process_invoice( array $inv, array $plan, float $running_total, int $target_party_id = 0, float $from = 0.0, float $upto = 1.0 ): array {
		$day             = ZCC_Material_Cost::invoice_day( $inv );   // paid, else issued: which rules and which costs count for it
		$lines           = ZCC_Goods::lines( $inv, 'costs', $day );
		$discount_amount = abs( (float) ( $inv['discount_amount'] ?? 0 ) );   // it comes off, whatever sign a billing system gives it
		$cc_fee          = 0.0;
		$flags           = [];

		$classifications = ZCC_Classifier::classify_lines( $lines );

		$processed_lines = [];
		$gross_billed    = 0.0;
		$total_cogs      = 0.0;
		// Per-subtype net accumulators, for the configurable product-minimum rule.
		$subtype_gross = [];
		$subtype_net   = [];

		$sells = [];   // what the priced lines sell, and for how much: a smaller fee or tip that names one of these is no sale that was missed
		foreach ( $lines as $i => $line ) {
			if ( (float) ( $line['amount'] ?? 0 ) > 0.005 && empty( $classifications[ $i ]['ledger_kind'] ) ) {
				foreach ( array_unique( array_merge( [ (string) ( $classifications[ $i ]['item_id'] ?? '' ) ], array_map( 'strval', array_keys( $classifications[ $i ]['parts'] ?? [] ) ) ) ) as $id ) {
					$sells[ $id ] = ( $sells[ $id ] ?? 0.0 ) + (float) $line['amount'];
				}
			}
		}
		foreach ( $lines as $i => $line ) {
			$cls         = $classifications[ $i ] ?? [ 'category' => 'unknown', 'item_id' => '', 'quantity' => 1, 'confidence' => 0 ];
			$line_amount = (float) ( $line['amount'] ?? 0 );
			$line_qty    = $cls['quantity'] ?? $line['qty'] ?? 1;   // 2.5 pieces cost two and a half; 0 (an option nobody took) costs nothing
			$line_qty    = $line_qty > 0 ? $line_qty : ( $line_amount > 0.005 ? 1 : 0 );

			// Ledger kind: money-but-not-a-sale. Booked per its flags, never as product.
			if ( ! empty( $cls['ledger_kind'] ) ) {
				if ( $cls['ledger_kind'] === 'card_fee' ) {
					$cc_fee += abs( $line_amount );
				}
				$counts_rev = ! empty( $cls['counts_toward_revenue'] );
				if ( $counts_rev ) {
					$gross_billed += $line_amount; // e.g. a discount reduces the base
				}
				$processed_lines[] = [
					'description'    => $line['description'] ?? '',
					'amount'         => round( $line_amount, 2 ),
					'cogs'           => 0.0,
					'cogs_source'    => 'Ledger entry (' . $cls['ledger_kind'] . '): non-product',
					'how'            => self::how( 'entry', $counts_rev ? __( 'No product: it counts in what was billed, and has no cost.', 'zorderz' ) : __( 'No product and no sale: it does not count.', 'zorderz' ) ),
					'commissionable' => false,
					'counts'         => $counts_rev,
					'category'       => $cls['category'],
				];
				$flag = self::names_an_item_flag( $cls, $line_amount, $sells );
				if ( $flag ) {
					$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount ] + $flag;
				}
				continue;
			}

			// A location line is billed, never a product, never a cost. Only a PRICED one gets
			// here (a $0 one is the invoice's location), so a person is asked to look.
			if ( ! empty( $cls['is_location'] ) ) {
				$gross_billed     += $line_amount;
				$processed_lines[] = [
					'description'    => $line['description'] ?? '',
					'amount'         => round( $line_amount, 2 ),
					'cogs'           => 0.0,
					'cogs_source'    => 'Location line: never carries a cost',
					'how'            => self::how( 'location', __( 'A place, no product: no cost.', 'zorderz' ) ),
					'commissionable' => true,
					'net'            => round( $line_amount, 2 ),
					'category'       => 'location',
					'item_id'        => '',
					'quantity'       => 1,
				];
				if ( abs( $line_amount ) > 0.005 ) {
					$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'priced_place', 'reason' => 'This location line carries an amount. It counts as billed, with no cost; check whether the amount belongs on a product or service line.', 'severity' => 'warning' ];
				}
				continue;
			}

			// An item marked not commissionable earns nothing: its price is no part of what the commission is worked out on.
			if ( ! empty( $cls['non_commissionable'] ) ) {
				$processed_lines[] = [
					'description'    => $line['description'] ?? '',
					'amount'         => round( $line_amount, 2 ),
					'cogs'           => 0.0,
					'cogs_source'    => 'Non-commissionable',
					'how'            => self::how( 'not_commissionable', __( 'This item is marked not commissionable: it earns nothing, and it is left out of the sums.', 'zorderz' ) ),
					'commissionable' => false,
					'category'       => $cls['category'],
				];
				continue;
			}

			$before = count( $flags );
			// COGS via the Item Engine cost book (empty catalog ⇒ clean, reported $0).
			$item_id  = (string) ( $cls['item_id'] ?? '' );
			$dims     = is_array( $cls['dimensions'] ?? null ) && $cls['dimensions'] ? $cls['dimensions'] : (array) ZCC_Line_Size::of( $line, $inv );
			$res      = ZCC_Cost_Book::resolve_cost_detailed( $item_id, $line_qty, $line_amount, $dims, $day );
			$line_cogs = (float) $res['cost'];
			$free     = '' === $item_id && ZCC_Reading::costs_nothing( $line );   // the business says so of lines with this name
			$how      = '' === $item_id
				? ( empty( $cls['no_goods'] ) ? $free ? self::how( 'work', __( 'Work or a fee, by the name of the line: it has no cost.', 'zorderz' ) ) : self::how( 'none', __( 'This line matches nothing in the catalog, so it has no cost.', 'zorderz' ) )
					/* translators: %s: an item */
					: self::how( 'work', sprintf( __( 'No new goods: a part, or work on goods that are there already (%s). So no cost of new ones was taken off.', 'zorderz' ), self::name_of( (string) $cls['worked_on'] ) ) ) )
				: [ 'kind' => [ 'formula' => 'size', 'percent_of_billed' => 'percent' ][ $res['cost_type'] ] ?? 'each', 'steps' => $res['steps'] ];
			$cogs_source = $item_id === '' ? ( empty( $cls['no_goods'] ) ? 'No catalog match: $0 COGS' : 'No new goods: $0 COGS' ) : ( 'COGS: ' . $item_id );
			if ( ! empty( $cls['parts'] ) ) {
				$sum = ZCC_Cost_Book::resolve_cost_of_parts( $cls['parts'], $day );
				if ( null !== $sum ) {
					$res         = [ 'missing' => false ] + $res;
					$line_cogs   = $sum;
					$cogs_source = 'COGS: ' . implode( ', ', array_keys( $cls['parts'] ) );
					$how         = [ 'kind' => 'parts', 'steps' => ZCC_Cost_Book::steps_of_parts( $cls['parts'], $day ) ];
				} else {
					$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'price_of_several', 'reason' => __( 'This line sells several items for one price, and the cost of one of them goes by its price. The cost used here is for one item only; a person checks it.', 'zorderz' ), 'severity' => 'warning' ];
				}
			} elseif ( ! empty( $cls['unclear'] ) && abs( $line_amount ) > 0.005 ) {
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'unclear_number', 'reason' => __( 'How many this line sells can be read two ways, it may not sell them (a deposit, a balance, a delivery, an installation, a repair), or it names something that is not in the catalog as well. It counts no pieces, and its cost here goes by its quantity as billed. Word the line so that it says one thing, or set its quantity.', 'zorderz' ), 'severity' => 'warning' ];
			}

			// What the line holds on top of its item, each at its own cost.
			$bare = $line_amount <= 0.005 ? [] : self::without_a_cost( $cls, $item_id, $day );
			foreach ( $cls['also'] ?? [] as $id => $n ) {
				$on_top         = ZCC_Cost_Book::resolve_cost_detailed( (string) $id, (float) $n, 0.0, [], $day );
				$line_cogs      = round( $line_cogs + (float) $on_top['cost'], 2 );
				$cogs_source   .= ' + ' . $id;
				$how['steps'][] = self::name_of( (string) $id ) . ': ' . implode( ' ', $on_top['steps'] );
				if ( $line_amount > 0.005 && ( $on_top['off'] || $on_top['no_size'] || 'percent_of_billed' === $on_top['cost_type'] ) && ! in_array( (string) $id, $bare, true ) ) {
					/* translators: %s: an item that a line holds on top of what it sells */
					$flags[] = ( $on_top['off'] ? [] : [ 'ask' => 'no_cost' ] ) + [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'reason' => sprintf( __( 'This line holds %s as well, and no cost was taken off for it: its cost is switched off, or goes by a size or a price of its own that the line does not say. So the commission is too high. Give it a cost for each piece under Settings, Commission, Costs.', 'zorderz' ), self::name_of( (string) $id ) ), 'severity' => 'warning' ];
				}
			}
			if ( '' !== (string) ( $cls['look'] ?? '' ) ) {
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'goods', 'look' => $cls['look'], 'n' => $line_qty, 'reason' => ZCC_Goods::look_text( $cls['look'], (array) $cls['look_at'] ), 'severity' => 'warning' ];
			}

			if ( ! empty( $res['missing'] ) && ! self::is_noise_zero_line( $line_amount, $line['description'] ?? '' ) ) {
				$flags[] = ( $line_amount > 0.005 ? [ 'ask' => 'not_in_catalog' ] : [] ) + [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'reason' => "Classified to item '{$item_id}', which is not in the catalog; $0 COGS applied, flagged.", 'severity' => 'warning' ];
			} elseif ( $item_id === '' && ! $free && ( $cls['confidence'] ?? 0 ) < 0.6 && ! self::is_noise_zero_line( $line_amount, $line['description'] ?? '' ) ) {
				$flags[] = ( $line_amount > 0.005 ? [ 'ask' => 'no_match', 'name' => ZCC_Reading::line_name( $line ) ] : [] ) + [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'reason' => $line_amount > 0.005 ? __( 'This line matches nothing in the catalog, so no cost was taken off for it. If it sold goods, add them to the catalog with their cost. If it is work or a fee, say so once: no line with that name waits after that.', 'zorderz' ) : ( $cls['notes'] ?? 'Low-confidence classification.' ) ];
			}

			// A line billed $0 (or less) gets no catalog cost: a warranty or replacement part the
			// business paid for is a person's decision, so it is flagged instead. An item the
			// catalog marks `cost_on_zero_lines` (its price sits on another line of the job, its
			// parts are listed at $0) keeps its cost.
			$zero_ok = false;
			if ( $item_id !== '' ) {
				$it      = zcc_item_get( $item_id );
				$zero_ok = is_array( $it ) && ! empty( $it['attributes']['cost_on_zero_lines'] ); // an item priced on another line of the job
			}
			if ( $line_amount < -0.005 && $line_cogs > 0.005 ) {
				// Money taken off for an item: a piece that came back, or a price lowered. Nobody but a person knows whether
				// the piece can be sold again, so its cost stays where the sale put it, and the line is listed.
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'taken_back', 'reason' => sprintf(
					/* translators: 1: an amount below zero, 2: a cost */
					__( 'This line takes %1$s off for an item. What was billed is lower by that; the item\'s cost (the cost book says %2$s) was not taken off. If a piece came back and can be sold again, a person decides.', 'zorderz' ),
					self::money_text( -$line_amount ),
					self::money_text( $line_cogs )
				), 'severity' => 'warning' ];
				$cogs_source .= '; not taken off: money given back (flagged for review)';
				$how['steps'][] = __( 'Not taken off: the line gives money back.', 'zorderz' );
				$line_cogs    = 0.0;
			} elseif ( $line_amount <= 0.005 && $line_cogs > 0.005 && ! $zero_ok ) {
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'free_item', 'reason' => sprintf( 'This line names an item but is billed %s, so no cost was applied (the cost book says %s). If the business paid for it, a person decides what to charge.', ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( 0, 0 ) : '$' . number_format( 0, 0 ) ), ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $line_cogs, 2 ) : '$' . number_format( $line_cogs, 2 ) ) ), 'severity' => 'warning' ];
				$cogs_source .= '; not applied: the line is billed $0 (flagged for review)';
				$how['steps'][] = __( 'Not counted: nothing was billed for this line.', 'zorderz' );
				$line_cogs    = 0.0;
			}

			// The material cost rules (price book cost for a family, purchase tax), only for
			// invoices on or after the business's start date.
			$material = [];
			$by_book  = false;   // the price book says what the line is, so that the catalog does not know it is no question
			if ( class_exists( 'ZCC_Material_Cost' ) && $line_amount > 0.005 && empty( $cls['parts'] ) ) {   // the price book knows one item a line
				$mc = ZCC_Material_Cost::adjust_line( $inv, $line, $cls, (float) $line_cogs, (float) $line_qty );
				if ( ! empty( $mc['flag'] ) ) {
					$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'price_book', 'reason' => (string) $mc['flag'], 'severity' => 'warning' ];
				}
				$by_book = ! empty( $mc['known'] );
				if ( $by_book ) {
					foreach ( $flags as $k => $f ) {
						if ( 'no_match' === ( $f['ask'] ?? '' ) && $k >= $before ) {
							unset( $flags[ $k ]['ask'] );
						}
					}
				}
				if ( ! empty( $mc['applied'] ) ) {
					$line_cogs    = (float) $mc['cogs'];
					$cogs_source .= (string) $mc['source'];
					$material     = (array) $mc['material'];
					$how          = [ 'kind' => isset( $material['dealer'] ) ? 'price_book' : $how['kind'], 'steps' => isset( $material['dealer'] ) ? (array) $mc['steps'] : array_merge( $how['steps'], (array) $mc['steps'] ) ];
				}
			}
			if ( ! empty( $res['off'] ) && $line_amount > 0.005 && $line_cogs <= 0.005 ) {
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'reason' => __( 'The cost of this item is switched off, so no cost was taken off. Switch it on, or change it, under Settings, Commission, Costs.', 'zorderz' ), 'severity' => 'warning' ];
			} elseif ( ! empty( $res['no_size'] ) && $line_amount > 0.005 && $line_cogs <= 0.005 ) {
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'no_size', 'reason' => __( 'The cost of this item goes by its size, and the line says no size, so no cost was taken off and the commission is too high. Write the size on the invoice line, or give the item a usual size under Settings, Commission, Costs.', 'zorderz' ), 'severity' => 'warning' ];
			} elseif ( ! empty( $res['assumed'] ) && $line_amount > 0.005 ) {
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'reason' => __( 'The cost of this item goes by its size, and the line says no size. The usual size of the item was used.', 'zorderz' ), 'severity' => 'info' ];
			}

			// Goods without a cost earn commission on their whole price. No cost is guessed: a person hears of it.
			if ( $bare && ! $by_book && empty( $material['dealer'] ) ) {
				/* translators: %s: names of items */
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'no_cost', 'reason' => sprintf( __( 'No cost is known for %s, so none was taken off, and the commission is too high. Give it a cost under Settings, Commission, Costs, or name on the line which one it was.', 'zorderz' ), implode( ', ', array_map( [ __CLASS__, 'name_of' ], $bare ) ) ), 'severity' => 'warning' ];
			}

			// COGS sanity cap: cost > revenue is always a wrong match — cap + flag.
			$cap = ZCC_Cost_Book::apply_sanity_cap( $line_cogs, $line_amount );
			if ( $cap['capped'] ) {
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => $line['description'] ?? '', 'amount' => $line_amount, 'ask' => 'cost_above_price', 'reason' => sprintf( 'COGS (%s) exceeded the line price (%s), capped; verify the item.', ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $line_cogs, 2 ) : '$' . number_format( $line_cogs, 2 ) ), ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $line_amount, 2 ) : '$' . number_format( $line_amount, 2 ) ) ), 'severity' => 'warning' ];
				$line_cogs   = $cap['cost'];
				$cogs_source .= ', capped at line price';
				$how['steps'][] = __( 'More than the line was billed for, so only its price is taken off.', 'zorderz' );
			}

			for ( $k = $before, $n = count( $flags ); $k < $n; $k++ ) {   // a decision on a line is one on so many of it
				$flags[ $k ] += isset( $flags[ $k ]['ask'] ) ? [ 'n' => $line_qty ] : [];
			}
			$gross_billed += $line_amount;
			$total_cogs   += $line_cogs;

			$subtype = (string) ( $cls['subtype'] ?? '' );
			if ( $subtype !== '' ) {
				$subtype_gross[ $subtype ] = ( $subtype_gross[ $subtype ] ?? 0 ) + $line_amount;
				$subtype_net[ $subtype ]   = ( $subtype_net[ $subtype ] ?? 0 ) + ( $line_amount - $line_cogs );
			}

			$processed_lines[] = [
				'description'    => $line['description'] ?? '',
				'amount'         => round( $line_amount, 2 ),
				'cogs'           => round( $line_cogs, 2 ),
				'cogs_source'    => $cogs_source,
				'how'            => $how,
				'commissionable' => true,
				'net'            => round( $line_amount - $line_cogs, 2 ),
				'category'       => $cls['category'],
				'subtype'        => $subtype,
				'item_id'        => $item_id,
				'quantity'       => $line_qty,
				'material'       => $material,
			] + ( empty( $cls['parts'] ) ? [] : [ 'parts' => $cls['parts'] ] ) + ( empty( $cls['also'] ) ? [] : [ 'also' => $cls['also'] ] )
				+ ( 'formula' === $res['cost_type'] && $dims ? [ 'size' => [ (float) ( $dims['w'] ?? $dims['width_in'] ?? 0 ), (float) ( $dims['h'] ?? $dims['height_in'] ?? 0 ) ] ] : [] );
		}

		// Invoice-level totals.
		$net_billed         = round( $gross_billed - $discount_amount, 2 );
		$net_commissionable = round( $net_billed - $total_cogs, 2 );

		// Attribution codes, filtered to resolvable plans + reserved (place/source) tokens.
		$sp_codes  = isset( $inv['salesperson_codes'] ) && is_array( $inv['salesperson_codes'] ) ? $inv['salesperson_codes'] : [];
		$sp_codes  = self::filter_resolvable_codes( $sp_codes );
		$is_shared = class_exists( 'ZCC_Split' ) && ZCC_Split::is_shared( $sp_codes );

		// What this person's plan earns on: what is left after costs, or what was billed.
		$by_billed  = 'billed' === ( $plan['base'] ?? 'net' );
		$earns_on   = $by_billed ? $net_billed : $net_commissionable;
		$split_meta = null;
		$attributed = $earns_on;   // this person's part of it
		$by_tiers   = 'tiered' === ( $plan['structure'] ?? '' ) && ! empty( $plan['configured'] );
		$commission = 0.0;

		// The part of the invoice this row is about: what $sum is up to one share of it, less what it is up to the other.
		$part = static function ( float $sum ) use ( $from, $upto ): float {
			return round( round( $sum * $upto, 2 ) - round( $sum * $from, 2 ), 2 );
		};

		if ( $is_shared ) {
			$split      = ZCC_Split::resolve( $net_commissionable, $sp_codes, $target_party_id, $net_billed );
			$split_meta = $split;
			$by_tiers   = $by_tiers && ! empty( $split['target']['by_tiers'] );
			if ( $split['target'] !== null ) {
				$commission = (float) $split['target']['commission_amount'];   // tiers: worked out below, the month knows them
				$attributed = $by_tiers ? (float) $split['target']['base_amount'] : round( $earns_on * (float) $split['target']['share_fraction'], 2 );
			} else {
				// Named on the code but no resolvable share: pay $0 and flag.
				$attributed = 0.0;
			}
			foreach ( (array) ( $split['warnings'] ?? [] ) as $w ) {
				$flags[] = ( in_array( $w, (array) ( $split['in_doubt'] ?? [] ), true ) ? [ 'ask' => 'shares' ] : [] ) + [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => __( 'Shared sale', 'zorderz' ), 'amount' => $net_commissionable, 'reason' => $w ];
			}
		} elseif ( ! $by_tiers ) {
			$commission = self::apply_commission_structure( $earns_on, $plan, $running_total );
		}

		// Tiers run through the month by what counts in it, so the part comes first, and the tiers after it. Everything else is
		// worked out for the whole invoice, and the part is taken of the result.
		$net_attributed = $part( $attributed );
		if ( $by_tiers ) {
			$commission = self::apply_tiered( $net_attributed, $plan, $running_total );
			if ( $split_meta ) {
				$split_meta = self::with_target_amount( $split_meta, $commission );
			}
		}
		$portion = $by_tiers ? $upto - $from : 1.0;

		// Product-scoped minimum-commission floor (configurable "product minimum").
		$floor_meta = self::apply_product_minimums( $commission, $plan, $is_shared, $earns_on, $subtype_gross, $by_billed ? $subtype_gross : $subtype_net, $flags, $inv, $portion );
		if ( $floor_meta !== null ) {
			$commission = $floor_meta['new_commission'];
		}

		$out = [
			'invoice_number'    => $inv['invoice_number'] ?? '',
			'invoice_id'        => (int) ( $inv['invoice_id'] ?? 0 ),
			'customer_name'     => $inv['customer_name'] ?? '',
			'location'          => (string) ( $inv['location'] ?? '' ),
			'date_completed'    => $inv['date_completed'] ?? '',
			'date_paid'         => $inv['date_paid'] ?? '',
			'payment_status'    => self::resolve_pay_status( $inv ),
			'outstanding'       => (float) ( $inv['outstanding'] ?? 0 ),
			'lines'             => $processed_lines,
			'gross_billed'      => $part( $gross_billed ),
			'total_cogs'        => $part( $total_cogs ),
			'discount_amount'   => $part( $discount_amount ),
			'cc_fee'            => $part( $cc_fee ),
			'net_billed'        => $part( $net_billed ),
			'net_commissionable'=> $part( $net_commissionable ),
			'net_attributed'    => $net_attributed,
			'commission_amount' => $by_tiers ? round( $commission, 2 ) : $part( $commission ),
			'share_from'        => $from,
			'share_to'          => $upto,
			'is_shared'         => $is_shared,
			'salesperson_codes' => ZCC_Split::normalize_codes( $sp_codes ),
			'split'             => $split_meta,
			'product_minimum'   => $floor_meta,
			'flags'             => $flags,
		];
		if ( $from > 0 || $upto < 1 ) {
			$out['full'] = [
				'gross_billed'       => round( $gross_billed, 2 ),
				'total_cogs'         => round( $total_cogs, 2 ),
				'net_billed'         => $net_billed,
				'net_commissionable' => $net_commissionable,
				'commission_amount'  => $by_tiers ? null : round( $commission, 2 ),   // tiers: known when the rest is in
			];
		}
		return $out;
	}

	/** How a line's cost came about: the kind, and the steps in sentences (for people who may see costs). */
	private static function how( string $kind, string $sentence ): array {
		return [ 'kind' => $kind, 'steps' => [ $sentence ] ];
	}

	/** A shared sale with the amount of the person it is asked for, once the tiers have given it. */
	private static function with_target_amount( array $split, float $amount ): array {
		$split['target']['commission_amount'] = round( $amount, 2 );
		foreach ( $split['shares'] as $i => $share ) {
			if ( $share['code'] === $split['target']['code'] ) {
				$split['shares'][ $i ]['commission_amount'] = round( $amount, 2 );
			}
		}
		return $split;
	}

	/**
	 * What to say of a line booked as a fee, a tip, a refund … that names something in the catalog; null for a plain one.
	 * Such a line counts no piece and carries no cost, so a sale read as one would pay nobody, and nobody would know. So it
	 * is asked about, unless it is as small beside what else sells that item as a fee or a tip is (A_FEE).
	 */
	private static function names_an_item_flag( array $cls, float $amount, array $sells ): ?array {
		$id = (string) ( $cls['names_item'] ?? '' );
		if ( '' === $id || abs( $amount ) <= 0.005 ) {
			return null;
		}
		$item = zcc_item_get( $id );
		$name = is_array( $item ) ? (string) ( $item['display_name'] ?? $item['name'] ?? $id ) : $id;
		$kind = rtrim( str_replace( '(non-product).', '', (string) ( $cls['notes'] ?? '' ) ) );
		if ( $amount < 0 && 'refund' === $cls['ledger_kind'] ) {
			return [
				'ask'      => 'refunded',
				/* translators: 1: a catalog item, 2: what the line was read as */
				'reason'   => sprintf( __( 'This line names "%1$s" and gives money back, so it was read as: %2$s. That takes nothing off the commission. If the customer got the sale back, nothing should be paid on it, or less.', 'zorderz' ), $name, $kind ),
				'severity' => 'warning',
			];
		}
		if ( $amount < 0 ) {
			return [
				/* translators: 1: a catalog item, 2: what the line was read as */
				'reason'   => sprintf( __( 'This line names "%1$s" and takes money off, so it was read as: %2$s. If a piece came back, check that it was taken off the count.', 'zorderz' ), $name, $kind ),
				'severity' => 'info',
			];
		}
		return ( $amount <= self::A_FEE * ( $sells[ $id ] ?? 0.0 ) ? [ 'severity' => 'info' ] : [ 'ask' => 'read_as_money', 'severity' => 'warning' ] ) + [
			/* translators: 1: a catalog item, 2: what the line was read as */
			'reason'   => sprintf( __( 'This line names "%1$s" but was read as: %2$s. It counts as no sale: no commission, no pay per piece. If it is a sale, word the line without that term.', 'zorderz' ), $name, $kind ),
		];
	}

	/** The goods of a line that the cost book has no cost for. Not an item that is work, and none while the book is empty. */
	private static function without_a_cost( array $cls, string $item_id, string $day ): array {
		if ( ! ZCC_Cost_Book::entries() ) {
			return [];
		}
		return array_values( array_filter( array_map( 'strval', array_merge( ! empty( $cls['parts'] ) ? array_keys( $cls['parts'] ) : [ $item_id ], array_keys( $cls['also'] ?? [] ) ) ), static function ( $id ) use ( $day ) {
			$item = '' !== $id ? zcc_item_get( $id ) : null;
			return is_array( $item ) && 'service' !== ( $item['type'] ?? '' ) && '' === ZCC_Cost_Book::kind_of( ZCC_Cost_Book::cost_attrs( $id, $item, $day ) );
		} ) );
	}

	private static function name_of( string $id ): string {
		return (string) ( zcc_item_get( $id )['display_name'] ?? $id );
	}

	private static function money_text( float $n ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $n, 2 ) : '$' . number_format( $n, 2 );
	}

	/** Apply the plan's commission structure to a solo invoice's net. */
	private static function apply_commission_structure( float $net, array $plan, float $running_total ): float {
		if ( empty( $plan['configured'] ) ) {
			return 0.0; // unconfigured never pays a default rate
		}
		switch ( (string) ( $plan['structure'] ?? '' ) ) {
			case 'flat_rate':
			case 'formula':
				$rate = (float) ( $plan['rate_percent'] ?? 0 );
				return round( $net * ( $rate / 100 ), 2 );

			case 'tiered':
				return self::apply_tiered( $net, $plan, $running_total );

			case 'per_job_bonus':
				return round( (float) ( $plan['bonus_per_job'] ?? 0 ), 2 ); // per invoice, not per dollar

			case 'salary_only':
			case 'piece_rate':
			default:
				return 0.0;
		}
	}

	/** Marginal tiered commission, accumulated across the period (incl. finalized rows). */
	private static function apply_tiered( float $net, array $plan, float $running_total ): float {
		$tiers = is_array( $plan['tiers'] ?? null ) ? $plan['tiers'] : [];
		if ( empty( $tiers ) || $net <= 0 ) {
			return 0.0;
		}
		$start      = max( 0.0, $running_total );
		$end        = $start + $net;
		$commission = 0.0;
		$prev_ceil  = 0.0;
		foreach ( $tiers as $tier ) {
			$ceiling = ( isset( $tier['ceiling'] ) && $tier['ceiling'] !== null && $tier['ceiling'] !== '' ) ? (float) $tier['ceiling'] : INF;
			$rate    = (float) ( $tier['rate'] ?? 0 );
			$band_lo = max( $start, $prev_ceil );
			$band_hi = min( $end, $ceiling );
			if ( $band_hi > $band_lo ) {
				$commission += ( $band_hi - $band_lo ) * ( $rate / 100 );
			}
			$prev_ceil = $ceiling;
			if ( $ceiling >= $end ) {
				break;
			}
		}
		return round( $commission, 2 );
	}

	/**
	 * The business's product minimums (ZDZ_Compensation::product_minimums(); none until
	 * it sets one): for each rule whose qualifying subtype hit its min job gross, if
	 * the party is covered and on a percentage structure, the subtype's share of
	 * commission is floored at the rule's minimum.
	 *
	 * @param float $earns_on     What the whole invoice earns on, by the plan.
	 * @param array $subtype_base Each subtype's part of it.
	 * @param float $portion      The part of the invoice $commission is for (tiers and a part-paid invoice); the minimum goes by it.
	 * @return array|null meta when a floor fired, else null.
	 */
	private static function apply_product_minimums( float $commission, array $plan, bool $is_shared, float $earns_on, array $subtype_gross, array $subtype_base, array &$flags, array $inv, float $portion = 1.0 ): ?array {
		if ( empty( $plan['configured'] ) || empty( $plan['minimum_party'] ) ) {
			return null;
		}
		if ( ! in_array( (string) ( $plan['structure'] ?? '' ), [ 'flat_rate', 'tiered' ], true ) ) {
			return null;
		}
		if ( ! class_exists( 'ZDZ_Compensation' ) ) {
			return null;
		}
		$party_id = (int) ( $plan['party_id'] ?? 0 );
		foreach ( ZDZ_Compensation::product_minimums() as $rule ) {
			$sub = $rule['item_subtype'];
			if ( ! isset( $subtype_gross[ $sub ] ) ) {
				continue;
			}
			$parties = (array) ( $rule['applies_to_parties'] ?? [] );
			if ( ! empty( $parties ) && ! in_array( $party_id, $parties, true ) ) {
				continue;
			}
			if ( (float) $subtype_gross[ $sub ] < (float) $rule['min_job_gross'] ) {
				continue;
			}
			$sub_base = (float) ( $subtype_base[ $sub ] ?? 0 );
			$fraction = $is_shared && $earns_on <= 0 ? 0.0 : min( 1.0, $sub_base / max( 0.0001, $earns_on ) );
			$sub_comm     = round( $commission * $fraction, 2 );
			$other_comm   = round( $commission - $sub_comm, 2 );
			$min_comm     = round( (float) $rule['min_commission'] * $portion, 2 );
			if ( $sub_comm < $min_comm ) {
				$new = round( $other_comm + $min_comm, 2 );
				/* translators: 1: a kind of product, 2: an amount, 3: an amount */
				$flags[] = [ 'invoice' => $inv['invoice_number'] ?? '', 'description' => __( 'Least amount', 'zorderz' ), 'amount' => $subtype_gross[ $sub ], 'reason' => sprintf( __( 'The commission on "%1$s" was raised to the least amount of %2$s (jobs from %3$s).', 'zorderz' ), ZCC_Classifier::kind_name( $sub ), self::money_text( $min_comm ), self::money_text( (float) $rule['min_job_gross'] ) ), 'severity' => 'info' ];
				return [ 'applied' => true, 'rule' => $rule['id'], 'subtype' => $sub, 'computed' => $sub_comm, 'floored_to' => $min_comm, 'new_commission' => $new ];
			}
		}
		return null;
	}

	/**
	 * Keep only codes that resolve to a plan (when at least one does) and are not reserved place/source tokens. Two codes of
	 * one person are one: nobody shares a sale with themselves.
	 */
	private static function filter_resolvable_codes( array $codes ): array {
		if ( count( $codes ) < 2 || ! class_exists( 'ZDZ_Compensation' ) ) {
			return $codes;
		}
		$reserved = array_map( 'strtoupper', (array) ( ZDZ_Compensation::attribution()['reserved_tokens'] ?? [] ) );
		$resolvable = [];
		foreach ( $codes as $c ) {
			$cu = ZDZ_Compensation::code_key( $c );
			if ( in_array( $cu, $reserved, true ) ) {
				continue;
			}
			$plan = ZDZ_Compensation::plan_by_code( $cu );
			if ( $plan !== null ) {
				$resolvable[ (int) ( $plan['party_id'] ?? 0 ) ?: $cu ] = $resolvable[ (int) ( $plan['party_id'] ?? 0 ) ?: $cu ] ?? $cu;
			}
		}
		return ! empty( $resolvable ) ? array_values( $resolvable ) : $codes;
	}

	/** The sums of a list of worked out invoices, for one month (ZCC_Statement asks for several months at once). */
	public static function build_summary( array $invoices, array $plan ): array {
		$gross = 0.0; $cogs = 0.0; $net = 0.0; $commission = 0.0; $cc = 0.0; $disc = 0.0;
		foreach ( $invoices as $inv ) {
			$gross      += (float) ( $inv['gross_billed'] ?? 0 );
			$cogs       += (float) ( $inv['total_cogs'] ?? 0 );
			$net        += (float) ( $inv['net_commissionable'] ?? 0 );
			$commission += (float) ( $inv['commission_amount'] ?? 0 );
			$cc         += (float) ( $inv['cc_fee'] ?? 0 );
			$disc       += (float) ( $inv['discount_amount'] ?? 0 );
		}
		$base = (float) ( $plan['base_pay'] ?? 0 );
		return [
			'invoice_count'      => count( $invoices ),
			'gross_billed'       => round( $gross, 2 ),
			'total_cogs'         => round( $cogs, 2 ),
			'total_cc_fees'      => round( $cc, 2 ),
			'total_discounts'    => round( $disc, 2 ),
			'net_commissionable' => round( $net, 2 ),
			'commission_rate'    => empty( $plan['configured'] ) ? 'unconfigured' : ZDZ_Compensation::plan_rates( $plan ),
			'total_commission'   => round( $commission, 2 ),
			'base_pay'           => round( $base, 2 ),
			'total_pay'          => round( $base + $commission, 2 ),
		];
	}

	public static function is_payable_status( array $inv ): bool {
		$s = self::resolve_pay_status( $inv );
		$gate = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::payability() : [ 'statuses' => [ 'paid', 'partial' ] ];
		return in_array( $s, (array) $gate['statuses'], true );
	}

	/** "paid", "partial", or another word of the billing system; '' when nobody can say. */
	public static function resolve_pay_status( array $inv ): string {
		foreach ( [ $inv['v3_status'] ?? '', $inv['status'] ?? '' ] as $cand ) {
			$c = ZCC_FreshBooks::pay_word( (string) $cand );
			if ( $c !== '' && ! ctype_digit( $c ) ) {
				return $c;
			}
		}
		$tol         = class_exists( 'ZDZ_Compensation' ) ? (float) ( ZDZ_Compensation::payability()['money_tolerance'] ?? 0.005 ) : 0.005;
		$outstanding = (float) ( $inv['outstanding'] ?? 0 );
		$total       = (float) ( $inv['total_amount'] ?? $inv['gross_billed'] ?? 0 );
		if ( $total > 0 && $outstanding <= $tol ) {
			return 'paid';
		}
		if ( $outstanding > $tol && $outstanding < $total ) {
			return 'partial';
		}
		return '';
	}

	/** A line at no price that only says something ("tax included", "see notes", a link) is nothing to look at. */
	private static function is_noise_zero_line( float $amount, string $description ): bool {
		if ( abs( $amount ) > 0.005 ) {
			return false;
		}
		return ZCC_Reading::is_quiet( $description );
	}
}
