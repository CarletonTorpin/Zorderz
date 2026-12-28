<?php
/**
 * ZRP_Zones -- areas a person circles on the map with a finger, and what each one tells the app.
 *
 *   A ZONE    a shape drawn with one finger (kept as at most 150 points), a name, and what it says:
 *               focus    Focus here: a search looks inside first; a spot inside ranks above spots outside and says so. It
 *                        may name what to promote there (from What we promote) and a sign goal (keep N signs out inside).
 *               keepout  Keep out: no search ever offers a spot inside. A log inside is said on its card, never refused:
 *                        a log is the record of where the sign is.
 *   WHOSE     the team's   drawn and changed by the admin tier, used in everyone's searches
 *             one's own    drawn by anyone who holds the Route Planner, used only in their own searches and nudges
 *             Never on the shared device, never for an account in Privacy View. The admin tier removes anyone's in Settings.
 *   USED BY   the trailer's search (ZRP_Trailer), the yard signs' (ZRP_Sign_Find), door-hanger plans (ZRP_Hang), a log's card
 *             (ZRP_Mkt), My next (a sign goal below its number), and other apps through the read verb routeplanner.zones.
 *
 *   GET  zones               this person's zones, each with the signs standing inside it and any trailer parked in it; whether
 *                            they may draw team zones; What we promote; the limits
 *   POST zones               { name, kind, poly: [ [ lat, lng ], ... ], mpp, promote, goal, note, team }
 *   POST zones/name          { poly, mpp, shape_only }: the shape Save will keep, and a name to start from, the road at its middle
 *   POST zones/<id>          any of the same fields
 *   POST zones/<id>/delete   kept, with who and when; POST zones/<id>/undo brings it back within 15 minutes
 *
 * A zone is the business's own drawing: no customer, no house and nobody's movements are in it, and nobody is told when one
 * is drawn, changed or removed. It needs no trailer and no yard-sign design, and Core has none: the list starts empty.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Zones {

	const KINDS      = array( 'focus', 'keepout' );
	const MAX_MINE   = 30;       // a person's own zones
	const MAX_TEAM   = 60;       // the team's
	const MAX_POINTS = 150;      // a shape is simplified to at most this many points
	const MAX_IN     = 3000;     // points a drawing may send (a long stroke, a point every few metres)
	const MIN_M2     = 20000;    // about 140 m by 140 m: a block or two
	const MAX_SPAN_M = 15000;    // the widest a zone may be
	const GOAL_MAX   = 99;
	const NAME_LEN   = 60;
	const NOTE_LEN   = 140;
	const UNDO_S     = 900;      // a removed zone comes back within 15 minutes
	const EDGE_M     = 30;       // a finger is not a surveyor: this near the line counts as inside
	const MAX_WRITES = 200;      // zone writes a person may make in a day
	const MAX_NAMES  = 240;      // drafts a person may have checked in an hour (twice a drawing: its shape, then its name)
	const BACK_M     = 40;       // a finger's width on the ground, at the least
	const FINGER_PX  = 16;       // ...or this many pixels of the screen it was drawn on
	const MAX_MPP    = 100;      // the most metres a pixel the page is believed: wider than any zone
	const VERB       = 'routeplanner.zones';
	const DB_FROM    = '1.8.0';  // the tables' version that has this one

	/** Per request: each person's zones, and what stands in each (cleared by every write). */
	private static $memo   = array();
	private static $counts = array();

	/* ------------------------------------------------------------------ setting up */

	public static function hook() {
		add_action( 'zrp_create_tables', array( __CLASS__, 'create_tables' ) );
		add_action( 'zrp_rest_routes', array( __CLASS__, 'routes' ) );
		add_filter( 'zrp_boot', array( __CLASS__, 'filter_boot' ), 20, 2 );
		add_filter( 'zrp_script_deps', array( __CLASS__, 'scripts' ), 20, 2 );
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register_verb' ), 20 );
	}

	public static function t() {
		global $wpdb;
		return $wpdb->prefix . 'zrp_zones';
	}

	public static function create_tables() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( 'CREATE TABLE ' . self::t() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(60) NOT NULL DEFAULT '',
			kind varchar(10) NOT NULL DEFAULT 'focus',
			scope varchar(6) NOT NULL DEFAULT 'mine',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			poly longtext NOT NULL,
			xmin double NOT NULL DEFAULT 0,
			ymin double NOT NULL DEFAULT 0,
			xmax double NOT NULL DEFAULT 0,
			ymax double NOT NULL DEFAULT 0,
			area_m2 int(10) unsigned NOT NULL DEFAULT 0,
			city varchar(60) NOT NULL DEFAULT '',
			promote varchar(120) NOT NULL DEFAULT '',
			goal smallint(5) unsigned NOT NULL DEFAULT 0,
			note varchar(140) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
			deleted_at datetime NULL,
			deleted_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			KEY scope_user (scope, user_id),
			KEY live (deleted_at)
		) $c;" );
	}

	/** The table is there: an app replaced by upload makes it on its first request. */
	public static function ready() {
		return version_compare( (string) get_option( 'zrp_db_version', '' ), self::DB_FROM, '>=' );
	}

	public static function flush() {
		self::$memo   = array();
		self::$counts = array();
	}

	private static function err( $code, $msg, $status = 400 ) {
		return new WP_Error( $code, $msg, array( 'status' => $status ) );
	}

	/* ------------------------------------------------------------------ the shape */

	/** Metres between two [ lat, lng ] points. */
	private static function dist( array $a, array $b ) { return ZRP_Mkt::dist( $a[0], $a[1], $b[0], $b[1] ); }

	/** Metres east and north of $o, on the same flat projection distances are measured on. */
	private static function en( array $p, array $o ) {
		return array( ( $p[1] - $o[1] ) * cos( deg2rad( $o[0] ) ) * 111320.0, ( $p[0] - $o[0] ) * 110540.0 );
	}

	/** The distance in metres from p to the segment a-b, all three as [ east, north ]. */
	private static function seg_dist( array $p, array $a, array $b ) {
		$dx = $b[0] - $a[0];
		$dy = $b[1] - $a[1];
		$l2 = $dx * $dx + $dy * $dy;
		$t  = $l2 > 0 ? max( 0.0, min( 1.0, ( ( $p[0] - $a[0] ) * $dx + ( $p[1] - $a[1] ) * $dy ) / $l2 ) ) : 0.0;
		$x  = $a[0] + $t * $dx - $p[0];
		$y  = $a[1] + $t * $dy - $p[1];
		return sqrt( $x * $x + $y * $y );
	}

	/** Douglas-Peucker: the points of $pts that keep it within $tol metres of the line drawn. */
	private static function simplify( array $pts, $tol, array $o ) {
		$n = count( $pts );
		if ( $n < 3 ) {
			return $pts;
		}
		$xy   = array();
		foreach ( $pts as $p ) {
			$xy[] = self::en( $p, $o );
		}
		$keep = array_fill( 0, $n, false );
		$keep[0] = true;
		$keep[ $n - 1 ] = true;
		$stack = array( array( 0, $n - 1 ) );
		while ( $stack ) {
			list( $a, $b ) = array_pop( $stack );
			$far = -1.0;
			$at  = -1;
			for ( $i = $a + 1; $i < $b; $i++ ) {
				$d = self::seg_dist( $xy[ $i ], $xy[ $a ], $xy[ $b ] );
				if ( $d > $far ) {
					$far = $d;
					$at  = $i;
				}
			}
			if ( $at > 0 && $far > $tol ) {
				$keep[ $at ] = true;
				$stack[] = array( $a, $at );
				$stack[] = array( $at, $b );
			}
		}
		$out = array();
		foreach ( $pts as $i => $p ) {
			if ( $keep[ $i ] ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Square metres inside a ring, and its middle by area. A simple ring (no edge crosses or runs along another) by the
	 * shoelace, exactly. One that does (a stroke run on along its own line, twice round, a figure eight) by what the nonzero
	 * rule fills, counted on a grid: ground gone round twice counts once, and two loops wound opposite ways never cancel.
	 */
	private static function area_mid( array $ring, array $o ) {
		if ( ! self::simple( $ring, $o ) ) {
			return self::area_grid( $ring );
		}
		$a = 0.0;
		$cx = 0.0;
		$cy = 0.0;
		$n = count( $ring );
		for ( $i = 0; $i < $n; $i++ ) {
			$p = self::en( $ring[ $i ], $o );
			$q = self::en( $ring[ ( $i + 1 ) % $n ], $o );
			$k = $p[0] * $q[1] - $q[0] * $p[1];
			$a  += $k;
			$cx += ( $p[0] + $q[0] ) * $k;
			$cy += ( $p[1] + $q[1] ) * $k;
		}
		$a /= 2;
		if ( abs( $a ) < 1e-6 ) {
			return array( 0.0, $o );
		}
		$mx = $cx / ( 6 * $a );
		$my = $cy / ( 6 * $a );
		return array( abs( $a ), array( round( $o[0] + $my / 110540.0, 6 ), round( $o[1] + $mx / ( 111320.0 * cos( deg2rad( $o[0] ) ) ), 6 ) ) );
	}

	/** Does no edge of the ring cross, touch or run along another (neighbours meeting at their shared point aside)? */
	private static function simple( array $ring, array $o ) {
		$n = count( $ring );
		if ( $n < 4 ) {
			return true;
		}
		$xy = array();
		foreach ( $ring as $p ) {
			$xy[] = self::en( $p, $o );
		}
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 2; $j < $n; $j++ ) {
				if ( 0 === $i && $n - 1 === $j ) {
					continue;
				}
				if ( self::meet( $xy[ $i ], $xy[ ( $i + 1 ) % $n ], $xy[ $j ], $xy[ ( $j + 1 ) % $n ] ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/** Which side of a-b is c: 1 left, -1 right, 0 on its line (within a square centimetre). */
	private static function side( array $a, array $b, array $c ) {
		$v = ( $b[0] - $a[0] ) * ( $c[1] - $a[1] ) - ( $b[1] - $a[1] ) * ( $c[0] - $a[0] );
		return abs( $v ) < 1e-4 ? 0 : ( $v > 0 ? 1 : -1 );
	}

	private static function on_seg( array $a, array $b, array $c ) {
		return min( $a[0], $b[0] ) - 1e-6 <= $c[0] && $c[0] <= max( $a[0], $b[0] ) + 1e-6 && min( $a[1], $b[1] ) - 1e-6 <= $c[1] && $c[1] <= max( $a[1], $b[1] ) + 1e-6;
	}

	/** Do segments a-b and c-d cross, touch or overlap? */
	private static function meet( array $a, array $b, array $c, array $d ) {
		$s1 = self::side( $a, $b, $c );
		$s2 = self::side( $a, $b, $d );
		$s3 = self::side( $c, $d, $a );
		$s4 = self::side( $c, $d, $b );
		if ( $s1 * $s2 < 0 && $s3 * $s4 < 0 ) {
			return true;
		}
		return ( 0 === $s1 && self::on_seg( $a, $b, $c ) ) || ( 0 === $s2 && self::on_seg( $a, $b, $d ) ) || ( 0 === $s3 && self::on_seg( $c, $d, $a ) ) || ( 0 === $s4 && self::on_seg( $c, $d, $b ) );
	}

	/** What the nonzero rule fills, counted on a 64 x 64 grid over the ring's box: [ square metres, its middle ]. */
	private static function area_grid( array $ring ) {
		$b  = self::box_of( $ring );
		$mid = array( ( $b['ymin'] + $b['ymax'] ) / 2, ( $b['xmin'] + $b['xmax'] ) / 2 );
		$w  = self::dist( array( $mid[0], $b['xmin'] ), array( $mid[0], $b['xmax'] ) );
		$h  = self::dist( array( $b['ymin'], $mid[1] ), array( $b['ymax'], $mid[1] ) );
		$g  = 64;
		$in = 0;
		$sy = 0.0;
		$sx = 0.0;
		for ( $r = 0; $r < $g; $r++ ) {
			$lat = $b['ymin'] + ( $r + 0.5 ) * ( $b['ymax'] - $b['ymin'] ) / $g;
			for ( $c = 0; $c < $g; $c++ ) {
				$lng = $b['xmin'] + ( $c + 0.5 ) * ( $b['xmax'] - $b['xmin'] ) / $g;
				if ( self::pip( $ring, $lat, $lng ) ) {
					$in++;
					$sy += $lat;
					$sx += $lng;
				}
			}
		}
		if ( ! $in ) {
			return array( 0.0, $mid );
		}
		return array( $w * $h * $in / ( $g * $g ), array( round( $sy / $in, 6 ), round( $sx / $in, 6 ) ) );
	}

	private static function box_of( array $pts ) {
		$la = array_column( $pts, 0 );
		$ln = array_column( $pts, 1 );
		return array( 'xmin' => min( $ln ), 'ymin' => min( $la ), 'xmax' => max( $ln ), 'ymax' => max( $la ) );
	}

	/** The points of a drawing as sent ([ [ lat, lng ], ... ], or that as JSON), checked, none twice; [] when it sent none. */
	private static function points_of( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		$raw  = is_array( $raw ) ? array_values( $raw ) : array();
		$step = max( 1, (int) ceil( count( $raw ) / self::MAX_IN ) );   // a very long stroke is thinned evenly, never cut short
		$pts  = array();
		for ( $i = 0, $n = count( $raw ); $i < $n; $i += $step ) {
			$p = is_array( $raw[ $i ] ) ? array_values( $raw[ $i ] ) : array();
			if ( count( $p ) < 2 || ! is_numeric( $p[0] ) || ! is_numeric( $p[1] ) ) {
				continue;
			}
			$q = array( (float) $p[0], (float) $p[1] );
			if ( ! is_finite( $q[0] ) || ! is_finite( $q[1] ) || abs( $q[0] ) > 85 || abs( $q[1] ) > 180 ) {
				continue;
			}
			if ( ! $pts || self::dist( $pts[ count( $pts ) - 1 ], $q ) >= 1.0 ) {
				$pts[] = $q;
			}
		}
		while ( count( $pts ) > 3 && self::dist( $pts[0], $pts[ count( $pts ) - 1 ] ) < 1.0 ) {
			array_pop( $pts );   // the stroke closed where it began
		}
		return $pts;
	}

	/**
	 * A drawing made a zone's shape: at most MAX_POINTS points within a few metres of the line drawn, its box, its area and
	 * its middle. Too few points, too small or too wide is refused, with the words to say. $mpp is the map's metres a pixel
	 * when it was drawn, as the page says it (0 when it does not), so a finger's width can be counted on the screen.
	 *
	 * WHAT IS CUT AWAY. People rarely lift a finger exactly where they put it down: they come in from outside, or run on
	 * past the start. So the stroke is judged by where the finger came back onto its own line. H is the point of the
	 * stroke's first half nearest to where the finger lifted.
	 *   - It lifted back on its own line, well past where it began, and what came before H closes no area of its own: when it
	 *     also began on that line and came round to there, the run-on is dropped; otherwise the way in before H is.
	 *   - It began inside the loop that starts at H (someone who starts in the middle): that loop alone.
	 *   - Anything else keeps the whole stroke, and the nonzero rule fills it: twice round, a figure eight, a long corridor,
	 *     two areas in one stroke.
	 * Size is judged on what is kept.
	 *
	 * @return array{poly:array,box:array,area_m2:int,center:array}|WP_Error
	 */
	public static function clean( $raw, $mpp = 0.0 ) {
		$pts = self::points_of( $raw );
		if ( ! $pts ) {
			return self::err( 'shape', __( 'Circle an area on the map first.', 'zorderz' ) );
		}
		if ( count( $pts ) < 3 ) {
			return self::err( 'shape', __( 'Circle an area: a line or a dot is not a zone.', 'zorderz' ) );
		}
		$n   = count( $pts );
		$cum = array( 0.0 );   // the stroke's length up to each point
		for ( $i = 1; $i < $n; $i++ ) {
			$cum[] = $cum[ $i - 1 ] + self::dist( $pts[ $i - 1 ], $pts[ $i ] );
		}
		$len  = $cum[ $n - 1 ];
		$lift = $pts[ $n - 1 ];
		$h    = 0;
		$d    = INF;
		for ( $i = 0; $i < $n - 2 && $cum[ $i + 1 ] <= $len / 2; $i++ ) {
			$x = self::seg_dist( array( 0.0, 0.0 ), self::en( $pts[ $i ], $lift ), self::en( $pts[ $i + 1 ], $lift ) );
			if ( $x < $d ) {
				$d = $x;
				$h = $i + 1;
			}
		}
		if ( $h > 0 && self::dist( $pts[0], $lift ) > $cum[ $h ] / 2 ) {   // what came before H is open
			$loop   = array_slice( $pts, $h );
			$ground = max( self::BACK_M, 0.01 * $len );                     // a finger's width in metres
			$finger = max( $ground, self::FINGER_PX * self::mpp( $mpp ) );  // or on the screen it was drawn on
			if ( $d <= $finger && $cum[ $h ] > 2 * $d && ! self::own_loop( $pts, $h, $ground, $finger ) ) {
				$e = self::back_at( $pts, $cum, $h );
				if ( self::near_line( $loop, $pts[0], $finger ) && self::dist( $pts[0], $pts[ $e ] ) <= 2 * $finger ) {
					$g = self::shape_of( array_slice( $pts, 0, $e + 1 ) );
					if ( ! is_wp_error( $g ) || 'big' !== $g->get_error_code() ) {
						return $g;
					}
					// too wide with what came before H: that was a short way in after all, so the loop alone is judged
				}
				return self::shape_of( $loop );
			}
			if ( self::pip( $loop, $pts[0][0], $pts[0][1] ) ) {
				return self::shape_of( $loop );
			}
		}
		return self::shape_of( $pts );
	}

	/** The page's metres a pixel, believed up to MAX_MPP; anything else (junk, none, below zero) is 0. */
	private static function mpp( $v ) {
		$v = is_numeric( $v ) ? (float) $v : 0.0;
		return is_finite( $v ) && $v > 0 ? min( $v, (float) self::MAX_MPP ) : 0.0;
	}

	/**
	 * Does the stroke before H close an area of its own: does it go away from some point of its own, come back within a finger
	 * of it, and hold ground, no sliver? Two areas circled in one stroke keep both. "Away" is counted on the ground ($w), so a
	 * first area is one at any zoom; "back" within the finger the screen allows ($back). A sliver is what a curl, a hook or a
	 * narrow U closes on a way in: twice its area over its length (its width, near enough) is under half a finger. The stroke
	 * is thinned first, so this looks at about a hundred points whatever its length.
	 */
	private static function own_loop( array $pts, $h, $w, $back ) {
		$q = array( $pts[0] );
		for ( $i = 1; $i <= $h; $i++ ) {
			if ( $i === $h || self::dist( $q[ count( $q ) - 1 ], $pts[ $i ] ) >= $w / 2 ) {
				$q[] = $pts[ $i ];
			}
		}
		for ( $a = 0, $m = count( $q ); $a < $m; $a++ ) {
			$away = false;
			for ( $b = $a + 1; $b < $m; $b++ ) {
				$r = self::dist( $q[ $a ], $q[ $b ] );
				if ( $r > 2 * $w + 60 ) {
					$away = true;
				} elseif ( $away && $r <= $back ) {
					$ring = array_slice( $q, $a, $b - $a + 1 );
					$m2   = self::ring_m2( $ring );
					if ( 2 * $m2 >= self::ring_len( $ring ) * $back / 2 ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/** The length of a run of points closed back to its first, in metres. */
	private static function ring_len( array $ring ) {
		$l = 0.0;
		for ( $i = 0, $m = count( $ring ); $i < $m; $i++ ) {
			$l += self::dist( $ring[ $i ], $ring[ ( $i + 1 ) % $m ] );
		}
		return $l;
	}

	/** The area a run of points closes (back to its first), by the shoelace, in square metres. */
	private static function ring_m2( array $ring ) {
		$o = $ring[0];
		$s = 0.0;
		for ( $i = 0, $m = count( $ring ); $i < $m; $i++ ) {
			$p  = self::en( $ring[ $i ], $o );
			$q  = self::en( $ring[ ( $i + 1 ) % $m ], $o );
			$s += $p[0] * $q[1] - $q[0] * $p[1];
		}
		return abs( $s ) / 2;
	}

	/** Is $p within $fw metres of the loop's line (the loop closed back to its first point)? */
	private static function near_line( array $loop, array $p, $fw ) {
		for ( $i = 0, $m = count( $loop ); $i < $m; $i++ ) {
			if ( self::seg_dist( array( 0.0, 0.0 ), self::en( $loop[ $i ], $p ), self::en( $loop[ ( $i + 1 ) % $m ], $p ) ) <= $fw ) {
				return true;
			}
		}
		return false;
	}

	/** The point of the stroke's second half (by length) nearest to where the finger landed: where it came back round. */
	private static function back_at( array $pts, array $cum, $h ) {
		$n   = count( $pts );
		$len = $cum[ $n - 1 ];
		$e   = $n - 1;
		$bd  = INF;
		for ( $i = $h; $i < $n; $i++ ) {
			if ( $cum[ $i ] > $len / 2 ) {
				$x = self::dist( $pts[0], $pts[ $i ] );
				if ( $x < $bd ) {
					$bd = $x;
					$e  = $i;
				}
			}
		}
		return $e;
	}

	/** A stroke's points (cleaned, at least three) made the zone's shape: simplified, measured, checked for size. */
	private static function shape_of( array $pts ) {
		$box = self::box_of( $pts );
		$mid = array( ( $box['ymin'] + $box['ymax'] ) / 2, ( $box['xmin'] + $box['xmax'] ) / 2 );
		$w   = self::dist( array( $mid[0], $box['xmin'] ), array( $mid[0], $box['xmax'] ) );
		$h   = self::dist( array( $box['ymin'], $mid[1] ), array( $box['ymax'], $mid[1] ) );
		if ( max( $w, $h ) > self::MAX_SPAN_M ) {
			return self::err( 'big', sprintf( /* translators: %s: a distance */ __( 'That is too big for one zone: circle an area up to about %s across.', 'zorderz' ), ZRP_Mkt::far( self::MAX_SPAN_M ) ) );
		}
		$ring = $pts;
		$ring[] = $pts[0];
		$tol = 3.0;
		$s   = self::simplify( $ring, $tol, $mid );
		while ( count( $s ) - 1 > self::MAX_POINTS ) {
			$tol *= 1.6;
			$s    = self::simplify( $ring, $tol, $mid );
		}
		array_pop( $s );
		if ( count( $s ) < 3 ) {
			return self::err( 'small', __( 'That is too small for a zone: circle at least a block or two.', 'zorderz' ) );
		}
		$s = array_map( function ( $p ) { return array( round( $p[0], 6 ), round( $p[1], 6 ) ); }, $s );
		list( $area, $center ) = self::area_mid( $s, $mid );
		if ( $area < self::MIN_M2 ) {
			return self::err( 'small', __( 'That is too small for a zone: circle at least a block or two.', 'zorderz' ) );
		}
		return array( 'poly' => $s, 'box' => self::box_of( $s ), 'area_m2' => (int) round( $area ), 'center' => $center );
	}

	/**
	 * Is the point inside the ring: does the ring wind round it at all (the nonzero rule)? A finger that runs on past where it
	 * began, or goes round twice, winds round that ground twice; the even-odd rule would call it a hole, and a spot in a Keep out
	 * would be offered. The map fills zones the same way.
	 */
	public static function pip( array $poly, $lat, $lng ) {
		$w = 0;
		$n = count( $poly );
		for ( $i = 0, $j = $n - 1; $i < $n; $j = $i++ ) {
			$y0 = $poly[ $j ][0];
			$x0 = $poly[ $j ][1];
			$y1 = $poly[ $i ][0];
			$x1 = $poly[ $i ][1];
			$left = ( $x1 - $x0 ) * ( $lat - $y0 ) - ( $lng - $x0 ) * ( $y1 - $y0 );
			if ( $y0 <= $lat ) {
				if ( $y1 > $lat && $left > 0 ) {
					$w++;
				}
			} elseif ( $y1 <= $lat && $left < 0 ) {
				$w--;
			}
		}
		return 0 !== $w;
	}

	/** Metres from a point to the nearest part of the ring's line. */
	public static function edge_m( array $poly, $lat, $lng ) {
		$o    = array( (float) $lat, (float) $lng );
		$best = INF;
		$n    = count( $poly );
		for ( $i = 0; $i < $n; $i++ ) {
			$best = min( $best, self::seg_dist( array( 0.0, 0.0 ), self::en( $poly[ $i ], $o ), self::en( $poly[ ( $i + 1 ) % $n ], $o ) ) );
		}
		return $best;
	}

	/** Is the point in the zone, or within $edge metres of its line? */
	public static function inside( array $z, $lat, $lng, $edge = 0.0 ) {
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || count( $z['poly'] ) < 3 ) {
			return false;
		}
		$lat = (float) $lat;
		$lng = (float) $lng;
		$b   = $z['box'];
		$py  = $edge / 110540.0;
		$px  = $edge / ( 111320.0 * max( 0.2, cos( deg2rad( $lat ) ) ) );
		if ( $lat < $b['ymin'] - $py || $lat > $b['ymax'] + $py || $lng < $b['xmin'] - $px || $lng > $b['xmax'] + $px ) {
			return false;
		}
		if ( self::pip( $z['poly'], $lat, $lng ) ) {
			return true;
		}
		return $edge > 0 && self::edge_m( $z['poly'], $lat, $lng ) <= $edge;
	}

	/** The box around a zone with the line's own grace added, for reading rows: [ south, north, west, east ]. */
	private static function reach( array $z ) {
		$b  = $z['box'];
		$py = self::EDGE_M / 110540.0;
		$px = self::EDGE_M / ( 111320.0 * max( 0.2, cos( deg2rad( $b['ymin'] ) ) ) );
		return array( $b['ymin'] - $py, $b['ymax'] + $py, $b['xmin'] - $px, $b['xmax'] + $px );
	}

	/* ------------------------------------------------------------------ the rows */

	private static function row_out( array $r ) {
		$poly = json_decode( (string) $r['poly'], true );
		return array(
			'id'         => (int) $r['id'],
			'name'       => (string) $r['name'],
			'kind'       => in_array( (string) $r['kind'], self::KINDS, true ) ? (string) $r['kind'] : 'focus',
			'team'       => 'team' === (string) $r['scope'],
			'user_id'    => (int) $r['user_id'],
			'poly'       => is_array( $poly ) ? $poly : array(),
			'box'        => array( 'xmin' => (float) $r['xmin'], 'ymin' => (float) $r['ymin'], 'xmax' => (float) $r['xmax'], 'ymax' => (float) $r['ymax'] ),
			'area_m2'    => (int) $r['area_m2'],
			'city'       => (string) $r['city'],
			'promote'    => (string) $r['promote'],
			'goal'       => (int) $r['goal'],
			'note'       => (string) $r['note'],
			'created_at' => (string) $r['created_at'],
			'updated_at' => (string) $r['updated_at'],
			'deleted_at' => isset( $r['deleted_at'] ) && null !== $r['deleted_at'] && '' !== (string) $r['deleted_at'] ? (string) $r['deleted_at'] : null,
			'deleted_by' => (int) ( $r['deleted_by'] ?? 0 ),
		);
	}

	/** One zone by id, a removed one too; null when there is none. */
	public static function get( $id ) {
		global $wpdb;
		if ( ! self::ready() || (int) $id <= 0 ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t()
		return is_array( $r ) ? self::row_out( $r ) : null;
	}

	/**
	 * The zones a person's searches use: their own first, then the team's, newest first. None for someone signed out, the
	 * shared device or an account in Privacy View.
	 */
	public static function visible( $uid ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( $uid <= 0 || ! self::ready() || zrp_is_kiosk( $uid ) || zrp_is_privacy_view( $uid ) ) {
			return array();
		}
		if ( isset( self::$memo[ $uid ] ) ) {
			return self::$memo[ $uid ];
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE deleted_at IS NULL AND ( scope = 'team' OR ( scope = 'mine' AND user_id = %d ) ) ORDER BY id DESC LIMIT 300", $uid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t(); the value is a placeholder
		$out  = array_map( array( __CLASS__, 'row_out' ), is_array( $rows ) ? $rows : array() );
		usort( $out, function ( $a, $b ) { return ( $a['team'] <=> $b['team'] ) ?: ( strcmp( $b['updated_at'], $a['updated_at'] ) ?: $b['id'] <=> $a['id'] ); } );
		self::$memo[ $uid ] = $out;
		return $out;
	}

	/** Every live zone, for Settings (the admin tier). */
	public static function all() {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::t() . ' WHERE deleted_at IS NULL ORDER BY scope DESC, name ASC, id ASC LIMIT 500', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t(); no values
		return array_map( array( __CLASS__, 'row_out' ), is_array( $rows ) ? $rows : array() );
	}

	/** The zone with this id among $zs, or null. */
	public static function pick( array $zs, $id ) {
		foreach ( $zs as $z ) {
			if ( $z['id'] === (int) $id ) {
				return $z;
			}
		}
		return null;
	}

	/** Which zones of $zs a point is in (or within EDGE_M of): { keepout: [ ... ], focus: [ ... ] }, each in the order of $zs. */
	public static function at( array $zs, $lat, $lng ) {
		$out = array( 'keepout' => array(), 'focus' => array() );
		foreach ( $zs as $z ) {
			if ( self::inside( $z, $lat, $lng, self::EDGE_M ) ) {
				$out[ $z['kind'] ][] = $z;
			}
		}
		return $out;
	}

	/** May this person change or remove it? A team zone: the admin tier. Someone's own: its owner. */
	public static function may_edit( array $z, $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! zrp_user_can_use( $uid ) ) {
			return false;
		}
		return $z['team'] ? zrp_user_is_admin( $uid ) : $z['user_id'] === $uid;
	}

	/* ------------------------------------------------------------------ what stands in a zone now */

	/**
	 * Signs standing in a zone now: out and proven by their photo, in a drop that is not undone, called off or still only
	 * booked. The team's own tables, never the Privacy View account's. A person's own zone counts only that person's signs,
	 * since a count of a colleague's in a small zone would say where they stand; the admin tier sees everyone's anyway.
	 */
	public static function signs_out( array $z ) {
		return self::count_in( $z, 's', 'lat', 'lng', "s.state = 'out' AND s.proof_ok = 1 AND p.state NOT IN ( 'undone', 'cancelled', 'planned' )" );
	}

	/** The signs booked for a zone and not placed yet (pins of a drop not called off), counted as signs_out() counts. */
	public static function planned_in( array $z ) {
		return self::count_in( $z, 'b', 'plan_lat', 'plan_lng', "s.state = 'planned' AND p.state IN ( 'planned', 'out' )" );
	}

	/** Signs in a zone whose rows meet $where (fixed words), their place in the two columns named. */
	private static function count_in( array $z, $what, $lat, $lng, $where ) {
		global $wpdb;
		$k = $what . $z['id'];
		if ( isset( self::$counts[ $k ] ) ) {
			return self::$counts[ $k ];
		}
		$args = self::reach( $z );
		$who  = '';
		if ( ! $z['team'] && ! zrp_user_is_admin( (int) $z['user_id'] ) ) {
			$who    = ' AND p.user_id = %d';
			$args[] = (int) $z['user_id'];
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are $wpdb->prefix plus a constant; the columns and $where are fixed words from the two callers above; every value is a placeholder
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.{$lat} AS lat, s.{$lng} AS lng FROM {$wpdb->prefix}zrp_signs s JOIN {$wpdb->prefix}zrp_placements p ON p.id = s.placement_id
			WHERE {$where} AND s.{$lat} BETWEEN %f AND %f AND s.{$lng} BETWEEN %f AND %f{$who}",
			$args
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$n += self::inside( $z, $r['lat'], $r['lng'], self::EDGE_M ) ? 1 : 0;
		}
		self::$counts[ $k ] = $n;
		return $n;
	}

	/** The trailers parked in a zone now (proven by their photo, no pick-up pressed), by name. */
	public static function trailers_in( array $z ) {
		global $wpdb;
		$k = 't' . $z['id'];
		if ( isset( self::$counts[ $k ] ) ) {
			return self::$counts[ $k ];
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is $wpdb->prefix plus a constant; every value is a placeholder
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT trailer, lat, lng FROM {$wpdb->prefix}zrp_placements WHERE kind = 'trailer' AND state = 'out' AND start_ok = 1 AND end_logged_at IS NULL
			AND lat BETWEEN %f AND %f AND lng BETWEEN %f AND %f",
			self::reach( $z )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tr  = $rows ? ZRP_Mkt::trailers() : array();
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			if ( self::inside( $z, $r['lat'], $r['lng'], self::EDGE_M ) ) {
				$out[] = (string) ( $tr[ $r['trailer'] ]['name'] ?? __( 'Trailer', 'zorderz' ) );
			}
		}
		self::$counts[ $k ] = array_values( array_unique( $out ) );
		return self::$counts[ $k ];
	}

	/* ------------------------------------------------------------------ in words */

	/** What a focus zone promotes, while that line is still on What we promote; '' otherwise. */
	public static function promotes( array $z ) {
		return 'focus' === $z['kind'] && '' !== $z['promote'] && in_array( $z['promote'], ZRP_Mkt::promote(), true ) ? $z['promote'] : '';
	}

	public static function kind_words( $kind ) {
		return 'keepout' === $kind ? __( 'Keep out', 'zorderz' ) : __( 'Focus here', 'zorderz' );
	}

	/** "2 of 6 signs out". */
	private static function goal_words( $out, $goal ) {
		/* translators: 1: signs standing now, 2: the zone's sign goal */
		return sprintf( _n( '%1$d of %2$d sign out', '%1$d of %2$d signs out', (int) $goal, 'zorderz' ), (int) $out, (int) $goal );
	}

	/** Its size in the units the business uses: "1.25 km²", "0.48 sq mi". */
	public static function size_words( $m2 ) {
		$metric = ZRP_Signs::metric();
		$v      = (float) $m2 / ( $metric ? 1000000 : 2589988.11 );
		$num    = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'number' ) ? ZDZ_Business_Profile::number( $v, 2 ) : number_format( $v, 2 );
		/* translators: %s: a number */
		return sprintf( $metric ? __( '%s km²', 'zorderz' ) : __( '%s sq mi', 'zorderz' ), $num );
	}

	/** "Focus here · the team's · promotes Rug cleaning · 2 of 6 signs out". */
	public static function words( array $z, $viewer, $out = null, array $trailers = array() ) {
		$whose = $z['team'] ? __( 'the team\'s', 'zorderz' ) : ( $z['user_id'] === (int) $viewer ? __( 'yours', 'zorderz' ) : __( 'someone\'s own', 'zorderz' ) );
		$w     = array( self::kind_words( $z['kind'] ), $whose );
		if ( '' !== self::promotes( $z ) ) {
			/* translators: %s: a line of What we promote */
			$w[] = sprintf( __( 'promotes %s', 'zorderz' ), $z['promote'] );
		}
		if ( 'focus' === $z['kind'] && $z['goal'] > 0 && null !== $out ) {
			$w[] = self::goal_words( $out, $z['goal'] );
		} elseif ( null !== $out && $out > 0 ) {
			/* translators: %d: signs standing now */
			$w[] = sprintf( _n( '%d sign out', '%d signs out', $out, 'zorderz' ), $out );
		}
		foreach ( $trailers as $t ) {
			/* translators: %s: a trailer's name */
			$w[] = sprintf( __( '%s parked here', 'zorderz' ), $t );
		}
		if ( 'keepout' === $z['kind'] && '' !== $z['note'] ) {
			$w[] = $z['note'];
		}
		return implode( ' · ', $w );
	}

	/** One zone for the page. $full: with what stands in it now (signs out, trailers parked). */
	public static function out( array $z, $viewer, $full = false ) {
		$n  = $full ? self::signs_out( $z ) : null;
		$tr = $full ? self::trailers_in( $z ) : array();
		return array(
			'id'       => $z['id'],
			'name'     => $z['name'],
			'kind'     => $z['kind'],
			'team'     => $z['team'],
			'mine'     => ! $z['team'] && $z['user_id'] === (int) $viewer,
			'by'       => ZRP_Mkt::initials( $z['user_id'] ),
			'poly'     => $z['poly'],
			'box'      => $z['box'],
			'city'     => $z['city'],
			'promote'  => $z['promote'],
			'goal'     => $z['goal'],
			'note'     => $z['note'],
			'size'     => self::size_words( $z['area_m2'] ),
			'out'      => $n,
			'trailers' => $tr,
			'words'    => self::words( $z, $viewer, $n, $tr ),
			'can_edit' => self::may_edit( $z, $viewer ),
		);
	}

	/** For the page's start: may this person use zones and draw the team's, and each zone in a few words, no shapes. */
	public static function boot( $uid ) {
		$uid = (int) $uid;
		if ( ! self::ready() || ! zrp_user_can_use( $uid ) ) {
			return array( 'on' => 0, 'list' => array(), 'team' => 0 );
		}
		return array(
			'on'   => 1,
			'team' => zrp_user_is_admin( $uid ) ? 1 : 0,
			'list' => array_map( function ( $z ) { return array( 'id' => $z['id'], 'name' => $z['name'], 'kind' => $z['kind'], 'team' => $z['team'], 'goal' => $z['goal'] ); }, self::visible( $uid ) ),
		);
	}

	/** The page's script and its look, for whoever may use the app once the table is there. */
	public static function scripts( $deps, $uid = 0 ) {
		$deps = is_array( $deps ) ? $deps : array();
		if ( self::ready() && zrp_user_can_use( (int) $uid ) ) {
			wp_enqueue_style( 'zrp-zones', ZRP_URL . 'assets/zones.css', array( 'zrp-app' ), ZRP_VERSION );
			wp_enqueue_script( 'zrp-zones', ZRP_URL . 'assets/zones.js', array(), ZRP_VERSION, true );
			$deps[] = 'zrp-zones';
		}
		return $deps;
	}

	/** zrp_boot: the zones, for the page's start; and in the trailer's part of it, whose front shows them. */
	public static function filter_boot( $out, $uid = 0 ) {
		$out          = is_array( $out ) ? $out : array();
		$out['zones'] = self::boot( $uid );
		if ( isset( $out['trailer'] ) && is_array( $out['trailer'] ) && ! isset( $out['trailer']['zones'] ) ) {
			$out['trailer']['zones'] = $out['zones'];
		}
		return $out;
	}

	/** The overlay for a map: the zones of $zs whose box meets any of $boxes, shapes only. */
	public static function overlay( array $zs, array $boxes ) {
		$out = array();
		foreach ( $zs as $z ) {
			foreach ( $boxes as $b ) {
				if ( $z['box']['xmax'] >= $b['xmin'] && $z['box']['xmin'] <= $b['xmax'] && $z['box']['ymax'] >= $b['ymin'] && $z['box']['ymin'] <= $b['ymax'] ) {
					$out[] = array( 'id' => $z['id'], 'name' => $z['name'], 'kind' => $z['kind'], 'team' => $z['team'], 'poly' => $z['poly'] );
					break;
				}
			}
		}
		return $out;
	}

	/** What the zone will now do, in one line, said when it is saved. */
	public static function saved_line( array $z ) {
		if ( 'keepout' === $z['kind'] ) {
			/* translators: %s: the zone's name */
			return sprintf( $z['team'] ? __( 'Saved: %s. No spot inside it will be offered to anyone.', 'zorderz' ) : __( 'Saved: %s. No spot inside it will be offered to you.', 'zorderz' ), $z['name'] );
		}
		/* translators: %s: the zone's name */
		$line = sprintf( $z['team'] ? __( 'Saved: %s. Searches look here first, for everyone.', 'zorderz' ) : __( 'Saved: %s. Your searches look here first.', 'zorderz' ), $z['name'] );
		/* translators: %s: a line of What we promote */
		return '' !== self::promotes( $z ) ? $line . ' ' . sprintf( __( 'It promotes %s.', 'zorderz' ), $z['promote'] ) : $line;
	}

	/* ------------------------------------------------------------------ the place a search reads */

	/** A zone's name as a place in words: "Northtown zone"; a name that says "zone" or "area" already stays as it is. */
	public static function label( $name ) {
		$name = (string) $name;
		/* translators: %s: a zone's name */
		return preg_match( '/\b(?:zone|area)\b/iu', $name ) ? $name : sprintf( __( '%s zone', 'zorderz' ), $name );
	}

	/** A zone as a search's place: { kind: zone, text: its name, zone: its id }. */
	public static function where_of( array $z ) {
		return array( 'kind' => 'zone', 'text' => mb_substr( $z['name'], 0, 60 ), 'zone' => $z['id'] );
	}

	/** A name as it is compared: lower case, without a leading "the" or a trailing "zone" or "area". */
	private static function norm( $s ) {
		$s = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) ), 'UTF-8' );
		$s = preg_replace( '/^(?:the|my|our)\s+/', '', $s );
		return trim( preg_replace( '/\s+(?:focus\s+)?(?:zone|area)$/', '', $s ) );
	}

	/**
	 * Words the sentence reader takes for itself (what, near, the stay, the count). A zone named only one of them is said in a
	 * sentence only as a place ("in the park", "the Park zone"), never after near or by, nor first: "park the trailer near
	 * schools" is never a zone called The Park or Schools. Typed as the place, or tapped, it is.
	 */
	const SAID = array( 'trailer', 'trailers', 'sign', 'signs', 'billboard', 'park', 'parks', 'school', 'schools', 'elementary',
		'campus', 'entrance', 'entrances', 'entry', 'entries', 'subdivision', 'subdivisions', 'neighborhood', 'neighborhoods',
		'shopping', 'store', 'stores', 'mall', 'malls', 'plaza', 'plazas', 'grocery', 'church', 'churches', 'busy roads',
		'traffic', 'weekend', 'days', 'spot', 'spots', 'place', 'places', 'location', 'locations', 'option', 'options', 'site',
		'sites', 'area', 'areas', 'zone', 'zones', 'high school', 'middle school', 'junior high', 'main street', 'main road',
		'main drag', 'way in', 'ways in', 'busy road', 'busy street', 'busy streets', 'heavy traffic', 'lots of traffic',
		'central street', 'core street', 'in and out', 'neighborhood entrance', 'neighborhood entrances' );

	/**
	 * The focus zone a place or a sentence names, or null:
	 * a place heard: the zone whose name it is; or, when the reader stopped short in a longer name the sentence says ("in
	 * Northtown 2" hears "Northtown"), that longer one. Any other place heard wins over zones: null.
	 * no place heard: the zone whose name stands in the sentence where a place is said (said_in()).
	 * Longest name first. A zone left with the name the app gave it ("Example Rd area, Sampletown") is said by its road too.
	 */
	public static function named( array $zs, $place, $sentence = '' ) {
		$p        = self::norm( $place );
		$sentence = trim( (string) preg_replace( '/\s+/u', ' ', (string) $sentence ) );
		$focus    = array_values( array_filter( $zs, function ( $z ) { return 'focus' === $z['kind'] && '' !== trim( $z['name'] ); } ) );
		usort( $focus, function ( $a, $b ) { return mb_strlen( $b['name'] ) <=> mb_strlen( $a['name'] ); } );
		if ( '' !== $p ) {
			foreach ( $focus as $z ) {
				foreach ( self::said_as( $z['name'] ) as $n ) {
					if ( 0 === strpos( $n, $p . ' ' ) && self::said_in( $n, $sentence ) ) {
						return $z;
					}
				}
			}
			foreach ( $focus as $z ) {
				if ( in_array( $p, self::said_as( $z['name'] ), true ) ) {
					return $z;
				}
			}
			return null;
		}
		if ( '' !== $sentence ) {
			foreach ( $focus as $z ) {
				foreach ( self::said_as( $z['name'] ) as $n ) {
					if ( self::said_in( $n, $sentence ) ) {
						return $z;
					}
				}
			}
		}
		return null;
	}

	/** The ways a zone's name is said (normalised): the whole of it, and for a name the app gave ("X area, City"), X. */
	private static function said_as( $name ) {
		$all = array( self::norm( $name ) );
		if ( preg_match( '/^(.+?)\s+area,\s*[^,]+$/iu', trim( (string) $name ), $m ) ) {
			$all[] = self::norm( $m[1] );
		}
		return array_values( array_unique( array_filter( $all, 'strlen' ) ) );
	}

	/**
	 * Is the name (normalised, four letters or more) said where a sentence says a place: first in it, after in, at, around,
	 * near, by and the like, or before "zone" or "area"? The reader's own words (SAID) only after in, at, around, inside, within.
	 */
	private static function said_in( $n, $sentence ) {
		if ( '' === $sentence || mb_strlen( $n ) < 4 ) {
			return false;
		}
		$q    = preg_quote( $n, '/' );
		$own  = in_array( $n, self::SAID, true );
		$lead = $own ? '(?<![\p{L}\p{N}])(?:in|at|around|inside|within)\s+(?:(?:the|my|our)\s+)?'
			: '(?:^(?:(?:the|my|our)\s+)?|(?<![\p{L}\p{N}])(?:in|at|around|inside|within|near|by|beside|next\s+to|close\s+to|over\s+by|on|along|off)\s+(?:(?:the|my|our)\s+)?)';

		$tail = preg_match( '/\d$/u', $n ) ? '(?!\s+(?:days?|nights?|weeks?|hours?|spots?|places?|locations?|options?|sites?|areas?)\b)' : '';
		return (bool) preg_match( '/' . $lead . $q . '(?![\p{L}\p{N}])' . $tail . '|(?<![\p{L}\p{N}])' . $q . '\s+(?:focus\s+)?(?:zone|area)(?![\p{L}\p{N}])/iu', $sentence );
	}

	/**
	 * The boxes a search reads for a zone: area-sized tiles ($half_lat, $half_lng: half an area's height and width) over its
	 * box, each with how much of it the zone fills; the fullest $max, fullest first. A zone that fits one area is one tile.
	 */
	public static function tiles( array $z, $max, $half_lat, $half_lng ) {
		$b  = $z['box'];
		$cx = ( $b['xmin'] + $b['xmax'] ) / 2;
		$cy = ( $b['ymin'] + $b['ymax'] ) / 2;
		$nx = max( 1, (int) ceil( ( $b['xmax'] - $b['xmin'] ) / ( 2 * $half_lng ) - 1e-9 ) );
		$ny = max( 1, (int) ceil( ( $b['ymax'] - $b['ymin'] ) / ( 2 * $half_lat ) - 1e-9 ) );
		$out = array();
		for ( $i = 0; $i < $nx; $i++ ) {
			for ( $j = 0; $j < $ny; $j++ ) {
				$x  = $cx + ( 2 * $i - ( $nx - 1 ) ) * $half_lng;
				$y  = $cy + ( 2 * $j - ( $ny - 1 ) ) * $half_lat;
				$in = 0;
				for ( $a = 0; $a < 7; $a++ ) {
					for ( $c = 0; $c < 7; $c++ ) {
						$in += self::pip( $z['poly'], $y + ( $c / 3 - 1 ) * $half_lat, $x + ( $a / 3 - 1 ) * $half_lng ) ? 1 : 0;
					}
				}
				$out[] = array(
					'center' => array( round( $y, 5 ), round( $x, 5 ) ),
					'box'    => array( 'xmin' => round( $x - $half_lng, 6 ), 'ymin' => round( $y - $half_lat, 6 ), 'xmax' => round( $x + $half_lng, 6 ), 'ymax' => round( $y + $half_lat, 6 ) ),
					'cover'  => round( $in / 49, 3 ),
				);
			}
		}
		usort( $out, function ( $a, $b ) { return $b['cover'] <=> $a['cover']; } );
		$full = array_values( array_filter( $out, function ( $t ) { return $t['cover'] > 0; } ) );
		return array_slice( $full ? $full : array_slice( $out, 0, 1 ), 0, max( 1, (int) $max ) );
	}

	/* ------------------------------------------------------------------ a log's card */

	/**
	 * What the zones say about a log, for the person who placed it (the zones their searches use): inside a Keep out, said and
	 * marked, never refused; in a focus zone, said, with its goal, and, when the zone promotes something else than this log
	 * does, which, and for signs the design that promotes it (one tap). $points: [ [ lat, lng ], ... ] where its photos put it.
	 *
	 * @return array[] { zone, kind, mark, use_design, line }
	 */
	public static function lines_for( array $points, $placer, $promoting, $design = '' ) {
		$zs = self::visible( (int) $placer );
		if ( ! $zs || ! $points ) {
			return array();
		}
		$hit = array();
		foreach ( $points as $pt ) {
			if ( ! is_array( $pt ) || ! isset( $pt[0], $pt[1] ) ) {
				continue;
			}
			$at = self::at( $zs, $pt[0], $pt[1] );
			foreach ( array_merge( $at['keepout'], $at['focus'] ) as $z ) {
				$hit[ $z['id'] ] = $z;
			}
		}
		$same = function ( $a, $b ) { return 0 === strcasecmp( trim( (string) $a ), trim( (string) $b ) ); };
		$out  = array();
		foreach ( $hit as $z ) {
			if ( 'keepout' === $z['kind'] ) {
				/* translators: %s: the zone's name */
				$line  = '' !== $z['note'] ? sprintf( __( 'Inside Keep out: %1$s (%2$s). Logged anyway.', 'zorderz' ), $z['name'], $z['note'] ) : sprintf( __( 'Inside Keep out: %s. Logged anyway.', 'zorderz' ), $z['name'] );
				$out[] = array( 'zone' => $z['id'], 'kind' => 'keepout', 'mark' => true, 'use_design' => '', 'line' => $line );
				continue;
			}
			/* translators: %s: the zone's name */
			$line = sprintf( __( 'In the %s focus zone', 'zorderz' ), $z['name'] );
			$use  = '';
			if ( '' !== self::promotes( $z ) && ! $same( $z['promote'], $promoting ) ) {
				/* translators: 1: "In the Northtown focus zone", 2: a line of What we promote */
				$line = sprintf( __( '%1$s, which promotes %2$s', 'zorderz' ), $line, $z['promote'] );
				$des  = '' !== (string) $design ? ZRP_Signs::designs( true ) : array();
				if ( isset( $des[ $design ] ) && ! $same( $des[ $design ]['promotes'], $z['promote'] ) ) {
					foreach ( $des as $k => $d ) {
						if ( $same( $d['promotes'], $z['promote'] ) ) {
							$use = (string) $k;
							break;
						}
					}
				}
			}
			if ( $z['goal'] > 0 ) {
				$line .= ' · ' . self::goal_words( self::signs_out( $z ), $z['goal'] );
			}
			$out[] = array( 'zone' => $z['id'], 'kind' => 'focus', 'mark' => false, 'use_design' => $use, 'line' => $line . '.' );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ My next */

	/**
	 * A focus zone with a sign goal, below it: a next step for its owner; for a team zone, for the admin tier and whoever drew
	 * it, not for everyone. Booked signs count toward the goal. At most three, the furthest below first. The button opens
	 * Place yard signs on the zone for as many as it is short, which books a drop for a day (never a log, so a nudge read
	 * away from the place leaves nothing unproven); without that finder it opens the zone on the map.
	 */
	public static function goal_items( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! zrp_user_can_use( $uid ) ) {
			return array();
		}
		$admin = zrp_user_is_admin( $uid );
		$due   = array();
		foreach ( self::visible( $uid ) as $z ) {
			if ( 'focus' !== $z['kind'] || $z['goal'] <= 0 || ( $z['team'] && ! $admin && $z['user_id'] !== $uid ) ) {
				continue;
			}
			$n = self::signs_out( $z );
			$b = self::planned_in( $z );
			if ( $n + $b < $z['goal'] ) {
				$due[] = array( 'z' => $z, 'out' => $n, 'booked' => $b, 'short' => $z['goal'] - $n - $b );
			}
		}
		usort( $due, function ( $a, $b ) { return ( $b['short'] <=> $a['short'] ) ?: $b['z']['id'] <=> $a['z']['id']; } );
		$now    = ZRP_Mkt::now();
		$finder = class_exists( 'ZRP_Sign_Find' ) && ZRP_Sign_Find::ready();
		$items  = array();
		foreach ( array_slice( $due, 0, 3 ) as $d ) {
			$z = $d['z'];
			/* translators: 1: the zone's name, 2: "2 of 6 signs out" */
			$label = sprintf( __( '%1$s: %2$s', 'zorderz' ), $z['name'], self::goal_words( $d['out'], $z['goal'] ) );
			if ( $d['booked'] ) {
				/* translators: 1: "Northtown: 2 of 6 signs out", 2: how many more are booked */
				$label = sprintf( __( '%1$s, %2$d booked', 'zorderz' ), $label, $d['booked'] );
			}
			$why = $z['team']
				/* translators: %d: the zone's sign goal */
				? sprintf( _n( 'Keep %d yard sign out in this team focus zone', 'Keep %d yard signs out in this team focus zone', $z['goal'], 'zorderz' ), $z['goal'] )
				/* translators: %d: the zone's sign goal */
				: sprintf( _n( 'Keep %d yard sign out in this focus zone', 'Keep %d yard signs out in this focus zone', $z['goal'], 'zorderz' ), $z['goal'] );
			$items[] = array(
				'key'     => 'zone:' . $z['id'],
				'step'    => 'zone_goal',
				'kind'    => 'marketing',
				'label'   => ZRP_Mkt::cap( $label, 200 ),
				'why'     => ZRP_Mkt::cap( $why . ( '' !== self::promotes( $z ) ? ' · ' . $z['promote'] : '' ), 200 ),
				'when'    => ZRP_Mkt::utc( $now ),   // UTC, as every "when" on My next
				'due_by'  => ZRP_Mkt::local( $now, 'Y-m-d' ),
				'overdue' => false,
				/* translators: %s: the zone's name */
				'project' => array( 'id' => '', 'code' => ZRP_Mkt::cap( $z['name'], 120 ), 'customer' => ZRP_Mkt::cap( sprintf( __( 'Zone: %s', 'zorderz' ), $z['name'] ), 120 ), 'city' => ZRP_Mkt::cap( $z['city'], 120 ) ),
				'cut_by'  => '',
				'start'   => $finder
					/* translators: %d: how many signs to place */
					? array( 'app' => ZRP_Mkt::APP, 'options' => array( 'zone' => $z['id'], 'signs' => $d['short'] ), 'label' => sprintf( __( 'Place %d', 'zorderz' ), $d['short'] ) )
					: array( 'app' => ZRP_Mkt::APP, 'options' => array( 'zone' => $z['id'] ), 'label' => __( 'Open the zone', 'zorderz' ) ),
			);
		}
		return $items;
	}

	/* ------------------------------------------------------------------ REST */

	/** $may: the app's own permission (signed in, holds the app, never the shared device or an account in Privacy View). */
	public static function routes( $may ) {
		$add = function ( $path, $method, $cb ) use ( $may ) {
			register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . $path, array( 'methods' => $method, 'callback' => array( __CLASS__, $cb ), 'permission_callback' => $may ) );
		};
		$add( '/zones', 'GET', 'rest_list' );
		$add( '/zones', 'POST', 'rest_create' );
		$add( '/zones/name', 'POST', 'rest_name' );
		$add( '/zones/(?P<id>\d+)', 'POST', 'rest_update' );
		$add( '/zones/(?P<id>\d+)/delete', 'POST', 'rest_delete' );
		$add( '/zones/(?P<id>\d+)/undo', 'POST', 'rest_undo' );
	}

	private static function need_ready() {
		return self::ready() ? null : self::err( 'not_ready', __( 'Zones need the Route Planner\'s tables updated: open the app again in a moment.', 'zorderz' ), 503 );
	}

	private static function gone() { return self::err( 'not_found', __( 'That zone is not there.', 'zorderz' ), 404 ); }
	private static function not_kept() { return self::err( 'db', __( 'The zone could not be saved just now.', 'zorderz' ), 500 ); }

	/** Counts one more against a person's limit for the hour or the day; the error to send when it is used up. */
	private static function count_up( $key, $max, $keep, $words ) {
		$n = (int) get_transient( $key );
		if ( $n >= $max ) {
			return self::err( 'enough', $words, 429 );
		}
		set_transient( $key, $n + 1, $keep );
		return null;
	}

	/** An hour's drafts for a person: a finger draws a few a minute at most; a script would ask for the roads each time. */
	private static function name_room( $uid ) {
		return self::count_up( 'zrp_zone_n_' . (int) $uid . '_' . gmdate( 'YmdH', ZRP_Mkt::now() ), self::MAX_NAMES, HOUR_IN_SECONDS, __( 'That is a lot of drawing for one hour. Try again in a few minutes.', 'zorderz' ) );
	}

	/** A day's writes for a person: a stuck button never fills the table. */
	private static function spend( $uid ) {
		return self::count_up( 'zrp_zone_w_' . (int) $uid . '_' . gmdate( 'Ymd', ZRP_Mkt::now() ), self::MAX_WRITES, DAY_IN_SECONDS, __( 'That is a lot of zone changes for one day. Try again tomorrow.', 'zorderz' ) );
	}

	/**
	 * Room for one more live zone: among the team's, or a person's own. Every way a zone becomes live asks it: drawing one,
	 * Undo, and a change between the team's and someone's own.
	 */
	private static function room( $team, $owner, $uid ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table name from t(); the one value is a placeholder
		$have = $team
			? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::t() . " WHERE deleted_at IS NULL AND scope = 'team'" )
			: (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t() . " WHERE deleted_at IS NULL AND scope = 'mine' AND user_id = %d", (int) $owner ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( $have < ( $team ? self::MAX_TEAM : self::MAX_MINE ) ) {
			return null;
		}
		if ( $team ) {
			/* translators: %d: how many zones the team may keep */
			return self::err( 'enough', sprintf( __( 'The team has %d zones: remove one first.', 'zorderz' ), self::MAX_TEAM ), 409 );
		}
		/* translators: %d: how many zones a person may keep */
		return self::err( 'enough', sprintf( (int) $owner === (int) $uid ? __( 'You have %d zones: remove one first.', 'zorderz' ) : __( 'That person has %d zones of their own: remove one first.', 'zorderz' ), self::MAX_MINE ), 409 );
	}

	private static function flag( $v ) {
		return is_bool( $v ) ? $v : in_array( strtolower( trim( (string) $v ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/** A line of text as a request sends it: one line, at most $max characters. */
	private static function line( $v, $max ) {
		return mb_substr( trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ) ) ), 0, $max );
	}

	/**
	 * The fields a request sets, checked: the name, the kind, what it promotes (only from What we promote; the one it has
	 * stays allowed after it leaves the list), a sign goal and a note. A keep-out zone promotes nothing and has no goal.
	 * $cur: the zone being changed (a field not sent keeps its value); null for a new one.
	 */
	private static function fields( WP_REST_Request $req, $cur ) {
		$f    = array();
		$name = $req->get_param( 'name' );
		if ( null !== $name ) {
			$f['name'] = self::line( $name, self::NAME_LEN );
			if ( '' === $f['name'] && $cur ) {
				return self::err( 'name', __( 'Give the zone a name.', 'zorderz' ) );
			}
		}
		$kind = $req->get_param( 'kind' );
		if ( null !== $kind ) {
			$f['kind'] = sanitize_key( is_scalar( $kind ) ? (string) $kind : '' );
			if ( ! in_array( $f['kind'], self::KINDS, true ) ) {
				return self::err( 'kind', __( 'Focus here or Keep out?', 'zorderz' ) );
			}
		} elseif ( ! $cur ) {
			$f['kind'] = 'focus';
		}
		$pr = $req->get_param( 'promote' );
		if ( null !== $pr ) {
			$f['promote'] = trim( sanitize_text_field( is_scalar( $pr ) ? (string) $pr : '' ) );
			if ( '' !== $f['promote'] && ! in_array( $f['promote'], ZRP_Mkt::promote(), true ) && ! ( $cur && $f['promote'] === $cur['promote'] ) ) {
				return self::err( 'promote', __( 'Pick what it promotes from What we promote.', 'zorderz' ) );
			}
		}
		$goal = $req->get_param( 'goal' );
		if ( null !== $goal && '' !== $goal ) {
			if ( ! is_numeric( $goal ) || (float) $goal < 0 || (float) $goal > self::GOAL_MAX || (float) $goal !== floor( (float) $goal ) ) {
				/* translators: %d: the highest goal allowed */
				return self::err( 'goal', sprintf( __( 'A sign goal is a whole number from 0 to %d.', 'zorderz' ), self::GOAL_MAX ) );
			}
			$f['goal'] = (int) $goal;
		}
		$note = $req->get_param( 'note' );
		if ( null !== $note ) {
			$f['note'] = self::line( $note, self::NOTE_LEN );
		}
		if ( 'keepout' === ( $f['kind'] ?? ( $cur ? $cur['kind'] : 'focus' ) ) ) {
			$f['promote'] = '';
			$f['goal']    = 0;
		}
		return $f;
	}

	/** "Example Rd area, Sampletown" from the road nearest a zone's middle; "Sampletown zone"; "New zone". */
	public static function name_from( array $w ) {
		$street = trim( explode( ' & ', (string) ( $w['where'] ?? '' ) )[0] );
		$city   = trim( (string) ( $w['city'] ?? '' ) );
		if ( '' !== $street ) {
			/* translators: 1: a street, 2: a town */
			$name = '' !== $city ? sprintf( __( '%1$s area, %2$s', 'zorderz' ), $street, $city ) : sprintf( __( '%s area', 'zorderz' ), $street );
		} else {
			/* translators: %s: a town */
			$name = '' !== $city ? sprintf( __( '%s zone', 'zorderz' ), $city ) : __( 'New zone', 'zorderz' );
		}
		return mb_substr( $name, 0, self::NAME_LEN );
	}

	private static function where_mid( array $g, $uid ) { return ZRP_Mkt::where_at( $g['center'][0], $g['center'][1], (int) $uid ); }

	/** A shape as the table keeps it, with the town at its middle ($w: where_mid()). */
	private static function shape_row( array $g, array $w ) {
		return array(
			'poly'    => wp_json_encode( $g['poly'] ),
			'xmin'    => $g['box']['xmin'],
			'ymin'    => $g['box']['ymin'],
			'xmax'    => $g['box']['xmax'],
			'ymax'    => $g['box']['ymax'],
			'area_m2' => $g['area_m2'],
			'city'    => mb_substr( (string) ( $w['city'] ?? '' ), 0, 60 ),
		);
	}

	/**
	 * What stands out now, as dots for the zones map: the trailers parked and the yard signs out (proven by their photos) of
	 * the logs this person may see (their own; the admin tier everyone's). A point and a kind only: never a name, a time or a
	 * photo. At most 400.
	 */
	public static function pins( $uid ) {
		global $wpdb;
		$out = array();
		$ids = array();
		foreach ( ZRP_Mkt::rows_for( (int) $uid, 1, false ) as $p ) {
			if ( 'out' !== (string) $p['state'] ) {
				continue;
			}
			if ( 'signs' === (string) $p['kind'] ) {
				$ids[] = (int) $p['id'];
			} elseif ( ! empty( $p['start_ok'] ) && empty( $p['end_logged_at'] ) && is_numeric( $p['lat'] ) && is_numeric( $p['lng'] ) ) {
				$out[] = array( 'k' => 'trailer', 'p' => array( round( (float) $p['lat'], 5 ), round( (float) $p['lng'], 5 ) ) );
			}
		}
		$ids = array_slice( $ids, 0, 300 );
		if ( $ids ) {
			$in   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT lat, lng FROM {$wpdb->prefix}zrp_signs WHERE state = 'out' AND proof_ok = 1 AND placement_id IN ( {$in} )", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table name is $wpdb->prefix plus a constant; $in is only "%d" placeholders, one per id
			foreach ( is_array( $rows ) ? $rows : array() as $r ) {
				if ( is_numeric( $r['lat'] ) && is_numeric( $r['lng'] ) ) {
					$out[] = array( 'k' => 'sign', 'p' => array( round( (float) $r['lat'], 5 ), round( (float) $r['lng'], 5 ) ) );
				}
			}
		}
		return array_slice( $out, 0, 400 );
	}

	/** Where the zones map opens: around every zone; else around this person's own logs of the last 30 days; else null. */
	public static function view_box( array $zs, $uid ) {
		$pts = array();
		foreach ( $zs as $z ) {
			$pts[] = array( $z['box']['ymin'], $z['box']['xmin'] );
			$pts[] = array( $z['box']['ymax'], $z['box']['xmax'] );
		}
		foreach ( $pts ? array() : ZRP_Mkt::rows_for( (int) $uid, 30, true ) as $p ) {
			foreach ( array( array( 'lat', 'lng' ), array( 'plan_lat', 'plan_lng' ) ) as $at ) {
				if ( is_numeric( $p[ $at[0] ] ?? null ) && is_numeric( $p[ $at[1] ] ?? null ) ) {
					$pts[] = array( (float) $p[ $at[0] ], (float) $p[ $at[1] ] );
					break;
				}
			}
		}
		return $pts ? self::box_of( $pts ) : null;
	}

	/** An answer to a write: the zone as it is now, the line to say, and the front's big buttons as they read now. */
	private static function done( $z, $uid, $line ) {
		return rest_ensure_response( array( 'ok' => true, 'zone' => self::out( $z, $uid, true ), 'line' => $line ) + self::fronts( $uid ) );
	}

	public static function rest_list( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$e   = self::need_ready();
		if ( $e ) {
			return $e;
		}
		$zs = self::visible( $uid );
		return rest_ensure_response( array(
			'ok'       => true,
			'zones'    => array_map( function ( $z ) use ( $uid ) { return self::out( $z, $uid, true ); }, $zs ),
			'view'     => self::view_box( $zs, $uid ),
			'pins'     => self::pins( $uid ),
			'may_team' => zrp_user_is_admin( $uid ),
			'promotes' => ZRP_Mkt::promote(),
			'removed'  => self::removed_by( $uid ),
			'limits'   => array( 'mine' => self::MAX_MINE, 'team' => self::MAX_TEAM, 'goal' => self::GOAL_MAX, 'name' => self::NAME_LEN, 'note' => self::NOTE_LEN, 'undo_s' => self::UNDO_S ),
		) + self::fronts( $uid ) );
	}

	/** The shape Save will keep, so the page draws that as the draft; and, unless shape_only, a name to start from. */
	public static function rest_name( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$e   = self::name_room( $uid );
		if ( $e ) {
			return $e;
		}
		$g = self::clean( $req->get_param( 'poly' ), $req->get_param( 'mpp' ) );
		if ( is_wp_error( $g ) ) {
			return $g;
		}
		$out = array( 'ok' => true, 'poly' => $g['poly'], 'size' => self::size_words( $g['area_m2'] ) );
		if ( ! self::flag( $req->get_param( 'shape_only' ) ) ) {
			$w    = self::where_mid( $g, $uid );
			$out += array( 'name' => self::name_from( $w ), 'city' => (string) ( $w['city'] ?? '' ) );
		}
		return rest_ensure_response( $out );
	}

	public static function rest_create( WP_REST_Request $req ) {
		global $wpdb;
		$uid  = get_current_user_id();
		$team = self::flag( $req->get_param( 'team' ) );
		$e    = self::need_ready();
		if ( ! $e && $team && ! zrp_user_is_admin( $uid ) ) {
			$e = self::err( 'team', __( 'Team zones are drawn by owners and administrators. Save it as your own instead.', 'zorderz' ), 403 );
		}
		$f = $e ? $e : self::fields( $req, null );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		$e = self::room( $team, $uid, $uid );
		$e = $e ? $e : self::spend( $uid );   // counted before the shape is checked or the roads are read
		if ( $e ) {
			return $e;
		}
		$g = self::clean( $req->get_param( 'poly' ), $req->get_param( 'mpp' ) );
		if ( is_wp_error( $g ) ) {
			return $g;
		}
		$w   = self::where_mid( $g, $uid );
		$now = ZRP_Mkt::utc();
		$ok  = $wpdb->insert( self::t(), array(
			'name'       => '' !== ( $f['name'] ?? '' ) ? $f['name'] : self::name_from( $w ),
			'kind'       => $f['kind'],
			'scope'      => $team ? 'team' : 'mine',
			'user_id'    => (int) $uid,
			'promote'    => (string) ( $f['promote'] ?? '' ),
			'goal'       => (int) ( $f['goal'] ?? 0 ),
			'note'       => (string) ( $f['note'] ?? '' ),
			'created_at' => $now,
			'updated_at' => $now,
			'updated_by' => (int) $uid,
		) + self::shape_row( $g, $w ) );
		self::flush();
		$z = $ok ? self::get( (int) $wpdb->insert_id ) : null;
		return $z ? self::done( $z, $uid, self::saved_line( $z ) ) : self::not_kept();
	}

	/** A live zone this person sees, by the route's id; else the error to send. */
	private static function seen( WP_REST_Request $req, $uid ) {
		$z = self::get( (int) $req->get_param( 'id' ) );
		return $z && null === $z['deleted_at'] && ( $z['team'] || $z['user_id'] === (int) $uid ) ? $z : self::gone();
	}

	public static function rest_update( WP_REST_Request $req ) {
		global $wpdb;
		$uid = get_current_user_id();
		$e   = self::need_ready();
		$z   = $e ? $e : self::seen( $req, $uid );
		if ( is_wp_error( $z ) ) {
			return $z;
		}
		if ( ! self::may_edit( $z, $uid ) ) {
			return self::err( 'team', __( 'Team zones are changed by owners and administrators.', 'zorderz' ), 403 );
		}
		$d = self::fields( $req, $z );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$team = null === $req->get_param( 'team' ) ? $z['team'] : self::flag( $req->get_param( 'team' ) );
		if ( $team !== $z['team'] ) {
			if ( ! zrp_user_is_admin( $uid ) ) {
				return self::err( 'team', __( 'Team zones are drawn by owners and administrators.', 'zorderz' ), 403 );
			}
			$e = self::room( $team, $uid, $uid );
			if ( $e ) {
				return $e;
			}
			$d['scope'] = $team ? 'team' : 'mine';
			if ( ! $team ) {
				$d['user_id'] = (int) $uid;   // a team zone made someone's own becomes the person's who changed it
			}
		}
		$poly = $req->get_param( 'poly' );
		if ( ! $d && null === $poly ) {
			return self::done( $z, $uid, '' );
		}
		$e = self::spend( $uid );   // counted, and the team checked, before a new shape is checked or the roads are read
		if ( $e ) {
			return $e;
		}
		if ( null !== $poly ) {
			$g = self::clean( $poly, $req->get_param( 'mpp' ) );
			if ( is_wp_error( $g ) ) {
				return $g;
			}
			$d += self::shape_row( $g, self::where_mid( $g, $uid ) );
		}
		$d['updated_at'] = ZRP_Mkt::utc();
		$d['updated_by'] = (int) $uid;
		if ( false === $wpdb->update( self::t(), $d, array( 'id' => $z['id'] ) ) ) {
			return self::not_kept();
		}
		self::flush();
		$z = self::get( $z['id'] );
		return $z ? self::done( $z, $uid, self::saved_line( $z ) ) : self::gone();
	}

	/** Kept with who and when, so Undo can bring it back. False when the table took no write. */
	private static function take_away( array $z, $uid ) {
		global $wpdb;
		$ok = $wpdb->update( self::t(), array( 'deleted_at' => ZRP_Mkt::utc(), 'deleted_by' => (int) $uid ), array( 'id' => $z['id'] ) );
		self::flush();
		return false !== $ok;
	}

	public static function rest_delete( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$e   = self::need_ready();
		$z   = $e ? $e : self::seen( $req, $uid );
		if ( is_wp_error( $z ) ) {
			return $z;
		}
		if ( ! self::may_edit( $z, $uid ) ) {
			return self::err( 'team', __( 'Team zones are removed by owners and administrators.', 'zorderz' ), 403 );
		}
		$e = self::spend( $uid );
		if ( $e ) {
			return $e;
		}
		if ( ! self::take_away( $z, $uid ) ) {
			return self::not_kept();
		}
		/* translators: %s: the zone's name */
		return rest_ensure_response( array( 'ok' => true, 'id' => $z['id'], 'name' => $z['name'], 'undo_s' => self::UNDO_S, 'line' => sprintf( __( 'Removed: %s.', 'zorderz' ), $z['name'] ) ) + self::fronts( $uid ) );
	}

	public static function rest_undo( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$z   = self::undo( (int) $req->get_param( 'id' ), $uid );
		/* translators: %s: the zone's name */
		return is_wp_error( $z ) ? $z : self::done( $z, $uid, sprintf( __( 'Back: %s.', 'zorderz' ), $z['name'] ) );
	}

	/**
	 * Undo a removal, within 15 minutes, by whoever removed it or the admin tier (an owner who removed someone's own zone in
	 * Settings can bring it back), and only while there is room for it. Someone else is told only about a zone they could
	 * see. An Undo is a write: it counts toward the day's.
	 *
	 * @return array|WP_Error the zone, live again
	 */
	public static function undo( $id, $uid ) {
		global $wpdb;
		$uid = (int) $uid;
		$e   = self::need_ready();
		if ( $e ) {
			return $e;
		}
		$z     = zrp_user_can_use( $uid ) ? self::get( (int) $id ) : null;   // never the shared device, Privacy View or anyone without the app
		$admin = $z && zrp_user_is_admin( $uid );
		$sees  = $z && ( $z['team'] || $z['user_id'] === $uid );
		if ( ! $z ) {
			return self::gone();
		}
		if ( null === $z['deleted_at'] ) {
			/* translators: %s: the zone's name */
			return $sees || $admin ? self::err( 'back', sprintf( __( 'Already back: %s.', 'zorderz' ), $z['name'] ), 409 ) : self::gone();   // Undo pressed twice, or a page reloaded
		}
		if ( $z['deleted_by'] !== $uid && ! $admin ) {
			return $sees ? self::err( 'not_yours', __( 'Only the person who removed it brings it back.', 'zorderz' ), 403 ) : self::gone();
		}
		if ( ZRP_Mkt::now() - ZRP_Mkt::ts( $z['deleted_at'] ) > self::UNDO_S ) {
			return self::err( 'late', __( 'Too late to undo: draw it again.', 'zorderz' ), 409 );
		}
		$e = self::room( $z['team'], $z['user_id'], $uid );
		$e = $e ? $e : self::spend( $uid );
		if ( $e ) {
			return $e;
		}
		$ok = $wpdb->update( self::t(), array( 'deleted_at' => null, 'deleted_by' => null ), array( 'id' => $z['id'] ) );
		self::flush();
		if ( false === $ok ) {
			return self::not_kept();
		}
		$z = self::get( $z['id'] );
		return $z ? $z : self::gone();
	}

	/** What this person removed in the last 15 minutes, for the list's Undo: [ { id, name, left_s } ], newest first. */
	public static function removed_by( $uid ) {
		global $wpdb;
		if ( ! self::ready() || (int) $uid <= 0 ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, deleted_at FROM ' . self::t() . ' WHERE deleted_by = %d AND deleted_at IS NOT NULL AND deleted_at >= %s ORDER BY deleted_at DESC, id DESC LIMIT 5', (int) $uid, ZRP_Mkt::utc( ZRP_Mkt::now() - self::UNDO_S ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t(); every value is a placeholder
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$left = self::UNDO_S - ( ZRP_Mkt::now() - ZRP_Mkt::ts( $r['deleted_at'] ) );
			if ( $left > 0 ) {
				$out[] = array( 'id' => (int) $r['id'], 'name' => (string) $r['name'], 'left_s' => (int) $left );
			}
		}
		return $out;
	}

	/** The words on the front's two big buttons as they are now: a zone they name may be gone or renamed, so every answer sends them. */
	private static function fronts( $uid ) {
		$says = function ( $class ) use ( $uid ) { return class_exists( $class ) && method_exists( $class, 'front_says' ) ? (string) $class::front_says( (int) $uid ) : ''; };
		return array( 'says' => $says( 'ZRP_Trailer' ), 'yard' => $says( 'ZRP_Sign_Find' ) );
	}

	/**
	 * Settings: the admin tier removes anyone's zone (kept, with who and when).
	 *
	 * @return array|WP_Error the zone as it was
	 */
	public static function remove( $id, $uid ) {
		$z = self::get( (int) $id );
		if ( ! $z || null !== $z['deleted_at'] ) {
			return self::gone();
		}
		if ( ! zrp_user_is_admin( (int) $uid ) ) {
			return self::err( 'admin', __( 'Owners and administrators remove zones here.', 'zorderz' ), 403 );
		}
		return self::take_away( $z, $uid ) ? $z : self::not_kept();
	}

	/* ------------------------------------------------------------------ the registry's read verb */

	public static function register_verb( $caps ) {
		$caps               = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = self::descriptor();
		return $caps;
	}

	public static function descriptor() {
		return array(
			'verb'          => self::VERB,
			'provider'      => 'route-planner',
			'app'           => ZRP_APP_ID,
			'tier'          => 'viewer',
			'needs_app'     => false,   // Doorhangers may ask for someone who does not hold the Route Planner; it answers their zones only
			'callback'      => array( __CLASS__, 'from_capability' ),
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'summary'       => 'The areas the asker\'s searches use, drawn on the Route Planner\'s map: the team\'s and the asker\'s own, '
				. 'each Focus here or Keep out, with what to promote there and a sign goal. Shapes only: never a person, a customer '
				. 'or anyone\'s work. Never the shared device or Privacy View. A point is inside a zone when its shape winds round it (the '
				. 'nonzero rule: a shape drawn past its start or twice round has no holes), or within 30 m of its line.',
		);
	}

	private static function no( $why, $msg ) {
		return array( 'success' => false, 'verb' => self::VERB, 'message' => $msg, 'denied' => true, 'reason' => $why );
	}

	/** { box: { xmin, ymin, xmax, ymax } } is optional: only the zones that meet it. */
	public static function from_capability( array $args ) {
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( ! empty( $args['is_kiosk'] ) || zrp_is_kiosk( $uid ) ) {
			return self::no( 'kiosk', __( 'Zones are not on the shared device.', 'zorderz' ) );
		}
		if ( $uid <= 0 ) {
			return self::no( 'signed_out', __( 'Sign in first.', 'zorderz' ) );
		}
		if ( zrp_is_privacy_view( $uid ) ) {
			return self::no( 'privacy_view', __( 'Zones are not shown in Privacy View.', 'zorderz' ) );
		}
		if ( class_exists( 'ZDZ_Capabilities' ) && method_exists( 'ZDZ_Capabilities', 'tier_of' ) && '' === ZDZ_Capabilities::tier_of( $uid ) ) {
			return self::no( 'no_tier', __( 'Zones are for the people who use the app.', 'zorderz' ) );   // the registry refuses first; this says it too
		}
		$zs  = self::visible( $uid );
		$box = $args['box'] ?? ( $args['envelope'] ?? null );
		if ( is_array( $box ) && 4 === count( array_filter( array( $box['xmin'] ?? null, $box['ymin'] ?? null, $box['xmax'] ?? null, $box['ymax'] ?? null ), 'is_numeric' ) ) ) {
			$near = array_column( self::overlay( $zs, array( array_map( 'floatval', $box ) ) ), 'id' );
			$zs   = array_values( array_filter( $zs, function ( $z ) use ( $near ) { return in_array( $z['id'], $near, true ); } ) );
		}
		return array(
			'success' => true,
			'verb'    => self::VERB,
			'zones'   => array_map( function ( $z ) {
				return array( 'id' => $z['id'], 'name' => $z['name'], 'kind' => $z['kind'], 'team' => $z['team'], 'poly' => $z['poly'], 'box' => $z['box'], 'promote' => self::promotes( $z ), 'goal' => $z['goal'] );
			}, $zs ),
		);
	}
}
