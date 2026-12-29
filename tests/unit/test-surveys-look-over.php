<?php
/**
 * Surveys: a batch somebody looks over before anything is made. Who comes in (added by hand, chosen by what spreads the
 * batch, companies left out by rules and by the Ai), the ticks, and what the CRM gets. On a real (SQLite) database, the
 * platform's own billing client with made-up answers, and a CRM that keeps what it is given.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-surveys-look-over.php
 */

require __DIR__ . '/support/surveys-billing-world.php';
zsv220_load( array( 'db', 'settings', 'budget', 'owed', 'note-reader', 'send-once', 'billing', 'copies', 'sources', 'batch', 'survey-manager', 'tasks', 'dashboard' ) );
require __DIR__ . '/support/surveys-lite-db.php';
ZSV_Billing::$clock   = array( 'ZSV220_Billing', 'now' );
ZSV_Billing::$sleeper = array( 'ZSV220_Billing', 'sleep' );
zsv220_registry();
require $zsv220_root . '/zorderz/inc/class-zdz-core-crypto.php';
require $zsv220_root . '/zorderz/inc/class-zdz-sealed.php';
require __DIR__ . '/support/people-on-the-books.php';
if ( ! class_exists( 'ZDZ_Name_Match' ) && is_file( $zsv220_root . '/zorderz/inc/class-zdz-name-match.php' ) ) {
	require $zsv220_root . '/zorderz/inc/class-zdz-name-match.php';
}

use ZSV220_Billing as B;
use ZSV220_Owners as Own;

/** The people of the business, by their letters. */
class ZDZ_Party {
	public static function selectable_people( $a = array() ) {
		return array( array( 'id' => 5, 'name' => 'Alex Example', 'initials' => 'AE' ), array( 'id' => 6, 'name' => 'Jordan Sample', 'initials' => 'JS' ) );
	}
}

$db = $crm = null;
/** Paid invoices, the newest first: [ number => { client: …, amount, notes, lines } ]. */
function site( array $jobs, array $options = array() ): void {
	global $db, $crm;
	B::reset( array() );
	Own::reset();
	ZDZ_Capabilities::flush();
	$db = zsv_lite_site();
	$GLOBALS['zdz_test_options'] += $options + array( 'zsv_operator_name' => 'Casey Example' );
	$crm         = new ZSV_Lite_CRM();
	B::$invoices = B::$clients = array();
	ZSV_Screening::$ask     = null;
	ZSV_Screening::$outside = false;
	zdz_test_people( array( 'Riley Vincent', 'Casey Example', 'Blake Example' ) );
	$n = 0;
	foreach ( $jobs as $id => $j ) {
		$cid                 = $j['cid'] ?? 6000 + $id % 1000;
		$inv                 = B::invoice( $id, ++$n, $j['amount'] ?? 100, 0, $cid );
		$inv['invoice_number'] = (string) ( $j['number'] ?? $id );
		$inv['city']         = $j['city'] ?? '';
		$inv['notes']        = $j['notes'] ?? '';
		$inv['lines']        = array( array( 'name' => $j['work'] ?? 'Service' ) );
		B::$invoices[]       = $inv;
		B::$clients[ $cid ]  = B::client( $cid, array( 'fname' => $j['first'] ?? 'Sam', 'lname' => $j['last'] ?? 'Example', 'p_city' => $j['city'] ?? 'Springfield', 'email' => $j['email'] ?? "customer$cid@example.com", 'mob_phone' => $j['phone'] ?? '' ) );
	}
}
function manager(): ZSV_Survey_Manager { return new ZSV_Survey_Manager( zsv220_client(), $GLOBALS['crm'] ); }
/** Press Run batch and go on until it waits for somebody, is done, or stops. */
function look( array $ask = array(), int $size = 0 ): array {
	$a = manager()->batch()->step( '', $size, array( 'look' => true ) + $ask );
	for ( $i = 0; $i < 60 && empty( $a['error'] ) && ! $a['done'] && ! $a['waiting']; $i++ ) {
		$a = manager()->batch()->step( $a['batch'] );
	}
	return $a;
}
/** Tick these and go on to the end. */
function make( array $a, array $keep ): array {
	$a = manager()->batch()->step( $a['batch'], 0, array( 'keep' => $keep ) );
	for ( $i = 0; $i < 60 && empty( $a['error'] ) && ! $a['done']; $i++ ) {
		$a = manager()->batch()->step( $a['batch'] );
	}
	return $a;
}
function names( array $a ): array { return array_column( $a['candidates'] ?? array(), 'name' ); }
function rows(): array { return $GLOBALS['db']->get_results( 'SELECT * FROM wp_zdz_survey_leads ORDER BY id' ); }
function people( int $n ): array {
	$out = array();
	foreach ( array( 'Riley', 'Casey', 'Blake', 'Drew', 'Robin', 'Morgan', 'Devin' ) as $i => $f ) {
		if ( $i < $n ) {
			$out[ 1001 + $i ] = array( 'first' => $f, 'last' => 'Example' );
		}
	}
	return $out;
}

