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
	'names'    => array( 'zsm_' ),
	'tables'   => array(
		'zsm_findings' => array( 'state', __( 'What was found on this server.', 'zorderz' ) ),
		'zsm_vulns*'   => array( 'copy', __( 'The public list of known weak spots.', 'zorderz' ) ),
	),
	'settings' => array(
		'zsm_feed_*'             => array( 'state', __( 'How the public list was last read.', 'zorderz' ) ),
		'zsm_codescan_*'         => array( 'state', __( 'How far the files on this server were read.', 'zorderz' ) ),
		'zsm_deploy_log'         => array( 'state', __( 'What was installed on this server, and when.', 'zorderz' ) ),
		'zsm_expected_heads'     => array( 'state', __( 'Which versions belong on this server.', 'zorderz' ) ),
		'zsm_baseline_absent'    => array( 'state', __( 'Which versions belong on this server.', 'zorderz' ) ),
		'zsm_digest_sig_by_user' => array( 'state', __( 'Which report each person was last sent.', 'zorderz' ) ),
		'zsm_schema_ver'         => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zsm_feed_variant' => __( 'Your choice: which of the public lists is read.', 'zorderz' ),
	),
);
