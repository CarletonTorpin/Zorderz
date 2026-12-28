<?php
/**
 * ZANA_Chat_List — a person's own chats, kept in order: the list a page at a time, with a search, pinned chats first; a new
 * name, a pin, and deleting one or many; and "What did we say last week about …?", answered with the chats that said it.
 *
 *   GET  {ns}/analytics/sessions?search=&offset=   { sessions: [ { id, title, updated_at, pinned, said? } ], more }
 *   POST {ns}/analytics/session/<id>/title         { title }     → { title }
 *   POST {ns}/analytics/session/<id>/pin           { pinned }    → { pinned }
 *   POST {ns}/analytics/sessions/delete            { ids: [] }   → { deleted: [ ids ] }
 *
 * Every statement carries the person's own id, so another person's chat can be neither read, named, nor deleted, and is
 * answered like one that is not there. An account in Privacy View reads its list (its own admin-ajax road) and changes
 * nothing: a search would tell it whether a real name was ever written. The shared device has one chat at a time and no
 * list (ZANA_Shared_Device). The notes the
 * assistant keeps for a Messages thread are not chats: never listed, found, or deleted here.
 *
 * A deleted chat takes its messages, its queued turns, its deep research, its files, and the figures kept beside it. A turn that is
 * still running for it ends without an answer (ZANA_Background::stopped()).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Chat_List {

	const PAGE       = 30;
	const TITLE_MAX  = 80;
	const SEARCH_MAX = 100;
	const DELETE_MAX = 200;

	/** Chats an answer to "what did we say about …?" names, and characters of what was said. */
	const RECALLED = 5;
	const SAID     = 220;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		$ns  = ZDZ_REST_NS;
		$may = array( __CLASS__, 'may_change' );
		$id  = array( 'id' => array( 'sanitize_callback' => 'absint' ) );
		register_rest_route( $ns, '/analytics/session/(?P<id>\d+)/title', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_title' ), 'permission_callback' => $may, 'args' => $id ) );
		register_rest_route( $ns, '/analytics/session/(?P<id>\d+)/pin', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_pin' ), 'permission_callback' => $may, 'args' => $id ) );
		register_rest_route( $ns, '/analytics/sessions/delete', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_delete' ), 'permission_callback' => $may ) );
	}

	/** May this person keep a list in order: the chat's own rule, never the shared device, never in Privacy View. */
	public static function allowed( int $uid ): bool {
		return $uid > 0 && ! ( class_exists( 'ZANA_LLM_Client' ) && ZANA_LLM_Client::is_shared_device( $uid ) ) && ! ( class_exists( 'ZANA_Pseudonym_Route' ) && ZANA_Pseudonym_Route::is_on( $uid ) );
	}

	public static function may_change(): bool {
		return ZANA_REST::can_access() && self::allowed( (int) get_current_user_id() );
	}

	/* ─────────────────────────── the list ─────────────────────────── */

	/** The notes of Messages threads, as SQL that leaves them out ('' when there are none). */
	public static function no_notes( string $col = 'id' ): string {
		$ids = class_exists( 'ZANA_PV_DM_Agent' ) ? array_filter( array_map( 'intval', (array) ZANA_PV_DM_Agent::session_ids() ) ) : array();
		return $ids ? " AND {$col} NOT IN (" . implode( ',', $ids ) . ')' : '';
	}

	/**
	 * One page of this person's chats, the pinned ones first, then the newest: { sessions, more }. With a search: the chats
	 * whose name or whose messages hold the words, each with the first place that does (`said`).
	 */
	public static function page( int $uid, string $search = '', int $offset = 0, int $limit = self::PAGE ): array {
		global $wpdb;
		$none = array( 'sessions' => array(), 'more' => false );
		if ( $uid <= 0 ) {
			return $none;
		}
		if ( class_exists( 'ZANA_Shared_Device' ) && ZANA_Shared_Device::is( $uid ) ) {
			$one = ZANA_Shared_Device::serves( $uid ) ? ZANA_Shared_Device::chat( $uid ) : null;   // the chat that is open there, and nothing of who asked before
			return null === $one ? $none : array( 'sessions' => array( array( 'id' => (int) $one['id'], 'title' => (string) $one['title'], 'updated_at' => (string) mysql2date( 'c', (string) $one['updated_at'], false ), 'pinned' => false ) ), 'more' => false );
		}
		$t      = ZANA_DB::sessions_table();
		$m      = ZANA_DB::messages_table();
		$limit  = max( 1, min( 100, $limit ) );
		$search = self::allowed( $uid ) ? mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $search ) ), 0, self::SEARCH_MAX ) : '';
		$where  = 'user_id = %d' . self::no_notes() . ( class_exists( 'ZANA_Customer_View' ) ? ZANA_Customer_View::only_since( $uid ) : '' );
		$args   = array( $uid );
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= " AND ( title LIKE %s OR id IN ( SELECT session_id FROM {$m} WHERE user_id = %d AND body LIKE %s ) )";
			array_push( $args, $like, $uid, $like );
		}
		array_push( $args, $limit + 1, max( 0, $offset ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the app's own tables and fixed SQL; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, updated_at, is_pinned, shared_at FROM {$t} WHERE {$where} ORDER BY is_pinned DESC, updated_at DESC, id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );
		$may  = class_exists( 'ZANA_Chat_Sharing' ) && ZANA_Chat_Sharing::may_share( $uid );   // while people may share: which of them administrators can read
		$all  = $may && '' !== ZANA_Chat_Sharing::all_since( $uid );
		$said = '' !== $search && $rows ? self::places( $uid, array_map( 'intval', array_column( $rows, 'id' ) ), $search ) : array();
		return array(
			'sessions' => array_map( function ( $r ) use ( $said, $may, $all ) {
				$id = (int) $r['id'];
				return array( 'id' => $id, 'title' => (string) $r['title'], 'updated_at' => function_exists( 'mysql2date' ) ? (string) mysql2date( 'c', (string) $r['updated_at'], false ) : (string) $r['updated_at'], 'pinned' => ! empty( $r['is_pinned'] ) ) + ( $may ? array( 'shared' => $all || ! empty( $r['shared_at'] ) ) : array() ) + ( isset( $said[ $id ] ) ? array( 'said' => $said[ $id ] ) : array() );
			}, $rows ),
			'more'     => $more,
		);
	}

	/** The first message of each chat that holds the words, cut around them: [ chat id => words ]. */
	private static function places( int $uid, array $ids, string $search ): array {
		global $wpdb;
		$m    = ZANA_DB::messages_table();
		$args = array_merge( array( $uid ), $ids, array( '%' . $wpdb->esc_like( $search ) . '%' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the app's own table; one placeholder for each id.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT session_id, body FROM {$m} WHERE id IN ( SELECT MIN(id) FROM {$m} WHERE user_id = %d AND session_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND body LIKE %s GROUP BY session_id )', $args ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$x = self::around( self::plain( (string) $r['body'] ), $search, 120 );
			if ( '' !== $x ) {
				$out[ (int) $r['session_id'] ] = $x;
			}
		}
		return $out;
	}

	/** A message as plain words: no data block, no card, no mark-up, no access code. */
	public static function plain( string $body ): string {
		$fence = class_exists( 'ZANA_Markers' ) ? ZANA_Markers::data_start() : 'ZDZ-DATA-START';
		$at    = '' !== $fence ? strpos( $body, $fence ) : false;
		$t     = false !== $at ? substr( $body, 0, $at ) : $body;
		$t     = class_exists( 'ZANA_Attach' ) ? ZANA_Attach::unmark( $t ) : $t;
		$t     = (string) preg_replace( '/<!--[\s\S]*?-->/', ' ', $t );
		$t     = (string) preg_replace( '/\[([A-Z][A-Z0-9_]{2,40})(?::[^\]\n]{0,120})?\][\s\S]*?\[\/\1\]/', ' ', $t );
		$t     = (string) preg_replace( '/!?\[([^\]\n]{0,300})\]\([^)\n]*\)/u', '$1', wp_strip_all_tags( $t ) );
		$t     = (string) preg_replace( '/^\s*\|?[-: |]{3,}\|?\s*$/m', ' ', $t );
		$t     = str_replace( array( '**', '__', '`', '|' ), array( '', '', '', ' ' ), $t );
		$t     = (string) preg_replace( '/(?<!\S)[#>*_-]+(?=\s)|(?<=\s)_|_(?=\s|$)/u', '', $t );
		$t     = trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
		return class_exists( 'ZANA_Sealed' ) ? (string) ZANA_Sealed::cut( $t ) : $t;
	}

	/** Some characters of a text around the first place that holds the words; '' when none does. */
	private static function around( string $text, string $words, int $chars ): string {
		$at = mb_stripos( $text, $words );
		if ( false === $at ) {
			return '';
		}
		$from = max( 0, $at - (int) ( ( $chars - mb_strlen( $words ) ) / 2 ) );
		if ( $from > 0 ) {
			$sp   = mb_strpos( $text, ' ', $from );
			$from = false !== $sp && $sp < $at ? $sp + 1 : $from;
		}
		$x = rtrim( mb_substr( $text, $from, $chars ) );
		return ( $from > 0 ? '…' : '' ) . $x . ( $from + $chars < mb_strlen( $text ) ? '…' : '' );
	}

	/* ─────────────────────────── one chat, or many ─────────────────────────── */

	/** A new name; the name as it is kept, or '' when nothing was changed (no words, or no chat of this person's). */
	public static function rename( int $uid, int $id, string $title ): string {
		global $wpdb;
		$title = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $title ) ) ), 0, self::TITLE_MAX );
		$title = class_exists( 'ZANA_Sealed' ) ? (string) ZANA_Sealed::cut( $title ) : $title;
		if ( '' === $title || ! self::owned( $uid, array( $id ) ) ) {
			return '';
		}
		return false !== $wpdb->update( ZANA_DB::sessions_table(), array( 'title' => $title ), array( 'id' => $id, 'user_id' => $uid ), array( '%s' ), array( '%d', '%d' ) ) ? $title : '';
	}

	/** Pinned or not; null when it is no chat of this person's. */
	public static function pin( int $uid, int $id, bool $on ): ?bool {
		global $wpdb;
		if ( ! self::owned( $uid, array( $id ) ) ) {
			return null;
		}
		return false !== $wpdb->update( ZANA_DB::sessions_table(), array( 'is_pinned' => $on ? 1 : 0 ), array( 'id' => $id, 'user_id' => $uid ), array( '%d' ), array( '%d', '%d' ) ) ? $on : null;
	}

	/** Which of these chats are this person's (never the notes of a Messages thread). @return int[] */
	public static function owned( int $uid, array $ids ): array {
		global $wpdb;
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ), function ( $i ) { return $i > 0; } ) ) ), 0, self::DELETE_MAX );
		if ( $uid <= 0 || ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the app's own table; one placeholder for each id.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . ZANA_DB::sessions_table() . ' WHERE user_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')' . self::no_notes(), array_merge( array( $uid ), $ids ) ) ) );
	}

	/** Delete this person's chats among these, with all that is theirs: the ids that went. */
	public static function delete( int $uid, array $ids ): array {
		global $wpdb;
		$own = self::owned( $uid, $ids );
		if ( ! $own ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $own ), '%d' ) );
		$args = array_merge( array( $uid ), $own );
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the app's own tables; one placeholder for each id.
		$gone = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ZANA_DB::sessions_table() . " WHERE user_id = %d AND id IN ({$in})", $args ) );   // first: a turn still running finds no chat to write in
		if ( false === $gone ) {
			return array();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ZANA_DB::messages_table() . " WHERE user_id = %d AND session_id IN ({$in})", $args ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ZANA_DB::jobs_table() . " WHERE user_id = %d AND session_id IN ({$in})", $args ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ZANA_DB::reads_table() . " WHERE user_id = %d AND session_id IN ({$in})", $args ) );
		if ( class_exists( 'ZANA_Research_Store' ) && ZANA_Research_Store::installed() ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ZANA_Research_Store::table() . " WHERE user_id = %d AND session_id IN ({$in})", $args ) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		if ( class_exists( 'ZANA_Attach' ) ) {
			ZANA_Attach::forget( $uid, $own );
		}
		if ( class_exists( 'ZANA_Agg_Lane' ) ) {
			ZANA_Agg_Lane::forget_sessions( $own );
		}
		return $own;
	}

	/* ─────────────────────────── the routes ─────────────────────────── */

	private static function gone_error(): WP_Error {
		return new WP_Error( 'zana_chat', __( 'That chat is not here any more.', 'zorderz' ), array( 'status' => 404 ) );
	}

	public static function rest_title( WP_REST_Request $req ) {
		$raw   = $req->get_param( 'title' );
		$title = self::rename( (int) get_current_user_id(), (int) $req->get_param( 'id' ), is_scalar( $raw ) ? (string) $raw : '' );
		if ( '' === $title ) {
			return is_scalar( $raw ) && '' === trim( (string) $raw ) ? new WP_Error( 'zana_chat', __( 'Type a name first.', 'zorderz' ), array( 'status' => 400 ) ) : self::gone_error();
		}
		return rest_ensure_response( array( 'title' => $title ) );
	}

	public static function rest_pin( WP_REST_Request $req ) {
		$on = self::pin( (int) get_current_user_id(), (int) $req->get_param( 'id' ), (bool) rest_sanitize_boolean( $req->get_param( 'pinned' ) ) );
		return null === $on ? self::gone_error() : rest_ensure_response( array( 'pinned' => $on ) );
	}

	public static function rest_delete( WP_REST_Request $req ) {
		return rest_ensure_response( array( 'deleted' => self::delete( (int) get_current_user_id(), (array) $req->get_param( 'ids' ) ) ) );
	}

	/* ─────────────────────────── "what did we say about …?" ─────────────────────────── */

	/** A question about the person's own earlier chats: { about: the words, period: array|null }, or null. */
	public static function recall_asked( string $question ): ?array {
		$q = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( array( "\u{2019}", "\u{2018}" ), "'", $question ) ), " \t?.!" );
		if ( '' === $q || mb_strlen( $q ) > 200 ) {
			return null;
		}
		$chat = '(?:chats?|conversations?)';
		$ways = array(
			'what (?:did|had|have) (?:we|i|you) (?:say|said|talk(?:ed)?|discuss(?:ed)?|decided?|agreed?|ask(?:ed)?(?: you)?|tell me|told me|come up with|came up with|find|found)\b(.*)',
			'(?:did|have) (?:we|i) (?:ever |already )?(?:talk(?:ed)?|discuss(?:ed)?|ask(?:ed)?(?: you)?|chat(?:ted)?)\b(.*)',
			'(?:find|show(?: me)?|open|search|look (?:up|in|through)) (?:the|my|our|all)? ?(?:earlier |previous |past |old |last )?' . $chat . '\b(.*)',
			'(?:which|what) ' . $chat . ' (?:was|were|is|are|did|had)\b(.*)',
			'(?:when|where) did (?:we|i) (?:talk|discuss|ask|chat|say)\b(.*)',
			'in (?:an?|the|my|our|which) (?:earlier|previous|past|last|old) ' . $chat . '\b(.*)',
		);
		foreach ( $ways as $w ) {
			if ( ! preg_match( '/^(?:please |can you |could you |so |and |ok,? |hey,? )*' . $w . '$/iu', $q, $m ) ) {
				continue;
			}
			$rest = ZANA_Ledger_Answers::norm( $m[1] );
			$p    = ZANA_Ledger_Periods::period_in( $rest );
			if ( false === $p ) {
				$p = null;
			}
			$about = null === $p ? $rest : ZANA_Ledger_Periods::without( $rest );
			$about = trim( (string) preg_replace( '/^(?:.*?\b)??(?:about|regarding|concerning|on|of|with|for|that (?:had|has|mentions?|mentioned))\b/u', '', ' ' . $about, 1, $n ) );
			$about = trim( (string) preg_replace( '/^(?:the|a|an|my|our|to|you)\s+|\s+(?:in|on|to you|with you|again|before|earlier|then|here|in (?:a|an|the|my|our) (?:earlier |previous |past |last )?(?:chat|conversation)s?)$/u', '', $about ), " ,.'\"" );
			if ( ( ! $n || '' === $about ) && null === $p ) {
				return null;   // about nothing, and at no time
			}
			return array( 'about' => $n ? mb_substr( $about, 0, self::SEARCH_MAX ) : '', 'period' => $p );
		}
		return null;
	}

	/** The answer: the person's own chats that said it, newest first, each with what was said and a link that opens it. */
	public static function recall( int $uid, string $question, int $this_chat = 0 ): ?string {
		$f = self::allowed( $uid ) ? self::recall_asked( $question ) : null;
		if ( null === $f ) {
			return null;
		}
		$hits = self::find( $uid, $f['about'], $f['period'], $this_chat );
		$what = trim( (string) preg_replace( '/[<>\[\]*_`~\\\\|]/', '', $f['about'] ) );
		if ( ! $hits ) {
			return '' !== $what
				/* translators: %s: what somebody looked for */
				? sprintf( __( 'I found nothing about "%s" in your earlier chats.', 'zorderz' ), $what ) . ( null !== $f['period'] ? ' ' . __( 'Ask without the dates to look through all of them.', 'zorderz' ) : '' )
				: __( 'You have no earlier chats from that time.', 'zorderz' );
		}
		$out = array( '' !== $what
			/* translators: %s: what somebody looked for */
			? sprintf( __( 'From your earlier chats about "%s":', 'zorderz' ), $what )
			: __( 'Your chats from that time:', 'zorderz' ), '' );
		foreach ( $hits as $h ) {
			$title = trim( (string) preg_replace( '/[<>\[\]()*_`~\\\\|]/', '', $h['title'] ) );
			$out[] = '- [' . ( '' !== $title ? $title : __( 'Chat', 'zorderz' ) ) . '](#zana-session=' . (int) $h['id'] . ') · ' . $h['day'] . ( '' !== $h['said'] ? "\n  " . ( 'user' === $h['role'] ? __( 'You:', 'zorderz' ) : __( 'The assistant:', 'zorderz' ) ) . ' ' . $h['said'] : '' );
		}
		return implode( "\n", $out );
	}

	/** Chats of this person's, other than this one: whole words first as written, else every word somewhere in the chat. */
	private static function find( int $uid, string $about, ?array $p, int $this_chat ): array {
		global $wpdb;
		$s     = ZANA_DB::sessions_table();
		$m     = ZANA_DB::messages_table();
		$when  = '';
		$dates = array();
		if ( null !== $p ) {
			$when  = ' AND m.created_at >= %s AND m.created_at < %s';
			$dates = array( $p[0] . ' 00:00:00', gmdate( 'Y-m-d', strtotime( $p[1] . ' 12:00:00 UTC' ) + 86400 ) . ' 00:00:00' );
		}
		$base = "SELECT s.id, s.title, MAX(m.id) AS mid FROM {$s} s JOIN {$m} m ON m.session_id = s.id WHERE s.user_id = %d AND m.user_id = %d AND s.id <> %d" . self::no_notes( 's.id' ) . $when;
		$args = array_merge( array( $uid, $uid, $this_chat ), $dates );
		$tail = ' GROUP BY s.id, s.title ORDER BY mid DESC LIMIT ' . self::RECALLED;
		$like = function ( string $w ) use ( $wpdb ): string { return '%' . $wpdb->esc_like( $w ) . '%'; };
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the app's own tables and fixed SQL; every value is a placeholder.
		if ( '' === $about ) {
			$rows = $wpdb->get_results( $wpdb->prepare( $base . $tail, $args ), ARRAY_A );
			$word = '';
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( $base . ' AND ( m.body LIKE %s OR s.title LIKE %s )' . $tail, array_merge( $args, array( $like( $about ), $like( $about ) ) ) ), ARRAY_A );
			$word = $about;
			$each = array_slice( array_values( array_filter( explode( ' ', $about ), function ( $w ) { return mb_strlen( $w ) > 2; } ) ), 0, 5 );
			if ( ! $rows && count( $each ) > 1 ) {
				$sql = $base;
				$a   = $args;
				foreach ( $each as $w ) {
					$sql .= " AND EXISTS ( SELECT 1 FROM {$m} x WHERE x.session_id = s.id AND x.user_id = %d AND x.body LIKE %s )";
					array_push( $a, $uid, $like( $w ) );
				}
				$rows = $wpdb->get_results( $wpdb->prepare( $sql . $tail, $a ), ARRAY_A );
				usort( $each, function ( $x, $y ) { return mb_strlen( $y ) <=> mb_strlen( $x ); } );
				$word = $each[0];
			}
		}
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$msg   = '' !== $word ? $wpdb->get_row( $wpdb->prepare( "SELECT m.role, m.body, m.created_at FROM {$m} m WHERE m.session_id = %d AND m.user_id = %d AND m.body LIKE %s" . $when . ' ORDER BY m.id DESC LIMIT 1', array_merge( array( (int) $r['id'], $uid, $like( $word ) ), $dates ) ), ARRAY_A ) : null;
			$msg   = is_array( $msg ) ? $msg : (array) $wpdb->get_row( $wpdb->prepare( "SELECT m.role, m.body, m.created_at FROM {$m} m WHERE m.id = %d", (int) $r['mid'] ), ARRAY_A );
			$body  = (string) ( $msg['body'] ?? '' );
			if ( class_exists( 'ZANA_Copy_Age' ) && 'assistant' === ( $msg['role'] ?? '' ) ) {
				$body = (string) ( ZANA_Copy_Age::history( array( array( 'role' => 'assistant', 'content' => $body ) ) )[0]['content'] ?? '' );   // old figures keep their age, and none are shown to a question about pay
			}
			$plain = self::plain( $body );
			$said  = '' !== $word ? self::around( $plain, $word, self::SAID ) : '';
			$said  = '' !== $said ? $said : ( mb_strlen( $plain ) > self::SAID ? rtrim( mb_substr( $plain, 0, self::SAID ) ) . '…' : $plain );
			$day   = substr( (string) ( $msg['created_at'] ?? '' ), 0, 10 );
			$out[] = array( 'id' => (int) $r['id'], 'title' => (string) $r['title'], 'role' => (string) ( $msg['role'] ?? '' ), 'said' => $said,
				'day' => '' !== $day ? gmdate( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y', strtotime( $day . ' 12:00:00 UTC' ) ) : '' );
		}
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		return $out;
	}
}
