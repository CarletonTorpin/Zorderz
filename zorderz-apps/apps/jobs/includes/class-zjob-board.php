<?php
/**
 * ZJOB_Board — what the Schedule's week board and its booking sheet ask about Projects.
 *
 * The Schedule draws the board. It knows appointments and not Projects, so it asks three things, each a filter, and
 * this class is the one that answers:
 *
 *   zsch_board_needs_day( array $list, int $viewer, { from, to } )
 *       the sold work nobody has booked a day for, oldest sold first:
 *       { project_id, code, street, city, kind_label, sold_on, stage: 'install', hint: { date, time, assignee_user_id,
 *       basis } or null }
 *   zsch_board_appointment_projects( array $map, int[] $appt_ids, int $viewer )
 *       which Project each appointment is for: [ appt id => { project_id, code, street, city, kind: 'install'|'visit' } ]
 *   zsch_booked_for_origin( int $appt_id, string $ns, string $ref, int $viewer, string $kind )
 *       the visit of that kind booked already for a Project (ns 'project'), else what was handed in
 *
 * WHAT NEEDS A DAY. The customer said yes to its estimate; no install visit is on the calendar for it (a look at the
 * job before the sale does not count, nor does a visit that was cancelled); it is not finished or called off, by us or
 * by a customer who cancelled the agreement; and no job was made of it: work that was split into jobs gets its days in
 * Jobs. Not a Project with a receipt, which is the paper of finished work. And only what was sold in the last while (ZJOB_Rules' board_days; filter `zjob_board_sold_days`): older than that and
 * still with no visit, it was done some other way.
 *
 * WHAT IS NEVER IN AN ANSWER: a customer's name, business, phone or email, or an amount. A Project is its code, its
 * street and its town, as anybody writes it on a calendar. One this person may not open is simply not there. The shared
 * device is told nothing.
 *
 * LOCAL READS ONLY: the board loads while a person waits. A read that failed gives no list at all, never one that calls
 * a booked job unbooked.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/parts/class-zjob-part-stage.php';

class ZJOB_Board {

	/** The longest "needs a day" list handed back, the oldest sold first. */
	const MAX = 60;

	/** Candidates looked at before each is asked whether this person may open it. */
	const SCAN = 300;

	/** Appointments asked about at once. */
	const APPTS = 400;

	/** How long sold work with no visit stays on the list, in days (filter `zjob_board_sold_days`). */

	public static function init(): void {
		add_filter( 'zsch_board_needs_day', array( __CLASS__, 'needs_day_filter' ), 10, 3 );
		add_filter( 'zsch_board_appointment_projects', array( __CLASS__, 'projects_filter' ), 10, 3 );
		add_filter( 'zsch_booked_for_origin', array( __CLASS__, 'booked_filter' ), 10, 5 );
	}

	/* ── the three filters ───────────────────────────────────────────────────────────────────────────── */

	public static function needs_day_filter( $list, $viewer = 0, $window = array() ) {
		unset( $window ); // work that needs a day needs one whichever week is shown
		return array_merge( is_array( $list ) ? $list : array(), self::needs_day( (int) $viewer ) );
	}

	public static function projects_filter( $map, $appt_ids = array(), $viewer = 0 ) {
		return array_replace( is_array( $map ) ? $map : array(), self::projects_of( (array) $appt_ids, (int) $viewer ) );
	}

	public static function booked_filter( $appt_id, $ns = '', $ref = '', $viewer = 0, $kind = '' ) {
		if ( 'project' !== (string) $ns || ! is_scalar( $ref ) ) {
			return $appt_id; // not ours
		}
		$found = self::booked_for( (string) $ref, (int) $viewer, 'visit' === $kind ? 'visit' : 'install' );
		return $found > 0 ? $found : $appt_id;
	}

	/* ── the answers ─────────────────────────────────────────────────────────────────────────────────── */

	/** Sold work this person may open that nobody has booked a day for, oldest sold first. */
	public static function needs_day( int $viewer ): array {
		if ( ! self::asker( $viewer ) ) {
			return array();
		}
		try {
			$found = self::sold();
			$sold  = $found ? self::openable( array_keys( $found ), $viewer ) : array();
			$at    = $sold ? ZJOB_Project_Locate::rows( array_map( 'strval', array_keys( $sold ) ) ) : array();
			if ( null === $at ) {
				throw new RuntimeException( 'index' );
			}
			$out = array();
			foreach ( $found as $pid => $on ) {
				$pid = (string) $pid;
				if ( ! isset( $sold[ $pid ] ) || self::is_test( $pid, $at[ $pid ] ?? null ) || self::called_off( $sold[ $pid ] ) ) {
					continue;
				}
				$out[] = array( 'project_id' => $pid, 'code' => $sold[ $pid ]['human_code'] ) + self::where( $pid, $at[ $pid ] ?? null ) + array(
					'kind_label' => self::kind_words( $pid ),
					'sold_on'    => $on,
					'stage'      => 'install',
					'hint'       => self::hint( $pid, $viewer ),
				);
				if ( count( $out ) >= self::MAX ) {
					break;
				}
			}
			self::keep_kinds();
			return $out;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: the work that needs a day could not be read (' . get_class( $e ) . ').' );
			return array();
		}
	}

	/** [ appt id => { project_id, code, street, city, kind } ] for the appointments linked to a Project this person may open. */
	public static function projects_of( array $appt_ids, int $viewer ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $appt_ids ), static function ( $i ) {
			return $i > 0;
		} ) ) ), 0, self::APPTS );
		if ( ! $ids || ! self::asker( $viewer ) ) {
			return array();
		}
		try {
			$held = array();
			foreach ( array( 'visit' => Zjob_Appointment_Link::VISIT, 'install' => Zjob_Appointment_Link::SYSTEM ) as $kind => $system ) {
				foreach ( (array) Zjob_Project::ref_owners( $system, $ids ) as $aid => $pid ) {
					$held[ (int) $aid ] = array( (string) $pid, $kind );
				}
			}
			$open = $held ? self::openable( array_column( $held, 0 ), $viewer ) : array();
			$at   = $open ? (array) ZJOB_Project_Locate::rows( array_map( 'strval', array_keys( $open ) ) ) : array();
			$out  = array();
			foreach ( $held as $aid => list( $pid, $kind ) ) {
				if ( isset( $open[ $pid ] ) ) {
					$out[ $aid ] = array( 'project_id' => $pid, 'code' => $open[ $pid ]['human_code'] ) + self::where( $pid, $at[ $pid ] ?? null ) + array( 'kind' => $kind );
				}
			}
			return $out;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: what the visits are for could not be read (' . get_class( $e ) . ').' );
			return array();
		}
	}

	/** The visit of this kind that is booked and still on for a Project this person may open, else 0. */
	public static function booked_for( string $project_id, int $viewer, string $kind = 'install' ): int {
		if ( ! ZJOB_Project_Locate::is_id( $project_id ) || ! self::asker( $viewer ) || ! self::openable( array( $project_id ), $viewer ) ) {
			return 0;
		}
		$appt = ZJOB_Visits::live_id( $project_id, $kind );
		if ( $appt > 0 || 'install' !== $kind ) {
			return $appt;
		}
		/* Somebody may have set the time on the job's card, and the Project knows nothing of that visit. Whoever does the job, and
		   has to ask about that time, opens it; they do not book a second one beside it. */
		foreach ( Zjob_Project::jobs_for( $project_id ) as $job ) {
			$appt = in_array( (string) ( $job['status'] ?? '' ), ZJOB_Set_Time::LIVE, true ) ? ZJOB_Set_Time::asks_about( $viewer, (array) $job ) : 0;
			if ( $appt > 0 ) {
				return $appt;
			}
		}
		return 0;
	}

	/* ── pieces ──────────────────────────────────────────────────────────────────────────────────────── */

	/** Somebody signed in who is a person. */
	private static function asker( int $viewer ): bool {
		return $viewer > 0 && class_exists( 'Zjob_Project_Visibility' ) && ( ! class_exists( 'ZJOB_My_Next' ) || ZJOB_My_Next::is_person( $viewer ) );
	}

	/** The Projects among these that this person may open, by the rule that lets them read one: [ id => its facts ]. */
	private static function openable( array $pids, int $viewer ): array {
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $pids ) ) ), 200 ) as $part ) {
			$facts = Zjob_Project::brief( $part );
			if ( null === $facts ) {
				throw new RuntimeException( 'projects' );
			}
			foreach ( $facts as $pid => $p ) {
				if ( $p && Zjob_Project_Visibility::may_view_project( $viewer, $p ) ) {
					$out[ (string) $pid ] = $p;
				}
			}
		}
		return $out;
	}

	/**
	 * The sold Projects with no day: [ project id => 'Y-m-d' sold on ], oldest first. What is booked, or has jobs, is left
	 * out in the query itself, so a long history never fills the scan with work that has its day.
	 */
	private static function sold(): array {
		global $wpdb;
		if ( ! class_exists( 'ZEST_DB' ) || ! class_exists( 'Zdz_Flow_DB' ) || ! class_exists( 'ZJOB_DB' ) ) {
			return array();
		}
		$wi    = Zdz_Flow_DB::work_items();
		$refs  = Zdz_Flow_DB::refs();
		$est   = ZEST_DB::estimates_table();
		$jobs  = ZJOB_DB::table();
		$appt  = $wpdb->prefix . 'zsch_appointments';
		$words = Zjob_Project::ACCEPTED;
		$days  = max( 1, min( 3650, (int) apply_filters( 'zjob_board_sold_days', ZJOB_Rules::get( 'board_days' ) ) ) );
		$sql   = "SELECT wi.id, MIN( COALESCE( e.accepted_at, wi.created_at ) ) AS sold_at
			FROM {$wi} wi
			JOIN {$refs} r ON r.work_item_id = wi.id AND r.`system` = 'estimate' AND r.entity = 'document'
			JOIN {$est} e ON e.id = CAST( r.external_id AS UNSIGNED )
			WHERE wi.work_type = %s AND wi.tenant_id = %d AND wi.state NOT IN ( 'completed', 'cancelled' )
			  AND ( e.converted_invoice_id > 0 OR e.status IN ( " . implode( ',', array_fill( 0, count( $words ), '%s' ) ) . " ) )
			  AND COALESCE( e.accepted_at, wi.created_at ) >= %s
			  AND NOT EXISTS ( SELECT 1 FROM {$refs} r2 WHERE r2.work_item_id = wi.id AND r2.`system` = 'receipt' )
			  AND NOT EXISTS ( SELECT 1 FROM {$refs} r3 JOIN {$jobs} j ON j.id = CAST( r3.external_id AS UNSIGNED ) WHERE r3.work_item_id = wi.id AND r3.`system` = 'job' AND r3.entity = 'handoff' AND j.status <> 'cancelled' )
			  AND NOT EXISTS ( SELECT 1 FROM {$refs} r4 JOIN {$jobs} j2 ON j2.estimate_id = CAST( r4.external_id AS UNSIGNED ) WHERE r4.work_item_id = wi.id AND r4.`system` = 'estimate' AND r4.entity = 'document' AND j2.status <> 'cancelled' )";
		if ( ZJOB_Project_Marks::ready() ) { // marked finished, closed out, or cancelled by the customer
			$sql .= ' AND NOT EXISTS ( SELECT 1 FROM ' . ZJOB_Project_Marks::table() . " mk WHERE mk.project_id = wi.id AND ( mk.installed_on IS NOT NULL OR mk.closed_reason <> '' OR mk.agr_state = 'cancelled' ) )";
		}
		if ( ZJOB_Part_Stage::ready() ) { // a signed receipt proves the work; nobody made a job of it
			$sql .= ' AND NOT EXISTS ( SELECT 1 FROM ' . ZJOB_Part_Stage::table() . ' st WHERE st.project_id = wi.id AND st.receipt_proof = 1 )';
		}
		$sql  .= class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::sql( 0 ) : ''; // a Privacy View account's test is work for nobody
		$args  = array_merge( array( Zjob_Project::WORK_TYPE, Zdz_Flow_DB::tenant_id() ), $words, array( gmdate( 'Y-m-d H:i:s', ZJOB_Visits::now() - $days * 86400 ) ) );
		if ( ZJOB_Visits::there() ) {
			$sql .= "
			  AND NOT EXISTS ( SELECT 1 FROM {$refs} r5 JOIN {$appt} a ON a.id = CAST( r5.external_id AS UNSIGNED ) WHERE r5.work_item_id = wi.id AND r5.`system` = 'appointment' AND r5.entity = 'event' AND a.deleted_at IS NULL AND a.status <> 'cancelled' )";
		}
		$sql   .= '
			GROUP BY wi.id ORDER BY sold_at ASC, wi.id ASC LIMIT %d';
		$args[] = self::SCAN;
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the apps' own table names; every value is a placeholder.
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			throw new RuntimeException( 'sold' );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[ (string) $r['id'] ] = (string) Zjob_Install_Date::day_of( (string) $r['sold_at'] );
		}
		return $out;
	}

	/** Did the customer cancel the agreement? By the rule the material orders wait on; false where there is none to go by. */
	private static function called_off( array $project ): bool {
		$gate = class_exists( 'ZJOB_Order_Gate' ) ? ZJOB_Order_Gate::view( $project, $project['jobs'] ) : null;
		return ! empty( $gate['cancelled'] );
	}

	/** A test Project is never work for anybody. */
	private static function is_test( string $pid, ?array $row ): bool {
		return $row ? ! empty( $row['is_test'] ) : ZJOB_Project_Locate::is_test( $pid, Zjob_Project::customer_facts( $pid )['name'] );
	}

	/** { street, city } of a Project, from the address index or, before it is listed there, from the Project itself. */
	private static function where( string $pid, ?array $row ): array {
		return ZJOB_Visits::street_city( $row && '' !== $row['address'] ? $row['address'] : Zjob_Project::customer_facts( $pid )['address'] );
	}

	/** What a Project was sold for, in the business's own words ("Lamps, Repairs"); '' when its list names none of it. */
	public static function kind_words( string $pid ): string {
		$words = apply_filters( 'zjob_board_kind_words', self::kinds_sold( $pid ), $pid );
		return implode( ', ', array_slice( array_values( array_filter( array_map( 'strval', is_array( $words ) ? $words : array() ), 'strlen' ) ), 0, 3 ) );
	}

	/** What was read out of an estimate's lines, kept for a day: naming the items of sixty estimates takes a moment. */
	const KINDS_KEPT = 'zjob_board_kinds';

	/** @var array<string,string[]>|null */
	private static $kinds = null;

	/** @var bool */
	private static $kinds_new = false;

	/** The kinds the lines of a Project's estimates name, by the business's own list (ZJOB_Project_Types). @return string[] */
	private static function kinds_sold( string $pid ): array {
		global $wpdb;
		$types = class_exists( 'ZJOB_Project_Types' ) ? ZJOB_Project_Types::types() : array();
		$ids   = $types && class_exists( 'ZEST_Book' ) ? array_values( array_filter( array_map( 'intval', Zdz_Flow_Refs::ids( $pid, 'estimate', 'document' ) ) ) ) : array();
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; whole numbers only.
		$saved = array_map( 'strval', (array) $wpdb->get_col( 'SELECT items_json FROM ' . ZEST_DB::estimates_table() . ' WHERE id IN (' . implode( ',', $ids ) . ')' ) );
		$key   = md5( implode( "\n", $saved ) . '|' . implode( '|', array_keys( $types ) ) );
		if ( null === self::$kinds ) {
			$kept        = get_transient( self::KINDS_KEPT );
			self::$kinds = is_array( $kept ) ? $kept : array();
		}
		if ( ! isset( self::$kinds[ $key ] ) ) {
			$slugs = array();
			foreach ( $saved as $json ) {
				foreach ( array_slice( ZEST_Book::lines_from_items( $json ), 0, 40 ) as $l ) {
					$slugs = array_merge( $slugs, ZJOB_Project_Types::types_for_line( (string) $l['name'], (string) $l['description'] ) );
				}
			}
			self::$kinds[ $key ] = ZJOB_Project_Types::ordered( array_unique( $slugs ) );
			self::$kinds_new     = true;
		}
		return array_map( static function ( $s ) use ( $types ) {
			return (string) ( $types[ $s ] ?? '' );
		}, (array) self::$kinds[ $key ] );
	}

	private static function keep_kinds(): void {
		if ( self::$kinds_new ) {
			set_transient( self::KINDS_KEPT, array_slice( (array) self::$kinds, -500, null, true ), DAY_IN_SECONDS );
			self::$kinds_new = false;
		}
	}

	/** The day the paperwork names, while it has not passed. */
	private static function hint( string $pid, int $viewer ): ?array {
		$h = ZJOB_Visits::suggested( $pid, $viewer );
		return $h && ! $h['passed'] ? array_intersect_key( $h, array_flip( array( 'date', 'time', 'assignee_user_id', 'basis' ) ) ) : null;
	}
}
