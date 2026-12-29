<?php
/**
 * An estimate the billing system has, read, changed, priced and sent while it does not answer: the change waits as a whole
 * estimate, goes into that same estimate later, and never over somebody's later work.
 *
 *   1. read: what it last said, never an older one for the newest
 *   2. every road to a change: by hand, in words, notes and reference, lines put on one that waits for prices
 *   3. going in: the same estimate, the same number; what somebody wrote there meanwhile stays
 *   4. one change waits for one estimate, and a second goes into it
 *   5. an answer that was lost
 *   6. what only an administrator can decide, and "Send again"
 *   7. what cannot be changed from here
 *   8. sent: the change, and an estimate nobody changed; the customer's older link; their yes
 *   9. changed once more after its document was closed
 *  10. turned off meanwhile; handed over in bulk; taken off the lists
 *  11. notes put together, line by line
 *  16. a tax in the billing system: known here, put on there meanwhile, or taken off there
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-away-change.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/estimate-away-bed.php';
$desk              = $site->store();
$ests              = static function (): int { return count( ZDZ_Test_FB::$ests ); };
$puts              = static function (): int { return count( ZDZ_Test_FB::asked( 'PUT /estimates' ) ); };
$mails             = array();
ZEST_Desk::$mailer = static function ( $to, $subject, $html, $headers ) use ( &$mails ) { $mails[] = array( $to, $subject, $html ); return true; };
ZEST_Desk_Catchup::set( true );
ZEST_Away::set( true );
$qty = static function ( int $line, string $to ): array { return array( array( 'type' => 'qty', 'line' => $line, 'to' => $to ) ); };
/** An estimate made on a good day, looked at once, and then the billing system goes away. */
function made_then_away( array $over = array(), int $uid = ALEX ): array {
	back();
	$r = make( $over, $uid );
	ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] );
	away();
	$GLOBALS['site']->later();
	return $r;
}
function read_of( array $r ): array { return (array) ZEST_Billing_Doc::read( 'estimate', (string) row( $r )['billing_doc_id'] ); }

/* 1. reading */

$r   = made_then_away();
$doc = read_of( $r );
is_same( array( 'copy', '960.00', '1001' ), array( $doc['_away'] ?? '', $doc['amount']['amount'], $doc['estimate_number'] ), 'it does not answer: what it last said is read' );
$n = count( ZDZ_Test_FB::$log );
read_of( $r );
is_same( $n, count( ZDZ_Test_FB::$log ), 'and nothing waits for it again' );
list( $d, $from ) = ZEST_Deposit_Check::doc_for( row( $r ) );
is_same( 'billing', $from, 'the opened estimate is whole, as on any day' );
is_same( ZEST_Approve::approval_fp( ZDZ_Test_FB::$ests[901] ), ZEST_Approve::approval_fp( $d ), 'an approval of it is one of the very estimate that is there' );
back();
$r2 = make();   // never looked at since it was made: only the row knows it
away();
$site->later();
$doc = read_of( $r2 );
is_same( array( 'copy', '960.00', "Thank you.\nSubmitted by: AA", 'LAMP-7' ), array( $doc['_away'] ?? '', $doc['amount']['amount'], $doc['notes'], $doc['po_number'] ), 'one that was never read since it was made: from the app\'s own row' );

/* 2. every road */

list( $ok, $out ) = by_hand( $r, $qty( 1, '4' ) );
is_same( array( true, true ), array( $ok, $out['verified'] ?? false ), 'by hand: saved, and it reads back as saved: ' . ( $out['message'] ?? '' ) );
is_same( array( '1060.00', 'waits' ), array( read_of( $r )['amount']['amount'], read_of( $r )['_away'] ), 'read again it is the changed one' );
is_same( 4, (int) json_decode( row( $r )['items_json'], true )[1]['quantity'], 'the row follows, as on any day' );
is_same( array( null, false ), array( ZEST_Last_Word::of_row( row( $r ) )[0], (bool) ZEST_Desk_Old::doc( ALEX, 'estimate', (string) $r['id'] )['stale'] ), 'its price goes there yet, so what the billing system said before is no word on it' );
is_same( array( 1, 'waits', 'into' ), array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_zest_line_changes WHERE state = 'saved'" ), rec( $r )['state'], rec( $r )['kind'] ), 'the history has it, and it waits' );
$b = body_of( $r );
is_same( array( 106000, 2, array( 'id' => '901', 'num' => '1001' ) ), array( doc_of( $r )['total_cents'], count( $b['lines'] ), $b['est']['into'] ), 'the desk has the whole estimate, and which one it is' );
$w = in_words( $r2, static function ( $l ) { $l[] = array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 10 ); return $l; } );
is_same( array( true, '970.00' ), array( $w['ok'], read_of( $r2 )['amount']['amount'] ), 'in words: ' . ( $w['error'] ?? '' ) );
list( $ok ) = by_hand( $r2, array(), array( 'notes' => array( 'was' => "Thank you.\nSubmitted by: AA", 'to' => "Thank you.\nRing twice.\nSubmitted by: AA" ), 'reference' => array( 'was' => 'LAMP-7', 'to' => 'LAMP-8' ) ) );
is_same( array( true, 'LAMP-8' ), array( $ok, read_of( $r2 )['po_number'] ), 'the notes and the reference' );
$z = made_then_away( array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 0 ) ), 'zero_ok' => true ), CASEY );
$GLOBALS['zdz_test_current_user'] = CASEY;
$p = ZEST_Put_Lines::put( row( $z ), array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 2, 'unit_price' => 150 ) ), 'notes' => '', 'customer' => array() ), CASEY, false );
is_same( array( true, '300.00' ), array( $p['ok'], read_of( $z )['amount']['amount'] ), 'lines put on one that waits for prices: ' . $p['message'] );
is_same( array( '960.00', '960.00', '0.00' ), array( there( $r )['amount']['amount'], there( $r2 )['amount']['amount'], there( $z )['amount']['amount'] ), 'and nothing of it is in the billing system' );

