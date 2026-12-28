<?php
/**
 * ZCC_Audit — commission calculation audit trail.
 *
 * Every calculation run is stored permanently with its full breakdown, so that a
 * figure somebody was shown can be explained later, whatever the catalog, the
 * costs, or the plan say by then.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Audit {

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'zcc_audit_log';
	}

	/** Store a calculation result. Returns the audit-log entry id. */
	/** @param string $show_only which invoices alone it was asked for ("sent"); '' for those a commission goes by, as a month's page has them */
	public static function log_calculation( array $result, int $actor_id, int $subject_party_id, string $date_start, string $date_end, string $show_only = '' ): int {
		global $wpdb;
		$summary = $result['summary'] ?? [];
		$flags   = array_merge( (array) ( $result['flags'] ?? [] ), ...array_map( static function ( $h ) {   // what was left out of the figure, and why
			return array_map( static function ( $q ) { return $q + [ 'held' => true ]; }, (array) ( $h['questions'] ?? [] ) );
		}, array_values( (array) ( $result['held'] ?? [] ) ) ) );

		$wpdb->insert( self::table_name(), [
			'user_id'            => $actor_id,
			'target_user_id'     => $subject_party_id,
			'date_range_start'   => $date_start,
			'date_range_end'     => $date_end,
			'invoice_count'      => (int) ( $summary['invoice_count'] ?? 0 ),
			'gross_billed'       => (float) ( $summary['gross_billed'] ?? 0 ),
			'total_cogs'         => (float) ( $summary['total_cogs'] ?? 0 ),
			'total_cc_fees'      => (float) ( $summary['total_cc_fees'] ?? 0 ),
			'total_discounts'    => (float) ( $summary['total_discounts'] ?? 0 ),
			'net_commissionable' => (float) ( $summary['net_commissionable'] ?? 0 ),
			'commission_rate'    => sanitize_text_field( (string) ( $summary['commission_rate'] ?? '' ) ),
			'total_commission'   => (float) ( $summary['total_commission'] ?? 0 ),
			'detail_json'        => wp_json_encode( $result['invoices'] ?? [] ),
			'flags_json'         => ! empty( $flags ) ? wp_json_encode( $flags ) : null,
			'show_only'          => substr( $show_only, 0, 20 ),
		] );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Logs a decision that left something out or unpaid, so that nothing is dropped in silence. Callers pass ids,
	 * counts and reason codes only: never a customer's name, a line's text or free notes, so
	 * the error log never holds customer details.
	 */
	public static function log( string $event, array $context = [] ): void {
		if ( self::$muted > 0 ) {
			return;
		}
		do_action( 'zdz_flow_disposition', 'commission', $event, $context );
		error_log( 'ZCC disposition [' . $event . ']: ' . wp_json_encode( $context ) );
	}

	/**
	 * The newest stored calculations, without their lines, for the administrators' list on the settings page.
	 *
	 * @return array[]|null each: at (a Unix time), user_id, target_user_id, date_range_start, date_range_end, invoice_count,
	 *                      commission_rate, total_commission; null when the table could not be read
	 */
	public static function recent( int $limit = 50 ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, UNIX_TIMESTAMP( computed_at ) AS at, user_id, target_user_id, date_range_start, date_range_end, invoice_count, commission_rate, total_commission
			 FROM ' . self::table_name() . ' ORDER BY id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table_name() is $wpdb->prefix plus a fixed name
			max( 1, min( 200, $limit ) )
		), ARRAY_A );
		return is_array( $rows ) && '' === (string) $wpdb->last_error ? $rows : null;
	}

	/** How many synthetic runs are in progress (the self-test); their deliberate misses are not real ones. */
	private static $muted = 0;

	/**
	 * Run $fn without logging its dispositions. Only for synthetic ledgers such as ZCC_Self_Test, whose
	 * missing rate is made on purpose: logged, it reads as a real person's unresolved pay on every visit
	 * to the settings screen. The result still carries every disposition; only the log is skipped.
	 *
	 * @param callable $fn
	 * @return mixed what $fn returns
	 */
	public static function muted( callable $fn ) {
		++self::$muted;
		try {
			return $fn();
		} finally {
			--self::$muted;
		}
	}
}
