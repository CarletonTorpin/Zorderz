<?php
/**
 * Test Projects of a Privacy View account: what becomes of its test estimate, who knows of it, and what it never reaches.
 * With the real marks of Estimates and the real Schedule.
 *
 *   - without one on the site, every query of the app is the one it always was;
 *   - its Project is marked before it exists, and is seen by the account and the administrator it may message, by no other
 *     administrator, not the shop, not the shared device, not cron;
 *   - so are its jobs, its visit and everything counted, searched, matched or told; the CRM, the logs and Territories never
 *     hear of one;
 *   - an accepted one is dealt with once, and its administrator told once;
 *   - it does not travel with the company's data.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-pv-tests.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
define( 'ZEST_APP_ID', 'estimate-creator' );
define( 'ZEST_NONCE', 'zest_nonce' );
require_once dirname( __DIR__, 2 ) . '/estimate/includes/class-zest-privacy-view.php';
foreach ( array( 'notes', 'notify', 'crm', 'accept-notice', 'my-counts', 'installed-counts', 'upcoming', 'project-orders', 'project-next', 'project-sweep', 'project-signal', 'supplier-invoices', 'chat-bridge', 'sign-homes', 'sealed', 'user-log', 'ajax', 'marketing' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/class-zjob-' . $f . '.php';
}
foreach ( array( 'request-guard', 'service-breaker', 'sweep' ) as $f ) {
	require_once dirname( __DIR__, 4 ) . '/zorderz/inc/class-zdz-' . $f . '.php';
}
require_once dirname( __DIR__, 2 ) . '/estimate/includes/class-zest-book.php';
require_once dirname( __DIR__, 2 ) . '/scheduler/includes/class-zsch-privacy-view.php';
ZJOB_Project_Orders::install();
final class ZDZ_Usage { public static $n = array(); public static function record( $app, $what, $ref = 0 ) { self::$n[] = $what; } }
ZJOB_Supplier_Invoices::install();
ZJOB_User_Log::install();
Zjob_Project_Signal::ensure_schema();
foreach ( array( 'pv_test BIGINT NOT NULL DEFAULT 0', 'pv_removed_at DATETIME', 'accepted_by BIGINT NOT NULL DEFAULT 0', 'accepted_source VARCHAR(20)', 'salesperson VARCHAR(50)' ) as $col ) {
	$wpdb->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN ' . $col );
}

/** Whoever the alert router was told to tell. */
final class ZDZ_Alert_Router {
	public static $sent = array();
	public static function send( $type, $to, $title, $text, $more = array() ) { self::$sent[] = compact( 'type', 'to', 'title', 'text', 'more' ); return array( 'in_app' ); }
}
/** A CRM that takes whatever it is given. */
final class Pvt_CRM implements ZJOB_CRM_Provider {
	public static $asked = array();
	public function available(): bool { return true; }
	public function create_child_lead( array $job ): array { self::$asked[] = array( 'lead', (int) $job['id'] ); return array( 'ok' => true, 'child_lead_id' => 900 + (int) $job['id'], 'steps' => array(), 'error' => '' ); }
	public function post_completion_note( array $job, array $photo_links, bool $verified, int $worker_id ): array { self::$asked[] = array( 'done', (int) $job['id'] ); return array( 'ok' => true, 'error' => '', 'steps' => array() ); }
	public function post_eta_note( array $job, string $eta, int $worker_id ): array { self::$asked[] = array( 'eta', (int) $job['id'] ); return array( 'ok' => true, 'error' => '' ); }
	public function close_child_lead( array $job, int $actor_id, bool $auto = false ): array { self::$asked[] = array( 'close', (int) $job['id'] ); return array( 'ok' => true, 'error' => '', 'steps' => array() ); }
	public function resolve_contact_info( int $contact_id ): array { return array( 'address' => '', 'phone' => '', 'business' => '' ); }
}
add_filter( 'zdz_job_crm_provider', static function () { return new Pvt_CRM(); } );
ZJOB_Project_PV_Test::init();
ZJOB_Accept_Notice::init();
Zjob_Project::init();
ZJOB_Project_Locate::init();

const PARTNER = 22; // the administrator the account may message
const OTHER   = 23; // another administrator
const SECOND  = 78; // another account in Privacy View
$GLOBALS['people'][ PARTNER ] = array( 'Taylor Example', array( 'administrator' ) );
$GLOBALS['people'][ OTHER ]   = array( 'Jamie Example', array( 'administrator' ) );
$GLOBALS['people'][ SECOND ]  = array( 'Second Viewer', array( 'administrator' ) );
$GLOBALS['pv']                = array( VIEWER, SECOND );
$GLOBALS['partner']           = PARTNER;
$GLOBALS['roster']            = array( MORGAN, ALEX, JORDAN, CASEY, RILEY, QUINN, SAM, ROBIN, DEVIN, BLAKE, DEVICE, PARTNER, OTHER, VIEWER, SECOND );
$P = 'ZJOB_Project_PV_Test';

/** A test estimate, as Estimates leaves it. */
$test_estimate = static function ( int $of, array $more = array() ) use ( $wpdb ): int {
	static $n = 0;
	$n++;
	$wpdb->insert( 'wp_zest_estimates', $more + array( 'customer_name' => 'Test Customer ' . $n, 'customer_street' => '', 'customer_city' => '', 'customer_state' => '', 'customer_zip' => '', 'doc_number' => 'TEST-' . $n, 'created_by' => $of, 'pv_test' => $of, 'created_at' => '2026-10-05 09:00:00' ) );
	$id = $wpdb->insert_id;
	ZEST_Privacy_View::cols_changed();
	return $id;
};
$count = static function ( string $sql ) use ( $wpdb ): int { return (int) $wpdb->get_var( $sql ); };
/** What a new request would find. */
$new = static function (): void { flush_all(); ZEST_Privacy_View::cols_changed(); };

list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '12 Sample St', array( 'status' => 'accepted', 'accepted_at' => '2026-10-04 09:00:00' ) );
list( $eB, $B ) = quote( JORDAN, 'Riley Sampleford', '14 Sample St' );
$jA = job( $eA, ALEX, SAM, 'Casey Exampleton', '12 Sample St, Springfield, NY 10001' );
$jB = job( $eB, JORDAN, ROBIN, 'Riley Sampleford', '14 Sample St, Springfield, NY 10001' );
$wpdb->query( "UPDATE wp_zdz_work_items SET state = 'active'" );

