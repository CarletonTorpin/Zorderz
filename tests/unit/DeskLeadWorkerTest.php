<?php
/**
 * The CRM lead of an estimate made on the Document desk: one, never two, and never in anybody's way.
 *
 *   - nothing happens until an administrator switches it on, nor on a copy of the site, nor without a CRM;
 *   - the first email writes a marker and sets the worker going; the CRM is asked by the worker only;
 *   - a make nobody answered is looked for before anything is asked again, and only two look-ups that find nothing, a quarter
 *     of an hour apart, let a lead be asked for once more; a look-up that cannot tell makes nothing;
 *   - an estimate made from one that has a lead gets a note there;
 *   - once the billing system has the estimate, its row, the lead's number field and the lead's notes say so, each once;
 *   - every trouble ends: a try is counted, a rest grows, and after five tries an administrator is told.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-lead-stubs.php';

final class DeskLeadWorkerTest extends ZDZ_Test_DeskOld_LeadCase {

	/* ── when nothing is made ────────────────────────────────────────── */

	public function test_nothing_is_queued_until_an_administrator_wants_it(): void {
		$this->wants( false );
		$id = $this->emailed();
		$this->assertNull( $this->mark( $id ) );
		$this->assertSame( array(), $this->cron->events );
		$this->assertSame( 'off', $this->work()['why'] );
		ZEST_Desk_Lead::arm_backstop();
		$this->assertSame( array(), $this->cron->events, 'no event of a feature that is off' );
		$this->billed( $id );
		$this->assertNull( $this->mark( $id ), 'and the hand-on starts none' );
	}

	public function test_a_filter_stops_it_at_once_and_what_waits_goes_on_later(): void {
		$id = $this->emailed();
		$GLOBALS['zdz_test_filters']['zest_desk_leads'] = static function () {
			return false;
		};
		$this->assertSame( 'off', $this->work()['why'] );
		$this->assertNull( $this->mark( $this->emailed() ) );
		unset( $GLOBALS['zdz_test_filters']['zest_desk_leads'] );
		$this->assertSame( 1, $this->work()['made'] );
		$this->assertSame( 'made', $this->mark( $id )['s'] );
	}

	public function test_without_a_crm_nothing_is_queued(): void {
		ZEST_Nutshell::$test_client = new stdClass();   // one that cannot say how a request ended
		$this->assertNull( $this->mark( $this->emailed() ) );
		$this->assertSame( 'no_crm', $this->work()['why'] );
	}

	public function test_who_gets_no_lead(): void {
		$bodies = array(
			'an invoice'                   => array( array( 'kind' => 'invoice' ), array( 'kind' => 'invoice', 'number' => 'DESK-I-0105-ABCD' ) ),
			'an older document sent again' => array( array( 'old_fb' => array( 'id' => '501' ) ), array() ),
			'a linked number'              => array( array(), array( 'number' => 'DESK-E-1405-ABCD' ) ),
			'a void one'                   => array( array(), array( 'status' => 'void' ) ),
			'one on its way'               => array( array(), array( 'fb_state' => 'sending' ) ),
			'one that is checked'          => array( array(), array( 'fb_checked' => 1 ) ),
			'one without an email'        => array( array( 'customer' => array( 'name' => 'Morgan Example' ) ), array() ),
		);
		foreach ( $bodies as $what => $b ) {
			$this->assertNull( $this->mark( $this->emailed( $b[0], $b[1] ) ), $what );
		}
	}

	public function test_a_database_that_does_not_answer_queues_nothing(): void {
		foreach ( array( '/SELECT option_value FROM wp_options/', '/INSERT IGNORE INTO wp_options/' ) as $p ) {
			$this->db->fail = array( $p );
			$id             = $this->emailed();
			$this->db->fail = array();
			$this->assertNull( $this->mark( $id ), $p );
			$this->assertSame( array(), $this->cron->events, $p );
		}
		list( $row, $body ) = $this->desk_estimate();
		$GLOBALS['wpdb']    = new class() {
			public $options = 'wp_options';
			public function __call( $name, $args ) {
				throw new RuntimeException( 'gone away' );
			}
		};
		ZEST_Desk_Lead::queue_first_email( $row, $body, self::ALEX );   // it never reaches the email press
		$GLOBALS['wpdb'] = $this->db;
		$this->assertNull( $this->mark( $row['id'] ) );
	}

	/* ── the lead ────────────────────────────────────────────────────── */

	public function test_the_first_email_writes_a_marker_and_the_worker_makes_the_lead(): void {
		$id = $this->emailed();
		$this->assertSame( 'queued', $this->mark( $id )['s'] );
		$this->assertSame( array(), $this->crm->calls, 'nobody waited for the CRM' );
		$this->assertSame( array( $this->time + 30 ), $this->cron->events['zest_desk_lead_tick'] );
		$out = $this->work( 30 );
		$this->assertSame( 1, $out['made'] );
		$this->assertSame( array( 'searchByEmail', 'newContact', 'newLead', 'newNote' ), array_column( $this->crm->calls, 0 ) );
		$this->assertSame( array( 10 ), array_values( array_unique( array_column( $this->crm->calls, 2 ) ) ), 'no request waits longer than ten seconds' );
		$m    = $this->mark( $id );
		$lead = $this->leads()[0];
		$this->assertSame( array( 'made', (string) $lead, 'DESK-E-0105-ABCD' ), array( $m['s'], $m['lead'], $m['with'] ) );
		$this->assertSame( (string) array_key_first( $this->crm->contacts ), $m['contact'] );
		$note = $this->crm->notes( $lead )[0];
		$this->assertStringContainsString( '(Lead made by the Document desk when DESK-E-0105-ABCD was first emailed. Its number in the billing system comes later.)', $note );
		$this->assertStringContainsString( 'Salesperson: ' . get_userdata( self::ALEX )->display_name . "\n", $note );
		$this->assertStringContainsString( 'Estimate total: $222.00', $note );
	}

	public function test_a_second_email_makes_no_second_lead(): void {
		list( $row, $body ) = $this->desk_estimate();
		ZEST_Desk_Lead::queue_first_email( $row, $body, self::ALEX );
		$this->work( 30 );
		ZEST_Desk_Lead::queue_first_email( $row, $body, self::ALEX );
		$this->work( 3600 );
		$this->assertCount( 1, $this->crm->leads );
	}

	public function test_neither_a_marker_nor_the_log_holds_a_personal_detail(): void {
		$log = tempnam( sys_get_temp_dir(), 'lead' );
		$was = ini_set( 'error_log', $log );
		$raw = '';
		$this->crm->say = array( 'newContact' => array( array( 200, 'Invalid phone number (555) 555-0101 for morgan@example.com' ) ), 'newLead' => array( array( 500, 'Morgan Example' ) ) );
		$id             = $this->emailed();
		foreach ( array( 30, 900, 900, 60 ) as $s ) {
			$this->work( $s );
			$raw .= $this->db->option( ZEST_Desk_Lead::MARK . $id );
		}
		$this->crm->dead = array( 'newNote' );
		$this->billed( $id );
		$this->work( 60, 900, 1800, 3600, 7200 );
		ini_set( 'error_log', (string) $was );
		$said = (string) file_get_contents( $log );
		unlink( $log );
		$this->assertStringContainsString( 'was made under its desk number', $said );
		$this->assertStringContainsString( 'given up after 5 tries', $said );
		foreach ( array( 'morgan', 'example', '555', 'first street', 'springfield', '@' ) as $w ) {
			$this->assertStringNotContainsString( $w, zdz_test_but_hashes( strtolower( $raw . $said ) ), $w );
		}
	}

	public function test_an_answer_that_was_lost_is_looked_for_and_the_lead_is_kept(): void {
		$this->wants( true, array( 'number_field' => 'Estimate Number' ) );
		$this->crm->lose = array( 'newLead' );
		$id              = $this->emailed();
		$this->assertSame( 1, $this->work( 30 )['unclear'] );
		$m = $this->mark( $id );
		$this->assertSame( array( 'unclear', 'DESK-E-0105-ABCD', $this->time + 900, 1 ), array( $m['s'], $m['mk'], $m['next'], $m['tries'] ) );
		$this->assertSame( 0, $this->work( 600 )['items'], 'not before a quarter of an hour' );
		$this->assertSame( 1, $this->work( 300 )['found'] );
		$this->assertSame( 1, $this->crm->asked( 'newLead' ) );
		$this->assertSame( (string) $this->leads()[0], $this->mark( $id )['lead'] );
	}

	public function test_a_lead_is_asked_for_again_only_after_two_looks_that_find_nothing(): void {
		$this->crm->say = array( 'newLead' => array( array( 500, 'Internal error' ) ) );
		$id             = $this->emailed();
		$this->work( 30 );
		$this->assertSame( 1, $this->work( 900 )['none'] );
		$this->assertSame( 'look_none_1', $this->mark( $id )['why'] );
		$this->assertSame( 0, $this->work( 60 )['items'] );
		$this->assertSame( 1, $this->work( 840 )['none'] );
		$this->assertSame( array( 'queued', '' ), array( $this->mark( $id )['s'], $this->mark( $id )['mk'] ) );
		$this->assertSame( 1, $this->crm->asked( 'newLead' ) );
		$this->assertSame( 1, $this->work( 60 )['made'] );
		$this->assertSame( 2, $this->crm->asked( 'newLead' ) );
		$this->assertCount( 1, $this->crm->leads );
		$this->assertSame( 1, $this->mark( $id )['tries'], 'the look-ups gave their tries back' );
		$this->assertSame( array( 1, 1 ), array( $this->crm->asked( 'searchByEmail' ), $this->crm->asked( 'newContact' ) ), 'its contact is kept from the first try' );
	}

	public function test_a_look_that_comes_early_is_not_the_second(): void {
		$this->crm->dead = array( 'newLead' );
		$id              = $this->emailed();
		$this->work( 30, 900 );   // nobody answered, and the first look finds nothing
		$this->crm->dead = array();
		$this->billed( $id );     // its number comes, and with it a run at once
		$this->work( 60, 60 );
		$this->assertSame( array( 2, 1 ), array( $this->crm->asked( 'findLeads' ), $this->crm->asked( 'newLead' ) ), 'a quarter of an hour has not passed' );
		$this->work( 780, 60 );
		$this->assertSame( array( 2, 1 ), array( $this->crm->asked( 'newLead' ), count( $this->crm->leads ) ) );
	}

	public function test_handed_on_after_two_empty_looks_it_is_looked_for_once_more(): void {
		$this->crm->dead = array( 'newLead' );
		$id              = $this->emailed();
		$this->work( 30, 900, 900 );
		$this->assertSame( array( 'queued', '' ), array( $this->mark( $id )['s'], $this->mark( $id )['mk'] ) );
		$this->crm->dead = array();
		$this->crm->lead( array( 'contacts' => array( array( 'id' => (int) $this->mark( $id )['kc'] ) ), 'notes' => array( array( 'body' => "Estimate #: DESK-E-0105-ABCD\n" ) ) ) );   // the first make's lead shows up late
		$this->billed( $id );
		$this->assertSame( 1, $this->work( 60 )['found'] );
		$this->assertSame( array( 1, 1 ), array( $this->crm->asked( 'newLead' ), count( $this->crm->leads ) ) );
	}

	/* ── never two, whoever else is at it ────────────────────────────── */

	/** Another request's change of a marker, straight into the table. */
	private function changed( string $id, array $to ): void {
		$this->db->update( 'wp_options', array( 'option_value' => json_encode( $to + array( 'rv' => 99 ) + $this->mark( $id ) ) ), array( 'option_name' => ZEST_Desk_Lead::MARK . $id ) );
	}

	public function test_a_marker_is_read_again_before_the_crm_is_asked(): void {
		$id               = $this->emailed();
		$this->db->before = array( '/^SELECT option_value FROM wp_options WHERE option_name = .' . ZEST_Desk_Lead::MARK . $id . '/', function () use ( $id ) {
			$this->changed( $id, array( 's' => 'made', 'lead' => '77' ) );   // another request finished it meanwhile
		} );
		$this->assertSame( 0, $this->work( 30 )['items'] );
		$this->assertSame( array(), $this->crm->calls );
	}

	public function test_no_lead_is_asked_for_when_another_request_has_just_begun_one(): void {
		$id               = $this->emailed();
		$this->db->before = array( '/^UPDATE wp_options SET option_value = .*"s":"making"/', function () use ( $id ) {
			$this->changed( $id, array( 's' => 'making', 'tok' => 'theirs', 'at' => $this->time, 'mg' => 'DESK-E-0105-ABCD' ) );
		} );
		$this->work( 30 );
		$this->assertSame( 0, $this->crm->asked( 'newLead' ) );
		$this->assertSame( array( 'making', 'theirs' ), array( $this->mark( $id )['s'], $this->mark( $id )['tok'] ) );
	}

	public function test_an_answer_for_a_marker_that_changed_meanwhile_is_settled_by_a_look(): void {
		$id            = $this->emailed();
		$this->crm->on = function ( string $method ) use ( $id ): void {
			if ( 'newNote' === $method ) {   // the lead is there, and somebody took this make for a dead one
				$this->crm->on = null;
				$this->changed( $id, array( 's' => 'unclear', 'mk' => 'DESK-E-0105-ABCD', 'tok' => '', 'next' => $this->time + 60 ) );
			}
		};
		$this->assertSame( 1, $this->work( 30 )['unclear'] );
		$this->assertSame( 'unclear', $this->mark( $id )['s'], 'as the other request left it' );
		$this->assertSame( 1, $this->work( 60 )['found'] );
		$this->assertCount( 1, $this->crm->leads );
	}

	public function test_a_look_up_that_cannot_tell_makes_nothing_and_ends_after_five_tries(): void {
		$this->crm->lose = array( 'newLead' );
		$id              = $this->emailed();
		$this->work( 30 );
		$this->crm->dead = array( 'findLeads' );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->work( 14400 );
		}
		$this->assertSame( 1, $this->crm->asked( 'newLead' ) );
		$this->assertSame( 'failed', $this->mark( $id )['s'] );
		$this->assertSame( array( array( 'lead_not_made', 'DESK-E-0105-ABCD' ) ), array_map( static function ( $t ) {
			return array_slice( $t, 0, 2 );
		}, $this->told ) );
		$this->assertStringContainsString( 'It is tried again once the estimate is in the billing system.', $this->told[0][2] );
		$this->assertSame( array( 'there' => 0, 'waiting' => 0, 'missing' => array( 'DESK-E-0105-ABCD' ) ), ZEST_Desk_Lead::standing() );
	}

	public function test_a_look_up_is_counted_before_it_asks(): void {
		$this->crm->lose = array( 'newLead' );
		$id              = $this->emailed();
		$this->work( 30 );
		$this->passes( 900 );
		$seen = null;
		$crm  = $this->crm;
		$test = $this;
		ZEST_Nutshell::$test_client = new class( $crm, function () use ( $test, $id, &$seen ) {
			$seen = $test->peek( $id );
		} ) {
			private $crm;
			private $on;
			public function __construct( $crm, $on ) {
				$this->crm = $crm;
				$this->on  = $on;
			}
			public function rpc_outcome( string $method, array $params = array(), int $timeout = 30 ): array {
				if ( 'findLeads' === $method ) {
					call_user_func( $this->on );
				}
				return $this->crm->rpc_outcome( $method, $params, $timeout );
			}
		};
		ZEST_Desk_Lead::run();
		$this->assertSame( array( 2, 1, $this->time + 900 ), array( $seen['tries'], $seen['lg'], $seen['next'] ), 'one the host ends goes to the back of the line' );
		$this->assertSame( 1, $this->mark( $id )['tries'], 'and an answer gives that try back' );
	}

	/** The marker as it is in the middle of a request. */
	public function peek( string $id ): ?array {
		return $this->mark( $id );
	}

	public function test_a_run_the_host_ended_while_asking_is_looked_up_first(): void {
		$id   = $this->emailed();
		$name = ZEST_Desk_Lead::MARK . $id;
		$this->crm->lead( array( 'description' => 'x', 'contacts' => array( array( 'id' => 41 ) ) ) );   // it was made; nobody heard
		$m = array( 's' => 'making', 'mg' => 'DESK-E-0105-ABCD', 'at' => $this->time, 'ms' => $this->time, 'tok' => 'aa', 'kc' => '41' ) + $this->mark( $id );
		$this->db->update( 'wp_options', array( 'option_value' => json_encode( $m ) ), array( 'option_name' => $name ) );
		$this->assertSame( 0, $this->work( 120 )['items'], 'its request may still be running' );
		$this->assertSame( 'making', $this->mark( $id )['s'] );
		$this->assertSame( 1, $this->work( 200 )['found'], 'told by the time it was made' );
		$this->assertSame( 0, $this->crm->asked( 'newLead' ) );
		$this->assertSame( (string) $this->leads()[0], $this->mark( $id )['lead'] );
	}

	public function test_an_address_corrected_before_any_lead_finds_the_contact_again(): void {
		$this->crm->contacts = array( 41 => array( 'id' => 41, 'email' => array( array( 'address' => 'wrong@example.com' ) ) ), 42 => array( 'id' => 42, 'email' => array( array( 'address' => 'morgan@example.com' ) ) ) );
		$id                  = $this->emailed( array( 'customer' => array( 'name' => 'Morgan Example', 'email' => 'wrong@example.com' ) ) );
		$this->crm->say      = array( 'newLead' => array( array( 500, '' ) ) );
		$this->work( 30, 900, 900 );
		$this->assertSame( '41', $this->mark( $id )['kc'] );
		$body = (array) ZEST_Docs_Gate::unseal( $this->store->docs[ $id ]['body'] );
		$body['customer']['email']        = 'morgan@example.com';
		$this->store->docs[ $id ]['body'] = ZEST_Docs_Gate::seal( $body );
		$this->work( 60 );
		$this->assertSame( array( array( 'id' => 42 ) ), array_values( $this->crm->leads )[0]['contacts'] );
	}

	public function test_no_contact_no_lead_and_five_tries(): void {
		$this->crm->dead = array( 'searchByEmail' );
		$id              = $this->emailed();
		$this->work( 30, 900, 1800, 3600, 7200 );
		$this->assertSame( array( 0, 0 ), array( $this->crm->asked( 'newContact' ), $this->crm->asked( 'newLead' ) ), 'one made now could be the customer\'s second' );
		$this->assertSame( 'failed', $this->mark( $id )['s'] );
		$this->assertCount( 1, $this->told );
	}

	public function test_the_stores_trouble_counts_no_try(): void {
		$id                = $this->emailed();
		$this->store->down = true;
		$this->work( 30, 900, 1800, 3600, 7200, 14400 );
		$m = $this->mark( $id );
		$this->assertSame( array( 'queued', 0, 14400 ), array( $m['s'], $m['tries'], $m['gap'] ) );
		$this->store->down = false;
		$this->assertSame( 1, $this->work( 14400 )['made'] );
	}

	public function test_one_voided_or_gone_before_its_lead_gets_none(): void {
		$a = $this->emailed();
		$b = $this->emailed();
		$this->store->docs[ $a ]['status'] = 'void';
		unset( $this->store->docs[ $b ] );
		$this->work( 30 );
		$this->assertSame( array( 'void', 'void' ), array( $this->mark( $a )['s'], $this->mark( $b )['s'] ) );
		$this->assertSame( array(), $this->crm->calls );
	}

	/* ── made from one that has a lead ───────────────────────────────── */

	public function test_made_from_an_estimate_with_a_lead_it_is_noted_there(): void {
		$lead = $this->crm->lead( array( 'description' => 'x', 'contacts' => array( array( 'id' => 41 ) ) ) )['id'];
		$this->estimate( array( 'crm_lead_id' => (string) $lead, 'crm_contact_id' => '41' ) );
		$by_id  = $this->emailed( array( 'from_old' => array( 'kind' => 'estimate', 'id' => '501' ) ) );
		$by_num = $this->emailed( array( 'from_fb' => '1001' ) );
		$this->assertSame( 2, $this->work( 30 )['noted'] );
		$this->assertSame( 0, $this->crm->asked( 'newLead' ) );
		$this->assertSame( array( '[Zorderz Document desk] A new estimate, DESK-E-0105-ABCD, was made from estimate #1001 and emailed to the customer.', '[Zorderz Document desk] A new estimate, DESK-E-0105-BBCD, was made from estimate #1001 and emailed to the customer.' ), $this->crm->notes( $lead ) );
		foreach ( array( $by_id, $by_num ) as $id ) {
			$this->assertSame( array( 'noted', (string) $lead, '41' ), array( $this->mark( $id )['s'], $this->mark( $id )['lead'], $this->mark( $id )['contact'] ) );
		}
	}

	public function test_made_from_one_without_a_lead_it_gets_its_own_and_an_unread_row_queues_nothing(): void {
		$this->estimate();
		$this->assertSame( 'queued', $this->mark( $this->emailed( array( 'from_old' => array( 'kind' => 'estimate', 'id' => '501' ) ) ) )['s'] );
		$this->db->fail = array( '/FROM wp_zest_estimates/' );
		$this->assertNull( $this->mark( $this->emailed( array( 'from_old' => array( 'kind' => 'estimate', 'id' => '501' ) ) ) ) );
	}

	public function test_a_note_that_does_not_go_twice_is_left(): void {
		$this->estimate( array( 'crm_lead_id' => '77' ) );
		$this->crm->dead = array( 'newNote' );
		$id              = $this->emailed( array( 'from_fb' => '1001' ) );
		$this->assertSame( 1, $this->work( 30 )['error'] );
		$this->assertSame( 'note_due', $this->mark( $id )['s'] );
		$this->work( 900 );
		$this->assertSame( array( 'noted', '77', 'note_failed' ), array( $this->mark( $id )['s'], $this->mark( $id )['lead'], $this->mark( $id )['why'] ) );
	}

	/* ── once the billing system has it ──────────────────────────────── */

	public function test_the_row_the_field_and_a_note_learn_the_new_number_once(): void {
		$this->wants( true, array( 'number_field' => 'Estimate Number' ) );
		$id = $this->emailed();
		$this->work( 30 );
		$lead = $this->leads()[0];
		$rid  = $this->billed( $id );
		$this->assertSame( 1, $this->work( 60 )['rows'] );
		$row = $this->db->one( 'wp_zest_estimates', 'id', $rid );
		$this->assertSame( array( (string) $lead, $this->mark( $id )['contact'] ), array( $row['crm_lead_id'], $row['crm_contact_id'] ) );
		$this->assertSame( '1042', $this->crm->leads[ $lead ]['customFields']['Estimate Number'] );
		$this->assertSame( '[Zorderz Document desk] DESK-E-0105-ABCD is now estimate #1042.', $this->crm->notes( $lead )[1] );
		$this->assertSame( 'done', $this->mark( $id )['cu'] );
		$calls = count( $this->crm->calls );
		$this->hand_on( $id, $rid );
		$this->work( 3600 );
		$this->assertCount( $calls, $this->crm->calls, 'handed on again: nothing more' );
	}

	public function test_a_step_that_was_done_is_not_done_again_by_a_retry(): void {
		$id = $this->emailed();
		$this->work( 30 );
		$this->billed( $id );
		$this->crm->dead = array( 'newNote' );
		$this->assertSame( 1, $this->work( 60 )['error'] );
		$this->assertSame( array( 'r' => 1 ), array_intersect_key( $this->mark( $id )['cp'], array( 'r' => 1, 'n' => 1 ) ) );
		$this->crm->dead = array();
		$this->db->log   = array();
		$this->assertSame( 1, $this->work( 900 )['rows'] );
		$this->assertCount( 0, preg_grep( '/UPDATE wp_zest_estimates/', $this->db->log ) );
	}

	public function test_a_row_with_another_lead_keeps_it_and_an_administrator_is_told(): void {
		$id = $this->emailed();
		$this->work( 30 );
		$rid = $this->billed( $id, '901', '1042', array( 'crm_lead_id' => '77' ) );
		$this->work( 60 );
		$this->assertSame( '77', $this->db->one( 'wp_zest_estimates', 'id', $rid )['crm_lead_id'] );
		$this->assertCount( 1, $this->crm->notes( $this->leads()[0] ), 'the desk\'s lead is left as it is' );
		$this->assertSame( array( 'lead_two', 'DESK-E-0105-ABCD' ), array_slice( $this->told[0], 0, 2 ) );
		$this->assertSame( array( 'done', 'lead_two' ), array( $this->mark( $id )['cu'], $this->mark( $id )['why'] ) );
	}

	public function test_five_failed_steps_are_told_not_left_silent(): void {
		$id = $this->emailed();
		$this->work( 30 );
		$this->billed( $id );
		$this->crm->dead = array( 'newNote' );
		$this->work( 60, 900, 1800, 3600, 7200 );
		$this->assertSame( array( 'lead_not_finished' ), array_column( $this->told, 0 ) );
		$this->assertStringContainsString( 'its note could not be written.', $this->told[0][2] );
		$this->assertSame( 'done', $this->mark( $id )['cu'] );
	}

	public function test_a_row_that_never_learns_its_lead_is_told_too(): void {
		$gone = $this->emailed();
		$none = $this->emailed();
		$this->work( 30 );
		$this->db->delete( 'wp_zest_estimates', array( 'id' => $this->billed( $gone ) ) );
		$this->store->docs[ $none ] = array( 'fb_state' => 'done', 'fb_id' => '902', 'fb_number' => '1043' ) + $this->store->docs[ $none ];
		$this->hand_on( $none, 0 );   // the billing system has it, Estimates has no row of it
		$this->work( 60, 900, 1800, 3600, 7200 );
		$told = array_column( $this->told, 2, 1 );
		$this->assertStringContainsString( 'the estimate\'s own row did not take it.', $told['DESK-E-0105-ABCD'] );
		$this->assertStringContainsString( 'the estimate\'s own row was not found.', $told['DESK-E-0105-BBCD'] );
		$this->assertCount( 2, $this->told );
	}

	public function test_no_lead_at_the_hand_on_either_is_told_once_and_left(): void {
		$this->crm->dead = array( 'searchByEmail' );
		list( $row )     = $this->desk_estimate();
		$this->billed( $row['id'] );
		$this->work( 30, 900, 1800, 3600, 7200 );
		$this->assertSame( array( 'failed', 'failed' ), array( $this->mark( $row['id'] )['s'], $this->mark( $row['id'] )['cu'] ) );
		$this->assertSame( 0, $this->work( 86400 )['items'] );
		$this->assertSame( array( 'lead_not_made' ), array_column( $this->told, 0 ) );
		$this->assertStringContainsString( 'make it in the CRM', $this->told[0][2] );
	}

	public function test_a_row_that_can_not_be_read_waits_and_costs_no_try(): void {
		list( $row ) = $this->desk_estimate();
		$this->billed( $row['id'] );
		$this->db->fail = array( '/^SELECT crm_lead_id FROM/' );
		$this->assertSame( 1, $this->work( 30 )['error'] );
		$m = $this->mark( $row['id'] );
		$this->assertSame( array( 'none', 0, 'row_unread' ), array( $m['s'], $m['ct'], $m['why'] ) );
		$this->db->fail = array();
		$this->assertSame( 1, $this->work( 900 )['made'] );
	}

	public function test_only_an_estimate_the_desk_made_itself_is_handed_on(): void {
		list( $row, $body ) = $this->desk_estimate();
		$rid                = $this->estimate( array( 'billing_doc_id' => '901', 'billing_doc_num' => '1042' ) );
		$cases              = array(
			'an invoice'              => array( $row['id'], 'DESK-I-0105-ABCD', '901', $body ),
			'a linked number'         => array( $row['id'], 'DESK-E-1405-ABCD', '901', $body ),
			'an older document'       => array( $row['id'], $row['number'], '901', array( 'old_fb' => array( 'kind' => 'estimate', 'id' => '501' ) ) + $body ),
			'no id of the billing\'s' => array( $row['id'], $row['number'], '0', $body ),
			'no id of the store\'s'   => array( 'd_x', $row['number'], '901', $body ),
		);
		foreach ( $cases as $what => $c ) {
			ZEST_Desk_Lead::after_row( $c[0], $c[1], $c[2], '1042', $rid, $c[3] );
			$this->assertSame( '0', $this->db->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'zest_desk_lead_%'" ), $what );
		}
	}

	public function test_a_database_that_does_not_answer_at_the_hand_on_starts_nothing(): void {
		$this->estimate( array( 'crm_lead_id' => '77' ) );
		foreach ( array( '/zest_desk_led_/', '/^SELECT crm_lead_id FROM/', '/crm_lead_id, crm_contact_id/' ) as $i => $p ) {
			list( $row )    = $this->desk_estimate( array( 'from_fb' => '1001' ) );
			$this->db->fail = array( $p );
			$this->billed( $row['id'], (string) ( 901 + $i ) );
			$this->db->fail = array();
			$this->assertNull( $this->mark( $row['id'] ), $p );
		}
		$this->assertSame( array(), $this->cron->events['zest_desk_lead_tick'] ?? array() );
	}

	public function test_handed_on_again_sets_a_lost_event_again(): void {
		$id = $this->emailed();
		$this->work( 30 );
		$rid                = $this->billed( $id );
		$this->cron->events = array();
		$this->hand_on( $id, $rid );
		$this->assertCount( 1, $this->cron->events['zest_desk_lead_tick'] );
		$this->work( 30 );
		$this->cron->events = array();
		$this->hand_on( $id, $rid );
		$this->assertSame( array(), $this->cron->events, 'done: nothing more' );
	}

	public function test_one_never_emailed_from_the_desk_gets_its_lead_with_the_billing_number(): void {
		list( $row ) = $this->desk_estimate();
		$rid         = $this->billed( $row['id'] );
		$this->hand_on( $row['id'], $rid );
		$this->assertSame( 'none', $this->mark( $row['id'] )['s'] );
		$this->assertSame( 1, $this->work( 30 )['made'] );
		$this->assertStringContainsString( '(Lead made by the Document desk for DESK-E-0105-ABCD, now estimate #1042.)', $this->crm->notes( $this->leads()[0] )[0] );
		$this->assertStringContainsString( "\nEstimate #: 1042\n", $this->crm->notes( $this->leads()[0] )[0] );
		$this->work( 60 );
		$this->assertSame( (string) $this->leads()[0], $this->db->one( 'wp_zest_estimates', 'id', $rid )['crm_lead_id'] );
		$this->assertCount( 1, $this->crm->notes( $this->leads()[0] ), 'its number was right from the start' );
	}

	public function test_the_billing_systems_own_total_is_the_leads_value(): void {
		list( $row ) = $this->desk_estimate();
		$rid         = $this->estimate( array( 'billing_doc_id' => '901', 'billing_doc_num' => '1042' ) );
		$this->store->docs[ $row['id'] ] = array( 'fb_state' => 'done', 'fb_id' => '901', 'fb_number' => '1042' ) + $this->store->docs[ $row['id'] ];
		$this->hand_on( $row['id'], $rid, '250.00' );
		$this->work( 30 );
		$this->assertSame( 250.0, array_values( $this->crm->leads )[0]['value']['amount'] );
	}

	public function test_a_row_that_has_a_lead_by_then_never_gets_a_second(): void {
		list( $row ) = $this->desk_estimate();
		$this->billed( $row['id'], '901', '1042', array( 'crm_lead_id' => '77' ) );
		$this->assertNull( $this->mark( $row['id'] ), 'nothing to make' );
		$rid = $this->billed( $this->desk_estimate()[0]['id'], '902', '1043' );
		$this->db->update( 'wp_zest_estimates', array( 'crm_lead_id' => '78' ), array( 'id' => $rid ) );   // made in Estimates before the worker came
		$this->assertSame( 1, $this->work( 30 )['none'] );
		$this->assertSame( array(), $this->crm->leads );
	}

	public function test_made_from_one_with_a_lead_and_never_emailed_it_joins_that_lead(): void {
		$lead = $this->crm->lead( array( 'description' => 'x', 'contacts' => array( array( 'id' => 41 ) ) ) )['id'];
		$this->estimate( array( 'crm_lead_id' => (string) $lead, 'crm_contact_id' => '41' ) );
		list( $row ) = $this->desk_estimate( array( 'from_fb' => '1001' ) );
		$rid         = $this->billed( $row['id'] );
		$this->work( 30 );
		$this->assertSame( (string) $lead, $this->db->one( 'wp_zest_estimates', 'id', $rid )['crm_lead_id'] );
		$this->assertSame( array( '[Zorderz Document desk] DESK-E-0105-ABCD is now estimate #1042.' ), $this->crm->notes( $lead ) );
	}

	public function test_after_an_unclear_make_the_new_number_waits_for_a_look_under_the_old_one(): void {
		$this->crm->lose = array( 'newLead' );
		$id              = $this->emailed();
		$this->work( 30 );
		$this->billed( $id );
		$this->assertSame( 1, $this->work( 60 )['found'] );
		$this->work( 60 );
		$this->assertSame( 1, $this->crm->asked( 'newLead' ) );
		$this->assertSame( 'done', $this->mark( $id )['cu'] );
	}

	public function test_handed_on_while_the_crm_is_still_answering_both_are_kept(): void {
		$id   = $this->emailed();
		$crm  = $this->crm;
		$test = $this;
		ZEST_Nutshell::$test_client = new class( $crm, function () use ( $test, $id ) {
			$test->bill( $id );
		} ) {
			private $crm;
			private $on;
			public function __construct( $crm, $on ) {
				$this->crm = $crm;
				$this->on  = $on;
			}
			public function rpc_outcome( string $method, array $params = array(), int $timeout = 30 ): array {
				if ( 'newLead' === $method ) {
					call_user_func( $this->on );
				}
				return $this->crm->rpc_outcome( $method, $params, $timeout );
			}
		};
		$this->assertSame( 1, $this->work( 30 )['made'] );
		$m = $this->mark( $id );
		$this->assertSame( array( 'made', 'DESK-E-0105-ABCD', 'due', '1042' ), array( $m['s'], $m['with'], $m['cu'], $m['fb']['num'] ) );
		$this->work( 60 );
		$this->assertSame( array( 'done', 1 ), array( $this->mark( $id )['cu'], count( $this->crm->leads ) ) );
	}

	/** The billing system's answer, in the middle of a request. */
	public function bill( string $id ): void {
		$this->billed( $id );
	}

	public function test_a_lead_given_up_at_the_email_is_tried_again_at_the_hand_on(): void {
		$this->crm->dead = array( '*' );
		$id              = $this->emailed();
		$this->work( 30, 900, 1800, 3600, 7200 );
		$this->assertSame( 'failed', $this->mark( $id )['s'] );
		$this->crm->dead = array();
		$this->billed( $id );
		$this->assertSame( 1, $this->work( 30 )['made'] );
	}

	public function test_switched_off_since_a_lead_that_exists_still_learns_its_number_later(): void {
		$id = $this->emailed();
		$this->work( 30 );
		$this->wants( false );
		$this->billed( $id );
		$this->assertSame( 'due', $this->mark( $id )['cu'] );
		$this->wants( true );
		$this->assertSame( 1, $this->work( 60 )['rows'] );
	}

	public function test_a_hand_on_that_never_came_is_made_up(): void {
		$id = $this->emailed();
		$this->work( 30 );
		$rid                      = $this->estimate( array( 'billing_doc_id' => '901', 'billing_doc_num' => '1042' ) );
		$this->store->docs[ $id ] = array( 'fb_state' => 'done', 'fb_id' => '901', 'fb_number' => '1042', 'fb_at' => gmdate( 'Y-m-d\TH:i:s\Z', $this->time + 3000 ) ) + $this->store->docs[ $id ];
		$gets                     = $this->store->asked( 'doc.get' );
		$this->work( 1800 );
		$this->assertSame( $gets, $this->store->asked( 'doc.get' ), 'too new to look at' );
		$this->assertSame( 0, $this->work( 2000 )['handed'], 'only just there: whoever sent it may still hand it on' );
		$this->assertSame( $gets + 1, $this->store->asked( 'doc.get' ) );
		$this->work( 7200 );
		$this->assertSame( $gets + 1, $this->store->asked( 'doc.get' ), 'each is looked at every six hours at most' );
		$this->assertSame( 1, $this->work( 14400 )['handed'] );
		$this->work( 60 );
		$this->assertSame( (string) $this->leads()[0], $this->db->one( 'wp_zest_estimates', 'id', $rid )['crm_lead_id'] );
		ZEST_Desk_Lead::$billing = false;
		$other                   = $this->emailed();
		$this->work( 30 );
		$gets = $this->store->asked( 'doc.get' );
		$this->work( 90000 );
		$this->assertSame( $gets, $this->store->asked( 'doc.get' ), 'without a billing system no number is waited for' );
		$this->assertSame( 'made', $this->mark( $other )['s'] );
	}

	/* ── one at a time, and never stuck ──────────────────────────────── */

	public function test_one_worker_at_a_time_and_a_stale_lock_is_taken_over(): void {
		$this->emailed();
		$this->db->insert( 'wp_options', array( 'option_name' => 'zest_desk_lead_lock', 'option_value' => $this->time . ':another', 'autoload' => 'no' ) );
		$this->cron->events = array();
		$this->assertSame( 'busy', $this->work( 200 )['why'] );
		$this->assertSame( array( $this->time - 200 + 360 ), $this->cron->events['zest_desk_lead_tick'], 'a tick just past that lock' );
		$this->assertSame( 1, $this->work( 101 )['made'] );
		$this->assertNull( $this->db->option( 'zest_desk_lead_lock' ) );
	}

	public function test_an_estimate_somebody_works_on_is_left_for_the_next_run(): void {
		$id = $this->emailed();
		$this->db->busy = array( 'zest_desk_lead_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|wp_|' . $id ) );
		$out            = $this->work( 30 );
		$this->assertSame( array( 1, 0 ), array( $out['busy'], $out['items'] ) );
		$this->db->busy = array();
		$this->assertSame( 1, $this->work( 60 )['made'] );
		$this->assertSame( array(), $this->db->held, 'every named lock was given back' );
	}

	public function test_a_run_takes_two_and_sets_the_next(): void {
		$this->emailed();
		$this->emailed();
		$this->emailed();
		$this->cron->events = array();
		$this->assertSame( 2, $this->work( 30 )['made'] );
		$this->assertSame( array( $this->time + 60 ), $this->cron->events['zest_desk_lead_tick'], 'its safety tick is gone, the next run is set' );
		$this->assertSame( 1, $this->work( 60 )['made'] );
	}

	public function test_a_step_that_stops_is_a_try_and_the_others_have_their_turn(): void {
		$bad  = $this->emailed();
		$good = $this->emailed( array( 'customer' => array( 'name' => 'Riley Example', 'first' => 'Riley', 'last' => 'Example', 'email' => 'riley@example.com' ) ) );
		$stop = function () use ( $bad ): void {
			$this->db->before = array( '/^SELECT option_value FROM wp_options WHERE option_name = .' . ZEST_Desk_Lead::MARK . $bad . '/', static function () {
				throw new TypeError( 'x' );
			} );
		};
		$stop();
		$out = $this->work( 30 );
		$this->assertSame( array( '', 1, 1 ), array( $out['why'], $out['error'], $out['made'] ) );
		$m = $this->mark( $bad );
		$this->assertSame( array( 'queued', 1, 'stopped', $this->time + 900 ), array( $m['s'], $m['tries'], $m['why'], $m['next'] ) );
		$this->assertSame( 'made', $this->mark( $good )['s'] );
		foreach ( array( 900, 1800, 3600, 7200 ) as $rest ) {
			$this->assertSame( array(), $this->told );
			$stop();
			$this->work( $rest );
		}
		$this->assertSame( 'failed', $this->mark( $bad )['s'] );
		$this->assertSame( array( 'lead_not_made' ), array_column( $this->told, 0 ) );
		$this->assertCount( 1, $this->crm->leads );
	}

	public function test_a_step_that_stops_after_the_crm_was_asked_is_looked_up_first(): void {
		$id                   = $this->emailed();
		$this->crm->dead      = array( 'newNote' );
		ZEST_Crm_Lead::$pause = function (): void {   // the lead is there; the marker is about to learn it
			$this->db->before = array( '/^UPDATE wp_options/', static function () {
				throw new RuntimeException( 'x' );
			} );
		};
		$this->work( 30 );
		$this->assertSame( array( 'making', 1 ), array( $this->mark( $id )['s'], count( $this->crm->leads ) ) );
		$this->crm->dead = array();
		$n               = count( $this->crm->calls );
		$this->work( 299 );
		$this->assertCount( $n, $this->crm->calls, 'its answer may still come' );
		$this->assertSame( 1, $this->work( 1 )['found'] );
		$this->assertSame( array( 'made', 1 ), array( $this->mark( $id )['s'], count( $this->crm->leads ) ) );
	}

	public function test_a_step_that_stops_at_the_hand_on_is_tried_again_and_told_in_the_end(): void {
		$id = $this->emailed();
		$this->work( 30 );
		$this->billed( $id );
		foreach ( array( 60, 900, 1800, 3600, 7200 ) as $rest ) {
			$this->assertSame( array(), $this->told );
			$this->db->before = array( '/^UPDATE wp_zest_estimates/', static function () {
				throw new RuntimeException( 'x' );
			} );
			$this->work( $rest );
		}
		$this->assertSame( array( 'made', 'done' ), array( $this->mark( $id )['s'], $this->mark( $id )['cu'] ) );
		$this->assertSame( array( 'lead_not_finished' ), array_column( $this->told, 0 ) );
	}

	public function test_none_is_started_late_in_a_request(): void {
		$this->emailed();
		ZEST_Desk_Lead::$request_start = $this->time;
		$out                           = $this->work( 25 );
		$this->assertSame( array( 'budget', 0 ), array( $out['why'], $out['items'] ) );
	}

	public function test_a_run_that_cannot_read_leaves_its_safety_tick(): void {
		$this->emailed();
		$this->cron->events = array();
		$this->db->fail     = array( '/option_name LIKE/' );
		$this->assertSame( 'database', $this->work( 30 )['why'] );
		$this->assertSame( array( $this->time + 360 ), $this->cron->events['zest_desk_lead_tick'] );
		$this->assertNull( ZEST_Desk_Lead::standing() );
	}

	public function test_the_backstop(): void {
		ZEST_Desk_Lead::arm_backstop();
		$this->assertCount( 1, $this->cron->events['zest_desk_lead_backstop'] );
		ZEST_Desk_Lead::arm_backstop();
		$this->assertCount( 1, $this->cron->events['zest_desk_lead_backstop'], 'once' );
		ZEST_Desk_Lead::backstop();
		$this->assertArrayNotHasKey( 'zest_desk_lead_tick', $this->cron->events, 'nothing waits: nothing at all' );
		$id = $this->emailed();
		$this->cron->events['zest_desk_lead_tick'] = array();   // the single event was lost
		ZEST_Desk_Lead::backstop();
		$this->assertSame( 'made', $this->mark( $id )['s'], 'something due runs now' );
		$this->crm->dead = array( '*' );
		$this->emailed();
		$this->work( 30 );
		$this->cron->events['zest_desk_lead_tick'] = array();
		ZEST_Desk_Lead::backstop();
		$this->assertSame( array( $this->time + 900 ), $this->cron->events['zest_desk_lead_tick'], 'something resting gets its tick' );
		$this->wants( false );
		ZEST_Desk_Lead::arm_backstop();
		$this->assertArrayNotHasKey( 'zest_desk_lead_backstop', $this->cron->events );
	}

	/* ── what is kept ────────────────────────────────────────────────── */

	public function test_finished_markers_go_after_ninety_days(): void {
		$id = $this->emailed();
		$this->work( 30 );
		$this->billed( $id );
		$this->work( 60 );
		$this->assertSame( 0, $this->work( 89 * 86400 )['pruned'] );
		$this->assertSame( 1, $this->work( 2 * 86400 )['pruned'] );
		$this->assertNull( $this->mark( $id ) );
		$this->assertNull( $this->db->option( ZEST_Desk_Lead::KEPT . $id ), 'Estimates\' row knows the lead' );
		for ( $i = 0; $i < 60; $i++ ) {
			$this->db->insert( 'wp_options', array( 'option_name' => ZEST_Desk_Lead::MARK . 'd_' . str_repeat( 'a', 18 ) . chr( 97 + intdiv( $i, 26 ) ) . chr( 97 + $i % 26 ), 'option_value' => '{"v":1,"s":"void","rv":2,"dn":1}', 'autoload' => 'no' ) );
		}
		$this->assertSame( array( 50, 10 ), array( $this->work( 60 )['pruned'], $this->work( 60 )['pruned'] ), 'fifty a run at most' );
	}

	public function test_without_a_billing_system_a_lead_is_remembered_after_its_marker(): void {
		ZEST_Desk_Lead::$billing = false;
		$id                      = $this->emailed();
		$this->work( 30 );
		$lead = (string) $this->leads()[0];
		$this->assertStringContainsString( 'was first emailed.)', $this->crm->notes( (int) $lead )[0], 'no other number is promised' );
		$this->assertSame( 1, $this->work( 91 * 86400 )['pruned'] );
		$this->assertNull( $this->mark( $id ) );
		$this->assertSame( $lead, json_decode( (string) $this->db->option( ZEST_Desk_Lead::KEPT . $id ), true )['lead'] );
		$d = $this->store->docs[ $id ];
		ZEST_Desk_Lead::queue_first_email( array_diff_key( $d, array( 'body' => 1 ) ), (array) ZEST_Docs_Gate::unseal( $d['body'] ), self::ALEX );
		$this->assertNull( $this->mark( $id ), 'emailed again: it has one' );
		ZEST_Desk_Lead::$billing = true;   // a billing system is connected later, and takes it
		$rid                     = $this->billed( $id );
		$this->work( 60 );
		$this->assertCount( 1, $this->crm->leads );
		$this->assertSame( $lead, $this->db->one( 'wp_zest_estimates', 'id', $rid )['crm_lead_id'] );
	}
}
