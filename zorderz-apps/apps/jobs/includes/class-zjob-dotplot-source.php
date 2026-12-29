<?php
/**
 * ZJOB_Dotplot_Source: what Jobs lets a person see as dots by day (Dot Plot), and jobs as the rows of a plot.
 *
 * MARKS
 *   the steps of a job, by job or by person: handed off (by whoever made it), scheduled (by whoever booked it, on the day
 *   of the visit; booking it again moves the dot), the worker's part done (by the worker), closed out (by whoever closed
 *   it; nobody when it closed by itself)
 *   a job that carries a person's salesperson code, on the day it was handed off
 *   somebody active in the app: each line of the Activity Log, by person
 *
 * WHAT COUNTS is what the Jobs list holds: no job an administrator cleared as a test, and no test job of a Privacy View
 * account but for the two it is for. Every time in the table is UTC.
 *
 * JOBS AS ROWS are the jobs a person has to do with: made by them, theirs to do, or carrying one of their codes; a crew
 * lead's, their crew's too; an administrator's, all of them. (That the production floor may see every job is a rule of the
 * Jobs list; a plot of it is not offered.) A row is the job's number and kind, never a customer.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Dotplot_Source {

	public static function sources( $sources ) {
		$sources = is_array( $sources ) ? $sources : array();
		$job     = array( 'table' => 'zdz_jobs', 'clock' => 'utc', 'where' => array( __CLASS__, 'where' ) );
		foreach ( array(
			array( 'job.created', __( 'Job handed off', 'zorderz' ), 1, 'created_at', 'created_by', array() ),
			array( 'job.scheduled', __( 'Job scheduled for', 'zorderz' ), 2, 'scheduled_start_utc', 'scheduled_by', array( 'history' => 'current' ) ),
			array( 'job.worker_done', __( 'Worker finished', 'zorderz' ), 3, 'worker_done_at', 'assigned_user_id', array() ),
			array( 'job.closed', __( 'Job closed out', 'zorderz' ), 4, 'closed_at', 'closed_by', array( 'nobody' => true ) ),
		) as list( $key, $label, $stage, $stamp, $by, $more ) ) {
			$sources[] = array(
				'key'      => $key,
				'label'    => $label,
				'entities' => array( 'job', 'party' ),
				'family'   => 'job',
				'stage'    => (string) $stage,
				'marks'    => $more + array( 'stamp' => $stamp, 'by' => array( 'job' => 'id', 'party' => $by ) ) + $job,
			);
		}
		$sources[] = array(
			'key'      => 'job.by_sp_code',
			'label'    => __( 'Job carrying their code', 'zorderz' ),
			'entities' => array( 'party' ),
			'marks'    => array( 'stamp' => 'created_at', 'by' => array( 'party' => 'sp_code' ), 'basis' => 'code' ) + $job,
		);
		$sources[] = array(
			'key'      => 'usage.active',
			'label'    => __( 'Active in the app', 'zorderz' ),
			'entities' => array( 'party' ),
			'marks'    => array( 'table' => ZJOB_User_Log::TABLE_SLUG, 'stamp' => 'created_at', 'clock' => 'utc', 'by' => array( 'party' => 'user_id' ) ),
		);
		return $sources;
	}

	/** What the Jobs list leaves out, for this viewer. */
	public static function where( array $q ): string {
		$gone = ZJOB_Handoff::cleared_ids();
		return ( $gone ? ' AND id NOT IN (' . implode( ',', array_map( 'intval', $gone ) ) . ')' : '' ) . ZJOB_Project_PV_Test::jobs_sql( (int) $q['viewer'] );
	}

	/* ── jobs as rows ───────────────────────────────────────────────────────────────────────────────────────── */

	public static function rows( $kinds ) {
		$kinds   = is_array( $kinds ) ? $kinds : array();
		$kinds[] = array(
			'key'    => 'job',
			'label'  => __( 'A job', 'zorderz' ),
			'plural' => __( 'jobs', 'zorderz' ),
			'sorts'  => array( 'created' => __( 'When it was handed off', 'zorderz' ), 'updated' => __( 'Last changed', 'zorderz' ), 'name' => __( 'Number', 'zorderz' ) ),
			'groups' => array( 'component' => __( 'Kind of job', 'zorderz' ), 'status' => __( 'Where it stands', 'zorderz' ), 'sp_code' => __( 'Salesperson code', 'zorderz' ) ),
			'bands'  => array( 'status' => array_values( self::status_words() ) ),
			'rows'   => array( __CLASS__, 'job_rows' ),
		);
		return $kinds;
	}

	/** Where a job stands, in the order of the work. */
	private static function status_words(): array {
		return array(
			'open'          => __( 'Open', 'zorderz' ),
			'in_progress'   => __( 'In progress', 'zorderz' ),
			'pending_close' => __( 'Waiting to be closed', 'zorderz' ),
			'done'          => __( 'Done', 'zorderz' ),
			'cancelled'     => __( 'Cancelled', 'zorderz' ),
		);
	}

	/** The jobs of a plot for this person (ZDP_Access::of()), cut to them in the statement: one they may not see is not counted either. */
	public static function job_rows( array $ctx, array $args ): array {
		global $wpdb;
		$none = array( 'total' => 0, 'rows' => array() );
		$tier = (string) ( $ctx['tier'] ?? 'none' );
		if ( ! in_array( $tier, array( 'own', 'crew', 'all' ), true ) ) {
			return $none;
		}
		$where = '1 = 1';
		$vals  = array();
		if ( 'all' !== $tier ) {
			$codes = array();
			foreach ( (array) $ctx['people'] as $uid ) {
				$codes = array_merge( $codes, ZJOB_Scope::sp_codes_for( (int) $uid ) );
			}
			$cut = ZJOB_Scope::scope_predicate( array( 'tier' => $tier, 'user_ids' => (array) $ctx['people'], 'sp_codes' => $codes ) );
			if ( ! $cut ) {
				return $none; // "no rule" would be every job
			}
			list( $where, $vals ) = $cut;
		}
		$from = ZJOB_DB::table() . " WHERE {$where}" . self::where( $ctx );
		$sql  = "SELECT COUNT(*) FROM {$from}";
		$out  = array( 'total' => (int) $wpdb->get_var( $vals ? $wpdb->prepare( $sql, $vals ) : $sql ), 'rows' => array() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is $wpdb->prefix plus a fixed name; the rest is ZJOB_Scope::scope_predicate()'s placeholders and where()'s fixed text and whole numbers
		if ( ! empty( $args['count_only'] ) || ! $out['total'] ) {
			return $out;
		}
		$by  = array( 'updated' => 'updated_at', 'name' => 'id' )[ $args['orderby'] ?? '' ] ?? 'created_at';
		$sql = "SELECT id, component, status, sp_code FROM {$from} ORDER BY {$by} " . ( 'desc' === ( $args['order'] ?? '' ) ? 'DESC' : 'ASC' ) . ', id' . ( empty( $args['limit'] ) ? '' : ' LIMIT ' . (int) $args['limit'] );
		foreach ( (array) $wpdb->get_results( $vals ? $wpdb->prepare( $sql, $vals ) : $sql, ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above; the order is one of three fixed columns
			$kind          = zjob_component_label( (string) $r['component'] );
			$out['rows'][] = array(
				'key'    => (string) (int) $r['id'],
				'label'  => '#' . (int) $r['id'],
				'sub'    => $kind,
				'groups' => array( 'component' => $kind, 'status' => self::status_words()[ $r['status'] ] ?? (string) $r['status'], 'sp_code' => (string) $r['sp_code'] ),
			);
		}
		return $out;
	}
}
add_filter( 'zdz_report_sources', array( 'ZJOB_Dotplot_Source', 'sources' ) );
add_filter( 'zdz_dotplot_rows', array( 'ZJOB_Dotplot_Source', 'rows' ) );
