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
		'label' => __( 'Auto-deduct from billed jobs', 'zorderz' ),
		'what'  => __( 'Automatically deduct materials from stock when a job’s invoice is paid, in part or whole (by what each item is made of, in Zorderz → Item Engine).', 'zorderz' ),
		'page'  => 'zstock-settings',
		'on'    => static function () { return '1' === (string) get_option( 'zstock_auto_sync', '' ); },
	),
	array(
		'label' => __( 'Who sees what things cost', 'zorderz' ),
		'what'  => __( 'Everyone who has Stock', 'zorderz' ),
		'page'  => 'zstock-settings',
		'on'    => static function () { return 'everyone' === ZSTOCK_Access::costs_for(); },
	),
);
