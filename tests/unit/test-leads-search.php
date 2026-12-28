<?php
/**
 * Leads: a search that runs in the background, from its first request to its end, on a real SQL database with the billing
 * system and the scoring scripted.
 *
 *   in time      every step fits in what is left of its request; an Ai step that does not is skipped or given up, said, and
 *                the search goes on with the person's own words;
 *   to its end   a search for a named salesperson becomes their lead group; any other waits for a person to pick and file;
 *                the cooldown starts for the leads that were filed, not for the ones that were found;
 *   once         a search that was closed out meanwhile stays closed: nothing is filed, a newer search's lock is left alone;
 *   watched      only by those who may see it; one that has gone silent is closed out, and says so.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-search.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';

/** The audit log keeps its lines. */
class ZDZ_Admin_Dashboard {
	public static $log = array();
	public static function log_action( $user_id, $type, $detail = '', $app = '', $meta = array() ) { self::$log[] = array( $user_id, $type, $detail, $app, $meta ); return true; }
}

/** The team, as the platform lists it: a person's initials are their code where no code was set. */
class ZDZ_Party {
	public static $people = array();
	public static function selectable_people( $args = array() ) { return self::$people; }
}

/** The generator: customers from a list, found and scored without asking anybody. */
class ZL_Lead_Generator {
	public static $customers = array( 'c1', 'c2', 'c3', 'c4', 'c5' );
	public static $ai        = true;
	public static $expand    = array( 'ai_used' => true, 'matched_names' => array( 'widget' ), 'keywords' => array( 'widgets' ), 'raw_keywords' => array( 'widgets' ) );
	public static $expand_s  = null;     // the seconds the Ai step was given
	public static $during    = null;     // something that happens while the last step runs
	public static $history   = array();
	public static $rejected  = array();
	public $last_create      = null;
	public function init_clients() {}
	public function has_ai() { return self::$ai; }
	public function fetch_invoices_page( $days, $page ) {
		$out = array();
		foreach ( self::$customers as $c ) {
			$out[] = array( 'customerid' => $c, 'lines' => array( array( 'name' => 'Widget' ) ) );
		}
		return array( 'invoices' => $out, 'total_pages' => 1 );
	}
	public function ai_expand_product_filter_from_names( $names, $filter, $seconds = 0 ) { self::$expand_s = $seconds; return self::$expand; }
	public function get_fb_client_cached( $c ) { return array(); }
	public function is_within_cooldown( $c ) { return false; }
	public function parse_purchase_history( $inv ) { return array( 'summary' => 'widget', 'items' => array(), 'total_value' => 100 ); }
	public function matches_product_filter( $c, $f ) { return true; }
	public function enrich_customer( $cid, $inv, &$why = null ) { return array( 'customer_id' => $cid, 'freshbooks_client_id' => $cid, 'email' => $cid . '@example.com', 'territory' => '', 'city' => 'Springfield' ); }
	public function filter_by_city_zip( $c, $z ) { return $c; }
	public function filter_by_spend( $c, $a, $b ) { return $c; }
	public function filter_by_territory( $c, $code ) { return $c; }
	public function score_lead( $c ) { return (float) ( 100 - (int) substr( $c['customer_id'], 1 ) ); }
	public function get_settings() { return array( 'leads_per_batch' => 4 ); }
	public function save_lead_to_db( $bid, $c, $score ) {
		$GLOBALS['wpdb']->insert( 'wp_zl_leads', array( 'batch_id' => $bid, 'freshbooks_client_id' => $c['freshbooks_client_id'], 'email' => $c['email'], 'first_name' => 'Casey', 'last_name' => strtoupper( $c['customer_id'] ), 'score' => $score, 'created_at' => '2026-03-02 15:05:00' ) );
	}
	public function update_lead_history( $c, $e, $b ) { self::$history[] = $c; }
	public function ai_strict_validate( $leads, $f ) {
		return array( 'passed' => array(), 'rejected' => array_map( function ( $l ) { return array( 'id' => (int) $l['id'] ); }, array_filter( $leads, function ( $l ) { return in_array( $l['freshbooks_client_id'], self::$rejected, true ); } ) ), 'ai_used' => true );
	}
	public function ai_refine_descriptions( $leads ) { return $leads; }
	public function ai_batch_summary( $bid ) {
		if ( self::$during ) {
			call_user_func( self::$during, (int) $bid );
		}
		return 'A summary.';
	}
}

