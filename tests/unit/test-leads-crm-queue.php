<?php
/**
 * Leads: how a filed lead reaches the CRM, on a real SQL database with the CRM scripted at its HTTP door.
 *
 *   once        a lead is claimed before it is created, and is never created twice: not by two workers, not by the
 *               step-by-step path, not by the Create button, not for a customer another group put there;
 *   with where it came from   who found it, who has it, why, the search and its history, at the top of its brief;
 *   a failure   before the CRM was asked for the lead: tried again after a wait, six times; at or after that: parked, with a
 *               line saying to look first;
 *   the trail   every later event is one dated line, handed over once;
 *   in time     inside a budget, one worker at a time, and not at all while the CRM keeps failing.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-crm-queue.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';
leads_harness_load( array(
	'interface-zl-crm-port.php', 'class-zl-admin.php', 'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php',
	'class-zl-poe-client.php', 'class-zl-nutshell.php', 'class-zl-nutshell-crm-port.php', 'class-zl-nutshell-writeback.php', 'class-zl-lead-groups.php', 'class-zl-lead-calls.php',
	'class-zl-lead-recovery.php', 'class-zl-lead-generator.php', 'class-zl-dashboard.php',
) );
global $wpdb;
$D = new ZL_Dashboard();

/** The CRM: what it is asked, and what it answers. */
class Leads_Crm {
	public static $asked = array();
	public static $down  = array();   // method => 'error' (it answers with one), 'gone' (no answer)
	public static $leads = array();   // lead id => what it was made with
	public static $notes = array();   // [ entity type, id, text ]
	public static $next  = 900;
	public static function answer( $url, $args ) {
		if ( is_array( $args['body'] ) ) {
			return self::ok( true );   // the site's request to itself
		}
		$q      = json_decode( $args['body'], true );
		$method = $q['method'];
		if ( 'getApiForUsername' === $method ) {
			return self::ok( array( 'api' => 'app.example.com' ) );
		}
		self::$asked[] = array( $method, $q['params'] );
		$down          = self::$down[ $method ] ?? '';
		if ( 'gone' === $down ) {
			return new WP_Error( 'http', 'cURL error 28: Operation timed out' );
		}
		if ( 'login' === $down ) {
			return array( 'response' => array( 'code' => 401 ), 'body' => '{}' );
		}
		if ( 'error' === $down ) {
			return array( 'response' => array( 'code' => 500 ), 'body' => '{"error":{"message":"out of order"}}' );
		}
		$p = $q['params'];
		switch ( $method ) {
			case 'newContact':
				return self::ok( array( 'id' => ++self::$next ) );
			case 'newLead':
				self::$leads[ ++self::$next ] = $p['lead'];
				return self::ok( array( 'id' => self::$next ) );
			case 'newNote':
				self::$notes[] = array( $p['entity']['entityType'], $p['entity']['id'], $p['note'] );
				return self::ok( true );
			case 'getContact':
				return self::ok( array( 'id' => $p['contactId'], 'rev' => 'r1', 'phone' => array( array( 'number' => '555-0100' ) ), 'email' => array( array( 'address' => 'x@example.com' ) ) ) );
			case 'getLead':
				return self::ok( array( 'id' => $p['leadId'], 'rev' => 'r1', 'status' => 3, 'contacts' => self::$leads[ $p['leadId'] ]['contacts'] ?? array() ) );
			case 'searchLeads':
				return self::ok( array_map( function ( $id ) { return array( 'id' => $id ); }, array_keys( self::$leads ) ) );
		}
		return self::ok( array() );
	}
	private static function ok( $result ) { return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'result' => $result ) ) ); }
	public static function reset(): void {
		self::$asked = self::$down = self::$leads = self::$notes = array();
		Zdz_Service_Breaker::record_success( ZL_Nutshell_Writeback::SERVICE );
	}
	/** How often a method was asked. */
	public static function n( string $method ): int {
		return count( array_filter( self::$asked, function ( $a ) use ( $method ) { return $a[0] === $method; } ) );
	}
}
$GLOBALS['leads_http'] = array( 'Leads_Crm', 'answer' );

