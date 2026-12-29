<?php
/**
 * ZDH_Walk_Facts -- what each street is like to walk, put on the road segments Doorhangers hands out for planning.
 *
 * The business's own hub keeps each road segment's facts: its hill, the schools, places of worship and shopping centres
 * beside it, its sidewalks. The walk planner (assets/walks.js, where every rule lives) uses them as weights the walker
 * never sees: a hill changes a walk's time, its size and its direction; a school moves a route to another hour.
 *
 * attach( $segments, $source ) asks the Charts app's read verb charts.walk_facts for the segments' ids, as the person
 * signed in, and puts what comes back on each segment as `wf`. One call for every door that gives out segments for
 * planning: POST find-addresses and find-in-area (the Plan tab) and the verb doorhangers.area_houses (another app's
 * planner). Nothing else changes: a segment the hub knows nothing about, or every segment when Charts is not here,
 * refuses, has no facts yet or does not answer, has no `wf`, and is planned as if it were flat.
 *
 * Which way: the hub walked each segment from its first point to its last (p0 -> p1). A segment drawn here the other way
 * round has its facts turned round with it (z0/z1, rise/fall, ta/tb and cl/cr swapped), so `ta` is always "walking this
 * segment's path forward". A segment whose ends are not the hub's ends (more than ENDS_M off: a street the map has
 * redrawn since) keeps what is near it and loses its hill.
 *
 *   wf: { ta, tb, rise, fall, z0, z1, gmax, cl?, cr?     its hill (absent when not known)
 *         schools?: [[level, metres]], church?, shop?,  what is near it
 *         sw? }                                          sidewalks, 0-2 sides
 *
 * @package Zorderz\Doorhangers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDH_Walk_Facts {

	const VERB     = 'charts.walk_facts';
	const MAX_SEGS = 1500;
	const ENDS_M   = 60;
	const HILL     = array( 'ta', 'tb', 'rise', 'fall', 'z0', 'z1', 'gmax', 'cl', 'cr' );

	/** Pairs that change places when a segment runs the other way. */
	const TURNS    = array( array( 'z0', 'z1' ), array( 'rise', 'fall' ), array( 'ta', 'tb' ), array( 'cl', 'cr' ) );

	private static function dist_m( $a, $b ) {
		$x = ( (float) $b[1] - (float) $a[1] ) * cos( deg2rad( ( (float) $a[0] + (float) $b[0] ) / 2 ) ) * 111320;
		$y = ( (float) $b[0] - (float) $a[0] ) * 110540;
		return sqrt( $x * $x + $y * $y );
	}

	private static function is_point( $p ) {
		return is_array( $p ) && isset( $p[0], $p[1] ) && is_numeric( $p[0] ) && is_numeric( $p[1] );
	}

	/** One fact put on one segment's path: turned round when the segment runs the other way; null when nothing is left. */
	public static function orient( array $fact, array $path ) {
		$path = array_values( $path );
		$n    = count( $path );
		if ( $n < 2 || ! self::is_point( $fact['p0'] ?? null ) || ! self::is_point( $fact['p1'] ?? null ) || ! self::is_point( $path[0] ) || ! self::is_point( $path[ $n - 1 ] ) ) {
			return null;
		}
		$as_drawn = array( self::dist_m( $fact['p0'], $path[0] ), self::dist_m( $fact['p1'], $path[ $n - 1 ] ) );
		$reversed = array( self::dist_m( $fact['p0'], $path[ $n - 1 ] ), self::dist_m( $fact['p1'], $path[0] ) );
		$turned   = array_sum( $reversed ) < array_sum( $as_drawn );
		$out      = $fact;
		unset( $out['p0'], $out['p1'] );
		if ( max( $turned ? $reversed : $as_drawn ) > self::ENDS_M ) {
			$out = array_diff_key( $out, array_flip( self::HILL ) );
		} elseif ( $turned ) {
			foreach ( self::TURNS as $pair ) {
				list( $x, $y ) = $pair;
				unset( $out[ $x ], $out[ $y ] );
				if ( array_key_exists( $y, $fact ) ) {
					$out[ $x ] = $fact[ $y ];
				}
				if ( array_key_exists( $x, $fact ) ) {
					$out[ $y ] = $fact[ $x ];
				}
			}
		}
		return $out ? $out : null;
	}

	/**
	 * The segments, each with `wf` where the hub knows it. Never fails: without facts they come back as given.
	 * $source: where they came from (ZDH_Geo's 'source'). Only the regional map's are asked about: another map's ids are
	 * not the region's.
	 */
	public static function attach( array $segments, $source = 'region' ) {
		if ( ! $segments || ! in_array( (string) $source, array( 'region', 'local' ), true ) ) {
			return $segments;
		}
		if ( ! class_exists( 'ZDZ_Capabilities' ) || ! method_exists( 'ZDZ_Capabilities', 'get' ) || ! method_exists( 'ZDZ_Capabilities', 'invoke' ) || ! ZDZ_Capabilities::get( self::VERB ) ) {
			return $segments;
		}
		$ids = array();
		foreach ( $segments as $s ) {
			if ( is_array( $s ) && isset( $s['id'] ) && is_int( $s['id'] ) && $s['id'] > 0 ) {
				$ids[ $s['id'] ] = true;
			}
		}
		if ( ! $ids ) {
			return $segments;
		}
		$r = ZDZ_Capabilities::invoke( self::VERB, array( 'segs' => array_slice( array_keys( $ids ), 0, self::MAX_SEGS ) ) );
		if ( ! is_array( $r ) || empty( $r['success'] ) || ! empty( $r['denied'] ) || empty( $r['ready'] ) || ! is_array( $r['facts'] ?? null ) ) {
			return $segments;
		}
		foreach ( $segments as $i => $s ) {
			if ( ! is_array( $s ) || ! isset( $s['id'] ) || ! is_int( $s['id'] ) || ! is_array( $s['path'] ?? null ) ) {
				continue;
			}
			$f  = $r['facts'][ $s['id'] ] ?? null;   // a JSON key "123" is the same array key as 123
			$wf = is_array( $f ) ? self::orient( $f, $s['path'] ) : null;
			if ( $wf ) {
				$segments[ $i ]['wf'] = $wf;
			}
		}
		return $segments;
	}
}
