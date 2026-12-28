<?php
/**
 * ZEST_Returning_Client - a customer the billing system knows already comes back, and their new estimate says who and where they
 * are now: their record there is brought up to date before the estimate is made, so that its paper carries the same.
 *
 * Off until the business wants it (option zest_returning_client: keep | update; pack: rules.yml estimates.returning_customer).
 * While it is off nothing here asks or writes anything. On, a new estimate asks for the record once, and writes once when there is
 * something to write. For whoever has many addresses under one email (a manager of buildings) the last job's address becomes
 * theirs: such a business leaves it off.
 *
 * WHAT IS WRITTEN (update_of(), a plain function of the estimate's customer and the record):
 *   name      only when the surname on the estimate is the record's, or the record has none, or the customer's own email address
 *             spells it so: a name that was read from handwriting never renames somebody. One letter that is easily taken for
 *             another is put right by the email address first
 *   phone     as the mobile number, only where the record has none. Where the business keeps the phone on the address's second line
 *             (document-conventions.yml estimate.client_phone_second_line), that line gets the new number; a flat number there stays
 *   address   what is said of it and differs, only together with a street: a town or a postcode alone does not say what the address is
 *
 * NEVER: an email address (the record is found by it), an empty box, a company, the same thing written another way, a record that
 * is deleted or archived, anything for a customer with the business's test name on either side, for an account in Privacy View, or for
 * a document typed on the Document desk. An estimate that was made before and goes in only now (approved later) fills what the
 * record lacks, and changes nothing there: what the record says may be newer.
 *
 * While the billing system does not answer and Estimates goes on without it, what the estimate says is kept and follows by itself,
 * and the later word stays (ZEST_Away_Client). A record that could not be written never holds an estimate up.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Returning_Client {

	const OPTION = 'zest_returning_client';

	/** Letters that are easily taken for one another in handwriting, in alphabetical order. */
	const LIKE = array( 'ck', 'cs', 'kq', 'sz', 'iy', 'fv', 'bp', 'mn' );

	public static function on(): bool {
		return 'update' === get_option( self::OPTION, 'keep' );
	}

	/* ------------------------------------------------------------------ the rule */

	private static function s( $v ): string {
		return is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $v ) ) : '';
	}

	private static function low( string $v ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $v, 'UTF-8' ) : strtolower( $v );
	}

	/**
	 * A surname beside the customer's own email address: { the surname, does the address back this spelling }. The address may be
	 * the surname, an initial and the surname, or have it between dots. One letter that is easily misread is taken from the address.
	 */
	public static function surname( string $last, string $email ): array {
		$at    = strpos( $email, '@' );
		$local = $at ? self::low( substr( $email, 0, $at ) ) : '';
		$name  = self::low( $last );
		if ( '' === $name || '' === $local ) {
			return array( $last, false );
		}
		$words = array_unique( array_filter( array_merge( array( $local, substr( $local, 1 ) ), (array) preg_split( '/[._+\-]+/', $local ) ), 'strlen' ) );
		if ( in_array( $name, $words, true ) ) {
			return array( $last, true );
		}
		foreach ( $words as $w ) {
			if ( strlen( $w ) < 4 || strlen( $w ) !== strlen( $last ) || ! ctype_alpha( $w ) || ! ctype_alpha( $last ) ) {
				continue;
			}
			$odd = array_keys( array_diff_assoc( str_split( $w ), str_split( $name ) ) );
			if ( 1 !== count( $odd ) ) {
				continue;
			}
			$pair = array( $w[ $odd[0] ], $name[ $odd[0] ] );
			sort( $pair );
			if ( in_array( implode( '', $pair ), self::LIKE, true ) ) {
				$last[ $odd[0] ] = ctype_upper( $last[ $odd[0] ] ) ? strtoupper( $w[ $odd[0] ] ) : $w[ $odd[0] ];
				return array( $last, true );
			}
		}
		return array( $last, false );
	}

	/** The business's name for a customer who is only a test. */
	private static function is_test( string $name ): bool {
		return '' !== $name && class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'is_test_name' ) && ZDZ_Privacy_View::is_test_name( $name );
	}

	/**
	 * What of this the record gets, in the billing system's own fields; empty for nothing.
	 *
	 * @param array $said   the estimate's customer, as ZEST_FreshBooks::client_fields() gives it
	 * @param array $record the record as it is there
	 * @param bool  $older  the estimate was made before today's word: only what the record lacks
	 */
	public static function update_of( array $said, array $record, bool $older = false ): array {
		$said = array_map( array( __CLASS__, 's' ), $said );
		$has  = static function ( string $k ) use ( $record ): string { return self::s( $record[ $k ] ?? '' ); };
		$name = trim( ( $said['fname'] ?? '' ) . ' ' . ( $said['lname'] ?? '' ) );
		$own  = trim( $has( 'fname' ) . ' ' . $has( 'lname' ) );
		if ( 0 !== (int) ( $record['vis_state'] ?? 0 ) || self::is_test( $name ) || self::is_test( $own ) || self::is_test( $has( 'organization' ) ) ) {
			return array();
		}
		$out = array();

		list( $last, $backed ) = self::surname( $said['lname'] ?? '', $said['email'] ?? '' );
		$first                 = $said['fname'] ?? '';
		$full                  = trim( $first . ' ' . $last );
		$alike                 = static function ( string $a, string $b ): bool { return ZEST_Away_Client::alike( 'name', array( 'name' => $a ), array( 'name' => $b ) ); };
		if ( '' !== $first && '' !== $last && ! $alike( $full, $own ) && ! $alike( $full, $has( 'organization' ) )
			&& ( '' === $has( 'lname' ) || ( ! $older && ( $backed || $alike( $last, $has( 'lname' ) ) ) ) ) ) {
			$out = array( 'fname' => $first, 'lname' => $alike( $last, $has( 'lname' ) ) ? $has( 'lname' ) : $last );
		}

		$phone = $said['mob_phone'] ?? '';
		if ( strlen( (string) preg_replace( '/\D/', '', $phone ) ) >= 7 ) {
			$there = ZEST_Away_Client::has_number( $record, $phone );
			if ( '' === $has( 'mob_phone' ) && ! $there ) {
				$out['mob_phone'] = $phone;
			}
			$line2 = $has( 'p_street2' );
			if ( '' !== ( $said['p_street2'] ?? '' ) && ! ZEST_Away_Client::has_number( array( 'p_street2' => $line2 ), $phone )
				&& ( '' === $line2 || ( ! $older && class_exists( 'ZEST_Contract_Address' ) && ZEST_Contract_Address::is_phone( $line2 ) ) ) ) {
				$out['p_street2'] = $phone;
			}
		}

		$box   = array( 'street' => 'p_street', 'city' => 'p_city', 'state' => 'p_province', 'zip' => 'p_code' );
		$place = array_map( static function ( $f ) use ( $said ) { return $said[ $f ] ?? ''; }, $box );
		$now   = array_map( $has, $box );
		if ( '' !== $place['street'] && ( ! $older || '' === $now['street'] ) && ! ZEST_Away_Client::alike( 'address', $place, $now ) ) {
			foreach ( $box as $k => $f ) {
				if ( '' !== $place[ $k ] && ! ZEST_Sheet_Customer::same( $k, $place[ $k ], $now[ $k ] ) ) {
					$out[ $f ] = $place[ $k ];
				}
			}
		}
		return $out;
	}

	/** The same as the boxes of a customer, which is how a correction is kept until the billing system answers. */
	private static function boxes( array $fields ): array {
		$out = array();
		if ( isset( $fields['fname'] ) ) {
			$out['name'] = trim( $fields['fname'] . ' ' . $fields['lname'] );
		}
		foreach ( array( 'phone' => 'mob_phone', 'street' => 'p_street', 'city' => 'p_city', 'state' => 'p_province', 'zip' => 'p_code' ) as $k => $f ) {
			if ( isset( $fields[ $f ] ) ) {
				$out[ $k ] = $fields[ $f ];
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ as an estimate is made */

	/**
	 * An estimate is about to be made for this customer of the billing system. Never throws, and what comes of it is only logged.
	 *
	 * @param array $said as update_of() takes it
	 * @param array $ctx  create_estimate()'s
	 */
	public static function bring( string $cid, array $said, array $ctx ): void {
		if ( ! self::on() || ! class_exists( 'ZEST_Billing_Doc' ) ) {
			return;
		}
		try {
			$record = ZEST_Billing_Doc::client( $cid );
			if ( is_array( $record ) ) {
				self::write( $cid, self::update_of( self::cut( $said ), ZEST_Away_Client::with_waiting( $cid, $record ), ! empty( $ctx['again'] ) ), $record, (string) ( $ctx['mark'] ?? '' ), (int) ( $ctx['user_id'] ?? 0 ) );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: bringing customer id ' . $cid . ' up to date stopped on ' . get_class( $e ) . '.' );
		}
	}

	/**
	 * The Document desk took this new estimate over, because the billing system does not answer. Whom it is for is known by who was
	 * picked, or by an email address that one customer alone has in this site's copy; what that customer's record said then stands
	 * in the same copy.
	 */
	public static function later( int $row_id, array $said, int $uid ): void {
		if ( ! self::on() ) {
			return;
		}
		try {
			$row = ZEST_Access::row( $row_id );
			$cid = is_array( $row ) ? (string) preg_replace( '/\D/', '', (string) ( $row['billing_cust_id'] ?? '' ) ) : '0';
			$cid = '' === $cid ? self::by_email( (string) ( $said['email'] ?? '' ) ) : $cid;
			$rec = '' !== $cid ? ZEST_Client_Index::kept( $cid ) : array();
			if ( $rec ) {
				self::write( $cid, self::update_of( self::cut( $said ), ZEST_Away_Client::with_waiting( $cid, $rec ) ), $rec, (string) $row['billing_doc_num'], $uid );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: keeping a customer\'s details of estimate row ' . $row_id . ' stopped on ' . get_class( $e ) . '.' );
		}
	}

	/** The one customer of this site's copy with exactly this email address, '' for none or for several. */
	private static function by_email( string $email ): string {
		$email = ZEST_FreshBooks::clean_email( $email );
		$found = array();
		foreach ( '' !== $email && ZEST_Client_Index::ready() ? (array) ZEST_Client_Index::candidates( array( 'email' => $email ) ) : array() as $r ) {
			if ( strtolower( self::s( $r['email'] ?? '' ) ) === $email && 0 === (int) ( $r['vis_state'] ?? 0 ) ) {
				$found[ (string) $r['client_id'] ] = 1;
			}
		}
		return 1 === count( $found ) ? (string) array_key_first( $found ) : '';
	}

	/** Gate codes are cut before anything is compared: with one, an address would read as another every time. */
	private static function cut( array $said ): array {
		return class_exists( 'ZDZ_Sealed' ) ? array_map( static function ( $v ) { return (string) ZDZ_Sealed::cut( (string) $v ); }, $said ) : $said;
	}

	/** @param array $record the customer as they are there (or were, when it last answered) */
	private static function write( string $cid, array $fields, array $record, string $number, int $uid ): void {
		if ( ! $fields || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() ) ) {
			return;
		}
		$was = array( 'billing_doc_num' => $number );
		foreach ( ZEST_Sheet_Customer::COLUMNS as $k => $c ) {
			$was[ $c[0] ] = ZEST_Sheet_Customer::theirs( $record, $k );
		}
		$did = ZEST_Away_Client::save( $cid, self::boxes( $fields ), $was, $uid, $fields );
		if ( '' === $did ) {
			$did = ZEST_Billing_Doc::put_client( $cid, $fields ) ? 'saved' : 'not_saved';
		}
		error_log( 'Zorderz Estimates: customer id ' . $cid . ' brought up to date from estimate ' . substr( (string) preg_replace( '/[^A-Za-z0-9\-]/', '', $number ), 0, 40 ) . ' (' . implode( ', ', array_keys( $fields ) ) . '): ' . $did . '.' );
	}
}
