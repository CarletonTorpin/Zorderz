<?php
/**
 * An estimate made in Estimates, and a change to one, on their way to the billing system: the app's own classes and the
 * platform's own FreshBooks client, down to the HTTP request. FreshBooks is kept in memory, and refuses an estimate
 * without a customer or a date, as it documents.
 *
 *   1. it gets the customer (found by email, else made), the date, the lines, the notes and the reference
 *   2. when it does not, the estimate is kept in the app and the person is told; approving it tries again, and one whose
 *      answer was lost is found, never made twice
 *   3. two people who save at the same moment get two numbers
 *   4. a change through the app keeps what the office added there: taxes, a line, words in the notes, the date
 *   5. a customer who is new there is told of once, for the person who won them
 *   6. an estimate that is approved gets its agreement, and the agreement's link, in one go
 *   7. a business that lists its taxes: each line goes with its own, both sides come to the same, and a new line gets one
 *   8. what the business says about how an estimate is made: sizes for the team only, a job at one price, usual terms, a phone
 *      number, an estimate without prices, and the line that says where the job is
 *   9. one without a price that somebody made there by hand: an administrator is asked whether a reading is for it
 *  10. a change leaves every other line as it is, whatever it looks like there: its tax, half pieces, a line without a name;
 *      what nobody can tell is said, and administrators get a notice; two thousand made-up estimates
 *  11. a business that rounds its prices: what the screen shows is what this app and the billing system get
 *
 * Standalone (its own PHP process): it answers WordPress' HTTP requests itself. Nothing leaves this process.
 * Run: php tests/unit/test-estimate-billing.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

require __DIR__ . '/support/estimate-billing-world.php';
require __DIR__ . '/../bootstrap-unit.php';
$zdz_log = tempnam( sys_get_temp_dir(), 'bill' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $zdz_log );
class_alias( 'stdClass', 'PHPUnit\Framework\TestCase' );   // the shared set-up is written as a test's
require __DIR__ . '/support/estimate-book-stubs.php';
require __DIR__ . '/support/desk-lead-stubs.php';
$zdz_root = dirname( __DIR__, 2 );
$zdz_est  = $zdz_root . '/zorderz-apps/apps/estimate/includes/';
foreach ( array( 'core-freshbooks', 'doc-guard', 'doc-preservation' ) as $zdz_f ) {
	require_once $zdz_root . '/zorderz/inc/class-zdz-' . $zdz_f . '.php';
}
foreach ( array( 'interface-zest-ai-provider', 'interface-zest-desk-billing', 'class-zest-desk-billing-freshbooks', 'class-zest-poe-client', 'class-zest-router-client', 'class-zest-engine', 'class-zest-followup-ajax', 'class-zest-rows-note', 'class-zest-dashboard', 'class-zest-approve', 'class-zest-put-lines' ) as $zdz_f ) {
	require_once $zdz_est . $zdz_f . '.php';
}

/** The model that works out a change: what the test says it answers. */
final class ZDZ_Test_Bill_Model implements ZEST_AI_Provider {
	/** @var callable the lines it is shown => the lines it answers */
	public static $does;
	public static $saw = array();
	public function is_configured(): bool { return true; }
	public function complete( array $messages, array $opts = array() ): array {
		self::$saw = json_decode( $messages[1]['content'], true )['existing_line_items'];
		return array( 'ok' => true, 'text' => json_encode( array( 'line_items' => call_user_func( self::$does, self::$saw ) ) ), 'error' => '' );
	}
	public function parse_json( string $text ) { return json_decode( $text, true ); }
}

/* ── the checks ───────────────────────────────────────────────────────────── */

$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want, JSON_UNESCAPED_UNICODE ) . "\n     got      " . json_encode( $got, JSON_UNESCAPED_UNICODE );
	}
}
function has( string $needle, string $hay, string $what, bool $want = true ): void { is_same( $want, false !== strpos( $hay, $needle ), $what . ' [' . $needle . ']' . ( $want ? ' in "' . $hay . '"' : '' ) ); }

$site = new class() extends ZDZ_Test_DeskOld_LeadCase {
	public function start(): void {
		$this->setUp();
		$this->catalog( array( 'sample-widget' => 'Widget' ) );
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'provenance_line' => array( 'enabled' => true ) ) );
		ZDZ_Doc_Conventions::flush();
	}
	public function db(): ZDZ_Test_DeskOld_DB { return $this->db; }
	public function row( int $id ): array { return (array) $this->db->one( 'wp_zest_estimates', 'id', $id ); }
	public function history(): void { $this->db->table( ( new ReflectionMethod( ZDZ_Test_DeskOld_Case::class, 'create_of' ) )->getClosure()( 'zorderz-apps/apps/estimate/includes/class-zest-db.php', '{$changes}', 'wp_zest_line_changes' ) ); }
};
$site->start();
const ALEX = 81;   // sales, AA
const CASEY = 85;  // the administrator tier
$engine = new ReflectionProperty( 'ZEST_Dashboard', 'engine' );
$engine->setAccessible( true );
$engine->setValue( null, new ZEST_Estimate_Engine( new ZDZ_Test_Bill_Model() ) );

function make( array $over = array(), int $uid = ALEX ): array {
	return ZEST_Dashboard::create_core( $over + array(
		'customer'       => array( 'first_name' => 'Morgan', 'last_name' => 'Example', 'email' => 'morgan@example.com', 'phone' => '555-555-0101', 'street' => '1 First Street', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '10001' ),
		'customer_email' => 'morgan@example.com',
		'customer_name'  => 'Morgan Example',
		'line_items'     => array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 3, 'unit_price' => 300 ), array( 'description' => 'Fitting', 'quantity' => 1.5, 'unit_price' => 40 ) ),
		'notes'          => 'Thank you.',
		'reference'      => 'LAMP-7',
	), $uid );
}
function row( array $res ): array { return $GLOBALS['site']->row( (int) $res['row_id'] ); }
function sent(): array { $p = ZDZ_Test_FB::asked( 'POST /estimates' ); return end( $p )[3]['estimate']; }

/* 1. a new estimate, all of it */

