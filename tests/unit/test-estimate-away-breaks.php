<?php
/**
 * Estimates while the billing system does not answer, where it is easiest to go wrong: the newest copy of an estimate is the
 * one that is shown, changed, and sent; two requests never bring one estimate over twice; a save whose request ended is
 * finished whole; more estimates stand on the desk than one round looks at; an answer that lacks what was asked for is none.
 *
 *   1. the newest copy: changed in words, changed there and opened here, changed while this was off
 *   2. what is sent is what was looked at
 *   3. one at a time
 *   4. a request that ended: between two notes, before the lead, before the photos
 *   5. no billing system, and more than a round's worth of estimates
 *   6. an estimate the desk never takes: somebody hears of it
 *   7. an answer without the customer that was asked for
 *   8. a customer's link to an earlier version
 *   9. changed, or taken off the lists, after a run that ended in the middle of it
 *  10. turned off this very moment, the desk too; a site whose tables are a step behind
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-away-breaks.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/estimate-away-bed.php';
$desk              = $site->store();
$mails             = array();
ZEST_Desk::$mailer = static function ( $to, $subject, $html, $headers ) use ( &$mails ) { $mails[] = array( $to, $subject, $html ); return true; };
$GLOBALS['zdz_test_options']['zest_crm_lead'] = array( 'estimates' => 1, 'desk' => 1 );
ZEST_Desk_Catchup::set( true );
ZEST_Away::set( true );
$qty  = static function ( int $line, string $to ): array { return array( array( 'type' => 'qty', 'line' => $line, 'to' => $to ) ); };
$read = static function ( array $r ): array { $GLOBALS['zdz_test_current_user'] = ALEX; return (array) ZEST_Billing_Doc::read( 'estimate', (string) row( $r )['billing_doc_id'] ); };
$says = static function ( array $r ) use ( $read ): array { $d = $read( $r ); return array( $d['_away'] ?? '', $d['amount']['amount'] ?? '' ); };
/** Somebody changes an estimate in the billing system itself. */
$there_to = static function ( array $r, string $qty ): void {
	$e                                 = ZDZ_Test_FB::$ests[ (int) $r['id'] ];
	$e['lines'][0]['qty']              = $qty;
	$e['amount']['amount']             = number_format( $qty * 300 + 60, 2, '.', '' );
	ZDZ_Test_FB::$ests[ (int) $r['id'] ] = $e;
};
/** This long ago, in the desk's records. */
$ago = static function ( int $s ) use ( $wpdb ): void { $wpdb->query( "UPDATE wp_zest_away SET changed_at = '" . gmdate( 'Y-m-d H:i:s', time() - $s ) . "', began_at = '" . gmdate( 'Y-m-d H:i:s', time() - $s ) . "'" ); };
$mark = static function ( array $r ) use ( $wpdb ): bool { return null !== $wpdb->get_var( "SELECT option_value FROM wp_options WHERE option_name LIKE '%row\\_" . (int) $r['row_id'] . "'" ) || null !== $wpdb->get_var( "SELECT option_name FROM wp_options WHERE option_name LIKE '%" . (int) $r['row_id'] . "' AND option_value LIKE '%made_in_estimates%'" ); };

/* 1. the newest copy */

$r = make();
$read( $r );   // looked at once: a copy of it is kept
$site->later();
$w = in_words( $r, static function ( $l ) { $l[0]['quantity'] = 5; return $l; } );
is_same( array( true, '1560.00' ), array( $w['ok'], there( $r )['amount']['amount'] ), 'changed in words on a good day: ' . ( $w['error'] ?? '' ) );
away();
$site->later();
is_same( array( 'copy', '1560.00' ), $says( $r ), 'an outage: the price as it was changed, not as it was when somebody last looked' );
list( $ok ) = by_hand( $r, $qty( 1, '4' ) );
is_same( array( true, 166000 ), array( $ok, doc_of( $r )['total_cents'] ), 'a change of another line is a change of that estimate' );
back();
line();
is_same( array( '1660.00', 'done' ), array( there( $r )['amount']['amount'], rec( $r )['state'] ), 'and goes into it by itself' );

