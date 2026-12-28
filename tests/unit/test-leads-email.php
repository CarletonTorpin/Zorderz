<?php
/**
 * Leads: an email to a lead, on a real SQL database. The Ai, the mailbox and the CRM are made up; nothing is ever sent.
 *
 *   the draft     written from this customer's facts only (never an amount, an address, a phone or a last name of theirs), in
 *                 the business's voice, never too like the group's others; a gap or a code is asked for again, never shown;
 *   the limits    a day's drafts are counted before the Ai is asked, whatever became of them;
 *   the press     one email, to the address the database holds; a second press loses; one that may have gone is never sent
 *                 again by itself; a second one to the same customer within a day only when the person says so;
 *   no email      whoever asked for none gets none: from this site's list, or the CRM's tag; not knowing is not a yes;
 *   marking       "Sent it" from the mail app, and settling one that may have gone;
 *   a deletion    empties the words and keeps the address and the time;
 *   the account   a Privacy View account's TEST goes to its administrator only, and nobody else emails its test leads;
 *   the learning  the person's edit, with the customer taken out.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-email.php
 */

/** A person as the shared stand-in gives them, with the address on their account. */
function get_userdata( $uid ) {
	$uid = (int) $uid;
	return isset( $GLOBALS['zdz_test_user_roles'][ $uid ] ) ? (object) array( 'ID' => $uid, 'roles' => $GLOBALS['zdz_test_user_roles'][ $uid ], 'display_name' => (string) $GLOBALS['zdz_test_user_names'][ $uid ], 'user_login' => 'user' . $uid, 'user_email' => 'user' . $uid . '@example.com' ) : false;
}
require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';

class ZDZ_Privacy_View {
	public static $admin = 1;
	public static function is_on( $uid ) { return 30 === (int) $uid; }
	public static function dm_partner() { return self::$admin; }
}
class ZL_Privacy_View {
	public static function on( $uid ) { return 30 === (int) $uid; }
	public static function pair_ok( $who, $uid ) { return 1 === (int) $who; }
	public static function text( $s, $names ) { return $s; }
	public static function batch_names( $id ) { return array(); }
	public static function prime_names( $ids ) {}
}
class ZDZ_Core_Settings {
	public static function get_user_phone( $uid ) { return 2 === (int) $uid ? '555-555-0142' : '555-555-0100'; }
	public static function get_company_phone() { return '555-555-0100'; }
	public static function get_user_email_name( $uid ) { return ''; }
}

leads_harness_load( array(
	'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php', 'class-zl-poe-client.php', 'class-zl-nutshell-writeback.php',
	'class-zl-lead-groups.php', 'class-zl-lead-calls.php', 'class-zl-lead-recovery.php', 'class-zl-email-words.php', 'class-zl-email-learning.php', 'class-zl-no-email.php', 'class-zl-lead-email.php', 'class-zl-dashboard.php',
) );
global $wpdb;
const LEPV_NOW = 1781542800;   // 2026-06-15 17:00:00 UTC
ZL_Lead_Groups::$now    = LEPV_NOW;
ZL_Lead_Groups::$kicker = function () {};
leads_person( 1, 'Alex Sample', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );
leads_person( 2, 'Jordan Sample', 'zdz_sales' );
leads_person( 3, 'Riley Sample', 'zdz_sales' );
leads_person( 5, 'Blake Sample', 'zdz_mfg' );                                                   // cannot see contact details
leads_person( 9, 'Front counter', 'zdz_general' );                                             // the shared device
leads_person( 30, 'Assistant', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );   // a Privacy View account
update_option( 'zdz_business_profile', array( 'identity' => array( 'trading_name' => 'Example Co', 'industry' => 'garden benches' ), 'contact' => array( 'address' => array( 'locality' => 'Springfield' ) ) ) );

/* ── the made-up Ai, clock, mailbox and CRM ── */
$asked  = array();   // what the Ai was asked
$queue  = array();   // its answers, in order
$clock  = 1000.0;
$sent   = array();   // what went out by the mailbox
$answer = array( 'ok' => true );
$learnt = array();
ZL_Email_Words::$clock = function () use ( &$clock ) { return $clock; };
$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
$n = 0;
$mail = function ( $i ) { return array( 'subject' => "Your benches, note {$i}", 'body' => "Hi Casey,\n\nLine {$i} about the benches we built last summer.\n\nGlad to help again, whenever it suits you ({$i}).\n\nJordan\n555-555-0142" ); };
ZL_Email_Words::$llm = function ( $role, $request, $context ) use ( &$asked, &$queue, &$n, $mail ) {
	$asked[] = array( $role, $request, $context );
	$n++;
	$a = $queue ? array_shift( $queue ) : $mail( $n );
	return is_callable( $a ) ? $a() : ( is_array( $a ) && isset( $a['subject'] ) ? array( 'json' => $a, 'text' => '', 'model' => 'model-x' ) : $a );
};
$voice = array( 'success' => true, 'voice' => 'THE HOUSE VOICE', 'voice_state' => 'full', 'rules' => array( 'Never use the word great.' ), 'examples' => array( array( 'subject' => 'Your $450 repair', 'body' => "Hi Sam,\nThe repair was \$450.00 and it holds." ) ), 'first_name' => 'Jordan', 'learning' => true );
ZL_Email_Words::$invoker = function ( $verb, $args ) use ( &$voice, &$verbs ) { $verbs[] = array( $verb, $args ); return $voice; };
$inbox = function () use ( &$sent, &$answer ) {
	remove_all_filters( 'zib_app_send' );
	remove_all_filters( 'zib_compose_plan' );
	add_filter( 'zib_app_send', function ( $prev, $uid, $req ) use ( &$sent, &$answer ) { $sent[] = array( $uid, $req ); return is_callable( $answer ) ? $answer() : $answer; }, 10, 3 );
	add_filter( 'zib_compose_plan', function ( $prev, $uid, $req ) { return 3 === $uid ? array( 'ok' => false, 'reason' => 'not-connected' ) : array( 'ok' => true, 'docs' => array() ); }, 10, 3 );
};
$inbox();
$crm = array();      // address => true / false / null
$crm_asked = array();
ZL_No_Email::$crm = function ( $addr ) use ( &$crm, &$crm_asked ) { $crm_asked[] = $addr; return array_key_exists( $addr, $crm ) ? $crm[ $addr ] : false; };
add_filter( 'zana_style_app_edit', function ( $prev, $uid, $edit ) use ( &$learnt ) { $learnt[] = array( $uid, $edit ); return 'recorded'; }, 10, 3 );