$a = make();
is_same( array( true, '1001', '901', false, false ), array( $a['ok'], $a['number'], $a['id'], $a['local'], isset( $a['message'] ) ), 'made in the billing system, with its number' );
$e = sent();
is_same( array( 71, gmdate( 'Y-m-d' ), 'USD' ), array( $e['customerid'], $e['create_date'], $e['currency_code'] ), 'its customer, its date, its currency' );
is_same( array( array( 'Widget', 'white', '3', '300.00' ), array( 'Fitting', '', '1.5', '40.00' ) ), array_map( static function ( $l ) { return array( $l['name'], $l['description'], $l['qty'], $l['unit_cost']['amount'] ); }, $e['lines'] ), 'its lines and prices' );
is_same( array(), array_intersect( array( 'customer', 'customer_email', 'customer_name', 'line_items', 'reference' ), array_keys( $e ) ), 'and none of the app\'s own names' );
is_same( '960.00', ZDZ_Test_FB::$ests[901]['amount']['amount'], 'it comes to the same there' );
is_same( "Thank you.\nPrepared by: AA", $e['notes'], 'the notes, whole, and who made it' );
is_same( array( 'Morgan', 'Example', 'morgan@example.com', '555-555-0101', '1 First Street', 'Springfield', 'NY', '10001' ), array_values( array_intersect_key( ZDZ_Test_FB::$clients[71], array_flip( array( 'fname', 'lname', 'email', 'mob_phone', 'p_street', 'p_city', 'p_province', 'p_code' ) ) ) ), 'the customer it did not know was made' );
is_same( 'EST-0001', $e['po_number'], 'it was sent under the app\'s own number' );
is_same( array( 'LAMP-7', gmdate( 'Y-m-d' ) ), array( ZDZ_Test_FB::$ests[901]['po_number'], ZDZ_Test_FB::$ests[901]['create_date'] ), 'and carries its reference now, on the same day' );
is_same( array( '901', '1001', '71' ), array( row( $a )['billing_doc_id'], row( $a )['billing_doc_num'], row( $a )['billing_cust_id'] ), 'the app\'s row knows all three' );
$b = make( array( 'reference' => '' ) );
is_same( array( '1002', 1, 71 ), array( $b['number'], count( ZDZ_Test_FB::$clients ), sent()['customerid'] ), 'the next one finds the customer by the email address' );
is_same( '', ZDZ_Test_FB::$ests[902]['po_number'], 'without a reference the field is empty in the end' );
ZDZ_Test_FB::$clients[72] = array( 'id' => 72, 'email' => 'other@example.com', 'vis_state' => 0 );
$c = make( array( 'billing_cust_id' => '72' ) );
is_same( 71, sent()['customerid'], 'a customer nobody showed this person is not taken from the request: by email' );
ZEST_Picked::remember( ALEX, array( array( 'id' => '72' ) ) );
$c = make( array( 'billing_cust_id' => '72' ) );
is_same( 72, sent()['customerid'], 'a customer who was picked is the one' );
ZDZ_Test_FB::$clients[72]['vis_state'] = 1;
make( array( 'billing_cust_id' => '72' ) );
is_same( 71, sent()['customerid'], 'unless deleted there: then by email' );
is_same( array( array( ALEX, array( 'client_id' => '71', 'source' => 'estimate-creator' ) ) ), told( 'zdz_client_created' ), 'five estimates, one new customer, told of once; and a listener that fails is not the estimate\'s fault' );
is_same( array_fill( 0, 5, array( 'source' => 'dashboard', 'created_by' => ALEX ) ), array_column( told( 'zest_estimate_saved' ), 1 ), 'each estimate says who made it, and that it was made here' );
ZEST_DB::tell_made( 5, array( 'source' => 'dashboard', 'created_by' => ALEX ) );
ZEST_DB::tell_made( 6, array( 'source' => 'import', 'created_by' => ALEX ) );
ZEST_DB::tell_made( 7, array( 'source' => 'desk', 'created_by' => ALEX ) );
is_same( array( array( ALEX, array( 'estimate_id' => 5 ) ) ), told( 'zdz_estimate_created' ), 'one made here counts for its maker; one read in does not' );

/* 2. it does not get there */

function kept( array $says, string $why, int $made = 0, string $say = '' ): array {
	$had = count( ZDZ_Test_FB::$ests );
	ZDZ_Test_FB::$says = $says;
	$r = make( array( 'customer_email' => 'jordan@example.com', 'customer' => array( 'name' => 'Jordan Example', 'email' => 'jordan@example.com' ), 'customer_name' => 'Jordan Example' ) );
	ZDZ_Test_FB::$says = array();
	$row = row( $r );
	is_same( array( true, true, '', $row['billing_doc_num'], 'created' ), array( $r['ok'], $r['local'], $r['id'], $r['number'], $row['status'] ), "{$say}: kept in the app" );
	is_same( 1, preg_match( '/^EST-\d{4,}$/', $r['number'] ), "{$say}: under a number of the app's own" );
	has( 'Estimate #' . $r['number'] . ' is saved here, but it is not in the billing system.', $r['message'] ?? '', "{$say}: the person is told" );
	has( $why, $r['message'] ?? '', "{$say}: and why" );
	has( 'Morgan', $r['message'] ?? '', "{$say}: in codes, never the billing system's sentence", false );
	is_same( $had + $made, count( ZDZ_Test_FB::$ests ), "{$say}: made there" );
	return $r;
}
$down = kept( array( 'GET /users/clients' => 'down' ), 'did not answer', 0, 'the customer search is down' );
is_same( 0, count( array_filter( ZDZ_Test_FB::$clients, static function ( $c ) { return 'jordan@example.com' === $c['email']; } ) ), 'no customer is made on a search that did not answer' );
kept( array( 'POST /users/clients' => array( 422, '{"response":{"errors":[{"errno":1004,"field":"email","message":"Morgan"}]}}' ) ), 'refused it (HTTP 422, errno 1004, field email)', 0, 'the customer is refused' );
kept( array( 'POST /estimates' => array( 422, '{"response":{"errors":[{"errno":1002,"field":"lines","message":"Morgan"}]}}' ) ), 'refused it (HTTP 422, errno 1002, field lines)', 0, 'the estimate is refused' );
kept( array( 'POST /estimates' => 'down' ), 'did not answer', 0, 'the line is cut before it goes' );
$lost = kept( array( 'POST /estimates' => 'lost' ), 'may be there already: look for EST-', 1, 'its answer is lost' );

$n = count( ZDZ_Test_FB::$ests );
ZDZ_Test_FB::$ests[ 900 + $n ]['amount']['amount'] = '55.00';
$r = ZEST_Approve::approve( row( $lost ), ALEX );
is_same( array( $n, '' ), array( count( ZDZ_Test_FB::$ests ), row( $lost )['billing_doc_id'] ), 'one with its number that comes to something else is not taken for it, and nothing is made' );
has( 'may be there already', $r['message'], 'a person looks' );
ZDZ_Test_FB::$ests[ 900 + $n ]['amount']['amount'] = '960.00';
$r = ZEST_Approve::approve( row( $lost ), ALEX );
is_same( $n, count( ZDZ_Test_FB::$ests ), 'approved: the one that was made is found, not made again' );
is_same( array( (string) ( 900 + $n ), (string) ( 1000 + $n ) ), array( row( $lost )['billing_doc_id'], row( $lost )['billing_doc_num'] ), 'and the app knows it' );
has( 'is in the billing system now, as #' . ( 1000 + $n ), $r['message'], 'the person is told' );
$r = ZEST_Approve::approve( row( $down ), ALEX );
is_same( array( $n + 1, (string) ( 1001 + $n ) ), array( count( ZDZ_Test_FB::$ests ), row( $down )['billing_doc_num'] ), 'one that never went is made' );
is_same( array( 'LAMP-7', "Thank you.\nPrepared by: AA" ), array( ZDZ_Test_FB::$ests[ 901 + $n ]['po_number'], ZDZ_Test_FB::$ests[ 901 + $n ]['notes'] ), 'whole, by its own maker' );
is_same( true, $r['ok'], 'and approved: ' . $r['message'] );
$m = count( ZDZ_Test_FB::$log );
ZEST_Approve::approve( row( $down ), ALEX );
is_same( array(), array_filter( array_slice( ZDZ_Test_FB::$log, $m ), static function ( $x ) { return 'POST' === $x[0]; } ), 'approving once more makes nothing' );

$r = make( array( 'customer' => array(), 'customer_email' => '', 'customer_name' => '', 'line_items' => array() ), CASEY );
has( 'It has no customer: add a name or an email address.', $r['message'] ?? '', 'a stub for nobody is kept, and says so' );
$r = make( array( 'customer' => array( 'name' => 'Riley Example' ), 'customer_email' => '', 'customer_name' => 'Riley Example', 'line_items' => array() ), CASEY );
is_same( array( false, 'Riley' ), array( $r['local'], end( ZDZ_Test_FB::$clients )['fname'] ), 'a stub with a name alone gets a customer of that name' );
ZDZ_Test_FB::$on = false;
$r = make();
is_same( array( true, true, false ), array( $r['ok'], $r['local'], isset( $r['message'] ) ), 'not connected: kept in the app, as ever, with nothing to say' );
$wpdb->fail = array( '/^INSERT INTO wp_zest_estimates/' );
is_same( false, make()['ok'], 'one that cannot be saved is not made' );
$wpdb->fail = array();
ZDZ_Test_FB::$on = true;
$n = count( ZDZ_Test_FB::$log );
$wpdb->fail = array( '/^INSERT INTO wp_zest_estimates/' );
is_same( array( false, $n ), array( make()['ok'], count( ZDZ_Test_FB::$log ) ), 'and nothing is sent for it' );
$wpdb->fail = array();