section( 'A site with no test Project' );
/** Everything that lists, counts, searches or matches, for these people. */
$walk = static function () use ( $eA, $A, $jA ): array {
	$out = array();
	foreach ( array( MORGAN, OTHER, ALEX, RILEY, SAM, DEVIN, DEVICE, 0 ) as $u ) {
		$GLOBALS['me'] = $u;
		$out[]         = array(
			Zjob_Project::list_for( $u, array( 'reading' => true, 'confirmed' => true ) ), ZJOB_Jobs::list_for( $u ), ZJOB_Jobs::count_closable_pending( $u ),
			ZJOB_My_Next::read( strtotime( '2026-10-10 12:00:00 UTC' ), $u ), ZJOB_Jobs::rollup_for_estimate( $eA, $u ), Zjob_Project_Visibility::relationship( $u, (array) Zjob_Project::get( $A ) ),
			ZJOB_Installs::from_capability( array( 'date' => '2026-10-10', 'points' => array( array( 40.7, -73.9 ) ), 'user_id' => $u ) ), Zjob_Appointment_Link::search( 'Sample', $u ),
		);
	}
	$GLOBALS['me'] = 0;
	return array( $out, ZJOB_Jobs::test_jobs_summary(), ZJOB_Project_Locate::place( $A ), Zjob_Project::unminted_estimate_ids( 50 ), ZJOB_Photo_Match::find( (array) ZJOB_Jobs::get( $jA ) ), ZJOB_Project_Homes::client_of( $A, array() ) );
};
$log = static function ( int $ready ) use ( $wpdb, $walk, $new ): array {
	$GLOBALS['options'][ ZJOB_Project_PV_Test::OPT_READY ] = $ready;
	$new();
	$wpdb->log = array();
	$got       = $walk();
	return array( preg_replace( "/'20\d\d-\d\d-\d\d \d\d:\d\d:\d\d'/", "'then'", $wpdb->log ), $got );
};
$log( 0 );
$log( 1 ); // the first walk also fills what is kept for a while
list( $q0, $r0 ) = $log( 0 );
list( $q1, $r1 ) = $log( 1 );
same( 1, (int) get_option( $P::OPT_READY ), 'the table is there, and says that it holds nothing' );
same( $q0, $q1, 'every query is the one it is without this part, and there is none more' );
ok( count( $q1 ) > 60 && ! preg_grep( '/project_tests/', $q1 ), '  over ' . count( $q1 ) . ' queries, none of the marks', count( $q1 ) );
same( json_encode( $r0 ), json_encode( $r1 ), 'and every answer' );
same( array( '', '' ), array( $P::sql( MORGAN ), $P::jobs_sql( 0 ) ), 'the added words are none' );

section( 'A test estimate becomes a Project' );
$e1 = $test_estimate( VIEWER );
$wpdb->log = array();
$T  = Zjob_Project::ensure_for_estimate( $e1 );
ok( Zdz_Ulid::is_valid( $T ), 'it does, under a text id', $T );
$writes = array_values( preg_grep( '/^\s*INSERT INTO `?wp_(zjob_project_tests|zdz_work_items)`?/', $wpdb->log ) );
ok( 2 === count( $writes ) && false !== strpos( $writes[0], 'project_tests' ) && false !== strpos( $writes[0], $T ) && false !== strpos( $writes[1], $T ), 'the mark is written first, with the id the Project then gets', $writes );
$row = $wpdb->get_row( "SELECT * FROM wp_zjob_project_tests WHERE project_id = '{$T}'", ARRAY_A );
same( array( (string) VIEWER, 'own', (string) $e1 ), array( $row['account_id'], $row['how'], $row['estimate_id'] ), 'whose it is, and of which estimate' );
same( array( VIEWER, 2 ), array( Zjob_Project::created_by( $T ), (int) get_option( $P::OPT_READY ) ), 'made by the account' );
same( $T, Zjob_Project::ensure_for_estimate( $e1 ), 'asked again: the same one' );
$new();
same( array( VIEWER, 0 ), array( $P::of( $T ), $P::of( $A ) ), 'it is the account\'s, and an ordinary one is nobody\'s' );
same( VIEWER, $P::of( (array) Zjob_Project::get( $T ) ), 'by its row too' );

section( 'Which test estimates become none' );
$why  = '';
$none = static function ( int $e, string $what, string $because ) use ( $P, $new ): void {
	$new();
	$why = '';
	$x   = $P::for_new_project( $e, $why );
	same( array( -1, '' ), array( $x, Zjob_Project::ensure_for_estimate( $e ) ), $what );
	ok( false !== strpos( $why, $because ), '  and the log says why', $why );
};
$none( $test_estimate( VIEWER, array( 'pv_removed_at' => '2026-10-06 09:00:00' ) ), 'one the account removed', 'removed' );
$none( $test_estimate( VIEWER, array( 'created_by' => ALEX ) ), 'one somebody else made', 'not made by' );
$none( $test_estimate( ALEX ), 'one of an account that is not in Privacy View', 'not in Privacy View' );
$none( $test_estimate( VIEWER, array( 'customer_name' => 'Casey Exampleton' ) ), 'one whose customer does not carry the test mark', 'test mark' );
$wpdb->fail = 'SELECT pv_test, pv_removed_at';
$e2         = $test_estimate( VIEWER );
$new();
$why = '';
same( -1, $P::for_new_project( $e2, $why ), 'one whose mark cannot be read now', array( $why ) );
$wpdb->fail = '';
$new();
$T2 = Zjob_Project::ensure_for_estimate( $e2 );
ok( '' !== $T2, '  and it is made once it can' );
$GLOBALS['options'][ $P::OPT_READY ] = 0;
$new();
$e3 = $test_estimate( VIEWER );
same( '', Zjob_Project::ensure_for_estimate( $e3 ), 'none while Jobs has no table to keep the mark in' );
$GLOBALS['options'][ $P::OPT_READY ] = 2;
$new();
// A request that ended between the mark and the Project: the mark is taken up as it is.
$left = Zdz_Ulid::generate();
$wpdb->insert( 'wp_zjob_project_tests', array( 'project_id' => $left, 'account_id' => VIEWER, 'how' => 'own', 'estimate_id' => $e3, 'made_by' => VIEWER, 'made_at' => '2026-10-05 10:00:00' ) );
$new();
same( $left, Zjob_Project::ensure_for_estimate( $e3 ), 'a mark left behind is taken up, not made twice' );
same( 1, $count( "SELECT COUNT(*) FROM wp_zjob_project_tests WHERE estimate_id = {$e3}" ), '  one mark, one Project' );

section( 'Who knows of it' );
$sees = static function ( string $pid ): array {
	$out = array();
	foreach ( array( VIEWER, PARTNER, OTHER, MORGAN, SECOND, ALEX, CASEY, RILEY, SAM, DEVIN, DEVICE, 0 ) as $u ) {
		flush_all();
		$listed = in_array( $pid, array_column( Zjob_Project::list_for( $u, array( 'reading' => true, 'confirmed' => true ) ), 'id' ), true );
		$opened = Zjob_Project_Visibility::may_view_project( $u, (array) Zjob_Project::get( $pid ) );
		$used   = Zjob_Project_Visibility::actor_may_use_project( $u, (array) Zjob_Project::get( $pid ) );
		if ( $listed || $opened || $used ) {
			$out[] = array( $u, $listed && $opened && $used );
		}
	}
	return $out;
};
same( array( array( VIEWER, true ), array( PARTNER, true ) ), $sees( $T ), 'the two, listed, opened and worked on; nobody else, an owner or another administrator either' );
$GLOBALS['partner'] = OTHER;
same( array( array( VIEWER, true ), array( OTHER, true ) ), $sees( $T ), 'another administrator chosen: they are, and the one before no longer' );
$GLOBALS['partner'] = 0;
same( array( array( VIEWER, true ) ), $sees( $T ), 'none chosen: the account alone' );
$GLOBALS['partner'] = PARTNER;
$GLOBALS['me']      = MORGAN;
$new();
same( array( '', false, false ), array( Zjob_Project_Visibility::personal_tie( MORGAN, array( 'id' => $T, 'participants' => array( MORGAN ) ) ), Zjob_Project_Visibility::decide_money( MORGAN, array( 'id' => $T ) ), ZJOB_Project_People::may_confirm( MORGAN, $T ) ), 'no tie, no money, no say in its people' );
$chip = static function ( int $u ) use ( $new ): array {
	$GLOBALS['me'] = $u;
	$new();
	return array_column( whole_list( $u )['rows'], 'test', 'id' );
};
same( array( array( $T => true ), array( $T => true ), array() ), array( array_intersect_key( $chip( VIEWER ), array( $T => 1 ) ), array_intersect_key( $chip( PARTNER ), array( $T => 1 ) ), $chip( OTHER ) ), 'on the list it says so to the two, and nobody else learns that there are any' );
$r = ask( array( 'ZJOB_Projects_Ajax', 'ajax_detail' ), OTHER, array( 'project_id' => $T ) );
$m = ask( array( 'ZJOB_Projects_Ajax', 'ajax_detail' ), OTHER, array( 'project_id' => Zdz_Ulid::generate() ) );
same( array( 404, $m->data ), array( $r->code_, $r->data ), 'asked by its id, the answer is the one for a Project that is not there' );

