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
	'names'    => array( 'zim_' ),
	'tables'   => array(
		'zim_push_subscriptions' => array( 'key', __( 'Which phones get a notice from this site.', 'zorderz' ) ),
		'zim_notification_queue' => array( 'queue', __( 'Notices waiting to go out.', 'zorderz' ) ),
	),
	'settings' => array(
		'zim_vapid_*'                    => array( 'key', __( 'The pair of keys this site signs its phone notices with.', 'zorderz' ) ),
		'zim_email_reply_secret'         => array( 'key', __( 'The key of the mailbox that answers arrive in.', 'zorderz' ) ),
		'zim_email_reply_last_self_poll' => array( 'state', __( 'When that mailbox was last looked at.', 'zorderz' ) ),
		'zim_email_reply_self_seen'      => array( 'state', __( 'Which of its emails were read already.', 'zorderz' ) ),
		'zim_email_reply_self_place'     => array( 'state', __( 'How far that mailbox was read.', 'zorderz' ) ),
		'zim_needs_reseed'               => array( 'state', __( 'Whether the first channels are still to be made here.', 'zorderz' ) ),
		'zim_db_version'                 => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
	'people'   => array(
		'zim_push_tests'         => array( 'state', __( 'How often a person tried a test notice.', 'zorderz' ) ),
		'zim_last_email_convo_*' => array( 'state', __( 'When a person was last emailed about a conversation.', 'zorderz' ) ),
	),
	'records'  => array(
		'_zim_att_token' => array( 'key', __( 'The private part of a file\'s address. The new site makes its own.', 'zorderz' ) ),
	),
);