$t0                     = strtotime( '2026-03-10 17:14:00 UTC' );
ZL_Lead_Groups::$now    = $t0;
$kicks                  = 0;
ZL_Lead_Groups::$kicker = function () use ( &$kicks ) { $kicks++; };
update_option( 'blogname', 'Example Co' );
leads_person( 1, 'Alex', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );
leads_person( 2, 'Jordan', 'zdz_sales' );

/* ── nothing is connected yet ── */
list( $b0, $l0 ) = leads_search( array(), array( array() ) );
ZL_Lead_Groups::file( $b0, $l0, 'Waiting', 2, 1 );
$out = ZL_Lead_Groups::drain( 5 );
same( array( 0, 'queued', '0' ), array( $out['created'], leads_row( 'zl_leads', $l0[0] )['ns_state'], leads_row( 'zl_leads', $l0[0] )['ns_attempts'] ), 'with no CRM connected a lead waits, and no try is spent' );
$salt = wp_salt( 'auth' );
update_option( 'zl_ns_email', 'crm@example.com' );
update_option( 'zl_ns_api_key', openssl_encrypt( 'test-key', 'AES-256-CBC', $salt, 0, substr( hash( 'sha256', $salt ), 0, 16 ) ) );

/* ── a lead, with where it came from ── */
list( $b, $l ) = leads_search( array( 'spend_min' => 2000 ), array( array( 'purchase_summary' => '3 widgets, 2024' ), array( 'nutshell_contact_id' => '55', 'purchase_history' => '[{"name":"Widget","qty":2,"amount":100,"date":"2024-05-01"}]' ) ) );
$wpdb->query( "UPDATE wp_zl_leads SET assigned_user_id = 2 WHERE id = {$l[0]}" );
ZL_Dashboard::apply_contact_status( $l[0], 'contacted', 'Asked for a price', 'phone', 2 );   // worked before it was filed: parked for the CRM
$wpdb->query( "UPDATE wp_zl_leads SET contact_status = 'pending' WHERE id = {$l[0]}" );
ZL_Lead_Groups::file( $b, $l, 'Spring widgets', 2, 1 );
$out = ZL_Lead_Groups::drain( 5 );
same( array( 3, 0, 0, 0 ), array( $out['created'], $out['retry'], $out['failed'], $out['uncertain'] ), 'every waiting lead is created' );
$x = leads_row( 'zl_leads', $l[0] );
ok( 'done' === $x['ns_state'] && isset( Leads_Crm::$leads[ (int) $x['nutshell_lead_id'] ] ) && 'Lead Created' === $x['status'], 'and knows its number there' );
$notes = array_values( array_filter( Leads_Crm::$notes, function ( $n ) use ( $x ) { return 'Leads' === $n[0] && (int) $x['nutshell_lead_id'] === $n[1]; } ) );
same( 1, count( $notes ), 'one brief' );
$brief = explode( "\n", $notes[0][2] );
same( array(
	'FROM THE LEAD GENERATOR OF EXAMPLE CO',
	'Lead group: Spring widgets (group #' . $b . ', 2 leads)',
	'Found by: Alex, Mar 2, 2026 3:00 pm',
	'Assigned to: Jordan by Alex, Mar 10, 2026 5:14 pm',
	'Why this lead: 3 widgets, 2024',
	'Search: product "widgets", location "springfield", spend $2,000 or more, last 730 days',
	'In the app: Leads, Lead groups, "Spring widgets"',
	'History:',
	'- Mar 10, 2026 5:14 pm Contacted by phone by Jordan: Asked for a price',
	'- Mar 10, 2026 5:14 pm Filed as "Spring widgets" by Alex',
	'- Mar 10, 2026 5:14 pm Assigned to Jordan by Alex',
), array_slice( $brief, 0, 11 ), 'the brief begins with where the lead came from' );
same( 'cancelled', $wpdb->get_var( "SELECT status FROM wp_zl_ns_writeback_queue WHERE local_lead_id = {$l[0]}" ), 'the contact that waited to be posted is in that history, so it is not posted again' );
same( array( 'sent', 'skip' ), array( leads_events( $l[0] )[1]['ns_state'], leads_events( $l[0] )[2]['ns_state'] ), 'nor is what the history says' );
same( 'Added to the CRM (lead #' . $x['nutshell_lead_id'] . ') with its history', leads_events( $l[0] )[2]['detail'], 'the trail says where it is' );
same( array( 'getContact', 2 ), array( Leads_Crm::$asked[ array_search( 'getContact', array_column( Leads_Crm::$asked, 0 ), true ) ][0], Leads_Crm::n( 'newContact' ) ), 'a customer the CRM knows is not made a second time' );
$again = Leads_Crm::n( 'newLead' );
ZL_Lead_Groups::drain( 5 );
same( $again, Leads_Crm::n( 'newLead' ), 'the next run creates nothing' );

