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
		'label' => __( 'Photo reader', 'zorderz' ),
		'what'  => __( 'What it watches for', 'zorderz' ),
		'page'  => 'zml-photo-reader',
		'on'    => static function () { return array() !== array_diff( ZML_See::uses(), array( 'off' ) ); },
	),
	array(
		'label' => __( '3D uploads', 'zorderz' ),
		'what'  => __( 'Who may add 3D files', 'zorderz' ),
		'page'  => 'zml-3d',
		'on'    => static function () { return 'off' !== ZML_3D::mode(); },
	),
	array(
		'label' => __( 'Media in Privacy View', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'off' !== get_option( ZML_Privacy_View::MODE_OPTION, 'off' ); },
	),
);
