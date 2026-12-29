<?php
/**
 * Surveys: where a batch's invoices and customers come from (ZSV_Copies, ZSV_Sources), through the platform's own
 * capability registry, billing client and service breaker.
 *
 *   - the site's invoice copy first, with not one request to the billing system while it is current;
 *   - the billing system when the copy cannot answer; the copy as of its last catch-up when the billing system does not
 *     give the list, up to the age limit, with how old it is and why;
 *   - a customer from the copy alone while it is fresh or the billing system cannot be relied on, from the billing
 *     system otherwise, and an older copy when that one does not answer;
 *   - a customer neither could be asked about is "failed", never "no e-mail";
 *   - a batch waits as little as it can on a billing system that does not answer, and stops, saying who can help, only
 *     when nobody can be looked up.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-surveys-copies.php
 */

require __DIR__ . '/support/surveys-billing-world.php';
zsv220_load( array( 'settings', 'billing', 'copies', 'sources' ) );
ZSV_Billing::$clock   = array( 'ZSV220_Billing', 'now' );
ZSV_Billing::$sleeper = array( 'ZSV220_Billing', 'sleep' );
zsv220_registry();

use ZSV220_Billing as B;
use ZSV220_Owners as Own;

const DAY = 86400;

function fresh_start( array $plan = array() ): void {
	B::reset( $plan );
	Own::reset();
	unset( $GLOBALS['zdz_test_options']['zsv_copies_first'], $GLOBALS['zdz_test_options']['zsv_copy_max_age_days'], $GLOBALS['zdz_test_transients'] );
	$GLOBALS['zdz_test_current_user'] = 52;
	$GLOBALS['zdz_test_user_roles']   = array( 52 => array( 'zdz_operator' ) );
	ZDZ_Capabilities::flush();
	B::$invoices   = array( B::invoice( 1001, 5, 400 ), B::invoice( 1002, 20, 250 ), B::invoice( 1003, 30, 300 ), B::invoice( 1004, 100, 90 ) );
	Own::$invoices = B::$invoices;
	B::$clients    = array();
	foreach ( range( 5001, 5009 ) as $id ) {
		B::$clients[ $id ] = B::client( $id, array( 'fname' => 'Riley' ) );   // Riley from the billing system, Sam from the copy
	}
}
function invoice_copy( string $why = '', int $hours_ago = 1 ): void {
	Own::$why       = $why;
	Own::$caught_up = time() - $hours_ago * 3600;
}
function customer_copy( int $hours_ago = 5, array $ids = array( 5001, 5002, 5003 ) ): void {
	Own::$contacts = '';
	Own::$swept    = time() - $hours_ago * 3600;
	foreach ( $ids as $id ) {
		Own::$clients[ $id ] = Own::client( $id );
	}
}
/** A request's readers. */
function sources( bool $on_copy = false, string $token = 'test-token' ): array {
	$b = new ZSV_Billing( zsv220_client( $token ) );
	$c = new ZSV_Copies();
	return array( new ZSV_Sources( $b, $c, $on_copy ), $b, $c );
}
function listed( ?ZSV_Sources $s = null, int $days = 90, bool $own = false ): array {
	$s = $s ?? sources()[0];
	$p = array( 'search[date_min]' => gmdate( 'Y-m-d', time() - $days * DAY ), 'per_page' => 100 );
	try {
		return array( 'ids' => array_column( $s->invoices( $days, $p, $own ), 'invoiceid' ), 'said' => '' ) + $s->list;
	} catch ( ZSV_Billing_Trouble $e ) {
		return array( 'ids' => null, 'said' => $e->getMessage() ) + $s->list;
	}
}
/** What a customer lookup gave: first name and source, or the status. */
function who( array $r ): string { return $r[0] ? $r[0]['fname'] . ' from the ' . $r[2] : ( '' === $r[1] ? 'nobody' : $r[1] ); }

$recent = array( 1001, 1002, 1003 );