echo "── looked over first\n";
site( people( 4 ) );
$a = look();
ok( $a['waiting'] && ! $a['done'] && array( 'Riley Example', 'Casey Example', 'Blake Example', 'Drew Example' ) === names( $a ), 'the customers are shown', $a );
ok( array() === rows() && array() === $crm->asked( 'newLead' ) && array() === $crm->asked( 'newContact' ), 'and nothing has been made' );
$c = $a['candidates'][0];
ok( 'customer6001@example.com' === $c['email'] && 'Springfield' === $c['city'] && '' === $c['warn'] && ! $c['picked'] && ! $c['unscreened'], 'with what one decides by', $c );
$raw = (string) $GLOBALS['zdz_test_options']['zsv_batch_run_chosen'];
ok( false === strpos( $raw, 'Riley' ) && false === strpos( $raw, 'example.com' ) && false === strpos( serialize( $GLOBALS['zdz_test_options']['zsv_batch_run'] ), 'Riley' ), 'what is kept meanwhile cannot be read from the database' );
$b = manager()->batch()->step( '', 0, array( 'look' => true ) );
ok( $b['waiting'] && $b['resumed'] && $b['batch'] === $a['batch'] && names( $a ) === names( $b ), 'another screen sees the same batch waiting' );
$a = make( $a, array( 1001, 1003 ) );
ok( $a['done'] && 2 === $a['created'] && 2 === $a['stats']['not_chosen'] && 4 === array_sum( $a['stats'] ), 'the ticked ones get theirs', $a['stats'] );
ok( array( 'Riley', 'Blake' ) === array_column( rows(), 'first_name' ) && 2 === count( $crm->asked( 'newLead' ) ), 'and nobody else' );
$row = $db->get_row( 'SELECT * FROM wp_zdz_survey_batches' );
ok( 2 === (int) $row['leads_created'] && 2 === (int) $row['not_chosen'] && 4 === (int) $row['eligible'] && 'completed' === $row['status'], 'the batch\'s line says so', $row );
ok( ! isset( $GLOBALS['zdz_test_options']['zsv_batch_run_chosen'] ) && ! isset( $GLOBALS['zdz_test_options']['zsv_batch_run'] ), 'nothing is kept once it is done' );
ok( array( 'Casey Example', 'Drew Example' ) === names( look() ), 'those who were not ticked are offered again, the others are not' );

echo "── nobody, or not now\n";
site( people( 2 ) );
$a = look();
$x = manager()->batch()->step( $a['batch'], 0, array( 'cancel' => true ) );
ok( $x['cancelled'] && $x['done'] && 0 === $x['created'] && array() === rows() && 0 === (int) $db->get_var( 'SELECT COUNT(*) FROM wp_zdz_survey_batches' ), 'cancelled: nothing is made, and no line is left', $x );
ok( 'gone' === ( manager()->batch()->step( $a['batch'], 0, array( 'keep' => array( 1001 ) ) )['code'] ?? '' ) && array() === rows(), 'a press on another screen after that makes nothing' );
$a = look();
$a = make( $a, array() );
ok( $a['done'] && 0 === $a['created'] && 2 === $a['stats']['not_chosen'], 'nobody ticked: nobody gets one' );
$a = look();
$one = manager()->batch()->step( $a['batch'], 0, array( 'keep' => array( 1001, 1002 ) ) );
$two = manager()->batch()->step( $a['batch'], 0, array( 'keep' => array( 1001, 1002 ) ) );
ok( 2 === $one['created'] && 'gone' === ( $two['code'] ?? '' ) && 2 === count( rows() ), 'the same press twice makes them once' );
site( people( 2 ) );
$a = look();
manager()->exclude_customer_with_reason( array( 'email' => 'customer6001@example.com', 'reason' => 'Asked not to be called' ) );
$a = make( $a, array( 1001, 1002 ) );
ok( 1 === $a['created'] && 1 === $a['stats']['do_not_survey'], 'somebody left out while the batch waited gets none', $a['stats'] );
site( people( 1 ) );
ok( ! look()['done'] && 'waiting' === manager()->run_batch()['error'] && array() === rows(), 'a program does not decide in place of the person it waits for' );

