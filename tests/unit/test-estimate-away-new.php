<?php
/**
 * A new estimate while the billing system does not answer, and where there is none: the Document desk takes it over, under one
 * number, and it gets to the billing system by itself, once, whatever answer was lost.
 *
 *   1. the switch, and what it needs
 *   2. taken over: whole, under one number, with nothing said, and in the billing system later exactly as on any day
 *   3. every answer that can be lost: never two estimates, never two customers
 *   4. what is an answer, and how often it is asked
 *   5. sent while the billing system is away; opened and approved by its customer
 *   6. changed, taken off the lists and put back while it waits: nobody sends or approves an older version
 *   7. a request that ends half way, and a store that does not answer either
 *   8. its lead in the CRM: one, which learns the number
 *   9. for nobody yet, and without an email address
 *  10. no billing system at all: the desk's for good
 *  11. practice: one administrator, test customers only
 *  14. the lines that the business puts on its papers: the same on the row, on the desk's document, and in the billing system
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-away-new.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/estimate-away-bed.php';
$desk  = $site->store();
$ests  = static function (): int { return count( ZDZ_Test_FB::$ests ); };
$plain = static function ( array $e ): array { return array_diff_key( $e, array_flip( array( 'id', 'estimate_number', 'customerid' ) ) ); };

/* 1. the switch */

is_same( false, ZEST_Away::on(), 'it is off until somebody turns it on' );
has( 'Turn on sending to the billing system first', ZEST_Away::set( true ), 'without the desk\'s line on, nothing would ever get there: it cannot be turned on' );
is_same( false, ZEST_Away::on(), 'and stays off' );
ZEST_Desk_Catchup::set( true );
$GLOBALS['zdz_test_options']['zest_desk_mode'] = 'off';
has( 'Set up the Document desk first', ZEST_Away::set( true ), 'nor without the desk' );
$GLOBALS['zdz_test_options']['zest_desk_mode'] = 'on';
away();
$r = make();
has( 'EST-', $r['number'], 'while it is off, an estimate that does not get there is kept as ever' );
has( 'is saved here, but it is not in the billing system', $r['message'] ?? '', 'and the person is told' );
is_same( 0, count( $desk->calls ), 'the desk\'s store is not asked' );
back();
is_same( '', ZEST_Away::set( true ), 'with both on, it can be' );
$day = make();   // a day on which the billing system answers
is_same( array( '1001', '901', false ), array( $day['number'], $day['id'], $day['local'] ), 'on a good day an estimate is made there as ever' );
is_same( 0, $desk->asked( 'doc.create' ), 'and the desk makes nothing' );
is_same( 'done', rec( $day )['state'], 'nothing is left to do' );
$sent = ZDZ_Test_FB::asked( 'POST /estimates' );
is_same( 1, preg_match( '/^DESK-E-\d{4}-[A-Z0-9]{4}$/', end( $sent )[3]['estimate']['po_number'] ), 'it went out under a number of the desk\'s, which its reference took the place of' );
is_same( 'LAMP-7', ZDZ_Test_FB::$ests[901]['po_number'], 'so nobody sees it there' );

$plan = ZEST_Pack::preview( array( 'rules' => array( 'estimates' => array( 'away' => false ) ) ) );
is_same( array( array( 'zest_away_mode', '"off"' ) ), array_map( static function ( $p ) { return array( $p['path'], $p['to'] ); }, array_values( array_filter( $plan, static function ( $p ) { return empty( $p['kind'] ); } ) ) ), 'an Identity Pack says it too (rules.yml, estimates.away)' );
is_same( 'refused', ZEST_Pack::preview( array( 'rules' => array( 'estimates' => array( 'away' => 'sometimes' ) ) ) )[0]['kind'] ?? '', 'and only on or off' );
line();
$see = ZEST_Away::admin( CASEY, array( 'docs' => array(), 'pays' => array() ) );
is_same( array( true, '', array( 'Everything is working.' ) ), array( $see['on'], $see['practice'], array_column( $see['lines'], 'text' ) ), 'an administrator reads how it stands' );

/* 2. taken over */

