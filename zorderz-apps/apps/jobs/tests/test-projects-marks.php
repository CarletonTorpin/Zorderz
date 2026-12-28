<?php
/**
 * What people and other apps say about where a Project stands (photos-kit.php and the real Schedule, see projects-kit.php):
 * sold work without a job on My next, "Mark installed", closing out and reopening, the customer's agreement, a signed receipt
 * as proof, and the progress bar that says all of it.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-marks.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
foreach ( array( 'class-zjob-project-orders', 'class-zjob-order-gate', 'class-zjob-project-next', 'parts/class-zjob-part-install', 'parts/class-zjob-part-closeout', 'parts/class-zjob-part-progress' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/' . $f . '.php';
}
ZJOB_Project_Orders::install();
/** The platform's verbs: what each estimate's agreement says ($says), and to whom nothing is told ($shut). */
class ZDZ_Capabilities {
	public static $says = array();
	public static $shut = array();
	public static function invoke( $verb, $args ) {
		if ( in_array( $GLOBALS['me'], self::$shut, true ) ) {
			return array( 'success' => false, 'denied' => true );
		}
		return ( self::$says[ $args['estimate_id'] ] ?? array( 'ok' => false, 'state' => 'none' ) ) + array( 'success' => true );
	}
}
class ZDZ_Usage { public static $seen = array(); public static function record( $app, $what ) { self::$seen[] = $what; } }
class ZJOB_Part_Billing { // what the app says of invoices and payments, set by hand
	public static $said = array();
	public static function facts( array $ids ): array { return array_intersect_key( self::$said, array_flip( $ids ) ); }
	public static function read( array $ids ): array { return array(); }
	public static function client_of_contact( int $contact ): string { return ''; }
}
class ZJOB_Part_Teams {
	public static $teams = array(); // key => [ people, projects ]
	private static function of( callable $f ): array { return array_values( array_map( static function ( $k ) { return array( 'key' => $k ); }, array_keys( array_filter( self::$teams, $f ) ) ) ); }
	public static function of_person( int $uid ): array { return self::of( static function ( $t ) use ( $uid ) { return in_array( $uid, $t[0], true ); } ); }
	public static function of_project( array $p, array $jobs = array() ): array { return self::of( static function ( $t ) use ( $p ) { return in_array( $p['id'], $t[1], true ); } ); }
	public static function seen_ids( int $uid ): array { return array(); }
	public static function shows( int $uid, string $pid ): bool { return false; }
	public static function flush_memo(): void {}
	public static function only( int $uid, string $view ): ?array { return null; }
}

$now = time();
$ago = static function ( float $days ) use ( $now ): string { return gmdate( 'Y-m-d H:i:s', $now - (int) ( $days * 86400 ) ); };
$day = static function ( int $ago ): string { return ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( -$ago . ' days' )->format( 'Y-m-d' ); };
$as  = static function ( int $uid, callable $do ) {
	$GLOBALS['me'] = $uid;
	flush_all();
	ZJOB_Order_Gate::forget();
	ZJOB_Part_Agreement::flush_memo();
	$r = $do();
	do_action( 'shutdown' );
	$GLOBALS['me'] = 0;
	flush_all();
	return $r;
};
$q     = static function ( int $by, string $name, string $street, float $days, array $more = array() ) use ( $ago ): array {
	$x = quote( $by, $name, $street, $more + array( 'created_at' => $ago( $days ), 'status' => 'sent' ) );
	ZJOB_Part_Stage::refresh( array( $x[1] ) );
	return $x;
};
$j     = static function ( int $eid, int $by, int $worker, string $street, float $days, array $more = array() ) use ( $ago ): int {
	return job( $eid, $by, $worker, 'Casey Exampleton', $street . ', Springfield, NY 10001', $more + array( 'created_at' => $ago( $days ), 'updated_at' => $ago( $days ) ) );
};
$row   = static function ( string $pid ): array { return ZJOB_Part_Stage::rows( array( $pid ), false )[ $pid ] ?? array(); };
$at    = static function ( string $pid ) use ( $row ): string { $r = $row( $pid ); return $r['stage'] . ' ' . $r['section']; };
$steps = static function ( int $uid ) use ( $as ): array { return $as( $uid, static function () use ( $uid ) { return array_column( ZJOB_My_Next::for_viewer( $uid )['present'], 'key' ); } ); };
$token = static function ( string $pid ): string { return ZJOB_Project_Marks::token( (string) Zjob_Project::get( $pid )['state'], ZJOB_Project_Marks::row( $pid ) ); };
$part  = static function ( string $class, string $pid, int $uid ) use ( $as ): ?array {
	return $as( $uid, static function () use ( $class, $pid, $uid ) { return $class::detail( Zjob_Project::get( $pid ), Zjob_Project::jobs_for( $pid ), $uid, array() ); } );
};
ZJOB_Part_Stage::init();
ZJOB_Order_Gate::init();
ZJOB_Part_Install::init();
ZJOB_Part_Closeout::init();
$mark  = static function ( int $uid, string $pid, string $on, ?string $expect = null ) use ( $token ) { return ask( array( 'ZJOB_Part_Install', 'ajax' ), $uid, array( 'project_id' => $pid, 'on' => $on, 'expect' => $expect ?? $token( $pid ) ) ); };
$close = static function ( int $uid, string $pid, string $reason, string $day = '', ?string $expect = null ) use ( $token ) { return ask( array( 'ZJOB_Part_Closeout', 'ajax' ), $uid, array( 'project_id' => $pid, 'reason' => $reason, 'day' => $day, 'expect' => $expect ?? $token( $pid ) ) ); };

