<?php
/**
 * ZL_Parallel_Dispatch: many requests side by side, never more than the caller allows (curl_multi; one after the other
 * where PHP has no curl, or where the site answers or refuses outside requests itself).
 *
 * WordPress's own HTTP functions wait for each answer before the next request, which is too slow for hundreds of lookups.
 * The caller puts the login in the headers.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Parallel_Dispatch {

	/** Default timeouts — individual requests. */
	const DEFAULT_TIMEOUT_S         = 30;
	const DEFAULT_CONNECT_TIMEOUT_S = 10;

	/**
	 * Run a batch of HTTP requests with bounded concurrency.
	 *
	 * Each request in $requests is an associative array with the following
	 * keys (mirroring wp_remote_post's signature where possible):
	 *
	 *   id              string  — caller-chosen key; preserved in results.
	 *   url             string  — full URL.
	 *   method          string  — GET | POST | PUT (default POST).
	 *   headers         array   — header map.
	 *   body            string  — raw body, already encoded.
	 *   timeout         int     — per-request timeout seconds (optional).
	 *   connect_timeout int     — per-request connect timeout (optional).
	 *
	 * Returned array maps id → {
	 *     status     int       HTTP status (0 if network error)
	 *     body       string    Response body (empty on error)
	 *     headers    string    Raw response headers
	 *     error      string    Non-empty on network-level failure
	 *     elapsed_ms int       Wall-clock per request
	 * }
	 *
	 * @param array         $requests       List of requests (see above).
	 * @param int           $max_concurrent Hard concurrency cap.
	 * @return array Results map keyed by id.
	 */
	public static function run( array $requests, $max_concurrent = 4 ) {
		if ( empty( $requests ) ) {
			return array();
		}
		$max_concurrent = max( 1, min( 16, (int) $max_concurrent ) );

		if ( ! function_exists( 'curl_multi_init' ) || ! function_exists( 'curl_multi_exec' ) || ! self::may_go_direct( $requests ) ) { // some hosts switch the second off
			return self::run_serial_fallback( $requests );
		}

		$total   = count( $requests );
		$results = array();
		$pending = array_values( $requests ); // fresh queue

		$mh      = curl_multi_init();
		$handles = array();               // handle_id → { ch, req, started_at }
		$next    = 0;

		// Prime the queue up to the concurrency cap.
		while ( count( $handles ) < $max_concurrent && $next < $total ) {
			self::attach_handle( $mh, $handles, $pending[ $next ] );
			$next++;
		}

		// Main multi-exec loop.
		do {
			// Fire off any scheduled transfers.
			do {
				$mrc = curl_multi_exec( $mh, $active );
			} while ( $mrc === CURLM_CALL_MULTI_PERFORM );

			// Block until we have something to read, with a sensible cap.
			if ( $active ) {
				curl_multi_select( $mh, 1.0 );
			}

			// Collect finished transfers.
			while ( $info = curl_multi_info_read( $mh ) ) {
				$ch   = $info['handle'];
				$hid  = (int) $ch;
				$meta = $handles[ $hid ] ?? null;
				if ( ! $meta ) {
					curl_multi_remove_handle( $mh, $ch );
					unset( $ch );
					continue;
				}

				$raw     = curl_multi_getcontent( $ch );
				$status  = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
				$err     = curl_error( $ch );
				$elapsed = (int) round( ( microtime( true ) - $meta['started_at'] ) * 1000 );

				// Pull headers out of the raw payload if header/body were combined.
				$hdr_size = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
				$headers  = $hdr_size > 0 ? substr( (string) $raw, 0, $hdr_size ) : '';
				$body     = $hdr_size > 0 ? substr( (string) $raw, $hdr_size )    : (string) $raw;

				$req_id = $meta['req']['id'] ?? spl_object_hash( (object) $meta['req'] );

				$result = array(
					'status'     => $status,
					'body'       => $body,
					'headers'    => $headers,
					'error'      => $err,
					'elapsed_ms' => $elapsed,
				);
				$results[ $req_id ] = $result;

				curl_multi_remove_handle( $mh, $ch );
				unset( $ch );
				unset( $handles[ $hid ] );

				// Schedule the next request if any are still queued.
				if ( $next < $total ) {
					self::attach_handle( $mh, $handles, $pending[ $next ] );
					$next++;
				}
			}

		} while ( $active || ! empty( $handles ) );

		curl_multi_close( $mh );
		return $results;
	}

	/**
	 * May these go out side by side, past WordPress's own HTTP call? Not where the site blocks outside requests, nor where
	 * something on it answers or refuses them itself (the staging guard on a copy of the site, a plugin's stand-in): those act
	 * on WordPress's own call, so one after the other through it, they keep their say. Asked once for each host.
	 */
	private static function may_go_direct( array $requests ): bool {
		if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) {
			return false;
		}
		$asked = array();
		foreach ( $requests as $r ) {
			$url    = (string) ( $r['url'] ?? '' );
			$method = strtoupper( (string) ( $r['method'] ?? 'POST' ) );
			$host   = $method . ' ' . strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( isset( $asked[ $host ] ) ) {
				continue;
			}
			$asked[ $host ] = true;
			if ( false !== apply_filters( 'pre_http_request', false, array( 'method' => $method, 'headers' => (array) ( $r['headers'] ?? array() ), 'body' => $r['body'] ?? null ), $url ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, asked as wp_remote_request() asks it
				return false;
			}
		}
		return true;
	}

	/**
	 * Attach one request to the multi-handle.
	 *
	 * Registers the handle in $handles by its integer cast (stable for the
	 * handle's lifetime) so we can match info_read's handle to metadata.
	 *
	 * @param resource|\CurlMultiHandle $mh      Multi handle.
	 * @param array                     &$handles Reference to in-flight map.
	 * @param array                     $req     Request descriptor.
	 * @return void
	 */
	private static function attach_handle( $mh, array &$handles, array $req ) {
		$ch = curl_init();
		$method = strtoupper( $req['method'] ?? 'POST' );
		$timeout    = (int) ( $req['timeout']         ?? self::DEFAULT_TIMEOUT_S );
		$connect_to = (int) ( $req['connect_timeout'] ?? self::DEFAULT_CONNECT_TIMEOUT_S );

		$options = array(
			CURLOPT_URL            => $req['url'],
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => true, // include headers so we can split
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => $connect_to,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS      => 3,
			// Reasonable defaults — callers can override via headers[] if needed.
			CURLOPT_USERAGENT      => 'Zorderz-Leads/' . ( defined( 'ZL_VERSION' ) ? ZL_VERSION : '' ),
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		);

		switch ( $method ) {
			case 'GET':
				$options[ CURLOPT_HTTPGET ] = true;
				break;
			case 'PUT':
				$options[ CURLOPT_CUSTOMREQUEST ] = 'PUT';
				if ( isset( $req['body'] ) ) {
					$options[ CURLOPT_POSTFIELDS ] = (string) $req['body'];
				}
				break;
			case 'POST':
			default:
				$options[ CURLOPT_POST ] = true;
				if ( isset( $req['body'] ) ) {
					$options[ CURLOPT_POSTFIELDS ] = (string) $req['body'];
				}
				break;
		}

		if ( ! empty( $req['headers'] ) && is_array( $req['headers'] ) ) {
			$hlines = array();
			foreach ( $req['headers'] as $hk => $hv ) {
				$hlines[] = $hk . ': ' . $hv;
			}
			$options[ CURLOPT_HTTPHEADER ] = $hlines;
		}

		curl_setopt_array( $ch, $options );
		curl_multi_add_handle( $mh, $ch );

		$handles[ (int) $ch ] = array(
			'ch'         => $ch,
			'req'        => $req,
			'started_at' => microtime( true ),
		);
	}

	/**
	 * The same requests one after the other, where PHP has no curl or WordPress's own call must see them.
	 *
	 * @param array         $requests     Same shape as run().
	 * @return array                      Results map keyed by id.
	 */
	private static function run_serial_fallback( array $requests ) {
		if ( ! function_exists( 'curl_multi_init' ) || ! function_exists( 'curl_multi_exec' ) ) {
			trigger_error(
				'Zorderz Leads: PHP has no curl here, so requests are made one after the other. Searches will be slow.',
				E_USER_WARNING
			);
		}

		$results = array();

		foreach ( $requests as $req ) {
			$start = microtime( true );
			$resp = wp_remote_request( $req['url'], array(
				'method'  => strtoupper( $req['method'] ?? 'POST' ),
				'headers' => $req['headers'] ?? array(),
				'body'    => $req['body'] ?? '',
				'timeout' => $req['timeout'] ?? self::DEFAULT_TIMEOUT_S,
			) );
			$elapsed = (int) round( ( microtime( true ) - $start ) * 1000 );

			if ( is_wp_error( $resp ) ) {
				$result = array(
					'status'     => 0,
					'body'       => '',
					'headers'    => '',
					'error'      => $resp->get_error_message(),
					'elapsed_ms' => $elapsed,
				);
			} else {
				$result = array(
					'status'     => (int) wp_remote_retrieve_response_code( $resp ),
					'body'       => (string) wp_remote_retrieve_body( $resp ),
					'headers'    => '',
					'error'      => '',
					'elapsed_ms' => $elapsed,
				);
			}

			$id = $req['id'] ?? count( $results );
			$results[ $id ] = $result;
		}
		return $results;
	}

}