away();
$r = make();
is_same( array( true, '', 1 ), array( $r['ok'], $r['message'] ?? '', preg_match( '/^DESK-E-\d{4}-[A-Z0-9]{4}$/', $r['number'] ) ), 'saved, with a number, and nothing to say about it' );
is_same( array( $r['number'], $r['number'], 'waits', 'new' ), array( row( $r )['billing_doc_num'], doc_of( $r )['number'], rec( $r )['state'], rec( $r )['kind'] ), 'one number: on the row, on the desk\'s document' );
$b = body_of( $r );
is_same( array( 'Morgan Example', 'morgan@example.com', '555-555-0101', '1 First Street', 'Springfield', 'NY', '10001' ), array_values( array_intersect_key( $b['customer'], array_flip( array( 'name', 'email', 'phone', 'street', 'city', 'state', 'zip' ) ) ) ), 'the customer, whole' );
is_same( array( array( 'Widget', 'white', '3', 30000 ), array( 'Fitting', '', '1.5', 4000 ) ), array_map( static function ( $l ) { return array_values( array_intersect_key( $l, array_flip( array( 'name', 'description', 'qty', 'rate_cents' ) ) ) ); }, $b['lines'] ), 'the lines' );
is_same( array( 96000, "Thank you.\nSubmitted by: AA", 'LAMP-7', array( 'uid' => ALEX ) ), array( doc_of( $r )['total_cents'], $b['notes'], $b['reference'], $b['for'] ), 'the total, the notes, the reference, and whose it is' );
is_same( 1, $ests(), 'nothing is in the billing system' );
is_same( array( 'warn', 'ok' ), array_column( ZEST_Away::admin( CASEY, array( 'docs' => array( 'waiting' => 1 ) ) )['lines'], 'tone' ), 'an administrator reads since when, and that one is on its way' );
is_same( false, ZEST_Line_Edits::head( row( $r ), array(), 'local', true )['billing'], 'whoever opens it is not told that anything is missing' );
back();
$out = line();
is_same( array( 1, 0, 0 ), array( $out['done'], $out['back'], $out['check'] ), 'the next run brings it there' );
is_same( $plain( ZDZ_Test_FB::$ests[901] ), $plain( ZDZ_Test_FB::$ests[902] ), 'and there it is what it would have been on any day, to the last field' );
is_same( array( '902', '1002', '71', 'done' ), array( row( $r )['billing_doc_id'], row( $r )['billing_doc_num'], row( $r )['billing_cust_id'], rec( $r )['state'] ), 'the row has its number and its customer now' );
is_same( 1, count( ZDZ_Test_FB::$clients ), 'the customer who was there is the customer' );
is_same( 3, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zest_estimates' ), 'and there is one row for it, not two' );
line();
is_same( 2, $ests(), 'another run makes nothing' );

/* 3. lost answers */

foreach ( array( 'POST /users/clients' => 'the customer', 'POST /estimates' => 'the estimate' ) as $what => $of ) {
	$had              = array( $ests(), count( ZDZ_Test_FB::$clients ) );
	ZDZ_Test_FB::$says = array( $what => 'lost' );
	$mail = strtolower( str_replace( ' ', '', $of ) ) . '@example.com';
	$r    = make( array( 'customer' => array( 'name' => 'Jordan Example', 'email' => $mail ), 'customer_name' => 'Jordan Example', 'customer_email' => $mail ) );
	is_same( array( true, '', 'waits' ), array( $r['ok'], $r['message'] ?? '', rec( $r )['state'] ), "the answer about {$of} is lost: taken over" );
	back();
	line();
	line();
	is_same( array( $had[0] + 1, $had[1] + 1 ), array( $ests(), count( ZDZ_Test_FB::$clients ) ), "one estimate and one customer, though the answer about {$of} was lost" );
	is_same( array( (string) ( 900 + $ests() ), 'LAMP-7' ), array( row( $r )['billing_doc_id'], ZDZ_Test_FB::$ests[ 900 + $ests() ]['po_number'] ), 'the row is that one, and it carries its own reference' );
}
// the line's own create loses its answer: looked for again by itself, not made again, and nobody is asked
away();
$r = make();
back();
$had               = $ests();
ZDZ_Test_FB::$says = array( 'POST /estimates' => 'lost' );
$out               = line();
is_same( array( $had + 1, 1, 0 ), array( $ests(), $out['back'], $out['check'] ), 'the line sent it and heard nothing: it goes back on the line, not to a person' );
back();
line();
is_same( '', row( $r )['billing_doc_id'], 'it rests for ten minutes first' );
$GLOBALS['zdz_test_options']['zest_desk_unsure'][ rec( $r )['doc_id'] ][1] = time() - 1;
$out = line();
is_same( array( $had + 1, 1, (string) ( 900 + $had + 1 ) ), array( $ests(), $out['found'], row( $r )['billing_doc_id'] ), 'then it is found by its number, and not made twice' );
is_same( array(), (array) get_option( 'zest_desk_unsure', array() ), 'and nothing is remembered of it' );
// the same, and it was never made
away();
$r = make();
back();
$had               = $ests();
ZDZ_Test_FB::$says = array( 'POST /estimates' => array( 502, '<html>bad gateway</html>' ) );
line();
back();
$GLOBALS['zdz_test_options']['zest_desk_unsure'][ rec( $r )['doc_id'] ][1] = time() - 1;
line();
is_same( array( $had + 1, (string) ( 901 + $had ) ), array( $ests(), row( $r )['billing_doc_id'] ), 'one that is not there after all is made then' );
// six times unclear: a person looks
away();
$r = make();
back();
for ( $i = 1; $i <= 7; $i++ ) {
	ZDZ_Test_FB::$says = array( 'POST /estimates' => array( 502, 'x' ) );
	$out               = line();
	if ( isset( $GLOBALS['zdz_test_options']['zest_desk_unsure'][ rec( $r )['doc_id'] ] ) ) {
		$GLOBALS['zdz_test_options']['zest_desk_unsure'][ rec( $r )['doc_id'] ][1] = time() - 1;
	}
}
is_same( array( 'check', 1 ), array( doc_of( $r )['fb_state'], $out['check'] ), 'six times unclear, then an administrator is asked' );
back();
$desk->docs[ rec( $r )['doc_id'] ]['fb_state'] = 'waiting';   // Send again
line();
is_same( true, '' !== row( $r )['billing_doc_id'], 'and "Send again" finishes it' );
// the answer of the save itself came after all, while the desk had it already: the row knows, and nothing is made
away();
$r = make();
back();
$had = $ests();
$wpdb->update( 'wp_zest_estimates', array( 'billing_doc_id' => '902', 'billing_doc_num' => '1002' ), array( 'id' => (int) $r['row_id'] ) );
line();
is_same( array( $had, 'done', '902' ), array( $ests(), doc_of( $r )['fb_state'], doc_of( $r )['fb_id'] ), 'one whose row is in the billing system already is recorded as that one' );

/* 4. what is an answer */

foreach ( array(
	'no connection'            => array( 'down', false ),
	'a server error'           => array( array( 503, '{}' ), false ),
	'too many requests'        => array( array( 429, '{}' ), false ),
	'a page in its place'      => array( array( 200, '<html>Down for maintenance</html>' ), false ),
	'a sign-in it refuses'     => array( array( 401, '{}' ), false ),
	'an answer'                => array( null, true ),
) as $what => $case ) {
	$site->later();
	ZDZ_Test_FB::$says = null === $case[0] ? array() : array( 'GET /users/clients' => $case[0] );
	is_same( $case[1], ZEST_Away::answers( ALEX ), $what . ': ' . ( $case[1] ? 'it answers' : 'it does not' ) );
}
away();
$site->later();
$n = count( ZDZ_Test_FB::$log );
make();
is_same( 1, count( ZDZ_Test_FB::$log ) - $n, 'one short question, and nothing else waits' );
$n = count( ZDZ_Test_FB::$log );
ZEST_Away::flush();
make();
is_same( $n, count( ZDZ_Test_FB::$log ), 'within the next minute it is not even asked' );
$site->later();
make();
is_same( $n + 1, count( ZDZ_Test_FB::$log ), 'after that, once more' );
back();
ZDZ_Test_FB::$says = array( 'POST /estimates' => array( 422, '{"response":{"errors":[{"errno":1002,"field":"lines","message":"no"}]}}' ) );
$r = make();
has( 'refused it (HTTP 422', $r['message'] ?? '', 'a plain "no" is an answer: the person is told, as ever' );
is_same( 'done', rec( $r )['state'], 'and the desk does not take it over' );
back();
line();

/* 5. sent, opened, approved */

$mails              = array();
ZEST_Desk::$mailer  = static function ( $to, $subject, $html, $headers ) use ( &$mails ) { $mails[] = array( $to, $subject, $html ); return true; };
away();
$r = make();
$a = ZEST_Approve::approve( row( $r ), ALEX );
is_same( array( true, 'Approved.' ), array( $a['ok'], $a['message'] ), 'approved in Estimates as on any day' );
$s = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, 'Sent to morgan@example.com.' ), array( $s['ok'], $s['message'] ), 'and sent' );
is_same( array( 1, 'morgan@example.com' ), array( count( $mails ), $mails[0][0] ), 'one email to the customer' );
has( $r['number'], $mails[0][1] . $mails[0][2], 'with the number the list shows' );
has( 'billing', strtolower( $mails[0][2] ), 'and no word about a billing system', false );
is_same( array( 'sent', true ), array( row( $r )['status'], '' !== (string) row( $r )['sent_at'] ), 'the row says so' );
has( 'It was sent a moment ago', ZEST_Approve::send( row( $r ), ALEX )['message'], 'a second press sends nothing' );
is_same( 1, count( $mails ), 'one press, one email' );
$visit = visitor( $r );
$page  = $visit( 'GET' );
is_same( 200, $page['status'], 'its customer opens it' );
has( 'Approve estimate', $page['body'], 'and may approve it' );
preg_match( '/name="v" value="(\d+)".*?name="pt" value="([^"]+)"/s', $page['body'], $m );
$zdz_cron = array();
$visit( 'POST', array( 'act' => 'approve', 'v' => $m[1] ?? '', 'pt' => $m[2] ?? '' ) );
is_same( true, '' !== doc_of( $r )['approved_at'], 'they approve it' );
is_same( true, in_array( array( ZEST_Away::ACCEPTED, array( (int) $r['row_id'] ) ), $zdz_cron, true ), 'the row learns it in the background' );
is_same( 'sent', row( $r )['status'], '(not in the customer\'s own request)' );
ZEST_Away::accepted( (int) $r['row_id'] );
is_same( array( 'accepted', 'desk' ), array( row( $r )['status'], row( $r )['accepted_source'] ), 'accepted, while the billing system is still away' );
back();
$out = line();
line();
$id = (int) row( $r )['billing_doc_id'];
is_same( array( true, 'accepted' ), array( $id > 0, row( $r )['status'] ), 'it gets there, and stays accepted' );
has( 'Earlier number: ' . $r['number'], ZDZ_Test_FB::$ests[ $id ]['notes'], 'there it says the number the customer has read' );
is_same( ZEST_Approve::approval_fp( ZEST_Billing_Doc::read( 'estimate', (string) $id ) ), row( $r )['approved_fp'], 'what was approved in Estimates is approved there too: nobody approves it again' );
// a salesperson cannot send one without a price
away();
$z = make( array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 0 ) ) ), CASEY );
ZEST_Approve::approve( row( $z ), CASEY );
is_same( 'no_price', ZEST_Approve::send( row( $z ), ALEX )['code'], 'one without a price is not sent by a salesperson, here as anywhere' );

