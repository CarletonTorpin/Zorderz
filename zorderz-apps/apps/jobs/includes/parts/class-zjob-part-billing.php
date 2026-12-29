<?php
/**
 * ZJOB_Part_Billing — what was invoiced and paid on a Project, from the records this site holds. Never a request to the billing
 * system: a person is waiting.
 *
 * WHICH INVOICES ARE A PROJECT'S
 *   - what its estimates' own rows name: the invoice Estimates made from one (converted_invoice_id), or the one the Document
 *     desk made for it in the billing system (billing_invoice_id);
 *   - every invoice the billing system made from one of its estimates (ZJOB_Billing_Copy): a deposit, then the balance;
 *   - what the Project itself points at (ZJOB_Project_Refs, `invoice`).
 * One that was deleted or made void is no invoice. A draft is shown, and is not counted as invoiced. Where the billing system
 * has an invoice for an estimate, one that Estimates made from the same estimate as well is shown and not added up again.
 *
 * WHAT IS CLAIMED
 *   "Invoiced" as soon as one is there, or the billing system says the estimate is. "Not invoiced" only when that is known:
 *   the copies of the billing system are whole and up to date and hold the estimate, or the estimate never went to a billing
 *   system and this business makes its invoices in Estimates. Otherwise nothing is said, and no step is claimed.
 *
 * WHAT HAPPENED TO EACH (sent, opened, reminded) comes from the billing system's own history, where it has one, read once an hour
 * (ZJOB_Billing_History). Of an invoice Estimates made, and where there is no such history: the day it was sent, as recorded here.
 *
 * WHO ASKS HERE
 *   facts()                              invoiced, paid, due and the days, for a whole list of Projects: the stage, My next
 *   invoices()                           the list on the screen, for whoever may see this Project's money and nobody else
 *   zjob_project_money                   My next's and the next step's "Send the invoice" and "Waiting for payment"
 *   zjob_project_invoice_history         the same invoices as ZJOB_Project_Homes takes them
 *   zjob_project_client                  whose Project it is in the billing system: homes are told apart by it
 *   po_invoice()                         the number a material order's PO is made from
 *
 * THE PO'S NUMBER is that of the Project's invoice. With two different ones nobody can tell which: it is said, and somebody who
 * may work on the orders chooses. The number a job had first, while it had only one invoice, stays its number when the balance
 * is invoiced later. What was chosen, or was first, is the reference marked `confirmed` (ZJOB_Project_Refs).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

foreach ( array( 'copy', 'history', 'offers', 'gaps' ) as $zjob_b ) {
	if ( is_file( dirname( __DIR__ ) . '/class-zjob-billing-' . $zjob_b . '.php' ) ) {
		require_once dirname( __DIR__ ) . '/class-zjob-billing-' . $zjob_b . '.php';
	}
}
unset( $zjob_b );

class ZJOB_Part_Billing {

	/** Money under half a cent is none. */
	const CENT = 0.004;
	/** Projects whose invoices are recorded on them in one pass. */
	const PASS = 40;
	/** Invoices shown on one Project. */
	const SHOW = 20;

	/** This request's answers: project id => what read() found, null when it could not be read. */
	private static $memo = array();

	/** Whether this business makes invoices in Estimates (null: not asked yet), and CRM contact => billing clients. */
	private static $here = null;
	private static $contacts = null;

	public static function init(): void {
		ZJOB_Project_Parts::add( 'billing', array( 'detail' => array( __CLASS__, 'detail' ) ) );
		add_filter( 'zjob_project_money', array( __CLASS__, 'money' ), 10, 2 );
		add_filter( 'zjob_project_invoice_history', array( __CLASS__, 'history' ), 10, 2 );
		add_filter( 'zjob_project_client', array( __CLASS__, 'client' ), 10, 2 );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
		add_action( 'wp_ajax_zjob_po_invoice', array( __CLASS__, 'ajax_choose' ) );
		// No _nopriv variant.
		add_action( 'zjob_project_sweep', array( __CLASS__, 'record_pass' ), 20 );
		if ( class_exists( 'ZJOB_Billing_History' ) ) {
			ZJOB_Billing_History::init();
		}
		if ( class_exists( 'ZJOB_Billing_Offers' ) ) {
			ZJOB_Billing_Offers::init();
		}
		if ( class_exists( 'ZJOB_Billing_Gaps' ) ) {
			ZJOB_Billing_Gaps::init();
		}
	}

	/** Forget this request's answers (something was written; tests). */
	public static function flush(): void {
		self::$memo     = array();
		self::$here     = null;
		self::$contacts = null;
		ZJOB_Billing_Copy::reset();
	}

	/* ── The facts ──────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Where the money of these Projects stands: [ project id => { invoiced: bool, invoices: int, paid: bool, due: float or
	 * null, invoiced_on: 'Y-m-d' or '', paid_on: 'Y-m-d' or '', as_of: 'Y-m-d H:i:s' in UTC or '' } ]. A Project nothing is
	 * known of is not in the answer. A few statements however many there are, and no amount leaves this class unasked for:
	 * whoever shows `due` asks first who may see it.
	 *
	 * @param string[] $project_ids
	 */
	public static function facts( array $project_ids ): array {
		$out = array();
		foreach ( self::read( $project_ids ) as $pid => $p ) {
			$f = self::sum( $p );
			if ( null !== $f ) {
				$out[ (string) $pid ] = $f;
			}
		}
		return $out;
	}

	/** One Project's facts from what read() found, or null when nothing is known. PURE. */
	public static function sum( array $p ): ?array {
		$out = array( 'invoiced' => false, 'invoices' => 0, 'paid' => false, 'due' => null, 'invoiced_on' => '', 'paid_on' => '', 'as_of' => (string) $p['as_of'] );
		$inv = array_values( array_filter( $p['live'], static function ( $r ) {
			return ! $r['draft'] && ! $r['twice'];
		} ) );
		if ( ! $inv ) {
			if ( $p['marked'] ) {
				$out['invoiced'] = true; // the billing system says so and does not say which
				return $out;
			}
			return $p['none'] ? $out : null;
		}
		$due  = array_filter( array_column( $inv, 'due' ), static function ( $d ) {
			return null !== $d;
		} );
		$days = array_filter( array_column( $inv, 'issued' ), 'strlen' );
		$out['invoiced']    = true;
		$out['invoices']    = count( $inv );
		$out['due']         = $due ? round( (float) array_sum( $due ), 2 ) : null;
		$out['paid']        = count( $due ) === count( $inv ) && ! array_filter( $due, static function ( $d ) {
			return $d > self::CENT;
		} );
		$out['invoiced_on'] = $days ? (string) min( $days ) : '';
		$out['paid_on']     = $out['paid'] ? (string) max( array_merge( array( '' ), array_column( $inv, 'paid_on' ) ) ) : '';
		return $out;
	}

	/** zjob_project_money: { invoiced, due } for the steps of whoever may see money; as it was when nothing is known. */
	public static function money( $pre, $pid ) {
		if ( is_array( $pre ) ) {
			return $pre;
		}
		$f = self::facts( array( (string) $pid ) )[ (string) $pid ] ?? null;
		return $f ? array( 'invoiced' => $f['invoiced'], 'due' => $f['due'] ) : $pre;
	}

	/** zjob_project_invoice_history: the invoices as a billing system writes them, each with its payments. */
	public static function history( $pre, $pid ) {
		if ( is_array( $pre ) ) {
			return $pre;
		}
		$p = self::read( array( (string) $pid ) )[ (string) $pid ] ?? null;
		$f = $p ? self::sum( $p ) : null;
		if ( ! $f && empty( $p['live'] ) ) {
			return $pre;
		}
		if ( $f && $f['invoiced'] && ! $p['live'] ) {
			return array( array( 'invoice' => array( 'status' => 'sent' ) ) );
		}
		$out  = array();
		$paid = self::payments( $p['live'] );
		foreach ( array_reverse( $p['live'] ) as $r ) {
			if ( $r['twice'] ) {
				continue;
			}
			$inv = array(
				'number'      => $r['number'],
				'v3_status'   => self::state( $r, '' ),
				'amount'      => $r['amount'],
				'paid'        => $r['paid'],
				'outstanding' => $r['due'],
				'date_paid'   => $r['paid_on'],
			);
			if ( '' !== $r['sent_on'] ) {
				$inv['events'] = array( array( 'event' => 'sent', 'created_at' => $r['sent_on'] ) );
			}
			$out[] = array( 'invoice' => $inv, 'payments' => array_map( static function ( $x ) {
				return array( 'date' => $x['at'], 'amount' => $x['a'] );
			}, $paid[ $r['key'] ] ?? array() ) );
		}
		return $out;
	}

	/** zjob_project_client: the billing system's own id of this Project's customer, or as it was. */
	public static function client( $pre, $pid ) {
		if ( '' !== (string) $pre ) {
			return $pre;
		}
		$p = self::read( array( (string) $pid ) )[ (string) $pid ] ?? null;
		return $p && '' !== $p['client'] ? $p['client'] : $pre;
	}

	/** The one client in the billing system that estimates for this CRM contact were made for; '' when there is none, or two. */
	public static function client_of_contact( int $contact ): string {
		global $wpdb;
		if ( null === self::$contacts ) {
			self::$contacts = array();
			$t              = self::estimates_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the Estimates app's own table name; no input in the query.
			foreach ( '' === $t ? array() : (array) $wpdb->get_results( "SELECT DISTINCT crm_contact_id, billing_cust_id FROM {$t} WHERE crm_contact_id <> '' AND billing_cust_id <> ''", ARRAY_A ) as $r ) {
				self::$contacts[ (int) $r['crm_contact_id'] ][ (string) $r['billing_cust_id'] ] = true;
			}
		}
		$has = self::$contacts[ $contact ] ?? array();
		return $contact > 0 && 1 === count( $has ) ? (string) key( $has ) : '';
	}

	/* ── Reading ────────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * What the site holds of these Projects' invoices: [ project id => { estimates: how many, live, gone: rows by key, marked,
	 * none: as of_estimates() says them, for all its estimates, billed: is a document of the billing system part of it,
	 * client, as_of, refs } ]. A Project with neither an estimate nor an invoice, and one that could not be read, are not in it.
	 *
	 * @param string[] $project_ids
	 */
	public static function read( array $project_ids ): array {
		global $wpdb;
		$want = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), static function ( $id ) {
			return 1 === preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $id );
		} ) ) );
		$ask  = array_values( array_diff( $want, array_map( 'strval', array_keys( self::$memo ) ) ) );
		foreach ( array_chunk( $ask, 200 ) as $part ) {
			if ( ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) ) {
				break;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the app's own table; one %s per id.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Zdz_Flow_DB::refs() . " WHERE `system` IN ('estimate','invoice') AND entity = 'document' AND work_item_id IN (" . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				continue; // not remembered: the next one who asks may have more luck
			}
			$has = array();
			foreach ( Zdz_Flow_Refs::in_recorded_order( $rows ) as $r ) {
				$has[ (string) $r['work_item_id'] ][ (string) $r['system'] ][ (string) $r['external_id'] ] = $r;
			}
			$found = self::put_together( $has );
			if ( null === $found ) {
				continue;
			}
			foreach ( $part as $pid ) {
				self::$memo[ $pid ] = $found[ $pid ] ?? null;
			}
		}
		$out = array();
		foreach ( $want as $pid ) {
			if ( ! empty( self::$memo[ $pid ] ) ) {
				$out[ $pid ] = self::$memo[ $pid ];
			}
		}
		return $out;
	}

	/** @param array $has project id => system => external id => reference. Null when something could not be read. */
	private static function put_together( array $has ): ?array {
		$ests = array();
		$refs = array();
		foreach ( $has as $pid => $by ) {
			foreach ( array_keys( $by['estimate'] ?? array() ) as $eid ) {
				if ( (int) $eid > 0 && ( ! class_exists( 'ZJOB_Project_PV_Test' ) || ZJOB_Project_PV_Test::pair_ok( (string) $pid, (int) $eid ) ) ) {
					$ests[ $pid ][] = (int) $eid;
				}
			}
			$refs = array_merge( $refs, array_map( 'strval', array_keys( $by['invoice'] ?? array() ) ) );
		}
		$of   = self::of_estimates( $ests ? array_merge( ...array_values( $ests ) ) : array() );
		$held = self::by_refs( $refs );
		if ( null === $of || null === $held ) {
			return null;
		}
		$out = array();
		foreach ( $has as $pid => $by ) {
			$p     = array( 'estimates' => 0, 'live' => array(), 'gone' => array(), 'marked' => false, 'none' => false, 'billed' => false, 'client' => '', 'as_of' => '', 'refs' => $by['invoice'] ?? array() );
			$known = 0;
			foreach ( $ests[ $pid ] ?? array() as $eid ) {
				$e = $of[ $eid ] ?? null;
				if ( ! $e ) {
					continue; // its row is gone: nothing is known of it
				}
				$p['estimates']++;
				$p['live']  += $e['live'];
				$p['gone']  += $e['gone'];
				$p['marked'] = $p['marked'] || $e['marked'];
				$p['client'] = '' !== $p['client'] ? $p['client'] : $e['client'];
				$p['billed'] = $p['billed'] || '' !== $e['billing_id'];
				$known      += $e['none'] ? 1 : 0;
			}
			foreach ( array_keys( $p['refs'] ) as $ref ) {
				$r = $held[ (string) $ref ] ?? null;
				if ( $r && ! isset( $p['live'][ $r['key'] ] ) && ! isset( $p['gone'][ $r['key'] ] ) ) {
					$p[ self::is_gone( $r ) ? 'gone' : 'live' ][ $r['key'] ] = $r;
				}
			}
			if ( ! $p['estimates'] && ! $p['live'] && ! $p['gone'] ) {
				continue;
			}
			uasort( $p['live'], array( __CLASS__, 'older_first' ) );
			foreach ( $p['live'] as $r ) {
				$p['billed'] = $p['billed'] || ! $r['own'];
				$p['client'] = '' !== $p['client'] ? $p['client'] : $r['client'];
			}
			$p['none']  = $p['estimates'] > 0 && $known === count( $ests[ $pid ] ?? array() );
			$p['as_of'] = $p['billed'] ? ZJOB_Billing_Copy::as_of() : '';
			$out[ $pid ] = $p;
		}
		return $out;
	}

	/**
	 * The invoices of these estimates, by the estimate's id here: { billing_id, number, client, live, gone: rows by key,
	 * marked: the billing system says it is invoiced and no invoice is known, none: it is known that there is none,
	 * est_gone: the estimate itself was deleted there }. An estimate whose row is not here is left out; null when something
	 * could not be read.
	 *
	 * @param int[] $estimate_ids
	 */
	public static function of_estimates( array $estimate_ids ): ?array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $estimate_ids ), static function ( $i ) {
			return $i > 0;
		} ) ) );
		$t   = self::estimates_table();
		if ( ! $ids || '' === $t ) {
			return array();
		}
		$rows = array();
		foreach ( array_chunk( $ids, 500 ) as $part ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
			$got = $wpdb->get_results( "SELECT id, doc_type, billing_doc_id, billing_doc_num, doc_number, billing_cust_id, converted_invoice_id, billing_invoice_id, billing_invoice_num FROM {$t} WHERE id IN (" . implode( ',', $part ) . ')', ARRAY_A );
			if ( ! is_array( $got ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			foreach ( $got as $r ) {
				$rows[ (int) $r['id'] ] = $r;
			}
		}
		$bill  = array_filter( array_map( 'strval', array_column( $rows, 'billing_doc_id', 'id' ) ), 'strlen' );
		$own   = self::own_invoices( $rows );
		$from  = ZJOB_Billing_Copy::invoices_from( $bill );
		$named = ZJOB_Billing_Copy::invoices( array_column( $rows, 'billing_invoice_id' ) );
		$copy  = ZJOB_Billing_Copy::estimates( $bill );
		if ( null === $own || null === $from || null === $named || null === $copy ) {
			return null;
		}
		$fresh = $bill && ZJOB_Billing_Copy::fresh();
		$out   = array();
		foreach ( $rows as $eid => $r ) {
			$bid = (string) $r['billing_doc_id'];
			$all = $own[ $eid ] ?? array();
			foreach ( $from[ $bid ] ?? array() as $x ) {
				$all[ 'b' . $x['id'] ] = self::billed( $x );
			}
			$nid = (string) $r['billing_invoice_id'];
			if ( '' !== $nid && '0' !== $nid ) { // the desk made it: known by its number until the copy has it
				$all[ 'b' . $nid ] = isset( $named[ $nid ] ) ? self::billed( $named[ $nid ] ) : self::blank( 'b' . $nid, $nid, (string) $r['billing_invoice_num'] );
			}
			$e = array(
				'billing_id' => $bid,
				'number'     => (string) ( '' !== (string) $r['billing_doc_num'] ? $r['billing_doc_num'] : $r['doc_number'] ),
				'client'     => '' !== (string) $r['billing_cust_id'] ? (string) $r['billing_cust_id'] : (string) ( $copy[ $bid ]['client'] ?? '' ),
				'live'       => array(),
				'gone'       => array(),
				'marked'     => false,
				'none'       => false,
				'est_gone'   => ZJOB_Billing_Copy::DELETED === (int) ( $copy[ $bid ]['vis'] ?? 0 ),
			);
			foreach ( $all as $k => $x ) {
				$e[ self::is_gone( $x ) ? 'gone' : 'live' ][ $k ] = $x;
			}
			$there = array_filter( $e['live'], static function ( $x ) {
				return ! $x['own'] && ! $x['draft'];
			} );
			foreach ( $there ? $e['live'] : array() as $k => $x ) {
				$e['live'][ $k ]['twice'] = $x['own'];
			}
			$marked      = 'invoice' === (string) $r['doc_type'] || ! empty( $copy[ $bid ]['invoiced'] );
			$e['marked'] = $marked && ! $e['live'] && ! $e['gone'];
			$e['none']   = ! array_filter( $e['live'], static function ( $x ) {
				return ! $x['draft'];
			} ) && ! $e['marked'] && ( '' !== $bid ? $fresh && isset( $copy[ $bid ] ) : ( $e['gone'] || self::invoices_here() ) );
			$out[ $eid ] = $e;
		}
		return $out;
	}

	/** The invoices Estimates itself made from these rows: [ estimate id => key => row ]; null when they could not be read. */
	private static function own_invoices( array $rows ): ?array {
		global $wpdb;
		$t = self::invoices_table();
		if ( '' === $t || ! $rows ) {
			return array();
		}
		$made = array_filter( array_map( 'intval', array_column( $rows, 'converted_invoice_id', 'id' ) ) );
		$out  = array();
		foreach ( array_chunk( array_map( 'intval', array_keys( $rows ) ), 500 ) as $part ) {
			$ids = array_values( array_intersect_key( $made, array_flip( $part ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
			$got = $wpdb->get_results( 'SELECT ' . self::OWN . " FROM {$t} WHERE source_estimate_id IN (" . implode( ',', $part ) . ')' . ( $ids ? ' OR id IN (' . implode( ',', $ids ) . ')' : '' ), ARRAY_A );
			if ( ! is_array( $got ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			foreach ( $got as $r ) {
				$x   = self::own( $r );
				$for = array_keys( $made, (int) $r['id'], true );
				if ( isset( $rows[ (int) $r['source_estimate_id'] ] ) ) {
					$for[] = (int) $r['source_estimate_id'];
				}
				foreach ( array_unique( $for ) as $eid ) {
					$out[ (int) $eid ][ $x['key'] ] = $x;
				}
			}
		}
		return $out;
	}

	/** The invoices these references name: [ external id => row ]; one the site knows nothing of is left out. */
	private static function by_refs( array $refs ): ?array {
		global $wpdb;
		$out = ZJOB_Billing_Copy::invoices( $refs );
		if ( null === $out ) {
			return null;
		}
		$out = array_map( array( __CLASS__, 'billed' ), $out );
		$ids = array();
		foreach ( $refs as $ref ) {
			if ( preg_match( '/\Aown([1-9]\d{0,17})\z/', (string) $ref, $m ) ) {
				$ids[] = (int) $m[1];
			}
		}
		$t = $ids ? self::invoices_table() : '';
		if ( '' !== $t ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
			$got = $wpdb->get_results( 'SELECT ' . self::OWN . " FROM {$t} WHERE id IN (" . implode( ',', array_unique( $ids ) ) . ')', ARRAY_A );
			if ( ! is_array( $got ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			foreach ( $got as $r ) {
				$out[ 'own' . (int) $r['id'] ] = self::own( $r );
			}
		}
		return $out;
	}

	const OWN = 'id, invoice_number, source_estimate_id, total_amount, amount_paid, status, doc_date, due_date, created_at, sent_at, paid_at';

	/** One invoice, nothing known of it but its number. PURE. */
	private static function blank( string $key, string $id, string $number ): array {
		return array( 'key' => $key, 'id' => $id, 'own' => false, 'number' => trim( $number ), 'issued' => '', 'due_on' => '', 'paid_on' => '', 'sent_on' => '', 'amount' => null, 'paid' => null, 'due' => null,
			'draft' => false, 'seen' => false, 'vis' => 0, 'client' => '', 'twice' => false );
	}

	/** One invoice of the billing system. PURE. */
	private static function billed( array $x ): array {
		return array_merge( self::blank( 'b' . $x['id'], $x['id'], $x['number'] ), $x );
	}

	/** One invoice Estimates made. PURE. */
	private static function own( array $r ): array {
		$st   = strtolower( trim( (string) $r['status'] ) );
		$sum  = round( (float) $r['total_amount'], 2 );
		$paid = round( (float) $r['amount_paid'], 2 );
		$day  = ZJOB_Billing_Copy::day( $r['doc_date'] ?? '' );
		return array_merge( self::blank( 'own' . (int) $r['id'], 'own' . (int) $r['id'], (string) $r['invoice_number'] ), array(
			'own'     => true,
			'issued'  => '' !== $day ? $day : ZJOB_Billing_Copy::day( $r['created_at'] ?? '' ),
			'due_on'  => ZJOB_Billing_Copy::day( $r['due_date'] ?? '' ),
			'paid_on' => 'paid' === $st ? ZJOB_Billing_Copy::day( $r['paid_at'] ?? '' ) : '',
			'sent_on' => ZJOB_Billing_Copy::day( $r['sent_at'] ?? '' ),
			'amount'  => $sum,
			'paid'    => $paid,
			'due'     => max( 0.0, round( $sum - $paid, 2 ) ),
			'draft'   => 'draft' === $st,
			'vis'     => 'void' === $st ? ZJOB_Billing_Copy::DELETED : ZJOB_Billing_Copy::ACTIVE,
		) );
	}

	private static function is_gone( array $r ): bool {
		return ZJOB_Billing_Copy::DELETED === (int) $r['vis'];
	}

	/** By the day it was issued, then as the billing system numbered them. PURE. */
	private static function older_first( array $a, array $b ): int {
		$c = strcmp( (string) $a['issued'], (string) $b['issued'] );
		return 0 !== $c ? $c : strnatcmp( (string) $a['id'], (string) $b['id'] );
	}

	/** Does this business make invoices in Estimates? Then one that is not there was not made. */
	private static function invoices_here(): bool {
		global $wpdb;
		if ( null === self::$here ) {
			$t          = self::invoices_table();
			self::$here = '' !== $t && 1 === (int) $wpdb->get_var( "SELECT 1 FROM {$t} WHERE status <> 'void' LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the Estimates app's own table name; no input in the query.
		}
		return self::$here;
	}

	/** What was paid on these invoices: [ key => [ { at, a } ] ]. */
	private static function payments( array $live ): array {
		global $wpdb;
		$out = array();
		$bid = array();
		$own = array();
		foreach ( $live as $r ) {
			if ( $r['own'] ) {
				$own[] = (int) substr( $r['id'], 3 );
			} else {
				$bid[] = $r['id'];
			}
		}
		foreach ( (array) ZJOB_Billing_Copy::payments( $bid ) as $id => $list ) {
			$out[ 'b' . $id ] = $list;
		}
		$t = $own && is_callable( array( 'ZEST_DB', 'payments_table' ) ) ? ZJOB_Billing_Copy::table( 'zest_payments' ) : '';
		if ( $t ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
			foreach ( (array) $wpdb->get_results( "SELECT invoice_id, amount, received_at, created_at FROM {$t} WHERE invoice_id IN (" . implode( ',', $own ) . ') ORDER BY received_at ASC, id ASC', ARRAY_A ) as $r ) {
				$day = ZJOB_Billing_Copy::day( $r['received_at'] ?? '' );
				$out[ 'own' . (int) $r['invoice_id'] ][] = array( 'at' => '' !== $day ? $day : ZJOB_Billing_Copy::day( $r['created_at'] ?? '' ), 'a' => round( (float) $r['amount'], 2 ) );
			}
		}
		return $out;
	}

	private static function estimates_table(): string {
		return class_exists( 'ZEST_DB' ) && is_callable( array( 'ZEST_DB', 'estimates_table' ) ) ? (string) ZJOB_Billing_Copy::table( 'zest_estimates' ) : '';
	}

	private static function invoices_table(): string {
		return class_exists( 'ZEST_DB' ) && is_callable( array( 'ZEST_DB', 'invoices_table' ) ) ? (string) ZJOB_Billing_Copy::table( 'zest_invoices' ) : '';
	}

	/* ── The screen ─────────────────────────────────────────────────────────────────────────────────────── */

	/** May this person see what this Project's invoices say? The Projects' own rule for money; never in Privacy View. */
	private static function sees_money( array $project, int $uid ): bool {
		return ! ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() )
			&& class_exists( 'Zjob_Project_Visibility' ) && Zjob_Project_Visibility::decide_money( $uid, $project );
	}

	/**
	 * A Project's invoices for the screen, newest first; none for somebody who may not see its money. Each: { number, title,
	 * state: paid | part | unpaid | overdue | draft, word: the state in words, note, money: [ [ label, amount ] ], events:
	 * [ { day, what } ], none: why there is no event, or '' }, in words the page only has to draw.
	 */
	public static function invoices( string $project_id, int $uid ): array {
		$project = class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $project_id ) : null;
		if ( ! $project || ! self::sees_money( $project, $uid ) ) {
			return array();
		}
		$p = self::read( array( $project_id ) )[ $project_id ] ?? null;
		return $p ? self::rows( $p['live'], self::payments( $p['live'] ), self::today(), self::happened( $p['live'] ) ) : array();
	}

	/** What the billing system says happened to those of these invoices that are its own: [ its id => ZJOB_Billing_History::said() ]. */
	private static function happened( array $live, bool $note = true ): array {
		$ids = array_column( array_filter( $live, static function ( $r ) {
			return ! $r['own'];
		} ), 'id' );
		return $ids && class_exists( 'ZJOB_Billing_History' ) ? ZJOB_Billing_History::said( array_map( 'strval', $ids ), $note ) : array();
	}

	/** What happened to a Project's newest invoice, in a few words for the progress bar; '' when nothing is known. For somebody who may see its money. */
	public static function newest_said( string $project_id ): string {
		$p    = self::read( array( $project_id ) )[ $project_id ] ?? null;
		$live = $p ? array_filter( $p['live'], static function ( $r ) {
			return ! $r['draft'] && ! $r['twice'];
		} ) : array();
		$last = $live ? end( $live ) : null;
		$is   = $last ? self::happened( array( $last ), false )[ $last['id'] ] ?? null : null;
		$now  = self::today();
		return $is ? ZJOB_Billing_History::short( $is['events'], static function ( $day ) use ( $now ) {
			return self::day_text( $day, $now );
		} ) : '';
	}

	/** Where one invoice's money stands. $today '' leaves "overdue" unsaid. PURE. */
	public static function state( array $r, string $today ): string {
		if ( $r['draft'] ) {
			return 'draft';
		}
		if ( null === $r['due'] ) {
			return '';
		}
		if ( $r['due'] <= self::CENT ) {
			return 'paid';
		}
		if ( '' !== $today && '' !== $r['due_on'] && $r['due_on'] < $today ) {
			return 'overdue';
		}
		return (float) $r['paid'] > self::CENT ? 'part' : 'unpaid';
	}

	/** The rows of invoices(), from the invoices, their payments, and what happened to them (happened()) alone. PURE apart from the words. */
	public static function rows( array $live, array $paid, string $today, array $happened = array() ): array {
		$words = array(
			'paid'    => __( 'Paid', 'zorderz' ),
			'part'    => __( 'Part paid', 'zorderz' ),
			'unpaid'  => __( 'Not paid yet', 'zorderz' ),
			'overdue' => __( 'Overdue', 'zorderz' ),
			'draft'   => __( 'Draft, not sent', 'zorderz' ),
			''        => __( 'Made; its amounts are not here yet', 'zorderz' ),
		);
		$out   = array();
		foreach ( array_slice( array_reverse( $live ), 0, self::SHOW ) as $r ) {
			$state = self::state( $r, $today );
			$notes = array();
			if ( '' !== $r['issued'] ) {
				/* translators: %s: a day, such as "Fri Nov 27" */
				$notes[] = sprintf( __( 'issued %s', 'zorderz' ), self::day_text( $r['issued'], $today ) );
			}
			if ( '' !== $r['due_on'] && in_array( $state, array( 'part', 'unpaid', 'overdue' ), true ) ) {
				/* translators: %s: a day, such as "Fri Nov 27" */
				$notes[] = sprintf( __( 'due %s', 'zorderz' ), self::day_text( $r['due_on'], $today ) );
			}
			if ( ZJOB_Billing_Copy::ARCHIVED === (int) $r['vis'] ) {
				$notes[] = __( 'archived', 'zorderz' );
			}
			if ( $r['twice'] ) {
				$notes[] = __( 'made in Estimates as well; the billing system\'s own invoice counts', 'zorderz' );
			}
			$is     = $r['own'] ? null : ( $happened[ $r['id'] ] ?? null );
			$events = $is ? ZJOB_Billing_History::lines( $is['events'], ! empty( $paid[ $r['key'] ] ) ) : array();
			if ( '' !== $r['sent_on'] ) {
				$events[] = array( 'at' => $r['sent_on'], 'what' => __( 'Sent', 'zorderz' ) );
			}
			foreach ( $paid[ $r['key'] ] ?? array() as $x ) {
				$events[] = array(
					'at'   => (string) $x['at'],
					/* translators: %s: an amount of money */
					'what' => $x['a'] < 0 ? sprintf( __( '%s taken back', 'zorderz' ), self::cash( abs( $x['a'] ) ) ) : sprintf( __( 'Payment of %s', 'zorderz' ), self::cash( $x['a'] ) ),
				);
			}
			usort( $events, static function ( $a, $b ) {
				return strcmp( $a['at'], $b['at'] );
			} );
			$number = ZDZ_Doc_Number::clean( $r['number'] );
			$out[]  = array(
				'number' => $number,
				/* translators: %s: an invoice number */
				'title'  => '' !== $number ? sprintf( __( 'Invoice %s', 'zorderz' ), $number ) : __( 'Invoice without a number', 'zorderz' ),
				'state'  => $state,
				'word'   => $words[ $state ] . ( $r['seen'] && in_array( $state, array( 'unpaid', 'overdue' ), true ) ? ', ' . __( 'the customer has opened it', 'zorderz' ) : '' ),
				'note'   => implode( ', ', $notes ),
				'money'  => null === $r['amount'] ? array() : array(
					array( __( 'Total', 'zorderz' ), self::cash( (float) $r['amount'] ) ),
					array( __( 'Paid', 'zorderz' ), self::cash( (float) $r['paid'] ) ),
					array( __( 'Still due', 'zorderz' ), self::cash( (float) $r['due'] ) ),
				),
				'events' => array_map( static function ( $e ) use ( $today ) {
					return array( 'day' => self::day_text( $e['at'], $today ), 'what' => $e['what'] );
				}, $events ),
				'none'   => $is ? ZJOB_Billing_History::nothing( $is ) : '',
			);
		}
		return $out;
	}

	/** An amount the way the business writes one. */
	private static function cash( float $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( $v ) : number_format( $v, 2 );
	}

	/** A day as the business writes one, with its year when that is not this one. */
	private static function day_text( string $ymd, string $today ): string {
		if ( '' === $ymd ) {
			return '';
		}
		$year = substr( $ymd, 0, 4 ) !== substr( $today, 0, 4 );
		if ( $year || ! class_exists( 'ZJOB_Visits' ) ) {
			$f = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? (string) ZDZ_Business_Profile::date_text( $year ? 'M j, Y' : 'M j' ) : ( $year ? 'M j, Y' : 'M j' );
			$t = strtotime( $ymd . ' 12:00:00 UTC' );
			return function_exists( 'wp_date' ) ? (string) wp_date( $f, $t, new DateTimeZone( 'UTC' ) ) : gmdate( $f, $t );
		}
		return ZJOB_Visits::day_words( $ymd );
	}

	private static function today(): string {
		return function_exists( 'current_time' ) ? (string) current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	}

	/** A stored moment (UTC) as the page says it: the day and the time on the site's clock. */
	private static function moment( string $utc ): string {
		$local = '' !== $utc && function_exists( 'get_date_from_gmt' ) ? (string) get_date_from_gmt( $utc, 'Y-m-d H:i' ) : substr( $utc, 0, 16 );
		return '' === $local ? '' : ( class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::day_time_words( substr( $local, 0, 10 ), substr( $local, 11, 5 ) ) : $local );
	}

	/**
	 * What an opened Project gets: { invoices: rows or null (not for this person), say: a line where there is none, as_of,
	 * suppliers: rows, po: { numbers, number } or null, waits: why its estimate is not here yet, or '' }. Null when there is
	 * nothing to show this person.
	 */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $jobs, $visible );
		$pid = (string) $project['id'];
		$p   = self::read( array( $pid ) )[ $pid ] ?? null;
		$out = array( 'invoices' => null, 'say' => '', 'as_of' => '', 'suppliers' => array(), 'po' => null, 'waits' => class_exists( 'ZJOB_Billing_Offers' ) ? ZJOB_Billing_Offers::waits( $pid ) : '' );
		if ( $p && self::sees_money( $project, $uid ) ) {
			$out['invoices'] = self::rows( $p['live'], self::payments( $p['live'] ), self::today(), self::happened( $p['live'] ) );
			if ( ! $out['invoices'] ) {
				$out['say'] = self::say( $p );
				if ( '' === $out['say'] ) {
					$out['invoices'] = null; // nobody here could know: nothing is said
				}
			}
			$at = '' !== $p['as_of'] ? self::moment( $p['as_of'] ) : '';
			/* translators: %s: a day and a time, such as "Fri Nov 27, 2:10 pm" */
			$out['as_of'] = '' !== $at && null !== $out['invoices'] ? sprintf( __( 'The billing system as of %s.', 'zorderz' ), $at ) : '';
		}
		$out['suppliers'] = class_exists( 'ZJOB_Supplier_Invoices' ) && method_exists( 'ZJOB_Supplier_Invoices', 'for_project' ) ? ZJOB_Supplier_Invoices::for_project( $project, $uid ) : array();
		if ( $p && class_exists( 'ZJOB_Project_Orders' ) && ZJOB_Project_Orders::sides( $uid, $project ) ) {
			$all = self::numbers( $p['live'] );
			if ( count( $all ) > 1 ) {
				$out['po'] = array( 'numbers' => array_values( $all ), 'number' => self::po_invoice( $pid )['number'] );
			}
		}
		return null === $out['invoices'] && ! $out['suppliers'] && ! $out['po'] && '' === $out['waits'] ? null : $out;
	}

	/** What stands where a Project has no invoice to show; '' when nobody here could know. PURE apart from the words. */
	public static function say( array $p ): string {
		$f = self::sum( $p );
		if ( $f && $f['invoiced'] ) {
			return __( 'Invoiced in the billing system. Which invoice it is is not known here.', 'zorderz' );
		}
		if ( $p['gone'] ) {
			return __( 'Its invoice was deleted.', 'zorderz' );
		}
		if ( $f ) {
			return __( 'Not invoiced yet.', 'zorderz' );
		}
		return $p['billed'] ? __( 'Not known yet: this site\'s copy of the billing system is not up to date.', 'zorderz' ) : '';
	}

	/** The words part-billing.js draws with. */
	public static function words( $words ): array {
		return (array) $words + array(
			'billing'      => __( 'Billing', 'zorderz' ),
			'supBills'     => __( 'Supplier invoices for this job', 'zorderz' ),
			'supNotThis'   => __( 'Not this job', 'zorderz' ),
			'supNotSure'   => __( 'Take this invoice off the job? It goes back to the materials desk, to be matched again.', 'zorderz' ),
			'supToAll'     => __( 'Show a job\'s supplier invoices to everybody who may open it (without the amounts)', 'zorderz' ),
			'poWhich'      => __( 'This job has more than one invoice. Which one do its material orders go by?', 'zorderz' ),
			'poChosen'     => __( 'Its material orders go by this one.', 'zorderz' ),
			'poUse'        => __( 'Use this one', 'zorderz' ),
			'offersTitle'  => __( 'In the billing system, not a project yet', 'zorderz' ),
			'offersNote'   => __( 'Made straight in the billing system. Tap one to make it a project. Its lines and address come from there.', 'zorderz' ),
			'offersGo'     => __( 'Make it a project', 'zorderz' ),
			'offersBusy'   => __( 'Making the project', 'zorderz' ),
			'offersSame'   => __( 'There is a project for this name already. Check that it is not the same job.', 'zorderz' ),
			'billingFail'  => __( 'That did not work. Try again.', 'zorderz' ),
		);
	}

	/* ── The number of a material order's PO ────────────────────────────────────────────────────────────── */

	/** A number as it is compared: letters and digits, without the zeros before it. PURE. */
	private static function same( string $number ): string {
		$n = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $number ) );
		return ltrim( $n, '0' );
	}

	/** The different numbers these invoices carry, oldest first: [ compared => as written ]. Drafts only while there is nothing else. PURE. */
	public static function numbers( array $live ): array {
		$sent = array_filter( $live, static function ( $r ) {
			return ! $r['draft'];
		} );
		$out  = array();
		foreach ( $sent ? $sent : $live as $r ) {
			$k = self::same( $r['number'] );
			if ( '' !== $k && ! isset( $out[ $k ] ) ) {
				$out[ $k ] = $r['number'];
			}
		}
		return $out;
	}

	/**
	 * The invoice number a Project's PO is made from: { number: '' when there is none or it cannot be told, several: the
	 * numbers somebody has to choose from }. What it finds is recorded on the Project (never for an account in Privacy View).
	 */
	public static function po_invoice( string $project_id ): array {
		$p = self::read( array( $project_id ) )[ $project_id ] ?? null;
		if ( ! $p ) {
			return array( 'number' => '', 'several' => array() );
		}
		$all    = self::numbers( $p['live'] );
		$chosen = self::chosen( $all, $p['refs'] );
		if ( ! ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) ) {
			self::record( $project_id, $p, 1 === count( $all ) );
		}
		if ( 1 === count( $all ) ) {
			return array( 'number' => (string) reset( $all ), 'several' => array() );
		}
		return array( 'number' => $chosen, 'several' => '' === $chosen ? array_values( $all ) : array() );
	}

	/** Of these numbers, the one the Project's references mark as its own; '' when none is marked, or two are. PURE. */
	private static function chosen( array $all, array $refs ): string {
		$hit = array();
		foreach ( $refs as $r ) {
			$k = self::same( (string) ( $r['external_version'] ?? '' ) );
			if ( 'confirmed' === (string) ( $r['sync_state'] ?? '' ) && isset( $all[ $k ] ) ) {
				$hit[ $k ] = $all[ $k ];
			}
		}
		return 1 === count( $hit ) ? (string) reset( $hit ) : '';
	}

	/**
	 * The Project's invoices, written on it as references; one that is there is left as it is, but for its number. The number
	 * of one that was deleted comes off: the billing system may give it to another job's.
	 */
	private static function record( string $pid, array $p, bool $only ): void {
		if ( ! class_exists( 'ZJOB_Project_Refs' ) || ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $pid ) ) ) {
			return;
		}
		foreach ( $p['live'] as $r ) {
			$have = $p['refs'][ $r['id'] ] ?? null;
			if ( '' === $r['number'] || ( $have && (string) ( $have['external_version'] ?? '' ) === $r['number'] ) ) {
				continue;
			}
			$how = $have && in_array( (string) $have['sync_state'], ZJOB_Project_Refs::CONFIDENCE, true ) ? (string) $have['sync_state'] : ( $only ? 'confirmed' : 'probable' );
			if ( ZJOB_Project_Refs::put( $pid, 'invoice', $r['id'], array( 'confidence' => $how, 'number' => $r['number'] ) ) && ! empty( self::$memo[ $pid ] ) ) {
				self::$memo[ $pid ]['refs'][ $r['id'] ] = array( 'external_id' => $r['id'], 'external_version' => $r['number'], 'sync_state' => $how );
			}
		}
		foreach ( $p['gone'] as $r ) {
			if ( '' !== (string) ( $p['refs'][ $r['id'] ]['external_version'] ?? '' ) && ZJOB_Project_Refs::put( $pid, 'invoice', $r['id'], array( 'confidence' => 'suggested', 'number' => null ) ) && ! empty( self::$memo[ $pid ] ) ) {
				self::$memo[ $pid ]['refs'][ $r['id'] ]['external_version'] = null;
			}
		}
	}

	/**
	 * Every quarter of an hour, with the Projects' own sweep: the invoices made since are written on their Projects, and the
	 * numbers of deleted ones come off, so that a supplier's bill or a receipt that carries one finds its job although nobody
	 * opened it.
	 */
	public static function record_pass(): void {
		if ( ! class_exists( 'Zdz_Sweep' ) || ! class_exists( 'Zdz_Flow_DB' ) ) {
			return;
		}
		Zdz_Sweep::run(
			'zjob_project_invoices',
			static function ( $limit ) {
				return self::unrecorded( (int) $limit );
			},
			static function ( $pid ) {
				self::po_invoice( (string) $pid );
			},
			array( 'service' => 'zjob_project_invoices', 'batch_limit' => self::PASS )
		);
	}

	/** Projects an invoice of theirs is not written on yet, or a deleted one still is. @return string[] */
	public static function unrecorded( int $limit ): array {
		global $wpdb;
		$e = self::estimates_table();
		if ( '' === $e || ! class_exists( 'Zdz_Flow_DB' ) ) {
			return array();
		}
		$refs  = Zdz_Flow_DB::refs();
		$limit = max( 1, min( 200, $limit ) );
		$own   = "JOIN {$refs} r ON r.`system` = 'estimate' AND r.entity = 'document' AND r.external_id = CONCAT( e.id, '' )";
		$not   = "NOT EXISTS ( SELECT 1 FROM {$refs} x WHERE x.`system` = 'invoice' AND x.entity = 'document' AND x.external_id = ";
		$sql   = array( "SELECT r.work_item_id AS pid, e.id AS n FROM {$e} e {$own} WHERE e.billing_invoice_id <> '' AND e.billing_invoice_num <> '' AND {$not} e.billing_invoice_id ) ORDER BY e.id DESC LIMIT %d" );
		$i     = self::invoices_table();
		if ( '' !== $i ) {
			$sql[] = "SELECT r.work_item_id AS pid, e.id AS n FROM {$i} i JOIN {$e} e ON e.converted_invoice_id = i.id {$own} WHERE i.status <> 'void' AND i.invoice_number <> '' AND {$not} CONCAT( 'own', i.id ) ) ORDER BY i.id DESC LIMIT %d";
		}
		$l = ZJOB_Billing_Copy::table( 'zana_ledger_invoices' );
		$f = ZJOB_Billing_Copy::table( 'zch_feed' );
		if ( $l && $f ) {
			$sql[] = "SELECT r.work_item_id AS pid, l.invoice_id AS n FROM {$f} f JOIN {$l} l ON l.invoice_id = f.invoice_id JOIN {$e} e ON e.billing_doc_id = f.estimate_id {$own} WHERE f.estimate_id <> '' AND l.vis_state <> 1 AND l.invoice_number <> '' AND {$not} CONCAT( l.invoice_id, '' ) ) ORDER BY l.invoice_id DESC LIMIT %d";
		}
		if ( $l ) {
			$sql[] = "SELECT x.work_item_id AS pid, l.invoice_id AS n FROM {$refs} x JOIN {$l} l ON l.invoice_id = CAST( x.external_id AS UNSIGNED ) WHERE x.`system` = 'invoice' AND x.entity = 'document' AND x.external_version IS NOT NULL AND l.vis_state = 1 ORDER BY l.invoice_id DESC LIMIT %d";
		}
		$out = array();
		foreach ( $sql as $q ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $q, $limit ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the apps' own table names and fixed SQL; the limit is a placeholder.
				$out[ (string) $r['pid'] ] = true;
			}
		}
		return array_slice( array_map( 'strval', array_keys( $out ) ), 0, $limit );
	}

	/**
	 * Somebody who may work on the orders says which invoice they go by. '' when it was kept, else why not.
	 */
	public static function choose( string $project_id, string $number, int $uid ): string {
		$no      = __( 'That project is not available.', 'zorderz' );
		$project = class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $project_id ) : null;
		if ( ! $project || ! class_exists( 'ZJOB_Project_Orders' ) || ! Zjob_Project_Visibility::actor_may_use_project( $uid, $project ) ) {
			return $no;
		}
		if ( ! ZJOB_Project_Orders::sides( $uid, $project ) ) {
			return __( 'Only the people who work on this job\'s orders can choose this.', 'zorderz' );
		}
		self::po_invoice( $project_id ); // both are written on the Project first
		$p   = self::read( array( $project_id ) )[ $project_id ] ?? null;
		$all = $p ? self::numbers( $p['live'] ) : array();
		$k   = self::same( $number );
		if ( '' === $k || ! isset( $all[ $k ] ) ) {
			return __( 'That invoice is not on this job any more. Reload to see what is.', 'zorderz' );
		}
		$ok = false;
		foreach ( $p['live'] as $r ) {
			if ( '' === $r['number'] ) {
				continue;
			}
			$is = self::same( $r['number'] ) === $k;
			if ( ZJOB_Project_Refs::put( $project_id, 'invoice', $r['id'], array( 'confidence' => $is ? 'confirmed' : 'probable', 'number' => $r['number'] ) ) ) {
				$ok = $ok || $is;
			}
		}
		self::flush();
		return $ok ? '' : __( 'That could not be saved. Try again.', 'zorderz' );
	}

	/** POST project_id, number. Signed in, nonce, never the shared device or an account in Privacy View. */
	public static function ajax_choose(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Not available on this account.', 'zorderz' ) ), 403 );
		}
		$why = self::choose( isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '', isset( $_POST['number'] ) ? sanitize_text_field( wp_unslash( $_POST['number'] ) ) : '', $uid );
		if ( '' !== $why ) {
			wp_send_json_error( array( 'message' => $why ), 400 );
		}
		wp_send_json_success( array( 'done' => true ) );
	}
}