section( 'While the marks cannot be read' );
$new();
$wpdb->fail = 'FROM wp_zjob_project_tests';
$GLOBALS['options'][ $P::OPT_READY ] = 2;
ok( ! $P::sees( MORGAN, $T ) && ! $P::sees( VIEWER, $T ) && $P::hides_job( MORGAN, (array) ZJOB_Jobs::get( $jA ) ), 'nobody is shown a Project or a job' );
ok( false !== strpos( $P::sql( MORGAN ), 'NOT IN ( SELECT' ), 'and a list carries the question itself' );
try {
	$P::of( $T );
	ok( false, 'of() must not answer' );
} catch ( RuntimeException $e ) {
	ok( true, 'and who asks is told that it is not known' );
}
$wpdb->fail = '';
$new();

section( 'Its jobs' );
$data = array( 'customer_name' => 'Test Customer 1', 'estimate_id' => $e1, 'component' => 'service', 'parent_lead_id' => 555, 'crm_contact_id' => 556 );
same( array( 0, 0, 0 ), array( ZJOB_Jobs::create( $data + array( 'assigned_user_id' => SAM ), PARTNER ), ZJOB_Jobs::create( $data + array( 'assigned_user_id' => VIEWER ), OTHER ), ZJOB_Jobs::create( $data + array( 'assigned_user_id' => ALEX ), ALEX ) ), 'only from one of the two to one of the two' );
$ledger  = $count( 'SELECT COUNT(*) FROM wp_zjob_user_log' );
$j1      = ZJOB_Jobs::create( $data + array( 'assigned_user_id' => VIEWER ), PARTNER );
$j       = (array) ZJOB_Jobs::get( $j1 );
ok( $j1 > 0, 'then it is made' );
same( array( '0', '0' ), array( $j['parent_lead_id'], $j['crm_contact_id'] ), 'with no lead and no contact, whatever the page sent' );
same( $T, Zjob_Project::of_job( $j1 ), 'and joins its Project' );
same( $ledger, $count( 'SELECT COUNT(*) FROM wp_zjob_user_log' ), 'nothing of it in the log every administrator reads' );
$knows = static function () use ( $j1, $new ): array {
	$out = array();
	foreach ( array( VIEWER, PARTNER, OTHER, MORGAN, RILEY, ALEX, SAM, DEVICE ) as $u ) {
		$new();
		$row = (array) ZJOB_Jobs::get( $j1 );
		$yes = array( in_array( $j1, array_map( 'intval', array_column( ZJOB_Jobs::list_for( $u ), 'id' ) ), true ), ZJOB_Scope::can_see( $u, $row ), ZJOB_Jobs::actor_can_manage( $u, $row ) );
		if ( array_filter( $yes ) ) {
			$out[ $u ] = $yes;
		}
	}
	return $out;
};
same( array( VIEWER => array( true, true, true ), PARTNER => array( true, true, true ) ), $knows(), 'listed, seen and managed by the two alone' );
$new();
same( array( 0, 1 ), array( ZJOB_Jobs::rollup_for_estimate( $e1, MORGAN )['total'], ZJOB_Jobs::rollup_for_estimate( $e1, PARTNER )['total'] ), 'its estimate\'s count of jobs too' );
ok( ! ZJOB_Jobs::reassign( $j1, SAM, PARTNER ) && ZJOB_Jobs::reassign( $j1, PARTNER, PARTNER ) && ZJOB_Jobs::reassign( $j1, VIEWER, PARTNER ), 'handed on only between the two' );
same( array( 'not_found', 'not_found', 'not_found' ), array( ZJOB_Jobs::set_eta( $j1, 'on_my_way', MORGAN )['error'], ZJOB_Jobs::worker_complete( $j1, array( 1 ), array(), OTHER )['error'], ZJOB_Jobs::close_job( $j1, MORGAN )['error'] ), 'for any other administrator it is not there' );
same( 0, ZJOB_Jobs::test_jobs_summary()['count'], '"Clear test jobs" does not count it' );
ZJOB_Jobs::clear_test_jobs( MORGAN );
same( 'open', ZJOB_Jobs::get( $j1 )['status'], '  nor clear it' );