echo "── the invoice list: the copy first\n";
fresh_start();
$r = listed();
ok( $recent === $r['ids'] && 'billing' === $r['source'] && 1 === count( Own::asked( 'invoices.paid_recent' ) ), 'the copy is off (as it is until somebody switches it on): the billing system, as ever', $r );
fresh_start();
invoice_copy();
$r = listed();
ok( $recent === $r['ids'] && 'copy' === $r['source'] && '' === $r['why'] && Own::$caught_up === $r['as_of'], 'the copy is current: the list is the copy\'s', $r );
ok( array() === B::$asked, 'and the billing system is not asked at all' );
ok( array( array( 'days' => 90 ) ) === Own::asked( 'invoices.paid_recent' ), 'the copy is asked for the batch\'s own window, and not for an old one', Own::$asked );
fresh_start();
invoice_copy();
$GLOBALS['zdz_test_options']['zsv_copies_first'] = '0';
$r = listed();
ok( 'billing' === $r['source'] && array() === Own::$asked, 'switched off: the copies are not asked', $r );
foreach ( array( 'paused', 'loading', 'dirty', 'not caught up', 'error', 'too many' ) as $why ) {
	fresh_start();
	invoice_copy( $why );
	ok( 'billing' === listed()['source'], "the copy says \"$why\": the billing system" );
}
fresh_start();
invoice_copy();
Own::$gone = array( 'invoices.paid_recent', 'clients.contacts' );
ZDZ_Capabilities::flush();
ok( 'billing' === listed()['source'], 'no app publishes the copy: the billing system' );
fresh_start();
invoice_copy();
Own::$throws = true;
ok( 'billing' === listed()['source'], 'the copy fails: the billing system, never an empty list' );
fresh_start();
invoice_copy();
$GLOBALS['zdz_test_user_roles'][52] = array( 'zdz_tech' );
$r = listed();
ok( 'billing' === $r['source'] && array() === Own::$asked, 'the registry refuses this person (its refusal says "success" too): the billing system', $r );
$GLOBALS['zdz_test_current_user'] = 0;
ok( 'billing' === listed()['source'], 'nobody signed in: the same' );

echo "── the invoice list: an older copy stands in\n";
fresh_start( array( B::page( 502 ) ) );
invoice_copy( 'stale', 20 );
$r = listed();
ok( $recent === $r['ids'] && 'copy_stale' === $r['source'] && 'down' === $r['why'] && Own::$caught_up === $r['as_of'], 'the billing system is asked first, does not answer, and the copy as of its last catch-up stands in', $r );
ok( 3 === count( B::$asked ) && array( array( 'days' => 90 ), array( 'days' => 90, 'stale_ok' => true ) ) === Own::asked( 'invoices.paid_recent' ), 'an old copy is asked for only after that', Own::$asked );
ok( B::mark_left() > 890, 'the next requests are told for a quarter of an hour', B::mark_left() );
B::$asked = array();
$r = listed();
ok( 'copy_stale' === $r['source'] && 'down' === $r['why'] && array() === B::$asked, 'the next batch reads the copy at once', $r );
$left = B::mark_left();
ok( $left <= 900 && $left > 0, 'and does not renew the mark, so the billing system coming back is noticed' );
fresh_start();
invoice_copy( 'stale', 20 );
$r = listed();
ok( 'billing' === $r['source'] && '' === $r['why'], 'a stale copy while the billing system answers: the billing system', $r );

foreach ( array( 'refused' => array( B::code( 401 ) ), 'error' => array( B::code( 422 ) ) ) as $why => $plan ) {
	fresh_start( $plan );
	invoice_copy( 'stale', 20 );
	$r = listed();
	ok( 'copy_stale' === $r['source'] && $why === $r['why'] && ! B::is_marked(), "the billing system answers, but not with a list ($why): the copy, and it is not marked as down", $r );
}
fresh_start();
invoice_copy( 'stale', 20 );
$r = listed( sources( false, '' )[0] );
ok( 'copy_stale' === $r['source'] && 'not_connected' === $r['why'] && ! B::is_marked(), 'no billing connection at all: the copy', $r );
fresh_start();
invoice_copy( 'stale', 20 );
list( $s ) = sources();
B::$now += 45;
$r = listed( $s );
ok( 'copy_stale' === $r['source'] && 'slow' === $r['why'] && ! B::is_marked(), 'no time left to ask: the copy, and the billing system is not blamed', $r );

