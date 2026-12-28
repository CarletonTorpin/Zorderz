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
	'names'    => array( 'znote_', 'zdz_note' ),
	'settings' => array(
		'znote_db_version' => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	// What a shared note goes without (where its writer stood) is ZNOTE_DB::export_rows()'s to say.
	'tables'   => array(
		'zdz_note_log' => array( 'own', __( 'The history of notes. It keeps earlier words, a private note\'s too.', 'zorderz' ) ),
	),
	'rows'     => array(
		'zdz_notes' => array( 'share', array( 'job' ), 'own', __( 'Notes that are not for the whole team.', 'zorderz' ) ),
	),
	'belongs'  => array(
		'zdz_note_done' => array( 'note_id' => 'zdz_notes' ),
	),
	'says'     => array(
		__( 'Only notes the whole team reads go. A note marked "just you", or shared with one person, stays, and so does the history of notes.', 'zorderz' ),
	),
	'goes'     => array(
		'zdz_note_done' => __( 'Who ticked off a note the whole team reads.', 'zorderz' ),
	),
);
