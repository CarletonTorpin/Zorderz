<?php
/**
 * ZCC_Coverage: is every invoice of a period somebody's, and could a late payment have been missed?
 *
 * It counts invoices and gives one amount, the total of those that name nobody. It reads no rate, no cost, and no plan, and
 * it names no person, so it cannot show what somebody earns. It is made from invoices that were read already and changes
 * nothing: no figure of Commission depends on it.
 *
 * That one amount is what the whole company billed, so it is shown to administrators only (the Coverage tab, and the
 * route `commission/coverage`): never in the chat, an email or on the shared device.
 *
 * THE LOOK-BACK. Commission goes by the day an invoice was PAID, and the billing system is asked for the invoices ISSUED
 * from so many days before the period. An invoice paid later than that after it was issued is not among them. A commission
 * figure and pay by the piece look for it by its payment (ZCC_FreshBooks::get_paid_late()); a count does not. The gauge here
 * says how close the period came.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Coverage {

	/** How many days before a period its invoices are read from, until an administrator says otherwise. */
	const LOOKBACK_DEFAULT = 75;

	/** The setting (Commission settings, "Reading invoices"; an Identity Pack's rules file, commission.lookback_days). */
	const LOOKBACK_OPTION = 'zcc_payment_lookback';

	/** The look-back in whole days, at least 1. The filter `zcc_payment_lookback_days` has the last word. */
	public static function lookback_days(): int {
		$set = function_exists( 'get_option' ) ? (int) get_option( self::LOOKBACK_OPTION, 0 ) : 0;
		$d   = (int) apply_filters( 'zcc_payment_lookback_days', $set > 0 ? $set : self::LOOKBACK_DEFAULT );
		return $d > 0 ? $d : self::LOOKBACK_DEFAULT;
	}

	/**
	 * The figures for some invoices, as ZCC_FreshBooks::get_invoices() gives them.
	 *
	 * @param array  $invoices Normalised invoices.
	 * @param string $as_of    'YYYY-MM-DD', the day an unpaid invoice is measured to; '' is today.
	 * @return array{ fetched:int, attributed:int, unattributed:int, unattributed_rev:float, by_estimate:int, initials_only:int,
	 *   lookback_days:int, gap_near_floor:int, gap_over_floor:int, max_gap_days:int }
	 *   by_estimate: of the unattributed, those that go to the salesperson of their estimate, where the business counts that.
	 *   initials_only: of the unattributed, those whose text holds one person's initials without brackets: a code that was
	 *   written another way, for a person to look at. gap_near_floor: paid in the last fifth of the look-back.
	 */
	public static function snapshot( array $invoices, string $as_of = '' ): array {
		$back  = self::lookback_days();
		$today = self::day( '' !== $as_of ? $as_of : ( function_exists( 'current_time' ) ? current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' ) ) );
		$out   = [
			'fetched'          => 0,
			'attributed'       => 0,
			'unattributed'     => 0,
			'unattributed_rev' => 0.0,
			'by_estimate'      => 0,
			'initials_only'    => 0,
			'lookback_days'    => $back,
			'gap_near_floor'   => 0,
			'gap_over_floor'   => 0,
			'max_gap_days'     => 0,
		];
		$estimate = class_exists( 'ZCC_Attribution' ) && ZCC_Attribution::by_estimate();
		if ( $estimate ) {
			ZCC_Attribution::ready( $invoices );
		}
		foreach ( $invoices as $inv ) {
			if ( ! is_array( $inv ) ) {
				continue;
			}
			$out['fetched']++;
			if ( array_filter( array_map( 'strval', (array) ( $inv['salesperson_codes'] ?? [] ) ), 'strlen' ) ) {
				$out['attributed']++;
			} else {
				$out['unattributed']++;
				$out['unattributed_rev'] += (float) ( $inv['total_amount'] ?? $inv['gross_billed'] ?? 0 );
				$out['by_estimate']      += $estimate && 'estimate' === ZCC_Attribution::resolve( $inv, 'sale' )['source'] ? 1 : 0;
				$out['initials_only']    += '' !== (string) ( $inv['initials_only'] ?? '' ) ? 1 : 0;
			}
			$issued = self::day( (string) ( $inv['date_completed'] ?? '' ) );
			$paid   = self::day( (string) ( $inv['date_paid'] ?? '' ) ) ?? $today;
			if ( null === $issued || null === $paid ) {
				continue;
			}
			$gap                 = max( 0, $paid - $issued );
			$out['max_gap_days'] = max( $out['max_gap_days'], $gap );
			if ( $gap > $back ) {
				$out['gap_over_floor']++;
			} elseif ( $gap >= (int) floor( $back * 0.8 ) ) {
				$out['gap_near_floor']++;
			}
		}
		$out['unattributed_rev'] = round( $out['unattributed_rev'], 2 );
		return $out;
	}

	/** A date's leading 'YYYY-MM-DD' as a whole number of days, or null. The time zone does not matter to it. */
	private static function day( string $date ): ?int {
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', trim( $date ), $m ) ? (int) floor( gmmktime( 0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1] ) / 86400 ) : null;
	}
}
