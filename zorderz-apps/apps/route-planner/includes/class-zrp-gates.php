<?php
/**
 * ZRP_Gates -- what is known about getting through a gate.
 *
 * A walk through a private community is planned and flagged: the card says whether a gate code is on file, and that one written
 * down more than a year ago may have changed. This class answers only that: for each street (street key and ZIP code), whether a
 * code that opens a gate is on file in the sealed vault (ZRP_Codes), and the month of the newest one. NEVER A CODE, never a
 * label, never who said it.
 *
 *   known( streets )            this app's own use (plan/area's `gates`)
 *   routeplanner.gate_codes     the same answer as a registry read verb, for Doorhangers' Plan tab and walk view. Never the
 *                               shared device, never an account in Privacy View; the asker must hold Doorhangers or the Route
 *                               Planner. At most 50 streets a call. A failed read is an error, never an empty success.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Gates {

	const VERB        = 'routeplanner.gate_codes';
	const MAX_STREETS = 50;
	const OLD_DAYS    = 365;   // older than this, a code "may have changed"
	/** The kinds of code that open a way in (ZRP_Codes::KINDS without pool, garage, door and the key boxes). */
	const GATE_KINDS  = array( 'gate', 'access', 'entry', 'keypad', 'community', 'callbox', 'call box' );

	/** A street as asked, cleaned: [ street key, the whole ZIP or '' ], or null. The key as Doorhangers makes it (ZDH_DB::street_key). */
	public static function clean_street( $s ) {
		if ( ! is_array( $s ) ) {
			return null;
		}
		$key = $s['street_key'] ?? null;
		$key = is_scalar( $key ) ? (string) $key : ( is_scalar( $s['street'] ?? null ) ? zrp_street_key( (string) $s['street'] ) : '' );
		$key = trim( (string) preg_replace( '/\s+/', ' ', strtolower( preg_replace( "/[^a-z0-9' \-]/i", ' ', $key ) ) ) );
		$zip = ZDZ_Postcode::squeeze( $s['zip'] ?? '' );
		if ( '' === $key || strlen( $key ) > 120 || ( '' !== $zip && ! ZDZ_Postcode::is_key( $zip ) ) ) {
			return null;
		}
		return array( $key, ZDZ_Postcode::show( $zip ) );
	}

	/**
	 * "<street key>|<ZIP>" => { on_file, from: 'YYYY-MM' or '', old } for each street asked (on_file false when there is none). A
	 * street asked with no ZIP matches its codes under any ZIP. Null when the codes could not be read: never "none on file".
	 */
	public static function known( array $streets ) {
		global $wpdb;
		$out  = array();
		$want = array();
		foreach ( array_slice( $streets, 0, self::MAX_STREETS ) as $s ) {
			$c = self::clean_street( $s );
			if ( $c ) {
				$want[ $c[0] . '|' . $c[1] ] = $c;
				$out[ $c[0] . '|' . $c[1] ]  = array( 'on_file' => false, 'from' => '', 'old' => false );
			}
		}
		if ( ! $want ) {
			return $out;
		}
		$or = array();
		foreach ( $want as $c ) {
			$or[] = '' === $c[1] ? $wpdb->prepare( '(street_key = %s)', $c[0] ) : $wpdb->prepare( '(street_key = %s AND zip = %s)', $c[0], $c[1] );
		}
		$kinds = $wpdb->prepare( implode( ',', array_fill( 0, count( self::GATE_KINDS ), '%s' ) ), self::GATE_KINDS );
		// a code from the business's own invoices counts here only when it is filed as a gate's: a keypad code written on a
		// customer's invoice opens that house's garage or door, not the community's gate
		$rows = $wpdb->get_results( 'SELECT street_key, zip, MAX(created_at) AS newest FROM ' . ZRP_Codes::t_codes() . " WHERE kind IN ({$kinds}) AND (source <> 'invoice' OR kind = 'gate') AND (" . implode( ' OR ', $or ) . ') GROUP BY street_key, zip', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from ZRP_Codes::t_codes() ($wpdb->prefix and a fixed name); every value is bound by the prepare() calls above
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$now = time();   // created_at is UTC, so the age is counted in UTC
		foreach ( $rows as $r ) {
			$newest = (string) $r['newest'];
			foreach ( array( (string) $r['street_key'] . '|' . (string) $r['zip'], (string) $r['street_key'] . '|' ) as $k ) {
				if ( ! isset( $want[ $k ] ) || ( $out[ $k ]['on_file'] && $out[ $k ]['from'] >= substr( $newest, 0, 7 ) ) ) {
					continue;   // the newest code wins
				}
				$t         = strtotime( $newest . ' UTC' );
				$out[ $k ] = array( 'on_file' => true, 'from' => substr( $newest, 0, 7 ), 'old' => $t && ( $now - $t ) > self::OLD_DAYS * DAY_IN_SECONDS );
			}
		}
		return $out;
	}

	public static function descriptor(): array {
		return array(
			'verb'          => self::VERB,
			'provider'      => 'routeplanner',
			'app'           => ZRP_APP_ID,
			'tier'          => 'viewer',
			'needs_app'     => false,
			'callback'      => array( __CLASS__, 'from_capability' ),
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'summary'       => 'Whether a gate code is on file for these streets (street key and ZIP), and the month of the newest one, '
				. 'so a walk through a gated community can say "code on file" or "no code on file". Never a code. For holders of '
				. 'Doorhangers or the Route Planner; never the shared device.',
		);
	}

	private static function no( $why, $msg, $denied = false ) {
		$o = array( 'success' => false, 'verb' => self::VERB, 'message' => $msg );
		if ( $denied ) {
			$o['denied'] = true;
			$o['reason'] = $why;
		} else {
			$o['error'] = $why;
		}
		return $o;
	}

	public static function from_capability( array $args ): array {
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( ! empty( $args['is_kiosk'] ) || zrp_is_kiosk( $uid ) ) {
			return self::no( 'kiosk', __( 'Not available on the shared device.', 'zorderz' ), true );
		}
		if ( $uid <= 0 ) {
			return self::no( 'signed_out', __( 'Sign in first.', 'zorderz' ), true );
		}
		if ( zrp_is_privacy_view( $uid ) ) {
			return self::no( 'privacy_view', __( 'Not available in Privacy View.', 'zorderz' ), true );
		}
		if ( ! zrp_user_can_use( $uid ) && ! ( function_exists( 'zdh_user_can_use' ) && zdh_user_can_use( $uid ) ) ) {
			return self::no( 'no_app', __( 'Gate codes on file are for people who hold Doorhangers or the Route Planner.', 'zorderz' ), true );
		}
		$streets = $args['streets'] ?? null;
		if ( ! is_array( $streets ) || ! $streets ) {
			return self::no( 'no_streets', __( 'Which streets? Give street_key and zip for each.', 'zorderz' ) );
		}
		if ( count( $streets ) > self::MAX_STREETS ) {
			/* translators: %d: how many */
			return self::no( 'too_many', sprintf( __( 'At most %d streets at a time.', 'zorderz' ), self::MAX_STREETS ) );
		}
		$known = self::known( $streets );
		if ( null === $known ) {
			return self::no( 'read_failed', __( 'The gate codes on file could not be read just now. Try again in a minute.', 'zorderz' ) );
		}
		$out = array();
		foreach ( $known as $k => $v ) {
			list( $key, $zip ) = explode( '|', $k, 2 );
			$out[] = array( 'street_key' => $key, 'zip' => $zip, 'on_file' => (bool) $v['on_file'], 'from' => (string) $v['from'], 'old' => (bool) $v['old'] );
		}
		return array( 'success' => true, 'verb' => self::VERB, 'streets' => $out, 'old_days' => self::OLD_DAYS );
	}
}
