<?php
/**
 * One estimate's lead in the CRM, asked for so that every step says what is known: done, clearly not done, or nobody can tell.
 *
 *   - the contact is the one the CRM knows by the email address, else a new one; when the CRM does not answer, none is made;
 *   - a lead is asked for once; once more without the number only when the CRM plainly refused that field;
 *   - a look-up takes a lead for the estimate's own only by its number field, by its note, or as the one lead without any
 *     number made at that moment; when it cannot tell it says so;
 *   - the note keeps the measurement block's contract with the prep app, and no gate code leaves in it.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-lead-stubs.php';

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-nutshell.php';

/** The CRM client with an answer of ours in place of the request. */
final class ZDZ_Test_DeskOld_Client extends ZDZ_Core_Nutshell {
	public $answer;
	public $sent      = array();
	public $connected = true;

	public function __construct() {
	}

	public function is_configured(): bool {
		return $this->connected;
	}

	protected function post( array $payload, int $timeout ) {
		$this->sent[] = array( $payload, $timeout );
		return $this->answer;
	}
}

final class DeskLeadCrmTest extends ZDZ_Test_DeskOld_LeadCase {

	const MORGAN = array( 'first_name' => 'Morgan', 'last_name' => 'Example', 'email' => 'morgan@example.com', 'phone' => '+1 (555) 555-0101', 'street' => '1 First Street', 'city' => 'Springfield', 'state' => 'ST', 'zip' => '00001' );

	private function asked_for( array $over = array() ): array {
		return ZEST_Crm_Lead::make( $over + array(
			'contact'     => '41',
			'number'      => 'DESK-E-0105-ABCD',
			'customer'    => self::MORGAN,
			'items'       => array(
				array( 'description' => 'Location', 'sub_description' => 'Springfield', 'quantity' => 1, 'unit_price' => 0 ),
				array( 'description' => 'Widget', 'sub_description' => "Blue [wide],\n12x24 at $5.00", 'quantity' => 2, 'unit_price' => 111 ),
				array( 'description' => 'Lamp', 'sub_description' => '', 'quantity' => 1.5, 'unit_price' => 400 ),
			),
			'value'       => 822,
			'salesperson' => 'Alex Example',
			'line'        => '(Lead made by the Document desk when DESK-E-0105-ABCD was first emailed.)',
		) );
	}

	/* ── a request that keeps its outcome ────────────────────────────── */

	public function test_the_client_says_how_a_call_ended(): void {
		$c         = new ZDZ_Test_DeskOld_Client();
		$said      = function ( $answer ) use ( $c ) {
			$c->answer = is_array( $answer ) ? array( 'response' => array( 'code' => $answer[0] ), 'body' => $answer[1] ) : $answer;
			return array_values( $c->rpc_outcome( 'newLead', array( 'lead' => array( 'description' => 'x' ) ), 10 ) );
		};
		$this->assertSame( array( true, array( 'id' => 7 ), 200, '' ), $said( array( 200, '{"result":{"id":7}}' ) ) );
		$this->assertSame( array( false, null, 200, 'No such field' ), $said( array( 200, '{"error":{"code":1,"message":"No such field"},"result":null}' ) ) );
		$this->assertSame( array( false, null, 500, 'It broke' ), $said( array( 500, '{"error":"It broke"}' ) ) );
		$this->assertSame( array( false, null, 502, '' ), $said( array( 502, '<html>Bad gateway</html>' ) ), 'a page that is not the CRM\'s says nothing' );
		$this->assertSame( array( false, null, 200, '' ), $said( array( 200, '{"error":{"code":1}}' ) ) );
		$this->assertSame( array( false, null, 200, '' ), $said( array( 200, '{"result":null}' ) ) );
		$this->assertSame( array( false, null, 0, '' ), $said( new WP_Error( 'http_request_failed', 'timed out' ) ) );
		$this->assertSame( 10, $c->sent[0][1] );
		$this->assertSame( 'newLead', $c->sent[0][0]['method'] );
		$c->connected = false;
		$n            = count( $c->sent );
		$this->assertSame( array( false, null, 0, '' ), $said( array( 200, '{"result":1}' ) ) );
		$this->assertCount( $n, $c->sent, 'not connected: nothing is sent' );
	}

	/* ── the contact ─────────────────────────────────────────────────── */

