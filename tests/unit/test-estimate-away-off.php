<?php
/**
 * With "Estimates while the billing system does not answer" off, as it ships, nothing about the money changes: the same day
 * in Estimates and on the Document desk sends the billing system and the CRM the very same requests, word for word, in the
 * same order. They are kept in support/estimate-requests.txt, one on a line; days are written {day}.
 *
 * The day: estimates made, read, changed by hand and in words, priced, approved, sent, marked accepted, a customer corrected;
 * the same while the billing system is away, is slow, answers with a page, or refuses; then a run of the desk's line.
 *
 * When something is to go out differently on purpose: php tests/unit/test-estimate-away-off.php --list, and read the
 * difference before it goes in the file.
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-away-off.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/estimate-away-bed.php';
$desk              = $site->store();
$mails             = 0;
ZEST_Desk::$mailer = static function () use ( &$mails ) { $mails++; return true; };
$GLOBALS['zdz_test_options']['zest_crm_lead'] = array( 'estimates' => 1, 'desk' => 1 );
$site->copies();
ZEST_Desk_Catchup::set( true );

$went = array();
/** What was asked since the last time, under a name. */
$note = static function ( string $what ) use ( &$went, $site ): void {
	static $fb = 0, $crm = 0;
	$out = array();
	foreach ( array_slice( ZDZ_Test_FB::$log, $fb ) as $r ) {
		$out[] = $r[0] . ' ' . $r[1] . ( $r[2] ? ' ' . json_encode( $r[2], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '' ) . ( $r[3] ? ' ' . json_encode( $r[3], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '' );
	}
	foreach ( array_slice( $site->crm()->calls, $crm ) as $c ) {
		$out[] = 'CRM ' . $c[0] . ' ' . json_encode( $c[1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	$fb   = count( ZDZ_Test_FB::$log );
	$crm  = count( $site->crm()->calls );
	$went = array_merge( $went, array( '# ' . $what ), $out );
};
$qty   = static function ( int $line, string $to ): array { return array( array( 'type' => 'qty', 'line' => $line, 'to' => $to ) ); };
$who   = static function ( string $mail, string $name = 'Riley Example' ): array { return array( 'customer_email' => $mail, 'customer_name' => $name, 'customer' => array( 'name' => $name, 'email' => $mail, 'phone' => '555-555-0110', 'street' => '7 Oak Street', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '10001' ) ); };
/** Each of the ways in which it does not answer as it should. */
$bad   = array(
	'away'      => 'down',
	'slow'      => 'lost',
	'busy'      => array( 503, 'busy' ),
	'a page'    => array( 200, '<html>Back soon</html>' ),
	'signed out' => array( 401, '{}' ),
	'refused'   => array( 422, '{"response":{"errors":[{"errno":1001,"field":"lines","message":"no"}]}}' ),
);
$every = static function ( callable $f ) use ( $bad ): void {
	foreach ( $bad as $name => $how ) {
		$f( $name, $how );
		back();
	}
};
$quietly = static function ( callable $f ) { try { return $f(); } catch ( \Throwable $e ) { return null; } };

/* a good day */

$r = make( $who( 'a@example.com' ) );
$note( 'made' );
ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] );
ZEST_Deposit_Check::doc_for( row( $r ) );
$note( 'opened' );
by_hand( $r, $qty( 1, '4' ), array( 'notes' => array( 'was' => "Thank you.\nSubmitted by: AA", 'to' => "Thank you.\nRing twice.\nSubmitted by: AA" ) ) );
$note( 'changed by hand' );
in_words( $r, static function ( $l ) { $l[] = array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 12.345 ); return $l; } );
$note( 'changed in words' );
$GLOBALS['zdz_test_current_user'] = ALEX;
ZEST_Approve::approve( row( $r ), ALEX );
ZEST_Approve::send( row( $r ), ALEX );
$note( 'approved and sent' );
ZEST_Sheet_Customer::save( row( $r ), ALEX, array( 'phone' => '555-555-0111', 'street' => '9 Elm Street' ), false );
ZEST_Sheet_Customer::save( row( $r ), ALEX, array( 'email' => 'a2@example.com' ), true );
$note( 'its customer corrected' );
ZEST_Accept_Record::mark( row( $r ), ALEX );
$note( 'marked accepted' );
$z = make( $who( 'z@example.com' ) + array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 0 ) ), 'zero_ok' => true ), CASEY );
$GLOBALS['zdz_test_current_user'] = CASEY;
ZEST_Put_Lines::put( row( $z ), array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 2, 'unit_price' => 150 ) ), 'notes' => 'By the door.', 'customer' => array() ), CASEY, false );
$note( 'one without prices, and prices put on it' );
$cid = (int) row( $z )['billing_cust_id'];
unset( ZDZ_Test_FB::$clients[ $cid ]['email'] );
make( $who( 'typed@example.com' ) + array( 'billing_cust_id' => (string) $cid ), CASEY );
$note( 'a customer picked who has no email address there' );
$site->leads_worked( 60, 60, 60 );
$note( 'the leads' );

/* days on which it does not answer as it should */

