<?php
/**
 * Leads: lead groups, on a real SQL database.
 *
 *   the tables     an install and an in-place update make the same ones;
 *   filing         the picked leads go to the group's owner, the rest are dropped, work already done keeps its person, a
 *                  customer given out elsewhere is not given out twice, and it all happens or none of it does;
 *   who may        see, file, rename, reassign, close, delete: by who ran it, who has it, a code on the account (never a
 *                  display name), never the shared device, and a Privacy View account only its own test;
 *   the trail      one line per thing that happened, and the group closing and reopening itself;
 *   calls          an outcome, a note, a day to call back;
 *   My next        one item per open group;
 *   the counts     candidates nobody filed and leads nobody picked are not work.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-groups.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';

/** The platform's answer to "is this a Privacy View account" (its own class has its own tests). */
class ZDZ_Privacy_View {
	public static function is_on( $uid ) { return 30 === (int) $uid || 31 === (int) $uid; }
}
/** The app opened to that account, as the app's own class does it when it is there. */
class ZL_Privacy_View {
	public static $open = false;
	public static function on( $uid ) { return self::$open && 30 === (int) $uid; }
	public static function pair_ok( $who, $uid ) { return 1 === (int) $who; }
	public static function text( $s, $names ) { return 'coded(' . $s . ')'; }
	public static function batch_names( $id ) { return array(); }
	public static function prime_names( $ids ) {}
}

leads_harness_load( array(
	'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php', 'class-zl-poe-client.php',
	'class-zl-nutshell-writeback.php', 'class-zl-lead-groups.php', 'class-zl-lead-calls.php', 'class-zl-lead-recovery.php', 'class-zl-dashboard-tile.php', 'class-zl-dashboard.php',
) );
global $wpdb;
$G = 'ZL_Lead_Groups';
$D = new ZL_Dashboard();
ZL_Lead_Groups::$now    = strtotime( '2026-03-10 17:14:00 UTC' );
$kicks                  = 0;
ZL_Lead_Groups::$kicker = function () use ( &$kicks ) { $kicks++; };

leads_person( 1, 'Alex', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );   // a lead admin
leads_person( 2, 'Jordan', 'zdz_sales', array( 'zl_salesperson_code' => 'JB' ) );
leads_person( 3, 'Sam', 'zdz_sales', array( 'zdz_salesperson_initials' => 'SR' ) );
leads_person( 4, 'Riley', 'zdz_sales' );                                                          // no code, no leads
leads_person( 9, 'Front counter', 'zdz_general' );                                                // the shared device
leads_person( 12, 'Morgan', 'zdz_sales', array(), array() );                                      // cannot use the app
leads_person( 30, 'Assistant', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );   // Privacy View accounts
leads_person( 31, 'Assistant two', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );

/* ── the tables ── */
$cols = function ( $t ) use ( $wpdb ) { return array_column( $wpdb->pdo->query( "PRAGMA table_info(wp_{$t})" )->fetchAll( PDO::FETCH_ASSOC ), 'name' ); };
ok( ! array_diff( array( 'created_by', 'owner_user_id', 'premise', 'filed_at', 'filed_by', 'closed_at', 'pv_test' ), $cols( 'zl_batches' ) ), 'an install gives a search its group columns' );
ok( ! array_diff( array( 'ns_state', 'ns_attempts', 'ns_retry_at', 'callback_on' ), $cols( 'zl_leads' ) ), 'an install gives a lead its CRM queue and call-back columns' );
same( array( 'id', 'lead_id', 'batch_id', 'at', 'actor_id', 'kind', 'detail', 'ns_state', 'outcome' ), $cols( 'zl_lead_events' ), 'an install makes the trail' );
same( ZL_DB_VERSION, get_option( 'zl_db_version' ), 'the version is stamped once every table is there' );
$fresh = array( $cols( 'zl_batches' ), $cols( 'zl_leads' ) );
$wpdb->query( "INSERT INTO wp_zl_batches (batch_tag, status, created_at) VALUES ('FULL · an older search', 'complete', '2025-01-01 00:00:00')" );
foreach ( array( 'created_by', 'premise', 'filed_at', 'filed_by', 'closed_at', 'pv_test', 'owner_user_id' ) as $c ) { $wpdb->pdo->query( "ALTER TABLE wp_zl_batches DROP COLUMN {$c}" ); }
foreach ( array( 'ns_state', 'ns_attempts', 'ns_retry_at', 'callback_on' ) as $c ) { $wpdb->pdo->query( "ALTER TABLE wp_zl_leads DROP COLUMN {$c}" ); }
$wpdb->pdo->query( 'DROP TABLE wp_zl_lead_events' );
update_option( 'zl_db_version', '2.11.1' );
zl_maybe_upgrade();
$after = array( $cols( 'zl_batches' ), $cols( 'zl_leads' ) );
sort( $fresh[0] ); sort( $fresh[1] ); sort( $after[0] ); sort( $after[1] );
same( $fresh, $after, 'an in-place update adds the same columns' );
ok( in_array( 'outcome', $cols( 'zl_lead_events' ), true ) && ZL_DB_VERSION === get_option( 'zl_db_version' ), 'and the trail, then stamps the version' );
$old = $wpdb->get_row( "SELECT * FROM wp_zl_batches WHERE batch_tag LIKE '%older%'", 'ARRAY_A' );
ok( null === $old['created_by'] && null === $old['filed_at'] && '0' === $old['pv_test'], 'a search from before is no group, and nobody\'s test' );

/* ── what a request may name ── */
foreach ( array( array( '41', 41 ), array( '', 0 ), array( '2abc', null ), array( '2.0', null ), array( '+2', null ), array( ' 2', null ), array( '-2', null ), array( array( 2 ), null ), array( '1234567890123', null ) ) as $t ) {
	$_POST = array( 'n' => $t[0] );
	same( $t[1], ZL_Lead_Groups::post_id( 'n' ), 'a number from the request: ' . json_encode( $t[0] ) );
}
$_POST = array();
same( 0, ZL_Lead_Groups::post_id( 'n' ), 'no number sent is 0' );
same( array( 3, 1 ), ZL_Lead_Groups::parse_ids( '[3,"1",3]' ), 'a list of leads, each once' );
foreach ( array( '3', '{"a":3}', '[0]', '[-1]', '[1.5]', '["1 OR 1=1"]', '[[1]]', 'x', '[null]' ) as $bad ) {
	same( null, ZL_Lead_Groups::parse_ids( $bad ), 'not a list of leads: ' . $bad );
}
same( null, ZL_Lead_Groups::parse_ids( range( 1, ZL_Lead_Groups::PICK_MAX + 1 ) ), 'nor one that is too long' );

