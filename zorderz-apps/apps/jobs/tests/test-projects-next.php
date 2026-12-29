<?php
/**
 * Whose move it is: where a quote stands with its customer, asked of the real Estimates app; what that puts on a
 * person's My next and on the Projects list; and the next step of an opened Project, with its visit in the real Schedule.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-next.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
define( 'ZEST_APP_ID', 'estimate-creator' );
define( 'ZEST_NONCE', 'zest_nonce' );
require_once dirname( __DIR__, 4 ) . '/zorderz/inc/class-zdz-doc-conventions.php';
foreach ( array( 'freshbooks', 'access', 'salesperson', 'followup', 'followup-ajax', 'follow-clock', 'reach', 'reach-ajax', 'follow-lines', 'privacy-view' ) as $f ) {
	require_once dirname( __DIR__, 2 ) . '/estimate/includes/class-zest-' . $f . '.php';
}
foreach ( array( 'class-zjob-project-follow', 'class-zjob-my-counts', 'class-zjob-project-orders', 'class-zjob-project-next' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/' . $f . '.php';
}
ZJOB_Project_Orders::install();
$wpdb->make( ZEST_Followup::schema( 'wp_', $wpdb->get_charset_collate() ) );
foreach ( array( 'billing_cust_id VARCHAR(50)', 'billing_status INT', 'billing_status_at DATETIME', 'sent_at DATETIME' ) as $col ) {
	$wpdb->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN ' . $col );
}
$GLOBALS['options']['zest_db_version'] = '1.30.0';

// The follow-up clock reads a stored moment (UTC) on the site's own day; without this WordPress function it would read the UTC
// day, and in the site's evening the count is one short.
if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( $s, $f = 'Y-m-d H:i:s' ) { return ( new DateTimeImmutable( $s, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( $f ); }
}
$ago = static function ( float $days ): string {
	return gmdate( 'Y-m-d H:i:s', time() - (int) ( $days * 86400 ) );
};
/** A quote sent so many days ago, and what the customer has done with it since: 'sent', 'viewed' or 'replied'. */
$sent = static function ( int $by, string $name, string $street, float $days, string $did = 'viewed', array $more = array() ) use ( $ago ): array {
	static $n = 1000;
	$n++;
	$at = array( 'draft' => 1, 'sent' => 2, 'viewed' => 3, 'replied' => 4 );
	return quote( $by, $name, $street, $more + array( 'billing_doc_num' => (string) $n, 'billing_doc_id' => '5' . $n, 'status' => 'sent', 'sent_at' => $ago( $days ), 'created_at' => $ago( $days ),
		'billing_status' => $at[ $did ], 'billing_status_at' => $ago( $days / 2 ) ) );
};
/** A second quote on a Project that is there. */
$also = static function ( string $pid, array $row ) use ( $wpdb ): int {
	$wpdb->insert( 'wp_zest_estimates', $row + array( 'customer_name' => 'Casey Exampleton', 'status' => 'sent', 'created_by' => ALEX ) );
	$eid = $wpdb->insert_id;
	Zdz_Flow_Refs::put( $pid, 'estimate', 'document', (string) $eid );
	return $eid;
};
$fresh = static function (): void {
	flush_all();
	ZEST_Follow_Clock::reset();
	ZEST_Follow_Clock::forget_due();
};
$as = static function ( int $uid, callable $do ) use ( $fresh ) {
	$GLOBALS['me'] = $uid;
	$fresh();
	return $do();
};
$F = 'ZJOB_Project_Follow';

list( $eA, $A ) = $sent( ALEX, 'Casey Exampleton', '12 Sample St', 8 );                // opened a week ago, silent since
list( $eB, $B ) = $sent( JORDAN, 'Riley Sampleford', '3 Sample Ln', 1 );               // sent yesterday
list( $eC, $C ) = $sent( ALEX, 'Quinn Exampleby', '5 Sample Ln', 25 );                 // resting
$eC2            = $also( $C, array( 'billing_doc_num' => '1050', 'billing_doc_id' => '51050', 'sent_at' => $ago( 4 ), 'created_at' => $ago( 4 ), 'billing_status' => 4, 'billing_status_at' => $ago( 1 ) ) );
list( $eD, $D ) = $sent( JORDAN, 'Sam Exampleson', '7 Sample Ln', 9 );                 // a colleague's, due
list( $eE, $E ) = $sent( ALEX, 'Blake Exampleton', '9 Sample Ln', 9, 'viewed', array( 'status' => 'accepted', 'accepted_at' => $ago( 1 ) ) );
$all            = array( $A, $B, $C, $D, $E );