section( 'Sold work has its steps before a job is made' );
$GLOBALS['options']['zjob_step_rules']  = array( 'order' => array( 'kinds' => array( 'blinds' ) ) );
$GLOBALS['options']['zjob_step_owners'] = array( 'order' => array( MORGAN ), 'cut' => array( QUINN ), 'office' => array( CASEY ) );
add_filter( 'zdz_job_classify_component', static function ( $c, $text ) { return false !== stripos( $text, 'blind' ) ? 'blinds' : $c; }, 10, 2 );
$items              = json_encode( array( array( 'description' => 'Roller blind', 'sub_description' => '' ), array( 'description' => 'Delivery' ) ) );
list( $e1, $sold )  = $q( ALEX, 'Casey Exampleton', '1 Sample Ln', 20, array( 'status' => 'accepted', 'accepted_at' => $ago( 2 ), 'items_json' => $items ) );
list( $e2, $quote ) = $q( ALEX, 'Riley Sampleford', '2 Sample Ln', 3, array( 'items_json' => $items ) );
list( $e3, $past )  = $q( ALEX, 'Devin Exampleby', '3 Sample Ln', 300, array( 'status' => 'accepted', 'accepted_at' => $ago( 290 ), 'items_json' => $items ) );
list( $e4, $work )  = $q( ALEX, 'Sam Exampleson', '4 Sample Ln', 20, array( 'status' => 'accepted', 'accepted_at' => $ago( 9 ), 'items_json' => $items ) );
$j4 = $j( $e4, ALEX, SAM, '4 Sample Ln', 8 );
ZJOB_Part_Stage::refresh( array( $work ) );
same( array( 'schedule:' . $sold, 'schedule:' . $work ), array_intersect( array( 'schedule:' . $sold, 'schedule:' . $work, 'schedule:' . $quote, 'schedule:' . $past ), $steps( ALEX ) ), 'who sold it schedules it, with a job or without; a quote alone has no step, nor has a sale that was quiet for months' );
same( array( 'order:' . $sold ), $steps( MORGAN ), 'its materials are ordered by the kinds its lines name; one that has a job goes by the job\'s kind' );
$it = $as( MORGAN, static function () { return ZJOB_My_Next::for_viewer( MORGAN )['present'][0]; } );
same( array( 'Casey Exampleton', 'Springfield' ), array( $it['project']['customer'], $it['project']['city'] ), 'for whom, and which town' );
same( array( true, true, false, false, false ), array( ZJOB_My_Next::is_sold( array( array( 'status' => 'open' ) ), '' ), ZJOB_My_Next::is_sold( array(), 'accepted' ), ZJOB_My_Next::is_sold( array(), 'quote' ), ZJOB_My_Next::is_sold( array(), '' ), ZJOB_My_Next::is_sold( array( array( 'status' => 'cancelled' ) ), 'accepted' ) ), 'the rule' );
$GLOBALS['options']['zjob_stage_db_version'] = '';
same( array( 'schedule:' . $work ), $steps( ALEX ), 'while nothing is sorted yet, the ones with a job' );
$GLOBALS['options']['zjob_stage_db_version'] = ZJOB_Part_Stage::DB_VERSION;

