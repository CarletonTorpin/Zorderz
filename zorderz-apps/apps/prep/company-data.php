<?php
/**
 * Company Data: what of this app goes into the export file, and what stays on this site and why. Everything under the
 * names below goes unless it is listed here. ZDZ_Company_Data (the theme) explains each part of the list.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'names'    => array( 'zprep_', 'zdz_prep_' ),
	'settings' => array(
		'zprep_version'                => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zprep_db_version'             => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zprep_*_schema'               => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zprep_*_schema_version'       => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zprep_queue_counts'           => array( 'copy', __( 'How many jobs wait for the shop. It is counted again.', 'zorderz' ) ),
		'zprep_plan_preview'           => array( 'copy', __( 'What the next plan will hold. It is worked out again.', 'zorderz' ) ),
		'zprep_ai_notices'             => array( 'state', __( 'Which notices of the Ai were shown here.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zprep_cut_state'          => __( 'How far each piece of an order is cut.', 'zorderz' ),
		'zprep_billing_promotions' => __( 'Which invoices a person said are ready for the shop.', 'zorderz' ),
		'zprep_prints_since'       => __( 'Since when the printing of cut sheets is written down.', 'zorderz' ),
	),
);
