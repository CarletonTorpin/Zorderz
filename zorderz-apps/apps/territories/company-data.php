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
	'names'    => array( 'zter_' ),
	'settings' => array(
		'zter_asks'       => array( 'state', __( 'Which apps last asked who gets a job.', 'zorderz' ) ),
		'zter_generation' => array( 'state', __( 'A counter that tells screens to read again.', 'zorderz' ) ),
		'zter_installed'  => array( 'state', __( 'Since when the app is on this site.', 'zorderz' ) ),
		'zter_db_version' => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
);
