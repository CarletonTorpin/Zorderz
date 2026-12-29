<?php
/**
 * Surveys: how a batch reads the billing system (ZSV_Billing) while it hiccups, hangs, refuses or is down, through the
 * platform's own billing client and service breaker.
 *
 *   - a hiccup is asked again (2 s, then 5 s), a refusal is not; what a person reads is a plain sentence, never the page
 *     that came back;
 *   - one clock per request: no try is given longer than what is left, and none starts too late to finish;
 *   - running out of time is not a hiccup, and the billing system is not blamed for it;
 *   - two hiccups in a row and nobody is asked any more, here or (for three minutes) in the next requests, except one
 *     lookup that sees whether it is back; any answer ends that;
 *   - "there is no such customer" only when the billing system itself said so;
 *   - the quick lookup, for a request in which the site's own copy can stand in.
 *
 * Standalone (its own PHP process): it scripts the site's outgoing requests. Run: php tests/unit/test-surveys-billing-reads.php
 */

require __DIR__ . '/support/surveys-billing-world.php';
zsv220_load( array( 'billing' ) );
ZSV_Billing::$clock   = array( 'ZSV220_Billing', 'now' );
ZSV_Billing::$sleeper = array( 'ZSV220_Billing', 'sleep' );

use ZSV220_Billing as B;

function reader( string $token = 'test-token' ): ZSV_Billing { return new ZSV_Billing( zsv220_client( $token ) ); }
/** The list, or the sentence it failed with. */
function listed( ?ZSV_Billing $r = null, array $params = array( 'per_page' => 100, 'include[]' => 'lines' ) ): array {
	$r = $r ?? reader();
	try {
		return array( 'ids' => array_column( $r->invoices( $params ), 'invoiceid' ), 'said' => '', 'why' => $r->failure );
	} catch ( ZSV_Billing_Trouble $e ) {
		return array( 'ids' => null, 'said' => $e->getMessage(), 'why' => $r->failure );
	}
}
/** Customers answered by $f( url, args ), the list by what is there. */
function customers( callable $f ): Closure {
	return static function ( $u, $a ) use ( $f ) { return B::is_customer( $u ) ? $f( $u, $a ) : 'world'; };
}

B::$invoices = array( B::invoice( 1001, 5, 400 ), B::invoice( 1002, 20, 250 ), B::invoice( 1003, 30, 300 ), B::invoice( 1004, 40, 100 ), B::invoice( 1005, 50, 90 ) );
foreach ( range( 5001, 5020 ) as $id ) {
	B::$clients[ $id ] = B::client( $id );
}
$all = array( 1001, 1002, 1003, 1004, 1005 );

echo "── the list\n";
B::reset();
$r = listed();
ok( $all === $r['ids'], 'the list, newest first', $r );
ok( false !== strpos( B::$asked[0][0], '/accounting/account/ACCT/invoices/invoices?' ) && 30.0 === B::$asked[0][1], 'one request, half a minute at most', B::$asked );

B::reset();
listed( null, array( 'search[v3_status]' => 'paid', 'search' => array( 'date_min' => '2020-01-01' ), 'per_page' => 100 ) );
parse_str( (string) parse_url( B::$asked[0][0], PHP_URL_QUERY ), $q );
ok( 'paid' === ( $q['search']['v3_status'] ?? '' ) && '2020-01-01' === ( $q['search']['date_min'] ?? '' ) && '100' === ( $q['per_page'] ?? '' ) && '1' === ( $q['page'] ?? '' ), 'the list request\'s own parameters are sent, whatever their shape', $q );

B::reset( array( static function ( $u ) { return B::world( $u, 2 ); } ) );
$r = listed();
ok( $all === $r['ids'] && 3 === count( B::$asked ), 'every page is read, not only the first', $r );

B::reset();
B::$invoices[] = B::invoice( 1006, 3, 50, 0, 0, array( 'vis_state' => 1 ) );
ok( $all === listed()['ids'], 'a deleted invoice is left out' );
array_pop( B::$invoices );

B::reset( array( B::page( 502 ), 'world' ) );
$r = listed();
ok( $all === $r['ids'] && 2 === count( B::$asked ) && array( 2 ) === B::$slept, 'one 502, then an answer: asked twice, 2 s apart', array( $r, B::$slept ) );

