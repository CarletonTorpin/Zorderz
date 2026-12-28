<?php
/**
 * ZRP_Schools -- the schools in an area, for the trailer's spots: a name, a kind and a point, asked once per box and kept a
 * day.
 *
 * Where they come from:
 *   the region's own layer   an ArcGIS feature layer the business names (option `zrp_school_layer`, filter of the same name,
 *                            territories.yml `canvassing.school_layer`):
 *                              label   who publishes it, as a card says it
 *                              url     its https query address
 *                              fields  its own names for name, short_name and kind
 *                              kinds   its codes for schools families drive to every school day => what each is
 *                                      (elementary, middle, high, all, private, other). A code that is not here is left out;
 *                                      with no kinds at all every school in the layer counts
 *   the open street map      when no layer is named, wherever Doorhangers may ask that map
 * Core names no region: with neither, in_box() says there is no school map, and a card never makes up a school.
 *
 * A school named virtual, online, remote, correspondence, independent study or home school has no daily drop-off and is left out, whatever its kind.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Schools {

	const OPTION    = 'zrp_school_layer';
	const FIELDS    = array( 'name', 'short_name', 'kind' );
	const KINDS     = array( 'elementary', 'middle', 'high', 'all', 'private', 'other' );
	const CACHE_S   = 86400;
	const DOWN_S    = 600;
	const TIMEOUT_S = 12;
	const MAX       = 100;
	const SAME_M    = 400;   // two entries of one name this close are one school (a map may hold its gate and its grounds)

	/** The region's school layer as configured, checked; its url is '' when none is named. */
	public static function layer() {
		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		return self::clean_layer( apply_filters( 'zrp_school_layer', is_array( $raw ) ? $raw : array() ) );
	}

	/** A layer with every value checked: an https address, plain field names, kinds from KINDS. Pure. */
	public static function clean_layer( $raw ) {
		$raw = is_array( $raw ) ? $raw : array();
		$url = is_scalar( $raw['url'] ?? '' ) ? trim( (string) ( $raw['url'] ?? '' ) ) : '';
		$out = array(
			'label'  => is_scalar( $raw['label'] ?? '' ) ? mb_substr( trim( wp_strip_all_tags( (string) ( $raw['label'] ?? '' ) ) ), 0, 60 ) : '',
			'url'    => preg_match( '#\Ahttps://[A-Za-z0-9.\-]+(?::\d+)?/[A-Za-z0-9_./\-]*\z#', $url ) ? $url : '',
			'fields' => array_combine( self::FIELDS, self::FIELDS ),
			'kinds'  => array(),
		);
		foreach ( self::FIELDS as $k ) {
			$f = is_array( $raw['fields'] ?? null ) && is_scalar( $raw['fields'][ $k ] ?? null ) ? trim( (string) $raw['fields'][ $k ] ) : '';
			if ( preg_match( '/\A[A-Za-z_][A-Za-z0-9_]{0,40}\z/', $f ) ) {
				$out['fields'][ $k ] = $f;
			}
		}
		foreach ( array_slice( is_array( $raw['kinds'] ?? null ) ? $raw['kinds'] : array(), 0, 100, true ) as $code => $kind ) {
			$code = mb_substr( trim( (string) $code ), 0, 80 );
			if ( '' !== $code && is_string( $kind ) && in_array( $kind, self::KINDS, true ) ) {
				$out['kinds'][ $code ] = $kind;
			}
		}
		return $out;
	}

	/** Which map answers: 'region', 'osm', or '' when there is none. */
	public static function source() {
		if ( '' !== self::layer()['url'] ) {
			return 'region';
		}
		return class_exists( 'ZDH_Geo' ) && method_exists( 'ZDH_Geo', 'osm_on' ) && ZDH_Geo::osm_on() ? 'osm' : '';
	}

	/** Who says so, on a card. */
	public static function source_label() {
		$source = self::source();
		if ( 'region' === $source ) {
			$label = self::layer()['label'];
			return '' !== $label ? $label : __( 'The regional school map', 'zorderz' );
		}
		return 'osm' === $source ? __( 'The open street map', 'zorderz' ) : '';
	}

	/** The cache key of a box, rounded so a box asked again is found, for this source. */
	public static function key( array $box ) {
		$at = array_map( function ( $k ) use ( $box ) { return number_format( (float) $box[ $k ], 3, '.', '' ); }, array( 'xmin', 'ymin', 'xmax', 'ymax' ) );
		return 'zrp_sch_' . md5( ( 'region' === self::source() ? (string) wp_json_encode( self::layer() ) : 'osm' ) . '|' . implode( ',', $at ) );
	}

	/** Is a school of this code and name one families drive to each school day? Its kind, or ''. */
	public static function kind_of( $code, $name, array $kinds ) {
		if ( preg_match( '/\b(?:virtual|online|on-line|remote|correspondence|independent study|home ?school|distance learning|e-?academy|cyber)\b/i', (string) $name ) ) {
			return '';
		}
		return $kinds ? (string) ( $kinds[ trim( (string) $code ) ] ?? '' ) : 'other';
	}

	/**
	 * The schools in a box: a list of { name, kind, lat, lng }, nearest its middle first and at most MAX; or a WP_Error
	 * ('no_source', 'schools_down') that the caller says. Kept a day per box; a failure is not asked again for DOWN_S.
	 */
	public static function in_box( array $box ) {
		$source = self::source();
		if ( '' === $source ) {
			return new WP_Error( 'no_source', __( 'No school map is set for this site.', 'zorderz' ) );
		}
		$key = self::key( $box );
		$hit = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		if ( get_transient( 'zrp_sch_down' ) ) {
			return new WP_Error( 'schools_down', __( 'The school map did not answer a moment ago.', 'zorderz' ) );
		}
		$found = 'region' === $source ? self::from_layer( $box ) : self::from_open_map( $box );
		if ( is_wp_error( $found ) ) {
			set_transient( 'zrp_sch_down', 1, self::DOWN_S );
			return $found;
		}
		$mid = array( ( $box['ymin'] + $box['ymax'] ) / 2, ( $box['xmin'] + $box['xmax'] ) / 2 );
		$far = function ( $s ) use ( $mid ) { return ZRP_Spots::dist( $mid, array( $s['lat'], $s['lng'] ) ); };
		usort( $found, function ( $a, $b ) use ( $far ) { return $far( $a ) <=> $far( $b ) ?: strcmp( $a['name'], $b['name'] ); } );
		$out = array();
		foreach ( $found as $s ) {
			foreach ( $out as $o ) {
				if ( mb_strtolower( $o['name'] ) === mb_strtolower( $s['name'] ) && ZRP_Spots::dist( array( $o['lat'], $o['lng'] ), array( $s['lat'], $s['lng'] ) ) < self::SAME_M ) {
					continue 2;
				}
			}
			$out[] = $s;
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		set_transient( $key, $out, self::CACHE_S );
		return $out;
	}

	/** One question to a map: its decoded answer, or a WP_Error that never carries the map's own words. */
	private static function post( $url, array $body ) {
		$args = array( 'timeout' => self::TIMEOUT_S, 'headers' => array( 'Accept' => 'application/json', 'User-Agent' => 'Zorderz-Route-Planner/1.0 (WordPress)' ), 'body' => $body );
		$r    = class_exists( 'ZDZ_Outbound' ) ? ZDZ_Outbound::send( 'POST', $url, $args, false, 2 ) : wp_remote_post( $url, $args );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'schools_down', __( 'The school map did not answer.', 'zorderz' ) );
		}
		$j = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) || ! is_array( $j ) || isset( $j['error'] ) ) {
			return new WP_Error( 'schools_down', __( 'The school map sent an answer the app could not read.', 'zorderz' ) );
		}
		return $j;
	}

	private static function row( $name, $kind, $lat, $lng ) {
		return array( 'name' => self::title( mb_substr( sanitize_text_field( trim( (string) preg_replace( '/\s+/u', ' ', (string) $name ) ) ), 0, 80 ) ), 'kind' => $kind, 'lat' => round( (float) $lat, 6 ), 'lng' => round( (float) $lng, 6 ) );
	}

	private static function from_layer( array $box ) {
		$l = self::layer();
		$j = self::post( $l['url'], array(
			'where'          => '1=1',
			'geometry'       => wp_json_encode( array( 'xmin' => $box['xmin'], 'ymin' => $box['ymin'], 'xmax' => $box['xmax'], 'ymax' => $box['ymax'], 'spatialReference' => array( 'wkid' => 4326 ) ) ),
			'geometryType'   => 'esriGeometryEnvelope',
			'inSR'           => '4326',
			'spatialRel'     => 'esriSpatialRelIntersects',
			'outFields'      => implode( ',', array_unique( $l['fields'] ) ),
			'returnGeometry' => 'true',
			'outSR'          => '4326',
			'f'              => 'json',
		) );
		if ( is_wp_error( $j ) ) {
			return $j;
		}
		if ( ! is_array( $j['features'] ?? null ) ) {
			return new WP_Error( 'schools_down', __( 'The school map sent an answer the app could not read.', 'zorderz' ) );
		}
		$out = array();
		foreach ( $j['features'] as $f ) {
			$a    = array_change_key_case( is_array( $f['attributes'] ?? null ) ? $f['attributes'] : array(), CASE_LOWER );
			$get  = function ( $k ) use ( $a, $l ) { $v = $a[ strtolower( $l['fields'][ $k ] ) ] ?? ''; return is_scalar( $v ) ? trim( (string) $v ) : ''; };
			$name = '' !== $get( 'name' ) ? $get( 'name' ) : $get( 'short_name' );
			$kind = self::kind_of( $get( 'kind' ), $name, $l['kinds'] );
			if ( '' !== $name && '' !== $kind && is_numeric( $f['geometry']['x'] ?? null ) && is_numeric( $f['geometry']['y'] ?? null ) ) {
				$out[] = self::row( $name, $kind, $f['geometry']['y'], $f['geometry']['x'] );
			}
		}
		return $out;
	}

	private static function from_open_map( array $box ) {
		$bb = implode( ',', array_map( function ( $k ) use ( $box ) { return number_format( (float) $box[ $k ], 6, '.', '' ); }, array( 'ymin', 'xmin', 'ymax', 'xmax' ) ) );
		$j  = self::post( ZDH_Geo::OVERPASS, array( 'data' => '[out:json][timeout:10];nwr["amenity"="school"]["name"](' . $bb . ');out center 300;' ) );
		if ( is_wp_error( $j ) ) {
			return $j;
		}
		if ( ! is_array( $j['elements'] ?? null ) ) {
			return new WP_Error( 'schools_down', __( 'The school map sent an answer the app could not read.', 'zorderz' ) );
		}
		$out = array();
		foreach ( $j['elements'] as $e ) {
			$at   = is_array( $e['center'] ?? null ) ? $e['center'] : ( is_array( $e ) ? $e : array() );
			$name = is_scalar( $e['tags']['name'] ?? null ) ? trim( (string) $e['tags']['name'] ) : '';
			$kind = self::kind_of( '', $name, array() );
			if ( '' !== $name && '' !== $kind && is_numeric( $at['lat'] ?? null ) && is_numeric( $at['lon'] ?? null ) ) {
				$out[] = self::row( $name, $kind, $at['lat'], $at['lon'] );
			}
		}
		return $out;
	}

	/** "EXAMPLE ELEMENTARY" -> "Example Elementary" (public records are often in capitals). */
	public static function title( $s ) {
		$s = (string) $s;
		if ( '' === $s || $s !== mb_strtoupper( $s ) ) {
			return $s;
		}
		return (string) preg_replace_callback( "/[\\pL][\\pL\\pN']*/u", function ( $m ) {
			return in_array( $m[0], array( 'STEM', 'STEAM', 'II', 'III', 'IV', 'K' ), true ) ? $m[0] : mb_substr( $m[0], 0, 1 ) . mb_strtolower( mb_substr( $m[0], 1 ) );
		}, $s );
	}
}
