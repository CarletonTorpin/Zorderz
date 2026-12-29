<?php
/**
 * ZEST_Dotplot_Source: what Estimates lets a person see as dots by day (Dot Plot): an estimate written, sent, and
 * accepted. They are the first steps of a sale; an invoice made and paid follow from the billing copy.
 *
 * WHAT COUNTS is what Estimates' own lists hold: every estimate, never a test estimate of a Privacy View account and never
 * an invoice's row.
 *   written    by the person who made it, on the day it was made
 *   sent       by the person who made it, on the day it was last sent: sending again moves the dot
 *   accepted   by the person who recorded it; nobody when the customer approved it, or the billing system said so
 *
 * created_at is kept in the business's own time, sent_at and accepted_at in UTC.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Dotplot_Source {

	public static function sources( $sources ) {
		$sources = is_array( $sources ) ? $sources : array();
		foreach ( array(
			array( 'estimate.created', __( 'Estimate written', 'zorderz' ), 1, 'created_at', 'site', 'created_by', array() ),
			array( 'estimate.sent', __( 'Estimate sent', 'zorderz' ), 2, 'sent_at', 'utc', 'created_by', array( 'history' => 'current' ) ),
			array( 'estimate.accepted', __( 'Estimate accepted', 'zorderz' ), 5, 'accepted_at', 'utc', 'accepted_by', array( 'nobody' => true ) ),
		) as list( $key, $label, $stage, $stamp, $clock, $by, $more ) ) {
			$sources[] = array(
				'key'      => $key,
				'label'    => $label,
				'entities' => array( 'party' ),
				'family'   => 'sale',
				'stage'    => (string) $stage,
				'marks'    => $more + array( 'table' => 'zest_estimates', 'stamp' => $stamp, 'clock' => $clock, 'by' => array( 'party' => $by ), 'where' => array( __CLASS__, 'where' ) ),
			);
		}
		return $sources;
	}

	/** The rows Estimates itself counts. */
	public static function where(): string {
		return " AND doc_type <> 'invoice'" . ZEST_Access::real_sql();
	}
}
add_filter( 'zdz_report_sources', array( 'ZEST_Dotplot_Source', 'sources' ) );
