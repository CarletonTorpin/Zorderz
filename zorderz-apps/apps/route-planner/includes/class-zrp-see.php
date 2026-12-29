<?php
/**
 * ZRP_See -- a person's own photo of one of the business's yard signs or trailers becomes their log.
 *
 * Media's photo reader looks at a photo taken in the camera. When it shows one of ours, and that use is set to On, it asks
 * here, once: zdz_see_act. What is done is what the person's own press would do, as that person, through the same checks
 * (ZRP_Mkt::link()), and never more than the photo proves:
 *
 *   a yard sign  At a pin of a booked drop they are placing: that pin is placed. Anywhere else: a sign in the drop their
 *                photos made in the last 3 hours, else in a new one. Nothing where a sign of ours stands already, stood
 *                when the photo was taken, is booked to stand, or was said not to be ours.
 *   a trailer    Parked by them, and photographed somewhere else: picked up there. At the spot booked for them to park it:
 *                dropped off. Only when the photo can be of one trailer alone.
 *   not sure     One question to the person who took the photo, on their own list and in My next: "Is this photo of your
 *                sign?" or "Which trailer is in your photo?". Nothing is changed until they answer, nobody else is shown
 *                it, and unanswered it goes after a week.
 *
 * EVERYTHING IT LOGS CAN BE TAKEN BACK. A log from a photo says "not confirmed yet" on its card, with Confirm beside Not a
 * sign or It wasn't, for as long as nobody pressed either. What an answer logged is the person's own: it has an Undo for as
 * long as any log of theirs has. An undo is recorded beside what it undid (ZRP_Events), the reader is told
 * (zdz_see_taken_back), and a photo whose log was taken back never makes another.
 *
 * REFUSED, each with a short code and nothing written: a person who may not log here (the shared device and an account in
 * Privacy View never may), a photo that is not theirs or that they did not take, one already on a log, one with no place or
 * no time of its own, one the photo check does not count, one more than 7 days old, and a use that is not On now. Two of a
 * person's photos are never worked on at once. Work that fails half-way is taken back whole.
 *
 * THE ANSWER to the reader is array( 'did', 'why' ): did is one of logged joined placed dropped_off picked_up moved asked
 * nothing; why is a code. Never a place, a name or an id. A question answered later is told on zdz_see_answered.
 *
 * WHAT IS THE BUSINESS'S: which of its trailers a photo's look can be, and the names on them (catalog.yml photo_look, Media's);
 * the distances (filter zrp_see_metres).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_See {

	const DB  = '1.5.0';   // the schema that has wp_zrp_asks
	const ASK = 1;         // on a log: made from a photo, not confirmed yet
	const OK  = 2;         // on a log: confirmed, or made by the person's own answer

	const JOIN_S    = 10800;    // a sign joins the drop whose photos were taken within this of its own
	const MAX_AGE_S = 604800;   // a photo older than this is not acted on
	const ASK_S     = 604800;   // a question waits this long
	const EARLY_S   = 600;      // a photo of a sign may be this much older than the press that logged it (a phone's clock)
	const BUSY_S    = 600;      // a question held longer than this by an answer that died is open again
	const ASK_MAX   = 10;       // questions shown at once, the newest first
	const WHY_MAX   = 24;       // a reason code, at most this long

	/* Starting distances in metres. Read them through metres(): a business may set its own. */
	const SIGN_M    = 25;    // a sign of ours this close to the photo is the one in it
	const TRAILER_M = 150;   // a photo this close to a parking, or to a booked spot, is taken at it
	const FIX_M     = 50;    // a trailer has moved only when both readings are this good

	/** What an answer may have logged that Undo takes back. */
	const UNDO = array( 'proved', 'dropped_off', 'picked_up', 'moved' );
	/** What a photo writes on a sign that is there already, besides itself: kept while the answer can be undone, and put back by it. */
	const PHOTO_FIELDS = array( 'lat', 'lng', 'acc_m', 'where_text', 'jur', 'city', 'at_home', 'home_by', 'home_project', 'placed_at', 'due_at' );

	/** The people whose lock this request holds, and how many times over. */
	private static $held = array();

	public static function boot() {
		add_filter( 'zdz_see_act', array( __CLASS__, 'on_read' ), 10, 2 );
		add_action( 'zrp_create_tables', array( __CLASS__, 'create_tables' ) );
		add_action( 'zrp_rest_routes', array( __CLASS__, 'routes' ), 10, 0 );
		add_action( 'zml_see_forget', array( __CLASS__, 'sweep' ), 10, 0 );   // Media's daily run
	}

	public static function routes() {
		$add = function ( $path, $cb ) {
			register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . $path, array( 'methods' => 'POST', 'callback' => $cb, 'permission_callback' => array( 'ZRP_Mkt', 'may_rest' ) ) );
		};
		$add( '/mkt/(?P<id>\d+)/seen', ZRP_Events::wrap( array( __CLASS__, 'rest_seen' ), 'hand', 'seen' ) );
		$add( '/mkt/ask/(?P<id>\d+)', ZRP_Events::wrap( array( __CLASS__, 'rest_ask' ), 'answer' ) );
		$add( '/mkt/see-mine', array( __CLASS__, 'rest_see_mine' ) );   // writes no log
	}

	/* ------------------------------------------------------------------ the questions' table */

	public static function t_ask() { global $wpdb; return $wpdb->prefix . 'zrp_asks'; }

	/**
	 * One question a photo, for the person who took it. state: open, busy (an answer is being worked on), used, no, gone.
	 * answer: what it led to, or why it went. was: the sign as it was before its photo was added, for Undo.
	 */
	public static function create_tables() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( 'CREATE TABLE ' . self::t_ask() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(8) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			media_id bigint(20) unsigned NOT NULL DEFAULT 0,
			placement_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			trailers text NULL,
			was text NULL,
			taken_at datetime NULL,
			state varchar(6) NOT NULL DEFAULT 'open',
			answer varchar(24) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			answered_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY media (media_id),
			KEY user_state (user_id, state)
		) $c;" );
	}

	/** May a question be kept? The table is there, and Media knows the answer "asked" (else it would read as no answer). */
	public static function asks_ready() {
		return ! ZRP_Mkt::$pv && version_compare( (string) get_option( 'zrp_db_version', '0' ), self::DB, '>=' )
			&& defined( 'ZML_See::ACTED' ) && in_array( 'asked', (array) constant( 'ZML_See::ACTED' ), true );
	}

	/* ------------------------------------------------------------------ small things */

	/** This class's own queries: {place}, {sign}, {ask} and {event} are the tables, and every value is a placeholder. */
	private static function sql( $sql ) {
		return strtr( $sql, array( '{place}' => ZRP_Mkt::t_place(), '{sign}' => ZRP_Mkt::t_sign(), '{ask}' => self::t_ask(), '{event}' => ZRP_Events::t() ) );
	}

	private static function rows( $sql, ...$args ) {
		global $wpdb;
		$r = $wpdb->get_results( $wpdb->prepare( self::sql( $sql ), $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- this class's own fixed text; sql() puts in table names only, every value is a placeholder
		return is_array( $r ) ? $r : array();
	}

	/** An UPDATE; answers how many rows it changed. */
	private static function write( $sql, ...$args ) {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( self::sql( $sql ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as rows()
	}

	/** "%s, %s" for an IN list of this many. */
	private static function marks( array $list ) { return implode( ', ', array_fill( 0, count( $list ), '%s' ) ); }

	private static function err( $code, $msg, $status = 409 ) { return new WP_Error( $code, $msg, array( 'status' => $status ) ); }
	private static function changed() { return self::err( 'changed', __( 'It just changed. Look again.', 'zorderz' ) ); }

	private static function strings( $v ) { return is_array( $v ) ? array_values( array_filter( $v, 'is_string' ) ) : array(); }

	/** A name by its letters and digits alone. */
	private static function bare( $s ) { return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( (string) $s ) ); }

	/** sign, trailer or fix, in metres. A business sets its own with the filter zrp_see_metres; each is held between 5 and 1000. */
	public static function metres( $what ) {
		$d = array( 'sign' => self::SIGN_M, 'trailer' => self::TRAILER_M, 'fix' => self::FIX_M );
		$f = (array) apply_filters( 'zrp_see_metres', $d );
		$v = isset( $f[ $what ] ) && is_numeric( $f[ $what ] ) ? (float) $f[ $what ] : (float) $d[ $what ];
		return (int) max( 5, min( 1000, round( $v ) ) );
	}

	/** What Media keeps of it: what was done, and a code. */
	private static function did( $did, $why = '' ) {
		return array( 'did' => (string) $did, 'why' => substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $why ) ), 0, self::WHY_MAX ) );
	}

	/** Why a photo was not linked, as a code. */
	private static function not_linked( $r ) {
		return is_wp_error( $r ) ? (string) $r->get_error_code() : ( is_array( $r ) && ! empty( $r['already'] ) ? 'used' : 'not_linked' );
	}

	/*
	 * One thing at a time for one person's photos: two readings, or a reading and an answer, never both make a log of the
	 * same sign. By MySQL's GET_LOCK, which ends with the connection, so nothing is left locked by a run that dies. Only a
	 * plain "no" means someone else has it: a database without such locks carries on, and every write is guarded besides.
	 */
	private static function lock( $uid, $wait ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( ! self::named_locks() ) {
			return true;
		}
		if ( ! self::holds( $uid ) ) {
			$got = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::lock_name( $uid ), (int) $wait ) );
			if ( '1' !== $got ) {
				return '0' !== $got;
			}
		}
		self::$held[ $uid ] = ( self::$held[ $uid ] ?? 0 ) + 1;
		return true;
	}
	/** Is the database MySQL or MariaDB, spoken to as WordPress does (a replacement for WordPress's own class may not say so)? */
	private static function named_locks() {
		global $wpdb;
		try {
			return ! empty( $wpdb->is_mysql ) || ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof \mysqli );
		} catch ( \Throwable $e ) {
			return false;
		}
	}
	private static function holds( $uid ) { return ! empty( self::$held[ (int) $uid ] ); }
	private static function unlock( $uid ) {
		global $wpdb;
		if ( self::holds( $uid ) && ! --self::$held[ (int) $uid ] ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name( $uid ) ) );
		}
	}
	private static function lock_name( $uid ) {
		global $wpdb;
		return 'zrp_see_' . substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . (int) $uid ), 0, 24 );
	}

	/* ------------------------------------------------------------------ the reader asks */

	/** zdz_see_act( null, { use, media, user_id, which_trailer, words, vehicles, trailer_words } ), with its history kept. */
	public static function on_read( $prev, $ask = array() ) {
		$ask = is_array( $ask ) ? $ask : array();
		$num = function ( $k ) use ( $ask ) { return is_numeric( $ask[ $k ] ?? null ) ? (int) $ask[ $k ] : 0; };
		return ZRP_Events::run( function () use ( $prev, $ask ) { return self::act( $prev, $ask ); }, $num( 'user_id' ), 'photo', $num( 'media' ) );
	}

	/**
	 * What this photo is made into. Another app's answer is left alone. The work is done as the person who took the photo,
	 * and whoever was signed in before is put back however it ends.
	 */
	public static function act( $prev, array $ask ) {
		if ( null !== $prev ) {
			return $prev;
		}
		$use = is_string( $ask['use'] ?? null ) ? $ask['use'] : '';
		$mid = is_numeric( $ask['media'] ?? null ) ? (int) $ask['media'] : 0;
		$uid = is_numeric( $ask['user_id'] ?? null ) ? (int) $ask['user_id'] : 0;
		if ( ! in_array( $use, array( 'sign', 'trailer' ), true ) || $mid <= 0 || $uid <= 0 ) {
			return self::did( 'nothing', 'ask' );
		}
		if ( ZRP_Mkt::$pv ) {
			return self::did( 'nothing', 'pv' );   // never into the Privacy View account's own tables
		}
		if ( ! self::use_on( $use ) ) {
			return self::did( 'nothing', 'off' );
		}
		$was = (int) get_current_user_id();
		try {
			if ( $was !== $uid ) {
				wp_set_current_user( $uid );
			}
			if ( ! self::lock( $uid, 20 ) ) {
				return self::did( 'nothing', 'busy' );   // the reader keeps its reading and asks again
			}
			try {
				if ( self::logged_before( $mid ) ) {
					return self::did( 'nothing', 'once' );
				}
				return 'sign' === $use ? self::sign_from( $mid, $uid ) : self::trailer_from( $mid, $uid, $ask );
			} finally {
				self::unlock( $uid );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Route Planner: a photo that was read logged nothing (' . get_class( $e ) . ').' );
			return self::did( 'nothing', 'error' );
		} finally {
			if ( $was !== $uid ) {
				wp_set_current_user( $was );
			}
		}
	}

	/** Is this use On now? Media says; without it, nothing is. */
	private static function use_on( $use ) {
		return class_exists( 'ZML_See' ) && method_exists( 'ZML_See', 'uses' ) && 'on' === ( ZML_See::uses()[ $use ] ?? 'off' );
	}

	/** Did this photo make a log already? Its history says so after the log was taken back too: a photo logs once. */
	private static function logged_before( $mid ) {
		return ZRP_Events::ready() && (bool) self::rows( "SELECT id FROM {event} WHERE media_id = %d AND via IN ( 'photo', 'answer' ) LIMIT 1", (int) $mid );
	}

	/**
	 * May this photo be acted on, and what does it prove? The person may log here; the photo is theirs and they took it
	 * themselves; it is on no log yet; it counts as proof; it says when it was taken, within the last 7 days.
	 *
	 * @return array|string ZRP_Mkt::judge()'s answer, or the reason code
	 */
	public static function photo( $mid, $uid ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( ! ZRP_Mkt::may_log( $uid ) ) {
			return 'not_allowed';
		}
		if ( ! class_exists( 'ZDZ_User_Media' ) ) {
			return 'no_media';
		}
		$m = ZDZ_User_Media::get_by_id( (int) $mid );
		if ( ! is_array( $m ) ) {
			return '' === (string) ( $wpdb->last_error ?? '' ) ? 'no_photo' : 'error';   // gone, or only not read this time
		}
		if ( (int) ( $m['user_id'] ?? 0 ) !== $uid || (int) ( ZRP_Mkt::media_meta( $m )['uploaded_by'] ?? 0 ?: $uid ) !== $uid ) {
			return 'not_theirs';   // someone else's, or one moved to them that someone else took
		}
		if ( ZRP_Mkt::media_used( (int) $mid ) ) {
			return 'used';
		}
		$j = ZRP_Mkt::judge( $m, null, $uid );
		if ( null === $j['lat'] ) {
			return 'no_place';
		}
		if ( empty( $j['ok'] ) ) {
			return 'no_proof';
		}
		if ( empty( $j['at_known'] ) ) {
			return 'no_time';   // the time it landed says nothing of when it was taken
		}
		return (int) $j['at'] < ZRP_Mkt::now() - self::MAX_AGE_S ? 'old' : $j;
	}

	/* ------------------------------------------------------------------ a yard sign */

	private static function sign_from( $mid, $uid ) {
		$j = self::photo( $mid, $uid );
		if ( ! is_array( $j ) ) {
			return self::did( 'nothing', $j );
		}
		if ( class_exists( 'ZRP_Sign_Find' ) ) {
			foreach ( self::placing( $uid ) as $p ) {
				$pin = ZRP_Sign_Find::pin_for( (int) $p['id'], $j['lat'], $j['lng'] );
				if ( $pin ) {
					return self::said_no_sign( $pin, (int) $j['at'] ) ? self::did( 'nothing', 'not_ours' ) : self::linked_sign( (int) $p['id'], $mid, $uid, 'placed', false );
				}
			}
			if ( self::booked_pin( $j['lat'], $j['lng'] ) ) {
				return self::did( 'nothing', 'booked_pin' );   // a drop not started yet, or someone else's to place
			}
		}
		$own = self::asks_ready() ? self::own_offer( $uid, $j ) : null;
		if ( $own ) {
			return self::ask( 'sign', $uid, $mid, $j, $own, array() );
		}
		$then = self::there_then( $j['lat'], $j['lng'], (int) $j['at'] );
		if ( '' !== $then ) {
			return self::did( 'nothing', $then );
		}
		$p    = self::session( $uid, (int) $j['at'] );
		$made = ! $p;
		if ( $made ) {
			$p = self::new_drop( $uid );
			if ( is_wp_error( $p ) ) {
				return self::did( 'nothing', $p->get_error_code() );
			}
		}
		return self::linked_sign( (int) $p['id'], $mid, $uid, $made ? 'logged' : 'joined', $made );
	}

	/**
	 * The photo linked as a sign of that drop, and the sign marked as made from a photo. Half-made work never stays: a sign
	 * the photo made is marked, so Not a sign is offered, and a drop made for it that holds nothing is taken back.
	 */
	private static function linked_sign( $pid, $mid, $uid, $did, $made ) {
		try {
			$r = ZRP_Mkt::link( $pid, 'sign', 0, $mid, null, $uid );
			if ( is_array( $r ) && ! empty( $r['linked'] ) && ! empty( $r['sign'] ) ) {
				self::write( 'UPDATE {sign} SET see = %d, see_media = NULL WHERE id = %d AND media_id = %d', self::ASK, (int) $r['sign'], (int) $mid );
				return self::did( $did, empty( $r['ok'] ) ? 'not_proof' : '' );
			}
		} catch ( \Throwable $e ) {
			self::write( 'UPDATE {sign} SET see = %d WHERE placement_id = %d AND media_id = %d AND see = 0', self::ASK, (int) $pid, (int) $mid );
			if ( $made ) {
				self::drop_empty( $pid );
			}
			throw $e;
		}
		if ( $made ) {
			self::drop_empty( $pid );
		}
		return self::did( 'nothing', self::not_linked( $r ) );
	}

	/** A drop that holds no sign, standing or waiting: taken off as never placed (never shown as called off). */
	private static function drop_empty( $pid ) {
		$holds = array_filter( ZRP_Mkt::signs_of( (int) $pid, true ), function ( $s ) { return 'undone' !== $s['state']; } );
		if ( ! $holds ) {
			self::write( "UPDATE {place} SET state = 'undone', undone_at = %s, updated_at = %s WHERE id = %d AND state <> 'undone'", ZRP_Mkt::utc(), ZRP_Mkt::utc(), (int) $pid );
		}
	}

	/** This person's booked drops that are started and have pins left to place. */
	private static function placing( $uid ) {
		$rows = self::rows( "SELECT * FROM {place} WHERE kind = 'signs' AND state = 'out' AND user_id = %d AND booked_at IS NOT NULL ORDER BY id DESC LIMIT 10", (int) $uid );
		return array_values( array_filter( $rows, function ( $p ) { return (bool) ZRP_Sign_Find::planned( (int) $p['id'] ); } ) );
	}

	/** Is any pin still to be placed, of any booked drop, within its own reach of this point? */
	private static function booked_pin( $lat, $lng ) {
		list( $s, $n, $w, $e ) = self::box( $lat, $lng, 0.001 );   // about 110 m; pin_for() measures each pin's own reach
		$drops = self::rows( "SELECT DISTINCT s.placement_id AS id FROM {sign} s JOIN {place} p ON p.id = s.placement_id WHERE s.state = 'planned' AND p.kind = 'signs' AND p.state IN ( 'planned', 'out' ) AND p.booked_at IS NOT NULL AND s.plan_lat BETWEEN %f AND %f AND s.plan_lng BETWEEN %f AND %f LIMIT 50", $s, $n, $w, $e );
		foreach ( $drops as $d ) {
			if ( ZRP_Sign_Find::pin_for( (int) $d['id'], $lat, $lng ) ) {
				return true;
			}
		}
		return false;
	}

	/** A box $half degrees of latitude to each side of a point: south, north, west, east. */
	private static function box( $lat, $lng, $half ) {
		$lat  = (float) $lat;
		$lng  = (float) $lng;
		$side = $half / max( 0.2, cos( deg2rad( $lat ) ) );
		return array( $lat - $half, $lat + $half, $lng - $side, $lng + $side );
	}

	/** Every sign near a point that is out, back, missing, or was taken off as not a sign; each with its drop and its distance (m). */
	private static function signs_near( $lat, $lng ) {
		$reach = self::metres( 'sign' );
		list( $s, $n, $w, $e ) = self::box( $lat, $lng, max( 0.0005, $reach / 100000 ) );
		$out = array();
		foreach ( self::rows( "SELECT s.*, p.user_id AS p_user, p.state AS p_state, p.kind AS p_kind FROM {sign} s LEFT JOIN {place} p ON p.id = s.placement_id WHERE ( s.state IN ( 'out', 'back', 'missing' ) OR ( s.state = 'undone' AND s.see_media IS NOT NULL AND s.media_id IS NULL ) ) AND s.lat BETWEEN %f AND %f AND s.lng BETWEEN %f AND %f LIMIT 200", $s, $n, $w, $e ) as $r ) {
			$r['m'] = ZRP_Mkt::dist( $lat, $lng, $r['lat'], $r['lng'] );
			if ( $r['m'] <= $reach ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/**
	 * Why a sign photographed here and then is nothing new; '' when it is. already_out: a sign of ours stands here, whoever
	 * logged it and whether or not its photo counted. already_logged: one stood here when the photo was taken and was
	 * picked up or lost since, so a photo read late never logs a sign that is gone. not_ours: a person took off what a photo
	 * of the same few hours had logged here. A drop someone removed is no sign standing.
	 */
	public static function there_then( $lat, $lng, $at ) {
		$at   = (int) $at;
		$gone = false;
		$not  = false;
		foreach ( self::signs_near( $lat, $lng ) as $r ) {
			$placed = ZRP_Mkt::ts( $r['placed_at'] );
			$same   = $placed && abs( $placed - $at ) <= self::JOIN_S;
			if ( 'undone' === $r['state'] ) {
				$not = $not || $same;
			} elseif ( 'undone' === (string) $r['p_state'] ) {
				$not = $not || ( $same && (int) $r['see'] > 0 );   // the drop a photo made, undone by its person
			} elseif ( 'out' === $r['state'] ) {
				return 'already_out';
			} else {
				$back = ZRP_Mkt::ts( $r['back_at'] );
				$gone = $gone || ( ( ! $placed || $placed <= $at + self::JOIN_S ) && ( ! $back || $back >= $at ) );
			}
		}
		return $gone ? 'already_logged' : ( $not ? 'not_ours' : '' );
	}

	/** Was a sign at this pin taken off as not one, from a photo of the same few hours? */
	private static function said_no_sign( array $pin, $at ) {
		$was = (int) ( $pin['see_media'] ?? 0 );
		if ( $was <= 0 ) {
			return false;
		}
		$m = class_exists( 'ZDZ_User_Media' ) ? ZDZ_User_Media::get_by_id( $was ) : null;
		$t = is_array( $m ) ? ZRP_Mkt::local_ts( (string) ( $m['captured_at'] ?? '' ) ) : 0;
		return abs( ( $t ?: ZRP_Mkt::ts( $pin['updated_at'] ) ) - (int) $at ) <= self::JOIN_S;
	}

	/** This person's drop made from photos, still out and with room, holding a sign photographed within 3 hours of this one. */
	private static function session( $uid, $at ) {
		$p = self::rows(
			"SELECT * FROM {place} p WHERE p.kind = 'signs' AND p.user_id = %d AND p.state = 'out' AND p.see_start >= 1 AND p.booked_at IS NULL AND EXISTS ( SELECT 1 FROM {sign} s WHERE s.placement_id = p.id AND s.state = 'out' AND s.placed_at BETWEEN %s AND %s ) ORDER BY p.id DESC LIMIT 1",
			(int) $uid, ZRP_Mkt::utc( $at - self::JOIN_S ), ZRP_Mkt::utc( $at + self::JOIN_S )
		)[0] ?? null;
		return $p && count( ZRP_Mkt::signs_of( (int) $p['id'], true ) ) < ZRP_Mkt::MAX_SIGNS ? $p : null;
	}

	/** A new drop for this person, with the design and the words Log yard signs would give it, within the same daily limit. */
	private static function new_drop( $uid ) {
		global $wpdb;
		$day = 'zrp_mkt_n_' . (int) $uid . '_' . gmdate( 'Ymd', ZRP_Mkt::now() );
		$n   = (int) get_transient( $day );
		if ( $n >= ZRP_Mkt::MAX_LOGS ) {
			return self::err( 'enough', '' );
		}
		$list = ZRP_Mkt::promote();
		$dk   = ZRP_Signs::pick( (int) $uid, '' );
		$say  = (string) ( ZRP_Signs::designs()[ $dk ]['promotes'] ?? '' );
		$say  = in_array( $say, $list, true ) ? $say : (string) get_user_meta( (int) $uid, ZRP_Mkt::META_PR, true );
		$now  = ZRP_Mkt::utc();
		$row  = array(
			'kind'       => 'signs',
			'user_id'    => (int) $uid,
			'state'      => 'out',
			'design'     => (string) $dk,
			'promoting'  => in_array( $say, $list, true ) ? $say : (string) ( $list[0] ?? '' ),
			'see_start'  => self::ASK,
			'created_at' => $now,
			'updated_at' => $now,
		);
		if ( ! $wpdb->insert( ZRP_Mkt::t_place(), $row ) ) {
			return self::err( 'db', '' );
		}
		$id = (int) $wpdb->insert_id;   // read before anything else writes
		set_transient( $day, $n + 1, DAY_IN_SECONDS );
		return ZRP_Mkt::get( $id ) ?? self::err( 'db', '' );
	}

	/* ------------------------------------------------------------------ a trailer */

	/**
	 * Every trailer of the business, on or off, that a photo of this look can be of: those the look names; and, because the
	 * reader cannot tell apart what no look names, any trailer no look names that has no name on it, or a name seen on this one.
	 * None when the look names no trailer the business has, or the app that keeps its vehicles did not answer.
	 */
	public static function trailer_keys( array $ask ) {
		$all = ZRP_Mkt::trailers( false );
		$own = array_values( array_intersect( array_map( 'strval', array_keys( $all ) ), self::strings( $ask['vehicles'] ?? null ) ) );
		if ( ! $own || ( has_filter( 'zdz_company_vehicles' ) && null === ZRP_Mkt::team_trailers() ) ) {
			return array();
		}
		$listed = array();
		foreach ( class_exists( 'ZML_See' ) && method_exists( 'ZML_See', 'trailers' ) ? (array) ZML_See::trailers() : array() as $look ) {
			$listed = array_merge( $listed, self::strings( $look['vehicles'] ?? null ) );
		}
		$names = array_filter( array_map( array( __CLASS__, 'bare' ), self::strings( $ask['trailer_words'] ?? null ) ), 'strlen' );
		foreach ( array_diff_key( $all, array_flip( array_merge( $own, $listed ) ) ) as $key => $t ) {
			$brand = self::bare( $t['brand'] );
			$said  = array_filter( $names, function ( $n ) use ( $brand ) { return '' !== $brand && ( false !== mb_strpos( $n, $brand ) || false !== mb_strpos( $brand, $n ) ); } );
			if ( '' === $brand || $said ) {
				$own[] = (string) $key;
			}
		}
		return $own;
	}

	/** Was a name read on the photo that says it is this trailer? No names given is no. */
	private static function named( array $ask ) {
		return (bool) array_intersect( self::strings( $ask['words'] ?? null ), self::strings( $ask['trailer_words'] ?? null ) );
	}

	private static function trailer_from( $mid, $uid, array $ask ) {
		$keys = self::trailer_keys( $ask );
		if ( ! $keys || ! self::named( $ask ) ) {
			return self::did( 'nothing', 'which_trailer' );
		}
		$j = self::photo( $mid, $uid );
		if ( ! is_array( $j ) ) {
			return self::did( 'nothing', $j );
		}
		if ( 1 === count( $keys ) ) {
			ZRP_Mkt::where_at( $j['lat'], $j['lng'], $uid );   // the roads are read before the lock, so a log made under it is quick
		}
		if ( class_exists( 'ZRP_Book' ) && ! ZRP_Book::lock( 'trailers', 10 ) ) {
			return self::did( 'nothing', 'busy' );
		}
		try {
			return self::trailer_locked( $mid, $uid, $keys, $j );
		} finally {
			if ( class_exists( 'ZRP_Book' ) ) {
				ZRP_Book::unlock( 'trailers' );
			}
		}
	}

	/**
	 * Under the trailers' lock: picked up, dropped off, both, asked, or nothing. $mark: how the log is marked (ASK from the
	 * reader, OK when the person named the trailer). $named: they named this one. $said: why a drop-off was refused, in
	 * words, for them alone.
	 */
	private static function trailer_locked( $mid, $uid, array $keys, array $j, $mark = self::ASK, $named = false, &$said = '' ) {
		$said    = '';
		$near    = self::by_a_parking( $uid, $j );
		$unknown = ! $named && self::fleet_unknown_out();
		$many    = ! $named && ( count( $keys ) > 1 || $unknown );   // the photo could be of more than one trailer
		if ( $many && ! $unknown && ! $near && self::asks_ready() ) {
			$tow = self::tow_keys( $uid, $keys );
			if ( self::answerable( $uid, $tow, $j ) ) {
				return self::ask( 'trailer', $uid, $mid, $j, null, $tow );
			}
		}
		$outs = self::parkings_out( $uid, $keys, $j );
		$did  = array();
		$why  = 'no_booking';
		if ( $near ) {
			$why = 'still_there';                 // a photo of it, or of another of theirs, where it stands
		} elseif ( $many || count( $outs ) > 1 ) {
			$why = 'which_trailer';               // it could be another one: the person logs it
		} elseif ( $outs ) {
			$why = self::pick_up( $outs[0], $mid, $uid, $j, $mark );
			if ( '' === $why ) {
				$did[] = 'picked_up';
			}
		}
		$booked = ! $many && class_exists( 'ZRP_Book' ) ? self::booking_here( $uid, $keys, $j ) : null;
		if ( $booked ) {
			$why = self::drop_off( $booked, $mid, $uid, $mark, (bool) $did, $said );
			if ( '' === $why ) {
				$did[] = 'dropped_off';
			}
		}
		return $did ? self::did( 2 === count( $did ) ? 'moved' : $did[0] ) : self::did( 'nothing', $why );
	}

	/** A reading of a place too rough, or not known well enough, to say that a trailer moved. */
	private static function rough( $acc ) { return ! is_numeric( $acc ) || (int) $acc > self::metres( 'fix' ); }

	/** A parking picked up, photographed where the trailer was left. '' when done, else why not. */
	private static function pick_up( array $p, $mid, $uid, array $j, $mark ) {
		if ( self::rough( $j['acc'] ) || self::rough( $p['acc_m'] ) ) {
			return 'accuracy';
		}
		// the mark Pick up leaves, only by this write: a press of the person's own meanwhile is theirs and is never taken back
		if ( ! self::write( "UPDATE {place} SET end_logged_at = %s, end_by = %d, updated_at = %s WHERE id = %d AND state = 'out' AND end_logged_at IS NULL", ZRP_Mkt::utc(), (int) $uid, ZRP_Mkt::utc(), (int) $p['id'] ) ) {
			return 'changed';
		}
		try {
			$r = ZRP_Mkt::link( (int) $p['id'], 'end', 0, $mid, null, $uid );
			if ( is_array( $r ) && ! empty( $r['linked'] ) && ! empty( $r['ok'] ) ) {
				self::write( 'UPDATE {place} SET see_end = %d WHERE id = %d AND end_media = %d', $mark, (int) $p['id'], (int) $mid );
				return '';
			}
		} catch ( \Throwable $e ) {
			self::end_failed( $p, $mid );
			throw $e;
		}
		self::end_failed( $p, $mid );
		return self::not_linked( $r );
	}

	/** A pick-up that did not take: one that was finished stays, marked, so It wasn't is offered; anything less is as if never read. */
	private static function end_failed( array $p, $mid ) {
		self::write( "UPDATE {place} SET see_end = %d WHERE id = %d AND end_media = %d AND state = 'back'", self::ASK, (int) $p['id'], (int) $mid );
		self::write( "UPDATE {place} SET end_media = NULL, end_ok = 0, end_why = '', end_at = NULL, moved_m = NULL, see_end = 0, updated_at = %s WHERE id = %d AND state = 'out' AND end_media = %d", ZRP_Mkt::utc(), (int) $p['id'], (int) $mid );
		self::write( "UPDATE {place} SET end_logged_at = NULL, end_by = NULL WHERE id = %d AND state = 'out' AND end_media IS NULL", (int) $p['id'] );
	}

	/** A booking dropped off, exactly as Drop it off does it, the photo its start. '' when done, else why not. */
	private static function drop_off( array $booked, $mid, $uid, $mark, $again, &$said ) {
		$p = ZRP_Book::drop_now( $booked, $uid, true );
		if ( is_wp_error( $p ) ) {
			$said = $p->get_error_message();
			return (string) $p->get_error_code();
		}
		// marked before the photo is linked, so a drop-off that could not be finished still offers It wasn't
		self::write( "UPDATE {place} SET see_start = %d WHERE id = %d AND state = 'out'", $mark, (int) $p['id'] );
		try {
			$r = ZRP_Mkt::link( (int) $p['id'], 'start', 0, $mid, null, $uid, $again );
			if ( is_array( $r ) && ! empty( $r['linked'] ) && ! empty( $r['ok'] ) ) {
				return '';
			}
		} catch ( \Throwable $e ) {
			self::start_failed( $p, $mid );
			throw $e;
		}
		self::start_failed( $p, $mid );
		return self::not_linked( $r );
	}

	/** What a drop-off writes on a booking, cleared: it is booked again, as it was. */
	const BOOKED = "state = 'planned', created_at = %s, updated_at = %s, expect = NULL, start_media = NULL, start_ok = 0, start_why = '', placed_at = NULL, due_at = NULL, due_why = '', lat = NULL, lng = NULL, acc_m = NULL, where_text = '', jur = '', city = '', see_start = 0";

	/** A drop-off that did not take: one whose place and due day were written stays, marked; anything less is booked again. */
	private static function start_failed( array $p, $mid ) {
		self::write( 'UPDATE {place} SET ' . self::BOOKED . " WHERE id = %d AND state = 'out' AND end_logged_at IS NULL AND ( start_media IS NULL OR ( start_media = %d AND due_at IS NULL ) )", $p['booked_at'] ?: $p['created_at'], ZRP_Mkt::utc(), (int) $p['id'], (int) $mid );
	}

	/** This person's parkings of these trailers (null: of any), proven, not picked up, and there before the photo; the newest first. */
	private static function parkings_out( $uid, $keys, array $j ) {
		if ( is_array( $keys ) && ! $keys ) {
			return array();
		}
		$of   = is_array( $keys ) ? ' AND trailer IN ( ' . self::marks( $keys ) . ' )' : '';
		$rows = self::rows( "SELECT * FROM {place} WHERE kind = 'trailer' AND state = 'out' AND user_id = %d AND start_ok = 1 AND end_ok = 0{$of} ORDER BY id DESC LIMIT 10", (int) $uid, ...( is_array( $keys ) ? $keys : array() ) );
		return array_values( array_filter( $rows, function ( $r ) use ( $j ) {
			$placed = ZRP_Mkt::ts( $r['placed_at'] );
			return $placed && $placed < (int) $j['at'];
		} ) );
	}

	/** Was the photo taken at any parking of theirs? Both readings' own error counts, in favour of "still there". */
	private static function by_a_parking( $uid, array $j ) {
		$err = function ( $acc ) { return is_numeric( $acc ) ? max( 0, (int) $acc ) : 0; };
		foreach ( self::parkings_out( $uid, null, $j ) as $p ) {
			if ( is_numeric( $p['lat'] ) && ZRP_Mkt::dist( $p['lat'], $p['lng'], $j['lat'], $j['lng'] ) <= self::metres( 'trailer' ) + $err( $j['acc'] ) + $err( $p['acc_m'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Is a trailer out, whoever parked it, that is not on the list now? Then the fleet is not known, and no photo is of one alone. */
	private static function fleet_unknown_out() {
		$keys = array_map( 'strval', array_keys( ZRP_Mkt::trailers( false ) ) );
		return ! $keys || (bool) self::rows( "SELECT id FROM {place} WHERE kind = 'trailer' AND state = 'out' AND trailer NOT IN ( " . self::marks( $keys ) . ' ) LIMIT 1', ...$keys );
	}

	/** This person's booking of one of these trailers at the photo's place, open from a day before to the end of its stay; the nearest. */
	private static function booking_here( $uid, array $keys, array $j ) {
		$best = null;
		foreach ( $keys ? self::rows( "SELECT * FROM {place} WHERE kind = 'trailer' AND state = 'planned' AND user_id = %d AND trailer IN ( " . self::marks( $keys ) . ' ) ORDER BY plan_at ASC LIMIT 20', (int) $uid, ...$keys ) : array() as $r ) {
			$from = ZRP_Mkt::ts( $r['plan_at'] );
			$to   = ZRP_Mkt::ts( $r['plan_due'] );
			if ( ! $from || ! is_numeric( $r['plan_lat'] ) || ! is_numeric( $r['plan_lng'] ) || (int) $j['at'] < $from - ZRP_Book::DROP_EARLY_S || ( $to && (int) $j['at'] > $to ) ) {
				continue;
			}
			$m = ZRP_Mkt::dist( $r['plan_lat'], $r['plan_lng'], $j['lat'], $j['lng'] );
			if ( $m <= self::metres( 'trailer' ) && ( ! $best || $m < $best[0] ) ) {
				$best = array( $m, $r );
			}
		}
		return $best ? $best[1] : null;
	}

	/* ------------------------------------------------------------------ a question from a photo */

	/**
	 * The sign of the person's own that a photo is probably of: one they logged themselves, out, with no photo that counts
	 * and nobody else's photo on it, close by, and pressed no more than 3 hours before the photo. Null when another sign of
	 * ours is as near, stood here too when the photo was taken, or stood here then and was taken off since.
	 */
	private static function own_offer( $uid, array $j ) {
		$at    = (int) $j['at'];
		$best  = null;
		$there = array();
		foreach ( self::signs_near( $j['lat'], $j['lng'] ) as $r ) {
			if ( 'undone' === $r['state'] || 'undone' === (string) $r['p_state'] ) {
				continue;
			}
			$placed = ZRP_Mkt::ts( $r['placed_at'] );
			if ( 'out' !== $r['state'] ) {
				$back = ZRP_Mkt::ts( $r['back_at'] );
				if ( ( ! $placed || $placed <= $at + self::EARLY_S ) && ( ! $back || $back >= $at ) ) {
					return null;
				}
				continue;
			}
			$there[] = $r + array( 'then' => $placed && $placed <= $at + self::EARLY_S );
			$own     = (int) $r['user_id'] === (int) $uid && (int) $r['p_user'] === (int) $uid && 'signs' === (string) $r['p_kind'] && 'out' === (string) $r['p_state'];
			if ( $own && empty( $r['proof_ok'] ) && $placed && $at >= $placed - self::EARLY_S && $at <= $placed + self::JOIN_S
				&& self::own_or_none( (int) $r['media_id'], $uid ) && ( ! $best || $r['m'] < $best['m'] ) ) {
				$best = $r;
			}
		}
		foreach ( $best ? $there : array() as $r ) {
			if ( $r['id'] !== $best['id'] && ( $r['m'] <= $best['m'] || $r['then'] ) ) {
				return null;
			}
		}
		return $best;
	}

	/** A sign holds no photo, or the person's own: nobody else's is ever replaced. */
	private static function own_or_none( $mid, $uid ) {
		if ( $mid <= 0 ) {
			return true;
		}
		$m = class_exists( 'ZDZ_User_Media' ) ? ZDZ_User_Media::get_by_id( $mid ) : null;
		return is_array( $m ) && (int) ( $m['user_id'] ?? 0 ) === (int) $uid;
	}

	/** Those of these trailers that this person may take, in the list's order. */
	private static function tow_keys( $uid, array $keys ) {
		return array_map( 'strval', array_keys( array_filter( array_intersect_key( ZRP_Mkt::trailers( false ), array_flip( $keys ) ), function ( $t ) use ( $uid ) { return ZRP_Mkt::may_take( (int) $uid, $t ); } ) ) );
	}

	/**
	 * Would naming one of these trailers log anything? A booking of theirs here, of one they may take now; or a parking of
	 * theirs that a pick-up could end, with two good readings and Pick up not pressed (that one is finished on its card).
	 */
	private static function answerable( $uid, array $keys, array $j ) {
		$now = array_map( 'strval', array_keys( ZRP_Mkt::trailers_for( (int) $uid ) ) );
		if ( class_exists( 'ZRP_Book' ) && self::booking_here( $uid, array_values( array_intersect( $keys, $now ) ), $j ) ) {
			return true;
		}
		foreach ( self::rough( $j['acc'] ) ? array() : self::parkings_out( $uid, $keys, $j ) as $p ) {
			if ( empty( $p['end_logged_at'] ) && ! self::rough( $p['acc_m'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Keep the question; the same photo asked again is the same question. */
	private static function ask( $kind, $uid, $mid, array $j, $sign, array $keys ) {
		global $wpdb;
		$why = 'sign' === $kind ? 'own_sign' : 'which_trailer';
		$was = self::rows( 'SELECT state FROM {ask} WHERE media_id = %d', (int) $mid )[0] ?? null;
		if ( ! $was ) {
			$quiet = $wpdb->suppress_errors( true );   // another run may have kept it a moment ago: the photo's key refuses a second
			$kept  = $wpdb->insert( self::t_ask(), array(
				'kind'         => $kind,
				'user_id'      => (int) $uid,
				'media_id'     => (int) $mid,
				'placement_id' => $sign ? (int) $sign['placement_id'] : 0,
				'sign_id'      => $sign ? (int) $sign['id'] : 0,
				'trailers'     => implode( ',', $keys ),
				'taken_at'     => ZRP_Mkt::utc( (int) $j['at'] ),
				'created_at'   => ZRP_Mkt::utc(),
			) );
			$wpdb->suppress_errors( $quiet );
			$was = $kept ? array( 'state' => 'open' ) : ( self::rows( 'SELECT state FROM {ask} WHERE media_id = %d', (int) $mid )[0] ?? null );
		}
		if ( ! $was ) {
			return self::did( 'nothing', 'not_kept' );
		}
		return 'open' === (string) $was['state'] ? self::did( 'asked', $why ) : self::did( 'nothing', 'answered' );
	}

	/**
	 * A question's end: how it ended and what it led to, and Media is told. $from: the states it may be ended from, so an
	 * answer and the list never both end it.
	 */
	private static function close( array $a, $state, $answer, $did, $why, array $from ) {
		$n = self::write( 'UPDATE {ask} SET state = %s, answer = %s, answered_at = %s WHERE id = %d AND state IN ( ' . self::marks( $from ) . ' )', $state, substr( (string) $answer, 0, 24 ), ZRP_Mkt::utc(), (int) $a['id'], ...$from );
		if ( $n ) {
			do_action( 'zdz_see_answered', (int) $a['media_id'], (string) $did, (string) $why );
		}
		return (bool) $n;
	}

	/** A question that nobody will answer now: $why is one of photo()'s codes, moot or no_answer. */
	private static function gone( array $a, $why, array $from = array( 'open' ) ) { return self::close( $a, 'gone', $why, 'nothing', $why, $from ); }

	/** The sign a question is about, and its drop, while it still waits for its photo: out, theirs, with none that counts. */
	private static function sign_still( array $a ) {
		$s = ZRP_Mkt::sign( (int) $a['sign_id'] );
		$p = $s ? ZRP_Mkt::get( (int) $s['placement_id'] ) : null;
		$u = (int) $a['user_id'];
		return $p && 'out' === $s['state'] && 'out' === $p['state'] && empty( $s['proof_ok'] ) && (int) $s['user_id'] === $u && (int) $p['user_id'] === $u
			&& (int) $p['id'] === (int) $a['placement_id'] && self::own_or_none( (int) $s['media_id'], $u ) ? array( $s, $p ) : null;
	}

	private static function offered( array $a ) { return array_values( array_filter( explode( ',', (string) $a['trailers'] ), 'strlen' ) ); }

	/** Does this question still stand? '' when it does; else why not: a photo that can no longer be used, or moot (what it asked about changed). */
	private static function still( array $a ) {
		$uid = (int) $a['user_id'];
		$j   = self::photo( (int) $a['media_id'], $uid );
		if ( ! is_array( $j ) ) {
			return (string) $j;
		}
		if ( 'sign' === $a['kind'] ) {
			return self::sign_still( $a ) ? '' : 'moot';
		}
		return ! self::by_a_parking( $uid, $j ) && self::answerable( $uid, self::tow_keys( $uid, self::offered( $a ) ), $j ) ? '' : 'moot';
	}

	/** Was what a question about this trailer could have logged, logged by other means since the photo: its booking here dropped off, or its parking picked up? */
	private static function logged_since( array $a, $key, array $j ) {
		$from = min( (int) $j['at'], ZRP_Mkt::ts( $a['created_at'] ) );
		foreach ( self::rows( "SELECT * FROM {place} WHERE kind = 'trailer' AND user_id = %d AND state IN ( 'out', 'back' ) AND trailer = %s ORDER BY id DESC LIMIT 20", (int) $a['user_id'], $key ) as $r ) {
			$placed  = ZRP_Mkt::ts( $r['placed_at'] );
			$dropped = ! empty( $r['booked_at'] ) && is_numeric( $r['plan_lat'] ) && ZRP_Mkt::ts( $r['created_at'] ) >= $from && ZRP_Mkt::dist( $r['plan_lat'], $r['plan_lng'], $j['lat'], $j['lng'] ) <= self::metres( 'trailer' );
			if ( $dropped || ( ! empty( $r['end_logged_at'] ) && ZRP_Mkt::ts( $r['end_logged_at'] ) >= $from && $placed && $placed < $from ) ) {
				return true;
			}
		}
		return false;
	}

	/** Questions an answer that died left held, open again once they were held longer than $age seconds. */
	private static function let_go( $uid, $age = self::BUSY_S ) {
		self::write( "UPDATE {ask} SET state = 'open', answered_at = NULL WHERE user_id = %d AND state = 'busy' AND ( answered_at IS NULL OR answered_at <= %s )", (int) $uid, ZRP_Mkt::utc( ZRP_Mkt::now() - max( 0, (int) $age ) ) );
	}

	/** Daily: questions nobody answered in a week go, whoever they were for, and what an answer that died held is let go. */
	public static function sweep() {
		if ( ! self::asks_ready() ) {
			return;
		}
		$now = ZRP_Mkt::now();
		self::write( "UPDATE {ask} SET state = 'open', answered_at = NULL WHERE state = 'busy' AND ( answered_at IS NULL OR answered_at <= %s )", ZRP_Mkt::utc( $now - self::BUSY_S ) );
		foreach ( self::rows( "SELECT * FROM {ask} WHERE state = 'open' AND created_at <= %s ORDER BY id ASC LIMIT 500", ZRP_Mkt::utc( $now - self::ASK_S ) ) as $a ) {
			self::gone( $a, 'no_answer' );
		}
	}

	/** One question as its person sees it: { id, kind, thumb, why, when (UTC), line, where, buttons: [ { do, label, trailer? } ] }. */
	private static function ask_shape( array $a ) {
		$uid   = (int) $a['user_id'];
		$taken = ZRP_Mkt::ts( $a['taken_at'] );
		$out   = array(
			'id'    => (int) $a['id'],
			'kind'  => (string) $a['kind'],
			'thumb' => self::thumb( (int) $a['media_id'], $uid ),
			'why'   => implode( ' · ', array_filter( array( __( 'Your photo', 'zorderz' ), ZRP_Mkt::words( $taken ) ) ) ),
			'when'  => $taken ? ZRP_Mkt::utc( $taken ) : '',
			'where' => '',
		);
		if ( 'sign' === $a['kind'] ) {
			$out['where'] = trim( (string) ( ZRP_Mkt::sign( (int) $a['sign_id'] )['where_text'] ?? '' ) );
			/* translators: %s: where the sign stands, for example "Example Pkwy & Model Rd" */
			$out['line']    = '' !== $out['where'] ? sprintf( __( 'Is this photo of your sign at %s?', 'zorderz' ), $out['where'] ) : __( 'Is this photo of your sign?', 'zorderz' );
			$out['buttons'] = array( array( 'do' => 'use', 'label' => __( 'Use this photo', 'zorderz' ) ), array( 'do' => 'no', 'label' => __( 'No', 'zorderz' ) ) );
			return $out;
		}
		$all            = ZRP_Mkt::trailers( false );
		$out['line']    = __( 'Which trailer is in your photo?', 'zorderz' );
		$out['buttons'] = array_map( function ( $k ) use ( $all ) { return array( 'do' => 'trailer', 'trailer' => $k, 'label' => (string) $all[ $k ]['name'] ); }, self::tow_keys( $uid, self::offered( $a ) ) );
		$out['buttons'][] = array( 'do' => 'no', 'label' => __( 'Not ours', 'zorderz' ) );
		return $out;
	}

	/**
	 * This person's open questions, the newest first, one at a time about the same sign or the same choice of trailers (the
	 * next photo's follows its answer). One past its week, whose photo can no longer be used, or whose sign or booking
	 * changed since, goes as the list is read.
	 */
	public static function asks_for( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! self::asks_ready() || ! ZRP_Mkt::may_log( $uid ) ) {
			return array();
		}
		if ( ! self::holds( $uid ) && self::lock( $uid, 0 ) && self::holds( $uid ) ) {
			self::let_go( $uid, 0 );   // under the person's own lock no answer of theirs is running: what is held was left behind
			self::unlock( $uid );
		} else {
			self::let_go( $uid );
		}
		$out = array();
		foreach ( self::rows( "SELECT * FROM {ask} WHERE user_id = %d AND state = 'open' ORDER BY id DESC LIMIT 50", $uid ) as $a ) {
			$why = ZRP_Mkt::ts( $a['created_at'] ) + self::ASK_S <= ZRP_Mkt::now() ? 'no_answer' : self::still( $a );
			if ( '' !== $why ) {
				if ( 'error' !== $why ) {
					self::gone( $a, $why );
				}
				continue;
			}
			$about = 'sign' === $a['kind'] ? 's' . (int) $a['sign_id'] : 't' . $a['trailers'];
			if ( count( $out ) < self::ASK_MAX && ! isset( $out[ $about ] ) ) {
				$out[ $about ] = self::ask_shape( $a );
			}
		}
		return array_values( $out );
	}

	/** The same questions as steps of My next, for today: Answer opens this app at the question. */
	public static function my_next_asks( $uid ) {
		return array_map( function ( $a ) {
			$what = 'sign' === $a['kind'] ? __( 'Yard sign', 'zorderz' ) : __( 'Trailer', 'zorderz' );
			$row  = array(
				'key'     => 'ask:' . $a['id'],
				'step'    => 'see_ask',
				'kind'    => 'marketing',
				'label'   => ZRP_Mkt::cap( $a['line'], 200 ),
				'why'     => ZRP_Mkt::cap( $a['why'], 200 ),
				'when'    => $a['when'],
				'due_by'  => ZRP_Mkt::local( ZRP_Mkt::now(), 'Y-m-d' ),
				'overdue' => false,
				'project' => array( 'id' => '', 'code' => __( 'Your photo', 'zorderz' ), 'customer' => ZRP_Mkt::cap( implode( ' · ', array_filter( array( $what, $a['where'] ) ) ), 120 ), 'city' => '' ),
				'cut_by'  => '',
				'start'   => array( 'app' => ZRP_Mkt::APP, 'options' => array( 'log' => 'ask', 'see' => $a['id'] ), 'label' => __( 'Answer', 'zorderz' ) ),
				'top'     => true,
			);
			return '' !== $a['thumb'] ? $row + array( 'thumb' => $a['thumb'] ) : $row;
		}, self::asks_for( $uid ) );
	}

	/* ------------------------------------------------------------------ the person's answer */

	/**
	 * POST mkt/ask/<id> { do: use | trailer | no | undo, trailer? }. Only the person who was asked. The question is claimed
	 * before anything is done with it, so a second tap, on another screen or after a slow answer, does nothing.
	 */
	public static function rest_ask( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$id  = (int) $req->get_param( 'id' );
		$a   = self::one_ask( $id, $uid );
		if ( ! $a ) {
			return self::err( 'not_found', __( 'That question is not there.', 'zorderz' ), 404 );
		}
		$do = sanitize_key( (string) $req->get_param( 'do' ) );
		if ( ! in_array( $do, array( 'use', 'trailer', 'no', 'undo' ), true ) || ( 'use' === $do && 'sign' !== $a['kind'] ) || ( 'trailer' === $do && 'trailer' !== $a['kind'] ) ) {
			return self::err( 'do', __( 'Which answer?', 'zorderz' ), 400 );
		}
		if ( 'undo' !== $do && ! in_array( $a['state'], array( 'open', 'busy' ), true ) ) {
			return self::not_open( $a );
		}
		if ( ! self::lock( $uid, 10 ) ) {
			return self::err( 'busy', __( 'Your photos are being read this moment. Try again.', 'zorderz' ) );
		}
		try {
			$r = 'undo' === $do ? self::undo_answer( $a, $uid ) : self::answer( $a, $uid, $do, sanitize_key( (string) $req->get_param( 'trailer' ) ) );
		} finally {
			self::unlock( $uid );
		}
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$now = self::one_ask( $id, $uid );
		return rest_ensure_response( array( 'ok' => true, 'line' => (string) $r, 'undo' => (bool) ( $now && self::undoable( $now ) ), 'asks' => self::asks_for( $uid ) ) );
	}

	private static function one_ask( $id, $uid ) {
		return self::asks_ready() ? ( self::rows( 'SELECT * FROM {ask} WHERE id = %d AND user_id = %d', (int) $id, (int) $uid )[0] ?? null ) : null;
	}

	/** Claim the question, carry the answer out, and open it again when the answer was refused for a reason that passes. */
	private static function answer( array $a, $uid, $do, $key ) {
		if ( ZRP_Mkt::ts( $a['created_at'] ) + self::ASK_S <= ZRP_Mkt::now() ) {
			self::gone( $a, 'no_answer' );
			return self::not_open( array( 'state' => 'gone', 'answer' => 'no_answer' ) );
		}
		if ( self::holds( $uid ) ) {
			self::let_go( $uid, 0 );
		}
		if ( ! self::write( "UPDATE {ask} SET state = 'busy', answered_at = %s WHERE id = %d AND state = 'open'", ZRP_Mkt::utc(), (int) $a['id'] ) ) {
			$now = self::one_ask( $a['id'], $uid ) ?? $a;
			return 'busy' === $now['state'] ? self::err( 'held', __( 'Your last answer to this is still being saved, or it stopped part-way. Look again in a few minutes.', 'zorderz' ) ) : self::not_open( $now );
		}
		try {
			if ( 'no' === $do ) {
				if ( ! self::close( $a, 'no', 'no', 'nothing', 'said_no', array( 'busy' ) ) ) {
					return self::changed();
				}
				return 'sign' === $a['kind'] ? __( 'Left as it is.', 'zorderz' ) : __( 'Noted: not one of ours. Nothing logged.', 'zorderz' );
			}
			return 'use' === $do ? self::answer_sign( $a, $uid ) : self::answer_trailer( $a, $uid, $key );
		} finally {
			self::write( "UPDATE {ask} SET state = 'open', answered_at = NULL WHERE id = %d AND state = 'busy'", (int) $a['id'] );
		}
	}

	/** A question that is no longer open says what became of it; only one its person answered is "answered". */
	private static function not_open( array $a ) {
		if ( in_array( (string) $a['state'], array( 'used', 'no' ), true ) ) {
			return self::err( 'answered', __( 'That question was answered already.', 'zorderz' ) );
		}
		$words = array(
			'no_answer' => __( 'That question has gone: a week passed.', 'zorderz' ),
			'moot'      => __( 'That question has gone: what it asked about changed since.', 'zorderz' ),
			'old'       => __( 'That question has gone: its photo is more than a week old.', 'zorderz' ),
			'used'      => __( 'That question has gone: its photo is the photo of something else now.', 'zorderz' ),
			'no_photo'  => __( 'That question has gone: its photo was deleted.', 'zorderz' ),
			'undone'    => __( 'That question has gone: your answer was undone.', 'zorderz' ),
		);
		return self::err( 'gone', $words[ (string) $a['answer'] ] ?? __( 'That question has gone.', 'zorderz' ), 410 );
	}

	/** The photo cannot be used any more: the question goes, and its person is told why. */
	private static function photo_gone( array $a, $why ) {
		if ( 'error' === $why ) {
			return self::err( 'photo', __( 'Your photo could not be read just now. Try again.', 'zorderz' ), 503 );
		}
		self::gone( $a, $why, array( 'busy' ) );
		$words = array(
			'old'  => __( 'That photo cannot be used now: it is more than a week old.', 'zorderz' ),
			'used' => __( 'That photo cannot be used now: it is the photo of something else already.', 'zorderz' ),
		);
		return self::err( 'photo', $words[ $why ] ?? __( 'That photo cannot be used now.', 'zorderz' ) );
	}

	/** Use this photo: added to their sign as Take the photo adds one. */
	private static function answer_sign( array $a, $uid ) {
		$still = self::sign_still( $a );
		if ( ! $still ) {
			self::gone( $a, 'moot', array( 'busy' ) );
			return self::err( 'moot', __( 'That sign has its photo already, or is not out any more.', 'zorderz' ) );
		}
		$j = self::photo( (int) $a['media_id'], $uid );
		if ( ! is_array( $j ) ) {
			return self::photo_gone( $a, $j );
		}
		list( $s, $p ) = $still;
		$r = ZRP_Mkt::link( (int) $p['id'], 'sign_photo', (int) $s['id'], (int) $a['media_id'], null, $uid );
		if ( is_wp_error( $r ) ) {
			return $r;   // the question stays
		}
		if ( ! is_array( $r ) || empty( $r['linked'] ) ) {
			self::gone( $a, 'used', array( 'busy', 'open' ) );
			return self::err( 'moot', __( 'That sign has its photo already.', 'zorderz' ) );
		}
		self::write( 'UPDATE {ask} SET was = %s WHERE id = %d', wp_json_encode( array_intersect_key( $s, array_flip( self::PHOTO_FIELDS ) ) ), (int) $a['id'] );
		self::close( $a, 'used', 'proved', 'proved', empty( $r['ok'] ) ? 'not_proof' : '', array( 'busy', 'open' ) );
		if ( ! empty( $r['ok'] ) ) {
			return __( 'Added: the sign has its photo.', 'zorderz' );
		}
		/* translators: %s: why the photo does not count */
		return trim( sprintf( __( 'Added, but the photo does not count as proof. %s', 'zorderz' ), (string) $r['why'] ) );
	}

	/** One trailer named: the same rules with that one alone, the log their own. */
	private static function answer_trailer( array $a, $uid, $key ) {
		$all = ZRP_Mkt::trailers( false );
		if ( '' === $key || ! in_array( $key, self::tow_keys( $uid, self::offered( $a ) ), true ) ) {
			return self::err( 'trailer', __( 'Which trailer?', 'zorderz' ), 400 );
		}
		$j = self::photo( (int) $a['media_id'], $uid );
		if ( ! is_array( $j ) ) {
			return self::photo_gone( $a, $j );
		}
		ZRP_Mkt::where_at( $j['lat'], $j['lng'], $uid );   // before the lock, as when the reader asks
		if ( class_exists( 'ZRP_Book' ) && ! ZRP_Book::lock( 'trailers', 10 ) ) {
			return self::err( 'busy', __( 'Someone is booking a trailer this moment. Try again.', 'zorderz' ) );
		}
		$said = '';
		try {
			$out = self::trailer_locked( (int) $a['media_id'], $uid, array( $key ), $j, self::OK, true, $said );
		} finally {
			if ( class_exists( 'ZRP_Book' ) ) {
				ZRP_Book::unlock( 'trailers' );
			}
		}
		$no = 'nothing' === $out['did'];
		if ( $no && ( in_array( $out['why'], array( 'still_out', 'early', 'busy' ), true ) || ( 'changed' === $out['why'] && '' !== $said ) ) ) {
			// a refusal that passes: the question stays, and Drop it off says why in its own words
			/* translators: %s: why the trailer could not be dropped off now, a full sentence */
			return self::err( $out['why'], sprintf( __( '%s Your question stays until then.', 'zorderz' ), '' !== $said ? $said : __( 'It just changed. Look again.', 'zorderz' ) ) );
		}
		$end = array( 'busy', 'open' );   // an answer slower than BUSY_S finds its question open again, and still ends it
		if ( $no && 'no_booking' === $out['why'] ) {
			$still = self::still( $a );
			if ( '' !== $still ) {
				self::gone( $a, $still, $end );
				return self::logged_since( $a, $key, $j ) ? __( 'That was logged already, on its card or by another answer: nothing to do here.', 'zorderz' )
					: __( 'Nothing to log from this photo now: the booking or parking it was about changed since (called off, moved or handed on). If the trailer is there, log it by hand.', 'zorderz' );
			}
		}
		self::close( $a, 'used', $out['did'], $out['did'], $out['why'], $end );
		return $no ? self::trailer_no( $out['why'], $said, (string) $all[ $key ]['name'] ) : self::trailer_yes( $out['did'], (string) $all[ $key ]['name'] );
	}

	private static function trailer_yes( $did, $name ) {
		$words = array(
			/* translators: %s: a trailer's name */
			'dropped_off' => __( 'Dropped off: %s.', 'zorderz' ),
			/* translators: %s: a trailer's name */
			'picked_up'   => __( 'Picked up: %s.', 'zorderz' ),
			/* translators: %s: a trailer's name */
			'moved'       => __( 'Picked up and dropped off: %s.', 'zorderz' ),
		);
		return sprintf( $words[ $did ], $name );
	}

	private static function trailer_no( $why, $said, $name ) {
		if ( '' !== $said ) {
			return $said;
		}
		$words = array(
			/* translators: %s: a trailer's name */
			'still_there' => __( '%s is still where it was left: nothing to log.', 'zorderz' ),
			/* translators: %s: a trailer's name */
			'no_booking'  => __( 'Nothing to log for %s from this photo: no booking of yours here, and no parking of yours from before it to pick up.', 'zorderz' ),
			/* translators: %s: a trailer's name */
			'accuracy'    => __( 'The photo\'s place is too rough to say that %s moved. Log it by hand.', 'zorderz' ),
			/* translators: %s: a trailer's name */
			'changed'     => __( '%s is being picked up already: finish it on its card.', 'zorderz' ),
		);
		/* translators: %s: a trailer's name */
		return sprintf( $words[ $why ] ?? __( 'Nothing logged for %s.', 'zorderz' ), $name );
	}

	/* ------------------------------------------------------------------ an answer undone */

	/** May this answer be undone? It logged something, lately enough. */
	private static function undoable( array $a ) {
		return 'used' === (string) $a['state'] && in_array( (string) $a['answer'], self::UNDO, true ) && ZRP_Mkt::ts( $a['answered_at'] ) >= ZRP_Mkt::now() - ZRP_Mkt::UNDO_S;
	}

	/** What the answer logged, taken back. The question does not come back: its person was asked once. */
	private static function undo_answer( array $a, $uid ) {
		if ( ! self::undoable( $a ) ) {
			return self::err( 'too_late', __( 'That can no longer be undone here.', 'zorderz' ) );
		}
		$r = 'proved' === $a['answer'] ? self::unprove( $a ) : self::unlog( $a, $uid );
		if ( ! is_wp_error( $r ) ) {
			self::write( "UPDATE {ask} SET state = 'gone', answer = 'undone' WHERE id = %d AND state = 'used'", (int) $a['id'] );
		}
		return $r;
	}

	/** The photo off the sign again, and the sign as it was before it: still theirs, still waiting for a photo that counts. */
	private static function unprove( array $a ) {
		global $wpdb;
		$was = json_decode( (string) $a['was'], true );
		$s   = ZRP_Mkt::sign( (int) $a['sign_id'] );
		$p   = $s ? ZRP_Mkt::get( (int) $s['placement_id'] ) : null;
		if ( ! is_array( $was ) || ! $p || 'undone' === $p['state'] || ! ZRP_Mkt::acts( $p, (int) $a['user_id'] ) ) {
			return self::changed();
		}
		$row = array_intersect_key( $was, array_flip( self::PHOTO_FIELDS ) );
		if ( 'person' === (string) $s['home_by'] ) {
			$row = array_diff_key( $row, array( 'at_home' => 1, 'home_by' => 1, 'home_project' => 1, 'due_at' => 1 ) );   // what they said of a home stands
		}
		$row += array( 'media_id' => null, 'proof_ok' => 0, 'proof_why' => '', 'updated_at' => ZRP_Mkt::utc() );
		if ( ! $wpdb->update( ZRP_Mkt::t_sign(), $row, array( 'id' => (int) $s['id'], 'media_id' => (int) $a['media_id'], 'state' => 'out' ) ) ) {
			return self::changed();
		}
		ZRP_Mkt::settle( (int) $p['id'] );
		do_action( 'zdz_see_taken_back', (int) $a['media_id'] );
		return __( 'Undone: the photo is off the sign.', 'zorderz' );
	}

	/** The drop-off, the pick-up, or both, that this answer's photo logged. */
	private static function unlog( array $a, $uid ) {
		$done = array();
		foreach ( array( 'start' => 'out', 'end' => 'back' ) as $half => $state ) {   // the drop-off first: until then the trailer is out elsewhere
			$p = self::rows( "SELECT * FROM {place} WHERE kind = 'trailer' AND {$half}_media = %d AND state = %s AND user_id = %d LIMIT 1", (int) $a['media_id'], $state, (int) $uid )[0] ?? null;
			$r = $p ? self::take_back( $p, $half, $uid, self::OK ) : null;
			if ( is_wp_error( $r ) ) {
				return $done ? implode( ' ', array( $done[0], $r->get_error_message() ) ) : $r;
			}
			if ( $r ) {
				$done[] = $r;
			}
		}
		return $done ? implode( ' ', $done ) : self::changed();
	}

	/* ------------------------------------------------------------------ what the cards say */

	/**
	 * A small copy of a photo for this viewer, from the site's own photo server, or '' when they may not see it: a private
	 * photo is its taker's, the admin tier's and whoever it was shared with. Never the file's own address.
	 */
	public static function thumb( $mid, $viewer ) {
		if ( (int) $mid <= 0 || (int) $viewer <= 0 || ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'secure_url' ) ) {
			return '';
		}
		$m = ZDZ_User_Media::get_by_id( (int) $mid );
		if ( ! is_array( $m ) ) {
			return '';
		}
		if ( 'private' === (string) ( $m['privacy'] ?? 'private' ) && ! ( method_exists( 'ZDZ_User_Media', 'viewer_can_view' ) && ZDZ_User_Media::viewer_can_view( (int) $viewer, $m ) ) ) {
			return '';
		}
		$url = (string) ZDZ_User_Media::secure_url( $m, 'thumb' );
		return false !== strpos( $url, 'zdz_media=' ) ? $url : '';
	}

	/** The photo a card shows: a trailer's start; of a drop, the photo of its first sign due, else of its first sign. Only one that counts. */
	public static function card_media( array $p, $signs = null ) {
		if ( 'trailer' === (string) $p['kind'] ) {
			return ! empty( $p['start_ok'] ) ? (int) $p['start_media'] : 0;
		}
		$best = 0;
		$due  = 0;
		foreach ( is_array( $signs ) ? $signs : ZRP_Mkt::signs_of( (int) $p['id'] ) as $s ) {
			if ( empty( $s['proof_ok'] ) || (int) $s['media_id'] <= 0 ) {
				continue;
			}
			$t = 'out' === $s['state'] ? ZRP_Mkt::ts( $s['due_at'] ) : 0;
			if ( ! $best || ( $t && ( ! $due || $t < $due ) ) ) {
				$best = (int) $s['media_id'];
				$due  = $t ?: $due;
			}
		}
		return $best;
	}

	/**
	 * What a card says of a log made from a photo and not confirmed yet: { what: signs | start | end, n, sign (the one sign,
	 * when it is one), line }. Null when nothing waits. It is "your photo" only to the person who took it.
	 */
	public static function pending( array $p, $signs = null, $viewer = 0 ) {
		$own = (int) $viewer <= 0 || (int) $viewer === (int) $p['user_id'];
		if ( 'trailer' === (string) $p['kind'] ) {
			if ( self::ASK === (int) ( $p['see_end'] ?? 0 ) && 'back' === $p['state'] ) {
				return array( 'what' => 'end', 'n' => 1, 'sign' => 0, 'line' => $own ? __( 'Picked up from your photo, not confirmed yet.', 'zorderz' ) : __( 'Picked up from a photo, not confirmed yet.', 'zorderz' ) );
			}
			if ( self::ASK === (int) ( $p['see_start'] ?? 0 ) && 'out' === $p['state'] && empty( $p['end_logged_at'] ) ) {
				return array( 'what' => 'start', 'n' => 1, 'sign' => 0, 'line' => $own ? __( 'Dropped off from your photo, not confirmed yet.', 'zorderz' ) : __( 'Dropped off from a photo, not confirmed yet.', 'zorderz' ) );
			}
			return null;
		}
		$ask = array_values( array_filter( is_array( $signs ) ? $signs : ZRP_Mkt::signs_of( (int) $p['id'] ), function ( $s ) { return self::ASK === (int) ( $s['see'] ?? 0 ) && 'out' === $s['state']; } ) );
		$n   = count( $ask );
		if ( ! $n ) {
			return null;
		}
		if ( 1 === $n ) {
			$line = $own ? __( 'Logged from your photo, not confirmed yet.', 'zorderz' ) : __( 'Logged from a photo, not confirmed yet.', 'zorderz' );
		} else {
			/* translators: %d: how many signs */
			$line = sprintf( $own ? _n( '%d sign logged from your photos, not confirmed yet.', '%d signs logged from your photos, not confirmed yet.', $n, 'zorderz' ) : _n( '%d sign logged from photos, not confirmed yet.', '%d signs logged from photos, not confirmed yet.', $n, 'zorderz' ), $n );
		}
		return array( 'what' => 'signs', 'n' => $n, 'sign' => 1 === $n ? (int) $ask[0]['id'] : 0, 'line' => $line );
	}

	/* ------------------------------------------------------------------ Confirm, Not a sign, It wasn't */

	/** POST mkt/<id>/seen { do: confirm | not, sign?, what?: start | end }, for whoever placed it and the admin tier. */
	public static function rest_seen( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$p   = ZRP_Mkt::get( (int) $req->get_param( 'id' ) );
		if ( ! $p || ! ZRP_Mkt::sees( $p, $uid ) ) {
			return self::err( 'not_found', __( 'That log is not there.', 'zorderz' ), 404 );
		}
		if ( ! ZRP_Mkt::acts( $p, $uid ) ) {
			return self::err( 'not_yours', __( 'Only the person who placed it (or an owner) can do that.', 'zorderz' ), 403 );
		}
		$do = sanitize_key( (string) $req->get_param( 'do' ) );
		if ( 'confirm' === $do ) {
			$r = self::confirm( $p, (int) $req->get_param( 'sign' ) );
		} elseif ( 'not' === $do && 'signs' === $p['kind'] ) {
			$r = self::not_a_sign( $p, (int) $req->get_param( 'sign' ) );
		} elseif ( 'not' === $do ) {
			$what = sanitize_key( (string) $req->get_param( 'what' ) ) ?: (string) ( self::pending( $p )['what'] ?? '' );
			$r    = in_array( $what, array( 'start', 'end' ), true ) ? self::take_back( $p, $what, $uid, self::ASK ) : self::nothing_waits();
		} else {
			$r = self::err( 'do', __( 'Confirm it, or say it wasn\'t?', 'zorderz' ), 400 );
		}
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$q = ZRP_Mkt::get( (int) $p['id'] );
		return rest_ensure_response( array( 'ok' => true, 'id' => (int) $p['id'], 'line' => $r, 'item' => $q && ZRP_Mkt::sees( $q, $uid ) ? ZRP_Mkt::shape( $q, $uid, true ) : null ) );
	}

	private static function nothing_waits() { return self::err( 'not_pending', __( 'Nothing there waits to be confirmed.', 'zorderz' ) ); }

	/** Confirm: one sign, or everything of this log that waits. */
	private static function confirm( array $p, $sid ) {
		$now = ZRP_Mkt::utc();
		if ( 'trailer' === $p['kind'] ) {
			$n = self::write( 'UPDATE {place} SET see_start = CASE WHEN see_start = %d THEN %d ELSE see_start END, see_end = CASE WHEN see_end = %d THEN %d ELSE see_end END, updated_at = %s WHERE id = %d AND ( see_start = %d OR see_end = %d )', self::ASK, self::OK, self::ASK, self::OK, $now, (int) $p['id'], self::ASK, self::ASK );
		} elseif ( $sid > 0 ) {
			$n = self::write( 'UPDATE {sign} SET see = %d, updated_at = %s WHERE placement_id = %d AND see = %d AND id = %d', self::OK, $now, (int) $p['id'], self::ASK, $sid );
		} else {
			$n = self::write( 'UPDATE {sign} SET see = %d, updated_at = %s WHERE placement_id = %d AND see = %d', self::OK, $now, (int) $p['id'], self::ASK );
		}
		return $n ? __( 'Confirmed.', 'zorderz' ) : self::nothing_waits();
	}

	/**
	 * Not a sign: taken off, its photo free again and kept in mind, so photos of the same thing within a few hours log
	 * nothing. At a booked pin, the pin waits for its sign again. A drop left with nothing goes too. The photo's privacy is
	 * left as it is: one taken at a customer's home stays its taker's own, whatever it showed.
	 */
	private static function not_a_sign( array $p, $sid ) {
		$s = ZRP_Mkt::sign( $sid > 0 ? $sid : (int) ( self::pending( $p )['sign'] ?? 0 ) );
		if ( ! $s || (int) $s['placement_id'] !== (int) $p['id'] || self::ASK !== (int) $s['see'] || 'out' !== $s['state'] ) {
			return self::err( 'not_pending', __( 'That sign is not one waiting to be confirmed.', 'zorderz' ) );
		}
		$mid  = (int) $s['media_id'];
		$pin  = is_numeric( $s['plan_lat'] );
		$home = 'home' === (string) $s['plan_kind'] ? '' : ", at_home = 0, home_by = 'auto', home_project = ''";   // a booked home stays one
		$set  = $pin ? "state = 'planned', proof_ok = 0, proof_why = '', lat = NULL, lng = NULL, acc_m = NULL, where_text = '', jur = '', city = '', placed_at = NULL, due_at = NULL{$home}" : "state = 'undone', at_home = 0, home_project = ''";
		if ( ! self::write( "UPDATE {sign} SET {$set}, see = 0, see_media = media_id, media_id = NULL, updated_at = %s WHERE id = %d AND see = %d AND state = 'out' AND media_id = %d", ZRP_Mkt::utc(), (int) $s['id'], self::ASK, $mid ) ) {
			return self::changed();
		}
		ZRP_Mkt::settle( (int) $p['id'] );
		self::drop_empty( (int) $p['id'] );
		do_action( 'zdz_see_taken_back', $mid );
		return $pin ? __( 'Taken off: that pin still waits for its sign.', 'zorderz' ) : __( 'Taken off: not a sign of ours.', 'zorderz' );
	}

	/**
	 * It wasn't: a pick-up ($half end: the trailer is out again) or a drop-off ($half start: booked again) that a photo made,
	 * taken back while it is as the photo left it. $mark: ASK for one not confirmed, OK for one the person's answer made.
	 */
	private static function take_back( array $p, $half, $uid, $mark ) {
		$end = 'end' === $half;
		if ( 'trailer' !== $p['kind'] || $mark !== (int) $p[ $end ? 'see_end' : 'see_start' ] || ( $end ? 'back' !== $p['state'] : ( 'out' !== $p['state'] || empty( $p['booked_at'] ) || ! empty( $p['end_logged_at'] ) || ! class_exists( 'ZRP_Book' ) ) ) ) {
			return self::nothing_waits();
		}
		if ( class_exists( 'ZRP_Book' ) && ! ZRP_Book::lock( 'trailers' ) ) {
			return self::err( 'busy', __( 'Someone is booking a trailer this moment. Try again.', 'zorderz' ) );
		}
		try {
			$r = $end ? self::undo_end( $p, $mark ) : self::undo_start( $p, $uid, $mark );
		} finally {
			if ( class_exists( 'ZRP_Book' ) ) {
				ZRP_Book::unlock( 'trailers' );
			}
		}
		if ( ! is_wp_error( $r ) ) {
			do_action( 'zdz_see_taken_back', (int) $p[ $end ? 'end_media' : 'start_media' ], $half );
		}
		return $r;
	}

	private static function undo_end( array $p, $mark ) {
		$away = class_exists( 'ZRP_Book' ) ? (bool) ZRP_Book::out_elsewhere( array_merge( $p, array( 'state' => 'out', 'end_logged_at' => null ) ) )
			: (bool) self::rows( "SELECT id FROM {place} WHERE kind = 'trailer' AND trailer = %s AND state = 'out' AND end_logged_at IS NULL AND id <> %d LIMIT 1", $p['trailer'], (int) $p['id'] );
		if ( $away ) {
			return self::err( 'moved', __( 'That trailer is logged out somewhere else since. Undo that first.', 'zorderz' ) );
		}
		$n = self::write( "UPDATE {place} SET state = 'out', end_logged_at = NULL, end_by = NULL, end_media = NULL, end_ok = 0, end_why = '', end_at = NULL, moved_m = NULL, see_end = 0, updated_at = %s WHERE id = %d AND state = 'back' AND see_end = %d AND end_media = %d", ZRP_Mkt::utc(), (int) $p['id'], $mark, (int) $p['end_media'] );
		return $n ? __( 'Put back: the trailer is still out.', 'zorderz' ) : self::changed();
	}

	private static function undo_start( array $p, $uid, $mark ) {
		$c = ZRP_Book::clash( (string) $p['trailer'], ZRP_Mkt::ts( $p['plan_at'] ), ZRP_Mkt::ts( $p['plan_due'] ), (int) $p['id'] );
		if ( $c ) {
			/* translators: %s: who has the trailer, and when */
			return self::err( 'booked', sprintf( __( '%s So it stays dropped off.', 'zorderz' ), ZRP_Book::clash_words( $c, (string) $p['trailer'], $uid ) ) );
		}
		$n = self::write( 'UPDATE {place} SET ' . self::BOOKED . " WHERE id = %d AND state = 'out' AND end_logged_at IS NULL AND see_start = %d AND COALESCE( start_media, 0 ) = %d", $p['booked_at'], ZRP_Mkt::utc(), (int) $p['id'], $mark, (int) $p['start_media'] );
		return $n ? __( 'Put back to booked.', 'zorderz' ) : self::changed();
	}

	/* ------------------------------------------------------------------ "Look through my photos from this week" */

	/** May this person ask for their own photos of the week to be read? While a use is On, and the reader reads their photos at all. */
	public static function mine_ok( $uid ) {
		$uid = (int) $uid;
		return ZRP_Mkt::may_log( $uid ) && ! ZRP_Mkt::$pv && class_exists( 'ZML_See' ) && method_exists( 'ZML_See', 'catch_up' ) && ZML_See::acting()
			&& ! ( method_exists( 'ZML_See', 'excluded' ) && ZML_See::excluded( $uid ) );
	}

	/** POST mkt/see-mine: the photos of the person who presses it, whatever the request says, and nobody else's. */
	public static function rest_see_mine( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$r   = self::mine_ok( $uid ) ? ZML_See::catch_up( $uid ) : 'off';
		if ( 'wait' === $r ) {
			return self::err( 'wait', __( 'Asked a moment ago. Give it a few minutes.', 'zorderz' ), 429 );
		}
		if ( ! is_array( $r ) ) {
			return self::err( 'off', __( 'The photo reader is not logging photos right now.', 'zorderz' ) );
		}
		$n = (int) ( $r['queued'] ?? 0 ) + (int) ( $r['again'] ?? 0 );
		if ( $n > 0 ) {
			$runs = (int) ceil( ( $n + max( 0, (int) ( $r['ahead'] ?? 0 ) ) ) / max( 1, (int) ZML_See::PER_RUN ) );
			$line = sprintf(
				/* translators: 1: how many photos, 2: minutes */
				_n( '%1$d of your photos from this week will be looked at within about %2$d minutes. A yard sign or trailer of ours then shows here to confirm.', '%1$d of your photos from this week will be looked at within about %2$d minutes. A yard sign or trailer of ours then shows here to confirm.', $n, 'zorderz' ),
				$n,
				( $runs + 1 ) * max( 1, (int) round( ZML_See::EVERY_S / 60 ) )
			);
		} else {
			$line = (int) ( $r['done'] ?? 0 ) > 0 ? __( 'Your photos from this week have been looked at already.', 'zorderz' ) : __( 'No photos of yours from this week to look at.', 'zorderz' );
		}
		return rest_ensure_response( array( 'ok' => true, 'queued' => $n, 'line' => $line ) );
	}
}
