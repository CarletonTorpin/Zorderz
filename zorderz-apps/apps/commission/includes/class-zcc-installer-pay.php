<?php
/**
 * ZCC_Installer_Pay: pay per piece, for whoever makes, fits, or installs what is sold.
 *
 * A fixed price per unit. It is apart from commission: it reads invoices, says what a
 * piece worker is owed, and takes nothing off anybody's commission.
 *
 * ── COUNTS AND RATES MEET ON ONE KEY ──
 * Both go by the SAME Item Engine item id:
 *   - COUNTS come from ZCC_Classifier (Item Engine classification) → item id.
 *   - RATES come from ZDZ_Compensation::piece_rates() → item id.
 * compute_pay() joins them on it. A counted item without a rate is not paid as 0: it is
 * logged (ZCC_Audit::log), returned in `missing_rates`, and the pay is not settled until
 * a person sets the rate. ZCC_Self_Test checks that.
 *
 * What counts as a piece is ZCC_Classifier::invoice_units(), for a paycheck, a tally and the home tiles alike: an option
 * at quantity 0 and a line that only describes the job are no pieces, what came back is taken off, 2.5 is 2.5.
 * A paycheck leaves out one thing that the counts of what was sold keep: work at the customer's place, where the business
 * says that it is not paid by the piece (ZCC_Goods::for_pay()).
 *
 * Counts are also emitted in the Item Engine's item_keyed_v2 shape for analytics.
 *
 * ── WHEN A JOB COUNTS ──
 * On one paycheck: the one with the day its invoice was paid off, however long ago it was made
 * (ZCC_FreshBooks::get_paid_late()). Until then it stands under the paycheck with its pieces
 * (`waiting`). Which pay was in fact handed over is not recorded, so a job that counted with its
 * first payment and again with its last would be paid twice, and nobody could tell. The counts of
 * what was sold (count_units()) are another question, and answer it as before.
 *
 * ── WHO IS PAID ──
 * A paycheck counts only the jobs attributed to that person (ZCC_Attribution, role
 * 'install'): the job's recorded installer (the `per_job` mode, which every site starts with),
 * or whoever the business's own attribution setting names. A job with nobody, or with several
 * people and no word on whose items are whose, is a review item and pays nobody. When Team Roles is in use (at least one mark exists), units of an item the installer
 * is not marked "Can" install are held for review too; with no marks at all the check is
 * skipped and the answer says so (`team_roles`, `team_roles_note`). Pieces of a line of which it is not sure what it sold, or
 * how many, wait for a person too (ZCC_Held), unless the business has such things paid as they were worked out. The
 * company-wide tally
 * (count_units with 'ALL') is a count for analytics, never a paycheck.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Installer_Pay {

	/**
	 * The set of item ids that earn a piece rate. The rate table is authoritative
	 * ("what earns a piece rate"); items the catalog marks `attributes.bench_payable`
	 * are included too.
	 *
	 * @return string[] item ids
	 */
	public static function payable_item_ids(): array {
		$ids = [];
		if ( class_exists( 'ZDZ_Compensation' ) ) {
			$ids = array_keys( ZDZ_Compensation::piece_rates() );
		}
		global $wpdb;
		if ( is_object( $wpdb ) && class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'all' ) ) {
			foreach ( (array) ZDZ_Item_Engine::all( [ 'attributes' => [ 'bench_payable' => true ] ] ) as $item ) {
				$id = (string) ( $item['id'] ?? '' );
				if ( $id !== '' && ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	/**
	 * The items a question names, as catalog item ids: '' is the items that earn a piece rate, 'all' every countable item
	 * of the catalog, else a comma list of item ids and subtypes (a subtype is every countable item in it). A name the
	 * catalog does not have comes back in `unknown`: a count of something that does not exist is not 0.
	 *
	 * @return array { item_ids: string[], unknown: string[] }
	 */
	public static function resolve_kinds( string $kinds ): array {
		global $wpdb;
		$out = [ 'item_ids' => [], 'unknown' => [] ];
		$all = is_object( $wpdb ) && class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'kinds' );
		foreach ( array_unique( array_filter( array_map( 'trim', explode( ',', strtolower( $kinds ) ) ), 'strlen' ) ) as $k ) {
			if ( 'all' === $k ) {
				$ids = array_merge( $all ? ZDZ_Item_Engine::kinds() : [], self::payable_item_ids() );
			} elseif ( is_array( zcc_item_get( $k ) ) ) {
				$ids = [ $k ];
			} else {
				$ids = $all ? array_keys( ZDZ_Item_Engine::all( [ 'subtype' => $k, 'countable' => true ] ) ) : [];
			}
			if ( ! $ids ) {
				$out['unknown'][] = $k;
			}
			$out['item_ids'] = array_values( array_unique( array_merge( $out['item_ids'], array_map( 'strval', $ids ) ) ) );
		}
		if ( ! $out['item_ids'] && ! $out['unknown'] ) {
			$out['item_ids'] = self::payable_item_ids();
		}
		return $out;
	}

	/**
	 * Count units in a date window.
	 *
	 * @param string $code       Attribution code to filter by, or '' / 'ALL' / '*' for company-wide.
	 * @param string $date_start YYYY-MM-DD
	 * @param string $date_end   YYYY-MM-DD
	 * @param array|string|null $status
	 * @param array  $opts {
	 *     Both left out: the units that earn a piece rate, on the invoices paid in the window.
	 *     @type string   $date_basis 'issued' counts every invoice DATED in the window except drafts, whatever was paid on
	 *                                it (what was sold; $status is not asked). Anything else: the day it was paid.
	 *     @type string[] $item_ids   The items to count (resolve_kinds()).
	 *     @type array[]  $invoices   Count these, some of the window's own invoices as they were just read, and read nothing.
	 * }
	 * @return array {
	 *   counts: { item_id => int|float }, counts_v2: item_keyed_v2 envelope, units_total:int|float,
	 *   unclassified_lines:int, unclassified_amount:float  priced lines that match nothing in the catalog and are no
	 *                     discount, fee, tip or refund either, or whose words can be read two ways: not counted,
	 *   invoice_count:int the invoices a piece was counted on,
	 *   returned: { item_id => int|float } taken off, returned_more: the same, came back on an invoice that did not sell it,
	 *   booked_as_money:int lines that name an item and were read as a fee, a tip …: not counted,
	 *   named_only:int    lines that name an item at no price and state no number: not counted,
	 *   invoices:array, date_basis: 'paid'|'issued' (as counted), errors:array,
	 *   fetch_failed?:true (only when the invoices could not be read: the zeros beside it are not a count)
	 * }
	 */
	public static function count_units( string $code, string $date_start, string $date_end, $status = null, array $opts = [] ): array {
		$code         = strtoupper( trim( $code ) );
		$company_wide = ( $code === '' || $code === 'ALL' || $code === '*' );
		$payable      = is_array( $opts['item_ids'] ?? null ) ? $opts['item_ids'] : self::payable_item_ids();
		$issued       = 'issued' === ( $opts['date_basis'] ?? '' );

		$out = [
			'code'                => $company_wide ? 'ALL' : $code,
			'company_wide'        => $company_wide,
			'date_start'          => $date_start,
			'date_end'            => $date_end,
			'counts'              => [],
			'units_total'         => 0,
			'unclassified_lines'  => 0,
			'unclassified_amount' => 0.0,
			'invoice_count'       => 0,
			'returned'            => [],
			'returned_more'       => [],
			'booked_as_money'     => 0,
			'named_only'          => 0,
			'invoices'            => [],
			'date_basis'          => $issued ? 'issued' : 'paid',
			'errors'              => [],
		];

		$given = is_array( $opts['invoices'] ?? null ) ? $opts['invoices'] : null;
		if ( null === $given && ( ! class_exists( 'ZCC_FreshBooks' ) || ! ZCC_FreshBooks::can_read() ) ) {
			$out['errors'][]     = __( 'The billing system is not connected.', 'zorderz' );
			$out['fetch_failed'] = true;
			return $out;
		}

		$invoices = $given ?? ( $issued ? ZCC_FreshBooks::get_sold_invoices( $date_start, $date_end ) : ZCC_FreshBooks::get_invoices( $date_start, $date_end, $status ) );
		if ( null === $given && ! $invoices && '' !== ZCC_FreshBooks::last_error() ) {
			$out['errors'][]     = __( 'The invoices could not be loaded just now.', 'zorderz' );
			$out['fetch_failed'] = true;
			return $out;
		}

		$counts = [];
		foreach ( $invoices as $inv ) {
			if ( ! $company_wide ) {
				$codes = array_map( 'strtoupper', (array) ( $inv['salesperson_codes'] ?? [] ) );
				if ( ! in_array( $code, $codes, true ) ) {
					continue;
				}
			}
			$u          = ZCC_Classifier::invoice_units( ZCC_Goods::lines( $inv, 'pieces', ZCC_FreshBooks::day_of( $inv, $issued ? 'issued' : 'paid' ) ) );
			$inv_counts = [];
			foreach ( $u['units'] as $item_id => $n ) {
				if ( in_array( (string) $item_id, $payable, true ) ) {
					$counts[ $item_id ]     = ( $counts[ $item_id ] ?? 0 ) + $n;
					$inv_counts[ $item_id ] = $n;
				}
			}
			foreach ( [ 'returned', 'returned_more' ] as $k ) {
				foreach ( $u[ $k ] as $item_id => $n ) {
					if ( in_array( (string) $item_id, $payable, true ) ) {
						$out[ $k ][ $item_id ] = ZCC_Classifier::units_number( ( $out[ $k ][ $item_id ] ?? 0 ) + $n );
					}
				}
			}
			foreach ( $u['booked_as_money'] as $row ) {
				$out['booked_as_money'] += in_array( $row['item_id'], $payable, true ) ? 1 : 0;
			}
			foreach ( $u['named_only'] as $item_id => $n ) {
				$out['named_only'] += in_array( (string) $item_id, $payable, true ) ? $n : 0;
			}
			$out['unclassified_lines']  += $u['unmatched'];
			$out['unclassified_amount'] += $u['unmatched_amount'];
			if ( ! $inv_counts && ! $u['unmatched'] ) {
				continue;   // nothing of what was asked about is on it
			}
			$out['invoice_count'] += $inv_counts ? 1 : 0;
			if ( count( $out['invoices'] ) < 500 ) {
				$out['invoices'][] = [
					'invoice_number' => $inv['invoice_number'] ?? '',
					'customer_name'  => $inv['customer_name'] ?? '',
					'date'           => $inv['date_completed'] ?? '',
					'counts'         => array_map( [ 'ZCC_Classifier', 'units_number' ], $inv_counts ),
					'units'          => ZCC_Classifier::units_number( array_sum( $inv_counts ) ),
					'unclassified'   => $u['unmatched'],
				];
			}
		}

		$out['units_total']         = ZCC_Classifier::units_number( array_sum( $counts ) );
		$counts                     = array_map( [ 'ZCC_Classifier', 'units_number' ], $counts );
		$out['counts']              = $counts;
		$out['unclassified_amount'] = round( $out['unclassified_amount'], 2 );
		$out['counts_v2']           = self::to_item_keyed_v2( $counts, (array) ( $opts['item_ids'] ?? [] ) );
		return $out;
	}

	/**
	 * Build the Item Engine item_keyed_v2 envelope from a flat item_id => count map,
	 * so analytics branches on the shape discriminator, never by probing keys.
	 * $asked: the items a question named, so an item with none sold is still listed as asked for.
	 */
	public static function to_item_keyed_v2( array $counts, array $asked = [] ): array {
		global $wpdb;
		$asked = $asked ? array_values( $asked ) : array_keys( $counts );
		if ( is_object( $wpdb ) && class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'new_counts' ) ) {
			$env = ZDZ_Item_Engine::new_counts( $asked );
			foreach ( $counts as $item_id => $n ) {
				$env = ZDZ_Item_Engine::add_count( $env, $item_id, $n );
			}
			return $env;
		}
		// The same shape without the Item Engine.
		return [
			'shape'              => 'item_keyed_v2',
			'counts'             => array_map( [ 'ZCC_Classifier', 'units_number' ], $counts ),
			'counts_meta'        => [],
			'requested_item_ids' => $asked,
		];
	}

	/**
	 * Apply configured piece rates to counts and return a paycheck breakdown.
	 *
	 * Goes through the UNION of count keys and rate keys, joined on item id. A counted
	 * item with no rate is said, never paid as 0: `missing_rates` names it.
	 *
	 * @param array      $counts item_id => int|float
	 * @param array|null $rates  Optional override: item_id => { rate, unit }.
	 * @return array { lines, units_total, total_pay, missing_rates, dispositions }
	 */
	public static function compute_pay( array $counts, ?array $rates = null ): array {
		$rates = is_array( $rates ) ? $rates : ( class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::piece_rates() : [] );

		$lines         = [];
		$total         = 0.0;
		$units         = 0;
		$missing_rates = [];
		$dispositions  = [];

		// The union: every item that was counted OR has a rate. This is what keeps
		// counts and rates from drifting silently — a key in one but not the other
		// is surfaced, not swallowed.
		$item_ids = array_values( array_unique( array_merge( array_keys( $counts ), array_keys( $rates ) ) ) );

		foreach ( $item_ids as $item_id ) {
			$qty      = max( 0, ZCC_Classifier::units_number( $counts[ $item_id ] ?? 0 ) );
			$has_rate = isset( $rates[ $item_id ] );
			$rate     = $has_rate ? max( 0.0, (float) ( $rates[ $item_id ]['rate'] ?? 0 ) ) : null;

			if ( $qty > 0 && ! $has_rate ) {
				// Counted, and nobody said what it pays: said, never paid as 0.
				$missing_rates[] = $item_id;
				$disp = [
					'item_id' => $item_id,
					'qty'     => $qty,
					'reason'  => sprintf( /* translators: 1: a number of units, 2: a catalog item */ __( 'Units of "%2$s" counted: %1$s, but no piece rate is set, so this pay is not settled (it is not 0). Set a rate, or leave the item out.', 'zorderz' ), $qty, $item_id ),
				];
				$dispositions[] = $disp;
				if ( class_exists( 'ZCC_Audit' ) ) {
					ZCC_Audit::log( 'piece_rate_missing', $disp );
				}
				$lines[ $item_id ] = [ 'item_id' => $item_id, 'label' => self::item_label( $item_id ), 'qty' => $qty, 'rate' => null, 'pay' => null, 'unresolved' => true ];
				$units += $qty;
				continue;
			}

			$pay               = round( $qty * (float) $rate, 2 );
			$lines[ $item_id ] = [ 'item_id' => $item_id, 'label' => self::item_label( $item_id ), 'qty' => $qty, 'rate' => round( (float) $rate, 2 ), 'pay' => $pay, 'unresolved' => false ];
			$total            += $pay;
			$units            += $qty;
		}

		return [
			'lines'         => $lines,
			'units_total'   => ZCC_Classifier::units_number( $units ),
			'total_pay'     => round( $total, 2 ),
			'rates'         => $rates,
			'missing_rates' => $missing_rates,
			'dispositions'  => $dispositions,
			// A caller can assert on this: any unresolved line means the paycheck
			// is NOT trustworthy and must be fixed before payout.
			'resolved'      => empty( $missing_rates ),
		];
	}

	/**
	 * The invoices behind the paychecks of some days.
	 *
	 * @return array{counted:array[],waiting:array[],late:string} counted: paid off in these days; waiting: paid in part, by
	 *   the day they were made; late: how the look for invoices paid long after they were made went (ZCC_FreshBooks::get_paid_late()).
	 *   Nothing in them and ZCC_FreshBooks::last_error() set: they could not be read.
	 */
	public static function pay_invoices( string $date_start, string $date_end ): array {
		$out = [ 'counted' => [], 'waiting' => [], 'late' => '' ];
		foreach ( ZCC_FreshBooks::get_invoices( $date_start, $date_end ) as $inv ) {
			$out[ 'partial' === ZCC_Calc_Engine::resolve_pay_status( $inv ) ? 'waiting' : 'counted' ][] = $inv;
		}
		if ( '' !== ZCC_FreshBooks::last_error() ) {
			return $out;
		}
		foreach ( ZCC_FreshBooks::get_parts_past_due( $date_start, $date_end ) as $inv ) {
			$day = ZCC_FreshBooks::day_of( $inv, 'paid' );
			if ( $day >= $date_start && $day <= $date_end ) {
				$out['waiting'][] = $inv;
			}
		}
		list( $late, $out['late'] ) = ZCC_FreshBooks::get_paid_late( $date_start, $date_end );
		$out['counted']             = array_merge( $out['counted'], $late );
		return $out;
	}

	/**
	 * One person's piece-rate units in a window: only the jobs attributed to them, each on the day it was paid off.
	 *
	 * @return array { party_id, counts, counts_v2, units_total, invoice_count, invoices,
	 *   review (rows for ZCC_Review), withheld (item_id => units held for review), errors,
	 *   waiting: { text, invoices, labels: item id => its name } their jobs that are paid in part, null when there are none,
	 *   short: a sentence when jobs may be missing, else '' }
	 */
	public static function count_units_for_party( int $party_id, string $date_start, string $date_end ): array {
		$out = [
			'party_id'      => $party_id,
			'date_start'    => $date_start,
			'date_end'      => $date_end,
			'counts'        => [],
			'units_total'   => 0,
			'invoice_count' => 0,
			'invoices'      => [],
			'review'        => [],
			'withheld'      => [],
			'waiting'       => null,
			'short'         => '',
			'errors'        => [],
		];
		if ( $party_id <= 0 ) {
			$out['errors'][] = 'no_person';
			return $out;
		}
		if ( ! class_exists( 'ZCC_FreshBooks' ) || ! ZCC_FreshBooks::is_connected() ) {
			$out['errors'][]     = __( 'The billing system is not connected.', 'zorderz' );
			$out['fetch_failed'] = true;
			return $out;
		}
		$list = self::pay_invoices( $date_start, $date_end );
		if ( ! $list['counted'] && ! $list['waiting'] && '' !== ZCC_FreshBooks::last_error() ) {
			$out['errors'][]     = __( 'The invoices could not be loaded just now.', 'zorderz' );
			$out['fetch_failed'] = true;
			return $out;
		}
		$out['waiting'] = self::waiting( $party_id, $list['waiting'] );
		if ( 'failed' === $list['late'] ) {
			$out['short'] = __( 'The payments of these days could not be read just now, so a job that was paid off long after its invoice was made may be missing here. Work it out again in a minute.', 'zorderz' );
		} elseif ( 'refused' === $list['late'] ) {
			/* translators: %d: a number of days */
			$out['short'] = sprintf( __( 'The billing system does not let this site read payments, so a job that was paid off more than %d days after its invoice was made is not found.', 'zorderz' ), ZCC_Coverage::lookback_days() );
		}
		return self::tally_for_party( $party_id, $list['counted'], $out, '', 500, ZCC_Held::waits() );
	}

	/** Their jobs that are paid in part, with the pieces that will count: { text, invoices, labels }; null when there are none. */
	private static function waiting( int $party_id, array $invoices ): ?array {
		$t = $invoices ? self::tally_for_party( $party_id, $invoices ) : [ 'invoice_count' => 0 ];
		if ( ! $t['invoice_count'] ) {
			return null;
		}
		return [
			/* translators: 1: how many jobs, 2: how many pieces */
			'text'     => sprintf( _n( 'Not counted yet: %1$d job that is paid in part (pieces: %2$s). It counts on the day it is paid off.', 'Not counted yet: %1$d jobs that are paid in part (pieces: %2$s). Each counts on the day it is paid off.', $t['invoice_count'], 'zorderz' ), $t['invoice_count'], ZCC_Classifier::units_text( $t['units_total'] ) ),
			'invoices' => $t['invoices'],
			'labels'   => array_combine( array_keys( $t['counts'] ), array_map( static function ( $id ) { return self::item_label( (string) $id ); }, array_keys( $t['counts'] ) ) ),
		];
	}

	/**
	 * The pieces of an invoice as pay counts them: read with care from the month the business named for it, by the day it was
	 * paid. $as: 'careful' or 'plain', whatever the month (ZCC_Pieces_Check); '' by the month.
	 *
	 * @return array ZCC_Classifier::invoice_units()'s answer, and `at_site`: item id => pieces that were sold and are not paid
	 *               by the piece, because the work was done at the customer's place.
	 */
	public static function units_of( array $inv, string $as = '' ): array {
		$day   = ZCC_FreshBooks::day_of( $inv, 'paid' );
		$lines = (array) ( $inv['lines'] ?? [] );
		$lines = '' === $as ? ZCC_Goods::lines( $inv, 'pieces', $day ) : ( 'careful' === $as ? ZCC_Goods::with_care( $lines ) : $lines );
		$sold  = ZCC_Classifier::invoice_units( $lines );
		$paid  = ZCC_Goods::applies( 'site', $day ) ? ZCC_Classifier::invoice_units( $lines, [ 'ZCC_Goods', 'for_pay' ] ) : $sold;
		$site  = [];
		foreach ( $paid['units'] as $id => $n ) { // a piece that came back is not paid, wherever its line says that it was made
			$paid['units'][ $id ] = min( $n, $sold['units'][ $id ] ?? 0 );
		}
		$paid['units'] = array_filter( $paid['units'] );
		foreach ( $paid === $sold ? [] : $sold['units'] as $id => $n ) {
			$less = $n - ( $paid['units'][ $id ] ?? 0 );
			if ( $less > 0.0001 ) {
				$site[ $id ] = ZCC_Classifier::units_number( $less );
			}
		}
		return [ 'at_site' => $site ] + $paid;
	}

	/**
	 * The pure part of count_units_for_party(): attribution, Team Roles and counting over given invoices.
	 *
	 * @param string $as    units_of().
	 * @param int    $most  So many jobs are listed; all of them are counted.
	 * @param bool   $hold  Leave out the pieces that are in question, as a paycheck does (ZCC_Held).
	 */
	public static function tally_for_party( int $party_id, array $invoices, array $out = [], string $as = '', int $most = 500, bool $hold = false ): array {
		$out += [ 'party_id' => $party_id, 'counts' => [], 'units_total' => 0, 'invoice_count' => 0, 'invoices' => [], 'review' => [], 'withheld' => [], 'errors' => [] ];
		$out['returned'] = $out['returned_more'] = $out['at_site'] = [];
		$out['named_only'] = 0;
		$refused = 0;   // pieces in question that somebody decided not to pay
		$payable = self::payable_item_ids();
		$counts  = [];
		$roles   = self::team_roles_check();
		$out['team_roles'] = $roles;
		if ( 'unmarked' === $roles ) {
			$out['team_roles_note'] = __( 'Nobody is marked in Team Roles yet, so this sum is not checked against who can install each item.', 'zorderz' );
		}
		foreach ( $invoices as $inv ) {
			if ( ! is_array( $inv ) ) {
				continue;
			}
			$res = ZCC_Attribution::resolve( $inv, 'install' );
			if ( in_array( $res['status'], [ 'none', 'ambiguous' ], true ) ) {
				if ( self::has_payable_units( $inv, $payable, $as ) ) {
					$out['review'][] = ZCC_Attribution::review_row( $inv, $res );
				}
				continue;
			}
			if ( ! ZCC_Attribution::pays( $res, $party_id ) ) {
				continue;
			}
			$mine       = $res['items'][ $party_id ] ?? null; // null: every item on the job
			$inv_counts = [];
			$u          = self::units_of( $inv, $as );
			$is_mine    = static function ( string $item_id ) use ( $payable, $mine ): bool {
				return in_array( $item_id, $payable, true ) && ( ! is_array( $mine ) || in_array( $item_id, $mine, true ) );
			};
			$held       = static function ( string $item_id, $units, string $reason ) use ( $inv, $party_id ): array {
				return [
					'invoice_id'     => (int) ( $inv['invoice_id'] ?? 0 ),
					'invoice_number' => (string) ( $inv['invoice_number'] ?? '' ),
					'role'           => 'install',
					'status'         => 'held',
					'reason'         => $reason,
					'people'         => [ $party_id ],
					'codes'          => [],
					'item_id'        => $item_id,
					'units'          => ZCC_Classifier::units_number( $units ),
				];
			};
			foreach ( $u['booked_as_money'] as $row ) {
				if ( $is_mine( $row['item_id'] ) ) {
					$out['review'][] = $held( $row['item_id'], $row['quantity'], 'booked_as_money' );
				}
			}
			foreach ( $u['unclear'] as $row ) {
				foreach ( array_filter( $row['items'], $is_mine ) as $item_id ) {
					$out['review'][] = $held( $item_id, 0, 'unclear_number' );
				}
			}
			foreach ( [ 'returned', 'returned_more', 'at_site' ] as $k ) {
				foreach ( $u[ $k ] as $item_id => $n ) {
					if ( $is_mine( (string) $item_id ) ) {
						$out[ $k ][ $item_id ] = ZCC_Classifier::units_number( ( $out[ $k ][ $item_id ] ?? 0 ) + $n );
					}
				}
			}
			foreach ( $u['named_only'] as $item_id => $n ) {
				$out['named_only'] += $is_mine( (string) $item_id ) ? $n : 0;
			}
			$asks = [];   // item id => [ pieces in question, the questions ]
			foreach ( $hold ? $u['look'] : [] as $row ) {
				foreach ( $row['items'] as $item_id => $n ) {
					$asks[ $item_id ][0]   = ( $asks[ $item_id ][0] ?? 0 ) + $n;
					$asks[ $item_id ][1][] = [ 'ask' => 'goods', 'description' => $row['line'], 'amount' => $row['amount'], 'look' => $row['look'], 'n' => $n ];
				}
			}
			foreach ( $hold ? $u['units'] : [] as $item_id => $n ) {   // refused before, and nothing is in question on them now
				if ( $n > 0 && ! isset( $asks[ $item_id ] ) && ZCC_Held::refused( ZCC_Held::key( $party_id, (int) ( $inv['invoice_id'] ?? 0 ), (string) $item_id ) ) ) {
					$asks[ $item_id ] = [ $n, [] ];
				}
			}
			foreach ( $asks as $item_id => list( $n, $questions ) ) {
				$item_id = (string) $item_id;
				$stand   = $is_mine( $item_id ) ? ZCC_Held::stands( ZCC_Held::key( $party_id, (int) ( $inv['invoice_id'] ?? 0 ), $item_id ), $questions, (string) ( $inv['invoice_number'] ?? '' ) ) : [];
				if ( ! $stand || ! $stand['questions'] || 'pay' === ( $stand['said']['say'] ?? '' ) ) {
					continue;
				}
				$n                        = min( $n, $u['units'][ $item_id ] ?? 0 );
				$u['units'][ $item_id ]   = ( $u['units'][ $item_id ] ?? 0 ) - $n;
				if ( null === $stand['said'] ) {
					$out['withheld'][ $item_id ] = ZCC_Classifier::units_number( ( $out['withheld'][ $item_id ] ?? 0 ) + $n );
					$out['review'][]             = $held( $item_id, $n, 'check_count' ) + [ 'asked' => $stand['asked'], 'asks' => ZCC_Held::kinds( $stand['questions'] ) ];
				} else {
					$refused += $n;
				}
			}
			foreach ( array_filter( $u['units'] ) as $item_id => $qty ) {
				$item_id = (string) $item_id;
				if ( ! $is_mine( $item_id ) ) {
					continue;
				}
				if ( 'unmarked' !== $roles && ! self::marked_can_install( $party_id, $item_id ) ) {
					$out['withheld'][ $item_id ] = ZCC_Classifier::units_number( ( $out['withheld'][ $item_id ] ?? 0 ) + $qty );
					$out['review'][]             = $held( $item_id, $qty, 'not_marked' );
					continue;
				}
				$counts[ $item_id ]     = ( $counts[ $item_id ] ?? 0 ) + $qty;
				$inv_counts[ $item_id ] = $qty;
			}
			if ( ! $inv_counts ) {
				continue;
			}
			$out['invoice_count']++;
			if ( count( $out['invoices'] ) < $most ) {
				$out['invoices'][] = [
					'invoice_number' => (string) ( $inv['invoice_number'] ?? '' ),
					'customer_name'  => (string) ( $inv['customer_name'] ?? '' ),
					'date'           => (string) ( $inv['date_completed'] ?? '' ),
					'date_paid'      => substr( (string) ( $inv['date_paid'] ?? '' ), 0, 10 ),
					'counts'         => array_map( [ 'ZCC_Classifier', 'units_number' ], $inv_counts ),
					'units'          => ZCC_Classifier::units_number( array_sum( $inv_counts ) ),
				];
			}
		}
		$out['units_total'] = ZCC_Classifier::units_number( array_sum( $counts ) );
		$counts             = array_map( [ 'ZCC_Classifier', 'units_number' ], $counts );
		$out['counts']      = $counts;
		$out['counts_v2']   = self::to_item_keyed_v2( $counts );
		$out['count_notes'] = self::count_notes( $out );
		if ( $refused > 0 ) {
			/* translators: %s: how many pieces */
			$out['count_notes'][] = sprintf( __( 'Looked at by an administrator, and not counted: %s.', 'zorderz' ), ZCC_Classifier::units_text( $refused ) );
		}
		return $out;
	}

	/** What a paycheck's count left out, in sentences for the person who is paid and the one who pays. None when nothing was. */
	private static function count_notes( array $out ): array {
		$notes = [];
		$site  = ZCC_Classifier::units_number( array_sum( $out['at_site'] ) );
		$back  = ZCC_Classifier::units_number( array_sum( $out['returned'] ) );
		$more  = ZCC_Classifier::units_number( array_sum( $out['returned_more'] ) );
		if ( $site > 0 ) {
			/* translators: %s: how many pieces */
			$notes[] = sprintf( __( 'Done at the customer’s place, so not counted here: %s.', 'zorderz' ), ZCC_Classifier::units_text( $site ) );
		}
		if ( $back > 0 ) {
			/* translators: %s: how many pieces */
			$notes[] = sprintf( __( 'Taken back on their own invoice, so not counted: %s.', 'zorderz' ), ZCC_Classifier::units_text( $back ) );
		}
		if ( $more > 0 ) {
			/* translators: %s: how many pieces */
			$notes[] = sprintf( __( 'Taken back on an invoice that did not sell them, and not subtracted here: %s.', 'zorderz' ), ZCC_Classifier::units_text( $more ) );
		}
		if ( $out['named_only'] > 0 ) {
			/* translators: %d: how many invoice lines */
			$notes[] = sprintf( _n( '%d line names an item at no price and gives no number in brackets, so it is not counted. If a piece was made for it, write the number in the line: (1).', '%d lines name an item at no price and give no number in brackets, so they are not counted. If a piece was made for one, write the number in the line: (1).', $out['named_only'], 'zorderz' ), $out['named_only'] );
		}
		return $notes;
	}

	/** One person's paycheck for a window: their attributed units × the configured rates. */
	public static function run_paycheck_for_party( int $party_id, string $date_start, string $date_end ): array {
		$result             = self::count_units_for_party( $party_id, $date_start, $date_end );
		$result['paycheck'] = self::compute_pay( $result['counts'] );
		if ( ! empty( $result['review'] ) && class_exists( 'ZCC_Review' ) ) {
			ZCC_Review::note( $result['review'] );
		}
		return $result;
	}

	/**
	 * Does Team Roles decide piece pay here?
	 *
	 *   'on'       Team Roles is in use: at least one mark exists. Every unit is checked.
	 *   'unmarked' Team Roles is active and nobody has been marked yet. The check is skipped
	 *              (it would withhold every unit) and the pay screen says so.
	 *   'off'      Team Roles does not say (not installed). Units are still asked of
	 *              `zdz_person_can_do`, which passes when nothing answers.
	 *
	 * Team Roles answers `zdz_team_roles_in_use` with true or false.
	 */
	public static function team_roles_check(): string {
		$in_use = apply_filters( 'zdz_team_roles_in_use', null );
		if ( null === $in_use ) {
			return 'off';
		}
		return $in_use ? 'on' : 'unmarked';
	}

	/**
	 * Is this person marked able to install this item? Asked of Team Roles when it is active
	 * (`zdz_person_can_do`); with no Team Roles answer there is nothing to check.
	 */
	public static function marked_can_install( int $party_id, string $item_id ): bool {
		$ans = apply_filters( 'zdz_person_can_do', null, $party_id, $item_id, 'install' );
		if ( null === $ans ) {
			return true;
		}
		if ( is_array( $ans ) ) {
			return ! empty( $ans['can'] );
		}
		return (bool) $ans;
	}

	private static function has_payable_units( array $inv, array $payable, string $as ): bool {
		$u = self::units_of( $inv, $as );
		return (bool) array_intersect( array_map( 'strval', array_merge( array_keys( $u['units'] ), array_column( $u['booked_as_money'], 'item_id' ), ...array_column( $u['unclear'], 'items' ) ) ), $payable );
	}

	/** Friendly label for an item id (from the Item Engine; humanized fallback). */
	private static function item_label( string $item_id ): string {
		$item = zcc_item_get( $item_id );
		$name = is_array( $item ) ? trim( (string) ( $item['display_name'] ?? $item['name'] ?? '' ) ) : '';
		if ( '' !== $name ) {
			return $name;
		}
		return ucwords( str_replace( [ '-', '_' ], ' ', $item_id ) );
	}
}
