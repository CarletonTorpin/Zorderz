<?php
/**
 * Leads for an account in Privacy View, with the platform's real coder and a real SQL database.
 *
 *   closed        until an administrator opens it: nothing is on the platform's lists, every request ends at the wall;
 *   its requests  a closed list, each with its own fields, and only on its own test searches;
 *   its searches  always tests, for everybody, at most ten a day; a full batch is a test of full size;
 *   its replies   built again from known fields: no customer's or colleague's name, address or phone in any of them, whatever
 *                 the app's own reply held; one that cannot be read is not sent;
 *   the chat      gives it none of the business's leads.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-privacy-view.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
foreach ( array( 'user-roles', 'private', 'sealed', 'privacy-view' ) as $f ) {
	require_once LEADS_INC . 'class-zdz-' . $f . '.php';
}
function wp_doing_ajax() { return (bool) ( $GLOBALS['lepv_ajax'] ?? true ); }
function selected( $a, $b = true, $echo = true ) { $r = $a == $b ? ' selected' : ''; if ( $echo ) { echo $r; } return $r; } // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- as WordPress compares them
function esc_html_e( $s, $d = null ) { echo esc_html( $s ); }
$wpdb->pdo->query( 'CREATE TABLE wp_zana_ledger_estimates ( estimate_number TEXT, customer_id INTEGER, customer_name TEXT, vis_state INTEGER )' );   // the numbers the platform's coder knows: none
$wpdb->pdo->query( 'CREATE TABLE wp_zana_ledger_invoices ( invoice_number TEXT, customer_id INTEGER, customer_name TEXT, vis_state INTEGER )' );

class ZDZ_Core_Settings {
	public static function get_user_phone( $uid ) { return '555-555-0177'; }
	public static function secret_fields(): array { return array(); }
}

/** The generator: customers from a list, found and scored without asking anybody. */
class ZL_Lead_Generator {
	const PEOPLE = array( 1 => array( 'Casey', 'Example' ), 2 => array( 'Riley', 'Sample' ), 3 => array( 'Blake', 'Exampleton' ), 4 => array( 'Devin', 'Sample' ), 5 => array( 'Morgan', 'Example' ), 6 => array( 'Alex', 'Exampleton' ) );
	public function init_clients() {}
	public function has_ai() { return true; }
	public function fetch_invoices_page( $days, $page ) {
		$GLOBALS['lepv_days'][] = $days;
		return array( 'invoices' => array_map( function ( $c ) { return array( 'customerid' => (string) $c, 'lines' => array( array( 'name' => 'Bench' ) ) ); }, array_keys( self::PEOPLE ) ), 'total_pages' => 1 );
	}
	public function ai_expand_product_filter_from_names( $n, $f, $s = 0 ) { return array( 'ai_used' => true, 'matched_names' => array( 'bench' ), 'keywords' => array( 'benches' ) ); }
	public function get_fb_client_cached( $c ) { return array(); }
	public function is_within_cooldown( $c ) { return false; }
	public function parse_purchase_history( $i ) { return array( 'summary' => 'bench', 'items' => array(), 'total_value' => 100 ); }
	public function matches_product_filter( $c, $f ) { return true; }
	public function enrich_customer( $id, $inv, &$why = null ) { return array( 'freshbooks_client_id' => $id, 'email' => 'c' . $id . '@example.com', 'territory' => '', 'city' => 'Springfield, XX 12345' ); }
	public function filter_by_city_zip( $c, $z ) { return $c; }
	public function filter_by_spend( $c, $a, $b ) { return $c; }
	public function score_lead( $c ) { return 50.0 - (int) $c['freshbooks_client_id']; }
	public function get_settings() { return array( 'leads_per_batch' => 5 ); }
	public function save_lead_to_db( $bid, $c, $score ) {
		$p = self::PEOPLE[ (int) $c['freshbooks_client_id'] ];
		$GLOBALS['wpdb']->insert( 'wp_zl_leads', array( 'batch_id' => $bid, 'freshbooks_client_id' => $c['freshbooks_client_id'], 'first_name' => $p[0], 'last_name' => $p[1], 'email' => $c['email'], 'phone' => '555-555-0177', 'city' => $c['city'], 'score' => $score, 'created_at' => '2026-06-15 10:00:00' ) );
	}
	public function update_lead_history( $c, $e, $b ) {}
	public function ai_strict_validate( $l, $f ) { return array( 'passed' => $l, 'rejected' => array(), 'ai_used' => true ); }
	public function ai_refine_descriptions( $l ) { return $l; }
	public function ai_batch_summary( $bid ) { return 'Casey Example leads the list; Riley Sample is next.'; }
}

