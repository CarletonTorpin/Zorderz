<?php
/**
 * ZEST_Docs_Gate - the site's only way into the Document desk's store (the documents gateway, gateway/docs-gate/).
 *
 *   this site (this class)                            the gateway
 *   seal()  customer details, lines and notes   -->   checks the signature; nothing else gets in
 *           are locked HERE with the sealing key        a list: numbers, totals, states, dates (no names)
 *   call()  every request is signed                     one locked file per version of a document
 *           (HMAC-SHA256 with the signing secret)
 *
 * Settings, constants first:
 *   address         ZDZ_DOCS_GATE_URL      else the Credentials page (option zest_docs_gate_url)
 *   signing secret  ZDZ_DOCS_GATE_SECRET   else the Credentials page; 32 characters or more, the same as the gateway's
 *   sealing key     ZDZ_DOCS_KEY           else the Credentials page; base64 of 32 bytes; it never leaves this site
 * There is no default address: nothing set means not configured, and nothing is sent anywhere.
 *
 * The store holds locked text only. Without the sealing key no document in it can ever be read again, by design: keep a
 * copy of the key off the site.
 *
 * Nothing here throws. call() answers [ 'ok' => true, 'result' => ... ] or
 * [ 'ok' => false, 'error' => code, 'message' => plain words, 'http' => status ].
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Docs_Gate {

	/** Letters a temporary number is drawn from: no 0, O, 1, I or L, so it is read aloud cleanly. */
	const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	/** The entry on Zorderz -> Credentials, and the rows its fields are kept in. */
	const CRED_SERVICE = 'docs_gate';
	const URL_OPTION   = 'zest_docs_gate_url';
	const SECRET_ROW   = 'zdz_core_docs_gate_secret';
	const KEY_ROW      = 'zdz_core_docs_key';

	/** The shortest signing secret the gateway accepts. */
	const SECRET_MIN = 32;

	/** Tests: a callable( $url, $args ) used in place of the HTTP request; and the two keys in place of the settings. */
	public static $transport = null;
	public static $secret    = null;
	public static $key       = null;

	/** This request's values from the Credentials page. */
	private static $creds = null;

	/* ------------------------------------------------------------------ settings */

	/**
	 * The documents gateway on Zorderz -> Credentials (filter zdz_core_credentials_services): its address, the signing
	 * secret and the sealing key. The two keys are sealed at rest and never shown.
	 */
	public static function credentials_service( $services ) {
		$services = is_array( $services ) ? $services : array();
		if ( ! class_exists( 'ZDZ_Core_Crypto' ) ) {
			return $services;
		}
		$who = __( 'Estimates: the Document desk', 'zorderz' );
		$services[ self::CRED_SERVICE ] = array(
			'kind'          => 'app',
			'label'         => __( 'Document desk storage', 'zorderz' ),
			'group'         => __( 'Estimates', 'zorderz' ),
			'note'          => __( 'Where the Document desk keeps its estimates, invoices and payments: the documents gateway you run. The signing secret must be the same as the gateway\'s. The sealing key locks every customer detail before it leaves this site and is never sent anywhere: without it the stored documents can never be read again, so keep a copy off the site, and never change it once the desk has documents. A constant in wp-config.php (ZDZ_DOCS_GATE_URL, ZDZ_DOCS_GATE_SECRET, ZDZ_DOCS_KEY) wins over what is saved here.', 'zorderz' ),
			'fields'        => array(
				'url'         => array( __( 'Gateway address (https)', 'zorderz' ), false, 'valid' => array( __CLASS__, 'valid_url' ) ),
				'secret'      => array( __( 'Signing secret (32 characters or more)', 'zorderz' ), true, 'valid' => array( __CLASS__, 'valid_secret' ) ),
				'sealing_key' => array( __( 'Sealing key (32 bytes, base64)', 'zorderz' ), true, 'valid' => array( __CLASS__, 'valid_key' ) ),
			),
			'required'      => array( 'url', 'secret', 'sealing_key' ),
			'canonical'     => array( 'url' => self::URL_OPTION, 'secret' => self::SECRET_ROW, 'sealing_key' => self::KEY_ROW ),
			'create_copies' => false,
			'copies'        => array(
				'url'         => array( self::URL_OPTION => array( ZDZ_Core_Crypto::PLAIN, $who ) ),
				'secret'      => array( self::SECRET_ROW => array( ZDZ_Core_Crypto::FIXED, $who ) ),
				'sealing_key' => array( self::KEY_ROW => array( ZDZ_Core_Crypto::FIXED, $who ) ),
			),
		);
		return $services;
	}

	/** The two keys never leave in a data export. */
	public static function export_secret_names( $names ): array {
		return array_merge( is_array( $names ) ? $names : array(), array( self::SECRET_ROW, self::KEY_ROW ) );
	}

	/** What breaks when the site's salts change: the keys kept on the Credentials page are sealed under them. */
	public static function salt_watch( $lines, $changed ) {
		$lines = is_array( $lines ) ? $lines : array();
		if ( in_array( 'auth', (array) $changed, true ) && function_exists( 'get_option' )
			&& ( '' !== (string) get_option( self::KEY_ROW, '' ) || '' !== (string) get_option( self::SECRET_ROW, '' ) ) ) {
			$lines[] = __( 'The Document desk cannot open its documents: type its signing secret and its sealing key again on Zorderz → Credentials, the same ones as before.', 'zorderz' );
		}
		return $lines;
	}

	/** An https address: a host, an optional port and path, no query. PURE. */
	public static function valid_url( $v ): bool {
		return 1 === preg_match( '#^https://[a-z0-9.-]+(:\d{1,5})?(/[A-Za-z0-9._/-]*)?\z#i', (string) $v );
	}

	/** 32 printable characters or more, no spaces. PURE. */
	public static function valid_secret( $v ): bool {
		return strlen( (string) $v ) >= self::SECRET_MIN && 1 === preg_match( '/^[\x21-\x7E]+\z/', (string) $v );
	}

	/** Base64 of exactly 32 bytes. PURE. */
	public static function valid_key( $v ): bool {
		$bin = base64_decode( (string) $v, true );
		return false !== $bin && 32 === strlen( $bin );
	}

	/** A value from the Credentials page ('' when it holds none). */
	private static function cred( string $field ): string {
		if ( null === self::$creds ) {
			if ( ! class_exists( 'ZDZ_Core_Credentials' ) || ! method_exists( 'ZDZ_Core_Credentials', 'current_values' ) ) {
				return '';   // the theme is not loaded yet: asked again later in the request
			}
			try {
				self::$creds = (array) ZDZ_Core_Credentials::current_values( self::CRED_SERVICE );
			} catch ( \Throwable $e ) {
				self::$creds = array();
			}
		}
		return trim( (string) ( self::$creds[ $field ] ?? '' ) );
	}

	/** Forget this request's credential values (after a save; the tests). */
	public static function flush_creds(): void {
		self::$creds = null;
	}

	private static function constant_or( string $name, string $fallback ): string {
		if ( defined( $name ) ) {
			$v = constant( $name );
			if ( is_string( $v ) && '' !== trim( $v ) ) {
				return trim( $v );
			}
		}
		return $fallback;
	}

	/** The gateway's address, or '' when none is set or it is not an https address. */
	public static function url(): string {
		$u = self::constant_or( 'ZDZ_DOCS_GATE_URL', '' );
		if ( '' === $u ) {
			$u = trim( (string) get_option( self::URL_OPTION, '' ) );
		}
		$u = rtrim( $u, '/' );
		return self::valid_url( $u ) ? $u : '';
	}

	private static function secret(): string {
		if ( null !== self::$secret ) {
			return (string) self::$secret;
		}
		$c = self::constant_or( 'ZDZ_DOCS_GATE_SECRET', '' );
		return '' !== $c ? $c : self::cred( 'secret' );
	}

	/** The 32-byte sealing key, or '' when it is missing or not 32 bytes once decoded. */
	private static function key(): string {
		$raw = null !== self::$key ? (string) self::$key : self::constant_or( 'ZDZ_DOCS_KEY', '' );
		if ( '' === $raw && null === self::$key ) {
			$raw = self::cred( 'sealing_key' );
		}
		return self::valid_key( $raw ) ? (string) base64_decode( $raw, true ) : '';
	}

	/**
	 * A 32-byte key for one purpose, derived from the sealing key (HMAC-SHA256 of the purpose under it), so other uses
	 * never touch the sealing key itself. '' when the key is not there.
	 */
	public static function derived_key( string $purpose ): string {
		$key = self::key();
		return '' === $key ? '' : hash_hmac( 'sha256', 'zdz-docs|' . $purpose, $key, true );
	}

	/**
	 * The check code of the sealing key this site uses: what "make_keys.py check-code" says of a person's own copy of it. 12
	 * characters, '' without a whole key. It cannot be turned back into the key, which never leaves this class. It is not the key's
	 * fingerprint, and no file holds it: only somebody with the whole key in hand can say it.
	 */
	public static function key_code(): string {
		$key = self::key();
		return '' === $key ? '' : strtoupper( substr( hash( 'sha256', 'zdz-docs-key-check|' . base64_encode( $key ) ), 0, 12 ) );
	}

	/** What is in place, one by one (for the settings screen). Never a value. */
	public static function parts(): array {
		return array(
			'address' => '' !== self::url(),
			'secret'  => strlen( self::secret() ) >= self::SECRET_MIN,
			'key'     => '' !== self::key(),
			'sodium'  => function_exists( 'sodium_crypto_secretbox' ),
		);
	}

	/** Is everything in place: the address, the signing secret, the sealing key, and libsodium? */
	public static function configured(): bool {
		return ! in_array( false, self::parts(), true );
	}

	/* ------------------------------------------------------------------ requests */

	private static function refusal( string $error, string $message, int $http = 0 ): array {
		return array( 'ok' => false, 'error' => $error, 'message' => $message, 'http' => $http );
	}

	private static function request( string $method, string $url, array $args ) {
		if ( null !== self::$transport ) {
			return call_user_func( self::$transport, $url, $args + array( 'method' => $method ) );
		}
		if ( class_exists( 'ZDZ_Outbound' ) ) {
			return ZDZ_Outbound::send( $method, $url, $args, false, 0 );   // refuses a private address and every redirect
		}
		return 'GET' === $method ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args );
	}

	/**
	 * One signed request to the gateway. Never throws; never logs a body, a key or a signature.
	 *
	 * @param string $op      The gateway's operation, e.g. 'doc.create'.
	 * @param array  $args    Its arguments.
	 * @param int    $timeout Seconds.
	 */
	public static function call( string $op, array $args = array(), int $timeout = 12 ): array {
		if ( ! self::configured() ) {
			return self::refusal( 'not_configured', self::message_for( 'not_configured' ) );
		}
		$body = wp_json_encode( array( 'op' => $op, 'args' => (object) $args ) );
		if ( ! is_string( $body ) ) {
			return self::refusal( 'bad_request', __( 'The request could not be written.', 'zorderz' ) );
		}
		$time  = (string) time();
		$nonce = rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' );
		$res   = self::request( 'POST', self::url() . '/rpc', array(
			'timeout'     => max( 2, $timeout ),
			'redirection' => 0,
			'headers'     => array(
				'Content-Type' => 'application/json',
				'X-Zdz-Time'   => $time,
				'X-Zdz-Nonce'  => $nonce,
				'X-Zdz-Sig'    => self::sign( $time, $nonce, $body ),
			),
			'body'        => $body,
			'data_format' => 'body',
		) );

		if ( is_wp_error( $res ) ) {
			error_log( 'Zorderz Estimates: the document store did not answer (' . $op . ').' );
			return self::refusal( 'unreachable', self::message_for( 'unreachable' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			error_log( 'Zorderz Estimates: the document store answered ' . $code . ' with no JSON (' . $op . ').' );
			return self::refusal( 'bad_answer', self::message_for( 'bad_answer' ), $code );
		}
		if ( 200 === $code && ! empty( $data['ok'] ) ) {
			return array( 'ok' => true, 'result' => $data['result'] ?? null, 'http' => 200 );
		}
		$err = is_string( $data['error'] ?? null ) ? (string) preg_replace( '/[^a-z_]/', '', strtolower( $data['error'] ) ) : 'error';
		$err = '' !== $err ? $err : 'error';
		if ( 'unauthorized' === $err ) {
			error_log( 'Zorderz Estimates: the document store refused this site (unauthorized). The signing secret here and the gateway\'s GATE_SECRET must be the same, and both clocks right.' );
		} elseif ( 'not_configured' === $err ) {
			error_log( 'Zorderz Estimates: the documents gateway is not configured (GATE_SECRET or a binding is missing on its side).' );
		}
		return self::refusal( $err, self::message_for( $err ), $code );
	}

	/** The signature of one request: HMAC-SHA256 over the time, the nonce and the exact body. */
	public static function sign( string $time, string $nonce, string $body ): string {
		return hash_hmac( 'sha256', $time . "\n" . $nonce . "\n" . $body, self::secret() );
	}

	/**
	 * Does the gateway answer at all, and is it set up on its side (GET /health, not signed)? { ok, version, ready, history: is
	 * the optional second database bound? } or { ok: false, error }.
	 */
	public static function health( int $timeout = 8 ): array {
		if ( '' === self::url() ) {
			return array( 'ok' => false, 'error' => 'not_configured' );
		}
		$res = self::request( 'GET', self::url() . '/health', array( 'timeout' => max( 2, $timeout ), 'redirection' => 0 ) );
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'error' => 'unreachable' );
		}
		$d = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || ! is_array( $d ) || empty( $d['ok'] ) || 'zdz-docs-gate' !== ( $d['service'] ?? '' ) ) {
			return array( 'ok' => false, 'error' => 'bad_answer' );
		}
		$ready = array();
		foreach ( (array) ( $d['ready'] ?? array() ) as $k => $v ) {
			$ready[ (string) preg_replace( '/[^a-z_]/', '', (string) $k ) ] = (bool) $v;
		}
		return array( 'ok' => true, 'version' => (string) preg_replace( '/[^0-9A-Za-z.\-]/', '', (string) ( $d['version'] ?? '' ) ), 'ready' => $ready, 'history' => ! empty( $d['history'] ) );
	}

	/** Plain words for the gateway's refusal codes, and this class's own. */
	public static function message_for( string $err ): string {
		$m = array(
			'not_configured'  => __( 'The Document desk\'s storage is not set up yet.', 'zorderz' ),
			'unreachable'     => __( 'The Document desk\'s storage did not answer. Try again in a moment.', 'zorderz' ),
			'bad_answer'      => __( 'The Document desk\'s storage gave an answer that could not be read. Try again in a moment.', 'zorderz' ),
			'unauthorized'    => __( 'The Document desk\'s storage did not accept this site. An administrator needs to check its keys.', 'zorderz' ),
			'not_found'       => __( 'That document was not found.', 'zorderz' ),
			'number_taken'    => __( 'That number is already used.', 'zorderz' ),
			'changed'         => __( 'Someone else changed this document since you opened it. Open it again to see their change.', 'zorderz' ),
			'locked'          => __( 'This document has gone to the billing system (or may have), or was voided, so it can no longer be changed here.', 'zorderz' ),   // sentinel:allow the words "billing system (" in a sentence, no call
			'sent_to_billing' => __( 'This has gone to the billing system (or may have), so it cannot be voided here. Ask an administrator.', 'zorderz' ),   // sentinel:allow the words "billing system (" in a sentence, no call
			'over'            => __( 'That payment is more than the balance.', 'zorderz' ),
			'below_paid'      => __( 'The total would be less than what has already been paid. Void a payment first, or check the lines.', 'zorderz' ),
			'has_payments'    => __( 'This invoice has payments recorded. Void its payments first, then the invoice.', 'zorderz' ),
			'bad_state'       => __( 'This changed while you were looking at it. Open it again.', 'zorderz' ),
			'void'            => __( 'This document was voided.', 'zorderz' ),
			'not_invoice'     => __( 'Payments are recorded on invoices.', 'zorderz' ),
			'too_large'       => __( 'That is too long to save. Shorten the notes or the line descriptions.', 'zorderz' ),
			'body_missing'    => __( 'This document\'s file could not be found in the desk\'s storage. An administrator needs to look at it.', 'zorderz' ),
			'id_taken'        => __( 'That payment could not be recorded. Try again.', 'zorderz' ),
			'bad_number'      => __( 'That number is not right.', 'zorderz' ),
			'bad_request'     => __( 'Something in the form was not right. Check the fields and try again.', 'zorderz' ),
			// What a customer approved must stay what the billing system gets, so the store refuses the edit too.
			'approved'        => __( 'The customer approved this estimate, so it can no longer be changed here. If the work changed, make a new estimate.', 'zorderz' ),
		);
		return $m[ $err ] ?? __( 'The Document desk\'s storage refused that. Try again, or ask an administrator.', 'zorderz' );
	}

	/** Refusals that may hide a write that went through: ask again with the same number, or look before trying again. */
	public static function maybe_saved( array $r ): bool {
		return empty( $r['ok'] ) && in_array( (string) ( $r['error'] ?? '' ), array( 'unreachable', 'bad_answer', 'server_error' ), true );
	}

	/* ------------------------------------------------------------------ sealing */

	/** Lock an array with the sealing key: 's1:' + base64( nonce, secretbox ). '' when not configured. */
	public static function seal( array $data ): string {
		$key = self::key();
		if ( '' === $key || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return '';
		}
		$json = wp_json_encode( $data );
		if ( ! is_string( $json ) ) {
			return '';   // never a locked nothing in place of the document
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 's1:' . base64_encode( $nonce . sodium_crypto_secretbox( $json, $nonce, $key ) );
	}

	/** Open what seal() locked; null when it cannot be opened (another key, damaged, not ours). */
	public static function unseal( $blob ): ?array {
		$key = self::key();
		if ( ! is_string( $blob ) || 0 !== strpos( $blob, 's1:' ) || '' === $key || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return null;
		}
		$raw = base64_decode( substr( $blob, 3 ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
		if ( false === $plain ) {
			return null;
		}
		$data = json_decode( $plain, true );
		return is_array( $data ) ? $data : null;
	}

	/* ------------------------------------------------------------------ numbers */

	/**
	 * A new number of the desk's own: DESK-E-0105-R4HW for an estimate, DESK-I-... for an invoice. Its shape is one no
	 * billing system hands out, so the two can never be taken for each other.
	 */
	public static function new_number( string $kind ): string {
		$md  = function_exists( 'wp_date' ) ? wp_date( 'md' ) : gmdate( 'md' );
		$max = strlen( self::ALPHABET ) - 1;
		for ( $draw = 0; $draw < 20; $draw++ ) {
			$tail = '';
			for ( $i = 0; $i < 4; $i++ ) {
				$tail .= self::ALPHABET[ random_int( 0, $max ) ];
			}
			$n = 'DESK-' . ( 'invoice' === $kind ? 'I' : 'E' ) . '-' . $md . '-' . $tail;
			if ( ! self::looks_like_code( $n ) ) {
				return $n;
			}
		}
		return $n;
	}

	/**
	 * Would the app's code finder (ZEST_Sealed: every write to the billing system cuts what it finds) read this number
	 * as a gate or lockbox code ("...-GATE")? Such a number would reach the billing system cut, and the desk could not
	 * find its own document there again. Never issued, and a page's number like it is not accepted.
	 */
	public static function looks_like_code( string $n ): bool {
		if ( class_exists( 'ZEST_Sealed' ) && method_exists( 'ZEST_Sealed', 'has_code' ) ) {
			try {
				if ( ZEST_Sealed::has_code( $n ) ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				return true;   // it cannot tell: draw again
			}
		}
		return 1 === preg_match( '/GATE|CODE|LOCK|KEY|PIN/', $n );
	}

	/** Is this one of the desk's own numbers (never the billing system's)? */
	public static function is_temp_number( $n ): bool {
		return is_string( $n ) && 1 === preg_match( '/^DESK-(E|I)-\d{4}-[' . self::ALPHABET . ']{4}\z/', $n );
	}

	/* ------------------------------------------------------------------ money */

	/**
	 * An amount written with a decimal point ("1,234.5", "$80") to whole minor units; null when it is not a sensible
	 * amount. Commas only as thousands separators ("12,50" is refused, never read as 1,250); ".5" is 0.50; at most 13 digits
	 * before the point. The same in every country: what a person types goes through typed_cents() first.
	 */
	public static function cents( $typed ): ?int {
		$sign = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'sign' ) ? (string) ZDZ_Business_Profile::sign() : '$';
		$s    = str_replace( array_filter( array( '$', $sign ), 'strlen' ), '', (string) $typed );
		$s    = (string) preg_replace( '/\s/u', '', $s );
		if ( preg_match( '/^-?\d{1,3}(,\d{3})+(\.\d{0,2})?\z/', $s ) ) {
			$s = str_replace( ',', '', $s );
		}
		if ( preg_match( '/^-?\.\d{1,2}\z/', $s ) ) {
			$s = str_replace( '.', '0.', $s );
		}
		if ( ! preg_match( '/^-?\d{1,13}(\.\d{0,2})?\z/', $s ) ) {
			return null;
		}
		$neg   = '-' === $s[0];
		$parts = explode( '.', ltrim( $s, '-' ) . '.' );
		$c     = (int) $parts[0] * 100 + (int) str_pad( substr( $parts[1], 0, 2 ), 2, '0' );
		return $neg ? -$c : $c;
	}

	/**
	 * An amount as a person typed it, in the business's own number format ("1.234,50" where that is "1234.50"), to whole
	 * minor units; null when it is not one, when it could be read in two ways, or when it has cents and the currency has none
	 * ("1234.50" yen). Only what comes from a box a person types
	 * in is read here: what is stored, and what the desk's parts hand each other, is always "1234.50" and is cents()' to read.
	 */
	public static function typed_cents( $typed ): ?int {
		$plain = self::plain( $typed, 2, true );
		$cents = null === $plain ? null : self::cents( $plain );
		return null === $cents || 0 !== $cents % self::unit() ? null : $cents;
	}

	/** A quantity as a person typed it ("1.5"; "1,5" with a decimal comma), as it is stored: "1.5". null when it is not one. */
	public static function typed_qty( $typed ): ?string {
		$plain = self::plain( trim( (string) $typed ), 4, false );
		return null === $plain || null === self::line_cents( $plain, 0 ) ? null : $plain;
	}

	/** The smallest sum of the business's currency in the desk's hundredths: 1, or 100 where the currency has no cents (yen, won). */
	private static function unit(): int {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'minor_digits' ) && 0 === ZDZ_Business_Profile::minor_digits() ? 100 : 1;
	}

	/** What was typed as a number, with a decimal point (see ZDZ_Business_Profile::read_number()). */
	private static function plain( $typed, int $places, bool $grouped ): ?string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'read_number' )
			? ZDZ_Business_Profile::read_number( $typed, $places, $grouped ) : (string) $typed;
	}

	/** Whole minor units to "1234.50". */
	public static function money( int $cents ): string {
		$c = abs( $cents );
		return ( $cents < 0 ? '-' : '' ) . intdiv( $c, 100 ) . '.' . str_pad( (string) ( $c % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * A line's amount: quantity (a decimal string, up to 4 places) x rate, rounded half up to what the currency is paid in,
	 * in exact integer arithmetic (no floating point, and no step passes what an integer holds). null when the quantity is
	 * not a number, or the amount is more than an integer holds.
	 */
	public static function line_cents( $qty, int $rate_cents ): ?int {
		$q = trim( (string) $qty );
		if ( ! preg_match( '/^\d{1,6}(\.\d{1,4})?\z/', $q ) ) {
			return null;
		}
		$parts = explode( '.', $q . '.' );
		$unit  = self::unit();
		$rate  = abs( $rate_cents );
		$n     = (int) str_pad( substr( $parts[1], 0, 4 ), 4, '0' );   // the decimals, in 10,000ths
		if ( $rate > intdiv( PHP_INT_MAX, 2 * ( (int) $parts[0] + 1 ) ) ) {
			return null;
		}
		$whole = (int) $parts[0] * $rate + $n * intdiv( $rate, 10000 );
		$part  = $n * ( $rate % 10000 );
		return ( $rate_cents < 0 ? -1 : 1 ) * $unit * ( intdiv( $whole, $unit ) + intdiv( ( $whole % $unit ) * 10000 + $part + 5000 * $unit, 10000 * $unit ) );
	}
}
