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
	'names'    => array( 'zib_' ),
	'tables'   => array(
		'zib_accounts'     => array( 'key', __( 'The sign-in to each person\'s mailbox.', 'zorderz' ) ),
		'zib_folders'      => array( 'mail', __( 'What the folders of each mailbox are called, and how far each was read.', 'zorderz' ) ),
		'zib_messages'     => array( 'mail', __( 'The emails themselves.', 'zorderz' ) ),
		'zib_participants' => array( 'mail', __( 'Who wrote to whom, email by email.', 'zorderz' ) ),
		'zib_seen'         => array( 'mail', __( 'Which emails were read in already.', 'zorderz' ) ),
		'zib_extracts'     => array( 'mail', __( 'What the Ai noted about an email.', 'zorderz' ) ),
		'zib_message_tags' => array( 'mail', __( 'Which tag an email has.', 'zorderz' ) ),
	),
	'rows'     => array(
		'zib_tags' => array( 'scope', array( 'global' ), 'mail', __( 'A person\'s own tags. The tags everybody has go.', 'zorderz' ) ),
	),
	'settings' => array(
		'zib_ms_secret'      => array( 'key', __( 'The key of the email connection.', 'zorderz' ) ),
		'zib_db_version'     => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zib_allfolder_sync' => array( 'state', __( 'That every folder of the mailboxes is read. It goes with the emails indexed here: an administrator turns it on anew.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zib_access_log'     => __( 'Who opened whose email, and when. No email is in it.', 'zorderz' ),
	),
);
