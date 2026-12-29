<?php
/**
 * ZEST_Billing: did this estimate become an invoice?
 *
 * Read from this app's own tables: the invoice document made from the estimate (its converted_invoice_id), or the invoice
 * the Document desk made for it in the billing system. No other system is asked, and nothing is written.
 *
 *   invoiced      a live invoice is there (it exists and is not void).
 *   not_invoiced  somebody has looked (invoice_checked_at is set) and there is none.
 *   unchecked     nobody has looked yet. That is not "not invoiced": a panel that knows nothing must never say "never
 *                 invoiced".
 *
 * It says how documents belong together, never an amount.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Billing {

	/** The three billing states. Constants so the values are never typed twice. */
	const STATE_INVOICED     = 'invoiced';
	const STATE_NOT_INVOICED = 'not_invoiced';
	const STATE_UNCHECKED    = 'unchecked';

	/**
	 * Resolve the billing state of one estimate.
	 *
	 * @param int $estimate_id
	 * @return array{state:string,invoice_id:int,checked:bool,checked_at:?string}
	 */
	public static function resolve( int $estimate_id ): array {
		if ( $estimate_id <= 0 ) {
			return self::unknown_state();
		}
		$many = self::resolve_many( array( $estimate_id ) );
		return $many[ $estimate_id ] ?? self::unknown_state();
	}

	/**
	 * Batch resolver — one query for many estimates (no N+1 for a list panel). Returns a map
	 * keyed by estimate id; an id with no estimate row resolves to `unchecked` (the safe
	 * default — never a false "not invoiced").
	 *
	 * @param int[] $estimate_ids
	 * @return array<int,array{state:string,invoice_id:int,checked:bool,checked_at:?string}>
	 */
	public static function resolve_many( array $estimate_ids ): array {
		global $wpdb;
		$out = array();
		$ids = array_values( array_unique( array_filter(
			array_map( 'intval', $estimate_ids ),
			static function ( $i ) { return $i > 0; }
		) ) );
		if ( empty( $ids ) ) {
			return $out;
		}

		$et = ZEST_DB::estimates_table();
		$it = ZEST_DB::invoices_table();

		// Estimates table absent (partial/failed install): every id is unchecked. We can only
		// resolve `invoiced`/`not_invoiced` from real rows; without them we stay silent.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $et ) ) !== $et ) {
			foreach ( $ids as $id ) {
				$out[ $id ] = self::unknown_state();
			}
			return $out;
		}

		$ph      = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$has_inv = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $it ) ) === $it );

		if ( $has_inv ) {
			// The internal join: estimate → its own converted invoice document.
			$sql = "SELECT e.id AS est_id, e.converted_invoice_id AS civ, e.invoice_checked_at AS chk, e.billing_invoice_id AS ext_id,
			               i.id AS inv_id, i.status AS inv_status
			          FROM {$et} e
			          LEFT JOIN {$it} i ON i.id = e.converted_invoice_id
			         WHERE e.id IN ({$ph})";
		} else {
			// No invoice table yet: no live invoice can exist, so the join collapses to null.
			$sql = "SELECT e.id AS est_id, e.converted_invoice_id AS civ, e.invoice_checked_at AS chk, e.billing_invoice_id AS ext_id,
			               NULL AS inv_id, NULL AS inv_status
			          FROM {$et} e
			         WHERE e.id IN ({$ph})";
		}

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$ids ), ARRAY_A );
		$seen = array();
		foreach ( (array) $rows as $r ) {
			$eid          = (int) $r['est_id'];
			$seen[ $eid ] = true;
			$out[ $eid ]  = self::classify( $r['civ'], $r['chk'], $r['inv_id'], $r['inv_status'] );
			if ( '' !== (string) ( $r['ext_id'] ?? '' ) ) {
				$out[ $eid ]['state'] = self::STATE_INVOICED;   // the Document desk made its invoice in the billing system
			}
		}
		// Any requested id without an estimate row → unchecked (never a false "not invoiced").
		foreach ( $ids as $id ) {
			if ( empty( $seen[ $id ] ) ) {
				$out[ $id ] = self::unknown_state();
			}
		}
		return $out;
	}

	/* ─────────────────────────────── internals ──────────────────────────── */

	/**
	 * The three-state decision from the joined columns. Priority: a live internal invoice link
	 * is authoritative (`invoiced`) regardless of the marker; otherwise the marker separates
	 * `not_invoiced` (checked) from `unchecked` (never asked — the NULL that must survive).
	 *
	 * @param mixed $civ        converted_invoice_id
	 * @param mixed $chk        invoice_checked_at
	 * @param mixed $inv_id     joined invoice id (null when none / not live)
	 * @param mixed $inv_status joined invoice status
	 * @return array{state:string,invoice_id:int,checked:bool,checked_at:?string}
	 */
	private static function classify( $civ, $chk, $inv_id, $inv_status ): array {
		$inv_id  = (int) $inv_id;
		$live    = ( $inv_id > 0 ) && self::is_live_status( (string) $inv_status );
		$checked = self::is_checked( $chk );

		if ( $live ) {
			$state = self::STATE_INVOICED;
		} elseif ( $checked ) {
			$state = self::STATE_NOT_INVOICED;
		} else {
			$state = self::STATE_UNCHECKED;
		}

		return array(
			'state'      => $state,
			'invoice_id' => $live ? $inv_id : 0,
			'checked'    => $checked,
			'checked_at' => $checked ? (string) $chk : null,
		);
	}

	/**
	 * Is invoice_checked_at a real timestamp? NULL, empty, and the MySQL zero-date all mean
	 * "nobody has asked" — the `unchecked` fact this whole class is built to preserve.
	 *
	 * @param mixed $chk
	 * @return bool
	 */
	private static function is_checked( $chk ): bool {
		if ( null === $chk ) {
			return false;
		}
		$chk = trim( (string) $chk );
		return ( '' !== $chk && '0000-00-00 00:00:00' !== $chk );
	}

	/**
	 * A linked invoice row is "live" (a real billing document) unless it has been voided. This
	 * is only consulted once the row is known to exist, so an empty status still counts as
	 * live — existence is the signal, `void` is the single terminal exception.
	 *
	 * @param string $status
	 * @return bool
	 */
	private static function is_live_status( string $status ): bool {
		return 'void' !== strtolower( trim( $status ) );
	}

	/**
	 * The SAFE default when a row cannot be read: `unchecked` (silent to the Ai), NEVER
	 * `not_invoiced`. A blank or unreadable billing panel must not read as "never invoiced".
	 *
	 * @return array{state:string,invoice_id:int,checked:bool,checked_at:?string}
	 */
	private static function unknown_state(): array {
		return array(
			'state'      => self::STATE_UNCHECKED,
			'invoice_id' => 0,
			'checked'    => false,
			'checked_at' => null,
		);
	}
}
