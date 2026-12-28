<?php
/**
 * What people did in Estimates while the billing system did not answer, and that no document carries: told to it when it
 * answers again, never over somebody's later word; and who learns that something needs a person.
 *
 *   1. "Mark accepted": on one it has, on one it does not have yet, on one whose change still waits
 *   2. an acceptance that no longer fits goes to an administrator
 *   3. the reference of a new estimate that did not get through
 *   4. a customer's details: they follow, and the later word stays (the table of ZEST_Away_Client)
 *   5. a customer whose email was corrected is not made twice; their details go before their estimate, which waits once
 *   6. one record the billing system does not take holds nobody else up
 *   7. a run that died in the middle of an estimate
 *   8. who is told, when, and how often
 *   9. what the desk's Admin says
 *  10. with the switch off nothing of this happens
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-away-later.php
 *
 * @package Zorderz\Tests
 */

/** The platform's notices: who got what. */
final class ZDZ_Alert_Router {
	public static $sent  = array();
	public static $deaf  = false;
	public static function send( string $type, int $to, string $title, string $message, array $source = array() ): array {
		if ( self::$deaf ) {
			return array();
		}
		self::$sent[] = array( $type, $to, $title, $message );
		return array( 'in_app' );
	}
	public static function is_kiosk_user( int $uid ): bool { return false; }
}

require __DIR__ . '/support/estimate-away-bed.php';
$desk              = $site->store();
$ests              = static function (): int { return count( ZDZ_Test_FB::$ests ); };
ZEST_Desk::$mailer = static function () { return true; };
ZEST_Desk_Catchup::set( true );
ZEST_Away::set( true );

/** What the administrator was told since the last time this was asked: [ title, words ]. */
function rung(): array {
	$out = array();
	foreach ( ZDZ_Alert_Router::$sent as $s ) {
		is_same( array( 'desk_sending', CASEY ), array( $s[0], $s[1] ), 'a notice goes to an administrator of the desk, nobody else' );
		is_same( 0, preg_match( '/morgan|example\.com|555|Street/i', $s[2] . $s[3] ), 'and names no customer: ' . $s[3] );
		$out[] = $s[2] . ': ' . $s[3];
	}
	ZDZ_Alert_Router::$sent = array();
	return $out;
}
/** The job that looks after what is unfinished. */
function tended(): void {
	$GLOBALS['site']->later();
	ZEST_Away::tend();
	ZEST_Later::run();
}
function made_then_away( array $over = array(), int $uid = ALEX ): array {
	back();
	$r = make( $over, $uid );
	ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] );
	away();
	$GLOBALS['site']->later();
	ZEST_Away::answers();
	return $r;
}
function accept( array $r, int $uid = ALEX ): array { return ZEST_Accept_Record::mark( row( $r ), $uid ); }
function is_accepted_there( array $r ): bool { return ZEST_FreshBooks::reads_accepted( there( $r ) ); }

/* 1. "Mark accepted" */

$r = made_then_away();
$a = accept( $r );
is_same( array( true, 'later', 'accepted' ), array( $a['ok'], $a['billing'], row( $r )['status'] ), 'marked accepted while it does not answer: recorded, as ever' );
has( 'did not', $a['message'], 'the person reads no failure', false );
$n = count( ZDZ_Test_FB::$log );
tended();
is_same( false, is_accepted_there( $r ), 'it does not answer yet' );
is_same( true, ZEST_Later::any(), 'and nothing is forgotten' );
back();
tended();
is_same( array( true, false ), array( is_accepted_there( $r ), ZEST_Later::any() ), 'it answers: told' );
$n = count( ZDZ_Test_FB::asked( 'PUT /' ) );
tended();
is_same( $n, count( ZDZ_Test_FB::asked( 'PUT /' ) ), 'once' );

away();
$site->later();
$r = make();
is_same( 'later', accept( $r )['billing'], 'one it does not have yet can be marked accepted' );
back();
tended();
is_same( true, ZEST_Later::any(), 'it is not there yet: that was no try' );
line();
tended();
is_same( array( true, 'done', false ), array( is_accepted_there( $r ), rec( $r )['state'], ZEST_Later::any() ), 'it is there: accepted there too' );

