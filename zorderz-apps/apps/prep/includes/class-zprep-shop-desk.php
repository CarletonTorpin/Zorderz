<?php
/**
 * ZPREP_Shop_Desk — the requests behind the shop's own orders:
 *
 *   zprep_internal_shop_create  somebody the settings let make an order sends one. It is saved WAITING, in nobody's cutting
 *                               list, and whoever takes shop orders is told
 *   zprep_internal_accept       one of them takes it: to cut it, or to give it to somebody
 *   zprep_internal_take_back    whoever sent it takes it back while it still waits
 *
 * Who may do each is ZPREP_Photo_Order's; what an order may hold is checked by ZPREP_Remakes::create(); the notice clears
 * itself (ZPREP_Shop_Notice). A test order goes only to the two who may see it (ZPREP_Privacy_View).
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Shop_Desk {

	public static function init(): void {
		add_action( 'wp_ajax_zprep_internal_shop_create', array( __CLASS__, 'ajax_shop_create' ) );
		add_action( 'wp_ajax_zprep_internal_accept', array( __CLASS__, 'ajax_accept' ) );
		add_action( 'wp_ajax_zprep_internal_take_back', array( __CLASS__, 'ajax_take_back' ) );
	}

	/** Send an order: a person the settings name (never a manager, whose own orders need nobody's yes), or a test order. */
	public static function ajax_shop_create(): void {
		ZPREP_Dashboard::guard();
		$uid = (int) get_current_user_id();
		if ( ! ZPREP_Photo_Order::sends_to_router( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Your account cannot send an order. An administrator can add you in Prep\'s settings.', 'zorderz' ) ), 403 );
		}
		$row = ZPREP_Remakes::create( array( 'kind' => ZPREP_Remakes::KIND_INTERNAL, 'from_shop' => true ) + ZPREP_Dashboard::read_remake_args(), $uid );
		if ( is_wp_error( $row ) ) {
			wp_send_json_error( array( 'message' => $row->get_error_message() ) );
		}
		ZPREP_Shop_Notice::sent( $row, $uid );
		wp_send_json_success( array( 'remake' => ZPREP_Remakes::card( $row ), 'sent_to' => ZPREP_Photo_Order::router_name() ) );
	}

	/** Take a waiting order: for oneself (no assignee), or for somebody who can be given Prep work. */
	public static function ajax_accept(): void {
		ZPREP_Dashboard::guard();
		$me = (int) get_current_user_id();
		if ( ! ZPREP_Photo_Order::takes_orders( $me ) ) {
			wp_send_json_error( array( 'message' => __( 'Only a manager, or the person shop orders go to, can take this order.', 'zorderz' ) ), 403 );
		}
		$id  = isset( $_POST['remake_id'] ) ? (int) $_POST['remake_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in ZPREP_Dashboard::guard() above.
		$to  = isset( $_POST['assignee_id'] ) ? (int) $_POST['assignee_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in ZPREP_Dashboard::guard() above.
		$to  = $to > 0 ? $to : $me;
		$row = $id > 0 ? ZPREP_Remakes::get( $id ) : null;
		if ( ! $row || ! ZPREP_Privacy_View::sees( $row, $me ) ) {
			wp_send_json_error( array( 'message' => __( 'That order was not found.', 'zorderz' ) ), 404 );
		}
		// Everything that could stop the assignment is asked first: an order is not taken and then left with nobody.
		$key = ZPREP_Remakes::job_key( $id );
		$why = ZPREP_Assignments::why_not( $to, $key );
		if ( '' !== $why ) {
			wp_send_json_error( array( 'message' => $why ) );
		}
		$row = ZPREP_Remakes::accept( $id );
		if ( is_wp_error( $row ) ) {
			wp_send_json_error( array( 'message' => $row->get_error_message() ), 409 );
		}
		ZPREP_Shop_Notice::clear( $id );
		$note = '';
		if ( 'open' === (string) $row['status'] ) { // with nothing left to cut there is nothing to assign
			$a    = ZPREP_Assignments::create( $me, $to, $key, (string) $row['customer_label'], ZPREP_Remakes::KIND_INTERNAL, true );
			/* translators: %s: why it was not assigned. */
			$note = is_wp_error( $a ) ? sprintf( __( 'The order is open to cut, but it could not be given to anyone: %s', 'zorderz' ), $a->get_error_message() ) : '';
		}
		if ( ! ZPREP_Remakes::is_test( $row ) ) {
			ZPREP_Settings::disposition( 'internal_order_taken', array( 'remake_id' => $id, 'job_key' => $key, 'assignee' => $to ) );
		}
		ZPREP_Queue_Counts::request_refresh( $to );
		wp_send_json_success( array( 'remake' => ZPREP_Remakes::card( ZPREP_Remakes::get( $id ) ?? $row ) ) + ( '' !== $note ? array( 'note' => $note ) : array() ) );
	}

	/** Take back an order one sent, while nobody has taken it. ZPREP_Remakes::take_back() holds everyone to their own. */
	public static function ajax_take_back(): void {
		ZPREP_Dashboard::guard();
		$uid = (int) get_current_user_id();
		if ( ZPREP_Photo_Order::excluded( $uid ) && ! ZPREP_Privacy_View::on( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Your account cannot take back an order.', 'zorderz' ) ), 403 );
		}
		$id  = isset( $_POST['remake_id'] ) ? (int) $_POST['remake_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in ZPREP_Dashboard::guard() above.
		$row = ZPREP_Remakes::take_back( $id, $uid );
		if ( is_wp_error( $row ) ) {
			wp_send_json_error( array( 'message' => $row->get_error_message() ), 409 );
		}
		ZPREP_Shop_Notice::clear( $id );
		wp_send_json_success( array( 'remake' => ZPREP_Remakes::card( $row ) ) );
	}
}
