<?php
/**
 * ZIB_Graph — delegated Microsoft Graph client for per-user mailboxes (Zorderz Inbox).
 *
 * Authorization-code flow against ONE tenant's app registration: only mailboxes of the tenant in the settings can
 * finish the sign-in.
 *
 * SCOPES. Everybody: openid, profile, email, offline_access, User.Read, Mail.Read. Mail.Send and Mail.ReadWrite are asked
 * for only once an administrator has turned on sending and filing (scopes()); without them a mailbox can be read and
 * nothing else.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Graph {

	const GRAPH  = 'https://graph.microsoft.com/v1.0';
	const SCOPES       = 'openid profile email offline_access User.Read Mail.Read';
	const WRITE_SCOPES = 'Mail.Send Mail.ReadWrite';

	/** The wish for ids that stay the same when a message is moved to another folder. */
	const LASTING_IDS = 'IdType="ImmutableId"';

	/** @var callable|null tests: ( method, url, args ) => a wp_remote_* answer or WP_Error, in place of the network */
	public static $transport = null;

	/** One request that writes (a send, a change, a token). */
	private static function http( string $method, string $url, array $args ) {
		$args['method'] = $method;
		return is_callable( self::$transport ) ? call_user_func( self::$transport, $method, $url, $args ) : wp_remote_request( $url, $args );
	}

	/**
	 * Which kind of message id a request speaks of. Once every folder is read (ZIB_Folders) the index holds lasting ids,
	 * and Microsoft finds a message by such an id only when EVERY request that names it says so. So the wish is added
	 * here, for all of them, and not by each caller. $always: for the list of folders, which is read before that too.
	 */
	private static function id_headers( bool $always = false ): array {
		return $always || ( class_exists( 'ZIB_Folders' ) && ZIB_Folders::on() ) ? array( 'Prefer' => self::LASTING_IDS ) : array();
	}

	/**
	 * Scopes to request at sign-in: the read-only set, plus the write set when the
	 * administrator has turned on sending and triage (ZIB_Settings::write_enabled()).
	 */
	public static function scopes(): string {
		return ZIB_Settings::write_enabled() ? self::SCOPES . ' ' . self::WRITE_SCOPES : self::SCOPES;
	}

	/**
	 * Scopes to request on a refresh: the read-only set plus only those write scopes the
	 * account was actually granted. Asking for a scope the user never consented to would turn
	 * a working read-only mailbox into a forced reconnect.
	 */
	public static function refresh_scopes( string $granted ): string {
		$out = self::SCOPES;
		if ( ZIB_Settings::write_enabled() ) {
			foreach ( explode( ' ', self::WRITE_SCOPES ) as $w ) {
				if ( self::has_scope( $granted, $w ) ) {
					$out .= ' ' . $w;
				}
			}
		}
		return $out;
	}

	/** True when a space-separated granted-scope string includes $scope (bare or URI form). */
	public static function has_scope( string $granted, string $scope ): bool {
		foreach ( preg_split( '/\s+/', trim( $granted ) ) as $g ) {
			$g = strtolower( (string) $g );
			if ( '' === $g ) {
				continue;
			}
			$tail = strrchr( $g, '/' );
			$bare = false === $tail ? $g : substr( $tail, 1 );
			if ( strtolower( $scope ) === $bare ) {
				return true;
			}
		}
		return false;
	}

	/** Single-tenant authority root (…/{tenant}/oauth2/v2.0). */
	private static function authority(): string {
		$tenant = ZIB_Settings::tenant_id();
		return 'https://login.microsoftonline.com/' . rawurlencode( $tenant ) . '/oauth2/v2.0';
	}

	/**
	 * Build the Microsoft sign-in URL.
	 *
	 * @param string $state Signed state blob.
	 * @return string|WP_Error
	 */
	public static function auth_url( string $state ) {
		$client_id = ZIB_Settings::client_id();
		$tenant    = ZIB_Settings::tenant_id();
		if ( '' === $client_id || '' === $tenant ) {
			return new WP_Error( 'zib_unconfigured', 'Zorderz Inbox is not configured.' );
		}
		return self::authority() . '/authorize?' . http_build_query( array(
			'client_id'     => $client_id,
			'response_type' => 'code',
			'redirect_uri'  => ZIB_OAuth::redirect_uri(),
			'response_mode' => 'query',
			'scope'         => self::scopes(),
			'prompt'        => 'select_account',
			'state'         => $state,
		) );
	}

	/**
	 * Exchange an authorization code for tokens.
	 *
	 * @return array|WP_Error {access_token, refresh_token, expires_in, id_token, scope}
	 */
	public static function exchange_code( string $code ) {
		return self::token_request( array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'client_id'     => ZIB_Settings::client_id(),
			'client_secret' => ZIB_Settings::secret(),
			'redirect_uri'  => ZIB_OAuth::redirect_uri(),
			'scope'         => self::scopes(),
		) );
	}

	/**
	 * Refresh an access token. Microsoft ROTATES the refresh token on every
	 * use; ZIB_Vault persists the returned pair atomically.
	 *
	 * @return array|WP_Error
	 */
	public static function refresh_token( string $refresh_token, string $granted = '' ) {
		return self::token_request( array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh_token,
			'client_id'     => ZIB_Settings::client_id(),
			'client_secret' => ZIB_Settings::secret(),
			'scope'         => self::refresh_scopes( $granted ),
		) );
	}

	/**
	 * Shared token-endpoint POST with the invalid_grant / invalid_client split.
	 *
	 *   invalid_grant  = the credentials were ACCEPTED; the user's grant is
	 *                    gone (revoked / expired / password change) → per-user
	 *                    reauth. ZIB_Vault flips that ONE account.
	 *   invalid_client = the app SECRET is wrong (AADSTS7000215) → a platform
	 *                    misconfig; NEVER flip a user's account for it. Returned
	 *                    as a transient error so the vault keeps the token.
	 *
	 * @param array $params
	 * @return array|WP_Error
	 */
	private static function token_request( array $params ) {
		$resp = self::http( 'POST', self::authority() . '/token', array(
			'timeout' => 20,
			'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			'body'    => $params,
		) );
		if ( is_wp_error( $resp ) ) {
			return new WP_Error( 'zib_net', $resp->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$json = json_decode( (string) wp_remote_retrieve_body( $resp ), true );

		if ( $code >= 200 && $code < 300 && ! empty( $json['access_token'] ) ) {
			return array(
				'access_token'  => (string) $json['access_token'],
				'refresh_token' => (string) ( $json['refresh_token'] ?? '' ),
				'expires_in'    => (int) ( $json['expires_in'] ?? 3600 ),
				'id_token'      => (string) ( $json['id_token'] ?? '' ),
				'scope'         => (string) ( $json['scope'] ?? '' ),
			);
		}

		$err = is_array( $json ) ? (string) ( $json['error'] ?? '' ) : '';
		if ( 'invalid_grant' === $err ) {
			return new WP_Error( 'invalid_grant', 'Microsoft authorization is no longer valid.' );
		}
		if ( 'invalid_client' === $err ) {
			// Platform misconfig (bad/expired app secret). Do not blame the user.
			return new WP_Error( 'invalid_client', 'Zorderz Inbox app credentials are misconfigured.' );
		}
		return new WP_Error( 'zib_token', 'Token request failed (' . ( '' !== $err ? $err : $code ) . ').' );
	}

	/**
	 * Identity from the id_token JWT. Keys off the IMMUTABLE `oid` (an email can
	 * change); `upn` / email are display labels only.
	 *
	 * @return array{external_id:string,tenant_id:string,upn:string,email:string}
	 */
	public static function identity_from_id_token( string $jwt ): array {
		$out   = array( 'external_id' => '', 'tenant_id' => '', 'upn' => '', 'email' => '' );
		$parts = explode( '.', $jwt );
		if ( count( $parts ) < 2 ) {
			return $out;
		}
		$payload = base64_decode( strtr( $parts[1], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[1] ) % 4 ) % 4 ), true );
		$claims  = is_string( $payload ) ? json_decode( $payload, true ) : null;
		if ( ! is_array( $claims ) ) {
			return $out;
		}
		$upn = (string) ( $claims['preferred_username'] ?? ( $claims['upn'] ?? ( $claims['email'] ?? '' ) ) );
		return array(
			'external_id' => (string) ( $claims['oid'] ?? '' ),
			'tenant_id'   => (string) ( $claims['tid'] ?? '' ),
			'upn'         => $upn,
			'email'       => (string) ( $claims['email'] ?? $upn ),
		);
	}

	/**
	 * Best-effort revoke on disconnect.
	 *
	 * Microsoft has no call that ends one delegated grant. The person removes the app under
	 * myaccount.microsoft.com, or an administrator does in Entra. What protects the mailbox on
	 * Disconnect is that the stored tokens and everything indexed are deleted, so this does nothing.
	 *
	 * @return bool
	 */
	public static function revoke( string $refresh_token ): bool {
		unset( $refresh_token ); // no MS delegated revoke endpoint; see docblock.
		return true;
	}

	// ── Mail read surface ──────────────────────────────
	//
	// Two-stage by design: list/delta return METADATA only ($select below, no
	// body) so the classifier can decide internal/external from participants;
	// the full body is fetched ONLY for in-scope messages. An out-of-scope
	// customer email's body is therefore never pulled into the system.

	const MSG_SELECT = 'id,internetMessageId,conversationId,receivedDateTime,sentDateTime,from,toRecipients,ccRecipients,subject,bodyPreview,hasAttachments,importance,isRead';

	/** Well-known folder id for a logical folder name. */
	private static function folder_id( string $folder ): string {
		return ( 'sent' === $folder ) ? 'sentitems' : 'inbox';
	}

	/** The date field a folder is ordered/filtered on. */
	private static function date_field( string $folder ): string {
		return ( 'sent' === $folder ) ? 'sentDateTime' : 'receivedDateTime';
	}

	/**
	 * Authenticated Graph GET. Tokens come ONLY through the single-flight vault.
	 *
	 * @param int    $account_id
	 * @param string $url         Absolute Graph URL (or a nextLink/deltaLink).
	 * @param bool   $lasting_ids ask for lasting ids whether or not every folder is read (id_headers())
	 * @return array|WP_Error Decoded JSON. "Slow down" and server trouble: zib_graph_transient, data 'http' => the status,
	 *                        retry_after() => how long Graph asked to be left alone.
	 */
	public static function graph_get( int $account_id, string $url, bool $lasting_ids = false ) {
		self::$last_retry_after = 0;
		$token = ZIB_Vault::get_access_token( $account_id );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Accept'        => 'application/json',
		) + self::id_headers( $lasting_ids );
		$resp = wp_remote_get( $url, array(
			'timeout' => 25,
			'headers' => $headers,
		) );
		if ( is_wp_error( $resp ) ) {
			return new WP_Error( 'zib_net', $resp->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$json = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( $code >= 200 && $code < 300 ) {
			return is_array( $json ) ? $json : array();
		}
		// Delta token no longer valid: HTTP 410, or an error code such as resyncRequired. It gets a code of its
		// own, so the delta loop starts a full re-sync instead of trying a dead cursor again.
		$gerr = ( is_array( $json ) && isset( $json['error']['code'] ) ) ? (string) $json['error']['code'] : '';
		if ( 410 === $code || in_array( $gerr, array( 'resyncRequired', 'SyncStateNotFound', 'SyncStateInvalid' ), true ) ) {
			return new WP_Error( 'zib_delta_invalid', 'Delta token expired: full resync required (' . ( '' !== $gerr ? $gerr : $code ) . ').' );
		}
		if ( 401 === $code ) {
			return new WP_Error( 'zib_graph_401', 'Graph rejected the token.' );
		}
		if ( 429 === $code || $code >= 500 ) {
			self::note_wait( $resp );
			return new WP_Error( 'zib_graph_transient', 'Graph is throttling or unavailable (' . $code . ').', array( 'http' => $code ) );
		}
		return new WP_Error( 'zib_graph_' . $code, 'Graph error ' . $code . '.' );
	}

	/**
	 * One backfill page for a folder within the window (metadata only).
	 *
	 * @param int         $account_id
	 * @param string      $folder    'inbox' | 'sent'
	 * @param string      $since_iso ISO-8601 UTC lower bound.
	 * @param string      $next_link A prior @odata.nextLink, or '' for the first page.
	 * @return array|WP_Error { messages: array[], next: string }
	 */
	public static function backfill_page( int $account_id, string $folder, string $since_iso, string $next_link = '' ) {
		return self::history_page( $account_id, self::folder_id( $folder ), self::date_field( $folder ), $since_iso, $next_link );
	}

	/**
	 * The same for any folder, by its id in the mailbox. Ordered by receivedDateTime, which every message has, sent ones too.
	 *
	 * @return array|WP_Error { messages: array[], next: string }
	 */
	public static function backfill_page_folder( int $account_id, string $ms_folder_id, string $since_iso, string $next_link = '' ) {
		return self::history_page( $account_id, rawurlencode( $ms_folder_id ), 'receivedDateTime', $since_iso, $next_link );
	}

	/** One page of a folder's messages since a time, newest first. $segment: the folder as it stands in the address. */
	private static function history_page( int $account_id, string $segment, string $field, string $since_iso, string $next_link ) {
		if ( '' !== $next_link ) {
			$url = $next_link;
		} else {
			$url = self::GRAPH . '/me/mailFolders/' . $segment . '/messages?'
				. '$select=' . rawurlencode( self::MSG_SELECT )
				. '&$filter=' . rawurlencode( $field . ' ge ' . $since_iso )
				. '&$orderby=' . rawurlencode( $field . ' desc' )
				. '&$top=25';
		}
		$json = self::graph_get( $account_id, $url );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		return array(
			'messages' => isset( $json['value'] ) && is_array( $json['value'] ) ? $json['value'] : array(),
			'next'     => (string) ( $json['@odata.nextLink'] ?? '' ),
		);
	}

	/**
	 * Initialize a forward-sync cursor at "now" (no history enumerated).
	 * Backfill covers history; delta covers everything after this point.
	 *
	 * @return string|WP_Error deltaLink.
	 */
	public static function delta_init( int $account_id, string $folder ) {
		return self::anchor( $account_id, self::folder_id( $folder ) );
	}

	/** The same for any folder, by its id in the mailbox. */
	public static function delta_init_folder( int $account_id, string $ms_folder_id ) {
		return self::anchor( $account_id, rawurlencode( $ms_folder_id ) );
	}

	/** @return string|WP_Error */
	private static function anchor( int $account_id, string $segment ) {
		$url  = self::GRAPH . '/me/mailFolders/' . $segment . '/messages/delta?$deltatoken=latest'
			. '&$select=' . rawurlencode( self::MSG_SELECT );
		$json = self::graph_get( $account_id, $url );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		// $deltatoken=latest is MEANT to return a deltaLink and no items (anchor at "now"; history
		// is the backfill's job). Some mailboxes return a nextLink ENUMERATION instead, too large to
		// drain in one request on a host that ends a request after about three minutes. So return the
		// first link as-is: a deltaLink means we are anchored; a skiptoken means ZIB_Ingest::prime_all()
		// drains it to the deltaLink in bounded, metadata-only, self-rescheduled bursts.
		$link = (string) ( $json['@odata.deltaLink'] ?? ( $json['@odata.nextLink'] ?? '' ) );
		if ( '' === $link ) {
			return new WP_Error( 'zib_delta_init', 'No delta link returned.' );
		}
		return $link;
	}

	/**
	 * Follow a delta/next link. Returns changed messages plus the next cursor.
	 *
	 * @return array|WP_Error { items: array[], removed: string[], next: string, delta: string }
	 */
	public static function delta_page( int $account_id, string $link ) {
		$json = self::graph_get( $account_id, $link );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		$items   = array();
		$removed = array();
		foreach ( (array) ( $json['value'] ?? array() ) as $row ) {
			if ( isset( $row['@removed'] ) ) {
				if ( ! empty( $row['id'] ) ) {
					$removed[] = (string) $row['id'];
				}
			} else {
				$items[] = $row;
			}
		}
		return array(
			'items'   => $items,
			'removed' => $removed,
			'next'    => (string) ( $json['@odata.nextLink'] ?? '' ),
			'delta'   => (string) ( $json['@odata.deltaLink'] ?? '' ),
		);
	}

	/**
	 * Stage two: fetch ONE message's body (only ever called for in-scope mail).
	 *
	 * @return array|WP_Error { content: string, format: 'text'|'html' }
	 */
	public static function fetch_body( int $account_id, string $ms_message_id ) {
		$url  = self::GRAPH . '/me/messages/' . rawurlencode( $ms_message_id ) . '?$select=body';
		$json = self::graph_get( $account_id, $url );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		$body = isset( $json['body'] ) && is_array( $json['body'] ) ? $json['body'] : array();
		$fmt  = ( 'html' === strtolower( (string) ( $body['contentType'] ?? 'text' ) ) ) ? 'html' : 'text';
		return array(
			'content' => (string) ( $body['content'] ?? '' ),
			'format'  => $fmt,
		);
	}

	/** @var int Seconds Graph asked us to wait after the last throttle (429/5xx), for the caller's backoff. */
	private static $last_retry_after = 0;

	/** Seconds Graph asked us to wait after the last request (0 = it did not ask). */
	public static function retry_after(): int {
		return (int) self::$last_retry_after;
	}

	/** Remember the answer's Retry-After: seconds, or a date. */
	private static function note_wait( $resp ): void {
		$ra = (string) wp_remote_retrieve_header( $resp, 'retry-after' );
		if ( '' !== $ra ) {
			self::$last_retry_after = is_numeric( $ra ) ? max( 0, (int) $ra ) : max( 0, (int) ( strtotime( $ra ) - time() ) );
		}
	}

	/**
	 * Authenticated Graph POST (JSON). Write twin of graph_get. Used by the send path.
	 *
	 * @return array|WP_Error Decoded JSON, or array() for an empty 2xx (e.g. 202 from sendMail).
	 */
	public static function graph_post( int $account_id, string $url, array $body ) {
		return self::graph_write( 'POST', $account_id, $url, $body );
	}

	/**
	 * Authenticated Graph PATCH (JSON). Used by the triage path — e.g. { isRead } — and by the send
	 * path to set a draft's body/recipients before sending.
	 *
	 * @return array|WP_Error Decoded JSON, or array() for an empty 2xx.
	 */
	public static function graph_patch( int $account_id, string $url, array $body ) {
		return self::graph_write( 'PATCH', $account_id, $url, $body );
	}

	/** Shared JSON-write core for graph_post/graph_patch — one token + error ladder. */
	private static function graph_write( string $method, int $account_id, string $url, array $body ) {
		self::$last_retry_after = 0;
		$token = ZIB_Vault::get_access_token( $account_id );
		if ( is_wp_error( $token ) ) {
			// Nothing has gone to Graph yet, and data 'stage' => 'token' says so: a refresh's own network error has the same
			// code (zib_net) as a write that got no answer. The code and the words stay as they were.
			$data = $token->get_error_data();
			return new WP_Error( $token->get_error_code(), $token->get_error_message(), array( 'stage' => 'token' ) + ( is_array( $data ) ? $data : array() ) );
		}
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Accept'        => 'application/json',
			'Content-Type'  => 'application/json',
		) + self::id_headers();
		$resp = self::http( $method, $url, array(
			'timeout' => 25,
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $resp ) ) {
			return new WP_Error( 'zib_net', $resp->get_error_message(), array( 'cause' => (string) $resp->get_error_code() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$json = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( $code >= 200 && $code < 300 ) {
			return is_array( $json ) ? $json : array(); // 200/201/202 / empty body = success
		}
		if ( 401 === $code ) {
			return new WP_Error( 'zib_graph_401', 'Graph rejected the token.' );
		}
		if ( 403 === $code ) {
			// Missing Mail.Send / Mail.ReadWrite consent lands here — the caller maps it to "reconnect".
			return new WP_Error( 'zib_graph_403', 'Graph denied the write (permission not granted; reconnect to enable it).' );
		}
		if ( 429 === $code || $code >= 500 ) {
			self::note_wait( $resp );
			// The status rides along, so a send can tell a 429 (refused: nothing went) from a 5xx (it may have gone).
			return new WP_Error( 'zib_graph_transient', 'Graph is throttling or unavailable (' . $code . ').', array( 'http' => $code ) );
		}
		$gmsg = ( is_array( $json ) && isset( $json['error']['message'] ) ) ? (string) $json['error']['message'] : '';
		return new WP_Error( 'zib_graph_' . $code, 'Graph error ' . $code . ( '' !== $gmsg ? ': ' . $gmsg : '.' ) );
	}

	/** Send a BRAND-NEW message. POST /me/sendMail (202, empty body). No message id → no Prefer header. */
	public static function send_new( int $account_id, array $message, bool $save_to_sent = true ) {
		return self::graph_post( $account_id, self::GRAPH . '/me/sendMail', array(
			'message'         => $message,
			'saveToSentItems' => (bool) $save_to_sent,
		) );
	}

	/**
	 * REPLY / REPLY-ALL preserving the owner's spacing. Graph's /reply action collapses a comment's blank
	 * lines, so instead: createReply(All) → the draft carries the quoted original as HTML → PREPEND the
	 * owner's spacing-preserving HTML above the quote → send the draft. Threading (In-Reply-To /
	 * References) is set by createReply and survives the body PATCH.
	 */
	public static function send_reply_html( int $account_id, string $ms_message_id, string $comment_html, bool $all = false ) {
		$verb  = $all ? 'createReplyAll' : 'createReply';
		$draft = self::graph_post( $account_id, self::GRAPH . '/me/messages/' . rawurlencode( $ms_message_id ) . '/' . $verb, array() );
		if ( is_wp_error( $draft ) ) { return $draft; }
		$draft_id = (string) ( $draft['id'] ?? '' );
		if ( '' === $draft_id ) { return new WP_Error( 'zib_graph_draft', 'Reply draft was not created.' ); }
		$body  = self::prepend_into_body( $comment_html, (string) ( $draft['body']['content'] ?? '' ) );
		$patch = self::graph_patch( $account_id, self::GRAPH . '/me/messages/' . rawurlencode( $draft_id ), array( 'body' => array( 'contentType' => 'HTML', 'content' => $body ) ) );
		if ( is_wp_error( $patch ) ) { return $patch; }
		return self::send_draft( $account_id, $draft_id );
	}

	/** Send a finished draft. This is the one step whose failure does not prove that nothing went: data 'stage' => 'send'. */
	private static function send_draft( int $account_id, string $draft_id ) {
		$sent = self::graph_post( $account_id, self::GRAPH . '/me/messages/' . rawurlencode( $draft_id ) . '/send', array() );
		if ( ! is_wp_error( $sent ) ) { return $sent; }
		$data = $sent->get_error_data();
		return new WP_Error( $sent->get_error_code(), $sent->get_error_message(), ( is_array( $data ) ? $data : array() ) + array( 'stage' => 'send' ) );
	}

	/**
	 * FORWARD preserving the owner's spacing. Same shape as send_reply_html: createForward → prepend the
	 * owner's HTML above the quoted original AND set toRecipients on the draft → send.
	 */
	public static function send_forward_html( int $account_id, string $ms_message_id, string $comment_html, array $to_recipients ) {
		$draft = self::graph_post( $account_id, self::GRAPH . '/me/messages/' . rawurlencode( $ms_message_id ) . '/createForward', array() );
		if ( is_wp_error( $draft ) ) { return $draft; }
		$draft_id = (string) ( $draft['id'] ?? '' );
		if ( '' === $draft_id ) { return new WP_Error( 'zib_graph_draft', 'Forward draft was not created.' ); }
		$body  = self::prepend_into_body( $comment_html, (string) ( $draft['body']['content'] ?? '' ) );
		$patch = self::graph_patch( $account_id, self::GRAPH . '/me/messages/' . rawurlencode( $draft_id ), array( 'body' => array( 'contentType' => 'HTML', 'content' => $body ), 'toRecipients' => $to_recipients ) );
		if ( is_wp_error( $patch ) ) { return $patch; }
		return self::send_draft( $account_id, $draft_id );
	}

	// ── the same three sends WITH Vault documents ─────────────────────────────────
	//
	// One shape for all three, so an email with documents is built the same way whichever Send the
	// owner pressed (the Email app's, or the chat's Confirm): a DRAFT (createReply / createReplyAll /
	// createForward, or POST /me/messages for a new one) → its body PATCHed → each file ATTACHED to the
	// draft → the draft SENT. Still only reached through the owner-gated, audited Gatekeeper
	// (owner_send_compose). A failure after the draft exists leaves it in Drafts, as the reply path
	// always has — the connector never hard-deletes (INV-WRITE).

	/** Files at or under this many bytes go in one POST; larger ones through an upload session. */
	const ATTACH_INLINE_MAX = 3000000;
	/** Upload-session chunk: a multiple of 320 KiB, as Graph asks (12 × 327,680). */
	const UPLOAD_CHUNK = 3932160;

	/**
	 * Send a reply, reply-all, forward or new message carrying $attachments, through a draft.
	 *
	 * @param string $mode          reply | replyall | forward | new
	 * @param string $ms_message_id the original's Graph id (reply / forward); '' for new
	 * @param array  $message       new: {subject, toRecipients, ccRecipients?}; forward: {toRecipients}
	 * @param string $html          the composed body (comment + documents block), already safe HTML
	 * @param array  $attachments   list of {name, mime, bytes}
	 * @param int    $deadline      unix time; past it, stop BEFORE /send
	 * @return array|WP_Error       an error from the final /send carries data {stage: 'send'} - it may have gone
	 */
	public static function send_with_attachments( int $account_id, string $mode, string $ms_message_id, array $message, string $html, array $attachments, int $deadline = 0 ) {
		if ( 'new' === $mode ) {
			$draft = self::graph_post( $account_id, self::GRAPH . '/me/messages', array_merge( $message, array(
				'body' => array( 'contentType' => 'HTML', 'content' => $html ),
			) ) );
		} else {
			$verb  = 'forward' === $mode ? 'createForward' : ( 'replyall' === $mode ? 'createReplyAll' : 'createReply' );
			$draft = self::graph_post( $account_id, self::GRAPH . '/me/messages/' . rawurlencode( $ms_message_id ) . '/' . $verb, array() );
		}
		if ( is_wp_error( $draft ) ) { return $draft; }
		$draft_id = (string) ( $draft['id'] ?? '' );
		if ( '' === $draft_id ) { return new WP_Error( 'zib_graph_draft', 'The draft was not created.' ); }
		$base = self::GRAPH . '/me/messages/' . rawurlencode( $draft_id );
		if ( 'new' !== $mode ) {
			$patch = array( 'body' => array( 'contentType' => 'HTML', 'content' => self::prepend_into_body( $html, (string) ( $draft['body']['content'] ?? '' ) ) ) );
			if ( 'forward' === $mode ) { $patch['toRecipients'] = (array) ( $message['toRecipients'] ?? array() ); }
			$p = self::graph_patch( $account_id, $base, $patch );
			if ( is_wp_error( $p ) ) { return $p; }
		}
		foreach ( $attachments as $att ) {
			$r = self::attach_to_draft( $account_id, $draft_id, (string) $att['name'], (string) $att['mime'], (string) $att['bytes'], $deadline );
			if ( is_wp_error( $r ) ) { return $r; }
		}
		if ( $deadline > 0 && time() > $deadline ) {
			return new WP_Error( 'zib_too_slow', 'The email took too long to prepare, so it was not sent.' );
		}
		$sent = self::graph_post( $account_id, $base . '/send', array() );
		if ( is_wp_error( $sent ) ) {
			// The one step whose failure does not prove nothing went: a timeout or a 5xx here may follow a delivery.
			return new WP_Error( $sent->get_error_code(), $sent->get_error_message(), array( 'stage' => 'send' ) );
		}
		return $sent;
	}

	/**
	 * A new email left in the Drafts folder, with files on it. NOTHING IS SENT. The draft's own web address comes back with it;
	 * when a file could not be put on, the error's data says `stage` => 'attach', and the draft stands without it.
	 *
	 * @param array $message     { subject, toRecipients }
	 * @param array $attachments list of { name, mime, bytes }
	 * @return array|WP_Error { id, link }
	 */
	public static function new_draft( int $account_id, array $message, string $html, array $attachments ) {
		$draft = self::graph_post( $account_id, self::GRAPH . '/me/messages', array_merge( $message, array( 'body' => array( 'contentType' => 'HTML', 'content' => $html ) ) ) );
		if ( is_wp_error( $draft ) ) { return $draft; }
		$id = (string) ( $draft['id'] ?? '' );
		if ( '' === $id ) { return new WP_Error( 'zib_graph_draft', 'The draft was not created.' ); }
		foreach ( $attachments as $att ) {
			$r = self::attach_to_draft( $account_id, $id, (string) $att['name'], (string) $att['mime'], (string) $att['bytes'] );
			if ( is_wp_error( $r ) ) { return new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'stage' => 'attach' ) ); }
		}
		// Only the mail service's own address is ever shown as a link.
		$link = (string) ( $draft['webLink'] ?? '' );
		return array( 'id' => $id, 'link' => preg_match( '#^https://[a-z0-9.-]+\.(?:office\.com|office365\.com|outlook\.com|live\.com|microsoft\.com)/#i', $link ) ? $link : '' );
	}

	/** One file onto a draft: a single POST up to ATTACH_INLINE_MAX, an upload session above it. */
	public static function attach_to_draft( int $account_id, string $draft_id, string $name, string $mime, string $bytes, int $deadline = 0 ) {
		if ( $deadline > 0 && time() > $deadline ) { // before every file, small ones too
			return new WP_Error( 'zib_too_slow', 'The email took too long to prepare, so it was not sent.' );
		}
		$base = self::GRAPH . '/me/messages/' . rawurlencode( $draft_id ) . '/attachments';
		$size = strlen( $bytes );
		$name = '' !== $name ? $name : 'document';
		$mime = '' !== $mime ? $mime : 'application/octet-stream';
		if ( $size <= self::ATTACH_INLINE_MAX ) {
			return self::graph_post( $account_id, $base, array(
				'@odata.type'  => '#microsoft.graph.fileAttachment',
				'name'         => $name,
				'contentType'  => $mime,
				'contentBytes' => base64_encode( $bytes ),
			) );
		}
		$session = self::graph_post( $account_id, $base . '/createUploadSession', array(
			'AttachmentItem' => array( 'attachmentType' => 'file', 'name' => $name, 'size' => $size, 'contentType' => $mime ),
		) );
		if ( is_wp_error( $session ) ) { return $session; }
		$url = (string) ( $session['uploadUrl'] ?? '' );
		// The upload URL is Graph's own pre-authorized address on the Outlook host; anything else is not sent bytes.
		if ( '' === $url || ! preg_match( '#^https://[a-z0-9.-]+\.(office\.com|office365\.com|outlook\.com|microsoft\.com)/#i', $url ) ) {
			return new WP_Error( 'zib_graph_upload', 'Graph did not give an upload address.' );
		}
		for ( $start = 0; $start < $size; $start += self::UPLOAD_CHUNK ) {
			if ( $deadline > 0 && time() > $deadline ) {
				return new WP_Error( 'zib_too_slow', 'The email took too long to prepare, so it was not sent.' );
			}
			$chunk = substr( $bytes, $start, self::UPLOAD_CHUNK );
			$end   = $start + strlen( $chunk ) - 1;
			// No Authorization header: the upload URL carries its own token (Graph's rule for upload sessions).
			$resp = wp_remote_request( $url, array(
				'method'      => 'PUT',
				// never past the budget by more than a few seconds: many hosts end a request at 60
				'timeout'     => $deadline > 0 ? max( 5, min( 30, $deadline + 10 - time() ) ) : 30,
				'redirection' => 0, // the pinned host only, never where it might redirect
				'headers' => array(
					'Content-Type'   => 'application/octet-stream',
					'Content-Length' => (string) strlen( $chunk ),
					'Content-Range'  => 'bytes ' . $start . '-' . $end . '/' . $size,
				),
				'body'    => $chunk,
			) );
			if ( is_wp_error( $resp ) ) { return new WP_Error( 'zib_net', $resp->get_error_message() ); }
			$code = (int) wp_remote_retrieve_response_code( $resp );
			if ( 429 === $code || $code >= 500 ) { return new WP_Error( 'zib_graph_transient', 'Graph is throttling or unavailable (' . $code . ').' ); }
			if ( $code < 200 || $code >= 300 ) { return new WP_Error( 'zib_graph_upload', 'The file upload was refused (' . $code . ').' ); }
		}
		return array();
	}

	/** Insert the owner's HTML comment at the top of the reply/forward's visible body (just after the
	 *  <body> tag, or prepended if there is none). The quoted original stays beneath it. */
	private static function prepend_into_body( string $comment_html, string $original_html ): string {
		if ( '' === $original_html ) { return $comment_html; }
		if ( preg_match( '/<body[^>]*>/i', $original_html, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos = (int) $m[0][1] + strlen( (string) $m[0][0] );
			return substr( $original_html, 0, $pos ) . $comment_html . substr( $original_html, $pos );
		}
		return $comment_html . $original_html;
	}

	/** Set an indexed message's read state. PATCH /me/messages/{id} { isRead }. */
	public static function set_read( int $account_id, string $ms_message_id, bool $is_read ) {
		$url = self::GRAPH . '/me/messages/' . rawurlencode( $ms_message_id );
		return self::graph_patch( $account_id, $url, array( 'isRead' => (bool) $is_read ) );
	}

	/**
	 * MOVE an indexed message to another folder. POST /me/messages/{id}/move { destinationId }.
	 * $destination is a well-known name ('deleteditems' | 'archive' | 'junkemail' | 'inbox' | …) or a
	 * concrete mailFolder id. Graph returns the moved message, with its folder (parentFolderId) and its id: a new one,
	 * unless the ids are lasting ones (id_headers()).
	 */
	public static function move_message( int $account_id, string $ms_message_id, string $destination ) {
		$url = self::GRAPH . '/me/messages/' . rawurlencode( $ms_message_id ) . '/move';
		return self::graph_post( $account_id, $url, array( 'destinationId' => $destination ) );
	}

	// ── the folders of a mailbox ──────────────────────────────────────────────────
	//
	// Microsoft tells what changed folder by folder, never for a whole mailbox, so reading every folder starts with finding
	// them. A plain list of /me/mailFolders leaves out two kinds: folders inside folders (they hang off childFolders) and
	// hidden ones, which have to be known to be left out. The walk asks for both.

	const FOLDER_SELECT    = 'id,displayName,parentFolderId,childFolderCount,totalItemCount';
	const MAX_FOLDERS      = 500; // a mailbox with more is read up to here
	const MAX_FOLDER_PAGES = 60;

	/** Folders Microsoft finds by a fixed name, whatever the mailbox calls them ("Posteingang", "Éléments envoyés"). At most 20. */
	const KNOWN_FOLDERS = array(
		'inbox', 'sentitems', 'drafts', 'archive', 'junkemail', 'deleteditems', 'outbox', 'conversationhistory',
		'syncissues', 'conflicts', 'localfailures', 'serverfailures', 'recoverableitemsdeletions',
	);

	/** Remembered for a week: this service does not give wellKnownName in the list, so it is not asked for first each time. */
	const NO_KNOWN_NAMES = 'zib_folders_plain_list';

	/**
	 * Every mail folder, the hidden ones included.
	 *
	 * The fixed name (wellKnownName) is asked for with the list; where that is refused, the list is read without it, and
	 * known_folders() can tell the names.
	 *
	 * @return array|WP_Error { folders: array[] (normalize_folder()), complete: bool, stopped: WP_Error|null }
	 *                        complete: false when a part could not be read or the list was cut, so a folder that is missing
	 *                        in it may still be there. stopped: "slow down", or server trouble, ended the walk half way.
	 */
	public static function list_all_folders( int $account_id ) {
		$plain = (bool) get_transient( self::NO_KNOWN_NAMES );
		$res   = self::walk_folders( $account_id, $plain ? self::FOLDER_SELECT : self::FOLDER_SELECT . ',wellKnownName' );
		if ( ! $plain && is_wp_error( $res ) && preg_match( '/^zib_graph_4\d\d$/', (string) $res->get_error_code() ) && 'zib_graph_401' !== $res->get_error_code() ) {
			$res = self::walk_folders( $account_id, self::FOLDER_SELECT );
			if ( ! is_wp_error( $res ) ) {
				set_transient( self::NO_KNOWN_NAMES, 1, WEEK_IN_SECONDS );
			}
		}
		return $res;
	}

	/**
	 * Only the very first request can fail the walk. A folder that will not open later is passed over with what is in it, so
	 * one of them never hides the rest; at "slow down" the walk ends with what it has.
	 */
	private static function walk_folders( int $account_id, string $select ) {
		$tail     = '?includeHiddenFolders=true&$top=100&$select=' . rawurlencode( $select );
		$queue    = array( self::GRAPH . '/me/mailFolders' . $tail );
		$out      = array();
		$pages    = 0;
		$complete = true;
		$stopped  = null;
		while ( $queue && $pages < self::MAX_FOLDER_PAGES && count( $out ) < self::MAX_FOLDERS ) {
			$json = self::graph_get( $account_id, (string) array_shift( $queue ), true );
			if ( is_wp_error( $json ) ) {
				if ( 0 === $pages ) {
					return $json;
				}
				$complete = false;
				if ( 'zib_graph_transient' === $json->get_error_code() ) {
					$stopped = $json;
					break;
				}
				continue;
			}
			$pages++;
			$page = self::parse_folder_page( $json );
			foreach ( $page['folders'] as $f ) {
				if ( '' === $f['id'] || isset( $out[ $f['id'] ] ) ) {
					continue; // seen already: nothing is walked twice
				}
				$out[ $f['id'] ] = $f;
				if ( $f['child_count'] > 0 ) {
					$queue[] = self::GRAPH . '/me/mailFolders/' . rawurlencode( $f['id'] ) . '/childFolders' . $tail;
				}
			}
			if ( '' !== $page['next'] ) {
				$queue[] = $page['next'];
			}
		}
		return array( 'folders' => array_values( $out ), 'complete' => $complete && ! $queue, 'stopped' => $stopped );
	}

	/** PURE: the folders and the next link of one page of a list of folders. */
	public static function parse_folder_page( array $json ): array {
		$folders = array();
		foreach ( (array) ( $json['value'] ?? array() ) as $raw ) {
			if ( is_array( $raw ) ) {
				$folders[] = self::normalize_folder( $raw );
			}
		}
		return array( 'folders' => $folders, 'next' => (string) ( $json['@odata.nextLink'] ?? '' ) );
	}

	/** PURE: one folder in the shape the app uses. */
	public static function normalize_folder( array $raw ): array {
		return array(
			'id'           => (string) ( $raw['id'] ?? '' ),
			'display_name' => (string) ( $raw['displayName'] ?? '' ),
			'parent_ms_id' => (string) ( $raw['parentFolderId'] ?? '' ),
			'well_known'   => strtolower( trim( (string) ( $raw['wellKnownName'] ?? '' ) ) ),
			'child_count'  => (int) ( $raw['childFolderCount'] ?? 0 ),
			'total_items'  => (int) ( $raw['totalItemCount'] ?? 0 ),
		);
	}

	/**
	 * Which folder is Inbox, which is Sent, and so on (KNOWN_FOLDERS), in a mailbox of any language: one request for all of
	 * them. A folder the mailbox does not have is left out of the answer; when nothing can be told, it is empty.
	 *
	 * @return array<string,string> folder id => fixed name
	 */
	public static function known_folders( int $account_id ): array {
		$ask = array();
		foreach ( self::KNOWN_FOLDERS as $name ) {
			$ask[] = array( 'id' => $name, 'method' => 'GET', 'url' => '/me/mailFolders/' . $name . '?$select=id', 'headers' => array( 'Prefer' => self::LASTING_IDS ) );
		}
		$json = self::graph_post( $account_id, self::GRAPH . '/$batch', array( 'requests' => $ask ) );
		$out  = array();
		foreach ( is_wp_error( $json ) ? array() : (array) ( $json['responses'] ?? array() ) as $r ) {
			$id = is_array( $r ) && 200 === (int) ( $r['status'] ?? 0 ) ? (string) ( $r['body']['id'] ?? '' ) : '';
			if ( '' !== $id && in_array( $r['id'] ?? '', self::KNOWN_FOLDERS, true ) ) {
				$out[ $id ] = (string) $r['id'];
			}
		}
		return $out;
	}

	/**
	 * Attachment metadata list for a message. $select lists only BASE attachment properties —
	 * contentId lives on the fileAttachment subtype, not the base type, so selecting it 400s the
	 * whole polymorphic list; the cid is read from the full object (get_attachment) instead.
	 *
	 * @return array|WP_Error Graph attachment metadata objects (the value[] array), or WP_Error.
	 */
	public static function list_attachments( int $account_id, string $ms_message_id ) {
		$url  = self::GRAPH . '/me/messages/' . rawurlencode( $ms_message_id )
			. '/attachments?$select=' . rawurlencode( 'id,name,contentType,size,isInline' );
		$json = self::graph_get( $account_id, $url );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		return ( isset( $json['value'] ) && is_array( $json['value'] ) ) ? $json['value'] : array();
	}

	/**
	 * Fetch ONE attachment in full — a fileAttachment carries contentBytes (base64). The caller
	 * re-classifies the full object (type / isInline / contentType / size) before serving any bytes;
	 * this method is a thin authenticated GET, nothing more.
	 *
	 * @return array|WP_Error The Graph attachment object, or WP_Error.
	 */
	public static function get_attachment( int $account_id, string $ms_message_id, string $att_id ) {
		$url  = self::GRAPH . '/me/messages/' . rawurlencode( $ms_message_id )
			. '/attachments/' . rawurlencode( $att_id );
		$json = self::graph_get( $account_id, $url );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		return is_array( $json ) ? $json : array();
	}
}
