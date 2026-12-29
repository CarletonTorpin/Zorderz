<?php
/**
 * ZEST_Known_Here - a customer of an earlier estimate, for a business without a billing system: whoever makes the next one
 * for them need not type the address and the phone number again.
 *
 *   zest_known_here { name, email }   { number, when, customer: { name, email, phone, street, city, state, zip } } of the
 *                                     newest estimate with this very address, else with this very name (while no other address
 *                                     stands on it than the one that was typed: that is somebody else); or nothing
 *
 * Only among the estimates this person may open, and never a test estimate. With a billing system its own list of customers
 * is searched instead (ZEST_Client_Index), and this answers nothing.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Known_Here {

	const BOXES = array( 'name' => 'customer_name', 'email' => 'customer_email', 'phone' => 'customer_phone', 'street' => 'customer_street', 'city' => 'customer_city', 'state' => 'customer_state', 'zip' => 'customer_zip' );

	public static function init(): void {
		add_action( 'wp_ajax_zest_known_here', array( __CLASS__, 'ajax_find' ) );
	}

	public static function find( string $name, string $email, int $uid ): ?array {
		$name  = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $name ) ), 'UTF-8' );
		$email = strtolower( trim( $email ) );
		if ( ZEST_FreshBooks::is_configured() || ( mb_strlen( $name, 'UTF-8' ) < 3 && ! is_email( $email ) ) ) {
			return null;
		}
		$email = is_email( $email ) ? $email : '';
		global $wpdb;
		$t    = ZEST_DB::estimates_table();
		$mine = '';
		$args = array( $email, $email, $name, $name, $email );
		if ( ! ZEST_Access::is_admin_tier( $uid ) ) {
			list( $sql, $more ) = ZEST_Salesperson::mine_sql( $uid );
			$mine               = " AND ({$sql})";
			$args               = array_merge( $args, $more );
		}
		array_push( $args, $email, $email );
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE status <> 'void' AND ( ( %s <> '' AND LOWER(customer_email) = %s ) OR ( %s <> '' AND LOWER(customer_name) = %s AND ( %s = '' OR COALESCE(customer_email, '') = '' ) ) ){$mine}" . ZEST_Access::real_sql() . " ORDER BY CASE WHEN %s <> '' AND LOWER(customer_email) = %s THEN 0 ELSE 1 END, id DESC LIMIT 1", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is ZEST_DB::estimates_table(); $mine is ZEST_Salesperson::mine_sql()'s fragment of placeholders and int-cast ids; real_sql() one of two fixed texts
		if ( ! is_array( $row ) || ! ZEST_Access::may_open( $row, $uid ) ) {
			return null;
		}
		return array(
			'number'   => (string) $row['billing_doc_num'],
			'when'     => ZEST_Lists::when( $row ),
			'customer' => array_map( static function ( $col ) use ( $row ) { return trim( (string) ( $row[ $col ] ?? '' ) ); }, self::BOXES ),
		);
	}

	public static function ajax_find(): void {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		$take = static function ( string $k ): string { return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ), 0, 200, 'UTF-8' ) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce
		wp_send_json_success( array( 'found' => self::find( $take( 'name' ), $take( 'email' ), $uid ) ) );
	}
}