section( 'Before the business turns the rhythm on' );
ok( ! $F::available(), 'an Estimates app that is not there says nothing' );
ZEST_Follow_Lines::init();
same( array( array(), null, null, array() ), $as( ALEX, static function () use ( $F, $A, $all ) {
	return array( $F::lines( $all, ALEX ), $F::of_project( $A, ALEX ), $F::due_project_ids( ALEX ), $F::my_steps( ALEX ) );
} ), 'nor does one whose rhythm is off: no line, no filter, no step' );
ZJOB_Part_Stage::refresh( $all );
$before = $as( ALEX, static function () { return ZJOB_My_Next::for_viewer( ALEX ); } );
$GLOBALS['options'][ ZEST_Follow_Clock::OPTION ] = array( 'enabled' => true );

section( 'The line of each Project' );
$l = $as( ALEX, static function () use ( $F, $all ) { return $F::lines( $all, ALEX ); } );
same( array( 'stage' => 'due', 'due' => true, 'on_list' => true, 'line' => 'Opened, no answer in 8 days · follow up', 'back_on' => '' ), $l[ $A ] ?? null, 'in Estimates\' own words, and no more than the words' );
same( array( 'waiting', false ), array( $l[ $B ]['stage'] ?? '', $l[ $B ]['due'] ?? null ), 'sent yesterday: nobody\'s move yet' );
same( array( 'replied', true ), array( $l[ $C ]['stage'] ?? '', $l[ $C ]['due'] ?? null ), 'of two quotes the one to answer speaks, not the one that rests' );
ok( ! isset( $l[ $E ] ), 'an accepted quote has none' );
$words = json_encode( array_values( $l ) ); // without the keys: an id is made at random and can hold any digits
ok( false === strpos( $words, 'Casey' ) && false === strpos( $words, 'Sample' ) && ! preg_match( '/10\d\d/', $words ), 'no name, no street and no number in any of them', $words );
same( array(), $as( DEVICE, static function () use ( $F, $all ) { return $F::lines( $all, DEVICE ); } ), 'the shared device is told nothing' );
same( array(), $as( 0, static function () use ( $F, $all ) { return $F::lines( $all, 0 ); } ), 'nor is nobody' );
same( array(), $as( ALEX, static function () use ( $F ) { return $F::lines( array( 'no such', "x' OR 1", '' ), ALEX ); } ), 'what is not a Project has none' );
$wpdb->fail = "`system` = 'estimate'";
same( array(), $as( ALEX, static function () use ( $F, $all ) { return $F::lines( $all, ALEX ); } ), 'and one that cannot be read shows none' );
$wpdb->fail = '';

