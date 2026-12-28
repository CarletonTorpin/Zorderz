<?php
/**
 * ZCC_Ledger — the commission ledger (record of record).
 *
 * Prevents duplicate payment: each (party × invoice × part) exists once (DB UNIQUE).
 * Entries start 'draft'; the person who pays commission LOCKS a person's month
 * after paying it (ZCC_Month_Lock → finalize_invoices), and a locked
 * ('finalized') entry is never overwritten. Nothing locks on a timer: a lock
 * certifies a payment, so only the payer can say it. The app has no unlock.
 * The same invoice may pay several parties.
 *
 * PARTS. An invoice is one row, unless the business pays the share of an invoice that was paid (ZDZ_Compensation::PART_PAID)
 * and a month was locked in between. A row then covers the invoice's commission from `share_from` to `share_to` (0 to 1): the
 * first one, locked in March, 0 to 0.3; the next one, in May, 0.3 to 1. Rows of one invoice follow each other without a gap
 * or an overlap, so no share is paid twice. `part_no` counts them from 0. A row made before there were parts is 0 to 1.
 *
 * A SHARED SALE keeps who had which part of it (`split_json`, ZCC_Split::keep()), so a locked month still answers "why did I
 * get half?". It is for reading only: no figure is worked out from it. NULL: a row from before this was kept.
 *
 * Period keys are calendar months, 'YYYY-MM', in the site's time zone.
 *
 * Tests switch the ledger to an in-memory store with memory().
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Ledger {

	/** In-memory rows for tests: "user:invoice:part" => row. Null: the database. */
	private static $mem = null;

	/** A share of an invoice is kept to this many decimals, and compared so. */
	const SHARE_PLACES = 6;

	/** Use an in-memory store (tests). Pass false to go back to the database. */
	public static function memory( bool $on = true ): void {
		self::$mem = $on ? [] : null;
	}

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'zcc_commission_ledger';
	}

	/**
	 * SELECT-then-branch upsert: finalized ⇒ 'locked' (never overwritten);
	 * draft ⇒ UPDATE; else INSERT. A UNIQUE(user_id, invoice_id, part_no) prevents a
	 * double-pay if two writers race; a losing INSERT fails safely to 'skipped'.
	 *
	 * @return string 'inserted' | 'updated' | 'locked' | 'skipped'
	 */
	public static function upsert_entry( int $party_id, string $period_key, array $invoice_result ): string {
		$invoice_id = (int) ( $invoice_result['invoice_id'] ?? 0 );
		if ( ! $invoice_id ) {
			return 'skipped';
		}
		$part = max( 0, (int) ( $invoice_result['part_no'] ?? 0 ) );

		$data = [
			'user_id'            => $party_id,
			'period_key'         => $period_key,
			'invoice_id'         => $invoice_id,
			'part_no'            => $part,
			'share_from'         => round( (float) ( $invoice_result['share_from'] ?? 0 ), self::SHARE_PLACES ),
			'share_to'           => round( (float) ( $invoice_result['share_to'] ?? 1 ), self::SHARE_PLACES ),
			'invoice_number'     => sanitize_text_field( $invoice_result['invoice_number'] ?? '' ),
			'customer_name'      => sanitize_text_field( $invoice_result['customer_name'] ?? '' ),
			'date_completed'     => sanitize_text_field( $invoice_result['date_completed'] ?? '' ),
			'gross_billed'       => round( (float) ( $invoice_result['gross_billed'] ?? 0 ), 2 ),
			'total_cogs'         => round( (float) ( $invoice_result['total_cogs'] ?? 0 ), 2 ),
			'net_commissionable' => round( (float) ( $invoice_result['net_commissionable'] ?? 0 ), 2 ),
			'net_attributed'     => round( (float) ( $invoice_result['net_attributed'] ?? $invoice_result['net_commissionable'] ?? 0 ), 2 ),
			'commission_amount'  => round( (float) ( $invoice_result['commission_amount'] ?? 0 ), 2 ),
			'status'             => 'draft',
			'detail_json'        => wp_json_encode( $invoice_result['lines'] ?? [] ),
			'split_json'         => ZCC_Split::keep( $invoice_result ),
		];

		if ( null !== self::$mem ) {
			$k = $party_id . ':' . $invoice_id . ':' . $part;
			if ( isset( self::$mem[ $k ] ) && 'finalized' === self::$mem[ $k ]['status'] ) {
				return 'locked';
			}
			$was             = isset( self::$mem[ $k ] );
			self::$mem[ $k ] = $data + [ 'id' => count( self::$mem ) + 1, 'finalized_at' => null, 'finalized_by' => null ];
			return $was ? 'updated' : 'inserted';
		}

		global $wpdb;
		$table = self::table_name();
		$existing_status = $wpdb->get_var( $wpdb->prepare(
			"SELECT status FROM {$table} WHERE user_id = %d AND invoice_id = %d AND part_no = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} is self::table_name(): $wpdb->prefix plus a fixed table name
			$party_id, $invoice_id, $part
		) );
		if ( $existing_status === 'finalized' ) {
			return 'locked';
		}

		if ( $existing_status === 'draft' ) {
			unset( $data['user_id'], $data['invoice_id'], $data['part_no'] );
			// The WHERE repeats status = 'draft': a lock that lands between the SELECT and this
			// UPDATE is never overwritten.
			$ok = $wpdb->update( $table, $data, [ 'user_id' => $party_id, 'invoice_id' => $invoice_id, 'part_no' => $part, 'status' => 'draft' ] );
			if ( false === $ok ) {
				error_log( 'ZCC_Ledger: draft update failed (party ' . $party_id . ', invoice ' . $invoice_id . ')' );
				return 'skipped';
			}
			if ( 0 === (int) $ok ) {
				// Nothing changed, or a lock landed in between: read which.
				$now = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE user_id = %d AND invoice_id = %d AND part_no = %d", $party_id, $invoice_id, $part ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} is self::table_name(): $wpdb->prefix plus a fixed table name
				return 'finalized' === $now ? 'locked' : 'updated';
			}
			return 'updated';
		}

		$ok = $wpdb->insert( $table, $data );
		if ( false === $ok ) {
			error_log( 'ZCC_Ledger: insert failed (party ' . $party_id . ', invoice ' . $invoice_id . ')' );
			return 'skipped';
		}
		return 'inserted';
	}

	/** Take out what is not locked of an invoice for one person: it is not to be paid now (ZCC_Held). A locked row stays. */
	public static function drop_draft( int $party_id, int $invoice_id ): void {
		if ( null !== self::$mem ) {
			self::$mem = array_filter( self::$mem, static function ( $r ) use ( $party_id, $invoice_id ) {
				return (int) $r['user_id'] !== $party_id || (int) $r['invoice_id'] !== $invoice_id || 'finalized' === $r['status'];
			} );
			return;
		}
		global $wpdb;
		$wpdb->delete( self::table_name(), [ 'user_id' => $party_id, 'invoice_id' => $invoice_id, 'status' => 'draft' ], [ '%d', '%d', '%s' ] );
	}

	public static function get_period( int $party_id, string $period_key ): array {
		if ( null !== self::$mem ) {
			return array_values( array_filter( self::$mem, static function ( $r ) use ( $party_id, $period_key ) {
				return (int) $r['user_id'] === $party_id && $r['period_key'] === $period_key;
			} ) );
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM " . self::table_name() . " WHERE user_id = %d AND period_key = %s ORDER BY date_completed ASC, invoice_number ASC",
			$party_id, $period_key
		), ARRAY_A );
		return $rows ?: [];
	}

	public static function get_finalized_invoice_ids( int $party_id, string $period_key ): array {
		if ( null !== self::$mem ) {
			$out = [];
			foreach ( self::get_period( $party_id, $period_key ) as $r ) {
				if ( 'finalized' === $r['status'] ) {
					$out[] = (int) $r['invoice_id'];
				}
			}
			return $out;
		}
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT invoice_id FROM " . self::table_name() . " WHERE user_id = %d AND period_key = %s AND status = 'finalized'",
			$party_id, $period_key
		) );
		return array_map( 'intval', $ids ?: [] );
	}

	/**
	 * Each invoice's newest row for one person, WHATEVER month it is filed under: invoice_id => [ status, period_key ]. An
	 * invoice paid in parts has several (above); the one with the highest number is the one that may still be open. A missing
	 * invoice has no row.
	 */
	public static function rows_for_invoices( int $user_id, array $invoice_ids ): array {
		$out = [];
		foreach ( self::parts_for_invoices( $user_id, $invoice_ids ) as $id => $rows ) {
			$last       = end( $rows );
			$out[ $id ] = [ 'status' => $last['status'], 'period_key' => $last['period_key'] ];
		}
		return $out;
	}

	/**
	 * Every row of these invoices for one person: invoice_id => rows of [ part_no, status, period_key, share_from, share_to,
	 * commission_amount ], the first part first.
	 */
	public static function parts_for_invoices( int $user_id, array $invoice_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $invoice_ids ), static function ( $i ) {
			return $i > 0;
		} ) ) );
		if ( $user_id <= 0 || ! $ids ) {
			return [];
		}
		if ( null !== self::$mem ) {
			return self::by_invoice( array_filter( self::$mem, static function ( $r ) use ( $user_id, $ids ) {
				return (int) $r['user_id'] === $user_id && in_array( (int) $r['invoice_id'], $ids, true );
			} ) );
		}
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT invoice_id, part_no, status, period_key, share_from, share_to, commission_amount FROM " . self::table_name() . " WHERE user_id = %d AND invoice_id IN ($in)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name; $in is one %d placeholder per invoice id
			array_merge( [ $user_id ], $ids )
		), ARRAY_A );
		return self::by_invoice( (array) $rows );
	}

	/**
	 * Whom a month locked these invoices for: invoice_id => the people's ids. An invoice nobody's month holds is not in it.
	 *
	 * @return array<int,int[]>
	 */
	public static function locked_for( array $invoice_ids ): array {
		return array_map( 'array_keys', self::locked_shares( $invoice_ids ) );
	}

	/**
	 * The same, each with the people who shared the sale when it was locked, and what is locked for them: invoice_id =>
	 * [ person => { with: user ids, from the lowest up, sum } ]. `with` is only themselves for a whole sale, and nobody when the
	 * row does not say (it is from before shares were kept).
	 *
	 * @return array<int,array<int,array{with:int[],sum:float}>>
	 */
	public static function locked_shares( array $invoice_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $invoice_ids ), static function ( $i ) {
			return $i > 0;
		} ) ) );
		if ( ! $ids ) {
			return [];
		}
		if ( null !== self::$mem ) {
			$rows = array_filter( self::$mem, static function ( $r ) use ( $ids ) { return 'finalized' === $r['status'] && in_array( (int) $r['invoice_id'], $ids, true ); } );
		} else {
			global $wpdb;
			$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows = (array) $wpdb->get_results( $wpdb->prepare(
				'SELECT invoice_id, user_id, split_json, commission_amount, net_attributed, net_commissionable, share_from, share_to FROM ' . self::table_name() . " WHERE status = 'finalized' AND invoice_id IN ($in) ORDER BY user_id, part_no", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name; $in is one %d placeholder per invoice id
				$ids
			), ARRAY_A );
		}
		$out = [];
		foreach ( $rows as $r ) {   // of an invoice paid in parts, the last part
			$sum = (float) ( $out[ (int) $r['invoice_id'] ][ (int) $r['user_id'] ]['sum'] ?? 0 );
			$out[ (int) $r['invoice_id'] ][ (int) $r['user_id'] ] = [ 'with' => ZCC_Split::people_of_row( $r ), 'sum' => round( $sum + (float) ( $r['commission_amount'] ?? 0 ), 2 ) ];
		}
		return array_map( static function ( $of ) {
			ksort( $of );
			return $of;
		}, $out );
	}

	/** Does anybody lock the months of this person at all? */
	public static function ever_locked( int $user_id ): bool {
		if ( null !== self::$mem ) {
			return (bool) array_filter( self::$mem, static function ( $r ) use ( $user_id ) { return 'finalized' === $r['status'] && (int) $r['user_id'] === $user_id; } );
		}
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_name() . " WHERE user_id = %d AND status = 'finalized' LIMIT 1", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name
	}

	private static function by_invoice( array $rows ): array {
		$out = [];
		foreach ( $rows as $r ) {
			$out[ (int) $r['invoice_id'] ][ (int) ( $r['part_no'] ?? 0 ) ] = [
				'part_no'           => (int) ( $r['part_no'] ?? 0 ),
				'status'            => (string) $r['status'],
				'period_key'        => (string) $r['period_key'],
				'share_from'        => round( (float) ( $r['share_from'] ?? 0 ), self::SHARE_PLACES ),
				'share_to'          => round( (float) ( $r['share_to'] ?? 1 ), self::SHARE_PLACES ),
				'commission_amount' => (float) ( $r['commission_amount'] ?? 0 ),
			];
		}
		return array_map( static function ( $parts ) {
			ksort( $parts );
			return array_values( $parts );
		}, $out );
	}

	/**
	 * Invoices of which a month locked only a share: the rest is still to come. invoice_id => [ invoice_number, date_completed,
	 * last (the newest month that locked a part), share_to (how much is locked) ].
	 *
	 * @param string $before "YYYY-MM": only those whose newest locked month is before this one.
	 */
	public static function open_shares( int $user_id, string $before ): array {
		if ( null !== self::$mem ) {
			$rows = [];
			foreach ( self::$mem as $r ) {
				if ( (int) $r['user_id'] === $user_id && 'finalized' === $r['status'] ) {
					$id          = (int) $r['invoice_id'];
					$rows[ $id ] = [
						'invoice_id'     => $id,
						'invoice_number' => (string) $r['invoice_number'],
						'date_completed' => (string) $r['date_completed'],
						'last'           => max( (string) ( $rows[ $id ]['last'] ?? '' ), (string) $r['period_key'] ),
						'share_to'       => max( (float) ( $rows[ $id ]['share_to'] ?? 0 ), (float) ( $r['share_to'] ?? 1 ) ),
					];
				}
			}
			$rows = array_filter( $rows, static function ( $r ) use ( $before ) { return $r['share_to'] < 1 && $r['last'] < $before; } );
		} else {
			global $wpdb;
			$rows = (array) $wpdb->get_results( $wpdb->prepare(
				'SELECT invoice_id, MAX(invoice_number) AS invoice_number, MAX(date_completed) AS date_completed, MAX(period_key) AS newest, MAX(share_to) AS share_to
				 FROM ' . self::table_name() . " WHERE user_id = %d AND status = 'finalized' GROUP BY invoice_id HAVING MAX(share_to) < 1 AND MAX(period_key) < %s", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name
				$user_id, $before
			), ARRAY_A );
			$rows = array_map( static function ( $r ) { return [ 'last' => (string) $r['newest'] ] + $r; }, $rows );
		}
		$out = [];
		foreach ( $rows as $r ) {
			$out[ (int) $r['invoice_id'] ] = [ 'invoice_number' => (string) $r['invoice_number'], 'date_completed' => (string) $r['date_completed'], 'last' => (string) $r['last'], 'share_to' => round( (float) $r['share_to'], self::SHARE_PLACES ) ];
		}
		return $out;
	}

	/**
	 * The first month after $month that this person's payer has not locked, but never one after $now: the month what is paid
	 * later belongs to when the billing system gives no day for it.
	 */
	public static function open_month( int $user_id, string $month, string $now ): string {
		do {
			$month = gmdate( 'Y-m', gmmktime( 12, 0, 0, (int) substr( $month, 5, 2 ) + 1, 1, (int) substr( $month, 0, 4 ) ) );
		} while ( $month < $now && null !== self::get_month_lock( $user_id, $month ) );
		return $month;
	}

	/**
	 * A person's row for an invoice NUMBER (leading zeros ignored), or null. The in-app
	 * invoice view opens an invoice only for someone whose Commission already lists it.
	 */
	public static function get_entry_by_number( int $user_id, string $invoice_number ): ?array {
		$bare = ltrim( trim( $invoice_number ), '0' );
		if ( '' === $bare || $user_id <= 0 ) {
			return null;
		}
		if ( null !== self::$mem ) {
			foreach ( array_reverse( self::$mem ) as $r ) {
				if ( (int) $r['user_id'] === $user_id && ltrim( (string) $r['invoice_number'], '0' ) === $bare ) {
					return $r;
				}
			}
			return null;
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::table_name() . ' WHERE user_id = %d AND invoice_number LIKE %s ORDER BY id DESC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name
			$user_id, '%' . $wpdb->esc_like( $bare )
		), ARRAY_A );
		foreach ( $rows as $r ) {
			if ( 0 === strcasecmp( ltrim( (string) $r['invoice_number'], '0' ), $bare ) ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Lock exactly these invoices for one person (the month the payer just paid), and nothing
	 * else: a draft another date range filed under the same month stays live.
	 *
	 * @param int[] $invoice_ids Invoice ids from the fresh full-month calculation.
	 * @return int Rows locked.
	 */
	public static function finalize_invoices( int $user_id, array $invoice_ids, int $finalized_by ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $invoice_ids ), static function ( $i ) {
			return $i > 0;
		} ) ) );
		if ( $user_id <= 0 || ! $ids ) {
			return 0;
		}
		if ( null !== self::$mem ) {
			$n = 0;
			foreach ( $ids as $id ) {
				foreach ( self::$mem as $k => $r ) {
					if ( (int) $r['user_id'] === $user_id && (int) $r['invoice_id'] === $id && 'draft' === $r['status'] ) {
						self::$mem[ $k ] = [ 'status' => 'finalized', 'finalized_by' => $finalized_by, 'finalized_at' => gmdate( 'Y-m-d H:i:s' ) ] + $r;
						$n++;
					}
				}
			}
			return $n;
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return (int) $wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name
			"UPDATE " . self::table_name() . "
			 SET status = 'finalized', finalized_at = NOW(), finalized_by = %d
			 WHERE user_id = %d AND status = 'draft' AND invoice_id IN ($in)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is one %d placeholder per invoice id
			array_merge( [ $finalized_by, $user_id ], $ids )
		) );
	}

	/**
	 * Who locked which person's month, when, and at what figure: one option per person and
	 * month (`zcc_month_lock_<user>_<YYYY_MM>`, not autoloaded), so two payers locking two
	 * people at once cannot lose one.
	 */
	public static function month_lock_key( int $user_id, string $month ): string {
		return 'zcc_month_lock_' . $user_id . '_' . str_replace( '-', '_', $month );
	}

	/** The lock record for one person's month ("YYYY-MM"), or null. */
	public static function get_month_lock( int $user_id, string $month ): ?array {
		$r = function_exists( 'get_option' ) ? get_option( self::month_lock_key( $user_id, $month ), null ) : null;
		return is_array( $r ) ? $r : null;
	}

	/**
	 * The months a person has rows in, the newest first: rows of [ month, invoices, locked (how many of them), commission
	 * (of the locked ones), by_name, at (when it was locked, unix; 0: not marked as locked) ].
	 */
	public static function months( int $user_id, int $limit = 60 ): array {
		if ( $user_id <= 0 ) {
			return [];
		}
		if ( null !== self::$mem ) {
			$rows = [];
			foreach ( self::$mem as $r ) {
				if ( (int) $r['user_id'] === $user_id ) {
					$k          = (string) $r['period_key'];
					$is         = 'finalized' === $r['status'];
					$rows[ $k ] = [ 'period_key' => $k, 'invoices' => ( $rows[ $k ]['invoices'] ?? 0 ) + 1, 'locked' => ( $rows[ $k ]['locked'] ?? 0 ) + ( $is ? 1 : 0 ), 'commission' => ( $rows[ $k ]['commission'] ?? 0 ) + ( $is ? (float) $r['commission_amount'] : 0 ) ];
				}
			}
			krsort( $rows, SORT_STRING );
			$rows = array_slice( array_values( $rows ), 0, $limit );
		} else {
			global $wpdb;
			$rows = (array) $wpdb->get_results( $wpdb->prepare(
				"SELECT period_key, COUNT(*) AS invoices, SUM(CASE WHEN status = 'finalized' THEN 1 ELSE 0 END) AS locked, SUM(CASE WHEN status = 'finalized' THEN commission_amount ELSE 0 END) AS commission
				 FROM " . self::table_name() . ' WHERE user_id = %d GROUP BY period_key ORDER BY period_key DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name
				$user_id, max( 1, $limit )
			), ARRAY_A );
		}
		$out = [];
		foreach ( $rows as $r ) {
			$rec   = self::get_month_lock( $user_id, (string) $r['period_key'] );
			$out[] = [
				'month'      => (string) $r['period_key'],
				'invoices'   => (int) $r['invoices'],
				'locked'     => (int) $r['locked'],
				'commission' => round( (float) $r['commission'], 2 ),
				'by_name'    => (string) ( $rec['by_name'] ?? '' ),
				'at'         => (int) ( $rec['at'] ?? 0 ),
			];
		}
		return $out;
	}

	/** Every row an invoice NUMBER has for a person, the first part first (get_entry_by_number() gives the newest one). */
	public static function entries_by_number( int $user_id, string $invoice_number ): array {
		$one = self::get_entry_by_number( $user_id, $invoice_number );
		if ( ! $one ) {
			return [];
		}
		if ( null !== self::$mem ) {
			$rows = array_values( array_filter( self::$mem, static function ( $r ) use ( $user_id, $one ) { return (int) $r['user_id'] === $user_id && (int) $r['invoice_id'] === (int) $one['invoice_id']; } ) );
		} else {
			global $wpdb;
			$rows = (array) $wpdb->get_results( $wpdb->prepare(
				'SELECT * FROM ' . self::table_name() . ' WHERE user_id = %d AND invoice_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name
				$user_id, (int) $one['invoice_id']
			), ARRAY_A );
		}
		usort( $rows, static function ( $a, $b ) { return (int) ( $a['part_no'] ?? 0 ) <=> (int) ( $b['part_no'] ?? 0 ); } );
		return $rows;
	}

	/**
	 * Rows that are not locked and whose lines hold a text, the newest months first: rows of { period_key, detail_json }.
	 *
	 * @param string $text As it stands in the stored lines ('"item-id"').
	 */
	public static function open_rows( string $text, int $most ): array {
		if ( null !== self::$mem ) {
			return array_slice( array_values( array_filter( self::$mem, static function ( $r ) use ( $text ) { return 'draft' === $r['status'] && false !== strpos( (string) $r['detail_json'], $text ); } ) ), 0, $most );
		}
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT period_key, detail_json FROM ' . self::table_name() . " WHERE status = 'draft' AND detail_json LIKE %s ORDER BY period_key DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name
			'%' . $wpdb->esc_like( $text ) . '%', max( 1, $most )
		), ARRAY_A );
	}

	/** Has anybody's commission been worked out for a month before this one ("YYYY-MM")? */
	public static function has_months_before( string $month ): bool {
		if ( null !== self::$mem ) {
			return (bool) array_filter( self::$mem, static function ( $r ) use ( $month ) { return $r['period_key'] < $month; } );
		}
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_name() . ' WHERE period_key < %s LIMIT 1', $month ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table_name() is $wpdb->prefix plus a fixed table name
	}

	/** Remember a month lock (pressing it again for invoices paid later updates the record). */
	public static function record_month_lock( int $user_id, string $month, array $rec ): void {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::month_lock_key( $user_id, $month ), $rec, false );
		}
	}

	/** Clear the monthly lock event of a site that had 1.x. */
	public static function unschedule_cron(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'zcc_monthly_finalize' );
		}
	}
}
