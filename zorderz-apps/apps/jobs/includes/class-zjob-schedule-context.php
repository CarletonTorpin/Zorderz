<?php
/**
 * Zjob_Schedule_Context — the jobs-side of the `zdz_compose_context` handoff.
 *
 * THE SEAM. Another app (the Scheduler intake) hands context IN — an origin `{ns, ref_id}`, the acting
 * user — and gets a prefill bundle OUT, WITHOUT learning any Projects internal. The contract is one
 * filter:
 *
 *     apply_filters( 'zdz_compose_context', array $bundle, array $context )
 *
 *   $context (from the HOOK PAYLOAD only — never the request body; the server is the boundary):
 *     { ns:'project', ref_id:'<project work_item id>', actor:<user id>, origin?:{...} }
 *   returned $bundle (this contributor, when ns === 'project'):
 *     { origin:{ns,ref_id},
 *       prefill:{ title, location, body, owner_id, participant_user_ids:[], attendees:[], duration_min,
 *                 kind:'install'|'visit', start_local?, end_local? },
 *       suggest:{ user_id },   // whose free time to look at; the free-slot finder is the Scheduler side (Zsch_Suggest)
 *       facts:[ ... <= 4 ] }   // context chips; NO money
 *   or, for a Project that already has this kind of visit, a refusal naming the date:
 *     { origin, refused:'already_booked', error, appt_id, when }
 *
 * WHAT THE VISIT IS FOR. While the Project is only a quote nobody has accepted, going there is a look at the job
 * ('visit'); after that, or once a job of it is under way, it is the work ('install'). The two are booked and kept
 * apart (Zjob_Appointment_Link), so a look at the job never stands in the way of the install.
 *
 * THE DAY THE PAPERWORK NAMES (ZJOB_Visits::suggested()) fills the sheet's day for an install, and the person it names
 * is whose free time is looked at. It books nothing. A day that has passed is said and never filled in.
 *
 * TWO HARD RULES.
 *   - NO MONEY and NO NETWORK in the bundle. The prefill is title/location/body/owner/duration and a
 *     handful of non-money facts; nothing here fetches, and nothing here is a figure. (The bundle
 *     rides to a calendar that syncs to personal mailboxes — a money value is a geo-PII violation.)
 *   - ONE VISIT OF EACH KIND PER PROJECT, enforced TWICE: compose() refuses an already-booked Project, and
 *     on_created() refuses again at save time (the intake token is claimable for its TTL, so a second
 *     appointment could arrive between compose and save). A second appointment is REFUSED, never
 *     silently shadowed — else Prep prints the first date forever while a second exists. A visit that was
 *     deleted or cancelled stands in nobody's way.
 *
 * origin is trusted ONLY from the hook payload. On save the Scheduler reads origin from the stashed
 * token, never from the submitted body.
 *
 * The single-user TTL token vault, the intake route, and the `data-zdz-schedule` launch button live on
 * the SCHEDULER side (Zsch_Intake / Zsch_Suggest). This class owns the
 * contract and the jobs-side contributor + save-subscriber; it defines the Core-default token TTL the
 * intake reads.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Zjob_Schedule_Context' ) ) {

	class Zjob_Schedule_Context {

		/** The origin namespace this contributor answers for. */
		const NS = 'project';

		/**
		 * How long a handoff's token lasts, in seconds: two hours, so that it outlives a sheet left open
		 * for a while. The Scheduler intake reads this; the `zdz_compose_context_token_ttl` filter changes it.
		 */
		const TOKEN_TTL_DEFAULT = 7200;

		/**
		 * How long a visit is booked for (minutes) when ZJOB_Scheduler::default_duration_min() cannot say.
		 */
		const DURATION_MIN_DEFAULT = 120;

		/** Subscribe the compose filter and the created action. Idempotent; seeds nothing. */
		public static function init(): void {
			if ( function_exists( 'add_filter' ) ) {
				add_filter( 'zdz_compose_context', array( __CLASS__, 'compose' ), 10, 2 );
			}
			if ( function_exists( 'add_action' ) ) {
				add_action( 'zsch_appointment_created', array( __CLASS__, 'on_created' ), 10, 1 );
			}
		}

		/**
		 * The `zdz_compose_context` subscriber. When the origin ns is 'project', gate the actor, refuse
		 * an already-booked Project (naming the date), and return the prefill bundle. For any other ns,
		 * pass the bundle through untouched. A missing/forbidden Project is a SILENT pass-through (never
		 * reveal existence).
		 *
		 * @param mixed $bundle  the accumulating bundle.
		 * @param mixed $context { ns, ref_id, actor, origin? } — from the hook payload only.
		 * @return array
		 */
		public static function compose( $bundle, $context ): array {
			$bundle  = is_array( $bundle ) ? $bundle : array();
			$context = is_array( $context ) ? $context : array();

			$ns = function_exists( 'sanitize_key' )
				? sanitize_key( (string) ( $context['ns'] ?? '' ) )
				: strtolower( trim( (string) ( $context['ns'] ?? '' ) ) );
			if ( self::NS !== $ns ) {
				return $bundle; // not ours.
			}
			$ref    = (string) ( $context['ref_id'] ?? '' );
			$viewer = (int) ( $context['actor'] ?? 0 );
			if ( '' === $ref || $viewer <= 0 || ! class_exists( 'Zjob_Project' ) ) {
				return $bundle;
			}
			$project = Zjob_Project::get( $ref );
			if ( ! is_array( $project ) || ! self::gate( $viewer, $project ) ) {
				return $bundle; // silent pass-through: do not reveal whether the Project exists.
			}
			// A Privacy View account's test Project: the two only (anyone else was passed through above), and only while the
			// Schedule can hide the visit. The bundle then says whose test it is, and the Schedule writes that on the visit.
			$account = class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::tested_own( $project ) : 0;
			if ( 0 !== $account && ( $account < 0 || ! ZJOB_Project_PV_Test::calendar_open( $viewer, $project ) ) ) {
				return array_merge( $bundle, array( 'ok' => false, 'origin' => self::origin( $ref ), 'error' => ZJOB_Project_PV_Test::w_not_yet() ) );
			}

			// ONE OF EACH KIND (compose-time): a Project that has this visit is refused, with the day it is booked for, so the
			// page can open that visit to move it instead of making a second.
			$jobs     = Zjob_Project::jobs_for( $ref );
			$jobs     = is_array( $jobs ) ? $jobs : array();
			$kind     = self::kind_of( $ref, $project, $jobs );
			$existing = self::booked( $ref, $kind, $viewer );
			if ( $existing > 0 ) {
				list( $when, $words ) = self::booked_when( $ref, $kind, $viewer );
				return array_merge(
					$bundle,
					array(
						'origin'  => self::origin( $ref ),
						'refused' => 'already_booked',
						'error'   => $words,
						'appt_id' => $existing,
						'when'    => $when,
					)
				);
			}

			$j0    = $jobs ? (array) $jobs[0] : array();
			$crew  = 'visit' === $kind ? array() : self::crew( $ref, $jobs );
			$named = 'visit' === $kind || $account > 0 || ! class_exists( 'ZJOB_Visits' ) ? null : ZJOB_Visits::suggested( $ref, $viewer );
			$crew  = $account > 0 ? array_values( array_intersect( $crew, ZJOB_Project_PV_Test::two( $account ) ) ) : $crew;
			$mins  = self::duration_min( $j0 );

			$prefill = array(
				// The Project's own facts, so a quote with no job yet is prefilled too.
				'title'                => self::title( $project, (string) ( $project['customer_name'] ?? ( $j0['customer_name'] ?? '' ) ) ),
				'location'             => trim( (string) ( $project['customer_address'] ?? ( $j0['customer_address'] ?? '' ) ) ),
				'body'                 => self::body( $project, $jobs ),
				'owner_id'             => (int) ( $crew[0] ?? 0 ),
				'participant_user_ids' => array_slice( $crew, 1 ),
				'attendees'            => array(),
				'duration_min'         => $mins,
				'kind'                 => $kind,
			);
			$looked_at = (int) $prefill['owner_id'];
			if ( $named && ! $named['passed'] ) {
				$prefill += self::named_times( $named, $mins );
				$looked_at = $named['assignee_user_id'] > 0 && self::is_person( $named['assignee_user_id'] ) ? $named['assignee_user_id'] : $looked_at;
			}

			return array_merge(
				$bundle,
				array(
					'origin'  => self::origin( $ref ),
					'prefill' => $prefill,
					'suggest' => array( 'user_id' => $looked_at ),
					'facts'   => self::facts( $project, $named ),
				),
				$account > 0 ? array( 'pv_test' => $account ) : array()
			);
		}

		/**
		 * The `zsch_appointment_created` subscriber. When the appointment was born from a project
		 * handoff, write the appointment ref (born-linked) — but only after re-checking one-appointment
		 * at save time. A second appointment is REFUSED (logged via `zjob_schedule_context_refused`),
		 * never shadowed. origin is read from the payload (which the intake filled from the token), never
		 * from the request body.
		 *
		 * @param mixed $payload { appt_id|id, actor, origin:{ns,ref_id} }
		 */
		public static function on_created( $payload ): void {
			if ( ! is_array( $payload ) ) {
				return;
			}
			$origin = ( isset( $payload['origin'] ) && is_array( $payload['origin'] ) ) ? $payload['origin'] : array();
			$ns     = function_exists( 'sanitize_key' )
				? sanitize_key( (string) ( $origin['ns'] ?? '' ) )
				: strtolower( trim( (string) ( $origin['ns'] ?? '' ) ) );
			$ref     = (string) ( $origin['ref_id'] ?? '' );
			$appt_id = (int) ( $payload['appt_id'] ?? $payload['id'] ?? 0 );
			$actor   = (int) ( $payload['actor'] ?? 0 );

			if ( self::NS !== $ns || '' === $ref || $appt_id <= 0 ) {
				return; // not a project handoff.
			}
			if ( ! class_exists( 'Zjob_Appointment_Link' ) ) {
				return;
			}

			// What it was booked as: the calendar's own mark, else what the Project needs a visit for.
			$appt = class_exists( 'ZSCH_Appointments' ) && is_callable( array( 'ZSCH_Appointments', 'get_raw' ) ) ? ZSCH_Appointments::get_raw( $appt_id ) : null;
			$kind = Zjob_Appointment_Link::kind_of( ( is_array( $appt ) ? $appt : array() ) + array( 'visit_kind' => (string) ( $payload['kind'] ?? '' ) ), $ref );

			// ONE OF EACH KIND (save-time): a different visit already linked must not be shadowed.
			$existing = self::booked( $ref, $kind, $actor );
			if ( $existing > 0 && $existing !== $appt_id ) {
				if ( function_exists( 'do_action' ) ) {
					do_action( 'zjob_schedule_context_refused', $ref, $appt_id, $existing );
				}
				return;
			}

			// Born linked. attach() re-runs both gates and is idempotent when already linked.
			Zjob_Appointment_Link::attach( $ref, $appt_id, $actor );
		}

		/** The Core-default compose-context token TTL (seconds); the Scheduler intake reads this. */
		public static function token_ttl(): int {
			$ttl = function_exists( 'apply_filters' )
				? (int) apply_filters( 'zdz_compose_context_token_ttl', self::TOKEN_TTL_DEFAULT )
				: self::TOKEN_TTL_DEFAULT;
			return $ttl > 0 ? $ttl : self::TOKEN_TTL_DEFAULT;
		}

		/* ===================================================================
		 * INTERNAL
		 * =================================================================== */

		/**
		 * The visit of this kind the Project has already, 0 for none. A time somebody set on the card of a job of it counts, too,
		 * for whoever would have to ask about that one (ZJOB_Board::booked_for()).
		 */
		private static function booked( string $ref, string $kind, int $viewer ): int {
			$appt = class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::live_id( $ref, $kind ) : ( class_exists( 'Zjob_Appointment_Link' ) ? Zjob_Appointment_Link::booked_for( $ref, $kind ) : 0 );
			return $appt > 0 || ! class_exists( 'ZJOB_Board' ) ? $appt : ZJOB_Board::booked_for( $ref, $viewer, $kind );
		}

		/**
		 * What going to this Project is for now: 'visit' (to look at the work and quote it) while it is only a quote nobody
		 * has accepted and no job of it is under way, else 'install' (to do the work). '' when there is no such Project.
		 */
		public static function kind_for_project( string $project_id ): string {
			$project = '' !== $project_id && class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $project_id ) : null;
			return is_array( $project ) ? self::kind_of( $project_id, $project, Zjob_Project::jobs_for( $project_id ) ) : '';
		}

		private static function kind_of( string $project_id, array $project, array $jobs ): string {
			foreach ( $jobs as $j ) {
				if ( ! in_array( (string) ( $j['status'] ?? '' ), array( 'done', 'cancelled' ), true ) ) {
					return 'install';
				}
			}
			$quoted = method_exists( 'Zjob_Project', 'quote_state' ) ? Zjob_Project::quote_state( $project_id ) : '';
			return 'quoted' === $quoted && ! in_array( (string) ( $project['state'] ?? '' ), array( 'completed', 'cancelled' ), true ) ? 'visit' : 'install';
		}

		/**
		 * The people the work is already given to, for the sheet to start with: who the live jobs name, in their order, then
		 * the installers confirmed on the Project. Accounts only, each once; never the shared device.
		 *
		 * @return int[]
		 */
		private static function crew( string $project_id, array $jobs ): array {
			$ids = array();
			foreach ( $jobs as $j ) {
				if ( ! in_array( (string) ( $j['status'] ?? '' ), array( 'done', 'cancelled' ), true ) ) {
					$ids[] = (int) ( $j['assigned_user_id'] ?? 0 );
				}
			}
			if ( class_exists( 'ZJOB_Project_People' ) ) {
				$on = ZJOB_Project_People::confirmed( $project_id );
				foreach ( array( 'installer', 'installer2' ) as $role ) {
					$ids[] = (int) ( $on[ $role ]['user_id'] ?? 0 );
				}
			}
			return array_values( array_filter( array_unique( $ids ), array( __CLASS__, 'is_person' ) ) );
		}

		private static function is_person( int $uid ): bool {
			return $uid > 0 && ( ! class_exists( 'ZJOB_My_Next' ) || ZJOB_My_Next::is_person( $uid ) );
		}

		/** The day a visit of this kind is booked for: [ 'Y-m-d' or null, one sentence to show ]. */
		private static function booked_when( string $project_id, string $kind, int $viewer ): array {
			$row = class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::of( $project_id, $kind ) : null;
			if ( $row ) {
				$at  = Zjob_Install_Date::day_of( $row['start_utc'] );
				$say = ZJOB_Visits::when_words( $row['start_utc'], $row['end_utc'] );
				/* translators: %s: day and times */
				return array( $at, sprintf( 'visit' === $kind ? __( 'A visit to this job is booked already for %s.', 'zorderz' ) : __( 'The work on this job is booked already for %s.', 'zorderz' ), $say ) );
			}
			$at = null;
			if ( 'visit' !== $kind && class_exists( 'Zjob_Install_Date' ) ) {
				$inst = Zjob_Install_Date::for_project( $project_id, $viewer );
				$at   = is_array( $inst ) ? ( $inst['date'] ?? null ) : null;
			}
			return array( $at, __( 'This job is on the calendar already.', 'zorderz' ) );
		}

		/** The day the paperwork names as the sheet's start and end, on the business's clock. No time named: when it usually opens. */
		private static function named_times( array $named, int $minutes ): array {
			$open = class_exists( 'ZSCH_Visits' ) ? ZSCH_Visits::hhmm( (int) ZSCH_Visits::times()['usual'] ) : '09:00';
			try {
				$s = new \DateTimeImmutable( $named['date'] . ' ' . ( '' !== $named['time'] ? $named['time'] : $open ), new \DateTimeZone( 'UTC' ) );
			} catch ( \Throwable $e ) {
				return array();
			}
			// Wall-clock arithmetic: the Schedule reads both as local times, so a clock change between them moves neither.
			return array( 'start_local' => $s->format( 'Y-m-d H:i:s' ), 'end_local' => $s->modify( '+' . max( 1, $minutes ) . ' minutes' )->format( 'Y-m-d H:i:s' ) );
		}

		/** The trusted origin echoed back for the intake to stash under its token. */
		private static function origin( string $ref ): array {
			return array( 'ns' => self::NS, 'ref_id' => (string) $ref );
		}

		/** GATE: the actor may use this Project (fail-closed). */
		private static function gate( int $viewer, array $project ): bool {
			if ( ! class_exists( 'Zjob_Project_Visibility' ) ) {
				return false;
			}
			return Zjob_Project_Visibility::actor_may_use_project( $viewer, $project );
		}

		/** A neutral prefill title (delegates to the appointment-link title convention). */
		private static function title( array $project, string $customer_name ): string {
			$default = '' !== trim( $customer_name ) ? trim( $customer_name ) : (string) ( $project['human_code'] ?? '' );
			$title   = function_exists( 'apply_filters' )
				? (string) apply_filters( 'zjob_appointment_title', $default, $project, $customer_name )
				: $default;
			return trim( $title );
		}

		/**
		 * Concise internal dispatch context — never a customer artifact, never a money figure. A short,
		 * neutral line the scheduler shows alongside the booking.
		 */
		private static function body( array $project, array $jobs ): string {
			$code  = (string) ( $project['human_code'] ?? '' );
			$count = is_array( $jobs ) ? count( $jobs ) : 0;
			$lines = array();
			$lines[] = ( '' !== $code ? $code . ': ' : '' ) . $count . ( 1 === (int) $count ? ' component.' : ' components.' );
			$lines[] = 'Internal dispatch context; not a customer invoice line.';
			return implode( "\n", $lines );
		}

		/** The prefill duration (minutes) via the existing ZJOB_Scheduler mechanism (no new literal). */
		private static function duration_min( array $row ): int {
			if ( class_exists( 'ZJOB_Scheduler' ) && is_callable( array( 'ZJOB_Scheduler', 'default_duration_min' ) ) ) {
				return (int) ZJOB_Scheduler::default_duration_min( $row );
			}
			return self::DURATION_MIN_DEFAULT;
		}

		/**
		 * Up to four context chips for the scheduler UI — the code, why a day is suggested, derived status, component
		 * count, and whether a visit is linked. NO money, NO customer PII beyond what the prefill already needs.
		 *
		 * @param array      $project
		 * @param array|null $named the day the paperwork names (ZJOB_Visits::suggested())
		 * @return array<int,array{label:string,value:string}>
		 */
		private static function facts( array $project, ?array $named = null ): array {
			$pid    = (string) ( $project['id'] ?? '' );
			$counts = ( isset( $project['counts'] ) && is_array( $project['counts'] ) ) ? $project['counts'] : array();
			$total  = 0;
			foreach ( $counts as $c ) {
				$total += (int) $c;
			}
			$facts = array( array( 'label' => 'code', 'value' => (string) ( $project['human_code'] ?? '' ) ) );
			if ( $named && ! $named['passed'] ) {
				$facts[] = array( 'label' => 'basis', 'value' => $named['basis'] );
			} elseif ( $named ) {
				/* translators: %s: a day */
				$facts[] = array( 'label' => __( 'the paperwork named', 'zorderz' ), 'value' => sprintf( __( '%s (passed)', 'zorderz' ), ZJOB_Visits::day_words( $named['date'] ) ) );
			}
			$facts[] = array( 'label' => 'status', 'value' => (string) ( $project['state'] ?? '' ) );
			$facts[] = array( 'label' => 'components', 'value' => (string) $total );
			$linked  = '' !== $pid && class_exists( 'Zjob_Appointment_Link' ) && ( Zjob_Appointment_Link::appointment_for( $pid ) > 0 || Zjob_Appointment_Link::visit_for( $pid ) > 0 );
			$facts[] = array( 'label' => 'appointment', 'value' => $linked ? 'linked' : 'none' );
			return array_slice( $facts, 0, 4 );
		}
	}
}
