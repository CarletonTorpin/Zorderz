<?php
/**
 * ZEST_Picked - the customer a person picked from the billing system's list is the customer of the estimate they make.
 *
 *   remember()   what a search showed this person, for half an hour: only somebody who was shown a customer can name one. The
 *                admin tier may name any, and whoever has an estimate of that customer's, or began from their lead
 *   settle()     as an estimate is saved: the customer's own record fills what the estimate leaves empty, and its email address
 *                is the one the estimate goes to, so a customer whose details are kept from this person still gets it. A name
 *                on the estimate that is not that customer's name is somebody else: the pick is then not used
 *   afterwards() once the estimate is there: a customer the billing system has no email address for gets the one that was typed
 *
 *   waiting()    the same customer's estimates that still have no price: a new one may be meant for one of those (after a
 *                question; nothing here writes). An administrator's: the billing system's own too (ZEST_Picked_There).
 *                Settings: ZEST_Making::same().
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-client-index.php';
require_once __DIR__ . '/class-zest-picked-there.php';

final class ZEST_Picked {

	const SHOWN   = 'zest_shown_clients_';   // transient, with the person's id: client id => 1
	const SHOWN_S = 1800;
	const MOST    = 300;
	const OFFER   = 3;                       // estimates of the same customer that are offered at once

	/* ------------------------------------------------------------------ who may name a customer */

	/** @param array $results a search's results as they went to the screen */
	public static function remember( int $uid, array $results ): void {
		$ids = array();
		foreach ( $results as $r ) {
			$id = is_array( $r ) ? (string) preg_replace( '/\D/', '', (string) ( $r['id'] ?? '' ) ) : '';
			if ( '' !== $id && '0' !== $id ) {
				$ids[ $id ] = 1;
			}
		}
		if ( $uid <= 0 || ! $ids ) {
			return;
		}
		$had = get_transient( self::SHOWN . $uid );
		$ids = ( is_array( $had ) ? $had : array() ) + $ids;
		set_transient( self::SHOWN . $uid, count( $ids ) > self::MOST ? array_slice( $ids, -self::MOST, null, true ) : $ids, self::SHOWN_S );
	}

	public static function may_name( int $uid, string $id ): bool {
		if ( ZEST_Access::is_admin_tier( $uid ) ) {
			return true;
		}
		$shown = get_transient( self::SHOWN . $uid );
		if ( is_array( $shown ) && ! empty( $shown[ $id ] ) ) {
			return true;
		}
		$start = class_exists( 'ZEST_Lead_Queue' ) ? get_transient( ZEST_Lead_Queue::START . $uid ) : null;
		if ( is_array( $start ) && $id === (string) ( $start['client'] ?? '' ) ) {
			return true;
		}
		return ZEST_Client_Index::owns_for_client( $uid, $id );
	}

	/* ------------------------------------------------------------------ their record on the estimate */

	private static function s( $v ): string {
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/** The name on the estimate as first name(s) and surname. */
	private static function name_on( array $raw ): array {
		$c     = is_array( $raw['customer'] ?? null ) ? $raw['customer'] : array();
		$first = self::s( $c['first_name'] ?? '' );
		$last  = self::s( $c['last_name'] ?? '' );
		if ( '' !== $first . $last ) {
			return array( $first, $last );
		}
		$words = (array) preg_split( '/\s+/u', self::s( $c['name'] ?? ( $raw['customer_name'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
		$first = (string) array_shift( $words );
		return array( $first, implode( ' ', $words ) );
	}

	/** Is this name that customer's: their own, a nickname or a slip of it, or their company's? No name on the estimate is no other one. */
	public static function same_name( array $raw, array $client ): bool {
		list( $first, $last ) = self::name_on( $raw );
		if ( '' === $first . $last ) {
			return true;
		}
		$cf    = self::s( $client['fname'] ?? '' );
		$cl    = self::s( $client['lname'] ?? '' );
		$plain = static function ( string $v ): string {
			return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( $v, 'UTF-8' ) );
		};
		$typed = $plain( $first . $last );
		if ( '' === $typed || in_array( $typed, array( $plain( $cf . $cl ), $plain( self::s( $client['organization'] ?? '' ) ) ), true ) ) {
			return true;
		}
		if ( '' === $cf . $cl ) {
			return '' === self::s( $client['organization'] ?? '' );   // a record without any name says nothing against it
		}
		$fits = static function ( string $f, string $l ) use ( $cf, $cl ): bool {
			return ( '' === $l || ZEST_Client_Index::name_points( '', $cl, '', $l ) >= 5 ) && ( '' === $f || ZEST_Client_Index::name_points( $cf, '', $f, '' ) >= 5 );
		};
		return $fits( $first, $last ) || ( '' === $last && $fits( '', $first ) );   // one word may be the surname
	}

	/**
	 * An estimate about to be saved, with the customer the person picked: { raw, error, note, add_email }.
	 *   error      why it cannot be saved as it is: nothing was typed by which the customer could be found otherwise
	 *   note       what the person should know of it ('' for nothing)
	 *   add_email  the address their record there has none of (afterwards())
	 */
	public static function settle( array $raw, int $uid ): array {
		$out = array( 'raw' => $raw, 'error' => '', 'note' => '', 'add_email' => '' );
		$c   = is_array( $raw['customer'] ?? null ) ? $raw['customer'] : array();
		$id  = (string) preg_replace( '/\D/', '', self::s( $raw['billing_cust_id'] ?? ( $c['client_id'] ?? '' ) ) );
		if ( '' === $id || '0' === $id ) {
			return $out;
		}
		$typed = ZEST_FreshBooks::clean_email( $raw['customer_email'] ?? ( $c['email'] ?? '' ) );
		$drop  = static function ( string $why ) use ( &$out, $typed ): array {
			unset( $out['raw']['billing_cust_id'], $out['raw']['customer']['client_id'] );
			$out['error'] = '' === $typed ? $why : '';   // an address finds, or makes, the right customer
			return $out;
		};
		if ( ! self::may_name( $uid, $id ) ) {
			return $drop( __( 'The customer you picked is not kept any more (a search is kept for half an hour). Find the customer again and pick them.', 'zorderz' ) );
		}
		$client = ZEST_Billing_Doc::client( $id );
		if ( null === $client || ( is_array( $client ) && 0 !== (int) ( $client['vis_state'] ?? 0 ) ) ) {
			return $drop( __( 'The customer you picked is not in the billing system any more. Find the customer again, or type their email address.', 'zorderz' ) );
		}
		if ( ! is_array( $client ) ) {
			$client = ZEST_Client_Index::kept( $id );   // it does not answer just now: this site's copy
			if ( ! $client ) {
				return $out;
			}
		}
		$client = class_exists( 'ZEST_Away_Client' ) ? ZEST_Away_Client::with_waiting( $id, $client ) : $client;   // what was corrected here and is on its way there
		if ( ! self::same_name( $raw, $client ) ) {
			return $drop( __( 'The name on the estimate is not the customer you picked. Pick the customer again, or type this one\'s email address.', 'zorderz' ) );
		}
		$theirs = array(
			'phone'  => '',
			'street' => self::s( $client['p_street'] ?? '' ),
			'city'   => self::s( $client['p_city'] ?? '' ),
			'state'  => self::s( $client['p_province'] ?? '' ),
			'zip'    => self::s( $client['p_code'] ?? '' ),
		);
		foreach ( array( 'mob_phone', 'home_phone', 'bus_phone', 'p_street2' ) as $k ) {
			$v = self::s( $client[ $k ] ?? '' );
			if ( '' === $theirs['phone'] && '' !== ZEST_Client_Index::phone_key( $v ) && ( 'p_street2' !== $k || ( class_exists( 'ZEST_Contract_Address' ) && ZEST_Contract_Address::is_phone( $v ) ) ) ) {
				$theirs['phone'] = $v;
			}
		}
		foreach ( $theirs as $k => $v ) {
			if ( '' !== $v && '' === self::s( $c[ $k ] ?? '' ) && ( 'street' !== $k || '' === self::s( $c['address'] ?? '' ) ) ) {
				$c[ $k ] = $v;
			}
		}
		if ( '' === implode( '', self::name_on( $raw ) ) ) {
			$c['name'] = trim( self::s( $client['fname'] ?? '' ) . ' ' . self::s( $client['lname'] ?? '' ) );
			$c['name'] = '' !== $c['name'] ? $c['name'] : self::s( $client['organization'] ?? '' );
			$out['raw']['customer_name'] = $c['name'];
		}
		$mail = ZEST_FreshBooks::clean_email( self::s( $client['email'] ?? '' ) );
		if ( '' !== $mail ) {
			if ( '' !== $typed && $typed !== $mail ) {
				/* translators: %s: an email address */
				$out['note'] = sprintf( __( 'It goes to %s, the address the billing system has for this customer. To change that, use Correct the customer on the estimate.', 'zorderz' ), $mail );
			}
			$c['email'] = $mail;
			$out['raw']['customer_email'] = $mail;
		} else {
			$out['add_email'] = $typed;
		}
		$out['raw']['customer']        = $c;
		$out['raw']['billing_cust_id'] = $id;
		return $out;
	}

	/** Their record has no email address, and one was typed on this estimate ($row_id): it gets it. Their own word there is never written over. */
	public static function afterwards( string $client_id, string $email, int $row_id, int $uid ): void {
		if ( '' === $client_id || '' === $email ) {
			return;
		}
		$row = class_exists( 'ZEST_Away_Client' ) ? ZEST_Access::row( $row_id ) : null;
		if ( null !== $row && '' !== ZEST_Away_Client::save( $client_id, array( 'email' => $email ), array( 'customer_email' => '' ) + $row, $uid ) ) {
			return;
		}
		if ( ! ZEST_Billing_Doc::put_client( $client_id, array( 'email' => $email ) ) ) {
			error_log( 'Zorderz Estimates: the billing system did not take the email address of customer id ' . $client_id . '.' );
		}
	}

	/* ------------------------------------------------------------------ is this for one they have already? */

	/**
	 * This customer's estimates that wait for their prices and that this person may change, newest first, at most OFFER:
	 * [ { id, number, when, place, bill? } ]. bill: its number in the billing system, for one that stands only there (id 0).
	 *
	 * @param array $who { client: id in the billing system, email, street, city }
	 */
	public static function waiting( int $uid, array $who ): array {
		$rule   = ZEST_Making::same();
		$client = (string) preg_replace( '/\D/', '', self::s( $who['client'] ?? '' ) );
		$email  = ZEST_FreshBooks::clean_email( self::s( $who['email'] ?? '' ) );
		if ( $rule['days'] <= 0 || ( '' === $client && '' === $email ) ) {
			return array();
		}
		global $wpdb;
		$t     = ZEST_DB::estimates_table();
		$where = array();
		$args  = array();
		if ( '' !== $client ) {
			$where[] = 'billing_cust_id = %s';
			$args[]  = $client;
		}
		if ( '' !== $email ) {
			$where[] = 'customer_email = %s';
			$args[]  = $email;
		}
		$args[] = gmdate( 'Y-m-d H:i:s', (int) strtotime( current_time( 'mysql' ) . ' UTC' ) - $rule['days'] * 86400 );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE ( " . implode( ' OR ', $where ) . " ) AND doc_type = 'estimate' AND status IN ('created','stub','open','updated') AND sent_at IS NULL AND accepted_at IS NULL AND created_at >= %s" . ZEST_Access::real_sql() . ' ORDER BY id DESC LIMIT 60', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is $wpdb->prefix plus a fixed name; the conditions are fixed texts with placeholders; real_sql() is one of two fixed texts
		$rows   = is_array( $rows ) ? $rows : array();
		$rows   = class_exists( 'ZEST_Last_Word' ) ? ZEST_Last_Word::open_only( $rows ) : $rows;   // one that is deleted or decided in the billing system takes no lines
		if ( ZEST_Picked_There::may( $uid ) ) {
			$rows = array_merge( $rows, ZEST_Picked_There::of( $uid, '' !== $client ? $client : ZEST_Picked_There::client_of( $email ), $rule['days'] ) );
			usort( $rows, static function ( $a, $b ) { return substr( (string) $b['created_at'], 0, 10 ) <=> substr( (string) $a['created_at'], 0, 10 ); } );
		}
		$found  = array();
		$sums   = 0;
		foreach ( $rows as $r ) {
			$items = json_decode( (string) $r['items_json'], true );
			if ( ( ZEST_Doc_Renderer::row_total( $r ) > 0.004 && ! ZEST_Put_Lines::waits( $r, is_array( $items ) ? $items : array() ) ) || self::gives_away( is_array( $items ) ? $items : array() ) ) {
				continue;   // it has a price, or is free on purpose
			}
			$sums++;
			if ( ZEST_Access::may_open( $r, $uid ) ) {
				$found[] = $r + array( '_place' => self::place_of( $r, is_array( $items ) ? $items : array() ) );
			}
		}
		// Somebody with many addresses (a manager of buildings): only the ones at this address, by its house number and street.
		if ( $found && ( $sums > ZEST_Making::MANY || self::many_places( $rows, $rule['places'] ) ) ) {
			$here  = self::s( $who['street'] ?? '' );
			$found = array_filter( $found, static function ( $r ) use ( $here ) {
				return self::same_street( $here, (string) $r['customer_street'] ) || self::same_street( $here, $r['_place'] );
			} );
		}
		$out = array();
		foreach ( array_slice( array_values( $found ), 0, self::OFFER ) as $r ) {
			$out[] = array( 'id' => (int) $r['id'], 'number' => (string) $r['billing_doc_num'], 'when' => ZEST_Lists::when( $r ), 'place' => $r['_place'] ) + ( (int) $r['id'] > 0 ? array() : array( 'bill' => (string) $r['billing_doc_id'] ) );
		}
		return $out;
	}

	/** Is something on it free because an earlier purchase earned it? Then it is a real job, never one that waits for prices. */
	private static function gives_away( array $items ): bool {
		foreach ( $items as $li ) {
			if ( is_array( $li ) && ZEST_Price_Book_Lines::is_free_line( $li ) ) {
				return true;
			}
		}
		return false;
	}

	/** Where the job is, as the estimate says it: the line that says so, else the customer's street and town. */
	private static function place_of( array $row, array $items ): string {
		$k   = ZEST_Making::location_key( $items );
		$sub = null !== $k ? self::s( $items[ $k ]['sub_description'] ?? '' ) : '';
		if ( '' !== $sub ) {
			return $sub;
		}
		return implode( ', ', array_filter( array( self::s( $row['customer_street'] ?? '' ), self::s( $row['customer_city'] ?? '' ) ), 'strlen' ) );
	}

	/** @param string[] $words what such a customer's name says */
	private static function many_places( $rows, array $words ): bool {
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$name = mb_strtolower( self::s( $r['customer_name'] ?? '' ) . ' ' . self::s( $r['customer_org'] ?? '' ), 'UTF-8' );
			foreach ( $words as $w ) {
				if ( 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( mb_strtolower( $w, 'UTF-8' ), '/' ) . '(?![\p{L}\p{N}])/u', $name ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** The same house: its number, and a word of the street. */
	public static function same_street( string $a, string $b ): bool {
		$of = static function ( string $v ): array {
			$v = mb_strtolower( $v, 'UTF-8' );
			preg_match( '/\d+/', $v, $n );
			return array( $n[0] ?? '', array_filter( (array) preg_split( '/[^\p{L}]+/u', $v, -1, PREG_SPLIT_NO_EMPTY ), static function ( $w ) { return mb_strlen( $w, 'UTF-8' ) >= 3; } ) );
		};
		list( $na, $wa ) = $of( $a );
		list( $nb, $wb ) = $of( $b );
		return '' !== $na && $na === $nb && (bool) array_intersect( $wa, $wb );
	}
}
