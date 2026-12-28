<?php
/**
 * Receipts: one press of Generate from end to end (ZRCPT_Receipt::ajax_generate()), with a made-up billing system,
 * photo library and map.
 *
 *   1. a looked-up invoice: the page, the record, the invoice's own customer link, the receipt's link on the invoice, no Ai;
 *   2. the log says what happened, and never a link or a customer detail;
 *   3. made again: the same page and link, its approval undone;
 *   4. the photo check comes first, by the billing system's address and the library's records, never by what the page sent;
 *   5. what the billing system does not confirm as this customer's invoice makes no receipt;
 *   6. several invoices, another town, a customer's record for an invoice without an address;
 *   7. an uploaded invoice: read once by the Ai, with its refusals;
 *   8. what a customer has on file already, and what is counted in the usage records.
 *
 * Runs in its own process.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';

/* ---------------------------------------------------------------- the world around it */

const STAFF  = 9;
const TABLET = 12;   // the shared device
const BOSS   = 1;    // an administrator

class ZDZ_Core_Settings { public static function get_credential( $k ) { return array( 'fb_access_token' => 'token', 'fb_account_id' => 'acct' )[ $k ] ?? ''; } }
class ZDZ_Plugin_API { public static function user_can_access_app( $uid, $app ) { return 'receipts' === $app && in_array( $uid, array( STAFF, TABLET, BOSS ), true ); } }
class ZDZ_User_Roles { public static function is_shared_device( $uid ) { return TABLET === $uid; } }
/** The map: two houses 5 km apart in one town, and the first one's namesake in another town. */
class ZDZ_Geocoder {
	public static $precision = 'rooftop';
	public static function lookup( $address ) {
		$at = array( '12 Example Lane, Springfield' => array( 37.0, -100.0 ), '200 Sample Road, Springfield' => array( 37.05, -100.0 ), '12 Example Lane, Northtown' => array( 37.4, -100.0 ) );
		foreach ( $at as $a => $p ) { if ( 0 === strpos( (string) $address, $a ) ) { return array( 'lat' => $p[0], 'lng' => $p[1], 'precision' => self::$precision ); } }
		return null;
	}
}
/** The Ai router: it notes what it was asked and gives the answer the test set. */
class ZDZ_Core_LLM {
	public static $asked  = array();
	public static $answer = null;
	public static function models() { return array( 'primary' => 'example-model' ); }
	public static function pdf_pages( $b64 ) { return 1; }
	public static function ask( $role, $request, $ctx ) { self::$asked[] = array( $role, $request, $ctx ); return self::$answer; }
	public static function matches( $v, $schema ) { return is_array( $v ) && ! array_diff( $schema['required'], array_keys( $v ) ); }
}
class ZDZ_Private { public static function has_codes( $s ) { return false; } }
/** The platform's usage records: what was counted. */
class ZDZ_Usage {
	public static $kept = array();
	public static function record( $app, $key, $ref = 0, array $opts = array() ) { self::$kept[] = array( $app, $key, $ref, $opts['uid'] ?? 0 ); return true; }
}
/** The photo library's table. */
class ZRCPT_Test_Library {
	public $prefix     = 'wp_';
	public $posts      = 'wp_posts';
	public $postmeta   = 'wp_postmeta';
	public $last_error = '';
	public $media      = array();
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function prepare( $q, ...$a ) {
		return preg_replace_callback( '/%[dsf]/', static function ( $m ) use ( &$a ) { $v = array_shift( $a ); return '%s' === $m[0] ? "'" . addslashes( (string) $v ) . "'" : (string) ( '%d' === $m[0] ? (int) $v : (float) $v ); }, $q );
	}
	public function get_results( $q, $o = null ) {
		return array_values( array_filter( $this->media, static function ( $r ) use ( $q ) {
			if ( preg_match( '/WHERE wp_attachment_id IN \(([\d,]+)\)/', $q, $m ) ) { return in_array( (string) $r['wp_attachment_id'], explode( ',', $m[1] ), true ); }
			return preg_match( "/captured_at BETWEEN '([^']+)' AND '([^']+)'/", $q, $m ) && $r['captured_at'] >= $m[1] && $r['captured_at'] <= $m[2];
		} ) );
	}
	public function get_var( $q ) { return null; }
	public function get_row( $q, $o = null ) { return null; }
	public function get_col( $q ) { return array(); }
	public function query( $q ) { return 0; }
}

require $root . '/zorderz-apps/apps/receipts/app.php';
$W  = 'ZRCPT_Test_WP';
$R  = ZRCPT_Receipt::get_instance();
$up = zrcpt_test_uploads();
$GLOBALS['wpdb'] = new ZRCPT_Test_Library();
$LOG = "$up/2026/03/log.txt";
ini_set( 'error_log', $LOG );
ini_set( 'log_errors', '1' );
foreach ( array( STAFF => 'Sam Example', TABLET => 'Tablet' ) as $id => $name ) {
	ZRCPT_Test_WP::$users[ $id ] = array( 'display_name' => $name, 'user_login' => 'user' . $id, 'user_email' => 'user' . $id . '@example.com', 'roles' => array( 'zdz_sales' ) );
}
ZRCPT_Test_WP::$options['zrcpt_options']       = array( 'cdn_base_url' => 'https://cdn.example.com' );