fresh_start( array( B::page( 502 ) ) );
invoice_copy( 'stale', 15 * 24 );
$r = listed();
ok( null === $r['ids'] && 0 === strpos( $r['said'], 'The billing system is having trouble' ) && false !== strpos( $r['said'], 'was last brought up to date' ) && false !== strpos( $r['said'], 'too long ago to use' ), 'a copy older than 14 days is refused, and the sentence says so', $r['said'] );
$GLOBALS['zdz_test_options']['zsv_copy_max_age_days'] = 20;
ok( 'copy_stale' === listed()['source'], 'a business may set another limit' );
$GLOBALS['zdz_test_options']['zsv_copy_max_age_days'] = 400;
invoice_copy( 'stale', 31 * 24 );
ok( null === listed()['ids'], 'but never above 30 days' );
fresh_start( array( B::page( 502 ) ) );
invoice_copy( 'stale' );
Own::$caught_up = null;
$r = listed();
ok( null === $r['ids'] && false !== strpos( $r['said'], 'does not say how old it is' ), 'a copy that does not say how old it is: refused', $r['said'] );
fresh_start( array( B::page( 502 ) ) );
invoice_copy( 'paused' );
$r = listed();
ok( null === $r['ids'] && false !== strpos( $r['said'], 'is paused in Commission' ), 'a paused copy is not used even now, and the sentence says so', $r['said'] );
fresh_start( array( B::page( 502 ) ) );
$r = listed();
ok( null === $r['ids'] && false === strpos( $r['said'], 'copy' ), 'no copy to speak of: only the billing system\'s sentence', $r['said'] );

echo "── a list request that is not the copy's\n";
fresh_start();
invoice_copy();
$r = listed( null, 90, true );
ok( 'billing' === $r['source'] && array() === Own::asked( 'invoices.paid_recent' ), 'the site changed the list request: only the billing system can answer it as asked', $r );
fresh_start( array( B::page( 502 ) ) );
invoice_copy();
$r = listed( null, 90, true );
ok( 'copy_stale' === $r['source'] && 'down' === $r['why'] && $recent === $r['ids'], 'and when it does not answer, the copy stands in', $r );
fresh_start();
invoice_copy();
$r = listed( null, 200 );
ok( 'copy' === $r['source'] && 0 === $r['days'] && array( 1001, 1002, 1003, 1004 ) === $r['ids'], 'a longer window the copy can answer', $r );
fresh_start();
invoice_copy();
Own::$longest = 150;
$r = listed( null, 200 );
ok( 'billing' === $r['source'] && array( 1001, 1002, 1003, 1004 ) === $r['ids'], 'one it cannot: the billing system', $r );
fresh_start( array( B::page( 502 ) ) );
invoice_copy();
Own::$longest = 150;
$r = listed( null, 200 );
ok( 'copy_stale' === $r['source'] && 120 === $r['days'], 'and when that does not answer, the days the copy does go back, said', $r );

echo "── one customer\n";
fresh_start();
customer_copy( 5 );
list( $s, $b, $c ) = sources();
ok( 'Sam from the copy' === who( $s->customer( 5001 ) ) && array() === B::$asked && 'copy' === $s->contacts(), 'the copy made a whole pass today: from the copy, the billing system not asked' );
$s->prefetch( array( 5001, 5002, 5003, 0, -4, 5002 ) );
$s->customer( 5002 );
$s->customer( 5003 );
ok( array( array( 5001 ), array( 5002, 5003 ) ) === array_column( Own::asked( 'clients.contacts' ), 'ids' ), 'customers are asked for together, each once', Own::$asked );
ok( 'Riley from the billing' === who( $s->customer( 5004 ) ), 'one the copy does not hold: from the billing system' );
B::$clients[5005]['email'] = '';
Own::$clients[5005]        = Own::client( 5005, array( 'email' => '' ) );
$r = $s->customer( 5005 );
ok( 'billing' === $r[2] && '' === $r[0]['email'], 'one the copy has no e-mail for: the billing system says whether there is one' );
ok( 'not_found' === who( $s->customer( 5999 ) ), 'neither has them: the billing system\'s own word' );
ok( 'nobody' === who( $s->customer( 0 ) ), 'an invoice with no customer on it' );
foreach ( array( 1 => 'deleted', 9 => 'no longer listed' ) as $vis => $what ) {
	fresh_start();
	customer_copy( 5 );
	Own::$clients[5001]['vis_state'] = $vis;
	ok( 'Riley from the billing' === who( sources()[0]->customer( 5001 ) ), "one the copy calls $what: the billing system is asked" );
}
fresh_start();
customer_copy( 5 );
Own::$clients[5001]['vis_state'] = 2;
ok( 'Sam from the copy' === who( sources()[0]->customer( 5001 ) ), 'an archived customer is a customer' );

