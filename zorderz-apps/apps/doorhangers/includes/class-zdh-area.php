<?php
/**
 * ZDH_Area -- the address source's houses and roads of an area, for another app. The houses come through the address
 * seam (`zdh_address_provider`, else the regional address layer, a local mirror of it first, else the open street map).
 *
 * Three registry READ verbs, registered by ZDH_Bridge:
 *
 *   doorhangers.area_houses   the houses and road segments of an area -- what planWalks (assets/walks.js) needs
 *                             to cut walks, and what a drive-by survey needs to know which block it is on.
 *       Input (one of):  envelope {xmin, ymin, xmax, ymax} (lng/lat; at most ~5 x 5.5 km, ZDH_Geo's own cap)
 *                        near {lat, lng} + radius_m (25-800 m)
 *                        streets [names] (at most 12) + zip / city -- whole streets, the address source's houses only
 *              facts     false when the caller only looks (a postal code, a street name) and need not wait for what each
 *                        street is like to walk; default true
 *       Output, by who asks:
 *         | who asks                         | gets                                                                  |
 *         |----------------------------------|-----------------------------------------------------------------------|
 *         | a holder of Doorhangers          | houses {k, lat, lng, seg, street, street_key, zip, city, number, unit,|
 *         |                                  | no_solicit}; k is the route key ZDH_Plan checks (house_key())      |
 *         | anyone else the verb allows      | houses {k, lat, lng, seg, street, street_key, zip, city}: an opaque k,|
 *         |                                  | no house number; No-Solicit houses left out; counts per street        |
 *         | both                             | segments {id, name, key, path, fnode, tnode, road_fields(), wf?};      |
 *         |                                  | counts                                                                |
 *         | the shared kiosk                 | nothing (refused by the registry and here)                            |
 *         | anyone                           | never a name, a contact, a delivery record or who lives there         |
 *       Tier staff (sales and admin plan routes), no Doorhangers needed (needs_app false: the planner's people may not
 *       hold Doorhangers, and they get the minimum form). A holder sees a No-Solicit house flagged, so a map draws it
 *       red and a planner leaves it out; anyone else never sees it at all.
 *
 *   doorhangers.area_roads    every road segment in a box with its kind, its subdivision, whose rules hold on each side and
 *                             how many homes are on it, counted by the map -- never a house, a number or a point. For a
 *                             planner of things that stand by the road (a trailer, a yard sign).
 *       Input: envelope {xmin, ymin, xmax, ymax}, at most ROADS_DEG a side. Tier staff, no Doorhangers needed; anyone the
 *       registry lets through gets the same answer, since nothing in it is a house. Never the kiosk.
 *
 *   doorhangers.hung_streets  the streets door hangers went on, or are planned for -- ZDH_Bridge::hung_streets() as a
 *                             verb, the same shape as the filter `zdh_hung_streets` (which stays, for PHP callers).
 *       Input: days (1-3650, default 365). Holders of Doorhangers only (the whole log is every holder's); never the
 *       kiosk. No house, no person.
 *
 * All: the person comes from the registry's stamp ($args['user_id']), never from the caller; a failed read is an error,
 * never an empty success. Nothing is stored.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDH_Area {

	const VERB_AREA   = 'doorhangers.area_houses';
	const VERB_HUNG   = 'doorhangers.hung_streets';
	const VERB_ROADS  = 'doorhangers.area_roads';
	const ROADS_DEG   = 0.026;  // area_roads: the box's widest side, in degrees (under 3 km)
	const MAX_ROADS   = 2000;   // a road layer's usual page size for one envelope
	const MAX_HOUSES  = 2000;   // an address layer's usual page size for one envelope
	const MAX_SEGS    = 1500;

	public static function descriptors(): array {
		return array(
			self::VERB_AREA => array(
				'verb'          => self::VERB_AREA,
				'provider'      => 'doorhangers',
				'app'           => 'doorhangers',
				'tier'          => 'staff',
				'needs_app'     => false,
				'callback'      => array( __CLASS__, 'area_from_capability' ),
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'summary'       => 'The houses and road segments in an area (a box, a point and radius, or up to 12 streets): '
					. 'points, streets and segments for anyone it allows; house numbers and No-Solicit flags only for holders of Doorhangers, '
					. 'No-Solicit houses left out for anyone else. '
					. 'Never a name or contact; never the shared device.',
			),
			self::VERB_ROADS => array(
				'verb'          => self::VERB_ROADS,
				'provider'      => 'doorhangers',
				'app'           => 'doorhangers',
				'tier'          => 'staff',
				'needs_app'     => false,
				'callback'      => array( __CLASS__, 'roads_from_capability' ),
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'summary'       => 'The road segments in a box (under 3 km a side), each with its kind of road, subdivision, whose rules hold '
					. 'on each side and how many homes are on it, counted by the map. Never a house, a number or a name; never the shared device.',
			),
			self::VERB_HUNG => array(
				'verb'          => self::VERB_HUNG,
				'provider'      => 'doorhangers',
				'app'           => 'doorhangers',
				'tier'          => 'viewer',
				'needs_app'     => true,
				'callback'      => array( __CLASS__, 'hung_from_capability' ),
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'summary'       => 'The streets door hangers went on (or are planned for) lately: street, ZIP, town, day, status, house count '
					. 'and number range. Holders of Doorhangers; never a house or a person.',
			),
		);
	}

	private static function no( $verb, $why, $msg, $denied = false ) {
		$out = array( 'success' => false, 'verb' => $verb, 'message' => $msg );
		if ( $denied ) {
			$out['denied'] = true;
			$out['reason'] = $why;
		} else {
			$out['error'] = $why;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ doorhangers.hung_streets */

	public static function hung_from_capability( array $args ): array {
		global $wpdb;
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( ! empty( $args['is_kiosk'] ) || zdh_is_kiosk( $uid ) ) {
			return self::no( self::VERB_HUNG, 'kiosk', 'Doorhangers is not available on the shared device.', true );
		}
		if ( $uid <= 0 || ! zdh_user_can_use( $uid ) ) {
			return self::no( self::VERB_HUNG, 'app', 'You do not hold the Doorhangers app.', true );
		}
		$days = isset( $args['days'] ) && is_numeric( $args['days'] ) ? (int) $args['days'] : 365;
		$days = max( 1, min( 3650, $days ) );
		if ( is_object( $wpdb ) && property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		$rows = ZDH_Bridge::hung_streets( $uid, $days );
		if ( ! is_array( $rows ) || ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) ) {
			return self::no( self::VERB_HUNG, 'db', 'The door-hanger log could not be read just now.' );
		}
		return array( 'success' => true, 'verb' => self::VERB_HUNG, 'days' => $days, 'rows' => $rows, 'count' => count( $rows ) );
	}

	/* ------------------------------------------------------------------ doorhangers.area_houses */

	/** An envelope from {xmin,ymin,xmax,ymax} or {lat,lng} + radius; null when neither reads. */
	public static function envelope_from( array $args ) {
		$e = $args['envelope'] ?? null;
		if ( is_string( $e ) ) {
			$e = json_decode( $e, true );
		}
		if ( is_array( $e ) && isset( $e['xmin'], $e['ymin'], $e['xmax'], $e['ymax'] )
			&& is_numeric( $e['xmin'] ) && is_numeric( $e['ymin'] ) && is_numeric( $e['xmax'] ) && is_numeric( $e['ymax'] ) ) {
			$x0 = (float) $e['xmin']; $x1 = (float) $e['xmax']; $y0 = (float) $e['ymin']; $y1 = (float) $e['ymax'];
			if ( $x1 <= $x0 || $y1 <= $y0 || abs( $y0 ) > 90 || abs( $y1 ) > 90 || abs( $x0 ) > 180 || abs( $x1 ) > 180 ) {
				return null;
			}
			return array( 'xmin' => $x0, 'ymin' => $y0, 'xmax' => $x1, 'ymax' => $y1 );
		}
		$n = $args['near'] ?? null;
		if ( is_array( $n ) && isset( $n['lat'], $n['lng'] ) && is_numeric( $n['lat'] ) && is_numeric( $n['lng'] )
			&& abs( (float) $n['lat'] ) <= 90 && abs( (float) $n['lng'] ) <= 180 ) {
			$r   = isset( $args['radius_m'] ) && is_numeric( $args['radius_m'] ) ? (float) $args['radius_m'] : 300.0;
			$r   = max( 25.0, min( 800.0, $r ) );
			$lat = (float) $n['lat'];
			$dy  = $r / 110540.0;
			$dx  = $r / ( 111320.0 * max( 0.01, cos( deg2rad( $lat ) ) ) );
			return array( 'xmin' => (float) $n['lng'] - $dx, 'ymin' => $lat - $dy, 'xmax' => (float) $n['lng'] + $dx, 'ymax' => $lat + $dy );
		}
		return null;
	}

	/** The key a non-holder sees: stable on this site, says nothing about the address. */
	public static function opaque_key( $route_key ) {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'nonce' ) : 'zdh';
		return 'x' . substr( hash_hmac( 'sha256', 'zdh-area|' . $route_key, $salt ), 0, 16 );
	}

	public static function area_from_capability( array $args ): array {
		$v   = self::VERB_AREA;
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( ! empty( $args['is_kiosk'] ) || zdh_is_kiosk( $uid ) ) {
			return self::no( $v, 'kiosk', __( 'Doorhangers is not available on the shared device.', 'zorderz' ), true );
		}
		if ( $uid <= 0 ) {
			return self::no( $v, 'signed_out', __( 'Sign in first.', 'zorderz' ), true );
		}
		$holder = zdh_user_can_use( $uid );
		$env    = self::envelope_from( $args );
		$names  = array();
		foreach ( array_slice( (array) ( $args['streets'] ?? array() ), 0, 40 ) as $s ) {
			if ( ! is_scalar( $s ) ) {
				continue;
			}
			$s = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $s ) ) );
			if ( '' !== $s && mb_strlen( $s ) <= 80 && ! in_array( strtolower( $s ), array_map( 'strtolower', $names ), true ) ) {
				$names[] = $s;
			}
		}
		if ( count( $names ) > ZDH_Plan::MAX_STREETS ) {
			return self::no( $v, 'too_many_streets', sprintf( /* translators: %d: a number */ __( 'At most %d streets at a time.', 'zorderz' ), ZDH_Plan::MAX_STREETS ) );
		}
		if ( ! $env && ! $names ) {
			return self::no( $v, 'no_area', __( 'Give an area: a box, a point and radius, or street names.', 'zorderz' ) );
		}
		if ( $env ) {
			$res = ZDH_Geo::find_in_area( array(), $env );
		} else {
			$streets = array_map( function ( $n ) { return array( 'name' => $n, 'coverage' => 'full', 'from' => '', 'to' => '' ); }, $names );
			$zip     = ZDZ_Postcode::kept( $args['zip'] ?? '' );
			$city    = mb_substr( sanitize_text_field( (string) ( $args['city'] ?? '' ) ), 0, 60 );
			$res     = ZDH_Geo::find( $streets, array(), array( 'zip' => $zip, 'city' => $city ) );
		}
		if ( is_wp_error( $res ) ) {
			$code = (string) $res->get_error_code();
			return self::no( $v, 'too_big' === $code ? 'too_big' : ( 'zdh_no_source' === $code ? 'no_source' : 'map_down' ),
				'too_big' === $code ? 'That area is too large. Ask for a smaller one.' : ( 'zdh_no_source' === $code ? $res->get_error_message() : 'The address map did not answer. Try again in a minute.' ) );
		}
		if ( ! is_array( $res ) || ! isset( $res['addresses'] ) || ! is_array( $res['addresses'] ) ) {
			return self::no( $v, 'map_down', __( 'The address map did not answer. Try again in a minute.', 'zorderz' ) );
		}
		if ( ! ZDH_Geo::plannable( (string) ( $res['source'] ?? '' ) ) ) {
			// outside the regional layer: the open map's guesses are for drawing, never for planning (as the plan seam)
			return self::no( $v, 'not_region', __( 'The regional address layer has no houses there. Routes are only planned from it.', 'zorderz' ) );
		}
		$addr = array_values( array_filter( $res['addresses'], function ( $a ) { return is_array( $a ) && isset( $a['lat'], $a['lng'] ) && null !== $a['lat'] && null !== $a['lng']; } ) );
		$truncated = count( $addr ) >= self::MAX_HOUSES;
		$addr = array_slice( $addr, 0, self::MAX_HOUSES );
		if ( class_exists( 'ZDH_NoSolicit' ) ) {
			global $wpdb;
			if ( is_object( $wpdb ) && property_exists( $wpdb, 'last_error' ) ) { $wpdb->last_error = ''; }
			$addr = ZDH_NoSolicit::tag( $addr );
			if ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) {
				// an unread No-Solicit list must not look like "no house has a sign"
				return self::no( $v, 'db', __( 'The No-Solicit list could not be read just now.', 'zorderz' ) );
			}
		}
		$houses    = array();
		$by_street = array();
		$ns_count  = 0;
		$seen      = array();
		foreach ( $addr as $a ) {
			$skey = (string) ( $a['street_key'] ?? '' );
			$rk   = ZDH_Plan::house_key( (string) ( $a['number'] ?? '' ), (string) ( $a['unit'] ?? '' ), $skey, (string) ( $a['zip'] ?? '' ) );
			if ( isset( $seen[ $rk ] ) ) {
				continue;
			}
			$seen[ $rk ] = true;
			$ns = ! empty( $a['no_solicit'] );
			if ( $ns ) {
				$ns_count++;
			}
			if ( $ns && ! $holder ) {
				// the safety floor: someone who cannot see the flag never gets the house at all (only the count)
				if ( ! isset( $by_street[ $skey ] ) ) {
					$by_street[ $skey ] = array( 'street' => (string) ( $a['street'] ?? '' ), 'street_key' => $skey, 'houses' => 0, 'no_solicit' => 0 );
				}
				$by_street[ $skey ]['no_solicit']++;
				continue;
			}
			$st = (string) ( $a['street'] ?? '' );
			if ( ! isset( $by_street[ $skey ] ) ) {
				$by_street[ $skey ] = array( 'street' => $st, 'street_key' => $skey, 'houses' => 0, 'no_solicit' => 0 );
			}
			$by_street[ $skey ]['houses']++;
			if ( $ns ) {
				$by_street[ $skey ]['no_solicit']++;
			}
			$h = array(
				'k'          => $holder ? $rk : self::opaque_key( $rk ),
				'lat'        => round( (float) $a['lat'], 7 ),
				'lng'        => round( (float) $a['lng'], 7 ),
				'seg'        => isset( $a['seg'] ) && null !== $a['seg'] ? (int) $a['seg'] : null,
				'street'     => $st,
				'street_key' => $skey,
				'zip'        => ZDZ_Postcode::kept( $a['zip'] ?? '' ),
				'city'       => (string) ( $a['city'] ?? '' ),
			);
			if ( $holder ) {
				$h['number']     = (string) ( $a['number'] ?? '' );
				$h['unit']       = (string) ( $a['unit'] ?? '' );
				$h['no_solicit'] = $ns ? 1 : 0;
			}
			$houses[] = $h;
		}
		$segments = array();
		foreach ( array_slice( (array) ( $res['segments'] ?? array() ), 0, self::MAX_SEGS ) as $s ) {
			$row = is_array( $s ) ? self::segment_out( $s ) : null;
			if ( $row ) {
				$segments[] = $row;
			}
		}
		if ( $houses && ! $segments ) {
			// the road layer did not answer (ZDH_Geo keeps that quiet); houses with no roads would plan as one walk in no
			// order
			return self::no( $v, 'map_down', __( 'The road map did not answer. Try again in a minute.', 'zorderz' ) );
		}
		if ( $segments && class_exists( 'ZDH_Walk_Facts' ) && false !== ( $args['facts'] ?? true ) ) {
			$segments = ZDH_Walk_Facts::attach( $segments, (string) ( $res['source'] ?? 'region' ) );
		}
		return array(
			'success'   => true,
			'verb'      => $v,
			'holder'    => (bool) $holder,           // whether house numbers and No-Solicit flags are included
			'source'    => (string) ( $res['source'] ?? 'region' ),
			'houses'    => $houses,
			'segments'  => $segments,
			'streets'   => array_values( $by_street ),
			'counts'    => array( 'houses' => count( $houses ), 'segments' => count( $segments ), 'no_solicit' => $ns_count ),
			'truncated' => $truncated,
			'envelope'  => $env ?: ( $res['envelope'] ?? null ),
			'zip'       => (string) ( $res['zip'] ?? '' ),
		);
	}

	/* ------------------------------------------------------------------ road segments as another app reads them */

	/** One segment for another app: its line, its corners and what kind of road it is; null when it has no line. */
	private static function segment_out( array $s ) {
		$path = array();
		foreach ( array_slice( is_array( $s['path'] ?? null ) ? $s['path'] : array(), 0, 400 ) as $p ) {
			if ( is_array( $p ) && count( $p ) >= 2 && is_numeric( $p[0] ) && is_numeric( $p[1] ) ) {
				$path[] = array( round( (float) $p[0], 7 ), round( (float) $p[1], 7 ) );
			}
		}
		if ( count( $path ) < 2 ) {
			return null;
		}
		return array(
			'id'    => isset( $s['id'] ) ? (int) $s['id'] : null,
			'name'  => (string) ( $s['name'] ?? '' ),
			'key'   => (string) ( $s['key'] ?? ( class_exists( 'ZDH_DB' ) ? ZDH_DB::street_key( (string) ( $s['name'] ?? '' ) ) : '' ) ),
			'path'  => $path,
			'fnode' => isset( $s['fnode'] ) && is_numeric( $s['fnode'] ) ? (int) $s['fnode'] : null,
			'tnode' => isset( $s['tnode'] ) && is_numeric( $s['tnode'] ) ? (int) $s['tnode'] : null,
		) + self::road_fields( $s );
	}

	/**
	 * What kind of road a segment is (kind, busy: ZDH_Geo's closed list) and the region's own words for it: its road and
	 * segment class, its subdivision, whose rules hold on its left and right (upper case, so one list of places can name them),
	 * its speed and length. Empty or null = not known.
	 */
	public static function road_fields( array $s ) {
		$pos = function ( $k ) use ( $s ) { return isset( $s[ $k ] ) && is_numeric( $s[ $k ] ) && (int) $s[ $k ] > 0 ? (int) $s[ $k ] : null; };
		return array(
			'kind'      => in_array( $s['kind'] ?? '', ZDH_Geo::ROAD_KINDS, true ) ? $s['kind'] : '',
			'busy'      => empty( $s['busy'] ) ? 0 : 1,
			'road_class'  => ZDH_Geo::code( $s['road_class'] ?? '' ),
			'segment_class'  => ZDH_Geo::code( $s['segment_class'] ?? '' ),
			'subdivision'  => $pos( 'subdivision' ),
			'left_jurisdiction'      => strtoupper( ZDH_Geo::code( $s['left_jurisdiction'] ?? '' ) ),
			'right_jurisdiction'      => strtoupper( ZDH_Geo::code( $s['right_jurisdiction'] ?? '' ) ),
			'speed'     => $pos( 'speed' ),
			'length_ft' => isset( $s['length_ft'] ) && is_numeric( $s['length_ft'] ) && (float) $s['length_ft'] > 0 ? round( (float) $s['length_ft'], 1 ) : null,
		);
	}

	/* ------------------------------------------------------------------ doorhangers.area_roads */

	public static function roads_from_capability( array $args ): array {
		$v   = self::VERB_ROADS;
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( ! empty( $args['is_kiosk'] ) || zdh_is_kiosk( $uid ) ) {
			return self::no( $v, 'kiosk', __( 'Doorhangers is not available on the shared device.', 'zorderz' ), true );
		}
		if ( $uid <= 0 ) {
			return self::no( $v, 'signed_out', __( 'Sign in first.', 'zorderz' ), true );
		}
		$env = self::envelope_from( array( 'envelope' => $args['envelope'] ?? null ) );
		if ( ! $env ) {
			return self::no( $v, 'no_area', __( 'Give a box: xmin, ymin, xmax, ymax.', 'zorderz' ) );
		}
		if ( $env['xmax'] - $env['xmin'] > self::ROADS_DEG || $env['ymax'] - $env['ymin'] > self::ROADS_DEG ) {
			return self::no( $v, 'too_big', __( 'That area is too large. Ask for a smaller one.', 'zorderz' ) );
		}
		$got = self::roads_and_counts( $env );
		if ( is_wp_error( $got ) ) {
			$none = 'zdh_no_source' === $got->get_error_code();
			return self::no( $v, $none ? 'no_source' : 'map_down', $none ? __( 'No road map is set for this site.', 'zorderz' ) : __( 'The road map did not answer. Try again in a minute.', 'zorderz' ) );
		}
		$segments = array();
		$on       = 0;
		foreach ( array_slice( $got['segments'], 0, self::MAX_ROADS ) as $s ) {
			$row = is_array( $s ) && ! empty( $s['id'] ) ? self::segment_out( $s ) : null;
			if ( ! $row ) {
				continue;
			}
			$row['homes'] = (int) ( $got['counts'][ $row['id'] ] ?? 0 );
			$on          += $row['homes'];
			$segments[]   = $row;
		}
		if ( ! $segments ) {
			return self::no( $v, 'no_roads', __( 'The map has no roads in that box.', 'zorderz' ) );
		}
		return array(
			'success'   => true,
			'verb'      => $v,
			'segments'  => $segments,
			'counts'    => array( 'segments' => count( $segments ), 'homes' => array_sum( array_map( 'intval', $got['counts'] ) ), 'homes_on_segments' => $on, 'homes_without_segment' => (int) ( $got['counts'][0] ?? 0 ) ),
			'truncated' => count( $got['segments'] ) >= self::MAX_ROADS || $got['exceeded'],
			'envelope'  => $env,
			'source'    => $got['source'],
		);
	}

	/**
	 * The roads in a box and how many homes are on each: from the regional map, which counts them itself, when one is set;
	 * else from the map the app plans on (the site's own provider, or the open map), whose houses are counted here and go
	 * no further. { segments, counts: [segment id => n, 0 => with no segment], exceeded, source } or WP_Error.
	 */
	private static function roads_and_counts( array $env ) {
		$s = ZDH_Geo::source();
		if ( ZDH_Geo::configured() && '' !== $s['layers']['roads'] ) {
			$segs = ZDH_Geo::segments_in_envelope( $env );
			if ( is_wp_error( $segs ) || ! is_array( $segs ) ) {
				return new WP_Error( 'zdh_gis_bad', 'roads' );
			}
			$homes = ZDH_Geo::home_counts( $env );
			if ( is_wp_error( $homes ) ) {
				return new WP_Error( 'zdh_gis_bad', 'counts' );
			}
			return array( 'segments' => $segs, 'counts' => (array) $homes['counts'], 'exceeded' => ! empty( $homes['exceeded'] ), 'source' => 'region' );
		}
		$res = ZDH_Geo::find_in_area( array(), $env );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! is_array( $res ) || ! is_array( $res['segments'] ?? null ) ) {
			return new WP_Error( 'zdh_gis_bad', 'roads' );
		}
		$counts = array();
		foreach ( (array) ( $res['addresses'] ?? array() ) as $a ) {
			if ( is_array( $a ) ) {
				$k            = isset( $a['seg'] ) && null !== $a['seg'] ? (int) $a['seg'] : 0;
				$counts[ $k ] = ( $counts[ $k ] ?? 0 ) + 1;
			}
		}
		return array( 'segments' => $res['segments'], 'counts' => $counts, 'exceeded' => false, 'source' => (string) ( $res['source'] ?? '' ) );
	}
}