$r = made_then_away();
by_hand( $r, array( array( 'type' => 'qty', 'line' => 1, 'to' => '4' ) ) );
is_same( 'later', accept( $r )['billing'], 'a change of it waits, and it is marked accepted' );
back();
tended();
is_same( false, is_accepted_there( $r ), 'an accepted one is not written into: the change goes first' );
line();
tended();
is_same( array( '1060.00', true ), array( there( $r )['amount']['amount'], is_accepted_there( $r ) ), 'then it is accepted, at what was accepted' );

back();
$r = make();
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'lost', 'GET /estimates' => 'down' );
$a = accept( $r );
is_same( 'later', $a['billing'], 'it fell silent in the middle: kept as well' );
back();
tended();
is_same( true, is_accepted_there( $r ), 'and told' );
rung();

/* 2. it no longer fits */

$r = made_then_away();
accept( $r );
back();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][0]['unit_cost']['amount'] = '500.00';
tended();
is_same( array( false, false ), array( is_accepted_there( $r ), ZEST_Later::any() ), 'its total was changed there since: not written over' );
$told = rung();
is_same( 1, count( $told ), 'an administrator decides' );
has( '#' . $r['number'], $told[0], 'told by its number' );
is_same( 'accept_left', end( ZEST_Desk_Catchup::last()['notes'] )['code'] ?? '', 'and there is a note on the desk\'s Admin' );
$r = made_then_away();
accept( $r );
back();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['ui_status'] = 'declined';
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['display_status'] = 'declined';
tended();
is_same( array( false, 1 ), array( is_accepted_there( $r ), count( rung() ) ), 'declined there: the same' );
$r = made_then_away();
accept( $r );
$wpdb->update( 'wp_zest_estimates', array( 'accepted_at' => null, 'status' => 'created' ), array( 'id' => (int) $r['row_id'] ) );
back();
tended();
is_same( array( false, false, 0 ), array( is_accepted_there( $r ), ZEST_Later::any(), count( rung() ) ), 'taken back since: nothing is told' );
$r = made_then_away();
accept( $r );
$o = get_option( 'zest_later' );
$o[ $r['row_id'] ]['at'] = time() - 31 * 86400;
update_option( 'zest_later', $o );
tended();
back();
tended();
is_same( array( false, 1 ), array( ZEST_Later::any(), count( rung() ) ), 'after a month a person is asked' );

/* 3. its reference */

back();
ZDZ_Test_FB::$says = array( 'PUT /estimates' => array( 503, 'busy' ) );
$r = make();
is_same( array( '', 1 ), array( ZEST_Later::any() ? 'waits' : '', preg_match( '/^DESK-E-/', there( $r )['po_number'] ) ), 'the desk\'s number is still in the reference field' );
is_same( 'LAMP-7', ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] )['po_number'], 'nobody reads it here' );
back();
line();
is_same( array( 'LAMP-7', 'done' ), array( there( $r )['po_number'], rec( $r )['state'] ), 'and its own reference follows, like any change' );

/* 4. a customer's details: the later word stays */

$site->copies();
/** A customer the billing system has, and an estimate of theirs; this site's copy of the customer list is as it was then. */
function customer( array $over = array() ): array {
	static $n = 0;
	$n++;
	back();
	$r   = make( array( 'customer_email' => 'c' . $n . '@example.com', 'customer' => array( 'name' => 'Riley Example', 'email' => 'c' . $n . '@example.com', 'phone' => '555-555-0110', 'street' => '7 Oak Street', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '10001' ) ) + $over );
	$cid = (int) row( $r )['billing_cust_id'];
	ZDZ_Test_FB::$clients[ $cid ] = array( 'mob_phone' => '555-555-0110', 'p_street' => '7 Oak Street', 'p_city' => 'Springfield', 'p_province' => 'NY', 'p_code' => '10001', 'organization' => '' ) + ZDZ_Test_FB::$clients[ $cid ];
	ZEST_Client_Index::upsert_many( array( ZDZ_Test_FB::$clients[ $cid ] ), 1 );
	return $r + array( 'cid' => $cid );
}
function at_customer( array $r, string $k ): string { return (string) ( ZDZ_Test_FB::$clients[ $r['cid'] ][ $k ] ?? '' ); }
function correct( array $r, array $boxes, bool $sure = false, int $uid = ALEX ): array {
	$GLOBALS['zdz_test_current_user'] = $uid;
	return ZEST_Sheet_Customer::save( row( $r ), $uid, $boxes, $sure );
}
function outage(): void { away(); $GLOBALS['site']->later(); ZEST_Away::answers(); }
rung();