section( 'Who may mark the work finished' );
$may = static function ( string $pid ) use ( $as ): array {
	$out = array();
	foreach ( array( MORGAN, ALEX, JORDAN, SAM, ROBIN, DEVIN, DEVICE, VIEWER ) as $u ) {
		if ( $as( $u, static function () use ( $u, $pid ) { return ZJOB_Part_Install::can_mark( $u, (array) Zjob_Project::get( $pid ), Zjob_Project::jobs_for( $pid ) ); } ) ) {
			$out[] = $u;
		}
	}
	return $out;
};
same( array( MORGAN, ALEX, SAM ), $may( $work ), 'who sees all the company\'s work, who sold it, and who works on it' );
same( array( MORGAN, ALEX ), $may( $sold ), 'a colleague reads it and does not mark it' );
$wpdb->update( 'wp_zdz_jobs', array( 'assigned_user_id' => ROBIN ), array( 'id' => $j4 ) );
same( array( MORGAN, ALEX, ROBIN ), $may( $work ), 'whoever only leads the crew does not' );
ZJOB_Part_Teams::$teams = array( 'one' => array( array( JORDAN, DEVICE, VIEWER ), array( $sold ) ), 'two' => array( array( DEVIN ), array( $quote ) ) );
same( array( MORGAN, ALEX, JORDAN ), $may( $sold ), 'somebody on its team does; never the shared device or an account in Privacy View' );
ZJOB_Part_Teams::$teams = array();
same( array( 403, 404, 404 ), array( $mark( JORDAN, $sold, $day( 1 ) )->code_, $mark( ALEX, 'none', $day( 1 ), 'open||' )->code_, $as( 0, static function () use ( $sold ) { return ZJOB_Part_Install::mark( $sold, '2026-10-01', 'open||', SAM ); } )[1] ), 'refused; and a Project that is hidden is one that is not there' );

section( 'Mark installed, and Undo' );
$d = $part( 'ZJOB_Part_Install', $sold, ALEX );
same( array( '', true, false, $day( 0 ), 'Mark installed' ), array( $d['said'], $d['can_mark'], $d['can_undo'], $d['today'], $d['words']['mark'] ), 'the button, with today by the site\'s calendar' );
same( null, $part( 'ZJOB_Part_Install', $sold, JORDAN ), 'nothing for somebody who may not and has nothing to read' );
$old = $token( $sold );
foreach ( array( $day( -1 ), '2026-02-30', '1999-12-31', '', 'yesterday' ) as $bad ) {
	same( 400, $mark( ALEX, $sold, $bad )->code_, 'not a day somebody can have worked: ' . $bad );
}
same( 409, $mark( ALEX, $sold, $day( 1 ), 'x' )->code_, 'a screen that says nothing is asked to reload' );
same( true, $mark( ALEX, $sold, $day( 1 ) )->ok, 'marked' );
same( array( 'installed working', $day( 1 ) ), array( $at( $sold ), $row( $sold )['finished_on'] ), 'finished on that day; where it stands on the list goes by the work, not by the mark' );
ok( ! in_array( 'schedule:' . $sold, $steps( ALEX ), true ) && array() === $steps( MORGAN ), 'it has no step left' );
same( 'open', Zjob_Project::get( $sold )['state'], 'its own state is its jobs\'' );
$r = $mark( MORGAN, $sold, $day( 0 ), $old );
same( array( 409, $day( 1 ) ), array( $r->code_, ZJOB_Project_Marks::row( $sold )['installed_on'] ), 'a screen from before that changes nothing' );
$d = $part( 'ZJOB_Part_Install', $sold, JORDAN );
ok( 0 === strpos( $d['said'], 'Marked installed ' ) && ' by Alex' === substr( $d['said'], -8 ) && ! $d['can_undo'], 'everybody who may open it reads it', $d['said'] );
same( true, $part( 'ZJOB_Part_Install', $sold, ALEX )['can_undo'], 'and who may mark can take it back' );
same( true, $mark( ALEX, $sold, 'undo' )->ok, 'taken back' );
same( array( 'accepted working', 1 ), array( $at( $sold ), count( preg_grep( '/^schedule:' . $sold . '/', $steps( ALEX ) ) ) ), 'it is sold work again' );
same( array( 'project_marked_installed' ), ZDZ_Usage::$seen, 'counted once: an undo is not' );

