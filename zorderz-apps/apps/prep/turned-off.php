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
		'label' => __( 'CRM cut stage', 'zorderz' ),
		'page'  => 'zprep-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== trim( (string) ZPREP_Settings::get( 'cut_stage_name', '' ) ); },
	),
	array(
		'label' => __( 'Approved in billing', 'zorderz' ),
		'what'  => __( 'Move a job\'s lead to the cut stage when its estimate is approved in your billing system', 'zorderz' ),
		'page'  => 'zprep-settings',
		'on'    => static function () { return 'yes' === get_option( ZPREP_Billing::SYNC_OPT, 'no' ); },
	),
	array(
		'label' => __( 'Jobs without a date', 'zorderz' ),
		'what'  => __( 'Leave a job out of the list until its install day is known', 'zorderz' ),
		'page'  => 'zprep-settings',
		'on'    => static function () { return ! empty( ZPREP_Settings::get( 'queue_scheduled_only' ) ); },
	),
	array(
		'label' => __( 'Kinds of piece', 'zorderz' ),
		'page'  => 'zprep-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== ZPREP_Kinds::all(); },
	),
	array(
		'label' => __( 'Check each job against billing', 'zorderz' ),
		'page'  => 'zprep-settings',
		'on'    => static function () { return ZPREP_Match::on(); },
	),
	array(
		'label' => __( 'Prep in Privacy View', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZPREP_Privacy_View::open(); },
	),
);