/* ── the name of a group ── */
foreach ( array(
	array( array(), 'Check-ins · All areas' ),
	array( array( 'product_filter' => ' widgets,  lamps ', 'city_zip_filter' => 'SPRINGFIELD' ), 'Widgets, lamps · Springfield' ),
	array( array( 'product_filter' => 'widgets', 'city_zip_filter' => 'North Springfield', 'spend_min' => '2000.00' ), 'Widgets · North Springfield · $2,000+' ),
	array( array( 'spend_min' => 1000, 'spend_max' => 5000 ), 'Check-ins · All areas · $1,000 to $5,000' ),
	array( array( 'spend_min' => 0, 'spend_max' => 5000 ), 'Check-ins · All areas · Up to $5,000' ),
) as $t ) {
	same( $t[1], ZL_Lead_Groups::suggest_premise( $t[0] ), 'the suggested name: ' . $t[1] );
}
update_option( 'zdz_business_profile', array( 'locale' => array( 'currency' => 'EUR' ) ) );
ZDZ_Business_Profile::flush();
$p = ZL_Lead_Groups::suggest_premise( array( 'spend_min' => 1000 ) );
ok( false !== strpos( $p, '€' ) && false === strpos( $p, '$' ), 'amounts are written in the business\'s own currency', $p );
same( 'Bought 4 [HIDDEN] lamps, [HIDDEN] in all, [HIDDEN] paid, 3 widgets', ZL_Permissions::scrub_pricing( 'Bought 4 €50 lamps, 1.200,50 € in all, €1.200,50 paid, 3 widgets' ), 'and are taken out in it for someone who may not see prices' );
delete_option( 'zdz_business_profile' );
ZDZ_Business_Profile::flush();
same( 'Bought 4 widgets ([HIDDEN]), 2 lamps for [HIDDEN].', ZL_Permissions::scrub_pricing( 'Bought 4 widgets ($1,200.50), 2 lamps for $40.' ), 'as they always were in dollars' );
same( 'Two lines', ZL_Lead_Groups::clean_premise( " Two\n<b>lines</b>\x07 " ), 'a name is one line of plain text' );
same( 120, mb_strlen( ZL_Lead_Groups::clean_premise( str_repeat( 'é', 300 ) ) ), 'at most 120 characters' );

/* ── filing ── */
$wpdb->query( "INSERT INTO wp_zl_lead_history (freshbooks_client_id, email, last_generated_at, last_batch_id, times_generated) VALUES ('seen', 'seen@example.com', '2026-02-20 10:00:00', 7, 2), ('longago', 'l@example.com', '2025-06-01 10:00:00', 7, 1)" );
list( $b, $l ) = leads_search( array(), array(
	array(), array(), array(),
	array( 'freshbooks_client_id' => 'seen' ),                                   // 3: given out by another search a few weeks ago
	array( 'contact_status' => 'contacted', 'assigned_user_id' => 3 ),            // 4: worked by Sam
	array( 'assigned_user_id' => 3 ),                                             // 5: Sam's, not worked
	array( 'nutshell_lead_id' => '777' ),                                         // 6: in the CRM already
	array( 'freshbooks_client_id' => 'longago' ),                                 // 7: given out long ago
	array(), array( 'assigned_user_id' => 3 ),                                    // 8, 9: not picked
) );
$GLOBALS['leads_did'] = array();
$r = ZL_Lead_Groups::file( $b, array( $l[0], $l[1], $l[3], $l[4], $l[5], $l[6], $l[7] ), '', 2, 1 );
same( array( 'group_id' => $b, 'filed' => 6, 'dropped' => 2, 'already' => 1, 'crm' => 'queued', 'premise' => 'Widgets · Springfield', 'owner_name' => 'Jordan' ), $r, 'filing says what it did' );
$g = leads_row( 'zl_batches', $b );
ok( '2026-03-10 17:14:00' === $g['filed_at'] && '1' === $g['filed_by'] && '2' === $g['owner_user_id'] && null === $g['closed_at'], 'the search is a group: when, by whom, whose' );
$x = leads_row( 'zl_leads', $l[0] );
same( array( '2', '1', 'pending', 'queued' ), array( $x['assigned_user_id'], $x['assigned_by'], $x['contact_status'], $x['ns_state'] ), 'a picked lead goes to the owner and waits for the CRM' );
same( array( 'dropped', '' ), array( leads_row( 'zl_leads', $l[2] )['contact_status'], leads_row( 'zl_leads', $l[2] )['ns_state'] ), 'one not picked is dropped, and never goes to the CRM' );
same( 'dropped', leads_row( 'zl_leads', $l[3] )['contact_status'], 'a customer another search gave out recently is not given out again' );
same( 'pending', leads_row( 'zl_leads', $l[7] )['contact_status'], 'one given out long ago is' );
same( '3', leads_row( 'zl_leads', $l[4] )['assigned_user_id'], 'work already done keeps its person' );
same( '2', leads_row( 'zl_leads', $l[5] )['assigned_user_id'], 'a lead admin moves a colleague\'s unworked lead' );
same( array( '2', '' ), array( leads_row( 'zl_leads', $l[6] )['assigned_user_id'], leads_row( 'zl_leads', $l[6] )['ns_state'] ), 'one in the CRM already is not queued for it' );
same( array( '3', 'pending' ), array( leads_row( 'zl_leads', $l[9] )['assigned_user_id'], leads_row( 'zl_leads', $l[9] )['contact_status'] ), 'an assigned lead is never dropped, picked or not' );
$det = function ( $lead ) { return array_column( leads_events( $lead ), 'detail' ); };
same( array( 'Assigned to Jordan by Alex' ), $det( $l[0] ), 'the trail: assigned' );
same( array( 'Reassigned from Sam to Jordan by Alex' ), $det( $l[5] ), 'the trail: reassigned' );
same( array( 'Kept with Sam (already worked)' ), $det( $l[4] ), 'the trail: kept' );
same( array( 'Not picked when the group was filed by Alex' ), $det( $l[2] ), 'the trail: not picked' );
same( array( 'Contacted recently' ), $det( $l[3] ), 'the trail: why it was left out' );
same( array( 'queued', 'skip' ), array( leads_events( $l[0] )[0]['ns_state'], leads_events( $l[2] )[0]['ns_state'] ), 'a dropped lead\'s line is not for the CRM' );
same( 'Filed as "Widgets · Springfield" by Alex', $wpdb->get_var( "SELECT detail FROM wp_zl_lead_events WHERE batch_id = {$b} AND lead_id = 0" ), 'the group\'s own event' );
$h = $wpdb->get_results( "SELECT freshbooks_client_id AS c, last_batch_id AS b, times_generated AS n FROM wp_zl_lead_history WHERE last_batch_id = {$b} ORDER BY id ASC", 'ARRAY_A' );
same( 6, count( $h ), 'the cooldown starts for the filed leads only' );
same( array( 'c' => 'longago', 'b' => (string) $b, 'n' => '2' ), $h[0], 'a customer known to it is counted once more, never written twice' );
same( 1, $kicks, 'the queue is asked to run once' );
ok( in_array( array( 'zl_leads_assigned', array( 2, array( $l[0], $l[1], $l[5], $l[6], $l[7] ) ) ), $GLOBALS['leads_did'], true ), 'the owner\'s counts are refreshed, for the leads they got' );

