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
	'names'    => array( 'zcc_' ),
	'tables'   => array(
		'zcc_invoice_copy' => array( 'copy', __( 'A copy of your invoices, for the statements.', 'zorderz' ) ),
	),
	'settings' => array(
		'zcc_invoice_copy_*' => array( 'state', __( 'How far that copy was read.', 'zorderz' ) ),
		'zcc_items_sold_v1'  => array( 'copy', __( 'How many of each item were sold. It is counted again.', 'zorderz' ) ),
		'zcc_errors_open'    => array( 'copy', __( 'How many problems "Errors and omissions" found. They are counted again every day.', 'zorderz' ) ),
		'zcc_ai_lock'        => array( 'state', __( 'A lock held for a moment while something is saved.', 'zorderz' ) ),
		'zcc_db_version'     => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zcc_errors_marks'     => __( 'Which problems under "Errors and omissions" were dealt with, by whom, and the note.', 'zorderz' ),
		'zcc_month_lock_*'     => __( 'That a month was closed: its commission must not change any more.', 'zorderz' ),
		'zcc_shared_codes'     => __( 'Which salesperson codes two people have shared, and until when: whose sales those are is still to be said.', 'zorderz' ),
		'zcc_line_map_version' => __( 'Which list of what counts for commission is in use.', 'zorderz' ),
	),
);