/* 3. two at the same moment */

ZDZ_Test_FB::$on = false;
$wpdb->before    = array( '/^UPDATE wp_zest_estimates SET billing_doc_num/', static function () use ( &$other ) { $other = make(); } );   // the second is saved before the first has its number
$one = make();
$two = make();
is_same( 3, count( array_unique( array( $one['number'], $other['number'], $two['number'] ) ) ), 'three saves, three numbers: ' . implode( ', ', array( $one['number'], $other['number'], $two['number'] ) ) );
is_same( array( $one['number'], $other['number'] ), array( row( $one )['billing_doc_num'], row( $other )['billing_doc_num'] ), 'each on its own row' );
is_same( (int) $two['row_id'], (int) substr( $two['number'], 4 ), 'they run with the rows' );

/* 4. a change, where the office has been */

ZDZ_Test_FB::reset();
/** A made estimate the office then worked on: VAT on the widget, a delivery line, a word in the notes, another day. */
function worked_on(): array {
	$r  = make();
	$id = (int) $r['id'];
	$d  = &ZDZ_Test_FB::$ests[ $id ];
	$d['lines'][0] += array( 'taxName1' => 'VAT', 'taxAmount1' => '20', 'taxNumber1' => 'X1' );
	$d['lines'][]   = array( 'type' => 0, 'name' => 'Delivery', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '25.00', 'code' => 'USD' ) );
	$d['notes']     = "Ring the bell.\nThank you.\nSubmitted by: AA";
	$d['create_date']    = '2026-03-02';
	$d['discount_value'] = '5';
	return $r;
}
function change( array $made, callable $does, ?callable $meanwhile = null, string $words = 'change it' ): array {
	ZDZ_Test_Bill_Model::$does = $does;
	$args = array( 'estimate_number' => $made['number'], 'estimate_id' => (int) $made['row_id'], 'instruction' => $words, 'image_urls' => array(), 'confirm_hash' => '', 'doc' => null );
	$pre  = ZEST_Dashboard::compute_update_preview( $args, ALEX );
	if ( empty( $pre['ok'] ) ) {
		return $pre;
	}
	if ( $meanwhile ) {
		$meanwhile();
	}
	return ZEST_Dashboard::commit_update( array( 'confirm_hash' => $pre['confirm_hash'], 'doc' => json_decode( json_encode( $pre['preview'] ), true ) ) + $args, ALEX );
}
$named = static function ( string $name ): array { return array_values( array_filter( end( ZDZ_Test_FB::$ests )['lines'], static function ( $l ) use ( $name ) { return $l['name'] === $name; } ) )[0] ?? array(); };

$made = worked_on();
$r    = change( $made, static function ( $lines ) { $lines[1]['quantity'] = 2; return $lines; } );
is_same( array( true, false ), array( $r['ok'], isset( $r['message'] ) ), 'the change is saved: ' . json_encode( $r ) );
$d = end( ZDZ_Test_FB::$ests );
is_same( array( 'Widget', 'Fitting', 'Delivery' ), array_column( ZDZ_Test_Bill_Model::$saw, 'description' ), 'it is worked out on the lines as they are there, the office\'s too' );
is_same( array( 'VAT', '20', 'X1', '2' ), array( $named( 'Widget' )['taxName1'] ?? '', $named( 'Widget' )['taxAmount1'] ?? '', $named( 'Widget' )['taxNumber1'] ?? '', $named( 'Fitting' )['qty'] ), 'the tax the office added stays, the quantity is new' );
is_same( array( 3, '1185.00' ), array( count( $d['lines'] ), $d['amount']['amount'] ), 'so does its line, and the total says all three' );
is_same( array( "Ring the bell.\nThank you.\nSubmitted by: AA", '2026-03-02', '5', 'LAMP-7' ), array( $d['notes'], $d['create_date'], $d['discount_value'], $d['po_number'] ), 'the notes, the day, the discount and the reference are as they were' );
$put = ZDZ_Test_FB::asked( 'PUT /estimates' );
is_same( array( 'lines', 'create_date' ), array_keys( end( $put )[3]['estimate'] ), 'only the lines were written, with the day they keep' );
is_same( 'USD', $named( 'Fitting' )['unit_cost']['code'], 'in the document\'s own currency' );

$r = change( worked_on(), static function ( $lines ) { $lines[0]['description'] = 'Widget, large'; $lines[] = array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 10 ); return $lines; } );
is_same( array( true, '' ), array( $r['ok'], $named( 'Shelf' )['taxName1'] ?? '' ), 'a new line gets no tax by itself' );
has( 'check the tax on that line in the billing system', $r['message'] ?? '', 'and the person is told to look' );
$r = change( worked_on(), static function ( $lines ) { $lines[0]['description'] = 'Widget, large'; return $lines; } );
is_same( array( 'VAT', true ), array( $named( 'Widget, large' )['taxName1'] ?? '', isset( $r['message'] ) ), 'a reworded line keeps its tax, and that is said as well' );
$r = change( worked_on(), static function ( $lines ) { array_shift( $lines ); return $lines; } );
is_same( array( array( 'Fitting', 'Delivery' ), false ), array( array_column( end( ZDZ_Test_FB::$ests )['lines'], 'name' ), isset( $r['message'] ) ), 'a line taken out is out, its tax with it' );

$puts = count( ZDZ_Test_FB::asked( 'PUT /estimates' ) );
$made = worked_on();
$puts = count( ZDZ_Test_FB::asked( 'PUT /estimates' ) );
$r    = change( $made, static function ( $lines ) { $lines[1]['quantity'] = 2; return $lines; }, static function () { $k = array_key_last( ZDZ_Test_FB::$ests ); ZDZ_Test_FB::$ests[ $k ]['lines'][1]['taxName1'] = 'VAT'; ZDZ_Test_FB::$ests[ $k ]['lines'][1]['taxAmount1'] = '20'; } );
is_same( array( false, $puts ), array( $r['ok'], count( ZDZ_Test_FB::asked( 'PUT /estimates' ) ) ), 'changed there while the person was looking: nothing is written' );
has( 'changed in the billing system since the change was worked out', $r['error'], 'and says so' );
ZDZ_Test_FB::$says = array( 'GET /estimates' => 'down' );
$r = change( $made, static function ( $lines ) { return $lines; } );
is_same( array( false, $puts ), array( $r['ok'], count( ZDZ_Test_FB::asked( 'PUT /estimates' ) ) ), 'not readable: nothing is worked out on an old copy' );
$r = change( $made, static function ( $lines ) { $lines[1]['quantity'] = 2; return $lines; } );
ZDZ_Test_FB::$says = array();
$r = change( $made, static function ( $lines ) { return array( array( 'description' => 'Widget', 'quantity' => 3, 'unit_price' => 0 ) ); } );
is_same( array( false, $puts ), array( $r['ok'], count( ZDZ_Test_FB::asked( 'PUT /estimates' ) ) ), 'a priced estimate is not taken to nothing: ' . ( $r['error'] ?? '' ) );

is_same( null, ZEST_FreshBooks::notes_added( "A\nB", "A\nB", 'office only' ), 'notes: nothing of the app\'s is new' );
is_same( "Prices kept.\nRing.", ZEST_FreshBooks::notes_added( "Prices kept.\nA", 'A', 'Ring.' ), 'notes: a line the app added goes on top of what is there' );

/* 6. approved once: the agreement is made, and the customer can find it */

