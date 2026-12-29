<?php
/**
 * ZEST_Desk_Billing_FreshBooks - FreshBooks as the document desk's billing system (ZEST_Desk_Billing).
 *
 * It speaks through the platform's one FreshBooks connection (ZDZ_Core_FreshBooks::exchange()): one request at a time,
 * its answer kept, so last_outcome() can say whether a write can have reached FreshBooks. Every rule here errs towards
 * "a person looks":
 *
 *   - no access token, an address that could not be reached (cURL 6 and 7), a sign-in FreshBooks refused, "too many
 *     requests" (429)                                                       -> not sent
 *   - a 4xx that carries FreshBooks' own error (an errno inside response.errors), or input this class will not send -> refused
 *   - everything else: a timeout, a 5xx (a gateway can time out after FreshBooks has written), a 4xx page that is not
 *     FreshBooks', an answer without the document                            -> unknown
 *
 * Nothing here emails anyone: documents are drafts, "mark as sent" is FreshBooks' action_mark_as_sent, a payment is
 * recorded with send_client_notification false.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interface-zest-desk-billing-changes.php';

class ZEST_Desk_Billing_FreshBooks implements ZEST_Desk_Billing, ZEST_Desk_Billing_Changes {

	const DATE = '/\A\d{4}-\d{2}-\d{2}\z/';

	/** FreshBooks' own whole numbers for an estimate's status: 5 Accepted, 6 Invoiced. */
	const STATUS_ACCEPTED = 5;
	const STATUS_INVOICED = 6;

	/** A client's fields as FreshBooks takes them: only these ever go. */
	const CLIENT_FIELDS = array(
		'fname', 'lname', 'organization', 'email', 'mob_phone', 'home_phone', 'bus_phone', 'fax',
		'p_street', 'p_street2', 'p_city', 'p_province', 'p_code', 'p_country',
		's_street', 's_street2', 's_city', 's_province', 's_code', 's_country', 'vat_number', 'note',
	);

	/** @var object What makes one request: ZDZ_Core_FreshBooks, or anything with its exchange() and account(). */
	private $http;

	/** Seconds one request may take (with_timeout()). */
	private $wait = 30;

	/** The last request: stage, code, body, reason, and lost (it answered, without what was asked for). */
	private $last = array( 'stage' => 'idle', 'code' => 0, 'body' => '', 'reason' => '', 'lost' => false );

	/** @param object|null $http Tests: a stand-in with exchange() and account(). */
	public function __construct( $http = null ) {
		$this->http = is_object( $http ) ? $http : new ZDZ_Core_FreshBooks();
	}

	/** Is FreshBooks connected here? */
	public static function connected(): bool {
		return class_exists( 'ZEST_FreshBooks' ) && class_exists( 'ZDZ_Core_FreshBooks' ) && method_exists( 'ZDZ_Core_FreshBooks', 'exchange' ) && ZEST_FreshBooks::is_configured();
	}

	public function name(): string {
		return 'FreshBooks';
	}

	/* ─────────────────────────── the sign-in ─────────────────────────── */

	/** From the platform's token store (ZDZ_Token_Service, options zdz_tok_fb_*), read past any cache. */
	public function sign_in(): array {
		$out = array( 'state' => 'missing', 'expires_at' => 0, 'last' => 0, 'service' => $this->name() );
		if ( ! class_exists( 'ZDZ_Token_Service' ) ) {
			return $out;
		}
		$has = array();
		foreach ( array( 'expires_at', 'last_refresh', 'reauth_needed', 'cooldown_until', 'access_token' ) as $what ) {
			ZEST_Desk_Catchup::fresh_option( 'zdz_tok_fb_' . $what );
			$v            = get_option( 'zdz_tok_fb_' . $what, '' );
			$has[ $what ] = is_scalar( $v ) ? trim( (string) $v ) : '';
		}
		ZEST_Desk_Catchup::fresh_option( 'zdz_core_fb_access_token' );
		$sent              = class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_fb_access_token' ) ? (string) ZDZ_Core_Settings::get_fb_access_token() : '';
		$out['state']      = self::sign_in_state( $has, $sent, time() );
		$out['expires_at'] = max( 0, (int) $has['expires_at'] );
		$out['last']       = max( 0, (int) $has['last_refresh'] );
		return $out;
	}

	/**
	 * What the token store's values mean. Pure. 'reconnect': an administrator has to connect it again. 'due' (the store
	 * renews it by itself, soon): it runs out within five minutes, and it was last renewed more than eleven hours ago or
	 * the token this site sends is not the store's. Tokens are compared, never shown; an unreadable one is not the same.
	 *
	 * @param array  $has  expires_at, last_refresh, reauth_needed, cooldown_until, access_token, each as text.
	 * @param string $sent The token this site sends.
	 */
	public static function sign_in_state( array $has, string $sent, int $now ): string {
		$ends = max( 0, (int) ( $has['expires_at'] ?? 0 ) );
		if ( 'yes' === ( $has['reauth_needed'] ?? '' ) || (int) ( $has['cooldown_until'] ?? 0 ) > $now || 0 === $ends ) {
			return 'reconnect';
		}
		if ( $ends - $now > ZEST_Desk_Catchup::SIGN_IN_DUE_S ) {
			return 'ok';
		}
		$kept = (string) ( $has['access_token'] ?? '' );
		$same = '' !== $kept && '' !== $sent && hash_equals( $kept, $sent );
		return ! $same || $now - max( 0, (int) ( $has['last_refresh'] ?? 0 ) ) > ZEST_Desk_Catchup::SIGN_IN_AGE_S ? 'due' : 'ok';
	}

	/* ─────────────────────────── one request ─────────────────────────── */

	public function with_timeout( int $seconds, callable $fn ) {
		$was        = $this->wait;
		$this->wait = max( 1, min( 30, $seconds ) );
		try {
			return $fn( $this );
		} finally {
			$this->wait = $was;
		}
	}

	/**
	 * One request. The part of the answer named $want (response.result.$want) when it is there and is a list or a
	 * document; else null, and an answer without it counts as lost: a write may have been taken all the same.
	 */
	private function ask( string $method, string $path, string $want, array $query = array(), ?array $data = null, bool $api_version = true ): ?array {
		$this->last = array( 'stage' => 'no_answer', 'code' => 0, 'body' => '', 'reason' => '', 'lost' => false );
		$account    = (string) $this->http->account();
		$r          = (array) $this->http->exchange( $method, '/accounting/account/' . rawurlencode( $account ) . $path, $query, $data, $this->wait, $api_version );
		$this->last = array(
			'stage'  => (string) ( $r['stage'] ?? 'no_answer' ),
			'code'   => (int) ( $r['code'] ?? 0 ),
			'body'   => (string) ( $r['body'] ?? '' ),
			'reason' => (string) ( $r['reason'] ?? '' ),
			'lost'   => false,
		);
		$l = $this->last;
		if ( 'answered' !== $l['stage'] || $l['code'] < 200 || $l['code'] >= 300 ) {
			if ( 'answered' === $l['stage'] || 'GET' !== $method ) {
				// The way, never the query (a search carries an email address), and codes only.
				error_log( 'Zorderz Document desk: FreshBooks ' . $method . ' ' . preg_replace( '#^.*?/(users|estimates|invoices|payments)/#', '$1/', $path ) . ': ' . $l['stage'] . ( $l['code'] ? ' HTTP ' . $l['code'] : '' ) . '.' );
			}
			return null;
		}
		$json  = json_decode( $l['body'], true );
		$found = is_array( $json ) && is_array( $json['response'] ?? null ) && is_array( $json['response']['result'] ?? null )
			? ( '' === $want ? $json['response']['result'] : ( $json['response']['result'][ $want ] ?? null ) ) : null;
		if ( ! is_array( $found ) ) {
			$this->last['lost'] = true;
			return null;
		}
		return $found;
	}

	/** How many pages the last list has. */
	private function pages(): int {
		$json = json_decode( $this->last['body'], true );
		return max( 1, (int) ( $json['response']['result']['pages'] ?? 1 ) );
	}

	/** What this class will not send: nothing left the site, and it counts as refused. */
	private function will_not_send(): void {
		$this->last = array( 'stage' => 'invalid', 'code' => 0, 'body' => '', 'reason' => '', 'lost' => false );
	}

	public function ping( int $timeout ): bool {
		return (bool) $this->with_timeout( $timeout, function () {
			return null !== $this->ask( 'GET', '/users/clients', '', array( 'per_page' => 1 ) );
		} );
	}

	/* ─────────────────────────── what became of it ─────────────────────────── */

	public function last_outcome(): string {
		$l = $this->last;
		switch ( $l['stage'] ) {
			case 'idle':
				return self::OUTCOME_OK;
			case 'no_sign_in':
			case 'sign_in_refused':
				return self::OUTCOME_NOT_SENT;
			case 'invalid':
				return self::OUTCOME_REFUSED;
			case 'answered':
				if ( $l['code'] >= 200 && $l['code'] < 300 ) {
					return $l['lost'] ? self::OUTCOME_UNKNOWN : self::OUTCOME_OK;
				}
				if ( 429 === $l['code'] ) {
					return self::OUTCOME_NOT_SENT;
				}
				return $l['code'] >= 400 && $l['code'] < 500 && 408 !== $l['code'] && self::own_error( $l['body'] ) ? self::OUTCOME_REFUSED : self::OUTCOME_UNKNOWN;
		}
		return 1 === preg_match( '/\A(?:cURL error (?:6|7):|not sent: )/', $l['reason'] ) ? self::OUTCOME_NOT_SENT : self::OUTCOME_UNKNOWN;
	}

	/** Is this FreshBooks' own error, { "response": { "errors": [ { "errno": N } ] } }? A gateway's or a proxy's JSON is not. */
	public static function own_error( string $body ): bool {
		return array() !== self::error_of( $body );
	}

	/** Its first error's codes, each only in the shape of a code: { errno, code?, field? }, or array(). */
	private static function error_of( string $body ): array {
		$json = json_decode( $body, true );
		$list = is_array( $json ) && is_array( $json['response'] ?? null ) ? ( $json['response']['errors'] ?? null ) : null;
		foreach ( is_array( $list ) ? $list : array() as $e ) {
			if ( ! is_array( $e ) || ! is_scalar( $e['errno'] ?? null ) || 1 !== preg_match( '/\A\d{1,9}\z/', (string) $e['errno'] ) ) {
				continue;
			}
			$out = array( 'errno' => (string) $e['errno'] );
			foreach ( array( 'code', 'field' ) as $k ) {
				if ( is_scalar( $e[ $k ] ?? null ) && 1 === preg_match( '/\A[A-Za-z0-9_.\-]{1,40}\z/', (string) $e[ $k ] ) ) {
					$out[ $k ] = (string) $e[ $k ];
				}
			}
			return $out;
		}
		return array();
	}

	public function last_refusal_note(): string {
		if ( self::OUTCOME_REFUSED !== $this->last_outcome() ) {
			return '';
		}
		if ( 'invalid' === $this->last['stage'] ) {
			return 'not sent: invalid';
		}
		$bits = array( 'HTTP ' . $this->last['code'] );
		foreach ( self::error_of( $this->last['body'] ) as $k => $v ) {
			$bits[] = $k . ' ' . $v;
		}
		return implode( ', ', $bits );
	}

	public function last_refusal_sig(): string {
		if ( self::OUTCOME_REFUSED !== $this->last_outcome() || 'answered' !== $this->last['stage'] ) {
			return '';
		}
		return 'HTTP ' . $this->last['code'] . ' errno ' . self::error_of( $this->last['body'] )['errno'];
	}

	public function last_not_found(): bool {
		return 'answered' === $this->last['stage'] && 404 === $this->last['code'] && self::own_error( $this->last['body'] );
	}

	/* ─────────────────────────── shapes ─────────────────────────── */

	/** One of FreshBooks' own ids: a whole number above 0. */
	private static function id_ok( string $id ): bool {
		return 1 === preg_match( '/\A[0-9]{1,18}\z/', $id ) && '' !== ltrim( $id, '0' );
	}

	private static function text( $v ): string {
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/** An amount in minor units, from { amount, code } or a plain number; null when it is none. */
	private static function cents( $v ): ?int {
		$v = is_array( $v ) ? ( $v['amount'] ?? null ) : $v;
		return is_numeric( $v ) ? (int) round( (float) $v * 100 ) : null;
	}

	/** Y-m-d, or ''. */
	private static function ymd( $v ): string {
		$d = is_scalar( $v ) ? (string) $v : '';
		return 1 === preg_match( self::DATE, $d ) ? $d : '';
	}

	/** One of its documents in the shape ZEST_Desk_Billing describes. */
	private static function bill( string $kind, array $d ): array {
		$total = self::cents( $d['amount'] ?? null );
		return array(
			'id'        => self::text( $d['id'] ?? ( $d[ $kind . 'id' ] ?? '' ) ),
			'number'    => self::text( $d[ $kind . '_number' ] ?? '' ),
			'client_id' => self::text( $d['customerid'] ?? '' ),
			'date'      => self::ymd( $d['create_date'] ?? '' ),
			'po'        => is_scalar( $d['po_number'] ?? null ) ? (string) $d['po_number'] : '',
			'total'     => null === $total ? '' : number_format( $total / 100, 2, '.', '' ),
			'status'    => self::status_of( $d ),
			'person'    => trim( self::text( $d['fname'] ?? '' ) . ' ' . self::text( $d['lname'] ?? '' ) ),
			'company'   => self::text( $d['organization'] ?? '' ),
			'gone'      => 1 === (int) ( $d['vis_state'] ?? 0 ),
			'raw'       => $d,
		);
	}

	/** An estimate's status as a whole number; FreshBooks also answers it as a word. 0 when it says none. */
	private static function status_of( array $d ): int {
		$words = array( 'draft' => 1, 'created' => 1, 'sent' => 2, 'viewed' => 3, 'replied' => 4, 'accepted' => 5, 'invoiced' => 6, 'converted' => 6 );
		foreach ( array( 'status', 'display_status', 'ui_status' ) as $k ) {
			$v = $d[ $k ] ?? null;
			if ( is_numeric( $v ) && (int) $v > 0 ) {
				return (int) $v;
			}
			if ( 'status' !== $k && is_string( $v ) && isset( $words[ strtolower( $v ) ] ) ) {
				return $words[ strtolower( $v ) ];
			}
		}
		return 0;
	}

	/* ─────────────────────────── customers ─────────────────────────── */

	/** The Privacy View's own test customers, never a real one's: { id => true }; null when that cannot be told. */
	private static function test_clients(): ?array {
		if ( ! class_exists( 'ZEST_Privacy_View' ) || ! method_exists( 'ZEST_Privacy_View', 'test_client_ids' ) ) {
			return array();
		}
		try {
			return array_fill_keys( array_map( 'strval', (array) ZEST_Privacy_View::test_client_ids() ), true );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	public function find_client( string $email ): array {
		$none  = array( 'state' => 'unknown', 'id' => '' );
		$email = ZEST_FreshBooks::clean_email( $email );
		$test  = self::test_clients();
		if ( '' === $email || null === $test ) {
			return $none;
		}
		$list = $this->ask( 'GET', '/users/clients', 'clients', array( 'search[email]' => $email, 'per_page' => 100 ) );
		if ( null === $list || $this->pages() > 1 ) {
			return $none;
		}
		foreach ( $list as $c ) {
			$id = is_array( $c ) ? self::text( $c['id'] ?? '' ) : '';
			// A deleted one is not theirs any more; an archived one (2) still is.
			if ( ! self::id_ok( $id ) || 1 === (int) ( $c['vis_state'] ?? 0 ) || isset( $test[ $id ] ) ) {
				continue;
			}
			if ( ZEST_FreshBooks::clean_email( self::text( $c['email'] ?? '' ) ) === $email ) {
				return array( 'state' => 'found', 'id' => $id );
			}
		}
		return array( 'state' => 'none', 'id' => '' );
	}

	/** @inheritDoc */
	public function find_client_like( array $fields ): array {
		$plain = static function ( $v ): string {
			$v = trim( (string) preg_replace( '/\s+/u', ' ', self::text( $v ) ) );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $v, 'UTF-8' ) : strtolower( $v );
		};
		$tel   = static function ( $v ): string {
			return substr( (string) preg_replace( '/\D/', '', self::text( $v ) ), -10 );
		};
		$place = static function ( array $c ) use ( $plain ): string {
			return $plain( $c['p_street'] ?? '' ) . '|' . (string) preg_replace( '/[^a-z0-9]/', '', $plain( $c['p_code'] ?? '' ) );
		};
		$none  = array( 'state' => 'none', 'id' => '' );
		$me    = array( $plain( $fields['fname'] ?? '' ), $plain( $fields['lname'] ?? '' ) );
		$phone = $tel( $fields['mob_phone'] ?? '' );
		$test  = self::test_clients();
		if ( '' === $me[0] . $me[1] ) {
			return $none;   // nothing to tell them by
		}
		if ( null === $test ) {
			return array( 'state' => 'unknown', 'id' => '' );
		}
		$ask = array_filter( array( 'search[fname_like]' => trim( self::text( $fields['fname'] ?? '' ) ), 'search[lname_like]' => trim( self::text( $fields['lname'] ?? '' ) ) ), 'strlen' );
		for ( $page = 1; $page <= 2; $page++ ) {
			$list = $this->ask( 'GET', '/users/clients', 'clients', $ask + array( 'per_page' => 100 ) + ( $page > 1 ? array( 'page' => $page ) : array() ) );
			if ( null === $list ) {
				return array( 'state' => 'unknown', 'id' => '' );
			}
			foreach ( $list as $c ) {
				$id = is_array( $c ) ? self::text( $c['id'] ?? '' ) : '';
				if ( ! self::id_ok( $id ) || 1 === (int) ( $c['vis_state'] ?? 0 ) || isset( $test[ $id ] ) || '' !== trim( self::text( $c['email'] ?? '' ) )
					|| array( $plain( $c['fname'] ?? '' ), $plain( $c['lname'] ?? '' ) ) !== $me || $place( $c ) !== $place( $fields ) ) {
					continue;
				}
				$theirs = array_filter( array( $tel( $c['mob_phone'] ?? '' ), $tel( $c['p_street2'] ?? '' ) ), 'strlen' );
				if ( $theirs ? in_array( $phone, $theirs, true ) : strlen( $phone ) < 7 ) {
					return array( 'state' => 'found', 'id' => $id );
				}
			}
			if ( $this->pages() <= $page ) {
				break;
			}
		}
		return $none;
	}

	public function client_state( string $id ): array {
		$none = array( 'state' => 'none', 'id' => '' );
		$test = self::test_clients();
		if ( ! self::id_ok( $id ) || isset( $test[ $id ] ) ) {
			return $none;
		}
		$c = $this->ask( 'GET', '/users/clients/' . $id, 'client' );
		if ( null === $c || null === $test ) {
			return null === $c && $this->last_not_found() ? $none : array( 'state' => 'unknown', 'id' => '' );
		}
		if ( self::text( $c['id'] ?? ( $c['userid'] ?? '' ) ) !== $id ) {
			return array( 'state' => 'unknown', 'id' => '' );
		}
		return 1 === (int) ( $c['vis_state'] ?? 0 ) ? $none : array( 'state' => 'found', 'id' => $id );
	}

	public function create_client( array $fields ): string {
		$client = array();
		foreach ( self::CLIENT_FIELDS as $k ) {
			if ( is_scalar( $fields[ $k ] ?? null ) ) {
				$client[ $k ] = (string) $fields[ $k ];
			}
		}
		$client += array( 'p_country' => self::profile( 'country', 'US' ) );
		// A malformed address refuses the whole client: it goes without one.
		$client['email'] = ZEST_FreshBooks::clean_email( $client['email'] ?? '' );
		if ( '' === $client['email'] ) {
			unset( $client['email'] );
		}
		$made = $this->ask( 'POST', '/users/clients', 'client', array(), array( 'client' => $client ) );
		$id   = null !== $made ? self::text( $made['id'] ?? ( $made['userid'] ?? '' ) ) : '';
		if ( null !== $made && ! self::id_ok( $id ) ) {
			$this->last['lost'] = true;   // it answered without an id: it may have been made
			return '';
		}
		return $id;
	}

	/* ─────────────────────────── documents ─────────────────────────── */

	/** The business's currency, country or language (Business Profile). */
	private static function profile( string $key, string $else ): string {
		$v = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'locale.' . $key, $else ) : $else;
		return is_scalar( $v ) && '' !== trim( (string) $v ) ? trim( (string) $v ) : $else;
	}

	/** Lines as FreshBooks takes them, each with its tax: it adds them up itself. */
	private static function wire_lines( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			$l     = is_array( $l ) ? $l : array();
			$name  = self::text( $l['name'] ?? '' );
			$out[] = array(
				'type'        => 0,
				'name'        => '' !== $name ? (string) $l['name'] : __( 'Item', 'zorderz' ),
				'description' => is_scalar( $l['description'] ?? null ) ? (string) $l['description'] : '',
				'qty'         => (string) ( $l['quantity'] ?? 1 ),
				'unit_cost'   => array( 'amount' => (string) ( $l['unit_price'] ?? '0.00' ), 'code' => self::profile( 'currency', 'USD' ) ),
			) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::wire( $l ) : array() );
		}
		return $out;
	}

	public function create_document( string $kind, array $doc ): ?array {
		$kind   = 'invoice' === $kind ? 'invoice' : 'estimate';
		$client = self::text( $doc['client_id'] ?? '' );
		$po     = self::text( $doc['po'] ?? '' );
		$date   = self::ymd( $doc['date'] ?? '' );
		$terms  = self::text( $doc['terms'] ?? '' );
		// Without its number in the reference field a second try could never find it, so it does not go at all.
		$inside = class_exists( 'ZEST_Tax' ) && ZEST_Tax::has_inside( (array) ( $doc['lines'] ?? array() ) );   // it would add the tax once more
		if ( ! self::id_ok( $client ) || '' === $po || '' === $date || $inside ) {
			$this->will_not_send();
			return null;
		}
		if ( '' === $terms ) {
			$terms = self::text( get_option( 'zest_default_terms', '' ) );   // the business's own; none: none is written
		}
		$wire = array(
			'customerid'    => (int) $client,
			'create_date'   => $date,
			'currency_code' => self::profile( 'currency', 'USD' ),
			'language'      => strtolower( substr( self::profile( 'locale', 'en' ), 0, 2 ) ),
			'terms'         => $terms,
			'notes'         => is_scalar( $doc['notes'] ?? null ) ? (string) $doc['notes'] : '',
			'po_number'     => $po,
			'lines'         => self::wire_lines( (array) ( $doc['lines'] ?? array() ) ),
		);
		/** This filter is documented in class-zest-billing-doc.php: every word on its way to the billing system. */
		$sent = (array) apply_filters( 'zest_billing_outgoing', $wire, $kind, '' );
		// Whatever a filter does to the words, these stay: they are what makes a second try find it and the totals agree.
		if ( ( $sent['po_number'] ?? '' ) !== $po || ( $sent['customerid'] ?? 0 ) !== (int) $client || count( (array) ( $sent['lines'] ?? array() ) ) !== count( $wire['lines'] ) ) {
			$this->will_not_send();
			return null;
		}
		if ( 'invoice' === $kind ) {
			$from = self::text( $doc['estimate_id'] ?? '' );
			if ( self::id_ok( $from ) ) {
				$sent['estimateid'] = (int) $from;
			}
			if ( is_numeric( $doc['due_days'] ?? null ) ) {
				$sent['due_offset_days'] = max( 0, (int) $doc['due_days'] );   // its due_date is worked out from this
			}
		}
		$made = $this->ask( 'POST', '/' . $kind . 's/' . $kind . 's', $kind, array(), array( $kind => $sent ) );
		if ( null === $made ) {
			return null;
		}
		$bill = self::bill( $kind, $made );
		if ( ! self::id_ok( $bill['id'] ) ) {
			$this->last['lost'] = true;
			return null;
		}
		return $bill;
	}

	/**
	 * FreshBooks' search on the reference field is "contains", and it can silently ignore a filter: a document that does
	 * not carry the number means the list cannot say "none". No customer filter, for the same reason.
	 */
	public function find_by_po( string $kind, string $po ): array {
		$kind = 'invoice' === $kind ? 'invoice' : 'estimate';
		$po   = trim( $po );
		if ( '' === $po ) {
			return array( 'state' => 'failed', 'doc' => null );
		}
		$list = $this->ask( 'GET', '/' . $kind . 's/' . $kind . 's', $kind . 's', array( 'search[po_number]' => $po, 'per_page' => 100, 'page' => 1 ) );
		if ( null === $list ) {
			return array( 'state' => 'failed', 'doc' => null );
		}
		$hits    = array();
		$changed = false;
		foreach ( $list as $d ) {
			if ( ! is_array( $d ) ) {
				continue;
			}
			$has = is_scalar( $d['po_number'] ?? null ) ? (string) $d['po_number'] : '';
			if ( false === stripos( $has, $po ) ) {
				return array( 'state' => 'unknown', 'doc' => null );
			}
			if ( 1 === (int) ( $d['vis_state'] ?? 0 ) ) {
				continue;
			}
			if ( trim( $has ) === $po ) {
				$hits[] = $d;
			} else {
				$changed = true;   // it carries the number, changed by hand: perhaps this one
			}
		}
		if ( $this->pages() > 1 ) {
			return array( 'state' => 'failed', 'doc' => null );
		}
		if ( 1 === count( $hits ) && ! $changed ) {
			$bill = self::bill( $kind, $hits[0] );
			return self::id_ok( $bill['id'] ) ? array( 'state' => 'found', 'doc' => $bill ) : array( 'state' => 'unknown', 'doc' => null );
		}
		return array( 'state' => $hits || $changed ? 'unknown' : 'none', 'doc' => null );
	}

	public function find_invoice( string $number ): array {
		$number = trim( $number );
		if ( ! ZDZ_Doc_Number::ok( $number ) ) {
			return array( 'state' => 'unknown', 'doc' => null );
		}
		$list = $this->ask( 'GET', '/invoices/invoices', 'invoices', array( 'search[invoice_number]' => $number, 'per_page' => 100, 'page' => 1 ) );
		if ( null === $list ) {
			return array( 'state' => 'failed', 'doc' => null );
		}
		if ( $this->pages() > 1 ) {
			return array( 'state' => 'unknown', 'doc' => null );
		}
		$hits = array();
		foreach ( $list as $d ) {
			if ( ! is_array( $d ) ) {
				continue;
			}
			if ( self::text( $d['invoice_number'] ?? '' ) !== $number ) {
				return array( 'state' => 'unknown', 'doc' => null );   // the filter was ignored
			}
			if ( 1 !== (int) ( $d['vis_state'] ?? 0 ) ) {
				$hits[] = self::bill( 'invoice', $d );
			}
		}
		if ( 1 === count( $hits ) && self::id_ok( $hits[0]['id'] ) ) {
			return array( 'state' => 'found', 'doc' => $hits[0] );
		}
		return array( 'state' => $hits ? 'unknown' : 'none', 'doc' => null );
	}

	public function estimate( string $id, int $timeout, bool $lines = false ): ?array {
		if ( ! self::id_ok( $id ) ) {
			$this->will_not_send();
			return null;
		}
		return $this->with_timeout( $timeout, function () use ( $id, $lines ) {
			$d = $this->ask( 'GET', '/estimates/estimates/' . $id, 'estimate', $lines ? array( 'include[]' => 'lines' ) : array() );
			return null === $d ? null : self::bill( 'estimate', $d );
		} );
	}

	public function reads_accepted( array $bill ): bool {
		$d = (array) ( $bill['raw'] ?? array() );
		if ( 'accepted' === strtolower( self::text( $d['reply_status'] ?? '' ) ) ) {
			return true;
		}
		foreach ( array( 'display_status', 'ui_status' ) as $k ) {
			if ( in_array( strtolower( self::text( $d[ $k ] ?? '' ) ), array( 'accepted', 'invoiced' ), true ) ) {
				return true;
			}
		}
		return in_array( self::status_of( $d ), array( self::STATUS_ACCEPTED, self::STATUS_INVOICED ), true );
	}

	public function invoice_balance( string $id ): array {
		$none = array( 'state' => 'failed', 'outstanding' => 0, 'date' => '', 'po' => '', 'gone' => false, 'draft' => null );
		if ( ! self::id_ok( $id ) ) {
			$this->will_not_send();
			return $none;
		}
		$inv = $this->ask( 'GET', '/invoices/invoices/' . $id, 'invoice' );
		$owe = null !== $inv ? self::cents( $inv['outstanding'] ?? null ) : null;
		if ( null === $owe ) {
			return $none;
		}
		return array(
			'state'       => 'ok',
			'outstanding' => $owe,
			'date'        => self::ymd( $inv['create_date'] ?? '' ),
			'po'          => is_scalar( $inv['po_number'] ?? null ) ? (string) $inv['po_number'] : '',
			'gone'        => 1 === (int) ( $inv['vis_state'] ?? 0 ),
			'draft'       => self::draft_of( $inv ),
		);
	}

	/**
	 * Still a draft? true or false only from a state that says so. A payment changes what FreshBooks shows ("paid",
	 * "partial") whether the invoice was ever sent or not, so those answer null.
	 */
	public static function draft_of( array $inv ): ?bool {
		$word = is_string( $inv['v3_status'] ?? null ) ? strtolower( trim( $inv['v3_status'] ) ) : '';
		if ( '' !== $word ) {
			return 'draft' === $word ? true : ( in_array( $word, array( 'sent', 'viewed', 'overdue', 'disputed' ), true ) ? false : null );
		}
		$s = is_numeric( $inv['status'] ?? null ) ? (int) $inv['status'] : 0;
		return 1 === $s ? true : ( in_array( $s, array( 2, 3 ), true ) ? false : null );
	}

	/**
	 * Off only when the list is there, holds at least one reminder, and every one of them is plainly switched off. An
	 * empty list is "on": reminders can be kept for the whole account, and FreshBooks would then write to the customer.
	 */
	public function invoice_reminders( string $id ): array {
		if ( ! self::id_ok( $id ) ) {
			$this->will_not_send();
			return array( 'state' => 'unknown', 'why' => '' );
		}
		$inv = $this->ask( 'GET', '/invoices/invoices/' . $id, 'invoice', array( 'include[]' => 'late_reminders' ) );
		if ( null === $inv ) {
			return self::OUTCOME_REFUSED === $this->last_outcome() ? array( 'state' => 'on', 'why' => 'refused' ) : array( 'state' => 'unknown', 'why' => '' );
		}
		if ( self::text( $inv['id'] ?? ( $inv['invoiceid'] ?? $id ) ) !== $id ) {
			return array( 'state' => 'unknown', 'why' => '' );
		}
		$list = $inv['late_reminders'] ?? null;
		if ( ! is_array( $list ) || ! $list ) {
			return array( 'state' => 'on', 'why' => is_array( $list ) ? 'empty' : 'absent' );
		}
		foreach ( $list as $r ) {
			if ( ! is_array( $r ) || ! array_key_exists( 'enabled', $r ) || ! in_array( $r['enabled'], array( false, 0, '0', 'false' ), true ) ) {
				return array( 'state' => 'on', 'why' => 'enabled' );
			}
		}
		return array( 'state' => 'off', 'why' => '' );
	}

	/* ─────────────────────────── changes to a document ─────────────────────────── */

	/** One PUT of $fields on one document: the document as it answered, when it is this one. */
	private function put( string $kind, string $id, array $fields, bool $api_version = true ): ?array {
		$d = $this->ask( 'PUT', '/' . $kind . 's/' . $kind . 's/' . $id, $kind, array(), array( $kind => $fields ), $api_version );
		if ( null === $d ) {
			return null;
		}
		$bill = self::bill( $kind, $d );
		if ( '' !== $bill['id'] && $bill['id'] !== $id ) {
			$this->last['lost'] = true;   // another document's answer says nothing of this one
			return null;
		}
		return $bill;
	}

	/** Setting the same reference twice is harmless, so a caller may try again after anything but a clear answer. */
	public function set_po( string $kind, string $id, string $po, string $date ): array {
		$kind = 'invoice' === $kind ? 'invoice' : 'estimate';
		$po   = trim( $po );
		if ( ! self::id_ok( $id ) || '' === $po || strlen( $po ) > 100 ) {
			$this->will_not_send();
			return array( 'ok' => false, 'doc' => null );
		}
		$bill = $this->put( $kind, $id, array( 'po_number' => $po ) + ( '' !== self::ymd( $date ) ? array( 'create_date' => $date ) : array() ) );
		return array( 'ok' => null !== $bill && ( ! array_key_exists( 'po_number', $bill['raw'] ) || trim( $bill['po'] ) === $po ), 'doc' => $bill );
	}

	public function mark_sent( string $id ): array {
		if ( ! self::id_ok( $id ) ) {
			$this->will_not_send();
			return array( 'ok' => false, 'doc' => null );
		}
		$bill = $this->put( 'invoice', $id, array( 'action_mark_as_sent' => true ) );
		return array( 'ok' => null !== $bill, 'doc' => $bill );
	}

	/**
	 * FreshBooks documents no "mark as accepted" for estimates; it takes the status as its word and, on some accounts, as
	 * its number. Each try is read back, and only what it then says counts.
	 */
	public function mark_accepted( string $id ): array {
		$out = array( 'verified' => false, 'read_back' => false, 'answered' => false, 'put_ok' => false, 'sent_unclear' => false, 'refused' => false, 'gone' => false, 'date' => '' );
		if ( ! self::id_ok( $id ) ) {
			$this->will_not_send();
			return $out;
		}
		$seen = function ( ?array $bill, bool $write ) use ( &$out ): void {
			$l                = $this->last;
			$o                = $this->last_outcome();
			$out['answered']  = $out['answered'] || $l['code'] > 0;
			$out['gone']      = $out['gone'] || $this->last_not_found();
			$out['date']      = null !== $bill && '' !== $bill['date'] ? $bill['date'] : $out['date'];
			$out['read_back'] = $out['read_back'] || ( ! $write && null !== $bill );
			if ( $write ) {
				$out['put_ok']       = $out['put_ok'] || self::OUTCOME_OK === $o;
				$out['refused']      = $out['refused'] || ( self::OUTCOME_REFUSED === $o && 401 !== $l['code'] );
				$out['sent_unclear'] = $out['sent_unclear'] || ( self::OUTCOME_UNKNOWN === $o && 401 !== $l['code'] );   // a 401: refused before doing anything
			}
		};
		foreach ( array( 'accepted', self::STATUS_ACCEPTED ) as $status ) {
			$seen( $this->put( 'estimate', $id, array( 'ui_status' => $status ) ), true );
			$now = $this->estimate( $id, $this->wait, true );
			$seen( $now, false );
			if ( null !== $now && $this->reads_accepted( $now ) ) {
				$out['verified'] = true;
				break;
			}
		}
		return $out;
	}

	/**
	 * A write can move a document's date to today. Its own date is put back with a date-only write, and once more without
	 * the Api-Version header; nothing else is ever written here.
	 */
	public function keep_date( string $kind, string $id, string $want, string $got, ?callable $may_write = null ): array {
		$kind = 'invoice' === $kind ? 'invoice' : 'estimate';
		if ( ! self::id_ok( $id ) || '' === self::ymd( $want ) || '' === self::ymd( $got ) ) {
			return array( 'state' => 'unknown', 'got' => self::ymd( $got ) );
		}
		if ( $got === $want ) {
			return array( 'state' => 'held', 'got' => $got );
		}
		$at = $got;
		foreach ( array( true, false ) as $api_version ) {
			if ( null !== $may_write && ! $may_write() ) {
				return array( 'state' => 'no_time', 'got' => $at );
			}
			$bill = $this->put( $kind, $id, array( 'create_date' => $want ), $api_version );
			$at   = null !== $bill && '' !== $bill['date'] ? $bill['date'] : $at;
			if ( $at === $want ) {
				error_log( 'Zorderz Document desk: ' . $kind . ' ' . $id . ' had its date moved to ' . $got . '; put back to ' . $want . '.' );
				return array( 'state' => 'fixed', 'got' => $at );
			}
		}
		error_log( 'Zorderz Document desk: ' . $kind . ' ' . $id . ' had its date moved from ' . $want . ' to ' . $got . ', and it was not taken back.' );
		return array( 'state' => 'moved', 'got' => $at );
	}

	/* ─────────────────────────── payments ─────────────────────────── */

	public function find_payment( string $invoice_id, string $marker, int $cents, array $seen = array(), string $since = '', string $made_id = '' ): array {
		$failed = array( 'state' => 'failed', 'id' => '', 'date' => '' );
		$cut    = strrpos( $marker, 'p_' );
		if ( ! self::id_ok( $invoice_id ) || strlen( $marker ) < 6 || false === $cut ) {
			return $failed;
		}
		$ours = substr( $marker, 0, $cut + 2 );   // what every payment of the desk's carries
		$list = $this->ask( 'GET', '/payments/payments', 'payments', array( 'search[invoiceid]' => $invoice_id, 'per_page' => 100, 'page' => 1 ) );
		if ( null === $list ) {
			return $failed;
		}
		$seen  = array_map( 'strval', $seen );
		$since = self::ymd( $since );
		$found = null;
		$twin  = null;
		foreach ( $list as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			if ( self::text( $p['invoiceid'] ?? '' ) !== $invoice_id ) {
				return $failed;   // not filtered by invoice: it cannot say "none"
			}
			if ( 1 === (int) ( $p['vis_state'] ?? 0 ) ) {
				continue;
			}
			$id   = self::text( $p['id'] ?? ( $p['paymentid'] ?? '' ) );
			$note = is_scalar( $p['note'] ?? null ) ? (string) $p['note'] : '';
			$date = self::ymd( $p['date'] ?? '' );
			if ( null === $found && ( 1 === preg_match( '/' . preg_quote( $marker, '/' ) . '(?![a-z0-9])/', $note ) || ( '' !== $made_id && $id === $made_id ) ) ) {
				$found = array( 'state' => 'found', 'id' => $id, 'date' => $date );
				continue;
			}
			if ( false !== strpos( $note, $ours ) || in_array( $id, $seen, true ) || ( '' !== $since && '' !== $date && $date < $since ) ) {
				continue;   // another of the desk's; one a person has seen; one that was there long before
			}
			if ( null === $twin && self::cents( $p['amount'] ?? null ) === $cents ) {
				$twin = array( 'state' => 'twin', 'id' => $id, 'date' => $date );
			}
		}
		if ( null !== $found ) {
			return $found;
		}
		if ( $this->pages() > 1 ) {
			return $failed;
		}
		return null !== $twin ? $twin : array( 'state' => 'none', 'id' => '', 'date' => '' );
	}

	public function create_payment( string $invoice_id, string $amount, string $date, string $type, string $note ): ?array {
		if ( ! self::id_ok( $invoice_id ) || 1 !== preg_match( '/\A\d+(?:\.\d{1,2})?\z/', $amount ) || '' === self::ymd( $date ) || '' === trim( $note ) ) {
			$this->will_not_send();
			return null;
		}
		$made = $this->ask( 'POST', '/payments/payments', 'payment', array(), array( 'payment' => array(
			'invoiceid'                => (int) $invoice_id,
			'amount'                   => array( 'amount' => $amount, 'code' => self::profile( 'currency', 'USD' ) ),
			'date'                     => $date,
			'type'                     => $type,
			'note'                     => $note,
			'send_client_notification' => false,
		) ) );
		$id = null !== $made ? self::text( $made['id'] ?? ( $made['paymentid'] ?? '' ) ) : '';
		if ( null === $made || ! self::id_ok( $id ) ) {
			$this->last['lost'] = $this->last['lost'] || null !== $made;
			return null;
		}
		return array( 'id' => $id );
	}
}
