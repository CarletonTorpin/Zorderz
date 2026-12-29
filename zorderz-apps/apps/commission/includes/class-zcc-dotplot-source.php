<?php
/**
 * ZCC_Dotplot_Source: a commission made final, as a dot by day (Dot Plot), for the person who is paid it: one for each
 * invoice of the month that was settled, on the day it was.
 *
 * It says something about pay, so it is a mark about money: only somebody who sees the company's revenue, or, on their own
 * row, their own commission, is shown it. No amount goes with it. The database server writes the time, in its own time.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Dotplot_Source {

	public static function sources( $sources ) {
		$sources   = is_array( $sources ) ? $sources : array();
		$sources[] = array(
			'key'         => 'commission.finalized',
			'label'       => __( 'Commission made final', 'zorderz' ),
			'entities'    => array( 'party' ),
			'money_class' => true,
			'marks'       => array( 'table' => 'zcc_commission_ledger', 'stamp' => 'finalized_at', 'clock' => 'server', 'by' => array( 'party' => 'user_id' ), 'where' => " AND status = 'finalized'" ),
		);
		return $sources;
	}
}
add_filter( 'zdz_report_sources', array( 'ZCC_Dotplot_Source', 'sources' ) );
