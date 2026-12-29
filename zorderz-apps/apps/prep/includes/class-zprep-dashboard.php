<?php
/**
 * Zorderz Prep: the requests of the app's page, the list of jobs to cut, and who may work which job.
 *
 * Every request checks the nonce and that the person may open Prep (ZDZ_Plugin_API), so the shared device never writes to
 * the CRM. What a request asks for is done by the engine, the reader and the CRM and billing adapters.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zprep-colors.php';     // the colour a job is cut in
require_once __DIR__ . '/class-zprep-grades.php';     // ... and its grade, where the material has more than one
require_once __DIR__ . '/class-zprep-marks.php';      // what happened to a job: printed, finished, kept in the list
require_once __DIR__ . '/class-zprep-queue.php';      // which jobs stay in the list, and in which order
require_once __DIR__ . '/class-zprep-projects.php';   // what the Jobs app knows of a job
require_once __DIR__ . '/class-zprep-job-sizes.php';  // the sizes typed for a job
require_once __DIR__ . '/class-zprep-bring.php';      // what goes with a job's ready-made pieces
require_once __DIR__ . '/class-zprep-job-desk.php';   // a customer's job: opened without a lead, typed, printed, finished
require_once __DIR__ . '/class-zprep-match-desk.php'; // a job is checked against its invoice or estimate

class ZPREP_Dashboard {

	public static function init(): void {
		add_action( 'wp_ajax_zprep_lookup', array( __CLASS__, 'ajax_lookup' ) );
		add_action( 'wp_ajax_zprep_parse_measurements', array( __CLASS__, 'ajax_parse_measurements' ) );
		add_action( 'wp_ajax_zprep_compute_cuts', array( __CLASS__, 'ajax_compute_cuts' ) );
		add_action( 'wp_ajax_zprep_sync_crm', array( __CLASS__, 'ajax_sync_crm' ) );
		add_action( 'wp_ajax_zprep_approved_to_cut', array( __CLASS__, 'ajax_approved_to_cut' ) );
		add_action( 'wp_ajax_zprep_report_problem', array( __CLASS__, 'ajax_report_problem' ) );
		add_action( 'wp_ajax_zprep_test_crm', array( __CLASS__, 'ajax_test_crm' ) );
		add_action( 'wp_ajax_zprep_test_billing', array( __CLASS__, 'ajax_test_billing' ) );
		add_action( 'wp_ajax_zprep_test_ai', array( __CLASS__, 'ajax_test_ai' ) );
		add_action( 'wp_ajax_zprep_leftovers_list', array( __CLASS__, 'ajax_leftovers_list' ) );
		add_action( 'wp_ajax_zprep_leftovers_update_bin', array( __CLASS__, 'ajax_leftovers_update_bin' ) );
		add_action( 'wp_ajax_zprep_leftovers_discard', array( __CLASS__, 'ajax_leftovers_discard' ) );
		add_action( 'wp_ajax_zprep_leftovers_export_csv', array( __CLASS__, 'ajax_leftovers_export_csv' ) );
		add_action( 'wp_ajax_zprep_section_save', array( __CLASS__, 'ajax_section_save' ) );
		add_action( 'wp_ajax_zprep_section_list', array( __CLASS__, 'ajax_section_list' ) );
		add_action( 'wp_ajax_zprep_section_delete', array( __CLASS__, 'ajax_section_delete' ) );
		add_action( 'wp_ajax_zprep_remake_create', array( __CLASS__, 'ajax_remake_create' ) );
		add_action( 'wp_ajax_zprep_remake_parse', array( __CLASS__, 'ajax_remake_parse' ) );
		add_action( 'wp_ajax_zprep_remakes_list', array( __CLASS__, 'ajax_remakes_list' ) );
		add_action( 'wp_ajax_zprep_remake_set_status', array( __CLASS__, 'ajax_remake_set_status' ) );
		add_action( 'wp_ajax_zprep_remake_mark_cut', array( __CLASS__, 'ajax_remake_mark_cut' ) );
		add_action( 'wp_ajax_zprep_internal_set_labor', array( __CLASS__, 'ajax_internal_set_labor' ) );
		add_action( 'wp_ajax_zprep_assign', array( __CLASS__, 'ajax_assign' ) );
		add_action( 'wp_ajax_zprep_unassign', array( __CLASS__, 'ajax_unassign' ) );
		add_action( 'wp_ajax_zprep_users_list', array( __CLASS__, 'ajax_users_list' ) );
	}

	/**
	 * Prep access WITHOUT any job-assignment grant: the person's own role/app grants. Used to
	 * tell a team member from a person who only holds assignments.
	 */
	public static function base_access( int $user_id ): bool {
		if ( ! class_exists( 'ZPREP_Assignments' ) ) {
			return self::user_can_access( $user_id );
		}
		return (bool) ZPREP_Assignments::without_grants( static function () use ( $user_id ) {
			return self::user_can_access( $user_id );
		} );
	}

	/**
	 * May $uid work this job (open its plan, read or tick its cut ledger, measure its sections, send it)?
	 *
	 * A SHOP JOB HAS ONE RULE, ASKED EVERYWHERE: for a remake or an internal order ('remake:<id>') everyone must pass
	 * can_work_remake(), whichever handler is asked. Otherwise a person who could not mark another person's shop job cut
	 * could still open its plan and tick its ledger (which the year-end page reads "cut by" from) by posting its key.
	 *
	 * For a customer job: a person who only holds job assignments may work only those; managers and team members
	 * pass. A job may be assigned under its estimate number, its invoice's, or its CRM lead: each key counts. A job that
	 * only the Jobs app has is open to whoever Jobs lets open its Project.
	 */
	public static function job_scope_allows( int $uid, int $lead_id, string $source_job ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		$key = class_exists( 'ZPREP_Assignments' ) ? ZPREP_Assignments::job_key_for( $lead_id, $source_job ) : '';
		if ( 0 === strpos( $key, 'remake:' ) ) {
			$rid = class_exists( 'ZPREP_Remakes' ) ? ZPREP_Remakes::id_from_job_key( $key ) : 0;
			return $rid > 0 && self::can_work_remake( $uid, $rid );
		}
		if ( 0 === strpos( $key, ZPREP_Projects::PREFIX ) && ! ZPREP_Projects::may_open( $uid, ZPREP_Projects::id_of( $key ) ) ) {
			return false;
		}
		if ( 'assignee' !== self::queue_mode( $uid ) ) {
			return true;
		}
		$keys = array( $key );
		if ( 0 === strpos( $key, 'inv:' ) ) {
			$keys[] = 'est:' . substr( $key, 4 ); // a card from an invoice was given under this key before invoices had one of their own
		}
		if ( $lead_id > 0 ) {
			$keys[] = 'lead:' . $lead_id;
		}
		foreach ( array_unique( array_filter( $keys ) ) as $k ) {
			if ( ZPREP_Assignments::viewer_assigned_to_job( $uid, $k ) ) {
				return true;
			}
		}
		return false;
	}

	/** Refuse the request when job_scope_allows() says no. */
	public static function enforce_job_scope( int $lead_id, string $source_job ): void {
		if ( ! ZPREP_Test_Jobs::open_to( (int) get_current_user_id(), $lead_id, $source_job ) ) {
			wp_send_json_error( array( 'message' => __( 'This job is not open to you.', 'zorderz' ) ), 403 );
		}
		if ( ! self::job_scope_allows( (int) get_current_user_id(), $lead_id, $source_job ) ) {
			wp_send_json_error( array( 'message' => __( 'You can only work the jobs assigned to you.', 'zorderz' ) ), 403 );
		}
	}

	/**
	 * May this person act on this remake or internal order (plan it, mark it cut or not cut, type its hours)?
	 *
	 *   a manager                        yes
	 *   the person it is assigned to     yes
	 *   anyone else with Prep            only an internal order that is nobody's, because that is in their cut list
	 *                                    (shop_jobs_for()): while it is open, any of them; once it is cut, only the
	 *                                    person the cut ledger says cut it (the year-end page is built from those
	 *                                    records); done or removed, nobody but a manager. Never a remake that is
	 *                                    nobody's: a remake is not listed for everyone.
	 *   a person who only holds assignments, a person without Prep, the shared device     no
	 *
	 * An order the shop sent that nobody has taken is nobody's to work yet, assigned or not. A test order is its maker's
	 * and that account's administrator's, whatever anybody else's role is (ZPREP_Privacy_View::sees()).
	 *
	 * shop_jobs_for() and this must agree: a card is shown exactly to those whose press it will take.
	 */
	public static function can_work_remake( int $uid, int $remake_id ): bool {
		if ( $uid <= 0 || $remake_id <= 0 || ! class_exists( 'ZPREP_Remakes' ) || ! class_exists( 'ZPREP_Assignments' ) ) {
			return false;
		}
		if ( ZPREP_Assignments::is_shared_device( $uid ) ) {
			return false; // the shared device is never a person who is given work, or named as having done it
		}
		$row = ZPREP_Remakes::get( $remake_id );
		if ( ZPREP_Remakes::is_test( $row ) ) {
			return ZPREP_Privacy_View::sees( $row, $uid );
		}
		if ( self::is_manager( $uid ) ) {
			return true;
		}
		$key = ZPREP_Remakes::job_key( $remake_id );
		if ( ZPREP_Remakes::is_asked( $row ) ) {
			return false;
		}
		if ( ZPREP_Assignments::viewer_assigned_to_job( $uid, $key ) ) {
			return true;
		}
		if ( ! $row || ! ZPREP_Remakes::is_internal( $row ) ) {
			return false;
		}
		if ( 0 !== ZPREP_Assignments::assignee_of( $key ) || ! self::base_access( $uid ) ) {
			return false;
		}
		$status = (string) $row['status'];
		if ( 'open' === $status ) {
			return true;
		}
		if ( 'cut' !== $status || ! class_exists( 'ZPREP_Cut_State' ) ) {
			return false;
		}
		$cut = ZPREP_Cut_State::pick( ZPREP_Cut_State::rows_for_job( $key ) );
		return $uid === (int) ( $cut['cut_by'] ?? 0 );
	}

	/**
	 * The shop's own jobs in $uid's cut list, as cards (no money on a card). An internal order a manager saves is listed at
	 * once: "open" is the whole test. One the shop SENT waits ('asked'): it is listed first of all, for whoever takes shop
	 * orders and for the person who sent it, and for nobody else until it is taken. A test order is listed for its maker
	 * and that account's administrator only.
	 *
	 *   a manager                 top: every open internal order. tail: every open or cut remake.
	 *   anyone else with Prep     top: every open internal order that is theirs or nobody's (one assigned to
	 *                             somebody else is that person's: the rule the list has for a customer job), and
	 *                             any open remake assigned to them.
	 *   a person who only holds   top: the jobs assigned to them, open or cut, until they are unassigned.
	 *   assignments
	 *   no Prep, the shared       nothing.
	 *   device
	 *
	 * `top` cards go above the customer jobs, newest first; `tail` cards after them. A job marked cut leaves the
	 * list of everyone but the person who only holds it by assignment.
	 *
	 * @return array{top:array,tail:array}
	 */
	public static function shop_jobs_for( int $uid, ?string $mode = null ): array {
		$out = array( 'top' => array(), 'tail' => array() );
		if ( $uid <= 0 || ! class_exists( 'ZPREP_Remakes' ) || ! class_exists( 'ZPREP_Assignments' ) || ZPREP_Assignments::is_shared_device( $uid ) ) {
			return $out;
		}
		$mode = null === $mode ? self::queue_mode( $uid ) : $mode;
		if ( 'assignee' === $mode ) {
			$out['top'] = ZPREP_Remakes::cards_for( $uid, false );
			return $out;
		}
		if ( 'manager' !== $mode && 'team' !== $mode ) {
			return $out;
		}
		$manager = 'manager' === $mode;
		$takes   = ZPREP_Photo_Order::takes_orders( $uid );
		foreach ( ZPREP_Remakes::list_asked_internal() as $row ) {
			if ( ZPREP_Privacy_View::sees( $row, $uid ) && ( $takes || $uid === (int) $row['created_by'] ) ) {
				$out['top'][] = ZPREP_Remakes::card( $row );
			}
		}
		foreach ( ZPREP_Remakes::list_open_internal() as $row ) {
			if ( ! ZPREP_Privacy_View::sees( $row, $uid ) ) {
				continue;
			}
			$card = ZPREP_Remakes::card( $row );
			$to   = (int) $card['assignee_id'];
			if ( $manager || 0 === $to || $to === $uid ) {
				$out['top'][] = $card;
			}
		}
		if ( $manager ) {
			$out['tail'] = ZPREP_Remakes::cards_for( $uid, true );
			return $out;
		}
		foreach ( ZPREP_Remakes::for_job_keys( ZPREP_Assignments::job_keys_for( $uid ) ) as $row ) {
			if ( ZPREP_Remakes::is_internal( $row ) || 'open' !== (string) $row['status'] ) {
				continue; // the internal ones are above; a remake that is cut has left the list
			}
			$out['top'][] = ZPREP_Remakes::card( $row );
		}
		return $out;
	}

	/** The internal order a job key names, or null (a remake, a customer job, a removed order, nonsense). */
	public static function internal_row_for_job( string $source_job ): ?array {
		if ( ! class_exists( 'ZPREP_Remakes' ) ) {
			return null;
		}
		$id = ZPREP_Remakes::id_from_job_key( trim( $source_job ) );
		if ( $id <= 0 ) {
			return null;
		}
		$row = ZPREP_Remakes::get( $id );
		if ( ! $row || ! ZPREP_Remakes::is_internal( $row ) || 'void' === (string) ( $row['status'] ?? '' ) ) {
			return null;
		}
		return $row;
	}

	/** Manager-only endpoints (owner/admin level), on top of the normal guard. */
	public static function manager_guard(): void {
		self::guard();
		if ( ! self::is_manager( (int) get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'Only a manager can do that.', 'zorderz' ) ), 403 );
		}
	}

	/**
	 * Server-authoritative app-access check. Uses the theme's canonical resolver so only
	 * users the platform would show the Prep tile to (owner/admin + explicitly-assigned
	 * roles) pass; the shared device never does.
	 */
	public static function user_can_access( ?int $user_id = null ): bool {
		$user_id = $user_id ?? get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		if ( is_callable( array( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) ) {
			return ZDZ_Plugin_API::user_can_access_app( (int) $user_id, ZPREP_APP_ID );
		}
		return user_can( $user_id, 'manage_options' );
	}

	/**
	 * Guard: keep AJAX JSON clean, verify nonce, gate on real app-access. For an account in Privacy View no buffer is ever
	 * ENDED here: the ones below this point code its reply, and without them it would leave as it is.
	 */
	public static function guard(): void {
		if ( ! headers_sent() ) {
			@ini_set( 'display_errors', '0' );
			if ( ZPREP_Privacy_View::on() ) {
				if ( ob_get_level() > 0 ) {
					@ob_clean();
				}
			} else {
				while ( ob_get_level() > 0 ) {
					@ob_end_clean();
				}
				ob_start();
			}
		}
		check_ajax_referer( ZPREP_NONCE, 'nonce' );
		if ( ! self::user_can_access() ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'zorderz' ) ), 403 );
		}
	}

	private static function admin_guard(): void {
		check_ajax_referer( ZPREP_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Admin only.', 'zorderz' ) ), 403 );
		}
	}

	/* ================================================================
	 * 1. LOOKUP
	 * ================================================================ */
	public static function ajax_lookup(): void {
		self::guard();
		$viewer = (int) get_current_user_id();
		$query  = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$card   = ZPREP_Job_Desk::posted_card();
		$mine   = 'assignee' === self::queue_mode( $viewer );
		// Somebody who works only the jobs given to them searches for nothing. A card of their own list, which came from
		// billing and has no lead, still opens.
		if ( $mine && ( '' === $card['key'] || ! self::job_scope_allows( $viewer, 0, $card['key'] ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You can only work the jobs assigned to you.', 'zorderz' ) ), 403 );
		}
		if ( '' === $query && '' === $card['key'] ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a search term.', 'zorderz' ) ) );
		}

		$crm = new ZPREP_Crm();
		if ( '' !== $card['key'] ) { // a card of the list was tapped: that job, not whatever its number or its name also finds
			$found = ZPREP_Job_Desk::open_card( $card, $crm, $viewer, $mine );
			if ( ! $found ) {
				wp_send_json_error( array( 'message' => __( 'No matching jobs found.', 'zorderz' ) ) );
			}
			wp_send_json_success( $found );
		}
		if ( $crm->is_ready() ) {
			$tests_out = 0;
			$all_leads = ZPREP_Test_Jobs::leads( $crm->find_all_leads_for_query( $query ), $viewer, $tests_out );
			$trace     = $tests_out > 0 ? array() : $crm->get_last_trace(); // its counts would tell of a lead left out
			if ( $tests_out > 0 && ! $all_leads ) {
				wp_send_json_error( array( 'message' => __( 'No matching jobs found.', 'zorderz' ) ) );
			}
			if ( $all_leads ) {
				wp_send_json_success( self::leads_found( $crm, $all_leads, $query, $viewer ) + array( 'trace' => $trace ) );
			}
		}

		// Then billing, then the Projects of the Jobs app: a job either of them has is planned from sizes typed here.
		$fb        = new ZPREP_Billing();
		$result    = $fb->is_ready() ? $fb->search( $query ) : array();
		$tests_out = 0;
		$found     = ZPREP_Test_Jobs::estimates( (array) ( $result['matches'] ?? array() ), $viewer, $tests_out );
		if ( $fb->is_ready() ) {
			$found = array_merge( $found, ZPREP_Job_Desk::invoices_numbered( $fb, $query, $viewer, $found ) );
		}
		if ( $found ) {
			wp_send_json_success( array( 'source' => 'billing', 'query' => $query, 'matches' => ZPREP_Job_Desk::matches( $found, $viewer ) ) );
		}
		$projects = $tests_out > 0 ? array() : ZPREP_Job_Desk::projects( $query, $viewer );
		if ( $projects ) {
			wp_send_json_success( array( 'source' => 'jobs', 'query' => $query, 'matches' => $projects ) );
		}
		if ( ! $fb->is_ready() || $tests_out > 0 ) {
			$trace = $tests_out > 0 ? array() : ( $crm->is_ready() ? $crm->get_last_trace() : array( 'CRM not configured.' ) );
			wp_send_json_error( array( 'message' => __( 'No matching jobs found.', 'zorderz' ), 'trace' => $trace ) );
		}
		wp_send_json_error( array( 'message' => $result['message'] ?? __( 'No jobs found.', 'zorderz' ) ) );
	}

	/** What the page is sent for the CRM leads a search or a card found: one opens at once, several are picked from. */
	public static function leads_found( ZPREP_Crm $crm, array $leads, string $query, int $viewer, bool $sure = true ): array {
		if ( 1 === count( $leads ) && $sure ) {
			$lead      = $leads[0];
			$block     = $crm->pick_measurement_block( $lead['notes'] );
			$meta      = self::extract_job_meta_from_note( $block );
			$est_num   = $meta['estimate_number'] ?? $lead['meta']['estimate_number'] ?? '';
			return array(
				'source'    => 'crm',
				'query'     => $query,
				'lead_id'   => $lead['id'],
				'lead_desc' => $lead['description'],
				'customer'  => array(
					'name'            => $meta['customer'] ?? $lead['meta']['customer'] ?? $query,
					'email'           => $meta['email'] ?? '',
					'phone'           => $meta['phone'] ?? '',
					'address'         => $meta['address'] ?? '',
					'estimate_number' => $est_num,
					'salesperson'     => $meta['salesperson'] ?? '',
				),
				// The install date goes with the job, for the cut sheet's Install line; null without the Jobs app.
				'install'   => ZPREP_Install_Date::for_reference( (int) $lead['id'], (string) $est_num, $viewer ),
				'notes'     => $lead['notes'],
			);
		}
		$choices = array();
		foreach ( $leads as $lead ) {
			$choices[] = array(
				'lead_id'      => $lead['id'],
				'description'  => $lead['description'],
				'customer'     => $lead['meta']['customer'] ?? '',
				'city'         => $lead['meta']['city'] ?? '',
				'date'         => $lead['meta']['date'] ?? '',
				'cut_count'    => (int) ( $lead['meta']['cut_count'] ?? 0 ),
				'estimate_num' => $lead['meta']['estimate_number'] ?? '',
				'notes'        => $lead['notes'],
			);
		}
		// The install date on each row of the picker, and which of them goes in first (several together show the earliest). The
		// rows and their order stay as they are.
		$choices = ZPREP_Install_Date::annotate_jobs( $choices, $viewer, true );
		$at      = array_filter( array_map( static function ( $c ) { return (int) ( $c['install_ts'] ?? 0 ); }, $choices ) );
		sort( $at );
		foreach ( $choices as $i => $c ) {
			$rank = array_search( (int) ( $c['install_ts'] ?? 0 ), $at, true );
			unset( $choices[ $i ]['install_ts'], $choices[ $i ]['install_day'] );
			if ( false !== $rank ) {
				$choices[ $i ]['install_rank'] = $rank;
			}
		}
		return array( 'source' => 'crm_multi', 'query' => $query, 'leads' => $choices );
	}

	private static function extract_job_meta_from_note( string $block ): array {
		$meta = array();
		if ( preg_match( '/Customer:\s*(.+)/i', $block, $m ) ) {
			$meta['customer'] = trim( $m[1] );
		}
		if ( preg_match( '/Address:\s*(.+)/i', $block, $m ) ) {
			$meta['address'] = trim( $m[1] );
		}
		if ( preg_match( '/Phone:\s*(.+)/i', $block, $m ) ) {
			$meta['phone'] = trim( $m[1] );
		}
		if ( preg_match( '/Email:\s*(\S+)/i', $block, $m ) ) {
			$meta['email'] = trim( $m[1] );
		}
		if ( '' !== ZPREP_Notes::block_number( $block ) ) {
			$meta['estimate_number'] = ZPREP_Notes::block_number( $block );
		}
		if ( preg_match( '/Salesperson:\s*(.+)/i', $block, $m ) ) {
			$meta['salesperson'] = trim( $m[1] );
		}
		return $meta;
	}

	/* ================================================================
	 * 2. PARSE MEASUREMENTS
	 * ================================================================ */
	public static function ajax_parse_measurements(): void {
		self::guard();
		$customer = json_decode( isset( $_POST['customer'] ) ? wp_unslash( $_POST['customer'] ) : '', true );
		if ( ! is_array( $customer ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing customer payload.', 'zorderz' ) ) );
		}
		$cached_notes = json_decode( isset( $_POST['notes'] ) ? wp_unslash( $_POST['notes'] ) : '', true );
		$cached_notes = ZPREP_Match_Desk::browser_notes( $cached_notes );

		$crm     = new ZPREP_Crm();
		$lead_id = isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0;
		$ref     = is_scalar( $customer['estimate_number'] ?? '' ) ? (string) ( $customer['estimate_number'] ?? '' ) : '';
		$src     = isset( $_POST['source_job'] ) ? sanitize_text_field( wp_unslash( $_POST['source_job'] ) ) : $ref; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		self::enforce_job_scope( $lead_id, $src );
		$notes   = array();

		if ( is_array( $cached_notes ) && ! empty( $cached_notes ) ) {
			$notes = $cached_notes;
		} elseif ( $crm->is_ready() && $lead_id > 0 ) {
			$lead = $crm->get_lead_by_id( $lead_id );
			if ( $lead ) {
				$lead_id = $lead['id'];
				$notes   = $lead['notes'];
			}
		} elseif ( $crm->is_ready() ) {
			$lead = $crm->find_lead_for_customer( $customer );
			if ( $lead && ZPREP_Job_Desk::lead_fits( $lead, $customer ) ) { // a search finds whatever holds the number: another customer's sizes are never this job's
				$lead_id = $lead['id'];
				$notes   = $lead['notes'];
			}
		}

		$block = $notes ? $crm->pick_measurement_block( $notes ) : '';
		// The lead may have been found by a name or an e-mail, so a test is asked about here too, as the queue asks about its
		// card: by the lead, and by the number its note names. Anyone but the two is answered as for a lead with no notes.
		$number = self::extract_job_meta_from_note( $block )['estimate_number'] ?? $ref;
		if ( ! ZPREP_Test_Jobs::open_to( (int) get_current_user_id(), (int) $lead_id, (string) $number ) ) {
			wp_send_json_error( array( 'message' => __( 'No measurement notes found.', 'zorderz' ) ) );
		}
		// Sizes typed for this job here stand until its lead has measurements of its own.
		$typed = ZPREP_Job_Sizes::for_job( (int) $lead_id, ZPREP_Test_Jobs::book( (int) $lead_id, $src ) );
		if ( $typed && ! ZPREP_Notes::reads_as_block( $block ) ) {
			wp_send_json_success( ZPREP_Job_Desk::typed_reply( $typed, (int) $lead_id, $src, $customer ) );
		}
		if ( '' === $block ) {
			$why = $lead_id > 0 ? __( 'Lead found but no measurement notes posted yet.', 'zorderz' ) : __( 'No measurement notes found.', 'zorderz' );
			wp_send_json_error( array( 'message' => $why, 'lead_id' => (int) $lead_id, 'can_type' => ZPREP_Job_Desk::may_type( (int) $lead_id, $src ) ) );
		}
		// Notes without a measurement block may still say the sizes, in somebody's own words. When nobody can read them, they are typed.
		$typing = ZPREP_Notes::reads_as_block( $block ) ? array() : array( 'lead_id' => (int) $lead_id, 'can_type' => ZPREP_Job_Desk::may_type( (int) $lead_id, $src ) );

		$parse_input = $crm->build_parse_input( $notes, $block );
		$check       = ZPREP_Match_Desk::open( $notes, $lead_id, $customer ); // ends the request at a job that is with the office

		$parser = new ZPREP_Parser();
		if ( ! $parser->is_ready() ) {
			wp_send_json_error( array( 'message' => __( 'The Ai service is not configured.', 'zorderz' ) ) + $typing );
		}
		$parsed = ZPREP_AI::read_notes( $parser, $parse_input, (int) $lead_id, ZPREP_AI::deadline() );
		if ( ! is_array( $parsed ) ) {
			wp_send_json_error( array( 'message' => ZPREP_AI::failure_message( __( 'the notes', 'zorderz' ) ) ) + $typing );
		}
		$parsed = ZPREP_Match_Desk::read( $check, $parsed );
		if ( isset( $parsed['measurements'] ) && is_array( $parsed['measurements'] ) ) {
			$parsed['measurements'] = ZPREP_Grades::mark( $parsed['measurements'] );
		}

		wp_send_json_success( ZPREP_Match_Desk::reply( $check,
			array(
				'lead_id'             => $lead_id,
				'raw_note'            => $block,
				'parse_input'         => $parse_input,
				'applied_adjustments' => ( $parse_input !== $block ),
				'note_count'          => count( $notes ),
				'parsed'              => $parsed,
				'ai'                  => ZPREP_AI::for_page(),
				'cut_color'           => ZPREP_Job_Desk::color_for( (int) $lead_id, $src, $customer, ZPREP_Job_Desk::posted_card() ),
				'bring'               => ZPREP_Bring::for_notes( $notes ),
				'can_type'            => empty( $parsed['measurements'] ) && ZPREP_Job_Desk::may_type( (int) $lead_id, $src ),
			) + ( $typed ? array( 'typed_unused' => ZPREP_Job_Sizes::for_page( $typed ) ) : array() )
		) );
	}

	/* ================================================================
	 * 3. COMPUTE CUTS
	 * ================================================================ */
	public static function ajax_compute_cuts(): void {
		self::guard();
		$measurements = json_decode( isset( $_POST['measurements'] ) ? wp_unslash( $_POST['measurements'] ) : '', true );
		if ( ! is_array( $measurements ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid measurements.', 'zorderz' ) ) );
		}
		$use_leftovers = ! empty( $_POST['use_leftovers'] ) && '0' !== $_POST['use_leftovers'];
		$source_job    = isset( $_POST['source_job'] ) ? sanitize_text_field( wp_unslash( $_POST['source_job'] ) ) : '';
		$workspace     = isset( $_POST['workspace'] ) ? sanitize_text_field( wp_unslash( $_POST['workspace'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in self::guard()
		$force_roll    = isset( $_POST['force_roll'] ) ? (int) $_POST['force_roll'] : 0;
		$debug         = ! empty( $_POST['debug'] ) && '0' !== $_POST['debug'];

		$lead_id = isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0;
		self::enforce_job_scope( $lead_id, $source_job );
		// A test is planned without the shop's leftover stock; its offcuts are not logged, nor is it counted or remembered.
		$test = self::is_test( $lead_id, $source_job );
		$book = ZPREP_Test_Jobs::book( $lead_id, $source_job ); // what its own records go by
		if ( $test ) {
			$use_leftovers = false;
		}

		// An internal order is planned from its own saved rows and stock, whatever the request carries: the plan on
		// the screen is then always the order that was saved (and that the year-end page counts).
		$io_row      = self::internal_row_for_job( $source_job );
		$stock_sheet = null;
		if ( $io_row ) {
			$io_opt        = ZPREP_Remakes::plan_options( $io_row );
			$measurements  = ZPREP_Remakes::measurements( $io_row, ZPREP_Settings::default_color() );
			$stock_sheet   = $io_opt['stock_sheet'];
			$workspace     = (string) $io_opt['workspace'];
			$force_roll    = (int) $io_opt['force_roll'];
			$use_leftovers = false;
		}

		// The job's field-measured sections join the plan from the server's own record (never from the browser), so a
		// run measured on one phone is cut from on another. (A section is pulled from a roll: an internal order,
		// which holds cut pieces only, has none.)
		$measurements = array_values( array_filter( $measurements, static function ( $m ) {
			return ! is_array( $m ) || 'section' !== strtolower( (string) ( $m['measure'] ?? '' ) );
		} ) );
		if ( class_exists( 'ZPREP_Sections' ) && ! $io_row && ( $lead_id > 0 || '' !== $source_job ) ) {
			foreach ( ZPREP_Sections::for_job( $lead_id, $book ) as $sec ) {
				foreach ( ZPREP_Sections::to_measurements( $sec ) as $m ) {
					$measurements[] = $m;
				}
			}
		}

		// With no roll listed there is nothing to plan on: that is said, and the job's records stay as they are.
		if ( null === $stock_sheet && ! ZPREP_Settings::rolls() ) {
			wp_send_json_error( array( 'message' => ZPREP_Settings::no_roll_message() ) );
		}

		// One colour, and where the material has grades one grade, for the whole job: picked on the page, or what its paper says
		// (ZPREP_Job_Desk::color_for()). It is asked of every row, the measured sections too; a roll there is none of is
		// refused, never quietly replaced by another. An internal order has its own.
		$cut_color = $io_row ? '' : strtolower( isset( $_POST['force_color'] ) ? sanitize_text_field( wp_unslash( $_POST['force_color'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$color_by  = isset( $_POST['force_color_from'] ) ? sanitize_key( wp_unslash( $_POST['force_color_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$cut_grade = $io_row ? '' : strtolower( isset( $_POST['force_grade'] ) ? sanitize_text_field( wp_unslash( $_POST['force_grade'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$cut_from  = ZPREP_Grades::cut_in( $measurements, $cut_color, $cut_grade, ZPREP_Remakes::id_from_job_key( $source_job ) <= 0 );
		if ( '' !== $cut_from['missing'] ) {
			wp_send_json_error( array( 'message' => $cut_from['missing'] ) );
		}
		$measurements = $cut_from['rows'];

		$engine = new ZPREP_Engine();
		$plan   = $engine->compute_plan(
			$measurements,
			array(
				'use_leftovers' => $use_leftovers,
				'source_job'    => $source_job,
				'workspace'     => ZPREP_Engine::TABLE_LARGE === $workspace ? ZPREP_Engine::TABLE_LARGE : ZPREP_Engine::TABLE_SMALL,
				'force_roll'    => $force_roll,
				'debug'         => $debug,
				'stock_sheet'   => $stock_sheet,
			)
		);

		// A sheet's offcut is not a roll strip: it stays out of the leftover library.
		if ( '' !== $source_job && null === $stock_sheet && ! $test ) {
			ZPREP_Leftovers::auto_log_from_plan( $plan, $source_job, get_current_user_id() );
		}
		// The job's cut-state rows follow its latest plan (totals; cut counts are kept).
		if ( class_exists( 'ZPREP_Cut_State' ) && ( $lead_id > 0 || '' !== $source_job ) ) {
			$plan['cut_state'] = ZPREP_Cut_State::sync_from_plan( $lead_id, $book, $plan )['state'];
		}
		if ( ! $test ) {
			zprep_usage( 'cut_plan_computed', $lead_id, array( 'once' => 'day' ) );
		}
		// Remember this job's plan for its queue card (keyed per job, never by name alone).
		$customer = isset( $_POST['customer_name'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		// (Not for an internal order: it is not a customer, and its name must never stand in for one here.)
		if ( class_exists( 'ZPREP_Plan_Preview' ) && '' !== $customer && ! $io_row && ! $test ) {
			ZPREP_Plan_Preview::remember(
				$customer,
				isset( $_POST['customer_id'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_id'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
				$plan,
				isset( $_POST['card_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['card_ref'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
				$source_job,
				$lead_id,
				ZPREP_Colors::PAPER === $color_by ? '' : $cut_color, // picked by hand, now or before: it holds for this job. The paper is read again each time
				$cut_grade
			);
		}
		wp_send_json_success( $plan );
	}

	/* ================================================================
	 * 4. SYNC TO CRM
	 * ================================================================ */
	public static function ajax_sync_crm(): void {
		self::guard();
		$lead_id = isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0;
		$body    = isset( $_POST['body'] ) ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '';
		$job     = isset( $_POST['source_job'] ) ? sanitize_text_field( wp_unslash( $_POST['source_job'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$card    = ZPREP_Job_Desk::posted_card(); // the card of the list it was opened from: that one leaves the list too
		$uid     = (int) get_current_user_id();
		self::enforce_job_scope( $lead_id, $job );
		// A job that came from billing or from Jobs may have no lead: then its cut is recorded here, and there is no note to post.
		$here = $lead_id <= 0 && ZPREP_Remakes::id_from_job_key( $job ) <= 0 && '' !== ZPREP_Cut_State::default_job_key( 0, $job );
		if ( '' === $body || ( $lead_id <= 0 && ! $here ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing lead or note body.', 'zorderz' ) ) );
		}
		if ( ZPREP_Test_Jobs::of_job( $lead_id, $job ) > 0 ) { // before anything is recorded or written
			wp_send_json_error( array( 'message' => ZPREP_Test_Jobs::not_to_crm() ), 403 );
		}
		$crm = new ZPREP_Crm();
		if ( ! $here && ! $crm->is_ready() ) {
			wp_send_json_error( array( 'message' => __( 'The CRM is not configured.', 'zorderz' ) ) );
		}
		// "Finished" means the shop's bench work is done: every bench item of the job is
		// marked cut. Field runs keep their own state (they are cut on site).
		self::mark_bench_complete( $lead_id, $job );
		$res = $here
			? array( 'note_ok' => true, 'advance_ok' => false, 'new_stage' => '', 'advance_status' => 'no_lead', 'errors' => array() )
			: $crm->sync_completion( $lead_id, $body );

		if ( $res['note_ok'] && ! empty( $_POST['reserved_leftover_ids'] ) ) {
			$ids_raw = wp_unslash( $_POST['reserved_leftover_ids'] );
			$ids     = is_array( $ids_raw ) ? $ids_raw : json_decode( $ids_raw, true );
			if ( is_array( $ids ) ) {
				foreach ( $ids as $lid ) {
					ZPREP_Leftovers::commit_reservation( (int) $lid, $job );
				}
			}
		}
		// The bench work is done whether or not the CRM took the note, so the other apps are told either way.
		ZPREP_Job_Desk::finished( $lead_id, $job, $card, $uid );

		if ( ! $res['note_ok'] ) {
			$why = trim( (string) ( $res['errors'][0] ?? '' ) );
			wp_send_json_error( array( 'message' => __( 'The pieces are marked as cut, but nothing was posted to the CRM.', 'zorderz' ) . ( '' !== $why ? ' ' . $why : '' ), 'cut' => true ) );
		}
		zprep_usage( 'cut_completed', $lead_id );
		wp_send_json_success(
			array(
				'message'        => $here ? __( 'Recorded as cut.', 'zorderz' ) : __( 'Synced to the CRM.', 'zorderz' ),
				'here'           => $here,
				'note_ok'        => $res['note_ok'],
				'advance_ok'     => $res['advance_ok'],
				'new_stage'      => $res['new_stage'],
				'advance_status' => $res['advance_status'],
				'errors'         => $res['errors'],
			)
		);
	}

	/* ================================================================
	 * 5. APPROVED TO CUT
	 * ================================================================ */
	public static function ajax_approved_to_cut(): void {
		self::guard();
		$me    = (int) get_current_user_id();
		$pv    = ZPREP_Privacy_View::on(); // an account in Privacy View sets off no billing work
		$fresh = ! $pv && ! empty( $_POST['fresh'] ) && self::may_ask_billing_again( $me ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above; the value is only looked at for being there.
		$q     = self::build_queue( $me, ! $pv, false, ! empty( $_POST['all'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		wp_send_json_success(
			array(
				'configured' => $q['configured'],
				'stage'      => $q['stage'],
				'jobs'       => $q['jobs'],
				'mode'       => self::queue_mode( $me ),
				'is_admin'   => current_user_can( 'manage_options' ),
				'trace'      => $q['trace'],
				'fresh'      => $fresh,
			) + array_intersect_key( $q, array( 'match' => 1, 'billing_health' => 1, 'shown' => 1, 'total' => 1, 'more' => 1, 'cleared' => 1, 'billing_age_s' => 1 ) ) // the job check, for a manager; did billing answer; what the list leaves out
		);
	}

	/** May this press ask the billing system again? Once in twenty seconds for a person, and in fifteen for everybody together. */
	private static function may_ask_billing_again( int $uid ): bool {
		if ( false !== get_transient( 'zprep_fresh_' . $uid ) || false !== get_transient( 'zprep_fresh_any' ) ) {
			return false; // what was read a moment ago is what there is
		}
		set_transient( 'zprep_fresh_' . $uid, 1, 20 );
		set_transient( 'zprep_fresh_any', 1, 15 );
		delete_transient( 'zprep_billing_sync_ran' ); // and approved work is looked for again at once
		ZPREP_Billing::ask_again();
		return true;
	}

	/**
	 * The Approved-to-Cut queue for one person: the CRM cut stage, the billing arms (an approved estimate whose lead is not
	 * there yet, recent invoices; each de-duplicated), the billing chain (paperwork date guess, done/paid, the colour it
	 * names), the per-job plan preview, the install date (jobs answer first) and, for a person who only holds job
	 * assignments, only their own jobs plus their remakes. What is cut leaves it, and so does what is paid and printed; the
	 * soonest install comes first (ZPREP_Queue). Read-only apart from the optional billing ground-truth sync, which runs only
	 * when $self_heal is true.
	 *
	 * @param bool $with_ts for the counts: every job, with the time of its date.
	 * @param bool $all     do not stop at the number of jobs the settings name.
	 * @return array{configured:bool,stage:string,jobs:array,trace:array}
	 */
	public static function build_queue( int $me, bool $self_heal, bool $with_ts = false, bool $all = false ): array {
		$crm  = new ZPREP_Crm();
		$mode = self::queue_mode( $me );
		$out  = array( 'configured' => true, 'stage' => ZPREP_Settings::cut_stage_name(), 'jobs' => array(), 'trace' => array() );
		if ( ! $crm->is_ready() ) {
			$out['configured'] = false;
			$out['trace']      = array( 'CRM not configured.' );
			return self::finish_queue( $out, $me, $mode );
		}
		if ( '' === ZPREP_Settings::cut_stage_name() ) {
			$out['trace'] = array( 'Cut stage not configured.' );
			return self::finish_queue( $out, $me, $mode );
		}

		$jobs = $crm->list_leads_by_stage( 100 );

		// Leads whose estimate is approved in billing come to the cut stage first, where the business switched that on.
		if ( $self_heal && ZPREP_Billing::sync_on() ) {
			if ( false === get_transient( 'zprep_billing_sync_ran' ) ) {
				set_transient( 'zprep_billing_sync_ran', 1, MINUTE_IN_SECONDS );
				$synced = ZPREP_Billing::run_approved_sync( 'widget-open' );
				if ( ! empty( $synced['moved'] ) ) {
					$jobs = $crm->list_leads_by_stage( 100 );
				}
			}
		}
		$more = $crm->may_be_more();

		// Recent invoices are listed too, so that a job whose lead was never moved is not missed, and
		// never as a second card for a job already shown (classify_invoice_card()). An invoice is the
		// same job as a CRM card of the same customer, and as another invoice only when both came from
		// one estimate: two invoices of one customer stay two cards. Without billing there are none.
		$fbc       = new ZPREP_Billing();
		$seen_cust = array();
		$shown     = array(); // [ name, cid ] pairs for the fuzzy fallback
		$seen_est  = array(); // billing estimate ids that have a card of their own (invoice-vs-invoice de-dup)
		foreach ( $jobs as $j ) {
			$cid0 = (string) ( $j['customer_id'] ?? '' );
			if ( '' !== $cid0 ) { $seen_cust[ 'c:' . $cid0 ] = true; }
			$nm0 = self::norm_name( (string) ( $j['customer'] ?? '' ) );
			if ( '' !== $nm0 ) { $seen_cust[ 'n:' . $nm0 ] = true; }
			$shown[] = array( (string) ( $j['customer'] ?? '' ), $cid0 );
		}

		// An estimate approved in billing whose lead the sync could not bring (none was found, or the CRM did not take the
		// move) gets a card too, where the business has that sync on: the approval is what counts, not the CRM's stage.
		$approved = $fbc->is_ready() ? $fbc->list_approved_queue_estimates( ZPREP_Match_Desk::lookback_days() ) : null;
		if ( null !== $approved && ZPREP_Billing::sync_on() ) {
			$noted = get_option( 'zprep_billing_promotions', array() );
			foreach ( ZPREP_Queue::approved_cards( $approved, $jobs, is_array( $noted ) ? $noted : array() ) as $card ) {
				if ( '' !== $card['billing_estimateid'] ) { $seen_est[ $card['billing_estimateid'] ] = true; }
				$jobs[] = $card;
			}
		}

		$possible_days = (int) apply_filters( 'zprep_atc_possible_days', 30 );
		$invoices      = $fbc->list_recent_queue_invoices();
		foreach ( $invoices as $inv ) {
			$inum = (string) ( $inv['invoice_number'] ?? '' );
			$cid  = (string) ( $inv['customer_id'] ?? '' );
			$name = (string) ( $inv['customer_name'] ?? '' );
			$nm   = self::norm_name( $name );
			$eid  = (string) ( $inv['estimateid'] ?? '' );
			if ( ! empty( $inv['installed'] ) ) { continue; } // done (receipted) — drop
			$rel = self::classify_invoice_card( $name, $cid, $nm, $eid, $seen_cust, $shown, $seen_est );
			if ( 'other_source' === $rel || 'dup_invoice' === $rel ) { continue; } // deduped
			$possible = empty( $inv['scheduled'] );
			if ( $possible && $possible_days > 0 ) {
				$age = self::invoice_age_days( (string) ( $inv['created_at'] ?? '' ) );
				if ( $age !== null && $age > $possible_days ) { continue; } // stale possible — drop
			}
			if ( '' !== $eid ) { $seen_est[ $eid ] = true; }
			$jobs[] = array(
				'lead_id'            => 0,
				'customer'           => $name,
				'customer_id'        => $cid,
				'description'        => 'Invoice #' . $inum . ' · ' . $name,
				'estimate_number'    => $inum, // tap/lookup key — an invoice # resolves too
				'city'               => '',
				'date'               => '',
				'billing_only'         => true,
				'billing_possible'        => $possible,
				'install_fallback'   => null,
				'billing_source'     => 'invoice',
				'billing_estimateid' => $eid,
				'billing_note'            => $possible ? __( 'Possible, not yet approved', 'zorderz' ) : __( 'Invoiced · not yet cut', 'zorderz' ),
			);
		}

		// BILLING CHAIN — the newest billing document of each card gives its paperwork date
		// guess and its done/paid state. Display and retirement only; the jobs app's date
		// still wins (ZPREP_Install_Date::precedence()).
		if ( null !== $approved ) {
			$chain = ZPREP_Billing_Chain::apply( $jobs, $approved, $invoices );
			$jobs  = ZPREP_Queue::with_estimate_behind( $chain['jobs'], $approved );
			$out['trace'] = array_merge( $out['trace'], $chain['trace'] );
		}

		// A job Jobs names a test is the two's who may see it; for them it is marked. Asked before any date is looked up.
		$tests_out = 0;
		$jobs      = ZPREP_Test_Jobs::cards( $jobs, $approved, $me, $tests_out );

		// What is cut leaves the list, whichever road its card came by.
		$to_cut = ZPREP_Queue::without_cut( $jobs, $me );
		$jobs   = $to_cut['jobs'];

		// PLAN PREVIEW — each card's own last plan (pieces · area), matched per job; a customer
		// with two jobs on the queue never shows one job's plan on the other's card.
		if ( class_exists( 'ZPREP_Plan_Preview' ) ) {
			$jobs = ZPREP_Plan_Preview::annotate_jobs( $jobs );
		}

		// The install date on each card, asked once for the whole list: it orders the list, and says whether a paid job is done.
		// Without the Jobs app there is no install line, and the list keeps the order it came in.
		$jobs = ZPREP_Install_Date::annotate_jobs( $jobs, $me, true );
		if ( ZPREP_Queue::scheduled_only() && ZPREP_Install_Date::available() ) {
			$jobs = ZPREP_Queue::with_a_day( $jobs );
		}
		$paid        = ZPREP_Queue::without_paid( $jobs, $to_cut['planned_lead'], $to_cut['planned_est'] );
		$out['jobs'] = ZPREP_Queue::soonest_first( $paid['jobs'] );
		// Said to whoever the whole list is for: not to somebody working only their own jobs, nor to somebody who is told nothing
		// of the jobs that wait for the office.
		if ( $paid['cleared'] && in_array( $mode, array( 'manager', 'team' ), true ) && ! ZPREP_Match_Desk::strict( $me ) && ! ZPREP_Privacy_View::on( $me ) ) {
			$out['cleared'] = $paid['cleared'];
		}
		$out['trace'] = $tests_out > 0 ? array() : array_merge( $out['trace'], $crm->get_last_trace() ); // its counts would tell of a job left out
		// THE JOB CHECK: each card held against its invoice or estimate. Off until an administrator switches it on.
		$out = ZPREP_Match_Desk::queue_step( $out, $approved, $invoices, $me, $mode, $crm );
		if ( $fbc->is_ready() && ! ZPREP_Billing::lists_answered() && ! ZPREP_Privacy_View::on( $me ) ) {
			$out['billing_health'] = 'degraded'; // the page says that the list may be missing a job
		}
		if ( ZPREP_Billing::read_at() > 0 && ! ZPREP_Privacy_View::on( $me ) ) {
			$out['billing_age_s'] = max( 0, time() - ZPREP_Billing::read_at() );
		}
		if ( $more ) {
			$out['more'] = true; // the CRM had more leads than one read holds
		}
		$out = self::finish_queue( $out, $me, $mode, $with_ts || $all ? 0 : ZPREP_Queue::most() );
		if ( ! $with_ts ) {
			$out['jobs'] = ZPREP_Queue::to_send( $out['jobs'] );
		}
		return $out;
	}

	/**
	 * Narrow the queue to what this person may see. A person who only holds job assignments
	 * sees only the jobs assigned to them; a job assigned to someone else is hidden from other
	 * non-managers. The shop's own jobs are added (shop_jobs_for()): open internal orders and a
	 * person's assigned remakes above the customer jobs, marked `pinned` so the screen always
	 * shows them; a manager's remake cards after. Of the customers' jobs the first $most stay (0:
	 * all), and the answer then says how many there are (`shown`, `total`), counted after everything
	 * this person may not see was left out.
	 */
	private static function finish_queue( array $out, int $me, string $mode, int $most = 0 ): array {
		$jobs = $out['jobs'];
		if ( class_exists( 'ZPREP_Assignments' ) ) {
			$jobs = ZPREP_Assignments::filter_cards( $jobs, $me, $mode );
		}
		$first = ZPREP_Queue::first( $jobs, $most );
		if ( count( $first['jobs'] ) < $first['total'] ) {
			$out['shown'] = count( $first['jobs'] );
			$out['total'] = $first['total'];
		}
		$jobs = $first['jobs'];
		$shop = self::shop_jobs_for( $me, $mode );
		$top  = array();
		foreach ( $shop['top'] as $card ) {
			$card['pinned'] = true;
			$top[]          = $card;
		}
		$out['jobs'] = array_values( array_merge( $top, $jobs, $shop['tail'] ) );
		if ( ! $out['configured'] && ! empty( $out['jobs'] ) ) {
			$out['configured'] = true; // the shop's own jobs do not come from the CRM: they show without one
		}
		return $out;
	}

	/**
	 * How this person uses the queue: 'manager' (owner/admin level: sees everything, assigns
	 * and manages remakes), 'team' (has Prep access: sees every job not assigned to someone
	 * else), 'assignee' (has no Prep access of their own, only job assignments: sees only their
	 * jobs), or 'none'.
	 */
	public static function queue_mode( int $uid ): string {
		if ( $uid <= 0 ) {
			return 'none';
		}
		if ( self::is_manager( $uid ) ) {
			return 'manager';
		}
		if ( self::base_access( $uid ) ) {
			return 'team';
		}
		if ( class_exists( 'ZPREP_Assignments' ) && ZPREP_Assignments::has_live_grant( $uid ) ) {
			return 'assignee';
		}
		return 'none';
	}

	/** Owner/admin level: may assign jobs and manage remakes. */
	public static function is_manager( int $uid ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		if ( user_can( $uid, 'manage_options' ) ) {
			return true;
		}
		$u = get_userdata( $uid );
		if ( $u && class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_admin_role' ) ) {
			foreach ( (array) $u->roles as $r ) {
				if ( ZDZ_User_Roles::is_admin_role( (string) $r ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/* ================================================================
	 * 5b. CUT STATE
	 * ================================================================ */

	private static function job_args(): array {
		return array(
			isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- private helper, called only after self::guard() checked the nonce.
			isset( $_POST['source_job'] ) ? sanitize_text_field( wp_unslash( $_POST['source_job'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- private helper, called only after self::guard() checked the nonce.
		);
	}

	/**
	 * The job a request is about, refused here when it is not this person's: its CRM lead, the number its own records go by
	 * (ZPREP_Test_Jobs::book()), and whether it is a test, which is counted in no usage.
	 *
	 * @return array{0:int,1:string,2:bool}
	 */
	private static function own_job(): array {
		list( $lead_id, $source_job ) = self::job_args();
		self::enforce_job_scope( $lead_id, $source_job );
		return array( $lead_id, ZPREP_Test_Jobs::book( $lead_id, $source_job ), self::is_test( $lead_id, $source_job ) );
	}

	/** Is this job a test: an account's own test order, or a customer's job that Jobs marks as one? */
	private static function is_test( int $lead_id, string $source_job ): bool {
		return ZPREP_Privacy_View::is_test_job( $source_job ) || ZPREP_Test_Jobs::of_job( $lead_id, $source_job ) > 0;
	}

	/** Mark every bench item of a job cut (the shop finished its part). */
	private static function mark_bench_complete( int $lead_id, string $source_job ): void {
		if ( ! class_exists( 'ZPREP_Cut_State' ) ) {
			return;
		}
		$bench = array();
		foreach ( ZPREP_Cut_State::rows_for_job( ZPREP_Cut_State::resolve_job_key( $lead_id, $source_job ) ) as $row ) {
			if ( ZPREP_Cut_State::CLASS_BENCH !== (string) $row['work_class'] ) {
				continue;
			}
			$bench[] = array(
				'work_class' => ZPREP_Cut_State::CLASS_BENCH,
				'item_key'   => (string) $row['item_key'],
				'item_label' => (string) $row['item_label'],
				'qty_total'  => (int) $row['qty_total'],
				'qty_cut'    => (int) $row['qty_total'],
			);
		}
		if ( $bench ) {
			ZPREP_Cut_State::mark_cut( $lead_id, $source_job, $bench, (int) get_current_user_id(), ZPREP_Cut_State::WHERE_SHOP );
		}
	}

	/* ================================================================
	 * 5b2. SECTIONS (field measurements of a long run)
	 * ================================================================ */

	public static function ajax_section_save(): void {
		self::guard();
		list( $lead_id, $source_job, $test ) = self::own_job();
		$t   = static function ( string $k ): string {
			return isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this reader runs after self::guard() above checked the nonce.
		};
		if ( 'photo' === $t( 'source' ) && '1' !== $t( 'photo_checked' ) ) { // numbers read from a photo are cut from only once a person has compared them
			wp_send_json_error( array( 'message' => __( 'These panels were read from a photo. Check each one against the photo, tick that you did, then save.', 'zorderz' ) ) );
		}
		$res = ZPREP_Sections::save(
			array(
				'id'            => isset( $_POST['id'] ) ? (int) $_POST['id'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
				'lead_id'       => $lead_id,
				'source_job'    => $source_job,
				'name'          => $t( 'name' ),
				'kind'          => $t( 'kind' ),
				'color'         => $t( 'color' ),
				'run_length_in' => $t( 'run_length_in' ),
				'run_height_in' => $t( 'run_height_in' ),
				'panels'        => isset( $_POST['panels'] ) ? json_decode( (string) wp_unslash( $_POST['panels'] ), true ) : array(), // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in self::guard() above; the decoded panel list is validated and cast in ZPREP_Sections::clean_panels().
				'notes'         => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
			),
			(int) get_current_user_id()
		);
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $res['message'] ?? __( 'The section could not be saved.', 'zorderz' ) ) ) );
		}
		if ( ! $test ) {
			zprep_usage( 'section_saved', $lead_id );
		}
		wp_send_json_success( $res );
	}

	public static function ajax_section_list(): void {
		self::guard();
		list( $lead_id, $source_job ) = self::own_job();
		wp_send_json_success( array( 'sections' => ZPREP_Sections::for_job( $lead_id, $source_job ), 'grace_in' => ZPREP_Sections::grace_in(), 'height_grace_in' => ZPREP_Sections::height_grace_in() ) );
	}

	public static function ajax_section_delete(): void {
		self::guard();
		list( $lead_id, $source_job ) = self::own_job();
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Missing section.', 'zorderz' ) ) );
		}
		wp_send_json_success( array( 'deleted' => ZPREP_Sections::delete( $id, $lead_id, $source_job ) ) );
	}

	/* ================================================================
	 * 5c. REMAKES + ASSIGNMENTS (managers)
	 * ================================================================ */

	public static function read_remake_args(): array {
		$rows = json_decode( isset( $_POST['pieces'] ) ? (string) wp_unslash( $_POST['pieces'] ) : '[]', true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read only after the caller's guard (self::manager_guard(), or ZPREP_Shop_Desk's); the decoded pieces are validated and cast in ZPREP_Remakes::normalize_pieces().
		$t    = static function ( string $k ): string {
			return isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only after the caller's guard checked the nonce.
		};
		return array(
			'parent_job_key' => $t( 'parent_job_key' ),
			'parent_label'   => $t( 'parent_label' ),
			'customer_label' => $t( 'customer_label' ),
			'reason_code'    => sanitize_key( $t( 'reason_code' ) ),
			'reason_text'    => $t( 'reason_text' ),
			'standard_note'  => isset( $_POST['standard_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['standard_note'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only after the caller's guard checked the nonce.
			'color'          => $t( 'color' ),
			'force_roll'     => isset( $_POST['force_roll'] ) ? (int) $_POST['force_roll'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only after the caller's guard checked the nonce.
			'install_date'   => $t( 'install_date' ),
			'pieces'         => is_array( $rows ) ? $rows : array(),
			// An internal order's own fields; ZPREP_Remakes::create() checks every one.
			'kind'           => 'internal' === $t( 'kind' ) ? 'internal' : 'remake',
			'purpose_code'   => sanitize_key( $t( 'purpose_code' ) ),
			'for_whom'       => $t( 'for_whom' ),
			'sheet_w'        => $t( 'sheet_w' ),
			'sheet_l'        => $t( 'sheet_l' ),
			'stock'          => 'sheet' === $t( 'stock' ) ? 'sheet' : '',
			// Read from a photo, and each row compared with it by the person saving.
			'source'         => 'photo' === $t( 'source' ) ? 'photo' : '',
			'photo_checked'  => '1' === $t( 'photo_checked' ),
		);
	}

	public static function ajax_remake_create(): void {
		self::manager_guard();
		$row = ZPREP_Remakes::create( self::read_remake_args(), (int) get_current_user_id() );
		if ( is_wp_error( $row ) ) {
			wp_send_json_error( array( 'message' => $row->get_error_message() ) );
		}
		$assignee = isset( $_POST['assignee_id'] ) ? (int) $_POST['assignee_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and manager role checked in self::manager_guard() above.
		if ( $assignee > 0 ) {
			$a = ZPREP_Assignments::create( (int) get_current_user_id(), $assignee, ZPREP_Remakes::job_key( (int) $row['id'] ), (string) $row['customer_label'], ZPREP_Remakes::is_internal( $row ) ? 'internal' : 'remake' );
			if ( is_wp_error( $a ) ) {
				wp_send_json_success( array( 'remake' => ZPREP_Remakes::card( $row ), 'warning' => $a->get_error_message() ) );
			}
		}
		wp_send_json_success( array( 'remake' => ZPREP_Remakes::card( ZPREP_Remakes::get( (int) $row['id'] ) ?? $row ) ) );
	}

	/**
	 * Paste → rows: read a pasted cut list with the measurement reader (the same one the main
	 * flow uses). Unknowns stay blank for the manager to fill in.
	 */
	public static function ajax_remake_parse(): void {
		self::manager_guard();
		$text = isset( $_POST['text'] ) ? trim( (string) wp_unslash( $_POST['text'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in self::manager_guard() above; the pasted text only goes to the measurement reader and two digit-only patterns, and is not stored.
		if ( '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'Paste some text to read.', 'zorderz' ) ) );
		}
		$text   = mb_substr( $text, 0, 20000 );
		$parser = new ZPREP_Parser();
		if ( ! $parser->is_ready() ) {
			wp_send_json_error( array( 'message' => __( 'The Ai reader is not set up. Add the rows by hand below.', 'zorderz' ) ) );
		}
		$parsed = ZPREP_AI::read_cut_list( $parser, $text, ZPREP_AI::deadline( true ) );
		if ( null === $parsed ) {
			wp_send_json_error( array( 'message' => ZPREP_AI::failure_message( __( 'the cut list', 'zorderz' ), __( 'Try again, or add the pieces by hand below.', 'zorderz' ) ) ) );
		}
		$rows   = ( is_array( $parsed ) && isset( $parsed['measurements'] ) && is_array( $parsed['measurements'] ) ) ? array_values( $parsed['measurements'] ) : array();
		if ( empty( $rows ) ) {
			wp_send_json_error( array( 'message' => trim( __( 'No pieces were found in that text. Add them by hand below.', 'zorderz' ) . ' ' . (string) ( ZPREP_AI::for_page()['check'] ?? '' ) ) ) );
		}
		$colors = ZPREP_Settings::roll_colors();
		$out    = array();
		foreach ( $rows as $m ) {
			$c     = strtolower( (string) ( $m['color'] ?? '' ) );
			$out[] = array(
				'kind'   => (string) ( $m['kind'] ?? 'custom' ),
				'qty'    => max( 1, (int) ( $m['qty'] ?? 1 ) ),
				'width'  => ( isset( $m['width_in'] ) && is_numeric( $m['width_in'] ) ) ? (float) $m['width_in'] : '',
				'height' => ( isset( $m['height_in'] ) && is_numeric( $m['height_in'] ) ) ? (float) $m['height_in'] : '',
				'shape'  => (string) ( $m['shape'] ?? 'rectangle' ),
				'color'  => in_array( $c, $colors, true ) ? $c : '',
				'notes'  => (string) ( $m['notes'] ?? '' ),
			);
		}
		$parent = array( 'type' => '', 'num' => '' );
		if ( preg_match( '/\b(?:estimate|est)\s*#?\s*' . ZDZ_Doc_Number::TYPED . '/iu', $text, $mm ) ) {
			$parent = array( 'type' => 'est', 'num' => end( $mm ) );
		} elseif ( preg_match( '/\blead\s*#?\s*(\d{3,8})\b/i', $text, $mm ) ) {
			$parent = array( 'type' => 'lead', 'num' => $mm[1] );
		}
		$pieces = 0;
		foreach ( $out as $r ) {
			$pieces += (int) $r['qty'];
		}
		wp_send_json_success( array( 'pieces' => $out, 'count' => $pieces, 'parent' => $parent, 'ai' => ZPREP_AI::for_page() ) );
	}

	public static function ajax_remakes_list(): void {
		self::guard();
		$uid  = (int) get_current_user_id();
		$mode = self::queue_mode( $uid );
		if ( 'manager' === $mode ) {
			$cards = array_map( array( 'ZPREP_Remakes', 'card' ), array_filter( ZPREP_Remakes::list_open(), static function ( $row ) use ( $uid ) { return ZPREP_Privacy_View::sees( $row, $uid ); } ) );
		} elseif ( 'assignee' === $mode || 'team' === $mode ) {
			$cards = ZPREP_Remakes::cards_for( $uid, false );
		} else {
			$cards = array();
		}
		wp_send_json_success(
			array(
				'remakes'    => array_values( $cards ),
				'can_manage' => 'manager' === $mode,
				'mode'       => $mode,
				'reasons'    => ZPREP_Remakes::reasons(),
				'colors'     => ZPREP_Settings::roll_colors(),
				'widths'     => array_values( array_unique( array_map( static function ( $r ) { return (int) $r['width_in']; }, ZPREP_Settings::rolls() ) ) ),
			)
		);
	}

	/**
	 * Move a shop job on, or remove it: a manager's, for any job they may see; and an account in Privacy View may remove its
	 * own test order.
	 */
	public static function ajax_remake_set_status(): void {
		self::guard();
		$id     = isset( $_POST['remake_id'] ) ? (int) $_POST['remake_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$uid    = (int) get_current_user_id();
		$row    = $id > 0 ? ZPREP_Remakes::get( $id ) : null;
		$may    = ZPREP_Privacy_View::on( $uid ) ? 'void' === $status && ZPREP_Privacy_View::mine( $row, $uid ) : self::is_manager( $uid );
		if ( ! $may ) {
			wp_send_json_error( array( 'message' => __( 'Only a manager can do that.', 'zorderz' ) ), 403 );
		}
		if ( ! ZPREP_Privacy_View::sees( $row, $uid ) || ! ZPREP_Remakes::set_status( $id, $status ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not update the status.', 'zorderz' ) ) );
		}
		// A removed job is nobody's to cut: its assignment goes with it, so the person it was given to is not left
		// holding a job that no longer shows, and a notice that it is waiting is taken back.
		if ( 'void' === $status ) {
			ZPREP_Assignments::revoke_job( $uid, ZPREP_Remakes::job_key( $id ), true );
			ZPREP_Shop_Notice::clear( $id );
		}
		$row = ZPREP_Remakes::get( $id );
		wp_send_json_success( array( 'remake' => $row ? ZPREP_Remakes::card( $row ) : null ) );
	}

	/**
	 * "Mark as cut" for a remake or an internal order, and "Not cut yet" to take it back. A shop job has no CRM
	 * lead to send to, so this is how its cut is recorded: every bench piece of the job is marked cut in the cut
	 * ledger under the person who pressed, and the job's own status follows. Nothing is written to the CRM or to
	 * billing.
	 */
	public static function ajax_remake_mark_cut(): void {
		self::guard();
		$id   = isset( $_POST['remake_id'] ) ? (int) $_POST['remake_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$undo = ! empty( $_POST['undo'] ) && '0' !== $_POST['undo']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above; the value is only compared to a literal.
		$uid  = (int) get_current_user_id();
		$row  = $id > 0 ? ZPREP_Remakes::get( $id ) : null;
		// One answer for "not there" and "not yours".
		if ( ! $row || 'void' === (string) $row['status'] || ! self::can_work_remake( $uid, $id ) ) {
			wp_send_json_error( array( 'message' => __( 'That job was not found.', 'zorderz' ) ), 404 );
		}
		if ( ZPREP_Remakes::is_asked( $row ) ) { // taking it is what clears the notice about it
			wp_send_json_error( array( 'message' => __( 'This order is still waiting to be taken. Take it, or give it to someone, before you mark it cut.', 'zorderz' ) ), 409 );
		}
		$out = self::mark_remake_cut( $row, $uid, $undo );
		if ( $out['changed'] > 0 ) {
			if ( ! $undo && ! ZPREP_Remakes::is_test( $row ) ) {
				zprep_usage( 'cut_marked', 0 );
			}
			// The home tile counts open internal orders: have this person's count read again.
			if ( class_exists( 'ZPREP_Queue_Counts' ) ) {
				ZPREP_Queue_Counts::request_refresh( $uid );
			}
		}
		wp_send_json_success( $out );
	}

	/**
	 * The work of ajax_remake_mark_cut(), apart from the request. The job is planned here from its own row when its
	 * ledger is empty (nobody opened the plan first), and an internal order cut from sheets is planned so the count
	 * of sheets it takes can be kept. A plan that leaves a piece off its sheets is not a cut to record: nothing is
	 * written and `refused` says why. Only bench pieces are marked; a job with field pieces still to cut is not
	 * called cut.
	 *
	 * @return array{remake:array,cut_state:array,changed:int,complete:bool,nothing:bool,refused:string}
	 */
	public static function mark_remake_cut( array $row, int $actor, bool $undo = false ): array {
		$id       = (int) $row['id'];
		$job_key  = ZPREP_Remakes::job_key( $id );
		$internal = ZPREP_Remakes::is_internal( $row );

		// Every piece was cut before the order was entered: there is no plan to record against, so the order itself is.
		if ( ! $undo && ZPREP_Remakes::nothing_left( $row ) ) {
			ZPREP_Remakes::set_status( $id, 'cut' );
			return array(
				'remake'    => ZPREP_Remakes::card( ZPREP_Remakes::get( $id ) ?? $row ),
				'cut_state' => ZPREP_Cut_State::pick( ZPREP_Cut_State::rows_for_job( $job_key ) ),
				'changed'   => 0,
				'complete'  => true,
				'nothing'   => true,
				'refused'   => '',
			);
		}

		$plan = null;
		if ( empty( ZPREP_Cut_State::rows_for_job( $job_key ) ) || ( ! $undo && $internal && ZPREP_Remakes::stock_sheet( $row ) ) ) {
			$plan = ( new ZPREP_Engine() )->compute_plan( ZPREP_Remakes::measurements( $row, ZPREP_Settings::default_color() ), ZPREP_Remakes::plan_options( $row ) );
			if ( empty( ZPREP_Cut_State::rows_for_job( $job_key ) ) ) {
				ZPREP_Cut_State::sync_from_plan( 0, $job_key, $plan );
			}
		}

		if ( ! $undo && $plan && ! empty( $plan['dropped'] ) ) {
			$n = count( $plan['dropped'] );
			return array(
				'remake'    => ZPREP_Remakes::card( ZPREP_Remakes::get( $id ) ?? $row ),
				'cut_state' => ZPREP_Cut_State::pick( ZPREP_Cut_State::rows_for_job( $job_key ) ),
				'changed'   => 0,
				'complete'  => false,
				'nothing'   => false,
				/* translators: %d: pieces. */
				'refused'   => sprintf( _n( 'The cut plan leaves %d piece off its sheets, so this was not marked. Report it to an administrator.', 'The cut plan leaves %d pieces off its sheets, so this was not marked. Report it to an administrator.', $n, 'zorderz' ), $n ),
			);
		}

		$rows    = ZPREP_Cut_State::rows_for_job( $job_key );
		$nothing = false;
		if ( $undo ) {
			$keys = array();
			foreach ( $rows as $r ) {
				if ( (int) $r['qty_cut'] > 0 ) {
					$keys[] = (string) $r['item_key'];
				}
			}
			$res = ZPREP_Cut_State::reopen( 0, $job_key, $keys, $actor );
			ZPREP_Remakes::set_status( $id, 'open' );
			if ( $internal ) {
				ZPREP_Remakes::set_sheets_used( $id, 0 );
			}
		} else {
			$bench = array();
			foreach ( $rows as $r ) {
				if ( ZPREP_Cut_State::CLASS_BENCH !== (string) $r['work_class'] ) {
					continue;
				}
				$bench[] = array(
					'work_class' => ZPREP_Cut_State::CLASS_BENCH,
					'item_key'   => (string) $r['item_key'],
					'item_label' => (string) $r['item_label'],
					'qty_total'  => (int) $r['qty_total'],
					'qty_cut'    => (int) $r['qty_total'],
				);
			}
			$nothing = empty( $bench ); // no bench piece on the job's plan at all
			$res     = $nothing
				? array( 'changed' => 0, 'state' => ZPREP_Cut_State::pick( $rows ) )
				: ZPREP_Cut_State::mark_cut( 0, $job_key, $bench, $actor, ZPREP_Cut_State::WHERE_SHOP );
			if ( ZPREP_Cut_State::STATE_COMPLETE === (string) ( $res['state']['state'] ?? '' ) ) {
				ZPREP_Remakes::set_status( $id, 'cut' );
				if ( $plan && $internal ) {
					$sheets = 0;
					foreach ( (array) ( $plan['pages'] ?? array() ) as $pg ) {
						if ( ! empty( $pg['stock_sheet'] ) ) {
							++$sheets;
						}
					}
					ZPREP_Remakes::set_sheets_used( $id, $sheets );
				}
			}
		}
		$state = $res['state'] ?? ZPREP_Cut_State::pick( ZPREP_Cut_State::rows_for_job( $job_key ) );
		return array(
			'remake'    => ZPREP_Remakes::card( ZPREP_Remakes::get( $id ) ?? $row ),
			'cut_state' => $state,
			'changed'   => (int) ( $res['changed'] ?? 0 ),
			'complete'  => ZPREP_Cut_State::STATE_COMPLETE === (string) ( $state['state'] ?? '' ),
			'nothing'   => $nothing,
			'refused'   => '',
		);
	}

	/** Hours spent on an internal order, typed by anyone who may work it (can_work_remake()). */
	public static function ajax_internal_set_labor(): void {
		self::guard();
		$id  = isset( $_POST['remake_id'] ) ? (int) $_POST['remake_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$uid = (int) get_current_user_id();
		if ( $id <= 0 || ! self::can_work_remake( $uid, $id ) ) {
			wp_send_json_error( array( 'message' => __( 'That order was not found.', 'zorderz' ) ), 404 );
		}
		$hours = isset( $_POST['hours'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['hours'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$row   = ZPREP_Remakes::set_labor( $id, $hours, $uid );
		if ( is_wp_error( $row ) ) {
			// A remake, or an order that was removed, is "not found" here as well: one answer for all three.
			wp_send_json_error( array( 'message' => $row->get_error_message() ), 'zprep_internal_missing' === $row->get_error_code() ? 404 : null );
		}
		wp_send_json_success( array( 'remake' => ZPREP_Remakes::card( $row ) ) );
	}

	public static function ajax_assign(): void {
		self::manager_guard();
		$job_key = isset( $_POST['job_key'] ) ? sanitize_text_field( wp_unslash( $_POST['job_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and manager role checked in self::manager_guard() above.
		if ( ! preg_match( '/^(?:(est|inv):' . ZDZ_Doc_Number::PART . '|(lead|remake|project):[A-Za-z0-9._-]{1,60})$/uD', $job_key ) ) {
			wp_send_json_error( array( 'message' => __( 'No job to assign.', 'zorderz' ) ) );
		}
		$res = ZPREP_Assignments::create(
			(int) get_current_user_id(),
			isset( $_POST['assignee_id'] ) ? (int) $_POST['assignee_id'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and manager role checked in self::manager_guard() above.
			$job_key,
			isset( $_POST['job_label'] ) ? sanitize_text_field( wp_unslash( $_POST['job_label'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and manager role checked in self::manager_guard() above.
			isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '' // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and manager role checked in self::manager_guard() above.
		);
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$out = array( 'assignee_id' => (int) $res['assignee_id'], 'assignee_name' => ZPREP_Assignments::display_name( (int) $res['assignee_id'] ) );
		$rid = ZPREP_Remakes::id_from_job_key( $job_key );
		if ( $rid > 0 && ( $row = ZPREP_Remakes::get( $rid ) ) ) {
			$out['remake'] = ZPREP_Remakes::card( $row );
		}
		wp_send_json_success( $out );
	}

	public static function ajax_unassign(): void {
		self::manager_guard();
		$job_key = isset( $_POST['job_key'] ) ? sanitize_text_field( wp_unslash( $_POST['job_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and manager role checked in self::manager_guard() above.
		if ( ! ZPREP_Assignments::may_hold( $job_key, (int) get_current_user_id() ) || ! ZPREP_Assignments::revoke_job( (int) get_current_user_id(), $job_key ) ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to unassign.', 'zorderz' ) ) );
		}
		$out = array( 'unassigned' => true );
		$rid = ZPREP_Remakes::id_from_job_key( $job_key );
		if ( $rid > 0 && ( $row = ZPREP_Remakes::get( $rid ) ) ) {
			$out['remake'] = ZPREP_Remakes::card( $row );
		}
		wp_send_json_success( $out );
	}

	/**
	 * People Prep work may be given to: never the shared device; able, when configured. For a manager, and for whoever shop
	 * orders go to, who picks the person each one is given to.
	 */
	public static function ajax_users_list(): void {
		self::guard();
		if ( ! ZPREP_Photo_Order::takes_orders( (int) get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'Only a manager can do that.', 'zorderz' ) ), 403 );
		}
		$labels = ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'get_role_labels' ) ) ? ZDZ_User_Roles::get_role_labels() : array();
		$out    = array();
		$admin  = (int) get_current_user_id() === ZPREP_Privacy_View::admin_id(); // the one who can give an account in Privacy View its test orders
		$everybody = (array) get_users( array( 'fields' => array( 'ID', 'display_name' ), 'number' => 500, 'orderby' => 'display_name' ) );
		if ( function_exists( 'zdz_people_ready' ) ) {
			zdz_people_ready( $everybody );
		}
		foreach ( $everybody as $u ) {
			$id = (int) $u->ID;
			$pv = ZPREP_Privacy_View::on( $id );
			if ( ZPREP_Assignments::is_shared_device( $id ) || ! ZPREP_Assignments::is_able( $id ) || ( $pv && ! $admin ) ) {
				continue;
			}
			$ud    = get_userdata( $id );
			$role  = $ud ? (string) ( $ud->roles[0] ?? '' ) : '';
			$out[] = array( 'id' => $id, 'name' => (string) $u->display_name, 'role_label' => $pv ? __( 'Privacy View: test orders only', 'zorderz' ) : (string) ( $labels[ $role ] ?? $role ) );
		}
		wp_send_json_success( array( 'users' => $out ) );
	}

	/* ================================================================
	 * 6. ONE-CLICK PROBLEM REPORT (non-admin)
	 * ================================================================ */
	public static function ajax_report_problem(): void {
		self::guard();
		$user    = wp_get_current_user();
		$context = isset( $_POST['context'] ) ? sanitize_text_field( wp_unslash( $_POST['context'] ) ) : 'Prep';
		$detail  = isset( $_POST['detail'] ) ? sanitize_textarea_field( wp_unslash( $_POST['detail'] ) ) : '';
		$lead    = isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0;

		$when = current_time( 'mysql' );
		$emailed = false;
		$admin_email = get_option( 'admin_email', '' );
		if ( $admin_email ) {
			$body    = "A Prep user reported a problem.\n\nWhen: {$when}\nUser: " . ( $user->display_name ?: 'unknown' ) . "\nContext: {$context}\n" . ( $lead ? "Lead: #{$lead}\n" : '' ) . "\nNote:\n{$detail}\n";
			$emailed = (bool) wp_mail( $admin_email, __( 'Zorderz Prep: problem report', 'zorderz' ), $body );
		}
		// The email holds the words; the log keeps them only where no email went, or the report would be lost.
		error_log( sprintf( '[Zorderz Prep] PROBLEM REPORT by user %d, lead %d, %s', (int) $user->ID, $lead, $emailed ? 'emailed to the administrator' : sprintf( 'not emailed. In "%s": "%s"', $context, $detail ) ) );
		wp_send_json_success( array( 'reported' => true, 'emailed' => $emailed, 'message' => $emailed ? __( 'Thanks, your report was sent to the admin.', 'zorderz' ) : __( 'The email to the administrator could not be sent. Your report is kept in the site\'s log: please tell them.', 'zorderz' ) ) );
	}

	/* ================================================================
	 * DIAGNOSTICS (admin)
	 * ================================================================ */
	public static function ajax_test_crm(): void {
		self::admin_guard();
		wp_send_json_success( array( 'result' => ( new ZPREP_Crm() )->test() ) );
	}

	public static function ajax_test_billing(): void {
		self::admin_guard();
		$fb = new ZPREP_Billing();
		wp_send_json_success( array( 'result' => array( 'ok' => $fb->is_ready(), 'message' => $fb->is_ready() ? __( 'Billing configured.', 'zorderz' ) : __( 'Billing not configured.', 'zorderz' ) ) ) );
	}

	public static function ajax_test_ai(): void {
		self::admin_guard();
		wp_send_json_success( array( 'result' => ZPREP_AI::test() ) );
	}

	/* ================================================================
	 * LEFTOVER INVENTORY
	 * ================================================================ */
	public static function ajax_leftovers_list(): void {
		self::guard();
		$filters = array(
			'material'   => isset( $_POST['material'] ) ? sanitize_text_field( wp_unslash( $_POST['material'] ) ) : '',
			'status'     => isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : '',
			'min_width'  => isset( $_POST['min_width'] ) ? (float) $_POST['min_width'] : 0,
			'min_length' => isset( $_POST['min_length'] ) ? (float) $_POST['min_length'] : 0,
		);
		$rows = ZPREP_Leftovers::list_rows( $filters );
		$out  = array_map(
			function ( $r ) {
				return array(
					'id'            => (int) $r['id'],
					'created_at'    => $r['created_at'],
					'source_job'    => $r['source_job'],
					'material'      => $r['material'],
					'roll_width_in' => (int) $r['roll_width_in'],
					'width_in'      => (float) $r['width_in'],
					'length_in'     => (float) $r['length_in'],
					'bin_location'  => $r['bin_location'] ?? '',
					'status'        => $r['status'],
					'used_in_job'   => $r['used_in_job'] ?? '',
				);
			},
			$rows
		);
		wp_send_json_success( array( 'rows' => $out, 'count' => count( $out ) ) );
	}

	public static function ajax_leftovers_update_bin(): void {
		self::admin_guard();
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$bin = isset( $_POST['bin'] ) ? sanitize_text_field( wp_unslash( $_POST['bin'] ) ) : '';
		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Missing id.', 'zorderz' ) ) );
		}
		if ( ! ZPREP_Leftovers::update_bin( $id, $bin ) ) {
			wp_send_json_error( array( 'message' => __( 'Update failed.', 'zorderz' ) ) );
		}
		wp_send_json_success( array( 'id' => $id, 'bin' => $bin ) );
	}

	public static function ajax_leftovers_discard(): void {
		self::admin_guard();
		$ids_raw = isset( $_POST['ids'] ) ? wp_unslash( $_POST['ids'] ) : '';
		$ids     = is_array( $ids_raw ) ? $ids_raw : json_decode( $ids_raw, true );
		if ( ! is_array( $ids ) || ! $ids ) {
			wp_send_json_error( array( 'message' => __( 'No ids.', 'zorderz' ) ) );
		}
		wp_send_json_success( array( 'discarded' => ZPREP_Leftovers::bulk_discard( $ids ) ) );
	}

	public static function ajax_leftovers_export_csv(): void {
		check_ajax_referer( ZPREP_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Admin only.', 'zorderz' ) ), 403 );
		}
		ZPREP_Leftovers::stream_csv( array() );
	}

	/* ================================================================
	 * INVOICE DE-DUP — pure deciders (no WP/network; unit-tested)
	 * ================================================================ */

	/** Normalise a customer name for de-duplication (lower, single-spaced). */
	public static function norm_name( string $n ): string {
		return strtolower( trim( (string) preg_replace( '/\s+/', ' ', $n ) ) );
	}

	/**
	 * A { surname, givens[] } signature for fuzzy same-customer matching. A billing
	 * invoice may bill "Alex Rivera" while the CRM lead / estimate reads "Alex / Sam
	 * Rivera" (a paired household). Split on the pair separators and keep the LAST
	 * token as the surname and the rest as given names, so the two still match.
	 */
	public static function customer_signature( string $name ): array {
		$n = strtolower( trim( (string) $name ) );
		$n = str_replace( array( '/', '&', '+', ',' ), ' ', $n );
		$n = (string) preg_replace( '/\b(?:and|und)\b/', ' ', $n );
		$toks = array_values( array_filter( preg_split( '/\s+/', $n ), static function ( $t ) { return $t !== ''; } ) );
		if ( ! $toks ) { return array( 'surname' => '', 'givens' => array() ); }
		$surname = (string) end( $toks );
		$givens  = array_values( array_unique( array_slice( $toks, 0, count( $toks ) - 1 ) ) );
		return array( 'surname' => $surname, 'givens' => $givens );
	}

	/**
	 * Do two names denote the same customer? An exact billing customer id wins
	 * outright; otherwise the names must share a surname AND either share a given name
	 * or one side is surname-only. This catches "Alex / Sam Rivera" == "Alex Rivera"
	 * WITHOUT merging "Jordan Rivera" into "Alex Rivera" — different given names on the
	 * same surname stay distinct.
	 *
	 * The surnames may also be SOUNDALIKE (one source spells it one way, another
	 * differently) — but a soundalike surname folds ONLY when a given name also agrees,
	 * so it never merges two different people who merely sound alike. A soundalike
	 * surname with surname-only on either side stays DISTINCT (no given to corroborate;
	 * never merge on sound alone). Without ZDZ_Name_Match only exact surnames count.
	 */
	public static function same_customer( string $name_a, string $cid_a, string $name_b, string $cid_b ): bool {
		if ( $cid_a !== '' && $cid_b !== '' ) { return $cid_a === $cid_b; }
		$a = self::customer_signature( $name_a );
		$b = self::customer_signature( $name_b );
		if ( $a['surname'] === '' || $b['surname'] === '' ) { return false; }
		$surname_same  = ( $a['surname'] === $b['surname'] );
		$surname_sound = ( ! $surname_same && class_exists( 'ZDZ_Name_Match' )
			&& \ZDZ_Name_Match::sounds_like( $a['surname'], $b['surname'] ) );
		if ( ! $surname_same && ! $surname_sound ) { return false; }
		if ( ! $a['givens'] || ! $b['givens'] ) {
			return $surname_same; // surname-only side: fold on EXACT surname only, never on sound
		}
		return (bool) array_intersect( $a['givens'], $b['givens'] );
	}

	/**
	 * How does an invoice-sourced card relate to what is already shown?
	 *
	 * The list of jobs to cut takes recent invoices AFTER the CRM's jobs. An invoice that bills a job ALREADY shown from one of
	 * those sources folds into it (dedupe). But two DISTINCT invoices for the SAME
	 * customer are two different jobs and must each surface — so an invoice dedupes
	 * ONLY against the OTHER-SOURCE cards (customer match), and against another INVOICE
	 * only when they share a billing estimate id. Pure + unit-testable.
	 *
	 *   'other_source' — same customer as a CRM/estimate card: dedupe
	 *   'dup_invoice'  — same estimate id as an invoice already shown this pass: dedupe
	 *   'new'          — a distinct job: show it
	 *
	 * @param array $seen_cust keys 'c:<id>' / 'n:<norm name>' seeded from NON-invoice cards only
	 * @param array $shown     [name,cid] pairs from those same non-invoice cards (fuzzy fallback)
	 * @param array $seen_est  estimate ids already shown by the invoice arm this pass
	 */
	public static function classify_invoice_card( string $name, string $cid, string $nm, string $estimate_id, array $seen_cust, array $shown, array $seen_est ): string {
		$dup = ( '' !== $cid && isset( $seen_cust[ 'c:' . $cid ] ) ) || ( '' !== $nm && isset( $seen_cust[ 'n:' . $nm ] ) );
		if ( ! $dup ) {
			foreach ( $shown as $sc ) {
				if ( self::same_customer( $name, $cid, (string) ( $sc[0] ?? '' ), (string) ( $sc[1] ?? '' ) ) ) { $dup = true; break; }
			}
		}
		if ( $dup ) { return 'other_source'; }
		if ( '' !== $estimate_id && isset( $seen_est[ $estimate_id ] ) ) { return 'dup_invoice'; }
		return 'new';
	}

	/** Age of a billing document in whole days, or null when unparseable. */
	private static function invoice_age_days( string $date ): ?int {
		$date = trim( $date );
		if ( $date === '' ) { return null; }
		$ts = strtotime( $date );
		if ( ! $ts ) { return null; }
		return (int) floor( ( time() - $ts ) / DAY_IN_SECONDS );
	}
}
