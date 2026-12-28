<?php
/**
 * ZEST_Picked_There - an estimate without a price that stands only in the billing system: somebody made it there by hand, and
 * this app has no row of it. An administrator, who may open every document there, is asked whether a new reading is for it, as
 * everybody is asked about their own (ZEST_Picked::waiting()).
 *
 *   of()        that customer's drafts there without a price, that this app has no row of
 *   row()       one of them now, by its id there: in the shape a row of this app has, with 0 for its number here
 *   write()     its new lines there, with what changed in the document's own history. No row is made here: whoever put the
 *               prices on is not thereby whoever made it
 *
 * Asked only of a billing system that answers, with a short limit; without an answer nothing is offered.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Picked_There {

	const WAIT_S = 8;
	const PAGES  = 2;   // of a hundred each: one customer has hardly more in half a year

	/** May this person be offered one, and is there somebody to ask? */
	public static function may( int $uid ): bool {
		return ZEST_Access::is_admin_tier( $uid ) && ! ZEST_Access::is_kiosk( $uid ) && ZEST_Billing_Doc::available()
			&& ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) );
	}

	private static function s( $v ): string {
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/** The customer there with exactly this email address, when this site's copy of the customers has one alone; else ''. */
	public static function client_of( string $email ): string {
		$ids = array();
		foreach ( '' !== $email ? (array) ZEST_Client_Index::candidates( array( 'email' => $email ) ) : array() as $r ) {
			if ( strtolower( self::s( $r['email'] ?? '' ) ) === strtolower( $email ) ) {
				$ids[] = (string) (int) $r['client_id'];
			}
		}
		return 1 === count( $ids ) ? $ids[0] : '';
	}

	/** Is this a draft there that nobody has priced, sent, accepted or invoiced? */
	public static function waits( array $doc ): bool {
		$amount = is_array( $doc['amount'] ?? null ) ? ( $doc['amount']['amount'] ?? 0 ) : ( $doc['amount'] ?? 0 );
		if ( 0 !== (int) ( $doc['vis_state'] ?? 0 ) || (float) $amount > 0.004 || ZEST_Line_Edits::total( ZEST_Line_Edits::lines_from_doc( $doc ) ) > 0.004
			|| ZEST_Billing_Doc::is_invoiced( $doc ) || true === filter_var( $doc['accepted'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
			return false;
		}
		return 'draft' === ZEST_FreshBooks::status_signal( $doc );
	}

	/** A document of the billing system as a row of this app would have it; its number here is 0. */
	public static function as_row( array $doc ): array {
		$codes = ZEST_Salesperson::location_codes( (array) ( $doc['lines'] ?? array() ) );
		return array(
			'id'              => 0,
			'doc_type'        => 'estimate',
			'status'          => 'created',
			'billing_doc_id'  => (string) preg_replace( '/\D/', '', self::s( $doc['id'] ?? ( $doc['estimateid'] ?? '' ) ) ),
			'billing_doc_num' => self::s( $doc['estimate_number'] ?? '' ),
			'billing_cust_id' => (string) preg_replace( '/\D/', '', self::s( $doc['customerid'] ?? '' ) ),
			'customer_name'   => trim( self::s( $doc['fname'] ?? '' ) . ' ' . self::s( $doc['lname'] ?? '' ) ),
			'customer_org'    => self::s( $doc['organization'] ?? '' ),
			'customer_email'  => self::s( $doc['email'] ?? '' ),
			'customer_phone'  => '',
			'customer_street' => self::s( $doc['street'] ?? '' ),
			'customer_city'   => self::s( $doc['city'] ?? '' ),
			'customer_state'  => self::s( $doc['province'] ?? '' ),
			'customer_zip'    => self::s( $doc['code'] ?? '' ),
			'salesperson'     => implode( ' & ', array_map( 'strval', $codes ) ),
			'items_json'      => (string) wp_json_encode( ZEST_Line_Edits::own_shape( (array) ( $doc['lines'] ?? array() ) ) ),
			'rejected_json'   => '',
			'input_text'      => '',
			'notes'           => is_scalar( $doc['notes'] ?? '' ) ? (string) ( $doc['notes'] ?? '' ) : '',
			'reference'       => self::s( $doc['po_number'] ?? '' ),
			'created_at'      => self::s( $doc['create_date'] ?? '' ),
			'created_by'      => 0,
			'accepted_at'     => null,
			'sent_at'         => null,
			'seal_hold'       => '',
		);
	}

	/** This customer's, newest first. */
	public static function of( int $uid, string $client, int $days ): array {
		if ( '' === $client || $days <= 0 || ! self::may( $uid ) || ( class_exists( 'ZEST_Away' ) && ZEST_Away::was_silent() ) ) {
			return array();
		}
		$since = gmdate( 'Y-m-d', (int) strtotime( current_time( 'mysql' ) . ' UTC' ) - $days * 86400 );
		$out   = array();
		for ( $page = 1, $last = 1; $page <= min( $last, self::PAGES ); $page++ ) {
			$got = ZEST_Billing_Doc::list_page( 'estimate', array( 'date_min' => $since, 'customerid' => $client ), $page, false, self::WAIT_S );
			if ( null === $got ) {
				break;
			}
			$last = $got['pages'];
			foreach ( $got['items'] as $doc ) {
				if ( $client !== self::s( $doc['customerid'] ?? '' ) || self::s( $doc['create_date'] ?? '' ) < $since || ! self::waits( $doc ) || null !== ZEST_Billing_View::local_row( $doc, 'estimate' ) ) {
					continue;   // (it does not always keep to the customer it was asked for)
				}
				$out[] = self::as_row( $doc );
			}
		}
		usort( $out, static function ( $a, $b ) {
			return array( $b['created_at'], (int) $b['billing_doc_id'] ) <=> array( $a['created_at'], (int) $a['billing_doc_id'] );
		} );
		return $out;
	}

	/** @return array|string its row as it is there now, or why nothing can be put on it */
	public static function row( string $id, int $uid ) {
		if ( '' === $id || ! self::may( $uid ) ) {
			return __( 'This estimate is not yours. You can ask an administrator for access to it.', 'zorderz' );
		}
		$doc = ZEST_Billing_Doc::read( 'estimate', $id );
		if ( ! is_array( $doc ) || ! is_array( $doc['lines'] ?? null ) ) {
			return __( 'The billing system could not be read just now, so nothing was changed. Try again in a minute.', 'zorderz' );
		}
		if ( null !== ZEST_Billing_View::local_row( $doc, 'estimate' ) || ! self::waits( $doc ) ) {
			return __( 'That estimate has changed in the billing system meanwhile, so nothing was put on it. Open it and look, or make a new one.', 'zorderz' );
		}
		return self::as_row( $doc );
	}

	/**
	 * The lines, notes and reference of $doc on that estimate: what ZEST_Dashboard::commit_update() answers, with 0 for the row.
	 * What a change of any other document there meets is met here too: no price that was forgotten, no gate code in the open, no
	 * change without its record.
	 *
	 * @param array $was its lines as they stood
	 */
	public static function write( array $row, array $doc, array $was, array $image_urls, int $uid ): array {
		$no    = static function ( string $why ): array {
			return array( 'ok' => false, 'error' => $why );
		};
		$id    = (string) $row['billing_doc_id'];
		$items = (array) $doc['line_items'];
		$zero  = ZEST_Dashboard::assess_zero_total( $items, $uid, array( 'path' => 'update', 'stood' => $was ) );
		if ( empty( $zero['allow'] ) ) {
			return $no( (string) $zero['refuse_message'] );
		}
		$coded = ZEST_Code_Gate::of_change( $doc, $row );
		if ( '' !== $coded ) {
			return $no( $coded );
		}
		global $wpdb;
		$lock = 'zest_bv_estimate_' . $id;
		if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return $no( __( 'Someone is saving this document right now. Try again in a moment.', 'zorderz' ) );
		}
		try {
			$batch    = bin2hex( random_bytes( 16 ) );
			$initials = ZEST_Salesperson::initials_of( $uid );
			if ( ! ZEST_Billing_View::log( $batch, 'estimate', $id, (string) $row['billing_doc_num'], $uid, $initials, ZEST_Line_Edits::changed( $was, $items ), '' ) ) {
				return $no( __( 'The change history could not be recorded, so nothing was saved. Tell an admin.', 'zorderz' ) );
			}
			$paren = (string) get_user_meta( $uid, 'zdz_user_parenthetical', true );
			$res   = ZEST_FreshBooks::update_estimate( $id, $doc, array( 'initials' => $initials, 'parenthetical' => $paren, 'user_id' => $uid, 'base' => (string) ( $doc['base'] ?? '' ), 'was_notes' => (string) $row['notes'], 'locked' => true, 'batch' => $batch ) );
			ZEST_Billing_View::mark( $batch, empty( $res['ok'] ) ? ( empty( $res['unsure'] ) ? 'failed' : 'unsure' ) : 'saved', false );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( empty( $res['ok'] ) ) {
			return $no( (string) $res['error'] );
		}
		if ( class_exists( 'ZEST_Change_Note' ) && ZEST_Change_Note::wanted( ZEST_Billing_Doc::read( 'estimate', $id ) ?? array() ) ) {
			ZEST_Change_Note::queue( $batch );
		}
		$ref = self::s( $doc['reference'] ?? '' );
		if ( '' !== $ref && '' === (string) $row['reference'] ) {
			ZEST_Billing_Doc::put( 'estimate', $id, array( 'po_number' => $ref ), (string) $row['created_at'] );
		}
		$number = '' !== (string) $res['number'] ? (string) $res['number'] : (string) $row['billing_doc_num'];
		ZEST_Dashboard::finalize_media_geo( 0, $number, $image_urls, '', ZEST_Dashboard::row_customer( $row ), $uid );
		$out = array( 'ok' => true, 'number' => $number, 'id' => $id, 'row_id' => 0 );
		$said = ZEST_Line_Taxes::said( (string) $res['tax'], $number );
		return $out + ( '' !== $said ? array( 'message' => $said ) : array() );
	}
}
