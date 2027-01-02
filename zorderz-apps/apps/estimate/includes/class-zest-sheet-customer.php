<?php
/**
 * ZEST_Sheet_Customer - the customer of a saved estimate, corrected by the person who works on it: an email address added so that
 * the estimate can be sent, or a name, a phone number and an address put right.
 *
 *   zest_sheet_email { id, email (or a phone number, where it can go by text), name }
 *                             name: only for a customer who has none yet; an estimate may do without
 *   zest_sheet_customer { id, seen, name, org, email, phone, street, city, state, zip, sure }
 *                             seen: the customer as the screen showed them (print()); one that somebody else changed meanwhile
 *                             is not written over. An answer with `ask` true wants the question put to the person first,
 *                             then the same again with sure = 1
 *
 * It goes on this app's row and, for a customer the billing system has, on their record there: only what the person changed,
 * and never an emptied box. Where that record says something other than the estimate did in a box that changed, the
 * person is asked first: the two were not the same, and theirs may be the newer one. The billing system failing to take it holds
 * nothing up: the estimate has it, and the answer says that the record there does not. When it does not answer at all, what was
 * corrected follows by itself (ZEST_Away_Client).
 *
 * For somebody who works alone the customer of an estimate and of its job are one: what is put right here is right there too (action
 * zest_customer_saved), and the other way round (action zjob_customer_changed).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-code-gate.php';

final class ZEST_Sheet_Customer {

	/** box => the row's column, and its longest value */
	const COLUMNS = array(
		'name'   => array( 'customer_name', 200 ),
		'org'    => array( 'customer_org', 200 ),
		'email'  => array( 'customer_email', 200 ),
		'phone'  => array( 'customer_phone', 50 ),
		'street' => array( 'customer_street', 200 ),
		'city'   => array( 'customer_city', 100 ),
		'state'  => array( 'customer_state', 50 ),
		'zip'    => array( 'customer_zip', 20 ),
	);

	public static function init(): void {
		add_action( 'wp_ajax_zest_sheet_email', array( __CLASS__, 'ajax_email' ) );
		add_action( 'wp_ajax_zest_sheet_customer', array( __CLASS__, 'ajax_customer' ) );
		add_action( 'zjob_customer_changed', array( __CLASS__, 'from_job' ), 10, 3 );
	}

	/** Action zjob_customer_changed: { name, phone, address } as they stand on the job now, only what changed there. */
	public static function from_job( $estimate, $who = array(), $uid = 0 ): void {
		$row = (int) $estimate > 0 && ZEST_Sheet::alone() ? ZEST_Access::row( (int) $estimate, (int) $uid ) : null;
		$who = is_array( $who ) ? $who : array();
		$in  = array_intersect_key( $who, array( 'name' => 1, 'phone' => 1 ) ) + ( isset( $who['address'] ) ? ZEST_Usual::address_parts( (string) $who['address'] ) : array() );
		if ( $row && $in ) {
			self::save( $row, (int) $uid, $in, true );
		}
	}

	/** What changed, as a job has it: a name, a number, and an address on one line. */
	private static function tell_job( int $id, array $diff, array $had ): void {
		$now = $diff + $had;
		$who = array();
		if ( isset( $diff['name'] ) || isset( $diff['org'] ) ) {
			$who['name'] = '' !== $now['name'] ? $now['name'] : $now['org'];
		}
		if ( isset( $diff['phone'] ) ) {
			$who['phone'] = $now['phone'];
		}
		if ( array_intersect_key( $diff, array( 'street' => 1, 'city' => 1, 'state' => 1, 'zip' => 1 ) ) ) {
			$who['address'] = implode( ', ', array_filter( array( $now['street'], $now['city'], trim( $now['state'] . ' ' . $now['zip'] ) ), 'strlen' ) );
		}
		if ( $who ) {
			/** One person put the customer of an estimate right. @param int $id @param array $who { name, phone, address }, what changed */
			do_action( 'zest_customer_saved', $id, $who );
		}
	}

	/** The boxes as the row has them (gate codes cut), and their print. */
	public static function boxes( array $row ): array {
		$out = array();
		foreach ( self::COLUMNS as $k => $c ) {
			$v         = (string) ( $row[ $c[0] ] ?? '' );
			$out[ $k ] = class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $v ) : $v;
		}
		return $out;
	}

	public static function print_of( array $row ): string {
		return substr( hash( 'sha256', (string) wp_json_encode( self::boxes( $row ) ) ), 0, 24 );
	}

	/** How a value is compared: without capitals and spacing, and a phone number by its digits. */
	public static function same( string $k, string $a, string $b ): bool {
		$n = static function ( string $v ) use ( $k ): string {
			return 'phone' === $k ? (string) preg_replace( '/\D/', '', $v ) : mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $v ) ), 'UTF-8' );
		};
		return $n( $a ) === $n( $b );
	}

	/** One of the boxes, as the billing system's own record of the customer holds it. */
	public static function theirs( array $c, string $k ): string {
		$s = static function ( string $f ) use ( $c ): string { return is_scalar( $c[ $f ] ?? null ) ? trim( (string) $c[ $f ] ) : ''; };
		switch ( $k ) {
			case 'name':
				return trim( $s( 'fname' ) . ' ' . $s( 'lname' ) );
			case 'phone':
				return '' !== $s( 'mob_phone' ) ? $s( 'mob_phone' ) : ( '' !== $s( 'bus_phone' ) ? $s( 'bus_phone' ) : $s( 'home_phone' ) );
		}
		$f = array( 'org' => 'organization', 'email' => 'email', 'street' => 'p_street', 'city' => 'p_city', 'state' => 'p_province', 'zip' => 'p_code' );
		return isset( $f[ $k ] ) ? $s( $f[ $k ] ) : '';
	}

	/** The changed boxes as fields of that record; an emptied one is left as it is there. */
	public static function fields( array $changed ): array {
		$out = array();
		foreach ( $changed as $k => $v ) {
			if ( '' === $v ) {
				continue;
			}
			if ( 'name' === $k ) {
				$words        = (array) preg_split( '/\s+/u', $v, -1, PREG_SPLIT_NO_EMPTY );
				$out['fname'] = (string) array_shift( $words );
				$out['lname'] = implode( ' ', $words );
			} elseif ( 'phone' === $k ) {
				$out['mob_phone'] = $v;
				if ( class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::get( 'estimate.client_phone_second_line', false ) && strlen( (string) preg_replace( '/\D/', '', $v ) ) >= 7 ) {
					$out['p_street2'] = $v;   // where some businesses keep the phone for their field staff
				}
			} else {
				$out[ array( 'org' => 'organization', 'email' => 'email', 'street' => 'p_street', 'city' => 'p_city', 'state' => 'p_province', 'zip' => 'p_code' )[ $k ] ] = $v;
			}
		}
		return $out;
	}

	/** The billing system's id of this estimate's customer, or '' (the row's own, else the estimate's there). */
	private static function client_id( array $row ): string {
		$id = (string) preg_replace( '/\D/', '', (string) ( $row['billing_cust_id'] ?? '' ) );
		if ( '' === $id && '' !== (string) ( $row['billing_doc_id'] ?? '' ) && ZEST_Billing_Doc::available() ) {
			$doc = ZEST_Billing_Doc::read( 'estimate', (string) $row['billing_doc_id'] );
			$id  = is_array( $doc ) ? (string) preg_replace( '/\D/', '', (string) ( $doc['customerid'] ?? '' ) ) : '';
		}
		return '0' === $id ? '' : $id;
	}

	/**
	 * Save these boxes: { ok, code, message, ask, there: saved | later | not_saved | none }. $in holds only boxes the person was shown;
	 * $sure: they were told that the billing system's record says otherwise.
	 */
	public static function save( array $row, int $uid, array $in, bool $sure ): array {
		$out  = array( 'ok' => false, 'code' => '', 'message' => '', 'ask' => false, 'there' => 'none' );
		$had  = self::boxes( $row );
		$diff = array();
		foreach ( array_intersect_key( $in, self::COLUMNS ) as $k => $v ) {
			$v = trim( (string) preg_replace( '/\s+/u', ' ', ZEST_Line_Edits::clean_text( (string) $v ) ) );
			$v = mb_substr( $v, 0, self::COLUMNS[ $k ][1], 'UTF-8' );
			if ( 'email' === $k && '' !== $v ) {
				$v = ZEST_FreshBooks::clean_email( $v );
				if ( '' === $v ) {
					return array( 'code' => 'email', 'message' => __( 'That is not an email address. Check it and try again.', 'zorderz' ) ) + $out;
				}
			}
			if ( $v !== $had[ $k ] ) {
				$diff[ $k ] = $v;
			}
		}
		if ( ! $diff ) {
			return array( 'code' => 'same', 'message' => __( 'Nothing was changed.', 'zorderz' ) ) + $out;
		}
		$coded = ZEST_Code_Gate::of_customer( $diff );
		if ( '' !== $coded ) {
			return array( 'code' => 'coded', 'message' => $coded ) + $out;
		}
		// Whoever has a name keeps one. An estimate that was saved without it is not held up for it here: an email address alone is enough to send it.
		if ( '' !== $had['name'] . $had['org'] && '' === ( $diff['name'] ?? $had['name'] ) . ( $diff['org'] ?? $had['org'] ) ) {
			return array( 'code' => 'name', 'message' => __( 'The customer needs a name, or a company.', 'zorderz' ) ) + $out;
		}
		$fields = self::fields( $diff );
		$cid    = $fields && ZEST_Billing_Doc::available() ? self::client_id( $row ) : '';
		if ( '' !== $cid && ! $sure ) {
			$c   = class_exists( 'ZEST_Away_Client' ) ? ZEST_Away_Client::record( $cid, $row, $uid ) : ZEST_Billing_Doc::client( $cid );
			$odd = array();
			foreach ( is_array( $c ) ? $diff : array() as $k => $v ) {
				$now = self::theirs( $c, $k );
				if ( '' !== $v && '' !== $now && ! self::same( $k, $now, $had[ $k ] ) && ! self::same( $k, $now, $v ) ) {
					$odd[] = class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $now ) : $now;
				}
			}
			if ( $odd ) {
				/* translators: %s: what the billing system's record of the customer says */
				return array( 'code' => 'differs', 'ask' => true, 'message' => sprintf( __( 'The billing system\'s record of this customer says something else: %s. Write yours over it?', 'zorderz' ), implode( ', ', $odd ) ) ) + $out;
			}
		}
		global $wpdb;
		$data = array( 'seal_hold' => (string) ( $row['seal_hold'] ?? '' ), 'updated_at' => current_time( 'mysql', true ) );
		foreach ( $diff as $k => $v ) {
			$data[ self::COLUMNS[ $k ][0] ] = $v;
		}
		$data = array_intersect_key( (array) apply_filters( 'zest_row_data', $data, $uid ), $data );
		if ( false === $wpdb->update( ZEST_DB::estimates_table(), $data, array( 'id' => (int) $row['id'] ) ) ) {
			return array( 'code' => 'not_saved', 'message' => __( 'That could not be saved just now. Try again in a minute.', 'zorderz' ) ) + $out;
		}
		// The invoice this site made of it has a copy of the customer. One without a name gets the first there is; one that has a name is left as it is.
		$inv = (int) ( $row['converted_invoice_id'] ?? 0 );
		foreach ( $inv > 0 && '' === $had['name'] . $had['org'] ? array_intersect_key( $diff, array( 'name' => 1, 'org' => 1 ) ) : array() as $k => $v ) {
			$wpdb->update( ZEST_DB::invoices_table(), array( self::COLUMNS[ $k ][0] => $v ), array( 'id' => $inv, self::COLUMNS[ $k ][0] => '' ) );
		}
		if ( $inv > 0 && class_exists( 'ZEST_Own_Invoice' ) ) {
			ZEST_Own_Invoice::follow( (int) $row['id'] );   // one person's invoice that is not paid yet has the customer as they are now
		}
		if ( ZEST_Sheet::alone() ) {
			self::tell_job( (int) $row['id'], $diff, $had );
		}
		if ( '' !== $cid ) {
			$there        = class_exists( 'ZEST_Away_Client' ) ? ZEST_Away_Client::save( $cid, $diff, $row, $uid ) : '';
			$out['there'] = '' !== $there ? $there : ( ZEST_Billing_Doc::put_client( $cid, $fields ) ? 'saved' : 'not_saved' );
		}
		$msg = __( 'Saved.', 'zorderz' );
		if ( 'saved' === $out['there'] ) {
			$msg .= ' ' . __( 'The billing system has it too.', 'zorderz' );
		} elseif ( 'later' === $out['there'] ) {
			$msg .= ' ' . __( 'The billing system gets it by itself.', 'zorderz' );
		} elseif ( 'not_saved' === $out['there'] ) {
			$msg .= ' ' . __( 'The billing system did not take it, so its record of the customer still says what it did.', 'zorderz' );
		}
		return array( 'ok' => true, 'code' => 'ok', 'message' => $msg ) + $out;
	}

	private static function answer( array $r ): void {
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'code' => $r['code'], 'message' => $r['message'], 'ask' => $r['ask'] ) );
		}
		wp_send_json_success( array( 'message' => $r['message'], 'there' => $r['there'] ) );
	}

	private static function sure(): bool {
		return isset( $_POST['sure'] ) && '1' === $_POST['sure']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller (ZEST_Access::load_owned())
	}

	public static function ajax_email(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$email = isset( $_POST['email'] ) ? ZEST_Any_Words::plain( sanitize_text_field( wp_unslash( $_POST['email'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		if ( '' === trim( $email ) ) {
			wp_send_json_error( array( 'code' => 'email', 'message' => __( 'Type the email address first.', 'zorderz' ) ) );
		}
		// Whoever works alone is asked where it should go, and a phone number is an answer too: then it goes by text.
		$in  = ZEST_Own_Text::offered( $row ) && false === strpos( $email, '@' ) && '' !== ZEST_Own_Text::number( array( 'customer_phone' => $email ) ) && 1 !== preg_match( '/\pL/u', $email ) ? array( 'phone' => $email ) : array( 'email' => $email );
		$had = self::boxes( $row );
		if ( '' === $had['name'] . $had['org'] && isset( $_POST['name'] ) && is_string( $_POST['name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
			$in['name'] = sanitize_text_field( wp_unslash( $_POST['name'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		}
		self::answer( self::save( $row, $uid, $in, self::sure() ) );
	}

	public static function ajax_customer(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$seen = isset( $_POST['seen'] ) ? sanitize_text_field( wp_unslash( $_POST['seen'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		if ( ! hash_equals( self::print_of( $row ), $seen ) ) {
			wp_send_json_error( array( 'code' => 'moved', 'ask' => false, 'message' => __( 'Somebody changed this customer since you opened the estimate, so nothing was saved. Open it again.', 'zorderz' ) ) );
		}
		$in = array();
		foreach ( array_keys( self::COLUMNS ) as $k ) {
			if ( isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
				$in[ $k ] = ZEST_Any_Words::plain( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
			}
		}
		self::answer( self::save( $row, $uid, $in, self::sure() ) );
	}
}
