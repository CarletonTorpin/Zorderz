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
		'label' => __( 'Single-operator mode', 'zorderz' ),
		'what'  => __( 'Single-operator mode (one person runs everything: allow self-scheduling and self-attested completion)', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return (bool) get_option( 'zjob_solo_operator', false ); },
	),
	array(
		'label' => __( 'Who sets the time', 'zorderz' ),
		'what'  => __( 'Whoever does the job, always: they also move a time somebody else set.', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZJOB_Set_Time::OWN === ZJOB_Set_Time::rule(); },
	),
	array(
		'label' => __( 'A job without an estimate', 'zorderz' ),
		'what'  => __( 'Show the "New job" form to people who may hand jobs off', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZJOB_Rules::manual_form(); },
	),
	array(
		'label' => __( 'Amounts on an opened job', 'zorderz' ),
		'what'  => __( 'Show what the lines of its estimate cost to everybody who may open the job', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZJOB_Rules::job_amounts(); },
	),
	array(
		'label' => __( 'Test work', 'zorderz' ),
		'what'  => __( 'Keep tests out of the Projects list and out of My next', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZJOB_Rules::hide_tests(); },
	),
	array(
		'label' => __( 'What you count', 'zorderz' ),
		'page'  => 'zjob-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== ZJOB_Project_Types::clean_words( get_option( Zjob_Project_Resolver::COUNT_WORDS, array() ) ); },
	),
	array(
		'label' => __( 'The stage in your CRM', 'zorderz' ),
		'what'  => __( 'A job says which stage its lead is in', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ! empty( ZJOB_Rules::crm()['follow'] ); },
	),
	array(
		'label' => __( 'Whose move it is in each stage:', 'zorderz' ),
		'page'  => 'zjob-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== ZJOB_Rules::moves(); },
	),
	array(
		'label' => __( 'Who does the next step', 'zorderz' ),
		'page'  => 'zjob-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== (array) get_option( ZJOB_My_Next::OWNERS_OPTION, array() ); },
	),
	array(
		'label' => __( 'Log a repair', 'zorderz' ),
		'what'  => __( 'Show "Log a repair" in Projects', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZJOB_Repair_Log::on(); },
	),
	array(
		'label' => __( 'The day in the paperwork', 'zorderz' ),
		'what'  => __( 'Read the day of the work out of our estimates and invoices, and suggest it', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZDZ_Inference_Dates::settings()['on']; },
	),
	array(
		'label' => __( 'Ask whether the work is finished', 'zorderz' ),
		'what'  => __( 'After Done in the camera at a customer\'s house, ask once whether the job is finished', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZJOB_Ask_Finished::settings()['on']; },
	),
	array(
		'label' => __( 'Teams of Projects', 'zorderz' ),
		'page'  => 'zjob-settings',
		'needs' => 'value',
		'on'    => static function () { return array() !== ZJOB_Part_Teams::all(); },
	),
	array(
		'label' => __( 'Somebody on a team may open every Project of the team', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZJOB_Part_Teams::sees_on(); },
	),
	array(
		'label' => __( 'They see what the supplier charges', 'zorderz' ),
		'in'    => __( 'In the Jobs app: Projects, the materials list, under "Who checks and orders materials".', 'zorderz' ),
		'on'    => static function () { return ZJOB_Project_Orders::rules()['operators_see_costs']; },
	),
	array(
		'label' => __( 'Jobs in Privacy View', 'zorderz' ),
		'what'  => __( 'Open the Jobs tile to an account in Privacy View', 'zorderz' ),
		'page'  => 'zjob-settings',
		'on'    => static function () { return ZJOB_Privacy_View::open(); },
	),
);