/* 3. going in */

$k = (int) row( $r )['billing_doc_id'];   // the office worked on it there meanwhile: a word in the notes, a tax, the terms
ZDZ_Test_FB::$ests[ $k ]['notes']              = "Ring the bell.\n" . ZDZ_Test_FB::$ests[ $k ]['notes'];
ZDZ_Test_FB::$ests[ $k ]['terms']              = 'Net 30';
$n = $ests();
back();
is_same( 'waits', read_of( $r )['_away'] ?? '', 'the billing system answers again, and the change is not there yet: still the changed one is read, never the older' );
$out = line();
is_same( array( 3, 0, 0 ), array( $out['done'], $out['back'], $out['check'] ), 'all three go in' );
is_same( $n, $ests(), 'nothing new is made there' );
is_same( array( array( 'Widget 3 x 300.00', 'Fitting 4 x 40.00' ), '1060.00' ), array( lines_there( $r ), there( $r )['amount']['amount'] ), 'the change is in the same estimate' );
is_same( array( "Ring the bell.\nThank you.\nSubmitted by: AA", 'Net 30', 'LAMP-7' ), array( preg_replace( "/\nRev:.*/", '', there( $r )['notes'] ), there( $r )['terms'], there( $r )['po_number'] ), 'what the office wrote there stays' );
is_same( array( array( 'Widget 3 x 300.00', 'Fitting 1.5 x 40.00', 'Shelf 1 x 10.00' ), 'LAMP-8' ), array( lines_there( $r2 ), there( $r2 )['po_number'] ), 'the one changed in words' );
has( 'Ring twice.', there( $r2 )['notes'], 'with its notes' );
is_same( array( 'Widget 2 x 150.00' ), lines_there( $z ), 'and the one that got its prices' );
is_same( array( '1001', 'done', 1 ), array( row( $r )['billing_doc_num'], rec( $r )['state'], (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_zest_estimates WHERE billing_doc_id = '901'" ) ), 'the same number, one row, nothing left to do' );
is_same( false, isset( read_of( $r )['_away'] ), 'from now on it is read there again' );
$p = $puts();
line();
is_same( $p, $puts(), 'another run writes nothing' );

/* 4. a second change */

$r = made_then_away();
by_hand( $r, $qty( 0, '5' ) );
$first = rec( $r )['doc_id'];
by_hand( $r, $qty( 1, '2' ), array(), CASEY );
is_same( array( $first, 158000, 2 ), array( rec( $r )['doc_id'], doc_of( $r )['total_cents'], doc_of( $r )['version'] ), 'a second change goes into the one that waits, whoever makes it' );
back();
line();
is_same( array( 'Widget 5 x 300.00', 'Fitting 2 x 40.00' ), lines_there( $r ), 'both are there' );

/* 5. lost answers */

$r = make();
$k = (int) $r['id'];
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'lost' );   // the change is written, and nobody hears of it
list( $ok )        = by_hand( $r, $qty( 1, '6' ) );
is_same( array( true, 'waits', '1140.00' ), array( $ok, rec( $r )['state'], there( $r )['amount']['amount'] ), 'written, its answer lost: kept here as well' );
back();
$p = $puts();
line();
is_same( array( 'done', $p ), array( rec( $r )['state'], $puts() ), 'it is found there as it is to be, and not written twice' );
$r = make();
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'down' );
by_hand( $r, $qty( 1, '6' ) );
back();
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'lost' );
$out = line();
is_same( array( 1, 0 ), array( $out['back'], $out['check'] ), 'the line wrote it and heard nothing: back on the line' );
back();
$p = $puts();
line();
is_same( array( 'done', $p, '1140.00' ), array( rec( $r )['state'], $puts(), there( $r )['amount']['amount'] ), 'and found there by the next run' );
$r = make();
ZDZ_Test_FB::$says = array( 'PUT /estimates' => array( 422, '{"response":{"errors":[{"errno":1002,"field":"lines"}]}}' ) );
list( $ok, $out )  = by_hand( $r, $qty( 1, '6' ) );
is_same( array( false, false ), array( $ok, isset( rec( $r )['state'] ) && 'waits' === rec( $r )['state'] ), 'a plain refusal is told, and nothing waits: ' . ( $out['message'] ?? '' ) );
back();