/* refusals */
same( 'This search is filed already.', ZL_Lead_Groups::file( $b, array( $l[0] ), '', 2, 1 )['error'], 'a second press finds it filed' );
list( $b2, $l2 ) = leads_search( array( 'status' => 'running' ), array( array() ) );
same( 'This search has not finished yet.', ZL_Lead_Groups::file( $b2, $l2, '', 2, 1 )['error'], 'a running search is not filed' );
$wpdb->query( "UPDATE wp_zl_batches SET status = 'complete' WHERE id = {$b2}" );
same( 'Pick at least one lead to work.', ZL_Lead_Groups::file( $b2, array(), '', 2, 1 )['error'], 'nothing picked' );
same( 'A picked lead is not in this search.', ZL_Lead_Groups::file( $b2, array( $l2[0], $l[0] ), '', 2, 1 )['error'], 'a lead of another search' );
foreach ( array( 9 => 'the shared device', 12 => 'someone who cannot use the app', 30 => 'a Privacy View account', 404 => 'nobody' ) as $who => $what ) {
	same( 'Pick someone who uses the app.', ZL_Lead_Groups::file( $b2, $l2, '', $who, 1 )['error'], 'never owned by ' . $what );
}
same( null, leads_row( 'zl_batches', $b2 )['filed_at'], 'a refusal changes nothing' );
same( 'That search is not there any more.', ZL_Lead_Groups::file( 9999, array( 1 ), '', 2, 1 )['error'], 'a deleted search' );

/* all of it or none of it */
list( $b3, $l3 ) = leads_search( array(), array( array(), array() ) );
$wpdb->fail = function ( $sql ) { return false !== strpos( $sql, 'INSERT INTO wp_zl_lead_events' ); };
same( 'The group could not be saved, so nothing was changed. Try again.', ZL_Lead_Groups::file( $b3, array( $l3[0] ), '', 2, 1 )['error'], 'a write that fails is said' );
$wpdb->fail = null;
ok( null === leads_row( 'zl_batches', $b3 )['filed_at'] && null === leads_row( 'zl_leads', $l3[0] )['assigned_user_id'] && 'pending' === leads_row( 'zl_leads', $l3[1] )['contact_status'], 'and everything is as it was' );
same( null, $wpdb->get_var( "SELECT id FROM wp_zl_lead_history WHERE last_batch_id = {$b3}" ), 'the cooldown too' );

/* the same customer in two groups */
$cid = leads_row( 'zl_leads', $l[0] )['freshbooks_client_id'];
list( $b4, $l4 ) = leads_search( array(), array( array( 'freshbooks_client_id' => $cid ) ) );
same( 'Every picked lead is already in another open group or was given out recently, so nothing was filed.', ZL_Lead_Groups::file( $b4, $l4, '', 3, 1 )['error'], 'a customer pending in another open group: nothing left, nothing filed' );
same( null, leads_row( 'zl_batches', $b4 )['filed_at'], 'and the search still waits' );
list( $b5, $l5 ) = leads_search( array(), array( array( 'freshbooks_client_id' => $cid ), array(), array( 'freshbooks_client_id' => $cid, 'assigned_user_id' => 3 ) ) );
$r = ZL_Lead_Groups::file( $b5, $l5, 'Second visit', 3, 1 );
same( array( 2, 1, 'Second visit' ), array( $r['filed'], $r['already'], $r['premise'] ), 'the rest is filed, under the name it was given' );
same( array( 'Already in group #' . $b ), $det( $l5[0] ), 'the left-out one says which group has it' );
ok( in_array( 'Also in group #' . $b, $det( $l5[2] ), true ), 'one that a colleague already had is filed, with a word about it' );
$wpdb->query( "UPDATE wp_zl_leads SET freshbooks_client_id = '', email = 'Same@Example.com' WHERE id = {$l5[1]}" );
list( $b6, $l6 ) = leads_search( array(), array( array( 'freshbooks_client_id' => '', 'email' => 'same@example.com' ), array( 'freshbooks_client_id' => '', 'email' => '' ), array( 'freshbooks_client_id' => null, 'email' => null ) ) );
$r = ZL_Lead_Groups::file( $b6, $l6, '', 2, 1 );
same( array( 2, 1 ), array( $r['filed'], $r['already'] ), 'with no billing id the e-mail decides; with neither, nobody is taken for a twin' );

/* filed by someone who is not a lead admin */
list( $b7, $l7 ) = leads_search( array( 'created_by' => 2 ), array( array(), array( 'assigned_user_id' => 3 ) ) );
$r = leads_call( array( $G, 'ajax_file_group' ), 2, array( 'batch_id' => (string) $b7, 'lead_ids' => json_encode( $l7 ), 'premise' => '  Mine <i>now</i> ', 'owner_user_id' => '' ) );
ok( true === $r->ok && 'Mine now' === $r->data['premise'], 'a person files their own search, to themselves', $r->data );
same( '3', leads_row( 'zl_leads', $l7[1] )['assigned_user_id'], 'and takes no lead from a colleague by it' );
same( array( 'Kept with Sam (a lead admin gave it to them)' ), $det( $l7[1] ), 'which the trail says' );

/* ── who may file ── */
list( $b8, $l8 ) = leads_search( array( 'created_by' => 1, 'assigned_to' => 'jb' ), array( array() ) );
$post = array( 'batch_id' => (string) $b8, 'lead_ids' => json_encode( $l8 ) );
same( 'You can file only your own searches.', leads_call( array( $G, 'ajax_file_group' ), 4, $post )->data, 'not somebody else\'s search' );
same( 'You can file a search only to yourself.', leads_call( array( $G, 'ajax_file_group' ), 2, $post + array( 'owner_user_id' => '3' ) )->data, 'not to somebody else' );
ok( ZL_Lead_Groups::may_file( leads_row( 'zl_batches', $b8 ), 2 ), 'a search run for the code on my account is mine to file (codes compared without case)' );
$GLOBALS['zdz_test_user_names'][4] = 'JB'; ZL_Lead_Groups::reset_names();
update_option( 'zl_salespeople', wp_json_encode( array( array( 'code' => 'JB', 'name' => 'JB', 'territories' => '' ) ) ) );
ok( ! ZL_Lead_Groups::may_file( leads_row( 'zl_batches', $b8 ), 4 ) && ! ZL_Lead_Groups::may_delete( leads_row( 'zl_batches', $b8 ), 4 ), 'renaming oneself to match a code gives nobody that search' );
same( 'all', ZL_Lead_Groups::batch_view( leads_row( 'zl_batches', $b8 ), 4 ), '(the list\'s own reading rule is looser)' );
delete_option( 'zl_salespeople' );
$GLOBALS['zdz_test_user_names'][4] = 'Riley'; ZL_Lead_Groups::reset_names();
foreach ( array( array( 'batch_id' => $b8 . 'x' ), array( 'owner_user_id' => '2 ' ), array( 'lead_ids' => 'all' ), array( 'lead_ids' => array( $l8[0] ) ) ) as $bad ) {
	ok( false === leads_call( array( $G, 'ajax_file_group' ), 1, $bad + $post )->ok, 'a malformed request is refused: ' . json_encode( array_keys( $bad ) ) );
}
same( null, leads_row( 'zl_batches', $b8 )['filed_at'], 'and files nothing' );
foreach ( array( 'ajax_groups_list', 'ajax_group_leads', 'ajax_file_group', 'ajax_group_update' ) as $fn ) {
	same( 'Not available on the shared device.', leads_call( array( $G, $fn ), 9, $post + array( 'group_id' => (string) $b ) )->data, $fn . ': never the shared device' );
	same( 'Not available to this account.', leads_call( array( $G, $fn ), 12, $post )->data, $fn . ': only people who use the app' );
	same( 'bad nonce', leads_call( array( $G, $fn ), 1, array( 'nonce' => 'other' ) )->data, $fn . ': only a signed request' );
	same( 'Not available to this account.', leads_call( array( $G, $fn ), 30, $post )->data, $fn . ': closed to a Privacy View account until the app is opened to it' );
}
ok( true === leads_call( array( $G, 'ajax_file_group' ), 1, $post + array( 'owner_user_id' => '2' ) )->ok, 'a lead admin files it to them' );
same( array( 'message' => 'This search is filed already.', 'filed' => true ), leads_call( array( $G, 'ajax_file_group' ), 1, $post )->data, 'pressed again on another screen: told that it is filed, so that screen can show it' );