echo "── who comes in when there are more than fit\n";
$jobs = array(
	1001 => array( 'first' => 'Riley', 'notes' => '(AE)', 'city' => 'Springfield' ),
	1002 => array( 'first' => 'Casey', 'notes' => '(AE)', 'city' => 'Springfield' ),
	1003 => array( 'first' => 'Blake', 'notes' => '(AE)', 'city' => 'Northtown' ),
	1004 => array( 'first' => 'Drew', 'notes' => '(JS)', 'city' => 'Springfield' ),
	1005 => array( 'first' => 'Robin', 'notes' => '(AE)', 'city' => 'Springfield', 'amount' => 900, 'work' => 'Installation' ),
);
site( $jobs, array( 'zsv_batch_size' => 3 ) );
$a = look();
ok( array( 'Riley Example', 'Drew Example', 'Blake Example' ) === names( $a ), 'another salesperson, then another town', names( $a ) );
ok( array( 'Alex Example', 'Jordan Sample', 'Alex Example' ) === array_column( $a['candidates'], 'salesperson' ), 'each with their salesperson' );
ok( 2 === $a['stats']['capacity_cap'], 'the rest are for the next batch', $a['stats'] );
make( $a, array_column( $a['candidates'], 'n' ) );
ok( array( 'AE', 'JS', 'AE' ) === array_column( rows(), 'salesperson_code' ) && 'Jordan Sample' === rows()[1]['salesperson_name'], 'and it is on the follow-up' );
site( $jobs, array( 'zsv_batch_size' => 3 ) );
ok( 'Robin Example' === names( look( array( 'word' => 'installation' ) ) )[0], 'a word a person gave goes before everything' );
site( $jobs, array( 'zsv_batch_size' => 2, 'zsv_spread' => '0' ) );
ok( array( 'Riley Example', 'Casey Example' ) === names( look() ), 'not spread: by the list' );
site( $jobs, array( 'zsv_batch_size' => 2, 'zsv_spread' => '0', 'zsv_large_job' => 500 ) );
ok( array( 'Robin Example', 'Riley Example' ) === names( look() ), 'a larger job first' );
site( $jobs );
ok( 2 === count( names( look( array(), 2 ) ) ), 'the size of this one batch' );