section( 'The opened Project: the line, and the three buttons' );
$o = $as( ALEX, static function () use ( $F, $A ) { return $F::of_project( $A, ALEX ); } );
same( array( 'id' => $eA, 'expect' => ZEST_Followup::token( null ), 'nonce' => 'nonce:' . ZEST_Reach_Ajax::TAP_NONCE, 'reach_nonce' => 'nonce:' . ZEST_Reach_Ajax::REACH_NONCE ), $o['line']['tap'] ?? null, 'whose quote it is may press them, with what Estimates asks for' );
same( array( 'email', 'text', 'call' ), array_column( $o['reach']['actions'] ?? array(), 'kind' ), 'three buttons' );
ok( ZEST_Reach::meta() == ( $o['reach'] ?? null ), 'and all Estimates says of them', $o['reach'] ?? null );
$o = $as( ALEX, static function () use ( $F, $C ) { return $F::of_project( $C, ALEX ); } );
same( $eC2, $o['line']['tap']['id'] ?? 0, 'of two quotes the buttons are for the one the line speaks of' );
$o = $as( SAM, static function () use ( $F, $A ) { return $F::of_project( $A, SAM ); } );
ok( isset( $o['line']['line'] ) && ! isset( $o['line']['tap'] ) && null === $o['reach'], 'someone whose quote it is not reads the line and has no button', $o );
$o = $as( JORDAN, static function () use ( $F, $A ) { return $F::of_project( $A, JORDAN ); } );
ok( ! isset( $o['line']['tap'] ), 'nor has a colleague' );
same( null, $as( DEVICE, static function () use ( $F, $A ) { return $F::of_project( $A, DEVICE ); } ), 'the shared device has neither' );
same( null, $as( VIEWER, static function () use ( $F, $A ) { return $F::of_project( $A, VIEWER ); } ), 'an account in Privacy View has neither while Estimates is closed to it' );
$GLOBALS['options'][ ZEST_Privacy_View::MODE_OPTION ] = 'look';
$o = $as( VIEWER, static function () use ( $F, $A ) { return $F::of_project( $A, VIEWER ); } );
ok( isset( $o['line']['line'] ) && ! isset( $o['line']['tap'] ) && null === $o['reach'], 'opened to it, it reads the words and has no button', $o );
unset( $GLOBALS['options'][ ZEST_Privacy_View::MODE_OPTION ] );
same( null, $as( ALEX, static function () use ( $F, $E ) { return $F::of_project( $E, ALEX ); } ), 'nothing on one that is sold' );
foreach ( array( null, 'x', array( 'actions' => 'x' ), array( 'actions' => array( array( 'kind' => 'fax', 'label' => 'Fax' ) ) ) ) as $odd ) {
	same( null, $F::reach( $odd ), 'an answer without one of the three is no button' );
}
same( array( 'code' => 'no', 'label' => '', 'declined' => true ), $F::reach( array( 'actions' => array( array( 'kind' => 'call', 'label' => 'Call' ) ), 'outcomes' => array( array( 'code' => 'no', 'label' => array(), 'declined' => 1 ), 'x', array( 'label' => 'none' ) ) ) )['outcomes'][0], 'only words and marks of the kind the buttons read' );

section( 'What is due' );
$due = $as( ALEX, static function () use ( $F ) { return $F::due_project_ids( ALEX ); } );
sort( $due );
$want = array( $A, $C, $D );
sort( $want );
same( $want, $due, 'every Project with a quote that is due, whoever\'s: the list itself narrows them' );
same( null, $as( DEVICE, static function () use ( $F ) { return $F::due_project_ids( DEVICE ); } ), 'no filter on the shared device' );
$s = $as( ALEX, static function () use ( $F ) { return $F::my_steps( ALEX ); } );
same( array( 'follow:' . $C, 'follow:' . $A ), array_column( $s, 'key' ), 'my own only, and the customer who replied first' );
same( array( 'app' => 'projects', 'options' => array( 'project_id' => $A, 'at' => 'next' ), 'label' => 'Open the project' ), $s[1]['start'], 'Start opens the Project where its next step is' );
same( array( 'Casey Exampleton', 'Springfield', $A, '' ), array( $s[1]['project']['customer'], $s[1]['project']['city'], $s[1]['project']['id'], $s[1]['when'] ), 'for whom and which town' );
ok( '' !== $s[1]['project']['code'] && false === strpos( json_encode( $s ), 'Sample St' ), 'by the Project\'s code, never the street' );
same( array( 'follow:' . $D ), array_column( $as( JORDAN, static function () use ( $F ) { return $F::my_steps( JORDAN ); } ), 'key' ), 'a colleague has their own' );
same( array(), $as( SAM, static function () use ( $F ) { return $F::my_steps( SAM ); } ), 'someone who sells nothing has none' );
same( array(), $as( DEVICE, static function () use ( $F ) { return $F::my_steps( DEVICE ); } ), 'nor has the shared device' );