final class ZAGR_API {
	const SEAM = '1';
	public static $made = array();
	public static function ensure( array $req ): array { self::$made[ $req['estimate_id'] ] = $req; return array( 'ok' => true, 'code' => 'ok', 'state' => 'ready' ); }
	public static function contractor_sign( int $id, int $uid, string $hash ): array { return array( 'ok' => true, 'code' => 'ok', 'state' => 'ready' ); }
	public static function status_for( int $id ): array { return array( 'ok' => true, 'state' => isset( self::$made[ $id ] ) ? 'ready' : 'none' ); }
	public static function link_for( int $id ): string { return isset( self::$made[ $id ] ) ? home_url( '/agreement/lamp-shelf-rug/' ) : ''; }
}
final class ZAGR_Document {
	public static function doc_hash( $d, $s, $p ): string { return hash( 'sha256', json_encode( array( $d, $s, $p ) ) ); }
}
ZEST_Payment_Plan::set_config( array( 'groups' => array( array( 'id' => 'widgets', 'label' => 'Widgets', 'names' => array( 'widget' ) ) ), 'deposit' => array( 'percent' => 10 ) ) );
update_option( 'zest_payment_notes_mode', 'on' );
$t = make();
is_same( 'ask', ZEST_Approve::approve( row( $t ), ALEX )['code'], 'the language is asked first' );
$r = ZEST_Approve::approve( row( $t ), ALEX, array( 'language_ok' => 'yes' ) );
is_same( array( true, true ), array( $r['ok'], $r['signed'] ?? null ), 'approved, and the business signed: ' . $r['message'] );
$notes = ZDZ_Test_FB::$ests[ (int) row( $t )['billing_doc_id'] ]['notes'];
has( 'Review and sign your agreement: ' . home_url( '/agreement/lamp-shelf-rug/' ), $notes, 'the estimate over there carries the link after one approval' );
is_same( 1, substr_count( $notes, 'PAYMENT SCHEDULE' ), 'and one schedule' );
is_same( null, ZEST_Approve::send_refusal( row( $t ), ZEST_Deposit_Check::doc_for( row( $t ) )[0], ALEX ), 'it can be sent as it is' );
$t = make();
ZEST_Approve::approve( row( $t ), ALEX, array( 'language_ok' => 'yes' ) );
$n = count( ZDZ_Test_FB::asked( 'PUT /estimates' ) );
ZEST_Approve::approve( row( $t ), ALEX );
is_same( $n, count( ZDZ_Test_FB::asked( 'PUT /estimates' ) ), 'approving again writes nothing new' );

/* 7. the taxes the business charges */

ZEST_Payment_Plan::set_config( null );
update_option( 'zest_payment_notes_mode', 'off' );
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-tax.php';
function charge( array $rates, bool $inside = false ): void {
	update_option( ZDZ_Business_Profile::OPTION, array( 'tax' => array( 'rates' => $rates, 'prices_include' => $inside ? 'yes' : '' ) ) + (array) get_option( ZDZ_Business_Profile::OPTION, array() ) );
	ZDZ_Business_Profile::flush();
	ZEST_Tax::flush();
}
ZDZ_Test_FB::reset();
$plain = make();
$was   = end( ZDZ_Test_FB::$ests );
is_same( false, strpos( json_encode( $was ), 'tax' ), 'no taxes: nothing about one is sent' );
charge( array( array( 'name' => 'VAT', 'percent' => 20, 'usual' => true ) ) );
$made = make();
$d    = end( ZDZ_Test_FB::$ests );
$sum  = array_sum( array_map( static function ( $l ) { return (float) $l['qty'] * (float) $l['unit_cost']['amount']; }, $d['lines'] ) );
is_same( array( array( 'VAT', '20' ), array( 'VAT', '20' ) ), array_map( static function ( $l ) { return array( $l['taxName1'] ?? '', $l['taxAmount1'] ?? '' ); }, array_values( array_filter( $d['lines'], static function ( $l ) { return (float) $l['unit_cost']['amount'] > 0; } ) ) ), 'every line with a price goes with its tax' );
is_same( array( number_format( $sum * 1.2, 2, '.', '' ), round( $sum * 1.2, 2 ) ), array( $d['amount']['amount'], ZEST_Doc_Renderer::row_total( row( $made ) ) ), 'the billing system and this app come to the same' );
is_same( round( $sum * 0.2, 2 ), round( (float) row( $made )['tax_amount'], 2 ), 'and the row knows how much of it is tax' );

$r = change( $made, static function ( $lines ) { $lines[] = array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 10 ); return $lines; } );
is_same( array( true, false, 'VAT', '20' ), array( $r['ok'], isset( $r['message'] ), $named( 'Shelf' )['taxName1'] ?? '', $named( 'Shelf' )['taxAmount1'] ?? '' ), 'a new line gets its tax, and there is nothing to look at' );
is_same( (float) end( ZDZ_Test_FB::$ests )['amount']['amount'], ZEST_Doc_Renderer::row_total( row( $made ) ), 'both sides again' );
$r = change( $plain, static function ( $lines ) { $lines[] = array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 10 ); return $lines; } );
is_same( array( true, false ), array( $r['ok'], strpos( json_encode( ZDZ_Test_FB::$ests[ (int) $plain['id'] ] ), 'taxName1' ) ), 'an estimate made without tax does not get it on one line' );
has( 'It has no tax in the billing system', $r['message'] ?? '', 'and the person is told' );
is_same( (float) ZDZ_Test_FB::$ests[ (int) $plain['id'] ]['amount']['amount'], ZEST_Doc_Renderer::row_total( row( $plain ) ), 'nor does this app\'s copy' );

ZDZ_Test_FB::$says = array( 'POST /estimates' => 'lost' );
$lost = make();
ZDZ_Test_FB::$says = array();
$n    = count( ZDZ_Test_FB::$ests );
is_same( true, $lost['local'], 'its answer was lost' );
ZEST_Approve::approve( row( $lost ), ALEX );
is_same( array( $n, true ), array( count( ZDZ_Test_FB::$ests ), '' !== row( $lost )['billing_doc_id'] ), 'found again by its number and its total with tax, not made twice' );
ZDZ_Test_FB::$on = false;
$early = make();   // before a billing system was connected, with an invoice of this site
ZDZ_Test_FB::$on = true;
$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'converted_invoice_id' => 9, 'status' => 'converted' ), array( 'id' => $early['row_id'] ) );
$n = count( ZDZ_Test_FB::$ests );
ZEST_Approve::approve( row( $early ), ALEX );
is_same( array( $n, '' ), array( count( ZDZ_Test_FB::$ests ), row( $early )['billing_doc_id'] ), 'one this site has invoiced does not go there to be billed again' );

charge( array( array( 'name' => 'VAT', 'percent' => 20, 'usual' => true ) ), true );
$n = count( ZDZ_Test_FB::asked( 'POST /estimates' ) );
$r = make();
is_same( array( true, true, $n ), array( $r['ok'], $r['local'], count( ZDZ_Test_FB::asked( 'POST /estimates' ) ) ), 'prices with the tax inside: kept here, and nothing is sent' );
has( 'the billing system adds the tax itself', $r['message'] ?? '', 'with the reason' );
is_same( array( 0.0, true ), array( (float) row( $r )['tax_amount'], false !== strpos( row( $r )['items_json'], '"tax_in":true' ) ), 'nothing comes on top' );
charge( array() );

/* 8. what the business says about how an estimate is made */

ZEST_Payment_Plan::set_config( null );
ZDZ_Test_FB::reset();
$shown = static function ( ?array $lines = null ): array { return array_map( static function ( $l ) { return $l['name'] . ' | ' . $l['description'] . ' | ' . $l['qty'] . ' | ' . $l['unit_cost']['amount']; }, $lines ?? end( ZDZ_Test_FB::$ests )['lines'] ); };
$kept  = static function ( array $r ): array { return (array) json_decode( (string) row( $r )['items_json'], true ); };

