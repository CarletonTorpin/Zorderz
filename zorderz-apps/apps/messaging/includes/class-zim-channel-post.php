<?php
/**
 * ZIM_Channel_Post - Messages' own seam for "post this in a team channel" from another app (the chat's Post press).
 *
 *   apply_filters( 'zim_postable_channels', null, int $user_id )
 *     -> list of { id, slug, name }: the channels this person is in and may write in
 *   apply_filters( 'zim_channel_post', null, int $author_id, string $slug, string $body, array $context )
 *     -> array( 'conversation_id' => int, 'message_id' => int, 'name' => string ) | WP_Error
 *
 * Who may post is decided here, by the rule of the app's own composer: a member of the channel, never a read-only account
 * such as the shared device, never an account in Privacy View, and in the announcements channel administrators only
 * (ZIM_Messages::post() asks the last again). The press stays in the calling app, as with zim_dm_send (ZIM_DM_Send), and
 * $context is that filter's: the chat turn the words came from, kept for the author alone.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIM_Channel_Post {

	public static function init() {
		add_filter( 'zim_postable_channels', array( __CLASS__, 'channels' ), 10, 2 );
		add_filter( 'zim_channel_post', array( __CLASS__, 'post' ), 10, 5 );
	}

	/** Why this account posts in no channel, or ''. */
	private static function refusal( $user_id ) {
		if ( $user_id <= 0 || ( function_exists( 'zim_user_has_access' ) && ! zim_user_has_access( $user_id ) ) ) {
			return __( 'Your account does not have Messages.', 'zorderz' );
		}
		if ( function_exists( 'zim_user_can_write' ) && ! zim_user_can_write( $user_id ) ) {
			return __( 'This account can read Messages but not write.', 'zorderz' );
		}
		if ( class_exists( 'ZIM_Privacy_View' ) && ZIM_Privacy_View::on( $user_id ) ) {
			return __( 'This account posts in no channel.', 'zorderz' );
		}
		return '';
	}

	/** The channels this person is in, without the counting the sidebar's list does. */
	private static function mine( $user_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.id, c.slug, c.name, c.is_announcements
			   FROM {$wpdb->prefix}zim_conversations c
			   JOIN {$wpdb->prefix}zim_members m ON m.conversation_id = c.id
			  WHERE c.kind = 'channel' AND m.user_id = %d
			  ORDER BY c.name ASC LIMIT 100",
			(int) $user_id
		), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** @return array the channels, by name; an earlier answer is passed through */
	public static function channels( $result, $user_id = 0 ) {
		$user_id = (int) $user_id;
		if ( null !== $result || '' !== self::refusal( $user_id ) ) {
			return null !== $result ? $result : array();
		}
		$out = array();
		foreach ( self::mine( $user_id ) as $c ) {
			if ( empty( $c['is_announcements'] ) || ZIM_Membership::is_channel_admin( $user_id, (int) $c['id'] ) ) {
				$out[] = array( 'id' => (int) $c['id'], 'slug' => (string) $c['slug'], 'name' => (string) $c['name'] );
			}
		}
		return $out;
	}

	/** @return array|WP_Error */
	public static function post( $result, $author_id = 0, $slug = '', $body = '', $context = array() ) {
		if ( null !== $result ) {
			return $result;
		}
		$author_id = (int) $author_id;
		$no        = self::refusal( $author_id );
		if ( '' !== $no ) {
			return new WP_Error( 'zim_no_access', $no );
		}
		$slug  = strtolower( ltrim( trim( (string) $slug ), '#' ) );
		$found = null;
		foreach ( self::channels( null, $author_id ) as $c ) {
			$found = $c['slug'] === $slug ? $c : $found;
		}
		if ( ! $found ) {
			/* translators: %s: a channel */
			return new WP_Error( 'zim_not_member', sprintf( __( 'You cannot post in #%s: you are not in it, or only administrators post there.', 'zorderz' ), $slug ) );
		}
		$posted = ZIM_Messages::post( $found['id'], $author_id, wp_slash( (string) $body ) );   // post() reads it as a request's words, with slashes
		if ( is_wp_error( $posted ) ) {
			return $posted;
		}
		$message_id = is_array( $posted ) ? (int) ( $posted['message_id'] ?? 0 ) : (int) $posted;
		if ( $message_id <= 0 ) {
			return new WP_Error( 'zim_insert_failed', __( 'The message could not be stored.', 'zorderz' ) );
		}
		$source = ZIM_DM_Send::clean_source( is_array( $context ) ? ( $context['source'] ?? null ) : null );
		if ( $source ) {
			ZIM_DM_Send::remember_source( $author_id, $message_id, $source );
		}
		return array( 'conversation_id' => $found['id'], 'message_id' => $message_id, 'name' => $found['name'] );
	}
}
