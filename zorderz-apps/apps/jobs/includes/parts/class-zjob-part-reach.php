<?php
/**
 * ZJOB_Part_Reach — the customer of a sold Project: "Email the customer" and "Call", beside the next step and in the People
 * block.
 *
 * WHERE THE CONTACT COMES FROM. Never from this app. The Estimates app is asked, as the signed-in person, through its read
 * verb estimate.contact_for, and decides whose customer it is. The phone number goes to the page; the email address never
 * does: it is read again when Email is pressed.
 *
 * WHO IS OFFERED IT. In the People block: may_reach(), an administrator and the people whose work it is (its salesperson,
 * whoever started it, a job's maker or holder), never somebody who only reads it through a grant, a team or a crew. Beside
 * the next step: its salesperson or an administrator (seller_tie()), while the customer has said yes and nothing is on the
 * calendar yet. Never the shared device, never in Privacy View.
 *
 * WHAT AN EMAIL IS. A draft: the words of ZEST_Reach_Sold for what it is about (a day, their order, a question), handed to
 * the person's own mailbox in the Email app (zib_compose_handoff), or, where that has none connected, to the phone's own
 * mail program. Nothing is ever sent from here.
 *
 *   POST zjob_customer_reach { nonce, project_id }         { phone, phone_label, can_email, about[] }. Asked only when the
 *                                                          button in the People block is pressed: opening a Project asks nothing
 *   POST zjob_contact_email  { nonce, project_id, about }  { mode: 'inbox', token } or { mode: 'mailto', href }
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Reach {

	const VERB = 'estimate.contact_for';

	public static function init(): void {
		ZJOB_Project_Parts::add( 'reach', array( 'detail' => array( __CLASS__, 'detail' ) ) );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
		add_action( 'wp_ajax_zjob_customer_reach', array( __CLASS__, 'ajax_reach' ) );
		add_action( 'wp_ajax_zjob_contact_email', array( __CLASS__, 'ajax_email' ) );
		// No _nopriv variants.
	}

	public static function words( $w ) {
		return ( is_array( $w ) ? $w : array() ) + array(
			'customer'       => __( 'Customer', 'zorderz' ),
			'theCustomer'    => __( 'The customer', 'zorderz' ),
			'callOrEmail'    => __( 'Call or email', 'zorderz' ),
			'emailCustomer'  => __( 'Email the customer', 'zorderz' ),
			'emailAbout'     => __( 'What about?', 'zorderz' ),
			'call'           => __( 'Call', 'zorderz' ),
			'askingEstimate' => __( 'Asking Estimates', 'zorderz' ),
			'writingDraft'   => __( 'Writing the draft', 'zorderz' ),
			'draftFailed'    => __( 'The draft could not be opened. Try again.', 'zorderz' ),
			'draftOpened'    => __( 'The draft is in your mail program. It goes when you send it there.', 'zorderz' ),
		);
	}

	/* ── who ────────────────────────────────────────────────────────────────────────────────────────────── */

	/** Its salesperson (the confirmed one, else whoever holds the code on it, else whoever wrote it), or an administrator. */
	public static function seller_tie( int $uid, array $project, array $jobs ): bool {
		if ( ! ZJOB_My_Next::is_person( $uid ) ) {
			return false;
		}
		if ( ZJOB_Project_People::is_admin( $uid ) ) {
			return true;
		}
		$sure = (int) ( ZJOB_Project_People::confirmed( (string) $project['id'] )['seller']['user_id'] ?? 0 );
		if ( $sure > 0 ) {
			return $sure === $uid;
		}
		$codes = ZJOB_Project_People::codes_on( $project, $jobs );
		if ( $codes ) {
			return (bool) array_intersect( $codes, ZJOB_Scope::sp_codes_for( $uid ) );
		}
		return (int) ( $project['created_by'] ?? 0 ) === $uid || in_array( $uid, array_map( 'intval', array_column( ZJOB_Part_Sold::shown( (string) $project['id'] ), 'created_by' ) ), true );
	}

	/** May this person ask for the customer's phone and email here? Estimates still decides whether it gives them. */
	public static function may_reach( int $uid, array $project, array $jobs ): bool {
		if ( ! ZJOB_My_Next::is_person( $uid ) || ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) ) {
			return false;
		}
		return self::seller_tie( $uid, $project, $jobs )
			|| in_array( Zjob_Project_Visibility::relationship( $uid, $project ), array( Zjob_Project_Visibility::REL_ALL, Zjob_Project_Visibility::REL_RELATED ), true );
	}

	/** The estimate behind the Project's customer: the newest one they accepted, else the newest. 0 for none. */
	public static function estimate_id( string $pid ): int {
		$ids = array_map( 'intval', array_column( ZJOB_Part_Sold::shown( $pid ), 'id' ) );
		return $ids ? max( $ids ) : 0;
	}

	/* ── what ───────────────────────────────────────────────────────────────────────────────────────────── */

	/** The customer has said yes, the work is not done, and nothing is on the calendar yet. */
	private static function due( array $project, array $jobs ): bool {
		if ( ! ZJOB_Installer_Suggest::won( $project, $jobs ) || ZJOB_Visits::live_id( (string) $project['id'], 'install' ) > 0 ) {
			return false;
		}
		foreach ( $jobs as $j ) {
			if ( in_array( (string) ( $j['status'] ?? '' ), ZJOB_My_Next::LIVE, true ) && ( (int) ( $j['scheduled_appt_id'] ?? 0 ) > 0 || '' !== (string) ( $j['scheduled_start_utc'] ?? '' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** What an email may be about here and now: [ { key, label } ]. A day while none is set, their order once one is placed, always a question. */
	private static function about( array $project, array $jobs ): array {
		if ( ! class_exists( 'ZEST_Reach_Sold' ) ) {
			return array();
		}
		$placed = array_filter( class_exists( 'ZJOB_Project_Orders' ) ? ZJOB_Project_Orders::for_project( (string) $project['id'] ) : array(), static function ( $o ) {
			return ZJOB_Project_Orders::ST_ORDERED === $o['status'];
		} );
		$on     = array( 'visit' => self::due( $project, $jobs ), 'order' => (bool) $placed && ! ZJOB_My_Next::is_installed( (string) ( $project['state'] ?? '' ), $jobs ), 'question' => true );
		$words  = ZEST_Reach_Sold::words();
		$out    = array();
		foreach ( array_keys( array_filter( $on ) ) as $k ) {
			$out[] = array( 'key' => $k, 'label' => (string) $words[ $k ]['label'] );
		}
		return $out;
	}

	/**
	 * The customer as Estimates gives them to the signed-in person: { email, phone, phone_label, first_name, number }, or null;
	 * $why is then 'denied' (Estimates refused), 'error' (it could not answer) or 'none' (nothing to ask). What the estimate
	 * itself does not hold is filled from its copy of the billing system's client, once Estimates has said yes.
	 */
	private static function contact( int $estimate_id, string &$why = '' ): ?array {
		$why = 'none';
		if ( $estimate_id <= 0 || ! class_exists( 'ZDZ_Capabilities' ) || ! ZDZ_Capabilities::get( self::VERB ) ) {
			return null;
		}
		try {
			$a = ZDZ_Capabilities::invoke( self::VERB, array( 'ref' => 'estimate:' . $estimate_id ) );
		} catch ( \Throwable $e ) {
			$a = null;
		}
		if ( ! is_array( $a ) || ! empty( $a['denied'] ) || empty( $a['success'] ) ) {
			$why = ! empty( $a['denied'] ) ? 'denied' : 'error';
			return null;
		}
		$why = '';
		$c   = array( 'email' => trim( (string) ( $a['email'] ?? '' ) ), 'phone' => trim( (string) ( $a['phone'] ?? '' ) ), 'first_name' => (string) ( $a['first_name'] ?? '' ), 'number' => (string) ( $a['number'] ?? '' ) );
		$row = class_exists( 'ZEST_Reach' ) && class_exists( 'ZEST_Access' ) ? ZEST_Access::row( $estimate_id ) : null;
		if ( $row ) {
			$more            = ZEST_Reach::contact( $row );
			$c['email']      = $more['email'];
			$c['phone']      = '' !== $more['call'] ? $more['call'] : $c['phone'];
			$c['first_name'] = $more['first'];
			$c['number']     = '' !== $c['number'] ? $c['number'] : (string) ( $row['doc_number'] ?? '' );
		}
		$c['phone_label'] = class_exists( 'ZEST_Reach' ) ? ZEST_Reach::phone_label( $c['phone'] ) : $c['phone'];
		return $c;
	}

	/** What a page may know of the customer: never the email address itself. Null when there is neither. */
	private static function shown( array $c, array $project, array $jobs ): ?array {
		return '' === $c['phone'] && '' === $c['email'] ? null
			: array( 'phone' => $c['phone'], 'phone_label' => $c['phone_label'], 'can_email' => '' !== $c['email'], 'about' => '' !== $c['email'] ? self::about( $project, $jobs ) : array() );
	}

	/** { people: may they press "Call or email"?, next: what stands beside the next step, or null }. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $visible );
		$eid = self::estimate_id( (string) $project['id'] );
		if ( $eid <= 0 || ! class_exists( 'ZDZ_Capabilities' ) || ! ZDZ_Capabilities::get( self::VERB ) || ! self::may_reach( $uid, $project, $jobs ) ) {
			return null;
		}
		$c = self::due( $project, $jobs ) && self::seller_tie( $uid, $project, $jobs ) ? self::contact( $eid ) : null;
		return array( 'people' => true, 'next' => $c ? self::shown( $c, $project, $jobs ) : null );
	}

	/* ── requests ───────────────────────────────────────────────────────────────────────────────────────── */

	/** The person, the Project and its jobs, when they may open it and reach its customer; else the request ends. */
	private static function gate(): array {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		if ( ! ZJOB_My_Next::is_person( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This action is not available on the shared device.', 'zorderz' ) ), 403 );
		}
		if ( ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) || ( class_exists( 'ZDZ_Plugin_API' ) && class_exists( 'ZJOB_Projects_App' ) && ! ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Not available on this account.', 'zorderz' ) ), 403 );
		}
		$p = ZJOB_Project_Locate::is_id( $pid ) ? Zjob_Project::get( $pid ) : null;
		if ( ! $p || ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
			wp_send_json_error( array( 'message' => __( 'That project is not available.', 'zorderz' ) ), 404 );
		}
		$jobs = Zjob_Project::jobs_for( $pid );
		if ( ! self::may_reach( $uid, $p, $jobs ) ) {
			wp_send_json_error( array( 'message' => __( 'The customer\'s phone and email are for the people on this job. Ask the salesperson.', 'zorderz' ) ), 403 );
		}
		return array( $uid, $p, $jobs );
	}

	/** The customer, or the end of the request with what stands in the way. */
	private static function or_say_why( array $project ): array {
		$eid = self::estimate_id( (string) $project['id'] );
		if ( $eid <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'This project has no estimate, so there is no customer phone or email to show.', 'zorderz' ) ), 422 );
		}
		$why = '';
		$c   = self::contact( $eid, $why );
		if ( ! $c && 'denied' === $why ) {
			wp_send_json_error( array( 'message' => __( 'Estimates shows the customer\'s phone and email to the estimate\'s salesperson and administrators. Ask the salesperson.', 'zorderz' ) ), 403 );
		}
		if ( ! $c ) {
			error_log( 'Zorderz Jobs: Estimates could not give a Project\'s customer (' . $why . ').' );
			wp_send_json_error( array( 'message' => __( 'The customer\'s phone and email could not be read just now. Try again in a minute.', 'zorderz' ) ), 503 );
		}
		return $c;
	}

	public static function ajax_reach(): void {
		list( , $p, $jobs ) = self::gate();
		$out = self::shown( self::or_say_why( $p ), $p, $jobs );
		if ( ! $out ) {
			wp_send_json_error( array( 'message' => __( 'There is no phone or email for this customer on the estimate.', 'zorderz' ) ), 422 );
		}
		wp_send_json_success( $out );
	}

	/** The first name of whoever writes, for the last lines. */
	private static function sender( int $uid ): string {
		$n = trim( (string) get_user_meta( $uid, 'first_name', true ) );
		$u = '' === $n ? get_userdata( $uid ) : null;
		return '' !== $n ? $n : (string) ( preg_split( '/\s+/u', trim( (string) ( $u ? $u->display_name : '' ) ) )[0] ?? '' );
	}

	public static function ajax_email(): void {
		list( $uid, $p, $jobs ) = self::gate();
		$about = isset( $_POST['about'] ) ? sanitize_key( wp_unslash( $_POST['about'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		$c     = self::or_say_why( $p );
		if ( '' === $c['email'] ) {
			wp_send_json_error( array( 'message' => __( 'There is no email address for this customer on the estimate.', 'zorderz' ) ), 422 );
		}
		$d = in_array( $about, array_column( self::about( $p, $jobs ), 'key' ), true ) ? ZEST_Reach_Sold::draft( $about, array( 'first_name' => $c['first_name'], 'number' => $c['number'], 'sender' => self::sender( $uid ) ) ) : null;
		if ( ! $d ) {
			wp_send_json_error( array( 'message' => __( 'That is not something to write about on this project now. Open it again.', 'zorderz' ) ), 409 );
		}
		$h = has_filter( 'zib_compose_handoff' ) ? apply_filters( 'zib_compose_handoff', null, $uid, array( 'to' => $c['email'], 'subject' => $d['subject'], 'body' => $d['body'] ) ) : null;
		if ( is_array( $h ) && 1 === preg_match( '/\A[a-f0-9]{32}\z/', (string) ( $h['token'] ?? '' ) ) ) {
			wp_send_json_success( array( 'mode' => 'inbox', 'token' => (string) $h['token'] ) );
		}
		wp_send_json_success( array( 'mode' => 'mailto', 'href' => 'mailto:' . rawurlencode( $c['email'] ) . '?subject=' . rawurlencode( $d['subject'] ) . '&body=' . rawurlencode( $d['body'] ) ) );
	}
}
