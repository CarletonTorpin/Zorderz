<?php
/**
 * ZEST_Away_New - a new estimate the desk takes over: its number, its document, the document kept like the row, its email,
 * its customer's approval, and the billing system having it at last.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Away_New {

	/* ------------------------------------------------------------------ taking over */

	/**
	 * A row was just saved, and nothing was asked yet: it gets the desk's number, noted before anything leaves, so that a
	 * request that ends here is found and finished (tend()). '' when that could not be noted: then all goes as without this.
	 */
	public static function begin( int $row_id, int $uid ): string {
		$number = self::free_number();
		if ( '' === $number || ! self::keep( $row_id, array( 'kind' => 'new', 'state' => 'saving', 'number' => $number, 'doc_id' => '', 'print_of' => '', 'maybe' => 1, 'rest' => 1, 'tries' => 0, 'note' => '', 'made_by' => $uid ) ) ) {
			self::log( 'estimate row ' . $row_id . ' could not be noted; it goes the usual way.' );
			return '';
		}
		self::number_row( $row_id, $number );
		return $number;
	}

	/** A number of the desk no estimate here has. */
	private static function free_number(): string {
		for ( $i = 0; $i < 5; $i++ ) {
			$n = ZEST_Docs_Gate::new_number( 'estimate' );
			if ( null === ZEST_Access::row_by_number( $n ) ) {
				return $n;
			}
		}
		return '';
	}

	private static function number_row( int $row_id, string $number ): void {
		global $wpdb;
		$wpdb->update( ZEST_DB::estimates_table(), array( 'billing_doc_num' => $number ), array( 'id' => $row_id ) );
	}

	/** The billing system took it itself, and the row says so, or its refusal was told to the person: nothing is left to do here. */
	public static function over( int $row_id ): void {
		$r = self::of( $row_id );
		if ( null !== $r && 'saving' === (string) $r['state'] && 'into' !== (string) $r['kind'] ) {   // (a change that began to wait meanwhile goes on)
			self::keep( $row_id, array( 'state' => 'done' ) );
		}
	}

	/** Everything that follows this save is done: its lead is asked for, its photos are kept. */
	public static function whole( int $row_id ): void {
		self::keep( $row_id, array( 'rest' => 0 ) );
	}

	/** Of what create_estimate() answers: is this a silence, which the desk takes over? A plain "no" is told to the person. */
	public static function may_take( string $code ): bool {
		return in_array( $code, array( 'no_answer', 'unclear' ), true );
	}

	/**
	 * The desk takes this row over: '' when its document is there, else a sentence for the person (the row is saved all the
	 * same, and tend() tries again). $maybe: the billing system may have it already, so the line looks for it first.
	 */
	public static function take( int $row_id, int $uid, bool $maybe ): string {
		$lock = ZEST_Dashboard::hold( $row_id );
		if ( null === $lock ) {
			return self::later_words();   // somebody brings it to the billing system at this moment: one of the two, never both
		}
		try {
			return self::taken( $row_id, $uid, $maybe );
		} finally {
			ZEST_Dashboard::let_go( $lock );
		}
	}

	private static function taken( int $row_id, int $uid, bool $maybe ): string {
		$row = ZEST_Access::row( $row_id );
		if ( null === $row || ZEST_Access::is_pv_test( $row ) || 'void' === (string) $row['status'] || '' !== (string) $row['billing_doc_id'] || 'invoice' === (string) ( $row['doc_type'] ?? '' ) ) {
			return '';
		}
		$rec    = self::of( $row_id );
		$number = (string) $row['billing_doc_num'];
		$mark   = (string) ( $rec['waiting']['mark'] ?? '' );
		if ( ! ZEST_Docs_Gate::is_temp_number( $number ) || 'void' === (string) ( $rec['state'] ?? '' ) ) {   // saved before this was on, or its document was voided
			$mark   = $maybe && ! ZEST_Docs_Gate::is_temp_number( $number ) ? $number : '';
			$number = self::free_number();
			if ( '' === $number ) {
				return self::later_words();
			}
			self::keep( $row_id, array( 'kind' => 'new', 'state' => 'saving', 'number' => $number, 'doc_id' => '', 'made_by' => $uid, 'waiting' => '' !== $mark ? array( 'mark' => $mark ) : null ) );
			self::number_row( $row_id, $number );
			$row['billing_doc_num'] = $number;
		}
		$maybe = $maybe || '' !== $mark;
		$row   = ZEST_Own_Lines::ready( $row );
		$print = self::print_of( $row );
		$r     = ZEST_Desk::make_for_row( $uid, self::paper( $row, array( 'sent' => $maybe ) + ( '' !== $mark ? array( 'mark' => $mark ) : array() ) ) );
		if ( ! $r['ok'] && 'number_taken' === $r['code'] && ! $maybe ) {
			$row['billing_doc_num'] = self::free_number();
			if ( '' !== $row['billing_doc_num'] ) {
				self::number_row( $row_id, $row['billing_doc_num'] );
				$r = ZEST_Desk::make_for_row( $uid, self::paper( $row, array( 'sent' => false ) ) );
			}
		}
		$known = array( 'kind' => self::connected() ? 'new' : 'own', 'number' => (string) $row['billing_doc_num'], 'maybe' => $maybe ? 1 : 0, 'made_by' => $uid );
		if ( ! $r['ok'] ) {
			self::keep( $row_id, $known + array( 'state' => 'saving', 'tries' => (int) ( $rec['tries'] ?? 0 ) + 1, 'note' => substr( $r['code'], 0, 40 ) ) );
			self::log( 'estimate row ' . $row_id . ' has no document yet (' . $r['code'] . '); it is tried again.' );
			self::soon();
			return '' !== $r['message'] ? $r['message'] : self::later_words();
		}
		self::keep( $row_id, $known + array( 'state' => 'waits', 'doc_id' => $r['id'], 'print_of' => $print, 'tries' => 0, 'note' => '' ) );
		self::soon();
		return '';
	}

	/** For the person, when an earlier purchase could not be looked up and one of the price book's rules may give something for it. */
	public static function unread_words(): string {
		return __( 'This customer\'s earlier purchases could not be looked up just now, so nothing was taken off for one. Check that before you send it.', 'zorderz' );
	}

	private static function later_words(): string {
		return __( 'It is saved here. It can be sent in a few minutes: neither the billing system nor the Document desk answers just now, and both are tried again by themselves.', 'zorderz' );
	}

	/* ------------------------------------------------------------------ the row as a document */

	/** An answer about the document of this row was lost: the billing system may have it, as it was then. */
	public static function may_be_there( int $row_id ): void {
		self::keep( $row_id, array( 'maybe' => 1 ) );
	}

	/** What of a row its document holds, in one hash: when it differs, the document lags behind. */
	public static function print_of( array $row ): string {
		$of = array();
		foreach ( array( 'customer_name', 'customer_org', 'customer_email', 'customer_phone', 'customer_street', 'customer_city', 'customer_state', 'customer_zip', 'customer_tax_no', 'billing_cust_id', 'salesperson', 'items_json', 'notes', 'terms', 'reference', 'tax_amount' ) as $k ) {
			$of[] = trim( 'notes' === $k ? self::notes_out( $row ) : (string) ( $row[ $k ] ?? '' ) );
		}
		$of[] = 'void' === (string) ( $row['status'] ?? '' ) ? 'void' : '';
		return substr( hash( 'sha256', implode( "\x1f", $of ) ), 0, 40 );
	}

	/** A row's notes as its customer reads them: without the line "Mark accepted" writes for the team. */
	private static function notes_out( array $row ): string {
		$notes = (string) ( $row['notes'] ?? '' );
		return class_exists( 'ZEST_Accept_Record' ) ? ZEST_Accept_Record::without_line( $notes ) : $notes;
	}

	/** The salesperson a row names: [ user id (0: nobody known), is it nobody's yet ]. */
	private static function seller( array $row ): array {
		$code = trim( (string) ( $row['salesperson'] ?? '' ) );
		if ( '' === $code ) {
			return array( 0, ZEST_Desk::uses_codes() );
		}
		$uid = ZEST_Salesperson::person_for_code( $code );
		return array( $uid > 0 ? $uid : (int) ( ZEST_Salesperson::for_row( $row )['salesperson_uids'][0] ?? 0 ), false );
	}

	/** This row as ZEST_Desk::make_for_row() takes one: exactly what the billing system would have been sent. */
	private static function paper( array $row, array $est ): array {
		$print             = self::print_of( $row );
		$row               = ZEST_Own_Lines::on_paper( $row );
		$items             = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		list( $for, $un )  = self::seller( $row );
		$sent              = ZEST_FreshBooks::as_sent( array(
			'customer'   => ZEST_Dashboard::row_customer( $row ),
			'line_items' => is_array( $items ) ? $items : array(),
			'notes'      => self::notes_out( $row ),
			'terms'      => (string) ( $row['terms'] ?? '' ),
			'reference'  => (string) ( $row['reference'] ?? '' ),
			'seal_hold'  => (string) ( $row['seal_hold'] ?? '' ),
		), array( 'initials' => (string) ( $row['salesperson'] ?? '' ), 'parenthetical' => $for > 0 ? (string) get_user_meta( $for, 'zdz_user_parenthetical', true ) : '', 'user_id' => (int) ( $row['created_by'] ?? 0 ), 'lines_stand' => true ) );
		return $sent + array(
			'number'    => (string) $row['billing_doc_num'],
			'issued'    => substr( (string) ( $row['created_at'] ?? '' ), 0, 10 ),
			'customer'  => self::customer( $row ),
			'reference' => (string) ( $row['reference'] ?? '' ),
			'for'       => $for,
			'client'    => (string) ( $row['billing_cust_id'] ?? '' ),
			'est'       => array( 'row' => (int) $row['id'], 'print' => $print ) + ( $un ? array( 'un' => true ) : array() ) + $est,
		);
	}

	/**
	 * What this customer was invoiced in the last $days, for what an earlier purchase earns them: from the billing system, and
	 * from this site's own copies when it does not answer. $unread: set to true when neither could be read: then nobody knows
	 * whether something is free, and the person is told.
	 */
	public static function invoices_of( string $client, int $days, bool $ask, bool &$unread ): array {
		$unread = false;
		$fb     = $ask ? ZEST_FreshBooks::client() : null;
		$out    = array();
		for ( $page = 1; $fb && $page <= 20; $page++ ) {
			$a = $fb->invoices_answer( array( 'search[customerid]' => $client, 'search[date_min]' => gmdate( 'Y-m-d', time() - $days * 86400 ), 'include[]' => 'lines', 'per_page' => 100, 'page' => $page ), self::ASK_S );
			$r = 200 === $a['code'] ? ( $a['data']['response']['result'] ?? null ) : null;
			if ( ! is_array( $r['invoices'] ?? null ) ) {
				self::silent();
				$out = null;
				break;
			}
			foreach ( $r['invoices'] as $i ) {
				if ( is_array( $i ) && $client === (string) ( $i['customerid'] ?? '' ) ) {
					$out[] = $i;
				}
			}
			if ( (int) ( $r['pages'] ?? 1 ) <= $page ) {
				break;
			}
		}
		if ( $fb && null !== $out ) {
			return $out;
		}
		$own    = self::earlier_invoices( $client, $days );
		$unread = null === $own;
		return (array) $own;
	}

	/**
	 * What this customer was invoiced in the last $days, from this site's own copies, for what an earlier purchase earns them:
	 * null where the copies are not here or could not be read.
	 */
	private static function earlier_invoices( string $client, int $days ): ?array {
		global $wpdb;
		$t = $wpdb->prefix . 'zana_ledger_invoices';
		if ( '' === $client || ! class_exists( ZEST_Desk_Old::$bridge ) || $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
			return null;
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT invoice_id FROM {$t} WHERE customer_id = %s AND inv_date >= %s AND vis_state <> 1 ORDER BY inv_date DESC LIMIT 50", $client, gmdate( 'Y-m-d', time() - $days * 86400 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name
		$got = $ids ? call_user_func( array( ZEST_Desk_Old::$bridge, 'copies' ), array_map( 'strval', $ids ) ) : array();
		return ! is_array( $got ) || '' !== (string) $wpdb->last_error ? null : array_values( array_filter( $got, static function ( $i ) use ( $client ) {
			return is_array( $i ) && empty( $i['_bad'] ) && 1 !== (int) ( $i['_vis'] ?? 0 ) && $client === (string) ( $i['customerid'] ?? '' );
		} ) );
	}

	private static function customer( array $row ): array {
		$out = array( 'company' => (string) ( $row['customer_org'] ?? '' ) );
		foreach ( array( 'name', 'email', 'phone', 'street', 'city', 'state', 'zip', 'tax_no' ) as $k ) {
			$out[ $k ] = (string) ( $row[ 'customer_' . $k ] ?? '' );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the document follows the row */

	/** Is the document of this row, which stands for it, the row as it is now? */
	public static function is_fresh( array $row, array $rec ): bool {
		return ( 'into' === (string) $rec['kind'] && isset( $rec['waiting']['doc'] ) ? self::change_print( $row, $rec['waiting'] ) : self::print_of( $row ) ) === (string) $rec['print_of'];
	}

	/**
	 * The document brought up to the row, when it lags behind. true: it is the row as it is now. false: not yet (the store is
	 * silent, or the document can't be changed just now: it is on its way, or its customer approved it).
	 */
	public static function follow( int $row_id, int $uid = 0 ): bool {
		unset( self::$kept[ $row_id ] );
		$row = ZEST_Access::row( $row_id );
		$rec = null !== $row ? self::of( $row_id ) : null;
		if ( null !== $rec && 'into' === (string) $rec['kind'] && in_array( (string) $rec['state'], array( 'waits', 'saving' ), true ) && isset( $rec['waiting']['doc'] ) ) {
			return self::follow_change( $row, $rec, $uid );
		}
		$rec = null !== $row ? self::stands_for( $row ) : null;
		if ( null === $rec ) {
			return false;
		}
		$row = ZEST_Own_Lines::as_on_paper( $row );
		if ( self::is_fresh( $row, $rec ) ) {
			return true;
		}
		if ( 'void' === (string) $row['status'] ) {
			return self::void_doc( $row_id, $rec, $uid > 0 ? $uid : (int) $rec['made_by'] );
		}
		$print = self::print_of( $row );
		$est   = array( 'sent' => (bool) (int) $rec['maybe'] ) + ( isset( $rec['waiting']['mark'] ) ? array( 'mark' => (string) $rec['waiting']['mark'] ) : array() );
		$r     = ZEST_Desk::update_for_row( $uid > 0 ? $uid : (int) $rec['made_by'], (string) $rec['doc_id'], self::paper( $row, $est ) );
		if ( $r['ok'] ) {
			return self::keep( $row_id, array( 'print_of' => $print, 'note' => '' ) );
		}
		self::keep( $row_id, array( 'note' => substr( $r['code'], 0, 40 ) ) + ( 'void' === $r['code'] ? array( 'state' => 'void' ) : array() ) );
		return false;
	}

	/**
	 * An estimate whose answer was lost was taken off the lists. Has the billing system got it? Then the row learns its number,
	 * as one that was made there and taken off the lists on any day. false: it does not say.
	 */
	private static function settled( int $row_id, array $rec ): bool {
		$side = self::answers() ? self::side() : null;
		if ( null === $side ) {
			return false;
		}
		$f = array( 'state' => 'none' );
		foreach ( array_filter( array( (string) $rec['number'], (string) ( $rec['waiting']['mark'] ?? '' ) ), 'strlen' ) as $number ) {
			if ( 'none' === $f['state'] ) {
				$f = $side->with_timeout( self::ASK_S, static function ( $b ) use ( $number ) {
					return $b->find_by_po( 'estimate', $number );
				} );
			}
		}
		if ( 'found' === $f['state'] ) {
			global $wpdb;
			return false !== $wpdb->update( ZEST_DB::estimates_table(), array( 'billing_doc_id' => (string) $f['doc']['id'], 'billing_doc_num' => (string) $f['doc']['number'], 'billing_cust_id' => (string) $f['doc']['client_id'] ), array( 'id' => $row_id, 'billing_doc_id' => '' ) )
				&& self::keep( $row_id, array( 'billing_id' => substr( (string) $f['doc']['id'], 0, 50 ), 'maybe' => 0 ) );
		}
		return 'none' === $f['state'];
	}

	/** A row was taken off the lists: its document is void, and goes nowhere. */
	private static function void_doc( int $row_id, array $rec, int $by ): bool {
		if ( 'into' !== (string) $rec['kind'] && (int) $rec['maybe'] > 0 && ! self::settled( $row_id, $rec ) ) {
			return false;   // the billing system may have it: found out first, at the next round
		}
		$v = ZEST_Docs_Gate::call( 'doc.void', array( 'id' => (string) $rec['doc_id'], 'by' => $by ) );
		if ( empty( $v['ok'] ) && ! in_array( (string) ( $v['error'] ?? '' ), array( 'void', 'not_found' ), true ) ) {
			return false;
		}
		return self::keep( $row_id, array( 'state' => 'void' ) );
	}

	/**
	 * Must this document of the desk be held back: it stands for an estimate that was changed since? Then its customer cannot
	 * approve it and the line does not take it, until it is brought up to date. $row, $body: as the store has it.
	 * $line: asked by the line. One that was in "Check by hand" may be in the billing system already, and the store lets nobody
	 * change it any more: it goes as it is, and the change follows it there (landed()). Not one that was taken off the lists
	 * since, unless the billing system has it.
	 */
	public static function holds_back( array $row, array $body, bool $line = false ): bool {
		$row_id = (int) ( $body['est']['row'] ?? 0 );
		if ( $row_id <= 0 || '' !== (string) ( $row['approved_at'] ?? '' ) ) {
			return false;
		}
		$est = ZEST_Access::row( $row_id );
		$rec = null !== $est ? self::of( $row_id ) : null;
		if ( null === $rec ) {
			return null !== $est && self::$unread;
		}
		if ( (string) $rec['doc_id'] !== (string) ( $row['id'] ?? '' ) ) {
			return true;   // a later document of the same estimate took its place
		}
		if ( 'waits' !== (string) $rec['state'] ) {
			return 'done' === (string) $rec['state'] && self::lines_moved( $est, $body );
		}
		if ( self::is_fresh( $est, $rec ) || ( $line && ! empty( $row['fb_checked'] ) && ( 'void' !== (string) $est['status'] || '' !== (string) $est['billing_doc_id'] ) ) ) {
			return false;
		}
		self::soon();
		return true;
	}

	/** A document that is held back (holds_back()): for good, because a later one of the same estimate took its place, or its estimate is in the billing system and was changed there or here since? */
	public static function is_older( array $row, array $body ): bool {
		$rec = self::of( (int) ( $body['est']['row'] ?? 0 ) );
		return null !== $rec && ( (string) $rec['doc_id'] !== (string) ( $row['id'] ?? '' ) || 'waits' !== (string) $rec['state'] );
	}

	/** Do the lines of this estimate read differently now from the document its customer has? */
	private static function lines_moved( array $row, array $body ): bool {
		$had = array_map( static function ( $l ) {
			return self::wire( array( 'name' => $l['name'] ?? '', 'description' => $l['description'] ?? '', 'quantity' => $l['qty'] ?? 1, 'unit_price' => number_format( (int) ( $l['rate_cents'] ?? 0 ) / 100, 2, '.', '' ) ), 'USD' );
		}, array_values( array_filter( (array) ( $body['lines'] ?? array() ), 'is_array' ) ) );
		$now = array_map( static function ( $l ) {
			return self::wire( $l, 'USD' );
		}, self::paper( $row, array() )['lines'] );
		return self::lines_print( array( 'lines' => $had ), false ) !== self::lines_print( array( 'lines' => $now ), false );
	}

	/* ------------------------------------------------------------------ sending it, and its customer's yes */

	/** Can the desk email this estimate for this person: a document stands for it already, or one can be made now? */
	public static function can_email( array $row, int $uid ): bool {
		return '' === (string) ( $row['billing_doc_id'] ?? '' ) && 'invoice' !== (string) ( $row['doc_type'] ?? '' )
			&& ( null !== self::stands_for( $row ) || self::active( $uid, (string) ( $row['customer_name'] ?? '' ), (string) ( $row['customer_org'] ?? '' ) ) );
	}

	/** The estimate emailed to its customer from the desk: { ok, error }. The caller has asked everything an estimate is asked before it is sent. */
	public static function email( array $row, int $uid ): array {
		if ( null === self::stands_for( $row ) ) {   // saved before this was on, or while the desk did not answer either
			$said = self::take( (int) $row['id'], $uid, self::connected() );
			if ( '' !== $said ) {
				return array( 'ok' => false, 'error' => $said );
			}
		}
		$rec = self::follow( (int) $row['id'], $uid ) ? self::stands_for( $row ) : null;
		if ( null === $rec ) {
			$rec = self::of( (int) $row['id'] );
			return array( 'ok' => false, 'error' => 'approved' === (string) ( $rec['note'] ?? '' )
				? __( 'The customer approved this estimate as it was sent before, so the changed one was not sent.', 'zorderz' )
				: __( 'This estimate could not be brought up to date just now, so nothing was sent. Try again in a minute.', 'zorderz' ) );
		}
		$r = ZEST_Desk::email_for_row( (string) $rec['doc_id'], (string) ( $row['customer_email'] ?? '' ) );
		return array( 'ok' => $r['ok'], 'error' => $r['message'] );
	}

	/** Its customer pressed Approve on the page: the row learns it in the background, never in the customer's own request. */
	public static function approved_soon( array $body ): void {
		$row_id = (int) ( $body['est']['row'] ?? 0 );
		if ( $row_id > 0 && ! wp_next_scheduled( self::ACCEPTED, array( $row_id ) ) ) {
			wp_schedule_single_event( time() + 10, self::ACCEPTED, array( $row_id ) );
		}
	}

	/** The row of an estimate its customer approved on the page: accepted, as any other. The billing system is told later, by the line. */
	public static function accepted( $row_id ): void {
		$row = ZEST_Access::row( (int) $row_id );
		$rec = null !== $row ? self::of( (int) $row_id ) : null;
		if ( null === $rec || '' === (string) $rec['doc_id'] || ! empty( $row['accepted_at'] ) ) {
			return;
		}
		$d = ZEST_Desk::row_document( (string) $rec['doc_id'] );
		if ( ! $d['ok'] ) {
			if ( 'not_found' !== $d['code'] ) {
				wp_schedule_single_event( time() + 300, self::ACCEPTED, array( (int) $row_id ) );
			}
			return;
		}
		if ( '' !== (string) ( $d['doc']['approved_at'] ?? '' ) && ZEST_Accept_Watch::stamp( $row, 'desk' ) ) {
			self::log( 'estimate row ' . (int) $row_id . ' was approved by its customer.' );
		}
	}

	/* ------------------------------------------------------------------ the billing system has it */

	/**
	 * The line brought a document that stands for a row to the billing system: the row gets its ids and its number. null: this
	 * document stands for no row that is here. false: that could not be noted now (it is tried again).
	 */
	public static function landed( string $doc_id, array $body, string $fid, string $fno, string $client_id ): ?bool {
		$row_id = (int) ( $body['est']['row'] ?? 0 );
		$row    = $row_id > 0 ? ZEST_Access::row( $row_id ) : null;
		if ( null === $row ) {
			return null;
		}
		global $wpdb;
		$had = (string) $row['billing_doc_id'];
		if ( is_array( $body['est']['into'] ?? null ) ) {
			unset( self::$kept[ $row_id ] );
			$rec = self::of( $row_id );
			return null === $rec ? ! self::$unread : ( (string) $rec['doc_id'] !== $doc_id || ! isset( $rec['waiting']['doc'] ) || self::change_landed( $row, $rec, $body ) );
		}
		if ( '' !== $had && $had !== $fid ) {
			self::log( 'estimate row ' . $row_id . ' is estimate ' . $had . ' in the billing system already; ' . $fid . ' was made there from the desk as well.' );
			self::keep( $row_id, array( 'state' => 'done', 'note' => 'two' ) );
			return true;
		}
		$there = null;
		if ( '' === $had && (int) ( self::of( $row_id )['maybe'] ?? 0 ) > 0 ) {   // an earlier answer was lost: what is there may be what was sent then, and the estimate was changed since
			$there = ZEST_Billing_Doc::fetch_there( 'estimate', $fid, '', self::ASK_S, true )['doc'];
			if ( ! is_array( $there ) ) {
				return false;
			}
			$there = self::same_lines( $there, self::as_sent( $body, $there ) ) ? null : $there;
		}
		$set = array( 'billing_doc_id' => $fid, 'billing_doc_num' => '' !== $fno ? $fno : $fid, 'billing_cust_id' => '' !== $client_id ? $client_id : (string) $row['billing_cust_id'] );
		$rec = '' !== $had ? self::stands_for( $row ) : null;
		if ( '' === $had || ( null !== $rec && 'into' !== (string) $rec['kind'] && $doc_id === (string) $rec['doc_id'] ) ) {   // (the second: a run that ended after the row learned its number, and before this was noted)
			$fp = '' !== (string) ( $row['approved_fp'] ?? '' ) && class_exists( 'ZEST_Approve' ) ? ZEST_Approve::approval_fp( ZEST_Deposit_Check::doc_for( $row, false )[0] ) : '';
			if ( false === $wpdb->update( ZEST_DB::estimates_table(), $set, array( 'id' => $row_id ) ) ) {
				return false;
			}
			$approved = '' !== $fp && hash_equals( (string) $row['approved_fp'], $fp );
			if ( null !== $there || (string) ( $body['est']['print'] ?? '' ) !== self::print_of( $row ) ) {
				self::changed_on_the_way( array_merge( $row, $set ), $body, $approved, $there );
			} else {
				self::keep( $row_id, array(
					'state'      => 'done',
					'billing_id' => substr( $fid, 0, 50 ),
					'maybe'      => 0,
					// approved here as it was sent there: the approval goes over to the billing system's own copy (rebind())
					'note'       => $approved ? 'rebind' : '',
					'waiting'    => $approved ? array( 'fp' => $fp ) : null,
				) );
			}
			if ( class_exists( 'ZEST_Last_Word' ) ) {
				ZEST_Last_Word::heard( array( $fid => array( 'amount' => null ) ), time(), 0 );   // it is there since now, whenever it was made; its price is this row's
			}
			if ( class_exists( 'ZEST_Desk_Lead' ) ) {
				ZEST_Desk_Lead::row_numbered( $row_id, $fid, (string) $set['billing_doc_num'] );
			}
			if ( ZEST_Later::any() ) {
				self::soon();   // what was said of it while it was on its way
			}
			self::log( 'estimate row ' . $row_id . ' (' . (string) $row['billing_doc_num'] . ') is estimate ' . $fid . ' in the billing system.' );
		}
		return true;
	}

	/**
	 * What was approved in Estimates before the billing system had the estimate stays approved: bound to its copy there, once
	 * that reads as what was sent. One that reads differently is approved again by a person, as after any change.
	 */
	private static function rebind( array $rec ): void {
		$row = ZEST_Access::row( (int) $rec['row_id'] );
		$fp  = (string) ( $rec['waiting']['fp'] ?? '' );
		if ( null === $row || '' === $fp || ! hash_equals( $fp, (string) $row['approved_fp'] ) ) {
			self::keep( (int) $rec['row_id'], array( 'note' => '' ) );
			return;
		}
		$pend = get_option( 'zest_desk_ref_pending', array() );
		if ( is_array( $pend ) && isset( $pend[ (string) $rec['doc_id'] ] ) ) {
			return;   // its reference is not in the field yet, and an approval covers it
		}
		$doc = ZEST_Billing_Doc::read( 'estimate', (string) $row['billing_doc_id'] );
		if ( ! is_array( $doc ) ) {
			return;
		}
		$ours  = ZEST_Line_Edits::total( ZEST_Line_Edits::lines_from_doc( ZEST_Deposit_Check::doc_for( $row, false )[0] ) );
		$there = ZEST_Line_Edits::total( ZEST_Line_Edits::lines_from_doc( $doc ) );
		if ( abs( $ours - $there ) < 0.005 && count( (array) $doc['lines'] ) === count( (array) json_decode( (string) $row['items_json'], true ) ) ) {
			global $wpdb;
			$wpdb->update( ZEST_DB::estimates_table(), array( 'approved_fp' => ZEST_Approve::approval_fp( $doc ) ), array( 'id' => (int) $row['id'], 'approved_fp' => $fp ) );
		}
		self::keep( (int) $rec['row_id'], array( 'note' => '' ) );
	}
}