/* ── who sees what ── */
$row = function ( $id ) { return leads_row( 'zl_batches', $id ); };
same( array( 'all', 'all', 'own_leads', '', '', '' ), array_map( function ( $u ) use ( $row, $b ) { return ZL_Lead_Groups::can_see( $row( $b ), $u ); }, array( 1, 2, 3, 4, 9, 30 ) ), 'a group: a lead admin and its owner all of it, someone with leads in it theirs, nobody else' );
list( $b9, $l9 ) = leads_search( array( 'created_by' => 4, 'assigned_to' => 'SR' ), array( array(), array( 'assigned_user_id' => 2 ) ) );
same( array( 'all', '', 'all', 'all', '' ), array_map( function ( $u ) use ( $row, $b9 ) { return ZL_Lead_Groups::batch_view( $row( $b9 ), $u ); }, array( 1, 2, 3, 4, 9 ) ), 'a search not filed yet: a lead admin, whoever ran it, the salesperson it was run for' );
same( 'own_leads', ZL_Lead_Groups::batch_view( $row( $b9 ), 2, true ), 'someone with a lead of it, where their own leads are what is asked for' );
$r = leads_call( array( $D, 'ajax_get_batch_leads' ), 2, array( 'batch_id' => (string) $b9 ) );
ok( true === $r->ok && array( (string) $l9[1] ) === array_column( $r->data['leads'], 'id' ) && false === $r->data['can_file'], 'and they are sent that lead alone' );
$r = leads_call( array( $D, 'ajax_get_batch_leads' ), 4, array( 'batch_id' => (string) $b9 ) );
same( array( 2, true, 'Widgets · Springfield' ), array( count( $r->data['leads'] ), $r->data['can_file'], $r->data['suggested_premise'] ), 'whoever ran it sees all of it, may file it, and is offered a name' );
same( 'That search is not one you can open.', leads_call( array( $D, 'ajax_get_batch_leads' ), 9, array( 'batch_id' => (string) $b9 ) )->data, 'never the shared device' );
$r = leads_call( array( $D, 'ajax_get_batch_leads' ), 1, array( 'batch_id' => (string) $b ) );
same( array( 7, false, 'Jordan' ), array( count( $r->data['leads'] ), $r->data['can_file'], $r->data['batch']['owner_name'] ), 'a filed one: dropped leads are not listed, and it says whose it is' );

/* a lead's notes, and whom it was forwarded to: for the people who may see the lead */
$see = function ( $lead ) { return array_values( array_filter( array( 1, 2, 3, 4, 9, 12, 30, 0 ), function ( $u ) use ( $lead ) { return ZL_Lead_Groups::may_see_lead( (int) $lead, $u ); } ) ); };
same( array( array( 1, 2 ), array( 1, 2, 3 ), array( 1, 3, 4 ), array( 1, 2, 3, 4 ), array() ), array( $see( $l[0] ), $see( $l[4] ), $see( $l9[0] ), $see( $l9[1] ), $see( 99999 ) ),
	'a lead admin, whoever has it, the owner of its group, whoever ran its search or whom it was run for' );
$I   = ZL_Lead_Interaction::get_instance();
$no  = 'That lead is not one you can open.';
$fwd = array( 'lead_id' => (string) $l[0], 'recipient_id' => '3', 'note_text' => 'Please call them', 'is_task' => '1' );
same( array( $no, $no, $no, $no ), array( leads_call( array( $I, 'ajax_get_lead_notes' ), 3, $fwd )->data, leads_call( array( $I, 'ajax_get_forwards' ), 3, $fwd )->data, leads_call( array( $I, 'ajax_forward_note' ), 4, $fwd )->data, leads_call( array( $I, 'ajax_get_lead_notes' ), 9, $fwd )->data ), 'nobody else reads them, or forwards it' );
ok( true === leads_call( array( $I, 'ajax_get_lead_notes' ), 2, $fwd )->ok && true === leads_call( array( $I, 'ajax_forward_note' ), 2, $fwd )->ok, 'its owner does' );
$f = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zl_lead_forwards' );
same( array( 'That forward is not one you can complete.', 'pending' ), array( leads_call( array( $I, 'ajax_mark_forward_complete' ), 4, array( 'forward_id' => (string) $f ) )->data, leads_row( 'zl_lead_forwards', $f )['status'] ), 'a task is not finished by somebody else' );
same( array( true, 'completed' ), array( leads_call( array( $I, 'ajax_mark_forward_complete' ), 3, array( 'forward_id' => (string) $f ) )->ok, leads_row( 'zl_lead_forwards', $f )['status'] ), 'but by whoever it was sent to' );

