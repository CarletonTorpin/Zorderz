<?php
/**
 * ZEST_Estimate_Lead - the CRM lead of an estimate made in Estimates: whether it gets one, and what that lead holds.
 *
 *   queue( row, number )   after the first save of an estimate (ZEST_Dashboard::create_core(), the app's create and the chat's):
 *                          only a marker is written, so a save never waits for the CRM. ZEST_Desk_Lead's worker does the rest,
 *                          with the same steps that never make two for an estimate of the Document desk
 *   paper( row, number )   what the lead is made with, from the row as it is when the worker comes to it
 *
 * Which estimates: those made after an administrator switched it on, once each. One that has a lead already keeps it. A change
 * of an estimate, sending it again (from the desk too), an estimate brought in by an import and one the desk handed on ask for
 * none: the desk's have their own (ZEST_Desk_Lead). A void one gets none, nor one whose customer has no email address, no
 * phone number and no street (nobody could tell whose lead it is), nor a test estimate of an account in Privacy View.
 *
 * THE TOTAL is the one the customer sees: the billing system's own when the estimate is there and it answers, else the total
 * of the estimate's own paper (ZEST_Doc_Renderer::row_total()). In another currency than the business's it is left out.
 * THE SALESPERSON is whom the estimate names (ZEST_Salesperson), never an operator who only typed it in.
 *
 * Off until an administrator switches it on (ZEST_Crm_Lead_Settings). Filter zest_estimate_leads: false stops it at once.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-own-lines.php';
require_once __DIR__ . '/class-zest-desk-lead.php';
require_once __DIR__ . '/class-zest-estimate-photos.php';

final class ZEST_Estimate_Lead {

	const FILTER    = 'zest_estimate_leads';
	const BILLING_S = 5;   // seconds the billing system gets to say its total

	/** Tests: Estimates' Privacy View part, which says what a test estimate is. */
	public static $privacy = 'ZEST_Privacy_View';

	public static function init(): void {
		ZEST_Desk_Lead::init();   // the worker, also on a site where the desk was never on
	}

	/** Is it on: switched on, on the business's own site (a copy of it never asks the CRM), and nothing stops it? */
	public static function on(): bool {
		return ZEST_Crm_Lead_Settings::estimates() && ! ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() ) && (bool) apply_filters( self::FILTER, true );
	}

	/** An estimate was just made in Estimates. Asks the CRM nothing and never throws: the save is done, whatever comes of this. */
	public static function queue( int $row_id, string $number, string $billing_id = '' ): void {
		try {
			$number = ltrim( trim( $number ), '#' );
			if ( $row_id <= 0 || ! ZEST_Desk::fb_number_ok( $number ) || ! self::on() || ! ZEST_Crm_Lead::ready() || self::privacy_view() ) {
				return;
			}
			ZEST_Desk_Lead::queue_row( $row_id, $number, ZEST_Desk::fb_id_ok( $billing_id ) ? $billing_id : '' );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates (CRM lead): queueing the lead of estimate row ' . $row_id . ' stopped on ' . get_class( $e ) . '.' );
		}
	}

	/** Is this a request of an account in Privacy View? Nothing it does reaches the CRM. */
	private static function privacy_view(): bool {
		return is_callable( array( self::$privacy, 'on' ) ) && (bool) call_user_func( array( self::$privacy, 'on' ) );
	}

	/* ------------------------------------------------------------------ what its lead holds */

	/**
	 * The estimate as its lead tells it: { state: ok, customer, items, value, salesperson, line }, as ZEST_Crm_Lead::make() takes
	 * them. Other states: void | gone | test | nobody (it gets no lead) and down (it could not be read just now). A row of another
	 * number is another estimate (a site put back from a copy can give an id again): then the one that was meant is gone.
	 */
	public static function paper( int $row_id, string $number ): array {
		global $wpdb;
		$wpdb->last_error = '';
		$row              = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', $row_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		if ( '' !== (string) $wpdb->last_error ) {
			return array( 'state' => 'down' );
		}
		if ( ! is_array( $row ) || ! self::is_number( $row, $number ) ) {
			return array( 'state' => 'gone' );
		}
		$test = self::is_test( $row );
		if ( false !== $test ) {
			return array( 'state' => $test ? 'test' : 'down' );
		}
		if ( 'void' === (string) ( $row['status'] ?? '' ) || 'invoice' === (string) ( $row['doc_type'] ?? '' ) ) {
			return array( 'state' => 'void' );
		}
		$customer = self::customer( $row );
		if ( '' === $customer['email'] . $customer['street'] && strlen( (string) preg_replace( '/\D/', '', $customer['phone'] ) ) < 7 ) {
			return array( 'state' => 'nobody' );
		}
		$there = self::in_billing( $row );
		if ( ! empty( $there['deleted'] ) ) {
			return array( 'state' => 'void' );
		}
		return array( 'state' => 'ok' ) + self::told( $row, $there, $customer );
	}

	/**
	 * A row as a lead tells it, whatever it is: { customer, items, value, salesperson, line, photos }.
	 *
	 * @param array|null $there    what in_billing() said, when the caller asked it already
	 * @param array|null $customer the customer, the same way
	 */
	public static function told( array $row, ?array $there = null, ?array $customer = null ): array {
		$there = $there ?? self::in_billing( $row );
		$row   = ZEST_Own_Lines::on_paper( $row );   // the house's own lines there
		$lines = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$lines = array_values( array_filter( is_array( $lines ) ? $lines : array(), 'is_array' ) );
		if ( '' !== (string) ( $row['billing_doc_id'] ?? '' ) && class_exists( 'ZDZ_Doc_Conventions' ) ) {
			$lines = (array) ( ZDZ_Doc_Conventions::apply_on_output( array( 'line_items' => $lines ), array( 'lines_stand' => true ) )['line_items'] ?? $lines );   // as they went to the billing system: prices rounded
		}
		return array(
			'customer'    => $customer ?? self::customer( $row ),
			'items'       => array_map( array( __CLASS__, 'item' ), $lines ),
			'value'       => $there['total'] ?? ZEST_Doc_Renderer::row_total( array( 'items_json' => (string) wp_json_encode( $lines ) ) + $row ),
			'salesperson' => self::salesperson( $row ),
			'line'        => '(Lead made by Estimates when estimate #' . (string) ( $row['billing_doc_num'] ?? '' ) . ' was made.)',
			'photos'      => ZEST_Estimate_Photos::links( ZEST_Estimate_Photos::ids( (string) ( $row['image_url'] ?? '' ) ) ),
		);
	}

	/** Is this the number on the row, or the one it had before the billing system gave it its own (ZEST_Away)? */
	public static function is_number( array $row, string $number ): bool {
		return ltrim( trim( (string) ( $row['billing_doc_num'] ?? '' ) ), '#' ) === $number || ( class_exists( 'ZEST_Away' ) && ZEST_Away::had_number( (int) ( $row['id'] ?? 0 ), $number ) );
	}

	/**
	 * A test estimate of an account in Privacy View: true, false, or null when that cannot be told just now. Its row carries a
	 * mark, where the table has one; and a customer that only test estimates were made for is none either.
	 */
	public static function is_test( array $row ): ?bool {
		if ( is_callable( array( self::$privacy, 'has_col' ) ) && call_user_func( array( self::$privacy, 'has_col' ) ) ) {
			if ( ! array_key_exists( 'pv_test', $row ) ) {
				return null;
			}
			if ( (int) $row['pv_test'] > 0 ) {
				return true;
			}
		}
		$ids = is_callable( array( self::$privacy, 'test_client_ids' ) ) ? (array) call_user_func( array( self::$privacy, 'test_client_ids' ) ) : array();
		$its = trim( (string) ( $row['billing_cust_id'] ?? '' ) );
		return '' !== $its && in_array( $its, array_map( 'strval', $ids ), true );
	}

	/** The customer as the CRM takes one. The row keeps one name, which stands whole in the first one; without any, what they are known by. */
	private static function customer( array $row ): array {
		$v     = static function ( string $k ) use ( $row ): string {
			return trim( (string) ( $row[ $k ] ?? '' ) );
		};
		$names = array_filter( array( $v( 'customer_name' ), $v( 'customer_org' ), $v( 'customer_email' ), $v( 'customer_phone' ), $v( 'customer_street' ) ), 'strlen' );
		return array(
			'first_name' => (string) reset( $names ),
			'last_name'  => '',
			'email'      => $v( 'customer_email' ),
			'phone'      => $v( 'customer_phone' ),
			'street'     => $v( 'customer_street' ),
			'city'       => $v( 'customer_city' ),
			'state'      => $v( 'customer_state' ),
			'zip'        => $v( 'customer_zip' ),
		);
	}

	/** What the billing system says of it: { total?, deleted? }; nothing when it is not there, or did not answer. */
	private static function in_billing( array $row ): array {
		$id  = (string) ( $row['billing_doc_id'] ?? '' );
		$doc = '' !== $id && class_exists( 'ZEST_Billing_Doc' ) ? ZEST_Billing_Doc::fetch( 'estimate', $id, '', self::BILLING_S )['doc'] : null;
		if ( ! is_array( $doc ) ) {
			return array();
		}
		if ( 1 === (int) ( $doc['vis_state'] ?? 0 ) ) {
			return array( 'deleted' => true );
		}
		$amount = is_array( $doc['amount'] ?? null ) ? $doc['amount'] : array( 'amount' => $doc['amount'] ?? null );
		if ( ! is_numeric( $amount['amount'] ?? null ) ) {
			return array();
		}
		$its  = strtoupper( trim( (string) ( $amount['code'] ?? '' ) ) );
		$ours = strtoupper( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) : 'USD' );
		return array( 'total' => '' === $its || $its === $ours ? (float) $amount['amount'] : 0.0 );
	}

	/** One line as the lead's note tells it: what was measured (size), the line's own note and the words for the team are kept apart. */
	private static function item( array $l ): array {
		$text = static function ( $v ): string {
			return is_scalar( $v ) ? trim( (string) $v ) : '';
		};
		$p    = (array) ZEST_Payment_Plan::line( $l );
		$unit = $l['unit_price'] ?? ( $l['unit_cost'] ?? ( $l['rate'] ?? 0 ) );
		$unit = is_array( $unit ) ? ( $unit['amount'] ?? 0 ) : $unit;
		return array(
			'description'     => $text( $p[0] ?? '' ),
			'sub_description' => $text( $p[1] ?? '' ),
			'quantity'        => $p[2] ?? 1,
			'unit_price'      => is_numeric( $unit ) ? (float) $unit : 0.0,
			'size'            => $text( $l['dimensions'] ?? ( $l['measurements'] ?? '' ) ),
			'note'            => $text( $l['notes'] ?? '' ),
			'team'            => implode( '. ', array_filter( array( ZEST_Side_Notes::text( $l ), ZEST_Price_Book_Lines::team_words( $l ) ), 'strlen' ) ),
		);
	}

	/**
	 * Whom the estimate names: their names; the codes as they stand when they name nobody for sure; without any code its maker,
	 * unless that is the shared device or somebody who only types estimates in for others. '' when nobody can be named.
	 */
	private static function salesperson( array $row ): string {
		$on = ZEST_Salesperson::for_row( $row );
		$by = (int) ( $row['created_by'] ?? 0 );
		if ( ! $on['salesperson_uids'] && $on['salesperson_initials'] ) {
			return implode( ' & ', $on['salesperson_initials'] );
		}
		$who = $on['salesperson_uids'] ? $on['salesperson_uids'] : ( $by > 0 && ! ZEST_Salesperson::is_kiosk( $by ) && ! ZEST_Salesperson::is_operator_only( $by ) ? array( $by ) : array() );
		return implode( ' & ', array_filter( array_map( static function ( int $uid ): string {
			$u = get_userdata( $uid );
			return $u ? trim( (string) $u->display_name ) : '';
		}, $who ), 'strlen' ) );
	}
}
