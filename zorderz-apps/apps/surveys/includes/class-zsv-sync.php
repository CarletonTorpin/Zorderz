<?php
/**
 * Zorderz Surveys — "Sync operator notes": what the CRM knows of each follow-up comes to the site, in steps.
 *
 * For every follow-up of the sync window (ZSV_Counts::sync_window_days(); 0: all of them), the newest first, the CRM is
 * asked for the operator's call notes and for how the lead stands. The call outcome is worked out from the notes; the
 * state says whether somebody closed the lead over there (won, lost, cancelled, deleted). A lead closed as lost,
 * cancelled, or deleted gets no review e-mail (ZSV_Dashboard::send_one() asks once more just before it sends).
 *
 * One request works through at most STEP follow-ups, or as many as BUDGET_S allows, and answers how far it got; the page
 * asks for the next step until `done`. The place is the last follow-up's number, so one that comes in meanwhile moves
 * nothing. A follow-up the CRM gave no answer about keeps what was known of it, and is counted.
 *
 * A call note that tells of a problem, seen for the first time, makes a task for the salesperson (ZSV_Tasks).
 *
 * "Excluded" is a person's word and never overwritten by a note.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Sync {

	/** Follow-ups in one request at most, and the seconds it may take (two CRM reads each). */
	const STEP     = 15;
	const BUDGET_S = 25;

	/**
	 * One step.
	 *
	 * @param int $after The number of the last follow-up of the step before; 0 = from the newest.
	 * @return array{synced:int,missed:int,looked:int,total:int,after:int,done:bool,stopped:bool} `stopped`: the CRM is not
	 *         answering, so asking for the next step now would get no further.
	 */
	public static function step( ZSV_Survey_Manager $manager, int $after = 0 ): array {
		global $wpdb;
		$t     = ZSV_DB::leads_table();
		$where = "crm_lead_id IS NOT NULL AND crm_lead_id <> ''";
		$args  = array();
		$days  = ZSV_Counts::sync_window_days();
		if ( $days > 0 ) {
			$where .= ' AND created_at >= %s';
			$args[] = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );   // created_at is the site's time
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $t is $wpdb->prefix plus a fixed table name; $where is fixed SQL whose one value is a placeholder handed over in $args.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE id > %d AND {$where}", array_merge( array( 0 ), $args ) ) );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, crm_lead_id, operator_status FROM {$t} WHERE id < %d AND {$where} ORDER BY id DESC LIMIT %d",
				array_merge( array( $after > 0 ? $after : PHP_INT_MAX ), $args, array( self::STEP ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		$out    = array( 'synced' => 0, 'missed' => 0, 'looked' => 0, 'total' => $total, 'after' => $after, 'done' => false, 'stopped' => false );
		$opened = ZSV_Budget::open( 'sync', (float) self::BUDGET_S );
		try {
			foreach ( $rows as $row ) {
				if ( ! ZSV_Budget::can_start( 2 ) ) {
					$out['stopped'] = 0 === $out['synced'];
					break;
				}
				$got = $manager->sync_operator_notes( array( $row ) )[ (int) $row['id'] ] ?? null;
				$out['looked']++;
				$out['after'] = (int) $row['id'];
				if ( null === $got ) {
					$out['missed']++;
					continue;
				}
				$out['synced']++;
				self::keep( (array) $row, $got );
				if ( 'follow_up' === ( $got['operator_status'] ?? '' ) && 'excluded' !== $row['operator_status'] && class_exists( 'ZSV_Tasks' ) ) {
					$last = trim( (string) $row['operator_status'] );
					ZSV_Tasks::from_call_note( $manager, (int) $row['id'], $last, $manager->why_held( 'follow_up', (string) $got['operator_notes'] ), get_current_user_id() );
				}
			}
		} finally {
			if ( $opened ) {
				ZSV_Budget::log_run( 'sync', $out['synced'], count( $rows ) );
				ZSV_Budget::close();
			}
		}
		$out['done'] = ! $out['stopped'] && $out['looked'] === count( $rows ) && count( $rows ) < self::STEP;
		return $out;
	}

	/** What the CRM said about one follow-up, on its row. */
	private static function keep( array $row, array $got ): void {
		global $wpdb;
		$t     = ZSV_DB::leads_table();
		$state = (string) ( $got['crm_status'] ?? '' );
		if ( ! isset( $got['operator_status'] ) ) {   // the lead is gone over there: its notes and the call's outcome stay as they were
			$wpdb->update( $t, array( 'crm_status' => $state, 'crm_synced_at' => current_time( 'mysql' ) ), array( 'id' => (int) $row['id'] ), array( '%s', '%s' ), array( '%d' ) );
			return;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name; every value is a placeholder.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} SET operator_notes = %s, crm_synced_at = %s,
				        operator_status = CASE WHEN operator_status = 'excluded' THEN operator_status ELSE %s END,
				        crm_status = CASE WHEN %s = '' THEN crm_status ELSE %s END
				 WHERE id = %d",
				(string) $got['operator_notes'],
				current_time( 'mysql' ),
				(string) $got['operator_status'],
				$state,
				$state,
				(int) $row['id']
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
