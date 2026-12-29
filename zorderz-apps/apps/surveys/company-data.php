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
	'names'    => array( 'zsv_', 'zdz_survey' ),
	'settings' => array(
		'zsv_owed_*'                 => array( 'queue', __( 'Notes still to be written into the CRM.', 'zorderz' ) ),
		'zsv_won_owed'               => array( 'queue', __( 'Leads still to be marked as won in the CRM.', 'zorderz' ) ),
		'zsv_batch_run*'             => array( 'queue', __( 'A batch that was being worked on.', 'zorderz' ) ),
		'zsv_batch_picks'            => array( 'queue', __( 'Customers added to the next batch by hand.', 'zorderz' ) ),
		'zsv_greviews_last'          => array( 'state', __( 'When Google reviews were last looked at.', 'zorderz' ) ),
		'zsv_operator_cols_migrated' => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zsv_db_version'             => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zsv_resurvey_cooldown_days'         => __( 'Your choice: how long a customer is not asked again.', 'zorderz' ),
		'zsv_sync_window_days'               => __( 'Your choice: how far back invoices are looked at.', 'zorderz' ),
		'zsv_emailed_unrecorded'             => __( 'Who was written to although it could not be noted down, so that no customer is asked twice.', 'zorderz' ),
		'zsv_greviews_hw'                    => __( 'Up to when Google reviews were read, so that none is offered twice.', 'zorderz' ),
		'zdz_surveys_ns_email'               => __( 'The address you use in the CRM. The key beside it stays.', 'zorderz' ),
		'zdz_surveys_fb_account_id'          => __( 'Which account at the billing system is yours. It opens nothing.', 'zorderz' ),
		'zdz_surveys_anthropic_workspace_id' => __( 'Which workspace is yours. It opens nothing.', 'zorderz' ),
	),
);
