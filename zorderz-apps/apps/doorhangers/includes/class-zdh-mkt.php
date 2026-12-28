<?php
/**
 * ZDH_Mkt -- Doorhangers' answers to the Marketing side of Projects, and to photos and notes taken on a walk.
 *
 * The routes stay in Doorhangers; other apps ask through three filters, and each answer is shaped here for the person
 * it is for. With no Doorhangers there are simply no hanger cards.
 *
 *   apply_filters( 'zdz_marketing_items', array $items, int $viewer, array $opts )
 *       The routes as cards. $opts: `days` (how far back a finished one is answered, 1-400, default 60), `mine` (only
 *       the viewer's own, for an administrator too).
 *   apply_filters( 'zdz_marketing_where', null, int $viewer, 'hangers:<id>' )
 *       Where and when a route was walked: its label and one SPAN per walk { name, box, from, to }. The box is the
 *       walk's houses' [south, west, north, east], widened by AREA_PAD_M; the times are the site's. Null for a key that
 *       is not a route this person may see, so another app may answer its own.
 *   apply_filters( 'zdz_marketing_here', array $found, array $point, string $now_site )
 *       The walks being walked right now whose area holds the point: { key, kind, m: 0, area: true } and nothing else.
 *       Anyone's: a note saved on a walk is filed with that walk.
 *
 * WHO. The admin tier: every route. Anyone else who holds Doorhangers: the routes assigned to them or walked by them.
 * The shared device, someone without the app and a Privacy View account: nothing.
 *
 * WHAT. Counts, the route's own name, its streets, the town, dates and the walker's initials. Never a house, a house
 * number, the walked trace or a person's name. A span's box can be as small as one house, so spans are for a server's
 * photo search, never for a page.
 *
 * WHEN a walk counts as out: from its start to its finish, never longer than MAX_SPAN_H (one left open is not out for
 * days). One that was never started, or logged from a picture of an old map, has no span.
 *
 * Sections of a card, by the site's clock:
 *   coming   planned for a later day, or with no day yet
 *   now      being walked; planned for today; or planned for an earlier day and not walked (overdue)
 *   done     finished in the last DONE_DAYS days
 *   older    finished before that
 *
 * @package Zorderz\Doorhangers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDH_Mkt {

	const APP        = 'doorhangers';
	const KIND       = 'hangers';
	const STATUSES   = array( 'planned', 'in_progress', 'done' );
	const DONE_DAYS  = 60;
	const MAX_ROWS   = 300;
	const AREA_PAD_M = 25;    // a photo taken from the kerb of the edge street still counts
	const MAX_SPAN_H = 12;    // the longest a walk counts as out
	const HERE_ROWS  = 500;   // routes in progress looked at for "here", at most

	/** The clock, for a test (a timestamp on the site's clock); null = now. */
	public static $now = null;

	public static function boot() {
		add_filter( 'zdz_marketing_items', array( __CLASS__, 'filter_items' ), 10, 3 );
		add_filter( 'zdz_marketing_where', array( __CLASS__, 'filter_where' ), 10, 3 );
		add_filter( 'zdz_marketing_here', array( __CLASS__, 'filter_here' ), 10, 3 );
	}

	/* ------------------------------------------------------------------ clock and words */

	/** The site's clock as a timestamp whose gmdate() is the site's local time (the routes' own times are the site's). */
	public static function now() {
		return null !== self::$now ? (int) self::$now : (int) current_time( 'timestamp' );
	}

	/** A site-time 'Y-m-d H:i[:s]' as the timestamp now() uses, or 0. */
	private static function ts_of( $s ) {
		$s = (string) $s;
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $s ) || 0 === strpos( $s, '0000' ) ) {
			return 0;
		}
		return (int) strtotime( $s . ' UTC' );
	}

	private static function site_time( $t ) {
		return gmdate( 'Y-m-d H:i:s', (int) $t );
	}

	/** The day (Y-m-d) of a date or a datetime, or ''. */
	private static function ymd( $d ) {
		$d = (string) $d;
		return ( preg_match( '/^\d{4}-\d{2}-\d{2}/', $d ) && 0 !== strpos( $d, '0000' ) ) ? substr( $d, 0, 10 ) : '';
	}

	/** A day in words, in the business's own way of writing one ("Tue, Apr 21" or "Tue 21 Apr"); '' for none. */
	public static function day_words( $d ) {
		$d = self::ymd( $d );
		$t = '' === $d ? false : strtotime( $d . ' 12:00:00 UTC' );
		if ( ! $t ) {
			return '';
		}
		$f = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? (string) ZDZ_Business_Profile::date_text( 'D, M j' ) : 'D, M j';
		return function_exists( 'date_i18n' ) ? (string) date_i18n( $f, $t ) : gmdate( $f, $t );
	}

	private static function num( $n ) {
		return function_exists( 'number_format_i18n' ) ? (string) number_format_i18n( (int) $n ) : (string) (int) $n;
	}

	/** The person's initials as every other card shows them, or ''. */
	public static function initials( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return '';
		}
		if ( class_exists( 'ZDZ_Person_Color' ) && method_exists( 'ZDZ_Person_Color', 'for_user' ) ) {
			$c = ZDZ_Person_Color::for_user( $uid );
			if ( is_array( $c ) && ! empty( $c['initials'] ) ) {
				return (string) $c['initials'];
			}
		}
		$u = get_userdata( $uid );
		$w = $u ? array_slice( preg_split( '/\s+/', trim( (string) $u->display_name ) ), 0, 2 ) : array();
		return strtoupper( implode( '', array_map( function ( $x ) { return mb_substr( (string) $x, 0, 1 ); }, $w ) ) );
	}

	/** What a route is called: its name, else its streets. */
	private static function name_of( array $r ) {
		$name = trim( (string) $r['name'] );
		return '' !== $name ? $name : trim( (string) $r['streets_summary'] );
	}

	/* ------------------------------------------------------------------ who */

	/** A Privacy View account gets no marketing answer. A check that fails counts as one. */
	public static function privacy_view( $uid ) {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false;
		}
		try {
			return (bool) ZDZ_Privacy_View::is_on( (int) $uid );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** 'all' (the admin tier), 'own' (anyone else who holds the app) or '' (nothing). */
	public static function reach( $viewer ) {
		$viewer = (int) $viewer;
		if ( $viewer <= 0 || zdh_is_kiosk( $viewer ) || self::privacy_view( $viewer ) ) {
			return '';
		}
		if ( zdh_user_is_admin( $viewer ) ) {
			return 'all';
		}
		return zdh_user_can_use( $viewer ) ? 'own' : '';
	}

	private static function is_own( array $r, $viewer ) {
		return (int) $r['assigned_uid'] === (int) $viewer || (int) $r['delivered_by_uid'] === (int) $viewer;
	}

	/** May this person see this route? The same rule for a card, for where and when, and for a note. */
	public static function may_see( array $r, $viewer ) {
		if ( ! in_array( (string) $r['status'], self::STATUSES, true ) ) {
			return false;
		}
		$reach = self::reach( $viewer );
		return 'all' === $reach || ( 'own' === $reach && self::is_own( $r, $viewer ) );
	}

	/* ------------------------------------------------------------------ the cards */

	/** zdz_marketing_items: this app's cards added to $items; what another app gave is never touched. */
	public static function filter_items( $items, $viewer = 0, $opts = array() ) {
		$items = is_array( $items ) ? $items : array();
		$reach = self::reach( $viewer );
		if ( '' === $reach ) {
			return $items;
		}
		$opts = is_array( $opts ) ? $opts : array();
		$days = isset( $opts['days'] ) ? max( 1, min( 400, (int) $opts['days'] ) ) : self::DONE_DAYS;
		foreach ( self::rows_for( (int) $viewer, $days, 'own' === $reach || ! empty( $opts['mine'] ) ) as $r ) {
			$it = self::shape( $r, (int) $viewer );
			if ( $it ) {
				$items[] = $it;
			}
		}
		return $items;
	}

	/** Every route planned or being walked, and those finished in the last $days; $own: only the viewer's. */
	public static function rows_for( $viewer, $days, $own ) {
		global $wpdb;
		$sql  = 'SELECT id, name, streets_summary, city, address_count, quantity, status, assigned_uid, delivered_by_uid, drop_date, due_by, finished_at, created_at, service, hanger_type FROM ' . ZDH_DB::t_drops()
			. " WHERE ( status IN ('planned','in_progress') OR ( status = 'done' AND COALESCE( finished_at, drop_date, created_at ) >= %s ) )"
			. ( $own ? ' AND ( assigned_uid = %d OR delivered_by_uid = %d )' : '' ) . ' ORDER BY id DESC LIMIT %d';
		$args = array_merge( array( self::site_time( self::now() - max( 1, (int) $days ) * DAY_IN_SECONDS ) ), $own ? array( (int) $viewer, (int) $viewer ) : array(), array( self::MAX_ROWS ) );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is fixed text and ZDH_DB::t_drops() ($wpdb->prefix and a fixed name); every value is a placeholder
		$rows = is_array( $rows ) ? $rows : array();
		// the houses ticked so far, for a walk under way and for a finished one with no quantity: one question for all
		$need = array();
		foreach ( $rows as $r ) {
			if ( 'in_progress' === $r['status'] || ( 'done' === $r['status'] && null === $r['quantity'] ) ) {
				$need[] = (int) $r['id'];
			}
		}
		$hung = array();
		if ( $need ) {
			$marks = implode( ',', array_fill( 0, count( $need ), '%d' ) );
			$got   = $wpdb->get_results( $wpdb->prepare( 'SELECT drop_id, SUM( CASE WHEN delivered = 1 THEN 1 ELSE 0 END ) AS n FROM ' . ZDH_DB::t_addr() . " WHERE drop_id IN ($marks) GROUP BY drop_id", $need ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from ZDH_DB::t_addr(); $marks is only "%d" placeholders, one for each id
			foreach ( (array) $got as $g ) {
				$hung[ (int) $g['drop_id'] ] = (int) $g['n'];
			}
		}
		foreach ( $rows as $i => $r ) {
			$rows[ $i ]['hung'] = $hung[ (int) $r['id'] ] ?? null;
		}
		return $rows;
	}

	/** One route as a card, or null. */
	public static function shape( array $r, $viewer ) {
		$status = (string) $r['status'];
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return null;
		}
		$id    = (int) $r['id'];
		$walks = (int) $r['delivered_by_uid'] ? (int) $r['delivered_by_uid'] : (int) $r['assigned_uid'];
		$own   = self::is_own( $r, $viewer );
		$today = gmdate( 'Y-m-d', self::now() );
		$due   = self::ymd( $r['due_by'] );
		$day   = self::ymd( $r['drop_date'] );
		$day   = '' !== $day ? $day : $due;   // the day it is planned for, else the day it is due by
		$total = max( 0, (int) $r['address_count'] );
		$it    = array(
			'id'           => $id,
			'key'          => self::KIND . ':' . $id,
			'kind'         => self::KIND,
			'app'          => self::APP,
			'title'        => __( 'Door hangers', 'zorderz' ),
			'where'        => mb_substr( self::name_of( $r ), 0, 150 ),
			'streets'      => mb_substr( (string) $r['streets_summary'], 0, 255 ),
			'city'         => (string) $r['city'],
			'who'          => self::initials( $walks ),
			'mine'         => $own,
			'placed'       => self::day_words( $day ),
			'placed_at'    => $day,
			'due'          => self::day_words( $due ),
			'due_at'       => $due,
			'back'         => '',
			'back_at'      => '',
			'promoting'    => (string) ( $r['service'] ? $r['service'] : $r['hanger_type'] ),
			'status'       => 'planned',
			'section'      => 'coming',
			'overdue'      => false,
			'incomplete'   => false,
			'missing_what' => '',
			'line'         => '',
			'photos'       => 0,
			'count'        => array( 'total' => $total, 'hung' => null ),
			'pin'          => null,
			'open'         => array( 'app' => self::APP, 'options' => array( 'drop_id' => $id ) ),
			'next'         => null,
		);
		/* translators: %s: how many door hangers were hung */
		$n_hung = function ( $n ) { return sprintf( __( '%s hung', 'zorderz' ), self::num( $n ) ); };

		if ( 'done' === $status ) {
			$fin = self::ymd( $r['finished_at'] );
			$fin = '' !== $fin ? $fin : self::ymd( $r['drop_date'] );
			$fin = '' !== $fin ? $fin : self::ymd( $r['created_at'] );
			$n   = null !== $r['quantity'] ? (int) $r['quantity'] : ( null !== $r['hung'] ? (int) $r['hung'] : $total );
			return array_merge( $it, array(
				'status'  => 'done',
				'section' => ( '' !== $fin && $fin < gmdate( 'Y-m-d', self::now() - self::DONE_DAYS * DAY_IN_SECONDS ) ) ? 'older' : 'done',
				'back'    => self::day_words( $fin ),
				'back_at' => $fin,
				'count'   => array( 'total' => $total, 'hung' => $n ),
				'line'    => $n_hung( $n ),
			) );
		}
		if ( 'in_progress' === $status ) {
			$n = null !== $r['hung'] ? (int) $r['hung'] : 0;
			return array_merge( $it, array(
				'status'  => 'walking',
				'section' => 'now',
				'count'   => array( 'total' => $total, 'hung' => $n ),
				/* translators: 1: door hangers hung so far, 2: houses on the route */
				'line'    => $total ? sprintf( __( '%1$s of %2$s hung', 'zorderz' ), self::num( $n ), self::num( $total ) ) : $n_hung( $n ),
				'next'    => $own ? array( 'do' => 'open', 'label' => __( 'Resume in Doorhangers', 'zorderz' ) ) : null,
			) );
		}
		/* translators: %s: how many houses the route has */
		$it['line'] = sprintf( _n( '%s house', '%s houses', $total, 'zorderz' ), self::num( $total ) );
		$it['next'] = $own ? array( 'do' => 'open', 'label' => __( 'Open in Doorhangers', 'zorderz' ) ) : null;
		if ( '' === $day || $day > $today ) {
			return $it;
		}
		$it['section'] = 'now';
		$it['status']  = $day === $today ? 'due' : 'overdue';
		$it['overdue'] = $day !== $today;
		if ( $it['overdue'] ) {
			$it['line'] .= ' · ' . __( 'not walked', 'zorderz' );
		}
		return $it;
	}

	/* ------------------------------------------------------------------ where and when a route was walked */

	private static function drop_row( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, streets_summary, city, status, assigned_uid, delivered_by_uid, started_at, finished_at, walks_json, attachment_ids FROM ' . ZDH_DB::t_drops() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZDH_DB::t_drops() ($wpdb->prefix and a fixed name); the id is a placeholder
		return is_array( $r ) ? $r : null;
	}

	/** The stored walks of a route ([] when it was never split). */
	private static function walk_list( array $r ) {
		$w = ! empty( $r['walks_json'] ) ? json_decode( (string) $r['walks_json'], true ) : null;
		return is_array( $w ) && ! empty( $w['list'] ) && is_array( $w['list'] ) ? array_values( array_filter( $w['list'], 'is_array' ) ) : array();
	}

	/** Each walk's houses by walk number: their box [south, west, north, east], and when the first and last was ticked. */
	private static function walk_areas( $id ) {
		global $wpdb;
		$sql  = 'SELECT walk, MIN(lat) AS s, MAX(lat) AS n, MIN(lng) AS w, MAX(lng) AS e, MIN(CASE WHEN delivered = 1 THEN delivered_at END) AS t0,'
			. ' MAX(CASE WHEN delivered = 1 THEN delivered_at END) AS t1 FROM ' . ZDH_DB::t_addr() . ' WHERE drop_id = %d AND lat IS NOT NULL AND lng IS NOT NULL GROUP BY walk';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is fixed text and ZDH_DB::t_addr() ($wpdb->prefix and a fixed name); the id is a placeholder
		$out  = array();
		foreach ( (array) $rows as $b ) {
			if ( is_numeric( $b['s'] ) && is_numeric( $b['w'] ) ) {
				$out[ max( 1, (int) $b['walk'] ) ] = array(
					'box' => array( (float) $b['s'], (float) $b['w'], (float) $b['n'], (float) $b['e'] ),
					't0'  => self::ts_of( $b['t0'] ),
					't1'  => self::ts_of( $b['t1'] ),
				);
			}
		}
		return $out;
	}

	/** A box widened by $m metres each way, rounded to about a metre. */
	public static function widen( array $b, $m ) {
		$dlat = $m / 111320.0;
		$dlng = $m / ( 111320.0 * max( 0.01, cos( deg2rad( ( $b[0] + $b[2] ) / 2 ) ) ) );
		return array( round( $b[0] - $dlat, 5 ), round( $b[1] - $dlng, 5 ), round( $b[2] + $dlat, 5 ), round( $b[3] + $dlng, 5 ) );
	}

	/** From-to (timestamps) of something started at $a and finished at $b ('' = not yet), MAX_SPAN_H at most; null when it was not out. */
	private static function window( $a, $b ) {
		$from = self::ts_of( $a );
		if ( ! $from ) {
			return null;
		}
		$end = self::ts_of( $b );
		$to  = min( $end ? $end : self::now(), $from + self::MAX_SPAN_H * HOUR_IN_SECONDS );
		return $to < $from ? null : array( $from, $to );   // a finish before its start, or a start still to come: not out
	}

	/** One stored walk's own times, or null when it kept none. */
	private static function walk_window( array $w ) {
		return empty( $w['started_at'] ) ? null : self::window( $w['started_at'], 'done' === ( $w['status'] ?? '' ) ? ( $w['finished_at'] ?? '' ) : '' );
	}

	/**
	 * A walk that was marked done with the whole route has no start of its own, and its finish is when the message reached
	 * the site, which can be hours after the walker stopped. Its own houses say when it was walked: from the first tick to
	 * the last, inside the route's own start and finish. A walk with no house ticked was not walked.
	 */
	private static function ticked_window( array $r, array $w, array $area ) {
		$began = self::ts_of( $r['started_at'] );
		if ( 'done' !== ( $w['status'] ?? '' ) || ! $began || ! $area['t0'] || ! $area['t1'] ) {
			return null;
		}
		$from = max( $began, $area['t0'] );
		$end  = 'done' === $r['status'] ? self::ts_of( $r['finished_at'] ) : 0;
		$to   = min( $end ? min( $area['t1'], $end ) : $area['t1'], $from + self::MAX_SPAN_H * HOUR_IN_SECONDS );
		return $to > $from ? array( $from, $to ) : null;
	}

	/**
	 * The walks of one route that were walked, each { name, box, from, to }. A route split into walks that keep their own
	 * times: one span a walk, over that walk's houses. Otherwise one over every house, from its start to its finish.
	 */
	public static function spans( array $r ) {
		$areas = self::walk_areas( (int) $r['id'] );
		if ( ! $areas ) {
			return array();   // no house with a place: no area to speak of
		}
		$span  = function ( $name, array $box, array $when ) { return array( 'name' => $name, 'box' => ZDH_Mkt::widen( $box, self::AREA_PAD_M ), 'from' => self::site_time( $when[0] ), 'to' => self::site_time( $when[1] ) ); };
		$list  = self::walk_list( $r );
		if ( array_filter( $list, function ( $w ) { return ! empty( $w['started_at'] ); } ) ) {
			$out = array();
			foreach ( $list as $w ) {
				$n = max( 1, (int) ( $w['n'] ?? 1 ) );
				if ( ! isset( $areas[ $n ] ) ) {
					continue;
				}
				$when = empty( $w['started_at'] ) ? self::ticked_window( $r, $w, $areas[ $n ] ) : self::walk_window( $w );
				if ( $when ) {
					/* translators: %d: which walk of a route */
					$out[] = $span( sprintf( __( 'walk %d', 'zorderz' ), $n ), $areas[ $n ]['box'], $when );
				}
			}
			return $out;
		}
		$when = 'planned' === $r['status'] ? null : self::window( $r['started_at'], 'done' === $r['status'] ? $r['finished_at'] : '' );
		if ( ! $when ) {
			return array();
		}
		$boxes = array_column( $areas, 'box' );
		return array( $span( '', array( min( array_column( $boxes, 0 ) ), min( array_column( $boxes, 1 ) ), max( array_column( $boxes, 2 ) ), max( array_column( $boxes, 3 ) ) ), $when ) );
	}

	/** Is a walk of this route being walked at $now, by its times alone (no house is read)? */
	private static function out_now( array $r, $now ) {
		$timed = array_filter( self::walk_list( $r ), function ( $w ) { return ! empty( $w['started_at'] ); } );
		$when  = $timed ? array_map( array( __CLASS__, 'walk_window' ), $timed ) : array( self::window( $r['started_at'], '' ) );
		foreach ( $when as $w ) {
			if ( $w && $now >= $w[0] && $now <= $w[1] ) {
				return true;
			}
		}
		return false;
	}

	/** zdz_marketing_where for 'hangers:<id>'. */
	public static function filter_where( $prev, $viewer = 0, $key = '' ) {
		if ( null !== $prev || ! is_string( $key ) || ! preg_match( '/\A' . self::KIND . ':(\d{1,12})\z/', $key, $m ) ) {
			return $prev;
		}
		$r = self::drop_row( (int) $m[1] );
		if ( ! $r || ! self::may_see( $r, $viewer ) ) {
			return $prev;   // one that is not there and one that is not theirs: no answer, alike
		}
		$name = self::name_of( $r );
		$maps = ! empty( $r['attachment_ids'] ) ? json_decode( (string) $r['attachment_ids'], true ) : array();
		return array(
			'key'      => self::KIND . ':' . (int) $r['id'],
			'kind'     => self::KIND,
			'app'      => self::APP,
			'label'    => mb_substr( __( 'Door hangers', 'zorderz' ) . ( '' !== $name ? ' · ' . $name : '' ), 0, 160 ),
			'mine'     => self::is_own( $r, $viewer ),
			'spans'    => self::spans( $r ),
			'proof'    => array(),
			'never'    => array(),
			// Doorhangers' own pictures are screenshots and scans of route maps, never a photo from the walk
			'never_wp' => array_values( array_filter( array_map( 'intval', is_array( $maps ) ? $maps : array() ) ) ),
		);
	}

	/** zdz_marketing_here: the walks being walked now whose area holds the point. Keys only. */
	public static function filter_here( $found, $point = array(), $now_site = '' ) {
		global $wpdb;
		$found = is_array( $found ) ? $found : array();
		$lat   = is_array( $point ) && is_numeric( $point['lat'] ?? null ) ? (float) $point['lat'] : null;
		$lng   = is_array( $point ) && is_numeric( $point['lng'] ?? null ) ? (float) $point['lng'] : null;
		if ( null === $lat || null === $lng || abs( $lat ) > 90 || abs( $lng ) > 180 || ( 0.0 === $lat && 0.0 === $lng ) ) {
			return $found;
		}
		$asked = self::ts_of( $now_site );
		$was   = self::$now;
		self::$now = $asked ? $asked : self::now();   // for a walk still open, "now" is the moment asked about
		try {
			// every route in progress, however long ago it was begun (its next walk may come weeks later); houses are read only
			// for one whose times say it is out
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, status, started_at, finished_at, walks_json FROM ' . ZDH_DB::t_drops() . " WHERE status = 'in_progress' ORDER BY id DESC LIMIT %d", self::HERE_ROWS ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZDH_DB::t_drops() ($wpdb->prefix and a fixed name); the limit is a placeholder
			foreach ( (array) $rows as $r ) {
				if ( ! self::out_now( $r, self::$now ) ) {
					continue;
				}
				foreach ( self::spans( $r ) as $sp ) {
					$b = $sp['box'];
					if ( self::$now >= self::ts_of( $sp['from'] ) && self::$now <= self::ts_of( $sp['to'] ) && $lat >= $b[0] && $lat <= $b[2] && $lng >= $b[1] && $lng <= $b[3] ) {
						$found[] = array( 'key' => self::KIND . ':' . (int) $r['id'], 'kind' => self::KIND, 'm' => 0, 'area' => true );
						break;
					}
				}
			}
		} finally {
			self::$now = $was;
		}
		return $found;
	}
}
