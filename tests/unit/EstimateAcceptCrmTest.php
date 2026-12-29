<?php
/**
 * ZEST_Accept_Crm and ZEST_Crm_Lead::move(): an accepted estimate moves its lead to the stage the business named, once, with a
 * note; never back, never twice, and nothing at all where no stage is named.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-lead-stubs.php';

final class EstimateAcceptCrmTest extends ZDZ_Test_DeskOld_LeadCase {

	/** @var array[] [ row id, try, seconds ] */
	private $events = array();

	protected function setUp(): void {
		parent::setUp();
		$this->events                 = array();
		ZEST_Accept_Crm::$scheduler   = function ( $id, $try, $in ) { $this->events[] = array( $id, $try, $in ); };
		$this->crm->pipelines         = array(
			array( 'id' => 3, 'name' => 'Repairs', 'milestones' => array( array( 'id' => 31, 'name' => 'Call back' ), array( 'id' => 32, 'name' => 'Order' ) ) ),
			array( 'id' => 4, 'name' => 'Sales', 'milestones' => array( array( 'id' => 41, 'name' => 'New estimate' ), array( 'id' => 42, 'name' => 'Order' ), array( 'id' => 43, 'name' => 'Installed' ) ) ),
		);
		$this->wants( true, array( 'number_field' => 'Estimate Number', 'accepted' => 'Order' ) );
	}

	protected function tearDown(): void {
		ZEST_Accept_Crm::$scheduler = null;
		parent::tearDown();
	}

	/** An accepted estimate whose lead stands on $stage: [ row id, lead id ]. */
	private function accepted( int $stage = 41, array $lead = array(), array $row = array() ): array {
		$l  = $this->crm->lead( $lead + array( 'customFields' => array( 'Estimate Number' => '1001' ), 'contacts' => array( array( 'id' => 9 ) ), 'milestone' => array( 'id' => $stage ), 'stagesetId' => 4, 'status' => 0 ) );
		$id = $this->estimate( $row + array( 'crm_lead_id' => (string) $l['id'], 'crm_contact_id' => '9', 'status' => 'accepted', 'accepted_at' => gmdate( 'Y-m-d H:i:s' ), 'accepted_by' => self::ALEX, 'accepted_source' => 'manual', 'crm_sync_status' => 0 ) );
		return array( $id, $l['id'] );
	}

	private function told( int $id, array $detail = array() ): void {
		ZEST_Accept_Crm::on_accepted( $this->db->get_row( "SELECT * FROM wp_zest_estimates WHERE id = {$id}", ARRAY_A ), 'manual', $detail );
	}

	private function state( int $id ): int {
		return (int) $this->db->get_var( "SELECT crm_sync_status FROM wp_zest_estimates WHERE id = {$id}" );
	}

	public function test_the_lead_moves_once_and_a_note_says_so(): void {
		list( $id, $lead ) = $this->accepted();
		$this->told( $id );
		$this->assertSame( array( array( array( $id, 0, ZEST_Accept_Crm::FIRST_S ) ), 2, array() ), array( $this->events, $this->state( $id ), $this->crm->calls ), 'marked only: nobody waits for the CRM' );
		$this->told( $id );
		$this->assertCount( 1, $this->events, 'heard twice: one event' );
		ZEST_Accept_Crm::run( $id );
		$this->assertSame( array( 42, 1 ), array( $this->crm->leads[ $lead ]['milestone']['id'], $this->state( $id ) ), 'the stage of that name in the lead\'s own pipeline' );
		$this->assertSame( array( "The customer accepted estimate #1001.\nThis lead stands on \"Order\" now.\n(It was recorded by AA.)" ), $this->crm->notes( $lead ) );
		ZEST_Accept_Crm::run( $id );
		$this->told( $id );
		$this->assertSame( array( 1, 1 ), array( count( $this->crm->notes( $lead ) ), $this->crm->asked( 'editLead' ) ), 'never again' );
	}

	public function test_a_lead_is_never_moved_back(): void {
		foreach ( array( array( 43, array(), 43 ), array( 41, array( 'status' => 10 ), 41 ) ) as $c ) {
			list( $id, $lead ) = $this->accepted( $c[0], $c[1] );
			$this->told( $id );
			ZEST_Accept_Crm::run( $id );
			$this->assertSame( array( $c[2], 1 ), array( $this->crm->leads[ $lead ]['milestone']['id'], $this->state( $id ) ), 'further on, or closed: it stays' );
			$this->assertStringContainsString( 'further on already', $this->crm->notes( $lead )[0] );
		}
		list( $id, $lead ) = $this->accepted( 42 );
		$this->told( $id );
		ZEST_Accept_Crm::run( $id );
		$this->assertStringContainsString( 'stands on "Order" now', $this->crm->notes( $lead )[0], 'there already' );
		$this->assertSame( 0, $this->crm->asked( 'editLead' ) );
	}

	public function test_an_answer_that_was_lost_is_not_told_twice(): void {
		list( $id, $lead ) = $this->accepted();
		$this->told( $id );
		$this->crm->lose = array( 'newNote' );
		ZEST_Accept_Crm::run( $id );
		$this->assertSame( array( 2, array( $id, 1, 900 ) ), array( $this->state( $id ), end( $this->events ) ), 'again later' );
		ZEST_Accept_Crm::run( $id, 1 );
		$this->assertSame( array( 1, 1 ), array( $this->state( $id ), count( $this->crm->notes( $lead ) ) ), 'the note is there already' );
	}

	public function test_a_crm_that_does_not_answer_is_asked_again_and_then_left(): void {
		list( $id ) = $this->accepted();
		$this->told( $id );
		$this->crm->dead = array( '*' );
		foreach ( array_keys( ZEST_Accept_Crm::TRIES ) as $try ) {
			ZEST_Accept_Crm::run( $id, $try );
		}
		$this->assertSame( array( 7, 2 ), array( count( $this->events ), $this->state( $id ) ) );
		ZEST_Accept_Crm::run( $id, count( ZEST_Accept_Crm::TRIES ) );
		$this->assertSame( array( 7, 3 ), array( count( $this->events ), $this->state( $id ) ), 'given up' );
	}

	public function test_nothing_is_sent_where_nothing_is_wanted(): void {
		list( $id ) = $this->accepted();
		$this->wants( true, array( 'number_field' => 'Estimate Number' ) );
		$this->told( $id );
		$this->assertSame( array( array(), 0, array() ), array( $this->events, $this->state( $id ), $this->crm->calls ), 'no stage named' );
		$this->wants( true, array( 'number_field' => 'Estimate Number', 'accepted' => 'Nowhere' ) );
		$this->told( $id );
		ZEST_Accept_Crm::run( $id );
		$this->assertSame( array( 3, 0, 0 ), array( $this->state( $id ), $this->crm->asked( 'editLead' ), $this->crm->asked( 'newNote' ) ), 'a stage the CRM does not have' );
		$this->wants( true, array( 'number_field' => 'Estimate Number', 'accepted' => 'Order' ) );
		$none = $this->estimate( array( 'status' => 'accepted', 'accepted_at' => gmdate( 'Y-m-d H:i:s' ), 'billing_doc_num' => '1002' ) );
		$this->told( $none );
		ZEST_Accept_Crm::run( $none );
		$this->assertSame( 3, $this->state( $none ), 'an estimate without a lead' );
	}

	public function test_an_acceptance_taken_back_moves_nothing(): void {
		list( $id, $lead ) = $this->accepted();
		$this->told( $id );
		$this->db->query( "UPDATE wp_zest_estimates SET accepted_at = NULL, status = 'sent' WHERE id = {$id}" );
		ZEST_Accept_Crm::run( $id );
		$this->assertSame( array( 41, array() ), array( $this->crm->leads[ $lead ]['milestone']['id'], $this->crm->notes( $lead ) ) );
	}

	public function test_one_estimate_on_two_rows_moves_its_lead_once(): void {
		list( $id ) = $this->accepted( 41, array(), array( 'billing_doc_id' => '777' ) );
		$this->told( $id );
		list( $twin ) = $this->accepted( 41, array(), array( 'billing_doc_id' => '777' ) );
		$this->told( $twin, array( 'duplicate' => true ) );
		$this->assertSame( array( 1, 0 ), array( count( $this->events ), $this->state( $twin ) ) );
	}
}
