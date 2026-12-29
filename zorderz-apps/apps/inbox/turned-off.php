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
		'label' => __( 'Email app', 'zorderz' ),
		'what'  => __( 'On: people can connect their own mailbox', 'zorderz' ),
		'page'  => 'zib-settings',
		'on'    => static function () { return 'yes' === get_option( ZIB_Settings::OPT_FLAG, 'no' ); },
	),
	array(
		'label' => __( 'Indexing', 'zorderz' ),
		'what'  => __( 'Start indexing connected mailboxes', 'zorderz' ),
		'page'  => 'zib-settings',
		'on'    => static function () { return 'yes' === get_option( ZIB_Settings::OPT_INGEST, 'no' ); },
	),
	array(
		'label' => __( 'Folders', 'zorderz' ),
		'what'  => __( 'Every folder is read.', 'zorderz' ),
		'page'  => 'zib-settings',
		'on'    => static function () { return ZIB_Folders::on(); },
	),
	array(
		'label' => __( 'Search inside messages', 'zorderz' ),
		'what'  => __( 'Make the whole text of indexed mail searchable', 'zorderz' ),
		'page'  => 'zib-settings',
		'on'    => static function () { return 'yes' === get_option( ZIB_Settings::OPT_ENRICH, 'no' ); },
	),
	array(
		'label' => __( 'Sending & triage', 'zorderz' ),
		'what'  => __( 'Let users compose, reply, forward, mark read and move mail from the in-app client', 'zorderz' ),
		'page'  => 'zib-settings',
		'on'    => static function () { return 'yes' === get_option( ZIB_Settings::OPT_WRITE, 'no' ); },
	),
);
