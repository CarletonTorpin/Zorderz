<?php
/**
 * ZEST_Own_Invoice: the invoice this site keeps itself, sent and paid from the estimate it was made of. For a business with
 * no billing system: from the estimate to the money without leaving the app.
 *
 *   facts( invoice, estimate )    what the opened estimate says of it: what is owed, when it is due, when it was emailed, the
 *                                 ways a payment comes in
 *   zest_invoice_preview { id }   the email as it would go, shown before a press. Nothing is sent or kept
 *   zest_invoice_send { id, to }  sends it (ZEST_Own_Mail::deliver()), to the address that was read there and no other, once
 *                                 in a minute
 *   zest_invoice_paid { id, amount, method }   a note that money came in. It moves none
 *
 * id is the estimate's. Only somebody who may keep invoices here (ZEST_Sheet::own_invoice()) gets any of it, and only where
 * neither a billing system nor the Document desk does this.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Own_Invoice {

	const RESEND_S = 60;

	public static function init(): void {
		add_action( 'wp_ajax_zest_invoice_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_zest_invoice_send', array( __CLASS__, 'ajax_send' ) );
		add_action( 'wp_ajax_zest_invoice_paid', array( __CLASS__, 'ajax_paid' ) );
	}

	/** Does this site itself send and track its invoices? */
	public static function here(): bool {
		return ! ZEST_FreshBooks::is_configured() && ! ( class_exists( 'ZEST_Desk' ) && ZEST_Desk::on() );
	}

	public static function invoice( int $id ): ?array {
		global $wpdb;
		$row = $id > 0 ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name; the id is a placeholder
		return is_array( $row ) && 'void' !== (string) $row['status'] ? $row : null;
	}

	/** Where it goes: the customer's address as the estimate has it now, else the one the invoice was made with. */
	public static function address( array $inv, array $est ): string {
		foreach ( array( $est['customer_email'] ?? '', $inv['customer_email'] ?? '' ) as $a ) {
			$a = ZEST_FreshBooks::clean_email( $a );
			if ( is_email( $a ) ) {
				return $a;
			}
		}
		return '';
	}

	/** What is still to come. PURE. */
	public static function owed( array $inv ): float {
		return max( 0.0, round( (float) ( $inv['total_amount'] ?? 0 ) - (float) ( $inv['amount_paid'] ?? 0 ), 2 ) );
	}

	/** For the opened estimate: { owed, paid, due, sent_on, email, ways: [ { key, label } ] }, or null where another way does it. */
	public static function facts( int $invoice_id, array $est ): ?array {
		$inv = self::here() ? self::invoice( $invoice_id ) : null;
		if ( ! $inv ) {
			return null;
		}
		$ways = array();
		$last = self::last_way();
		$own  = array_map( static function ( $n ) { return mb_strtolower( (string) $n ); }, ZEST_Doc_Renderer::pay_names() );
		$at   = static function ( array $w ) use ( $last, $own ): int { return $w['key'] === $last ? 0 : ( in_array( mb_strtolower( $w['label'] ), $own, true ) ? 1 : 2 ); };
		foreach ( ZEST_Doc_Renderer::pay_ways() as $k => $label ) {
			$ways[] = array( 'key' => (string) $k, 'label' => (string) $label );
		}
		usort( $ways, static function ( $a, $b ) use ( $at ) { return $at( $a ) <=> $at( $b ); } );   // the way the last one was paid first, then those that stand on the papers
		return array(
			'owed'    => self::owed( $inv ),
			'paid'    => round( (float) $inv['amount_paid'], 2 ),
			'due'     => (string) ZEST_Doc_Renderer::from_invoice_row( $inv )['due_date'],
			'sent_on' => ! empty( $inv['sent_at'] ) ? ZEST_Sheet::moment( (string) $inv['sent_at'] ) : '',
			'email'   => self::address( $inv, $est ),
			'tel'     => ZEST_Own_Text::offered( $est ) ? ZEST_Own_Text::number( $est ) : '',   // by text from their own phone
			'ways'    => $ways,
			'moved'   => abs( ZEST_Doc_Renderer::row_total( $est ) - (float) $inv['total_amount'] ) > 0.004,   // the estimate was changed after the invoice was made of it
		);
	}

	/** How the last payment here came in, or ''. */
	private static function last_way(): string {
		global $wpdb;
		$t = ZEST_DB::payments_table();
		return (string) $wpdb->get_var( "SELECT method FROM {$t} ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is ZEST_DB::payments_table()
	}

	/** A way that was just used and does not stand on this business's papers yet: its name, or ''. Only where one person runs everything. */
	private static function new_way( string $method ): string {
		$label = (string) ( ZEST_Doc_Renderer::pay_ways()[ $method ] ?? '' );
		$has   = array_map( static function ( $n ) { return mb_strtolower( (string) $n ); }, ZEST_Doc_Renderer::pay_names() );
		return ZEST_Sheet::alone() && '' !== $label && 'other' !== $method && ! in_array( mb_strtolower( $label ), $has, true ) ? $label : '';
	}

	/** The email as it would go, in the shape of ZEST_Own_Mail::letter(). */
	public static function letter( array $inv, array $est, int $uid ): array {
		$doc  = ZEST_Doc_Renderer::from_invoice_row( $inv );
		$owed = self::owed( $inv );
		$ways = ZEST_Doc_Renderer::pay_names();
		$say  = array();
		if ( $owed <= 0 ) {
			$say[] = __( 'It is paid in full. Thank you.', 'zorderz' );
		} else {
			$say[] = '' !== $doc['due_date']
				/* translators: 1: an amount of money, 2: a day */
				? sprintf( __( '%1$s is due by %2$s.', 'zorderz' ), ZEST_Doc_Renderer::amount( $owed ), $doc['due_date'] )
				/* translators: %s: an amount of money */
				: sprintf( __( '%s is due.', 'zorderz' ), ZEST_Doc_Renderer::amount( $owed ) );
			if ( $ways ) {
				/* translators: %s: ways to pay ("Check, Cash, Zelle") */
				$say[] = sprintf( __( 'Ways to pay: %s.', 'zorderz' ), implode( ', ', $ways ) );
			}
		}
		return ZEST_Own_Mail::compose( $doc, self::address( $inv, $est ), (string) $inv['customer_name'], $uid, array(
			/* translators: 1: an invoice's number, 2: the business's name */
			'subject'  => __( 'Invoice #%1$s from %2$s', 'zorderz' ),
			/* translators: 1: an invoice's number, 2: the business's name */
			'attached' => __( 'Your invoice #%1$s from %2$s is attached.', 'zorderz' ),
			/* translators: 1: an invoice's number, 2: the business's name */
			'inside'   => __( 'Here is your invoice #%1$s from %2$s.', 'zorderz' ),
			'more'     => implode( ' ', $say ),
			/* translators: %s: a phone number */
			'call'     => __( 'If you have a question, answer this email or call %s.', 'zorderz' ),
			'answer'   => __( 'If you have a question, answer this email.', 'zorderz' ),
		) );
	}

	/** The person, the estimate and its invoice, or the request ends here with why. */
	private static function asked(): array {
		list( $uid, $est ) = ZEST_Access::load_owned( 'id', true );
		$own = ZEST_Sheet::own_invoice( $est );
		$inv = self::here() && $own && $own['id'] > 0 ? self::invoice( (int) $own['id'] ) : null;
		if ( ! $inv ) {
			wp_send_json_error( array( 'message' => __( 'This site has no invoice of its own for that estimate, or it is sent another way.', 'zorderz' ) ), 403 );
		}
		return array( $uid, $est, $inv );
	}

	public static function ajax_preview(): void {
		list( $uid, $est, $inv ) = self::asked();
		$l = self::letter( $inv, $est, $uid );
		wp_send_json_success( ZEST_Own_Mail::shown( $l, home_url( '/?zest_inv=' . (int) $inv['id'] ) ) );
	}

	public static function ajax_send(): void {
		list( $uid, $est, $inv ) = self::asked();
		$to = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned(), called by asked()
		$l  = self::letter( $inv, $est, $uid );
		if ( '' === $l['to'] || 0 !== strcasecmp( $to, $l['to'] ) ) {
			wp_send_json_error( array( 'code' => 'other_address', 'message' => __( 'The customer has another email address now, so nothing was sent. Look at it, then send it.', 'zorderz' ) ), 409 );
		}
		$key = 'zest_inv_now_' . (int) $inv['id'];
		if ( ! ZEST_Desk_Catchup::locked( 'zest_inv_mail', static function () use ( $key ) {
			return get_transient( $key ) ? false : set_transient( $key, 1, self::RESEND_S );
		}, 15, 5.0 ) ) {
			wp_send_json_error( array( 'code' => 'just_sent', 'message' => __( 'It was sent a moment ago. Wait a minute before sending it again.', 'zorderz' ) ), 409 );
		}
		$r = ZEST_Own_Mail::deliver( $l );
		if ( empty( $r['ok'] ) ) {
			delete_transient( $key );
			wp_send_json_error( array( 'message' => $r['error'] ) );
		}
		global $wpdb;
		$wpdb->update( ZEST_DB::invoices_table(), array( 'sent_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $inv['id'] ) );
		/* translators: 1: an invoice's number, 2: an email address */
		wp_send_json_success( array( 'message' => sprintf( __( 'Invoice #%1$s was emailed to %2$s.', 'zorderz' ), (string) $inv['invoice_number'], $l['to'] ) ) );
	}

	public static function ajax_paid(): void {
		list( , , $inv ) = self::asked();
		$raw    = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned(), called by asked()
		$method = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		$amount = is_numeric( $raw ) ? round( class_exists( 'ZDZ_Business_Profile' ) ? (float) ZDZ_Business_Profile::round_money( $raw ) : (float) $raw, 2 ) : 0.0;   // no part of a yen
		$seen   = isset( $_POST['owed'] ) ? (float) sanitize_text_field( wp_unslash( $_POST['owed'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		if ( $amount < 0.01 ) {
			wp_send_json_error( array( 'message' => __( 'A payment needs an amount.', 'zorderz' ) ), 400 );
		}
		// What is owed is read again with the lock held: one press on two devices is one payment, and the second is told so.
		$r = ZEST_Desk_Catchup::locked( 'zest_inv_paid_' . (int) $inv['id'], static function () use ( $inv, $amount, $method, $seen ) {
			$now  = self::invoice( (int) $inv['id'] );
			$owed = $now ? self::owed( $now ) : 0.0;
			if ( null !== $seen && $owed > 0 && abs( $seen - $owed ) > 0.004 ) {
				return array( 'moved' => $owed );
			}
			return $amount > $owed + 0.004 ? array( 'over' => $owed ) : ZEST_Doc_Renderer::record_payment( (int) $inv['id'], $amount, isset( ZEST_Doc_Renderer::pay_ways()[ $method ] ) ? $method : 'other' );
		}, 15, 5.0, true );
		if ( isset( $r['moved'] ) ) {
			/* translators: %s: an amount of money */
			wp_send_json_error( array( 'code' => 'moved', 'message' => sprintf( __( 'A payment was noted on this invoice meanwhile: %s is still to come. Nothing was recorded now.', 'zorderz' ), ZEST_Doc_Renderer::amount( $r['moved'] ) ) ), 409 );
		}
		if ( isset( $r['over'] ) ) {
			wp_send_json_error( array( 'message' => $r['over'] > 0
				/* translators: %s: an amount of money */
				? sprintf( __( 'That is more than the %s still to come on this invoice.', 'zorderz' ), ZEST_Doc_Renderer::amount( $r['over'] ) )
				: __( 'This invoice is paid already, so nothing was recorded.', 'zorderz' ) ), 400 );
		}
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => __( 'The payment could not be saved just now.', 'zorderz' ) ), 503 );
		}
		wp_send_json_success( array( 'way' => self::new_way( $method ), 'message' => $r['amount_due'] > 0
			/* translators: 1: an amount of money, 2: what is still to come */
			? sprintf( __( '%1$s is recorded. %2$s is still to come.', 'zorderz' ), ZEST_Doc_Renderer::amount( $amount ), ZEST_Doc_Renderer::amount( (float) $r['amount_due'] ) )
			/* translators: %s: an amount of money */
			: sprintf( __( '%s is recorded. The invoice is paid.', 'zorderz' ), ZEST_Doc_Renderer::amount( $amount ) ) ) );
	}
}