leads_harness_load( array(
	'class-zl-admin.php', 'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php', 'class-zl-poe-client.php', 'class-zl-nutshell-writeback.php', 'class-zl-lead-groups.php',
	'class-zl-lead-calls.php', 'class-zl-lead-recovery.php', 'class-zl-progress.php', 'class-zl-rejection-ledger.php', 'class-zl-copy-shortlist.php', 'class-zl-email-words.php', 'class-zl-email-learning.php', 'class-zl-no-email.php',
	'class-zl-lead-email.php', 'class-zl-privacy-view.php', 'class-zl-zana-bridge.php', 'class-zl-dashboard.php',
) );
$D  = new ZL_Dashboard();
$PV = 'ZL_Privacy_View';
ZL_Lead_Groups::$kicker = function () {};
ZL_Lead_Groups::$now    = strtotime( '2026-06-15 17:00:00 UTC' );
ZL_Copy_Shortlist::$invoker = function () { return array( 'success' => true, 'used' => false, 'reason' => 'viewer' ); };
leads_person( 1, 'Jordan Sample', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );   // the administrator it may message
leads_person( 2, 'Quincy Example', 'zdz_sales' );
leads_person( 30, 'Robin Helper', 'administrator', array( ZDZ_Privacy_View::META => '1' ), array( 'zdz_access_app', 'manage_options' ) );
leads_person( 31, 'Devin Helper', 'zdz_sales', array( ZDZ_Privacy_View::META => '1' ) );
update_option( ZDZ_Privacy_View::DM_OPTION, 1 );

/** One request as admin-ajax.php runs it: the wall first, then the handler, then what the browser is sent. */
$ask = function ( int $uid, string $action, array $post = array() ) use ( $D ) {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$GLOBALS['leads_first']           = null;
	$_POST    = $post + array( 'action' => $action, 'nonce' => 'good-zl_nonce' );
	$_REQUEST = $_POST;
	ZL_Privacy_View::flush();
	$own = array( 'zl_draft_email' => array( 'ZL_Lead_Email', 'ajax_draft_email' ), 'zl_send_lead_email' => array( 'ZL_Lead_Email', 'ajax_send_lead_email' ), 'zl_log_call' => array( 'ZL_Lead_Calls', 'ajax_log_call' ),
		'zl_groups_list' => array( 'ZL_Lead_Groups', 'ajax_groups_list' ), 'zl_group_leads' => array( 'ZL_Lead_Groups', 'ajax_group_leads' ), 'zl_file_group' => array( 'ZL_Lead_Groups', 'ajax_file_group' ), 'zl_group_update' => array( 'ZL_Lead_Groups', 'ajax_group_update' ) );
	$fn    = $own[ $action ] ?? array( $D, 'ajax_' . substr( $action, 3 ) );
	$level = ob_get_level();
	$reply = null;
	try {
		ZL_Privacy_View::guard();
		call_user_func( $fn );   // (a search that starts drops every buffer itself: its three words are its own)
	} catch ( Leads_Reply $r ) {
		$reply = $r;
	}
	$body = $reply ? wp_json_encode( array( 'success' => $reply->ok, 'data' => $reply->data ) ) : '';
	if ( ob_get_level() > $level ) {
		ob_end_clean();
		$p = new ReflectionProperty( 'ZL_Privacy_View', 'pending' );   // what the browser gets: the reply as the wall's callback hands it on
		$p->setAccessible( true );
		$p->setValue( null, array( 'action' => $action, 'uid' => $uid ) );
		$body = ZL_Privacy_View::code_output( $body );
	}
	$_POST    = array();
	$_REQUEST = array();
	$j = json_decode( $body, true );
	return (object) array( 'ok' => $j['success'] ?? null, 'data' => $j['data'] ?? null, 'raw' => $body, 'status' => $reply ? $reply->status : 0 );
};
$closed = 'Not available in Privacy View.';
/** None of these words is anywhere in what the account was sent. */
$secret = '/Casey|Riley|Blake|Exampleton|Quincy|Jordan|@|r-k|\.com|555-0177|5550177/u';
$clean  = function ( $r, string $what ) use ( $secret ) { ok( is_string( $r->raw ) && ! preg_match( $secret, $r->raw ), $what . ': nobody\'s name, address or phone', $r->raw ); };