$r = customer();
$s = correct( $r, array( 'phone' => '555-555-0111' ) );
is_same( array( true, 'saved', '555-555-0111' ), array( $s['ok'], $s['there'], at_customer( $r, 'mob_phone' ) ), 'on a good day a correction goes onto the customer\'s record at once' );
outage();
$n = count( ZDZ_Test_FB::$log );
$s = correct( $r, array( 'phone' => '555-555-0112', 'street' => '9 Elm Street' ) );
is_same( array( true, 'later', '555-555-0112', '9 Elm Street' ), array( $s['ok'], $s['there'], row( $r )['customer_phone'], row( $r )['customer_street'] ), 'while it does not answer: on the estimate at once' );
is_same( $n, count( ZDZ_Test_FB::$log ), 'and nobody waits for it' );
is_same( false, strpos( serialize( $GLOBALS['zdz_test_options'] ), '9 Elm Street' ), 'what waits is sealed' );
tended();
is_same( '555-555-0111', at_customer( $r, 'mob_phone' ), 'it does not answer yet' );
back();
tended();
is_same( array( '555-555-0112', '9 Elm Street', 'Springfield', false ), array( at_customer( $r, 'mob_phone' ), at_customer( $r, 'p_street' ), at_customer( $r, 'p_city' ), ZEST_Later::any() ), 'it answers: the record has them (the last number was this app\'s own word)' );
is_same( array(), rung(), 'nobody has to do anything' );

$r = customer();
outage();
correct( $r, array( 'phone' => '555-555-0121', 'street' => '9 Elm Street' ) );
back();
ZDZ_Test_FB::$clients[ $r['cid'] ]['p_street'] = '12 Pine Road';
tended();
is_same( array( '555-555-0121', '12 Pine Road' ), array( at_customer( $r, 'mob_phone' ), at_customer( $r, 'p_street' ) ), 'an address somebody typed there meanwhile stays; the number is another question' );
$told = rung();
is_same( 1, count( $told ), 'an administrator is told' );
has( 'address', $told[0], 'of what' );
has( 'phone', $told[0], 'of what', false );

$r = customer();
outage();
correct( $r, array( 'phone' => '555-555-0131' ) );
correct( $r, array( 'phone' => '555-555-0132' ) );
back();
tended();
is_same( '555-555-0132', at_customer( $r, 'mob_phone' ), 'two corrections in one outage: the later one' );

$r = customer();
outage();
correct( $r, array( 'phone' => '555-555-0141' ) );
back();
$s = correct( $r, array( 'phone' => '555-555-0142' ), true );
is_same( 'saved', $s['there'], 'corrected again once it answers' );
tended();
is_same( array( '555-555-0142', false ), array( at_customer( $r, 'mob_phone' ), ZEST_Later::any() ), 'the older one does not come back five minutes later' );

$r = customer();
ZDZ_Test_FB::$says = array( 'PUT /users' => 'lost' );
$s = correct( $r, array( 'phone' => '555-555-0151' ) );
is_same( 'later', $s['there'], 'only this one request got no answer: it follows' );
$site->later();
$s = correct( $r, array( 'phone' => '555-555-0152' ) );
back();
tended();
is_same( '555-555-0152', at_customer( $r, 'mob_phone' ), 'the next one is not held up by what the lost one had written' );
is_same( array(), rung(), 'and nobody is asked about it' );

