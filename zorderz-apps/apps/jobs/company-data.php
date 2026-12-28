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
	'names'    => array( 'zjob_', 'zdz_job', 'zdz_project_', 'zdz_photo_places', 'zdz_flow_', 'zdz_work_item', 'zdz_parcel' ),
	'tables'   => array(
		'zdz_parcels'          => array( 'copy', __( 'Property lines from the public list.', 'zorderz' ) ),
		'zdz_parcel_cells'     => array( 'copy', __( 'Property lines from the public list.', 'zorderz' ) ),
		'zjob_project_signal'  => array( 'copy', __( 'What a Project\'s card shows at a glance. It is worked out again.', 'zorderz' ) ),
		'zjob_project_stage'   => array( 'copy', __( 'Where each Project stands, for its card and the list. It is worked out again.', 'zorderz' ) ),
		'zjob_billing_history' => array( 'copy', __( 'What the billing system says happened to each invoice. It is read again.', 'zorderz' ) ),
		'zdz_flow_outbox'      => array( 'queue', __( 'Word from one app to another that was on its way.', 'zorderz' ) ),
		'zdz_flow_inbox'       => array( 'queue', __( 'Word from one app to another that was on its way.', 'zorderz' ) ),
	),
	// A test Project of an account in Privacy View, its jobs, its history and its notes: ZJOB_Project_PV_Test::export_rows().
	'held'     => array( 'zdz_*' => 'test', 'zjob_*' => 'test' ),
	'settings' => array(
		'zjob_*db_version'                    => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zdz_flow_db_version'                 => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zjob_*_ready'                        => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zjob_install_date_reconcile_version' => array( 'state', __( 'Which version last went over the installation days.', 'zorderz' ) ),
		'zjob_geo_restamp_cooldown'           => array( 'state', __( 'How long the map service is left alone after a failure.', 'zorderz' ) ),
		'zjob_parcels_empty_at'               => array( 'state', __( 'When the public list last had nothing to say.', 'zorderz' ) ),
		'zjob_accn_*'                         => array( 'state', __( 'That somebody was told of an approved estimate. Only news is told, so nobody is told again.', 'zorderz' ) ),
		'zjob_installer_answers'              => array( 'state', __( 'Whom Territories suggested for a job that is still open. It is asked again.', 'zorderz' ) ),
		'zjob_practice_lock'                  => array( 'state', __( 'That a practice job is being made at this moment.', 'zorderz' ) ),
		'zjob_photo_places_said'              => array( 'state', __( 'Which trouble was written to the log today.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zjob_photo_places_mark'  => __( 'How far photos were matched to houses, so that a person\'s answer is not asked for again.', 'zorderz' ),
		'zjob_job_media_backfill' => __( 'How far older photos were tied to their jobs.', 'zorderz' ),
		'zjob_geo_restamp_done'   => __( 'That older jobs have their place on the map.', 'zorderz' ),
		'zjob_cleared_test_ids'   => __( 'Which test jobs were cleared away, so that none comes back.', 'zorderz' ),
		'zdz_project_code_seq_*'  => __( 'The last Project number given this year, so that no number is given twice.', 'zorderz' ),
	),
	'files'    => array(
		'forms' => array(
			'dir'   => array( 'ZJOB_Order_Paper', 'site_dir' ),
			'types' => array( 'pdf', 'xlsx' ),
		),
	),
);
