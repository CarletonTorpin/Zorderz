<?php
/**
 * Receipts: who is told a receipt's private link, and how the link reaches an invoice.
 *
 *   1. WordPress asks for the address of a post on pages that anybody may open. Only somebody signed in who has this app,
 *      and the site's own work, are told the private link; everybody else gets WordPress' plain address, and no link is
 *      made for a receipt that has none. The same for the copy of the address WordPress keeps (the guid);
 *   2. what the app writes or sends has the link whoever is signed in: the invoice, the customer's email, the office's;
 *   3. a receipt that is saved now leaves its link neither in the guid nor with anything that listens;
 *   4. the line on an invoice: every other line, the total, and the date stay; what a write would lose is not written;
 *   5. no link in the error log, and nothing that goes out asks get_permalink().
 *
 * Runs in its own process.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';

const ADMIN = 1;
const STAFF = 9;
const OTHER = 10;   // signed in, without this app
const CODED = 11;   // an account in Privacy View

class ZDZ_Core_Settings { public static function get_credential( $k ) { return array( 'fb_access_token' => 'token', 'fb_account_id' => 'acct' )[ $k ] ?? ''; } }
class ZDZ_Plugin_API { public static function user_can_access_app( $uid, $app ) { return 'receipts' === $app && in_array( $uid, array( STAFF, CODED ), true ); } }

require $root . '/zorderz-apps/apps/receipts/app.php';
$R = ZRCPT_Receipt::get_instance();
ZRCPT_Test_WP::$caps      = array( ADMIN => array( 'manage_options' ) );
ZRCPT_Test_WP::$user_meta = array( CODED => array( ZRCPT_Privacy_View::META => '1' ) );
ZRCPT_Test_WP::$users[ STAFF ] = array( 'display_name' => 'Sam Example', 'user_login' => 'sam', 'user_email' => 'sam@example.com' );
$log = tempnam( sys_get_temp_dir(), 'zrl' );
ini_set( 'error_log', $log );
ini_set( 'log_errors', '1' );

/* 1. who is told */
$link  = 'https://app.example.com/receipt/acid-acorn-acre-acts/';
$plain = static function ( int $id ) { return 'https://app.example.com/?post_type=' . get_post_type( $id ) . '&p=' . $id; };
ZRCPT_Test_WP::post( 100, array( '_share_token' => 'acid-acorn-acre-acts', '_fb_doc_numbers' => array( '__many' => array( '1001' ) ), '_fb_customer_id' => '501' ), array( 'guid' => $link ) );
ZRCPT_Test_WP::post( 101 );   // a receipt without a link
ZRCPT_Test_WP::post( 102, array( '_share_token' => 'acid-acorn-acre-afar' ), array( 'post_type' => ZRCPT_Receipt::TEST_POST_TYPE, 'guid' => 'https://app.example.com/receipt/acid-acorn-acre-afar/' ) );
ZRCPT_Test_WP::post( 103, array(), array( 'post_type' => 'page', 'guid' => 'https://app.example.com/a-page/' ) );
foreach ( array(
	'a visitor'                          => array( 0, false, false ),
	'somebody who does not have the app' => array( OTHER, false, false ),
	'the Privacy View account'           => array( CODED, false, false ),
	'a job that runs for that account'   => array( CODED, true, false ),
	'somebody who has the app'           => array( STAFF, false, true ),
	'an administrator'                   => array( ADMIN, false, true ),
	'WordPress\' cron'                   => array( 0, true, true ),
) as $who => $c ) {
	ZRCPT_Test_WP::$uid  = $c[0];
	ZRCPT_Test_WP::$cron = $c[1];
	check( ( $c[2] ? $link : $plain( 100 ) ) === get_permalink( 100 ), "$who: the address", get_permalink( 100 ) );
	check( ( $c[2] ? $link : $plain( 100 ) ) === get_the_guid( 100 ), "$who: the guid", get_the_guid( 100 ) );
	check( $c[2] || $plain( 102 ) === get_permalink( 102 ) && $plain( 102 ) === get_the_guid( 102 ), "$who: a test receipt" );
	check( 'https://app.example.com/a-page/' === get_the_guid( 103 ), "$who: another post keeps its own" );
	if ( ! $c[2] ) {
		check( $plain( 101 ) === get_permalink( 101 ) && '' === get_post_meta( 101, '_share_token', true ), "$who: asking makes no link" );
	}
}
ZRCPT_Test_WP::$cron = false;
ZRCPT_Test_WP::$uid  = STAFF;
check( 1 === preg_match( '#^https://app\.example\.com/receipt/[a-z]+(-[a-z]+){3}/$#', get_permalink( 101 ) ), 'the team\'s screen gives a receipt its link' );