B::reset( array( B::page( 502 ) ) );
$r = listed();
ok( 3 === count( B::$asked ) && array( 2, 5 ) === B::$slept && 'hiccup' === $r['why'], '502 every time: asked three times (2 s, then 5 s), then it stops', B::$slept );
ok( false !== strpos( $r['said'], 'having trouble right now (it answered 502, even after asking again)' ) && false !== strpos( $r['said'], 'Nothing was changed' ) && false !== strpos( $r['said'], 'Try again' ), 'it says so plainly', $r['said'] );
ok( false === strpos( $r['said'], '<' ) && false === stripos( $r['said'], 'Server Error' ) && false === stripos( zsv220_log(), 'bgcolor' ), 'the page that came back is neither shown nor logged', $r['said'] );
ok( false !== strpos( zsv220_log(), 'could not be read (hiccup, status 502, 3 tries)' ), 'the log keeps the status' );

B::reset( array( B::gone(), 'world' ) );
ok( $all === listed()['ids'] && 2 === count( B::$asked ), 'no answer at all, then an answer: asked again' );
B::reset( array( B::gone() ) );
$r = listed();
ok( 3 === count( B::$asked ) && 0 === strpos( $r['said'], 'The billing system did not answer, even after asking again, so no invoices' ), 'no answer, three times', $r['said'] );

B::reset( array( B::code( 401, (string) json_encode( array( 'response' => array( 'errors' => array( array( 'message' => "The <b>sign-in</b>\n has ended." ) ) ) ) ) ) ) );
$r = listed();
ok( 1 === count( B::$asked ) && array() === B::$slept && 'refused' === $r['why'], 'a refusal is not asked again', $r );
ok( false !== strpos( $r['said'], 'refused the request (401)' ) && false !== strpos( $r['said'], 'Credentials' ) && false !== strpos( $r['said'], 'It said: The sign-in has ended.' ), 'it says where the connection is renewed, with the billing system\'s own words as plain text', $r['said'] );
ok( ! B::is_marked(), 'and the billing system is not marked as down for it' );
B::reset( array( B::code( 401 ), 'world' ) );
B::$renewed = array( 'access_token' => 'a-new-one', 'refresh_token' => 'and-its-next' );
$r = listed();
ok( $all === $r['ids'] && 2 === count( B::$asked ) && array( 'Bearer test-token', 'Bearer a-new-one' ) === B::$signed, 'a sign-in that ran out and can be renewed: asked once more with the new one', B::$signed );
B::$renewed = null;
B::reset( array( B::code( 422 ) ) );
$r = listed();
ok( 'other' === $r['why'] && false !== strpos( $r['said'], 'answered 422' ) && 1 === count( B::$asked ), 'any other answer: its number, once', $r );

B::reset( array( B::code( 429, '{}', array( 'retry-after' => '8' ) ), 'world' ) );
ok( $all === listed()['ids'] && array( 8 ) === B::$slept, 'a 429 that asks for 8 s is given 8 s', B::$slept );
B::reset( array( B::code( 429, '{}', array( 'retry-after' => '300' ) ), 'world' ) );
listed();
ok( array( 10 ) === B::$slept, 'one that asks for five minutes is given 10 s', B::$slept );

B::reset( array( static function ( $u ) { return B::world( $u, 2 ); }, B::code( 503 ), static function ( $u ) { return B::world( $u, 2 ); } ) );
$r = listed();
ok( $all === $r['ids'] && array( 1, 2, 2, 3 ) === array_map( static function ( $a ) { return B::page_of( $a[0] ); }, B::$asked ), 'a 503 on page 2: page 2 is asked again and the read goes on to the end', $r );

B::reset( array( B::page( 200 ) ) );
$r = listed();
ok( null === $r['ids'] && 'hiccup' === $r['why'] && false !== strpos( $r['said'], 'a page that is not its invoice list, even after asking again' ) && false === strpos( $r['said'], '<' ), 'a 200 page that is not the billing system\'s: an error, never "no invoices"', $r );
B::reset( array( B::code( 200, (string) json_encode( array( 'response' => array( 'errors' => array( array( 'message' => 'Something failed.' ) ) ) ) ) ) ) );
$r = listed();
ok( null === $r['ids'] && false !== strpos( $r['said'], 'not its invoice list' ), 'a 200 with an error and no list in it: the same', $r );
B::reset( array( static function ( $u ) { return B::world( $u, 2 ); }, B::page( 200 ) ) );
ok( null === listed()['ids'], 'the same on page 2: an error, never a list cut short' );