/** A photo in the library: attachment 900 + n, media row 300 + n. */
function photo( int $n, ?float $lat, array $more = array() ): void {
	$name = 'photo-' . ( 1772000000000 + $n ) . '.jpg';
	file_put_contents( ZRCPT_Test_WP::$uploads . "/2026/03/$name", "BYTES-$n" );
	ZRCPT_Test_WP::post( 900 + $n, array( '_wp_attached_file' => "2026/03/$name" ), array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_author' => STAFF ) );
	$GLOBALS['wpdb']->media[] = $more + array( 'id' => 300 + $n, 'user_id' => STAFF, 'wp_attachment_id' => 900 + $n, 'source_app' => 'zdz-camera', 'source_ref' => '', 'captured_at' => '2026-03-20 09:15:00', 'created_at' => '2026-03-20 09:15:00', 'gps_lat' => $lat, 'gps_lng' => null === $lat ? null : -100.0, 'meta_json' => '{"gps_accuracy":5}' );
}
photo( 1, 37.0 );
photo( 2, 37.0001 );
photo( 3, 37.05 );    // at 200 Sample Road
photo( 4, null );     // no location
photo( 5, 37.4 );     // in Northtown

/** The billing system. */
$line = static function ( string $name, string $qty, string $cost, string $text = '' ) { return array( 'lineid' => 1, 'type' => 0, 'name' => $name, 'description' => $text, 'qty' => $qty, 'unit_cost' => array( 'amount' => $cost, 'code' => 'USD' ), 'amount' => array( 'amount' => $cost, 'code' => 'USD' ) ); };
$doc  = static function ( int $id, string $number, int $customer, array $lines, array $more = array() ) {
	return $more + array( 'id' => $id, 'invoiceid' => $id, 'invoice_number' => $number, 'customerid' => $customer, 'fname' => 'Jordan', 'lname' => 'Example', 'street' => '12 Example Lane', 'city' => 'Springfield', 'province' => '', 'code' => '11111', 'v3_status' => 'sent', 'lines' => $lines );
};
$BILL = array(
	'invoices'  => array(
		'111' => $doc( 7001, '111', 501, array( $line( 'Lamps', '12', '40.00', 'White. Call 555-0142.' ), $line( 'Installation of the lamps', '1', '300.00' ), $line( 'Discount', '1', '-25.00' ) ) ),
		'112' => $doc( 7002, '112', 501, array( $line( 'Shelves', '4', '90.00' ) ) ),
		'113' => $doc( 7003, '113', 502, array( $line( 'Benches', '7', '10.00' ) ), array( 'street' => '200 Sample Road' ) ),
		'115' => $doc( 7005, '115', 504, array( $line( 'Lamps', '3', '40.00' ) ), array( 'city' => 'Northtown', 'code' => '22222' ) ),
		'116' => $doc( 7006, '116', 501, array( $line( 'Lamps', '2', '40.00' ) ), array( 'street' => '', 'city' => '', 'code' => '' ) ),
		'117' => $doc( 7007, '117', 505, array( $line( 'Lamps', '2', '40.00' ) ), array( 'street' => '', 'city' => '', 'code' => '' ) ),
		'INV-2001' => $doc( 7020, 'INV-2001', 501, array( $line( 'Lamps', '8', '40.00' ) ) ),
		'119' => $doc( 7009, '119', 506, array( $line( 'Installation of the lamps', '1', '300.00' ) ) ),
		'118' => $doc( 7008, '118', 501, array( $line( 'Lamps', '6', '40.00' ) ), array( 'city' => 'Northtown', 'code' => '22222' ) ), // the customer's record is in Springfield
	),
	'estimates' => array( '114' => array( 'id' => 7001, 'estimateid' => 7001, 'estimate_number' => '114', 'customerid' => 503, 'street' => '200 Sample Road', 'city' => 'Springfield', 'lines' => array( $line( 'Benches', '9', '10.00' ) ) ) ),
	'clients'   => array( '501' => array( 'id' => 501, 'fname' => 'Jordan', 'lname' => 'Example', 'email' => 'jordan@example.com', 'p_street' => '12 Example Lane', 'p_city' => 'Springfield', 'p_code' => '11111' ), '505' => array( 'id' => 505, 'fname' => 'Casey', 'lname' => 'Example', 'email' => '' ) ),
	'links'     => array( 7001 => 'https://my.freshbooks.com/#/link/one111', 7002 => 'https://my.freshbooks.com/#/link/two222', 7020 => 'https://my.freshbooks.com/#/link/three333' ),
	'down'      => false,
);
$PUT = array();
ZRCPT_Test_WP::$web = static function ( string $method, string $url, array $args ) use ( &$BILL, &$PUT ) {
	$ok = static function ( array $result ) { return array( 200, json_encode( array( 'response' => array( 'result' => $result ) ) ) ); };
	if ( $BILL['down'] || 0 !== strpos( $url, 'https://api.freshbooks.com/accounting/account/acct/' ) ) {
		return new WP_Error( 'http', 'away' );
	}
	if ( preg_match( '#/invoices/invoices\?search\[invoice_number\]=([^&]+)#', $url, $m ) ) {
		$n = $BILL['any'] ?? rawurldecode( $m[1] );
		return $ok( array( 'invoices' => isset( $BILL['invoices'][ $n ] ) ? array( $BILL['invoices'][ $n ] ) : array() ) );
	}
	if ( preg_match( '#/estimates/estimates\?search\[estimate_number\]=([^&]+)#', $url, $m ) ) {
		return $ok( array( 'estimates' => isset( $BILL['estimates'][ $m[1] ] ) ? array( $BILL['estimates'][ $m[1] ] ) : array() ) );
	}
	if ( preg_match( '#/invoices/invoices/(\d+)/share_link\?share_method=share_link$#', $url, $m ) ) {
		return isset( $BILL['links'][ (int) $m[1] ] ) ? $ok( array( 'share_link' => array( 'share_link' => $BILL['links'][ (int) $m[1] ] ) ) ) : array( 422, '{}' );
	}
	if ( preg_match( '#/invoices/invoices/(\d+)(?:\?|$)#', $url, $m ) ) {
		foreach ( $BILL['invoices'] as $k => $d ) {
			if ( (int) $m[1] !== $d['invoiceid'] ) { continue; }
			if ( 'PUT' === $method ) {
				$sent                            = json_decode( (string) $args['body'], true );
				$PUT[ $k ]                       = $sent['invoice']['lines'];
				$BILL['invoices'][ $k ]['lines'] = $sent['invoice']['lines'];
			}
			return $ok( array( 'invoice' => $BILL['invoices'][ $k ] ) );
		}
	}
	if ( preg_match( '#/users/clients/(\d+)$#', $url, $m ) ) {
		return $ok( array( 'client' => $BILL['clients'][ $m[1] ] ?? null ) );
	}
	return array( 404, '{}' );
};

/** One press of Generate. $job: the invoice numbers, or none for an uploaded invoice. */
function generate( array $numbers, array $photos, array $more = array(), int $uid = STAFF, array $files = array() ): array {
	ZRCPT_Test_WP::$uid  = $uid;
	ZRCPT_Test_WP::$ajax = true;
	ZRCPT_Test_WP::$http = array();
	ZRCPT_Houses::flush_memo();
	ZDZ_Core_LLM::$asked = array();
	file_put_contents( $GLOBALS['LOG'], '' );
	$post = array(
		'action'       => 'zrcpt_generate',
		'_nonce'       => 'nonce',
		'install_date' => '2026-03-20',
		'photo_data'   => json_encode( array_map( static function ( $p ) { return is_array( $p ) ? $p : array( 'id' => 900 + $p, 'library' => true ); }, $photos ) ),
	);
	if ( $numbers ) {
		$post += array(
			'lookup_data'     => json_encode( array( 'type' => 'invoice', 'number' => $numbers[0], 'customer_id' => 501, 'customer_name' => 'Jordan Example', 'lines' => array( array( 'name' => 'Sent by the page', 'qty' => '99' ) ), 'customer_detail' => array( 'address' => $more['address'] ?? '12 Example Lane, Springfield, 11111', 'email' => 'someone.else@example.com', 'phone' => '555-0142' ) ) ),
			'invoice_numbers' => json_encode( $numbers ),
			'invoice_set'     => json_encode( array_map( static function ( $n ) { return array( 'number' => $n, 'type' => 'invoice', 'url' => '' ); }, $numbers ) ),
		);
	}
	unset( $more['address'] );
	$_POST    = wp_slash( $more + $post );
	$_REQUEST = $_POST;
	$_FILES   = $files;
	$out      = ZRCPT_Test_WP::run( array( $GLOBALS['R'], 'ajax_generate' ) );
	$_FILES   = array();
	return $out;
}
$receipts = static function () { return array_keys( array_filter( ZRCPT_Test_WP::$posts, static function ( $p ) { return 'zrcpt_receipt' === $p->post_type; } ) ); };
$logged   = static function (): string { return (string) file_get_contents( $GLOBALS['LOG'] ); };
$asked    = static function ( string $piece ): int { return count( array_filter( ZRCPT_Test_WP::$http, static function ( $u ) use ( $piece ) { return false !== strpos( $u, $piece ); } ) ); };
$said     = static function ( array $r ): string { return 'error' !== $r[0] ? '' : (string) ( is_array( $r[1] ) ? ( $r[1]['message'] ?? '' ) : $r[1] ); };
$forget   = static function (): void { ZRCPT_Test_WP::$posts = array_filter( ZRCPT_Test_WP::$posts, static function ( $p ) { return 'zrcpt_receipt' !== $p->post_type; } ); }; // a photo is used once

/* ---------------------------------------------------------------- 1. a looked-up invoice */
$r  = generate( array( '111' ), array( 1, 2 ) );
$d  = (array) $r[1];
$id = (int) ( $d['post_id'] ?? 0 );
check( 'ok' === $r[0] && $id > 0, 'the receipt is made', $r );
check( '12 Example Lane' === ( $d['address'] ?? '' ) && 'March 20th, 2026' === ( $d['install_date'] ?? '' ) && '12 items' === ( $d['units_text'] ?? '' ) && 2 === ( $d['photo_count'] ?? 0 ), 'the reply says what is on it', $d );
check( 'lookup' === ( $d['built_by'] ?? '' ) && array() === ( $d['warnings'] ?? null ) && false === ( $d['updated'] ?? null ) && true === ( $d['fb_linked'] ?? null ) && '' === ( $d['fb_error'] ?? '-' ), 'from the lookup, new, linked, and nothing to check', $d );
check( array() === ZDZ_Core_LLM::$asked, 'no Ai is asked' );
$html  = (string) get_post_meta( $id, '_receipt_html', true );
$token = (string) get_post_meta( $id, '_share_token', true );
check( 4 === count( explode( '-', $token ) ) && "https://app.example.com/receipt/$token/" === ( $d['permalink'] ?? '' ), 'its link is four words of its own', $d['permalink'] ?? '' );
check( false !== strpos( $html, 'Completed for this job: 12 items.' ) && false !== strpos( $html, 'On March 20th, 2026, Example Co completed this work.' ), 'the headline and the intro' );
check( false !== strpos( $html, '<li>Lamps</li>' ) && false === strpos( $html, 'Discount' ) && false === strpos( $html, 'Sent by the page' ), 'what was done, from the billing system\'s own lines' );
check( ! preg_match( '/40\.00|300\.00|25\.00|555-0142|jordan@|someone\.else@/', $html ), 'no price, phone or email address' );
check( false !== strpos( $html, 'https://cdn.example.com/wp-content/uploads/2026/03/photo-1772000000001.jpg' ) && strpos( $html, 'photo-1772000000001' ) < strpos( $html, 'photo-1772000000002' ), 'its photos, on the image CDN, in order' );
check( false !== strpos( $html, 'https://my.freshbooks.com/#/link/one111' ) && false !== strpos( $html, 'Invoice number: 111' ) && false === stripos( $html, 'payment in full' ), 'the invoice\'s own customer link and its number; nothing says it is paid' );
check( ZRCPT_Receipt::SANITIZE_REV . ':' . hash( 'sha256', $html ) === get_post_meta( $id, '_zrcpt_sanitized', true ), 'the stored page is the sanitized one' );
check( '12 Example Lane, Springfield, 11111' === get_post_meta( $id, '_address_full', true ) && array( '111' ) === get_post_meta( $id, '_fb_doc_numbers', false ) && array( 901, 902 ) === get_post_meta( $id, '_source_media_ids', true ) && '501' === get_post_meta( $id, '_fb_customer_id', true ), 'the record: address, invoice, photos, customer' );
check( 'jordan@example.com' === get_post_meta( $id, '_customer_email', true ), 'the email address is the billing system\'s, never the page\'s' );
check( '' === (string) get_post_meta( $id, '_approved_at', true ) && array() === ZRCPT_Test_WP::$mail, 'not approved, and nothing is emailed' );
$names = array_column( $PUT['111'] ?? array(), 'name' );
check( array( 'Lamps', 'Installation of the lamps', 'Discount', 'Receipt - Link' ) === $names && "https://app.example.com/receipt/$token/" === $PUT['111'][3]['description'], 'the receipt\'s link goes onto the invoice, after its own lines', $PUT );

/* ---------------------------------------------------------------- 2. the log */
$text = $logged();
check( false !== strpos( $text, "GEN SUMMARY: post_id=$id updated=no(new) link=yes unit_count=12 facts=lookup share_link=yes fb_linked=yes" ), 'the log says what happened', $text );
check( ! preg_match( '~' . preg_quote( $token, '~' ) . '|#/link/|/receipt/|Jordan|jordan@|Example Lane|555-0142~', $text ), 'never a link, a name, an address or a phone number', $text );

/* ---------------------------------------------------------------- 3. made again */
update_post_meta( $id, '_approved_at', '2026-03-21 08:00:00' );
update_post_meta( $id, '_approved_html_hash', hash( 'sha256', $html ) );
$PUT = array();
$r   = generate( array( '111' ), array( 2, 1 ) );
check( 'ok' === $r[0] && $id === $r[1]['post_id'] && true === $r[1]['updated'] && array( $id ) === $receipts(), 'the same receipt, not a second one', $r );
check( $token === get_post_meta( $id, '_share_token', true ) && '' === (string) get_post_meta( $id, '_approved_at', true ), 'the same link; the approval was for the old page' );
check( array() === $PUT, 'the invoice already carries the link: nothing is written to it' );
$BILL['invoices']['111']['lines'][3]['description'] = 'https://app.example.com/receipt/an-old-one-here/';
generate( array( '111' ), array( 1, 2 ) );
check( 4 === count( $PUT['111'] ?? array() ) && "https://app.example.com/receipt/$token/" === $PUT['111'][3]['description'], 'an old link on it is put right, in its place' );
check( false !== strpos( $logged(), 'REFRESHED' ) && ! preg_match( '~an-old-one-here|' . preg_quote( $token, '~' ) . '~', $logged() ), 'and neither link goes into the log', $logged() );

/* ---------------------------------------------------------------- 3b. a material in grades and colours */
check( ! isset( $d['materials'][0] ) && '' === (string) get_post_meta( $id, ZRCPT_Grades::META, true ), 'a business without grades: nothing about them is said or kept', $d );
class ZPREP_Plan_Preview {
	public static $cut = array( 'grade' => array( '' ), 'color' => array( 'white' ) );
	public static function cut_for( $name, $cid, $ref = '', $lead = 0, $until = 0, $also = array() ) { return array( 'Jordan Example', '501', '111' ) === array( $name, $cid, $ref ) && $until > strtotime( '2026-03-20' ) && $until < strtotime( '2026-03-24' ) ? self::$cut : array( 'grade' => array(), 'color' => array() ); }
	public static function cut_color_for( $name, $cid, $ref = '', $lead = 0, $until = 0, $also = array() ) { return self::cut_for( $name, $cid, $ref, $lead, $until, $also )['color'][0] ?? ''; }
}
$row = static function ( string $l, string $v ): array { return array( 'label' => $l, 'value' => $v ); };
ZRCPT_Test_WP::$options['zrcpt_cards'] = array( array(
	'title' => 'Example shade', 'match' => array( 'lamp' ), 'specifications' => array( $row( 'Finish', '?' ), $row( 'Weave', '?' ) ),
	'grades' => array( array( 'id' => 'light', 'specifications' => array( $row( 'Weave', 'Open' ) ) ), array( 'id' => 'heavy', 'match' => array( 'heavy shade' ), 'specifications' => array( $row( 'Weave', 'Close' ) ) ) ), 'usual_grade' => 'light',
	'colours' => array( array( 'id' => 'black', 'specifications' => array( $row( 'Finish', 'Black dye' ) ) ), array( 'id' => 'white', 'match' => array( 'white' ), 'specifications' => array( $row( 'Finish', 'White dye' ) ) ) ), 'usual_colour' => 'black',
) );
$key = ZRCPT_Grades::key( array( 'title' => 'Example shade' ) );
$on  = static function () use ( $id ): string { return (string) get_post_meta( $id, '_receipt_html', true ); };
$r   = generate( array( '111' ), array( 1, 2 ) );
check( array( 'Example shade: Light, White' ) === ( $r[1]['materials'] ?? null ) && array() === $r[1]['warnings'] && false !== strpos( $on(), 'White dye' ) && false !== strpos( $on(), 'Open' ) && false === strpos( $on(), 'zrcpt-grades' ), 'on Auto: what the shop cut', $r );
$r = generate( array( '111' ), array( 1, 2 ), array( 'material' => array( $key => array( 'grade' => 'heavy', 'also' => 'light', 'colour' => 'black' ) ) ) );
check( 'ok' === $r[0] && false !== strpos( $on(), 'zrcpt-grades' ) && false !== strpos( $on(), 'Material color: Black.' ) && false === strpos( $on(), 'White dye' ), 'picked: both grades, and the colour in every place', $on() );
check( array( $key => array( 'grade' => 'heavy', 'also' => 'light', 'colour' => 'black' ) ) === ZRCPT_Receipt::get_instance()->receipt_for_invoice( '111' )['material'], 'what was picked is kept: making it again starts from it' );
$was = $on();
$r   = generate( array( '111' ), array( 1, 2 ), array( 'material' => array( $key => array( 'grade' => 'marine' ) ) ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'changed after this page was opened' ) && $was === $on(), 'a choice that is no longer there makes no receipt', $r );
$r = generate( array( '111' ), array( 1, 2 ), array( 'material' => 'heavy' ) );
check( 'ok' === $r[0] && array() === ZRCPT_Receipt::get_instance()->receipt_for_invoice( '111' )['material'] && false === strpos( $on(), 'zrcpt-grades' ), 'back on Auto: nothing is kept, and the second card is gone', $r );
generate( array( '111' ), array( 1, 2 ), array( 'material' => array( $key => array( 'grade' => 'heavy', 'colour' => 'white' ) ) ) );
ZRCPT_Test_WP::$options['zrcpt_cards'][0]['grades'][1]['id'] = 'sturdy';
$r = generate( array( '111' ), array( 1, 2 ), array( 'material' => array( $key => array( 'grade' => '', 'colour' => 'white' ) ) ) );
check( 1 === count( $r[1]['warnings'] ?? array() ) && false !== strpos( $r[1]['warnings'][0], 'not in your list any more: heavy.' ), 'made again after the picked grade left the list: it is read from the job, and that is said', $r );
$r = generate( array( '111' ), array( 1, 2 ), array( 'material' => array( $key => array( 'grade' => 'sturdy', 'colour' => 'white' ) ) ) );
check( array() === ( $r[1]['warnings'] ?? null ), 'said once', $r );

// The records do not name the same grade: the page prints both, and each reader is told what their account may know.
$notes = array( 'install_notes' => json_encode( array( array( 'content' => 'she wants the heavy shade' ) ) ) );
$look  = static function ( int $uid ) use ( $id ): array {
	ZRCPT_Test_WP::$uid = $uid;
	$_POST              = array( 'nonce' => 'nonce', 'post_id' => (string) $id );
	$_REQUEST           = $_POST;
	return ZRCPT_Test_WP::run( array( ZRCPT_Receipt::get_instance(), 'ajax_receipt_detail' ) )[1]['warnings'] ?? array( '?' );
};
$r = generate( array( '111' ), array( 1, 2 ), $notes );
check( array( 'Example shade: Light and Sturdy, White' ) === $r[1]['materials'] && false !== strpos( $on(), 'the grades on record' ) && false !== strpos( $on(), 'Open' ) && false !== strpos( $on(), 'Close' ) && false === strpos( $on(), 'was used on this job' ), 'the page has both, and claims of neither that it was used', $on() );
$staff = 'Example shade: the records of this job do not name the same grade. The receipt prints each of them: Light and Sturdy. The notes of the work say Sturdy. An administrator sees which record says what. If only one was used, pick it and make the receipt again.';
$all   = 'Example shade: the records of this job do not name the same grade. The receipt prints each of them: Light and Sturdy. The shop cut Light. The notes of the work say Sturdy. If only one was used, pick it and make the receipt again.';
check( array( $staff ) === $r[1]['warnings'], 'whoever may not open Prep is told what the notes say, and not what the shop recorded', $r[1]['warnings'] );
check( array( $staff ) === $look( STAFF ), 'and reads the same when they open it for review', $look( STAFF ) );
ZRCPT_Test_WP::$caps[ BOSS ] = array( 'manage_options' );
check( array( $all ) === $look( BOSS ), 'an administrator who reviews it later sees everything', $look( BOSS ) );
check( array( $all ) === generate( array( '111' ), array( 1, 2 ), $notes, BOSS )[1]['warnings'], 'and so when they make it themselves' );
$may = array_map( array( 'ZRCPT_Grades', 'may_see' ), array( BOSS, STAFF, TABLET, 0 ) );
$none = array( 'shop' => false, 'notes' => false, 'older' => false );
check( array( array( 'shop' => true, 'notes' => true, 'older' => true ), array( 'notes' => true ) + $none, $none, $none ) == $may, 'the shared device and nobody at all are told of no source', $may );
$r = generate( array( '111' ), array( 1, 2 ), $notes + array( 'material' => array( $key => array( 'grade' => 'sturdy', 'colour' => 'white' ) ) ) );
check( array() === $r[1]['warnings'] && array() === $look( STAFF ) && false === strpos( $on(), 'zrcpt-grades' ), 'picked: one grade, and nothing is left to look at', $on() );
unset( ZRCPT_Test_WP::$options['zrcpt_cards'] );

/* ---------------------------------------------------------------- 4. the photo check */
$before = count( $receipts() );
$PUT    = array();
$r      = generate( array( '112' ), array( 1, 3 ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), '1 photo is away from this address' ), 'a photo from elsewhere stops the receipt', $r );
check( 0 === $asked( 'share_link' ) && array() === $PUT && $before === count( $receipts() ), 'before the invoice\'s link is asked for, and before anything is written', ZRCPT_Test_WP::$http );
$r = generate( array( '112' ), array( 4, 3 ), array( 'vouched_media_ids' => '[303]' ), TABLET );
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'Include anyway' ), 'the shared device may not answer for one', $r );
$r = generate( array( '115' ), array( 3 ), array( 'address' => '200 Sample Road, Springfield' ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'away from this address' ), 'the house is the billing system\'s address, not the one the page sent', $r );
check( '12 Example Lane, Northtown, 22222' === ( $r[1]['house_address'] ?? '' ), 'and the refusal names it, so that the photos can be placed by it and answered for', $r );
$r = generate( array( '115' ), array( array( 'url' => 'https://example.com/elsewhere.jpg', 'library' => true ) ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'could not be checked against the house' ), 'a photo with no record in the library is refused', $r );
$r = generate( array( '115' ), array( 5, array( 'url' => 'https://app.example.com/wp-content/uploads/2026/03/photo-1772000000003.jpg?x=1', 'library' => true ) ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), '1 photo is away from this address' ), 'one sent by its address is found in the library and checked like any other', $r );
$r = generate( array( '113' ), array( array( 'url' => 'https://app.example.com/wp-content/uploads/2026/03/photo-1772000000001.jpg', 'library' => true ) ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'already on another receipt' ), 'and a photo of another customer\'s receipt is not used again', $r );
check( $before === count( $receipts() ), 'none of these left a receipt behind' );
$r = generate( array( '112' ), array( 4, 3 ), array( 'vouched_media_ids' => '[303]' ) );
check( 'ok' === $r[0] && 2 === $r[1]['photo_count'], 'a person may answer for a photo away from the address', $r );
check( $id !== $r[1]['post_id'] && false === $r[1]['updated'] && array( '111' ) === get_post_meta( $id, '_fb_doc_numbers', false ), 'a second job at the same house: its own page', $r );
check( 1 === substr_count( $logged(), 'ZRCPT DEDUPE GUARD' ), 'and the log says so once', $logged() );