leads_harness_load( array(
	'class-zl-admin.php', 'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php', 'class-zl-poe-client.php', 'class-zl-nutshell-writeback.php',
	'class-zl-lead-groups.php', 'class-zl-lead-calls.php', 'class-zl-lead-recovery.php', 'class-zl-progress.php', 'class-zl-rejection-ledger.php', 'class-zl-copy-shortlist.php', 'class-zl-dashboard.php',
) );
global $wpdb;
$D = new ZL_Dashboard();
ZL_Lead_Groups::$kicker = function () {};
leads_person( 1, 'Alex', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );
leads_person( 2, 'Jordan', 'zdz_sales', array( 'zl_salesperson_code' => 'JB' ) );
leads_person( 3, 'Sam Riley', 'zdz_sales' );
leads_person( 4, 'Morgan', 'zdz_sales' );
leads_person( 9, 'Front counter', 'zdz_general' );

/* ── how long a request has ── */
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 30;
$left = ZL_Dashboard::request_seconds_left();
ok( $left >= 63 && $left <= 65, 'a request that began 30 seconds ago has 65 left of its 110, less 15 for what comes after', $left );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 500;
same( 1, ZL_Dashboard::request_seconds_left(), 'one that is out of time says 1, because 0 would mean "no limit"' );
add_filter( 'zl_request_budget_seconds', function () { return 600; } );
ok( ZL_Dashboard::request_seconds_left() > 80, 'a host that allows more is told so by a filter' );
remove_all_filters( 'zl_request_budget_seconds' );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );

/* ── one search, request by request ── */
$post = array( 'is_test' => '0', 'salesperson' => 'JB', 'lookback_days' => '365', 'product_filter' => 'widgets', 'city_zip_filter' => 'springfield', 'spend_min' => '2000' );
/** Follow the site's requests to itself until none is waiting; the last batch's id. */
$relay = function () use ( $D ) {
	while ( $q = array_shift( $GLOBALS['leads_requests'] ) ) {
		$b = $q[1]['body'];
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		if ( in_array( $b['action'], array( 'zl_bg_enrich_chunk', 'zl_bg_finalize' ), true ) ) {
			leads_call( array( $D, 'ajax_' . substr( $b['action'], 3 ) ), 0, array( 'batch_id' => (string) $b['batch_id'], 'relay_token' => $b['relay_token'] ) );
		}
	}
	return (int) $GLOBALS['wpdb']->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
};
$start = function ( $uid, $p ) use ( $D ) {
	$GLOBALS['leads_requests'] = array();
	$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
	return leads_call( array( $D, 'ajax_start_background' ), $uid, $p );   // (its first answer is printed: the search runs on after it)
};
$progress = function ( $bid ) { return get_transient( 'zl_batch_progress_' . $bid ); };
$start( 1, $post );
same( 1, count( $GLOBALS['leads_requests'] ), 'the first request hands over to the next one' );
ok( ZL_Lead_Generator::$expand_s >= 90 && ZL_Lead_Generator::$expand_s <= 95, 'the Ai step is given what is left of it', ZL_Lead_Generator::$expand_s );
ok( null !== ZL_Poe_Client::seconds_left() && ZL_Poe_Client::seconds_left() <= 95, 'as is every Ai call of the request', ZL_Poe_Client::seconds_left() );
$bid = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
$b   = leads_row( 'zl_batches', $bid );
same( array( '1', '365', '0', 'running', null ), array( $b['created_by'], $b['lookback_days'], $b['pv_test'], $b['status'], $b['filed_at'] ), 'a search knows who ran it and how far back it looked' );
same( 'A search is already running (#' . $bid . '). Wait until it is done, then try again.', $start( 1, $post )->data, 'one at a time' );
$GLOBALS['leads_requests'] = array( array( '', array( 'body' => array( 'action' => 'zl_bg_enrich_chunk', 'batch_id' => $bid, 'relay_token' => get_transient( 'zl_batch_' . $bid . '_relay_token' ) ) ) ) );
same( $bid, $relay(), 'the relay runs' );
$b = leads_row( 'zl_batches', $bid );
same( array( 'complete', '4' ), array( $b['status'], $b['total_leads'] ), 'what the first request saved is read back by the next, and the search finds its leads' );
$line = end( ZDZ_Admin_Dashboard::$log );
same( array( 1, 'lead_generator', "Search complete: {$b['batch_tag']}, 4 leads", 'leads' ), array_slice( $line, 0, 4 ), 'the audit log names who ran it, though nobody is signed in when it ends' );
same( array( '2', '1', 'Widgets · Springfield · $2,000+' ), array( $b['owner_user_id'], $b['filed_by'], $b['premise'] ), 'a search for a named salesperson is filed to them, by whoever ran it' );
same( 'Complete: 4 leads found. Filed to Jordan as "Widgets · Springfield · $2,000+".', $progress( $bid )['message'], 'and says so' );
same( array( '2', 'queued' ), array( $wpdb->get_var( "SELECT MIN(assigned_user_id) FROM wp_zl_leads WHERE batch_id = {$bid}" ), $wpdb->get_var( "SELECT MIN(ns_state) FROM wp_zl_leads WHERE batch_id = {$bid}" ) ), 'its leads are theirs, and wait for the CRM' );
same( array( 4, array() ), array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_zl_lead_history WHERE last_batch_id = {$bid}" ), ZL_Lead_Generator::$history ), 'the cooldown starts when leads are filed, not when they are found' );
same( false, get_transient( 'zl_batch_lock_1' ), 'and the person may run another' );

/* no service area is set: everybody is a salesperson's customer, whatever territory the person has by name */
$wpdb->query( 'DELETE FROM wp_zl_lead_history' );
$wpdb->query( "UPDATE wp_zl_batches SET closed_at = '2026-03-03 00:00:00'" );
update_option( 'zl_salespeople', wp_json_encode( array( array( 'code' => 'JB', 'name' => 'Jordan', 'territories' => 'JB' ) ) ) );
$start( 1, $post );
$bid = $relay();
same( array( 'complete', '4' ), array( leads_row( 'zl_batches', $bid )['status'], leads_row( 'zl_batches', $bid )['total_leads'] ), 'a search for one person finds the same without a service area' );
same( array(), ZL_Dashboard::territories_of( 'JB' ), 'no territory to keep to' );
delete_option( 'zl_salespeople' );

/* everybody's: a person picks */
$wpdb->query( 'DELETE FROM wp_zl_lead_history' );
$wpdb->query( "UPDATE wp_zl_batches SET closed_at = '2026-03-03 00:00:00'" );
$start( 2, array( 'salesperson' => '' ) + $post );
$bid = $relay();
$b   = leads_row( 'zl_batches', $bid );
same( array( 'complete', null, '0' ), array( $b['status'], $b['filed_at'], $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zl_lead_history' ) ), 'a search for everybody waits to be picked and filed; no cooldown starts' );
same( 'Complete: 4 leads found.', $progress( $bid )['message'], 'its last words' );
/* a test */
$start( 1, array( 'is_test' => '1' ) + $post );
$bid = $relay();
same( array( 'complete', '3', null ), array( leads_row( 'zl_batches', $bid )['status'], leads_row( 'zl_batches', $bid )['total_leads'], leads_row( 'zl_batches', $bid )['filed_at'] ), 'a test finds three and is filed by a person too' );

/* a code nobody has */
$start( 1, array( 'salesperson' => 'ZZ' ) + $post );
$bid = $relay();
same( array( 'complete', null, 'Complete: 4 leads found. Not filed: nobody who uses the app has the salesperson code ZZ, so a lead admin must file it.' ), array( leads_row( 'zl_batches', $bid )['status'], leads_row( 'zl_batches', $bid )['filed_at'], $progress( $bid )['message'] ), 'a code nobody has: it waits, and says for whom' );
/* no codes at all: the roster is the team */
ZDZ_Party::$people = array( array( 'id' => 3, 'name' => 'Sam Riley', 'initials' => 'SR' ), array( 'id' => 4, 'name' => 'Morgan', 'initials' => 'M' ) );
same( array( 3, 2, 0 ), array( ZL_Lead_Groups::person_for_code( 'sr' ), ZL_Lead_Groups::person_for_code( 'JB' ), ZL_Lead_Groups::person_for_code( 'XX' ) ), 'where no list was set up, a person\'s initials are their code' );
ZDZ_Party::$people[] = array( 'id' => 5, 'name' => 'Sam Robin', 'initials' => 'SR' );
same( 0, ZL_Lead_Groups::person_for_code( 'SR' ), 'unless two people share them' );
array_pop( ZDZ_Party::$people );
update_option( 'zl_salespeople', wp_json_encode( array( array( 'code' => 'SR', 'name' => 'South region', 'territories' => 'S' ) ) ) );
same( 0, ZL_Lead_Groups::person_for_code( 'SR' ), 'where a list was, its codes are not anybody\'s initials' );
delete_option( 'zl_salespeople' );
same( 0, ZL_Lead_Groups::person_for_code( '_ALL_' ), 'and "everybody" is nobody' );

/* ── the Ai step ran out of time ── */
$say = function ( $expand ) use ( $start, $relay, $progress, $post, $D ) {
	ZL_Lead_Generator::$expand = $expand + array( 'ai_used' => false, 'matched_names' => array(), 'keywords' => array( 'widgets' ), 'raw_keywords' => array( 'widgets' ) );
	$seen = array();
	$start( 1, array( 'salesperson' => '' ) + $post );
	$m = new ReflectionMethod( 'ZL_Dashboard', 'no_ai_words' );
	$m->setAccessible( true );
	$bid = $relay();
	return array( leads_row( 'zl_batches', $bid )['status'], $m->invoke( null, 'widgets', ZL_Lead_Generator::$expand ) );
};
same( array( 'complete', 'The Ai did not answer in time, so "widgets" is matched by its own words.' ), $say( array( 'timed_out' => true ) ), 'an Ai that does not answer in time: said, and the search ends all the same' );
same( array( 'complete', 'There was no time left to ask the Ai, so "widgets" is matched by its own words.' ), $say( array( 'timed_out' => true, 'no_time' => true ) ), 'or was never asked' );
same( array( 'complete', 'The Ai step failed, so "widgets" is matched by its own words.' ), $say( array() ), 'or failed' );

/* ── nothing found ── */
ZL_Lead_Generator::$rejected = array( 'c1', 'c2', 'c3', 'c4', 'c5' );
$start( 1, $post );
$bid = $relay();
$b   = leads_row( 'zl_batches', $bid );
same( array( 'no_matches', '0', null, false ), array( $b['status'], $b['total_leads'], $b['filed_at'], get_transient( 'zl_batch_lock_1' ) ), 'a search whose leads were all turned away found none: no empty group' );
$line = end( ZDZ_Admin_Dashboard::$log );
ok( 1 === $line[0] && 0 === strpos( $line[2], 'Search without a match: ' ) && false === stripos( json_encode( $line ), 'widgets' ) && false !== strpos( (string) $b['error_message'], 'widgets' ), 'the audit log says so without the filter somebody typed, which may be a name', $line );
ZL_Lead_Generator::$rejected  = array();
ZL_Lead_Generator::$customers = array();
$start( 1, $post );
$bid = $relay();
ok( 'failed' === leads_row( 'zl_batches', $bid )['status'] && false === get_transient( 'zl_batch_lock_1' ), 'no invoices at all is a fault, and lets the person try again' );
ZL_Lead_Generator::$customers = array( 'c1', 'c2' );

/* ── closed out while its last step ran ── */
ZL_Lead_Generator::$during = function ( $bid ) {
	$GLOBALS['wpdb']->query( "UPDATE wp_zl_batches SET status = 'failed', error_message = 'closed out' WHERE id = {$bid}" );
	set_transient( 'zl_batch_lock_1', 999 );   // and the person has started another
};
$start( 1, $post );
$bid = $relay();
$b   = leads_row( 'zl_batches', $bid );
same( array( 'failed', null, 999 ), array( $b['status'], $b['filed_at'], get_transient( 'zl_batch_lock_1' ) ), 'it stays closed: nothing is filed, and the newer search keeps its lock' );
ZL_Lead_Generator::$during = null;
delete_transient( 'zl_batch_lock_1' );

/* a hop that arrives after the end */
$start( 1, $post );
$bid  = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
$hop  = $GLOBALS['leads_requests'][0][1]['body'];
$wpdb->query( "UPDATE wp_zl_batches SET status = 'failed' WHERE id = {$bid}" );
$GLOBALS['leads_requests'] = array();
foreach ( array( 'ajax_bg_enrich_chunk', 'ajax_bg_finalize' ) as $fn ) {
	leads_call( array( $D, $fn ), 0, array( 'batch_id' => (string) $bid, 'relay_token' => $hop['relay_token'] ) );
}
same( array( array(), null ), array( $GLOBALS['leads_requests'], $wpdb->get_var( "SELECT id FROM wp_zl_leads WHERE batch_id = {$bid}" ) ), 'an ended search is not carried on' );
same( 'Invalid relay token', leads_call( array( $D, 'ajax_bg_enrich_chunk' ), 0, array( 'batch_id' => (string) $bid, 'relay_token' => 'x' ) )->data, 'nor anything without its token' );
delete_transient( 'zl_batch_lock_1' );

/* ── watching ── */
$poll = function ( $uid, $bid ) use ( $D ) { return leads_call( array( $D, 'ajax_poll_batch_progress' ), $uid, array( 'batch_id' => (string) $bid ) ); };
$start( 1, $post );
$bid = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
$r   = $poll( 1, $bid );
same( array( 'running', 600 ), array( $r->data['status'], $r->data['dead_after_s'] ), 'a search at work' );
same( array( 'That search is not one you can follow.', 'Not available on the shared device.', true ), array( $poll( 4, $bid )->data, $poll( 9, $bid )->data, $poll( 2, $bid )->ok ), 'followed by whoever ran it and the salesperson it is for, nobody else' );
same( false, $poll( 1, $bid . '; --' )->ok, 'a malformed number is refused' );
$quiet = function ( $bid, $s ) {
	foreach ( array( 'zl_batch_progress_' . $bid => 'updated', ZL_Test_Key::of( $bid ) => 'updated_at' ) as $k => $f ) {
		$p = get_transient( $k );
		if ( is_array( $p ) ) {
			$p[ $f ] = time() - $s;
			set_transient( $k, $p );
		}
	}
};
/** Where the progress tracker keeps a search's record. */
class ZL_Test_Key {
	public static function of( $bid ) {
		$m = new ReflectionMethod( 'ZL_Progress', 'key' );
		$m->setAccessible( true );
		return $m->invoke( null, $bid );
	}
}
$quiet( $bid, 500 );
same( array( 'running', true ), array( $poll( 1, $bid )->data['status'], $poll( 1, $bid )->data['stalled'] ), 'quiet for eight minutes: slow, not dead' );
$quiet( $bid, 700 );
$p = get_transient( ZL_Test_Key::of( $bid ) );
$p['updated_at'] = time() - 30;
set_transient( ZL_Test_Key::of( $bid ), $p );
same( 'running', $poll( 1, $bid )->data['status'], 'one of its two signs of life is enough' );
$quiet( $bid, 700 );
$r = $poll( 1, $bid );
same( array( 'error', true, false, 'This search stopped before it finished: nothing was heard from it for 12 minutes, so it has been closed out. Run it again when you are ready.' ), array( $r->data['status'], $r->data['closed_out'], $r->data['stalled'], $r->data['message'] ), 'silent for more than ten: closed out, and said' );
same( array( 'failed', false, false ), array( leads_row( 'zl_batches', $bid )['status'], get_transient( 'zl_batch_lock_1' ), get_transient( 'zl_batch_' . $bid . '_cchunk_0' ) ), 'the person may run another, and its working data is gone' );
$r = $poll( 2, $bid );
same( array( 'error', true ), array( $r->data['status'], $r->data['closed_out'] ), 'a second screen is told the same' );
delete_transient( 'zl_batch_progress_' . $bid );
same( 'This search stopped before it finished: nothing was heard from it for 12 minutes, so it has been closed out. Run it again when you are ready.', $poll( 1, $bid )->data['message'], 'even long after' );

/* its last line was lost, but it had finished */
foreach ( array( 'complete' => array( 'complete', false, 'This search has finished. Tap Refresh to see it.' ), 'failed' => array( 'error', true, 'This search stopped before it finished and has been closed out. Run it again when you are ready.' ) ) as $end => $want ) {
	$start( 1, $post );
	$bid = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
	$wpdb->query( "UPDATE wp_zl_batches SET status = '{$end}' WHERE id = {$bid}" );
	$quiet( $bid, 700 );
	$r = $poll( 1, $bid );
	same( $want, array( $r->data['status'], $r->data['closed_out'], $r->data['message'] ), 'a stale line is not believed: ' . $end );
	delete_transient( 'zl_batch_lock_1' );
}
same( $bid ? 'failed' : '', leads_row( 'zl_batches', $bid )['status'], 'and changes nothing' );
add_filter( 'zl_batch_silent_dead_after_seconds', function () { return 0; } );
$start( 1, $post );
$bid = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
$quiet( $bid, 9000 );
same( 'running', $poll( 1, $bid )->data['status'], '0 switches it off' );

leads_harness_done( 'a background search' );
