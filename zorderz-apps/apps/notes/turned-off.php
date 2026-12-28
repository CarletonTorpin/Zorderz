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
		'label' => __( 'Read notes to set reminders', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZNOTE_Read::on(); },
	),
	array(
		'label' => __( 'Notes in Privacy View', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZNOTE_Privacy_View::open(); },
	),
);