/* 6. changed while it waits */

$change = static function ( array $r, int $price ) use ( $wpdb ): void {   // as every road that saves a change writes it
	$wpdb->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 3, 'unit_price' => $price ) ) ) ), array( 'id' => (int) $r['row_id'] ) );
	$GLOBALS['site']->later();
};
$r = make();
ZEST_Approve::approve( row( $r ), ALEX );
ZEST_Approve::send( row( $r ), ALEX );
$visit = visitor( $r );
$page  = $visit( 'GET' );
preg_match( '/name="v" value="(\d+)".*?name="pt" value="([^"]+)"/s', $page['body'], $m );
$change( $r, 400 );
$page = $visit( 'GET' );
has( 'is being updated', $page['body'], 'changed since it was sent: its customer is told it is being updated' );
has( 'Approve estimate', $page['body'], 'and cannot approve the older version', false );
$visit( 'POST', array( 'act' => 'approve', 'v' => $m[1], 'pt' => $m[2] ) );
is_same( '', doc_of( $r )['approved_at'], 'nor from a page that was open' );
has( 'changed after it was approved', ZEST_Approve::send( row( $r ), ALEX )['message'], 'nor is it sent before somebody approves the change' );
ZEST_Away::tend();
is_same( array( 120000, 2 ), array( doc_of( $r )['total_cents'], doc_of( $r )['version'] ), 'the document follows by itself' );
has( 'Approve estimate', $visit( 'GET' )['body'], 'and can be approved again as it is now' );
$change( $r, 500 );
$n = count( ZDZ_Test_FB::$log );
back();
line();
$id = (int) row( $r )['billing_doc_id'];
is_same( '1500.00', ZDZ_Test_FB::$ests[ $id ]['amount']['amount'] ?? '', 'the line sends it as it is now, never the older one' );
$site->later();
away();
// off the lists, and back
$r = make();
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'void' ), array( 'id' => (int) $r['row_id'] ) );
$site->later();
$had = $ests();
$old = rec( $r )['doc_id'];
back();
line();
is_same( array( $had, 'void', 'void' ), array( $ests(), $desk->docs[ $old ]['status'], rec( $r )['state'] ), 'taken off the lists: it does not go to the billing system' );
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'created' ), array( 'id' => (int) $r['row_id'] ) );
line();
is_same( array( $had + 1, true, true ), array( $ests(), $old !== rec( $r )['doc_id'], '' !== row( $r )['billing_doc_id'] ), 'put back: it goes, on a new document' );
// the desk's own Edit and Void leave it to Estimates
away();
$r    = make();
$site->later();
$GLOBALS['zdz_test_current_user'] = ALEX;
$inside = new ReflectionMethod( 'ZEST_Desk', 'ask_inside' );
$inside->setAccessible( true );
$no = $inside->invoke( null, array( 'ZEST_Desk', 'ajax_void' ), array( 'id' => rec( $r )['doc_id'] ) );
is_same( array( false, 'in_estimates' ), array( $no['ok'], $no['code'] ), 'the desk does not void it' );
$no = $inside->invoke( null, array( 'ZEST_Desk', 'ajax_save' ), array( 'id' => rec( $r )['doc_id'], 'customer' => json_encode( array( 'first' => 'Morgan', 'last' => 'Example' ) ), 'lines' => json_encode( array( array( 'name' => 'Widget', 'qty' => '1', 'rate' => '1' ) ) ) ) );
is_same( array( false, 'in_estimates' ), array( $no['ok'], $no['code'] ), 'nor change it' );
$got = $inside->invoke( null, array( 'ZEST_Desk', 'ajax_get' ), array( 'id' => rec( $r )['doc_id'] ) );
is_same( array( true, (int) $r['row_id'], false, false ), array( $got['ok'], $got['data']['doc']['est_row'], $got['data']['doc']['editable'], $got['data']['doc']['can_void'] ), 'and says which estimate it is' );

