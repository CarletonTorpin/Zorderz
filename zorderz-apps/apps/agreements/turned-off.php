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
		'label' => __( 'Who gets agreements', 'zorderz' ),
		'what'  => __( 'On: customers sign agreements.', 'zorderz' ),
		'page'  => 'zagr-agreements',
		'on'    => static function () { return 'on' === ZAGR_Settings::mode(); },
	),
);
