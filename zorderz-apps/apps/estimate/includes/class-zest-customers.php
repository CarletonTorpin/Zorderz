<?php
/**
 * ZEST_Customers - the customers of somebody who works alone. Nobody types them in: every estimate and every booked visit says who
 * it is for, and this puts together what belongs to one person (ZEST_Usual::people()).
 *
 *   zest_customer_find   those whose name, number, or address begins with what was typed, for the search on home
 *   zest_customers       all of them, newest first
 *   zest_customer        one: how to reach them, their estimates, invoices, and visits, what came in, and what is owed
 *   filter zdz_business_so_far   how many there are, and what came in, for home
 *
 * A customer has no row of their own, so they are named by the newest thing that is theirs: "e12" an estimate, "j7" a visit.
 * The screen is assets/js/customers.js.
 *
 * @package Zorderz\Estimates
 */

defined( 'ABSPATH' ) || exit;

final class ZEST_Customers {

	const FOUND = 5;
	const ALL   = 300;

	public static function init(): void {
		add_action( 'wp_ajax_zest_customer_find', array( __CLASS__, 'ajax_find' ) );
		add_action( 'wp_ajax_zest_customers', array( __CLASS__, 'ajax_all' ) );
		add_action( 'wp_ajax_zest_customer', array( __CLASS__, 'ajax_one' ) );
		add_filter( 'zdz_business_so_far', array( __CLASS__, 'so_far' ), 10, 2 );
	}

	/** For one person who sees everything here, where no billing system knows the customers. */
	public static function on( int $uid ): bool {
		return $uid > 0 && ZEST_Usual::knows() && ZEST_Access::is_admin_tier( $uid );
	}

	/** Everybody, newest first, each with what is theirs: { ...person, key, estimates: int[], visits: array[] }. */
	public static function all( int $uid ): array {
		if ( ! self::on( $uid ) ) {
			return array();
		}
		$of   = array();
		$rows = ZEST_Usual::everybody_rows( $uid );
		usort( $rows, static function ( $a, $b ) { return strcmp( (string) $b['at'], (string) $a['at'] ); } );
		$out = array();
		foreach ( ZEST_Usual::people( $rows, $of ) as $i => $p ) {
			$p['key']       = '';
			$p['estimates'] = array();
			$p['visits']    = array();
			foreach ( $of[ $i ] as $k ) {
				$r = $rows[ $k ];
				if ( ! empty( $r['visit'] ) ) {
					$p['visits'][] = $r['visit'];
				} else {
					$p['estimates'][] = (int) $r['id'];
				}
				$p['key'] = '' !== $p['key'] ? $p['key'] : ( ! empty( $r['visit'] ) ? 'j' . (int) $r['visit']['job'] : 'e' . (int) $r['id'] );
			}
			$out[] = $p;
		}
		return $out;
	}

	/** Which one is it? By any estimate or visit of theirs. PURE. */
	public static function named( array $all, string $key ): ?array {
		if ( 1 !== preg_match( '/\A([ej])(\d{1,12})\z/', $key, $m ) ) {
			return null;
		}
		foreach ( $all as $p ) {
			if ( in_array( (int) $m[2], 'e' === $m[1] ? $p['estimates'] : array_map( 'intval', array_column( $p['visits'], 'job' ) ), true ) ) {
				return $p;
			}
		}
		return null;
	}

	/** Where a paper stands, in a word or two. PURE. @param ?array $inv its invoice here */
	public static function stands( array $row, ?array $inv ): string {
		if ( $inv ) {
			$owed = ZEST_Own_Invoice::owed( $inv );
			/* translators: %s: an amount of money */
			return $owed > 0.004 ? sprintf( __( '%s owed', 'zorderz' ), ZEST_Doc_Renderer::amount( $owed ) ) : __( 'Paid', 'zorderz' );
		}
		if ( ! empty( $row['accepted_at'] ) || in_array( (string) $row['status'], array( 'accepted', 'converted' ), true ) ) {
			return __( 'Accepted', 'zorderz' );
		}
		if ( 'declined' === (string) $row['status'] ) {
			return __( 'Said no', 'zorderz' );
		}
		return ! empty( $row['sent_at'] ) || 'sent' === (string) $row['status'] ? __( 'Waiting for a yes', 'zorderz' ) : __( 'Not sent', 'zorderz' );
	}

