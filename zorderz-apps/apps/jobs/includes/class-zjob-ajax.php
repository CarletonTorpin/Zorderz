<?php
/**
 * Zorderz Jobs — AJAX endpoints (the dashboard widget's server API).
 *
 * Every handler: verifies the nonce, resolves the TRUE server-side user
 * (get_current_user_id — never trusts a client-supplied id), and gates on the data
 * permission / oversight rule. The shared kiosk is refused everywhere.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_AJAX {

	public static function init(): void {
		add_action( 'wp_ajax_zjob_create',              [ __CLASS__, 'create' ] );
		add_action( 'wp_ajax_zjob_list',                [ __CLASS__, 'list_jobs' ] );
		add_action( 'wp_ajax_zjob_assignees',           [ __CLASS__, 'assignees' ] );
		add_action( 'wp_ajax_zjob_reassign',            [ __CLASS__, 'reassign' ] );
		add_action( 'wp_ajax_zjob_set_status',          [ __CLASS__, 'set_status' ] );
		add_action( 'wp_ajax_zjob_set_eta',             [ __CLASS__, 'set_eta' ] );
		add_action( 'wp_ajax_zjob_set_schedule',        [ __CLASS__, 'set_schedule' ] );
		add_action( 'wp_ajax_zjob_clear_schedule',      [ __CLASS__, 'clear_schedule' ] );
		add_action( 'wp_ajax_zjob_time_ask',            [ __CLASS__, 'time_ask' ] );
		add_action( 'wp_ajax_zjob_create_from_estimate', [ __CLASS__, 'create_from_estimate' ] );
		add_action( 'wp_ajax_zjob_estimate_rollup',     [ __CLASS__, 'estimate_rollup' ] );
		add_action( 'wp_ajax_zjob_line_types',          [ __CLASS__, 'line_types' ] );
		add_action( 'wp_ajax_zjob_worker_complete',     [ __CLASS__, 'worker_complete' ] );
		add_action( 'wp_ajax_zjob_close_job',           [ __CLASS__, 'close_job' ] );
		add_action( 'wp_ajax_zjob_self_attest_close',   [ __CLASS__, 'self_attest_close' ] ); // solo single-party attestation
		add_action( 'wp_ajax_zjob_extend_close',        [ __CLASS__, 'extend_close' ] );
		add_action( 'wp_ajax_zjob_test_jobs',           [ __CLASS__, 'test_jobs' ] );
		add_action( 'wp_ajax_zjob_clear_test_jobs',     [ __CLASS__, 'clear_test_jobs' ] );
	}

	/** Shared preamble: verify nonce, return the true current user id, block kiosk. */
	/** What "Send as jobs" answers: "2 lines sent as jobs.", "1 of 3 lines sent as jobs.", "1 line sent as a job." */
	private static function sent_words( int $made, int $asked ): string {
		return ( $made === $asked ? '' : $made . ' of ' ) . ( 1 === $asked ? '1 line sent as a job.' : $asked . ' lines sent as jobs.' );
	}

	private static function gate(): int {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( [ 'message' => 'not_logged_in' ], 403 );
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			wp_send_json_error( [ 'message' => 'kiosk_forbidden' ], 403 );
		}
		return $uid;
	}

	/** Create a job and mirror it to the CRM (child lead). Requires the handoff permission. */
	public static function create(): void {
		$uid = self::gate();

		if ( ! ZJOB_Jobs::user_can_hand_off( $uid ) ) {
			wp_send_json_error( [ 'message' => 'not_permitted' ], 403 );
		}

		$assignee = isset( $_POST['assigned_user_id'] ) ? (int) $_POST['assigned_user_id'] : 0;
		if ( $assignee <= 0 || ! get_userdata( $assignee ) ) {
			wp_send_json_error( [ 'message' => 'bad_assignee' ], 400 );
		}

		$data = [
			'component'         => isset( $_POST['component'] ) ? sanitize_key( wp_unslash( $_POST['component'] ) ) : '',
			'customer_name'     => isset( $_POST['customer_name'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_name'] ) ) : '',
			'source_ref'        => isset( $_POST['source_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['source_ref'] ) ) : '',
			'parent_lead_id'    => isset( $_POST['parent_lead_id'] ) ? (int) $_POST['parent_lead_id'] : 0,
			'crm_contact_id'    => isset( $_POST['crm_contact_id'] ) ? (int) $_POST['crm_contact_id'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in self::gate() above.
			'assigned_user_id'  => $assignee,
			'brand'             => isset( $_POST['brand'] ) ? sanitize_text_field( wp_unslash( $_POST['brand'] ) ) : '',
			'qty'               => isset( $_POST['qty'] ) ? ZJOB_Jobs::count_of( sanitize_text_field( wp_unslash( $_POST['qty'] ) ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in self::gate() above.
			'notes'             => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '',
			'customer_business' => isset( $_POST['customer_business'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_business'] ) ) : '',
			'customer_address'  => isset( $_POST['customer_address'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_address'] ) ) : '',
			'customer_phone'    => isset( $_POST['customer_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_phone'] ) ) : '',
			'access_notes'      => isset( $_POST['access_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['access_notes'] ) ) : '',
		];

		$id = ZJOB_Jobs::create( $data, $uid );
		if ( $id <= 0 ) {
			wp_send_json_error( [ 'message' => 'create_failed' ], 500 );
		}

		// Mirror into the CRM (best-effort; the app record already exists).
		$crm = [ 'ok' => false, 'child_lead_id' => 0, 'steps' => [], 'error' => 'skipped' ];
		$row = ZJOB_Jobs::get( $id );
		if ( $row && class_exists( 'ZJOB_CRM' ) ) {
			$crm = ZJOB_CRM::provider()->create_child_lead( $row );
			if ( ! empty( $crm['child_lead_id'] ) ) {
				ZJOB_Jobs::attach_child_lead( $id, (int) $crm['child_lead_id'] );
			}
		}

		wp_send_json_success( [
			'id'       => $id,
			'crm'      => [
				'ok'            => (bool) $crm['ok'],
				'child_lead_id' => (int) $crm['child_lead_id'],
				'steps'         => $crm['steps'],
				'error'         => (string) $crm['error'],
			],
			'message'  => $crm['ok']
				? 'Job created and mirrored to the CRM.'
				: 'Job saved. CRM sync incomplete (' . $crm['error'] . ') - the app record is intact.',
		] );
	}

	/**
	 * One Project's jobs out of the caller's own list, whatever their bucket (opened from a finished Project, "Present"
	 * would say there is nothing): [ rows, { id, code, name } or null ]. The Project only narrows the list, and it is named
	 * only when the list holds one of its jobs, so asking tells nobody that a Project is there.
	 */
	private static function project_jobs( int $uid, string $pid ): array {
		if ( ! class_exists( 'Zjob_Project' ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $pid ) ) {
			return [ [], null ];
		}
		$rows = ZJOB_Jobs::list_for( $uid, '', array_column( Zjob_Project::jobs_for( $pid ), 'id' ) );
		if ( ! $rows ) {
			return [ [], null ];
		}
		$p    = Zjob_Project::get_raw( $pid );
		$name = '';
		foreach ( $rows as $r ) {
			$name = '' !== $name ? $name : trim( (string) ( '' !== (string) $r['customer_name'] ? $r['customer_name'] : ( $r['customer_business'] ?? '' ) ) );
		}
		return [ $rows, [ 'id' => $pid, 'code' => (string) ( $p['human_code'] ?? '' ), 'name' => $name ] ];
	}

	/** List jobs the caller may see: bucketed Past/Present/Future, or (project_id) one Project's, all of them. */
	public static function list_jobs(): void {
		$uid = self::gate();
		if ( class_exists( 'ZJOB_User_Log' ) && method_exists( 'ZJOB_User_Log', 'log_active_daily' ) ) {
			ZJOB_User_Log::log_active_daily( $uid, 'jobs_opened', 'jobs' );
		}
		$bucket_req = isset( $_POST['bucket'] ) ? sanitize_key( wp_unslash( $_POST['bucket'] ) ) : '';
		$status     = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$pid        = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in self::gate() above.
		$project    = null;
		if ( '' !== $pid ) {
			$bucket_req = '';
			list( $rows, $project ) = self::project_jobs( $uid, $pid );
		} else {
			$rows = ZJOB_Jobs::list_for( $uid, '' === $bucket_req ? $status : '' );
		}

		// The people and the finish photos of all the cards, read together.
		$people = [];
		$photos = [];
		foreach ( $rows as $r ) {
			array_push( $people, (int) $r['assigned_user_id'], (int) $r['created_by'], (int) ( $r['closed_by'] ?? 0 ) );
			if ( in_array( (string) $r['status'], [ 'pending_close', 'done' ], true ) ) {
				$photos = array_merge( $photos, (array) json_decode( (string) ( $r['finish_media_ids'] ?? '' ), true ) );
			}
		}
		if ( function_exists( 'zdz_people_ready' ) ) {
			zdz_people_ready( array_unique( array_filter( $people ) ) );
		}
		if ( class_exists( 'ZJOB_Photos' ) ) {
			ZJOB_Photos::tokens_ready( array_filter( $photos, 'is_numeric' ) );
		}

		// Whose the time of each is: set here, or asked about; and what is asked.
		$times = ZJOB_Set_Time::for_cards( (int) $uid, $rows );

		/** The estimates this person can make the invoice of now, because their work is finished. Estimates answers. */
		$to_bill = array_map( 'intval', (array) apply_filters( 'zest_to_bill', [], (int) $uid ) );

		$out = array_map( static function ( $r ) use ( $uid, $times, $to_bill ) {
			$time     = $times[ (int) $r['id'] ];
			$r        = $time['job'];
			$assignee = get_userdata( (int) $r['assigned_user_id'] );
			$creator  = get_userdata( (int) $r['created_by'] );
			$is_mine  = ( (int) $r['assigned_user_id'] === (int) $uid );
			$status   = (string) $r['status'];
			$bill_id  = 'done' === $status && in_array( (int) ( $r['estimate_id'] ?? 0 ), $to_bill, true ) ? (int) $r['estimate_id'] : 0;

			$finish_photos = [];
			$finish_done   = in_array( $status, [ 'pending_close', 'done' ], true );
			if ( $finish_done && class_exists( 'ZJOB_Photos' ) ) {
				$mids = json_decode( (string) ( $r['finish_media_ids'] ?? '' ), true );
				if ( is_array( $mids ) && ! empty( $mids ) ) {
					$finish_photos = ZJOB_Photos::links_for( $mids );
				}
			}
			$can_complete = ( $is_mine || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( (int) $uid ) ) )
				&& in_array( $status, [ 'open', 'in_progress' ], true );

			$can_close      = ( 'pending_close' === $status ) && ZJOB_Jobs::actor_can_close( (int) $uid, $r );
			// Solo operator: the worker may self-attest ONLY when no distinct second
			// party exists to close it. Recorded as single_party_attested (never two_party).
			$can_self_attest = ( 'pending_close' === $status ) && $is_mine && ! $can_close
				&& ZJOB_Jobs::self_attest_allowed( $r, (int) $uid );
			$closed_by = (int) ( $r['closed_by'] ?? 0 );
			$closer    = $closed_by > 0 ? get_userdata( $closed_by ) : null;

			return [
				'id'                => (int) $r['id'],
				'component'         => $r['component'],
				'component_label'   => function_exists( 'zjob_component_label' ) ? zjob_component_label( (string) $r['component'] ) : (string) $r['component'],
				'customer_name'     => $r['customer_name'],
				'customer_business' => $r['customer_business'] ?? '',
				'customer_address'  => $r['customer_address'] ?? '',
				'customer_phone'    => $r['customer_phone'] ?? '',
				'access_notes'      => $r['access_notes'] ?? '',
				'source_ref'        => $r['source_ref'],
				'brand'             => $r['brand'],
				'qty'               => ZJOB_Jobs::count_of( $r['qty'] ),
				'notes'             => $r['notes'],
				'status'            => $status,
				'assignee_name'     => $assignee ? $assignee->display_name : __( 'Someone who left', 'zorderz' ),
				// Named only where somebody else handed it over: who gave a job to themselves is the person on it already.
				'creator_name'      => (int) $r['created_by'] === (int) $r['assigned_user_id'] ? '' : ( $creator ? $creator->display_name : ( (int) $r['created_by'] > 0 ? __( 'Someone who left', 'zorderz' ) : '' ) ),
				'is_mine'           => $is_mine,
				'bucket'            => ! empty( $time['ask']['can_answer'] ) || ( $bill_id && ZJOB_Jobs::solo() ) ? 'present' : ZJOB_Jobs::bucket_for( $r, (int) $uid, $time['can_schedule'] ),   // who asks for another time waits for this person
				'can_schedule'      => $time['can_schedule'],
				'asks'              => $time['asks'],        // somebody else set the time: this person asks for another one
				'time_set'          => $time['set_words'],
				'time_of_project'   => $time['of_project'],  // it is the visit booked for the whole project
				'ask'               => $time['ask'],         // the open one: their own, or one this person may answer
				'can_complete'      => $can_complete,
				'can_close'         => $can_close,
				'can_self_attest'   => $can_self_attest,
				'assurance_level'   => (string) ( $r['assurance_level'] ?? '' ),
				'scheduled_appt_id'   => (int) ( $r['scheduled_appt_id'] ?? 0 ),
				'scheduled_start_utc' => $r['scheduled_start_utc'] ?? '',
				'scheduled_end_utc'   => $r['scheduled_end_utc'] ?? '',
				'scheduled_tz'        => $r['scheduled_tz'] ?? '',
				'eta_status'        => $r['eta_status'] ?? '',
				'eta_at'            => $r['eta_at'] ?? '',
				'started_at'        => $r['started_at'] ?? '',
				'worker_done_at'    => $r['worker_done_at'] ?? '',
				'finish_verified'   => (int) ( $r['finish_verified'] ?? 0 ) === 1,
				'finish_photos'     => $finish_photos,
				'no_photo'          => $finish_done && ZJOB_Jobs::without_photo( $r ),
				'to_bill'           => $bill_id,
				'of_estimate'       => (int) ( $r['estimate_id'] ?? 0 ) > 0,
				'closed_at'         => $r['closed_at'] ?? '',
				'closed_by_name'    => $closer ? $closer->display_name : '',
				'close_deadline'      => $r['close_deadline'] ?? '',
				'close_extended_count'=> (int) ( $r['close_extended_count'] ?? 0 ),
				'child_lead_id'     => (int) $r['crm_child_lead_id'],
				'ready'             => ZJOB_Job_Stage::ready_words( $r ),
				'stage'             => ZJOB_Job_Stage::said( $r ),
				'created_at'        => $r['created_at'],
			];
		}, $rows );
		$out = ZJOB_Media::on_cards( $out, $rows, $uid ); // each card's photos, camera and map point, in one read each
		$out = class_exists( 'ZJOB_Sealed' ) ? ZJOB_Sealed::on_cards( $out, $uid, array_column( $rows, 'estimate_id', 'id' ) ) : $out; // and what its Show code buttons need

		if ( in_array( $bucket_req, [ 'present', 'future', 'past' ], true ) ) {
			$out = array_values( array_filter( $out, static function ( $h ) use ( $bucket_req ) {
				return ( $h['bucket'] ?? '' ) === $bucket_req;
			} ) );
		}

		wp_send_json_success( [
			'jobs'                => $out,
			'pending_close_count' => ZJOB_Jobs::count_closable_pending( $uid ),
			// Whose jobs these are, in words: a short list reads the same whether it is everybody's or the caller's own.
			'scope'               => class_exists( 'ZJOB_Scope' ) ? ZJOB_Scope::label( ZJOB_Scope::for_user( $uid ) ) : '',
			'project'             => $project,
		] );
	}

	/** The people a caller may give a job to (ZJOB_Jobs::assignable_people). */
	public static function assignees(): void {
		$uid = self::gate();
		if ( ! ZJOB_Jobs::user_can_hand_off( $uid ) ) {
			wp_send_json_error( [ 'message' => 'not_permitted' ], 403 );
		}
		wp_send_json_success( [ 'assignees' => ZJOB_Jobs::assignable_people( $uid ) ] );
	}

	/** Reassign a job (actor must be able to manage it). */
	public static function reassign(): void {
		$uid          = self::gate();
		$id           = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$new_assignee = isset( $_POST['assigned_user_id'] ) ? (int) $_POST['assigned_user_id'] : 0;
		$ok = ZJOB_Jobs::reassign( $id, $new_assignee, $uid );
		if ( ! $ok ) {
			wp_send_json_error( [ 'message' => 'reassign_failed' ], 403 );
		}
		if ( class_exists( 'ZJOB_Notify' ) ) {
			$row = ZJOB_Jobs::get( $id );
			if ( $row ) { ZJOB_Notify::job_assigned( $row, $uid ); }
		}
		wp_send_json_success( [ 'id' => $id, 'assigned_user_id' => $new_assignee ] );
	}

	/**
	 * Set a job status (actor must be able to manage it). `expected` is the status the
	 * person's screen showed: when the job has moved on since (another device), the
	 * change is refused with 'moved' and the status it is in now.
	 */
	public static function set_status(): void {
		$uid      = self::gate();
		$id       = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$status   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$expected = isset( $_POST['expected'] ) ? sanitize_key( wp_unslash( $_POST['expected'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in self::gate() above.
		$res      = ZJOB_Jobs::change_status( $id, $status, $uid, $expected );
		if ( empty( $res['ok'] ) ) {
			if ( 'moved' === ( $res['error'] ?? '' ) ) {
				wp_send_json_error( [ 'message' => 'moved', 'current' => (string) $res['current'] ], 409 );
			}
			wp_send_json_error( [ 'message' => 'status_failed' ], 403 );
		}
		wp_send_json_success( [ 'id' => $id, 'status' => $status ] );
	}

	/** How many test jobs "Clear test jobs" would clear, with a few names (administrators only). */
	public static function test_jobs(): void {
		$uid = self::gate();
		if ( ! ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $uid ) ) ) {
			wp_send_json_error( [ 'message' => 'not_permitted' ], 403 );
		}
		wp_send_json_success( ZJOB_Jobs::test_jobs_summary() );
	}

	/** Clear the test jobs: cancelled if still active, hidden from the list, never deleted. */
	public static function clear_test_jobs(): void {
		$uid = self::gate();
		$res = ZJOB_Jobs::clear_test_jobs( $uid );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( [ 'message' => (string) $res['error'] ], 403 );
		}
		wp_send_json_success( [ 'count' => (int) $res['count'] ] );
	}

	/** Worker inbox: record an ETA signal on the worker's own job. */
	public static function set_eta(): void {
		$uid = self::gate();
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$eta = isset( $_POST['eta'] ) ? sanitize_key( wp_unslash( $_POST['eta'] ) ) : '';
		if ( $id <= 0 ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}
		$res = ZJOB_Jobs::set_eta( $id, $eta, $uid );
		if ( empty( $res['ok'] ) ) {
			$map  = [ 'bad_eta' => 400, 'not_found' => 404, 'not_permitted' => 403, 'kiosk_forbidden' => 403, 'bad_state' => 409 ];
			$code = $map[ (string) $res['error'] ] ?? 400;
			wp_send_json_error( [ 'message' => (string) $res['error'] ], $code );
		}
		$row = ZJOB_Jobs::get( $id );
		if ( $row && class_exists( 'ZJOB_CRM' ) ) {
			ZJOB_CRM::provider()->post_eta_note( $row, $eta, $uid );
		}
		wp_send_json_success( [
			'id'         => $id,
			'status'     => (string) $res['status'],
			'eta_status' => (string) $res['eta_status'],
			'started'    => (bool) $res['started'],
			'message'    => ( 'on_my_way' === $eta ) ? 'On your way - marked started.' : 'Flagged: running late.',
		] );
	}

	/** Set/move a job's scheduled time. Dispatch-gated. */
	public static function set_schedule(): void {
		$uid   = self::gate();
		$id    = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$start = isset( $_POST['start_local'] ) ? sanitize_text_field( wp_unslash( $_POST['start_local'] ) ) : '';
		$dur   = isset( $_POST['duration_min'] ) ? (int) $_POST['duration_min'] : 0;
		if ( $id <= 0 || $start === '' ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}
		$res = ZJOB_Jobs::set_schedule( $id, $start, $dur, $uid );
		if ( empty( $res['ok'] ) ) {
			$code = in_array( $res['error'], [ 'not_permitted', 'must_ask' ], true ) ? 403 : 400;
			wp_send_json_error( [ 'message' => $res['error'] ], $code );
		}
		if ( class_exists( 'ZJOB_Notify' ) ) {
			$row = ZJOB_Jobs::get( $id );
			if ( $row ) { ZJOB_Notify::job_assigned( $row, $uid ); }
		}
		wp_send_json_success( [
			'id'                  => $id,
			'appt_id'             => (int) $res['appt_id'],
			'scheduled_start_utc' => $res['scheduled_start_utc'],
			'scheduled_tz'        => $res['scheduled_tz'],
		] );
	}

	/** A time somebody else set: ask for another one, take the ask back, say yes or no (ZJOB_Set_Time::act()). */
	public static function time_ask(): void {
		$uid = self::gate();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- gate() checked the nonce
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( $id <= 0 || ! in_array( $op, [ 'ask', 'back', 'yes', 'no' ], true ) ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}
		$res = ZJOB_Set_Time::act( $uid, $id, $op, [
			'start_local' => isset( $_POST['start_local'] ) ? sanitize_text_field( wp_unslash( $_POST['start_local'] ) ) : '',
			'note'        => isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '',
			'ask_id'      => isset( $_POST['ask_id'] ) ? (int) $_POST['ask_id'] : 0,
		] );
		// phpcs:enable
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( [ 'message' => $res['error'] ], 409 );
		}
		wp_send_json_success( [ 'id' => $id ] );
	}

	/** Clear a job's schedule. Gated as setting it is. */
	public static function clear_schedule(): void {
		$uid = self::gate();
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}
		$res = ZJOB_Jobs::clear_schedule( $id, $uid );
		if ( empty( $res['ok'] ) ) {
			$code = in_array( $res['error'], [ 'not_permitted', 'must_ask' ], true ) ? 403 : 400;
			wp_send_json_error( [ 'message' => $res['error'] ], $code );
		}
		wp_send_json_success( [ 'id' => $id ] );
	}

	/**
	 * Create one or more jobs from selected estimate line items. The Estimates app
	 * posts the already-known line + customer data here; this endpoint owns job
	 * creation, so Jobs stays the single source of truth.
	 */
	public static function create_from_estimate(): void {
		$uid = self::gate();
		if ( ! ZJOB_Jobs::user_can_hand_off( $uid ) ) {
			wp_send_json_error( [ 'message' => 'not_permitted' ], 403 );
		}

		$assignee = isset( $_POST['assigned_user_id'] ) ? (int) $_POST['assigned_user_id'] : 0;
		if ( $assignee <= 0 || ! get_userdata( $assignee ) ) {
			wp_send_json_error( [ 'message' => 'bad_assignee' ], 400 );
		}

		$lines = json_decode( isset( $_POST['lines_json'] ) ? (string) wp_unslash( $_POST['lines_json'] ) : '', true );
		if ( ! is_array( $lines ) || empty( $lines ) ) {
			wp_send_json_error( [ 'message' => 'no_lines' ], 400 );
		}

		$customer_name     = isset( $_POST['customer_name'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_name'] ) ) : '';
		$customer_business = isset( $_POST['customer_business'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_business'] ) ) : '';
		$customer_address  = isset( $_POST['customer_address'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_address'] ) ) : '';
		$customer_phone    = isset( $_POST['customer_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_phone'] ) ) : '';
		$crm_lead_id       = isset( $_POST['crm_lead_id'] ) ? (int) $_POST['crm_lead_id'] : ( isset( $_POST['ns_lead_id'] ) ? (int) $_POST['ns_lead_id'] : 0 );
		$crm_contact_id    = isset( $_POST['crm_contact_id'] ) ? (int) $_POST['crm_contact_id'] : ( isset( $_POST['ns_contact_id'] ) ? (int) $_POST['ns_contact_id'] : 0 );
		$estimate_num      = isset( $_POST['estimate_num'] ) ? sanitize_text_field( wp_unslash( $_POST['estimate_num'] ) ) : '';
		$estimate_id       = isset( $_POST['estimate_id'] ) ? (int) $_POST['estimate_id'] : 0;
		$context_note      = isset( $_POST['context_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['context_note'] ) ) : '';

		if ( ( $customer_address === '' || $customer_phone === '' || $customer_business === '' ) && $crm_contact_id > 0
			&& class_exists( 'ZJOB_CRM' ) ) {
			$r = ZJOB_CRM::provider()->resolve_contact_info( $crm_contact_id );
			if ( $customer_address === '' && ! empty( $r['address'] ) )   { $customer_address = $r['address']; }
			if ( $customer_phone === '' && ! empty( $r['phone'] ) )       { $customer_phone = $r['phone']; }
			if ( $customer_business === '' && ! empty( $r['business'] ) )  { $customer_business = $r['business']; }
		}

		// What the page and the CRM did not say, the estimate itself does: the crew needs the address and the phone.
		if ( class_exists( 'Zjob_Project' ) && ( $customer_name === '' || $customer_address === '' || $customer_phone === '' || $customer_business === '' ) ) {
			$c = Zjob_Project::estimate_customer( $estimate_id, $uid );
			$customer_name     = $customer_name !== '' ? $customer_name : sanitize_text_field( $c['name'] );
			$customer_business = $customer_business !== '' ? $customer_business : sanitize_text_field( $c['business'] );
			$customer_address  = $customer_address !== '' ? $customer_address : sanitize_text_field( $c['address'] );
			$customer_phone    = $customer_phone !== '' ? $customer_phone : sanitize_text_field( $c['phone'] );
		}

		$source_ref = $estimate_num !== '' ? ( 'estimate #' . $estimate_num ) : 'estimate';
		$results    = [];
		$whole      = ! empty( $_POST['whole'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in self::gate() above.

		// A line that only says where the work is, at no price, is not work: nobody can do it or close it.
		$lines = array_filter( $lines, static function ( $ln ) {
			return is_array( $ln ) && ! self::is_bookkeeping_line( (string) ( $ln['description'] ?? '' ), $ln );
		} );
		if ( empty( $lines ) ) {
			wp_send_json_error( [ 'message' => 'not_job_lines' ], 400 );
		}
		// The whole estimate as one job, once: a press that is repeated, or a second device, finds it there.
		if ( $whole ) {
			$there = self::job_there( $estimate_id );
			if ( $there > 0 ) {
				wp_send_json_error( [ 'message' => 'job_there', 'id' => $there ], 409 );
			}
			$lines = [ self::one_line( $lines ) ];
		}

		foreach ( $lines as $ln ) {
			$desc = isset( $ln['description'] ) ? sanitize_text_field( (string) $ln['description'] ) : '';
			if ( $desc === '' ) {
				continue;
			}
			$sub  = isset( $ln['sub_description'] ) ? sanitize_text_field( (string) $ln['sub_description'] ) : '';
			$dims = isset( $ln['dimensions'] ) ? sanitize_text_field( (string) $ln['dimensions'] ) : '';
			$qty  = ZJOB_Jobs::count_of( $ln['quantity'] ?? ( $ln['qty'] ?? 0 ) );
			$component = ( ! empty( $ln['component'] ) ) ? sanitize_key( (string) $ln['component'] ) : self::guess_component( $desc . ' ' . $sub );
			$brand     = self::guess_brand( $desc . ' ' . $sub );
			$line_index = isset( $ln['line_index'] ) ? (int) $ln['line_index'] : -1;
			$line_sig   = $whole ? ZJOB_Jobs::WHOLE : ZJOB_Jobs::line_sig( $desc, $sub, $dims, $qty );

			$note = implode( "\n", array_filter( [
				$whole ? sanitize_textarea_field( (string) $ln['said'] ) : $desc,
				$sub,
				( $dims !== '' ? ( 'Size: ' . $dims ) : '' ),
				( $context_note !== '' ? ( 'Note: ' . $context_note ) : '' ),
			] ) );

			$data = [
				'component'         => $component,
				'customer_name'     => $customer_name,
				'customer_business' => $customer_business,
				'customer_address'  => $customer_address,
				'customer_phone'    => $customer_phone,
				'source_ref'        => $source_ref,
				'parent_lead_id'    => $crm_lead_id,
				'crm_contact_id'    => $crm_contact_id,
				'assigned_user_id'  => $assignee,
				'brand'             => $brand,
				'qty'               => $qty,
				'notes'             => $note,
				'access_notes'      => '',
				'estimate_id'       => $estimate_id,
				'estimate_line_index' => $line_index,
				'estimate_line_sig' => $line_sig,
			];

			if ( $whole ) {   // two presses in the same moment: looked at again and made as one step (a minus: the job that is there)
				$make = static function () use ( $estimate_id, $data, $uid ) {
					$there = self::job_there( $estimate_id );
					return $there > 0 ? -$there : ZJOB_Jobs::create( $data, $uid );
				};
				$id = (int) ( class_exists( 'ZDZ_One_At_A_Time' ) ? ZDZ_One_At_A_Time::with( 'zjob_whole_' . $estimate_id, $make, 0 ) : $make() );   // the theme may be the version before
				if ( $id < 0 ) {
					wp_send_json_error( [ 'message' => 'job_there', 'id' => -$id ], 409 );
				}
			} else {
				$id = ZJOB_Jobs::create( $data, $uid );
			}
			if ( $id <= 0 ) {
				$results[] = [ 'ok' => false, 'error' => 'create_failed', 'desc' => $desc ];
				continue;
			}

			$crm_res = [ 'ok' => false, 'child_lead_id' => 0 ];
			$row     = ZJOB_Jobs::get( $id );
			if ( $row && class_exists( 'ZJOB_CRM' ) ) {
				$crm_res = ZJOB_CRM::provider()->create_child_lead( $row );
				if ( ! empty( $crm_res['child_lead_id'] ) ) {
					ZJOB_Jobs::attach_child_lead( $id, (int) $crm_res['child_lead_id'] );
				}
			}
			$results[] = [
				'ok'            => true,
				'id'            => $id,
				'component'     => $component,
				'child_lead_id' => (int) ( $crm_res['child_lead_id'] ?? 0 ),
				'desc'          => $desc,
			];
		}
		if ( $whole ) {
			self::whole_made( $results, $uid );
		}

		$created = count( array_filter( $results, static function ( $r ) { return ! empty( $r['ok'] ); } ) );
		wp_send_json_success( [
			'created'          => $created,
			'total'            => count( $results ),
			'assigned_user_id' => $assignee,
			'results'          => $results,
			'message'          => self::sent_words( (int) $created, count( $results ) ),
		] );
	}

	/** The first job of an estimate that was not cancelled, or 0. */
	private static function job_there( int $estimate_id ): int {
		foreach ( ZJOB_Jobs::jobs_for_estimate( $estimate_id ) as $j ) {
			if ( 'cancelled' !== (string) $j['status'] ) {
				return (int) $j['id'];
			}
		}
		return 0;
	}

	/**
	 * All the lines of an estimate as one line: what the job is called after (the first one), and `said`, every line with how
	 * many of it, one below the other. Its kind is the first kind a line names. PURE.
	 */
	public static function one_line( array $lines ): array {
		$said = [];
		$kind = '';
		$desc = '';
		foreach ( $lines as $ln ) {
			$d = trim( (string) ( $ln['description'] ?? '' ) );
			if ( '' === $d || ( is_numeric( $ln['unit_price'] ?? null ) && (float) $ln['unit_price'] < 0 ) ) {
				continue;   // a discount is money, and no work
			}
			$n      = ZJOB_Jobs::count_of( $ln['quantity'] ?? ( $ln['qty'] ?? 0 ) );
			$sub    = trim( (string) ( $ln['sub_description'] ?? '' ) );
			$dims   = trim( (string) ( $ln['dimensions'] ?? '' ) );
			$much   = class_exists( 'ZEST_Typed_Sums' ) ? ZEST_Typed_Sums::measured( $d, (float) $n ) : '';   // "Paint fence (300 sq ft)", and not "300 × Paint fence (per sq ft)"
			$said[] = ( '' !== $much ? $much : ( $n > 0 && 1 !== $n ? $n . ' × ' : '' ) . $d ) . ( '' !== $sub ? ' (' . $sub . ')' : '' ) . ( '' !== $dims ? ', ' . $dims : '' );
			$desc   = '' !== $desc ? $desc : ( '' !== $much ? $much : $d );
			$c      = sanitize_key( (string) ( $ln['component'] ?? '' ) );
			$kind   = '' !== $kind || '' === $c || 'other' === $c ? $kind : $c;
		}
		return [ 'description' => $desc, 'sub_description' => '', 'dimensions' => '', 'quantity' => 1, 'component' => $kind, 'line_index' => -1, 'said' => implode( "\n", $said ) ];
	}

	/** The answer after a whole estimate was made one job: its id, and the time it was given in the same press, when it was. */
	private static function whole_made( array $results, int $uid ): void {
		$id = (int) ( $results[0]['id'] ?? 0 );
		if ( $id <= 0 ) {
			wp_send_json_error( [ 'message' => 'create_failed' ], 500 );
		}
		$out   = [ 'created' => 1, 'total' => 1, 'id' => $id, 'scheduled' => false, 'message' => __( 'The job is made.', 'zorderz' ) ];
		$start = isset( $_POST['start_local'] ) ? sanitize_text_field( wp_unslash( $_POST['start_local'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in self::gate(), by the only caller
		if ( '' !== $start ) {
			$min = isset( $_POST['duration_min'] ) ? max( 15, min( 1440, (int) $_POST['duration_min'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
			$res = ZJOB_Jobs::set_schedule( $id, $start, $min, $uid );
			$out['scheduled'] = ! empty( $res['ok'] );
			$out['message']   = $out['scheduled'] ? __( 'The job is made and on your schedule.', 'zorderz' ) : __( 'The job is made. Its time could not be set, so set it in Jobs.', 'zorderz' );
		}
		$job = (array) ZJOB_Jobs::get( $id );
		if ( (int) ( $job['estimate_id'] ?? 0 ) > 0 ) {
			/** One person made a job of an estimate: its customer said yes. */
			do_action( 'zjob_estimate_made_job', (int) $job['estimate_id'], $uid );
		}
		if ( $out['scheduled'] && class_exists( 'ZJOB_Book' ) && ZJOB_Book::on( $uid ) ) {
			$out['visit'] = ZJOB_Book::booked( $job );   // whoever works alone can tell the customer at once
		}
		wp_send_json_success( $out );
	}

	/**
	 * What kind of work each of these lines is, as the catalog says it: { types: [ a kind of job, or '' ] }, in the order they
	 * were asked for. '' for a line the catalog does not know: a guess is not said to be one. Read-only; handoff-gated.
	 */
	public static function line_types(): void {
		$uid = self::gate();
		if ( ! ZJOB_Jobs::user_can_hand_off( $uid ) ) {
			wp_send_json_error( [ 'message' => 'not_permitted' ], 403 );
		}
		$texts = json_decode( isset( $_POST['lines_json'] ) ? (string) wp_unslash( $_POST['lines_json'] ) : '', true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON; every text of it is sanitized in types_of(); gate() checked the nonce
		wp_send_json_success( [ 'types' => self::types_of( is_array( $texts ) ? array_slice( array_values( $texts ), 0, 200 ) : [] ) ] );
	}

	/** @return string[] the kind of job of each text, '' where the catalog has none or names one that no job here can have. */
	public static function types_of( array $texts ): array {
		$kinds = function_exists( 'zjob_components' ) ? zjob_components() : [];
		return array_map( static function ( $t ) use ( $kinds ): string {
			$t   = is_scalar( $t ) ? mb_substr( sanitize_text_field( (string) $t ), 0, 500 ) : '';
			$is  = '' !== $t ? apply_filters( 'zdz_job_classify_component', null, $t ) : null;
			$key = is_string( $is ) ? sanitize_key( $is ) : '';
			return isset( $kinds[ $key ] ) ? $key : '';
		}, $texts );
	}

	/** Return the job rollup for an estimate. Read-only; handoff-gated. */
	public static function estimate_rollup(): void {
		$uid = self::gate();
		if ( ! ZJOB_Jobs::user_can_hand_off( $uid ) ) {
			wp_send_json_error( [ 'message' => 'not_permitted' ], 403 );
		}
		$estimate_id = isset( $_POST['estimate_id'] ) ? (int) $_POST['estimate_id'] : 0;
		if ( $estimate_id <= 0 ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}
		$all = ZJOB_Jobs::rollup_for_estimate( $estimate_id, $uid );
		wp_send_json_success( $all + [ 'project_id' => $all['jobs'] ? ZJOB_Home_Day::project_of( $estimate_id ) : '' ] );
	}

	/* =======================================================================
	 * TWO-PARTY COMPLETION
	 * ======================================================================= */

	/** The worker marks THEIR part of a job complete (the finish photos the business asks for + GPS). */
	public static function worker_complete(): void {
		$uid = self::gate();
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}

		$media_ids = self::parse_id_list( isset( $_POST['media_ids'] ) ? (string) wp_unslash( $_POST['media_ids'] ) : '' );
		$gps = [
			'lat'      => isset( $_POST['gps_lat'] ) ? (string) $_POST['gps_lat'] : '',
			'lng'      => isset( $_POST['gps_lng'] ) ? (string) $_POST['gps_lng'] : '',
			'accuracy' => isset( $_POST['gps_accuracy'] ) ? (string) $_POST['gps_accuracy'] : '',
		];

		$res = ZJOB_Jobs::worker_complete( $id, $media_ids, $gps, $uid );
		if ( empty( $res['ok'] ) ) {
			$map  = [ 'not_found' => 404, 'not_permitted' => 403, 'kiosk_forbidden' => 403, 'photos_required' => 400, 'bad_state' => 409 ];
			$code = $map[ (string) $res['error'] ] ?? 400;
			wp_send_json_error( [ 'message' => (string) $res['error'] ], $code );
		}

		$res['status'] = ZJOB_Jobs::close_own( $id, $uid );   // where nobody else has a word in it, finishing it closes it
		$crm         = [ 'ok' => false, 'error' => 'skipped' ];
		$row         = ZJOB_Jobs::get( $id );
		$photo_links = class_exists( 'ZJOB_Photos' ) ? ZJOB_Photos::links_for( $res['media_ids'] ) : [];
		if ( $row && class_exists( 'ZJOB_CRM' ) ) {
			$crm = ZJOB_CRM::provider()->post_completion_note( $row, $photo_links, (bool) $res['verified'], $uid );
		}

		if ( $row && class_exists( 'ZJOB_Notify' ) && 'done' !== $res['status'] ) {
			ZJOB_Notify::ready_to_close( $row, $uid );
		}

		wp_send_json_success( [
			'id'       => $id,
			'status'   => (string) $res['status'],
			'verified' => (bool) $res['verified'],
			'location' => (string) ( $res['location'] ?? '' ),
			'photos'   => $photo_links,
			'crm'      => [ 'ok' => (bool) ( $crm['ok'] ?? false ), 'error' => (string) ( $crm['error'] ?? '' ) ],
			'message'  => 'done' === $res['status'] ? __( 'Finished.', 'zorderz' ) : 'Marked complete. It can now be closed out.',
		] );
	}

	/** The two-party close-out: pending_close -> done (assurance: two_party). */
	public static function close_job(): void {
		$uid = self::gate();
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}

		$res = ZJOB_Jobs::close_job( $id, $uid );
		if ( empty( $res['ok'] ) ) {
			$map  = [ 'not_found' => 404, 'not_permitted' => 403, 'kiosk_forbidden' => 403, 'not_pending_close' => 409 ];
			$code = $map[ (string) $res['error'] ] ?? 400;
			wp_send_json_error( [ 'message' => (string) $res['error'] ], $code );
		}

		$crm = [ 'ok' => false, 'error' => 'skipped' ];
		$row = ZJOB_Jobs::get( $id );
		if ( $row && class_exists( 'ZJOB_CRM' ) ) {
			$crm = ZJOB_CRM::provider()->close_child_lead( $row, $uid );
		}

		wp_send_json_success( [
			'id'        => $id,
			'status'    => (string) $res['status'],
			'assurance' => (string) ( $res['assurance'] ?? '' ),
			'crm'       => [
				'ok'            => (bool) ( $crm['ok'] ?? false ),
				'error'         => (string) ( $crm['error'] ?? '' ),
				'status_after'  => $crm['status_after'] ?? null,
				'outcome'       => (string) ( $crm['outcome'] ?? '' ),
				'needs_outcome' => (bool) ( $crm['needs_outcome'] ?? false ),
				'steps'         => $crm['steps'] ?? [],
			],
			'message'   => 'Closed out. Nice work.',
		] );
	}

	/**
	 * Solo-operator single-party attestation close. When no distinct second party
	 * exists, the worker closes their own job with a RECORDED attestation reason.
	 * Recorded as single_party_attested (never two_party) and logged as a disposition.
	 */
	public static function self_attest_close(): void {
		$uid    = self::gate();
		$id     = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		if ( $id <= 0 ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}
		$res = ZJOB_Jobs::worker_self_attest_close( $id, $reason, $uid );
		if ( empty( $res['ok'] ) ) {
			$map  = [ 'reason_required' => 400, 'not_found' => 404, 'not_permitted' => 403, 'kiosk_forbidden' => 403, 'not_pending_close' => 409, 'two_party_required' => 409 ];
			$code = $map[ (string) $res['error'] ] ?? 400;
			wp_send_json_error( [ 'message' => (string) $res['error'] ], $code );
		}

		// Mirror the close to the CRM the same not-a-sale way a two-party close does.
		$crm = [ 'ok' => false, 'error' => 'skipped' ];
		$row = ZJOB_Jobs::get( $id );
		if ( $row && class_exists( 'ZJOB_CRM' ) ) {
			$crm = ZJOB_CRM::provider()->close_child_lead( $row, $uid );
		}

		wp_send_json_success( [
			'id'        => $id,
			'status'    => (string) $res['status'],
			'assurance' => (string) ( $res['assurance'] ?? '' ),
			'crm'       => [ 'ok' => (bool) ( $crm['ok'] ?? false ), 'error' => (string) ( $crm['error'] ?? '' ) ],
			'message'   => 'Closed with a recorded single-party attestation.',
		] );
	}

	/** Extend a pending_close job's auto-close deadline. Requires a written reason. */
	public static function extend_close(): void {
		$uid    = self::gate();
		$id     = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$days   = isset( $_POST['days'] ) ? (int) $_POST['days'] : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( [ 'message' => 'bad_request' ], 400 );
		}
		$res = ZJOB_Jobs::extend_close( $id, $reason, $days, $uid );
		if ( empty( $res['ok'] ) ) {
			$map  = [ 'reason_required' => 400, 'not_found' => 404, 'not_permitted' => 403, 'kiosk_forbidden' => 403, 'not_pending_close' => 409 ];
			$code = $map[ (string) $res['error'] ] ?? 400;
			wp_send_json_error( [ 'message' => (string) $res['error'] ], $code );
		}
		wp_send_json_success( [
			'id'             => $id,
			'close_deadline' => (string) ( $res['close_deadline'] ?? '' ),
			'count'          => (int) ( $res['count'] ?? 0 ),
			'message'        => 'Deadline extended.',
		] );
	}

	/**
	 * What the sheet of a whole estimate starts with (Schedule → Visits): when the business usually opens ("08:00"), the steps
	 * its visits go in, and how long the work usually takes, both in minutes. The length is one hour where nobody has said.
	 *
	 * @return array{ usual:string, step:int, usual_min:int }
	 */
	public static function usual_visit(): array {
		$t = class_exists( 'ZSCH_Visits' ) ? ZSCH_Visits::times() : array( 'usual' => 540, 'step' => 15 );
		return array(
			'usual'     => sprintf( '%02d:%02d', intdiv( (int) $t['usual'], 60 ), (int) $t['usual'] % 60 ),
			'step'      => max( 5, (int) $t['step'] ),
			'usual_min' => max( 15, min( 720, (int) apply_filters( 'zdz_job_appt_duration_min', 60, array() ) ) ),
		);
	}

	/**
	 * The words an estimate line begins with when, at no price, it is not work to send to somebody: it says where the work
	 * is, or it is one of the lines the business puts first or last on every estimate (its document conventions).
	 *
	 * @return string[]
	 */
	public static function bookkeeping_lines(): array {
		$words = array( 'location', 'property location' );
		if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
			foreach ( (array) ZDZ_Doc_Conventions::get( 'estimate.leading', array() ) as $l ) {
				$words = array_merge( $words, array( $l['description'] ?? '' ), (array) ( $l['description_synonyms'] ?? array() ) );
			}
			foreach ( (array) ZDZ_Doc_Conventions::get( 'estimate.trailing', array() ) as $l ) {
				$words = array_merge( $words, array( $l['text'] ?? '' ), (array) ( $l['normalize_variants'] ?? array() ) );
			}
		}
		$words = (array) apply_filters( 'zjob_bookkeeping_lines', $words );
		return array_values( array_unique( array_filter( array_map( static function ( $w ) {
			return is_scalar( $w ) ? trim( (string) $w ) : '';
		}, $words ), 'strlen' ) ) );
	}

	/**
	 * Is this estimate line only bookkeeping (at no price it says where the work is, or closes the paper), not work to send
	 * to somebody? One that begins with one of bookkeeping_lines(). A line with a price always is work, and so is a
	 * free one that names some ("Repair, no charge").
	 */
	public static function is_bookkeeping_line( string $desc, array $line = [] ): bool {
		foreach ( [ 'unit_price', 'price', 'rate', 'unit_cost' ] as $k ) {
			if ( isset( $line[ $k ] ) && '' !== $line[ $k ] ) {
				if ( abs( (float) $line[ $k ] ) >= 0.005 ) {
					return false;
				}
				break;
			}
		}
		foreach ( self::bookkeeping_lines() as $start ) {
			if ( preg_match( '/^\s*' . preg_quote( $start, '/' ) . '(?![\p{L}\p{N}])/iu', $desc ) ) {
				return true;
			}
		}
		return false;
	}

	/** Parse a JSON array or comma-separated list into unique positive ints. */
	private static function parse_id_list( string $raw ): array {
		$raw = trim( $raw );
		if ( $raw === '' ) {
			return [];
		}
		$decoded = json_decode( $raw, true );
		$vals    = is_array( $decoded ) ? $decoded : explode( ',', $raw );
		$out     = [];
		foreach ( $vals as $v ) {
			$n = (int) $v;
			if ( $n > 0 ) {
				$out[] = $n;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The kind of job a line item's words ask for: what the catalog says
	 * (`zdz_job_classify_component`); else 'service' when it says repair, service or fix;
	 * else the default kind.
	 */
	public static function guess_component( string $text ): string {
		$pre = apply_filters( 'zdz_job_classify_component', null, $text );
		if ( is_string( $pre ) && $pre !== '' ) {
			return sanitize_key( $pre );
		}
		$t = strtolower( $text );
		if ( strpos( $t, 'repair' ) !== false || strpos( $t, 'service' ) !== false || strpos( $t, 'fix' ) !== false ) {
			return 'service';
		}
		return function_exists( 'zjob_default_component' ) ? zjob_default_component() : 'other';
	}

	/**
	 * The brand or model a line item names, from the catalog (`zdz_job_detect_brand`); '' without one.
	 */
	private static function guess_brand( string $text ): string {
		$b = apply_filters( 'zdz_job_detect_brand', '', $text );
		return is_string( $b ) ? sanitize_text_field( $b ) : '';
	}
}
