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
		'label' => __( 'Operator user', 'zorderz' ),
		'page'  => 'zsv-settings',
		'needs' => 'value',
		'on'    => static function () { return (int) get_option( 'zsv_operator_user_id', 0 ) > 0; },
	),
	array(
		'label' => __( 'Names and emails to leave out', 'zorderz' ),
		'page'  => 'zsv-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== array_filter( (array) get_option( 'zsv_excluded_companies', array() ) ); },
	),
	array(
		'label' => __( 'Companies', 'zorderz' ),
		'what'  => __( 'Leave out a customer whose name is a company\'s', 'zorderz' ),
		'page'  => 'zsv-settings',
		'on'    => static function () { return 'off' !== get_option( 'zsv_company_screen', 'off' ); },
	),
	array(
		'label' => __( 'Address of the primary review page', 'zorderz' ),
		'page'  => 'zsv-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== trim( (string) get_option( 'zsv_review_url_primary', '' ) ); },
	),
	array(
		'label' => __( 'Address of your own rating page', 'zorderz' ),
		'page'  => 'zsv-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== trim( (string) get_option( 'zsv_review_url_custom', '' ) ); },
	),
	array(
		'label' => __( 'Five star buttons', 'zorderz' ),
		'what'  => __( 'In place of the one button, in an email that leads to your own rating page. Each one opens the page with its number of stars.', 'zorderz' ),
		'page'  => 'zsv-settings',
		'on'    => static function () { return ! empty( get_option( 'zsv_rating_stars', false ) ); },
	),
	array(
		'label' => __( 'The call comes first', 'zorderz' ),
		'what'  => __( 'Offer the review email for customers nobody has called yet, too.', 'zorderz' ),
		'page'  => 'zsv-settings',
		'on'    => static function () { return ZSV_Settings::email_without_call(); },
	),
	array(
		'label' => __( 'Satisfied customers', 'zorderz' ),
		'what'  => __( 'Close the lead of a satisfied customer as Won when the waiting time is over.', 'zorderz' ),
		'page'  => 'zsv-settings',
		'on'    => static function () { return ZSV_Settings::allow_system_close_won(); },
	),
	array(
		'label' => __( 'Google reviews: automatic recording', 'zorderz' ),
		'in'    => __( 'In Surveys: the Google reviews panel, "Turn on automatic recording".', 'zorderz' ),
		'on'    => static function () { return ZSV_Google_Reviews::automatic(); },
	),
);
