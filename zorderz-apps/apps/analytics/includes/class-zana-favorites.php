<?php
/**
 * ZANA_Favorites — the questions a person keeps to ask again: a star on a question of theirs, shown when a chat is empty.
 * At most MAX, the oldest goes; the same words are kept once. Never for the shared device or in Privacy View.
 *
 *   GET    {ns}/analytics/favorites        { favorites: [ { id, text } ] }
 *   POST   {ns}/analytics/favorites        { text } → { favorite: { id, text } }
 *   DELETE {ns}/analytics/favorites/<id>   { removed: bool }
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Favorites {

	const META     = 'zana_favorite_questions';
	const MAX      = 20;
	const TEXT_MAX = 200;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		$may = array( 'ZANA_Chat_List', 'may_change' );
		register_rest_route( ZDZ_REST_NS, '/analytics/favorites', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_list' ), 'permission_callback' => $may ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_add' ), 'permission_callback' => $may ),
		) );
		register_rest_route( ZDZ_REST_NS, '/analytics/favorites/(?P<id>[a-f0-9]{12})', array( 'methods' => 'DELETE', 'callback' => array( __CLASS__, 'rest_remove' ), 'permission_callback' => $may ) );
	}

	/** This person's questions, the oldest first: [ { id, text } ]. */
	public static function of( int $uid ): array {
		$out = array();
		$raw = $uid > 0 && ZANA_Chat_List::allowed( $uid ) ? get_user_meta( $uid, self::META, true ) : array();
		foreach ( is_array( $raw ) ? $raw : array() as $t ) {
			if ( is_string( $t ) && '' !== trim( $t ) ) {
				$out[ self::id( $t ) ] = array( 'id' => self::id( $t ), 'text' => $t );
			}
		}
		return array_slice( array_values( $out ), -self::MAX );
	}

	/** A question goes by its own words, so that the same one is one. */
	private static function id( string $text ): string {
		return substr( md5( mb_strtolower( $text ) ), 0, 12 );
	}

	public static function add( int $uid, string $text ): ?array {
		$text = class_exists( 'ZANA_Chat_List' ) ? ZANA_Chat_List::plain( $text ) : trim( $text );
		$text = trim( mb_substr( $text, 0, self::TEXT_MAX ) );
		if ( '' === $text || ! ZANA_Chat_List::allowed( $uid ) ) {
			return null;
		}
		$all = self::of( $uid );
		foreach ( $all as $f ) {
			if ( $f['id'] === self::id( $text ) ) {
				return $f;
			}
		}
		$keep = array_slice( array_merge( array_column( $all, 'text' ), array( $text ) ), -self::MAX );
		update_user_meta( $uid, self::META, wp_slash( $keep ) );
		return array( 'id' => self::id( $text ), 'text' => $text );
	}

	public static function remove( int $uid, string $id ): bool {
		$all  = self::of( $uid );
		$keep = array_values( array_filter( $all, function ( $f ) use ( $id ) { return $f['id'] !== $id; } ) );
		if ( count( $keep ) === count( $all ) ) {
			return false;
		}
		if ( $keep ) {
			update_user_meta( $uid, self::META, wp_slash( array_column( $keep, 'text' ) ) );
		} else {
			delete_user_meta( $uid, self::META );
		}
		return true;
	}

	public static function rest_list() {
		return rest_ensure_response( array( 'favorites' => self::of( (int) get_current_user_id() ) ) );
	}

	public static function rest_add( WP_REST_Request $req ) {
		$raw = $req->get_param( 'text' );
		$f   = self::add( (int) get_current_user_id(), is_scalar( $raw ) ? sanitize_textarea_field( (string) $raw ) : '' );
		return null === $f ? new WP_Error( 'zana_favorite', __( 'There is no question to keep.', 'zorderz' ), array( 'status' => 400 ) ) : rest_ensure_response( array( 'favorite' => $f ) );
	}

	public static function rest_remove( WP_REST_Request $req ) {
		return rest_ensure_response( array( 'removed' => self::remove( (int) get_current_user_id(), (string) $req->get_param( 'id' ) ) ) );
	}
}
