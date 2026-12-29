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
	'names'    => array( 'zic_' ),
	'settings' => array(
		'zic_stripe_publishable'     => array( 'key', __( 'One of the pair of keys for card payments. Type both again.', 'zorderz' ) ),
		'zic_stripe_*secret'         => array( 'key', __( 'The keys for card payments.', 'zorderz' ) ),
		'zic_freshbooks_token'       => array( 'key', __( 'The sign-in to your billing system.', 'zorderz' ) ),
		'zic_fb_*'                   => array( 'key', __( 'The sign-in to your billing system.', 'zorderz' ) ),
		'zic_db_version'             => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zic_payments_in_hundredths' => array( 'state', __( 'That old payments were converted on this site.', 'zorderz' ) ),
		'zic_lock_*'                 => array( 'state', __( 'That one request at a time works on an invoice.', 'zorderz' ) ),
		'zic_rewrite_flushed'        => array( 'state', __( 'That this site knows the address of the pay page.', 'zorderz' ) ),
	),
	'people'   => array(
		'zic_said' => array( 'state', __( 'What the last press of a button on the Invoices pages had to say.', 'zorderz' ) ),
	),
	'older'    => array(
		'zic_payments' => array( 'ZIC_DB', 'payment_from_earlier' ),
	),
	'goes'     => array(
		'zic_stripe_connected_account' => __( 'Which card account the money goes to. It opens nothing.', 'zorderz' ),
		'zic_freshbooks_account_id'    => __( 'Which account at the billing system is yours. It opens nothing.', 'zorderz' ),
		'zic_invoices.token'           => __( 'The end of the pay page\'s address. Customers have it in their email, and it must open the same invoice.', 'zorderz' ),
	),
);