fresh_start();
customer_copy( 40 );
ok( 'Riley from the billing' === who( sources()[0]->customer( 5001 ) ), 'the copy missed a day: the billing system first' );
fresh_start( array( B::page( 502 ) ) );
customer_copy( 40 );
list( $s ) = sources();
ok( 'Sam from the copy' === who( $s->customer( 5001 ) ) && 2 === count( B::$asked ), 'and the copy when that does not answer (one quick second try)', count( B::$asked ) );
$n = count( B::$asked );
ok( 'Sam from the copy' === who( $s->customer( 5002 ) ) && 'failed' === who( $s->customer( 5004 ) ) && $n === count( B::$asked ), 'nobody else is asked about in this request: from the copy, or failed' );
fresh_start( array( B::no_customer() ) );
customer_copy( 40 );
ok( 'not_found' === who( sources()[0]->customer( 5001 ) ), 'the billing system says there is no such customer: that wins over an older copy' );
fresh_start();
customer_copy( 40 );
B::marked( 100 );
ok( 'Sam from the copy' === who( sources()[0]->customer( 5001 ) ) && array() === B::$asked, 'known to be down: the copy, whatever its age inside the limit' );
fresh_start( array( B::code( 403 ) ) );
customer_copy( 5 );
list( $s ) = sources();
ok( 'failed' === who( $s->customer( 5004 ) ) && 'failed' === who( $s->customer( 5005 ) ) && 1 === count( B::$asked ) && 'refused' === $s->lookup_why(), 'the billing system refuses: asked once, not customer by customer' );
fresh_start();
customer_copy( 40 );
list( $s ) = sources( false, '' );
ok( 'Sam from the copy' === who( $s->customer( 5001 ) ) && 'failed' === who( $s->customer( 5004 ) ) && 'not_connected' === $s->lookup_why() && array() === B::$asked, 'not connected: the copy answers for those it holds' );

fresh_start();
customer_copy( 15 * 24 );
list( $s, $b, $c ) = sources();
ok( 'Riley from the billing' === who( $s->customer( 5001 ) ) && 'billing' === $s->contacts() && 'too old' === $c->contacts, 'a copy whose last whole pass is over 14 days old is not used for anybody' );
ok( 1 === substr_count( zsv220_log(), 'customer copy is too old' ), 'and the log says so' );
sources()[0]->customer( 5001 );
ok( 1 === substr_count( zsv220_log(), 'customer copy is too old' ), 'once an hour, not once a request' );
fresh_start();
customer_copy( 5 );
Own::$swept = null;
ok( 'Riley from the billing' === who( sources()[0]->customer( 5001 ) ), 'one that never finished a whole pass: the same' );
fresh_start();
customer_copy( 5 );
$GLOBALS['zdz_test_options']['zsv_copies_first'] = '0';
ok( 'Riley from the billing' === who( sources()[0]->customer( 5001 ) ) && array() === Own::$asked, 'switched off: the billing system, and the copy is not asked' );

fresh_start();
customer_copy( 5, range( 6001, 6700 ) );
$c = new ZSV_Copies();
$c->fetch( range( 6001, 6700 ) );
ok( array( 500, 200 ) === array_map( 'count', array_column( Own::asked( 'clients.contacts' ), 'ids' ) ) && $c->has_email( 6700 ), 'at most 500 customers in one question' );
Own::$contacts = 'error';
$c->fetch( array( 6900 ) );
ok( $c->answering() && $c->has_email( 6001 ) && ! $c->has_email( 6900 ), 'a later question that fails: what was answered is kept' );
$n = count( Own::$asked );
$c->fetch( array( 6901 ) );
ok( $n === count( Own::$asked ), 'and the copy is not asked again in this request' );