section( 'What it never reaches' );
ZJOB_CRM::provider()->create_child_lead( (array) ZJOB_Jobs::get( $j1 ) );
ZJOB_CRM::provider()->post_eta_note( array( 'id' => $j1 ), 'on_my_way', VIEWER );
ZJOB_CRM::provider()->close_child_lead( (array) ZJOB_Jobs::get( $j1 ), 0, true );
same( array(), Pvt_CRM::$asked, 'the CRM is asked nothing of it, whichever way' );
ZJOB_CRM::provider()->post_eta_note( (array) ZJOB_Jobs::get( $jA ), 'on_my_way', SAM );
same( array( array( 'eta', $jA ) ), Pvt_CRM::$asked, '  and of an ordinary job as before' );
$wpdb->insert( 'wp_zjob_project_orders', array( 'project_id' => $T, 'form' => 'x', 'po' => 'PO1099' ) );
same( array( '', $A ), array( ZJOB_Supplier_Invoices::decide( array( 'kind' => 'job', 'why' => '' ), array( $T ) )['project_id'], ZJOB_Supplier_Invoices::decide( array( 'kind' => 'job', 'why' => '' ), array( $T, $A ) )['project_id'] ), 'a supplier\'s bill never lands on it' );
ok( ! ZJOB_Supplier_Invoices::match_by_hand( 1, $T, 'by hand', PARTNER ), '  by hand either' );
$wpdb->query( 'DELETE FROM wp_zjob_project_orders' );
same( null, ZJOB_Project_People::ask_installer( $T, array( array( 'name' => 'Example' ) ) ), 'Territories is not asked who should do it' );
$told = 0;
add_action( 'zjob_installer_confirmed', static function () use ( &$told ) { $told++; } );
foreach ( array( VIEWER, PARTNER, SAM ) as $u ) {
	$GLOBALS['roster'][] = $u;
}
ok( is_wp_error( ZJOB_Project_People::set( $T, 'installer', SAM, PARTNER, 7 ) ), 'nobody else is confirmed on it' );
$ids = static function ( $r ): array { return array_map( 'strval', array_keys( $r['projects'] ) ); };
$now = strtotime( '2026-10-10 12:00:00 UTC' );
$usage = static function ( string $pid ): array { ZDZ_Usage::$n = array(); ZJOB_Project_Orders::act( PARTNER, 'start', $pid, array( 'form' => 'materials' ) ); return ZDZ_Usage::$n; };
$GLOBALS['me'] = PARTNER;
same( array( array( 'order_started' ), array() ), array( $usage( $A ), $usage( $T ) ), 'an order on it is not counted as use' );
$GLOBALS['me'] = 0;
$wpdb->query( 'DELETE FROM wp_zjob_project_orders' );
$dm = array();
add_filter( 'zim_dm_send', static function ( $x, $from, $to ) { $GLOBALS['dm'][] = $to; return array( 'message_id' => 1 ); }, 10, 5 );
ZJOB_Notify::job_assigned( array( 'assigned_user_id' => SAM ) + (array) ZJOB_Jobs::get( $j1 ), PARTNER );
ZJOB_Notify::ready_to_close( array( 'created_by' => ALEX ) + (array) ZJOB_Jobs::get( $j1 ), VIEWER );
ZJOB_Notify::project_note( (array) Zjob_Project::get( $T ), PARTNER, ALEX, 'A word' );
same( array(), $dm, 'no message of it goes to anybody else' );
ZJOB_Notify::job_assigned( (array) ZJOB_Jobs::get( $j1 ), PARTNER );
same( array( VIEWER ), $dm, '  and the one who holds the job gets theirs' );
$asks = static function ( callable $do, string $what ) use ( $wpdb, $new ): int { $new(); $wpdb->log = array(); $do(); return count( array_filter( preg_grep( $what, $wpdb->log ), static function ( $q ) { return false !== strpos( $q, 'wp_zjob_project_tests WHERE how' ); } ) ); };
$wpdb->query( "UPDATE wp_zdz_jobs SET scheduled_start_utc = '2026-10-10 14:00:00', scheduled_end_utc = '2026-10-10 16:00:00', scheduled_tz = 'America/New_York' WHERE id = {$jA}" );
place( '12 Sample St, Springfield, NY 10001', array( 40.7, -73.9 ) );
photo( SAM, array( 40.7, -73.9 ), '2026-10-10 10:30:00', array( 'meta' => array( 'gps_accuracy' => 5 ) ) );
same( 1, $asks( static function () use ( $jA ) { ZJOB_Photo_Match::find( (array) ZJOB_Jobs::get( $jA ) ); }, '/scheduled_start_utc BETWEEN/' ), 'a doubt about a photo never comes from one' );
same( 1, $asks( static function () { ZJOB_Board::needs_day( MORGAN ); }, '/sold_at/' ), 'the week board\'s sold work leaves it out before the cut' );
$n1  = ZJOB_Installed_Counts::count_mine( PARTNER, array(), array( 'from_utc' => '2026-01-01 00:00:00', 'to_utc' => '2027-12-31 00:00:00' ) );
$wpdb->query( "UPDATE wp_zdz_jobs SET status = 'done', closed_at = '2026-10-10 12:00:00' WHERE id = {$j1}" );
on_step( $T, 'seller', PARTNER );
$new();
same( array( 0, 0 ), array( $n1['by_jobs'], ZJOB_Installed_Counts::count_mine( PARTNER, array(), array( 'from_utc' => '2026-01-01 00:00:00', 'to_utc' => '2027-12-31 00:00:00' ) )['by_jobs'] ), 'finished, it counts as nobody\'s sale' );
$wpdb->query( "UPDATE wp_zdz_jobs SET status = 'open', closed_at = NULL WHERE id = {$j1}" );
$wpdb->query( 'DELETE FROM wp_zjob_project_people' );
$wpdb->query( "UPDATE wp_zest_estimates SET doc_number = '1077' WHERE id IN ({$eA},{$e1})" );
$up = photo( ALEX, null, '2026-10-10 10:00:00', array( 'source_app' => 'estimate-creator', 'source_ref' => 'est-1077-p0123456789' ) );
$new();
same( array( $A ), ZJOB_Photo_Relevance::links( array( $up ) )[ $up ]['projects'], 'an estimate\'s photo is never tied to a test of the same number' );
$wpdb->query( "UPDATE wp_zest_estimates SET doc_number = 'TEST-1' WHERE id = {$e1}" );
$new();
ZJOB_Part_Stage::refresh( array( $A, $T, $T2 ) );
$mine = $ids( ZJOB_My_Next::read( $now, MORGAN ) );
ok( in_array( $A, $mine, true ) && ! array_intersect( array( $T, $T2 ), $mine ) && in_array( $T, $ids( ZJOB_My_Next::read( $now, PARTNER ) ), true ) && ! in_array( $T, $ids( ZJOB_My_Next::read( $now ) ), true ), 'My next reads it for the two alone' );
same( array( '', '' ), array( ZJOB_Project_Homes::client_of( $T, array( array( 'crm_contact_id' => 5 ) ) ), ZJOB_Project_Homes::home_key( ZJOB_Project_Homes::client_of( $T, array( array( 'crm_contact_id' => 5 ) ) ), '12 Sample St' ) ), 'it stands on a card of its own, in no home' );
place( '12 Sample St, Springfield, NY 10001', array( 40.7, -73.9 ) );
$wpdb->update( 'wp_zdz_jobs', array( 'customer_address' => '12 Sample St, Springfield, NY 10001' ), array( 'id' => $j1 ) );
$new();
$at = ZJOB_Project_Locate::place( $T );
ZJOB_Project_Locate::place( $A );
same( array( true, array( $A ) ), array( $at['is_test'], array_column( (array) ZJOB_Project_Locate::near( 40.7, -73.9, 200 ), 'project_id' ) ), 'nothing near its address is ever matched to it' );
$say = ZJOB_Chat_Bridge::handoff_from_chat( array( 'user_id' => VIEWER, 'assignee' => 'Sam Example', 'confirmed' => true ) );
same( 'forbidden', $say['error'], 'the account hands off nothing from the chat' );
ok( ! ZJOB_Project_Refs::put( $A, 'estimate', (string) $e1 ) && ! ZJOB_Project_Refs::put( $T, 'estimate', (string) $eB ), 'a test estimate joins no ordinary Project, and an ordinary one no test' );

section( 'An id that came to be used again' );
$wpdb->query( "UPDATE wp_zest_estimates SET pv_test = 0, customer_name = 'Morgan Sampleton', customer_street = '99 Example Rd', status = 'accepted' WHERE id = {$e2}" );
$new();
$f = Zjob_Project::customer_facts( $T2 );
same( array( '', '' ), array( $f['name'], $f['address'] ), 'nothing of the other row is read for the test Project' );
same( array( '', '' ), array( Zjob_Project::quote_state( $T2 ), Zjob_Project::estimate_date( $T2 ) ), '  not its state, not its day' );
same( '', Zjob_Project::ensure_for_estimate( $e2 ), 'and the other row is not joined to it' );