/* ── later events: one dated line each ── */
Leads_Crm::reset();
$GLOBALS['zdz_test_current_user'] = 2;
ZL_Lead_Groups::$now = $t0 + 3600;
$k0 = $kicks;
ZL_Dashboard::apply_contact_status( $l[0], 'contacted', 'Will order', 'email', 2 );
ZL_Dashboard::apply_contact_status( $l[1], '', '', 'phone', 2, 'called', ZL_Lead_Calls::call_line( 'Jordan', 'no_answer', '', '' ), null, 'no_answer' );
same( $k0 + 2, $kicks, 'each press asks the queue to run' );
same( 0, count( Leads_Crm::$asked ), 'and waits for nothing' );
same( 2, ZL_Lead_Groups::drain( 5 )['lines'], 'both lines are posted' );
same( array( 'Mar 10, 2026 6:14 pm: Contacted by email by Jordan: Will order', 'Mar 10, 2026 6:14 pm: Called by Jordan · No answer' ), array_column( Leads_Crm::$notes, 2 ), 'dated when it happened' );
same( array( 1, 1 ), array( Leads_Crm::n( 'getLead' ), Leads_Crm::n( 'editLead' ) ), 'a contact opens the lead again there; an unanswered call does not' );
ZL_Lead_Groups::drain( 5 );
same( 2, count( Leads_Crm::$notes ), 'a line is posted once' );
$eid = (int) leads_events( $l[0] )[3]['id'];
same( 'already_handed_over', ZL_Nutshell_Writeback::record_note( $l[0], (int) $x['nutshell_lead_id'], 'again', array( 'event_id' => $eid ) )['reason'], 'however often it is handed over' );

/* a line that could not be posted is safe in the write-back's queue */
Leads_Crm::$down = array( 'newNote' => 'gone' );
ZL_Dashboard::apply_contact_status( $l[1], 'skipped', '', 'phone', 2 );
ZL_Lead_Groups::drain( 5 );
$ev = array_slice( leads_events( $l[1] ), -1 )[0];
same( array( 'sent', 'pending' ), array( $ev['ns_state'], $wpdb->get_var( "SELECT status FROM wp_zl_ns_writeback_queue WHERE local_lead_id = {$l[1]} ORDER BY id DESC" ) ), 'the write-back has it' );
Leads_Crm::$down = array();
$n = count( Leads_Crm::$notes );
ZL_Nutshell_Writeback::drain_queue();
same( $n + 1, count( Leads_Crm::$notes ), 'and posts it on its next run' );
ZL_Nutshell_Writeback::drain_queue();
same( $n + 1, count( Leads_Crm::$notes ), 'once' );

