<?php
/**
 * Routes for the invoicing module.
 *
 *   - The hosted pay page at /pay/<token> (a rewrite, not REST).
 *   - The Stripe webhook + the payment-intent starter, both registered under the
 *     theme's single ZDZ_REST_NS constant so the namespace is never typed twice.
 *
 * If the theme (which defines ZDZ_REST_NS) is absent, the REST routes decline to
 * register rather than fatal, like the rest of the bundle.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_REST {

	/** Public route base within ZDZ_REST_NS. */
	const ROUTE_BASE = '/invoicing';

	public static function add_rewrites() {
		add_rewrite_rule( '^pay/([^/]+)/?$', 'index.php?zic_pay_token=$matches[1]', 'top' );
		add_filter(
			'query_vars',
			function ( $v ) {
				$v[] = 'zic_pay_token';
				return $v;
			}
		);
	}

	/** A pay page opens for anyone who has its address: an account in Privacy View is never sent one. */
	public static function secret_links( $rows ) {
		$rows   = is_array( $rows ) ? $rows : array();
		$rows[] = array( 'path' => 'pay', 'query' => 'zic_pay_token', 'key' => 'token', 'whole' => 32 );
		return $rows;
	}

	public static function register_routes() {
		if ( ! defined( 'ZDZ_REST_NS' ) ) {
			return;
		}
		register_rest_route(
			ZDZ_REST_NS,
			self::ROUTE_BASE . '/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'webhook' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			ZDZ_REST_NS,
			self::ROUTE_BASE . '/payment-intent',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'payment_intent' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** URL a hosted pay page posts to when starting a payment. */
	public static function payment_intent_url() {
		if ( ! defined( 'ZDZ_REST_NS' ) ) {
			return '';
		}
		return esc_url_raw( rest_url( ZDZ_REST_NS . self::ROUTE_BASE . '/payment-intent' ) );
	}

	public static function maybe_render_payment_page() {
		$tok = get_query_var( 'zic_pay_token' );
		if ( ! $tok ) {
			return;
		}
		// Found or not, it is one customer's page: no cache keeps it, no search engine lists it, no other site learns its address.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		if ( class_exists( 'ZDZ_Share_Link' ) ) {
			ZDZ_Share_Link::send_private_headers();
		}
		$inv = ZIC_DB::invoice_by_token( (string) $tok );
		list( $inv, $no, $failed ) = self::page_state( $inv, wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page_state() only looks whether two marks are there
		include ZIC_PLUGIN_DIR . 'templates/payment-page.php';
		exit;
	}

	/**
	 * What a pay page shows: [ the invoice as it stands now, why there is nothing to pay on it (WP_Error) or null, did a
	 * try to pay it fail just now ].
	 *
	 * A customer who comes back from paying (the card service's redirect_status, or this app's own zic_paid) can be here
	 * before the card service's message is, or that message can be lost. So the payment itself is asked how it stands, and a
	 * payment that was made is written down.
	 *
	 * @param array $get The address' query.
	 */
	public static function page_state( ?array $inv, array $get ): array {
		if ( ! $inv ) {
			return array( null, null, false );
		}
		$no   = ZIC_Payment_Engine::not_open( $inv );
		$back = is_scalar( $get['redirect_status'] ?? null ) ? (string) $get['redirect_status'] : '';
		if ( $no || ( '' === $back && empty( $get['zic_paid'] ) ) || '' === (string) ( $inv['payment_intent_id'] ?? '' ) ) {
			return array( $inv, $no, false );
		}
		$r   = ZIC_Payment_Engine::intent_for( $inv );
		$now = ZIC_DB::invoice( $inv['id'] );
		if ( is_wp_error( $r ) ) {
			$no = $r;
			if ( 'unavailable' === $r->get_error_code() && 'failed' !== $back ) {
				$no = new WP_Error( 'unknown', __( 'We could not tell if the payment went through. Please open this page again before you try once more, or contact us.', 'zorderz' ) );
			}
		}
		return array( $now ? $now : $inv, $no, 'failed' === $back );
	}

	/** The payment for the invoice behind a pay page: always the same one, whichever page asks (ZIC_Payment_Engine::intent_for()). */
	public static function payment_intent( $req ) {
		$inv = ZIC_DB::invoice_by_token( $req->get_param( 'token' ) );
		if ( ! $inv ) {
			return new WP_Error( 'nf', 'not found', array( 'status' => 404 ) );
		}
		$r = ZIC_Payment_Engine::intent_for( $inv );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return array( 'client_secret' => $r['client_secret'] );
	}

	public static function webhook( $req ) {
		$sig    = $req->get_header( 'stripe_signature' );
		$raw    = $req->get_body();
		$secret = get_option( 'zic_stripe_webhook_secret' );
		if ( ! $secret || ! self::verify_sig( $raw, $sig, $secret ) ) {
			return new WP_Error( 'bad_sig', 'bad signature', array( 'status' => 400 ) );
		}
		$evt = json_decode( $raw, true );
		if ( ! is_array( $evt ) ) {
			return new WP_Error( 'bad_json', 'bad', array( 'status' => 400 ) );
		}
		global $wpdb;
		$t_wh     = $wpdb->prefix . 'zic_webhook_events';
		$event_id = isset( $evt['id'] ) ? (string) $evt['id'] : '';
		if ( '' === $event_id ) {
			return new WP_Error( 'bad_json', 'bad', array( 'status' => 400 ) );
		}
		// The card service delivers a message at least once: the same one can come again, and is kept as one row. The row says
		// that it came, not that it was worked through (the site can die in between), so a payment that is told again is
		// looked at again: record_payment_succeeded() changes nothing and writes to nobody for one that is written down.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$t_wh} (stripe_event_id, type, payload, created_at) VALUES (%s, %s, %s, %s)",
				$event_id,
				( $evt['type'] ?? '' ),
				$raw,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		if ( ( $evt['type'] ?? '' ) === 'payment_intent.succeeded' ) {
			$pi         = is_array( $evt['data']['object'] ?? null ) ? $evt['data']['object'] : array();
			$invoice_id = isset( $pi['metadata']['invoice_id'] ) ? (int) $pi['metadata']['invoice_id'] : 0;
			if ( $invoice_id && 'failed' === ZIC_Payment_Engine::record_payment_succeeded( $invoice_id, $pi ) ) {
				return new WP_Error( 'retry', 'not recorded', array( 'status' => 500 ) );   // the card service tells it again
			}
		}
		return array( 'received' => true ) + ( 0 === $inserted ? array( 'duplicate' => true ) : array() );
	}

	/**
	 * Is the message signed with our secret? While a secret is being changed at the card service, a message carries a
	 * signature for the old one and one for the new one, for up to a day: any of them that fits is enough.
	 */
	protected static function verify_sig( $raw, $header, $secret ) {
		$at   = '';
		$sigs = array();
		foreach ( explode( ',', (string) $header ) as $p ) {
			$kv = explode( '=', trim( $p ), 2 );
			if ( 2 === count( $kv ) && 't' === $kv[0] ) {
				$at = $kv[1];
			} elseif ( 2 === count( $kv ) && 'v1' === $kv[0] ) {
				$sigs[] = $kv[1];
			}
		}
		if ( '' === $at ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $at . '.' . $raw, (string) $secret );
		foreach ( $sigs as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}
		return false;
	}
}
