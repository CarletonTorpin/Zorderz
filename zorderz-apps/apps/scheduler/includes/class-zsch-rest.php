<?php
/**
 * ZSCH_REST — the scheduler's REST API.
 *
 * Namespace: zorderz/v1/scheduler. These power the calendar widget (it uses the cookie-
 * bound X-WP-Nonce that the theme already provides) and give other ecosystem
 * plugins a clean read surface. Every route is cap-gated; write routes also
 * enforce zsch_user_can_write() so the shared kiosk can never mutate.
 *
 * ROUTES
 *   GET    /events?start&end&scope            list visible events
 *   POST   /events                            create appointment
 *   PATCH  /events/{id}                        update appointment
 *   DELETE /events/{id}                        delete appointment
 *   GET    /availability?start&end&user_ids   availability blocks
 *   GET    /availability/team?start&end       team free/busy grid
 *   POST   /availability                       create a block
 *   DELETE /availability/{id}                  delete a block
 *   POST   /availability/dictate               natural-language availability
 *   GET    /team                               team roster (id, name, color)
 *   GET    /sync/status                        is Graph sync active?
 *   POST   /sync/now                           pull my Outlook events now
 *   (/book…, /board… and /projects/search belong to ZSCH_Booking)
 *
 * A TEST VISIT (ZSCH_PV_Test) is made, moved and cancelled from its Project's
 * booking sheet: the event routes here refuse it, to everyone, before anything is
 * read from the request.
 *
 * Connected Calendars (all owner-scoped, kiosk can never reach them
 * because every gate includes zsch_user_can_write; responses carry
 * Cache-Control: no-store):
 *   GET    /connections                        my connected accounts + feeds
 *   DELETE /connections/{id}                   disconnect an account
 *   GET    /connections/{id}/calendars         live calendar list (picker)
 *   POST   /connections/{id}/feeds             toggle a conflict calendar
 *   POST   /connections/sync                   pull my connected calendars now
 *   POST   /connections/writeback              which calendar takes copies of my appointments
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_REST {

	/**
	 * Best-effort per-user write-rate gate (fixed window,
	 * transient counter; fail-open on object-cache eviction). Blast-radius
	 * control for runaway clients — not a lock.
	 *
	 * @return int 0 = allowed, else seconds to wait.
	 */
	private static function rate_gate( string $key, int $limit, int $window ): int {
		$uid = get_current_user_id();
		$k   = 'zsch_rl_' . $key . '_' . $uid . '_' . (int) floor( time() / $window );
		$n   = (int) get_transient( $k );
		if ( $n >= $limit ) {
			return max( 1, $window - ( time() % $window ) );
		}
		set_transient( $k, $n + 1, $window + 5 );
		return 0;
	}

	/** Shared 429 shape. */
	private static function rate_limited( int $retry ) {
		return new WP_Error( 'zsch_rate_limited', 'Too many requests. Try again in ' . $retry . 's.', array( 'status' => 429, 'retry_after' => $retry ) );
	}

	/**
	 * Route base WITHIN the theme's single REST namespace.
	 *
	 * Every route lives under ZDZ_REST_NS (= 'zorderz/v1'), the one constant the
	 * theme owns. Routes resolve as
	 * `zorderz/v1/scheduler/…` so they never collide with sibling apps.
	 */
	const ROUTE_BASE = '/scheduler';

	/**
	 * Full REST base URL the widget/connections JS prefixes onto route paths
	 * (e.g. base_url(). '/events'). Empty when the theme (which defines
	 * ZDZ_REST_NS) is absent — callers degrade rather than build a bad URL.
	 */
	public static function base_url(): string {
		if ( ! defined( 'ZDZ_REST_NS' ) ) {
			return '';
		}
		return esc_url_raw( rest_url( ZDZ_REST_NS . self::ROUTE_BASE ) );
	}

	public static function register_routes() {
		// Decline cleanly if the theme isn't present.
		if ( ! defined( 'ZDZ_REST_NS' ) ) {
			return;
		}
		$read  = WP_REST_Server::READABLE;
		$write = WP_REST_Server::CREATABLE;

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/events', array(
			array(
				'methods'             => $read,
				'callback'            => array( __CLASS__, 'list_events' ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
			),
			array(
				'methods'             => $write,
				'callback'            => array( __CLASS__, 'create_event' ),
				'permission_callback' => array( __CLASS__, 'can_write' ),
			),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/events/(?P<id>\d+)', array(
			array(
				'methods'             => 'PATCH',
				'callback'            => array( __CLASS__, 'update_event' ),
				'permission_callback' => array( __CLASS__, 'can_write' ),
			),
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'delete_event' ),
				'permission_callback' => array( __CLASS__, 'can_write' ),
			),
		) );

		// ── Schedule-Job handoff (intake) ───────────────────────
		// A launch carries context, never authority: POST {ns, ref_id}; the server
		// composes a prefill + free-slot suggestions and returns an OPAQUE token.
		// The origin never travels back to the client.
		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/intake', array(
			'methods'             => $write,
			'callback'            => array( __CLASS__, 'intake' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
		) );

		// ── Repeating appointments: the three scopes of an edit or delete ──
		// Separate routes rather than a `scope` parameter on PATCH /events/{id},
		// because "move one occurrence" writes a different ROW from "move the
		// series", and a mistyped parameter must not turn one into the other.
		// Permission is re-checked per object inside ZSCH_Series_Write.
		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/events/(?P<id>\d+)/instance', array(
			'methods'             => $write,
			'callback'            => array( __CLASS__, 'instance_write' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
		) );
		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/events/(?P<id>\d+)/split', array(
			'methods'             => $write,
			'callback'            => array( __CLASS__, 'instance_split' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
		) );
		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/events/(?P<id>\d+)/following', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'instance_truncate' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
		) );

		// ── Participants (real ZDZ_Party on an event) ───────────
		// GET current participants; POST {user_ids:[…]} to add (gated as an edit);
		// DELETE a participant. Its own rate bucket on the write paths.
		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/events/(?P<id>\d+)/participants', array(
			array(
				'methods'             => $read,
				'callback'            => array( __CLASS__, 'list_participants' ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
			),
			array(
				'methods'             => $write,
				'callback'            => array( __CLASS__, 'add_participants' ),
				'permission_callback' => array( __CLASS__, 'can_write' ),
			),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/events/(?P<id>\d+)/participants/(?P<user_id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'remove_participant' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/availability', array(
			array(
				'methods'             => $read,
				'callback'            => array( __CLASS__, 'list_availability' ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
			),
			array(
				'methods'             => $write,
				'callback'            => array( __CLASS__, 'create_availability' ),
				'permission_callback' => array( __CLASS__, 'can_write' ),
			),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/availability/team', array(
			'methods'             => $read,
			'callback'            => array( __CLASS__, 'team_grid' ),
			'permission_callback' => array( __CLASS__, 'can_read' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/availability/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'delete_availability' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/availability/dictate', array(
			'methods'             => $write,
			'callback'            => array( __CLASS__, 'dictate_availability' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/team', array(
			'methods'             => $read,
			'callback'            => array( __CLASS__, 'team_roster' ),
			'permission_callback' => array( __CLASS__, 'can_read' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/sync/status', array(
			'methods'             => $read,
			'callback'            => array( __CLASS__, 'sync_status' ),
			'permission_callback' => array( __CLASS__, 'can_read' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/sync/now', array(
			'methods'             => $write,
			'callback'            => array( __CLASS__, 'sync_now' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
		) );

		// ── Connected Calendars ─────────────────────────────
		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/connections', array(
			'methods'             => $read,
			'callback'            => array( __CLASS__, 'list_connections' ),
			'permission_callback' => array( __CLASS__, 'can_connect' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/connections/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'delete_connection' ),
			'permission_callback' => array( __CLASS__, 'can_connect' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/connections/(?P<id>\d+)/calendars', array(
			'methods'             => $read,
			'callback'            => array( __CLASS__, 'connection_calendars' ),
			'permission_callback' => array( __CLASS__, 'can_connect' ),
		) );

		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/connections/(?P<id>\d+)/feeds', array(
			'methods'             => $write,
			'callback'            => array( __CLASS__, 'toggle_feed' ),
			'permission_callback' => array( __CLASS__, 'can_connect' ),
		) );

		// pull MY connected calendars into the busy mirror now.
		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/connections/sync', array(
			'methods'             => $write,
			'callback'            => array( __CLASS__, 'sync_connections_now' ),
			'permission_callback' => array( __CLASS__, 'can_connect' ),
		) );

		// My appointments in my own calendar: which one, how much a copy says, and my own ones or not.
		register_rest_route( ZDZ_REST_NS . self::ROUTE_BASE, '/connections/writeback', array(
			'methods'             => $write,
			'callback'            => array( __CLASS__, 'set_writeback' ),
			'permission_callback' => array( __CLASS__, 'can_connect' ),
		) );
	}

	// ── permission gates ───────────────────────────────────────────

	public static function can_read() {
		if ( ! is_user_logged_in() || ! zsch_user_has_access() ) {
			return false;
		}
		// Customer-facing hide → 404 (handled in the callbacks; gate stays true
		// so we control the status code, like Messaging).
		return true;
	}

	public static function can_write() {
		return is_user_logged_in() && zsch_user_has_access() && zsch_user_can_write();
	}

	/**
	 * Connected Calendars gate: a write-capable user (kiosk is
	 * read-only → denied at this line) AND the feature flag +
	 * provider config present. With the flag down these routes 404 like they
	 * don't exist.
	 */
	public static function can_connect() {
		if ( self::can_write() && class_exists( 'ZSCH_OAuth' ) && ZSCH_OAuth::feature_enabled() ) {
			return true;
		}
		// Connected Calendars is off (or the caller is read-only): behave as if these
		// routes do not exist - return a 404, matching the documented intent above -
		// rather than a bare 403, which reads as a bug to an admin when the feature is
		// simply disabled (the scheduler runs local-only until Mode A is configured).
		return new WP_Error(
			'rest_no_route',
			__( 'No route was found matching the URL and request method.', 'zorderz' ),
			array( 'status' => 404 )
		);
	}

	private static function hidden() {
		return ! class_exists( 'ZSCH_Widget' ) ? false : ! ZSCH_Widget::should_render();
	}

	private static function not_available() {
		return new WP_Error( 'zsch_unavailable', 'Not available.', array( 'status' => 404 ) );
	}

	// ── events ─────────────────────────────────────────────────────

	public static function list_events( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		list( $start_utc, $end_utc ) = self::window( $req );
		$scope = $req->get_param( 'scope' ) ?: 'all';
		$args  = array( 'scope' => in_array( $scope, array( 'all', 'personal', 'shared' ), true ) ? $scope : 'all' );
		$owner = (int) $req->get_param( 'owner_id' );
		if ( $owner > 0 ) { $args['owner_id'] = $owner; }

		$rows = ZSCH_Appointments::query( get_current_user_id(), $start_utc, $end_utc, $args );
		$rows = ZSCH_Time_Ask::mark( $rows, get_current_user_id() );
		$jobs = ZSCH_Booking::jobs_for( array_column( (array) $rows, 'id' ), (int) get_current_user_id() );
		foreach ( $jobs ? array_keys( $rows ) : array() as $i ) {
			if ( isset( $jobs[ (int) $rows[ $i ]['id'] ] ) ) {
				$rows[ $i ]['job_id'] = $jobs[ (int) $rows[ $i ]['id'] ];
			}
		}
		return rest_ensure_response( array( 'events' => $rows ) );
	}

	public static function create_event( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'ev', 60, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }
		$uid = (int) get_current_user_id();
		// The handoff ORIGIN rides ONLY the signed intake token — never the request
		// body. Read here (single-user); a body-supplied origin is ignored by
		// construction (event_input() reads no ns/ref/origin). The token is spent
		// only once the save has succeeded, so a refused time can be corrected and
		// saved again with its link. The receiver still re-derives its own gate: the
		// born-linked write re-runs Jobs' two fail-closed gates (on_created → attach()).
		$origin = array();
		$token  = (string) $req->get_param( 'intake_token' );
		if ( '' !== $token && class_exists( 'Zsch_Intake' ) ) {
			$held = Zsch_Intake::peek( $token, $uid );
			if ( (int) ( $held['sheet']['pv_test'] ?? 0 ) > 0 ) {
				return self::respond( self::test_refusal( 'book' ) );   // nothing written, the token left as it is
			}
			$origin = $held['origin'] ?? array();
		}
		// The people picked in the form are on it from the start. Each is asked about as anybody added later is.
		$people = class_exists( 'ZSCH_Editor' ) ? ZSCH_Editor::ids( $req->get_param( 'people' ) ) : array();
		$res    = ZSCH_Appointments::create( $uid, self::event_input( $req ), $origin, $people ? array( 'participant_user_ids' => $people ) : array() );
		if ( $origin && is_array( $res ) && ! empty( $res['success'] ) ) {
			Zsch_Intake::release( $token, $uid );
		}
		return self::respond( $res );
	}

	public static function update_event( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		if ( self::is_test_visit( (int) $req['id'] ) ) {
			return self::respond( self::test_refusal( 'change' ) );
		}
		// `recurrence_id`: the times are those of ONE day of a series, and the whole series is to move by as much.
		$in = self::event_input( $req ) + array( 'recurrence_id' => (string) $req->get_param( 'recurrence_id' ) );
		return self::respond( ZSCH_Appointments::update( get_current_user_id(), (int) $req['id'], $in ) );
	}

	public static function delete_event( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		if ( self::is_test_visit( (int) $req['id'] ) ) {
			return self::respond( self::test_refusal( 'change' ) );
		}
		$res = ZSCH_Appointments::delete( get_current_user_id(), (int) $req['id'] );
		return self::respond( $res );
	}

	/** Does this appointment carry a Privacy View account's test mark? */
	private static function is_test_visit( int $id ): bool {
		$row = is_callable( array( 'ZSCH_Appointments', 'get_raw' ) ) ? ZSCH_Appointments::get_raw( $id ) : null;
		if ( ! is_array( $row ) ) {
			return false;
		}
		return class_exists( 'ZSCH_PV_Test' ) ? ZSCH_PV_Test::of( $row ) > 0 : ! empty( $row['pv_test'] );
	}

	/** The refusal for a test visit ('change') or a test Project's bundle ('book'), in fixed words. */
	private static function test_refusal( string $what ): array {
		$words = __( 'That could not be done from here.', 'zorderz' );
		if ( class_exists( 'ZSCH_PV_Test' ) ) {
			$words = 'change' === $what ? ZSCH_PV_Test::w_change() : ZSCH_PV_Test::w_book_only();
		}
		return array( 'success' => false, 'error' => $words, 'code' => 'change' === $what ? 'zsch_pv_change' : 'zsch_pv_book_only' );
	}

	// ── Schedule-Job handoff ──────────────────────────────

	/**
	 * POST /scheduler/intake { ns, ref_id } — compose a prefill + free-slot
	 * suggestions from the origin and return an opaque single-user token. The
	 * origin never travels back to the client. Own rate bucket.
	 */
	public static function intake( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'intake', 60, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }
		if ( ! class_exists( 'Zsch_Intake' ) ) {
			return rest_ensure_response( array( 'ok' => false, 'error' => 'unavailable' ) );
		}
		return rest_ensure_response( Zsch_Intake::rest_intake( $req ) );
	}

	// ── Participants ──────────────────────────────────────

	/**
	 * GET /scheduler/events/{id}/participants — the current participants for an
	 * event the viewer may see. The candidate PICKER is the platform Party roster
	 * (GET zorderz/v1/party/people); this returns only who is already on the event.
	 */
	public static function list_participants( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		if ( ! class_exists( 'ZSCH_Participants' ) ) {
			return self::not_available();
		}
		$appt_id = (int) $req['id'];
		// Per-object visibility: the viewer must be able to SEE this event (owner,
		// admin, shared, or already a participant) before its roster is listed.
		if ( ! self::viewer_may_see( $appt_id, (int) get_current_user_id() ) ) {
			return self::not_available(); // 404 — never confirm an id the viewer can't see.
		}
		return rest_ensure_response( array(
			'participants' => ZSCH_Participants::list_for( $appt_id ),
			// how the copy in the calendar of the one it belongs to stands; the others carry theirs (writeback)
			'owner_writeback' => ZSCH_Participants::owner_state( $appt_id ),
			'me'           => (int) get_current_user_id(),
		) );
	}

	/**
	 * POST /scheduler/events/{id}/participants { user_ids:[…] } — add participants
	 * (gated as an EDIT inside the model: IDOR re-gate per object). Own rate bucket.
	 */
	public static function add_participants( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'part_add', 60, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }
		if ( ! class_exists( 'ZSCH_Participants' ) ) {
			return self::not_available();
		}
		$ids = $req->get_param( 'user_ids' );
		if ( ! is_array( $ids ) ) {
			$ids = ( '' !== (string) $ids ) ? explode( ',', (string) $ids ) : array();
		}
		$res = ZSCH_Participants::add( (int) get_current_user_id(), (int) $req['id'], array_map( 'intval', (array) $ids ) );
		return rest_ensure_response( $res );
	}

	/**
	 * DELETE /scheduler/events/{id}/participants/{user_id} — remove a participant
	 * (gated as an edit inside the model).
	 */
	public static function remove_participant( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'part_del', 60, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }
		if ( ! class_exists( 'ZSCH_Participants' ) ) {
			return self::not_available();
		}
		$res = ZSCH_Participants::remove( (int) get_current_user_id(), (int) $req['id'], (int) $req['user_id'] );
		return rest_ensure_response( $res );
	}

	/**
	 * Per-object visibility for the participants read: owner, admin, shared event,
	 * or an existing participant. Fail-closed. Uses the model's own get_raw() +
	 * participant check so no visibility rule is re-implemented here.
	 */
	private static function viewer_may_see( int $appt_id, int $viewer ): bool {
		if ( $appt_id <= 0 || $viewer <= 0 || ! is_callable( array( 'ZSCH_Appointments', 'get_raw' ) ) ) {
			return false;
		}
		$raw = ZSCH_Appointments::get_raw( $appt_id );
		if ( ! is_array( $raw ) || ! empty( $raw['deleted_at'] ) ) {
			return false;
		}
		// Who is on a test visit is said to the two it is for only.
		if ( class_exists( 'ZSCH_PV_Test' ) ? ZSCH_PV_Test::hides( $viewer, $raw ) : ! empty( $raw['pv_test'] ) ) {
			return false;
		}
		if ( 'shared' === ( $raw['calendar_scope'] ?? '' ) ) {
			return true;
		}
		if ( (int) ( $raw['owner_user_id'] ?? 0 ) === $viewer || (int) ( $raw['created_by'] ?? 0 ) === $viewer ) {
			return true;
		}
		if ( is_callable( array( 'ZSCH_Appointments', 'viewer_is_admin' ) ) && ZSCH_Appointments::viewer_is_admin( $viewer ) ) {
			return true;
		}
		return ZSCH_Participants::is_participant( $appt_id, $viewer );
	}

	// ── availability ───────────────────────────────────────────────

	public static function list_availability( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		list( $start_utc, $end_utc ) = self::window( $req );
		$ids = $req->get_param( 'user_ids' );
		$ids = is_array( $ids ) ? $ids : ( $ids ? explode( ',', (string) $ids ) : array() );
		$blocks = ZSCH_Availability::query( $ids, $start_utc, $end_utc );
		return rest_ensure_response( array( 'availability' => $blocks ) );
	}

	public static function team_grid( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		list( $start_utc, $end_utc ) = self::window( $req );
		return rest_ensure_response( ZSCH_Availability::team_grid( $start_utc, $end_utc ) );
	}

	public static function create_availability( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		$res = ZSCH_Availability::create( get_current_user_id(), array(
			'kind'        => $req->get_param( 'kind' ),
			'start_local' => $req->get_param( 'start_local' ),
			'end_local'   => $req->get_param( 'end_local' ),
			'time_zone'   => $req->get_param( 'time_zone' ),
			'is_all_day'  => $req->get_param( 'is_all_day' ),
			'note'        => $req->get_param( 'note' ),
			'owner_id'    => $req->get_param( 'owner_id' ),
			'source'      => $req->get_param( 'source' ),
		) );
		return self::respond( $res );
	}

	public static function delete_availability( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		$res = ZSCH_Availability::delete( get_current_user_id(), (int) $req['id'] );
		return self::respond( $res );
	}

	/**
	 * Natural-language availability. The client passes already-parsed segments
	 * (the widget's JS parser handles "open Mon–Wed"); we also accept a raw
	 * `text` for server-side parsing of simple date phrases as a fallback.
	 */
	public static function dictate_availability( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'dict', 30, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }

		$segments = $req->get_param( 'segments' );
		$tz       = $req->get_param( 'time_zone' ) ?: ZSCH_Settings::default_tz();

		if ( ! is_array( $segments ) || empty( $segments ) ) {
			// Fallback: parse a raw phrase server-side (best-effort, simple cases).
			$text = (string) $req->get_param( 'text' );
			$segments = self::parse_phrase( $text, $tz );
			if ( empty( $segments ) ) {
				return rest_ensure_response( array(
					'success' => false,
					'error'   => "I couldn't understand those dates. Try e.g. \"open June 16 to June 18\".",
				) );
			}
		}

		// Sanitize incoming segments.
		$clean = array();
		foreach ( $segments as $seg ) {
			if ( empty( $seg['start_local'] ) || empty( $seg['end_local'] ) ) {
				continue;
			}
			$clean[] = array(
				'kind'        => ( ( $seg['kind'] ?? 'open' ) === 'busy' ) ? 'busy' : 'open',
				'start_local' => sanitize_text_field( $seg['start_local'] ),
				'end_local'   => sanitize_text_field( $seg['end_local'] ),
			);
		}

		$res = ZSCH_Availability::bulk_set( get_current_user_id(), $clean, array(
			'time_zone' => $tz,
			'source'    => 'voice',
			'note'      => sanitize_text_field( $req->get_param( 'note' ) ?? '' ),
		) );
		return rest_ensure_response( $res );
	}

	// ── team + sync ────────────────────────────────────────────────

	public static function team_roster( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		$members = ZSCH_Availability::team_members();
		// Stable colour per user (deterministic hue from id).
		foreach ( $members as &$m ) {
			$m['color'] = self::color_for_user( $m['user_id'] );
		}
		return rest_ensure_response( array(
			'members' => $members,
			'me'      => get_current_user_id(),
			'is_admin'=> ZSCH_Appointments::viewer_is_admin( get_current_user_id() ),
			'can_write' => zsch_user_can_write(),
		) );
	}

	public static function sync_status( WP_REST_Request $req ) {
		return rest_ensure_response( array(
			'sync_active' => class_exists( 'ZSCH_Graph' ) && ZSCH_Graph::is_available(),
			'mailbox'     => class_exists( 'ZSCH_Graph' ) ? ZSCH_Graph::mailbox_for_user( get_current_user_id() ) : '',
		) );
	}

	public static function sync_now( WP_REST_Request $req ) {
		if ( ! class_exists( 'ZSCH_Graph' ) || ! ZSCH_Graph::is_available() ) {
			return rest_ensure_response( array( 'success' => false, 'error' => 'Sync is not configured.' ) );
		}
		$uid     = get_current_user_id();
		$mailbox = ZSCH_Graph::mailbox_for_user( $uid );
		if ( '' === $mailbox ) {
			return rest_ensure_response( array( 'success' => false, 'error' => __( 'Your Microsoft mailbox is not confirmed yet. An administrator does that under Settings → Zorderz Scheduler → Mailboxes.', 'zorderz' ) ) );
		}
		/* The same lock as the cron sweep, so a click can never reconcile a
		 * mailbox at the same moment as the sweep (a duplicate appointment with
		 * no map row). A click must not hang behind a sweep: it is told one is
		 * running, in the reply shape the widget reads (`error`). */
		if ( ! ZSCH_Graph::sync_lock_acquire() ) {
			return new WP_REST_Response( array(
				'success' => false,
				'code'    => 'zsch_sync_busy',
				'error'   => 'A sync is already running. Try again in a minute.',
			), 409 );
		}
		try {
			$start = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) );
			$end   = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '+60 days' ) );
			// A click holds the lock the sweep needs, so it gets the sweep's own per-mailbox budget.
			$res = ZSCH_Graph::calendar_view( $mailbox, $start, $end, ZSCH_Graph::PER_USER_CEILING_S );
			if ( empty( $res['success'] ) ) {
				return rest_ensure_response( array( 'success' => false, 'error' => $res['error'] ?? 'Sync failed.' ) );
			}
			$rec = ZSCH_Appointments::reconcile_from_graph( $uid, $mailbox, $res['events'] );
			/* Say what was NOT pulled: events deferred because one of your own
			 * saves was still being pushed to Outlook arrive on the next sync. */
			$deferred = is_array( $rec ) ? (int) ( $rec['deferred'] ?? 0 ) : 0;
			$out      = array(
				'success'  => true,
				'pulled'   => max( 0, count( $res['events'] ) - $deferred ),
				'deferred' => $deferred,
			);
			if ( $deferred > 0 ) {
				/* translators: %d: a number of events */
				$out['message'] = sprintf( _n( '%d event will be picked up on the next sync: a change you just saved is still being sent to Outlook.', '%d events will be picked up on the next sync: a change you just saved is still being sent to Outlook.', $deferred, 'zorderz' ), $deferred );
			}
			return rest_ensure_response( $out );
		} finally {
			ZSCH_Graph::sync_lock_release();
		}
	}

	// ── Connected Calendars ───────────────────────────────

	/** Wrap a connections payload with no-store (these are personal). */
	private static function no_store( $payload ) {
		$resp = rest_ensure_response( $payload );
		if ( $resp instanceof WP_REST_Response ) {
			$resp->header( 'Cache-Control', 'private, no-store, max-age=0' );
		}
		return $resp;
	}

	/** My connected accounts + their conflict feeds (never anyone else's). */
	public static function list_connections( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		return self::no_store( array(
			'accounts'  => ZSCH_Connections::list_for_user( get_current_user_id() ),
			'providers' => ZSCH_OAuth::providers_available(),
			'writeback' => self::writeback_card( get_current_user_id() ),
		) );
	}

	/** What the card says about copies of my appointments, with its sentences and the doors that ask for more than reading. */
	private static function writeback_card( int $uid ): array {
		if ( ! class_exists( 'ZSCH_Writeback' ) ) {
			return array( 'enabled' => false, 'there' => 0 );
		}
		$card = ZSCH_Writeback::status_for_user( $uid );
		if ( $card['enabled'] || $card['there'] > 0 ) {
			$card['words'] = ZSCH_Writeback::words();
			$card['start'] = array( 'google' => ZSCH_OAuth::start_url( 'google', true ), 'microsoft' => ZSCH_OAuth::start_url( 'microsoft', true ) );
		}
		return $card;
	}

	/**
	 * My choices about copies: { feed_id, on } picks a calendar or says no more to it, { feed_id, detail } how much a copy
	 * says, { own } whether the appointments I own go there too. Only what is sent is changed, and only of mine:
	 * ZSCH_Writeback asks whose the calendar is before it touches anything in it.
	 *
	 * Each value is read as WordPress reads one: "false" from a form is no, not a word that counts as yes.
	 */
	public static function set_writeback( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'conn_wb', 60, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() || ! class_exists( 'ZSCH_Writeback' ) ) { return self::not_available(); }
		$uid     = (int) get_current_user_id();
		$feed_id = (int) $req->get_param( 'feed_id' );
		$out     = array( 'success' => true );
		$no      = static function ( string $why, bool $reconnect = false ) use ( $uid ) {
			return self::no_store( array( 'success' => false, 'error' => $why, 'reconnect' => $reconnect, 'writeback' => ZSCH_Writeback::status_for_user( $uid ) ) );
		};
		if ( null !== $req->get_param( 'detail' ) && ! ZSCH_Writeback::set_detail( $uid, $feed_id, (string) $req->get_param( 'detail' ) ) ) {
			return $no( __( 'That calendar is not one of yours any more. Close this and open it again.', 'zorderz' ) );
		}
		if ( null !== $req->get_param( 'on' ) ) {
			$r = ZSCH_Writeback::choose( $uid, $feed_id, rest_sanitize_boolean( $req->get_param( 'on' ) ) );
			if ( empty( $r['ok'] ) ) {
				return $no( (string) $r['error'], ! empty( $r['reconnect'] ) );
			}
			unset( $r['ok'] );
			$out += $r;
		}
		if ( null !== $req->get_param( 'own' ) ) {
			$out = array_merge( $out, ZSCH_Writeback::set_own( $uid, rest_sanitize_boolean( $req->get_param( 'own' ) ) ) );
		}
		$out['writeback'] = ZSCH_Writeback::status_for_user( $uid );
		$out['accounts']  = ZSCH_Connections::list_for_user( $uid );
		return self::no_store( $out );
	}

	/** Disconnect one of MY accounts (revoke best-effort + delete + purge). */
	public static function delete_connection( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'conn_del', 10, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }
		$ok = ZSCH_OAuth::disconnect( get_current_user_id(), (int) $req['id'] );
		if ( ! $ok ) {
			return self::not_available(); // Not yours / gone — same 404 either way.
		}
		return self::no_store( array( 'success' => true, 'left' => self::left_behind() ) );
	}

	/** Live calendar list for the picker — owner-scoped via the account row. */
	public static function connection_calendars( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'conn_cals', 30, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }
		$account = ZSCH_Connections::get_owned_account( get_current_user_id(), (int) $req['id'] );
		if ( ! $account ) {
			return self::not_available();
		}
		$cals = ( 'microsoft' === $account->provider )
			? ZSCH_Graph_Delegated::calendar_list( (int) $account->id )
			: ZSCH_Google::calendar_list( (int) $account->id );
		if ( is_wp_error( $cals ) ) {
			return self::no_store( array(
				'success' => false,
				'error'   => ( 'zsch_reauth' === $cals->get_error_code() )
					? 'This account needs to be reconnected.'
					: 'Could not load the calendar list.',
				'reauth'  => ( 'zsch_reauth' === $cals->get_error_code() ),
			) );
		}
		return self::no_store( array( 'success' => true, 'calendars' => $cals ) );
	}

	/**
	 * Toggle a conflict calendar. Body: {external_cal_id, name, color, on}.
	 * on=true inserts the feed (idempotent); on=false deletes it + its mirror.
	 */
	public static function toggle_feed( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'conn_feed', 60, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }
		$uid        = get_current_user_id();
		$account_id = (int) $req['id'];
		$on         = filter_var( $req->get_param( 'on' ), FILTER_VALIDATE_BOOLEAN );

		if ( $on ) {
			$res = ZSCH_Connections::enable_feed(
				$uid,
				$account_id,
				(string) $req->get_param( 'external_cal_id' ),
				(string) ( $req->get_param( 'name' ) ?? '' ),
				(string) ( $req->get_param( 'color' ) ?? '' )
			);
			if ( is_wp_error( $res ) ) {
				return self::no_store( array( 'success' => false, 'error' => $res->get_error_message() ) );
			}
			return self::no_store( array( 'success' => true, 'feed_id' => (int) $res ) );
		}

		$feed_id = (int) $req->get_param( 'feed_id' );
		$ok      = $feed_id > 0 && ZSCH_Connections::disable_feed( $uid, $feed_id );
		return self::no_store( array( 'success' => (bool) $ok, 'left' => self::left_behind() ) );
	}

	/** Copies this request could not take out of a calendar that is now forgotten: the person is told, so they can. */
	private static function left_behind(): int {
		return class_exists( 'ZSCH_Writeback' ) ? ZSCH_Writeback::left_behind() : 0;
	}

	/**
	 * pull the caller's OWN connected calendars into the busy mirror
	 * immediately. Rate-gated; safe
	 * no-op when the feature is off. Lets the connect flow feel instant instead
	 * of waiting up to 5 minutes for the cron.
	 */
	public static function sync_connections_now( WP_REST_Request $req ) {
		$rl = self::rate_gate( 'conn_sync', 12, 3600 );
		if ( $rl > 0 ) {
			return self::rate_limited( $rl );
		}
		if ( self::hidden() ) { return self::not_available(); }
		if ( ! class_exists( 'ZSCH_Sync' ) ) {
			return self::no_store( array( 'success' => false, 'error' => 'Sync engine unavailable.' ) );
		}
		return self::no_store( ZSCH_Sync::sync_user( get_current_user_id() ) );
	}

	// ── helpers ────────────────────────────────────────────────────

	private static function event_input( WP_REST_Request $req ) {
		return array(
			'title'          => $req->get_param( 'title' ),
			'body'           => $req->get_param( 'body' ),
			'location'       => $req->get_param( 'location' ),
			'start_local'    => $req->get_param( 'start_local' ),
			'end_local'      => $req->get_param( 'end_local' ),
			'time_zone'      => $req->get_param( 'time_zone' ),
			'is_all_day'     => $req->get_param( 'is_all_day' ),
			'calendar_scope' => $req->get_param( 'calendar_scope' ),
			'busy_status'    => $req->get_param( 'busy_status' ),
			'color'          => $req->get_param( 'color' ),
			'owner_id'       => $req->get_param( 'owner_id' ),
			'attendees'      => $req->get_param( 'attendees' ),
			/* Recurrence. A rule the engine refuses is REFUSED at the write (400
			 * with the parser's own reason), never stored. `exdate`/`rdate` are
			 * local wall-clock lists; an EXDATE only cancels an instance it
			 * matches EXACTLY (RFC 5545 section 3.8.5.1). */
			'rrule'          => $req->get_param( 'rrule' ),
			'exdate'         => $req->get_param( 'exdate' ),
			'rdate'          => $req->get_param( 'rdate' ),
			/* The client's idempotency key: minted ONCE per save intent and resent
			 * on every retry. Validated in ZSCH_Appointments::sanitize_request_id();
			 * absent is always legal. */
			'client_request_id' => $req->get_param( 'client_request_id' ),
		);
	}

	/**
	 * Window from start/end params (ISO or Y-m-d). Defaults to the current
	 * month ± a week of padding. Returns UTC 'Y-m-d H:i:s'.
	 */
	private static function window( WP_REST_Request $req ) {
		$tz = ZSCH_Settings::default_tz();
		try { $zone = new DateTimeZone( $tz ); } catch ( Exception $e ) { $zone = new DateTimeZone( 'UTC' ); }

		$s = (string) $req->get_param( 'start' );
		$e = (string) $req->get_param( 'end' );
		try {
			$start = $s ? new DateTime( $s, $zone ) : new DateTime( 'first day of this month', $zone );
			$end   = $e ? new DateTime( $e, $zone ) : new DateTime( 'last day of this month', $zone );
			$start->setTime( 0, 0, 0 );
			$end->setTime( 23, 59, 59 );
		} catch ( Exception $ex ) {
			$start = new DateTime( 'first day of this month', $zone );
			$end   = new DateTime( 'last day of this month', $zone );
		}
		$start->setTimezone( new DateTimeZone( 'UTC' ) );
		$end->setTimezone( new DateTimeZone( 'UTC' ) );
		return array( $start->format( 'Y-m-d H:i:s' ), $end->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * A simple availability phrase, for what the page's own reader did not take:
	 *   "open June 16 to June 18", "busy 6/20" (20/6 where the business writes the day first), "open next monday".
	 */
	private static function parse_phrase( $text, $tz ) {
		$text = strtolower( trim( (string) $text ) );
		if ( '' === $text ) {
			return array();
		}
		$away = '/\b(?:busy|book(?:ed)?|block(?:ed)?|unavailable|out|off|away|gone|holidays?|vacation|leave|sick|cannot|not (?:available|free|open|working|in|there)|(?:can|won|don|isn|aren)[\'’]?t)\b/u';
		$kind = preg_match( $away, $text ) && ! preg_match( '/\bnot (?:busy|booked|out|off|away)\b/', $text ) ? 'busy' : 'open';

		// "<date> to <date>" or "<date> - <date>"
		if ( preg_match( '/(.+?)\s*(?:\b(?:to|through|thru|until)\b|\s[-–]\s)\s*(.+)/u', $text, $m ) ) {
			$start = self::soft_date( $m[1], $tz );
			$end   = self::soft_date( $m[2], $tz );
			if ( $start && $end ) {
				return array( array( 'kind' => $kind, 'start_local' => $start, 'end_local' => $end ) );
			}
		}
		// single day
		$d = self::soft_date( $text, $tz );
		if ( $d ) {
			return array( array( 'kind' => $kind, 'start_local' => $d, 'end_local' => $d ) );
		}
		return array();
	}

	private static function soft_date( $frag, $tz ) {
		$frag = preg_replace( '/\b(open|busy|book(ed)?|block(ed)?|mark me|i am|im|i\'m|unavailable|available|free|out|off|away|gone|holidays?|vacation|leave|sick|cannot|not|working|on|the)\b/', '', (string) $frag );
		$frag = trim( $frag );
		if ( '' === $frag ) {
			return '';
		}
		if ( class_exists( 'ZDZ_Business_Profile' ) && 'j' === ZDZ_Business_Profile::date_order() ) {
			$frag = preg_replace( '~\b(\d{1,2})[/.](\d{1,2})\b(?![/.]\d)~', '$2/$1', $frag ); // read below with the month first
		}
		try {
			$zone      = new DateTimeZone( $tz );
			$now       = new DateTime( 'now', $zone );
			$this_year = (int) $now->format( 'Y' );

			$dt = new DateTime( $frag, $zone );
			$y  = (int) $dt->format( 'Y' );

			// A year further off than next to this one was not meant: the month and day, this year.
			if ( $y < $this_year - 1 || $y > $this_year + 1 ) {
				$dt = new DateTime( $this_year . '-' . $dt->format( 'm-d' ), $zone );
			}
			// A bare month/day clearly in the past → assume next year.
			$age_days = ( $now->getTimestamp() - $dt->getTimestamp() ) / 86400;
			if ( $age_days > 32 ) {
				$dt->modify( '+1 year' );
			}
			return $dt->format( 'Y-m-d' );
		} catch ( Exception $e ) {
			return '';
		}
	}

	private static function color_for_user( $uid ) {
		$hue = ( (int) $uid * 47 ) % 360;
		return sprintf( 'hsl(%d 70%% 50%%)', $hue );
	}

	/**
	 * Refusals that answer with their own HTTP status rather than the app's
	 * "200 with success:false" convention. Only these codes: every other refusal
	 * stays a 200, which is what clients (the widget's toast, the assistant)
	 * read.
	 */
	const HTTP_STATUS_CODES = array( 'zsch_series_edit_ambiguous' );

	private static function respond( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res; // carries its own status (a refused recurrence rule is a 400)
		}
		if ( is_array( $res ) && empty( $res['success'] )
			&& in_array( (string) ( $res['code'] ?? '' ), self::HTTP_STATUS_CODES, true )
			&& (int) ( $res['status'] ?? 0 ) >= 400 ) {
			return new WP_REST_Response( $res, (int) $res['status'] );
		}
		if ( is_array( $res ) && empty( $res['success'] ) ) {
			return rest_ensure_response( $res ); // 200 with success:false (UI shows the message)
		}
		return rest_ensure_response( $res );
	}

	// ── Repeating appointments: scoped writes ───────────────────────

	/**
	 * Move or cancel ONE occurrence of a repeating appointment.
	 *
	 * `recurrence_id` is the occurrence's ORIGINAL local start and is how it is
	 * identified — never the time it is being moved TO. Keying on the new time
	 * would detach the override and leave a ghost at the old slot plus a
	 * duplicate at the new one (RFC 5545 section 3.8.4.4).
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public static function instance_write( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		if ( ! class_exists( 'ZSCH_Series_Write' ) ) {
			return new WP_Error( 'zsch_no_engine', 'Recurrence is not available on this install.', array( 'status' => 500 ) );
		}
		$id  = (int) $req->get_param( 'id' );
		$rid = (string) $req->get_param( 'recurrence_id' );
		if ( '' === trim( $rid ) ) {
			return new WP_Error(
				'zsch_missing_recurrence_id',
				'Which occurrence? Send recurrence_id as the occurrence\'s original local start.',
				array( 'status' => 400 )
			);
		}
		// Permission is checked inside ZSCH_Series_Write, which loads the master:
		// one place decides who may change a series.
		$actor = get_current_user_id();

		if ( 'cancel' === (string) $req->get_param( 'action' ) ) {
			$r = ZSCH_Series_Write::cancel_instance( $actor, $id, $rid );
		} else {
			$changes = array();
			foreach ( array( 'title', 'body', 'location' ) as $f ) {
				if ( $req->has_param( $f ) ) { $changes[ $f ] = $req->get_param( $f ); }
			}
			// Local wall clock is forwarded as-is; the write layer converts using
			// the SERIES' own zone rather than one the client supplied.
			foreach ( array( 'start_local', 'end_local' ) as $f ) {
				if ( $req->has_param( $f ) ) { $changes[ $f ] = (string) $req->get_param( $f ); }
			}
			$r = ZSCH_Series_Write::move_instance( $actor, $id, $rid, $changes );
		}
		return self::series_answer( $id, $r );
	}

	/**
	 * The answer to a change of some of a series' days, and word of it: these writes change rows the ordinary create,
	 * update, and delete do not see. zsch_series_changed( int $id of the series ).
	 */
	private static function series_answer( int $id, $r ) {
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		do_action( 'zsch_series_changed', $id );
		return rest_ensure_response( $r );
	}

	/**
	 * "This and all following" — truncate the series and start a new one.
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public static function instance_split( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		if ( ! class_exists( 'ZSCH_Series_Write' ) ) {
			return new WP_Error( 'zsch_no_engine', 'Recurrence is not available on this install.', array( 'status' => 500 ) );
		}
		$id  = (int) $req->get_param( 'id' );
		$rid = (string) $req->get_param( 'recurrence_id' );
		if ( '' === trim( $rid ) ) {
			return new WP_Error(
				'zsch_missing_recurrence_id',
				'Which occurrence does the new series start at? Send recurrence_id.',
				array( 'status' => 400 )
			);
		}
		$actor   = get_current_user_id();   // permission checked in ZSCH_Series_Write
		$changes = array();
		foreach ( array( 'title', 'body', 'location', 'start_local', 'end_local', 'rrule' ) as $f ) {
			if ( $req->has_param( $f ) ) { $changes[ $f ] = (string) $req->get_param( $f ); }
		}
		return self::series_answer( $id, ZSCH_Series_Write::split_following( $actor, $id, $rid, $changes ) );
	}

	/**
	 * Remove this occurrence and every one after it. It truncates the rule
	 * rather than deleting rows, because the occurrences before the cut are
	 * still real appointments that people have been to.
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public static function instance_truncate( WP_REST_Request $req ) {
		if ( self::hidden() ) { return self::not_available(); }
		if ( ! class_exists( 'ZSCH_Series_Write' ) ) {
			return new WP_Error( 'zsch_no_engine', 'Recurrence is not available on this install.', array( 'status' => 500 ) );
		}
		$id  = (int) $req->get_param( 'id' );
		$rid = (string) $req->get_param( 'recurrence_id' );
		if ( '' === trim( $rid ) ) {
			return new WP_Error(
				'zsch_missing_recurrence_id',
				'From which occurrence? Send recurrence_id as the occurrence\'s original local start.',
				array( 'status' => 400 )
			);
		}
		return self::series_answer( $id, ZSCH_Series_Write::truncate_following( get_current_user_id(), $id, $rid ) );
	}
}
