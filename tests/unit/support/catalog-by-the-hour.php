<?php
/**
 * A catalog whose items are sold by the hour (or by area), for EstimateTypedLinesTest; it runs in a process of its own.
 *
 * @package Zorderz\Tests
 */

final class ZDZ_Item_Engine {
	/** @var array[] what each price was asked with */
	public static $asked = array();

	public static function get( $id ) {
		return array( 'id' => $id, 'pricing_scheme_id' => $id );
	}

	public static function pricing_scheme( $id ) {
		return array( 'method' => 'area' === $id ? 'per_area' : 'per_hour', 'params' => array( 'rate' => 75 ) );
	}

	public static function resolve_price( $id, array $ctx = array() ) {
		self::$asked[] = $ctx;
		return array( 'amount' => 75.0 * ( $ctx['hours'] ?? 0 ) );
	}
}
