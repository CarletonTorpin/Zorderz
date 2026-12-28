<?php
/**
 * ZEST_Access - the checks every estimate endpoint makes, in one place.
 *
 *   guard()          nonce (zest_nonce) and a signed-in person, else 403; returns the user id
 *   no_kiosk()       the shared device, Demo Mode and an account in Privacy View never write (403)
 *   row( $id )       this app's estimate row by id, or null (with a viewer: also null when it is a test estimate that is not
 *                    theirs to see, so nobody learns that it exists)
 *   may_open()       the admin tier, or the estimate is the person's by ZEST_Salesperson::owned_state() (creator, a
 *                    person its codes name, an administrator's grant; never after an administrator removed access)
 *   load_owned()     guard + row + may_open in one, for an AJAX handler; 403 / 404 with a plain message otherwise. A test
 *                    estimate of a Privacy View account (ZEST_PV_Test) is refused here: nobody works on one
 *   field_permissions()  what a person may see and change on an estimate's lines (filter zest_field_permissions)
 *
 * Every refusal is a plain sentence; none says whose the estimate is.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Access {

	public static function guard(): int {
		if ( ! check_ajax_referer( defined( 'ZEST_NONCE' ) ? ZEST_NONCE : 'zest_nonce', 'nonce', false ) || ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'zorderz' ) ), 403 );
		}
		return (int) get_current_user_id();
	}

	public static function is_kiosk( int $uid ): bool {
		if ( class_exists( 'ZEST_Salesperson' ) && ZEST_Salesperson::is_kiosk( $uid ) ) {
			return true;
		}
		return class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active();
	}

	public static function no_kiosk( int $uid ): void {
		if ( self::is_kiosk( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This action is not available on the shared device. Sign in as yourself.', 'zorderz' ) ), 403 );
		}
		// An account in Privacy View looks only: nothing the shared device may not do runs for it either.
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on( $uid ) ) {
			wp_send_json_error( ZEST_Privacy_View::refusal(), 403 );
		}
	}

	public static function is_admin_tier( int $uid ): bool {
		return class_exists( 'ZEST_Salesperson' ) && ZEST_Salesperson::is_admin_tier( $uid );
	}

	/** This app's row by id (the estimates table), or null; $viewer: and null when it is a test estimate they may not see. */
	public static function row( int $id, ?int $viewer = null ): ?array {
		if ( $id <= 0 || ! class_exists( 'ZEST_DB' ) ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		return is_array( $row ) && ( null === $viewer || self::sees( $row, $viewer ) ) ? $row : null;
	}

	/** May this person know of this row at all (a test estimate: only the two it is for)? Asked before any rule about roles. */
	public static function sees( array $row, int $viewer ): bool {
		return ! class_exists( 'ZEST_Privacy_View' ) || ZEST_Privacy_View::sees_row( $row, $viewer );
	}

	/** Is this a test estimate of a Privacy View account, or can it not be told just now? Nothing works on one. */
	public static function is_pv_test( array $row ): bool {
		return class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::may_be_test( $row );
	}

	/** The piece of a WHERE that leaves test estimates out of a list, a count or a look-up. */
	public static function real_sql(): string {
		return class_exists( 'ZEST_Privacy_View' ) ? ZEST_Privacy_View::real_sql() : '';
	}

	/** The newest row for a billing document number, or null (never a test estimate's). A number of digits matches with or without leading zeros. */
	public static function row_by_number( string $number ): ?array {
		$number = ZDZ_Doc_Number::ok( trim( $number ) ) ? trim( $number ) : '';
		if ( '' === $number || ! class_exists( 'ZEST_DB' ) ) {
			return null;
		}
		global $wpdb;
		$t    = ZEST_DB::estimates_table();
		$real = self::real_sql();
		if ( ctype_digit( $number ) && '' !== ltrim( $number, '0' ) ) {
			$as  = array_map( static function ( int $n ) use ( $number ): string { return str_repeat( '0', $n ) . ltrim( $number, '0' ); }, range( 0, 10 ) );   // "1001" finds 0001001, by the column's own index
			$in  = implode( ',', array_fill( 0, count( $as ), '%s' ) );
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE billing_doc_num IN ({$in}){$real} ORDER BY id DESC LIMIT 1", $as ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()), $in placeholders only, $real one of two fixed texts
		} else {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE billing_doc_num = %s{$real} ORDER BY id DESC LIMIT 1", $number ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()), $real one of two fixed texts
			$had = is_array( $row ) || ! class_exists( 'ZEST_Away' ) ? 0 : ZEST_Away::row_that_had( $number );   // the number its customer read before the billing system gave it another
			if ( $had > 0 ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d{$real}", $had ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
			}
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Field-level permissions for a person (the widget, line edits, the billing view, the sale form): what the settings say
	 * for their role and for them (ZEST_Rights; nothing set: everything), and then the filter.
	 */
	public static function field_permissions( int $user_id ): array {
		$perms = class_exists( 'ZEST_Rights' ) ? ZEST_Rights::for_person( $user_id ) : array( 'view_pricing' => true, 'edit_pricing' => true, 'edit_quantity' => true, 'edit_wording' => true );
		return (array) apply_filters( 'zest_field_permissions', $perms, $user_id );
	}

	public static function may_open( array $row, int $uid ): bool {
		return class_exists( 'ZEST_Salesperson' ) && ZEST_Salesperson::owned_by( $row, $uid );
	}

	/**
	 * May this person open a printable page: $what = 'estimate' or 'invoice' (this app's row $id), or 'all', the list of
	 * every document? An estimate: whoever may open it in the app. An invoice: whoever may open the estimate it was made
	 * from. The list, and an invoice made from no estimate: the admin tier. Never the shared device, and nobody who sees no prices.
	 */
	public static function may_print( string $what, int $id, int $uid ): bool {
		if ( $uid <= 0 || self::is_kiosk( $uid ) || empty( self::field_permissions( $uid )['view_pricing'] ) ) {
			return false;   // a paper is all prices
		}
		if ( 'estimate' === $what ) {
			$row = self::row( $id, $uid );
			return $row ? self::may_open( $row, $uid ) : self::is_admin_tier( $uid );   // none there: the page says so to them
		}
		if ( self::is_admin_tier( $uid ) ) {
			return true;
		}
		if ( 'invoice' !== $what || $id <= 0 || ! class_exists( 'ZEST_DB' ) ) {
			return false;
		}
		global $wpdb;
		$from = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT source_estimate_id FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::invoices_table())
		$row  = $from > 0 ? self::row( $from, $uid ) : null;
		return $row && self::may_open( $row, $uid );
	}

	/** [ uid, row ] for an AJAX handler, or a JSON refusal (which ends the request). */
	public static function load_owned( string $param = 'id', bool $write = true ): array {
		$uid = self::guard();
		if ( $write ) {
			self::no_kiosk( $uid );
		}
		$id  = isset( $_POST[ $param ] ) ? absint( wp_unslash( $_POST[ $param ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it
		$row = self::row( $id, $uid );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'That estimate was not found.', 'zorderz' ) ), 404 );
		}
		if ( ! self::may_open( $row, $uid ) ) {
			wp_send_json_error( array( 'code' => 'not_yours', 'message' => __( 'This estimate is not yours. You can ask an administrator for access to it.', 'zorderz' ) ), 403 );
		}
		if ( self::is_pv_test( $row ) ) {
			wp_send_json_error( array( 'code' => 'pv_test', 'message' => ZEST_PV_Test::words( 'fixed' ), 'test' => ZEST_PV_Test::about( $row, $uid ) ), 403 );
		}
		return array( $uid, $row );
	}
}
