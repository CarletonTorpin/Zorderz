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
		'label' => __( 'Enable email-in', 'zorderz' ),
		'what'  => __( 'Poll the mailbox every 5 minutes', 'zorderz' ),
		'page'  => 'zkv-settings',
		'on'    => static function () { return ! empty( ZKV_Mailbox::get_config()['enabled'] ); },
	),
);