/* ── the lists ── */
$ids = function ( $r ) { return array_column( $r->data['groups'], 'id' ); };
$r = leads_call( array( $G, 'ajax_groups_list' ), 2 );
same( array( $b8, $b7, $b6, $b ), $ids( $r ), 'my groups: the ones I own or started, newest first' );
$x = $r->data['groups'][3];
same( array( 'all', 'Widgets · Springfield', 'Jordan', 7, 6, 1, 0, false ), array( $x['view'], $x['premise'], $x['owner_name'], $x['total'], $x['open'], $x['contacted'], $x['skipped'], $x['closed'] ), 'with what is in each (the assigned lead nobody picked is still in it)' );
$r = leads_call( array( $G, 'ajax_groups_list' ), 3 );
$mine = array_column( $r->data['groups'], null, 'id' );
same( array( 'own_leads', 2, 1, 1 ), array( $mine[ $b ]['view'], $mine[ $b ]['total'], $mine[ $b ]['open'], $mine[ $b ]['contacted'] ), 'someone with leads in a colleague\'s group sees it with their own counts' );
same( 'Only a lead admin sees every group.', leads_call( array( $G, 'ajax_groups_list' ), 2, array( 'scope' => 'all' ) )->data, 'everybody\'s groups are a lead admin\'s to see' );
same( 'You can see only your own groups.', leads_call( array( $G, 'ajax_groups_list' ), 2, array( 'user_id' => '3' ) )->data, 'nor another person\'s' );
same( 5, count( leads_call( array( $G, 'ajax_groups_list' ), 1, array( 'scope' => 'all' ) )->data['groups'] ), 'a lead admin sees them all' );
same( $ids( leads_call( array( $G, 'ajax_groups_list' ), 2 ) ), $ids( leads_call( array( $G, 'ajax_groups_list' ), 1, array( 'user_id' => '2' ) ) ), 'or one person\'s' );
$r = leads_call( array( $G, 'ajax_groups_list' ), 4 );
same( array( array(), array( $b9 ) ), array( $ids( $r ), array_column( $r->data['unfiled'], 'id' ) ), 'the finished searches that wait: my own' );
same( array( $b9 ), array_column( leads_call( array( $G, 'ajax_groups_list' ), 3 )->data['unfiled'], 'id' ), 'and the ones run for my code' );
same( array( $b9, $b4, $b3, $b2 ), array_column( leads_call( array( $G, 'ajax_groups_list' ), 1 )->data['unfiled'], 'id' ), 'a lead admin: everybody\'s; never one that does not know who ran it' );
$r = leads_call( array( $G, 'ajax_group_leads' ), 3, array( 'group_id' => (string) $b ) );
same( array( array( (string) $l[9], (string) $l[4] ), 'Sam', null, 'Kept with Sam (already worked)' ), array( array_column( $r->data['leads'], 'id' ), $r->data['leads'][1]['assigned_name'], $r->data['leads'][0]['last_event'], $r->data['leads'][1]['last_event']['detail'] ), 'a group\'s leads: mine, those to contact first, who has each, and what happened last' );
same( 'That group is not one you can open.', leads_call( array( $G, 'ajax_group_leads' ), 4, array( 'group_id' => (string) $b ) )->data, 'not a stranger\'s' );

/* ── rename, reassign, close ── */
$up = function ( $uid, $post ) use ( $G, $b ) { return leads_call( array( $G, 'ajax_group_update' ), $uid, $post + array( 'group_id' => (string) $b ) ); };
same( 'Spring widgets', $up( 2, array( 'premise' => 'Spring  widgets' ) )->data['premise'], 'its owner renames it' );
same( 'Give the group a name.', $up( 2, array( 'premise' => ' <br> ' ) )->data, 'never to nothing' );
same( 'That group is not one you can change.', $up( 3, array( 'premise' => 'Mine' ) )->data, 'someone with leads in it does not' );
same( 'Only a lead admin can reassign a group.', $up( 2, array( 'owner_user_id' => '3' ) )->data, 'its owner does not give it away' );
same( 'Pick someone who uses the app.', $up( 1, array( 'owner_user_id' => '9' ) )->data, 'nor a lead admin to the shared device' );
$GLOBALS['leads_did'] = array();
$r = $up( 1, array( 'owner_user_id' => '3' ) );
same( array( 'Sam', 'Spring widgets' ), array( $r->data['owner_name'], $r->data['premise'] ), 'a lead admin does' );
same( array( '3', '3' ), array( leads_row( 'zl_leads', $l[0] )['assigned_user_id'], leads_row( 'zl_leads', $l[7] )['assigned_user_id'] ), 'the pending leads go along' );
same( 'Reassigned from Jordan to Sam by Alex', $det( $l[0] )[1], 'each with its line' );
ok( 2 === count( array_filter( $GLOBALS['leads_did'], function ( $a ) { return in_array( $a[0], array( 'zl_leads_assigned', 'zl_lead_status_changed' ), true ); } ) ), 'and both people\'s counts are refreshed' );
same( 'This page is out of date. Reload it and try again.', $up( 1, array( 'group_state' => 'gone' ) )->data, 'a state it does not have' );
same( true, $up( 3, array( 'group_state' => 'closed' ) )->data['closed'], 'its owner closes it' );
same( false, $up( 3, array( 'group_state' => 'open' ) )->data['closed'], 'and opens it again' );
$n = count( $wpdb->get_results( "SELECT id FROM wp_zl_lead_events WHERE batch_id = {$b}", 'ARRAY_A' ) );
ok( true === $up( 3, array( 'group_state' => 'open', 'premise' => 'Spring widgets' ) )->ok && count( $wpdb->get_results( "SELECT id FROM wp_zl_lead_events WHERE batch_id = {$b}", 'ARRAY_A' ) ) === $n, 'asking for what is so already writes nothing' );
$wpdb->fail = function ( $sql ) { return false !== strpos( $sql, 'INSERT INTO wp_zl_lead_events' ); };
ok( false === $up( 1, array( 'owner_user_id' => '2', 'premise' => 'Half done' ) )->ok, 'a change that cannot be written whole is refused' );
$wpdb->fail = null;
same( array( '3', 'Spring widgets', '3' ), array( $row( $b )['owner_user_id'], $row( $b )['premise'], leads_row( 'zl_leads', $l[0] )['assigned_user_id'] ), 'and none of it was made' );

