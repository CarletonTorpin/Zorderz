<?php
/**
 * Stand-ins for Google Calendar and for calendars in Microsoft Graph, for test-own-calendar.php. Strict where the real ones
 * are: a token that may only read writes nothing, an id is taken once and a deleted entry keeps it (Google), a whole day
 * runs from midnight to midnight (Microsoft) or is a bare date (Google), an entry with guests is refused by the test itself.
 *
 *   Fake_Calendars::$boxes    token => { provider, write, calendars { id => { name, writable, events { id => entry } } } }
 *   Fake_Calendars::$trouble  [ { match, code | net, after, times, retry } ]: what goes wrong with a request whose
 *                             "METHOD path" holds `match`; `after` does the work first and loses the answer.
 *   Fake_Calendars::$asked    every request, "METHOD path"
 *
 * @package Zorderz\Scheduler
 */

final class Fake_Calendars {

	public static $boxes   = array();
	public static $trouble = array();
	public static $asked   = array();
	public static $bodies  = array();
	private static $n      = 0;

	/** What wp_remote_request() gives for this request. */
	public static function answer( string $method, string $url, array $args ) {
		$u    = parse_url( $url );
		$line = $method . ' ' . rawurldecode( $u['path'] );
		$q    = array();
		foreach ( explode( '&', $u['query'] ?? '' ) as $pair ) {   // parse_str() would change the names
			$kv = explode( '=', $pair, 2 );
			$q[ rawurldecode( $kv[0] ) ] = urldecode( $kv[1] ?? '' );
		}
		self::$asked[] = $line;
		$body          = isset( $args['body'] ) && is_string( $args['body'] ) ? (array) json_decode( $args['body'], true ) : array();
		if ( $body ) {
			self::$bodies[] = $body;
		}
		$bad = self::trouble( $line, false );
		if ( null !== $bad ) {
			return $bad;
		}
		$r   = self::work( $method, $u['host'], rawurldecode( $u['path'] ), $q, $body, substr( (string) ( $args['headers']['Authorization'] ?? '' ), 7 ) );
		$bad = self::trouble( $line, true );
		return null !== $bad ? $bad : self::reply( $r[0], $r[1] );
	}

	private static function reply( int $code, $data, array $headers = array() ): array {
		return array( 'response' => array( 'code' => $code ), 'body' => null === $data ? '' : json_encode( $data ), 'headers' => $headers );
	}

