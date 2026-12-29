<?php
/**
 * ZCC_Pieces_Check: the pieces of a pay sheet counted once more, with care (ZCC_Goods), beside the count that pay uses.
 *
 * Pay per piece is money somebody is owed, so nobody should have to trust another way of counting unseen. Whoever pays sees
 * both counts for the days of the sheet: each kind of piece, the difference, what each count comes to at today's rates, the
 * jobs that were counted differently, and the lines whose words do not settle how many there are, for a person to read. Pay goes on
 * with its own count until the business names the month from which it goes by the careful one (settings tab "Goods on
 * invoices").
 *
 * It is made from the same invoices as the sheet, after it, and changes nothing in it. Only whoever pays is given it: the
 * route (ZCC_REST::pay()) asks for it for nobody else.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Pieces_Check {

	/** With more jobs than this the sums are given, and shorter days are asked for to see the jobs. */
	const MOST_JOBS = 500;

	/** So many lines to read are sent; the number of all of them is said. */
	const MOST_LINES = 200;

	const LINE_LENGTH = 160;

	/**
	 * Both counts for one person and some normalised invoices, those of the pay sheet.
	 *
	 * @return array|null null when there is nothing to say: both agree on every job, and no line has to be read. Else {
	 *   kinds: list of { item_id, label, now, careful }, pay_now, pay_careful (null: a rate is missing),
	 *   jobs:  list of { invoice_number, customer_name, now: { item id => pieces }, careful: the same, pay } where the two
	 *          differ, the largest difference in pay first; many: true when there are more jobs than are listed,
	 *   lines: list of { invoice_number, customer_name, text, why }, lines_count: how many there are,
	 *   labels: { item id => its name },
	 *   used:  'plain', 'careful', or 'both': the count that pay uses for these invoices
	 * }
	 */
	public static function beside( int $party_id, array $invoices ): ?array {
		$most    = self::MOST_JOBS + 1;
		$hold    = ZCC_Held::waits();   // as the sheet does it
		$now     = ZCC_Installer_Pay::tally_for_party( $party_id, $invoices, [], '', $most, $hold );
		$careful = ZCC_Installer_Pay::tally_for_party( $party_id, $invoices, [], 'careful', $most, $hold );
		$many    = max( $now['invoice_count'], $careful['invoice_count'] ) > self::MOST_JOBS;
		$rates   = ZDZ_Compensation::piece_rates();
		$read    = self::to_read( $party_id, $invoices );
		$jobs    = self::jobs( $now['invoices'], $careful['invoices'], $rates );
		if ( ! $jobs && ! $read && $now['counts'] == $careful['counts'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- the same pieces, whatever their order
			return null;
		}
		$ids    = array_values( array_unique( array_map( 'strval', array_merge( array_keys( $now['counts'] ), array_keys( $careful['counts'] ) ) ) ) );
		$labels = [];
		foreach ( $ids as $id ) {
			$labels[ $id ] = (string) ( zcc_item_get( $id )['display_name'] ?? $id );
		}
		$with = 0;
		foreach ( $invoices as $inv ) {
			$with += is_array( $inv ) && ZCC_Goods::applies( 'pieces', ZCC_FreshBooks::day_of( $inv, 'paid' ) ) ? 1 : 0;
		}
		return [
			'kinds'       => array_map( static function ( $id ) use ( $now, $careful, $labels ) { return [ 'item_id' => $id, 'label' => $labels[ $id ], 'now' => $now['counts'][ $id ] ?? 0, 'careful' => $careful['counts'][ $id ] ?? 0 ]; }, $ids ),
			'pay_now'     => self::pay( $now['counts'], $rates ),
			'pay_careful' => self::pay( $careful['counts'], $rates ),
			'jobs'        => $many ? [] : $jobs,
			'many'        => $many,
			'lines'       => array_slice( $read, 0, self::MOST_LINES ),
			'lines_count' => count( $read ),
			'labels'      => (object) $labels,
			'used'        => 0 === $with ? 'plain' : ( count( $invoices ) === $with ? 'careful' : 'both' ),
		];
	}

	/** What so many pieces come to; null when one of them has no rate. */
	private static function pay( array $counts, array $rates ): ?float {
		$sum = 0.0;
		foreach ( $counts as $id => $n ) {
			if ( $n > 0 && ! isset( $rates[ $id ] ) ) {
				return null;
			}
			$sum += round( $n * (float) ( $rates[ $id ]['rate'] ?? 0 ), 2 );
		}
		return round( $sum, 2 );
	}

	/** The jobs that the two count differently. */
	private static function jobs( array $now, array $careful, array $rates ): array {
		$all = [];
		foreach ( [ 'now' => $now, 'careful' => $careful ] as $k => $rows ) {
			foreach ( $rows as $r ) {
				$n                 = (string) $r['invoice_number'];
				$all[ $n ]         = $all[ $n ] ?? [ 'invoice_number' => $n, 'customer_name' => (string) $r['customer_name'], 'now' => [], 'careful' => [] ];
				$all[ $n ][ $k ]   = $r['counts'];
			}
		}
		$out = [];
		foreach ( $all as $job ) {
			if ( $job['now'] == $job['careful'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- as above
				continue;
			}
			$a          = self::pay( $job['now'], $rates );
			$b          = self::pay( $job['careful'], $rates );
			$out[]      = [ 'pay' => null === $a || null === $b ? null : round( $b - $a, 2 ), 'now' => (object) $job['now'], 'careful' => (object) $job['careful'] ] + $job;
		}
		usort( $out, static function ( $x, $y ) { return abs( (float) $y['pay'] ) <=> abs( (float) $x['pay'] ) ?: strnatcmp( $y['invoice_number'], $x['invoice_number'] ); } );
		return $out;
	}

	/** The lines of this person's jobs whose number a person has to settle, about something that is paid by the piece. */
	private static function to_read( int $party_id, array $invoices ): array {
		$payable = array_flip( ZCC_Installer_Pay::payable_item_ids() );
		$out     = [];
		foreach ( $invoices as $inv ) {
			if ( ! is_array( $inv ) || ! ZCC_Attribution::pays( ZCC_Attribution::resolve( $inv, 'install' ), $party_id ) ) {
				continue;
			}
			$lines = array_values( array_filter( ZCC_Goods::with_care( (array) ( $inv['lines'] ?? [] ) ), 'is_array' ) );
			foreach ( ZCC_Goods::applies( 'site', ZCC_FreshBooks::day_of( $inv, 'paid' ) ) ? ZCC_Goods::for_pay( $lines ) : ZCC_Classifier::classify_lines( $lines ) as $i => $c ) {
				if ( ! empty( $c['no_goods'] ) && ! isset( $c['worked_on'] ) ) {
					continue;   // done at the customer's place: nothing to pay by the piece, so nothing to settle
				}
				$about = array_flip( array_map( 'strval', array_merge( [ (string) ( $c['item_id'] ?? '' ), (string) ( $c['worked_on'] ?? '' ) ], (array) ( $c['unclear'] ?? [] ), (array) ( $c['look_at'] ?? [] ), array_keys( $c['parts'] ?? [] ) ) ) );
				$why   = '';
				if ( '' !== (string) ( $c['look'] ?? '' ) ) {
					$why = ZCC_Goods::look_text( $c['look'], (array) $c['look_at'] );
				} elseif ( ! empty( $c['unclear'] ) && abs( (float) ( $lines[ $i ]['amount'] ?? 0 ) ) > ZCC_Classifier::NO_MONEY ) {
					$why = __( 'How many it sells can be read two ways, or it may not sell them, so it counts no piece.', 'zorderz' );
				}
				if ( '' !== $why && array_intersect_key( $about, $payable ) ) {
					$text  = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $lines[ $i ]['description'] ?? '' ) ) );
					$out[] = [ 'invoice_number' => (string) ( $inv['invoice_number'] ?? '' ), 'customer_name' => (string) ( $inv['customer_name'] ?? '' ), 'text' => mb_strlen( $text ) > self::LINE_LENGTH ? mb_substr( $text, 0, self::LINE_LENGTH ) . '…' : $text, 'why' => $why ];
				}
			}
		}
		return $out;
	}
}