section( 'The calendar' );
$bundle = static function ( int $u, string $pid ): array { flush_all(); return Zjob_Schedule_Context::compose( array(), array( 'ns' => 'project', 'ref_id' => $pid, 'actor' => $u ) ); };
$GLOBALS['options'][ ZSCH_PV_Test::COL_OPTION ] = 0;
$shut = $bundle( VIEWER, $T );
same( array( false, $P::w_not_yet() ), array( $shut['ok'] ?? null, $shut['error'] ?? '' ), 'while the Schedule cannot hide a visit the two are told so' );
same( array(), $bundle( MORGAN, $T ), '  and nobody else learns that there is such a Project' );
same( $P::w_not_yet(), ZJOB_Jobs::set_schedule( $j1, '2027-03-02 09:00', 60, PARTNER )['error'], '  its job gets no time either' );
$GLOBALS['options'][ ZSCH_PV_Test::COL_OPTION ] = 1;
$yes = $bundle( PARTNER, $T );
same( array( VIEWER, VIEWER ), array( $yes['pv_test'] ?? 0, $yes['prefill']['owner_id'] ?? 0 ), 'once it can, the sheet is told whose test it is, and starts with who holds the job' );
ok( ! isset( $bundle( ALEX, $A )['pv_test'] ), 'an ordinary Project\'s is as it was' );
$s = ZJOB_Jobs::set_schedule( $j1, '2027-03-02 09:00', 60, PARTNER );
ok( ! empty( $s['ok'] ), 'the job\'s time is made', $s );
same( VIEWER, ZSCH_PV_Test::of( array( 'id' => (int) $s['appt_id'] ) ), '  as a test visit, marked by the Schedule itself' );
$raw = ZSCH_Appointments::get_raw( (int) $s['appt_id'] );
same( array( true, true, false, false ), array( ZSCH_PV_Test::sees( VIEWER, $raw ), ZSCH_PV_Test::sees( PARTNER, $raw ), ZSCH_PV_Test::sees( MORGAN, $raw ), ZSCH_PV_Test::sees( ALEX, $raw ) ), '  seen by the two alone' );
$v = ZSCH_Appointments::create( ALEX, array( 'title' => 'An ordinary visit', 'start_local' => '2027-03-03 09:00:00', 'end_local' => '2027-03-03 10:00:00', 'time_zone' => 'America/New_York', 'calendar_scope' => 'shared', 'owner_id' => ALEX ) );
$new();
same( array( false, false, true ), array( $P::visit_fits( (array) ZSCH_Appointments::get_raw( (int) $v['id'] ), $T ), $P::visit_fits( $raw, $A ), $P::visit_fits( $raw, $T ) ), 'an ordinary visit is not linked to a test Project, nor a test visit to an ordinary one' );
same( 'forbidden_project', Zjob_Appointment_Link::attach( $T, (int) $s['appt_id'], MORGAN )['error'] ?? '', 'nobody else links one' );
$booked = ZJOB_Jobs::set_schedule( $j1, '2027-03-04 09:00', 60, PARTNER );
same( array( true, (int) $s['appt_id'] ), array( ! empty( $booked['ok'] ), (int) $booked['appt_id'] ), 'moved, it stays the one visit' );
same( VIEWER, ZSCH_PV_Test::of( array( 'id' => (int) $s['appt_id'] ) ), '  and stays a test' );

section( 'Accepted' );
ZDZ_Alert_Router::$sent = array();
$wpdb->query( $wpdb->prepare( "UPDATE wp_zest_estimates SET status = 'accepted', accepted_at = %s, accepted_by = %d, accepted_source = 'manual' WHERE id = %d", ( new DateTimeImmutable( '-1 hour', wp_timezone() ) )->format( 'Y-m-d H:i:s' ), VIEWER, $e1 ) );
$new();
ZJOB_Accept_Notice::on_accepted( $wpdb->get_row( "SELECT * FROM wp_zest_estimates WHERE id = {$e1}", ARRAY_A ), 'manual', array() );
same( array(), ZDZ_Alert_Router::$sent, 'the ordinary notice steps aside' );
$pass = $P::accept_pass();
same( array( 'found' => 1, 'done' => 1, 'told' => 1 ), $pass, 'the pass finds it' );
same( array( PARTNER ), array_column( ZDZ_Alert_Router::$sent, 'to' ), 'and tells its administrator, nobody else' );
ok( false === strpos( json_encode( ZDZ_Alert_Router::$sent ), 'Customer' ), '  without the customer\'s name' );
$new();
same( array( 'found' => 0, 'done' => 0, 'told' => 0 ), $P::accept_pass(), 'once' );
$e7 = $test_estimate( VIEWER );
Zjob_Project::ensure_for_estimate( $e7 );
$wpdb->query( "UPDATE wp_zest_estimates SET accepted_at = '2026-12-01 09:00:00', pv_removed_at = '2026-12-02 09:00:00' WHERE id = {$e7}" );
$new();
same( 0, $P::accept_pass()['found'], 'and never one the account removed' );
$e4 = $test_estimate( VIEWER, array( 'status' => 'accepted', 'accepted_at' => ( new DateTimeImmutable( '-1 hour', wp_timezone() ) )->format( 'Y-m-d H:i:s' ), 'accepted_by' => PARTNER, 'customer_street' => '5 Example Ave', 'customer_city' => 'Springfield',
	'items_json' => json_encode( array( array( 'description' => 'Example Widget', 'sub_description' => 'white', 'qty' => 2, 'unit_price' => 10 ), array( 'description' => 'Repair a gadget', 'sub_description' => '', 'qty' => 1, 'unit_price' => 0 ), array( 'description' => 'Location: 5 Example Ave', 'sub_description' => '', 'qty' => 1, 'unit_price' => 0 ) ) ) ) );
$e5 = $test_estimate( VIEWER, array( 'status' => 'accepted', 'accepted_at' => ( new DateTimeImmutable( '-30 hours', wp_timezone() ) )->format( 'Y-m-d H:i:s' ), 'accepted_by' => VIEWER ) );
$e6 = $test_estimate( VIEWER, array( 'status' => 'accepted', 'accepted_at' => '2026-10-06 09:00:00', 'customer_name' => 'No mark at all' ) );
$new();
same( array( $e6, $e5, $e4 ), array_values( array_intersect( $P::unminted(), array( $e4, $e5, $e6 ) ) ), 'the sweep finds the tests that have no Project, the newest first' );
ZDZ_Alert_Router::$sent = array();
Zjob_Project_Sweep::run();
$new();
same( array( 2, array() ), array( $count( "SELECT COUNT(*) FROM wp_zjob_project_tests WHERE estimate_id IN ({$e4},{$e5},{$e6}) AND accept_done_at IS NOT NULL" ), ZDZ_Alert_Router::$sent ), 'both are made and dealt with; nobody hears of what they accepted themselves, or of old news; one that waits holds up nothing' );