/* an event left half handed over by a worker that died */
$wpdb->query( "UPDATE wp_zl_lead_events SET ns_state = 'posting' WHERE id = {$ev['id']}" );
$id2 = ZL_Lead_Groups::record( $l[0], $b, 2, 'note', 'Note by Jordan: left half way' );
$wpdb->query( "UPDATE wp_zl_lead_events SET ns_state = 'posting' WHERE id = {$id2}" );
$n = count( Leads_Crm::$notes );
ZL_Lead_Groups::drain( 5 );
same( array( 'sent', 'sent', $n + 1 ), array( $wpdb->get_var( "SELECT ns_state FROM wp_zl_lead_events WHERE id = {$ev['id']}" ), $wpdb->get_var( "SELECT ns_state FROM wp_zl_lead_events WHERE id = {$id2}" ), count( Leads_Crm::$notes ) ), 'is settled: the one that was handed over is not posted again, the other is' );

/* ── the brief did not post ── */
Leads_Crm::reset();
list( $b2, $l2 ) = leads_search( array(), array( array() ) );
ZL_Lead_Groups::file( $b2, $l2, 'No brief', 2, 1 );
Leads_Crm::$down = array( 'newNote' => 'error' );
same( 1, ZL_Lead_Groups::drain( 5 )['created'], 'a lead whose brief would not post is created all the same' );
$job = json_decode( (string) $wpdb->get_var( "SELECT payload_json FROM wp_zl_ns_writeback_queue WHERE local_lead_id = {$l2[0]} AND status = 'pending'" ), true );
ok( 0 === strpos( (string) ( $job['text'] ?? '' ), 'FROM THE LEAD GENERATOR' ), 'and its brief is kept to be posted later' );

/* ── failures ── */
Leads_Crm::reset();
list( $b3, $l3 ) = leads_search( array(), array( array( 'nutshell_contact_id' => '56' ) ) );
ZL_Lead_Groups::file( $b3, $l3, 'Out of reach', 2, 1 );
Leads_Crm::$down = array( 'getContact' => 'gone' );
$out = ZL_Lead_Groups::drain( 5 );
$x   = leads_row( 'zl_leads', $l3[0] );
same( array( 1, 0, 'queued', '1', gmdate( 'Y-m-d H:i:s', $t0 + 3600 + 300 ) ), array( $out['retry'], Leads_Crm::n( 'newLead' ), $x['ns_state'], $x['ns_attempts'], $x['ns_retry_at'] ), 'the CRM did not answer: the lead is not sent, and waits five minutes' );
$asked = count( Leads_Crm::$asked );
ZL_Lead_Groups::drain( 5 );
same( $asked, count( Leads_Crm::$asked ), 'until then it is left alone' );
$waits = array();
for ( $i = 0; $i < 5; $i++ ) {
	Zdz_Service_Breaker::record_success( ZL_Nutshell_Writeback::SERVICE );
	$at = ZL_Lead_Groups::$now;
	ZL_Lead_Groups::$now = strtotime( leads_row( 'zl_leads', $l3[0] )['ns_retry_at'] . ' UTC' );
	$waits[] = ZL_Lead_Groups::$now - $at;
	$out     = ZL_Lead_Groups::drain( 5 );
}
same( array( 300, 900, 2700, 8100, 21600 ), $waits, 'each wait three times the last, six hours at most' );
$x = leads_row( 'zl_leads', $l3[0] );
same( array( 1, 'failed', '6', 'Could not be added to the CRM after 6 tries', 'skip' ), array( $out['failed'], $x['ns_state'], $x['ns_attempts'], array_slice( leads_events( $l3[0] ), -1 )[0]['detail'], leads_events( $l3[0] )[0]['ns_state'] ), 'then it is parked, and says so' );