/* 6. an administrator decides */

$cases = array(
	'accepted there since'  => array( 'into_closed', static function ( int $k ): void { ZDZ_Test_FB::$ests[ $k ]['status'] = 5; ZDZ_Test_FB::$ests[ $k ]['ui_status'] = 'accepted'; } ),
	'archived there since'  => array( 'into_closed', static function ( int $k ): void { ZDZ_Test_FB::$ests[ $k ]['vis_state'] = 2; } ),
	'deleted there since'   => array( 'into_gone', static function ( int $k ): void { ZDZ_Test_FB::$ests[ $k ]['vis_state'] = 1; } ),
	'changed there since'   => array( 'into_changed', static function ( int $k ): void { ZDZ_Test_FB::$ests[ $k ]['lines'][0]['qty'] = '9'; } ),
	'sent from there since' => array( 'into_changed', static function ( int $k ): void { ZDZ_Test_FB::$ests[ $k ]['status'] = 2; } ),
);
foreach ( $cases as $what => $case ) {
	$r = made_then_away();
	by_hand( $r, $qty( 1, '7' ) );
	back();
	$case[1]( (int) $r['id'] );
	$p   = $puts();
	$out = line();
	is_same( array( 1, 'check', $p ), array( $out['check'], doc_of( $r )['fb_state'], $puts() ), "{$what}: nothing is written, an administrator is asked" );
	has( $case[0], doc_of( $r )['fb_note'], $what );
	has( '#' . $r['number'], doc_of( $r )['fb_note'], "{$what}: which estimate it is" );
	if ( 'changed there since' === $what ) {
		$changed = $r;
	}
	$desk->docs[ rec( $r )['doc_id'] ]['status'] = 'changed there since' === $what ? 'draft' : 'void';
}
$r = $changed;
$again = static function () use ( $desk, &$r ): array { $desk->docs[ rec( $r )['doc_id'] ]['fb_state'] = 'waiting'; return line(); };
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][0]['qty'] = '8';   // and once more, after the administrator was asked
$out = $again();
is_same( array( 1, 'Widget 8 x 300.00' ), array( $out['check'], lines_there( $r )[0] ), '"Send again" speaks for what the administrator looked at: changed once more since, it asks again' );
$out = $again();
is_same( array( 1, array( 'Widget 3 x 300.00', 'Fitting 7 x 40.00' ) ), array( $out['done'], lines_there( $r ) ), 'and then puts ours in its place' );
// ours comes to nothing, theirs has a price
$r = made_then_away( array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 0 ) ), 'zero_ok' => true ), CASEY );
$GLOBALS['zdz_test_current_user'] = CASEY;
in_words( $r, static function ( $l ) { $l[0]['quantity'] = 2; return $l; }, CASEY );
back();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][0]['unit_cost']['amount'] = '500.00';
line();
has( 'into_zero', doc_of( $r )['fb_note'], 'one that was priced there, while ours has no price: asked' );
is_same( '500.00', there( $r )['lines'][0]['unit_cost']['amount'], 'its price stays' );
// both changed the same words
$r = made_then_away();
by_hand( $r, array(), array( 'notes' => array( 'was' => "Thank you.\nSubmitted by: AA", 'to' => "Thank you very much.\nSubmitted by: AA" ) ) );
back();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['notes'] = "Thanks a lot.\nSubmitted by: AA";
line();
has( 'into_changed', doc_of( $r )['fb_note'], 'the same words of the notes changed on both sides: asked' );

/* 7. what cannot be changed from here */