/* 2. what goes out, with nobody signed in */
$call = static function ( string $m, ...$a ) use ( $R ) {
	$f = new ReflectionMethod( 'ZRCPT_Receipt', $m );
	$f->setAccessible( true );
	return $f->invoke( $R, ...$a );
};
$INV  = array();
$PUTS = array();
$LOSE = null;   // what the billing system does to an invoice on top of what it was sent
$start = static function ( array $more = array(), array $line = array() ) use ( &$INV, &$PUTS, &$LOSE ) {
	$PUTS = array();
	$LOSE = null;
	$INV  = $more + array(
		'id' => 7001, 'invoiceid' => 7001, 'invoice_number' => '1001', 'customerid' => 501, 'create_date' => '2026-03-02', 'currency_code' => 'USD', 'amount' => array( 'amount' => '340.00', 'code' => 'USD' ),
		'lines' => array(
			$line + array( 'lineid' => 1, 'type' => 0, 'name' => 'Lamps', 'description' => 'brass', 'qty' => '1', 'unit_cost' => array( 'amount' => '40.00', 'code' => 'USD' ), 'taxName1' => 'Tax', 'taxAmount1' => '8', 'taxNumber1' => 'T-1', 'compounded_tax' => true ),
			array( 'lineid' => 2, 'type' => 0, 'name' => 'Travel', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '300.00', 'code' => 'USD' ), 'expenseid' => 88 ),
		),
	);
};
$start();
ZRCPT_Test_WP::$web = static function ( string $method, string $url, array $args ) use ( &$INV, &$PUTS, &$LOSE ) {
	if ( 0 !== strpos( $url, 'https://api.freshbooks.com/accounting/account/acct/invoices/invoices' ) ) {
		return array( 404, '{}' );
	}
	$ok = static function ( array $r ) { return array( 200, json_encode( array( 'response' => array( 'result' => $r ) ) ) ); };
	if ( 'PUT' === $method ) {
		$in     = json_decode( (string) $args['body'], true )['invoice'];
		$PUTS[] = $in;
		$INV    = $in + $INV;
		if ( ! isset( $in['create_date'] ) ) { $INV['create_date'] = gmdate( 'Y-m-d' ); }
		if ( $LOSE ) { $INV = $LOSE( $INV ); }
		return $ok( array( 'invoice' => array_diff_key( $INV, array( 'lines' => 1 ) ) ) );   // a write is answered without the lines
	}
	return $ok( false !== strpos( $url, 'search[' ) ? array( 'invoices' => array( $INV ) ) : array( 'invoice' => $INV ) );
};
ZRCPT_Test_WP::$uid = 0;
$r = $R->fb_sync_receipt_link( 100 );
check( true === $r['linked'] && $link === end( $INV['lines'] )['description'], 'the invoice gets the private link', $r );
$html = '<p>Done</p>';
foreach ( array( '_receipt_html' => $html, '_approved_at' => '2026-03-02 10:00:00', '_approved_html_hash' => hash( 'sha256', $html ), '_customer_email' => 'jordan@example.com', '_customer_name' => 'Jordan Example' ) as $k => $v ) { update_post_meta( 100, $k, $v ); }
check( true === $call( 'deliver_receipt_email', 100, STAFF ) && false !== strpos( ZRCPT_Test_WP::$mail[0]['body'], $link ), 'so does the customer\'s email' );
check( $link === $call( 'link_to_send', 100 ), 'and whatever else is sent' );