echo "── companies\n";
$some = array(
	1001 => array( 'first' => 'Example', 'last' => 'Property Management', 'email' => 'office@example.com' ),
	1002 => array( 'first' => 'Riley', 'last' => 'Vincent', 'email' => 'c.s@gmail.com' ),   // a mail service anybody uses says nothing of a company, so a real one stands here, with a name too short for anybody to have there
	1003 => array( 'first' => 'Casey', 'last' => 'Example', 'email' => 'casey@example.org' ),
	1004 => array( 'first' => 'Blake', 'last' => 'Example', 'email' => 'blake@example.net' ),
);
site( $some );
ok( 4 === count( names( look() ) ), 'not screened unless the business says so' );
site( $some, array( 'zsv_company_screen' => 'rules' ) );
$a = look();
ok( array( 'Riley Vincent', 'Casey Example', 'Blake Example' ) === names( $a ) && array( 'Example Property Management' ) === $a['companies'] && 1 === $a['stats']['company'], 'by rules: a company word in the name, whole', $a );
ok( array( false, false, false ) === array_column( $a['candidates'], 'unscreened' ), 'nobody was promised more' );
site( $some, array( 'zsv_company_screen' => 'ai', 'zsv_company_about' => 'a repair service' ) );
$asked = array();
ZSV_Screening::$ask = static function ( $role, $request, $ctx ) use ( &$asked ) { $asked[] = array( $role, $request ); return array( 'json' => array( 'companies' => array( 2 ) ) ); };
$a = look();
ok( array( 'Riley Vincent', 'Casey Example' ) === names( $a ) && array( 'Example Property Management', 'Blake Example' ) === $a['companies'] && 1 === count( $asked ), 'the Ai is asked once, about those the rules cannot tell', $a );
$text = $asked[0][1]['messages'][0]['content'];
ok( 'classify' === $asked[0][0] && "1 | a person | their own, .org | not known | Service\n2 | a person | their own, .net | not known | Service" === $text && false !== strpos( $asked[0][1]['system'], 'a repair service' ), 'it sees a number and the kind of name and address, not who they are, and nobody who is plain already', $text );
site( $some, array( 'zsv_company_screen' => 'ai' ) );
ZSV_Screening::$outside = true;
$n = 0;
ZSV_Screening::$ask = static function () use ( &$n ) { $n++; return array( 'json' => array( 'companies' => array() ) ); };
zdz_test_people( array() );
$a = look();
ok( 0 === $n && array( true, true ) === array_column( array_slice( $a['candidates'], 1 ), 'unscreened' ), 'an outside service is not asked while the site knows no customer by name; they are marked', $a );
site( $some, array( 'zsv_company_screen' => 'ai' ) );
$n = 0;
ZSV_Screening::$ask = static function () use ( &$n ) { $n++; return null; };
$a = look();
ok( 2 === $n && array( 'Riley Vincent' => false, 'Casey Example' => true, 'Blake Example' => true ) === array_combine( names( $a ), array_column( $a['candidates'], 'unscreened' ) ), 'it cannot be asked: once more, then they stay and are marked', $a );
make( $a, array( 1002, 1003 ) );
ok( array( '0', '1' ) === array_map( 'strval', array_column( rows(), 'unscreened' ) ), 'on the follow-up too' );
site( array( 1001 => array( 'first' => 'Blake', 'email' => 'blake@example.net' ), 1002 => array( 'first' => 'Casey', 'email' => 'c.s@gmail.com' ) ), array( 'zsv_company_screen' => 'ai', 'zsv_batch_size' => 1 ) );
ZSV_Screening::$ask = static function () { return array( 'json' => array( 'companies' => array( 1 ) ) ); };
$a = look();
ok( array( 'Casey Example' ) === names( $a ), 'a company\'s place goes to the next customer', $a );
manager()->batch()->step( $a['batch'], 0, array( 'cancel' => true ) );
ok( 1 === look()['stats']['previously_seen'], 'a company is not asked about again with every batch' );

