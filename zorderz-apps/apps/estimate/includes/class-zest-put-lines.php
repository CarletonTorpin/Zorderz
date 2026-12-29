<?php
/**
 * ZEST_Put_Lines - what was read is for an estimate that is there already: its lines go in place of that one's, so an estimate
 * that waited without prices gets them and there is no second one of the same work.
 *
 *   zest_for_number { number }               the estimate a person named: theirs, somebody else's (and nothing about it), or none
 *   zest_waiting { client, email, street }   this customer's estimates without a price that this person may put prices on
 *   zest_put_lines { id, estimate, job, over }  puts them there. over = 1: the person was told that it has prices, and wants
 *                                            these lines in their place; without it, one that has got prices meanwhile is left.
 *                                            bill in place of id: one that stands only in the billing system, for an
 *                                            administrator (ZEST_Picked_There)
 *
 * What the estimate had besides its lines stays: whose it is, the place the job is at, its reference, its notes with the new
 * ones under them, its terms. A box of the customer that was empty is filled. It is one change like any other
 * (ZEST_Dashboard::commit_update()): the same guards, the same copy in the billing system, the same note on the CRM lead.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Put_Lines {

	public static function init(): void {
		add_action( 'wp_ajax_zest_for_number', array( __CLASS__, 'ajax_number' ) );
		add_action( 'wp_ajax_zest_waiting', array( __CLASS__, 'ajax_waiting' ) );
		add_action( 'wp_ajax_zest_put_lines', array( __CLASS__, 'ajax_put' ) );
	}

	private static function no( string $message, string $code = '' ): array {
		return array( 'ok' => false, 'code' => $code, 'message' => $message );
	}

	/** Is this an estimate whose lines can still be changed? '' when it is, else why not. */
	private static function closed( array $row ): string {
		if ( 'void' === (string) $row['status'] ) {
			return __( 'That estimate was taken off the lists. Put it back first.', 'zorderz' );
		}
		if ( ! empty( $row['accepted_at'] ) || in_array( (string) $row['status'], array( 'accepted', 'converted' ), true ) ) {
			return __( 'The customer has accepted that estimate, so its lines are not replaced. Open it to change it, or make a new one.', 'zorderz' );
		}
		return '';
	}

	/** { state: mine | not_yours | none, ... } for a number somebody typed. */
	public static function named( string $number, int $uid ): array {
		$number = trim( ltrim( trim( $number ), '#' ) );
		$row    = '' !== $number ? ZEST_Access::row_by_number( $number ) : null;
		if ( ! $row || 'estimate' !== (string) ( $row['doc_type'] ?? 'estimate' ) || ! ZEST_Access::sees( $row, $uid ) ) {
			return array( 'state' => 'none', 'message' => __( 'No estimate with this number was made in the app.', 'zorderz' ) );
		}
		if ( ! ZEST_Access::may_open( $row, $uid ) ) {
			return array( 'state' => 'not_yours', 'message' => __( 'This estimate is not yours. You can ask an administrator for access to it.', 'zorderz' ) );
		}
		$items = json_decode( (string) $row['items_json'], true );
		$total = ZEST_Doc_Renderer::row_total( $row );
		return array(
			'state'    => 'mine',
			'id'       => (int) $row['id'],
			'number'   => (string) $row['billing_doc_num'],
			'customer' => (string) $row['customer_name'],
			'when'     => ZEST_Lists::when( $row ),
			'word'     => ZEST_Lists::word( $row ),
			'lines'    => is_array( $items ) ? count( $items ) : 0,
			'priced'   => $total > 0.004 && ! self::waits( $row, is_array( $items ) ? $items : array() ),
			'closed'   => self::closed( $row ),
		) + ( ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ? array( 'total' => $total ) : array( 'blind' => true ) );
	}

	/**
	 * Does this estimate wait for its first prices? Never one that had some: they may all have been taken off, or all but a line of
	 * the business (a call-out). $lines: the lines as they stand, in the billing system where it is there.
	 */
	public static function waits( ?array $row, array $lines ): bool {
		$priced = static function ( array $all ): bool { return (bool) array_filter( $all, static function ( $l ) { return is_array( $l ) && (float) ( $l['unit_price'] ?? 0 ) > 0; } ); };
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			return ! $priced( $lines );
		}
		$here = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		if ( ! empty( $row['had_prices'] ) || ! ZDZ_Doc_Conventions::never_priced( $lines ) || ( is_array( $here ) && ! ZDZ_Doc_Conventions::never_priced( $here ) ) ) {
			return false;
		}
		return ! $priced( $lines ) || (bool) array_filter( ZDZ_Doc_Conventions::without_house( $lines ), static function ( $l ) { return 0.0 === (float) ( $l['unit_price'] ?? 0 ); } );   // with nothing but a priced line of the business, that is its price
	}

	/** What is about to be written on a row, with a mark (ZEST_DB, had_prices) when it had prices and has none any more but the business's own. */
	public static function remember( array $data, array $was ): array {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) || ! empty( $was['had_prices'] ) || ! isset( $data['items_json'], $was['items_json'] ) ) {
			return $data;
		}
		$had = json_decode( (string) $was['items_json'], true );
		$now = json_decode( (string) $data['items_json'], true );
		return is_array( $had ) && is_array( $now ) && ! ZDZ_Doc_Conventions::never_priced( $had ) && ZDZ_Doc_Conventions::never_priced( $now ) ? $data + array( 'had_prices' => 1 ) : $data;
	}

	/**
	 * Lines that are put on $row, with the business's own as they are saved among them. $was: the lines they take the place of.
	 * One that waits for its first prices (waits()) is worked out like a new one, but that no line comes back that was taken off it.
	 * On any other the ones without a price stay as they stand, and none comes on.
	 */
	public static function with_house( array $row, array $lines, array $was, bool $first ): array {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			return $lines;
		}
		$was = $first ? ZDZ_Doc_Conventions::without_unpriced( $was ) : $was;
		$had = ! empty( $row['house_lines'] );   // the row has had them all since it was made or first changed: one that is not there was taken off
		return ZDZ_Doc_Conventions::house_lines( ZDZ_Doc_Conventions::kept_along( $lines, $was, ! $first ), $was, ! $first ? false : ( $had ? null : true ), $had );
	}

	/** The lines that stand on $row, as the billing system has them, else as this app does. */
	public static function standing( array $row ): array {
		$prior = ZEST_Dashboard::read_prior( $row );
		$items = null !== $prior ? $prior['items'] : json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$items = is_array( $items ) ? $items : array();
		return class_exists( 'Zdz_Doc_Preservation' ) ? Zdz_Doc_Preservation::normalize_provider_items( $items ) : $items;
	}

	/**
	 * Put a read estimate's lines on $row: { ok, message, code }.
	 *
	 * @param array $est as the screen has it: { customer, line_items, notes, reference, input_text, rejected, image_urls }
	 */
	public static function put( array $row, array $est, int $uid, bool $over ): array {
		$why = self::closed( $row );
		if ( '' !== $why ) {
			return self::no( $why, 'closed' );
		}
		if ( empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ) {
			return self::no( __( 'Prices are hidden from you, and this change would show them. Change the lines on the estimate itself.', 'zorderz' ), 'rights' );
		}
		$prior = ZEST_Dashboard::read_prior( $row );
		if ( null === $prior ) {
			return self::no( __( 'The billing system could not be read just now, so nothing was changed. Try again in a minute.', 'zorderz' ), 'unread' );
		}
		$was   = class_exists( 'Zdz_Doc_Preservation' ) ? Zdz_Doc_Preservation::normalize_provider_items( $prior['items'] ) : $prior['items'];
		$first = self::waits( $row, $was );   // it is worked out like a new one
		if ( ! $over && ZEST_Dashboard::compute_doc_total( $was ) > 0 && ! $first ) {
			return self::no( __( 'That estimate has got prices meanwhile, so nothing was put on it. Open it and look, or make a new one.', 'zorderz' ), 'priced' );
		}
		$items = array_values( array_filter( (array) ( $est['line_items'] ?? array() ), 'is_array' ) );
		if ( ! $items ) {
			return self::no( __( 'There are no lines to put on it.', 'zorderz' ), 'empty' );
		}
		$items = ZEST_Price_Book_Lines::still_right( ZEST_Sizes::settle( $items ) );

		// Where the job is stands as that estimate says it, with the initials of whoever it belongs to.
		$at    = ZEST_Making::location_key( $was );
		$place = null !== $at ? trim( (string) ( $was[ $at ]['sub_description'] ?? '' ) ) : '';
		if ( '' !== $place ) {
			$k = ZEST_Making::location_key( $items );
			if ( null !== $k ) {
				$items[ $k ]['sub_description'] = $place;
			} else {
				array_unshift( $items, $was[ $at ] );
			}
		}
		$c     = is_array( $est['customer'] ?? null ) ? $est['customer'] : array();
		$town  = trim( (string) ( '' !== (string) $row['customer_city'] ? $row['customer_city'] : ( is_scalar( $c['city'] ?? '' ) ? ( $c['city'] ?? '' ) : '' ) ) );
		$items = ZEST_Making::complete_location( array_values( $items ), $town, (string) $row['salesperson'], false, true );   // the others come below

		$right = ZEST_Rights::refuses( $was, $items, $uid );
		if ( '' !== $right ) {
			return self::no( $right, 'rights' );
		}
		$bare = ZEST_Whole_Lines::wordless( $items, $was );
		if ( '' !== $bare ) {
			return self::no( $bare, 'wordless' );
		}

		// What an earlier purchase earned this customer is given here as on a new estimate, and kept with this one.
		$grants = array();
		$unread = false;
		$cid    = (string) preg_replace( '/\D/', '', (string) $row['billing_cust_id'] );
		$office = user_can( $uid, 'zest_create_zero_estimates' ) && ! ZEST_Access::is_admin_tier( $uid );
		if ( '' !== $cid && ! $office && ZEST_FreshBooks::is_configured() ) {
			$grants = ZEST_Price_Book_Lines::apply_entitlements( $items, $cid, '', static function ( $client, $days ) use ( $uid, $row, &$unread ) {
				if ( class_exists( 'ZEST_Away' ) && ZEST_Away::active( $uid, (string) $row['customer_name'], (string) $row['customer_org'] ) ) {
					return ZEST_Away::invoices_of( (string) $client, (int) $days, ! ZEST_Away::is_silent( $uid ), $unread );
				}
				$fb = ZEST_FreshBooks::client();
				return $fb && method_exists( $fb, 'get_client_invoices' ) ? (array) $fb->get_client_invoices( $client, (int) $days ) : array();
			} );
		}

		$items = ZEST_Chat_Lines::settled( array_values( $items ), $first ? array() : $was );   // as the screen showed them
		$items = self::with_house( $row, $items, $was, $first );   // with the business's own lines, as the screen has them
		$house = ZEST_Chat_Lines::house_missing( $items );   // what is not put on is said

		$notes = rtrim( (string) $row['notes'] );
		$new   = trim( is_scalar( $est['notes'] ?? '' ) ? (string) ( $est['notes'] ?? '' ) : '' );
		if ( '' !== $new && false === strpos( $notes, $new ) ) {
			$notes = '' === $notes ? $new : $notes . "\n" . $new;
		}
		if ( class_exists( 'ZEST_Warranty_Note' ) && ZEST_FreshBooks::is_configured() ) {
			$notes = ZEST_Warranty_Note::add( $notes, $items );
		}
		$doc = array(
			'customer'         => ZEST_Dashboard::row_customer( $row ),
			'line_items'       => array_values( $items ),
			'reference'        => '' !== trim( (string) $row['reference'] ) ? (string) $row['reference'] : ( is_scalar( $est['reference'] ?? '' ) ? (string) ( $est['reference'] ?? '' ) : '' ),
			'notes'            => $notes,
			'measurement_rows' => array(),
		) + ( '' !== $prior['base'] ? array( 'base' => $prior['base'] ) : array() );
		$here = (int) $row['id'] > 0;
		$pics = array_values( array_filter( (array) ( $est['image_urls'] ?? array() ), 'is_string' ) );
		$res  = $here ? ZEST_Dashboard::commit_update( array(
			'estimate_id'  => (int) $row['id'],
			'confirm_hash' => ZEST_Dashboard::canonical_doc_hash( $doc ),
			'doc'          => $doc,
			'image_urls'   => $pics,
			'house_told'   => '' !== $house,
		), $uid ) : ZEST_Picked_There::write( $row, $doc, $was, $pics, $uid );
		if ( empty( $res['ok'] ) ) {
			ZEST_Price_Book_Lines::release( $grants );
			return self::no( (string) $res['error'], 'refused' );
		}
		ZEST_Price_Book_Lines::confirm( $grants, 'est:' . ( '' !== (string) $res['id'] ? $res['id'] : $res['number'] ) );
		if ( $here ) {
			self::beside( $row, $est, $uid );
		}

		// a box of the customer that was empty, here and on their own record
		$blank = array();
		foreach ( $here ? ZEST_Sheet_Customer::boxes( $row ) : array() as $k => $v ) {
			$typed = is_scalar( $c[ $k ] ?? '' ) ? trim( (string) ( $c[ $k ] ?? '' ) ) : '';
			if ( '' === $v && '' !== $typed && 'name' !== $k ) {
				$blank[ $k ] = $typed;
			}
		}
		$now = $blank ? ZEST_Access::row( (int) $row['id'] ) : null;
		if ( $now ) {
			ZEST_Sheet_Customer::save( $now, $uid, $blank, false );   // where their record says something else it stays, and the sheet has the box
		}
		if ( $here && function_exists( 'zest_usage' ) ) {
			zest_usage( 'estimate_edited', (int) $row['id'] );
		}
		/* translators: %s: an estimate's number */
		$said = (string) ( $res['message'] ?? sprintf( __( 'The lines are on estimate #%s now.', 'zorderz' ), $res['number'] ) );
		$said .= '' !== $house ? ' ' . $house : '';
		if ( ! $here && false !== strpos( (string) wp_json_encode( array( $new, $items, $est['input_text'] ?? '' ) ), ' code sealed]' ) ) {
			$said .= ' ' . __( 'The words had a gate, door, or alarm code. It cannot be kept with an estimate that stands only in the billing system: write it on the job.', 'zorderz' );
		}
		return array( 'ok' => true, 'code' => 'ok', 'number' => (string) $res['number'], 'message' => $said . ( $unread ? ' ' . ZEST_Away::unread_words() : '' ) );
	}

	/** What it was made from, under what stood there, and what was left out. */
	private static function beside( array $row, array $est, int $uid ): void {
		$said = trim( is_scalar( $est['input_text'] ?? '' ) ? (string) ( $est['input_text'] ?? '' ) : '' );
		$left = array_values( array_filter( (array) ( $est['rejected'] ?? array() ), 'is_array' ) );
		$data = array();
		if ( '' !== $said && false === strpos( (string) $row['input_text'], $said ) ) {
			$data['input_text'] = '' === trim( (string) $row['input_text'] ) ? $said : rtrim( (string) $row['input_text'] ) . "\n\n" . $said;
		}
		if ( $left ) {
			$had                   = json_decode( (string) $row['rejected_json'], true );
			$data['rejected_json'] = (string) wp_json_encode( array_merge( is_array( $had ) ? $had : array(), $left ) );
		}
		if ( ! $data ) {
			return;
		}
		$data['seal_hold'] = (string) ( $row['seal_hold'] ?? '' );
		global $wpdb;
		$wpdb->update( ZEST_DB::estimates_table(), array_intersect_key( (array) apply_filters( 'zest_row_data', $data, $uid ), $data ), array( 'id' => (int) $row['id'] ) );
	}

	/* ------------------------------------------------------------------ requests */

	private static function person(): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		return $uid;
	}

	private static function text( string $k, int $max = 200 ): string {
		return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ), 0, $max, 'UTF-8' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller checked the nonce first
	}

	public static function ajax_number(): void {
		$uid = self::person();
		wp_send_json_success( self::named( self::text( 'number', 40 ), $uid ) );
	}

	public static function ajax_waiting(): void {
		$uid = self::person();
		if ( empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ) {
			wp_send_json_success( array( 'estimates' => array() ) );   // they could not put a price on one
		}
		wp_send_json_success( array( 'estimates' => ZEST_Picked::waiting( $uid, array( 'client' => self::text( 'client' ), 'email' => self::text( 'email' ), 'street' => self::text( 'street' ) ) ) ) );
	}

	public static function ajax_put(): void {
		$bill = (string) preg_replace( '/\D/', '', self::text( 'bill', 20 ) );
		if ( '' !== $bill ) {
			$uid = self::person();
			if ( ! ZEST_Picked_There::may( $uid ) ) {
				wp_send_json_error( array( 'code' => 'not_yours', 'message' => __( 'This estimate is not yours. You can ask an administrator for access to it.', 'zorderz' ) ), 403 );
			}
			$row = array( 'id' => 0 );
		} else {
			list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		}
		$est = isset( $_POST['estimate'] ) ? json_decode( (string) wp_unslash( $_POST['estimate'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON whose known fields are read one by one; nonce verified in ZEST_Access::load_owned() above
		$job = isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		if ( ! is_array( $est ) ) {
			wp_send_json_error( array( 'message' => __( 'The lines did not arrive. They are still on this screen.', 'zorderz' ) ) );
		}
		$got = ZEST_Readings::claim( $job, $uid );
		if ( 'busy' === $got['state'] ) {
			wp_send_json_error( array( 'code' => 'busy', 'message' => __( 'It is being saved.', 'zorderz' ) ) );
		}
		if ( 'made' === $got['state'] ) {
			$was = ZEST_Access::row( $got['row'], $uid );
			$num = '' !== $bill && ! $was ? (string) ( ZEST_Billing_Doc::read( 'estimate', $bill )['estimate_number'] ?? '' ) : (string) ( $was['billing_doc_num'] ?? '' );
			wp_send_json_success( array( 'row_id' => $got['row'], 'number' => $num, 'message' => '', 'again' => true ) + ( '' !== $bill && ! $was ? array( 'bill' => $bill ) : array() ) );
		}
		if ( class_exists( 'ZEST_Sealed' ) ) {
			ZEST_Sealed::adopt( (string) ( is_scalar( $est['seal_hold'] ?? '' ) ? ( $est['seal_hold'] ?? '' ) : '' ) );
		}
		if ( '' !== $bill ) {
			$row = ZEST_Picked_There::row( $bill, $uid );
			$r   = is_array( $row ) ? self::put( $row, $est, $uid, false ) : self::no( $row, 'refused' );
		} else {
			$r = self::put( $row, $est, $uid, '1' === self::text( 'over', 1 ) );
		}
		if ( empty( $r['ok'] ) ) {
			ZEST_Readings::back( $job, $uid, $est );
			wp_send_json_error( array( 'code' => $r['code'], 'message' => $r['message'] ) );
		}
		ZEST_Readings::made( $job, $uid, (int) $row['id'] );
		wp_send_json_success( array( 'row_id' => (int) $row['id'], 'number' => $r['number'], 'message' => $r['message'] ) + ( '' !== $bill ? array( 'bill' => $bill ) : array() ) );
	}
}
