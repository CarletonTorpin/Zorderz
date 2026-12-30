<?php
/**
 * The CRM lead of an estimate made in Estimates: off until an administrator switches it on, then one, never two, made in the
 * background from the estimate's own row.
 *
 *   - the save writes a marker and nothing else; the worker that makes the desk's leads makes this one, by the same steps;
 *   - what the lead holds is what the customer sees (the billing system's total, else the paper's) and whom the estimate names;
 *   - a customer without an email address is known by the name with the phone number or the street, else made new;
 *   - an estimate made from one whose lead is still on its way waits for that lead and shares it;
 *   - whoever has something to say on a lead that is still to come is told to wait, never that there is none;
 *   - nothing for a test estimate, a void one, one that is gone, or one of nobody that could be found again.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-lead-stubs.php';

if ( ! class_exists( 'ZDZ_Test_EstLead_Tests' ) ) {
	/** Estimates' Privacy View part on a site that has test estimates. */
	final class ZDZ_Test_EstLead_Tests {
		public static $on  = false;
		public static $ids = array();
		public static function on(): bool {
			return self::$on;
		}
		public static function has_col(): bool {
			return true;
		}
		public static function test_client_ids(): array {
			return self::$ids;
		}
	}
}

final class EstimateLeadTest extends ZDZ_Test_DeskOld_LeadCase {

	protected function setUp(): void {
		parent::setUp();
		$this->wants( false, array( 'estimates' => 1 ) );
		ZDZ_Test_EstLead_Tests::$on  = false;
		ZDZ_Test_EstLead_Tests::$ids = array();
	}

	/** An estimate as Estimates' own create leaves it: its row, then the question for a lead. The row's id. */
	private function made( array $row = array() ): int {
		$row += array( 'status' => 'created', 'sent_at' => null );
		$id   = $this->estimate( $row );
		$got  = $this->db->one( 'wp_zest_estimates', 'id', $id );
		ZEST_Estimate_Lead::queue( $id, $got['billing_doc_num'], $got['billing_doc_id'] );
		return $id;
	}

	private function marker( int $row ): ?array {
		return $this->mark( ZEST_Desk_Lead::ROW . $row );
	}

	private function row( int $id ): array {
		return (array) $this->db->one( 'wp_zest_estimates', 'id', $id );
	}

	/** The billing system says this of estimate 501 (null: it does not answer). */
	private function billing_says( ?array $doc ): void {
		ZEST_Billing_Doc::$account   = 'acc1';
		ZEST_Billing_Doc::$transport = static function () use ( $doc ) {
			return null === $doc ? null : array( 'response' => array( 'result' => array( 'estimate' => $doc + array( 'id' => '501' ) ) ) );
		};
	}

	/* ── when nothing is made ────────────────────────────────────────── */

	public function test_nothing_happens_until_an_administrator_switches_it_on(): void {
		foreach ( array( 'neither' => false, 'the desk\'s switch alone' => true ) as $what => $desk ) {
			$this->wants( $desk );
			$id = $this->made();
			$this->assertNull( $this->marker( $id ), $what );
			$this->assertSame( 0, $this->work( 30 )['items'], $what );
		}
		$this->assertSame( array( array(), array() ), array( $this->crm->calls, array_filter( $this->cron->events ) ), 'nothing is sent and nothing waits' );
		$this->assertSame( 0, ZEST_Nutshell::estimate_lead_id( $this->row( $id ) ), 'and nobody waits for a lead that is not to come' );
		ZEST_Nutshell::$test_client = new stdClass();
		$this->assertSame( 0, ZEST_Nutshell::estimate_lead_id( array( 'crm_lead_id' => '77' ) + $this->row( $id ) ), 'nor for one no CRM can show' );
	}

	public function test_an_estimate_made_before_the_switch_gets_none_afterwards(): void {
		$this->wants( false );
		$id = $this->made();
		$this->wants( true, array( 'estimates' => 1 ) );
		$this->work( 30, 86400 );
		$this->assertSame( '', (string) $this->row( $id )['crm_lead_id'] );
		$this->assertSame( array(), $this->crm->calls );
	}

	public function test_a_filter_or_a_missing_crm_or_privacy_view_stops_it(): void {
		$GLOBALS['zdz_test_filters']['zest_estimate_leads'] = static function () {
			return false;
		};
		$this->assertNull( $this->marker( $this->made() ) );
		$this->assertSame( 'off', $this->work()['why'] );
		unset( $GLOBALS['zdz_test_filters']['zest_estimate_leads'] );
		ZEST_Nutshell::$test_client = new stdClass();
		$this->assertNull( $this->marker( $this->made() ) );
		ZEST_Nutshell::$test_client  = $this->crm;
		ZEST_Estimate_Lead::$privacy = 'ZDZ_Test_EstLead_Tests';
		ZDZ_Test_EstLead_Tests::$on  = true;
		$this->assertNull( $this->marker( $this->made() ), 'an account in Privacy View' );
		ZDZ_Test_EstLead_Tests::$on = false;
		$this->db->add_column( 'wp_zest_estimates', 'pv_test INTEGER DEFAULT 0' );
		$this->assertNotNull( $this->marker( $this->made() ), 'and with none of these it is queued' );
	}