section( 'Closing out, and reopening' );
same( array( 403, 403, 403 ), array( $close( ALEX, $sold, 'cancelled' )->code_, $close( DEVICE, $sold, 'cancelled' )->code_, $close( VIEWER, $sold, 'cancelled' )->code_ ), 'an administrator\'s alone' );
$d = $part( 'ZJOB_Part_Closeout', $sold, MORGAN );
same( array( 'finished_receipt', 'finished_no_receipt', 'cancelled', 'test' ), array_column( $d['reasons'], 'key' ), 'the four reasons' );
same( array( 'Installed, receipt', true, false, true, false ), array( $d['reasons'][0]['label'], $d['reasons'][0]['day'], $d['reasons'][0]['on'], $d['reasons'][1]['on'], $d['reasons'][2]['day'] ), 'finished ones ask for the day; without a receipt that one is offered' );
same( '', $d['day'], 'with no day filled in: closing old work does not say it was done today' );
same( null, $part( 'ZJOB_Part_Closeout', $sold, ALEX ), 'nothing for anybody else' );
same( array( 400, 400, 409 ), array( $close( MORGAN, $sold, 'finished_no_receipt' )->code_, $close( MORGAN, $sold, 'nonsense' )->code_, $close( MORGAN, $sold, 'cancelled', '', 'open|2026-01-01|' )->code_ ), 'the day is needed, the reason is one of them, and the screen is right' );
same( true, $close( MORGAN, $sold, 'finished_no_receipt', $day( 3 ) )->ok, 'closed' );
same( array( 'closed done', $day( 3 ) ), array( $at( $sold ), ZJOB_Project_Marks::row( $sold )['installed_on'] ), 'as finished, on the day that was given' );
same( 409, $mark( ALEX, $sold, 'undo' )->code_, 'its mark stays until it is reopened' );
same( array( 409, 409 ), array( $close( MORGAN, $sold, 'cancelled', '', 'open||' )->code_, $close( MORGAN, $quote, 'reopen' )->code_ ), 'one that is closed, or open, already' );
ok( false === strpos( $part( 'ZJOB_Part_Closeout', $sold, JORDAN )['said'], 'Reopen' ) && ! isset( $part( 'ZJOB_Part_Closeout', $sold, JORDAN )['history'] ), 'others read that it was closed, and why' );
same( true, $close( MORGAN, $sold, 'reopen' )->ok, 'reopened' );
same( array( 'accepted working', '' ), array( $at( $sold ), ZJOB_Project_Marks::row( $sold )['installed_on'] ), 'and the mark that closing made is gone' );
$mark( ALEX, $sold, $day( 2 ) );
$close( MORGAN, $sold, 'cancelled' );
same( 'cancelled older', $at( $sold ), 'cancelled: out of the way at once' );
$close( MORGAN, $sold, 'reopen' );
same( $day( 2 ), ZJOB_Project_Marks::row( $sold )['installed_on'], 'a mark somebody made on its own stays' );
$h = $part( 'ZJOB_Part_Closeout', $sold, MORGAN )['history'];
same( array( 'Reopened', 'Closed out: Cancelled' ), array_map( static function ( $l ) { return substr( $l, 2 + (int) strrpos( $l, "\xC2\xB7" ) + 1 ); }, array_slice( $h, 0, 2 ) ), 'the newest first' );
ok( 7 === count( $h ) && false !== strpos( implode( '|', $h ), 'Morgan' ) && false !== strpos( implode( '|', $h ), 'Reopened; that it is installed was taken back with it' ), 'every change, who and what', $h );
same( array( 'finished', 'cancelled', 'cancelled', '' ), array_map( array( 'ZJOB_Stage_Rules', 'means' ), array( 'finished_x', 'cancelled_moved_away', 'odd', '' ) ), 'what a reason means is in its key' );
$GLOBALS['options']['zjob_stage_rules'] = array( 'finished_word' => 'Fitted', 'close_reasons' => array( array( 'label' => 'The customer moved', 'means' => 'cancelled' ), array( 'label' => 'x', 'means' => 'y' ) ) );
ZJOB_Stage_Rules::flush_memo();
$d = $part( 'ZJOB_Part_Closeout', $quote, MORGAN );
same( array( array( array( 'key' => 'cancelled_the_customer_moved', 'label' => 'The customer moved', 'day' => false, 'on' => false ) ), 'Mark as fitted' ), array( $d['reasons'], $part( 'ZJOB_Part_Install', $quote, ALEX )['words']['mark'] ), 'the business\'s own reasons and its own word' );
$close( MORGAN, $quote, 'cancelled_the_customer_moved' );
unset( $GLOBALS['options']['zjob_stage_rules'] );
ZJOB_Stage_Rules::flush_memo();
ok( false !== strpos( $part( 'ZJOB_Part_Closeout', $quote, ALEX )['said'], 'The customer moved' ), 'a reason that is off the list now is still said' );
same( null, $part( 'ZJOB_Part_Install', $quote, ALEX ), 'and a closed Project is not to be marked' );
$n = $as( ALEX, static function () use ( $quote ) { return ZJOB_Project_Next::for_project( Zjob_Project::get( $quote ), array(), ALEX ); } );
same( null, $n['main'] ?? null, 'nor does it wait for anything' );

