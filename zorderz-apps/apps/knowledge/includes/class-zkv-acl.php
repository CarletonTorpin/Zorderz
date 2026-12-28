<?php
/**
 * ZKV_ACL - who may see which document. The one rule; every query of the Vault carries it.
 *
 * A document is there for a person when
 *   - it is no transcript and the ordinary rule lets them see it (administrators: all of them; everyone else: those for
 *     all employees), or
 *   - it is a private transcript and they speak in it (a row in zkv_doc_parties), or, to view it only, somebody who
 *     speaks in it shared all of it with them and that share is active.
 * Administrators have no way in to a transcript they do not speak in. Whether a document IS a transcript is asked of one
 * column only, visibility = 'transcript_private': a query that forgets this class and asks for 'all_employees', as the
 * ordinary ones do, then hides a transcript instead of showing it.
 *
 * TWO MODES, each its own method:
 *   sql_where_chat( $uid, $alias )   the chat (ZKV_ZANA_Bridge). A share is never counted: it lets a person read, and never
 *                                    changes what the chat may answer from. A Private document is never there.
 *   sql_where_view( $uid, $alias )   everything a person looks at: the list, the search, REST, the file. An excerpt does
 *                                    not count here; it is shown from its own stored copy.
 *
 * Both return SQL that begins with " AND ", holds no placeholders, and carries only whole numbers and fixed words, so it
 * fits into a prepared query and into a plain one alike. The transcripts a person may see are looked up once per request
 * and written into it as a list of ids.
 *
 * Fails closed: signed out or unknown, the rule is " AND visibility = 'all_employees'".
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_ACL {

	/** What visibility says of a transcript. Nothing else is asked. */
	const VIS_TRANSCRIPT = 'transcript_private';

	/** Per-request caches: uid → int[] of doc ids. */
	private static $party_cache = array();
	private static $whole_share_cache = array();

	// ──────────────────────────────────────────────────────────────
	//  The predicate
	// ──────────────────────────────────────────────────────────────

	/**
	 * The chat's rule.
	 *
	 * @param int    $uid   Requesting WP user id (server-derived, never model-supplied).
	 * @param string $alias Alias of wp_zkv_documents in the caller's query.
	 * @return string Placeholder-free SQL fragment beginning with " AND ".
	 */
	public static function sql_where_chat( $uid, $alias = 'd' ) {
		$ids = self::party_doc_ids( (int) $uid );
		// The chat rule never admits a Private document - not to anyone, admins included.
		$a = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $alias );
		return self::build_fragment( (int) $uid, $alias, $ids ) . ' AND ' . ( '' !== $a ? $a : 'd' ) . '.is_private = 0';
	}

	/**
	 * The rule for everything a person looks at.
	 *
	 * @param int    $uid   Requesting WP user id.
	 * @param string $alias Alias of wp_zkv_documents in the caller's query.
	 * @return string Placeholder-free SQL fragment beginning with " AND ".
	 */
	public static function sql_where_view( $uid, $alias = 'd' ) {
		$uid = (int) $uid;
		$ids = array_values( array_unique( array_merge(
			self::party_doc_ids( $uid ),
			self::whole_share_doc_ids( $uid )
		) ) );
		return self::build_fragment( $uid, $alias, $ids );
	}

	/**
	 * Put the rule together.
	 *
	 * Not an administrator, no transcripts: " AND {a}.visibility = 'all_employees'"
	 * Administrator, no transcripts:        " AND {a}.visibility <> 'transcript_private'"
	 * With transcripts, either is widened:  " AND ( ... OR ( {a}.visibility = 'transcript_private' AND {a}.id IN (...) ) )"
	 *
	 * The last part says 'transcript_private' again, so a row left in zkv_doc_parties never widens the rule for a document
	 * that is an ordinary one now.
	 */
	private static function build_fragment( $uid, $alias, array $ids ) {
		$alias = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $alias );
		if ( '' === $alias ) { $alias = 'd'; }
		$vis = self::VIS_TRANSCRIPT; // constant literal, no user input

		// Normal (non-transcript) half — today's exact behavior.
		if ( $uid > 0 && self::is_admin_user( $uid ) ) {
			$normal = "{$alias}.visibility <> '{$vis}'";
		} else {
			$normal = "{$alias}.visibility = 'all_employees'";
		}

		$ids = array_values( array_filter( array_map( 'intval', $ids ), function ( $v ) {
			return $v > 0;
		} ) );

		if ( empty( $ids ) || $uid <= 0 ) {
			return " AND {$normal}";
		}

		$in = implode( ',', $ids );
		return " AND ( {$normal} OR ( {$alias}.visibility = '{$vis}' AND {$alias}.id IN ({$in}) ) )";
	}

	// ──────────────────────────────────────────────────────────────
	//  Pre-resolved id sets (per-request cached)
	// ──────────────────────────────────────────────────────────────

	/**
	 * The transcripts this person speaks in: what the chat may use.
	 *
	 * @return int[]
	 */
	public static function party_doc_ids( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) { return array(); }
		if ( isset( self::$party_cache[ $uid ] ) ) { return self::$party_cache[ $uid ]; }

		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.document_id
			 FROM {$wpdb->prefix}zkv_doc_parties p
			 WHERE p.user_id = %d",
			$uid
		) );
		self::$party_cache[ $uid ] = array_map( 'intval', (array) $ids );
		return self::$party_cache[ $uid ];
	}

	/**
	 * The transcripts shared whole with this person by a share that is active now, so an end or a stop counts from their
	 * next click.
	 *
	 * @return int[]
	 */
	public static function whole_share_doc_ids( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) { return array(); }
		if ( isset( self::$whole_share_cache[ $uid ] ) ) { return self::$whole_share_cache[ $uid ]; }

		global $wpdb;
		$now = esc_sql( current_time( 'mysql' ) );
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT s.document_id
			 FROM {$wpdb->prefix}zkv_doc_shares s
			 WHERE s.shared_with = %d
			   AND s.scope = 'whole'
			   AND s.revoked_at IS NULL
			   AND ( s.expires_at IS NULL OR s.expires_at > '{$now}' )",
			$uid
		) );
		self::$whole_share_cache[ $uid ] = array_map( 'intval', (array) $ids );
		return self::$whole_share_cache[ $uid ];
	}

	/** Drop the per-request caches (call after any party/share mutation). */
	public static function reset_cache() {
		self::$party_cache       = array();
		self::$whole_share_cache = array();
	}

	// ──────────────────────────────────────────────────────────────
	//  Point checks
	// ──────────────────────────────────────────────────────────────

	/** Does this person speak in this transcript? */
	public static function is_party( $uid, $doc_id ) {
		return in_array( (int) $doc_id, self::party_doc_ids( (int) $uid ), true );
	}

	/**
	 * May this person open the WHOLE document? They speak in it, or were given all of it. An excerpt is not enough.
	 */
	public static function can_view_whole( $uid, $doc_id ) {
		$doc_id = (int) $doc_id;
		if ( self::is_party( $uid, $doc_id ) ) { return true; }
		return in_array( $doc_id, self::whole_share_doc_ids( (int) $uid ), true );
	}

	/** A document's title, for somebody who may open it; '' for everybody else: a title can say what they may not know. */
	public static function title_for( int $uid, int $doc_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT d.title FROM {$wpdb->prefix}zkv_documents d WHERE d.id = %d", $doc_id ) . self::sql_where_view( $uid, 'd' ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the rule is a fragment without input, as in every other query here
	}

	/** Is this visibility value the transcript marker? */
	public static function is_transcript_visibility( $visibility ) {
		return self::VIS_TRANSCRIPT === (string) $visibility;
	}

	/** Is this document a transcript (by id)? */
	public static function is_transcript( $doc_id ) {
		global $wpdb;
		$vis = $wpdb->get_var( $wpdb->prepare(
			"SELECT visibility FROM {$wpdb->prefix}zkv_documents WHERE id = %d",
			(int) $doc_id
		) );
		return self::is_transcript_visibility( $vis );
	}

	/** WP user ids of all parties of a document. @return int[] */
	public static function party_user_ids( $doc_id ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT user_id FROM {$wpdb->prefix}zkv_doc_parties WHERE document_id = %d",
			(int) $doc_id
		) );
		return array_map( 'intval', (array) $ids );
	}

	/** Full party rows (user_id, speaker_label, match_method) for UI/audit. */
	public static function parties( $doc_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT user_id, speaker_label, match_method, created_at
			 FROM {$wpdb->prefix}zkv_doc_parties
			 WHERE document_id = %d ORDER BY id ASC",
			(int) $doc_id
		), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One ACTIVE excerpt made for this person, by the share's id, with its stored text; else null. The only thing the excerpt
	 * page reads.
	 */
	public static function active_excerpt_share( $share_id, $uid ) {
		global $wpdb;
		$now = esc_sql( current_time( 'mysql' ) );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT s.* FROM {$wpdb->prefix}zkv_doc_shares s
			 WHERE s.id = %d
			   AND s.shared_with = %d
			   AND s.scope = 'excerpt'
			   AND s.revoked_at IS NULL
			   AND ( s.expires_at IS NULL OR s.expires_at > '{$now}' )",
			(int) $share_id, (int) $uid
		), ARRAY_A );
		return $row ?: null;
	}

	/** All live shares on a document (for the party-facing "Shared with" list). */
	public static function live_shares( $doc_id ) {
		global $wpdb;
		$now = esc_sql( current_time( 'mysql' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.id, s.shared_by, s.shared_with, s.scope, s.excerpt_mode,
			        s.expires_at, s.created_at
			 FROM {$wpdb->prefix}zkv_doc_shares s
			 WHERE s.document_id = %d
			   AND s.revoked_at IS NULL
			   AND ( s.expires_at IS NULL OR s.expires_at > '{$now}' )
			 ORDER BY s.id DESC",
			(int) $doc_id
		), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** Active excerpt shares held BY a user (recipient side, for their list). */
	public static function excerpt_shares_for( $uid ) {
		global $wpdb;
		$now = esc_sql( current_time( 'mysql' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.id, s.document_id, s.shared_by, s.expires_at, s.created_at
			 FROM {$wpdb->prefix}zkv_doc_shares s
			 WHERE s.shared_with = %d
			   AND s.scope = 'excerpt'
			   AND s.revoked_at IS NULL
			   AND ( s.expires_at IS NULL OR s.expires_at > '{$now}' )
			 ORDER BY s.id DESC",
			(int) $uid
		), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	// ──────────────────────────────────────────────────────────────
	//  Administrators
	// ──────────────────────────────────────────────────────────────

	/**
	 * Is this an administrator, as the platform says it? Counts for ordinary documents only, never for a transcript.
	 */
	public static function is_admin_user( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) { return false; }
		if ( class_exists( 'ZDZ_User_Roles' ) ) {
			$user  = get_userdata( $uid );
			$roles = (array) ( $user ? $user->roles : array() );
			$role  = ! empty( $roles ) ? $roles[0] : '';
			return ZDZ_User_Roles::is_admin_role( $role );
		}
		return user_can( $uid, 'manage_options' );
	}

	/**
	 * Is this account the shared device? The platform's trait (ZDZ_User_Roles::is_shared_device(): the shared-device
	 * capability, whichever role carries it, or the shared-device role); the role slug alone only on an older theme.
	 * The shared device never files knowledge, is never a party to a private document and never receives one.
	 *
	 * @param WP_User|object|int $user
	 */
	public static function is_shared_device( $user ) {
		$uid = is_object( $user ) ? (int) ( $user->ID ?? 0 ) : (int) $user;
		if ( $uid <= 0 ) { return false; }
		if ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) ) {
			return true;
		}
		$u = is_object( $user ) ? $user : get_userdata( $uid );
		return $u && in_array( 'zdz_general', (array) ( $u->roles ?? array() ), true );
	}

	/**
	 * May this person add documents: the platform's permission "Knowledge Vault Uploads", by role or their own. The one
	 * question of every road a document comes by: the upload form (a file or pasted text), the chat, and an email.
	 */
	public static function may_upload( int $uid ): bool {
		return $uid > 0 && ( ! class_exists( 'ZDZ_Data_Permissions' ) || ZDZ_Data_Permissions::can( $uid, 'upload_to_knowledge_vault' ) );
	}

	/** What somebody is told who may not. */
	public static function no_upload(): string {
		return __( 'Your account may not add documents to Knowledge. An administrator can change that.', 'zorderz' );
	}

	// ──────────────────────────────────────────────────────────────
	//  Audit log
	// ──────────────────────────────────────────────────────────────

	/**
	 * Write a transcript/share event to wp_zkv_access_log.
	 * action ≤ 30 chars (column limit); detail lands in search_query (≤500).
	 */
	public static function log( $action, $doc_id = 0, $actor_uid = 0, $detail = '' ) {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'zkv_access_log', array(
			'user_id'      => (int) ( $actor_uid ?: get_current_user_id() ),
			'action'       => substr( (string) $action, 0, 30 ),
			'document_id'  => (int) $doc_id ?: null,
			'search_query' => substr( (string) $detail, 0, 500 ),
			'context'      => 'transcript',
			'created_at'   => current_time( 'mysql' ),
		) );
	}
}
