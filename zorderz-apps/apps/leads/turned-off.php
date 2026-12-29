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
		'label' => __( 'Kinds', 'zorderz' ),
		'what'  => __( 'Take the kinds, their words, and their pipelines from the catalog', 'zorderz' ),
		'page'  => 'zl-settings',
		'on'    => static function () { return ! empty( ZL_Sells::get()['from_catalog'] ); },
	),
	array(
		'label' => __( 'Who works where', 'zorderz' ),
		'what'  => __( 'As the Territories app says', 'zorderz' ),
		'page'  => 'zl-settings',
		'on'    => static function () { return 'territories' === ZL_Sells::area_from(); },
	),
	array(
		'label' => __( 'CRM field with the territory', 'zorderz' ),
		'page'  => 'zl-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== trim( (string) ZL_Choices::territory_field() ); },
	),
	array(
		'label' => __( 'Leads in Privacy View', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'off' !== get_option( ZL_Privacy_View::MODE_OPTION, 'off' ); },
	),
);
