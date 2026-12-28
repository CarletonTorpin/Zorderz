<?php
/**
 * The one payment of an invoice, and what has come in for it.
 *
 * ONE INVOICE, ONE PAYMENT. A pay page can be open twice (a phone and a computer, a page loaded again). The first page
 * starts a payment at the card service and its id is kept on the invoice (payment_intent_id) before anybody gets it; every
 * later page, on any device, gets that same one for as long as it can still be paid. Of two pages at the same moment the
 * second waits (ZIC_DB::hold()), and a payment that could not be kept is cancelled at once.
 *
 * Should a second payment come in all the same, it is kept as a row of its own beside the first, the invoice stays as it
 * was, the Invoices page shows it under "Paid twice", and the business is written to.
 *
 * STATUS of an invoice: pending; paid; check (less came in than it asks, or another currency: a person looks); refunded
 * (all of it went back); replaced (a newer pay link took its place, ZIC_Links). What its payments add up to is standing()'s
 * to say: a row written by an earlier version can say a refund on every payment of an invoice.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Payment_Engine {

	/** An invoice in one of these takes no further payment. */
	const SETTLED = array( 'paid', 'check', 'refunded' );

	/** How long a page waits for another page of the same invoice, and a payment that came in for a new pay link that is being made. Seconds. */
	const WAIT_PAGE    = 12;
	const WAIT_PAYMENT = 10;

	/* ─────────────────────────── the one payment of an invoice ─────────────────────────── */

	/** Names an invoice to the card service without its secret address, so that another site on the same account is told apart. */
	public static function reference( array $inv ): string {
		return substr( hash( 'sha256', 'zic|' . (string) ( $inv['token'] ?? '' ) ), 0, 24 );
	}

	/**
	 * The payment a customer makes for this invoice: the one already started when it can still be made, else a new one.
	 * Errors are for the customer to read: 'settled' (paid already), 'check' (the business is looking at a payment),
	 * 'replaced' (a newer link took its place), 'under_way' (a payment is being worked on), 'unavailable' (nothing could be
	 * started; what the card service said is in the site's log, in its code only).
	 *
	 * @return array|WP_Error the payment (id, client_secret)
	 */
	public static function intent_for( array $inv ) {
		$what = 'pay-' . (int) $inv['id'];
		$held = ZIC_DB::hold( $what, self::WAIT_PAGE );
		try {
			$now = ZIC_DB::invoice( $inv['id'] );
			return self::the_intent( $now ? $now : $inv, true );   // as the page before this one left it
		} finally {
			if ( $held ) {
				ZIC_DB::let_go( $what );
			}
		}
	}

	private static function the_intent( array $inv, bool $again ) {
		global $wpdb;
		$closed = self::not_open( $inv );
		if ( $closed ) {
			return $closed;
		}
		$kept = (string) ( $inv['payment_intent_id'] ?? '' );
		if ( '' !== $kept ) {
			$pi = ZIC_Stripe::payment_intent( $kept );
			if ( is_wp_error( $pi ) ) {
				if ( 404 !== ZIC_Stripe::status_of( $pi ) ) {
					return self::unavailable( $inv, 'read', $pi );   // not known how it stands: never a second one on a guess
				}
			} elseif ( (string) ( $pi['id'] ?? '' ) !== $kept ) {
				return self::unavailable( $inv, 'read', null );
			} else {
				$state = (string) ( $pi['status'] ?? '' );
				if ( 'succeeded' === $state ) {   // the card service's message about it was lost, or is still on its way
					self::record_payment_succeeded( (int) $inv['id'], $pi );
					$now = ZIC_DB::invoice( $inv['id'] );
					return ( $now ? self::not_open( $now ) : null ) ?? self::settled();
				}
				if ( in_array( $state, array( 'processing', 'requires_capture' ), true ) ) {
					return self::under_way();
				}
				if ( 'canceled' !== $state ) {
					if ( self::still_right( $inv, $pi ) ) {
						return $pi;
					}
					$r = self::retire( $inv, $kept );   // the amount, or the account it goes to, was changed since
					if ( is_wp_error( $r ) ) {
						return in_array( $r->get_error_code(), array( 'settled', 'under_way' ), true ) ? $r : self::unavailable( $inv, 'cancel', $r );
					}
				}
			}
		}
		$pi = ZIC_Stripe::create_payment_intent( (int) $inv['amount_cents'], $inv['currency'], array( 'invoice_id' => $inv['id'], 'invoice_ref' => self::reference( $inv ) ) );
		if ( is_wp_error( $pi ) || '' === (string) ( $pi['id'] ?? '' ) || '' === (string) ( $pi['client_secret'] ?? '' ) ) {
			return self::unavailable( $inv, 'create', $pi );
		}
		$noted = self::keep_intent( $inv, $kept, (string) $pi['id'] );
		if ( 1 === $noted ) {
			return $pi;
		}
		ZIC_Stripe::cancel_payment_intent( (string) $pi['id'] );   // another page's was kept, or the invoice was paid or closed meanwhile
		$now = false === $noted || ! $again ? null : ZIC_DB::invoice( $inv['id'] );
		return $now ? self::the_intent( $now, false ) : self::unavailable( $inv, 'keep', null );
	}

	/** Noted on the invoice before the customer gets it: without that a later page could not give the same one. 1 when it was. */
	private static function keep_intent( array $inv, string $kept, string $pi_id ) {
		global $wpdb;
		$n = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zic_invoices SET payment_intent_id = %s WHERE id = %d AND status = 'pending' AND COALESCE(payment_intent_id, '') = %s",
			$pi_id,
			(int) $inv['id'],
			$kept
		) );
		return false === $n ? false : (int) $n;
	}

	/** Does a started payment still ask what the invoice asks, for the account it would go to now? */
	private static function still_right( array $inv, array $pi ): bool {
		return (int) ( $pi['amount'] ?? 0 ) === ZIC_Stripe::units( (int) $inv['amount_cents'], $inv['currency'] )
			&& strtolower( (string) ( $pi['currency'] ?? '' ) ) === strtolower( (string) $inv['currency'] )
			&& (string) ( $pi['transfer_data']['destination'] ?? '' ) === (string) ZIC_Stripe::connected_account_id()
			&& '' !== (string) ( $pi['client_secret'] ?? '' );
	}

	/**
	 * Make sure a payment can never be made any more ('' is none).
	 *
	 * @return true|WP_Error 'settled' it is paid, 'under_way' it is on its way, or the card service's own error when it is
	 *   not known
	 */
	public static function retire( array $inv, string $pi_id ) {
		if ( '' === $pi_id ) {
			return true;
		}
		$r = ZIC_Stripe::cancel_payment_intent( $pi_id );
		if ( ( ! is_wp_error( $r ) && 'canceled' === ( $r['status'] ?? '' ) ) || 404 === ZIC_Stripe::status_of( $r ) ) {
			return true;
		}
		$pi = ZIC_Stripe::payment_intent( $pi_id );   // neither a paid one nor one cancelled before can be cancelled: look how it stands
		if ( is_wp_error( $pi ) ) {
			return $pi;
		}
		$state = (string) ( $pi['id'] ?? '' ) === $pi_id ? (string) ( $pi['status'] ?? '' ) : '';
		if ( 'canceled' === $state ) {
			return true;
		}
		if ( 'succeeded' === $state ) {
			self::record_payment_succeeded( (int) $inv['id'], $pi );
			return self::settled();
		}
		if ( in_array( $state, array( 'processing', 'requires_capture' ), true ) ) {
			return self::under_way();
		}
		return is_wp_error( $r ) ? $r : new WP_Error( 'odd_answer', 'not cancelled' );
	}

	/** Why there is nothing to pay on this invoice; null while it is open. */
	public static function not_open( array $inv ): ?WP_Error {
		$s = (string) $inv['status'];
		if ( 'check' === $s ) {
			return new WP_Error( 'check', __( 'We have received a payment for this invoice and are looking at it. Please contact us before you pay again.', 'zorderz' ), array( 'status' => 409 ) );
		}
		if ( ZIC_DB::REPLACED === $s ) {
			return new WP_Error( 'replaced', __( 'This pay link is closed. If you have a newer one from us, please use that. If not, please contact us.', 'zorderz' ), array( 'status' => 409 ) );
		}
		return in_array( $s, self::SETTLED, true ) ? self::settled() : null;
	}

	private static function settled(): WP_Error {
		return new WP_Error( 'settled', __( 'This invoice is paid already. Thank you.', 'zorderz' ), array( 'status' => 409 ) );
	}

	private static function under_way(): WP_Error {
		return new WP_Error( 'under_way', __( 'A payment for this invoice is already on its way. There is nothing more to do.', 'zorderz' ), array( 'status' => 409 ) );
	}

	/** What the card service said goes to the log, in its code only; the customer reads one plain sentence. */
	private static function unavailable( array $inv, string $doing, $err ): WP_Error {
		error_log( sprintf( 'Zorderz Invoices: the payment of invoice #%d could not be started (%s: %s%s).', (int) $inv['id'], $doing, is_wp_error( $err ) ? $err->get_error_code() : 'no_answer', ZIC_Stripe::status_of( $err ) ? ', HTTP ' . ZIC_Stripe::status_of( $err ) : '' ) );
		return new WP_Error( 'unavailable', self::down_words(), array( 'status' => 503 ) );
	}

	/** It says nothing about a charge: what an earlier payment came to may be the very thing that could not be read. */
	public static function down_words(): string {
		return __( 'We could not start the payment just now. Please try again in a few minutes, or contact us.', 'zorderz' );
	}

	/* ─────────────────────────── a payment that was made ─────────────────────────── */

	/**
	 * A payment the card service calls made: by its message, or because a pay page finds it so.
	 *
	 * The first one settles the invoice, in one step, so of two at the same moment one does. The same payment told again
	 * changes nothing and writes to nobody; but what a request that died half-way left undone is done then. ANOTHER payment
	 * for an invoice that is settled is kept, and the business is told that there is one to give back.
	 *
	 * @return string first | again (this invoice was settled by another payment) | known (nothing new) | not_ours | failed
	 *   (it could not be written down: the card service is asked to tell it again)
	 */
	public static function record_payment_succeeded( $invoice_id, $pi ) {
		global $wpdb;
		$id    = (int) $invoice_id;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$pi_id = (string) ( $pi['id'] ?? '' );
		if ( '' === $pi_id ) {
			return 'not_ours';
		}
		$inv = ZIC_DB::invoice( $id );
		if ( ! $inv ) {
			return '' === (string) $wpdb->last_error ? 'not_ours' : self::failed( $id );
		}
		// Two sites can share one account with the card service, and both have an invoice 5.
		$ref = (string) ( $pi['metadata']['invoice_ref'] ?? '' );
		if ( '' !== $ref && ! hash_equals( self::reference( $inv ), $ref ) ) {
			return 'not_ours';
		}
		$currency = strtolower( (string) ( $pi['currency'] ?? 'usd' ) );
		$received = ZIC_Stripe::from_units( (int) ( $pi['amount_received'] ?? $pi['amount'] ?? 0 ), $currency );
		$fee      = ZIC_Stripe::from_units( (int) ( $pi['application_fee_amount'] ?? 0 ), $currency );
		$new      = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->prefix}zic_payments (invoice_id, payment_intent_id, amount_cents, application_fee_cents, currency, status, created_at) VALUES (%d, %s, %d, %d, %s, 'succeeded', %s)",
			$id,
			$pi_id,
			$received,
			$fee,
			$currency,
			$now
		) );   // 1: new, 0: here already
		if ( false === $new ) {
			return self::failed( $id );
		}
		$paid  = array( 'amount_cents' => $received, 'application_fee_cents' => $fee, 'currency' => $currency, 'payment_intent_id' => $pi_id );
		$as    = self::settles_as( $inv, $received, $currency );
		$lock  = '' === trim( (string) $inv['freshbooks_invoice_id'] ) ? '' : 'for-' . $inv['freshbooks_invoice_id'];
		$held  = '' !== $lock && ZIC_DB::hold( $lock, self::WAIT_PAYMENT );   // nobody makes another link for its invoice until this one says paid
		$note  = '';
		$first = 0;
		for ( $look = 1; $look <= 3 && 0 === $first; $look++ ) {   // again when it was replaced, or settled by another payment, since it was read
			$fresh = ZIC_DB::invoice( $id );
			$inv   = $fresh ? $fresh : $inv;
			if ( in_array( (string) $inv['status'], self::SETTLED, true ) ) {
				break;
			}
			$note  = ZIC_DB::REPLACED === $inv['status'] ? ZIC_Links::close_newer( $inv ) : '';   // before it is settled: if the site dies in here, the message comes again and all of this is done again
			$first = $wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}zic_invoices SET status = %s, paid_at = %s, payment_intent_id = %s WHERE id = %d AND status = %s",
				$as,
				$now,
				$pi_id,
				$id,
				(string) $inv['status']
			) );
		}
		if ( $held ) {
			ZIC_DB::let_go( $lock );
		}
		if ( ! $first && ! in_array( (string) $inv['status'], self::SETTLED, true ) ) {
			return self::failed( $id );
		}
		if ( $first ) {
			$waiting = (string) ( $inv['payment_intent_id'] ?? '' );
			if ( '' !== $waiting && $waiting !== $pi_id ) {
				ZIC_Stripe::cancel_payment_intent( $waiting, 8 );   // the one its pay page shows: nobody can pay it now
			}
			$row = array_merge( $inv, array( 'status' => $as, 'paid_at' => $now, 'payment_intent_id' => $pi_id, 'note' => trim( $note . ' ' . ZIC_Links::paid_before( $inv ) ) ) );
			if ( 'check' === $as ) {
				/**
				 * Less came in than an invoice asks, or another currency: a person looks before anybody is thanked.
				 *
				 * @param array $row  The invoice's row, with its new status, and 'note': what else there is to say of it.
				 * @param array $pi   The payment as the card service has it.
				 * @param array $paid The same, in this app's figures: amount_cents, application_fee_cents, currency, payment_intent_id.
				 */
				do_action( 'zic_payment_check', $row, $pi, $paid );
			} else {
				/**
				 * An invoice was paid. The same three values.
				 */
				do_action( 'zic_payment_succeeded', $row, $pi, $paid );
			}
			return 'first';
		}
		$inv = ZIC_DB::invoice( $id ) ?? $inv;   // as the first payment left it
		if ( 0 === (int) $new || $pi_id === (string) $inv['payment_intent_id'] ) {
			return 'known';
		}
		/**
		 * A further payment came in for an invoice that was settled already: there is money to give back.
		 *
		 * @param array $inv  The invoice's row, as it was and stays.
		 * @param array $paid The payment: amount_cents, application_fee_cents (hundredths), currency, payment_intent_id.
		 */
		do_action( 'zic_payment_repeated', $inv, $paid );
		return 'again';
	}

	private static function failed( int $invoice_id ): string {
		error_log( 'Zorderz Invoices: a payment of invoice #' . $invoice_id . ' could not be written down; the card service is asked to tell it again.' );
		return 'failed';
	}

	/** What an invoice is once this much has come in, in hundredths. */
	public static function settles_as( array $inv, int $received, string $currency ): string {
		return $received >= (int) $inv['amount_cents'] && strtolower( $currency ) === strtolower( (string) $inv['currency'] ) ? 'paid' : 'check';
	}

	/**
	 * What has come in for an invoice. The payment on its own row is the one it is paid by, for as long as some of it is
	 * left. Where all of that one went back, a payment from before it is what the client paid, and one from after it has to
	 * go back too.
	 *
	 * @param array $pays Its payments, the oldest first.
	 * @param bool  $any  Something was given back just now: then whatever is left is what the client paid, before it or after.
	 * @return array by (that payment, or null), status, back (hundredths given back of it), extra (payments to give back)
	 */
	public static function standing( array $inv, array $pays, bool $any = false ): array {
		$left = static function ( $p ) { return (int) $p['refunded_cents'] < (int) $p['amount_cents']; };
		$by   = null;
		foreach ( in_array( (string) $inv['status'], self::SETTLED, true ) ? $pays : array() as $p ) {
			if ( (string) $p['payment_intent_id'] === (string) $inv['payment_intent_id'] ) {
				$by = $p;
			}
		}
		if ( ! $by ) {
			return array( 'by' => null, 'status' => (string) $inv['status'], 'back' => (int) $inv['refunded_cents'], 'extra' => array() );
		}
		if ( ! $left( $by ) ) {
			foreach ( $pays as $p ) {
				if ( $left( $p ) && ( $any || (int) $p['id'] < (int) $by['id'] ) ) {
					$by = $p;
					break;
				}
			}
		}
		return array(
			'by'     => $by,
			'status' => $left( $by ) ? self::settles_as( $inv, (int) $by['amount_cents'], (string) $by['currency'] ) : 'refunded',
			'back'   => (int) $by['refunded_cents'],
			'extra'  => array_values( array_filter( $pays, static function ( $p ) use ( $left, $by ) { return $left( $p ) && $p['id'] !== $by['id']; } ) ),
		);
	}
}