// sizes are the team's
update_option( 'zest_sizes_on_paper', 'team_only' );
$sized = array( array( 'description' => 'Widget', 'sub_description' => 'white, 24 x 36', 'quantity' => 2, 'unit_price' => 80 ), array( 'description' => 'Widget 30x40', 'sub_description' => 'white', 'quantity' => 1, 'unit_price' => 95 ) );
$r     = make( array( 'line_items' => $sized ) );
is_same( array( 'Widget | white (Set 1) | 2 | 80.00', 'Widget | white (Set 2) | 1 | 95.00' ), $shown(), 'no size reaches the billing system, and the two are told apart' );
is_same( '255.00', end( ZDZ_Test_FB::$ests )['amount']['amount'], '2 x 80 + 95' );
is_same( array( '24 x 36', '30x40' ), array_column( $kept( $r ), 'dimensions' ), 'the app keeps both sizes for the team' );
$r2 = change( $r, static function ( $lines ) { $lines[0]['quantity'] = 3; $lines[] = array( 'description' => 'Fitting', 'sub_description' => '', 'dimensions' => '5 x 5', 'quantity' => 1, 'unit_price' => 10 ); return $lines; } );
is_same( array( true, array( '24 x 36', '30x40' ), array( 'white', 'white' ) ), array( $r2['ok'], array_column( ZDZ_Test_Bill_Model::$saw, 'dimensions' ), array_column( ZDZ_Test_Bill_Model::$saw, 'sub_description' ) ), 'a change is worked out on the lines with their sizes, without the numbers' );
is_same( array( 'Widget | white (Set 1) | 3 | 80.00', 'Widget | white (Set 2) | 1 | 95.00', 'Fitting |  | 1 | 10.00' ), $shown(), 'and still none reaches the paper' );
is_same( array( '24 x 36', '30x40', '5 x 5' ), array_column( $kept( $r ), 'dimensions' ), 'the app\'s own copy knows all three' );
update_option( 'zest_sizes_on_paper', 'keep' );
make( array( 'line_items' => $sized ) );
is_same( array( 'Widget | white, 24 x 36 | 2 | 80.00', 'Widget 30x40 | white | 1 | 95.00' ), $shown(), 'as they were written, for a business that keeps them on the paper' );

