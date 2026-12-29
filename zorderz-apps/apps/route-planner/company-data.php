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

// ZRP_Events writes down every change to a sign or a trailer, and by whom. Records that come out of a file are no change:
// their own history comes with them.
$zrp_no_history = static function () {
	remove_filter( 'query', array( 'ZRP_Events', 'observe' ), 1000 );
};

return array(
	'names'    => array( 'zrp_' ),
	'tables'   => array(
		'zrp_audio'         => array( 'queue', __( 'Recordings of a drive that were being read. What was read from them goes.', 'zorderz' ) ),
		'zrp_pv_placements' => array( 'test', __( 'Trailers an account in Privacy View put on the test map.', 'zorderz' ) ),
		'zrp_pv_signs'      => array( 'test', __( 'Signs an account in Privacy View put on the test map.', 'zorderz' ) ),
		'zrp_asks'          => array( 'own', __( 'What an account in Privacy View asked for.', 'zorderz' ) ),
	),
	'columns'  => array(
		'zrp_drives.track_json' => array( 'trail', __( 'The drive minute by minute. What was noted on the way goes, with its street.', 'zorderz' ) ),
		'zrp_codes.sealed'      => array( 'sealed', __( 'The gate code itself. Where it belongs and who added it do go.', 'zorderz' ) ),
	),
	'settings' => array(
		'zrp_inv_*'      => array( 'state', __( 'Gate codes read from invoices that wait for a look. The new site reads the invoices again.', 'zorderz' ) ),
		'zrp_db_version' => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	'people'   => array(
		'zrp_pv_day' => array( 'state', __( 'How much an account in Privacy View has asked for today.', 'zorderz' ) ),
		'zrp_pv_*'   => array( 'test', __( 'What an account in Privacy View last put on the test map.', 'zorderz' ) ),
	),
	'before'   => array(
		'zrp_placements' => $zrp_no_history,
		'zrp_signs'      => $zrp_no_history,
	),
	'goes'     => array(
		'zrp_codes'             => __( 'Where a gate code is known, and who added it. The code itself stays.', 'zorderz' ),
		'zrp_code_views'        => __( 'Who opened a gate code, and when.', 'zorderz' ),
		'zrp_mkt_last_*'        => __( 'What a person last put on a sign or a trailer, as a start for the next one.', 'zorderz' ),
		'zrp_*_last'            => __( 'Where a person last looked for a place for a sign or a trailer.', 'zorderz' ),
		'zrp_photos_to_private' => __( 'Which photos of a yard sign are still to be made private.', 'zorderz' ),
		'zrp_rules_ahead_log'   => __( 'Which towns\' rules were read ahead, and when.', 'zorderz' ),
	),
);
