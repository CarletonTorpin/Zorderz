<?php
/**
 * How long a phone number is, and how it starts, in countries where it is written without a leading 0. A number that
 * starts with 0 or with + is known everywhere and needs no line here. Country => [ digits allowed, how it starts ].
 */
defined( 'ABSPATH' ) || exit;

return array(
	'AR' => array( array( 10, 11 ), '[1-9]' ),
	'AU' => array( array( 10 ), '1[38]00' ),
	'BR' => array( array( 10, 11 ), '[1-9]' ),
	'CL' => array( array( 9 ), '[2-9]' ),
	'CN' => array( array( 11 ), '1' ),
	'CO' => array( array( 10 ), '[36]' ),
	'CY' => array( array( 8 ), '[29]' ),
	'CZ' => array( array( 9 ), '[2-9]' ),
	'DK' => array( array( 8 ), '[2-9]' ),
	'EE' => array( array( 7, 8 ), '[3-8]' ),
	'ES' => array( array( 9 ), '[6-9]' ),
	'GR' => array( array( 10 ), '[26]' ),
	'HK' => array( array( 8 ), '[2-9]' ),
	'IN' => array( array( 10 ), '[6-9]' ),
	'IS' => array( array( 7 ), '[4-8]' ),
	'IT' => array( array( 9, 10 ), '3' ),
	'LU' => array( array( 6, 8, 9 ), '[2-8]' ),
	'LV' => array( array( 8 ), '[26]' ),
	'MT' => array( array( 8 ), '[279]' ),
	'MX' => array( array( 10 ), '[2-9]' ),
	'NO' => array( array( 8 ), '[2-9]' ),
	'PE' => array( array( 9 ), '9' ),
	'PL' => array( array( 9 ), '[1-9]' ),
	'PT' => array( array( 9 ), '[239]' ),
	'RU' => array( array( 10, 11 ), '[789]' ),
	'SG' => array( array( 8 ), '[3689]' ),
	'TR' => array( array( 10 ), '[2-5]' ),
	'UY' => array( array( 8 ), '[249]' ),
);
