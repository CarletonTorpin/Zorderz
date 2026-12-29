<?php
/**
 * ZRP_Book -- a trailer booked ahead: Do it on a spot's card, then Drop it off, Move it or Call it off.
 *
 *   A BOOKING IS A LOG WHOSE STATE IS "planned". It has no table of its own: wp_zrp_placements keeps the plan in columns of
 *   its own (plan_*, booked_*, cancelled_*). lat and lng stay the proof photo's, where the trailer really stood: a booking
 *   has none until it is dropped off.
 *
 *     Do it -> BOOKED -- Drop it off (out, Incomplete) -- the photo that counts -> OUT -- as any log -> BACK
 *                |  +- Move it: another day, the same booking
 *                +---- Call it off, or Undo: taken back, kept with who and when
 *
 *   ONE TRAILER, ONE PLACE. A trailer is busy over every booking, and over every parking that is out: one its photo proved,
 *   from when it was placed until it is due back, or now when that has passed; one logged and never proven, two days from
 *   the log (a booking dropped off, its booked stay when that is longer), then not at all; one picked up, until Pick up was
 *   pressed. A booking may not overlap one: clash(). Presses go one at a time (lock(), held from the check to the check
 *   after the write), and if two still meet, the lower id stands.
 *
 *   NOT A PLACE UNTIL IT STANDS THERE. Nothing is at a booked spot yet, so no photo or note is ever filed by it, and other
 *   apps that ask what stands somewhere are not told of it.
 *
 *   SAID, NEVER REFUSED: a trailer dropped off away from its booked spot. Its photo says where it is; the card says how far
 *   that is from the spot.
 *
 * WHO. Anyone who may take a trailer books it for themselves. The admin tier and the roles in booker_roles() (the office and
 * sales; a business sets its own) also book for others who may take one. Never the shared device or an account in Privacy
 * View. Nobody is notified: a booking shows on its person's My next and in Coming up. A place's rule is asked again on the
 * server at Do it and at Move: one read or corrected since the card was drawn wins.
 *
 * It needs the trailer's own search (ZRP_Trailer, ZRP_Rules) to make or move a booking; dropping off, calling off and the
 * check for clashes work without it. A business with no trailers has nothing to book, and is told so.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Book {

	const DB_FROM      = '1.1.0';  // the tables' version that has a booking's columns
	const NEAR_M       = 150;      // dropped off farther than this from its booked spot: the card says how far
	const DROP_EARLY_S = 86400;    // Drop it off from a day before the booked time
	const STEP_FROM_H  = 17;       // My next shows it from this hour the evening before
	const HERE_M       = 300;      // a parking or a booking this close to a spot: the spot is not fresh
	const FRESH_DAYS   = 30;       // a parking this recent counts against a spot
	const AHEAD_DAYS   = 14;       // and a booking this soon
	const MOVE_DAYS    = 7;        // Move it: to a day the forecast reaches
	const OUT_GUESS_S  = 172800;   // a parking with no due time, or never proven: busy this long
	const BOOKER_ROLES = array( 'zdz_sales', 'zdz_operator' );
	const MAX_DAY      = 20;       // bookings a person may make in a day

	/** recent_here()'s rows, read once per request: a search asks for every candidate spot. */
	public static $here = array();

	/** The named locks this request holds: only these are given back. */
	private static $held = array();

	/* ------------------------------------------------------------------ setting up */

	public static function hook() {
		add_action( 'zrp_rest_routes', array( __CLASS__, 'routes' ), 10, 0 );
	}

	public static function ready() {
		return version_compare( (string) get_option( 'zrp_db_version', '0' ), self::DB_FROM, '>=' );
	}

	public static function routes() {
		$add = function ( $path, $method, $cb ) {
			register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . $path, array( 'methods' => $method, 'callback' => ZRP_Events::wrap( array( __CLASS__, $cb ) ), 'permission_callback' => array( 'ZRP_Mkt', 'may_rest' ) ) );
		};
		$add( '/trailer/book', 'POST', 'rest_book' );
		$add( '/trailer/now', 'GET', 'rest_now' );
		$add( '/mkt/(?P<id>\d+)/drop', 'POST', 'rest_drop' );
		$add( '/mkt/(?P<id>\d+)/move', 'POST', 'rest_move' );
		$add( '/mkt/(?P<id>\d+)/cancel', 'POST', 'rest_cancel' );
	}

	private static function err( $code, $msg, $status = 400, array $data = array() ) {
		return new WP_Error( $code, $msg, array( 'status' => $status ) + $data );
	}

	/* ------------------------------------------------------------------ one press at a time */

	/**
	 * One booking press at a time, from its check to the check after its write (Do it, Move, Change, Undo back to booked).
	 * One lock, "trailers", for all of them, because Do it may choose any free trailer. It is MySQL's named lock, waited for
	 * $wait seconds (0 asks without waiting). A database without one, or one that gives no answer, is not a reason to refuse:
	 * the check after each write still keeps a single booking.
	 *
	 * @return bool false: another press holds it
	 */
	public static function lock( $name, $wait = 5 ) {
		global $wpdb;
		if ( ! self::mysql() ) {
			return true;
		}
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::lock_name( $name ), max( 0, min( 30, (int) $wait ) ) ) );
		if ( '1' === (string) $got ) {
			self::$held[ (string) $name ] = true;
			return true;
		}
		if ( null !== $got ) {
			return false;
		}
		static $told = false;
		if ( ! $told ) {
			$told = true;
			error_log( 'Route Planner: the database gave no answer to a lock, so booking goes on without it.' );
		}
		return true;
	}

	/** Does this request really hold that lock (the database said yes)? */
	public static function held( $name ) { return ! empty( self::$held[ (string) $name ] ); }

	public static function unlock( $name ) {
		global $wpdb;
		if ( self::held( $name ) ) {
			unset( self::$held[ (string) $name ] );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name( $name ) ) );
		}
	}

	/** Two sites on one database server never wait for each other. */
	private static function lock_name( $name ) {
		global $wpdb;
		return 'zrp_book_' . substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $name ), 0, 20 );
	}

	/** The site's database is MySQL or MariaDB, spoken to as WordPress does. */
	private static function mysql() {
		global $wpdb;
		if ( ! empty( $wpdb->is_mysql ) ) {
			return true;
		}
		try {
			return isset( $wpdb->dbh ) && $wpdb->dbh instanceof mysqli;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/* ------------------------------------------------------------------ who */

	/** The roles that may book for someone else, besides the admin tier. A business sets its own with zrp_booker_roles. */
	public static function booker_roles() {
		$r = apply_filters( 'zrp_booker_roles', self::BOOKER_ROLES );
		return is_array( $r ) ? array_values( array_filter( $r, 'is_string' ) ) : array();   // an answer that is no list opens it to nobody
	}

	public static function may_book_for_others( $uid ) {
		$uid = (int) $uid;
		if ( ! ZRP_Mkt::may_log( $uid ) ) {
			return false;
		}
		$u = ZRP_Mkt::is_admin( $uid ) ? null : get_userdata( $uid );
		return ZRP_Mkt::is_admin( $uid ) || ( $u && array_intersect( (array) $u->roles, self::booker_roles() ) );
	}

	/** May move a booking or call it off: whoever it is for, the admin tier, and whoever booked it while they may still book for others. */
	public static function may_plan( array $p, $uid ) {
		$uid = (int) $uid;
		if ( 'planned' !== $p['state'] || ! ZRP_Mkt::may_log( $uid ) ) {
			return false;
		}
		return (int) $p['user_id'] === $uid || ZRP_Mkt::is_admin( $uid ) || ( (int) ( $p['booked_by'] ?? 0 ) === $uid && self::may_book_for_others( $uid ) );
	}

	/** The people a booker may book for: everyone who may take a trailer. [ { id, who: initials, name, me } ], at most 60. */
	public static function people( $uid ) {
		if ( ! self::may_book_for_others( $uid ) || ! function_exists( 'get_users' ) ) {
			return array();
		}
		$out = array();
		$everybody = (array) get_users( array( 'number' => 300, 'orderby' => 'display_name', 'fields' => array( 'ID', 'display_name' ) ) );
		if ( function_exists( 'zdz_people_ready' ) ) {
			zdz_people_ready( $everybody );
		}
		foreach ( $everybody as $u ) {
			$id = is_object( $u ) ? (int) $u->ID : 0;
			if ( $id > 0 && count( $out ) < 60 && ZRP_Mkt::may_tow( $id ) ) {
				$out[] = array( 'id' => $id, 'who' => ZRP_Mkt::initials( $id ), 'name' => mb_substr( (string) $u->display_name, 0, 60 ), 'me' => $id === (int) $uid );
			}
		}
		return $out;
	}

	/** What the page needs to book: whether it can, the trailers this person may take, their last one, and who they may book for. */
	public static function options( $uid ) {
		$uid = (int) $uid;
		if ( ! self::ready() || ! ZRP_Mkt::trailers( true ) || ( ! ZRP_Mkt::may_tow( $uid ) && ! self::may_book_for_others( $uid ) ) ) {
			return array( 'on' => 0 );
		}
		return array(
			'on'       => 1,
			'trailers' => array_values( array_map( function ( $t ) { return array( 'key' => $t['key'], 'name' => $t['name'] ); }, ZRP_Mkt::trailers_for( $uid ) ) ),
			'trailer'  => (string) get_user_meta( $uid, ZRP_Mkt::META_TR, true ),
			'people'   => self::people( $uid ),
			'tow'      => ZRP_Mkt::may_tow( $uid ) ? 1 : 0,
		);
	}

	/* ------------------------------------------------------------------ one trailer, one place */

	/** When a row holds its trailer: [ from, to ] as timestamps, or null when it holds nothing. */
	public static function window( array $r ) {
		$now = ZRP_Mkt::now();
		if ( 'planned' === $r['state'] ) {
			$a = ZRP_Mkt::ts( $r['plan_at'] );
			$b = ZRP_Mkt::ts( $r['plan_due'] );
			return $a && $b > $a ? array( $a, $b ) : null;
		}
		if ( 'out' !== $r['state'] ) {
			return null;
		}
		$a = ZRP_Mkt::ts( $r['placed_at'] ) ?: ZRP_Mkt::ts( $r['created_at'] );
		if ( ! empty( $r['end_logged_at'] ) ) {
			return array( $a, max( $a + 1, ZRP_Mkt::ts( $r['end_logged_at'] ) ) );   // picked up, its photo perhaps still on its way
		}
		if ( empty( $r['start_ok'] ) ) {
			$stay = ! empty( $r['booked_at'] ) ? ZRP_Mkt::ts( $r['plan_due'] ?? null ) - ZRP_Mkt::ts( $r['plan_at'] ?? null ) : 0;
			$b    = $a + max( self::OUT_GUESS_S, $stay );
			return $now < $b ? array( $a, $b ) : null;
		}
		return array( $a, max( ZRP_Mkt::ts( $r['due_at'] ) ?: $a + self::OUT_GUESS_S, $now + 1 ) );   // overdue: busy until it is back
	}

	/**
	 * The oldest booking or parking of this trailer that overlaps [ from, to ), or null. $not: a row to leave out (the one
	 * being moved). $before: only rows made before this id, for the check after a write (the lower id stands).
	 */
	public static function clash( $trailer, $from, $to, $not = 0, $before = 0 ) {
		global $wpdb;
		$args = array( (string) $trailer, (int) $not );
		if ( $before ) {
			$args[] = (int) $before;
		}
		array_push( $args, ZRP_Mkt::utc( (int) $from ), ZRP_Mkt::utc( (int) $to ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_place() . " WHERE kind = 'trailer' AND trailer = %s AND id <> %d" . ( $before ? ' AND id < %d' : '' ) . " AND ( ( state = 'planned' AND plan_due > %s AND plan_at < %s ) OR state = 'out' ) ORDER BY id DESC LIMIT 500", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); the added condition is a fixed text; every value is a placeholder
		$hit  = null;
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$w = self::window( $r );
			if ( $w && (int) $from < $w[1] && $w[0] < (int) $to && ( ! $hit || (int) $r['id'] < (int) $hit['id'] ) ) {
				$hit = $r;
			}
		}
		return $hit;
	}

	/** May this person be told whose a trailer is and where it stands: their own, or for staff and the admin tier. */
	private static function told( array $r, $uid ) {
		return (int) $r['user_id'] === (int) $uid || in_array( self::tier( $uid ), array( 'admin', 'staff' ), true );
	}

	/**
	 * Why a trailer is not free: "Big trailer is booked Mon, Jan 5, 9 am to Wed, Jan 7, 9 am (AE)." or "Big trailer is out at
	 * Example Pkwy until ...". Someone on the viewer tier is told only that it is booked, or out, when it is not theirs.
	 */
	public static function clash_words( array $c, $key, $uid = null ) {
		$name = self::name( array( 'trailer' => $key ) );
		$uid  = null === $uid ? (int) get_current_user_id() : (int) $uid;
		if ( ! self::told( $c, $uid ) ) {
			/* translators: %s: a trailer's name */
			return sprintf( 'planned' === $c['state'] ? __( '%s is booked then.', 'zorderz' ) : __( '%s is out then.', 'zorderz' ), $name );
		}
		if ( 'planned' === $c['state'] ) {
			/* translators: 1: a trailer's name, 2: from when, 3: until when */
			$say = sprintf( __( '%1$s is booked %2$s to %3$s', 'zorderz' ), $name, ZRP_Mkt::words( ZRP_Mkt::ts( $c['plan_at'] ) ), ZRP_Mkt::words( ZRP_Mkt::ts( $c['plan_due'] ) ) );
		} else {
			$w = self::window( $c );
			/* translators: %s: a trailer's name */
			$say = sprintf( __( '%s is out', 'zorderz' ), $name );
			/* translators: 1: "Big trailer is out", 2: where */
			$say = '' !== (string) $c['where_text'] ? sprintf( __( '%1$s at %2$s', 'zorderz' ), $say, $c['where_text'] ) : $say;
			/* translators: 1: "Big trailer is out at Example Pkwy", 2: a day and time */
			$say = $w ? sprintf( __( '%1$s until %2$s', 'zorderz' ), $say, ZRP_Mkt::words( $w[1] ) ) : $say;
		}
		$who = ZRP_Mkt::initials( (int) $c['user_id'] );
		return $say . ( '' !== $who ? ' (' . $who . ')' : '' ) . '.';
	}

	/* ------------------------------------------------------------------ what a booking looks like */

	/** Its drop-off can be pressed: from a day before the booked time. */
	public static function drop_open( array $p ) {
		$a = ZRP_Mkt::ts( $p['plan_at'] );
		return $a && ZRP_Mkt::now() >= $a - self::DROP_EARLY_S;
	}

	/** Its day has passed, and it was never dropped off. */
	public static function missed( array $p ) {
		$a    = ZRP_Mkt::ts( $p['plan_at'] );
		$next = $a ? ZRP_Mkt::local_ts( ZRP_Mkt::local( $a + 86400, 'Y-m-d' ) . ' 00:00:00' ) : 0;
		return $next && ZRP_Mkt::now() >= $next;
	}

	/** A row's trailer, as the business wrote its name. */
	private static function name( array $p ) {
		return (string) ( ZRP_Mkt::trailers()[ (string) $p['trailer'] ]['name'] ?? __( 'Trailer', 'zorderz' ) );
	}

	/** "Booked", or "Booked by AE" when someone else booked it. */
	private static function booked_words( array $p ) {
		$by = (int) ( $p['booked_by'] ?? 0 );
		/* translators: %s: a person's initials */
		return $by && $by !== (int) $p['user_id'] ? sprintf( __( 'Booked by %s', 'zorderz' ), ZRP_Mkt::initials( $by ) ) : __( 'Booked', 'zorderz' );
	}

	/** A booking, shaped for a viewer who sees() it: Coming up, its drop-off as "placed", its pick-up as "due". */
	public static function shape( array $p, array $it, $viewer, $full ) {
		$a     = ZRP_Mkt::ts( $p['plan_at'] );
		$b     = ZRP_Mkt::ts( $p['plan_due'] );
		$by    = (int) ( $p['booked_by'] ?? 0 );
		$miss  = self::missed( $p );
		$open  = self::drop_open( $p );
		$signs = 'signs' === $p['kind'];
		$it    = array_merge( $it, array(
			'status'    => 'planned',
			'section'   => 'coming',
			'where'     => (string) $p['plan_where'],
			'city'      => (string) $p['plan_city'],
			'placed'    => ZRP_Mkt::words( $a ),
			'placed_at' => $a ? ZRP_Mkt::local( $a, 'Y-m-d\TH:i' ) : '',
			'due'       => ZRP_Mkt::words( $b ),
			'due_at'    => $b ? ZRP_Mkt::local( $b, 'Y-m-d\TH:i' ) : '',
			'pin'       => is_numeric( $p['plan_lat'] ) && is_numeric( $p['plan_lng'] ) ? array( round( (float) $p['plan_lat'], 6 ), round( (float) $p['plan_lng'], 6 ) ) : null,
			'photos'    => 0,
			'overdue'   => $miss,
			'mine'      => in_array( (int) $viewer, array( (int) $p['user_id'], $by ), true ),
			'next'      => array( 'do' => 'open', 'label' => __( 'Move or call it off', 'zorderz' ), 'role' => '' ),
		) );
		if ( $miss ) {
			$it['line'] = $signs ? __( 'Didn\'t happen? Start, move it or call it off.', 'zorderz' ) : __( 'Didn\'t happen? Drop it off, move it or call it off.', 'zorderz' );
		} else {
			/* translators: %s: a day and time */
			$it['line'] = self::booked_words( $p ) . ( $b && ! $signs ? ' · ' . sprintf( __( 'back %s', 'zorderz' ), ZRP_Mkt::words( $b ) ) : '' );
		}
		if ( $open ) {
			$it['next'] = $signs ? array( 'do' => 'drop', 'label' => __( 'Start', 'zorderz' ), 'role' => 'sign' ) : array( 'do' => 'drop', 'label' => __( 'Drop it off', 'zorderz' ), 'role' => 'start' );
		}
		if ( $signs ) {
			$it = self::shape_signs( $p, $it, $full );
		}
		if ( ! $full ) {
			return $it;
		}
		$plan      = self::may_plan( $p, $viewer );
		$it['can'] = array(
			'act'    => false,
			'pickup' => false,
			'undo'   => ZRP_Mkt::undoable( $p, $viewer ),
			'again'  => false,
			'drop'   => $open && ZRP_Mkt::acts( $p, $viewer ),
			'move'   => $plan,
			'cancel' => $plan,
		);
		$it['booked']  = array( 'by' => ZRP_Mkt::initials( $by ), 'for' => ZRP_Mkt::initials( (int) $p['user_id'] ), 'at' => ZRP_Mkt::words( ZRP_Mkt::ts( $p['booked_at'] ) ), 'day' => $a ? ZRP_Mkt::local( $a, 'Y-m-d' ) : '' );
		$it['created'] = ZRP_Mkt::ts( $p['created_at'] );
		return $it;
	}

	/** A booked drop of yard signs: how many pins, how many homeowners to ask first, and its design. */
	private static function shape_signs( array $p, array $it, $full ) {
		$find = class_exists( 'ZRP_Sign_Find' );
		$pins = $find ? ZRP_Sign_Find::planned( (int) $p['id'] ) : array();
		$ask  = $find ? ZRP_Sign_Find::asking( (int) $p['id'] ) : 0;
		$b    = ZRP_Mkt::ts( $p['plan_due'] );
		$it['count'] = array( 'total' => 0, 'out' => 0, 'back' => 0, 'missing' => 0, 'incomplete' => 0, 'live' => 0, 'planned' => count( $pins ), 'asking' => $ask, 'due' => 0 );
		/* translators: %s: a day */
		$it['due'] = $b ? sprintf( __( 'up to %s', 'zorderz' ), ZRP_Mkt::day_words( $b ) ) : '';
		if ( ! $it['overdue'] ) {
			/* translators: %d: how many yard signs */
			$it['line'] .= ' · ' . sprintf( _n( '%d sign', '%d signs', count( $pins ), 'zorderz' ), count( $pins ) ) . ( $find ? ZRP_Sign_Find::ask_words( $ask ) : '' );
		}
		$it['design']      = (string) ( $p['design'] ?? '' );
		$it['design_name'] = (string) ( ZRP_Signs::designs()[ $it['design'] ]['name'] ?? '' );
		if ( $full && $find ) {
			$it['pins'] = ZRP_Sign_Find::pins_out( $pins );
		}
		return $it;
	}

	/** How far a dropped-off booking stands from its booked spot, in metres, when that is farther than NEAR_M; else null. */
	public static function off_plan_m( array $p ) {
		foreach ( array( 'plan_lat', 'plan_lng', 'lat', 'lng' ) as $k ) {
			if ( ! is_numeric( $p[ $k ] ?? null ) ) {
				return null;
			}
		}
		$m = (int) round( ZRP_Mkt::dist( $p['plan_lat'], $p['plan_lng'], $p['lat'], $p['lng'] ) );
		return ! empty( $p['start_ok'] ) && $m > self::NEAR_M ? $m : null;
	}

	/* ------------------------------------------------------------------ My next */

	/** A booked row's place in words: the crossing and the town. */
	public static function plan_words( array $r ) {
		return trim( (string) $r['plan_where'] . ( '' !== (string) $r['plan_city'] ? ', ' . $r['plan_city'] : '' ), ', ' );
	}

	/** Has a booking's step come up: from the evening before its time? */
	public static function step_open( array $p ) {
		$a = ZRP_Mkt::ts( $p['plan_at'] );
		return $a && ZRP_Mkt::now() >= min( $a, ZRP_Mkt::local_ts( ZRP_Mkt::local( $a - 86400, 'Y-m-d' ) . sprintf( ' %02d:00:00', self::STEP_FROM_H ) ) );
	}

	/** A booking's row for My next. $what: what it is of, as a title. Opening it starts the drop-off. */
	public static function step_row( array $p, $step, $label, $why, $what, $button ) {
		$a     = ZRP_Mkt::ts( $p['plan_at'] );
		$where = self::plan_words( $p );
		return array(
			'key'     => 'mkt:' . (int) $p['id'],
			'step'    => $step,
			'kind'    => 'marketing',
			'label'   => ZRP_Mkt::cap( $label, 200 ),
			'why'     => ZRP_Mkt::cap( ZRP_Mkt::words( $a ) . ( '' !== $where ? ' · ' . $where : '' ) . $why, 200 ),
			'when'    => ZRP_Mkt::utc( $a ),   // UTC, as every "when" on My next
			'due_by'  => ZRP_Mkt::local( $a, 'Y-m-d' ),
			'overdue' => self::missed( $p ),
			'project' => array( 'id' => '', 'code' => ZRP_Mkt::cap( $what, 120 ), 'customer' => ZRP_Mkt::cap( $what . ( '' !== $where ? ' · ' . $where : '' ), 120 ), 'city' => ZRP_Mkt::cap( (string) $p['plan_city'], 120 ) ),
			'cut_by'  => '',
			'start'   => array( 'app' => ZRP_Mkt::APP, 'options' => array( 'mkt' => (int) $p['id'], 'do' => 'drop' ), 'label' => ZRP_Mkt::cap( $button, 60 ) ),
		);
	}

	/**
	 * A booking's step: its drop-off, for the person placing it alone, from the evening before; one that was missed stays
	 * until something is done about it. It says when the trailer still stands somewhere else, and where to those who may know.
	 */
	public static function my_next( array $p, $uid ) {
		if ( (int) $p['user_id'] !== (int) $uid || ! self::step_open( $p ) ) {
			return null;
		}
		if ( 'signs' === ( $p['kind'] ?? '' ) ) {
			return class_exists( 'ZRP_Sign_Find' ) ? ZRP_Sign_Find::my_next( $p, $uid ) : null;
		}
		$why = '';
		$c   = self::out_elsewhere( $p );
		if ( $c ) {
			$at    = self::told( $c, $uid ) ? (string) $c['where_text'] : '';
			/* translators: %s: where */
			$why  .= ' · ' . ( '' !== $at ? sprintf( __( 'still out at %s', 'zorderz' ), $at ) : __( 'still out elsewhere', 'zorderz' ) );
			$why  .= ': ' . ( (int) $c['user_id'] === (int) $uid ? __( 'pick it up first', 'zorderz' ) : __( 'it has to be picked up first', 'zorderz' ) );
		}
		if ( self::missed( $p ) ) {
			$why .= ' · ' . __( 'didn\'t happen? Drop it off, move it or call it off', 'zorderz' );
		}
		/* translators: %s: a trailer's name */
		return self::step_row( $p, 'trailer_drop', sprintf( __( 'Drop off %s', 'zorderz' ), self::name( $p ) ), $why, self::name( $p ), __( 'Drop it off', 'zorderz' ) );
	}

	/** The other parking that holds this row's trailer right now, or null: the same rule as the check for clashes. */
	public static function out_elsewhere( array $p ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_place() . " WHERE kind = 'trailer' AND trailer = %s AND state = 'out' AND id <> %d ORDER BY id DESC LIMIT 50", (string) $p['trailer'], (int) $p['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		$now  = ZRP_Mkt::now();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$w = self::window( $r );
			if ( $w && $w[0] <= $now && $now < $w[1] ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * When a parking is due back, held to its bookings: one that came from a booking, no later than its booked stay from when
	 * it was really placed; any, no later than the next booking of its trailer that was not missed.
	 *
	 * @return array{0:int,1:string} due, why
	 */
	public static function cap_due( array $p, $placed, $due, $why ) {
		global $wpdb;
		if ( ! self::ready() || 'trailer' !== ( $p['kind'] ?? 'trailer' ) ) {
			return array( $due, $why );
		}
		$stay = ZRP_Mkt::ts( $p['plan_due'] ?? null ) - ZRP_Mkt::ts( $p['plan_at'] ?? null );
		if ( ! empty( $p['booked_at'] ) && ZRP_Mkt::ts( $p['plan_at'] ?? null ) && $stay > 0 && (int) $placed + $stay < $due ) {
			$due = (int) $placed + $stay;
			$why = 'booked';
		}
		$next = ZRP_Mkt::ts( $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(plan_at) FROM ' . ZRP_Mkt::t_place() . " WHERE kind = 'trailer' AND trailer = %s AND state = 'planned' AND id <> %d AND plan_at > %s AND plan_due > %s", (string) ( $p['trailer'] ?? '' ), (int) ( $p['id'] ?? 0 ), ZRP_Mkt::utc( (int) $placed ), ZRP_Mkt::utc() ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		return $next && $next < $due ? array( $next, 'next booking' ) : array( $due, $why );
	}

	/* ------------------------------------------------------------------ is a spot fresh? */

	/**
	 * What the business's own trailers did near a spot: { days: N } since the newest parking there in the last 30 days (out or
	 * back, its photo counted), or { booked: "Mon, Jan 5, 9 am" } for a booking there in the next 14, which counts for more;
	 * null for neither. The team's own logs only.
	 */
	public static function recent_here( $lat, $lng ) {
		global $wpdb;
		if ( ! self::ready() || ZRP_Mkt::$pv || ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return null;
		}
		$now = ZRP_Mkt::now();
		$key = $wpdb->prefix . '|' . $now;
		if ( ! isset( self::$here[ $key ] ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT state, lat, lng, placed_at, plan_lat, plan_lng, plan_at FROM ' . ZRP_Mkt::t_place()
				. " WHERE kind = 'trailer' AND ( ( state IN ( 'out', 'back' ) AND start_ok = 1 AND placed_at >= %s ) OR ( state = 'planned' AND plan_at <= %s AND plan_due >= %s ) ) ORDER BY id DESC LIMIT 2000",
				ZRP_Mkt::utc( $now - self::FRESH_DAYS * 86400 ),
				ZRP_Mkt::utc( $now + self::AHEAD_DAYS * 86400 ),
				ZRP_Mkt::utc( $now )
			), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
			self::$here = array( $key => is_array( $rows ) ? $rows : array() );
		}
		$near = function ( $a, $b ) use ( $lat, $lng ) { return is_numeric( $a ) && is_numeric( $b ) && ZRP_Mkt::dist( $lat, $lng, $a, $b ) <= self::HERE_M; };
		$days = array();
		foreach ( self::$here[ $key ] as $r ) {
			if ( 'planned' !== $r['state'] && $near( $r['lat'], $r['lng'] ) ) {
				$days[] = max( 0, intdiv( $now - ZRP_Mkt::ts( $r['placed_at'] ), 86400 ) );
			} elseif ( 'planned' === $r['state'] && $near( $r['plan_lat'], $r['plan_lng'] ) ) {
				return array( 'booked' => ZRP_Mkt::words( ZRP_Mkt::ts( $r['plan_at'] ) ) );
			}
		}
		return $days ? array( 'days' => min( $days ) ) : null;
	}

	/* ------------------------------------------------------------------ Do it */

	private static function answer( $p, $uid, $line, array $more = array() ) {
		return rest_ensure_response( array( 'item' => ZRP_Mkt::shape( $p, $uid, true ), 'line' => $line ) + $more );
	}

	private static function changed() { return self::err( 'changed', __( 'That booking changed meanwhile. Look again.', 'zorderz' ), 409 ); }
	private static function busy() { return self::err( 'busy', __( 'Someone is booking a trailer this moment. Try again.', 'zorderz' ), 409 ); }

	/** The key the page made for one press ('' for none), so a press sent twice finds the booking the first one made. */
	public static function press_key( WP_REST_Request $req ) {
		$k = $req->get_param( 'client' );
		return is_string( $k ) && preg_match( '/\A[A-Za-z0-9]{8,36}\z/', $k ) ? $k : '';
	}

	/** The booking an earlier sending of the same press made, while it is still one its booker sees; null otherwise. */
	public static function same_press( $uid, $key ) {
		global $wpdb;
		if ( '' === $key ) {
			return null;
		}
		$p = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_place() . " WHERE booked_by = %d AND client_ref = %s AND state = 'planned' ORDER BY id DESC LIMIT 1", (int) $uid, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		return is_array( $p ) && ZRP_Mkt::sees( $p, $uid ) ? $p : null;
	}

	private static function day_key( $uid ) { return 'zrp_book_n_' . (int) $uid . '_' . gmdate( 'Ymd', ZRP_Mkt::now() ); }

	/** Null while this person may book more today, else the error to send: a stuck button never fills the calendar. */
	public static function day_room( $uid ) {
		return (int) get_transient( self::day_key( $uid ) ) >= self::MAX_DAY ? self::err( 'enough', __( 'That is a lot of bookings for one day. Ask an owner if this is right.', 'zorderz' ), 429 ) : null;
	}

	/** One more booking made today. */
	public static function count_one( $uid ) { set_transient( self::day_key( $uid ), (int) get_transient( self::day_key( $uid ) ) + 1, DAY_IN_SECONDS ); }

	/** Who a booking is for: the person asked for, or the one pressing; an error when they may not book for others. */
	public static function who_for( WP_REST_Request $req, $uid ) {
		$for = (int) $req->get_param( 'for' );
		$for = $for > 0 ? $for : (int) $uid;
		return $for === (int) $uid || self::may_book_for_others( $uid ) ? $for : self::err( 'not_for_others', __( 'You may book only for yourself.', 'zorderz' ), 403 );
	}

	/** Do it: the card's spot, day and stay, checked again here, booked for this person or someone they may book for. */
	public static function rest_book( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! self::ready() || ! class_exists( 'ZRP_Trailer' ) || ! class_exists( 'ZRP_Rules' ) ) {
			return self::err( 'not_ready', __( 'Booking is not ready on this site yet. Reload the page in a moment.', 'zorderz' ), 503 );
		}
		if ( ! ZRP_Mkt::trailers( true ) ) {
			return self::err( 'no_trailers', __( 'No trailer is on the list yet. An owner or an administrator adds it.', 'zorderz' ), 409 );
		}
		$card = self::card_of( $req, $uid );
		$for  = is_wp_error( $card ) ? $card : self::who_for( $req, $uid );
		if ( is_wp_error( $for ) ) {
			return $for;
		}
		$me   = $for === (int) $uid;
		$mine = ZRP_Mkt::may_log( $for ) ? ZRP_Mkt::trailers_for( $for ) : array();
		if ( ! $mine ) {
			return self::err( 'no_tow', $me ? __( 'You may not take a trailer. An owner or an administrator decides who may.', 'zorderz' ) : __( 'That person may not take a trailer. An owner or an administrator decides who may.', 'zorderz' ), 403 );
		}
		$press = self::press_key( $req );
		$dup   = self::same_press( $uid, $press );
		if ( $dup ) {
			return self::answer( $dup, $uid, '' );
		}
		$e = self::day_room( $uid );
		if ( $e ) {
			return $e;
		}
		$rule = ZRP_Rules::effective( (string) ( $card['jur'] ?? '' ) );
		$when = self::card_time( $card, $rule );
		if ( is_wp_error( $when ) ) {
			return $when;
		}
		$key = sanitize_key( (string) $req->get_param( 'trailer' ) );
		if ( '' !== $key && ! isset( $mine[ $key ] ) ) {
			return self::not_theirs( $key, $me );
		}
		if ( ! self::lock( 'trailers' ) ) {
			return self::busy();
		}
		try {
			return self::book_now( array( 'uid' => (int) $uid, 'for' => $for, 'mine' => $mine, 'key' => $key, 'at' => $when[0], 'to' => $when[1], 'card' => $card, 'rule' => $rule, 'press' => $press ) );
		} finally {
			self::unlock( 'trailers' );
		}
	}

	/** The card pressed, from the search this person made: its facts were kept on the server. */
	private static function card_of( WP_REST_Request $req, $uid ) {
		$ask  = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $req->get_param( 'ask' ) ) );
		$kept = '' !== $ask ? get_transient( 'zrp_tr_' . $ask . '_cards' ) : false;
		if ( ! is_array( $kept ) || (int) ( $kept['uid'] ?? 0 ) !== (int) $uid ) {
			return self::err( 'gone', __( 'That search has expired. Press Park the trailer again.', 'zorderz' ), 410 );
		}
		$card = $kept['cards'][ (string) $req->get_param( 'card' ) ] ?? null;
		return is_array( $card ) ? $card : self::err( 'no_card', __( 'Which spot?', 'zorderz' ), 400 );
	}

	/** Why a trailer asked for is not one this person (or whoever it is booked for) may use. */
	private static function not_theirs( $key, $me ) {
		$t = ZRP_Mkt::trailers()[ $key ] ?? null;
		if ( ! $t ) {
			return self::err( 'trailer', __( 'Which trailer?', 'zorderz' ), 400 );
		}
		if ( ! $t['active'] ) {
			/* translators: %s: a trailer's name */
			return self::err( 'trailer_off', sprintf( __( '%s is off the list. Choose another.', 'zorderz' ), $t['name'] ), 409 );
		}
		/* translators: %s: a trailer's name */
		return self::err( 'not_this_trailer', sprintf( $me ? __( 'You may not take %s.', 'zorderz' ) : __( 'That person may not take %s.', 'zorderz' ), $t['name'] ), 403 );
	}

	/**
	 * When a card's booking runs, checked against its place's rule as it stands now: [ from, to ], or the error to send. A rule
	 * read or corrected since the card was drawn may forbid the spot, or give another start or stay.
	 */
	private static function card_time( array $card, array $rule ) {
		$again = __( 'Press Park the trailer again.', 'zorderz' );
		$name  = (string) $rule['name'];
		if ( empty( $rule['bookable'] ) ) {
			if ( ! empty( $rule['wait'] ) ) {
				/* translators: %s: a place's name */
				return self::err( 'reading', sprintf( __( 'Still reading %s\'s rules. Try again in a minute.', 'zorderz' ), $name ), 409 );
			}
			$no = 'not_allowed' === ( $rule['street'] ?? '' )
				? trim( $rule['line'] . ' ' . __( 'This spot can\'t be booked.', 'zorderz' ) )
				/* translators: %s: a place's name */
				: sprintf( __( '%s\'s code is not clear on this, so the spot can\'t be booked.', 'zorderz' ), $name );
			return self::err( 'not_bookable', $no, 409 );
		}
		$hours = (int) $card['hours'];
		$at    = ZRP_Mkt::local_ts( (string) $card['day'] . sprintf( ' %02d:00:00', (int) $card['start'] ) );
		if ( ! $at || $hours <= 0 ) {
			return self::err( 'no_day', __( 'That spot has no day to book.', 'zorderz' ), 409 );
		}
		$to  = ! empty( $card['end'] ) ? ZRP_Mkt::local_ts( (string) $card['end'] . ':00' ) : 0;   // on the clock: a day the clocks change is not 24 hours
		$to  = $to > $at ? $to : $at + $hours * 3600;
		$now = ZRP_Trailer::choose_day( null, array( 'near' => ! empty( $card['schools'] ) ? array( 'schools' ) : array(), 'stay' => array( 'hours' => $hours, 'weekend' => false ) ), $rule, (string) $card['day'], ZRP_Trailer::settings() );
		if ( 'banned' === $now['why'] || (int) $now['start'] !== (int) $card['start'] || (int) $now['hours'] !== $hours ) {
			/* translators: %s: a place's name */
			return self::err( 'rule_changed', sprintf( __( '%s\'s rules, or the settings for the trailer, changed since these spots were found.', 'zorderz' ), $name ) . ' ' . $again, 409 );
		}
		return $at > ZRP_Mkt::now() ? array( $at, $to ) : self::err( 'past', __( 'That time has passed.', 'zorderz' ) . ' ' . $again, 409 );
	}

	/**
	 * The write, with the trailers' lock held: the same press again finds what it made; the trailer asked for, else this
	 * person's last, else the first of theirs that is free; the booking; and, when two still met, the lower id stands.
	 */
	private static function book_now( array $b ) {
		global $wpdb;
		$uid = $b['uid'];
		$me  = $b['for'] === $uid;
		$dup = self::same_press( $uid, $b['press'] );   // a retry that waited for the first one's save
		if ( $dup ) {
			return self::answer( $dup, $uid, '' );
		}
		$mine = $b['mine'];
		$last = (string) get_user_meta( $b['for'], ZRP_Mkt::META_TR, true );
		$all  = array_map( 'strval', array_keys( isset( $mine[ $last ] ) ? array( $last => 1 ) + $mine : $mine ) );
		$want = '' !== $b['key'] ? $b['key'] : $all[0];
		$pick = $want;
		$c    = self::clash( $want, $b['at'], $b['to'] );
		if ( $c ) {
			$free = '';
			foreach ( $all as $k ) {
				if ( $k !== $want && ! self::clash( $k, $b['at'], $b['to'] ) ) {
					$free = $k;
					break;
				}
			}
			if ( '' !== $b['key'] || '' === $free ) {
				/* translators: %s: a trailer's name */
				$then = '' !== $free ? sprintf( __( '%s is free then.', 'zorderz' ), $mine[ $free ]['name'] ) : ( $me ? __( 'No other trailer you may take is free then.', 'zorderz' ) : __( 'No other trailer that person may take is free then.', 'zorderz' ) );
				return self::err( 'booked', self::clash_words( $c, $want, $uid ) . ' ' . $then, 409, '' !== $free ? array( 'alt' => array( 'key' => $free, 'name' => $mine[ $free ]['name'] ) ) : array() );
			}
			$pick = $free;   // none was asked for: the free one, said in the line
		}
		$card = $b['card'];
		$sign = (string) ( $card['sign'] ?? '' );
		$now  = ZRP_Mkt::utc();
		$ok   = $wpdb->insert( ZRP_Mkt::t_place(), array(
			'kind'       => 'trailer',
			'trailer'    => $pick,
			'user_id'    => $b['for'],
			'state'      => 'planned',
			'promoting'  => in_array( $sign, ZRP_Mkt::promote(), true ) ? $sign : (string) $mine[ $pick ]['banner'],
			'plan_at'    => ZRP_Mkt::utc( $b['at'] ),
			'plan_due'   => ZRP_Mkt::utc( $b['to'] ),
			'plan_lat'   => round( (float) $card['lat'], 7 ),
			'plan_lng'   => round( (float) $card['lng'], 7 ),
			'plan_where' => mb_substr( (string) $card['where'], 0, 160 ),
			'plan_jur'   => mb_substr( (string) ( $card['jur'] ?? '' ), 0, 16 ),
			'plan_city'  => mb_substr( (string) $b['rule']['name'], 0, 60 ),
			'plan_hours' => (int) $card['hours'],
			'plan_near'  => ! empty( $card['schools'] ) ? 'schools' : '',
			'plan_from'  => mb_substr( 'spot:' . (string) $card['id'], 0, 40 ),
			'booked_by'  => $uid,
			'booked_at'  => $now,
			'client_ref' => $b['press'],
			'created_at' => $now,
			'updated_at' => $now,
		) );
		if ( ! $ok ) {
			return self::err( 'db', __( 'The booking could not be saved. Try again.', 'zorderz' ), 500 );
		}
		$id    = (int) $wpdb->insert_id;
		$first = self::clash( $pick, $b['at'], $b['to'], $id, $id );
		if ( $first ) {
			$wpdb->update( ZRP_Mkt::t_place(), array( 'state' => 'undone', 'undone_at' => $now, 'updated_at' => $now ), array( 'id' => $id ) );
			return self::just_booked( $first, $pick, $uid );
		}
		self::count_one( $uid );
		if ( $me ) {
			update_user_meta( $uid, ZRP_Mkt::META_TR, $pick );
		}
		return self::answer( ZRP_Mkt::get( $id ), $uid, self::booked_line( $b, $pick, $want ) );
	}

	private static function just_booked( array $first, $key, $uid ) {
		/* translators: %s: who has the trailer, and when */
		return self::err( 'booked', sprintf( __( 'Just booked: %s', 'zorderz' ), self::clash_words( $first, $key, $uid ) ), 409 );
	}

	/** "Booked: Big trailer, Mon, Jan 5, 9 am at Example Pkwy. It is on your My next and in Projects, Marketing." */
	private static function booked_line( array $b, $pick, $want ) {
		$me    = $b['for'] === $b['uid'];
		$where = (string) $b['card']['where'];
		$where = '' !== $where ? $where : __( 'the spot', 'zorderz' );
		$line  = $me
			/* translators: 1: a trailer's name, 2: a day and time, 3: where */
			? sprintf( __( 'Booked: %1$s, %2$s at %3$s.', 'zorderz' ), $b['mine'][ $pick ]['name'], ZRP_Mkt::words( $b['at'] ), $where )
			/* translators: 1: a trailer's name, 2: a day and time, 3: where, 4: a person's initials */
			: sprintf( __( 'Booked for %4$s: %1$s, %2$s at %3$s.', 'zorderz' ), $b['mine'][ $pick ]['name'], ZRP_Mkt::words( $b['at'] ), $where, ZRP_Mkt::initials( $b['for'] ) );
		if ( $pick !== $want ) {
			/* translators: %s: a trailer's name */
			$line .= ' ' . sprintf( __( '%s is busy then.', 'zorderz' ), $b['mine'][ $want ]['name'] );
		}
		return $line . ' ' . ( $me ? __( 'It is on your My next and in Projects, Marketing.', 'zorderz' ) : __( 'It is on their My next and in Projects, Marketing.', 'zorderz' ) );
	}

	/* ------------------------------------------------------------------ Drop it off, Move it, Call it off */

	private static function row_for( WP_REST_Request $req, $uid ) {
		$p = ZRP_Mkt::get( (int) $req->get_param( 'id' ) );
		return $p && ZRP_Mkt::sees( $p, $uid ) ? $p : self::err( 'not_found', __( 'That booking is not there.', 'zorderz' ), 404 );
	}

	private static function not_booked() { return self::err( 'not_booked', __( 'That is not a booking waiting to be dropped off.', 'zorderz' ), 409 ); }

	/** Drop it off: the booking becomes a log, Incomplete until the photo where it stands. `camera`: the page opened it for this. */
	public static function rest_drop( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$p   = self::row_for( $req, $uid );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( 'signs' === $p['kind'] ) {
			return class_exists( 'ZRP_Sign_Find' ) ? ZRP_Sign_Find::start( $p, $uid, ! empty( $req->get_param( 'camera' ) ) ) : self::not_booked();
		}
		$cam = ZRP_Mkt::cam( 'trailer_start', 'p' . (int) $p['id'] );
		if ( 'out' === $p['state'] && ! empty( $p['booked_at'] ) && ZRP_Mkt::acts( $p, $uid ) ) {   // pressed twice: it is dropped off already
			return self::answer( $p, $uid, '', array( 'camera' => empty( $p['start_ok'] ) ? $cam : null ) );
		}
		$p = self::drop_now( $p, $uid );
		/* translators: %s: a trailer's name */
		return is_wp_error( $p ) ? $p : self::answer( $p, $uid, sprintf( __( '%s: take the photo where it stands.', 'zorderz' ), self::name( $p ) ), array( 'camera' => $cam ) );
	}

	/**
	 * A booked trailer dropped off: the checks and the one write, guarded by the state read. The button and a photo of the
	 * trailer at its booked spot both come here, so the two can never differ. $own_write: only by this call's own write (a
	 * person's press in the same moment is theirs to say).
	 *
	 * @return array|WP_Error the row, now out
	 */
	public static function drop_now( array $p, $uid, $own_write = false ) {
		global $wpdb;
		$uid  = (int) $uid;
		$name = self::name( $p );
		if ( 'planned' !== $p['state'] || 'trailer' !== $p['kind'] ) {
			return self::not_booked();
		}
		if ( ! ZRP_Mkt::acts( $p, $uid ) ) {
			return self::err( 'not_yours', __( 'Only the person placing it (or an owner) drops it off.', 'zorderz' ), 403 );
		}
		if ( ! isset( ZRP_Mkt::trailers_for( (int) $p['user_id'] )[ (string) $p['trailer'] ] ) ) {   // turned off, or given to someone else, since it was booked
			/* translators: %s: a trailer's name */
			$no = (int) $p['user_id'] === $uid ? __( 'You may no longer take %s.', 'zorderz' ) : __( 'The person it is booked for may no longer take %s.', 'zorderz' );
			return self::err( 'not_this_trailer', sprintf( $no, $name ) . ' ' . __( 'Change the trailer or call it off.', 'zorderz' ), 409 );
		}
		if ( ! self::drop_open( $p ) ) {
			/* translators: %s: a day and time */
			return self::err( 'early', sprintf( __( 'Booked for %s. Move it to today first.', 'zorderz' ), ZRP_Mkt::words( ZRP_Mkt::ts( $p['plan_at'] ) ) ), 409 );
		}
		$c = self::out_elsewhere( $p );
		if ( $c ) {
			$do = (int) $c['user_id'] === $uid ? __( 'Press Pick up on it first.', 'zorderz' ) : __( 'It has to be picked up first.', 'zorderz' );
			return self::err( 'still_out', self::clash_words( $c, (string) $p['trailer'], $uid ) . ' ' . $do, 409, array( 'other' => (int) $c['id'] ) );
		}
		// from here a log like any other: made now, so its Undo and its photo's time are counted from the drop-off
		$now = ZRP_Mkt::utc();
		$n   = $wpdb->query( $wpdb->prepare( 'UPDATE ' . ZRP_Mkt::t_place() . " SET state = 'out', created_at = %s, updated_at = %s WHERE id = %d AND state = 'planned'", $now, $now, (int) $p['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		$p   = ZRP_Mkt::get( (int) $p['id'] );
		if ( ! $p || ( ! $n && ( $own_write || 'out' !== $p['state'] ) ) ) {
			return self::changed();
		}
		if ( (int) $p['user_id'] === $uid ) {
			update_user_meta( $uid, ZRP_Mkt::META_TR, (string) $p['trailer'] );
		}
		return $p;
	}

	/** Move it: another day for the same booking, checked as Do it was (the place's rule, the gusts, school days, the trailer free). */
	public static function rest_move( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$p   = self::row_for( $req, $uid );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( ! self::may_plan( $p, $uid ) ) {
			return self::err( 'not_yours', __( 'Only the person placing it, whoever booked it, or an owner can move it.', 'zorderz' ), 403 );
		}
		if ( 'signs' === $p['kind'] ) {
			return class_exists( 'ZRP_Sign_Find' ) ? ZRP_Sign_Find::move( $p, $uid, (string) $req->get_param( 'day' ) ) : self::not_booked();
		}
		if ( ! class_exists( 'ZRP_Trailer' ) || ! class_exists( 'ZRP_Rules' ) ) {
			return self::err( 'not_ready', __( 'Moving a booking is not ready on this site yet. Reload the page in a moment.', 'zorderz' ), 503 );
		}
		$new = self::day_checked( $p, (string) $req->get_param( 'day' ) );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		if ( ! self::lock( 'trailers' ) ) {
			return self::busy();
		}
		try {
			return self::move_now( $p, $uid, $new );
		} finally {
			self::unlock( 'trailers' );
		}
	}

	/** A day as the page sends it, from today to $days ahead on the site's own calendar; the error otherwise. */
	public static function day_in_reach( $day, $days ) {
		$today = ZRP_Mkt::local( ZRP_Mkt::now(), 'Y-m-d' );
		$last  = gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) + (int) $days * 86400 );
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || $day < $today || $day > $last ) {
			/* translators: %d: how many days */
			return self::err( 'day', sprintf( _n( 'Pick today or tomorrow.', 'Pick a day in the next %d days.', (int) $days, 'zorderz' ), (int) $days ), 400 );
		}
		return $day;
	}

	/** Whether a booking may move to a day: { at, to, hours }, or why not, with a day that works when there is one. */
	private static function day_checked( array $p, $date ) {
		$date = self::day_in_reach( $date, self::MOVE_DAYS );
		if ( is_wp_error( $date ) ) {
			return $date;
		}
		$rule = ZRP_Rules::effective( (string) $p['plan_jur'] );
		if ( empty( $rule['bookable'] ) ) {
			return self::err( 'not_bookable', trim( ( $rule['line'] ?? '' ) . ' ' . __( 'This spot can\'t be booked now.', 'zorderz' ) ), 409 );
		}
		$school = 'schools' === $p['plan_near'];
		$today  = ZRP_Mkt::local( ZRP_Mkt::now(), 'Y-m-d' );
		$hour   = (int) ZRP_Mkt::local( ZRP_Mkt::now(), 'G' );
		$cfg    = ZRP_Trailer::settings();
		$err    = '';
		$om     = ZRP_Weather::forecast( (float) $p['plan_lat'], (float) $p['plan_lng'], $err );
		$d      = ZRP_Trailer::choose_day( $om, array( 'near' => $school ? array( 'schools' ) : array(), 'stay' => array( 'hours' => max( 1, (int) $p['plan_hours'] ), 'weekend' => false ) ), $rule, $date, $cfg, array( $today, $hour ) );
		if ( $date === $d['day'] ) {
			$at = ZRP_Mkt::local_ts( $d['day'] . sprintf( ' %02d:00:00', (int) $d['start'] ) );
			$to = ZRP_Mkt::local_ts( (string) $d['end'] . ':00' );
			return $at > ZRP_Mkt::now() ? array( 'at' => $at, 'to' => $to > $at ? $to : $at + (int) $d['hours'] * 3600, 'hours' => (int) $d['hours'] ) : self::err( 'past', __( 'That time has passed.', 'zorderz' ), 409 );
		}
		// choose_day() answers the first good day from this one; why this very day will not do is worked out for it alone
		$why = __( 'That day doesn\'t work.', 'zorderz' );
		if ( 'banned' === $d['why'] ) {
			$why = __( 'There is no hour that day when its place allows a trailer.', 'zorderz' );
		} elseif ( 'forecast down' === $d['why'] ) {
			$why = __( 'The forecast could not be read just now. Try again in a minute.', 'zorderz' );
		} elseif ( $school && ! ZRP_Trailer::school_day( $date ) ) {
			$why = __( 'That is not a school day.', 'zorderz' );
		} elseif ( $date === $today && (int) $d['start'] <= $hour ) {
			$why = __( 'Its drop-off time today has passed.', 'zorderz' );
		} elseif ( is_array( $om ) ) {
			$g = ZRP_Trailer::gusts( $om, $date, (int) $d['start'], (int) $d['hours'] );
			if ( null === $g ) {
				$why = __( 'There is no forecast for that day yet.', 'zorderz' );
			} elseif ( $g > $cfg['gust'] ) {
				/* translators: %s: a wind speed */
				$why = sprintf( __( 'Gusts over %s that day.', 'zorderz' ), ZRP_Weather::wind( $cfg['gust'] ) );
			}
		}
		/* translators: %s: a day and time */
		return self::err( 'no_day', $why . ( '' !== $d['day'] ? ' ' . sprintf( __( '%s works.', 'zorderz' ), ZRP_Trailer::when( $d['day'], $d['start'] ) ) : '' ), 409 );
	}

	/** The move itself, with the lock held; two into the same days at once: the lower id stands, the other goes back. */
	private static function move_now( array $p, $uid, array $new ) {
		global $wpdb;
		$id = (int) $p['id'];
		$c  = self::clash( (string) $p['trailer'], $new['at'], $new['to'], $id );
		if ( $c ) {
			return self::err( 'booked', self::clash_words( $c, (string) $p['trailer'], $uid ), 409 );
		}
		if ( ! $wpdb->query( $wpdb->prepare( 'UPDATE ' . ZRP_Mkt::t_place() . " SET plan_at = %s, plan_due = %s, plan_hours = %d, updated_at = %s WHERE id = %d AND state = 'planned'", ZRP_Mkt::utc( $new['at'] ), ZRP_Mkt::utc( $new['to'] ), $new['hours'], ZRP_Mkt::utc(), $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
			return self::changed();
		}
		$first = self::clash( (string) $p['trailer'], $new['at'], $new['to'], $id, $id );
		if ( $first ) {
			$wpdb->update( ZRP_Mkt::t_place(), array( 'plan_at' => $p['plan_at'], 'plan_due' => $p['plan_due'], 'plan_hours' => (int) $p['plan_hours'], 'updated_at' => ZRP_Mkt::utc() ), array( 'id' => $id ) );
			return self::just_booked( $first, (string) $p['trailer'], $uid );
		}
		/* translators: %s: a day and time */
		return self::answer( ZRP_Mkt::get( $id ), $uid, sprintf( __( 'Moved to %s.', 'zorderz' ), ZRP_Mkt::words( $new['at'] ) ) );
	}

	/** Call it off: taken back, kept with who and when; its trailer, or its yard signs, are free again. */
	public static function rest_cancel( WP_REST_Request $req ) {
		global $wpdb;
		$uid = get_current_user_id();
		$p   = self::row_for( $req, $uid );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( ! self::may_plan( $p, $uid ) ) {
			return self::err( 'not_yours', __( 'Only the person placing it, whoever booked it, or an owner can call it off.', 'zorderz' ), 403 );
		}
		$now = ZRP_Mkt::utc();
		if ( ! $wpdb->query( $wpdb->prepare( 'UPDATE ' . ZRP_Mkt::t_place() . " SET state = 'undone', undone_at = %s, cancelled_at = %s, cancelled_by = %d, updated_at = %s WHERE id = %d AND state = 'planned'", $now, $now, (int) $uid, $now, (int) $p['id'] ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
			return self::changed();
		}
		if ( 'signs' === $p['kind'] ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZRP_Mkt::t_sign() . " SET state = 'undone', updated_at = %s WHERE placement_id = %d AND state = 'planned'", $now, (int) $p['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
			return ZRP_Mkt::off_reply( (int) $p['id'], $uid, __( 'Called off: the signs are free again.', 'zorderz' ) );
		}
		/* translators: %s: a trailer's name */
		return rest_ensure_response( array( 'ok' => true, 'id' => (int) $p['id'], 'line' => sprintf( __( 'Called off: %s is free then.', 'zorderz' ), self::name( $p ) ) ) );
	}

	/* ------------------------------------------------------------------ Trailers now */

	/** The viewer's tier: admin, staff or viewer; '' for the shared device, an account in Privacy View, or anyone without one. */
	public static function tier( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || zrp_is_kiosk( $uid ) || ZRP_Mkt::privacy_view( $uid ) ) {
			return '';
		}
		if ( ZRP_Mkt::is_admin( $uid ) ) {
			return 'admin';
		}
		$t = class_exists( 'ZDZ_Capabilities' ) && method_exists( 'ZDZ_Capabilities', 'tier_of' ) ? (string) ZDZ_Capabilities::tier_of( $uid ) : '';
		return in_array( $t, array( 'staff', 'viewer' ), true ) ? $t : '';
	}

	/**
	 * Every trailer that is on: where it is and what it is doing, as much as the person asking may know. The admin tier, and
	 * whoever has it: everything. Staff: one that stands on a street (its pin, since when, due back, whose) and its next booking.
	 * The viewer tier: one that stands on a street, its pin and when it is due back. Never where one was left after a pick-up.
	 */
	public static function now_for( $uid ) {
		global $wpdb;
		$uid  = (int) $uid;
		$tier = self::tier( $uid );
		if ( '' === $tier || ! ZRP_Mkt::may_log( $uid ) || ! self::ready() ) {
			return array();
		}
		$out = array();
		foreach ( ZRP_Mkt::trailers( true ) as $key => $t ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
			$o = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_place() . " WHERE kind = 'trailer' AND trailer = %s AND state = 'out' ORDER BY id DESC LIMIT 1", (string) $key ), ARRAY_A );
			$b = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_place() . " WHERE kind = 'trailer' AND trailer = %s AND state = 'planned' AND plan_due >= %s ORDER BY plan_at ASC, id ASC LIMIT 1", (string) $key, ZRP_Mkt::utc() ), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
			$e = array( 'key' => (string) $key, 'name' => $t['name'], 'color' => $t['color'], 'state' => 'back', 'pin' => null, 'since' => '', 'due' => '', 'who' => '', 'next' => null );
			if ( is_array( $o ) ) {
				$e = array_merge( $e, self::now_out( $o, $uid, $tier ) );
			}
			if ( is_array( $b ) && ( 'viewer' !== $tier || (int) $b['user_id'] === $uid ) ) {
				$e['state'] = is_array( $o ) ? $e['state'] : 'booked';
				$e['next']  = array(
					'at'    => ZRP_Mkt::words( ZRP_Mkt::ts( $b['plan_at'] ) ),
					'back'  => ZRP_Mkt::words( ZRP_Mkt::ts( $b['plan_due'] ) ),
					'where' => (string) $b['plan_where'],
					'pin'   => is_numeric( $b['plan_lat'] ) ? array( round( (float) $b['plan_lat'], 6 ), round( (float) $b['plan_lng'], 6 ) ) : null,
					'who'   => ZRP_Mkt::initials( (int) $b['user_id'] ),
					'mine'  => (int) $b['user_id'] === $uid,
				);
			}
			$out[] = $e;
		}
		return $out;
	}

	/** A trailer's log that is out, for now_for(). */
	private static function now_out( array $o, $uid, $tier ) {
		$now  = ZRP_Mkt::now();
		$mine = (int) $o['user_id'] === $uid;
		$full = 'admin' === $tier || $mine;
		if ( empty( $o['start_ok'] ) || ! empty( $o['end_logged_at'] ) ) {
			// its photo is not in yet, so there is no place to show; or it was picked up, and where it went is never said
			$state = empty( $o['start_ok'] ) ? 'logging' : 'moving';
			return array( 'state' => 'viewer' === $tier && ! $full ? 'away' : $state, 'mine' => $mine );
		}
		$due = ZRP_Mkt::ts( $o['due_at'] );
		$e   = array(
			'state' => $due && $now > $due ? 'overdue' : ( $due && ZRP_Mkt::local( $due, 'Y-m-d' ) === ZRP_Mkt::local( $now, 'Y-m-d' ) ? 'due' : 'out' ),
			'pin'   => is_numeric( $o['lat'] ) ? array( round( (float) $o['lat'], 6 ), round( (float) $o['lng'], 6 ) ) : null,
			'due'   => ZRP_Mkt::words( $due ),
			'mine'  => $mine,
		);
		return $full || 'staff' === $tier ? $e + array( 'since' => ZRP_Mkt::words( ZRP_Mkt::ts( $o['placed_at'] ) ), 'where' => (string) $o['where_text'], 'who' => ZRP_Mkt::initials( (int) $o['user_id'] ) ) : $e;
	}

	public static function rest_now( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		return rest_ensure_response( array( 'trailers' => self::now_for( $uid ), 'tier' => self::tier( $uid ) ) );
	}
}