/* ── closed until it is opened ── */
same( array( 'off', false, array( 'x' ), array( 'x' => array() ), array( 'y' ), array( 'z' ), array( 'n' => array( 'own' => true ) ), array(), array() ), array( $PV::mode(), $PV::on( 30 ), $PV::allowed_ajax( array( 'x' ) ), $PV::ajax_keys( array( 'x' => array() ) ), $PV::allowed_apps( array( 'y' ) ), $PV::app_phrases( array( 'z' ) ), $PV::net_actions( array( 'n' => array( 'own' => true ) ) ), $PV::words( array() ), $PV::features( array( 'view_pricing' ) ) ), 'closed: nothing is added to any of the platform\'s lists' );
same( array( false, $closed ), array( $ask( 30, 'zl_widget_batches' )->ok, $ask( 30, 'zl_widget_batches' )->data['message'] ), 'and every request ends at the wall' );
same( $closed, $ask( 30, 'zl_start_background', array( 'is_test' => '1' ) )->data['message'], 'a search too' );
$GLOBALS['zdz_test_current_user'] = 30;
$_POST = array( 'nonce' => 'good-zl_nonce', 'is_test' => '1' );
same( $closed, leads_call( array( $D, 'ajax_start_background' ), 30, array( 'is_test' => '1' ) )->data, 'even without the wall' );
foreach ( array( 'on', 1, array( 'tests' ), '' ) as $v ) {
	update_option( 'zl_privacy_view_mode', $v );
	same( 'off', $PV::mode(), 'anything unreadable is closed' );
}
same( array( 'tests', 'off', 'off' ), array( $PV::clean_mode( 'tests' ), $PV::clean_mode( 'all' ), $PV::clean_mode( null ) ), 'what the setting keeps' );
update_option( 'zl_privacy_view_mode', 'tests' );
ob_start();
$PV::settings_row();
$html = ob_get_clean();
ok( false !== strpos( $html, 'name="zl_privacy_view_mode"' ) && 1 === preg_match( '/value="tests"\s+selected/', $html ), 'the setting shows what is set' );
same( array( true, true, false ), array( $PV::on( 30 ), $PV::on( 31 ), $PV::on( 1 ) ), 'opened, for every such account and nobody else' );
same( array_merge( array( 'x' ), array_keys( $PV::FIELDS ) ), $PV::allowed_ajax( array( 'x' ) ), 'its requests are on the platform\'s list' );
same( $PV::FIELDS + array( 'x' => array( 'y' ) ), $PV::ajax_keys( array( 'x' => array( 'y' ) ) ), 'each with its fields' );
same( array( 'a', 'leads' ), $PV::allowed_apps( array( 'a' ) ), 'and the app' );
same( array( 'n' => array( 'own' => true ), 'zl_widget_summary', 'zl_widget_batches', 'zl_get_batch_leads', 'zl_groups_list', 'zl_group_leads', 'zl_draft_email' ), $PV::net_actions( array( 'n' => array( 'own' => true ) ) ), 'the replies with free text are read a second time, the progress asked for every few seconds is not' );
same( array(), array_diff( $PV::READ_AGAIN, array_keys( $PV::FIELDS ) ), 'each of them one of its requests' );
same( array( array( 'words' => array( 'a', 'lookback' ), 'phrases' => array( 'b c' ) ), array( 'words' => array( 'lookback' ) ) ), array( $PV::words( array( 'words' => array( 'a' ), 'phrases' => array( 'b c' ) ) ), $PV::words( null ) ), 'a word of its screen is no name' );
ok( in_array( 'Your administrator', $PV::app_phrases( array() ), true ) && ! array_filter( $PV::app_phrases( array() ), function ( $p ) { return strlen( $p ) > 60 || ! preg_match( '/\A[A-Za-z][A-Za-z ,.\'&\/()\-]* [A-Za-z ,.\'&\/()\-]*\z/', $p ); } ), 'its own phrases are ones the platform reads' );

/* ── the wall ── */
foreach ( array( 'zl_my_leads', 'zl_log_email', 'zl_no_email', 'zl_forward_note', 'zl_get_lead_notes', 'zl_sync_nutshell', 'zl_send_test_to_nutshell', 'zl_save_permissions', 'zl_assign', 'ZL_WIDGET_BATCHES_X' ) as $a ) {
	same( array( false, $closed, 403 ), array( $ask( 30, $a )->ok, $ask( 30, $a )->data['message'], $ask( 30, $a )->status ), 'not one of its requests: ' . $a );
}
same( $closed, $ask( 30, 'zl_widget_batches', array( 'page' => '2' ) )->data['message'], 'nor one with a field that is not its own' );
$GLOBALS['lepv_ajax'] = false;
foreach ( array( array( 'page' => 'zl-dashboard' ), array( 'action' => 'zl_export' ) ) as $q ) {
	$_GET = $q; $_REQUEST = $q; $GLOBALS['leads_first'] = null; $GLOBALS['zdz_test_current_user'] = 30;
	try { $PV::guard(); $r = null; } catch ( Leads_Reply $r ) {}
	same( 403, $r ? $r->status : 0, 'no page of the app\'s in the site\'s administration' );
}
$_GET = array( 'page' => 'other' ); $_REQUEST = $_GET;
$PV::guard();
$_GET = array(); $_REQUEST = array();
$GLOBALS['lepv_ajax'] = true;
ok( true, 'other pages are the platform\'s to judge' );
$GLOBALS['zdz_test_current_user'] = 2;
$_REQUEST = array( 'action' => 'zl_my_leads' );
$n = ob_get_level();
$PV::guard();
same( $n, ob_get_level(), 'a colleague passes, and their reply is their own' );
$_REQUEST = array();

