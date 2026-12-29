<?php
/**
 * The shared FreshBooks client: every app that reads or writes the billing system goes through it.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Core_FreshBooks {

	private string $client_id;
	private string $client_secret;
	private string $access_token;
	private string $refresh_token;
	private string $account_id;
	private string $api_base = 'https://api.freshbooks.com';

	/** reader(): this connection only reads, and leaves the sign-in as it is. */
	private bool $only_reads = false;

	public function __construct() {
		if ( class_exists( 'ZDZ_Core_Settings' ) ) {
			$this->client_id     = ZDZ_Core_Settings::get_fb_client_id();
			$this->client_secret = ZDZ_Core_Settings::get_fb_client_secret();
			$this->access_token  = ZDZ_Core_Settings::get_fb_access_token();
			$this->refresh_token = ZDZ_Core_Settings::get_fb_refresh_token();
			$this->account_id    = ZDZ_Core_Settings::get_fb_account_id();
		}
	}

	private function get_auth_headers(): array {
		return [
			'Authorization' => 'Bearer ' . $this->access_token,
			'Content-Type'  => 'application/json',
			'Api-Version'   => 'alpha',
		];
	}

	/**
	 * Refresh the FreshBooks access token.
	 *
	 * ZDZ_Token_Service does it: a refresh token is good for one use, so two workers
	 * refreshing at once would revoke each other's. The service takes a database lock,
	 * makes at most one refresh per rotation, and hands the new pair to every app that
	 * shares this billing app. Without the service (this class used by itself) the
	 * token is refreshed here.
	 *
	 * @return bool True if a fresh access token is now in effect.
	 */
	public function refresh_token(): bool {
		if ( $this->only_reads ) {
			return false;
		}
		// The service, under its lock.
		if ( class_exists( 'ZDZ_Token_Service' ) ) {
			$new_access = ZDZ_Token_Service::refresh( [
				'client_id'     => $this->client_id,
				'client_secret' => $this->client_secret,
				'refresh_token' => $this->refresh_token,
			] );
			if ( $new_access !== '' ) {
				// Adopt whatever the service published (it may have been rotated by
				// a concurrent worker; the service returns the live token either way).
				$this->access_token = $new_access;
				$svc_refresh        = ZDZ_Token_Service::get_refresh_token();
				if ( $svc_refresh !== '' ) {
					$this->refresh_token = $svc_refresh;
				}
				return true;
			}
			// The service is the ONE refresher: it serialises every refresh, adopts any reconnect and retries a
			// dead token with the copies it knows. A refresh here, outside its lock, would revoke the token every other
			// app holds, so a failure from the service is final.
			error_log( 'Zorderz Core billing: token refresh via ZDZ_Token_Service failed; not refreshing outside the service.' );
			return false;
		}

		// No service: refresh here.
		$response = wp_remote_post( $this->api_base . '/auth/oauth/token', [
			'body' => wp_json_encode([
				'grant_type'    => 'refresh_token',
				'client_id'     => $this->client_id,
				'client_secret' => $this->client_secret,
				'refresh_token' => $this->refresh_token,
			]),
			'headers' => [ 'Content-Type' => 'application/json' ],
		]);

		if ( is_wp_error( $response ) ) {
			error_log( 'FreshBooks Token Refresh Error: ' . $response->get_error_message() );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['access_token'] ) ) {
			$this->access_token  = $body['access_token'];
			$this->refresh_token = $body['refresh_token'];

			// The kernel's own copy only. Copying the pair onto every app's options would write one billing app's tokens
			// over another's (a refresh token never redeems under another app's client id); projecting a new pair to the
			// apps that share this billing app is the token service's job.
			update_option( 'zdz_core_fb_access_token', $body['access_token'] );
			update_option( 'zdz_core_fb_refresh_token', $body['refresh_token'] );

			return true;
		}

		return false;
	}

	public function api_request( string $method, string $endpoint, array $data = [] ) {
		// Exactly one slash between the base and the endpoint, whether or not either side
		// carries one. An absolute URL is used as it is.
		if ( preg_match( '#^https?://#i', $endpoint ) ) {
			$url = $endpoint;
		} else {
			$url = rtrim( $this->api_base, '/' ) . '/' . ltrim( $endpoint, '/' );
		}
		$args = [
			'method'  => strtoupper( $method ),
			'headers' => $this->get_auth_headers(),
			'timeout' => 30,
		];

		if ( ! empty( $data ) && in_array( $args['method'], [ 'POST', 'PUT', 'PATCH' ], true ) ) {
			$args['body'] = wp_json_encode( $data );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			error_log( 'FreshBooks API Error: ' . $response->get_error_message() );
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code === 401 ) {
			if ( $this->refresh_token() ) {
				$args['headers'] = $this->get_auth_headers();
				$response = wp_remote_request( $url, $args );
				if ( is_wp_error( $response ) ) {
					error_log( 'FreshBooks API Error (post-refresh): ' . $response->get_error_message() );
					return null;
				}
				$code = wp_remote_retrieve_response_code( $response );
			} else {
				error_log( 'FreshBooks API: Token refresh failed. Original 401 on ' . $endpoint );
				return null;
			}
		}

		if ( $code < 200 || $code >= 300 ) {
			error_log( 'FreshBooks API: HTTP ' . $code . ' on ' . $args['method'] . ' ' . $endpoint );
		}

		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	/* ─────────────────────────── one request, with what became of it ─────────────────────────── */

	/**
	 * This connection for work that must never disturb anything (a safety copy being filled): a sign-in that was refused stays
	 * refused, because a refresh token is good for one use and renewing it is the token service's alone; and exchange()
	 * sends nothing but a GET.
	 */
	public function reader(): self {
		$c             = clone $this;
		$c->only_reads = true;
		return $c;
	}

	/** Tests: callable( string $url, array $args ) in place of the site's HTTP request (an answer, or a WP_Error). */
	public static $transport = null;

	/**
	 * One request with everything its answer says, for a caller that must know whether a write can have reached the
	 * billing system (the document desk's line): api_request() answers null both for "never sent" and for "sent, no
	 * answer", and only the first of the two may ever be sent again.
	 *
	 * stage: no_sign_in       there is no access token or no account here: nothing was sent
	 *        no_answer        the request failed; reason holds WordPress' own words ("cURL error 28: ...")
	 *        sign_in_refused  it answered 401 and the sign-in could not be renewed: it refused before doing anything
	 *        answered         code and body are its answer, whatever the code
	 *
	 * Never throws; the body is the caller's to read and is never logged here.
	 *
	 * @param array      $query       Bracketed keys are kept as they are ("search[email]", "include[]").
	 * @param array|null $data        The JSON body of a POST or PUT.
	 * @param int        $timeout     Seconds, 1 to 30.
	 * @param bool       $api_version Send the Api-Version header (a few writes are tried once more without it).
	 * @return array{stage:string, code:int, body:string, reason:string}
	 */
	public function exchange( string $method, string $path, array $query = array(), ?array $data = null, int $timeout = 30, bool $api_version = true ): array {
		$out = array( 'stage' => 'no_sign_in', 'code' => 0, 'body' => '', 'reason' => '' );
		if ( '' === (string) ( $this->access_token ?? '' ) || '' === $this->account() ) {
			return $out;
		}
		$url = rtrim( $this->api_base, '/' ) . '/' . ltrim( $path, '/' );
		$qs  = self::query_string( $query );
		if ( '' !== $qs ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $qs;
		}
		$verb = strtoupper( $method );
		if ( $this->only_reads && ( 'GET' !== $verb || null !== $data ) ) {
			$out['stage']  = 'no_answer';
			$out['reason'] = 'not sent: this connection only reads';
			return $out;
		}
		// A write never follows a redirect: a followed one can be sent a second time.
		$args = array( 'method' => $verb, 'timeout' => max( 1, min( 30, $timeout ) ), 'redirection' => 'GET' === $verb ? 3 : 0 );
		if ( null !== $data ) {
			$args['body'] = wp_json_encode( $data );
			if ( ! is_string( $args['body'] ) ) {
				$out['stage']  = 'no_answer';
				$out['reason'] = 'not sent: the request could not be written';
				return $out;
			}
		}
		$send = function () use ( $url, &$args, $api_version ) {
			$args['headers'] = $this->get_auth_headers();
			if ( ! $api_version ) {
				unset( $args['headers']['Api-Version'] );
			}
			return is_callable( self::$transport ) ? call_user_func( self::$transport, $url, $args ) : wp_remote_request( $url, $args );
		};
		$answer = $send();
		if ( ! is_wp_error( $answer ) && 401 === (int) wp_remote_retrieve_response_code( $answer ) ) {
			if ( ! $this->refresh_token() ) {
				$out['stage'] = 'sign_in_refused';
				$out['code']  = 401;
				return $out;
			}
			$answer = $send();
		}
		if ( is_wp_error( $answer ) ) {
			$out['stage']  = 'no_answer';
			$out['reason'] = (string) $answer->get_error_message();
			if ( 'zdz_staging_guard' === (string) $answer->get_error_code() ) {
				$out['reason'] = 'not sent: this is a copy of the site';
			}
			return $out;
		}
		$out['stage'] = 'answered';
		$out['code']  = (int) wp_remote_retrieve_response_code( $answer );
		$out['body']  = is_array( $answer ) && is_scalar( $answer['body'] ?? null ) ? (string) $answer['body'] : '';
		return $out;
	}

	/**
	 * One estimate or invoice by its billing id, whole, as it is now: { state: found | none (the billing system itself says there
	 * is no such document) | failed (it could not say), doc, code: the HTTP status, 0 for no answer }.
	 */
	public function document( string $kind, string $id, int $timeout = 15 ): array {
		$out = array( 'state' => 'failed', 'doc' => array(), 'code' => 0 );
		if ( ! in_array( $kind, array( 'estimate', 'invoice' ), true ) || 1 !== preg_match( '/\A[1-9]\d{0,17}\z/', $id ) ) {
			return $out;
		}
		$r           = $this->exchange( 'GET', '/accounting/account/' . rawurlencode( $this->account() ) . "/{$kind}s/{$kind}s/{$id}", array( 'include[]' => 'lines' ), null, $timeout );
		$json        = json_decode( $r['body'], true );
		$out['code'] = (int) $r['code'];
		if ( 404 === $out['code'] ) {
			$own          = is_array( $json['response']['errors'] ?? null );   // a proxy's own "not found" page says nothing about the document
			$out['state'] = $own ? 'none' : 'failed';
			return $out;
		}
		$doc = 200 === $out['code'] && is_array( $json['response']['result'][ $kind ] ?? null ) ? $json['response']['result'][ $kind ] : array();
		if ( $id === (string) ( $doc[ $kind . 'id' ] ?? ( $doc['id'] ?? '' ) ) ) {
			$out['state'] = 'found';
			$out['doc']   = $doc;
		}
		return $out;
	}

	/**
	 * Which estimate or invoice one of this site's own requests has just changed, for whoever keeps a copy of them. Give it what
	 * WordPress' action http_api_debug tells after every request. The billing system does not move a document's `updated`
	 * time when a program changes it, so a copy that asks for what was "updated since" is never told of such a change. A payment
	 * recorded, changed or deleted is a change of its invoice, of which the answer says nothing.
	 *
	 * @param mixed $url      The address.
	 * @param mixed $args     The request.
	 * @param mixed $response Its answer.
	 * @param int   $max      An answer longer than this many bytes is not taken apart.
	 * @return array|null null: no change of a document, or one that was refused. Else { kind: estimate | invoice, id: '' when it is
	 *                    said nowhere, doc: the billing system's answer as it holds the document now, null when it did not say or
	 *                    was too long, sent: the lines the request carried, or null }.
	 */
	public static function change_of( $url, $args, $response, int $max = 262144 ): ?array {
		if ( ! is_string( $url ) || 0 !== strpos( $url, 'https://api.freshbooks.com/accounting/account/' ) || is_wp_error( $response )
			|| ! in_array( strtoupper( (string) ( is_array( $args ) && is_string( $args['method'] ?? null ) ? $args['method'] : 'GET' ) ), array( 'POST', 'PUT' ), true )
			|| 1 !== preg_match( '#^https://[^/]+/accounting/account/[^/?\#]+/(estimate|invoice|payment)s/\1s(?:/([1-9]\d{0,17}))?/?(?:\?[^\#]*)?\z#', $url, $p ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}
		$kind = $p[1];
		$body = (string) wp_remote_retrieve_body( $response );
		if ( 'payment' === $kind ) {
			$id = strlen( $body ) <= $max && 1 === preg_match( '/"invoiceid"\s*:\s*"?([1-9]\d{0,17})\b/', $body, $m ) ? $m[1] : '';
			return '' === $id ? null : array( 'kind' => 'invoice', 'id' => $id, 'doc' => null, 'sent' => null );
		}
		$out  = array( 'kind' => $kind, 'id' => $p[2] ?? '', 'doc' => null, 'sent' => null );
		if ( strlen( $body ) > $max ) {
			if ( '' === $out['id'] && 1 === preg_match( '/"' . $kind . 'id"\s*:\s*"?([1-9]\d{0,17})\b/', $body, $m ) ) {
				$out['id'] = $m[1];
			}
			return $out;
		}
		$json = json_decode( $body, true );
		$doc  = is_array( $json ) && is_array( $json['response']['result'][ $kind ] ?? null ) ? $json['response']['result'][ $kind ] : null;
		$id   = null === $doc ? '' : ( is_scalar( $doc[ $kind . 'id' ] ?? ( $doc['id'] ?? '' ) ) ? (string) ( $doc[ $kind . 'id' ] ?? ( $doc['id'] ?? '' ) ) : '' );
		if ( 1 === preg_match( '/\A[1-9]\d{0,17}\z/', $id ) && in_array( $out['id'], array( '', $id ), true ) ) {   // another document's answer says nothing of this one
			$out['id']  = $id;
			$out['doc'] = $doc;
		}
		$sent        = is_string( $args['body'] ?? null ) ? json_decode( $args['body'], true ) : ( $args['body'] ?? null );
		$lines       = is_array( $sent ) && is_array( $sent[ $kind ] ?? null ) ? ( $sent[ $kind ]['lines'] ?? null ) : null;
		$out['sent'] = is_array( $lines ) && $lines ? $lines : null;
		return $out;
	}

	/**
	 * May a list be asked for with these parameters? The billing system passes over a parameter it does not know without a
	 * word and gives the whole list, which then looks like an answer. So only the kinds of parameters it has go out: paging,
	 * order, "include[]", and "search[field]". Anything else is no question, and gets no answer.
	 */
	public static function may_ask( array $params ): bool {
		foreach ( $params as $k => $v ) {
			$k = (string) $k;
			if ( in_array( $k, array( 'page', 'per_page', 'sort' ), true ) || ( in_array( $k, array( 'search', 'include' ), true ) && is_array( $v ) ) || preg_match( '/\A(?:search\[[a-z][a-z0-9_]*\]|include\[\d*\])\z/', $k ) ) {
				continue;
			}
			error_log( 'ZDZ_Core_FreshBooks: a list was asked for with a parameter that does not exist there; nothing was asked.' );
			return false;
		}
		return true;
	}

	public function get_invoices( array $params = [] ) {
		if ( ! self::may_ask( $params ) ) {
			return null;
		}
		$query = http_build_query( $params );
		return $this->api_request( 'GET', "/accounting/account/{$this->account_id}/invoices/invoices?{$query}" );
	}

	public function get_clients( array $params = [] ) {
		if ( ! self::may_ask( $params ) ) {
			return null;
		}
		$query = http_build_query( $params );
		return $this->api_request( 'GET', "/accounting/account/{$this->account_id}/users/clients?{$query}" );
	}

	public function create_estimate( array $estimate_data ) {
		return $this->api_request( 'POST', "/accounting/account/{$this->account_id}/estimates/estimates", [ 'estimate' => $estimate_data ] );
	}

	public function get_invoice_payments( string $invoice_id ) {
		return $this->api_request( 'GET', "/accounting/account/{$this->account_id}/invoices/invoices/{$invoice_id}/payments" );
	}

	/**
	 * Fetch estimates with optional search parameters.
	 *
	 * @param array $params Query parameters (search filters, per_page, page).
	 * @return array|null API response or null on error.
	 */
	public function get_estimates( array $params = [] ) {
		if ( ! self::may_ask( $params ) ) {
			return null;
		}
		$query = http_build_query( $params );
		return $this->api_request( 'GET', "/accounting/account/{$this->account_id}/estimates/estimates?{$query}" );
	}

	/**
	 * Check whether FreshBooks credentials are configured.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		return ! empty( $this->access_token ) && ! empty( $this->account_id );
	}

	/**
	 * Fetch a single client's invoices within a recent date window.
	 *
	 * For a customer-document lookup ("estimate for Sam Example": its invoice half).
	 * Returns raw FreshBooks invoice objects (with lines), already
	 * paginated and date-filtered.
	 *
	 * NOTE: This does NOT decide what is "open" or apply any redaction — it only reads. What a status means and what the
	 * shared device may see are the caller's to decide.
	 *
	 * @param int|string $client_id     FreshBooks client (customer) id.
	 * @param int        $lookback_days Days back from today (default 90).
	 * @param array      $extra         Optional extra search[...] params to merge
	 *                                  (e.g. [ 'search[vis_state]' => 0 ]).
	 * @return array Raw invoice objects; empty array on no-data or error.
	 */
	public function get_client_invoices( $client_id, int $lookback_days = 90, array $extra = [] ): array {
		if ( empty( $client_id ) ) {
			return [];
		}

		$since = gmdate( 'Y-m-d', strtotime( "-{$lookback_days} days" ) );

		$base = [
			'search[customerid]' => $client_id,
			'search[date_min]'   => $since,
			'include[]'          => 'lines',
			'per_page'           => 100,
		];
		// Caller-supplied filters win on key collision.
		$search = array_merge( $base, $extra );

		$all       = [];
		$page      = 1;
		$max_pages = 20; // safety cap; dynamic cap from API metadata below usually ends sooner

		// FreshBooks sometimes IGNORES search[customerid] and returns other
		// customers' invoices (dozens of documents for a one-estimate client). NEVER
		// trust the server filter — keep only rows whose customerid matches the one we
		// asked for. $want_cid is the effective filter (a caller may override it via
		// $extra); if no customerid filter is in effect we keep everything (unchanged).
		$want_cid = isset( $search['search[customerid]'] ) ? (int) $search['search[customerid]'] : 0;
		$dropped  = 0;

		while ( $page <= $max_pages ) {
			$search['page'] = $page;
			$resp = $this->get_invoices( $search );

			if ( empty( $resp ) || ! is_array( $resp ) ) {
				error_log( "ZDZ_Core_FreshBooks: get_client_invoices page={$page} — empty/invalid response" );
				break;
			}

			$invoices = $resp['response']['result']['invoices'] ?? [];

			if ( $page === 1 ) {
				$api_pages = (int) ( $resp['response']['result']['pages'] ?? 0 );
				$api_total = (int) ( $resp['response']['result']['total'] ?? 0 );
				error_log( "ZDZ_Core_FreshBooks: get_client_invoices client={$client_id} since={$since} — total={$api_total}, pages={$api_pages}" );
				if ( $api_pages > 0 && $api_pages < $max_pages ) {
					$max_pages = $api_pages;
				}
			}

			if ( empty( $invoices ) ) {
				break;
			}

			foreach ( $invoices as $inv ) {
				if ( $want_cid > 0 ) {
					$row_cid = (int) ( $inv['customerid'] ?? $inv['client_id'] ?? $inv['ownerid'] ?? 0 );
					if ( $row_cid !== $want_cid ) {
						$dropped++;
						continue; // foreign row — the server filter was not honored
					}
				}
				$all[] = $inv;
			}

			if ( count( $invoices ) < 100 ) {
				break;
			}
			$page++;
		}

		if ( $dropped > 0 ) {
			error_log( "ZDZ_Core_FreshBooks: get_client_invoices client={$client_id} — search[customerid] was NOT honored by FreshBooks; dropped {$dropped} foreign invoice(s), kept " . count( $all ) . '.' );
		}

		return $all;
	}

	/* ─────────────────────────── strict reads (budgeted callers) ───────────────────────────
	 *
	 * A caller that works to a time budget (the analytics app's stored-data ledger, the chat's invoice view) must tell
	 * "nothing there" from "the billing system did not answer": api_request() returns null for both. These reads throw
	 * on a failure instead, name the HTTP code in the message ("(HTTP 404)"), take a per-call timeout, and are GETs
	 * only: nothing here writes to the billing system.
	 */

	/** The account these reads use (the invoice view matches the business header to it). */
	public function account(): string {
		return (string) ( $this->account_id ?? '' );
	}

	/**
	 * A query string with the billing system's bracketed keys left as they are ("search[date_min]=…", "include[]=lines").
	 * Values are encoded; keys are the fixed names below. A list value repeats its key.
	 */
	public static function query_string( array $params ): string {
		$out = array();
		foreach ( $params as $k => $v ) {
			$k = (string) $k;
			if ( ! preg_match( '/^[a-z_]+(?:\[[a-z_]*\])?$/', $k ) ) {
				continue;
			}
			foreach ( is_array( $v ) ? $v : array( $v ) as $one ) {
				if ( null === $one || '' === (string) $one ) {
					continue;
				}
				$out[] = $k . '=' . rawurlencode( (string) $one );
			}
		}
		return implode( '&', $out );
	}

	/**
	 * Does an answer leave open whether a part of the list is missing? It names no number of pages, and it is a full page, or
	 * an empty one behind others: half an answer, which read as the end of the list would leave invoices out without a word.
	 */
	public static function cut_short( array $result, string $list_key, int $page, int $per_page ): bool {
		$n = is_array( $result[ $list_key ] ?? null ) ? count( $result[ $list_key ] ) : 0;
		return ! is_numeric( $result['pages'] ?? null ) && ( $n >= max( 1, $per_page ) || ( 0 === $n && $page > 1 ) );
	}

	/** One page of a list answer: { items, pages, total }, read from the billing system's result envelope. */
	public static function page_of( $data, string $list_key ): array {
		$result = is_array( $data ) ? ( $data['response']['result'] ?? array() ) : array();
		$items  = is_array( $result[ $list_key ] ?? null ) ? array_values( $result[ $list_key ] ) : array();
		return array(
			'items' => $items,
			'pages' => max( 1, (int) ( $result['pages'] ?? 1 ) ),
			'total' => (int) ( $result['total'] ?? count( $items ) ),
		);
	}

	/**
	 * One GET, strict. Returns the decoded body; throws RuntimeException on a transport failure, an HTTP error (after
	 * one token refresh on a 401) or a body that is not JSON.
	 */
	public function read_strict( string $path, array $query = array(), int $timeout = 30 ): array {
		if ( '' === $this->account() ) {
			throw new RuntimeException( 'The billing system is not connected.' );
		}
		$url = rtrim( $this->api_base, '/' ) . '/' . ltrim( $path, '/' );
		$qs  = self::query_string( $query );
		if ( '' !== $qs ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $qs;
		}
		$args = array(
			'method'  => 'GET',
			'headers' => $this->get_auth_headers(),
			'timeout' => max( 5, $timeout ),
		);
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Billing read failed: ' . esc_html( $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code && $this->refresh_token() ) {
			$args['headers'] = $this->get_auth_headers();
			$response        = wp_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				throw new RuntimeException( 'Billing read failed: ' . esc_html( $response->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
		}
		if ( $code < 200 || $code >= 300 ) {
			throw new RuntimeException( 'Billing read failed (HTTP ' . (int) $code . ')' );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'Billing read failed: the answer was not readable.' );
		}
		return $data;
	}

	/**
	 * One page of invoices, estimates or payments, for a reader that syncs page by page inside a time budget.
	 *
	 * @param string $resource 'invoices' | 'estimates' | 'payments'
	 * @param array  $search   any of date_min, date_max, updated_min (Y-m-d), vis_state (1 = deleted only, 2 = archived only;
	 *                         absent = the billing system's default list), customerid (one customer's; the billing system does
	 *                         not always keep to it, so the reader looks at each)
	 * @param int    $page     1-based
	 * @param int    $timeout  seconds for this request
	 * @return array { items, pages, total }
	 * @throws RuntimeException When the read fails, or when the answer holds no list at all: a reader that syncs page by
	 *                          page would otherwise take that for an empty page and move on.
	 */
	public function list_page( string $resource, array $search, int $page = 1, int $timeout = 30 ): array {
		$paths = array(
			'invoices'  => 'invoices/invoices',
			'estimates' => 'estimates/estimates',
			'payments'  => 'payments/payments',
		);
		$resource = isset( $paths[ $resource ] ) ? $resource : 'invoices';
		$q        = array(
			'page'     => max( 1, $page ),
			'per_page' => 100, // the billing system's own cap
		);
		foreach ( array( 'date_min', 'date_max', 'updated_min' ) as $k ) {
			if ( ! empty( $search[ $k ] ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', (string) $search[ $k ] ) ) {
				$q[ 'search[' . $k . ']' ] = substr( (string) $search[ $k ], 0, 10 );
			}
		}
		if ( isset( $search['vis_state'] ) && in_array( (int) $search['vis_state'], array( 1, 2 ), true ) ) {
			$q['search[vis_state]'] = (int) $search['vis_state'];
		}
		if ( ! empty( $search['customerid'] ) && ctype_digit( (string) $search['customerid'] ) ) {
			$q['search[customerid]'] = (string) $search['customerid'];
		}
		if ( 'payments' !== $resource ) {
			$q['include[]'] = 'lines';
		}
		$data = $this->read_strict( '/accounting/account/' . rawurlencode( $this->account() ) . '/' . $paths[ $resource ], $q, $timeout );
		if ( ! is_array( $data['response']['result'][ $resource ] ?? null ) ) {
			throw new RuntimeException( 'Billing read failed: the answer held no list.' );
		}
		if ( self::cut_short( $data['response']['result'], $resource, $q['page'], $q['per_page'] ) ) {
			throw new RuntimeException( 'Billing read failed: the answer does not say whether the list goes on.' );
		}
		return self::page_of( $data, $resource );
	}

	/**
	 * Does this invoice still exist? One GET by id. 'active' | 'archived' | 'deleted' | 'missing' (the billing system says
	 * there is no such invoice), or '' when it could not say (timeout, sign-in, server error).
	 */
	public function invoice_vis( $invoice_id, int $timeout = 8 ): string {
		$id = preg_replace( '/\D+/', '', (string) $invoice_id );
		if ( '' === $id || '' === $this->account() ) {
			return '';
		}
		try {
			$data = $this->read_strict( '/accounting/account/' . rawurlencode( $this->account() ) . '/invoices/invoices/' . $id, array(), $timeout );
		} catch ( \Throwable $e ) {
			return false !== strpos( $e->getMessage(), '(HTTP 404)' ) ? 'missing' : '';
		}
		$err = $data['response']['errors'][0] ?? null;
		if ( is_array( $err ) ) {
			$msg = strtolower( (string) ( $err['message'] ?? '' ) );
			return ( 1012 === (int) ( $err['errno'] ?? 0 ) || false !== strpos( $msg, 'not found' ) ) ? 'missing' : '';
		}
		$inv = $data['response']['result']['invoice'] ?? null;
		if ( ! is_array( $inv ) ) {
			return '';
		}
		$vis = (int) ( $inv['vis_state'] ?? 0 );
		return 1 === $vis ? 'deleted' : ( 2 === $vis ? 'archived' : 'active' );
	}

	/**
	 * One invoice or estimate by its number, lines included. Exact only: the number as written and its zero-padded form
	 * ("1234" / "0001234"); a deleted document is never returned, and there is no "like" search, so a near match never
	 * opens someone else's document. With $all: every exact live match, one per billing id (an array, maybe empty), so a
	 * caller can refuse a number the billing system holds twice.
	 *
	 * @return array|null The document, or null when there is none (with $all: a list).
	 * @throws RuntimeException When the billing system can't be reached.
	 */
	public function get_document_by_number( string $kind, string $number, int $timeout = 8, bool $all = false ) {
		$kind   = 'estimate' === $kind ? 'estimate' : 'invoice';
		$number = trim( $number );
		if ( ! ZDZ_Doc_Number::ok( $number ) || '' === $this->account() ) {
			return $all ? array() : null;
		}
		$res      = 'estimate' === $kind ? 'estimates/estimates' : 'invoices/invoices';
		$field    = 'estimate' === $kind ? 'estimate_number' : 'invoice_number';
		$list     = 'estimate' === $kind ? 'estimates' : 'invoices';
		$id_key   = 'estimate' === $kind ? 'estimateid' : 'invoiceid';
		$variants = array( $number );
		if ( ctype_digit( $number ) && strlen( $number ) < 7 ) {
			$variants[] = str_pad( $number, 7, '0', STR_PAD_LEFT );
		}
		$found = array();
		foreach ( array_unique( $variants ) as $v ) {
			$data = $this->read_strict(
				'/accounting/account/' . rawurlencode( $this->account() ) . '/' . $res,
				array( 'per_page' => 5, 'search[' . $field . ']' => $v, 'include[]' => 'lines' ),
				$timeout
			);
			if ( ! is_array( $data['response']['result'][ $list ] ?? null ) ) {
				throw new RuntimeException( 'Billing read failed: the answer held no list.' );   // never "no such document"
			}
			foreach ( self::page_of( $data, $list )['items'] as $doc ) {
				if ( ! is_array( $doc ) || 1 === (int) ( $doc['vis_state'] ?? 0 ) ) {
					continue;
				}
				if ( ZDZ_Doc_Number::same( $doc[ $field ] ?? '', $number ) ) {
					if ( ! $all ) {
						return $doc;
					}
					$found[ (string) ( $doc[ $id_key ] ?? ( $doc['id'] ?? count( $found ) ) ) ] = $doc;
				}
			}
		}
		return $all ? array_values( $found ) : null;
	}

	/**
	 * The billing system's answer to the invoice share-link request (the link a customer opens without signing in).
	 * The caller asks only for an invoice that has been sent: the billing system may mark a draft sent to make its link.
	 *
	 * @throws RuntimeException When the billing system refuses or can't be reached ("(HTTP 422)" for a draft).
	 */
	public function get_invoice_share_link( $invoice_id, int $timeout = 8 ) {
		$invoice_id = (int) $invoice_id;
		if ( $invoice_id <= 0 || '' === $this->account() ) {
			return null;
		}
		return $this->read_strict(
			'/accounting/account/' . rawurlencode( $this->account() ) . '/invoices/invoices/' . $invoice_id . '/share_link',
			array( 'share_method' => 'share_link' ),
			$timeout
		);
	}

	/**
	 * The signed-in billing user and their businesses (an invoice view's company header).
	 *
	 * @throws RuntimeException When the billing system can't be reached.
	 */
	public function get_me( int $timeout = 8 ): array {
		return $this->read_strict( '/auth/api/v1/users/me', array(), $timeout );
	}

	/**
	 * One GET and what came back, whole, for a reader that has to tell apart what the reads above fold together: a
	 * refusal (401, 403), an outage (no answer, a 5xx, a page something else sent), and "there is no such record" said by
	 * the billing system itself. Never throws. A 401 is asked once more after the sign-in was renewed, as every read
	 * here does, within the same $timeout; nothing else is asked again: that is the caller's to decide, on its own clock.
	 *
	 * @param string $path    The path on the billing system, its query included.
	 * @param float  $timeout Seconds this read may take.
	 * @return array {
	 *     code:        int, the HTTP status; 0 = no answer (or no account is connected)
	 *     data:        array|null, the decoded body; null = it was not a JSON object
	 *     error:       string, the transport's own words when there was no answer
	 *     retry_after: int, the seconds the answer asks to wait, 0 when it does not say
	 * }
	 */
	public function read_answer( string $path, float $timeout = 30.0 ): array {
		if ( '' === $this->account() ) {
			return array( 'code' => 0, 'data' => null, 'error' => 'not connected', 'retry_after' => 0 );
		}
		$url      = rtrim( $this->api_base, '/' ) . '/' . ltrim( $path, '/' );
		$t0       = microtime( true );
		$args     = array(
			'method'  => 'GET',
			'headers' => $this->get_auth_headers(),
			'timeout' => max( 1.0, $timeout ),
		);
		$response = wp_remote_request( $url, $args );
		if ( ! is_wp_error( $response ) && 401 === (int) wp_remote_retrieve_response_code( $response ) && $this->refresh_token() ) {
			$args['headers'] = $this->get_auth_headers();
			$args['timeout'] = max( 1.0, round( $timeout - ( microtime( true ) - $t0 ), 1 ) );
			$response        = wp_remote_request( $url, $args );
		}
		if ( is_wp_error( $response ) ) {
			return array( 'code' => 0, 'data' => null, 'error' => (string) $response->get_error_message(), 'retry_after' => 0 );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'code'        => (int) wp_remote_retrieve_response_code( $response ),
			'data'        => is_array( $data ) ? $data : null,
			'error'       => '',
			'retry_after' => max( 0, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ),
		);
	}

	/** One page of the invoice list, the whole answer (read_answer()). $params as get_invoices() takes them. */
	public function invoices_answer( array $params, float $timeout = 30.0 ): array {
		if ( ! self::may_ask( $params ) ) {
			return array( 'code' => 0, 'data' => null, 'error' => 'no such question', 'retry_after' => 0 );
		}
		return $this->read_answer( '/accounting/account/' . rawurlencode( $this->account() ) . '/invoices/invoices?' . http_build_query( $params ), $timeout );
	}

	/** One customer by their billing id, the whole answer (read_answer()). */
	public function client_answer( int $client_id, float $timeout = 15.0 ): array {
		return $this->read_answer( '/accounting/account/' . rawurlencode( $this->account() ) . '/users/clients/' . max( 0, $client_id ), $timeout );
	}
}