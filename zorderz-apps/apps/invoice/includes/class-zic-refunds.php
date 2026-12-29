<?php
/**
 * Giving money back.
 *
 * Money goes back on ONE payment, the one Refund stands beside: an invoice can have been paid twice. All that goes back on
 * one invoice goes one after the other, and the form holds what its page showed of the invoice's payments (seen()): a second
 * press, or one from another window, gives back nothing once anything has changed.
 *
 * The card service is asked first how much it has given back, of EVERY payment of the invoice. The rows here can be behind
 * (given back at the card service itself, written by an earlier version, an answer that was lost), and the payment to give
 * back may be the only one that is left. Where it says something else than the rows, they are put right and nothing goes
 * back on that press. After a refund it is asked again, and what it says is what the page says.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Refunds {

	public static function handle_refund_post() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can do this.', 'zorderz' ) );
		}
		check_admin_referer( 'zic_refund' );
		ignore_user_abort( true );   // a page closed too soon stops nothing half-way
		$typed = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
		$seen  = isset( $_POST['seen'] ) ? (string) preg_replace( '/[^0-9:,]/', '', sanitize_text_field( wp_unslash( $_POST['seen'] ) ) ) : '';
		list( $type, $text ) = self::press( absint( $_POST['invoice_id'] ?? 0 ), absint( $_POST['payment_id'] ?? 0 ), $typed, $seen, ! empty( $_POST['ask'] ) );
		ZIC_Said::say( $type, $text );
		ZIC_Said::show( 'zic_dashboard' );
	}

	/**
	 * One press of Refund, or of "Check with the card service" ($ask).
	 *
	 * @param string $seen What its page showed of the invoice's payments: seen().
	 * @return string[] [ success | warning | error, what happened, for the page ]
	 */
	public static function press( int $invoice_id, int $payment_id, string $typed, string $seen, bool $ask = false ): array {
		if ( ! ZIC_DB::hold( 'refund-' . $invoice_id, 30 ) ) {
			return array( 'warning', __( 'Something is being given back on this invoice at this moment, so this press did nothing. Open this page again in a minute.', 'zorderz' ) );
		}
		try {
			return self::give_back( $invoice_id, $payment_id, $typed, $seen, $ask );
		} finally {
			ZIC_DB::let_go( 'refund-' . $invoice_id );
		}
	}

	private static function give_back( int $invoice_id, int $payment_id, string $typed, string $seen, bool $ask ): array {
		$inv  = ZIC_DB::invoice( $invoice_id );
		$pays = ZIC_DB::payments_for( array( $invoice_id ) )[ $invoice_id ] ?? array();
		$pay  = null;
		foreach ( $pays as $p ) {
			if ( $payment_id === (int) $p['id'] ) {
				$pay = $p;
			}
		}
		if ( ! $inv || ! $pay ) {
			return array( 'error', __( 'That payment is not known here, so nothing was given back.', 'zorderz' ) );
		}
		/* translators: 1: an invoice's number, 2: a client's name */
		$of    = sprintf( __( 'invoice #%1$d (%2$s)', 'zorderz' ), $invoice_id, ZIC_Links::client( $inv ) );
		$money = static function ( $hundredths, $p ) { return ZIC_Money::text( $hundredths, $p['currency'] ); };
		$none  = static function ( string $why ) use ( $of ) {
			/* translators: 1: "invoice #7 (Morgan Example)", 2: a sentence that says why */
			return array( 'error', sprintf( __( 'Nothing was given back on %1$s: %2$s', 'zorderz' ), $of, $why ) );
		};

		if ( self::seen( $pays ) !== $seen ) {
			/* translators: 1: "invoice #7 (Morgan Example)", 2: what has happened since */
			return array( 'warning', sprintf( __( 'Nothing more was given back on %1$s: %2$s This is how it stands now. If there is more to give, press Refund again.', 'zorderz' ), $of, self::since( $pays, $seen ) ) );
		}

		$real = $news = array();
		$rest = false;
		foreach ( $pays as $p ) {
			$gone = ZIC_Stripe::refunded_of( $p['payment_intent_id'], $p['currency'] );
			if ( is_wp_error( $gone ) ) {
				return $none( self::why( $gone ) );
			}
			if ( $gone < (int) $p['refunded_cents'] ) {   // less than this page has is believed only of a payment this account knows, not of one of another account or of test keys
				$known = ZIC_Stripe::payment_intent( $p['payment_intent_id'] );
				if ( is_wp_error( $known ) ) {
					return $none( self::why( $known ) );
				}
			}
			$rest = $rest || $gone < (int) $p['amount_cents'];
			if ( $gone === (int) $p['refunded_cents'] ) {
				continue;
			}
			$real[ (int) $p['id'] ] = $gone;
			$news[] = 1 === count( $pays )
				/* translators: 1: what was given back, 2: what this page had */
				? sprintf( __( 'The card service says that %1$s of this payment is given back, not %2$s.', 'zorderz' ), $money( $gone, $p ), $money( $p['refunded_cents'], $p ) )
				/* translators: 1: what was given back, 2: the payment's amount, 3: its date, 4: what this page had */
				: sprintf( __( 'The card service says that %1$s of its payment of %2$s (%3$s) is given back, not %4$s.', 'zorderz' ), $money( $gone, $p ), $money( $p['amount_cents'], $p ), ZIC_DB::when( $p['created_at'] ), $money( $p['refunded_cents'], $p ) );
		}
		if ( $news ) {
			$more = self::write( $inv, $real );
			return array( 'warning', implode( ' ', array_filter( array(
				/* translators: 1: "invoice #7 (Morgan Example)", 2: what the card service says */
				sprintf( __( 'Nothing more was given back on %1$s. %2$s This page now says so too.', 'zorderz' ), $of, implode( ' ', $news ) ),
				$more,
				$rest ? __( 'If there is more to give, press Refund again.', 'zorderz' ) : '',
			) ) ) );
		}
		if ( $ask ) {
			/* translators: %s: "invoice #7 (Morgan Example)" */
			return array( 'success', sprintf( __( 'The card service says the same as this page about %s. Nothing was given back just now.', 'zorderz' ), $of ) );
		}

		$before = (int) $pay['refunded_cents'];
		$left   = max( 0, (int) $pay['amount_cents'] - $before );
		$amount = ZIC_Money::read( $typed, $pay['currency'] );
		if ( null === $amount ) {
			return $none( ZIC_Money::refusal( $pay['currency'] ) );
		}
		if ( $amount <= 0 || $amount > $left ) {
			/* translators: %s: an amount of money */
			return $none( sprintf( __( 'at most %s of this payment can be given back.', 'zorderz' ), $money( $left, $pay ) ) );
		}
		$id = (string) $pay['payment_intent_id'];
		$pi = ZIC_Stripe::payment_intent( $id );   // it says whether another account shared in it
		if ( is_wp_error( $pi ) || (string) ( $pi['id'] ?? '' ) !== $id ) {
			return $none( self::why( $pi ) );
		}
		// One key for this amount from here, so a press after a lost answer cannot give it twice. Another key once the card
		// service has said no, or its yes came to nothing: it repeats its first answer under a key for a day.
		$tries   = 'zic_refund_try_' . $payment_id;
		$new_key = static function () use ( $tries ) { set_transient( $tries, 1 + (int) get_transient( $tries ), 2 * DAY_IN_SECONDS ); };
		$r       = ZIC_Stripe::create_refund( $pi, $amount, $pay['currency'], $id . '|' . $before . '|' . (int) get_transient( $tries ) );
		$http    = ZIC_Stripe::status_of( $r );
		$busy    = in_array( $http, array( 409, 429 ), true );
		$refused = is_wp_error( $r ) && ( 'bad_amount' === $r->get_error_code() || 'no_secret' === $r->get_error_code() || ( $http >= 400 && $http < 500 && ! $busy ) );
		$gone    = $refused ? $before : ZIC_Stripe::refunded_of( $id, $pay['currency'] );   // refused is refused; after anything else it is asked what it has given back
		if ( is_wp_error( $r ) ) {
			if ( $http && ! $busy ) {
				$new_key();
			}
			if ( is_wp_error( $gone ) || ( ! $refused && $gone <= $before && in_array( $http, array( 0, 409 ), true ) ) ) {
				/* translators: 1: an amount of money, 2: "invoice #7 (Morgan Example)" */
				return array( 'error', sprintf( __( 'The card service did not answer, so it is not certain that %1$s was given back on %2$s. Press Refund again in a few minutes with the same amount: the card service is asked first, and it cannot be given back twice.', 'zorderz' ), $money( $amount, $pay ), $of ) );
			}
			if ( $gone <= $before ) {
				return $none( self::why( $r ) );
			}
		} elseif ( is_wp_error( $gone ) ) {
			$gone = $before + $amount;   // its yes has to do
		} elseif ( $gone <= $before ) {
			$new_key();   // a yes it had kept from an earlier press, for a refund that was cancelled or failed since
			return $none( __( 'the card service took the refund, but it shows nothing given back. Look at the payment there, then press Refund again.', 'zorderz' ) );
		}
		$more = self::write( $inv, array( $payment_id => $gone ), $payment_id );
		/* translators: 1: an amount of money, 2: "invoice #7 (Morgan Example)" */
		return array( 'success', trim( sprintf( __( '%1$s was given back on %2$s.', 'zorderz' ), $money( $gone - $before, $pay ), $of ) . ' ' . $more ) );
	}

	/** The payments of an invoice as a page shows them, for its Refund buttons: "12:0,15:25000". */
	public static function seen( array $pays ): string {
		return implode( ',', array_map( static function ( $p ) { return (int) $p['id'] . ':' . (int) $p['refunded_cents']; }, $pays ) );
	}

	/** What has happened to them since a page showed $seen: whoever pressed twice reads how much the first press gave back. */
	private static function since( array $pays, string $seen ): string {
		$more = 0;
		foreach ( $pays as $p ) {
			if ( preg_match( '/(?:^|,)' . (int) $p['id'] . ':(\d+)/', $seen, $m ) ) {
				$more += (int) $p['refunded_cents'] - (int) $m[1];
			}
		}
		return $more > 0
			/* translators: %s: an amount of money */
			? sprintf( __( '%s went back since your page was drawn.', 'zorderz' ), ZIC_Money::text( $more, $pays[0]['currency'] ) )
			: __( 'its payments are not as they were when your page was drawn.', 'zorderz' );
	}

	/**
	 * These payments have so much given back: their rows say so, and the invoice what they add up to. Where the payment that
	 * settled it is gone whole and another is left, that one is what the client paid: it takes its place, and nobody is asked
	 * to give it back too.
	 *
	 * @param array $real    payment id => hundredths
	 * @param int   $pressed the payment whose Refund was pressed
	 * @return string what else there is to say
	 */
	private static function write( array $inv, array $real, int $pressed = 0 ): string {
		global $wpdb;
		$ok = true;
		foreach ( $real as $id => $hundredths ) {
			$ok = false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zic_payments SET refunded_cents = %d WHERE id = %d", (int) $hundredths, (int) $id ) ) && $ok;
		}
		$is = ZIC_Payment_Engine::standing( $inv, ZIC_DB::payments_for( array( $inv['id'] ) )[ (int) $inv['id'] ] ?? array(), true );
		if ( $ok && $is['by'] ) {
			$ok = false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zic_invoices SET status = %s, refunded_cents = %d, payment_intent_id = %s WHERE id = %d", $is['status'], $is['back'], $is['by']['payment_intent_id'], (int) $inv['id'] ) );
		}
		if ( ! $ok ) {
			return __( 'It could not be written down here, so this page may still show it as it was. The next press of Refund puts that right.', 'zorderz' );
		}
		return $is['by'] && $is['by']['payment_intent_id'] !== $inv['payment_intent_id'] && (int) $is['by']['id'] !== $pressed
			/* translators: %s: an amount of money */
			? sprintf( __( 'The invoice is still paid, by its other payment of %s.', 'zorderz' ), ZIC_Money::text( $is['by']['amount_cents'], $is['by']['currency'] ) )
			: '';
	}

	/** Why the card service did not do it, for the office. */
	private static function why( $err ): string {
		$http = ZIC_Stripe::status_of( $err );
		if ( is_wp_error( $err ) && 'no_secret' === $err->get_error_code() ) {
			return __( 'the key of the card service is missing (Invoices, Settings).', 'zorderz' );
		}
		if ( is_wp_error( $err ) && 'bad_amount' === $err->get_error_code() ) {
			return $err->get_error_message();
		}
		if ( 401 === $http ) {
			return __( 'the card service did not accept this site\'s key (Invoices, Settings).', 'zorderz' );
		}
		return $http >= 400 && $http < 500 && ! in_array( $http, array( 409, 429 ), true )
			/* translators: %s: what the card service answered */
			? sprintf( __( 'the card service said: %s', 'zorderz' ), $err->get_error_message() )
			: __( 'the card service did not answer. Try again in a few minutes.', 'zorderz' );
	}
}
