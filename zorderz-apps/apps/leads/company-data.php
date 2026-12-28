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
	'names'    => array( 'zl_', 'zlg_' ),
	'tables'   => array(
		'zl_ns_writeback_queue' => array( 'queue', __( 'Notes on their way to the CRM.', 'zorderz' ) ),
	),
	'rows'     => array(
		'zl_batches' => array( 'pv_test', array( '0', '' ), 'test', __( 'Test searches of an account in Privacy View.', 'zorderz' ) ),
	),
	'belongs'  => array(
		'zl_leads'         => array( 'batch_id' => 'zl_batches' ),
		'zl_lead_events'   => array( 'batch_id' => 'zl_batches', 'lead_id' => 'zl_leads' ),
		'zl_lead_emails'   => array( 'batch_id' => 'zl_batches', 'lead_id' => 'zl_leads' ),
		'zl_lead_forwards' => array( 'batch_id' => 'zl_batches', 'lead_id' => 'zl_leads' ),
	),
	'settings' => array(
		'zl_ns_writeback_schema' => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zl_db_version'          => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zl_assignment_backfill_pending' => array( 'state', __( 'A mark of an earlier release, removed by the update.', 'zorderz' ) ),
		'zl_pv_slot_*'           => array( 'state', __( 'How much an account in Privacy View has asked for today.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zl_cooldown_days'               => __( 'Your choice: how many days a lead is left alone.', 'zorderz' ),
		'zl_salesperson_code'            => __( 'A salesperson\'s letters on a lead. No key.', 'zorderz' ),
		'zl_ns_email'                    => __( 'The address you use in the CRM. The key beside it stays.', 'zorderz' ),
		'zl_fb_account_id'               => __( 'Which account at the billing system is yours. It opens nothing.', 'zorderz' ),
	),
);
