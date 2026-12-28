<?php
/**
 * ZRP_Sign_Homes -- a yard sign at a customer's home: the homes offered near a search's corners, and what the homeowner said.
 *
 *   OFFERED  up to three, near the corners Place yard signs found: homes where work was finished lately, on Projects this
 *            person may open. Jobs says which (jobs.sign_homes, asked at the corners themselves). Left out: a home whose
 *            homeowner said no before, one with a sign of ours by it, one in a Keep out or outside the zone searched, one a
 *            photo at a corner of the same search could be taken for, and one where its place lets no sign stand at a home.
 *            A card shows the street alone: never a name, never a house number.
 *   ASKED    a home is booked with the corners and waits for its homeowner. "They said yes" and "They said no" are saved on the
 *            pin first, then written by Jobs into the Project's conversation (zjob_sign_home_answer). When Jobs cannot write
 *            it, the pin goes back as it was and the answer is not kept.
 *   A NO     is about the home, not the card. It takes the pin off the drop, or makes a sign already standing there due now,
 *            in the write that saves it; every other booking of that home follows; and the home is never offered again. It
 *            can be saved at any time: after a yes, after the sign was picked up or left off, on a drop called off.
 *   COUNTED  how many homes were finished near a corner lately counts a little in its score: numbers alone, and only for the
 *            corners a search found (zjob_sign_home_counts), never for a point somebody chose.
 *
 * Jobs decides who may see which Project; nothing here widens that. Without Jobs no home is offered and the score leaves that
 * part out. A Project's id and Jobs' name for a home are text: compared whole, never read as a number.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Sign_Homes {

	const VERB   = 'jobs.sign_homes';
	const ANSWER = 'zjob_sign_home_answer';
	const COUNTS = 'zjob_sign_home_counts';

	const MAX     = 3;      // homes offered with one search
	const LOOK    = 12;     // homes whose place is looked up on the road map in one search, at most
	const POINTS  = 24;     // points in one question to Jobs
	const COUNTED = 60;     // corners counted in one question to Jobs
	const WIDEST  = 400;    // metres around a point, the farthest Jobs looks for a home
	const FULL    = 3;      // homes finished near a corner for the whole weight of "near our work"
	const STILL_M = 40;     // at Do it a home is asked for again at its own point, this close
	const NO_M    = 25;     // a home this close to one whose homeowner said no is not offered
	const SAME_M  = 0.2;    // and this close it is that very home: one address always gives one point. Two neighbours can be
	                        // less than two metres apart on a map that counts house numbers along a street, so never a metre

	/* ------------------------------------------------------------------ setting up */

	public static function hook() { add_action( 'zrp_rest_routes', array( __CLASS__, 'routes' ), 10, 0 ); }

	public static function routes() {
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/signs/home/(?P<id>\d+)/answer', array( 'methods' => 'POST', 'callback' => ZRP_Events::wrap( array( __CLASS__, 'rest_answer' ) ), 'permission_callback' => array( 'ZRP_Mkt', 'may_rest' ) ) );
	}

	/** Can homes be offered: does Jobs answer for them here? */
	public static function ready() { return class_exists( 'ZDZ_Capabilities' ) && (bool) ZDZ_Capabilities::get( self::VERB ); }

	private static function err( $code, $msg, $status = 400 ) { return new WP_Error( $code, $msg, array( 'status' => $status ) ); }

	/** Jobs' name for a home as the table keeps it: a digest, since the name is text of any length to compare whole. */
	public static function key( $home ) { return '' !== (string) $home ? substr( hash( 'sha256', (string) $home ), 0, 24 ) : ''; }

	/** The Project a home's row is about: the one it was booked for, else the one its sign was given; ''. */
	public static function project_of( array $s ) { return ZRP_Mkt::project_id( $s['plan_project'] ?? '' ) ?: ZRP_Mkt::project_id( $s['home_project'] ?? '' ); }

	/* ------------------------------------------------------------------ in words */

	/** Where a home is, on a card and a booking: its street alone. */
	public static function where( $street ) {
		/* translators: %s: a street */
		return '' !== (string) $street ? sprintf( __( 'Near %s', 'zorderz' ), $street ) : __( 'A customer\'s home', 'zorderz' );
	}

	/** The same home as a message names it. $where: a card's or a row's words for the place. */
	public static function label( $where ) {
		$where = (string) $where;
		/* translators: %s: where the home is, its street only ("Near Example Ave") */
		return '' === $where || self::where( '' ) === $where ? __( 'The customer\'s home', 'zorderz' ) : sprintf( __( 'The customer\'s home (%s)', 'zorderz' ), $where );
	}

	/** " · ask 2 homeowners first"; '' for none. It carries its own dot, to stand after a line. */
	public static function ask_words( $n ) {
		$n = (int) $n;
		/* translators: %d: how many homeowners */
		return $n > 0 ? ' · ' . sprintf( _n( 'ask %d homeowner first', 'ask %d homeowners first', $n, 'zorderz' ), $n ) : '';
	}

	private static function unread() { return self::err( 'homes_unread', __( 'The customers\' homes could not be checked just now. Try again, or take the homes off.', 'zorderz' ), 503 ); }

	private static function not_this_one() { return __( 'Tap Not this one on it, then Do it.', 'zorderz' ); }

	/* ------------------------------------------------------------------ what Jobs says */

	/** An answer of Jobs' that is one, or null: not there, refused, failed or the wrong shape is never "no homes". */
	private static function answered( $r ) { return is_array( $r ) && ! empty( $r['success'] ) && empty( $r['denied'] ) ? $r : null; }

	/** Points as Jobs takes them. */
	private static function points( array $pts, $max ) {
		return array_map( function ( $p ) { return array( 'lat' => round( (float) $p[0], 6 ), 'lng' => round( (float) $p[1], 6 ) ); }, array_slice( array_values( $pts ), 0, $max ) );
	}

	/**
	 * How many homes were finished lately near each point: { n: [ ... ] in the order asked, m, days }; null when Jobs cannot say.
	 * For the corners a search found and nothing else: counts at points a person picks would lead to a house.
	 */
	public static function counts( array $pts ) {
		$pts = self::points( $pts, self::COUNTED );
		if ( ! $pts || ! has_filter( self::COUNTS ) ) {
			return null;
		}
		try {
			$r = self::answered( apply_filters( self::COUNTS, null, array( 'points' => $pts ) ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		$n = $r['counts'] ?? null;
		if ( ! is_array( $n ) || count( $n ) !== count( $pts ) ) {
			return null;
		}
		return array( 'n' => array_map( function ( $x ) { return max( 0, (int) $x ); }, array_values( $n ) ), 'm' => max( 0, (int) ( $r['radius_m'] ?? 0 ) ), 'days' => max( 0, (int) ( $r['days'] ?? 0 ) ) );
	}

	/** A search's corners counted, asked of Jobs once: a pick asked again while a place's rules are read uses the same answer. */
	public static function counts_for( $id, array $pts ) {
		return self::ready() && $pts ? self::kept( $id, 'near', $pts, function () use ( $pts ) { return self::counts( $pts ); } ) : null;
	}

	/** What Jobs said for a search and these points, kept as long as the search; asked when it was not. An answer it could not give is not kept. */
	private static function kept( $id, $what, array $pts, callable $ask ) {
		$box = 'zrp_tr_' . $id . '_jobs';
		$key = $what . md5( (string) wp_json_encode( self::points( $pts, 1000 ) ) );
		$all = get_transient( $box );
		$all = is_array( $all ) ? $all : array();
		if ( ! isset( $all[ $key ] ) ) {
			$r = $ask();
			if ( null === $r ) {
				return null;
			}
			$all[ $key ] = $r;
			set_transient( $box, $all, ZRP_Trailer::ASK_S );
		}
		return $all[ $key ];
	}

	/**
	 * The homes Jobs offers this person within $m metres of the points (WIDEST at most): { homes: [ { project, home, lat, lng,
	 * street, finished } ], cut: Jobs had more than it gave }; null when it cannot say.
	 */
	public static function at( array $pts, $m ) {
		$pts = self::points( $pts, self::POINTS );
		if ( ! $pts ) {
			return array( 'homes' => array(), 'cut' => false );
		}
		if ( ! self::ready() ) {
			return null;
		}
		try {
			$r = self::answered( ZDZ_Capabilities::invoke( self::VERB, array( 'mode' => 'homes', 'points' => $pts, 'm' => max( 1, min( self::WIDEST, (int) $m ) ) ) ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_array( $r['homes'] ?? null ) ) {
			return null;
		}
		$out = array();
		foreach ( $r['homes'] as $h ) {
			$project = is_array( $h ) ? ZRP_Mkt::project_id( $h['project_id'] ?? '' ) : '';
			if ( '' === $project || isset( $out[ $project ] ) || ! is_numeric( $h['lat'] ?? null ) || ! is_numeric( $h['lng'] ?? null ) ) {
				continue;
			}
			$home            = is_string( $h['home'] ?? null ) ? $h['home'] : '';
			$out[ $project ] = array(
				'project'  => $project,
				'home'     => self::key( '' !== $home ? $home : 'p:' . $project ),
				'lat'      => (float) $h['lat'],
				'lng'      => (float) $h['lng'],
				'street'   => mb_substr( sanitize_text_field( (string) ( $h['street'] ?? '' ) ), 0, 80 ),
				'finished' => preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', (string) ( $h['finished'] ?? '' ) ) ? (string) $h['finished'] : '',
			);
		}
		return array( 'homes' => array_values( $out ), 'cut' => ! empty( $r['cut'] ) );
	}

	/** May this person record a homeowner's answer on that Project? Jobs says; nothing is written. */
	public static function may_answer( $project, $uid ) {
		$r = self::tell_jobs( array( 'project_id' => (string) $project, 'answer' => 'check', 'user_id' => (int) $uid ) );
		return is_array( $r ) && ! empty( $r['ok'] );
	}

	/** Jobs' answer about an answer: { ok, note_id } or { ok: false, code, message }; null when it is not there or failed. */
	private static function tell_jobs( array $what ) {
		if ( ! has_filter( self::ANSWER ) ) {
			return null;
		}
		try {
			$r = apply_filters( self::ANSWER, null, $what );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_array( $r ) ? $r : null;
	}

	/* ------------------------------------------------------------------ the homes said no to */

	/**
	 * Every home whose homeowner said no: { p: Projects, h: homes, each a set; x: the points they were booked at }. Null when it
	 * cannot be read: a home is never offered on a guess.
	 */
	public static function refused() {
		global $wpdb;
		if ( ! ZRP_Book::ready() ) {
			return null;
		}
		$rows = $wpdb->get_results( 'SELECT home_project, plan_project, plan_home, plan_lat, plan_lng FROM ' . ZRP_Mkt::t_sign() . " WHERE plan_kind = 'home' AND plan_ok = 'no'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); no values
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return null;
		}
		$out = array( 'p' => array(), 'h' => array(), 'x' => array() );
		foreach ( $rows as $r ) {
			foreach ( array( 'plan_project', 'home_project' ) as $c ) {
				$project = ZRP_Mkt::project_id( $r[ $c ] );
				if ( '' !== $project ) {
					$out['p'][ $project ] = true;
				}
			}
			if ( '' !== (string) $r['plan_home'] ) {
				$out['h'][ (string) $r['plan_home'] ] = true;
			}
			if ( is_numeric( $r['plan_lat'] ) && is_numeric( $r['plan_lng'] ) ) {
				$out['x'][] = array( (float) $r['plan_lat'], (float) $r['plan_lng'] );
			}
		}
		return $out;
	}

	/**
	 * Did this home's homeowner say no? By its Project, by the home, or by a no within $m metres of it: NO_M where a home is
	 * offered or booked (one beside a no is not offered), SAME_M where the answer is taken as this home's own.
	 */
	public static function said_no( array $no, $project, $home, $lat, $lng, $m = self::NO_M ) {
		if ( ( '' !== (string) $project && isset( $no['p'][ (string) $project ] ) ) || ( '' !== (string) $home && isset( $no['h'][ (string) $home ] ) ) ) {
			return true;
		}
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return false;
		}
		foreach ( (array) ( $no['x'] ?? array() ) as $x ) {
			if ( ZRP_Mkt::dist( $lat, $lng, $x[0], $x[1] ) <= $m ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ the homes offered with a search */

	/**
	 * The homes offered with a search's corners. $s is what the pick knows: id (the search), uid, set, design, pins (the corners
	 * shown), all (their points, and the spares'), zs, zone, rule (a callable: a place's sign rule), room (signs still free).
	 *
	 * @return array{0:array,1:array,2:array} the cards; what Do it books, by the card's id; what the person should know
	 */
	public static function offer( array $s ) {
		$pts   = array_map( function ( $c ) { return array( $c['spot']['lat'], $c['spot']['lng'] ); }, $s['pins'] );
		$no    = self::refused();
		$near  = ZRP_Sign_Find::metres( 'home_near' );
		$found = null === $no ? null : self::kept( $s['id'], 'homes', $pts, function () use ( $pts, $near ) { return self::at( $pts, $near ); } );
		if ( null === $found ) {
			return array( array(), array(), array( __( 'Customers\' homes could not be read just now.', 'zorderz' ) ) );
		}
		$notes = array();
		if ( $found['cut'] ) {
			/* translators: %d: how many homes */
			$notes[] = sprintf( __( 'Many customers\' homes are near these corners: only the %d finished most recently were looked at.', 'zorderz' ), count( $found['homes'] ) );
		}
		$homes = self::chosen( self::fitting( $found['homes'], $no, $s ), $s, $notes );
		$over  = count( $homes ) - $s['room'];
		if ( $over > 0 ) {
			$notes[] = $s['room']
				/* translators: %d: how many homes */
				? sprintf( _n( '%d customer\'s home was left out: there are no more signs free for it.', '%d customers\' homes were left out: there are no more signs free for them.', $over, 'zorderz' ), $over )
				/* translators: %s: a yard-sign design's name */
				: sprintf( __( 'No %s is free for the customers\' homes near these corners.', 'zorderz' ), ZRP_Sign_Find::design_name( $s['set']['design'] ) );
			$homes   = array_slice( $homes, 0, $s['room'] );
		}
		$cards = array();
		$facts = array();
		foreach ( $homes as $i => $h ) {
			$card                 = self::card( $h, $s, $i + 1 );
			$cards[]              = $card;
			$facts[ $card['id'] ] = array( 'id' => $card['id'], 'kind' => 'home', 'lat' => $card['lat'], 'lng' => $card['lng'], 'where' => $card['where'], 'jur' => (string) $h['rule']['jur'], 'city' => mb_substr( $h['city'], 0, 60 ), 'days' => $card['days'], 'project' => $h['project'], 'home' => $h['home'] );
		}
		return array( $cards, $facts, $notes );
	}

	/** The homes that may stand beside this search's corners, best first: by the corner they are near, then the newest finished. */
	private static function fitting( array $homes, array $no, array $s ) {
		$near = ZRP_Sign_Find::metres( 'home_near' );
		$gap  = ZRP_Sign_Find::metres( 'home_gap' );
		$ours = ZRP_Sign_Find::ours();
		$pins = $s['pins'];
		$out  = array();
		foreach ( $homes as $h ) {
			if ( self::said_no( $no, $h['project'], $h['home'], $h['lat'], $h['lng'] ) ) {
				continue;
			}
			$best = null;
			foreach ( $pins as $i => $c ) {
				$d = ZRP_Mkt::dist( $h['lat'], $h['lng'], $c['spot']['lat'], $c['spot']['lng'] );
				if ( $d <= $near && ( ! $best || $d < $best[1] ) ) {
					$best = array( $i, $d );
				}
			}
			if ( ! $best ) {
				continue;
			}
			foreach ( $s['all'] as $q ) {
				if ( ZRP_Mkt::dist( $h['lat'], $h['lng'], $q[0], $q[1] ) < ZRP_Sign_Find::HOME_CLEAR_M ) {
					continue 2;   // a photo there could place either
				}
			}
			foreach ( $ours as $o ) {
				if ( $o['now'] && ZRP_Mkt::dist( $h['lat'], $h['lng'], $o['p'][0], $o['p'][1] ) < $gap ) {
					continue 2;
				}
			}
			$at = $s['zs'] ? ZRP_Zones::at( $s['zs'], $h['lat'], $h['lng'] ) : array( 'keepout' => array() );
			if ( $at['keepout'] || ( $s['zone'] && ! ZRP_Zones::inside( $s['zone'], $h['lat'], $h['lng'], ZRP_Zones::EDGE_M ) ) ) {
				continue;
			}
			$out[] = $h + array( 'pin' => $best[0], 'm' => $best[1] );
		}
		usort( $out, function ( $a, $b ) use ( $pins ) {
			return $pins[ $b['pin'] ]['score'] <=> $pins[ $a['pin'] ]['score'] ?: $a['pin'] <=> $b['pin'] ?: strcmp( $b['finished'], $a['finished'] ) ?: $a['m'] <=> $b['m'] ?: strcmp( $a['project'], $b['project'] );
		} );
		return $out;
	}

	/** The first of them that keep the spacing among themselves and whose place lets this sign stand at a home. */
	private static function chosen( array $homes, array $s, array &$notes ) {
		$spread = ZRP_Sign_Find::spread();
		$out    = array();
		$looked = 0;
		foreach ( $homes as $h ) {
			if ( count( $out ) >= self::MAX || $looked >= self::LOOK ) {
				break;
			}
			foreach ( $out as $q ) {
				if ( ZRP_Mkt::dist( $h['lat'], $h['lng'], $q['lat'], $q['lng'] ) < $spread ) {
					continue 2;
				}
			}
			$looked++;
			$w    = ZRP_Mkt::where_at( $h['lat'], $h['lng'], $s['uid'] );
			$rule = $s['rule']( '' !== $w['jur'] ? $w['jur'] : (string) $s['pins'][ $h['pin'] ]['rule']['jur'] );
			if ( empty( $rule['home_ok'] ) ) {
				/* translators: %s: what a place's rules say */
				$notes[] = sprintf( __( '%s. Its customers\' homes are left out.', 'zorderz' ), rtrim( $rule['home_line'], '.' ) );
				continue;
			}
			list( $fits, $words ) = ZRP_Sign_Rules::fits( $rule, ZRP_Signs::area_exact( $s['design'] ), 'home', $s['design']['measured'] );
			if ( ! $fits ) {
				/* translators: %s: what a place's rules say */
				$notes[] = sprintf( __( '%s. Its customers\' homes are left out.', 'zorderz' ), $words );
				continue;
			}
			$out[] = $h + array( 'rule' => $rule, 'fits' => $words, 'city' => '' !== $w['city'] ? $w['city'] : (string) $rule['name'] );
		}
		return $out;
	}

	/** "November", from "2026-11-10", in the site's language. */
	private static function month( $ymd ) {
		$ts = strtotime( $ymd . ' 12:00:00 UTC' );
		return function_exists( 'wp_date' ) ? (string) wp_date( 'F', $ts, new DateTimeZone( 'UTC' ) ) : gmdate( 'F', $ts );
	}

	private static function card( array $h, array $s, $n ) {
		$rule  = $h['rule'];
		$days  = max( 1, min( (int) $s['set']['days'], (int) $rule['home_days'] ) );
		$stay  = ZRP_Sign_Find::stay_words( $days );
		$where = self::where( $h['street'] );
		if ( $days < (int) $s['set']['days'] ) {
			$stay = ! empty( $rule['home_days_stated'] )
				/* translators: 1: "2 weeks", 2: a place */
				? sprintf( __( '%1$s (at a home, the limit of %2$s)', 'zorderz' ), $stay, $rule['name'] )
				/* translators: %s: "2 weeks" */
				: sprintf( __( '%s (at a home)', 'zorderz' ), $stay );
		}
		return array(
			'kind'     => 'home',
			'n'        => (int) $n,
			'id'       => 'h' . $h['project'],
			'project'  => $h['project'],
			'title'    => $where,
			'where'    => $where,
			/* translators: %s: a month */
			'finished' => '' !== $h['finished'] ? sprintf( __( 'finished in %s', 'zorderz' ), self::month( $h['finished'] ) ) : '',
			'ask'      => __( 'Ask the homeowner first', 'zorderz' ),
			/* translators: 1: a distance, 2: a corner */
			'near'     => sprintf( __( 'About %1$s from the corner at %2$s.', 'zorderz' ), ZRP_Mkt::far( $h['m'] ), ZRP_Trailer::where_words( $s['pins'][ $h['pin'] ] ) ),
			'lat'      => round( $h['lat'], 6 ),
			'lng'      => round( $h['lng'], 6 ),
			'rule'     => array(
				'jur'     => $rule['jur'],
				'name'    => $rule['name'],
				'line'    => $rule['home_line'],
				'url'     => '' !== (string) $rule['home_url'] ? $rule['home_url'] : $rule['url'],
				'section' => '' !== (string) $rule['home_section'] ? $rule['home_section'] : $rule['section'],
				'home'    => $rule['home'],
				'wait'    => (bool) $rule['wait'],
			),
			'fits'     => $h['fits'],
			'state'    => 'ask',
			'days'     => $days,
			'stay'     => $stay,
		);
	}

	/* ------------------------------------------------------------------ Do it: the homes among the pins */

	/** The homes about to be booked, as Jobs offers them now to this person, and to whoever the drop is for; null when all are. */
	public static function check( array $homes, $uid, $for ) {
		if ( ! $homes ) {
			return null;
		}
		$r = self::at( array_map( function ( $p ) { return array( $p['lat'], $p['lng'] ); }, $homes ), self::STILL_M );
		if ( null === $r ) {
			return self::unread();
		}
		$projects = array_column( $r['homes'], 'project' );
		$keys     = array_column( $r['homes'], 'home' );
		foreach ( $homes as $p ) {
			if ( ! in_array( $p['project'], $projects, true ) && ! in_array( $p['home'], $keys, true ) ) {
				/* translators: %s: "The customer's home (Near Example Ave)" */
				return $r['cut'] ? self::unread() : self::err( 'home_gone', sprintf( __( '%s is not offered to you any more.', 'zorderz' ), self::label( $p['where'] ) ) . ' ' . self::not_this_one(), 409 );
			}
			if ( (int) $for !== (int) $uid && ! self::may_answer( $p['project'], $for ) ) {
				/* translators: 1: "The customer's home (Near Example Ave)", 2: a person's initials */
				return self::err( 'not_theirs', sprintf( __( '%1$s: %2$s may not open that customer\'s Project. Tap Not this one on it, or book the drop for yourself.', 'zorderz' ), self::label( $p['where'] ), ZRP_Mkt::initials( $for ) ), 409 );
			}
		}
		return null;
	}

	/** The same homes with the signs' lock held: whether a homeowner said no since they were offered; null when none did. */
	public static function check_no( array $homes ) {
		$no = $homes ? self::refused() : array();
		if ( null === $no ) {
			return self::unread();
		}
		foreach ( $homes as $p ) {
			if ( self::said_no( $no, $p['project'], $p['home'], $p['lat'], $p['lng'] ) ) {
				// one merely beside a home that said no: nothing is said of the neighbour, whose Project this person may not open
				$words = self::said_no( $no, $p['project'], $p['home'], $p['lat'], $p['lng'], self::SAME_M )
					/* translators: %s: "The customer's home (Near Example Ave)" */
					? __( '%s: the homeowner said no.', 'zorderz' )
					/* translators: %s: "The customer's home (Near Example Ave)" */
					: __( '%s can\'t be booked now.', 'zorderz' );
				return self::err( 'said_no', sprintf( $words, self::label( $p['where'] ) ) . ' ' . self::not_this_one(), 409 );
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ POST signs/home/<sign>/answer */

	/** They said yes, or They said no, on a home's pin. */
	public static function rest_answer( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$ans = $req->get_param( 'answer' );
		if ( ! in_array( $ans, array( 'yes', 'no' ), true ) ) {
			return self::err( 'answer', __( 'What did the homeowner say: yes or no?', 'zorderz' ), 400 );
		}
		$s = ZRP_Book::ready() ? ZRP_Mkt::sign( (int) $req->get_param( 'id' ) ) : null;
		$p = $s ? ZRP_Mkt::get( (int) $s['placement_id'] ) : null;
		$e = self::may_save( $s, $p, $ans, $uid );
		if ( $e ) {
			return $e;
		}
		$project = self::project_of( $s );
		if ( ! has_filter( self::ANSWER ) || '' === $project ) {
			return self::err( 'no_jobs', __( 'A homeowner\'s answer is saved on the Project, and Projects can\'t take it on this site just now.', 'zorderz' ), 503 );
		}
		if ( 'yes' === $ans ) {
			$no = self::refused();   // a no saved for this home on another drop holds here too
			if ( null === $no ) {
				return self::err( 'busy', __( 'The homeowners\' answers can\'t be read just now. Try again.', 'zorderz' ), 503 );
			}
			if ( self::said_no( $no, $project, (string) $s['plan_home'], $s['plan_lat'], $s['plan_lng'], self::SAME_M ) ) {
				return self::err( 'said_no', __( 'The homeowner said no (saved on another drop), so that home stays off.', 'zorderz' ), 409 );
			}
		}
		$old = (string) $s['plan_ok'];
		$now = ZRP_Mkt::utc();
		$was = self::claim( $s, $ans, $uid, $now );
		if ( '' === $was ) {
			$x = ZRP_Mkt::sign( (int) $s['id'] );
			return $x && (string) $x['plan_ok'] !== $old
				? self::err( 'answered', __( 'Someone saved the homeowner\'s answer a moment ago. Look again.', 'zorderz' ), 409 )
				: self::err( 'changed', __( 'That sign changed meanwhile. Look again.', 'zorderz' ), 409 );
		}
		// a no after a yes, here or on another drop of this home, is the homeowner changing their mind; Jobs writes it so
		$before = 'no' === $ans && '' === $old && self::yes_elsewhere( $s, $project ) ? 'yes' : $old;
		$r      = self::tell_jobs( array( 'project_id' => $project, 'answer' => $ans, 'user_id' => (int) $uid, 'asked' => (int) $p['user_id'] === (int) $uid, 'was' => $before ) );
		if ( empty( $r['ok'] ) ) {
			return self::not_written( $s, $was, $ans, $uid, $now, $r );
		}
		$line = 'yes' === $ans ? self::yes_line( (int) $s['id'] ) : self::take_no( $s, $was, $before, $project, $uid, $now );
		$q    = ZRP_Mkt::get( (int) $p['id'] );
		$item = $q && ZRP_Mkt::sees( $q, $uid ) ? ZRP_Mkt::shape( $q, $uid, true ) : ( $q ? ZRP_Mkt::called_off_item( $q, $uid ) : null );
		return rest_ensure_response( array( 'ok' => true, 'id' => (int) $p['id'], 'item' => $item, 'line' => $line ) );
	}

	/**
	 * Why this answer cannot be saved here; null when it can. A yes: while the pin waits or its sign stands. A no: always, on a
	 * drop still listed, whatever became of the pin, and on one called off, from whoever still sees its card.
	 */
	private static function may_save( $s, $p, $ans, $uid ) {
		$off = $p && 'no' === $ans && ZRP_Mkt::sees_called_off( $p, $uid );
		if ( ! $s || 'home' !== (string) $s['plan_kind'] || ! $p || ! ( $off || ZRP_Mkt::sees( $p, $uid ) ) ) {
			return self::err( 'not_found', __( 'That customer\'s home is not on a drop of yours.', 'zorderz' ), 404 );
		}
		$old = (string) $s['plan_ok'];
		if ( 'no' === $old || $ans === $old ) {
			return self::err( 'answered', 'no' === $old ? __( 'Already saved: the homeowner said no.', 'zorderz' ) : __( 'Already saved: the homeowner said yes.', 'zorderz' ), 409 );
		}
		$live = in_array( $p['state'], array( 'planned', 'out' ), true );
		$ok   = 'yes' === $ans
			? $live && in_array( $s['state'], array( 'planned', 'out' ), true )
			: ( $live || $off || 'back' === $p['state'] ) && in_array( $s['state'], array( 'planned', 'out', 'back', 'missing', 'undone' ), true );
		if ( $ok ) {
			return null;
		}
		return 'yes' === $ans && in_array( $s['state'], array( 'back', 'missing' ), true )
			? self::err( 'gone', __( 'That sign is not out any more: only a no can be saved on it now.', 'zorderz' ), 409 )
			: self::err( 'gone', __( 'That home is not on the drop any more.', 'zorderz' ), 409 );
	}

	/**
	 * One write that saves an answer on a home's row and, in the same write, what it makes of the pin: 'off' takes it off the
	 * drop, 'due' makes its sign due now. Only while the row is in one of $states and its answer is $from (null: any but a no).
	 */
	private static function write( $id, $from, $ans, $uid, $now, array $states, $then = '' ) {
		global $wpdb;
		$more = array( '' => '', 'off' => ", state = 'undone'", 'due' => ', due_at = CASE WHEN due_at IS NULL OR due_at > %s THEN %s ELSE due_at END' );
		$args = array_merge( array( $ans, (int) $uid, $now, $now ), 'due' === $then ? array( $now, $now ) : array(), array( (int) $id ), null === $from ? array() : array( $from ), $states );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); what is added is one of a few fixed texts; every value is a placeholder
		return (bool) $wpdb->query( $wpdb->prepare(
			'UPDATE ' . ZRP_Mkt::t_sign() . ' SET plan_ok = %s, plan_ok_by = %d, plan_ok_at = %s, updated_at = %s' . $more[ $then ]
			. ' WHERE id = %d AND ' . ( null === $from ? "plan_ok <> 'no'" : 'plan_ok = %s' ) . ' AND state IN ( ' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ' )',
			$args
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * A no saved on a row, by the state it is in at that very moment: a pin that waits comes off its drop, a sign that stands is
	 * due now, and for one picked up, missing or left off the answer alone is kept. So a photo that lands while the answer is
	 * saved never leaves a sign standing on it.
	 *
	 * @return string 'planned', 'out' or 'off': what the row was; '' when nothing was written
	 */
	private static function write_no( $id, $from, $uid, $now ) {
		if ( self::write( $id, $from, 'no', $uid, $now, array( 'planned' ), 'off' ) ) {
			return 'planned';
		}
		if ( self::write( $id, $from, 'no', $uid, $now, array( 'out' ), 'due' ) ) {
			return 'out';
		}
		return self::write( $id, $from, 'no', $uid, $now, array( 'back', 'missing', 'undone' ) ) ? 'off' : '';
	}

	/** The answer claimed on its own row before Jobs is asked, so one press wins: what the row was, or '' when another won. */
	private static function claim( array $s, $ans, $uid, $now ) {
		if ( 'no' === $ans ) {
			return self::write_no( (int) $s['id'], (string) $s['plan_ok'], $uid, $now );
		}
		return self::write( (int) $s['id'], (string) $s['plan_ok'], 'yes', $uid, $now, array( 'planned', 'out' ) ) ? 'yes' : '';
	}

	/**
	 * Jobs did not write the answer: the pin as it was, a yes taken back being the yes again with who and when. It is put back
	 * from the row as it is now: a photo that landed meanwhile made the pin its sign, which stays placed, due by its own days.
	 */
	private static function not_written( array $s, $was, $ans, $uid, $now, $r ) {
		global $wpdb;
		$sid  = (int) $s['id'];
		$old  = (string) $s['plan_ok'];
		$back = array( 'plan_ok' => $old, 'plan_ok_by' => '' === $old ? null : (int) $s['plan_ok_by'], 'plan_ok_at' => '' === $old ? null : (string) $s['plan_ok_at'] );
		$mine = array( 'id' => $sid, 'plan_ok' => $ans, 'plan_ok_by' => (int) $uid, 'plan_ok_at' => $now );   // this press's claim and no other
		$x    = ZRP_Mkt::sign( $sid );
		$more = array();
		if ( $x && 'planned' === $was && 'undone' === $x['state'] ) {
			$more = array( 'state' => 'planned' );
		} elseif ( $x && 'out' === $x['state'] ) {
			$due  = 'out' === $was && 'out' === $s['state'] ? ( $s['due_at'] ?: null ) : self::due_of( $x );
			$more = '' === $due ? array() : array( 'due_at' => $due );
		}
		if ( ! $x || ! $wpdb->update( ZRP_Mkt::t_sign(), $back + $more, $mine + array( 'state' => $x['state'] ) ) ) {
			$wpdb->update( ZRP_Mkt::t_sign(), $back, $mine );   // changed again meanwhile: the answer only
		}
		$q = ZRP_Mkt::get( (int) $s['placement_id'] );
		if ( $q && in_array( $q['state'], array( 'out', 'back' ), true ) ) {
			ZRP_Mkt::settle( (int) $q['id'] );   // never a booked drop: settling it would start it
		}
		$why = is_array( $r ) && is_string( $r['message'] ?? null ) ? $r['message'] : '';
		return self::err( is_array( $r ) ? 'not_saved' : 'no_jobs', '' !== $why ? $why : __( 'It could not be saved on the Project just now. Try again.', 'zorderz' ), ! is_array( $r ) ? 503 : ( 'not_yours' === ( $r['code'] ?? '' ) ? 403 : 409 ) );
	}

	/** When a placed sign is due by its own days: its stay at a home or elsewhere, or its pin's days when fewer; ''. */
	private static function due_of( array $s ) {
		$at   = ZRP_Mkt::ts( $s['placed_at'] );
		$days = ZRP_Mkt::sign_days( ! empty( $s['at_home'] ) );
		$cap  = (int) $s['plan_days'];
		return $at ? ZRP_Mkt::utc( $at + ( $cap > 0 ? min( $days, $cap ) : $days ) * 86400 ) : '';
	}

	private static function yes_line( $sid ) {
		$x = ZRP_Mkt::sign( $sid );
		return $x && 'no' === (string) $x['plan_ok']   // a no saved on another drop of this home while Jobs wrote this yes
			? __( 'Saved on the Project, but the homeowner\'s no came in on another drop at the same moment: that home stays off.', 'zorderz' )
			: __( 'Saved on the Project: the homeowner said yes. Place that sign when you are there.', 'zorderz' );
	}

	/** A no that Jobs wrote: this drop, every other booking of the home, and the words for all of it. */
	private static function take_no( array $s, $was, $before, $project, $uid, $now ) {
		$x    = ZRP_Mkt::sign( (int) $s['id'] );   // a photo that landed while Jobs wrote made the pin its sign
		$line = array( 'yes' === $before ? __( 'Saved on the Project: the homeowner changed their mind and said no.', 'zorderz' ) : __( 'Saved on the Project: the homeowner said no.', 'zorderz' ) );
		if ( $x && 'out' === $x['state'] ) {
			$line[] = __( 'Pick that sign up; the home will not be offered again.', 'zorderz' );
		} else {
			$line[] = 'planned' === $was ? __( 'That home is off the drop and will not be offered again.', 'zorderz' ) : __( 'That home will not be offered again.', 'zorderz' );
		}
		if ( self::after_no( (int) $s['placement_id'], $uid, $now ) ) {
			$line[] = __( 'The drop had no other sign, so it is called off.', 'zorderz' );
		}
		list( $off, $due, $gone ) = self::no_elsewhere( $s, $project, $uid, $now );
		if ( $off ) {
			/* translators: %d: how many other drops */
			$line[] = 1 === $off ? __( 'It was booked on another drop too, and is off that one.', 'zorderz' ) : sprintf( _n( 'It was booked on %d other drop too, and is off it.', 'It was booked on %d other drops too, and is off them.', $off, 'zorderz' ), $off );
		}
		if ( $gone ) {
			/* translators: %d: how many drops */
			$line[] = 1 === $gone && 1 === $off ? __( 'That one had no other sign and is called off.', 'zorderz' ) : sprintf( _n( '%d of them had no other sign and is called off.', '%d of them had no other sign and are called off.', $gone, 'zorderz' ), $gone );
		}
		if ( $due ) {
			/* translators: %d: how many signs */
			$line[] = 1 === $due ? __( 'A sign of ours at that home is due to be picked up now.', 'zorderz' ) : sprintf( _n( '%d sign of ours at that home is due to be picked up now.', '%d signs of ours at that home are due to be picked up now.', $due, 'zorderz' ), $due );
		}
		ZRP_Signs::$memo     = null;
		ZRP_Sign_Find::$ours = null;
		return implode( ' ', $line );
	}

	/* ------------------------------------------------------------------ the same home on other drops */

	/**
	 * The other rows of this home that carry no "no" yet: the same Project, the same home, or the very same point. Never a house
	 * merely near it: that is another customer's. A read that fails gives none; the no saved on its own row holds.
	 */
	private static function home_rows( array $s, $project ) {
		global $wpdb;
		$home = (string) $s['plan_home'];
		$or   = array();
		$args = array( (int) $s['id'] );
		if ( '' !== $project ) {
			$or[] = 'plan_project = %s OR home_project = %s';
			array_push( $args, $project, $project );
		}
		if ( '' !== $home ) {
			$or[]   = 'plan_home = %s';
			$args[] = $home;
		}
		if ( is_numeric( $s['plan_lat'] ) && is_numeric( $s['plan_lng'] ) ) {
			$n    = 2 * self::SAME_M / 110540;   // twice as wide as it counts: which ones do is worked out below
			$e    = $n / max( 0.05, cos( deg2rad( (float) $s['plan_lat'] ) ) );
			$or[] = 'plan_lat BETWEEN %f AND %f AND plan_lng BETWEEN %f AND %f';
			array_push( $args, $s['plan_lat'] - $n, $s['plan_lat'] + $n, $s['plan_lng'] - $e, $s['plan_lng'] + $e );
		}
		if ( ! $or ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_sign() . " WHERE plan_kind = 'home' AND plan_ok <> 'no' AND id <> %d AND ( ( " . implode( ' ) OR ( ', $or ) . ' ) ) ORDER BY id ASC', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); the added conditions are fixed texts; every value is a placeholder
		return array_values( array_filter( is_array( $rows ) ? $rows : array(), function ( $r ) use ( $s, $project, $home ) {
			return self::same_customer( $r, $project, $home )
				|| ( is_numeric( $s['plan_lat'] ) && is_numeric( $r['plan_lat'] ) && ZRP_Mkt::dist( $s['plan_lat'], $s['plan_lng'], $r['plan_lat'], $r['plan_lng'] ) <= self::SAME_M );
		} ) );
	}

	private static function same_customer( array $r, $project, $home ) {
		return ( '' !== $project && in_array( $project, array( (string) $r['plan_project'], (string) $r['home_project'] ), true ) ) || ( '' !== $home && (string) $r['plan_home'] === $home );
	}

	/** Did this home say yes on another drop? By its Project or the home alone, never by where it stands: another customer's yes is not theirs. */
	private static function yes_elsewhere( array $s, $project ) {
		foreach ( self::home_rows( $s, $project ) as $r ) {
			if ( 'yes' === (string) $r['plan_ok'] && self::same_customer( $r, $project, (string) $s['plan_home'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A no saved on one row is every row's of that home, with the same who and when: so no card asks again, and no second line is
	 * written on the Project. A sign put at that home on its own, joined to its Project, is due now as well.
	 *
	 * @return array{0:int,1:int,2:int} pins taken off, signs made due, drops called off
	 */
	private static function no_elsewhere( array $s, $project, $uid, $now ) {
		global $wpdb;
		$t     = ZRP_Mkt::t_sign();
		$did   = array( 'planned' => 0, 'out' => 0, 'off' => 0 );
		$drops = array();
		foreach ( self::home_rows( $s, $project ) as $r ) {
			$was = self::write_no( (int) $r['id'], null, $uid, $now );
			if ( '' !== $was ) {
				$did[ $was ]++;
			}
			if ( 'planned' === $was || 'out' === $was ) {
				$drops[ (int) $r['placement_id'] ] = true;
			}
		}
		if ( '' !== $project ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
			$own = $wpdb->get_results( $wpdb->prepare( 'SELECT id, placement_id FROM ' . $t . " WHERE state = 'out' AND at_home = 1 AND plan_kind <> 'home' AND home_project = %s", $project ), ARRAY_A );
			foreach ( is_array( $own ) ? $own : array() as $r ) {
				if ( $wpdb->query( $wpdb->prepare( 'UPDATE ' . $t . " SET due_at = %s, updated_at = %s WHERE id = %d AND state = 'out' AND ( due_at IS NULL OR due_at > %s )", $now, $now, (int) $r['id'], $now ) ) ) {
					$did['out']++;
					$drops[ (int) $r['placement_id'] ] = true;
				}
			}
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		}
		$gone = 0;
		foreach ( array_keys( $drops ) as $drop ) {
			$gone += self::after_no( $drop, $uid, $now ) ? 1 : 0;
		}
		return array( $did['planned'], $did['out'], $gone );
	}

	/**
	 * A drop a no took a pin off. Booked, with no pin left: called off, in one write that looks at its pins again, so one still
	 * there keeps it. Its time is the no's, which is how its card says why. Started: its due day and place worked out again, and
	 * never called off here, since the photo of a sign already put on that lawn may still be on its way. True when called off.
	 */
	private static function after_no( $drop, $uid, $now ) {
		global $wpdb;
		$q = ZRP_Mkt::get( (int) $drop );
		if ( ! $q || 'signs' !== $q['kind'] ) {
			return false;
		}
		if ( 'out' === $q['state'] ) {
			ZRP_Mkt::settle( (int) $drop );
		}
		if ( 'planned' !== $q['state'] || ZRP_Sign_Find::planned( (int) $drop ) ) {
			return false;
		}
		return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE ' . ZRP_Mkt::t_place() . " SET state = 'undone', undone_at = %s, cancelled_at = %s, cancelled_by = %d, updated_at = %s WHERE id = %d AND state = 'planned' AND NOT EXISTS ( SELECT 1 FROM " . ZRP_Mkt::t_sign() . " s WHERE s.placement_id = %d AND s.state <> 'undone' )", $now, $now, (int) $uid, $now, (int) $drop, (int) $drop ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names from t_place() and t_sign(); every value is a placeholder
	}

	/* ------------------------------------------------------------------ what a drop's card asks */

	/** How many of a drop's homes, booked or placed, still wait for their homeowner's answer. */
	public static function asking( $drop ) {
		global $wpdb;
		return ZRP_Book::ready() ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZRP_Mkt::t_sign() . " WHERE placement_id = %d AND plan_kind = 'home' AND plan_ok = '' AND state IN ( 'planned', 'out' )", (int) $drop ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
	}

	/** Did a homeowner's no take one of this drop's pins before its sign was placed? */
	public static function no_took( $drop ) {
		global $wpdb;
		return ZRP_Book::ready() && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZRP_Mkt::t_sign() . " WHERE placement_id = %d AND plan_kind = 'home' AND state = 'undone' AND plan_ok = 'no' AND lat IS NULL", (int) $drop ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
	}

	/**
	 * A drop's homes that are off it with no "no" saved: left off, or their sign removed. Its card lists them, so a homeowner's no
	 * that reaches someone later can still be saved. One said no to on another drop is not asked about again. $no: refused()'s
	 * answer when the caller has it; false to read it here; null (it could not be read) leaves every home listed.
	 */
	public static function off( $drop, $no = false ) {
		global $wpdb;
		if ( ! ZRP_Book::ready() ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_sign() . " WHERE placement_id = %d AND state = 'undone' AND plan_kind = 'home' AND plan_ok <> 'no' ORDER BY n ASC, id ASC", (int) $drop ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		$rows = is_array( $rows ) ? $rows : array();
		$no   = false === $no && $rows ? self::refused() : $no;
		$out  = array();
		foreach ( $rows as $s ) {
			$project = self::project_of( $s );
			if ( ! is_array( $no ) || ! self::said_no( $no, $project, (string) $s['plan_home'], $s['plan_lat'], $s['plan_lng'], self::SAME_M ) ) {
				$out[] = array( 'id' => (int) $s['id'], 'n' => (int) $s['n'], 'where' => (string) $s['plan_where'], 'city' => (string) $s['plan_city'], 'removed' => null !== $s['lat'], 'home' => array( 'project' => $project, 'ok' => (string) $s['plan_ok'] ) );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ which photo is of a home */

	/**
	 * Is this point within reach of one of the drop's homes, whatever became of its pin? A photo taken there may show that
	 * customer's home whichever sign it proves, so it stays its taker's own. A list that cannot be read counts as near.
	 */
	public static function near_pin( $drop, $lat, $lng ) {
		global $wpdb;
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || ! ZRP_Book::ready() ) {
			return false;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT plan_lat, plan_lng FROM ' . ZRP_Mkt::t_sign() . " WHERE placement_id = %d AND plan_kind = 'home' AND plan_lat IS NOT NULL AND plan_lng IS NOT NULL", (int) $drop ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return true;
		}
		foreach ( $rows as $r ) {
			if ( ZRP_Mkt::dist( $lat, $lng, $r['plan_lat'], $r['plan_lng'] ) <= ZRP_Sign_Find::HOME_PIN_M ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The home's pin a photo belongs to though "They said no" took it off before the photo landed: the sign was put on that lawn
	 * first, so it is that pin's sign, due now. The nearest never placed within reach, for a photo taken before the no; one with
	 * no time of its own ($known false) counts as such when it lands within WAIT_S of the no: a sign picked up early does less
	 * harm than one left standing after a no. Not when a corner of the drop is nearer than the house. Null otherwise.
	 */
	public static function no_pin_for( $drop, $lat, $lng, $at, $known = true ) {
		global $wpdb;
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || ! ZRP_Book::ready() ) {
			return null;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_sign() . " WHERE placement_id = %d AND state = 'undone' AND plan_kind = 'home' AND plan_ok = 'no' AND lat IS NULL AND plan_lat IS NOT NULL AND plan_lng IS NOT NULL", (int) $drop ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		$best = null;
		foreach ( is_array( $rows ) ? $rows : array() as $s ) {
			$no = ZRP_Mkt::ts( $s['plan_ok_at'] );
			$d  = ZRP_Mkt::dist( $lat, $lng, $s['plan_lat'], $s['plan_lng'] );
			if ( $no && ( $known ? (int) $at < $no : ZRP_Mkt::now() - $no <= ZRP_Sign_Find::WAIT_S ) && $d <= ZRP_Sign_Find::HOME_PIN_M && ( ! $best || $d < $best[1] ) ) {
				$best = array( $s, $d );
			}
		}
		return $best && ! ZRP_Sign_Find::corner_nearer( $drop, $lat, $lng, $best[1] ) ? $best[0] : null;
	}
}
