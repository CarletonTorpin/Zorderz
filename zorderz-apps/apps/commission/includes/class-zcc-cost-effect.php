<?php
/**
 * ZCC_Cost_Effect: what a change of one item's cost does to the commissions that are not locked, in words.
 *
 * A commission that is not locked is worked out again whenever somebody opens it, so a cost that is changed today can change a
 * month that was looked at long ago. Whoever changes a cost is told so at once: which open months have the item on their
 * lines, on how many invoices, and how much the costs there go up or down. A cost that begins with a month leaves the months
 * before it alone.
 *
 * It reads the lines the ledger keeps (ZCC_Ledger), as they were last worked out, and writes nothing. Costs that go by a size
 * or by the price are worked out from what the line says; where that cannot be done, the invoice is counted and no sum is
 * given for it. For administrators who may see costs.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Cost_Effect {

	/** So many rows of open months are read; a longer list is said to be longer. */
	const MOST = 3000;

	/** So many months are named. */
	const MONTHS = 6;

	/**
	 * The open lines of an item, by month.
	 *
	 * @return array{months:array<string,array{invoices:int,lines:array[]}>,more:bool}  lines: { amount, quantity, size, day }
	 */
	public static function open_lines( string $item_id ): array {
		$out  = [ 'months' => [], 'more' => false ];
		$rows = ZCC_Ledger::open_rows( '"' . $item_id . '"', self::MOST );
		foreach ( $rows as $r ) {
			$mine = [];
			foreach ( (array) json_decode( (string) $r['detail_json'], true ) as $l ) {
				if ( ! is_array( $l ) || (float) ( $l['amount'] ?? 0 ) <= 0.005 ) {
					continue;
				}
				$n = ( $l['item_id'] ?? '' ) === $item_id && empty( $l['parts'] ) ? (float) ( $l['quantity'] ?? 1 ) : (float) ( $l['parts'][ $item_id ] ?? 0 );
				$n += (float) ( $l['also'][ $item_id ] ?? 0 );
				if ( $n > 0 ) {
					$mine[] = [ 'amount' => (float) $l['amount'], 'quantity' => $n, 'size' => is_array( $l['size'] ?? null ) ? [ 'w' => (float) $l['size'][0], 'h' => (float) $l['size'][1] ] : (array) ZCC_Line_Size::of( [ 'description' => (string) ( $l['description'] ?? '' ) ] ) ];
				}
			}
			if ( $mine ) {
				$month                                = (string) $r['period_key'];
				$out['months'][ $month ]              = $out['months'][ $month ] ?? [ 'invoices' => 0, 'lines' => [] ];
				$out['months'][ $month ]['invoices'] += 1;
				$out['months'][ $month ]['lines']     = array_merge( $out['months'][ $month ]['lines'], $mine );
			}
		}
		$out['more'] = count( $rows ) >= self::MOST;
		ksort( $out['months'], SORT_STRING );
		return $out;
	}

	/** What a cost comes to for these lines in this month; null when one of them cannot be worked out. */
	private static function sum( string $item_id, array $lines, string $month ): ?float {
		$sum = 0.0;
		foreach ( $lines as $l ) {
			$r = ZCC_Cost_Book::resolve_cost_detailed( $item_id, $l['quantity'], $l['amount'], $l['size'], $month . '-01' );
			if ( $r['no_size'] || $r['missing'] ) {
				return null;
			}
			$sum += ZCC_Cost_Book::apply_sanity_cap( (float) $r['cost'], $l['amount'] )['cost'];
		}
		return round( $sum, 2 );
	}

	/** What the costs of the open lines come to now, by month: asked before a change and after it. */
	public static function sums( string $item_id, array $open ): array {
		$out = [];
		foreach ( $open['months'] as $month => $m ) {
			$out[ $month ] = self::sum( $item_id, $m['lines'], (string) $month );
		}
		return $out;
	}

	/** The difference in sentences for the person who made it. */
	public static function words( array $open, array $before, array $after ): string {
		$said = [];
		$same = 0;
		foreach ( array_reverse( $open['months'], true ) as $month => $m ) {
			$a = $before[ $month ] ?? null;
			$b = $after[ $month ] ?? null;
			if ( null !== $a && null !== $b && abs( $b - $a ) < 0.005 ) {
				$same++;
				continue;
			}
			$name = ZCC_Month_Lock::month_name( (string) $month );
			if ( null === $a || null === $b ) {
				/* translators: 1: a month, 2: how many invoices */
				$said[] = sprintf( __( '%1$s (invoices: %2$d)', 'zorderz' ), $name, $m['invoices'] );
			} else {
				/* translators: 1: a month, 2: an amount, 3: how many invoices */
				$said[] = sprintf( $b > $a ? __( '%1$s: costs %2$s higher (invoices: %3$d)', 'zorderz' ) : __( '%1$s: costs %2$s lower (invoices: %3$d)', 'zorderz' ), $name, ZDZ_Business_Profile::money( abs( $b - $a ), 2 ), $m['invoices'] );
			}
		}
		// What waits for a person (ZCC_Held) is in no month that was worked out, so it is said beside them.
		$first = ZCC_Held::waits() && 1 === count( ZCC_Cost_Book::entries() ) ? __( 'It is the first cost that is kept here: from now on a sale waits for a person when a line of it has a cost that nobody knows.', 'zorderz' ) : '';
		if ( ! $said ) {
			return '' !== $first ? $first : trim( __( 'No month that is not locked changes by it, as far as commissions were worked out.', 'zorderz' ) . ' ' . ( ZCC_Held::waits() ? __( 'A sale that waits because of a cost is worked out again when its month is opened.', 'zorderz' ) : '' ) );
		}
		$more = count( $said ) - self::MONTHS;
		/* translators: %s: months, each with what changes */
		return sprintf( __( 'Months that are not locked change by it, the next time they are opened. %s.', 'zorderz' ), implode( '; ', array_slice( $said, 0, self::MONTHS ) ) )
			/* translators: %d: how many more months */
			. ( $more > 0 ? ' ' . sprintf( __( 'And %d more.', 'zorderz' ), $more ) : '' )
			. ( $open['more'] ? ' ' . __( 'There are more invoices than were looked at.', 'zorderz' ) : '' )
			. ( '' !== $first ? ' ' . $first : '' );
	}
}