// a job at one price: 12 x 40 + 2 x 90 = 660
require_once $zdz_root . '/zorderz/inc/class-zdz-price-book.php';
require_once $zdz_root . '/zorderz/inc/class-zdz-price-book-packages.php';
update_option( 'zdz_price_book_packages', array( array( 'name' => 'Outdoor lighting', 'text' => 'All of it', 'parts' => array( array( 'name' => 'Path light', 'price' => 40 ), array( 'name' => 'Flood light', 'price' => 90 ) ) ) ) );
$job  = ZEST_Price_Book_Lines::packages( array( array( 'description' => 'Path light', 'quantity' => 12, 'unit_price' => 0 ), array( 'description' => 'Flood light', 'quantity' => 2, 'unit_price' => 0 ), array( 'description' => 'Fitting', 'quantity' => 1, 'unit_price' => 50 ) ) )['items'];
$r    = make( array( 'line_items' => $job ) );
is_same( array( true, array( 'Outdoor lighting | All of it | 1 | 660.00', 'Path light |  | 12 | 0.00', 'Flood light |  | 2 | 0.00', 'Fitting |  | 1 | 50.00' ) ), array( $r['ok'], $shown() ), 'one line has the price, the parts a count: nobody is asked for a price that was not forgotten' );
$more = $job;
$more[1]['quantity'] = 13;   // changed in the preview: 700 + 50
make( array( 'line_items' => $more ) );
is_same( '750.00', end( ZDZ_Test_FB::$ests )['amount']['amount'], 'a count changed before it is saved: 13 x 40 + 180 + 50' );
$more[0]['unit_price'] = 600;
make( array( 'line_items' => $more ) );
is_same( '650.00', end( ZDZ_Test_FB::$ests )['amount']['amount'], 'a price somebody set stands' );
$bad = $job;
$bad[] = array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 0 );
is_same( false, make( array( 'line_items' => $bad ) )['ok'], 'a price that was forgotten is still asked for' );
$r2  = change( $r, static function ( $lines ) { $lines[1]['quantity'] = 11; return $lines; } );
is_same( array( true, 'Outdoor lighting | All of it | 1 | 620.00' ), array( $r2['ok'], $shown( ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'] )[0] ), 'changed by words: 11 x 40 + 180' );
// and on the opened estimate: 11 to 14 path lights, 14 x 40 + 180 = 740
$doc = ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] );
$pay = ZEST_Billing_View::payload( $doc, 'estimate', CASEY );
is_same( array( array( 'line' => 0, 'name' => 'Outdoor lighting', 'total' => 620.0, 'parts' => array( 1 => 40, 2 => 90 ) ) ), array_map( static function ( $j ) { $p = (array) $j['parts']; ksort( $j ); return array( 'line' => $j['line'], 'name' => $j['name'], 'total' => (float) $j['total'], 'parts' => array_map( 'intval', $p ) ); }, $pay['jobs'] ), 'the screen knows what each part adds' );
$site->history();
$out = ZEST_Billing_View::save( 'estimate', (string) $r['id'], $pay['base'], str_repeat( 'b', 32 ), '', array( array( 'type' => 'qty', 'line' => 1, 'to' => '14' ) ), CASEY );
is_same( array( true, '790.00' ), array( $out[0], ZDZ_Test_FB::$ests[ (int) $r['id'] ]['amount']['amount'] ), 'saved with the price worked out again: ' . json_encode( $out[1]['message'] ?? '' ) );
is_same( true, (bool) preg_grep( '/Outdoor lighting.*price .*620.*740/', (array) $out[1]['summary'] ), 'and the history says so: ' . json_encode( $out[1]['summary'] ?? array() ) );
// the customer puts some of them up alone, for half: 6 x 20 = 120, and 8 x 40 + 2 x 90 = 500 stay with the team
update_option( 'zdz_price_book_packages', array( array( 'name' => 'Outdoor lighting', 'text' => 'All of it', 'parts' => array( array( 'name' => 'Path light', 'price' => 40 ), array( 'name' => 'Flood light', 'price' => 90 ) ),
	'alone' => array( 'name' => 'Path and flood lights, ready for you to put up', 'words' => array( 'diy', 'by himself' ), 'share' => 50, 'rest' => 'Outdoor lighting, the part we install' ) ) ) );
$r2 = change( $r, static function ( $lines ) { return $lines; }, null, 'He puts up 6 path lights by himself' );
is_same( array( true, array( 'Path and flood lights, ready for you to put up |  | 1 | 120.00', 'Path light |  | 6 | 0.00', 'Outdoor lighting, the part we install | All of it | 1 | 500.00', 'Path light |  | 8 | 0.00', 'Flood light |  | 2 | 0.00', 'Fitting |  | 1 | 50.00' ) ), array( $r2['ok'], $shown( ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'] ) ), 'changed in words, although the Ai left the lines as they were: ' . ( $r2['error'] ?? '' ) );
is_same( '670.00', ZDZ_Test_FB::$ests[ (int) $r['id'] ]['amount']['amount'], 'and it comes to both prices' );
// one more on their side, on the opened estimate: 7 x 20
$pay = ZEST_Billing_View::payload( ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] ), 'estimate', CASEY );
$out = ZEST_Billing_View::save( 'estimate', (string) $r['id'], $pay['base'], str_repeat( 'c', 32 ), '', array( array( 'type' => 'qty', 'line' => 1, 'to' => '7' ) ), CASEY );
is_same( array( true, '690.00' ), array( $out[0], ZDZ_Test_FB::$ests[ (int) $r['id'] ]['amount']['amount'] ), 'a count changed by hand moves the price it stands under: ' . json_encode( $out[1]['message'] ?? '' ) );
delete_option( 'zdz_price_book_packages' );

// usual terms, a phone number, no price at all, and the line that says where the job is
is_same( '', (string) end( ZDZ_Test_FB::$ests )['terms'], 'no terms until the business has some' );
update_option( 'zest_default_terms', 'Net 10' );
$r = make();
is_same( array( 'Net 10', 'Net 10' ), array( end( ZDZ_Test_FB::$ests )['terms'], row( $r )['terms'] ), 'the business\'s usual terms' );
make( array( 'terms' => 'Paid in full' ) );
is_same( 'Paid in full', end( ZDZ_Test_FB::$ests )['terms'], 'an estimate with its own keeps them' );
delete_option( 'zest_default_terms' );
$no_phone = array( 'customer' => array( 'name' => 'Morgan Example', 'email' => 'morgan@example.com' ) );
is_same( true, make( $no_phone )['ok'], 'an email is enough, as it was' );
update_option( 'zest_required', 'email_phone' );
$n = count( ZDZ_Test_FB::$ests );
is_same( array( false, true, $n ), array( make( $no_phone )['ok'], make()['ok'], count( ZDZ_Test_FB::$ests ) - 1 ), 'a phone number too, for a business that asks for one' );
delete_option( 'zest_required' );
$free = array( 'line_items' => array( array( 'description' => 'Visit', 'quantity' => 1, 'unit_price' => 0 ) ) );
$r    = make( $free );
is_same( array( false, '' ), array( $r['ok'], $r['ask'] ), 'a salesperson does not save one without prices' );
update_option( 'zest_zero_by', 'sellers' );
$r = make( $free );
is_same( array( false, 'ask_zero' ), array( $r['ok'], $r['ask'] ), 'unless the business lets them: then they are asked' );
is_same( true, make( $free + array( 'zero_ok' => true ) )['ok'], 'and yes is yes' );
is_same( false, make( array( 'line_items' => $sized, 'zero_ok' => true ) + array() )['ok'] && make( array( 'line_items' => array_merge( $free['line_items'], $sized ), 'zero_ok' => true ) )['ok'], 'one forgotten price among others is still asked for' );
delete_option( 'zest_zero_by' );
update_option( 'zest_location_line', array( 'name' => 'Location', 'also' => array(), 'complete' => true, 'format' => '', 'note_sep' => '' ) );
$GLOBALS['zdz_test_filters']['zdz_document_conventions'] = array( 'ZEST_Making', 'conventions' );
ZDZ_Doc_Conventions::flush();
$r = make();
is_same( array( 'Location | Springfield (AA) | 1 | 0.00', 'Springfield (AA)' ), array( $shown()[0], $kept( $r )[0]['sub_description'] ), 'the line that says where the job is: the town and whoever sells it' );
make( array( 'line_items' => array( array( 'description' => 'Location', 'sub_description' => 'Northtown - (CC) back gate', 'quantity' => 1, 'unit_price' => 0 ), $sized[0] ) ) );
is_same( 'Location | Northtown - (CC) back gate | 1 | 0.00', $shown()[0], 'one that has both is left as it was read' );
delete_option( 'zest_location_line' );
ZDZ_Doc_Conventions::flush();

/* 9. one that stands only there */

function by_hand( int $id, array $over = array() ): void {
	ZDZ_Test_FB::$ests[ $id ] = $over + array( 'id' => $id, 'estimate_number' => (string) ( $id + 1000 ), 'customerid' => 71, 'vis_state' => 0, 'create_date' => gmdate( 'Y-m-d' ), 'ui_status' => 'draft', 'fname' => 'Morgan', 'lname' => 'Example', 'organization' => '', 'street' => '1 First Street', 'city' => 'Springfield', 'province' => 'NY', 'code' => '10001', 'notes' => 'Ring twice.', 'po_number' => '',
		'amount' => array( 'amount' => '0.00', 'code' => 'USD' ), 'lines' => array( array( 'type' => 0, 'name' => 'Location', 'description' => 'Springfield - (AA) back gate', 'qty' => '1', 'unit_cost' => array( 'amount' => '0.00', 'code' => 'USD' ) ), array( 'type' => 0, 'name' => 'Visit', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '0.00', 'code' => 'USD' ) ) ) );
}
$offered = static function ( int $uid, array $who = array( 'client' => '71' ) ): array { return array_column( ZEST_Picked::waiting( $uid, $who ), 'number' ); };
$known   = $offered( CASEY );
by_hand( 5001 );
$seen = ZEST_Picked::waiting( CASEY, array( 'client' => '71' ) );
$mine = array_values( array_filter( $seen, static function ( $e ) { return isset( $e['bill'] ); } ) );
is_same( array( array( 'id' => 0, 'number' => '6001', 'place' => '1 First Street, Springfield', 'bill' => '5001' ) ), array_map( static function ( $e ) { unset( $e['when'] ); return $e; }, $mine ), 'an administrator is asked about it: its number there, and where the job is' );
$asked = ZDZ_Test_FB::asked( 'GET /estimates' );
$asked = end( $asked )[2]['search'];
is_same( array( '71', gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) . ' UTC' ) - ZEST_Making::same()['days'] * 86400 ) ), array( $asked['customerid'], $asked['date_min'] ), 'one question there, for this customer and these days' );
is_same( false, in_array( '6001', $offered( ALEX ), true ), 'a salesperson is not, although it names them' );
foreach ( array( 'has a price' => array( 'amount' => array( 'amount' => '50.00', 'code' => 'USD' ) ), 'was sent' => array( 'ui_status' => 'sent' ), 'is archived' => array( 'vis_state' => 2 ), 'is another customer\'s' => array( 'customerid' => 72 ), 'was accepted' => array( 'accepted' => true ), 'is too old' => array( 'create_date' => gmdate( 'Y-m-d', time() - 400 * 86400 ) ) ) as $why => $over ) {
	by_hand( 5002, $over );
	is_same( false, in_array( '6002', $offered( CASEY ), true ), 'one that ' . $why . ' is not offered' );
}
unset( ZDZ_Test_FB::$ests[5002] );
ZDZ_Test_FB::$says = array( 'GET /estimates' => 'down' );
is_same( $known, $offered( CASEY ), 'without an answer from there only the app\'s own are' );
is_same( false, is_array( ZEST_Picked_There::row( '5001', CASEY ) ), 'and nothing is put on one that cannot be read' );
ZDZ_Test_FB::$says = array();
is_same( false, is_array( ZEST_Picked_There::row( '5001', ALEX ) ), 'nobody else puts lines on it' );

$est  = array( 'customer' => array( 'name' => 'Morgan Example' ), 'line_items' => array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 2, 'unit_price' => 300 ) ), 'notes' => 'Two of them.', 'reference' => 'LAMP-9' );
$count = static function () use ( $site ): int { return (int) $site->db()->get_var( 'SELECT COUNT(*) FROM wp_zest_estimates' ); };
$rows  = $count();
update_option( 'zest_location_line', array( 'name' => 'Location', 'also' => array(), 'complete' => true, 'format' => '', 'note_sep' => '' ) );
ZDZ_Doc_Conventions::flush();
$put = ZEST_Put_Lines::put( ZEST_Picked_There::row( '5001', CASEY ), $est, CASEY, false );
is_same( array( true, '6001' ), array( $put['ok'], $put['number'] ?? '' ), 'its lines are put on it: ' . $put['message'] );
$there = ZDZ_Test_FB::$ests[5001];
is_same( array( array( 'Location | Springfield - (AA) back gate | 1 | 0.00', 'Widget | white | 2 | 300.00' ), '600.00', 'LAMP-9', gmdate( 'Y-m-d' ) ), array( $shown( $there['lines'] ), $there['amount']['amount'], $there['po_number'], $there['create_date'] ), 'in place of what was there; where the job is stays, and its day' );
is_same( true, false !== strpos( $there['notes'], 'Two of them.' ) && false !== strpos( $there['notes'], 'Ring twice.' ), 'the new notes beside what stood there: ' . $there['notes'] );
is_same( $rows, $count(), 'this app has no estimate more than before: nobody made one' );
$told = ZEST_Billing_View::history( 'estimate', '5001' );
is_same( true, 1 <= count( $told ) && (bool) preg_grep( '/Widget/', array_column( $told, 'what' ) ), 'the document\'s own history says what was changed: ' . json_encode( array_column( $told, 'what' ) ) );
is_same( false, is_array( ZEST_Picked_There::row( '5001', CASEY ) ), 'it has a price now: a second reading does not go over it' );
is_same( false, strpos( $put['message'], 'alarm code' ), 'nothing is said of a code when there was none' );
by_hand( 5004 );
$put = ZEST_Put_Lines::put( ZEST_Picked_There::row( '5004', CASEY ), array( 'input_text' => 'Two widgets, [gate code sealed]' ) + $est, CASEY, false );
is_same( true, $put['ok'] && false !== strpos( $put['message'], 'write it on the job' ), 'a gate code has no place there, and the person is told: ' . $put['message'] );
by_hand( 5003 );
$bad = ZEST_Put_Lines::put( ZEST_Picked_There::row( '5003', CASEY ), array( 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 300 ), array( 'description' => 'Fitting', 'quantity' => 1, 'unit_price' => 0 ) ) ) + $est, CASEY, false );
is_same( array( false, 'Visit' ), array( $bad['ok'], ZDZ_Test_FB::$ests[5003]['lines'][1]['name'] ), 'a forgotten price is asked for, and nothing is written: ' . $bad['message'] );
delete_option( 'zest_location_line' );
ZDZ_Doc_Conventions::flush();