section( 'Asked of somebody who cannot open the Project' );
$wpdb->insert( 'wp_zest_followups', array( 'estimate_id' => $eD, 'state' => 'open', 'sent_by' => MORGAN, 'sent_to' => SAM, 'sent_at' => $ago( 1 ), 'ask_note' => '' ) );
$s = $as( SAM, static function () use ( $F ) { return $F::my_steps( SAM ); } );
same( array( 'follow:estimate-' . $eD ), array_column( $s, 'key' ), 'it is theirs to follow up, in Estimates' );
same( array( '', '', '', 'estimate-creator', array( 'estimate_id' => $eD ), 'Open Estimates' ), array( $s[0]['project']['id'], $s[0]['project']['customer'], $s[0]['project']['city'], $s[0]['start']['app'], $s[0]['start']['options'], $s[0]['start']['label'] ), 'and nothing of the Project is told' );
same( 'Estimate 1004', $s[0]['project']['code'], 'the quote\'s own number, which Estimates has found to be theirs' );
$wpdb->query( 'DELETE FROM wp_zest_followups' );

section( 'On My next' );
$n = $as( ALEX, static function () { return ZJOB_My_Next::for_viewer( ALEX ); } );
same( array( 'follow:' . $C, 'follow:' . $A ), array_values( array_filter( array_column( $n['present'], 'key' ), static function ( $k ) { return 0 === strpos( $k, 'follow:' ); } ) ), 'they are there, in that order' );
same( count( $before['present'] ) + 2, count( $n['present'] ), 'beside what was there before' );
$lean = $as( ALEX, static function () { return ZJOB_My_Next::for_viewer( ALEX, true ); } );
same( array(), preg_grep( '/^follow:/', array_column( $lean['present'], 'key' ) ), 'and in none of the counts' );
same( array(), $lean['later'], 'nor is what is coming' );
$ids = $as( ALEX, static function () { return ZJOB_My_Next::step_project_ids( ALEX ); } );
ok( ! in_array( $A, $ids, true ), 'so a quote to follow up is not among the Projects that are mine to work on', $ids );

section( 'On the Projects list' );
$list = static function ( int $uid, string $view, bool $only = false ) use ( $as ): array {
	return $as( $uid, static function () use ( $uid, $view, $only ) { return ZJOB_Projects_Ajax::list_reply( $uid, $view, $only ); } );
};
$ids = static function ( array $r ): array {
	$x = array_column( $r['rows'], 'id' );
	sort( $x );
	return $x;
};
$r = $list( ALEX, 'all' );
same( array( 'on' => false, 'n' => 3 ), $r['follow'], 'the filter is offered, with how many it leaves' );
$f = array_column( $r['rows'], 'follow', 'id' );
same( array( 'due', 'waiting', 'replied', 'due', null ), array( $f[ $A ]['stage'], $f[ $B ]['stage'], $f[ $C ]['stage'], $f[ $D ]['stage'], $f[ $E ] ), 'each card says where its quote stands' );
ok( ! isset( $f[ $A ]['tap'] ), 'and gives no button' );
$r = $list( ALEX, 'all', true );
same( array( $want, array( 'on' => true, 'n' => 3 ) ), array( $ids( $r ), $r['follow'] ), 'pressed: only those to follow up' );
$r = $list( ALEX, 'mine', true );
$mine = array( $A, $C );
sort( $mine );
same( array( $mine, array( 'on' => true, 'n' => 2 ) ), array( $ids( $r ), $r['follow'] ), 'of the list it is pressed on' );
$r = $list( SAM, 'all', true );
same( array( array(), array( 'on' => true, 'n' => 0 ) ), array( $ids( $r ), $r['follow'] ), 'it opens nothing to somebody who sees none of them' );
same( array(), $as( ALEX, static function () { return Zjob_Project::list_for( ALEX, array( 'only' => array() ) ); } ), 'a filter that leaves nothing leaves nothing: never the whole list' );
same( array(), $as( ALEX, static function () { return Zjob_Project::list_for( ALEX, array( 'only' => array( "x') OR 1=1 --", array( 'x' ) ) ) ); } ), 'nor does one that holds no id' );
$a = ask( array( 'ZJOB_Projects_Ajax', 'ajax_list' ), ALEX, array( 'view' => 'all-due' ) );
same( array( true, $want ), array( $a->ok, $ids( $a->data ) ), 'as the page asks' );
same( 403, ask( array( 'ZJOB_Projects_Ajax', 'ajax_list' ), DEVICE, array( 'view' => 'mine-due' ) )->code_, 'never on the shared device' );
$was = $GLOBALS['options'][ ZEST_Follow_Clock::OPTION ];
$GLOBALS['options'][ ZEST_Follow_Clock::OPTION ] = array();
$r = $list( ALEX, 'all', true );
same( array( 5, null ), array( count( $r['rows'] ), $r['follow'] ), 'with the rhythm off there is no filter, and asking for it changes nothing' );
$GLOBALS['options'][ ZEST_Follow_Clock::OPTION ] = $was;
add_filter( 'zjob_project_client', static function ( $c, $pid ) use ( $A, $D ) { return in_array( $pid, array( $A, $D ), true ) ? 'one' : $c; }, 10, 2 );
$j1 = job( $eA, ALEX, SAM, 'Casey Exampleton', '12 Sample St, Springfield, NY 10001', array( 'status' => 'cancelled' ) );
$j2 = job( $eD, JORDAN, SAM, 'Casey Exampleton', '12 Sample St, Springfield, NY 10001', array( 'status' => 'cancelled' ) );
ZJOB_Part_Stage::refresh( $all ); // the request that made the jobs does this when it has answered
$r  = $list( ALEX, 'all', true );
same( array( 2, 2 ), array( count( $r['rows'] ), $r['follow']['n'] ), 'two quotes of one home are one card, and the number counts cards' );
$wpdb->query( "DELETE FROM wp_zdz_jobs WHERE id IN ({$j1}, {$j2})" );
remove_all_filters( 'zjob_project_client' );