/* ---------------------------------------------------------------- 5. not confirmed as this customer's invoice */
$forget();
foreach ( array( 'an estimate with that number' => '114', 'no such invoice' => '999' ) as $label => $n ) {
	$r = generate( array( $n ), array( 4 ) );
	check( 'error' === $r[0] && 0 === strpos( $said( $r ), "The billing system did not confirm invoice #$n just now" ), "$label makes no receipt", $r );
	check( 0 === $asked( 'share_link' ), "$label: no invoice's link is asked for" );
}
$BILL['down'] = true;
$r            = generate( array( '115' ), array( 5 ) );
$BILL['down'] = false;
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'The billing system did not confirm invoice #115' ), 'the billing system is away: refused, never made from what the page sent', $r );
$BILL['any'] = '113';
$r           = generate( array( '115' ), array( 5 ) );
unset( $BILL['any'] );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'The billing system did not confirm invoice #115' ), 'an answer with another invoice in it is no answer', $r );
$r = generate( array( '111', '998', '999' ), array( 1 ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'The billing system did not confirm invoices #998, #999' ), 'one of several is not confirmed: no receipt with a part of the count', $r );
$r = generate( array( '111' ), array( 1 ), array( 'invoice_set' => json_encode( array( array( 'number' => '111', 'type' => 'estimate' ) ) ) ) ); // $more wins over the page's own fields
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'only be generated from invoices' ), 'an estimate is refused', $r );
$r = generate( array( '117' ), array( 4 ), array( 'address' => '' ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'This invoice has no street address' ), 'no address anywhere: no page', $r );
check( 1 === preg_match( '/refused: path=generate kind=zrcpt_no_address why=address user=9/', $logged() ), 'its log line carries codes only', $logged() );
check( array() === $receipts(), 'none of these left a receipt behind' );

