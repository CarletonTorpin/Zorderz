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
		'label' => __( 'Enable sync', 'zorderz' ),
		'what'  => __( 'Two-way Outlook / Exchange sync', 'zorderz' ),
		'page'  => 'zsch-settings',
		'on'    => static function () { return ! empty( ZSCH_Settings::get_config()['sync_enabled'] ); },
	),
	array(
		'label' => __( 'Enable Connected Calendars', 'zorderz' ),
		'what'  => __( 'Show the Connected Calendars card in the Schedule widget', 'zorderz' ),
		'page'  => 'zsch-settings',
		'on'    => static function () { return 'yes' === get_option( 'zsch_connected_cals', 'no' ); },
	),
	array(
		'label' => __( 'Appointments in people\'s own calendars', 'zorderz' ),
		'what'  => __( 'Let each person have their appointments copied into a calendar they connected', 'zorderz' ),
		'page'  => 'zsch-settings',
		'on'    => static function () { return 'yes' === get_option( ZSCH_Writeback::FLAG_OPTION, 'no' ); },
	),
	array(
		'label' => __( 'Schedule in Privacy View', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'off' !== get_option( ZSCH_Privacy_View::MODE_OPTION, 'off' ); },
	),
);
