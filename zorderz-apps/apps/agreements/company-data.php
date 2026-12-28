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
	'names'    => array( 'zagr_' ),
	'tables'   => array(
		'zagr_sessions' => array( 'key', __( 'Customers who are on their signing page just now.', 'zorderz' ) ),
		'zagr_codes'    => array( 'key', __( 'Codes emailed to a customer who signs.', 'zorderz' ) ),
		'zagr_locks'    => array( 'state', __( 'How often a wrong code was typed.', 'zorderz' ) ),
	),
	'settings' => array(
		'zagr_codes_reset_*'   => array( 'state', __( 'When an administrator let a customer try again.', 'zorderz' ) ),
		'zagr_schema'          => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zagr_rewrite_version' => array( 'state', __( 'That this site knows the address of the signing page.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zagr_*.*_sealed'           => __( 'Locked with your agreements key, which you type in on the new site.', 'zorderz' ),
		'zagr_key'                  => __( 'How to tell your agreements key from a wrong one. The key itself is taken out.', 'zorderz' ),
		'zagr_anchor_*'             => __( 'What proves that no step of an agreement\'s record is missing.', 'zorderz' ),
		'zagr_alerted_*'            => __( 'Who was told of a signature, so that nobody is told twice.', 'zorderz' ),
		'zagr_agreements.link_hash' => __( 'What a customer\'s link is checked against. The link itself cannot be read from it.', 'zorderz' ),
	),
	'parts'    => array(
		// Without the key the new site asks for it, and takes only the one that made the records (ZAGR_Key::state()).
		'zagr_key' => array( 'sealed' => '' ),
	),
	'files'    => array(
		'signed' => array(
			'dir'   => array( 'ZAGR_Storage', 'dir' ),
			'types' => array( 'zagr' ),
		),
	),
	'as_is'    => array( 'zagr_agreements', 'zagr_change_orders', 'zagr_events' ),
	'says'     => array(
		__( 'Signed agreements go as they are kept: locked with your agreements key. Have that key at hand: the new site asks for it once.', 'zorderz' ),
	),
);