/* ---------------------------------------------------------------- 6. several invoices, another town, the customer's record */
$r    = generate( array( '111', '112', '113' ), array( 1, 2 ) );
$both = (int) ( $r[1]['post_id'] ?? 0 );
$html = (string) get_post_meta( $both, '_receipt_html', true );
check( 'ok' === $r[0] && '16 items' === $r[1]['units_text'] && array( '111', '112' ) === get_post_meta( $both, '_fb_doc_numbers', false ), 'two invoices of one customer, one receipt; another customer\'s is left out', $r );
check( false !== strpos( $html, 'View invoice #111' ) && false !== strpos( $html, '/#/link/two222' ) && false === strpos( $html, 'Benches' ) && false === strpos( $html, '113' ), 'each has its own link, and nothing of the other customer' );
$r     = generate( array( '115' ), array( 5 ), array( 'address' => '12 Example Lane, Northtown, 22222' ) );
$other = (int) ( $r[1]['post_id'] ?? 0 );
check( 'ok' === $r[0] && $other !== $both && false !== strpos( (string) get_post_meta( $both, '_receipt_html', true ), '16 items' ), 'another job at the same street line gets its own page', $r );
check( false === strpos( (string) get_post_meta( $other, '_receipt_html', true ), '#/' ) && false !== strpos( (string) get_post_meta( $other, '_receipt_html', true ), 'Invoice number: 115' ), 'an invoice with no customer link shows its number and no button' );
check( false !== strpos( $logged(), 'no customer link for invoice #7005 (no answer)' ) && '' === (string) get_post_meta( $other, '_fb_share_link', true ), 'and no other address stands in for it', $logged() );
$r = generate( array( '116' ), array( 4 ), array( 'address' => '' ) );
check( 'ok' === $r[0] && '12 Example Lane' === $r[1]['address'], 'an invoice without an address: the customer\'s record has it', $r );
$r = generate( array( '116' ), array( 4, 3 ), array( 'address' => '200 Sample Road, Springfield' ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'away from this address' ), 'and the photos are checked against that one', $r );
$forget();
$r = generate( array( '118' ), array( 1 ), array( 'address' => '' ) );
check( 'error' === $r[0] && 0 === $asked( '/users/clients/' ), 'an invoice with an address of its own: the house is there, not at the customer\'s', $r );
$r = generate( array( '118' ), array( 1 ) );
check( 'ok' === $r[0] && '12 Example Lane, Springfield, 11111' === get_post_meta( (int) $r[1]['post_id'], '_address_full', true ), 'unless the person was shown the customer\'s, and the billing system has it', $r );
$forget();
$r = generate( array( '118' ), array( 5 ), array( 'address' => '9 Made Up Road, Northtown' ) );
check( 'ok' === $r[0] && '12 Example Lane, Northtown, 22222' === get_post_meta( (int) $r[1]['post_id'], '_address_full', true ), 'an address the billing system does not have is never printed', $r );