Leads_Crm::reset();
list( $b4, $l4 ) = leads_search( array(), array( array() ) );
ZL_Lead_Groups::file( $b4, $l4, 'Unsure', 2, 1 );
Leads_Crm::$down = array( 'newLead' => 'gone' );
$out = ZL_Lead_Groups::drain( 5 );
same( array( 1, 'failed', 'Could not confirm whether the CRM lead was made. Check the CRM before trying again.' ), array( $out['uncertain'], leads_row( 'zl_leads', $l4[0] )['ns_state'], array_slice( leads_events( $l4[0] ), -1 )[0]['detail'] ), 'no answer to the creation itself: it may be there, so it is never tried again by itself' );
Leads_Crm::$down = array();
ZL_Lead_Groups::$now += 86400 * 2;
ZL_Lead_Groups::drain( 5 );
same( 1, Leads_Crm::n( 'newLead' ), 'not days later either' );

/* ── the same customer ── */
$cid = leads_row( 'zl_leads', $l[0] )['freshbooks_client_id'];
list( $b5, $l5 ) = leads_search( array(), array( array( 'freshbooks_client_id' => $cid, 'assigned_user_id' => 2 ) ) );
ZL_Lead_Groups::file( $b5, $l5, 'Twice', 2, 1 );
$n   = Leads_Crm::n( 'newLead' );
$out = ZL_Lead_Groups::drain( 5 );
same( array( 1, $n, 'skipped', 'Not added to the CRM: the same customer was already added from group #' . $b ), array( $out['skipped'], Leads_Crm::n( 'newLead' ), leads_row( 'zl_leads', $l5[0] )['ns_state'], array_slice( leads_events( $l5[0] ), -1 )[0]['detail'] ), 'another group put them there: not a second time' );

/* ── a Privacy View account's test, whoever queued it ── */
list( $b6, $l6 ) = leads_search( array( 'is_test' => 1, 'pv_test' => 30, 'filed_at' => '2026-03-10 00:00:00' ), array( array( 'ns_state' => 'queued' ) ) );
ZL_Lead_Groups::drain( 5 );
same( array( 'skipped', $n ), array( leads_row( 'zl_leads', $l6[0] )['ns_state'], Leads_Crm::n( 'newLead' ) ), 'never reaches the CRM' );

/* ── a worker that died half way ── */
list( $b7, $l7 ) = leads_search( array( 'filed_at' => '2026-03-10 00:00:00' ), array( array( 'ns_state' => 'creating' ), array( 'ns_state' => 'creating' ) ) );
set_transient( 'zl_ns_claim_' . $l7[0], ZL_Lead_Groups::$now - 60 );
set_transient( 'zl_ns_claim_' . $l7[1], ZL_Lead_Groups::$now - 1000 );
same( 1, ZL_Lead_Groups::drain( 5 )['stale'], 'one that has been at it too long' );
same( array( 'creating', 'failed', 'Adding it to the CRM was interrupted. Check the CRM for this lead before adding it again.' ), array( leads_row( 'zl_leads', $l7[0] )['ns_state'], leads_row( 'zl_leads', $l7[1] )['ns_state'], array_slice( leads_events( $l7[1] ), -1 )[0]['detail'] ), 'is parked, never put back in the queue; one just started is left' );
$wpdb->query( "UPDATE wp_zl_leads SET ns_state = 'done', nutshell_lead_id = '1' WHERE id = {$l7[0]}" );