/* 7. a request that ends half way; a silent store */

$desk->down = true;
$r          = make();
is_same( array( true, 'saving' ), array( $r['ok'], rec( $r )['state'] ), 'neither answers: the estimate is saved all the same' );
has( 'It is saved here', $r['message'], 'and the person is told' );
$desk->down = false;
ZEST_Away::tend();
is_same( array( 'waits', $r['number'] ), array( rec( $r )['state'], doc_of( $r )['number'] ), 'the desk gets it by itself a little later, under the same number' );
$desk->lose = array( 'doc.create', 'doc.create' );
$had        = count( $desk->docs );
$r          = make();
ZEST_Away::tend();
is_same( array( $had + 1, 'waits' ), array( count( $desk->docs ), rec( $r )['state'] ), 'the store\'s answers are lost twice: one document all the same' );
$desk->lose = array( 'doc.update' );
$change( $r, 700 );
ZEST_Away::tend();
is_same( array( 210000, 2 ), array( doc_of( $r )['total_cents'], doc_of( $r )['version'] ), 'a change whose answer was lost is one change' );
// the save's own request died between the row and its first answer
back();
line();
$had = $ests();
$r   = make();
$wpdb->update( 'wp_zest_estimates', array( 'billing_doc_id' => '', 'billing_doc_num' => rec( $r )['number'], 'billing_cust_id' => '' ), array( 'id' => (int) $r['row_id'] ) );
ZDZ_Test_FB::$ests[ $had + 901 ]['po_number'] = rec( $r )['number'];
$wpdb->update( 'wp_zest_away', array( 'state' => 'saving', 'changed_at' => gmdate( 'Y-m-d H:i:s', time() - 600 ) ), array( 'row_id' => (int) $r['row_id'] ) );
line();
is_same( array( $had + 1, (string) ( $had + 901 ) ), array( $ests(), row( $r )['billing_doc_id'] ), 'a request that ended right after it was made there: found by its number, not made twice' );
$wpdb->fail = array( '/^INSERT INTO wp_zest_away/' );
$r          = make();
is_same( array( true, false, (string) ( $had + 902 ) ), array( $r['ok'], $r['local'], $r['id'] ), 'what cannot be noted goes the usual way' );
$wpdb->fail = array();