	public function test_a_database_that_does_not_answer_never_reaches_the_save(): void {
		$id              = $this->estimate();
		$this->db->fail  = array( '/^SELECT crm_lead_id FROM/' );
		ZEST_Estimate_Lead::queue( $id, '1001', '501' );
		$this->db->fail  = array( '/INSERT IGNORE INTO wp_options/' );
		ZEST_Estimate_Lead::queue( $id, '1001', '501' );
		$this->db->fail  = array();
		$GLOBALS['wpdb'] = new class() {
			public $options = 'wp_options';
			public $prefix  = 'wp_';
			public function __call( $name, $args ) {
				throw new RuntimeException( 'gone away' );
			}
		};
		ZEST_Estimate_Lead::queue( $id, '1001', '501' );
		$GLOBALS['wpdb'] = $this->db;
		$this->assertNull( $this->marker( $id ) );
		$this->assertSame( array(), $this->cron->events );
	}

	public function test_a_test_estimate_never_gets_one(): void {
		ZEST_Estimate_Lead::$privacy = 'ZDZ_Test_EstLead_Tests';
		$this->db->add_column( 'wp_zest_estimates', 'pv_test INTEGER DEFAULT 0' );
		$marked = $this->made( array( 'pv_test' => 9 ) );
		ZDZ_Test_EstLead_Tests::$ids = array( 990 );
		$client = $this->made( array( 'billing_cust_id' => '990' ) );
		$real   = $this->made();
		$this->work( 30, 60 );
		$this->assertSame( array( 'void/test', 'void/test' ), array( $this->marker( $marked )['s'] . '/' . $this->marker( $marked )['why'], $this->marker( $client )['s'] . '/' . $this->marker( $client )['why'] ) );
		$this->assertCount( 1, $this->crm->leads );
		$this->assertSame( 'made', $this->marker( $real )['s'] );
	}

	public function test_a_table_that_cannot_tell_a_test_waits(): void {
		$this->without_test_mark();
		ZEST_Estimate_Lead::$privacy = 'ZDZ_Test_EstLead_Tests';   // it says the mark is there, and the row has none
		$id                          = $this->made();
		$this->assertSame( 1, $this->work( 30 )['error'] );
		$this->assertSame( array( 'none', 0, 'store_down' ), array( $this->marker( $id )['s'], $this->marker( $id )['ct'], $this->marker( $id )['why'] ) );
		$this->assertSame( array(), $this->crm->calls );
	}

	public function test_an_estimate_that_cannot_be_read_just_now_is_not_a_missing_one(): void {
		$id             = $this->made();
		$this->db->fail = array( '/^SELECT \* FROM wp_zest_estimates WHERE id/' );
		$this->assertSame( 1, $this->work( 30 )['error'] );
		$this->db->fail = array();
		$this->assertSame( array( 'none', 0, 'store_down' ), array( $this->marker( $id )['s'], $this->marker( $id )['ct'], $this->marker( $id )['why'] ) );
		$this->assertSame( 1, $this->work( 900 )['made'] );
	}

	public function test_who_gets_none(): void {
		$cases = array(
			'void'   => array( 'status' => 'void' ),
			'nobody' => array( 'customer_email' => '', 'customer_phone' => '55', 'customer_street' => '' ),
		);
		foreach ( $cases as $why => $row ) {
			$id = $this->made( $row );
			$this->assertSame( 1, $this->work( 60 )['none'], $why );
			$this->assertSame( array( 'void', $why ), array( $this->marker( $id )['s'], $this->marker( $id )['why'] ) );
			$this->assertSame( 0, ZEST_Nutshell::estimate_lead_id( $this->row( $id ) ), $why );
		}
		$gone = $this->made();
		$this->db->delete( 'wp_zest_estimates', array( 'id' => $gone ) );
		$this->work( 60 );
		$this->assertSame( 'gone', $this->marker( $gone )['why'] );
		$other = $this->made();
		$this->db->update( 'wp_zest_estimates', array( 'billing_doc_num' => '1009' ), array( 'id' => $other ) );
		$this->work( 60 );
		$this->assertSame( 'gone', $this->marker( $other )['why'], 'another estimate stands under that id now' );
		$this->billing_says( array( 'vis_state' => 1 ) );
		$deleted = $this->made();
		$this->work( 60 );
		$this->assertSame( 'void', $this->marker( $deleted )['why'], 'deleted in the billing system meanwhile' );
		$this->assertSame( array( array(), array() ), array( $this->crm->calls, $this->told ), 'the CRM was never asked, and nobody is told: nothing went wrong' );
	}

