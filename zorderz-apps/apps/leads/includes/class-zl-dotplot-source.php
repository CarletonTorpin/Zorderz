<?php
/**
 * ZL_Dotplot_Source: a lead a search found, as a dot by day (Dot Plot), for the person it is assigned to now, on the day
 * it was found. As in lead.counts (ZL_Counts), the leads of a test search are left out; a lead that is assigned to nobody
 * is on nobody's row.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Dotplot_Source {

	public static function sources( $sources ) {
		global $wpdb;
		$sources   = is_array( $sources ) ? $sources : array();
		$sources[] = array(
			'key'      => 'lead.created',
			'label'    => __( 'Lead generated', 'zorderz' ),
			'entities' => array( 'party' ),
			'marks'    => array(
				'table' => 'zl_leads',
				'stamp' => 'created_at',
				'clock' => 'utc',
				'by'    => array( 'party' => 'assigned_user_id' ),
				'where' => " AND batch_id IN ( SELECT id FROM {$wpdb->prefix}zl_batches WHERE is_test = 0 )",
			),
		);
		return $sources;
	}
}
add_filter( 'zdz_report_sources', array( 'ZL_Dotplot_Source', 'sources' ) );
