<?php
/**
 * ZANA_Feed_Link: the sign-in to the two outside sources of figures: what advertising costs ("Advertising", a Google Ads
 * account) and who visits the website ("Website traffic", a Google Analytics property).
 *
 * Both are off until an administrator types their keys on Zorderz → Credentials and presses Connect there. Each is its own
 * entry on that page; website traffic may leave its own OAuth client blank and use the advertising one's, for a business that
 * keeps both in one Google Cloud project.
 *
 * The site only ever reads. What it keeps of a sign-in is the refresh token, sealed; the access token for its hour, sealed
 * too. The sign-in state is signed, belongs to one person and one source, lives ten minutes, and works once. On a copy of the
 * live site nothing here calls out. No key, token, or code is printed, logged, or exported.
 *
 * What is read, and when, is ZANA_Feeds'.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZANA_Feed_Link {

	const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
	const CALLBACK   = 'zana-feed-callback';
	const STATUS_OPT = 'zana_feed_status';       // feed => { state, at, why }
	const STATE_TTL  = 600;
	const TOKEN_MAX  = 4096;

	/** feed => its entry on the Credentials page. */
	const FEEDS = array( 'ads' => 'advertising', 'web' => 'website_traffic' );

	/** feed => what its sign-in may do: read, and nothing else. */
	const SCOPES = array( 'ads' => 'https://www.googleapis.com/auth/adwords', 'web' => 'https://www.googleapis.com/auth/analytics.readonly' );

	/** feed => the row its sign-in is kept in, sealed. */
	const TOKENS = array( 'ads' => 'zana_ads_token', 'web' => 'zana_web_token' );

	/** Tests: the time now, and callable( method, url, args ): [ HTTP status (0: no answer), body ] in place of the network. */
	public static $now       = null;
	public static $transport = null;

	public static function boot(): void {
		add_filter( 'zdz_core_credentials_services', array( __CLASS__, 'add_services' ) );
		add_action( 'zdz_core_credentials_service_after', array( __CLASS__, 'render_for_service' ), 10, 1 );
		add_action( 'admin_menu', array( __CLASS__, 'add_callback_page' ), 30 );
		add_action( 'admin_init', array( __CLASS__, 'handle_callback' ) );
		foreach ( array( 'connect', 'disconnect', 'read' ) as $a ) {
			add_action( 'admin_post_zana_feed_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
		add_filter( 'zdz_salt_watch_breaks', array( __CLASS__, 'salt_breaks' ), 10, 2 );
		add_filter( 'zdz_export_secret_option_names', array( __CLASS__, 'export_secret_names' ) );
	}

	private static function now(): int {
		return null === self::$now ? time() : (int) self::$now;
	}

	private static function log( string $msg ): void {
		error_log( 'Zorderz Analytics: ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- for whoever looks after the site; never a key, a token, or a code
	}

	/* ─────────────────────────── the two entries ─────────────────────────── */

	/** Ten digits, with or without dashes. */
	public static function valid_account( string $v ): bool {
		return 1 === preg_match( '/^\d{3}-?\d{3}-?\d{4}$/', trim( $v ) );
	}

	public static function valid_property( string $v ): bool {
		return 1 === preg_match( '/^\d{4,15}$/', trim( $v ) );
	}

	/** "v26": which edition of the advertising interface is asked. */
	public static function valid_version( string $v ): bool {
		return 1 === preg_match( '/^v\d{1,3}$/', trim( $v ) );
	}

	public static function services(): array {
		$P    = ZDZ_Core_Crypto::PLAIN;
		$F    = ZDZ_Core_Crypto::FIXED;
		$who  = __( 'Chat (server only)', 'zorderz' );
		$defs = array(
			'advertising'     => array(
				'label'    => __( 'Advertising (Google Ads)', 'zorderz' ),
				'note'     => __( 'What advertising costs and brings, read once a night, for the chat\'s answers. Off until these are set and the account is connected. It needs an OAuth client (type: Web application) of the business\'s own Google Cloud project with the Google Ads API enabled, and the developer token of its Google Ads manager account. Type the values here yourself: never paste them into a chat or a document.', 'zorderz' ),
				'fields'   => array(
					'client_id'       => array( __( 'OAuth client ID', 'zorderz' ), false ),
					'client_secret'   => array( __( 'OAuth client secret', 'zorderz' ), true ),
					'developer_token' => array( __( 'Developer token', 'zorderz' ), true ),
					'account'         => array( __( 'Advertising account number (ten digits)', 'zorderz' ), false, 'valid' => array( __CLASS__, 'valid_account' ) ),
					'version'         => array( __( 'Version of the Google Ads API (optional)', 'zorderz' ), false, 'valid' => array( __CLASS__, 'valid_version' ) ),
				),
				'required' => array( 'client_id', 'client_secret', 'developer_token', 'account' ),
				'rows'     => array( 'client_id' => 'zana_ads_client_id', 'client_secret' => 'zana_ads_client_secret', 'developer_token' => 'zana_ads_developer_token', 'account' => 'zana_ads_account', 'version' => 'zana_ads_version' ),
			),
			'website_traffic' => array(
				'label'    => __( 'Website traffic (Google Analytics)', 'zorderz' ),
				'note'     => __( 'Who visits the website and from where, read once a night, for the chat\'s answers. Off until the property is set and connected. It needs the Google Analytics Data API enabled in the business\'s own Google Cloud project. Leave the OAuth client blank to use the one of Advertising above.', 'zorderz' ),
				'fields'   => array(
					'property'      => array( __( 'Property ID (a number)', 'zorderz' ), false, 'valid' => array( __CLASS__, 'valid_property' ) ),
					'client_id'     => array( __( 'OAuth client ID (optional)', 'zorderz' ), false ),
					'client_secret' => array( __( 'OAuth client secret (optional)', 'zorderz' ), true ),
				),
				'required' => array( 'property' ),
				'rows'     => array( 'property' => 'zana_web_property', 'client_id' => 'zana_web_client_id', 'client_secret' => 'zana_web_client_secret' ),
			),
		);
		$out  = array();
		foreach ( $defs as $svc => $d ) {
			$copies = array();
			foreach ( $d['rows'] as $field => $row ) {
				$copies[ $field ] = array( $row => array( isset( $d['fields'][ $field ]['valid'] ) ? $P : $F, $who ) );
			}
			$out[ $svc ] = array( 'kind' => 'app', 'label' => $d['label'], 'group' => 'Google', 'note' => $d['note'], 'fields' => $d['fields'], 'required' => $d['required'], 'canonical' => $d['rows'], 'create_copies' => false, 'copies' => $copies );
		}
		return $out;
	}

	/** zdz_core_credentials_services: adds the two entries; never replaces one already there. */
	public static function add_services( $services ) {
		$services = is_array( $services ) ? $services : array();
		return class_exists( 'ZDZ_Core_Crypto' ) ? $services + self::services() : $services;
	}

	/** Google sends the browser back to a hidden page of the dashboard. */
	public static function add_callback_page(): void {
		add_submenu_page( '', __( 'Advertising and website traffic', 'zorderz' ), __( 'Advertising and website traffic', 'zorderz' ), 'manage_options', self::CALLBACK, '__return_false' );
	}

	/* ─────────────────────────── how it stands ─────────────────────────── */

	/** On a copy of the live site nothing here calls out. */
	public static function on_copy(): bool {
		return class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active();
	}

	private static function field( string $feed, string $field ): string {
		if ( ! class_exists( 'ZDZ_Core_Credentials' ) ) {
			return '';
		}
		return trim( (string) ZDZ_Core_Credentials::get( self::FEEDS[ $feed ], $field ) );
	}

	/** [ id, secret ] of a feed's OAuth client. Website traffic without one of its own uses Advertising's. */
	public static function client( string $feed ): array {
		$own = array( self::field( $feed, 'client_id' ), self::field( $feed, 'client_secret' ) );
		if ( 'web' === $feed && '' === $own[0] && '' === $own[1] ) {
			return self::client( 'ads' );
		}
		return $own;
	}

	/** The account that is read: the advertising account's ten digits, or the property's number; '' when it is not set. */
	public static function account( string $feed ): string {
		$v = self::field( $feed, 'ads' === $feed ? 'account' : 'property' );
		return 'ads' === $feed ? ( self::valid_account( $v ) ? str_replace( '-', '', $v ) : '' ) : ( self::valid_property( $v ) ? $v : '' );
	}

	public static function developer_token(): string {
		return self::field( 'ads', 'developer_token' );
	}

	/** Which edition of the advertising interface is asked: Google ends each one after about a year, so it can be typed. */
	public static function version(): string {
		$v = self::field( 'ads', 'version' );
		return self::valid_version( $v ) ? $v : ZANA_Feeds::ADS_VERSION;
	}

	/** Are the keys complete? */
	public static function has_keys( string $feed ): bool {
		list( $id, $secret ) = self::client( $feed );
		return '' !== $id && '' !== $secret && '' !== self::account( $feed ) && ( 'ads' !== $feed || '' !== self::developer_token() );
	}

	public static function is_connected( string $feed ): bool {
		return '' !== self::refresh_token( $feed );
	}

	/** May this source be read now? Keys, a sign-in, and the live site. */
	public static function ready( string $feed ): bool {
		return isset( self::FEEDS[ $feed ] ) && self::is_connected( $feed ) && self::has_keys( $feed ) && ! self::on_copy();
	}

	/** { state: '' | ok | reconnect | refused | error, at, why }. */
	public static function status( string $feed ): array {
		$all = get_option( self::STATUS_OPT, array() );
		$s   = is_array( $all ) && is_array( $all[ $feed ] ?? null ) ? $all[ $feed ] : array();
		return array( 'state' => (string) ( $s['state'] ?? '' ), 'at' => (int) ( $s['at'] ?? 0 ), 'why' => (string) ( $s['why'] ?? '' ) );
	}

	public static function set_status( string $feed, string $state, string $why = '' ): void {
		$all          = get_option( self::STATUS_OPT, array() );
		$all          = is_array( $all ) ? $all : array();
		$all[ $feed ] = array( 'state' => $state, 'at' => self::now(), 'why' => substr( sanitize_key( $why ), 0, 60 ) );
		update_option( self::STATUS_OPT, $all, false );
	}

	/* ─────────────────────────── sealed tokens ─────────────────────────── */

	/** $plain sealed, or '' when it cannot be (then nothing is kept). */
	private static function seal( string $plain ): string {
		$s = '' !== $plain && class_exists( 'ZDZ_Core_Crypto' ) ? ZDZ_Core_Crypto::encode( $plain, ZDZ_Core_Crypto::FIXED ) : '';
		return '' !== $s && $s !== $plain && ZDZ_Core_Crypto::FIXED === ZDZ_Core_Crypto::decode( $s )[0] ? $s : '';
	}

	/** A kept token; '' when it was never sealed or cannot be read under this site's salts. */
	private static function unseal( string $kept ): string {
		if ( '' === $kept || ! class_exists( 'ZDZ_Core_Crypto' ) ) {
			return '';
		}
		list( $format, $plain ) = ZDZ_Core_Crypto::decode( $kept );
		return ZDZ_Core_Crypto::FIXED === $format || ZDZ_Core_Crypto::PAIR === $format ? (string) $plain : '';
	}

	private static function is_token( $v ): bool {
		return is_string( $v ) && '' !== $v && strlen( $v ) <= self::TOKEN_MAX && 1 === preg_match( '/^[\x21-\x7E]+$/', $v );
	}

	/** The name an hour's access token is kept under. */
	private static function access_key( string $feed ): string {
		return 'zana_feed_access_' . $feed;
	}

	private static function refresh_token( string $feed ): string {
		$t = get_option( self::TOKENS[ $feed ], array() );
		return is_array( $t ) ? self::unseal( (string) ( $t['refresh'] ?? '' ) ) : '';
	}

	private static function keep_access( string $feed, string $token, int $expires_in ): void {
		$sealed = self::seal( $token );
		if ( '' !== $sealed ) {
			$ttl = max( 60, $expires_in - 60 );
			set_transient( self::access_key( $feed ), array( 't' => $sealed, 'exp' => self::now() + $ttl ), $ttl );
		}
	}

	/* ─────────────────────────── the sign-in ─────────────────────────── */

	private static function sign( string $feed, int $uid, string $nonce, int $exp ): string {
		return substr( hash_hmac( 'sha256', "zana-feed|{$feed}|{$uid}|{$nonce}|{$exp}", (string) wp_salt( 'auth' ) ), 0, 32 );
	}

	private static function state_key( int $uid ): string {
		return 'zana_feed_state_' . $uid;
	}

	/** A fresh state for one person's sign-in to one source; it takes the place of an earlier one of theirs. */
	public static function issue_state( string $feed, int $uid ): string {
		$nonce = bin2hex( random_bytes( 16 ) );
		$exp   = self::now() + self::STATE_TTL;
		set_transient( self::state_key( $uid ), array( 'h' => hash( 'sha256', $nonce ), 'exp' => $exp ), self::STATE_TTL );
		return "{$feed}.{$nonce}.{$exp}." . self::sign( $feed, $uid, $nonce, $exp );
	}

	/** The source a state is for, or '' when it does not answer this person's own pending sign-in. Asking spends it. */
	public static function take_state( int $uid, string $state ): string {
		$want = get_transient( self::state_key( $uid ) );
		delete_transient( self::state_key( $uid ) );
		if ( $uid <= 0 || 1 !== preg_match( '/^(ads|web)\.([a-f0-9]{32})\.(\d{1,12})\.([a-f0-9]{32})$/', $state, $m )
			|| ! hash_equals( self::sign( $m[1], $uid, $m[2], (int) $m[3] ), $m[4] ) || (int) $m[3] < self::now()
			|| ! is_array( $want ) || ! hash_equals( (string) ( $want['h'] ?? '' ), hash( 'sha256', $m[2] ) ) ) {
			return '';
		}
		return $m[1];
	}

	public static function redirect_uri(): string {
		return admin_url( 'admin.php?page=' . self::CALLBACK );
	}

	/** Google's sign-in address for one person, with a fresh state; '' without the keys, or on a copy of the site. */
	public static function connect_url( string $feed, int $uid ): string {
		if ( ! isset( self::FEEDS[ $feed ] ) || $uid <= 0 || self::on_copy() || ! self::has_keys( $feed ) ) {
			return '';
		}
		return self::AUTH_URL . '?' . http_build_query( array(
			'client_id'              => self::client( $feed )[0],
			'redirect_uri'           => self::redirect_uri(),
			'response_type'          => 'code',
			'scope'                  => self::SCOPES[ $feed ],
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'false',
			'state'                  => self::issue_state( $feed, $uid ),
		), '', '&', PHP_QUERY_RFC3986 );
	}

	/** [ HTTP status (0: no answer), body ]. Never on a copy of the site. */
	private static function send( string $url, array $args ): array {
		if ( self::on_copy() ) {
			return array( 0, '' );
		}
		if ( null !== self::$transport ) {
			$r = call_user_func( self::$transport, 'POST', $url, $args );
			return array( (int) ( $r[0] ?? 0 ), (string) ( $r[1] ?? '' ) );
		}
		$res = wp_remote_post( $url, $args );
		return is_wp_error( $res ) ? array( 0, '' ) : array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ) );
	}

	/** Exchange the sign-in code and keep the refresh token, sealed: '' when it worked, else why. */
	public static function exchange_code( string $feed, string $code, int $uid ): string {
		if ( self::on_copy() ) {
			return 'staging';
		}
		list( $id, $secret ) = self::client( $feed );
		if ( '' === $id || '' === $secret ) {
			return 'no_keys';
		}
		list( $http, $raw ) = self::send( self::TOKEN_URL, array( 'timeout' => 15, 'body' => array( 'code' => $code, 'client_id' => $id, 'client_secret' => $secret, 'redirect_uri' => self::redirect_uri(), 'grant_type' => 'authorization_code' ) ) );
		$body               = json_decode( $raw, true );
		if ( 200 !== $http || ! is_array( $body ) || ! self::is_token( $body['refresh_token'] ?? null ) ) {
			$why = is_array( $body ) && is_string( $body['error'] ?? null ) ? sanitize_key( $body['error'] ) : '';
			$why = '' !== $why ? $why : ( 0 === $http ? 'unreachable' : ( 200 === $http ? 'no_refresh_token' : 'http_' . $http ) );
			self::log( 'the sign-in for "' . self::FEEDS[ $feed ] . '" was not completed (' . $why . ').' );
			return $why;
		}
		$sealed = self::seal( (string) $body['refresh_token'] );
		if ( '' === $sealed ) {
			return 'cannot_seal';
		}
		update_option( self::TOKENS[ $feed ], array( 'refresh' => $sealed, 'at' => self::now(), 'by' => $uid ), false );
		delete_transient( self::access_key( $feed ) );
		if ( self::is_token( $body['access_token'] ?? null ) ) {
			self::keep_access( $feed, (string) $body['access_token'], (int) ( $body['expires_in'] ?? 3600 ) );
		}
		self::set_status( $feed, 'ok', 'connected' );
		self::log( '"' . self::FEEDS[ $feed ] . '" was connected by user #' . $uid . '.' );
		return '';
	}

	/** An access token that works now; '' when none can be had (the status says why). */
	private static function access_token( string $feed ): string {
		$c = get_transient( self::access_key( $feed ) );
		if ( is_array( $c ) && (int) ( $c['exp'] ?? 0 ) > self::now() ) {
			$t = self::unseal( (string) ( $c['t'] ?? '' ) );
			if ( '' !== $t ) {
				return $t;
			}
		}
		$refresh             = self::refresh_token( $feed );
		list( $id, $secret ) = self::client( $feed );
		if ( '' === $refresh || '' === $id || '' === $secret ) {
			return '';
		}
		list( $http, $raw ) = self::send( self::TOKEN_URL, array( 'timeout' => 10, 'body' => array( 'client_id' => $id, 'client_secret' => $secret, 'refresh_token' => $refresh, 'grant_type' => 'refresh_token' ) ) );
		$body               = json_decode( $raw, true );
		if ( 200 === $http && is_array( $body ) && self::is_token( $body['access_token'] ?? null ) ) {
			self::keep_access( $feed, (string) $body['access_token'], (int) ( $body['expires_in'] ?? 3600 ) );
			return (string) $body['access_token'];
		}
		$err = is_array( $body ) && is_string( $body['error'] ?? null ) ? sanitize_key( $body['error'] ) : '';
		$bad = in_array( $err, array( 'invalid_grant', 'unauthorized_client', 'invalid_client' ), true );
		self::set_status( $feed, $bad ? 'reconnect' : 'error', $bad ? $err : ( 0 === $http ? 'unreachable' : 'http_' . $http ) );
		if ( $bad ) {
			self::log( 'the sign-in for "' . self::FEEDS[ $feed ] . '" no longer works (' . $err . '): press Connect again on Zorderz → Credentials.' );
		}
		return '';
	}

	/**
	 * Ask a source: [ the answer (array) or null, why ]. why: '' | staging | no_token | not_approved | denied | old_version |
	 * unreachable | bad_answer | http_<n>. A 401 drops the kept access token and asks once more.
	 */
	public static function ask( string $feed, string $url, array $body, array $headers = array(), int $timeout = 40 ): array {
		if ( self::on_copy() ) {
			return array( null, 'staging' );
		}
		$why = 'no_token';
		for ( $try = 0; $try < 2; $try++ ) {
			$token = self::access_token( $feed );
			if ( '' === $token ) {
				return array( null, 'no_token' );
			}
			list( $http, $raw ) = self::send( $url, array(
				'timeout' => $timeout,
				'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Accept' => 'application/json' ) + $headers,
				'body'    => (string) wp_json_encode( $body ),
			) );
			$json = json_decode( $raw, true );
			$why  = self::classify( $http, $json );
			if ( '' === $why ) {
				self::set_status( $feed, 'ok' );
				return array( $json, '' );
			}
			if ( 401 !== $http ) {
				break;
			}
			delete_transient( self::access_key( $feed ) );
			$why = 'no_token';
		}
		self::set_status( $feed, in_array( $why, array( 'not_approved', 'denied', 'old_version' ), true ) ? 'refused' : ( 'no_token' === $why ? 'reconnect' : 'error' ), $why );
		return array( null, $why );
	}

	/** What an answer means: '' when it is one. Pure. An error can come as an object, or as the first of a list. */
	public static function classify( int $http, $json ): string {
		if ( 0 === $http ) {
			return 'unreachable';
		}
		$err = is_array( $json ) ? ( $json['error'] ?? ( is_array( $json[0] ?? null ) ? ( $json[0]['error'] ?? null ) : null ) ) : null;
		if ( 200 === $http && null === $err ) {
			return is_array( $json ) ? '' : 'bad_answer';
		}
		$said = strtolower( (string) wp_json_encode( $err ) );
		foreach ( array(
			'old_version'  => array( 'unsupported_version', 'is deprecated', 'no longer supported' ),
			'not_approved' => array( 'developer_token_not_approved', 'developer_token_prohibited', 'not_ads_user', 'has not been used', 'is disabled', 'service_disabled' ),
			'denied'       => array( 'user_permission_denied', 'customer_not_enabled', 'permission_denied' ),
		) as $why => $words ) {
			foreach ( $words as $w ) {
				if ( false !== strpos( $said, $w ) ) {
					return $why;
				}
			}
		}
		return 403 === $http ? 'denied' : ( 404 === $http ? 'old_version' : 'http_' . $http );
	}

	/* ─────────────────────────── on the Credentials page ─────────────────────────── */

	/** What an answer means, for the administrator. Never a key, a token, or a code. */
	public static function words( string $feed, string $why ): string {
		$w = array(
			'staging'          => __( 'This is a copy of the live site: it signs in nowhere and reads nothing.', 'zorderz' ),
			'no_keys'          => __( 'Fill in the values above first.', 'zorderz' ),
			'no_token'         => __( 'The sign-in is missing or no longer works. Press Connect.', 'zorderz' ),
			'not_approved'     => __( 'Google has not opened this interface for the business yet: is it enabled in the Google Cloud project, and is the developer token approved for real accounts?', 'zorderz' ),
			'denied'           => __( 'Google refused: may the signed-in account read this account, and is its number right?', 'zorderz' ),
			'old_version'      => 'ads' === $feed ? __( 'Google no longer answers this version of its Google Ads API, or does not know the account. Type a newer version above (it looks like v23).', 'zorderz' ) : __( 'Google does not know this property.', 'zorderz' ),
			'unreachable'      => __( 'Google could not be reached just now.', 'zorderz' ),
			'bad_answer'       => __( 'Google sent something this site could not read.', 'zorderz' ),
			'cannot_seal'      => __( 'The sign-in could not be kept sealed on this server (it needs OpenSSL), so nothing was kept.', 'zorderz' ),
			'no_refresh_token' => __( 'Google did not hand over a lasting sign-in. Press Connect again.', 'zorderz' ),
			'not_kept'         => __( 'The figures arrived and could not be stored.', 'zorderz' ),
		);
		/* translators: %s: a short error word, such as invalid_client or http_500 */
		return $w[ $why ] ?? sprintf( __( 'Google answered %s.', 'zorderz' ), sanitize_key( $why ) );
	}

	private static function feed_of( string $svc ): string {
		return (string) array_search( $svc, self::FEEDS, true );
	}

	/** Checks a press of a button on the page and says which source it is for. */
	private static function pressed( string $action ): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		$feed = sanitize_key( wp_unslash( (string) ( $_POST['feed'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce, which names the source, is checked next
		if ( ! isset( self::FEEDS[ $feed ] ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 400 );
		}
		check_admin_referer( $action . '_' . $feed );
		return $feed;
	}

	/** Back to the page, with what happened kept on the server for the next look. */
	private static function back( string $feed, string $msg, bool $ok ): void {
		set_transient( 'zana_feed_note_' . get_current_user_id(), array( 'feed' => $feed, 'msg' => $msg, 'ok' => $ok ), 120 );
		wp_safe_redirect( ZDZ_Core_Credentials::page_url() . '#zana-feed-' . $feed );
		exit;
	}

	public static function handle_connect(): void {
		$feed = self::pressed( 'zana_feed_connect' );
		$url  = self::connect_url( $feed, (int) get_current_user_id() );
		if ( '' === $url ) {
			self::back( $feed, self::words( $feed, self::on_copy() ? 'staging' : 'no_keys' ), false );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- Google's own sign-in address, a constant
		exit;
	}

	/** Google's answer to a sign-in. */
	public static function handle_callback(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signed state is the check
		if ( self::CALLBACK !== ( is_string( $_GET['page'] ?? null ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		$uid  = (int) get_current_user_id();
		$feed = self::take_state( $uid, is_string( $_GET['state'] ?? null ) ? (string) wp_unslash( $_GET['state'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- held against a strict pattern
		if ( '' === $feed ) {
			self::log( 'a sign-in answer was refused: it matched no Connect press by user #' . $uid . '.' );
			self::back( 'ads', __( 'That sign-in could not be matched to a Connect press here (it may have taken over ten minutes, or been used already). Press Connect again.', 'zorderz' ), false );
		}
		if ( ! empty( $_GET['error'] ) ) {
			/* translators: %s: Google's short error word, such as access_denied */
			self::back( $feed, sprintf( __( 'Google did not connect: %s. Nothing was kept.', 'zorderz' ), sanitize_key( (string) wp_unslash( $_GET['error'] ) ) ), false );
		}
		$code = is_string( $_GET['code'] ?? null ) ? (string) wp_unslash( $_GET['code'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- is_token() checks it; it goes only to Google
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$why = self::is_token( $code ) ? self::exchange_code( $feed, $code, $uid ) : 'no_refresh_token';
		if ( '' !== $why ) {
			self::back( $feed, self::words( $feed, $why ), false );
		}
		ZANA_Feeds::schedule( true );
		self::back( $feed, __( 'Connected. The first figures are read in the next minutes, and older ones after them.', 'zorderz' ), true );
	}

	public static function handle_disconnect(): void {
		$feed  = self::pressed( 'zana_feed_disconnect' );
		$token = self::refresh_token( $feed );
		$copy  = self::on_copy();
		if ( '' !== $token && ! $copy ) {
			self::send( self::REVOKE_URL, array( 'timeout' => 5, 'body' => array( 'token' => $token ) ) ); // as well as it goes
		}
		delete_option( self::TOKENS[ $feed ] );
		delete_transient( self::access_key( $feed ) );
		self::set_status( $feed, '', 'disconnected' );
		self::back( $feed, $copy ? __( 'Disconnected on this copy only. Google was not told: that would end the live site\'s sign-in.', 'zorderz' ) : __( 'Disconnected. The figures read so far stay, and the chat says how far they reach.', 'zorderz' ), true );
	}

	/** "Read now": the last days, at once, and what came of it. */
	public static function handle_read(): void {
		$feed = self::pressed( 'zana_feed_read' );
		$why  = self::ready( $feed ) ? ZANA_Feeds::read_recent( $feed ) : ( self::on_copy() ? 'staging' : ( self::has_keys( $feed ) ? 'no_token' : 'no_keys' ) );
		ZANA_Feeds::schedule( true );
		self::back( $feed, '' === $why ? ZANA_Feeds::reach_words( $feed ) : self::words( $feed, $why ), '' === $why );
	}

	public static function render_for_service( $svc ): void {
		$feed = self::feed_of( (string) $svc );
		if ( '' !== $feed && current_user_can( 'manage_options' ) ) {
			self::render_block( $feed );
		}
	}

	private static function button( string $feed, string $action, string $label, bool $primary = false ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:4px 6px 4px 0">' . wp_nonce_field( $action . '_' . $feed, '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="feed" value="' . esc_attr( $feed ) . '"><button class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** Connect, how far it was read, and Disconnect, under the entry on the Credentials page. */
	public static function render_block( string $feed ): void {
		echo '<div id="zana-feed-' . esc_attr( $feed ) . '" style="margin:12px 0;padding:12px 14px;border:1px solid;border-radius:6px;max-width:980px">';
		$key  = 'zana_feed_note_' . get_current_user_id();
		$note = get_transient( $key );
		if ( is_array( $note ) && $feed === ( $note['feed'] ?? '' ) ) {
			delete_transient( $key );
			echo '<div class="notice ' . ( ! empty( $note['ok'] ) ? 'notice-success' : 'notice-error' ) . ' inline"><p>' . esc_html( (string) ( $note['msg'] ?? '' ) ) . '</p></div>';
		}
		$copy = self::on_copy();
		$out  = '<p><strong>' . esc_html__( 'Redirect address for Google Cloud', 'zorderz' ) . '</strong> ' . esc_html__( '(paste it exactly):', 'zorderz' ) . ' <code>' . esc_html( self::redirect_uri() ) . '</code></p>';
		if ( $copy ) {
			$out .= '<p><strong>' . esc_html( self::words( $feed, 'staging' ) ) . '</strong></p>';
		}
		if ( ! self::has_keys( $feed ) ) {
			$out .= '<p>' . esc_html__( 'Off. Step 1: fill in the values above.', 'zorderz' ) . '</p>';
		} elseif ( ! self::is_connected( $feed ) ) {
			$out .= '<p>' . esc_html__( 'Off. Step 2: sign in with the Google account that may read this account.', 'zorderz' ) . '</p>' . ( $copy ? '' : self::button( $feed, 'zana_feed_connect', __( 'Connect', 'zorderz' ), true ) );
		} else {
			$s    = self::status( $feed );
			$out .= '<p><span class="dashicons dashicons-yes-alt"></span> ' . esc_html__( 'Connected.', 'zorderz' ) . ' ' . esc_html( ZANA_Feeds::reach_words( $feed ) ) . '</p>';
			if ( ! in_array( $s['state'], array( '', 'ok' ), true ) ) {
				$out .= '<p><strong>' . esc_html( self::words( $feed, 'reconnect' === $s['state'] ? 'no_token' : $s['why'] ) ) . '</strong></p>';
			}
			$out .= ( $copy ? '' : self::button( $feed, 'zana_feed_read', __( 'Read now', 'zorderz' ) ) . self::button( $feed, 'zana_feed_connect', __( 'Connect again', 'zorderz' ) ) ) . self::button( $feed, 'zana_feed_disconnect', __( 'Disconnect', 'zorderz' ) );
		}
		echo $out . '<p class="description">' . esc_html__( 'Read-only: the site never changes anything there.', 'zorderz' ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above
	}

	/* ─────────────────────────── housekeeping ─────────────────────────── */

	/** zdz_salt_watch_breaks: the sign-ins are sealed under the auth salt. */
	public static function salt_breaks( $lines, $changed = array() ) {
		$lines = is_array( $lines ) ? $lines : array();
		if ( in_array( 'auth', (array) $changed, true ) ) {
			foreach ( self::TOKENS as $feed => $row ) {
				$t = get_option( $row, array() );
				if ( is_array( $t ) && ! empty( $t['refresh'] ) ) {
					/* translators: %s: which connection */
					$lines[] = sprintf( __( 'The sign-in of "%s" can no longer be read: press Connect again under Zorderz → Credentials.', 'zorderz' ), self::services()[ self::FEEDS[ $feed ] ]['label'] );
				}
			}
		}
		return $lines;
	}

	/** A data export never carries a sign-in. */
	public static function export_secret_names( $names ) {
		return array_merge( is_array( $names ) ? $names : array(), array_values( self::TOKENS ) );
	}
}
