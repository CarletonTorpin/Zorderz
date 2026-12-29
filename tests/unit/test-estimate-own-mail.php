<?php
/**
 * A business without a billing system: an estimate is emailed by the site itself (ZEST_Own_Mail), shown whole before it goes,
 * only the copy that was approved, never twice in a minute, and marked as sent only when the mailer took it; the paper as a
 * PDF; and the invoice this site makes of an estimate itself.
 *
 * Standalone (its own PHP process: working hooks, and requests that end). Run: php tests/unit/test-estimate-own-mail.php
 */

require __DIR__ . '/support/estimate-site.php';

foreach ( array( 'get_user_meta', 'update_user_meta', 'add_user_meta' ) as $f ) {
	if ( ! function_exists( $f ) ) {
		if ( 'get_user_meta' === $f ) { function get_user_meta( $uid, $key = '', $single = false ) { $m = $GLOBALS['zdz_test_user_meta'][ (int) $uid ] ?? array(); return '' === $key ? array_map( static function ( $v ) { return array( $v ); }, $m ) : ( $m[ $key ] ?? '' ); } }
		if ( 'update_user_meta' === $f ) { function update_user_meta( $uid, $key, $v ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; } }
		if ( 'add_user_meta' === $f ) { function add_user_meta( $uid, $key, $v, $one = false ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; } }
	}
}
if ( ! function_exists( 'get_temp_dir' ) ) { function get_temp_dir() { return sys_get_temp_dir(); } }
if ( ! function_exists( 'wp_generate_password' ) ) { function wp_generate_password( ...$a ) { return bin2hex( random_bytes( 10 ) ); } }
if ( ! function_exists( 'get_template_directory' ) ) { function get_template_directory() { return '/nowhere'; } }
if ( ! function_exists( 'get_template_directory_uri' ) ) { function get_template_directory_uri() { return 'https://app.example.com/theme'; } }
if ( ! function_exists( 'set_url_scheme' ) ) { function set_url_scheme( $url, $scheme = null ) { return (string) $url; } }
if ( ! function_exists( 'wp_upload_dir' ) ) { function wp_upload_dir( ...$a ) { return array( 'baseurl' => 'https://app.example.com/up', 'basedir' => '/nowhere' ); } }

/** The platform's own connection: whether it is there. */
final class ZDZ_Core_FreshBooks {
	public static $on = false;
	public function is_configured() { return self::$on; }
	public function __call( $m, $a ) { return array(); }
}

const ALEX  = 61; // runs the business alone
const SAM   = 62; // sales
const RILEY = 64; // the shared device
$db = est_site_boot( array(
	ALEX  => array( 'administrator', 'AA', 'Alex Example', 'alex@example.com' ),
	SAM   => array( 'zdz_sales', 'SS', 'Sam Example', 'sam@example.com' ),
	RILEY => array( 'zdz_general', '', 'Riley', 'riley@example.com' ),
) );

