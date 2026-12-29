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

// The document desk's work, a step at a time: the site that began a document finishes it.
$zest_under_way = __( 'Documents the Document desk is not finished with. The site that began one finishes it.', 'zorderz' );
$zest_lock      = __( 'A lock held for a moment while something is saved.', 'zorderz' );
$zest_told      = __( 'That a salesperson was told of something already. Only this site can read it.', 'zorderz' );

return array(
	'names'    => array( 'zest_' ),
	'tables'   => array(
		'zest_parse_jobs'    => array( 'queue', __( 'Estimates the Ai was reading.', 'zorderz' ) ),
		'zest_client_index'  => array( 'copy', __( 'The customer list of your billing system, for the search box.', 'zorderz' ) ),
		'zest_outside_watch' => array( 'copy', __( 'What each document in your billing system said when it was last looked at.', 'zorderz' ) ),
		'zest_away'          => array( 'queue', $zest_under_way ),
		'zest_history'       => array( 'copy', __( 'What the sealed history of your billing system has of each document. The history itself is in a store of its own.', 'zorderz' ) ),
	),
	'rows'     => array(
		'zest_estimates' => array( 'pv_test', array( '0', '' ), 'test', __( 'Test estimates of an account in Privacy View.', 'zorderz' ) ),
	),
	'belongs'  => array(
		'zest_followups' => array( 'estimate_id' => 'zest_estimates' ),
		'zest_reach'     => array( 'estimate_id' => 'zest_estimates' ),
	),
	'settings' => array(
		'zest_db_version'                => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zest_client_index_*'            => array( 'state', __( 'How far the customer list was read.', 'zorderz' ) ),
		'zest_outside_watch_state'       => array( 'state', __( 'How far the documents in your billing system were looked at.', 'zorderz' ) ),
		'zest_outside_watch_table'       => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zest_accept_watch_reads'        => array( 'state', __( 'How often your billing system was asked today.', 'zorderz' ) ),
		'zest_accept_watch_open'         => array( 'state', __( 'Which estimates were seen still open in your billing system.', 'zorderz' ) ),
		'zest_sync_reads'                => array( 'state', __( 'When each estimate was last compared with your billing system.', 'zorderz' ) ),
		'zest_lost_answers'              => array( 'state', __( 'Changes that your billing system gave no answer to, as fingerprints.', 'zorderz' ) ),
		'zest_est_said'                  => array( 'copy', __( 'What your billing system last said of each estimate: its price, and whether it is still there.', 'zorderz' ) ),
		'zest_sale_form'                 => array( 'state', __( 'Your blank paper sale form: a PDF kept on this site. Choose it again on the new one.', 'zorderz' ) ),
		'_zest_once_*'                   => array( 'state', $zest_lock ),
		'_zest_invno_*'                  => array( 'state', $zest_lock ),
		'zest_rows_note_*'               => array( 'queue', __( 'Measurement rows read from a photo, on their way to the CRM.', 'zorderz' ) ),

		// The document desk writes to the billing system. Whether it may is decided on each site, by its administrator, once
		// that site's gateway has answered. What a business says on its papers goes ("goes", below).
		'zest_desk_mode'                 => array( 'state', __( 'Whether the Document desk is on. Turn it on again on the new site, once its keys are there.', 'zorderz' ) ),
		'zest_desk_since'                => array( 'state', __( 'From when this site\'s Document desk has been on.', 'zorderz' ) ),
		'zest_desk_owing_sent'           => array( 'state', __( 'Whether the Document desk marks an invoice that is still owing as sent. Choose it again on the new site.', 'zorderz' ) ),
		'zest_desk_for_override'         => array( 'state', __( 'Whose a document is, where an administrator chose somebody while it was under way.', 'zorderz' ) ),
		'zest_desk_catchup*'             => array( 'state', __( 'When the Document desk last did its round.', 'zorderz' ) ),
		'zest_desk_*lock'                => array( 'state', $zest_lock ),
		'_zest_desk_*'                   => array( 'state', $zest_lock ),
		'_zest_desk_agr_*'               => array( 'state', $zest_told ),
		'zest_dv_told_*'                 => array( 'state', $zest_told ),
		'zest_desk_write_streak'         => array( 'state', __( 'How often in a row a write failed.', 'zorderz' ) ),
		'zest_desk_uncounted_backs'      => array( 'state', __( 'How often a write was put off.', 'zorderz' ) ),
		'zest_desk_source_down'          => array( 'state', __( 'How often the desk\'s storage did not answer.', 'zorderz' ) ),
		'zest_desk_admin_notes'          => array( 'state', __( 'What the Document desk\'s last rounds had to tell the administrator.', 'zorderz' ) ),
		'zest_desk_dates_*'              => array( 'state', __( 'What the Document desk\'s last rounds had to tell the administrator.', 'zorderz' ) ),
		'zest_desk_accept_*'             => array( 'queue', $zest_under_way ),
		'zest_desk_mark_*'               => array( 'queue', $zest_under_way ),
		'zest_desk_*_pending'            => array( 'queue', $zest_under_way ),
		'zest_desk_left_drafts'          => array( 'queue', $zest_under_way ),
		'zest_desk_paid_watch'           => array( 'queue', $zest_under_way ),
		'zest_away_mode'                 => array( 'state', __( 'Whether Estimates goes on with the Document desk while the billing system does not answer. Turn it on again on the new site.', 'zorderz' ) ),
		'zest_away_since'                => array( 'state', __( 'Since when the billing system has not answered.', 'zorderz' ) ),
		'zest_away_open'                 => array( 'state', __( 'That something is unfinished.', 'zorderz' ) ),
		'zest_away_care'                 => array( 'state', __( 'What the administrators were told about sending to the billing system, and when.', 'zorderz' ) ),
		'zest_away_clients'              => array( 'state', __( 'Which customer details this app wrote in the billing system, as marks only this site can read.', 'zorderz' ) ),
		'zest_away_*lock'                => array( 'state', $zest_lock ),
		'zest_later'                     => array( 'queue', $zest_under_way ),
		'zest_later_c'                   => array( 'queue', $zest_under_way ),
		'zest_later_*lock'               => array( 'state', $zest_lock ),
		'zest_desk_unsure'               => array( 'queue', $zest_under_way ),
		'zest_desk_lead_*'               => array( 'queue', __( 'Estimates whose lead in the CRM is on its way.', 'zorderz' ) ),
		'zest_desk_old_*'                => array( 'queue', __( 'What the Document desk remembers of older documents it sent again.', 'zorderz' ) ),
		'zest_desk_old_sent_to_s'        => array( 'sealed', __( 'Where older documents were last sent to.', 'zorderz' ) ),
		'zest_desk_seen_*'               => array( 'state', __( 'What a customer had before them when they approved a document. The document itself is in the desk\'s storage.', 'zorderz' ) ),
		'zest_desk_print_*'              => array( 'state', __( 'What an older document came onto the Document desk with.', 'zorderz' ) ),
		'zest_desk_fill_ins'             => array( 'copy', __( 'Words to fill in that the price list holds.', 'zorderz' ) ),
		'zest_desk_view_rewrite_version' => array( 'state', __( 'That this site knows the address of the customer\'s page.', 'zorderz' ) ),

		// The sealed history is kept from one site: its key is checked by hand there.
		'zest_history_mode'              => array( 'state', __( 'Whether the sealed history of your billing system is kept. Turn it on again on the new site, with the check code of your key.', 'zorderz' ) ),
		'zest_history_key'               => array( 'state', __( 'For which key and which address the sealed history was turned on.', 'zorderz' ) ),
		'zest_history_state'             => array( 'state', __( 'How far the sealed history has come.', 'zorderz' ) ),
		'_zest_history_*'                => array( 'state', $zest_lock ),

		'zest_pv_job_*'                  => array( 'state', $zest_lock ),
		'zest_pv_send_*'                 => array( 'state', $zest_lock ),
		'zest_pv_n_*'                    => array( 'state', __( 'How much an account in Privacy View has made today.', 'zorderz' ) ),
	),
	'people'   => array(
		'zest_et_*' => array( 'key', __( 'A person\'s pass to edit one estimate for a short while.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zest_reassign_from_codes' => __( 'Your choice: whose estimates may be handed over.', 'zorderz' ),
		'zest_accept_watch_since'  => __( 'From when approvals in your billing system are watched for.', 'zorderz' ),
		'zest_accept_watch_knows'  => __( 'Whether that day is settled.', 'zorderz' ),
		'zest_desk_led_*'          => __( 'Which lead in the CRM an estimate has, so that it never gets a second one.', 'zorderz' ),
		'zest_agr_signed_*'        => __( 'Whether an estimate\'s agreement was signed, and how.', 'zorderz' ),
		'zest_bv_szlast_*'         => __( 'The sizes last read from a document in your billing system.', 'zorderz' ),
		'zest_desk_link_days'      => __( 'Your choice: how long a customer\'s link opens a document.', 'zorderz' ),
		'zest_docs_gate_url'       => __( 'Where the desk\'s storage is. The key beside it stays.', 'zorderz' ),
		'zest_history_resend'      => __( 'Your choice: whether estimates made in your billing system itself can be opened and sent again.', 'zorderz' ),
	),
	'says'     => array(
		__( 'The Document desk is off on the new site until an administrator turns it on there. The ways to pay, the terms, the payment schedule and who sees every document come along.', 'zorderz' ),
	),
);