foreach ( array(
	'accepted'       => static function ( array $r ) use ( $wpdb ): void { $wpdb->update( 'wp_zest_estimates', array( 'status' => 'accepted', 'accepted_at' => '2026-01-05 10:00:00' ), array( 'id' => (int) $r['row_id'] ) ); },
	'with a discount' => static function ( array $r ) use ( $wpdb ): void { $t = json_decode( $wpdb->get_var( 'SELECT there FROM wp_zest_away WHERE row_id = ' . (int) $r['row_id'] ), true ); $t['discount_value'] = '5'; $wpdb->update( 'wp_zest_away', array( 'there' => json_encode( $t ) ), array( 'row_id' => (int) $r['row_id'] ) ); },
	'with another total in the ledger' => static function ( array $r ) use ( $wpdb ): void { $wpdb->insert( 'wp_zana_ledger_estimates', array( 'estimate_id' => (int) $r['id'], 'estimate_number' => $r['number'], 'amount' => '1234.00', 'status_label' => 'draft', 'vis_state' => 0, 'accepted' => 0, 'invoiced' => 0, 'customer_id' => 71, 'synced_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ) ); },   // read after anybody here heard of it
) as $what => $case ) {
	$r = made_then_away();
	$case( $r );
	$site->later();
	away();
	is_same( null, ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] ), "{$what}: no copy is good enough" );
	$out = ZEST_Billing_View::save( 'estimate', (string) $r['id'], str_repeat( 'a', 24 ), str_repeat( 'b', 40 ), '', $qty( 1, '7' ), ALEX, array(), true );
	is_same( false, $out[0], "{$what}: not changed" );
	has( 'could not be read just now, so nothing was saved', $out[1]['message'] ?? '', "{$what}: and said so" );
	is_same( false, 'into' === ( rec( $r )['kind'] ?? '' ), "{$what}: and nothing waits" );
}
$r = made_then_away();   // a ledger that never heard of a change made here, for the billing system did not count it as one
$wpdb->insert( 'wp_zana_ledger_estimates', array( 'estimate_id' => (int) $r['id'], 'estimate_number' => $r['number'], 'amount' => '1234.00', 'status_label' => 'draft', 'vis_state' => 0, 'accepted' => 0, 'invoiced' => 0, 'customer_id' => 71, 'synced_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
$site->later();
away();
is_same( '960.00', ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] )['amount']['amount'] ?? null, 'what the billing system itself said last counts more than what the ledger read before' );
$old = static function ( array $r ): array { $d = ZEST_Desk_Old::doc( ALEX, 'estimate', (string) row( $r )['billing_doc_id'] ); return array( $d['amount_cents'], (bool) $d['stale'] ); };
by_hand( $r, $qty( 1, '4' ) );
is_same( array( 106000, false ), $old( $r ), 'changed from here, and it waits: an older ledger is no word on it' );
back();
line();
is_same( array( '1060.00', 'done' ), array( there( $r )['amount']['amount'], rec( $r )['state'] ), 'it goes in' );
is_same( array( 106000, false ), $old( $r ), '... and may be sent again, whatever the ledger read before' );
$wpdb->fail = array( '/FROM wp_zest_away/' );
$r = made_then_away();
is_same( null, ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] ), 'whether a change waits cannot be told: nothing is shown for the newest' );
$wpdb->fail = array();

/* 8. sent */