B::reset();
$r = listed( reader( '' ) );
ok( 'not_connected' === $r['why'] && false !== strpos( $r['said'], 'is not connected' ) && false !== strpos( $r['said'], 'Credentials' ) && array() === B::$asked, 'not connected: said, and nothing is asked', $r );
ok( ! ( new ZSV_Billing( null ) )->connected() && ! reader( '' )->connected() && reader()->connected(), 'and connected() says which it is' );

echo "── one clock per request\n";
B::reset( array( B::slow( 25, B::code( 502 ) ) ) );
$t0 = B::$now;
$r  = listed();
ok( 2 === count( B::$asked ) && B::$now - $t0 <= 50.01 && abs( 23.0 - B::$asked[1][1] ) < 0.01, 'a 502 that takes 25 s: the second try gets the 23 s left, and the read ends by 50 s', array( B::$asked, B::$now - $t0 ) );
ok( false !== strpos( $r['said'], 'it answered 502' ) && false === strpos( $r['said'], 'did not answer' ), 'and it reports what was answered, not the retry that ran out', $r['said'] );

B::reset( array( static function ( $u, $a ) { return B::hang( $a ); } ) );
$t0 = B::$now;
$r  = listed();
ok( 1 === count( B::$asked ) && abs( 30.0 - ( B::$now - $t0 ) ) < 0.01 && 0 === strpos( $r['said'], 'The billing system did not answer, so no invoices' ), 'a list that hangs: one try, no retry, and "asking again" is not claimed', $r['said'] );

B::reset();
$one = reader();
B::$now += 45;
$r = listed( $one );
ok( array() === B::$asked && 'time' === $r['why'] && false !== strpos( $r['said'], 'too slowly' ) && $one->ran_out_of_time(), 'under 8 s left: a page is not started, and it says "too slowly"', $r );

B::reset( array( B::slow( 18, static function ( $u ) { return B::world( $u, 1 ); } ) ) );
$one = reader();
$r   = listed( $one );
ok( 3 === count( B::$asked ) && 'time' === $r['why'] && $one->ran_out_of_time() && ! $one->is_down() && ! B::is_marked(), 'pages that take 18 s: the third is cut to the time left and runs out: too slow, not down', array( $r, B::$asked ) );

echo "── one customer\n";
B::reset();
$one = reader();
$c   = $one->customer( 5001 );
ok( 'customer5001@example.com' === ( $c['email'] ?? '' ) && '' === $one->status && 15.0 === B::$asked[0][1], 'found', $c );
$one->customer( 5001 );
ok( 1 === count( B::$asked ), 'a customer is asked about once per request' );
ok( null === $one->customer( 9999 ) && 'not_found' === $one->status, 'the billing system says there is no such customer: not found', $one->status );
B::reset( array( B::ok( array() ) ) );
$one = reader();
ok( null === $one->customer( 5002 ) && 'not_found' === $one->status, 'it answers with no customer in it: the same', $one->status );
foreach ( array(
	'a 502 page, three times'                    => array( B::page( 502 ), 3 ),
	'a 200 page that is not its own'             => array( B::page( 200 ), 3 ),
	'a 404 page that is not its own'             => array( B::code( 404, '<html>Not Found</html>' ), 3 ),
	'a 404 whose JSON is not its answer'         => array( B::code( 404, '{}' ), 3 ),
	'a 200 carrying its errors'                  => array( B::code( 200, (string) json_encode( array( 'response' => array( 'errors' => array( array( 'message' => 'x' ) ) ) ) ) ), 1 ),
	'a refusal'                                  => array( B::code( 401 ), 1 ),
	'any other answer'                           => array( B::code( 422 ), 1 ),
) as $what => $case ) {
	B::reset( array( $case[0] ) );
	$one = reader();
	ok( null === $one->customer( 5003 ) && 'failed' === $one->status && $case[1] === count( B::$asked ), "$what: could not be asked, never \"no such customer\"", array( $one->status, count( B::$asked ) ) );
}
B::reset( array( B::page( 502 ), 'world' ) );
$one = reader();
ok( is_array( $one->customer( 5003 ) ) && '' === $one->status && 2 === count( B::$asked ), 'a 502, then the customer: found on the second ask' );
B::reset( array( B::code( 403 ) ) );
$one = reader();
$one->customer( 5003 );
ok( 1 === $one->refused && ! $one->is_down() && ! B::is_marked(), 'a refusal is counted as one, and is not an outage' );
B::reset();
$one = reader( '' );
ok( null === $one->customer( 5003 ) && 'failed' === $one->status && 1 === $one->refused && array() === B::$asked, 'not connected: could not be asked, and nothing is sent' );