$r = customer();
outage();
correct( $r, array( 'street' => '9 Elm Street', 'phone' => '555-555-0161' ) );
back();
ZDZ_Test_FB::$clients[ $r['cid'] ]['p_street']  = '9 Elm St.';
ZDZ_Test_FB::$clients[ $r['cid'] ]['mob_phone'] = '+1 (555) 555-0161';
tended();
is_same( array( '9 Elm St.', '+1 (555) 555-0161' ), array( at_customer( $r, 'p_street' ), at_customer( $r, 'mob_phone' ) ), 'the same, written another way: left' );
is_same( array(), rung(), 'without a word' );

$r = customer();
ZDZ_Test_FB::$clients[ $r['cid'] ]['mob_phone'] = '';
ZEST_Client_Index::upsert_many( array( ZDZ_Test_FB::$clients[ $r['cid'] ] ), 1 );
outage();
correct( $r, array( 'phone' => '555-555-0171', 'email' => '' ) );
back();
$mail = at_customer( $r, 'email' );
tended();
is_same( array( '555-555-0171', $mail ), array( at_customer( $r, 'mob_phone' ), at_customer( $r, 'email' ) ), 'nothing there: written; an emptied box never is' );

$r = customer();
ZDZ_Test_FB::$clients[ $r['cid'] ]['mob_phone'] = '555-555-0180';
ZEST_Client_Index::upsert_many( array( ZDZ_Test_FB::$clients[ $r['cid'] ] ), 1 );
outage();
$s = correct( $r, array( 'phone' => '555-555-0181' ) );
is_same( array( false, true ), array( $s['ok'], $s['ask'] ), 'the record said something else before: the person is asked, as on any day, by this site\'s copy' );
$s = correct( $r, array( 'phone' => '555-555-0181' ), true );
back();
tended();
is_same( '555-555-0181', at_customer( $r, 'mob_phone' ), 'they said yes: written' );

$r = customer();
outage();
correct( $r, array( 'phone' => '555-555-0191' ) );
back();
unset( ZDZ_Test_FB::$clients[ $r['cid'] ] );
tended();
is_same( array( false, array() ), array( ZEST_Later::any(), rung() ), 'a customer deleted there since: done with' );

$r = customer();
outage();
correct( $r, array( 'phone' => '555-555-0192' ) );
back();
ZDZ_Test_FB::$says = array( 'PUT /users' => array( 422, json_encode( array( 'response' => array( 'errors' => array( array( 'errno' => 1001, 'field' => 'mob_phone', 'message' => 'no' ) ) ) ) ) ) );
tended();
$told = rung();
is_same( array( false, 1 ), array( ZEST_Later::any(), count( $told ) ), 'refused: not tried for ever, and an administrator is told' );
has( 'refused', $told[0] ?? '', 'why' );
back();

/* 5. no second customer, and their details first */

$r = customer();
outage();
correct( $r, array( 'email' => 'new5@example.com' ) );
$r2 = make( array( 'customer_email' => 'new5@example.com', 'customer' => array( 'name' => 'Riley Example', 'email' => 'new5@example.com', 'phone' => '555-555-0110' ) ) );
back();
$n   = count( ZDZ_Test_FB::$clients );
$out = line();
is_same( array( $n, 'new5@example.com', (string) $r['cid'] ), array( count( ZDZ_Test_FB::$clients ), at_customer( $r, 'email' ), (string) row( $r2 )['billing_cust_id'] ), 'an email corrected in the outage, then an estimate with it: one customer, and the email is on their record' );
outage();
correct( $r, array( 'email' => 'newer5@example.com' ) );
back();
ZDZ_Test_FB::$says = array( 'PUT /users' => array( 503, 'busy' ) );
$r3 = make( array( 'customer_email' => 'newer5@example.com', 'customer' => array( 'name' => 'Riley Example', 'email' => 'newer5@example.com', 'phone' => '555-555-0110' ) ) );
is_same( array( $n, (string) $r['cid'] ), array( count( ZDZ_Test_FB::$clients ), (string) row( $r3 )['billing_cust_id'] ), 'the same when only that write fails, on a day it answers' );
back();
tended();

