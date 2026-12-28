<?php
/**
 * ZSCH_Google — hand-rolled Google Calendar/OAuth REST client (wp_remote_*).
 *
 * Surface: authorization URL, code exchange, token refresh, identity (id_token
 * claims), the calendar list (for the picker), busy times out of a calendar
 * (ZSCH_Sync), and entries into one (ZSCH_Writeback: find, create, patch,
 * delete). No SDKs, no Composer — same posture as ZSCH_Graph / ZDZ_Core_Nutshell.
 *
 * IDENTITY: a Google Account is keyed by its immutable `sub` claim, NEVER by
 * email — a Google login may use any address (e.g. name@example.com), including
 * non-Gmail domains. Email is kept as a display label only.
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Google {

	const AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
	const API_BASE  = 'https://www.googleapis.com/calendar/v3';

	/** Read-only scopes (sensitive, not restricted — no CASA). */
	const SCOPES = 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/calendar.calendarlist.readonly https://www.googleapis.com/auth/calendar.events.readonly';

	/**
	 * What is asked of a person who wants their appointments put into their calendar: the same, with
	 * calendar.events in the place of its reading half. Nobody else is ever asked for it.
	 */
	const SCOPES_WRITE = 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/calendar.calendarlist.readonly https://www.googleapis.com/auth/calendar.events';

	/**
	 * Build the consent-screen URL.
	 *
	 * access_type=offline + prompt=consent forces a refresh token even on a
	 * reconnect; select_account shows the account chooser for people with
	 * multiple Google identities.
	 *
	 * @param string $state Signed state blob.
	 * @param bool   $write Ask for writing too.
	 * @return string|WP_Error
	 */
	public static function auth_url( string $state, bool $write = false ) {
		$client_id = ZSCH_Settings::conncal_config()['google_client_id'];
		if ( '' === $client_id ) {
			return new WP_Error( 'zsch_google_unconfigured', 'Google Calendar connection is not configured.' );
		}
		return self::AUTH_URL . '?' . http_build_query( array(
			'client_id'              => $client_id,
			'redirect_uri'           => ZSCH_OAuth::redirect_uri( 'google' ),
			'response_type'          => 'code',
			'scope'                  => $write ? self::SCOPES_WRITE : self::SCOPES,
			'access_type'            => 'offline',
			'prompt'                 => 'consent select_account',
			'include_granted_scopes' => 'true',
			'state'                  => $state,
		) );
	}

	/**
	 * Exchange an authorization code for tokens.
	 *
	 * @param string $code
	 * @return array|WP_Error {access_token, refresh_token, expires_in, id_token, scope}
	 */
	public static function exchange_code( string $code ) {
		$cfg = ZSCH_Settings::conncal_config();
		return self::token_request( array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'client_id'     => $cfg['google_client_id'],
			'client_secret' => ZSCH_Settings::google_secret(),
			'redirect_uri'  => ZSCH_OAuth::redirect_uri( 'google' ),
		) );
	}

	/**
	 * Refresh an access token. Google does NOT rotate the refresh token —
	 * the response usually omits refresh_token entirely (vault keeps the old).
	 *
	 * @param string $refresh_token
	 * @return array|WP_Error
	 */
	public static function refresh_token( string $refresh_token ) {
		$cfg = ZSCH_Settings::conncal_config();
		return self::token_request( array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh_token,
			'client_id'     => $cfg['google_client_id'],
			'client_secret' => ZSCH_Settings::google_secret(),
		) );
	}

	/** Shared token-endpoint POST with the invalid_grant / invalid_client split. */
	private static function token_request( array $body ) {
		$resp = wp_remote_post( self::TOKEN_URL, array(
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
		// Google's error_description says what is wrong; no secret is in it.
		$err_desc = is_array( $json ) ? (string) ( $json['error_description'] ?? '' ) : '';
		$err_desc = preg_replace( '/\s+/', ' ', $err_desc );
		self::log( "token error HTTP {$code}: {$err} — desc: " . substr( $err_desc, 0, 400 ) );
		if ( 'invalid_grant' === $err ) {
			return new WP_Error( 'invalid_grant', 'Google authorization is no longer valid.' );
		}
		if ( 'invalid_client' === $err || 'unauthorized_client' === $err ) {
			return new WP_Error( 'invalid_client', 'Google client ID/secret rejected.' );
		}
		return new WP_Error( 'zsch_google_token', 'Google token request failed (HTTP ' . $code . ').' );
	}

	/**
	 * Identity claims from an id_token (JWT). We only need `sub` and `email`,
	 * and the token just arrived over TLS DIRECTLY from Google's token
	 * endpoint in exchange for our client secret — that provenance is the
	 * trust anchor, so decoding without signature verification is standard
	 * and safe HERE (never do this for a token that arrived from a browser).
	 *
	 * @param string $id_token
	 * @return array{sub:string,email:string}
	 */
	public static function identity_from_id_token( string $id_token ): array {
		$parts = explode( '.', $id_token );
		if ( count( $parts ) !== 3 ) {
			return array( 'sub' => '', 'email' => '' );
		}
		$payload = json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true );
		if ( ! is_array( $payload ) ) {
			return array( 'sub' => '', 'email' => '' );
		}
		return array(
			'sub'   => sanitize_text_field( (string) ( $payload['sub'] ?? '' ) ),
			'email' => sanitize_email( (string) ( $payload['email'] ?? '' ) ),
		);
	}

	/**
	 * The user's calendar list (for the picker). Requires a live account.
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
			self::API_BASE . '/users/me/calendarList?minAccessRole=reader&fields=items(id,summary,primary,backgroundColor,accessRole)',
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
			ZSCH_Vault::mark_reauth( $account_id, 'calendarList 401' );
			return new WP_Error( 'zsch_reauth', 'This calendar needs to be reconnected.' );
		}
		if ( $code < 200 || $code >= 300 || ! is_array( $json ) ) {
			self::log( "calendarList error HTTP {$code}" );
			return new WP_Error( 'zsch_google_api', 'Could not list Google calendars (HTTP ' . $code . ').' );
		}
		$out = array();
		foreach ( (array) ( $json['items'] ?? array() ) as $item ) {
			$out[] = array(
				'id'      => sanitize_text_field( (string) ( $item['id'] ?? '' ) ),
				'name'    => sanitize_text_field( (string) ( $item['summary'] ?? '' ) ),
				'primary' => ! empty( $item['primary'] ),
				'color'   => sanitize_text_field( (string) ( $item['backgroundColor'] ?? '' ) ),
				// A calendar somebody shares with them may be one they can only read.
				'writable' => in_array( (string) ( $item['accessRole'] ?? 'owner' ), array( 'owner', 'writer' ), true ),
			);
		}
		return $out;
	}

	/**
	 * Read one calendar's busy events over a UTC window.
	 *
	 * singleEvents=true expands recurrences into instances (so the mirror holds
	 * concrete busy blocks). Events marked `transparency:transparent` (Google's
	 * "free"/"does not block time") and cancelled rows are skipped — this is a
	 * CONFLICT overlay. `visibility:private|confidential` keeps the time, drops
	 * the title. Pages nextPageToken to a sane guard.
	 *
	 * @param int    $account_id
	 * @param string $external_cal_id Google calendar id.
	 * @param string $start_utc 'Y-m-d H:i:s' (UTC).
	 * @param string $end_utc   'Y-m-d H:i:s' (UTC).
	 * @param string $cursor    Reserved (syncToken) — unused in poll mode.
	 * @return array|WP_Error { events:[{external_event_id,start_utc,end_utc,is_all_day,busy_status,title,extendedProperties}], cursor:string }
	 */
	public static function fetch_events( int $account_id, string $external_cal_id, string $start_utc, string $end_utc, string $cursor = '' ) {
		$token = ZSCH_Vault::get_access_token( $account_id );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$base = array(
			'singleEvents' => 'true',
			'orderBy'      => 'startTime',
			'showDeleted'  => 'false',
			'maxResults'   => 250,
			'timeMin'      => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $start_utc . ' UTC' ) ),
			'timeMax'      => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $end_utc . ' UTC' ) ),
			// extendedProperties: the mark on a copy the app wrote here (ZSCH_Writeback::has_our_mark()).
			'fields'       => 'nextPageToken,items(id,status,transparency,visibility,summary,start,end,extendedProperties/private)',
		);
		$events = array();
		$page   = '';
		$guard  = 0;
		do {
			$guard++;
			$q = $base;
			if ( '' !== $page ) {
				$q['pageToken'] = $page;
			}
			$url  = self::API_BASE . '/calendars/' . rawurlencode( $external_cal_id ) . '/events?' . http_build_query( $q );
			$resp = wp_remote_get( $url, array(
				'timeout' => 25,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			) );
			if ( is_wp_error( $resp ) ) {
				return $resp;
			}
			$code = (int) wp_remote_retrieve_response_code( $resp );
			$json = json_decode( wp_remote_retrieve_body( $resp ), true );
			if ( 401 === $code ) {
				ZSCH_Vault::mark_reauth( $account_id, 'events 401' );
				return new WP_Error( 'zsch_reauth', 'This calendar needs to be reconnected.' );
			}
			if ( $code < 200 || $code >= 300 || ! is_array( $json ) ) {
				self::log( "events error HTTP {$code}" );
				return new WP_Error( 'zsch_google_api', 'Could not read Google calendar (HTTP ' . $code . ').' );
			}
			foreach ( (array) ( $json['items'] ?? array() ) as $ev ) {
				if ( 'cancelled' === (string) ( $ev['status'] ?? '' ) ) {
					continue;
				}
				if ( 'transparent' === (string) ( $ev['transparency'] ?? '' ) ) {
					continue; // "free" — not a conflict
				}
				$all_day = ( ! empty( $ev['start']['date'] ) && empty( $ev['start']['dateTime'] ) );
				$s = self::google_dt_to_utc( $ev['start'] ?? array() );
				$e = self::google_dt_to_utc( $ev['end'] ?? array() );
				if ( '' === $s || '' === $e ) {
					continue;
				}
				$vis     = (string) ( $ev['visibility'] ?? '' );
				$private = ( 'private' === $vis || 'confidential' === $vis );
				$events[] = array(
					'external_event_id' => (string) ( $ev['id'] ?? '' ),
					'start_utc'         => $s,
					'end_utc'           => $e,
					'is_all_day'        => $all_day ? 1 : 0,
					'busy_status'       => 'busy',
					'title'             => $private ? '' : sanitize_text_field( (string) ( $ev['summary'] ?? '' ) ),
					'extendedProperties' => array( 'private' => (array) ( $ev['extendedProperties']['private'] ?? array() ) ),
				);
			}
			$page = (string) ( $json['nextPageToken'] ?? '' );
		} while ( '' !== $page && $guard < 25 );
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
		$url = self::events_url( $external_cal_id ) . '?' . http_build_query( array(
			'privateExtendedProperty' => ZSCH_Writeback::STAMP_KEY . '=' . $mark,
			'showDeleted'             => 'false',
			'maxResults'              => 2,
			'fields'                  => 'items(id,status)',
		) );
		$res = self::event_request( $account_id, 'GET', $url, null, $seconds );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		foreach ( (array) ( $res['items'] ?? array() ) as $ev ) {
			if ( 'cancelled' !== (string) ( $ev['status'] ?? '' ) && '' !== (string) ( $ev['id'] ?? '' ) ) {
				return (string) $ev['id'];
			}
		}
		return '';
	}

	/**
	 * Put an entry into a person's calendar.
	 *
	 * The id is ours (a new one for every entry): Google takes an id once, so a request it carried out and whose answer
	 * was lost cannot make a second entry when it is sent again; it answers 409 ('zsch_exists').
	 *
	 * @param array  $entry what ZSCH_Writeback::event_payload() gives: already cut down to what this calendar may hold
	 * @param string $id    letters a to v and digits, 5 to 1024 of them
	 * @return array|WP_Error { external_event_id, etag }
	 */
	public static function create_event( int $account_id, string $external_cal_id, array $entry, string $id, int $seconds = 25 ) {
		$body = array( 'id' => $id ) + self::to_google_body( $entry );
		$body['extendedProperties'] = array( 'private' => array( ZSCH_Writeback::STAMP_KEY => (string) ( $entry['mark'] ?? '' ) ) );
		$res  = self::event_request( $account_id, 'POST', self::events_url( $external_cal_id ) . '?supportsAttachments=true&sendUpdates=none', $body, $seconds );
		return self::entry_of( $res );
	}

	/**
	 * Change an entry of ours. PATCH, not PUT: only what is ours is sent, so a reminder or a colour the person set stays.
	 * supportsAttachments, because a write without it makes Google drop what is attached to the entry.
	 *
	 * @return array|WP_Error { external_event_id, etag }; 'zsch_gone' when the person deleted it
	 */
	public static function patch_event( int $account_id, string $external_cal_id, string $external_event_id, array $entry, int $seconds = 25 ) {
		$body = self::to_google_body( $entry );
		foreach ( array( 'start', 'end' ) as $side ) {
			// An entry that was a whole day and is now an hour (or the other way round): the old kind has to be taken off.
			$body[ $side ] += array( 'date' => null, 'dateTime' => null, 'timeZone' => null );
		}
		$url = self::events_url( $external_cal_id ) . '/' . rawurlencode( $external_event_id ) . '?supportsAttachments=true&sendUpdates=none';
		return self::entry_of( self::event_request( $account_id, 'PATCH', $url, $body, $seconds ) );
	}

	/**
	 * Take an entry of ours out. Already gone is what was wanted, and is said as 'zsch_gone'.
	 *
	 * @return true|WP_Error
	 */
	public static function delete_event( int $account_id, string $external_cal_id, string $external_event_id, int $seconds = 25 ) {
		$url = self::events_url( $external_cal_id ) . '/' . rawurlencode( $external_event_id ) . '?sendUpdates=none';
		$res = self::event_request( $account_id, 'DELETE', $url, null, $seconds );
		return is_wp_error( $res ) ? $res : true;
	}

	private static function events_url( string $external_cal_id ): string {
		return self::API_BASE . '/calendars/' . rawurlencode( $external_cal_id ) . '/events';
	}

	/** The id and etag in an answer. Google keeps a deleted entry and still answers for it: that is 'zsch_gone' too. */
	private static function entry_of( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 'cancelled' === (string) ( $res['status'] ?? '' ) ) {
			return new WP_Error( 'zsch_gone', 'That entry is no longer in the calendar.', array( 'refused' => true ) );
		}
		if ( '' === (string) ( $res['id'] ?? '' ) ) {
			return new WP_Error( 'zsch_no_answer', 'Google did not say whether the entry was made.' );
		}
		return array( 'external_event_id' => (string) $res['id'], 'etag' => (string) ( $res['etag'] ?? '' ) );
	}

	/**
	 * An entry in Google's own shape.
	 *
	 * A whole day is a bare date to Google, and its end is the day AFTER the last one; here it runs from 00:00:00 to
	 * 23:59:59 of the last day. The place is always sent, also when it is empty: a person who chose to show less must not
	 * keep an address in their calendar from before.
	 *
	 * There are no guests in it, ever. Guests on a write in a person's name make their own account invite everybody.
	 */
	private static function to_google_body( array $entry ): array {
		$tz    = (string) ( $entry['time_zone'] ?? 'UTC' );
		$start = ZSCH_Graph::utc_to_graph_local( (string) ( $entry['start_utc'] ?? '' ), $tz );
		$end   = ZSCH_Graph::utc_to_graph_local( (string) ( $entry['end_utc'] ?? '' ), $tz );
		$body  = array(
			'summary'      => (string) ( $entry['title'] ?? '' ),
			'description'  => (string) ( $entry['body'] ?? '' ),
			'location'     => (string) ( $entry['location'] ?? '' ),
			'transparency' => ( 'free' === ( $entry['busy_status'] ?? 'busy' ) ) ? 'transparent' : 'opaque',
		);
		if ( ! empty( $entry['is_all_day'] ) ) {
			$body['start'] = array( 'date' => substr( $start, 0, 10 ) );
			$body['end']   = array( 'date' => gmdate( 'Y-m-d', strtotime( substr( $end, 0, 10 ) . ' 00:00:00 UTC' ) + DAY_IN_SECONDS ) );
		} else {
			$body['start'] = array( 'dateTime' => $start, 'timeZone' => $tz );
			$body['end']   = array( 'dateTime' => $end, 'timeZone' => $tz );
		}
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
			// Google says "you may not" and "slow down" with the same number. The first stays until the person acts.
			$reason = (string) ( $json['error']['errors'][0]['reason'] ?? '' );
			if ( in_array( $reason, array( 'rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded' ), true ) ) {
				return new WP_Error( 'zsch_throttled', 'Google asks to slow down.', $no + array( 'retry_after' => max( 60, $retry ) ) );
			}
			return new WP_Error( 'zsch_write_denied', 'Google does not let this account add to this calendar.', $no );
		}
		if ( 404 === $code || 410 === $code ) {
			return new WP_Error( 'zsch_gone', 'That entry is no longer in the calendar.', $no );
		}
		if ( 409 === $code ) {
			return new WP_Error( 'zsch_exists', 'That entry is in the calendar already.', $no );
		}
		if ( 429 === $code ) {
			return new WP_Error( 'zsch_throttled', 'Google asks to slow down.', $no + array( 'retry_after' => max( 60, $retry ) ) );
		}
		return new WP_Error( 'zsch_google_api', 'Google answered with HTTP ' . $code . '.', $code < 500 ? $no : array( 'retry_after' => $retry ) );
	}

	/**
	 * Google event datetime → 'Y-m-d H:i:s' UTC. Timed events carry an RFC3339
	 * `dateTime` with offset; all-day events carry a `date` (Google's end.date is
	 * EXCLUSIVE, which maps cleanly to a [start,end) UTC-midnight span — correct
	 * at the day granularity the team grid renders).
	 *
	 * @param mixed $dt { dateTime } | { date }
	 * @return string '' on any parse failure.
	 */
	private static function google_dt_to_utc( $dt ): string {
		if ( ! is_array( $dt ) ) {
			return '';
		}
		if ( ! empty( $dt['dateTime'] ) ) {
			try {
				$d = new DateTime( (string) $dt['dateTime'] ); // carries its own offset
				$d->setTimezone( new DateTimeZone( 'UTC' ) );
				return $d->format( 'Y-m-d H:i:s' );
			} catch ( Exception $e ) {
				return '';
			}
		}
		if ( ! empty( $dt['date'] ) ) {
			try {
				$d = new DateTime( (string) $dt['date'] . ' 00:00:00', new DateTimeZone( 'UTC' ) );
				return $d->format( 'Y-m-d H:i:s' );
			} catch ( Exception $e ) {
				return '';
			}
		}
		return '';
	}

	/**
	 * Best-effort revoke on disconnect (revoking the refresh token kills the
	 * whole grant). Failures are logged and ignored — the row is deleted
	 * regardless, and Google expires idle grants on its own.
	 */
	public static function revoke( string $token ): void {
		if ( '' === $token ) {
			return;
		}
		$resp = wp_remote_post( self::REVOKE_URL, array(
			'timeout' => 10,
			'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			'body'    => array( 'token' => $token ),
		) );
		if ( is_wp_error( $resp ) ) {
			self::log( 'revoke failed: ' . $resp->get_error_code() );
		}
	}

	private static function log( string $msg ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ZSCH Google: ' . $msg );
		}
	}
}