$r = make( array( 'reference' => 'OFF-1' ) );
$read( $r );
ZEST_Away::set( false );
list( $ok ) = by_hand( $r, $qty( 0, '6' ) );
is_same( array( true, '1860.00' ), array( $ok, there( $r )['amount']['amount'] ), 'changed while this is off' );
ZEST_Away::set( true );
away();
$site->later();
is_same( array( 'copy', '1860.00' ), $says( $r ), 'turned on again: nothing older is taken for it' );

back();
$r = make( array( 'reference' => 'THERE-1' ) );
$there_to( $r, '7' );
is_same( array( '', '2160.00' ), $says( $r ), 'changed in the billing system, and opened here' );
$there_to( $r, '3' );
ZEST_Last_Word::heard( array( (string) $r['id'] => ZDZ_Test_FB::$ests[ (int) $r['id'] ] ), time() + 2, 0 );   // put back there, and the watch heard it
away();
$site->later();
is_same( array( 'copy', '960.00' ), $says( $r ), 'heard since to cost what our row says: that one' );
back();
$there_to( $r, '9' );
ZEST_Last_Word::heard( array( (string) $r['id'] => ZDZ_Test_FB::$ests[ (int) $r['id'] ] ), time() + 4, 0 );
away();
$site->later();
is_same( array(), $read( $r ), 'heard since to cost something nobody here has the lines of: none is shown for it' );

/* 2. what is sent is what was looked at */

back();
$r = make( array( 'reference' => 'SEND-1' ) );
$there_to( $r, '8' );
$read( $r );
$GLOBALS['zdz_test_current_user'] = ALEX;
is_same( true, ZEST_Approve::approve( row( $r ), ALEX )['ok'], 'approved at the price it has there' );
away();
$site->later();
$n = count( $mails );
$s = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, $n + 1 ), array( $s['ok'], count( $mails ) ), 'sent from the desk: ' . $s['message'] );
$last = array_values( array_filter( $desk->docs, static function ( $d ) { return $d['emailed_count'] > 0; } ) );
is_same( 246000, (int) end( $last )['total_cents'], 'its customer reads the price that was approved, not the one our row still has' );
back();
$puts = count( ZDZ_Test_FB::asked( 'PUT /estimates' ) );
line();
is_same( array( 'done', $puts ), array( rec( $r )['state'], count( ZDZ_Test_FB::asked( 'PUT /estimates' ) ) ), 'nothing was changed, so nothing is written there' );

back();
$r = make( array( 'reference' => 'SENT-1' ) );
$read( $r );   // read, then emailed through the billing system, and an outage begins before anybody opens it again
$GLOBALS['zdz_test_current_user'] = ALEX;
ZEST_Approve::approve( row( $r ), ALEX );
is_same( true, ZEST_Approve::send( row( $r ), ALEX )['ok'], 'emailed on a good day' );
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['status'] = 2;
away();
$site->later();
list( $ok ) = by_hand( $r, $qty( 0, '6' ) );
back();
line();
is_same( array( true, 'done', '1860.00' ), array( $ok, rec( $r )['state'], there( $r )['amount']['amount'] ), 'a change goes in by itself: that it was sent since is our own doing' );

/* 3. one at a time */

back();
away();
$desk->down = true;
$r          = make( array( 'reference' => 'TWICE-1' ) );
$desk->down = false;
back();
$ago( 200 );
$lock             = ( static function ( int $id ): string { return 'zest_to_billing_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|wp_|' . $id ); } )( (int) $r['row_id'] );
$site->db()->busy = array( $lock );   // another request brings it to the billing system at this moment
line();
is_same( array( 'saving', array() ), array( rec( $r )['state'], doc_of( $r ) ), 'the desk does not take over what another request is bringing there' );
$site->db()->busy = array();
line();
is_same( array( 'done', 1 ), array( rec( $r )['state'], count( array_filter( ZDZ_Test_FB::$ests, static function ( $e ) { return 'TWICE-1' === $e['po_number']; } ) ) ), 'that request ended without doing it: the next run does, once' );
$held = $site->db()->held;
is_same( array(), array_values( array_filter( (array) $held, static function ( $l ) { return 0 === strpos( (string) $l, 'zest_to_billing_' ); } ) ), 'no lock is left behind' );