same( 1, $count( "SELECT COUNT(*) FROM wp_zdz_jobs WHERE estimate_id = {$e1}" ), 'where there is a job already, none is added' );
$made = $wpdb->get_results( "SELECT * FROM wp_zdz_jobs WHERE estimate_id = {$e4} ORDER BY id", ARRAY_A );
same( array( array( 'other', '2', '2 x Example Widget white' ), array( 'service', '1', '1 x Repair a gadget' ) ), array_map( static function ( $r ) { return array( $r['component'], $r['qty'], $r['notes'] ); }, $made ), 'else one for each kind of work its lines name, and none for where it is' );
same( array( array( VIEWER, PARTNER, '5 Example Ave, Springfield' ) ), array_values( array_unique( array_map( static function ( $r ) { return array( (int) $r['assigned_user_id'], (int) $r['created_by'], $r['customer_address'] ); }, $made ), SORT_REGULAR ) ), '  given to the account by its administrator, who signs it off' );
same( array( 1, 'active' ), array( $count( "SELECT COUNT(*) FROM wp_zdz_jobs WHERE estimate_id = {$e5}" ), ( static function () use ( $e1 ) { ZJOB_Jobs::change_status( (int) $GLOBALS['wpdb']->get_var( "SELECT id FROM wp_zdz_jobs WHERE estimate_id = {$e1}" ), 'in_progress', PARTNER ); return Zjob_Project::get_raw( Zjob_Project::find_by_origin( 'estimate', (string) $e1 ) )['state']; } )() ), 'one in all when they name none; and the Project follows its job' );

section( 'An administrator marks an ordinary Project' );
$press = static function ( int $u, string $pid, int $account, string $nonce = 'good' ): Answer { return ask( array( 'ZJOB_Project_PV_Test', 'ajax_mark' ), $u, array( 'project_id' => $pid, 'account' => (string) $account ), $nonce ); };
same( array( 403, 403, 403, 403 ), array( $press( ALEX, $B, VIEWER )->code_, $press( VIEWER, $B, VIEWER )->code_, $press( DEVICE, $B, VIEWER )->code_, $press( MORGAN, $B, VIEWER, 'bad' )->code_ ), 'only an administrator, never the account itself, and only from the app\'s own page' );
same( array( 400, 400, 404 ), array( $press( MORGAN, $B, ALEX )->code_, $press( PARTNER, $T, VIEWER )->code_, $press( MORGAN, $T, VIEWER )->code_ ), 'only for an account in Privacy View; never on its own test, which for others is not there' );
$r = $press( MORGAN, $B, VIEWER );
ok( $r->ok && VIEWER === $r->data['test']['marked'], 'marked', $r->data );
$new();
same( array( 0, VIEWER, true, false ), array( $P::of( $B ), $P::marked_for( $B ), $P::is_for( $B, VIEWER ), $P::is_for( $B, SECOND ) ), 'a test for that account and no other' );
same( array( true, true, true ), array( Zjob_Project_Visibility::may_view_project( JORDAN, (array) Zjob_Project::get( $B ) ), Zjob_Project_Visibility::may_view_project( OTHER, (array) Zjob_Project::get( $B ) ), ZJOB_Scope::can_see( ROBIN, (array) ZJOB_Jobs::get( $jB ) ) ), 'everybody sees it as before' );
$GLOBALS['people'][ VIEWER ][1] = array( 'zdz_viewer' ); // an account whose role opens nothing by itself
$new();
same( array( 'oversight', 'none', false ), array( Zjob_Project_Visibility::relationship( VIEWER, (array) Zjob_Project::get( $B ), false ), Zjob_Project_Visibility::relationship( VIEWER, (array) Zjob_Project::get( $A ), false ), Zjob_Project_Visibility::decide_money( VIEWER, (array) Zjob_Project::get( $B ) ) ), 'the account may work on this one, without its amounts, and on no other' );
$GLOBALS['people'][ VIEWER ][1] = array( 'administrator' );
$GLOBALS['me'] = VIEWER;
$new();
$tells = static function ( string $pid, int $u ) { $x = ZJOB_Notes_Anchor::project( null, $pid, $u ); return is_array( $x ) ? $x['marked_test'] : null; };
same( array( true, true, false ), array( $tells( $B, VIEWER ), $tells( $T, VIEWER ), $tells( $A, VIEWER ) ), 'Notes, Receipts and the Schedule are told that it may write there' );
$GLOBALS['me'] = SECOND;
$new();
same( false, $tells( $B, SECOND ), '  and another such account that it may not' );
same( array( false, true, null ), array( $P::view( $B, ALEX ) !== null, $P::view( $B, MORGAN )['can_mark'], $P::view( $B, JORDAN ) ), 'only who can change the mark is shown it' );
ok( $press( MORGAN, $B, 0 )->ok && 0 === $P::marked_for( $B ), 'and it is taken off again' );

