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
		add_action( 'wp_ajax_zest_read_person', array( __CLASS__, 'ajax_read_person' ) );
		add_filter( 'zest_may_open', array( __CLASS__, 'may_open' ), 10, 3 );
		add_filter( 'zest_written_for', array( __CLASS__, 'written_for' ), 10, 4 );
	}

	/** Where nothing else knows the customers. */
	private static function here(): bool {
		return ZEST_Sheet::alone() && ! ZEST_FreshBooks::is_configured();
	}

	/** Is this where the customers are known by their estimates and visits? */
	public static function knows(): bool {
		return self::here();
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
			$k  = self::low( $l['name'] );
			$is = isset( $list[ $k ] ) || ! class_exists( 'ZEST_Own_Prices' ) ? '' : ZEST_Own_Prices::is( $l['name'] );
			$k  = '' !== $is ? self::low( (string) ( ZEST_Catalog::get( $is )['display_name'] ?? $l['name'] ) ) : $k;   // "Fix the fence" is "Fix fence" on the list
			$out[ $k ] = $out[ $k ] ?? $list[ $k ] ?? array( 'name' => $l['name'], 'price' => round( $l['price'], 2 ) );   // the list's price is the one that was said on purpose
		}
		return array_slice( array_values( $out + $list ), 0, self::LINES );
	}

	/* ------------------------------------------------------------------ for whom */

	/**
	 * One entry for each customer, newest first: what one estimate does not say is filled in from an older one of the same
	 * person, who is known by the address, the number, or a whole name that nothing speaks against. PURE.
	 *
	 * @param ?array $of filled with the rows of each: [ the place of a customer in the answer => places in $rows ]
	 */
	public static function people( array $rows, ?array &$of = null ): array {
		$all = array();
		$of  = array();
		foreach ( $rows as $at => $r ) {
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
			foreach ( $all as $who => &$o ) {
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
					$of[ $who ][] = $at;
					continue 2;
				}
			}
			unset( $o );
			$of[]  = array( $at );
			$all[] = $p;
		}
		unset( $o );
		return $all;
	}

	/**
	 * Those whose name (any word of it), address, or number begins with what was typed. sure: nobody else can be meant, by the
	 * very number or address, or by a whole name ("Riley Reed") that only one of them has. PURE.
	 */
	public static function like( array $people, string $q, int $most = self::PEOPLE ): array {
		$q    = self::low( $q );
		$tel  = self::digits( $q );
		$num  = strlen( $tel ) >= 3 && 1 !== preg_match( '/\pL|@/u', $q );
		$hits = array( array(), array() );
		if ( ! $num && mb_strlen( $q ) < 2 ) {
			return array();
		}
		$alone = ! $num && false !== strpos( $q, ' ' ) && 1 === count( array_filter( $people, static function ( $p ) use ( $q ) { return self::low( $p['name'] ) === $q; } ) );
		foreach ( $people as $p ) {
			$name = self::low( $p['name'] );
			$mine = self::digits( $p['phone'] );
			if ( $num ? '' !== $mine && 0 === strpos( $mine, $tel ) : ( 0 === strpos( $name, $q ) || false !== strpos( $name, ' ' . $q ) || 0 === strpos( strtolower( $p['email'] ), $q ) ) ) {
				$p['sure'] = $num ? strlen( $tel ) >= 7 && $tel === $mine : ( ( $alone && $name === $q ) || ( '' !== $p['email'] && strtolower( $p['email'] ) === $q ) );
				$hits[ 0 === strpos( $name, $q ) || $p['sure'] ? 0 : 1 ][] = $p;
			}
		}
		return array_slice( array_merge( $hits[0], $hits[1] ), 0, $most );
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
		return self::people( self::everybody_rows( $uid ) );
	}

	/** The estimates and the visits that say who a customer is, as rows with the boxes of a customer; visit: of a visit, what Jobs says of it. */
	public static function everybody_rows( int $uid ): array {
		if ( ! self::here() ) {
			return array();
		}
		$rows = self::rows( $uid, 'id, billing_doc_num, created_at AS at, ' . implode( ', ', ZEST_Known_Here::BOXES ) );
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
		return array_merge( $rows, self::visited( $uid ) );
	}

	/** The customers that only a visit knows yet, as rows of this app: { customer_name, ... }. For whoever sees everything here: no estimate says whose a visit is. */
	private static function visited( int $uid ): array {
		$out = array();
		if ( ! ZEST_Access::is_admin_tier( $uid ) ) {
			return $out;
		}
		/**
		 * Customers of visits without an estimate.
		 *
		 * @param array $rows { name, phone, email, address, job, estimate, what, status, when, at } of each, newest first
		 */
		foreach ( (array) apply_filters( 'zest_visit_people', array() ) as $v ) {
			$row = array( 'id' => 0, 'billing_doc_num' => '', 'at' => (string) ( $v['at'] ?? '' ), 'visit' => $v );
			foreach ( array( 'name' => (string) ( $v['name'] ?? '' ), 'phone' => (string) ( $v['phone'] ?? '' ), 'email' => (string) ( $v['email'] ?? '' ) ) + self::address_parts( (string) ( $v['address'] ?? '' ) ) as $k => $value ) {
				$row[ ZEST_Known_Here::BOXES[ $k ] ] = $value;
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Filter zest_written_for: has this customer got an estimate since then, or one that is begun? since: the site's own time, as the estimates keep it. */
	public static function written_for( $is, $name = '', $phone = '', $since = '' ): bool {
		$name = self::low( (string) $name );
		$tel  = self::digits( (string) $phone );
		foreach ( $is || '' === (string) $since ? array() : self::rows( (int) get_current_user_id(), 'customer_name, customer_phone, created_at' ) as $r ) {
			if ( (string) $r['created_at'] < (string) $since ) {
				break;   // newest first
			}
			if ( ( '' !== $name && self::low( (string) $r['customer_name'] ) === $name ) || ( strlen( $tel ) >= 7 && self::digits( (string) $r['customer_phone'] ) === $tel ) ) {
				return true;
			}
		}
		return $is || ( '' !== $name && in_array( $name, array_map( static function ( $r ) { return self::low( $r['name'] ); }, self::begun( (int) get_current_user_id() ) ), true ) );
	}

	/** What one person has begun to write and not saved: the readings that wait for them, newest first. */
	public static function begun( int $uid ): array {
		return array_values( array_filter( self::here() ? ZEST_Readings::mine( $uid ) : array(), static function ( $r ) {
			return 'done' === $r['status'] && '' === $r['mode'] && '' === $r['twin'];   // twin: an estimate was made for them since
		} ) );
	}

	/** Filter zest_may_open: is this an estimate that this person may open? */
	public static function may_open( $may, $id = 0, $uid = 0 ): bool {
		$row = (int) $id > 0 ? ZEST_Access::row( (int) $id, (int) $uid ) : null;
		return is_array( $row ) ? ZEST_Access::may_open( $row, (int) $uid ) : (bool) $may;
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

	/**
	 * A customer's words, as New estimate reads them: who wrote, and what it is about. For a visit that is booked, where nobody
	 * needs a price.
	 */
	public static function ajax_read_person(): void {
		$uid   = self::asked();
		$words = isset( $_POST['words'] ) && is_string( $_POST['words'] ) ? mb_substr( sanitize_textarea_field( ZEST_Any_Words::mails( (string) wp_unslash( $_POST['words'] ) ) ), 0, 2000, 'UTF-8' ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- sanitize_textarea_field() around it: mails() only keeps an address in pointed brackets from being cut out as a tag; asked() checked the nonce
		wp_send_json_success( '' !== trim( $words ) && self::here() ? self::read_person( $words, $uid ) : array( 'person' => null, 'what' => '' ) );
	}

	/** @return array{ person: array{name:string,email:string,phone:string,street:string,city:string,state:string,zip:string}, what:string } */
	public static function read_person( string $words, int $uid ): array {
		$words = ZEST_Any_Words::phone_numbers( ZEST_Any_Words::plain( $words ) );
		$words = (string) preg_replace( '/\A\s*(?:missed\s+call|voice\s?mail|(?:phone\s+)?call|text(?:\s+message)?|sms|message|e-?mail)\s+from:?\s+(?=\pL)/iu', '', $words );   // "Missed call from Riley Reed (701) 555-0133"
		$codes = array();
		if ( class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'apart' ) ) {
			list( $words, $codes ) = ZDZ_Sealed::apart( $words );   // what opens the gate goes back into the box as it was said, and is kept with the visit (ZJOB_Book). Read as a part of the work it would be cut out, and lost
		}
		if ( preg_match( '/\A\s*(\pL[\pL\'\x{2019}\-]+)\s*,\s*(\pL[\pL\'\x{2019}\-]+)\s*\z/u', $words, $m ) && ZEST_Typed_Whose::surely( $m[2] . ' ' . $m[1] ) ) {
			$words = $m[2] . ' ' . $m[1];   // "Reed, Riley"
		}
		$say  = self::begins_with( $words );   // in a box that asks who it is for, what stands first is a name, however it was typed
		if ( '' !== $say['name'] ) {
			$call  = (string) preg_replace( '/\A(?:mr|mrs|ms|miss|dr)\.?\s+/iu', '', $say['name'] );
			$call  = (string) strtok( $call, ' ' );
			$words = 'This is ' . ( preg_match( '/\A(?!The\z)\p{Lu}\p{Ll}[\pL\'\-]*\z/u', $call ) ? $call : 'Somebody' ) . '. ' . $say['rest'];   // and what follows is theirs: a town behind a street, and what they want
		}
		ZEST_Any_Words::$visit = true;
		$got                   = ( new ZEST_Estimate_Engine() )->plain( $words, array( 'user_id' => $uid, 'is_new_estimate' => true ) );
		ZEST_Any_Words::$visit = false;
		$who                   = array_map( 'strval', (array) ( $got['estimate']['customer'] ?? array() ) ) + array_fill_keys( array_keys( ZEST_Known_Here::BOXES ), '' );
		foreach ( array( 'name', 'phone', 'email' ) as $k ) {
			$who[ $k ] = '' !== $say[ $k ] ? $say[ $k ] : $who[ $k ];
		}
		$what = array();
		if ( '' === $say['name'] && '' !== $who['name'] && ! self::may_be_called( $who['name'] ) ) {
			$what[]      = $who['name'];   // "gate won't close": nobody is called so
			$who['name'] = '';
		}
		$day = '(?:(?:mon|tues|wednes|thurs|fri|satur|sun)days?|today|tomorrow|mornings?|afternoons?|evenings?|any\s?time)\s+(?:is|are|would|works?|suits?|at|after|before|around|or|and|mornings?|afternoons?|evenings?|please|best|only)\b';
		foreach ( (array) ( $got['estimate']['line_items'] ?? array() ) as $li ) {
			$w = trim( (string) preg_replace( '/\A' . $day . '[^,;]*?(?:[,;]|\s-\s)\s*/iu', '', trim( (string) ( $li['description'] ?? '' ) ) ) );   // "tuesday mornings are best, sink drips"
			if ( '' === $who['name'] && ! empty( $li['maybe_name'] ) && self::may_be_called( $w ) ) {
				$who['name'] = $w;
				continue;
			}
			if ( '' !== $w && 1 !== preg_match( '/\A' . $day . '/iu', $w ) ) {   // "Thursday works best" is no work
				$n      = (float) ( $li['quantity'] ?? 1 );
				$much   = $n > 1 ? ZEST_Typed_Sums::measured( $w, $n ) : '';   // "Gutters (40 ft)"
				$w      = '' !== $much ? $much : (string) preg_replace( '/ \(per [a-z ]+\)\z/', '', $w );
				$what[] = $n > 1 && '' === $much ? rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' ) . ' ' . ( preg_match( '/\A\p{Lu}\p{Ll}/u', $w ) ? mb_strtolower( mb_substr( $w, 0, 1 ) ) . mb_substr( $w, 1 ) : $w ) : $w;   // "3 shelves"
			}
		}
		foreach ( ZEST_Any_Words::ready( $words )['rest'] as $w ) {   // "I have a hole in the hallway": no line of an estimate, and good to know on the way there
			$w = trim( (string) preg_replace( '/\A(?:(?:i|we)(?:\'?ve)?\s+(?:have|got|had)\s+(?:got\s+)?|there(?:\'?s|\s+is|\s+are)\s+)(?:an?\s+|the\s+|some\s+)?(?=\pL|\d)/iu', '', trim( $w ) ), " \t,.;:!?-" );
			if ( '' !== $w && 1 !== preg_match( '/\A' . $day . '/iu', $w ) ) {
				$what[] = $w;
			}
		}
		foreach ( (array) ( $got['rejected'] ?? array() ) as $r ) {
			$w = trim( (string) $r['text'] );
			if ( '' === $who['name'] && ! empty( $r['maybe_name'] ) && self::may_be_called( $w ) ) {
				$who['name'] = $w;
			} elseif ( '' !== $w && 0 !== strcasecmp( $w, $who['name'] ) && 1 !== preg_match( '/\A' . $day . '/iu', $w ) ) {
				$what[] = $w;   // nothing that was said gets lost
			}
		}
		if ( '' === $say['name'] && '' === $who['city'] && '' !== $who['name'] && '' !== $who['street'] && preg_match( '/' . preg_quote( $who['street'], '/' ) . '\.?\s*,?\s*' . preg_quote( $who['name'], '/' ) . '/iu', $words ) ) {
			$who['city'] = $who['name'];   // "14 Elm St, Fargo. Look at the gate": nobody is named, so the box for the name stays open
			$who['name'] = '';
		}
		$what = array_map( static function ( string $w ): string { return mb_strtoupper( mb_substr( $w, 0, 1 ) ) . mb_substr( $w, 1 ); }, array_merge( $what, $codes ) );
		return array( 'person' => array_intersect_key( $who, ZEST_Known_Here::BOXES ), 'what' => implode( ', ', $what ) );
	}

	/** In a box that asks who it is for, one word that is no work is a name; of more words, one has to look like it. */
	private static function may_be_called( string $w ): bool {
		if ( false === strpos( trim( $w ), ' ' ) ) {
			return ! ZEST_Any_Words::is_work( $w );
		}
		return ZEST_Typed_Whose::somebody_in_front( $w ) || ( 1 === preg_match( '/\A(?:\p{Lu}[\pL\'\x{2019}.\-]*\s*)+\z/u', $w ) && ! ZEST_Typed_Whose::just_a_thing( $w ) );
	}

	/**
	 * "Riley Reed 701 555 0133 gate won't close", "701 555 0133 riley, gate", "Riley Reed, the gate", "Oak Street Cafe 22 Oak Ave door
	 * sticks", "Nguyen sink drips": { name, phone, email, rest }, or a name of '' where the words begin in another way. PURE.
	 */
	public static function begins_with( string $words ): array {
		$own  = '(?<own>' . ZEST_Typed_Estimate::MAIL . '|' . ZEST_Typed_Estimate::PHONE . ')(?!\d)';
		$name = '(?<name>\pL[\pL\'\x{2019}\-]+(?:\h+\pL[\pL\'\x{2019}.\-]*)?)';
		$out  = array( 'name' => '', 'phone' => '', 'email' => '', 'rest' => '' );
		$some = '(?:\pL[\pL\'\x{2019}.\-]*|&)(?:\h+(?:\pL[\pL\'\x{2019}.\-]*|&)){1,5}?';
		if ( preg_match( '/\A\s*(' . $some . ')(?:\h*[,:;]\s*|\h+(?:\-|\((?!\d{3}\)))?\h*)' . $own . '(?<rest>.*)\z/su', $words, $m ) && ZEST_Typed_Whose::somebody_in_front( $m[1] ) ) {
			$of = array( $m[1], $m['rest'] );   // "Mrs. Adeyemi 701 555 0133 sink drips"
			$out[ false !== strpos( $m['own'], '@' ) ? 'email' : 'phone' ] = trim( $m['own'] );
		} else {
			$street = ZEST_Typed_Address::take( $words, 0, true )['street'];
			$front  = '' !== $street ? ZEST_Typed_Whose::front( $words, $street ) : '';
			$of     = '' !== $front && 0 === strpos( ltrim( $words ), $front ) && ZEST_Typed_Whose::somebody_in_front( $front ) ? array( $front, substr( ltrim( $words ), strlen( $front ) ) ) : ZEST_Typed_Whose::right_before( $words, true );
		}
		if ( $of ) {
			$out['name'] = ZEST_Any_Words::as_a_name( trim( $of[0] ) );
			$out['rest'] = trim( (string) preg_replace( '/\A(?:at\s+|(?:he|she|they)?\s*(?:wants?|needs?|has|asks?\s+for)\s+)(?=\pL|\d)/iu', '', trim( $of[1], " \t\n\r,.;:)-" ) ) );
			return $out;
		}
		$ok   = preg_match( '/\A\s*' . $name . '(?:[\s,:;\-]|\((?!\d{3}\)))+' . $own . '(?<rest>.*)\z/su', $words, $m )
			|| preg_match( '/\A[\s(]*' . $own . '[\s,:;)\-]+' . $name . '(?=\s*(?:[,.;:\n\-]|\z))(?<rest>.*)\z/su', $words, $m )
			|| ( mb_strlen( $words ) <= 90 && preg_match( '/\A\s*' . $name . '\s*[,:](?<own>)\s*(?<rest>\S.*)\z/su', $words, $m ) && 1 !== preg_match( '/\A\p{Lu}[\pL.\']*\s*\z/u', $m['rest'] ) );   // "Reed, Riley" stays as it is
		if ( ! $ok || ! ZEST_Any_Words::may_be_a_name( $m['name'] ) || 1 === preg_match( '/\A(?:hi|hello|hey|dear|good|call|text|phone|cell|mobile|number|from|for|new|old|customer|client|the|my|our|a|an|(?:(?:full|first|last|your|contact)\s+)?name|e-?mail|message|subject|address|service|comments?|date)\b/iu', $m['name'] ) ) {
			return $out;
		}
		$out['name'] = ZEST_Any_Words::as_a_name( trim( $m['name'] ) );
		$out['rest'] = trim( (string) preg_replace( '/\A(?:he|she|they)?\s*(?:wants?|needs?|has|asks?\s+for)\s+(?=\pL|\d)/iu', '', trim( $m['rest'], " \t\n\r,.;:)-" ) ) );
		if ( '' !== $m['own'] ) {
			$out[ false !== strpos( $m['own'], '@' ) ? 'email' : 'phone' ] = trim( $m['own'] );
		}
		return $out;
	}

	public static function ajax_town(): void {
		$uid = self::asked();
		wp_send_json_success( array( 'state' => self::state_of( self::everybody( $uid ), self::typed( 'city' ) ) ) );
	}
}