/* 3. a receipt that is saved */
ZRCPT_Test_WP::$uid = STAFF;
$heard = array();
add_filter( 'post_type_link', $listen = static function ( $url ) use ( &$heard ) { $heard[] = $url; return $url; }, 99 );
$made = $call( 'create_receipt_page', '12-example-lane', '<p>New</p>', 'Receipt', array( 'address_short' => '12 Example Lane', 'vanity_slug' => '12-example-lane' ), array( '1002' ) );
remove_filter( 'post_type_link', $listen, 99 );
$id   = (int) ( $made['post_id'] ?? 0 );
check( $id > 0 && $plain( $id ) === get_post( $id )->guid && array( $plain( $id ) ) === $heard, 'WordPress writes the plain address down', array( $made, $heard ) );
check( 0 === strpos( (string) $made['permalink'], 'https://app.example.com/receipt/' ) && $made['permalink'] === get_permalink( $id ), 'the screen gets the private one' );

/* 4. the line on the invoice */
$other = static function ( array $lines ) { return array_values( array_filter( $lines, static function ( $l ) { return ! ZRCPT_Receipt_Builder::is_link_label( (string) $l['name'] ); } ) ); };
$start();
$was = $INV;
$r   = $R->fb_sync_receipt_link( 100 );
check( true === $r['linked'] && $was['lines'] === $other( $INV['lines'] ) && 3 === count( $INV['lines'] ), 'every other line goes back whole: its tax number, its compound tax, its expense', $INV['lines'] );
check( '2026-03-02' === $INV['create_date'], 'and the invoice keeps its date' );
$R->fb_sync_receipt_link( 100 );
check( 1 === count( $PUTS ), 'a link that is right already is not written again' );
foreach ( array( 'no lines in the answer' => array( 'lines' => null ), 'a total without a line' => array( 'lines' => array() ) ) as $what => $odd ) {
	$start( $odd );
	$r = $R->fb_sync_receipt_link( 100 );
	check( false === $r['linked'] && array() === $PUTS, "$what: nothing is written", $r );
}
$start( array(), array( 'modern_project_id' => 5 ) );
$r = $R->fb_sync_receipt_link( 100 );
check( false === $r['linked'] && array() === $PUTS && false !== strpos( $r['error'], 'by hand' ), 'a line of a project: left alone, and said', $r );
foreach ( array(
	'a line is lost'     => static function ( $i ) { array_shift( $i['lines'] ); return $i; },
	'a word is lost'     => static function ( $i ) { $i['lines'][0]['description'] = ''; return $i; },
	'the date moved'     => static function ( $i ) { $i['create_date'] = '2026-04-01'; return $i; },
	'the total moved'    => static function ( $i ) { $i['amount']['amount'] = '0.00'; return $i; },
) as $what => $does ) {
	$start();
	$LOSE = $does;
	$r    = $R->fb_sync_receipt_link( 100 );
	check( false === $r['linked'] && false !== strpos( $r['error'], 'not as it was' ), "$what: the person is told to look", $r );
}

/* 5. the log, and what the code asks */
$said = (string) file_get_contents( $log );
check( '' !== $said && 0 === preg_match( '#https?://|/receipt/#', $said ), 'no link in the log', $said );
$src = (string) file_get_contents( $root . '/zorderz-apps/apps/receipts/includes/class-zrcpt-receipt.php' );
foreach ( array( 'create_receipt_page', 'fb_sync_receipt_link', 'deliver_receipt_email', 'ajax_request_deletion', 'receipt_file_url', 'receipt_file', 'receipt_page_photos', 'receipt_template', 'test_receipt_send' ) as $f ) {
	$at   = strpos( $src, 'function ' . $f . '(' );
	$body = false === $at ? '' : substr( $src, $at, (int) strpos( $src, "\n    }\n", $at ) - $at );
	check( '' !== $body && false === strpos( $body, 'get_permalink(' ), "$f does not ask WordPress for the address" );
}

@unlink( $log );
finish();