echo "── added by hand\n";
site( array(
	1001 => array( 'first' => 'Riley', 'phone' => '(555) 555-0142' ),
	1002 => array( 'first' => 'Casey', 'last' => 'Sample', 'cid' => 6100, 'work' => 'Repair', 'amount' => 120 ),
	1003 => array( 'first' => 'Casey', 'last' => 'Sample', 'cid' => 6100, 'work' => 'Installation', 'amount' => 300, 'number' => 'A-77' ),
	1004 => array( 'first' => 'Blake', 'last' => 'Smyth' ),
	1005 => array( 'first' => 'Drew', 'last' => 'Unpaid' ),
), array( 'zsv_batch_size' => 2 ) );
B::$invoices[4]['outstanding'] = array( 'amount' => '10.00' );
$find = static function ( string $q ) { return manager()->picks()->find( $q, 52 ); };
ok( array( 1002, 1003 ) === array_column( $find( 'casey sample' )['results'], 'id' ), 'by name: every job of theirs', $find( 'casey sample' ) );
ok( array( 1003 ) === array_column( $find( '#a-77' )['results'], 'id' ), 'by the invoice number' );
ok( array( 1002, 1003 ) === array_column( $find( 'customer6100' )['results'], 'id' ), 'by a part of the address' );
ok( array( 1001 ) === array_column( $find( '555-0142' )['results'], 'id' ), 'by a part of the phone number', $find( '555-0142' ) );
$s = $find( 'smith' )['results'];
ok( array() === $s || ( 1 === count( $s ) && $s[0]['sounds'] ), 'by the sound of the name, and marked', $s );
ok( array() === $find( 'unpaid' )['results'] && isset( $find( 'x' )['error'] ), 'not a job that is not paid; and one letter is no search' );
$find( 'casey sample' );
$p = ZSV_Picks::pick( array( 1002 ), 52 );
$p = ZSV_Picks::pick( array( 1003, 1002 ), 52 );
ok( 1 === count( $p['picks'] ) && array( 1002, 1003 ) === array_column( $p['picks'][0]['jobs'], 'id' ), 'two jobs of one customer are one line', $p );
ok( isset( ZSV_Picks::pick( array( 1001 ), 52 )['error'] ) && isset( ZSV_Picks::pick( array( 1002 ), 53 )['error'] ), 'only what this person found' );
ok( false === strpos( (string) $GLOBALS['zdz_test_options']['zsv_batch_picks'], 'Casey' ), 'the list cannot be read from the database' );
ok( null === $find( 'casey sample' )['results'][0]['before'] && '' === $find( 'casey sample' )['note'], 'somebody on no follow-up: nothing is said' );
$day = static function ( int $ago ): string { return gmdate( 'M j, Y', time() - $ago * 86400 ); };
$at  = static function ( int $ago ): string { return gmdate( 'Y-m-d H:i:s', time() - $ago * 86400 ); };
$db->follow_up( array( 'batch_id' => 99, 'email' => 'customer6100@example.com', 'created_at' => $at( 0 ) ) );
$a = look();
ok( array( 'Casey Sample', 'Riley Example' ) === names( $a ), 'they come first, and count toward the size', $a );
$c = $a['candidates'][0];
ok( $c['picked'] && 2 === $c['jobs'] && 'On a follow-up since ' . $day( 0 ) . ', not emailed yet (batch #99)' === $c['warn'] && ! $c['sure'], 'what speaks against them is said', $c );
$a = make( $a, array( 1002 ) );
$r = rows()[1];
ok( 1 === $a['created'] && '1' === (string) $r['picked'] && 2 === (int) $r['job_count'] && '1002, A-77' === $r['invoice_refs'] && 420.0 === (float) $r['total_amount'] && 'Repair; Installation' === $r['work_description'], 'a person who ticks them all the same gets one follow-up for both jobs', $r );
$note = $crm->asked( 'newLead' )[0]['lead']['note'][0]['body'];
ok( false !== strpos( $note, "\nJob 1: " ) && false !== strpos( $note, "(invoice A-77), Installation, " ) && false !== strpos( $note, "\nTogether: " ), 'the lead names each job', $note );
ok( array() === ZSV_Picks::shown(), 'and they are off the list' );
site( people( 2 ), array( 'zsv_batch_size' => 1 ) );
$find( 'casey' );
ZSV_Picks::pick( array( 1002 ), 52 );
$a = look();
manager()->batch()->step( $a['batch'], 0, array( 'cancel' => true ) );
ok( 1 === count( ZSV_Picks::shown() ), 'a cancelled batch leaves them on the list' );
make( look(), array() );
ok( array() === ZSV_Picks::shown(), 'somebody who said no to them takes them off' );
ZSV_Picks::pick( array( 1002 ), 52 );
$find( 'casey' );
ZSV_Picks::pick( array( 1002 ), 52 );
manager()->run_batch();
ok( 1 === count( ZSV_Picks::shown() ) && 1 === count( rows() ), 'a program\'s batch leaves them waiting', rows() );
ok( array() === ZSV_Picks::unpick( 1002 )['picks'], 'one can take them off again' );