$forget();
$r = generate( array( '119' ), array( 1 ) );
check( 'ok' === $r[0] && '' === $r[1]['units_text'] && array( 'No count was found on this invoice, so the receipt gives none. Check it before sending.' ) === $r[1]['warnings'], 'an invoice that counts nothing: the receipt gives no count, and says so to the person', $r );
check( false !== strpos( (string) get_post_meta( (int) $r[1]['post_id'], '_receipt_html', true ), 'The work for this job is complete.' ), 'and its headline makes none up' );

/* a number that is not digits alone */
$forget();
$PUT = array();
$r   = generate( array( 'INV-2001' ), array( 1 ) );
$inv = (int) ( $r[1]['post_id'] ?? 0 );
check( 'ok' === $r[0] && '8 items' === $r[1]['units_text'] && 0 < $asked( '=INV-2001&' ) && 0 === $asked( '=2001&' ), 'it is searched for as the billing system writes it, and only so', array( $r, ZRCPT_Test_WP::$http ) );
check( false !== strpos( (string) get_post_meta( $inv, '_receipt_html', true ), 'Invoice number: INV-2001' ) && isset( $PUT['INV-2001'] ), 'the receipt names it so, and its link goes onto that invoice' );
$R->fb_sync_receipt_link( $id );
$BILL['invoices']['INV-2001']['lines'][1]['description'] = 'https://app.example.com/receipt/an-old-one-here/';
$PUT = array();
$R->fb_sync_receipt_link( $inv );
check( array( 'INV-2001' ) === array_keys( $PUT ) && $inv === ( $R->receipt_for_invoice( 'INV-2001' )['post_id'] ?? 0 ), 'a later sync finds it too', array( array_keys( $PUT ), $R->receipt_for_invoice( 'INV-2001' ) ) );
delete_post_meta( $inv, '_share_token' );
$PUT = array();
$R->fb_sync_receipt_link( $inv );
check( 1 === preg_match( '#^https://app\.example\.com/receipt/[a-z]+(?:-[a-z]+){3}/$#', (string) ( $PUT['INV-2001'][1]['description'] ?? '' ) ), 'and gives a receipt that never had a link of its own one, on the invoice too', $PUT );
$r = generate( array( 'INV-2001' ), array( 1 ) );
check( 'ok' === $r[0] && $inv === $r[1]['post_id'], 'made again: the same receipt, and its own house does not stand in its way', $r );
$r = generate( array( 'INV-2002' ), array( 4 ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'The billing system did not confirm invoice #INV-2002 just now' ), 'a refusal names it so', $r );
$r = generate( array( '2001' ), array( 4 ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'The billing system did not confirm invoice #2001 just now' ) && 0 === $asked( 'INV-2001' ), 'the same digits alone are another number', $r );
check( array( 'INV-2001' ) === get_post_meta( $inv, '_fb_doc_numbers', false ) && 'INV-2001' === get_post_meta( $inv, '_fb_doc_number', true ), 'the receipt keeps the whole number' );

/* a receipt saved when only the digits were kept */
$older = static function ( int $post_id, string $digits ): void {
	delete_post_meta( $post_id, '_fb_numbers_whole' );
	delete_post_meta( $post_id, '_fb_doc_numbers' );
	add_post_meta( $post_id, '_fb_doc_numbers', $digits );
	update_post_meta( $post_id, '_fb_doc_number', $digits );
};
$older( $inv, '2001' );
check( false === ( $R->receipt_for_invoice( 'INV-2001' )['exact'] ?? null ) && true === ( $R->receipt_for_invoice( '2001' )['exact'] ?? null ), 'an older receipt with the same digits: perhaps this invoice\'s' );
$r = generate( array( 'INV-2001' ), array( 1 ) );
check( 'ok' === $r[0] && $inv === $r[1]['post_id'] && array( 'INV-2001' ) === get_post_meta( $inv, '_fb_doc_numbers', false ) && true === ( $R->receipt_for_invoice( 'INV-2001' )['exact'] ?? null ), 'at the same house it is: the same page, with its own photos, and the whole number from then on', $r );

/* two series of numbers that share their digits */
$forget();
$BILL['invoices'] += array(
	'A-3001' => $doc( 7031, 'A-3001', 501, array( $line( 'Lamps', '5', '40.00' ) ) ),
	'B-3001' => $doc( 7032, 'B-3001', 502, array( $line( 'Shelves', '2', '90.00' ) ), array( 'street' => '200 Sample Road' ) ),
	'C-3001' => $doc( 7033, 'C-3001', 501, array( $line( 'Shelves', '3', '90.00' ) ) ),
);
photo( 21, 37.05 ); // at 200 Sample Road
$r    = generate( array( 'A-3001' ), array( 1 ) );
$a    = (int) ( $r[1]['post_id'] ?? 0 );
$page = (string) get_post_meta( $a, '_receipt_html', true );
$r    = generate( array( 'B-3001' ), array( 1 ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'already on another receipt' ), 'a photo of the one is not free for the other', $r );
$r = generate( array( 'B-3001' ), array( 3 ) );
$b = (int) ( $r[1]['post_id'] ?? 0 );
check( 'ok' === $r[0] && $a !== $b && false === $r[1]['updated'] && '' !== $page && $page === get_post_meta( $a, '_receipt_html', true ), 'another customer\'s page is not touched', $r );
check( $a === $R->receipt_for_invoice( 'A-3001' )['post_id'] && $b === $R->receipt_for_invoice( '#b-3001' )['post_id'] && null === $R->receipt_for_invoice( '3001' ), 'each is found by its own whole number' );
ZDZ_Geocoder::$precision = 'interpolated'; // a point another house's photos could correct, if it were the same house
$r = generate( array( 'A-3001' ), array( 21 ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), '1 photo ' ), 'and its house is not taken for the other\'s', $r );
ZDZ_Geocoder::$precision = 'rooftop';
$marks = array_column( $R->annotate_matches_for_receipt( array( array( 'type' => 'invoice', 'number' => 'B-3001' ), array( 'type' => 'invoice', 'number' => 'C-3001' ) ) )['matches'], 'selectable', 'number' );
check( array( 'B-3001' => false, 'C-3001' => true ) === $marks, 'Find offers the one that has no receipt yet', $marks );
$r    = generate( array( 'A-3001', 'C-3001' ), array( 1 ) );
$link = static function ( string $number ) use ( &$BILL ): string { return trim( (string) ( end( $BILL['invoices'][ $number ]['lines'] )['description'] ?? '' ) ); };
check( 'ok' === $r[0] && $a === $r[1]['post_id'] && '8 items' === $r[1]['units_text'] && $r[1]['permalink'] === $link( 'A-3001' ) && $r[1]['permalink'] === $link( 'C-3001' ), 'two of one customer on one receipt: both are counted, and both carry its link', $r );
$older( $b, '3001' );
ZRCPT_Test_WP::$posts[ $a ]->post_status = 'trash';
( function () use ( $a ) { $this->fb_sync_after_trash( $a ); } )->call( $R );
check( false === strpos( $link( 'A-3001' ) . $link( 'C-3001' ), '/receipt/' ) && false !== strpos( $link( 'B-3001' ), '/receipt/' ), 'taken away: neither invoice keeps a link that no longer opens, whatever other receipt has the same digits', array( $link( 'A-3001' ), $link( 'C-3001' ), $link( 'B-3001' ) ) );
$r = generate( array( 'C-3001' ), array( 4 ) );
check( 'ok' === $r[0] && $b !== $r[1]['post_id'] && false === $r[1]['updated'], 'the same digits at another house are another invoice', $r );

$BILL['invoices']['3001'] = $doc( 7036, '3001', 501, array( $line( 'Benches', '6', '10.00' ) ) );
$forget();
$one = (int) ( generate( array( '3001' ), array( 1 ) )[1]['post_id'] ?? 0 );
$r   = generate( array( 'A-3001' ), array( 2 ) );
check( 'ok' === $r[0] && $one > 0 && $one !== $r[1]['post_id'] && false === $r[1]['updated'], 'at one house too: 3001 and A-3001 are two jobs, and each has its page', $r );

