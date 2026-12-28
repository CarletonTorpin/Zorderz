<?php
/**
 * ZDH_Gates -- what is known about getting into a private community.
 *
 * A walk through a private street is planned and FLAGGED, and the flag says what is known: whether a gate code is on
 * file (the Route Planner's sealed vault, read through its verb routeplanner.gate_codes: never a code), what walkers last
 * reported at the gate, when somebody last walked there, and how many of the business's own customers live inside.
 * Anyone walking may report: gate locked, gate open, got in with the code, turned away. Each report is kept by the
 * street (street key + postal code), dated when it was made on the phone (a report queued without signal keeps its own
 * time), with who made it and where they stood (to about a metre), as the route's own log is; nothing reads the person
 * or the place back out. The latest report changes the next plan's flag and nothing else.
 *
 *   status( $streets, $uid )  per street: code {on_file, from, old} | null (nobody to ask), report {kind, at} | null,
 *                             walked 'YYYY-MM-DD' | '' (the last route walked there), customers 'few' | n | 0 | null
 *   report( $args )           one report for the walk's private streets (at most MAX_REPORT) of a route that is planned or
 *                             under way, or one already finished if the report was made before it finished (it waited in
 *                             the phone's outbox); on the route's own streets, in the route's own postal codes; the same
 *                             report again (a resend, or a second press within a minute) is not written twice
 *
 * POST gates/status and POST gates/report (ZDH_REST), for holders of the app.
 *
 * Customers inside: 'few' (1 to 4), the number (5 or more), 0, or null (not known), from the Charts app's read verb
 * charts.gated_customers, asked as this person. Never a name, an address or a small exact number.
 *
 * @package Zorderz\Doorhangers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDH_Gates {

	const KINDS          = array( 'locked', 'open', 'code_worked', 'turned_away' );
	const MAX_STATUS     = 30;
	const MAX_REPORT     = 10;
	const VERB_CODES     = 'routeplanner.gate_codes';
	const VERB_CUSTOMERS = 'charts.gated_customers';
	const FEW            = 5;     // under this many, only "a few" is ever said
	const REPORT_DAYS    = 730;   // a report older than two years says nothing about the gate today
	const AHEAD_S        = 600;   // a phone's clock may run this far ahead
	const AGAIN_S        = 60;    // the same report within this long is the same report

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'zdh_gate_reports';
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			drop_id bigint(20) unsigned NOT NULL DEFAULT 0,
			street_key varchar(120) NOT NULL DEFAULT '',
			zip varchar(10) NOT NULL DEFAULT '',
			kind varchar(20) NOT NULL DEFAULT '',
			lat decimal(10,7) NULL,
			lng decimal(10,7) NULL,
			PRIMARY KEY  (id),
			KEY street (street_key, zip),
			KEY drop_id (drop_id)
		) " . $wpdb->get_charset_collate() . ';' );
	}

	/** The phone's 'YYYY-MM-DD HH:MM[:SS]' (its own clock, as Finish's finished_at), or null. */
	private static function clean_at( $v ) {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $v ) ? ( 16 === strlen( $v ) ? $v . ':00' : $v ) : null;
	}

	/** A street as asked: [street_key, zip] or null. The key as ZDH_DB::street_key makes it; the postal code whole or ''. */
	public static function clean_street( $s ) {
		if ( ! is_array( $s ) ) {
			return null;
		}
		$raw = isset( $s['street_key'] ) && is_scalar( $s['street_key'] ) ? (string) $s['street_key'] : ( isset( $s['street'] ) && is_scalar( $s['street'] ) ? ZDH_DB::street_key( (string) $s['street'] ) : '' );
		$key = (string) preg_replace( '/\s+/', ' ', strtolower( trim( (string) preg_replace( "/[^a-z0-9' \-]/i", ' ', $raw ) ) ) );
		$zip = ZDZ_Postcode::squeeze( $s['zip'] ?? '' );
		if ( '' === $key || strlen( $key ) > 120 || ( '' !== $zip && ! ZDZ_Postcode::is_key( $zip ) ) ) {
			return null;
		}
		return array( $key, ZDZ_Postcode::show( $zip ) );
	}

	/** The streets asked, cleaned, each once: "<key>|<zip>" => [key, zip]. */
	private static function streets_of( $raw, $max ) {
		$out = array();
		foreach ( array_slice( is_array( $raw ) ? array_values( $raw ) : array(), 0, $max ) as $s ) {
			$c = self::clean_street( $s );
			if ( $c ) {
				$out[ $c[0] . '|' . $c[1] ] = $c;
			}
		}
		return $out;
	}

	/** A read verb of another app, asked as this person; null when it is not there, refuses or fails. */
	private static function ask( $verb, array $args ) {
		if ( ! class_exists( 'ZDZ_Capabilities' ) || ! method_exists( 'ZDZ_Capabilities', 'get' ) || ! method_exists( 'ZDZ_Capabilities', 'invoke' ) || ! ZDZ_Capabilities::get( $verb ) ) {
			return null;
		}
		$r = ZDZ_Capabilities::invoke( $verb, $args );
		// the registry's refusal is success with denied: that is "not known", never an empty answer
		return is_array( $r ) && ! empty( $r['success'] ) && empty( $r['denied'] ) && is_array( $r['streets'] ?? null ) ? $r : null;
	}

	private static function as_asked( array $want ) {
		return array_map( function ( $c ) { return array( 'street_key' => $c[0], 'zip' => $c[1] ); }, array_values( $want ) );
	}

	/** Codes on file: "<key>|<zip>" => {on_file, from, old}; null when nobody could say. Never a code. */
	public static function codes_on_file( array $want ) {
		$r = self::ask( self::VERB_CODES, array( 'streets' => self::as_asked( $want ) ) );
		if ( null === $r ) {
			return null;
		}
		$out = array();
		foreach ( $r['streets'] as $x ) {
			if ( is_array( $x ) && isset( $x['street_key'] ) ) {
				$from = (string) ( $x['from'] ?? '' );
				$out[ (string) $x['street_key'] . '|' . (string) ( $x['zip'] ?? '' ) ] = array(
					'on_file' => ! empty( $x['on_file'] ),
					'from'    => preg_match( '/^\d{4}-\d{2}$/', $from ) ? $from : '',
					'old'     => ! empty( $x['old'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * How many of the business's customers live on each street: "<key>|<zip>" => 'few' | n (FEW or more) | 0. Empty when
	 * Charts is not here, refuses, has not counted yet or does not answer: the line then says nothing about customers. Only
	 * streets with their postal code are asked: a sum over several, less the single ones, would give a small count away.
	 */
	public static function customers_inside( array $want ) {
		$ask = array_filter( $want, function ( $c ) { return 5 === strlen( (string) $c[1] ); } );
		$r   = $ask ? self::ask( self::VERB_CUSTOMERS, array( 'streets' => self::as_asked( $ask ) ) ) : null;
		$out = array();
		if ( null === $r || empty( $r['ready'] ) ) {
			return $out;
		}
		foreach ( $r['streets'] as $x ) {
			$n = is_array( $x ) ? ( $x['customers'] ?? null ) : null;
			$k = is_array( $x ) ? (string) ( $x['street_key'] ?? '' ) . '|' . (string) ( $x['zip'] ?? '' ) : '';
			if ( isset( $ask[ $k ] ) && ( 'few' === $n || ( is_int( $n ) && ( 0 === $n || $n >= self::FEW ) ) ) ) {
				$out[ $k ] = $n;
			}
		}
		return $out;
	}

	public static function status( $raw, $uid ) {
		global $wpdb;
		$want = self::streets_of( $raw, self::MAX_STATUS );
		if ( ! $want ) {
			return new WP_Error( 'no_streets', __( 'Which streets? Give street_key and zip for each.', 'zorderz' ), array( 'status' => 400 ) );
		}
		$codes  = self::codes_on_file( $want );
		$inside = self::customers_inside( $want );
		$since  = gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - self::REPORT_DAYS * DAY_IN_SECONDS );
		$out    = array();
		foreach ( $want as $k => $c ) {
			$zw  = '' === $c[1] ? '' : $wpdb->prepare( ' AND zip = %s', $c[1] );
			$rep = $wpdb->get_row( $wpdb->prepare( 'SELECT kind, created_at FROM ' . self::table() . ' WHERE street_key = %s AND created_at >= %s', $c[0], $since ) . $zw . ' ORDER BY created_at DESC, id DESC LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from self::table() ($wpdb->prefix and a fixed name); every value is bound by the two prepare() calls
			$zs  = '' === $c[1] ? '' : $wpdb->prepare( ' AND s.zip = %s', $c[1] );
			$wk  = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(COALESCE(d.drop_date, DATE(d.finished_at))) FROM ' . ZDH_DB::t_streets() . ' s JOIN ' . ZDH_DB::t_drops() . " d ON d.id = s.drop_id WHERE s.street_key = %s AND d.status = 'done'", $c[0] ) . $zs ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names from the ZDH_DB helpers ($wpdb->prefix and fixed names); every value is bound by the two prepare() calls
			$out[] = array(
				'street_key' => $c[0],
				'zip'        => $c[1],
				'code'       => null === $codes ? null : ( $codes[ $k ] ?? array( 'on_file' => false, 'from' => '', 'old' => false ) ),
				'report'     => $rep ? array( 'kind' => (string) $rep['kind'], 'at' => substr( (string) $rep['created_at'], 0, 10 ) ) : null,
				'walked'     => $wk ? substr( $wk, 0, 10 ) : '',
				'customers'  => array_key_exists( $k, $inside ) ? $inside[ $k ] : null,
			);
		}
		return array( 'streets' => $out, 'codes' => null !== $codes );
	}

	public static function report( array $a ) {
		global $wpdb;
		$uid  = (int) ( $a['uid'] ?? 0 );
		$did  = (int) ( $a['drop_id'] ?? 0 );
		$kind = is_scalar( $a['kind'] ?? null ) ? (string) $a['kind'] : '';
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return new WP_Error( 'bad_kind', __( 'Say what you found at the gate: locked, open, got in with the code, or turned away.', 'zorderz' ), array( 'status' => 400 ) );
		}
		// when the report was made, by the phone's clock (a report queued without signal can land after Finish): kept only
		// when it is within the last two days and not ahead of now; else it is dated now
		$nowts = (int) current_time( 'timestamp' );
		$now   = current_time( 'mysql' );
		$at    = self::clean_at( $a['at'] ?? '' );
		$atts  = $at ? strtotime( $at ) : false;
		if ( false === $atts || $atts > $nowts + self::AHEAD_S || $atts < $nowts - 2 * DAY_IN_SECONDS ) {
			$at   = null;
			$atts = $nowts;
		}
		$drop   = $wpdb->get_row( $wpdb->prepare( 'SELECT status, finished_at, zip, geometry_json FROM ' . ZDH_DB::t_drops() . ' WHERE id = %d', $did ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZDH_DB::t_drops() ($wpdb->prefix and a fixed name); the id is a placeholder
		$status = (string) ( $drop['status'] ?? '' );
		if ( '' === $status ) {
			return new WP_Error( 'not_found', __( 'Route not found.', 'zorderz' ), array( 'status' => 404 ) );
		}
		$fin  = ! empty( $drop['finished_at'] ) ? strtotime( (string) $drop['finished_at'] ) : false;
		$late = 'done' === $status && $at && false !== $fin && $atts <= $fin + self::AHEAD_S;   // made before the route finished
		if ( ! in_array( $status, array( 'planned', 'in_progress' ), true ) && ! $late ) {
			return new WP_Error( 'not_walking', __( 'A gate can only be reported while its route is being walked.', 'zorderz' ), array( 'status' => 409 ) );
		}
		$want = self::streets_of( $a['streets'] ?? null, self::MAX_REPORT );
		if ( ! $want ) {
			return new WP_Error( 'no_streets', __( 'Which streets is the gate on?', 'zorderz' ), array( 'status' => 400 ) );
		}
		$on   = self::streets_on_route( $did, (string) ( $drop['geometry_json'] ?? '' ) );
		$zips = self::zips_on_route( $did, (string) ( $drop['zip'] ?? '' ) );
		$want = array_filter( $want, function ( $c ) use ( $on, $zips ) { return isset( $on[ $c[0] ] ) && ( '' === $c[1] || ! $zips || isset( $zips[ $c[1] ] ) ); } );
		if ( ! $want ) {
			return new WP_Error( 'not_on_route', __( 'That gate is not on this route.', 'zorderz' ), array( 'status' => 400 ) );
		}
		// where the walker stood, to about a metre (5 decimals): enough to find the gate again, no finer
		$lat   = isset( $a['lat'] ) && is_numeric( $a['lat'] ) && abs( (float) $a['lat'] ) <= 90 ? round( (float) $a['lat'], 5 ) : null;
		$lng   = isset( $a['lng'] ) && is_numeric( $a['lng'] ) && abs( (float) $a['lng'] ) <= 180 ? round( (float) $a['lng'], 5 ) : null;
		$when  = $at ? $at : $now;
		$lo    = gmdate( 'Y-m-d H:i:s', $atts - self::AGAIN_S );
		$hi    = gmdate( 'Y-m-d H:i:s', $atts + self::AGAIN_S );
		$saved = 0;
		foreach ( $want as $c ) {
			// the same report by the same person within a minute of it: a second press, or the outbox sending it again after
			// the first answer was lost (it carries the same time, however late it lands)
			$dup = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE created_by = %d AND drop_id = %d AND street_key = %s AND zip = %s AND kind = %s AND created_at >= %s AND created_at <= %s', $uid, $did, $c[0], $c[1], $kind, $lo, $hi ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from self::table() ($wpdb->prefix and a fixed name); values are placeholders
			if ( $dup ) {
				continue;
			}
			$wpdb->insert( self::table(), array( 'created_at' => $when, 'created_by' => $uid, 'drop_id' => $did, 'street_key' => $c[0], 'zip' => $c[1], 'kind' => $kind, 'lat' => $lat, 'lng' => $lng ) );
			$saved++;
		}
		return array( 'ok' => true, 'saved' => $saved, 'kind' => $kind );
	}

	/** This route's streets, by street key: its streets list, and the roads its map draws (a private way in with no houses). */
	private static function streets_on_route( $did, $geometry_json ) {
		global $wpdb;
		$on = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT street_key FROM ' . ZDH_DB::t_streets() . ' WHERE drop_id = %d', $did ) ) as $k ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZDH_DB::t_streets() ($wpdb->prefix and a fixed name); the id is a placeholder
			$on[ (string) $k ] = true;
		}
		$geo = json_decode( $geometry_json, true );
		foreach ( is_array( $geo ) && is_array( $geo['segments'] ?? null ) ? $geo['segments'] : array() as $sg ) {
			if ( is_array( $sg ) && '' !== (string) ( $sg['name'] ?? '' ) ) {
				$on[ ZDH_DB::street_key( (string) $sg['name'] ) ] = true;
			}
		}
		return $on;
	}

	/**
	 * This route's postal codes: its streets', its own and its houses' (a street of the same name in another town is not
	 * this one, and a planned route files every street under one postal code while its houses keep their own).
	 */
	private static function zips_on_route( $did, $own ) {
		global $wpdb;
		$all = array_merge(
			array( $own ),
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT zip FROM ' . ZDH_DB::t_streets() . ' WHERE drop_id = %d', $did ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZDH_DB::t_streets() ($wpdb->prefix and a fixed name); the id is a placeholder
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT zip FROM ' . ZDH_DB::t_addr() . ' WHERE drop_id = %d', $did ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZDH_DB::t_addr() ($wpdb->prefix and a fixed name); the id is a placeholder
		);
		$out = array();
		foreach ( $all as $z ) {
			if ( '' !== (string) $z ) {
				$out[ substr( (string) $z, 0, 5 ) ] = true;
			}
		}
		return $out;
	}
}