echo "── added by hand: who was surveyed before\n";
$cards = array(   // the follow-ups of one customer (days ago: opened, emailed) => the line, is it asked about, does no email go
	'emailed this year'                  => array( array( array( 200, 190 ) ), 'Surveyed before, on ' . $day( 190 ) . ' (batch #7)', true, true ),
	'emailed this year, opened before'   => array( array( array( 400, 300 ) ), 'Surveyed before, on ' . $day( 300 ) . ' (batch #7)', true, true ),
	'opened this year'                   => array( array( array( 30, null ) ), 'On a follow-up since ' . $day( 30 ) . ', not emailed yet (batch #7)', true, false ),
	'opened this year, emailed long ago' => array( array( array( 900, 890 ), array( 30, null ) ), 'On a follow-up since ' . $day( 30 ) . ', not emailed yet (batch #8)', true, false ),
	'emailed longer ago'                 => array( array( array( 500, 490 ) ), 'Surveyed before, on ' . $day( 490 ) . ' (batch #7)', false, false ),
	'opened longer ago'                  => array( array( array( 500, null ) ), 'On a follow-up since ' . $day( 500 ) . ', not emailed yet (batch #7)', false, false ),
);
foreach ( $cards as $what => list( $rows, $line, $ask, $mailed ) ) {
	site( people( 2 ) );
	foreach ( $rows as $i => $r ) {
		$db->follow_up( array( 'batch_id' => 7 + $i, 'email' => 'customer6002@example.com', 'created_at' => $at( $r[0] ), 'email_sent_at' => null === $r[1] ? null : $at( $r[1] ) ) );
	}
	$f = $find( 'casey' );
	ok( array( 'line' => $line, 'ask' => $ask, 'emailed' => $mailed ) === $f['results'][0]['before'] && '' === $f['results'][0]['warn'], $what, $f['results'][0] );
	ZSV_Picks::pick( array( 1002 ), 52, $ask );   // the page asks, and the person says yes
	ok( array( $line, $ask ) === array( ZSV_Picks::shown()[0]['before'], ZSV_Picks::shown()[0]['lately'] ) && true === $find( 'casey' )['results'][0]['listed'], $what . ': and beside them on the list', ZSV_Picks::shown() );
	$c = look()['candidates'][0];
	ok( $c['picked'] && ( $ask ? $line : '' ) === $c['warn'] && $ask === $c['sure'], $what . ': the question is asked once', $c );
}
site( people( 2 ) );
$id = $db->follow_up( array( 'batch_id' => 7, 'email' => 'customer6002@example.com', 'created_at' => $at( 500 ), 'email_send_log' => '["some time in spring"]' ) );
$f  = $find( 'casey' )['results'][0]['before'];
ok( true === $f['ask'] && true === $f['emailed'], 'an email went whose day cannot be read: it is asked about, and no second one goes', $f );
site( people( 2 ) );
$db->follow_up( array( 'batch_id' => 7, 'email' => 'customer6002@example.com', 'created_at' => $at( 30 ) ) );
$find( 'casey' );
ZSV_Picks::pick( array( 1002 ), 52, true );
$db->query( "UPDATE wp_zdz_survey_leads SET email_sent_at = '" . $at( 1 ) . "'" );
$c = look()['candidates'][0];
ok( ! $c['sure'] && 0 === strpos( $c['warn'], 'Surveyed before, on ' ), 'what is said has changed since they were added: a person decides again', $c );
site( people( 2 ) );
$db->broken = array( 'survey_leads WHERE email IN (' );
$f = $find( 'casey' );
ok( 1 === count( $f['results'] ) && null === $f['results'][0]['before'] && 'Who was surveyed before could not be checked this time.' === $f['note'], 'the follow-ups cannot be read: the search finds them, and says so', $f );
ok( 1 === count( ZSV_Picks::pick( array( 1002 ), 52, true )['picks'] ) && 'Who was surveyed before could not be checked this time.' === ZSV_Picks::shown()[0]['before'], 'and nobody is stopped' );
$db->broken = array();
site( people( 2 ) );
$db->follow_up( array( 'batch_id' => 7, 'email' => 'customer6002@example.com', 'created_at' => $at( 900 ), 'operator_status' => 'excluded' ) );
ok( 'Left out of surveys on an earlier follow-up' === $find( 'casey' )['results'][0]['warn'], 'somebody a person left out before reasons were kept' );

echo "── one apostrophe\n";
foreach ( array( "'", '’', '‘', 'ʼ', '´' ) as $theirs ) {
	site( array( 1001 => array( 'first' => 'Shay', 'last' => 'O' . $theirs . 'Sample' ), 1002 => array( 'first' => 'Casey', 'last' => 'Osample' ) ) );
	foreach ( array( "'", '’', '‘', 'ʼ', '`' ) as $typed ) {
		ok( array( 1001 ) === array_column( $find( 'shay o' . $typed . 'sample' )['results'], 'id' ), $theirs . ' is found by ' . $typed );
	}
}
site( people( 1 ) );
$db->follow_up( array( 'first_name' => 'Shay', 'last_name' => 'O’Sample', 'email' => 'shay@example.com' ) );
ok( 'shay@example.com' === ZSV_Exclusions::address_of( "Shay O'Sample" ) && 'shay@example.com' === ZSV_Exclusions::address_of( 'shay o’sample' ), 'and left out of surveys by either' );