	private static function trouble( string $line, bool $after ) {
		foreach ( self::$trouble as $i => $t ) {
			if ( false === strpos( $line, $t['match'] ) || $after !== ! empty( $t['after'] ) || ( $t['times'] ?? 1 ) < 1 ) {
				continue;
			}
			self::$trouble[ $i ]['times'] = ( $t['times'] ?? 1 ) - 1;
			return empty( $t['net'] ) ? self::reply( $t['code'], $t['data'] ?? array( 'error' => array( 'message' => 'planned' ) ), isset( $t['retry'] ) ? array( 'retry-after' => $t['retry'] ) : array() )
				: new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		return null;
	}

	private static function work( string $method, string $host, string $path, array $q, array $body, string $token ): array {
		if ( ! isset( self::$boxes[ $token ] ) ) {
			return array( 401, array( 'error' => array( 'message' => 'unknown token' ) ) );
		}
		$box = &self::$boxes[ $token ];
		$no  = static function ( int $c, string $m, string $reason = '' ): array { return array( $c, array( 'error' => array( 'message' => $m, 'errors' => array( array( 'reason' => $reason ) ) ) ) ); };
		if ( 'GET' !== $method && empty( $box['write'] ) ) {
			return $no( 403, 'the scopes do not allow it', 'insufficientPermissions' );
		}
		if ( isset( $body['attendees'] ) ) {
			throw new LogicException( 'an entry with guests was sent' );
		}
		return 'www.googleapis.com' === $host ? self::google( $method, $path, $q, $body, $box, $no ) : self::graph( $method, $path, $q, $body, $box, $no );
	}

	/* ── Google ── */

	private static function google( string $method, string $path, array $q, array $body, array &$box, callable $no ): array {
		if ( '/calendar/v3/users/me/calendarList' === $path ) {
			$out = array();
			foreach ( $box['calendars'] as $id => $c ) {
				$out[] = array( 'id' => $id, 'summary' => $c['name'], 'primary' => ! $out, 'accessRole' => ( $c['writable'] ?? true ) ? 'owner' : 'reader' );
			}
			return array( 200, array( 'items' => $out ) );
		}
		if ( ! preg_match( '#^/calendar/v3/calendars/(.+?)/events(?:/([^/]+))?$#', $path, $m ) || ! isset( $box['calendars'][ $m[1] ] ) ) {
			return $no( 404, 'Not Found', 'notFound' );
		}
		$cal = &$box['calendars'][ $m[1] ];
		$ev  = &$cal['events'];
		$id  = $m[2] ?? '';
		$bad = static function ( array $e ): string {
			foreach ( array( 'start', 'end' ) as $side ) {
				$has = array_filter( array( $e[ $side ]['date'] ?? null, $e[ $side ]['dateTime'] ?? null ) );
				if ( 1 !== count( $has ) ) {
					return 'Invalid ' . $side . ' time.';
				}
			}
			return isset( $e['start']['date'] ) !== isset( $e['end']['date'] ) ? 'The start and end times must be both dates or both date times.' : '';
		};
		if ( 'GET' === $method ) {
			$out = array();
			foreach ( $ev as $e ) {
				$mine = ! isset( $q['privateExtendedProperty'] ) || $q['privateExtendedProperty'] === 'zdz_appt_id=' . ( $e['extendedProperties']['private']['zdz_appt_id'] ?? '' );
				if ( 'cancelled' !== $e['status'] && $mine ) {
					$out[] = $e;
				}
			}
			return array( 200, array( 'items' => $out ) );
		}
		if ( 'POST' === $method ) {
			if ( ! preg_match( '/^[a-v0-9]{5,1024}$/', $body['id'] ?? '' ) ) {
				return $no( 400, 'Invalid resource id value.', 'invalid' );
			}
			if ( isset( $ev[ $body['id'] ] ) ) {
				return $no( 409, 'The requested identifier already exists.', 'duplicate' );
			}
			if ( '' !== $bad( $body ) ) {
				return $no( 400, $bad( $body ), 'invalid' );
			}
			$ev[ $body['id'] ] = $body + array( 'status' => 'confirmed', 'etag' => '"1"' );
			return array( 200, $ev[ $body['id'] ] );
		}
		if ( ! isset( $ev[ $id ] ) ) {
			return $no( 404, 'Not Found', 'notFound' );
		}
		if ( 'DELETE' === $method ) {
			if ( 'cancelled' === $ev[ $id ]['status'] ) {
				return $no( 410, 'Resource has been deleted', 'deleted' );
			}
			$ev[ $id ]['status'] = 'cancelled';
			return array( 204, null );
		}
		$new = $ev[ $id ];
		foreach ( $body as $k => $v ) {   // a PATCH lays objects over each other; null takes a part off
			$new[ $k ] = is_array( $v ) ? array_filter( array_merge( (array) ( $new[ $k ] ?? array() ), $v ), static function ( $x ) { return null !== $x; } ) : $v;
		}
		if ( '' !== $bad( $new ) ) {
			return $no( 400, $bad( $new ), 'invalid' );
		}
		$ev[ $id ] = $new;
		return array( 200, $new );
	}

	/* ── Microsoft ── */

	private static function graph( string $method, string $path, array $q, array $body, array &$box, callable $no ): array {
		if ( '/v1.0/me/calendars' === $path ) {
			$out = array();
			foreach ( $box['calendars'] as $id => $c ) {
				$out[] = array( 'id' => $id, 'name' => $c['name'], 'isDefaultCalendar' => ! $out, 'canEdit' => $c['writable'] ?? true );
			}
			return array( 200, array( 'value' => $out ) );
		}
		if ( isset( $body['isAllDay'] ) && $body['isAllDay'] && ( 'T00:00:00' !== substr( $body['start']['dateTime'], 10 ) || 'T00:00:00' !== substr( $body['end']['dateTime'], 10 ) || $body['start'] === $body['end'] ) ) {
			return $no( 400, 'The start and end of an all-day event must be midnight.' );
		}
		if ( preg_match( '#^/v1.0/me/calendars/(.+?)/(events|calendarView)$#', $path, $m ) ) {
			if ( ! isset( $box['calendars'][ $m[1] ] ) ) {
				return $no( 404, 'ErrorItemNotFound' );
			}
			$ev = &$box['calendars'][ $m[1] ]['events'];
			if ( 'GET' === $method ) {
				$out  = array();
				$want = null;
				if ( isset( $q['$filter'] ) ) {
					if ( ! preg_match( "/^singleValueExtendedProperties\/Any\(ep: ep\/id eq '(String \{[0-9a-f-]{36}\} Name \w+)' and ep\/value eq '((?:[^']|'')*)'\)$/", $q['$filter'], $f ) ) {
						return $no( 400, 'Invalid filter clause' );
					}
					$want = array( array( 'id' => $f[1], 'value' => str_replace( "''", "'", $f[2] ) ) );
				}
				foreach ( $ev as $e ) {
					if ( null === $want || $want === ( $e['singleValueExtendedProperties'] ?? null ) ) {
						$out[] = $e;
					}
				}
				return array( 200, array( 'value' => $out ) );
			}
			foreach ( $ev as $e ) {
				if ( ( $e['transactionId'] ?? '' ) === ( $body['transactionId'] ?? null ) ) {
					return $no( 409, 'ErrorDuplicateTransactionId' );
				}
			}
			$id        = 'AAMk' . ( ++self::$n ) . 'aB=';
			$ev[ $id ] = array( 'id' => $id, '@odata.etag' => 'W/"1"' ) + $body;
			return array( 201, $ev[ $id ] );
		}
		if ( ! preg_match( '#^/v1.0/me/events/(.+)$#', $path, $m ) ) {
			return $no( 404, 'no such path' );
		}
		foreach ( $box['calendars'] as &$c ) {
			if ( isset( $c['events'][ $m[1] ] ) ) {
				if ( 'DELETE' === $method ) {
					unset( $c['events'][ $m[1] ] );
					return array( 204, null );
				}
				$c['events'][ $m[1] ] = $body + $c['events'][ $m[1] ];
				return array( 200, $c['events'][ $m[1] ] );
			}
		}
		return $no( 404, 'ErrorItemNotFound' );
	}

	/** What stands in a person's calendar: "2026-12-28 09:00-10:00 Title @ place", in local time, in order. */
	public static function see( string $token, string $cal ): array {
		$out = array();
		foreach ( self::$boxes[ $token ]['calendars'][ $cal ]['events'] as $e ) {
			if ( 'cancelled' === ( $e['status'] ?? '' ) ) {
				continue;
			}
			$title = $e['summary'] ?? $e['subject'];
			$place = is_array( $e['location'] ?? '' ) ? ( $e['location']['displayName'] ?? '' ) : ( $e['location'] ?? '' );
			$day   = $e['start']['date'] ?? ( empty( $e['isAllDay'] ) ? '' : substr( $e['start']['dateTime'], 0, 10 ) );
			$when  = '' !== $day ? $day . ' to ' . ( $e['end']['date'] ?? substr( $e['end']['dateTime'], 0, 10 ) )
				: str_replace( 'T', ' ', substr( $e['start']['dateTime'], 0, 16 ) ) . '-' . substr( $e['end']['dateTime'], 11, 5 );
			$out[] = $when . ' ' . $title . ( '' !== $place ? ' @ ' . $place : '' );
		}
		sort( $out );
		return $out;
	}
}

function wp_remote_request( $url, $args = array() ) { return Fake_Calendars::answer( strtoupper( $args['method'] ?? 'GET' ), $url, $args ); }
function wp_remote_get( $url, $args = array() ) { return Fake_Calendars::answer( 'GET', $url, $args ); }
function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['tokens_asked'][] = $args['body'];
	return $GLOBALS['token_answer'] ?? new WP_Error( 'http_request_failed', 'no sign-in service here' );
}
function wp_remote_retrieve_response_code( $r ) { return is_wp_error( $r ) ? 0 : $r['response']['code']; }
function wp_remote_retrieve_body( $r ) { return is_wp_error( $r ) ? '' : $r['body']; }
function wp_remote_retrieve_header( $r, $h ) { return is_wp_error( $r ) ? '' : (string) ( $r['headers'][ strtolower( $h ) ] ?? '' ); }