$mails = array();
$r     = made_then_away();
$a     = ZEST_Approve::approve( row( $r ), ALEX );
$s     = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, true, 1 ), array( $a['ok'], $s['ok'], count( $mails ) ), 'one nobody changed: approved and emailed from the desk: ' . $s['message'] );
has( 'Estimate ' . $r['number'], $mails[0][1], 'under its own number' );
$old = array_values( array_filter( $desk->docs, static function ( $d ) use ( $r ) { return false !== strpos( (string) json_encode( ZEST_Docs_Gate::unseal( $d['body'] ) ), '"id":"' . $r['id'] . '"' ); } ) )[0];
$see = static function ( array $doc ): string {
	$link = (string) ( ZEST_Docs_Gate::unseal( (string) $doc['view_sealed'] )['t'] ?? '' );
	$GLOBALS['zdz_test_current_user'] = 0;
	$page = ZEST_Desk_View::handle( $link, 'GET', array(), array(), array( 'REMOTE_ADDR' => '203.0.113.7', 'REQUEST_URI' => '/estimate/' . $link . '/' ) );
	$GLOBALS['zdz_test_current_user'] = ALEX;
	return $page['body'];
};
has( 'Approve estimate', $see( $old ), 'its customer may approve it' );
by_hand( $r, $qty( 1, '3' ) );
has( 'is being updated', $see( $old ), 'changed since: the older link says it is being updated' );
has( 'Approve estimate', $see( $old ), 'and the older version cannot be approved', false );
$site->later();
away();
has( 'changed after it was approved', ZEST_Approve::send( row( $r ), ALEX )['message'], 'nor is the change sent before somebody approves it' );
ZEST_Approve::approve( row( $r ), ALEX );
$s = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, 2 ), array( $s['ok'], count( $mails ) ), 'approved, the change is sent: ' . $s['message'] );
has( 'Estimate ' . $r['number'], $mails[1][1], 'the customer reads the number they know' );
has( 'DESK-', $mails[1][1] . wp_strip_all_tags( $mails[1][2] ), 'and no other', false );
has( '1,020.00', $mails[1][2], 'and the changed total' );
$visit = visitor( $r );
$page  = $visit( 'GET' );
preg_match( '/name="v" value="(\d+)".*?name="pt" value="([^"]+)"/s', $page['body'], $m );
$visit( 'POST', array( 'act' => 'approve', 'v' => $m[1] ?? '', 'pt' => $m[2] ?? '' ) );
ZEST_Away::accepted( (int) $r['row_id'] );
is_same( 'accepted', row( $r )['status'], 'their approval is on the row' );
back();
line();
line();
is_same( array( '1020.00', 'done', 'accepted' ), array( there( $r )['amount']['amount'], rec( $r )['state'], row( $r )['status'] ), 'it goes in, and stays accepted' );
is_same( ZEST_Approve::approval_fp( there( $r ) ), row( $r )['approved_fp'], 'what was approved in Estimates is approved there too' );
has( 'Approved on', $see( $desk->docs[ rec( $r )['doc_id'] ] ), 'the customer\'s page says they approved it' );
// it answers, and then not while the email goes
$r = make();
ZEST_Approve::approve( row( $r ), ALEX );
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'down' );
$had               = count( $mails );
$s                 = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, $had + 1 ), array( $s['ok'], count( $mails ) ), 'it stops right before the email: the desk sends it' );
back();
$r = make();
ZEST_Approve::approve( row( $r ), ALEX );
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'lost' );
$had               = count( $mails );
$s                 = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( false, $had ), array( $s['ok'], count( $mails ) ), 'it may have sent it itself: the desk does not send a second one: ' . $s['message'] );
back();

/* 9. changed once more after its document was closed */

$r = made_then_away();
by_hand( $r, $qty( 1, '3' ) );
$desk->docs[ rec( $r )['doc_id'] ] = array( 'approved_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'fb_accept' => 'waiting' ) + $desk->docs[ rec( $r )['doc_id'] ];   // its customer approved it
$yes = rec( $r )['doc_id'];
by_hand( $r, $qty( 1, '4' ) );
is_same( array( 102000, '1060.00' ), array( doc_of( $r )['total_cents'], read_of( $r )['amount']['amount'] ), 'what the customer approved stays as it was; the estimate reads as changed' );
back();
line();
is_same( array( '1020.00', true ), array( there( $r )['amount']['amount'], in_array( rec( $r )['state'], array( 'saving', 'waits' ), true ) ), 'the approved one goes in, and the later change waits as a new one' );
line();
is_same( array( 'done', '1060.00' ), array( rec( $r )['state'], there( $r )['amount']['amount'] ), 'and goes in after it' );
is_same( array( 'failed', 1 ), array( $desk->docs[ $yes ]['fb_accept'], ZDZ_Test_FB::$ests[ (int) $r['id'] ]['status'] ?? 1 ), 'the customer said yes to the one before it: the estimate is not marked accepted there, and an administrator is told' );
// a new estimate, changed while it was on its way
away();
$site->later();
$r = make();
$desk->on = static function ( $op, $a, $store ) use ( $r, $wpdb ): void {
	if ( 'fb.claim' === $op ) {
		$store->on = null;
		$wpdb->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 1, 'unit_price' => 80 ) ) ) ), array( 'id' => (int) $r['row_id'] ) );
	}
};
back();
line();
is_same( array( '960.00', 'into' ), array( there( $r )['amount']['amount'], rec( $r )['kind'] ), 'made there as it was sent, and what was changed on the way waits' );
is_same( '80.00', read_of( $r )['amount']['amount'], 'it reads as changed at once' );
line();
is_same( array( '80.00', 'done' ), array( there( $r )['amount']['amount'], rec( $r )['state'] ), 'and goes in with the next run' );

/* 10. turned off; in bulk; off the lists */

$r = made_then_away();
by_hand( $r, $qty( 1, '3' ) );
ZEST_Away::set( false );
$site->later();
is_same( 'waits', read_of( $r )['_away'] ?? '', 'turned off meanwhile: what waits is still what is read' );
back();
line();
is_same( array( '1020.00', 'done' ), array( there( $r )['amount']['amount'], rec( $r )['state'] ), 'and still goes in' );
ZEST_Away::set( true );
$r      = made_then_away();
$billed = new ReflectionMethod( 'ZEST_Reassign', 'billed' );
$billed->setAccessible( true );
is_same( null, $billed->invoke( null, (string) $r['id'] ), 'many handed over at once: never from a copy' );
by_hand( $r, $qty( 1, '3' ) );
is_same( true, is_array( $billed->invoke( null, (string) $r['id'] ) ), 'but one with a change that waits is known' );
$doc = rec( $r )['doc_id'];
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'void' ), array( 'id' => (int) $r['row_id'] ) );
back();
line();
is_same( array( 'void', '960.00' ), array( $desk->docs[ $doc ]['status'], there( $r )['amount']['amount'] ), 'taken off the lists: its change does not go in' );
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'created' ), array( 'id' => (int) $r['row_id'] ) );
line();
is_same( '1020.00', there( $r )['amount']['amount'], 'put back: it does' );