/* 8. its lead in the CRM */

$GLOBALS['zdz_test_options']['zest_crm_lead'] = array( 'estimates' => 1, 'desk' => 1 );
$site->crm()->leads = array();
foreach ( array( 'before the billing system has it' => true, 'after it' => false ) as $when => $first ) {
	away();
	$r = make( array( 'customer_email' => ( $first ? 'a' : 'b' ) . '@example.com', 'customer' => array( 'name' => 'Riley Example', 'email' => ( $first ? 'a' : 'b' ) . '@example.com', 'phone' => '555-555-0102' ), 'customer_name' => 'Riley Example' ) );
	$had = count( $site->crm()->leads );
	if ( $first ) {
		$site->leads_worked( 60, 60 );
		is_same( $had + 1, count( $site->crm()->leads ), "a lead made {$when}: it is made at once, whether the billing system answers or not" );
	}
	back();
	line();
	$site->leads_worked( 60, 60, 60 );
	is_same( $had + 1, count( $site->crm()->leads ), "a lead made {$when}: one" );
	$lead = (int) row( $r )['crm_lead_id'];
	is_same( true, $lead > 0, "a lead made {$when}: it is on the row" );
	has( row( $r )['billing_doc_num'], json_encode( $site->crm()->leads[ $lead ] ) . json_encode( $site->crm()->notes( $lead ) ), "a lead made {$when}: it knows the number the billing system gave" );
}

// measurements added later go on that very lead, by the number it was made under and by the one it gets
$map = $GLOBALS['zdz_test_filters']['zdz_crm_mappings'] ?? null;
$GLOBALS['zdz_test_filters']['zdz_crm_mappings'] = static function () { return array( 'custom_fields' => array( 'billing_document_number' => array( 'name' => 'Estimate number' ) ) ); };
away();
$site->later();
$r = make( array( 'customer_email' => 'm@example.com' ) );
is_same( 'lead_waits', ZEST_Measurements_Add::lead_for( row( $r ) )['code'] ?? '', 'measurements, while its lead is still being made: said, as on any day' );
$site->leads_worked( 60, 60 );
$lead = (int) row( $r )['crm_lead_id'];
$site->crm()->leads[ $lead ]['customFields']['Estimate number'] = $r['number'];
is_same( (string) $lead, ZEST_Measurements_Add::lead_for( row( $r ) )['lead']['id'] ?? '', 'they go on its lead though the billing system does not have the estimate yet' );
back();
line();
$site->crm()->leads[ $lead ]['customFields']['Estimate number'] = $r['number'];
is_same( (string) $lead, ZEST_Measurements_Add::lead_for( row( $r ) )['lead']['id'] ?? '', 'the billing system has given it a number the lead has not learned yet: still its lead' );
$site->crm()->leads[ $lead ]['customFields']['Estimate number'] = '4711';
is_same( 'other_estimate', ZEST_Measurements_Add::lead_for( row( $r ) )['code'] ?? '', 'a lead that names another estimate is never written to' );
unset( $GLOBALS['zdz_test_filters']['zdz_crm_mappings'], $site->crm()->leads[ $lead ]['customFields']['Estimate number'] );
if ( null !== $map ) {
	$GLOBALS['zdz_test_filters']['zdz_crm_mappings'] = $map;
}
$site->leads_worked( 60, 60, 60 );

/* 9. for nobody yet; without an email address */

away();
$r = make( array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 0 ) ), 'customer_email' => '', 'customer' => array( 'name' => 'Quinn Example', 'phone' => '555-555-0103', 'street' => '3 Third Street', 'zip' => '10003' ), 'customer_name' => 'Quinn Example' ), CASEY, array( 'initials' => '', 'parenthetical' => '', 'user_id' => 0, 'lead' => '77', 'contact' => '' ) );
is_same( array( true, array( 'uid' => 0 ), true ), array( $r['ok'], body_of( $r )['for'], body_of( $r )['est']['un'] ), 'an estimate from a lead that nobody has yet stays nobody\'s' );
back();
$had = array( $ests(), count( ZDZ_Test_FB::$clients ) );
ZDZ_Test_FB::$says = array( 'POST /users/clients' => 'lost' );
line();
back();
$out = line();
is_same( array( $had[0] + 1, $had[1] + 1, 0 ), array( $ests(), count( ZDZ_Test_FB::$clients ), $out['check'] ), 'it goes in all the same, for a customer without an email address, who is not made twice' );
is_same( array( '', '77' ), array( row( $r )['salesperson'], row( $r )['crm_lead_id'] ), 'still nobody\'s, still that lead\'s' );
away();
$r2 = make( array( 'line_items' => array(), 'customer_email' => '', 'customer' => array( 'name' => 'Quinn Example', 'phone' => '555-555-0199', 'street' => '9 Ninth Street', 'zip' => '10009' ), 'customer_name' => 'Quinn Example' ), CASEY );
back();
line();
is_same( array( $had[1] + 2, false ), array( count( ZDZ_Test_FB::$clients ), row( $r )['billing_cust_id'] === row( $r2 )['billing_cust_id'] ), 'the same name at another address is somebody else' );

