<?php
/**
 * The zones' own class as a door-hanger sentence asks it, for a site where that part of the app is not loaded. Loaded only by a
 * test that runs in a process of its own.
 *
 * @package Zorderz\Tests
 */
class ZRP_Zones {
	public static function visible( $uid ) { return array(); }
	public static function label( $name ) { return preg_match( '/\bzone$/i', (string) $name ) ? (string) $name : $name . ' zone'; }
	public static function promotes( $z ) { return in_array( $z['promote'], ZRP_Mkt::promote(), true ) ? $z['promote'] : ''; }
	public static function named( $zs, $place, $sentence ) {
		foreach ( $zs as $z ) {
			$name = mb_strtolower( $z['name'] );
			if ( 'focus' === $z['kind'] && ( mb_strtolower( (string) $place ) === $name || false !== strpos( mb_strtolower( (string) $sentence ), $name ) ) ) {
				return $z;
			}
		}
		return null;
	}
}
