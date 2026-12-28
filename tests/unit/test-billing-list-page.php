<?php
/**
 * ZDZ_Core_FreshBooks::list_page(): one page of the billing system's list, for a reader that syncs page by page.
 *
 * Such a reader moves on after an empty page. So a page that could not be read, and an answer with no list in it (an error
 * the billing system words as a success), must throw; only a real empty list is an empty page. The same for a document
 * looked up by its number: "there is none" only when a list came back without it.
 *
 * Standalone (its own PHP process): it stands in for WordPress's HTTP functions. Run: php tests/unit/test-billing-list-page.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );

/** The kernel's settings of a connected site (made-up values). */
final class ZDZ_Core_Settings {
	public static function secret_fields(): array { return array(); }
	public static function get_fb_client_id() { return 'example'; }
	public static function get_fb_client_secret() { return 'example'; }
	public static function get_fb_access_token() { return 'example'; }
	public static function get_fb_refresh_token() { return 'example'; }
	public static function get_fb_account_id() { return 'example'; }
}
function wp_remote_request( $url, $args ) {
	$GLOBALS['sent'] = rawurldecode( $url );
	return $GLOBALS['answer'];
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

require __DIR__ . '/../bootstrap-unit.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-freshbooks.php';

$pass = 0;
$fail = 0;
function ok( $yes, string $what ): void {
	global $pass, $fail;
	if ( $yes ) {
		$pass++;
	} else {
		$fail++;
		echo "FAILED: $what\n";
	}
}
/** The page read from this answer, or the message of what was thrown. */
function page( int $code, string $body, string $resource = 'invoices' ) {
	$GLOBALS['answer'] = array( 'code' => $code, 'body' => $body );
	try {
		return ( new ZDZ_Core_FreshBooks() )->list_page( $resource, array( 'date_min' => '2026-01-01', 'date_max' => '2026-01-31', 'vis_state' => 2 ), 3 );
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
}

ok( array( 'items' => array( array( 'id' => 1 ) ), 'pages' => 4, 'total' => 301 ) === page( 200, '{"response":{"result":{"invoices":[{"id":1}],"pages":4,"total":301}}}' ), 'a page' );
ok( false !== strpos( $GLOBALS['sent'], 'invoices/invoices?page=3&per_page=100&search[date_min]=2026-01-01&search[date_max]=2026-01-31&search[vis_state]=2&include[]=lines' ), 'asked for with its window, its list and its lines' );
ok( array( 'items' => array(), 'pages' => 1, 'total' => 0 ) === page( 200, '{"response":{"result":{"invoices":[],"pages":0,"total":0}}}' ), 'an empty list is an empty page' );
foreach ( array(
	'no list in it'               => array( 200, '{"response":{"result":{"pages":1,"total":0}}}' ),
	'another list than was asked' => array( 200, '{"response":{"result":{"estimates":[],"pages":1}}}' ),
	'errors, worded as a success' => array( 200, '{"response":{"errors":[{"message":"refused"}]}}' ),
	'a message with no envelope'  => array( 200, '{"message":"Too many requests"}' ),
	'too many requests'           => array( 429, '{"message":"Too many requests"}' ),
	'the billing system is down'  => array( 503, 'Service unavailable' ),
	'not an answer at all'        => array( 200, '<html></html>' ),
) as $what => $a ) {
	$got = page( $a[0], $a[1] );
	ok( is_string( $got ) && 0 === strpos( $got, 'Billing read failed' ), $what . ' is a failed read' );
}
ok( is_string( page( 200, '{"response":{"result":{"invoices":[]}}}', 'payments' ) ), 'the same for payments' );
ok( is_array( page( 200, '{"response":{"result":{"payments":[],"pages":2}}}', 'payments' ) ), 'and a real list of them is a page' );
$full = implode( ',', array_fill( 0, 100, '{"id":1}' ) );
foreach ( array( 'an empty page behind others' => '', 'a full page' => $full ) as $what => $rows ) {
	$got = page( 200, '{"response":{"result":{"invoices":[' . $rows . ']}}}' );
	ok( is_string( $got ) && 0 === strpos( $got, 'Billing read failed' ), $what . ', and not a word on how many there are, is half an answer' );
	ok( is_array( page( 200, '{"response":{"result":{"invoices":[' . $rows . '],"pages":3}}}' ) ), $what . ' that says it is a page' );
}
ok( is_array( page( 200, '{"response":{"result":{"invoices":[{"id":1}]}}}' ) ), 'a page that is not full is the last one' );

/** The document with this number, null for none, or the message of what was thrown. */
function numbered( int $code, string $body ) {
	$GLOBALS['answer'] = array( 'code' => $code, 'body' => $body );
	try {
		return ( new ZDZ_Core_FreshBooks() )->get_document_by_number( 'invoice', '0000012' );
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
}
ok( 5 === ( numbered( 200, '{"response":{"result":{"invoices":[{"id":5,"invoice_number":"0000012","vis_state":0}]}}}' )['id'] ?? 0 ), 'a document by its number' );
ok( null === numbered( 200, '{"response":{"result":{"invoices":[]}}}' ), 'an empty list: there is no such document' );
foreach ( array( '<html></html>', '{"response":{"result":{"pages":1}}}', '{"message":"Back soon"}' ) as $body ) {
	$got = numbered( 200, $body );
	ok( is_string( $got ) && 0 === strpos( $got, 'Billing read failed' ), 'an answer without a list never says there is no such document' );
}
ok( null === numbered( 200, '{"response":{"result":{"invoices":[{"id":6,"invoice_number":"4120012","vis_state":0},{"id":7,"invoice_number":"0000012","vis_state":1}]}}}' ), 'a number that only holds it, and a deleted document, are none' );
ok( 8 === ( numbered( 200, '{"response":{"result":{"invoices":[{"id":6,"invoice_number":"4120012","vis_state":0},{"id":8,"invoice_number":"12","vis_state":0}]}}}' )['id'] ?? 0 ), 'of several, the one that has the number' );

/* what the chat says of each: "there is none" only where the billing system said so */
foreach ( array( 'ledger-access', 'invoice-doc' ) as $f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $f . '.php';
}
final class Billing_List_Doc extends ZANA_Invoice_Doc {
	/** [ was there a document, why not ] */
	public static function said( int $code, string $body ): array {
		$GLOBALS['answer'] = array( 'code' => $code, 'body' => $body );
		self::$fetcher     = static function ( $kind, $number, $all ) { return ( new ZDZ_Core_FreshBooks() )->get_document_by_number( $kind, $number, 3, $all ); };
		$d                 = self::read( 'estimate', '1042', false );
		return array( null !== $d, self::$why );
	}
}
ok( array( true, '' ) === Billing_List_Doc::said( 200, '{"response":{"result":{"estimates":[{"id":5,"estimate_number":"1042","vis_state":0}]}}}' ), 'read' );
ok( array( false, 'not_found' ) === Billing_List_Doc::said( 200, '{"response":{"result":{"estimates":[{"id":5,"estimate_number":"41042","vis_state":0}]}}}' ), 'not there' );
ok( array( false, 'billing_error' ) === Billing_List_Doc::said( 200, '{"message":"maintenance"}' ) && array( false, 'billing_error' ) === Billing_List_Doc::said( 503, '' ), 'not read is not "none"' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