/* 10. no billing system */

ZDZ_Test_FB::$on = false;
$site->later();
$mails = array();
$n     = count( ZDZ_Test_FB::$log );
$r     = make();
is_same( array( true, '', 'own', 'waits' ), array( $r['ok'], $r['message'] ?? '', rec( $r )['kind'], rec( $r )['state'] ), 'no billing system: made on the desk, for good' );
is_same( $r['number'], row( $r )['billing_doc_num'], 'under the desk\'s own number' );
$a = ZEST_Approve::approve( row( $r ), ALEX );
$s = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, true, 1 ), array( $a['ok'], $s['ok'], count( $mails ) ), 'approved and emailed: ' . $s['message'] );
foreach ( array( 'Approve' => $a['message'], 'Send' => $s['message'], 'the email' => wp_strip_all_tags( $mails[0][1] . ' ' . $mails[0][2] ) ) as $what => $words ) {
	no_word_of_it( $words, $what );
}
no_word_of_it( wp_strip_all_tags( visitor( $r )( 'GET' )['body'] ), 'the customer\'s page' );
$desk->docs[ rec( $r )['doc_id'] ]['approved_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
ZEST_Away::accepted( (int) $r['row_id'] );
is_same( 'accepted', row( $r )['status'], 'its customer\'s approval is on the row, with no billing system to pass it on' );
is_same( $n, count( ZDZ_Test_FB::$log ), 'nothing was asked of anybody' );
ZEST_Away::set( false );
$r = make();
is_same( array( 1, false ), array( preg_match( '/^EST-\d+$/', $r['number'] ), isset( $r['message'] ) ), 'with it off: kept in the app under the app\'s number, as ever' );
is_same( 'no_billing', ( ZEST_Approve::approve( row( $r ), ALEX ) && true ) ? ZEST_Approve::send( row( $r ), ALEX )['code'] : '', 'and it cannot be emailed from here' );
ZEST_Away::set( true );
$site->later();
$s = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, 1 ), array( $s['ok'], preg_match( '/^DESK-E-/', row( $r )['billing_doc_num'] ) ), 'turned on later, one from before can be emailed too: ' . $s['message'] );
ZDZ_Test_FB::$on = true;

/* 11. practice */

ZEST_Away::set( false );
$site->later();
ZEST_Away::practise( ALEX, true );
is_same( 0, ZEST_Away::practises( ALEX ), 'only an administrator can practise' );
ZEST_Away::practise( CASEY, true );
is_same( true, ZEST_Away::practises( CASEY ) > time() + 1700, 'for half an hour' );
$mark = ZEST_Terms_Note::test_mark();
$test = array( 'customer_name' => $mark . ' Morgan', 'customer' => array( 'name' => $mark . ' Morgan', 'email' => 'test@example.com' ), 'customer_email' => 'test@example.com' );
$had  = $ests();
$r    = make( $test, CASEY );
is_same( array( $had, 'waits' ), array( $ests(), rec( $r )['state'] ?? '' ), 'a test customer\'s estimate goes to the desk, though the billing system answers' );
$r2 = make( array(), CASEY );
is_same( array( $had + 1, false ), array( $ests(), $r2['local'] ), 'anybody else\'s goes the usual way' );
$r3 = make( $test, SAM );
is_same( false, $r3['local'], 'and so does everybody else\'s work' );
ZEST_Away::practise( CASEY, false );
is_same( 0, ZEST_Away::practises( CASEY ), 'it can be ended' );
line();
is_same( true, '' !== row( $r )['billing_doc_id'], 'what was practised goes to the billing system by itself, so that part is seen too' );

/* 12. asked for by its old number; taken off the lists while an answer is missing */

ZEST_Away::set( true );
back();
away();
$site->later();
$r   = make();
$old = $r['number'];
is_same( (int) $r['row_id'], (int) ( ZEST_Access::row_by_number( strtolower( $old ) )['id'] ?? 0 ), 'found by the number its customer read' );
is_same( 'mine', ZEST_Put_Lines::named( $old, ALEX )['state'], 'prices can be put on it by that number' );
back();
line();
is_same( array( true, (int) $r['row_id'] ), array( $old !== row( $r )['billing_doc_num'], (int) ( ZEST_Access::row_by_number( '#' . $old )['id'] ?? 0 ) ), 'and still, once the billing system has given it another' );
away();
$site->later();
by_hand( $r, array( array( 'type' => 'qty', 'line' => 1, 'to' => '9' ) ) );
is_same( (int) $r['row_id'], (int) ( ZEST_Access::row_by_number( $old )['id'] ?? 0 ), 'and when it is changed in the next outage' );
back();
line();