/* 11. notes */

foreach ( array(
	'nothing changed here'                    => array( 'A new B', 'A', 'A', 'A new B' ),
	'nothing changed there'                   => array( 'A', 'A', "A\nMine", "A\nMine" ),
	'ours are in already, between others\''   => array( "Theirs\nMine\nA", 'A', "Mine\nA", "Theirs\nMine\nA" ),
	'both added a line'                       => array( "A\nTheirs", 'A', "A\nMine", "Mine\nA\nTheirs" ),
	'ours took a line out'                    => array( "A\nB\nTheirs", "A\nB", 'A', "A\nTheirs" ),
	'ours changed a line, theirs added one'   => array( "A\nB\nTheirs", "A\nB", "A\nB2", "B2\nA\nTheirs" ),
	'both changed the same line'              => array( "A\nB3", "A\nB", "A\nB2", null ),
	'they had none when it was made'          => array( 'Theirs', '', 'Mine', "Mine\nTheirs" ),
	'only spaces and signs differ'            => array( "A &amp; B", 'A  & B', 'A & B', "A &amp; B" ),
) as $what => $c ) {
	is_same( $c[3], ZEST_Away::notes_into( $c[0], $c[1], $c[2] ), 'notes: ' . $what );
}

/* 12. a new estimate whose answer was lost, changed while that is not settled */

back();
ZDZ_Test_FB::$says = array( 'POST /estimates' => 'lost' );
$r = make( array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 12.345 ) ) ) );
is_same( array( 'waits', 1 ), array( rec( $r )['state'], (int) rec( $r )['maybe'] ), 'its answer was lost: it may be there' );
$n = $ests();
$wpdb->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array( array( 'description' => 'Widget', 'quantity' => 2, 'unit_price' => 12.345 ) ) ) ), array( 'id' => (int) $r['row_id'] ) );
back();
for ( $i = 0; $i < 4 && 'done' !== rec( $r )['state']; $i++ ) {
	delete_option( 'zest_desk_unsure' );   // ten minutes later
	line();
}
is_same( array( $n, 'done' ), array( $ests(), rec( $r )['state'] ), 'found by its number, never made twice' );
is_same( array( 'Widget 2 x 12.35' ), lines_there( $r ), 'and what was changed since is on it, its price written as on any day' );

// what "Mark accepted" writes for the team is not the customer's to read
away();
$site->later();
$r    = make();
$line = ZEST_Accept_Record::line( 'AA', '1/5/2026' );
$wpdb->update( 'wp_zest_estimates', array( 'notes' => row( $r )['notes'] . "\n" . $line ), array( 'id' => (int) $r['row_id'] ) );
ZEST_Away::flush();
ZEST_Away::follow( (int) $r['row_id'] );
has( $line, (string) json_encode( body_of( $r ), JSON_UNESCAPED_SLASHES ), 'its paper', false );

/* 13. what an earlier purchase earned, looked up while it does not answer */

$unread = true;
is_same( array( array(), false ), array( ZEST_Away::invoices_of( '7001', 365, false, $unread ), $unread ), 'no answer: this site\'s own copies say it' );
$bridge                = ZEST_Desk_Old::$bridge;
ZEST_Desk_Old::$bridge = 'ZDZ_No_Copies';
is_same( array( array(), true ), array( ZEST_Away::invoices_of( '7001', 365, false, $unread ), $unread ), 'no answer and no copies here: nobody knows, and that is said' );
back();
ZDZ_Test_FB::$invoices = array( array( 'id' => 1, 'customerid' => '7001' ), array( 'id' => 2, 'customerid' => '7002' ) );
$unread = true;
is_same( array( array( 1 ), false ), array( array_column( ZEST_Away::invoices_of( '7001', 365, true, $unread ), 'id' ), $unread ), 'it answers: known, and this customer\'s own only' );
ZDZ_Test_FB::$says = array( 'GET /invoices' => array( 200, '<html>Back soon</html>' ) );
is_same( array( array(), true ), array( ZEST_Away::invoices_of( '7001', 365, true, $unread ), $unread ), 'a page in place of an answer is no answer' );
ZEST_Desk_Old::$bridge = $bridge;
back();

