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
	'names'    => array( 'zml_' ),
	'settings' => array(
		'zml_3d_p_*'         => array( 'queue', __( 'A 3D file that was on its way in.', 'zorderz' ) ),
		'zml_3d_d_*'         => array( 'queue', __( 'A 3D file waiting to be deleted where it is kept.', 'zorderz' ) ),
		'zml_see_db'         => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zml_see_on_since'   => array( 'state', __( 'When reading photos was last switched on here.', 'zorderz' ) ),
		'zml_see_brake'      => array( 'state', __( 'What the spending brake put back here, and when.', 'zorderz' ) ),
		'zml_seeded_apps_v2' => array( 'state', __( 'Left by a site that had 1.x: that everybody was given the app once.', 'zorderz' ) ),
	),
	'people'   => array(
		'zml_3d_day' => array( 'state', __( 'How many 3D files a person began today.', 'zorderz' ) ),
	),
	'goes'     => array(
		'_zml_3d_key'          => __( 'The name of the 3D file a preview stands for. It opens nothing: the key of the place where it is kept stays.', 'zorderz' ),
		'zml_provenance_since' => __( 'Since when photos are checked for signs of Ai.', 'zorderz' ),
	),
	'make'     => array(
		'zml_see' => array( 'ZML_See', 'ensure_table' ),
	),
);