echo "── what the CRM knows, and gets\n";
site( array( 1001 => array( 'first' => 'Riley', 'city' => 'Springfield', 'work' => 'Repair', 'notes' => '(AE)', 'amount' => 420 ) ), array( 'zsv_work_categories' => array( 'Repair', 'Other' ), 'zsv_lead_tag' => 'Survey', 'zsv_pipelines' => array( 'Repair' => 'After the job', '' => '3' ) ) );
$crm->sets = array( array( 'id' => 8, 'name' => 'Sales' ), array( 'id' => 9, 'name' => 'After the Job' ) );
make( look(), array( 1001 ) );
$lead = $crm->asked( 'newLead' )[0]['lead'];
$id   = array_key_first( $crm->contacts );
ok( 'Satisfaction follow-up: Repair for Riley Example in Springfield' === $lead['description'] && 9 === $lead['stagesetId'] && array( 'Survey' ) === $lead['tags'] && array( array( 'id' => $id ) ) === $lead['contacts'], 'whose it is, where it goes, and the customer on it', $lead );
ok( array( 'givenName' => 'Riley', 'familyName' => 'Example' ) === $crm->contacts[ $id ]['made']['name'] && 'customer6001@example.com' === $crm->contacts[ $id ]['made']['email'][0]['address'], 'a contact is made for somebody the CRM does not know' );
ok( false !== strpos( $lead['note'][0]['body'], 'Salesperson: Alex Example (AE)' ) && false !== strpos( $lead['note'][0]['body'], "\nAmount: " ) && ! isset( $lead['value'] ), 'the note has the amount and the salesperson; the sales figures count nothing twice', $lead['note'] );
ok( (string) $id === (string) rows()[0]['crm_contact_id'], 'and the follow-up knows the contact' );
site( people( 5 ) );
$crm->contacts = array(
	31 => array( 'email' => 'customer6001@example.com', 'leads' => array( array( 'id' => 61, 'description' => 'Satisfaction survey for Riley', 'createdTime' => gmdate( 'c', time() - 40 * 86400 ) ) ) ),
	32 => array( 'email' => 'customer6002@example.com', 'leads' => array( array( 'id' => 62, 'description' => 'Satisfaction survey for Casey', 'createdTime' => gmdate( 'c', time() - 900 * 86400 ) ), array( 'id' => 63, 'description' => 'A new door' ) ) ),
	33 => array( 'email' => 'customer6003@example.com', 'notes' => array( array( 'note' => "[Surveys] Excluded from survey\nReason: Do not contact again\nScope: this job only" ) ) ),
	34 => array( 'email' => 'customer6004@example.com', 'notes' => array( array( 'note' => "[Surveys] Excluded from survey\nReason: Handled by phone\nScope: this job only" ) ) ),
	35 => array( 'email' => 'customer6005@example.com', 'leads' => array( array( 'id' => 65, 'description' => 'Satisfaction survey' ) ) ),
);
$crm->leads[65] = array( 'status' => 10, 'createdTime' => gmdate( 'c', time() - 10 * 86400 ) );
$a = look();
ok( array( 'Casey Example' => '', 'Drew Example' => 'Handled by phone' ) === array_combine( names( $a ), array_column( $a['candidates'], 'warn' ) ), 'surveyed there within the year, or asked to be left alone: out; an older survey: in; left out of one job: in, and said', $a );
ok( 2 === $a['stats']['recently_surveyed'] && 1 === $a['stats']['do_not_survey'], 'each counted for what it is', $a['stats'] );
make( $a, array( 1002, 1004 ) );
ok( array( array( array( 'id' => 32 ) ), array( array( 'id' => 34 ) ) ) === array_column( array_column( $crm->asked( 'newLead' ), 'lead' ), 'contacts' ) && array() === $crm->asked( 'newContact' ), 'the contact the CRM has is the one the lead goes on' );
site( array( 1001 => array( 'first' => 'Riley' ) ) );
$crm->contacts = array( 41 => array( 'email' => 'other@example.com', 'phone' => array( array( 'number' => '+1 (555) 010-1' ) ) ), 42 => array( 'email' => 'old@example.com', 'phone' => array( array( 'number' => '555-0101' ) ) ) );
B::$clients[6001]['mob_phone'] = '555 0101';
make( look(), array( 1001 ) );
ok( array( array( 'id' => 42 ) ) === $crm->asked( 'newLead' )[0]['lead']['contacts'], 'nobody with the address: the one with the same phone number', $crm->asked( 'newLead' ) );

zsv220_done();
