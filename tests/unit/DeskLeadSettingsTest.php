<?php
/**
 * What a business says about its estimates' leads: off and empty until somebody does, by the CRM's own names, from the
 * settings screen or from an Identity Pack, and read through the CRM mappings by everything of Estimates that touches a lead.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-lead-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( $setting, $code, $message, $type = 'error' ) { $GLOBALS['zdz_test_settings_errors'][] = $message; }
}

final class DeskLeadSettingsTest extends ZDZ_Test_DeskOld_LeadCase {

	public function test_nothing_said_is_off_and_names_nothing(): void {
		unset( $GLOBALS['zdz_test_options']['zest_crm_lead'] );
		$this->assertSame( array( 'desk' => false, 'estimates' => false, 'number_field' => '', 'stage' => '', 'accepted' => '', 'pipelines' => array() ), ZEST_Crm_Lead_Settings::get() );
		$this->assertSame( array(), ZEST_Crm_Lead_Settings::mappings( array() ) );
		$GLOBALS['zdz_test_options']['zest_crm_lead'] = 'broken';
		$this->assertFalse( ZEST_Crm_Lead_Settings::desk() );
		$this->assertFalse( ZEST_Crm_Lead_Settings::estimates() );
		$this->wants( true );
		$this->assertSame( array( true, false ), array( ZEST_Crm_Lead_Settings::desk(), ZEST_Crm_Lead_Settings::estimates() ), 'the desk\'s switch does not switch on the other' );
	}

	public function test_the_names_answer_the_crm_mappings_and_never_replace_one_that_is_there(): void {
		$this->wants( false, array( 'number_field' => 'Estimate Number', 'stage' => 'New estimate', 'pipelines' => array( 'sample-unit' => 'Sales' ) ) );
		$got = ZEST_Crm_Lead_Settings::mappings( array( 'milestones' => array( 'new_estimate' => array( 'external_id' => '31' ) ), 'tags' => array( 'x' => 1 ) ) );
		$this->assertSame( array( 'external_id' => 'Estimate Number', 'name' => 'Estimate Number' ), $got['custom_fields']['billing_document_number'] );
		$this->assertSame( '31', $got['milestones']['new_estimate']['external_id'] );
		$this->assertSame( 'Sales', $got['pipelines']['sample-unit']['external_id'] );
		$this->assertSame( array( 'x' => 1 ), $got['tags'] );
		// "Add measurements", the follow-ups and the change notes tell a lead by the same field.
		$lead = array( 'customFields' => array( 'Estimate Number' => '1042' ), 'contacts' => array( array( 'id' => 41 ) ) );
		$this->assertTrue( ZEST_Added_Measurements::lead_matches( $lead, '1042', '', ZEST_Added_Measurements::estimate_fields() )['ok'] );
		$this->assertFalse( ZEST_Added_Measurements::lead_matches( $lead, '1043', '41', ZEST_Added_Measurements::estimate_fields() )['ok'], 'the field names another estimate' );
	}

	public function test_what_the_form_sends_is_cleaned(): void {
		$this->catalog( array( 'sample-visit' => 'Sample Visit' ) );
		$got = ZEST_Crm_Lead_Settings::clean( array( 'desk' => '1', 'number_field' => "  Estimate\n Number ", 'stage' => str_repeat( 'x', 150 ), 'pipelines' => "sample-unit = Sales\r\nno equals sign\nSample visit = Calls\nSample Thing = Repairs\n = Nobody\nsample-part =\nother=A = B" ) );
		if ( isset( $GLOBALS['zdz_test_settings_errors'] ) ) {
			$said = html_entity_decode( (string) end( $GLOBALS['zdz_test_settings_errors'] ), ENT_QUOTES );
			$this->assertStringContainsString( 'left out: "no equals sign", "Sample Thing = Repairs", "= Nobody", "sample-part =".', $said );
			$this->assertStringNotContainsString( 'other=A', $said );
		}
		$this->assertSame( array( 1, 'Estimate Number', 100 ), array( $got['desk'], $got['number_field'], strlen( $got['stage'] ) ) );
		$this->assertSame( array( 'sample-unit' => 'Sales', 'sample-visit' => 'Calls', 'other' => 'A = B' ), $got['pipelines'], 'an item by its name or its id; a name the catalog does not have is left out' );
		$this->assertSame( array( 'desk' => 0, 'estimates' => 0, 'number_field' => '', 'stage' => '', 'accepted' => '', 'pipelines' => array() ), ZEST_Crm_Lead_Settings::clean( null ) );
		$this->assertSame( array( 0, 1 ), array_values( array_slice( ZEST_Crm_Lead_Settings::clean( array( 'estimates' => '1' ) ), 0, 2 ) ) );
		$this->assertSame( $got, ZEST_Crm_Lead_Settings::clean( $got ), 'cleaned again it stays the same' );
	}

	public function test_a_pack_fills_the_same_option_and_a_wrong_value_is_refused(): void {
		$GLOBALS['zdz_test_options']['zest_crm_lead'] = array( 'desk' => 0, 'stage' => 'Kept' );
		$pack = ZEST_Crm_Lead_Settings::pack( array() )['estimate-crm-leads'];
		$this->assertSame( array( 'mappings' => array( 'crm.desk_leads', 'crm.estimate_leads', 'crm.number_field', 'crm.lead_stage', 'crm.accepted_stage', 'crm.lead_pipelines' ) ), $pack['paths'] );
		$plan = ZEST_Crm_Lead_Settings::plan( array( 'crm.desk_leads' => true, 'crm.estimate_leads' => true, 'crm.number_field' => 'Estimate Number', 'crm.accepted_stage' => 'Order', 'crm.lead_pipelines' => array( 'sample-unit' => 'Sales' ) ) );
		$this->assertSame( array(), $plan['refused'] );
		$this->assertSame( array( array( 'zest_crm_lead', 'desk', 1 ), array( 'zest_crm_lead', 'estimates', 1 ), array( 'zest_crm_lead', 'number_field', 'Estimate Number' ), array( 'zest_crm_lead', 'accepted', 'Order' ), array( 'zest_crm_lead', 'pipelines', array( 'sample-unit' => 'Sales' ) ) ), array_map( static function ( $w ) {
			return array( $w['option'], $w['key'], $w['value'] );
		}, $plan['writes'] ) );
		$bad = ZEST_Crm_Lead_Settings::plan( array( 'crm.desk_leads' => 'maybe', 'crm.estimate_leads' => 1, 'crm.number_field' => ' ', 'crm.lead_stage' => array(), 'crm.accepted_stage' => array(), 'crm.lead_pipelines' => array( 'Not An Id' => 'Sales' ) ) );
		$this->assertSame( array( 'crm.desk_leads', 'crm.estimate_leads', 'crm.number_field', 'crm.lead_stage', 'crm.accepted_stage', 'crm.lead_pipelines' ), array_column( $bad['refused'], 'path' ) );
		$this->assertSame( array(), $bad['writes'] );
	}

	public function test_the_screen_says_how_the_leads_stand_and_escapes_what_was_typed(): void {
		$this->wants( true, array( 'number_field' => '"><b>x', 'stage' => '', 'pipelines' => array( 'sample-unit' => 'Sales' ) ) );
		$this->emailed();
		ob_start();
		ZEST_Crm_Lead_Settings::rows();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'In the last 90 days: 0 in the CRM, 1 waiting.', $html );
		$this->assertStringContainsString( 'sample-unit = Sales', $html );
		$this->assertStringNotContainsString( '<b>x', $html );
		$this->assertStringNotContainsString( "\u{2014}", $html );
		ZEST_Nutshell::$test_client = new stdClass();
		ob_start();
		ZEST_Crm_Lead_Settings::rows();
		$this->assertStringContainsString( 'No CRM is connected yet', (string) ob_get_clean() );
	}
}