	/* ── the lead ────────────────────────────────────────────────────── */

	public function test_the_save_writes_a_marker_and_the_worker_makes_the_lead(): void {
		$this->wants( false, array( 'estimates' => 1, 'number_field' => 'Estimate Number' ) );
		$id = $this->made();
		$this->assertSame( array(), $this->crm->calls, 'nobody waited for the CRM' );
		$this->assertSame( array( $this->time + 30 ), $this->cron->events['zest_desk_lead_tick'] );
		$this->assertSame( -1, ZEST_Nutshell::estimate_lead_id( $this->row( $id ) ), 'it is on its way: not known, never "none"' );
		$this->assertSame( 1, $this->work( 30 )['made'] );
		$this->assertSame( array( 'searchByEmail', 'newContact', 'newLead', 'newNote' ), array_column( $this->crm->calls, 0 ) );
		$lead = $this->leads()[0];
		$this->assertSame( array( (string) $lead, (string) array_key_first( $this->crm->contacts ) ), array( $this->row( $id )['crm_lead_id'], $this->row( $id )['crm_contact_id'] ) );
		$this->assertSame( $lead, ZEST_Nutshell::estimate_lead_id( $this->row( $id ) ), 'the row learned it at once' );
		$this->assertSame( array( 'made', 'done' ), array( $this->marker( $id )['s'], $this->marker( $id )['cu'] ) );
		$sent = $this->crm->sent( 'newLead' );
		$this->assertSame( array( 'lead' ), array_keys( $sent ), 'in its envelope' );
		$this->assertSame( '2 Widget for Morgan Example in Springfield', $sent['lead']['description'] );
		$this->assertSame( array( array( 'amount' => 222.0, 'currency' => 'USD' ), array( 'Estimate Number' => '1001' ) ), array( $sent['lead']['value'], $sent['lead']['customFields'] ) );
		$notes = $this->crm->notes( $lead );
		$this->assertCount( 1, $notes, 'its number was right from the start: nothing more to say' );
		$l = explode( "\n", $notes[0] );
		$this->assertSame( '=== ZDZ Measurements - FULL MEASUREMENTS ===', $l[0] );
		$this->assertSame( '(Lead made by Estimates when estimate #1001 was made.)', $l[1] );
		$this->assertContains( 'Estimate #: 1001', $l );
		$this->assertContains( 'Salesperson: ' . get_userdata( self::ALEX )->display_name, $l );
		$this->assertContains( 'Estimate total: $222.00', $l );
		$this->assertContains( "1. Widget - Blue, 12x24 \u{00D7} 2", $l );
		$this->assertSame( 0, $this->work( 60 )['items'], 'and that is all' );
	}

	public function test_what_was_measured_a_lines_note_and_the_words_for_the_team_stand_apart(): void {
		$id = $this->made( array( 'items_json' => (string) json_encode( array(
			array( 'description' => 'Widget', 'unit_price' => 111, 'quantity' => 1, 'measurements' => "Kitchen 24 x 36\nBath [12 x 24]", 'notes' => 'Paint first, gate code 4821', 'side' => array( 'text' => 'Socket: left' ) ),
			array( 'description' => 'Gadget $450', 'unit_price' => 0, 'quantity' => 3, 'dimensions' => '10.5 x 20' ),
		) ) ) );
		$this->work( 30 );
		$note = $this->crm->notes( $this->leads()[0] )[0];
		$this->assertStringContainsString( "1. Widget [Kitchen 24 x 36 Bath (12 x 24)] \u{00D7} 1\n   Price: $111.00 each\n   Note: Paint first", $note );
		$this->assertStringEndsWith( "\n   Team: Socket: left\n2. Gadget [10.5 x 20] \u{00D7} 3", $note, 'nothing under a line that has nothing more to say' );
		$this->assertStringNotContainsString( '4821', $note, 'an access code never leaves' );
		$this->assertSame( 'made', $this->marker( $id )['s'] );
	}

