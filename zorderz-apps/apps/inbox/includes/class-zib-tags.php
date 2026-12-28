<?php
/**
 * ZIB_Tags — which tag a message has.
 *
 * The tags everybody has (wp_zib_tags, scope 'global') are a short list written by hand
 * (ZIB_Migrate_1_3_0::SEED_TAGS), never a word taken from somebody's mail. Which message has which tag
 * (wp_zib_message_tags) belongs to the mailbox's owner and never crosses to another person, same as a mail body.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Tags {

	private static function t_tag(): string { global $wpdb; return $wpdb->prefix . 'zib_tags'; }
	private static function t_mtag(): string { global $wpdb; return $wpdb->prefix . 'zib_message_tags'; }

	// ── ASSIGNMENT (owner-scoped) ───────────────────────────────────

	/**
	 * Assign a set of GLOBAL seed tag_keys to a message. Owner-scoped, idempotent
	 * (clears this message's prior assignments first, so re-enrich is clean).
	 *
	 * @param string[] $keys global seed tag_keys.
	 */
	public static function assign_seed( int $message_id, int $owner, array $keys, string $source = 'deterministic' ): void {
		global $wpdb;
		if ( $message_id <= 0 || $owner <= 0 ) {
			return;
		}
		$wpdb->delete( self::t_mtag(), array( 'message_id' => $message_id ), array( '%d' ) );
		if ( empty( $keys ) ) {
			return;
		}
		foreach ( self::resolve_global_ids( $keys ) as $tag_id ) {
			$wpdb->query( $wpdb->prepare(
				'INSERT INTO ' . self::t_mtag() . ' (message_id, owner_user_id, tag_id, source, confidence, created_at)
				 VALUES (%d, %d, %d, %s, %f, %s)
				 ON DUPLICATE KEY UPDATE source = VALUES(source)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$message_id, $owner, $tag_id, $source, 0.80, gmdate( 'Y-m-d H:i:s' )
			) );
		}
	}

	/** Map global seed tag_keys → ids (active, scope=global). @return int[] */
	public static function resolve_global_ids( array $keys ): array {
		global $wpdb;
		$keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) );
		if ( empty( $keys ) ) {
			return array();
		}
		$ph  = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$ids = $wpdb->get_col( $wpdb->prepare(
			'SELECT id FROM ' . self::t_tag() . " WHERE scope = 'global' AND owner_user_id = 0 AND status = 'active' AND tag_key IN ($ph)", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			...$keys
		) );
		return array_map( 'intval', (array) $ids );
	}
}
