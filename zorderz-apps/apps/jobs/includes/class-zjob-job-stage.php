<?php
/**
 * ZJOB_Job_Stage — what a job hears of the work before its visit: that the shop has finished its part, that the customer
 * said yes, and which stage the customer's lead is in.
 *
 * THE SHOP HAS FINISHED. When Prep says a customer's cut list is done (`zprep_cut_finished`), the open jobs it is for are
 * marked ready: their card and the opened job say since when, and a job nobody has given a day yet moves from the Future of
 * whoever does it to their Present. Where the business says which kinds of work the shop prepares (step rules, `cut`), only
 * jobs of those kinds are; else every open job of that Project. Taking the cut back takes the mark off again.
 *
 * THE CUSTOMER SAID YES (`zest_estimate_accepted`): the history of the estimate's open jobs says so, in the words of the
 * notice the seller gets, and the stage of their lead is asked for next.
 *
 * THE STAGE IN THE CRM. Off until the business turns it on (ZJOB_Rules::follows_crm()). Then the lead of every open job is
 * read, the job's own lead before the customer's, the longest not asked first: hourly, a few at a time, inside the time a
 * background pass has, and not at all while the CRM does not answer (Zdz_Sweep, Zdz_Service_Breaker). Nobody waits for it on
 * a page. A lead that cannot be read keeps the stage it had. Whose move it is in a stage is the business's own list
 * (ZJOB_Rules::moves()); a stage that is not on it, or a job without one, leaves the job where its visit puts it.
 *
 * Neither mark is a status: what may be done with a job goes by its status alone.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Job_Stage {

	const HOOK    = 'zjob_crm_stage_sweep';
	const SERVICE = 'zjob_crm';          // the breaker's name for the CRM as Jobs reads it
	const BATCH   = 8;
	const SECONDS = 20;
	const FRESH   = 900;                 // a stage asked for less than this ago is not asked for again
	const LIVE    = array( 'open', 'in_progress' );

	public static function init(): void {
		add_action( 'zprep_cut_finished', array( __CLASS__, 'on_shop_finished' ), 10, 2 );
		add_action( 'zprep_cut_state_changed', array( __CLASS__, 'on_shop_changed' ), 20, 3 );
		add_action( 'zest_estimate_accepted', array( __CLASS__, 'on_accepted' ), 20, 3 );
		add_action( self::HOOK, array( __CLASS__, 'sweep' ) );
		add_action( 'init', array( __CLASS__, 'keep_time' ) );
	}

	/** The hourly pass is there while the business wants it, and only then. */
	public static function keep_time(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( ZJOB_Rules::follows_crm() ) {
			if ( ! $next ) {
				wp_schedule_event( time() + 600, 'hourly', self::HOOK );
			}
		} elseif ( $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	private static function now(): string {
		return current_time( 'mysql', true );
	}

	/* ── the shop's part ────────────────────────────────────────────────────────────────────────────────── */

	/** The open jobs Prep's word is about: the ones it names, those of the Projects it names, those of its lead. */
	private static function jobs_of( array $refs ): array {
		global $wpdb;
		$ids = array_map( 'intval', (array) ( $refs['job_ids'] ?? array() ) );
		foreach ( class_exists( 'Zjob_Project' ) ? (array) ( $refs['project_ids'] ?? array() ) : array() as $pid ) {
			$ids = array_merge( $ids, array_map( 'intval', array_column( Zjob_Project::jobs_for( (string) $pid ), 'id' ) ) );
		}
		$ids  = array_values( array_unique( array_filter( $ids, static function ( $i ) { return $i > 0; } ) ) );
		$lead = (int) ( $refs['lead_id'] ?? 0 );
		if ( ! $ids && $lead <= 0 ) {
			return array();
		}
		// Whole numbers in the list; the statuses are fixed words.
		$which = $ids ? 'id IN (' . implode( ',', $ids ) . ')' : $wpdb->prepare( '( crm_child_lead_id = %d OR parent_lead_id = %d )', $lead, $lead );
		$rows  = $wpdb->get_results( 'SELECT id, component, ready_at FROM ' . ZJOB_DB::table() . " WHERE {$which} AND status IN ('open','in_progress')", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; whole numbers only, or prepared in the line above.
		return is_array( $rows ) ? $rows : array();
	}

	/** Of these jobs, the ones the shop prepares: those of the kinds the business names, else all. PURE. */
	public static function prepared( array $jobs, array $kinds ): array {
		$cut = array_filter( $jobs, static function ( $j ) use ( $kinds ) {
			return in_array( strtolower( (string) $j['component'] ), $kinds, true );
		} );
		return array_values( $cut ? $cut : $jobs );
	}

	/** Prep: a customer's cut list is done. @param array $refs as ZPREP_Projects::refs() makes them */
	public static function on_shop_finished( $refs, $user_id = 0 ): void {
		global $wpdb;
		try {
			$kinds = class_exists( 'ZJOB_My_Next' ) ? (array) ( ZJOB_My_Next::step_rules()['cut'] ?? array() ) : array();
			foreach ( self::prepared( self::jobs_of( (array) $refs ), $kinds ) as $j ) {
				$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . ZJOB_DB::table() . ' SET ready_at = %s, ready_by = %d, updated_at = %s WHERE id = %d AND ready_at IS NULL', self::now(), (int) $user_id, self::now(), (int) $j['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; every value is a placeholder.
				if ( $n ) {
					ZJOB_Handoff::record_event( (int) $j['id'], 'job_ready', (int) $user_id, __( 'The shop has finished its part. The job is ready.', 'zorderz' ) );
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: the shop\'s finished work could not be marked on its jobs (' . get_class( $e ) . ').' );
		}
	}

	/** Prep: how far a cut is changed. One that is no longer done is not ready. */
	public static function on_shop_changed( $lead, $state = null, $job_key = '' ): void {
		global $wpdb;
		if ( ! is_array( $state ) || 0 === strpos( (string) $job_key, 'remake:' ) || 'complete' === (string) ( $state['bench']['state'] ?? '' ) || ! class_exists( 'ZPREP_Projects' ) ) {
			return;
		}
		try {
			$any = $wpdb->get_var( 'SELECT id FROM ' . ZJOB_DB::table() . " WHERE ready_at IS NOT NULL AND status IN ('open','in_progress') LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; no values.
			foreach ( $any ? self::jobs_of( ZPREP_Projects::refs( (int) $lead, (string) $job_key ) ) : array() as $j ) {
				if ( ! empty( $j['ready_at'] ) ) {
					$wpdb->update( ZJOB_DB::table(), array( 'ready_at' => null, 'ready_by' => 0, 'updated_at' => self::now() ), array( 'id' => (int) $j['id'] ), array( '%s', '%d', '%s' ), array( '%d' ) );
					ZJOB_Handoff::record_event( (int) $j['id'], 'job_not_ready', 0, __( 'The shop took its part up again. The job is not ready yet.', 'zorderz' ) );
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: work the shop took up again could not be marked on its jobs (' . get_class( $e ) . ').' );
		}
	}

	/* ── the customer's yes ─────────────────────────────────────────────────────────────────────────────── */

	/** An estimate was accepted: its open jobs' history says so, and their lead is read next. Once an estimate, as the event is. */
	public static function on_accepted( $row, $source = '', $detail = array() ): void {
		global $wpdb;
		$row = is_array( $row ) ? $row : array( 'id' => (int) $row );
		$id  = (int) ( $row['id'] ?? 0 );
		if ( $id <= 0 || ( class_exists( 'Zjob_Project' ) && Zjob_Project::leaves_out( $id ) ) ) {
			return;
		}
		try {
			$words = __( 'The estimate was accepted.', 'zorderz' );
			if ( class_exists( 'ZJOB_Accept_Notice' ) && count( $row ) > 1 ) {
				$said  = ZJOB_Accept_Notice::words( $row, (string) $source, is_array( $detail ) ? $detail : array() );
				$words = '' !== (string) ( $said['history'] ?? '' ) ? (string) $said['history'] : $words;
			}
			$jobs = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . ZJOB_DB::table() . " WHERE estimate_id = %d AND status IN ('open','in_progress')", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the id is a placeholder.
			foreach ( (array) $jobs as $job ) {
				$wpdb->update( ZJOB_DB::table(), array( 'crm_stage_at' => null ), array( 'id' => (int) $job ), array( '%s' ), array( '%d' ) );
				/* translators: %s: what happened to the estimate, a whole sentence */
				ZJOB_Handoff::record_event( (int) $job, 'job_estimate_accepted', 0, sprintf( __( '%s The job can go ahead.', 'zorderz' ), $words ), array( 'estimate_id' => $id, 'source' => (string) $source ) );
			}
			if ( $jobs && ZJOB_Rules::follows_crm() ) {
				wp_schedule_single_event( time() + 120, self::HOOK, array( 'accepted' ) );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: an accepted estimate could not be told to its jobs (' . get_class( $e ) . ').' );
		}
	}

	/* ── the stage in the CRM ───────────────────────────────────────────────────────────────────────────── */

	/** The open jobs with a lead that were not asked about for a while, the longest first. */
	public static function waiting( int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, crm_child_lead_id, parent_lead_id, crm_stage FROM ' . ZJOB_DB::table() . " WHERE status IN ('open','in_progress') AND ( crm_child_lead_id > 0 OR parent_lead_id > 0 ) AND ( crm_stage_at IS NULL OR crm_stage_at < %s ) ORDER BY crm_stage_at IS NOT NULL, crm_stage_at ASC, id ASC LIMIT %d", gmdate( 'Y-m-d H:i:s', time() - self::FRESH ), max( 1, $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** One pass (cron). */
	public static function sweep(): void {
		if ( ! ZJOB_Rules::follows_crm() || ! ZJOB_CRM::available() || ! class_exists( 'Zdz_Sweep' ) ) {
			return;
		}
		Zdz_Sweep::run( 'zjob_crm_stage', array( __CLASS__, 'waiting' ), array( __CLASS__, 'read' ), array( 'service' => self::SERVICE, 'batch_limit' => self::BATCH, 'budget_seconds' => self::SECONDS ) );
	}

	/** Ask the CRM for one job's stage and keep it. A lead that could not be read keeps what the job says. */
	public static function read( $job ): void {
		global $wpdb;
		$job  = (array) $job;
		$id   = (int) ( $job['id'] ?? 0 );
		$lead = (int) ( $job['crm_child_lead_id'] ?? 0 );
		$lead = $lead > 0 ? $lead : (int) ( $job['parent_lead_id'] ?? 0 );
		if ( $id <= 0 || $lead <= 0 ) {
			return;
		}
		$r = ZJOB_CRM::provider()->lead_stage( $lead );
		if ( empty( $r['ok'] ) && 'read_failed' === ( $r['error'] ?? '' ) ) {
			Zdz_Service_Breaker::record_failure( self::SERVICE );
			return; // no answer: asked again next time
		}
		Zdz_Service_Breaker::record_success( self::SERVICE );
		$was = (string) ( $job['crm_stage'] ?? '' );
		$now = function_exists( 'mb_substr' ) ? mb_substr( (string) ( $r['stage'] ?? '' ), 0, 96, 'UTF-8' ) : substr( (string) ( $r['stage'] ?? '' ), 0, 96 );
		$set = array( 'crm_stage_at' => self::now() );
		if ( '' !== $now ) {
			$set['crm_stage'] = $now;
		}
		$wpdb->update( ZJOB_DB::table(), $set, array( 'id' => $id ), array_fill( 0, count( $set ), '%s' ), array( '%d' ) );
		if ( '' !== $now && ZJOB_Rules::stage_key( $now ) !== ZJOB_Rules::stage_key( $was ) ) {
			ZJOB_Handoff::record_event( $id, 'job_crm_stage', 0,
				/* translators: %s: the name of a stage in the CRM */
				sprintf( __( 'Now in "%s" in the CRM.', 'zorderz' ), $now ), array( 'from' => $was, 'to' => $now ) );
		}
	}

	/** What the business says of the stage a job is in: { stage, who, says }, or null. */
	private static function move( array $job ): ?array {
		$stage = (string) ( $job['crm_stage'] ?? '' );
		return '' !== $stage && ZJOB_Rules::follows_crm() ? ( ZJOB_Rules::moves()[ ZJOB_Rules::stage_key( $stage ) ] ?? null ) : null;
	}

	/**
	 * Is it this person's move, as the stage of the lead has it? Null when the stage decides nothing: there is none, it is
	 * not on the business's list, or the CRM is not followed. A name nobody told Jobs never takes a job out of a list.
	 */
	public static function is_move_of( array $job, int $viewer ): ?bool {
		$m = self::move( $job );
		if ( ! $m ) {
			return null;
		}
		$mine = (int) ( $job['assigned_user_id'] ?? 0 ) === $viewer;
		switch ( $m['who'] ) {
			case 'seller':
				return (int) ( $job['created_by'] ?? 0 ) === $viewer;
			case 'worker':
				return $mine;
			case 'shop': // a job handed to a named person is theirs, whatever the stage
				return $mine || ( class_exists( 'ZJOB_Scope' ) && ZJOB_Scope::TIER_SHOP === ( ZJOB_Scope::for_user( $viewer )['tier'] ?? '' ) );
		}
		return false;
	}

	/** Has this person's part gone by? Only whoever does the work can be through with an open job; the seller stays with it. PURE. */
	public static function is_behind( array $job, int $viewer ): bool {
		return (int) ( $job['created_by'] ?? 0 ) !== $viewer && (int) ( $job['assigned_user_id'] ?? 0 ) === $viewer && ! empty( $job['worker_done_at'] );
	}

	/** Has the shop finished its part of a job that is still to do? */
	public static function is_ready( array $job ): bool {
		return ! empty( $job['ready_at'] ) && in_array( (string) ( $job['status'] ?? '' ), self::LIVE, true );
	}

	/** Since when it is ready, in words, or ''. */
	public static function ready_words( array $job ): string {
		if ( ! self::is_ready( $job ) ) {
			return '';
		}
		$day = class_exists( 'ZJOB_Visits' ) ? strtok( ZJOB_Visits::when_words( (string) $job['ready_at'] ), ',' ) : substr( (string) $job['ready_at'], 0, 10 );
		/* translators: %s: a day, such as "Fri Nov 27" */
		return sprintf( __( 'Ready since %s', 'zorderz' ), $day );
	}

	/** What a card and the opened job say of the lead's stage: { stage, says } or null. */
	public static function said( array $job ): ?array {
		$stage = (string) ( $job['crm_stage'] ?? '' );
		if ( '' === $stage || ! ZJOB_Rules::follows_crm() || ! in_array( (string) ( $job['status'] ?? '' ), array( 'open', 'in_progress', 'pending_close' ), true ) ) {
			return null;
		}
		$m = self::move( $job );
		return array( 'stage' => $stage, 'says' => $m && '' !== $m['says'] ? $m['says'] : $stage );
	}
}
