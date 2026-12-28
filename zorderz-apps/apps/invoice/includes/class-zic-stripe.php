<?php
/**
 * Thin Stripe REST client for the invoicing module.
 *
 * PLATFORM FEE: from zic_platform_fee_rate(), an admin setting that is off (0)
 * until it is set. It is only ever charged as a Stripe Connect application fee,
 * and only when a connected (merchant) account is configured; with no connected
 * account a payment is a plain charge on the site's own Stripe account.
 *
 * AMOUNTS: this app keeps hundredths of a unit in every currency (ZIC_Money).
 * Stripe counts each currency in its own smallest unit, and units() and
 * from_units() are the only places that know how.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Stripe {

	const API = 'https://api.stripe.com/v1';

	/**
	 * How many digits Stripe counts in a currency that has not two, by its own documents. Not always the currency's own:
	 *   MGA        taken in whole ariary;
	 *   ISK, UGX   have no smaller unit any more, but Stripe still wants them as if they had: 5 kronur is 500, and the last
	 *              two digits are always 00 (whole());
	 *   HUF, TWD   are charged with two digits like most, so they do not stand here; only Stripe's payouts of them are whole;
	 *   BHD ... TND  are counted in thousandths, the last digit always 0, which hundredths of a unit always are.
	 */
	const DIGITS = array(
		'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'MGA' => 0,
		'PYG' => 0, 'RWF' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
		'BHD' => 3, 'JOD' => 3, 'KWD' => 3, 'OMR' => 3, 'TND' => 3,
	);

	/** Taken with two digits, but only in whole units. */
	const WHOLE = array( 'ISK', 'UGX' );

	public static function secret() {
		return get_option( 'zic_stripe_secret', '' );
	}

	public static function connected_account_id() {
		return get_option( 'zic_stripe_connected_account', '' );
	}

	/** The smallest amount of a currency that can be charged, in hundredths: 100 (one yen) or 1 (one cent). */
	public static function smallest( $currency ): int {
		$c = ZIC_Money::code( $currency );
		return 0 === ( self::DIGITS[ $c ] ?? 2 ) || in_array( $c, self::WHOLE, true ) ? 100 : 1;
	}

	/** Hundredths of a unit as Stripe counts that currency; null when it cannot be said so (half a yen). */
	public static function units( $hundredths, $currency ): ?int {
		$h = (int) $hundredths;
		if ( 0 !== $h % self::smallest( $currency ) ) {
			return null;
		}
		$d = self::DIGITS[ ZIC_Money::code( $currency ) ] ?? 2;
		return 0 === $d ? intdiv( $h, 100 ) : ( 3 === $d ? $h * 10 : $h );
	}

	/** An amount from Stripe in hundredths of a unit. */
	public static function from_units( $units, $currency ): int {
		$d = self::DIGITS[ ZIC_Money::code( $currency ) ] ?? 2;
		return 0 === $d ? (int) $units * 100 : ( 3 === $d ? (int) round( (int) $units / 10 ) : (int) $units );
	}

	/**
	 * The application (platform) fee for a given charge, both in hundredths, in whole steps of what the currency can be
	 * charged in.
	 *
	 * Clamped to never meet or exceed the charge (Stripe rejects a fee >= amount
	 * on a destination charge). Zero whenever the rate is 0 or amount is 0.
	 */
	public static function platform_fee_cents( $amount_cents, $currency = '' ) {
		$amount_cents = (int) $amount_cents;
		$step         = self::smallest( $currency );
		$fee          = (int) round( $amount_cents * zic_platform_fee_rate() / $step ) * $step;
		if ( $fee < 0 ) {
			$fee = 0;
		}
		if ( $amount_cents > 0 && $fee >= $amount_cents ) {
			$fee = $amount_cents - $step;
		}
		return $fee;
	}

	/**
	 * Start a payment of $amount_cents hundredths. No Idempotency-Key goes with it: Stripe keeps its first answer under a key
	 * for a day, an error too, so one error that passes would close a pay page for a day. That an invoice has one payment is
	 * seen to by ZIC_Payment_Engine::intent_for().
	 */
	public static function create_payment_intent( $amount_cents, $currency, $metadata = array() ) {
		$currency = $currency ?: 'usd';
		$units    = self::units( $amount_cents, $currency );
		if ( null === $units || $units <= 0 ) {
			return new WP_Error( 'bad_amount', 'This amount cannot be charged in ' . strtoupper( $currency ) . '.' );
		}
		$body = array(
			'amount'                              => $units,
			'currency'                            => $currency,
			'automatic_payment_methods[enabled]'  => 'true',
		);

		// Stripe Connect is optional. When a connected account is set, route the
		// funds to it (destination charge) and retain the disclosed platform fee
		// on this site's account. When it is not set, this is a plain charge and
		// no application fee is possible.
		$dest = self::connected_account_id();
		if ( $dest ) {
			$body['transfer_data[destination]'] = $dest;
			$fee = self::units( self::platform_fee_cents( (int) $amount_cents, $currency ), $currency );
			if ( $fee > 0 ) {
				$body['application_fee_amount'] = $fee;
			}
		}

		foreach ( (array) $metadata as $k => $v ) {
			$body[ "metadata[$k]" ] = $v;
		}
		return self::request( 'POST', '/payment_intents', $body );
	}

	/** One payment as Stripe has it now. A payment it does not know (another account, test keys) is the error 'resource_missing'. */
	public static function payment_intent( $id ) {
		return self::request( 'GET', '/payment_intents/' . rawurlencode( (string) $id ) );
	}

	/** Close a payment nobody has made, so that it can never be made. Stripe refuses for one that is made or on its way. */
	public static function cancel_payment_intent( $id, $timeout = 25 ) {
		return self::request( 'POST', '/payment_intents/' . rawurlencode( (string) $id ) . '/cancel', array(), '', (int) $timeout );
	}

	/**
	 * What Stripe has given back of a payment, in hundredths, whoever gave it and wherever; or its error.
	 *
	 * @return int|WP_Error
	 */
	public static function refunded_of( $id, $currency ) {
		$r = self::request( 'GET', '/refunds?payment_intent=' . rawurlencode( (string) $id ) . '&limit=100' );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( ! is_array( $r['data'] ?? null ) ) {
			return new WP_Error( 'odd_answer', 'an answer without the refunds' );
		}
		$n = 0;
		foreach ( $r['data'] as $x ) {
			if ( is_array( $x ) && ! in_array( (string) ( $x['status'] ?? '' ), array( 'failed', 'canceled' ), true ) ) {
				$n += (int) ( $x['amount'] ?? 0 );
			}
		}
		return self::from_units( $n, $currency );
	}

	/** The HTTP status Stripe refused with; 0 when it did not answer, or when $r is no error. */
	public static function status_of( $r ): int {
		return is_wp_error( $r ) ? (int) ( ( (array) $r->get_error_data() )['http'] ?? 0 ) : 0;
	}

	/**
	 * Give back $amount_cents hundredths of one payment. $pi: that payment as Stripe has it. What the connected account
	 * received comes back from it, and the platform's fee goes back too, when the payment had them: the payment says so,
	 * not the settings, which may have changed since. $once: a key that names this very refund; Stripe answers the same key
	 * with the refund it made already.
	 */
	public static function create_refund( array $pi, $amount_cents, $currency = 'usd', $once = '' ) {
		$units = self::units( $amount_cents, $currency );
		if ( null === $units || $units <= 0 ) {
			return new WP_Error( 'bad_amount', ZIC_Money::refusal( $currency ) );
		}
		$body = array(
			'payment_intent' => (string) ( $pi['id'] ?? '' ),
			'amount'         => $units,
		);
		if ( '' !== (string) ( $pi['transfer_data']['destination'] ?? '' ) ) {
			$body['reverse_transfer'] = 'true';
		}
		if ( (int) ( $pi['application_fee_amount'] ?? 0 ) > 0 ) {
			$body['refund_application_fee'] = 'true';
		}
		$key = '' !== (string) $once ? 'zic-refund-' . hash( 'sha256', $once . '|' . http_build_query( $body ) ) : '';
		return self::request( 'POST', '/refunds', $body, $key );
	}

	/**
	 * One request. An error's code is Stripe's own ("resource_missing", "idempotency_key_in_use") or 'stripe_http', and its
	 * message is for an administrator only: it can name the account, so it never goes to a customer.
	 */
	public static function request( $method, $path, $body = null, $once = '', $timeout = 25 ) {
		$sec = self::secret();
		if ( ! $sec ) {
			return new WP_Error( 'no_secret', 'Stripe secret not configured' );
		}
		$args = array(
			'method'  => $method,
			'timeout' => (int) $timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . $sec,
				'Content-Type'  => 'application/x-www-form-urlencoded',
			),
		);
		if ( '' !== (string) $once ) {
			$args['headers']['Idempotency-Key'] = (string) $once;
		}
		if ( null !== $body ) {
			$args['body'] = http_build_query( $body, '', '&' );
		}
		$r = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = wp_remote_retrieve_response_code( $r );
		$json = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( $code < 200 || $code >= 300 ) {
			$e    = is_array( $json ) && is_array( $json['error'] ?? null ) ? $json['error'] : array();
			$name = is_string( $e['code'] ?? null ) && preg_match( '/\A[a-z0-9_]{1,60}\z/', $e['code'] ) ? $e['code'] : 'stripe_http';
			$said = is_string( $e['message'] ?? null ) ? substr( $e['message'], 0, 400 ) : '';
			return new WP_Error( $name, 'HTTP ' . $code . ( '' !== $said ? ': ' . $said : '' ), array( 'http' => (int) $code ) );
		}
		return is_array( $json ) ? $json : array();
	}
}