section( 'The customer\'s agreement' );
list( $e5, $paper ) = $q( JORDAN, 'Blake Exampleton', '5 Sample Ln', 12 );
$C = 'ZDZ_Capabilities';
$open = static function ( int $uid, string $pid ) use ( $as ) { return $as( $uid, static function () use ( $pid, $uid ) { return ZJOB_Order_Gate::view( Zjob_Project::get( $pid ), Zjob_Project::jobs_for( $pid ) ); } ); };
$C::$says[ $e5 ] = array( 'ok' => true, 'state' => 'signed', 'signed_via' => 'paper', 'signed_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now - 86400 ), 'cancel_by' => $day( -3 ), 'made_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now - 3 * 86400 ) );
$C::$shut = array( SAM );
$open( SAM, $paper );
same( 'quote quote', $at( $paper ), 'somebody the agreements say nothing to learns nothing, and changes nothing' );
$open( VIEWER, $paper );
same( 'quote quote', $at( $paper ), 'nor does an account in Privacy View' );
$v = $open( JORDAN, $paper );
same( array( true, 'paper', false, false ), array( $v['signed'], $v['signed_via'], $v['cancelled'], $v['ok_to_order'] ), 'signed on paper; ordering still waits' );
same( 'accepted working', $at( $paper ), 'it counts as accepted' );
same( 'accepted', Zjob_Project::quote_state( $paper ), 'everywhere' );
ok( in_array( 'schedule:' . $paper, $steps( JORDAN ), true ), 'and has its steps' );
$C::$says[ $e5 ] = array( 'state' => 'cancelled', 'cancelled_on' => $day( 1 ), 'refund_by' => $day( -9 ) ) + $C::$says[ $e5 ];
$v = $open( JORDAN, $paper );
same( array( true, true, $day( -9 ) ), array( $v['signed'], $v['cancelled'], $v['refund_by'] ), 'cancelled, with the day the refund is due' );
same( 'cancelled working', $at( $paper ), 'it stays in sight until then' );
ok( ! in_array( 'schedule:' . $paper, $steps( JORDAN ), true ), 'with nothing to order, prepare or book' );
$n = $as( JORDAN, static function () use ( $paper ) { return ZJOB_Project_Next::for_project( Zjob_Project::get( $paper ), array(), JORDAN )['main']; } );
same( 'Refund everything the customer paid, the deposit included, by ' . ZJOB_Order_Gate::day( $day( -9 ) ), $n['label'], 'the next step is the refund, by that day' );
ZJOB_Part_Stage::$now = $now + 10 * 86400;
ZJOB_Part_Stage::refresh( array( $paper ) );
same( 'cancelled older', $at( $paper ), 'the day after, it moves on by itself' );
ZJOB_Part_Stage::$now = null;
$C::$says = array();
$open( JORDAN, $paper );
same( 'quote quote', $at( $paper ), 'an agreement that is no longer there no longer counts' );
$as( 0, static function () use ( $e5 ) { return apply_filters( 'zagr_alert_link', '', $e5, JORDAN, 'cancelled' ); } );
same( array( 'cancelled working', $day( 0 ), '' ), array( $at( $paper ), ZJOB_Project_Marks::row( $paper )['agr_on'], ZJOB_Project_Marks::row( $paper )['agr_refund_by'] ), 'told of a cancellation while nobody has it open, it is marked the same minute, and stays until the day is known' );
$A = 'ZJOB_Part_Agreement';
$s = array( 'state' => 'signed', 'signed_at' => '2026-10-05T03:00:00Z', 'signed_via' => 'online' );
same( array( 'state' => 'signed', 'via' => 'online', 'on' => '2026-10-04', 'refund_by' => '' ), $A::summarize( array( array( 'state' => 'cancelled' ), $s ), array( 'ok_to_order' => false, 'state' => 'cancelled' ) ), 'a second sale after a cancelled one is sold work, on the site\'s day' );
same( $A::NOTHING, $A::summarize( array( array( 'state' => 'draft' ) ), array( 'ok_to_order' => false, 'state' => 'draft' ) ), 'one that waits to be signed is nothing yet' );

