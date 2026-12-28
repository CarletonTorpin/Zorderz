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
	'names'    => array( 'zkv_' ),
	'settings' => array(
		'zkv_poe_api_key'    => array( 'key', __( 'The app\'s own Ai key.', 'zorderz' ) ),
		'zkv_mail_secret'    => array( 'key', __( 'The key of the mailbox that documents arrive in.', 'zorderz' ) ),
		'zkv_mail_token'     => array( 'key', __( 'The sign-in to that mailbox.', 'zorderz' ) ),
		'zkv_mail_notify'    => array( 'queue', __( 'Answers waiting to go to people who emailed a document.', 'zorderz' ) ),
		'zkv_mail_hold'      => array( 'queue', __( 'That the mailbox is being read at this moment.', 'zorderz' ) ),
		'zkv_pend_*'         => array( 'queue', __( 'A document that was being made Private.', 'zorderz' ) ),
		'zkv_tmpf_*'         => array( 'queue', __( 'A file that was being looked at before its upload.', 'zorderz' ) ),
		'zkv_parts_*'        => array( 'queue', __( 'What was read so far of a long document that is being read.', 'zorderz' ) ),
		'zkv_rename_*'       => array( 'state', __( 'How far files on this server were given new names.', 'zorderz' ) ),
		'zkv_renamed_paths'  => array( 'state', __( 'How far files on this server were given new names.', 'zorderz' ) ),
		'zkv_names_done'     => array( 'state', __( 'How far files on this server were given new names.', 'zorderz' ) ),
		'zkv_db_version'     => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zkv_private_key'          => __( 'How to tell the right recovery code for Private documents from a wrong one. The key itself is taken out.', 'zorderz' ),
		'zkv_private_code_saved'   => __( 'That the recovery code was written down. The same code opens the documents on the new site.', 'zorderz' ),
		'zkv_mail_state'           => __( 'How far the mailbox was read, and how that went.', 'zorderz' ),
		'zkv_mail_letters'         => __( 'Which emails were filed or posted already, so that none is taken twice.', 'zorderz' ),
		'zkv_mail_older'           => __( 'The older emails in the mailbox that an administrator is asked about.', 'zorderz' ),
		'zkv_mail_older_answer'    => __( 'What the administrator said about them.', 'zorderz' ),
		'zkv_ext_links.token_hash' => __( 'What a link you gave out is checked against. The link itself cannot be read from it, and it opens the same document on the new site.', 'zorderz' ),
	),
	'parts'    => array(
		// Without the key the new site reads "locked" and asks for the recovery code (ZKV_Private::unlock()).
		'zkv_private_key' => array( 'w' => 'left at the other site' ),
	),
	'files'    => array(
		'vault' => array(
			'dir'   => array( 'ZKV_File_Names', 'vault_dir' ),
			'types' => array( 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt', 'md', 'rtf', 'odt', 'ods', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'tif', 'tiff', 'bmp', 'mp3', 'm4a', 'wav', 'ogg', 'webm', 'mp4', 'mov', 'vtt', 'srt', 'zkvp' ),
		),
	),
	'says'     => array(
		__( 'Private documents go as they are kept: locked. On the new site an administrator types the recovery code once (Knowledge → Private documents). Without that code nobody can open them there.', 'zorderz' ),
	),
);