/* ── working a lead: the one status routine ── */
$st = function ( $uid, $lead, $status, $more = array() ) use ( $D ) { return leads_call( array( $D, 'ajax_update_contact_status' ), $uid, $more + array( 'lead_id' => (string) $lead, 'contact_status' => $status ) ); };
same( 'You can only act on leads assigned to you.', $st( 2, $l[0], 'contacted' )->data, 'a person works their own leads' );
same( 'A lead is pending, contacted or skipped.', $st( 3, $l[0], 'dropped' )->data, 'dropped is not a status a person sets' );
same( 'Lead not found', $st( 1, $l[2], 'contacted' )->data, 'a dropped lead is gone' );
$k0 = $kicks;
$r  = $st( 3, $l[0], 'contacted', array( 'contact_notes' => 'Wants two more', 'contact_channel' => 'phone' ) );
same( array( 'updated' => true, 'writeback' => array( 'posted' => false, 'queued' => true, 'reason' => 'group_queue' ), 'group' => '' ), $r->data, 'contacted: its CRM line comes from the group\'s queue' );
same( 'Contacted by phone by Sam: Wants two more', $det( $l[0] )[2], 'one line in its trail' );
ok( null !== leads_row( 'zl_leads', $l[0] )['contacted_at'] && '2' === $row( $b )['leads_contacted'] && $kicks === $k0 + 1, 'the time, the group\'s count, and the queue' );
$st( 3, $l[0], 'contacted', array( 'contact_notes' => 'Wants two more', 'contact_channel' => 'phone' ) );
same( 3, count( leads_events( $l[0] ) ), 'the same again is no second event' );
$st( 3, $l[0], 'contacted', array( 'contact_notes' => 'Wants three' ) );
same( 'Note by Sam: Wants three', $det( $l[0] )[3], 'a changed note is' );
foreach ( array( $l[1], $l[5], $l[6], $l[9] ) as $x ) { $st( 3, $x, 'skipped' ); }
same( 'Skipped by Sam', $det( $l[1] )[2], 'skipped' );
same( 'closed', $st( 3, $l[7], 'skipped' )->data['group'], 'the last open lead dealt with closes the group' );
ok( null !== $row( $b )['closed_at'], 'it is closed' );
same( '', $st( 3, $l[7], 'skipped', array( 'contact_notes' => 'No reply' ) )->data['group'], 'a note does not open it again' );
same( 'reopened', $st( 3, $l[7], 'pending' )->data['group'], 'a lead back to pending does' );
same( null, $row( $b )['closed_at'], 'it is open' );
$st( 3, $l[7], 'skipped' );
list( $br, $lr ) = leads_search( array( 'status' => 'running' ), array( array( 'assigned_user_id' => 3 ) ) );
same( 'This search is still running. Work its leads once it has finished.', $st( 3, $lr[0], 'contacted' )->data, 'a lead of a running search may yet go' );
$wpdb->query( "UPDATE wp_zl_batches SET status = 'failed' WHERE id = {$br}" );
$r = $st( 3, $lr[0], 'contacted' );
same( array( true, 'no_nutshell_lead_id_yet' ), array( $r->data['updated'], $r->data['writeback']['reason'] ), 'a lead in no group goes to the CRM the way it always did' );
same( '', leads_events( $lr[0] )[0]['ns_state'], 'and its line is not the group queue\'s' );
$wpdb->fail = function ( $sql ) { return 0 === strpos( $sql, 'UPDATE wp_zl_leads SET contact_status' ); };
same( 'The lead could not be updated. Try again.', $st( 3, $lr[0], 'skipped' )->data, 'a save that fails is said' );
$wpdb->fail = null;

/* ── calls ── */
list( $bc, $lc ) = leads_search( array(), array( array(), array(), array(), array() ) );
ZL_Lead_Groups::file( $bc, $lc, 'Calls', 2, 1 );
$call = function ( $lead, $outcome, $more = array(), $uid = 2 ) { return leads_call( array( 'ZL_Lead_Calls', 'ajax_log_call' ), $uid, $more + array( 'lead_id' => (string) $lead, 'outcome' => $outcome ) ); };
$r = $call( $lc[0], 'left_message', array( 'note' => "will try\n Friday", 'callback_on' => '2026-03-13' ) );
same( array( 'logged' => true, 'outcome' => 'left_message', 'lead' => array( 'id' => $lc[0], 'contact_status' => 'contacted', 'callback_on' => '2026-03-13' ), 'group' => '' ), $r->data, 'a message left is a contact, with a day to call back' );
$ev = leads_events( $lc[0] );
same( array( 'called', 'left_message', 'Called by Jordan · Left a message · will try Friday · call back Mar 13', 'queued' ), array( $ev[1]['kind'], $ev[1]['outcome'], $ev[1]['detail'], $ev[1]['ns_state'] ), 'one line for the call, instead of the ordinary one' );
same( 2, count( $ev ), 'and no other' );
same( array( 'pending', '' ), array_slice( array_values( $call( $lc[1], 'no_answer' )->data['lead'] ), 1 ), 'no answer leaves the lead as it is' );
same( 'pending', leads_row( 'zl_leads', $lc[1] )['contact_status'], 'still to contact' );
same( 'skipped', $call( $lc[2], 'wrong_number' )->data['lead']['contact_status'], 'a wrong number skips a lead nobody reached' );
same( 'contacted', $call( $lc[0], 'wrong_number' )->data['lead']['contact_status'], 'but not one that was reached' );
same( null, leads_row( 'zl_leads', $lc[0] )['callback_on'], 'an empty day clears the call-back' );
same( 'will try Friday', leads_row( 'zl_leads', $lc[0] )['contact_notes'], 'a call without a note keeps the note there was' );
$n = count( leads_events( $lc[3] ) );
foreach ( array( array( 'shouted' ), array( 'talked', array( 'note' => str_repeat( 'x', 301 ) ) ), array( 'talked', array( 'callback_on' => '2026-03-09' ) ), array( 'talked', array( 'callback_on' => '2027-03-12' ) ), array( 'talked', array( 'callback_on' => '2026-02-30' ) ), array( 'talked', array( 'callback_on' => 'Friday' ) ) ) as $bad ) {
	ok( false === $call( $lc[3], $bad[0], $bad[1] ?? array() )->ok, 'a call that is not one is refused: ' . json_encode( $bad ) );
}
same( $n, count( leads_events( $lc[3] ) ), 'and logs nothing' );
same( 'You can only act on leads assigned to you.', $call( $lc[3], 'talked', array(), 4 )->data, 'nor on somebody else\'s lead' );
same( 'Not available on the shared device.', $call( $lc[3], 'talked', array(), 9 )->data, 'nor on the shared device' );
same( '2026-03-10', ZL_Lead_Calls::today(), 'a call-back day is counted from the business\'s own today' );
same( array( '2026-03-10', '2027-03-10', null, '' ), array( ZL_Lead_Calls::callback_date( '2026-03-10' ), ZL_Lead_Calls::callback_date( ' 2027-03-10 ' ), ZL_Lead_Calls::callback_date( '2027-03-11' ), ZL_Lead_Calls::callback_date( '' ) ), 'from today to a year from now' );
same( array( true, true, false, false, true, true, false, false ), array_map( function ( $t ) { return ZL_Lead_Groups::nudges( ...$t ); }, array( array( 'called', 'talked' ), array( 'called', 'left_message' ), array( 'called', 'no_answer' ), array( 'called', 'wrong_number' ), array( 'contacted' ), array( 'emailed' ), array( 'skipped' ), array( 'note' ) ) ), 'what marks a CRM lead open: a contact, never an unanswered call' );

/* a lead somebody called is not untouched, whatever its status says */
list( $bt, $lt ) = leads_search( array(), array( array(), array(), array() ) );
$wpdb->query( "UPDATE wp_zl_leads SET assigned_user_id = 2 WHERE id = {$lt[1]}" );
$call( $lt[1], 'no_answer' );
$wpdb->query( "UPDATE wp_zl_leads SET assigned_user_id = NULL WHERE id = {$lt[1]}" );
ZL_Lead_Groups::file( $bt, array( $lt[0] ), '', 2, 1 );
same( array( 'pending', 'dropped' ), array( leads_row( 'zl_leads', $lt[1] )['contact_status'], leads_row( 'zl_leads', $lt[2] )['contact_status'] ), 'filing drops only the leads nobody touched' );

