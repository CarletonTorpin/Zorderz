<?php
/**
 * ZEST_Desk_Customer - the Document desk's part about the customer: every field a document keeps, how each is cleaned, and
 * finding a customer the business already has in this site's own copy of the billing system's client list
 * (ZEST_Client_Index; the billing system itself is never asked).
 *
 * Who sees what in a look-up is Estimates' own rule: below its administrator tier a person sees a customer's contact only
 * for the whole email or phone they typed, or a customer one of their own estimates is for; anyone else only as a name and
 * a town, and only when the name searched for matches. Here the rule is applied before anything is ranked or cut to a
 * handful, and with one read of the person's own customers whatever was typed, so neither the answer, its order nor the
 * number of reads tells anything about a customer they may not see.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Customer {

	/* ------------------------------------------------------------------ the customer on a document */

	/** A full name as Estimates splits it: the first word, and the rest. */
	private static function split_name( string $name ): array {
		$parts = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
		$parts = is_array( $parts ) ? $parts : array();
		return array(
			self::mb_cut( (string) ( $parts[0] ?? '' ), self::CUSTOMER_FIELDS['first'] ),
			self::mb_cut( implode( ' ', array_slice( $parts, 1 ) ), self::CUSTOMER_FIELDS['last'] ),
		);
	}

	/** The team's note about the customer: several lines kept (every kind of line break is one), the rest cleaned as line() does. */
	private static function note_text( $v ): string {
		$v = str_replace( array( "\r\n", "\r", "\x0B", "\f", "\u{0085}", "\u{2028}", "\u{2029}" ), "\n", is_scalar( $v ) ? (string) $v : '' );
		$v = str_replace( "\t", ' ', $v );
		$v = self::tags_in_flags_only( (string) preg_replace( '/(?:(?!\n)' . self::INVISIBLE . ')+/u', '', $v ) );
		return self::mb_cut( trim( $v ), self::CUSTOMER_FIELDS['note'] );
	}

	/**
	 * The customer from the form, cleaned: every field to its limit; `name` worked out (first and last, else the company).
	 * Ends the request without any of the three, or with an email that is not one.
	 */
	private static function customer_from( string $raw ): array {
		$c   = json_decode( $raw, true );
		$c   = is_array( $c ) ? $c : array();
		$out = array();
		foreach ( self::CUSTOMER_FIELDS as $k => $max ) {
			$v = $c[ $k ] ?? '';
			if ( is_scalar( $v ) && in_array( $k, self::NO_JOINERS, true ) ) {
				$v = str_replace( array( "\u{200C}", "\u{200D}" ), '', (string) $v );
			}
			$out[ $k ] = 'note' === $k ? self::note_text( $v ) : self::line( $v, $max );
		}
		if ( '' === $out['first'] . $out['last'] . $out['company'] ) {
			list( $out['first'], $out['last'] ) = self::split_name( $out['name'] );
		}
		$out['name'] = trim( $out['first'] . ' ' . $out['last'] );   // never cut: first and last are at their limits
		if ( '' === $out['name'] ) {
			$out['name'] = $out['company'];
		}
		if ( '' === $out['name'] ) {
			self::fail( __( 'Type the customer\'s first or last name, or the company.', 'zorderz' ) );
		}
		if ( '' !== $out['email'] ) {
			$e = sanitize_email( $out['email'] );
			if ( ! is_email( $e ) ) {
				self::fail( __( 'The customer\'s email does not look right. Check it, or leave it empty for now.', 'zorderz' ) );
			}
			$out['email'] = $e;
		}
		return $out;
	}

	/** A body's customer with every field, whatever it holds. */
	private static function customer_of( array $cust ): array {
		$out = array();
		foreach ( self::CUSTOMER_FIELDS as $k => $max ) {
			$v         = $cust[ $k ] ?? '';
			$out[ $k ] = is_scalar( $v ) ? (string) $v : '';
		}
		return $out;
	}

	/** An Estimates row's customer columns as the desk's customer, gate codes cut. */
	private static function customer_of_row( array $row ): array {
		$out         = array_fill_keys( array_keys( self::CUSTOMER_FIELDS ), '' );
		$out['name'] = self::cut( self::line( $row['customer_name'] ?? '', 200 ) );
		list( $out['first'], $out['last'] ) = self::split_name( $out['name'] );
		foreach ( array( 'email', 'phone', 'street', 'city', 'state', 'zip' ) as $k ) {
			$out[ $k ] = self::cut( self::line( $row[ 'customer_' . $k ] ?? '', self::CUSTOMER_FIELDS[ $k ] ) );
		}
		$out['tax_no']  = self::cut( self::line( $row['customer_tax_no'] ?? '', self::CUSTOMER_FIELDS['tax_no'] ) );
		$out['company'] = self::cut( self::line( $row['customer_org'] ?? '', 200 ) );
		if ( self::org_is_name( $out['company'], $out['first'], $out['last'] ) ) {
			$out['company'] = '';
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the customer picked from the books */

	/** The client ids the look-up showed this person less than OFFERED_S ago: id => when. */
	private static function offered( int $uid ): array {
		$kept = get_transient( self::OFFERED . $uid );
		$out  = array();
		foreach ( is_array( $kept ) ? $kept : array() as $id => $at ) {
			if ( is_int( $at ) && $at <= time() + 60 && time() - $at <= self::OFFERED_S ) {
				$out[ (string) $id ] = $at;
			}
		}
		return $out;
	}

	private static function remember_offered( int $uid, array $ids ): void {
		$kept = self::offered( $uid );
		foreach ( $ids as $id ) {
			unset( $kept[ (string) $id ] );
			$kept[ (string) $id ] = time();   // the newest last
		}
		set_transient( self::OFFERED . $uid, array_slice( $kept, -300, null, true ), self::OFFERED_S );
	}

	/** Is a client's organization only their own name ("First Last", "Last, First"), as billing systems often keep it? */
	private static function org_is_name( string $org, string $first, string $last ): bool {
		if ( ! class_exists( 'ZEST_Client_Index' ) ) {
			return false;
		}
		$k = ZEST_Client_Index::key( $org );
		return '' !== $k && ( ZEST_Client_Index::key( $first . $last ) === $k || ZEST_Client_Index::key( $last . $first ) === $k );
	}

	/**
	 * The billing system's client picked for this document, as kept ('' when it is dropped): only an id the index holds as a
	 * live client, and only while the customer still looks like that client (the email, the last name, the whole name or the
	 * company is the index's). A new pick ($fresh) must also be one the look-up showed this person, and needs Estimates; a pick
	 * kept unchanged was checked when it was made. Never asks the billing system.
	 */
	private static function picked_client( string $raw, array $customer, int $uid, bool $fresh = true ): string {
		$raw = trim( $raw );
		if ( ! preg_match( '/^[1-9]\d{0,17}\z/', $raw ) || ! class_exists( 'ZEST_Client_Index' ) ) {
			return '';
		}
		$admin = self::estimates_admin_tier( $uid );
		if ( $fresh && ( ! self::has_estimates( $uid ) || ( ! $admin && ! isset( self::offered( $uid )[ $raw ] ) ) ) ) {
			return '';
		}
		$row = self::index_rows( array( $raw ) )[ $raw ] ?? null;
		if ( ! is_array( $row ) || 0 !== (int) ( $row['vis_state'] ?? 1 ) || ! self::not_test( array( ZEST_Client_Index::client_from_row( $row ) ), $uid ) ) {
			return '';
		}
		// The index's values cleaned exactly as the look-up filled them, so a pick saved as filled is compared with what was filled.
		$norm = static function ( $s ) {
			return self::lower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) ) );
		};
		$org   = (string) ( $row['organization'] ?? '' );
		$first = self::cut( self::line( $row['fname'] ?? '', self::CUSTOMER_FIELDS['first'] ) );
		$last  = self::cut( self::line( $row['lname'] ?? '', self::CUSTOMER_FIELDS['last'] ) );
		$pairs = array(
			array( self::line( $row['email'] ?? '', self::CUSTOMER_FIELDS['email'] ), $customer['email'] ?? '' ),
			array( $last, $customer['last'] ?? '' ),
			array( $first . ' ' . $last, ( $customer['first'] ?? '' ) . ' ' . ( $customer['last'] ?? '' ) ),
		);
		// The company counts only for a client this person sees in full (else the kept-or-dropped answer would test a guess),
		// and only when it is a company and not the client's own name.
		$typed = ZEST_Client_Index::phone_key( $customer['phone'] ?? '' );
		$full  = $admin || ( '' !== $typed && in_array( $typed, ZEST_Client_Index::phones_of( ZEST_Client_Index::client_from_row( $row ) ), true ) ) || isset( self::owned_set( $uid )[ $raw ] );
		if ( $full && '' !== ZEST_Client_Index::key( $org ) && ! self::org_is_name( $org, (string) ( $row['fname'] ?? '' ), (string) ( $row['lname'] ?? '' ) ) ) {
			$pairs[] = array( self::cut( self::line( $org, self::CUSTOMER_FIELDS['company'] ) ), $customer['company'] ?? '' );
		}
		foreach ( $pairs as $p ) {
			$theirs = $norm( $p[0] );
			if ( '' !== $theirs && $theirs === $norm( $p[1] ) ) {
				return $raw;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ the look-up */

	/** The clients one of this person's own estimates is for, read once whatever was typed: id => true. */
	private static function owned_set( int $uid ): array {
		if ( $uid <= 0 || ! class_exists( 'ZEST_DB' ) || ! class_exists( 'ZEST_Salesperson' ) ) {
			return array();
		}
		global $wpdb;
		list( $mine, $args ) = ZEST_Salesperson::mine_sql( $uid );
		$t   = ZEST_DB::estimates_table();
		$out = array();
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT billing_cust_id FROM {$t} WHERE billing_cust_id <> '' AND {$mine}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $t is $wpdb->prefix plus a fixed name, $mine is ZEST_Salesperson::mine_sql()'s fixed text with its placeholders, filled from $args
		foreach ( (array) $ids as $id ) {
			if ( 1 === preg_match( '/^[1-9]\d{0,17}\z/', trim( (string) $id ) ) ) {
				$out[ trim( (string) $id ) ] = true;
			}
		}
		return $out;
	}

	/** Test customers of an account in Privacy View are nobody else's (when the index knows them). */
	private static function not_test( array $clients, int $uid ): array {
		return method_exists( 'ZEST_Client_Index', 'drop_test_clients' ) ? (array) ZEST_Client_Index::drop_test_clients( $clients, $uid ) : $clients;
	}

	/** The index's rows for these client ids: id => row (one query). */
	private static function index_rows( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ), static function ( $i ) {
			return 1 === preg_match( '/^[1-9]\d{0,17}\z/', $i );
		} ) ) );
		if ( ! $ids || ! ZEST_Client_Index::maybe_install() ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZEST_Client_Index::table() . ' WHERE client_id IN ( ' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ' )', $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table name is $wpdb->prefix plus a fixed name; one %s per id is written in
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) (int) $r['client_id'] ] = $r;
		}
		return $out;
	}

	/** The WHERE part that keeps a search to this person's own clients: [ sql, ids ], or null when they have none. */
	private static function own_clients_sql( array $owned ): ?array {
		$ids = array_map( 'intval', array_keys( $owned ) );
		return $ids ? array( ' AND client_id IN ( ' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ' )', $ids ) : null;
	}

	/**
	 * Index rows whose email holds the part typed ($column email, 5 characters at least), or whose organization holds the
	 * company typed ($column okey, 2 letters at least): at most 50. Below the administrator tier only the person's own
	 * clients are searched at all.
	 */
	private static function rows_holding( string $column, string $part, bool $admin, array $owned ): array {
		$own = $admin ? array( '', array() ) : self::own_clients_sql( $owned );
		if ( null === $own || strlen( $part ) < ( 'email' === $column ? 5 : 2 ) ) {
			return array();
		}
		global $wpdb;
		$col  = 'email' === $column ? 'email' : 'okey';
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . ZEST_Client_Index::table() . " WHERE vis_state = 0 AND {$col} LIKE %s" . $own[0] . " ORDER BY ( {$col} = %s ) DESC, client_id DESC LIMIT 50", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is $wpdb->prefix plus a fixed name, $col is one of two fixed names, $own[0] is own_clients_sql()'s fixed text with one %d per id
			array_merge( array( '%' . $wpdb->esc_like( $part ) . '%' ), $own[1], array( $part ) )
		), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One search of the index for $p { fname, lname, email, phone }, ranked by Estimates' own ranking: each row with the key
	 * `_withheld` when this person may see only its name and town. null when the index could not answer. The clients seen in
	 * full are found and ranked by all that was typed; the others by the name alone, in a search of their own, so nothing
	 * about a contact they are not shown decides whether they are listed or where they stand.
	 */
	private static function ranked( array $p, int $uid, bool $admin, array $owned ): ?array {
		$rows = ZEST_Client_Index::candidates( $p );
		if ( null === $rows ) {
			return null;
		}
		$email = strtolower( trim( $p['email'] ) );
		$phone = ZEST_Client_Index::phone_key( $p['phone'] );
		$full  = array();
		foreach ( $rows as $r ) {
			$c  = ZEST_Client_Index::client_from_row( $r );
			$id = (string) $c['id'];
			if ( $admin || isset( $owned[ $id ] ) || ( '' !== $email && strtolower( trim( $c['email'] ) ) === $email )
				|| ( '' !== $phone && in_array( $phone, ZEST_Client_Index::phones_of( $c ), true ) ) ) {
				$full[ $id ] = $c;
			}
		}
		$named = array( 'email' => '', 'phone' => '' ) + $p;
		$other = array();
		if ( ! $admin && '' !== $p['fname'] . $p['lname'] ) {
			$rows = '' === $p['email'] . $p['phone'] ? $rows : ZEST_Client_Index::candidates( $named );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$c = ZEST_Client_Index::client_from_row( $r );
				if ( ! isset( $full[ (string) $c['id'] ] ) && ZEST_Client_Index::name_points( $c['fname'], $c['lname'], $p['fname'], $p['lname'] ) >= 5 ) {
					$other[ (string) $c['id'] ] = array_merge( $c, array( 'email' => '', 'mob_phone' => '', 'home_phone' => '', 'bus_phone' => '', 'p_street2' => '' ) );
				}
			}
		}
		$out = array();
		foreach ( array( array( $full, $p, false ), array( $other, $named, true ) ) as $set ) {
			foreach ( ZEST_Client_Index::rank( self::not_test( $set[0], $uid ), $set[1] ) as $f ) {
				$out[] = array( '_withheld' => $set[2] ) + $f;
			}
		}
		return $out;
	}

	/** What the look-up answers to nobody's list: ready or not, and why. */
	private static function no_clients( array $why ): void {
		self::answer( $why + array( 'clients' => array() ) );
	}

	/**
	 * zest_desk_clients: up to CLIENTS_MAX customers already in the books, for what is typed in first, last, company, email
	 * and phone (2 characters at least in one of them; an email from 5), or in q (a name). A whole email or phone is
	 * matched as such; part of an email, and a company, only among customers this person sees in full.
	 */
	public static function ajax_clients(): void {
		$uid = self::gate();
		if ( ! self::has_estimates( $uid ) ) {
			self::no_clients( array( 'ready' => false, 'allowed' => false ) );   // the client list is Estimates'
		}
		if ( ! class_exists( 'ZEST_Client_Index' ) || ! ZEST_Client_Index::ready() ) {
			self::no_clients( array( 'ready' => false ) );
		}
		$bare  = static function ( string $k, int $max ) {
			return self::line( str_replace( array( "\u{200C}", "\u{200D}" ), '', self::arg( $k, $max ) ), $max );
		};
		$typed = strtolower( $bare( 'email', 200 ) );
		$whole = '' !== $typed && is_email( $typed );
		$ask   = array(
			'first'   => self::line( self::arg( 'first', 100 ), 100 ),
			'last'    => self::line( self::arg( 'last', 200 ), 200 ),
			'company' => self::line( self::arg( 'company', 200 ), 200 ),
			'email'   => self::mb_len( $typed ) >= 5 ? $typed : '',
			'phone'   => $bare( 'phone', 50 ),
		);
		if ( ! array_filter( $ask, static function ( $v ) {
			return self::mb_len( $v ) >= 2;
		} ) ) {
			$q = self::line( self::arg( 'q', 100 ), 100 );
			if ( self::mb_len( $q ) < 2 ) {
				self::no_clients( array( 'ready' => true ) );
			}
			$words        = (array) preg_split( '/\s+/u', $q );
			$ask['first'] = count( $words ) > 1 ? (string) $words[0] : '';
			$ask['last']  = (string) end( $words );
		}
		$minute = 'zest_desk_clients_' . $uid . '_' . gmdate( 'YmdHi' );
		$n      = (int) get_transient( $minute ) + 1;
		set_transient( $minute, $n, 120 );
		if ( $n > self::CLIENTS_PER_MIN ) {
			self::no_clients( array( 'ready' => true, 'limited' => true ) );
		}

		// Every form of the name is always asked, in one fixed order: a whole name typed into First as typed, then split; a last
		// name of several words whole, then its last word.
		$base  = array( 'email' => $whole ? $ask['email'] : '', 'phone' => $ask['phone'] );
		$names = array();
		if ( '' === $ask['last'] && false !== strpos( $ask['first'], ' ' ) ) {
			$names[]                            = array( $ask['first'], '' );
			list( $ask['first'], $ask['last'] ) = self::split_name( $ask['first'] );
		}
		$names[] = array( $ask['first'], $ask['last'] );
		if ( false !== strpos( $ask['last'], ' ' ) ) {
			$words   = (array) preg_split( '/\s+/u', $ask['last'] );
			$names[] = array( $ask['first'], (string) end( $words ) );
		}
		$admin = self::estimates_admin_tier( $uid );
		$owned = $admin ? array() : self::owned_set( $uid );
		$found = array();
		foreach ( $names as $nm ) {
			$p = $base + array( 'fname' => $nm[0], 'lname' => $nm[1] );
			if ( '' === $p['fname'] . $p['lname'] . $p['email'] . $p['phone'] ) {
				continue;
			}
			$r = self::ranked( $p, $uid, $admin, $owned );
			if ( null === $r ) {
				self::no_clients( array( 'ready' => false ) );   // the index could not answer just now
			}
			foreach ( $r as $c ) {
				$id = (string) (int) $c['id'];
				if ( ! isset( $found[ $id ] ) || ( $found[ $id ] && ! $c['_withheld'] ) ) {
					$found[ $id ] = $c['_withheld'];
				}
			}
		}
		$more = array_merge(
			$whole ? array() : self::rows_holding( 'email', $ask['email'], $admin, $owned ),
			self::rows_holding( 'okey', ZEST_Client_Index::key( $ask['company'] ), $admin, $owned )
		);
		foreach ( self::not_test( array_map( array( 'ZEST_Client_Index', 'client_from_row' ), $more ), $uid ) as $c ) {
			$found += array( (string) (int) $c['id'] => false );
		}
		$found = array_slice( $found, 0, self::CLIENTS_MAX, true );
		$rows  = self::index_rows( array_keys( $found ) );
		$out   = array();
		foreach ( $found as $id => $withheld ) {
			if ( isset( $rows[ $id ] ) ) {
				$out[] = self::client_answer( $rows[ $id ], $withheld );
			}
		}
		self::remember_offered( $uid, array_column( $out, 'id' ) );
		self::answer( array( 'ready' => true, 'clients' => $out ) );
	}

	/** One customer of the look-up in the desk's names, every field the index has; withheld: the name and the town only. */
	private static function client_answer( array $row, bool $withheld ): array {
		$get     = static function ( string $col, int $max ) use ( $row ) {
			return self::cut( self::line( $row[ $col ] ?? '', $max ) );
		};
		$first   = $get( 'fname', self::CUSTOMER_FIELDS['first'] );
		$last    = $get( 'lname', self::CUSTOMER_FIELDS['last'] );
		$company = $withheld || self::org_is_name( (string) ( $row['organization'] ?? '' ), (string) ( $row['fname'] ?? '' ), (string) ( $row['lname'] ?? '' ) ) ? '' : $get( 'organization', self::CUSTOMER_FIELDS['company'] );
		// Some books keep the phone on the second address line: then it is the phone when there is no mobile, never an address.
		$second = (string) ( $row['p_street2'] ?? '' );
		$is_tel = '' !== $second && class_exists( 'ZEST_Contract_Address' ) && ZEST_Contract_Address::is_phone( $second );
		$name   = trim( $first . ' ' . $last );
		$shown  = static function ( string $v ) use ( $withheld ) {
			return $withheld ? '' : $v;
		};
		return array(
			'id'         => (string) (int) $row['client_id'],
			'name'       => '' !== $name ? $name : $company,
			'first'      => $first,
			'last'       => $last,
			'company'    => $company,
			'email'      => $shown( self::line( $row['email'] ?? '', 200 ) ),
			'phone'      => $shown( self::line( '' !== (string) ( $row['mob_phone'] ?? '' ) ? $row['mob_phone'] : ( $is_tel ? $second : '' ), 50 ) ),
			'phone_home' => $shown( self::line( $row['home_phone'] ?? '', 50 ) ),
			'phone_work' => $shown( self::line( $row['bus_phone'] ?? '', 50 ) ),
			'street'     => $shown( $get( 'p_street', 200 ) ),
			'street2'    => $is_tel ? '' : $shown( $get( 'p_street2', 200 ) ),
			'city'       => $get( 'p_city', 100 ),
			'state'      => $get( 'p_province', 50 ),
			'zip'        => $get( 'p_code', 20 ),
			'withheld'   => $withheld,
		);
	}
}
