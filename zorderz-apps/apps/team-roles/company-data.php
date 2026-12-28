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
	'names'    => array( 'zro_' ),
	'settings' => array(
		'zro_pv_vehicles'      => array( 'test', __( 'Vehicles an account in Privacy View made up for a test.', 'zorderz' ) ),
		'zro_pv_vehicles_next' => array( 'test', __( 'Vehicles an account in Privacy View made up for a test.', 'zorderz' ) ),
		'zro_pv_counts'        => array( 'copy', __( 'How many people can do a job. It is counted again.', 'zorderz' ) ),
		'zro_migration_lock'   => array( 'state', __( 'A lock held for a moment while something is saved.', 'zorderz' ) ),
		'zro_db_version'       => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zro_migration' => __( 'That the marks for kinds of work were moved into items, so that they are not moved again.', 'zorderz' ),
	),
);