/* 4. a request that ended */

$ends = static function (): void { throw new RuntimeException( 'the request ends here' ); };
foreach ( array( 'good' => 'it answers', 'bad' => 'it does not' ) as $how => $words ) {
	back();
	if ( 'bad' === $how ) {
		away();
	}
	$GLOBALS['zdz_hears']['zest_estimate_saved'] = array( $ends );
	$from = count( $site->db()->log );
	try {
		make( array( 'reference' => 'ENDS-' . $how ) );
	} catch ( RuntimeException $e ) {
		unset( $GLOBALS['zdz_hears']['zest_estimate_saved'] );
	}
	$log = array_slice( $site->db()->log, $from );
	$r = array( 'row_id' => (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zest_estimates' ) );
	is_same( array( 1, false ), array( (int) rec( $r )['rest'], $mark( $r ) ), $words . ', and the request ends once it is saved: what follows a save is noted as not done' );
	$say = static function ( string $re ) use ( $log ): int { $k = array_keys( preg_grep( $re, $log ) ); return $k ? (int) $k[0] : -1; };
	is_same( true, 0 <= $say( '/^START TRANSACTION/' ) && $say( '/^START TRANSACTION/' ) < $say( '/^INSERT INTO .?wp_zest_estimates/' ) && $say( '/zest_away/' ) < $say( '/^COMMIT/' ), 'the row and its number are written together' );
	back();
	$site->later();
	ZEST_Away::tend();
	is_same( 1, (int) rec( $r )['rest'], 'a save that is still going on is left alone' );
	$ago( 300 );
	$site->later();
	ZEST_Away::tend();
	is_same( array( 0, true ), array( (int) rec( $r )['rest'], $mark( $r ) ), 'then its lead is asked for' );
}
$r = make( array( 'reference' => 'WHOLE' ) );
is_same( 0, (int) rec( $r )['rest'], 'nothing is left to do after a save that came to its end' );

away();
$r = make( array( 'reference' => 'NOTED' ) );
back();
$site->db()->before = array( '/UPDATE .*wp_zest_away.*done/', $ends );   // the row has its number by then, the record not yet
line();
$site->db()->before = null;
line();
is_same( array( 'done', 1 ), array( rec( $r )['state'], count( array_filter( ZDZ_Test_FB::$ests, static function ( $e ) { return 'NOTED' === $e['po_number']; } ) ) ), 'a run that ended between the row and its record: the next one finishes it, and makes nothing' );

/* 5. more than one round's worth, for good */

ZDZ_Test_FB::$on = false;
$site->later();
$all = array();
for ( $i = 0; $i < ZEST_Away::STAND_MAX + 5; $i++ ) {
	$all[] = make( array( 'reference' => 'OWN-' . $i ) );
}
$r = end( $all );
$ago( 900 );
ZEST_Away::tend();
$wpdb->query( "UPDATE wp_zest_estimates SET customer_street = '9 Second Street' WHERE id = " . (int) $r['row_id'] );   // by whatever road: nothing says when
foreach ( array( 1, 2 ) as $round ) {
	$site->later();
	ZEST_Away::tend();
}
is_same( '9 Second Street', body_of( $r )['customer']['street'] ?? '', 'the last of them is brought up to date too' );
$wpdb->query( "UPDATE wp_zest_estimates SET customer_street = '10 Second Street', updated_at = '" . gmdate( 'Y-m-d H:i:s', time() + 1 ) . "' WHERE id = " . (int) $all[50]['row_id'] );
$site->later();
ZEST_Away::tend();
is_same( '10 Second Street', body_of( $all[50] )['customer']['street'] ?? '', 'one that is known to be changed goes first' );

/* 6. never taken */

$r = $all[3];
$wpdb->query( "UPDATE wp_zest_away SET state = 'saving', doc_id = '', number = '', note = 'refused' WHERE row_id = " . (int) $r['row_id'] );
$wpdb->query( "UPDATE wp_zest_estimates SET items_json = '[{\"description\":\"Widget\",\"quantity\":\"a few\",\"unit_price\":5}]' WHERE id = " . (int) $r['row_id'] );
$lines = static function (): string { return implode( ' ', array_column( ZEST_Away::health( array() ), 'text' ) ); };
$ago( 600 );
has( 'gets one by itself', $lines(), 'the desk\'s Admin, soon after' );
$ago( 3 * 3600 );
has( 'goes nowhere', $lines(), 'and hours later' );
has( 'gets one by itself', $lines(), 'nothing untrue is said then', false );
delete_option( ZEST_Away::CARE );
ZEST_Away::look_after();
is_same( true, isset( get_option( ZEST_Away::CARE )['told']['unmade'] ), 'an administrator is told, also where there is no billing system' );

/* 7. an answer without what was asked for */

ZDZ_Test_FB::$on = true;
back();
$site->copies();
$r   = make( array( 'reference' => 'WHO-1' ) );
$cid = row( $r )['billing_cust_id'];
away();
$site->later();
$GLOBALS['zdz_test_current_user'] = ALEX;
$s = ZEST_Sheet_Customer::save( row( $r ), ALEX, array( 'phone' => '555-555-0177' ), false );
is_same( 'later', $s['there'], 'a phone number corrected in an outage' );
back();
ZDZ_Test_FB::$says = array( 'GET /users/clients/' . $cid => array( 200, '{"response":{"result":{"client":{"fname":"Morgan"}}}}' ) );
$site->later();
ZEST_Later::run();
is_same( array( true, '555-555-0101' ), array( ZEST_Away_Client::any(), ZDZ_Test_FB::$clients[ (int) $cid ]['mob_phone'] ), 'a record that does not say whose it is does not mean the customer was deleted: the correction is kept' );
back();
ZDZ_Test_FB::$says = array( 'PUT /users/clients/' . $cid => array( 200, '{"response":{"result":{}}}' ) );
ZEST_Later::run();
is_same( array( true, array() ), array( ZEST_Away_Client::any(), array_values( array_filter( array_column( ZEST_Desk_Catchup::admin_notes(), 'code' ), static function ( $c ) { return 'customer_refused' === $c; } ) ) ), 'an empty answer is no refusal' );
back();
ZEST_Later::run();
is_same( array( false, '555-555-0177' ), array( ZEST_Away_Client::any(), ZDZ_Test_FB::$clients[ (int) $cid ]['mob_phone'] ), 'and it gets there' );
$r = make( array( 'reference' => 'WHO-2' ) );
$read( $r );
away();
$site->later();
by_hand( $r, $qty( 0, '4' ) );
back();
ZDZ_Test_FB::$says = array( 'GET /estimates/estimates/' . row( $r )['billing_doc_id'] => array( 200, '{"response":{"result":{"estimate":{"estimate_number":"1"}}}}' ) );
ZEST_Desk_Catchup::run_once();
is_same( 'waiting', doc_of( $r )['fb_state'], 'an estimate that comes without its id was not deleted: the change waits' );

/* 8. a customer's link to an earlier version */

back();
$r = make( array( 'reference' => 'LINK-1' ) );
$read( $r );
$ago( 7200 );   // looked at hours before the outage
$GLOBALS['zdz_test_current_user'] = ALEX;
ZEST_Approve::approve( row( $r ), ALEX );
away();
$site->later();
$sent = ZEST_Approve::send( row( $r ), ALEX );
preg_match( '#/estimate/([A-Za-z0-9_-]{43})#', (string) end( $mails )[2], $m );
$page = static function () use ( $m ): string {
	$GLOBALS['zdz_test_current_user'] = 0;
	return (string) ZEST_Desk_View::handle( $m[1], 'GET', array(), array(), array( 'REMOTE_ADDR' => '203.0.113.' . random_int( 1, 250 ), 'REQUEST_URI' => '/estimate/' . $m[1] . '/' ) )['body'];
};
has( 'Approve estimate', $page(), 'sent as it is, from the desk: ' . $sent['message'] );
sleep( 1 );
by_hand( $r, $qty( 0, '4' ) );
has( 'Approve estimate', $page(), 'changed since', false );
back();
line();
is_same( 'done', rec( $r )['state'], 'the change is in the billing system' );
$p = $page();
has( 'Approve estimate', $p, 'the older version still cannot be approved', false );
has( 'There is a newer version of this estimate', $p, 'and says so' );

back();
away();
$desk->mute = array( 'doc.create' );   // made, and its answer does not say which one it is
$r = make( array( 'reference' => 'NOID-1' ) );
$ago( 200 );
ZEST_Away::tend();
is_same( array( 'waits', true ), array( rec( $r )['state'], '' !== rec( $r )['doc_id'] ), 'a document whose id was not said is found again by its number' );
back();
line();
is_same( array( 'done', 1 ), array( rec( $r )['state'], count( array_filter( ZDZ_Test_FB::$ests, static function ( $e ) { return 'NOID-1' === $e['po_number']; } ) ) ), 'and gets there, once' );

/* 9. changed, or taken off the lists, after a run that ended in the middle of it */

$after = static function ( string $ref ) use ( $desk ): array {   // its document was being sent when the run ended: the store lets nobody change it any more
	back();
	away();
	$r = make( array( 'reference' => $ref ) );
	back();
	$desk->docs[ rec( $r )['doc_id'] ]['fb_checked'] = 1;
	return $r;
};
$made = static function ( string $ref ): int { return count( array_filter( ZDZ_Test_FB::$ests, static function ( $e ) use ( $ref ) { return $ref === $e['po_number']; } ) ); };
$r    = $after( 'RAN-1' );
in_words( $r, static function ( $l ) { $l[0]['quantity'] = 5; return $l; } );
line();
line();
line();
is_same( array( 'done', '1560.00', 1 ), array( rec( $r )['state'], there( $r )['amount']['amount'] ?? '', $made( 'RAN-1' ) ), 'changed since: it goes as it was, and the change follows it; nothing waits for ever' );
$r = $after( 'RAN-2' );
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'void' ), array( 'id' => (int) $r['row_id'] ) );
line();
line();
is_same( 0, $made( 'RAN-2' ), 'taken off the lists since: none is made there' );
$r = make( array( 'reference' => 'RAN-3' ) );
$read( $r );
away();
$site->later();
$desk->down = true;
by_hand( $r, $qty( 0, '4' ) );
$desk->down = false;
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'void' ), array( 'id' => (int) $r['row_id'] ) );
ZEST_Away::tend();
is_same( 'void', rec( $r )['state'], 'a change without a document, of an estimate that was taken off the lists: nothing is left to do' );
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'created' ), array( 'id' => (int) $r['row_id'] ) );
ZEST_Away::tend();
back();
line();
is_same( array( 'done', '1260.00' ), array( rec( $r )['state'], there( $r )['amount']['amount'] ), 'put back on them: the change goes in' );

