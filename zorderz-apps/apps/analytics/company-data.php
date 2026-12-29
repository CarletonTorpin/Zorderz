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
	'names'    => array( 'zana_' ),
	'tables'   => array(
		'zana_ledger_*'           => array( 'copy', __( 'A copy of your invoices, estimates, payments and leads.', 'zorderz' ) ),
		'zana_ad_days'            => array( 'copy', __( 'A copy of what your advertising account counted, day by day. It is read again.', 'zorderz' ) ),
		'zana_web_days'           => array( 'copy', __( 'A copy of your website\'s visits, day by day. They are read again.', 'zorderz' ) ),
		'zana_turn_jobs'          => array( 'queue', __( 'Answers that were being written.', 'zorderz' ) ),
		'zana_files'              => array( 'queue', __( 'Files somebody just put beside a question. They are deleted after minutes.', 'zorderz' ) ),
		'zana_turn_timings'       => array( 'state', __( 'How long answers took on this server.', 'zorderz' ) ),
		'zana_chat_reads'         => array( 'state', __( 'Which administrator opened a chat somebody shared.', 'zorderz' ) ),
		'zana_push_subscriptions' => array( 'key', __( 'Which phones get a notice from this site.', 'zorderz' ) ),
	),
	'settings' => array(
		'zana_vapid_*'             => array( 'key', __( 'The pair of keys this site signs its phone notices with.', 'zorderz' ) ),
		'zana_ads_client_*'        => array( 'key', __( 'The keys to your advertising account.', 'zorderz' ) ),
		'zana_ads_developer_token' => array( 'key', __( 'The keys to your advertising account.', 'zorderz' ) ),
		'zana_ads_token'           => array( 'key', __( 'The sign-in to your advertising account.', 'zorderz' ) ),
		'zana_ads_account'         => array( 'link', __( 'Which advertising account this site reads.', 'zorderz' ) ),
		'zana_ads_version'         => array( 'link', __( 'Which version of its interface this site asks.', 'zorderz' ) ),
		'zana_web_client_*'        => array( 'key', __( 'The keys to your website statistics.', 'zorderz' ) ),
		'zana_web_token'           => array( 'key', __( 'The sign-in to your website statistics.', 'zorderz' ) ),
		'zana_web_property'        => array( 'link', __( 'Which website statistics this site reads.', 'zorderz' ) ),
		'zana_feed_status'         => array( 'link', __( 'How the connections to your advertising account and website statistics stand.', 'zorderz' ) ),
		'zana_feeds_state'         => array( 'state', __( 'How far your advertising and website figures were read.', 'zorderz' ) ),
		'zana_feeds_db'            => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zana_db_version'          => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zana_more_db_version'     => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zana_ledger_db'           => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zana_referrals_db'        => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zana_research_db'         => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zana_ledger_state'        => array( 'state', __( 'How far the copy of your billing was read.', 'zorderz' ) ),
		'zana_ledger_lock'         => array( 'state', __( 'A lock held for a moment while your billing is read.', 'zorderz' ) ),
		'zana_agg_figs_*'          => array( 'copy', __( 'Figures shown to an account in Privacy View. They are worked out again.', 'zorderz' ) ),
		'zana_umem_queue'          => array( 'queue', __( 'Chats still to be read for "About you".', 'zorderz' ) ),
		'zana_pv_dm_sessions'      => array( 'state', __( 'Which chat an account in Privacy View answers messages from.', 'zorderz' ) ),
		'zana_pv_dm_daily_usd'     => array( 'state', __( 'What the answers of an account in Privacy View may cost a day. Each site\'s administrator decides.', 'zorderz' ) ),
		'zana_pv_dm_spend'         => array( 'state', __( 'What its answers cost today.', 'zorderz' ) ),
		'_zana_*'                  => array( 'state', __( 'A lock held for a moment while something is saved.', 'zorderz' ) ),
	),
	'people'   => array(
		'zana_push_tests'   => array( 'state', __( 'How often a person tried a test notice.', 'zorderz' ) ),
		'zana_digest_sent'  => array( 'state', __( 'The day a person last got the email about their own chats.', 'zorderz' ) ),
		'zana_shares_chats' => array( 'state', __( 'Whether a person lets the administrators read their chats. Each person says so again on a new site.', 'zorderz' ) ),
		'zana_customer_view' => array( 'state', __( 'Whether a person\'s chat is shown to a customer just now.', 'zorderz' ) ),
		'zana_ai_day*'      => array( 'state', __( 'What a person\'s chats cost today.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zana_email_cooldown'      => __( 'When each customer was last written to, so that nobody is written to too often.', 'zorderz' ),
		'zana_email_cooldown_days' => __( 'Your choice: how many days lie between two emails to a customer.', 'zorderz' ),
		'zana_cooldown_keywords'   => __( 'Your choice: which words make an email count.', 'zorderz' ),
		'zana_facts_version'       => __( 'How often the company facts were changed.', 'zorderz' ),
		'zana_sessions'            => __( 'The chats people had with the Ai. No sign-in is in it.', 'zorderz' ),
		'zana_style_learned_at'    => __( 'When a person\'s way of writing was last learned.', 'zorderz' ),
		'zana_umem_last_week'      => __( 'Which week was last read for "About you".', 'zorderz' ),
	),
	'make'     => array(
		'zana_research' => array( 'ZANA_Research_Store', 'maybe_install' ),
	),
);
