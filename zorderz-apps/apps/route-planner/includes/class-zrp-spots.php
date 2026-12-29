<?php
/**
 * ZRP_Spots -- the spot finder, pure: road segments with home counts in, candidate spots out. Every number it gives comes
 * from the map's own roads and counts (doorhangers.area_roads), so a card can say where each came from.
 *
 *   1  EXITS       where a neighbourhood street meets a major road; exits within SAME_ENTRANCE_M of each other are one entrance
 *   2  WHO PASSES  one shortest-path tree grown from the exits over the neighbourhood's streets. A street's homes leave by
 *                  whichever end is nearer an exit, and a segment's count is the homes whose way out runs over it, with the
 *                  subdivisions among them: the core street that leads to all of them is the segment with the most
 *   3  SCHOOLS     for each school, the homes whose way TO it runs over each segment (a tree grown from the school)
 *   4  CANDIDATES  public streets on the tree with MIN_HOMES or more passing, led by a real entrance
 *   5  THE SPOT    place(): a point at the curb, clear of the corners at both ends, on one side of the street
 *
 * What kind of road a segment is comes as `kind`, from the closed list every map is read into; a region's own codes are
 * never read here. A street whose kind the map does not say carries its homes out, but is never offered as a place to
 * stand: it may be a private one. Distances are metres on a local flat projection (good to well under 1 % across a few
 * kilometres).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Spots {

	const MAJOR           = array( 'freeway', 'highway', 'major', 'ramp' );
	const DRIVE           = array( 'collector', 'local', 'unpaved', 'private', 'alley', '' );   // a home's way to a major road; '' = the map does not say
	const CURB            = array( 'collector', 'local' );   // public streets a trailer may stand on
	const TRAILER_M       = 6.0;     // the least length kept for the trailer with its tongue
	const MIN_HOMES       = 40;      // fewer passing than this is not worth a sign
	const ENTRANCE_M      = 600;     // by road from an entrance: "at the entrance" when entrances were asked for
	const SAME_ENTRANCE_M = 150;     // exits this close are one entrance
	const SCHOOL_M        = 800;     // a school this close (straight line) speaks for a spot
	const SCHOOL_HOMES_M  = 1600;    // homes this close to a school are its families, roughly
	const CURB_M          = 6.0;     // from the centre line to where the trailer stands
	/* A corner is kept clear from the cross street's edge, not its centre line. Half a street's width, by its kind: an
	   estimate, because a road map gives no width. */
	const HALF_WIDTH      = array( 'freeway' => 20.0, 'highway' => 20.0, 'ramp' => 20.0, 'major' => 15.0, 'collector' => 9.0 );
	const HALF_LOCAL      = 6.0;
	const LOOK_M          = 120.0;   // how far behind and ahead of a segment its corners are looked for
	const MAX_CANDIDATES  = 40;      // per area, best first
	const FT              = 0.3048;

	/** The trailer a spot must fit, in metres: the longest one the business entered, never under TRAILER_M. */
	public static function trailer_m() {
		return class_exists( 'ZRP_Mkt' ) ? max( self::TRAILER_M, (float) ZRP_Mkt::longest_m() ) : self::TRAILER_M;
	}

	/** Is a segment a major road: by its kind, or, where the map does not say the kind, one that is hard to cross? */
	public static function is_major( array $s ) {
		$kind = (string) ( $s['kind'] ?? '' );
		return in_array( $kind, self::MAJOR, true ) || ( '' === $kind && ! empty( $s['busy'] ) );
	}

	/* ------------------------------------------------------------------ geometry */

	/** Metres between two [ lat, lng ] points. */
	public static function dist( $a, $b ) {
		$x = ( $b[1] - $a[1] ) * cos( deg2rad( ( $a[0] + $b[0] ) / 2 ) ) * 111320.0;
		$y = ( $b[0] - $a[0] ) * 110540.0;
		return sqrt( $x * $x + $y * $y );
	}

	public static function path_len( array $path ) {
		$l = 0.0;
		for ( $i = 1, $n = count( $path ); $i < $n; $i++ ) {
			$l += self::dist( $path[ $i - 1 ], $path[ $i ] );
		}
		return $l;
	}

	/** The point $d metres along a path, and the unit direction (east, north) of travel there. */
	public static function along( array $path, $d ) {
		$n = count( $path );
		for ( $i = 1; $i < $n; $i++ ) {
			$seg = self::dist( $path[ $i - 1 ], $path[ $i ] );
			if ( $seg <= 0 ) {
				continue;
			}
			if ( $d <= $seg || $i === $n - 1 ) {
				$t   = max( 0.0, min( 1.0, $d / $seg ) );
				$lat = $path[ $i - 1 ][0] + ( $path[ $i ][0] - $path[ $i - 1 ][0] ) * $t;
				$lng = $path[ $i - 1 ][1] + ( $path[ $i ][1] - $path[ $i - 1 ][1] ) * $t;
				$dx  = ( $path[ $i ][1] - $path[ $i - 1 ][1] ) * cos( deg2rad( $lat ) ) * 111320.0;
				$dy  = ( $path[ $i ][0] - $path[ $i - 1 ][0] ) * 110540.0;
				$m   = sqrt( $dx * $dx + $dy * $dy ) ?: 1.0;
				return array( array( $lat, $lng ), array( $dx / $m, $dy / $m ) );
			}
			$d -= $seg;
		}
		return array( $path[ $n - 1 ], array( 0.0, 1.0 ) );
	}

	/** A point moved $east metres east and $north metres north. */
	public static function offset( $p, $east, $north ) {
		return array( round( $p[0] + $north / 110540.0, 7 ), round( $p[1] + $east / ( 111320.0 * cos( deg2rad( $p[0] ) ) ), 7 ) );
	}

	/** north, east, south or west, for a direction (east, north). */
	public static function compass( $e, $n ) {
		$a = fmod( rad2deg( atan2( $e, $n ) ) + 360, 360 );
		return $a < 45 || $a >= 315 ? 'north' : ( $a < 135 ? 'east' : ( $a < 225 ? 'south' : 'west' ) );
	}

	/* ------------------------------------------------------------------ the graph and its exits */

	/**
	 * Segments as doorhangers.area_roads sends them -> nodes (id => point, edges), edges (id => fields) and the homes of
	 * loops (node id => homes: a court drawn as one loop from its node back to it, whose homes leave by that node). A
	 * segment with no node ids, a broken line, or a kind nobody drives on (a walkway, an unbuilt street) is left out.
	 */
	public static function graph( array $segments ) {
		$g = array( 'nodes' => array(), 'edges' => array(), 'loops' => array() );
		foreach ( $segments as $s ) {
			if ( ! is_array( $s ) || empty( $s['id'] ) || ! isset( $s['fnode'], $s['tnode'] ) ) {
				continue;
			}
			$kind  = (string) ( $s['kind'] ?? '' );
			$major = self::is_major( $s );
			if ( ! $major && ! in_array( $kind, self::DRIVE, true ) ) {
				continue;
			}
			$f     = (int) $s['fnode'];
			$t     = (int) $s['tnode'];
			$homes = max( 0, (int) ( $s['homes'] ?? 0 ) );
			if ( $f === $t ) {
				if ( ! $major && $homes > 0 ) {
					$g['loops'][ $f ] = ( $g['loops'][ $f ] ?? 0 ) + $homes;
				}
				continue;
			}
			$path = array_values( array_filter( (array) ( $s['path'] ?? array() ), function ( $p ) { return is_array( $p ) && count( $p ) >= 2 && is_numeric( $p[0] ) && is_numeric( $p[1] ); } ) );
			if ( count( $path ) < 2 ) {
				continue;
			}
			$path = array_map( function ( $p ) { return array( (float) $p[0], (float) $p[1] ); }, $path );
			$id   = (int) $s['id'];
			$name = (string) ( $s['name'] ?? '' );
			$g['edges'][ $id ] = array(
				'id'    => $id,
				'name'  => $name,
				'key'   => (string) ( $s['key'] ?? '' ),
				'path'  => $path,
				'f'     => $f,
				't'     => $t,
				'len'   => max( 1.0, self::path_len( $path ) ),
				'kind'  => $kind,
				'major' => $major,
				'curb'  => ! $major && '' !== $name && in_array( $kind, self::CURB, true ),   // a street with no name cannot be said on a card, and is most often a service lane
				'homes' => $homes,
				'sub'   => isset( $s['subdivision'] ) && (int) $s['subdivision'] > 0 ? (int) $s['subdivision'] : 0,
				'left_jurisdiction'  => (string) ( $s['left_jurisdiction'] ?? '' ),
				'right_jurisdiction'  => (string) ( $s['right_jurisdiction'] ?? '' ),
				'speed' => isset( $s['speed'] ) ? (int) $s['speed'] : 0,
			);
			foreach ( array( array( $f, $path[0] ), array( $t, $path[ count( $path ) - 1 ] ) ) as $nd ) {
				if ( ! isset( $g['nodes'][ $nd[0] ] ) ) {
					$g['nodes'][ $nd[0] ] = array( 'p' => $nd[1], 'edges' => array() );
				}
				$g['nodes'][ $nd[0] ]['edges'][] = $id;
			}
		}
		return $g;
	}

	/** Nodes where a neighbourhood street meets a major road, each with its entrance id (exits close together share one). */
	public static function exits( array $g ) {
		$ex = array();
		foreach ( $g['nodes'] as $nid => $n ) {
			$maj = false;
			$drv = false;
			foreach ( $n['edges'] as $e ) {
				if ( $g['edges'][ $e ]['major'] ) {
					$maj = true;
				} else {
					$drv = true;
				}
			}
			if ( $maj && $drv ) {
				$ex[ $nid ] = $nid;
			}
		}
		// a divided entrance or the two legs of a turn is one entrance; the lowest node id names it
		$ids = array_keys( $ex );
		sort( $ids );
		foreach ( $ids as $i => $a ) {
			foreach ( array_slice( $ids, $i + 1 ) as $b ) {
				if ( self::dist( $g['nodes'][ $a ]['p'], $g['nodes'][ $b ]['p'] ) <= self::SAME_ENTRANCE_M ) {
					$ra   = $ex[ $a ];
					$rb   = $ex[ $b ];
					$keep = min( $ra, $rb );
					foreach ( $ex as $k => $v ) {
						if ( $v === $ra || $v === $rb ) {
							$ex[ $k ] = $keep;
						}
					}
				}
			}
		}
		return $ex;
	}

	/** Are two segments the same street, carried on? */
	private static function same_street( array $a, array $b ) { return '' !== $a['name'] && $a['name'] === $b['name']; }

	/**
	 * Half the width of the widest street that meets this one at a node, or 0 where nothing else meets it (a dead end, or
	 * the map splitting one street where nothing crosses).
	 */
	public static function half_width_at( array $g, $nid, $eid ) {
		$best = 0.0;
		foreach ( $g['nodes'][ $nid ]['edges'] ?? array() as $o ) {
			if ( $o !== $eid && ! self::same_street( $g['edges'][ $o ], $g['edges'][ $eid ] ) ) {
				$x    = $g['edges'][ $o ];
				$best = max( $best, self::HALF_WIDTH[ $x['kind'] ] ?? ( $x['major'] ? self::HALF_WIDTH['major'] : self::HALF_LOCAL ) );
			}
		}
		return $best;
	}

	/**
	 * The cross streets BEHIND a segment's entrance end, on the way back to the entrance, within LOOK_M: [ metres back,
	 * half-width ] each. A map breaks a street where nothing meets it, so a segment's near end is not always the corner; the
	 * trailer is measured from the real one, which can be a few metres further back.
	 */
	public static function corners_behind( array $g, array $tr, $p, $root ) {
		$out  = array();
		$x    = $p;
		$back = 0.0;
		for ( $i = 0; $i < 60 && $x !== $root && isset( $tr['via'][ $x ] ); $i++ ) {
			$ve    = $tr['via'][ $x ];
			$ed    = $g['edges'][ $ve ];
			$prev  = $ed['f'] === $x ? $ed['t'] : $ed['f'];
			$back += (float) $ed['len'];
			if ( $back > self::LOOK_M ) {
				break;
			}
			$w = self::half_width_at( $g, $prev, $ve );
			if ( $w > 0 ) {
				$out[] = array( round( $back, 2 ), $w );
			}
			$x = $prev;
		}
		return $out;
	}

	/**
	 * The cross streets AHEAD of a segment's far end, where the street only carries on through a break, within LOOK_M:
	 * [ metres on, half-width ] each. A real corner at the far end itself is the candidate's w_far.
	 */
	public static function corners_ahead( array $g, $u, $eid ) {
		$out  = array();
		$y    = $u;
		$prev = $eid;
		$fwd  = 0.0;
		for ( $i = 0; $i < 60; $i++ ) {
			$others = array_values( array_diff( (array) ( $g['nodes'][ $y ]['edges'] ?? array() ), array( $prev ) ) );
			if ( 1 !== count( $others ) ) {
				break;   // the street ends, or a real corner, counted where it stands
			}
			$ne   = $others[0];
			$ed   = $g['edges'][ $ne ];
			$z    = $ed['f'] === $y ? $ed['t'] : $ed['f'];
			$fwd += (float) $ed['len'];
			if ( $fwd > self::LOOK_M || $z === $u ) {
				break;
			}
			$w = self::half_width_at( $g, $z, $ne );
			if ( $w > 0 ) {
				$out[] = array( round( $fwd, 2 ), $w );
			}
			$y    = $z;
			$prev = $ne;
		}
		return $out;
	}

	/** The major road's name at an exit ("the entrance from Model Rd"); '' when it has none. */
	public static function major_at( array $g, $nid ) {
		foreach ( $g['nodes'][ $nid ]['edges'] ?? array() as $e ) {
			if ( $g['edges'][ $e ]['major'] && '' !== $g['edges'][ $e ]['name'] ) {
				return $g['edges'][ $e ]['name'];
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ who passes */

	/** Shortest paths from $sources (node => true) over the edges $ok( edge ) allows: dist, via (the edge toward the nearest source), root (that source). */
	public static function tree( array $g, array $sources, $ok ) {
		$dist = array();
		$via  = array();
		$root = array();
		$done = array();
		$q    = new SplPriorityQueue();
		foreach ( array_keys( $sources ) as $s ) {
			if ( isset( $g['nodes'][ $s ] ) ) {
				$dist[ $s ] = 0.0;
				$root[ $s ] = $s;
				$q->insert( $s, 0.0 );
			}
		}
		while ( ! $q->isEmpty() ) {
			$u = $q->extract();
			if ( isset( $done[ $u ] ) ) {
				continue;
			}
			$done[ $u ] = true;
			foreach ( $g['nodes'][ $u ]['edges'] as $eid ) {
				$e = $g['edges'][ $eid ];
				if ( ! $ok( $e ) ) {
					continue;
				}
				$v  = $e['f'] === $u ? $e['t'] : $e['f'];
				$nd = $dist[ $u ] + $e['len'];
				// two ways of one length: the lower edge id, so the same map always gives the same answer
				if ( ! isset( $done[ $v ] ) && ( ! isset( $dist[ $v ] ) || $nd < $dist[ $v ] - 1e-9 || ( abs( $nd - $dist[ $v ] ) <= 1e-9 && $eid < ( $via[ $v ] ?? PHP_INT_MAX ) ) ) ) {
					$dist[ $v ] = $nd;
					$via[ $v ]  = $eid;
					$root[ $v ] = $root[ $u ];
					$q->insert( $v, -$nd );
				}
			}
		}
		return array( 'dist' => $dist, 'via' => $via, 'root' => $root );
	}

	/**
	 * The homes whose way to the tree's sources runs over each tree edge. $homes_ok( edge ) says which edges' homes count;
	 * $by_sub: per subdivision too. Returns pass[ edge ] (the homes from beyond it, and its own that leave past its near
	 * end), subs[ edge ] (subdivision => homes) and sub_total (subdivision => homes).
	 */
	public static function flows( array $g, array $tr, $homes_ok, $by_sub = false ) {
		$dist  = $tr['dist'];
		$enter = array();
		$esub  = array();
		$own   = array();
		$tot   = array();
		foreach ( (array) ( $g['loops'] ?? array() ) as $nid => $h ) {
			if ( isset( $dist[ $nid ] ) ) {
				$enter[ $nid ] = ( $enter[ $nid ] ?? 0.0 ) + $h;
			}
		}
		foreach ( $g['edges'] as $eid => $e ) {
			if ( $e['homes'] <= 0 || $e['major'] || ! $homes_ok( $e ) ) {
				continue;
			}
			$a  = $e['f'];
			$b  = $e['t'];
			$ha = isset( $dist[ $a ] );
			$hb = isset( $dist[ $b ] );
			if ( ! $ha && ! $hb ) {
				continue;   // no way out seen in this box
			}
			$fa = $ha && $hb ? max( 0.0, min( 1.0, ( $e['len'] + $dist[ $b ] - $dist[ $a ] ) / ( 2 * $e['len'] ) ) ) : ( $ha ? 1.0 : 0.0 );
			$enter[ $a ] = ( $enter[ $a ] ?? 0.0 ) + $e['homes'] * $fa;
			$enter[ $b ] = ( $enter[ $b ] ?? 0.0 ) + $e['homes'] * ( 1 - $fa );
			$own[ $eid ] = array( $a => $e['homes'] * $fa, $b => $e['homes'] * ( 1 - $fa ) );
			if ( $by_sub && $e['sub'] ) {
				$s = $e['sub'];
				$tot[ $s ]        = ( $tot[ $s ] ?? 0 ) + $e['homes'];
				$esub[ $a ][ $s ] = ( $esub[ $a ][ $s ] ?? 0.0 ) + $e['homes'] * $fa;
				$esub[ $b ][ $s ] = ( $esub[ $b ][ $s ] ?? 0.0 ) + $e['homes'] * ( 1 - $fa );
			}
		}
		// farthest first: each node hands what reached it to its parent, over its tree edge
		$order = array_keys( $dist );
		usort( $order, function ( $x, $y ) use ( $dist ) { return $dist[ $y ] <=> $dist[ $x ] ?: $x <=> $y; } );
		$load = $enter;
		$lsub = $esub;
		$pass = array();
		$subs = array();
		foreach ( $order as $u ) {
			if ( ! isset( $tr['via'][ $u ] ) ) {
				continue;   // a source
			}
			$eid = $tr['via'][ $u ];
			$e   = $g['edges'][ $eid ];
			$p   = $e['f'] === $u ? $e['t'] : $e['f'];
			$up  = (float) ( $load[ $u ] ?? 0.0 );
			// past the end nearer the exit: everything from beyond u, and this street's own homes that leave by that end
			$pass[ $eid ] = $up + (float) ( $own[ $eid ][ $p ] ?? 0.0 );
			$load[ $p ]   = ( $load[ $p ] ?? 0.0 ) + $up;
			if ( $by_sub ) {
				$m            = $lsub[ $u ] ?? array();
				$subs[ $eid ] = $m;
				if ( $e['sub'] && isset( $own[ $eid ][ $p ] ) ) {
					$subs[ $eid ][ $e['sub'] ] = ( $subs[ $eid ][ $e['sub'] ] ?? 0.0 ) + $own[ $eid ][ $p ];
				}
				foreach ( $m as $s => $h ) {
					$lsub[ $p ][ $s ] = ( $lsub[ $p ][ $s ] ?? 0.0 ) + $h;
				}
			}
		}
		return array( 'pass' => $pass, 'subs' => $subs, 'sub_total' => $tot );
	}

	/* ------------------------------------------------------------------ schools and candidates */

	/** Each school with the homes whose way to it runs over each edge: { school, p, pass }. */
	private static function school_flows( array $g, array $schools ) {
		$out = array();
		foreach ( $schools as $sc ) {
			if ( ! isset( $sc['lat'], $sc['lng'] ) ) {
				continue;
			}
			$sp   = array( (float) $sc['lat'], (float) $sc['lng'] );
			$best = null;
			foreach ( $g['nodes'] as $nid => $n ) {
				$d = self::dist( $sp, $n['p'] );
				if ( $d <= 400 && ( null === $best || $d < $best[1] ) ) {
					$best = array( $nid, $d );
				}
			}
			$pass = array();
			if ( $best ) {
				$tr   = self::tree( $g, array( $best[0] => true ), function () { return true; } );
				$near = function ( $e ) use ( $sp ) { return self::dist( $sp, $e['path'][ (int) floor( count( $e['path'] ) / 2 ) ] ) <= self::SCHOOL_HOMES_M; };
				$pass = self::flows( $g, $tr, $near, false )['pass'];
			}
			$out[] = array( 'school' => $sc, 'p' => $sp, 'pass' => $pass );
		}
		return $out;
	}

	/**
	 * Candidate spots in one area, the most homes passing first. $opts: entrances (true: only spots within ENTRANCE_M of
	 * one), schools (a list of { name, kind, lat, lng }), box (the area's envelope: an exit outside it is not this area's
	 * entrance). Each candidate says its edge, the end toward the entrance and how far in, the homes and subdivisions
	 * passing, the entrance and its road, and the school that speaks for it.
	 * why, when there is none: no_kinds (the map does not say what kind of road any street is), no_entrance, none_passing.
	 */
	public static function candidates( array $segments, array $opts = array() ) {
		$g     = self::graph( $segments );
		$ex    = self::exits( $g );
		$homes = 0;
		$known = false;
		foreach ( $g['edges'] as $e ) {
			$homes += $e['major'] ? 0 : $e['homes'];
			$known  = $known || '' !== $e['kind'];
		}
		if ( ! $ex || ! $known ) {
			return array( 'candidates' => array(), 'exits' => 0, 'homes' => $homes, 'why' => $g['edges'] && ! $known ? 'no_kinds' : 'no_entrance' );
		}
		$drive  = function ( $e ) { return ! $e['major']; };
		$box    = is_array( $opts['box'] ?? null ) ? $opts['box'] : null;
		$inside = function ( $p ) use ( $box ) { return ! $box || ( $p[0] >= $box['ymin'] && $p[0] <= $box['ymax'] && $p[1] >= $box['xmin'] && $p[1] <= $box['xmax'] ); };
		// a street that runs out of the box has its way out beyond it, which the map did not send: homes may leave by its
		// outer end, but that end is never an entrance, and no card names it
		$src = array_fill_keys( array_keys( $ex ), true );
		foreach ( $g['nodes'] as $nid => $n ) {
			if ( ! $inside( $n['p'] ) ) {
				$src[ $nid ] = true;
			}
		}
		$tr      = self::tree( $g, $src, $drive );
		$fl      = self::flows( $g, $tr, $drive, true );
		$schools = self::school_flows( $g, (array) ( $opts['schools'] ?? array() ) );
		$out     = array();
		foreach ( $tr['via'] as $u => $eid ) {
			$e    = $g['edges'][ $eid ];
			$pass = (int) round( $fl['pass'][ $eid ] ?? 0 );
			$root = $tr['root'][ $u ];
			if ( ! $e['curb'] || $pass < self::MIN_HOMES || ! isset( $ex[ $root ] ) || ! $inside( $g['nodes'][ $root ]['p'] ) ) {
				continue;
			}
			$p    = $e['f'] === $u ? $e['t'] : $e['f'];   // the end toward the entrance
			$in_m = (float) $tr['dist'][ $p ];
			if ( ! empty( $opts['entrances'] ) && $in_m > self::ENTRANCE_M ) {
				continue;
			}
			// the subdivisions this is the way in and out for: 80 % or more of their homes pass here
			$subs = array();
			foreach ( (array) ( $fl['subs'][ $eid ] ?? array() ) as $s => $h ) {
				$t = (int) ( $fl['sub_total'][ $s ] ?? 0 );
				if ( $t >= 10 && $h >= 0.8 * $t ) {
					$subs[] = (int) $s;
				}
			}
			sort( $subs );
			$path  = $e['f'] === $p ? $e['path'] : array_reverse( $e['path'] );   // from the entrance end, so a spot is measured in from it
			$cross = $p === $root ? self::major_at( $g, $p ) : '';
			foreach ( '' === $cross ? $g['nodes'][ $p ]['edges'] : array() as $o ) {
				if ( $o !== $eid && '' !== $g['edges'][ $o ]['name'] && ! self::same_street( $g['edges'][ $o ], $e ) ) {
					$cross = $g['edges'][ $o ]['name'];
					break;
				}
			}
			$out[] = array(
				'edge'     => $eid,
				'street'   => $e['name'],
				'key'      => $e['key'],
				'kind'     => $e['kind'],
				'path'     => array_map( function ( $q ) { return array( round( $q[0], 7 ), round( $q[1], 7 ) ); }, $path ),
				'len'      => round( $e['len'], 1 ),
				'from_f'   => $e['f'] === $p,   // does the line as drawn start at the entrance end?
				'left_jurisdiction'     => $e['left_jurisdiction'],
				'right_jurisdiction'     => $e['right_jurisdiction'],
				'speed'    => $e['speed'],
				'pass'     => $pass,
				'subs'     => $subs,
				'in_m'     => (int) round( $in_m ),
				'entrance' => (int) $ex[ $root ],
				'major'    => self::major_at( $g, $root ),
				'cross'    => $cross,
				'at_entry' => $p === $root,
				'school'   => self::school_for( $schools, $eid, $path[0] ),
				'w_near'   => self::half_width_at( $g, $p, $eid ),
				'w_far'    => self::half_width_at( $g, $u, $eid ),
				'behind'   => self::corners_behind( $g, $tr, $p, $root ),
				'ahead'    => self::corners_ahead( $g, $u, $eid ),
			);
		}
		usort( $out, function ( $a, $b ) { return $b['pass'] <=> $a['pass'] ?: $a['in_m'] <=> $b['in_m'] ?: $a['edge'] <=> $b['edge']; } );
		return array( 'candidates' => array_slice( $out, 0, self::MAX_CANDIDATES ), 'exits' => count( array_unique( $ex ) ), 'homes' => $homes, 'why' => $out ? '' : 'none_passing' );
	}

	/** The school that speaks for a spot: within SCHOOL_M of it, the most homes passing on their way to it, then the nearest. */
	private static function school_for( array $schools, $eid, $at ) {
		$best = null;
		foreach ( $schools as $sc ) {
			$d = self::dist( $sc['p'], $at );
			if ( $d > self::SCHOOL_M ) {
				continue;
			}
			$pass = (int) round( $sc['pass'][ $eid ] ?? 0 );
			if ( null === $best || $pass > $best['pass'] || ( $pass === $best['pass'] && $d < $best['m'] ) ) {
				$best = array( 'name' => (string) ( $sc['school']['name'] ?? '' ), 'kind' => (string) ( $sc['school']['kind'] ?? '' ), 'm' => (int) round( $d ), 'pass' => $pass );
			}
		}
		return $best;
	}

	/* ------------------------------------------------------------------ the spot */

	/**
	 * Where a trailer stands on a candidate: $corner_m from the edge of the cross street at its entrance end, on $side
	 * ('right' or 'left' of traffic heading out, toward the entrance). Null when the stretch is too short to keep $corner_m
	 * clear of the corners at BOTH ends, those just past a break in the map included. $half and $curb: half the length
	 * of what stands there and its distance from the centre line, for something other than the trailer.
	 *
	 * jur is the place whose rules hold on that side. A map's left and right are of the line as drawn; heading out runs
	 * against the drawing when the line starts at the entrance end.
	 */
	public static function place( array $c, $corner_m, $side, $half = null, $curb = null ) {
		$corner_m = max( 0.0, (float) $corner_m );
		$wn       = (float) ( $c['w_near'] ?? 0 );
		$wf       = (float) ( $c['w_far'] ?? 0 );
		$t2       = null === $half ? self::trailer_m() / 2 : max( 0.0, (float) $half );
		$cm       = null === $curb ? self::CURB_M : max( 0.0, (float) $curb );
		$d        = $wn + $corner_m + $t2;
		foreach ( (array) ( $c['behind'] ?? array() ) as $b ) {
			$d = max( $d, (float) $b[1] + $corner_m + $t2 - (float) $b[0] );
		}
		$near = $d - $t2 - $wn;
		foreach ( (array) ( $c['behind'] ?? array() ) as $b ) {
			$near = min( $near, (float) $b[0] + $d - $t2 - (float) $b[1] );
		}
		$far = $c['len'] - $d - $t2 - $wf;
		foreach ( (array) ( $c['ahead'] ?? array() ) as $a ) {
			$far = min( $far, $c['len'] - $d + (float) $a[0] - $t2 - (float) $a[1] );
		}
		if ( $far < $corner_m - 1e-6 ) {
			return null;
		}
		list( $pt, $dir ) = self::along( $c['path'], $d );   // $dir: heading in, away from the entrance
		$sign = 'left' === $side ? -1 : 1;
		$re   = -$dir[1];                                     // right of heading out, east and north
		$rn   = $dir[0];
		$spot = self::offset( $pt, $sign * $re * $cm, $sign * $rn * $cm );
		$jur  = $c['from_f'] ? ( 'left' === $side ? $c['right_jurisdiction'] : $c['left_jurisdiction'] ) : ( 'left' === $side ? $c['left_jurisdiction'] : $c['right_jurisdiction'] );
		return array(
			'lat'      => $spot[0],
			'lng'      => $spot[1],
			'jur'      => (string) $jur,
			'side'     => self::compass( $sign * $re, $sign * $rn ),
			'heading'  => (int) round( fmod( rad2deg( atan2( $sign * $re, $sign * $rn ) ) + 360, 360 ) ),   // from the road toward the curb, for a street-level view
			'in_ft'    => (int) round( $d / self::FT ),
			'in_m'     => round( $d, 1 ),   // from the segment's entrance end; the entrance is the candidate's in_m further
			'corner_m' => round( $corner_m, 2 ),
			'end_m'    => round( min( $near, $far ), 2 ),   // from each cross street's edge, the nearest of them
		);
	}
}
