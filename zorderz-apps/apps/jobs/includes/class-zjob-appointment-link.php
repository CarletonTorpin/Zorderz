<?php
/**
 * Zjob_Appointment_Link — the one writer of the `appointment` and `visit` refs, and the reverse-link helpers.
 *
 * It binds a Scheduler appointment to a Project through the Flow ref map (Zdz_Flow_Refs), so a bare calendar entry can
 * be read back as a Project's install date (Zjob_Install_Date) and a Project can be born linked (Zjob_Schedule_Context).
 *
 * TWO KINDS OF VISIT, APART. `appointment` is the install: the visit that does the work. Every reader of an install
 * date (Prep's paper, My next, the schedule panel) reads only that one. `visit` is a look at the job before it is sold.
 * A Project holds one of each, so a visit booked on a quote is never printed as an install date and never stands in the
 * way of booking the real install. Which one an appointment is: what it was booked as (the Scheduler's own mark), else,
 * for an ordinary appointment, what going to that Project is for now (Zjob_Schedule_Context::kind_for_project()).
 *
 * TWO GATES, BOTH FAIL-CLOSED, on every write:
 *   GATE 1  Zjob_Project_Visibility::actor_may_use_project()  — the Project gains a date Prep prints;
 *           only someone who may use the Project may link it. (The easy gate to forget, and the one
 *           that reaches PAPER — a wrong link prints a wrong install date on a cut sheet.)
 *   GATE 2  ZSCH_Appointments::can_modify()                   — the estimate #/address land on a
 *           SHARED calendar; only someone who may modify the appointment may bind it. Called through
 *           is_callable(), so while the Scheduler does not publish can_modify() this fails CLOSED
 *           (the link is simply inert, never open).
 *
 * ONE OF EACH PER PROJECT, ONE LINK PER APPOINTMENT. A re-attach to the same Project with a different
 * appointment of that kind is a MOVE (reports moved_from). An appointment this Project holds as the other
 * kind is moved to the right one, never kept under both. An attempt to bind an appointment another Project
 * already holds, as either kind, is refused as 'owned_by_other'.
 *
 * NO MONEY on a calendar copy. backfill_event() APPENDS, never replaces (a typed title/location
 * wins), and carries only the customer name/address a dispatch entry needs — never a figure. These
 * events sync to personal calendars: a money value here is a hard geo-PII violation.
 *
 * NOTHING AUTO-ATTACHES. suggest() reads the customer name off an event title and OFFERS candidate
 * Projects (the Schedule's editor shows them); only attach() (with an actor and both gates) writes.
 *
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Zjob_Appointment_Link' ) ) {

	class Zjob_Appointment_Link {

		/** The install's ref namespace, and the look before the sale's (both registered by Zjob_Project). */
		const SYSTEM = 'appointment';
		const VISIT  = 'visit';
		const ENTITY = 'event';

		/* ===================================================================
		 * READ / REVERSE-LINK
		 * =================================================================== */

		/**
		 * The install's appointment id (0 when none). Kept one-per-project by attach(), which drops the
		 * earlier link when it moves; should two ever be found, the first recorded wins.
		 *
		 * @param string $project_id
		 * @return int
		 */
		public static function appointment_for( string $project_id ): int {
			return self::held( $project_id, self::SYSTEM );
		}

		/** The appointment id of the look before the sale (0 when none). Never read as an install. */
		public static function visit_for( string $project_id ): int {
			return self::held( $project_id, self::VISIT );
		}

		/** The appointment a Project holds of one kind: 'visit', or the install for anything else. */
		public static function booked_for( string $project_id, string $kind ): int {
			return self::held( $project_id, self::system_of( $kind ) );
		}

		/** The ref namespace of a kind of visit. PURE. */
		public static function system_of( string $kind ): string {
			return self::VISIT === $kind ? self::VISIT : self::SYSTEM;
		}

		private static function held( string $project_id, string $system ): int {
			if ( '' === $project_id || ! class_exists( 'Zdz_Flow_Refs' ) ) {
				return 0;
			}
			foreach ( Zdz_Flow_Refs::for( $project_id, $system, self::ENTITY ) as $r ) {
				$ext = (int) ( $r['external_id'] ?? 0 );
				if ( $ext > 0 ) {
					return $ext;
				}
			}
			return 0;
		}

		/**
		 * Batch reverse lookup: project_id => appointment_id (0 when a project has none).
		 *
		 * @param array $project_ids
		 * @return array<string,int>
		 */
		public static function appointments_for( array $project_ids ): array {
			$ids = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), 'strlen' ) ) );
			$out = array_fill_keys( $ids, 0 );
			if ( ! $ids || ! class_exists( 'Zdz_Flow_Refs' ) || ! class_exists( 'Zdz_Flow_DB' ) ) {
				return $out;
			}
			global $wpdb;
			foreach ( array_chunk( $ids, 500 ) as $part ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table is the app's own; one %s per id.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Zdz_Flow_DB::refs() . ' WHERE `system` = %s AND entity = %s AND work_item_id IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', array_merge( array( self::SYSTEM, self::ENTITY ), $part ) ), ARRAY_A );
				$by   = array();
				foreach ( is_array( $rows ) ? $rows : array() as $r ) {
					$by[ (string) $r['work_item_id'] ][] = $r;
				}
				foreach ( $by as $pid => $refs ) {   // the first recorded, as held() has it
					usort( $refs, static function ( $a, $b ) {
						return (int) ( $a['ref_seq'] ?? 0 ) <=> (int) ( $b['ref_seq'] ?? 0 );
					} );
					$out[ $pid ] = (int) ( array_values( array_filter( array_column( $refs, 'external_id' ) ) )[0] ?? 0 );
				}
			}
			return $out;
		}

		/**
		 * Which Project owns (system, external_id)? The canonical resolver used by the install-date arms — it
		 * resolves the entity for ANY registered system (core or a pack-added provider ns), not just the
		 * container's built-ins.
		 *
		 * @param string $system
		 * @param string $external_id
		 * @return string project id, or '' when none.
		 */
		public static function project_for( string $system, string $external_id ): string {
			$entity = self::entity_for_system( $system );
			if ( '' === $entity || ! class_exists( 'Zdz_Flow_Refs' ) ) {
				return '';
			}
			$id = Zdz_Flow_Refs::get( $system, $entity, (string) $external_id );
			return null === $id ? '' : (string) $id;
		}

		/** Which Project holds this appointment as its install? */
		public static function project_for_appointment( int $appt_id ): string {
			return self::project_for( self::SYSTEM, (string) $appt_id );
		}

		/** Which Project holds this appointment as its look before the sale? */
		public static function visit_project_for( int $appt_id ): string {
			return self::project_for( self::VISIT, (string) $appt_id );
		}

		/**
		 * The Project an appointment is linked to, and as what: { project_id: '' when none, kind: 'install' | 'visit' | '' }.
		 *
		 * @return array{project_id:string,kind:string}
		 */
		public static function linked_project( int $appt_id ): array {
			$pid = $appt_id > 0 ? self::project_for_appointment( $appt_id ) : '';
			if ( '' !== $pid ) {
				return array( 'project_id' => $pid, 'kind' => 'install' );
			}
			$pid = $appt_id > 0 ? self::visit_project_for( $appt_id ) : '';
			return array( 'project_id' => $pid, 'kind' => '' !== $pid ? 'visit' : '' );
		}

		/**
		 * Is this appointment an install or a look before the sale, for this Project? THE ONE RULE, whichever road links it:
		 * what it was booked as, and for an ordinary appointment what the Project needs a visit for at this moment.
		 *
		 * @param array $appt the appointment's row
		 * @return string 'install' | 'visit'
		 */
		public static function kind_of( array $appt, string $project_id ): string {
			$kind = class_exists( 'ZSCH_Booking' ) && is_callable( array( 'ZSCH_Booking', 'kind_of_row' ) )
				? (string) ZSCH_Booking::kind_of_row( $appt )
				: (string) ( $appt['visit_kind'] ?? '' );
			if ( 'install' !== $kind && 'visit' !== $kind ) {
				$kind = class_exists( 'Zjob_Schedule_Context' ) ? Zjob_Schedule_Context::kind_for_project( $project_id ) : '';
			}
			return 'visit' === $kind ? 'visit' : 'install';
		}

		/**
		 * The registered entity for a namespace system. Core container namespaces first
		 * (estimate, appointment, lead, ...), then any pack-registered provider namespace (a CRM's lead).
		 *
		 * @param string $system
		 * @return string entity, or '' when the system is not registered.
		 */
		public static function entity_for_system( string $system ): string {
			$system = function_exists( 'sanitize_key' ) ? sanitize_key( $system ) : strtolower( trim( $system ) );
			if ( '' === $system ) {
				return '';
			}
			if ( class_exists( 'Zjob_Project' ) && is_callable( array( 'Zjob_Project', 'entity_for' ) ) ) {
				$e = Zjob_Project::entity_for( $system );
				if ( '' !== $e ) {
					return $e;
				}
			}
			if ( class_exists( 'Zdz_Flow_Refs' ) && is_callable( array( 'Zdz_Flow_Refs', 'namespaces' ) ) ) {
				foreach ( Zdz_Flow_Refs::namespaces() as $ns ) {
					if ( ( $ns['system'] ?? '' ) === $system ) {
						return (string) ( $ns['entity'] ?? '' );
					}
				}
			}
			return '';
		}

		/* ===================================================================
		 * WRITE — double-gated. attach / detach / forget.
		 * =================================================================== */

		/**
		 * Link an appointment to a Project, as its install or as its look before the sale (kind_of()).
		 * Double-gated; a re-attach with a different appointment of that kind is a MOVE (reports moved_from).
		 * Idempotent when the same pair is already linked.
		 *
		 * @param string $project_id
		 * @param int    $appt_id
		 * @param int    $viewer     the acting user.
		 * @return array{ok:bool,error?:string,project_id?:string,appt_id?:int,kind?:string,moved_from?:int,owner?:string}
		 */
		public static function attach( string $project_id, int $appt_id, int $viewer ): array {
			$project_id = (string) $project_id;
			if ( '' === $project_id || $appt_id <= 0 || $viewer <= 0 ) {
				return array( 'ok' => false, 'error' => 'bad_args' );
			}
			if ( ! class_exists( 'Zjob_Project' ) || ! class_exists( 'Zdz_Flow_Refs' ) ) {
				return array( 'ok' => false, 'error' => 'unavailable' );
			}
			$project = Zjob_Project::get( $project_id );
			if ( ! is_array( $project ) ) {
				return array( 'ok' => false, 'error' => 'no_project' );
			}
			// GATE 1 — may this viewer use this Project? (the gate that reaches paper.)
			if ( ! self::gate_project( $viewer, $project ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_project' );
			}
			// GATE 2 — the appointment must exist and be modifiable by this actor (shared calendar).
			$appt = self::appointment_raw( $appt_id );
			if ( ! is_array( $appt ) ) {
				return array( 'ok' => false, 'error' => 'no_appointment' );
			}
			if ( ! self::gate_appointment( $viewer, $appt ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_appointment' );
			}
			// Where only whoever is in charge sets times, a loose appointment does not become the visit of the work either.
			if ( ! ZJOB_Set_Time::may_book( $viewer, $project_id ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_appointment' );
			}
			/* Nor does the link make the time theirs. Whoever asks for another time ties a loose visit to a customer's Project as
			   before; they move none from one Project to another, and tie none to a Project they made: its time would be theirs to
			   change then (ZJOB_Set_Time::is_theirs()). */
			if ( ZJOB_Set_Time::is_anothers( $viewer, $appt ) ) {
				$of = (string) self::linked_project( $appt_id )['project_id'];
				if ( '' !== $of ? $of !== $project_id : $viewer === (int) ( $project['created_by'] ?? 0 ) ) {
					return array( 'ok' => false, 'error' => 'forbidden_appointment' );
				}
			}
			// A Privacy View account's test Project takes only a visit made for it, and any other Project only an ordinary one.
			if ( class_exists( 'ZJOB_Project_PV_Test' ) && ! ZJOB_Project_PV_Test::visit_fits( $appt, $project_id ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_appointment' );
			}

			$kind   = self::kind_of( $appt, $project_id );
			$system = self::system_of( $kind );
			$other  = self::system_of( 'visit' === $kind ? 'install' : 'visit' );
			$owner  = self::project_for( $other, (string) $appt_id );
			if ( '' !== $owner && $owner !== $project_id ) {
				return array( 'ok' => false, 'error' => 'owned_by_other', 'owner' => $owner );
			}
			$prev = self::held( $project_id, $system ); // detect a move.
			$was  = $prev > 0 && $prev !== $appt_id ? self::appointment_raw( $prev ) : null;
			if ( is_array( $was ) && empty( $was['deleted_at'] ) && ( ! self::gate_appointment( $viewer, $was ) || ZJOB_Set_Time::is_anothers( $viewer, $was ) ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_appointment' ); // nor does a visit take the place of one that is not theirs to change
			}
			try {
				if ( ! Zdz_Flow_Refs::put( $project_id, $system, self::ENTITY, (string) $appt_id, array( 'sync_state' => 'linked' ) ) ) {
					return array( 'ok' => false, 'error' => 'link_failed' );
				}
			} catch ( \Throwable $e ) {
				// A different Project already owns this appointment (UNIQUE) — surface, never shadow.
				if ( class_exists( 'Zdz_Flow_Ref_Conflict' ) && $e instanceof Zdz_Flow_Ref_Conflict ) {
					return array( 'ok' => false, 'error' => 'owned_by_other', 'owner' => $e->winner() );
				}
				return array( 'ok' => false, 'error' => 'link_failed' );
			}

			$out = array( 'ok' => true, 'project_id' => $project_id, 'appt_id' => $appt_id, 'kind' => $kind );
			if ( '' !== $owner ) {
				// Held here as the other kind until now (a quote since sold): one link, so that one goes once this is stored.
				self::forget( $project_id, $appt_id, $other );
			}
			if ( $prev > 0 && $prev !== $appt_id ) {
				// A Project has one linked appointment of a kind: the earlier link goes once the new one is stored.
				self::forget( $project_id, $prev, $system );
				$out['moved_from'] = $prev;
			}
			return $out;
		}

		/**
		 * Unlink a Project's appointment of one kind. Gated on the Project (a viewer who may use it may unlink it).
		 *
		 * @param string $project_id
		 * @param int    $viewer
		 * @param string $kind       'install' or 'visit'
		 * @return array{ok:bool,error?:string}
		 */
		public static function detach( string $project_id, int $viewer, string $kind = 'install' ): array {
			$project_id = (string) $project_id;
			if ( '' === $project_id || $viewer <= 0 || ! class_exists( 'Zjob_Project' ) ) {
				return array( 'ok' => false, 'error' => 'bad_args' );
			}
			$project = Zjob_Project::get( $project_id );
			if ( ! is_array( $project ) ) {
				return array( 'ok' => false, 'error' => 'no_project' );
			}
			if ( ! self::gate_project( $viewer, $project ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_project' );
			}
			// Off the Project, whoever asks for another time could book it again for when they like.
			$appt = self::appointment_raw( self::booked_for( $project_id, $kind ) );
			if ( is_array( $appt ) && empty( $appt['deleted_at'] ) && ZJOB_Set_Time::is_anothers( $viewer, $appt ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_appointment' );
			}
			self::forget( $project_id, null, self::system_of( $kind ) );
			return array( 'ok' => true );
		}

		/**
		 * Remove a Project's appointment ref, unconditionally (an internal cleanup, e.g. the drift
		 * subscriber after a Scheduler-side delete — not an actor action, so no gate). Optionally scoped
		 * to one appointment id so a stale delete cannot drop a ref that has since moved on.
		 *
		 * NOTE: Zdz_Flow_Refs has no delete verb; this performs the scoped DELETE directly on
		 * the ref table (a data operation, backticked column names via $wpdb->delete).
		 *
		 * @param string   $project_id
		 * @param int|null $appt_id when >0, only forget a ref pointing at exactly this appointment.
		 * @param string   $system  SYSTEM (the install) or VISIT.
		 * @return bool
		 */
		public static function forget( string $project_id, ?int $appt_id = null, string $system = self::SYSTEM ): bool {
			global $wpdb;
			if ( '' === $project_id || ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) ) {
				return false;
			}
			$table = Zdz_Flow_DB::refs();
			$where = array(
				'work_item_id' => $project_id,
				'system'       => self::VISIT === $system ? self::VISIT : self::SYSTEM,
				'entity'       => self::ENTITY,
			);
			if ( null !== $appt_id && $appt_id > 0 ) {
				$where['external_id'] = (string) $appt_id;
			}
			$wpdb->delete( $table, $where );
			return true;
		}

		/* ===================================================================
		 * BACKFILL — append-never-replace; NO money.
		 * =================================================================== */

		/**
		 * Fill an EMPTY appointment title/location from the linked Project's customer block. Appends,
		 * never replaces (a typed title/location wins). Carries only the customer name/address a
		 * dispatch entry needs — NEVER a money figure. Double-gated like attach().
		 *
		 * @param int $appt_id
		 * @param int $viewer
		 * @return array{ok:bool,error?:string,filled?:array,noop?:bool}
		 */
		public static function backfill_event( int $appt_id, int $viewer ): array {
			if ( $appt_id <= 0 || $viewer <= 0 ) {
				return array( 'ok' => false, 'error' => 'bad_args' );
			}
			$pid = self::project_for_appointment( $appt_id );
			if ( '' === $pid || ! class_exists( 'Zjob_Project' ) ) {
				return array( 'ok' => false, 'error' => 'no_link' );
			}
			$project = Zjob_Project::get( $pid );
			if ( ! is_array( $project ) || ! self::gate_project( $viewer, $project ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_project' );
			}
			$appt = self::appointment_raw( $appt_id );
			if ( ! is_array( $appt ) || ! self::gate_appointment( $viewer, $appt ) ) {
				return array( 'ok' => false, 'error' => 'forbidden_appointment' );
			}

			// Read the RAW customer fields (the escaped customer_block is for HTML; the Scheduler
			// sanitizes what we pass). Never read or pass any money field.
			$jobs = Zjob_Project::jobs_for( $pid );
			$j0   = is_array( $jobs ) && ! empty( $jobs ) ? (array) $jobs[0] : array();
			$name = trim( (string) ( $j0['customer_name'] ?? '' ) );
			$addr = trim( (string) ( $j0['customer_address'] ?? '' ) );

			$update = array();
			if ( '' === trim( (string) ( $appt['title'] ?? '' ) ) ) {
				$title = self::compose_title( $project, $name );
				if ( '' !== $title ) {
					$update['title'] = $title;
				}
			}
			if ( '' === trim( (string) ( $appt['location'] ?? '' ) ) && '' !== $addr ) {
				$update['location'] = $addr;
			}
			if ( empty( $update ) ) {
				return array( 'ok' => true, 'noop' => true );
			}
			if ( ! is_callable( array( 'ZSCH_Appointments', 'update' ) ) ) {
				return array( 'ok' => false, 'error' => 'scheduler_unavailable' );
			}
			$res = ZSCH_Appointments::update( $viewer, $appt_id, $update );
			return array(
				'ok'     => ! empty( $res['success'] ),
				'error'  => (string) ( $res['error'] ?? '' ),
				'filled' => array_keys( $update ),
			);
		}

		/* ===================================================================
		 * SEARCH — "which job?", asked by the calendar.
		 * =================================================================== */

		/** Projects one search answers with, and how many it looks at. */
		const SEARCH_MAX  = 12;
		const SEARCH_LOOK = 120;

		/**
		 * The Projects a few typed words may mean (part of a customer's name, of an address, or a Project's code) that this
		 * person may book for: { id, code, customer_name, customer_address, appointment_id }, the newest first, at most
		 * SEARCH_MAX. `appointment_id` is the visit already booked of the kind the Project needs now, 0 for none. The address
		 * index answers; a Project it has not listed yet is read from its own jobs and estimate. Gated as booking is: seeing a
		 * Project through a reading grant is not enough.
		 */
		public static function search( string $words, int $viewer ): array {
			$words = trim( $words );
			if ( '' === $words || $viewer <= 0 || ! class_exists( 'Zjob_Project' ) || ! class_exists( 'Zjob_Project_Visibility' ) ) {
				return array();
			}
			$ids  = class_exists( 'ZJOB_Project_Locate' ) ? ZJOB_Project_Locate::search( $words, self::SEARCH_LOOK ) : array();
			$ids  = array_values( array_unique( array_merge( $ids, self::hub_matches( $words, $viewer ), self::unlisted_matches( $words, $viewer ) ) ) );
			$who  = $ids ? Zjob_Project::brief( $ids ) : array();
			$rows = array();
			foreach ( $ids as $pid ) {
				$p = $who[ $pid ] ?? null;
				if ( ! $p || ! self::gate_project( $viewer, $p ) ) {
					continue;
				}
				$f      = Zjob_Project::customer_facts( $pid );
				$kind   = class_exists( 'Zjob_Schedule_Context' ) ? Zjob_Schedule_Context::kind_for_project( $pid ) : 'install';
				$rows[] = array(
					'id'               => $pid,
					'code'             => $p['human_code'],
					'customer_name'    => '' !== $f['name'] ? $f['name'] : $f['business'],
					'customer_address' => $f['address'],
					'appointment_id'   => class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::live_id( $pid, $kind ) : self::booked_for( $pid, $kind ),
				);
				if ( count( $rows ) >= self::SEARCH_MAX ) {
					break;
				}
			}
			return $rows;
		}

		/** What the Projects page's own search finds (a document's number as well), where it has one. @return string[] */
		private static function hub_matches( string $words, int $viewer ): array {
			if ( ! class_exists( 'ZJOB_Part_Stage' ) || ! is_callable( array( 'ZJOB_Part_Stage', 'search' ) ) ) {
				return array();
			}
			return array_values( array_filter( array_map( 'strval', array_column( (array) ZJOB_Part_Stage::search( $words, $viewer, self::SEARCH_MAX ), 'id' ) ), 'strlen' ) );
		}

		/** Matches among this person's Projects that the address index has no row for yet. @return string[] */
		private static function unlisted_matches( string $words, int $viewer ): array {
			$codes = array();
			foreach ( Zjob_Project::list_for( $viewer, array( 'limit' => self::SEARCH_LOOK ) ) as $p ) {
				$codes[ (string) $p['id'] ] = (string) ( $p['human_code'] ?? '' );
			}
			$listed = class_exists( 'ZJOB_Project_Locate' ) ? (array) ZJOB_Project_Locate::rows( array_map( 'strval', array_keys( $codes ) ) ) : array();
			$words  = self::fold( $words );
			$out    = array();
			foreach ( array_diff_key( $codes, $listed ) as $pid => $code ) {
				if ( false !== strpos( self::fold( $code . "\n" . implode( "\n", Zjob_Project::customer_facts( (string) $pid ) ) ), $words ) ) {
					$out[] = (string) $pid;
				}
			}
			return $out;
		}

		/** Words as they are looked for: small letters without their accents, as the database compares them ("jose" finds "José"). */
		private static function fold( string $s ): string {
			$s = function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s;
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		}

		/* ===================================================================
		 * SUGGEST — advisory only; NOTHING auto-attaches.
		 * =================================================================== */

		/**
		 * Offer candidate Projects for a bare appointment: what search() finds for the customer its title names. Returns the
		 * parsed name and the search's rows; it writes NOTHING, only attach() links. A name of under three letters is too
		 * little to guess from.
		 *
		 * @param int $appt_id
		 * @param int $viewer
		 * @return array{ok:bool,customer?:string,candidates?:array,error?:string}
		 */
		public static function suggest( int $appt_id, int $viewer ): array {
			if ( $appt_id <= 0 || $viewer <= 0 || ! class_exists( 'Zjob_Project' ) ) {
				return array( 'ok' => false, 'error' => 'bad_args' );
			}
			$appt = self::appointment_raw( $appt_id );
			if ( ! is_array( $appt ) ) {
				return array( 'ok' => false, 'error' => 'no_appointment' );
			}
			$name = self::customer_from_title( (string) ( $appt['title'] ?? '' ) );
			$long = function_exists( 'mb_strlen' ) ? mb_strlen( $name, 'UTF-8' ) : strlen( $name );
			return array( 'ok' => true, 'customer' => $name, 'candidates' => $long >= 3 ? self::search( $name, $viewer ) : array() );
		}

		/* ===================================================================
		 * INTERNAL
		 * =================================================================== */

		/**
		 * GATE 1: relationship != none (fail-closed when the visibility engine is absent). A Privacy View account's test
		 * Project goes on the calendar only by one of the two, and only while the Schedule can hide the visit.
		 */
		private static function gate_project( int $viewer, array $project ): bool {
			if ( ! class_exists( 'Zjob_Project_Visibility' ) || ! Zjob_Project_Visibility::actor_may_use_project( $viewer, $project ) ) {
				return false;
			}
			return ! class_exists( 'ZJOB_Project_PV_Test' ) || ! ZJOB_Project_PV_Test::may_be_test( $project ) || ZJOB_Project_PV_Test::calendar_open( $viewer, $project );
		}

		/**
		 * GATE 2: the actor may modify the appointment. Uses is_callable() so a still-private (not-yet-
		 * published) can_modify() reads as UNAVAILABLE and the gate fails CLOSED — never open.
		 */
		private static function gate_appointment( int $viewer, array $appt ): bool {
			if ( ! is_callable( array( 'ZSCH_Appointments', 'can_modify' ) ) ) {
				return false; // the Scheduler does not publish can_modify() — fail closed.
			}
			return (bool) ZSCH_Appointments::can_modify( $viewer, $appt );
		}

		/** The raw appointment row, or null (guarded). */
		private static function appointment_raw( int $appt_id ) {
			if ( ! class_exists( 'ZSCH_Appointments' ) || ! is_callable( array( 'ZSCH_Appointments', 'get_raw' ) ) ) {
				return null;
			}
			$raw = ZSCH_Appointments::get_raw( $appt_id );
			return is_array( $raw ) ? $raw : null;
		}

		/**
		 * The appointment's title: the customer's name, else the Project's code. A business with a
		 * convention of its own (an estimate number after the name, say) writes it on the
		 * `zjob_appointment_title` filter. Never an amount.
		 */
		private static function compose_title( array $project, string $customer_name ): string {
			$default = '' !== $customer_name ? $customer_name : (string) ( $project['human_code'] ?? '' );
			$title   = function_exists( 'apply_filters' )
				? (string) apply_filters( 'zjob_appointment_title', $default, $project, $customer_name )
				: $default;
			$title = trim( $title );
			return function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 200 ) : substr( $title, 0, 200 );
		}

		/** Parse the customer token from an event title ("<component> - <customer>" / "<customer> — ..."). */
		private static function customer_from_title( string $title ): string {
			$title = trim( $title );
			if ( '' === $title ) {
				return '';
			}
			// Prefer the segment after the last " - " (the ZJOB_Scheduler title convention).
			$pos = strrpos( $title, ' - ' );
			if ( false !== $pos ) {
				$tail = trim( substr( $title, $pos + 3 ) );
				if ( '' !== $tail ) {
					return $tail;
				}
			}
			// Else the segment before an em-dash annotation.
			$pos = strpos( $title, ' — ' );
			if ( false !== $pos ) {
				$head = trim( substr( $title, 0, $pos ) );
				if ( '' !== $head ) {
					return $head;
				}
			}
			return $title;
		}
	}
}