	public function test_the_total_is_the_one_the_customer_sees(): void {
		$value = function ( array $row = array() ): ?array {
			$this->made( $row );
			$this->work( 60 );
			$got = end( $this->crm->leads );
			$this->work( 60 );
			return $got['value'] ?? null;
		};
		$this->billing_says( array( 'amount' => array( 'amount' => '240.09', 'code' => 'USD' ), 'vis_state' => 0 ) );
		$this->assertSame( array( 'amount' => 240.09, 'currency' => 'USD' ), $value(), 'the billing system\'s own, tax and all' );
		$this->billing_says( array( 'amount' => array( 'amount' => '240.09', 'code' => 'EUR' ) ) );
		$this->assertNull( $value(), 'in another currency it is no amount of this business\'s' );
		foreach ( array( null, array(), array( 'amount' => array( 'code' => 'USD' ) ) ) as $says ) {
			$this->billing_says( $says );
			$this->assertSame( 222.0, $value()['amount'], 'it did not answer, or not with a total: the paper\'s' );
		}
		$this->assertSame( 219.8, $value( array( 'billing_doc_id' => '', 'billing_doc_num' => 'EST-0004', 'discount_type' => 'percent', 'discount_value' => '10', 'tax_amount' => '20' ) )['amount'], 'only here: with its discount and its tax' );
		$this->assertNull( $value( array( 'items_json' => '[]', 'billing_doc_id' => '' ) ), 'an operator\'s stub has no price yet' );
	}