$draft = function ( $uid, $lead, $more = array() ) { return leads_call( array( 'ZL_Lead_Email', 'ajax_draft_email' ), $uid, array( 'lead_id' => (string) $lead ) + $more ); };
$send  = function ( $uid, $lead, $id, $more = array() ) { return leads_call( array( 'ZL_Lead_Email', 'ajax_send_lead_email' ), $uid, $more + array( 'lead_id' => (string) $lead, 'draft_id' => (string) $id, 'subject' => 'Your benches', 'body' => "Hi Casey,\n\nThe benches." ) ); };
$log   = function ( $uid, $lead, $id, $more = array() ) { return leads_call( array( 'ZL_Lead_Email', 'ajax_log_email' ), $uid, $more + array( 'lead_id' => (string) $lead, 'draft_id' => (string) $id ) ); };
$row   = function ( $id ) { return leads_row( 'zl_lead_emails', $id ); };
$words = function ( Leads_Reply $r ) { return is_array( $r->data ) ? ( $r->data['message'] ?? $r->data ) : $r->data; };
$group = function ( array $leads, array $more = array() ) { return leads_search( $more + array( 'filed_at' => '2026-06-01 10:00:00', 'filed_by' => 1, 'owner_user_id' => 2, 'premise' => 'Benches · Springfield · $2,000+', 'product_filter' => 'benches' ), $leads ); };
$bought = wp_json_encode( array( array( 'name' => 'Location: 1450 Oak St', 'date' => '2025-07-01' ), array( 'name' => 'Garden bench 12x24 $1,000.00', 'date' => '2025-06-20' ), array( 'name' => 'Bench base', 'date' => '2024-03-02' ), array( 'name' => 'Sales tax', 'date' => '2025-06-20' ) ) );
$mine   = array( 'assigned_user_id' => 2, 'purchase_history' => $bought, 'purchase_summary' => 'Garden bench and base, $1,000.00', 'city' => 'Springfield, XX 12345', 'last_name' => 'Example', 'phone' => '555-555-0177', 'organization' => '' );

/* ── the tables ── */
$cols = function ( $t ) use ( $wpdb ) { return array_column( $wpdb->pdo->query( "PRAGMA table_info(wp_{$t})" )->fetchAll( PDO::FETCH_ASSOC ), 'name' ); };
same( array( 'id', 'lead_id', 'batch_id', 'user_id', 'state', 'via', 'subject', 'body', 'edited', 'model', 'to_addr', 'created_at', 'sent_at' ), $cols( 'zl_lead_emails' ), 'an install makes the emails\' table' );
same( array( 'id', 'addr', 'added_at', 'added_by' ), $cols( 'zl_no_email' ), 'and the list of those who asked for none' );
$wpdb->pdo->query( 'DROP TABLE wp_zl_lead_emails' );
$wpdb->pdo->query( 'DROP TABLE wp_zl_no_email' );
update_option( 'zl_db_version', '2.12.0' );
zl_maybe_upgrade();
ok( $cols( 'zl_lead_emails' ) && $cols( 'zl_no_email' ) && ZL_DB_VERSION === get_option( 'zl_db_version' ), 'an in-place update makes them too, then stamps the version' );

/* ── who may ── */
list( $bid, $L ) = $group( array( $mine, $mine, array( 'email' => 'not an address' ) + $mine, array( 'assigned_user_id' => 3 ) + $mine, array( 'contact_status' => 'dropped' ) + $mine, array( 'assigned_user_id' => 5 ) + $mine ) );
same( array( 'bad nonce', 403 ), array( $draft( 2, $L[0], array( 'nonce' => 'x' ) )->data, $draft( 2, $L[0], array( 'nonce' => 'x' ) )->status ), 'no nonce, no draft' );
same( 'Not available on the shared device.', $draft( 9, $L[0] )->data, 'never on the shared device' );
same( 'You can only act on leads assigned to you.', $draft( 2, $L[3] )->data, 'only one\'s own leads' );
same( 'Lead not found', $draft( 1, $L[4] )->data, 'a lead nobody picked is not there' );
same( 'This lead has no email address.', $draft( 2, $L[2] )->data, 'a lead with no address' );
same( 'You cannot see this lead\'s contact details, so you cannot email them from here.', $draft( 5, $L[5] )->data, 'someone who may not see its address' );
list( , $R ) = leads_search( array( 'status' => 'running' ), array( $mine ) );
same( 'This search is still running. Work its leads once it has finished.', $draft( 1, $R[0] )->data, 'a search that is still running' );
same( array( 'That could not be read. Try again.', 0 ), array( $draft( 2, $L[0], array( 'again' => 'yes' ) )->data, count( $asked ) ), 'a malformed request; and the Ai was asked nothing by any of these' );
same( false, leads_call( array( 'ZL_Lead_Email', 'ajax_draft_email' ), 2, array( 'lead_id' => $L[0] . 'x' ) )->ok, 'a malformed number is refused' );

/* ── a draft ── */
$r = $draft( 2, $L[0] );
same( array( true, 'Your benches, note 1', 'Casey Example <c' . ( $bid * 100 ) . '@example.com>', true, true, false, null, 'full', 1, true ), array( $r->ok, $r->data['subject'], $r->data['to_label'], $r->data['send']['ready'], $r->data['mail_app'], $r->data['read_only'], $r->data['heads_up'], $r->data['voice_state'], $r->data['rules_used'], $r->data['learns'] ), 'a draft, and all the card needs' );
$d1 = $r->data['draft_id'];
same( array( '2', 'draft', 'model-x', '', null ), array_values( array_intersect_key( $row( $d1 ), array( 'state' => 1, 'user_id' => 1, 'model' => 1, 'to_addr' => 1, 'sent_at' => 1 ) ) ), 'kept as this person\'s draft' );
list( $role, $req, $ctx ) = $asked[0];
same( array( 'write', 'leads', 2, 1050, 'THE HOUSE VOICE', true, false ), array( $role, $ctx['caller'], $ctx['user_id'], $ctx['deadline'], $req['system_prefix'], $req['system_prefix_company'], $req['web'] ), 'one question to the Ai router, in the business\'s voice, within the request\'s time' );
same( array( array( 'writing.voice_for', array( 'topic' => 'Benches · Springfield · $2,000+', 'audience' => 'customer' ) ) ), array_slice( $verbs, 0, 1 ), 'the voice is asked for what the group is about' );
$told = $req['messages'][0]['content'];
same( "Write the e-mail for this customer.\n\nCustomer first name: Casey\nTown: Springfield\nWhat they bought: Garden bench and base\nPurchase lines (newest first):\n- 2025-06-20: Garden bench 12x24\n- 2024-03-02: Bench base\nLast purchase: 2025-07-01 (about 11 months ago)\nWhy this customer is in the list: Benches · Springfield; search: benches\nSign as: Jordan / 555-555-0142", $told, 'this customer\'s facts and nothing more: no amount, no address, no last name, no phone or email of theirs' );
$all = $req['system'] . $told;
ok( ! preg_match( '/\$|1,000|450|Example <|c' . ( $bid * 100 ) . '|0177|Oak St/', $all ), 'nothing of theirs anywhere in what the Ai reads, and no amount in the person\'s own examples' );
ok( false !== strpos( $req['system'], 'Jordan at Example Co (garden benches, Springfield)' ) && false !== strpos( $req['system'], "- Never use the word great." ) && false !== strpos( $req['system'], '<<<EXAMPLE 1 (data, voice only)' ), 'who writes, for whom, the person\'s rules, and their own emails marked as data' );

