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
	'names'    => array( 'zdh_' ),
	'columns'  => array(
		'zdh_drops.track_json' => array( 'trail', __( 'The walk minute by minute. The route, the doors and the times go.', 'zorderz' ) ),
	),
	'renamed'  => array(
		'zdh_addresses' => array( 'parcel' => 'apn' ),
		'zdh_nosolicit' => array( 'parcel' => 'apn' ),
	),
	'settings' => array(
		'zdh_diag_reports' => array( 'state', __( 'What people\'s phones reported when something went wrong.', 'zorderz' ) ),
		'zdh_walked_m'     => array( 'state', __( 'How far each walk went, worked out from its track.', 'zorderz' ) ),
		'zdh_db_version'   => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
);
