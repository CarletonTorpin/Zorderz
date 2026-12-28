<?php
/**
 * ZRP_Plan -- "Plan N routes": candidate door-hanger walks from a neighborhood ranker, the survey's tags and the
 * forecast, sent to Doorhangers by a press.
 *
 * Who does what (data crosses apps only through read verbs; writes only through the seam and a press):
 *
 *   POST plan         the request (area, date, count, hours, start, product, wishes) -> a neighborhood ranker connected
 *                     to the platform ranks neighborhoods through its read verb (Charts' `charts.prospect` by default;
 *                     filter `zrp_rank_verb`), with the re-hang window as exclude.hung_within_days and what the routes are
 *                     for as its weights (ZRP_Hang_Rank), and the planner's own Open-Meteo call judges the day for each
 *                     neighborhood (ZRP_Weather). Without a ranker, routes are drawn on the map.
 *   POST plan/near    the ZIP code the phone is in, for a sentence that named no place. The point is used for that answer only.
 *   POST plan/area    one neighborhood's material, each read as the person through the registry:
 *                       doorhangers.area_houses   the address map's houses (house keys, No-Solicit flags for holders)
 *                                                 and roads
 *                       routeplanner.street_tags  the survey's CONFIRMED tags on those streets (this app's own verb)
 *                       doorhangers.hung_streets  what was hung (or is planned) within the re-hang window
 *                       routeplanner.gate_codes   for the private roads there: is a gate code on file, and since when
 *                       charts.gated_customers    how many customers live on each: 'few', a number from 5, or none
 *                     The page cuts walks from it with Doorhangers' own planWalks (assets/walks.js) and scores them in
 *                     the planner (assets/plan.js): the planner owns the tags; the ranker's ingredient list stays its own.
 *   POST plan/send    a route the person picked, edited or drew -> Doorhangers' preview (filter zdh_plan_preview, source
 *                     'routeplanner', the walks as house keys in walking order). Doorhangers checks every key against
 *                     the address map on the server (never trusted from the browser), keeps 12 streets and 400 houses
 *                     at most, never a No-Solicit house, and holds the resolved route for 10 minutes under a token.
 *   POST plan/create  the press: Doorhangers writes the route (filter zdh_plan_create). Logged here: who pressed, when,
 *                     which route, its houses -- wp_zrp_sends.
 *   GET  plan/sends   this person's recent sends (the admin tier: everyone's), and the routes planned in Doorhangers itself.
 *
 * The ranker's contract: args { recipe: { near, how_many, exclude: { hung_within_days }, spread }, app }; answer
 * { success, rows: [ { lat, lon, bounds: [4 numbers], streets: [...], ... } ], notes, ingredients, read_as, recipe,
 * data_as_of }. The recipe may also carry `product`, `ingredients` (figure => 0..1) and `replace_weights`. The area said is one of: a ZIP; a town, community or neighborhood name (the ranker's own `near`
 * words); or an address -- a past job's, say -- found on the address map through Doorhangers, whose ZIP the ranker
 * ranks and whose nearest neighborhoods are kept (`near` is a place, not an address).
 *
 * Sales and the admin tier (zrp_user_can_use: never the shared kiosk). Sending needs Doorhangers on the person's
 * account (Doorhangers' own rule). Nothing here names a customer: a route is streets, houses and counts.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Plan {

	const MAX_COUNT   = 5;
	const MAX_HOURS   = 4.0;
	const MAX_AHEAD   = 60;      // days: a plan further out than this has no forecast and no ranking worth keeping
	/** The form's choices, in one place: the page draws its lists from them, and the sentence reader reads to them. */
	const HOURS       = array( 1.0, 1.5, 2.0, 3.0, 4.0 );
	const START_MIN   = 8;
	const START_MAX   = 16;
	const ADDRESS_MI  = 2.0;     // "near an address": the neighborhoods within this many miles, nearest first
	const MAX_WX      = 4;       // forecast calls per plan (cells further apart share the nearest one)
	const MAX_WALKS   = 10;      // as Doorhangers (ZDH_Plan::MAX_WALKS)
	const MAX_HOUSES  = 400;     // as Doorhangers
	const MAX_STREETS = 12;      // as Doorhangers
	/** How long Doorhangers holds a checked route before the press, in seconds (ZDH_Plan::TOKEN_TTL). The page decides by it whether a check may have run out. */
	const CHECK_SECS  = 600;
	const BOX_DEG     = 0.012;   // a neighborhood's padded box is at most this (a ranker's patch is ~0.003 deg)
	const DRAW_DEG    = 0.03;    // a drawn route's box (Doorhangers' own cap for a hand-drawn route is ~0.035 x 0.03)
	const VERB_RANK   = 'charts.prospect';
	const VERB_AREA   = 'doorhangers.area_houses';
	const VERB_HUNG   = 'doorhangers.hung_streets';
	const VERB_TAGS   = 'routeplanner.street_tags';
	const VERB_GATED  = 'charts.gated_customers';
	const VERB_ROUTES = 'doorhangers.list';
	/** How far round the phone houses are read for its ZIP code: about 650 m, then about 1.3 km, round a point snapped to a grid. */
	const NEAR_STEPS  = array( 0.006, 0.012 );
	const NEAR_SNAP   = 0.005;

	/** The ranker's read verb: Charts' `charts.prospect`, or the one a site names (filter `zrp_rank_verb`). */
	public static function rank_verb() {
		$v = function_exists( 'apply_filters' ) ? (string) apply_filters( 'zrp_rank_verb', self::VERB_RANK ) : self::VERB_RANK;
		return preg_match( '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $v ) ? $v : self::VERB_RANK;
	}

	/** What the business calls a postal code, inside a sentence. */
	public static function postcode(): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'postcode_word' ) ? (string) ZDZ_Business_Profile::postcode_word() : 'ZIP';
	}

	/** Is a neighborhood ranker registered? */
	public static function ranker_ready() {
		return class_exists( 'ZDZ_Capabilities' ) && method_exists( 'ZDZ_Capabilities', 'get' ) && (bool) ZDZ_Capabilities::get( self::rank_verb() );
	}

	/** Houses an hour for a route's time: Doorhangers' own planning pace (ZDH_Plan::min_per_house()). */
	public static function per_hour() {
		if ( class_exists( 'ZDH_Plan' ) && method_exists( 'ZDH_Plan', 'min_per_house' ) ) {
			$m = (float) ZDH_Plan::min_per_house();
			return $m > 0 ? 60 / $m : 50.0;
		}
		return 40.0;
	}

	public static function t_sends() { global $wpdb; return $wpdb->prefix . 'zrp_sends'; }

	public static function create_tables() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::t_sends() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			drop_id bigint(20) unsigned NOT NULL DEFAULT 0,
			assigned_uid bigint(20) unsigned NOT NULL DEFAULT 0,
			houses int(11) NOT NULL DEFAULT 0,
			walks int(11) NOT NULL DEFAULT 1,
			streets varchar(255) NOT NULL DEFAULT '',
			zip varchar(10) NOT NULL DEFAULT '',
			plan_date date NULL,
			hours varchar(20) NOT NULL DEFAULT '',
			kind varchar(10) NOT NULL DEFAULT 'planned',
			score int(11) NULL,
			weather varchar(10) NOT NULL DEFAULT '',
			area varchar(80) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY user_created (user_id, created_at),
			KEY drop_id (drop_id)
		) $c;" );
	}

	public static function routes( $may ) {
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/plan', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_plan' ), 'permission_callback' => $may ) );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/plan/area', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_area' ), 'permission_callback' => $may ) );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/plan/near', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_near' ), 'permission_callback' => $may ) );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/plan/send', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_send' ), 'permission_callback' => $may ) );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/plan/create', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_create' ), 'permission_callback' => $may ) );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/plan/sends', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_sends' ), 'permission_callback' => $may ) );
	}

	private static function err( $code, $msg, $status = 400 ) {
		return new WP_Error( $code, $msg, array( 'status' => $status ) );
	}

	/** The site's today (its own clock, not UTC: at 6 pm "tomorrow" is tomorrow). */
	public static function today() {
		return function_exists( 'current_time' ) ? (string) current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	}

	/** The nearest walk length the form offers (HOURS); a tie goes to the shorter. */
	public static function nearest_hours( $h ) {
		$best = self::HOURS[0];
		foreach ( self::HOURS as $x ) {
			if ( abs( $x - (float) $h ) < abs( $best - (float) $h ) - 1e-9 ) {
				$best = $x;
			}
		}
		return (float) $best;
	}

	/**
	 * How far into the site's day it is, in seconds (0 to 86399), by the site's own clock. Sent with `today` when the page loads,
	 * so a page left open over midnight knows the day without asking (the device's clock only counts the time that has passed).
	 */
	public static function day_secs() {
		$t = function_exists( 'current_time' ) ? (string) current_time( 'H:i:s' ) : gmdate( 'H:i:s' );
		$p = array_map( 'intval', explode( ':', $t ) ) + array( 0, 0, 0 );
		return max( 0, min( 86399, $p[0] * 3600 + $p[1] * 60 + $p[2] ) );
	}

	/** A plan date: Y-m-d, today to MAX_AHEAD days ahead; null otherwise. */
	public static function clean_date( $s ) {
		$s = trim( (string) $s );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$today = self::today();
		if ( $s < $today || $s > gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) + self::MAX_AHEAD * 86400 ) ) {
			return null;
		}
		return $s;
	}

	/**
	 * What kind of area was said: zip | address | place. An address is a house number then a street ("4100 Example Dr",
	 * "4100 Example Dr, Exampleton", "4100 Example Dr 00000").
	 */
	public static function read_area( $raw ) {
		$s = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $raw ) ) );
		$s = mb_substr( $s, 0, 80 );
		if ( ! ZDZ_Postcode::zip() ) {
			return self::read_area_abroad( $s );
		}
		if ( preg_match( '/^(\d{5})(?:[\s,]+[A-Za-z][A-Za-z .\'-]*)?$/', $s, $z ) ) {
			return array( 'kind' => 'zip', 'text' => $z[1], 'zip' => $z[1] ); // "00001 Testville": the ZIP
		}
		$s = trim( preg_replace( '/\s*(?:#|\b(?:apt|unit|ste|suite)\.?\s*)\s*[A-Za-z0-9-]+\s*(?=,|$|\s\d{5})/i', '', $s ) ); // a unit is not part of the street
		// the business's state words ("ST", "State") may stand before the ZIP; never a guess at any two letters ("Dr")
		$words = ( class_exists( 'ZDH_DB' ) && method_exists( 'ZDH_DB', 'state_words' ) ) ? ZDH_DB::state_words() : array();
		$state = $words ? '(?:(?:' . implode( '|', array_map( function ( $w ) { return preg_quote( $w, '/' ); }, $words ) ) . ')\.?\s*)?' : '';
		if ( preg_match( '/^(\d{1,6})\s+([A-Za-z0-9 .\'-]+?)(?:\s*,\s*([A-Za-z .\'-]+?))?(?:[\s,]+' . $state . '(\d{5}))?$/i', $s, $m ) && preg_match( '/[A-Za-z]{2}/', $m[2] ) ) {
			return array( 'kind' => 'address', 'text' => $s, 'number' => $m[1], 'street' => trim( $m[2] ), 'city' => trim( $m[3] ?? '' ), 'zip' => $m[4] ?? '' );
		}
		return array( 'kind' => 'place', 'text' => $s );
	}

	/** The same outside a ZIP country: a postal code with the town before or after it, a house number and a street with or without them, or a place. */
	private static function read_area_abroad( $s ) {
		list( $code, $rest ) = ZDZ_Postcode::at_start( $s );
		if ( '' === $code ) {
			list( $code, $rest ) = ZDZ_Postcode::at_end( $s );
		}
		$zip  = ZDZ_Postcode::show( $code );
		$rest = trim( $rest, ' ,' );
		if ( '' !== $zip && preg_match( '/^[\p{L} .\'-]*$/u', $rest ) ) {
			return array( 'kind' => 'zip', 'text' => $zip, 'zip' => $zip );
		}
		$unit = trim( (string) preg_replace( '/\s*(?:#|\b(?:apt|unit|flat|suite)\.?\s*)\s*[A-Za-z0-9-]+\s*(?=,|$)/iu', '', $rest ), ' ,' ); // a unit is not part of the street
		if ( preg_match( '/^(\d{1,6}[A-Za-z]?)\s+([\p{L}0-9 .\'-]+?)(?:\s*,\s*([\p{L} .\',-]+?))?$/u', $unit, $m ) && preg_match( '/\p{L}{2}/u', $m[2] ) ) {
			return array( 'kind' => 'address', 'text' => trim( $unit . ' ' . $zip ), 'number' => $m[1], 'street' => trim( $m[2] ), 'city' => trim( $m[3] ?? '' ), 'zip' => $zip );
		}
		return array( 'kind' => 'place', 'text' => $s );
	}

	/** A registry read as the signed-in person. A missing verb is null (the caller says which app is missing). */
	private static function ask( $verb, array $args ) {
		if ( ! class_exists( 'ZDZ_Capabilities' ) || ! ZDZ_Capabilities::get( $verb ) ) {
			return null;
		}
		$r = ZDZ_Capabilities::invoke( $verb, $args );
		return is_array( $r ) ? $r : array( 'success' => false, 'error' => 'bad_answer', 'message' => 'No answer.' );
	}

	/** A verb's answer that is not a success, as words for the page (a refusal is success true + denied). */
	private static function failed( $r ) {
		if ( ! is_array( $r ) ) {
			return 'No answer.';
		}
		if ( ! empty( $r['denied'] ) || empty( $r['success'] ) ) {
			return (string) ( $r['message'] ?? ( $r['error'] ?? 'Refused.' ) );
		}
		return '';
	}

	/** Miles between two points. */
	public static function miles( $a_lat, $a_lng, $b_lat, $b_lng ) {
		return ZRP_DB::dist_m( (float) $a_lat, (float) $a_lng, (float) $b_lat, (float) $b_lng ) / 1609.34;
	}

	/**
	 * A neighborhood's box from the ranker's row: its four bounds numbers (whichever order they come in: the two nearest
	 * the row's latitude are latitudes) padded by about 60 m, so the houses facing the patch's edge streets come too.
	 * Null when the row has no usable bounds.
	 */
	public static function envelope_of( array $row ) {
		$b = array_values( array_filter( (array) ( $row['bounds'] ?? array() ), 'is_numeric' ) );
		if ( 4 !== count( $b ) || empty( $row['lat'] ) || empty( $row['lon'] ) ) {
			return null;
		}
		$lat = (float) $row['lat'];
		usort( $b, function ( $x, $y ) use ( $lat ) { return abs( $x - $lat ) <=> abs( $y - $lat ); } );
		$lats = array( (float) $b[0], (float) $b[1] );
		$lngs = array( (float) $b[2], (float) $b[3] );
		$pad_y = 60 / 110540;
		$pad_x = 60 / ( 111320 * max( 0.01, cos( deg2rad( $lat ) ) ) );
		$e = array( 'xmin' => min( $lngs ) - $pad_x, 'ymin' => min( $lats ) - $pad_y, 'xmax' => max( $lngs ) + $pad_x, 'ymax' => max( $lats ) + $pad_y );
		if ( $e['xmax'] - $e['xmin'] > self::BOX_DEG || $e['ymax'] - $e['ymin'] > self::BOX_DEG || $e['xmax'] <= $e['xmin'] || $e['ymax'] <= $e['ymin'] ) {
			return null; // not a patch (about 330 x 280 m, so ~0.0045 deg padded): fall back to the row's streets
		}
		return array_map( function ( $v ) { return round( $v, 6 ); }, $e );
	}

	/* ------------------------------------------------------------------ POST plan */

	public static function rest_plan( WP_REST_Request $req ) {
		$uid   = get_current_user_id();
		$s     = zrp_get_settings();
		$area  = self::read_area( $req->get_param( 'area' ) );
		if ( '' === $area['text'] ) {
			return self::err( 'no_area', sprintf( /* translators: %s: what the business calls a postal code ("ZIP") */ __( 'Where? Give a %s, a neighborhood or town, or an address (a past job\'s, say).', 'zorderz' ), self::postcode() ) );
		}
		$date = self::clean_date( $req->get_param( 'date' ) );
		if ( null === $date ) {
			return self::err( 'bad_date', 'Pick a day from today to ' . self::MAX_AHEAD . ' days ahead.' );
		}
		$count = (int) ( $req->get_param( 'count' ) ?: 3 );
		$count = max( 1, min( self::MAX_COUNT, $count ) );
		$hours = is_numeric( $req->get_param( 'hours' ) ) ? (float) $req->get_param( 'hours' ) : 2.0;
		$hours = self::nearest_hours( $hours );
		$start = is_numeric( $req->get_param( 'start' ) ) ? (int) round( (float) $req->get_param( 'start' ) ) : 10;
		$start = max( self::START_MIN, min( self::START_MAX, $start ) );

		// an address (a past job's): found on the address map, so the ranker can rank its ZIP and the planner keep the nearest
		$point = null;
		$near  = $area['text'];
		if ( 'address' === $area['kind'] ) {
			$a = self::ask( self::VERB_AREA, array( 'streets' => array( $area['street'] ), 'zip' => $area['zip'], 'city' => $area['city'] ) );
			if ( null === $a ) {
				return self::err( 'no_doorhangers', sprintf( /* translators: %s: what the business calls a postal code ("ZIP") */ __( 'Finding an address needs Doorhangers on this site. Give the %s or the neighborhood instead.', 'zorderz' ), self::postcode() ), 503 );
			}
			if ( '' !== ( $why = self::failed( $a ) ) ) {
				return self::err( 'address', 'That address could not be found: ' . $why );
			}
			$hits = array();
			foreach ( (array) ( $a['houses'] ?? array() ) as $h ) {
				$num = isset( $h['number'] ) ? (string) $h['number'] : '';
				if ( '' !== $num && ltrim( $num, '0' ) === ltrim( $area['number'], '0' ) ) {
					$hits[] = $h;
				}
			}
			// the map may answer for another town's street of that name, or a near spelling; the house
			// found must be in the town and ZIP typed, and one street in two ZIPs is a question, not a guess
			$town = strtolower( trim( $area['city'] ) );
			$miss = array();
			$hits = array_values( array_filter( $hits, function ( $h ) use ( $area, $town, &$miss ) {
				$ok = ( '' === $area['zip'] || (string) ( $h['zip'] ?? '' ) === $area['zip'] ) && ( '' === $town || strtolower( (string) ( $h['city'] ?? '' ) ) === $town );
				if ( ! $ok ) { $miss[] = trim( ( $h['city'] ?? '' ) . ' ' . ( $h['zip'] ?? '' ) ); }
				return $ok;
			} ) );
			$zips = array_unique( array_map( function ( $h ) { return (string) ( $h['zip'] ?? '' ); }, $hits ) );
			if ( count( $zips ) > 1 ) {
				return self::err( 'address', 'There is a ' . $area['number'] . ' ' . $area['street'] . ' in ' . implode( ' and ', $zips ) . '. Add the ' . self::postcode() . '.' );
			}
			if ( $hits ) {
				$h     = $hits[0];
				$point = array( (float) $h['lat'], (float) $h['lng'], (string) ( $h['zip'] ?? '' ), trim( $h['number'] . ' ' . $h['street'] . ', ' . ( $h['city'] ?? '' ) . ' ' . ( $h['zip'] ?? '' ) ) );
			} elseif ( $miss ) {
				return self::err( 'address', 'The address map has ' . $area['number'] . ' ' . $area['street'] . ' in ' . implode( ', ', array_unique( $miss ) ) . ', not ' . trim( $area['city'] . ' ' . $area['zip'] ) . '. Check the town or ' . self::postcode() . '.' );
			}
			if ( ! $point && empty( $a['holder'] ) ) {
				return self::err( 'address', sprintf( /* translators: %s: what the business calls a postal code ("ZIP") */ __( 'Finding a house by its number needs Doorhangers on your account. Give the %s or the neighborhood instead.', 'zorderz' ), self::postcode() ), 403 );
			}
			if ( ! $point || '' === $point[2] ) {
				return self::err( 'address', 'The address map has no ' . $area['number'] . ' ' . $area['street'] . ( $area['city'] || $area['zip'] ? ' in ' . trim( $area['city'] . ' ' . $area['zip'] ) : '' ) . '. Check the number and street, or give the ' . self::postcode() . '.' );
			}
			$near = $point[2];
		}

		// what the routes are for (a product line, and what to count most), as weights for the ranker's own figures
		$product = ZRP_Hang_Rank::clean_product( $req->get_param( 'product' ) );
		$wishes  = ZRP_Hang_Rank::clean_wishes( $req->get_param( 'wishes' ) );
		$recipe  = array_merge( array(
			'near'     => $near,
			'how_many' => min( 20, 'address' === $area['kind'] ? 20 : $count * 2 + 2 ),
			'exclude'  => array( 'hung_within_days' => (int) $s['rehang_days'] ),
			'spread'   => true,
		), ZRP_Hang_Rank::recipe_part( $product, $wishes ) );
		$r = self::ask( self::rank_verb(), array( 'recipe' => $recipe, 'app' => ZRP_APP_ID ) );
		if ( null === $r ) {
			return self::err( 'no_ranker', __( 'Ranking neighborhoods needs the Charts app with its hub connected. You can still draw a route on the map.', 'zorderz' ), 503 );
		}
		if ( '' !== ( $why = self::failed( $r ) ) ) {
			$code = ! empty( $r['denied'] ) ? 'ranker_refused' : (string) ( $r['error'] ?? 'ranker' );
			return self::err( $code, 'clarify' === $code ? $why : 'The neighborhoods could not be ranked: ' . $why . ' You can still draw a route on the map.', 'clarify' === $code ? 400 : 502 );
		}
		$rows = array();
		foreach ( (array) ( $r['rows'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['lat'] ) || empty( $row['lon'] ) || ( empty( $row['streets'] ) && empty( $row['bounds'] ) ) ) {
				continue;
			}
			$row['envelope'] = self::envelope_of( $row );
			$row['mixed']    = ! empty( $recipe['ingredients'] );   // ranked by this plan's own mix: the page scores the neighborhood by that mix alone (assets/plan.js)
			if ( $point ) {
				$row['from_address_mi'] = round( self::miles( $point[0], $point[1], $row['lat'], $row['lon'] ), 2 );
			}
			$rows[] = $row;
		}
		if ( $point ) {
			usort( $rows, function ( $x, $y ) { return $x['from_address_mi'] <=> $y['from_address_mi']; } );
			$close = array_values( array_filter( $rows, function ( $x ) { return $x['from_address_mi'] <= self::ADDRESS_MI; } ) );
			$rows  = array_slice( count( $close ) >= $count ? $close : $rows, 0, $count * 2 + 2 );
		}
		if ( ! $rows ) {
			$left = $r['notes'] ?? array();
			return self::err( 'no_rows', 'The ranker found no neighborhoods to hang near ' . $area['text'] . ' (streets hung in the last ' . (int) $s['rehang_days'] . ' days are left out).' . ( $left ? ' ' . implode( ' ', array_slice( (array) $left, 0, 2 ) ) : '' ), 404 );
		}

		// the forecast: one call per ~2 km square, at most MAX_WX; rows further apart share the nearest square's answer
		$cells = array();
		foreach ( $rows as $i => $row ) {
			$c = ZRP_Weather::cell( $row['lat'], $row['lon'] );
			if ( ! isset( $cells[ $c ] ) && count( $cells ) < self::MAX_WX ) {
				$cells[ $c ] = ZRP_Weather::for_walk( $row['lat'], $row['lon'], $date, $start, $hours );
			}
			if ( ! isset( $cells[ $c ] ) ) {
				$best = null;
				foreach ( array_keys( $cells ) as $k ) {
					list( $la, $ln ) = array_map( 'floatval', explode( ',', $k ) );
					$d = self::miles( $la, $ln, $row['lat'], $row['lon'] );
					if ( null === $best || $d < $best[0] ) { $best = array( $d, $k ); }
				}
				$c = $best[1];
			}
			$rows[ $i ]['wx'] = $c;
		}
		return rest_ensure_response( array(
			'ok'          => true,
			'request'     => array( 'area' => $area['text'], 'kind' => $area['kind'], 'date' => $date, 'count' => $count, 'hours' => $hours, 'start' => $start, 'product' => $product, 'wishes' => $wishes,
				'window' => ZRP_Weather::window( $start, $hours ), 'point' => $point ? array( $point[0], $point[1] ) : null, 'place' => $point ? $point[3] : '' ),
			'rows'        => $rows,
			'forecasts'   => $cells,
			'forecast'    => $cells[ $rows[0]['wx'] ],
			'ingredients' => $r['ingredients'] ?? array(),
			'notes'       => array_values( (array) ( $r['notes'] ?? array() ) ),
			'read_as'     => array_values( (array) ( $r['read_as'] ?? array() ) ),
			'ranked'      => self::ranked( $r, $product, $wishes ),
			'data_as_of'  => (string) ( $r['data_as_of'] ?? '' ),
			'rehang_days' => (int) $s['rehang_days'],
			'per_hour'    => (int) round( self::per_hour() ),
			'limits'      => ZRP_Weather::limits(),
		) );
	}

	/**
	 * What the routes were ranked for, in the planner's words, then the ranker's own notes on the mix (a figure with no data here,
	 * a product line it does not know), each once.
	 */
	private static function ranked( array $r, $product, array $wishes ) {
		$recipe = is_array( $r['recipe'] ?? null ) ? $r['recipe'] : array();
		$notes  = array_filter( array_map( function ( $n ) { return is_scalar( $n ) ? mb_substr( trim( (string) $n ), 0, 200 ) : ''; }, (array) ( $r['notes'] ?? array() ) ), 'strlen' );
		return array_values( array_unique( array_merge( ZRP_Hang_Rank::ranked_words( $product, $wishes, is_array( $recipe['ingredients'] ?? null ) ? $recipe['ingredients'] : array() ), array_slice( array_values( $notes ), 0, 4 ) ) ) );
	}

	/* ------------------------------------------------------------------ POST plan/near */

	/** A house's postal code, whole, or ''. */
	private static function zip_of( $h ) {
		return is_array( $h ) ? ZDZ_Postcode::show( ZDZ_Postcode::code( $h['zip'] ?? '' ) ) : '';
	}

	/** The houses in a box round a grid point, as the person; the street facts are not wanted. */
	private static function round_point( $lat, $lng, $dy, $dx ) {
		return self::ask( self::VERB_AREA, array( 'facts' => false, 'envelope' => array( 'xmin' => round( $lng - $dx, 4 ), 'ymin' => round( $lat - $dy, 4 ), 'xmax' => round( $lng + $dx, 4 ), 'ymax' => round( $lat + $dy, 4 ) ) ) );
	}

	/**
	 * POST plan/near { lat, lng }: the ZIP code the phone is in, for a door-hanger sentence that named no place ("two door-hanger
	 * routes today"). The houses round the point are read through Doorhangers' own verb, and the ZIP most of the nearest ones
	 * carry is the answer. The box passed on is round a grid point, never the phone's own point: it goes on to the address map's
	 * server. The nearest houses are measured from the phone's point here, in this request only: it is not stored, logged,
	 * passed on or returned.
	 */
	public static function rest_near( WP_REST_Request $req ) {
		$lat = $req->get_param( 'lat' );
		$lng = $req->get_param( 'lng' );
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || ! is_finite( (float) $lat ) || ! is_finite( (float) $lng ) || abs( (float) $lat ) > 90 || abs( (float) $lng ) > 180 || ( 0.0 === (float) $lat && 0.0 === (float) $lng ) ) {
			return self::err( 'no_point', __( 'Your phone did not say where it is.', 'zorderz' ) );
		}
		$lat  = (float) $lat;
		$lng  = (float) $lng;
		$clat = round( $lat / self::NEAR_SNAP ) * self::NEAR_SNAP;
		$clng = round( $lng / self::NEAR_SNAP ) * self::NEAR_SNAP;
		foreach ( self::NEAR_STEPS as $d ) {
			$a = self::round_point( $clat, $clng, $d, $d * 1.2 );
			if ( null === $a ) {
				return self::err( 'no_doorhangers', sprintf( /* translators: %s: what the business calls a postal code ("ZIP") */ __( 'Finding your %s needs Doorhangers on this site.', 'zorderz' ), self::postcode() ), 503 );
			}
			if ( '' !== ( $why = self::failed( $a ) ) ) {
				/* translators: 1: what the business calls a postal code ("ZIP"), 2: why, in the address map's words */
				return self::err( 'near', sprintf( __( 'Your %1$s could not be found (%2$s).', 'zorderz' ), self::postcode(), rtrim( $why, '.' ) ) );
			}
			if ( ! empty( $a['truncated'] ) && self::NEAR_STEPS[0] === $d ) {
				// a dense town: the answer was cut short, so a smaller box round the same grid point, if it has a house with a ZIP
				$b = self::round_point( $clat, $clng, 0.0035, 0.0042 );
				if ( is_array( $b ) && '' === self::failed( $b ) && array_filter( (array) ( $b['houses'] ?? array() ), array( __CLASS__, 'zip_of' ) ) ) {
					$a = $b;
				}
			}
			$near = array();
			foreach ( (array) ( $a['houses'] ?? array() ) as $h ) {
				$z = self::zip_of( $h );
				if ( '' !== $z && isset( $h['lat'], $h['lng'] ) && is_numeric( $h['lat'] ) && is_numeric( $h['lng'] ) ) {
					$near[] = array( self::miles( $lat, $lng, (float) $h['lat'], (float) $h['lng'] ), $z );
				}
			}
			if ( ! $near ) {
				continue;
			}
			usort( $near, function ( $x, $y ) { return $x[0] <=> $y[0]; } );
			$votes = array();
			foreach ( array_slice( $near, 0, 25 ) as $i => $h ) {
				$votes[ $h[1] ] = ( $votes[ $h[1] ] ?? 0 ) + 1.0 / ( 1 + $i );   // the nearest count most
			}
			arsort( $votes );
			return rest_ensure_response( array( 'ok' => true, 'zip' => (string) array_key_first( $votes ) ) );
		}
		return self::err( 'no_houses', __( 'The address map has no houses near where your phone is.', 'zorderz' ) );
	}

	/* ------------------------------------------------------------------ POST plan/area */

	/** A box as given, bounded (ZDH_Geo's own cap is about 5 x 5.5 km); null when it is not one. */
	private static function clean_box( $e ) {
		if ( ! is_array( $e ) || ! isset( $e['xmin'], $e['ymin'], $e['xmax'], $e['ymax'] ) ) {
			return null;
		}
		foreach ( array( 'xmin', 'ymin', 'xmax', 'ymax' ) as $k ) {
			if ( ! is_numeric( $e[ $k ] ) ) { return null; }
		}
		$b = array( 'xmin' => (float) $e['xmin'], 'ymin' => (float) $e['ymin'], 'xmax' => (float) $e['xmax'], 'ymax' => (float) $e['ymax'] );
		if ( $b['xmax'] <= $b['xmin'] || $b['ymax'] <= $b['ymin'] || abs( $b['ymin'] ) > 90 || abs( $b['ymax'] ) > 90 || abs( $b['xmin'] ) > 180 || abs( $b['xmax'] ) > 180 ) {
			return null;
		}
		if ( $b['xmax'] - $b['xmin'] > self::DRAW_DEG || $b['ymax'] - $b['ymin'] > self::DRAW_DEG ) {
			return false; // too big: a neighborhood or a drawing, never a town
		}
		return $b;
	}

	/**
	 * The private roads among these segments, each once: "<street key>|<ZIP>" => { street_key, zip }. A road is private by its kind.
	 * The ZIP is the houses' on that road, else the one asked for; a private entrance road with no houses, asked for by map box,
	 * is under any ZIP ("<key>|"), and the page finds it there.
	 */
	private static function private_roads( array $segments, array $houses, $zip ) {
		$zip_of = array();
		foreach ( $houses as $h ) {
			if ( isset( $h['seg'] ) && '' !== (string) ( $h['zip'] ?? '' ) ) {
				$zip_of[ (string) $h['seg'] ] = (string) $h['zip'];
			}
		}
		$out = array();
		foreach ( $segments as $sg ) {
			if ( 'private' === (string) ( $sg['kind'] ?? '' ) && '' !== (string) ( $sg['key'] ?? '' ) ) {
				$z = $zip_of[ (string) ( $sg['id'] ?? '' ) ] ?? (string) $zip;
				$out[ (string) $sg['key'] . '|' . $z ] = array( 'street_key' => (string) $sg['key'], 'zip' => $z );
			}
		}
		return $out;
	}

	/**
	 * What the page may say at a private road's gate: "<street key>|<ZIP>" => { on_file, from, old, customers? }. Is a gate code on
	 * file and since when, never a code (ZRP_Gates), and how many customers live there (customers_inside). When the codes on file
	 * could not be read there is nothing here, and the page says "Gate not known".
	 */
	private static function gates_of( array $segments, array $houses, $zip ) {
		$roads = self::private_roads( $segments, $houses, $zip );
		$gates = $roads ? (array) ZRP_Gates::known( array_values( $roads ) ) : array();
		if ( $gates ) {
			foreach ( self::customers_inside( array_values( $roads ) ) as $k => $n ) {
				if ( isset( $gates[ $k ] ) ) {
					$gates[ $k ]['customers'] = $n;
				}
			}
		}
		return $gates;
	}

	/**
	 * How many customers live on each of these private streets, from Charts and as the person asking: "<street key>|<ZIP>" => 'few'
	 * (1 to 4), a number from 5, or 0. At most 60 streets, two asks of 30. A street with no ZIP is not asked: its sum over all
	 * ZIPs, less the ZIPs one by one, would give away a count under 5. Nothing when Charts is not here, refuses or does not
	 * answer; the card then says nothing about customers.
	 */
	public static function customers_inside( array $streets ) {
		$out     = array();
		$streets = array_values( array_filter( $streets, function ( $s ) { return is_array( $s ) && ZDZ_Postcode::is_key( ZDZ_Postcode::squeeze( $s['zip'] ?? '' ) ); } ) );
		foreach ( array_chunk( array_slice( $streets, 0, 60 ), 30 ) as $chunk ) {
			$r = self::ask( self::VERB_GATED, array( 'streets' => array_values( $chunk ) ) );
			if ( null === $r || '' !== self::failed( $r ) || empty( $r['ready'] ) ) {
				break;   // not known: nothing is said, and a hub that is asleep is not asked twice
			}
			foreach ( (array) ( $r['streets'] ?? array() ) as $x ) {
				$n = is_array( $x ) ? ( $x['customers'] ?? null ) : null;
				if ( 'few' === $n || ( is_int( $n ) && ( 0 === $n || $n >= 5 ) ) ) {
					$out[ (string) ( $x['street_key'] ?? '' ) . '|' . (string) ( $x['zip'] ?? '' ) ] = $n;
				}
			}
		}
		return $out;
	}

	public static function rest_area( WP_REST_Request $req ) {
		$s   = zrp_get_settings();
		$box = self::clean_box( $req->get_param( 'envelope' ) );
		if ( false === $box ) {
			return self::err( 'too_big', 'That area is too large. Zoom in, or draw a smaller route.' );
		}
		$streets = array();
		foreach ( array_slice( (array) $req->get_param( 'streets' ), 0, self::MAX_STREETS + 1 ) as $st ) {
			if ( is_scalar( $st ) && '' !== trim( (string) $st ) ) {
				$streets[] = mb_substr( trim( sanitize_text_field( (string) $st ) ), 0, 80 );
			}
		}
		$streets = array_slice( array_values( array_unique( $streets ) ), 0, self::MAX_STREETS );
		$zip     = ZDZ_Postcode::kept( $req->get_param( 'zip' ) );
		if ( ! $box && ! $streets ) {
			return self::err( 'no_area', 'Which area? A box or the streets.' );
		}
		$args = $box ? array( 'envelope' => $box ) : array( 'streets' => $streets, 'zip' => $zip );
		$a    = self::ask( self::VERB_AREA, $args );
		if ( null === $a ) {
			return self::err( 'no_doorhangers', 'Planning walks needs Doorhangers on this site (it reads the address map\'s houses and streets).', 503 );
		}
		if ( '' !== ( $why = self::failed( $a ) ) ) {
			return self::err( (string) ( $a['reason'] ?? ( $a['error'] ?? 'map' ) ), $why, ! empty( $a['denied'] ) ? 403 : 502 );
		}
		$houses = (array) ( $a['houses'] ?? array() );

		// the survey's confirmed tags on these streets (this app's own verb, as anyone else reads it)
		$tag_args = array();
		if ( $box ) {
			$tag_args['envelope'] = $box;
		} else {
			$tag_args['streets'] = array_map( function ( $st ) use ( $zip ) { return array( 'street' => $st, 'zip' => $zip ); }, $streets );
		}
		$tags   = array();
		$t_note = '';
		$t      = self::ask( self::VERB_TAGS, $tag_args );
		if ( null === $t || '' !== self::failed( $t ) ) {
			$t_note = 'The survey\'s notes could not be read just now' . ( $t ? ' (' . self::failed( $t ) . ')' : '' ) . ': routes are scored without them.';
			$tags   = null;
		} else {
			foreach ( (array) ( $t['streets'] ?? array() ) as $st ) {
				$k = (string) $st['street_key'] . '|' . (string) $st['zip'];
				$tags[ $k ] = array( 'street' => (string) $st['street'], 'tags' => array(), 'likely' => array() );
				foreach ( (array) ( $st['tags'] ?? array() ) as $slug => $info ) {
					$tags[ $k ]['tags'][ $slug ] = array( 'level' => (string) $info['level'], 'notes' => (int) $info['notes'], 'product' => (string) $info['product'], 'label' => (string) $info['label'] );
				}
				foreach ( (array) ( $st['likely'] ?? array() ) as $slug => $info ) {
					$tags[ $k ]['likely'][ $slug ] = array( 'product' => (string) $info['product'], 'label' => (string) $info['label'] );
				}
			}
		}

		// a hard-to-see feature seen nearby (the verb's "likely" areas) speaks for streets with no notes yet
		if ( is_array( $tags ) && ! empty( $t['areas'] ) ) {
			$mid = array();
			foreach ( $houses as $h ) {
				$k = (string) $h['street_key'] . '|' . (string) $h['zip'];
				$mid[ $k ] = $mid[ $k ] ?? array( 0.0, 0.0, 0, (string) $h['street'] );
				$mid[ $k ][0] += (float) $h['lat']; $mid[ $k ][1] += (float) $h['lng']; $mid[ $k ][2]++;
			}
			foreach ( $mid as $k => $m ) {
				foreach ( (array) $t['areas'] as $ar ) {
					if ( empty( $ar['center'] ) || '' === (string) ( $ar['product'] ?? '' ) ) { continue; }
					// a hard-to-see feature seen, or a claim a second street corroborated; one street's word
					// for "the whole neighborhood" counts for that street only, until another street says it too
					if ( 'likely' !== ( $ar['kind'] ?? '' ) && empty( $ar['corroborated'] ) ) { continue; }
					if ( isset( $tags[ $k ]['tags'][ $ar['tag'] ] ) || isset( $tags[ $k ]['likely'][ $ar['tag'] ] ) ) { continue; }
					if ( ZRP_DB::dist_m( $m[0] / $m[2], $m[1] / $m[2], (float) $ar['center'][0], (float) $ar['center'][1] ) <= (float) $ar['radius_m'] ) {
						$tags[ $k ] = $tags[ $k ] ?? array( 'street' => $m[3], 'tags' => array(), 'likely' => array() );
						$tags[ $k ]['likely'][ $ar['tag'] ] = array( 'product' => (string) $ar['product'], 'label' => (string) $ar['label'] );
					}
				}
			}
		}

		// what was hung (or is planned) within the re-hang window, on these streets: those houses are left out
		$hung   = array();
		$h_note = '';
		$keys   = array();
		foreach ( $houses as $h ) { $keys[ (string) $h['street_key'] ] = true; }
		$hs = self::ask( self::VERB_HUNG, array( 'days' => (int) $s['rehang_days'] ) );
		if ( null === $hs ) {
			$h_note = 'Doorhangers did not say what was hung lately; the ranker already left out neighborhoods hung in the last ' . (int) $s['rehang_days'] . ' days.';
		} elseif ( '' !== self::failed( $hs ) ) {
			$h_note = 'What was hung lately could not be read (' . self::failed( $hs ) . '); the ranker already left out neighborhoods hung in the last ' . (int) $s['rehang_days'] . ' days.';
		} else {
			foreach ( (array) ( $hs['rows'] ?? array() ) as $row ) {
				// by the street alone, within this neighborhood's box -- Doorhangers saves every street of a
				// route under the route's one ZIP (a route across a ZIP line), and older routes under none
				$k = zrp_street_key( (string) $row['street'] );
				if ( ! isset( $keys[ $k ] ) ) {
					continue;
				}
				$hung[] = array( 'key' => $k, 'street' => (string) $row['street'], 'date' => (string) $row['date'], 'status' => (string) $row['status'],
					'low' => isset( $row['low'] ) ? $row['low'] : null, 'high' => isset( $row['high'] ) ? $row['high'] : null );
			}
		}
		return rest_ensure_response( array(
			'ok'        => true,
			'holder'    => ! empty( $a['holder'] ),
			'houses'    => $houses,
			'segments'  => (array) ( $a['segments'] ?? array() ),
			'gates'     => (object) self::gates_of( (array) ( $a['segments'] ?? array() ), $houses, $zip ),
			'streets'   => (array) ( $a['streets'] ?? array() ),
			'counts'    => (array) ( $a['counts'] ?? array() ),
			'truncated' => ! empty( $a['truncated'] ),
			'tags'      => $tags,
			'hung'      => $hung,
			'notes'     => array_values( array_filter( array( $t_note, $h_note, ! empty( $a['truncated'] ) ? 'The address map answered with its first ' . count( $houses ) . ' houses only here: plan a smaller area, or draw.' : '' ) ) ),
		) );
	}

	/* ------------------------------------------------------------------ POST plan/send, plan/create */

	public static function rest_send( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! function_exists( 'zdh_user_can_use' ) || ! has_filter( 'zdh_plan_preview' ) ) {
			return self::err( 'no_doorhangers', 'Sending a route needs Doorhangers on this site.', 503 );
		}
		if ( ! zdh_user_can_use( $uid ) ) {
			return self::err( 'no_access', 'Doorhangers is not on your account, so the route cannot be sent. Ask an administrator.', 403 );
		}
		$walks = $req->get_param( 'walks' );
		if ( ! is_array( $walks ) || ! $walks || count( $walks ) > self::MAX_WALKS ) {
			return self::err( 'bad_walks', 'Pick a route first.' );
		}
		$n = 0;
		foreach ( $walks as $w ) {
			if ( ! is_array( $w ) ) {
				return self::err( 'bad_walks', 'The route could not be read. Plan it again.' );
			}
			$n += count( $w );
		}
		if ( $n < 1 ) {
			return self::err( 'bad_walks', 'That route has no houses.' );
		}
		if ( $n > self::MAX_HOUSES ) {
			return self::err( 'too_many', 'That is ' . $n . ' houses, more than one route (' . self::MAX_HOUSES . ' at most). Take some blocks out.' );
		}
		$streets = array();
		foreach ( (array) $req->get_param( 'streets' ) as $st ) {
			if ( is_scalar( $st ) && '' !== trim( (string) $st ) ) {
				$streets[ strtolower( trim( (string) $st ) ) ] = mb_substr( trim( sanitize_text_field( (string) $st ) ), 0, 80 );
			}
		}
		if ( count( $streets ) > self::MAX_STREETS ) {
			return self::err( 'too_many_streets', 'That route is on ' . count( $streets ) . ' streets, more than one route (' . self::MAX_STREETS . ' at most). Take some blocks out.' );
		}
		$date  = self::clean_date( $req->get_param( 'date' ) );
		if ( null === $date && '' !== trim( (string) $req->get_param( 'date' ) ) ) {
			// a page left open until its day went by: said, never a route made with no day on it
			/* translators: %d: how many days ahead a plan may be */
			return self::err( 'bad_date', sprintf( __( 'The day this route was planned for cannot be used any more (it has gone by, or is more than %d days ahead). Plan it again.', 'zorderz' ), self::MAX_AHEAD ) );
		}
		$hours = (string) $req->get_param( 'hours' );
		$args  = array(
			'source'  => 'routeplanner',
			'walks'   => array_values( $walks ),
			'streets' => array_values( $streets ),
			'zip'     => ZDZ_Postcode::kept( $req->get_param( 'zip' ) ),
			'city'    => mb_substr( sanitize_text_field( (string) $req->get_param( 'city' ) ), 0, 60 ),
			'for'     => mb_substr( sanitize_text_field( (string) $req->get_param( 'for' ) ), 0, 60 ),
			'due_by'  => $date ?: '',
			'hours'   => preg_match( '/^\d{1,2}-\d{1,2}$/', $hours ) ? $hours : '',
			'notes'   => mb_substr( sanitize_textarea_field( (string) $req->get_param( 'notes' ) ), 0, 500 ),
		);
		// each walk's parking corner, length and private flag, and the road segments its loops walk: for drawing only, cleaned and
		// checked against the map by Doorhangers
		$meta = $req->get_param( 'walk_meta' );
		if ( is_array( $meta ) ) {
			$args['walk_meta'] = array_slice( array_values( $meta ), 0, self::MAX_WALKS );
		}
		$segs = $req->get_param( 'walk_segs' );
		if ( is_array( $segs ) ) {
			$args['walk_segs'] = array_slice( array_values( array_filter( $segs, 'is_numeric' ) ), 0, 400 );
		}
		$p = apply_filters( 'zdh_plan_preview', null, $uid, $args );
		if ( ! is_array( $p ) ) {
			return self::err( 'no_doorhangers', 'Doorhangers did not answer.', 502 );
		}
		if ( empty( $p['ok'] ) ) {
			return self::err( (string) ( $p['reason'] ?? 'refused' ), (string) ( $p['message'] ?? 'Doorhangers refused the route.' ), 400 );
		}
		// what the press will log, kept with Doorhangers' token for its 10 minutes
		$kind = (string) $req->get_param( 'kind' );
		set_transient( 'zrp_send_' . md5( (string) $p['token'] ), array(
			'uid'     => $uid,
			'kind'    => in_array( $kind, array( 'planned', 'edited', 'drawn' ), true ) ? $kind : 'planned',
			'score'   => is_numeric( $req->get_param( 'score' ) ) ? max( 0, min( 100, (int) $req->get_param( 'score' ) ) ) : null,
			'weather' => in_array( (string) $req->get_param( 'weather' ), array( 'ok', 'flagged', 'none', 'error' ), true ) ? (string) $req->get_param( 'weather' ) : '',
			'area'    => mb_substr( sanitize_text_field( (string) $req->get_param( 'area' ) ), 0, 80 ),
			'walks'   => count( $walks ),
			'date'    => $date,
			'zip'     => $args['zip'],
		), self::CHECK_SECS );
		return rest_ensure_response( $p );
	}

	public static function rest_create( WP_REST_Request $req ) {
		global $wpdb;
		$uid   = get_current_user_id();
		$token = (string) $req->get_param( 'token' );
		if ( ! has_filter( 'zdh_plan_create' ) ) {
			return self::err( 'no_doorhangers', 'Sending a route needs Doorhangers on this site.', 503 );
		}
		$meta = get_transient( 'zrp_send_' . md5( $token ) );
		$r    = apply_filters( 'zdh_plan_create', null, $uid, $token );
		if ( ! is_array( $r ) ) {
			return self::err( 'no_doorhangers', 'Doorhangers did not answer.', 502 );
		}
		if ( empty( $r['success'] ) ) {
			return self::err( (string) ( $r['reason'] ?? 'refused' ), (string) ( $r['message'] ?? 'Doorhangers refused the route.' ), 400 );
		}
		delete_transient( 'zrp_send_' . md5( $token ) );
		$meta = is_array( $meta ) && (int) ( $meta['uid'] ?? 0 ) === $uid ? $meta : array();
		// who pressed -- the press is this request's person, never a field
		$wpdb->insert( self::t_sends(), array(
			'user_id'      => $uid,
			'created_at'   => ZRP_DB::now(),
			'drop_id'      => (int) $r['id'],
			'assigned_uid' => (int) ( $r['for']['id'] ?? 0 ),
			'houses'       => (int) ( $r['houses'] ?? 0 ),
			'walks'        => (int) ( $meta['walks'] ?? 1 ),
			'streets'      => mb_substr( (string) ( $r['name'] ?? '' ), 0, 255 ),
			'zip'          => (string) ( $meta['zip'] ?? '' ),
			'plan_date'    => ! empty( $r['due_by'] ) ? (string) $r['due_by'] : null,
			'hours'        => (string) ( $r['hours'] ?? '' ),
			'kind'         => (string) ( $meta['kind'] ?? 'planned' ),
			'score'        => $meta['score'] ?? null,
			'weather'      => (string) ( $meta['weather'] ?? '' ),
			'area'         => (string) ( $meta['area'] ?? '' ),
		) );
		$r['logged'] = (int) $wpdb->insert_id;
		return rest_ensure_response( $r );
	}

	public static function rest_sends( WP_REST_Request $req ) {
		global $wpdb;
		$uid = get_current_user_id();
		$sql = 'SELECT * FROM ' . self::t_sends() . ( zrp_user_is_admin( $uid ) ? '' : $wpdb->prepare( ' WHERE user_id = %d', $uid ) ) . ' ORDER BY id DESC LIMIT 20';
		$out = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is fixed SQL on self::t_sends() plus a prepare()d user_id clause
			$u = get_userdata( (int) $r['user_id'] );
			$a = (int) $r['assigned_uid'] ? get_userdata( (int) $r['assigned_uid'] ) : null;
			$out[] = array( 'id' => (int) $r['id'], 'at' => (string) $r['created_at'], 'by' => $u ? (string) $u->display_name : '', 'by_id' => (int) $r['user_id'], 'for' => $a ? (string) $a->display_name : '',
				'drop_id' => (int) $r['drop_id'], 'houses' => (int) $r['houses'], 'name' => (string) $r['streets'], 'date' => (string) ( $r['plan_date'] ?? '' ),
				'hours' => (string) $r['hours'], 'kind' => (string) $r['kind'], 'weather' => (string) $r['weather'] );
		}
		return rest_ensure_response( array( 'sends' => $out, 'planned' => self::planned_there( $uid ) ) );
	}

	/**
	 * The routes planned in Doorhangers itself (its Plan tab, the chat) and not walked yet, read through its own verb as this
	 * person: theirs, or everyone's for the admin tier. Streets, houses, the day and who it is for, never a house. Null when
	 * Doorhangers does not answer.
	 */
	public static function planned_there( $uid ) {
		if ( ! function_exists( 'zdh_user_can_use' ) || ! zdh_user_can_use( $uid ) ) {
			return null;
		}
		$r = self::ask( self::VERB_ROUTES, array( 'scope' => zrp_user_is_admin( $uid ) ? 'all' : 'mine' ) );
		if ( null === $r || '' !== self::failed( $r ) ) {
			return null;
		}
		$out = array();
		foreach ( (array) ( $r['routes'] ?? array() ) as $rt ) {
			if ( ! is_array( $rt ) || 'routeplanner' === (string) ( $rt['source'] ?? '' ) || 'planned' !== (string) ( $rt['status'] ?? '' ) ) {
				continue;   // the Route Planner's own sends are listed above; a route under way is in Doorhangers already
			}
			$out[] = array(
				'drop_id' => (int) ( $rt['id'] ?? 0 ),
				'name'    => (string) ( ( $rt['name'] ?? '' ) ?: ( $rt['streets'] ?? '' ) ),
				'houses'  => (int) ( $rt['houses'] ?? 0 ),
				'date'    => (string) ( ( $rt['due_by'] ?? '' ) ?: ( $rt['planned_for'] ?? '' ) ),
				'hours'   => (string) ( $rt['hours_text'] ?? '' ),
				'for'     => (string) ( $rt['assigned_name'] ?? '' ),
				'est_min' => (int) ( $rt['est_min'] ?? 0 ),
			);
			if ( count( $out ) >= 10 ) {
				break;
			}
		}
		return $out;
	}
}
