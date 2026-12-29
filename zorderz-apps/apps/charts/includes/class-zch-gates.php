<?php
/**
 * The two doors for private streets, both on the hub's gates_only block (health, gated_customers, gates_outbox; nothing
 * else of the business's records).
 *
 *   charts.gated_customers   a registry read verb. For up to 30 private streets (street key and ZIP code), how many of the
 *                            business's customers live on each, as the hub counted them at its last import: 'few' for 1
 *                            to 4, the number from 5, 0 for none. A small exact count never reaches this site: the hub
 *                            says 'few', and a 1 to 4 that came anyway is read as 'few' here too. For holders of
 *                            Doorhangers or the Route Planner; never the shared device, never an account in Privacy View.
 *                            Kept 6 hours a street.
 *   zdz_charts_gate_codes    a filter: ( null, $uid, $args ). The gate, lockbox, alarm, door and keypad codes written in
 *                            the business's own billing files for homes on private streets. The hub finds the passages
 *                            near a code word and seals each page of them to THIS SITE'S public key (it cannot open them
 *                            itself). Here a page is opened in memory, each code is read with the platform's own reader
 *                            (ZDZ_Sealed::find()), fingerprinted and, on "bring" only, sealed into the platform's vault
 *                            under its street ('street', "<key>|<ZIP>"). The answer holds vault ids, kinds, streets,
 *                            dates and fingerprints: never a code, never a passage. Administrators only, and only for the
 *                            person signed in: action status | check | bring, page by page. It is a filter and not a
 *                            registry verb because it writes, and the registry runs no write from PHP.
 *
 * WHY A FINGERPRINT: so a second import does not file a code twice. It is an HMAC keyed from this site's auth salt, not a
 * plain hash: a plain hash of a 4-digit code is undone by trying 10,000 numbers. It changes when the site's salts do, and
 * so do the vault's codes stop opening; filing them again under the new key is then wanted.
 *
 * WHY THE CODE IS READ FROM THE SPAN'S TAIL with ZDZ_Sealed::normalize(): the reader says where a code is, never what it
 * is. The first tail of its words that normalize() reads is that code. When no tail reads, the words themselves are
 * sealed (ZDZ_Sealed::cut_ids()) and the fingerprint is taken from them.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_Gates {
	const VERB_COUNT  = 'charts.gated_customers';
	const VERB_CODES  = 'zdz_charts_gate_codes';   // the filter's name: its refusals read like a verb's.
	const CALLER      = 'app:zch-gates';
	const MAX_STREETS = 30;           // the hub's own limit.
	const CACHE_S     = 21600;        // the counts change only when the hub imports.
	const WAIT_COUNT  = 8;            // seconds a plan waits for the counts.
	const WAIT_STATUS = 10;           // seconds the page waits to hear what is prepared.
	const WAIT_PAGE   = 30;           // seconds an import waits for one page.
	const MAX_ITEMS   = 400;          // passages read from one page.
	const MAX_TEXT    = 900;          // characters of one passage.
	const MAX_KEY     = 110;          // characters of a street key: with its ZIP code it must fit the vault's place id.
	const MAX_KNOWN   = 50000;
	const FP_LEN      = 24;           // hex characters: 96 bits.
	const LEAST       = 5;            // a count under this is said as 'few'.
	const KINDS       = array( 'gate', 'lockbox', 'alarm', 'door', 'keypad' );   // ZDZ_Sealed::KINDS.

	/** The access block for the hub: the two gate ops and health only. */
	public static function block(): array {
		return ZCH_Door::block( self::CALLER, 'gates_only', array( 'gated_customers', 'gates_outbox' ) );
	}

	public static function descriptors(): array {
		return array(
			self::VERB_COUNT => array(
				'verb'          => self::VERB_COUNT,
				'provider'      => 'charts',
				'app'           => ZCH_APP_ID,
				'tier'          => 'viewer',
				'needs_app'     => false,
				'callback'      => array( __CLASS__, 'count_from_capability' ),
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'chat'          => false,
				'summary'       => 'For Doorhangers and the Route Planner: for up to 30 private streets (street key and ZIP code), how many of the business\'s customers live there: "few" for 1 to 4, the number from 5, 0 for none. Never a name, an address or a figure. For holders of Doorhangers or the Route Planner; never the shared device.',
			),
		);
	}

	/* ── shared ─────────────────────────────────────────────────────────── */

	private static function no( string $verb, string $why, string $msg, bool $denied = false ): array {
		$out = array( 'success' => false, 'verb' => $verb, 'message' => $msg );
		if ( $denied ) {
			$out['denied'] = true;
			$out['reason'] = $why;
		} else {
			$out['error'] = $why;
		}
		return $out;
	}

	/** The refusal for the shared device, an account in Privacy View (named or signed in) and nobody signed in; else null. */
	private static function gate( string $verb, array $args ): ?array {
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( ! empty( $args['is_kiosk'] ) || ZCH_Access::is_kiosk( $uid ) ) {
			return self::no( $verb, 'kiosk', __( 'Not available on the shared device.', 'zorderz' ), true );
		}
		if ( ZCH_Door::privacy_view( $uid ) ) {
			return self::no( $verb, 'privacy_view', __( 'Not available at this access level', 'zorderz' ), true );
		}
		if ( $uid <= 0 ) {
			return self::no( $verb, 'signed_out', __( 'Sign in first.', 'zorderz' ), true );
		}
		return null;
	}

	/** Does this person hold Doorhangers or the Route Planner? */
	public static function holds_canvassing( int $uid ): bool {
		return ( function_exists( 'zdh_user_can_use' ) && zdh_user_can_use( $uid ) ) || ( function_exists( 'zrp_user_can_use' ) && zrp_user_can_use( $uid ) );
	}

	/** The street key as Doorhangers makes it (ZDH_DB::street_key(), and the hub's own), or null. */
	public static function street_key( $k ): ?string {
		if ( ! is_string( $k ) ) {
			return null;
		}
		$k = class_exists( 'ZDH_DB' ) && method_exists( 'ZDH_DB', 'street_key' ) ? (string) ZDH_DB::street_key( $k )
			: (string) preg_replace( '/\s+/', ' ', strtolower( trim( $k ) ) );
		return '' !== $k && strlen( $k ) <= 120 && preg_match( "/^[a-z0-9' \\-]+\\z/", $k ) ? $k : null;
	}

	/**
	 * "<key>|<zip>" => [key, zip] for the streets asked; null when there are none or too many. Every street needs its
	 * five-digit ZIP code and one without is not asked: asked with none, the count would be the sum over its ZIP codes, and
	 * that sum less each of them asked on its own would give away a count under 5.
	 */
	public static function clean_streets( $raw ): ?array {
		if ( ! is_array( $raw ) || ! $raw || count( $raw ) > self::MAX_STREETS ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			$k = self::street_key( $s['street_key'] ?? null );
			$z = is_scalar( $s['zip'] ?? null ) ? (string) preg_replace( '/\D/', '', (string) $s['zip'] ) : '';
			if ( null !== $k && 5 === strlen( $z ) ) {
				$out[ $k . '|' . $z ] = array( $k, $z );
			}
		}
		return $out ? $out : null;
	}

	/* ── customers on a private street ──────────────────────────────────── */

	/** A count as this site passes it on: 'few' for 1 to 4, the number from 5, 0 for none; null for anything else. */
	public static function shown( $n ) {
		if ( 'few' === $n ) {
			return 'few';
		}
		if ( is_int( $n ) || ( is_string( $n ) && ctype_digit( $n ) ) ) {
			$n = (int) $n;
			return $n <= 0 ? 0 : ( $n < self::LEAST ? 'few' : min( $n, 100000 ) );
		}
		return null;
	}

	private static function count_key( string $street ): string {
		return 'zch_gc_' . md5( $street );
	}

	/** The registry callback. $args: streets [{street_key, zip}], plus what ZDZ_Capabilities::invoke() stamps. */
	public static function count_from_capability( array $args ): array {
		$v = self::VERB_COUNT;
		$r = self::gate( $v, $args );
		if ( $r ) {
			return $r;
		}
		$uid = (int) $args['user_id'];
		if ( ! self::holds_canvassing( $uid ) ) {
			return self::no( $v, 'no_app', __( 'Customers on a private street are for people who hold Doorhangers or the Route Planner.', 'zorderz' ), true );
		}
		if ( is_array( $args['streets'] ?? null ) && count( $args['streets'] ) > self::MAX_STREETS ) {
			/* translators: %d: how many streets may be asked at a time */
			return self::no( $v, 'too_many', sprintf( __( 'At most %d streets at a time.', 'zorderz' ), self::MAX_STREETS ) );
		}
		$want = self::clean_streets( $args['streets'] ?? null );
		if ( null === $want ) {
			return self::no( $v, 'no_streets', __( 'Which streets? Give street_key and zip for each.', 'zorderz' ) );
		}
		$out = array();
		$ask = array();
		foreach ( $want as $k => $c ) {
			$hit = self::shown( get_transient( self::count_key( $k ) ) );
			if ( null !== $hit ) {
				$out[ $k ] = $hit;
			} else {
				$ask[ $k ] = $c;
			}
		}
		$ready = true;
		if ( $ask ) {
			if ( ZCH_Hub_Client::backed_off() ) {
				return self::no( $v, 'hub_unavailable', __( 'The Charts hub did not answer a moment ago; try again in a few minutes.', 'zorderz' ) );
			}
			$client = ZCH_Door::client();
			if ( ! $client ) {
				return self::no( $v, 'hub_unavailable', ZCH_Config::local_message() );
			}
			if ( ! ZCH_Store::rate_ok( $uid ) ) {
				return self::no( $v, 'rate_limited', __( 'Too many Charts requests in a minute. Try again shortly.', 'zorderz' ) );
			}
			$streets = array();
			foreach ( $ask as $c ) {
				$streets[] = array( 'street_key' => $c[0], 'zip' => $c[1] );
			}
			$reply = $client->call( 'gated_customers', array( 'access' => self::block(), 'streets' => $streets ), 'wp_' . $uid, wp_date( 'Y-m-d' ), self::WAIT_COUNT );
			$code  = $reply['error']['code'] ?? null;
			ZCH_Store::audit( 'gated_customers', ! empty( $reply['ok'] ), $code, null, $client->last_ms, null, self::CALLER );
			if ( empty( $reply['ok'] ) ) {
				if ( 'hub_unavailable' === $code ) {
					ZCH_Hub_Client::failed();
					return self::no( $v, 'hub_unavailable', __( 'The Charts hub did not answer.', 'zorderz' ) );
				}
				if ( 'forbidden' === $code ) {
					return self::no( $v, 'hub_too_old', __( 'The Charts hub does not count customers on private streets yet.', 'zorderz' ) );
				}
				if ( 'gates_off' === $code ) {
					return self::no( $v, 'hub_off', self::hub_off() );
				}
				return self::no( $v, 'bad_request' === $code ? 'bad_request' : 'hub_error', __( 'Charts could not count customers on those streets.', 'zorderz' ) );
			}
			ZCH_Hub_Client::answered();
			$d     = is_array( $reply['data'] ?? null ) ? $reply['data'] : array();
			$ready = ! empty( $d['ready'] );
			foreach ( $ready && is_array( $d['streets'] ?? null ) ? $d['streets'] : array() as $s ) {
				if ( ! is_array( $s ) || ! is_scalar( $s['street_key'] ?? null ) || ! is_scalar( $s['zip'] ?? null ) ) {
					continue;
				}
				$k = (string) $s['street_key'] . '|' . (string) $s['zip'];
				$n = self::shown( $s['customers'] ?? null );
				if ( isset( $ask[ $k ] ) && null !== $n ) {      // only what was asked, only a count this site passes on.
					$out[ $k ] = $n;
					set_transient( self::count_key( $k ), $n, self::CACHE_S );
				}
			}
		}
		$rows = array();
		foreach ( $want as $k => $c ) {
			if ( array_key_exists( $k, $out ) ) {
				$rows[] = array( 'street_key' => $c[0], 'zip' => $c[1], 'customers' => $out[ $k ] );
			}
		}
		return array( 'success' => true, 'verb' => $v, 'ready' => $ready, 'streets' => $rows );
	}

	/* ── codes from the business's own files ────────────────────────────── */

	private static function is_admin( int $uid ): bool {
		if ( class_exists( 'ZDZ_Capabilities' ) && method_exists( 'ZDZ_Capabilities', 'tier_of' ) ) {
			return 'admin' === ZDZ_Capabilities::tier_of( $uid );
		}
		return function_exists( 'user_can' ) && user_can( $uid, 'manage_options' );
	}

	/** The code a span of the reader's holds: the first tail of its words that normalize() reads; null when none does. */
	public static function code_of( string $words ): ?string {
		if ( ! class_exists( 'ZDZ_Sealed' ) || ! preg_match_all( '/(?<![A-Za-z0-9])(?=[A-Za-z0-9#*])/', $words, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $m[0] as $o ) {
			$c = ZDZ_Sealed::normalize( substr( $words, (int) $o[1] ) );
			if ( null !== $c && '' !== $c ) {
				return (string) $c;
			}
		}
		return null;
	}

	/** A "door" match whose words do not say code, pin, combo or key is a door's size or number, not a code to open it. */
	public static function door_size( string $kind, string $words ): bool {
		return 'door' === $kind && ! preg_match( '/code|pin|combo|key/i', $words );
	}

	/** The codes in one passage: [ [kind, words, code|null], ... ]. */
	public static function codes_in( string $text ): array {
		$out = array();
		if ( ! class_exists( 'ZDZ_Sealed' ) || '' === $text ) {
			return $out;
		}
		foreach ( (array) ZDZ_Sealed::find( $text ) as $h ) {
			$kind  = (string) ( $h[2] ?? '' );
			$words = (string) substr( $text, (int) ( $h[0] ?? 0 ), (int) ( $h[1] ?? 0 ) );
			if ( '' !== $words && in_array( $kind, self::KINDS, true ) && ! self::door_size( $kind, $words ) ) {
				$out[] = array( $kind, $words, self::code_of( $words ) );
			}
		}
		return $out;
	}

	/** The fingerprint of one code on one street: 24 hex characters, keyed from the site's auth salt. */
	public static function fp( string $key, string $zip, string $kind, ?string $code, string $words ): string {
		$salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : '';
		$own  = hash_hmac( 'sha256', 'zorderz gate code fingerprint v1', $salt, true );
		$what = null !== $code ? 'c:' . $code : 'w:' . preg_replace( '/\s+/', ' ', strtolower( trim( $words ) ) );
		return substr( hash_hmac( 'sha256', implode( '|', array( 'gate-code', $key, $zip, $kind, $what ) ), $own ), 0, self::FP_LEN );
	}

	/** One page's passages, checked: { items: [{street_key, zip, street, date, text}], bad: how many were not read }. */
	private static function items_of( string $plain ): ?array {
		$doc = json_decode( $plain, true );
		if ( ! is_array( $doc ) || 1 !== ( $doc['v'] ?? null ) || ! is_array( $doc['items'] ?? null ) ) {
			return null;
		}
		$text = function ( $v ): string {
			return is_scalar( $v ) ? (string) $v : '';
		};
		$ok   = array();
		$bad  = max( 0, count( $doc['items'] ) - self::MAX_ITEMS );
		foreach ( array_slice( $doc['items'], 0, self::MAX_ITEMS ) as $it ) {
			$it = is_array( $it ) ? $it : array();
			$k  = self::street_key( $it['street_key'] ?? null );
			$z  = $text( $it['zip'] ?? '' );
			$t  = $it['text'] ?? null;
			$d  = $text( $it['date'] ?? '' );
			if ( null === $k || $k !== $it['street_key'] || strlen( $k ) > self::MAX_KEY || ! preg_match( '/^\d{5}\z/', $z ) || ! is_string( $t )
				|| '' === $t || strlen( $t ) > self::MAX_TEXT * 4 || mb_strlen( $t ) > self::MAX_TEXT ) {
				$bad++;
				continue;
			}
			$ok[] = array(
				'street_key' => $k,
				'zip'        => $z,
				'text'       => $t,
				'street'     => mb_substr( trim( (string) preg_replace( '/[^\p{L}\p{N} .\'\-]/u', '', $text( $it['street'] ?? '' ) ) ), 0, 120 ),
				'date'       => preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $d ) ? $d : '',
			);
		}
		return array( 'items' => $ok, 'bad' => $bad );
	}

	/**
	 * The filter zdz_charts_gate_codes( null, $uid, $args ): for the person signed in only ($uid must be them: a worker or
	 * another app cannot act in an administrator's name). Answered as codes() answers.
	 */
	public static function codes_filter( $prev, $uid = 0, $args = array() ) {
		if ( null !== $prev ) {
			return $prev;
		}
		$uid = (int) $uid;
		$me  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid <= 0 || $uid !== $me ) {
			return self::no( self::VERB_CODES, 'not_you', __( 'Only for the person signed in.', 'zorderz' ), true );
		}
		$args = is_array( $args ) ? $args : array();
		unset( $args['is_kiosk'] );
		return self::codes( array( 'user_id' => $uid ) + $args );
	}

	private static function hub_off(): string {
		return __( 'Private streets and gate codes are switched off on the Charts hub. They are switched on in the hub\'s own settings.', 'zorderz' );
	}

	/** What the hub's refusal means for the page: [ error, words ]. $page: null while asking what is prepared. */
	private static function refused( string $code, ?int $page ): array {
		if ( 'gates_off' === $code ) {
			return array( 'hub_off', self::hub_off() );
		}
		if ( 'forbidden' === $code || ( 'bad_request' === $code && null === $page ) ) {     // it does not know the op, or the block.
			return array( 'hub_too_old', __( 'The Charts hub does not prepare gate codes yet.', 'zorderz' ) );
		}
		if ( 'bad_request' === $code ) {
			return array( 'no_page', __( 'That page is not there: the codes were prepared again, or have expired. Start again.', 'zorderz' ) );
		}
		if ( 'gates_unreadable' === $code ) {                                               // never "nothing is prepared".
			return array( 'unreadable', __( 'The Charts hub cannot read the gate codes it prepared. Prepare them again on the hub.', 'zorderz' ) );
		}
		if ( 'hub_unavailable' === $code ) {
			return array( 'hub_unavailable', __( 'The Charts hub did not answer.', 'zorderz' ) );
		}
		return array( 'hub_error', __( 'The Charts hub could not hand over the codes.', 'zorderz' ) );
	}

	/** The fingerprints a caller sent: fp => 1 (already filed) or 2 (met earlier in this run). */
	private static function known( array $args ): array {
		$known = array();
		foreach ( array( 'known' => 1, 'seen' => 2 ) as $arg => $kind_of ) {
			foreach ( array_slice( is_array( $args[ $arg ] ?? null ) ? $args[ $arg ] : array(), 0, self::MAX_KNOWN ) as $f ) {
				if ( is_string( $f ) && preg_match( '/^[a-f0-9]{' . self::FP_LEN . '}\z/', $f ) && ! isset( $known[ $f ] ) ) {
					$known[ $f ] = $kind_of;
				}
			}
		}
		return $known;
	}

	/**
	 * $args: user_id; action status | check | bring; for check and bring also page (from 0), made (the preparation the run
	 * began with, as status gave it), known and seen (fingerprints: those already filed, and those met earlier in this
	 * run). status answers { ready, expired, made, expires, pages, counts }; check and bring add { page, passages, read,
	 * not_read, known, on_file, lost, codes }, each code { vault_id, fp, kind, street_key, zip, street, date, digits }
	 * (vault_id 0 on check).
	 */
	public static function codes( array $args ): array {
		$v = self::VERB_CODES;
		$r = self::gate( $v, $args );
		if ( $r ) {
			return $r;
		}
		$uid = (int) $args['user_id'];
		if ( ! self::is_admin( $uid ) ) {
			return self::no( $v, 'not_admin', __( 'Bringing in codes from the billing files is for administrators.', 'zorderz' ), true );
		}
		$action = is_string( $args['action'] ?? null ) ? $args['action'] : '';
		if ( ! in_array( $action, array( 'status', 'check', 'bring' ), true ) ) {
			return self::no( $v, 'bad_request', __( 'Status, check or bring.', 'zorderz' ) );
		}
		$page = null;
		$made = '';
		if ( 'status' !== $action ) {
			if ( ! class_exists( 'ZDZ_Sealed' ) || ! ZDZ_Sealed::can_keep() ) {
				return self::no( $v, 'no_vault', __( 'This site\'s code vault is not ready, so no code is read.', 'zorderz' ) );
			}
			$page = $args['page'] ?? null;
			if ( ! is_int( $page ) || $page < 0 || $page > 10000 ) {
				return self::no( $v, 'bad_request', __( 'Which page?', 'zorderz' ) );
			}
			// A page of any other preparation is not opened: a check and a bring are always of the same one, and nothing is
			// sealed from one that nobody checked.
			$made = is_string( $args['made'] ?? null ) ? $args['made'] : '';
			if ( '' === $made || strlen( $made ) > 40 ) {
				return self::no( $v, 'bad_request', __( 'Which preparation? (the made time status gave)', 'zorderz' ) );
			}
		}
		if ( ZCH_Hub_Client::backed_off() ) {
			return self::no( $v, 'hub_unavailable', __( 'The Charts hub did not answer a moment ago; try again in a few minutes.', 'zorderz' ) );
		}
		$client = ZCH_Door::client();
		if ( ! $client ) {
			return self::no( $v, 'hub_unavailable', ZCH_Config::local_message() );
		}
		$body = array( 'access' => self::block() );
		if ( null !== $page ) {
			$body['page'] = $page;
		}
		$reply = $client->call( 'gates_outbox', $body, 'wp_' . $uid, wp_date( 'Y-m-d' ), null === $page ? self::WAIT_STATUS : self::WAIT_PAGE );
		$code  = $reply['error']['code'] ?? null;
		ZCH_Store::audit( 'gates_outbox', ! empty( $reply['ok'] ), $code, null, $client->last_ms, null, self::CALLER );
		if ( empty( $reply['ok'] ) ) {
			if ( 'hub_unavailable' === $code ) {
				ZCH_Hub_Client::failed();
			}
			list( $why, $words ) = self::refused( is_string( $code ) ? $code : 'hub_error', $page );
			return self::no( $v, $why, $words );
		}
		ZCH_Hub_Client::answered();
		$d    = is_array( $reply['data'] ?? null ) ? $reply['data'] : array();
		$is   = is_string( $d['made'] ?? null ) ? $d['made'] : '';
		$ends = is_string( $d['expires'] ?? null ) ? $d['expires'] : '';
		$head = array(
			'success' => true,
			'verb'    => $v,
			'action'  => $action,
			'ready'   => empty( $d['none'] ),
			'expired' => ! empty( $d['expired'] ),
			'made'    => substr( $is, 0, 25 ),
			'expires' => preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $ends ) ? $ends : '',
			'pages'   => max( 0, (int) ( $d['pages'] ?? 0 ) ),
			'counts'  => array(),
		);
		foreach ( is_array( $d['counts'] ?? null ) ? $d['counts'] : array() as $ck => $cv ) {
			if ( is_string( $ck ) && preg_match( '/^[a-z_]{1,40}\z/', $ck ) && is_int( $cv ) ) {
				$head['counts'][ $ck ] = $cv;
			}
		}
		if ( 'status' === $action ) {
			return $head;
		}
		if ( $is !== $made ) {
			return self::no( $v, 'changed', __( 'The codes were prepared again on the Charts hub. Start again (Check first).', 'zorderz' ) );
		}
		if ( ! is_string( $d['box'] ?? null ) || '' === $d['box'] || ( $d['page'] ?? null ) !== $page ) {
			list( $why, $words ) = self::refused( 'bad_request', $page );
			return self::no( $v, $why, $words );
		}
		$plain  = $client->open_sealed( $d['box'] );
		$parsed = is_string( $plain ) ? self::items_of( $plain ) : null;
		unset( $plain );
		if ( null === $parsed ) {
			return self::no( $v, 'cannot_open', __( 'That page could not be opened with this site\'s key (it was sealed for another key).', 'zorderz' ) );
		}
		return $head + array( 'page' => $page ) + self::file( $parsed, self::known( $args ), 'bring' === $action );
	}

	/**
	 * Every code of one page, once (the newest date), with its fingerprint; sealed into the vault when $bring. Codes already
	 * filed are counted, each once; those met earlier in the same run are passed over.
	 */
	private static function file( array $parsed, array $known, bool $bring ): array {
		$on_file = array();
		$found   = array();
		$read    = 0;
		foreach ( $parsed['items'] as $it ) {
			$codes = self::codes_in( $it['text'] );
			$read += $codes ? 1 : 0;
			foreach ( $codes as $c ) {
				$f = self::fp( $it['street_key'], $it['zip'], $c[0], $c[2], $c[1] );
				if ( isset( $known[ $f ] ) ) {
					if ( 1 === $known[ $f ] ) {
						$on_file[ $f ] = true;
					}
					continue;
				}
				if ( isset( $found[ $f ] ) && $found[ $f ]['date'] >= $it['date'] ) {
					continue;
				}
				$found[ $f ] = array(
					'fp'         => $f,
					'kind'       => $c[0],
					'street_key' => $it['street_key'],
					'zip'        => $it['zip'],
					'street'     => $it['street'],
					'date'       => $it['date'],
					'digits'     => min( 99, null !== $c[2] ? strlen( $c[2] ) : (int) preg_match_all( '/\d/', $c[1] ) ),
					'_code'      => $c[2],
					'_words'     => $c[1],
				);
			}
		}
		$out  = array();
		$lost = 0;
		foreach ( $found as $x ) {
			$id = 0;
			if ( $bring ) {
				$scope = array( 'street', $x['street_key'] . '|' . $x['zip'] );
				$id    = null !== $x['_code'] ? (int) ZDZ_Sealed::seal( $x['kind'], $x['_code'], $scope ) : 0;
				if ( $id <= 0 ) {                                      // a code that does not read bare is kept as its words.
					$cut = ZDZ_Sealed::cut_ids( $x['_words'], $scope );
					$id  = (int) ( $cut['ids'][0] ?? 0 );
				}
				if ( $id <= 0 ) {
					$lost++;
					continue;
				}
			}
			unset( $x['_code'], $x['_words'] );
			$out[] = array( 'vault_id' => $id ) + $x;
		}
		return array(
			'passages' => count( $parsed['items'] ),
			'read'     => $read,
			'not_read' => (int) $parsed['bad'],
			'known'    => count( $on_file ),
			'on_file'  => array_map( 'strval', array_keys( $on_file ) ),
			'lost'     => $lost,
			'codes'    => $out,
		);
	}
}

if ( function_exists( 'add_filter' ) ) {
	add_filter(
		'zdz_register_capabilities',
		function ( $caps ) {
			return array_merge( is_array( $caps ) ? $caps : array(), ZCH_Gates::descriptors() );
		},
		20
	);
	add_filter( 'zdz_charts_gate_codes', array( 'ZCH_Gates', 'codes_filter' ), 10, 3 );
}