/* Find, by a number as it is written */
$BILL['invoices'] += array( '2026-014' => $doc( 7034, '2026-014', 501, array( $line( 'Lamps', '1', '40.00' ) ) ), 'A7' => $doc( 7035, 'A7', 501, array( $line( 'Lamps', '1', '40.00' ) ) ) );
$find = static function ( string $typed ) use ( $R ): array {
	ZRCPT_Test_WP::$uid  = STAFF;
	ZRCPT_Test_WP::$http = array();
	$_POST = $_REQUEST = wp_slash( array( 'action' => 'zrcpt_smart_lookup', 'nonce' => 'nonce', 'query' => $typed ) );
	$r = ZRCPT_Test_WP::run( array( $R, 'ajax_smart_lookup' ) );
	return 'ok' === $r[0] ? array_column( $r[1]['matches'], 'number' ) : array();
};
foreach ( array( 'INV-2001' => 'INV-2001', '#INV-2001' => 'INV-2001', '2026-014' => '2026-014', 'A7' => 'A7', '111' => '111', '# 111' => '111', 'Invoice 111' => '111', 'INV-111' => '111' ) as $typed => $number ) {
	check( array( (string) $number ) === $find( (string) $typed ), "Find: $typed", ZRCPT_Test_WP::$http );
}
check( array() === $find( '999' ) && 2 === $asked( 'invoice_number]=999' ), 'digits alone are one number, not two (the search runs twice before it says there is none)', ZRCPT_Test_WP::$http );
foreach ( array( 'jordan7@example.com', 'Jordan Example', '12 Example Lane' ) as $typed ) {
	$find( $typed );
	check( 0 === $asked( '_number]=' ), "no number: $typed", ZRCPT_Test_WP::$http );
}
check( array() === $find( '2001' ) && null === $R->receipt_for_invoice( 'no number' ), 'digits that are no whole number find nothing' );

/* ---------------------------------------------------------------- 7. an uploaded invoice */
$forget();
$file = static function ( string $name ) use ( $up ) {
	file_put_contents( "$up/2026/03/upload.tmp", "%PDF-1.4\nexample" );
	return array( 'invoice_file' => array( 'name' => $name, 'type' => 'application/pdf', 'tmp_name' => "$up/2026/03/upload.tmp", 'size' => 16, 'error' => 0 ) );
};
$read = array( 'address_full' => '30 Sample Street, Sampletown', 'address_short' => '30 Sample Street', 'units_ordered' => 9, 'adjustments' => '', 'units_net' => 9, 'by_kind' => true, 'parts' => array( array( 'count' => 5, 'type' => 'lamps' ), array( 'count' => 4, 'type' => 'shelves' ) ), 'where' => array(), 'work' => array( 'Lamps and shelves' ), 'document_number' => '111' );
ZDZ_Core_LLM::$answer = array( 'json' => $read );
$r  = generate( array(), array( 4 ), array(), STAFF, $file( 'scan.pdf' ) );
$id = (int) ( $r[1]['post_id'] ?? 0 );
check( 'ok' === $r[0] && 'picture' === $r[1]['built_by'] && '30 Sample Street' === $r[1]['address'] && '5 lamps and 4 shelves' === $r[1]['units_text'], 'the receipt says what the invoice says', $r );
check( 1 === count( ZDZ_Core_LLM::$asked ) && 'read_document' === ZDZ_Core_LLM::$asked[0][0] && 'receipts' === ZDZ_Core_LLM::$asked[0][2]['caller'] && true === ZDZ_Core_LLM::$asked[0][2]['primary_only'], 'one question to the Ai, for the primary model' );
check( false === strpos( json_encode( ZDZ_Core_LLM::$asked ), 'photo-1772' ), 'no photo of the work is sent' );
check( false === $r[1]['fb_linked'] && 0 === $asked( 'share_link' ) && 0 < (int) get_post_meta( $id, '_invoice_media_id', true ), 'no invoice was looked up, so none is written to; the file is kept with the receipt', $r );
photo( 6, null );
ZDZ_Core_LLM::$answer = array( 'json' => array( 'address_full' => '30 Sample Street, Northtown' ) + $read );
$r = generate( array(), array( 6 ), array(), STAFF, $file( 'scan.pdf' ) );
check( 'ok' === $r[0] && $id !== $r[1]['post_id'] && 2 === count( $receipts() ), 'the same street in another town is another house: its own page', $r );
photo( 7, null );
$r = generate( array(), array( 7 ), array(), STAFF, $file( 'scan.pdf' ) );
check( 'ok' === $r[0] && true === $r[1]['updated'] && 2 === count( $receipts() ), 'the same house again: the same page', $r );
photo( 8, null );
ZDZ_Core_LLM::$answer = array( 'json' => array( 'address_full' => '30 Sample Street, Unit 2, Northtown' ) + $read );
$r = generate( array(), array( 8 ), array(), STAFF, $file( 'scan.pdf' ) );
check( 'ok' === $r[0] && false === $r[1]['updated'] && 3 === count( $receipts() ), 'another unit at one address: its own page', $r );
photo( 9, null );
delete_post_meta( $id, '_address_full' );
ZDZ_Core_LLM::$answer = array( 'json' => $read );
$r = generate( array(), array( 9 ), array(), STAFF, $file( 'scan.pdf' ) );
check( 'ok' === $r[0] && $id === $r[1]['post_id'] && 3 === count( $receipts() ), 'a page made before addresses were kept is used again, as it always was', $r );
$forget();
ZDZ_Core_LLM::$answer = array( 'json' => array( 'address_full' => 'Sample Street, Sampletown', 'address_short' => 'Sample Street' ) + $read );
$r = generate( array(), array( 4 ), array(), STAFF, $file( 'scan.pdf' ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'No street address was read from the invoice picture' ), 'a road without a number is not an address', $r );
ZDZ_Core_LLM::$answer = new WP_Error( 'zdz_llm_budget', 'technical words' );
$r = generate( array(), array( 4 ), array(), STAFF, $file( 'scan.pdf' ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'Reading an invoice picture is not set up' ) && false !== strpos( $logged(), 'path=generate kind=zrcpt_read_setup why=zdz_llm_budget user=9' ), 'the Ai is not set up: said plainly, and logged as codes', array( $r, $logged() ) );
$r = generate( array(), array( 4 ), array(), STAFF, $file( 'scan.exe' ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'That kind of file cannot be used' ), 'another kind of file is refused', $r );
$r = generate( array(), array( 4 ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'Find a job via lookup first' ), 'neither a job nor a file: nothing to make it from', $r );
check( array() === $receipts(), 'no refusal left a receipt behind' );
$r = generate( array( '111' ), array( 1 ), array(), STAFF, $file( 'scan.pdf' ) );
check( 'ok' === $r[0] && 'lookup' === $r[1]['built_by'] && array() === ZDZ_Core_LLM::$asked, 'a looked-up count needs no reading, even with a file', $r );

/* ---------------------------------------------------------------- 8. which address is a customer's link */
$one = 'https://my.freshbooks.com/#/link/one111';
foreach ( array(
	'as the answer usually has it'     => array( array( 'response' => array( 'result' => array( 'share_link' => array( 'share_link' => $one ) ) ) ), $one ),
	'one level up'                     => array( array( 'response' => array( 'result' => array( 'share_link' => " $one\n" ) ) ), $one ),
	'at the top'                       => array( array( 'share_link' => $one ), $one ),
	'a bare token'                     => array( array( 'share_link' => 'one111' ), '' ),
	'the staff\'s view of an invoice'  => array( array( 'share_link' => 'https://my.freshbooks.com/#/invoice/7001' ), '' ),
	'the staff\'s view of an estimate' => array( array( 'share_link' => 'https://my.freshbooks.com/#/estimate/7001' ), '' ),
	'an empty link'                    => array( array( 'share_link' => 'https://my.freshbooks.com/#/link/' ), '' ),
	'not https'                        => array( array( 'share_link' => 'http://my.freshbooks.com/#/link/one111' ), '' ),
	'another site'                     => array( array( 'share_link' => 'https://example.com/#/link/one111' ), '' ),
	'a site named like it'             => array( array( 'share_link' => 'https://my.freshbooks.com.example/#/link/one111' ), '' ),
	'markup in it'                     => array( array( 'share_link' => $one . '"<b>' ), '' ),
	'nothing'                          => array( array( 'response' => array() ), '' ),
	'no answer'                        => array( null, '' ),
) as $label => $c ) {
	check( $c[1] === ZRCPT_Receipt::share_link_from( $c[0] ), "a customer's link: $label", ZRCPT_Receipt::share_link_from( $c[0] ) );
}
$match = new ReflectionMethod( 'ZRCPT_FreshBooks', 'format_match' );
$match->setAccessible( true );
foreach ( array( 'invoice' => $BILL['invoices']['111'] + array( 'direct_links' => array( array( 'type' => 'invoice', 'token' => 'one111' ) ) ), 'estimate' => $BILL['estimates']['114'] ) as $type => $found ) {
	$m = $match->invoke( new ZRCPT_FreshBooks(), $type, $found );
	check( '' === $m['invoice_url'] && in_array( $m['number'], array( '111', '114' ), true ), "the lookup never makes one up ($type)", $m );
}

