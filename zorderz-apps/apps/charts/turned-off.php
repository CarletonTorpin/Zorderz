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
		'label' => __( 'Offline snapshots', 'zorderz' ),
		'what'  => __( 'Keep each saved chart\'s last aggregate rows (dated) on this site, to show when the hub is offline.', 'zorderz' ),
		'page'  => 'zorderz-charts-settings',
		'on'    => static function () { return ! empty( ZCH_Store::settings()['snapshots'] ); },
	),
	array(
		'label' => __( 'Assistant', 'zorderz' ),
		'what'  => __( 'Let the chat assistant receive Charts totals.', 'zorderz' ),
		'page'  => 'zorderz-charts-settings',
		'on'    => static function () { return ! empty( ZCH_Store::settings()['bot_totals'] ); },
	),
	array(
		'label' => __( 'Assistant: records', 'zorderz' ),
		'what'  => __( 'Let the chat assistant read invoice lines and job lists.', 'zorderz' ),
		'page'  => 'zorderz-charts-settings',
		'on'    => static function () { return ! empty( ZCH_Store::settings()['bot_records'] ); },
	),
	array(
		'label' => __( 'Privacy View account: totals', 'zorderz' ),
		'what'  => __( 'Let an account in Privacy View see totals.', 'zorderz' ),
		'page'  => 'zorderz-charts-settings',
		'on'    => static function () { return ! empty( ZCH_Store::settings()['pv_totals'] ); },
	),
);
