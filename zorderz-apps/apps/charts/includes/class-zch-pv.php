<?php
/**
 * The door from Privacy View to the hub's second reader (op pv_scrub): free text on its way to an account in Privacy
 * View is looked through once more, on the business's own computer, for a name, a street or a phone number the
 * platform's rules did not catch.
 *
 *   filter  zdz_charts_pv_scrub( null, $user_id, $texts, $seconds ) -> places | { sent: false, why } | null
 *           $texts: the free texts of ONE reply, after the platform's own rules have coded what they know
 *           places: one list per text, each place [start, end, kind] in characters (mb_*); kind is name, street, phone,
 *                   email, code or all (the whole text)
 *
 * The sealed block is pv_only: pv_scrub and health, nothing of the business's records. The texts go to the hub and
 * nowhere else, nothing here keeps them, and the audit line never holds one.
 *
 * ONLY PLACES COME BACK, never words, so the platform can only hide more with an answer. Each is checked again here: a
 * list for every text, places inside their own text, of a known kind. One that is not makes the WHOLE answer unusable
 * (null): dropping it instead would read as "nothing found there", and the text would be shown. With no answer the
 * platform hides the texts:
 *   { sent: false, why }  setup (no hub connected here) | asleep (no answer; 2 minutes) | old (a hub that does not check
 *                         text; an hour) | busy | too_big | bad (a text that is not valid UTF-8) | time
 *   null                  the hub read them and gave nothing usable
 *
 * Places that overlap or touch come back as one. What a place reads in the end ("[name]", "[street]" ...) is the platform's.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_PV {
	const CALLER          = 'app:zdz-privacy-view';
	const SKIP_AFTER_FAIL = 120;
	const HEALTH_WAIT     = 4;
	const MIN_SECONDS     = 4;
	const MAX_TEXTS       = 40;
	const MAX_EACH        = 2000;
	const MAX_ALL         = 10000;
	const MAX_JSON        = 40000;   // the texts as JSON, escapes counted, stay well under what the hub reads in one request.
	const KINDS           = array( 'name', 'street', 'phone', 'email', 'code', 'all' );
	const BUSY            = array( 'pv_busy', 'rate_limited' );
	const HUBS_FAULT      = array( 'bad_request', 'forbidden', 'pv_off' );

	/** The access block for the hub: pv_scrub and health only. */
	public static function block(): array {
		return ZCH_Door::block( self::CALLER, 'pv_only', array( 'pv_scrub' ) );
	}

	private static function not_sent( string $why ): array {
		return array( 'sent' => false, 'why' => $why );
	}

	/** The texts as sent: strings within the limits. Null when there is nothing to send; { too_big } or { bad } otherwise. */
	public static function clean( $texts ): ?array {
		if ( ! is_array( $texts ) || ! $texts ) {
			return null;
		}
		$out = array();
		$all = 0;
		foreach ( array_values( $texts ) as $t ) {
			if ( ! is_string( $t ) ) {
				return null;
			}
			// Text that is not valid UTF-8 is not sent. Mending it would move the places off the platform's own text.
			if ( ! mb_check_encoding( $t, 'UTF-8' ) ) {
				return array( 'bad' => true );
			}
			$n = mb_strlen( $t, 'UTF-8' );
			if ( $n > self::MAX_EACH ) {
				return array( 'too_big' => true );
			}
			$all  += $n;
			$out[] = $t;
		}
		$j = wp_json_encode( $out );
		if ( count( $out ) > self::MAX_TEXTS || $all > self::MAX_ALL || ! is_string( $j ) || strlen( $j ) > self::MAX_JSON ) {
			return array( 'too_big' => true );
		}
		return $out;
	}

	/** The hub's answer, checked again: for each text one list of places inside it. Null when any part of it is not that. */
	public static function answer( array $texts, $d ): ?array {
		$p = is_array( $d ) ? ( $d['places'] ?? null ) : null;
		if ( ! is_array( $p ) || count( $p ) !== count( $texts ) ) {
			return null;
		}
		$out = array();
		foreach ( array_values( $p ) as $i => $list ) {
			if ( ! is_array( $list ) ) {
				return null;
			}
			$n  = mb_strlen( $texts[ $i ], 'UTF-8' );
			$ok = array();
			foreach ( $list as $x ) {
				if ( ! is_array( $x ) || 3 !== count( $x ) ) {
					return null;
				}
				list( $s, $e, $k ) = array_values( $x );
				if ( ! is_int( $s ) || ! is_int( $e ) || ! is_string( $k ) || $s < 0 || $e <= $s || $e > $n || ! in_array( $k, self::KINDS, true ) ) {
					return null;
				}
				$ok[] = array( $s, $e, $k );
			}
			$out[] = self::merge( $ok );
		}
		return $out;
	}

	/** Places sorted, and those that overlap or touch joined: the longer reach wins, the first one's kind stays. */
	private static function merge( array $places ): array {
		usort(
			$places,
			function ( $a, $b ) {
				return $a[0] === $b[0] ? $b[1] <=> $a[1] : $a[0] <=> $b[0];
			}
		);
		$m = array();
		foreach ( $places as $p ) {
			$n = count( $m );
			if ( $n && $p[0] <= $m[ $n - 1 ][1] ) {
				$m[ $n - 1 ][1] = max( $m[ $n - 1 ][1], $p[1] );
				if ( 'all' === $p[2] ) {
					$m[ $n - 1 ][2] = 'all';
				}
				continue;
			}
			$m[] = $p;
		}
		return $m;
	}

	/** The filter. */
	public static function scrub( $prev, $uid = 0, $texts = array(), $seconds = 0 ) {
		if ( null !== $prev ) {
			return $prev;
		}
		$uid = (int) $uid;
		$t   = self::clean( $texts );
		if ( $uid <= 0 || null === $t ) {
			return null;
		}
		if ( ! empty( $t['too_big'] ) ) {
			return self::not_sent( 'too_big' );
		}
		if ( ! empty( $t['bad'] ) ) {
			return self::not_sent( 'bad' );
		}
		$secs = is_numeric( $seconds ) && (float) $seconds > 0 ? (float) $seconds : 15.0;
		if ( $secs < self::MIN_SECONDS ) {
			return self::not_sent( 'time' );
		}
		if ( ZCH_Door::resting( 'zch_pv_fail', self::SKIP_AFTER_FAIL ) ) {
			return self::not_sent( 'asleep' );
		}
		if ( ZCH_Door::resting( 'zch_pv_off', ZCH_Door::OFF_FOR ) ) {
			return self::not_sent( 'old' );
		}
		$client = ZCH_Door::client();
		if ( ! $client ) {
			return self::not_sent( 'setup' );
		}
		$t0  = microtime( true );
		$not = ZCH_Door::ready( $client, 'pv', 'pv_scrub', self::block(), 'wp_' . $uid, self::HEALTH_WAIT );
		if ( null !== $not ) {
			return self::not_sent( $not );
		}
		$secs -= round( microtime( true ) - $t0, 1 );
		if ( $secs < self::MIN_SECONDS ) {
			return self::not_sent( 'time' );
		}
		$wait  = (int) floor( $secs );
		$body  = array( 'texts' => $t, 'seconds' => max( 3, floor( $secs - 2 ) ), 'access' => self::block() );
		$reply = $client->call( 'pv_scrub', $body, 'wp_' . $uid, wp_date( 'Y-m-d' ), $wait );
		$code  = $reply['error']['code'] ?? null;
		ZCH_Store::audit( 'pv_scrub', ! empty( $reply['ok'] ), $code, null, $client->last_ms, null, self::CALLER );
		if ( 'hub_unavailable' === $code ) {
			ZCH_Door::wake( 'zch_pv_ready' );
			if ( (int) $client->last_ms >= ( $wait - 1.5 ) * 1000 ) {
				return self::not_sent( 'time' );       // slow, not asleep.
			}
			ZCH_Door::rest( 'zch_pv_fail' );
			return self::not_sent( 'asleep' );
		}
		if ( in_array( $code, self::HUBS_FAULT, true ) ) {
			ZCH_Door::wake( 'zch_pv_ready' );
			ZCH_Door::rest( 'zch_pv_off' );
			return self::not_sent( 'old' );
		}
		if ( in_array( $code, self::BUSY, true ) ) {
			return self::not_sent( 'busy' );
		}
		if ( 'pv_too_big' === $code ) {
			return self::not_sent( 'too_big' );
		}
		if ( 'pv_time' === $code ) {
			return self::not_sent( 'time' );
		}
		if ( empty( $reply['ok'] ) ) {
			return null;
		}
		return self::answer( $t, $reply['data'] ?? null );
	}
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'zdz_charts_pv_scrub', array( 'ZCH_PV', 'scrub' ), 10, 4 );
}