	public function test_the_lines_are_those_the_customer_has(): void {
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'rounding' => array( 'price' => array( 'increment' => 10, 'mode' => 'ceil' ) ) );
		ZDZ_Doc_Conventions::flush();
		$this->made();
		$this->work( 30 );
		$there = end( $this->crm->leads );
		$this->assertSame( 240.0, $there['value']['amount'] );
		$this->assertStringContainsString( '   Price: $120.00 each', $there['notes'][0]['body'], 'as it went to the billing system, in the house\'s own way' );
		$this->made( array( 'billing_doc_id' => '', 'billing_doc_num' => 'EST-0002' ) );
		$this->work( 60 );
		$here = end( $this->crm->leads );
		$this->assertSame( 222.0, $here['value']['amount'] );
		$this->assertStringContainsString( '   Price: $111.00 each', $here['notes'][0]['body'], 'as this site\'s own paper prints it' );
	}

	public function test_the_salesperson_is_whom_the_estimate_names_never_the_one_who_typed_it(): void {
		$named = function ( array $row ): string {
			$this->made( $row );
			$this->work( 60 );
			$note = end( $this->crm->leads )['notes'][0]['body'];
			$this->work( 60 );
			return preg_match( '/^Salesperson: (.*)$/m', $note, $m ) ? $m[1] : '';
		};
		$plain = array( 'items_json' => (string) json_encode( array( array( 'description' => 'Widget', 'unit_price' => 111, 'quantity' => 1 ) ) ), 'notes' => '' );
		$name  = static function ( int $uid ): string {
			return get_userdata( $uid )->display_name;
		};
		$this->assertSame( $name( self::JORDAN ), $named( array( 'salesperson' => 'JJ', 'created_by' => self::SAM ) + $plain ) );
		$this->assertSame( 'QQ', $named( array( 'salesperson' => 'QQ', 'created_by' => self::SAM ) + $plain ), 'a code two people share names neither' );
		$this->assertSame( $name( self::ALEX ), $named( array( 'salesperson' => '', 'created_by' => self::ALEX ) + $plain ) );
		$this->assertSame( '', $named( array( 'salesperson' => '', 'created_by' => self::SAM ) + $plain ), 'an operator only typed it in' );
		$this->assertSame( '', $named( array( 'salesperson' => '', 'created_by' => self::RILEY ) + $plain ), 'the shared device sells nothing' );
	}

	/* ── the contact ─────────────────────────────────────────────────── */

	public function test_a_customer_without_an_e_mail_is_known_by_name_and_phone_or_street(): void {
		$name                = array( 'givenName' => 'Morgan', 'familyName' => 'Example' );
		$this->crm->contacts = array(
			40 => array( 'id' => 40, 'name' => array( 'givenName' => 'Morgan', 'familyName' => 'Example-Sample' ), 'phone' => array( array( 'number' => '5555550101' ) ), 'address' => array( array( 'address_1' => '1 First Street' ) ) ),
			41 => array( 'id' => 41, 'name' => $name, 'phone' => array( '--primary' => array( 'number' => '5555550199' ) ), 'address' => array( '--primary' => array( 'address_1' => '9 Other Road' ) ) ),
			42 => array( 'id' => 42, 'name' => $name, 'phone' => array( '--primary' => array( 'number' => '+1 (555) 555-0101' ) ), 'address' => array() ),
			43 => array( 'id' => 43, 'name' => $name, 'phone' => array(), 'address' => array( '--primary' => array( 'address_1' => '1  first street' ) ) ),
		);
		$on = function ( array $row ): int {
			$this->made( array( 'customer_email' => '' ) + $row );
			$this->work( 60, 60 );
			return (int) end( $this->crm->leads )['contacts'][0]['id'];
		};
		$this->assertSame( 42, $on( array() ), 'the same number, however it is written' );
		$this->assertSame( 43, $on( array( 'customer_phone' => '' ) ), 'without a number, the same street' );
		$this->assertSame( 0, $this->crm->asked( 'newContact' ) );
		$new = $on( array( 'customer_phone' => '555-555-0177' ) );
		$this->assertGreaterThan( 500, $new, 'another number is another person' );
		$this->assertSame( array( 'number' => '5555550177' ), $this->crm->contacts[ $new ]['phone'][0] );
		$this->assertSame( $new, $on( array( 'customer_phone' => '(555) 555-0177' ) ), 'and is found the next time' );
		$this->assertSame( 0, $this->crm->asked( 'searchByEmail' ) );
	}

	public function test_a_crm_that_does_not_say_whether_it_knows_them_gets_no_contact(): void {
		$this->crm->contacts = array( 41 => array( 'id' => 41, 'name' => array( 'givenName' => 'Morgan', 'familyName' => 'Example' ) ) );
		foreach ( array( 'searchContacts', 'getContact' ) as $silent ) {
			$this->crm->dead = array( $silent );
			$id              = $this->made( array( 'customer_email' => '' ) );
			$this->assertSame( 1, $this->work( 60 )['none'], $silent );
			$this->assertSame( array( 'no_contact', 1 ), array( $this->marker( $id )['why'], $this->marker( $id )['ct'] ), $silent );
		}
		$this->assertSame( array( 0, 0 ), array( $this->crm->asked( 'newContact' ), $this->crm->asked( 'newLead' ) ), 'one made now could be the customer\'s second' );
		$this->crm->dead = array();
		$this->work( 900 );
		$this->assertCount( 2, $this->crm->leads );
	}

	/* ── one, never two ──────────────────────────────────────────────── */

	public function test_saved_twice_at_once_or_asked_again_later_it_is_one(): void {
		$id = $this->made();
		ZEST_Estimate_Lead::queue( $id, '1001', '501' );   // the same row handed in again, by another request
		$this->work( 30, 60 );
		ZEST_Estimate_Lead::queue( $id, '1001', '501' );
		$this->work( 60, 86400 );
		$this->assertSame( array( 1, 1 ), array( $this->crm->asked( 'newLead' ), count( $this->crm->leads ) ) );
		$a = $this->made( array( 'billing_doc_num' => '1002', 'billing_doc_id' => '502' ) );   // two estimates of one new customer
		$b = $this->made( array( 'billing_doc_num' => '1003', 'billing_doc_id' => '503' ) );
		$this->work( 60, 60 );
		$this->assertCount( 3, $this->crm->leads );
		$this->assertSame( 1, count( $this->crm->contacts ), 'each has its lead, on the one contact' );
		$this->assertNotSame( $this->row( $a )['crm_lead_id'], $this->row( $b )['crm_lead_id'] );
	}

	public function test_a_database_without_named_locks_makes_leads_all_the_same(): void {
		$this->db->fail = array( '/GET_LOCK/' );
		$id             = $this->made();
		$this->assertSame( 1, $this->work( 30 )['made'] );
		$this->assertSame( (string) $this->leads()[0], $this->row( $id )['crm_lead_id'] );
		$this->assertSame( array(), preg_grep( '/RELEASE_LOCK/', $this->db->log ), 'and gives back none' );
	}

	public function test_a_row_that_has_a_lead_is_left_alone(): void {
		$id = $this->made( array( 'crm_lead_id' => '77' ) );
		$this->assertNull( $this->marker( $id ) );
		$late = $this->made();
		$this->db->update( 'wp_zest_estimates', array( 'crm_lead_id' => '78' ), array( 'id' => $late ) );   // named by hand before the worker came
		$this->assertSame( 1, $this->work( 30 )['none'] );
		$this->assertSame( array( array(), '78', 'done' ), array( $this->crm->calls, $this->row( $late )['crm_lead_id'], $this->marker( $late )['cu'] ) );
	}

	public function test_an_answer_that_was_lost_is_looked_for(): void {
		$this->crm->lose = array( 'newLead' );
		$id              = $this->made( array( 'billing_doc_id' => '', 'billing_doc_num' => 'EST-0007' ) );
		$this->assertSame( 1, $this->work( 30 )['unclear'] );
		$this->assertSame( -1, ZEST_Nutshell::estimate_lead_id( $this->row( $id ) ) );
		$this->assertSame( 0, $this->work( 600 )['items'] );
		$this->assertSame( 1, $this->work( 300 )['found'], 'by the time it was made: it never got its note' );
		$this->work( 60 );
		$this->assertSame( array( 1, (string) $this->leads()[0] ), array( $this->crm->asked( 'newLead' ), $this->row( $id )['crm_lead_id'] ) );
	}

	public function test_a_lead_is_asked_for_again_only_after_two_looks_that_find_nothing(): void {
		$this->crm->say = array( 'newLead' => array( array( 503, '' ) ) );
		$id             = $this->made();
		$this->work( 30, 900, 900 );
		$this->assertSame( array( 1, 2, 'none' ), array( $this->crm->asked( 'newLead' ), $this->crm->asked( 'findLeads' ), $this->marker( $id )['s'] ) );
		$this->assertSame( 1, $this->work( 60 )['made'] );
		$this->assertCount( 1, $this->crm->leads );
	}

	public function test_a_row_that_got_another_lead_meanwhile_keeps_it_and_an_administrator_is_told(): void {
		$id            = $this->made();
		$this->crm->on = function ( string $method ) use ( $id ): void {   // while the CRM makes this one
			if ( 'newLead' === $method ) {
				$this->db->update( 'wp_zest_estimates', array( 'crm_lead_id' => '77' ), array( 'id' => $id ) );
			}
		};
		$this->work( 30 );
		$this->assertSame( array( '77', 'done' ), array( $this->row( $id )['crm_lead_id'], $this->marker( $id )['cu'] ) );
		$this->assertSame( array( array( 'lead_two', '1001', 'Estimate #1001 has another lead in the CRM already, so the one just made for it was left as it is. Look at both and close the one that is not needed.' ) ), $this->told );
	}

	/* ── the desk's estimates and these: one lead ────────────────────── */

	public function test_an_estimate_the_desk_makes_from_one_waits_for_its_lead_and_shares_it(): void {
		foreach ( array( array( '501', '1001' ), array( '', 'EST-0002' ) ) as $i => $own ) {
			$this->wants( true, array( 'estimates' => 1 ) );
			$this->crm->leads = array();
			$row              = $this->made( array( 'billing_doc_id' => $own[0], 'billing_doc_num' => $own[1] ) );
			$this->crm->dead  = array( 'searchByEmail' );
			$this->work( 60 );   // the CRM does not answer yet
			$doc = $this->emailed( array( 'from_fb' => $own[1] ) );
			$this->assertSame( array( 'note_due', '', $row ), array( $this->mark( $doc )['s'], $this->mark( $doc )['src']['lead'], $this->mark( $doc )['src']['row'] ), $own[1] );
			$this->assertSame( 1, $this->work( 60 )['busy'] );
			$this->assertSame( array( 0, 'source_waits' ), array( $this->mark( $doc )['tries'], $this->mark( $doc )['why'] ), 'waiting counts no try' );
			$this->crm->dead = array();
			$this->work( 840, 60, 60 );   // that lead is made, its row learns it, and a minute later this one has it
			$this->assertCount( 1, $this->crm->leads, $own[1] );
			$lead = $this->leads()[0];
			$this->assertSame( array( 'noted', (string) $lead ), array( $this->mark( $doc )['s'], $this->mark( $doc )['lead'] ) );
			$this->assertSame( '[Zorderz Document desk] A new estimate, ' . $this->mark( $doc )['num'] . ', was made from estimate #' . $own[1] . ' and emailed to the customer.', $this->crm->notes( $lead )[1] );
			$rid = $this->billed( $doc, (string) ( 901 + $i ), (string) ( 1042 + $i ) );   // and once the billing system has it, its row has that lead too
			$this->work( 60 );
			$this->assertSame( (string) $lead, $this->row( $rid )['crm_lead_id'] );
		}
	}

	public function test_one_the_billing_system_has_before_that_lead_is_there_waits_for_it_as_well(): void {
		$this->wants( true, array( 'estimates' => 1 ) );
		$row = $this->made();
		$doc = $this->desk_estimate( array( 'from_fb' => '1001' ) )[0]['id'];   // never emailed from the desk: sent on at once
		$rid = $this->billed( $doc );
		$this->assertSame( array( 'noted', '' ), array( $this->mark( $doc )['s'], $this->mark( $doc )['lead'] ) );
		$this->assertSame( -1, ZEST_Nutshell::estimate_lead_id( $this->row( $rid ) ) );
		$this->work( 30, 60, 60 );
		$this->assertCount( 1, $this->crm->leads );
		$this->assertSame( array( (string) $this->leads()[0], (string) $this->leads()[0] ), array( $this->row( $row )['crm_lead_id'], $this->row( $rid )['crm_lead_id'] ) );
		$this->assertSame( array( '[Zorderz Document desk] DESK-E-0105-ABCD is now estimate #1042.' ), array_slice( $this->crm->notes( $this->leads()[0] ), 1 ) );
	}

	public function test_when_no_lead_comes_after_all_the_desks_estimate_gets_its_own(): void {
		$this->wants( true, array( 'estimates' => 1 ) );
		$this->crm->dead = array( 'searchByEmail' );
		$row             = $this->made();
		$this->work( 30 );
		$doc = $this->emailed( array( 'from_old' => array( 'kind' => 'estimate', 'id' => '501' ) ) );
		$this->assertSame( 'note_due', $this->mark( $doc )['s'] );
		$this->db->update( 'wp_zest_estimates', array( 'status' => 'void' ), array( 'id' => $row ) );
		$this->crm->dead = array();
		$this->work( 900, 900 );
		$this->assertSame( array( 'void', 'made' ), array( $this->marker( $row )['s'], $this->mark( $doc )['s'] ) );
		$this->assertCount( 1, $this->crm->leads );
		$this->assertStringContainsString( 'was first emailed.', $this->crm->notes( $this->leads()[0] )[0] );
	}

	public function test_a_database_that_does_not_answer_is_no_reason_for_a_lead_of_its_own(): void {
		$this->wants( true, array( 'estimates' => 1 ) );
		$this->made();
		$doc    = $this->emailed( array( 'from_fb' => '1001' ) );
		$unread = array( 'note_due', 'row_unread' );
		$this->db->fail = array( '/^SELECT option_value FROM wp_options WHERE option_name = .zest_desk_lead_e_/' );   // whether that lead is still to come
		$this->work( 30 );
		$this->assertSame( $unread, array( $this->mark( $doc )['s'], $this->mark( $doc )['why'] ) );
		$this->db->fail = array( '/^SELECT crm_lead_id, crm_contact_id/' );   // it is there now, and the row cannot be read
		$this->work( 900 );
		$this->assertCount( 1, $this->crm->leads );
		$this->assertSame( $unread, array( $this->mark( $doc )['s'], $this->mark( $doc )['why'] ) );
		$this->db->fail = array();
		$this->work( 1800 );
		$this->assertSame( array( 'noted', 1 ), array( $this->mark( $doc )['s'], count( $this->crm->leads ) ) );
	}

	public function test_an_older_estimate_sent_again_from_the_desk_asks_for_nothing(): void {
		$this->wants( true, array( 'estimates' => 1 ) );
		$id = $this->made();
		$this->work( 30, 60 );
		$this->assertNull( $this->mark( $this->emailed( array( 'old_fb' => array( 'kind' => 'estimate', 'id' => '501' ) ) ) ) );
		$this->work( 3600 );
		$this->assertCount( 1, $this->crm->leads );
		$this->assertSame( (string) $this->leads()[0], $this->row( $id )['crm_lead_id'] );
	}

	public function test_the_row_of_a_desk_estimate_waits_for_the_desks_lead_too(): void {
		$this->wants( true );   // the desk's alone
		$doc = $this->desk_estimate()[0]['id'];
		$rid = $this->billed( $doc );
		$this->assertSame( -1, ZEST_Nutshell::estimate_lead_id( $this->row( $rid ) ) );
		$this->work( 30, 60 );
		$this->assertSame( $this->leads()[0], ZEST_Nutshell::estimate_lead_id( $this->row( $rid ) ) );
	}

	public function test_a_lead_that_came_since_the_row_was_read_is_not_none(): void {
		$id   = $this->made();
		$read = $this->row( $id );
		$this->work( 30, 60 );
		$this->assertSame( -1, ZEST_Nutshell::estimate_lead_id( $read ), 'read again, it is there' );
		$this->assertSame( $this->leads()[0], ZEST_Nutshell::estimate_lead_id( $this->row( $id ) ) );
		$none = $this->estimate( array( 'billing_doc_num' => '1002', 'billing_doc_id' => '502' ) );
		$this->assertFalse( ZEST_Desk_Lead::on_its_way( $none ) );
		foreach ( array( '/^SELECT option_value/', '/^SELECT crm_lead_id/' ) as $p ) {
			$this->db->fail = array( $p );
			$this->assertTrue( ZEST_Desk_Lead::on_its_way( $none ), 'a database that does not answer rules nothing out' );
		}
	}

	/* ── never stuck, never silent ───────────────────────────────────── */

	public function test_a_crm_that_is_down_for_days_is_waited_for_and_an_administrator_is_told_once(): void {
		$this->crm->dead = array( '*' );
		$id              = $this->made();
		$this->work( 30, 900, 1800, 3600 );
		$this->assertSame( array(), $this->told );
		$this->work( 7200 );
		$this->assertSame( array( array( 'lead_waits', '1001' ) ), array( array_slice( $this->told[0], 0, 2 ) ) );
		$this->assertStringContainsString( 'It is tried again for up to three days.', $this->told[0][2] );
		$this->assertSame( array( 'there' => 0, 'waiting' => 1, 'missing' => array() ), ZEST_Desk_Lead::standing( ZEST_Desk_Lead::ROW ) );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->work( 14400 );
		}
		$this->crm->dead = array();
		$this->assertSame( 1, $this->work( 14400 )['made'], 'forty hours later' );
		$this->assertSame( array( 1, 1 ), array( count( $this->told ), count( $this->crm->leads ) ) );
		$this->assertSame( array( 'there' => 1, 'waiting' => 0, 'missing' => array() ), ZEST_Desk_Lead::standing( ZEST_Desk_Lead::ROW ) );
	}

	public function test_after_its_last_try_it_is_left_and_said(): void {
		$this->crm->dead = array( '*' );
		$id              = $this->made();
		for ( $i = 0; $i < 25; $i++ ) {
			$this->work( 14400 );
		}
		$this->assertSame( array( 20, 'failed', 'failed' ), array( $this->marker( $id )['ct'], $this->marker( $id )['s'], $this->marker( $id )['cu'] ) );
		$this->assertSame( array( 'lead_waits', 'lead_not_made' ), array_column( $this->told, 0 ) );
		$this->assertSame( 'The CRM did not take a lead for estimate #1001 in 20 tries. It has none: make it in the CRM, and check the CRM connection on Zorderz → Credentials.', $this->told[1][2] );
		$this->assertStringContainsString( 'In the last 90 days: 0 in the CRM, 0 waiting. Not made: 1 (1001).', $this->screen() );
		$this->assertSame( 0, ZEST_Nutshell::estimate_lead_id( $this->row( $id ) ), 'whoever waited for it is told there is none' );
	}

	public function test_neither_the_marker_nor_the_log_holds_a_personal_detail(): void {
		$log = tempnam( sys_get_temp_dir(), 'lead' );
		$was = ini_set( 'error_log', $log );
		$this->crm->say = array( 'newContact' => array( array( 200, 'Invalid phone number (555) 555-0101 for morgan@example.com' ) ), 'newLead' => array( array( 500, 'Morgan Example' ) ) );
		$raw = '';
		$id  = $this->made();
		$no  = $this->made( array( 'customer_email' => '' ) );
		foreach ( array( 30, 60, 900, 900, 60, 60 ) as $s ) {
			$this->work( $s );
			$raw .= $this->db->option( ZEST_Desk_Lead::MARK . 'e_' . $id ) . $this->db->option( ZEST_Desk_Lead::MARK . 'e_' . $no );
		}
		ini_set( 'error_log', (string) $was );
		$said = (string) file_get_contents( $log );
		unlink( $log );
		$this->assertStringContainsString( '1001 (row ' . $id . ') is to have a lead: it was made in Estimates.', $said );
		$this->assertStringContainsString( 'was made under its number', $said );
		foreach ( array( 'morgan', 'example', '555', 'first street', 'springfield', '@' ) as $w ) {
			$this->assertStringNotContainsString( $w, zdz_test_but_hashes( strtolower( $raw . $said ) ), $w );
		}
	}

	public function test_both_kinds_share_one_worker_and_each_has_its_own_standing(): void {
		$this->wants( true, array( 'estimates' => 1 ) );
		$this->made();
		$this->emailed();
		$this->assertSame( 2, $this->work( 30 )['made'] );
		$this->assertSame( array( 1, 1 ), array( ZEST_Desk_Lead::standing()['there'], ZEST_Desk_Lead::standing( ZEST_Desk_Lead::ROW )['there'] ) );
		$this->assertCount( 1, $this->crm->contacts, 'one customer, one contact' );
		$this->made( array( 'billing_doc_num' => '1009', 'billing_doc_id' => '509' ) );
		$this->wants( true );   // these switched off again: what waits stays, and nothing of it runs
		$this->assertSame( 0, $this->work( 60 )['items'] );
		$this->wants( false, array( 'estimates' => 1 ) );
		$this->assertSame( 1, $this->work( 60 )['made'], 'on again it goes on' );
	}

	/* ── the settings screen ─────────────────────────────────────────── */

	private function screen(): string {
		ob_start();
		ZEST_Crm_Lead_Settings::rows();
		return html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
	}

	public function test_the_screen_says_that_it_is_off_and_how_the_leads_stand(): void {
		$this->wants( true );
		$off = $this->screen();
		$this->assertStringContainsString( 'name="zest_crm_lead[estimates]" value="1"  />', $off );
		$this->assertStringContainsString( 'Make a lead when an estimate is made in Estimates', $off );
		$this->assertStringContainsString( 'This is off: nothing is sent when an estimate is made here.', $off );
		$this->wants( false, array( 'estimates' => 1 ) );
		$this->made();
		$on = $this->screen();
		$this->assertStringContainsString( 'name="zest_crm_lead[estimates]" value="1"  checked="checked" />', $on );
		$this->assertStringContainsString( 'In the last 90 days: 0 in the CRM, 1 waiting.', $on );
		$this->assertStringNotContainsString( 'This is off', $on );
		$this->assertStringNotContainsString( 'No CRM is connected yet', $on );
		foreach ( array( $off, $on ) as $html ) {
			$this->assertStringNotContainsString( "\u{2014}", $html );
		}
	}
}
