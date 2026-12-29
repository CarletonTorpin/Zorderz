<?php
/**
 * The Projects list (photos-kit.php and the real Schedule, see projects-kit.php): where each Project stands, what keeps
 * that up to date, the sections with their numbers and pages, the filters, the search, and who is told what of it.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-list.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
$GLOBALS['caps'] = array( 'zdz_access_app' );

ZJOB_Part_Stage::init();
$now  = time();
$ago  = static function ( float $days ) use ( $now ): string { return gmdate( 'Y-m-d H:i:s', $now - (int) ( $days * 86400 ) ); };
$as   = static function ( int $uid, callable $do ) {
	$GLOBALS['me'] = $uid;
	flush_all();
	$r             = $do();
	$GLOBALS['me'] = 0;
	flush_all();
	return $r;
};
$list = static function ( int $uid, string $view = 'all', array $more = array(), bool $due = false ) use ( $as ): array {
	return $as( $uid, static function () use ( $uid, $view, $more, $due ) { return ZJOB_Projects_Ajax::list_reply( $uid, $view, $due, $more ); } );
};
$n_of = static function ( array $r ): array { return array_column( $r['sections'], 'n', 'section' ); };
$row  = static function ( string $pid ): array { return ZJOB_Part_Stage::rows( array( $pid ), false )[ $pid ] ?? array(); };
$q    = static function ( int $by, string $name, string $street, float $days, array $more = array() ) use ( $ago ): array {
	return quote( $by, $name, $street, $more + array( 'created_at' => $ago( $days ), 'status' => 'sent' ) );
};
$j    = static function ( int $eid, int $by, int $worker, string $name, string $street, float $days, array $more = array() ) use ( $ago ): int {
	return job( $eid, $by, $worker, $name, $street . ', Springfield, NY 10001', $more + array( 'created_at' => $ago( $days ), 'updated_at' => $ago( $days ) ) );
};

list( $e1, $open )   = $q( ALEX, 'Casey Exampleton', '1 Sample Ln', 5 );
list( $e2, $quiet )  = $q( ALEX, 'Riley Sampleford', '2 Sample Ln', 100 );
list( $e3, $yes )    = $q( ALEX, 'Devin Exampleby', '3 Sample Ln', 20, array( 'status' => 'accepted', 'accepted_at' => $ago( 3 ), 'doc_number' => 'EST-0417' ) );
list( $e4, $busy )   = $q( JORDAN, 'Sam Exampleson', '4 Sample Ln', 200, array( 'status' => 'accepted', 'accepted_at' => $ago( 190 ) ) );
$j4a = $j( $e4, JORDAN, SAM, 'Sam Exampleson', '4 Sample Ln', 180, array( 'status' => 'done', 'worker_done_at' => $ago( 170 ), 'closed_at' => $ago( 169 ) ) );
$j4b = $j( $e4, JORDAN, ROBIN, 'Sam Exampleson', '4 Sample Ln', 180, array( 'component' => 'repair' ) );
list( $e5, $done )   = $q( JORDAN, 'Blake Exampleton', '5 Sample Ln', 60 );
$j5 = $j( $e5, JORDAN, SAM, 'Blake Exampleton', '5 Sample Ln', 40, array( 'status' => 'done', 'worker_done_at' => $ago( 4 ), 'closed_at' => $ago( 2 ) ) );
list( $e6, $long )   = $q( ALEX, 'Robin Sampleton', '6 Sample Ln', 300 );
$j6 = $j( $e6, ALEX, SAM, 'Robin Sampleton', '6 Sample Ln', 290, array( 'status' => 'done', 'worker_done_at' => $ago( 250 ), 'closed_at' => $ago( 250 ) ) );
list( $e7, $off )    = $q( ALEX, 'Morgan Exampleson', '7 Sample Ln', 30 );
$j7 = $j( $e7, ALEX, SAM, 'Morgan Exampleson', '7 Sample Ln', 20, array( 'status' => 'cancelled' ) );
$all = array( $open, $quiet, $yes, $busy, $done, $long, $off );

section( 'Where each Project stands' );
$r = $list( MORGAN );
same( array( 'working' => 2, 'quote' => 1, 'done' => 1, 'new' => 0, 'older' => 3 ), $n_of( $r ), 'the first look places what has no row yet, and counts' );
$stands = array();
foreach ( $all as $pid ) {
	$x        = $row( $pid );
	$stands[] = $x['stage'] . ' ' . $x['section'];
}
same( array( 'quote quote', 'quote older', 'accepted working', 'in_progress working', 'installed done', 'installed older', 'cancelled older' ), $stands, 'by its jobs, its estimates and the last thing that happened' );
same( array( $yes, $busy, $open, $done ), array_column( $r['rows'], 'id' ), 'section after section, the newest activity first; Older waits to be asked for' );
$cards = array_column( $r['rows'], null, 'id' );
same( array( 'key' => 'in_progress', 'label' => 'In progress' ), $cards[ $busy ]['stage'], 'the card says it' );
ok( 0 === strpos( $cards[ $busy ]['about'], '1 of 2 jobs done · Sold by Jordan · Last activity ' ), 'with the jobs done, who sold it and the last activity', $cards[ $busy ]['about'] );
same( array( 'Service', 'Repair' ), $cards[ $busy ]['kinds'], 'and its kinds of work' );
ok( 0 === strpos( $cards[ $done ]['installed'], 'Installed ' ) && '' === $cards[ $busy ]['installed'], 'finished work has its day', $cards[ $done ]['installed'] );
same( array( 'Casey Exampleton', '1 Sample Ln, Springfield, NY 10001' ), array( $cards[ $open ]['customer'], $cards[ $open ]['address'] ), 'for whom and where' );

section( 'Cards that are asked for later' );
$o = $list( MORGAN, 'all', array( 'stage' => 'older' ) );
same( array( 'older', 0, array( $off, $quiet, $long ) ), array( $o['stage'], $o['offset'], array_column( $o['rows'], 'id' ) ), 'one section, from a place on' );
ok( ! isset( $o['follow'] ) && ! isset( $o['kinds'] ), 'and not the filters again' );
same( array( $long ), array_column( $list( MORGAN, 'all', array( 'stage' => 'older', 'offset' => 2 ) )['rows'], 'id' ), 'the ones after it' );
same( array(), $list( MORGAN, 'all', array( 'stage' => "x' OR 1=1" ) )['rows'], 'a section that is none has no cards' );
$r = $list( MORGAN, 'all', array( 'kind' => 'repair' ) );
same( array( array( $busy ), 1 ), array( array_column( $r['rows'], 'id' ), array_sum( $n_of( $r ) ) ), 'one kind of work, in the cards and in the numbers' );
same( array( 'service' => 2, 'repair' => 1 ), array_column( $r['kinds'], 'n', 'key' ), 'and the choice still has them all' );

section( 'How much is read' );
$wpdb->log = array();
$list( MORGAN );
$few = count( $wpdb->log );
for ( $i = 0; $i < 45; $i++ ) {
	list( $e ) = $q( JORDAN, 'Sample Customer ' . $i, ( 100 + $i ) . ' Example Ave', 6 );
	$j( $e, JORDAN, BLAKE, 'Sample Customer ' . $i, ( 100 + $i ) . ' Example Ave', 5 );
}
$as( MORGAN, static function () { ZJOB_Part_Stage::place_some(); } );
$wpdb->log = array();
$r         = $list( MORGAN );
$many      = count( $wpdb->log );
same( array( 47, 22 ), array( $n_of( $r )['working'], count( $r['rows'] ) ), '47 sold ones, the first 20 of them on the page' );
ok( $many <= $few + 6, 'a longer list takes no more statements than a short one', array( $few, $many ) );
$got = array_column( $r['rows'], 'id' );
foreach ( array( 20, 40, 60 ) as $at ) {
	$got = array_merge( $got, array_column( $list( MORGAN, 'all', array( 'stage' => 'working', 'offset' => $at ) )['rows'], 'id' ) );
}
same( array( 49, 49 ), array( count( $got ), count( array_unique( $got ) ) ), 'page after page, each card once and none left out' );

section( 'Whose list it is' );
same( array( 1, 1, 0, 3 ), array_values( array_diff_key( $n_of( $list( ALEX, 'mine' ) ), array( 'new' => 1 ) ) ), 'Alex\'s own' );
same( array( $long ), array_values( array_intersect( array_column( $list( SAM, 'mine', array( 'stage' => 'older' ) )['rows'], 'id' ), array( $long, $quiet ) ) ), 'somebody in the field: the jobs they are on, and no quote of others' );
same( 0, array_sum( $n_of( $list( QUINN, 'mine' ) ) ), 'nobody else\'s' );
on_step( $quiet, 'installer', QUINN );
same( array( 1, array( $quiet ) ), array( array_sum( $n_of( $list( QUINN, 'mine' ) ) ), array_column( $list( QUINN, 'mine', array( 'stage' => 'older' ) )['rows'], 'id' ) ), 'the Project they were confirmed on is theirs to read' );
same( 403, ask( array( 'ZJOB_Projects_Ajax', 'ajax_list' ), DEVICE, array( 'view' => 'all' ) )->code_, 'never on the shared device' );
$r = ask( array( 'ZJOB_Projects_Ajax', 'ajax_list' ), ALEX, array( 'view' => 'all', 'stage' => 'older', 'offset' => '1' ) );
same( array( true, 'older', 1 ), array( $r->ok, $r->data['stage'], $r->data['offset'] ), 'as the page asks' );

section( 'The words' );
$find = static function ( string $words, int $uid, array $more = array() ) use ( $list ): array { $r = $list( $uid, 'mine', array( 'q' => $words ) + $more ); return array( $r['found'], array_column( $r['rows'], 'id' ) ); };
same( array( 1, array( $long ) ), $find( 'sampleton robin', MORGAN ), 'every word has to be there, in any order; an old Project too' );
same( array( 1, array( $yes ) ), $find( '#est-0417', MORGAN ), 'by the number of its estimate' );
same( $open, $find( '1 sample LN', ALEX )[1][0], 'by its street; the whole of what was typed first' );
$wpdb->update( 'wp_zdz_work_items', array( 'human_code' => 'PRJ-2026-0944' ), array( 'id' => $quiet ) );
ZJOB_Part_Stage::refresh( array( $quiet ) );
same( array( 1, array( $quiet ) ), $find( 'prj-2026-0944', MORGAN ), 'by its code' );
same( array( 0, array() ), $find( 'exampleton casey', SAM ), 'a Project somebody may not open is not found, and nothing says that it is there' );
same( array( 0, array() ), $find( '100% _', MORGAN ), 'what means something in a pattern means itself' );
same( array( 45, 5 ), array( $find( 'example ave', MORGAN, array( 'offset' => 40 ) )[0], count( $find( 'example ave', MORGAN, array( 'offset' => 40 ) )[1] ) ), 'how many there are, and the ones after the first' );
$s = $as( MORGAN, static function () { return ZJOB_Part_Stage::search( 'devin', MORGAN, 5 ); } );
same( array( array( 'id' => $yes, 'code' => $s[0]['code'] ?? '', 'customer' => 'Devin Exampleby', 'address' => '3 Sample Ln, Springfield, NY 10001', 'stage' => array( 'key' => 'accepted', 'label' => 'Accepted' ) ) ), $s, 'for another screen to choose one from' );
same( array( array(), array() ), array( $as( DEVICE, static function () { return ZJOB_Part_Stage::search( 'devin', DEVICE ); } ), $as( VIEWER, static function () { return ZJOB_Part_Stage::search( 'devin', VIEWER ); } ) ), 'none for the shared device and an account in Privacy View' );

section( 'Money is for who may see it' );
$paid = array( $done => array( 'invoiced' => true, 'invoices' => 1, 'paid' => true, 'due' => 0.0, 'invoiced_on' => gmdate( 'Y-m-d', $now - 86400 ), 'paid_on' => gmdate( 'Y-m-d', $now ), 'as_of' => '' ) );
class ZJOB_Part_Billing { // what the app says of invoices and payments, set by hand
	public static $said = array();
	public static function facts( array $ids ): array { return array_intersect_key( self::$said, array_flip( $ids ) ); }
	public static function read( array $ids ): array { return array(); }
	public static function client_of_contact( int $contact ): string { return ''; }
}
$was = $row( $done );
ZJOB_Part_Billing::$said = $paid;
$as( MORGAN, static function () use ( $done ) { ZJOB_Part_Stage::refresh( array( $done ) ); } );
$is = $row( $done );
ok( '1' === (string) $is['paid'] && (int) $is['activity_ts'] > (int) $was['activity_ts'], 'a payment is something that happened' );
same( array( $was['work_ts'], 'done' ), array( $is['work_ts'], $is['section'] ), 'and is no work: where it is on the list does not change' );
$GLOBALS['meta'][ MORGAN ]['zdz_data_permissions'] = array( 'view_company_revenue' => 'allow' );
$GLOBALS['meta'][ SAM ]['zdz_data_permissions']    = array( 'view_company_revenue' => 'deny' );
$of = static function ( int $u ) use ( $as, $done, $list ): array {
	$c = array_column( $list( $u )['rows'], null, 'id' )[ $done ];
	return array( $c['stage']['key'], preg_replace( '/.*Last activity /', '', $c['about'] ), $as( $u, static function () use ( $u, $done ) { return ZJOB_Part_Stage::of( array( $done ), $u )[ $done ]['key']; } ) );
};
$m = $of( MORGAN );
$w = $of( SAM );
same( array( 'paid', 'paid', 'installed', 'installed' ), array( $m[0], $m[2], $w[0], $w[2] ), 'who runs the business reads Paid; who did the work reads that it is finished' );
ok( $m[1] !== $w[1], 'and the day of the payment is not told in the last activity', array( $m[1], $w[1] ) );
same( 'installed', $as( 0, static function () use ( $done ) { return ZJOB_Part_Stage::of( array( $done ) )[ $done ]['key']; } ), 'asked for nobody, nothing of money is said' );
ZJOB_Part_Billing::$said = array();

section( 'One card for a home' );
add_filter( 'zjob_project_client', static function ( $c, $pid ) use ( $open, $yes ) { return in_array( $pid, array( $open, $yes ), true ) ? 'one' : $c; }, 10, 2 );
$wpdb->query( "UPDATE wp_zest_estimates SET customer_street = '1 Sample Ln' WHERE id = {$e3}" );
$as( MORGAN, static function () use ( $open, $yes ) { ZJOB_Part_Stage::refresh( array( $open, $yes ) ); } );
$r = $list( MORGAN );
$c = array_column( $r['rows'], null, 'id' );
same( array( 47, 0, array( $open ) ), array( $n_of( $r )['working'], $n_of( $r )['quote'], array_column( $c[ $yes ]['parts'] ?? array(), 'id' ) ), 'two estimates of one home are one card, in the section of the one that is further, and the numbers count cards' );
same( array( $open, $yes ), array_column( $as( MORGAN, static function () { return ZJOB_Projects_Ajax::list_reply( MORGAN, 'all', false, array( 'q' => 'exampleton casey' ) ); } )['rows'], 'id' ) === array( $open ) ? array( $open, $yes ) : array(), 'a search names each Project by itself' );
$d = $as( MORGAN, static function () use ( $yes ) { return ZJOB_Projects_Ajax::detail_reply( MORGAN, $yes ); } );
same( array( array( $open, 'Quote' ) ), array_map( static function ( $x ) { return array( $x['id'], $x['stage'] ); }, $d['home']['parts'] ), 'and opened, the home\'s other estimate says where it stands' );
same( 'Accepted', $d['parts']['stage']['label'] ?? '', 'beside its own' );
$GLOBALS['options']['zjob_group_homes'] = '0';
same( array( 47, 1 ), array( $n_of( $list( MORGAN ) )['working'], $n_of( $list( MORGAN ) )['quote'] ), 'switched off, each stands alone' );
unset( $GLOBALS['options']['zjob_group_homes'] );
remove_all_filters( 'zjob_project_client' );

section( 'What keeps it up to date' );
$wpdb->update( 'wp_zdz_jobs', array( 'status' => 'done', 'worker_done_at' => $ago( 0 ), 'closed_at' => $ago( 0 ) ), array( 'id' => $j4b ) );
do_action( 'zjob_job_audited', array( 'job_id' => $j4b, 'type' => 'closed' ) );
same( 'in_progress', $row( $busy )['stage'], 'nothing is worked out while the person waits' );
do_action( 'shutdown' );
same( array( 'installed', 'done', '2', '2' ), array( $row( $busy )['stage'], $row( $busy )['section'], $row( $busy )['jobs_n'], $row( $busy )['jobs_done'] ), 'a job that was done moves its Project once the request has answered' );
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'accepted', 'accepted_at' => $ago( 0 ) ), array( 'id' => $e2 ) );
do_action( 'zest_estimate_accepted', array( 'id' => $e2 ), 'hand', array() );
do_action( 'shutdown' );
same( array( 'accepted', 'working' ), array( $row( $quiet )['stage'], $row( $quiet )['section'] ), 'and so does a quote the customer accepted' );
ZJOB_Part_Stage::$now = $now + 7200;
$due = ZJOB_Part_Stage::due( 500 );
ok( in_array( $open, $due, true ) && ! in_array( $long, $due, true ), 'a current one is looked at again within the hour, an old one within the day' );
ZJOB_Part_Stage::$now = $now + 80 * 86400;
$as( 0, static function () { foreach ( array_chunk( ZJOB_Part_Stage::due( 500 ), 50 ) as $c ) { ZJOB_Part_Stage::refresh( $c ); } } );
same( array( 'older', 'older', 'working' ), array( $row( $open )['section'], $row( $done )['section'], $row( $row( $got[5] )['project_id'] )['section'] ), 'with time alone a quiet quote and finished work move to Older; work to do stays' );
same( array(), ZJOB_Part_Stage::due( 500 ), 'and nothing is left to do' );
ZJOB_Part_Stage::$now = null;
$wpdb->delete( 'wp_zdz_work_items', array( 'id' => $off ) );
ZJOB_Part_Stage::refresh( array( $off ) );
same( array(), $row( $off ), 'a Project that is gone is no longer kept' );
$before     = $row( $open );
$wpdb->fail = 'zest_estimates';
ZJOB_Part_Stage::refresh( array( $open ) );
$wpdb->fail = '';
same( $before, $row( $open ), 'what could not be read changes nothing' );

section( 'An account in Privacy View' );
ZJOB_Part_Stage::refresh( $all );
$wpdb->query( "DELETE FROM wp_zjob_project_stage WHERE project_id = '{$quiet}'" );
$wpdb->log = array();
$r         = $list( VIEWER );
$text      = $as( VIEWER, static function () { return json_encode( whole_list( VIEWER ) ); } );
same( array(), array_values( preg_grep( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)/i', $wpdb->log ) ), 'looking writes nothing' );
same( 1, $n_of( $r )['new'], 'what is not sorted yet is said to be' );
foreach ( array( 'Exampleton', 'Sampleford', 'Exampleby', 'Alex', 'Jordan' ) as $bad ) {
	ok( false === strpos( $text, $bad ), 'nobody is named: ' . $bad );
}
$r = $list( VIEWER, 'all', array( 'q' => 'exampleton' ) );
ok( ! isset( $r['found'] ) && isset( $r['sections'] ), 'words are not looked for: it gets the list' );

section( 'A site that has no such table yet' );
$GLOBALS['options']['zjob_stage_db_version'] = '';
$r = $list( ALEX );
ok( ! isset( $r['sections'] ) && in_array( $yes, array_column( $r['rows'], 'id' ), true ) && 'Devin Exampleby' === array_column( $r['rows'], 'customer', 'id' )[ $yes ], 'the plain list, newest first', $r );
finish();