/* a gap, a code, a wrong shape: once more, then no draft */
$gap = array( 'subject' => 'Hello', 'body' => "Hi Casey,\n\nWe built your bench in [month].\n\nJordan" );
$queue = array( $gap, $mail( 'g' ) );
$r = $draft( 2, $L[1] );
ok( $r->ok && 'Your benches, note g' === $r->data['subject'] && false !== strpos( end( $asked )[1]['messages'][0]['content'], 'Your last answer left a [bracketed] gap.' ), 'a gap the writer left is asked for again' );
foreach ( array( array( 'subject' => 'Hello', 'body' => 'Hi ⟦c:9⟧, the bench.' ), array( 'subject' => 'Hello', 'body' => "Hi a customer,\n\nThe bench." ), array( 'subject' => '', 'body' => 'x' ), new WP_Error( 'zdz_llm_bad_json', 'no' ), array( 'text' => 'not json' ) ) as $i => $bad ) {
	$queue = array( $bad, $bad );
	$r     = $draft( 2, $L[1] );
	same( array( false, 'The draft came back incomplete. Try again.', true ), array( $r->ok, $r->data['message'], $r->data['fallback'] ), 'a draft that stays incomplete is never shown (' . $i . '); the plain email is offered' );
}
$queue = array( $gap );
$clock = 1045.0;
$before = count( $asked );
same( array( false, 1 ), array( $draft( 2, $L[1] )->ok, count( $asked ) - $before ), 'with too little time left it is not asked again' );
$clock = 1000.0;
foreach ( array( array( new WP_Error( 'zdz_llm_time', 'x' ), 'The Ai is busy or did not answer in time. Try again in a minute.' ), array( new WP_Error( 'zdz_llm_month', 'This month\'s Ai budget is used up.' ), 'This month\'s Ai budget is used up.' ), array( new WP_Error( 'other', 'raw words' ), 'The Ai could not write a draft just now. Try again.' ), array( function () { throw new RuntimeException( 'raw' ); }, 'The Ai could not write a draft just now. Try again.' ) ) as $c ) {
	$queue = array( $c[0] );
	same( $c[1], $draft( 2, $L[1] )->data['message'], 'a failure in words: ' . $c[1] );
}

