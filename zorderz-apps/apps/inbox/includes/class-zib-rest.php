<?php
/**
 * ZIB_REST — the Email app's own routes: the connection, a person's own mail, sending and filing it, and the reading of
 * a staff mailbox its gate is open for.
 *
 * Route base '/inbox' within the theme's single REST namespace (ZDZ_REST_NS). Every route is OWNER-SCOPED to the
 * signed-in person (get_current_user_id()): no account id lets one person touch another's connection or mail. The
 * shared device is refused at the permission callback (zib_user_can_write). Mail is read, sent, and filed only through
 * ZIB_Gatekeeper, which checks again and logs.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_REST {

	/**
	 * Route base WITHIN the theme's single REST namespace.
	 *
	 * Every route lives under ZDZ_REST_NS, the one constant the theme owns.
	 * Routes resolve as `zorderz/v1/inbox/…` so they never collide with
	 * sibling apps.
	 */
	const ROUTE_BASE = '/inbox';

	/**
	 * Full REST base URL the widget/connections JS prefixes onto route paths.
	 * Empty when the theme (which defines ZDZ_REST_NS) is absent — callers
	 * degrade rather than build a bad URL.
	 */
	public static function base_url(): string {
		if ( ! defined( 'ZDZ_REST_NS' ) ) {
			return '';
		}
		return esc_url_raw( rest_url( ZDZ_REST_NS . self::ROUTE_BASE ) );
	}

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/** Signed in, not the shared device, holds the app, and the feature is on. */
	public static function can(): bool {
		return is_user_logged_in()
			&& zib_user_has_access()
			&& zib_user_can_write()
			&& class_exists( 'ZIB_Settings' )
			&& ZIB_Settings::feature_enabled();
	}

	public static function routes(): void {
		// Decline cleanly if the theme (owner of ZDZ_REST_NS) isn't present.
		if ( ! defined( 'ZDZ_REST_NS' ) ) {
			return;
		}
		$ns   = ZDZ_REST_NS . self::ROUTE_BASE;
		$perm = array( __CLASS__, 'can' );

		register_rest_route( $ns, '/connection', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_connection' ),
			'permission_callback' => $perm,
		) );

		register_rest_route( $ns, '/connection/disconnect', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'disconnect' ),
			'permission_callback' => $perm,
			'args'                => array(
				'account_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( $ns, '/connection/mode', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'set_mode' ),
			'permission_callback' => $perm,
			'args'                => array(
				'account_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'mode'       => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
			),
		) );

		register_rest_route( $ns, '/connection/admin-access', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'set_admin_access' ),
			'permission_callback' => $perm,
			'args'                => array(
				'account_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'enabled'    => array( 'required' => true ),
			),
		) );

		// Owner search (Gatekeeper, owner==current user, forced server-side).
		register_rest_route( $ns, '/search', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'search' ),
			'permission_callback' => $perm,
			'args'                => array(
				'q'      => array( 'sanitize_callback' => 'sanitize_text_field' ),
				'limit'  => array( 'sanitize_callback' => 'absint' ),
				'offset' => array( 'sanitize_callback' => 'absint' ),
			),
		) );
		// The person's own folders, while every folder is read; else empty.
		register_rest_route( $ns, '/folders', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'folders' ),
			'permission_callback' => $perm,
		) );
		// Mail-list browse (one folder, or all). Owner-scoped in the Gatekeeper.
		register_rest_route( $ns, '/browse', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'browse' ),
			'permission_callback' => $perm,
			'args'                => array(
				'folder' => array( 'sanitize_callback' => 'sanitize_text_field' ),
				'limit'  => array( 'sanitize_callback' => 'absint' ),
				'offset' => array( 'sanitize_callback' => 'absint' ),
			),
		) );
		// Owner SEND (only the owner sends). POST only; the body/comment are NOT sanitize_text_field'd
		// (that would flatten an email body); identity is forced to the current user in the Gatekeeper.
		register_rest_route( $ns, '/message/(?P<id>[0-9]+)/reply', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'send_reply' ),
			'permission_callback' => $perm,
			'args'                => array(
				'id'      => array( 'sanitize_callback' => 'absint' ),
				'comment' => array( 'required' => true ),
				'all'     => array(),
				'docs'    => array(), // [{id, how, days}] Vault documents (ZIB_Compose::normalize_docs)
			),
		) );
		register_rest_route( $ns, '/message/(?P<id>[0-9]+)/forward', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'send_forward' ),
			'permission_callback' => $perm,
			'args'                => array(
				'id'      => array( 'sanitize_callback' => 'absint' ),
				'to'      => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
				'comment' => array(),
				'docs'    => array(),
			),
		) );
		register_rest_route( $ns, '/send', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'send_new' ),
			'permission_callback' => $perm,
			'args'                => array(
				'to'      => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
				'cc'      => array( 'sanitize_callback' => 'sanitize_text_field' ),
				'subject' => array( 'sanitize_callback' => 'sanitize_text_field' ),
				'body'    => array(),
				'docs'    => array(),
			),
		) );

		// The composer's Vault picker, and the chat's "Open in Email" handoff. Read only.
		register_rest_route( $ns, '/vault/find', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'vault_find' ),
			'permission_callback' => $perm,
			'args'                => array( 'q' => array( 'sanitize_callback' => 'sanitize_text_field' ) ),
		) );
		// POST, not GET: taking it is one-time, and the kit retries a GET after a lost signal.
		register_rest_route( $ns, '/compose/handoff/(?P<token>[a-f0-9]{32})', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'compose_handoff' ),
			'permission_callback' => $perm,
		) );
		// Triage write routes (INV-WRITE): mark-read + move. Same owner gate; identity forced to the
		// current user; the move destination is allow-listed in the Gatekeeper.
		register_rest_route( $ns, '/message/(?P<id>[0-9]+)/mark-read', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'mark_read' ),
			'permission_callback' => $perm,
			'args'                => array(
				'id'   => array( 'sanitize_callback' => 'absint' ),
				'read' => array(),
			),
		) );
		register_rest_route( $ns, '/message/(?P<id>[0-9]+)/move', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'move_msg' ),
			'permission_callback' => $perm,
			'args'                => array(
				'id' => array( 'sanitize_callback' => 'absint' ),
				'to' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );
		register_rest_route( $ns, '/message/(?P<id>\\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_message' ),
			'permission_callback' => $perm,
			'args'                => array(
				'id' => array( 'sanitize_callback' => 'absint' ),
			),
		) );

		// On-demand attachments for a message. Same owner gate as /message; the render gate (image-only,
		// non-inline, capped) lives in the Gatekeeper. /attachments lists what's offerable (metadata only);
		// /attachment?att= returns ONE image's bytes (base64); /inline returns embedded cid: images.
		register_rest_route( $ns, '/message/(?P<id>\\d+)/attachments', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_attachments' ),
			'permission_callback' => $perm,
			'args'                => array(
				'id' => array( 'sanitize_callback' => 'absint' ),
			),
		) );
		register_rest_route( $ns, '/message/(?P<id>\\d+)/attachment', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_attachment' ),
			'permission_callback' => $perm,
			'args'                => array(
				'id'  => array( 'sanitize_callback' => 'absint' ),
				'att' => array( 'required' => true, 'validate_callback' => array( __CLASS__, 'valid_att_id' ) ),
			),
		) );
		register_rest_route( $ns, '/message/(?P<id>\\d+)/inline', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_inline_images' ),
			'permission_callback' => $perm,
			'args'                => array(
				'id' => array( 'sanitize_callback' => 'absint' ),
			),
		) );

		// Admin read of a STAFF mailbox. Route guarded by can_admin (reader);
		// the per-mailbox gate is still enforced inside the Gatekeeper.
		register_rest_route( $ns, '/admin/search', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'admin_search' ),
			'permission_callback' => array( __CLASS__, 'can_admin' ),
			'args'                => array(
				'owner_user_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'q'             => array( 'sanitize_callback' => 'sanitize_text_field' ),
				'limit'         => array( 'sanitize_callback' => 'absint' ),
				'offset'        => array( 'sanitize_callback' => 'absint' ),
			),
		) );
		register_rest_route( $ns, '/admin/message/(?P<id>[0-9]+)', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'admin_message' ),
			'permission_callback' => array( __CLASS__, 'can_admin' ),
			'args'                => array(
				'id' => array( 'sanitize_callback' => 'absint' ),
			),
		) );
		register_rest_route( $ns, '/admin/read-gate', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'admin_read_gate' ),
			'permission_callback' => array( __CLASS__, 'can_admin_write' ),
			'args'                => array(
				'owner_user_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'enabled'       => array( 'required' => true ),
			),
		) );
	}

	/** Admin-READ permission: logged-in, feature live, and an authorised reader
	 *  (manage_options OR an identity-plugin reader role). Guards the route only —
	 *  the per-mailbox gate is enforced inside the Gatekeeper. */
	public static function can_admin(): bool {
		if ( ! is_user_logged_in() || ! class_exists( 'ZIB_Settings' ) || ! ZIB_Settings::feature_enabled() ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		// The mailbox-identity module (ZMI_Store) publishes the roles permitted to
		// read a shared service mailbox. class_exists-guarded, so this is a safe
		// no-op on an install where the mailbox-identity module is not present.
		if ( class_exists( 'ZMI_Store' ) ) {
			$allowed = array_map( 'strtolower', (array) ZMI_Store::service_mailbox_reader_roles() );
			$u       = wp_get_current_user();
			if ( $u && ! empty( $u->roles ) ) {
				foreach ( (array) $u->roles as $role ) {
					if ( in_array( strtolower( (string) $role ), $allowed, true ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/** Flipping the gate is admin-only (stricter than reading). */
	public static function can_admin_write(): bool {
		return is_user_logged_in() && class_exists( 'ZIB_Settings' ) && ZIB_Settings::feature_enabled() && current_user_can( 'manage_options' );
	}

	public static function admin_search( WP_REST_Request $req ): WP_REST_Response {
		return rest_ensure_response( ZIB_Gatekeeper::admin_search(
			get_current_user_id(),
			(int) $req->get_param( 'owner_user_id' ),
			(string) $req->get_param( 'q' ),
			(int) ( $req->get_param( 'limit' ) ?: 30 ),
			(int) ( $req->get_param( 'offset' ) ?: 0 )
		) );
	}

	public static function admin_message( WP_REST_Request $req ) {
		$r = ZIB_Gatekeeper::admin_get_message( get_current_user_id(), (int) $req->get_param( 'id' ) );
		if ( empty( $r['ok'] ) ) {
			return new WP_Error( 'zib_not_found', 'Not found.', array( 'status' => 404 ) );
		}
		return rest_ensure_response( $r );
	}

	public static function admin_read_gate( WP_REST_Request $req ) {
		$enabled = filter_var( $req->get_param( 'enabled' ), FILTER_VALIDATE_BOOLEAN );
		$r       = ZIB_Gatekeeper::admin_set_read(
			get_current_user_id(),
			(int) $req->get_param( 'owner_user_id' ),
			$enabled
		);
		if ( empty( $r['ok'] ) ) {
			return new WP_Error( 'zib_denied', 'Could not update the gate.', array( 'status' => 403 ) );
		}
		return rest_ensure_response( $r );
	}

	public static function get_connection(): WP_REST_Response {
		return rest_ensure_response( array(
			'connection' => ZIB_Connections::get_for_user( get_current_user_id() ),
			'modes'      => ZIB_Connections::MODES,
			'write'      => ZIB_Settings::write_enabled(),   // what connecting will ask for, so the card can say it
			'reading'    => ZIB_Settings::ingest_enabled(),  // off: connected mailboxes are not read yet
			'folders'    => ZIB_Folders::on(),               // every folder is read: the page lists them, and "Move to…" is there
		) );
	}

	public static function disconnect( WP_REST_Request $req ) {
		$ok = ZIB_OAuth::disconnect( get_current_user_id(), (int) $req->get_param( 'account_id' ) );
		if ( ! $ok ) {
			return new WP_Error( 'zib_denied', 'Not found.', array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function set_mode( WP_REST_Request $req ) {
		$r = ZIB_Connections::set_index_mode(
			get_current_user_id(),
			(int) $req->get_param( 'account_id' ),
			(string) $req->get_param( 'mode' )
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return rest_ensure_response( array( 'ok' => true, 'connection' => ZIB_Connections::get_for_user( get_current_user_id() ) ) );
	}

	public static function set_admin_access( WP_REST_Request $req ) {
		$enabled = filter_var( $req->get_param( 'enabled' ), FILTER_VALIDATE_BOOLEAN );
		$r       = ZIB_Connections::set_admin_search_enabled(
			get_current_user_id(),
			(int) $req->get_param( 'account_id' ),
			$enabled
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return rest_ensure_response( array( 'ok' => true, 'connection' => ZIB_Connections::get_for_user( get_current_user_id() ) ) );
	}

	public static function search( WP_REST_Request $req ): WP_REST_Response {
		return rest_ensure_response( ZIB_Gatekeeper::owner_search(
			get_current_user_id(),
			(string) $req->get_param( 'q' ),
			(int) ( $req->get_param( 'limit' ) ?: 30 ),
			(int) ( $req->get_param( 'offset' ) ?: 0 )
		) );
	}

	public static function folders(): WP_REST_Response {
		return rest_ensure_response( ZIB_Gatekeeper::owner_folders( get_current_user_id() ) );
	}

	public static function browse( WP_REST_Request $req ): WP_REST_Response {
		return rest_ensure_response( ZIB_Gatekeeper::owner_browse(
			get_current_user_id(),
			(string) $req->get_param( 'folder' ),
			(int) ( $req->get_param( 'limit' ) ?: 30 ),
			(int) ( $req->get_param( 'offset' ) ?: 0 )
		) );
	}

	public static function get_message( WP_REST_Request $req ) {
		$r = ZIB_Gatekeeper::owner_get_message( get_current_user_id(), (int) $req->get_param( 'id' ) );
		if ( empty( $r['ok'] ) ) {
			return new WP_Error( 'zib_not_found', 'Not found.', array( 'status' => 404 ) );
		}
		return rest_ensure_response( $r );
	}

	// ── Send path (INV-SEND: every send is human-confirmed; no auto-send) ──

	/**
	 * Server-side twin of the widget's can_send / can_triage flags: refuse the write routes
	 * unless the administrator enabled writing and this user granted the needed scope. Null
	 * when allowed.
	 */
	private static function write_gate( string $scope ) {
		if ( ! ZIB_Connections::account_can( ZIB_Connections::granted_scopes( get_current_user_id() ), $scope ) ) {
			return new WP_Error( 'zib_write_disabled', 'Sending and triage are not enabled for this mailbox.', array( 'status' => 403, 'reason' => 'write-disabled' ) );
		}
		return null;
	}

	public static function send_reply( WP_REST_Request $req ) {
		$gate = self::write_gate( 'Mail.Send' );
		if ( $gate ) {
			return $gate;
		}
		// With Vault documents: the one compose send (the same one the chat's Confirm uses).
		if ( ZIB_Compose::normalize_docs( $req->get_param( 'docs' ) ) ) {
			return self::send_response( ZIB_Gatekeeper::owner_send_compose( get_current_user_id(), array(
				'mode'       => $req->get_param( 'all' ) ? 'replyall' : 'reply',
				'message_id' => (int) $req->get_param( 'id' ),
				'body'       => (string) $req->get_param( 'comment' ),
				'docs'       => $req->get_param( 'docs' ),
			), 'email' ) );
		}
		return self::send_response( ZIB_Gatekeeper::owner_send_reply(
			get_current_user_id(),
			(int) $req->get_param( 'id' ),
			(string) $req->get_param( 'comment' ),
			(bool) $req->get_param( 'all' )
		) );
	}

	public static function send_forward( WP_REST_Request $req ) {
		$gate = self::write_gate( 'Mail.Send' );
		if ( $gate ) {
			return $gate;
		}
		if ( ZIB_Compose::normalize_docs( $req->get_param( 'docs' ) ) ) {
			return self::send_response( ZIB_Gatekeeper::owner_send_compose( get_current_user_id(), array(
				'mode'       => 'forward',
				'message_id' => (int) $req->get_param( 'id' ),
				'to'         => (string) $req->get_param( 'to' ),
				'body'       => (string) $req->get_param( 'comment' ),
				'docs'       => $req->get_param( 'docs' ),
			), 'email' ) );
		}
		return self::send_response( ZIB_Gatekeeper::owner_send_forward(
			get_current_user_id(),
			(int) $req->get_param( 'id' ),
			(string) $req->get_param( 'comment' ),
			(string) $req->get_param( 'to' )
		) );
	}

	public static function send_new( WP_REST_Request $req ) {
		$gate = self::write_gate( 'Mail.Send' );
		if ( $gate ) {
			return $gate;
		}
		if ( ZIB_Compose::normalize_docs( $req->get_param( 'docs' ) ) ) {
			return self::send_response( ZIB_Gatekeeper::owner_send_compose( get_current_user_id(), array(
				'mode'    => 'new',
				'to'      => (string) $req->get_param( 'to' ),
				'cc'      => (string) $req->get_param( 'cc' ),
				'subject' => (string) $req->get_param( 'subject' ),
				'body'    => (string) $req->get_param( 'body' ),
				'docs'    => $req->get_param( 'docs' ),
			), 'email' ) );
		}
		return self::send_response( ZIB_Gatekeeper::owner_send_new(
			get_current_user_id(),
			(string) $req->get_param( 'to' ),
			(string) $req->get_param( 'cc' ),
			(string) $req->get_param( 'subject' ),
			(string) $req->get_param( 'body' )
		) );
	}

	/**
	 * Vault documents this person may open whose title or context match the words (the Vault matches,
	 * on the site). The owner's own composer, so a Private document's title is shown to its own viewer
	 * here - this answer never reaches an Ai model. Each: id, title, name, size, is_private, can_attach.
	 */
	public static function vault_find( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! ZIB_Compose::vault_ready() ) {
			return rest_ensure_response( array( 'vault' => false, 'items' => array() ) );
		}
		$q    = trim( (string) $req->get_param( 'q' ) );
		$hits = '' === $q ? array() : apply_filters( 'zdz_vault_find_for_user', null, $q, $uid, 8 );
		$out  = array();
		foreach ( (array) $hits as $h ) {
			if ( ! is_array( $h ) ) { continue; }
			$out[] = array(
				'id'         => (int) ( $h['id'] ?? 0 ),
				'title'      => (string) ( $h['title'] ?? '' ),
				'name'       => (string) ( $h['name'] ?? '' ),
				'size'       => (int) ( $h['size'] ?? 0 ),
				'is_private' => ! empty( $h['is_private'] ),
				'can_attach' => empty( $h['is_private'] ),
			);
		}
		return rest_ensure_response( array( 'vault' => true, 'items' => $out, 'max_total' => ZIB_Compose::max_total(), 'link_days' => array( 14, 30 ) ) );
	}

	/** The chat's "Open in Email" — one time, this person only; the composer opens filled in. Sends nothing. */
	public static function compose_handoff( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$r   = ZIB_Compose::take_handoff( $uid, (string) $req->get_param( 'token' ) );
		if ( ! is_array( $r ) ) {
			return new WP_Error( 'zib_handoff_gone', 'That email is no longer waiting. Ask the chat again.', array( 'status' => 404 ) );
		}
		$plan = ZIB_Compose::plan( $uid, (array) ( $r['docs'] ?? array() ) );
		$docs = array();
		foreach ( is_wp_error( $plan ) ? array() : $plan as $p ) {
			$docs[] = array( 'id' => $p['id'], 'title' => $p['title'], 'size' => $p['size'], 'is_private' => $p['is_private'], 'how' => $p['how'], 'days' => $p['days'] );
		}
		return rest_ensure_response( array(
			'mode' => 'new', 'to' => (string) $r['to'], 'cc' => (string) $r['cc'], 'subject' => (string) $r['subject'],
			'body' => (string) $r['body'], 'docs' => $docs, 'docs_missing' => is_wp_error( $plan ) ? $plan->get_error_code() : '',
		) );
	}

	// ── Triage callbacks (INV-WRITE: identity forced to the current user) ──

	public static function mark_read( WP_REST_Request $req ) {
		$read    = $req->get_param( 'read' );
		$is_read = ( null === $read ) ? true : (bool) filter_var( $read, FILTER_VALIDATE_BOOLEAN );
		$gate    = self::write_gate( 'Mail.ReadWrite' );
		if ( $gate ) {
			return $gate;
		}
		return self::send_response( ZIB_Gatekeeper::owner_mark_read(
			get_current_user_id(),
			(int) $req->get_param( 'id' ),
			$is_read
		) );
	}

	public static function move_msg( WP_REST_Request $req ) {
		$gate = self::write_gate( 'Mail.ReadWrite' );
		if ( $gate ) {
			return $gate;
		}
		return self::send_response( ZIB_Gatekeeper::owner_move(
			get_current_user_id(),
			(int) $req->get_param( 'id' ),
			(string) $req->get_param( 'to' )
		) );
	}

	// ── Attachment callbacks (owner-gated; render gate lives in the Gatekeeper) ──

	public static function get_attachments( WP_REST_Request $req ) {
		$r = ZIB_Gatekeeper::owner_list_attachments( get_current_user_id(), (int) $req->get_param( 'id' ) );
		if ( empty( $r['ok'] ) ) {
			$reason = (string) ( $r['reason'] ?? 'err' );
			$status = ( 'graph' === $reason ) ? 502 : 404;
			return new WP_Error( 'zib_attach_' . $reason, 'Attachments unavailable.', array( 'status' => $status ) );
		}
		return rest_ensure_response( $r );
	}

	/** Embedded (cid:) images for one owner-scoped message, keyed by Content-ID. */
	public static function get_inline_images( WP_REST_Request $req ) {
		$r = ZIB_Gatekeeper::owner_list_inline_images( get_current_user_id(), (int) $req->get_param( 'id' ) );
		if ( empty( $r['ok'] ) ) {
			$reason = (string) ( $r['reason'] ?? 'err' );
			$status = ( 'graph' === $reason ) ? 502 : 404;
			return new WP_Error( 'zib_inline_' . $reason, 'Inline images unavailable.', array( 'status' => $status ) );
		}
		return rest_ensure_response( $r );
	}

	/** Fetch ONE image attachment's bytes (base64) from one of the caller's own messages. */
	public static function get_attachment( WP_REST_Request $req ) {
		$r = ZIB_Gatekeeper::owner_get_attachment(
			get_current_user_id(),
			(int) $req->get_param( 'id' ),
			(string) $req->get_param( 'att' )
		);
		if ( empty( $r['ok'] ) ) {
			$reason = (string) ( $r['reason'] ?? 'err' );
			if ( 'graph' === $reason ) {
				$status = 502;
			} elseif ( 'not-found' === $reason || 'gone' === $reason ) {
				$status = 404;
			} else {
				$status = 415; // not a servable image (inline / non-image / too-large / no-bytes / bad-id)
			}
			return new WP_Error( 'zib_attach_' . $reason, 'Attachment not available.', array( 'status' => $status ) );
		}
		return rest_ensure_response( $r );
	}

	/** Graph attachment ids are long base64url-ish tokens; accept a bounded, safe charset only. */
	public static function valid_att_id( $val ): bool {
		$val = (string) $val;
		return '' !== $val && strlen( $val ) <= 2048 && (bool) preg_match( '#^[A-Za-z0-9_\\-=+/.:%]+$#', $val );
	}

	private static function send_response( array $r ) {
		if ( ! empty( $r['ok'] ) ) {
			return rest_ensure_response( array( 'ok' => true ) );
		}
		// An email that may have gone is never "try again": that is how somebody gets it twice.
		$reason = ! empty( $r['unsure'] ) ? 'unsure' : (string) ( $r['reason'] ?? 'error' );
		if ( 'denied' === $reason ) {
			$status = 403;
		} elseif ( 'not-found' === $reason ) {
			$status = 404;
		} elseif ( 'reconnect' === $reason || 'auth' === $reason ) {
			$status = 409;
		} elseif ( 'busy' === $reason || 'unsure' === $reason ) {
			$status = 503;
		} elseif ( in_array( $reason, array( 'empty', 'no-recipients', 'not-connected', 'bad-dest', 'vault-missing', 'doc-not-found', 'doc-no-share', 'too-slow' ), true ) ) {
			$status = 422;
		} else {
			$status = 502;
		}
		return new WP_Error( 'zib_write_' . $reason, 'Action failed.', array( 'status' => $status, 'reason' => $reason ) );
	}
}
