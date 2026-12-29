<?php
/**
 * ZDZ_Share_Link — reusable "secret share-link" primitives.
 *
 * A small, dependency-free toolkit for serving a private artifact (a file, a CPT,
 * a record) behind an UNGUESSABLE, capability-style link instead of an enumerable
 * public URL: the mint, the constant-time check, the 404 on a miss, the no-index
 * headers and the rate limit. The caller owns storage (which column / meta key the
 * token lives in) and routing (its own rewrite rule). Receipts (a four-word token a
 * person can type), the messaging app's attachments and the shared media links (128
 * random bits) keep their own code for the same pattern.
 *
 * ── DOMAIN SEPARATION (required) ─────────────────────────────────────────────
 * Every method that derives or checks a token takes a $namespace string (e.g.
 * 'receipt', 'chat-attach', 'user-media'). Namespaces NEVER share secret material:
 *   - Random tokens (mint_opaque / mint_words) are independent CSPRNG draws — a
 *     leak of one record's token tells you nothing about another, in any namespace.
 *   - The OPTIONAL stateless-HMAC helpers (sign / verify_signed) derive a per-
 *     namespace key from the site's auth salt + the namespace, so a signed link
 *     minted for 'receipt' can never validate as 'user-media' even for the same id.
 * So a break in one application's links never extends to another.
 *
 * ── THREAT MODEL ─────────────────────────────────────────────────────────────
 * The link is matched to the ONLINE (rate-limitable HTTP) threat, not offline
 * crypto. 128-bit opaque tokens are far past any online brute force; the 4-word
 * option (~41 bits) is human-usable and, WITH the built-in per-IP rate-limit,
 * takes ~years to hit a specific link. Callers that use the low-entropy word
 * option on a sensitive artifact SHOULD gate the route with rate_ok().
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Share_Link {

	/** Bytes of entropy for an opaque token (16 = 128-bit). */
	const OPAQUE_BYTES = 16;

	/** Default per-IP attempt budget for a token route (per window). */
	const RATE_LIMIT = 30;

	/** Rate-limit window, seconds. */
	const RATE_WINDOW = 60;

	/** Sentinel expiry meaning "no TTL" — a link with this expiry never expires. */
	const NO_EXPIRY = 0;

	/** Seconds in a day (TTL is expressed in whole days). */
	const DAY_SECONDS = 86400;

	/**
	 * Mint an opaque, unguessable token (default shape: 128-bit hex).
	 *
	 * Independent CSPRNG draw — no namespace secret is involved, so the token is
	 * safe to store and compare across any namespace without cross-leak. Store it
	 * on the record and compare later with is_valid_opaque().
	 *
	 * @param int $bytes Entropy in bytes (min 16). 16 → 32 hex chars / 128 bit.
	 * @return string Lowercase hex, or '' if the platform CSPRNG is unavailable.
	 */
	public static function mint_opaque( int $bytes = self::OPAQUE_BYTES ): string {
		$bytes = max( self::OPAQUE_BYTES, $bytes );
		try {
			return bin2hex( random_bytes( $bytes ) );
		} catch ( \Exception $e ) {
			return ''; // No CSPRNG → refuse rather than mint a weak token.
		}
	}

	/**
	 * Constant-time compare of a provided opaque token against the stored one.
	 *
	 * @param string $stored   The token persisted on the record ('' = unminted).
	 * @param string $provided The token from the request.
	 * @return bool True only if both are non-empty and equal (timing-safe).
	 */
	public static function is_valid_opaque( string $stored, string $provided ): bool {
		if ( '' === $stored || '' === $provided ) {
			return false;
		}
		return hash_equals( $stored, $provided );
	}

	/**
	 * Mint a human-typeable multi-word token from a caller-supplied word list.
	 *
	 * For artifacts a person must read or say (printed receipts, phoned-out links).
	 * The caller owns the word list AND its quality — pass a cleaned list of short,
	 * unambiguous words. Entropy ≈ words * log2(count(list)); with a ~1288-word
	 * list, 4 words ≈ 41 bits. Refuses (returns '') below the entropy floor so a
	 * corrupt/short list can't silently produce a weak token.
	 *
	 * @param array $wordlist   Cleaned candidate words (deduped, lowercase a-z).
	 * @param int   $words      How many words (min 4).
	 * @param int   $min_list   Entropy floor: refuse if the list is smaller (default 1000).
	 * @return string Hyphen-joined token (e.g. "maple-otter-river-drift"), or ''.
	 */
	public static function mint_words( array $wordlist, int $words = 4, int $min_list = 1000 ): string {
		$wordlist = array_values( array_unique( array_filter(
			$wordlist,
			static function ( $w ) { return is_string( $w ) && preg_match( '/^[a-z]{3,8}$/', $w ); }
		) ) );
		$n = count( $wordlist );
		if ( $n < $min_list ) {
			return ''; // Entropy floor not met → caller must not publish.
		}
		$words = max( 4, $words );
		$picked = array();
		try {
			for ( $i = 0; $i < $words; $i++ ) {
				$picked[] = $wordlist[ random_int( 0, $n - 1 ) ];
			}
		} catch ( \Exception $e ) {
			return '';
		}
		return implode( '-', $picked );
	}

	/**
	 * Normalize a word/opaque token from a URL to its canonical stored form.
	 *
	 * Lowercase, trim, collapse whitespace/underscores to single hyphens, drop
	 * anything outside [a-z0-9-], and squeeze repeated hyphens. Apply this to BOTH
	 * the incoming request token and (once, at mint) the stored token so the
	 * constant-time compare is apples-to-apples.
	 *
	 * @param string $token Raw token from the request.
	 * @return string Canonical token.
	 */
	public static function normalize( string $token ): string {
		$token = strtolower( trim( $token ) );
		$token = preg_replace( '/[\s_]+/', '-', $token );
		$token = preg_replace( '/[^a-z0-9-]/', '', (string) $token );
		$token = preg_replace( '/-+/', '-', (string) $token );
		return trim( (string) $token, '-' );
	}

	/**
	 * OPTIONAL stateless signature: derive a per-namespace token for an id without
	 * storing anything. Use when you'd rather not add a column/meta — the link is
	 * self-verifying. NOT revocable without rotating the namespace (see below).
	 *
	 * key = HMAC-SHA256( "zdz-share:{namespace}", wp_salt('auth') )   [per namespace]
	 * sig = substr( HMAC-SHA256( "{namespace}:{id}", key ), 0, 32 )  [128-bit, hex]
	 *
	 * Because the key is bound to the namespace, a signature minted for one
	 * namespace can never validate under another — domain separation holds even
	 * though no random token is stored.
	 *
	 * @param string $namespace App/scope id, e.g. 'receipt'.
	 * @param int    $id        The record id being linked.
	 * @param string $salt_key  Which wp_salt() bucket to bind to (default 'auth').
	 * @return string 32-char hex signature (128-bit).
	 */
	public static function sign( string $namespace, int $id, string $salt_key = 'auth' ): string {
		$key = hash_hmac( 'sha256', 'zdz-share:' . $namespace, wp_salt( $salt_key ) );
		return substr( hash_hmac( 'sha256', $namespace . ':' . (int) $id, $key ), 0, 32 );
	}

	/**
	 * Verify a stateless signature (constant-time) for an id in a namespace.
	 *
	 * @param string $namespace App/scope id — MUST match what sign() used.
	 * @param int    $id        The record id.
	 * @param string $provided  The signature from the request.
	 * @param string $salt_key  Salt bucket used at sign time.
	 * @return bool
	 */
	public static function verify_signed( string $namespace, int $id, string $provided, string $salt_key = 'auth' ): bool {
		$provided = self::normalize( $provided );
		if ( '' === $provided ) {
			return false;
		}
		return hash_equals( self::sign( $namespace, $id, $salt_key ), $provided );
	}

	/**
	 * Per-IP rate-limit for a token route. Fail-OPEN (never lock out real users
	 * because the object cache is unavailable) but throttle brute force.
	 *
	 * Call once at the top of a token-serving handler; if it returns false, emit
	 * a 404 (not 429 — don't confirm the route exists) via not_found().
	 *
	 * @param string $namespace App/scope id (keys the counter, so apps don't share a budget).
	 * @param int    $limit     Attempts allowed per window (default 30; filterable).
	 * @param int    $window    Window seconds (default 60).
	 * @return bool True if under the limit (allowed).
	 */
	public static function rate_ok( string $namespace, int $limit = self::RATE_LIMIT, int $window = self::RATE_WINDOW ): bool {
		$limit = (int) apply_filters( 'zdz_share_link_rate_limit', $limit, $namespace );
		if ( $limit <= 0 ) {
			return true; // Disabled by filter.
		}
		$key  = self::rate_key( $namespace );
		$hits = (int) get_transient( $key );
		if ( $hits >= $limit ) {
			return false;
		}
		set_transient( $key, $hits + 1, $window );
		return true;
	}

	/**
	 * Is this address under the limit rate_ok() keeps for $namespace? Counts nothing: for a request that is counted
	 * only when it turns out to be a miss.
	 *
	 * @param string $namespace App/scope id, as for rate_ok().
	 * @param int    $limit     Attempts allowed per window, as for rate_ok().
	 */
	public static function rate_peek( string $namespace, int $limit = self::RATE_LIMIT ): bool {
		$limit = (int) apply_filters( 'zdz_share_link_rate_limit', $limit, $namespace );
		return $limit <= 0 || (int) get_transient( self::rate_key( $namespace ) ) < $limit;
	}

	/**
	 * Where the count of one address for one namespace is kept. The address is the platform's (ZDZ_Client_IP): the
	 * connection's, or, behind a proxy the site trusts, the visitor's own as the filter zdz_client_ip gives it. Without
	 * that filter every visitor behind such a proxy shares one count.
	 */
	private static function rate_key( string $namespace ): string {
		if ( class_exists( 'ZDZ_Client_IP' ) ) {
			$ip = ZDZ_Client_IP::get();
		} else {
			$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? preg_replace( '/[^0-9a-f:.]/i', '', (string) $_SERVER['REMOTE_ADDR'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- reduced to the characters of an address on the same line; only its hash is used
		}
		return 'zdz_share_rl_' . md5( $namespace . '|' . ( '' !== $ip ? $ip : 'na' ) );
	}

	/**
	 * Emit the private, search-engine-invisible response headers for a served
	 * artifact. Layered no-index (header here + the caller should also add a
	 * <meta robots> when it renders HTML), no referrer leak, and no shared-cache
	 * storage. Call right before streaming/echoing the private content.
	 *
	 * @return void
	 */
	public static function send_private_headers(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // page caches in WordPress ask for this; those in front of it go by the headers
		}
		if ( headers_sent() ) {
			return;
		}
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Referrer-Policy: no-referrer', true );
		header( 'X-Content-Type-Options: nosniff', true );
		header( 'Cache-Control: private, no-store, max-age=0', true );
	}

	/**
	 * Terminal 404 for a token miss. Returns a real "not found" (never 403) so a
	 * probe can't distinguish "wrong token" from "no such link" — non-enumerable.
	 * Sets the query 404 flag so a normal theme 404 renders, tags it noindex, exits.
	 *
	 * @param bool $render_theme_404 Load the theme's 404 template (default true).
	 * @return void  Does not return (exits).
	 */
	public static function not_found( bool $render_theme_404 = true ): void {
		if ( ! headers_sent() ) {
			status_header( 404 );
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}
		if ( $render_theme_404 && ! empty( $GLOBALS['wp_query'] ) && is_object( $GLOBALS['wp_query'] ) ) {
			$GLOBALS['wp_query']->set_404();
			$tpl = get_query_template( '404' );
			if ( $tpl ) {
				include $tpl;
			} else {
				if ( ! headers_sent() ) {
					header( 'Content-Type: text/html; charset=utf-8', true );
				}
				echo self::not_found_page(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made
			}
		}
		exit;
	}

	/** What a customer reads where the theme has no 404 page of its own: the same words for every reason, never an empty page. */
	public static function not_found_page(): string {
		$name  = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::name() ) : '';
		$phone = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'contact.phone', '' ) ) : '';
		$help  = '' !== $phone
			/* translators: %s: a phone number */
			? sprintf( __( 'Questions? Call %s.', 'zorderz' ), $phone ) : '';
		return '<!doctype html><html lang="' . esc_attr( function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'language' ) : 'en' ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
			. '<title>' . esc_html__( 'Page not found', 'zorderz' ) . '</title><style>body{font:17px/1.5 system-ui,sans-serif;margin:0;padding:15vh 24px;text-align:center;color:#1f2937;background:#fff}h1{font-size:22px}</style></head><body>'
			. ( '' !== $name ? '<p>' . esc_html( $name ) . '</p>' : '' )
			. '<h1>' . esc_html__( 'There is nothing to show at this address', 'zorderz' ) . '</h1>'
			. '<p>' . esc_html__( 'The link may not be complete, or the page may not be ready yet. Please open the link again as it was sent to you.', 'zorderz' ) . '</p>'
			. ( '' !== $help ? '<p>' . esc_html( $help ) . '</p>' : '' ) . '</body></html>';
	}

	/* ── OPTIONAL LINK EXPIRY / TTL (opt-in, default OFF) ──────────────────────
	 *
	 * A capability link is deliberately long-lived: a customer may open it again
	 * long after it was sent. So expiry is off by default and strictly ADDITIVE:
	 * switching it on, or later changing the number of days, must NEVER invalidate
	 * a link already handed out.
	 *
	 * That guarantee is structural, not incidental: the caller stamps an
	 * `expires_at` epoch onto the record AT MINT TIME (a companion field the route
	 * checks), and it is never recomputed. A link minted while TTL was off carries
	 * NO_EXPIRY (0) forever, even if the business later turns TTL on; a link minted
	 * with a 30-day TTL keeps that exact expiry even if the default later drops to
	 * 7. Only a fresh mint (or the explicit revoke/regenerate) ever stamps a new
	 * expiry. This class never rotates a live token and never re-stamps one.
	 */

	/**
	 * The configured TTL in whole days for a namespace. Opt-in: the Core default
	 * is 0 (OFF — links never expire). A business turns it on in its Business Profile
	 * or via the filter; a value <= 0 keeps expiry off.
	 *
	 * @param string $namespace App/scope id (so apps can differ).
	 * @return int Days (>= 0). 0 means "no expiry".
	 */
	public static function ttl_days( string $namespace = '' ): int {
		$days = 0;
		// Per-Business-Profile opt-in, when a profile is present. Absent => 0.
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'get' ) ) {
			$p = ZDZ_Business_Profile::get( 'security.share_link_ttl_days', 0 );
			if ( is_numeric( $p ) ) {
				$days = (int) $p;
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			$days = (int) apply_filters( 'zdz_share_link_ttl_days', $days, $namespace );
		}
		return max( 0, $days );
	}

	/**
	 * Compute the immutable `expires_at` epoch to STAMP on a freshly minted link,
	 * given a TTL in days. Returns NO_EXPIRY (0) when TTL is off — the caller then
	 * stores 0 (or nothing), and the link never expires.
	 *
	 * Call this ONCE, at mint. Never recompute it for an existing link, or a
	 * config change would move an already-issued link's deadline.
	 *
	 * @param int $ttl_days Whole days (<= 0 => no expiry).
	 * @param int $now      Epoch to base the deadline on (0 => time()).
	 * @return int expires_at epoch, or 0 for "never".
	 */
	public static function expires_at_for( int $ttl_days, int $now = 0 ): int {
		if ( $ttl_days <= 0 ) {
			return self::NO_EXPIRY;
		}
		$now = ( $now > 0 ) ? $now : time();
		return $now + ( $ttl_days * self::DAY_SECONDS );
	}

	/**
	 * Is a link with this stored `expires_at` expired as of $now? A NO_EXPIRY (0)
	 * or absent value is NEVER expired — that is the default-off posture and the
	 * reason a config change can't invalidate an already-issued link (it carries
	 * its own stamped deadline, or none).
	 *
	 * The public route calls this alongside the token check; on true it should
	 * emit not_found() (a 404, never a distinguishable "expired" response).
	 *
	 * @param int $expires_at The epoch stamped at mint (0 => never expires).
	 * @param int $now        Epoch to compare against (0 => time()).
	 * @return bool True only when a real deadline exists and has passed.
	 */
	public static function is_expired( int $expires_at, int $now = 0 ): bool {
		if ( $expires_at <= self::NO_EXPIRY ) {
			return false; // no deadline stamped => never expires (opt-in, default off)
		}
		$now = ( $now > 0 ) ? $now : time();
		return $now > $expires_at;
	}
}