/* the day's limit */
$count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zl_lead_emails WHERE user_id = 2' );
ok( $count >= 12, 'every one of them counts in the day, whatever became of it', $count );
for ( ; $count < 49; $count++ ) {
	$wpdb->insert( 'wp_zl_lead_emails', array( 'lead_id' => 1, 'batch_id' => 0, 'user_id' => 2, 'state' => 'failed', 'subject' => '', 'body' => '', 'model' => '', 'created_at' => '2026-06-15 01:00:00' ) );
}
same( true, $draft( 2, $L[1] )->ok, 'the fiftieth' );
$before = count( $asked );
$r      = $draft( 2, $L[1] );
same( array( 'Today\'s 50 drafts are written. More tomorrow.', true, 0 ), array( $r->data['message'], $r->data['fallback'], count( $asked ) - $before ), 'and no more: the Ai is not asked' );
same( 50, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zl_lead_emails WHERE user_id = 2' ), 'nor is a row left behind' );
ZL_Lead_Groups::$now = LEPV_NOW + 86400;
same( true, $draft( 2, $L[1] )->ok, 'tomorrow is another day' );
ZL_Lead_Groups::$now = LEPV_NOW;
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
ZL_Email_Words::$llm = null;
same( array( false, true ), array( $draft( 2, $L[0] )->ok, $draft( 2, $L[0] )->data['fallback'] ), 'a site with no Ai: no draft, and the plain email is offered' );
ZL_Email_Words::$llm = function ( $role, $request, $context ) use ( &$asked, &$queue, &$n, $mail ) {
	$asked[] = array( $role, $request, $context );
	$n++;
	$a = $queue ? array_shift( $queue ) : $mail( $n );
	return is_callable( $a ) ? $a() : ( is_array( $a ) && isset( $a['subject'] ) ? array( 'json' => $a, 'text' => '', 'model' => 'model-x' ) : $a );
};

/* ── never alike ── */
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
list( , $A ) = $group( array( array( 'first_name' => 'Morgan' ) + $mine, array( 'first_name' => 'Robin' ) + $mine, $mine ) );
$same = array( 'subject' => 'Your benches, Morgan', 'body' => "Hi Morgan,\n\nWe built your benches last summer.\n\nGlad to help again.\n\nJordan" );
$queue = array( $same );
ok( $draft( 2, $A[0] )->ok, 'the first of a group' );
$queue = array( array( 'subject' => 'Your benches, Robin' ) + $same, $mail( 'other' ) );
$r = $draft( 2, $A[1] );
same( array( 'Your benches, note other', array( 'compared' => 1, 'retried' => true, 'close' => false ) ), array( $r->data['subject'], $r->data['unique'] ), 'the same subject with another name is asked for once more' );
ok( false !== strpos( end( $asked )[1]['messages'][0]['content'], '- Subject: "Your benches, (name)" / Opening: "We built your benches last summer."' ), 'told what to stay away from, without the other customer\'s name' );
$queue = array( array( 'body' => str_replace( 'Morgan', 'Casey', $same['body'] ), 'subject' => 'Another subject' ), array( 'body' => str_replace( 'Morgan', 'Casey', $same['body'] ), 'subject' => 'A third subject' ) );
$r = $draft( 2, $A[2] );
same( array( true, 'A third subject', true, true ), array( $r->ok, $r->data['subject'], $r->data['unique']['retried'], $r->data['unique']['close'] ), 'still too close: kept, and said' );
$clock = 1030.0;
$queue = array( array( 'subject' => 'Your benches, Casey' ) + $same );
$r = $draft( 2, $A[2] );
same( array( false, true ), array( $r->data['unique']['retried'], $r->data['unique']['close'] ), 'with too little time for another try it is said at once' );
$clock = 1000.0;
$queue = array( $mail( 'again' ) );
$draft( 2, $A[2], array( 'again' => '1' ) );
ok( false !== strpos( end( $asked )[1]['messages'][0]['content'], 'Write a clearly different subject' ), 'Try another stays away from this lead\'s own earlier ones' );

/* ── the press ── */
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
$wpdb->query( 'DELETE FROM wp_zl_lead_events' );
list( $bid, $L ) = $group( array( $mine, $mine, $mine, $mine, $mine ) );
$addr = function ( $i ) use ( &$bid ) { return 'c' . ( $bid * 100 + $i ) . '@example.com'; };
$d1 = $draft( 2, $L[0] )->data['draft_id'];
$d2 = $draft( 2, $L[0] )->data['draft_id'];
foreach ( array( array( array( 'subject' => ' ' ), 'Write a subject and a message first.' ), array( array( 'body' => "\n" ), 'Write a subject and a message first.' ), array( array( 'subject' => str_repeat( 'x', 201 ) ), 'The subject is at most 200 characters and the message at most 10,000.' ), array( array( 'body' => str_repeat( 'y', 10001 ) ), 'The subject is at most 200 characters and the message at most 10,000.' ), array( array( 'body' => 'We did [the work].' ), 'Fill in or take out the [bracketed] part before sending.' ), array( array( 'body' => 'Hi ⟦c:1⟧' ), 'The draft still holds a hidden code. Try another.' ) ) as $c ) {
	same( $c[1], $send( 2, $L[0], $d1, $c[0] )->data, 'not sent: ' . $c[1] );
}
same( array( 'That draft is not one you can send.', 'That draft is not one you can send.', 'That draft is not one you can send.', 'That number could not be read.' ), array( $send( 1, $L[0], $d1 )->data, $send( 2, $L[1], $d1 )->data, $send( 2, $L[0], 99999 )->data, $send( 2, $L[0], '1x' )->data ), 'nor a colleague\'s draft, another lead\'s, or one that is not there' );
same( array( array(), 'draft' ), array( $sent, $row( $d1 )['state'] ), 'and nothing went' );
$r = $send( 2, $L[0], $d1, array( 'to' => 'someone@example.org', 'email' => 'someone@example.org', 'subject' => 'Your benches, a year on' ) );
same( array( true, 'inbox', true, 'contacted' ), array( $r->data['sent'], $r->data['via'], $r->data['edited'], $r->data['lead']['contact_status'] ), 'sent' );
same( array( array( 2, array( 'app' => 'leads', 'to' => $addr( 0 ), 'subject' => 'Your benches, a year on', 'body' => "Hi Casey,\n\nThe benches." ) ) ), $sent, 'once, from their own mailbox, to the address the database holds: never one from the request' );
same( array( 'sent', 'inbox', $addr( 0 ), '1', 'Your benches, a year on', '2026-06-15 17:00:00' ), array( $row( $d1 )['state'], $row( $d1 )['via'], $row( $d1 )['to_addr'], $row( $d1 )['edited'], $row( $d1 )['subject'], $row( $d1 )['sent_at'] ), 'and kept as it went' );
same( 'failed', $row( $d2 )['state'], 'its other draft can no longer be sent' );
same( array( array( 'message' => 'That email was already sent.', 'closed' => true ), array( 'message' => 'That draft can no longer be sent. Press Email to write a new one.', 'closed' => true ), 1 ), array( $send( 2, $L[0], $d1 )->data, $send( 2, $L[0], $d2 )->data, count( $sent ) ), 'not twice, and the card is told to let go of it' );
$ev = leads_events( $L[0] );
same( array( array( 'emailed', 'Emailed by Jordan Sample from their mailbox: Your benches, a year on', '2', 'queued' ) ), array_map( function ( $e ) { return array( $e['kind'], $e['detail'], $e['actor_id'], $e['ns_state'] ); }, $ev ), 'one line in the trail: the subject, never the body' );

/* two presses at once: the row is claimed by one update */
$d = $draft( 2, $L[1] )->data['draft_id'];
/** Something another request does while this one is at work: its answer never becomes this one's. */
$meanwhile = function ( callable $do ) { $me = $GLOBALS['zdz_test_current_user']; $f = $GLOBALS['leads_first']; $post = $_POST; $r = $do(); $GLOBALS['zdz_test_current_user'] = $me; $GLOBALS['leads_first'] = $f; $_POST = $post; return $r; };
$answer = function () use ( &$twice, $meanwhile, $send, $L, $d ) { $twice = $meanwhile( function () use ( $send, $L, $d ) { return $send( 2, $L[1], $d ); } ); return array( 'ok' => true ); };
$sent = array();
$r = $send( 2, $L[1], $d );
same( array( true, 'That email is already on its way.', 1 ), array( $r->ok, $words( $twice ), count( $sent ) ), 'a second press while the first is sending loses' );
$answer = array( 'ok' => true );

/* nothing went: a draft again */
$d = $draft( 2, $L[2] )->data['draft_id'];
foreach ( array( 'busy', 'denied', 'reconnect', 'a-new-reason' ) as $why ) {
	$answer = array( 'ok' => false, 'reason' => $why );
	$r      = $send( 2, $L[2], $d );
	same( array( false, 'draft', null ), array( $r->ok, $row( $d )['state'], $row( $d )['sent_at'] ), 'refused (' . $why . '): a draft again, and it can be sent' );
}
remove_all_filters( 'zib_app_send' );
same( array( 'Sending from here is not available on this site. Use Open in Mail.', 'draft' ), array( $send( 2, $L[2], $d )->data, $row( $d )['state'] ), 'a site without the Email app' );
same( array( false, 'Sending from here is not available on this site. Use Open in Mail.' ), array_values( array_intersect_key( $draft( 2, $L[2] )->data['send'], array( 'ready' => 1, 'why' => 1 ) ) ), 'said when the draft is drawn, too' );
$inbox();
same( array( false, 'Connect your email in the Email app to send from here. Open in Mail works now.' ), ( function () use ( $draft, $group, $mine ) { list( , $x ) = $group( array( array( 'assigned_user_id' => 3 ) + $mine ) ); $s = $draft( 3, $x[0] )->data['send']; return array( $s['ready'], $s['why'] ); } )(), 'as is a mailbox that is not connected' );

/* it may have gone: never sent again by itself */
$sent = array();
foreach ( array( array( 'ok' => false, 'reason' => 'unsure' ), 'odd', function () { throw new RuntimeException( 'cut off' ); } ) as $i => $a ) {
	list( , $U ) = $group( array( $mine ) );
	$answer = $a;
	$u = $draft( 2, $U[0] )->data['draft_id'];
	$r = $send( 2, $U[0], $u );
	same( array( false, 'It may have gone. Check your Sent folder before sending again.', true, $u, 'unsure' ), array( $r->ok, $r->data['message'], $r->data['unsure'], $r->data['draft_id'], $row( $u )['state'] ), 'no clear answer: it may have gone (' . $i . ')' );
	$answer = array( 'ok' => true );
	same( array( true, $i + 1 ), array( $send( 2, $U[0], $u )->data['unsure'], count( $sent ) ), 'and it is not sent again' );
	same( 'pending', leads_row( 'zl_leads', $U[0] )['contact_status'], 'nor called contacted' );
}
$r = $draft( 2, $U[0] );
same( array( true, true ), array( $r->ok, $r->data['heads_up']['hold'] ), 'a new draft may be written, but Open in Mail waits too' );
$r2 = $send( 2, $U[0], $r->data['draft_id'] );
same( array( true, $u, 'draft', 3 ), array( $r2->data['unsure'], $r2->data['draft_id'], $row( $r->data['draft_id'] )['state'], count( $sent ) ), 'and it cannot go beside the one that may have gone' );
same( array( false, 'failed' ), array( $log( 2, $U[0], $u, array( 'went' => '0' ) )->data['went'], $row( $u )['state'] ), 'the person says it did not go' );
same( true, $send( 2, $U[0], $r->data['draft_id'] )->ok, 'then the new one may' );
$answer = array( 'ok' => false, 'reason' => 'unsure' );
$d = $draft( 2, $L[3] )->data['draft_id'];
$send( 2, $L[3], $d, array( 'subject' => 'The words that went' ) );
$answer = array( 'ok' => true );
same( array( 'That draft is not one you can send.', 'unsure' ), array( ( function () use ( $log, $wpdb, $L, $d ) { $wpdb->query( "UPDATE wp_zl_leads SET assigned_user_id = 3 WHERE id = {$L[3]}" ); return $log( 3, $L[3], $d )->data; } )(), $row( $d )['state'] ), 'only its sender says it went from their own mail app' );
$r = $log( 3, $L[3], $d, array( 'went' => '1' ) );
same( array( true, 'sent', 'Emailed by Jordan Sample from their mailbox: The words that went' ), array( $r->data['went'], $row( $d )['state'], leads_events( $L[3] )[0]['detail'] ), 'whoever has the lead now may say it did go: it is its sender\'s email' );
same( 'That email was already sent.', $log( 3, $L[3], $d, array( 'went' => '1' ) )->data['message'], 'once' );

/* a request that died while sending */
$d = $draft( 2, $L[4] )->data['draft_id'];
$wpdb->query( "UPDATE wp_zl_lead_emails SET state = 'sending', sent_at = '2026-06-15 16:58:00', to_addr = '" . $addr( 4 ) . "' WHERE id = {$d}" );
$x = $draft( 2, $L[4] );
same( array( 'Another email to this customer is going out right now. Try again in a minute.', true ), array( $x->data['heads_up']['message'], $x->data['heads_up']['hold'] ), 'one that is going out' );
same( array( 'Another email to this customer is going out right now. Try again in a minute.', false ), array( $words( $send( 2, $L[4], $x->data['draft_id'] ) ), isset( $send( 2, $L[4], $x->data['draft_id'] )->data['unsure'] ) ), 'holds the next one, which did not go' );
ZL_Lead_Groups::$now = LEPV_NOW + 400;
same( array( true, $d ), array( $send( 2, $L[4], $x->data['draft_id'] )->data['unsure'], $send( 2, $L[4], $x->data['draft_id'] )->data['draft_id'] ), 'after five minutes it may have gone' );
same( 'sent', ( function () use ( $log, $L, $d, $row ) { $log( 2, $L[4], $d, array( 'went' => '1' ) ); return $row( $d )['state']; } )(), 'and can be settled' );
ZL_Lead_Groups::$now = LEPV_NOW;

/* ── one a day for one customer, whichever lead it went from ── */
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
list( , $one ) = $group( array( array( 'email' => 'Sample@Example.com' ) + $mine ) );
list( , $two ) = $group( array( array( 'email' => 'sample@example.com' ) + $mine ) );
$a = $draft( 2, $one[0] )->data['draft_id'];
$sent = array();
$send( 2, $one[0], $a );
ZL_Lead_Groups::$now = LEPV_NOW + 3600;
$b = $draft( 2, $two[0] );
same( array( 'This customer was emailed less than a day ago (Jun 15, 2026 5:00 pm). Send another only if you mean to.', false ), array_values( $b->data['heads_up'] ), 'the same address on another lead: said when the draft is drawn' );
$b = $b->data['draft_id'];
$r = $send( 2, $two[0], $b );
same( array( true, $a, 'draft', 1 ), array( $r->data['recent'], $r->data['recent_id'], $row( $b )['state'], count( $sent ) ), 'and it stops the press' );
same( array( true, true ), array( $send( 2, $two[0], $b, array( 'resend' => '1' ) )->data['recent'], $send( 2, $two[0], $b, array( 'resend' => '1', 'resend_after' => (string) ( $a + 50 ) ) )->data['recent'] ), 'saying so stands only for exactly the email they were told of' );
same( array( true, 2 ), array( $send( 2, $two[0], $b, array( 'resend' => '1', 'resend_after' => (string) $a ) )->ok, count( $sent ) ), 'then another goes' );
$c = $draft( 2, $one[0] )->data['draft_id'];
same( $b, $send( 2, $one[0], $c, array( 'resend' => '1', 'resend_after' => (string) $a ) )->data['recent_id'], 'a newer one is told of again' );
ZL_Lead_Groups::$now = LEPV_NOW + 3600 + 86401;
same( true, $send( 2, $one[0], $c )->ok, 'a day later it needs no saying' );
ZL_Lead_Groups::$now = LEPV_NOW;
$wpdb->fail = function ( $sql ) { return false !== strpos( $sql, 'l.id AS live' ); };
$d = $draft( 2, $L[2] );
same( true, $d->data['heads_up']['hold'], 'earlier emails that cannot be read are not "none"' );
same( array( 'This customer\'s earlier emails could not be read. Try again in a minute.', 'draft' ), array( $words( $send( 2, $L[2], $d->data['draft_id'] ) ), $row( $d->data['draft_id'] )['state'] ), 'and nothing goes' );
$wpdb->fail = null;

/* ── who asked for none ── */
$no = function ( $uid, $lead, $on ) { return leads_call( array( 'ZL_No_Email', 'ajax_no_email' ), $uid, array( 'lead_id' => (string) $lead, 'on' => $on ) ); };
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
$wpdb->query( 'DELETE FROM wp_zl_lead_events' );
list( , $N ) = $group( array( array( 'email' => 'Stop@Example.com' ) + $mine, array( 'email' => 'tagged@example.com' ) + $mine, array( 'email' => 'silent@example.com' ) + $mine ) );
list( , $M ) = $group( array( array( 'email' => 'stop@example.com', 'assigned_user_id' => 3 ) + $mine ) );
$d = $draft( 2, $N[0] )->data['draft_id'];
same( array( 'Say whether they may be emailed.', 'You can only act on leads assigned to you.', 'Not available on the shared device.' ), array( $no( 2, $N[0], 'maybe' )->data, $no( 3, $N[0], '1' )->data, $no( 9, $N[0], '1' )->data ), 'whose lead it is may say so' );
same( array( 'lead_id' => $N[0], 'no_email' => 1, 'no_email_undo' => 1 ), $no( 2, $N[0], '1' )->data, 'they asked not to be emailed' );
$sent = array();
$r    = $send( 2, $N[0], $d );
same( array( 'This customer asked not to be emailed.', true, 'draft', array() ), array( $r->data['message'], $r->data['no_email'], $row( $d )['state'], $sent ), 'a draft from before is not sent' );
$before = count( $asked );
$r      = $draft( 3, $M[0] );
same( array( 'This customer asked not to be emailed.', true, false, 0 ), array( $r->data['message'], $r->data['no_email'], isset( $r->data['fallback'] ), count( $asked ) - $before ), 'nor is one written for the same address on a colleague\'s lead, or the plain one offered' );
same( array( 'Asked not to be emailed (noted by Jordan Sample)' ), array_column( leads_events( $N[0] ), 'detail' ), 'one line in the trail' );
$no( 2, $N[0], '1' );
same( 1, count( leads_events( $N[0] ) ), 'and one only' );
$D    = new ZL_Dashboard();
$list = leads_call( array( 'ZL_Lead_Groups', 'ajax_group_leads' ), 3, array( 'group_id' => (string) leads_row( 'zl_leads', $M[0] )['batch_id'] ) )->data['leads'];
same( array( array( 1, 0 ) ), array_map( function ( $l ) { return array( $l['no_email'], $l['no_email_undo'] ); }, $list ), 'every list of leads says so' );
$count = function () use ( $D, $wpdb ) { return array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_zl_leads WHERE contact_status = 'pending' AND email <> '' AND LOWER(email) <> 'stop@example.com'" ), leads_call( array( $D, 'ajax_widget_summary' ), 1 )->data['ready_to_email'] ); };
same( ...array_merge( $count(), array( 'and they are not counted as ready to email' ) ) );
same( array( 1, 0, 0 ), array_map( function ( $l ) { return $l['no_email']; }, leads_call( array( $D, 'ajax_get_batch_leads' ), 1, array( 'batch_id' => (string) leads_row( 'zl_leads', $N[0] )['batch_id'] ) )->data['leads'] ), 'for the leads it is true of' );
same( 'Only Jordan Sample or a lead admin can change that.', $no( 3, $M[0], '0' )->data, 'a colleague cannot take it back' );
same( array( 0, true ), array( $no( 1, $M[0], '0' )->data['no_email'], $draft( 3, $M[0] )->ok ), 'a lead admin can' );
$crm['tagged@example.com'] = true;
$r = $draft( 2, $N[1] );
same( array( 'This customer is marked "Do Not Email" in the CRM.', true ), array( $r->data['message'], $r->data['no_email'] ), 'the CRM may say so too' );
$crm_asked = array();
$draft( 2, $N[1] );
same( array(), $crm_asked, 'and is not asked again for a while' );
$crm['silent@example.com'] = null;
$r = $draft( 2, $N[2] );
same( array( true, 'It could not be checked whether this customer asked not to be emailed. Try again in a minute.', false ), array( $r->ok, $r->data['heads_up']['message'], $r->data['heads_up']['hold'] ), 'a CRM that cannot say: the draft is shown with a warning' );
$sent = array();
$r2   = $send( 2, $N[2], $r->data['draft_id'] );
same( array( 'It could not be checked whether this customer asked not to be emailed. Try again in a minute.', false, 'draft', array() ), array( $r2->data['message'], $r2->data['no_email'], $row( $r->data['draft_id'] )['state'], $sent ), 'and nothing is sent until it can' );
$crm['silent@example.com'] = false;
same( true, $send( 2, $N[2], $r->data['draft_id'] )->ok, 'then it goes' );
update_option( 'zl_no_email_tag', '' );
$crm_asked = array();
same( array( true, array() ), array( $draft( 2, $N[1] )->ok, $crm_asked ), 'a business with no such tag: the CRM is not asked' );
delete_option( 'zl_no_email_tag' );
$wpdb->fail = function ( $sql ) { return false !== strpos( $sql, 'zl_no_email' ); };
same( array( true, false ), array( $draft( 2, $L[2] )->ok, $send( 2, $L[2], $draft( 2, $L[2] )->data['draft_id'] )->ok ), 'a list that cannot be read stops the sending' );
$wpdb->fail = null;
/* pressed while the five seconds ran */
$d = $draft( 2, $N[0] )->data['draft_id'];
ZL_No_Email::$crm = function ( $addr ) use ( $wpdb ) { $wpdb->query( "INSERT INTO wp_zl_no_email (addr, added_at, added_by) VALUES ('{$addr}', '2026-06-15 17:00:00', 1)" ); return false; };
delete_transient( 'zl_no_email_' . md5( 'do not email|stop@example.com' ) );
$sent = array();
same( array( 'This customer asked not to be emailed.', 'draft', array() ), array( $words( $send( 2, $N[0], $d ) ), $row( $d )['state'], $sent ), 'asked once more when the email is already claimed' );
ZL_No_Email::$crm = function ( $addr ) { return false; };
/* the CRM's own answer, read */
same( array( array( 7, 8 ), array( 5 ), array() ), array( ZL_No_Email::contact_ids( array( 'contacts' => array( array( 'id' => 7 ), array( 'id' => '8' ), array( 'id' => 0 ) ), 'accounts' => array( array( 'id' => 9 ) ) ) ), ZL_No_Email::contact_ids( array( array( 'id' => 5, 'entityType' => 'Contacts' ), array( 'id' => 6, 'entityType' => 'Accounts' ) ) ), ZL_No_Email::contact_ids( array( 'accounts' => array( array( 'id' => 9 ) ) ) ) ), 'its contacts, never its accounts' );
same( range( 1, 10 ), ZL_No_Email::contact_ids( array_map( function ( $id ) { return array( 'id' => $id ); }, range( 1, 12 ) ) ), 'one address may be on many of them' );
same( array( true, true, false, false ), array( ZL_No_Email::has_tag( array( 'tags' => array( 'VIP', ' do  not EMAIL ' ) ), 'Do Not Email' ), ZL_No_Email::has_tag( array( 'tags' => array( array( 'name' => 'Do Not Email' ) ) ), 'do not email' ), ZL_No_Email::has_tag( array( 'tags' => array( 'Do Not Email List B' ) ), 'Do Not Email' ), ZL_No_Email::has_tag( array(), 'Do Not Email' ) ), 'the tag by its whole name, in any case' );

/* ── Sent it ── */
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
$wpdb->query( 'DELETE FROM wp_zl_lead_events' );
$wpdb->query( 'DELETE FROM wp_zl_no_email' );
$learnt = array();
list( $bid, $L ) = $group( array( $mine, $mine, $mine, $mine ) );
$d = $draft( 2, $L[0] )->data['draft_id'];
$e = $draft( 2, $L[0] )->data['draft_id'];
$r = $log( 2, $L[0], $d, array( 'subject' => 'My own words', 'body' => "Hi Casey,\r\n\r\nMine." ) );
same( array( true, 'mail_app', 'contacted', 'logged', 'My own words', "Hi Casey,\n\nMine.", '1', $addr( 0 ), 'failed' ), array( $r->data['logged'], $r->data['via'], $r->data['lead']['contact_status'], $row( $d )['state'], $row( $d )['subject'], $row( $d )['body'], $row( $d )['edited'], $row( $d )['to_addr'], $row( $e )['state'] ), 'Sent it: kept with the words that went' );
same( 'Emailed by Jordan Sample from their mail app: My own words', leads_events( $L[0] )[0]['detail'], 'one line in the trail' );
same( array( 'That email was already sent.', true ), array( $log( 2, $L[0], $d )->data['message'], $log( 2, $L[0], $e )->ok ), 'once; and a draft that was closed meanwhile can still be said to have gone' );
$d = $draft( 2, $L[1] )->data['draft_id'];
$log( 2, $L[1], $d, array( 'subject' => 'x', 'body' => 'We did [this].' ) );
ok( 0 === strpos( $row( $d )['subject'], 'Your benches' ) && '0' === $row( $d )['edited'], 'words with a gap are not taken: the draft\'s own stand', $row( $d )['subject'] );
same( 'That email has not been sent, so there is nothing to mark.', $log( 2, $L[2], $draft( 2, $L[2] )->data['draft_id'], array( 'went' => '1' ) )->data, 'a draft cannot be settled' );
$plain = array( 'subject' => 'Checking in, Casey' );
same( array( true, 'Say which email went: its subject, at most 200 characters.' ), array( $log( 2, $L[3], 0, $plain )->ok, $log( 2, $L[3], 0 )->data ), 'the plain email, with no draft' );
$t = $wpdb->get_row( "SELECT * FROM wp_zl_lead_emails WHERE model = 'template'", 'ARRAY_A' );
same( array( 'logged', 'mail_app', 'Checking in, Casey', '', $addr( 3 ) ), array( $t['state'], $t['via'], $t['subject'], $t['body'], $t['to_addr'] ), 'is a record too' );
same( array( 'That email was already sent.', '1' ), array( $log( 2, $L[3], 0, $plain )->data, $wpdb->get_var( "SELECT COUNT(*) FROM wp_zl_lead_emails WHERE model = 'template'" ) ), 'one press, one record' );
same( true, $draft( 2, $L[3] )->data['heads_up'] && ! $draft( 2, $L[3] )->data['heads_up']['hold'], 'and it counts in the customer\'s day' );
same( 'That email has not been sent, so there is nothing to mark.', $log( 2, $L[3], 0, array( 'went' => '1' ) + $plain )->data, 'nothing to settle without a draft' );

/* ── the learning ── */
same( 1, count( $learnt ), 'only an edit is learned from: not a draft sent as it was, nor the plain email' );
same( array( 2, 'leads' ), array( $learnt[0][0], $learnt[0][1]['app'] ), 'the person\'s, for this app' );
ok( 0 === strpos( $learnt[0][1]['before'], "Subject: Your benches, note " ) && "Subject: My own words\n\nHi [customer name],\n\nMine." === $learnt[0][1]['after'], 'before and after, with the customer taken out', $learnt[0][1] );
remove_all_filters( 'zana_style_app_edit' );
add_filter( 'zana_style_app_edit', function () { throw new RuntimeException( 'broken' ); }, 10, 3 );
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
$sent = array();
same( array( true, 1 ), array( $send( 2, $L[2], $draft( 2, $L[2] )->data['draft_id'] )->ok, count( $sent ) ), 'a style memory that breaks never touches the email' );
remove_all_filters( 'zana_style_app_edit' );

/* ── a search is deleted ── */
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
$gone = function ( $lead ) use ( $D ) { return leads_call( array( $D, 'ajax_delete_batch' ), 1, array( 'batch_id' => (string) leads_row( 'zl_leads', $lead )['batch_id'] ) )->ok; };
list( , $X ) = $group( array( array( 'email' => 'x0@example.com' ) + $mine, array( 'email' => 'x1@example.com' ) + $mine, array( 'email' => 'x2@example.com' ) + $mine ) );
$d0 = $draft( 2, $X[0] )->data['draft_id'];
$send( 2, $X[0], $d0 );
$d1 = $draft( 2, $X[1] )->data['draft_id'];
$log( 2, $X[2], 0, $plain );
same( true, $gone( $X[0] ), 'a search with emails is deleted' );
same( array( array( 'sent', '', '', '', 'x0@example.com', '2026-06-15 17:00:00' ), array( 'failed', '', '', '', '', null ), array( 'logged', '', '', 'template', 'x2@example.com', '2026-06-15 17:00:00' ) ),
	array_map( function ( $r ) { return array( $r['state'], $r['subject'], $r['body'], $r['model'], $r['to_addr'], $r['sent_at'] ); }, $wpdb->get_results( 'SELECT * FROM wp_zl_lead_emails ORDER BY id', 'ARRAY_A' ) ), 'its emails lose their words and keep who, when and the address' );
list( , $Y ) = $group( array( array( 'email' => 'x0@example.com' ) + $mine ) );
same( $d0, $send( 2, $Y[0], $draft( 2, $Y[0] )->data['draft_id'] )->data['recent_id'], 'so the day still counts for that customer' );
/* while one is going out */
foreach ( array( array( array( 'ok' => true ), 'sent', true ), array( array( 'ok' => false, 'reason' => 'unsure' ), 'unsure', false ), array( array( 'ok' => false, 'reason' => 'busy' ), 'failed', false ) ) as $i => $c ) {
	list( , $Z ) = $group( array( array( 'email' => "z{$i}@example.com" ) + $mine ) );
	$d      = $draft( 2, $Z[0] )->data['draft_id'];
	$answer = function () use ( $meanwhile, $gone, $Z, $c ) { $meanwhile( function () use ( $gone, $Z ) { return $gone( $Z[0] ); } ); return $c[0]; };
	$r      = $send( 2, $Z[0], $d );
	same( array( $c[2], $c[1], '', "z{$i}@example.com" ), array( $r->ok, $row( $d )['state'], $row( $d )['body'], $row( $d )['to_addr'] ), 'deleted while its email goes out: ' . $c[1] . ', without its words, and it counts for the address' );
}
$answer = array( 'ok' => true );
/* while the Ai writes */
list( , $Z ) = $group( array( $mine ) );
$queue = array( function () use ( $meanwhile, $gone, $Z, $mail ) { $meanwhile( function () use ( $gone, $Z ) { return $gone( $Z[0] ); } ); return array( 'json' => $mail( 'late' ), 'model' => 'm' ); } );
$r = $draft( 2, $Z[0] );
same( array( 'That search was deleted.', '0' ), array( $r->data, $wpdb->get_var( "SELECT COUNT(*) FROM wp_zl_lead_emails WHERE body LIKE '%late%'" ) ), 'deleted while the Ai wrote: its words are never written back' );

/* ── filing keeps a lead that was emailed ── */
list( $f, $F ) = leads_search( array( 'created_by' => 1 ), array( $mine, array( 'assigned_user_id' => null ) + $mine, array( 'assigned_user_id' => null ) + $mine ) );
$wpdb->insert( 'wp_zl_lead_emails', array( 'lead_id' => $F[1], 'batch_id' => $f, 'user_id' => 1, 'state' => 'unsure', 'subject' => 's', 'body' => 'b', 'created_at' => '2026-06-15 10:00:00' ) );
same( array( $F[1] ), ZL_Lead_Email::touched_leads( $f ), 'a lead with an email that may have gone' );
ZL_Lead_Groups::file( $f, array( $F[0] ), '', 2, 1 );
same( array( 'pending', 'dropped' ), array( leads_row( 'zl_leads', $F[1] )['contact_status'], leads_row( 'zl_leads', $F[2] )['contact_status'] ), 'is not dropped when others are filed' );

/* ── a Privacy View account ── */
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
$mails = array();
ZL_Lead_Email::$mailer = function ( $to, $s, $b ) use ( &$mails ) { $mails[] = array( $to, $s, $b ); return true; };
$sent = array();
list( $p, $P ) = leads_search( array( 'is_test' => 1, 'pv_test' => 30, 'created_by' => 30, 'filed_at' => '2026-06-01 10:00:00', 'owner_user_id' => 30 ), array_fill( 0, 12, array( 'assigned_user_id' => 30, 'email' => 'real@example.com' ) + $mine ) );
same( 'This account works only with its own test searches.', $draft( 30, $L[0] )->data, 'it writes to nobody\'s lead but its own test\'s' );
$r = $draft( 30, $P[0] );
same( array( true, true, false, 0, false, 1035 ), array( $r->ok, $r->data['read_only'], $r->data['mail_app'], $r->data['rules_used'], $r->data['learns'], end( $asked )[2]['deadline'] ), 'a draft it can only read, in a shorter time' );
same( array( 'ready' => true, 'why' => '', 'label' => 'Send TEST to your administrator' ), $r->data['send'], 'its Send says where it goes' );
$d = $r->data['draft_id'];
$stored = $row( $d );
$r = $send( 30, $P[0], $d, array( 'subject' => 'Other words', 'body' => 'Other words', 'to' => 'real@example.com' ) );
same( array( true, 'test_admin', 'test_sent', '', array() ), array( $r->ok, $r->data['via'], $row( $d )['state'], $row( $d )['to_addr'], $sent ), 'never by a mailbox' );
same( array( array( 'user1@example.com', '[TEST] ' . $stored['subject'], "TEST: written for a test lead by your Privacy View account. Nothing was sent to the customer.\n\n" . $stored['body'] ) ), $mails, 'the stored draft, marked TEST, to its administrator only' );
same( array( 'This test lead was emailed less than a day ago. Try again tomorrow.', 1 ), array( $send( 30, $P[0], $draft( 30, $P[0] )->data['draft_id'] )->data, count( $mails ) ), 'once a day for a lead' );
same( array( 'This is a Privacy View account\'s test search: its emails go only as a TEST from that account.', 'This is a Privacy View account\'s test search: its emails go only as a TEST from that account.' ), array( $log( 30, $P[0], $d )->data, $log( 30, $P[0], 0, $plain )->data ), 'it has no mail app to mark one from' );
$wpdb->query( "UPDATE wp_zl_lead_emails SET created_at = '2026-06-14 10:00:00'" );
for ( $i = 1; $i <= 9; $i++ ) { $send( 30, $P[ $i ], $draft( 30, $P[ $i ] )->data['draft_id'] ); }
$wpdb->query( "UPDATE wp_zl_lead_emails SET created_at = '2026-06-14 10:00:00'" );
same( array( 10, 'At most 10 TEST emails go a day. Try again tomorrow.', 10 ), array( count( $mails ), $send( 30, $P[10], $draft( 30, $P[10] )->data['draft_id'] )->data, count( $mails ) ), 'ten a day' );
$wpdb->query( "UPDATE wp_zl_lead_emails SET created_at = '2026-06-15 10:00:00' WHERE state = 'test_sent'" );
same( 'Today\'s 10 drafts are written. More tomorrow.', $draft( 30, $P[11] )->data, 'as many drafts, said in plain words' );
$wpdb->query( 'DELETE FROM wp_zl_lead_emails' );
$d = $draft( 30, $P[11] )->data['draft_id'];
$wpdb->query( "UPDATE wp_zl_lead_emails SET state = 'sending', sent_at = '2026-06-15 16:30:00' WHERE id = {$d}" );
same( true, $send( 30, $P[11], $d )->ok, 'one left half-sent by a request that died is a draft again: a TEST harms nobody' );
ZDZ_Privacy_View::$admin = 0;
$x = $draft( 30, $P[10] );
same( array( false, 'Your administrator needs an email address before a TEST can go.', 'Your administrator needs an email address before a TEST can go.' ), array( $x->data['send']['ready'], $x->data['send']['why'], $send( 30, $P[10], $x->data['draft_id'] )->data ), 'with no administrator nothing goes' );
ZDZ_Privacy_View::$admin = 1;
$x = $draft( 1, $P[10] );
same( array( true, false, false ), array( $x->ok, $x->data['send']['ready'], $x->data['mail_app'] ), 'a colleague may read a draft for its test lead' );
$sent = array();
same( array( 'This is a Privacy View account\'s test search: its emails go only as a TEST from that account.', array(), false ), array( $send( 1, $P[10], $x->data['draft_id'] )->data, $sent, $log( 1, $P[10], $x->data['draft_id'] )->ok ), 'and never send it' );
same( array( array( 'emailed', 'skip' ) ), array_values( array_unique( array_map( function ( $e ) { return array( $e['kind'], $e['ns_state'] ); }, leads_events( $P[0] ) ), SORT_REGULAR ) ), 'nothing of its tests reaches the CRM' );

leads_harness_done( 'an email to a lead' );