echo "── nobody answers\n";
$bad = customers( static function () { return B::page( 502 ); } );
B::reset( array( $bad ) );
B::$takes = 0.3;
$one = reader();
$t0  = B::$now;
foreach ( range( 5001, 5010 ) as $id ) {
	$one->customer( $id );
}
ok( 6 === B::customers_asked() && B::$now - $t0 < 50, 'ten customers while every lookup fails: two are asked about (three tries each), then no more', B::customers_asked() );
ok( $one->is_down() && B::is_marked() && B::mark_left() <= 180 && B::mark_left() > 170, 'and the next requests are told, for three minutes', B::mark_left() );
$n   = B::customers_asked();
$two = reader();
$two->customer( 5011 );
$two->customer( 5012 );
ok( 1 === B::customers_asked() - $n && 'failed' === $two->status, 'the next request makes one test lookup, without retries, and asks about nobody else' );
B::$plan = array();
$n     = B::customers_asked();
$three = reader();
ok( is_array( $three->customer( 5013 ) ) && 1 === B::customers_asked() - $n && ! B::is_marked() && ! $three->is_down(), 'back again: the test lookup is answered and the mark is gone' );
ok( is_array( $three->customer( 5014 ) ), 'and customers are asked about as usual' );

B::reset( array( B::page( 502 ) ) );
B::marked( 120 );
$r = listed();
ok( 1 === count( B::$asked ) && array() === B::$slept && false === strpos( $r['said'], 'asking again' ), 'while marked, a list is asked for once, and "asking again" is not claimed', $r['said'] );
B::reset();
B::marked( 120 );
$one = reader();
ok( $all === listed( $one )['ids'] && ! B::is_marked() && ! $one->is_down(), 'a list that is answered ends the mark' );
B::reset( array( B::code( 404, '<html>Not Found</html>' ) ) );
B::marked( 120 );
reader()->customer( 5003 );
ok( B::is_marked(), 'a page something else sent does not' );
B::reset();
B::marked( -5 );
ok( ! reader()->is_down(), 'a mark that has run out counts for nothing' );

B::reset( array( customers( static function () { return B::code( 503 ); } ) ) );
$one = reader();
$one->customer( 5001 );
$one->customer( 5001 );
ok( 3 === B::customers_asked() && ! $one->is_down() && ! B::is_marked(), 'one customer with two invoices, asked about once: one failure is not an outage' );

B::reset( array( customers( static function ( $u, $a ) { return B::hang( $a ); } ) ) );
$one = reader();
$t0  = B::$now;
$one->customer( 5001 );
$one->customer( 5002 );
ok( 2 === B::customers_asked() && B::$now - $t0 <= 30.01 && $one->is_down(), 'two lookups that hang: one try each, 30 s in all, and it stops asking', B::$now - $t0 );

B::reset();
$one = reader();
$one->mark_down();
ok( $one->is_down() && B::mark_left() > 890 && B::mark_left() <= 900 && null === $one->customer( 5001 ) && array() === B::$asked, 'a whole list that failed: down for a quarter of an hour, and no lookup is tried here', B::mark_left() );
$left = B::mark_left();
Zdz_Service_Breaker::pause( ZSV_Billing::SERVICE, 60 );
ok( B::mark_left() >= $left - 1, 'a shorter pause never cuts a longer one short' );