/* ── how a group went ── */
$how = ZL_Lead_Groups::how_it_went( array( $bc ), 2 );
same( array( 4, 0, 1, 1, 2, 0 ), array( $how[ $bc ]['all']['calls'], $how[ $bc ]['all']['talked'], $how[ $bc ]['all']['left_message'], $how[ $bc ]['all']['no_answer'], $how[ $bc ]['all']['wrong_number'], $how[ $bc ]['all']['callbacks'] ), 'the calls of a group, counted' );
$wpdb->query( "UPDATE wp_zl_leads SET callback_on = '2026-03-10' WHERE id = {$lc[3]}" );
$wpdb->query( "UPDATE wp_zl_leads SET callback_on = '2026-03-09' WHERE id = {$lc[1]}" );
$r = leads_call( array( $G, 'ajax_groups_list' ), 2 );
$one = array_column( $r->data['groups'], null, 'id' )[ $bc ];
same( '4 calls (1 left a message, 1 no answer, 2 wrong numbers) · 1 skipped · 1 call-back set', $one['how']['text'], 'in one line, call-backs from today on' );
same( 'Nothing yet', ZL_Lead_Groups::how_text( array() ), 'nothing yet' );
same( '2 emailed · 1 call (1 talked) · 3 call-backs set', ZL_Lead_Groups::how_text( array( 'emailed' => 2, 'calls' => 1, 'talked' => 1, 'callbacks' => 3 ) ), 'the other words' );

/* ── My next ── */
same( array( 'walk', 'leads' ), ZL_Lead_Groups::jobs_steps( array( 'walk' ) ), 'the step word is added' );
same( array( 'leads' ), ZL_Lead_Groups::jobs_steps( array( 'leads' ) ), 'once' );
$items = ZL_Lead_Groups::jobs_items( array( 'theirs' ), 2 );
same( 'theirs', $items[0], 'other apps\' items stay' );
$item = array_column( array_slice( $items, 1 ), null, 'key' )[ 'leads:' . $bc ];
same( array(
	'key'     => 'leads:' . $bc,
	'step'    => 'leads',
	'label'   => 'Contact the leads',
	'why'     => '2 to contact · 1 done',
	'when'    => '2026-03-10 17:14:00',
	'project' => array( 'id' => '', 'code' => 'Group #' . $bc, 'customer' => 'Calls', 'city' => '' ),
	'start'   => array( 'app' => 'leads', 'options' => array( 'group_id' => $bc ), 'label' => 'Open the leads' ),
), $item, 'one item per open group' );
ok( ! in_array( 'leads:' . $b, array_column( ZL_Lead_Groups::jobs_items( array(), 3 ), 'key' ), true ), 'a closed group is none' );
$wpdb->query( "UPDATE wp_zl_leads SET assigned_user_id = 3 WHERE id = {$lc[3]}" );
$sams = array_column( ZL_Lead_Groups::jobs_items( array(), 3 ), 'why', 'key' );
same( '1 to contact · 0 done', $sams[ 'leads:' . $bc ] ?? null, 'someone with leads in a colleague\'s group is told of their own' );
same( array( array(), array(), array() ), array( ZL_Lead_Groups::jobs_items( array(), 9 ), ZL_Lead_Groups::jobs_items( array(), 30 ), ZL_Lead_Groups::jobs_items( array(), 0 ) ), 'nothing for the shared device, a Privacy View account, or nobody' );

/* ── a Privacy View account, once the app is open to it ── */
ZL_Privacy_View::$open = true;
$k0 = $kicks;
list( $bp, $lp ) = leads_search( array( 'is_test' => 1, 'pv_test' => 30, 'created_by' => 30 ), array( array( 'freshbooks_client_id' => $cid ), array(), array() ) );
$pvp = array( 'batch_id' => (string) $bp, 'lead_ids' => json_encode( array_slice( $lp, 0, 2 ) ) );
same( 'This account works only with its own test searches.', leads_call( array( $G, 'ajax_file_group' ), 30, array( 'batch_id' => (string) $b9, 'lead_ids' => json_encode( $l9 ) ) )->data, 'it files no colleague\'s search' );
same( 'This account works only with its own test searches.', leads_call( array( $G, 'ajax_file_group' ), 30, $pvp + array( 'owner_user_id' => '2' ) )->data, 'nor its own to a colleague' );
$r = leads_call( array( $G, 'ajax_file_group' ), 30, $pvp );
same( array( 2, 1, 0, 'none' ), array( $r->data['filed'], $r->data['dropped'], $r->data['already'], $r->data['crm'] ), 'its own test, to itself: nothing goes to the CRM' );
same( array( 'skipped', 'skipped', 'skip' ), array( leads_row( 'zl_leads', $lp[0] )['ns_state'], leads_row( 'zl_leads', $lp[2] )['ns_state'], leads_events( $lp[0] )[0]['ns_state'] ), 'no lead, no line' );
same( null, $wpdb->get_var( "SELECT id FROM wp_zl_lead_history WHERE last_batch_id = {$bp}" ), 'no cooldown starts' );
same( $k0, $kicks, 'and the queue is not asked to run' );
same( array( $bp ), $ids( leads_call( array( $G, 'ajax_groups_list' ), 30 ) ), 'it sees its own groups only' );
ok( ! in_array( $bp, $ids( leads_call( array( $G, 'ajax_groups_list' ), 1, array( 'scope' => 'all' ) ) ), true ), 'which are on no colleague\'s list' );
same( 'This account works only with its own test searches.', $st( 30, $lc[3], 'contacted' )->data, 'it works no colleague\'s lead' );
$r = $st( 30, $lp[0], 'contacted' );
same( array( true, false, 'not_applicable' ), array( $r->data['updated'], $r->data['writeback']['queued'], $r->data['writeback']['reason'] ), 'its own, without a word to the CRM' );
$items = ZL_Lead_Groups::jobs_items( array(), 30 );
same( array( 1, 'coded(Widgets · Springfield)', '' ), array( count( $items ), $items[0]['label'], $items[0]['project']['customer'] ), 'on its My next the group\'s name is coded' );
same( 'This account works only with its own test searches.', leads_call( array( $D, 'ajax_assign_leads' ), 30, array( 'lead_ids' => json_encode( array( $lc[1] ) ), 'assignee_id' => '30' ) )->data, 'it takes no colleague\'s lead' );
same( 'This account works only with its own test searches.', leads_call( array( $D, 'ajax_assign_leads' ), 30, array( 'lead_ids' => json_encode( array( $lp[0] ) ), 'assignee_id' => '2' ) )->data, 'and gives a colleague none' );
ok( true === leads_call( array( $D, 'ajax_assign_leads' ), 30, array( 'lead_ids' => json_encode( array( $lp[0] ) ), 'assignee_id' => '1' ) )->ok, 'its administrator is the one it may' );
same( '', ZL_Lead_Groups::can_see( $row( $bp ), 31 ), 'another such account does not see it' );
ZL_Privacy_View::$open = false;
same( '', ZL_Lead_Groups::can_see( $row( $bp ), 30 ), 'closed again, it sees nothing' );