/* 14. the paper sale form */

$form = array( 'ZEST_Sale_Form', 'ajax_sale_form' );
back();
$r = make();
ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] );
list( $ok, $d ) = request( $form, array( 'id' => $r['row_id'], 'step' => 'check' ) );
is_same( array( true, '960.00', 0, '' ), array( $ok, $d['contract'], $d['as_of'], $d['old'] ), 'on a good day: from the billing system, nothing else to say' );
$seen = $d['seen'];
away();
$site->later();
list( $ok, $d ) = request( $form, array( 'id' => $r['row_id'], 'signing' => '', 'down' => '', 'seen' => $seen, 'older' => 'no' ) );
is_same( array( false, 'as_of' ), array( $ok, $d['code'] ), 'the billing system went away while the sheet was open: nothing is filled in before the person has read how old the estimate is' );
list( $ok, $d ) = request( $form, array( 'id' => $r['row_id'], 'step' => 'check' ) );
is_same( array( true, '960.00', true ), array( $ok, $d['contract'], $d['as_of'] > time() - 60 ), 'from what it last said' );
has( 'as it stood on', $d['old'], 'and the sheet says since when' );
list( $ok, $f ) = request( $form, array( 'id' => $r['row_id'], 'signing' => '', 'down' => '', 'seen' => $d['seen'], 'older' => 'no', 'as_of' => (string) $d['as_of'] ) );
is_same( array( true, '1001' === $r['number'] ? '1001' : $r['number'], '960.00' ), array( $ok, $f['facts']['number'], $f['facts']['contract'] ), 'then it is filled in, under its number' );
by_hand( $r, $qty( 1, '4' ) );
list( $ok, $d ) = request( $form, array( 'id' => $r['row_id'], 'step' => 'check' ) );
is_same( array( true, '1,060.00', '' ), array( $ok, $d['contract'], $d['old'] ), 'a change waits: the form is of the changed one, and that is no old copy' );
list( $ok, $f ) = request( $form, array( 'id' => $r['row_id'], 'signing' => '', 'down' => '', 'seen' => $seen, 'older' => 'no' ) );
is_same( array( false, 'changed' ), array( $ok, $f['code'] ), 'a sheet from before the change is not filled in' );
$n = make();
list( $ok, $d ) = request( $form, array( 'id' => $n['row_id'], 'step' => 'check' ) );
list( , $f )    = request( $form, array( 'id' => $n['row_id'], 'signing' => '', 'down' => '', 'seen' => $d['seen'], 'older' => 'no' ) );
is_same( array( true, '', $n['number'], '960.00', 'Morgan Example', '1 First Street', 'Springfield' ), array( $ok, $d['old'], $f['facts']['number'] ?? '', $f['facts']['contract'] ?? '', $f['facts']['prepared'] ?? '', $f['facts']['street'] ?? '', $f['facts']['city'] ?? '' ), 'one that is not in the billing system yet: from this app, whole, under the number everybody reads' );
is_same( false, request( $form, array( 'id' => $n['row_id'], 'step' => 'check' ), JORDAN )[0], 'and for nobody else than on any day' );
back();
line();

/* 15. in the lists: ordinary ones, at the price they have now */

$look = static function ( array $r ): array { $w = ZEST_Last_Word::look( array( row( $r ) ) )[ (int) $r['row_id'] ]; return array( $w['apart'], $w['why'], $w['total'] ); };
back();
$r = make();
is_same( array( false, '', 960.0 ), $look( $r ), 'on a good day the billing system has said what it comes to' );
ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] );
away();
$site->later();
by_hand( $r, $qty( 1, '4' ) );
is_same( array( false, '', null ), $look( $r ), 'a change waits: the list has the changed price, not what the billing system said before' );
ZEST_Last_Word::seen( ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] ), time() );
is_same( array( false, '', null ), $look( $r ), 'and what is read here meanwhile is not taken for its word' );
$n = make();
is_same( array( false, '', null ), $look( $n ), 'one it does not have yet is counted like any other, not apart' );
back();
line();
is_same( array( array( false, '', null ), array( false, '', null ) ), array( $look( $r ), $look( $n ) ), 'when it answers, both are there, each at the price it has here' );
ZEST_Away::set( false );
ZDZ_Test_FB::$says = array( 'POST /estimates' => array( 503, 'busy' ) );
$site->later();
$r = make();
is_same( true, $look( $r )[0], 'with the switch off, one it did not take stands apart' );
ZEST_Away::set( true );
back();

/* 16. a tax put on there that nobody here could know */

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile-paper.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-tax.php';

