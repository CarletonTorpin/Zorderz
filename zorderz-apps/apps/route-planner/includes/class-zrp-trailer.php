<?php
/**
 * ZRP_Trailer -- "Park the trailer": three spots on a map, each with the reasons that fit what was asked.
 *
 *   POST trailer/ask    a sentence, a chip, or the big button (last time's settings) -> what was read, and up to three areas:
 *                       the focus zones first, then the neighbourhoods the ranker puts first (ZRP_Plan::rank_verb()), each a
 *                       box about 2.4 km across. A sentence about another job is handed to the part of the app that does it.
 *   POST trailer/area   one area (the page asks for all of them at once): the roads and home counts (doorhangers.area_roads),
 *                       the schools (ZRP_Schools), the spot finder (ZRP_Spots), the survey's confirmed tags and where door
 *                       hangers went lately. The map's part is kept 12 hours per box.
 *   POST trailer/pick   the spots, out of every area: each place's rule (ZRP_Rules), the spot placed clear of the corners, the
 *                       day chosen, the score, apart from each other, and two spares for "Not this one".
 *
 * THE DAY is the first of the next seven that keeps gusts under the limit for the whole stay, fits the place's rule, and, when
 * schools were asked for, is a school day (Doorhangers' own list of school days: one list for both apps).
 *
 * THE REASONS are written here, by code, from the facts, in a fixed order; no model writes them and each says where it comes
 * from. A rule is never said to be the law: a card says what a place's rules were read to say, by whom and on what day. A place
 * whose rules are not clear, or were not read, is shown and never offered.
 *
 * Nothing is written but the readings of the rules and each person's last settings. What a card stood for is kept half an hour
 * for the person who asked (zrp_tr_<id>_cards), so booking a spot takes only the card's id from the page.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Trailer {

	const VERB_ROADS = 'doorhangers.area_roads';
	const VERB_TAGS  = 'routeplanner.street_tags';
	const VERB_HUNG  = 'doorhangers.hung_streets';

	const AREAS      = 3;
	const HALF_LAT   = 0.011;     // an area, north to south: about 2.4 km
	const HALF_M     = 1165;      // and half of it east to west, in metres (half_lng())
	const MAX_DEG    = 0.0129;    // half the widest box doorhangers.area_roads answers
	const AREA_GAP_M = 1600;      // two of the ranker's neighbourhoods closer than this share one area
	const PAD_M      = 800;       // schools are asked for this far beyond an area: one just outside it can be near a spot
	const HUNG_DAYS  = 60;
	const ASK_S      = 1800;
	const BOX_S      = 43200;
	const DAYS       = 7;
	const SHOWN      = 3;
	const SPARES     = 2;
	const META_LAST  = 'zrp_trailer_last';
	const KINDS      = array( 'schools', 'entrances' );
	const WEIGHTS    = array( 'homes' => 35, 'schools' => 25, 'fit' => 15, 'survey' => 10, 'fresh' => 10, 'weather' => 5 );

	const START_H     = 9;     // when a trailer is dropped off
	const SCHOOL_FROM = 450;   // 7:30, in minutes: when the first drop-off at a school starts, until Doorhangers' settings say

	public static function boot() {
		add_action( 'zrp_rest_routes', array( __CLASS__, 'routes' ) );
		add_filter( 'zrp_boot', array( __CLASS__, 'filter_boot' ), 10, 2 );
		add_filter( 'zrp_script_deps', array( __CLASS__, 'scripts' ), 10, 2 );
		add_filter( 'zrp_default_settings', array( __CLASS__, 'default_settings' ) );
		add_filter( 'zrp_clean_settings', array( __CLASS__, 'clean_settings' ) );
	}

	public static function routes( $may ) {
		foreach ( array( 'ask', 'area', 'pick' ) as $r ) {
			register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/trailer/' . $r, array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_' . $r ), 'permission_callback' => $may ) );
		}
	}

	private static function err( $code, $msg, $status = 400 ) {
		return new WP_Error( $code, $msg, array( 'status' => $status ) );
	}

	/** A read of another app as the signed-in person; a verb that is not there is null. */
	private static function ask( $verb, array $args ) {
		if ( ! class_exists( 'ZDZ_Capabilities' ) || ! ZDZ_Capabilities::get( $verb ) ) {
			return null;
		}
		$r = ZDZ_Capabilities::invoke( $verb, $args );
		return is_array( $r ) ? $r : array( 'success' => false, 'error' => 'bad_answer', 'message' => __( 'No answer.', 'zorderz' ) );
	}

	/** Why an answer is no answer, in words; '' when it is one. A refusal says success and denied. */
	private static function failed( $r ) {
		if ( ! is_array( $r ) ) {
			return __( 'No answer.', 'zorderz' );
		}
		return ! empty( $r['denied'] ) || empty( $r['success'] ) ? (string) ( $r['message'] ?? ( $r['error'] ?? __( 'Refused.', 'zorderz' ) ) ) : '';
	}

	/** A whole number the way the business writes it: "1,200". */
	private static function count( $n ) {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'number' ) ? (string) ZDZ_Business_Profile::number( (int) $n, 0 ) : number_format( (int) $n );
	}

	/** One text the page sent; '' for anything that is not text. */
	private static function text( WP_REST_Request $req, $key ) {
		$v = $req->get_param( $key );
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/* ------------------------------------------------------------------ settings */

	/** What this part keeps in zrp_settings: starting values a business sets its own over, and the two switches, off. */
	public static function default_settings( $d ) {
		return array_merge( is_array( $d ) ? $d : array(), array(
			'trailer_gust_mph'      => 20,    // no trailer out on a day with gusts over this
			'trailer_evening'       => 20,    // where it may not stay the night it is back by this hour
			'trailer_spread_m'      => 500,   // the spots of one search stand at least this far apart
			'trailer_weight_lb'     => 0,     // what it weighs with its sign, for rules that go by weight; 0: not said
			'trailer_read_rules'    => 0,     // the Ai may read places' rules
			'trailer_read_ahead'    => 0,     // and reads every place on the list ahead of time
			'trailer_rules_cap_usd' => 1.0,   // one reading may cost at most this
			'trailer_reread_days'   => 180,   // a reading is made again after this many days
			'rules_region_words'    => '',    // what the state's or the country's own law calls these things
			'rules_default_place'   => '',    // whose rules hold where the road map does not say: a place's code, or nobody's
		) );
	}

	/** The same settings, held to their limits. Pure. */
	public static function clean_settings( $s ) {
		$s   = is_array( $s ) ? $s : array();
		$d   = self::default_settings( array() );
		$num = function ( $k, $lo, $hi ) use ( &$s, $d ) { return max( $lo, min( $hi, is_numeric( $s[ $k ] ?? null ) ? $s[ $k ] + 0 : $d[ $k ] ) ); };
		$gust                       = round( (float) $num( 'trailer_gust_mph', 1, 100 ), 1 );
		$s['trailer_gust_mph']      = (float) (int) $gust === $gust ? (int) $gust : $gust;   // a figure typed in km/h may be no whole number of mph
		$s['trailer_evening']       = (int) $num( 'trailer_evening', 12, 23 );
		$s['trailer_spread_m']      = (int) $num( 'trailer_spread_m', 200, 5000 );
		$s['trailer_weight_lb']     = (int) round( $num( 'trailer_weight_lb', 0, 20000 ) );
		$s['trailer_rules_cap_usd'] = round( (float) $num( 'trailer_rules_cap_usd', 0.1, 5 ), 2 );
		$s['trailer_reread_days']   = (int) $num( 'trailer_reread_days', 7, 3650 );
		$s['trailer_read_rules']    = empty( $s['trailer_read_rules'] ) ? 0 : 1;
		$s['trailer_read_ahead']    = empty( $s['trailer_read_ahead'] ) ? 0 : 1;
		$s['rules_region_words']    = is_scalar( $s['rules_region_words'] ?? '' ) ? mb_substr( trim( (string) ( $s['rules_region_words'] ?? '' ) ), 0, 400 ) : '';
		$place                      = is_scalar( $s['rules_default_place'] ?? '' ) ? strtoupper( trim( (string) ( $s['rules_default_place'] ?? '' ) ) ) : '';
		$s['rules_default_place']   = preg_match( '/\A[A-Z0-9_-]{1,16}\z/', $place ) ? $place : '';
		return $s;
	}

	/** What a search goes by: the gust limit (mph), the evening hour, and how far apart its spots stand (metres). */
	public static function settings() {
		$s = function_exists( 'zrp_get_settings' ) ? zrp_get_settings() : array();
		return array(
			'gust'    => max( 1, min( 100, $s['trailer_gust_mph'] ?? 20 ) ),
			'evening' => max( 12, min( 23, (int) ( $s['trailer_evening'] ?? 20 ) ) ),
			'spread'  => max( 200, min( 5000, (int) ( $s['trailer_spread_m'] ?? 500 ) ) ),
		);
	}

	/* ------------------------------------------------------------------ last time's settings, and their words */

	/**
	 * What the big button runs: this person's last settings, else three spots near schools (where the site has a school map)
	 * and entrances, for two days. 'said': a sign was said or tapped for this very place, so it stays the place's sign.
	 */
	public static function last( $uid ) {
		$signs = ZRP_Trailer_Ask::signs();
		$kinds = '' !== ZRP_Schools::source() ? self::KINDS : array( 'entrances' );
		$out   = array(
			'count' => self::SHOWN,
			'near'  => $kinds,
			'stay'  => self::stay( array( 'hours' => 48 ) ),
			'where' => array( 'kind' => '', 'text' => '' ),
			'sign'  => (string) ( $signs[0] ?? '' ),
			'said'  => false,
		);
		$m = get_user_meta( (int) $uid, self::META_LAST, true );
		if ( ! is_array( $m ) ) {
			return $out;
		}
		$where = is_array( $m['where'] ?? null ) ? $m['where'] : array();
		if ( isset( $m['count'] ) ) {
			$out['count'] = max( 1, min( ZRP_Trailer_Ask::MAX_COUNT, (int) $m['count'] ) );
		}
		if ( is_array( $m['near'] ?? null ) ) {
			$out['near'] = array_values( array_intersect( $kinds, $m['near'] ) );
		}
		if ( isset( $m['stay']['hours'] ) ) {
			$out['stay'] = self::stay( $m['stay'] );
		}
		if ( in_array( $where['kind'] ?? null, array( 'zip', 'place' ), true ) ) {
			$out['where'] = array( 'kind' => $where['kind'], 'text' => mb_substr( sanitize_text_field( (string) ( $where['text'] ?? '' ) ), 0, 60 ) );
		} elseif ( 'zone' === ( $where['kind'] ?? '' ) ) {
			$z = self::focus_zone( (int) $uid, $where['zone'] ?? 0 );   // while it is still there, and still a focus zone
			if ( $z ) {
				$out['where'] = ZRP_Zones::where_of( $z );
			}
		}
		if ( in_array( $m['sign'] ?? null, $signs, true ) ) {
			$out['sign'] = (string) $m['sign'];
		}
		$out['said'] = ! empty( $m['said'] ) && self::same_place( $out['where'], $where );
		return $out;
	}

	private static function keep_last( $uid, array $set ) {
		update_user_meta( (int) $uid, self::META_LAST, wp_slash( array_intersect_key( $set, array_flip( array( 'count', 'near', 'stay', 'where', 'sign', 'said' ) ) ) ) );
	}

	/** The same place: a zone by its id; else the same kind and the same words. */
	public static function same_place( array $a, array $b ) {
		$kind = (string) ( $a['kind'] ?? '' );
		if ( $kind !== (string) ( $b['kind'] ?? '' ) ) {
			return false;
		}
		return 'zone' === $kind ? (int) ( $a['zone'] ?? 0 ) === (int) ( $b['zone'] ?? 0 )
			: mb_strtolower( trim( (string) ( $a['text'] ?? '' ) ) ) === mb_strtolower( trim( (string) ( $b['text'] ?? '' ) ) );
	}

	/** A stay with its words: { hours, label, weekend }, from one hour to a week. */
	public static function stay( $s ) {
		$weekend = ! empty( $s['weekend'] );
		$h       = $weekend ? 48 : max( 1, min( 24 * ZRP_Trailer_Ask::MAX_DAYS, (int) ( $s['hours'] ?? 48 ) ) );
		if ( $weekend ) {
			$label = __( 'the weekend', 'zorderz' );
		} elseif ( 0 === $h % 24 ) {
			/* translators: %d: days */
			$label = sprintf( _n( '%d day', '%d days', intdiv( $h, 24 ), 'zorderz' ), intdiv( $h, 24 ) );
		} else {
			/* translators: %d: hours */
			$label = sprintf( _n( '%d hour', '%d hours', $h, 'zorderz' ), $h );
		}
		return array( 'hours' => $h, 'label' => $label, 'weekend' => $weekend );
	}

	/** "schools", "entrances": what a spot may be near, in words. */
	private static function near_words( $kind ) { return 'schools' === $kind ? __( 'schools', 'zorderz' ) : __( 'entrances', 'zorderz' ); }

	/** The big button's words now: last time's settings, as a search would run them. */
	public static function front_says( $uid ) {
		$l = self::last( (int) $uid );
		return self::says( $l, (int) $uid, $l['said'] );
	}

	/**
	 * A set of settings in words: "3 spots · schools + entrances · 2 days · Exampleton · Lamp repair". With no place set, a
	 * person's focus zones come first, and the words say so. $said false: a zone searched shows the sign it asks for.
	 */
	public static function says( array $set, $uid = 0, $said = false ) {
		$zone  = 'zone' === $set['where']['kind'];
		$sign  = (string) $set['sign'];
		$where = (string) $set['where']['text'];
		if ( $zone && ! $said && $uid ) {
			$z    = self::focus_zone( (int) $uid, $set['where']['zone'] ?? 0 );
			$own  = $z ? self::zone_sign( $z ) : '';
			$sign = '' !== $own ? $own : $sign;
		}
		if ( '' !== $where && $zone && class_exists( 'ZRP_Zones' ) ) {
			$where = ZRP_Zones::label( $where );
		} elseif ( '' === $where && $uid && self::focus_zones( self::zones( (int) $uid ) ) ) {
			$where = __( 'focus zones', 'zorderz' );
		}
		return implode( ' · ', array_filter( array(
			/* translators: %d: how many places to park */
			sprintf( _n( '%d spot', '%d spots', (int) $set['count'], 'zorderz' ), (int) $set['count'] ),
			$set['near'] ? implode( ' + ', array_map( array( __CLASS__, 'near_words' ), $set['near'] ) ) : __( 'busiest streets', 'zorderz' ),
			(string) $set['stay']['label'],
			$where,
			$sign,
		), 'strlen' ) );
	}

	/* ------------------------------------------------------------------ zones, where the site has them */

	/** The zones this person's searches use; none where the site keeps no zones. */
	private static function zones( $uid ) { return class_exists( 'ZRP_Zones' ) ? (array) ZRP_Zones::visible( (int) $uid ) : array(); }

	private static function focus_zones( array $zs ) { return array_values( array_filter( $zs, function ( $z ) { return 'focus' === $z['kind']; } ) ); }

	/** One of this person's focus zones by its id, or null. */
	private static function focus_zone( $uid, $id ) {
		$zs = self::zones( $uid );
		$z  = $zs ? ZRP_Zones::pick( $zs, (int) $id ) : null;
		return $z && 'focus' === $z['kind'] ? $z : null;
	}

	/** The sign a zone asks for, while it is on What we promote; ''. */
	private static function zone_sign( array $z ) {
		$p = (string) ( $z['promote'] ?? '' );
		return '' !== $p && in_array( $p, ZRP_Trailer_Ask::signs(), true ) ? $p : '';
	}

	/** One zone, a list of them, or none: as a list. */
	private static function zone_list( $v ) {
		return is_array( $v ) && $v ? ( isset( $v['id'] ) ? array( $v ) : array_values( array_filter( $v, 'is_array' ) ) ) : array();
	}

	/* ------------------------------------------------------------------ POST trailer/ask */

	public static function rest_ask( WP_REST_Request $req ) {
		$uid  = get_current_user_id();
		$zs   = self::zones( $uid );
		$text = self::text( $req, 'text' );
		$read = '' !== $text ? ZRP_Trailer_Ask::read( $text, ZRP_Plan::today() ) : null;
		if ( $read ) {
			$other = self::another_job( $req, $uid, $text, $read, $zs );
			if ( null !== $other ) {
				return $other;
			}
		}
		if ( ! ZRP_Mkt::trailers( true ) ) {
			$none = __( 'No trailer is set up on this site yet.', 'zorderz' );
			return $read ? rest_ensure_response( array( 'ok' => true, 'route' => 'choose', 'read' => $read, 'note' => $none ) ) : self::err( 'no_trailers', $none, 409 );
		}
		$notes = array();
		$set   = self::asked( $req, $uid, $text, $read, $zs, $notes );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
		$from = $read ? (string) $read['from'] : '';
		$from = ZRP_Plan::clean_date( self::text( $req, 'from' ) ) ?? $from;

		$found = self::find_areas( $uid, $set['where'], $zs, $notes );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$zone  = $found['zone'];
		$areas = $found['areas'];
		if ( $zone && ! $set['said'] && '' !== self::zone_sign( $zone ) ) {
			$set['sign'] = self::zone_sign( $zone );   // so the chip, the big button and every card say the same sign
		}
		$id = strtolower( wp_generate_password( 12, false, false ) );
		set_transient( 'zrp_tr_' . $id, array( 'uid' => (int) $uid, 'set' => $set, 'areas' => $areas, 'from' => $from, 'today' => ZRP_Plan::today(), 'at' => time(), 'said' => $set['said'], 'zone' => $zone ? $zone['id'] : 0 ), self::ASK_S );
		self::keep_last( $uid, $set );

		// each place's rules are read as soon as the search names it: the place said, and each area's town
		$named = array();
		if ( $zone ) {
			$named[] = ZRP_Rules::jur_of_place( (string) $zone['city'] );
		} elseif ( 'place' === $set['where']['kind'] ) {
			$named[] = ZRP_Rules::jur_of_place( $set['where']['text'] );
		}
		foreach ( $areas as $a ) {
			$named[] = ZRP_Rules::jur_of_place( $a['town'] );
		}
		$rules = ZRP_Rules::early( $named );
		return rest_ensure_response( array(
			'ok'      => true,
			'route'   => 'trailer',
			'rules'   => $rules,
			'waiting' => self::waiting( $rules ),
			'ask'     => $id,
			'set'     => $set,
			'says'    => self::says( $set, $uid, $set['said'] ),
			'from'    => $from,
			'read'    => $read,
			'areas'   => array_map( function ( $a ) { return array_intersect_key( $a, array_flip( array( 'key', 'name', 'town', 'zip', 'center', 'box' ) ) ) + array( 'zone' => (int) ( $a['zone'] ?? 0 ) ); }, $areas ),
			'signs'   => ZRP_Trailer_Ask::signs(),
			'notes'   => $notes,
			'zones'   => array_map( function ( $z ) { return array( 'id' => $z['id'], 'name' => $z['name'], 'team' => $z['team'] ); }, self::focus_zones( $zs ) ),
		) );
	}

	/** A sentence about another job goes to the part of the app that does it: its answer, or null when it is the trailer's. */
	private static function another_job( WP_REST_Request $req, $uid, $text, array $read, array $zs ) {
		$heard = array_diff_key( $read['heard'], array( 'what' => 1, 'sign_count' => 1, 'sign_days' => 1 ) );
		$to    = function ( $route, array $more = array() ) use ( $read ) { return rest_ensure_response( array( 'ok' => true, 'route' => $route ) + $more + array( 'read' => $read ) ); };
		switch ( $read['what'] ) {
			case 'signs':
				return class_exists( 'ZRP_Sign_Find' ) ? ZRP_Sign_Find::ask( $req, $read ) : $to( 'choose', array( 'note' => __( 'Finding places for yard signs is not on this site.', 'zorderz' ) ) );
			case 'hangers':
				return class_exists( 'ZRP_Hang' ) ? rest_ensure_response( ZRP_Hang::answer( $uid, $text, ZRP_Plan::today(), $read, $zs, ! empty( $req->get_param( 'cut' ) ) ) ) : $to( 'plan', array( 'where' => $read['where'] ) );
			case 'survey':
				return $to( 'survey', array( 'where' => $read['where'] ) );
			case '':
				return $heard ? null : $to( 'choose' );
		}
		return null;
	}

	/** This search's settings: last time's, with what the sentence said over them, and a chip that was pressed over both; or a WP_Error. */
	private static function asked( WP_REST_Request $req, $uid, $text, $read, array $zs, array &$notes ) {
		$set   = self::last( $uid );
		$was   = $set['where'];
		$signs = ZRP_Trailer_Ask::signs();
		$said  = false;   // a sign said or tapped in this search wins over a zone's own
		$heard = $read ? $read['heard'] : array();
		if ( ! empty( $heard['count'] ) ) {
			$set['count'] = $read['count'];
		}
		if ( ! empty( $heard['near'] ) ) {
			$set['near'] = array_values( array_intersect( self::KINDS, $read['near'] ) );
		}
		if ( ! empty( $heard['stay'] ) ) {
			$set['stay'] = self::stay( $read['stay'] );
		}
		if ( ! empty( $heard['where'] ) ) {
			$set['where'] = $read['where'];
		}
		if ( ! empty( $heard['sign'] ) ) {
			$set['sign'] = $read['sign'];
			$said        = true;
		}
		$zone = $read && $zs ? ZRP_Zones::named( $zs, ! empty( $heard['where'] ) ? (string) $read['where']['text'] : '', $text ) : null;   // a focus zone's name in the sentence is that zone
		if ( $zone ) {
			$set['where'] = ZRP_Zones::where_of( $zone );
		}

		$near = $req->get_param( 'near' );
		if ( is_array( $near ) ) {
			$set['near'] = array_values( array_intersect( self::KINDS, array_filter( $near, 'is_string' ) ) );
		}
		if ( is_numeric( $req->get_param( 'hours' ) ) || null !== $req->get_param( 'weekend' ) ) {
			$set['stay'] = self::stay( array( 'hours' => (int) ( $req->get_param( 'hours' ) ?: 48 ), 'weekend' => ! empty( $req->get_param( 'weekend' ) ) ) );
		}
		if ( null !== $req->get_param( 'where' ) ) {
			$where = self::where_asked( self::text( $req, 'where' ), $zs );
			if ( is_wp_error( $where ) ) {
				return $where;
			}
			$set['where'] = $where;
		}
		if ( in_array( $req->get_param( 'sign' ), $signs, true ) ) {
			$set['sign'] = $req->get_param( 'sign' );
			$said        = true;
		}
		if ( is_numeric( $req->get_param( 'count' ) ) ) {
			$set['count'] = max( 1, min( ZRP_Trailer_Ask::MAX_COUNT, (int) $req->get_param( 'count' ) ) );
		}
		// each chip sends only its own field, so a sign tapped one search ago is still the one chosen, until the place changes
		$set['said'] = $said || ( $set['said'] && self::same_place( $set['where'], $was ) );

		if ( in_array( 'schools', $set['near'], true ) && '' === ZRP_Schools::source() ) {
			$set['near'] = array_values( array_diff( $set['near'], array( 'schools' ) ) );
			$notes[]     = __( 'No school map is set for this site, so schools are not part of this search.', 'zorderz' );
		}
		if ( $read && $read['near_unsupported'] ) {
			$kinds   = array( 'shopping' => __( 'shopping', 'zorderz' ), 'parks' => __( 'parks', 'zorderz' ), 'churches' => __( 'churches', 'zorderz' ), 'busy roads' => __( 'busy roads', 'zorderz' ) );
			$looked  = $set['near'] ? implode( ' + ', array_map( array( __CLASS__, 'near_words' ), $set['near'] ) ) : __( 'the busiest streets', 'zorderz' );
			/* translators: 1: what was heard ("shopping, parks"), 2: what the app looked for ("entrances") */
			$notes[] = sprintf( __( 'Heard %1$s. The app has no map of that yet, so it looked for %2$s.', 'zorderz' ), implode( ', ', array_map( function ( $k ) use ( $kinds ) { return $kinds[ $k ] ?? $k; }, $read['near_unsupported'] ) ), $looked );
		}
		if ( $read && in_array( 'schools', $read['not_near'], true ) ) {
			$notes[] = __( 'Not near schools: schools are left out of the score.', 'zorderz' );
		}
		return $set;
	}

	/** The place typed, or a zone's chip ("zone:12"), as { kind, text }; '' is anywhere. An address is never kept, shown or sent on: its ZIP, or a WP_Error. */
	private static function where_asked( $said, array $zs ) {
		if ( preg_match( '/\Azone:(\d+)\z/', $said, $m ) ) {
			$z = $zs ? ZRP_Zones::pick( $zs, (int) $m[1] ) : null;
			return $z && 'focus' === $z['kind'] ? ZRP_Zones::where_of( $z ) : self::err( 'zone', __( 'That zone is not there any more.', 'zorderz' ), 404 );
		}
		$z = $zs && '' !== $said ? ZRP_Zones::named( $zs, $said, '' ) : null;
		if ( $z ) {
			return ZRP_Zones::where_of( $z );
		}
		$a   = ZRP_Plan::read_area( $said );
		$zip = (string) ( $a['zip'] ?? '' );
		if ( 'address' === $a['kind'] && '' === $zip ) {
			return self::err( 'where', sprintf( /* translators: %s: what the business calls a postal code ("ZIP") */ __( 'Give a %s, or a neighborhood or town, here: an address is not kept.', 'zorderz' ), ZRP_Plan::postcode() ) );
		}
		if ( 'place' !== $a['kind'] ) {
			return array( 'kind' => 'zip', 'text' => $zip );
		}
		return '' === $a['text'] ? array( 'kind' => '', 'text' => '' ) : array( 'kind' => 'place', 'text' => mb_substr( $a['text'], 0, 60 ) );
	}

	/* ------------------------------------------------------------------ the areas */

	/** Half an area's width in degrees of longitude at a latitude, so an area is about as wide anywhere. */
	public static function half_lng( $lat ) {
		return round( min( self::MAX_DEG, self::HALF_M / ( 111320 * max( 0.05, cos( deg2rad( (float) $lat ) ) ) ) ), 6 );
	}

	/**
	 * The areas a search reads: the zone asked for; else, with no place said, this person's focus zones first, then the
	 * neighbourhoods the ranker puts first for the place said (or anywhere). What the person should know is added to $notes.
	 *
	 * @return array|WP_Error { areas: [ { key, name, town, zip, center, box, fit, zone? } ], zone, focus }
	 */
	public static function find_areas( $uid, array $where, array $zs, array &$notes ) {
		$zone  = 'zone' === $where['kind'] && $zs ? ZRP_Zones::pick( $zs, (int) ( $where['zone'] ?? 0 ) ) : null;
		$focus = $zone ? array( $zone ) : ( '' === $where['text'] ? self::focus_zones( $zs ) : array() );
		$near  = $zone ? (string) $zone['city'] : (string) $where['text'];
		$r     = self::ask( ZRP_Plan::rank_verb(), array(
			'recipe' => array( 'how_many' => 8, 'spread' => true, 'exclude' => array( 'hung_within_days' => null ) ) + ( '' !== $near ? array( 'near' => $near ) : array() ),
			'app'    => ZRP_APP_ID,
		) );
		$why   = null === $r ? __( 'Charts is not connected to its hub', 'zorderz' ) : self::failed( $r );
		if ( '' !== $why ) {
			$clarify = is_array( $r ) && empty( $r['denied'] ) && 'clarify' === ( $r['error'] ?? '' );
			if ( ! $focus && null === $r ) {
				return self::err( 'no_ranker', __( 'Finding neighborhoods for the trailer needs the Charts app with its hub connected, or a focus zone on the map.', 'zorderz' ), 503 );
			}
			if ( ! $focus ) {
				/* translators: %s: why */
				return self::err( ! empty( $r['denied'] ) ? 'ranker_refused' : (string) ( $r['error'] ?? 'ranker' ), $clarify ? $why : sprintf( __( 'The neighborhoods could not be ranked: %s', 'zorderz' ), $why ), $clarify ? 400 : 502 );
			}
			/* translators: %s: why */
			$notes[] = sprintf( $zone ? __( 'The census was not read for the zone (%s).', 'zorderz' ) : __( 'The census was not read for the focus zones (%s).', 'zorderz' ), rtrim( trim( $why ), '.' ) );
			$r       = array( 'rows' => array() );
		}
		$rows  = array_values( array_filter( (array) ( $r['rows'] ?? array() ), function ( $row ) { return is_array( $row ) && is_numeric( $row['lat'] ?? null ) && is_numeric( $row['lon'] ?? null ); } ) );
		$meta  = (array) ( $r['ingredients'] ?? array() );
		$areas = self::zone_areas( $focus, $zone ? self::AREAS : 1, $rows, $meta );
		if ( $zone && count( ZRP_Zones::tiles( $zone, 99, self::HALF_LAT, self::half_lng( self::mid_lat( $zone ) ) ) ) > self::AREAS ) {
			/* translators: 1: a zone's name, 2: how many parts of it */
			$notes[] = sprintf( __( '%1$s is bigger than one search reads: the %2$d parts that hold most of it were looked at.', 'zorderz' ), $zone['name'], self::AREAS );
		} elseif ( $focus && ! $zone ) {
			$used    = array_values( array_unique( array_column( $areas, 'name' ) ) );
			/* translators: %s: the names of zones */
			$notes[] = sprintf( _n( 'Looked in your focus zone first: %s.', 'Looked in your focus zones first: %s.', count( $used ), 'zorderz' ), implode( ', ', $used ) );
		}
		foreach ( $zone ? array() : $rows as $row ) {
			if ( count( $areas ) >= self::AREAS ) {
				break;
			}
			$c = array( round( (float) $row['lat'], 5 ), round( (float) $row['lon'], 5 ) );
			foreach ( $areas as $a ) {
				if ( ZRP_Spots::dist( $a['center'], $c ) < self::AREA_GAP_M ) {
					continue 2;
				}
			}
			$w       = self::half_lng( $c[0] );
			$areas[] = array(
				'key'    => 'a' . count( $areas ),
				'name'   => mb_substr( sanitize_text_field( (string) ( $row['name'] ?? '' ) ), 0, 80 ),
				'town'   => mb_substr( sanitize_text_field( (string) ( $row['town'] ?? '' ) ), 0, 40 ),
				'zip'    => mb_substr( sanitize_text_field( (string) ( $row['zip'] ?? '' ) ), 0, 10 ),
				'center' => $c,
				'box'    => array( 'xmin' => round( $c[1] - $w, 6 ), 'ymin' => round( $c[0] - self::HALF_LAT, 6 ), 'xmax' => round( $c[1] + $w, 6 ), 'ymax' => round( $c[0] + self::HALF_LAT, 6 ) ),
				'fit'    => self::fit_of( $row, $meta ),
			);
		}
		if ( ! $areas ) {
			/* translators: %s: a place */
			return self::err( 'no_rows', '' !== $where['text'] ? sprintf( __( 'No neighborhoods were found near %s.', 'zorderz' ), $where['text'] ) : __( 'No neighborhoods were found.', 'zorderz' ), 404 );
		}
		return array( 'areas' => $areas, 'zone' => $zone, 'focus' => $focus );
	}

	private static function mid_lat( array $z ) { return ( (float) $z['box']['ymin'] + (float) $z['box']['ymax'] ) / 2; }

	/** Areas cut from zones, at most $each of one zone. */
	private static function zone_areas( array $zones, $each, array $rows, array $meta ) {
		$areas = array();
		foreach ( $zones as $z ) {
			foreach ( (array) ZRP_Zones::tiles( $z, $each, self::HALF_LAT, self::half_lng( self::mid_lat( $z ) ) ) as $tile ) {
				if ( count( $areas ) >= self::AREAS ) {
					return $areas;
				}
				$areas[] = array( 'key' => 'a' . count( $areas ), 'name' => (string) $z['name'], 'town' => (string) $z['city'], 'zip' => '', 'center' => $tile['center'], 'box' => $tile['box'], 'fit' => self::fit_near( $rows, $tile['box'], $meta ), 'zone' => (int) $z['id'] );
			}
		}
		return $areas;
	}

	/** The census fit for a box: that of the ranker's neighbourhood nearest its middle and inside it; else an even one. */
	public static function fit_near( array $rows, array $box, array $meta ) {
		$mid  = array( ( $box['ymin'] + $box['ymax'] ) / 2, ( $box['xmin'] + $box['xmax'] ) / 2 );
		$best = null;
		$near = INF;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_numeric( $row['lat'] ?? null ) || ! is_numeric( $row['lon'] ?? null ) ) {
				continue;
			}
			$p = array( (float) $row['lat'], (float) $row['lon'] );
			$d = ZRP_Spots::dist( $mid, $p );
			if ( $d < $near && $p[0] >= $box['ymin'] && $p[0] <= $box['ymax'] && $p[1] >= $box['xmin'] && $p[1] <= $box['xmax'] ) {
				$near = $d;
				$best = $row;
			}
		}
		return $best ? self::fit_of( $best, $meta ) : array( 'score' => 0.5, 'words' => array(), 'zip_wide' => false );
	}

	/** One neighbourhood's census fit: { score 0..1, words, zip_wide }, from the ranker's mix and what it says of the homes there. */
	public static function fit_of( array $row, array $meta ) {
		$num   = function ( $v ) { return is_numeric( $v ) ? (float) $v : null; };
		$held  = function ( $v ) { return max( 0.0, min( 1.0, $v / 100 ) ); };
		$mix   = $num( $row['mix'] ?? null );
		$ing   = array();
		$words = array();
		foreach ( array( 'owners', 'older_homes', 'single_family' ) as $k ) {
			$i     = is_array( $row['ingredients'][ $k ] ?? null ) ? $row['ingredients'][ $k ] : array();
			$score = $num( $i['score'] ?? null );
			$v     = $num( $i['value'] ?? null );
			if ( null !== $score ) {
				$ing[] = $held( $score );
			}
			if ( null === $v || $v < 0 || 'single_family' === $k ) {
				continue;
			}
			$pct = (int) round( $v > 1 ? min( 100, $v ) : 100 * $v );   // a share (0.72) or a percentage (72)
			if ( 'owners' === $k ) {
				/* translators: %d: a percentage */
				$words[] = sprintf( __( '%d%% owner-occupied', 'zorderz' ), $pct );
			} elseif ( preg_match( '/before (\d{4})/i', (string) ( $meta[ $k ]['label'] ?? '' ) . ' ' . (string) ( $meta[ $k ]['unit'] ?? '' ), $m ) ) {
				/* translators: 1: a percentage, 2: a year */
				$words[] = sprintf( __( '%1$d%% built before %2$s', 'zorderz' ), $pct, $m[1] );
			} else {
				/* translators: %d: a percentage */
				$words[] = sprintf( __( '%d%% older homes', 'zorderz' ), $pct );
			}
		}
		$im    = $ing ? array_sum( $ing ) / count( $ing ) : null;
		$parts = array_filter( array( null !== $mix ? $held( $mix ) : null, $im ), function ( $v ) { return null !== $v; } );
		return array( 'score' => round( $parts ? array_sum( $parts ) / count( $parts ) : 0.5, 3 ), 'words' => $words, 'zip_wide' => ! empty( $meta['owners']['zip_wide'] ) );
	}

	/* ------------------------------------------------------------------ POST trailer/area */

	/** A search by its id, for the person who made it: [ id, search ], or null. */
	private static function load( $id, $uid ) {
		$id = is_scalar( $id ) ? (string) preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $id ) ) : '';
		$a  = '' !== $id ? get_transient( 'zrp_tr_' . $id ) : false;
		return is_array( $a ) && (int) $a['uid'] === (int) $uid ? array( $id, $a ) : null;
	}

	private static function gone() { return self::err( 'gone', __( 'That search has expired. Press Park the trailer again.', 'zorderz' ), 410 ); }

	public static function rest_area( WP_REST_Request $req ) {
		$got = self::load( $req->get_param( 'ask' ), get_current_user_id() );
		if ( ! $got ) {
			return self::gone();
		}
		list( $id, $ask ) = $got;
		$area = array_column( $ask['areas'], null, 'key' )[ self::text( $req, 'key' ) ] ?? null;
		if ( ! $area ) {
			return self::err( 'no_area', __( 'Which area?', 'zorderz' ), 400 );
		}
		$res = self::area_spots( $area['box'] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// what the survey saw there, and where door hangers went lately: this person's own view of both, so never kept with the box
		$res['tags'] = self::tags_in( $area['box'] );
		$res['hung'] = self::hung_lately();
		set_transient( 'zrp_tr_' . $id . '_' . $area['key'], $res, self::ASK_S );
		$seen  = array_map( array( __CLASS__, 'with_place' ), $res['candidates'] );
		$rules = ZRP_Rules::early( array_merge( array_column( $seen, 'left_jurisdiction' ), array_column( $seen, 'right_jurisdiction' ) ) );
		return rest_ensure_response( array( 'ok' => true, 'key' => $area['key'], 'candidates' => count( $res['candidates'] ), 'homes' => $res['homes'], 'schools' => $res['schools_n'], 'notes' => $res['notes'], 'rules' => $rules, 'waiting' => self::waiting( $rules ) ) );
	}

	/**
	 * The survey's tags on the streets of a box that speak for a street: street key => { street, labels }. What was seen at one
	 * house says nothing about a street, so it counts from a whole block on.
	 */
	private static function tags_in( array $box ) {
		$out = array();
		$t   = self::ask( self::VERB_TAGS, array( 'envelope' => $box ) );
		foreach ( '' === self::failed( $t ) ? (array) ( $t['streets'] ?? array() ) : array() as $st ) {
			$for = array();
			foreach ( array_diff_key( (array) ( $st['tags'] ?? array() ), array_flip( zrp_plan_negative_tags() ) ) as $slug => $tag ) {
				if ( 'seen' !== ( $tag['level'] ?? '' ) ) { $for[] = (string) ( $tag['label'] ?? $slug ); }
			}
			if ( $for ) {
				$out[ (string) $st['street_key'] ] = array( 'street' => (string) $st['street'], 'labels' => array_slice( array_values( array_unique( $for ) ), 0, 3 ) );
			}
		}
		return $out;
	}

	/** The day door hangers last went on each street lately (routes that were walked, not ones planned): street key => day. */
	private static function hung_lately() {
		$out = array();
		$h   = self::ask( self::VERB_HUNG, array( 'days' => self::HUNG_DAYS ) );
		foreach ( '' === self::failed( $h ) ? (array) ( $h['rows'] ?? array() ) : array() as $row ) {
			$k = zrp_street_key( (string) ( $row['street'] ?? '' ) );
			$d = (string) ( $row['date'] ?? '' );
			if ( '' !== $k && 'done' === ( $row['status'] ?? '' ) && preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $d ) && $d <= ZRP_Plan::today() && $d > ( $out[ $k ] ?? '' ) ) {
				$out[ $k ] = $d;
			}
		}
		return $out;
	}

	/**
	 * One area's candidates, from the maps: { candidates, homes, exits, schools_n, schools, schools_ok, truncated, notes } or a
	 * WP_Error. Kept BOX_S per box, and given from there only to someone the roads verb would answer itself.
	 */
	public static function area_spots( array $box ) {
		$key = 'zrp_tra_' . md5( (string) wp_json_encode( array( array_map( function ( $v ) { return round( (float) $v, 4 ); }, $box ), ZRP_Schools::source(), ZRP_Schools::layer()['url'] ) ) );
		$may = class_exists( 'ZDZ_Capabilities' ) && ZDZ_Capabilities::get( self::VERB_ROADS ) && ZDZ_Capabilities::can( self::VERB_ROADS, (int) get_current_user_id() );
		$hit = $may ? get_transient( $key ) : false;
		if ( is_array( $hit ) && isset( $hit['candidates'] ) ) {
			return $hit;
		}
		$a = self::ask( self::VERB_ROADS, array( 'envelope' => $box ) );
		if ( null === $a ) {
			return self::err( 'no_doorhangers', __( 'Finding places for the trailer needs Doorhangers on this site: it reads the road map and counts the homes.', 'zorderz' ), 503 );
		}
		$why = self::failed( $a );
		if ( '' !== $why ) {
			return self::err( (string) ( $a['reason'] ?? ( $a['error'] ?? 'map' ) ), $why, ! empty( $a['denied'] ) ? 403 : 502 );
		}
		$notes   = array();
		$dy      = self::PAD_M / 110540;
		$dx      = self::PAD_M / ( 111320 * max( 0.05, cos( deg2rad( ( $box['ymin'] + $box['ymax'] ) / 2 ) ) ) );
		$schools = ZRP_Schools::in_box( array( 'xmin' => $box['xmin'] - $dx, 'ymin' => $box['ymin'] - $dy, 'xmax' => $box['xmax'] + $dx, 'ymax' => $box['ymax'] + $dy ) );
		$ok      = ! is_wp_error( $schools );
		$none    = ! $ok && 'no_source' === $schools->get_error_code();
		$schools = $ok ? $schools : array();
		if ( ! $ok && ! $none ) {
			$notes[] = __( 'The school map did not answer: schools were not checked here.', 'zorderz' );
		}
		$c = ZRP_Spots::candidates( (array) ( $a['segments'] ?? array() ), array( 'schools' => $schools, 'box' => $box ) );
		if ( ! empty( $a['truncated'] ) ) {
			$notes[] = __( 'The road map sent only a part of the roads here; the counts may be low.', 'zorderz' );
		}
		if ( 'no_kinds' === $c['why'] ) {
			$notes[] = __( 'The road map does not say what kind of road any street here is, so no spot could be chosen.', 'zorderz' );
		} elseif ( 'no_entrance' === $c['why'] ) {
			$notes[] = __( 'The road map shows no main road that a neighborhood street meets here.', 'zorderz' );
		}
		$out = array( 'candidates' => $c['candidates'], 'homes' => (int) ( $a['counts']['homes'] ?? $c['homes'] ), 'exits' => $c['exits'], 'schools_n' => count( $schools ), 'schools' => $schools, 'schools_ok' => $ok, 'truncated' => ! empty( $a['truncated'] ), 'notes' => $notes );
		set_transient( $key, $out, $ok || $none ? self::BOX_S : ZRP_Schools::DOWN_S );   // a school map that did not answer is asked again soon
		return $out;
	}

	/* ------------------------------------------------------------------ the day */

	/** Is it a school day? Doorhangers' own list of school days; without that app, Monday to Friday. */
	public static function school_day( $date ) {
		if ( class_exists( 'ZDH_Walk_Rules' ) && method_exists( 'ZDH_Walk_Rules', 'is_school_day' ) ) {
			return ZDH_Walk_Rules::is_school_day( (string) $date );
		}
		$t = strtotime( $date . ' 12:00:00 UTC' );
		return $t && (int) gmdate( 'N', $t ) <= 5;
	}

	/** The hour a trailer is dropped off: with schools, the last whole hour before the earliest drop-off the business states. */
	public static function start_hour( $schools ) {
		if ( ! $schools ) {
			return self::START_H;
		}
		$stated = class_exists( 'ZDH_Walk_Rules' ) ? (array) ( ZDH_Walk_Rules::get()['hours'] ?? array() ) : array();
		$from   = array();
		foreach ( array( 'E', 'M', 'H', 'O' ) as $level ) {   // a level with no hours stated keeps the starting ones, as Doorhangers has it
			foreach ( $stated[ $level ] ?? array( array( self::SCHOOL_FROM ) ) as $w ) {
				if ( $w[0] < 720 ) {
					$from[] = (int) $w[0];
				}
			}
		}
		return max( 5, min( self::START_H, intdiv( max( 1, $from ? min( $from ) : self::SCHOOL_FROM ) - 1, 60 ) ) );
	}

	/** The highest gust, in mph, in the hours [ start, start + hours ) from $date, or null when the forecast does not cover them all. */
	public static function gusts( array $om, $date, $start, $hours ) {
		$times = (array) ( $om['hourly']['time'] ?? array() );
		$g     = (array) ( $om['hourly']['wind_gusts_10m'] ?? array() );
		$i0    = array_search( $date . 'T' . sprintf( '%02d', (int) $start ) . ':00', $times, true );
		if ( false === $i0 || $i0 + $hours > count( $times ) ) {
			return null;
		}
		$max = 0.0;
		for ( $i = $i0; $i < $i0 + $hours; $i++ ) {
			if ( ! is_numeric( $g[ $i ] ?? null ) ) {
				return null;
			}
			$max = max( $max, (float) $g[ $i ] );
		}
		return (int) round( $max );
	}

	/**
	 * How long the trailer may stay from the hour it is dropped off, by the place's rule: { hours, cut }. cut says, in words,
	 * what shortened the stay asked for; hours 0: the drop-off hour itself is one no trailer may stand there.
	 */
	private static function stay_by_rule( array $set, array $rule, $start, $evening ) {
		$hours   = (int) $set['stay']['hours'];
		$name    = (string) $rule['name'];
		$section = '' !== (string) ( $rule['section'] ?? '' ) ? ', ' . $rule['section'] : '';
		$cut     = '';
		if ( $hours > (int) $rule['max_hours'] ) {
			$hours = (int) $rule['max_hours'];
			$most  = ZRP_Rules::stay_words( $hours );
			$cut   = ! empty( $rule['stay_stated'] )
				/* translators: 1: a place, 2: hours */
				? sprintf( __( 'the rules of %1$s give %2$s at most', 'zorderz' ), $name, $most ) . $section
				/* translators: 1: a place, 2: hours */
				: sprintf( __( 'no stay limit was found for %1$s, so %2$s at most', 'zorderz' ), $name, $most );
		}
		$back = max( $start + 1, $evening ) - $start;   // hours until the evening it must be back by
		if ( 'not_allowed' === $rule['overnight'] ) {
			list( $from, $to ) = ZRP_Rules::ban( $rule );
			$banned = function ( $h ) use ( $from, $to ) {
				$h %= 24;
				return $from < $to ? ( $h >= $from && $h < $to ) : ( $from === $to || $h >= $from || $h < $to );   // the same hour twice is the whole day
			};
			/* translators: 1: a place, 2: when ("overnight", "1 am to 5 am") */
			$words = sprintf( __( 'the rules of %1$s let no trailer stand on its streets %2$s', 'zorderz' ), $name, ZRP_Rules::ban_words( $rule ) ) . $section;
			for ( $k = 0; $k < $hours; $k++ ) {
				if ( $banned( $start + $k ) ) {
					return array( min( $k, $back ), $words );
				}
			}
		} elseif ( ! in_array( $rule['overnight'], array( 'allowed', 'none_found' ), true ) && $hours > $back ) {
			// what its rules say about the night is not known, so the trailer does not stay the night
			$hours = $back;
			if ( ! empty( $rule['wait'] ) ) {
				/* translators: %s: a place */
				$cut = sprintf( __( 'back the same day until the rules of %s are read', 'zorderz' ), $name );
			} elseif ( 'not_read' === ( $rule['street'] ?? '' ) ) {
				/* translators: %s: a place */
				$cut = sprintf( __( 'the rules of %s are not read, so back the same day', 'zorderz' ), $name );
			} else {
				/* translators: %s: a place */
				$cut = sprintf( __( 'the rules of %s are not clear on overnight, so back the same day', 'zorderz' ), $name );
			}
		}
		return array( $hours, $cut );
	}

	/**
	 * The day for one spot: the first of the next DAYS from $first that, for the whole stay, keeps gusts at or under the limit,
	 * fits the place's rule and, when schools were asked for and the stay is not the weekend, is a school day. A weekend stay
	 * starts on a Saturday. $now: [ today, the hour ], so an hour already past today is never chosen.
	 *
	 * @return array { day, start, hours, end, gust, why, cut, schools }: why there is no day ('gusts', 'no school day',
	 *               'no forecast', 'forecast down', 'banned', 'no day'), and what shortened the stay, in words
	 */
	public static function choose_day( $om, array $set, array $rule, $first, array $cfg, $now = null ) {
		$weekend = ! empty( $set['stay']['weekend'] );
		$schools = in_array( 'schools', $set['near'], true ) && ! $weekend;
		$start   = self::start_hour( $schools );
		list( $hours, $cut ) = self::stay_by_rule( $set, $rule, $start, (int) $cfg['evening'] );
		$out = array( 'day' => '', 'start' => $start, 'hours' => $hours, 'end' => '', 'gust' => null, 'why' => '', 'cut' => $cut, 'schools' => $schools );
		if ( $hours < 1 ) {
			return array( 'why' => 'banned' ) + $out;
		}
		if ( ! is_array( $om ) ) {
			return array( 'why' => 'forecast down' ) + $out;
		}
		$noon = strtotime( $first . ' 12:00:00 UTC' );
		$why  = '';
		for ( $i = 0; $i < self::DAYS; $i++ ) {
			$t = $noon + $i * 86400;
			$d = gmdate( 'Y-m-d', $t );
			if ( ( is_array( $now ) && $d === $now[0] && $start <= (int) $now[1] ) || ( $weekend && 6 !== (int) gmdate( 'w', $t ) ) ) {
				continue;
			}
			if ( $schools && ! self::school_day( $d ) ) {
				$why = $why ?: 'no school day';
				continue;
			}
			$g = self::gusts( $om, $d, $start, $hours );
			if ( null === $g || $g > $cfg['gust'] ) {
				$why = null !== $g ? 'gusts' : ( $why ?: 'no forecast' );
				continue;
			}
			return array( 'day' => $d, 'gust' => $g, 'end' => gmdate( 'Y-m-d H:00', $t + ( $start + $hours - 12 ) * 3600 ) ) + $out;
		}
		return array( 'why' => $why ?: 'no day' ) + $out;
	}

	/** A day and an hour in words, the business's own way: "Mon, Jan 5, 9 am", "today 9 am". */
	public static function when( $date, $hour ) {
		return ZRP_Mkt::words( ZRP_Mkt::local_ts( $date . sprintf( ' %02d:00', (int) $hour % 24 ) ) );
	}

	/* ------------------------------------------------------------------ whose rules hold */

	/**
	 * A candidate with a place on both its sides where the road map names none: the one the business states in Settings
	 * (rules_default_place, none until it does), or the filter zrp_spot_jurisdiction( $code, $candidate ). The card says that
	 * the map does not say. A street with a code on one side only is at a border: its other side stays unknown.
	 */
	public static function with_place( array $c ) {
		$c['left_jurisdiction'] = strtoupper( trim( (string) $c['left_jurisdiction'] ) );
		$c['right_jurisdiction'] = strtoupper( trim( (string) $c['right_jurisdiction'] ) );
		if ( '' === $c['left_jurisdiction'] && '' === $c['right_jurisdiction'] ) {
			$s    = function_exists( 'zrp_get_settings' ) ? zrp_get_settings() : array();
			$code = apply_filters( 'zrp_spot_jurisdiction', (string) ( $s['rules_default_place'] ?? '' ), $c );
			$code = is_string( $code ) ? strtoupper( trim( $code ) ) : '';
			if ( '' !== $code && isset( zrp_trailer_jurisdictions()[ $code ] ) ) {
				$c['left_jurisdiction']    = $code;
				$c['right_jurisdiction']    = $code;
				$c['assumed'] = true;
			}
		}
		return $c;
	}

	/* ------------------------------------------------------------------ POST trailer/pick */

	public static function rest_pick( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$got = self::load( $req->get_param( 'ask' ), $uid );
		if ( ! $got || 'signs' === ( $got[1]['mode'] ?? '' ) ) {   // a yard-sign search keeps itself the same way
			return self::gone();
		}
		list( $id, $ask ) = $got;
		$set  = $ask['set'];
		$zs   = self::zones( $uid );
		$zone = ! empty( $ask['zone'] ) && $zs ? ZRP_Zones::pick( $zs, (int) $ask['zone'] ) : null;
		if ( ! empty( $ask['zone'] ) && ( ! $zone || 'focus' !== $zone['kind'] ) ) {   // changed since the search: never spots outside it
			/* translators: %s: a zone's name */
			return $zone ? self::err( 'zone', sprintf( __( '%s is a Keep out now.', 'zorderz' ), $zone['name'] ), 409 ) : self::err( 'zone', __( 'That zone is not there any more.', 'zorderz' ), 404 );
		}
		$notes = array();
		$cands = self::candidates_of( $id, $ask, $notes );
		if ( null === $cands ) {
			return self::err( 'map_down', __( 'The road map did not answer. Try again in a minute.', 'zorderz' ), 502 );
		}
		// each place's rule: a reading is queued the first time a place comes up, one at a time, and kept for later
		$rules = array( '' => ZRP_Rules::effective( '' ) );
		foreach ( array_merge( array_column( $cands, 'left_jurisdiction' ), array_column( $cands, 'right_jurisdiction' ) ) as $j ) {
			if ( ! isset( $rules[ $j ] ) ) {
				ZRP_Rules::ensure( $j );
				$rules[ $j ] = ZRP_Rules::effective( $j );
			}
		}
		$cfg     = self::settings();
		$first   = '' !== $ask['from'] ? $ask['from'] : gmdate( 'Y-m-d', strtotime( $ask['today'] . ' 12:00:00 UTC' ) + 86400 );
		$now     = array( ZRP_Plan::today(), (int) current_time( 'G' ) );
		$wx      = array();
		$days    = array();   // one answer per forecast and place: every spot there asks the same question
		$out     = array();
		$dropped = array();   // places that let no trailer stand on either side of a street
		$kept    = array();   // keep-out zones that took a spot
		foreach ( $cands as $c ) {
			list( $side, $rule ) = self::side_of( $c, $rules, $dropped );
			$spot = null !== $side ? ZRP_Spots::place( $c, (int) $rule['corner_ft'] * ZRP_Spots::FT, $side ) : null;
			if ( ! $spot ) {
				continue;   // not allowed on either side, or too short to stand clear of both corners
			}
			$at = $zs ? ZRP_Zones::at( $zs, $spot['lat'], $spot['lng'] ) : array();
			$no = self::zone_list( $at['keepout'] ?? null );
			foreach ( $no as $z ) {
				$kept[ $z['id'] ] = $z['name'];
			}
			if ( $no || ( $zone && ! ZRP_Zones::inside( $zone, $spot['lat'], $spot['lng'], ZRP_Zones::EDGE_M ) ) ) {
				continue;
			}
			$c['zone'] = $zone ? $zone : ( self::zone_list( $at['focus'] ?? null )[0] ?? null );
			// what it promotes: a sign said or tapped in this search; else the focus zone's own; else the last one used
			$c['sign'] = $c['zone'] && empty( $ask['said'] ) && '' !== self::zone_sign( $c['zone'] ) ? self::zone_sign( $c['zone'] ) : (string) $set['sign'];
			list( $lat, $lng ) = $c['area']['center'];
			$cell = ZRP_Weather::cell( $lat, $lng );
			if ( ! array_key_exists( $cell, $wx ) ) {
				$wx[ $cell ] = ZRP_Weather::forecast( $lat, $lng );
			}
			$at_day = $cell . '|' . $rule['jur'];
			if ( ! isset( $days[ $at_day ] ) ) {
				$days[ $at_day ] = self::choose_day( $wx[ $cell ], $set, $rule, $first, $cfg, $now ) + array( 'stale' => (int) ( $wx[ $cell ]['stale'] ?? 0 ) );
			}
			$c['spot']         = $spot;
			$c['rule']         = $rule;
			$c['day']          = $days[ $at_day ];
			$c['trailer_here'] = class_exists( 'ZRP_Book' ) ? ZRP_Book::recent_here( $spot['lat'], $spot['lng'] ) : null;
			$c['parts']        = self::parts( $c, $set );
			$c['score']        = self::total( $c['parts'], $set );
			$c['rank']         = $rule['bookable'] || $rule['wait'] ? 2 : 1;   // a place still being read ranks with those that allow it: its spots unlock by themselves
			$out[]             = $c;
		}
		usort( $out, function ( $a, $b ) {
			return $b['rank'] <=> $a['rank'] ?: (int) (bool) $b['zone'] <=> (int) (bool) $a['zone'] ?: $b['score'] <=> $a['score'] ?: $b['pass'] <=> $a['pass'] ?: $a['edge'] <=> $b['edge'];
		} );
		$cards = array();
		$facts = array();
		foreach ( self::apart( $out, $cfg['spread'], (int) $set['count'] + self::SPARES ) as $i => $c ) {
			$card                = self::card( $c, $set, $i + 1 );
			$cards[]             = $card;
			$facts[ $card['id'] ] = array(   // what a booking takes: the page sends only the card's id
				'id' => $card['id'], 'lat' => $card['lat'], 'lng' => $card['lng'], 'where' => self::where_words( $c ), 'jur' => (string) $c['rule']['jur'],
				'day' => $card['day'], 'start' => $card['start'], 'hours' => $card['hours'], 'end' => (string) $c['day']['end'], 'sign' => $card['sign'], 'schools' => ! empty( $c['day']['schools'] ),
			);
		}
		set_transient( 'zrp_tr_' . $id . '_cards', array( 'uid' => (int) $uid, 'cards' => $facts ), self::ASK_S );
		foreach ( $dropped as $rule ) {
			/* translators: %s: what a place's rules say */
			$notes[] = sprintf( __( '%s. Spots on its streets are left out.', 'zorderz' ), rtrim( $rule['line'], '.' ) );
		}
		if ( $kept ) {
			/* translators: %s: the names of zones */
			$notes[] = sprintf( _n( 'Spots inside a Keep out zone were left out: %s.', 'Spots inside Keep out zones were left out: %s.', count( $kept ), 'zorderz' ), implode( ', ', $kept ) );
		}
		if ( ! $cards ) {
			$notes[] = self::none_words( $set, $zone );
		}
		$rules = array_filter( $rules, function ( $r ) { return 'unknown' !== $r['why']; } );   // the page's line names the places on the list
		return rest_ensure_response( array(
			'ok'            => true,
			'forecast_down' => in_array( 'forecast down', array_column( $cards, 'why' ), true ),   // the page asks again once, a minute later
			'spots'         => array_slice( $cards, 0, $set['count'] ),
			'spares'        => array_slice( $cards, $set['count'], self::SPARES ),
			'waiting'       => self::waiting( $rules ),
			'rules'         => array_map( array( 'ZRP_Rules', 'out' ), $rules ),
			'notes'         => array_values( array_unique( $notes ) ),
			'says'          => self::says( $set, $uid, ! empty( $ask['said'] ) ),
			'set'           => $set,
			'booking'       => class_exists( 'ZRP_Book' ) && ZRP_Book::ready(),
			'book'          => class_exists( 'ZRP_Book' ) ? ZRP_Book::options( $uid ) : array( 'on' => 0 ),
			'zones'         => $zs ? ZRP_Zones::overlay( $zs, array_column( $ask['areas'], 'box' ) ) : array(),
		) );
	}

	/** Every area's candidates that fit what was asked, each with its area and what is known of its street; null when no area was read. */
	private static function candidates_of( $id, array $ask, array &$notes ) {
		$out  = array();
		$read = 0;
		foreach ( $ask['areas'] as $area ) {
			$res = get_transient( 'zrp_tr_' . $id . '_' . $area['key'] );
			if ( ! is_array( $res ) ) {
				/* translators: %s: a neighbourhood */
				$notes[] = '' !== $area['name'] ? sprintf( __( 'The road map did not answer for %s.', 'zorderz' ), $area['name'] ) : __( 'The road map did not answer for one area.', 'zorderz' );
				continue;
			}
			$read++;
			$notes = array_merge( $notes, (array) $res['notes'] );
			foreach ( $res['candidates'] as $c ) {
				if ( ! in_array( 'entrances', $ask['set']['near'], true ) || $c['in_m'] <= ZRP_Spots::ENTRANCE_M ) {
					$out[] = self::with_place( $c ) + array( 'area' => $area, 'tags' => $res['tags'], 'hung' => $res['hung'], 'schools_ok' => ! empty( $res['schools_ok'] ) );
				}
			}
		}
		return $read ? $out : null;
	}

	/**
	 * The side of the street a trailer stands on: the right of traffic heading out, then the left; the first whose place lets
	 * it, else one whose rules are being read, else one not known or not clear. [ null, null ] when neither side is allowed:
	 * the places that said so are added to $dropped.
	 */
	private static function side_of( array $c, array $rules, array &$dropped ) {
		$best = null;
		$no   = array();
		foreach ( array( 'right', 'left' ) as $side ) {
			$probe = ZRP_Spots::place( $c, 0, $side );
			$rule  = $rules[ $probe['jur'] ?? '' ] ?? $rules[''];
			$rank  = $rule['bookable'] ? 3 : ( $rule['wait'] ? 2 : ( 'not_allowed' === $rule['street'] ? 0 : 1 ) );
			if ( 0 === $rank ) {
				$no[ $rule['jur'] ] = $rule;
			}
			if ( null === $best || $rank > $best[0] ) {
				$best = array( $rank, $side, $rule );
			}
		}
		if ( 0 === $best[0] ) {
			$dropped += $no;
			return array( null, null );
		}
		return array( $best[1], $best[2] );
	}

	/** The first $max of a ranked list that stand at different entrances and at least $spread metres apart. */
	private static function apart( array $ranked, $spread, $max ) {
		$keep = array();
		foreach ( $ranked as $c ) {
			foreach ( $keep as $k ) {
				if ( $k['entrance'] === $c['entrance'] || ZRP_Spots::dist( array( $c['spot']['lat'], $c['spot']['lng'] ), array( $k['spot']['lat'], $k['spot']['lng'] ) ) < $spread ) {
					continue 2;
				}
			}
			$keep[] = $c;
			if ( count( $keep ) >= $max ) {
				break;
			}
		}
		return $keep;
	}

	private static function none_words( array $set, $zone ) {
		$least = self::count( ZRP_Spots::MIN_HOMES );
		$far   = ZRP_Mkt::far( ZRP_Spots::ENTRANCE_M );
		if ( in_array( 'entrances', $set['near'], true ) ) {
			return $zone
				/* translators: 1: a zone's name, 2: how many homes, 3: a distance */
				? sprintf( __( 'No spot inside %1$s has %2$s or more homes passing within %3$s of an entrance, on a street its place lets a trailer stand on.', 'zorderz' ), $zone['name'], $least, $far )
				/* translators: 1: how many homes, 2: a distance */
				: sprintf( __( 'No spot here has %1$s or more homes passing within %2$s of an entrance, on a street its place lets a trailer stand on.', 'zorderz' ), $least, $far );
		}
		return $zone
			/* translators: 1: a zone's name, 2: how many homes */
			? sprintf( __( 'No spot inside %1$s has %2$s or more homes passing, on a street its place lets a trailer stand on.', 'zorderz' ), $zone['name'], $least )
			/* translators: %s: how many homes */
			: sprintf( __( 'No spot here has %s or more homes passing, on a street its place lets a trailer stand on.', 'zorderz' ), $least );
	}

	/** Where a spot is, for its booking: its street and the road it meets ("Example Rd & Model Pkwy"). */
	public static function where_words( array $c ) {
		$other = $c['at_entry'] && '' !== (string) $c['major'] ? (string) $c['major'] : (string) ( $c['cross'] ?? '' );
		return mb_substr( (string) $c['street'] . ( '' !== $other && $other !== (string) $c['street'] ? ' & ' . $other : '' ), 0, 160 );
	}

	/** The places still being read, code => name, from rules as ZRP_Rules::effective() or out() gives them. */
	public static function waiting( array $rules ) {
		return array_map( function ( $r ) { return (string) $r['name']; }, array_filter( $rules, function ( $r ) { return ! empty( $r['wait'] ); } ) );
	}

	/* ------------------------------------------------------------------ the score */

	/** The score's parts, each 0 to 1, from a spot's facts. */
	public static function parts( array $c, array $set ) {
		$s = $c['school'];
		return array(
			'homes'   => min( 1.0, $c['pass'] / 600 ),
			'schools' => $s && empty( $set['stay']['weekend'] ) ? round( 0.5 * min( 1.0, $s['pass'] / 250 ) + 0.5 * max( 0.0, 1 - $s['m'] / ZRP_Spots::SCHOOL_M ), 3 ) : 0.0,
			'fit'     => (float) ( $c['area']['fit']['score'] ?? 0.5 ),
			'survey'  => isset( $c['tags'][ $c['key'] ] ) ? 1.0 : 0.0,
			'fresh'   => isset( $c['hung'][ $c['key'] ] ) || ! empty( $c['trailer_here'] ) ? 0.5 : 1.0,   // door hangers there lately, or the trailer itself, count half
			'weather' => '' !== $c['day']['day'] ? 1.0 : 0.0,
		);
	}

	/** The score, 0 to 100. Schools weigh nothing when they were not asked for. */
	public static function total( array $parts, array $set ) {
		$w = self::WEIGHTS;
		if ( ! in_array( 'schools', $set['near'], true ) ) {
			$w['schools'] = 0;
		}
		$t = 0.0;
		foreach ( $w as $k => $v ) {
			$t += $v * (float) ( $parts[ $k ] ?? 0 );
		}
		return (int) round( 100 * $t / array_sum( $w ) );
	}

	/* ------------------------------------------------------------------ the reasons and the card */

	/** How far a spot is from its entrance by road, in metres, to the nearest 5. */
	public static function from_entrance( array $c ) {
		return (int) ( 5 * round( ( (float) ( $c['in_m'] ?? 0 ) + (float) ( $c['spot']['in_m'] ?? 0 ) ) / 5 ) );
	}

	/** The reasons, in the order the search gives them: [ { k, text, src } ]. src is where each comes from. */
	public static function reasons( array $c, array $set ) {
		$entry  = self::reason_entrance( $c );
		$school = in_array( 'schools', $set['near'], true ) ? self::reason_school( $c, $set ) : null;
		$list   = in_array( 'entrances', $set['near'], true ) || ! $school ? array( $entry, $school ) : array( $school, $entry );
		$list   = array_values( array_filter( $list ) );
		$zone   = $c['zone'] ?? null;
		if ( $zone ) {   // right after the reason that leads
			/* translators: %s: a zone's name */
			$in = sprintf( ! empty( $zone['team'] ) ? __( 'In %s, one of the team\'s focus zones.', 'zorderz' ) : __( 'In %s, one of your focus zones.', 'zorderz' ), $zone['name'] );
			array_splice( $list, 1, 0, array( array( 'k' => 'zone', 'text' => $in, 'src' => __( 'Zones', 'zorderz' ) ) ) );
		}
		$fit = $c['area']['fit']['words'] ?? array();
		if ( $fit ) {
			$zip = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'postcode_label' ) ? (string) ZDZ_Business_Profile::postcode_label() : __( 'ZIP', 'zorderz' );
			/* translators: 1: what the census says of the homes there, 2: "ZIP" or "Postcode" */
			$say    = ! empty( $c['area']['fit']['zip_wide'] ) ? __( 'Census, for the whole %2$s: %1$s.', 'zorderz' ) : __( 'Census: %1$s.', 'zorderz' );
			$list[] = array( 'k' => 'fit', 'text' => sprintf( $say, implode( ', ', $fit ), $zip ), 'src' => __( 'Neighborhood ranking', 'zorderz' ) );
		}
		$tag = $c['tags'][ $c['key'] ] ?? null;
		if ( $tag ) {
			/* translators: 1: what the survey saw ("Corner lot, Large trees"), 2: a street */
			$list[] = array( 'k' => 'survey', 'text' => sprintf( __( 'Seen on the survey: %1$s, on %2$s.', 'zorderz' ), implode( ', ', $tag['labels'] ), $tag['street'] ), 'src' => __( 'Drive-by survey', 'zorderz' ) );
		}
		$list[]  = self::reason_fresh( $c );
		$list[]  = self::reason_weather( $c['day'] );
		$promote = $zone && class_exists( 'ZRP_Zones' ) ? (string) ZRP_Zones::promotes( $zone ) : '';
		if ( '' !== $promote ) {
			$sign   = (string) ( $c['sign'] ?? $set['sign'] );
			$text   = $sign === $promote
				/* translators: 1: what is promoted, 2: a zone's name */
				? sprintf( __( 'Promotes %1$s: %2$s asks for it.', 'zorderz' ), $promote, $zone['name'] )
				/* translators: 1: a zone's name, 2: what it asks for, 3: what this search promotes */
				: sprintf( __( '%1$s asks for %2$s; this search says %3$s.', 'zorderz' ), $zone['name'], $promote, $sign );
			$list[] = array( 'k' => 'promote', 'text' => $text, 'src' => __( 'Zones', 'zorderz' ) );
		}
		if ( ! empty( $c['assumed'] ) ) {
			/* translators: %s: a place */
			$list[] = array( 'k' => 'place', 'text' => sprintf( __( 'The road map does not say whose street this is. It is taken to be in %s, as Settings says: make sure.', 'zorderz' ), $c['rule']['name'] ), 'src' => __( 'Settings', 'zorderz' ) );
		}
		$list[] = array( 'k' => 'curb', 'text' => __( 'When you get there: no painted curb or sign against parking, no hydrant, and no driveway in the way.', 'zorderz' ), 'src' => '' );
		return array_values( array_filter( $list ) );
	}

	private static function reason_entrance( array $c ) {
		$homes = self::count( $c['pass'] );
		$major = '' !== $c['major'] ? $c['major'] : __( 'the main road', 'zorderz' );
		if ( count( $c['subs'] ) >= 2 ) {
			/* translators: 1: how many subdivisions, 2: how many homes */
			$text = sprintf( __( 'The way in and out for %1$d subdivisions: about %2$s homes drive past here.', 'zorderz' ), count( $c['subs'] ), $homes );
		} elseif ( $c['at_entry'] ) {
			/* translators: 1: a road, 2: how many homes */
			$text = sprintf( __( 'Just inside the entrance from %1$s: about %2$s homes drive past here on their way out.', 'zorderz' ), $major, $homes );
		} else {
			/* translators: 1: how many homes, 2: a road, 3: a distance */
			$text = sprintf( __( 'About %1$s homes drive past here on their way to %2$s, about %3$s away by road.', 'zorderz' ), $homes, $major, ZRP_Mkt::far( self::from_entrance( $c ) ) );
		}
		return array( 'k' => 'entrance', 'text' => $text, 'src' => __( 'Road map and home counts', 'zorderz' ) );
	}

	private static function reason_school( array $c, array $set ) {
		$s   = $c['school'];
		$src = ZRP_Schools::source_label();
		if ( isset( $c['schools_ok'] ) && ! $c['schools_ok'] ) {
			$text = __( 'The school map did not answer: schools were not checked here.', 'zorderz' );
		} elseif ( ! $s ) {
			/* translators: %s: a distance */
			$text = sprintf( __( 'No school within %s of this spot.', 'zorderz' ), ZRP_Mkt::far( ZRP_Spots::SCHOOL_M ) );
		} elseif ( ! empty( $set['stay']['weekend'] ) ) {
			/* translators: 1: a school, 2: a distance */
			$text = sprintf( __( 'No school traffic at the weekend (%1$s is %2$s away).', 'zorderz' ), $s['name'], ZRP_Mkt::far( $s['m'] ) );
		} elseif ( $s['pass'] >= 20 ) {
			/* translators: 1: a school, 2: a distance, 3: how many homes */
			$text = sprintf( __( '%1$s is %2$s from here: for about %3$s homes the way to it runs past this spot, twice a day on school days.', 'zorderz' ), $s['name'], ZRP_Mkt::far( $s['m'] ), self::count( $s['pass'] ) );
			if ( ! self::days_off_stated() ) {
				$text .= ' ' . __( 'Days without school are not set in Doorhangers yet.', 'zorderz' );   // breaks differ from place to place: said, never guessed
			}
		} else {
			/* translators: 1: a school, 2: a distance */
			$text = sprintf( __( '%1$s is %2$s from here.', 'zorderz' ), $s['name'], ZRP_Mkt::far( $s['m'] ) );
		}
		return array( 'k' => 'school', 'text' => $text, 'src' => '' !== $src ? $src : __( 'School map', 'zorderz' ) );
	}

	/** Has the business said which days have no school? */
	private static function days_off_stated() { return class_exists( 'ZDH_Walk_Rules' ) && ! empty( ZDH_Walk_Rules::get()['closed'] ); }

	/** The trailer's own parkings near here, and door hangers on this street. */
	private static function reason_fresh( array $c ) {
		$here = is_array( $c['trailer_here'] ?? null ) ? $c['trailer_here'] : array();
		if ( isset( $here['booked'] ) ) {
			/* translators: %s: a day */
			$text = sprintf( __( 'Already booked near here for %s.', 'zorderz' ), $here['booked'] );
		} elseif ( isset( $here['days'] ) ) {
			$n    = (int) $here['days'];
			/* translators: %d: days */
			$text = 0 === $n ? __( 'The trailer was parked near here today.', 'zorderz' ) : sprintf( _n( 'The trailer was parked near here %d day ago.', 'The trailer was parked near here %d days ago.', $n, 'zorderz' ), $n );
		} else {
			$text = __( 'No trailer here yet.', 'zorderz' );
		}
		$hung = (string) ( $c['hung'][ $c['key'] ] ?? '' );
		if ( '' === $hung ) {
			return array( 'k' => 'fresh', 'text' => $text, 'src' => __( 'Route Planner', 'zorderz' ) );
		}
		$n = max( 0, (int) round( ( strtotime( ZRP_Plan::today() . ' 12:00:00 UTC' ) - strtotime( $hung . ' 12:00:00 UTC' ) ) / 86400 ) );
		/* translators: 1: a street, 2: days */
		$text .= ' ' . ( 0 === $n ? sprintf( __( 'Door hangers went on %s today.', 'zorderz' ), $c['street'] ) : sprintf( _n( 'Door hangers went on %1$s %2$d day ago.', 'Door hangers went on %1$s %2$d days ago.', $n, 'zorderz' ), $c['street'], $n ) );
		return array( 'k' => 'fresh', 'text' => $text, 'src' => __( 'Doorhangers', 'zorderz' ) );
	}

	private static function reason_weather( array $d ) {
		$limit = ZRP_Weather::wind( self::settings()['gust'] );
		$src   = 'Open-Meteo';
		if ( '' !== $d['day'] ) {
			$a    = $d['day'];
			$b    = substr( $d['end'], 0, 10 );
			$on   = ZRP_Mkt::day_words( ZRP_Mkt::local_ts( $a . ' 12:00' ) );
			/* translators: 1: the first day of a stay, 2: the last */
			$span = $b > $a ? sprintf( __( '%1$s to %2$s', 'zorderz' ), $on, ZRP_Mkt::day_words( ZRP_Mkt::local_ts( $b . ' 12:00' ) ) ) : $on;
			/* translators: 1: a day or days, 2: a wind speed, 3: another */
			$text = sprintf( __( '%1$s: gusts up to %2$s (the limit for the sign is %3$s).', 'zorderz' ), $span, ZRP_Weather::wind( (int) $d['gust'] ), $limit );
			if ( ! empty( $d['stale'] ) ) {
				/* translators: %s: a time */
				$text .= ' ' . sprintf( __( 'From the forecast read %s: the weather service did not answer just now.', 'zorderz' ), ZRP_Mkt::words( (int) $d['stale'] ) );
			}
		} elseif ( 'gusts' === $d['why'] ) {
			/* translators: 1: days, 2: a wind speed */
			$text = sprintf( __( 'Every day in the next %1$d has gusts over %2$s during the stay.', 'zorderz' ), self::DAYS, $limit );
		} elseif ( 'no forecast' === $d['why'] ) {
			$text = __( 'No forecast for these days yet.', 'zorderz' );
		} elseif ( 'forecast down' === $d['why'] ) {
			$text = __( 'The forecast could not be read just now.', 'zorderz' );
		} elseif ( 'no school day' === $d['why'] ) {
			/* translators: %d: days */
			$text = sprintf( __( 'No school day in the next %d days.', 'zorderz' ), self::DAYS );
			$src  = __( 'Doorhangers', 'zorderz' );
		} else {
			return null;
		}
		return array( 'k' => 'weather', 'text' => $text, 'src' => $src );
	}

	/** Why there is no day, on the card where its button would be. */
	private static function no_day_words( $why ) {
		switch ( $why ) {
			case 'gusts':
				/* translators: %d: days */
				return sprintf( __( 'No good day in the next %d (gusts)', 'zorderz' ), self::DAYS );
			case 'no school day':
				/* translators: %d: days */
				return sprintf( __( 'No school day in the next %d', 'zorderz' ), self::DAYS );
			case 'banned':
				return __( 'No hour its rules allow', 'zorderz' );
			case 'forecast down':
				return __( 'The forecast could not be read', 'zorderz' );
		}
		return __( 'No forecast yet', 'zorderz' );
	}

	/** Why a spot is shown and not offered, in words; '' for one that is. */
	private static function off_words( array $rule ) {
		if ( $rule['bookable'] ) {
			return '';
		}
		if ( 'unknown' === $rule['why'] ) {
			return __( 'Not offered: it is not known whose rules hold here.', 'zorderz' );
		}
		if ( $rule['wait'] ) {
			/* translators: %s: a place */
			return sprintf( __( 'Waits until the rules of %s are read.', 'zorderz' ), $rule['name'] );
		}
		if ( 'not_read' === $rule['street'] ) {
			/* translators: %s: a place */
			return sprintf( __( 'Not offered: nobody has read the rules of %s yet. An administrator can write them in, or let the Ai read them (Zorderz → Route Planner).', 'zorderz' ), $rule['name'] );
		}
		/* translators: %s: a place */
		return sprintf( __( 'Not offered: the rules of %s are not clear on this.', 'zorderz' ), $rule['name'] );
	}

	/** One spot as its card shows it. Everything on a card comes from here. */
	public static function card( array $c, array $set, $n ) {
		$s    = $c['spot'];
		$d    = $c['day'];
		$rule = $c['rule'];
		if ( $c['at_entry'] && '' !== $c['major'] ) {
			/* translators: %s: a road */
			$at = sprintf( __( 'just inside the entrance from %s', 'zorderz' ), $c['major'] );
		} elseif ( '' !== $c['cross'] ) {
			/* translators: %s: a street */
			$at = sprintf( __( 'near %s', 'zorderz' ), $c['cross'] );
		} elseif ( '' !== $c['major'] ) {
			/* translators: 1: a distance, 2: a road */
			$at = sprintf( __( 'about %1$s in from %2$s', 'zorderz' ), ZRP_Mkt::far( self::from_entrance( $c ) ), $c['major'] );
		} else {
			$at = '';
		}
		$when   = '' !== $d['day'] ? self::when( $d['day'], $d['start'] ) : '';
		/* translators: %s: a day and a time */
		$button = '' !== $when ? sprintf( __( 'Do it · %s', 'zorderz' ), $when ) : self::no_day_words( $d['why'] );
		$under  = (string) $d['cut'];
		if ( '' !== $when ) {
			$end   = substr( $d['end'], 0, 10 );
			$hour  = (int) substr( $d['end'], 11, 2 );
			/* translators: %s: a time of day */
			$back  = $end === $d['day'] ? sprintf( __( 'back by %s', 'zorderz' ), ZRP_Mkt::clock( ZRP_Mkt::local_ts( $d['end'] ) ) )
				/* translators: %s: a day and a time */
				: sprintf( __( 'back %s', 'zorderz' ), self::when( $end, $hour ) );
			$under = implode( ' · ', array_filter( array( $back . ( '' !== $under ? ' (' . $under . ')' : '' ), $d['schools'] ? __( 'before the school run', 'zorderz' ) : '' ), 'strlen' ) );
		}
		$sides = array( 'north' => __( 'the north side', 'zorderz' ), 'east' => __( 'the east side', 'zorderz' ), 'south' => __( 'the south side', 'zorderz' ), 'west' => __( 'the west side', 'zorderz' ) );
		$zone  = $c['zone'] ?? null;
		return array(
			'n'           => (int) $n,
			'id'          => $c['area']['key'] . '-' . (int) $c['edge'],
			'title'       => $c['street'] . ( '' !== $at ? ', ' . $at : '' ),
			'at'          => $at,
			'side'        => $sides[ $s['side'] ] ?? '',
			'score'       => (int) $c['score'],
			'lat'         => $s['lat'],
			'lng'         => $s['lng'],
			'street'      => $c['street'],
			'area'        => array( 'name' => $c['area']['name'], 'town' => $c['area']['town'], 'zip' => $c['area']['zip'] ),
			'reasons'     => self::reasons( $c, $set ),
			'rule'        => ZRP_Rules::out( $rule ) + array( 'assumed' => ! empty( $c['assumed'] ) ),
			'state'       => $rule['bookable'] ? ( '' !== $when ? 'ready' : 'no_day' ) : ( $rule['wait'] ? 'reading' : 'unclear' ),
			'off'         => self::off_words( $rule ),
			'button'      => $button,
			'when'        => $when,
			'under'       => $under,
			'why'         => (string) $d['why'],
			'day'         => $d['day'],
			'start'       => (int) $d['start'],
			'hours'       => (int) $d['hours'],
			'clear'       => ZRP_Mkt::far( $s['end_m'] ),
			'pass'        => (int) $c['pass'],
			'subs'        => count( $c['subs'] ),
			'school'      => $c['school'],
			'street_view' => 'https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=' . rawurlencode( $s['lat'] . ',' . $s['lng'] ) . '&heading=' . (int) $s['heading'],
			'parts'       => $c['parts'],
			'sign'        => (string) ( $c['sign'] ?? $set['sign'] ),
			'zone'        => $zone ? array( 'id' => $zone['id'], 'name' => $zone['name'], 'team' => $zone['team'], 'promote' => class_exists( 'ZRP_Zones' ) ? (string) ZRP_Zones::promotes( $zone ) : '' ) : null,
		);
	}

	/* ------------------------------------------------------------------ the page */

	/** Has the front something of the business's to offer: a trailer that is on, or what another part of the app adds (zrp_front_offers)? */
	public static function offers( $uid ) {
		return (bool) ZRP_Mkt::trailers( true ) || (bool) apply_filters( 'zrp_front_offers', false, (int) $uid );
	}

	/** Can spots be found: the road map, and a neighbourhood ranker or a focus zone to look in? */
	public static function ready( $uid ) {
		return class_exists( 'ZDZ_Capabilities' ) && ZDZ_Capabilities::get( self::VERB_ROADS ) && ( ZRP_Plan::ranker_ready() || self::focus_zones( self::zones( (int) $uid ) ) );
	}

	/** The page's first answer: what the front needs before anything is pressed. Not there when the front has nothing to offer. */
	public static function filter_boot( $out, $uid ) {
		$out = is_array( $out ) ? $out : array();
		$uid = (int) $uid;
		if ( ! self::offers( $uid ) ) {
			return $out;
		}
		$out['trailer'] = array(
			'park'    => ZRP_Mkt::trailers( true ) ? 1 : 0,
			'ready'   => self::ready( $uid ) ? 1 : 0,
			'rules'   => ZRP_Rules::may_read() ? 1 : 0,
			'schools' => '' !== ZRP_Schools::source() ? 1 : 0,
			'says'    => self::front_says( $uid ),
			'set'     => self::last( $uid ),
			'signs'   => ZRP_Trailer_Ask::signs(),
			'booking' => class_exists( 'ZRP_Book' ) && ZRP_Book::ready() ? 1 : 0,
			'zones'   => class_exists( 'ZRP_Zones' ) ? ZRP_Zones::boot( $uid ) : array( 'on' => 0, 'list' => array(), 'team' => 0 ),
			'yard'    => class_exists( 'ZRP_Sign_Find' ) ? ZRP_Sign_Find::boot( $uid ) : array( 'on' => 0 ),
		);
		return $out;
	}

	public static function scripts( $deps, $uid ) {
		$deps = is_array( $deps ) ? $deps : array();
		if ( self::offers( (int) $uid ) ) {
			wp_enqueue_style( 'zrp-trailer', ZRP_URL . 'assets/trailer.css', array( 'zrp-app' ), ZRP_VERSION );
			wp_enqueue_script( 'zrp-trailer', ZRP_URL . 'assets/trailer.js', array(), ZRP_VERSION, true );
			$deps[] = 'zrp-trailer';
		}
		return $deps;
	}
}
