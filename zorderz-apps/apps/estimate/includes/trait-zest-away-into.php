<?php
/**
 * ZEST_Away_Into - an estimate the billing system has is read, changed, priced and sent while it does not answer.
 *
 * ZEST_Billing_Doc asks here first (stands_in()), so every road to an estimate stays the one it was:
 *
 *   read( id )            a change of it waits here ......... the estimate as changed: nobody ever reads, approves or sends
 *                                                             an older one, whether the billing system answers or not
 *                         the billing system answers ........ its own; what it says is kept (`there`)
 *                         it does not ....................... the copy: what it last said, else what this app's row holds
 *   put( id, fields )     the same three: added to the change that waits; written there; or a change begins to wait
 *   email( id, to )       the same three, the last two from the desk
 *
 * One change waits for one estimate, and a second goes into it. `waiting` = { was: the estimate as it was when the change
 * began, doc: as it is to be, by }, both in the billing system's own shape. The desk's document holds the whole estimate
 * under the estimate's own number, so its customer reads, opens and approves it like any other.
 *
 * GOING IN (put_in(), asked by the desk's line). The estimate there is read first. It says what ours says already: done (an
 * answer was lost). It reads as it did when the change began: ours goes in, the same estimate, the same number; notes are
 * put together line by line, so what somebody wrote there stays, and the terms and the reference go only when they were
 * changed here. Anything else is an administrator's to decide: accepted, invoiced or archived since (into_closed), deleted
 * (into_gone), changed or sent from there since (into_changed), priced there while ours comes to nothing (into_zero).
 * "Send again" on into_changed puts ours in its place, as long as it still reads as it did when that was asked.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Away_Into {

	/** What was last read of each estimate in this request: billing id => the document. */
	private static $seen = array();

	/* ------------------------------------------------------------------ which estimate */

	/** Is there anything to ask here at all? While it is off, nobody practises and nothing waits: no, at the cost of nothing. */
	private static function in_play( int $uid ): bool {
		return self::on() || (bool) get_option( self::OPEN ) || self::practises( $uid ) > 0;
	}

	/** This app's row of an estimate of the billing system (the newest that is no test), or null. */
	private static function row_of_bill( string $id ): ?array {
		global $wpdb;
		$t   = ZEST_DB::estimates_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE billing_doc_id = %s AND doc_type = 'estimate'" . ZEST_Access::real_sql() . ' ORDER BY id DESC LIMIT 1', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()); real_sql() one of two fixed texts
		return is_array( $row ) ? $row : null;
	}

	/** The change of this estimate that waits: its record; null when none does; false when that could not be read. */
	public static function change_of( string $id ) {
		$row = '' !== $id ? self::row_of_bill( $id ) : null;
		if ( null === $row ) {
			return null;
		}
		$r = self::of( (int) $row['id'] );
		if ( null === $r ) {
			return self::$unread ? false : null;
		}
		return 'into' === (string) $r['kind'] && in_array( (string) $r['state'], array( 'waits', 'saving' ), true ) && is_array( $r['waiting']['doc'] ?? null ) ? $r : null;
	}

	/** Does a change of this estimate wait here? (false also when nothing is in play.) */
	public static function changed_here( string $id ): bool {
		return self::in_play( (int) get_current_user_id() ) && is_array( self::change_of( $id ) );
	}

	/** Is this estimate read, written and emailed through here rather than straight in the billing system? */
	public static function stands_in( string $id ): bool {
		$uid = (int) get_current_user_id();
		if ( '' === $id || ! self::in_play( $uid ) ) {
			return false;
		}
		$row = self::row_of_bill( $id );
		return null !== $row && ( null !== self::change_of( $id ) || self::active( $uid, (string) $row['customer_name'], (string) $row['customer_org'] ) );
	}

	/* ------------------------------------------------------------------ reading */

	/** The estimate in the billing system's own shape; `_away` says which it is: waits (changed here), copy (not read just now). null: as ZEST_Billing_Doc::read(). */
	public static function read( string $id ): ?array {
		$r = self::change_of( $id );
		if ( false === $r ) {
			return null;   // whether a change waits is not known: an older version is never shown for the newest
		}
		if ( is_array( $r ) ) {
			return self::seen( $id, array( '_away' => 'waits' ) + $r['waiting']['doc'] );
		}
		if ( ! self::is_silent( (int) get_current_user_id() ) ) {
			$asked = time();
			$got   = ZEST_Billing_Doc::fetch_there( 'estimate', $id, '', self::ASK_S, true );
			if ( ! in_array( $got['why'], array( 'down', 'signin' ), true ) ) {
				self::heard();
				if ( is_array( $got['doc'] ) ) {
					self::keep_there( $id, $got['doc'] );
					if ( class_exists( 'ZEST_Last_Word' ) ) {
						ZEST_Last_Word::seen( $got['doc'], $asked );
					}
				}
				return self::seen( $id, $got['doc'] );
			}
			self::silent();
		}
		$copy = self::copy( $id );
		return self::seen( $id, null !== $copy ? array( '_away' => 'copy' ) + $copy : null );
	}

	private static function seen( string $id, ?array $doc ): ?array {
		self::$seen[ $id ] = $doc;
		return $doc;
	}

	/** What the billing system just said of an estimate, kept for the day it says nothing. Written only when it says something new. */
	private static function keep_there( string $id, array $doc ): void {
		$row = self::row_of_bill( $id );
		if ( null === $row || ! is_array( $doc['lines'] ?? null ) ) {
			return;
		}
		unset( $doc['audit_logs'], $doc['auditlogs'], $doc['comments'] );
		$had = self::of( (int) $row['id'] );
		if ( null === $had || wp_json_encode( $had['there'] ) !== wp_json_encode( json_decode( (string) wp_json_encode( $doc ), true ) ) ) {
			self::keep( (int) $row['id'], array( 'billing_id' => substr( $id, 0, 50 ), 'there' => $doc, 'there_at' => self::now() ) );
		}
	}

	/** zest_billing_saved: it took a change of this app's. What was kept of the estimate before is no copy of it any more, also while this is off. */
	public static function written( $kind, $id, $doc ): void {
		global $wpdb;
		if ( 'estimate' !== $kind || '' === (string) $id ) {
			return;
		}
		$had = $wpdb->suppress_errors( true );   // on a site whose tables are a step behind there is nothing to forget
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET there = NULL, there_at = NULL WHERE billing_id = %s AND there IS NOT NULL', (string) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		$wpdb->suppress_errors( $had );
		self::$kept = array();
	}

	/**
	 * The copy of an estimate that is still open and that nobody is known to have changed since: what the billing system last
	 * said, else what this app's row would say there. null: there is none to rely on (no row, accepted, invoiced, declined,
	 * deleted or archived, a later price heard since, or a discount the desk cannot show).
	 */
	private static function copy( string $id ): ?array {
		$row = self::row_of_bill( $id );
		$uid = (int) get_current_user_id();
		$old = null !== $row && $uid > 0 ? ZEST_Desk_Old::doc( $uid, 'estimate', $id ) : null;
		if ( null === $old || empty( $old['open'] ) || ( ! empty( $old['stale'] ) && 'itself' !== ( $old['stale_by'] ?? '' ) ) || ! empty( $old['adjusted'] ) ) {   // its own later word is weighed below, with the lines that go with it
			return null;
		}
		$last = class_exists( 'ZEST_Last_Word' ) ? ZEST_Last_Word::look( array( $row ) )[ (int) $row['id'] ] : array( 'why' => '', 'total' => null );
		if ( '' !== $last['why'] ) {
			return null;
		}
		$rec = self::of( (int) $row['id'] );
		$own = self::from_row( $row, $id );
		$all = array( $own );
		if ( null !== $rec && is_array( $rec['there'] ) ) {
			$read = abs( self::worth( $rec['there'] ) - self::worth( $own ) ) >= 0.01 && class_exists( 'ZEST_Book' ) ? (string) ( ZEST_Book::says( array( $id ) )[ $id ]['at'] ?? '' ) : '';
			if ( $read <= (string) $rec['there_at'] ) {   // else the assistant's ledger has read it since, and says what the row says
				array_unshift( $all, $rec['there'] );
			}
		}
		foreach ( $all as $doc ) {
			if ( null === $last['total'] || abs( self::worth( $doc ) - $last['total'] ) < 0.01 ) {
				$doc['status'] = max( (int) ( $doc['status'] ?? 1 ), $own['status'] );   // emailed from here since it was read: nobody sent it there
				return self::usable( $doc ) ? $doc : null;
			}
		}
		return null;   // it comes to something else by now, and nobody here has seen its lines
	}

	/** What a document comes to, as it says it. */
	private static function worth( array $doc ): float {
		$a = is_array( $doc['amount'] ?? null ) ? ( $doc['amount']['amount'] ?? 0 ) : ( $doc['amount'] ?? 0 );
		return is_numeric( $a ) ? round( (float) $a, 2 ) : 0.0;
	}

	/** Can the desk stand in for this one: open, with lines, and nothing apart from its lines and their taxes? */
	private static function usable( array $doc ): bool {
		$off = $doc['discount_value'] ?? 0;
		return is_array( $doc['lines'] ?? null ) && 0 === (int) ( $doc['vis_state'] ?? 0 ) && ! ZEST_FreshBooks::reads_accepted( $doc ) && ! ZEST_Billing_Doc::is_invoiced( $doc )
			&& ( ! is_numeric( $off ) || 0.0 === (float) $off );
	}

	/** This app's row as the billing system would say it. */
	private static function from_row( array $row, string $id ): array {
		$p     = self::paper( $row, array() );
		$name  = (array) preg_split( '/\s+/u', trim( (string) $row['customer_name'] ), 2 );
		$code  = strtoupper( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) : 'USD' );
		$lines = array_map( static function ( $l ) use ( $code ) {
			return self::wire( $l, $code );
		}, $p['lines'] );
		$doc   = array(
			'id'              => $id,
			'estimate_number' => (string) $row['billing_doc_num'],
			'customerid'      => (string) $row['billing_cust_id'],
			'create_date'     => substr( (string) $row['created_at'], 0, 10 ),
			'status'          => max( 1, (int) $row['billing_status'], '' !== (string) $row['sent_at'] ? 2 : 1 ),
			'vis_state'       => 0,
			'currency_code'   => $code,
			'lines'           => $lines,
			'notes'           => $p['notes'],
			'terms'           => $p['terms'],
			'po_number'       => (string) $row['reference'],
			'fname'           => (string) ( $name[0] ?? '' ),
			'lname'           => (string) ( $name[1] ?? '' ),
			'organization'    => (string) $row['customer_org'],
			'street'          => (string) $row['customer_street'],
			'city'            => (string) $row['customer_city'],
			'province'        => (string) $row['customer_state'],
			'code'            => (string) $row['customer_zip'],
			'_row'            => true,   // read from the row: which taxes stand on its lines there is not known
		);
		return self::summed( $doc );
	}

	/** A line of ours in the billing system's shape. */
	private static function wire( array $l, string $code ): array {
		return array( 'type' => 0, 'name' => (string) $l['name'], 'description' => (string) $l['description'], 'qty' => (string) $l['quantity'], 'unit_cost' => array( 'amount' => (string) $l['unit_price'], 'code' => $code ) ) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::wire( $l ) : array() );
	}

	/** A line of the billing system's as the desk takes one. */
	private static function unwire( array $l ): array {
		$n   = ZEST_Line_Edits::lines_from_doc( array( 'lines' => array( $l ) ) )[0];
		$tax = array();
		foreach ( array( 1, 2 ) as $k ) {
			if ( '' !== trim( (string) ( $l[ 'taxName' . $k ] ?? '' ) ) && is_numeric( $l[ 'taxAmount' . $k ] ?? null ) && (float) $l[ 'taxAmount' . $k ] > 0 ) {
				$tax[] = array( trim( (string) $l[ 'taxName' . $k ] ), (float) $l[ 'taxAmount' . $k ] );
			}
		}
		return array( 'name' => $n['name'], 'description' => $n['description'], 'quantity' => (string) ( 0 + $n['qty'] ), 'unit_price' => number_format( (float) $n['rate'], 2, '.', '' ) ) + ( $tax ? array( 'tax' => $tax ) : array() );
	}

	/** The document with its total worked out from its lines and their taxes. */
	private static function summed( array $doc ): array {
		$lines         = array_map( array( __CLASS__, 'unwire' ), array_values( array_filter( (array) $doc['lines'], 'is_array' ) ) );
		$sum           = ZEST_Line_Edits::total( ZEST_Line_Edits::lines_from_doc( $doc ) ) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::added( $lines ) / 100 : 0 );
		$doc['amount'] = array( 'amount' => number_format( $sum, 2, '.', '' ), 'code' => (string) ( $doc['amount']['code'] ?? ( $doc['currency_code'] ?? 'USD' ) ) );
		return $doc;
	}

	/* ------------------------------------------------------------------ writing */

	/**
	 * Write these fields of an estimate, as ZEST_Billing_Doc::put(): { ok, doc, error }. The words were cut of gate codes by
	 * the caller. A plain refusal is told as ever; what the billing system did not take, or did not plainly answer, waits here.
	 */
	public static function put( string $id, array $fields, string $create_date = '' ): array {
		$r = self::change_of( $id );
		if ( is_array( $r ) ) {
			return self::change( $r, $id, $fields );
		}
		$no = array( 'ok' => false, 'doc' => null, 'error' => __( 'The billing system did not take the change just now. Try again in a minute.', 'zorderz' ) );
		if ( false === $r ) {
			return $no;
		}
		if ( ! self::is_silent( (int) get_current_user_id() ) ) {
			$silence = false;
			$put     = ZEST_Billing_Doc::put_there( 'estimate', $id, $fields, $create_date, self::ASK_S, $silence );
			if ( $put['ok'] || ! $silence ) {
				self::heard();
				return $put;
			}
			self::silent();
		}
		$was = self::$seen[ $id ] ?? self::copy( $id );
		$row = self::row_of_bill( $id );
		if ( null === $row || ! is_array( $was ) || ! self::usable( $was ) ) {
			return $no;
		}
		if ( array( 'po_number' ) === array_keys( array_diff_key( $fields, array( 'create_date' => 1 ) ) ) && ! isset( self::$seen[ $id ] ) ) {   // the reference of a new estimate, right after it was made
			if ( '' === trim( (string) $fields['po_number'] ) ) {
				return $no;   // it has none: the number it was made under does no harm there
			}
			$was['po_number'] = (string) ( self::of( (int) $row['id'] )['number'] ?? '' );
		}
		unset( $was['_away'] );
		return self::change( array( 'row_id' => (int) $row['id'], 'state' => '', 'waiting' => array( 'was' => $was, 'doc' => $was ) ), $id, $fields );
	}

	/** These fields go into the change that waits, or begin one. */
	private static function change( array $r, string $id, array $fields ): array {
		$uid  = (int) get_current_user_id();
		$doc  = $r['waiting']['doc'];
		$code = (string) ( $doc['currency_code'] ?? ( $doc['amount']['code'] ?? 'USD' ) );
		foreach ( array( 'notes', 'terms', 'po_number' ) as $k ) {
			if ( isset( $fields[ $k ] ) ) {
				$doc[ $k ] = (string) $fields[ $k ];
			}
		}
		if ( isset( $fields['lines'] ) ) {
			$doc['lines'] = array_map( static function ( $l ) use ( $code ) {
				$l['unit_cost'] = array_merge( array( 'code' => $code ), is_array( $l['unit_cost'] ?? null ) ? $l['unit_cost'] : array() );
				return $l;
			}, array_values( array_filter( (array) $fields['lines'], 'is_array' ) ) );
		}
		$doc = self::summed( $doc );
		$new = 'waits' !== (string) $r['state'] && 'saving' !== (string) $r['state'];
		if ( $new && self::same( $doc, $r['waiting']['was'] ) ) {
			return array( 'ok' => true, 'doc' => $doc, 'error' => '' );   // nothing was changed
		}
		$waiting = array( 'was' => $r['waiting']['was'], 'doc' => $doc );
		if ( ! ( $new ? self::begin_change( (int) $r['row_id'], $id, $waiting, $uid ) : self::keep( (int) $r['row_id'], array( 'waiting' => $waiting ) ) ) ) {
			return array( 'ok' => false, 'doc' => null, 'error' => __( 'The change could not be kept just now, so nothing was changed. Try again in a minute.', 'zorderz' ) );
		}
		self::log( 'a change of estimate ' . $id . ' (row ' . (int) $r['row_id'] . ') ' . ( $new ? 'waits here.' : 'went into the one that waits.' ) );
		self::follow( (int) $r['row_id'], $uid );
		self::soon();
		return array( 'ok' => true, 'doc' => $doc, 'error' => '' );
	}

	private static function begin_change( int $row_id, string $id, array $waiting, int $uid ): bool {
		return self::keep( $row_id, array( 'waiting' => $waiting, 'kind' => 'into', 'state' => 'saving', 'began_at' => self::now(), 'billing_id' => substr( $id, 0, 50 ), 'number' => self::free_number(), 'doc_id' => '', 'print_of' => '', 'maybe' => 0, 'tries' => 0, 'note' => '', 'made_by' => $uid ) );
	}

	/* ------------------------------------------------------------------ its document on the desk */

	/** What of a change its document holds, in one hash. */
	private static function change_print( array $row, array $waiting ): string {
		$d = $waiting['doc'];
		return substr( hash( 'sha256', (string) wp_json_encode( array( self::lines_print( $d ), (string) ( $d['notes'] ?? '' ), (string) ( $d['terms'] ?? '' ), (string) ( $d['po_number'] ?? '' ), self::customer( $row ), (string) $row['salesperson'], 'void' === (string) $row['status'] ) ) ), 0, 40 );
	}

	/** The change as ZEST_Desk::make_for_row() takes one: the whole estimate, under its own number. */
	private static function change_paper( array $row, array $rec ): array {
		$d                = $rec['waiting']['doc'];
		list( $for, $un ) = self::seller( $row );
		return array(
			'number'    => (string) $rec['number'],
			'issued'    => (string) ( $d['create_date'] ?? '' ),
			'customer'  => self::customer( $row ),
			'lines'     => array_map( array( __CLASS__, 'unwire' ), $d['lines'] ),
			'notes'     => (string) ( $d['notes'] ?? '' ),
			'terms'     => (string) ( $d['terms'] ?? '' ),
			'reference' => (string) ( $d['po_number'] ?? '' ),
			'for'       => $for,
			'client'    => (string) ( $d['customerid'] ?? '' ),
			'est'       => array( 'row' => (int) $row['id'], 'print' => self::change_print( $row, $rec['waiting'] ), 'into' => array( 'id' => (string) $rec['billing_id'], 'num' => (string) $row['billing_doc_num'] ) ) + ( $un ? array( 'un' => true ) : array() ),
		);
	}

	/** The document of a change that waits, made or brought up to date. true: it is the change as it is now. */
	private static function follow_change( array $row, array $rec, int $uid ): bool {
		$row_id = (int) $row['id'];
		if ( '' !== (string) $rec['doc_id'] && self::is_fresh( $row, $rec ) ) {
			return true;
		}
		$by = $uid > 0 ? $uid : (int) $rec['made_by'];
		if ( 'void' === (string) $row['status'] ) {
			return '' === (string) $rec['doc_id'] ? self::keep( $row_id, array( 'state' => 'void', 'note' => '' ) ) : self::void_doc( $row_id, $rec, $by );
		}
		if ( '' === (string) $rec['number'] ) {
			$rec['number'] = self::free_number();
		}
		$r = '' === (string) $rec['doc_id'] ? ZEST_Desk::make_for_row( (int) $rec['made_by'], self::change_paper( $row, $rec ) ) : ZEST_Desk::update_for_row( $by, (string) $rec['doc_id'], self::change_paper( $row, $rec ) );
		if ( ! $r['ok'] ) {
			$fresh = 'number_taken' === $r['code'] || 'void' === $r['code'];
			self::keep( $row_id, array( 'note' => substr( $r['code'], 0, 40 ), 'tries' => (int) $rec['tries'] + 1 ) + ( $fresh ? array( 'number' => self::free_number(), 'doc_id' => '', 'state' => 'saving' ) : array() ) );
			self::soon();
			return false;
		}
		return self::keep( $row_id, array( 'state' => 'waits', 'number' => (string) $rec['number'], 'doc_id' => $r['id'], 'print_of' => self::change_print( $row, $rec['waiting'] ), 'tries' => 0, 'note' => '' ) );
	}

	/* ------------------------------------------------------------------ emailing one it has */

	/**
	 * The estimate emailed to its customer, as ZEST_Billing_Doc::email(): { ok, error, status }. As it is, with the change that
	 * waits; from the billing system when that answers and nothing waits; else the unchanged one from the desk.
	 */
	public static function email_bill( string $id, string $to ): array {
		$uid = (int) get_current_user_id();
		$out = static function ( bool $ok, string $error ): array {
			return array( 'ok' => $ok, 'error' => $error, 'status' => 0 );
		};
		$r   = self::change_of( $id );
		if ( false === $r ) {
			return $out( false, __( 'This estimate could not be read just now, so nothing was sent. Try again in a minute.', 'zorderz' ) );
		}
		$waiting = static function ( int $row_id ) use ( $uid, $to, $out ): array {
			if ( ! self::follow( $row_id, $uid ) ) {
				return $out( false, __( 'This estimate could not be brought up to date just now, so nothing was sent. Try again in a minute.', 'zorderz' ) );
			}
			$sent = ZEST_Desk::email_for_row( (string) self::of( $row_id )['doc_id'], $to );
			return $out( $sent['ok'], $sent['message'] );
		};
		if ( is_array( $r ) ) {
			return $waiting( (int) $r['row_id'] );
		}
		if ( ! self::is_silent( $uid ) ) {
			$how  = '';
			$sent = ZEST_Billing_Doc::email_there( $id, $to, self::ASK_S, $how );
			if ( $sent['ok'] || '' === $how ) {
				return $sent;
			}
			self::silent();
			if ( 'unclear' === $how ) {
				return $out( false, __( 'The billing system did not answer clearly, so it may have been sent already. Ask the customer, or send it again in a minute.', 'zorderz' ) );
			}
		}
		$old    = ZEST_Desk_Old::doc( $uid, 'estimate', $id );
		$doc    = self::copy( $id );
		$unread = array( 'message' => __( 'The billing system could not be read just now, so nothing was sent. Try again in a minute.', 'zorderz' ) );
		if ( null !== $old && null !== $doc && 'itself' === ( $old['stale_by'] ?? '' ) ) {
			$old['stale'] = false;   // what goes out is $doc, which comes to what the billing system last said
		}
		$no     = null === $old ? $unread : ( ZEST_Desk_Old::refusal( $old, 'send' ) ?? ( null === $doc ? $unread : null ) );
		if ( null !== $no ) {
			return $out( false, (string) $no['message'] );
		}
		$row = self::row_of_bill( $id );
		if ( ! self::same( $doc, self::from_row( $row, $id ) ) ) {   // it was changed in the billing system, and read since: that is what the person looked at, not what this app's row says
			return self::begin_change( (int) $row['id'], $id, array( 'was' => $doc, 'doc' => $doc ), $uid ) ? $waiting( (int) $row['id'] ) : $out( false, $unread['message'] );
		}
		$l = ZEST_Desk_Old::link( $uid, $old, $to );
		if ( empty( $l['ok'] ) ) {
			return $out( false, (string) ( $l['message'] ?? '' ) );
		}
		$sent = ZEST_Desk::email_for_row( (string) $l['id'], $to );
		return $out( $sent['ok'], $sent['message'] );
	}

	/**
	 * A page of the desk that shows this estimate as it was, for a customer who still has that link: was it changed here since?
	 * Then it cannot be approved there any more. $made_at: when that record came onto the desk.
	 */
	public static function replaced( string $id, string $made_at ): bool {
		$row = '' !== $id ? self::row_of_bill( $id ) : null;
		$r   = null !== $row ? self::of( (int) $row['id'] ) : null;
		if ( null === $r ) {
			return self::$unread;
		}
		$at = strtotime( $made_at );
		return 'into' === (string) $r['kind'] && 'void' !== (string) $r['state'] && ( false === $at || (int) strtotime( (string) $r['began_at'] . ' UTC' ) >= $at || in_array( (string) $r['state'], array( 'waits', 'saving' ), true ) );
	}

	/* ------------------------------------------------------------------ comparing */

	private static function squash( $s ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( is_scalar( $s ) ? (string) $s : '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/** The lines as they are compared: their words, quantities and prices, and, where both sides know them, their taxes. */
	private static function lines_print( array $doc, bool $tax = true ): array {
		return array_map( static function ( $l ) use ( $tax ) {
			$u = self::unwire( $l );
			return array( self::squash( $u['name'] ), self::squash( $u['description'] ), round( (float) $u['quantity'], 4 ), $u['unit_price'], $tax ? ( $u['tax'] ?? array() ) : array() );
		}, array_values( array_filter( (array) ( $doc['lines'] ?? array() ), 'is_array' ) ) );
	}

	private static function same_lines( array $a, array $b ): bool {
		$tax = empty( $a['_row'] ) && empty( $b['_row'] );
		return wp_json_encode( self::lines_print( $a, $tax ) ) === wp_json_encode( self::lines_print( $b, $tax ) );
	}

	/** Do these two say the same: lines, notes, terms and reference? */
	private static function same( array $a, array $b ): bool {
		foreach ( array( 'notes', 'terms', 'po_number' ) as $k ) {
			if ( self::squash( $a[ $k ] ?? '' ) !== self::squash( $b[ $k ] ?? '' ) ) {
				return false;
			}
		}
		return self::same_lines( $a, $b );
	}

	/**
	 * The notes to write there: ours are $ours where they were $was, and there they are $now. Whole lines are compared. What
	 * somebody wrote there meanwhile stays; null when both changed the same words, and nobody can tell which stand.
	 */
	public static function notes_into( string $now, string $was, string $ours ): ?string {
		$split = static function ( string $s ): array {
			return array_values( array_filter( array_map( array( __CLASS__, 'squash' ), (array) preg_split( '/\r\n|\r|\n/', $s ) ), 'strlen' ) );
		};
		list( $n, $w, $o ) = array( $split( $now ), $split( $was ), $split( $ours ) );
		if ( $o === $w || $o === $n ) {
			return $now;
		}
		if ( $n === $w ) {
			return $ours;
		}
		$added = array_values( array_diff( $o, $w ) );
		$gone  = array_values( array_diff( $w, $o ) );
		if ( ! array_diff( $added, $n ) && ! array_intersect( $gone, $n ) ) {
			return $now;   // ours are in already, between others'
		}
		if ( array_diff( $gone, $n ) ) {
			return null;   // a line we took out or changed was changed there as well
		}
		$keep = array_filter( (array) preg_split( '/\r\n|\r|\n/', $now ), static function ( $l ) use ( $gone ) {
			return ! in_array( self::squash( $l ), $gone, true );
		} );
		$new  = array_filter( (array) preg_split( '/\r\n|\r|\n/', $ours ), static function ( $l ) use ( $added, $n ) {
			return in_array( self::squash( $l ), $added, true ) && ! in_array( self::squash( $l ), $n, true );
		} );
		return trim( implode( "\n", array_merge( $new, $keep ) ) );
	}

	/* ------------------------------------------------------------------ going in */

	/**
	 * A change goes into its estimate, for the desk's line: { to: done | back | check, code, note, silent, bill }. $body: the
	 * document as it was claimed; $looked: an administrator pressed "Send again".
	 */
	public static function put_in( array $body, bool $looked ): array {
		$say    = static function ( string $to, string $code, string $note, bool $silent = false ): array {
			return array( 'to' => $to, 'code' => $code, 'note' => $note, 'silent' => $silent, 'bill' => array() );
		};
		$row_id = (int) $body['est']['row'];
		$id     = (string) ( $body['est']['into']['id'] ?? '' );
		$no     = '#' . (string) ( $body['est']['into']['num'] ?? $id );
		unset( self::$kept[ $row_id ] );
		$rec    = self::of( $row_id );
		$was    = 'into' === (string) ( $rec['kind'] ?? '' ) && (string) ( $rec['billing_id'] ?? '' ) === $id ? ( $rec['waiting']['was'] ?? null ) : null;
		if ( self::$unread ) {
			return $say( 'back', 'lookup_failed', __( 'what this site knows of the change could not be read; nothing was sent.', 'zorderz' ) );
		}
		$got = ZEST_Billing_Doc::fetch_there( 'estimate', $id, '', self::ASK_S, true );
		if ( in_array( $got['why'], array( 'down', 'signin', 'off' ), true ) ) {
			/* translators: %s: an estimate's number */
			return $say( 'back', 'lookup_failed', sprintf( __( 'the billing system could not say how estimate %s is now; nothing was sent.', 'zorderz' ), $no ), true );
		}
		$now = $got['doc'];
		if ( ! is_array( $now ) || 1 === (int) ( $now['vis_state'] ?? 0 ) ) {
			/* translators: %s: an estimate's number */
			return $say( 'check', 'into_gone', sprintf( __( 'this is a change of estimate %s, which was deleted in the billing system since; nothing was sent. Make it there as a new one, then press Entered by hand.', 'zorderz' ), $no ) );
		}
		$ours = self::as_sent( $body, array( 'currency_code' => (string) ( $now['currency_code'] ?? ( $now['amount']['code'] ?? 'USD' ) ) ) );
		$row  = is_array( $was ) ? ZEST_Access::row( $row_id ) : null;
		if ( null !== $row && self::change_print( $row, $rec['waiting'] ) === (string) ( $body['est']['print'] ?? '' ) ) {
			$ours = $rec['waiting']['doc'];   // the same, with every price to its last decimal
		}
		if ( ! is_array( $was ) ) {
			$was = array( 'lines' => array(), 'notes' => '', 'terms' => $ours['terms'], 'po_number' => $ours['po_number'], 'status' => 1, '_none' => true );
		}
		$ours['_row'] = ! empty( $was['_row'] );
		$follow       = static function ( array $lines ) use ( $row, $ours ): void {   // made from the row, and a tax was changed there since: the row learns of it only here
			if ( null !== $row && $ours['_row'] && class_exists( 'ZEST_Tax' ) ) {
				ZEST_Tax::follow( $row, $lines );
			}
		};
		$fields       = array();
		$same         = self::same_lines( $now, $ours );
		if ( ! $same ) {
			list( $fields['lines'], $taxes, $came ) = ZEST_Line_Taxes::carry( $ours['lines'], (array) $now['lines'], empty( $ours['_row'] ) );   // only a copy made from the row does not know which line has a tax there
		}
		$notes = self::notes_into( (string) ( $now['notes'] ?? '' ), (string) ( $was['notes'] ?? '' ), $ours['notes'] );
		if ( null === $notes || self::squash( $notes ) !== self::squash( $now['notes'] ?? '' ) ) {
			$fields['notes'] = $notes ?? $ours['notes'];
		}
		$mark = ZEST_Docs_Gate::is_temp_number( trim( (string) ( $now['po_number'] ?? '' ) ) );   // the desk's own number, which the estimate's reference did not take the place of yet
		foreach ( array( 'terms', 'po_number' ) as $k ) {
			if ( ( self::squash( $ours[ $k ] ) !== self::squash( $was[ $k ] ?? '' ) || ( $mark && 'po_number' === $k ) ) && self::squash( $ours[ $k ] ) !== self::squash( $now[ $k ] ?? '' ) ) {
				$fields[ $k ] = $ours[ $k ];
			}
		}
		if ( ! $fields ) {
			$follow( (array) $now['lines'] );
			return array( 'bill' => $now, 'total' => ZEST_Last_Word::amount_of( $now ) ) + $say( 'done', 'there_already', '' );   // a run before this one put it in, and its answer was lost
		}
		$worth = static function ( array $d ): float {
			return ZEST_Line_Edits::total( ZEST_Line_Edits::lines_from_doc( $d ) );
		};
		if ( $worth( $ours ) <= 0.0 && $worth( $now ) > 0.0 ) {
			/* translators: %s: an estimate's number */
			return $say( 'check', 'into_zero', sprintf( __( 'this change would take the price off estimate %s in the billing system; nothing was sent. Decide there what stands, then press Entered by hand.', 'zorderz' ), $no ) );
		}
		if ( 0 !== (int) ( $now['vis_state'] ?? 0 ) || ZEST_FreshBooks::reads_accepted( $now ) || ZEST_Billing_Doc::is_invoiced( $now ) ) {
			if ( $mark && array( 'po_number' ) === array_keys( $fields ) ) {
				return array( 'bill' => $now ) + $say( 'done', 'there_already', '' );   // nobody decides about a number
			}
			/* translators: %s: an estimate's number */
			return $say( 'check', 'into_closed', sprintf( __( 'this is a change of estimate %s, which was accepted, invoiced or archived in the billing system since; nothing was sent. Decide there what stands, then press Entered by hand.', 'zorderz' ), $no ) );
		}
		$sent  = ZEST_FreshBooks::status_int( $now ) >= 2 && (int) ( $was['status'] ?? 1 ) < 2;
		$base  = empty( $was['_none'] ) && null !== $notes && ! $sent && ( $same || self::same_lines( $now, $was ) || ( $worth( $was ) <= 0.0 && $worth( $now ) <= 0.0 ) );
		$reads = hash( 'sha256', (string) wp_json_encode( array( self::lines_print( $now ), self::squash( $now['notes'] ?? '' ), ZEST_FreshBooks::status_int( $now ) ) ) );
		if ( ! $base && ! ( $looked && $reads === (string) ( $rec['waiting']['asked'] ?? '' ) ) ) {
			self::keep( $row_id, array( 'waiting' => array( 'asked' => $reads ) + (array) ( $rec['waiting'] ?? array() ) ) );
			/* translators: %s: an estimate's number */
			return $say( 'check', 'into_changed', sprintf( __( 'this is a change of estimate %s, which was changed or sent in the billing system since; nothing was sent. Send again puts this one in its place; or put the two together there and press Entered by hand.', 'zorderz' ), $no ) );
		}
		$silence = false;
		$put     = ZEST_Billing_Doc::put_there( 'estimate', $id, $fields, (string) ( $now['create_date'] ?? '' ), self::ASK_S, $silence );
		if ( $put['ok'] ) {
			$follow( (array) ( $fields['lines'] ?? $now['lines'] ) );
			if ( isset( $fields['lines'] ) ) {   // nobody waits for this answer: the administrators are told
				ZEST_Line_Taxes::tell( 'estimate', (string) ( $now['estimate_number'] ?? ( $body['est']['into']['num'] ?? $id ) ), ZEST_Line_Taxes::after( $taxes, (array) $now['lines'], $fields['lines'] ), $fields['lines'], $came );
			}
			return array( 'bill' => (array) $put['doc'] + $now, 'total' => ZEST_Last_Word::amount_of( (array) $put['doc'] ) ) + $say( 'done', '', '' );
		}
		/* translators: %s: an estimate's number */
		return $silence ? $say( 'back', 'lookup_failed', sprintf( __( 'the billing system did not answer when estimate %s was changed; it is looked at again.', 'zorderz' ), $no ), true )
			/* translators: %s: an estimate's number */
			: $say( 'check', 'refused', sprintf( __( 'the billing system refused this change of estimate %s.', 'zorderz' ), $no ) );
	}

	/** What a document of the desk says, laid over $like, in the billing system's shape. */
	private static function as_sent( array $body, array $like ): array {
		$code = (string) ( $like['currency_code'] ?? ( $like['amount']['code'] ?? 'USD' ) );
		return self::summed( array(
			'lines'     => array_map( static function ( $l ) use ( $code ) {
				return self::wire( array( 'name' => $l['name'], 'description' => $l['description'], 'quantity' => $l['qty'], 'unit_price' => number_format( (int) $l['rate_cents'] / 100, 2, '.', '' ) ) + ( isset( $l['tax'] ) ? array( 'tax' => $l['tax'] ) : array() ), $code );
			}, array_values( array_filter( (array) ( $body['lines'] ?? array() ), 'is_array' ) ) ),
			'notes'     => (string) ( $body['notes'] ?? '' ),
			'terms'     => (string) ( $body['terms'] ?? '' ),
			'po_number' => (string) ( $body['reference'] ?? '' ),
		) + $like );
	}

	/** A new estimate got to the billing system as its document had it, and its row was changed after that was closed: the change waits, like any other. */
	private static function changed_on_the_way( array $row, array $body, bool $approved, ?array $there ): void {
		global $wpdb;
		$doc = self::from_row( $row, (string) $row['billing_doc_id'] );
		if ( $approved ) {
			$wpdb->update( ZEST_DB::estimates_table(), array( 'approved_fp' => ZEST_Approve::approval_fp( $doc ) ), array( 'id' => (int) $row['id'] ) );
		}
		self::keep( (int) $row['id'], array( 'kind' => 'into', 'state' => 'saving', 'began_at' => self::now(), 'billing_id' => (string) $row['billing_doc_id'], 'number' => self::free_number(), 'doc_id' => '', 'print_of' => '', 'maybe' => 0, 'note' => 'again', 'waiting' => array( 'was' => $there ?? self::as_sent( $body, $doc ), 'doc' => $doc ) ) );
		self::soon();
	}

	/** The change of a row is in the billing system, as its document had it. What was changed since waits as a new one. */
	private static function change_landed( array $row, array $rec, array $body ): bool {
		$row_id = (int) $row['id'];
		if ( (string) ( $body['est']['print'] ?? '' ) !== self::change_print( $row, $rec['waiting'] ) ) {   // changed once more after its document was closed (its customer approved it, or it was on its way)
			$ok = self::keep( $row_id, array( 'state' => 'saving', 'number' => self::free_number(), 'doc_id' => '', 'print_of' => '', 'note' => 'again', 'waiting' => array( 'was' => self::as_sent( $body, $rec['waiting']['was'] ), 'doc' => $rec['waiting']['doc'] ) ) );
			self::soon();
			return $ok;
		}
		if ( class_exists( 'ZEST_Last_Word' ) ) {
			ZEST_Last_Word::heard( array( (string) $rec['billing_id'] => array( 'amount' => null ) ), time(), 0 );   // it says there what this row says: the row's price stands
		}
		$fp = '' !== (string) $row['approved_fp'] ? ZEST_Approve::approval_fp( $rec['waiting']['doc'] ) : '';
		return self::keep( $row_id, array(
			'state'   => 'done',
			'note'    => '' !== $fp && hash_equals( (string) $row['approved_fp'], $fp ) ? 'rebind' : '',
			'waiting' => '' !== $fp ? array( 'fp' => $fp ) : null,
			'there'   => null,
		) );
	}
}