	public function test_the_contact_is_the_one_known_by_the_address_else_a_new_one(): void {
		$this->crm->contacts = array( 41 => array( 'id' => 41, 'email' => array( array( 'address' => 'morgan@example.com' ) ) ) );
		$this->assertSame( '41', ZEST_Crm_Lead::contact( self::MORGAN ) );
		$this->assertSame( 0, $this->crm->asked( 'newContact' ) );
		$new = ZEST_Crm_Lead::contact( array( 'email' => 'blake@example.com' ) + self::MORGAN );
		$this->assertSame( array(
			'name'    => array( 'givenName' => 'Morgan', 'familyName' => 'Example' ),
			'email'   => array( array( 'address' => 'blake@example.com' ) ),
			'phone'   => array( array( 'number' => '5555550101' ) ),
			'address' => array( array( 'address_1' => '1 First Street', 'city' => 'Springfield', 'state' => 'ST', 'postalCode' => '00001' ) ),
		), $this->crm->sent( 'newContact' )['contact'] );
		$this->assertSame( (string) array_key_last( $this->crm->contacts ), $new );
	}

	public function test_a_business_elsewhere_keeps_its_numbers_whole(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => 'United Kingdom' ) ) );
		ZDZ_Business_Profile::flush();
		ZEST_Crm_Lead::contact( array( 'email' => 'a@example.com', 'phone' => '+44 1632 960001' ) + self::MORGAN );
		ZEST_Crm_Lead::contact( array( 'email' => 'b@example.com', 'phone' => '1 555 555 0111' ) + self::MORGAN );
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
		$this->assertSame( '+441632960001', $this->crm->sent( 'newContact', 0 )['contact']['phone'][0]['number'] );
		$this->assertSame( '15555550111', $this->crm->sent( 'newContact', 1 )['contact']['phone'][0]['number'] );
	}

	public function test_a_phone_the_crm_refuses_never_costs_the_contact(): void {
		$this->crm->say = array( 'newContact' => array( array( 200, 'Invalid phone number' ) ) );
		$id             = ZEST_Crm_Lead::contact( self::MORGAN );
		$this->assertNotSame( '', $id );
		$this->assertArrayNotHasKey( 'phone', $this->crm->sent( 'newContact', 1 )['contact'] );
		$this->assertSame( 'Phone (the CRM did not take it): +1 (555) 555-0101', $this->crm->contacts[ (int) $id ]['notes'][0]['body'] );
	}

	public function test_no_contact_and_no_note_when_the_crm_takes_it_neither_way(): void {
		$this->crm->say = array( 'newContact' => array( array( 200, 'Invalid phone number' ), array( 200, 'Not today' ) ) );
		$this->assertSame( '', ZEST_Crm_Lead::contact( self::MORGAN ) );
		$this->assertSame( array( 2, 0 ), array( $this->crm->asked( 'newContact' ), $this->crm->asked( 'newNote' ) ) );
	}

	public function test_a_gate_code_never_leaves_with_a_new_contact(): void {
		if ( ! ZEST_Sealed::on() ) {
			$this->assertSame( 'x', ZEST_Sealed::cut( 'x' ) );
			$this->markTestSkipped( 'Sealed codes are not part of this run.' );
		}
		ZEST_Crm_Lead::contact( array( 'last_name' => 'Example (gate code 4417)', 'email' => 'pin4418@example.com', 'phone' => '(555) 555-0101 gate 4417', 'street' => '1 First Street, gate code 4417' ) + self::MORGAN );
		$sent = $this->crm->sent( 'newContact' )['contact'];
		$this->assertStringNotContainsString( '4417', json_encode( $sent ) );
		$this->assertSame( '5555550101', $sent['phone'][0]['number'], 'nor as the end of a phone number' );
		$this->assertStringStartsWith( '1 First Street, ', $sent['address'][0]['address_1'] );
		$this->assertSame( 'pin4418@example.com', $sent['email'][0]['address'], 'an address that only looks like a code is not changed' );
	}

	public function test_no_answer_makes_no_contact(): void {
		$this->crm->dead = array( 'searchByEmail' );
		$this->assertSame( '', ZEST_Crm_Lead::contact( self::MORGAN ) );
		$this->assertSame( 0, $this->crm->asked( 'newContact' ), 'one made now could be the customer\'s second' );
		$this->crm->dead = array();
		$this->crm->say  = array( 'searchByEmail' => array( array( 200, 'Not an address' ) ) );
		$this->assertNotSame( '', ZEST_Crm_Lead::contact( self::MORGAN ), 'the CRM answered that it knows none' );
	}

	/* ── the lead ────────────────────────────────────────────────────── */

	public function test_a_lead_carries_only_what_the_business_has_named(): void {
		$got = $this->asked_for();
		$this->assertSame( 'made', $got['state'] );
		$this->assertSame( array( 'description' => 'Lamp & 2 Widget for Morgan Example in Springfield', 'contacts' => array( array( 'id' => 41 ) ), 'value' => array( 'amount' => 822.0, 'currency' => 'USD' ) ), $this->crm->sent( 'newLead' )['lead'] );
		$this->assertSame( 0, $this->crm->asked( 'findStagesets' ) );
		$this->wants( true, array( 'number_field' => 'Estimate Number', 'stage' => 'new estimate', 'pipelines' => array() ) );
		$this->crm->pipelines = array( array( 'id' => 3, 'name' => 'Repairs', 'milestones' => array( array( 'id' => 31, 'name' => 'Call back' ) ) ), array( 'id' => 4, 'name' => 'Sales', 'milestones' => array( array( 'id' => 41, 'name' => 'New estimate' ) ) ) );
		$this->asked_for();
		$lead = $this->crm->sent( 'newLead', 1 )['lead'];
		$this->assertSame( array( 'id' => 41 ), $lead['milestone'] );
		$this->assertArrayNotHasKey( 'stagesetId', $lead );
		$this->assertSame( array( 'Estimate Number' => 'DESK-E-0105-ABCD' ), $lead['customFields'] );
		$this->asked_for();
		$this->assertSame( 1, $this->crm->asked( 'findStagesets' ), 'the CRM\'s stages are kept for an hour' );
	}

	public function test_the_dearest_item_chooses_the_pipeline_and_the_stage_is_looked_for_in_it(): void {
		$GLOBALS['zdz_test_filters']['zdz_crm_mappings'] = static function () {
			return array( 'pipelines' => array( 'lamp' => array( 'external_id' => 'install' ) ), 'milestones' => array( 'new_estimate' => array( 'external_id' => 'New estimate' ) ) );
		};
		$this->crm->pipelines = array( array( 'id' => 3, 'name' => 'Sales', 'milestones' => array( array( 'id' => 31, 'name' => 'New estimate' ) ) ), array( 'id' => 4, 'name' => 'Installations', 'stages' => array( array( 'id' => 45, 'name' => 'New estimate' ) ) ) );
		$this->catalog( array( 'lamp' => 'Porch lamp' ), array( 'lamp' ) );
		$this->asked_for();
		$lead = $this->crm->sent( 'newLead' )['lead'];
		$this->assertSame( array( 4, array( 'id' => 45 ) ), array( $lead['stagesetId'], $lead['milestone'] ) );
		$this->assertStringStartsWith( 'Porch lamp & 2 Widget', $lead['description'], 'called what the catalog calls it' );
	}

	public function test_half_a_piece_is_half_its_price_when_the_dearest_is_looked_for(): void {
		$title = static function ( $qty ): string {
			return ZEST_Crm_Lead::title( array(), array( array( 'description' => 'Lamp', 'quantity' => $qty, 'unit_price' => 400 ), array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 300 ), array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 250 ) ) );
		};
		$this->assertStringStartsWith( 'Widget & Shelf', $title( 0.5 ), 'half a lamp comes to 200.00' );
		$this->assertStringStartsWith( 'Lamp & Widget', $title( 1 ) );
	}

	public function test_a_title_is_never_longer_than_the_crm_takes(): void {
		$t = ZEST_Crm_Lead::title( array( 'first_name' => str_repeat( 'é', 80 ), 'city' => 'Springfield' ), array( array( 'description' => str_repeat( 'Wide shelf ', 9 ), 'quantity' => 1, 'unit_price' => 5 ) ) );
		$this->assertSame( 100, mb_strlen( $t, 'UTF-8' ) );
		$this->assertStringEndsWith( '...', $t );
		$this->assertSame( 'Estimate', ZEST_Crm_Lead::title( array(), array() ) );
		$this->assertSame( 'Estimate for Morgan', ZEST_Crm_Lead::title( array( 'first_name' => 'Morgan' ), array( array( 'description' => 'Location', 'unit_price' => 0 ) ) ) );
	}

	public function test_only_a_plain_refusal_of_the_number_field_is_asked_again_without_it(): void {
		$this->wants( true, array( 'number_field' => 'Estimate Number' ) );
		$this->crm->say = array( 'newLead' => array( array( 200, 'Custom field "Estimate  number" takes digits only' ) ) );
		$got            = $this->asked_for();
		$this->assertSame( 'made', $got['state'] );
		$this->assertSame( 2, $this->crm->asked( 'newLead' ) );
		$this->assertArrayNotHasKey( 'customFields', $this->crm->sent( 'newLead', 1 )['lead'] );
		foreach ( array( array( 500, 'Estimate Number is wrong' ), array( 408, 'Estimate Number' ), array( 429, 'Estimate Number' ), array( 200, 'Something else' ), array( 502, '' ) ) as $say ) {
			$this->crm->calls = array();
			$this->crm->say   = array( 'newLead' => array( $say ) );
			$this->assertSame( array( 'state' => 'unclear', 'lead_id' => '' ), $this->asked_for(), implode( ' ', $say ) );
			$this->assertSame( 1, $this->crm->asked( 'newLead' ), implode( ' ', $say ) );
		}
		$this->crm->calls = array();
		$this->crm->say   = array( 'newLead' => array( array( 200, 'Estimate Number is taken' ) ) );
		$this->assertSame( 'unclear', $this->asked_for( array( 'number' => '1042' ) )['state'], 'a number of digits is what the field is for' );
		$this->assertSame( 1, $this->crm->asked( 'newLead' ) );
	}

	public function test_a_lead_without_its_note_is_still_that_lead(): void {
		$this->crm->say = array( 'newNote' => array( array( 500, '' ), array( 500, '' ) ) );
		$got            = $this->asked_for();
		$this->assertSame( array( 'made', 2 ), array( $got['state'], $this->crm->asked( 'newNote' ) ) );
		$this->assertSame( array( 'state' => 'none', 'lead_id' => '' ), $this->asked_for( array( 'contact' => '' ) ) );
	}

	/* ── its note ────────────────────────────────────────────────────── */

	public function test_the_note_keeps_the_measurement_blocks_contract(): void {
		$this->asked_for();
		$note  = $this->crm->notes( $this->leads()[0] )[0];
		$lines = explode( "\n", $note );
		$this->assertSame( '=== ZDZ Measurements - FULL MEASUREMENTS ===', $lines[0] );
		$this->assertContains( 'Estimate #: DESK-E-0105-ABCD', $lines );
		$this->assertContains( 'Address: 1 First Street, Springfield, ST 00001', $lines );
		$this->assertCount( 1, preg_grep( '/^Note written: \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $lines ) );
		$this->assertContains( '* Location - Springfield', $lines, 'what is about the job is not a row' );
		$this->assertContains( "1. Widget - Blue (wide), 12x24 at \u{00D7} 2", $lines, 'no bracket, no price and no line break of its own in a row' );
		$this->assertContains( "2. Lamp \u{00D7} 1.5", $lines );
		$this->assertContains( '   Price: $111.00 each', $lines );
		$this->assertSame( 2, substr_count( $note, "\u{00D7}" ), 'the count sign stands on the rows only' );
	}

	public function test_a_gate_code_never_leaves_in_a_note(): void {
		if ( ! ZEST_Sealed::on() ) {
			$this->assertSame( 'x', ZEST_Sealed::cut( 'x' ) );
			$this->markTestSkipped( 'Sealed codes are not part of this run.' );
		}
		$this->asked_for( array( 'items' => array( array( 'description' => 'Widget', 'sub_description' => 'gate code 4417', 'quantity' => 1, 'unit_price' => 5 ) ) ) );
		$note = $this->crm->notes( $this->leads()[0] )[0];
		$this->assertStringNotContainsString( '4417', $note, 'with a count behind it the code would read as a size' );
		$this->assertStringContainsString( "\u{00D7} 1", $note );
	}

	public function test_nothing_is_written_without_a_lead_or_without_words(): void {
		$this->wants( true, array( 'number_field' => 'Estimate Number' ) );
		foreach ( array( array( '', 'x' ), array( '0', 'x' ), array( '7', " \n" ) ) as $a ) {
			$this->assertFalse( ZEST_Crm_Lead::note( ...$a ) );
		}
		$this->assertFalse( ZEST_Crm_Lead::number( '', '1042' ) );
		$this->assertFalse( ZEST_Crm_Lead::number( '7', ' ' ), 'an empty number never wipes the field' );
		$this->assertSame( array(), $this->crm->calls );
	}

	/* ── is there one already ────────────────────────────────────────── */

	private function a_lead( array $over = array(), array $notes = array() ): string {
		return (string) $this->crm->lead( $over + array( 'contacts' => array( array( 'id' => 41 ) ), 'notes' => array_map( static function ( $n ) {
			return array( 'body' => $n );
		}, $notes ) ) )['id'];
	}

	public function test_a_lead_is_found_by_its_field_its_line_or_the_desks_own_words(): void {
		$this->wants( true, array( 'number_field' => 'Estimate Number' ) );
		$none = array( 'state' => 'none', 'lead_id' => '' );
		$this->a_lead( array(), array( "Estimate #: 10421\nand more", 'Estimate #: 1042-2', '(Lead made by the Document desk when DESK-E-0105-ABCE was first emailed.)' ) );
		$this->assertSame( $none, ZEST_Crm_Lead::find( '41', '1042' ), 'a number ends where it ends' );
		$by_line = $this->a_lead( array(), array( "=== a note ===\nEstimate #: 1042\nmore" ) );
		$this->assertSame( array( 'state' => 'found', 'lead_id' => $by_line ), ZEST_Crm_Lead::find( '41', '1042' ) );
		$by_words = $this->a_lead( array(), array( '(Lead made by the Document desk for DESK-E-0105-ABCD, now estimate #1043.)' ) );
		$this->assertSame( $by_words, ZEST_Crm_Lead::find( '41', 'DESK-E-0105-ABCD' )['lead_id'] );
		$this->assertSame( $by_words, ZEST_Crm_Lead::find( '41', '1043' )['lead_id'] );
		$by_field = $this->a_lead( array( 'customFields' => array( 'Estimate Number' => '1044' ) ) );
		$this->assertSame( $by_field, ZEST_Crm_Lead::find( '41', '1044' )['lead_id'] );
		$this->assertSame( $none, ZEST_Crm_Lead::find( '42', '1044' ), 'only that contact\'s leads' );
	}

	public function test_a_lead_without_any_number_is_told_by_its_time_only_when_it_is_the_only_one(): void {
		$t = $this->time;
		$this->a_lead( array( 'createdTime' => gmdate( 'c', $t - 5000 ) ) );
		$this->a_lead( array( 'createdTime' => gmdate( 'c', $t ) ), array( 'Estimate #: 1001' ) );
		$this->assertSame( 'none', ZEST_Crm_Lead::find( '41', '1042', $t )['state'], 'an old one, and one of another estimate' );
		$one = $this->a_lead( array( 'createdTime' => gmdate( 'c', $t + 20 ) ) );
		$this->assertSame( $one, ZEST_Crm_Lead::find( '41', '1042', $t )['lead_id'] );
		$this->assertSame( 'none', ZEST_Crm_Lead::find( '41', '1042' )['state'], 'not by time when nobody knows when it was asked for' );
		$this->a_lead( array( 'createdTime' => gmdate( 'c', $t + 40 ) ) );
		$this->assertSame( 'error', ZEST_Crm_Lead::find( '41', '1042', $t )['state'], 'two: nobody can tell which' );
	}

	public function test_a_look_up_that_could_not_read_everything_cannot_say_none(): void {
		$this->a_lead();
		$this->crm->say = array( 'getLead' => array( array( 500, '' ) ) );
		$this->assertSame( 'error', ZEST_Crm_Lead::find( '41', '1042' )['state'] );
		$this->crm->say = array( 'findLeads' => array( array( 200, 'No permission' ) ) );
		$this->assertSame( 'error', ZEST_Crm_Lead::find( '41', '1042' )['state'] );
		$this->assertSame( 'error', ZEST_Crm_Lead::find( '', '1042' )['state'], 'no contact: nothing to look at' );
		$this->assertSame( 'none', ZEST_Crm_Lead::find( '41', '1042' )['state'] );
	}

	public function test_what_is_still_open_for_a_customer(): void {
		$call = array( 'givenName' => 'Morgan', 'familyName' => 'Example' );
		$this->crm->contacts = array(
			41 => array( 'id' => 41, 'name' => $call, 'email' => array( array( 'address' => 'morgan@example.com' ) ) ),
			42 => array( 'id' => 42, 'name' => $call ),
			43 => array( 'id' => 43, 'name' => array( 'givenName' => 'Morgan', 'familyName' => 'Example-Long' ) ),
		);
		$t    = $this->time;
		$old  = $this->a_lead( array( 'description' => 'Lamp', 'createdTime' => gmdate( 'c', $t - 5000 ), 'status' => 0 ) );
		$new  = $this->a_lead( array( 'contacts' => array( array( 'id' => 42 ) ), 'description' => 'Two widgets', 'createdTime' => gmdate( 'c', $t ) ) );
		$this->a_lead( array( 'description' => 'Won', 'status' => 10 ) );
		$this->a_lead( array( 'contacts' => array( array( 'id' => 43 ) ), 'description' => 'Somebody else\'s' ) );
		$this->assertSame( array(
			(int) $new => array( 'words' => 'Two widgets', 'made' => $t, 'how' => 'name' ),
			(int) $old => array( 'words' => 'Lamp', 'made' => $t - 5000, 'how' => 'email' ),
		), ZEST_Crm_Lead::open_for( 'morgan@example.com', 'Morgan Example' ), 'the newest first; a closed one and another customer\'s are not among them' );
		$this->assertSame( array(), ZEST_Crm_Lead::open_for( '', 'Blake Example' ) );
		$this->crm->dead = array( 'findLeads' );
		$this->assertNull( ZEST_Crm_Lead::open_for( 'morgan@example.com', '' ), 'no answer is not "none"' );
		$this->crm->dead = array( 'searchContacts' );
		$this->assertNull( ZEST_Crm_Lead::open_for( '', 'Morgan Example' ) );
	}

	/* ── the number and the row ──────────────────────────────────────── */

	public function test_the_number_field_is_set_on_the_leads_own_revision(): void {
		$lead = $this->a_lead( array( 'rev' => '7' ) );
		$this->assertTrue( ZEST_Crm_Lead::number( $lead, '1042' ), 'no field named: nothing to set' );
		$this->assertSame( array(), $this->crm->calls );
		$this->wants( true, array( 'number_field' => 'Estimate Number' ) );
		$this->assertTrue( ZEST_Crm_Lead::number( $lead, '1042' ) );
		$this->assertSame( array( 'leadId' => (int) $lead, 'rev' => '7', 'lead' => array( 'customFields' => array( 'Estimate Number' => '1042' ) ) ), $this->crm->sent( 'editLead' ) );
		$this->crm->dead = array( 'getLead' );
		$this->assertFalse( ZEST_Crm_Lead::number( $lead, '1043' ) );
		$this->assertSame( 1, $this->crm->asked( 'editLead' ) );
	}

	public function test_a_row_takes_a_lead_only_while_it_has_none(): void {
		$rid = $this->estimate();
		$this->assertSame( 'set', ZEST_Crm_Lead::row( $rid, '77', '41' ) );
		$this->assertSame( 'had_same', ZEST_Crm_Lead::row( $rid, '77', '41' ) );
		$this->assertSame( 'had_other', ZEST_Crm_Lead::row( $rid, '78', '42' ) );
		$row = $this->db->one( 'wp_zest_estimates', 'id', $rid );
		$this->assertSame( array( '77', '41' ), array( $row['crm_lead_id'], $row['crm_contact_id'] ) );
		$this->assertSame( 'error', ZEST_Crm_Lead::row( $rid + 1, '78', '42' ), 'no such row' );
		$this->assertSame( 'error', ZEST_Crm_Lead::row( $rid, '0', '' ) );
		$this->db->fail = array( '/UPDATE wp_zest_estimates/' );
		$this->assertSame( 'error', ZEST_Crm_Lead::row( $this->estimate(), '78', '' ) );
	}
}
