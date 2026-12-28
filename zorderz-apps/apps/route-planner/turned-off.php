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
		'label' => __( 'What the survey listens for', 'zorderz' ),
		'page'  => 'zrp-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== array_diff_key( ZRP_Vocab::vocabulary(), zrp_core_vocabulary() ); },
	),
	array(
		'label' => __( 'The phone says back what it noted while driving (off by default).', 'zorderz' ),
		'page'  => 'zrp-settings',
		'on'    => static function () { return ! empty( zrp_get_settings()['readback'] ); },
	),
	array(
		'label' => __( 'Sales and the admin tier hold the Route Planner by role (off: only the people given it in User Management; it can still be taken from one person there).', 'zorderz' ),
		'page'  => 'zrp-settings',
		'on'    => static function () { return ! empty( zrp_get_settings()['everyone'] ); },
	),
	array(
		'label' => __( 'The Ai may read places\' rules (off until you turn it on: each reading costs money, inside your monthly Ai budget).', 'zorderz' ),
		'what'  => __( 'The sign trailer', 'zorderz' ),
		'page'  => 'zrp-settings',
		'on'    => static function () { return ! empty( zrp_get_settings()['trailer_read_rules'] ); },
	),
	array(
		'label' => __( 'The Ai may read places\' rules on yard signs (off until you turn it on: each reading costs money, inside your monthly Ai budget and the most for one reading above). Off, a person writes them in below.', 'zorderz' ),
		'what'  => __( 'Placing yard signs', 'zorderz' ),
		'page'  => 'zrp-settings',
		'on'    => static function () { return ! empty( zrp_get_settings()[ ZRP_Sign_Rules::READ_SETTING ] ); },
	),
	array(
		'label' => __( 'Accounts in Privacy View', 'zorderz' ),
		'what'  => __( 'open, for test logs only', 'zorderz' ),
		'page'  => 'zrp-settings',
		'on'    => static function () { return ZRP_Privacy_View::open(); },
	),
);