/* 10. every line as it is */

/** The notices: [ person, words ]. */
final class ZDZ_Alert_Router {
	public static $sent = array();
	public static function send( $type, $uid, $title, $message, $args = array() ) { self::$sent[] = array( (int) $uid, $title . '. ' . $message ); return true; }
}
function there( string $name, string $words, $qty, float $price, string $tax = '' ): array {
	return array( 'type' => 0, 'name' => $name, 'description' => $words, 'qty' => (string) $qty, 'unit_cost' => array( 'amount' => number_format( $price, 2, '.', '' ), 'code' => 'USD' ) ) + ( '' !== $tax ? array( 'taxName1' => 'VAT', 'taxAmount1' => $tax, 'taxNumber1' => 'X1' ) : array() );
}
/** An estimate of this app which has these lines there now. */
function holding( array $lines ): array {
	$r = make();
	ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'] = $lines;
	return $r;
}
$taxes = static function (): array { return array_map( static function ( $l ) { return $l['taxAmount1'] ?? ''; }, end( ZDZ_Test_FB::$ests )['lines'] ); };
$lines = static function (): array { return array_map( static function ( $l ) { return array( $l['name'], $l['description'] ?? '', (float) $l['qty'], (float) $l['unit_cost']['amount'], $l['taxAmount1'] ?? '' ); }, end( ZDZ_Test_FB::$ests )['lines'] ); };

ZDZ_Alert_Router::$sent = array();
$two = array( there( 'Sign panel', 'front', 1, 100, '20' ), there( 'Sign panel', 'rear', 1, 100 ), there( 'Delivery', '', 1, 25 ) );
$r   = change( holding( $two ), static function ( $l ) { array_shift( $l ); $l[0]['sub_description'] = 'rear, right'; return $l; } );
is_same( array( true, array( '', '' ) ), array( $r['ok'], $taxes() ), 'one of two alike is gone, the other reworded: the tax of the one is not put on the other' );
has( 'no line has one now', $r['message'] ?? '', 'and the person hears of it' );
is_same( array( array( CASEY, 'A tax to check. Estimate #' . $r['number'] . ' was changed. It had a tax, and no line has one now. Is that right?' ) ), ZDZ_Alert_Router::$sent, 'and an administrator, by the number alone' );
ZDZ_Alert_Router::$sent = array();
$r = change( holding( $two ), static function ( $l ) { return array( $l[1], $l[0], $l[2] ); } );
is_same( array( array( '', '20', '' ), false, array() ), array( $taxes(), isset( $r['message'] ), ZDZ_Alert_Router::$sent ), 'in another order each keeps its own, and nobody is asked anything' );
$r = change( holding( array( there( 'Sign panel', '', 1, 100 ), there( 'Sign panel', '', 2, 150, '20' ), there( 'Delivery', '', 1, 25 ) ) ), static function ( $l ) { array_shift( $l ); return $l; } );
is_same( array( array( '20', '' ), false ), array( $taxes(), isset( $r['message'] ) ), 'told apart by price and quantity' );

$odd = array( there( 'Widget', '', 1, 100 ), there( '', 'Extra trip, as agreed', 1, 250, '20' ), there( '', '', 1, 60 ), there( 'Fitting', "\u{2014} see the photo \u{2014}", 2.5, 40 ), there( 'Note', 'it\'s "white" & 5\\8', 1, 5 ) );
$its     = holding( $odd );
$odd_row = (int) $its['row_id'];
$r       = change( $its, static function ( $l ) { $l[0]['quantity'] = 2; return $l; } );
is_same( array( array( 'Widget', '', 2.0, 100.0, '' ), array( '', 'Extra trip, as agreed', 1.0, 250.0, '20' ), array( '', '', 1.0, 60.0, '' ), array( 'Fitting', "\u{2014} see the photo \u{2014}", 2.5, 40.0, '' ), array( 'Note', 'it\'s "white" & 5\\8', 1.0, 5.0, '' ) ), $lines(), 'a line without a name, one with a price alone, long dashes, half pieces: ' . json_encode( $r ) );
is_same( array( 'Widget', 'Extra trip, as agreed', '', 'Fitting', 'Note' ), array_column( (array) json_decode( $site->row( $odd_row )['items_json'], true ), 'description' ), 'this app\'s own copy has them all' );

$its  = array( holding( $odd ), holding( $two ) );
$puts = count( ZDZ_Test_FB::asked( 'PUT /estimates' ) );
$r    = change( $its[0], static function ( $l ) { $l[] = array( 'description' => '', 'quantity' => 1, 'unit_price' => 75 ); return $l; } );
has( 'has a price (', $r['error'] ?? '', 'a new price without a word is said' );
$r = change( $its[1], static function ( $l ) { return array_map( static function ( $x ) { return array( 'description' => '' ) + $x; }, $l ); } );
has( 'has a name any more', $r['error'] ?? '', 'an answer that lost every name is not written' );
is_same( $puts, count( ZDZ_Test_FB::asked( 'PUT /estimates' ) ), 'and nothing of either is there' );