add_filter( 'zdz_estimate_followups', static function () { throw new RuntimeException( 'no' ); }, 99 );
$n = $as( ALEX, static function () { return ZJOB_My_Next::for_viewer( ALEX ); } );
same( array_column( $before['present'], 'key' ), array_column( $n['present'], 'key' ), 'an Estimates app that fails costs these steps and nothing else' );
same( array( array(), null ), $as( ALEX, static function () use ( $F, $A ) { return array( $F::lines( array( $A ), ALEX ), $F::of_project( $A, ALEX ) ); } ), 'and the line' );

remove_all_filters( 'zdz_estimate_followups' );
add_filter( 'zdz_estimate_followups', array( 'ZEST_Follow_Lines', 'filter' ), 10, 4 );

section( 'An opened Project\'s next step' );
$next = static function ( int $uid, string $pid ) use ( $as ) {
	return $as( $uid, static function () use ( $uid, $pid ) { return ZJOB_Projects_Ajax::detail_reply( $uid, $pid )['next']; } );
};
$say = static function ( ?array $s ): ?array {
	return $s ? array( $s['key'], $s['label'], $s['go'] ) : null;
};
$book = static function ( int $who, string $pid, string $date, array $crew ) use ( $as ): int {
	static $n = 0;
	$n++;
	return $as( $who, static function () use ( $who, $pid, $date, $crew, $n ) {
		$sheet = ZSCH_Booking::options( $who, 'project', $pid );
		return (int) ( ZSCH_Booking::book( $who, array( 'token' => $sheet['token'], 'date' => $date, 'start' => '10:00', 'end' => '12:00', 'crew' => $crew, 'client_request_id' => 'request-' . $n ) )['appointment']['id'] ?? 0 );
	} );
};
$monday = ( new DateTimeImmutable( 'next monday', wp_timezone() ) )->modify( '+7 days' );
$pressed = static function ( ?array $n ): array {
	return array_values( array_filter( array_column( array_merge( array( $n['main'] ), $n['more'] ), 'go' ) ) );
};

