<?php
/**
 * Transactional email for the invoicing module.
 *
 * The sender's name and address come from WordPress and the Business Profile's
 * mail filters. The merchant notification names the retained platform fee only
 * when one was charged. Amounts are what was paid, in the currency it was paid in.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Mailer {

	/** What was paid: [ hundredths, currency ]; the invoice's own when the payment is not at hand. */
	private static function paid( array $invoice, $paid ): array {
		return is_array( $paid ) && isset( $paid['amount_cents'], $paid['currency'] )
			? array( (int) $paid['amount_cents'], (string) $paid['currency'] )
			: array( (int) $invoice['amount_cents'], (string) $invoice['currency'] );
	}

	public static function send_client_receipt( $invoice, $pi, $paid = null ) {
		if ( empty( $invoice['client_email'] ) ) {
			return;
		}
		list( $amt, $cur ) = self::paid( (array) $invoice, $paid );
		$who     = ZIC_Links::client( (array) $invoice );
		$subject = ZIC_Words::text( 'receipt_subject' );
		$own     = ZIC_Words::text( 'receipt_text', $who );
		$body    = sprintf(
			/* translators: 1: a customer's name, 2: what the business says to somebody who paid, 3: an amount of money, 4: an invoice's number */
			__( "Hi %1\$s,\n\n%2\$s\n\nAmount: %3\$s\nInvoice: #%4\$d\n", 'zorderz' ),
			$who,
			'' !== $own ? $own : __( 'Thank you for your payment.', 'zorderz' ),
			ZIC_Money::text_code( $amt, $cur ),
			(int) $invoice['id']
		);
		wp_mail( $invoice['client_email'], '' !== $subject ? $subject : __( 'Payment received, thank you', 'zorderz' ), $body );
	}

	/** Where the business is written to. */
	private static function merchant(): string {
		return (string) ( get_option( 'zic_notify_email' ) ?: get_option( 'admin_email' ) );
	}

	/** "Morgan Example <morgan@example.com>" */
	private static function who( array $invoice ): string {
		return ZIC_Links::client( $invoice ) . ' <' . ( $invoice['client_email'] ?? '' ) . '>';
	}

	private static function page(): string {
		return admin_url( 'admin.php?page=zic_dashboard' );
	}

	/** An invoice was paid as asked. $invoice['note']: what else there is to know of this payment, such as that a link was paid that had been replaced. */
	public static function send_merchant_notification( $invoice, $pi, $paid = null ) {
		$to = self::merchant();
		if ( '' === $to ) {
			return;
		}
		$invoice           = (array) $invoice;
		list( $amt, $cur ) = self::paid( $invoice, $paid );
		$note              = trim( (string) ( $invoice['note'] ?? '' ) );
		$subject           = sprintf(
			/* translators: 1: an amount of money, 2: an invoice's number */
			'' !== $note ? __( 'Look at this payment: %1$s · Invoice #%2$d', 'zorderz' ) : __( 'Payment: %1$s · Invoice #%2$d', 'zorderz' ),
			ZIC_Money::text( $amt, $cur ),
			(int) $invoice['id']
		);
		$body = __( 'A payment was received.', 'zorderz' ) . "\n\n"
			/* translators: %d: an invoice's number */
			. sprintf( __( 'Invoice: #%d', 'zorderz' ), (int) $invoice['id'] ) . "\n"
			/* translators: %s: a client's name and email address */
			. sprintf( __( 'Client: %s', 'zorderz' ), self::who( $invoice ) ) . "\n"
			/* translators: %s: an amount of money */
			. sprintf( __( 'Amount: %s', 'zorderz' ), ZIC_Money::text( $amt, $cur ) ) . "\n";
		if ( $amt !== (int) $invoice['amount_cents'] ) {   // more than was asked
			/* translators: %s: an amount of money */
			$body .= sprintf( __( 'Asked: %s', 'zorderz' ), ZIC_Money::text( $invoice['amount_cents'], $invoice['currency'] ) ) . "\n";
		}

		// Disclose the retained platform fee only when it was actually charged
		// (a fee applies only with a connected account and a non-zero rate).
		$rate = zic_platform_fee_rate();
		if ( $rate > 0 && class_exists( 'ZIC_Stripe' ) && ZIC_Stripe::connected_account_id() ) {
			$fee     = is_array( $paid ) && isset( $paid['application_fee_cents'] ) ? (int) $paid['application_fee_cents'] : ZIC_Stripe::platform_fee_cents( $amt, $cur );
			$percent = rtrim( rtrim( number_format( $rate * 100, 3 ), '0' ), '.' );
			/* translators: 1: a percentage, 2: an amount of money */
			$body   .= sprintf( __( 'Platform fee (%1$s%%): %2$s', 'zorderz' ), $percent, ZIC_Money::text( $fee, $cur ) ) . "\n";
		}
		if ( '' !== $note ) {
			$body .= "\n" . $note . "\n\n" . self::page() . "\n";
		}
		$body .= self::to_record( $invoice );
		wp_mail( $to, $subject, $body );
	}

	/** A payment by card is not in the billing system by itself: for an invoice of it, the office is asked to record it there. */
	private static function to_record( array $invoice ): string {
		$name = ZIC_Links::invoice_name( $invoice['freshbooks_invoice_id'] ?? '' );
		return '' === $name ? '' : "\n" . sprintf(
			/* translators: %s: the number of an invoice in the billing system, or its id */
			__( 'The pay link was for a FreshBooks invoice (%s). This payment is not recorded there by itself: please record it, so that the invoice shows as paid and whoever sold it is credited.', 'zorderz' ),
			$name
		) . "\n";
	}

	/** Less came in than was asked, or another currency. The customer gets no receipt: the office looks first. */
	public static function send_check_notice( $invoice, $pi, $paid = null ) {
		$to = self::merchant();
		if ( '' === $to ) {
			return;
		}
		$invoice           = (array) $invoice;
		list( $amt, $cur ) = self::paid( $invoice, $paid );
		$got               = ZIC_Money::text_code( $amt, $cur );
		$asked             = ZIC_Money::text_code( (int) $invoice['amount_cents'], (string) $invoice['currency'] );
		$note              = trim( (string) ( $invoice['note'] ?? '' ) );
		/* translators: 1: an invoice's number, 2: an amount of money, 3: another amount of money */
		$subject = sprintf( __( 'Check this payment: invoice #%1$d asked %2$s, got %3$s', 'zorderz' ), (int) $invoice['id'], $asked, $got );
		$body    = sprintf(
			/* translators: 1: an invoice's number, 2: a client's name and email address, 3: an amount of money, 4: another amount of money, 5: the card service's name for a payment */
			__( "A payment came in that is not what this invoice asks. It is marked \"paid, please check\", and the customer was not sent a receipt.\n\nInvoice: #%1\$d\nClient: %2\$s\nAsked: %3\$s\nReceived: %4\$s\nPayment: %5\$s", 'zorderz' ),
			(int) $invoice['id'],
			self::who( $invoice ),
			$asked,
			$got,
			(string) ( is_array( $paid ) ? ( $paid['payment_intent_id'] ?? '' ) : ( $pi['id'] ?? '' ) )
		) . "\n\n" . ( '' !== $note ? $note . "\n\n" : '' ) . self::page() . "\n";
		wp_mail( $to, $subject, $body . self::to_record( $invoice ) );
	}

	/** A second payment for an invoice that was settled already: the business has money to give back. The customer is written nothing. */
	public static function send_second_payment_notice( $invoice, $paid ) {
		$to = self::merchant();
		if ( '' === $to ) {
			return;
		}
		$amt = ZIC_Money::text_code( (int) $paid['amount_cents'], (string) $paid['currency'] );
		/* translators: 1: an invoice's number, 2: an amount of money */
		$subject = sprintf( __( 'Paid twice: invoice #%1$d, %2$s to give back', 'zorderz' ), (int) $invoice['id'], $amt );
		$body    = sprintf(
			/* translators: 1: an invoice's number, 2: a date and time, 3: an amount of money, 4: a customer's name and email address, 5: the card service's name for a payment, 6: the address of a page */
			'refunded' === ( $invoice['status'] ?? '' )
				? __( "Invoice #%1\$d was paid (%2\$s) and given back already, and another payment has come in for it.\n\nSecond payment: %3\$s\nCustomer: %4\$s\nPayment: %5\$s\n\nNothing was given back by itself. Open Invoices and press Refund under \"Paid twice\". The card service is asked first, so nothing goes back twice:\n%6\$s", 'zorderz' )
				: __( "Invoice #%1\$d was settled already (paid %2\$s), and another payment has come in for it.\n\nSecond payment: %3\$s\nCustomer: %4\$s\nPayment: %5\$s\n\nNothing was given back by itself. Open Invoices and press Refund under \"Paid twice\". The card service is asked first, so nothing goes back twice:\n%6\$s", 'zorderz' ),
			(int) $invoice['id'],
			ZIC_DB::when( $invoice['paid_at'] ?? '', true ),
			$amt,
			self::who( (array) $invoice ),
			(string) $paid['payment_intent_id'],
			self::page()
		);
		wp_mail( $to, $subject, $body . "\n" );
	}
}