/* ── one worker, a budget, five at a time ── */
Leads_Crm::reset();
list( $b8, $l8 ) = leads_search( array(), array_fill( 0, 7, array() ) );
ZL_Lead_Groups::file( $b8, $l8, 'Seven', 2, 1 );
$wpdb->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('zdz_guard_lock_zl_lead_groups', '" . time() . ":abc', 'no')" );
same( array( 'locked' => true ), ZL_Lead_Groups::drain( 5 ), 'a second worker does nothing' );
$wpdb->query( "DELETE FROM wp_options WHERE option_name = 'zdz_guard_lock_zl_lead_groups'" );
Zdz_Request_Guard::open( array( 'budget_seconds' => 20 ) );
$out = ZL_Lead_Groups::drain_now( 5 );
Zdz_Request_Guard::close();
same( array( 0, true, true ), array( $out['created'], $out['budget'], $out['again'] ), 'a creation starts only with time left to finish it' );
$k0  = $kicks;
$out = ZL_Lead_Groups::drain( 5 );
same( array( 5, true, $k0 + 1 ), array( $out['created'], $out['again'], $kicks ), 'five a run, and one more run is asked for' );
same( null, $wpdb->get_var( "SELECT option_id FROM wp_options WHERE option_name = 'zdz_guard_lock_zl_lead_groups'" ), 'once the lock is free' );
$out = ZL_Lead_Groups::drain( 5 );
same( array( 2, $k0 + 1 ), array( $out['created'], $kicks ), 'which does the rest' );
$gen = new ZL_Lead_Generator();
$gen->set_ns_client( new ZL_Nutshell( 'crm@example.com', 'test-key' ) );
$n   = Leads_Crm::n( 'newLead' );
Zdz_Request_Guard::open( array( 'budget_seconds' => 1 ) );
same( '', $gen->create_nutshell_lead( leads_row( 'zl_leads', $l8[0] ), 'Jordan', '', '', array( 'strict' => true ) ), 'the lead itself is not sent when the contact step used up the time' );
Zdz_Request_Guard::close();
same( array( true, false, $n ), array( $gen->last_create['budget'], $gen->last_create['new_lead_attempted'], Leads_Crm::n( 'newLead' ) ), 'so trying again is safe' );

/* ── a CRM that keeps failing is left alone ── */
Leads_Crm::reset();
list( $b9, $l9 ) = leads_search( array(), array_fill( 0, 5, array() ) );
ZL_Lead_Groups::file( $b9, $l9, 'Sick', 2, 1 );
Leads_Crm::$down = array( 'newContact' => 'error' );
same( 3, ZL_Lead_Groups::drain( 5 )['retry'], 'three failures in a row end the run' );
same( true, ZL_Lead_Groups::drain( 5 )['breaker'], 'and the next one does not start' );
Leads_Crm::reset();
$wpdb->query( "UPDATE wp_zl_leads SET ns_retry_at = NULL, ns_attempts = 0 WHERE batch_id = {$b9}" );
Leads_Crm::$down = array( 'newContact' => 'login' );
ZL_Lead_Groups::drain( 5 );
ok( ! ZL_Nutshell_Writeback::is_paused(), 'a refused login is a setting to fix, not a sick service' );
Leads_Crm::reset();
$wpdb->query( "UPDATE wp_zl_leads SET ns_state = 'done' WHERE batch_id = {$b9}" );

/* ── the site's request to itself ── */
$bg = function ( $post ) { return leads_call( array( 'ZL_Lead_Groups', 'ajax_bg_drain' ), 0, $post ); };
same( 403, $bg( array( 'relay_token' => 'x' ) )->status, 'needs the token' );
ZL_Lead_Groups::$kicker = null;
$GLOBALS['leads_requests'] = array();
ZL_Lead_Groups::kick();
$sent = $GLOBALS['leads_requests'][0][1];
same( array( 'zl_bg_ns_drain', 32, false, true ), array( $sent['body']['action'], strlen( $sent['body']['relay_token'] ), $sent['blocking'], $sent['sslverify'] ), 'which it sends itself, checking the certificate' );
same( array( 403, 403 ), array( $bg( array() )->status, $bg( array( 'relay_token' => array( $sent['body']['relay_token'] ) ) )->status ), 'no token, or a list, is not one' );
same( 200, $bg( array( 'relay_token' => $sent['body']['relay_token'] ) )->status, 'with it the queue runs' );
ZL_Lead_Groups::$kicker = function () use ( &$kicks ) { $kicks++; };