$every( static function ( string $name, $how ) use ( $note, $who, $site, $quietly ) {
	foreach ( array( 'GET /users', 'POST /users', 'POST /estimates', 'PUT /estimates' ) as $n => $at ) {
		$mail              = 'm' . $n . crc32( $name ) . '@example.com';
		ZDZ_Test_FB::$says = array( $at => $how );
		$r                 = make( $who( $mail ) );
		$note( "made; $name at $at" );
		$site->later();
		$GLOBALS['zdz_test_current_user'] = ALEX;
		$quietly( static function () use ( $r ) { ZEST_Approve::approve( row( $r ), ALEX ); ZEST_Approve::send( row( $r ), ALEX ); } );
		$note( "approved and sent while it is so" );
		back();
		$quietly( static function () use ( $r ) { ZEST_Approve::approve( row( $r ), ALEX ); ZEST_Approve::send( row( $r ), ALEX ); } );
		$note( 'and again when it answers' );
	}
} );
$every( static function ( string $name, $how ) use ( $note, $who, $qty, $site ) {
	$r = make( $who( 'c' . crc32( $name ) . '@example.com' ) );
	foreach ( array( 'GET /estimates', 'PUT /estimates', 'PUT /users', 'GET /users' ) as $at ) {
		ZDZ_Test_FB::$says = array( $at => $how );
		$site->later();
		by_hand( $r, $qty( 1, '5' ) );
		ZEST_Sheet_Customer::save( row( $r ), ALEX, array( 'phone' => '555-555-01' . ( 20 + strlen( $at . $name ) ) ), false );
		$note( "changed; $name at $at" );
	}
	ZDZ_Test_FB::$says = array( 'GET /estimates' => $how );
	ZEST_Accept_Record::mark( row( $r ), ALEX );
	$note( "marked accepted; $name" );
} );
$site->leads_worked( 60, 60, 60 );
$note( 'the leads' );

/* what is typed on the desk, and its line */

$typed = static function ( string $number, string $kind, string $mail ) use ( $desk ): string {
	$body = array(
		'v' => 1, 'kind' => $kind, 'number' => $number, 'issued' => gmdate( 'Y-m-d' ), 'customer' => array( 'name' => 'Quinn Example', 'first' => 'Quinn', 'last' => 'Example', 'company' => '', 'email' => $mail, 'phone' => '555-555-0130', 'street' => '3 Ash Lane', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '10001' ),
		'lines' => array( array( 'name' => 'Lamps', 'description' => 'Two', 'qty' => '2', 'rate_cents' => 12500 ) ), 'notes' => 'Ring the bell', 'terms' => 'Due upon completion', 'reference' => 'Q-' . $kind, 'made_by' => array( 'id' => ALEX, 'name' => 'Alex' ), 'for' => array( 'uid' => ALEX ),
	);
	return (string) ZEST_Docs_Gate::call( 'doc.create', array( 'kind' => $kind, 'number' => $number, 'total_cents' => 25000, 'label' => ZEST_Docs_Gate::seal( array( 'customer' => 'Quinn Example' ) ), 'body' => ZEST_Docs_Gate::seal( $body ), 'created_by' => ALEX ) )['result']['id'];
};
$typed( 'DESK-E-0105-AAAA', 'estimate', 'q1@example.com' );
$typed( 'DESK-E-0105-BBBB', 'estimate', 'a@example.com' );
line();
$note( 'two estimates typed on the desk, and its line' );
foreach ( $bad as $name => $how ) {
	$n                 = array_search( $name, array_keys( $bad ), true );
	$id                = $typed( 'DESK-E-0105-CCC' . 'ABCDEF'[ $n ], 'estimate', 'q-' . $n . '@example.com' );
	ZDZ_Test_FB::$says = array( 'POST /estimates' => $how );
	line();
	line();
	$note( "one more; $name" );
	is_same( 'refused' === $name || in_array( $name, array( 'slow', 'busy', 'a page' ), true ) ? 'check' : 'waiting', $desk->docs[ $id ]['fb_state'], "with it off, a person looks at one without a clear answer, as ever ($name)" );
	back();
	line();
	$note( 'and when it answers' );
}

/* the same, word for word */

$day  = gmdate( 'Y-m-d' );
$went = array_map( static function ( $l ) use ( $day ) { return str_replace( array( $day, gmdate( 'Y-m-d', time() + 86400 ), gmdate( 'n/j/Y' ), date( 'F j, Y' ) ), '{day}', (string) preg_replace( '/\d{1,2}:\d{2}(:\d{2})?( ?[AP]M)?/', '{time}', $l ) ); }, $went );
$file = __DIR__ . '/support/estimate-requests.txt';
if ( in_array( '--list', (array) ( $argv ?? array() ), true ) ) {
	echo implode( "\n", $went ) . "\n";
	exit;
}
$want = file( $file, FILE_IGNORE_NEW_LINES );
foreach ( $want as $i => $line ) {
	if ( $line !== ( $went[ $i ] ?? null ) ) {
		is_same( $line, $went[ $i ] ?? null, 'request ' . ( $i + 1 ) . ' is what it was' );
		break;
	}
}
is_same( count( $want ), count( $went ), 'as many requests' );
is_same( true, count( $want ) > 300, 'a whole day of them' );
is_same( array( false, array(), 0 ), array( ZEST_Away::on(), $wpdb->get_results( 'SELECT * FROM wp_zest_away', ARRAY_A ), $desk->asked( 'fb.retry' ) ), 'and nothing was noted anywhere for it' );
is_same( array( false, false, false ), array( get_option( 'zest_later' ), get_option( 'zest_later_c' ), get_option( 'zest_away_clients' ) ), 'nor kept for later' );

done();
