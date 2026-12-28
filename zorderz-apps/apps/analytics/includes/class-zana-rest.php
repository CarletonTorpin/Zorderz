<?php
/**
 * ZANA_REST — the chat surface's HTTP routes, all under ZDZ_REST_NS.
 *
 * Never types the namespace literal — every route hangs off the single ZDZ_REST_NS
 * constant, so the whole surface moves with one edit.
 *
 * Routes (logged-in + app-access gated):
 *   POST  {ns}/analytics/chat                  — run one turn in this request
 *   POST  {ns}/analytics/chat/enqueue          — queue one turn, return a job id
 *   GET   {ns}/analytics/turn/<id>             — one queued turn's status and result
 *   POST  {ns}/analytics/turn/<id>/stop        — stop one's own turn; nothing it asked for is run
 *   GET   {ns}/analytics/sessions              — list this user's sessions, a page at a time, or those that hold some words
 *   GET   {ns}/analytics/session/<id>          — one session's messages
 *   POST  {ns}/analytics/action/<id>/confirm   — a person pressed Confirm on a held write (ZANA_Actions::confirm)
 *   POST  {ns}/analytics/action/<id>/cancel    — a person pressed Cancel: the held write goes, nothing runs
 *   POST  {ns}/analytics/action/<id>/open      — a person finishes it in the app instead: the held write goes there
 *   POST  {ns}/analytics/action/hold           — a button of a card asks for a change: { answer } with its own Confirm card
 *
 * enqueue answers at once and the turn runs in the background, so a slow one does not
 * end at the host's gateway timeout (ZANA_Background). Both roads run ZANA_Chat::send();
 * the page uses /chat where the background road is not available.
 *
 * Every route checks access on the real user (ZDZ_Plugin_API::user_can_access_app)
 * with one permission_callback, can_access; a Confirm or Cancel press carries only the
 * held row's id and its chat.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_REST {

	private static $booted = false;

	public static function init(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		$ns = ZDZ_REST_NS;

		register_rest_route(
			$ns,
			'/analytics/chat',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_chat' ),
				'permission_callback' => array( __CLASS__, 'can_access' ),
				'args'                => array(
					'message'    => array( 'required' => true, 'sanitize_callback' => 'sanitize_textarea_field' ),
					'session_id' => array( 'sanitize_callback' => 'absint' ),
				),
			)
		);

		// ── Async pair: enqueue a turn, then poll it. Same gate as /chat. ──
		register_rest_route(
			$ns,
			'/analytics/chat/enqueue',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_chat_enqueue' ),
				'permission_callback' => array( __CLASS__, 'can_access' ),
				'args'                => array(
					'message'    => array( 'required' => true, 'sanitize_callback' => 'sanitize_textarea_field' ),
					'session_id' => array( 'sanitize_callback' => 'absint' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/analytics/turn/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_turn_status' ),
				'permission_callback' => array( __CLASS__, 'can_access' ),
				'args'                => array(
					'id' => array( 'sanitize_callback' => 'absint' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/analytics/turn/(?P<id>\d+)/stop',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_turn_stop' ),
				'permission_callback' => array( __CLASS__, 'can_access' ),
				'args'                => array(
					'id' => array( 'sanitize_callback' => 'absint' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/analytics/sessions',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_sessions' ),
				'permission_callback' => array( __CLASS__, 'can_access' ),
				'args'                => array(
					'search' => array( 'sanitize_callback' => 'sanitize_text_field' ),
					'offset' => array( 'sanitize_callback' => 'absint' ),
				),
			)
		);

		foreach ( array( 'confirm', 'cancel', 'open' ) as $press ) {
			register_rest_route(
				$ns,
				'/analytics/action/(?P<id>[a-f0-9]{32})/' . $press,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'rest_action_' . $press ),
					'permission_callback' => array( __CLASS__, 'can_access' ),
					'args'                => array(
						'session_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					),
				)
			);
		}

		register_rest_route(
			$ns,
			'/analytics/action/hold',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_action_hold' ),
				'permission_callback' => array( __CLASS__, 'can_access' ),
				'args'                => array(
					'session_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'verb'       => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/analytics/session/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_session' ),
				'permission_callback' => array( __CLASS__, 'can_access' ),
				'args'                => array(
					'id' => array( 'sanitize_callback' => 'absint' ),
				),
			)
		);
	}

	/** App-access gate on the real user. */
	public static function can_access(): bool {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) {
			return ZDZ_Plugin_API::user_can_access_app( $uid, ZANA_APP_ID );
		}
		return user_can( $uid, 'zdz_access_app' ) || user_can( $uid, 'manage_options' );
	}

	/** The question as it is kept: its words, and the person's own files that came with it (ZANA_Attach). */
	private static function question( WP_REST_Request $request, int $uid ): string {
		$message = (string) $request->get_param( 'message' );
		return class_exists( 'ZANA_Attach' ) ? ZANA_Attach::mark( $message, $request->get_param( 'files' ), $uid ) : $message;
	}

	public static function rest_chat( WP_REST_Request $request ) {
		$uid     = get_current_user_id();
		$message = self::question( $request, $uid );
		$session = (int) $request->get_param( 'session_id' );

		$result = ZANA_Chat::send( $uid, $session, $message );
		return rest_ensure_response( $result );
	}

	/**
	 * Enqueue an async turn and return a job id immediately. If the async runner is
	 * unavailable, return 501 so the client falls back to the sync /chat route.
	 */
	public static function rest_chat_enqueue( WP_REST_Request $request ) {
		if ( ! class_exists( 'ZANA_Background' ) ) {
			return new WP_Error( 'zana_async_unavailable', __( 'Async runner unavailable.', 'zorderz' ), array( 'status' => 501 ) );
		}
		$uid     = get_current_user_id();
		$message = self::question( $request, $uid );
		$session = (int) $request->get_param( 'session_id' );
		return rest_ensure_response( ZANA_Background::enqueue( $uid, $session, $message ) );
	}

	/** Poll one async turn — owner-scoped inside ZANA_Background::status(). */
	public static function rest_turn_status( WP_REST_Request $request ) {
		if ( ! class_exists( 'ZANA_Background' ) ) {
			return new WP_Error( 'zana_async_unavailable', __( 'Async runner unavailable.', 'zorderz' ), array( 'status' => 501 ) );
		}
		$uid = get_current_user_id();
		$id  = (int) $request->get_param( 'id' );
		return rest_ensure_response( ZANA_Background::status( $uid, $id ) );
	}

	public static function rest_sessions( WP_REST_Request $request ) {
		return rest_ensure_response( ZANA_Chat_List::page( (int) get_current_user_id(), (string) $request->get_param( 'search' ), (int) $request->get_param( 'offset' ) ) );
	}

	/** Stop one's own turn (ZANA_Background::stop()). */
	public static function rest_turn_stop( WP_REST_Request $request ) {
		$r = ZANA_Background::stop( (int) get_current_user_id(), (int) $request->get_param( 'id' ) );
		return null === $r ? new WP_Error( 'zana_turn', __( 'Turn not found.', 'zorderz' ), array( 'status' => 404 ) ) : rest_ensure_response( $r );
	}

	/** A person pressed Confirm: the held write runs from its stored arguments, once. */
	public static function rest_action_confirm( WP_REST_Request $request ) {
		$uid = get_current_user_id();
		$sid = (int) $request->get_param( 'session_id' );
		$id  = strtolower( (string) $request->get_param( 'id' ) );
		$r   = ZANA_Actions::confirm( $uid, $sid, $id );
		ZANA_Chat::settle_card( $sid, $uid, $id, $r['success'] ? __( 'Confirmed', 'zorderz' ) . ': ' . $r['message'] : $r['message'] );
		return rest_ensure_response( $r );
	}

	/** A button of a card asks for a change of an estimate: held like one asked for in words (ZANA_Actions::from_page()). */
	public static function rest_action_hold( WP_REST_Request $request ) {
		$uid    = (int) get_current_user_id();
		$sid    = (int) $request->get_param( 'session_id' );
		$args   = $request->get_param( 'args' );
		$answer = ZANA_Chat::owns_session( $uid, $sid ) ? ZANA_Actions::from_page( $uid, $sid, (string) $request->get_param( 'verb' ), is_array( $args ) ? $args : array() ) : '';
		return '' !== $answer ? rest_ensure_response( array( 'answer' => $answer ) ) : new WP_Error( 'zana_action', __( 'That cannot be done from here.', 'zorderz' ), array( 'status' => 400 ) );
	}

	/** A person pressed "Open in <app>" on a held write: it is finished there, and nothing runs here. */
	public static function rest_action_open( WP_REST_Request $request ) {
		$uid = get_current_user_id();
		$sid = (int) $request->get_param( 'session_id' );
		$id  = strtolower( (string) $request->get_param( 'id' ) );
		$r   = ZANA_Actions::open_instead( $uid, $sid, $id );
		if ( ! empty( $r['success'] ) || ! empty( $r['spent'] ) ) {
			ZANA_Chat::settle_card( $sid, $uid, $id, $r['message'] );
		}
		return rest_ensure_response( $r );
	}

	/** A person pressed Cancel: nothing runs. */
	public static function rest_action_cancel( WP_REST_Request $request ) {
		$uid = get_current_user_id();
		$sid = (int) $request->get_param( 'session_id' );
		$id  = strtolower( (string) $request->get_param( 'id' ) );
		$ok  = ZANA_Actions::cancel( $uid, $sid, $id );
		ZANA_Chat::settle_card( $sid, $uid, $id, __( 'Cancelled. Nothing was changed.', 'zorderz' ) );
		return rest_ensure_response( array( 'success' => $ok, 'message' => $ok ? __( 'Cancelled. Nothing was changed.', 'zorderz' ) : __( 'That preview had already gone.', 'zorderz' ) ) );
	}

	public static function rest_session( WP_REST_Request $request ) {
		$uid = get_current_user_id();
		$id  = (int) $request->get_param( 'id' );
		$msgs = ZANA_Chat::session_messages( $id, $uid );
		$last = $msgs ? $msgs[ count( $msgs ) - 1 ] : array( 'role' => '' );
		$turn = 'user' === $last['role'] && class_exists( 'ZANA_Background' ) ? ZANA_Background::open_turn( $uid, $id, $last['body'] ) : 0;
		$sharing = class_exists( 'ZANA_Chat_Sharing' ) ? ZANA_Chat_Sharing::of_chat( (int) $uid, $id ) : null;
		return rest_ensure_response(
			array(
				'session_id' => $id,
				'messages'   => $msgs,
			) + ( $turn ? array( 'turn' => $turn ) : array() )   // its last question is still being answered, or was not
			+ ( null !== $sharing ? array( 'sharing' => $sharing ) : array() )   // administrators can read it, or did
		);
	}
}