$r = customer();
outage();
correct( $r, array( 'street' => '20 Birch Street' ) );
$mine = array();
foreach ( array( 1, 2 ) as $i ) {
	$mine[] = make( array( 'billing_cust_id' => (string) $r['cid'], 'customer_email' => (string) row( $r )['customer_email'], 'customer' => array( 'name' => 'Riley Example', 'email' => (string) row( $r )['customer_email'], 'phone' => '555-555-0110' ) ), CASEY );
}
$else = make( array( 'customer_email' => 'else5@example.com' ) );
back();
ZDZ_Test_FB::$says = array( 'PUT /users' => array( 503, 'busy' ) );
line();
is_same( array( 'waits', 'waits', 'done' ), array( rec( $mine[0] )['state'], rec( $mine[1] )['state'], rec( $else )['state'] ), 'their record does not take the address: their estimates wait for it, everybody else\'s go in' );
line();
is_same( array( 'done', 'done', true ), array( rec( $mine[0] )['state'], rec( $mine[1] )['state'], ZEST_Later::any() ), 'once: then they go in, and the address follows' );
back();
tended();
is_same( array( '20 Birch Street', false ), array( at_customer( $r, 'p_street' ), ZEST_Later::any() ), 'by itself' );

$r = customer();
outage();
correct( $r, array( 'street' => '21 Birch Street' ) );
$m = make( array( 'billing_cust_id' => (string) $r['cid'], 'customer' => array( 'name' => 'Riley Example' ) ), CASEY );
is_same( '21 Birch Street', row( $m )['customer_street'], 'a new estimate of theirs takes what was corrected, not the old copy' );
back();
$from = count( ZDZ_Test_FB::$log );
line();
$did = array_values( array_filter( array_map( static function ( $l ) { return $l[0] . ' ' . $l[1]; }, array_slice( ZDZ_Test_FB::$log, $from ) ), static function ( $w ) use ( $r ) { return in_array( $w, array( 'PUT /users/clients/' . $r['cid'], 'POST /estimates/estimates' ), true ); } ) );
is_same( array( 'PUT /users/clients/' . $r['cid'], 'POST /estimates/estimates' ), $did, 'their details go first, so that its paper carries them' );

/* 6. ten customers, one record that is never taken */

$all = array();
foreach ( range( 1, 10 ) as $i ) {
	$all[] = customer();
}
outage();
foreach ( $all as $i => $r ) {
	correct( $r, array( 'phone' => '555-555-02' . str_pad( (string) $i, 2, '0', STR_PAD_LEFT ) ) );
}
back();
ZDZ_Test_FB::$says = array( 'PUT /users/clients/' . $all[0]['cid'] => array( 503, 'busy' ) );
tended();
is_same( array_fill( 0, 9, true ), array_map( static function ( $i ) use ( $all ) { return '555-555-02' . str_pad( (string) $i, 2, '0', STR_PAD_LEFT ) === at_customer( $all[ $i ], 'mob_phone' ); }, range( 1, 9 ) ), 'the others\' go on past it' );
for ( $i = 0; $i < 12; $i++ ) {
	tended();
}
is_same( array( false, 1 ), array( ZEST_Later::any(), count( rung() ) ), 'after twelve tries a person is asked, and it does not wait for ever' );
back();
$GLOBALS['zdz_test_current_user'] = CASEY;
ZEST_Away::set( false );
$r = customer();
away();
$s = correct( $r, array( 'phone' => '555-555-0199' ) );
is_same( array( 'not_saved', false ), array( $s['there'], ZEST_Later::any() ), 'with the switch off: as ever, nothing is kept' );
back();
ZEST_Away::set( true );

/* 7. a run that died in the middle of one */