ZDZ_Test_FB::reset();
mt_srand( 20261 );
$any   = static function ( array $a ) { return $a[ mt_rand( 0, count( $a ) - 1 ) ]; };
$wrong = array();
$made  = make();
for ( $n = 0; $n < 2000; $n++ ) {
	$was = array();
	for ( $i = mt_rand( 2, 7 ); $i > 0; $i-- ) {
		$was[] = there( $any( array( 'Sign panel', 'Sign panel', 'Widget', 'Shelf', 'Delivery', '', 'Tür & Tor', "Morgan's lamp" ) ), $any( array( '', '', 'front', 'rear', "\u{2013} left \u{2013}", "two\nlines", 'a "quoted" word' ) ), $any( array( '1', '2', '2.5', '0.5', '0.125', '3' ) ), $any( array( 100, 100, 150, 33.33, 75.5, 0.05 ) ), $any( array( '', '', '20', '7' ) ) );
	}
	$was[] = there( 'Panel', 'the one that is changed', 1, 80, $any( array( '', '20' ) ) );   // no other has its name
	$k     = (int) $made['id'];
	$what  = $any( array( 'quantity', 'unit_price' ) );
	ZDZ_Test_FB::$ests[ $k ]['lines'] = $was;
	$r  = change( $made, static function ( $l ) use ( $what ) { $l[ count( $l ) - 1 ][ $what ] = 'quantity' === $what ? 1.5 : 90; return $l; } );
	$at = count( $was ) - 1;
	if ( 'quantity' === $what ) {
		$was[ $at ]['qty'] = '1.5';
	} else {
		$was[ $at ]['unit_cost']['amount'] = '90.00';
	}
	$got  = array_map( static function ( $l ) { return array( trim( (string) $l['name'] ), trim( (string) ( $l['description'] ?? '' ) ), (float) $l['qty'], (float) $l['unit_cost']['amount'], $l['taxName1'] ?? '', $l['taxAmount1'] ?? '', $l['taxNumber1'] ?? '' ); }, ZDZ_Test_FB::$ests[ $k ]['lines'] );
	$want = array_map( static function ( $l ) { return array( trim( (string) $l['name'] ), trim( (string) ( $l['description'] ?? '' ) ), (float) $l['qty'], (float) $l['unit_cost']['amount'], $l['taxName1'] ?? '', $l['taxAmount1'] ?? '', $l['taxNumber1'] ?? '' ); }, $was );
	if ( empty( $r['ok'] ) || $got !== $want || isset( $r['message'] ) ) {
		$wrong[] = array( $r['error'] ?? ( $r['message'] ?? '' ), $want, $got );
	}
}
is_same( array(), array_slice( $wrong, 0, 2 ), count( $wrong ) . ' of 2,000 made-up estimates came back with something else changed' );

/* 11. what the screen shows is what is made */

ZDZ_Test_FB::reset();
if ( ! class_exists( 'ZEST_Screen_Lines' ) ) {
	require_once $zdz_est . 'class-zest-screen-lines.php';
}
$style  = $GLOBALS['zdz_test_options']['zdz_document_conventions'];
$rounds = static function ( float $by ) use ( $style ): void {
	$GLOBALS['zdz_test_options']['zdz_document_conventions'] = $style + ( $by > 0 ? array( 'rounding' => array( 'price' => array( 'increment' => $by, 'mode' => 'ceil' ) ) ) : array() );
	ZDZ_Doc_Conventions::flush();
};
$li     = static function ( string $name, $qty, float $price ): array { return array( 'description' => $name, 'sub_description' => '', 'quantity' => $qty, 'unit_price' => $price ); };
$paid   = static function ( array $all ): array { return array_map( static function ( $l ) { return (float) ( $l['unit_price'] ?? ( $l['unit_cost']['amount'] ?? 0 ) ); }, array_values( $all ) ); };
$here   = static function ( array $r ) use ( $site, $paid ): array { return $paid( json_decode( $site->row( (int) $r['row_id'] )['items_json'], true ) ); };
$bill   = static function ( array $r ) use ( $paid ): array { return $paid( ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'] ); };
$read   = array( $li( 'Widget', 1, 101.2 ), $li( 'Fitting', 2.5, 40 ), $li( 'Money off', 1, -7.5 ) );
$see    = static function ( array $lines, int $for = 0 ) use ( $paid ): array { return ZEST_Screen_Lines::as_made( array( 'estimate' => array( 'line_items' => $lines ) ), ALEX, $for )['estimate']['line_items']; };

$old = make( array( 'line_items' => $read ) );
is_same( array( $read, array( 101.2, 40.0, -7.5 ), array( 101.2, 40.0, -7.5 ) ), array( $see( $read ), $here( $old ), $bill( $old ) ), 'a business that rounds nothing: the very same lines on the screen, here, and there' );
$rounds( 5 );
$shown = $see( $read );
$r     = make( array( 'line_items' => $shown ) );
is_same( array( array( 105.0, 40.0, -7.5 ), $paid( $shown ), $paid( $shown ) ), array( $paid( $shown ), $here( $r ), $bill( $r ) ), 'one that rounds: shown, kept here, and sent are the same' );
is_same( array( '197.50', 197.5 ), array( ZDZ_Test_FB::$ests[ (int) $r['id'] ]['amount']['amount'], ZEST_Dashboard::compute_doc_total( $shown ) ), 'and so is the total' );

$lines = array( $li( 'Widget', 3, 101.2 ), $li( 'Shelf', 1, 12.3 ) );   // for the older one, which has the widget at 101.20
$shown = $see( $lines, (int) $old['row_id'] );
$p     = ZEST_Put_Lines::put( $site->row( (int) $old['row_id'] ), array( 'line_items' => $shown, 'notes' => '', 'customer' => array() ), ALEX, true );
is_same( array( true, array( 101.2, 15.0 ), array( 101.2, 15.0 ), array( 101.2, 15.0 ) ), array( $p['ok'], $paid( $shown ), $here( $old ), $bill( $old ) ), 'put on one that stands: its own price to the cent, the new one rounded, everywhere: ' . $p['message'] );
is_same( array( 105.0, 15.0 ), $paid( $see( $lines ) ), 'for a new one both are rounded' );

$doc = ZDZ_Test_FB::$ests[ (int) $r['id'] ];
$e   = ZEST_Billing_View::save( 'estimate', (string) $r['id'], ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] ), str_repeat( 'e', 40 ), '', array( array( 'type' => 'rate', 'line' => 1, 'to' => '41.01' ), array( 'type' => 'add', 'name' => 'Hook', 'qty' => '1', 'rate' => '3.21' ) ), ALEX, array(), true );
is_same( array( true, array( 105.0, 41.01, -7.5, 3.21 ), array( 105.0, 41.01, -7.5, 3.21 ) ), array( $e[0], $bill( $r ), $here( $r ) ), 'under "Edit lines" a price is what somebody types, here and there: ' . json_encode( $e[1]['message'] ?? '' ) );

ZDZ_Test_FB::$says = array( 'POST /estimates' => array( 503, 'busy' ) );
$r = make( array( 'line_items' => $read ) );   // not taken there: it stands here
is_same( array( '', array( 105.0, 40.0, -7.5 ) ), array( $r['id'], $here( $r ) ), 'one that did not get there is rounded all the same' );
$row = $site->row( (int) $r['row_id'] );
$doc = ZEST_Salesperson::doc_from_row( $row );
$was = ZEST_Line_Edits::lines_from_doc( $doc );
$res = ZEST_Line_Edits::apply( $was, array( array( 'type' => 'rate', 'line' => 1, 'to' => '41.01' ) ), array( 'text' => true, 'qty' => true, 'price' => true, 'add_remove' => true ) );
ZEST_Line_Edits::store_here( $row, $doc, $res, array(), ALEX );
is_same( array( 105.0, 41.01, -7.5 ), $here( $r ), 'changed by hand while it stands here' );
ZDZ_Test_FB::$says = array();
$to = ZEST_Dashboard::to_billing( $site->row( (int) $r['row_id'] ), ALEX );
is_same( array( 105.0, 41.01, -7.5 ), $paid( ZDZ_Test_FB::$ests[ (int) $to['row']['billing_doc_id'] ]['lines'] ), 'and that is what goes there later' );

$rounds( 0 );
ZDZ_Test_FB::$says = array( 'POST /estimates' => array( 503, 'busy' ) );
$r = make( array( 'line_items' => $read ) );
$rounds( 5 );
ZDZ_Test_FB::$says = array();
$to = ZEST_Dashboard::to_billing( $site->row( (int) $r['row_id'] ), ALEX );
is_same( array( array( 101.2, 40.0, -7.5 ), array( 101.2, 40.0, -7.5 ) ), array( $here( $r ), $paid( ZDZ_Test_FB::$ests[ (int) $to['row']['billing_doc_id'] ]['lines'] ) ), 'one from before the business rounded its prices goes there at the prices it has on the screen' );
$rounds( 0 );

@unlink( $zdz_log );
if ( $failed ) {
	echo count( $failed ) . ' of ' . $checks . " checks failed\n - " . implode( "\n - ", $failed ) . "\n";
	exit( 1 );
}
echo "OK ({$checks} checks)\n";