ZDZ_Test_FB::$says = array( 'POST /estimates' => 'lost' );
$r   = make();
$had = $ests();
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'void' ), array( 'id' => (int) $r['row_id'] ) );
$site->later();
ZDZ_Test_FB::$says = array( 'GET /estimates' => 'down' );
ZEST_Away::tend();
is_same( 'waits', rec( $r )['state'], 'whether the billing system has it is not known: it is not made void yet' );
back();
ZEST_Away::tend();
is_same( array( $had, 'void', true ), array( $ests(), rec( $r )['state'], '' !== row( $r )['billing_doc_id'] ), 'it has: the row knows its number, and nothing is made' );
ZDZ_Test_FB::$says = array( 'POST /estimates' => array( 503, 'busy' ) );
$r = make();
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'void' ), array( 'id' => (int) $r['row_id'] ) );
back();
line();
is_same( array( $had, 'void', '' ), array( $ests(), rec( $r )['state'], row( $r )['billing_doc_id'] ), 'it has not: void, and never made there' );

// an address that was typed wrong: whoever has it does not read on
away();
$site->later();
$r = make( array( 'customer_email' => 'wrong@example.com', 'customer' => array( 'name' => 'Riley Example', 'email' => 'wrong@example.com' ) ) );
$GLOBALS['zdz_test_current_user'] = ALEX;
ZEST_Approve::approve( row( $r ), ALEX );
is_same( 'ok', ZEST_Approve::send( row( $r ), ALEX )['code'], 'sent' );
$wrong = visitor( $r );
$to    = static function ( array $page ): bool { return false !== strpos( $page['body'], 'Widget' ); };
is_same( true, $to( $wrong( 'GET' ) ), 'emailed: the link opens it' );
ZEST_Sheet_Customer::save( row( $r ), ALEX, array( 'email' => 'right@example.com' ), true );
$site->later();
$desk->docs[ rec( $r )['doc_id'] ]['emailed_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 120 );
ZEST_Approve::approve( row( $r ), ALEX );
is_same( 'Sent again to right@example.com.', ZEST_Approve::send( row( $r ), ALEX )['message'], 'sent again' );
is_same( array( false, true ), array( $to( $wrong( 'GET' ) ), $to( visitor( $r )( 'GET' ) ) ), 'the address is corrected: the old link is dead, the new email has one of its own' );
back();
line();

/* 13. without a price */

away();
$site->later();
$r = make( array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 0 ) ), 'zero_ok' => true ), CASEY, array( 'initials' => 'AA', 'parenthetical' => '', 'user_id' => ALEX ) );
is_same( 'no_price', ZEST_Approve::send( row( $r ), ALEX )['code'], 'one without a price is not emailed by a salesperson, on such a day neither' );
back();
line();

/* 14. the business's own lines */

$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'rounding' => array( 'price' => array( 'increment' => 10 ) ), 'estimate' => array( 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'only_if' => 'has_priced_line' ), array( 'text' => 'Built to last' ) ) ) );
ZDZ_Doc_Conventions::flush();
$on   = static function ( array $res ): array {   // on the row, on the desk's document
	ZEST_Away::follow( (int) $res['row_id'], ALEX );
	return array( array_column( (array) json_decode( (string) row( $res )['items_json'], true ), 'unit_price', 'description' ), array_map( static function ( $c ) { return $c / 100; }, array_column( body_of( $res )['lines'], 'rate_cents', 'name' ) ) );
};
$both = static function ( array $lines ): array { return array( $lines, $lines ); };
$long = array( 'Widget' => 300, 'Fitting' => 40, 'Delivery' => 45, 'Built to last' => 0 );
away();
$site->later();
$r = make();
$q = make();
is_same( json_encode( $both( $long ) ), json_encode( $on( $r ) ), 'made: a priced one and one without a price, in both' );
is_same( true, in_words( $r, static function ( $l ) { unset( $l[2] ); return array_values( $l ); } )['ok'], 'taken off in words' );
$short = array_diff_key( $long, array( 'Delivery' => 1 ) );
is_same( json_encode( $both( $short ) ), json_encode( $on( $r ) ), 'it is off both, and does not come back' );
is_same( 96000, doc_of( $r )['total_cents'], 'and so says the total' );
back();
line();
is_same( array( array( 'Widget 3 x 300.00', 'Fitting 1.5 x 40.00', 'Built to last 1 x 0.00' ), array( 'Widget 3 x 300.00', 'Fitting 1.5 x 40.00', 'Delivery 1 x 45.00', 'Built to last 1 x 0.00' ) ), array( lines_there( $r ), lines_there( $q ) ), 'and that is what the billing system gets' );
away();
$site->later();
$r = make( array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 3, 'unit_price' => 0 ), array( 'description' => 'Fitting', 'quantity' => 1.5, 'unit_price' => 0 ) ), 'zero_ok' => true ), CASEY, array( 'initials' => 'AA', 'parenthetical' => '', 'user_id' => ALEX ) );
is_same( json_encode( $both( array( 'Widget' => 0, 'Fitting' => 0, 'Built to last' => 0 ) ) ), json_encode( $on( $r ) ), 'one that waits for its prices has no priced line of the business' );
is_same( true, in_words( $r, static function ( $l ) { $l[0]['unit_price'] = 300; $l[1]['unit_price'] = 40; return $l; }, CASEY )['ok'], 'it gets its first prices' );
is_same( json_encode( $both( $long ) ), json_encode( $on( $r ) ), 'and that line with them, in both' );
back();
line();
is_same( array( 'Widget 3 x 300.00', 'Fitting 1.5 x 40.00', 'Delivery 1 x 45.00', 'Built to last 1 x 0.00' ), lines_there( $r ), 'and in the billing system' );
$GLOBALS['zdz_test_options']['zest_desk_mode'] = 'on';
ZEST_Away::set( false );
away();
$r = make();   // kept here only
is_same( true, in_words( $r, static function ( $l ) { unset( $l[2] ); return array_values( $l ); } )['ok'], 'one that is kept here until somebody approves it' );
back();
ZEST_Dashboard::to_billing( row( $r ), ALEX );
is_same( array( 'Widget 3 x 300.00', 'Fitting 1.5 x 40.00', 'Built to last 1 x 0.00' ), lines_there( $r ), 'goes there without it as well' );
/** One from before these lines stood on the row: only its paper has them. */
$older = static function ( array $r ) use ( $wpdb ): array {
	$wpdb->update( 'wp_zest_estimates', array( 'items_json' => wp_json_encode( array_slice( json_decode( (string) row( $r )['items_json'], true ), 0, 2 ) ), 'item_count' => 2, 'house_lines' => 0 ), array( 'id' => (int) $r['row_id'] ) );
	return $r;
};
$whole = array( 'Widget 3 x 300.00', 'Fitting 1.5 x 40.00', 'Delivery 1 x 45.00', 'Built to last 1 x 0.00' );
$have  = static function ( array $r ): array { return array_column( json_decode( (string) row( $r )['items_json'], true ), 'description' ); };
$all   = array( 'Widget', 'Fitting', 'Delivery', 'Built to last' );
away();
$r = $older( make() );
back();
$to = ZEST_Dashboard::to_billing( row( $r ), ALEX );
is_same( array( true, '', $all ), array( $to['look'] ?? false, row( $r )['billing_doc_id'], $have( $r ) ), 'a row from before it had these lines gets them first, and the person looks at it: ' . $to['message'] );
ZEST_Dashboard::to_billing( row( $r ), ALEX );
is_same( $whole, lines_there( $r ), 'then it goes there with them' );