/* ---------------------------------------------------------------- the line on an invoice in another currency */
$forget();
$BILL['invoices']['120'] = $doc( 7040, '120', 501, array( $line( 'Lamps', '1', '40.00' ) ), array( 'currency_code' => 'EUR' ) );
$r = generate( array( '120' ), array( 1 ) );
check( 'ok' === $r[0] && 'EUR' === ( $PUT['120'][1]['unit_cost']['code'] ?? '' ) && 'USD' === ( $PUT['111'][3]['unit_cost']['code'] ?? '' ), 'the receipt\'s line is in the invoice\'s own currency', $PUT['120'] ?? $r );

/* ---------------------------------------------------------------- one word: a last name, a company, or a first name */
$was = ZRCPT_Test_WP::$web;
$looked = array();
ZRCPT_Test_WP::$web = static function ( string $method, string $url, array $args ) use ( $was, &$looked, &$BILL ) {
	if ( ! preg_match( '#/users/clients\?search\[(\w+)\]=([^&]+)#', $url, $m ) ) {
		return preg_match( '#/invoices/invoices\?search\[customerid\]=505#', $url ) ? array( 200, json_encode( array( 'response' => array( 'result' => array( 'invoices' => array( $BILL['invoices']['117'] ) ) ) ) ) ) : $was( $method, $url, $args );
	}
	$looked[] = $m[1];
	$hit      = array_filter( $BILL['clients'], static function ( $c ) use ( $m ) { return false !== stripos( (string) ( $c[ str_replace( '_like', '', $m[1] ) ] ?? '' ), rawurldecode( $m[2] ) ); } );
	return array( 200, json_encode( array( 'response' => array( 'result' => array( 'clients' => array_values( $hit ) ) ) ) ) );
};
$got = ( new ZRCPT_FreshBooks() )->search( array( 'type' => 'name', 'value' => 'Casey' ), array( 'include_estimates' => false ) );
check( array( '117' ) === array_column( $got['matches'], 'number' ), 'a first name alone finds the customer', $got );
$looked = array();
( new ZRCPT_FreshBooks() )->search( array( 'type' => 'name', 'value' => 'Example' ), array( 'include_estimates' => false ) );
check( ! in_array( 'fname_like', $looked, true ), 'a last name that is found asks no further', $looked );
ZRCPT_Test_WP::$web = $was;

/* ---------------------------------------------------------------- several invoices of one customer */
$forget();
$of   = static function ( string $n ) { return array( 'type' => 'invoice', 'number' => $n ); };
$tick = static function ( array $numbers ) use ( $of ) { return array_column( $GLOBALS['R']->annotate_matches_for_receipt( array_map( $of, $numbers ) )['matches'], 'suggested', 'number' ); };
check( array( '301' => true ) === $tick( array( '301' ) ), 'one invoice: ticked', $tick( array( '301' ) ) );
check( array( 302 => false, 301 => false ) === $tick( array( '301', '302' ) ), 'several: a person ticks theirs, so a tap never leaves the one they want out', $tick( array( '301', '302' ) ) );

/* ---------------------------------------------------------------- the receipts on file, and the usage records */
$forget();
ZDZ_Usage::$kept = array();
$lamps = (int) ( generate( array( '111' ), array( 1 ) )[1]['post_id'] ?? 0 );
$both  = (int) ( generate( array( '112', 'INV-2001' ), array( 2 ) )[1]['post_id'] ?? 0 );
$else  = (int) ( generate( array( '113' ), array( 3 ) )[1]['post_id'] ?? 0 );
generate( array( '111' ), array( 1 ) );
generate( array( '111' ), array( 3 ) );
check( array( array( 'receipts', 'receipt_generated', $lamps, 0 ), array( 'receipts', 'receipt_generated', $both, 0 ), array( 'receipts', 'receipt_generated', $else, 0 ) ) === ZDZ_Usage::$kept, 'a new receipt is counted; one made again or refused is not', ZDZ_Usage::$kept );
$filed = $R->receipts_for_customers( array( '501', '501', '' ) );
check( array( $both, $lamps ) === array_column( $filed, 'post_id' ) && array( array( '112', 'INV-2001' ), array( '111' ) ) === array_column( $filed, 'invoices' ), 'a customer\'s receipts, the newest first, each with all its invoices', $filed );
check( '12 Example Lane' === $filed[0]['address'] && 'March 20th, 2026' === $filed[0]['install_date'] && '501' === $filed[0]['customer_id'] && false !== strpos( $filed[0]['permalink'], '/receipt/' ), 'with its house, its day and its link', $filed[0] );
check( array() === $R->receipts_for_customers( array() ) && array() === $R->receipts_for_customers( array( '', ' ' ) ) && array() === $R->receipts_for_customers( array( '504' ) ), 'nobody has none' );
ZRCPT_Test_WP::$uid = STAFF;
$_POST = $_REQUEST = wp_slash( array( 'action' => 'zrcpt_smart_lookup', 'nonce' => 'nonce', 'query' => '113' ) );
$r = ZRCPT_Test_WP::run( array( $R, 'ajax_smart_lookup' ) );
check( array( $else ) === array_column( $r[1]['customer_receipts'] ?? array(), 'post_id' ), 'Find gives them with what it found, for its customers only', $r[1]['customer_receipts'] ?? $r );
$index = ZRCPT_Receipt::get_used_media_index( array( '111', '112' ) );
check( array( 903 => true ) === $index, 'making one receipt for two invoices again: the photos of both are free for it', $index );
ZDZ_Usage::$kept = array();
$page = (string) get_post_meta( $lamps, '_receipt_html', true );
$post = static function ( string $action, array $more ) use ( $R, $lamps ): array { $_POST = $_REQUEST = wp_slash( $more + array( 'nonce' => 'nonce', 'post_id' => (string) $lamps ) ); return ZRCPT_Test_WP::run( array( $R, $action ) ); };
$post( 'ajax_send_receipt', array() );
$post( 'ajax_approve_receipt', array( 'confirm' => '1', 'html_hash' => hash( 'sha256', 'another page' ) ) );
check( array() === ZDZ_Usage::$kept, 'a refused approval or sending is not counted', ZDZ_Usage::$kept );
$post( 'ajax_approve_receipt', array( 'confirm' => '1', 'html_hash' => hash( 'sha256', $page ) ) );
$post( 'ajax_send_receipt', array() );
check( array( array( 'receipts', 'receipt_approved', $lamps, STAFF ), array( 'receipts', 'receipt_sent', $lamps, STAFF ) ) === ZDZ_Usage::$kept, 'an approval and a sending are, for whoever pressed', ZDZ_Usage::$kept );
$mail = end( ZRCPT_Test_WP::$mail );
check( is_array( $mail ) && false !== strpos( $mail['body'], ZRCPT_Receipt::receipt_share_url( $lamps ) . '?download=pdf' ) && false !== strpos( $mail['body'], 'Download your receipt as a PDF' ), 'the email to the customer has the receipt\'s link, and the link of its PDF file', $mail['body'] ?? null );
$names = apply_filters( 'zdz_register_usage_actions', array( 'prep' => array( 'x' => 'X' ) ) );
check( array( 'receipt_generated', 'receipt_approved', 'receipt_sent', 'photos_filed' ) === array_keys( $names['receipts'] ?? array() ) && isset( $names['prep'] ), 'each has a name in the usage view', $names );

