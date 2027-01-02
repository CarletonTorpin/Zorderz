<?php
/**
 * ZEST_Own_Text - an estimate or an invoice by text message, from the phone of whoever runs the business alone. Many customers
 * give a number and no email address; without this their estimate could not leave.
 *
 * This site sends no text and knows no service that does. It puts the words together (what it comes to, line by line, and how to
 * say yes), the phone's own Messages opens with them, and the person presses send there. Only they know whether it went, so they
 * are asked when they come back, and their answer is what is noted: nothing is marked as sent before that.
 *
 *   zest_text_preview { id, invoice }      { to, text, paper (where the PDF is, for a phone that can share it), file }
 *   zest_texted       { id, invoice, to }  it went: noted as sent, like an email
 *
 * The same checks as before an email: approved as it is now, priced, not taken off the lists (ZEST_Approve::send_refusal()).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Own_Text {

	/** Lines of work in one text; the rest is counted. */
	const MOST = 8;
	/** A note for the customer goes along up to this length. */
	const NOTE = 240;

	public static function init(): void {
		add_action( 'wp_ajax_zest_text_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_zest_texted', array( __CLASS__, 'ajax_went' ) );
	}

	/** One person, and a site that sends its own email: whoever has a team, a billing system, or the Document desk has other ways. */
	public static function offered( array $row ): bool {
		return ZEST_Sheet::alone() && ZEST_Own_Mail::offered( $row );
	}

	/** The customer's number as it can be texted, or ''. */
	public static function number( array $row ): string {
		$tel = trim( (string) ( $row['customer_phone'] ?? '' ) );
		return strlen( (string) preg_replace( '/\D/', '', $tel ) ) >= 7 ? $tel : '';
	}

	/** What the business is called, once it was said; a site's first name ("My Website") is nobody's. */
	private static function business(): string {
		return class_exists( 'ZDZ_Setup' ) && ZDZ_Setup::named() && class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::name() ) : '';
	}

	/** "2 x Shelves $90.00" for each line that costs something, or is worth saying. What comes off stands last, however many there are: the sum has to be right. */
	private static function lines( array $items ): array {
		$out = array();
		$off = array();
		foreach ( ZEST_Doc_Renderer::normalize_items( $items ) as $li ) {
			$kind = (string) ( $li['kind'] ?? '' );
			$qty  = (float) ( $li['qty'] ?? 1 );
			$sum  = (float) ( $li['line_total'] ?? 0 );
			$name = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $li['description'] ?? '' ) ) );
			if ( 'discount' === $kind && abs( $sum ) > 0.004 ) {
				$off[] = ( '' !== $name ? $name : ZEST_Paper_Words::say( 'discount' ) ) . ': ' . self::less( $sum );
			}
			if ( '' === $name || 'item' !== $kind ) {
				continue;
			}
			$much  = ZEST_Typed_Sums::measured( $name, $qty );   // "Labor (3 hours)"
			$out[] = ( '' === $much && 1.0 !== $qty ? ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $qty, floor( $qty ) === $qty ? 0 : 2 ) : (string) $qty ) . ' x ' : '' ) . ( '' !== $much ? $much : $name ) . ( abs( $sum ) > 0.004 ? ': ' . ZEST_Doc_Renderer::amount( $sum )
				/* translators: small word behind a line that costs nothing extra */
				: ( __( 'Included', 'zorderz' ) === (string) ( $li['sub'] ?? '' ) ? ' (' . __( 'included', 'zorderz' ) . ')' : '' ) );
		}
		if ( count( $out ) > self::MOST ) {
			$more  = count( $out ) - self::MOST + 1;
			$out   = array_slice( $out, 0, self::MOST - 1 );
			/* translators: %d: how many lines are not listed */
			$out[] = sprintf( __( 'and %d more', 'zorderz' ), $more );
		}
		return array_merge( $out, $off );
	}

	/** An amount with a minus that every phone has. */
	private static function less( float $sum ): string {
		return str_replace( "\u{2212}", '-', ZEST_Doc_Renderer::amount( $sum ) );
	}

	/** What stands between the lines and the total, by the names it has on the paper: a discount on all of it, tax, and shipping. */
	private static function between( array $doc ): array {
		$t   = ZEST_Doc_Renderer::compute_totals( ZEST_Doc_Renderer::normalize_items( (array) $doc['items'] ), $doc['discount_type'], $doc['discount_value'], $doc['tax'], $doc['shipping'] );
		$out = array();
		foreach ( array( array( (string) $t['discount_label'], -(float) $t['discount_amount'] ), array( ZEST_Paper_Words::say( 'tax' ), (float) $t['tax'] ), array( ZEST_Paper_Words::say( 'shipping' ), (float) $t['shipping'] ) ) as list( $what, $sum ) ) {
			if ( abs( $sum ) > 0.004 ) {
				$out[] = $what . ': ' . self::less( $sum );
			}
		}
		return $out;
	}

	private static function hello( string $name ): string {
		$name = ZEST_Greeting::name( $name );
		/* translators: %s: a customer's first name */
		return '' !== $name ? sprintf( __( 'Hi %s,', 'zorderz' ), $name ) : __( 'Hi,', 'zorderz' );
	}

	/** Did it go out a day ago or earlier? $sent as it is kept (UTC). */
	private static function before( string $sent ): bool {
		$at = '' !== $sent ? strtotime( $sent . ' UTC' ) : false;
		return $at && time() - $at >= DAY_IN_SECONDS;
	}

	public static function estimate( array $row ): string {
		$doc  = ZEST_Doc_Renderer::from_estimate_row( $row );
		$work = self::lines( (array) $doc['items'] );
		$from = self::business();
		$all  = ZEST_Doc_Renderer::row_total( $row );
		if ( self::before( (string) ( $row['sent_at'] ?? '' ) ) ) {   // they have it for a day or more: it is a question, and the estimate once more under it
			/* translators: %s: the business's name */
			$open = '' !== $from ? sprintf( __( 'did you have a chance to look at your estimate from %s?', 'zorderz' ), $from ) : __( 'did you have a chance to look at your estimate?', 'zorderz' );
		} else {
			/* translators: %s: the business's name */
			$open = '' !== $from ? sprintf( __( 'here is your estimate from %s.', 'zorderz' ), $from ) : __( 'here is your estimate.', 'zorderz' );
		}
		$note = trim( (string) preg_replace( '/\s+/u', ' ', ZEST_Accept_Record::kept_inside( (string) ( $doc['notes'] ?? '' ) ) ) );   // "Deposit: $100.00 before the work begins": it stands on the paper, and a text has no paper
		return implode( "\n", array_merge(
			array( self::hello( (string) ( $row['customer_name'] ?? '' ) ) . ' ' . $open ),
			$work,
			self::between( $doc ),
			/* translators: %s: an amount of money */
			array( sprintf( __( 'Total: %s', 'zorderz' ), ZEST_Doc_Renderer::amount( $all ) ) ),
			'' !== $note && mb_strlen( $note ) <= self::NOTE ? array( $note ) : array(),
			array( __( 'Reply YES to go ahead, or ask me anything.', 'zorderz' ) )
		) );
	}

	public static function invoice( array $inv, array $est ): string {
		$doc  = ZEST_Doc_Renderer::from_invoice_row( $inv );
		$owed = ZEST_Own_Invoice::owed( $inv );
		$from = self::business();
		$ways = ZEST_Doc_Renderer::pay_names();
		$no   = (string) $inv['invoice_number'];
		$due  = substr( (string) ( $inv['due_date'] ?? '' ), 0, 10 );
		$late = $owed > 0 && '' !== $due && $due < ZEST_Book::today() && self::before( (string) ( $inv['sent_at'] ?? '' ) );
		$say  = array( self::hello( (string) ( $inv['customer_name'] ?? '' ) ?: (string) ( $est['customer_name'] ?? '' ) ) . ' ' . ( $late ? ( '' !== $from
			/* translators: 1: an invoice's number, 2: the business's name */
			? sprintf( __( 'a friendly reminder of invoice #%1$s from %2$s.', 'zorderz' ), $no, $from )
			/* translators: %s: an invoice's number */
			: sprintf( __( 'a friendly reminder of invoice #%s.', 'zorderz' ), $no ) ) : ( '' !== $from
			/* translators: 1: an invoice's number, 2: the business's name */
			? sprintf( __( 'here is invoice #%1$s from %2$s.', 'zorderz' ), $no, $from )
			/* translators: %s: an invoice's number */
			: sprintf( __( 'here is invoice #%s.', 'zorderz' ), $no ) ) ) );
		$say  = array_merge( $say, self::lines( (array) $doc['items'] ), self::between( $doc ) );
		$paid = round( (float) ( $inv['amount_paid'] ?? 0 ), 2 );
		if ( $paid > 0 ) {   // what is left is not the sum of the lines any more
			/* translators: %s: an amount of money */
			$say[] = sprintf( __( 'Total: %s', 'zorderz' ), ZEST_Doc_Renderer::amount( (float) $inv['total_amount'] ) );
			if ( $owed > 0 ) {
				/* translators: %s: an amount of money */
				$say[] = sprintf( __( 'Paid: %s', 'zorderz' ), ZEST_Doc_Renderer::amount( $paid ) );
			}
		}
		if ( $owed <= 0 ) {
			$say[] = __( 'It is paid in full. Thank you.', 'zorderz' );
			return implode( "\n", $say );
		}
		$say[] = '' !== $doc['due_date']
			/* translators: 1: an amount of money, 2: a day */
			? sprintf( $late ? __( '%1$s was due on %2$s.', 'zorderz' ) : __( '%1$s is due by %2$s.', 'zorderz' ), ZEST_Doc_Renderer::amount( $owed ), $doc['due_date'] )
			/* translators: %s: an amount of money */
			: sprintf( __( '%s is due.', 'zorderz' ), ZEST_Doc_Renderer::amount( $owed ) );
		if ( $ways ) {
			/* translators: %s: ways to pay ("Check, Cash, Zelle") */
			$say[] = sprintf( __( 'Ways to pay: %s.', 'zorderz' ), implode( ', ', $ways ) );
		}
		$say[] = __( 'Thank you!', 'zorderz' );
		return implode( "\n", $say );
	}

	/* ------------------------------------------------------------------ the two presses */

	/** The estimate and, where it is asked for, its invoice: [ uid, row, invoice or null ]. Ends the request with what stands in the way. */
	private static function asked(): array {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		if ( ! self::offered( $row ) ) {
			wp_send_json_error( array( 'message' => __( 'This estimate is sent another way.', 'zorderz' ) ) );
		}
		$own = ZEST_Own_Lines::before_it_goes( $row, $uid );
		if ( $own['look'] ) {
			wp_send_json_error( array( 'code' => 'moved', 'message' => $own['said'] ) );
		}
		$row = $own['row'];
		$inv = null;
		if ( ! empty( $_POST['invoice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
			$is  = ZEST_Sheet::own_invoice( $row );
			$inv = $is && (int) $is['id'] > 0 && ZEST_Own_Invoice::here() ? ZEST_Own_Invoice::invoice( (int) $is['id'] ) : null;
			if ( ! $inv ) {
				wp_send_json_error( array( 'message' => __( 'There is no invoice of this estimate yet.', 'zorderz' ) ) );
			}
		} else {
			$no = ZEST_Approve::send_refusal( $row, ZEST_Deposit_Check::doc_for( $row )[0], $uid );
			if ( $no ) {
				wp_send_json_error( $no );
			}
		}
		if ( '' === self::number( $row ) ) {
			wp_send_json_error( array( 'code' => 'no_number', 'message' => __( 'There is no phone number for the customer. Add it first.', 'zorderz' ) ) );
		}
		return array( $uid, $row, $inv );
	}

	public static function ajax_preview(): void {
		list( , $row, $inv ) = self::asked();
		wp_send_json_success( array(
			'to'    => self::number( $row ),
			'text'  => $inv ? self::invoice( $inv, $row ) : self::estimate( $row ),
			'paper' => home_url( $inv ? '/?zest_inv=' . (int) $inv['id'] . '&pdf=1' : '/?zest_doc=' . (int) $row['id'] . '&pdf=1' ),
			'file'  => ZEST_Own_Mail::file_name( $inv ? ZEST_Doc_Renderer::from_invoice_row( $inv ) : ZEST_Doc_Renderer::from_estimate_row( $row ) ),
		) );
	}

	public static function ajax_went(): void {
		list( , $row, $inv ) = self::asked();
		$to  = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned(), called by asked()
		$tel = self::number( $row );
		if ( preg_replace( '/\D/', '', $to ) !== preg_replace( '/\D/', '', $tel ) ) {
			wp_send_json_error( array( 'code' => 'moved', 'message' => __( 'The customer has another phone number now, so nothing was noted. Look at it first.', 'zorderz' ) ) );
		}
		if ( $inv ) {
			global $wpdb;
			$wpdb->update( ZEST_DB::invoices_table(), array( 'sent_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $inv['id'] ) );
			/* translators: 1: an invoice's number, 2: a phone number */
			wp_send_json_success( array( 'message' => sprintf( __( 'Noted: invoice #%1$s went to %2$s by text.', 'zorderz' ), (string) $inv['invoice_number'], $tel ) ) );
		}
		ZEST_Approve::went( $row );
		/* translators: %s: a phone number */
		wp_send_json_success( array( 'message' => sprintf( __( 'Noted: it went to %s by text. Press "They said yes" when they do.', 'zorderz' ), $tel ) ) );
	}
}
