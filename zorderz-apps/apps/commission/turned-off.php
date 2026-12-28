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
		'label' => __( 'Costs in a commission, from', 'zorderz' ),
		'page'  => 'zcc-settings',
		'tab'   => 'goods',
		'needs' => 'value',
		'on'    => static function () { return '' !== ZCC_Goods::settings()['costs_from']; },
	),
	array(
		'label' => __( 'Pieces and the pay per piece, from', 'zorderz' ),
		'page'  => 'zcc-settings',
		'tab'   => 'goods',
		'needs' => 'value',
		'on'    => static function () { return '' !== ZCC_Goods::settings()['pieces_from']; },
	),
	array(
		'label' => __( 'Not paid by the piece, from', 'zorderz' ),
		'what'  => __( 'Work at the customer’s place', 'zorderz' ),
		'page'  => 'zcc-settings',
		'tab'   => 'goods',
		'needs' => 'value',
		'on'    => static function () { return '' !== ZCC_Goods::settings()['site_from']; },
	),
	array(
		'label' => __( 'Who sees the costs on a statement', 'zorderz' ),
		'what'  => __( 'Administrators, whoever pays commission, and each person on their own statement', 'zorderz' ),
		'page'  => 'zcc-settings',
		'tab'   => 'rules',
		'on'    => static function () { return 'everyone' === ZDZ_Compensation::statement_costs(); },
	),
	array(
		'label' => __( 'Invoice copy', 'zorderz' ),
		'what'  => __( 'Keep it, and count from it', 'zorderz' ),
		'page'  => 'zcc-settings',
		'tab'   => 'copy',
		'on'    => static function () { return 'on' === ZCC_Invoice_Copy::switch_state(); },
	),
);
