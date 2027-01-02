<?php
/**
 * Zorderz Jobs — the Job model (app-side source of truth) + the oversight gate.
 *
 * A job is a unit of field work. It may be a whole job or a COMPONENT of a mixed
 * order handed to a specialist as a separate tracked sub-job. This class owns the
 * app-side record; ZJOB_Nutshell mirrors it into the CRM (when configured).
 *
 * CORE-SERVICE BINDINGS
 *   - Item Engine : the job `component` kind (zjob_default_component() in app.php).
 *   - Flow        : every drop/attestation is logged as a disposition and also fired
 *                   on `zdz_flow_disposition`.
 *   - On site     : `zdz_job_location_verified` decides whether a finish was at the
 *                   address, else the phone's stated accuracy does; the theme geocoder
 *                   (ZDZ_Media_Geocoder) names the place.
 *   - Rules       : ZJOB_Rules (settings, or an Identity Pack).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-rules.php';

require_once __DIR__ . '/class-zjob-set-time.php';

class ZJOB_Jobs {

	// pending_close = the worker marked THEIR part complete (with finish photos);
	// it awaits the originator's official close-out (or, for a solo operator, a
	// recorded single-party attestation) -> done.
	const STATUSES = [ 'open', 'in_progress', 'pending_close', 'done', 'cancelled' ];

	const CLOSE_EXTEND_CEILING_DAYS   = 3650; // a sane ~10-year hard ceiling on any single extension

	/** How a job reached `done`. Never laundered: a solo attestation is distinct. */
	const ASSURANCE_TWO_PARTY   = 'two_party';
	const ASSURANCE_SINGLE      = 'single_party_attested';
	const ASSURANCE_SYSTEM_AUTO = 'system_auto';
	// A manager closed someone else's job directly ("Mark done"), without the worker's
	// photo-gated hand-off. Recorded distinctly so it is never mistaken for a two-party close.
	const ASSURANCE_MANAGER     = 'manager_marked';

	/** Worker-inbox ETA signals (on_my_way doubles as auto-start; running_late flags the dispatcher). */
	const ETA_STATUSES = [ 'on_my_way', 'running_late' ];

	/* =======================================================================
	 * THE BUSINESS'S RULES (ZJOB_Rules; each also on a filter)
	 * ======================================================================= */

	public static function min_finish_photos(): int {
		return max( 0, (int) apply_filters( 'zdz_job_min_finish_photos', ZJOB_Rules::get( 'finish_photos' ) ) );
	}

	/** Was the work finished without a photo? Only where the business lets a job be. PURE. */
	public static function without_photo( array $row ): bool {
		return '' !== (string) ( $row['worker_done_at'] ?? '' ) && ! array_filter( (array) json_decode( (string) ( $row['finish_media_ids'] ?? '' ), true ) );
	}

	/**
	 * How sure a close is. Work that was finished without a photo has a grade of its own beside each of the others, so it
	 * never passes for work somebody could see. PURE.
	 */
	public static function assurance( string $level, array $row ): string {
		return self::without_photo( $row ) ? $level . '_no_photo' : $level;
	}
	public static function gps_accuracy_max_m(): int {
		return max( 1, (int) apply_filters( 'zdz_job_gps_accuracy_max_m', ZJOB_Rules::get( 'gps_m' ) ) );
	}
	/** Days a finished job waits for its sign-off before it closes by itself. */
	public static function close_max_days(): int {
		return max( 1, (int) apply_filters( 'zdz_job_close_max_days', ZJOB_Rules::get( 'close_days' ) ) );
	}
	public static function close_extend_default_days(): int {
		return max( 1, (int) apply_filters( 'zdz_job_close_extend_default_days', ZJOB_Rules::get( 'extend_days' ) ) );
	}
	public static function close_soon_days(): int {
		return max( 1, (int) apply_filters( 'zdz_job_close_soon_days', ZJOB_Rules::get( 'soon_days' ) ) );
	}

	/* =======================================================================
	 * GATES (server-authoritative; kiosk-forbidden)
	 * ======================================================================= */

	/** The data-permission slug that authorises creating job handoffs (filterable). */
	public static function handoff_permission(): string {
		return (string) apply_filters( 'zdz_job_handoff_permission', 'handoff_jobs' );
	}

	/**
	 * Is this a test job of a Privacy View account this person is not to know of (ZJOB_Project_PV_Test)? Asked before every
	 * rule about roles. Yes also while it cannot be told.
	 */
	private static function is_hidden( int $actor_id, array $row ): bool {
		return class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::hides_job( $actor_id, $row );
	}

	/** May $user_id create job handoffs at all? Needs the data permission; kiosk never. */
	public static function user_can_hand_off( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $user_id ) ) {
			return false; // a shared device is not a person
		}
		if ( class_exists( 'ZDZ_Data_Permissions' ) ) {
			return ZDZ_Data_Permissions::can( $user_id, self::handoff_permission() );
		}
		// Fail closed if the permission engine is unavailable (deliberate posture).
		return false;
	}

	/**
	 * May $actor see/manage job $row? The assignee, the creator, an overseeing crew
	 * lead of either, or an admin. Kiosk never.
	 */
	public static function actor_can_manage( int $actor_id, array $row ): bool {
		if ( $actor_id <= 0 || empty( $row ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $actor_id ) ) {
			return false;
		}
		if ( self::is_hidden( $actor_id, $row ) ) {
			return false;
		}
		$assignee = (int) ( $row['assigned_user_id'] ?? 0 );
		$creator  = (int) ( $row['created_by'] ?? 0 );

		if ( $actor_id === $assignee || $actor_id === $creator ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) ) {
			if ( ZDZ_Hierarchy::is_admin( $actor_id ) ) {
				return true;
			}
			if ( ( $assignee && ZDZ_Hierarchy::can_oversee( $actor_id, $assignee ) )
				|| ( $creator && ZDZ_Hierarchy::can_oversee( $actor_id, $creator ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is $actor IN CHARGE of job $row? Stricter than manage: the plain ASSIGNEE (the
	 * worker doing it) manages their own status and is not. Yes for an admin, the
	 * originator, and an overseeing crew lead. Kiosk never.
	 *
	 * Whoever is in charge sets the job's time and signs it off. Whether the person
	 * doing it sets its time, too, is ZJOB_Set_Time's to say.
	 */
	public static function actor_can_schedule( int $actor_id, array $row ): bool {
		if ( $actor_id <= 0 || empty( $row ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $actor_id ) ) {
			return false;
		}
		if ( self::is_hidden( $actor_id, $row ) ) {
			return false;
		}
		if ( $actor_id === (int) ( $row['created_by'] ?? 0 ) ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) ) {
			if ( ZDZ_Hierarchy::is_admin( $actor_id ) ) {
				return true;
			}
			$assignee = (int) ( $row['assigned_user_id'] ?? 0 );
			// (can_oversee() says yes to everybody about themselves: that is no reason here.)
			if ( $assignee && $assignee !== $actor_id && ZDZ_Hierarchy::can_oversee( $actor_id, $assignee ) ) {
				return true;
			}
		}
		return false; // deliberately NOT the plain assignee.
	}

	/**
	 * May $actor set this job's time, move it, or clear it (ZJOB_Set_Time::may_set())? The gate of set_schedule() and
	 * clear_schedule(), of the "when" control on a card, and of the bucket that says whose move it is.
	 *
	 * Never asked by actor_can_close() or the 'done' status: whoever sets their own time still cannot sign their own job off.
	 */
	public static function actor_can_self_schedule( int $actor_id, array $row ): bool {
		return ZJOB_Set_Time::may_set( $actor_id, $row );
	}

	/**
	 * May $actor CLOSE OUT job $row (the two-party sign-off)? Same set as dispatch:
	 * the originator, an admin, or an overseeing lead — never the plain worker.
	 * (The solo-operator single-party attestation is a SEPARATE, recorded path:
	 * see worker_self_attest_close().)
	 */
	public static function actor_can_close( int $actor_id, array $row ): bool {
		// Two-party integrity (safety floor): a two-party close requires a SECOND
		// party, so the worker who did the job may never record the two-party close on
		// their OWN job — that would launder a single-party close into `two_party`. A
		// solo operator (worker == originator, no distinct lead) closes via the recorded
		// single-party attestation path instead (worker_self_attest_close()). Without
		// this guard a solo operator, who is also the originator, would satisfy
		// actor_can_schedule() and silently close as two_party, defeating the floor.
		if ( $actor_id > 0 && $actor_id === (int) ( $row['assigned_user_id'] ?? 0 ) ) {
			return false;
		}
		return self::actor_can_schedule( $actor_id, $row );
	}

	/**
	 * Is a job a genuine solo case — no second qualified party exists to close it?
	 * True only when the worker is also the originator AND has no distinct crew lead.
	 * A distinct originator or overseeing lead means the two-party close applies.
	 */
	public static function is_genuine_solo( array $row, int $worker_id ): bool {
		$assignee = (int) ( $row['assigned_user_id'] ?? 0 );
		$creator  = (int) ( $row['created_by'] ?? 0 );
		if ( $worker_id <= 0 || $worker_id !== $assignee ) {
			return false; // only the worker self-attests
		}
		if ( $creator > 0 && $creator !== $worker_id ) {
			return false; // a distinct originator can close it
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) ) {
			$lead = (int) ZDZ_Hierarchy::get_lead( $worker_id );
			if ( $lead > 0 && $lead !== $worker_id ) {
				return false; // a distinct crew lead can close it
			}
		}
		return true;
	}

	/**
	 * Is a solo single-party attestation permitted for this job + actor? Default:
	 * a genuine solo case, OR the org has declared itself a solo operator
	 * (option zjob_solo_operator). Filterable so a business can set its own policy.
	 * When a distinct second party exists this returns false — the two-party close
	 * stands (safety floor).
	 */
	public static function self_attest_allowed( array $row, int $actor_id ): bool {
		$default = self::is_genuine_solo( $row, $actor_id ) || self::solo();
		return (bool) apply_filters( 'zdz_job_allow_self_attest', $default, $row, $actor_id );
	}

	/** Does one person run everything here (Settings, Zorderz Jobs, or an Identity Pack)? */
	public static function solo(): bool {
		return (bool) get_option( 'zjob_solo_operator', false );
	}

	/**
	 * The people $actor_id may give a job to, for every list "Assign to": [ { id, name, me? } ].
	 *
	 * The register of people (ZDZ_Party) without the person asking: a job is handed to somebody else, so that somebody is
	 * left to sign it off. Where nobody else is there, or in single-operator mode, the person stands first, as "Me (name)",
	 * whoever else is in the list. The shared device is never in it.
	 *
	 * @return array<int,array{id:int,name:string,me?:bool}>
	 */
	public static function assignable_people( int $actor_id ): array {
		$out  = [];
		$rows = class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' )
			? array_map( static function ( $p ) { return [ (int) ( $p['id'] ?? 0 ), (string) ( $p['name'] ?? '' ) ]; }, (array) ZDZ_Party::selectable_people( [ 'exclude' => [ $actor_id ], 'include_self' => false ] ) )
			: array_map( static function ( $u ) { return [ (int) $u->ID, (string) $u->display_name ]; }, (array) get_users( [ 'fields' => [ 'ID', 'display_name' ], 'number' => 500, 'orderby' => 'display_name', 'order' => 'ASC' ] ) );
		foreach ( $rows as $r ) {
			if ( $r[0] > 0 && $r[0] !== $actor_id && ! ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $r[0] ) ) ) {
				$out[] = [ 'id' => $r[0], 'name' => $r[1] ];
			}
		}
		$me = ( self::solo() || ! $out ) && $actor_id > 0 && ! ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $actor_id ) ) ? get_userdata( $actor_id ) : null;
		if ( $me ) {
			/* translators: %s: the name of the person who is signed in */
			array_unshift( $out, [ 'id' => $actor_id, 'name' => sprintf( __( 'Me (%s)', 'zorderz' ), (string) $me->display_name ), 'me' => true ] );
		}
		return $out;
	}

	/** Does whoever does a job always set its time here, whoever set it before (ZJOB_Set_Time::rule())? */
	public static function workers_may_self_schedule(): bool {
		return ZJOB_Set_Time::OWN === ZJOB_Set_Time::rule();
	}

	/* =======================================================================
	 * READ
	 * ======================================================================= */

	/** Fetch one row by id (assoc), or null. */
	public static function get( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$table = ZJOB_DB::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return $row ?: null;
	}

	/**
	 * List the jobs an actor may see, by the one visibility rule (ZJOB_Scope): the
	 * shared device sees nothing; an administrator and the production role see every
	 * job; a crew lead sees their own and their crew's; everyone else sees what they
	 * created, what is assigned to them, and what carries their salesperson initials.
	 * Seeing a row never widens what a person may DO with it (actor_can_* decide that).
	 *
	 * Optionally filter by status. Test jobs an administrator cleared stay out. Live
	 * work is ordered first so the row cap bites the archive, never today's work.
	 *
	 * @param int[]|null $only only these jobs; it narrows the list, never widens it.
	 * @return array<int, array>
	 */
	public static function list_for( int $actor_id, string $status_filter = '', ?array $only = null ): array {
		global $wpdb;
		if ( $actor_id <= 0 ) {
			return [];
		}
		$table = ZJOB_DB::table();

		$where = [];
		$args  = [];

		if ( class_exists( 'ZJOB_Scope' ) && method_exists( 'ZJOB_Scope', 'for_user' ) ) {
			$pred = ZJOB_Scope::scope_predicate( ZJOB_Scope::for_user( $actor_id ) );
			if ( null !== $pred ) {
				// "1 = 0" is a deny and must be applied: no WHERE here would show everything.
				$where[] = $pred[0];
				$args    = array_merge( $args, $pred[1] );
			}
		} else {
			// The scope class missing: own work only, never everyone.
			$where[] = '( created_by = %d OR assigned_user_id = %d )';
			$args[]  = $actor_id;
			$args[]  = $actor_id;
		}

		// A worker sees an incoming job before it is scheduled (Future view) unless a
		// business turns that off; then a job that is only assigned waits for its time.
		if ( ! apply_filters( 'zdz_job_worker_sees_future', true ) ) {
			$where[] = '( assigned_user_id <> %d OR created_by = %d OR scheduled_appt_id > 0 )';
			$args[]  = $actor_id;
			$args[]  = $actor_id;
		}

		if ( $status_filter !== '' && in_array( $status_filter, self::STATUSES, true ) ) {
			$where[] = 'status = %s';
			$args[]  = $status_filter;
		}

		if ( null !== $only ) {
			$only = array_values( array_unique( array_filter( array_map( 'intval', $only ) ) ) );
			if ( ! $only ) {
				return [];
			}
			$where[] = 'id IN (' . implode( ',', $only ) . ')';
		}

		$cleared = self::cleared_ids();
		if ( $cleared ) {
			$where[] = 'id NOT IN (' . implode( ',', array_map( 'intval', $cleared ) ) . ')';
		}

		// The test jobs of a Privacy View account are only that account's and its administrator's ('' when there is none).
		$tests = class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::jobs_sql( $actor_id ) : '';
		if ( '' !== $tests && ! $where ) {
			$where[] = '1 = 1';
		}

		$sql = "SELECT * FROM {$table}";
		if ( $where ) {
			$sql .= ' WHERE ' . implode( ' AND ', $where ) . $tests;
		}
		$sql .= " ORDER BY ( status IN ('done','cancelled') ) ASC, created_at DESC LIMIT 500";

		if ( $args ) {
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $sql, ARRAY_A );
		}
		return $rows ?: [];
	}

	/* =======================================================================
	 * ESTIMATE POINTERS + ROLLUP
	 * ======================================================================= */

	/**
	 * A stable signature for an estimate line item — used to dedup the picker and
	 * detect orphans. MUST match the JS `lineSig()` in estimate-bridge.js exactly:
	 * letters are lowered and counted as letters, accented ones too, and a space that does not break is a space.
	 *
	 * @param mixed $qty the line's quantity; 1.5 hours are 1.5.
	 */
	public static function line_sig( string $desc, string $sub, string $dims, $qty ): string {
		$norm = static function ( $s ) {
			$s = mb_strtolower( (string) $s, 'UTF-8' );
			return trim( (string) preg_replace( '/[\s\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', ' ', $s ) );   // what a script calls a space
		};
		return mb_substr( $norm( $desc . ' ' . $sub ) . '||' . $norm( $dims ) . '||q' . self::count_of( $qty ), 0, 191 );
	}

	/** The line a job of a WHOLE estimate names: all of them. No line's own signature looks like this (they hold two "||"). */
	const WHOLE = '*';

	/** How many, as a job keeps it: a whole number where it is one (int), else with at most two decimals (1.5 hours); 0 for none. */
	public static function count_of( $v ) {
		$n = is_numeric( $v ) ? round( (float) $v, 2 ) : 0.0;
		$n = max( 0.0, min( 99999999.0, $n ) );
		return floor( $n ) === $n ? (int) $n : $n;
	}

	/** All jobs created from a given estimate (compact fields for the rollup). */
	public static function jobs_for_estimate( int $estimate_id ): array {
		global $wpdb;
		if ( $estimate_id <= 0 ) {
			return [];
		}
		$table = ZJOB_DB::table();
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, component, status, assigned_user_id, estimate_line_index, estimate_line_sig, crm_child_lead_id
			 FROM {$table} WHERE estimate_id = %d ORDER BY id ASC",
			$estimate_id
		), ARRAY_A );
		return $rows ?: [];
	}

	/**
	 * Rollup of an estimate's jobs: per-status counts, an "all active jobs done"
	 * flag, and the per-job list (with the line pointer so the picker can mark
	 * already-sent lines + flag orphans). $viewer: for whom; a test estimate's jobs are told only to the two of it.
	 */
	public static function rollup_for_estimate( int $estimate_id, int $viewer = 0 ): array {
		$jobs   = self::is_hidden( $viewer, [ 'estimate_id' => $estimate_id ] ) ? [] : self::jobs_for_estimate( $estimate_id );
		$counts = [ 'open' => 0, 'in_progress' => 0, 'done' => 0, 'cancelled' => 0 ];
		foreach ( $jobs as $j ) {
			$s = (string) $j['status'];
			if ( isset( $counts[ $s ] ) ) {
				$counts[ $s ]++;
			}
		}
		$active   = count( $jobs ) - $counts['cancelled'];
		$all_done = ( $active > 0 && $counts['done'] === $active );
		$list = array_map( static function ( $j ) {
			$u = get_userdata( (int) $j['assigned_user_id'] );
			return [
				'id'         => (int) $j['id'],
				'component'  => (string) $j['component'],
				'status'     => (string) $j['status'],
				'assignee'   => $u ? $u->display_name : __( 'Someone who left', 'zorderz' ),
				'line_index' => (int) $j['estimate_line_index'],
				'line_sig'   => mb_strtolower( (string) $j['estimate_line_sig'], 'UTF-8' ),   // (one written before accented capitals were lowered)
				'child_lead' => (int) $j['crm_child_lead_id'],
			];
		}, $jobs );
		return [
			'estimate_id' => $estimate_id,
			'total'       => count( $jobs ),
			'counts'      => $counts,
			'all_done'    => $all_done,
			'jobs'        => $list,
		];
	}

	/* =======================================================================
	 * WRITE
	 * ======================================================================= */

	/**
	 * Create a job row (app-side). Does NOT do the CRM write — the caller does that
	 * after this succeeds and stores the child lead id via attach_child_lead().
	 *
	 * @param array $data component, customer_name, source_ref, parent_lead_id,
	 *                    crm_contact_id, assigned_user_id, brand, qty, notes, …
	 * @param int   $actor_id  The person creating the job.
	 * @return int New row id, or 0 (also for a job of a test estimate that is not between the two of it, or cannot be made
	 *             now: Zjob_Project::leaves_out(), ZJOB_Project_PV_Test::may_make_job()).
	 */
	public static function create( array $data, int $actor_id ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );

		if ( class_exists( 'Zjob_Project' ) && Zjob_Project::leaves_out( (int) ( $data['estimate_id'] ?? 0 ) ) ) {
			return 0;
		}

		$assignee = (int) ( $data['assigned_user_id'] ?? 0 );
		if ( $assignee <= 0 || ! get_userdata( $assignee ) ) {
			return 0;
		}
		if ( class_exists( 'ZJOB_Project_PV_Test' ) && ! ZJOB_Project_PV_Test::may_make_job( (int) ( $data['estimate_id'] ?? 0 ), $actor_id, $assignee ) ) {
			return 0;
		}
		$data = class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::job_data( $data ) : $data;

		$component = sanitize_key( (string) ( $data['component'] ?? '' ) );
		if ( $component === '' ) {
			// Item Engine binding: the default job kind (fallback 'other').
			$component = function_exists( 'zjob_default_component' ) ? zjob_default_component() : 'other';
		}

		$contact_id = (int) ( $data['crm_contact_id'] ?? 0 );

		// The salesperson initials the work carries: the estimate's salesperson, else the
		// creator's own code. Visibility only (ZJOB_Scope); never a permission.
		$sp_code = class_exists( 'ZJOB_Scope' ) && method_exists( 'ZJOB_Scope', 'code_for_new_job' )
			? ZJOB_Scope::code_for_new_job( $actor_id, (int) ( $data['estimate_id'] ?? 0 ) )
			: '';

		// An access code typed into the access box or the notes never reaches the row: the
		// row keeps a placeholder, and once the job has its id the code is sealed under it.
		$plain = [
			'notes'        => sanitize_textarea_field( (string) ( $data['notes'] ?? '' ) ),
			'access_notes' => sanitize_textarea_field( (string) ( $data['access_notes'] ?? '' ) ),
		];
		$kept = $plain;
		if ( class_exists( 'ZJOB_Sealed' ) ) {
			foreach ( $kept as $k => $v ) {
				$kept[ $k ] = ZJOB_Sealed::cut( $v );
			}
		}

		$ok = $wpdb->insert(
			ZJOB_DB::table(),
			[
				'component'         => $component,
				'customer_name'     => sanitize_text_field( (string) ( $data['customer_name'] ?? '' ) ),
				'source_ref'        => sanitize_text_field( (string) ( $data['source_ref'] ?? '' ) ),
				'parent_lead_id'    => (int) ( $data['parent_lead_id'] ?? 0 ),
				'crm_child_lead_id' => 0,
				'crm_contact_id'    => $contact_id,
				'assigned_user_id'  => $assignee,
				'created_by'        => $actor_id,
				'sp_code'           => $sp_code,
				'brand'             => sanitize_text_field( (string) ( $data['brand'] ?? '' ) ),
				'qty'               => self::count_of( $data['qty'] ?? 0 ),
				'notes'             => $kept['notes'],
				'customer_business' => sanitize_text_field( (string) ( $data['customer_business'] ?? '' ) ),
				'customer_address'  => sanitize_text_field( (string) ( $data['customer_address'] ?? '' ) ),
				'customer_phone'    => sanitize_text_field( (string) ( $data['customer_phone'] ?? '' ) ),
				'access_notes'      => $kept['access_notes'],
				'estimate_id'       => (int) ( $data['estimate_id'] ?? 0 ),
				'estimate_line_index' => isset( $data['estimate_line_index'] ) ? (int) $data['estimate_line_index'] : -1,
				'estimate_line_sig' => mb_substr( sanitize_text_field( (string) ( $data['estimate_line_sig'] ?? '' ) ), 0, 191 ),
				'status'            => 'open',
				'created_at'        => $now,
				'updated_at'        => $now,
			],
			[ '%s','%s','%s','%d','%d','%d','%d','%d','%s','%s','%f','%s','%s','%s','%s','%s','%d','%d','%s','%s','%s','%s' ]
		);
		if ( ! $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;

		// Now that the job has an id, seal what was cut above under it (a code typed in
		// both boxes is filed once).
		if ( class_exists( 'ZJOB_Sealed' ) ) {
			$seen = [];
			foreach ( $plain as $v ) {
				if ( '' !== $v && ZJOB_Sealed::has_code( $v ) ) {
					ZJOB_Sealed::seal( $v, [ 'job', $id ], $seen );
				}
			}
		}

		self::audit( $actor_id, 'job_created',
			sprintf( 'Created %s for %s, assigned to user #%d', $component, (string) ( $data['customer_name'] ?? '' ), $assignee ),
			[ 'job_id' => $id, 'assignee' => $assignee ] );
		self::join_visit( $id, $assignee, (int) ( $data['estimate_id'] ?? 0 ) );

		return $id;
	}

	/**
	 * A job handed to somebody whose visit to that customer is on the calendar already (booked from the Project, before there
	 * was a job) is done on that visit: it takes its time, and moves with it. Else the crew's list would say "Not scheduled"
	 * on the morning of the work, and "Set time" would book the same people a second time. Any trouble leaves the job
	 * without a time, as it was made.
	 */
	private static function join_visit( int $id, int $assignee, int $estimate_id ): void {
		if ( $estimate_id <= 0 || ! class_exists( 'Zjob_Project' ) || ! class_exists( 'Zdz_Flow_Refs' ) || ! class_exists( 'ZJOB_Visits' ) ) {
			return;
		}
		try {
			$pid   = (string) Zdz_Flow_Refs::get( 'estimate', Zjob_Project::entity_for( 'estimate' ), (string) $estimate_id );
			$visit = '' !== $pid ? ZJOB_Visits::of( $pid, 'install' ) : null;
			$now   = current_time( 'mysql', true );
			if ( ! $visit || (string) $visit['end_utc'] <= $now || ! in_array( $assignee, ZJOB_Visits::people( $visit ), true ) ) {
				return;
			}
			if ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test_job( (array) self::get( $id ) ) ) {
				return; // a test job's time is given by the account that tests
			}
			global $wpdb;
			$wpdb->update(
				ZJOB_DB::table(),
				[ 'scheduled_appt_id' => (int) $visit['id'], 'scheduled_start_utc' => (string) $visit['start_utc'], 'scheduled_end_utc' => (string) $visit['end_utc'], 'scheduled_at' => $now ],
				[ 'id' => $id ],
				[ '%d', '%s', '%s', '%s' ],
				[ '%d' ]
			);
			Zjob_Install_Date::on_appointment_changed( (int) $visit['id'] ); // the time zone, by the one hand that writes it
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: job ' . $id . ' could not be put on its Project\'s visit (' . get_class( $e ) . ').' );
		}
	}

	/** Store the CRM child-lead id after the CRM write succeeds. */
	public static function attach_child_lead( int $id, int $child_lead_id ): void {
		global $wpdb;
		$wpdb->update(
			ZJOB_DB::table(),
			[ 'crm_child_lead_id' => max( 0, $child_lead_id ), 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%d', '%s' ],
			[ '%d' ]
		);
	}

	/** Reassign a job to a different specialist. Actor must be able to manage it. */
	public static function reassign( int $id, int $new_assignee, int $actor_id ): bool {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row || ! self::actor_can_manage( $actor_id, $row ) ) {
			return false;
		}
		if ( $new_assignee <= 0 || ! get_userdata( $new_assignee ) || self::is_hidden( $new_assignee, $row ) ) {
			return false;
		}
		$wpdb->update(
			ZJOB_DB::table(),
			[ 'assigned_user_id' => $new_assignee, 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%d', '%s' ],
			[ '%d' ]
		);
		ZJOB_Set_Time::handed_over( $row, (int) ( $row['assigned_user_id'] ?? 0 ), $new_assignee );
		self::audit( $actor_id, 'job_reassigned',
			sprintf( 'Reassigned job #%d to user #%d', $id, $new_assignee ),
			[ 'job_id' => $id, 'new_assignee' => $new_assignee ] );
		return true;
	}

	/**
	 * Set a job's status. Actor must be able to manage it.
	 *
	 * @param string $expected the status the caller's screen showed. When given, the
	 *                         change is refused if the job has moved on since (see
	 *                         change_status()). '' keeps the unconditional write.
	 */
	public static function set_status( int $id, string $status, int $actor_id, string $expected = '' ): bool {
		$r = self::change_status( $id, $status, $actor_id, $expected );
		return ! empty( $r['ok'] );
	}

	/**
	 * Set a status ONLY IF the job is still in the status the person's screen showed.
	 * A job cancelled on one device must not be started on another that has not
	 * refreshed. The check is made in the UPDATE itself (WHERE status = expected), so
	 * two devices pressing at the same moment cannot both win.
	 *
	 * @return array{ok:bool,error:string,current:string} error 'moved' with the current
	 *         status when the job changed underneath the caller; 'status_failed' otherwise.
	 */
	public static function change_status( int $id, string $status, int $actor_id, string $expected = '' ): array {
		global $wpdb;
		$out = [ 'ok' => false, 'error' => 'status_failed', 'current' => '' ];
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return $out;
		}
		if ( '' !== $expected && ! in_array( $expected, self::STATUSES, true ) ) {
			$expected = '';
		}
		$row = self::get( $id );
		if ( ! $row || ! self::actor_can_manage( $actor_id, $row ) ) {
			return $out;
		}
		if ( '' !== $expected && (string) $row['status'] !== $expected ) {
			$out['error']   = 'moved';
			$out['current'] = (string) $row['status'];
			return $out;
		}
		// Two-party integrity:
		//  * `pending_close` is reachable ONLY through the photo-gated worker_complete().
		//  * A plain worker may not jump straight to `done`; that goes through
		//    "mark my part complete" then a distinct close-out (or a solo attestation).
		if ( 'pending_close' === $status ) {
			return $out;
		}
		$now  = current_time( 'mysql', true );
		$set  = [ 'status' => $status, 'updated_at' => $now ];
		$fmt  = [ '%s', '%s' ];
		$done = ( 'done' === $status );
		if ( $done ) {
			if ( ! self::actor_can_schedule( $actor_id, $row ) ) {
				return $out;
			}
			// The person doing the work never closes it here, even when they also created it
			// (the solo case): their path is worker_complete() and then a close-out or a
			// recorded single-party attestation. Otherwise the photo gate and the attestation
			// record are skipped entirely.
			if ( $actor_id === (int) ( $row['assigned_user_id'] ?? 0 ) ) {
				return $out;
			}
			$set = [ 'status' => 'done', 'closed_at' => $now, 'closed_by' => $actor_id, 'assurance_level' => self::ASSURANCE_MANAGER, 'close_deadline' => null, 'updated_at' => $now ];
			$fmt = [ '%s', '%s', '%d', '%s', '%s', '%s' ];
		}
		$where = [ 'id' => $id ];
		$wfmt  = [ '%d' ];
		if ( '' !== $expected ) {
			$where['status'] = $expected;
			$wfmt[]          = '%s';
		}
		$n = $wpdb->update( ZJOB_DB::table(), $set, $where, $fmt, $wfmt );
		if ( false === $n ) {
			return $out; // a database error is not "moved"
		}
		if ( '' !== $expected && 0 === (int) $n && $status !== $expected ) {
			// Another device changed it between our read and our write.
			$now_row        = self::get( $id );
			$out['error']   = 'moved';
			$out['current'] = $now_row ? (string) $now_row['status'] : '';
			return $out;
		}
		if ( $done ) {
			self::audit( $actor_id, 'job_status',
				sprintf( 'Set job #%d to done (manager close, no worker hand-off)', $id ),
				[ 'job_id' => $id, 'status' => 'done', 'assurance' => self::ASSURANCE_MANAGER ] );
		} else {
			self::audit( $actor_id, 'job_status',
				sprintf( 'Set job #%d to %s', $id, $status ),
				[ 'job_id' => $id, 'status' => $status ] );
		}
		if ( 'in_progress' === $status && 'in_progress' !== (string) $row['status'] ) {
			/** Work on a job begins. @param int $id @param int $who who does it @param string $label whose job it is */
			do_action( 'zjob_work_started', $id, (int) $row['assigned_user_id'], (string) ( $row['customer_name'] ?? '' ) );
		} elseif ( 'in_progress' === (string) $row['status'] && 'in_progress' !== $status ) {
			/** Work that had begun is not going on, and it was not finished by whoever does it. */
			do_action( 'zjob_work_left', $id, (int) $row['assigned_user_id'] );
		}
		return [ 'ok' => true, 'error' => '', 'current' => $status ];
	}

	/* -----------------------------------------------------------------------
	 * CLEAR TEST JOBS
	 *
	 * An administrator can clear every job whose customer name has the WORD "test"
	 * in it (Test, TEST, "Test Customer"; never "Testa" or "Contest"). Clearing
	 * cancels any that are still active and hides them from the Jobs list. Nothing is
	 * deleted: the rows, their notes, photos and history stay, so a real job caught
	 * by mistake comes back by removing its id from the option.
	 * --------------------------------------------------------------------- */
	const CLEARED_OPT = 'zjob_cleared_test_ids';

	/** Pure: is this a test customer name? Whole word "test", any case. */
	public static function is_test_name( string $name ): bool {
		return 1 === preg_match( '/(?<![A-Za-z0-9])test(?![A-Za-z0-9])/i', $name );
	}

	/**
	 * The test jobs still listed, across the whole table: how many, and the first few
	 * customer names for the confirm step.
	 *
	 * @return array{count:int,names:string[]}
	 */
	public static function test_jobs_summary(): array {
		global $wpdb;
		$table = ZJOB_DB::table();
		$rows  = $wpdb->get_results( "SELECT id, customer_name FROM {$table} WHERE customer_name LIKE '%test%'" . self::not_pv_tests(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the LIKE pattern is a literal; not_pv_tests() is fixed SQL; no input.
		$done  = self::cleared_ids();
		$names = [];
		$n     = 0;
		foreach ( (array) $rows as $r ) {
			if ( in_array( (int) ( $r['id'] ?? 0 ), $done, true ) || ! self::is_test_name( (string) ( $r['customer_name'] ?? '' ) ) ) {
				continue;
			}
			$n++;
			if ( count( $names ) < 8 ) {
				$names[] = (string) $r['customer_name'];
			}
		}
		return [ 'count' => $n, 'names' => array_values( array_unique( $names ) ) ];
	}

	/** A Privacy View account's test jobs are no part of "Clear test jobs": the account and its administrator end those. */
	private static function not_pv_tests(): string {
		return class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::jobs_sql( 0 ) : '';
	}

	/** Ids hidden by "Clear test jobs" (ints, newest 2000). */
	public static function cleared_ids(): array {
		$ids = function_exists( 'get_option' ) ? get_option( self::CLEARED_OPT, [] ) : [];
		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : [];
	}

	/**
	 * Clear the test jobs. Administrators only. Returns how many were cleared.
	 *
	 * @return array{ok:bool,error:string,count:int}
	 */
	public static function clear_test_jobs( int $actor_id ): array {
		global $wpdb;
		if ( ! ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $actor_id ) ) ) {
			return [ 'ok' => false, 'error' => 'not_permitted', 'count' => 0 ];
		}
		$table = ZJOB_DB::table();
		$rows  = $wpdb->get_results( "SELECT id, status, customer_name FROM {$table} WHERE customer_name LIKE '%test%'" . self::not_pv_tests(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the LIKE pattern is a literal; not_pv_tests() is fixed SQL; no input.
		$done  = self::cleared_ids();
		$ids   = [];
		$now   = current_time( 'mysql', true );
		foreach ( (array) $rows as $r ) {
			$id = (int) ( $r['id'] ?? 0 );
			if ( $id <= 0 || in_array( $id, $done, true ) || ! self::is_test_name( (string) ( $r['customer_name'] ?? '' ) ) ) {
				continue;
			}
			if ( ! in_array( (string) $r['status'], [ 'done', 'cancelled' ], true ) ) {
				$wpdb->update( $table, [ 'status' => 'cancelled', 'updated_at' => $now ], [ 'id' => $id ], [ '%s', '%s' ], [ '%d' ] );
			}
			$ids[] = $id;
		}
		if ( $ids ) {
			$all = array_slice( array_values( array_unique( array_merge( $done, $ids ) ) ), -2000 );
			update_option( self::CLEARED_OPT, $all, false );
			self::audit( $actor_id, 'jobs_test_cleared',
				sprintf( 1 === count( $ids ) ? 'Cleared %d test job: #%s' : 'Cleared %d test jobs: #%s', count( $ids ), implode( ', #', $ids ) ),
				[ 'job_ids' => $ids ] );
		}
		return [ 'ok' => true, 'error' => '', 'count' => count( $ids ) ];
	}

	/**
	 * Worker inbox: record an ETA signal on the worker's own job. 'on_my_way' also
	 * AUTO-STARTS an open job (open -> in_progress, capturing started_at);
	 * 'running_late' flags the dispatcher without changing status. Only the assignee
	 * (or an admin) may signal.
	 *
	 * @return array{ok:bool,error:string,status?:string,eta_status?:string,started?:bool}
	 */
	public static function set_eta( int $id, string $eta, int $actor_id ): array {
		global $wpdb;
		$out = [ 'ok' => false, 'error' => '' ];

		if ( ! in_array( $eta, self::ETA_STATUSES, true ) ) {
			$out['error'] = 'bad_eta';
			return $out;
		}
		$row = self::get( $id );
		if ( ! $row || self::is_hidden( $actor_id, $row ) ) {
			$out['error'] = 'not_found';
			return $out;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $actor_id ) ) {
			$out['error'] = 'kiosk_forbidden';
			return $out;
		}
		$is_admin = class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $actor_id );
		if ( $actor_id !== (int) ( $row['assigned_user_id'] ?? 0 ) && ! $is_admin ) {
			$out['error'] = 'not_permitted';
			return $out;
		}
		if ( ! in_array( (string) $row['status'], [ 'open', 'in_progress' ], true ) ) {
			$out['error'] = 'bad_state';
			return $out;
		}

		$now     = current_time( 'mysql', true );
		$data    = [ 'eta_status' => $eta, 'eta_at' => $now, 'updated_at' => $now ];
		$fmt     = [ '%s', '%s', '%s' ];
		$started = false;
		if ( 'on_my_way' === $eta && 'open' === (string) $row['status'] ) {
			$data['status']     = 'in_progress';
			$data['started_at'] = $now;
			$fmt[]              = '%s';
			$fmt[]              = '%s';
			$started            = true;
		}
		$wpdb->update( ZJOB_DB::table(), $data, [ 'id' => $id ], $fmt, [ '%d' ] );

		self::audit( $actor_id, 'job_eta',
			sprintf( 'Job #%d ETA: %s%s', $id, $eta, $started ? ' (auto-started)' : '' ),
			[ 'job_id' => $id, 'eta' => $eta, 'started' => $started ] );

		$out['ok']         = true;
		$out['status']     = $started ? 'in_progress' : (string) $row['status'];
		$out['eta_status'] = $eta;
		$out['started']    = $started;
		return $out;
	}

	/* =======================================================================
	 * SCHEDULING (bridges to the Scheduler app)
	 * ======================================================================= */

	/** A job is "scheduled" once it is linked to a Scheduler appointment. */
	public static function is_scheduled( array $row ): bool {
		return (int) ( $row['scheduled_appt_id'] ?? 0 ) > 0;
	}

	/**
	 * Set (or move) a job's time: whoever is in charge of it, and whoever does it as
	 * the business has it (ZJOB_Set_Time). Creates/updates a native Scheduler appointment.
	 *
	 * @param int $duration_min 0: as long as it was planned for, else the usual length
	 * @return array{ok:bool,error:string,appt_id:int,scheduled_start_utc:string,scheduled_tz:string}
	 */
	public static function set_schedule( int $id, string $start_local, int $duration_min, int $actor_id ): array {
		global $wpdb;
		$out = [ 'ok' => false, 'error' => '', 'appt_id' => 0, 'scheduled_start_utc' => '', 'scheduled_tz' => '' ];

		$row = self::get( $id );
		if ( ! $row || ! self::actor_can_self_schedule( $actor_id, $row ) ) {
			$out['error'] = $row && ZJOB_Set_Time::may_ask( $actor_id, $row ) ? 'must_ask' : 'not_permitted';
			return $out;
		}
		if ( ! class_exists( 'ZJOB_Scheduler' ) ) {
			$out['error'] = 'scheduler_unavailable';
			return $out;
		}
		if ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test_job( $row ) && ! ZJOB_Project_PV_Test::calendar_open_for_job( $actor_id, $row ) ) {
			$out['error'] = ZJOB_Project_PV_Test::w_not_yet();
			return $out;
		}

		$row = ZJOB_Set_Time::seen( $actor_id, $row );   // the install its Project is booked for is the job's time: it is moved, and no second one made beside it
		$res = ZJOB_Scheduler::schedule_job( $row, $start_local, $duration_min, $actor_id );
		if ( empty( $res['ok'] ) ) {
			$out['error'] = $res['error'] !== '' ? $res['error'] : 'schedule_failed';
			return $out;
		}

		$now = current_time( 'mysql', true );
		$wpdb->update(
			ZJOB_DB::table(),
			[
				'scheduled_appt_id'   => (int) $res['appt_id'],
				'scheduled_start_utc' => $res['start_utc'] !== '' ? $res['start_utc'] : null,
				'scheduled_end_utc'   => $res['end_utc'] !== '' ? $res['end_utc'] : null,
				'scheduled_tz'        => (string) $res['tz'],
				'scheduled_by'        => $actor_id,
				'scheduled_at'        => $now,
				'updated_at'          => $now,
			],
			[ 'id' => $id ],
			[ '%d', '%s', '%s', '%s', '%d', '%s', '%s' ],
			[ '%d' ]
		);

		self::audit( $actor_id, 'job_scheduled',
			sprintf( 'Scheduled job #%d for %s UTC (%s), appt #%d', $id, $res['start_utc'], $res['tz'], $res['appt_id'] ),
			[ 'job_id' => $id, 'appt_id' => (int) $res['appt_id'], 'start_utc' => $res['start_utc'] ] );

		$out['ok']                  = true;
		$out['appt_id']             = (int) $res['appt_id'];
		$out['scheduled_start_utc'] = (string) $res['start_utc'];
		$out['scheduled_tz']        = (string) $res['tz'];
		return $out;
	}

	/**
	 * Clear a job's schedule (delete the linked appointment). Gated as setting it is.
	 *
	 * @return array{ok:bool,error:string}
	 */
	public static function clear_schedule( int $id, int $actor_id ): array {
		global $wpdb;
		$out = [ 'ok' => false, 'error' => '' ];

		$row = self::get( $id );
		if ( ! $row || ! self::actor_can_self_schedule( $actor_id, $row ) ) {
			$out['error'] = $row && ZJOB_Set_Time::may_ask( $actor_id, $row ) ? 'must_ask' : 'not_permitted';
			return $out;
		}

		if ( ZJOB_Set_Time::is_of_project( $actor_id, $row ) ) {
			$out['error'] = __( 'This is the visit booked for the whole project. Take it off in the Schedule.', 'zorderz' );
			return $out;
		}

		if ( class_exists( 'ZJOB_Scheduler' ) ) {
			$res = ZJOB_Scheduler::unschedule_job( $row, $actor_id );
			if ( empty( $res['ok'] ) ) {
				$out['error'] = $res['error'] !== '' ? $res['error'] : 'unschedule_failed';
				return $out;
			}
		}

		$now = current_time( 'mysql', true );
		$wpdb->update(
			ZJOB_DB::table(),
			[
				'scheduled_appt_id'   => 0,
				'scheduled_start_utc' => null,
				'scheduled_end_utc'   => null,
				'scheduled_tz'        => '',
				'scheduled_by'        => 0,
				'scheduled_at'        => null,
				'updated_at'          => $now,
			],
			[ 'id' => $id ],
			[ '%d', '%s', '%s', '%s', '%d', '%s', '%s' ],
			[ '%d' ]
		);

		self::audit( $actor_id, 'job_unscheduled', sprintf( 'Cleared schedule on job #%d', $id ), [ 'job_id' => $id ] );
		$out['ok'] = true;
		return $out;
	}

	/* =======================================================================
	 * TWO-PARTY COMPLETION (worker marks their part complete)
	 * ======================================================================= */

	/**
	 * The worker marks THEIR part complete: the finish photos the business asks for + the location
	 * fix taken at capture. Moves the job to `pending_close` (awaiting close-out).
	 * Only the assignee or an admin may call this.
	 *
	 * @param int[] $media_ids  Media Library ids of the finish photos (>= min).
	 * @param array $gps        { lat, lng, accuracy } from navigator.geolocation.
	 * @return array{ok:bool,error:string,status?:string,verified?:bool,media_ids?:int[],location?:string}
	 */
	public static function worker_complete( int $id, array $media_ids, array $gps, int $actor_id ): array {
		global $wpdb;
		$out = [ 'ok' => false, 'error' => '' ];

		$row = self::get( $id );
		if ( ! $row || self::is_hidden( $actor_id, $row ) ) {
			$out['error'] = 'not_found';
			return $out;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $actor_id ) ) {
			$out['error'] = 'kiosk_forbidden';
			return $out;
		}
		$assignee = (int) ( $row['assigned_user_id'] ?? 0 );
		$is_admin = class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $actor_id );
		if ( $actor_id !== $assignee && ! $is_admin ) {
			$out['error'] = 'not_permitted';
			return $out;
		}
		if ( ! in_array( (string) $row['status'], [ 'open', 'in_progress' ], true ) ) {
			$out['error'] = 'bad_state';
			return $out;
		}

		$media_ids = array_values( array_unique( array_filter(
			array_map( 'intval', $media_ids ),
			static function ( $n ) { return $n > 0; }
		) ) );
		$sent = count( $media_ids );
		// Only photos actually uploaded for THIS job count toward the gate: never a bare
		// number, another job's photo or another app's.
		if ( $media_ids && class_exists( 'ZDZ_User_Media' ) && class_exists( 'ZJOB_Photos' ) ) {
			$media_table  = $wpdb->prefix . ZDZ_User_Media::TABLE;
			$placeholders = implode( ',', array_fill( 0, count( $media_ids ), '%d' ) );
			$found        = $wpdb->get_col( $wpdb->prepare(
				"SELECT id FROM {$media_table} WHERE source_app = %s AND source_ref = %s AND id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table name and a %d placeholder list
				array_merge( [ ZJOB_Photos::SOURCE_APP, 'jobphoto:' . $id ], $media_ids )
			) );
			$found     = array_map( 'intval', (array) $found );
			// So does one the worker took today with the app's camera and put on this job themselves.
			$found     = class_exists( 'ZJOB_Media' ) ? array_merge( $found, ZJOB_Media::own_on_job( $id, $assignee, $media_ids ) ) : $found;
			$media_ids = array_values( array_intersect( $media_ids, $found ) );
		} elseif ( $media_ids ) {
			$media_ids = []; // cannot verify ownership without the media store: fail closed
		}
		// Photos that were sent and are none of this job's are missing photos too, never "without a photo".
		if ( count( $media_ids ) < self::min_finish_photos() || ( $sent && ! $media_ids ) ) {
			$out['error'] = 'photos_required';
			return $out;
		}

		$lat = ( isset( $gps['lat'] ) && $gps['lat'] !== '' ) ? round( (float) $gps['lat'], 7 ) : null;
		$lng = ( isset( $gps['lng'] ) && $gps['lng'] !== '' ) ? round( (float) $gps['lng'], 7 ) : null;
		$acc = ( isset( $gps['accuracy'] ) && $gps['accuracy'] !== '' ) ? max( 0, (int) $gps['accuracy'] ) : null;

		$loc      = self::verify_location( $row, $lat, $lng, $acc );
		$verified = ! empty( $loc['verified'] ) ? 1 : 0;

		$now      = current_time( 'mysql', true );
		// Start the auto-close countdown the moment the worker finishes.
		$deadline = gmdate( 'Y-m-d H:i:s', time() + self::close_max_days() * DAY_IN_SECONDS );
		$wpdb->update(
			ZJOB_DB::table(),
			[
				'status'              => 'pending_close',
				'worker_done_at'      => $now,
				'finish_media_ids'    => wp_json_encode( $media_ids ),
				'finish_gps_lat'      => $lat,
				'finish_gps_lng'      => $lng,
				'finish_gps_accuracy' => $acc,
				'finish_verified'     => $verified,
				'close_deadline'      => $deadline,
				'updated_at'          => $now,
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%s', '%f', '%f', '%d', '%d', '%s', '%s' ],
			[ '%d' ]
		);

		self::audit( $actor_id, 'job_worker_complete',
			sprintf( 'Marked own part complete on job #%d (%s, location %s via %s)',
				$id, $media_ids ? count( $media_ids ) . ( 1 === count( $media_ids ) ? ' photo' : ' photos' ) : 'without a photo', $verified ? 'verified' : 'unverified', (string) ( $loc['method'] ?? 'none' ) ),
			[ 'job_id' => $id, 'media_ids' => $media_ids, 'verified' => (bool) $verified, 'location_method' => (string) ( $loc['method'] ?? 'none' ) ] );

		/** Whoever does the work has finished it. */
		do_action( 'zjob_work_finished', $id, (int) $row['assigned_user_id'] );

		$out['ok']        = true;
		$out['status']    = 'pending_close';
		$out['verified']  = (bool) $verified;
		$out['media_ids'] = $media_ids;
		$out['location']  = (string) ( $loc['place'] ?? '' );
		return $out;
	}

	/**
	 * Take back a finish that was a slip (ZJOB_Ask_Finished): the job is what it was, if nobody has touched it since. Only by
	 * the person who made it, and only that very one ($done: { status, at }, as it left the job).
	 */
	public static function undo_finish( int $id, int $actor_id, string $to, array $done ): bool {
		global $wpdb;
		$row  = self::get( $id );
		$was  = (string) ( $done['status'] ?? '' );
		$at   = (string) ( $done['at'] ?? '' );
		$part = 'pending_close' === $was; // the worker's own part, else a job marked done for somebody else
		if ( ! $row || '' === $at || self::is_hidden( $actor_id, $row ) || ! in_array( $to, [ 'open', 'in_progress' ], true ) || ( ! $part && 'done' !== $was )
			|| $actor_id !== (int) $row[ $part ? 'assigned_user_id' : 'closed_by' ] ) {
			return false;
		}
		$set = [ 'status' => $to, 'close_deadline' => null, 'updated_at' => current_time( 'mysql', true ) ] + ( $part
			? [ 'worker_done_at' => null, 'finish_media_ids' => null, 'finish_gps_lat' => null, 'finish_gps_lng' => null, 'finish_gps_accuracy' => null, 'finish_verified' => 0 ]
			: [ 'closed_at' => null, 'closed_by' => 0, 'assurance_level' => '' ] );
		// In the statement itself, so somebody signing it off at this moment is not undone.
		if ( 1 !== (int) $wpdb->update( ZJOB_DB::table(), $set, [ 'id' => $id, 'status' => $was, $part ? 'worker_done_at' : 'closed_at' => $at ] ) ) {
			return false;
		}
		self::audit( $actor_id, 'job_finish_undone', sprintf( 'Took back "finished" on job #%d', $id ), [ 'job_id' => $id, 'status' => $to ] );
		return true;
	}

	/**
	 * The two-party close-out: pending_close -> done, recorded as `two_party`
	 * assurance. Only actor_can_close (a distinct party — never the plain worker)
	 * may call this, and only from `pending_close`. The system auto-close sweep
	 * ($is_auto) runs unattended and is recorded as `system_auto`.
	 *
	 * @return array{ok:bool,error:string,status?:string,assurance?:string,auto?:bool}
	 */
	public static function close_job( int $id, int $actor_id, bool $is_auto = false ): array {
		global $wpdb;
		$out = [ 'ok' => false, 'error' => '' ];

		$row = self::get( $id );
		if ( ! $row || ( ! $is_auto && self::is_hidden( $actor_id, $row ) ) ) {
			$out['error'] = 'not_found';
			return $out;
		}
		if ( ! $is_auto ) {
			if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $actor_id ) ) {
				$out['error'] = 'kiosk_forbidden';
				return $out;
			}
			if ( ! self::actor_can_close( $actor_id, $row ) ) {
				$out['error'] = 'not_permitted'; // the plain worker cannot close their own
				return $out;
			}
		}
		if ( 'pending_close' !== (string) $row['status'] ) {
			$out['error'] = 'not_pending_close';
			return $out;
		}

		$now       = current_time( 'mysql', true );
		$closed_by = $is_auto ? 0 : $actor_id;
		$assurance = self::assurance( $is_auto ? self::ASSURANCE_SYSTEM_AUTO : self::ASSURANCE_TWO_PARTY, $row );
		$wpdb->update(
			ZJOB_DB::table(),
			[ 'status' => 'done', 'closed_at' => $now, 'closed_by' => $closed_by, 'assurance_level' => $assurance, 'close_deadline' => null, 'updated_at' => $now ],
			[ 'id' => $id ],
			[ '%s', '%s', '%d', '%s', '%s', '%s' ],
			[ '%d' ]
		);

		if ( $is_auto ) {
			// A system terminal transition is always attributed and logged as a disposition.
			self::audit( 0, 'job_auto_closed',
				sprintf( 'Auto-closed job #%d: %d-day close window reached with no sign-off', $id, self::close_max_days() ),
				[ 'job_id' => $id, 'auto' => true, 'assurance' => $assurance ] );
			self::disposition( 'job_auto_closed', 0,
				sprintf( 'Job #%d auto-closed by the system (no human sign-off)', $id ),
				[ 'job_id' => $id, 'assurance' => $assurance ] );
		} else {
			self::audit( $actor_id, 'job_closed',
				sprintf( 'Closed out job #%d (two-party sign-off)', $id ),
				[ 'job_id' => $id, 'assurance' => $assurance ] );
		}

		$out['ok']        = true;
		$out['status']    = 'done';
		$out['assurance'] = $assurance;
		$out['auto']      = $is_auto;
		return $out;
	}

	/**
	 * SOLO-OPERATOR SINGLE-PARTY ATTESTATION (safety floor).
	 *
	 * When no distinct second party exists to sign off, the worker may satisfy the
	 * two-party close by giving a RECORDED single-party attestation. This raises the
	 * job to `done` with assurance_level = `single_party_attested` — a distinct value
	 * that is NEVER laundered into `two_party`, so a downstream consumer can still
	 * require a genuine two-party close. The attestation reason is mandatory, and the
	 * whole event is logged as a disposition (and fired on `zdz_flow_disposition`).
	 *
	 * @return array{ok:bool,error:string,status?:string,assurance?:string}
	 */
	/** One person runs everything, made this job, and did it: nobody else has a word in it, so finishing it closes it. */
	public static function closes_itself( array $row, int $uid ): bool {
		return self::solo() && $uid > 0 && (int) ( $row['created_by'] ?? 0 ) === $uid;
	}

	/**
	 * Close a finished job that closes itself, recorded as what it is: one person's word, never two. Any other waits: the site
	 * may have a second person by now.
	 *
	 * @return string its status afterwards
	 */
	public static function close_own( int $id, int $uid ): string {
		$row = self::get( $id );
		if ( ! $row || ! self::closes_itself( $row, $uid ) ) {
			return (string) ( $row['status'] ?? '' );
		}
		$only = is_callable( array( 'ZDZ_Home_Start', 'only_one' ) ) && ZDZ_Home_Start::only_one();
		$shut = self::worker_self_attest_close( $id, $only ? __( 'Finished by the one person who runs everything here.', 'zorderz' ) : __( 'Finished by the person who made this job and did it.', 'zorderz' ), $uid );
		return ! empty( $shut['ok'] ) ? (string) $shut['status'] : (string) $row['status'];
	}

	public static function worker_self_attest_close( int $id, string $reason, int $actor_id ): array {
		global $wpdb;
		$out = [ 'ok' => false, 'error' => '' ];

		$reason = trim( $reason );
		if ( '' === $reason ) {
			$out['error'] = 'reason_required'; // the attestation must be recorded
			return $out;
		}
		$row = self::get( $id );
		if ( ! $row || self::is_hidden( $actor_id, $row ) ) {
			$out['error'] = 'not_found';
			return $out;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $actor_id ) ) {
			$out['error'] = 'kiosk_forbidden';
			return $out;
		}
		// Only the worker who did the job self-attests.
		if ( $actor_id !== (int) ( $row['assigned_user_id'] ?? 0 ) ) {
			$out['error'] = 'not_permitted';
			return $out;
		}
		if ( 'pending_close' !== (string) $row['status'] ) {
			$out['error'] = 'not_pending_close';
			return $out;
		}
		// A distinct second party exists -> the two-party close stands (safety floor).
		if ( ! self::self_attest_allowed( $row, $actor_id ) ) {
			$out['error'] = 'two_party_required';
			return $out;
		}

		$now       = current_time( 'mysql', true );
		$assurance = self::assurance( self::ASSURANCE_SINGLE, $row );
		$wpdb->update(
			ZJOB_DB::table(),
			[
				'status'             => 'done',
				'closed_at'          => $now,
				'closed_by'          => $actor_id,
				'assurance_level'    => $assurance,
				'attestation_reason' => $reason,
				'attested_by'        => $actor_id,
				'attested_at'        => $now,
				'close_deadline'     => null,
				'updated_at'         => $now,
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s' ],
			[ '%d' ]
		);

		self::audit( $actor_id, 'job_self_attested',
			sprintf( 'Solo single-party attestation closed job #%d. Reason: %s', $id, $reason ),
			[ 'job_id' => $id, 'assurance' => $assurance, 'reason' => $reason ] );
		// Safety floor: the attestation is logged as a disposition.
		self::disposition( 'single_party_attestation', $actor_id,
			sprintf( 'Job #%d closed by a solo operator with a recorded single-party attestation (not two-party).', $id ),
			[ 'job_id' => $id, 'assurance' => $assurance, 'reason' => $reason ] );

		$out['ok']        = true;
		$out['status']    = 'done';
		$out['assurance'] = $assurance;
		return $out;
	}

	/**
	 * Extend a pending_close job's auto-close deadline. Requires an authorized
	 * closer AND a written reason. The deadline may be pushed out any number of
	 * times, but never silently.
	 *
	 * @return array{ok:bool,error:string,close_deadline?:string,count?:int}
	 */
	public static function extend_close( int $id, string $reason, int $days, int $actor_id ): array {
		global $wpdb;
		$out = [ 'ok' => false, 'error' => '' ];

		$reason = trim( $reason );
		if ( '' === $reason ) {
			$out['error'] = 'reason_required';
			return $out;
		}
		$row = self::get( $id );
		if ( ! $row || self::is_hidden( $actor_id, $row ) ) {
			$out['error'] = 'not_found';
			return $out;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $actor_id ) ) {
			$out['error'] = 'kiosk_forbidden';
			return $out;
		}
		if ( ! self::actor_can_close( $actor_id, $row ) ) {
			$out['error'] = 'not_permitted';
			return $out;
		}
		if ( 'pending_close' !== (string) $row['status'] ) {
			$out['error'] = 'not_pending_close';
			return $out;
		}

		$days = (int) $days;
		if ( $days <= 0 ) {
			$days = self::close_extend_default_days();
		}
		$days = min( $days, self::CLOSE_EXTEND_CEILING_DAYS );

		$base_ts  = strtotime( (string) ( $row['close_deadline'] ?? '' ) . ' UTC' );
		$now_ts   = time();
		$from_ts  = ( $base_ts && $base_ts > $now_ts ) ? $base_ts : $now_ts;
		$deadline = gmdate( 'Y-m-d H:i:s', $from_ts + $days * DAY_IN_SECONDS );
		$now      = current_time( 'mysql', true );
		$count    = (int) ( $row['close_extended_count'] ?? 0 ) + 1;

		$wpdb->update(
			ZJOB_DB::table(),
			[
				'close_deadline'       => $deadline,
				'close_extended_count' => $count,
				'close_extended_by'    => $actor_id,
				'close_extended_at'    => $now,
				'close_extend_reason'  => $reason,
				'updated_at'           => $now,
			],
			[ 'id' => $id ],
			[ '%s', '%d', '%d', '%s', '%s', '%s' ],
			[ '%d' ]
		);

		self::audit( $actor_id, 'job_close_extended',
			sprintf( 1 === (int) $days ? 'Extended close deadline of job #%d by %d day to %s UTC. Reason: %s' : 'Extended close deadline of job #%d by %d days to %s UTC. Reason: %s', $id, $days, $deadline, $reason ),
			[ 'job_id' => $id, 'days' => $days, 'deadline' => $deadline, 'reason' => $reason ] );

		$out['ok']             = true;
		$out['close_deadline'] = $deadline;
		$out['count']          = $count;
		return $out;
	}

	/** Pending_close jobs whose auto-close deadline has passed (for the daily sweep). */
	public static function due_for_auto_close( int $limit = 50 ): array {
		global $wpdb;
		$table = ZJOB_DB::table();
		$now   = current_time( 'mysql', true );
		$limit = max( 1, min( 200, $limit ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table}
			 WHERE status = 'pending_close' AND close_deadline IS NOT NULL AND close_deadline <= %s
			 ORDER BY close_deadline ASC LIMIT %d",
			$now, $limit
		), ARRAY_A );
		return $rows ?: [];
	}

	/** How many pending_close jobs the actor may CLOSE (the queue badge count). */
	public static function count_closable_pending( int $actor_id ): int {
		$rows = self::list_for( $actor_id, 'pending_close' );
		$n = 0;
		foreach ( $rows as $r ) {
			if ( self::actor_can_close( $actor_id, $r ) ) {
				$n++;
			} elseif ( (int) ( $r['assigned_user_id'] ?? 0 ) === $actor_id
				&& self::self_attest_allowed( $r, $actor_id ) ) {
				$n++; // a solo operator's own job awaiting a recorded single-party attestation
			}
		}
		return $n;
	}

	/**
	 * Role-relative inbox bucket for $row from $viewer's perspective:
	 *   present = the viewer's move, now; future = waiting on someone else;
	 *   past    = terminal, or the baton has already passed the viewer.
	 *
	 * An open job goes by its visit: without one it is for whoever may give it a day, with one for whoever does it. Two things
	 * come before that (ZJOB_Job_Stage): the stage of its lead in the CRM, where the business said whose move it is in it; and
	 * the shop, for a job it has finished its part of is for whoever does it, also before it has a day.
	 *
	 * @param bool|null $may_set May this person set the job's time (actor_can_self_schedule()), where a list has asked already.
	 */
	public static function bucket_for( array $row, int $viewer, ?bool $may_set = null ): string {
		$status = (string) ( $row['status'] ?? '' );
		if ( 'done' === $status || 'cancelled' === $status ) {
			return 'past';
		}
		$is_mine = ( (int) ( $row['assigned_user_id'] ?? 0 ) === $viewer );
		if ( 'pending_close' === $status ) {
			if ( self::actor_can_close( $viewer, $row ) ) {
				return 'present';
			}
			// A solo operator whose own job awaits attestation acts now.
			if ( $is_mine && self::self_attest_allowed( $row, $viewer ) ) {
				return 'present';
			}
			return $is_mine ? 'past' : 'future';
		}
		if ( class_exists( 'ZJOB_Job_Stage' ) ) {
			$move = ZJOB_Job_Stage::is_move_of( $row, $viewer );
			if ( null !== $move ) {
				return $move ? 'present' : ( ZJOB_Job_Stage::is_behind( $row, $viewer ) ? 'past' : 'future' );
			}
			if ( $is_mine && ZJOB_Job_Stage::is_ready( $row ) ) {
				return 'present';
			}
		}
		$scheduled = ( (int) ( $row['scheduled_appt_id'] ?? 0 ) > 0 );
		if ( ! $scheduled ) {
			// Whoever may give it a time has the next move: whoever is in charge, and as the business has it whoever does it.
			return ( $may_set ?? self::actor_can_self_schedule( $viewer, $row ) ) ? 'present' : 'future';
		}
		return $is_mine ? 'present' : 'future';
	}

	/* =======================================================================
	 * HELPERS
	 * ======================================================================= */

	/**
	 * Decide whether a finish was on-site.
	 *
	 * The `zdz_job_location_verified` filter decides (return a bool), for a site that
	 * compares the fix with the address. Without it the phone's stated accuracy does
	 * (ZJOB_Rules::gps_accuracy_max_m()). NOTE: that is a check of how good the fix is, not
	 * of where it is: a clean fix far from the site passes it. The theme geocoder
	 * (ZDZ_Media_Geocoder) names the place for display.
	 *
	 * @return array{verified:bool,method:string,place:string}
	 */
	private static function verify_location( array $row, ?float $lat, ?float $lng, ?int $acc ): array {
		// 1) Authoritative binding for a real Service Area / proximity gate.
		$pre = apply_filters( 'zdz_job_location_verified', null, $row, $lat, $lng, $acc );
		$place = '';
		if ( null !== $lat && null !== $lng && class_exists( 'ZDZ_Media_Geocoder' ) ) {
			$resolved = ZDZ_Media_Geocoder::resolve( (float) $lat, (float) $lng );
			if ( is_array( $resolved ) && ! empty( $resolved['label'] ) ) {
				$place = (string) $resolved['label'];
			}
		}
		if ( is_bool( $pre ) ) {
			return [ 'verified' => $pre, 'method' => 'proximity', 'place' => $place ];
		}
		// 2) Fallback: the browser accuracy gate (a quality signal, not a geofence).
		$verified = ( null !== $lat && null !== $lng && null !== $acc && $acc <= self::gps_accuracy_max_m() );
		return [ 'verified' => $verified, 'method' => 'accuracy', 'place' => $place ];
	}

	/** Best-effort audit: the job's own history, then the platform's shared admin-dashboard log + the activity log. */
	private static function audit( int $actor_id, string $action, string $message, array $context = [] ): void {
		if ( class_exists( 'ZJOB_Job_History' ) ) {
			ZJOB_Job_History::write( $actor_id, $action, $context );
		}
		// A Privacy View account's test job is written in neither log: every administrator reads those. Its own history has it.
		$told = ! ( class_exists( 'ZJOB_Project_PV_Test' ) && isset( $context['job_id'] ) && ZJOB_Project_PV_Test::may_be_test_job( [ 'id' => (int) $context['job_id'] ] ) );
		if ( $told && class_exists( '\Zorderz\ZDZ_Admin_Dashboard' )
			&& method_exists( '\Zorderz\ZDZ_Admin_Dashboard', 'log_action' ) ) {
			\Zorderz\ZDZ_Admin_Dashboard::log_action( $actor_id, $action, $message, 'jobs', $context );
		}
		if ( $told && class_exists( 'ZJOB_User_Log' ) && method_exists( 'ZJOB_User_Log', 'log' ) ) {
			ZJOB_User_Log::log( $actor_id, $action, $message, 'jobs', $context );
		}
		/**
		 * The audit seam. Every audited Job change re-broadcasts its context
		 * (which carries 'job_id') so a downstream container can keep its own derived
		 * state fresh. The jobs model never learns who — if anyone — is listening; a
		 * subscriber that throws must never break the Job (subscribers swallow their own
		 * errors). Fires late, after the change is already logged.
		 */
		if ( function_exists( 'do_action' ) ) {
			do_action( 'zjob_job_audited', $context );
		}
	}

	/**
	 * Record a disposition (a drop / refusal / fallback / attestation). Nothing is
	 * silent: the disposition is audited AND fired on `zdz_flow_disposition`.
	 */
	private static function disposition( string $code, int $actor_id, string $message, array $context = [] ): void {
		$context = array_merge( [ 'code' => $code, 'app' => 'jobs' ], $context );
		/**
		 * Fires for every Jobs disposition, for whoever keeps a ledger of them. It is audited below.
		 */
		do_action( 'zdz_flow_disposition', $code, $context, $actor_id );
		self::audit( $actor_id, 'disposition_' . $code, $message, $context );
	}
}
