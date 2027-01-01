<?php
/**
 * ZEST_Usual - what a business learns by being used, for whoever works alone and has no billing system: nobody fills in a list
 * of customers or of what they do. Both are the estimates they already wrote.
 *
 *   zest_usual {}            { lines: [ { name, price } ] }   what they do most, with the price of the list or else the last one:
 *                            a tap puts it on the next estimate
 *   zest_people { q }        { people: [ { name, email, phone, street, city, state, zip, number, sure } ] }   customers whose name,
 *                            email address, or phone number begins with what is being typed. sure: it is this very number or address
 *   zest_town { city }       { state }   the state that went with this town the last time
 *
 * Read from the estimates this person may open, never a test estimate; nothing is kept beside them.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Usual {

	const ROWS   = 300;   // the newest estimates that are looked at
	const LINES  = 6;     // things on the screen at once
	const PEOPLE = 4;
	const SHORT  = 36;    // letters: more is what was said once, and no name of a service

	public static function init(): void {
		add_action( 'wp_ajax_zest_usual', array( __CLASS__, 'ajax_lines' ) );
		add_action( 'wp_ajax_zest_people', array( __CLASS__, 'ajax_people' ) );
		add_action( 'wp_ajax_zest_town', array( __CLASS__, 'ajax_town' ) );
	}

	/** Where nothing else knows the customers. */
	private static function here(): bool {
		return ZEST_Sheet::alone() && ! ZEST_FreshBooks::is_configured();
	}

	/** The newest estimates, newest first, with these columns. */
	private static function rows( int $uid, string $columns ): array {
		global $wpdb;
		$t    = ZEST_DB::estimates_table();
		$mine = '';
		$args = array();
		if ( ! ZEST_Access::is_admin_tier( $uid ) ) {
			list( $sql, $args ) = ZEST_Salesperson::mine_sql( $uid );
			$mine               = " AND ({$sql})";
		}
		$args[] = self::ROWS;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM {$t} WHERE status <> 'void'{$mine}" . ZEST_Access::real_sql() . ' ORDER BY id DESC LIMIT %d', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $columns is one of two fixed texts below; $t is ZEST_DB::estimates_table(); $mine is ZEST_Salesperson::mine_sql()'s fragment of placeholders and int-cast ids; real_sql() one of two fixed texts
	}

	private static function low( string $s ): string {
		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $s ) ), 'UTF-8' );
	}

	private static function digits( string $s ): string {
		$d = (string) preg_replace( '/\D/', '', $s );
		return 11 === strlen( $d ) && '1' === $d[0] ? substr( $d, 1 ) : $d;   // "+1 701 555 0133" is the same number
	}

	/* ------------------------------------------------------------------ what they do */

	/**
	 * The things on these estimates, those that come up most first, each with the price it had last. PURE.
	 *
	 * @param array $docs one list of line items for each estimate, newest first
	 * @return array<int,array{ name:string, price:float, times:int }>
	 */
	public static function count( array $docs ): array {
		$all = array();
		foreach ( $docs as $items ) {
			$seen = array();
			foreach ( is_array( $items ) ? $items : array() as $li ) {
				$name = is_array( $li ) && is_scalar( $li['description'] ?? null ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $li['description'] ) ) : '';
				$rate = is_array( $li ) ? (float) ( $li['unit_price'] ?? 0 ) : 0.0;
				$key  = self::low( $name );
				if ( '' === $name || $rate <= 0 || mb_strlen( $name ) > self::SHORT || ! empty( $li['is_discount'] ) || isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				if ( ! isset( $all[ $key ] ) ) {
					$all[ $key ] = array( 'name' => $name, 'price' => $rate, 'times' => 0 );
				}
				++$all[ $key ]['times'];
			}
		}
		$all = array_values( $all );   // as they were met: the newest first
		$at  = array_keys( $all );
		usort( $at, static function ( $a, $b ) use ( $all ) { return $all[ $b ]['times'] <=> $all[ $a ]['times'] ?: $a <=> $b; } );
		return array_map( static function ( $i ) use ( $all ) { return $all[ $i ]; }, $at );
	}

	/** What to offer: from the estimates, and from the price list while there are few. */
	public static function lines( int $uid ): array {
		$list = array();
		foreach ( class_exists( 'ZDZ_Setup' ) ? ZDZ_Setup::prices() : array() as $p ) {
			if ( null !== $p['price'] && $p['price'] > 0 ) {
				$list[ self::low( $p['name'] ) ] = array( 'name' => $p['name'], 'price' => (float) $p['price'] );
			}
		}
		$out = array();
		foreach ( self::count( array_map( static function ( $r ) { return json_decode( (string) ( $r['items_json'] ?? '' ), true ); }, self::rows( $uid, 'items_json' ) ) ) as $l ) {
			$k         = self::low( $l['name'] );
			$out[ $k ] = $list[ $k ] ?? array( 'name' => $l['name'], 'price' => round( $l['price'], 2 ) );   // the list's price is the one that was said on purpose
		}
		return array_slice( array_values( $out + $list ), 0, self::LINES );
	}

	/* ------------------------------------------------------------------ for whom */

	/**
	 * One entry for each customer, newest first: what one estimate does not say is filled in from an older one of the same
	 * person, who is known by the address, the number, or a whole name that nothing speaks against. PURE.
	 */
	public static function people( array $rows ): array {
		$all = array();
		foreach ( $rows as $r ) {
			$p = array( 'number' => (string) ( $r['billing_doc_num'] ?? '' ) );
			foreach ( ZEST_Known_Here::BOXES as $k => $col ) {
				$p[ $k ] = trim( (string) ( $r[ $col ] ?? '' ) );
			}
			if ( '' === $p['name'] && '' === $p['email'] && '' === $p['phone'] ) {
				continue;
			}
			$tel  = self::digits( $p['phone'] );
			$mail = strtolower( $p['email'] );
			$name = self::low( $p['name'] );
			foreach ( $all as &$o ) {
				$otel  = self::digits( $o['phone'] );
				$omail = strtolower( $o['email'] );
				$oname = self::low( $o['name'] );
				$names = '' === $name || '' === $oname || $name === $oname;
				$same  = ( '' !== $mail && $mail === $omail && $names ) || ( strlen( $tel ) >= 7 && $tel === $otel && $names )
					|| ( $name === $oname && false !== strpos( $name, ' ' ) && ( '' === $mail || '' === $omail || $mail === $omail ) && ( '' === $tel || '' === $otel || $tel === $otel ) );
				if ( $same ) {
					$moved = '' !== $o['street'] && '' !== $p['street'] && self::low( $o['street'] ) !== self::low( $p['street'] );
					foreach ( array( 'name', 'email', 'phone', 'street', 'city', 'state', 'zip' ) as $k ) {
						if ( '' === $o[ $k ] && ! ( $moved && in_array( $k, array( 'city', 'state', 'zip' ), true ) ) ) {
							$o[ $k ] = $p[ $k ];   // never the town of another street
						}
					}
					continue 2;
				}
			}
			unset( $o );
			$all[] = $p;
		}
		unset( $o );
		return $all;
	}

	/** Those whose name (any word of it), address, or number begins with what was typed. PURE. */
	public static function like( array $people, string $q ): array {
		$q    = self::low( $q );
		$tel  = self::digits( $q );
		$num  = strlen( $tel ) >= 3 && 1 !== preg_match( '/\pL|@/u', $q );
		$hits = array( array(), array() );
		if ( ! $num && mb_strlen( $q ) < 2 ) {
			return array();
		}
		foreach ( $people as $p ) {
			$name = self::low( $p['name'] );
			$mine = self::digits( $p['phone'] );
			if ( $num ? '' !== $mine && 0 === strpos( $mine, $tel ) : ( 0 === strpos( $name, $q ) || false !== strpos( $name, ' ' . $q ) || 0 === strpos( strtolower( $p['email'] ), $q ) ) ) {
				$p['sure'] = $num ? strlen( $tel ) >= 7 && $tel === $mine : ( '' !== $p['email'] && strtolower( $p['email'] ) === $q );
				$hits[ 0 === strpos( $name, $q ) || $p['sure'] ? 0 : 1 ][] = $p;
			}
		}
		return array_slice( array_merge( $hits[0], $hits[1] ), 0, self::PEOPLE );
	}

	/** Is a customer of an earlier estimate called so, by the whole name or the first one? The name as it is written there, the first one alone where there are several; or ''. */
	public static function customer_called( string $words, int $uid ): string {
		$w  = self::low( $words );
		$is = array();
		foreach ( $uid > 0 && mb_strlen( $w ) >= 2 ? self::everybody( $uid ) : array() as $p ) {
			$n = self::low( $p['name'] );
			if ( $n === $w || ( false === strpos( $w, ' ' ) && 0 === strpos( $n, $w . ' ' ) ) ) {
				$is[ $n ] = $p['name'];
			}
		}
		$one = (string) reset( $is );
		return 1 === count( $is ) ? $one : ( $is ? (string) preg_replace( '/\s.*\z/su', '', $one ) : '' );
	}

	/** The state that goes with a town, where every estimate there says the same one. PURE. */
	public static function state_of( array $people, string $city ): string {
		$city = self::low( $city );
		$is   = array();
		foreach ( $people as $p ) {
			if ( '' !== $city && '' !== $p['state'] && self::low( $p['city'] ) === $city ) {
				$is[ self::low( $p['state'] ) ] = $p['state'];
			}
		}
		return 1 === count( $is ) ? (string) reset( $is ) : '';
	}

	/* ------------------------------------------------------------------ asked by the screen */

	private static function asked(): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		return $uid;
	}

	private static function typed( string $k ): string {
		return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ), 0, 120, 'UTF-8' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- asked() checked the nonce
	}

	private static function everybody( int $uid ): array {
		if ( ! self::here() ) {
			return array();
		}
		$rows = self::rows( $uid, 'id, billing_doc_num, ' . implode( ', ', ZEST_Known_Here::BOXES ) );
		$bare = array_column( array_filter( $rows, static function ( $r ) { return '' === trim( (string) $r['customer_street'] ); } ), 'id' );
		/**
		 * Where the work of these estimates was, for those that have no address of their own: many customers are asked for it only
		 * when the job is made.
		 *
		 * @param array $found estimate id => an address on one line
		 * @param int[] $ids
		 */
		$at = $bare ? (array) apply_filters( 'zest_job_addresses', array(), $bare ) : array();
		foreach ( $rows as $k => $r ) {
			if ( ! empty( $at[ (int) $r['id'] ] ) ) {
				foreach ( self::address_parts( (string) $at[ (int) $r['id'] ] ) as $part => $v ) {
					$col               = ZEST_Known_Here::BOXES[ $part ];
					$rows[ $k ][ $col ] = '' !== trim( (string) $r[ $col ] ) ? $r[ $col ] : $v;
				}
			}
		}
		return self::people( $rows );
	}

	/** "14 Elm St, Unit 2, Fargo, ND 58102" in its parts; what has no town in it is the street, as it is. PURE. */
	public static function address_parts( string $a ): array {
		$out = array( 'street' => '', 'city' => '', 'state' => '', 'zip' => '' );
		$p   = array_values( array_filter( array_map( 'trim', explode( ',', $a ) ), 'strlen' ) );
		if ( count( $p ) > 1 && preg_match( '/\A(.*?)\s*\b(\d{4,6}(?:-\d{3,4})?)\z/u', (string) end( $p ), $m ) && 1 !== preg_match( '/\d/', $m[1] ) ) {   // a postal code at the end
			$out['zip'] = $m[2];
			array_pop( $p );
			if ( '' !== $m[1] ) {
				$p[] = $m[1];
			}
		}
		if ( count( $p ) > 1 && preg_match( '/\A(?:(.+?)\s+)?(\p{Lu}{2}|\pL[\pL .]+)\z/u', (string) end( $p ), $m ) ) {
			$short = 2 === mb_strlen( $m[2] );
			if ( '' !== $m[1] && $short ) {   // "Fargo ND"
				array_pop( $p );
				$out['city']  = $m[1];
				$out['state'] = $m[2];
			} elseif ( $short || count( $p ) > 2 ) {   // "..., Fargo, ND" and "..., Fargo, North Dakota"
				$out['state'] = (string) array_pop( $p );
			}
		}
		if ( '' === $out['city'] && count( $p ) > 1 && 1 !== preg_match( '/\d/', (string) end( $p ) ) ) {
			$out['city'] = (string) array_pop( $p );
		}
		$out['street'] = implode( ', ', $p );
		return $out;
	}

	public static function ajax_lines(): void {
		$uid  = self::asked();
		$sees = ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] );
		wp_send_json_success( array( 'lines' => $sees && self::here() ? self::lines( $uid ) : array() ) );
	}

	public static function ajax_people(): void {
		$uid = self::asked();
		wp_send_json_success( array( 'people' => self::like( self::everybody( $uid ), self::typed( 'q' ) ) ) );
	}

	public static function ajax_town(): void {
		$uid = self::asked();
		wp_send_json_success( array( 'state' => self::state_of( self::everybody( $uid ), self::typed( 'city' ) ) ) );
	}
}
