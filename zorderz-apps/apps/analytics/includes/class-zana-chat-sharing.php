<?php
/**
 * ZANA_Chat_Sharing: a person shares one of their chats, or all of them, with the administrators, and an administrator reads
 * what was shared.
 *
 * Off as it ships (Zorderz → Chat, "People may share chats with administrators"; an Identity Pack: rules.yml
 * `chat.share_with_admins`). The rule is the same at every door (gate()), and what it does not say is refused:
 *
 *   - ONLY THE PERSON SHARES. Nobody else can switch it on for them, and an administrator cannot ask for it here. Sharing one
 *     chat shares that chat, sharing all of them every chat there is and every one to come; both from that moment until the
 *     person stops it. Stopping counts at once. Stopping "all" takes back everything, the chats shared one by one as well.
 *   - ONLY AN ADMINISTRATOR READS (ZDZ_Hierarchy::is_admin()), as themselves: nobody signs in as anybody. The chat is asked
 *     for its owner each time, so a number typed by hand opens nothing that was not shared.
 *   - NEVER, ON EITHER SIDE: the shared device (it is no person and cannot agree for everybody), Demo Mode, or an account in
 *     Privacy View. The notes the assistant keeps for a Messages thread are no chats and are never there.
 *   - READING CHANGES NOTHING. There is no way here to write in, name, or delete somebody else's chat.
 *   - EVERY READING IS WRITTEN DOWN, in the site's activity log and in a list the person sees with the chat: who, when.
 *     A reading that cannot be written down does not happen. The lists an administrator opens and what is refused are in the
 *     log too (a refusal at most once a minute). What was said in a chat is never in the log, nor is its name.
 *
 * What an administrator sees is the words of the chat (readable()). Messages out of the person's own mailbox, an app's card
 * shared with a question, and files are named and not shown: their own apps say who may see them.
 *
 * Turning the setting off takes back everything that was shared.
 *
 *   GET  {ns}/analytics/sharing                  the person's own: { all, since, one: how many chats alone, opened: [ { who, title, at } ] }
 *   POST {ns}/analytics/sharing                  { all: bool } → the same
 *   POST {ns}/analytics/session/<id>/share       { shared: bool } → { shared }
 *   GET  {ns}/analytics/shared                   an administrator: { people: [ { id, name, chats, last } ] }
 *   GET  {ns}/analytics/shared/<person>?search=  … { name, chats: [ { id, title, updated_at, messages } ] }
 *   GET  {ns}/analytics/shared/chat/<id>         … { name, title, messages: [ { role, body, created_at } ] }
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Chat_Sharing {

	const OPTION = 'zana_share_with_admins';   // '1': people may share; as it ships they may not
	const META   = 'zana_shares_chats';        // user meta: since when (site time) all of this person's chats are shared

	const PEOPLE   = 200;
	const CHATS    = 100;
	const MESSAGES = 1000;
	const OPENED   = 20;   // readings a person is shown

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'switched' ), 10, 0 );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'switched' ), 10, 0 );
		add_action( 'delete_option_' . self::OPTION, array( __CLASS__, 'switched' ), 10, 0 );
	}

	/* ─────────────────────────── who ─────────────────────────── */

	public static function on(): bool {
		return '1' === (string) get_option( self::OPTION, '0' );
	}

	/** Is this account a person who can share or read at all? */
	private static function person( int $uid ): bool {
		return $uid > 0
			&& ! ZANA_LLM_Client::is_shared_device( $uid )
			&& ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) )
			&& ! ( class_exists( 'ZDZ_Kiosk_Demo' ) && ZDZ_Kiosk_Demo::is_active() )
			&& false !== get_userdata( $uid );
	}

	/** May this person share chats of their own? */
	public static function may_share( int $uid ): bool {
		return self::on() && self::person( $uid )
			&& ( ! class_exists( 'ZDZ_Plugin_API' ) || ZDZ_Plugin_API::user_can_access_app( $uid, ZANA_APP_ID ) );
	}

	/** May this person read what others shared? */
	public static function may_read( int $uid ): bool {
		return self::on() && self::person( $uid ) && class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $uid );
	}

	/** Since when all of this person's chats are shared (site time); '' when they are not. */
	public static function all_since( int $uid ): string {
		$since = self::on() && self::person( $uid ) ? get_user_meta( $uid, self::META, true ) : '';
		return is_string( $since ) && preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $since ) ? $since : '';
	}

	/**
	 * The one rule: may $reader read this chat now? $chat is its row as it stands in the table: { user_id, shared_at }.
	 */
	public static function gate( int $reader, array $chat ): bool {
		$owner = (int) ( $chat['user_id'] ?? 0 );
		return $owner > 0 && $owner !== $reader && self::may_read( $reader ) && self::person( $owner )
			&& ( '' !== self::all_since( $owner ) || '' !== (string) ( $chat['shared_at'] ?? '' ) );
	}

	/* ─────────────────────────── the person's side ─────────────────────────── */

	/** Share all of one's own chats, or take everything back. */
	public static function share_all( int $uid, bool $on ): bool {
		global $wpdb;
		if ( ! self::may_share( $uid ) ) {
			return false;
		}
		if ( $on ) {
			if ( '' === self::all_since( $uid ) ) {
				update_user_meta( $uid, self::META, current_time( 'mysql' ) );
				self::log( $uid, 'chat_share_on', __( 'Shared all of their chats with the administrators', 'zorderz' ), array() );
			}
			return '' !== self::all_since( $uid );
		}
		delete_user_meta( $uid, self::META );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZANA_DB::sessions_table() . ' SET shared_at = NULL WHERE user_id = %d AND shared_at IS NOT NULL', $uid ) );   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the value is bound
		self::log( $uid, 'chat_share_off', __( 'Stopped sharing their chats', 'zorderz' ), array() );
		return '' === self::all_since( $uid );
	}

	/** Share one of one's own chats, or stop: how it is now, or null when it is no chat of this person's. */
	public static function share_one( int $uid, int $session_id, bool $on ): ?bool {
		global $wpdb;
		if ( ! self::may_share( $uid ) || ! ZANA_Chat_List::owned( $uid, array( $session_id ) ) ) {
			return null;
		}
		if ( $on === self::one_shared( $uid, $session_id ) ) {
			return $on;
		}
		if ( false === $wpdb->update( ZANA_DB::sessions_table(), array( 'shared_at' => $on ? current_time( 'mysql' ) : null ), array( 'id' => $session_id, 'user_id' => $uid ), array( '%s' ), array( '%d', '%d' ) ) ) {
			return null;
		}
		self::log( $uid, $on ? 'chat_share_on' : 'chat_share_off', $on
			/* translators: %d: a chat's number */
			? sprintf( __( 'Shared chat %d with the administrators', 'zorderz' ), $session_id )
			/* translators: %d: a chat's number */
			: sprintf( __( 'Stopped sharing chat %d', 'zorderz' ), $session_id ), array( 'chat' => $session_id ) );
		return $on;
	}

	private static function one_shared( int $uid, int $session_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZANA_DB::sessions_table() . ' WHERE id = %d AND user_id = %d AND shared_at IS NOT NULL', $session_id, $uid ) );   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the values are bound
	}

	/** How it stands with a person's own chats, and who opened them, the latest first. */
	public static function mine( int $uid ): array {
		global $wpdb;
		$since = self::all_since( $uid );
		return array(
			'all'    => '' !== $since,
			'since'  => '' !== $since ? (string) mysql2date( 'c', $since, false ) : '',
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the value is bound
			'one'    => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZANA_DB::sessions_table() . ' WHERE user_id = %d AND shared_at IS NOT NULL', $uid ) ),
			'opened' => self::opened( $uid ),
		);
	}

	/** Who of the administrators opened this person's chats, or one of them, the latest first: { who, title, at }. */
	public static function opened( int $uid, int $session_id = 0, int $limit = self::OPENED ): array {
		global $wpdb;
		$r = ZANA_DB::reads_table();
		$s = ZANA_DB::sessions_table();
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the app's own tables; every value is bound
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.reader_id, r.read_at, s.title FROM {$r} r LEFT JOIN {$s} s ON s.id = r.session_id WHERE r.user_id = %d" . ( $session_id > 0 ? ' AND r.session_id = %d' : '' ) . ' ORDER BY r.id DESC LIMIT %d', $session_id > 0 ? array( $uid, $session_id, $limit ) : array( $uid, $limit ) ), ARRAY_A );
		return array_map( static function ( $x ) {
			return array( 'who' => self::name( (int) $x['reader_id'] ), 'title' => (string) ( $x['title'] ?? '' ), 'at' => (string) mysql2date( 'c', (string) $x['read_at'], false ) );
		}, is_array( $rows ) ? $rows : array() );
	}

	/** What the page says over one of the person's own chats: { shared, all, opened }, or null while it has nothing to say. */
	public static function of_chat( int $uid, int $session_id ): ?array {
		if ( ! self::may_share( $uid ) || ! ZANA_Chat_List::owned( $uid, array( $session_id ) ) ) {
			return null;
		}
		$all    = '' !== self::all_since( $uid );
		$opened = self::opened( $uid, $session_id, 3 );
		$shared = $all || self::one_shared( $uid, $session_id );
		return $shared || $opened ? array( 'shared' => $shared, 'all' => $all, 'opened' => $opened ) : null;
	}

	/**
	 * The setting was changed. Off: nothing stays shared. On: nothing was shared until now either, also not what came with chats
	 * that were moved here from another site (Company Data) while it was off: whom a person shared with there were other people.
	 */
	public static function switched(): void {
		global $wpdb;
		delete_metadata( 'user', 0, self::META, '', true );
		$wpdb->query( 'UPDATE ' . ZANA_DB::sessions_table() . ' SET shared_at = NULL WHERE shared_at IS NOT NULL' );   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; no value
	}

	/* ─────────────────────────── the administrator's side ─────────────────────────── */

	/** Everybody who shares something: { id, name, chats: how many can be read, last: when one was last used }, the latest first. */
	public static function people( int $reader ): ?array {
		global $wpdb;
		if ( ! self::may_read( $reader ) ) {
			self::refused( $reader, 'people' );
			return null;
		}
		$s   = ZANA_DB::sessions_table();
		$all = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s LIMIT %d", self::META, self::PEOPLE ) ) );
		$one = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$s} WHERE shared_at IS NOT NULL LIMIT %d", self::PEOPLE ) ) );   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's own name
		$out = array();
		foreach ( array_unique( array_merge( $all, $one ) ) as $uid ) {
			if ( $uid === $reader || ! self::person( $uid ) || ( '' === self::all_since( $uid ) && ! in_array( $uid, $one, true ) ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the app's own table; the value is bound
			$r     = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, MAX(updated_at) AS t FROM {$s} WHERE user_id = %d" . self::only_shared( $uid ), $uid ), ARRAY_A );
			$out[] = array( 'id' => $uid, 'name' => self::name( $uid ), 'chats' => (int) ( $r['n'] ?? 0 ), 'last' => ! empty( $r['t'] ) ? (string) mysql2date( 'c', (string) $r['t'], false ) : '' );
		}
		usort( $out, static function ( $a, $b ) { return array( $b['last'], $a['name'] ) <=> array( $a['last'], $b['name'] ); } );
		self::log( $reader, 'chat_shared_people', __( 'Opened the list of people who share chats', 'zorderz' ), array( 'count' => count( $out ) ) );
		return $out;
	}

	/** Which of a person's chats are shared, as SQL: all of them, or the ones shared alone; never the notes of a Messages thread. */
	private static function only_shared( int $uid ): string {
		return ZANA_Chat_List::no_notes() . ( '' !== self::all_since( $uid ) ? '' : ' AND shared_at IS NOT NULL' );
	}

	/** One person's shared chats by name, never what was said in them; $search looks in the names. Null when there are none to read. */
	public static function chats( int $reader, int $uid, string $search = '' ): ?array {
		global $wpdb;
		$s = ZANA_DB::sessions_table();
		$m = ZANA_DB::messages_table();
		$any = $uid > 0 && $uid !== $reader && self::may_read( $reader ) && self::person( $uid )
			&& ( '' !== self::all_since( $uid ) || $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$s} WHERE user_id = %d AND shared_at IS NOT NULL LIMIT 1", $uid ) ) );   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's own name
		if ( ! $any ) {
			self::refused( $reader, 'chats', $uid );
			return null;
		}
		$search = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $search ) ), 0, ZANA_Chat_List::SEARCH_MAX );
		$args   = array( $uid );
		$where  = 'user_id = %d' . self::only_shared( $uid );
		if ( '' !== $search ) {
			$where .= ' AND title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$args[] = self::CHATS;
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the app's own tables and fixed SQL; every value is a placeholder
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, updated_at, ( SELECT COUNT(*) FROM {$m} x WHERE x.session_id = {$s}.id ) AS n FROM {$s} WHERE {$where} ORDER BY updated_at DESC, id DESC LIMIT %d", $args ), ARRAY_A );
		$out  = array_map( static function ( $r ) {
			return array( 'id' => (int) $r['id'], 'title' => (string) $r['title'], 'updated_at' => (string) mysql2date( 'c', (string) $r['updated_at'], false ), 'messages' => (int) $r['n'] );
		}, is_array( $rows ) ? $rows : array() );
		/* translators: %s: a person's name */
		self::log( $reader, 'chat_shared_list', sprintf( __( 'Opened the list of chats shared by %s', 'zorderz' ), self::name( $uid ) ), array( 'person' => $uid, 'count' => count( $out ) ) );
		return array( 'name' => self::name( $uid ), 'chats' => $out );
	}

	/** One shared chat, to read. Null when it is not shared, is not there, or the reading could not be written down. */
	public static function read( int $reader, int $session_id ): ?array {
		global $wpdb;
		$s = ZANA_DB::sessions_table();
		$r = $session_id > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id, title, shared_at FROM {$s} WHERE id = %d", $session_id ), ARRAY_A ) : null;   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's own name
		if ( ! is_array( $r ) || ! self::gate( $reader, $r ) || ( class_exists( 'ZANA_PV_DM_Agent' ) && ZANA_PV_DM_Agent::closed_to( $session_id ) ) ) {
			self::refused( $reader, 'chat', is_array( $r ) ? (int) $r['user_id'] : 0, $session_id );
			return null;
		}
		$owner = (int) $r['user_id'];
		// written down first: nobody reads a chat without the person learning of it
		$noted = false !== $wpdb->insert( ZANA_DB::reads_table(), array( 'user_id' => $owner, 'session_id' => $session_id, 'reader_id' => $reader, 'read_at' => current_time( 'mysql' ) ), array( '%d', '%d', '%d', '%s' ) );
		/* translators: 1: a chat's number, 2: a person's name */
		if ( ! $noted || ! self::log( $reader, 'chat_shared_read', sprintf( __( 'Read chat %1$d, shared by %2$s', 'zorderz' ), $session_id, self::name( $owner ) ), array( 'person' => $owner, 'chat' => $session_id ) ) ) {
			return null;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT role, body, created_at FROM ' . ZANA_DB::messages_table() . ' WHERE session_id = %d AND user_id = %d ORDER BY id ASC LIMIT %d', $session_id, $owner, self::MESSAGES ), ARRAY_A );   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the values are bound
		return array(
			'name'     => self::name( $owner ),
			'title'    => (string) $r['title'],
			'messages' => array_map( static function ( $m ) {
				return array( 'role' => (string) $m['role'], 'body' => self::readable( (string) $m['role'], (string) $m['body'] ), 'created_at' => (string) mysql2date( 'c', (string) $m['created_at'], false ) );
			}, is_array( $rows ) ? $rows : array() ),
		);
	}

	/**
	 * A message as an administrator reads it: its words and the drafts in it. Whatever acts, belongs to another app, or came
	 * out of the person's mailbox is named and not shown, and no access code is ever in it.
	 */
	public static function readable( string $role, string $body ): string {
		$note = static function ( string $w ) use ( $role ): string { return 'user' === $role ? "\n\n(" . $w . ')' : "\n\n_(" . $w . ")_\n\n"; };   // the page draws a question's words as they are
		if ( 'user' === $role ) {
			$files = ZANA_Attach::named( $body );
			$body  = ZANA_Attach::unmark( $body );
			$fence = ZANA_Markers::data_start();
			$at    = '' !== $fence ? strpos( $body, $fence ) : false;
			$body  = false !== $at ? rtrim( substr( $body, 0, $at ) ) . $note( __( 'An app\'s card was shared with this question. It is not shown here.', 'zorderz' ) ) : $body;
			/* translators: %s: the names of files */
			$body .= $files ? $note( sprintf( __( 'With files: %s', 'zorderz' ), implode( ', ', $files ) ) ) : '';
			return trim( (string) ZANA_Sealed::cut( $body ) );
		}
		$body = (string) preg_replace( '/\[ZIB_MAIL\][\s\S]*?(?:\[\/ZIB_MAIL\]|$)/', $note( __( 'Messages from this person\'s own mailbox. They are not shown here.', 'zorderz' ) ), $body );
		$body = (string) preg_replace_callback( '/\[(ZDZ_EMAIL_DRAFT|ZANA_DM_DRAFT|ZANA_POST_DRAFT)(?::[^\]\n]*)?\]([\s\S]*?)\[\/\1\]/', static function ( $m ) use ( $note ) {
			return $note( 'ZDZ_EMAIL_DRAFT' === $m[1] ? __( 'A draft of an email:', 'zorderz' ) : __( 'A draft of a message:', 'zorderz' ) ) . trim( $m[2] ) . "\n\n";
		}, $body );
		$body = (string) preg_replace( '/' . ZANA_Markers::CONFIRM_RE . '/', $note( __( 'A change waited for Confirm here.', 'zorderz' ) ), $body );
		$body = (string) preg_replace( '/\[ZANA_RESEARCH:\d{1,9}\]/', $note( __( 'Deep research ran here.', 'zorderz' ) ), $body );
		$body = (string) preg_replace( array( '/<!--[\s\S]*?-->/', '/<div class="zana-(?:charts|app)-chips">[\s\S]*?<\/div>/', '/\[([A-Z][A-Z0-9]*_[A-Z0-9_]+)(?::[^\]\n]*)?\][\s\S]*?\[\/\1\]/', '/\[\/?[A-Z][A-Z0-9]*_[A-Z0-9_]+(?::[^\]\n]*)?\]/' ), '', $body );
		$body = (string) preg_replace( '/\[([^\]\n]{0,300})\]\(#zana-session=\d+\)/u', '$1', $body );   // the person's other chats
		$body = html_entity_decode( wp_strip_all_tags( $body ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", (string) ZANA_Sealed::cut( $body ) ) );
	}

	/* ─────────────────────────── written down ─────────────────────────── */

	private static function name( int $uid ): string {
		$u = get_userdata( $uid );
		/* translators: %d: an account's number */
		return $u && '' !== trim( (string) $u->display_name ) ? (string) $u->display_name : sprintf( __( 'Account %d', 'zorderz' ), $uid );
	}

	/** One line in the site's activity log. False when there is a log and it did not take the line. */
	private static function log( int $actor, string $what, string $words, array $more ): bool {
		do_action( 'zana_chat_sharing', $what, $actor, $more );
		return ! class_exists( 'ZDZ_Admin_Dashboard' ) || ! method_exists( 'ZDZ_Admin_Dashboard', 'log_action' )
			|| false !== ZDZ_Admin_Dashboard::log_action( $actor, $what, $words, ZANA_APP_ID, $more );
	}

	/** Somebody asked for what is not shared, or may not read at all: logged once a minute for each person, so that nobody can fill the log. */
	private static function refused( int $uid, string $what, int $owner = 0, int $chat = 0 ): void {
		if ( $uid <= 0 || get_transient( 'zana_share_no_' . $uid ) ) {
			return;
		}
		set_transient( 'zana_share_no_' . $uid, 1, MINUTE_IN_SECONDS );
		self::log( $uid, 'chat_shared_refused', __( 'Asked for a chat that is not shared', 'zorderz' ), array_filter( array( 'what' => $what, 'person' => $owner, 'chat' => $chat ) ) );
	}

	/* ─────────────────────────── the routes ─────────────────────────── */

	public static function routes(): void {
		$ns     = ZDZ_REST_NS;
		$share  = static function () { return ZANA_REST::can_access() && self::may_share( (int) get_current_user_id() ); };
		$read   = static function () { return self::rest_may_read(); };
		$number = static function ( string $k ) { return array( $k => array( 'sanitize_callback' => 'absint' ) ); };
		register_rest_route( $ns, '/analytics/sharing', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_mine' ), 'permission_callback' => $share ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_all' ), 'permission_callback' => $share, 'args' => array( 'all' => array( 'required' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ) ) ),
		) );
		register_rest_route( $ns, '/analytics/session/(?P<id>\d+)/share', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_one' ), 'permission_callback' => $share, 'args' => $number( 'id' ) + array( 'shared' => array( 'required' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ) ) ) );
		register_rest_route( $ns, '/analytics/shared', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_people' ), 'permission_callback' => $read ) );
		register_rest_route( $ns, '/analytics/shared/(?P<person>\d+)', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_chats' ), 'permission_callback' => $read, 'args' => $number( 'person' ) + array( 'search' => array( 'sanitize_callback' => 'sanitize_text_field' ) ) ) );
		register_rest_route( $ns, '/analytics/shared/chat/(?P<id>\d+)', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_read' ), 'permission_callback' => $read, 'args' => $number( 'id' ) ) );
	}

	private static function rest_may_read(): bool {
		$uid = (int) get_current_user_id();
		if ( ZANA_REST::can_access() && self::may_read( $uid ) ) {
			return true;
		}
		if ( self::on() ) {
			self::refused( $uid, 'door' );
		}
		return false;
	}

	private static function gone(): WP_Error {
		return new WP_Error( 'zana_sharing', __( 'That is not shared any more.', 'zorderz' ), array( 'status' => 404 ) );
	}

	public static function rest_mine() {
		return rest_ensure_response( self::mine( (int) get_current_user_id() ) );
	}

	public static function rest_all( WP_REST_Request $req ) {
		$uid = (int) get_current_user_id();
		return self::share_all( $uid, (bool) $req->get_param( 'all' ) ) ? rest_ensure_response( self::mine( $uid ) ) : new WP_Error( 'zana_sharing', __( 'That did not work. Try again.', 'zorderz' ), array( 'status' => 500 ) );
	}

	public static function rest_one( WP_REST_Request $req ) {
		$on = self::share_one( (int) get_current_user_id(), (int) $req->get_param( 'id' ), (bool) $req->get_param( 'shared' ) );
		return null === $on ? new WP_Error( 'zana_chat', __( 'That chat is not here any more.', 'zorderz' ), array( 'status' => 404 ) ) : rest_ensure_response( array( 'shared' => $on ) );
	}

	public static function rest_people() {
		$r = self::people( (int) get_current_user_id() );
		return null === $r ? self::gone() : rest_ensure_response( array( 'people' => $r ) );
	}

	public static function rest_chats( WP_REST_Request $req ) {
		$r = self::chats( (int) get_current_user_id(), (int) $req->get_param( 'person' ), (string) $req->get_param( 'search' ) );
		return null === $r ? self::gone() : rest_ensure_response( $r );
	}

	public static function rest_read( WP_REST_Request $req ) {
		$r = self::read( (int) get_current_user_id(), (int) $req->get_param( 'id' ) );
		return null === $r ? self::gone() : rest_ensure_response( $r );
	}

	/* ─────────────────────────── the page ─────────────────────────── */

	/** What the page's script gets: may this person share, may they read, and the words. */
	public static function page_config( int $uid ): array {
		$share = self::may_share( $uid );
		$who   = class_exists( 'ZANA_Prompt_Builder' ) ? ZANA_Prompt_Builder::assistant_name() : __( 'the assistant', 'zorderz' );
		return array(
			'share' => $share,
			'read'  => self::may_read( $uid ),
			'all'   => $share && '' !== self::all_since( $uid ),
			'i18n'  => array(
				'share'       => __( 'Share', 'zorderz' ),
				'unshare'     => __( 'Stop sharing', 'zorderz' ),
				'shared'      => __( 'Shared', 'zorderz' ),
				'title'       => __( 'Sharing with administrators', 'zorderz' ),
				'button'      => __( 'Sharing', 'zorderz' ),
				'band'        => __( 'Administrators can read this chat.', 'zorderz' ),
				'bandAll'     => __( 'Administrators can read all your chats.', 'zorderz' ),
				'bandOff'     => __( 'This chat is not shared any more.', 'zorderz' ),
				'askOne'      => __( 'Administrators can then read this whole chat, also what you write in it later. They cannot change it, you see who opened it, and you can stop at any time.', 'zorderz' ),
				'askAll'      => __( 'Administrators can then read every chat of yours, the earlier ones and the ones to come. They cannot change anything, you see who opened what, and you can stop at any time.', 'zorderz' ),
				'shareOne'    => __( 'Share this chat', 'zorderz' ),
				'shareAll'    => __( 'Share all my chats', 'zorderz' ),
				'stopAll'     => __( 'Stop sharing everything', 'zorderz' ),
				'allOn'       => __( 'You share all your chats.', 'zorderz' ),
				/* translators: %d: how many chats */
				'someOn'      => __( 'Chats you share: %d. To stop one, open its menu in the list.', 'zorderz' ),
				'noneOn'      => __( 'You share nothing. To share one chat, open its menu in the list.', 'zorderz' ),
				'openedHead'  => __( 'Who opened them', 'zorderz' ),
				'openedNone'  => __( 'Nobody has opened a chat of yours.', 'zorderz' ),
				/* translators: 1: a person's name, 2: when */
				'openedBy'    => __( 'Opened by %1$s · %2$s', 'zorderz' ),
				'cancel'      => __( 'Cancel', 'zorderz' ),
				'close'       => __( 'Close', 'zorderz' ),
				'loading'     => __( 'Loading…', 'zorderz' ),
				'saved'       => __( 'Saved.', 'zorderz' ),
				'readButton'  => __( 'Shared with you', 'zorderz' ),
				'readTitle'   => __( 'Chats shared with you', 'zorderz' ),
				'readIntro'   => __( 'People who share their chats with the administrators. You can read them, not change them. Each time you open one is written down, and the person sees it.', 'zorderz' ),
				'readNone'    => __( 'Nobody shares a chat now. People share one in the chat\'s own menu, or all of them under Sharing.', 'zorderz' ),
				'back'        => __( 'Back', 'zorderz' ),
				'find'        => __( 'Search by name', 'zorderz' ),
				'noChats'     => __( 'No chat to read here.', 'zorderz' ),
				/* translators: %d: how many chats */
				'chats'       => __( 'Chats: %d', 'zorderz' ),
				/* translators: %d: how many messages */
				'messages'    => __( 'Messages: %d', 'zorderz' ),
				'untitled'    => __( 'Chat', 'zorderz' ),
				'assistant'   => mb_strtoupper( mb_substr( $who, 0, 1 ) ) . mb_substr( $who, 1 ),
			),
		);
	}
}
