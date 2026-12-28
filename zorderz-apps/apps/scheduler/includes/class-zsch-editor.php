<?php
/**
 * ZSCH_Editor — what the appointment editor asks beside the appointment itself.
 *
 *   GET    /people/free?start=&end=&exclude=   who could be added to an appointment, and whether each is free then
 *   GET    /events/<id>/project                the Project an appointment is for, or which it may be
 *   POST   /events/<id>/project { project_id } attach it
 *   DELETE /events/<id>/project                take it off; the appointment stays
 *
 * Who is on an appointment is read and written at /events/<id>/participants (ZSCH_REST), and a Project is looked for at
 * /projects/search (ZSCH_Booking).
 *
 * FREE OR BUSY is times only, as on the booking sheet: never a title or a place, though the asker may not see the
 * appointment that makes somebody busy. Whoever is busy can still be added; the person adding knows more than a calendar.
 *
 * PROJECTS ARE JOBS' TO KNOW. Which ones a person may see, whether one may take an appointment, and as what (the visit
 * that does the work, or the look before the sale) is always Zjob_Appointment_Link's answer. Without Jobs the editor has
 * no such line. An appointment the asker may not see answers like one that has no Project, so asking tells nobody it is
 * there. Nothing is attached without a press: a wrong one puts a wrong day on a printed cut list.
 *
 * INVITE BY EMAIL is a box of its own on the editor, for somebody with no account here. A business that adds people only
 * by their accounts takes it off (Settings, Zorderz Scheduler; pack: flows.yml, appointments.invite_by_email).
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Editor {

	/** 'yes' (the default) or 'no': does an appointment have the box "Invite (emails)"? */
	const OPT_INVITES = 'zsch_invite_by_email';

	/** The longest span asked about at once, in days. */
	const MAX_DAYS = 31;

	/** At most so many people are added with a new appointment. */
	const MAX_PEOPLE = 30;

	/** At most so many "Is this one of these?". */
	const SUGGEST = 6;

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
	}

	public static function routes(): void {
		if ( ! defined( 'ZDZ_REST_NS' ) || ! class_exists( 'ZSCH_REST' ) ) {
			return;
		}
		$one = static function ( $method, $callback, $gate ) {
			return array( 'methods' => $method, 'callback' => array( __CLASS__, $callback ), 'permission_callback' => array( 'ZSCH_REST', $gate ) );
		};
		register_rest_route( ZDZ_REST_NS . ZSCH_REST::ROUTE_BASE, '/people/free', $one( 'GET', 'rest_people', 'can_write' ) );
		register_rest_route( ZDZ_REST_NS . ZSCH_REST::ROUTE_BASE, '/events/(?P<id>\d+)/project', array(
			$one( 'GET', 'rest_project', 'can_read' ),
			$one( 'POST', 'rest_attach', 'can_write' ),
			$one( 'DELETE', 'rest_detach', 'can_write' ),
		) );
	}

	/* ── who could be added, and are they free ────────────────────────── */

	/**
	 * Everybody who may be on an appointment (ZSCH_Participants::addable), by name, each { user_id, name, initials, me } and,
	 * where a time was given, state: 'free', 'busy' or 'off' (a day off), with date, start and end of what is in the way.
	 */
	public static function people( int $viewer, string $start, string $end, int $exclude = 0 ): array {
		$list = ZSCH_Participants::addable();
		$span = self::span( $start, $end );
		$free = $span && $list ? ZSCH_Booking::free_at( array_column( $list, 'id' ), $span[0], $span[1], $exclude ) : array();
		$out  = array();
		foreach ( $list as $p ) {
			$uid   = (int) $p['id'];
			$out[] = array(
				'user_id'  => $uid,
				'name'     => (string) $p['name'],
				'initials' => (string) $p['initials'],
				'me'       => $uid === $viewer,
			) + ( $free[ $uid ] ?? array( 'state' => '' ) );
		}
		usort( $out, static function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		return $out;
	}

	/** The editor's two fields as [ 'Y-m-d H:i', 'Y-m-d H:i' ] on the business's clock (a day alone is all of it), or null. PURE. */
	public static function span( string $start, string $end ): ?array {
		$out = array();
		foreach ( array( array( $start, '00:00' ), array( $end, '23:59' ) ) as list( $v, $rest ) ) {
			if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})(?:[T ]([01]\d|2[0-3]):([0-5]\d))?(?::\d{2})?\z/', trim( $v ), $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return null;
			}
			$out[] = "$m[1]-$m[2]-$m[3] " . ( isset( $m[5] ) ? "$m[4]:$m[5]" : $rest );
		}
		$days = ( strtotime( $out[1] . ' UTC' ) - strtotime( $out[0] . ' UTC' ) ) / 86400;
		return $days > 0 && $days <= self::MAX_DAYS ? $out : null;
	}

	public static function rest_people( $req ) {
		if ( class_exists( 'ZSCH_Widget' ) && ! ZSCH_Widget::should_render() ) {
			return self::gone();
		}
		$text = static function ( $v ) {
			return is_scalar( $v ) ? substr( (string) $v, 0, 40 ) : '';
		};
		return rest_ensure_response( array(
			'success' => true,
			'people'  => self::people( (int) get_current_user_id(), $text( $req->get_param( 'start' ) ), $text( $req->get_param( 'end' ) ), max( 0, (int) $req->get_param( 'exclude' ) ) ),
		) );
	}

	/** The people a request names for a new appointment: whole numbers, each once. Whether each may be added is asked as they are. */
	public static function ids( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $v ) {
			$v = is_scalar( $v ) ? (int) $v : 0;
			if ( $v > 0 ) {
				$out[ $v ] = $v;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_PEOPLE );
	}

	/* ── which Project it is for ──────────────────────────────────────── */

	/** Is there a Jobs app to ask? */
	public static function has_projects(): bool {
		return class_exists( 'Zjob_Appointment_Link' ) && class_exists( 'Zjob_Project' );
	}

	/**
	 * An appointment's Project as the editor shows it: { linked: { id, code, name, place, kind } or null, held: it is on one
	 * this person may not open, can: this person may change it, suggestions: rows of the search }.
	 */
	public static function project_of( int $appt_id, int $viewer ): array {
		$out = array( 'success' => true, 'linked' => null, 'held' => false, 'can' => false, 'suggestions' => array() );
		$row = $viewer > 0 ? ZSCH_Appointments::get_raw( $appt_id ) : null;
		if ( ! self::has_projects() || ! is_array( $row ) || ! ZSCH_Appointments::can_view( $viewer, $row ) ) {
			return $out;
		}
		$out['can'] = (bool) ZSCH_Appointments::can_modify( $viewer, $row );
		$pid        = (string) Zjob_Appointment_Link::linked_project( $appt_id )['project_id'];
		if ( '' !== $pid ) {
			$map = apply_filters( 'zsch_board_appointment_projects', array(), array( $appt_id ), $viewer );
			$l   = is_array( $map ) && is_array( $map[ $appt_id ] ?? null ) ? $map[ $appt_id ] : null;
			if ( ! $l || (string) ( $l['project_id'] ?? '' ) !== $pid ) {
				return array( 'held' => true, 'can' => false ) + $out;
			}
			$who           = (array) Zjob_Project::customer_facts( $pid );
			$out['linked'] = array(
				'id'    => $pid,
				'code'  => sanitize_text_field( (string) ( $l['code'] ?? '' ) ),
				'name'  => sanitize_text_field( (string) ( '' !== (string) ( $who['name'] ?? '' ) ? $who['name'] : ( $who['business'] ?? '' ) ) ),
				'place' => sanitize_text_field( implode( ', ', array_filter( array( (string) ( $l['street'] ?? '' ), (string) ( $l['city'] ?? '' ) ), 'strlen' ) ) ),
				'kind'  => 'visit' === ( $l['kind'] ?? '' ) ? 'visit' : 'install',
			);
			return $out;
		}
		if ( $out['can'] ) { // names of customers go only to somebody who could use them here
			$maybe              = (array) Zjob_Appointment_Link::suggest( $appt_id, $viewer );
			$out['suggestions'] = ZSCH_Booking::project_rows( array_slice( (array) ( $maybe['candidates'] ?? array() ), 0, self::SUGGEST ) );
		}
		return $out;
	}

	/** Attach an appointment to a Project: project_of()'s answer again, with what was filled in on it, or { success: false, error }. */
	public static function attach( int $appt_id, string $project_id, int $actor ): array {
		$at = self::has_projects() ? Zjob_Appointment_Link::linked_project( $appt_id )['project_id'] : '';
		if ( ! self::has_projects() || '' === $project_id ) {
			return self::fail( self::has_projects() ? __( 'Which project?', 'zorderz' ) : __( 'Projects are not set up here.', 'zorderz' ) );
		}
		if ( '' !== $at && $at !== $project_id ) {
			return self::fail( self::project_of( $appt_id, $actor )['linked'] ? __( 'This appointment is on another project already. Take it off there first.', 'zorderz' ) : self::word_held() );
		}
		$res = Zjob_Appointment_Link::attach( $project_id, $appt_id, $actor );
		if ( empty( $res['ok'] ) ) {
			$why = array(
				'no_project'            => __( 'That project is not available on your account.', 'zorderz' ),
				'forbidden_project'     => __( 'That project is not available on your account.', 'zorderz' ),
				'no_appointment'        => __( 'That appointment is not there any more.', 'zorderz' ),
				'forbidden_appointment' => __( 'You cannot change this appointment.', 'zorderz' ),
				'owned_by_other'        => self::word_held(),
			);
			return self::fail( $why[ (string) ( $res['error'] ?? '' ) ] ?? __( 'That was not saved. Try again.', 'zorderz' ) );
		}
		$filled = array();
		if ( 'install' === ( $res['kind'] ?? '' ) ) { // a title or a place nobody typed; a look before the sale keeps its own words
			$did = Zjob_Appointment_Link::backfill_event( $appt_id, $actor );
			$row = ! empty( $did['filled'] ) ? ZSCH_Appointments::get_raw( $appt_id ) : null;
			foreach ( $row ? (array) $did['filled'] : array() as $k ) {
				$filled[ $k ] = (string) ( $row[ $k ] ?? '' );
			}
		}
		return self::project_of( $appt_id, $actor ) + array( 'filled' => (object) $filled );
	}

	/** Take an appointment off its Project. The appointment stays as it is. */
	public static function detach( int $appt_id, int $actor ): array {
		$row = $actor > 0 ? ZSCH_Appointments::get_raw( $appt_id ) : null;
		if ( ! self::has_projects() || ! is_array( $row ) || ! ZSCH_Appointments::can_modify( $actor, $row ) ) {
			return self::fail( __( 'You cannot change this appointment.', 'zorderz' ) );
		}
		$at = Zjob_Appointment_Link::linked_project( $appt_id );
		if ( '' !== $at['project_id'] ) {
			if ( Zjob_Appointment_Link::booked_for( $at['project_id'], $at['kind'] ) !== $appt_id ) {
				return self::fail( __( 'That was not saved. Try again.', 'zorderz' ) );
			}
			$res = Zjob_Appointment_Link::detach( $at['project_id'], $actor, $at['kind'] );
			if ( empty( $res['ok'] ) ) {
				return self::fail( self::word_held() );
			}
		}
		return self::project_of( $appt_id, $actor );
	}

	public static function rest_project( $req ) {
		return class_exists( 'ZSCH_Widget' ) && ! ZSCH_Widget::should_render() ? self::gone() : rest_ensure_response( self::project_of( (int) $req['id'], (int) get_current_user_id() ) );
	}

	public static function rest_attach( $req ) {
		return class_exists( 'ZSCH_Widget' ) && ! ZSCH_Widget::should_render() ? self::gone()
			: rest_ensure_response( self::attach( (int) $req['id'], ZSCH_Booking::clean_ref( $req->get_param( 'project_id' ) ), (int) get_current_user_id() ) );
	}

	public static function rest_detach( $req ) {
		return class_exists( 'ZSCH_Widget' ) && ! ZSCH_Widget::should_render() ? self::gone() : rest_ensure_response( self::detach( (int) $req['id'], (int) get_current_user_id() ) );
	}

	private static function word_held(): string {
		return __( 'This appointment is on a project you cannot open.', 'zorderz' );
	}

	private static function fail( string $why ): array {
		return array( 'success' => false, 'error' => $why );
	}

	private static function gone() {
		return new WP_Error( 'zsch_unavailable', __( 'Not available.', 'zorderz' ), array( 'status' => 404 ) );
	}

	/* ── invite by email ──────────────────────────────────────────────── */

	public static function invites(): bool {
		return 'no' !== get_option( self::OPT_INVITES, 'yes' );
	}

	/** Registered on `zdz_identity_pack_consumers`: flows.yml, `appointments`. */
	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['scheduler-appointments'] = ZDZ_Identity_Pack::option_consumer(
				__( 'Schedule: appointments', 'zorderz' ),
				'flows',
				array( 'appointments' ),
				array( __CLASS__, 'plan_pack' )
			);
		}
		return $consumers;
	}

	/** What a pack's `appointments` would write. */
	public static function plan_pack( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$raw  = $data['appointments'] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => 'appointments', 'why' => __( 'a group of settings: invite_by_email, look_words', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, 'appointments', $raw, array( 'invite_by_email', 'look_words' ) );
		if ( array_key_exists( 'look_words', $raw ) ) { // titles of visits that are not the work (ZSCH_Past_Visits)
			$words = is_array( $raw['look_words'] ) ? ZSCH_Past_Visits::clean_words( $raw['look_words'] ) : array();
			if ( ! $words || count( $words ) !== count( $raw['look_words'] ) ) {
				$plan['refused'][] = array( 'path' => 'appointments.look_words', 'why' => __( 'a list of at most 40 different words, each 2 to 40 characters', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, 'appointments.look_words', ZSCH_Past_Visits::OPT_LOOK, $words );
			}
		}
		if ( array_key_exists( 'invite_by_email', $raw ) ) {
			if ( ! is_bool( $raw['invite_by_email'] ) ) {
				$plan['refused'][] = array( 'path' => 'appointments.invite_by_email', 'why' => __( 'true or false', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, 'appointments.invite_by_email', self::OPT_INVITES, $raw['invite_by_email'] ? 'yes' : 'no' );
			}
		}
		return $plan;
	}
}