section( 'The account itself' );
$PVC = 'ZJOB_Privacy_View';
$GLOBALS['me'] = VIEWER;
$lists = static function () use ( $PVC ): array { return array( $PVC::allowed_apps( array( 'projects' ) ), $PVC::allowed_ajax( array( 'x' ) ), $PVC::ajax_keys( array( 'x' => array() ) ) ); };
same( array( array( 'projects' ), array( 'x' ), array( 'x' => array() ) ), $lists(), 'nothing is opened to it by itself' );
$GLOBALS['options'][ $PVC::MODE_OPTION ] = 'on';
same( array( array( 'projects', 'jobs' ), array( 'x', 'zjob_my_next', 'zjob_marketing' ), array( 'zjob_my_next' => array(), 'zjob_marketing' => array( 'older', 'mine', 'now' ), 'x' => array() ) ), $lists(), 'opened: the Jobs tile and two requests, each with its own fields' );
same( array( 'jobs' ), $PVC::app_only( array() ), 'its verbs stay closed in the chat' );
function wp_doing_ajax() { return true; }
$gate = static function ( string $action, int $u ) use ( $PVC ): int {
	$GLOBALS['me'] = $u;
	$_REQUEST      = array( 'action' => $action );
	try { $PVC::guard(); } catch ( Answer $a ) { return $a->code_; } finally { $_REQUEST = array(); $GLOBALS['me'] = VIEWER; }
	return 200;
};
same( array( 200, 200, 200, 200, 403, 403, 403, 403, 200, 200 ), array( $gate( 'zjob_my_next', VIEWER ), $gate( 'zjob_marketing', VIEWER ), $gate( 'zdz_jobs_projects_list', VIEWER ), $gate( 'zdz_jobs_project_detail', VIEWER ), $gate( 'zjob_list', VIEWER ), $gate( 'zjob_assignees', VIEWER ), $gate( 'zjob_project_test_mark', VIEWER ), $gate( 'ZJOB_create', VIEWER ), $gate( 'zjob_list', MORGAN ), $gate( 'zsch_pv_book', VIEWER ) ), 'the app refuses it everything else, and nobody else anything' );
$GLOBALS['options'][ $PVC::MODE_OPTION ] = 'off';
same( array( 403, 200 ), array( $gate( 'zjob_my_next', VIEWER ), $gate( 'zdz_jobs_projects_list', VIEWER ) ), 'closed again, the tile\'s requests are too' );
$GLOBALS['options'][ $PVC::MODE_OPTION ] = 'on';
$group = static function ( string $key, string $step, string $app, array $more = array() ): array {
	return $more + array( 'key' => $key, 'step' => $step, 'label' => 'Three test leads wait', 'why' => 'Say who takes them', 'when' => '2026-10-09 10:00:00', 'project' => array( 'id' => '', 'code' => '', 'customer' => '', 'city' => '' ), 'start' => array( 'app' => $app, 'options' => array( 'group' => 3 ), 'label' => 'Open Leads' ) );
};
add_filter( 'zdz_jobs_my_next_group_steps', static function ( $s ) { return array_merge( $s, array( 'mkt_finish', 'trailer_drop' ) ); } );
add_filter( 'zdz_jobs_my_next_groups', static function ( $items, $u ) use ( $group ) {
	return array_merge( $items, array( $group( 'leads:3', 'leads', 'leads' ), $group( 'leads:4', 'leads', 'estimate-creator' ), $group( 'mkt:1', 'mkt_finish', 'route-planner' ), $group( 'mkt:2', 'trailer_drop', 'route-planner' ), $group( 'leads:5', 'leads', 'leads', array( 'upcoming' => true ) ) ) );
}, 10, 2 );
$wpdb->log = array();
$n = ask( array( 'ZJOB_My_Next', 'ajax' ), VIEWER, array() );
same( array( array( 'leads:3', 'mkt:1' ), array(), array() ), array( array_column( $n->data['present'], 'key' ), $n->data['later'], $n->data['past'] ), 'My next holds what other apps give it of its own, to do now, and no more' );
same( array(), $wpdb->log, '  and no Project, no job and nobody of the team is read for it' );
ok( count( ask( array( 'ZJOB_My_Next', 'ajax' ), MORGAN, array() )->data['present'] ) >= 3, '  everybody else\'s is as it was' );
$open = static function ( string $pid ): array { return (array) ask( array( 'ZJOB_Projects_Ajax', 'ajax_detail' ), VIEWER, array( 'project_id' => $pid ) )->data; };
$d    = $open( $T );
same( array( 'Test Customer 1', array( 'line' => 'Your test project. Only you and your administrator see it.', 'can_mark' => false, 'marked' => 0, 'accounts' => array() ) ), array( $d['project']['customer_name'], $d['test'] ), 'its own test Project opens with the made-up customer as written, and says what it is' );
same( 'Customer-A', $open( $A )['project']['customer_name'], '  any other Project\'s customer stays a pseudonym' );
$GLOBALS['options'][ ZSCH_Privacy_View::MODE_OPTION ] = 'look';
same( array( 'work', '' ), array( $d['next']['main']['key'], $d['next']['main']['go'] ), 'it may only read what comes next' );
$GLOBALS['options'][ ZSCH_Privacy_View::MODE_OPTION ] = 'book';
$p4 = Zjob_Project::find_by_origin( 'estimate', (string) $e4 );
same( array( 'book', 'book' ), array( $open( $p4 )['next']['main']['key'], $open( $p4 )['next']['main']['go'] ), 'let book in the Schedule, it books its own test\'s visit from here, its job or not' );
$press( MORGAN, $B, VIEWER );
$wpdb->query( "UPDATE wp_zest_estimates SET status = 'accepted', accepted_at = '2026-10-06 09:00:00' WHERE id = {$eB}" );
same( array( 'book', '' ), array( $open( $B )['next']['main']['go'], $open( $A )['next']['main']['go'] ), '  and one marked for it, and no other' );
$long = array_filter( array_merge( ZJOB_Project_Next::phrases(), $P::phrases() ), static function ( $x ) { return mb_strlen( $x ) > 60 || ! preg_match( '/\A[\p{L} ,.\'&\/()\-]+\z/u', $x ) || preg_match_all( '/\p{L}+/u', $x ) < 2; } );
same( array(), array_values( $long ), 'every line it is told is one the platform keeps as written' );

section( 'Its photos' );
$real = static function ( int $mid, int $u = VIEWER ) use ( $PVC ): bool { $was = $GLOBALS['me']; $GLOBALS['me'] = $u; flush_all(); $x = $PVC::real_photo( false, array( 'id' => $mid ) ); $GLOBALS['me'] = $was; return $x; };
$on = photo( VIEWER, null );
ZJOB_Media::attach( $j1, $on, array( 'method' => 'asserted', 'confidence' => 'confirmed', 'actor_id' => VIEWER ) );
$put = static function ( string $pid, int $mid ) use ( $wpdb ): void { $wpdb->insert( 'wp_zdz_project_media', array( 'project_id' => $pid, 'media_id' => $mid, 'how' => 'hand', 'added_by' => MORGAN, 'added_at' => '2026-10-10 10:00:00' ) ); };
$marked = photo( MORGAN, null );
$put( $B, $marked );
$both = photo( MORGAN, null );
$put( $T, $both );
$put( $A, $both );
$loose = photo( VIEWER, null );
same( array( true, true, false, false ), array( $real( $on ), $real( $marked ), $real( $both ), $real( $loose ) ), 'one on its test Project, its own or marked, is shown as it is; one that is on an ordinary Project too, or on none, is not' );
same( array( false, true ), array( $real( $on, SECOND ), $real( $on, MORGAN ) ), 'another such account is not shown it; and who is not one is told that it is a test\'s' );
ZJOB_Media::attach( $jA, $on, array( 'method' => 'geo', 'confidence' => 'suggested' ) );
ok( ! $real( $on ), 'a mere suggestion for an ordinary job is a doubt, and closes it' );
$wpdb->query( "UPDATE wp_zdz_job_media SET detached_at = '2026-10-11 10:00:00' WHERE job_id = {$jA}" );
ok( $real( $on ), '  until somebody says no to it' );
$for = photo( VIEWER, null, '2026-10-10 10:00:00', array( 'meta' => array( 'job_id' => $jA ) ) );
$put( $T, $for );
$rp = photo( VIEWER, null, '2026-10-10 10:00:00', array( 'source_app' => 'zdz-route-planner' ) );
$put( $T, $rp );
ok( ! $real( $for ) && ! $real( $rp ), 'one taken for an ordinary job never is; and for the Route Planner\'s own its app answers' );
ok( true === $PVC::real_photo( true, array() ) && ! $PVC::real_photo( false, array() ) && ! $PVC::real_photo( null, 'x' ), 'another app\'s yes stays, and nothing is a yes by itself' );
flush_all();
$wpdb->fail = 'wp_zdz_job_media';
ok( ! $real( $marked ), 'nor what cannot be read' );
$wpdb->fail = '';
$press( MORGAN, $B, 0 );
ok( ! $real( $marked ), 'and with the mark gone its photos are closed again' );
$GLOBALS['me'] = 0;
$new();

section( 'What Prep asks' );
$wpdb->query( "UPDATE wp_zest_estimates SET doc_number = '1001', billing_doc_num = '1001', billing_doc_id = '5001' WHERE id = {$eA}" );
$press( MORGAN, $B, VIEWER );
$wpdb->query( "UPDATE wp_zest_estimates SET doc_number = '1002', billing_doc_num = '1002', billing_doc_id = '5002' WHERE id = {$eB}" );
Zdz_Flow_Refs::put( $B, 'lead', 'record', '7002' );
Zdz_Flow_Refs::put( $A, 'lead', 'record', '7001' );
$new();
same( array( 'lead' => array( 7001 => 0, 7002 => VIEWER ), 'fb_id' => array( 5001 => 0, 5002 => VIEWER ), 'fb_num' => array( 1001 => 0, 1002 => VIEWER, 999 => 0 ) ),
	$P::tests_for_keys( array( 'lead' => array( '7001', '7002', 'x', '-1' ), 'fb_id' => array( 5001, '5002' ), 'fb_num' => array( '1001', '1002', '999', array() ) ) ), 'which of its leads and estimates are tests, and whose; what is no number is left out' );
