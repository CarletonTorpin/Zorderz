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
	'names'    => array( 'zch_' ),
	'tables'   => array(
		'zch_snapshot' => array( 'copy', __( 'The charts\' last figures from the hub.', 'zorderz' ) ),
		'zch_feed'     => array( 'copy', __( 'Which invoices the hub has been given.', 'zorderz' ) ),
	),
	'settings' => array(
		'zch_hub'               => array( 'link', __( 'The tie to the hub computer, with its keys.', 'zorderz' ) ),
		'zch_*_state'           => array( 'state', __( 'How far the hub has been given your figures.', 'zorderz' ) ),
		'zch_last_fail'         => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_last_ok'           => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_*_fail'            => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_*_off'             => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_*_ready'           => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_agg_on'            => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_see_look'          => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_down_since'        => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_hub_at'            => array( 'state', __( 'How the hub answered lately.', 'zorderz' ) ),
		'zch_alerted'           => array( 'state', __( 'Which notice about the hub went out.', 'zorderz' ) ),
		'zch_selfcheck_alerted' => array( 'state', __( 'Which notice about the hub went out.', 'zorderz' ) ),
		'zch_db_version'        => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
);