section( 'A signed receipt is proof' );
list( $e6, $rc ) = $q( JORDAN, 'Sam Exampleson', '6 Sample Ln', 15, array( 'status' => 'accepted', 'accepted_at' => $ago( 12 ), 'doc_number' => '1066', 'billing_invoice_num' => '#2066' ) );
Zdz_Flow_Refs::put( $rc, 'invoice', 'document', '9000001', array( 'external_version' => '3066' ) );
$asked = array();
$GLOBALS['receipt'] = null;
add_filter( 'zrcpt_receipt_for', static function ( $r, $numbers, $jobs ) use ( &$asked ) { $asked = array( $numbers, $jobs ); return in_array( '1066', $numbers, true ) ? $GLOBALS['receipt'] : null; }, 10, 3 );
$GLOBALS['receipt'] = array( 'id' => 9, 'approved' => false, 'signed' => false, 'day' => $day( 5 ), 'by' => SAM );
ZJOB_Part_Stage::refresh( array( $rc ) );
same( array( 'accepted working', array( '3066', '2066', '1066' ), array() ), array( $at( $rc ), $asked[0], $asked[1] ), 'a draft proves nothing; it is asked for by the job\'s numbers' );
$GLOBALS['receipt']['signed'] = true;
ZJOB_Part_Stage::refresh( array( $rc ) );
same( array( 'installed working', $day( 5 ) ), array( $at( $rc ), $row( $rc )['finished_on'] ), 'signed, the work is finished on its day' );
ok( ! in_array( 'schedule:' . $rc, $steps( JORDAN ), true ), 'and has no step left' );
$d = $part( 'ZJOB_Part_Closeout', $rc, MORGAN );
same( array( $day( 5 ), true ), array( $d['day'], $d['reasons'][0]['on'] ), 'closing out offers the receipt and its day' );
$j6 = $j( $e6, JORDAN, SAM, '6 Sample Ln', 1 );
ZJOB_Part_Stage::refresh( array( $rc ) );
same( 'accepted working', $at( $rc ), 'a job that is still open beside it keeps it open' );
$wpdb->delete( 'wp_zdz_jobs', array( 'id' => $j6 ) );
$wpdb->fail = 'nothing';
remove_all_filters( 'zrcpt_receipt_for' );
ZJOB_Part_Stage::refresh( array( $rc ) );
same( 'installed working', $at( $rc ), 'when the app that makes receipts is not there to ask, what was known stays' );
$wpdb->fail = '';