/* 10. turned off this very moment; a step behind */

away();
$desk->down = true;
$r          = make( array( 'reference' => 'OFF-2' ) );
$desk->down = false;
delete_option( ZEST_Away::OPEN );   // as after a request that ended before it could say that something is unfinished
wp_clear_scheduled_hook( ZEST_Away::TEND );
ZEST_Away::set( false );
is_same( true, (bool) get_option( ZEST_Away::OPEN ), 'what was not finished when it was turned off is still looked after' );
ZEST_Desk::set_mode( true );
ZEST_Desk::set_mode( false );   // and the desk is switched off for the team as well
$ago( 200 );
ZEST_Away::tend();
is_same( 'waits', rec( $r )['state'], 'the desk takes it all the same' );
$desk->down = true;
in_words( $r, static function ( $l ) { $l[0]['quantity'] = 7; return $l; } );
$desk->down = false;
$site->later();
ZEST_Away::tend();
is_same( 216000, doc_of( $r )['total_cents'] ?? 0, 'and its document follows a change' );
back();
line();
is_same( array( 'done', '2160.00' ), array( rec( $r )['state'], there( $r )['amount']['amount'] ), 'and it gets there' );
ZEST_Desk::set_mode( true );
$site->db()->drop( 'wp_zest_away' );
$site->db()->fail = array();
try {
	ZEST_Away::written( 'estimate', '901', array( 'id' => '901' ) );
	$fine = true;
} catch ( Throwable $e ) {
	$fine = false;
}
is_same( true, $fine, 'a save goes on where the table is not there yet' );

done();
