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
		'label' => __( 'Deep research', 'zorderz' ),
		'page'  => 'zana-research',
		'on'    => static function () { return ZANA_Research_Settings::enabled(); },
	),
	array(
		'label' => __( 'Pictures and PDFs in the chat', 'zorderz' ),
		'page'  => 'zana-settings',
		'on'    => static function () { return ZANA_Attach::pictures(); },
	),
	array(
		'label' => __( 'A second look at answers', 'zorderz' ),
		'page'  => 'zana-settings',
		'on'    => static function () { return 'off' !== ZANA_Second_Look::mode(); },
	),
	array(
		'label' => __( '"About you": weekly pass', 'zorderz' ),
		'page'  => 'zana-settings',
		'on'    => static function () { return ZANA_User_Memory::weekly_enabled(); },
	),
	array(
		'label' => __( 'Outreach rest period (days)', 'zorderz' ),
		'page'  => 'zana-settings',
		'needs' => 'value',
		'on'    => static function () { return ZANA_Email_Cooldown::days() > 0; },
	),
	array(
		'label' => __( 'Word for customer view', 'zorderz' ),
		'page'  => 'zana-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== ZANA_Customer_View::word(); },
	),
	array(
		'label' => __( 'Customer view: their own prices', 'zorderz' ),
		'page'  => 'zana-settings',
		'on'    => static function () { return ZANA_Customer_Own::enabled(); },
	),
	array(
		'label' => __( 'Prices on the shared device', 'zorderz' ),
		'page'  => 'zana-settings',
		'on'    => static function () { return '1' === (string) get_option( ZANA_Price_Route::SHARED_OPT, '0' ); },
	),
	array(
		'label' => __( 'The shared device may ask questions', 'zorderz' ),
		'page'  => 'zana-settings',
		'on'    => static function () { return ZANA_Shared_Device::on(); },
	),
	array(
		'label' => __( 'People may share chats with administrators', 'zorderz' ),
		'page'  => 'zana-settings',
		'on'    => static function () { return ZANA_Chat_Sharing::on(); },
	),
	array(
		'label' => __( 'Postal-code lookup', 'zorderz' ),
		'page'  => 'zana-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== (string) get_option( ZANA_Referrals::PLACE_URL_OPT, '' ); },
	),
	array(
		'label' => __( 'Website pages', 'zorderz' ),
		'page'  => 'zana-settings',
		'needs' => 'value',
		'on'    => static function () { return ! empty( get_option( ZANA_Page_Nav::OPT, '' ) ); },
	),
	array(
		'label' => __( 'Privacy View: the assistant answers in Messages (USD a day)', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'needs' => 'value',
		'on'    => static function () { return ZANA_PV_DM_Agent::daily_milli() > 0; },
	),
	array(
		'label' => __( 'Chat: daily Ai allowance per person (USD)', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'needs' => 'value',
		'on'    => static function () { return (float) get_option( ZANA_Allowance::OPTION, 0 ) > 0; },
	),
);
