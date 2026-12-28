<?php
/**
 * ZKV_Bridge - the documents an administrator marked as price sources, for the chat (ZKV_ZANA_Bridge) and for any app
 * that wants them:
 *
 *   if ( class_exists( 'ZKV_Bridge' ) ) {
 *       $pricing = ZKV_Bridge::get_pricing_context();
 *       // doc_ids: the documents; docs: id, title, kind, and summary of each; facts: their facts; block: all of it as text
 *   }
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_Bridge {

	/** Kept for an hour. */
	private static $cache_key = 'zkv_pricing_context';
	private static $cache_ttl = HOUR_IN_SECONDS;

	/**
	 * The price sources: doc_ids, block, facts, and docs, each empty when nothing is marked.
	 */
	public static function get_pricing_context() {
		$cached = get_transient( self::$cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT d.id, d.title, d.user_context,
			        i.synopsis, i.key_facts, i.document_type
			 FROM {$wpdb->prefix}zkv_documents d
			 JOIN {$wpdb->prefix}zkv_index i ON i.document_id = d.id AND i.is_current = 1
			 WHERE d.is_pricing_authority = 1
			   AND d.status = 'indexed'
			   AND d.is_private = 0
			 ORDER BY d.updated_at DESC",
			ARRAY_A
		);

		$result = array(
			'doc_ids' => array(),
			'block'   => '',
			'facts'   => array(),
			'docs'    => array(),
		);

		if ( empty( $rows ) ) {
			set_transient( self::$cache_key, $result, self::$cache_ttl );
			return $result;
		}

		$block = "\n═══ PRICE SOURCES ═══\n";
		$block .= "The business marked these documents as its sources for prices. Use them for questions about a price or a cost.\n\n";

		foreach ( $rows as $r ) {
			$result['doc_ids'][] = (int) $r['id'];

			$result['docs'][] = array(
				'id'            => (int) $r['id'],
				'title'         => $r['title'],
				'document_type' => $r['document_type'],
				'synopsis'      => $r['synopsis'],
			);

			$block .= "PRICING-{$r['id']}: {$r['title']} [{$r['document_type']}]\n";
			$block .= "  {$r['synopsis']}\n";

			if ( ! empty( $r['user_context'] ) ) {
				$block .= "  Context: {$r['user_context']}\n";
			}

			$facts = json_decode( $r['key_facts'] ?? '[]', true );
			if ( is_array( $facts ) && ! empty( $facts ) ) {
				$result['facts'] = array_merge( $result['facts'], $facts );
				$block .= "  Facts: " . implode( '; ', array_map( static function ( $f ) { return ZKV_Words::ready( is_scalar( $f ) ? (string) $f : '', true ); }, array_slice( $facts, 0, 8 ) ) ) . "\n";
			}

			$block .= "  Source: [VAULT-{$r['id']}]\n\n";   // never its address: a title's words stand in it
		}

		$result['block'] = $block;

		set_transient( self::$cache_key, $result, self::$cache_ttl );
		return $result;
	}

	/** Drop what is kept (a mark was changed, or a document was read again or deleted). */
	public static function invalidate_cache() {
		delete_transient( self::$cache_key );
	}
}
