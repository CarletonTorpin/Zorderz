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
		'label' => __( 'Who may read an uploaded invoice', 'zorderz' ),
		'what'  => __( 'Use whichever Ai provider is set for documents', 'zorderz' ),
		'page'  => 'zrcpt-settings',
		'on'    => static function () { return ! empty( ZRCPT_Receipt::get_options()['reader_any_provider'] ); },
	),
	array(
		'label' => __( 'Receipts without photos', 'zorderz' ),
		'what'  => __( 'A receipt may be made without a photo', 'zorderz' ),
		'page'  => 'zrcpt-settings',
		'on'    => static function () { return ! empty( ZRCPT_Receipt::get_options()['without_photos'] ); },
	),
	array(
		'label' => __( 'It comes in more than one grade or color', 'zorderz' ),
		'page'  => 'zrcpt-words',
		'needs' => 'value',
		'on'    => static function () { return array() !== ZRCPT_Grades::choices( ZRCPT_Receipt_Builder::configured_cards() ); },
	),
	array(
		'label' => __( 'Test receipts in Privacy View', 'zorderz' ),
		'what'  => __( 'Open: it may make test receipts from a test Project', 'zorderz' ),
		'page'  => 'zrcpt-settings',
		'on'    => static function () { return ZRCPT_Privacy_View::open(); },
	),
);