ZEST_Away::set( true );   // the same with the Document desk behind it
$GLOBALS['zdz_test_current_user'] = ALEX;
away();
$site->later();
$r    = $older( make() );
$body = array_column( body_of( $r )['lines'], 'name' );
is_same( array( $all, array( 'Widget', 'Fitting' ) ), array( $body, $have( $r ) ), 'its paper on the desk has them, its row has not' );
list( $doc ) = ZEST_Deposit_Check::doc_for( row( $r ) );
is_same( array( $all, 1005.0 ), array( $have( $r ), ZEST_Doc_Renderer::row_total( row( $r ) ) ), 'whoever opens it finds what its paper has' );
is_same( true, ZEST_Away::follow( (int) $r['row_id'], ALEX ) && 100500 === (int) doc_of( $r )['total_cents'], 'and the paper stays as it was' );
$r = $older( make() );
$c = in_words( $r, static function ( $l ) { $l[1]['quantity'] = 2; return $l; } );
is_same( array( true, $all, 1025.0, 102500 ), array( $c['ok'], $have( $r ), ZEST_Doc_Renderer::row_total( row( $r ) ), (int) ( ZEST_Away::follow( (int) $r['row_id'], ALEX ) ? doc_of( $r )['total_cents'] : 0 ) ), 'changed in words: the row and its paper come to the same' );
back();
line();

ZDZ_Test_FB::$on = false;   // neither a billing system nor the desk: made, and later the desk is turned on
ZEST_Away::set( false );
is_same( $all, $have( make() ), 'made with neither: they are on it all the same' );
$r = $older( make() );   // an older version made it
is_same( array( 'Widget', 'Fitting' ), $have( $r ), 'one that an older version made then has none' );
$ok = ZEST_Approve::approve( row( $r ), ALEX, array( 'language_ok' => 'yes' ) );
is_same( array( false, 'moved', $all ), array( $ok['ok'], $ok['code'], $have( $r ) ), 'they come on before it is approved, and the person looks at it again: ' . $ok['message'] );
$older( $r );   // approved by the older version already
$wpdb->update( 'wp_zest_estimates', array( 'house_lines' => 1 ), array( 'id' => (int) $r['row_id'] ) );
$ok = ZEST_Approve::approve( row( $r ), ALEX, array( 'language_ok' => 'yes' ) );
$wpdb->update( 'wp_zest_estimates', array( 'house_lines' => 0 ), array( 'id' => (int) $r['row_id'] ) );
ZEST_Away::set( true );
ZEST_Away::flush();
$out = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, false, 'moved', $all ), array( $ok['ok'], $out['ok'], $out['code'], $have( $r ) ), 'approved before that: it is not sent with lines nobody saw: ' . $out['message'] );
$ok  = ZEST_Approve::approve( row( $r ), ALEX, array( 'language_ok' => 'yes' ) );
$out = ZEST_Approve::send( row( $r ), ALEX );
is_same( array( true, true, $all, 100500 ), array( $ok['ok'], $out['ok'], array_column( body_of( $r )['lines'], 'name' ), (int) doc_of( $r )['total_cents'] ), 'approved once more, it goes out as the person saw it: ' . $out['message'] );
ZDZ_Test_FB::$on = true;
ZEST_Away::set( false );

done();
