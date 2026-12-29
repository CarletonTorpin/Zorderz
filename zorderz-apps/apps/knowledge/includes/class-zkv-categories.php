<?php
/**
 * ZKV_Categories - where documents are filed (table zkv_categories).
 *
 * A new site has none: every document is "General". A business's own come from its Identity Pack (ZKV_Pack), as the list
 * in the option zkv_category_list; this class makes a row for each entry when that list changes. An entry that leaves
 * the list takes its category with it only while no document is filed there.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_Categories {

	const LIST_OPT = 'zkv_category_list';   // [ { slug, label, description } ]

	public static function boot(): void {
		add_action( 'add_option_' . self::LIST_OPT, function ( $option, $value ) { self::follow_list( array(), $value ); }, 10, 2 );
		add_action( 'update_option_' . self::LIST_OPT, function ( $was, $value ) { self::follow_list( $was, $value ); }, 10, 2 );
		add_action( 'delete_option', function ( $option ) {
			if ( self::LIST_OPT === $option ) { self::follow_list( get_option( self::LIST_OPT, array() ), array() ); }
		} );
	}

	public static function get_all() {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT id, slug, label, description, sort_order FROM {$wpdb->prefix}zkv_categories ORDER BY sort_order ASC, label ASC",
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	public static function get_by_slug( $slug ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zkv_categories WHERE slug = %s", $slug
		), ARRAY_A );
	}

	/** The slugs of a list as it is stored. */
	private static function slugs( $list ): array {
		return array_filter( array_map( 'strval', array_column( is_array( $list ) ? array_filter( $list, 'is_array' ) : array(), 'slug' ) ) );
	}

	/** The slugs of the categories this site has that did not come from the list. @return string[] */
	public static function made_by_hand(): array {
		return array_values( array_diff( array_column( self::get_all(), 'slug' ), self::slugs( get_option( self::LIST_OPT, array() ) ) ) );
	}

	/** The list changed: make what is new in it, rename what it renamed, and drop what left it and holds no document. */
	public static function follow_list( $was, $now ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'zkv_categories';
		$order = 0;
		$ours  = self::slugs( $was );
		foreach ( is_array( $now ) ? $now : array() as $c ) {
			$slug   = is_array( $c ) ? sanitize_title( (string) ( $c['slug'] ?? '' ) ) : '';
			$order += 10;
			if ( '' === $slug ) { continue; }
			$words = array( 'label' => sanitize_text_field( (string) ( $c['label'] ?? $slug ) ), 'description' => sanitize_text_field( (string) ( $c['description'] ?? '' ) ), 'sort_order' => $order );
			if ( ! self::get_by_slug( $slug ) ) {
				$wpdb->insert( $table, $words + array( 'slug' => $slug, 'created_at' => current_time( 'mysql' ) ) );
			} elseif ( in_array( $slug, $ours, true ) ) {   // one made by hand keeps its own words
				$wpdb->update( $table, $words, array( 'slug' => $slug ) );
			}
		}
		foreach ( array_diff( self::slugs( $was ), self::slugs( $now ) ) as $slug ) {
			$wpdb->query( $wpdb->prepare(
				"DELETE FROM {$table} WHERE slug = %s AND id NOT IN ( SELECT category_id FROM {$wpdb->prefix}zkv_documents WHERE category_id IS NOT NULL )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table names
				$slug
			) );
		}
	}
}
