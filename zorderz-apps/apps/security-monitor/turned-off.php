<?php
/**
 * What of this app waits for a switch or a value: its rows on Zorderz → Turned off as it ships. ZDZ_Turned_Off (the theme)
 * explains each part. The words are those of the page a row leads to.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	array(
		'label' => __( 'Armed', 'zorderz' ),
		'what'  => __( 'Run the daily feed sync, scan, code check and digest in the background', 'zorderz' ),
		'page'  => 'zsm',
		'on'    => static function () { return ZSM::enabled(); },
	),
);
