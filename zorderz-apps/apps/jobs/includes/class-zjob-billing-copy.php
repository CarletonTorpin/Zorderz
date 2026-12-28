<?php
/**
 * ZJOB_Billing_Copy — what this site's own copies of the billing system say, for Projects. Read only, and never a request to
 * the billing system: a person is waiting.
 *
 *   zana_ledger_invoices, _estimates, _payments   the Assistant's copy, read again each hour (ZANA_Ledger): numbers, days,
 *                                                 amounts, and whether a document was archived or deleted there
 *   zch_feed                                      the Charts app's copy of each invoice, which names the estimate it was made from
 *   zcc_invoice_copy                              Commission's copy (ZCC_Invoice_Copy_Bridge), asked for that link where Charts
 *                                                 does not have it
 *
 * Every read answers null when it could not be made. That is never "there is none": whoever asks must then claim nothing.
 * fresh() says whether the copies are whole and were brought up to date lately enough for "it is not there" to mean that it is
 * not there in the billing system either.
 *
 * Nothing here knows who is asking. Whoever shows any of it asks first who may see it.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Billing_Copy {

	/** The copies must have been brought up to date within this many seconds before anything is said to be missing. */
	const FRESH = 10800;

	/** How the copies mark a document. */
	const ACTIVE   = 0;
	const DELETED  = 1;
	const ARCHIVED = 2;

	/** Injected in tests: "now" (unix). */
	public static $now = null;

	/** What this request learned: table => is it here. */
	private static $tables = array();

	public static function reset(): void {
		self::$tables = array();
	}

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	/* ── How far the copies can be relied on ────────────────────────────────────────────────────────────── */

	/** The last time a kind was read without an error, 'Y-m-d H:i:s' in UTC; '' when it never was. */
	public static function as_of( string $kind = 'invoices' ): string {
		$at = (string) ( self::state( $kind )['last_ok'] ?? '' );
		return preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $at ) ? $at : '';
	}

	/** Are the copies of invoices and of estimates both whole and up to date? Only then is "not there" a fact. */
	public static function fresh(): bool {
		foreach ( array( 'invoices', 'estimates' ) as $kind ) {
			$at = self::as_of( $kind );
			$t  = '' === $at ? false : strtotime( $at . ' UTC' );
			if ( empty( self::state( $kind )['done'] ) || ! $t || self::now() - $t > self::FRESH ) {
				return false;
			}
		}
		return true;
	}

	private static function state( string $kind ): array {
		$s = function_exists( 'get_option' ) ? get_option( 'zana_ledger_state', array() ) : array();
		return is_array( $s ) && is_array( $s[ $kind ] ?? null ) ? $s[ $kind ] : array();
	}

	/* ── The documents ──────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * The invoices made from these estimates in the billing system, deleted ones too (they say so): [ estimate id => rows ],
	 * each as invoice() makes one, oldest first.
	 *
	 * @param string[] $estimate_ids the billing system's own ids
	 */
	public static function invoices_from( array $estimate_ids ): ?array {
		global $wpdb;
		$ids = self::ids( $estimate_ids );
		if ( ! $ids ) {
			return array();
		}
		$t = self::table( 'zana_ledger_invoices' );
		$f = self::table( 'zch_feed' );
		if ( null === $t || null === $f ) {
			return null;
		}
		if ( '' === $t ) {
			return array();
		}
		$out = array();
		if ( '' !== $f ) {
			foreach ( array_chunk( $ids, 200 ) as $part ) {
				$rows = self::rows( $wpdb->prepare(
					'SELECT f.estimate_id AS from_estimate, ' . self::cols( 'l.' ) . " FROM {$f} f JOIN {$t} l ON l.invoice_id = f.invoice_id WHERE f.estimate_id IN (" . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ') ORDER BY l.invoice_id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the tables are $wpdb->prefix plus fixed names, the columns a fixed list; one %s per id.
					$part
				) );
				if ( null === $rows ) {
					return null;
				}
				foreach ( $rows as $r ) {
					$out[ (string) $r['from_estimate'] ][] = self::invoice( $r );
				}
			}
			return $out;
		}
		// No Charts here: Commission's copy names the estimate too.
		$bridge = 'ZCC_Invoice_Copy_Bridge';
		if ( ! class_exists( $bridge ) || ! in_array( 1, (array) $bridge::VERSIONS, true ) ) {
			return array();
		}
		$found = $bridge::estimate_candidates( $ids, '1990-01-01' );
		$whole = $found ? $bridge::copies( $found ) : array();
		if ( null === $found || null === $whole ) {
			return null;
		}
		$known = self::invoices( array_keys( $whole ) );
		if ( null === $known ) {
			return null;
		}
		foreach ( $whole as $id => $doc ) {
			$from = is_scalar( $doc['estimateid'] ?? null ) ? (string) $doc['estimateid'] : '';
			if ( in_array( $from, $ids, true ) && isset( $known[ (string) $id ] ) ) {
				$out[ $from ][] = $known[ (string) $id ];
			}
		}
		return $out;
	}

	/** These invoices, deleted ones too: [ id => row ]. One the copy does not hold is left out. @param string[] $ids */
	public static function invoices( array $ids ): ?array {
		$t   = self::table( 'zana_ledger_invoices' );
		$ids = self::ids( $ids );
		if ( null === $t || '' === $t || ! $ids ) {
			return null === $t && $ids ? null : array();
		}
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $part ) {
			$rows = self::rows( 'SELECT ' . self::cols() . " FROM {$t} WHERE invoice_id IN (" . implode( ',', $part ) . ') ORDER BY invoice_id ASC' );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['invoice_id'] ] = self::invoice( $r );
			}
		}
		return $out;
	}

	/** Whether and when these invoices changed: [ id => { vis, due, draft, updated: 'Y-m-d H:i:s' by the billing system's clock, or '' } ]. @param string[] $ids */
	public static function changes( array $ids ): ?array {
		$t   = self::table( 'zana_ledger_invoices' );
		$ids = self::ids( $ids );
		if ( null === $t || '' === $t || ! $ids ) {
			return null === $t && $ids ? null : array();
		}
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $part ) {
			$rows = self::rows( "SELECT invoice_id, outstanding, status, vis_state, fb_updated FROM {$t} WHERE invoice_id IN (" . implode( ',', $part ) . ')' );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['invoice_id'] ] = array( 'vis' => (int) $r['vis_state'], 'due' => (float) $r['outstanding'], 'draft' => 0 === (int) $r['status'], 'updated' => (string) $r['fb_updated'] );
			}
		}
		return $out;
	}

	/** What the copy says of these estimates: [ id => { number, accepted, invoiced, vis, client } ]. @param string[] $ids */
	public static function estimates( array $ids ): ?array {
		$t   = self::table( 'zana_ledger_estimates' );
		$ids = self::ids( $ids );
		if ( null === $t || '' === $t || ! $ids ) {
			return null === $t && $ids ? null : array();
		}
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $part ) {
			$rows = self::rows( "SELECT estimate_id, estimate_number, customer_id, accepted, invoiced, vis_state FROM {$t} WHERE estimate_id IN (" . implode( ',', $part ) . ')' );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['estimate_id'] ] = array(
					'number'   => (string) $r['estimate_number'],
					'accepted' => (int) $r['accepted'] > 0,
					'invoiced' => (int) $r['invoiced'] > 0,
					'vis'      => (int) $r['vis_state'],
					'client'   => (int) $r['customer_id'] > 0 ? (string) (int) $r['customer_id'] : '',
				);
			}
		}
		return $out;
	}

	/** What was paid on these invoices: [ id => [ { at, a } ] ], oldest first. A deleted payment was never paid. @param string[] $ids */
	public static function payments( array $ids ): ?array {
		$t   = self::table( 'zana_ledger_payments' );
		$ids = self::ids( $ids );
		if ( null === $t || '' === $t || ! $ids ) {
			return null === $t && $ids ? null : array();
		}
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $part ) {
			$rows = self::rows( "SELECT invoice_id, pay_date, amount FROM {$t} WHERE vis_state <> 1 AND invoice_id IN (" . implode( ',', $part ) . ') ORDER BY pay_date ASC, payment_id ASC' );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['invoice_id'] ][] = array( 'at' => self::day( $r['pay_date'] ), 'a' => round( (float) $r['amount'], 2 ) );
			}
		}
		return $out;
	}

	/** One stored invoice as Projects reads it. PURE. */
	public static function invoice( array $r ): array {
		return array(
			'id'      => (string) $r['invoice_id'],
			'number'  => trim( (string) $r['invoice_number'] ),
			'issued'  => self::day( $r['inv_date'] ?? '' ),
			'due_on'  => self::day( $r['due_date'] ?? '' ),
			'paid_on' => self::day( $r['paid_date'] ?? '' ),
			'amount'  => round( (float) $r['amount'], 2 ),
			'paid'    => round( (float) $r['paid'], 2 ),
			'due'     => round( (float) $r['outstanding'], 2 ),
			'draft'   => 0 === (int) $r['status'],
			'seen'    => 3 === (int) $r['status'],   // the customer opened it
			'vis'     => (int) $r['vis_state'],
			'client'  => (int) ( $r['customer_id'] ?? 0 ) > 0 ? (string) (int) $r['customer_id'] : '',
		);
	}

	/* ── Small things ───────────────────────────────────────────────────────────────────────────────────── */

	private static function cols( string $of = '' ): string {
		return $of . implode( ', ' . $of, array( 'invoice_id', 'invoice_number', 'customer_id', 'inv_date', 'due_date', 'paid_date', 'amount', 'paid', 'outstanding', 'status', 'vis_state' ) );
	}

	/** A day 'Y-m-d', or ''. PURE. */
	public static function day( $v ): string {
		$v = substr( trim( (string) $v ), 0, 10 );
		return preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $v ) && '0000-00-00' !== $v ? $v : '';
	}

	/** The billing system's ids among these, each once, as text. PURE. @return string[] */
	public static function ids( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( ( is_int( $id ) || is_string( $id ) ) && preg_match( '/\A[1-9]\d{0,17}\z/', (string) $id ) ) {
				$out[ (string) $id ] = (string) $id;
			}
		}
		return array_values( $out );
	}

	/** Where the customer of this estimate came from, as its paper in the billing system says it; '' when it does not. */
	public static function source_of( string $estimate_id ): string {
		global $wpdb;
		$ids = self::ids( array( $estimate_id ) );
		$t   = $ids ? self::table( 'zana_ledger_estimates' ) : '';
		if ( ! $ids || null === $t || '' === $t ) {
			return '';
		}
		$rows = self::rows( $wpdb->prepare( "SELECT lead_source FROM {$t} WHERE estimate_id = %s LIMIT 1", $ids[0] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb->prefix plus a fixed name; the id is a placeholder.
		return trim( (string) ( $rows[0]['lead_source'] ?? '' ) );
	}

	/** A table of another app by its full name; '' when it is not on this site, null when the database did not say. */
	public static function table( string $suffix ): ?string {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return '';
		}
		$t = $wpdb->prefix . $suffix;
		if ( ! isset( self::$tables[ $t ] ) ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) );
			if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			self::$tables[ $t ] = $t === (string) $found;
		}
		return self::$tables[ $t ] ? $t : '';
	}

	/** Rows, or null when the read failed. */
	private static function rows( string $sql ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller prepares its values or holds ids that passed the digits-only check of ids()
		return is_array( $rows ) && '' === (string) ( $wpdb->last_error ?? '' ) ? $rows : null;
	}
}
