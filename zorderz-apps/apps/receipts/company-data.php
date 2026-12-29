<?php
/**
 * Company Data: what of this app goes into the export file, and what stays on this site and why. Everything under the
 * names below goes unless it is listed here. ZDZ_Company_Data (the theme) explains each part of the list.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'names'    => array( 'zrcpt_' ),
	'posts'    => array(
		'zrcpt_receipt_test' => array( 'test', __( 'Test receipts of an account in Privacy View.', 'zorderz' ) ),
	),
	'settings' => array(
		'zrcpt_version'             => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zrcpt_photo_house_db'      => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zrcpt_token_cutover'       => array( 'state', __( 'A mark of earlier versions that nothing reads any more.', 'zorderz' ) ),
		'zrcpt_approval_cutoff_gmt' => array( 'state', __( 'Since when a receipt must be approved before its link opens. Every receipt takes along whether this holds for it.', 'zorderz' ) ),
		'zrcpt_cdn_was'             => array( 'link', __( 'Image CDNs this site had before. Receipts made with them still name them.', 'zorderz' ) ),
		'zrcpt_pv_n_*'              => array( 'state', __( 'How much an account in Privacy View has made today.', 'zorderz' ) ),
	),
	'goes'     => array(
		'_share_token'        => __( 'The end of a receipt\'s address. The customer has it, and it must open the same receipt on the new site.', 'zorderz' ),
		'_share_expires_at'   => __( 'Until when that address opens the receipt.', 'zorderz' ),
		'_approved_html_hash' => __( 'What tells an approved receipt from one that was changed since.', 'zorderz' ),
	),
	'marks'    => array(
		'_approved_html_hash' => '_receipt_html',
	),
	// A receipt nobody approved or sent stays closed on the new site, whatever that site's own dates say. A file of an
	// earlier version says nothing about it: then the rule holds.
	'takes'    => array(
		'zrcpt_receipt' => array( '_approval_rule_since' => array( array( 'ZRCPT_Receipt', 'approval_mark' ), 'approval' ) ),
	),
);