section( 'Who else goes by it' );
foreach ( array( 'class-zjob-my-counts', 'class-zjob-installed-counts' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/' . $f . '.php';
}
$month = ZJOB_Installed_Counts::month_window( '' );
$count = static function () use ( $as, $month ): array { return $as( ALEX, static function () use ( $month ) { return ZJOB_Installed_Counts::count_mine( ALEX, array(), $month ); } ); };
$was   = $count();
list( $e8, $own ) = $q( ALEX, 'Riley Exampleton', '8 Sample Ln', 6, array( 'status' => 'accepted', 'accepted_at' => $ago( 5 ) ) );
$need  = static function () use ( $as ): array { return $as( ALEX, static function () { return array_column( ZJOB_Board::needs_day( ALEX ), 'project_id' ); } ); };
ok( in_array( $own, $need(), true ), 'sold work with no day is on the week board' );
$mark( ALEX, $own, $month['from'] );
$is    = $count();
same( array( 1, 0, 1 ), array( $is['marked'] - $was['marked'], $is['by_jobs'] - $was['by_jobs'], $is['installed'] - $was['installed'] ), 'marked, it counts in the month of its day' );
ok( ! in_array( $own, $need(), true ), 'and needs no day any more' );
same( array( $own ), array_values( array_intersect( (array) ZJOB_Project_Marks::finished_between( $month['from'], $month['to'], 50 ), array( $own ) ) ), 'the homes where work was finished lately have it' );
$close( MORGAN, $own, 'test' );
same( $was['marked'], $count()['marked'], 'closed out as a test, it is no finished work' );
same( array( true, false, false ), array( ZJOB_Project_Marks::is_dropped( ZJOB_Project_Marks::row( $own ) ), ZJOB_Project_Marks::is_dropped( ZJOB_Project_Marks::NONE ), ZJOB_Project_Marks::is_over( ZJOB_Project_Marks::NONE ) ), 'the two questions' );

section( 'The progress bar' );
$bar = static function ( string $pid, int $uid ) use ( $part ): string {
	return implode( ' | ', array_map( static function ( $s ) { return $s['label'] . ':' . $s['at']; }, $part( 'ZJOB_Part_Progress', $pid, $uid )['steps'] ) );
};
list( $e7, $new ) = $q( ALEX, 'Morgan Exampleson', '7 Sample Ln', 2, array( 'status' => 'open' ) );
same( 'Quote:now | Accepted:next | Scheduled:next | Installed:next', $bar( $new, ALEX ), 'a quote that has not gone out' );
same( 'Quote:done | Accepted:done | Scheduled:now | Installed:next', $bar( $work, SAM ), 'sold; nobody who sees no money is told that there is any' );
$GLOBALS['meta'][ MORGAN ]['zdz_data_permissions'] = array( 'view_company_revenue' => 'allow' );
ZJOB_Part_Billing::$said = array( $rc => array( 'invoiced' => true, 'invoices' => 2, 'paid' => false, 'due' => 120.5, 'invoiced_on' => $day( 13 ), 'paid_on' => '', 'as_of' => '' ) );
same( 'Quote:done | Accepted:done | Scheduled:done | Installed:done | Invoiced:done | Paid:now', $bar( $rc, MORGAN ), 'finished and billed: the invoice stands after the work' );
$s = array_column( $part( 'ZJOB_Part_Progress', $rc, MORGAN )['steps'], 'note', 'key' );
same( array( 'By ' . ZJOB_Part_Stage::day_said( $day( 13 ) ) . ' (invoiced)', 'Receipt ' . ZJOB_Part_Stage::day_said( $day( 5 ) ), ZJOB_Part_Stage::day_said( $day( 13 ) ) . ', 2 invoices', '120.50 still due' ), array( $s['accepted'], $s['installed'], $s['invoiced'], $s['paid'] ), 'with the days that are known' );
$GLOBALS['options']['zjob_step_rules'] = array( 'invoice' => array( 'when' => 'accepted' ) );
same( 'Quote:done | Accepted:done | Invoiced:done | Scheduled:done | Installed:done | Paid:now', $bar( $rc, MORGAN ), 'a business that invoices first has it there' );
unset( $GLOBALS['options']['zjob_step_rules'] );
$wpdb->insert( ZJOB_Project_Orders::table(), array( 'project_id' => $work, 'form' => 'any', 'status' => 'open', 'body' => '{}', 'created_at' => $ago( 1 ), 'updated_at' => $ago( 1 ) ) );
same( 'Quote:done | Accepted:done | Ordered:now | Scheduled:next | Installed:next', $bar( $work, SAM ), 'Ordered is there once there is an order' );
same( 'Quote:done | Accepted:done | Cancelled:done | Scheduled:next | Installed:next', $bar( $paper, JORDAN ), 'after a cancellation nothing is next' );
$wpdb->update( 'wp_zdz_work_items', array( 'state' => 'cancelled' ), array( 'id' => $new ) );
same( array( array(), 'Called off: every part of this project was cancelled.' ), array_values( array_intersect_key( $part( 'ZJOB_Part_Progress', $new, ALEX ), array( 'steps' => 1, 'off' => 1 ) ) ), 'and one that was called off has no steps' );
finish();
