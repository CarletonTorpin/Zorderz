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
		'label' => __( 'Web search', 'zorderz' ),
		'what'  => __( 'Offer web search until a conversation holds business data (once any app has answered in it).', 'zorderz' ),
		'page'  => 'zaw-workspace',
		'on'    => static function () { return ! empty( ZAW_Settings::get( 'web' ) ); },
	),
);