function row( int $id ): array { global $wpdb; return (array) $wpdb->get_row( "SELECT * FROM wp_zest_estimates WHERE id = {$id}", ARRAY_A ); }
function made( array $over = array() ): int {
	global $wpdb;
	static $n = 0;
	$n++;
	$wpdb->insert( 'wp_zest_estimates', $over + array( 'customer_name' => 'Morgan Example', 'customer_email' => 'morgan@example.com', 'customer_phone' => '555-0142', 'customer_street' => '12 Example Street', 'customer_city' => 'Springfield', 'customer_state' => 'NY', 'customer_zip' => '00001',
		'salesperson' => 'AA', 'created_by' => ALEX, 'created_at' => current_time( 'mysql' ), 'billing_doc_num' => 'EST-000' . $n, 'billing_doc_id' => '', 'billing_cust_id' => '', 'doc_type' => 'estimate', 'status' => 'created', 'item_count' => 1,
		'items_json' => '[{"description":"Shelf install","sub_description":"","unit_price":75,"quantity":2},{"description":"Discount $10","unit_price":-10,"quantity":1,"is_discount":true}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '' ) );
	return (int) $wpdb->insert_id;
}
$went = array();
ZEST_Own_Mail::$mailer = static function ( $to, $subject, $body, $head, $with ) use ( &$went ) {
	$went[] = array( 'to' => $to, 'subject' => $subject, 'body' => $body, 'head' => $head, 'files' => array_map( 'file_get_contents', $with ), 'paths' => $with );
	return true;
};
$approve = static function ( int $id ) { return est_site_post( 'zest_approve', array( 'id' => (string) $id ) ); };
$send    = static function ( int $id ) { unset( $GLOBALS['zdz_test_transients'][ 'zest_sent_now_' . $id ] ); return est_site_post( 'zest_send', array( 'id' => (string) $id ) ); };
$state   = static function ( int $id ) { return est_site_post( 'zest_line_edits_load', array( 'id' => (string) $id ) )->data['state']; };

echo "== where it is offered\n";
update_option( 'admin_email', 'office@example.com' );
as_user( ALEX );
$id = made();
$s  = $state( $id );
ok( true === $s['may']['send'] && true === $s['own_mail'], 'no billing system: the site can email it itself', $s );
ZDZ_Core_FreshBooks::$on = true;
ok( ! ZEST_Own_Mail::offered( row( $id ) ), 'with a billing system that one sends' );
ZDZ_Core_FreshBooks::$on = false;
ok( ! ZEST_Own_Mail::offered( array( 'billing_doc_id' => '99' ) + row( $id ) ), 'nor one that is in a billing system, while it is not connected' );
ok( ! ZEST_Own_Mail::offered( array( 'doc_type' => 'invoice' ) + row( $id ) ) && ! ZEST_Own_Mail::offered( array( 'pv_test' => ALEX ) + row( $id ) ), 'nor an invoice, nor a test estimate' );

echo "== only what was approved\n";
$r = $send( $id );
ok( false === $r->ok && 'needs_approval' === $r->data['code'] && ! $went && null === row( $id )['sent_at'], 'not before it is approved', $r->data );
ok( $approve( $id )->ok, 'approved here' );
$r = est_site_post( 'zest_mail_preview', array( 'id' => (string) $id ) );
ok( $r->ok && 'morgan@example.com' === $r->data['to'] && 'Estimate-EST-0001.pdf' === $r->data['file'] && false !== strpos( $r->data['subject'], '#EST-0001' ) && false !== strpos( $r->data['text'], 'Hello Morgan Example,' ), 'the email is shown first', $r->data );
ok( ! $went && 'created' === row( $id )['status'], '  and looking sends nothing' );
$told = $r->data;
global $wpdb;
$wpdb->update( 'wp_zest_estimates', array( 'customer_email' => 'other@example.com' ), array( 'id' => $id ) );   // corrected in another window, between the question and the press
$r = est_site_post( 'zest_send', array( 'id' => (string) $id, 'to' => $told['to'] ) );
ok( false === $r->ok && 'other_address' === $r->data['code'] && ! $went && null === row( $id )['sent_at'], 'it goes only to the address that was shown', $r->data );
$wpdb->update( 'wp_zest_estimates', array( 'customer_email' => 'morgan@example.com' ), array( 'id' => $id ) );
$r    = $send( $id );
$is   = row( $id );
ok( $r->ok && 'Sent to morgan@example.com.' === $r->data['message'] && 1 === count( $went ), 'one press, one email', $r->data );
ok( 'sent' === $is['status'] && ! empty( $is['sent_at'] ), '  marked as sent', $is );
ok( $told['to'] === $went[0]['to'] && $told['subject'] === $went[0]['subject'] && $told['text'] === $went[0]['body'], '  and it is the one that was shown' );
ok( 0 === strpos( $went[0]['files']['Estimate-EST-0001.pdf'] ?? '', '%PDF-1.4' ), '  with the paper as a PDF' );
ok( ! file_exists( $went[0]['paths']['Estimate-EST-0001.pdf'] ) && ! is_dir( dirname( $went[0]['paths']['Estimate-EST-0001.pdf'] ) ), '  whose file is gone from the server afterwards' );
ok( 1 === count( preg_grep( '/^From: (?:.+ )?<[^<>]+@[^<>]+>$/', $went[0]['head'] ) ) && 1 === count( preg_grep( '/^Reply-To: /', $went[0]['head'] ) ), '  from the business, and answers come back', $went[0]['head'] );
$r = est_site_post( 'zest_send', array( 'id' => (string) $id ) );
ok( false === $r->ok && 'just_sent' === $r->data['code'] && 1 === count( $went ), 'a second press at once sends nothing', $r->data );
global $wpdb;
$wpdb->update( 'wp_zest_estimates', array( 'items_json' => '[{"description":"Shelf install","unit_price":80,"quantity":2}]' ), array( 'id' => $id ) );
$r = $send( $id );
ok( false === $r->ok && 'needs_approval' === $r->data['code'] && 1 === count( $went ), 'changed since: approved again first', $r->data );

echo "== when it does not go\n";
$id = made();
$approve( $id );
$mailer                = ZEST_Own_Mail::$mailer;
ZEST_Own_Mail::$mailer = static function () { return false; };
$r                     = $send( $id );
ok( false === $r->ok && false !== strpos( $r->data['message'], 'Nothing was marked as sent' ) && 'created' === row( $id )['status'] && null === row( $id )['sent_at'], 'the server has no mail: said, and nothing is marked', $r->data );
ZEST_Own_Mail::$mailer = static function () { throw new RuntimeException( 'morgan@example.com' ); };
ok( false === $send( $id )->ok && null === row( $id )['sent_at'], '  also when the mailer breaks' );
ZEST_Own_Mail::$mailer = $mailer;
$none = made( array( 'customer_email' => '' ) );
$approve( $none );
ok( true === $state( $none )['needs_email'] && false === $send( $none )->ok && null === row( $none )['sent_at'], 'without an address there is nowhere to send it', $state( $none ) );
$greek = made( array( 'customer_name' => "\u{391}\u{3BB}\u{3AD}\u{3BE}\u{3B7}\u{3C2}" ) );
$approve( $greek );
$went = array();
ok( $send( $greek )->ok && array() === $went[0]['files'] && false !== strpos( $went[0]['body'], '<table class="items">' ) && in_array( 'Content-Type: text/html; charset=UTF-8', $went[0]['head'], true ) && false === strpos( $went[0]['body'], 'printbtn"' ), 'letters the PDF does not have: the printed page is the email', array_slice( $went[0] ?? array(), 0, 2 ) );

echo "== who\n";
as_user( RILEY );
ok( 403 === est_site_post( 'zest_mail_preview', array( 'id' => (string) $id ) )->status && 403 === est_site_post( 'zest_send', array( 'id' => (string) $id ) )->status, 'never on the shared device' );
as_user( SAM );
ok( false === est_site_post( 'zest_mail_preview', array( 'id' => (string) $id ) )->ok, 'nor somebody else\'s' );

echo "== its invoice, made here\n";
as_user( ALEX );
$s = $state( $id );
ok( true === $s['may']['invoice'] && 0 === $s['invoice']['id'], 'offered where no billing system makes one', $s['invoice'] );
$a = est_site_post( 'zest_make_invoice', array( 'id' => (string) $id ) );
$b = est_site_post( 'zest_make_invoice', array( 'id' => (string) $id ) );
ok( $a->ok && $a->data['id'] > 0 && $a->data['id'] === $b->data['id'] && false !== strpos( $a->data['url'], '#invoice-' . $a->data['id'] ), 'pressed twice it is one invoice', array( $a->data, $b->data ) );
same( '140', (string) (float) $wpdb->get_var( 'SELECT total_amount FROM wp_zest_invoices WHERE id = ' . (int) $a->data['id'] ), 'for what the estimate comes to, the money off taken off' );
same( $a->data['number'], $state( $id )['invoice']['number'], 'and the estimate knows it' );
as_user( SAM );
$theirs = made( array( 'created_by' => SAM, 'salesperson' => 'SS' ) );
ok( false === $state( $theirs )['may']['invoice'] && 403 === est_site_post( 'zest_make_invoice', array( 'id' => (string) $theirs ) )->status, 'only by whoever keeps the invoices' );
as_user( ALEX );
$tail = static function ( int $n ) { return ZEST_Price_Book_Lines::tail( $n, 'glass' ); };
$two  = made( array( 'items_json' => json_encode( array( array( 'description' => 'Door', 'sub_description' => 'white' . $tail( 1 ), 'unit_price' => 200, 'quantity' => 1 ), array( 'description' => 'Door', 'sub_description' => 'white' . $tail( 2 ), 'unit_price' => 300, 'quantity' => 1 ) ) ) ) );
$r    = est_site_post( 'zest_make_invoice', array( 'id' => (string) $two ) );
ok( false === $r->ok && 'options' === ( $r->data['code'] ?? '' ) && 0 === (int) row( $two )['converted_invoice_id'], 'not while it offers two options of one line: the customer would pay for both', $r->data );
$void = made( array( 'status' => 'void' ) );
ok( false === est_site_post( 'zest_make_invoice', array( 'id' => (string) $void ) )->ok && false === $state( $void )['may']['invoice'], 'nor of one that is off the lists' );
ZDZ_Core_FreshBooks::$on = true;
ok( 403 === est_site_post( 'zest_make_invoice', array( 'id' => (string) $theirs ) )->status, 'nor beside a billing system' );
same( $a->data['number'], $state( $id )['invoice']['number'] ?? null, '  one that was made here before stays the estimate\'s invoice' );
ZDZ_Core_FreshBooks::$on = false;

echo "== a customer who had an estimate here\n";
$ask = static function ( string $name, string $email = '' ) { return est_site_post( 'zest_known_here', array( 'name' => $name, 'email' => $email ) )->data['found']; };
as_user( ALEX );
$wpdb->query( 'DELETE FROM wp_zest_estimates' );
made( array( 'customer_phone' => '555-0111' ) );
$new = made( array( 'customer_phone' => '555-0122' ) );
made( array( 'customer_name' => 'Morgan Example', 'customer_email' => 'other@example.com', 'customer_phone' => '555-0133' ) );
same( '555-0122', $ask( 'Somebody', 'Morgan@Example.com' )['customer']['phone'] ?? '', 'by the address, the newest' );
same( '555-0133', $ask( ' morgan  example' )['customer']['phone'] ?? '', 'by the whole name' );
same( '555-0122', $ask( 'Morgan Example', 'morgan@example.com' )['customer']['phone'] ?? '', 'the address before the name' );
made( array( 'customer_name' => 'Casey Example', 'customer_email' => '', 'customer_street' => '1 Old Street' ) );
made( array( 'customer_name' => 'Casey Example', 'customer_email' => 'casey@example.com', 'customer_street' => '2 New Street' ) );
same( '2 New Street', $ask( 'Casey Example' )['customer']['street'] ?? '', 'the newest by the name, also when an older one has no address to write to' );
same( '1 Old Street', $ask( 'Casey Example', 'another.casey@example.com' )['customer']['street'] ?? '', 'typed with an address: never the one of somebody who has another' );
same( null, $ask( 'Morgan Example', 'third@example.com' ), '  and nothing where there is only somebody else' );
same( array( null, null, null ), array( $ask( 'Morgan' ), $ask( 'Mo' ), $ask( '%' ) ), 'part of a name is nobody' );
as_user( SAM );
same( null, $ask( 'Morgan Example', 'morgan@example.com' ), 'somebody else\'s customer is not said' );
made( array( 'created_by' => SAM, 'salesperson' => 'SS', 'customer_phone' => '555-0144' ) );
same( '555-0144', $ask( 'Morgan Example' )['customer']['phone'] ?? '', '  their own is' );
as_user( RILEY );
same( 403, est_site_post( 'zest_known_here', array( 'name' => 'Morgan Example' ) )->status, 'never on the shared device' );
as_user( ALEX );
$wpdb->query( "UPDATE wp_zest_estimates SET status = 'void'" );
same( null, $ask( 'Morgan Example' ), 'nor from one that is off the lists' );
ZDZ_Core_FreshBooks::$on = true;
same( null, ZEST_Known_Here::find( 'Morgan Example', '', ALEX ), 'with a billing system its own list is searched' );
ZDZ_Core_FreshBooks::$on = false;

est_site_done( 'own email' );