$n = $next( ALEX, $A );
same( array( 'accept', 'Waiting for the customer to accept', '' ), $say( $n['main'] ), 'a quote that went out: the customer\'s move' );
same( $eA, $n['follow']['line']['tap']['id'] ?? 0, 'with the follow-up under it, and its buttons for whose quote it is' );
same( array( 'estimate', 'book' ), array_column( $n['more'], 'go' ), 'beside it: Estimates, and a look at the job' );
same( 'Book a visit', $n['more'][1]['label'], 'in the business\'s own words' );
list( $eF, $F1 ) = $sent( ALEX, 'Devin Sampleton', '15 Sample St', 1, 'draft', array( 'status' => 'created', 'sent_at' => null ) );
$n = $next( ALEX, $F1 );
same( array( 'send', 'Send the estimate', 'estimate' ), $say( $n['main'] ), 'a quote nobody sent: the salesperson\'s move' );
same( null, $n['follow'], 'and nothing to follow up' );
list( , $G1 ) = $sent( ALEX, 'Devin Sampleby', '16 Sample St', 1, 'draft', array( 'status' => 'imported', 'sent_at' => null, 'billing_status' => 0 ) );
same( 'accept', $next( ALEX, $G1 )['main']['key'], 'one made elsewhere is not said to be unsent' );
$V = $book( ALEX, $A, $monday->format( 'Y-m-d' ), array( ALEX ) );
$n = $next( ALEX, $A );
$v = $n['more'][1];
ok( 'visit' === $v['key'] && 'Estimate visit booked' === $v['label'] && $V === $v['appt'] && false !== strpos( $v['hint'], "10 AM to 12 PM \xC2\xB7 AE" ), 'the visit that is booked, when, and who goes, with Move', $v );
on_step( $A, 'preparer', BLAKE );
$n = $next( BLAKE, $A );
same( array( 'accept', 'visit', 0, array() ), array( $n['main']['key'], $n['more'][0]['key'], $n['more'][0]['appt'], $pressed( $n ) ), 'someone who may only read the Project reads the same, and can neither move, nor book, nor open the estimate' );
same( $V, $next( JORDAN, $A )['more'][0]['appt'], 'a colleague who books for the team may move it: the Schedule\'s own rule' );
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'accepted', 'accepted_at' => $ago( 0 ) ), array( 'id' => $eA ) );
$n = $next( ALEX, $A );
same( array( 'book', 'Book install', 'book' ), $say( $n['main'] ), 'sold: the work is booked as if nobody had been there' );
ok( null === $n['follow'] && ! in_array( 'visit', array_column( $n['more'], 'key' ), true ), 'and the look before the sale is history' );
same( array( 'book', 'Not on the calendar yet', '' ), $say( $next( JORDAN, $A )['main'] ), 'who may not book reads that it is not booked' );
$oid = ZJOB_Project_Orders::create( $A, 'materials', array( 'units' => array(), 'parts' => array(), 'notes' => '' ), ALEX );
$n   = $next( ALEX, $A );
same( array( 'orders', 'Order the materials', 'orders', '1 of 1 orders not placed yet' ), array_merge( $say( $n['main'] ), array( $n['main']['hint'] ) ), 'an order that is not placed comes before the work' );
ok( in_array( 'book', array_column( $n['more'], 'go' ), true ), 'which can be booked all the same' );
$wpdb->update( ZJOB_Project_Orders::table(), array( 'status' => 'ordered' ), array( 'id' => $oid ) );
$I = $book( ALEX, $A, $monday->modify( '+1 day' )->format( 'Y-m-d' ), array( SAM, ROBIN ) );
$n = $next( ALEX, $A );
ok( 'Install booked' === $n['main']['label'] && $I === $n['main']['appt'] && '' === $n['main']['go'] && false !== strpos( $n['main']['hint'], 'SE, RE' ), 'booked: when, who goes, and Move', $n['main'] );
ok( ! in_array( 'book', $pressed( $n ), true ), 'and nothing to book a second one with' );
ZJOB_Visits::$now = $monday->modify( '+3 days' )->getTimestamp();
same( 'Install: the day has passed', $next( ALEX, $A )['main']['label'], 'once the day is over it says so' );
ZJOB_Visits::$now = null;
$j = job( $eA, ALEX, SAM, 'Casey Exampleton', '12 Sample St, Springfield, NY 10001' );
$n = $next( ALEX, $A );
same( array( 'work', 'Schedule the work', 'jobs' ), $say( $n['main'] ), 'with a job, the work is scheduled in Jobs' );
ok( ! in_array( 'book', $pressed( $n ), true ), 'and never booked beside it' );
$wpdb->update( 'wp_zdz_jobs', array( 'scheduled_start_utc' => '2026-11-02 15:00:00' ), array( 'id' => $j ) );
same( 'Finish the work', $next( ALEX, $A )['main']['label'], 'scheduled: to be done' );
$wpdb->update( 'wp_zdz_jobs', array( 'status' => 'pending_close' ), array( 'id' => $j ) );
same( array( 'sign_off', 'Sign off the finished work', 'jobs' ), $say( $next( ALEX, $A )['main'] ), 'done: to be signed off, before anything else' );
$wpdb->update( 'wp_zdz_jobs', array( 'status' => 'done' ), array( 'id' => $j ) );
same( null, $next( ALEX, $A )['main'], 'finished, and nobody knows of an invoice: nothing is claimed' );
$money = array( 'invoiced' => false, 'due' => null );
add_filter( 'zjob_project_money', static function ( $x, $pid ) use ( &$money, $A ) { return $pid === $A ? $money : $x; }, 10, 2 );
same( array( 'invoice', 'Send the invoice', '' ), $say( $next( MORGAN, $A )['main'] ), 'finished and not invoiced' );
$money = array( 'invoiced' => true, 'due' => 120.5 );
$n = $next( MORGAN, $A );
same( array( 'pay', 'Waiting for payment', '' ), $say( $n['main'] ), 'invoiced and not paid' );
ok( false === strpos( json_encode( $n ), '120' ), 'and never an amount' );
same( null, $next( JORDAN, $A )['main'], 'who sees no money is told nothing of it' );
$money = array( 'invoiced' => true, 'due' => 0.0 );
same( null, $next( MORGAN, $A )['main'], 'paid: nothing is left' );
$money = array( 'invoiced' => false, 'due' => null );
$wpdb->query( "DELETE FROM wp_zdz_jobs WHERE id = {$j}" );
$wpdb->update( ZJOB_Project_Orders::table(), array( 'status' => 'open' ), array( 'id' => $oid ) );
$GLOBALS['options'][ ZJOB_My_Next::RULES_OPTION ] = array( 'invoice' => array( 'when' => 'accepted' ) );
$n = $next( MORGAN, $A );
same( array( 'invoice', 'before the materials are ordered' ), array( $n['main']['key'], $n['main']['hint'] ), 'a business that invoices before the work is told so in its place' );
same( 'orders', $next( JORDAN, $A )['main']['key'], 'who sees no money reads the step after it' );
unset( $GLOBALS['options'][ ZJOB_My_Next::RULES_OPTION ] );

