<?php
/**
 * ZKV_ZANA_Bridge - what the chat may know from the Vault: the list of documents, and what they say about a question.
 *
 * app.php puts both into each question's data (filter zdz_analytics_data_context).
 *
 * EVERY query here carries ZKV_ACL::sql_where_chat(), the chat's own rule: administrators' documents reach administrators
 * only, a private transcript only whoever speaks in it (one that was shared with somebody can be read in the Vault and is
 * never part of their chat), and a Private document nobody. The list of documents is kept for an hour, one for
 * administrators and one for everyone else, and never names a transcript or a Private document.
 *
 * A question is answered from two searches: the Ai's summaries, and the documents' own text, where the details are. A
 * question about a price also reads the price sources an administrator marked: their tables are mostly numbers, which a
 * search by words does not find, so the pieces that hold the most amounts are taken (price_chunks()).
 *
 * What the chat gets goes through the platform's coder like every question. A piece of a text is made ready for it here
 * (ZKV_Words): no half name at a cut, and a price list with its rows and prices. No address of a document is given: a
 * title's words stand in it, where no coder knows a name. [VAULT-<number>] is enough: the chat makes a checked link of it.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_ZANA_Bridge {

	/**
	 * The documents by title and kind, for the chat to know what there is. Kept for an hour, apart for administrators and
	 * everyone else, and made anew when a document is filed, renamed, or deleted.
	 *
	 * @param int|null $uid Requesting user (default: current user).
	 * @return string  The list as text, or '' when there is nothing to list.
	 */
	public static function get_inventory( $uid = null ) {
		$uid      = ( null === $uid ) ? get_current_user_id() : (int) $uid;
		$is_admin = class_exists( 'ZKV_ACL' ) ? ZKV_ACL::is_admin_user( $uid ) : false;
		$tier_key = 'zkv_inventory_' . ( $is_admin ? 'admin' : 'staff' );

		$cached = get_transient( $tier_key );
		if ( false !== $cached ) { return $cached; }

		global $wpdb;
		// No transcript in anyone's list; administrators' documents in theirs only. Fixed words, nothing from a request.
		$tier_sql = $is_admin
			? " AND d.visibility <> 'transcript_private'"
			: " AND d.visibility = 'all_employees'";
		$tier_sql .= ' AND d.is_private = 0'; // a Private document's title never reaches the chat

		$rows = $wpdb->get_results(
			"SELECT d.id, d.title, i.document_type
			 FROM {$wpdb->prefix}zkv_index i
			 JOIN {$wpdb->prefix}zkv_documents d ON d.id = i.document_id
			 WHERE i.is_current = 1 AND d.status = 'indexed'{$tier_sql}
			 ORDER BY d.title ASC",
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			set_transient( $tier_key, '', HOUR_IN_SECONDS );
			return '';
		}

		$block = "\n═══ KNOWLEDGE VAULT: available documents ═══\n";
		foreach ( $rows as $r ) {
			$block .= "- {$r['title']} [{$r['document_type']}] (vault #{$r['id']})\n";
		}
		// How the chat links to a listed document: the chat and Messages turn [VAULT-<id>] into a checked link with its title.
		$block .= "(Use vault content naturally: no citation brackets in an ordinary answer. To give someone a LINK to one of these documents, write [VAULT-<number>] with the vault # above, e.g. [VAULT-12]; it becomes a clickable link. Never type a vault address yourself.)\n";

		set_transient( $tier_key, $block, HOUR_IN_SECONDS );
		return $block;
	}

	/**
	 * Drop the list (a document was filed, changed, or deleted).
	 */
	public static function invalidate_cache() {
		delete_transient( 'zkv_inventory_admin' );
		delete_transient( 'zkv_inventory_staff' );
	}

	/**
	 * The words of a question, for a full-text search. What an app's card shared with it is left out. Brackets mean nothing
	 * to the search, and WordPress reads a table's name out of a query with an accent or a dash in it by leaving out what
	 * stands in brackets: a question with brackets of its own and "from the …" had it look for a table called "the", and
	 * refuse the query.
	 */
	public static function search_words( $query ): string {
		$query = (string) $query;
		$at    = strpos( $query, 'ZDZ-DATA-START' );
		return trim( strtr( false === $at || 0 === $at ? $query : substr( $query, 0, $at ), '()', '  ' ) );
	}

	/**
	 * What the documents say about a question: the Ai's summaries that match it, and the matching pieces of the text itself.
	 *
	 * @param string   $query    The question.
	 * @param int      $max_docs Documents at most (default 8).
	 * @param int|null $uid      Who asks; null: the person signed in.
	 * @return string  The matches as text, or '' for none.
	 */
	public static function get_context( $query, $max_docs = 8, $uid = null ) {
		global $wpdb;
		$query = self::search_words( $query );
		if ( empty( $query ) ) { return ''; }

		// The chat's rule. It holds no placeholders (its ids are whole numbers), so it fits into the prepared queries below.
		// Without the class: the documents for all employees, and nothing else.
		$uid = ( null === $uid ) ? get_current_user_id() : (int) $uid;
		$acl = class_exists( 'ZKV_ACL' )
			? ZKV_ACL::sql_where_chat( $uid, 'd' )
			: " AND d.visibility = 'all_employees' AND d.is_private = 0";

		// 1. The Ai's summaries, facts, and tags.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT d.id, d.title, d.user_context, i.synopsis, i.key_facts, i.document_type
			 FROM {$wpdb->prefix}zkv_index i
			 JOIN {$wpdb->prefix}zkv_documents d ON d.id = i.document_id
			 WHERE i.is_current = 1 AND d.status = 'indexed'{$acl}
			   AND MATCH(i.search_text) AGAINST(%s IN NATURAL LANGUAGE MODE)
			 ORDER BY MATCH(i.search_text) AGAINST(%s IN NATURAL LANGUAGE MODE) DESC
			 LIMIT %d",
			$query, $query, (int) $max_docs
		), ARRAY_A );

		// 2. The text itself. A question about a price looks at more of it.
		$pricing_keywords = zkv_pricing_keywords();
		$query_lower = mb_strtolower( $query, 'UTF-8' );
		$is_pricing_query = false;
		foreach ( $pricing_keywords as $pk ) {
			if ( strpos( $query_lower, $pk ) !== false ) {
				$is_pricing_query = true;
				break;
			}
		}
		$chunk_limit = $is_pricing_query ? 24 : 12;

		// The rule is asked here too: a piece of a document this person may not have is never selected.
		$chunk_matches = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.document_id, c.chunk_index, c.chunk_text,
			        MATCH(c.search_text) AGAINST(%s IN NATURAL LANGUAGE MODE) as relevance
			 FROM {$wpdb->prefix}zkv_chunks c
			 JOIN {$wpdb->prefix}zkv_documents d ON d.id = c.document_id
			 WHERE MATCH(c.search_text) AGAINST(%s IN NATURAL LANGUAGE MODE){$acl}
			 ORDER BY relevance DESC LIMIT %d",
			$query, $query, $chunk_limit
		), ARRAY_A );

		// The price sources.
		$pricing_doc_ids = array();
		if ( class_exists( 'ZKV_Bridge' ) && method_exists( 'ZKV_Bridge', 'get_pricing_context' ) ) {
			$pc = ZKV_Bridge::get_pricing_context();
			$pricing_doc_ids = $pc['doc_ids'] ?? array();
		}

		// What was found, by document. A price source gives more of it, and longer pieces: a table runs over several.
		$chunk_content = array();
		if ( ! empty( $chunk_matches ) ) {
			$last_of = array();   // document => its last piece
			foreach ( (array) $wpdb->get_results( "SELECT document_id, MAX( chunk_index ) AS last_one FROM {$wpdb->prefix}zkv_chunks WHERE document_id IN (" . implode( ',', array_unique( array_map( 'intval', array_column( $chunk_matches, 'document_id' ) ) ) ) . ') GROUP BY document_id', ARRAY_A ) as $l ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the ids are whole numbers
				$last_of[ (int) $l['document_id'] ] = (int) $l['last_one'];
			}
			foreach ( $chunk_matches as $cm ) {
				$did = (int) $cm['document_id'];
				$is_pricing = in_array( $did, $pricing_doc_ids, true );
				$max_chunks  = $is_pricing ? 6 : 2;
				$excerpt_len = $is_pricing ? 2000 : 600;

				if ( ! isset( $chunk_content[ $did ] ) ) {
					$chunk_content[ $did ] = array();
				}
				if ( count( $chunk_content[ $did ] ) < $max_chunks ) {
					$chunk_content[ $did ][] = self::piece( $cm, $excerpt_len, $last_of[ $did ] ?? -1, $is_pricing );
				}
			}
		}

		// 3. A question about a price: the pieces of each price source that hold its tables.
		if ( $is_pricing_query && ! empty( $pricing_doc_ids ) ) {
			foreach ( $pricing_doc_ids as $pdid ) {
				// What is taken here is kept for every person, so a private transcript can never be a price source.
				if ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_transcript( (int) $pdid ) ) {
					error_log( 'ZKV bridge: doc ' . $pdid . ' is a private transcript and is not read as a price source. Take that mark off it.' );
					continue;
				}

				// Kept for 12 hours: reading and measuring every piece of a long price list takes a while.
				// Its newest piece and when it was last read are part of the name, so a price list that changed is never answered from the
				// old one.
				$have = $wpdb->get_row( $wpdb->prepare(
					"SELECT COUNT(*) AS n, MAX(c.id) AS last_id, MAX(d.indexed_at) AS read_at FROM {$wpdb->prefix}zkv_chunks c
					 JOIN {$wpdb->prefix}zkv_documents d ON d.id = c.document_id
					 WHERE c.document_id = %d{$acl}",
					$pdid
				), ARRAY_A );
				$density_cache_key = 'zkv_density_' . $pdid . '_' . (int) ( $have['n'] ?? 0 ) . '_' . (int) ( $have['last_id'] ?? 0 ) . '_' . preg_replace( '/\D/', '', (string) ( $have['read_at'] ?? '' ) ) . '_w';   // _w: made ready, whole rows
				$cached_chunks = get_transient( $density_cache_key );
				if ( is_array( $cached_chunks ) && ! empty( $cached_chunks ) ) {
					$chunk_content[ $pdid ] = $cached_chunks;
					continue;
				}

				$all_chunks = $wpdb->get_results( $wpdb->prepare(
					"SELECT c.chunk_index, c.chunk_text
					 FROM {$wpdb->prefix}zkv_chunks c
					 JOIN {$wpdb->prefix}zkv_documents d ON d.id = c.document_id
					 WHERE c.document_id = %d{$acl}
					 ORDER BY c.chunk_index ASC",
					$pdid
				), ARRAY_A );
				$best = self::price_chunks( is_array( $all_chunks ) ? $all_chunks : array(), zkv_product_keywords() );
				if ( empty( $best ) ) {
					error_log( 'ZKV bridge: price source ' . $pdid . ' has ' . count( (array) $all_chunks ) . ' pieces of text and no table of amounts among them.' );
					continue;
				}

				$chunk_content[ $pdid ] = array();
				$last_one               = (int) max( array_column( $all_chunks, 'chunk_index' ) );
				foreach ( $best as $b ) {
					$chunk_content[ $pdid ][] = self::piece( $b, 2000, $last_one, true );
				}
				set_transient( $density_cache_key, $chunk_content[ $pdid ], 12 * HOUR_IN_SECONDS );
			}
		}

		// Documents found by their text alone, and, for a price, the price sources whatever was found.
		$found_ids = array_map( function( $r ) { return (int) $r['id']; }, $rows ?: array() );
		$new_chunk_ids = array_diff( array_keys( $chunk_content ), $found_ids );

		if ( $is_pricing_query && ! empty( $pricing_doc_ids ) ) {
			$missing_pricing = array_diff( $pricing_doc_ids, $found_ids, array_keys( $chunk_content ) );
			$new_chunk_ids = array_unique( array_merge( $new_chunk_ids, $missing_pricing ) );
		}

		if ( ! empty( $new_chunk_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $new_chunk_ids ), '%d' ) );
			// Asked of the rule again: this decides which of them are named.
			$extra_docs = $wpdb->get_results( $wpdb->prepare(
				"SELECT d.id, d.title, d.user_context, i.synopsis, i.key_facts, i.document_type
				 FROM {$wpdb->prefix}zkv_documents d
				 JOIN {$wpdb->prefix}zkv_index i ON i.document_id = d.id AND i.is_current = 1
				 WHERE d.id IN ({$placeholders}) AND d.status = 'indexed'{$acl}",
				...$new_chunk_ids
			), ARRAY_A );
			if ( ! empty( $extra_docs ) ) {
				$rows = array_merge( $rows ?: array(), $extra_docs );
			}
		}

		if ( empty( $rows ) ) { return ''; }

		// For a price, the price sources come first, so that the cut below keeps them.
		if ( $is_pricing_query && ! empty( $pricing_doc_ids ) ) {
			$priority = array();
			$rest     = array();
			foreach ( $rows as $r ) {
				if ( in_array( (int) $r['id'], $pricing_doc_ids, true ) ) {
					$priority[] = $r;
				} else {
					$rest[] = $r;
				}
			}
			$rows = array_merge( $priority, $rest );
		}

		$rows = array_slice( $rows, 0, $max_docs );

		$block = "\n═══ KNOWLEDGE VAULT (matched reference material) ═══\n";
		$block .= "Use this content naturally in your answer. Include vault links only when sharing to a channel or DM, or when the user asks for the source: write the [VAULT-<number>] shown.\n\n";
		foreach ( $rows as $r ) {
			$did    = (int) $r['id'];
			$prices = in_array( $did, $pricing_doc_ids, true );

			$block .= "Vault #{$did}: {$r['title']} [{$r['document_type']}]";
			if ( $prices ) {
				$block .= " ★ PRICE SOURCE (take prices from here first)";
			}
			$block .= "\n";
			$block .= '  ' . ZKV_Words::ready( (string) $r['synopsis'], $prices ) . "\n";
			if ( ! empty( $r['user_context'] ) ) {
				$block .= '  Context: ' . ZKV_Words::ready( (string) $r['user_context'], $prices ) . "\n";
			}
			$facts = json_decode( $r['key_facts'] ?? '[]', true );
			if ( is_array( $facts ) && ! empty( $facts ) ) {
				$facts  = array_map( static function ( $f ) use ( $prices ) { return ZKV_Words::ready( is_scalar( $f ) ? (string) $f : '', $prices ); }, array_slice( $facts, 0, 5 ) );
				$block .= "  Key facts: " . implode( '; ', array_filter( $facts, 'strlen' ) ) . "\n";
			}
			// The document's own words.
			if ( ! empty( $chunk_content[ $did ] ) ) {
				$block .= "  ── Matched document content ──\n";
				foreach ( $chunk_content[ $did ] as $excerpt ) {
					$block .= "  " . $excerpt . "\n";
				}
				$block .= "  ── end content ──\n";
			}
			$block .= "  Link: write [VAULT-{$did}]\n\n";
		}

		return $block;
	}

	/** A stored piece of a document's text as the chat gets it. Where it begins or ends in the middle of the document, half a name or half a row stays behind. */
	private static function piece( array $chunk, int $most, int $last, bool $prices ): string {
		$text = trim( (string) $chunk['chunk_text'] );
		$i    = (int) $chunk['chunk_index'];
		$cut  = mb_strlen( $text, 'UTF-8' ) > $most;
		return ZKV_Words::ready( $cut ? mb_substr( $text, 0, $most, 'UTF-8' ) : $text, $prices, $i > 0, $cut || $i !== $last );
	}

	/** How many pieces of a price source a question gets at most, and how many more when they name a product. */
	const PRICE_CHUNKS         = 10;
	const PRICE_CHUNKS_BY_NAME = 4;

	/**
	 * The pieces of a price source that hold its tables, in the document's order. Measured by how much of a piece is
	 * amounts, however large they are and however the business writes them: "85", "12.50", "1,250.00", "1.250,00". Taken are
	 * the richest, and none with less than a quarter of the richest one's; then pieces that name a product and hold a few
	 * amounts, which a table with fewer columns would otherwise lose. PURE.
	 *
	 * @param array[]  $chunks  Each { chunk_index, chunk_text }.
	 * @param string[] $tokens  The business's product names, in lower case.
	 * @return array[] Some of $chunks.
	 */
	public static function price_chunks( array $chunks, array $tokens = array() ): array {
		$held = array();
		$most = 0;
		foreach ( array_values( $chunks ) as $i => $c ) {
			$held[ $i ] = self::amounts_in( (string) ( $c['chunk_text'] ?? '' ) );
			$most       = max( $most, $held[ $i ]['digits'] );
		}
		$chunks = array_values( $chunks );
		$rich   = array_filter( $held, static function ( $h ) use ( $most ) { return $h['count'] >= 3 && 4 * $h['digits'] >= $most; } );
		uasort( $rich, static function ( $a, $b ) { return $b['digits'] <=> $a['digits']; } );
		$take   = array_slice( array_keys( $rich ), 0, self::PRICE_CHUNKS );
		$more   = 0;
		foreach ( $tokens ? $chunks : array() as $i => $c ) {
			if ( $more >= self::PRICE_CHUNKS_BY_NAME ) { break; }
			if ( $held[ $i ]['count'] >= 5 && ! in_array( $i, $take, true ) && self::chunk_matches_product_token( $c['chunk_text'], $tokens ) ) {
				$take[] = $i;
				$more++;
			}
		}
		sort( $take );
		return array_map( static function ( $i ) use ( $chunks ) { return $chunks[ $i ]; }, $take );
	}

	/** The amounts in a text: how many, and how many digits they hold. A single digit, a date, a time, a phone number, and a fraction are none. PURE. */
	private static function amounts_in( string $text ): array {
		$out = array( 'count' => 0, 'digits' => 0 );
		if ( preg_match_all( '/(?<![\d.,:\/-])\d++(?:[.,\'\x{00A0}\x{202F}]\d++)*+(?![\d:\/-])/u', $text, $m ) ) {
			foreach ( $m[0] as $n ) {
				$d = strlen( (string) preg_replace( '/\D/u', '', $n ) );
				if ( $d >= 2 ) {
					$out['count']++;
					$out['digits'] += $d;
				}
			}
		}
		return $out;
	}

	/**
	 * Does a piece of text name one of the business's products (zkv_product_keywords())? Also when the letters stand apart
	 * ("L A M P"), as a PDF's headings often come out.
	 *
	 * @param string   $chunk_text
	 * @param string[] $tokens     in lower case
	 * @return bool
	 */
	private static function chunk_matches_product_token( $chunk_text, $tokens ) {
		$upper = mb_strtoupper( (string) $chunk_text, 'UTF-8' );
		foreach ( (array) $tokens as $tok ) {
			$tok = mb_strtoupper( trim( (string) $tok ), 'UTF-8' );
			if ( '' === $tok ) { continue; }
			if ( strpos( $upper, $tok ) !== false ) { return true; }
			// Letters that stand apart.
			$compact = preg_replace( '/\s+/', '', $tok );
			if ( mb_strlen( $compact, 'UTF-8' ) > 1 ) {
				$spaced = implode( ' ', mb_str_split( $compact, 1, 'UTF-8' ) );
				if ( '' !== $spaced && strpos( $upper, $spaced ) !== false ) { return true; }
			}
		}
		return false;
	}
}