/* ── the Send button of a test search takes the same claim ── */
$step = function ( $bid ) use ( $D ) { return leads_call( array( $D, 'ajax_send_test_to_nutshell' ), 1, array( 'batch_id' => (string) $bid ) ); };
Leads_Crm::reset();
list( $ba, $la ) = leads_search( array( 'is_test' => 1, 'created_by' => 1, 'assigned_to' => 'JB' ), array( array(), array( 'ns_state' => 'failed' ), array() ) );
$r = $step( $ba );
same( array( 2, true ), array( $r->data['created'] ?? $r->data, $r->data['done'] ?? null ), 'each waiting lead once; a parked one does not hold it up' );
same( array( 'done', 'failed', 'done' ), array_map( function ( $id ) { return leads_row( 'zl_leads', $id )['ns_state']; }, $la ), 'with the state each is in' );
list( $bd, $ld ) = leads_search( array(), array( array() ) );
ZL_Lead_Groups::file( $bd, $ld, 'Filed', 2, 1 );
same( 'filed', ZL_Lead_Groups::claim_unfiled( $ld[0], $bd ), 'a filed search is its group\'s to send' );
$wpdb->query( "UPDATE wp_zl_batches SET is_test = 1 WHERE id = {$bd}" );
same( 'This search is filed already. Its lead group sends it to the CRM.', leads_call( array( $D, 'ajax_send_test_to_nutshell' ), 1, array( 'batch_id' => (string) $bd ) )->data, 'and the Send button says so' );
$wpdb->query( "UPDATE wp_zl_batches SET is_test = 0 WHERE id = {$bd}" );

/* a claim given back */
list( $be, $le ) = leads_search( array(), array( array(), array(), array() ) );
$tried = function ( $attempted ) { $g = new stdClass(); $g->last_create = array( 'new_lead_attempted' => $attempted ); return $g; };
foreach ( $le as $id ) { same( 'ok', ZL_Lead_Groups::claim_unfiled( $id, $be ), 'claimed' ); }
same( 'taken', ZL_Lead_Groups::claim_unfiled( $le[0], $be ), 'nobody else gets it' );
ZL_Lead_Groups::release_claim( $le[0], $be, $tried( false ) );
ZL_Lead_Groups::release_claim( $le[1], $be, $tried( true ) );
ZL_Lead_Groups::release_claim( $le[2], $be, null );
same( array( '', 'failed', 'failed' ), array_map( function ( $id ) { return leads_row( 'zl_leads', $id )['ns_state']; }, $le ), 'given back when the CRM was never asked; parked when it was, or nobody can tell' );