outage();
$r = make( array( 'customer_email' => 'seven@example.com' ) );
back();
ZDZ_Test_FB::$says = array();
$id                = rec( $r )['doc_id'];
$had               = $ests();
$desk->docs[ $id ] = array( 'fb_state' => 'sending', 'fb_tries' => 1, 'fb_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 7200 ) ) + $desk->docs[ $id ];
rung();
$out = line();
is_same( array( 0, 'waiting' ), array( $out['stuck'], $desk->docs[ $id ]['fb_state'] ), 'it goes back on the line by itself' );
is_same( array(), rung(), 'and nobody is asked to press anything' );
delete_option( 'zest_desk_unsure' );   // ten minutes later
line();
is_same( array( $had + 1, 'done' ), array( $ests(), rec( $r )['state'] ), 'looked for by its number, then made: one estimate' );

/* 8. who is told */

$now               = time();
ZEST_Away::$clock  = static function () use ( &$now ) { return $now; };
$run               = static function ( array $out ) { ZEST_Away::watch( $out + array( 'why' => '', 'done' => 0, 'back' => 0, 'check' => 0, 'stuck' => 0, 'no_email' => 0, 'paused' => false ) ); return rung(); };
$hour              = static function () use ( &$now ) { $now += 3601; ZEST_Away::look_after(); return rung(); };
$waits             = static function ( string $state, int $ago ) use ( $desk, &$now ): void {
	$desk->docs = array( 'd_test' => array( 'id' => 'd_test', 'kind' => 'invoice', 'number' => 'DESK-I-1227-AAAA', 'status' => 'draft', 'fb_state' => $state, 'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now - $ago ), 'view_hash' => '', 'body' => '', 'fb_accept' => '' ) );
};
delete_option( 'zest_away_care' );
$waits( 'waiting', 60 );
is_same( array(), $run( array() ), 'a run that went well: not a word' );
is_same( 1, count( $run( array( 'check' => 1 ) ) ), 'something needs a person: at once' );
is_same( 1, count( $run( array( 'paused' => true ) ) ), 'sending turned itself off: at once' );
is_same( array(), $run( array( 'why' => 'billing_down' ) ), 'the billing system is silent: nobody is told at first' );
$now += 3600;
is_same( array(), $run( array( 'why' => 'billing_down' ) ), 'nor after an hour' );
$now += 3700;
$t = $run( array( 'why' => 'billing_down' ) );
is_same( 1, count( $t ), 'after two hours it is said' );
has( 'Nothing is lost', $t[0], 'calmly' );
$now += 3600;
is_same( array(), $run( array( 'why' => 'billing_down' ) ), 'and not again' );
is_same( array(), $run( array( 'why' => 'busy' ) ), 'a run that found another at work says nothing either way' );
$now += 86400;
is_same( 1, count( $run( array( 'why' => 'billing_down' ) ) ), 'until the next day' );
$run( array() );
is_same( array(), $run( array( 'why' => 'billing_down' ) ), 'after a good run the hours count anew' );
$now += 7300;
is_same( 1, count( $run( array( 'why' => 'billing_down' ) ) ), 'and it is said again when they are over' );
$run( array() );
$run( array( 'why' => 'sign_in_reconnect' ) );
$now += 7300;
ZDZ_Alert_Router::$deaf = true;
is_same( array(), $run( array( 'why' => 'sign_in_reconnect' ) ), 'a notice that reached nobody' );
ZDZ_Alert_Router::$deaf = false;
has( 'connected again', $run( array( 'why' => 'sign_in_reconnect' ) )[0] ?? '', 'is not taken for said' );
$run( array() );
$desk->docs = array();
$run( array( 'why' => 'billing_down' ) );
$now += 7300;
is_same( array(), $run( array( 'why' => 'billing_down' ) ), 'nothing waits: nothing to tell' );
$run( array() );
$run( array( 'why' => 'store_unreachable' ) );
$now += 7300;
has( 'storage', $run( array( 'why' => 'store_unreachable' ) )[0] ?? '', 'the desk\'s own storage is silent: that is always said' );
$run( array() );
is_same( 1, count( $run( array( 'no_email' => 2 ) ) ), 'documents without an email: said' );
is_same( array(), $run( array( 'no_email' => 2 ) ), 'once' );
is_same( array(), $run( array( 'no_email' => 3 ) ), 'one more the same day: not yet' );
$now += 86401;
is_same( 1, count( $run( array( 'no_email' => 3 ) ) ), 'the next day' );
$now += 86401;
is_same( array(), $run( array( 'no_email' => 3 ) ), 'never more of them: never again' );

delete_option( 'zest_away_care' );
$last = static function ( int $ago ) use ( &$now ): void { update_option( ZEST_Desk_Catchup::LAST, array( 'why' => '', 'at' => gmdate( 'Y-m-d\TH:i:s\Z', $now - $ago ) ) ); };
$waits( 'waiting', 20000 );
$last( 60 );
is_same( array(), $hour(), 'once an hour it is looked at whether sending runs: it does' );
$last( 9000 );
has( 'does not run', $hour()[0] ?? '', 'it has not for hours' );
is_same( array(), $hour(), 'said once' );
update_option( 'zest_desk_catchup', 'off' );
has( 'is off', $hour()[0] ?? '', 'it is off while something waits' );
$desk->docs = array();
$now       += 86400;
is_same( array(), $hour(), 'nothing waits: not a word' );
update_option( 'zest_desk_catchup', 'on' );
$waits( 'check', 60 );
$last( 60 );
is_same( array(), $hour(), 'something to check by hand was said when it came' );
$now += 86400;
$last( 60 );
has( 'still needs you', $hour()[0] ?? '', 'and once a day while it is left' );
is_same( array(), ( static function () { ZEST_Away::look_after(); return rung(); } )(), 'the same hour is not looked at twice' );

/* 9. on the desk's Admin */

$lines = static function ( ?array $stats ) use ( &$now ): array { return array_map( static function ( $l ) { return $l['tone'] . ' ' . $l['text']; }, ZEST_Away::health( $stats ) ); };
delete_option( ZEST_Away::SINCE );
$last( 60 );
is_same( array( 'ok Everything is working.' ), $lines( array() ), 'when it works, it says so' );
has( 'bad The desk\'s storage', $lines( null )[0], 'its storage is silent' );
$GLOBALS['zdz_test_user_meta'][ JORDAN ]['zdz_allowed_apps'] = array( 'estimate-creator' );
has( 'warn 1 person with a salesperson\'s code uses Estimates and not this desk', $lines( array() )[0], 'who is left out of it' );
$GLOBALS['zdz_test_user_meta'][ JORDAN ]['zdz_allowed_apps'] = array( 'estimate-creator', 'document-desk' );
is_same( array( 'bad 2 things need a person: see Check by hand below.' ), $lines( array( 'docs' => array( 'check' => 1, 'waiting' => 3 ), 'pays' => array( 'check' => 1 ) ) ), 'what needs a person, and nothing beside it' );
is_same( array( 'ok 3 are on their way to the billing system.' ), $lines( array( 'docs' => array( 'waiting' => 3 ) ) ), 'what is on its way' );
$last( 4000 );
has( 'bad Sending has not run since', $lines( array() )[0], 'sending does not run' );
update_option( ZEST_Desk_Catchup::LAST, array( 'why' => 'sign_in_reconnect', 'at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ) ) );
has( 'connected again', $lines( array() )[0], 'the sign-in' );
update_option( ZEST_Desk_Catchup::LAST, array( 'why' => 'billing_down', 'at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ) ) );
has( 'warn The billing system has not answered since', $lines( array() )[0], 'an outage is no fault of anybody\'s' );
update_option( ZEST_Desk_Catchup::LAST, array( 'why' => 'no_people', 'at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ) ) );
has( 'stopped before its end', $lines( array() )[0], 'another reason' );
update_option( 'zest_desk_catchup', 'off' );
has( 'bad Sending is off', $lines( array() )[0], 'it is off' );
update_option( 'zest_desk_catchup', 'on' );

/* 10. off */

ZEST_Away::set( false );
is_same( array(), $lines( array() ), 'with the switch off the Admin says nothing of it' );
is_same( array( array(), array() ), array( $run( array( 'check' => 3, 'paused' => true ) ), $hour() ), 'and nobody is told anything new' );
away();
$r = make( array( 'customer_email' => 'ten@example.com' ) );
$a = accept( $r );
back();
$r = make( array( 'customer_email' => 'ten@example.com' ) );
ZDZ_Test_FB::$says = array( 'GET /estimates' => 'down' );
$a = accept( $r );
is_same( array( 'not_told', false ), array( $a['billing'], ZEST_Later::any() ), 'an acceptance it did not hear is not kept, and the person reads so, as ever' );
has( 'did not take it over', $a['message'], 'in the same words' );

done();
