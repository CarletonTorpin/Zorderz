<?php
/**
 * ZML_3D — Add 3D: spatial photos, spatial videos and 3D scans, kept whole.
 *
 * The file goes untouched from the phone straight to the business's own bucket, through the media gateway
 * (gateway/media-gate), which seals it there. It never passes through WordPress, which keeps only a small preview picture
 * the page drew, and one row in the media store.
 *
 *   the page ── zml_3d_begin ─► here: may this person add 3D? the kind from the file's own extension; a key; a ticket
 *   the page ── the ticket ───► the gateway: the file in 8 MiB parts, sealed there
 *   the page ── zml_3d_done ──► here: the gateway says it holds the file, whole and sealed; the preview is kept; one row
 *                               (ZDZ_User_Media::save(), media_type spatial_photo | spatial_video | scan, meta d3)
 *   the lists ────────────────► here: a grant to play the file for an hour, and one to download it
 *   a deleted preview ────────► here: 30 days later the gateway deletes the file (asked daily until it answers)
 *
 * Off until an administrator turns it on (Zorderz → 3D uploads), and nobody is offered it before the gateway's address and
 * signing secret are both set. Never for the shared device, Demo Mode, an account in Privacy View, or a staging copy.
 *
 * Settings, constants first. There is no default address: nothing set means not set up, and nothing is sent anywhere.
 *   address          ZDZ_MEDIA_GATE_URL     else option zml_3d_gate_url (Zorderz → Credentials, or the page here)
 *   signing secret   ZDZ_MEDIA_GATE_SECRET  else Zorderz → Credentials; 32 characters or more, the same as the gateway's
 *
 * From an Identity Pack (connections.yml):
 *
 *   media_gateway:
 *     url: https://zdz-media-gate.example.workers.dev
 *     secret: secret://media_gate_secret        # the credentials row that holds it, never the value
 *
 * A photo never carries sound; a video keeps its own. Whoever may see a photo of the same row may see the 3D file.
 *
 * @package Zorderz\Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZML_3D {

	const MODE_OPTION  = 'zml_3d_mode';          // off | owners | team
	const URL_OPTION   = 'zml_3d_gate_url';
	const CRED_SERVICE = 'media_gateway';        // the entry on Zorderz → Credentials
	const SECRET_ROW   = 'zdz_core_media_gate_secret';
	const SECRET_MIN   = 32;

	// One option per upload and per file to delete, so two requests at once never write over each other's. Never autoloaded.
	const PENDING      = 'zml_3d_p_';            // + md5(key) => k, u, t, n, m: begun, not saved yet
	const DELQ         = 'zml_3d_d_';            // + md5(key) => k, due, tries: to delete at the gateway once due
	const KEY_META     = '_zml_3d_key';          // on the preview's attachment: the stored file it stands for
	const DAY_META     = 'zml_3d_day';           // on the person: how many uploads they began today

	const HOLD         = 2592000;                // a deleted 3D file stays in the store for 30 days
	const ORPHAN_AFTER = 172800;                 // an upload begun and never saved is let go after two days
	const DAY_CAP      = 300;                    // uploads a person may begin in one day
	const TICKET_LIFE  = 3600;
	const VIEW_LIFE    = 3600;                   // a video plays for an hour on one grant
	const DL_LIFE      = 900;
	const POSTER_MAX   = 3145728;                // the preview picture: a JPEG of 3 MB at most
	const PART         = 8388608;                // the gateway's part
	const MAX_BYTES    = 4294967296;             // the gateway's largest file (4 GiB)
	const KEY_RE       = '#^v1/\d{4}/\d{2}/[0-9a-f]{32}\.[a-z0-9]{1,5}\z#';

	const TYPES        = array( 'spatial_photo', 'spatial_video', 'scan' );
	const MODES        = array( 'off', 'owners', 'team' );
	const SLUG         = 'zml-3d';
	const CAP          = 'manage_options';
	const CRON         = 'zml_3d_daily';

	/** extension => [ kind, content type ]. Both come from here, never from the page. */
	const EXT = array(
		'heic' => array( 'spatial_photo', 'image/heic' ),
		'heif' => array( 'spatial_photo', 'image/heif' ),
		'mov'  => array( 'spatial_video', 'video/quicktime' ),
		'mp4'  => array( 'spatial_video', 'video/mp4' ),
		'm4v'  => array( 'spatial_video', 'video/mp4' ),
		'ply'  => array( 'scan', 'application/octet-stream' ),
		'las'  => array( 'scan', 'application/octet-stream' ),
		'laz'  => array( 'scan', 'application/octet-stream' ),
		'e57'  => array( 'scan', 'application/octet-stream' ),
		'xyz'  => array( 'scan', 'text/plain' ),
		'pts'  => array( 'scan', 'text/plain' ),
		'pcd'  => array( 'scan', 'application/octet-stream' ),
		'obj'  => array( 'scan', 'text/plain' ),
		'usdz' => array( 'scan', 'model/vnd.usdz+zip' ),
		'zip'  => array( 'scan', 'application/zip' ),
	);

	/** Tests: a callable( $url, $args ) used in place of the HTTP request. */
	public static $transport = null;

	/** This request's address and secret, read once (flush() forgets them). */
	private static $url    = null;
	private static $secret = null;

	public static function init(): void {
		foreach ( array( 'begin', 'done' ) as $step ) {
			add_action( 'wp_ajax_zml_3d_' . $step, array( __CLASS__, 'ajax_' . $step ) );
			add_action( 'wp_ajax_nopriv_zml_3d_' . $step, 'zml_deny_nopriv' );
		}
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ) );
		add_action( self::CRON, array( __CLASS__, 'daily' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_daily' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 44 );
		add_filter( 'zdz_core_credentials_services', array( __CLASS__, 'credentials_service' ) );
		add_filter( 'zdz_export_secret_option_names', array( __CLASS__, 'export_secret_names' ) );
		add_filter( 'zdz_export_non_portable_option_patterns', array( __CLASS__, 'export_non_portable' ) );
		add_filter( 'zdz_salt_watch_breaks', array( __CLASS__, 'salt_breaks' ), 10, 2 );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
		if ( defined( 'ZDZ_APPS_FILE' ) && function_exists( 'register_deactivation_hook' ) ) {
			register_deactivation_hook( ZDZ_APPS_FILE, array( __CLASS__, 'deactivate' ) );
		}
	}

	/* ──────────────────────────────────────────────────────────────── settings */

	public static function mode(): string {
		$m = get_option( self::MODE_OPTION, 'off' );
		return in_array( $m, self::MODES, true ) ? $m : 'off';
	}

	/** An https address: a host, an optional port and path, no query. PURE. */
	public static function valid_url( $v ): bool {
		return 1 === preg_match( '#^https://[a-z0-9.-]+(:\d{1,5})?(/[A-Za-z0-9._/-]*)?\z#i', (string) $v );
	}

	/** 32 printable characters or more, no spaces. PURE. */
	public static function valid_secret( $v ): bool {
		return strlen( (string) $v ) >= self::SECRET_MIN && 1 === preg_match( '/^[\x21-\x7E]+\z/', (string) $v );
	}

	private static function constant_text( string $name ): string {
		return defined( $name ) && is_string( constant( $name ) ) ? trim( constant( $name ) ) : '';
	}

	/** The gateway's address, or '' when none is set or it is not an https address. */
	public static function gate_url(): string {
		if ( null === self::$url ) {
			$u         = self::constant_text( 'ZDZ_MEDIA_GATE_URL' );
			$u         = rtrim( '' !== $u ? $u : trim( (string) get_option( self::URL_OPTION, '' ) ), '/' );
			self::$url = self::valid_url( $u ) ? $u : '';
		}
		return self::$url;
	}

	private static function secret(): string {
		if ( null === self::$secret ) {
			$s = self::constant_text( 'ZDZ_MEDIA_GATE_SECRET' );
			if ( '' === $s ) {
				if ( ! class_exists( 'ZDZ_Core_Settings' ) || ! method_exists( 'ZDZ_Core_Settings', 'get_credential' ) ) {
					return '';   // the theme is not loaded yet: asked again later in the request
				}
				$s = trim( ZDZ_Core_Settings::get_credential( substr( self::SECRET_ROW, strlen( 'zdz_core_' ) ) ) );
			}
			self::$secret = self::valid_secret( $s ) ? $s : '';
		}
		return self::$secret;
	}

	/** Forget this request's address and secret (after a save; the tests). */
	public static function flush(): void {
		self::$url    = null;
		self::$secret = null;
	}

	/** The gateway's address and the signing secret are both there. */
	public static function configured(): bool {
		return '' !== self::gate_url() && '' !== self::secret();
	}

	/** A fingerprint of the secret for the administrators' page, so two sides can be compared. Never the secret. */
	public static function fingerprint(): string {
		$s = self::secret();
		return '' === $s ? '' : substr( hash( 'sha256', $s ), 0, 12 );
	}

	/**
	 * The media gateway on Zorderz → Credentials (filter zdz_core_credentials_services): its address and the signing
	 * secret, which is sealed at rest and never shown.
	 */
	public static function credentials_service( $services ) {
		$services = is_array( $services ) ? $services : array();
		if ( ! class_exists( 'ZDZ_Core_Crypto' ) || isset( $services[ self::CRED_SERVICE ] ) ) {
			return $services;
		}
		$who = __( 'Media: 3D uploads', 'zorderz' );
		$services[ self::CRED_SERVICE ] = array(
			'kind'          => 'app',
			'label'         => __( 'Media gateway', 'zorderz' ),
			'group'         => __( 'Media', 'zorderz' ),
			'note'          => __( 'Where Media keeps 3D files: the media gateway you run, in front of your own bucket. The signing secret must be the same as the gateway\'s. A constant in wp-config.php (ZDZ_MEDIA_GATE_URL, ZDZ_MEDIA_GATE_SECRET) wins over what is saved here. Who may add 3D files is set on Zorderz → 3D uploads.', 'zorderz' ),
			'fields'        => array(
				'url'    => array( __( 'Gateway address (https)', 'zorderz' ), false, 'valid' => array( __CLASS__, 'valid_url' ) ),
				'secret' => array( __( 'Signing secret (32 characters or more)', 'zorderz' ), true, 'valid' => array( __CLASS__, 'valid_secret' ) ),
			),
			'required'      => array( 'url', 'secret' ),
			'canonical'     => array( 'url' => self::URL_OPTION, 'secret' => self::SECRET_ROW ),
			'create_copies' => false,
			'copies'        => array(
				'url'    => array( self::URL_OPTION => array( ZDZ_Core_Crypto::PLAIN, $who ) ),
				'secret' => array( self::SECRET_ROW => array( ZDZ_Core_Crypto::FIXED, $who ) ),
			),
		);
		return $services;
	}

	/** Is the gateway's address kept on Zorderz → Credentials (so it is changed there, not on the page here)? */
	private static function managed(): bool {
		return class_exists( 'ZDZ_Core_Credentials' ) && method_exists( 'ZDZ_Core_Credentials', 'engaged' ) && ZDZ_Core_Credentials::engaged( self::CRED_SERVICE );
	}

	/** The signing secret never leaves in a data export. */
	public static function export_secret_names( $names ): array {
		return array_merge( is_array( $names ) ? $names : array(), array( self::SECRET_ROW ) );
	}

	/** Uploads begun and deletes to come belong to this site and its store: imported elsewhere, they would delete files. */
	public static function export_non_portable( $patterns ): array {
		return array_merge( is_array( $patterns ) ? $patterns : array(), array( '/^zml_3d_[pd]_/' ) );
	}

	/** What stops when the site's salts change: a secret kept on the Credentials page is sealed under them. */
	public static function salt_breaks( $lines, $changed ) {
		$lines = is_array( $lines ) ? $lines : array();
		if ( in_array( 'auth', (array) $changed, true ) && '' !== (string) get_option( self::SECRET_ROW, '' ) && '' === self::constant_text( 'ZDZ_MEDIA_GATE_SECRET' ) ) {
			$lines[] = __( '3D files cannot be added or played: type the media gateway\'s signing secret again on Zorderz → Credentials, the same one as before.', 'zorderz' );
		}
		return $lines;
	}

	/* ─────────────────────────────────────────────────── from an Identity Pack */

	const PACK_URL    = 'media_gateway.url';
	const PACK_SECRET = 'media_gateway.secret';

	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['media-gateway'] = ZDZ_Identity_Pack::option_consumer( __( 'Media gateway', 'zorderz' ), 'connections', array( self::PACK_URL, self::PACK_SECRET ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	/** The address is written; the secret is only a reference to its credentials row, checked and never read. */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		if ( array_key_exists( self::PACK_URL, $data ) ) {
			$url = is_string( $data[ self::PACK_URL ] ) ? rtrim( trim( $data[ self::PACK_URL ] ), '/' ) : '';
			if ( ! self::valid_url( $url ) ) {
				$plan['refused'][] = array( 'path' => self::PACK_URL, 'why' => __( 'An https address with no query, such as https://zdz-media-gate.example.workers.dev.', 'zorderz' ) );
			} elseif ( self::managed() ) {
				$plan['refused'][] = array( 'path' => self::PACK_URL, 'why' => __( 'The address is kept on Zorderz → Credentials on this site: change it there.', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, self::PACK_URL, self::URL_OPTION, $url );
			}
		}
		if ( array_key_exists( self::PACK_SECRET, $data ) ) {
			$row = ZDZ_Identity_Pack::secret_row( $data[ self::PACK_SECRET ] );
			if ( null === $row ) {
				$plan['refused'][] = array( 'path' => self::PACK_SECRET, 'why' => __( 'Write a secret://<credentials row> reference here, never a value.', 'zorderz' ) );
			} elseif ( self::SECRET_ROW !== $row ) {
				/* translators: 1: a credentials row 2: the row that is read */
				$plan['refused'][] = array( 'path' => self::PACK_SECRET, 'why' => sprintf( __( 'This names the credentials row %1$s; this setting is read from %2$s.', 'zorderz' ), $row, self::SECRET_ROW ) );
			} else {
				/* translators: 1: a setting's path in the pack 2: a credentials row */
				$plan['notes'][] = sprintf( '' !== (string) get_option( $row, '' ) ? __( '%1$s: the credentials row %2$s is filled.', 'zorderz' ) : __( '%1$s: the credentials row %2$s is empty; enter it on Zorderz → Credentials.', 'zorderz' ), self::PACK_SECRET, $row );
			}
		}
		return $plan;
	}

	/* ──────────────────────────────────────────────────────────── who may add */

	public static function is_3d_type( string $t ): bool {
		return in_array( $t, self::TYPES, true );
	}

	private static function shared_device( int $uid ): bool {
		if ( function_exists( 'zml_is_kiosk' ) ) {
			return (bool) zml_is_kiosk( $uid );
		}
		return ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) && ZDZ_Hierarchy::is_kiosk( $uid ) )
			|| ( class_exists( 'ZDZ_Media_Share' ) && method_exists( 'ZDZ_Media_Share', 'is_kiosk' ) && ZDZ_Media_Share::is_kiosk( $uid ) );
	}

	/** Nobody, the shared device, Demo Mode, an account in Privacy View: no Add 3D, and no grant for any file. */
	public static function excluded( int $uid ): bool {
		if ( $uid <= 0 || self::shared_device( $uid ) ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active() ) {
			return true;
		}
		return class_exists( 'ZML_Privacy_View' ) && ZML_Privacy_View::on( $uid );
	}

	/** A staging copy holds the live site's keys: nothing is added to the live store from it, and nothing deleted there. */
	private static function staging(): bool {
		return class_exists( 'ZDZ_Staging_Guard' ) && method_exists( 'ZDZ_Staging_Guard', 'is_active' ) && ZDZ_Staging_Guard::is_active();
	}

	/** May this person add 3D files now? */
	public static function may_upload( int $uid ): bool {
		$mode = self::mode();
		if ( 'off' === $mode || ! self::configured() || self::staging() || self::excluded( $uid ) ) {
			return false;
		}
		if ( 'owners' === $mode ) {
			return user_can( $uid, self::CAP );
		}
		return class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'uses_app' ) && ZDZ_User_Media::uses_app( $uid );
	}

	/** What the page is told: whether to offer Add 3D, and what may be picked. The server decides again on every call. */
	public static function page_config( int $uid ): array {
		if ( ! self::may_upload( $uid ) ) {
			return array( 'on' => false );
		}
		$pick = static function ( bool $scans ): string {
			$out = array();
			foreach ( self::EXT as $ext => $row ) {
				if ( ( 'scan' === $row[0] ) === $scans ) {
					$out[] = '.' . $ext;
				}
			}
			return implode( ',', $out );
		};
		return array(
			'on'     => true,
			'part'   => self::PART,
			'max'    => self::MAX_BYTES,
			'accept' => $pick( false ) . ',image/heic,image/heif,video/quicktime,video/mp4',
			'scans'  => $pick( true ),
		);
	}

	/** The page's script, only for someone who may add 3D files. */
	public static function enqueue(): void {
		if ( self::may_upload( get_current_user_id() ) ) {
			wp_enqueue_script( 'zml-3d-js', ZML_URL . 'assets/js/zml-3d.js', array( 'zml-js', 'zml-exifr' ), ZML_VERSION, true );
		}
	}

	/* ──────────────────────────────────────────────── the gateway: tokens, calls */

	private static function b64u( string $s ): string {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	}

	/** A pass the gateway reads: base64url(JSON) "." hex HMAC-SHA256( secret, purpose "|" base64url ). '' with no secret. */
	public static function token( string $purpose, array $payload ): string {
		$s = self::secret();
		if ( '' === $s ) {
			return '';
		}
		$body = self::b64u( (string) wp_json_encode( array( 'p' => $purpose ) + $payload, JSON_UNESCAPED_SLASHES ) );
		return $body . '.' . hash_hmac( 'sha256', $purpose . '|' . $body, $s );
	}

	/** An address that plays (or downloads) one stored file for a while. '' when the gateway is not set up. */
	public static function grant( string $key, bool $download = false, string $name = '' ): string {
		if ( ! self::configured() || ! preg_match( self::KEY_RE, $key ) ) {
			return '';
		}
		$p = array( 'k' => $key, 'x' => time() + ( $download ? self::DL_LIFE : self::VIEW_LIFE ) );
		if ( $download ) {
			$p['dl'] = 1;
			$p['nm'] = substr( (string) preg_replace( '/[^A-Za-z0-9._ -]/', '_', $name ), 0, 100 );
		}
		return self::gate_url() . '/get?g=' . rawurlencode( self::token( 'get', $p ) );
	}

	/** The signature of one request: HMAC-SHA256 over the time, the nonce and the exact body. */
	public static function sign( string $time, string $nonce, string $body ): string {
		return hash_hmac( 'sha256', $time . "\n" . $nonce . "\n" . $body, self::secret() );
	}

	private static function request( string $method, string $url, array $args ) {
		if ( null !== self::$transport ) {
			return call_user_func( self::$transport, $url, $args + array( 'method' => $method ) );
		}
		if ( class_exists( 'ZDZ_Outbound' ) ) {
			return ZDZ_Outbound::send( $method, $url, $args, false, 0 );   // refuses a private address and every redirect
		}
		return wp_safe_remote_request( $url, array( 'method' => $method, 'redirection' => 0 ) + $args );
	}

	/**
	 * One signed request to the gateway. Never throws; never logs a body, a key or a signature.
	 *
	 * @return array The gateway's answer, always with 'ok'; its own error, or not_configured | unreachable | unauthorized | bad_answer.
	 */
	public static function gate_call( array $body, int $timeout = 8 ): array {
		if ( ! self::configured() ) {
			return array( 'ok' => false, 'error' => 'not_configured' );
		}
		$raw   = (string) wp_json_encode( $body );
		$time  = (string) time();
		$nonce = self::b64u( random_bytes( 24 ) );
		$res   = self::request( 'POST', self::gate_url() . '/site', array(
			'timeout'     => max( 2, $timeout ),
			'redirection' => 0,
			'headers'     => array(
				'Content-Type' => 'application/json',
				'X-Zdz-Time'   => $time,
				'X-Zdz-Nonce'  => $nonce,
				'X-Zdz-Sig'    => self::sign( $time, $nonce, $raw ),
			),
			'body'        => $raw,
			'data_format' => 'body',
		) );
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'error' => 'unreachable' );
		}
		$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $j ) ) {
			return array( 'ok' => false, 'error' => 401 === (int) wp_remote_retrieve_response_code( $res ) ? 'unauthorized' : 'bad_answer' );
		}
		$j['ok'] = true === ( $j['ok'] ?? null );
		return $j;
	}

	/** Does the gateway answer, and is it set up on its side (GET /health, not signed)? { ok, version, ready }. */
	public static function health(): array {
		if ( '' === self::gate_url() ) {
			return array( 'ok' => false );
		}
		$res = self::request( 'GET', self::gate_url() . '/health', array( 'timeout' => 6, 'redirection' => 0 ) );
		$d   = is_wp_error( $res ) ? null : json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $d ) || true !== ( $d['ok'] ?? null ) || 'zdz-media-gate' !== ( $d['service'] ?? '' ) ) {
			return array( 'ok' => false );
		}
		$version = is_string( $d['version'] ?? null ) ? substr( (string) preg_replace( '/[^0-9A-Za-z.-]/', '', $d['version'] ), 0, 20 ) : '';
		return array( 'ok' => true, 'version' => $version, 'ready' => array_map( 'boolval', is_array( $d['ready'] ?? null ) ? $d['ready'] : array() ) );
	}

	/* ───────────────────────────────────────────────────── begin: the ticket */

	public static function ajax_begin(): void {
		check_ajax_referer( ZML_NONCE, 'nonce' );
		$name = is_string( $_POST['name'] ?? null ) ? wp_unslash( $_POST['name'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- begin() looks its extension up in a fixed list and keeps the name only through sanitize_file_name()
		$size = wp_unslash( $_POST['size'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- begin() takes a whole number of 1 to 11 digits and nothing else
		$r    = self::begin( (int) get_current_user_id(), $name, $size );
		if ( isset( $r['error'] ) ) {
			wp_send_json_error( $r['error'] );
		}
		wp_send_json_success( $r );
	}

	/** @return array{gate:string,ticket:string,key:string,part:int,kind:string}|array{error:string} */
	public static function begin( int $uid, string $name, $size ): array {
		if ( ! self::may_upload( $uid ) ) {
			return array( 'error' => __( 'Adding 3D files is not on for you.', 'zorderz' ) );
		}
		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! isset( self::EXT[ $ext ] ) ) {
			$shown = substr( (string) preg_replace( '/[^a-z0-9]/', '', $ext ), 0, 8 );
			/* translators: %s: a file extension such as .jpg, or "no extension" */
			return array( 'error' => sprintf( __( 'That kind of file can\'t be added as 3D (%s).', 'zorderz' ), '' === $shown ? __( 'no extension', 'zorderz' ) : '.' . $shown ) );
		}
		if ( ! is_scalar( $size ) || ! preg_match( '/^\d{1,11}\z/', (string) $size ) || (int) $size < 1 || (int) $size > self::MAX_BYTES ) {
			return array( 'error' => __( 'That file is too big (4 GB at most) or empty.', 'zorderz' ) );
		}
		$size = (int) $size;
		$day  = (string) current_time( 'Y-m-d' );
		$used = get_user_meta( $uid, self::DAY_META, true );
		$used = is_array( $used ) && ( $used['d'] ?? '' ) === $day ? (int) ( $used['n'] ?? 0 ) : 0;
		if ( $used >= self::DAY_CAP ) {
			return array( 'error' => __( 'That is a lot of 3D files for one day. Try again tomorrow.', 'zorderz' ) );
		}
		update_user_meta( $uid, self::DAY_META, array( 'd' => $day, 'n' => $used + 1 ) );

		list( $kind, $ct ) = self::EXT[ $ext ];
		$key    = 'v1/' . gmdate( 'Y/m' ) . '/' . bin2hex( random_bytes( 16 ) ) . '.' . $ext;
		$ticket = self::token( 'up', array( 'k' => $key, 'n' => $size, 'ct' => $ct, 'u' => $uid, 'x' => time() + self::TICKET_LIFE ) );
		add_option( self::PENDING . md5( $key ), array( 'k' => $key, 'u' => $uid, 't' => time(), 'n' => $size, 'm' => substr( sanitize_file_name( $name ), 0, 120 ) ), '', false );
		return array( 'gate' => self::gate_url(), 'ticket' => $ticket, 'key' => $key, 'part' => self::PART, 'kind' => $kind );
	}

	/* ─────────────────────────────────────────────────────────── done: the row */

	public static function ajax_done(): void {
		check_ajax_referer( ZML_NONCE, 'nonce' );
		$poster = $_FILES['poster'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- done() reads the file itself (a JPEG, its size, how wide and high) and gives it a name and a type of its own
		$r      = self::done( (int) get_current_user_id(), wp_unslash( $_POST ), $poster );   // each field by its own closed shape
		if ( isset( $r['error'] ) ) {
			wp_send_json_error( $r['error'] );
		}
		wp_send_json_success( $r );
	}

	/** @return array{item:array,batch_id:string}|array{error:string} */
	public static function done( int $uid, array $post, $poster ): array {
		if ( ! self::may_upload( $uid ) || ! class_exists( 'ZDZ_User_Media' ) ) {
			return array( 'error' => __( 'Adding 3D files is not on for you.', 'zorderz' ) );
		}
		$gone     = array( 'error' => __( 'That upload is not one of yours, or it ran out of time.', 'zorderz' ) );
		$key      = is_string( $post['key'] ?? null ) ? $post['key'] : '';
		$batch_id = is_string( $post['batch_id'] ?? null ) && preg_match( '/^[A-Za-z0-9_\-]{1,64}\z/', $post['batch_id'] ) ? $post['batch_id'] : '';
		if ( ! preg_match( self::KEY_RE, $key ) ) {
			return $gone;
		}
		if ( method_exists( 'ZDZ_User_Media', 'get_by_source_ref' ) ) {
			$have = ZDZ_User_Media::get_by_source_ref( $uid, '3d:' . $key );
			if ( is_array( $have ) ) {   // saved already and its answer lost on the way: the same answer again
				delete_option( self::PENDING . md5( $key ) );
				return array( 'item' => zml_shape_item( $have, $uid ), 'batch_id' => $batch_id );
			}
		}
		$pen = self::row_value( self::PENDING . md5( $key ) );
		if ( ! is_array( $pen ) || ( $pen['k'] ?? '' ) !== $key || (int) ( $pen['u'] ?? 0 ) !== $uid ) {
			return $gone;
		}
		$head = self::gate_call( array( 'op' => 'head', 'k' => $key ) );
		if ( ! $head['ok'] ) {
			return array( 'error' => __( 'The 3D store did not answer. Try again in a minute.', 'zorderz' ) );
		}
		if ( true !== ( $head['exists'] ?? null ) || (int) ( $head['n'] ?? -1 ) !== (int) $pen['n'] || true !== ( $head['sealed'] ?? null ) ) {
			return array( 'error' => __( 'The 3D store does not hold the whole file yet.', 'zorderz' ) );
		}
		$ext               = strtolower( (string) pathinfo( $key, PATHINFO_EXTENSION ) );
		list( $kind, $ct ) = self::EXT[ $ext ];

		// The preview: a JPEG the page drew. WordPress keeps this, and only this.
		if ( ! is_array( $poster ) || ! is_string( $poster['tmp_name'] ?? null ) || (int) ( $poster['size'] ?? 0 ) < 1 || (int) $poster['size'] > self::POSTER_MAX ) {
			return array( 'error' => __( 'The preview picture did not come through. Try again.', 'zorderz' ) );
		}
		$info = @getimagesize( $poster['tmp_name'] );
		if ( ! is_array( $info ) || IMAGETYPE_JPEG !== $info[2] || $info[0] < 16 || $info[1] < 16 || $info[0] > 4096 || $info[1] > 4096 ) {
			return array( 'error' => __( 'The preview picture was not a picture. Try again.', 'zorderz' ) );
		}
		$_FILES['poster']         = $poster;
		$_FILES['poster']['name'] = 'preview-3d-' . substr( md5( $key ), 0, 10 ) . '.jpg';
		$_FILES['poster']['type'] = 'image/jpeg';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$att = media_handle_upload( 'poster', 0, zdz_team_file_post(), zdz_team_file_overrides() );
		if ( is_wp_error( $att ) ) {
			return array( 'error' => __( 'The preview picture could not be saved. Try again.', 'zorderz' ) );
		}
		$att = (int) $att;
		update_post_meta( $att, self::KEY_META, $key );

		$d3    = array( 'v' => 1, 'key' => $key, 'kind' => $kind, 'n' => (int) $pen['n'], 'ct' => $ct, 'ext' => $ext ) + self::clean_inspect( $post['inspect'] ?? '', $kind );
		$batch = '' !== $batch_id ? $batch_id : 'batch_3d_' . bin2hex( random_bytes( 8 ) );
		$note  = is_string( $post['note'] ?? null ) ? sanitize_textarea_field( $post['note'] ) : '';
		$note  = function_exists( 'mb_substr' ) ? mb_substr( $note, 0, 2000 ) : substr( $note, 0, 2000 );
		$when  = self::clean_when( $post['captured_at'] ?? '' );
		$lat   = self::clean_deg( $post['gps_lat'] ?? '', 90 );
		$lng   = self::clean_deg( $post['gps_lng'] ?? '', 180 );
		$place = null !== $lat && null !== $lng;
		$name  = (string) ( $pen['m'] ?? '' );
		$url   = (string) wp_get_attachment_url( $att );
		// No privacy is given, so the store's own default holds: its owner and the administrators, as for any photo added
		// in Media, until its owner shares it.
		$media = ZDZ_User_Media::save( array(
			'user_id'          => $uid,
			'file_url'         => $url,
			'thumbnail_url'    => (string) ( wp_get_attachment_image_url( $att, 'medium' ) ?: $url ),
			'filename'         => $name,
			'media_type'       => $kind,
			'source_app'       => 'zdz-media',
			'source_ref'       => '3d:' . $key,
			'title'            => '' !== $name ? $name : '3D',
			'description'      => $note,
			'wp_attachment_id' => $att,
			'captured_at'      => $when,
			'gps_lat'          => $place ? $lat : '',
			'gps_lng'          => $place ? $lng : '',
			'meta'             => array(
				'd3'          => $d3,
				'batch'       => array( 'id' => $batch, 'note' => $note, 'seq' => self::count_of( $post['batch_seq'] ?? 0 ), 'count' => self::count_of( $post['batch_count'] ?? 0 ), 'uploaded_at' => current_time( 'mysql' ) ),
				'time_source' => '' !== $when ? 'file' : '',
				'geo_source'  => $place ? 'file' : '',
			),
		) );
		if ( ! $media ) {
			delete_post_meta( $att, self::KEY_META );   // the preview goes; the stored file stays for Try again
			wp_delete_attachment( $att, true );
			return array( 'error' => __( 'The 3D file could not be saved. Try again.', 'zorderz' ) );
		}
		delete_option( self::PENDING . md5( $key ) );
		$stored = isset( $media['id'] ) && method_exists( 'ZDZ_User_Media', 'get_by_id' ) ? ZDZ_User_Media::get_by_id( (int) $media['id'] ) : null;
		return array( 'item' => zml_shape_item( is_array( $stored ) ? $stored : $media, $uid ), 'batch_id' => $batch );
	}

	private static function count_of( $v ): int {
		return is_scalar( $v ) ? max( 0, (int) $v ) : 0;
	}

	/** What the page read in the file, kept only as these closed fields. */
	public static function clean_inspect( $raw, string $kind ): array {
		$j   = is_string( $raw ) && strlen( $raw ) <= 4096 ? json_decode( $raw, true ) : null;
		$j   = is_array( $j ) ? $j : array();
		$out = array();
		$numbers = array(   // the smallest, the largest, decimals
			'views'       => array( 0, 2, 0 ),
			'baseline_mm' => array( 0, 500, 2 ),
			'fov_deg'     => array( 0, 180, 2 ),
			'disparity'   => array( -100, 100, 3 ),
			'points'      => array( 0, 4e9, 0 ),
			'duration_ms' => array( 0, 86400000, 0 ),
		);
		foreach ( $numbers as $k => $rule ) {
			if ( is_numeric( $j[ $k ] ?? null ) && (float) $j[ $k ] >= $rule[0] && (float) $j[ $k ] <= $rule[1] ) {
				$out[ $k ] = round( (float) $j[ $k ], $rule[2] );
			}
		}
		foreach ( array_merge( array( 'depth', 'lens', 'location' ), 'scan' === $kind ? array() : array( 'flat' ) ) as $k ) {
			if ( isset( $j[ $k ] ) ) {
				$out[ $k ] = (bool) $j[ $k ];
			}
		}
		$texts = array(
			'model'  => '~^[A-Za-z0-9][A-Za-z0-9 ()+.,_/-]{0,39}\z~',   // the camera's name as the file itself gives it
			'codec'  => '/^[a-z0-9]{4}\z/',
			'frame'  => '/^\d{2,5}x\d{2,5}\z/',
			'format' => '/^[A-Za-z0-9 ()_.]{1,32}\z/',
		);
		foreach ( $texts as $k => $shape ) {
			if ( is_string( $j[ $k ] ?? null ) && preg_match( $shape, $j[ $k ] ) ) {
				$out[ $k ] = $j[ $k ];
			}
		}
		$out['sound'] = 'spatial_video' === $kind && ! empty( $j['sound'] );   // a photo never carries sound, whatever the page says
		return $out;
	}

	/** The file's own time, 'Y-m-d H:i:s'; '' for anything else, an impossible date included. */
	private static function clean_when( $v ): string {
		if ( ! is_string( $v ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\z/', $v, $t ) ) {
			return '';
		}
		$ok = $t[1] >= 1990 && $t[1] <= 2100 && checkdate( (int) $t[2], (int) $t[3], (int) $t[1] ) && $t[4] < 24 && $t[5] < 60 && $t[6] < 60;
		return $ok ? $v : '';
	}

	private static function clean_deg( $v, int $max ): ?float {
		return is_scalar( $v ) && is_numeric( $v ) && abs( (float) $v ) <= $max && 0.0 !== (float) $v ? round( (float) $v, 7 ) : null;
	}

	/* ─────────────────────────────────────────────── the item the page is given */

	/** zml_shape_item()'s 3D part: a grant to play or open the file, and what it holds. No grant for anyone excluded. */
	public static function shape( array $item, array $m, int $viewer ): array {
		$type = (string) ( $m['media_type'] ?? '' );
		if ( ! self::is_3d_type( $type ) ) {
			return $item;
		}
		$meta = json_decode( (string) ( $m['meta_json'] ?? '' ), true );
		$d3   = is_array( $meta ) && is_array( $meta['d3'] ?? null ) ? $meta['d3'] : array();
		$key  = self::excluded( $viewer ) ? '' : (string) ( $d3['key'] ?? '' );
		$item['can_rotate'] = false;   // the picture is only a preview: turning it, or drawing on it, would not touch the file
		$item['can_mark']   = false;
		$item['is_video']   = false;
		if ( 'spatial_video' === $type ) {
			$play = self::grant( $key );
			if ( '' !== $play ) {
				$item['is_video']    = true;
				$item['file_url']    = $play;
				$item['duration_ms'] = (int) ( $d3['duration_ms'] ?? 0 );
			}
		}
		$item['d3'] = array(
			'kind'  => $type,
			'label' => self::label( $type, $d3 ),
			'flat'  => self::is_flat( $type, $d3 ),
			'size'  => (int) ( $d3['n'] ?? 0 ),
			'open'  => self::grant( $key, true, (string) ( $m['filename'] ?? 'file' ) ),
		);
		return $item;
	}

	private static function number( $v, int $places = 0 ): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'number' ) ? ZDZ_Business_Profile::number( $v, $places ) : number_format( (float) $v, $places );
	}

	private static function size_text( int $bytes ): string {
		if ( $bytes < 1048576 ) {
			/* translators: %s: a number of kilobytes */
			return sprintf( __( '%s KB', 'zorderz' ), self::number( max( 1, round( $bytes / 1024 ) ) ) );
		}
		/* translators: %s: a number of megabytes */
		return sprintf( __( '%s MB', 'zorderz' ), self::number( $bytes / 1048576, $bytes >= 104857600 ? 0 : 1 ) );
	}

	/**
	 * A photo or a video that was added though there is no 3D in it: one view, and no depth. The page read that in the file and
	 * says so ('flat'). One that it could not read is not called flat.
	 */
	public static function is_flat( string $type, array $d3 ): bool {
		return in_array( $type, array( 'spatial_video', 'spatial_photo' ), true ) && ! empty( $d3['flat'] );
	}

	/** One plain line: what the file holds. */
	public static function label( string $type, array $d3 ): string {
		$both   = (int) ( $d3['views'] ?? 0 ) >= 2;
		$points = (int) ( $d3['points'] ?? 0 );
		$flat   = self::is_flat( $type, $d3 );
		if ( $flat ) {
			$bits = array( 'spatial_photo' === $type ? __( 'Flat photo, no 3D in it', 'zorderz' ) : __( 'Flat video, one view', 'zorderz' ) );
		} elseif ( 'spatial_photo' === $type ) {
			$bits = array( $both ? __( '3D photo, both pictures', 'zorderz' ) : ( ! empty( $d3['depth'] ) ? __( '3D photo, with depth', 'zorderz' ) : __( '3D photo (no second picture found)', 'zorderz' ) ) );
		} elseif ( 'spatial_video' === $type ) {
			$bits = array( $both ? __( '3D video, both eyes', 'zorderz' ) : __( '3D video (one view found)', 'zorderz' ) );
		} else {
			/* translators: %s: a number of points */
			$bits = array( $points > 0 ? sprintf( _n( '3D scan, %s point', '3D scan, %s points', $points, 'zorderz' ), self::number( $points ) ) : __( '3D scan', 'zorderz' ) );
		}
		$apart = round( (float) ( $d3['baseline_mm'] ?? 0 ), 1 );
		if ( $apart > 0 && ! $flat ) {   // with one view it measures nothing
			/* translators: %s: a number of millimetres */
			$bits[] = sprintf( __( 'lenses %s mm apart', 'zorderz' ), self::number( $apart, floor( $apart ) === $apart ? 0 : 1 ) );
		}
		if ( ! empty( $d3['model'] ) ) {
			$bits[] = (string) $d3['model'];
		}
		if ( (int) ( $d3['n'] ?? 0 ) > 0 ) {
			$bits[] = self::size_text( (int) $d3['n'] );
		}
		return implode( ' · ', $bits );
	}

	/* ─────────────────────────────────────────────────────────────── deleting */

	/**
	 * WordPress deletes a 3D row's preview: the stored file goes too, 30 days later, so a mistaken delete, or a cleaner
	 * taking a preview it thinks is unused, can be put right in that time.
	 */
	public static function on_delete_attachment( $att_id ): void {
		$key = function_exists( 'get_post_meta' ) ? (string) get_post_meta( (int) $att_id, self::KEY_META, true ) : '';
		if ( '' !== $key && preg_match( self::KEY_RE, $key ) ) {
			self::queue_delete( $key, time() + self::HOLD );
		}
	}

	private static function queue_delete( string $key, int $due ): void {
		$o = self::DELQ . md5( $key );
		$q = self::row_value( $o );
		if ( is_array( $q ) ) {
			$q['due'] = min( (int) ( $q['due'] ?? $due ), $due );
			update_option( $o, $q, false );
		} else {
			add_option( $o, array( 'k' => $key, 'due' => $due, 'tries' => 0 ), '', false );
		}
	}

	/**
	 * Does something here still stand for this stored file? 'preview' (a preview carries the key, one in the trash too: it
	 * can come back), 'row' (only its row in the media store does, or it cannot be told), or '' (nothing does).
	 */
	public static function key_use( string $key ): string {
		$ids = get_posts( array(
			'post_type'        => 'attachment',
			'post_status'      => array( 'inherit', 'private', 'publish', 'trash' ),
			'fields'           => 'ids',
			'numberposts'      => 1,
			'meta_key'         => self::KEY_META,
			'meta_value'       => $key,
			'no_found_rows'    => true,
			'suppress_filters' => true,
		) );
		if ( ! empty( $ids ) ) {
			return 'preview';
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! class_exists( 'ZDZ_User_Media' ) || ! defined( 'ZDZ_User_Media::TABLE' ) ) {
			return 'row';   // the media store is not here to ask: keep the file, look again later
		}
		$t  = $wpdb->prefix . ZDZ_User_Media::TABLE;
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE source_ref = %s LIMIT 1", '3d:' . $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
		return $id || '' !== (string) $wpdb->last_error ? 'row' : '';   // a failed lookup is not "no row"
	}

	/** An option's value from the table itself: a persistent object cache can wrongly say that a new row is not there. */
	private static function row_value( string $name ) {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return null === $v ? null : maybe_unserialize( $v );
	}

	/** @return array<int,array{id:int,name:string,value:mixed}> The options with this prefix after option_id $after, oldest first. */
	private static function rows( string $prefix, int $limit, int $after = 0 ): array {
		global $wpdb;
		$got = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id LIMIT %d", $wpdb->esc_like( $prefix ) . '%', $after, $limit ), ARRAY_A );
		$out = array();
		foreach ( $got as $r ) {
			$out[] = array( 'id' => (int) $r['option_id'], 'name' => (string) $r['option_name'], 'value' => maybe_unserialize( $r['option_value'] ) );
		}
		return $out;
	}

	/** The daily pass runs only where the gateway is set up. */
	public static function ensure_daily(): void {
		$due = wp_next_scheduled( self::CRON );
		if ( self::configured() ) {
			if ( ! $due ) {
				wp_schedule_event( time() + 3600, 'daily', self::CRON );
			}
		} elseif ( $due ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
	}

	/**
	 * Once a day: deletes that are due (never a file something here still stands for), and uploads begun two days ago and
	 * never saved. At most about 20 seconds and 200 requests a run; it stops at the first answer that says every other
	 * request would fail too, and reads on past deletes not due yet, so that none behind them waits for ever.
	 */
	public static function daily(): void {
		if ( ! self::configured() || self::staging() ) {
			return;
		}
		$t0    = microtime( true );
		$calls = 0;
		$after = 0;
		while ( $calls < 200 && microtime( true ) - $t0 < 20 ) {
			$page = self::rows( self::DELQ, 200, $after );
			if ( ! $page ) {
				break;
			}
			foreach ( $page as $r ) {
				$after = $r['id'];
				$q     = $r['value'];
				$key   = is_array( $q ) && is_string( $q['k'] ?? null ) ? $q['k'] : '';
				if ( ! preg_match( self::KEY_RE, $key ) ) {
					delete_option( $r['name'] );
					continue;
				}
				if ( (int) ( $q['due'] ?? 0 ) > time() ) {
					continue;
				}
				$use = self::key_use( $key );
				if ( 'preview' === $use ) {   // put back in the meantime: kept
					delete_option( $r['name'] );
					continue;
				}
				if ( 'row' === $use ) {   // its preview went alone and the item lives: looked at again in 30 days, so that the
					$q['due'] = time() + self::HOLD;   // file goes when the item does, with no preview left to say so
					update_option( $r['name'], $q, false );
					continue;
				}
				if ( $calls >= 200 || microtime( true ) - $t0 >= 20 ) {
					break 2;
				}
				$calls++;
				$res = self::gate_call( array( 'op' => 'delete', 'k' => $key ), 6 );
				if ( $res['ok'] ) {
					delete_option( $r['name'] );
					continue;
				}
				$q['tries'] = (int) ( $q['tries'] ?? 0 ) + 1;
				update_option( $r['name'], $q, false );
				if ( in_array( $res['error'] ?? '', array( 'unreachable', 'unauthorized', 'not_configured' ), true ) ) {
					break 2;   // the gateway is down or does not know this site: the rest wait for tomorrow
				}
			}
		}
		$after = 0;
		while ( microtime( true ) - $t0 < 25 ) {
			$page = self::rows( self::PENDING, 500, $after );
			if ( ! $page ) {
				break;
			}
			foreach ( $page as $r ) {
				$after = $r['id'];
				$pen   = $r['value'];
				$key   = is_array( $pen ) && is_string( $pen['k'] ?? null ) ? $pen['k'] : '';
				if ( ! preg_match( self::KEY_RE, $key ) ) {
					delete_option( $r['name'] );
					continue;
				}
				if ( time() - (int) ( $pen['t'] ?? 0 ) <= self::ORPHAN_AFTER ) {
					continue;
				}
				delete_option( $r['name'] );
				if ( '' === self::key_use( $key ) ) {   // never saved: its file, if it was finished, goes at the next pass
					self::queue_delete( $key, time() );
				}
			}
		}
	}

	/* ─────────────────────────────────── the page: Zorderz → 3D uploads */

	public static function admin_menu(): void {
		$parent = menu_page_url( 'zdz-core-settings', false ) ? 'zdz-core-settings' : 'options-general.php';
		add_submenu_page( $parent, __( '3D uploads', 'zorderz' ), __( '3D uploads', 'zorderz' ), self::CAP, self::SLUG, array( __CLASS__, 'admin_page' ) );
	}

	/** Where the address comes from, when it cannot be typed on this page: 'constant', 'credentials', or '' (typed here). */
	private static function url_kept(): string {
		return '' !== self::constant_text( 'ZDZ_MEDIA_GATE_URL' ) ? 'constant' : ( self::managed() ? 'credentials' : '' );
	}

	/** @return string '' (nothing sent), saved, bad_url (nothing changed) or refused. */
	public static function handle_post( array $p ): string {
		if ( ! isset( $p['zml_3d_save'] ) ) {
			return '';
		}
		$nonce = is_string( $p['_zml_3d'] ?? null ) ? $p['_zml_3d'] : '';
		$mode  = $p['mode'] ?? null;
		if ( ! current_user_can( self::CAP ) || ! wp_verify_nonce( $nonce, 'zml_3d_save' ) || ! is_string( $mode ) || ! in_array( $mode, self::MODES, true ) ) {
			return 'refused';
		}
		if ( '' === self::url_kept() ) {
			$url = $p['gate_url'] ?? '';
			$url = is_string( $url ) ? rtrim( trim( $url ), '/' ) : '?';
			if ( '' !== $url && ! self::valid_url( $url ) ) {
				return 'bad_url';
			}
			update_option( self::URL_OPTION, $url, false );
		}
		update_option( self::MODE_OPTION, $mode, false );
		self::flush();
		return 'saved';
	}

	public static function admin_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$notice = self::handle_post( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() checks the capability and the nonce before it reads anything
		self::render( $notice, self::health(), self::configured() ? self::gate_call( array( 'op' => 'stats' ), 10 ) : array( 'ok' => false ) );
	}

	public static function render( string $notice, array $health, array $stats ): void {
		$mode  = self::mode();
		$kept  = self::url_kept();
		$yes   = __( 'yes', 'zorderz' );
		$no    = __( 'not set', 'zorderz' );
		$ready = is_array( $health['ready'] ?? null ) ? $health['ready'] : array();
		$parts = array(
			'bucket'        => __( 'bucket', 'zorderz' ),
			'gate_secret'   => __( 'signing secret', 'zorderz' ),
			'kek'           => __( 'master key', 'zorderz' ),
			'origins'       => __( 'this site\'s address', 'zorderz' ),
			'mirror_secret' => __( 'mirror secret', 'zorderz' ),
		);
		$on_gate = array();
		foreach ( $parts as $k => $label ) {
			$on_gate[] = $label . ': ' . ( ! empty( $ready[ $k ] ) ? $yes : $no );
		}
		$url    = self::gate_url();
		$print  = self::fingerprint();
		$held   = count( self::rows( self::DELQ, 1000 ) );
		$stored = '-';
		if ( ! empty( $stats['ok'] ) ) {
			$files = (int) ( $stats['objects'] ?? 0 );
			/* translators: 1: a number of files 2: a size in gigabytes */
			$stored = sprintf( _n( '%1$s file, %2$s GB', '%1$s files, %2$s GB', $files, 'zorderz' ), self::number( $files ), self::number( (float) ( $stats['bytes'] ?? 0 ) / 1073741824, 2 ) )
				. ( ! empty( $stats['partial'] ) ? ' ' . __( '(counted in part)', 'zorderz' ) : '' );
		}
		$rows = array(
			array( __( 'The gateway\'s address', 'zorderz' ), '' === $url ? __( 'Not set', 'zorderz' ) : $url . ( 'constant' === $kept ? ' (wp-config.php)' : '' ) ),
			/* translators: %s: the first characters of a checksum */
			array( __( 'The signing secret', 'zorderz' ), '' !== $print ? sprintf( __( 'Set (fingerprint %s)', 'zorderz' ), $print ) : __( 'Not set: type it on Zorderz → Credentials (Media gateway), or define ZDZ_MEDIA_GATE_SECRET in wp-config.php', 'zorderz' ) ),
			/* translators: %s: a version number */
			array( __( 'The gateway answers', 'zorderz' ), ! empty( $health['ok'] ) ? sprintf( __( 'Yes, version %s', 'zorderz' ), (string) ( $health['version'] ?? '?' ) ) : __( 'No', 'zorderz' ) ),
			array( __( 'Set on the gateway', 'zorderz' ), empty( $health['ok'] ) ? '-' : implode( ' · ', $on_gate ) ),
			array( __( 'Stored', 'zorderz' ), $stored ),
			/* translators: %s: a number of files */
			array( __( 'Deleted, kept for 30 days', 'zorderz' ), $held ? sprintf( __( '%s (each leaves the storage 30 days after it was deleted here)', 'zorderz' ), self::number( $held ) ) : __( 'None', 'zorderz' ) ),
		);
		$said = array(
			'saved'   => array( 'success', __( 'Saved.', 'zorderz' ) ),
			'bad_url' => array( 'error', __( 'The gateway\'s address must start with https:// and hold no question mark. Nothing was changed.', 'zorderz' ) ),
			'refused' => array( 'error', __( 'That did not go through. Reload the page and try again.', 'zorderz' ) ),
		);

		echo '<div class="wrap zml-3d"><h1>' . esc_html__( '3D uploads', 'zorderz' ) . '</h1>';
		if ( isset( $said[ $notice ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $said[ $notice ][0] ) . '"><p>' . esc_html( $said[ $notice ][1] ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Spatial photos, spatial videos and 3D scans, added in Media with Add 3D. Each file goes from the phone straight to your own store through the media gateway, which seals it there; WordPress keeps only a small preview picture. A photo never carries sound; a video keeps its own. The people who may see a photo added in Media may see a 3D file added there.', 'zorderz' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:780px"><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><th scope="row" style="width:240px">' . esc_html( $r[0] ) . '</th><td>' . esc_html( $r[1] ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<form method="post" style="margin-top:18px">';
		wp_nonce_field( 'zml_3d_save', '_zml_3d' );
		echo '<h2>' . esc_html__( 'Who may add 3D files', 'zorderz' ) . '</h2>';
		$modes = array(
			'off'    => __( 'Off (nobody)', 'zorderz' ),
			'owners' => __( 'Administrators only (for testing)', 'zorderz' ),
			'team'   => __( 'Everyone who uses the app', 'zorderz' ),
		);
		foreach ( $modes as $v => $label ) {
			echo '<p><label><input type="radio" name="mode" value="' . esc_attr( $v ) . '"' . checked( $mode, $v, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		if ( 'off' !== $mode && ! self::configured() ) {
			echo '<p><em>' . esc_html__( 'Nobody sees Add 3D until the address and the secret are both set.', 'zorderz' ) . '</em></p>';
		} elseif ( 'off' !== $mode && self::staging() ) {
			echo '<p><em>' . esc_html__( 'This is a staging copy: nobody can add 3D files here, and nothing is deleted from the storage.', 'zorderz' ) . '</em></p>';
		}
		echo '<h2>' . esc_html__( 'The gateway\'s address', 'zorderz' ) . '</h2>';
		if ( '' === $kept ) {
			echo '<p><input type="url" name="gate_url" class="regular-text" value="' . esc_attr( (string) get_option( self::URL_OPTION, '' ) ) . '" placeholder="https://zdz-media-gate.example.workers.dev" aria-label="' . esc_attr__( 'The gateway\'s address', 'zorderz' ) . '"></p>';
		} else {
			echo '<p>' . esc_html( 'constant' === $kept ? __( 'Set in wp-config.php (ZDZ_MEDIA_GATE_URL).', 'zorderz' ) : __( 'Kept on Zorderz → Credentials (Media gateway).', 'zorderz' ) ) . '</p>';
		}
		echo '<p><button type="submit" class="button button-primary" name="zml_3d_save" value="1">' . esc_html__( 'Save', 'zorderz' ) . '</button></p></form></div>';
	}
}