/* ── the Create button ── */
Leads_Crm::reset();
$batch = function ( $id ) { return leads_row( 'zl_batches', $id ); };
$rec   = function ( $lead, $bid ) use ( $batch ) { return ZL_Lead_Recovery::is_recoverable( leads_row( 'zl_leads', $lead ), $batch( $bid ) ); };
same( array( true, true, false, false ), array( $rec( $l4[0], $b4 ), $rec( $l3[0], $b3 ), $rec( $ld[0], $bd ), $rec( $l5[0], $b5 ) ), 'offered for a lead that failed; never for one that waits or was left out' );
same( array( false, true ), array( $rec( $le[0], $be ), $rec( $le[1], $be ) ), 'nor for a candidate nobody filed' );
list( $bo, $lo ) = leads_search( array( 'created_by' => null ), array( array() ) );
ok( $rec( $lo[0], $bo ), 'a lead of a search from before lead groups, as it was' );
$press = function ( $lead ) { return leads_call( array( 'ZL_Lead_Recovery', 'ajax_retry_lead' ), 2, array( 'lead_id' => (string) $lead ) ); };
$r = $press( $l4[0] );
same( array( true, 'created' ), array( $r->ok, $r->data['action'] ?? null ), 'the owner creates it' );
$x = leads_row( 'zl_leads', $l4[0] );
same( array( 'done', (string) $r->data['nutshell_lead_id'], 'crm' ), array( $x['ns_state'], $x['nutshell_lead_id'], array_slice( leads_events( $l4[0] ), -1 )[0]['kind'] ), 'its trail says so' );
ok( (bool) array_filter( Leads_Crm::$notes, function ( $n ) use ( $x ) { return (int) $x['nutshell_lead_id'] === $n[1] && 0 === strpos( $n[2], 'FROM THE LEAD GENERATOR' ); } ), 'with its history, as every lead of a group' );
$n = Leads_Crm::n( 'newLead' );
same( 'already', $press( $l4[0] )->data['action'], 'a second press finds it there' );
same( 'This lead is not waiting to be created in the CRM.', $press( $ld[0] )->data['label'], 'and it does not take one from the queue' );
$r = $press( $l3[0] );
same( array( 'created', $n + 1 ), array( $r->data['action'], Leads_Crm::n( 'newLead' ) ), 'another lead of the same day is not taken for the first one' );
$wpdb->query( "UPDATE wp_zl_leads SET ns_state = 'failed', nutshell_lead_id = NULL WHERE id = {$l3[0]}" );
$r = $press( $l3[0] );
same( array( 'adopted', $n + 1 ), array( $r->data['action'], Leads_Crm::n( 'newLead' ) ), 'one that was made, its number lost, is found by its contact and taken up again' );
Leads_Crm::$down = array( 'newLead' => 'gone' );
$wpdb->query( "UPDATE wp_zl_leads SET contact_status = 'pending' WHERE id = {$le[1]}" );
$wpdb->query( "UPDATE wp_zl_leads SET assigned_user_id = 2 WHERE id = {$le[1]}" );
Leads_Crm::$leads = array();
same( array( false, 'failed' ), array( $press( $le[1] )->ok, leads_row( 'zl_leads', $le[1] )['ns_state'] ), 'a press that fails leaves it as it was' );

/* ── the write-back's own rules ── */
Leads_Crm::reset();
$q = function ( $where ) use ( $wpdb ) { return (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_zl_ns_writeback_queue WHERE {$where}" ); };
$wpdb->query( 'DELETE FROM wp_zl_ns_writeback_queue' );
same( 'queued', ZL_Nutshell_Writeback::record_contact( array( 'local_lead_id' => 1, 'nutshell_lead_id' => 5, 'channel' => 'phone', 'note' => 'a', 'rep_name' => 'Alex', 'queue_only' => true ) )['reason'], 'a call from a lead\'s card is queued, not posted while the person waits' );
same( array( 0, 1 ), array( count( Leads_Crm::$asked ), $q( "status = 'pending'" ) ), 'whatever the CRM is doing' );
ZL_Nutshell_Writeback::record_note( 1, 0, 'parked' );
ZL_Nutshell_Writeback::record_note( 1, 0, 'parked' );
same( 2, $q( "status = 'pending'" ), 'the same line twice in a minute is one' );
same( 1, ZL_Nutshell_Writeback::cancel_contact_jobs( 1 ), 'only the contacts are cancelled, never a note' );
$wpdb->query( "UPDATE wp_zl_ns_writeback_queue SET updated_at = '2020-01-01 00:00:00'" );
same( array( 1, 1 ), array( ZL_Nutshell_Writeback::prune_done( 7 ), $q( '1 = 1' ) ), 'what is done goes after a week; what is owed stays' );
for ( $i = 1; $i <= 15; $i++ ) { ZL_Nutshell_Writeback::record_contact( array( 'local_lead_id' => 50 + $i, 'nutshell_lead_id' => 5, 'note' => 'n' . $i, 'queue_only' => true ) ); }
ZL_Nutshell_Writeback::drain_queue();
same( 12, $q( "status = 'done'" ), 'a run takes a dozen' );
$wpdb->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('zdz_guard_lock_zl_writeback', '" . time() . ":abc', 'no')" );
ZL_Nutshell_Writeback::drain_queue();
same( 12, $q( "status = 'done'" ), 'and never beside another' );

leads_harness_done( 'lead groups and the CRM' );
