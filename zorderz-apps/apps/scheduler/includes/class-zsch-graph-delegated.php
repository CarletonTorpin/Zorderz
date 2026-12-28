<?php
/**
 * ZSCH_Graph_Delegated — delegated-auth Microsoft Graph client.
 *
 * A SECOND, separate Microsoft surface: per-user OAuth (authorization-code)
 * against a multi-tenant app registration, so staff can connect their own
 * M365 mailboxes AND outside-tenant accounts as conflict calendars. It shares
 * nothing with the one connection for a whole team (ZSCH_Graph): separate app
 * registration, separate secret option.
 *
 * Surface: authorization URL, code exchange, token refresh, identity (/me), the
 * calendar list (/me/calendars), busy times out of a calendar (ZSCH_Sync), and
 * entries into one (ZSCH_Writeback: find, create, patch, delete).
 *
 * AUTHORITY: /organizations (any work/school tenant, no personal MSA) — per
 * the plan; flipping to /common later is a config change plus an MSA
 * free/busy code path, deliberately out of scope.
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Graph_Delegated {

	const AUTHORITY = 'https://login.microsoftonline.com/organizations';
	const GRAPH     = 'https://graph.microsoft.com/v1.0';

	/** What is asked of everybody who connects a calendar: reading. */
	const SCOPES = 'openid profile email offline_access User.Read Calendars.Read';

	/**
	 * What is asked of a person who wants their appointments put into their calendar: the same, with Calendars.ReadWrite in
	 * the place of its reading half. They allow it themselves; no administrator of their organization has to, unless that
	 * organization has switched people's own consent off.
	 */
	const SCOPES_WRITE = 'openid profile email offline_access User.Read Calendars.ReadWrite';

	/** The name of the mark on an entry of ours. The id in it is this app's own; both together are what is looked for. */
	const MARK_ID = 'String {6f0c0a5e-2d0b-4b7e-9a53-7c1f4be1d2a9} Name ' . ZSCH_Writeback::STAMP_KEY;

	private static function scopes( bool $write ): string {
		return $write ? self::SCOPES_WRITE : self::SCOPES;
	}

	/**
	 * Build the Microsoft sign-in URL.
	 *
	 * @param string $state Signed state blob.
	 * @param bool   $write Ask for writing too.
	 * @return string|WP_Error
	 */
	public static function auth_url( string $state, bool $write = false ) {
		$client_id = ZSCH_Settings::conncal_config()['ms_client_id'];
		if ( '' === $client_id ) {
			return new WP_Error( 'zsch_ms_unconfigured', 'Microsoft Calendar connection is not configured.' );
		}
		return self::AUTHORITY . '/oauth2/v2.0/authorize?' . http_build_query( array(
			'client_id'     => $client_id,
			'response_type' => 'code',
			'redirect_uri'  => ZSCH_OAuth::redirect_uri( 'microsoft' ),
			'response_mode' => 'query',
			'scope'         => self::scopes( $write ),
			'prompt'        => 'select_account',
			'state'         => $state,
		) );
	}

	/**
	 * Exchange an authorization code for tokens.
	 *
	 * @param string $code
	 * @param bool   $write The same as in auth_url(): the two must ask for one thing.
	 * @return array|WP_Error {access_token, refresh_token, expires_in, id_token, scope}
	 */
	public static function exchange_code( string $code, bool $write = false ) {
		$cfg = ZSCH_Settings::conncal_config();
		return self::token_request( array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'client_id'     => $cfg['ms_client_id'],
			'client_secret' => ZSCH_Settings::ms_delegated_secret(),
			'redirect_uri'  => ZSCH_OAuth::redirect_uri( 'microsoft' ),
			'scope'         => self::scopes( $write ),
		) );
	}

	/**
	 * Refresh an access token. Microsoft ROTATES the refresh token on every
	 * use — the caller (ZSCH_Vault) persists the returned pair atomically;
	 * losing the rotation strands the grant.
	 *
	 * @param string $refresh_token
	 * @param bool   $write Whether this account was given writing: Microsoft answers with exactly what is named.
	 * @return array|WP_Error
	 */
	public static function refresh_token( string $refresh_token, bool $write = false ) {
		$cfg = ZSCH_Settings::conncal_config();
		return self::token_request( array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh_token,
			'client_id'     => $cfg['ms_client_id'],
			'client_secret' => ZSCH_Settings::ms_delegated_secret(),
			'scope'         => self::scopes( $write ),
		) );
	}

	/** Shared token-endpoint POST with the invalid_grant / invalid_client split. */
	private static function token_request( array $body ) {
		$resp = wp_remote_post( self::AUTHORITY . '/oauth2/v2.0/token', array(
			'timeout' => 20,
			'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			'body'    => $body,
		) );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$json = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( $code >= 200 && $code < 300 && ! empty( $json['access_token'] ) ) {
			return $json;
		}
		$err = is_array( $json ) ? (string) ( $json['error'] ?? 'unknown' ) : 'unknown';
		// Log Microsoft's full error_description (carries the
		// AADSTS code that names the exact cause) + which correlation id, so an
		// invalid_client/invalid_grant can be pinned precisely. Contains no
		// secret.
		$err_desc = is_array( $json ) ? (string) ( $json['error_description'] ?? '' ) : '';
		$err_desc = preg_replace( '/\s+/', ' ', $err_desc ); // collapse the multi-line AADSTS blob to one line.
		self::log( "token error HTTP {$code}: {$err} — desc: " . substr( $err_desc, 0, 400 ) );
		if ( 'invalid_grant' === $err || 'interaction_required' === $err ) {
			return new WP_Error( 'invalid_grant', 'Microsoft authorization is no longer valid.' );
		}
		if ( 'invalid_client' === $err || 'unauthorized_client' === $err ) {
			return new WP_Error( 'invalid_client', 'Microsoft client ID/secret rejected.' );
		}
		return new WP_Error( 'zsch_ms_token', 'Microsoft token request failed (HTTP ' . $code . ').' );
	}

	/**
	 * Identity claims from an id_token JWT (oid, tid, preferred_username).
	 * Same provenance argument as the Google client: this token came straight
	 * from the token endpoint over TLS in exchange for our secret.
	 *
	 * External identity key = "{tid}:{oid}" — oid alone is only unique within
	 * a tenant, and multi-tenant means several tenants.
	 *
	 * @param string $id_token
	 * @return array{external_id:string,email:string}
	 */
	public static function identity_from_id_token( string $id_token ): array {
		$parts = explode( '.', $id_token );
		if ( count( $parts ) !== 3 ) {
			return array( 'external_id' => '', 'email' => '' );
		}
		$payload = json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true );
		if ( ! is_array( $payload ) ) {
			return array( 'external_id' => '', 'email' => '' );
		}
		$oid = sanitize_text_field( (string) ( $payload['oid'] ?? '' ) );
		$tid = sanitize_text_field( (string) ( $payload['tid'] ?? '' ) );
		$eml = (string) ( $payload['preferred_username'] ?? ( $payload['email'] ?? '' ) );
		return array(
			'external_id' => ( '' !== $oid && '' !== $tid ) ? $tid . ':' . $oid : '',
			'email'       => sanitize_email( $eml ),
		);
	}

	/**
	 * The user's calendars (for the picker).
	 *
	 * @param int $account_id
	 * @return array|WP_Error [{id,name,primary,color,writable}]
	 */
	public static function calendar_list( int $account_id ) {
		$token = ZSCH_Vault::get_access_token( $account_id );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$resp = wp_remote_get(
			self::GRAPH . '/me/calendars?$select=id,name,isDefaultCalendar,hexColor,canEdit&$top=50',
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$json = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( 401 === $code ) {
			ZSCH_Vault::mark_reauth( $account_id, 'calendars 401' );
			return new WP_Error( 'zsch_reauth', 'This calendar needs to be reconnected.' );
		}
		if ( $code < 200 || $code >= 300 || ! is_array( $json ) ) {
			self::log( "calendars error HTTP {$code}" );
			return new WP_Error( 'zsch_ms_api', 'Could not list Microsoft calendars (HTTP ' . $code . ').' );
		}
		$out = array();
		foreach ( (array) ( $json['value'] ?? array() ) as $item ) {
			$out[] = array(
				'id'      => sanitize_text_field( (string) ( $item['id'] ?? '' ) ),
				'name'    => sanitize_text_field( (string) ( $item['name'] ?? '' ) ),
				'primary' => ! empty( $item['isDefaultCalendar'] ),
				'color'   => sanitize_text_field( (string) ( $item['hexColor'] ?? '' ) ),
				// A calendar somebody shares with them may be one they can only read.
				'writable' => ! isset( $item['canEdit'] ) || ! empty( $item['canEdit'] ),
			);
		}
		return $out;
	}

	/**
	 * Read one calendar's busy events over a UTC window.
	 *
	 * Uses calendarView (expands recurrences into instances) and asks Graph to
	 * return start/end in UTC via the Prefer header, so no Windows-zone mapping
	 * is needed. Events shown as FREE and cancelled instances are skipped — the
	 * mirror is a CONFLICT (busy) overlay, not a full copy. `sensitivity:private`
	 * events keep their times but drop the title (owner-privacy at the source).
	 * Pages @odata.nextLink to a sane guard.
	 *
	 * @param int    $account_id
	 * @param string $external_cal_id Graph calendar id.
	 * @param string $start_utc 'Y-m-d H:i:s' (UTC).
	 * @param string $end_utc   'Y-m-d H:i:s' (UTC).
	 * @param string $cursor    Reserved (delta link) — unused in poll mode.
	 * @return array|WP_Error { events:[{external_event_id,start_utc,end_utc,is_all_day,busy_status,title,categories}], cursor:string }
	 */
	public static function fetch_events( int $account_id, string $external_cal_id, string $start_utc, string $end_utc, string $cursor = '' ) {
		$token = ZSCH_Vault::get_access_token( $account_id );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$q = array(
			'startDateTime' => gmdate( 'Y-m-d\TH:i:s', strtotime( $start_utc . ' UTC' ) ),
			'endDateTime'   => gmdate( 'Y-m-d\TH:i:s', strtotime( $end_utc . ' UTC' ) ),
			// categories: the mark on a copy the app wrote here (ZSCH_Writeback::has_our_mark()).
			'$select'       => 'id,subject,start,end,isAllDay,showAs,isCancelled,sensitivity,categories',
			'$top'          => 100,
		);
		$url    = self::GRAPH . '/me/calendars/' . rawurlencode( $external_cal_id ) . '/calendarView?' . http_build_query( $q );
		$events = array();
		$guard  = 0;
		while ( '' !== $url && $guard < 25 ) {
			$guard++;
			$resp = wp_remote_get( $url, array(
				'timeout' => 25,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Prefer'        => 'outlook.timezone="UTC"',
				),
			) );
			if ( is_wp_error( $resp ) ) {
				return $resp;
			}
			$code = (int) wp_remote_retrieve_response_code( $resp );
			$json = json_decode( wp_remote_retrieve_body( $resp ), true );
			if ( 401 === $code ) {
				ZSCH_Vault::mark_reauth( $account_id, 'calendarView 401' );
				return new WP_Error( 'zsch_reauth', 'This calendar needs to be reconnected.' );
			}
			if ( $code < 200 || $code >= 300 || ! is_array( $json ) ) {
				self::log( "calendarView error HTTP {$code}" );
				return new WP_Error( 'zsch_ms_api', 'Could not read Microsoft calendar (HTTP ' . $code . ').' );
			}
			foreach ( (array) ( $json['value'] ?? array() ) as $ev ) {
				if ( ! empty( $ev['isCancelled'] ) ) {
					continue;
				}
				$show = strtolower( (string) ( $ev['showAs'] ?? 'busy' ) );
				if ( 'free' === $show ) {
					continue; // not a conflict
				}
				$s = self::graph_dt_to_utc( $ev['start'] ?? array() );
				$e = self::graph_dt_to_utc( $ev['end'] ?? array() );
				if ( '' === $s || '' === $e ) {
					continue;
				}
				$private = ( 'private' === strtolower( (string) ( $ev['sensitivity'] ?? '' ) ) );
				$events[] = array(
					'external_event_id' => (string) ( $ev['id'] ?? '' ),
					'start_utc'         => $s,
					'end_utc'           => $e,
					'is_all_day'        => ! empty( $ev['isAllDay'] ) ? 1 : 0,
					'busy_status'       => ( 'tentative' === $show ) ? 'tentative' : 'busy',
					'title'             => $private ? '' : sanitize_text_field( (string) ( $ev['subject'] ?? '' ) ),
					'categories'        => array_values( array_filter( (array) ( $ev['categories'] ?? array() ), 'is_string' ) ),
				);
			}
			$url = isset( $json['@odata.nextLink'] ) ? (string) $json['@odata.nextLink'] : '';
		}
		return array( 'events' => $events, 'cursor' => '' );
	}

	// ── entries into a calendar (ZSCH_Writeback) ──────────────────

	/**
	 * Has this calendar an entry that carries this mark already? Asked before a new one is made, so that an entry whose
	 * answer never came back, or one an earlier connection left behind, is taken up again instead of made twice.
	 *
	 * @return string|WP_Error the entry's id, '' for none
	 */
	public static function find_event( int $account_id, string $external_cal_id, string $mark, int $seconds = 25 ) {
		$q   = static function ( string $s ): string { return "'" . str_replace( "'", "''", $s ) . "'"; };
		$url = self::GRAPH . '/me/calendars/' . rawurlencode( $external_cal_id ) . '/events?' . http_build_query( array(
			'$filter' => 'singleValueExtendedProperties/Any(ep: ep/id eq ' . $q( self::MARK_ID ) . ' and ep/value eq ' . $q( $mark ) . ')',
			'$select' => 'id',
			'$top'    => 1,
		) );
		$res = self::event_request( $account_id, 'GET', $url, null, $seconds );
		return is_wp_error( $res ) ? $res : (string) ( $res['value'][0]['id'] ?? '' );
	}

	/**
	 * Put an entry into a person's calendar.
	 *
	 * `transactionId` is ours (a new one for every entry): Microsoft carries a request out once for each, so one whose
	 * answer was lost cannot make a second entry when it is sent again. The category is what a person sees on the entry,
	 * and what the readers know a copy by. It is set here only: what the person makes of it later is theirs.
	 *
	 * @param array  $entry what ZSCH_Writeback::event_payload() gives: already cut down to what this calendar may hold
	 * @param string $id    see above
	 * @return array|WP_Error { external_event_id, etag }
	 */
	public static function create_event( int $account_id, string $external_cal_id, array $entry, string $id, int $seconds = 25 ) {
		$body                  = self::to_graph_body( $entry );
		$body['transactionId'] = $id;
		$body['categories']    = array_values( array_filter( array( ZSCH_Writeback::category_label() ) ) );
		$body['singleValueExtendedProperties'] = array( array( 'id' => self::MARK_ID, 'value' => (string) ( $entry['mark'] ?? '' ) ) );
		$url = self::GRAPH . '/me/calendars/' . rawurlencode( $external_cal_id ) . '/events';
		return self::entry_of( self::event_request( $account_id, 'POST', $url, $body, $seconds ) );
	}

	/**
	 * Change an entry of ours. No etag is sent with it: when the person moved the entry in their own calendar, the time in
	 * the Schedule is still the right one. (Deleting it is different: 'zsch_gone', and it stays deleted.)
	 *
	 * @return array|WP_Error { external_event_id, etag }
	 */
	public static function patch_event( int $account_id, string $external_cal_id, string $external_event_id, array $entry, int $seconds = 25 ) {
		$url = self::GRAPH . '/me/events/' . rawurlencode( $external_event_id );
		return self::entry_of( self::event_request( $account_id, 'PATCH', $url, self::to_graph_body( $entry ), $seconds ) );
	}

	/**
	 * Take an entry of ours out. Already gone is what was wanted, and is said as 'zsch_gone'.
	 *
	 * @return true|WP_Error
	 */
	public static function delete_event( int $account_id, string $external_cal_id, string $external_event_id, int $seconds = 25 ) {
		$res = self::event_request( $account_id, 'DELETE', self::GRAPH . '/me/events/' . rawurlencode( $external_event_id ), null, $seconds );
		return is_wp_error( $res ) ? $res : true;
	}

	/** The id and etag in an answer. */
	private static function entry_of( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( '' === (string) ( $res['id'] ?? '' ) ) {
			return new WP_Error( 'zsch_no_answer', 'Microsoft did not say whether the entry was made.' );
		}
		return array( 'external_event_id' => (string) $res['id'], 'etag' => (string) ( $res['@odata.etag'] ?? '' ) );
	}

	/**
	 * An entry in Graph's own shape: the one the company's connection sends (a whole day is its rule too), without guests.
	 * Guests on a write in a person's name make their own mailbox invite everybody. The place is always sent, also when it
	 * is empty: a person who chose to show less must not keep an address in their calendar from before.
	 */
	private static function to_graph_body( array $entry ): array {
		unset( $entry['attendees'] );
		$body             = ZSCH_Graph::appt_to_graph( $entry );
		$body['location'] = array( 'displayName' => (string) ( $entry['location'] ?? '' ) );
		return $body;
	}

	/**
	 * One request about an entry, and what its answer means.
	 *
	 * A WP_Error whose data has `refused` says for certain that nothing was done. Without it (a line that broke, a
	 * server error) nobody knows, and ZSCH_Writeback goes and looks before it tries again.
	 *
	 * @return array|WP_Error
	 */
	private static function event_request( int $account_id, string $method, string $url, ?array $body, int $seconds ) {
		$token = ZSCH_Vault::get_access_token( $account_id );
		if ( is_wp_error( $token ) ) {
			return new WP_Error( $token->get_error_code(), $token->get_error_message(), array( 'refused' => true ) );
		}
		$args = array(
			'method'  => $method,
			'timeout' => $seconds,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$resp = wp_remote_request( $url, $args );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$json = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( $code >= 200 && $code < 300 ) {
			return is_array( $json ) ? $json : array();
		}
		self::log( "{$method} entry: HTTP {$code}" );
		$retry = (int) wp_remote_retrieve_header( $resp, 'retry-after' );
		$no    = array( 'refused' => true );
		if ( 401 === $code ) {
			ZSCH_Vault::mark_reauth( $account_id, $method . ' 401' );
			return new WP_Error( 'zsch_reauth', 'This calendar needs to be reconnected.', $no );
		}
		if ( 403 === $code ) {
			return new WP_Error( 'zsch_write_denied', 'Microsoft does not let this account add to this calendar.', $no );
		}
		if ( 404 === $code ) {
			return new WP_Error( 'zsch_gone', 'That entry is no longer in the calendar.', $no );
		}
		if ( 409 === $code ) {
			return new WP_Error( 'zsch_exists', 'That entry is in the calendar already.', $no );
		}
		if ( 429 === $code ) {
			return new WP_Error( 'zsch_throttled', 'Microsoft asks to slow down.', $no + array( 'retry_after' => max( 60, $retry ) ) );
		}
		return new WP_Error( 'zsch_ms_api', 'Microsoft answered with HTTP ' . $code . '.', $code < 500 ? $no : array( 'retry_after' => $retry ) );
	}

	/**
	 * Graph datetime object → 'Y-m-d H:i:s' UTC. With the Prefer header set to
	 * UTC the timeZone is 'UTC'; we still honour whatever it says and fall back
	 * to UTC. Strips Graph's 7-digit fractional seconds.
	 *
	 * @param mixed $dt { dateTime, timeZone }
	 * @return string '' on any parse failure.
	 */
	private static function graph_dt_to_utc( $dt ): string {
		if ( ! is_array( $dt ) || empty( $dt['dateTime'] ) ) {
			return '';
		}
		$raw = preg_replace( '/\.\d+$/', '', (string) $dt['dateTime'] );
		$tzs = (string) ( $dt['timeZone'] ?? 'UTC' );
		try {
			$zone = new DateTimeZone( '' === $tzs ? 'UTC' : $tzs );
		} catch ( Exception $e ) {
			$zone = new DateTimeZone( 'UTC' );
		}
		try {
			$d = new DateTime( $raw, $zone );
			$d->setTimezone( new DateTimeZone( 'UTC' ) );
			return $d->format( 'Y-m-d H:i:s' );
		} catch ( Exception $e ) {
			return '';
		}
	}

	/**
	 * Called when a person disconnects their calendar (ZSCH_OAuth). It does nothing: Microsoft has no address at
	 * which an app can take back a delegated token. Disconnecting deletes the token here, and the subscription
	 * at Microsoft ends by itself.
	 */
	public static function revoke( string $token ): void {
		unset( $token );
	}

	private static function log( string $msg ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ZSCH Graph Delegated: ' . $msg );
		}
	}
}
