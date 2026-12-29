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
	'names'    => array( 'zsch_' ),
	'tables'   => array(
		'zsch_calendar_accounts' => array( 'key', __( 'The sign-in to each person\'s own calendar.', 'zorderz' ) ),
		'zsch_calendar_feeds'    => array( 'link', __( 'Which of a person\'s calendars are read.', 'zorderz' ) ),
		'zsch_external_events'   => array( 'copy', __( 'What stands in people\'s own calendars.', 'zorderz' ) ),
		'zsch_writeback_map'     => array( 'link', __( 'Which entry in a person\'s own calendar belongs to which appointment.', 'zorderz' ) ),
	),
	'rows'     => array(
		'zsch_appointments' => array( 'pv_test', array( '0', '' ), 'test', __( 'Test visits of an account in Privacy View.', 'zorderz' ) ),
	),
	'belongs'  => array(
		'zsch_participants' => array( 'appointment_id' => 'zsch_appointments' ),
		'zsch_change_log'   => array( 'appointment_id' => 'zsch_appointments' ),
		'zsch_time_asks'    => array( 'appointment_id' => 'zsch_appointments' ),
		'zsch_graph_map'    => array( 'appointment_id' => 'zsch_appointments' ),
	),
	'settings' => array(
		'zsch_*_secret'          => array( 'key', __( 'The keys for the calendar connections.', 'zorderz' ) ),
		'zsch_graph_token'       => array( 'key', __( 'The sign-in to the company calendar.', 'zorderz' ) ),
		'zsch_google_token'      => array( 'key', __( 'The sign-in to the company calendar.', 'zorderz' ) ),
		'zsch_writeback_enabled' => array( 'link', __( 'Whether appointments are copied into people\'s own calendars. Switch it off here and on there, once people have connected their calendars to the new site.', 'zorderz' ) ),
		'zsch_tzdata_*'          => array( 'state', __( 'Which list of time zones this server has.', 'zorderz' ) ),
		'zsch_backfill_report'   => array( 'state', __( 'What the first pass over older jobs said.', 'zorderz' ) ),
		'zsch_mailboxes_kept'    => array( 'state', __( 'Whose mailboxes this site synced before they had to be confirmed.', 'zorderz' ) ),
		'zsch_pv_test_col'       => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zsch_db_version'        => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	'people'   => array(
		'zsch_mailbox_ok'       => array( 'link', __( 'Which mailbox an administrator confirmed for a person. The new site has a Microsoft 365 connection of its own, and mailboxes are confirmed there.', 'zorderz' ) ),
		'zsch_graph_last_sweep' => array( 'state', __( 'When a person\'s calendar was last read.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zsch_backfill_done' => __( 'That older jobs are on the calendar already, so that none is put there twice.', 'zorderz' ),
	),
);
