<?php
/**
 * ZCC_Review — the money nobody is paid on until a person looks.
 *
 * An invoice whose sale or job has no attribution, or people its records disagree on, is a
 * review item (ZCC_Attribution). So are units held back because an installer is not marked
 * able to install an item. Each is kept here until an administrator settles it (an override
 * row, a recorded installer, a Team Roles mark) or dismisses it. And so is a sale of somebody that has something in question
 * (ZCC_Held): it is kept for each person it waits for, and goes by itself once a statement finds nothing in question. One
 * that was settled after its month had been locked stays until that month is locked again: nothing else would bring it up.
 *
 * One option (`zcc_review_items`, not autoloaded): key "role:invoice_id[:item]", or "held:invoice_id:person", => { the
 * review row (ids, invoice number, reason, people ids, codes), first_seen, last_seen }; one in question has `asks`, the kinds
 * of its questions, `asked`, what a decision on them belongs to, and `month`. No
 * customer name, address or amount is kept. Writes happen only when something is new, so a
 * calculation that finds nothing new writes nothing.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Review {

	const OPTION = 'zcc_review_items';

	/** So many are kept, the ones that were seen last. What is in question on a sale never falls out. */
	const MAX = 500;

	public static function key( array $row ): string {
		if ( 'held' === ( $row['role'] ?? '' ) ) {
			return 'held:' . (int) ( $row['invoice_id'] ?? 0 ) . ':' . (int) ( $row['people'][0] ?? 0 );
		}
		$k = (string) ( $row['role'] ?? 'sale' ) . ':' . (int) ( $row['invoice_id'] ?? 0 );
		if ( ! empty( $row['item_id'] ) ) {
			$k .= ':' . sanitize_key( (string) $row['item_id'] );
		}
		return $k;
	}

	/** Why an item waits, in words: a sale in question says what kind of question it is. */
	public static function why( array $row ): string {
		if ( 'held' !== ( $row['role'] ?? '' ) || empty( $row['asks'] ) ) {
			return ZCC_Attribution::reason_text( (string) ( $row['reason'] ?? '' ) );
		}
		return implode( ' ', array_map( [ 'ZCC_Held', 'kind_text' ], (array) $row['asks'] ) );
	}

	public static function open(): array {
		$v = function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [];
		return is_array( $v ) ? $v : [];
	}

	/** A row as it is kept: ids, numbers, and words of this app, and nothing else. */
	private static function as_kept( array $r, int $first_seen ): array {
		return [
			'invoice_id'     => (int) $r['invoice_id'],
			'invoice_number' => substr( (string) ( $r['invoice_number'] ?? '' ), 0, 40 ),
			'estimate_number' => substr( (string) ( $r['estimate_number'] ?? '' ), 0, 40 ),
			'role'           => (string) ( $r['role'] ?? 'sale' ),
			'reason'         => sanitize_key( (string) ( $r['reason'] ?? '' ) ),
			'people'         => array_map( 'intval', (array) ( $r['people'] ?? [] ) ),
			'codes'          => array_map( 'strval', (array) ( $r['codes'] ?? [] ) ),
			'item_id'        => sanitize_key( (string) ( $r['item_id'] ?? '' ) ),
			'units'          => class_exists( 'ZCC_Classifier' ) ? ZCC_Classifier::units_number( $r['units'] ?? 0 ) : (int) ( $r['units'] ?? 0 ),
			'first_seen'     => $first_seen,
			'last_seen'      => time(),
		] + ( preg_match( '/^\d{4}-\d{2}$/D', (string) ( $r['month'] ?? '' ) ) ? [ 'month' => $r['month'] ] : [] ) + ( empty( $r['shared'] ) ? [] : [ 'shared' => true ] )
			+ ( isset( $r['asked'] ) ? [ 'asked' => (string) $r['asked'], 'asks' => array_map( 'sanitize_key', (array) ( $r['asks'] ?? [] ) ) ] : [] );
	}

	/**
	 * Note review rows. Only new keys (or a changed reason) are written.
	 *
	 * @return int How many rows were new.
	 */
	public static function note( array $rows ): int {
		$all  = self::open();
		$new  = 0;
		$now  = time();
		$dirt = false;
		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) || (int) ( $r['invoice_id'] ?? 0 ) <= 0 ) {
				continue;
			}
			$k = self::key( $r );
			if ( isset( $all[ $k ] ) && ( $all[ $k ]['reason'] ?? '' ) === ( $r['reason'] ?? '' ) && ( $all[ $k ]['asked'] ?? '' ) === ( $r['asked'] ?? '' )
				&& ( $all[ $k ]['month'] ?? '' ) === ( $r['month'] ?? '' ) && ( $all[ $k ]['codes'] ?? [] ) === array_map( 'strval', (array) ( $r['codes'] ?? [] ) ) && ! empty( $all[ $k ]['shared'] ) === ! empty( $r['shared'] ) ) {
				continue;
			}
			if ( ! isset( $all[ $k ] ) ) {
				$new++;
			}
			$all[ $k ] = self::as_kept( $r, (int) ( $all[ $k ]['first_seen'] ?? $now ) );
			$dirt = true;
		}
		if ( $dirt ) {
			if ( count( $all ) > self::MAX ) {
				$keep = array_filter( $all, [ __CLASS__, 'must_stay' ] );
				$rest = array_diff_key( $all, $keep );
				uasort( $rest, static function ( $a, $b ) {
					return (int) $b['last_seen'] - (int) $a['last_seen'];
				} );
				$all = $keep + array_slice( $rest, 0, max( 0, self::MAX - count( $keep ) ), true );
			}
			update_option( self::OPTION, $all, false );
		}
		return $new;
	}

	/** What is in question on a sale, and what has to be locked, does not make room for others. */
	private static function must_stay( array $row ): bool {
		return 'held' === ( $row['role'] ?? '' ) || ! empty( $row['asked'] );
	}

	/**
	 * What a statement of one person found in question, and what it found in order. A sale that is in the figure, or refused, is
	 * not in question any more, and one that is not theirs any more is not their matter. But when its month is over and has
	 * to be locked, it has to be locked with it, and stays on the list until it is: the question can have gone away by itself, and whoever
	 * opened the month need not be the one who pays.
	 *
	 * @param array $calc ZCC_Statement::work_out()'s answer: held, refused, invoices, months, and ids, all their sales in them.
	 */
	public static function note_held( int $party_id, array $calc ): void {
		$all  = self::open();
		$now  = $all;
		$open = [];   // invoice => is something of it in the figure, and not locked?
		foreach ( (array) ( $calc['invoices'] ?? [] ) as $inv ) {
			$id          = (int) ( $inv['invoice_id'] ?? 0 );
			$open[ $id ] = ! empty( $open[ $id ] ) || 'finalized' !== ( $inv['ledger_status'] ?? '' );
		}
		$refused = array_column( (array) ( $calc['refused'] ?? [] ), 'invoice_id' );
		foreach ( $all as $k => $r ) {
			$id = (int) ( $r['invoice_id'] ?? 0 );
			if ( 'held' !== ( $r['role'] ?? '' ) || (int) ( $r['people'][0] ?? 0 ) !== $party_id ) {
				continue;
			}
			$month = (string) ( $r['month'] ?? '' );
			if ( ! empty( $open[ $id ] ) && ! in_array( $id, $refused, true ) ) {
				if ( 'to_lock' !== ( $r['reason'] ?? '' ) ) {
					unset( $now[ $k ] );
					if ( ZCC_Held::needs_lock( $party_id, $month ) ) {
						$now[ $k ] = self::as_to_lock( $r );
					}
				}
			} elseif ( isset( $open[ $id ] ) || in_array( $id, $refused, true ) || ( in_array( $month, (array) ( $calc['months'] ?? [] ), true ) && ! in_array( $id, (array) ( $calc['ids'] ?? [ $id ] ), true ) ) ) {
				unset( $now[ $k ] );
			}
		}
		if ( $now !== $all ) {
			update_option( self::OPTION, $now, false );
		}
		self::note( array_map( static function ( $h ) use ( $party_id ) {
			return [ 'invoice_id' => $h['invoice_id'], 'invoice_number' => $h['invoice_number'], 'role' => 'held', 'reason' => 'in_question', 'people' => [ $party_id ], 'codes' => $h['codes'] ?? [], 'shared' => ! empty( $h['shared'] ), 'asks' => ZCC_Held::kinds( $h['questions'] ), 'asked' => $h['asked'], 'month' => $h['month'] ?? '' ];
		}, (array) ( $calc['held'] ?? [] ) ) );
	}

	private static function as_to_lock( array $row ): array {
		return [ 'reason' => 'to_lock', 'last_seen' => time() ] + array_diff_key( $row, [ 'asked' => 1, 'asks' => 1 ] );
	}

	/** A sale is settled, and has to be locked with its month: it stays on the list until then. */
	public static function to_lock( int $party_id, array $item ): void {
		$row         = [ 'role' => 'held', 'people' => [ $party_id ] ] + $item;
		$all         = self::open();
		$k           = self::key( $row );
		$all[ $k ]   = self::as_to_lock( self::as_kept( $row, (int) ( $all[ $k ]['first_seen'] ?? time() ) ) );
		update_option( self::OPTION, $all, false );
	}

	/** An administrator said whose sale an invoice is: whatever asked for that, for whomever, is answered. */
	public static function given( int $invoice_id ): void {
		$all  = self::open();
		$left = array_filter( $all, static function ( $k ) use ( $invoice_id ) { return 'sale:' . $invoice_id !== $k && 0 !== strpos( (string) $k, 'held:' . $invoice_id . ':' ); }, ARRAY_FILTER_USE_KEY );
		if ( count( $left ) !== count( $all ) ) {
			update_option( self::OPTION, $left, false );
		}
	}

	/** An administrator settles or dismisses one item. */
	public static function dismiss( string $key ): bool {
		$all = self::open();
		if ( ! isset( $all[ $key ] ) ) {
			return false;
		}
		unset( $all[ $key ] );
		update_option( self::OPTION, $all, false );
		return true;
	}
}
