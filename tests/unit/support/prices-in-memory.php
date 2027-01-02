<?php
/**
 * A price list in memory, for a test that runs in a process of its own (it takes the place of the theme's Item Engine).
 *
 * @package Zorderz\Tests
 */

final class ZDZ_Item_Engine {

	public static $items = array();
	public static $v     = 0;

	public static function version() {
		return self::$v;
	}

	public static function all( array $filter = array() ) {
		return self::$items;
	}

	public static function get( $id ) {
		return self::$items[ $id ] ?? null;
	}

	public static function kinds() {
		return array();
	}

	public static function is_empty() {
		return ! self::$items;
	}

	public static function pricing_scheme( $id ) {
		return null;
	}

	public static function resolve_price( $scheme, $ctx = array() ) {
		return array( 'amount' => self::$items[ substr( $scheme, 6 ) ]['rate'] ?? null, 'method' => 'per_unit', 'quote_only' => false, 'explain' => '' );
	}

	public static function match( $text, $options = array() ) {
		foreach ( self::$items as $item ) {
			foreach ( $item['aliases'] as $alias ) {
				if ( preg_match( '/(?<!\pL)' . preg_quote( $alias['value'], '/' ) . '(?!\pL)/u', mb_strtolower( $text ) ) ) {
					return $item;
				}
			}
		}
		return null;
	}

	public static function classify( $text ) {
		return self::match( $text )['id'] ?? null;
	}

	public static function detect_conflicts( $text, $ignore = array() ) {
		return array( 'conflicts' => array(), 'needs_review' => false );
	}
}

if ( ! function_exists( 'get_locale' ) ) {
	function get_locale() {
		return 'en_US';
	}
}
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return 1;
	}
}
