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
	'names'    => array( 'zhr_' ),
	'tables'   => array(
		'zhr_activity' => array( 'copy', __( 'What a person did in the other apps, minute by minute. It is read again from those apps. The hours themselves go.', 'zorderz' ) ),
	),
	'settings' => array(
		'zhr_cursor_*'     => array( 'state', __( 'How far the other apps were read.', 'zorderz' ) ),
		'zhr_last_collect' => array( 'state', __( 'When the other apps were last read.', 'zorderz' ) ),
		'zhr_db_version'   => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
);
