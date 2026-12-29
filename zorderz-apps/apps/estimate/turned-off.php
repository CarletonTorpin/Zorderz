<?php
/**
 * What of this app waits for a switch or a value: its rows on Zorderz → Turned off as it ships. ZDZ_Turned_Off (the theme)
 * explains each part. The words are those of the page a row leads to.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	array(
		'label' => __( 'Sizes on the customer\'s paper', 'zorderz' ),
		'what'  => __( 'Team only', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'team_only' === get_option( 'zest_sizes_on_paper', 'keep' ); },
	),
	array(
		'label' => __( 'What is said about one line', 'zorderz' ),
		'what'  => __( 'Is printed under that line too', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'paper' === get_option( 'zest_line_notes', 'team' ); },
	),
	array(
		'label' => __( 'Days said in words', 'zorderz' ),
		'what'  => __( 'Written as the date', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'date' === get_option( ZEST_Making::DATES, 'keep' ); },
	),
	array(
		'label' => __( 'The line that says where the job is', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== ZEST_Making::location()['name']; },
	),
	array(
		'label' => __( 'Who may save an estimate without prices', 'zorderz' ),
		'what'  => __( 'Whoever makes estimates, after a question', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'sellers' === get_option( ZEST_Making::ZERO_BY, 'office' ); },
	),
	array(
		'label' => __( 'Bring a returning customer\'s details in the billing system up to date from a new estimate', 'zorderz' ),
		'what'  => __( 'Yes, before the estimate is made', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'update' === get_option( ZEST_Making::COMES, 'keep' ); },
	),
	array(
		'label' => __( 'Lines without a price', 'zorderz' ),
		'what'  => __( 'Allowed beside priced lines', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'on' === get_option( 'zest_free_lines', 'off' ); },
	),
	array(
		'label' => __( 'Safe Mode for prices', 'zorderz' ),
		'what'  => __( 'Hide prices from everybody but owners and administrators', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return (bool) get_option( ZEST_Rights::BLIND_OPT, false ); },
	),
	array(
		'label' => __( 'Who the office sees on the Open list', 'zorderz' ),
		'what'  => __( 'Everybody\'s open estimates', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'on' === get_option( ZEST_Rights::OFFICE_OPT, 'off' ); },
	),
	array(
		'label' => __( 'The shared device', 'zorderz' ),
		'what'  => __( 'Its ask bar may look up a customer\'s estimates and invoices', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return (bool) get_option( ZEST_Rights::SHARED_OPT, false ); },
	),
	array(
		'label' => __( 'Where open estimates stand', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZEST_Follow_Clock::on(); },
	),
	array(
		'label' => __( 'When you are paid', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'needs' => 'value',
		'on'    => static function () { return ZEST_Payment_Plan::any(); },
	),
	array(
		'label' => __( 'Payment schedule in estimate notes', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'on' === ZEST_Terms_Note::mode(); },
	),
	array(
		'label' => __( 'Tax', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'needs' => 'value',
		'on'    => static function () { return ZEST_Tax::on(); },
	),
	array(
		'label' => __( 'Follow-up line on billing estimates', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'on' === ZEST_Followup::mode(); },
	),
	array(
		'label' => __( 'Estimates\' leads in the CRM', 'zorderz' ),
		'what'  => __( 'Make a lead when an estimate is made in Estimates', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZEST_Crm_Lead_Settings::estimates(); },
	),
	array(
		'label' => __( 'Stage a lead moves to when its estimate is accepted', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'needs' => 'value',
		'on'    => static function () { return '' !== ZEST_Crm_Lead_Settings::get()['accepted']; },
	),
	array(
		'label' => __( 'One lead, kept current', 'zorderz' ),
		'what'  => __( 'Set the total and the number on the lead again when its estimate is changed here', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 1 === ZEST_Crm_Keep::get()['current']; },
	),
	array(
		'label' => __( 'Put links to the photos an estimate or its measurements were read from on the lead', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZEST_Crm_Keep::photos(); },
	),
	array(
		'label' => __( 'Estimate changes on the CRM lead', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'on' === ZEST_Change_Note::mode(); },
	),
	array(
		'label' => __( 'Changes made in the billing system itself', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'on' === get_option( 'zest_outside_watch', 'off' ); },
	),
	array(
		'label' => __( 'Document desk', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZEST_Desk::on(); },
	),
	array(
		'label' => __( 'Make a lead when an estimate is first emailed from the Document desk', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZEST_Crm_Lead_Settings::desk(); },
	),
	array(
		'label' => __( 'Documents of the desk go to the billing system', 'zorderz' ),
		'in'    => __( 'In Estimates: Document desk, Admin.', 'zorderz' ),
		'on'    => static function () { return ZEST_Desk_Catchup::on(); },
	),
	array(
		'label' => __( 'Estimates goes on while the billing system does not answer', 'zorderz' ),
		'in'    => __( 'In Estimates: Document desk, Admin.', 'zorderz' ),
		'on'    => static function () { return ZEST_Away::on(); },
	),
	array(
		'label' => __( 'The history of the billing system is kept', 'zorderz' ),
		'in'    => __( 'In Estimates: Document desk, Admin.', 'zorderz' ),
		'on'    => static function () { return 'on' === ZEST_History_Copy::mode(); },
	),
	array(
		'label' => __( 'Estimates in Privacy View', 'zorderz' ),
		'what'  => __( 'Look only', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return ZEST_Privacy_View::open(); },
	),
	array(
		'label' => __( 'Test estimates in Privacy View', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'on'    => static function () { return 'on' === get_option( ZEST_PV_Test::OPTION, 'off' ); },
	),
	array(
		'label' => __( 'Who sees every desk document', 'zorderz' ),
		'page'  => 'zdz-core-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== array_filter( (array) get_option( ZEST_Desk::SEE_ALL_ROLES, array() ) ); },
	),
);
