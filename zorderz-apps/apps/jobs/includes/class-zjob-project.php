<?php
/**
 * Zjob_Project — the Projects container, implemented as the first work_type on the Flow substrate.
 *
 * A Project IS a `work_item` (work_type = 'project') created through Zdz_Flow::create(). It is NOT a
 * new table — it is a thin facade over the committed Flow writer (class-zdz-flow.php). Everything a
 * Project references (its estimate, invoice, appointments, cuts, receipts, surveys, conversations,
 * CRM lead, and its own child jobs) is recorded in the namespaced ref map (Zdz_Flow_Refs), keyed by
 * (system, entity, external_id) — NEVER a bare document number (estimate #12 is not invoice #12).
 *
 * INVARIANTS this class is built around (do not "simplify" any away):
 *   - INV-A — derived status is a MATERIALIZED VIEW. The five-branch derivation is computed by the
 *     `zdz_flow_derive_state` callback and applied ONLY through Zdz_Flow::transition() (via
 *     refresh_status()). There is NO status setter anywhere in this class. Project status is
 *     work_items.state, and Zdz_Flow::transition() is its sole writer.
 *   - human_code (PRJ-YYYY-NNNN) is DISPLAY-ONLY, made from the business's template, never parsed, never
 *     a key. The sayable sequence comes from an atomic per-year counter option; real uniqueness is
 *     the work item's natural_key + the ref UNIQUE(system,entity,external_id). human_code is NOT a
 *     UNIQUE column, so a display collision is harmless (and no code='' poison is possible).
 *   - keys are (system, entity, external_id). extract_doc_ident() refuses a bare number.
 *   - a mint race resolves in the DB: ensure() adopts the winner a Zdz_Flow_Ref_Conflict names.
 *   - bookkeeping does not break the work: the audit-seam subscriber swallows its own exceptions
 *     ("placing a Job in a container is bookkeeping, and bookkeeping does not get to break the work").
 *
 * It registers the ref namespaces every business has; a connector adds its own (a billing provider's
 * estimate or invoice, a CRM's lead) on the same `zdz_work_item_ref_namespaces` filter. The `project`
 * flow definition is a default a site may replace. Nothing is written on activation.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/flow/class-zdz-flow.php';

if ( ! class_exists( 'Zjob_Project' ) ) {

	class Zjob_Project {

		/** The work_type this container lives on. */
		const WORK_TYPE = 'project';

		/** The pinned flow definition version (bumped only on a definition change). */
		const FLOW_VERSION = 1;

		/** The five DERIVED project states (a materialized view of child-job statuses — no setter). */
		const STATES = array( 'open', 'active', 'waiting', 'completed', 'cancelled' );

		/**
		 * What a Project's code starts with. A business changes it on the `zdz_project_code_prefix` filter,
		 * and the whole shape on `zdz_flow_human_code_template`.
		 */
		const CODE_PREFIX_DEFAULT = 'PRJ';

		/**
		 * The GENERIC ref namespaces this container registers, as system => entity. The `entity`
		 * disambiguates document numbers across systems so estimate #12 and invoice #12 never
		 * collide. `job/handoff` is the container's own internal child-linkage namespace. `appointment`
		 * is the visit that does the work, and the only one an install date is read from; `visit` is a
		 * look at the job before it is sold (Zjob_Appointment_Link). Provider-
		 * named namespaces (a billing provider's estimate/invoice, a CRM's lead) are NOT here — their
		 * connector adds them through the same filter.
		 */
		const NAMESPACES = array(
			'estimate'     => 'document',
			'invoice'      => 'document',
			'appointment'  => 'event',
			'visit'        => 'event',
			'cut'          => 'sheet',
			'receipt'      => 'document',
			'survey'       => 'response',
			'conversation' => 'thread',
			'lead'         => 'record',
			'job'          => 'handoff',
			'repair'       => 'record',
			'billing'      => 'estimate', // the billing system's own id of an estimate that is not here yet (ZJOB_Billing_Offers)
		);

		/**
		 * The ONE literal refusal the read path returns for a missing project OR a viewer with no
		 * relationship — a single string so two different responses cannot enumerate ids
		 * (the existence-oracle stays closed).
		 */
		const REFUSAL = 'not_available';

		/* ===================================================================
		 * INIT — register the filters this class owns. Nothing seeds; no DB write.
		 * =================================================================== */

		/**
		 * Hook the ref-namespace enum, the `project` flow definition, and the derived-status callback.
		 * Also subscribe the (out-of-model) audit seams so a new/changed Job joins and refreshes its
		 * Project once the jobs model fires them. Idempotent: safe to call on init and after_setup_theme.
		 */
		public static function init(): void {
			if ( ! function_exists( 'add_filter' ) ) {
				return;
			}
			add_filter( 'zdz_work_item_ref_namespaces', array( __CLASS__, 'register_namespaces' ) );
			add_filter( 'zdz_flow_definitions', array( __CLASS__, 'register_definition' ) );
			add_filter( 'zdz_flow_derive_state', array( __CLASS__, 'derive_state_cb' ), 10, 3 );

			// The Jobs model never learns Projects exist; it fires a seam and this subscriber reacts.
			// (These actions are declared by the jobs model. Subscribing
			// before they fire is a harmless no-op, and keeps the wiring in one place.)
			if ( function_exists( 'add_action' ) ) {
				add_action( 'zjob_handoff_created', array( __CLASS__, 'on_job_changed' ), 10, 1 );
				add_action( 'zjob_job_audited', array( __CLASS__, 'on_job_changed' ), 10, 1 );
				// The estimate is the upstream mint trigger (a quote alone becomes a Project).
				add_action( 'zest_estimate_saved', array( __CLASS__, 'on_estimate_saved' ), 10, 2 );
			}
		}

		/**
		 * Register the ref namespaces every business has. Merges, never replaces, so a connector can
		 * add its own through the same filter.
		 *
		 * @param mixed $list the accumulating namespace list.
		 * @return array
		 */
		public static function register_namespaces( $list ): array {
			$out = is_array( $list ) ? $list : array();
			foreach ( self::NAMESPACES as $system => $entity ) {
				$out[] = $system . '/' . $entity;
			}
			return $out;
		}

		/**
		 * Register the `project` flow definition, unless the site has one.
		 *
		 * The five states are the derived-status set; the five `to_*` transitions each carry a fixed
		 * target and NO `from` (legal from any state), because refresh_status() applies the derivation
		 * by choosing the transition whose target matches the computed status. This is how a
		 * materialized-view status still flows through the sole state writer (INV-A): the committed
		 * substrate reads a transition's target from the definition when one is registered, so a
		 * derived-status work type declares one transition per target rather than a single dynamic one.
		 *
		 * @param mixed $registry work_type => spec.
		 * @return array
		 */
		public static function register_definition( $registry ): array {
			$registry = is_array( $registry ) ? $registry : array();
			if ( isset( $registry[ self::WORK_TYPE ] ) ) {
				return $registry; // already declared: the site's own wins.
			}
			$emit = array( array( 'type' => 'project.status.v1', 'visibility' => 'internal' ) );
			$registry[ self::WORK_TYPE ] = array(
				'work_type'   => self::WORK_TYPE,
				'version'     => self::FLOW_VERSION,
				'states'      => array(
					array( 'id' => 'open', 'initial' => true ),
					array( 'id' => 'active' ),
					array( 'id' => 'waiting' ),
					array( 'id' => 'completed' ),
					array( 'id' => 'cancelled' ),
				),
				'transitions' => array(
					array( 'id' => 'to_open', 'to' => 'open', 'emit' => $emit ),
					array( 'id' => 'to_active', 'to' => 'active', 'emit' => $emit ),
					array( 'id' => 'to_waiting', 'to' => 'waiting', 'emit' => $emit ),
					array( 'id' => 'to_completed', 'to' => 'completed', 'emit' => $emit ),
					array( 'id' => 'to_cancelled', 'to' => 'cancelled', 'emit' => $emit ),
				),
			);
			return $registry;
		}

		/* ===================================================================
		 * DERIVED STATUS — the five-branch materialized view (INV-A).
		 * =================================================================== */

		/**
		 * The `zdz_flow_derive_state` callback. COMPUTES (never writes) the status a project's child
		 * jobs yield. Non-project work types pass through untouched.
		 *
		 * @param string $state current cached state (returned unchanged for non-projects).
		 * @param array  $item  the work_item row.
		 * @param mixed  $def   the resolved definition (unused; the derivation is over children).
		 * @return string
		 */
		public static function derive_state_cb( $state, $item, $def ): string {
			unset( $def );
			if ( ! is_array( $item ) || ( $item['work_type'] ?? '' ) !== self::WORK_TYPE ) {
				return (string) $state;
			}
			return self::status_from_counts( self::counts_for( (string) $item['id'] ) );
		}

		/**
		 * The five-branch derivation, as a pure function of the per-status child-job counts:
		 *   (empty)         -> open        a project with no jobs yet is open, not completed.
		 *   all cancelled   -> cancelled
		 *   all resolved    -> completed   every job is done|cancelled (and not all cancelled).
		 *   any pending     -> waiting     a job sits in pending_close.
		 *   any active      -> active      a job is in_progress.
		 *   else            -> open        (e.g. an untouched or mixed open/done set).
		 *
		 * @param array<string,int> $counts status => count (job statuses).
		 * @return string one of self::STATES.
		 */
		public static function status_from_counts( array $counts ): string {
			$open      = (int) ( $counts['open'] ?? 0 );
			$active    = (int) ( $counts['in_progress'] ?? 0 );
			$pending   = (int) ( $counts['pending_close'] ?? 0 );
			$done      = (int) ( $counts['done'] ?? 0 );
			$cancelled = (int) ( $counts['cancelled'] ?? 0 );
			$total     = $open + $active + $pending + $done + $cancelled;

			if ( $total === 0 ) {
				return 'open';
			}
			if ( $cancelled === $total ) {
				return 'cancelled';
			}
			if ( ( $done + $cancelled ) === $total ) {
				return 'completed';
			}
			if ( $pending > 0 ) {
				return 'waiting';
			}
			if ( $active > 0 ) {
				return 'active';
			}
			return 'open';
		}

		/**
		 * Apply the derived status through the sole state writer (INV-A). Computes the target via the
		 * `zdz_flow_derive_state` callback, then — only if it differs from the cached state — applies
		 * it with the matching `to_<state>` transition. There is no setter: status can change ONLY
		 * here, and only via Zdz_Flow::transition().
		 *
		 * @param string $project_id
		 * @return array|WP_Error|null the transition result, or null when nothing changed / not a project.
		 */
		public static function refresh_status( string $project_id ) {
			$item = self::get_raw( $project_id );
			if ( null === $item || ( $item['work_type'] ?? '' ) !== self::WORK_TYPE ) {
				return null;
			}
			$target = Zdz_Flow::derive_state( $project_id );
			if ( '' === $target || $target === (string) $item['state'] ) {
				return null; // convergent no-op.
			}
			if ( ! in_array( $target, self::STATES, true ) ) {
				return null; // never move to an undeclared state.
			}
			return Zdz_Flow::transition(
				$project_id,
				'to_' . $target,
				array(
					'actor'           => array( 'kind' => 'system', 'id' => null ),
					'reason'          => 'derived status recompute',
					// Deterministic per (item, version, target) so a double-fire is an idempotent replay.
					'idempotency_key' => 'projstatus:' . $project_id . ':' . (int) $item['version'] . ':' . $target,
				)
			);
		}

		/* ===================================================================
		 * CREATE / ENSURE
		 * =================================================================== */

		/**
		 * Find-or-create the Project for an origin document. Idempotent: the natural_key
		 * ("{system}:{id}") dedupes at the Flow layer, and a mint race is resolved in the DB —
		 * a Zdz_Flow_Ref_Conflict names the winner and we adopt it.
		 *
		 * $args:
		 *   origin_system (string, required)  e.g. 'estimate' or 'lead' (a registered namespace).
		 *   origin_id     (string|int, req.)  the origin document id.
		 *   created_by    (int)               the user who originated it (recorded as the genesis actor,
		 *                                      giving the quote author the same REL_RELATED tie a Job gives).
		 *   customer      (array)             optional display block passed through to evidence.
		 *   project_id    (string)            the id a new one gets (ZJOB_Project_PV_Test::make(), which marks it first).
		 *
		 * @return string the project work_item id (ULID), or '' on invalid input / write failure.
		 */
		public static function ensure( array $args ): string {
			$system = sanitize_key( (string) ( $args['origin_system'] ?? $args['system'] ?? '' ) );
			$id_raw = (string) ( $args['origin_id'] ?? $args['external_id'] ?? '' );
			$id_raw = trim( $id_raw );
			if ( '' === $system || '' === $id_raw ) {
				return '';
			}
			$entity = self::entity_for( $system );

			// Fast idempotent path: an existing origin ref already names the project.
			if ( '' !== $entity && class_exists( 'Zdz_Flow_Refs' ) ) {
				$existing = Zdz_Flow_Refs::get( $system, $entity, $id_raw );
				if ( null !== $existing ) {
					return (string) $existing;
				}
			}

			$refs = array();
			if ( '' !== $entity ) {
				$refs[] = array( 'system' => $system, 'entity' => $entity, 'external_id' => $id_raw );
			}

			$created_by = (int) ( $args['created_by'] ?? 0 );
			$actor      = ( $created_by > 0 )
				? array( 'kind' => 'user', 'id' => (string) $created_by )
				: array( 'kind' => 'system', 'id' => null );

			$create_args = array(
				'work_type'      => self::WORK_TYPE,
				'natural_key'    => $system . ':' . $id_raw,
				'human_code_ctx' => array(
					'prefix' => self::code_prefix(),
					'NNNN'   => self::next_seq(),
				),
				'actor'          => $actor,
				'refs'           => $refs,
				'reason'         => 'project ensured for ' . $system,
				'id'             => (string) ( $args['project_id'] ?? '' ),
			);
			if ( isset( $args['customer'] ) && is_array( $args['customer'] ) ) {
				$create_args['evidence'] = array( 'customer' => $args['customer'] );
			}

			try {
				$pid = Zdz_Flow::create( $create_args );
			} catch ( Zdz_Flow_Ref_Conflict $e ) {
				// A concurrent minter already owns the origin ref — adopt the DB-resolved winner.
				return $e->winner();
			}
			return (string) $pid;
		}

		/**
		 * Reverse lookup: the project id that owns an origin document, or '' if none.
		 *
		 * @param string $system
		 * @param string $external_id
		 * @return string
		 */
		public static function find_by_origin( string $system, string $external_id ): string {
			$system = sanitize_key( $system );
			$entity = self::entity_for( $system );
			if ( '' === $entity || ! class_exists( 'Zdz_Flow_Refs' ) ) {
				return '';
			}
			$id = Zdz_Flow_Refs::get( $system, $entity, (string) $external_id );
			return null === $id ? '' : (string) $id;
		}

		/* ===================================================================
		 * READ
		 * =================================================================== */

		/** The raw work_item row (state is the cached materialized view), or null. */
		public static function get_raw( string $project_id ): ?array {
			if ( ! class_exists( 'Zdz_Flow' ) ) {
				return null;
			}
			$row = Zdz_Flow::get( $project_id );
			if ( null === $row || ( $row['work_type'] ?? '' ) !== self::WORK_TYPE ) {
				return null;
			}
			return $row;
		}

		/**
		 * The enriched project (work_item row + derived facets the visibility engine and resolver
		 * read): created_by (the genesis actor), sp_code (empty by default; estimate-minted projects
		 * carry none — created_by is the tie), the participant id set, the escaped customer display
		 * block, and the per-status child counts. Returns null for a non-existent / non-project id.
		 */
		public static function get( string $project_id ): ?array {
			$item = self::get_raw( $project_id );
			if ( null === $item ) {
				return null;
			}
			$item['created_by']   = self::created_by( $project_id );
			$item['sp_code']      = (string) apply_filters( 'zdz_project_sp_code', '', $item );
			$item['participants'] = self::participant_ids( $project_id );
			$item['customer']     = self::customer_block( $project_id );
			$item['counts']       = self::counts_for( $project_id );
			// The same three facts as plain text, for the server's own use: escape them wherever they are printed.
			$facts                     = self::customer_facts( $project_id );
			$item['customer_name']     = $facts['name'];
			$item['customer_business'] = $facts['business'];
			$item['customer_address']  = $facts['address'];
			return $item;
		}

		/**
		 * The user who originated the project = the genesis transition's actor id (when a user).
		 * Read from the append-only log, so it is authoritative and needs no extra column.
		 *
		 * @param string $project_id
		 * @return int
		 */
		public static function created_by( string $project_id ): int {
			if ( ! class_exists( 'Zdz_Flow' ) ) {
				return 0;
			}
			foreach ( Zdz_Flow::history( $project_id ) as $t ) {
				if ( 1 === (int) ( $t['sequence'] ?? 0 ) && 'user' === ( $t['actor_kind'] ?? '' ) ) {
					return (int) ( $t['actor_id'] ?? 0 );
				}
			}
			return 0;
		}

		/**
		 * Everyone "on" the project: the originator + every child job's creator and assignee. Used by
		 * the visibility engine to resolve oversight and relatedness.
		 *
		 * @param string $project_id
		 * @return int[]
		 */
		public static function participant_ids( string $project_id ): array {
			global $wpdb;
			$ids = array();
			$cb  = self::created_by( $project_id );
			if ( $cb > 0 ) {
				$ids[] = $cb;
			}
			$cw = self::child_where( $project_id );
			if ( null !== $cw && isset( $wpdb ) && class_exists( 'ZJOB_DB' ) ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT DISTINCT created_by, assigned_user_id FROM ' . ZJOB_DB::table() . ' WHERE ' . $cw[0],
						$cw[1]
					),
					ARRAY_A
				);
				foreach ( (array) $rows as $r ) {
					if ( (int) $r['created_by'] > 0 ) {
						$ids[] = (int) $r['created_by'];
					}
					if ( (int) $r['assigned_user_id'] > 0 ) {
						$ids[] = (int) $r['assigned_user_id'];
					}
				}
			}
			return array_values( array_unique( $ids ) );
		}

		/**
		 * The child job rows of a project (linked by the stored `job` refs and/or the `estimate` ref).
		 *
		 * @param string $project_id
		 * @return array<int,array>
		 */
		public static function jobs_for( string $project_id ): array {
			global $wpdb;
			$cw = self::child_where( $project_id );
			if ( null === $cw || ! isset( $wpdb ) || ! class_exists( 'ZJOB_DB' ) ) {
				return array();
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . ZJOB_DB::table() . ' WHERE ' . $cw[0] . ' ORDER BY id ASC',
					$cw[1]
				),
				ARRAY_A
			);
			return $rows ?: array();
		}

		/**
		 * Per-status counts of a project's child jobs — ONE GROUP BY, never N+1.
		 *
		 * @param string $project_id
		 * @return array<string,int> keyed by job status (open|in_progress|pending_close|done|cancelled).
		 */
		public static function counts_for( string $project_id ): array {
			global $wpdb;
			$counts = array(
				'open'          => 0,
				'in_progress'   => 0,
				'pending_close' => 0,
				'done'          => 0,
				'cancelled'     => 0,
			);
			$cw = self::child_where( $project_id );
			if ( null === $cw || ! isset( $wpdb ) || ! class_exists( 'ZJOB_DB' ) ) {
				return $counts;
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT status, COUNT(*) AS c FROM ' . ZJOB_DB::table() . ' WHERE ' . $cw[0] . ' GROUP BY status',
					$cw[1]
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $r ) {
				$s = (string) $r['status'];
				if ( isset( $counts[ $s ] ) ) {
					$counts[ $s ] = (int) $r['c'];
				}
			}
			return $counts;
		}

		/**
		 * List the projects a viewer may see, SCOPED IN SQL via ZJOB_Scope.
		 *
		 * The hard invariant (ZJOB_Scope): SEE-ALL (null predicate) and SEE-NONE ('1=0') are DISTINCT
		 * and never interchangeable. We branch on is_none()/is_all() explicitly so a deny is never
		 * collapsed into an accidental see-all. A project is visible when the viewer can see one of its
		 * child jobs (the same role-relative rule the jobs list uses) OR the viewer originated it.
		 *
		 * With `reading` set, a viewer holding the reading grant (`view_team_projects`, see
		 * Zjob_Project_Visibility::sees_all_basic()) is listed every Project, as the detail gate lets
		 * them open it. Callers choosing a Project to ACT on leave `reading` unset.
		 *
		 * With `confirmed` set, the Projects the viewer is confirmed on (a live row in ZJOB_Project_People,
		 * any step) are listed too, as the detail gate lets them read those. Only for a list people read.
		 *
		 * With `only` given (a list of Project ids, which may be empty), nothing else is listed. With `mine` set, only what is
		 * the viewer's own: they made it, made or work one of its jobs, or are confirmed on it; or it is one of `steps` (the
		 * Projects they own an open step of, ZJOB_My_Next::step_project_ids()). Both narrow what the rules above allow and open
		 * nothing.
		 *
		 * @param int   $viewer WP user id.
		 * @param array $args   { status?: one of self::STATES, limit?: int, reading?: bool, confirmed?: bool, only?: string[], mine?: bool, steps?: string[] }.
		 * @return array<int,array> work_item rows.
		 */
		public static function list_for( int $viewer, array $args = array() ): array {
			global $wpdb;
			$rule = self::list_where( $viewer, $args );
			if ( null === $rule ) {
				return array();
			}
			list( $cond, $params ) = $rule;
			$wi    = Zdz_Flow_DB::work_items();
			$limit = isset( $args['limit'] ) ? max( 1, min( 500, (int) $args['limit'] ) ) : 200;
			$sort  = isset( $args['sort'] ) ? sanitize_key( (string) $args['sort'] ) : 'recent';

			// Two lists over ONE query: QUEUE (sort=signal, "needs a look") LEFT JOINs the cached
			// facet and orders by the ranking signal; BOOK (default) orders by recency. The facet is
			// a separate table so a missing/never-computed signal COALESCEs to 0 (never hides a row).
			if ( 'signal' === $sort && class_exists( 'Zjob_Project_Signal' ) ) {
				$sig = Zjob_Project_Signal::table();
				$sql = "SELECT wi.* FROM {$wi} wi LEFT JOIN {$sig} sig ON sig.project_id = wi.id WHERE "
					. $cond
					. ' ORDER BY COALESCE(sig.`signal`, 0) DESC, wi.created_at DESC LIMIT ' . $limit;
			} else {
				$sql = "SELECT wi.* FROM {$wi} wi WHERE " . $cond . ' ORDER BY wi.created_at DESC LIMIT ' . $limit;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
			return $rows ?: array();
		}

		/** Only what looks like a Project id, each once. @return string[] */
		private static function ids_in( $list ): array {
			return array_values( array_unique( array_filter( (array) $list, static function ( $id ) {
				return is_string( $id ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $id );
			} ) ) );
		}

		/** ' IN ( … )' with a placeholder for each id. */
		private static function among( array $ids ): string {
			return ' IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')';
		}

		/**
		 * The rule of who is listed what, as a WHERE over the work items (alias `wi`) and its values: list_for()'s, for every
		 * other question about the same Projects (how many, which page, which match some words). Null: nothing is listed.
		 *
		 * @param array $args list_for()'s, without sort and limit
		 * @return array{0:string,1:array}|null
		 */
		public static function list_where( int $viewer, array $args = array() ): ?array {
			global $wpdb;
			if ( $viewer <= 0 || ! class_exists( 'ZJOB_Scope' ) || ! class_exists( 'Zdz_Flow_DB' ) || ! isset( $wpdb ) ) {
				return null;
			}
			$scope = ZJOB_Scope::for_actor( $viewer );

			// SEE-NONE is a deny — zero rows, deliberately. NEVER fall through to see-all.
			if ( $scope->is_none() ) {
				return null;
			}

			$where  = array( 'wi.work_type = %s', 'wi.tenant_id = %d' );
			$params = array( self::WORK_TYPE, Zdz_Flow_DB::tenant_id() );

			$status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
			if ( '' !== $status && in_array( $status, self::STATES, true ) ) {
				$where[]  = 'wi.state = %s';
				$params[] = $status;
			}

			if ( isset( $args['only'] ) ) {
				$only = self::ids_in( $args['only'] );
				if ( ! $only ) {
					return null;
				}
				$where[] = 'wi.id' . self::among( $only );
				$params  = array_merge( $params, $only );
			}

			$people = class_exists( 'ZJOB_Project_People' ) && ZJOB_Project_People::ready() ? ZJOB_Project_People::table() : '';
			if ( ! empty( $args['mine'] ) ) {
				$arms   = array( self::with_jobs( 'j.created_by = ' . $viewer . ' OR j.assigned_user_id = ' . $viewer ), self::made_by( 1 ) );
				$values = array( $viewer );
				if ( '' !== $people ) {
					$arms[]   = "wi.id IN ( SELECT pp.project_id FROM {$people} pp WHERE pp.ended_at IS NULL AND pp.user_id = %d )";
					$values[] = $viewer;
				}
				$steps = self::ids_in( $args['steps'] ?? array() );
				if ( $steps ) {
					$arms[] = 'wi.id' . self::among( $steps );
					$values = array_merge( $values, $steps );
				}
				$where[] = '( ' . implode( ' OR ', $arms ) . ' )';
				$params  = array_merge( $params, $values );
			}

			$reads_all = ! empty( $args['reading'] ) && class_exists( 'Zjob_Project_Visibility' )
				&& Zjob_Project_Visibility::sees_all_basic( $viewer );
			if ( ! $scope->is_all() && ! $reads_all ) { // SEE-ALL adds no ownership clause
				// SEE-SOME: apply the scope predicate IN SQL over the child jobs, plus a creator arm.
				$uids = $scope->visible_user_ids();
				if ( empty( $uids ) ) {
					return null; // a subset that references no ids is a deny, not a see-all.
				}
				$pred = $scope->sql_predicate(
					array( 'created_by' => 'j.created_by', 'assignee' => 'j.assigned_user_id' )
				);
				if ( null === $pred ) {
					return null; // impossible in a subset, but fail-closed rather than widen.
				}
				// The scope predicate inlines integer ids only (ZJOB_Scope guarantees), so it carries
				// no bound params — safe to concatenate. The creator arm binds the same id set.
				$arms   = array( self::with_jobs( $pred ), self::made_by( count( $uids ) ) );
				$params = array_merge( $params, $uids );
				// The Projects the viewer is confirmed on, for a list people read (the detail's read gate agrees).
				if ( ! empty( $args['confirmed'] ) && '' !== $people ) {
					$arms[]   = "wi.id IN ( SELECT pp.project_id FROM {$people} pp WHERE pp.ended_at IS NULL AND pp.user_id = %d )";
					$params[] = $viewer;
				}
				// ... and the Projects of their teams, where the business lets a team open them all.
				$of_teams = ! empty( $args['confirmed'] ) && class_exists( 'ZJOB_Part_Teams' ) ? self::ids_in( ZJOB_Part_Teams::seen_ids( $viewer ) ) : array();
				if ( $of_teams ) {
					$arms[] = 'wi.id' . self::among( $of_teams );
					$params = array_merge( $params, $of_teams );
				}
				$where[] = '( ' . implode( ' OR ', $arms ) . ' )';
			}
			// A test Project of a Privacy View account is the two's alone, whatever the rules above allow ('' when there is none).
			return array( implode( ' AND ', $where ) . ( class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::sql( $viewer ) : '' ), $params );
		}

		/**
		 * "The Project has a job that …", $pred being about the job `j`. Each way a job hangs on a Project is a question of its
		 * own, asked from the job's side by the index on what a reference points at: with both in one join a long history of
		 * jobs would be compared with every reference there is.
		 */
		private static function with_jobs( string $pred ): string {
			$refs = Zdz_Flow_DB::refs();
			$jobs = ZJOB_DB::table();
			return "wi.id IN ( SELECT r.work_item_id FROM {$jobs} j JOIN {$refs} r ON r.`system` = 'job' AND r.entity = 'handoff' AND r.external_id = CONCAT( j.id, '' ) WHERE {$pred} )"
				. " OR wi.id IN ( SELECT r.work_item_id FROM {$jobs} j JOIN {$refs} r ON r.`system` = 'estimate' AND r.entity = 'document' AND r.external_id = CONCAT( j.estimate_id, '' ) WHERE j.estimate_id > 0 AND ( {$pred} ) )";
		}

		/** "Somebody of these made the Project", with a %d for each of $n people. */
		private static function made_by( int $n ): string {
			return 'wi.id IN ( SELECT t.work_item_id FROM ' . Zdz_Flow_DB::transitions() . " t WHERE t.sequence = 1 AND t.actor_kind = 'user' AND t.actor_id IN (" . implode( ',', array_fill( 0, $n, '%d' ) ) . ') )';
		}

		/* ===================================================================
		 * ATTACH — a Job joins its Project (idempotent; via the ref map).
		 * =================================================================== */

		/**
		 * Attach a job to a project by recording the `job/handoff` ref. Idempotent: Zdz_Flow_Refs::put
		 * returns true on first record and on re-record. A job already owned by a DIFFERENT project is
		 * NOT stolen — the conflict is swallowed (bookkeeping does not break the work).
		 *
		 * @param string $project_id
		 * @param int    $job_id
		 * @return bool true when the job is attached to this project.
		 */
		public static function attach_job( string $project_id, int $job_id ): bool {
			if ( ! class_exists( 'Zdz_Ulid' ) || ! Zdz_Ulid::is_valid( $project_id ) || $job_id <= 0 ) {
				return false;
			}
			try {
				return Zdz_Flow_Refs::put( $project_id, 'job', 'handoff', (string) $job_id );
			} catch ( Zdz_Flow_Ref_Conflict $e ) {
				return false; // already in another container — do not steal.
			} catch ( \Throwable $e ) {
				return false; // swallow — attaching is bookkeeping.
			}
		}

		/**
		 * The audit-seam subscriber: a new/changed Job ensures its Project (from the job's estimate),
		 * joins it, and refreshes the derived status. Swallows ALL of its own exceptions — placing a
		 * Job in a container must never break the Job. The jobs model never learns Projects exist.
		 *
		 * @param int|array $job_ref a job id, or a context array carrying job_id.
		 */
		public static function on_job_changed( $job_ref ): void {
			try {
				$job_id = is_array( $job_ref ) ? (int) ( $job_ref['job_id'] ?? 0 ) : (int) $job_ref;
				if ( $job_id <= 0 || ! class_exists( 'ZJOB_Jobs' ) ) {
					return;
				}
				$job = ZJOB_Jobs::get( $job_id );
				if ( ! is_array( $job ) ) {
					return;
				}
				$estimate_id = (int) ( $job['estimate_id'] ?? 0 );
				if ( $estimate_id <= 0 ) {
					return; // only a job of an estimate gets a Project here
				}
				// ONE mint door: estimate-keyed minting always routes through ensure_for_estimate
				// (advisory lock over the DB-resolved retreat + created_by carry), never a bare ensure().
				$pid = self::ensure_for_estimate( $estimate_id );
				if ( '' === $pid ) {
					return;
				}
				self::attach_job( $pid, $job_id );
				self::refresh_status( $pid );
			} catch ( \Throwable $e ) {
				// bookkeeping does not get to break the work.
				return;
			}
		}

		/* ===================================================================
		 * EVERY ESTIMATE IS A PROJECT (upstream mint + floor + signal).
		 * The estimate is the mint trigger: a quote alone becomes a Project
		 * (usually zero jobs), so Projects is a pre-sale holistic view. ONE mint
		 * door, an advisory lock OVER the DB-resolved retreat (the ref UNIQUE is
		 * the real guarantee), a converging floor drained by a budgeted sweep,
		 * and a ranking signal cached on its OWN clock. No external/CRM call ever
		 * touches this path.
		 * =================================================================== */

		/** Option holding the estimate id floor (id >= floor is a mint candidate forever). */
		const FLOOR_OPTION = 'zdz_project_est_floor';

		/** Seed window: the floor is the id of the Nth-most-recent estimate at seed time. */
		const FLOOR_SEED_WINDOW = 50;

		/**
		 * THE ONE ESTIMATE MINT DOOR. Find-or-create the Project for an estimate, carrying the
		 * quote author's id so the writer gets the same REL_RELATED tie a job assignee gets.
		 * Idempotent and race-safe: an advisory lock narrows the window; the ref UNIQUE +
		 * Zdz_Flow_Ref_Conflict retreat inside ensure() is the ACTUAL guarantee (two minters
		 * yield one Project; the loser adopts the winner's id). No sp_code is carried — a 4-letter
		 * first name is not an initials code (the "DAVE" false-match), so created_by only.
		 *
		 * A test estimate of a Privacy View account gets no ordinary Project, which every administrator and the shop would
		 * see: ZJOB_Project_PV_Test makes its test Project, or says why there is none now (the sweep asks again).
		 *
		 * @param int $estimate_id
		 * @return string project id, or '' on invalid input / write failure / a test estimate.
		 */
		public static function ensure_for_estimate( int $estimate_id ): string {
			$estimate_id = (int) $estimate_id;
			if ( $estimate_id <= 0 || self::leaves_out( $estimate_id ) ) {
				return '';
			}
			$entity = self::entity_for( 'estimate' );

			// Fast idempotent path: an existing origin ref already names the project (no lock needed).
			if ( class_exists( 'Zdz_Flow_Refs' ) ) {
				$existing = Zdz_Flow_Refs::get( 'estimate', $entity, (string) $estimate_id );
				if ( null !== $existing ) {
					return self::holds( (string) $existing, $estimate_id ) ? (string) $existing : '';
				}
			}
			$test = class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::for_new_project( $estimate_id, $why ) : 0;
			if ( $test < 0 ) {
				ZJOB_Project_PV_Test::say_once( 'new-' . $estimate_id . $why, sprintf( 'Zorderz Jobs: no Project is made of test estimate row %d: %s.', $estimate_id, $why ) );
				return '';
			}
			$created_by = $test > 0 ? $test : self::estimate_created_by( $estimate_id );

			// Advisory lock over the mint window — a courtesy that reduces wasted inserts; the ref
			// UNIQUE is what actually prevents a duplicate. Proceed even if the lock is unavailable.
			$lock = 'zjobprj:estimate:' . $estimate_id;
			$held = self::mint_lock( $lock );
			try {
				// Re-check under the lock (another worker may have minted while we waited).
				if ( $held && class_exists( 'Zdz_Flow_Refs' ) ) {
					$again = Zdz_Flow_Refs::get( 'estimate', $entity, (string) $estimate_id );
					if ( null !== $again ) {
						return self::holds( (string) $again, $estimate_id ) ? (string) $again : '';
					}
				}
				if ( $test > 0 ) {
					return ZJOB_Project_PV_Test::make( $estimate_id, $test );
				}
				// One made from the billing system's copy before its estimate was here has waited for it.
				$waiting = class_exists( 'ZJOB_Billing_Offers' ) ? ZJOB_Billing_Offers::waiting_for( $estimate_id ) : '';
				if ( '' !== $waiting && ZJOB_Project_Refs::put( $waiting, 'estimate', (string) $estimate_id ) ) {
					return $waiting;
				}
				return self::ensure(
					array(
						'origin_system' => 'estimate',
						'origin_id'     => $estimate_id,
						'created_by'    => $created_by,
					)
				);
			} finally {
				if ( $held ) {
					self::mint_unlock( $lock );
				}
			}
		}

		/** Do this Project and this estimate belong together (ZJOB_Project_PV_Test::pair_ok())? */
		private static function holds( string $project_id, int $estimate_id ): bool {
			return ! class_exists( 'ZJOB_Project_PV_Test' ) || ZJOB_Project_PV_Test::pair_ok( $project_id, $estimate_id );
		}

		/** Has this app no part for test Projects that says it is ready? Then the Estimates app's test estimates are left alone here. */
		private static function leaves_tests_out(): bool {
			$ready = is_callable( array( 'ZJOB_Project_PV_Test', 'ready' ) ) && ZJOB_Project_PV_Test::ready();
			return ! $ready && is_callable( array( 'ZEST_Privacy_View', 'may_be_test' ) );
		}

		/**
		 * Is this a test estimate that neither a Project nor a job is made of (leaves_tests_out())? Yes also while it cannot
		 * be told.
		 */
		public static function leaves_out( int $estimate_id ): bool {
			return $estimate_id > 0 && self::leaves_tests_out() && ZEST_Privacy_View::may_be_test( array( 'id' => $estimate_id ) );
		}

		/**
		 * The subscriber for a saved estimate (the seam the estimate app fires).
		 * Swallows its own errors: minting a Project must never break the estimate save.
		 *
		 * @param int|array $estimate_id an estimate id, or a context array carrying id/estimate_id.
		 * @param array     $context     unused; present for the 2-arg action signature.
		 */
		public static function on_estimate_saved( $estimate_id, $context = array() ): void {
			unset( $context );
			try {
				$eid = is_array( $estimate_id )
					? (int) ( $estimate_id['id'] ?? $estimate_id['estimate_id'] ?? 0 )
					: (int) $estimate_id;
				if ( $eid <= 0 ) {
					return;
				}
				self::ensure_for_estimate( $eid );
			} catch ( \Throwable $e ) {
				return;
			}
		}

		/* ------------------------------------------------------------------ *
		 * FLOOR + CANDIDATE SOURCE (drained by the budgeted sweep).
		 * ------------------------------------------------------------------ */

		/**
		 * Seed the estimate floor ONCE: the id of the Nth-most-recent estimate at seed time. Every
		 * estimate with id >= floor is a mint candidate FOREVER (the sweep works through them); older
		 * estimates are intentionally out of scope (a FLOOR, not an unbounded backfill). Idempotent.
		 *
		 * @return int the floor.
		 */
		public static function seed_estimate_floor(): int {
			$existing = get_option( self::FLOOR_OPTION, null );
			if ( null !== $existing && '' !== $existing ) {
				return max( 1, (int) $existing );
			}
			global $wpdb;
			$floor = 0;
			if ( isset( $wpdb ) && class_exists( 'ZEST_DB' ) && method_exists( 'ZEST_DB', 'estimates_table' ) ) {
				$table = ZEST_DB::estimates_table();
				// The id of the Nth-most-recent estimate = MIN(id) over the N newest.
				$floor = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT MIN(id) FROM ( SELECT id FROM {$table} ORDER BY id DESC LIMIT %d ) t",
						self::FLOOR_SEED_WINDOW
					)
				);
			}
			if ( $floor < 1 ) {
				$floor = 1; // an empty table floors at 1 — every future estimate qualifies.
			}
			add_option( self::FLOOR_OPTION, (string) $floor, '', 'no' );
			return $floor;
		}

		/** The current floor (seeds on first read). */
		public static function estimate_floor(): int {
			$v = get_option( self::FLOOR_OPTION, null );
			if ( null === $v || '' === $v ) {
				return self::seed_estimate_floor();
			}
			return max( 1, (int) $v );
		}

		/**
		 * The mint-candidate estimate ids: id >= floor AND no project ref yet. Uses NOT EXISTS so an
		 * already-minted estimate LEAVES the candidate set — the batch limit bounds CANDIDATES, not
		 * scanned rows, so the sweep never starves behind a page of already-done estimates.
		 *
		 * @param int $limit
		 * @return int[] estimate ids needing a project.
		 */
		public static function unminted_estimate_ids( int $limit ): array {
			global $wpdb;
			$limit = max( 1, min( 500, (int) $limit ) );
			if ( ! isset( $wpdb ) || ! class_exists( 'ZEST_DB' ) || ! class_exists( 'Zdz_Flow_DB' )
				|| ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
				return array();
			}
			$est   = ZEST_DB::estimates_table();
			$refs  = Zdz_Flow_DB::refs();
			$floor = self::estimate_floor();
			$ent   = self::entity_for( 'estimate' );
			$real  = is_callable( array( 'ZEST_Privacy_View', 'real_sql' ) ) ? ZEST_Privacy_View::real_sql( 'e.' ) : ''; // tests have a window of their own (ZJOB_Project_PV_Test::unminted()): one that waits is never in an ordinary one's way.
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $est is the Estimates app's own table name, $real one of its two fixed texts.
					"SELECT e.id FROM {$est} e WHERE e.id >= %d{$real}
					   AND NOT EXISTS (
					       SELECT 1 FROM {$refs} r
					       WHERE r.`system` = 'estimate' AND r.entity = %s AND r.external_id = CONCAT( e.id, '' )
					   )
					 ORDER BY e.id ASC
					 LIMIT %d",
					$floor,
					$ent,
					$limit
				)
			);
			return array_map( 'intval', (array) $ids );
		}

		/* ------------------------------------------------------------------ *
		 * ADVISORY MINT LOCK (over the DB-resolved retreat).
		 * ------------------------------------------------------------------ */

		/**
		 * Acquire an advisory mint lock (MySQL GET_LOCK). Returns true ONLY when acquired. A false is
		 * not a failure — the caller proceeds and relies on the ref UNIQUE + conflict retreat.
		 */
		private static function mint_lock( string $key ): bool {
			global $wpdb;
			if ( ! isset( $wpdb ) ) {
				return false;
			}
			$name = substr( 'zjobprj_' . md5( $key ), 0, 64 ); // GET_LOCK names cap at 64 chars.
			$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 2 ) );
			return '1' === (string) $got;
		}

		/**
		 * Who made the estimate: its row's created_by, carried onto the Project it mints as its originator.
		 * 0 when the Estimates app is not here, the row is gone or nobody is recorded: the Project is then
		 * made with no originator, as a Project from any other system is.
		 *
		 * @param int $estimate_id
		 * @return int a user id, or 0.
		 */
		private static function estimate_created_by( int $estimate_id ): int {
			global $wpdb;
			if ( $estimate_id <= 0 || ! isset( $wpdb ) || ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
				return 0;
			}
			$table = ZEST_DB::estimates_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the Estimates app's own constant name.
			$by = $wpdb->get_var( $wpdb->prepare( "SELECT created_by FROM {$table} WHERE id = %d", $estimate_id ) );
			return max( 0, (int) $by );
		}

		/** Release the advisory mint lock. Idempotent / harmless if not held. */
		private static function mint_unlock( string $key ): void {
			global $wpdb;
			if ( ! isset( $wpdb ) ) {
				return;
			}
			$name = substr( 'zjobprj_' . md5( $key ), 0, 64 );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}

		/* ------------------------------------------------------------------ *
		 * THE RANKING SIGNAL — derived + cached, on its OWN clock.
		 * ------------------------------------------------------------------ */

		/**
		 * What puts a Project high in the list, and how much each thing weighs (a business sets its own on
		 * `zdz_project_signal_weights`). Each term has its LABEL — a term with no label is a rank with no
		 * explanation. `weight` is per-unit; `cap` bounds a count term's contribution; a boolean term has
		 * cap = weight. All int (no injection, no overflow).
		 *
		 * @return array<string,array{weight:int,cap:int,label:string}>
		 */
		public static function signal_weights(): array {
			$defaults = array(
				'has_work'        => array( 'weight' => 40, 'cap' => 40, 'label' => 'Has active work' ),
				'scheduled'       => array( 'weight' => 25, 'cap' => 25, 'label' => 'Scheduled' ),
				'in_progress'     => array( 'weight' => 20, 'cap' => 40, 'label' => 'Work in progress' ),
				'pending_close'   => array( 'weight' => 18, 'cap' => 36, 'label' => 'Awaiting close sign-off' ),
				'stalled'         => array( 'weight' => 16, 'cap' => 16, 'label' => 'Open but stalled' ),
				'accepted'        => array( 'weight' => 15, 'cap' => 15, 'label' => 'Quote accepted' ),
				'invoiced'        => array( 'weight' => 12, 'cap' => 12, 'label' => 'Invoiced' ),
				'recent_activity' => array( 'weight' => 10, 'cap' => 10, 'label' => 'Touched recently' ),
				'open_work'       => array( 'weight' => 8,  'cap' => 24, 'label' => 'Open work items' ),
				'has_customer'    => array( 'weight' => 6,  'cap' => 6,  'label' => 'Customer on file' ),
				'photos'          => array( 'weight' => 3,  'cap' => 30, 'label' => 'Field photos on file' ),
				'notes'           => array( 'weight' => 2,  'cap' => 12, 'label' => 'Notes on file' ),
			);
			$w = apply_filters( 'zdz_project_signal_weights', $defaults );
			return is_array( $w ) ? $w : $defaults;
		}

		/**
		 * COMPUTE (never write) the ranking signal: a sum of capped integer terms, each labeled.
		 * Pure internal reads only — no external/CRM call. Fail-safe:
		 * a missing subsystem contributes 0, never an error. Photos/notes are only counted when the
		 * project has jobs (the common quote-only project stays cheap).
		 *
		 * @param string $project_id
		 * @return array{signal:int,reasons:array<int,array{key:string,label:string,points:int}>}
		 */
		public static function compute_signal( string $project_id ): array {
			$reasons = array();
			$weights = self::signal_weights();
			$counts  = self::counts_for( $project_id );

			$has_work = ( (int) $counts['open'] + (int) $counts['in_progress'] + (int) $counts['pending_close'] + (int) $counts['done'] ) > 0;
			$bill     = self::billing_flags( $project_id );

			$facts = array(
				'has_work'        => $has_work ? 1 : 0,
				'scheduled'       => self::count_scheduled_jobs( $project_id ),
				'in_progress'     => (int) $counts['in_progress'],
				'pending_close'   => (int) $counts['pending_close'],
				'stalled'         => self::is_stalled( $project_id, $counts ) ? 1 : 0,
				'accepted'        => ! empty( $bill['accepted'] ) ? 1 : 0,
				'invoiced'        => ! empty( $bill['invoiced'] ) ? 1 : 0,
				'recent_activity' => self::touched_recently( $project_id ) ? 1 : 0,
				'open_work'       => (int) $counts['open'],
				'has_customer'    => self::has_customer_block( $project_id ) ? 1 : 0,
				'photos'          => $has_work ? self::count_project_photos( $project_id ) : 0,
				'notes'           => $has_work ? self::count_project_notes( $project_id ) : 0,
			);

			$total = 0;
			foreach ( $weights as $key => $spec ) {
				if ( ! is_array( $spec ) ) {
					continue;
				}
				$weight = (int) ( $spec['weight'] ?? 0 );
				$cap    = (int) ( $spec['cap'] ?? $weight );
				$label  = (string) ( $spec['label'] ?? $key );
				$count  = (int) ( $facts[ $key ] ?? 0 );
				if ( $count <= 0 || $weight <= 0 ) {
					continue;
				}
				$points = min( $count * $weight, max( $weight, $cap ) );
				if ( $points <= 0 ) {
					continue;
				}
				$total    += $points;
				$reasons[] = array( 'key' => (string) $key, 'label' => $label, 'points' => (int) $points );
			}
			// Descending by contribution so the reasons read as "why it ranks".
			usort(
				$reasons,
				static function ( $a, $b ) {
					return (int) $b['points'] <=> (int) $a['points'];
				}
			);
			return array( 'signal' => (int) $total, 'reasons' => $reasons );
		}

		/**
		 * Recompute AND cache the signal, stamping the signal's OWN clock (never the work item's).
		 * Returns the new signal. This is the only writer of the signal facet.
		 *
		 * @param string $project_id
		 * @return int
		 */
		public static function refresh_signal( string $project_id ): int {
			if ( ! class_exists( 'Zjob_Project_Signal' ) ) {
				return 0;
			}
			$item = self::get_raw( $project_id );
			if ( ! is_array( $item ) || ( $item['work_type'] ?? '' ) !== self::WORK_TYPE ) {
				return 0;
			}
			$c = self::compute_signal( $project_id );
			Zjob_Project_Signal::put( $project_id, (int) $c['signal'], (array) $c['reasons'] );
			return (int) $c['signal'];
		}

		/**
		 * The labeled breakdown behind a project's cached rank (for a "why is this near the top?" UI).
		 *
		 * @param string $project_id
		 * @return array<int,array{key:string,label:string,points:int}>
		 */
		public static function signal_reasons( string $project_id ): array {
			if ( ! class_exists( 'Zjob_Project_Signal' ) ) {
				return array();
			}
			$f = Zjob_Project_Signal::get( $project_id );
			return is_array( $f ) ? (array) ( $f['reasons'] ?? array() ) : array();
		}

		/**
		 * How far the estimate of a Project WITHOUT JOBS got (0 = Quoted, also when it is not known …
		 * 6 = Invoiced), in the business's words on `zdz_project_quoted_status_map`. Reads the
		 * estimate's own row (internal join) — never a payment provider.
		 *
		 * @param string $project_id
		 * @return array{code:int,label:string}
		 */
		public static function quoted_status( string $project_id ): array {
			$map = apply_filters(
				'zdz_project_quoted_status_map',
				array(
					0 => 'Quoted',
					1 => 'Sent',
					2 => 'Viewed',
					3 => 'Accepted',
					4 => 'Scheduled',
					5 => 'In progress',
					6 => 'Invoiced',
				)
			);
			$eid = self::origin_estimate_id( $project_id );
			$code = 0;
			if ( $eid > 0 ) {
				$flags = self::billing_flags( $project_id );
				if ( ! empty( $flags['invoiced'] ) ) {
					$code = 6;
				} elseif ( ! empty( $flags['accepted'] ) ) {
					$code = 3;
				}
			}
			$label = ( is_array( $map ) && isset( $map[ $code ] ) ) ? (string) $map[ $code ] : 'Quoted';
			return array( 'code' => (int) $code, 'label' => $label );
		}

		/* ------------------------------------------------------------------ *
		 * SIGNAL FACT READERS — all cheap, all fail-safe (missing subsystem => 0).
		 * ------------------------------------------------------------------ */

		/** Child jobs with a scheduled appointment. */
		private static function count_scheduled_jobs( string $project_id ): int {
			global $wpdb;
			$cw = self::child_where( $project_id );
			if ( null === $cw || ! isset( $wpdb ) || ! class_exists( 'ZJOB_DB' ) ) {
				return 0;
			}
			$n = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM ' . ZJOB_DB::table() . ' WHERE ' . $cw[0] . ' AND scheduled_appt_id > 0',
					$cw[1]
				)
			);
			return (int) $n;
		}

		/** Total notes across the project's child jobs (all tiers; a count discloses nothing). */
		private static function count_project_notes( string $project_id ): int {
			if ( ! class_exists( 'ZJOB_Notes' ) || ! method_exists( 'ZJOB_Notes', 'counts_for' ) ) {
				return 0;
			}
			$ids = self::child_job_ids( $project_id );
			if ( empty( $ids ) ) {
				return 0;
			}
			return (int) array_sum( ZJOB_Notes::counts_for( $ids ) );
		}

		/** Total confirmed photos across the project's child jobs. */
		private static function count_project_photos( string $project_id ): int {
			$jobs = self::jobs_for( $project_id );
			return empty( $jobs ) ? 0 : self::photos_on( $jobs );
		}

		/**
		 * How many photos are on these jobs: the kept links (ZJOB_Media) or, while older photos are still being listed
		 * there, what the finish photos and uploads say themselves, whichever is more.
		 */
		private static function photos_on( array $jobs ): int {
			$kept = class_exists( 'ZJOB_Media' ) ? (int) array_sum( array_column( ZJOB_Media::counts_for( array_column( $jobs, 'id' ) ), 'confirmed' ) ) : 0;
			$told = class_exists( 'ZJOB_Photos' ) && method_exists( 'ZJOB_Photos', 'counts_for' ) ? (int) array_sum( ZJOB_Photos::counts_for( $jobs ) ) : 0;
			return max( $kept, $told );
		}

		/** The project's child job ids (ints). */
		private static function child_job_ids( string $project_id ): array {
			$ids = array();
			foreach ( (array) self::jobs_for( $project_id ) as $j ) {
				$id = (int) ( $j['id'] ?? 0 );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
			return $ids;
		}

		/** True when the project's state changed within the last 7 days (recency, not creation). */
		private static function touched_recently( string $project_id ): bool {
			$item = self::get_raw( $project_id );
			if ( ! is_array( $item ) ) {
				return false;
			}
			$ts   = strtotime( (string) ( $item['state_since'] ?? $item['created_at'] ?? '' ) );
			$week = defined( 'DAY_IN_SECONDS' ) ? 7 * DAY_IN_SECONDS : 604800;
			return $ts > 0 && ( time() - $ts ) <= $week;
		}

		/** True when the project has open work but has not moved in 14 days (needs a look). */
		private static function is_stalled( string $project_id, array $counts ): bool {
			$open = (int) $counts['open'] + (int) $counts['in_progress'] + (int) $counts['pending_close'];
			if ( $open <= 0 ) {
				return false;
			}
			$item = self::get_raw( $project_id );
			if ( ! is_array( $item ) ) {
				return false;
			}
			$ts    = strtotime( (string) ( $item['state_since'] ?? '' ) );
			$two_w = defined( 'DAY_IN_SECONDS' ) ? 14 * DAY_IN_SECONDS : 1209600;
			return $ts > 0 && ( time() - $ts ) > $two_w;
		}

		/** True when a customer display block resolves for the project. */
		private static function has_customer_block( string $project_id ): bool {
			$block = self::customer_block( $project_id );
			return is_array( $block ) && ! empty( $block );
		}

		/** The estimate id that originated this project (0 if none). Internal ref read. */
		private static function origin_estimate_id( string $project_id ): int {
			if ( ! class_exists( 'Zdz_Flow_Refs' ) || ! method_exists( 'Zdz_Flow_Refs', 'for' ) ) {
				return 0;
			}
			foreach ( (array) Zdz_Flow_Refs::for( $project_id, 'estimate' ) as $r ) {
				$ext = (int) ( $r['external_id'] ?? 0 );
				if ( $ext > 0 ) {
					return self::holds( $project_id, $ext ) ? $ext : 0; // what is not its own test's estimate is not read for it
				}
			}
			return 0;
		}

		/** The words an estimate's row carries once the customer has said yes. */
		const ACCEPTED = array( 'accepted', 'won', 'converted', 'approved' );

		/**
		 * Which estimates each of these Projects holds: [ project id => estimate row ids, the first recorded first ].
		 * Null when it could not be read.
		 *
		 * @param string[] $project_ids
		 */
		public static function estimates_of( array $project_ids ): ?array {
			global $wpdb;
			$ids = self::ids_in( array_map( 'strval', $project_ids ) );
			if ( ! $ids || ! class_exists( 'Zdz_Flow_DB' ) || ! class_exists( 'Zdz_Flow_Refs' ) ) {
				return array();
			}
			$out = array();
			foreach ( array_chunk( $ids, 200 ) as $part ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; one %s per id.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Zdz_Flow_DB::refs() . " WHERE `system` = 'estimate' AND entity = 'document' AND work_item_id" . self::among( $part ), $part ), ARRAY_A );
				if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
					return null;
				}
				foreach ( Zdz_Flow_Refs::in_recorded_order( $rows ) as $r ) {
					if ( (int) $r['external_id'] > 0 ) {
						$out[ (string) $r['work_item_id'] ][] = (int) $r['external_id'];
					}
				}
			}
			return $out;
		}

		/**
		 * The rows of the estimates each of these Projects holds, the first recorded first: [ project id => row[] ], whole rows of
		 * the Estimates app's table. A Project with none is not in the answer. Null when they could not be read.
		 *
		 * @param string[] $project_ids
		 * @param string   $cols        the columns wanted, `id` among them; names in code, never from a request
		 */
		public static function estimate_rows( array $project_ids, string $cols = '*' ): ?array {
			global $wpdb;
			$of = self::estimates_of( $project_ids );
			if ( ! $of ) {
				return $of;
			}
			if ( ! isset( $wpdb ) || ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
				return null;
			}
			$got = array();
			foreach ( array_chunk( array_values( array_unique( array_merge( ...array_values( $of ) ) ) ), 300 ) as $part ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the Estimates app's own table name, columns named in code, and whole numbers only.
				$rows = $wpdb->get_results( "SELECT {$cols} FROM " . ZEST_DB::estimates_table() . ' WHERE id IN (' . implode( ',', array_map( 'intval', $part ) ) . ')', ARRAY_A );
				if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
					return null;
				}
				$got += array_column( $rows, null, 'id' );
			}
			$out = array();
			foreach ( $of as $pid => $ids ) {
				foreach ( $ids as $id ) {
					if ( isset( $got[ $id ] ) && self::holds( (string) $pid, (int) $id ) ) {
						$out[ (string) $pid ][] = $got[ $id ];
					}
				}
			}
			return $out;
		}

		/**
		 * Where some estimates stand, by the one that got furthest: 'quoted', 'accepted', 'invoiced', '' for none. PURE.
		 *
		 * @param array $rows   whole rows of the Estimates app
		 * @param bool  $signed the customer signed the agreement, online or on paper: that is a yes, whatever the estimate says
		 * @param bool  $billed the billing system has an invoice for them: that too
		 */
		public static function quote_of( array $rows, bool $signed = false, bool $billed = false ): string {
			$best = $rows ? 'quoted' : '';
			foreach ( $rows as $r ) {
				if ( (int) ( $r['converted_invoice_id'] ?? 0 ) > 0 || $billed ) {
					return 'invoiced';
				}
				if ( $signed || in_array( strtolower( (string) ( $r['status'] ?? '' ) ), self::ACCEPTED, true ) ) {
					$best = 'accepted';
				}
			}
			return $best;
		}

		/**
		 * quote_of() for each of these Projects, with what the billing copy and the customer's agreement say: [ project id =>
		 * word ], '' for one that holds no estimate. One whose estimates cannot be read counts as a quote.
		 *
		 * @param string[] $project_ids
		 * @return array<string,string>
		 */
		public static function quote_states( array $project_ids ): array {
			$ids  = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), 'strlen' ) ) );
			$rows = $ids ? self::estimate_rows( $ids ) : array();
			$held = null === $rows ? (array) self::estimates_of( $ids ) : array();
			$said = class_exists( 'ZJOB_Project_Marks' ) ? (array) ZJOB_Project_Marks::rows( $ids ) : array();
			$bill = self::billing_facts( $ids );
			$out  = array();
			foreach ( $ids as $pid ) {
				$out[ $pid ] = null === $rows ? ( isset( $held[ $pid ] ) ? 'quoted' : '' )
					: self::quote_of( $rows[ $pid ] ?? array(), 'signed' === ( $said[ $pid ]['agr_state'] ?? '' ), ! empty( $bill[ $pid ]['invoiced'] ) );
			}
			return $out;
		}

		/** What the site's own copy of the billing system says of each Project (ZJOB_Part_Billing::facts()); empty without one. */
		public static function billing_facts( array $project_ids ): array {
			try {
				return $project_ids && class_exists( 'ZJOB_Part_Billing' ) && method_exists( 'ZJOB_Part_Billing', 'facts' ) ? (array) ZJOB_Part_Billing::facts( array_map( 'strval', $project_ids ) ) : array();
			} catch ( \Throwable $e ) {
				return array(); // the copy is not what a Project stands on
			}
		}

		/** Where one Project's estimates stand (quote_states()). */
		public static function quote_state( string $project_id ): string {
			return '' === $project_id ? '' : ( self::quote_states( array( $project_id ) )[ $project_id ] ?? '' );
		}

		/** Cheap accepted/invoiced booleans from the estimate's OWN row (internal join; fail-safe). */
		private static function billing_flags( string $project_id ): array {
			$out = array( 'accepted' => false, 'invoiced' => false );
			$eid = self::origin_estimate_id( $project_id );
			if ( $eid <= 0 ) {
				return $out;
			}
			global $wpdb;
			if ( ! isset( $wpdb ) || ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
				return $out;
			}
			$t   = ZEST_DB::estimates_table();
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, converted_invoice_id FROM {$t} WHERE id = %d", $eid ), ARRAY_A );
			if ( ! is_array( $row ) ) {
				return $out;
			}
			$status          = strtolower( (string) ( $row['status'] ?? '' ) );
			$out['invoiced'] = ( (int) ( $row['converted_invoice_id'] ?? 0 ) ) > 0;
			$out['accepted'] = $out['invoiced'] || in_array( $status, self::ACCEPTED, true );
			return $out;
		}

		/* ===================================================================
		 * THE MODEL BOUNDARY + FILTERED LAUNCH.
		 * =================================================================== */

		/**
		 * The ALLOW-LIST of fact keys that may reach the model. It is a BOUNDARY, not a prompt: a field
		 * a source grows later is NOT auto-admitted (a wholesale copy is a standing subscription to every
		 * field its source will ever grow — the HIGH finding was note bodies reaching the model). Counts
		 * and states only; never a note body, never raw customer PII.
		 */
		const MODEL_ALLOW = array(
			'human_code'    => true,
			'status'        => true,
			'job_count'     => true,
			'open'          => true,
			'in_progress'   => true,
			'pending_close' => true,
			'done'          => true,
			'cancelled'     => true,
			'photo_count'   => true,
			'note_count'    => true,
			'scheduled'     => true,
			'signal'        => true,
			'quoted_status' => true,
		);

		/**
		 * A MODEL-SAFE project summary: COUNTS ONLY, passed through the allow-list boundary. The full
		 * fact bag is assembled, then `array_intersect_key`-clamped so nothing outside MODEL_ALLOW can
		 * leak — no note body, no raw customer field — even if a future edit widens the bag.
		 *
		 * @param string $project_id
		 * @return array<string,mixed> allow-listed facts (empty if the project is missing).
		 */
		public static function summarize_project( string $project_id ): array {
			$project = self::get_raw( $project_id );
			if ( ! is_array( $project ) || ( $project['work_type'] ?? '' ) !== self::WORK_TYPE ) {
				return array();
			}
			$counts = self::counts_for( $project_id );
			$ids    = self::child_job_ids( $project_id );
			$jobs   = self::jobs_for( $project_id );

			$photo_count = self::photos_on( $jobs );
			$note_count  = ( class_exists( 'ZJOB_Notes' ) && method_exists( 'ZJOB_Notes', 'counts_for' ) )
				? (int) array_sum( ZJOB_Notes::counts_for( $ids ) ) : 0;

			$q   = self::quoted_status( $project_id );
			$sig = class_exists( 'Zjob_Project_Signal' ) ? Zjob_Project_Signal::get( $project_id ) : null;

			// The FULL fact bag — a deliberate superset. Some of it must NEVER reach the model, which
			// is precisely why the return is intersected against MODEL_ALLOW rather than returned raw.
			$facts = array(
				'human_code'    => (string) ( $project['human_code'] ?? '' ),
				'status'        => (string) ( $project['state'] ?? '' ),
				'job_count'     => count( $ids ),
				'open'          => (int) $counts['open'],
				'in_progress'   => (int) $counts['in_progress'],
				'pending_close' => (int) $counts['pending_close'],
				'done'          => (int) $counts['done'],
				'cancelled'     => (int) $counts['cancelled'],
				'photo_count'   => $photo_count,
				'note_count'    => $note_count,
				'scheduled'     => self::count_scheduled_jobs( $project_id ) > 0,
				'signal'        => is_array( $sig ) ? (int) ( $sig['signal'] ?? 0 ) : 0,
				'quoted_status' => (string) ( $q['label'] ?? '' ),
			);

			return array_intersect_key( $facts, self::MODEL_ALLOW );
		}

		/**
		 * The openable child job ROWS for a filtered "Open in Jobs" launch — ask the project, then
		 * scope PER ROW (via the resolver's per-component gate). NEVER filter list_for()'s capped
		 * result: a cap applied before the filter silently drops rows the viewer was entitled to.
		 *
		 * @param int    $viewer
		 * @param string $project_id
		 * @return array<int,array> openable job rows.
		 */
		public static function project_rows_for( int $viewer, string $project_id ): array {
			$jobs = self::jobs_for( $project_id );
			if ( empty( $jobs ) || ! class_exists( 'Zjob_Project_Resolver' )
				|| ! method_exists( 'Zjob_Project_Resolver', 'openable_job_ids' ) ) {
				return array();
			}
			$openable = array_fill_keys( Zjob_Project_Resolver::openable_job_ids( $jobs, $viewer ), true );
			$out      = array();
			foreach ( $jobs as $j ) {
				if ( isset( $openable[ (int) ( $j['id'] ?? 0 ) ] ) ) {
					$out[] = $j;
				}
			}
			return $out;
		}

		/* ===================================================================
		 * DOCUMENT IDENTITY — (doc_type, id), never a bare number.
		 * =================================================================== */

		/**
		 * Resolve a raw document pointer to (doc_type, id) — and its (system, entity, external_id)
		 * ref key. REFUSES a bare number (returns []): the estimate #12 vs invoice #12 collision
		 * is prevented by requiring the type, never keying on the number alone.
		 *
		 * Accepts: ['doc_type'=>..,'id'=>..], ['system'=>..,'external_id'=>..], or "estimate:12" /
		 * "estimate#12". A lone "12" is refused.
		 *
		 * @param mixed $raw
		 * @return array{} | array{doc_type:string,id:string,system:string,entity:string,external_id:string}
		 */
		public static function extract_doc_ident( $raw ): array {
			$type = '';
			$id   = '';
			if ( is_array( $raw ) ) {
				$type = (string) ( $raw['doc_type'] ?? $raw['system'] ?? '' );
				$id   = (string) ( $raw['id'] ?? $raw['external_id'] ?? '' );
			} elseif ( is_string( $raw ) ) {
				if ( preg_match( '/^\s*([A-Za-z][A-Za-z0-9_]*)\s*[:#]\s*(.+?)\s*$/', $raw, $m ) ) {
					$type = $m[1];
					$id   = $m[2];
				} else {
					return array(); // a bare number / unparseable string — refuse (never key on a number).
				}
			} else {
				return array();
			}

			$type = sanitize_key( $type );
			$id   = trim( $id );
			if ( '' === $type || '' === $id ) {
				return array();
			}
			$entity = self::entity_for( $type );
			return array(
				'doc_type'    => $type,
				'id'          => $id,
				'system'      => $type,
				'entity'      => $entity,
				'external_id' => $id,
			);
		}

		/* ===================================================================
		 * INTERNALS
		 * =================================================================== */

		/** The registered entity for a namespace system (e.g. estimate => document), or ''. */
		public static function entity_for( string $system ): string {
			$system = sanitize_key( $system );
			return self::NAMESPACES[ $system ] ?? '';
		}

		/**
		 * The WHERE fragment + params selecting a project's child jobs (by stored `job` refs and/or by
		 * the `estimate` ref's estimate_id). Returns null when the project links to no jobs at all.
		 *
		 * @param string $project_id
		 * @return array{0:string,1:array}|null
		 */
		private static function child_where( string $project_id ): ?array {
			if ( ! class_exists( 'Zdz_Flow_Refs' ) ) {
				return null;
			}
			$job_ids = array();
			$est_ids = array();
			foreach ( Zdz_Flow_Refs::for( $project_id ) as $r ) {
				$sys = (string) ( $r['system'] ?? '' );
				$ent = (string) ( $r['entity'] ?? '' );
				$ext = (int) ( $r['external_id'] ?? 0 );
				if ( $ext <= 0 ) {
					continue;
				}
				if ( 'job' === $sys && 'handoff' === $ent ) {
					$job_ids[] = $ext;
				} elseif ( 'estimate' === $sys && 'document' === $ent ) {
					$est_ids[] = $ext;
				}
			}
			$job_ids = array_values( array_unique( $job_ids ) );
			$est_ids = array_values( array_unique( $est_ids ) );

			$parts = array();
			$args  = array();
			if ( ! empty( $job_ids ) ) {
				$parts[] = 'id IN (' . implode( ',', array_fill( 0, count( $job_ids ), '%d' ) ) . ')';
				$args    = array_merge( $args, $job_ids );
			}
			if ( ! empty( $est_ids ) ) {
				$parts[] = 'estimate_id IN (' . implode( ',', array_fill( 0, count( $est_ids ), '%d' ) ) . ')';
				$args    = array_merge( $args, $est_ids );
			}
			if ( empty( $parts ) ) {
				return null;
			}
			return array( '( ' . implode( ' OR ', $parts ) . ' )', $args );
		}

		/**
		 * The escaped customer display block for a project (customer_facts(), each value through
		 * esc_html). They are CRM/geo-PII values that a downstream renderer may drop into innerHTML —
		 * the field that round-trips `<img onerror=…>` is a real XSS vector. Every value is empty when
		 * nothing is linked yet.
		 *
		 * @param string $project_id
		 * @return array{name:string,business:string,address:string}
		 */
		public static function customer_block( string $project_id ): array {
			$e = function_exists( 'esc_html' ) ? 'esc_html' : 'htmlspecialchars';
			return array_map(
				static function ( $v ) use ( $e ) {
					return (string) call_user_func( $e, (string) $v );
				},
				self::customer_facts( $project_id )
			);
		}

		/**
		 * Whose Project it is and where, as plain text: the first of its jobs that says each one, else its
		 * estimate, else what was said when it was made. So a quote that has no job yet, and a logged repair
		 * that has neither, still have a name and an address. For the server's own use (a search, a map
		 * lookup): anything printed goes through customer_block() or is escaped there.
		 *
		 * @param string $project_id
		 * @return array{name:string,business:string,address:string}
		 */
		public static function customer_facts( string $project_id ): array {
			$out  = array( 'name' => '', 'business' => '', 'address' => '' );
			$cols = array( 'name' => 'customer_name', 'business' => 'customer_business', 'address' => 'customer_address' );
			foreach ( self::jobs_for( $project_id ) as $j ) {
				foreach ( $cols as $k => $c ) {
					if ( '' === $out[ $k ] ) {
						$out[ $k ] = trim( (string) ( $j[ $c ] ?? '' ) );
					}
				}
			}
			foreach ( array( 'estimate', 'start' ) as $from ) {
				if ( '' !== $out['name'] && '' !== $out['address'] ) {
					break;
				}
				foreach ( 'estimate' === $from ? self::estimate_facts( self::origin_estimate_id( $project_id ) ) : self::start_facts( $project_id ) as $k => $v ) {
					if ( '' === $out[ $k ] ) {
						$out[ $k ] = $v;
					}
				}
			}
			return $out;
		}

		/** The customer and address named when the Project was made (ensure()'s `customer`), as plain text. */
		private static function start_facts( string $project_id ): array {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) ) {
				return self::facts_of_start( '' );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the id is a placeholder.
			return self::facts_of_start( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT evidence FROM ' . Zdz_Flow_DB::transitions() . ' WHERE work_item_id = %s AND sequence = 1', $project_id ) ) );
		}

		/** The same of a Project's first transition, by what it kept (`evidence`). PURE. */
		public static function facts_of_start( string $evidence ): array {
			$out  = array( 'name' => '', 'business' => '', 'address' => '' );
			$said = json_decode( $evidence, true );
			$said = is_array( $said ) && is_array( $said['customer'] ?? null ) ? $said['customer'] : array();
			foreach ( array_keys( $out ) as $k ) {
				$out[ $k ] = is_scalar( $said[ $k ] ?? null ) ? trim( (string) $said[ $k ] ) : '';
			}
			return $out;
		}

		/** When the estimate a Project was made from was written ('Y-m-d H:i:s'), or '' when it has none or it cannot be read. */
		public static function estimate_date( string $project_id ): string {
			global $wpdb;
			$eid = self::origin_estimate_id( $project_id );
			if ( $eid <= 0 || ! isset( $wpdb ) || ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
				return '';
			}
			$table = ZEST_DB::estimates_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the Estimates app's own constant name.
			return (string) $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$table} WHERE id = %d", $eid ) );
		}

		/**
		 * The customer of an estimate as a job needs them, for somebody who may open that estimate: { name, business, address,
		 * phone }, plain text. Every value is empty for anybody else, and when it cannot be read.
		 */
		public static function estimate_customer( int $estimate_id, int $viewer ): array {
			$none = array( 'name' => '', 'business' => '', 'address' => '', 'phone' => '' );
			global $wpdb;
			if ( $estimate_id <= 0 || ! isset( $wpdb ) || ! class_exists( 'ZEST_Access' ) || ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
				return $none;
			}
			$table = ZEST_DB::estimates_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the Estimates app's own constant name.
			$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $estimate_id ), ARRAY_A );
			if ( ! is_array( $r ) || ! ZEST_Access::may_open( $r, $viewer ) ) {
				return $none;
			}
			return self::estimate_facts( $estimate_id ) + array( 'phone' => trim( (string) ( $r['customer_phone'] ?? '' ) ) );
		}

		/** An estimate's own customer and address, as plain text; every value empty when it cannot be read. */
		private static function estimate_facts( int $estimate_id ): array {
			global $wpdb;
			if ( $estimate_id <= 0 || ! isset( $wpdb ) || ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
				return self::facts_of_estimate( array() );
			}
			$table = ZEST_DB::estimates_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the Estimates app's own constant name.
			$r = $wpdb->get_row( $wpdb->prepare( "SELECT customer_name, customer_org, customer_street, customer_city, customer_state, customer_zip FROM {$table} WHERE id = %d", $estimate_id ), ARRAY_A );
			return self::facts_of_estimate( is_array( $r ) ? $r : array() );
		}

		/** The customer and address on an estimate's row: { name, business, address }, plain text. PURE. */
		public static function facts_of_estimate( array $r ): array {
			$tail = trim( trim( (string) ( $r['customer_state'] ?? '' ) ) . ' ' . trim( (string) ( $r['customer_zip'] ?? '' ) ) );
			return array(
				'name'     => trim( (string) ( $r['customer_name'] ?? '' ) ),
				'business' => trim( (string) ( $r['customer_org'] ?? '' ) ),
				// "street, city, state zip": the form the address lookup keeps its answers under.
				'address'  => implode( ', ', array_filter( array( trim( (string) ( $r['customer_street'] ?? '' ) ), trim( (string) ( $r['customer_city'] ?? '' ) ), $tail ), 'strlen' ) ),
			);
		}

		/**
		 * The Project each of these jobs belongs to, in two reads: [ job id => project id, '' for a job in none ].
		 * A job's own link (`job/handoff`) wins over its estimate's. Null when it could not be read, so a caller can
		 * tell "in no Project" from "not known".
		 *
		 * @param int[] $job_ids
		 * @return array<int,string>|null
		 */
		public static function of_jobs( array $job_ids ): ?array {
			global $wpdb;
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $job_ids ), static function ( $i ) {
				return $i > 0;
			} ) ) );
			if ( ! $ids ) {
				return array();
			}
			if ( ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) || ! class_exists( 'ZJOB_DB' ) ) {
				return null;
			}
			$out = array_fill_keys( $ids, '' );
			$est = array();
			foreach ( array_chunk( $ids, 500 ) as $part ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table is the app's own; one %d per id.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, estimate_id FROM ' . ZJOB_DB::table() . ' WHERE estimate_id > 0 AND id IN (' . implode( ',', array_fill( 0, count( $part ), '%d' ) ) . ')', $part ), ARRAY_A );
				if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
					return null;
				}
				foreach ( $rows as $r ) {
					$est[ (int) $r['id'] ] = (int) $r['estimate_id'];
				}
			}
			$by_job = self::ref_owners( 'job', $ids );
			$by_est = $est ? self::ref_owners( 'estimate', array_values( $est ) ) : array();
			if ( null === $by_job || null === $by_est ) {
				return null;
			}
			foreach ( $ids as $id ) {
				$out[ $id ] = $by_job[ $id ] ?? ( $by_est[ $est[ $id ] ?? 0 ] ?? '' );
			}
			return $out;
		}

		/**
		 * The facts that say whose Project each of these is, in five reads however many there are: { id, state, human_code,
		 * created_at, created_by, sp_code, participants, confirmed, jobs }, as Zjob_Project_Visibility takes them. An id with
		 * no Project is null; the whole answer is null when it could not be read. No customer, and no amount, unless a column
		 * asked for beside them says one.
		 *
		 * @param string[] $project_ids
		 * @param string[] $job_columns more columns of the jobs table wanted on each job; names in code, never from a request
		 * @return array<string,array|null>|null
		 */
		public static function brief( array $project_ids, array $job_columns = array() ): ?array {
			global $wpdb;
			$ids = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), 'strlen' ) ) );
			if ( ! $ids ) {
				return array();
			}
			if ( ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) || ! class_exists( 'ZJOB_DB' ) ) {
				return null;
			}
			$out  = array_fill_keys( $ids, null );
			$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
			$read = static function ( string $sql, array $args ) use ( $wpdb ): ?array {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables and fixed SQL (below); every value is a placeholder.
				$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A );
				return is_array( $rows ) && '' === (string) ( $wpdb->last_error ?? '' ) ? $rows : null;
			};
			$items = $read( 'SELECT id, state, human_code, created_at FROM ' . Zdz_Flow_DB::work_items() . " WHERE work_type = 'project' AND id IN ({$in})", $ids );
			$first = $read( 'SELECT work_item_id, actor_id FROM ' . Zdz_Flow_DB::transitions() . " WHERE sequence = 1 AND actor_kind = 'user' AND work_item_id IN ({$in})", $ids );
			$refs  = $read( 'SELECT work_item_id, `system`, external_id FROM ' . Zdz_Flow_DB::refs() . " WHERE ( ( `system` = 'job' AND entity = 'handoff' ) OR ( `system` = 'estimate' AND entity = 'document' ) ) AND work_item_id IN ({$in})", $ids );
			if ( null === $items || null === $first || null === $refs ) {
				return null;
			}
			foreach ( $items as $r ) {
				$out[ (string) $r['id'] ] = array(
					'id'           => (string) $r['id'],
					'state'        => (string) $r['state'],
					'human_code'   => (string) ( $r['human_code'] ?? '' ),
					'created_at'   => (string) ( $r['created_at'] ?? '' ),
					'created_by'   => 0,
					'sp_code'      => (string) apply_filters( 'zdz_project_sp_code', '', $r ),
					'participants' => array(),
					'confirmed'    => array(),
					'jobs'         => array(),
				);
			}
			foreach ( $first as $r ) {
				if ( isset( $out[ (string) $r['work_item_id'] ] ) && (int) $r['actor_id'] > 0 ) {
					$out[ (string) $r['work_item_id'] ]['created_by']     = (int) $r['actor_id'];
					$out[ (string) $r['work_item_id'] ]['participants'][] = (int) $r['actor_id'];
				}
			}
			$by = array( 'job' => array(), 'estimate' => array() );
			foreach ( $refs as $r ) {
				if ( isset( $out[ (string) $r['work_item_id'] ] ) && (int) $r['external_id'] > 0 ) {
					$by[ (string) $r['system'] ][ (int) $r['external_id'] ][] = (string) $r['work_item_id'];
				}
			}
			$where = array();
			foreach ( array( 'job' => 'id', 'estimate' => 'estimate_id' ) as $sys => $col ) {
				if ( $by[ $sys ] ) {
					$where[] = $col . ' IN (' . implode( ',', array_map( 'intval', array_keys( $by[ $sys ] ) ) ) . ')';
				}
			}
			if ( $where ) {
				$cols = array_unique( array_merge( array( 'id', 'estimate_id', 'created_by', 'assigned_user_id', 'sp_code', 'status', 'customer_address' ), preg_grep( '/\A[a-z_]+\z/', $job_columns ) ) );
				$jobs = $read( 'SELECT ' . implode( ', ', $cols ) . ' FROM ' . ZJOB_DB::table() . ' WHERE ' . implode( ' OR ', $where ) . ' ORDER BY id ASC', array() );
				if ( null === $jobs ) {
					return null;
				}
				foreach ( $jobs as $j ) {
					foreach ( array_unique( array_merge( $by['job'][ (int) $j['id'] ] ?? array(), $by['estimate'][ (int) $j['estimate_id'] ] ?? array() ) ) as $pid ) {
						$out[ $pid ]['jobs'][] = $j;
						foreach ( array( 'created_by', 'assigned_user_id' ) as $c ) {
							if ( (int) $j[ $c ] > 0 ) {
								$out[ $pid ]['participants'][] = (int) $j[ $c ];
							}
						}
					}
				}
			}
			if ( class_exists( 'ZJOB_Project_People' ) && ZJOB_Project_People::ready() ) {
				$who = $read( 'SELECT project_id, role, user_id FROM ' . ZJOB_Project_People::table() . " WHERE ended_at IS NULL AND project_id IN ({$in}) ORDER BY id ASC", $ids );
				if ( null === $who ) {
					return null;
				}
				foreach ( $who as $r ) {
					if ( isset( $out[ (string) $r['project_id'] ] ) ) {
						$out[ (string) $r['project_id'] ]['confirmed'][ (string) $r['role'] ] = (int) $r['user_id'];
					}
				}
			}
			foreach ( $out as $pid => $p ) {
				if ( $p ) {
					$out[ $pid ]['participants'] = array_values( array_unique( $p['participants'] ) );
				}
			}
			return $out;
		}

		/** The Project one job belongs to: its id, '' for none, null when it could not be read. */
		public static function of_job( int $job_id ): ?string {
			$all = self::of_jobs( array( $job_id ) );
			return null === $all ? null : (string) ( $all[ $job_id ] ?? '' );
		}

		/**
		 * The Project that owns each record of one kind: [ record id => project id ]. Null when it could not be read.
		 *
		 * @param string $system a namespace (`job`, `estimate`, …)
		 * @param int[]  $external_ids
		 */
		public static function ref_owners( string $system, array $external_ids ): ?array {
			global $wpdb;
			$entity = self::entity_for( $system );
			if ( '' === $entity || ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) ) {
				return null;
			}
			$out = array();
			foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $external_ids ) ) ), 500 ) as $part ) {
				$args = array_merge( array( $system, $entity ), array_map( 'strval', $part ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table is the app's own; one %s per id.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT external_id, work_item_id FROM ' . Zdz_Flow_DB::refs() . ' WHERE `system` = %s AND entity = %s AND external_id IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $args ), ARRAY_A );
				if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
					return null;
				}
				foreach ( $rows as $r ) {
					$out[ (int) $r['external_id'] ] = (string) $r['work_item_id'];
				}
			}
			return $out;
		}

		/**
		 * Who made each of these Projects, as created_by() has it: [ project id => person, 0 for nobody ]. Null when it could not
		 * be read.
		 *
		 * @param string[] $project_ids
		 * @return array<string,int>|null
		 */
		public static function makers( array $project_ids ): ?array {
			global $wpdb;
			$ids = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), 'strlen' ) ) );
			if ( ! $ids ) {
				return array();
			}
			if ( ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) ) {
				return null;
			}
			$out = array_fill_keys( $ids, 0 );
			foreach ( array_chunk( $ids, 500 ) as $part ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table is the app's own; one %s per id.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT work_item_id, actor_id FROM ' . Zdz_Flow_DB::transitions() . " WHERE sequence = 1 AND actor_kind = 'user' AND work_item_id IN (" . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ), ARRAY_A );
				if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
					return null;
				}
				foreach ( $rows as $r ) {
					$out[ (string) $r['work_item_id'] ] = (int) $r['actor_id'];
				}
			}
			return $out;
		}

		/** What a Project's code starts with (`zdz_project_code_prefix`). */
		private static function code_prefix(): string {
			return (string) apply_filters( 'zdz_project_code_prefix', self::CODE_PREFIX_DEFAULT );
		}

		/**
		 * The next per-year project sequence, as a zero-padded string, from an atomic counter
		 * option. human_code is DISPLAY-ONLY and NOT a unique column, so this never inserts an empty
		 * placeholder into a unique column (the `code=''` poison) — a display collision is harmless.
		 *
		 * @return string e.g. "0007".
		 */
		private static function next_seq(): string {
			global $wpdb;
			$year = function_exists( 'current_time' ) ? (string) current_time( 'Y' ) : gmdate( 'Y' ); // the site's year, as human_code() writes it
			$name = 'zdz_project_code_seq_' . $year;

			if ( ! function_exists( 'get_option' ) || ! isset( $wpdb ) ) {
				return '0001'; // no options store (harness) — a harmless display value.
			}
			if ( null === get_option( $name, null ) ) {
				if ( function_exists( 'add_option' ) ) {
					add_option( $name, '0', '', 'no' );
				}
			}
			// Atomic bump on the options row (option_value is a string column; +1 coerces numerically).
			$wpdb->query(
				$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s", $name )
			);
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $name, 'options' );
			}
			$seq = (int) get_option( $name, 1 );
			if ( $seq < 1 ) {
				$seq = 1;
			}
			return str_pad( (string) $seq, 4, '0', STR_PAD_LEFT );
		}
	}
}