/* ── a search ── */
$GLOBALS['leads_requests'] = array();
$relay = function () use ( $D ) {
	while ( $q = array_shift( $GLOBALS['leads_requests'] ) ) {
		$b = $q[1]['body'];
		leads_call( array( $D, 'ajax_' . substr( $b['action'], 3 ) ), 0, array( 'batch_id' => (string) $b['batch_id'], 'relay_token' => $b['relay_token'] ) );
	}
	return (int) $GLOBALS['wpdb']->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
};
$form = array( 'is_test' => '1', 'salesperson' => 'JB', 'lookback_days' => '99999', 'product_filter' => 'garden benches', 'city_zip_filter' => 'Springfield', 'spend_min' => '0', 'spend_max' => '0' );
same( $closed, $ask( 30, 'zl_start_background', array( 'is_test' => 'yes' ) + $form )->data['message'], 'a search is a test or a full batch' );
$ask( 30, 'zl_start_background', $form );
$bid = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
$b   = leads_row( 'zl_batches', $bid );
same( array( '1', '_ALL_', '30', (string) ZL_Choices::ALL_HISTORY ), array( $b['is_test'], $b['assigned_to'], $b['pv_test'], $b['lookback_days'] ), 'a test, for everybody whatever it asked, its own, and no further back than the app offers' );
ok( 0 === strpos( $b['batch_tag'], 'TEST · Privacy View · ' ), 'the team sees whose it is', $b['batch_tag'] );
$r = $ask( 30, 'zl_poll_batch_progress', array( 'batch_id' => (string) $bid ) );
same( array( true, 'running', 'enrich' ), array( $r->ok, $r->data['status'], $r->data['step'] ), 'it follows its own search' );
$relay();
$b = leads_row( 'zl_batches', $bid );
same( array( 'complete', '3', null, 0 ), array( $b['status'], $b['total_leads'], $b['filed_at'], (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zl_lead_history' ) ), 'a test finds three, is filed by nobody and starts no cooldown' );
$form['is_test'] = '0';
$ask( 30, 'zl_start_background', $form );
$big = $relay();
$b   = leads_row( 'zl_batches', $big );
same( array( '1', '5', null ), array( $b['is_test'], $b['total_leads'], $b['filed_at'] ), 'a full batch is a test that finds as many as a full search' );
$ask( 1, 'zl_start_background', array( 'salesperson' => '' ) + $form );
$theirs = $relay();
same( array( '0', '0' ), array( leads_row( 'zl_batches', $theirs )['pv_test'], leads_row( 'zl_batches', $theirs )['is_test'] ), 'a colleague\'s is theirs' );
/* ten a day */
$left = 8;
while ( $PV::take_slot( 30 ) ) { $left--; }
same( 0, $left, 'two searches took two of the day\'s ten' );
$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zl_batches' );
same( 'In Privacy View, at most 10 test searches run a day. Try again tomorrow.', $ask( 30, 'zl_start_background', $form )->data['message'] ?? null, 'the eleventh is refused' );
same( $n, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zl_batches' ), 'and makes no search' );
same( true, $PV::take_slot( 31 ), 'another account has its own' );
$wpdb->query( "UPDATE wp_options SET option_name = REPLACE( option_name, '_" . current_time( 'Ymd' ) . "_', '_20260101_' ) WHERE option_name LIKE 'zl_pv_slot_30%'" );
add_filter( 'zl_pv_max_per_day', function () { return 50; } );
$n = 0;
while ( $PV::take_slot( 30 ) ) { $n++; }
same( array( 10, 10 ), array( $n, (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'zl_pv_slot_30%'" ) ), 'a new day: ten again, never more, and yesterday\'s are gone' );
$wpdb->query( "DELETE FROM wp_options WHERE option_name LIKE 'zl_pv_slot_%'" );
remove_all_filters( 'zl_pv_max_per_day' );
add_filter( 'zl_pv_max_per_day', function () { return 0; } );
same( false, $PV::take_slot( 30 ), 'a site may lower it' );
remove_all_filters( 'zl_pv_max_per_day' );

/* ── what it is sent ── */
$bought = wp_json_encode( array( array( 'date' => '2025-06-20', 'name' => 'Bench for Casey', 'description' => 'Call 555-555-0177', 'qty' => 2, 'amount' => 1000, 'secret' => 'Casey' ) ) );
$wpdb->query( $wpdb->prepare( "UPDATE wp_zl_leads SET organization = 'Exampleton Ltd', purchase_summary = 'Bench for Casey Example', purchase_history = %s, salesperson_notes = 'Riley Sample and Blake asked twice. Mail c1@example.com or r-k@exampleton.example.com, see https://example.com/r-k?a=1, www.example.com/r-k and example.com/r-k.', contact_notes = 'Casey says hi', assigned_user_id = 30 WHERE batch_id = %d", $bought, $bid ) );
$r = $ask( 30, 'zl_get_batch_leads', array( 'batch_id' => (string) $bid ) );
$clean( $r, 'one search\'s leads' );
$l = $r->data['leads'][0];
same( array( 3, true, 'garden benches', 'Springfield', 'Garden benches · Springfield' ), array( count( $r->data['leads'] ), $r->data['can_file'], $r->data['batch']['product_filter'], $r->data['batch']['city_zip_filter'], $r->data['suggested_premise'] ), 'its own words come back as it typed them' );
same( array( ZDZ_Privacy_View::customer( 'Casey Example' ), '', 'Springfield, XX 12345', 'pending', 49.0 ), array( $l['first_name'], $l['last_name'], $l['city'], $l['contact_status'], (float) $l['score'] ), 'a customer has one stand-in; the town, the state and the score are kept' );
ok( ZDZ_Privacy_View::is_pseudonym( $l['email'] ) && ZDZ_Privacy_View::is_pseudonym( $l['phone'] ) && ZDZ_Privacy_View::is_pseudonym( $l['organization'] ), 'the email, the phone and the company are stand-ins' );
$h = json_decode( $l['purchase_history'], true )[0];
same( array( array( 'date', 'name', 'description', 'qty', 'amount' ), 2, 1000 ), array( array_keys( $h ), $h['qty'], $h['amount'] ), 'what was bought: known fields, amounts kept' );
$again = function () use ( $r ) { return json_decode( ZDZ_Privacy_View::mask_json_text( $r->raw ), true )['data']['leads'][0]; };
same( array_replace( $l, array( 'city' => '[name], XX 12345' ) ), $again(), 'the platform\'s own pass over the reply knows every stand-in, and hides only a town the site has not listed' );
update_option( ZDZ_Privacy_View::VOCAB_OPT, array( 'words' => array( 'springfield' ), 'phrases' => array() ) );
ZDZ_Privacy_View::flush();
same( $l, $again(), 'one it has listed stays' );
delete_option( ZDZ_Privacy_View::VOCAB_OPT );
ZDZ_Privacy_View::flush();
ok( ! array_diff( array_keys( $l ), array( 'id', 'batch_id', 'first_name', 'last_name', 'organization', 'email', 'phone', 'territory', 'purchase_history', 'score', 'status', 'contact_status', 'created_at', 'callback_on', 'city', 'purchase_summary', 'nutshell_interests', 'salesperson_notes', 'contact_notes' ) ), 'no other field of a lead leaves', array_keys( $l ) );
$clean( $ask( 30, 'zl_poll_batch_progress', array( 'batch_id' => (string) $bid ) ), 'its progress' );
$r = $ask( 30, 'zl_widget_batches' );
$clean( $r, 'its searches' );
same( array( array( $big, $bid ), 2 ), array( array_column( $r->data['batches'], 'id' ), $r->data['total'] ), 'only its own are listed' );
$r = $ask( 30, 'zl_widget_summary' );
$clean( $r, 'the summary' );
same( array( 0, 0, 0, 0 ), array( $r->data['ready_to_email'], $r->data['not_contacted'], $r->data['new_this_week'], $r->data['contacted_this_week'] ), 'none of the business\'s counts' );
same( array( array( array( 'id' => 30, 'name' => 'You', 'can_own_group' => true ), array( 'id' => 1, 'name' => 'Your administrator', 'can_own_group' => true ) ) ), array( $ask( 30, 'zl_get_assignable_users' )->data['users'] ), 'whom it may give a lead to: itself and its administrator' );

/* a town's field that holds a person is no town */
$wpdb->query( "UPDATE wp_zl_leads SET city = CASE freshbooks_client_id WHEN '1' THEN 'Mary Johnson' WHEN '2' THEN 'c/o Riley Sample, 1450 Oak Street' ELSE 'AB1 2CD' END WHERE batch_id = {$bid}" );
$c = array_column( $ask( 30, 'zl_get_batch_leads', array( 'batch_id' => (string) $bid ) )->data['leads'], 'city' );
ok( false === strpos( $c[0], 'Johnson' ) && false === strpos( $c[1], 'Riley' ) && false === strpos( $c[1], 'Oak' ) && 'AB1 2CD' === $c[2], 'the town\'s field is read, not trusted', $c );

/* ── only its own ── */
$L = array_map( 'intval', $wpdb->get_col( "SELECT id FROM wp_zl_leads WHERE batch_id = {$bid} ORDER BY id" ) );
$T = array_map( 'intval', $wpdb->get_col( "SELECT id FROM wp_zl_leads WHERE batch_id = {$theirs} ORDER BY id" ) );
$own = 'In Privacy View, only your own test searches open.';
foreach ( array( 'zl_get_batch_leads' => 'batch_id', 'zl_poll_batch_progress' => 'batch_id', 'zl_delete_batch' => 'batch_id', 'zl_group_leads' => 'group_id', 'zl_group_update' => 'group_id' ) as $a => $k ) {
	same( $own, $ask( 30, $a, array( $k => (string) $theirs ) )->data['message'], 'a colleague\'s search: ' . $a );
	same( $own, $ask( 31, $a, array( $k => (string) $bid ) )->data['message'], 'another such account\'s: ' . $a );
}
foreach ( array( 'zl_update_contact_status' => array( 'contact_status' => 'contacted' ), 'zl_draft_email' => array(), 'zl_send_lead_email' => array( 'draft_id' => '1' ), 'zl_log_call' => array( 'outcome' => 'talked' ) ) as $a => $more ) {
	same( $own, $ask( 30, $a, array( 'lead_id' => (string) $T[0] ) + $more )->data['message'], 'a colleague\'s lead: ' . $a );
	same( $own, $ask( 31, $a, array( 'lead_id' => (string) $L[0] ) + $more )->data['message'], 'another such account\'s lead: ' . $a );
}
same( $own, $ask( 30, 'zl_assign_leads', array( 'lead_ids' => wp_json_encode( array( $L[0], $T[0] ) ), 'assignee_id' => '30' ) )->data['message'], 'or one among its own' );
same( $own, $ask( 30, 'zl_assign_leads', array( 'lead_ids' => 'x', 'assignee_id' => '30' ) )->data['message'], 'or no list of leads' );
foreach ( array( '2abc', '2.0', '+2', array( '2' ) ) as $bad ) {
	same( 'In Privacy View, records and people are given by number only.', $ask( 30, 'zl_file_group', array( 'batch_id' => (string) $bid, 'lead_ids' => '[1]', 'owner_user_id' => $bad ) )->data['message'], 'a number is digits' );
}
$pair = 'In Privacy View, leads and groups go only to you or your administrator.';
same( array( $pair, $pair, $pair ), array( $ask( 30, 'zl_file_group', array( 'batch_id' => (string) $bid, 'lead_ids' => '[1]', 'owner_user_id' => '2' ) )->data['message'], $ask( 30, 'zl_assign_leads', array( 'lead_ids' => wp_json_encode( $L ), 'assignee_id' => '2' ) )->data['message'], $ask( 30, 'zl_group_update', array( 'group_id' => (string) $bid, 'owner_user_id' => '2' ) )->data['message'] ), 'nothing goes to a colleague' );
same( array( 'In Privacy View, only your own groups are listed.', $closed, $closed ), array( $ask( 30, 'zl_groups_list', array( 'scope' => 'all' ) )->data['message'], $ask( 30, 'zl_update_contact_status', array( 'lead_id' => (string) $L[0], 'contact_status' => 'dropped' ) )->data['message'], $ask( 30, 'zl_group_update', array( 'group_id' => (string) $bid, 'group_state' => 'gone' ) )->data['message'] ), 'nor anything else than it is offered' );

/* ── its group ── */
$r = $ask( 30, 'zl_file_group', array( 'batch_id' => (string) $bid, 'lead_ids' => wp_json_encode( $L ), 'premise' => 'Benches for Casey Example' ) );
$clean( $r, 'filing it' );
same( array( 3, 'none', 'You' ), array( $r->data['filed'], $r->data['crm'], $r->data['owner_name'] ), 'filed to itself; nothing goes to the CRM' );
same( true, $ask( 30, 'zl_assign_leads', array( 'lead_ids' => wp_json_encode( array( $L[1] ) ), 'assignee_id' => '1' ) )->ok, 'one lead to its administrator' );
$r = $ask( 30, 'zl_log_call', array( 'lead_id' => (string) $L[0], 'outcome' => 'left_message', 'note' => 'Quincy will call Casey back' ) );
$clean( $r, 'a call' );
same( array( true, 'left_message', $L[0], 'contacted' ), array( $r->data['logged'], $r->data['outcome'], $r->data['lead']['id'], $r->data['lead']['contact_status'] ), 'a call logged' );
$r = $ask( 30, 'zl_group_leads', array( 'group_id' => (string) $bid ) );
$clean( $r, 'its group\'s leads' );
$by = array_column( $r->data['leads'], null, 'id' );
same( array( 'You', 'Your administrator', 30, 1 ), array( $by[ $L[0] ]['assigned_name'], $by[ $L[1] ]['assigned_name'], $by[ $L[0] ]['assigned_user_id'], $by[ $L[1] ]['assigned_user_id'] ), 'who has each' );
ok( 0 === strpos( $by[ $L[0] ]['last_event']['detail'], 'Called by You · Left a message · ' ), 'what happened last', $by[ $L[0] ]['last_event']['detail'] );
same( array( 1, 1, 'You', 'all' ), array( $r->data['group']['how']['left_message'], $r->data['group']['contacted'], $r->data['group']['created_by_name'], $r->data['group']['view'] ), 'and how it went' );
$r = $ask( 30, 'zl_groups_list', array( 'scope' => 'mine' ) );
$clean( $r, 'its groups' );
same( array( array( $bid ), array( $big ), 'mine' ), array( array_column( $r->data['groups'], 'id' ), array_column( $r->data['unfiled'], 'id' ), $r->data['scope'] ), 'its groups, and its search still to file' );
$r = $ask( 30, 'zl_group_update', array( 'group_id' => (string) $bid, 'premise' => 'Benches · Springfield' ) );
same( 'Benches · Springfield', $r->data['premise'], 'a town it searched for is not taken for a name' );
$wpdb->query( "UPDATE wp_zl_leads SET assigned_user_id = 2 WHERE id = {$L[2]}" );
$r = $ask( 30, 'zl_group_leads', array( 'group_id' => (string) $bid ) );
$by = array_column( $r->data['leads'], null, 'id' );
same( array( 0, ZDZ_Privacy_View::staff( 2 ) ), array( $by[ $L[2] ]['assigned_user_id'], $by[ $L[2] ]['assigned_name'] ), 'a colleague is a staff code' );

/* ── its emails ── */
ZL_Email_Words::$llm = function () { return array( 'json' => array( 'subject' => 'Your bench, Casey', 'body' => "Hi Casey,\n\nWe built the Example bench. Riley Sample has one too.\n\nRobin" ), 'model' => 'm' ); };
$mails = array();
ZL_Lead_Email::$mailer = function ( $to, $s, $b ) use ( &$mails ) { $mails[] = array( $to, $s, $b ); return true; };
$GLOBALS['zdz_test_user_roles'][1] = array( 'administrator' );
$r = $ask( 30, 'zl_draft_email', array( 'lead_id' => (string) $L[0] ) );
$clean( $r, 'a draft' );
$to = ZDZ_Privacy_View::customer( 'Casey Example' );
same( array( true, false, null, 'Send TEST to your administrator' ), array( $r->data['read_only'], $r->data['mail_app'], $r->data['heads_up'], $r->data['send']['label'] ), 'it can only read it, and its Send says where it goes' );
ok( 0 === strpos( $r->data['to_label'], $to . ' <' ) && false === strpos( $r->data['to_label'], '@' ) && false !== strpos( $r->data['subject'], 'Your bench, ' ), 'to a stand-in', $r->data['to_label'] );
same( $closed, $ask( 30, 'zl_send_lead_email', array( 'lead_id' => (string) $L[0], 'draft_id' => (string) $r->data['draft_id'], 'subject' => 'Mine' ) )->data['message'], 'it sends no words of its own' );

/* ── a status, and the end ── */
same( array( 'updated' => true, 'writeback' => array( 'posted' => false, 'queued' => false, 'reason' => 'privacy_view' ), 'group' => 'closed' ), ( function () use ( $ask, $L ) { $ask( 30, 'zl_update_contact_status', array( 'lead_id' => (string) $L[1], 'contact_status' => 'skipped' ) ); return $ask( 30, 'zl_update_contact_status', array( 'lead_id' => (string) $L[2], 'contact_status' => 'contacted' ) )->data; } )(), 'the last one worked closes its group; nothing for the CRM' );
same( array( 'deleted' => true, 'lead_count' => 5 ), $ask( 30, 'zl_delete_batch', array( 'batch_id' => (string) $big ) )->data, 'it may delete its own search' );

/* ── the coder itself ── */
$code = function ( $action, $data, $ok = true ) { return ZL_Privacy_View::code_reply( $action, $data, 30, $ok ); };
same( array( 'The search failed.', true ), array( $code( 'zl_poll_batch_progress', array( 'batch_id' => $bid, 'message' => 'The search stopped: SQL near Casey', 'closed_out' => 1 ) )['message'], $code( 'zl_poll_batch_progress', array( 'batch_id' => $bid, 'closed_out' => 1 ) )['closed_out'] ), 'why a search failed is another service\'s words' );
same( array( 'status' => 'error', 'pct' => 0 ), array_intersect_key( $code( 'zl_poll_batch_progress', array( 'batch_id' => $theirs, 'message' => 'x', 'pct' => 50 ) ), array( 'status' => 1, 'pct' => 1 ) ), 'a reply about a colleague\'s search is not passed on' );
same( array( array(), array( 'leads' => array(), 'batch' => array(), 'can_file' => false ), array( 'group' => array(), 'leads' => array() ), array() ), array( $code( 'zl_something_new', array( 'x' => 'Casey' ) ), $code( 'zl_get_batch_leads', array( 'batch' => array( 'id' => $theirs ), 'leads' => array( array( 'batch_id' => $theirs, 'first_name' => 'Casey' ) ) ) ), $code( 'zl_group_leads', array( 'group' => array( 'id' => $theirs ) ) ), $code( 'zl_group_update', array( 'id' => $theirs, 'premise' => 'Casey' ) ) ), 'nor one it has no words for' );
same( array( 'message' => $closed ), $code( 'zl_widget_batches', array( 'x' => 1 ), false ), 'a refusal without words says only that' );
same( array( 'message' => 'That email is already on its way.', 'unsure' => true ), $code( 'zl_send_lead_email', array( 'message' => 'That email is already on its way.', 'unsure' => true, 'draft_id' => 7 ), false ), 'one that may have gone says so' );
same( array( 'message' => 'That email was already sent.', 'closed' => true ), $code( 'zl_send_lead_email', array( 'message' => 'That email was already sent.', 'closed' => 1, 'recent_id' => 7 ), false ), 'and one that is done with' );
foreach ( array( 'not json', '', '[]', '{"data":"Casey"}' ) as $broken ) {
	$p = new ReflectionProperty( 'ZL_Privacy_View', 'pending' );
	$p->setAccessible( true );
	$p->setValue( null, array( 'action' => 'zl_widget_batches', 'uid' => 30 ) );
	same( '{"success":false,"data":{"message":"Not available in Privacy View."}}', $PV::code_output( $broken ), 'a reply that cannot be read is not sent' );
}
$p->setValue( null, array( 'action' => 'zl_delete_batch', 'uid' => 30 ) );
same( array( '', '', '{"success":true,"data":{"deleted":true,"lead_count":2}}', 'as it is' ), array( $PV::code_output( '{"success":true,"da', PHP_OUTPUT_HANDLER_FLUSH ), $PV::code_output( 'Casey', PHP_OUTPUT_HANDLER_CLEAN ), ( function () use ( $PV ) { $PV::code_output( '{"success":true,"data":{"deleted":1,', PHP_OUTPUT_HANDLER_FLUSH ); return $PV::code_output( '"lead_count":2,"name":"Casey"}}' ); } )(), $PV::code_output( 'as it is' ) ), 'a part is held, a cleaned one dropped, and only the end sends, once' );

/* ── the chat ── */
$GLOBALS['zdz_test_current_user'] = 30;
foreach ( array( 'lookup_for_zana', 'find_leads_for_zana', 'create_lead_from_zana', 'assign_leads_from_zana' ) as $verb ) {
	$r = ZL_ZANA_Bridge::$verb( array( 'query' => 'Casey' ) );
	same( array( false, true, 'privacy_view', array(), 'Not available in Privacy View.' ), array( $r['success'], $r['denied'], $r['error'], $r['leads'], $r['message'] ), 'the chat gives it no lead: ' . $verb );
}
$GLOBALS['zdz_test_current_user'] = 0;
same( array( true, true ), array( ZL_ZANA_Bridge::find_leads_for_zana( array( 'requesting_user_id' => 30, 'user_id' => 1 ) )['denied'], ZL_ZANA_Bridge::find_leads_for_zana( array( 'user_id' => '30' ) )['denied'] ), 'nor when nobody is signed in and the call is for it' );
$GLOBALS['zdz_test_current_user'] = 1;
same( true, ZL_ZANA_Bridge::find_leads_for_zana( array( 'user_id' => 1 ) )['success'], 'a colleague is answered as before' );

leads_harness_done( 'an account in Privacy View' );