$told = static function (): array { return array_values( array_filter( ZEST_Desk_Catchup::admin_notes(), static function ( $n ) { return 'total_differs' === $n['code']; } ) ); };
is_same( array(), $told(), 'every change so far came to the same on both sides, and nobody was told otherwise' );
$r = make();   // only the row knows it
away();
$site->later();
by_hand( $r, $qty( 1, '4' ) );
$k = (int) $r['id'];
ZDZ_Test_FB::$ests[ $k ]['lines'][0] = array( 'taxName1' => 'VAT', 'taxAmount1' => '10' ) + ZDZ_Test_FB::$ests[ $k ]['lines'][0];
back();
line();
is_same( array( 'done', '1150.00', '10' ), array( rec( $r )['state'], there( $r )['amount']['amount'], there( $r )['lines'][0]['taxAmount1'] ), 'the change goes in, and the tax stays' );
is_same( 1, count( $told() ), 'an administrator hears of it' );
foreach ( array( '#' . row( $r )['billing_doc_num'], '1,060.00', '1,150.00' ) as $word ) {
	has( $word, $told()[0]['message'] ?? '', 'with both prices' );
}

$r = make();   // one that was looked at with its tax: the desk's paper has it, and both come to the same
$k = (int) $r['id'];
ZDZ_Test_FB::$ests[ $k ]['lines'][1] = array( 'taxName1' => 'VAT', 'taxAmount1' => '10', 'taxNumber1' => 'X1' ) + ZDZ_Test_FB::$ests[ $k ]['lines'][1];
ZDZ_Test_FB::$ests[ $k ]['amount']['amount'] = '966.00';
ZEST_Billing_Doc::read( 'estimate', (string) $k );
away();
$site->later();
by_hand( $r, $qty( 1, '4' ) );
is_same( 107600, doc_of( $r )['total_cents'], 'the paper has the tax' );
back();
line();
is_same( array( 'done', '1076.00', array( 'VAT', '10', 'X1' ), array( null, null ) ), array( rec( $r )['state'], there( $r )['amount']['amount'], array( there( $r )['lines'][1]['taxName1'], there( $r )['lines'][1]['taxAmount1'], there( $r )['lines'][1]['taxNumber1'] ?? '' ), array( there( $r )['lines'][0]['taxName1'] ?? null, there( $r )['lines'][0]['taxAmount1'] ?? null ) ), 'it is on its line there, with its number, and on no other' );
is_same( 1, count( $told() ), 'and there is nothing to tell' );

$profile = get_option( ZDZ_Business_Profile::OPTION, array() );   // a business that lists its tax, so this app's copy has it on every line
update_option( ZDZ_Business_Profile::OPTION, array( 'tax' => array( 'rates' => array( array( 'name' => 'VAT', 'percent' => 10, 'usual' => true ) ), 'prices_include' => '' ) ) + (array) $profile );
ZDZ_Business_Profile::flush();
ZEST_Tax::flush();
foreach ( array( 'by hand' => array( false, false ), 'in words' => array( true, false ), 'with a new line' => array( false, true ) ) as $how => list( $words, $new ) ) {
	$r = make();
	$k = (int) $r['id'];
	is_same( array( '10', '10' ), array_column( there( $r )['lines'], 'taxAmount1' ), 'made with its tax on both lines' );
	unset( ZDZ_Test_FB::$ests[ $k ]['lines'][1]['taxName1'], ZDZ_Test_FB::$ests[ $k ]['lines'][1]['taxAmount1'] );   // the office takes it off one of them, and nobody looks at it here
	away();
	$site->later();
	$words ? in_words( $r, static function ( $l ) { $l[0]['quantity'] = 4; return $l; } ) : by_hand( $r, array_merge( $qty( 0, '4' ), $new ? array( array( 'type' => 'add', 'name' => 'Hook', 'qty' => '1', 'rate' => '10' ) ) : array() ) );
	back();
	line();
	$l = there( $r )['lines'];
	is_same( array( 'done', 'Widget 4 x 300.00', '10', null, $new ? '10' : null ), array( rec( $r )['state'], lines_there( $r )[0], $l[0]['taxAmount1'] ?? null, $l[1]['taxAmount1'] ?? null, $l[2]['taxAmount1'] ?? null ), "a tax that was taken off there stays off ({$how})" );
	is_same( array( array( array( 'VAT', 10 ) ), array(), $new ? 121.0 : 120.0 ), array( json_decode( row( $r )['items_json'], true )[0]['tax'], json_decode( row( $r )['items_json'], true )[1]['tax'], (float) row( $r )['tax_amount'] ), "and this app's copy knows it now ({$how})" );
}
update_option( ZDZ_Business_Profile::OPTION, $profile );
ZDZ_Business_Profile::flush();
ZEST_Tax::flush();

done();
