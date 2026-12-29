<?php
/**
 * Zorderz Surveys — what the widget lists: the follow-ups page by page, the batches with what became of them, and
 * everything the site keeps of one customer (the card).
 *
 * Reading only. Who may ask is ZSV_Dashboard's question; the list itself has no address in it, the card has: it is one
 * customer, opened by a person.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_List {

	/** Follow-ups on one page of the list (a batch opens at most 50, so a batch is one page), and batches on one page. */
	const PAGE         = 30;
	const BATCH_PAGE   = 50;
	const BATCHES_PAGE = 10;

	const COLUMNS = 'id, batch_id, first_name, last_name, email, city, pipeline, operator_status, operator_notes, work_description, crm_lead_id, crm_status, email_sent_at, email_send_log, review_left, review_source, picked, unscreened, job_count, escalated_at, created_at';

	/**
	 * From when on a follow-up is listed as waiting: one made before the time a sync looks back over is not asked about
	 * any more, so nothing would ever take it off the list.
	 */
	public static function waiting_since(): string {
		$days = ZSV_Counts::sync_window_days();
		return $days > 0 ? wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) : '1970-01-01 00:00:00';   // created_at is the site's time
	}

	/** A follow-up that has waited too long (the daily sweep marks it), and that still waits. */
	private static function waiting_sql(): string {
		return "escalated_at IS NOT NULL AND created_at >= '" . self::waiting_since() . "' AND email_sent_at IS NULL AND ( review_left = 0 OR review_left IS NULL ) AND COALESCE(operator_status, '') <> 'excluded'
			AND ( crm_status IS NULL OR LOWER(crm_status) NOT IN ('won','lost','cancelled','canceled','deleted') )";
	}

	/**
	 * One page, the newest first.
	 *
	 * @param int  $batch   Only this batch (0: all).
	 * @param bool $waiting Only the ones that have waited too long.
	 * @param int  $page    From 1.
	 * @return array{rows:array[],total:int,page:int,more:bool,waiting:int}
	 */
	public static function page( int $batch = 0, bool $waiting = false, int $page = 1 ): array {
		global $wpdb;
		$t     = ZSV_DB::leads_table();
		$size  = $batch > 0 ? self::BATCH_PAGE : self::PAGE;
		$page  = max( 1, $page );
		$where = $waiting ? self::waiting_sql() : '1 = 1';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is $wpdb->prefix plus a fixed table name; $where, waiting_sql() and COLUMNS are fixed SQL (with a time of this site's own clock in it); every value from a request is a placeholder.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE ( %d = 0 OR batch_id = %d ) AND {$where}", $batch, $batch ) );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT ' . self::COLUMNS . " FROM {$t} WHERE ( %d = 0 OR batch_id = %d ) AND {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $batch, $batch, $size, ( $page - 1 ) * $size ),
			ARRAY_A
		);
		$late  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE " . self::waiting_sql() );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$apart = ZSV_Send_Once::unrecorded();
		$marks = ZSV_Send_Once::marks( $rows );   // the address is read for this and is not sent to the page
		$calls = new ZSV_Survey_Manager( new stdClass() );
		$out   = array();
		foreach ( $rows as $r ) {
			$out[] = ZSV_Dashboard::recent_row( (array) $r, $apart, $marks[ (int) $r['id'] ] ?? null ) + array(
				'batch'      => (int) $r['batch_id'],
				'service'    => (string) $r['pipeline'],
				'in_crm'     => (int) $r['crm_lead_id'] > 0,
				'why'        => $calls->why_held( (string) $r['operator_status'], (string) $r['operator_notes'] ),
				'picked'     => ! empty( $r['picked'] ),
				'unscreened' => ! empty( $r['unscreened'] ),
				'jobs'       => max( 1, (int) $r['job_count'] ),
				'late'       => ! empty( $r['escalated_at'] ),
			);
		}
		return array( 'rows' => $out, 'total' => $total, 'page' => $page, 'more' => $page * $size < $total, 'waiting' => $late );
	}

	/**
	 * The batches, the newest first, each with what became of its follow-ups.
	 *
	 * @return array{batches:array[],more:bool} One: id, day, status, follow_ups, emailed, reviewed, by (outcome => how many).
	 */
	public static function batches( int $page = 1 ): array {
		global $wpdb;
		$b    = ZSV_DB::batches_table();
		$t    = ZSV_DB::leads_table();
		$page = max( 1, $page );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $b and $t are $wpdb->prefix plus fixed table names; the ids are one %d each.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, status, leads_created FROM {$b} ORDER BY id DESC LIMIT %d OFFSET %d", self::BATCHES_PAGE + 1, ( $page - 1 ) * self::BATCHES_PAGE ), ARRAY_A );
		$more = count( $rows ) > self::BATCHES_PAGE;
		$rows = array_slice( $rows, 0, self::BATCHES_PAGE );
		$ids  = array_map( static function ( $r ) { return (int) $r['id']; }, $rows );
		$has  = array();
		if ( $ids ) {
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			foreach ( (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT batch_id, COALESCE(NULLIF(operator_status, ''), 'not_contacted') AS outcome, COUNT(*) AS n,
					        SUM( CASE WHEN email_sent_at IS NOT NULL THEN 1 ELSE 0 END ) AS emailed, SUM( CASE WHEN review_left = 1 THEN 1 ELSE 0 END ) AS reviewed
					 FROM {$t} WHERE batch_id IN ({$in}) GROUP BY batch_id, COALESCE(NULLIF(operator_status, ''), 'not_contacted')",
					$ids
				),
				ARRAY_A
			) as $x ) {
				$h                            = $has[ (int) $x['batch_id'] ] ?? array( 'n' => 0, 'emailed' => 0, 'reviewed' => 0, 'by' => array() );
				$h['n']                      += (int) $x['n'];
				$h['emailed']                += (int) $x['emailed'];
				$h['reviewed']               += (int) $x['reviewed'];
				$h['by'][ (string) $x['outcome'] ] = (int) $x['n'];
				$has[ (int) $x['batch_id'] ]  = $h;
			}
		}
		// phpcs:enable
		$out = array();
		foreach ( $rows as $r ) {
			$h     = $has[ (int) $r['id'] ] ?? array( 'n' => 0, 'emailed' => 0, 'reviewed' => 0, 'by' => array() );
			$out[] = array(
				'id'         => (int) $r['id'],
				'day'        => ZSV_Settings::stamp_local( (string) $r['created_at'], true ),
				'status'     => (string) $r['status'],
				'follow_ups' => $h['n'],
				'emailed'    => $h['emailed'],
				'reviewed'   => $h['reviewed'],
				'by'         => (object) $h['by'],
			);
		}
		return array( 'batches' => $out, 'more' => $more );
	}

	/** An amount as the business writes it; '' for none. */
	public static function money( $amount ): string {
		$v = is_numeric( $amount ) ? (float) $amount : 0.0;
		if ( $v < 0.005 ) {
			return '';
		}
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money' ) ? (string) ZDZ_Business_Profile::money( $v ) : number_format( $v, 2 );
	}

	/** Everything kept of one follow-up that the list does not show, for the person who opened it; null when it is gone. */
	public static function card( int $id, int $uid ): ?array {
		global $wpdb;
		$t = ZSV_DB::leads_table();
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT id, email, salesperson_name, salesperson_code, total_amount, pipeline, work_description, invoice_refs, job_count, crm_lead_id, crm_status, crm_synced_at, review_left, review_source, review_date, review_snippet, email_type, operator_status FROM {$t} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
		if ( ! is_array( $r ) ) {
			return null;
		}
		$places = ZSV_Settings::review_places();
		$source = (string) $r['review_source'];
		$sales  = trim( (string) $r['salesperson_name'] );
		$code   = trim( (string) $r['salesperson_code'] );
		return array(
			'id'          => (int) $r['id'],
			'email'       => (string) $r['email'],
			'amount'      => self::money( $r['total_amount'] ),
			'salesperson' => '' !== $sales && '' !== $code ? $sales . ' (' . $code . ')' : $sales . $code,
			'service'     => (string) $r['pipeline'],
			'work'        => array_values( array_filter( array_map( 'trim', explode( '; ', (string) $r['work_description'] ) ), 'strlen' ) ),
			'invoices'    => (string) $r['invoice_refs'],
			'crm'         => (int) $r['crm_lead_id'],
			'crm_url'     => ZSV_Crm::lead_url( (int) $r['crm_lead_id'] ),
			'crm_status'  => (string) $r['crm_status'],
			'synced'      => ZSV_Settings::stamp_local( (string) $r['crm_synced_at'] ),
			'review'      => empty( $r['review_left'] ) ? null : array(
				'place' => $places[ $source ] ?? ( 'google' === $source ? 'Google' : ( 'review_bridge' === $source ? __( 'the review check', 'zorderz' ) : $source ) ),
				'day'   => ZSV_Settings::stamp_local( (string) $r['review_date'], true ),
				'words' => (string) $r['review_snippet'],
			),
			'excluded'    => 'excluded' === $r['operator_status'] ? ZSV_Exclusions::reason( (string) $r['email'] ) : '',
			'forwards'    => ZSV_Tasks::for_lead( $id, $uid ),
		);
	}
}