echo "── what counts as an address and a phone\n";
foreach ( array( 'sam@example.com' => true, 's.e+1@mail.example.co' => true, 'sam@example.xn--p1ai' => true, '' => false, 'sam@example' => false, 'sam@example.com, riley@example.com' => false, 'sam@example.com4321' => false, '[gate code sealed]@example.com' => false, 'Sam <sam@example.com>' => false, '"sam x"@example.com' => false, 'sam(home)@example.com' => false, "sam@example.com\n" => false ) as $e => $good ) {
	ok( $good === ZSV_Copies::plain_email( (string) $e ), json_encode( $e ) . ( $good ? ' is one plain address' : ' is not' ) );
}
fresh_start();
customer_copy( 5 );
Own::$clients[5001] = Own::client( 5001, array( 'mob_phone' => '[door code sealed]', 'bus_phone' => 'ask', 'p_street2' => 'Unit 4', 'street2_phone' => '555-0142' ) );
$r = sources()[0]->customer( 5001 )[0];
ok( '' === $r['mob_phone'] && '' === $r['bus_phone'] && '555-0142' === $r['street2_phone'] && 'Unit 4' === $r['p_street2'], 'a phone box that holds no phone is empty; the phone on the second address line is kept apart', $r );

echo "── a batch whose list came from an older copy\n";
fresh_start( array( static function ( $u ) { return B::page( 502 ); } ) );
customer_copy( 40 );
list( $s ) = sources( true );
ok( 'Sam from the copy' === who( $s->customer( 5001 ) ) && array() === B::$asked, 'the copy\'s customers come from it without asking first' );
ok( 'failed' === who( $s->customer( 5004 ) ) && 2 === count( B::$asked ), 'one lookup sees whether the billing system is back' );
ok( 'failed' === who( $s->customer( 5005 ) ) && 2 === count( B::$asked ), 'and only one' );
fresh_start();
customer_copy( 40 );
list( $s ) = sources( true );
ok( 'Riley from the billing' === who( $s->customer( 5004 ) ) && 'Riley from the billing' === who( $s->customer( 5005 ) ) && $s->billing_answered(), 'it is back: the rest of the request asks it as usual' );

echo "── does the batch stop?\n";
$all_bad = array( static function ( $u ) { return B::page( 502 ); } );
fresh_start( $all_bad );
list( $s ) = sources();
$s->customer( 5001 );
ok( '' === $s->stop_sentence(), 'one failure is not an outage' );
$s->customer( 5002 );
ok( false !== strpos( $s->stop_sentence(), 'is not answering customer lookups right now' ) && false !== strpos( $s->stop_sentence(), 'Try again in a few minutes' ), 'two in a row: it stops, and says so', $s->stop_sentence() );
fresh_start( $all_bad );
customer_copy( 5, array( 5001 ) );
list( $s ) = sources();
$s->customer( 5004 );
$s->customer( 5005 );
ok( '' === $s->stop_sentence(), 'not while the customer copy answers' );
fresh_start( array( B::code( 401 ) ) );
list( $s ) = sources();
$s->customer( 5001 );
ok( false !== strpos( $s->stop_sentence(), 'refused the customer lookups' ) && false !== strpos( $s->stop_sentence(), 'Credentials' ), 'refused: it stops at the first, and says what can be done', $s->stop_sentence() );
fresh_start();
list( $s ) = sources( false, '' );
$s->customer( 5001 );
ok( false !== strpos( $s->stop_sentence(), 'is not connected' ) && false !== strpos( $s->stop_sentence(), 'customers cannot be looked up' ), 'not connected, and no copy', $s->stop_sentence() );
foreach ( array( 'is not answering customer lookups' => array( $all_bad, 'test-token' ), 'refused the customer lookups' => array( array( B::code( 401 ) ), 'test-token' ), 'is not connected' => array( array(), '' ) ) as $words => $case ) {
	fresh_start( $case[0] );
	Own::$contacts = 'tier';
	list( $s ) = sources( false, $case[1] );
	$s->customer( 5001 );
	$s->customer( 5002 );
	$say = $s->stop_sentence();
	ok( 0 === strpos( $say, 'Your account cannot read the site\'s own customer copy' ) && false !== strpos( $say, $words ) && false !== strpos( $say, 'in the office can run it' ), "the copy refuses this account, and the billing system $words: somebody else can run it", $say );
}
ok( false === strpos( zsv220_log(), 'example.com' ) && false === strpos( zsv220_log(), 'Sam' ), 'no name or address is ever logged' );

zsv220_done();