/* ── assigning ── */
$as = function ( $uid, $ids, $to ) use ( $D ) { return leads_call( array( $D, 'ajax_assign_leads' ), $uid, array( 'lead_ids' => is_string( $ids ) ? $ids : json_encode( $ids ), 'assignee_id' => (string) $to ) ); };
same( 2, $as( 1, array( $lc[1], $lc[3], $l[2] ), 4 )->data['assigned'], 'the widget\'s list of leads is read, and a dropped one left out' );
same( array( '4', 'Reassigned from Sam to Riley by Alex' ), array( leads_row( 'zl_leads', $lc[3] )['assigned_user_id'], array_slice( $det( $lc[3] ), -1 )[0] ), 'with a line each' );
same( 'Pick someone who uses the app.', $as( 1, array( $lc[3] ), 30 )->data, 'nobody gives a lead to a Privacy View account' );
same( 'Only administrators and operators can assign leads.', $as( 2, array( $lc[3] ), 2 )->data, 'only a lead admin assigns' );
ok( false === $as( 1, 'all', 2 )->ok && false === $as( 1, array( $lc[3] ), '2x' )->ok, 'a malformed list or person is refused' );
$as( 1, array( $lc[3] ), 0 );
same( 'Unassigned from Riley by Alex', array_slice( $det( $lc[3] ), -1 )[0], 'taken away' );
$u = array_column( leads_call( array( $D, 'ajax_get_assignable_users' ), 1 )->data['users'], 'can_own_group', 'id' );
same( array( 2 => true, 3 => true, 4 => true, 12 => false ), $u, 'who may be given leads, and who can own a group' );

/* ── the counts ── */
$wpdb->query( 'DELETE FROM wp_zl_leads' );
$wpdb->query( 'DELETE FROM wp_zl_batches' );
list( $o, $lo )   = leads_search( array( 'created_by' => null ), array( array(), array( 'assigned_user_id' => 2 ) ) );   // from before lead groups
list( $w, $lw )   = leads_search( array(), array( array(), array(), array( 'assigned_user_id' => 2 ) ) );               // waits to be filed
list( $fi, $lf )  = leads_search( array(), array( array(), array(), array() ) );
ZL_Lead_Groups::file( $fi, array_slice( $lf, 0, 2 ), '', 2, 1 );
list( $pt, $lpt ) = leads_search( array( 'is_test' => 1, 'pv_test' => 30, 'filed_at' => '2026-03-10 00:00:00' ), array( array( 'assigned_user_id' => 2 ) ) );
$c = ZL_Counts::from_capability( array( 'user_id' => 1, 'tier' => 'admin' ) );
same( array( 5, 1 ), array( $c['company_now']['to_contact'], $c['company_now']['unassigned'] ), 'the business\'s leads to contact: candidates nobody filed are not work, older searches count as they did' );
same( 4, ZL_Lead_Assignment::count_assigned( 2, array( 'pending_only' => true ) ), 'a person\'s own: no dropped lead, no test of a Privacy View account' );
$s = leads_call( array( $D, 'ajax_widget_summary' ), 1 )->data;
same( array( 5, 5 ), array( $s['not_contacted'], $s['ready_to_email'] ), 'the app\'s own summary agrees' );
same( 4, leads_call( array( $D, 'ajax_widget_summary' ), 2 )->data['not_contacted'], 'a salesperson\'s too' );
$r = leads_call( array( $D, 'ajax_widget_summary' ), 2 )->data['my_leads'];
same( ZL_Lead_Assignment::count_assigned( 2, array( 'pending_only' => true ) ), $r['open_pending'], 'and the banner\'s number comes with them' );
$m = leads_call( array( $D, 'ajax_my_leads' ), 2 );
same( 4, count( $m->data['leads'] ), 'my leads: the same four' );
same( array( (string) $lo[1], (string) $lw[2] ), ( function ( $x ) { sort( $x ); return $x; } )( array_column( leads_call( array( $D, 'ajax_my_leads' ), 2, array( 'ungrouped' => '1' ) )->data['leads'], 'id' ) ), 'those in no group' );
same( 'You can only see your own leads.', leads_call( array( $D, 'ajax_my_leads' ), 2, array( 'user_id' => '3' ) )->data, 'not a colleague\'s' );
$list = array_column( leads_call( array( $D, 'ajax_widget_batches' ), 1 )->data['batches'], null, 'id' );
same( array( 2, true, 'Jordan', false, true ), array( $list[ $fi ]['total_leads'], $list[ $fi ]['filed'], $list[ $fi ]['owner_name'], $list[ $fi ]['can_file'], $list[ $w ]['can_file'] ), 'the batch list: what is filed, to whom, and what may be' );
same( array(), leads_call( array( $D, 'ajax_widget_batches' ), 4 )->data['batches'], 'a person with no code sees their own searches, not everybody\'s' );

/* ── deleting ── */
$del = function ( $uid, $bid ) use ( $D ) { return leads_call( array( $D, 'ajax_delete_batch' ), $uid, array( 'batch_id' => (string) $bid ) ); };
same( 'Only whoever ran this search or a lead admin can delete it.', $del( 2, $w )->data, 'a search: not anybody\'s to delete' );
same( 'Only the group\'s owner or a lead admin can delete it.', $del( 3, $fi )->data, 'a group: nor that' );
ok( false === $del( 9, $fi )->ok, 'never on the shared device' );
$wpdb->query( "UPDATE wp_zl_batches SET status = 'running' WHERE id = {$w}" );
same( 'This search is still running. Delete it once it has finished.', $del( 1, $w )->data, 'nor one still running' );
$GLOBALS['leads_did'] = array();
same( array( true, 3 ), array_values( $del( 2, $fi )->data ), 'its owner deletes a group' );
same( array( null, null ), array( $wpdb->get_var( "SELECT id FROM wp_zl_leads WHERE batch_id = {$fi}" ), $wpdb->get_var( "SELECT id FROM wp_zl_lead_events WHERE batch_id = {$fi}" ) ), 'with its leads and their trail' );
same( null, $wpdb->get_var( "SELECT id FROM wp_zl_lead_history WHERE last_batch_id = {$fi}" ), 'its customers may be found again' );
ok( in_array( array( 'zl_batch_deleted', array( $fi ) ), $GLOBALS['leads_did'], true ), 'and other parts of the app are told' );

/* ── the database's time, as the business reads it ── */
same( 'Mar 10, 2026 5:14 pm', ZL_Lead_Groups::local_time( '2026-03-10 17:14:00' ), 'a stored time' );
same( array( '', '', '' ), array( ZL_Lead_Groups::local_time( '' ), ZL_Lead_Groups::local_time( null ), ZL_Lead_Groups::local_time( '0000-00-00 00:00:00' ) ), 'or none' );

leads_harness_done( 'lead groups' );
