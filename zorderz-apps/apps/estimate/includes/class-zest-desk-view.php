<?php
/**
 * ZEST_Desk_View - the customer's own page of an estimate or invoice the Document desk sent: /estimate/<token>/ and
 * /invoice/<token>/.
 *
 * An estimate: the document as its email shows it, one Approve button, Download PDF, and how to ask a question. An
 * invoice: the document, what was paid and what is owed (ZEST_Desk::balance(), one rule), how to pay it, Download PDF;
 * never an online payment. Opened, viewed (the page loaded) and engaged (they scrolled) are counted for the desk.
 *
 *   browser                         this site (ZEST_Desk_View)                         the documents gateway
 *   GET /estimate/<token>/   ──►    sha256(token) ──► doc.by_view ─────────────────►  the row, its sealed body
 *                                   unseal, draw (ZEST_Desk::paper_html), escaped      (it never hears the token)
 *                                   doc.seen opened (best effort)  ────────────────►
 *   desk-view.js: load, scroll ──►  POST act=seen viewed|engaged, pt  ── doc.seen ─►
 *   Approve                    ──►  POST act=approve v pt ── doc.approve(hash, v) ──►  approved, once
 *                                   303 back to the page; its maker told, by number, never the customer's name
 *   Download PDF               ──►  POST act=pdf v pt: the document the page shows, as a file
 *
 * What a stranger can do with it: nothing without the token. A token checks itself (24 random bytes and an 8-byte HMAC
 * tag under a key derived from the site's sealing key), so a made-up one is refused before the store is asked; a wrong, cut,
 * turned-off, void or unknown one, or one on the other kind's address, gets the very same 404, byte for byte, GET or POST.
 * With it: see that one document, and approve that one estimate, once; the approval is checked against the version the page
 * showed (an HMAC of the token's hash and the version under the site's nonce salt), so a page drawn before an edit cannot
 * approve the edit. A link works for link_days() after the last email of its document, then says it has expired and
 * nothing about the document.
 *
 * On every answer: no-store, noindex, no referrer, nosniff, no framing, and a Content-Security-Policy that runs only this
 * app's desk-view.js and shows only the business's logo. handle() is the whole answer as data, so it can be compared byte
 * for byte. Logs carry the document's number at most: never the token (nor its hash), a name, an email or an address.
 *
 * Limits: page loads and posts a minute per address (ZDZ_Client_IP: the connection's own address, or what the site's
 * trusted proxy says on the filter `zdz_client_ip`; an IPv6 address by its /64), and budgets an hour per link, each counted
 * before the store is asked. A signed-in member of the team sees a preview: nothing counted, Approve off.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Desk_View {

	const QV       = 'zest_desk_view';
	const RULE     = '^estimate/([A-Za-z0-9_-]{43})/?$';
	const RULE_INV = '^invoice/([A-Za-z0-9_-]{43})/?$';
	const FLUSHED  = 'zest_desk_view_rewrite_version';

	/** How many days a link works after the last email of its document: the option, within these limits, else 90. */
	const LINK_DAYS_OPT = 'zest_desk_link_days';
	const LINK_DAYS     = 90;
	const LINK_DAYS_MIN = 7;
	const LINK_DAYS_MAX = 365;

	const GET_MAX     = 30;   // page loads a minute per address
	const POST_MAX    = 20;   // posts (Approve, Download, the page's two beacons) a minute per address
	const LINK_MAX    = 120;  // page loads (and posts without the page's token) an hour to one link
	const APPROVE_MAX = 10;   // Approve posts an hour to one link, with the page's token: loads and beacons cannot spend them
	const PDF_MAX     = 20;   // PDFs an hour from one link
	const SEEN_MAX    = 20;   // writes of "opened", and of "viewed" / "engaged", an hour per link

	/** The alert its maker gets when a customer approves an estimate. */
	const ALERT = 'desk_approved';

	/** The second button (Download PDF): plain, so Approve stays the page's one green one. */
	const PLAIN_BUTTON = 'display:inline-block;background:rgb(255,255,255);color:rgb(31,41,55);font:bold 15px/20px Arial,Helvetica,sans-serif;text-decoration:none;padding:11px 20px;border-radius:6px;border:1px solid rgb(107,114,128);cursor:pointer;';

	/** Tests: a callable( int[] $to, string $words, string $number ) used in place of the alert and the admin log. */
	public static $teller = null;
	/** Tests: the time in seconds the limits count by, in place of the clock. */
	public static $now = null;

	/* ================================================================ the route */

	/** Called by ZEST_Desk::init(), only once the desk has been on: until then no address here is ours. */
	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'add_rewrite' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 1 );   // before the theme's sign-in gate
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_type' ) );
		add_filter( 'zdz_privacy_view_secret_links', array( __CLASS__, 'secret_links' ) );
	}

	public static function add_rewrite(): void {
		add_rewrite_rule( self::RULE, 'index.php?' . self::QV . '=$matches[1]', 'top' );
		add_rewrite_rule( self::RULE_INV, 'index.php?' . self::QV . '=$matches[1]', 'top' );   // the address itself says which (route_kind())
	}

	public static function query_vars( $vars ) {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = self::QV;
		return $vars;
	}

	/** The rules flushed once per version, so the first emailed link works right after an update or the desk's first day on. */
	public static function maybe_flush(): void {
		$v = defined( 'ZEST_VERSION' ) ? (string) ZEST_VERSION : '';
		if ( get_option( self::FLUSHED, '' ) !== $v ) {
			self::add_rewrite();
			flush_rewrite_rules( false );
			update_option( self::FLUSHED, $v );
		}
	}

	/** A customer's link is a key: Privacy View takes it out of whatever its account is shown. */
	public static function secret_links( $rows ) {
		$rows   = is_array( $rows ) ? $rows : array();
		$rows[] = array( 'path' => 'estimate', 'query' => self::QV, 'key' => 'token' );
		$rows[] = array( 'path' => 'invoice', 'query' => self::QV, 'key' => 'token' );
		return $rows;
	}

	public static function alert_type( $router ): void {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( self::ALERT, array(
				'label'            => __( 'Estimates your customer approved', 'zorderz' ),
				'description'      => __( 'A customer pressed Approve on an estimate you sent from the desk.', 'zorderz' ),
				'default_channels' => array( 'in_app', 'push' ),
				'source_plugin'    => 'estimate-creator',
				'category'         => 'sales',
			) );
		}
	}

	/* ================================================================ the token and the link */

	/**
	 * A new link token: 24 random bytes and the first 8 bytes of their HMAC-SHA256 under a key derived from the site's sealing
	 * key, base64url: exactly 43 characters. '' when the site has no key.
	 */
	public static function new_token(): string {
		$k = ZEST_Docs_Gate::derived_key( 'desk-view-token' );
		if ( '' === $k ) {
			return '';
		}
		$r = random_bytes( 24 );
		return rtrim( strtr( base64_encode( $r . substr( hash_hmac( 'sha256', $r, $k, true ), 0, 8 ) ), '+/', '-_' ), '=' );
	}

	/** Is this one of this site's tokens (its tag checks, in constant time)? Asks nobody: a made-up token never costs a call. */
	public static function token_ok( string $token ): bool {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}\z/', $token ) ) {
			return false;
		}
		$raw = base64_decode( strtr( $token, '-_', '+/' ) . '=', true );
		$k   = ZEST_Docs_Gate::derived_key( 'desk-view-token' );
		if ( false === $raw || 32 !== strlen( $raw ) || '' === $k ) {
			return false;
		}
		// The last character carries two spare bits, so three other spellings decode to the same bytes; only the one new_token()
		// writes is a link (each other spelling would be its own hash and its own budget).
		if ( rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ) !== $token ) {
			return false;
		}
		return hash_equals( substr( hash_hmac( 'sha256', substr( $raw, 0, 24 ), $k, true ), 0, 8 ), substr( $raw, 24 ) );
	}

	/** The customer's link for a token: https://<this site>/estimate/<token>/, or /invoice/<token>/. */
	public static function url( string $token, string $kind = 'estimate' ): string {
		return home_url( ( 'invoice' === $kind ? '/invoice/' : '/estimate/' ) . $token . '/' );
	}

	/** How many days a link works: every screen and sentence that says so asks here. */
	public static function link_days(): int {
		$d = get_option( self::LINK_DAYS_OPT, self::LINK_DAYS );
		$d = is_numeric( $d ) ? (int) $d : self::LINK_DAYS;
		return $d >= self::LINK_DAYS_MIN && $d <= self::LINK_DAYS_MAX ? $d : self::LINK_DAYS;
	}

	/**
	 * When the row's link stops (unix), or 0 when nothing says when it was sent: link_days() after the last email
	 * (emailed_at), or after the link was made (view_at) when that is later: the store may have lost the record of the email
	 * that carried it, and a link just sent must not be dead. Nothing else moves it. The one place the rule is.
	 */
	public static function link_until( array $row ): int {
		$from = 0;
		foreach ( array( 'emailed_at', 'view_at' ) as $k ) {
			$v = is_scalar( $row[ $k ] ?? null ) ? (string) $row[ $k ] : '';
			$t = '' !== $v ? strtotime( $v ) : false;
			if ( false !== $t ) {
				$from = max( $from, $t );
			}
		}
		return $from > 0 ? $from + self::link_days() * 86400 : 0;
	}

	/** Has the row's link stopped (it has one, and its time is over)? */
	public static function link_expired( array $row ): bool {
		$until = '' !== (string) ( $row['view_at'] ?? '' ) ? self::link_until( $row ) : 0;
		return $until > 0 && time() >= $until;
	}

	/** The page's token for one version of one document (its forms must carry it): HMAC under the site's nonce salt. */
	public static function page_token( string $hash, int $version ): string {
		return hash_hmac( 'sha256', 'desk-view|' . $hash . '|' . $version, (string) wp_salt( 'nonce' ) );
	}

	/* ================================================================ serving */

	/**
	 * Is the request's path this route itself, /estimate/<token>/ (the last slash optional, a query allowed)? The page answers
	 * nothing else: ?zest_desk_view=<token> on any other address is left to WordPress.
	 */
	public static function request_is_route( string $token, string $uri, string $kind = 'estimate' ): bool {
		$want = (string) wp_parse_url( self::url( $token, $kind ), PHP_URL_PATH );
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		return '' !== $want && ( $path === $want || $path . '/' === $want );
	}

	/** Which of the two routes this address is, by its own path (never by a query anyone can add): 'estimate', 'invoice' or ''. */
	public static function route_kind( string $token, string $uri ): string {
		foreach ( array( 'estimate', 'invoice' ) as $k ) {
			if ( self::request_is_route( $token, $uri, $k ) ) {
				return $k;
			}
		}
		return '';
	}

	/**
	 * A customer's link that lost a letter or gained one on the way (a mail program's "." or ")") is no route of ours, and a
	 * stranger would then meet the team's sign-in page. Is this address /estimate/<one part>/ or /invoice/<one part>/ of this
	 * site, nothing more? Asked only once WordPress has found nothing there (is_404()), so a real page, whatever its name, is
	 * never touched; the answer is the one 404, and the store is not asked. Every link we email ends in "/", so what a mail
	 * program adds comes after it ("/)", "/%29", "/,"): up to twelve characters there, the first neither a letter nor a digit
	 * (a curly quote is nine as an address), are such a link too; "/feed/", "/page/2/" and any second part are not.
	 */
	public static function cut_link( string $uri ): bool {
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		return 0 === strpos( $path, $home . '/' ) && 1 === preg_match( '#^/(?:estimate|invoice)/[^/]+(?:/(?:[^/A-Za-z0-9][^/]{0,11})?)?$#D', substr( $path, strlen( $home ) ) );
	}

	public static function serve(): void {
		$t   = (string) get_query_var( self::QV );
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only its path is read, and compared with this site's own two routes
		$k   = '' === $t ? '' : self::route_kind( $t, $uri );
		if ( '' === $k ) {
			if ( function_exists( 'is_404' ) && is_404() && self::cut_link( $uri ) ) {
				self::never_cached();
				self::emit( self::not_found() );
				exit;
			}
			return;
		}
		while ( ob_get_level() > 0 && @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.CodeAnalysis.EmptyStatement.DetectedWhile -- a buffer that will not close ends the loop instead of spinning on it
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$post   = 'POST' === $method ? wp_unslash( $_POST ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- answer() checks the page's own token, bound to this link and version, before any field is used
		$from   = class_exists( 'ZDZ_Client_IP' ) ? ZDZ_Client_IP::get() : '';
		self::emit( self::handle( $t, $method, array(), (array) $post, array( 'REMOTE_ADDR' => $from ), $k ) );
		exit;
	}

	public static function emit( array $r ): void {
		status_header( (int) $r['status'] );
		nocache_headers();
		foreach ( $r['headers'] as $k => $v ) {
			header( $k . ': ' . $v, true );
		}
		echo $r['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the whole answer: HTML built escaped below, or the bytes of a PDF
	}

	/* ================================================================ headers and the plain answers */

	/** An address of this site as a security header may name it (its path only, no character that would change the header), or ''. */
	private static function header_url( string $url ): string {
		$url = (string) preg_replace( '/[?#].*\z/s', '', trim( $url ) );
		$url = (string) preg_replace_callback( '/[^\x21-\x7E]/', static function ( $m ) {
			return rawurlencode( $m[0] );
		}, $url );
		return 1 === preg_match( '#^https?://[^\s;,\'"<>]+\z#', $url ) ? $url : '';
	}

	/** The one script the page runs, without its version. */
	private static function script_url(): string {
		return self::header_url( ( defined( 'ZEST_URL' ) ? (string) ZEST_URL : '' ) . 'assets/js/desk-view.js' );
	}

	/** The business's logo as the page draws it and its header allows it, or '' (then the page has none). */
	public static function logo_url(): string {
		return self::header_url( (string) ZEST_Desk::logo_url() );
	}

	/** What every answer carries, whatever it is. */
	private static function base_headers( string $type ): array {
		return array(
			'Content-Type'           => $type,
			'Cache-Control'          => 'no-store, private',
			'X-Robots-Tag'           => 'noindex, nofollow, noarchive',
			'Referrer-Policy'        => 'no-referrer',
			'X-Content-Type-Options' => 'nosniff',
			'X-Frame-Options'        => 'DENY',
			'Permissions-Policy'     => 'camera=(), microphone=(), geolocation=(), payment=()',
		);
	}

	public static function headers(): array {
		$js = self::script_url();
		$im = self::logo_url();
		return self::base_headers( 'text/html; charset=utf-8' ) + array(
			// one script and one picture, each by its exact address: nothing else loads
			'Content-Security-Policy' => "default-src 'none'; script-src " . ( '' !== $js ? $js : "'none'" ) . "; style-src 'unsafe-inline'; img-src " . ( '' !== $im ? $im : "'none'" ) . "; form-action 'self'; base-uri 'none'; frame-ancestors 'none'; connect-src 'self'",
		);
	}

	private static function resp( int $status, string $body, array $extra = array() ): array {
		return array( 'status' => $status, 'headers' => array_merge( self::headers(), $extra ), 'body' => $body );
	}

	/** The one 404: a wrong, cut, malformed, turned-off, void or unknown link, and one of the other kind. Nothing about why. */
	public static function not_found(): array {
		$p = ZEST_Desk::phone();
		$b = ZEST_Desk::business_name();
		return self::resp( 404, self::plain( __( 'This link is no longer available', 'zorderz' ), array(
			__( 'This link is no longer available. Please contact us.', 'zorderz' ),
			'' !== $p ? ( '' !== $b ? $b . ': ' : '' ) . $p : '',
		) ) );
	}

	private static function too_many(): array {
		return self::resp( 429, self::plain( __( 'Please wait', 'zorderz' ), array( __( 'Please wait a minute and try again.', 'zorderz' ) ) ), array( 'Retry-After' => '60' ) );
	}

	/** One link opened LINK_MAX times in the clock hour (a forwarded or leaked link): its own words. */
	private static function opened_many(): array {
		return self::resp( 429, self::plain( __( 'Please try again later', 'zorderz' ), array( __( 'This page has been opened many times in the last hour. Please try again in a little while, or reply to the email.', 'zorderz' ) ) ), array( 'Retry-After' => '600' ) );
	}

	/** A method the page does not answer (PUT, OPTIONS): no store call, nothing counted. */
	private static function not_allowed(): array {
		return self::resp( 405, self::plain( __( 'Not available', 'zorderz' ), array( __( 'This page cannot do that.', 'zorderz' ) ) ), array( 'Allow' => 'GET, POST, HEAD' ) );
	}

	private static function bad_request(): array {
		return self::resp( 400, self::plain( __( 'Please open the link again', 'zorderz' ), array( __( 'This page was out of date. Please open the link in your email again.', 'zorderz' ) ) ) );
	}

	private static function unavailable( string $what ): array {
		$p = ZEST_Desk::phone();
		/* translators: %s: the company phone */
		$then = '' !== $p ? sprintf( __( 'Please try again in a few minutes, or call us at %s.', 'zorderz' ), $p ) : __( 'Please try again in a few minutes.', 'zorderz' );
		return self::resp( 503, self::plain( __( 'Please try again', 'zorderz' ), array( $what . ' ' . $then ) ), array( 'Retry-After' => '120' ) );
	}

	/** A link whose days are over: its own words, and nothing about the document. */
	private static function expired(): array {
		$p = ZEST_Desk::phone();
		return self::resp( 404, self::plain( ZEST_Desk_Words::say( 'EXPIRED_TITLE' ), array(
			'' !== $p ? sprintf( ZEST_Desk_Words::say( 'EXPIRED' ), self::link_days(), $p ) : sprintf( ZEST_Desk_Words::say( 'EXPIRED_NO' ), self::link_days() ),
		) ) );
	}

	/** "This estimate cannot be shown right now.", or the invoice's own sentence. */
	private static function cannot_show( string $kind ): array {
		return self::unavailable( ZEST_Desk_Words::say( 'invoice' === $kind ? 'CANNOT_SHOW_INVOICE' : 'CANNOT_SHOW_ESTIMATE' ) );
	}

	/** The shared device and an account in Privacy View: the same words for every link, the store not asked. */
	private static function not_here(): array {
		return self::resp( 403, self::plain( __( 'Not available', 'zorderz' ), array( __( 'This page is not available to the account signed in here.', 'zorderz' ) ) ) );
	}

	/** After a press: the same page, under an address of which no host has kept a copy. */
	private static function redirect( string $url ): array {
		$url = class_exists( 'ZDZ_Fresh_Page' ) ? ZDZ_Fresh_Page::after( $url ) : $url;
		return array( 'status' => 303, 'headers' => array_merge( self::headers(), array( 'Location' => $url ) ), 'body' => '' );
	}

	/** The language of the page's words, as a browser reads it ("en-GB"). */
	private static function lang(): string {
		if ( class_exists( 'ZEST_Paper_Words' ) && ZEST_Paper_Words::mine() ) {
			return ZEST_Paper_Words::lang();   // the paper on it is in the business's own words
		}
		$site = (string) get_bloginfo( 'language' );
		$own  = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::js_locale() : '';
		$l    = '' !== $own && strtok( $own, '-' ) === strtok( $site, '-' ) ? $own : $site;
		return 1 === preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $l ) ? $l : 'en';
	}

	/**
	 * A page's start, to the end of <head>. On paper (the browser's Print) the buttons are left out: what cannot be a PDF is
	 * kept that way.
	 */
	private static function head( string $title, string $more = '' ): string {
		return '<!DOCTYPE html><html lang="' . esc_attr( self::lang() ) . '"' . ( function_exists( 'is_rtl' ) && is_rtl() ? ' dir="rtl"' : '' ) . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex, nofollow"><title>' . esc_html( $title ) . '</title>'
			. '<style>@media print{form,button{display:none!important}body{padding:0!important;background:rgb(255,255,255)!important}}</style>' . $more . '</head>';
	}

	/**
	 * A short page: the logo (so a customer who meets one knows whose it is; the same bytes for every link) and a few
	 * sentences. What stands between the email_off marks is not rewritten by a CDN that hides email addresses: its script
	 * would not run here.
	 */
	private static function plain( string $title, array $sentences ): string {
		$logo = self::logo_url();
		$h    = self::head( $title ) . '<body style="margin:0;padding:24px;background:rgb(243,244,246);font:16px/24px Arial,Helvetica,sans-serif;color:rgb(31,41,55);">'
			. '<!--email_off--><div style="max-width:560px;margin:40px auto;background:rgb(255,255,255);padding:24px;border-radius:6px;">'
			. ( '' !== $logo ? '<img src="' . esc_attr( $logo ) . '" alt="' . esc_attr( ZEST_Desk::logo_alt() ) . '" style="display:block;max-width:100%;max-height:170px;width:auto;height:auto;border:0;margin:0 0 16px;">' : '' );
		foreach ( $sentences as $s ) {
			$h .= '' !== (string) $s ? '<p>' . esc_html( (string) $s ) . '</p>' : '';
		}
		return $h . '</div><!--/email_off--></body></html>';
	}

	/* ================================================================ the limits */

	/**
	 * Who is asking, for the limits only (and only as a keyed hash): the address serve() was given (ZDZ_Client_IP). An IPv6
	 * address counts by its /64 (one home or phone holds a whole /64 and could rotate through it), an IPv4 one written as IPv6
	 * by itself. No address at all: one shared count, never unlimited.
	 */
	private static function ip( array $server ): string {
		$v = isset( $server['REMOTE_ADDR'] ) && is_scalar( $server['REMOTE_ADDR'] ) ? trim( (string) $server['REMOTE_ADDR'] ) : '';
		if ( false !== filter_var( $v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $v;
		}
		$bin = false !== filter_var( $v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $v ) : false;
		if ( false === $bin || 16 !== strlen( $bin ) ) {
			return 'none';
		}
		if ( 0 === strpos( $bin, str_repeat( "\0", 10 ) . "\xFF\xFF" ) ) {
			return (string) inet_ntop( substr( $bin, 12 ) );
		}
		return 'v6:' . bin2hex( substr( $bin, 0, 8 ) );
	}

	/** One more of this count, kept for $ttl seconds: false when it is full. Best effort (two requests side by side may both pass). */
	private static function count_one( string $name, int $max, int $ttl ): bool {
		$n = (int) get_transient( $name );
		if ( $n >= $max ) {
			return false;
		}
		set_transient( $name, $n + 1, $ttl );
		return true;
	}

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	/**
	 * Per address, per clock minute. The counter is named by an HMAC of the address under the site's salt: never the address,
	 * nor a plain hash of it (which anyone could reverse by trying every IPv4 address).
	 */
	private static function rate_ok( string $method, array $server ): bool {
		$post = 'POST' === $method;
		$name = 'zest_dv_' . ( $post ? 'p' : 'g' ) . '_' . substr( hash_hmac( 'sha256', 'desk-view-ip|' . self::ip( $server ) . '|' . gmdate( 'YmdHi', self::now() ), (string) wp_salt( 'nonce' ) ), 0, 32 );
		return self::count_one( $name, $post ? self::POST_MAX : self::GET_MAX, 60 );
	}

	/**
	 * One link's budgets in a clock hour, whatever addresses its requests come from, each counted BEFORE the store is asked:
	 *   'g'  page loads, and posts without the page's own token: LINK_MAX
	 *   'a'  Approve with the page's token: APPROVE_MAX (loads and beacons cannot spend it, so a link holder who used up the
	 *        loads still cannot stop the customer approving)
	 *   'd'  Download PDF with the page's token: PDF_MAX
	 *   's'  the page's beacons (viewed, engaged) with its token: SEEN_MAX
	 *   'o'  "opened" writes (a load past it is drawn, not counted): SEEN_MAX
	 * Each counter is named by an HMAC of the link's hash under the site's salt (never the token, nor the hash the store
	 * knows). True when this one may go.
	 */
	private static function budget_ok( string $hash, string $kind, int $max ): bool {
		$name = 'zest_dv_' . $kind . '_' . substr( hash_hmac( 'sha256', 'desk-view-budget|' . $kind . '|' . $hash . '|' . gmdate( 'YmdH', self::now() ), (string) wp_salt( 'nonce' ) ), 0, 32 );
		return self::count_one( $name, $max, 3600 );
	}

	/* ================================================================ who is signed in here */

	/**
	 * Who opened the page: '' nobody signed in, or a customer who has an account of their own on this site; 'team' anyone else
	 * signed in; 'none' the shared device or an account in Privacy View (an answer that cannot be had counts as that).
	 */
	private static function viewer(): string {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return '';
		}
		$uid = (int) get_current_user_id();
		try {
			if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
				return 'none';
			}
			if ( class_exists( 'ZEST_Salesperson' ) && ZEST_Salesperson::is_kiosk( $uid ) ) {
				return 'none';
			}
		} catch ( \Throwable $e ) {
			return 'none';
		}
		$u     = get_userdata( $uid );
		$roles = $u && ! empty( $u->roles ) ? array_values( (array) $u->roles ) : array();
		// a shop's own customer accounts: every other account, one with no role at all too, is the team's
		$customer = $roles && ! array_diff( $roles, array( 'subscriber', 'customer' ) ) && ! user_can( $uid, 'zdz_access_app' );
		return $customer ? '' : 'team';
	}

	/* ================================================================ the answer */

	/**
	 * The whole answer to one request, as data: { status, headers, body }. Never throws (a plain 503 instead).
	 *
	 * @param string $token  The 43 characters from the address (anything: it is checked here).
	 * @param string $method GET, HEAD or POST.
	 * @param array  $get    The query (unused: nothing is read from the address but the token).
	 * @param array  $post   The form (act, v, pt, level).
	 * @param array  $server { REMOTE_ADDR }: the visitor's address, for the limits only.
	 * @param string $kind   The route it came by, 'estimate' or 'invoice'.
	 */
	public static function handle( string $token, string $method, array $get, array $post, array $server, string $kind = 'estimate' ): array {
		$kind = 'invoice' === $kind ? 'invoice' : 'estimate';
		self::never_cached();
		try {
			return self::answer( $token, strtoupper( $method ), $post, $server, $kind );
		} catch ( \Throwable $e ) {
			self::log( 'the customer page failed (' . get_class( $e ) . ').' );
			return self::cannot_show( $kind );
		}
	}

	/** Beside no-store: page caches that honour this constant never keep a copy. */
	private static function never_cached(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}

	/** One line in the server's log: what happened and a document's number at most. */
	private static function log( string $what ): void {
		error_log( 'Zorderz Estimates: ' . $what );
	}

	/** A document's number as it may be logged. */
	private static function number_of( array $row ): string {
		$n = is_scalar( $row['number'] ?? null ) ? (string) $row['number'] : '';
		return substr( (string) preg_replace( '/[^A-Za-z0-9_.:#\/-]/', '', $n ), 0, 40 );
	}

	private static function answer( string $token, string $method, array $post, array $server, string $kind ): array {
		$viewer = self::viewer();
		if ( 'none' === $viewer ) {
			$r = self::not_here();
			return 'HEAD' === $method ? array( 'body' => '' ) + $r : $r;
		}
		// every field one string; a list (pt[]=…) is empty, so nothing casts an array
		$post = array_map( static function ( $v ) {
			return is_scalar( $v ) ? (string) $v : '';
		}, $post );
		if ( ! ZEST_Docs_Gate::configured() ) {
			return self::cannot_show( $kind );   // every link alike: nothing to tell apart
		}
		if ( ! self::token_ok( $token ) ) {
			$r = self::not_found();   // made up, cut, changed: the one 404, nothing written or asked, not even a counter
			return 'HEAD' === $method ? array( 'body' => '' ) + $r : $r;
		}
		if ( 'HEAD' === $method ) {
			return array( 'status' => 200, 'headers' => self::headers(), 'body' => '' );   // no store call, nothing counted
		}
		if ( 'GET' !== $method && 'POST' !== $method ) {
			return self::not_allowed();
		}
		if ( ! self::rate_ok( $method, $server ) ) {
			return self::too_many();
		}
		$hash = hash( 'sha256', $token );   // the store only ever hears this

		// The link's own budgets, before the store is asked: a post that carries the page's token spends Approve's, the PDF's or
		// the beacons' budget; a load, or a post without that token, the loads' budget.
		$act = 'POST' === $method ? ( $post['act'] ?? '' ) : '';
		$pv  = 'POST' === $method ? self::pt_for( $hash, $post ) : 0;
		if ( 'approve' === $act && $pv > 0 ) {
			if ( ! self::budget_ok( $hash, 'a', self::APPROVE_MAX ) ) {
				return self::too_many();
			}
		} elseif ( 'seen' === $act && $pv > 0 && in_array( $post['level'] ?? '', array( 'viewed', 'engaged' ), true ) ) {
			if ( ! self::budget_ok( $hash, 's', self::SEEN_MAX ) ) {
				return self::too_many();
			}
		} elseif ( 'pdf' === $act && $pv > 0 ) {
			if ( ! self::budget_ok( $hash, 'd', self::PDF_MAX ) ) {
				return self::opened_many();   // an hour's count, so the hour's words
			}
		} elseif ( ! self::budget_ok( $hash, 'g', self::LINK_MAX ) ) {
			return 'GET' === $method ? self::opened_many() : self::too_many();
		}

		$found = self::find( $hash, $kind );
		if ( ! is_array( $found ) ) {
			return 'not_found' === $found ? self::not_found() : ( 'expired' === $found ? self::expired() : self::cannot_show( $kind ) );
		}
		$url = self::url( $token, $kind );
		if ( 'team' === $viewer ) {
			// A member of the team opening the link (from their Sent copy, say) is not the customer: nothing is counted, and
			// Approve is off; a post is answered with the page and its note. The PDF is theirs to look at too.
			return 'pdf' === $act ? self::pdf( $found, $hash, $url, $post, true ) : self::page( $found, $hash, $url, '', true );
		}
		if ( 'POST' === $method ) {
			if ( 'approve' === $act && 'estimate' === $kind ) {   // an invoice is never approved
				return self::approve( $found, $hash, $url, $post );
			}
			if ( 'pdf' === $act ) {
				return self::pdf( $found, $hash, $url, $post, false );
			}
			return 'seen' === $act ? self::seen( $found, $hash, $post ) : self::bad_request();
		}
		if ( self::budget_ok( $hash, 'o', self::SEEN_MAX ) ) {
			// Following the link counts as "opened". Best effort: the page never waits on it failing, and past SEEN_MAX in the
			// hour it is drawn without being counted.
			ZEST_Docs_Gate::call( 'doc.seen', array( 'view_hash' => $hash, 'level' => 'opened' ), 5 );
			self::old_opened( $found );
		}
		return self::page( $found, $hash, $url, '' );
	}

	/**
	 * The document behind a token's hash: its row (the body still sealed, an invoice's payments beside it), 'not_found'
	 * (unknown, void, turned off, or the other kind's: one answer for all), 'expired' (its days are over), or 'unavailable'
	 * (the store did not answer, or the site is not set up).
	 *
	 * @return array|string
	 */
	private static function find( string $hash, string $kind = 'estimate' ) {
		$r = ZEST_Docs_Gate::call( 'doc.by_view', array( 'view_hash' => $hash ), 8 );
		if ( empty( $r['ok'] ) ) {
			return in_array( (string) ( $r['error'] ?? '' ), array( 'not_found', 'bad_request', 'void', 'not_estimate' ), true ) ? 'not_found' : 'unavailable';
		}
		$row = is_array( $r['result']['doc'] ?? null ) ? $r['result']['doc'] : array();
		if ( $kind !== ( $row['kind'] ?? '' ) || 'void' === ( $row['status'] ?? '' ) || (int) ( $row['version'] ?? 0 ) < 1 ) {
			return 'not_found';   // the other kind's route (the store finds both by a link), or belt and braces
		}
		if ( self::link_expired( $row ) ) {
			return 'expired';
		}
		$row['__body'] = is_string( $r['result']['body'] ?? null ) ? $r['result']['body'] : '';
		$row['__pays'] = 'invoice' === $kind && is_array( $r['result']['pays'] ?? null ) ? $r['result']['pays'] : array();
		return $row;
	}

	/**
	 * The row's own body, opened: null when it cannot be opened, or when it is not this row's (its number and its kind must be
	 * the row's; a store that answered with another document's body is never drawn).
	 */
	private static function body_of( array $row ): ?array {
		$body = ZEST_Docs_Gate::unseal( $row['__body'] ?? '' );
		if ( ! is_array( $body ) ) {
			self::log( 'the customer page could not open ' . self::number_of( $row ) . ' (is the sealing key the one it was locked with?).' );
			return null;
		}
		if ( (string) ( $body['number'] ?? '' ) !== (string) ( $row['number'] ?? '' ) || (string) ( $body['kind'] ?? '' ) !== (string) ( $row['kind'] ?? '' ) ) {
			self::log( 'the customer page refused a document whose body is not its own (body_mismatch).' );
			return null;
		}
		return $body;
	}

	/** The row as the desk reads it, without what find() put beside it. */
	private static function bare( array $row ): array {
		unset( $row['__body'], $row['__pays'] );
		return $row;
	}

	/** The document as its customer sees it; null when a text on it could not be checked for gate codes just now. */
	private static function document( array $row, array $body ): ?array {
		$doc = ZEST_Desk::customer_doc( self::bare( $row ), $body, (array) ( $row['__pays'] ?? array() ) );
		return is_callable( array( 'ZEST_Desk', 'texts_checked' ) ) && ! ZEST_Desk::texts_checked() ? null : $doc;
	}

	/** Is this document held back from its customer: an estimate not offered for approval, an invoice without its ways to pay? */
	private static function held( array $row, array $body ): bool {
		if ( 'invoice' === ( $row['kind'] ?? '' ) ) {
			return (bool) ZEST_Desk::invoice_held( self::bare( $row ), $body );
		}
		if ( '' !== (string) ( $row['approved_at'] ?? '' ) ) {
			return false;
		}
		if ( class_exists( 'ZEST_Away' ) && ( ZEST_Away::holds_back( $row, $body ) || ( self::is_linked( $row ) && ZEST_Away::replaced( self::old_estimate_id( $row, $body ), (string) ( $row['created_at'] ?? '' ) ) ) ) ) {
			return true;   // the estimate it stands for was changed since: this is the older version
		}
		if ( ! class_exists( 'ZEST_Desk_Paper' ) ) {
			return false;
		}
		// Does it surely ask a deposit over the limit (Estimates' own rule)? A check that cannot be made holds it.
		try {
			return ! empty( ZEST_Desk_Paper::findings( 'estimate', (string) ( $row['number'] ?? '' ), $body )['blocking'] );
		} catch ( \Throwable $e ) {
			self::log( 'the deposit wording of ' . self::number_of( $row ) . ' could not be checked (' . get_class( $e ) . '); its customer cannot approve it.' );
			return true;
		}
	}

	/** Is it held because it is an earlier version for good, and not only while the estimate is being changed? */
	private static function older( array $row, array $body ): bool {
		if ( ! class_exists( 'ZEST_Away' ) || ! self::is_linked( $row ) ) {
			return class_exists( 'ZEST_Away' ) && ZEST_Away::is_older( $row, $body );
		}
		$id = self::old_estimate_id( $row, $body );
		return ZEST_Away::replaced( $id, (string) ( $row['created_at'] ?? '' ) ) && null === ZEST_Away::change_of( $id );
	}

	/* ================================================================ the page */

	private static function note( string $words, string $colours, string $margin ): string {
		return '<p role="status" style="margin:' . $margin . ';padding:12px 14px;' . $colours . 'border-radius:6px;">' . esc_html( $words ) . '</p>';
	}

	/**
	 * The page: the document, then Approve (or when it was approved), an invoice's money, and Download PDF. $notice: '' or
	 * 'changed'. $staff: the team's preview (its note at the top, no beacons, Approve shown switched off).
	 */
	private static function page( array $row, string $hash, string $url, string $notice, bool $staff = false ): array {
		$inv  = 'invoice' === ( $row['kind'] ?? '' );
		$body = self::body_of( $row );
		$doc  = null !== $body ? self::document( $row, $body ) : null;
		if ( null === $body || null === $doc ) {
			return self::cannot_show( $inv ? 'invoice' : 'estimate' );
		}
		$version = (int) $row['version'];
		$pt      = self::page_token( $hash, $version );
		$phone   = ZEST_Desk::phone();
		$biz     = ZEST_Desk::business_name();
		$at      = (string) ( $row['approved_at'] ?? '' );
		$held    = self::held( $row, $body );
		$amber   = 'background:rgb(254,243,199);color:rgb(120,53,15);';

		if ( $inv ) {
			/* translators: 1: a number, 2: the company */
			$title = '' !== $biz ? sprintf( __( 'Invoice %1$s from %2$s', 'zorderz' ), $doc['number'], $biz ) : __( 'Invoice', 'zorderz' ) . ' ' . $doc['number'];
		} else {
			/* translators: 1: a number, 2: the company */
			$title = '' !== $biz ? sprintf( __( 'Estimate %1$s from %2$s', 'zorderz' ), $doc['number'], $biz ) : __( 'Estimate', 'zorderz' ) . ' ' . $doc['number'];
		}
		$js   = self::script_url();
		$ver  = '' !== $js && defined( 'ZEST_VERSION' ) ? '?ver=' . rawurlencode( (string) ZEST_VERSION ) : '';
		if ( '' !== $ver && function_exists( 'zdz_asset_src' ) ) {
			$ver = substr( (string) zdz_asset_src( $js . $ver ), strlen( $js ) ); // a changed file has a new address
		}
		$tell = ! $staff && '' !== $js;   // no beacons from the team: their visit is not counted
		$h    = self::head( $title, $tell ? '<script src="' . esc_attr( $js . $ver ) . '" defer></script>' : '' );
		$h   .= '<body' . ( $tell ? ' data-pt="' . esc_attr( $pt ) . '" data-v="' . esc_attr( (string) $version ) . '" data-url="' . esc_attr( $url ) . '"' : '' ) . ' style="margin:0;padding:16px;background:rgb(243,244,246);">';
		$h   .= '<!--email_off--><div style="max-width:780px;margin:0 auto;background:rgb(255,255,255);padding:24px;border-radius:6px;font:14px/18px Arial,Helvetica,sans-serif;color:rgb(31,41,55);overflow-wrap:break-word;">';
		if ( $staff ) {
			$h .= self::note( $held || $inv
				? __( 'Staff preview: this is what the customer sees, and your visit is not counted.', 'zorderz' )
				: __( 'Staff preview: this is what the customer sees. Approve is off while you are signed in, and your visit is not counted.', 'zorderz' ), 'background:rgb(219,234,254);color:rgb(30,58,138);', '0 0 20px' );
		}
		if ( 'changed' === $notice ) {
			$h .= self::note( ZEST_Desk_Words::say( $inv ? 'CHANGED_INVOICE' : 'CHANGED_ESTIMATE' ), $amber, '0 0 20px' );
		}
		$h .= ZEST_Desk::paper_html( $doc, ZEST_Desk::business(), self::logo_url() );
		$h .= '<div style="margin-top:28px;padding-top:20px;border-top:1px solid rgb(229,231,235);">';

		$get = $held ? '' : self::pdf_part( $doc, $url, $version, $pt );
		/* translators: %s: the company phone */
		$ask = '<p style="margin:14px 0 0;color:rgb(75,85,99);">' . esc_html( '' !== $phone ? sprintf( __( 'Questions? Reply to the email this came in, or call %s.', 'zorderz' ), $phone ) : __( 'Questions? Reply to the email this came in.', 'zorderz' ) ) . '</p>';
		if ( $inv ) {
			$h .= self::money( $doc, $held, $phone ) . $get . $ask;
		} elseif ( '' !== $at ) {
			$h .= '<p role="status" style="margin:0;font:bold 16px/22px Arial,Helvetica,sans-serif;color:rgb(21,128,61);">' . esc_html( self::approved_words( $at ) . self::agreement_next( $row, $body ) ) . '</p>' . $get;
		} elseif ( $held && self::older( $row, $body ) ) {
			$h .= self::note( ZEST_Desk_Words::phone(
				/* translators: %s: the company phone */
				__( 'There is a newer version of this estimate, so this one can\'t be approved any more. Call us at %s.', 'zorderz' ),
				__( 'There is a newer version of this estimate, so this one can\'t be approved any more. Reply to the email it came in.', 'zorderz' ),
				$phone
			), $amber, '0' );
		} elseif ( $held ) {
			$h .= self::note( ZEST_Desk_Words::phone(
				/* translators: %s: the company phone */
				__( 'This estimate is being updated, so it can\'t be approved just now. Call us at %s.', 'zorderz' ),
				__( 'This estimate is being updated, so it can\'t be approved just now. Reply to the email it came in.', 'zorderz' ),
				$phone
			), $amber, '0' );
		} elseif ( $staff ) {
			$h .= '<button type="button" disabled aria-disabled="true" style="' . esc_attr( ZEST_Desk::BUTTON_STYLE . 'opacity:.5;cursor:not-allowed;' ) . '">' . esc_html__( 'Approve estimate', 'zorderz' ) . '</button>' . $get;
		} else {
			$h .= self::form( $url, 'approve', $version, $pt, ZEST_Desk::BUTTON_STYLE . 'cursor:pointer;', __( 'Approve estimate', 'zorderz' ), '0' ) . $get . $ask;
		}
		return self::resp( 200, $h . '</div></div><!--/email_off--></body></html>' );
	}

	/** A form that posts to this page, with its token and version: one button. */
	private static function form( string $url, string $act, int $version, string $pt, string $style, string $label, string $margin ): string {
		return '<form method="post" action="' . esc_attr( $url ) . '" style="margin:' . esc_attr( $margin ) . ';"><input type="hidden" name="act" value="' . esc_attr( $act ) . '"><input type="hidden" name="v" value="' . esc_attr( (string) $version ) . '"><input type="hidden" name="pt" value="' . esc_attr( $pt ) . '">'
			. '<button type="submit" style="' . esc_attr( $style ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** "Approved on December 21, 2026 at 3:05 PM. Thank you!", as the business writes a date and a time. */
	private static function approved_words( string $at ): string {
		$ts = strtotime( $at );
		if ( false === $ts ) {
			return __( 'Approved. Thank you!', 'zorderz' );
		}
		$as = static function ( string $f ) use ( $ts ): string {
			return (string) wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( $f ) : $f, $ts );
		};
		/* translators: 1: a date, 2: a time */
		return sprintf( __( 'Approved on %1$s at %2$s. Thank you!', 'zorderz' ), $as( 'F j, Y' ), $as( 'g:i A' ) );
	}

	/**
	 * After Approve, what comes next when an agreement does: only for an estimate made on the desk whose schedule the switches
	 * want (ZEST_Desk_Paper::schedule_wanted()) and whose notes carry the schedule exactly as it should read. Else ''.
	 */
	private static function agreement_next( array $row, array $body ): string {
		if ( ! class_exists( 'ZEST_Desk_Paper' ) || ! class_exists( 'ZEST_Terms_Note' ) || self::is_linked( $row ) ) {
			return '';
		}
		try {
			$doc = ZEST_Desk_Paper::fb_doc( 'estimate', (string) ( $row['number'] ?? '' ), $body );
			if ( ! ZEST_Desk_Paper::schedule_wanted( $doc ) || null === ZEST_Terms_Note::valid_block( $doc ) ) {
				return '';
			}
			$when = trim( (string) ( ZEST_Terms_Note::words()['window_line'] ?? '' ) );
			return ' ' . __( 'Next, we\'ll send you your agreement to sign.', 'zorderz' ) . ( '' !== $when ? ' ' . $when : '' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Download PDF, or one line when this document can't be made a PDF (letters its fonts can't print, or too long). Made here
	 * once to know: it is a few milliseconds of plain PHP, and the button never leads to a refusal.
	 */
	private static function pdf_part( array $doc, string $url, int $version, string $pt ): string {
		if ( empty( ZEST_Desk::customer_pdf( $doc )['ok'] ) ) {
			return '<p style="margin:16px 0 0;color:rgb(75,85,99);">' . esc_html( ZEST_Desk_Words::say( 'NO_PDF' ) ) . '</p>';
		}
		return self::form( $url, 'pdf', $version, $pt, self::PLAIN_BUTTON, ZEST_Desk_Words::say( 'DOWNLOAD' ), '16px 0 0' );
	}

	/** Under an invoice: what was paid, the balance, and how to pay (or, held, that it is being updated). */
	private static function money( array $doc, bool $held, string $phone ): string {
		$m    = ZEST_Desk::money_words( $doc );
		$h    = '';
		$head = '<h2 style="margin:0 0 8px;font:bold 15px/20px Arial,Helvetica,sans-serif;color:rgb(17,24,39);">';
		$cell = 'border-bottom:1px solid rgb(229,231,235);vertical-align:top;';
		if ( $m['rows'] ) {
			$h .= $head . esc_html( ZEST_Desk_Words::say( 'PAID_LIST' ) ) . '</h2><table style="border-collapse:collapse;width:100%;max-width:460px;margin:0 0 16px;">';
			foreach ( $m['rows'] as $r ) {
				$td = 'style="padding:7px 12px 7px 0;' . $cell . '"';
				$h .= '<tr>' . ( '' !== (string) $r[0] ? '<td ' . $td . '>' . esc_html( (string) $r[0] ) . '</td><td ' . $td . '>' : '<td colspan="2" ' . $td . '>' ) . esc_html( (string) $r[1] ) . '</td>'
					. '<td style="padding:7px 0;' . $cell . 'text-align:right;white-space:nowrap;">' . esc_html( (string) $r[2] ) . '</td></tr>';
			}
			$h .= '</table>';
		}
		if ( ! $m['unsure'] ) {   // not sure: the paper above has said it already, in the balance's own place
			$full = ZEST_Desk_Words::say( 'PAID_FULL' ) === $m['balance'];
			$h   .= '<p style="margin:0;font:bold 20px/26px Arial,Helvetica,sans-serif;color:' . ( $full ? 'rgb(21,128,61)' : 'rgb(17,24,39)' ) . ';">' . esc_html( (string) $m['balance'] ) . '</p>';
		}
		if ( $held ) {
			return $h . self::note( ZEST_Desk_Words::phone( ZEST_Desk_Words::say( 'HELD' ), ZEST_Desk_Words::say( 'HELD_NO' ), $phone ), 'background:rgb(254,243,199);color:rgb(120,53,15);', '16px 0 0' );
		}
		if ( $m['how'] ) {
			$h .= '<div style="margin:16px 0 0;padding:16px 18px;background:rgb(243,244,246);border-radius:6px;">' . $head . esc_html( ZEST_Desk_Words::say( 'PAY_HEAD' ) ) . '</h2>';
			foreach ( $m['how'] as $r ) {
				$h .= '<p style="margin:0 0 6px;overflow-wrap:anywhere;"><strong>' . esc_html( (string) $r[0] ) . '</strong> ' . esc_html( (string) $r[1] ) . '</p>';
			}
			$h .= ( '' !== (string) $m['note'] ? '<p style="margin:10px 0 0;color:rgb(75,85,99);">' . esc_html( (string) $m['note'] ) . '</p>' : '' ) . '</div>';
		}
		return $h;
	}

	/* ================================================================ act=pdf */

	/**
	 * The document as the page shows it now, as a file. Only with the page's own token; a page drawn before an edit gets the
	 * latest version to read, never an old file; held, or with letters the PDF can't print, the page as it is (it has no
	 * button). A customer's download counts as engaged (best effort, within SEEN_MAX); the team's as nothing.
	 */
	private static function pdf( array $row, string $hash, string $url, array $post, bool $staff ): array {
		$v = self::page_token_ok( $row, $hash, $post );
		if ( 0 === $v ) {
			return self::bad_request();
		}
		if ( $v !== (int) $row['version'] ) {
			return self::page( $row, $hash, $url, 'changed', $staff );
		}
		$body = self::body_of( $row );
		$doc  = null !== $body ? self::document( $row, $body ) : null;
		if ( null === $body || null === $doc ) {
			return self::unavailable( ZEST_Desk_Words::say( 'PDF_LATER' ) );
		}
		if ( self::held( $row, $body ) ) {
			return self::page( $row, $hash, $url, '', $staff );
		}
		$r = ZEST_Desk::customer_pdf( $doc );
		if ( empty( $r['ok'] ) ) {
			return 'error' === (string) ( $r['why'] ?? 'error' ) ? self::unavailable( ZEST_Desk_Words::say( 'PDF_LATER' ) ) : self::page( $row, $hash, $url, '', $staff );
		}
		if ( ! $staff && self::budget_ok( $hash, 's', self::SEEN_MAX ) ) {
			ZEST_Docs_Gate::call( 'doc.seen', array( 'view_hash' => $hash, 'level' => 'engaged' ), 5 );
			self::old_opened( $row );
		}
		$name = trim( (string) preg_replace( '/[^A-Za-z0-9.-]+/', '-', (string) ( $r['filename'] ?? '' ) ), '-.' );
		return array(
			'status'  => 200,
			'headers' => self::base_headers( 'application/pdf' ) + array( 'Content-Disposition' => 'attachment; filename="' . ( '' !== $name ? $name : 'document.pdf' ) . '"' ),
			'body'    => $r['pdf'],
		);
	}

	/* ================================================================ act=approve */

	/** Is the posted page token this link's for the posted version? The version, or 0. Asks nobody. */
	private static function pt_for( string $hash, array $post ): int {
		$v  = (string) ( $post['v'] ?? '' );
		$pt = (string) ( $post['pt'] ?? '' );
		if ( 1 !== preg_match( '/^[1-9]\d{0,8}\z/', $v ) || 64 !== strlen( $pt ) ) {
			return 0;
		}
		return hash_equals( self::page_token( $hash, (int) $v ), $pt ) ? (int) $v : 0;
	}

	/** Does the posted page token belong to this document at a version it has had? The version, or 0. */
	private static function page_token_ok( array $row, string $hash, array $post ): int {
		$v = self::pt_for( $hash, $post );
		return $v > 0 && $v <= (int) $row['version'] ? $v : 0;
	}

	private static function not_recorded(): array {
		return self::unavailable( __( 'Your approval could not be recorded just now.', 'zorderz' ) );
	}

	/** act=approve: once, for the version the page showed. */
	private static function approve( array $row, string $hash, string $url, array $post ): array {
		$v = self::page_token_ok( $row, $hash, $post );
		if ( 0 === $v ) {
			return self::bad_request();
		}
		if ( '' !== (string) ( $row['approved_at'] ?? '' ) ) {
			return self::redirect( $url );   // approved already (a second press, another tab): the page says so
		}
		if ( $v !== (int) $row['version'] ) {
			return self::page( $row, $hash, $url, 'changed' );   // drawn before an edit: the latest version, to read again
		}
		// The version the page showed, checked again before anything is recorded: a sure ask over the deposit limit (or a body that
		// cannot be read) is never approved; the page with its notice, nothing recorded, nobody told.
		$shown = self::body_of( $row );
		if ( null === $shown || self::held( $row, $shown ) ) {
			return self::page( $row, $hash, $url, '' );
		}
		$args = array( 'view_hash' => $hash, 'version' => $v );
		$r    = ZEST_Docs_Gate::call( 'doc.approve', $args, 8 );
		$lost = false;
		if ( empty( $r['ok'] ) && in_array( (string) ( $r['error'] ?? '' ), array( 'unreachable', 'bad_answer', 'server_error' ), true ) ) {
			// The store may have recorded it and the answer been lost: asked once more (approving twice is approving once).
			$lost = true;
			$r    = ZEST_Docs_Gate::call( 'doc.approve', $args, 8 );
		}
		if ( ! empty( $r['ok'] ) ) {
			$doc   = is_array( $r['result']['doc'] ?? null ) ? $r['result']['doc'] : $row;
			$first = empty( $r['result']['again'] );
			if ( ! $first && $lost ) {
				// "again" after a lost answer: our own first try, most likely, when it was recorded a moment ago
				$at    = strtotime( (string) ( $doc['approved_at'] ?? '' ) );
				$first = false !== $at && abs( time() - $at ) <= 120;
			}
			if ( $first ) {
				self::first_approval( $row, $hash, $v, $shown );
			}
			return self::redirect( $url );
		}
		$err = (string) ( $r['error'] ?? '' );
		if ( 'changed' === $err ) {
			$again = self::find( $hash );   // an edit landed between the page's read and the approval
			if ( is_array( $again ) ) {
				return self::page( $again, $hash, $url, 'changed' );
			}
			return 'expired' === $again ? self::expired() : ( 'not_found' === $again ? self::not_found() : self::not_recorded() );
		}
		return in_array( $err, array( 'not_found', 'void', 'not_estimate' ), true ) ? self::not_found() : self::not_recorded();
	}

	/** What the first approval sets going, each on its own: the approval is recorded already, whatever happens here. */
	private static function first_approval( array $row, string $hash, int $version, array $shown ): void {
		$n = self::number_of( $row );
		try {
			// What this customer saw, fingerprinted (hashes and numbers, no words) and kept once, before anything else, so nobody
			// later marks accepted a version they did not approve.
			if ( class_exists( 'ZEST_Desk_Old' ) && method_exists( 'ZEST_Desk_Old', 'keep_seen' ) ) {
				ZEST_Desk_Old::keep_seen( (string) ( $row['id'] ?? '' ), $version, $shown );
			}
		} catch ( \Throwable $e ) {
			self::log( 'what the customer approved on ' . $n . ' was not kept (' . get_class( $e ) . '); it is read from the store\'s copy.' );
		}
		try {
			self::old_accept_soon( self::old_estimate_id( $row, $shown ) );
			if ( class_exists( 'ZEST_Away' ) ) {
				ZEST_Away::approved_soon( $shown );
			}
		} catch ( \Throwable $e ) {
			self::log( 'the stamp of ' . $n . '\'s approval was not scheduled (' . get_class( $e ) . ').' );
		}
		try {
			self::tell( $row, $hash );
		} catch ( \Throwable $e ) {
			self::log( 'telling of ' . $n . '\'s approval failed (' . get_class( $e ) . ').' );
		}
	}

	/**
	 * Who sent it hears of it (ZDZ_Alert_Router), and the admin log has it, by number only: never the customer's name. The admin
	 * log notes the request's address on its rows; a customer's is not ours to keep, so it is hidden while these two run.
	 */
	private static function tell( array $row, string $hash ): void {
		$n = self::number_of( $row );
		// Two tabs, or a retried first call after a lost answer, may both take the approval for theirs: told, and logged, once
		// per link (a row only the first request can make).
		if ( ! self::once( 'zest_dv_told_' . substr( hash_hmac( 'sha256', 'desk-view-told|' . $hash, (string) wp_salt( 'nonce' ) ), 0, 24 ) ) ) {
			return;
		}
		$body  = self::body_of( $row );
		$shown = $n;
		$total = '';
		if ( null !== $body ) {
			$doc   = ZEST_Desk::customer_doc( self::bare( $row ), $body );
			$total = ZEST_Desk::dollars( (string) ( $doc['totals']['total'] ?? '0.00' ) );   // what the customer saw
			if ( ! empty( $doc['linked'] ) ) {
				/* translators: %s: an estimate's number in the billing system */
				$shown = sprintf( __( 'estimate %s', 'zorderz' ), self::number_of( array( 'number' => $doc['number'] ?? '' ) ) );
			}
		}
		self::log( $n . ' approved by the customer.' );
		/* translators: 1: the estimate's number, 2: its total */
		$words = '' !== $total ? sprintf( __( 'The customer approved %1$s (%2$s).', 'zorderz' ), $shown, $total ) : sprintf( __( 'The customer approved %s.', 'zorderz' ), $shown ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- the second sentence's one place is the number, as the comment above says
		self::without_address( static function () use ( $row, $body, $words, $shown, $n ) {
			$to = self::told( $row, $body );
			if ( null !== self::$teller ) {
				call_user_func( self::$teller, $to, $words, $n );
				return;
			}
			foreach ( class_exists( 'ZDZ_Alert_Router' ) && method_exists( 'ZDZ_Alert_Router', 'send' ) ? $to : array() as $uid ) {
				try {
					ZDZ_Alert_Router::send( self::ALERT, $uid, __( 'Estimate approved', 'zorderz' ), $words, array( 'plugin' => ZEST_Desk::APP_ID, 'url' => '' ) );
				} catch ( \Throwable $e ) {
					self::log( 'the approval alert for ' . $n . ' failed (' . get_class( $e ) . ').' );
				}
			}
			if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
				try {
					/* translators: %s: an estimate's number */
					ZDZ_Admin_Dashboard::log_action( 0, self::ALERT, sprintf( __( 'Document desk: the customer approved %s', 'zorderz' ), $shown ), ZEST_Desk::APP_ID, array( 'number' => $n ) );
				} catch ( \Throwable $e ) {
					self::log( 'the admin log of ' . $n . '\'s approval failed (' . get_class( $e ) . ').' );
				}
			}
		} );
	}

	/** Runs $f with the visitor's address out of reach (the server's fields, and what a trusted proxy said), then puts it back. */
	private static function without_address( callable $f ): void {
		$kept = array();
		foreach ( array( 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP' ) as $k ) {
			if ( array_key_exists( $k, $_SERVER ) ) {
				$kept[ $k ] = $_SERVER[ $k ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- kept only to be put back as it was
				unset( $_SERVER[ $k ] );
			}
		}
		add_filter( 'zdz_client_ip', '__return_empty_string', PHP_INT_MAX );
		try {
			$f();
		} finally {
			remove_filter( 'zdz_client_ip', '__return_empty_string', PHP_INT_MAX );
			foreach ( $kept as $k => $v ) {
				$_SERVER[ $k ] = $v;
			}
		}
	}

	/**
	 * Who hears of the first approval. An estimate made on the desk: its maker. One that began in the billing system: the
	 * estimate's own salesperson (ZEST_Salesperson::for_row() on its newest row, else that row's maker) and, when someone
	 * else, the person who sent it again; each only while they may still open it and use the desk: never the shared device or
	 * an account in Privacy View.
	 *
	 * @return int[] user ids, once each
	 */
	private static function told( array $row, ?array $body ): array {
		$by  = (int) ( $row['created_by'] ?? 0 );
		$fid = null !== $body ? self::old_estimate_id( $row, $body ) : '';
		if ( '' === $fid || ! method_exists( 'ZEST_Desk_Old', 'newest_real_row' ) ) {
			return $by > 0 ? array( $by ) : array();
		}
		$er = ZEST_Desk_Old::newest_real_row( $fid );
		$sp = array();
		if ( is_array( $er ) && class_exists( 'ZEST_Salesperson' ) && method_exists( 'ZEST_Salesperson', 'for_row' ) ) {
			try {
				$sp = array_map( 'intval', (array) ( ZEST_Salesperson::for_row( $er )['salesperson_uids'] ?? array() ) );
			} catch ( \Throwable $e ) {
				$sp = array();
			}
		}
		if ( ! $sp && is_array( $er ) ) {
			$sp = array( (int) ( $er['created_by'] ?? 0 ) );
		}
		$out = array();
		foreach ( array_merge( $sp, array( $by ) ) as $uid ) {
			if ( $uid > 0 && ! in_array( $uid, $out, true ) && ZEST_Desk::may_use( $uid ) && ZEST_Desk_Old::allowed( $uid ) && true === ZEST_Desk_Old::may_see_estimate( $uid, $fid ) ) {
				$out[] = $uid;
			}
		}
		return $out;
	}

	/**
	 * True for the one request that makes this row (not autoloaded). INSERT IGNORE: WordPress' add_option() writes with ON
	 * DUPLICATE KEY UPDATE, so two requests racing can both be told it was theirs.
	 */
	private static function once( string $name ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
	}

	/* ================================================================ act=seen */

	/** viewed (the page loaded) or engaged (scrolled), from desk-view.js. 204, whatever the store says. */
	private static function seen( array $row, string $hash, array $post ): array {
		$level = $post['level'] ?? '';
		if ( ! in_array( $level, array( 'viewed', 'engaged' ), true ) || 0 === self::page_token_ok( $row, $hash, $post ) ) {
			return self::bad_request();   // "opened" is a page load's, never a post's
		}
		ZEST_Docs_Gate::call( 'doc.seen', array( 'view_hash' => $hash, 'level' => $level ), 5 );
		self::old_opened( $row );
		return array( 'status' => 204, 'headers' => self::headers(), 'body' => '' );
	}

	/* ================================================================ an estimate that began in the billing system */

	private static function is_linked( array $row ): bool {
		return class_exists( 'ZEST_Desk_Old' ) && method_exists( 'ZEST_Desk_Old', 'is_linked_number' ) && ZEST_Desk_Old::is_linked_number( (string) ( $row['number'] ?? '' ) );
	}

	/**
	 * The billing system's estimate a linked record stands for (its id, text), from the record's own body; '' for an estimate
	 * made on the desk, or a body that cannot be read. Cheap first: only a linked number's body is opened.
	 */
	private static function old_estimate_id( array $row, ?array $body = null ): string {
		if ( ! self::is_linked( $row ) || ! method_exists( 'ZEST_Desk_Old', 'old_of_body' ) ) {
			return '';
		}
		$body = null !== $body ? $body : self::body_of( $row );
		$old  = is_array( $body ) ? ZEST_Desk_Old::old_of_body( $body ) : null;
		return is_array( $old ) && 'estimate' === (string) ( $old['kind'] ?? '' ) ? (string) ( $old['id'] ?? '' ) : '';
	}

	/**
	 * The customer opened (or viewed) our page of an estimate sent again: the time only, in the follow-up clock, so Estimates'
	 * follow-up line says "opened" for the desk's send. Never for the team's preview. Best effort.
	 */
	private static function old_opened( array $row ): void {
		try {
			$fid = self::old_estimate_id( $row );
			if ( '' !== $fid && class_exists( 'ZEST_Follow_Clock' ) && method_exists( 'ZEST_Follow_Clock', 'desk_mark' ) ) {
				ZEST_Follow_Clock::desk_mark( $fid, 'opened', gmdate( 'Y-m-d H:i:s' ) );
			}
		} catch ( \Throwable $e ) {
			self::log( 'the opening of ' . self::number_of( $row ) . ' was not recorded for the follow-up line (' . get_class( $e ) . ').' );
		}
	}

	/**
	 * The first approval of an estimate sent again schedules one background job, in 30 seconds, that stamps Estimates' own row
	 * accepted (ZEST_Desk_Catchup::old_accept()), so its follow-up list and the Projects see it as any accepted estimate. Never
	 * anything of Estimates' in the customer's own request.
	 */
	private static function old_accept_soon( string $fid ): void {
		$args = array( $fid, 0 );
		if ( '' !== $fid && ! wp_next_scheduled( 'zest_desk_old_accept', $args ) ) {
			wp_schedule_single_event( time() + 30, 'zest_desk_old_accept', $args );
		}
	}
}
