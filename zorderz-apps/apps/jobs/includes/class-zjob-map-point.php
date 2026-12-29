<?php
/**
 * ZJOB_Map_Point — the point a map link opens on, so "Directions" lands on the house and not on a guess.
 *
 * A map app given only an address searches for it, and sometimes finds the same street in another town. When the
 * platform has already placed the address, its point goes with the link, and only when the place it was matched to agrees
 * with the address as written (ZDZ_Orchestrator::point_agrees()): a point that may be another town's is worse than none.
 *
 * Kept points only, never a lookup, and never for the shared device or a Privacy View account. Empty while the platform
 * has no such check: the link then searches by the address, as it always did.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Map_Point {

	public static function available(): bool {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid <= 0 || ZJOB_Privacy_View::on() || ZJOB_Photo_Relevance::privacy_view( $uid ) || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) ) {
			return false;
		}
		return ZJOB_Project_Locate::available() && is_callable( array( 'ZDZ_Orchestrator', 'point_agrees' ) );
	}

	/** The point for one address: { lat, lng }, or null. */
	public static function for_address( string $address ): ?array {
		return self::for_addresses( array( $address ) )[ trim( $address ) ] ?? null;
	}

	/** The points for several addresses, in one read: [ address => { lat, lng } ], those with none left out. */
	public static function for_addresses( array $addresses ): array {
		$out = array();
		foreach ( self::available() ? ZJOB_Project_Locate::points_for( $addresses ) : array() as $a => $p ) {
			if ( ZDZ_Orchestrator::point_agrees( (string) $a, $p['matched'] ) ) {
				$out[ $a ] = array( 'lat' => round( $p['lat'], 6 ), 'lng' => round( $p['lng'], 6 ) );
			}
		}
		return $out;
	}
}