$wpdb->insert( 'wp_zest_estimates', array( 'customer_name' => 'Another real one', 'doc_number' => '1002', 'created_by' => ALEX ) );
$new();
same( 0, $P::tests_for_keys( array( 'fb_num' => array( '1002' ) ) )['fb_num'][1002], 'a number a real estimate carries too is no test\'s' );
$new();
$wpdb->fail = "entity IN ('lead','record')";
try {
	$P::tests_for_keys( array( 'lead' => array( '7002' ) ) );
	ok( false, 'a failed read must not be an answer' );
} catch ( RuntimeException $e ) {
	ok( true, 'a failed read is no answer' );
}
$wpdb->fail = '';
$press( MORGAN, $B, 0 );
$new();

section( 'The company\'s data file' );
$all = static function ( string $t ) use ( $wpdb ): array { return $wpdb->get_results( "SELECT * FROM wp_{$t}", ARRAY_A ); };
$own = array_column( $wpdb->get_results( "SELECT project_id FROM wp_zjob_project_tests WHERE how = 'own'", ARRAY_A ), 'project_id' );
ok( count( $own ) >= 4, 'there are test Projects', $own );
$wpdb->query( 'CREATE TABLE wp_zdz_notes ( id INTEGER PRIMARY KEY, anchor_kind TEXT, anchor_id TEXT, share TEXT )' );
$wpdb->query( 'CREATE TABLE wp_zdz_note_done ( note_id INTEGER, user_id INTEGER )' );
foreach ( array( 1 => $T, 2 => $A ) as $id => $pid ) {
	$wpdb->insert( 'wp_zdz_notes', array( 'id' => $id, 'anchor_kind' => 'project', 'anchor_id' => $pid, 'share' => 'job' ) );
	$wpdb->insert( 'wp_zdz_note_done', array( 'note_id' => $id, 'user_id' => VIEWER ) );
}
$leaks = array();
foreach ( array_keys( $P::KEPT ) as $t ) {
	$rows = $all( $t );
	$kept = apply_filters( 'zdz_export_table_rows', $rows, $t );
	$text = (string) json_encode( $kept );
	foreach ( $own as $pid ) {
		if ( false !== strpos( $text, $pid ) ) {
			$leaks[] = $t;
		}
	}
	if ( count( $kept ) !== (int) apply_filters( 'zdz_export_table_count', count( $rows ), $t ) ) {
		$leaks[] = $t . ': the count is another';
	}
}
same( array(), $leaks, 'no table of this app carries one, and the page that offers the file counts none' );
foreach ( array( 'zsch_appointments', 'zsch_participants', 'zsch_change_log' ) as $t ) {
	$rows = $all( $t );
	$kept = ZSCH_PV_Test::export_rows( $rows, $t );
	$key  = 'zsch_appointments' === $t ? 'id' : 'appointment_id';
	ok( ! in_array( (string) $s['appt_id'], array_column( $kept, $key ), true ) && count( $kept ) === (int) ZSCH_PV_Test::export_count( count( $rows ), $t ), 'nor the Schedule\'s: ' . $t, array( count( $rows ), count( $kept ) ) );
}
ok( in_array( (string) $v['id'], array_column( ZSCH_PV_Test::export_rows( $all( 'zsch_appointments' ), 'zsch_appointments' ), 'id' ), true ), '  whose ordinary visits travel' );
$wpdb->query( 'CREATE TABLE wp_zdz_notifications ( id INTEGER PRIMARY KEY, source_meta TEXT )' );
foreach ( array( array( 'plugin' => 'jobs', 'source_id' => $e1, 'project_id' => $T ), array( 'plugin' => 'jobs', 'source_id' => $j1 ), array( 'plugin' => 'jobs', 'source_id' => $eA, 'project_id' => $A ), array( 'plugin' => 'jobs', 'source_id' => $jA ), array( 'plugin' => 'leads', 'source_id' => $j1 ) ) as $x ) {
	$wpdb->insert( 'wp_zdz_notifications', array( 'source_meta' => json_encode( $x ) ) );
}
same( array( array( '3', '4', '5' ), 3 ), array( array_column( apply_filters( 'zdz_export_table_rows', $all( 'zdz_notifications' ), 'zdz_notifications' ), 'id' ), apply_filters( 'zdz_export_table_count', 5, 'zdz_notifications' ) ), 'nor what the bell said of one' );
$ev = apply_filters( 'zdz_export_table_rows', $all( 'zdz_job_events' ), 'zdz_job_events' );
ok( count( $all( 'zdz_job_events' ) ) > count( $ev ), 'its jobs\' history stays behind too', array( count( $all( 'zdz_job_events' ) ), count( $ev ) ) );
$jb = array_column( apply_filters( 'zdz_export_table_rows', $all( 'zdz_jobs' ), 'zdz_jobs' ), 'id' );
ok( ! in_array( (string) $j1, $jb, true ) && in_array( (string) $jA, $jb, true ), 'and so do its jobs, while an ordinary Project\'s travel', $jb );
same( array( array( '2' ), array( '2' ) ), array( array_column( apply_filters( 'zdz_export_table_rows', $all( 'zdz_notes' ), 'zdz_notes' ), 'id' ), array_column( apply_filters( 'zdz_export_table_rows', $all( 'zdz_note_done' ), 'zdz_note_done' ), 'note_id' ) ), 'nor does a note on one, or who ticked it off' );
$tr = apply_filters( 'zdz_export_table_rows', $all( 'zdz_work_item_transitions' ), 'zdz_work_item_transitions' );
ok( in_array( $A, array_column( $tr, 'work_item_id' ), true ), 'and what is not a test travels' );
$new();
$wpdb->fail = 'FROM wp_zjob_project_tests';
try {
	apply_filters( 'zdz_export_table_rows', $all( 'zdz_work_items' ), 'zdz_work_items' );
	ok( false, 'a file must not be made of a guess' );
} catch ( RuntimeException $e ) {
	ok( true, 'while the marks cannot be read no file is made' );
}
$new();
$wpdb->fail = 'WHERE estimate_id IN (';
try {
	apply_filters( 'zdz_export_table_rows', array( array( 'id' => $j1 ) ), 'zdz_jobs' );
	ok( false, 'nor of a guess at its jobs' );
} catch ( RuntimeException $e ) {
	ok( true, 'nor while its jobs cannot be read' );
}
$wpdb->fail = '';
$GLOBALS['no'] = array_values( array_diff( $GLOBALS['no'], array( 'a query failed' ) ) );
$new();
same( 1, count( preg_grep( '/zjob_/', apply_filters( 'zdz_export_non_portable_option_patterns', array() ) ) ), 'and no switch of it is carried to another site' );

section( 'When the table is lost' );
$wpdb->query( 'DROP TABLE wp_zjob_project_tests' );
$new();
$P::sees( MORGAN, $T );
same( 0, (int) get_option( $P::OPT_READY ), 'the next request makes it again' );
$GLOBALS['no'] = array_values( array_diff( $GLOBALS['no'], array( 'a query failed' ) ) ); // the lost table's own
finish();