	/** The invoices of these estimates, or of all: estimate id => row. */
	private static function invoices( ?array $ids = null ): array {
		global $wpdb;
		$ids  = null === $ids ? null : array_values( array_filter( array_map( 'intval', $ids ) ) );
		$rows = array() === $ids ? array() : (array) $wpdb->get_results( 'SELECT * FROM ' . ZEST_DB::invoices_table() . " WHERE status <> 'void'" . ( null === $ids ? '' : ' AND source_estimate_id IN (' . implode( ',', $ids ) . ')' ) . ' ORDER BY id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app and whole numbers
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['source_estimate_id'] ] = $r;
		}
		return $out;
	}

	/** For a list: who, and the one thing that tells two of them apart. */
	private static function short( array $p ): array {
		return array( 'key' => $p['key'], 'name' => '' !== $p['name'] ? $p['name'] : ( '' !== $p['phone'] ? $p['phone'] : $p['email'] ), 'more' => '' !== $p['street'] ? implode( ', ', array_filter( array( $p['street'], $p['city'] ) ) ) : ( '' !== $p['phone'] ? $p['phone'] : $p['email'] ) );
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

	public static function ajax_find(): void {
		$uid = self::asked();
		$all = self::all( $uid );
		wp_send_json_success( array( 'people' => array_map( array( __CLASS__, 'short' ), ZEST_Usual::like( $all, self::typed( 'q' ), self::FOUND ) ) ) );
	}

	public static function ajax_all(): void {
		$uid = self::asked();
		wp_send_json_success( array( 'people' => array_map( array( __CLASS__, 'short' ), array_slice( self::all( $uid ), 0, self::ALL ) ) ) );
	}

	public static function ajax_one(): void {
		$uid = self::asked();
		$p   = self::named( self::all( $uid ), self::typed( 'key' ) );
		if ( ! $p ) {
			wp_send_json_error( array( 'message' => __( 'This customer is not there any more.', 'zorderz' ) ), 404 );
		}
		$inv    = self::invoices( $p['estimates'] );
		$papers = array();
		$sums   = array( 'paid' => 0.0, 'owed' => 0.0 );
		foreach ( $p['estimates'] as $id ) {
			$row = ZEST_Access::row( $id, $uid );
			if ( ! $row ) {
				continue;
			}
			$i             = $inv[ $id ] ?? null;
			$sums['paid'] += $i ? (float) $i['amount_paid'] : 0.0;
			$sums['owed'] += $i ? ZEST_Own_Invoice::owed( $i ) : 0.0;
			$first         = ZEST_Doc_Renderer::normalize_items( ZEST_Doc_Renderer::from_estimate_row( $row )['items'] );
			$papers[]      = array(
				'id'     => $id,
				'number' => (string) $row['billing_doc_num'],
				'what'   => (string) ( $first[0]['description'] ?? '' ) . ( count( $first ) > 1 ? ' +' . ( count( $first ) - 1 ) : '' ),
				'total'  => ZEST_Doc_Renderer::amount( $i ? (float) $i['total_amount'] : ZEST_Doc_Renderer::row_total( $row ) ),
				'says'   => self::stands( $row, $i ),
				'owes'   => $i && ZEST_Own_Invoice::owed( $i ) > 0.004,
			);
		}
		$known = array_intersect_key( $p, ZEST_Known_Here::BOXES );
		wp_send_json_success( array(
			'key'    => $p['key'],
			'person' => $known,
			'papers' => $papers,
			'visits' => array_map( static function ( $v ) { return array_intersect_key( $v, array( 'job' => 1, 'what' => 1, 'status' => 1, 'when' => 1, 'estimate' => 1 ) ); }, $p['visits'] ),
			'paid'   => $sums['paid'] > 0.004 ? ZEST_Doc_Renderer::amount( $sums['paid'] ) : '',
			'owed'   => $sums['owed'] > 0.004 ? ZEST_Doc_Renderer::amount( $sums['owed'] ) : '',
		) );
	}

	/** What was paid on all invoices here, for one person; 0 for anybody else. */
	public static function came_in( int $uid ): float {
		global $wpdb;
		return self::on( $uid ) ? round( (float) $wpdb->get_var( 'SELECT SUM(amount_paid) FROM ' . ZEST_DB::invoices_table() . " WHERE status <> 'void'" ), 2 ) : 0.0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
	}

	/** Filter zdz_business_so_far: { key, n or money, label } rows of what this business has built up here. */
	public static function so_far( $rows, $uid = 0 ) {
		$rows = is_array( $rows ) ? $rows : array();
		if ( ! self::on( (int) $uid ) ) {
			return $rows;
		}
		$paid = self::came_in( (int) $uid );
		if ( $paid > 0.004 ) {
			$rows[] = array( 'key' => 'paid', 'says' => ZEST_Doc_Renderer::amount( $paid ), 'label' => __( 'came in', 'zorderz' ), 'order' => 10 );
		}
		$n = count( self::all( (int) $uid ) );
		if ( $n > 0 ) {
			$rows[] = array( 'key' => 'customers', 'says' => number_format_i18n( $n ), 'label' => _n( 'customer', 'customers', $n, 'zorderz' ), 'event' => 'zest_customers', 'order' => 20 );
		}
		return $rows;
	}

	/* ------------------------------------------------------------------ the screen */

	public static function words(): array {
		return array(
			'title'      => __( 'Your customers', 'zorderz' ),
			'titleSays'  => __( 'Everybody you wrote an estimate for or booked a visit with.', 'zorderz' ),
			'customer'   => __( 'Customer', 'zorderz' ),
			'call'       => __( 'Call', 'zorderz' ),
			'text'       => __( 'Text', 'zorderz' ),
			'email'      => __( 'Email', 'zorderz' ),
			'directions' => __( 'Directions', 'zorderz' ),
			'estimate'   => __( 'New estimate', 'zorderz' ),
			'book'       => __( 'Book a visit', 'zorderz' ),
			'papers'     => __( 'Estimates and invoices', 'zorderz' ),
			'visits'     => __( 'Visits', 'zorderz' ),
			/* translators: %s: an amount of money */
			'paid'       => __( '%s came in', 'zorderz' ),
			/* translators: %s: an amount of money */
			'owed'       => __( '%s is owed', 'zorderz' ),
			'done'       => __( 'Done', 'zorderz' ),
			'booked'     => __( 'Booked', 'zorderz' ),
			'visit'      => __( 'Visit', 'zorderz' ),
			'close'      => __( 'Close', 'zorderz' ),
			'failed'     => __( 'That did not open. Try again.', 'zorderz' ),
			'loading'    => __( 'One moment…', 'zorderz' ),
		);
	}
}
