<?php
/**
 * ZRP_Sign_Find -- Place yard signs: the corners to put them at, Do it for a drop of them, and placing them pin to pin.
 *
 *   FIND    one tap (last time's settings) or one sentence ("six yard signs in Exampleton for two weeks"). The areas are found
 *           as Park the trailer finds them, focus zones first, and their roads read by trailer/area. Then signs/pick: a corner
 *           where a neighbourhood street meets a busier road or another street, the sign a little way in from it, past what
 *           drivers have to see, on a side where its place's rules let one stand. Corners are scored; they keep spread() metres
 *           from each other and from every sign of ours that stands or is booked; none is in a Keep out; a focus zone's come
 *           first; and no more are offered than the design has free.
 *   RULES   (ZRP_Sign_Rules) allowed, or no rule found against it, and no permit asked for: offered. Not allowed, or the
 *           design bigger than the place's limit: left out, and said. Being read: shown, and it unlocks by itself. Not clear,
 *           not read, or a permit asked for: shown last and never booked.
 *   DO IT   one press books the pins shown: a drop of signs for one day, a planned sign for each pin. The page sends the pins'
 *           ids alone; what they stand for was kept here. Each rule, size, zone and distance is checked again, and the stock
 *           and what was booked meanwhile under one lock. A booked pin holds a sign of the stock from that moment.
 *   PLACE   Start makes the drop out and opens the camera. A photo at a pin places that sign; one away from every pin adds a
 *           sign. From the evening of its day the pins left ask to be placed or left off.
 *
 * Homes near the corners, and what a homeowner said, are ZRP_Sign_Homes. A drop is a log like any other (ZRP_Mkt) and its booking
 * one like a trailer's (ZRP_Book): there is no table here. The finder is off until a yard sign is on the list, since without one
 * there is no size to hold against a place's limit.
 *
 * WHO. Anyone who may log yard signs; for someone else, whoever ZRP_Book lets book for others. Never the shared device or an
 * account in Privacy View.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Sign_Find {

	const PIN_M        = 25;     // a photo this close to a corner's pin places that sign
	const HOME_PIN_M   = 50;     // and this close to a home's: the pin is the house's point on the map, the sign is on its lawn
	const HOME_CLEAR_M = 75;     // a home and a corner of one drop are at least this far apart: no photo is within reach of both
	const HALF_M       = 0.3;    // half a sign's width
	const WAIT_S       = 7200;   // a photo posted from the camera this recently may still land
	const MAX_ASK      = 15;     // signs in one search
	const SPARES       = 3;      // corners kept beside them, for "Not this one"
	const MOVE_DAYS    = 7;      // a drop is booked for a day this close, or moved to one
	const COVER_DAYS   = 30;     // a sign of ours this recent makes a corner less fresh
	const HUNG_DAYS    = 14;     // so do door hangers this recent on its street, half as much
	const META_LAST    = 'zrp_signs_last';

	// starting values; a business sets its own (Settings for the spacing, a filter for each of the others)
	const SPREAD_M = 300;
	const COUNT    = 6;
	const METRES   = array( 'in' => 10.0, 'curb' => 7.5, 'cover' => 400.0, 'home_near' => 250.0, 'home_gap' => 100.0 );
	const HOURS    = array( 'start' => 9, 'last' => 17, 'evening' => 18 );
	const WEIGHTS  = array( 'homes' => 35, 'stop' => 15, 'fit' => 20, 'fresh' => 15, 'schools' => 10, 'near' => 5 );

	/** ours(), read once per request; a booking clears it. */
	public static $ours = null;

	/* ------------------------------------------------------------------ setting up */

	public static function hook() {
		add_action( 'zrp_rest_routes', array( __CLASS__, 'routes' ) );
		add_filter( 'zrp_front_offers', array( __CLASS__, 'front_offers' ), 10, 2 );
		add_filter( 'zrp_script_deps', array( __CLASS__, 'scripts' ), 20, 2 );
		add_filter( 'zrp_default_settings', array( __CLASS__, 'default_settings' ) );
		add_filter( 'zrp_clean_settings', array( __CLASS__, 'clean_settings' ) );
	}

	/** $may: the app's own permission (signed in, holds the app, never the shared device or an account in Privacy View). */
	public static function routes( $may ) {
		$add = function ( $path, $cb, $perm ) { register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . $path, array( 'methods' => 'POST', 'callback' => $cb, 'permission_callback' => $perm ) ); };
		$log = array( 'ZRP_Mkt', 'may_rest' );
		$add( '/signs/ask', array( __CLASS__, 'rest_ask' ), $may );
		$add( '/signs/pick', array( __CLASS__, 'rest_pick' ), $may );
		$add( '/signs/book', ZRP_Events::wrap( array( __CLASS__, 'rest_book' ) ), $log );
		$add( '/mkt/(?P<id>\d+)/leave', ZRP_Events::wrap( array( __CLASS__, 'rest_leave' ) ), $log );
	}

	/** Every part the finder uses is there, and the tables hold a booking. */
	public static function ready() {
		return ZRP_Book::ready() && class_exists( 'ZRP_Trailer' ) && class_exists( 'ZRP_Trailer_Ask' ) && class_exists( 'ZRP_Spots' ) && class_exists( 'ZRP_Schools' ) && class_exists( 'ZRP_Sign_Rules' );
	}

	/** Is Place yard signs there for this person: the finder, and a yard sign on the list? */
	public static function on( $uid ) { return self::ready() && ZRP_Mkt::may_log( (int) $uid ) && (bool) ZRP_Signs::designs( true ); }

	/** zrp_front_offers: the front has yard signs to place, with or without a trailer. */
	public static function front_offers( $yes, $uid = 0 ) { return (bool) $yes || self::on( $uid ); }

	public static function default_settings( $d ) { return array_merge( is_array( $d ) ? $d : array(), array( 'sign_spread_m' => self::SPREAD_M ) ); }

	public static function clean_settings( $s ) {
		$s                  = is_array( $s ) ? $s : array();
		$m                  = is_numeric( $s['sign_spread_m'] ?? null ) ? (int) $s['sign_spread_m'] : self::SPREAD_M;
		$s['sign_spread_m'] = max( 100, min( 2000, $m ) );
		return $s;
	}

	/** Yard signs stand at least this many metres apart. */
	public static function spread() { return (int) self::clean_settings( zrp_get_settings() )['sign_spread_m']; }

	/**
	 * A distance the finder works with, in metres: in (a sign stands this far in from the edge of the street it meets), curb (and
	 * this far from its own street's middle), cover (a sign of ours this close makes a corner less fresh), home_near (a home this
	 * close to a corner is offered with it; Jobs looks no farther than 400), home_gap (and not with a sign of ours this close). A
	 * business sets its own with the filter zrp_sign_metres; each is held between 1 and 5000.
	 */
	public static function metres( $what ) {
		$m = apply_filters( 'zrp_sign_metres', self::METRES );
		$v = is_array( $m ) && is_numeric( $m[ $what ] ?? null ) ? (float) $m[ $what ] : (float) self::METRES[ $what ];
		return max( 1.0, min( 5000.0, $v ) );
	}

	/**
	 * The hours of a drop: start (booked for this hour), last (today only before it), evening (from it the pins left ask to be
	 * placed or left off). A business sets its own with the filter zrp_sign_hours.
	 */
	public static function hours() {
		$h     = apply_filters( 'zrp_sign_hours', self::HOURS );
		$h     = array_merge( self::HOURS, is_array( $h ) ? array_filter( array_intersect_key( $h, self::HOURS ), 'is_numeric' ) : array() );
		$start = max( 0, min( 21, (int) $h['start'] ) );
		$last  = max( $start + 1, min( 22, (int) $h['last'] ) );
		return array( 'start' => $start, 'last' => $last, 'evening' => max( $last, min( 23, (int) $h['evening'] ) ) );
	}

	/** What each part of a corner's score weighs. A business sets its own with the filter zrp_sign_weights. */
	public static function weights() {
		$w = apply_filters( 'zrp_sign_weights', self::WEIGHTS );
		$o = array();
		foreach ( self::WEIGHTS as $k => $v ) {
			$o[ $k ] = is_array( $w ) && is_numeric( $w[ $k ] ?? null ) ? max( 0.0, (float) $w[ $k ] ) : (float) $v;
		}
		return $o;
	}

	private static function err( $code, $msg, $status = 400 ) { return new WP_Error( $code, $msg, array( 'status' => $status ) ); }

	private static function again( $why, $code, $status = 409 ) {
		return self::err( $code, $why . ' ' . __( 'Press Place yard signs again.', 'zorderz' ), $status );
	}

	/* ------------------------------------------------------------------ last time's settings, and their words */

	/** "4 weeks", "10 days". */
	public static function stay_words( $days ) {
		$d = max( 1, (int) $days );
		return 0 === $d % 7
			/* translators: %d: weeks */
			? sprintf( _n( '%d week', '%d weeks', intdiv( $d, 7 ), 'zorderz' ), intdiv( $d, 7 ) )
			/* translators: %d: days */
			: sprintf( _n( '%d day', '%d days', $d, 'zorderz' ), $d );
	}

	/** A whole number the way the business writes it: "1,200". */
	private static function count_words( $n ) {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'number' ) ? (string) ZDZ_Business_Profile::number( (int) $n, 0 ) : number_format( (int) $n );
	}

	/** "6 signs". */
	private static function signs_words( $n ) {
		/* translators: %d: how many signs */
		return sprintf( _n( '%d sign', '%d signs', (int) $n, 'zorderz' ), (int) $n );
	}

	/** A design's name as the business wrote it. */
	public static function design_name( $key ) { return (string) ( ZRP_Signs::designs()[ (string) $key ]['name'] ?? __( 'yard sign', 'zorderz' ) ); }

	private static function focus( array $zs ) { return array_values( array_filter( $zs, function ( $z ) { return 'focus' === $z['kind']; } ) ); }

	/** The longest a search asks a sign to stay: as long as the business leaves one out anywhere but at a home. */
	private static function max_days() { return ZRP_Mkt::sign_days( false ); }

	/** What the big button runs: this person's last settings; else a few signs for as long as signs stay, of the design they used last. */
	public static function last( $uid ) {
		$uid = (int) $uid;
		$m   = get_user_meta( $uid, self::META_LAST, true );
		$m   = is_array( $m ) ? $m : array();
		$w   = is_array( $m['where'] ?? null ) ? $m['where'] : array();
		$out = array(
			'count'  => max( 1, min( self::MAX_ASK, (int) ( $m['count'] ?? self::COUNT ) ) ),
			'design' => ZRP_Signs::pick( $uid, is_string( $m['design'] ?? null ) ? $m['design'] : '' ),
			'where'  => array( 'kind' => '', 'text' => '' ),
			'days'   => max( 1, min( self::max_days(), (int) ( $m['days'] ?? self::max_days() ) ) ),
			'near'   => self::near_kinds( $m['near'] ?? array() ),
		);
		if ( in_array( $w['kind'] ?? null, array( 'zip', 'place' ), true ) ) {
			$out['where'] = array( 'kind' => $w['kind'], 'text' => mb_substr( sanitize_text_field( (string) ( $w['text'] ?? '' ) ), 0, 80 ) );
		} elseif ( 'zone' === ( $w['kind'] ?? '' ) ) {
			$z = ZRP_Zones::pick( self::focus( ZRP_Zones::visible( $uid ) ), (int) ( $w['zone'] ?? 0 ) );   // while it is still there, and still a focus zone
			if ( $z ) {
				$out['where'] = ZRP_Zones::where_of( $z );
			}
		}
		return $out;
	}

	/** What corners may be asked to be near: schools alone, where the site has a map of them. */
	private static function near_kinds( $v ) { return is_array( $v ) && in_array( 'schools', $v, true ) && class_exists( 'ZRP_Schools' ) && '' !== ZRP_Schools::source() ? array( 'schools' ) : array(); }

	/** "6 signs · Exampleton · 4 weeks · Corner sign"; with no place set, a person's focus zones come first, and it says so. */
	public static function says( array $set, $uid = 0 ) {
		$where = (string) $set['where']['text'];
		if ( '' !== $where && 'zone' === $set['where']['kind'] ) {
			$where = ZRP_Zones::label( $where );
		} elseif ( '' === $where && $uid && self::focus( ZRP_Zones::visible( (int) $uid ) ) ) {
			$where = __( 'focus zones', 'zorderz' );
		}
		return implode( ' · ', array_filter( array( self::signs_words( $set['count'] ), $where, self::stay_words( $set['days'] ), $set['near'] ? __( 'near schools', 'zorderz' ) : '', self::design_name( $set['design'] ) ), 'strlen' ) );
	}

	/** What the front needs before anything is pressed: whether the finder is there, and the big button's words. */
	public static function boot( $uid ) {
		$uid = (int) $uid;
		if ( ! self::on( $uid ) ) {
			return array( 'on' => 0 );
		}
		$set = self::last( $uid );
		return array(
			'on'      => 1,
			'ready'   => ZRP_Trailer::ready( $uid ) ? 1 : 0,
			'says'    => self::says( $set, $uid ),
			'set'     => $set,
			'most'    => array( 'count' => self::MAX_ASK, 'days' => self::max_days() ),
			'schools' => '' !== ZRP_Schools::source() ? 1 : 0,
			'rules'   => ZRP_Sign_Rules::may_read() ? 1 : 0,
			'designs' => self::designs_out(),
			'people'  => self::people( $uid ),
		);
	}

	/** The page's script and its look, for whoever has the big button. It draws in the front that trailer.js draws. */
	public static function scripts( $deps, $uid = 0 ) {
		$deps = is_array( $deps ) ? $deps : array();
		if ( self::on( (int) $uid ) ) {
			wp_enqueue_style( 'zrp-signs', ZRP_URL . 'assets/signs.css', array( 'zrp-app' ), ZRP_VERSION );
			wp_enqueue_script( 'zrp-signs', ZRP_URL . 'assets/signs.js', array(), ZRP_VERSION, true );
			$deps[] = 'zrp-signs';
		}
		return $deps;
	}

	/** The big button's words as they are now; '' where this person has no such button. */
	public static function front_says( $uid ) { return self::on( (int) $uid ) ? self::says( self::last( (int) $uid ), (int) $uid ) : ''; }

	/** The day it is on the site's own clock, and the hour. */
	private static function today() { return ZRP_Mkt::local( ZRP_Mkt::now(), 'Y-m-d' ); }
	private static function hour() { return (int) ZRP_Mkt::local( ZRP_Mkt::now(), 'G' ); }

	/** The yard signs on the list, with how many are free (null: no limit). */
	public static function designs_out() {
		$st  = ZRP_Signs::stock();
		$out = array();
		foreach ( ZRP_Signs::designs( true ) as $k => $d ) {
			$out[] = array( 'key' => (string) $k, 'name' => $d['name'], 'free' => $st[ $k ]['free'] ?? null );
		}
		return $out;
	}

	/** The people a booker may book a drop for: everyone who may log yard signs. [ { id, who: initials, name, me } ], at most 60. */
	public static function people( $uid ) {
		$out = array();
		if ( ! ZRP_Book::may_book_for_others( $uid ) || ! function_exists( 'get_users' ) ) {
			return $out;
		}
		$everybody = (array) get_users( array( 'number' => 300, 'orderby' => 'display_name', 'fields' => array( 'ID', 'display_name' ) ) );
		if ( function_exists( 'zdz_people_ready' ) ) {
			zdz_people_ready( $everybody );
		}
		foreach ( $everybody as $u ) {
			$id = is_object( $u ) ? (int) $u->ID : 0;
			if ( $id > 0 && count( $out ) < 60 && ZRP_Mkt::may_log( $id ) ) {
				$out[] = array( 'id' => $id, 'who' => ZRP_Mkt::initials( $id ), 'name' => mb_substr( (string) $u->display_name, 0, 60 ), 'me' => $id === (int) $uid );
			}
		}
		return $out;
	}

	/**
	 * The design a sentence names: by two words in a row of its name ("four corner signs"); by the name on it; or by a word of that
	 * name that no other name on the list has, said right before "signs" or "ones" (of Model Lamps and Sample Lamps, "the Model
	 * signs"), so a street or a town of that name is not taken for it. A name that two of them carry names neither. "Yard sign"
	 * and "lawn sign" are said of every one of them, so they name none; ''.
	 */
	public static function design_said( $text ) {
		$words  = function ( $s ) { return array_map( function ( $w ) { return mb_strlen( $w ) > 3 ? rtrim( $w, 's' ) : $w; }, (array) preg_split( '/[^\pL\pN]+/u', mb_strtolower( (string) $s ), -1, PREG_SPLIT_NO_EMPTY ) ); };
		$said   = ' ' . implode( ' ', $words( $text ) ) . ' ';
		$brands = array();
		foreach ( ZRP_Signs::designs( true ) as $k => $d ) {
			$name = array_values( array_filter( $words( $d['name'] ), function ( $w ) { return mb_strlen( $w ) >= 3 && ! is_numeric( $w ); } ) );
			for ( $i = 1; $i < count( $name ); $i++ ) {
				$pair = $name[ $i - 1 ] . ' ' . $name[ $i ];
				if ( ! in_array( $pair, array( 'yard sign', 'lawn sign' ), true ) && false !== mb_strpos( $said, ' ' . $pair . ' ' ) ) {
					return (string) $k;
				}
			}
			$brands[ $k ] = array_diff( $words( $d['brand'] ), array( 'company', 'co', 'inc', 'llc', 'ltd' ) );
		}
		$named = array();
		foreach ( $brands as $k => $brand ) {
			$whole = implode( ' ', $brand );
			$hit   = mb_strlen( $whole ) >= 3 && false !== mb_strpos( $said, ' ' . $whole . ' ' );
			foreach ( $hit ? array() : $brand as $w ) {
				$alone = mb_strlen( $w ) >= 3 && 1 === count( array_filter( $brands, function ( $b ) use ( $w ) { return in_array( $w, $b, true ); } ) );
				$hit   = $hit || ( $alone && preg_match( '/ ' . preg_quote( $w, '/' ) . ' (?:(?:yard|lawn) )?(?:sign|one) /u', $said ) );
			}
			if ( $hit ) {
				$named[] = (string) $k;
			}
		}
		return 1 === count( $named ) ? $named[0] : '';
	}

	/* ------------------------------------------------------------------ POST signs/ask */

	/** One text the page sent; '' for anything that is not text. */
	private static function text( WP_REST_Request $req, $key ) {
		$v = $req->get_param( $key );
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	public static function rest_ask( WP_REST_Request $req ) {
		$text = self::text( $req, 'text' );
		return self::ask( $req, '' !== $text && self::ready() ? ZRP_Trailer_Ask::read( $text, self::today() ) : null );
	}

	/**
	 * The search: what was asked and the areas to read, kept half an hour for this person. $read: the sentence, read; trailer/ask
	 * hands a sentence about yard signs here too.
	 */
	public static function ask( WP_REST_Request $req, $read = null ) {
		$uid = get_current_user_id();
		if ( ! self::ready() ) {
			return self::not_ready();
		}
		if ( ! ZRP_Signs::designs( true ) ) {
			return self::err( 'no_designs', __( 'No yard sign is on the list yet. An owner or an administrator adds it.', 'zorderz' ), 409 );
		}
		$zs    = ZRP_Zones::visible( $uid );
		$notes = array();
		$set   = self::asked( $req, $uid, $read, $zs, $notes );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
		$found = ZRP_Trailer::find_areas( $uid, $set['where'], $zs, $notes );
		if ( is_wp_error( $found ) ) {
			return 'no_ranker' === $found->get_error_code() ? self::err( 'no_ranker', __( 'Finding corners for yard signs needs the Charts app with its hub connected, or a focus zone on the map.', 'zorderz' ), 503 ) : $found;
		}
		$zone = $found['zone'];
		$from = self::text( $req, 'from' );
		$from = preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $from ) ? $from : ( $read ? (string) $read['from'] : '' );   // day_for() holds it to the days a drop may be booked for
		$id   = strtolower( wp_generate_password( 12, false, false ) );
		set_transient( 'zrp_tr_' . $id, array( 'uid' => (int) $uid, 'mode' => 'signs', 'set' => $set, 'areas' => $found['areas'], 'from' => $from, 'today' => self::today(), 'at' => time(), 'zone' => $zone ? $zone['id'] : 0 ), ZRP_Trailer::ASK_S );
		update_user_meta( (int) $uid, self::META_LAST, wp_slash( $set ) );

		// the rules of the places the search names are read as early as this
		$named = array_column( $found['areas'], 'town' );
		if ( $zone ) {
			$named[] = $zone['city'];
		} elseif ( 'place' === $set['where']['kind'] ) {
			$named[] = $set['where']['text'];
		}
		$rules = ZRP_Sign_Rules::early( array_map( array( 'ZRP_Sign_Rules', 'jur_of_place' ), $named ) );
		return rest_ensure_response( array(
			'ok'      => true,
			'route'   => 'signs',
			'ask'     => $id,
			'set'     => $set,
			'says'    => self::says( $set, $uid ),
			'from'    => $from,
			'read'    => $read,
			'areas'   => array_map( function ( $a ) { return array_intersect_key( $a, array_flip( array( 'key', 'name', 'town', 'zip', 'center', 'box' ) ) ) + array( 'zone' => (int) ( $a['zone'] ?? 0 ) ); }, $found['areas'] ),
			'notes'   => $notes,
			'rules'   => $rules,
			'waiting' => ZRP_Trailer::waiting( $rules ),
			'designs' => self::designs_out(),
			'zones'   => array_map( function ( $z ) { return array( 'id' => $z['id'], 'name' => $z['name'], 'team' => $z['team'] ); }, self::focus( $zs ) ),
		) );
	}

	private static function not_ready() { return self::err( 'not_ready', __( 'Placing yard signs is not ready on this site yet. Reload the page in a moment.', 'zorderz' ), 503 ); }

	/** This search's settings: last time's, with what the sentence said over them and a chip that was pressed over both; or a WP_Error. */
	private static function asked( WP_REST_Request $req, $uid, $read, array $zs, array &$notes ) {
		$set   = self::last( $uid );
		$text  = self::text( $req, 'text' );
		$heard = $read ? $read['heard'] : array();
		if ( $read ) {
			$set['count'] = ! empty( $heard['sign_count'] ) ? (int) $read['sign_count'] : $set['count'];
			$set['days']  = ! empty( $heard['sign_days'] ) ? (int) $read['sign_days'] : $set['days'];
			$set['where'] = ! empty( $heard['where'] ) ? $read['where'] : $set['where'];
			$set['near']  = in_array( 'schools', $read['near'], true ) ? array( 'schools' ) : ( in_array( 'schools', $read['not_near'], true ) ? array() : $set['near'] );
			$said         = self::design_said( $text );
			$zone         = $zs ? ZRP_Zones::named( $zs, ! empty( $heard['where'] ) ? (string) $read['where']['text'] : '', $text ) : null;   // a focus zone's name in the sentence is that zone
			if ( '' !== $said ) {
				$set['design'] = $said;
			}
			if ( $zone ) {
				$set['where'] = ZRP_Zones::where_of( $zone );
			}
			if ( (int) $read['sign_count_said'] > self::MAX_ASK ) {
				/* translators: %d: how many signs */
				$notes[] = sprintf( __( 'One search places at most %d signs.', 'zorderz' ), self::MAX_ASK );
			}
			if ( $read['near_unsupported'] ) {
				$kinds   = array( 'shopping' => __( 'shopping', 'zorderz' ), 'parks' => __( 'parks', 'zorderz' ), 'churches' => __( 'churches', 'zorderz' ), 'busy roads' => __( 'busy roads', 'zorderz' ) );
				/* translators: %s: what was heard ("shopping, parks") */
				$notes[] = sprintf( __( 'Heard %s. The app has no map of that yet, so it looked for the corners most homes drive past.', 'zorderz' ), implode( ', ', array_map( function ( $k ) use ( $kinds ) { return $kinds[ $k ] ?? $k; }, $read['near_unsupported'] ) ) );
			}
		}
		// a chip pressed: exactly what it says
		if ( is_numeric( $req->get_param( 'count' ) ) ) {
			$set['count'] = (int) $req->get_param( 'count' );
		}
		if ( is_numeric( $req->get_param( 'days' ) ) ) {
			$set['days'] = (int) $req->get_param( 'days' );
		}
		if ( is_array( $req->get_param( 'near' ) ) ) {
			$set['near'] = $req->get_param( 'near' );
		}
		if ( null !== $req->get_param( 'design' ) ) {
			$key = sanitize_key( self::text( $req, 'design' ) );
			if ( ! isset( ZRP_Signs::designs( true )[ $key ] ) ) {
				return self::err( 'design', __( 'Pick one of the yard signs on the list.', 'zorderz' ), 400 );
			}
			$set['design'] = $key;
		}
		if ( null !== $req->get_param( 'where' ) ) {
			$where = self::where_asked( self::text( $req, 'where' ), $zs );
			if ( is_wp_error( $where ) ) {
				return $where;
			}
			$set['where'] = $where;
		}
		if ( in_array( 'schools', $set['near'], true ) && '' === ZRP_Schools::source() ) {
			$notes[] = __( 'No school map is set for this site, so schools are not part of this search.', 'zorderz' );
		}
		$set['near']  = self::near_kinds( $set['near'] );
		$set['count'] = max( 1, min( self::MAX_ASK, $set['count'] ) );
		$set['days']  = max( 1, min( self::max_days(), $set['days'] ) );
		return $set;
	}

	/** A place typed or tapped: a focus zone by its id ("zone:3") or its name, a ZIP, or a place. An address is never kept or sent on. */
	private static function where_asked( $said, array $zs ) {
		if ( preg_match( '/\Azone:(\d+)\z/', $said, $m ) ) {
			$z = ZRP_Zones::pick( self::focus( $zs ), (int) $m[1] );
			return $z ? ZRP_Zones::where_of( $z ) : self::zone_gone();
		}
		$z = $zs && '' !== $said ? ZRP_Zones::named( $zs, $said, '' ) : null;
		if ( $z ) {
			return ZRP_Zones::where_of( $z );
		}
		$a   = ZRP_Plan::read_area( $said );
		$zip = (string) ( $a['zip'] ?? '' );
		if ( 'place' === $a['kind'] ) {
			return '' === $a['text'] ? array( 'kind' => '', 'text' => '' ) : array( 'kind' => 'place', 'text' => $a['text'] );
		}
		return '' !== $zip ? array( 'kind' => 'zip', 'text' => $zip ) : self::err( 'where', sprintf( /* translators: %s: what the business calls a postal code ("ZIP") */ __( 'Give a %s, or a neighborhood or town, here: an address is not kept.', 'zorderz' ), ZRP_Plan::postcode() ) );
	}

	private static function zone_gone() { return self::err( 'zone', __( 'That zone is not there any more.', 'zorderz' ), 404 ); }

	/* ------------------------------------------------------------------ the day */

	/**
	 * The day a drop is booked for, and its hour: the day asked for, from today to MOVE_DAYS on, else tomorrow, at the usual
	 * hour; today at the next one, while it is still early enough. Pure but for the hours.
	 *
	 * @return array{0:string,1:int}
	 */
	public static function day_for( $asked, $today, $hour_now ) {
		$h    = self::hours();
		$on   = function ( $n ) use ( $today ) { return gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) + $n * 86400 ); };
		$good = is_string( $asked ) && preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $asked ) && $asked >= $today && $asked <= $on( self::MOVE_DAYS );
		if ( $good && $asked === $today && (int) $hour_now < $h['last'] ) {
			return array( $today, max( $h['start'], (int) $hour_now + 1 ) );
		}
		return array( $good && $asked !== $today ? $asked : $on( 1 ), $h['start'] );
	}

	/** A day a person picked for a drop, with its hour; or why it cannot be that day. */
	private static function day_picked( $want ) {
		$want = ZRP_Book::day_in_reach( (string) $want, self::MOVE_DAYS );
		if ( is_wp_error( $want ) ) {
			return $want;
		}
		$got = self::day_for( $want, self::today(), self::hour() );
		return $got[0] === $want ? $got : self::err( 'day', __( 'It is too late to place signs today. Pick another day.', 'zorderz' ), 400 );
	}

	/**
	 * The days a drop may be booked for, for the page's Change: { day, label: "Tomorrow", when: "Tue, Jan 6, 9 am" }, today only
	 * while it is early enough. In the site's own time and words, whatever the phone's clock says.
	 */
	private static function days_out() {
		$out = array();
		for ( $i = 0; $i <= self::MOVE_DAYS; $i++ ) {
			$day                = gmdate( 'Y-m-d', strtotime( self::today() . ' 12:00:00 UTC' ) + $i * 86400 );
			list( $got, $hour ) = self::day_for( $day, self::today(), self::hour() );
			if ( $got !== $day ) {
				continue;
			}
			$ts    = self::at( $day, $hour );
			$out[] = array( 'day' => $day, 'label' => 0 === $i ? __( 'Today', 'zorderz' ) : ( 1 === $i ? __( 'Tomorrow', 'zorderz' ) : ZRP_Mkt::day_words( $ts ) ), 'when' => ZRP_Mkt::words( $ts ) );
		}
		return $out;
	}

	/** A wall-clock hour of a day, as a timestamp. */
	private static function at( $day, $hour ) { return ZRP_Mkt::local_ts( $day . sprintf( ' %02d:00:00', (int) $hour ) ); }

	/** The same hour some days on, on the clock: a stay across a change of the clocks keeps its hour. */
	public static function after_days( $day, $days, $hour ) { return self::at( gmdate( 'Y-m-d', strtotime( $day . ' 12:00:00 UTC' ) + (int) $days * 86400 ), $hour ); }

	/* ------------------------------------------------------------------ our own signs */

	/**
	 * The business's own signs that count against a corner: { p: [ lat, lng ], now: it stands or is booked }. Standing now, booked
	 * in a drop that still is one, and those picked up or missing that were placed in the last COVER_DAYS.
	 */
	public static function ours() {
		global $wpdb;
		$now = ZRP_Mkt::now();
		$key = ZRP_Mkt::t_sign() . '|' . $now;
		if ( isset( self::$ours[ $key ] ) ) {
			return self::$ours[ $key ];
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table names from t_sign() and t_place(); every value is a placeholder
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT s.state AS state, s.lat AS lat, s.lng AS lng, s.plan_lat AS plan_lat, s.plan_lng AS plan_lng FROM ' . ZRP_Mkt::t_sign() . ' s JOIN ' . ZRP_Mkt::t_place() . " p ON p.id = s.placement_id
			WHERE p.state <> 'undone' AND ( ( s.state = 'planned' AND p.state IN ( 'planned', 'out' ) ) OR ( s.proof_ok = 1 AND ( s.state = 'out' OR ( s.state IN ( 'back', 'missing' ) AND s.placed_at >= %s ) ) ) )
			ORDER BY s.id DESC LIMIT 3000",
			ZRP_Mkt::utc( $now - self::COVER_DAYS * 86400 )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$at = 'planned' === $r['state'] ? array( $r['plan_lat'], $r['plan_lng'] ) : array( $r['lat'], $r['lng'] );
			if ( is_numeric( $at[0] ) && is_numeric( $at[1] ) ) {
				$out[] = array( 'p' => array( (float) $at[0], (float) $at[1] ), 'now' => in_array( $r['state'], array( 'planned', 'out' ), true ) );
			}
		}
		self::$ours = array( $key => $out );
		return $out;
	}

	/* ------------------------------------------------------------------ POST signs/pick */

	/** A search by its id, for the person who made it: [ id, search ], or null. */
	private static function load( $id, $uid ) {
		$id = is_scalar( $id ) ? (string) preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $id ) ) : '';
		$a  = '' !== $id ? get_transient( 'zrp_tr_' . $id ) : false;
		return is_array( $a ) && (int) $a['uid'] === (int) $uid && 'signs' === ( $a['mode'] ?? '' ) ? array( $id, $a ) : null;
	}

	private static function gone() { return self::again( __( 'That search has expired.', 'zorderz' ), 'gone', 410 ); }

	public static function rest_pick( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! self::ready() ) {
			return self::not_ready();
		}
		$got = self::load( $req->get_param( 'ask' ), $uid );
		if ( ! $got ) {
			return self::gone();
		}
		list( $id, $ask ) = $got;
		$set  = $ask['set'];
		$des  = ZRP_Signs::designs( true )[ $set['design'] ] ?? null;
		$zs   = ZRP_Zones::visible( $uid );
		$zone = $ask['zone'] ? ZRP_Zones::pick( $zs, (int) $ask['zone'] ) : null;
		if ( ! $des ) {
			return self::again( __( 'That yard sign was taken off the list.', 'zorderz' ), 'design' );
		}
		if ( $ask['zone'] && ( ! $zone || 'focus' !== $zone['kind'] ) ) {   // changed since the search: never corners outside it
			/* translators: %s: a zone's name */
			return $zone ? self::err( 'zone', sprintf( __( '%s is a Keep out now.', 'zorderz' ), $zone['name'] ), 409 ) : self::zone_gone();
		}
		$notes = array();
		$cands = self::corners_of( $id, $ask, $notes );
		if ( null === $cands ) {
			return self::err( 'map_down', __( 'The road map did not answer. Try again in a minute.', 'zorderz' ), 502 );
		}
		$rules = array();
		$rule  = function ( $jur ) use ( &$rules ) {
			$jur = strtoupper( (string) $jur );
			if ( ! isset( $rules[ $jur ] ) ) {
				if ( ! ZRP_Mkt::$pv ) {
					ZRP_Sign_Rules::ensure( $jur );   // read the first time a place comes up
				}
				$rules[ $jur ] = ZRP_Sign_Rules::effective( $jur );
			}
			return $rules[ $jur ];
		};
		$left  = array( 'no' => array(), 'big' => array(), 'zones' => array(), 'ours' => 0 );
		$s     = array( 'id' => $id, 'uid' => (int) $uid, 'set' => $set, 'design' => $des, 'zs' => $zs, 'zone' => $zone, 'rule' => $rule );
		$found = self::ranked( $id, self::offered( $cands, $s, $left ), $set );
		$stock = ZRP_Signs::stock( $set['design'] );
		$free  = $stock['free'] ?? null;
		$n     = null === $free ? $set['count'] : min( $set['count'], $free );
		$keep  = self::apart( $found, $n + self::SPARES );
		$cards = array();
		$facts = array();
		foreach ( $keep as $i => $c ) {
			$card                 = self::card( $c, $set, $i + 1 );
			$cards[]              = $card;
			$facts[ $card['id'] ] = array( 'id' => $card['id'], 'kind' => 'corner', 'lat' => $card['lat'], 'lng' => $card['lng'], 'where' => $card['where'], 'jur' => (string) $c['rule']['jur'], 'city' => (string) $c['rule']['name'], 'days' => $card['days'] );
		}
		// customers' homes near the corners shown, with the signs still free after those
		$pins  = array_slice( $keep, 0, $n );
		$homes = array();
		$known = array();
		if ( $pins && ZRP_Sign_Homes::ready() ) {
			$s += array( 'pins' => $pins, 'all' => array_map( function ( $c ) { return array( $c['spot']['lat'], $c['spot']['lng'] ); }, $keep ), 'room' => null === $free ? ZRP_Sign_Homes::MAX : max( 0, min( ZRP_Sign_Homes::MAX, $free - count( $pins ) ) ) );
			list( $homes, $known, $more ) = ZRP_Sign_Homes::offer( $s );
			$notes                        = array_merge( $notes, $more );
		}
		list( $day, $hour ) = self::day_for( $ask['from'], self::today(), self::hour() );
		// what Do it books, kept here for this person: the page sends ids alone
		set_transient( 'zrp_tr_' . $id . '_signs', array( 'uid' => (int) $uid, 'design' => $set['design'], 'day' => $day, 'hour' => $hour, 'pins' => $facts + $known ), ZRP_Trailer::ASK_S );

		$shown = array_slice( $cards, 0, $n );
		$ready = count( array_filter( $shown, function ( $p ) { return 'ready' === $p['state']; } ) );
		$when  = ZRP_Mkt::words( self::at( $day, $hour ) );
		$notes = array_merge( $notes, self::left_out( $left ), self::short_words( $set, $stock, $rules, $des ), $cards || ! $n ? array() : array( self::none_words( $zone ) ) );
		$out   = array_map( array( 'ZRP_Sign_Rules', 'out' ), $rules );
		return rest_ensure_response( array(
			'ok'      => true,
			'pins'    => $shown,
			'spares'  => array_slice( $cards, $n, self::SPARES ),
			'homes'   => $homes,
			'notes'   => array_values( array_unique( $notes ) ),
			'says'    => self::says( $set, $uid ),
			'set'     => $set,
			'stock'   => $stock && null !== $stock['owned'] ? array( 'asked' => $set['count'] ) + array_intersect_key( $stock, array_flip( array( 'free', 'owned', 'out', 'missing', 'planned' ) ) ) : null,
			'drop'    => array( 'day' => $day, 'at' => $hour, 'when' => $when, 'ready' => $ready, 'homes' => count( $homes ), 'button' => self::do_it_words( $when, $ready, count( $homes ) ), 'days' => self::days_out() ),
			'rules'   => $out,
			'waiting' => ZRP_Trailer::waiting( $out ),
			'booking' => ZRP_Mkt::may_log( $uid ),
			'people'  => self::people( $uid ),
			'zones'   => ZRP_Zones::overlay( $zs, array_column( $ask['areas'], 'box' ) ),
		) );
	}

	/** Every area's corners, each with its area and what is known of its street; null when no area was read. */
	private static function corners_of( $id, array $ask, array &$notes ) {
		$out  = array();
		$read = 0;
		// a school map that did not answer is news only to a search that asked for schools
		$skip = in_array( 'schools', $ask['set']['near'], true ) ? array() : array( __( 'The school map did not answer: schools were not checked here.', 'zorderz' ) );
		foreach ( $ask['areas'] as $area ) {
			$res = get_transient( 'zrp_tr_' . $id . '_' . $area['key'] );
			if ( ! is_array( $res ) ) {
				/* translators: %s: a neighbourhood */
				$notes[] = '' !== $area['name'] ? sprintf( __( 'The road map did not answer for %s.', 'zorderz' ), $area['name'] ) : __( 'The road map did not answer for one area.', 'zorderz' );
				continue;
			}
			$read++;
			$notes = array_merge( $notes, array_diff( (array) $res['notes'], $skip ) );
			foreach ( $res['candidates'] as $c ) {
				if ( self::corner( $c ) ) {
					$out[] = ZRP_Trailer::with_place( $c ) + array( 'area' => $area, 'hung' => (string) ( $res['hung'][ $c['key'] ] ?? '' ) );
				}
			}
		}
		return $read ? $out : null;
	}

	/** Is it a corner: the way in from a bigger road, or a street that meets another? A mere break in the map's line is not one. */
	public static function corner( array $c ) { return ! empty( $c['at_entry'] ) || '' !== (string) ( $c['cross'] ?? '' ); }

	/** The corners that may be shown, each with its spot, rule and score. What was left out, and why, is counted in $left. */
	private static function offered( array $cands, array $s, array &$left ) {
		$spread = self::spread();
		$cover  = self::metres( 'cover' );
		$ours   = self::ours();
		$since  = gmdate( 'Y-m-d', strtotime( self::today() . ' 12:00:00 UTC' ) - self::HUNG_DAYS * 86400 );
		$out    = array();
		foreach ( $cands as $c ) {
			$side = self::side_of( $c, $s, $left );
			if ( ! $side ) {
				continue;
			}
			$spot   = $side['spot'];
			$recent = false;
			foreach ( $ours as $o ) {
				$d = ZRP_Mkt::dist( $spot['lat'], $spot['lng'], $o['p'][0], $o['p'][1] );
				if ( $o['now'] && $d < $spread ) {
					$left['ours']++;
					continue 2;
				}
				$recent = $recent || $d <= $cover;
			}
			$at = ZRP_Zones::at( $s['zs'], $spot['lat'], $spot['lng'] );
			foreach ( $at['keepout'] as $z ) {
				$left['zones'][ $z['id'] ] = $z['name'];
			}
			if ( $at['keepout'] || ( $s['zone'] && ! ZRP_Zones::inside( $s['zone'], $spot['lat'], $spot['lng'], ZRP_Zones::EDGE_M ) ) ) {
				continue;
			}
			$c         = $side + array( 'zone' => $s['zone'] ?: ( $at['focus'][0] ?? null ), 'ours_recent' => $recent ) + $c;
			$c['hung'] = $c['hung'] >= $since ? $c['hung'] : '';
			$c['parts'] = self::parts( $c );
			$out[]      = $c;
		}
		return $out;
	}

	/**
	 * The side of the street a sign stands on: the right of traffic heading out, then the left. The first whose place lets one
	 * this size stand (rank 3), else one whose rules are being read (2), else one not known or not clear (1): { spot, rule, rank,
	 * fits }. Null when neither side will do, or the street is too short to stand clear of its corners.
	 */
	private static function side_of( array $c, array $s, array &$left ) {
		$best = null;
		$no   = array();
		$big  = array();
		foreach ( array( 'right', 'left' ) as $side ) {
			$spot = ZRP_Spots::place( $c, self::metres( 'in' ), $side, self::HALF_M, self::metres( 'curb' ) );
			if ( ! $spot ) {
				continue;
			}
			$rule                 = $s['rule']( $spot['jur'] );
			list( $fits, $words ) = ZRP_Sign_Rules::fits( $rule, ZRP_Signs::area_exact( $s['design'] ), 'corner', $s['design']['measured'] );
			if ( 'not_allowed' === $rule['corner'] && ! $rule['conflict'] ) {
				$no[ $rule['jur'] ] = $rule['line'];
			} elseif ( ! $fits ) {
				$big[ $rule['jur'] ] = $words;
			} else {
				$rank = $rule['corner_ok'] ? 3 : ( $rule['wait'] ? 2 : 1 );
				$best = ! $best || $rank > $best['rank'] ? array( 'spot' => $spot, 'rule' => $rule, 'rank' => $rank, 'fits' => $words ) : $best;
			}
		}
		if ( ! $best ) {
			$left['no']  += $no;
			$left['big'] += $big;
		}
		return $best;
	}

	/** The score's parts, each 0 to 1, from a corner's facts. */
	public static function parts( array $c ) {
		$s = $c['school'] ?? null;
		return array(
			'homes'   => min( 1.0, $c['pass'] / 600 ),
			'stop'    => ! empty( $c['at_entry'] ) ? 1.0 : 0.5,   // drivers stop where a street comes out on a bigger road, and slow where two meet
			'fit'     => (float) ( $c['area']['fit']['score'] ?? 0.5 ),
			'fresh'   => ! empty( $c['ours_recent'] ) ? 0.0 : ( '' !== $c['hung'] ? 0.5 : 1.0 ),
			'schools' => $s ? round( 0.5 * min( 1.0, $s['pass'] / 250 ) + 0.5 * max( 0.0, 1 - $s['m'] / ZRP_Spots::SCHOOL_M ), 3 ) : 0.0,
		);
	}

	/** The score, 0 to 100. Schools weigh nothing when they were not asked for, and near our work nothing when Jobs did not say. */
	public static function total( array $parts, array $set ) {
		$w = self::weights();
		if ( ! in_array( 'schools', $set['near'], true ) ) {
			$w['schools'] = 0;
		}
		if ( ! array_key_exists( 'near', $parts ) ) {
			$w['near'] = 0;
		}
		$t = 0.0;
		foreach ( $w as $k => $v ) {
			$t += $v * (float) ( $parts[ $k ] ?? 0 );
		}
		return array_sum( $w ) > 0 ? (int) round( 100 * $t / array_sum( $w ) ) : 0;
	}

	/**
	 * The corners in order: those that may be booked, or will be once their place is read, before the rest; a focus zone's first;
	 * then by score. The best are counted again with the homes finished near them, where Jobs says.
	 */
	private static function ranked( $id, array $found, array $set ) {
		$order = function ( array $a ) use ( $set ) {
			foreach ( $a as $i => $c ) {
				$a[ $i ]['score'] = self::total( $c['parts'], $set );
			}
			usort( $a, function ( $x, $y ) {
				return ( $y['rank'] >= 2 ) <=> ( $x['rank'] >= 2 ) ?: (int) (bool) $y['zone'] <=> (int) (bool) $x['zone'] ?: $y['score'] <=> $x['score'] ?: $y['pass'] <=> $x['pass'] ?: $x['edge'] <=> $y['edge'];
			} );
			return $a;
		};
		$found = $order( $found );
		$best  = array_slice( $found, 0, ZRP_Sign_Homes::COUNTED );
		$near  = ZRP_Sign_Homes::counts_for( $id, array_map( function ( $c ) { return array( $c['spot']['lat'], $c['spot']['lng'] ); }, $best ) );
		if ( ! $near ) {
			return $found;
		}
		foreach ( $found as $i => $c ) {
			$k                          = (int) ( $near['n'][ $i ] ?? 0 );
			$found[ $i ]['near']          = $k ? array( 'n' => $k, 'm' => $near['m'], 'days' => $near['days'] ) : null;
			$found[ $i ]['parts']['near'] = round( min( 1.0, $k / ZRP_Sign_Homes::FULL ), 3 );
		}
		return $order( $found );
	}

	/** The first $max of a ranked list, one to an entrance, that stand spread() apart. */
	private static function apart( array $ranked, $max ) {
		$spread = self::spread();
		$keep   = array();
		$seen   = array();
		foreach ( $ranked as $c ) {
			$k = ! empty( $c['at_entry'] ) ? 'e' . $c['entrance'] : 'c' . $c['area']['key'] . '-' . $c['edge'];
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			foreach ( $keep as $q ) {
				if ( ZRP_Mkt::dist( $c['spot']['lat'], $c['spot']['lng'], $q['spot']['lat'], $q['spot']['lng'] ) < $spread ) {
					continue 2;
				}
			}
			$seen[ $k ] = true;
			$keep[]     = $c;
			if ( count( $keep ) >= $max ) {
				break;
			}
		}
		return $keep;
	}

	/* ------------------------------------------------------------------ the words of a pick */

	/** What was left out of a pick, and why. */
	private static function left_out( array $left ) {
		$notes = array();
		foreach ( array_merge( array_values( $left['no'] ), array_values( $left['big'] ) ) as $line ) {
			/* translators: %s: what a place's rules say */
			$notes[] = sprintf( __( '%s. Its corners are left out.', 'zorderz' ), rtrim( $line, '.' ) );
		}
		if ( $left['zones'] ) {
			/* translators: %s: the names of zones */
			$notes[] = sprintf( _n( 'Corners inside a Keep out zone were left out: %s.', 'Corners inside Keep out zones were left out: %s.', count( $left['zones'] ), 'zorderz' ), implode( ', ', $left['zones'] ) );
		}
		if ( $left['ours'] ) {
			/* translators: %s: a distance */
			$notes[] = sprintf( __( 'Corners within %s of a sign of ours, standing or booked, were left out.', 'zorderz' ), ZRP_Mkt::far( self::spread() ) );
		}
		return $notes;
	}

	/** Fewer signs free than asked for; and a design whose size was never entered, where a place sets a limit. */
	private static function short_words( array $set, $stock, array $rules, array $des ) {
		$notes = array();
		if ( $stock && null !== $stock['free'] && $stock['free'] < $set['count'] ) {
			$gone = self::stock_words( $stock );
			/* translators: 1: "6 signs", 2: a design's name, 3: how many are free */
			$line    = sprintf( __( '%1$s asked for; %2$s: %3$d free', 'zorderz' ), self::signs_words( $set['count'] ), $des['name'], $stock['free'] );
			$notes[] = $line . ( '' !== $gone ? ' (' . $gone . ')' : '' ) . '.';
		}
		if ( ZRP_Signs::area_exact( $des ) <= 0 && array_filter( array_column( $rules, 'corner_sq_ft' ) ) ) {
			/* translators: %s: a design's name */
			$notes[] = sprintf( __( 'The size of %s is not entered, so it could not be checked against a place\'s limit.', 'zorderz' ), $des['name'] );
		}
		return $notes;
	}

	/** "3 out, 1 missing, 2 booked": where the others of a design are. */
	private static function stock_words( array $stock ) {
		return implode( ', ', array_filter( array(
			/* translators: %d: how many signs */
			$stock['out'] ? sprintf( __( '%d out', 'zorderz' ), $stock['out'] ) : '',
			/* translators: %d: how many signs */
			$stock['missing'] ? sprintf( __( '%d missing', 'zorderz' ), $stock['missing'] ) : '',
			/* translators: %d: how many signs */
			$stock['planned'] ? sprintf( __( '%d booked', 'zorderz' ), $stock['planned'] ) : '',
		), 'strlen' ) );
	}

	private static function none_words( $zone ) {
		return $zone
			/* translators: 1: a zone's name, 2: how many homes */
			? sprintf( __( 'No corner inside %1$s has %2$d or more homes passing on a side its place lets a sign stand on.', 'zorderz' ), $zone['name'], ZRP_Spots::MIN_HOMES )
			/* translators: %d: how many homes */
			: sprintf( __( 'No corner here has %d or more homes passing on a side its place lets a sign stand on.', 'zorderz' ), ZRP_Spots::MIN_HOMES );
	}

	/** "Do it · Mon, Jan 5, 9 am · 4 signs + 1 home to ask"; with no corner ready, the homes alone. */
	public static function do_it_words( $when, $ready, $homes ) {
		/* translators: %d: how many customers' homes */
		$ask  = $homes ? sprintf( _n( '%d home to ask', '%d homes to ask', (int) $homes, 'zorderz' ), (int) $homes ) : '';
		$what = $ready || ! $homes ? self::signs_words( $ready ) . ( '' !== $ask ? ' + ' . $ask : '' ) : $ask;
		/* translators: 1: a day and time, 2: "4 signs" */
		return sprintf( __( 'Do it · %1$s · %2$s', 'zorderz' ), $when, $what );
	}

	/** The reasons on a card, written from the facts, in a fixed order: [ { k, text, src } ]. src is where each comes from. */
	public static function reasons( array $c, array $set ) {
		$map   = __( 'Road map', 'zorderz' );
		$logs  = __( 'Route Planner', 'zorderz' );
		$major = (string) ( $c['major'] ?? '' );
		$cross = (string) ( $c['cross'] ?? '' );
		/* translators: %s: how many homes */
		$out   = array( array( 'k' => 'homes', 'text' => sprintf( __( 'About %s homes drive past this corner.', 'zorderz' ), self::count_words( $c['pass'] ) ), 'src' => __( 'Road map and home counts', 'zorderz' ) ) );
		if ( ! empty( $c['at_entry'] ) ) {
			/* translators: %s: a road */
			$out[] = array( 'k' => 'stop', 'text' => sprintf( __( 'The way in and out from %s: drivers stop here to turn.', 'zorderz' ), '' !== $major ? $major : __( 'the main road', 'zorderz' ) ), 'src' => $map );
		} else {
			/* translators: 1: a street, 2: the street it meets */
			$out[] = array( 'k' => 'stop', 'text' => sprintf( __( 'Where %1$s meets %2$s: drivers slow to turn.', 'zorderz' ), $c['street'], $cross ), 'src' => $map );
		}
		$fit = $c['area']['fit']['words'] ?? array();
		if ( $fit ) {
			$zip   = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'postcode_label' ) ? (string) ZDZ_Business_Profile::postcode_label() : __( 'ZIP', 'zorderz' );
			/* translators: 1: what the census says of the homes there, 2: "ZIP" or "Postcode" */
			$say   = ! empty( $c['area']['fit']['zip_wide'] ) ? __( 'Census, for the whole %2$s: %1$s.', 'zorderz' ) : __( 'Census: %1$s.', 'zorderz' );
			$out[] = array( 'k' => 'fit', 'text' => sprintf( $say, implode( ', ', $fit ), $zip ), 'src' => __( 'Neighborhood ranking', 'zorderz' ) );
		}
		if ( ! empty( $c['ours_recent'] ) ) {
			/* translators: 1: a distance, 2: days */
			$out[] = array( 'k' => 'fresh', 'text' => sprintf( __( 'A sign of ours stood within %1$s of here in the last %2$d days.', 'zorderz' ), ZRP_Mkt::far( self::metres( 'cover' ) ), self::COVER_DAYS ), 'src' => $logs );
		} elseif ( '' !== $c['hung'] ) {
			/* translators: 1: a street, 2: a day */
			$out[] = array( 'k' => 'fresh', 'text' => sprintf( __( 'Door hangers went on %1$s on %2$s.', 'zorderz' ), $c['street'], ZRP_Mkt::day_words( self::at( $c['hung'], 12 ) ) ), 'src' => __( 'Doorhangers', 'zorderz' ) );
		} else {
			/* translators: %d: days */
			$out[] = array( 'k' => 'fresh', 'text' => sprintf( __( 'No sign of ours near here in the last %d days.', 'zorderz' ), self::COVER_DAYS ), 'src' => $logs );
		}
		$near = $c['near'] ?? null;
		if ( $near ) {
			/* translators: 1: how many homes, 2: a distance, 3: days */
			$text  = _n( 'We finished %1$d home within about %2$s of here in the last %3$d days.', 'We finished %1$d homes within about %2$s of here in the last %3$d days.', $near['n'], 'zorderz' );
			$out[] = array( 'k' => 'near', 'text' => sprintf( $text, $near['n'], ZRP_Mkt::far( $near['m'] ), $near['days'] ), 'src' => __( 'Projects', 'zorderz' ) );
		}
		if ( in_array( 'schools', $set['near'], true ) && ! empty( $c['school'] ) ) {
			$src   = ZRP_Schools::source_label();
			$name  = '' !== $c['school']['name'] ? $c['school']['name'] : __( 'A school', 'zorderz' );
			/* translators: 1: a school, 2: a distance */
			$out[] = array( 'k' => 'schools', 'text' => sprintf( __( '%1$s is %2$s from here.', 'zorderz' ), $name, ZRP_Mkt::far( $c['school']['m'] ) ), 'src' => '' !== $src ? $src : __( 'School map', 'zorderz' ) );
		}
		$zone = $c['zone'] ?? null;
		if ( $zone ) {
			/* translators: %s: a zone's name */
			$out[] = array( 'k' => 'zone', 'text' => sprintf( $zone['team'] ? __( 'In %s, one of the team\'s focus zones.', 'zorderz' ) : __( 'In %s, one of your focus zones.', 'zorderz' ), $zone['name'] ), 'src' => __( 'Zones', 'zorderz' ) );
		}
		if ( ! empty( $c['assumed'] ) ) {
			/* translators: %s: a place */
			$out[] = array( 'k' => 'place', 'text' => sprintf( __( 'The road map does not say whose street this is. It is taken to be in %s, as Settings says: make sure.', 'zorderz' ), $c['rule']['name'] ), 'src' => __( 'Settings', 'zorderz' ) );
		}
		return $out;
	}

	/** One corner as its card shows it. Everything on a card comes from here. */
	public static function card( array $c, array $set, $n ) {
		$s     = $c['spot'];
		$rule  = $c['rule'];
		$entry = ! empty( $c['at_entry'] ) && '' !== (string) $c['major'];
		$other = $entry ? (string) $c['major'] : (string) $c['cross'];
		$title = $c['street'];
		if ( '' !== $other ) {
			/* translators: 1: a street, 2: the road it comes in from, or the street it meets */
			$title = sprintf( $entry ? __( '%1$s, just inside the entrance from %2$s', 'zorderz' ) : __( '%1$s, at %2$s', 'zorderz' ), $c['street'], $other );
		}
		$sides = array( 'north' => __( 'the north side', 'zorderz' ), 'east' => __( 'the east side', 'zorderz' ), 'south' => __( 'the south side', 'zorderz' ), 'west' => __( 'the west side', 'zorderz' ) );
		$days  = max( 1, min( (int) $set['days'], (int) $rule['corner_days'] ) );
		$stay  = self::stay_words( $days );
		$in    = ZRP_Mkt::far( max( 0.0, (float) $s['in_m'] - (float) ( $c['w_near'] ?? 0 ) ) );   // from the edge of the street it meets
		return array(
			'n'           => (int) $n,
			'id'          => $c['area']['key'] . '-' . (int) $c['edge'],
			'title'       => $title,
			'where'       => ZRP_Trailer::where_words( $c ),
			'side'        => $sides[ $s['side'] ] ?? '',
			/* translators: 1: a distance, 2: a road */
			'in'          => '' !== $other ? sprintf( __( 'about %1$s in from %2$s', 'zorderz' ), $in, $other ) : sprintf( __( 'about %s in from the corner', 'zorderz' ), $in ),
			'score'       => (int) $c['score'],
			'lat'         => $s['lat'],
			'lng'         => $s['lng'],
			'pass'        => (int) $c['pass'],
			'reasons'     => self::reasons( $c, $set ),
			'rule'        => array_intersect_key( $rule, array_flip( array( 'jur', 'name', 'line', 'url', 'section', 'status', 'corner', 'wait' ) ) ) + array( 'assumed' => ! empty( $c['assumed'] ) ),
			'fits'        => $c['fits'],
			'state'       => array( 1 => 'unclear', 2 => 'reading', 3 => 'ready' )[ $c['rank'] ],
			'days'        => $days,
			/* translators: 1: "2 weeks", 2: a place */
			'stay'        => $days < (int) $set['days'] && ! empty( $rule['corner_days_stated'] ) ? sprintf( __( '%1$s (the limit of %2$s)', 'zorderz' ), $stay, $rule['name'] ) : $stay,
			'street_view' => 'https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=' . rawurlencode( $s['lat'] . ',' . $s['lng'] ) . '&heading=' . (int) $s['heading'],
			'parts'       => $c['parts'],
			'zone'        => ! empty( $c['zone'] ) ? array_intersect_key( $c['zone'], array_flip( array( 'id', 'name', 'team' ) ) ) : null,
		);
	}

	/* ------------------------------------------------------------------ POST signs/book */

	private static function answer( array $p, $uid, $line, array $more = array() ) { return rest_ensure_response( array( 'item' => ZRP_Mkt::shape( $p, $uid, true ), 'line' => $line ) + $more ); }

	private static function changed() { return self::err( 'changed', __( 'That booking changed meanwhile. Look again.', 'zorderz' ), 409 ); }

	/** The drop an earlier sending of the same press booked, while it still is one; null. */
	private static function same_press( $uid, $key ) {
		global $wpdb;
		$p = '' !== $key ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_place() . " WHERE booked_by = %d AND client_ref = %s AND kind = 'signs' AND state <> 'undone' ORDER BY id DESC LIMIT 1", (int) $uid, $key ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		return is_array( $p ) && ZRP_Mkt::sees( $p, $uid ) ? $p : null;
	}

	/** Do it: the pins shown, one drop, booked for this person or someone they may book for. */
	public static function rest_book( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! self::ready() ) {
			return self::not_ready();
		}
		$ask  = preg_replace( '/[^a-z0-9]/', '', strtolower( self::text( $req, 'ask' ) ) );
		$kept = '' !== $ask ? get_transient( 'zrp_tr_' . $ask . '_signs' ) : false;
		if ( ! is_array( $kept ) || (int) ( $kept['uid'] ?? 0 ) !== (int) $uid ) {
			return self::gone();
		}
		$pins = self::pins_asked( $req->get_param( 'pins' ), $kept['pins'] );
		$for  = is_wp_error( $pins ) ? $pins : ZRP_Book::who_for( $req, $uid );
		if ( is_wp_error( $for ) ) {
			return $for;
		}
		if ( ! ZRP_Mkt::may_log( $for ) ) {
			return self::err( 'no_log', __( 'That person may not place yard signs.', 'zorderz' ), 403 );
		}
		$press = ZRP_Book::press_key( $req );
		$dup   = self::same_press( $uid, $press );   // sent twice: the first booking stands, whatever may refuse one now
		if ( $dup ) {
			return self::answer( $dup, $uid, '' );
		}
		$homes = array_values( array_filter( $pins, array( __CLASS__, 'is_home' ) ) );
		$no    = ZRP_Sign_Homes::check( $homes, $uid, $for ) ?? ZRP_Book::day_room( $uid );
		if ( $no ) {
			return $no;
		}
		$when = '' !== self::text( $req, 'day' ) ? self::day_picked( self::text( $req, 'day' ) ) : array( (string) $kept['day'], (int) $kept['hour'] );
		if ( is_wp_error( $when ) ) {
			return $when;
		}
		if ( self::at( $when[0], $when[1] ) <= ZRP_Mkt::now() ) {
			return self::again( __( 'That time has passed.', 'zorderz' ), 'past' );
		}
		$des = ZRP_Signs::designs( true )[ $kept['design'] ] ?? null;
		if ( ! $des ) {
			return self::again( __( 'That yard sign was taken off the list.', 'zorderz' ), 'design' );
		}
		$pins = self::checked( $pins, $des, ZRP_Zones::visible( $uid ) );
		if ( is_wp_error( $pins ) ) {
			return $pins;
		}
		if ( ! ZRP_Book::lock( 'signs' ) ) {
			return self::err( 'busy', __( 'Someone is booking signs this moment. Try again.', 'zorderz' ), 409 );
		}
		try {
			return self::book_now( array( 'uid' => (int) $uid, 'for' => (int) $for, 'pins' => $pins, 'homes' => $homes, 'design' => $des, 'key' => (string) $kept['design'], 'day' => $when[0], 'hour' => $when[1], 'press' => $press ) );
		} finally {
			ZRP_Book::unlock( 'signs' );
			self::$ours = null;
		}
	}

	private static function is_home( array $p ) { return 'home' === $p['kind']; }

	/** The pins the page names by their ids, from what was kept of the search. */
	private static function pins_asked( $ids, array $kept ) {
		$out = array();
		foreach ( is_array( $ids ) ? array_slice( $ids, 0, self::MAX_ASK + ZRP_Sign_Homes::MAX ) : array() as $id ) {
			if ( ! is_string( $id ) || ! isset( $kept[ $id ] ) ) {
				return self::err( 'no_pin', __( 'Which corners?', 'zorderz' ), 400 );
			}
			$out[ $id ] = $kept[ $id ];
		}
		return $out ? array_values( $out ) : self::err( 'no_pin', __( 'No corner is ready to book.', 'zorderz' ), 400 );
	}

	/** A pin as a message names it, by its streets: "The corner at Example Rd & Model Pkwy", or the customer's home. */
	private static function pin_label( array $p ) {
		/* translators: %s: where a corner is, its two streets */
		return self::is_home( $p ) ? ZRP_Sign_Homes::label( $p['where'] ) : sprintf( __( 'The corner at %s', 'zorderz' ), $p['where'] );
	}

	/** "The corner at Example Rd & Model Pkwy: why. Tap Not this one on it, then Do it." */
	private static function not_this_one( $code, $label, $why ) {
		/* translators: 1: a pin, 2: why it cannot be booked */
		return self::err( $code, sprintf( __( '%1$s: %2$s. Tap Not this one on it, then Do it.', 'zorderz' ), $label, rtrim( $why, '.' ) ), 409 );
	}

	/**
	 * The pins as things stand now: each one's place still lets a sign this size stand there, none is in a Keep out, corners keep
	 * the spacing and so do homes, and a home and a corner are far enough apart that no photo could place either. Each pin's days
	 * are cut to its place's limit. Or the WP_Error to send.
	 */
	private static function checked( array $pins, array $des, array $zs ) {
		$spread = self::spread();
		foreach ( $pins as $i => $p ) {
			$home  = self::is_home( $p );
			$label = self::pin_label( $p );
			$rule  = ZRP_Sign_Rules::effective( $p['jur'] );
			if ( empty( $rule[ $home ? 'home_ok' : 'corner_ok' ] ) ) {
				/* translators: 1: a pin, 2: a place */
				return ! $home && $rule['wait'] ? self::err( 'reading', sprintf( __( '%1$s: the sign rules of %2$s are still being read. Try again in a minute.', 'zorderz' ), $label, $rule['name'] ), 409 )
					: self::not_this_one( 'not_bookable', $label, $home ? $rule['home_line'] : $rule['line'] );
			}
			list( $fits, $words ) = ZRP_Sign_Rules::fits( $rule, ZRP_Signs::area_exact( $des ), $home ? 'home' : 'corner', $des['measured'] );
			if ( ! $fits ) {
				return self::not_this_one( 'too_big', $label, $words );
			}
			$in = ZRP_Zones::at( $zs, $p['lat'], $p['lng'] )['keepout'][0] ?? null;
			if ( $in ) {
				/* translators: %s: a zone's name */
				return self::not_this_one( 'keepout', $label, sprintf( __( 'it is inside the Keep out zone %s now', 'zorderz' ), $in['name'] ) );
			}
			foreach ( array_slice( $pins, 0, $i ) as $q ) {
				$d = ZRP_Mkt::dist( $p['lat'], $p['lng'], $q['lat'], $q['lng'] );
				if ( $home === self::is_home( $q ) && $d < $spread ) {
					/* translators: %s: a distance */
					return self::again( sprintf( __( 'Two pins are closer than %s.', 'zorderz' ), ZRP_Mkt::far( $spread ) ), 'too_close' );
				}
				if ( $home !== self::is_home( $q ) && $d < self::HOME_CLEAR_M ) {
					/* translators: %s: a distance */
					return self::not_this_one( 'too_close', $home ? $label : ZRP_Sign_Homes::label( $q['where'] ), sprintf( __( 'a corner of this drop is within %s of it, so a photo there could place either', 'zorderz' ), ZRP_Mkt::far( self::HOME_CLEAR_M ) ) );
				}
			}
			$pins[ $i ]['days'] = max( 1, min( (int) $p['days'], (int) $rule[ $home ? 'home_days' : 'corner_days' ] ) );
		}
		return $pins;
	}

	/**
	 * The write, with the signs' lock held: the same press again finds what it made; a corner or a home covered since, a home whose
	 * homeowner said no since, and the stock are looked at now; then the drop and its pins; and when two presses still met, the
	 * drop booked first stands.
	 */
	private static function book_now( array $b ) {
		$uid  = $b['uid'];
		$pins = $b['pins'];
		$dup  = self::same_press( $uid, $b['press'] );   // a retry that waited for the first one's save
		if ( $dup ) {
			return self::answer( $dup, $uid, '' );
		}
		self::$ours = null;
		foreach ( $pins as $i => $p ) {
			$gap = self::is_home( $p ) ? self::metres( 'home_gap' ) : self::spread();
			foreach ( self::ours() as $o ) {
				if ( $o['now'] && ZRP_Mkt::dist( $p['lat'], $p['lng'], $o['p'][0], $o['p'][1] ) < $gap ) {
					/* translators: %s: a distance */
					return self::not_this_one( 'covered', self::pin_label( $p ), sprintf( __( 'a sign of ours stands or is booked within %s of it now', 'zorderz' ), ZRP_Mkt::far( $gap ) ) );
				}
			}
		}
		$no = ZRP_Sign_Homes::check_no( $b['homes'] );
		if ( $no ) {
			return $no;
		}
		ZRP_Signs::$memo = null;
		$stock           = ZRP_Signs::stock( $b['key'] );
		if ( null !== ( $stock['free'] ?? null ) && $stock['free'] < count( $pins ) ) {
			$gone = self::stock_words( $stock );
			$over = count( $pins ) - $stock['free'];
			/* translators: 1: a design's name, 2: how many are free */
			$have = sprintf( __( '%1$s: only %2$d free now', 'zorderz' ), $b['design']['name'], $stock['free'] ) . ( '' !== $gone ? ' (' . $gone . ')' : '' );
			/* translators: 1: "Corner sign: only 2 free now (3 out)", 2: how many pins to take off */
			return self::err( 'stock', sprintf( _n( '%1$s. Take %2$d pin off, then Do it.', '%1$s. Take %2$d pins off, then Do it.', $over, 'zorderz' ), $have, $over ), 409 );
		}
		$drop = self::write_drop( $b );
		$late = $drop ? self::lower_first( $drop ) : self::err( 'db', __( 'The booking could not be saved. Try again.', 'zorderz' ), 500 );
		if ( $late ) {
			return $late;
		}
		ZRP_Book::count_one( $uid );
		if ( $b['for'] === $uid ) {
			update_user_meta( $uid, ZRP_Signs::META_LAST, $b['key'] );
		}
		return self::answer( ZRP_Mkt::get( $drop ), $uid, self::booked_line( $b ) );
	}

	/** The drop and one planned sign for each pin: the drop's id; 0 when it could not be saved whole, and then nothing of it stays booked. */
	private static function write_drop( array $b ) {
		global $wpdb;
		$pins  = $b['pins'];
		$now   = ZRP_Mkt::utc();
		$long  = max( array_column( $pins, 'days' ) );
		$first = $pins[0];
		$more  = count( $pins ) - 1;
		/* translators: 1: where the first sign goes, 2: how many more */
		$where = $more ? sprintf( __( '%1$s +%2$d more', 'zorderz' ), $first['where'], $more ) : $first['where'];
		$ok    = $wpdb->insert( ZRP_Mkt::t_place(), array(
			'kind'       => 'signs',
			'trailer'    => '',
			'user_id'    => $b['for'],
			'state'      => 'planned',
			'promoting'  => (string) $b['design']['promotes'],
			'design'     => $b['key'],
			'client_ref' => $b['press'],
			'plan_at'    => ZRP_Mkt::utc( self::at( $b['day'], $b['hour'] ) ),
			'plan_due'   => ZRP_Mkt::utc( self::after_days( $b['day'], $long, $b['hour'] ) ),
			'plan_lat'   => round( (float) $first['lat'], 7 ),
			'plan_lng'   => round( (float) $first['lng'], 7 ),
			'plan_where' => mb_substr( $where, 0, 160 ),
			'plan_jur'   => mb_substr( (string) $first['jur'], 0, 16 ),
			'plan_city'  => mb_substr( (string) $first['city'], 0, 60 ),
			'plan_hours' => min( 32000, $long * 24 ),
			'plan_near'  => 'signs',
			'booked_by'  => $b['uid'],
			'booked_at'  => $now,
			'created_at' => $now,
			'updated_at' => $now,
		) );
		$drop = $ok ? (int) $wpdb->insert_id : 0;
		foreach ( $drop ? $pins : array() as $i => $p ) {
			$row = array(
				'placement_id' => $drop,
				'n'            => $i + 1,
				'user_id'      => $b['for'],
				'state'        => 'planned',
				'promoting'    => (string) $b['design']['promotes'],
				'design'       => $b['key'],
				'plan_lat'     => round( (float) $p['lat'], 7 ),
				'plan_lng'     => round( (float) $p['lng'], 7 ),
				'plan_where'   => mb_substr( (string) $p['where'], 0, 160 ),
				'plan_jur'     => mb_substr( (string) $p['jur'], 0, 16 ),
				'plan_city'    => mb_substr( (string) $p['city'], 0, 60 ),
				'plan_days'    => (int) $p['days'],
				'created_at'   => $now,
				'updated_at'   => $now,
			);
			if ( self::is_home( $p ) ) {   // whose home it is was settled here, so nobody is asked again
				$row += array( 'plan_kind' => 'home', 'plan_home' => $p['home'], 'plan_project' => $p['project'], 'home_project' => $p['project'], 'at_home' => 1, 'home_by' => 'pin' );
			}
			if ( ! $wpdb->insert( ZRP_Mkt::t_sign(), $row ) ) {
				self::take_back( $drop );
				return 0;
			}
		}
		return $drop;
	}

	/** "Booked: 6 signs, 2 of them at customers' homes (ask first), Mon, Jan 5, 9 am." */
	private static function booked_line( array $b ) {
		$n    = count( $b['pins'] );
		$h    = count( $b['homes'] );
		$what = self::signs_words( $n );
		if ( $h && $h === $n ) {
			/* translators: %s: "2 signs" */
			$what = sprintf( _n( '%s at a customer\'s home (ask first)', '%s at customers\' homes (ask first)', $h, 'zorderz' ), $what );
		} elseif ( $h ) {
			/* translators: 1: "6 signs", 2: how many of them */
			$what = sprintf( _n( '%1$s, %2$d of them at a customer\'s home (ask first)', '%1$s, %2$d of them at customers\' homes (ask first)', $h, 'zorderz' ), $what, $h );
		}
		$when = ZRP_Mkt::words( self::at( $b['day'], $b['hour'] ) );
		return $b['for'] === $b['uid']
			/* translators: 1: "6 signs", 2: a day and time */
			? sprintf( __( 'Booked: %1$s, %2$s.', 'zorderz' ), $what, $when )
			/* translators: 1: "6 signs", 2: a day and time, 3: a person's initials */
			: sprintf( __( 'Booked for %3$s: %1$s, %2$s.', 'zorderz' ), $what, $when, ZRP_Mkt::initials( $b['for'] ) );
	}

	/**
	 * A drop just booked, held against those booked before it, for a database that gives no lock: with a pin too close to one of
	 * theirs, or more signs held than the business has, this one is taken back, and the error to send is answered. Null: it stands.
	 */
	public static function lower_first( $drop ) {
		global $wpdb;
		$drop = (int) $drop;
		$p    = ZRP_Mkt::get( $drop );
		if ( ! $p || 'undone' === $p['state'] ) {
			return null;
		}
		$mine = self::planned( $drop );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table names from t_sign() and t_place(); every value is a placeholder
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.plan_lat AS lat, s.plan_lng AS lng FROM ' . ZRP_Mkt::t_sign() . ' s JOIN ' . ZRP_Mkt::t_place() . " p ON p.id = s.placement_id WHERE s.state = 'planned' AND p.kind = 'signs' AND p.state IN ( 'planned', 'out' ) AND s.placement_id < %d ORDER BY s.id DESC LIMIT 3000", $drop ), ARRAY_A );
		foreach ( $mine as $m ) {
			$home = 'home' === $m['plan_kind'];
			$gap  = $home ? self::metres( 'home_gap' ) : self::spread();
			foreach ( is_array( $rows ) ? $rows : array() as $r ) {
				if ( is_numeric( $r['lat'] ) && is_numeric( $r['lng'] ) && ZRP_Mkt::dist( $m['plan_lat'], $m['plan_lng'], $r['lat'], $r['lng'] ) < $gap ) {
					self::take_back( $drop );
					// only this person's own pin is named: the other may be at a customer's home they may not know of
					/* translators: %s: a pin */
					return self::again( sprintf( __( '%s: another press just booked a sign too close to it.', 'zorderz' ), self::pin_label( array( 'kind' => $home ? 'home' : 'corner', 'where' => $m['plan_where'] ) ) ), 'booked' );
				}
			}
		}
		$key = (string) $p['design'];
		$des = ZRP_Signs::designs()[ $key ] ?? null;
		if ( ! $des || null === $des['owned'] ) {
			return null;
		}
		ZRP_Signs::$memo = null;
		$c               = ZRP_Signs::counts()[ $key ] ?? array( 'out' => 0, 'missing' => 0 );
		$held            = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZRP_Mkt::t_sign() . ' s JOIN ' . ZRP_Mkt::t_place() . " p ON p.id = s.placement_id WHERE s.state = 'planned' AND p.state IN ( 'planned', 'out' ) AND s.design = %s AND s.placement_id < %d", $key, $drop ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		$free = $des['owned'] - $c['out'] - $c['missing'] - $held;
		if ( count( $mine ) <= $free ) {
			return null;
		}
		self::take_back( $drop );
		/* translators: 1: a design's name, 2: how many are free */
		return self::again( sprintf( __( '%1$s: only %2$d free now, another press booked first.', 'zorderz' ), $des['name'], max( 0, $free ) ), 'stock' );
	}

	/** A drop booked a moment ago taken back, with its pins; the rows are kept. */
	private static function take_back( $drop ) {
		global $wpdb;
		$now = ZRP_Mkt::utc();
		$wpdb->update( ZRP_Mkt::t_place(), array( 'state' => 'undone', 'undone_at' => $now, 'updated_at' => $now ), array( 'id' => (int) $drop ) );
		$wpdb->update( ZRP_Mkt::t_sign(), array( 'state' => 'undone', 'updated_at' => $now ), array( 'placement_id' => (int) $drop, 'state' => 'planned' ) );
		ZRP_Signs::$memo = null;
		self::$ours      = null;
	}

	/* ------------------------------------------------------------------ the pins of a drop */

	/** A drop's pins still to place, by their numbers. */
	public static function planned( $drop ) {
		global $wpdb;
		$r = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_sign() . " WHERE placement_id = %d AND state = 'planned' ORDER BY n ASC, id ASC", (int) $drop ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		return is_array( $r ) ? $r : array();
	}

	/** Those pins as a card shows them; a customer's home with its Project and the answer saved ('' waits: ask first). */
	public static function pins_out( array $pins ) {
		return array_map( function ( $s ) {
			$at = is_numeric( $s['plan_lat'] ) && is_numeric( $s['plan_lng'] ) ? array( round( (float) $s['plan_lat'], 6 ), round( (float) $s['plan_lng'], 6 ) ) : null;
			$o  = array( 'id' => (int) $s['id'], 'n' => (int) $s['n'], 'where' => (string) $s['plan_where'], 'city' => (string) $s['plan_city'], 'days' => (int) $s['plan_days'], 'pin' => $at );
			return 'home' === $s['plan_kind'] ? $o + array( 'home' => array( 'project' => ZRP_Sign_Homes::project_of( $s ), 'ok' => (string) $s['plan_ok'] ) ) : $o;
		}, $pins );
	}

	/** A drop's own customers' homes, as its card, its photos and its settling ask about them: ZRP_Sign_Homes answers. */
	public static function homes_off( $drop, $no = false ) { return ZRP_Sign_Homes::off( $drop, $no ); }
	public static function refused() { return ZRP_Sign_Homes::refused(); }
	public static function no_took( $drop ) { return ZRP_Sign_Homes::no_took( $drop ); }
	public static function asking( $drop ) { return ZRP_Sign_Homes::asking( $drop ); }
	public static function ask_words( $n ) { return ZRP_Sign_Homes::ask_words( $n ); }
	public static function near_home_pin( $drop, $lat, $lng ) { return ZRP_Sign_Homes::near_pin( $drop, $lat, $lng ); }
	public static function no_pin_for( $drop, $lat, $lng, $at, $known = true ) { return ZRP_Sign_Homes::no_pin_for( $drop, $lat, $lng, $at, $known ); }

	/**
	 * The pin a photo at this point places: the nearest still planned within its reach, PIN_M for a corner and HOME_PIN_M for a
	 * home; null for none. A home's only when no corner of the drop, whatever became of it, is nearer the photo than the house: a
	 * corner's sign photographed a little past its reach is a sign of its own, never the home's.
	 */
	public static function pin_for( $drop, $lat, $lng ) {
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return null;
		}
		$best = null;
		foreach ( self::planned( $drop ) as $s ) {
			if ( is_numeric( $s['plan_lat'] ) && is_numeric( $s['plan_lng'] ) ) {
				$d    = ZRP_Mkt::dist( $lat, $lng, $s['plan_lat'], $s['plan_lng'] );
				$best = $d <= ( 'home' === $s['plan_kind'] ? self::HOME_PIN_M : self::PIN_M ) && ( ! $best || $d < $best[1] ) ? array( $s, $d ) : $best;
			}
		}
		if ( $best && 'home' === $best[0]['plan_kind'] && self::corner_nearer( $drop, $lat, $lng, $best[1] ) ) {
			return null;
		}
		return $best ? $best[0] : null;
	}

	/** Is one of the drop's corners, planned, placed or left off, nearer this point than $d metres? Unread counts as yes: no photo is a home's on a guess. */
	public static function corner_nearer( $drop, $lat, $lng, $d ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT plan_lat, plan_lng FROM ' . ZRP_Mkt::t_sign() . " WHERE placement_id = %d AND plan_kind <> 'home' AND plan_lat IS NOT NULL AND plan_lng IS NOT NULL", (int) $drop ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return true;
		}
		foreach ( $rows as $r ) {
			if ( ZRP_Mkt::dist( $lat, $lng, $r['plan_lat'], $r['plan_lng'] ) < (float) $d ) {
				return true;
			}
		}
		return false;
	}

	/** The days of the nearest pin left off within PIN_M of a sign put in later, so its place's limit still holds there; 0 for none. */
	public static function left_days( $drop, $lat, $lng ) {
		global $wpdb;
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return 0;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT plan_lat, plan_lng, plan_days FROM ' . ZRP_Mkt::t_sign() . " WHERE placement_id = %d AND state = 'undone' AND lat IS NULL AND plan_lat IS NOT NULL AND plan_lng IS NOT NULL", (int) $drop ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		$best = null;
		foreach ( is_array( $rows ) ? $rows : array() as $s ) {
			$d    = ZRP_Mkt::dist( $lat, $lng, $s['plan_lat'], $s['plan_lng'] );
			$best = $d <= self::PIN_M && ( ! $best || $d < $best[1] ) ? array( max( 0, (int) $s['plan_days'] ), $d ) : $best;
		}
		return $best ? $best[0] : 0;
	}

	/** May a photo still come to a drop that was started: one posted and not landed, or the camera opened for it in the last two hours? */
	public static function may_still_come( array $p ) { return ZRP_Mkt::waiting( $p ) > 0 || ZRP_Mkt::cam_since( (int) $p['id'] ) > 0; }

	/* ------------------------------------------------------------------ Start, Move it, Leave them off */

	/** Start: a booked drop is out, its pins still to place, and the camera opens. Pressed twice, the same answer. */
	public static function start( array $p, $uid, $camera = false ) {
		global $wpdb;
		$drop = (int) $p['id'];
		$cam  = ZRP_Mkt::cam( 'sign', 'p' . $drop );
		if ( 'out' === $p['state'] && ! empty( $p['booked_at'] ) && ZRP_Mkt::acts( $p, $uid ) ) {
			if ( $camera ) {
				ZRP_Mkt::cam_open( $drop );
			}
			return self::answer( $p, $uid, '', array( 'camera' => $cam ) );
		}
		if ( 'planned' !== $p['state'] ) {
			return self::err( 'not_booked', __( 'That is not a booking waiting to start.', 'zorderz' ), 409 );
		}
		if ( ! ZRP_Mkt::acts( $p, $uid ) ) {
			return self::err( 'not_yours', __( 'Only the person placing them (or an owner) starts it.', 'zorderz' ), 403 );
		}
		if ( ! ZRP_Book::drop_open( $p ) ) {
			/* translators: %s: a day and time */
			return self::err( 'early', sprintf( __( 'Booked for %s. Move it to today first.', 'zorderz' ), ZRP_Mkt::words( ZRP_Mkt::ts( $p['plan_at'] ) ) ), 409 );
		}
		$now = ZRP_Mkt::utc();
		$n   = $wpdb->update( ZRP_Mkt::t_place(), array( 'state' => 'out', 'created_at' => $now, 'updated_at' => $now ), array( 'id' => $drop, 'state' => 'planned' ) );
		$q   = ZRP_Mkt::get( $drop );
		if ( ! $q || ( ! $n && 'out' !== $q['state'] ) ) {
			return self::changed();
		}
		if ( $camera ) {
			ZRP_Mkt::cam_open( $drop );   // its photos may land with no id posted until it closes
		}
		$left = count( self::planned( $drop ) );
		/* translators: %d: how many signs */
		$line = sprintf( _n( 'Place the %d sign: a photo at its pin. A photo away from every pin adds a sign.', 'Place the %d signs: a photo at each pin. A photo away from every pin adds a sign.', $left, 'zorderz' ), $left );
		return self::answer( $q, $uid, $line, array( 'camera' => $cam ) );
	}

	/** Move it: another day for the same booked drop, its stay the same number of days. */
	public static function move( array $p, $uid, $date ) {
		global $wpdb;
		$to = self::day_picked( $date );
		if ( is_wp_error( $to ) ) {
			return $to;
		}
		$at   = self::at( $to[0], $to[1] );
		$days = max( 1, (int) round( ( ZRP_Mkt::ts( $p['plan_due'] ) - ZRP_Mkt::ts( $p['plan_at'] ) ) / 86400 ) );
		$n    = $wpdb->update( ZRP_Mkt::t_place(), array( 'plan_at' => ZRP_Mkt::utc( $at ), 'plan_due' => ZRP_Mkt::utc( self::after_days( $to[0], $days, $to[1] ) ), 'updated_at' => ZRP_Mkt::utc() ), array( 'id' => (int) $p['id'], 'state' => 'planned' ) );
		$q    = ZRP_Mkt::get( (int) $p['id'] );
		if ( ! $q || ( ! $n && ( 'planned' !== $q['state'] || ZRP_Mkt::ts( $q['plan_at'] ) !== $at ) ) ) {   // the same day again changes nothing, and is no failure
			return self::changed();
		}
		/* translators: %s: a day and time */
		return self::answer( $q, $uid, sprintf( __( 'Moved to %s.', 'zorderz' ), ZRP_Mkt::words( $at ) ) );
	}

	/** Leave them off: the pins not placed come off the drop; one none of whose signs was placed is called off. */
	public static function rest_leave( WP_REST_Request $req ) {
		global $wpdb;
		$uid = get_current_user_id();
		$p   = ZRP_Mkt::get( (int) $req->get_param( 'id' ) );
		if ( ! $p || ! ZRP_Mkt::sees( $p, $uid ) ) {
			return self::err( 'not_found', __( 'That drop is not there.', 'zorderz' ), 404 );
		}
		if ( 'signs' !== $p['kind'] || 'out' !== $p['state'] ) {
			return self::err( 'not_placing', __( 'That drop has no signs waiting to be placed.', 'zorderz' ), 409 );
		}
		if ( ! ZRP_Mkt::acts( $p, $uid ) ) {
			return self::err( 'not_yours', __( 'Only the person placing them (or an owner) can leave them off.', 'zorderz' ), 403 );
		}
		$drop = (int) $p['id'];
		ZRP_Mkt::reconcile( $p );   // photos already taken may be landing: those that have are linked first
		$p = ZRP_Mkt::get( $drop ) ?: $p;
		if ( ! self::planned( $drop ) ) {
			return self::err( 'not_placing', __( 'No pin is left to place, so there is nothing to leave off.', 'zorderz' ), 409 );
		}
		$wait = ZRP_Mkt::waiting( $p, self::WAIT_S );
		if ( $wait ) {
			/* translators: %d: how many photos */
			return self::err( 'waiting', sprintf( _n( '%d photo is still on its way from the camera. Leave the rest off once it is in.', '%d photos are still on their way from the camera. Leave the rest off once they are in.', $wait, 'zorderz' ), $wait ), 409 );
		}
		$now  = ZRP_Mkt::utc();
		$left = (int) $wpdb->update( ZRP_Mkt::t_sign(), array( 'state' => 'undone', 'updated_at' => $now ), array( 'placement_id' => $drop, 'state' => 'planned' ) );
		if ( ! $left ) {
			return self::err( 'changed', __( 'No sign is waiting to be placed any more. Look again.', 'zorderz' ), 409 );
		}
		$none = ! ZRP_Mkt::signs_of( $drop );
		if ( $none && ! self::may_still_come( $p ) ) {   // nothing stands and nothing may come: called off, kept with who and when
			$wpdb->update( ZRP_Mkt::t_place(), array( 'state' => 'undone', 'undone_at' => $now, 'cancelled_at' => $now, 'cancelled_by' => (int) $uid, 'updated_at' => $now ), array( 'id' => $drop, 'state' => 'out' ) );
			return ZRP_Mkt::off_reply( $drop, $uid, __( 'Left off: no sign was placed, so the drop is called off.', 'zorderz' ) );
		}
		ZRP_Mkt::settle( $drop );
		$q = ZRP_Mkt::get( $drop );
		/* translators: %s: "2 signs" */
		$line = sprintf( __( 'Left off: %s.', 'zorderz' ), self::signs_words( $left ) ) . ( $none ? ' ' . __( 'The drop stays: a photo may still come from the camera.', 'zorderz' ) : '' );
		return rest_ensure_response( array( 'ok' => true, 'id' => $drop, 'item' => $q && ZRP_Mkt::sees( $q, $uid ) ? ZRP_Mkt::shape( $q, $uid, true ) : null, 'line' => $line ) );
	}

	/* ------------------------------------------------------------------ My next */

	/** Is it the evening of the drop's day, or later? Its day is the one it was started on, when that is after the one it was booked for. */
	public static function evening_passed( array $p ) {
		$day = max( ZRP_Mkt::ts( $p['plan_at'] ), 'out' === $p['state'] ? ZRP_Mkt::ts( $p['created_at'] ) : 0 );
		return $day && ZRP_Mkt::now() >= self::at( ZRP_Mkt::local( $day, 'Y-m-d' ), self::hours()['evening'] );
	}

	/** A booked drop's step, for the person placing it: "Place 6 signs · ask 2 homeowners first". ZRP_Book says when it comes up. */
	public static function my_next( array $p, $uid ) {
		$drop = (int) $p['id'];
		$n    = count( self::planned( $drop ) );
		$miss = ZRP_Book::missed( $p ) ? ' · ' . __( 'didn\'t happen? Start, move it or call it off', 'zorderz' ) : '';
		/* translators: %d: how many signs */
		return ZRP_Book::step_row( $p, 'signs_place', sprintf( _n( 'Place %d sign', 'Place %d signs', $n, 'zorderz' ), $n ) . self::ask_words( self::asking( $drop ) ), $miss, __( 'Yard signs', 'zorderz' ), __( 'Start', 'zorderz' ) );
	}

	/** A started drop with pins left: place them; from its evening, place the rest or leave them off. $it: its card, short. Null with none left. */
	public static function out_step( array $p, array $it ) {
		$c    = (array) ( $it['count'] ?? array() );
		$left = (int) ( $c['planned'] ?? 0 );
		if ( $left <= 0 ) {
			return null;
		}
		$done = (int) ( $c['total'] ?? 0 );
		$eve  = self::evening_passed( $p );
		$next = self::planned( (int) $p['id'] )[0] ?? null;
		$at   = $next ? ZRP_Book::plan_words( $next ) : '';
		if ( '' !== $at && 'home' === $next['plan_kind'] && '' === (string) $next['plan_ok'] ) {
			/* translators: %s: where */
			$at = sprintf( __( '%s (ask the homeowner first)', 'zorderz' ), $at );
		}
		if ( $eve ) {
			/* translators: 1: signs placed, 2: signs booked */
			$label = sprintf( __( '%1$d of %2$d signs placed', 'zorderz' ), $done, $done + $left );
		} elseif ( $done ) {
			/* translators: %d: how many signs */
			$label = sprintf( _n( 'Place the other %d sign', 'Place the other %d signs', $left, 'zorderz' ), $left );
		} else {
			/* translators: %d: how many signs */
			$label = sprintf( _n( 'Place %d sign', 'Place %d signs', $left, 'zorderz' ), $left );
		}
		if ( $eve ) {
			/* translators: %s: where the next sign goes; it stands in the middle of a line */
			$why = __( 'Place the rest or leave them off', 'zorderz' ) . ( '' !== $at ? ' · ' . sprintf( __( 'next: %s', 'zorderz' ), $at ) : '' );
		} else {
			/* translators: %s: where the next sign goes */
			$why = '' !== $at ? sprintf( __( 'Next: %s', 'zorderz' ), $at ) : __( 'A photo at each pin', 'zorderz' );
		}
		$why .= self::ask_words( (int) ( $c['asking'] ?? 0 ) );
		if ( ! empty( $it['incomplete'] ) && '' !== (string) ( $it['missing_what'] ?? '' ) ) {
			$why .= ' · ' . rtrim( (string) $it['missing_what'], '.' );
		}
		return array(
			'step'    => 'signs_place',
			'label'   => $label,
			'why'     => $why,
			'do'      => 'place',
			'button'  => $eve ? __( 'Open', 'zorderz' ) : ( $done ? __( 'Place the rest', 'zorderz' ) : __( 'Place the signs', 'zorderz' ) ),
			'when'    => (string) $p['plan_at'],
			'overdue' => $eve,
		);
	}
}
