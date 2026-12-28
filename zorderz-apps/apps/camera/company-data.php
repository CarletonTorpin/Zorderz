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
	'names'    => array( 'zcam_' ),
	'settings' => array(
		'zcam_video_tmp_root' => array( 'state', __( 'Where on this server a film waits while it comes in.', 'zorderz' ) ),
	),
);
