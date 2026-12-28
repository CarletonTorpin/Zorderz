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
	'names'    => array( 'zdp_' ),
	'settings' => array(
		'zdp_version'    => array( 'state', __( 'Which version of the app this site has.', 'zorderz' ) ),
		'zdp_db_version' => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zdp_lock_*'     => array( 'state', __( 'A lock held for a moment while a plot is drawn.', 'zorderz' ) ),
	),
);