/* ---------------------------------------------------------------- photos of before the work */
$forget();
photo( 6, 37.0 );
file_put_contents( "$up/2026/03/photo-1772000000006.jpg", 'BYTES-1' ); // the same picture as photo 1, saved twice
$lib    = static function ( int ...$n ): array { return array( 'before_photo_data' => json_encode( array_map( static function ( $x ) { return array( 'id' => 900 + $x, 'library' => true ); }, $n ) ) ); };
$parts  = static function ( int $post ): array {
	$h = (string) get_post_meta( $post, '_receipt_html', true );
	preg_match_all( '/photo-177200000000(\\d)/', preg_match( '/<!--ZRCPT:BEFORE:START-->(.*?)<!--ZRCPT:BEFORE:END-->/s', $h, $b ) ? $b[1] : '', $early );
	preg_match_all( '/photo-177200000000(\\d)/', preg_match( '/<!--ZRCPT:FS_GALLERY:START-->(.*?)<!--ZRCPT:FS_GALLERY:END-->/s', $h, $f ) ? $f[1] : '', $late );
	return array( implode( '', $early[1] ), implode( '', $late[1] ) );
};
$r    = generate( array( '111' ), array( 1 ), $lib( 2, 1, 2, 6, 4 ) );
$id   = (int) ( $r[1]['post_id'] ?? 0 );
$html = (string) get_post_meta( $id, '_receipt_html', true );
check( 'ok' === $r[0] && array( '24', '1' ) === $parts( $id ), 'two galleries: a photo of the work is never also a before photo, not as a second copy either, and none is there twice', array( $r[0], $parts( $id ) ) );
check( strpos( $html, '>Before the work<' ) < strpos( $html, '>After the work<' ) && strpos( $html, '>Before the work<' ) > 0 && false === strpos( $html, 'Photos (full size)' ), 'headed before and after, before first' );
check( 1 === substr_count( $html, 'class="gallery-item"' ) && 1 === $r[1]['photo_count'], 'the page\'s own gallery and the count are those of the work' );
check( array( 902, 904 ) === get_post_meta( $id, ZRCPT_Receipt::BEFORE_META, true ) && array( 901 ) === get_post_meta( $id, '_source_media_ids', true ) && 2 === $R->receipt_for_invoice( '111' )['before'], 'each list is kept, and Find says how many before photos there are' );
check( ZRCPT_Receipt::SANITIZE_REV . ':' . hash( 'sha256', $html ) === get_post_meta( $id, '_zrcpt_sanitized', true ) && ZRCPT_Finalize::sanitize( $html ) === $html, 'the stored page is the sanitized one' );
$again = ZRCPT_Finalize::refresh_fullsize_gallery( $html, array( 'https://cdn.example.com/wp-content/uploads/2026/03/photo-1772000000001.jpg' ) );
check( $again === $html, 'removing or moving a photo of the work leaves the before photos, and the headings, as they are' );
$r = generate( array( '112' ), array( 2 ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'Those photos are already on another receipt' ), 'a before photo of one receipt is not proof for another', $r );
$r = generate( array( '112' ), array( 6 ), $lib( 1, 2 ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'The before photos are already on another receipt' ), 'nor are photos of another receipt its before photos: said, not left out in silence', $r );
$r = generate( array( '112' ), array( 6 ), $lib( 3 ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), '1 photo is away from this address' ), 'a before photo passes the same house check', $r );
$r = generate( array( '112' ), array( 6 ), array( 'before_photo_data' => json_encode( array( array( 'url' => 'https://example.com/elsewhere.jpg' ) ) ) ) );
check( 'error' === $r[0] && false !== strpos( $said( $r ), 'could not be checked against the house' ), 'and one with no record in the library is refused', $r );
$r = generate( array( '111' ), array( 1 ) );
check( 'ok' === $r[0] && $id === $r[1]['post_id'] && array( '24', '1' ) === $parts( $id ), 'made again with no word about them: they stay', $parts( $id ) );
$r = generate( array( '111' ), array( 1, 4 ) );
check( 'ok' === $r[0] && array( '2', '14' ) === $parts( $id ) && array( 902 ) === get_post_meta( $id, ZRCPT_Receipt::BEFORE_META, true ), 'one that is now a photo of the work is no before photo any more', $parts( $id ) );
$r = generate( array( '111' ), array( 1, 2 ), array( 'before_clear' => '1' ) );
check( 'ok' === $r[0] && array( '', '12' ) === $parts( $id ) && '' === (string) get_post_meta( $id, ZRCPT_Receipt::BEFORE_META, true ) && false !== strpos( (string) get_post_meta( $id, '_receipt_html', true ), 'Photos (full size)' ), 'taken off: the page is as one without', $parts( $id ) );
$file = $R->receipt_file( $id, $html );
check( false !== strpos( $file, '(Before the work)' ) && false !== strpos( $file, '(After the work)' ), 'the PDF file has both headings' );

/* ---------------------------------------------------------------- without a photo */
$forget();
$r = generate( array( '111' ), array(), array( 'no_photos' => '1' ) );
check( 'error' === $r[0] && 0 === strpos( $said( $r ), 'No photos selected' ), 'a business that has not allowed it: refused, whatever the page sent', $r );
ZRCPT_Test_WP::$options['zrcpt_options']['without_photos'] = 1;
check( 'error' === generate( array( '111' ), array() )[0], 'allowed, but nobody chose it for this receipt: refused' );
check( 'error' === generate( array( '111' ), array( array( 'id' => 999, 'library' => true ) ), array( 'no_photos' => '1' ) )[0], 'a photo that is not found is never dropped in silence' );
$r    = generate( array( '111' ), array(), array( 'no_photos' => '1' ) );
$id   = (int) ( $r[1]['post_id'] ?? 0 );
$html = (string) get_post_meta( $id, '_receipt_html', true );
check( 'ok' === $r[0] && 0 === $r[1]['photo_count'] && false !== strpos( $html, 'This receipt was made without photos of the finished work.' ) && ! preg_match( '/See the photos|class="gallery"|Photos \(full size\)/', $html ), 'the paper says so, and shows no empty gallery', $r );
$file = $R->receipt_file( $id, $html );
check( 0 === strpos( $file, '%PDF' ) && false !== strpos( $file, 'made without photos of the finished work.' ), 'and so does the file' );
generate( array( '111' ), array( 1 ) );
check( array( 901 ) === get_post_meta( $id, '_source_media_ids', true ) && false === strpos( (string) get_post_meta( $id, '_receipt_html', true ), 'made without photos' ), 'made again with a photo: as every other' );
generate( array( '111' ), array(), array( 'no_photos' => '1' ) );
check( ! isset( ZRCPT_Receipt::get_used_media_index()[901] ), 'and without it again: the photo is free for another receipt' );
unset( ZRCPT_Test_WP::$options['zrcpt_options']['without_photos'] );

/* ---------------------------------------------------------------- the name of the line on the invoice */
$forget();
$PUT = array();
$BILL['invoices']['130'] = $doc( 7050, '130', 501, array( $line( 'Lamps', '2', '40.00' ) ) );
update_option( 'zrcpt_wording', array( 'link_label' => 'Your record', 'closing_line' => 'Tax included.' ) );
$r    = generate( array( '130' ), array( 1 ) );
$html = (string) get_post_meta( (int) ( $r[1]['post_id'] ?? 0 ), '_receipt_html', true );
check( 'ok' === $r[0] && array( 'Lamps', 'Your record' ) === array_column( $PUT['130'] ?? array(), 'name' ) && false !== strpos( $html, 'Tax included.' ), 'the business\'s own name for it, and its closing line', $PUT );
update_option( 'zrcpt_wording', array( 'link_label' => 'Work record' ) );
$BILL['invoices']['130']['lines'][1]['description'] = 'https://app.example.com/receipt/an-old-one-here/';
$PUT = array();
$r   = generate( array( '130' ), array( 1 ) );
check( 2 === count( $PUT['130'] ?? array() ) && false === strpos( $PUT['130'][1]['description'], 'an-old-one' ), 'renamed again: the line written under the old name is put right, never a second one', $PUT );
check( '2 items' === ( $r[1]['units_text'] ?? '' ) && 1 === preg_match_all( '/<li>/', explode( 'What was done', (string) get_post_meta( (int) $r[1]['post_id'], '_receipt_html', true ) )[1] ?? '' ), 'and it is neither counted nor listed as work', $r[1] );
unset( ZRCPT_Test_WP::$options['zrcpt_wording'], ZRCPT_Test_WP::$options['zrcpt_link_labels'] );

/* ---------------------------------------------------------------- who */
$r = generate( array( '111' ), array( 1 ), array(), 77 );
check( 'error' === $r[0] && 'You are not allowed to do that.' === $said( $r ), 'only somebody with the app', $r );
ZRCPT_Test_WP::$nonce_ok = false;
check( 'error' === generate( array( '111' ), array( 1 ) )[0], 'and only from the page' );

finish();