echo "── out of time is not down\n";
$mixed = customers( static function ( $u, $a ) {
	if ( 5001 === B::customer( $u ) ) {
		return B::code( 502 );
	}
	return ( B::slow( 12, 'world' ) )( $u, $a );
} );
B::reset( array( $mixed ) );
$one = reader();
$one->customer( 5001 );          // one hiccup (7 s of waits)
B::$now += 38;                   // 5 s are left: under half a lookup's 15 s
$one->customer( 5002 );
ok( 'failed' === $one->status && $one->ran_out_of_time() && ! $one->is_down() && ! B::is_marked(), 'a lookup cut short by the request\'s own limit is not a second hiccup' );
B::reset( array( $mixed ) );
$one = reader();
$one->customer( 5001 );
B::$now += 34;                   // 9 s are left: over half
$one->customer( 5002 );
ok( $one->is_down() && ! $one->ran_out_of_time(), 'one given half its time or more, and silent throughout, is' );
B::reset();
$one = reader();
B::$now += 47.5;
$one->customer( 5001 );
ok( array() === B::$asked && 'failed' === $one->status && 0 === $one->tries && ! $one->is_down(), 'under 3 s left: no lookup is started' );
B::reset( array( B::slow( 14, B::code( 502 ) ) ) );
$one = reader();
$t0  = B::$now;
$one->customer( 5001 );
ok( 3 === count( B::$asked ) && B::$now - $t0 <= 50.01, 'tries that take 14 s each: three of them, the last cut to the time left' );

echo "── a quick lookup\n";
B::reset( array( B::page( 502 ), 'world' ) );
$one = reader();
ok( is_array( $one->customer( 5001, true ) ) && array( 2 ) === B::$slept && 5.0 === B::$asked[1][1], 'a passing hiccup: a second try after 2 s, 5 s at most', B::$asked );
B::reset( array( B::page( 502 ) ) );
$one = reader();
$one->customer( 5001, true );
ok( 2 === count( B::$asked ), 'and no third' );
B::reset( array( B::slow( 4, B::code( 502 ) ) ) );
$one = reader();
$one->customer( 5001, true );
ok( 1 === count( B::$asked ), 'a slow failure is paid once', B::$asked );
B::reset( array( B::code( 429, '{}', array( 'retry-after' => '9' ) ), 'world' ) );
$one = reader();
$one->customer( 5001, true );
ok( array( 2 ) === B::$slept, 'it keeps its 2 s, whatever a 429 asks for', B::$slept );
B::reset( array( B::page( 502 ) ) );
$one->customer( 5002 );
ok( array( 2, 5 ) === B::$slept, 'and the next ordinary lookup is an ordinary one', B::$slept );

echo "── a billing client that gives no status (an older theme)\n";
$older = new class() {
	public $list = null;
	public $body = null;
	public $paths = array();
	public function is_configured() { return true; }
	public function account() { return 'ACCT'; }
	public function get_invoices( array $p = array() ) { return $this->list; }
	public function api_request( $m, $path ) { $this->paths[] = $m . ' ' . $path; return $this->body; }
};
B::reset();
$older->list = array( 'response' => array( 'result' => array( 'invoices' => array( B::$invoices[0] ), 'pages' => 1 ) ) );
$older->body = array( 'response' => array( 'result' => array( 'client' => B::client( 5001 ) ) ) );
$one = new ZSV_Billing( $older );
ok( array( 1001 ) === listed( $one )['ids'] && is_array( $one->customer( 5001 ) ) && array( 'GET /accounting/account/ACCT/users/clients/5001' ) === $older->paths, 'its list and its customers are read', $older->paths );
$older->body = array( 'response' => array( 'errors' => array( array( 'message' => 'x' ) ) ) );
ok( null === $one->customer( 5002 ) && 'failed' === $one->status, 'an error it reports is "could not be asked"' );
$older->list = null;
ok( 'hiccup' === listed( new ZSV_Billing( $older ) )['why'], 'nothing back: no answer' );
$older->list = array( 'invoices' => array( B::$invoices[1] ) );
ok( array( 1002 ) === listed( new ZSV_Billing( $older ) )['ids'], 'a list given bare is read too' );

zsv220_done();
