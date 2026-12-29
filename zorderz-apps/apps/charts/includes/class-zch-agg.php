<?php
/**
 * The ONE door from Charts to an account in Privacy View: totals, and nothing row-level. No name, no address, no invoice,
 * no list of records, and no figure about fewer than five customers.
 *
 * WHO. An account in Privacy View whose level there is "aggregate", while the switch "Privacy View account: totals" is on
 * in Charts → Settings (off until an administrator turns it on), whose role and per-person Charts settings allow Charts
 * at all, and whose session has passed its passkey (ZDZ_Passkey::charts_2fa()). Nobody else: an owner who sends one of
 * these requests is refused too, having Charts itself. Every other Charts door is closed to such an account, whatever its
 * role (ZCH_Access::resolve()).
 *
 * FOUR admin-ajax requests (FIELDS), by POST, each with exactly its own fields:
 *   zch_pv_health   is the level open here, and what the hub last said of it
 *   zch_pv_vocab    the closed lists a spec may use (measures, groupings, towns, ZIP codes, products, tags, years)
 *   zch_pv_ask      "question": one question in words, read by the hub's rules (no model)
 *   zch_pv_run      "spec": one spec as JSON, rebuilt from the list of what is allowed before anything is sent
 *
 * THREE LOCKS. (1) Privacy View's gate lets only these four by, and only while pv_open() says exactly true. (2) Here: the
 * account, the switch, the level, the passkey, the nonce, POST, the exact fields, the spec's allow-list and a rate limit;
 * a refusal is written to the audit table and the hub is not asked. (3) The hub: the sealed block is agg_only, with four
 * ops, totals only, and the same small-group rule. What goes out and what comes back is rebuilt in ZCH_Agg_Shape.
 *
 * EVERY REFUSAL SAYS THE SAME SENTENCE, with two exceptions that tell nothing of the records: a page that is out of date,
 * and too many requests a minute. The reason goes to the audit line as a short code. A hub that does not answer reads as
 * Charts' own "Charts hub unavailable", which is not a refusal.
 *
 * THE AUDIT LINE is who, when, the op, ok, a code, the number of rows and the time, with the question as asked, the spec as
 * rebuilt (or, refused, as it came, cut short) or the names of fields that had no business there: never a result, and of
 * a failed hub call its short code, never its words.
 *
 * THE CHAT asks through ask( $uid, $question, 'chat' ), inside the request that sent the message: the same checks, the same
 * body and one budget with the card.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_Agg extends ZCH_Agg_Shape {

	/** The four requests, each with the fields it may carry besides "action" and "nonce". Privacy View's gate reads this list. */
	const FIELDS = array(
		'zch_pv_health' => array(),
		'zch_pv_vocab'  => array(),
		'zch_pv_ask'    => array( 'question' ),
		'zch_pv_run'    => array( 'spec' ),
	);
	const NONCE       = 'zch_pv';
	const CALLER      = 'app:zch-agg';
	const LEVEL       = 'aggregate';               // ZDZ_Privacy_View::LEVEL_AGG.
	const CHAT_ACTION = 'zana_send_message';       // the one request inside which the assistant may ask.

	/** The replies are written with "/" and letters beyond ASCII as they are: Privacy View looks for a label as it is written. */
	const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	const NOT_HERE = 'Not available in Privacy View.';
	const BUSY     = 'Too many requests. Wait a minute and try again.';
	const FAILED   = 'Charts could not answer that. Try again.';
	const STALE    = 'The page is out of date. Reload it.';

	const MAX_QUESTION    = 300;       // characters (the hub's own limit).
	const MAX_SPEC        = 4096;      // bytes of JSON.
	const READY_FOR       = 3600;      // "the level is on at the hub" is kept an hour.
	const OFF_FOR         = 600;       // a hub that does not know the level, or has it off: asked again after 10 minutes.
	const SKIP_AFTER_FAIL = 120;       // a hub that did not answer is left alone for 2 minutes.
	const HEALTH_WAIT     = 4;
	const OP_WAIT         = 20;
	const LISTS_WAIT      = 5;         // the lists read after an answer, in the same request.
	const SLOW_MS         = 10000;     // ... and not at all after an answer this slow.
	const VOCAB_FOR       = 3600;
	const LINES_A_MINUTE  = 40;        // audit lines that are not hub calls, for one person in one minute.

	/** The platform's two classes and WordPress's check of a nonce, by name, so the tests can stand in for them. */
	private static $privacy = 'ZDZ_Privacy_View';
	private static $passkey = 'ZDZ_Passkey';
	private static $nonce   = 'wp_verify_nonce';
	/** The tests' own end of a request: called with ( status, body ) instead of answering the browser. */
	private static $end     = null;
	/** What this request answered: keep_labels() gives Privacy View this reply's labels only. */
	private static $body    = null;

	public static function boot(): void {
		add_action( 'wp_ajax_zch_pv_health', array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_zch_pv_vocab', array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_zch_pv_ask', array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_zch_pv_run', array( __CLASS__, 'handle' ) );
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_guard' ), 0, 3 );
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'allowed_apps' ), 10, 2 );
		add_filter( 'zdz_privacy_view_app_only', array( __CLASS__, 'app_only' ) );
		add_filter( 'zdz_privacy_view_own_names', array( __CLASS__, 'keep_labels' ) );
	}

	/* ── who ────────────────────────────────────────────────────────────── */

	private static function me(): int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	/** Is $uid (the person signed in by default) an account in Privacy View? Fails closed. */
	public static function is_account( $uid = null ): bool {
		return ZCH_Access::privacy_view( null === $uid ? self::me() : (int) $uid );
	}

	/** Has an administrator opened this door (Charts → Settings, "Privacy View account: totals")? */
	public static function switched_on(): bool {
		return ! empty( ZCH_Store::settings()['pv_totals'] );
	}

	/**
	 * Why this door is closed to $uid: '' (it is open), or one word.
	 *   account   not an account in Privacy View (everyone else has Charts itself)
	 *   switch    no administrator has opened it
	 *   level     the account's level in Privacy View is not "aggregate", or the platform cannot say
	 *   access    its role or its own Charts settings do not allow Charts at all (or it is the shared device)
	 *   passkey   the platform's passkey check is not there, or says no
	 */
	public static function why_closed( $uid ): string {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! self::is_account( $uid ) ) {
			return 'account';
		}
		if ( ! self::switched_on() ) {
			return 'switch';
		}
		try {
			if ( ! method_exists( self::$privacy, 'level' ) || self::LEVEL !== call_user_func( array( self::$privacy, 'level' ), $uid ) ) {
				return 'level';
			}
		} catch ( \Throwable $e ) {
			return 'level';
		}
		if ( 'allow' !== self::role( $uid, 'charts_access' ) ) {
			return 'access';
		}
		return self::passkey_passed( $uid ) ? '' : 'passkey';
	}

	/**
	 * Has this session of the account passed its passkey? Charts' own second-factor filters say yes when nothing answers
	 * them, so the platform's check must be there and hooked; and it is asked directly as well, because a filter gives what
	 * its LAST callback says, and one added after the platform's could say yes where that said no. Only exactly true is yes.
	 */
	private static function passkey_passed( int $uid ): bool {
		try {
			$check = array( self::$passkey, 'charts_2fa' );
			return method_exists( self::$passkey, 'charts_2fa' ) && function_exists( 'has_filter' ) && false !== has_filter( 'zdz_charts_user_has_2fa', $check )
				&& true === call_user_func( $check, true, $uid )
				&& true === apply_filters( 'zch_user_has_2fa', true, $uid ) && true === apply_filters( 'zdz_charts_user_has_2fa', true, $uid );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * For Privacy View's gate: may this account use the four requests and see the tile now? Everything why_closed() asks, and
	 * a hub that last said this level is on. Only ever for the person signed in: asked about somebody else's account (an
	 * administrator's page that lists a person's apps) the answer is no, and the hub is not asked on that page.
	 */
	public static function pv_open( $uid = null ): bool {
		$uid = null === $uid ? self::me() : (int) $uid;
		try {
			return '' === self::closed( $uid ) && 'on' === self::hub_state();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** why_closed(), for the person signed in and nobody else: the passkey that passed was this session's. */
	private static function closed( int $uid ): string {
		return self::me() === $uid ? self::why_closed( $uid ) : 'account';
	}

	/** One Charts setting of the account's role and profile, Privacy View aside ('allow' or 'deny'). */
	private static function role( int $uid, string $key ): string {
		return ZCH_Access::by_role( $uid )[ $key ] ?? 'deny';
	}

	/**
	 * Dollars at this level are the whole company's, so they need both rights: dollars at all, and whole-company figures. A
	 * salesperson's role has the first for their own jobs only, and gets counts here as everywhere else.
	 */
	private static function money( int $uid ): bool {
		return 'allow' === self::role( $uid, 'charts_money' ) && 'allow' === self::role( $uid, 'charts_company' );
	}

	private static function may_ask( int $uid ): bool {
		return 'allow' === self::role( $uid, 'charts_ask' );
	}

	/** The sealed block: totals only. Its scope is empty, so a hub that does not know this level gives it health and nothing else. */
	public static function block( $uid, $health_only = false ): array {
		$uid = (int) $uid;
		$ops = $health_only ? array() : array_merge( array( 'vocab' ), self::may_ask( $uid ) ? array( 'ask' ) : array(), array( 'run_v2' ) );
		return array( 'money' => ! $health_only && self::money( $uid ) ) + ZCH_Door::block( self::CALLER, 'agg_only', $ops );
	}

	/* ── what the hub says of this level ────────────────────────────────── */

	/** Did the hub fail to answer a moment ago? Then nothing waits for it again yet. */
	private static function asleep(): bool {
		return ZCH_Door::resting( 'zch_agg_fail', self::SKIP_AFTER_FAIL );
	}

	/**
	 * What the hub last said of this level: 'on'; 'off' (it does not know the level, or has it switched off); 'unknown' (it
	 * has never answered, or none is connected here). A hub that is asleep changes nothing: what it last said stands, and
	 * the next request says that it did not answer.
	 */
	public static function hub_state(): string {
		if ( ZCH_Door::resting( 'zch_agg_on', self::READY_FOR ) ) {
			return 'on';
		}
		if ( ZCH_Door::resting( 'zch_agg_off', self::OFF_FOR ) ) {
			return 'off';
		}
		$last = ZCH_Door::resting( 'zch_agg_on', PHP_INT_MAX ) ? 'on' : 'unknown';          // what it said more than an hour ago.
		if ( self::asleep() ) {
			return $last;
		}
		$client = ZCH_Door::client();
		if ( ! $client ) {
			return 'unknown';
		}
		$uid  = self::me();
		$says = ZCH_Door::feature( $client->call( 'health', array( 'access' => self::block( $uid, true ) ), 'wp_' . $uid, wp_date( 'Y-m-d' ), self::HEALTH_WAIT ), 'agg' );
		if ( 'on' === $says ) {
			ZCH_Door::rest( 'zch_agg_on' );
			ZCH_Door::wake( 'zch_agg_off' );
			ZCH_Door::wake( 'zch_agg_fail' );
			return 'on';
		}
		if ( 'old' === $says ) {
			self::hub_says_off();
			return 'off';
		}
		if ( 'asleep' === $says ) {
			ZCH_Door::rest( 'zch_agg_fail' );
		}
		return $last;
	}

	private static function hub_says_off(): void {
		ZCH_Door::rest( 'zch_agg_off' );
		ZCH_Door::wake( 'zch_agg_on' );
	}

	/* ── the lock around everything else of Charts' ─────────────────────── */

	/** This request's admin-ajax action, in lower case; '' when it is not such a request. */
	private static function request_action(): string {
		$ajax = function_exists( 'wp_doing_ajax' ) ? wp_doing_ajax() : ( defined( 'DOING_AJAX' ) && DOING_AJAX );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with fixed names as it came; never kept, shown or sent on.
		return $ajax && isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? strtolower( $_REQUEST['action'] ) : '';
	}

	/** One of the four? */
	private static function is_own( string $action ): bool {
		return isset( self::FIELDS[ $action ] );
	}

	/**
	 * admin_init, first of all. For an account in Privacy View every other admin-ajax request of Charts' is refused, and so
	 * are its wp-admin pages and forms. Privacy View's own gate stands in front of this one and refuses them first.
	 */
	public static function guard(): void {
		if ( ! self::is_account() ) {
			return;
		}
		$ajax = self::request_action();
		if ( '' !== $ajax ) {
			if ( 0 === strpos( $ajax, 'zch_' ) && ! self::is_own( $ajax ) ) {
				self::send( 403, array( 'code' => 'privacy_view', 'message' => self::NOT_HERE ) );
			}
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to refuse the request; nothing is done with what it holds.
		foreach ( array( $_REQUEST, $_GET, $_POST ) as $in ) {
			$page = isset( $in['page'] ) && is_string( $in['page'] ) ? $in['page'] : '';
			$page = '' !== $page && function_exists( 'plugin_basename' ) ? (string) plugin_basename( $page ) : $page;      // as admin.php reads it.
			$act  = isset( $in['action'] ) && is_string( $in['action'] ) ? trim( strtolower( $in['action'] ) ) : '';
			if ( 0 === strpos( trim( strtolower( $page ), "/\\. \t\n\r\0\x0B" ), ZCH_SLUG ) || 0 === strpos( $act, 'zch_' ) ) {
				self::shut();
				return;
			}
		}
	}

	private static function shut(): void {
		if ( self::$end ) {
			call_user_func( self::$end, 403, self::NOT_HERE );
			return;
		}
		wp_die( esc_html( self::NOT_HERE ), '', array( 'response' => 403 ) );
	}

	/** rest_pre_dispatch: every Charts route is refused to an account in Privacy View, in any case (as WordPress matches one). */
	public static function rest_guard( $result, $server = null, $request = null ) {
		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? strtolower( trim( (string) $request->get_route(), '/' ) ) . '/' : '';
		if ( 0 === strpos( $route, strtolower( trim( ZDZ_REST_NS . ZCH_REST_BASE, '/' ) ) . '/' ) && self::is_account() ) {
			return new WP_Error( 'privacy_view', self::NOT_HERE, array( 'status' => 403 ) );
		}
		return $result;
	}

	/** zdz_privacy_view_allowed_apps: Charts' tile, only while this door is open to the account signed in. */
	public static function allowed_apps( $apps, $uid = null ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( ! in_array( ZCH_APP_ID, $apps, true ) && self::pv_open( $uid ) ) {
			$apps[] = ZCH_APP_ID;
		}
		return $apps;
	}

	/** zdz_privacy_view_app_only: having the tile never opens Charts' registry verbs to the account. */
	public static function app_only( $apps ) {
		$apps   = is_array( $apps ) ? $apps : array();
		$apps[] = ZCH_APP_ID;
		return $apps;
	}

	/* ── the four requests ──────────────────────────────────────────────── */

	public static function handle(): void {
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, max-age=0' );
		}
		self::$body = null;
		try {
			list( $status, $body ) = self::serve( self::request_action(), self::me() );
		} catch ( \Throwable $e ) {
			list( $status, $body ) = array( 500, array( 'code' => 'failed', 'message' => self::FAILED ) );
		}
		self::send( $status, $body );
	}

	/** One request, judged and answered: [ HTTP status, body ]. */
	public static function serve( $action, $uid ): array {
		$action = (string) $action;
		$uid    = (int) $uid;
		if ( ! self::is_own( $action ) ) {
			return self::refuse( 'agg', 'action' );
		}
		$op  = 'agg_' . substr( $action, strlen( 'zch_pv_' ) );
		$why = self::why_closed( $uid );
		if ( '' !== $why ) {
			return self::refuse( $op, $why );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the nonce itself: checked on the next line, and used for nothing else.
		$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? $_POST['nonce'] : '';
		if ( ! call_user_func( self::$nonce, $nonce, self::NONCE ) ) {
			return self::refuse( $op, 'nonce', null, self::STALE );
		}
		// By POST, nothing after the "?" at all, no file, and exactly "action", "nonce" and this request's own fields.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce passed above; only the names of the fields are read here.
		$extra = array_diff( array_map( 'strval', array_merge( array_keys( $_GET ), array_keys( $_POST ) ) ), array( 'action', 'nonce' ), self::FIELDS[ $action ] );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with one word on the line below.
		$verb = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce passed above; anything here at all is a refusal.
		if ( 'POST' !== $verb || $extra || $_GET || $_FILES || ! empty( $_SERVER['QUERY_STRING'] ) ) {
			return self::refuse( $op, 'field', self::names( $extra ) );
		}
		$in = array();
		foreach ( self::FIELDS[ $action ] as $f ) {
			// One text each, never a list.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce passed above.
			if ( ! isset( $_POST[ $f ] ) || ! is_string( $_POST[ $f ] ) ) {
				return self::refuse( $op, 'field', self::names( array( $f ) ) );
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce passed above; ask() and run() hold each text to a closed form.
			$in[ $f ] = wp_unslash( $_POST[ $f ] );
		}
		switch ( $action ) {
			case 'zch_pv_health':
				return self::health( $uid );
			case 'zch_pv_vocab':
				return self::vocab( $uid );
			case 'zch_pv_ask':
				return self::ask( $uid, $in['question'], 'page' );
			default:
				return self::run( $uid, $in['spec'] );
		}
	}

	/** A refusal at this lock: written to the audit table, and the hub is not asked. */
	private static function refuse( string $op, string $code, ?string $asked = null, string $message = self::REFUSAL ): array {
		self::note( $op, false, 'refused_' . $code, $asked );
		return array( 403, array( 'code' => $code, 'message' => $message ) );
	}

	/** Is the level open here, and what did the hub last say? Nothing of the records. */
	public static function health( $uid ): array {
		$uid = (int) $uid;
		$why = self::closed( $uid );
		if ( '' !== $why ) {
			return self::refuse( 'agg_health', $why );
		}
		$state = self::hub_state();
		self::note( 'agg_health', 'on' === $state, 'on' === $state ? null : self::state_code( $state ) );
		$body = 'on' === $state ? array( 'status' => 'ok', 'message' => '' ) : self::not_open( $state );
		return array( 200, $body + array( 'ask' => self::may_ask( $uid ), 'money' => self::money( $uid ) ) );
	}

	private static function state_code( string $state ): string {
		return 'off' === $state ? 'hub_old_or_off' : 'hub_unavailable';
	}

	/** What a request reads when the hub has the level off, or does not answer. */
	private static function not_open( string $state ): array {
		return 'off' === $state ? self::not_available() : self::unavailable();
	}

	private static function unavailable(): array {
		return array( 'status' => 'unavailable', 'message' => (string) ( ZCH_Hub_Client::unavailable()['error']['message'] ?? '' ) );
	}

	/** The closed lists, kept an hour for each shape of access. */
	public static function vocab( $uid ): array {
		$uid = (int) $uid;
		$why = self::closed( $uid );
		if ( '' !== $why ) {
			return self::refuse( 'agg_vocab', $why );
		}
		$kept = self::lists( $uid );
		if ( null !== $kept ) {
			// The kept copy is served under the same conditions as a fresh one: the requests a minute, a hub that says the
			// level is on, and a line in the audit table.
			$no = self::before( $uid, 'agg_vocab', null );
			if ( null !== $no ) {
				return $no;
			}
			self::note( 'agg_vocab', true, 'kept' );
			return array( 200, $kept );
		}
		$d = null;
		$r = self::hub( $uid, 'vocab', array(), null, 'agg_vocab', $d );
		if ( null === $d ) {
			return $r;
		}
		$v = self::shape_vocab( $d, self::money( $uid ), self::may_ask( $uid ) );
		if ( null === $v ) {
			if ( 'not_available' === ( $d['status'] ?? '' ) ) {
				self::hub_says_off();       // it refuses its lists only while the level is off there: the door closes now.
			}
			return array( 200, self::not_available() );
		}
		set_transient( self::vocab_key( $uid ), $v, self::VOCAB_FOR );
		return array( 200, $v );
	}

	private static function vocab_key( int $uid ): string {
		return 'zch_agg_vocab_' . md5( (string) wp_json_encode( array( self::money( $uid ), self::may_ask( $uid ), defined( 'ZCH_VERSION' ) ? ZCH_VERSION : '' ) ) );
	}

	/** The kept copy of the lists for this shape of access, or null. Never asks the hub. */
	private static function lists( int $uid ): ?array {
		$kept = get_transient( self::vocab_key( $uid ) );
		return is_array( $kept ) && isset( $kept['measures'] ) ? $kept : null;
	}

	/**
	 * One question in words. $via says who is asking, and each may ask only from inside its own request: 'page', the card
	 * (zch_pv_ask), or 'chat', the assistant answering the message this very request sent (CHAT_ACTION). Anything else is
	 * refused before anyone is looked at: a caller that does not say which it is gets nothing.
	 *
	 * The chat needs two things more. The request must carry a sign-in cookie of the account's own: with none (a worker, a
	 * scheduled job, a command line that set the current user) the passkey check can only say that SOME session of the
	 * account passed, which is not this one. And the account's chat must be switched to totals on Zorderz → Privacy View.
	 */
	public static function ask( $uid, $question, $via = null ): array {
		$uid = (int) $uid;
		if ( ! in_array( $via, array( 'page', 'chat' ), true ) ) {
			return self::refuse( 'agg_ask', 'via' );
		}
		$chat = 'chat' === $via;
		$op   = $chat ? 'agg_chat_ask' : 'agg_ask';
		if ( ( $chat ? self::CHAT_ACTION : 'zch_pv_ask' ) !== self::request_action() ) {
			return self::refuse( $op, 'via' );
		}
		$why = self::closed( $uid );
		if ( '' !== $why ) {
			return self::refuse( $op, $why );
		}
		if ( $chat && ! self::own_cookie( $uid ) ) {
			return self::refuse( $op, 'passkey' );
		}
		if ( $chat && ! self::chat_on( $uid ) ) {
			return self::refuse( $op, 'chat' );
		}
		// A question is plain English: the letters, digits and marks of a keyboard, and the quotes, dashes and dots a phone puts
		// in their place. The hub's rules read nothing else, and a letter of another alphabet or an invisible character would
		// go to the hub and the audit line as typed.
		$q = is_string( $question ) && mb_check_encoding( $question, 'UTF-8' ) ? trim( (string) preg_replace( '/\s+/u', ' ', $question ) ) : '';
		if ( '' === $q || mb_strlen( $q, 'UTF-8' ) > self::MAX_QUESTION || 1 !== preg_match( '/^[\x20-\x7E\x{00A0}\x{2018}\x{2019}\x{201C}\x{201D}\x{2013}\x{2014}\x{2026}]+$/Du', $q ) ) {
			return self::refuse( $op, 'question' );
		}
		if ( ! self::may_ask( $uid ) ) {
			return self::refuse( $op, 'ask', $q );
		}
		return self::hub( $uid, 'ask', array( 'question' => $q ), $q, $op );
	}

	private static function own_cookie( int $uid ): bool {
		try {
			$tokens = method_exists( self::$passkey, 'request_tokens' ) ? call_user_func( array( self::$passkey, 'request_tokens' ), $uid ) : null;
			return is_array( $tokens ) && array() !== $tokens;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function chat_on( int $uid ): bool {
		try {
			return method_exists( self::$privacy, 'chat_aggregate' ) && true === call_user_func( array( self::$privacy, 'chat_aggregate' ), $uid );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** One spec, as JSON text or an array. */
	public static function run( $uid, $spec ): array {
		$uid = (int) $uid;
		$why = self::closed( $uid );
		if ( '' !== $why ) {
			return self::refuse( 'agg_run', $why );
		}
		$came  = is_string( $spec ) ? $spec : (string) wp_json_encode( $spec );
		$clean = self::clean_spec( is_string( $spec ) && strlen( $spec ) <= self::MAX_SPEC ? json_decode( $spec, true, 6 ) : $spec, self::money( $uid ) );
		if ( null === $clean ) {
			return self::refuse( 'agg_run', 'spec', $came );      // as it came, cut short: what was tried is worth a line.
		}
		return self::hub( $uid, 'run_v2', array( 'spec' => $clean ), (string) wp_json_encode( $clean ), 'agg_run' );
	}

	/* ── the hub ────────────────────────────────────────────────────────── */

	/**
	 * What stands between a request and an answer of the hub's (a fresh one or the kept lists): the account's requests a
	 * minute, a hub connected here that answered lately, and one that says the level is on. Null: go on. Otherwise the
	 * answer, with its audit line written.
	 */
	private static function before( int $uid, string $op, ?string $asked ): ?array {
		if ( ! ZCH_Store::rate_ok( $uid ) ) {
			self::note( $op, false, 'refused_rate', $asked );
			return array( 429, array( 'code' => 'rate', 'message' => self::BUSY ) );
		}
		$state = ! ZCH_Door::client() || self::asleep() ? 'unknown' : self::hub_state();
		// Asked again: when the health check hub_state() made just now got no answer, "on" is what the hub said an hour ago,
		// and neither a wait nor the kept lists stand on that.
		if ( 'on' === $state && ! self::asleep() ) {
			return null;
		}
		self::note( $op, false, self::state_code( $state ), $asked );
		return array( 200, self::not_open( $state ) );
	}

	/** One call to the hub under this level's block, audited: [ HTTP status, body ]. $data: what the hub answered, for the lists. */
	private static function hub( int $uid, string $op, array $body, ?string $asked, string $audit_op, ?array &$data = null ): array {
		$no = self::before( $uid, $audit_op, $asked );
		if ( null !== $no ) {
			return $no;
		}
		$client         = ZCH_Door::client();
		$body['access'] = self::block( $uid );
		$reply          = $client->call( $op, $body, 'wp_' . $uid, wp_date( 'Y-m-d' ), self::OP_WAIT );
		if ( empty( $reply['ok'] ) ) {
			$code = self::code_of( $reply );
			ZCH_Store::audit( $audit_op, false, $code, null, $client->last_ms, $asked, self::CALLER );
			if ( 'hub_unavailable' === $code ) {
				ZCH_Door::rest( 'zch_agg_fail' );
				return array( 200, self::unavailable() );
			}
			if ( 'rate_limited' === $code ) {
				return array( 429, array( 'code' => 'rate', 'message' => self::BUSY ) );
			}
			if ( in_array( $code, array( 'forbidden', 'bad_request' ), true ) ) {
				ZCH_Door::wake( 'zch_agg_on' );      // this is not the hub that said "on": it is asked again first.
			}
			return array( 200, in_array( $code, array( 'forbidden', 'bad_request', 'not_configured' ), true ) ? self::not_available() : array( 'status' => 'error', 'message' => self::FAILED ) );
		}
		$d = is_array( $reply['data'] ?? null ) ? $reply['data'] : null;
		if ( 'vocab' === $op ) {
			ZCH_Store::audit( $audit_op, true, null, null, $client->last_ms, null, self::CALLER );
			$data = $d;
			return array( 200, self::not_available() );
		}
		$shaped = self::shape( $d, self::money( $uid ) );
		ZCH_Store::audit( $audit_op, true, 'ok' === $shaped['status'] ? null : $shaped['status'], isset( $shaped['rows'] ) ? count( $shaped['rows'] ) : null, $client->last_ms, $asked, self::CALLER );
		if ( in_array( $shaped['status'], array( 'ok', 'small' ), true ) && null === self::lists( $uid ) && (int) $client->last_ms < self::SLOW_MS ) {
			// The lists are not kept (an hour passed, or the first request was a question): read now, so Privacy View is given
			// the business's labels for this reply too. keep_labels() never asks the hub itself.
			$v = $client->call( 'vocab', array( 'access' => self::block( $uid ) ), 'wp_' . $uid, wp_date( 'Y-m-d' ), self::LISTS_WAIT );
			ZCH_Store::audit( 'agg_vocab', ! empty( $v['ok'] ), self::code_of( $v ), null, $client->last_ms, null, self::CALLER );
			$lists = ! empty( $v['ok'] ) ? self::shape_vocab( $v['data'] ?? null, self::money( $uid ), self::may_ask( $uid ) ) : null;
			if ( null !== $lists ) {
				set_transient( self::vocab_key( $uid ), $lists, self::VOCAB_FOR );
			}
		}
		return array( 200, $shaped );
	}

	/* ── the audit line ─────────────────────────────────────────────────── */

	/** The hub's error as one of its short codes, or "hub_error": the column holds a code, never the hub's words. */
	private static function code_of( $reply ): ?string {
		if ( ! empty( $reply['ok'] ) ) {
			return null;
		}
		$c = is_array( $reply ) && is_array( $reply['error'] ?? null ) ? ( $reply['error']['code'] ?? null ) : null;
		return is_string( $c ) && 1 === preg_match( '/^[a-z0-9_]{1,30}$/D', $c ) ? $c : 'hub_error';
	}

	/**
	 * A line that is not a hub call: a refusal, a health request, the kept lists, a request over the rate. Up to LINES_A_MINUTE
	 * a minute for one person, refusals counted apart from the rest, since anybody signed in can send these requests and each
	 * line is a row. Past that the request is answered or refused all the same and not written down; the first line past the
	 * count says "capped", so the table shows that lines were left out.
	 */
	private static function note( string $op, bool $ok, ?string $code, ?string $asked = null ): void {
		$key = 'zch_agg_ln_' . ( $ok ? 'ok' : 'no' ) . '_' . self::me() . '_' . gmdate( 'YmdHi' );
		$n   = (int) get_transient( $key );
		if ( $n > self::LINES_A_MINUTE ) {
			return;
		}
		set_transient( $key, $n + 1, 90 );
		if ( self::LINES_A_MINUTE === $n ) {
			ZCH_Store::audit( 'agg', false, $ok ? 'capped' : 'capped_refusals', null, null, null, self::CALLER );
			return;
		}
		ZCH_Store::audit( $op, $ok, $code, null, null, null === $asked ? null : self::plain( $asked ), self::CALLER );
	}

	/** What was asked, as an audit line holds it: one line, nothing unseen, at most 500 characters. */
	private static function plain( string $v ): string {
		$v = mb_check_encoding( $v, 'UTF-8' ) ? $v : (string) preg_replace( '/[^\x20-\x7E]+/', '?', $v );
		return mb_substr( trim( (string) preg_replace( '/[' . self::UNSEEN . ']+/u', ' ', $v ) ), 0, 500, 'UTF-8' );
	}

	/** The names, never the values, of fields that had no business in a request. */
	private static function names( array $names ): ?string {
		$out = array();
		foreach ( array_slice( $names, 0, 8 ) as $n ) {
			$out[] = substr( (string) preg_replace( '/[^A-Za-z0-9_\-\[\]]+/', '?', (string) $n ), 0, 40 );
		}
		return $out ? 'fields: ' . implode( ', ', $out ) : null;
	}

	/* ── the business's own labels, for Privacy View ────────────────────── */

	/** What Privacy View need not hide in one reply: this reply's own labels, and Charts' own fixed sentences. */
	public static function reply_labels( $body, $lists, array $fixed = array() ): array {
		$fixed = array_merge( $fixed, array( self::REFUSAL, self::NOT_HERE, self::TOO_BIG, self::BUSY, self::FAILED, self::STALE, self::unavailable()['message'] ) );
		return parent::reply_labels( $body, $lists, $fixed );
	}

	/**
	 * zdz_privacy_view_own_names: for a reply to one of the four requests, to an account this door is open to, the labels
	 * THAT reply holds (from the kept copy of the lists). For any other request, or before anything was answered: nothing.
	 */
	public static function keep_labels( $names ) {
		$names = is_array( $names ) ? $names : array();
		try {
			if ( ! is_array( self::$body ) || ! self::is_own( self::request_action() ) || '' !== self::why_closed( self::me() ) ) {
				return $names;
			}
			return array_merge( $names, self::reply_labels( self::$body, self::lists( self::me() ) ) );
		} catch ( \Throwable $e ) {
			return $names;
		}
	}

	/* ── the page ───────────────────────────────────────────────────────── */

	/** The account's Charts card: a small script of its own (never charts.js), the address and a nonce. */
	public static function enqueue(): void {
		wp_enqueue_script( 'zch-agg', ZCH_URL . 'assets/charts-agg.js', array(), zch_asset_ver( 'assets/charts-agg.js' ), true );
		wp_enqueue_style( 'zch-agg', ZCH_URL . 'assets/charts-agg.css', array(), zch_asset_ver( 'assets/charts-agg.css' ) );
		wp_localize_script(
			'zch-agg',
			'zchAgg',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
			)
		);
	}

	/** The card's skeleton, at its first size. The script draws the rest. */
	public static function widget_html(): string {
		return '<div class="zcha" data-zch-agg="1"><div class="zcha-skel" aria-hidden="true"><i></i><i></i><i></i></div></div>';
	}

	private static function send( int $status, array $body ): void {
		$ok         = $status >= 200 && $status < 300;
		self::$body = $body;                       // keep_labels() reads what this request answered.
		if ( self::$end ) {
			call_user_func( self::$end, $status, $body );
			return;
		}
		wp_send_json( array( 'success' => $ok, 'data' => $body ), $status, self::JSON_FLAGS );
	}
}

if ( function_exists( 'add_action' ) && function_exists( 'add_filter' ) ) {
	ZCH_Agg::boot();
}
