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
		'label' => __( 'Service advertised', 'zorderz' ),
		'page'  => 'zdh-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== trim( (string) zdh_get_settings()['service'] ); },
	),
	array(
		'label' => __( 'Map key', 'zorderz' ),
		'page'  => 'zdh-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== trim( (string) zdh_get_settings()['paper_key'] ); },
	),
	array(
		'label' => __( 'Spoken turns', 'zorderz' ),
		'page'  => 'zdh-settings',
		'on'    => static function () { return ! empty( zdh_get_settings()['nav_voice'] ); },
	),
	array(
		'label' => __( 'Neighborhood figures', 'zorderz' ),
		'what'  => __( 'Look up US Census neighborhood figures for each walk (United States only)', 'zorderz' ),
		'page'  => 'zdh-settings',
		'on'    => static function () { return ! empty( zdh_get_settings()['census_on'] ); },
	),
	array(
		'label' => __( 'School and worship hours', 'zorderz' ),
		'page'  => 'zdh-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== array_filter( ZDH_Walk_Rules::get() ); },
	),
	array(
		'label' => __( 'House addresses', 'zorderz' ),
		'page'  => 'zdh-settings',
		'needs' => 'value',
		'on'    => static function () { return ZDH_Geo::configured(); },
	),
);