section( 'In Privacy View, and when something cannot be read' );
$GLOBALS['options'][ ZEST_Privacy_View::MODE_OPTION ] = 'look';
$n = $next( VIEWER, $A );
same( array(), $pressed( $n ), 'an account in Privacy View has no button' );
ok( false === strpos( json_encode( $n ), 'SE' ), 'and is not told who goes', $n );
$n = $next( VIEWER, $D );
ok( isset( $n['follow']['line']['line'] ) && ! isset( $n['follow']['line']['tap'] ), 'it reads where a quote stands' );
unset( $GLOBALS['options'][ ZEST_Privacy_View::MODE_OPTION ] );
$wpdb->fail = 'converted_invoice_id';
ok( is_array( $as( ALEX, static function () use ( $A ) { return ZJOB_Projects_Ajax::detail_reply( ALEX, $A ); } ) ), 'the Project opens though an estimate cannot be read' );
$wpdb->fail = '';
$wpdb->update( 'wp_zdz_work_items', array( 'state' => 'cancelled' ), array( 'id' => $D ) );
$n = $next( JORDAN, $D );
ok( null === ( $n['main'] ?? null ) && ! in_array( 'book', $n ? $pressed( $n ) : array(), true ), 'a cancelled Project waits for nothing', $n );

finish();
