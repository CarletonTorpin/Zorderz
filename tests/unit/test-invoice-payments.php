<?php
/**
 * Invoices: what a customer's card is asked for, once, and what becomes of it. The app's own classes, down to the HTTP
 * request, with a card service and a FreshBooks invoice kept in memory:
 *
 *   1. an amount is asked for in the currency's own smallest unit, and read back, shown, mailed and exported the same
 *   2. an invoice has one payment, whichever page asks and how often; a second one that comes in all the same is kept,
 *      shown, and told to the business
 *   3. the card service's own words never reach a customer; a paid amount that is not the invoice's is said to the business
 *   4. Refund asks the card service first, about every payment of the invoice, and gives back once
 *   5. the pay page as a browser gets it: not kept by a cache, not listed, its address told to nobody; a paid one leads to
 *      the thank-you page, on this site or another; what a customer reads when there is nothing to pay; the export
 *   6. the card service's messages: any signature that fits, told again, and one that could not be written down
 *   7. the business's own words in the receipt and on the thank-you page, from its settings or an Identity Pack
 *
 * Pay links and invoices of the billing system: test-invoice-links.php. Standalone (support/invoice-world.php).
 * Run: php tests/unit/test-invoice-payments.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/invoice-world.php';

/* 5. the page as a browser gets it: this file is also the site of PHP's own small web server. The address says how the invoice stands: /<status>, or /back/<how its payment stands at the card service> for a customer who comes back from paying; /csv is the export. */
if ( 'cli-server' === PHP_SAPI ) {
	function get_query_var( $k ) { return 'zic_pay_token' === $k ? $GLOBALS['zdz_token'] : ''; }
	function status_header( $code ) { http_response_code( $code ); }
	function nocache_headers() { header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' ); }
	function wp_redirect( $to ) { header( 'Location: ' . $to, true, 302 ); }
	function check_admin_referer( $a ) { return 1; }
	define( 'ZDZ_REST_NS', 'zorderz/v1' );
	function rest_url( $p ) { return 'https://app.example.com/wp-json/' . $p; }
	fresh();
	$path = explode( '/', trim( (string) parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_PATH ), '/' ) );
	if ( 'csv' === $path[0] ) {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-csv.php';
		$inv = invoice( 25000, 'usd', array( 'client_name' => '=1+1', 'description' => '@SUM(A1)' ) );
		foreach ( array( 'pi_a', 'pi_b' ) as $id ) { ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( $id, 25000, 'usd', (int) $inv['id'] ) ); }
		$wpdb->query( "UPDATE wp_zic_payments SET refunded_cents = 5000 WHERE payment_intent_id = 'pi_a'" );
		$wpdb->query( "UPDATE wp_zic_payments SET refunded_cents = 25000 WHERE payment_intent_id = 'pi_b'" );
		$wpdb->query( 'UPDATE wp_zic_invoices SET refunded_cents = 30000' );   // as an earlier version kept it: what went back of both
		ZIC_Exports::handle_csv();
	}
	$inv = invoice( 500000, 'jpy' );
	if ( isset( $_GET['own'] ) ) {
		$GLOBALS['zdz_test_options']['zic_thanks_heading'] = 'Many thanks <b>';
		$GLOBALS['zdz_test_options']['zic_thanks_text']    = "See you soon.\n{business}";
	}
	if ( isset( $_GET['thanks'] ) ) {
		$GLOBALS['zdz_test_options']['zic_return_url'] = 'https://www.example.org/thank-you';
	}
	if ( 'back' === $path[0] ) {
		page_asks( $inv );
		if ( 'down' === $path[1] ) { ZDZ_Test_Cards::$down = true; } elseif ( 'succeeded' === $path[1] ) { ZDZ_Test_Cards::pays( 'pi_1' ); } else { ZDZ_Test_Cards::$pays['pi_1']['status'] = $path[1]; }
	} elseif ( 'none' !== $path[0] ) {
		$wpdb->update( 'wp_zic_invoices', array( 'status' => $path[0], 'client_email' => isset( $_GET['no-email'] ) ? '' : 'jordan@example.com' ), array( 'id' => $inv['id'] ) );
	}
	$zdz_token = 'none' === $path[0] ? 'nobody' : $inv['token'];
	ZIC_REST::maybe_render_payment_page();
}
require __DIR__ . '/support/privacy-view-served.php';
$server = ZDZ_Test_Kpv_Server::start( __FILE__ );
is_same( true, null !== $server, 'the page can be asked for' );
$form = '<div id="payment-element"></div>';
foreach ( $server ? array(
	// the address => its answer, what it shows, what it does not
	'pending'                             => array( 200, array( '<strong>¥5,000</strong>', $form, '<meta name="viewport" content="width=device-width,initial-scale=1">', '<button id="submit" type="button" hidden>Pay</button>', 'window.ZIC_FAILED    = false' ), array() ),
	'paid'                                => array( 200, array( 'and a receipt is on its way by email.</p>' ), array( $form, 'js.stripe.com/v3' ) ),
	'paid?no-email=1'                     => array( 200, array( 'has received it.</p>' ), array( 'on its way' ) ),
	'paid?own=1'                          => array( 200, array( '<h1>Many thanks &lt;b&gt;</h1>', "See you soon.<br />\n" ), array( 'has received it', '{business}' ) ),
	'refunded'                            => array( 200, array( 'Thank you for your payment' ), array( $form ) ),
	'check'                               => array( 200, array( 'We have received a payment for this invoice and are looking at it.' ), array( $form, 'js.stripe.com/v3', 'Thank you' ) ),
	'replaced'                            => array( 200, array( 'This pay link is closed.' ), array( $form, 'js.stripe.com/v3' ) ),
	'none'                                => array( 404, array( 'There is nothing to show at this address' ), array( $form ) ),
	'paid?thanks=1'                       => array( 302, array(), array( $form ) ),
	'back/succeeded?zic_paid=1'           => array( 200, array( 'Thank you for your payment' ), array( $form ) ),
	'back/succeeded?redirect_status=succeeded&thanks=1' => array( 302, array(), array( $form ) ),
	'back/processing?zic_paid=1'          => array( 200, array( 'A payment for this invoice is already on its way.' ), array( $form ) ),
	'back/down?redirect_status=succeeded' => array( 200, array( 'We could not tell if the payment went through.' ), array( $form ) ),
	'back/requires_payment_method?redirect_status=failed' => array( 200, array( $form, 'window.ZIC_FAILED    = true' ), array( 'Thank you' ) ),
	'back/succeeded'                      => array( 200, array( $form ), array() ),   // opened again without coming back from paying: its script asks
) : array() as $which => $shows ) {
	$page = (array) $server->send( 'GET', '/' . $which );
	$head = strtolower( str_replace( "\r", '', (string) ( $page['head'] ?? '' ) ) );
	$text = (string) ( $page['text'] ?? '' );
	is_same( $shows[0], $page['status'] ?? 0, "the page ({$which})" );
	foreach ( $shows[1] as $t ) { has( $t, $text, "the page ({$which})" ); }
	foreach ( $shows[2] as $t ) { has( $t, $text, "the page ({$which})", false ); }
	is_same( array( 1, 1, 1, 1 ), array( preg_match( '/^cache-control: private, no-store/m', $head ), preg_match( '/^x-robots-tag: noindex/m', $head ), preg_match( '/^referrer-policy: no-referrer$/m', $head ), preg_match( '#^content-security-policy: .*frame-src [^;]*https://hooks\.stripe\.com#m', $head ) ), "the page ({$which}): not kept, not listed, no referrer, and a bank's own check may open in it" );
	if ( 302 === $shows[0] ) {
		has( "\nlocation: https://www.example.org/thank-you", $head, "the page ({$which}): to the business's own page on another host" );
	}
}
if ( $server ) {
	$csv = array_map( static function ( $l ) { return str_getcsv( $l, ',', '"', '' ); }, array_filter( explode( "\n", (string) ( ( (array) $server->send( 'GET', '/csv' ) )['text'] ?? '' ) ) ) );
	$row = 2 === count( $csv ) && count( $csv[0] ) === count( $csv[1] ) ? array_combine( $csv[0], $csv[1] ) : array();
	is_same( array( "'=1+1", "'@SUM(A1)", '250.00', '50.00', 'paid' ), array( $row['client_name'] ?? null, $row['description'] ?? null, $row['amount'] ?? null, $row['refunded'] ?? null, $row['status'] ?? null ), 'the export: a name that begins like a formula stays a name, and what went back is that of the payment the invoice is paid by' );
	$server->stop();
}

/* 1. every currency in its own smallest unit */
foreach ( array(
	// typed, currency => hundredths kept, asked of the card service, written, in a file
	array( '120', 'USD', 12000, 12000, '$120.00', '120.00' ),
	array( '120.5', 'GBP', 12050, 12050, '£120.50', '120.50' ),
	array( '5000', 'JPY', 500000, 5000, '¥5,000', '5000' ),
	array( '60000', 'KRW', 6000000, 60000, '₩60,000', '60000' ),
	array( '5.12', 'KWD', 512, 5120, 'KWD 5.120', '5.120' ),
	array( '500', 'ISK', 50000, 50000, 'ISK 500', '500' ),
	array( '5000', 'UGX', 500000, 500000, 'UGX 5,000', '5000' ),
	array( '1000.5', 'HUF', 100050, 100050, 'HUF 1,000.50', '1000.50' ),
	array( '300', 'TWD', 30000, 30000, 'TWD 300.00', '300.00' ),
	array( '7000', 'MGA', 700000, 7000, 'MGA 7,000.00', '7000.00' ),
) as $c ) {
	fresh();
	$h = ZIC_Money::read( $c[0], $c[1] );
	is_same( $c[2], $h, "{$c[1]}: kept in hundredths" );
	$inv = invoice( (int) $h, strtolower( $c[1] ) );
	page_asks( $inv );
	$asked = ZDZ_Test_Cards::made()[0][2];
	is_same( array( (string) $c[3], strtolower( $c[1] ) ), array( $asked['amount'], $asked['currency'] ), "{$c[1]}: asked of the card service" );
	is_same( $c[4], ZIC_Money::text( $inv['amount_cents'], $inv['currency'] ), "{$c[1]}: on the page" );
	is_same( $c[5], ZIC_Money::plain( $inv['amount_cents'], $inv['currency'] ), "{$c[1]}: in the file" );
	is_same( 'first', ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::pays( 'pi_1' ) ), "{$c[1]}: paid" );
	is_same( array( 'paid', (string) $c[2] ), array( row( $inv['id'] )['status'], payments( $inv['id'] )[0]['amount_cents'] ), "{$c[1]}: what came in reads as what was asked" );
	$sum = 0 === strpos( $c[4], $c[1] ) ? $c[4] : $c[4] . ' ' . $c[1];
	has( 'Amount: ' . $sum . "\n", $zdz_mail[0][2], "{$c[1]}: the customer's receipt" );
	is_same( 'Payment: ' . $c[4] . ' · Invoice #' . $inv['id'], $zdz_mail[1][1], "{$c[1]}: the business's notice" );
	has( 'Asked:', $zdz_mail[1][2], "{$c[1]}: nothing odd about it", false );
	is_same( array( 'success', $c[4] . ' was given back on invoice #' . $inv['id'] . ' (Morgan Example).' ), refund( payments( $inv['id'] )[0]['id'], $c[0] ), "{$c[1]}: given back" );
	is_same( array( 1, $c[3] ), array( count( ZDZ_Test_Cards::$refunds ), ZDZ_Test_Cards::gone( 'pi_1' ) ), "{$c[1]}: the refund, in the same unit" );
	is_same( array( 'refunded', (string) $c[2] ), array( row( $inv['id'] )['status'], row( $inv['id'] )['refunded_cents'] ), "{$c[1]}: the invoice says so" );
}
is_same( array( null, null, null, null, null ), array( ZIC_Money::read( '50.5', 'JPY' ), ZIC_Money::read( '5.125', 'KWD' ), ZIC_Money::read( '12.345', 'USD' ), ZIC_Money::read( '1,200', 'USD' ), ZIC_Money::read( '-5', 'USD' ) ), 'what is no amount of a currency is not rounded' );
is_same( array( 5000, 1210, 0 ), array( ZIC_Money::read( '50.00', 'JPY' ), ZIC_Money::read( '12.1', 'USD' ), ZIC_Money::read( '0', 'USD' ) ), 'and what is one, is read' );
fresh();
is_same( 'unavailable', err( page_asks( invoice( 5050, 'jpy' ) ) ), 'half a yen is never charged' );
is_same( array(), ZDZ_Test_Cards::$log, 'nor asked for' );

// the platform's own part, in whole steps of the currency
$GLOBALS['zdz_test_options']['zic_platform_fee_percent']     = '0.5';
$GLOBALS['zdz_test_options']['zic_stripe_connected_account'] = 'acct_1';
foreach ( array( array( 25000, 'usd', '125' ), array( 517700, 'jpy', '26' ), array( 512, 'kwd', '30' ), array( 1000000, 'isk', '5000' ) ) as $c ) {
	fresh();
	page_asks( invoice( $c[0], $c[1] ) );
	is_same( $c[2], ZDZ_Test_Cards::made()[0][2]['application_fee_amount'], $c[1] . ': the platform fee' );
}
unset( $GLOBALS['zdz_test_options']['zic_platform_fee_percent'], $GLOBALS['zdz_test_options']['zic_stripe_connected_account'] );

/* 2. one invoice, one payment */
fresh();
$inv = invoice( 25000, 'usd' );
$a   = page_asks( $inv );
$b   = page_asks( $inv );
is_same( array( 'client_secret' => 'pi_1_secret' ), $a, 'the first page gets a payment' );
is_same( $a, $b, 'the second page gets the same one' );
is_same( 1, count( ZDZ_Test_Cards::$pays ), 'there is one payment' );
is_same( 'pi_1', row( $inv['id'] )['payment_intent_id'], 'its id is kept while it is not paid yet' );
is_same( array(), $wpdb->held, 'no lock is left behind' );
$sent = ZDZ_Test_Cards::made()[0];
is_same( array( '', false ), array( $sent[3], strpos( json_encode( $sent ), $inv['token'] ) ), 'no key goes with it (an error under a key stays for a day), nor the secret of the pay page' );
// two pages at the very same moment, where the second could not wait: it notes its payment first
fresh();
$inv          = invoice( 25000, 'usd' );
$wpdb->before = array( '/^UPDATE wp_zic_invoices SET payment_intent_id/', static function () use ( $inv, &$b ) { $b = page_asks( $inv ); } );
$a            = page_asks( $inv );
is_same( array( $a, array( 'canceled', 'requires_payment_method' ) ), array( $b, array_column( ZDZ_Test_Cards::$pays, 'status' ) ), 'asked twice at once: both get one payment, and the other is cancelled' );
// an error of the card service that passes does not close the page
fresh();
$inv                  = invoice( 25000, 'usd' );
ZDZ_Test_Cards::$next = array( 500, array( 'error' => array( 'message' => 'try later' ) ) );
is_same( 'unavailable', err( page_asks( $inv ) ), 'an error' );
is_same( array( 'client_secret' => 'pi_1_secret' ), page_asks( $inv ), 'and the next page is well' );
// the invoice is paid or closed while a payment is started
foreach ( array( 'paid' => 'settled', 'replaced' => 'replaced', 'check' => 'check' ) as $status => $code ) {
	fresh();
	$inv          = invoice( 25000, 'usd' );
	$wpdb->before = array( '/^UPDATE wp_zic_invoices SET payment_intent_id/', static function ( $db ) use ( $inv, $status ) { $db->update( 'wp_zic_invoices', array( 'status' => $status ), array( 'id' => $inv['id'] ) ); } );
	is_same( array( $code, 'canceled' ), array( err( page_asks( $inv ) ), ZDZ_Test_Cards::$pays['pi_1']['status'] ), "$status meanwhile: said, and the payment nobody can use is cancelled" );
}
// the database takes nothing: no form is shown
fresh();
$inv        = invoice( 25000, 'usd' );
$wpdb->fail = array( '/^UPDATE wp_zic_invoices SET payment_intent_id/' );
is_same( array( 'unavailable', 'canceled' ), array( err( page_asks( $inv ) ), ZDZ_Test_Cards::$pays['pi_1']['status'] ), 'a payment that could not be noted is given to nobody' );
// under way, paid without word of it, closed, and unknown
fresh();
$inv = invoice( 25000, 'usd' );
page_asks( $inv );
ZDZ_Test_Cards::$pays['pi_1']['status'] = 'processing';
is_same( 'under_way', err( page_asks( $inv ) ), 'a payment being worked on is not started again' );
is_same( 409, page_asks( $inv )->get_error_data()['status'], 'and says 409' );
ZDZ_Test_Cards::pays( 'pi_1' );
is_same( 'settled', err( page_asks( $inv ) ), 'paid, though no message came' );
is_same( array( 'paid', 1, 2 ), array( row( $inv['id'] )['status'], count( payments( $inv['id'] ) ), count( $zdz_mail ) ), 'and it is recorded by that' );
is_same( 'known', ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::pays( 'pi_1' ) ), 'the message that comes later changes nothing' );
is_same( array( 1, 2 ), array( count( payments( $inv['id'] ) ), count( $zdz_mail ) ), 'no second row, no second letter' );
is_same( 'settled', err( page_asks( $inv ) ), 'a paid invoice takes no payment' );
fresh();
$inv = invoice( 25000, 'usd' );
page_asks( $inv );
ZDZ_Test_Cards::$pays['pi_1']['status'] = 'canceled';
is_same( array( 'client_secret' => 'pi_2_secret' ), page_asks( $inv ), 'a closed payment gives way to a new one' );
unset( ZDZ_Test_Cards::$pays['pi_2'] );
ZDZ_Test_Cards::$pays['pi_x'] = array();
is_same( array( 'client_secret' => 'pi_3_secret' ), page_asks( $inv ), 'so does one the card service does not know (the keys were changed)' );
// the account it goes to was changed since: the old one is closed first
$GLOBALS['zdz_test_options']['zic_stripe_connected_account'] = 'acct_2';
$r = page_asks( $inv );
is_same( array( 'canceled', true ), array( ZDZ_Test_Cards::$pays['pi_3']['status'], isset( $r['client_secret'] ) && 'pi_3_secret' !== $r['client_secret'] ), 'a payment to another account is closed, then a new one started' );
unset( $GLOBALS['zdz_test_options']['zic_stripe_connected_account'] );

// two payments all the same (a page left open since an earlier version, or one made by hand)
fresh();
$inv = invoice( 25000, 'usd' );
$pi  = array( 'amount' => 25000, 'amount_received' => 25000, 'currency' => 'usd', 'status' => 'succeeded', 'metadata' => array( 'invoice_id' => $inv['id'] ) );
is_same( 'first', ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( 'pi_a', 25000, 'usd', (int) $inv['id'] ) ), 'the first' );
$zdz_mail = array();
is_same( 'again', ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( 'pi_b', 25000, 'usd', (int) $inv['id'] ) ), 'the second' );
is_same( array( 'paid', 'pi_a', 2 ), array( row( $inv['id'] )['status'], row( $inv['id'] )['payment_intent_id'], count( payments( $inv['id'] ) ) ), 'both are kept, the invoice stays as the first one left it' );
is_same( array( 1, 'office@example.com' ), array( count( $zdz_mail ), $zdz_mail[0][0] ), 'the business is told, and nobody else' );
has( 'Paid twice: invoice #' . $inv['id'] . ', $250.00 USD to give back', $zdz_mail[0][1], 'what about' );
has( 'pi_b', $zdz_mail[0][2], 'which payment' );
is_same( 'known', ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::$pays['pi_b'] ), 'told again: nothing new' );
is_same( 1, count( $zdz_mail ), 'and no second letter about it' );
$two = payments( $inv['id'] );
$is  = ZIC_Payment_Engine::standing( row( $inv['id'] ), $two );
is_same( array( 'pi_a', array( 'pi_b' ) ), array( $is['by']['payment_intent_id'], array_column( $is['extra'], 'payment_intent_id' ) ), 'the invoice is paid by the first, and the second is to give back' );
is_same( array( (int) $inv['id'] ), array_map( 'intval', array_column( ZIC_DB::paid_more_than_once(), 'id' ) ), 'it is found' );
is_same( 'success', refund( $two[1]['id'], '250' )[0], 'the second is given back' );
is_same( array( 0, 25000 ), array( ZDZ_Test_Cards::gone( 'pi_a' ), ZDZ_Test_Cards::gone( 'pi_b' ) ), 'on that payment, not on the first' );
is_same( array( '0', '25000', 'paid', '0' ), array( payments( $inv['id'] )[0]['refunded_cents'], payments( $inv['id'] )[1]['refunded_cents'], row( $inv['id'] )['status'], row( $inv['id'] )['refunded_cents'] ), 'the invoice stays paid by the first, with nothing of it given back' );
is_same( array(), ZIC_Payment_Engine::standing( row( $inv['id'] ), payments( $inv['id'] ) )['extra'], 'and nothing more is to give back' );
// the first of two goes back: the other one is then what the client paid
fresh();
$inv = invoice( 25000, 'usd' );
foreach ( array( 'pi_a', 'pi_b' ) as $id ) { ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( $id, 25000, 'usd', (int) $inv['id'] ) ); }
is_same( array( 'success', '$250.00 was given back on invoice #' . $inv['id'] . ' (Morgan Example). The invoice is still paid, by its other payment of $250.00.' ), refund( payments( $inv['id'] )[0]['id'], '250' ), 'the first of two goes back: the page says what the invoice is paid by now' );
is_same( array( 'paid', 'pi_b', '0', array() ), array( row( $inv['id'] )['status'], row( $inv['id'] )['payment_intent_id'], row( $inv['id'] )['refunded_cents'], ZIC_Payment_Engine::standing( row( $inv['id'] ), payments( $inv['id'] ) )['extra'] ), 'and nobody is asked to give that one back too' );
// as an earlier version left it: the last payment settled the invoice, and that one went back
$by = static function ( string $kept ) { return ZIC_Payment_Engine::standing( array( 'status' => 'refunded', 'payment_intent_id' => $kept, 'amount_cents' => 100, 'refunded_cents' => 100, 'currency' => 'usd' ), array(
	array( 'id' => 1, 'payment_intent_id' => 'pi_a', 'amount_cents' => 100, 'refunded_cents' => 'pi_a' === $kept ? 100 : 0, 'currency' => 'usd' ),
	array( 'id' => 2, 'payment_intent_id' => 'pi_b', 'amount_cents' => 100, 'refunded_cents' => 'pi_b' === $kept ? 100 : 0, 'currency' => 'usd' ),
) ); };
is_same( array( 'pi_a', 'paid', 0 ), array( $by( 'pi_b' )['by']['payment_intent_id'], $by( 'pi_b' )['status'], count( $by( 'pi_b' )['extra'] ) ), 'a payment from before it is what the client paid' );
is_same( array( 'pi_a', 'refunded', 1 ), array( $by( 'pi_a' )['by']['payment_intent_id'], $by( 'pi_a' )['status'], count( $by( 'pi_a' )['extra'] ) ), 'one from after it has to go back too' );
// a payment for an invoice that was paid and given back
fresh();
$inv = invoice( 25000, 'usd' );
ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( 'pi_a', 25000, 'usd', (int) $inv['id'] ) );
refund( payments( $inv['id'] )[0]['id'], '250' );
$zdz_mail = array();
is_same( 'again', ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( 'pi_b', 25000, 'usd', (int) $inv['id'] ) ), 'another payment after the refund' );
$is = ZIC_Payment_Engine::standing( row( $inv['id'] ), payments( $inv['id'] ) );
is_same( array( 'refunded', array( 'pi_b' ) ), array( $is['status'], array_column( $is['extra'], 'payment_intent_id' ) ), 'has to go back too' );
has( 'and given back already, and another payment has come in', $zdz_mail[0][2] ?? '', 'and the letter says that the first one went back' );
// the payment that a page shows is cancelled when another one pays the invoice
fresh();
$inv = invoice( 25000, 'usd' );
page_asks( $inv );
ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( 'pi_hand', 25000, 'usd', (int) $inv['id'] ) );
is_same( 'canceled', ZDZ_Test_Cards::$pays['pi_1']['status'], 'nobody can pay the one that was waiting' );

// a second site on the same account, with an invoice of the same number
fresh();
$inv = invoice( 25000, 'usd' );
is_same( 'not_ours', ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], array( 'id' => 'pi_other', 'metadata' => array( 'invoice_id' => $inv['id'], 'invoice_ref' => 'of-another-site' ) ) + $pi ), 'another site\'s payment is not this one\'s' );
is_same( 'not_ours', ZIC_Payment_Engine::record_payment_succeeded( 999, array( 'id' => 'pi_other' ) + $pi ), 'nor one for an invoice nobody has' );
is_same( array( 'pending', 0 ), array( row( $inv['id'] )['status'], count( $zdz_mail ) ), 'nothing is recorded, nobody is written to' );

/* 3. what the card service says, and a paid amount that is another one */
fresh();
$inv                  = invoice( 25000, 'usd' );
ZDZ_Test_Cards::$next = array( 401, array( 'error' => array( 'message' => 'Invalid API Key provided: sk_live_********1234' ) ) );
$r = page_asks( $inv );
is_same( array( 'unavailable', 503 ), array( err( $r ), $r->get_error_data()['status'] ), 'it could not be started' );
has( 'sk_live', json_encode( array( $r->get_error_message(), $r->get_error_data() ) ), 'the customer never reads the card service\'s words', false );
has( 'charged', $r->get_error_message(), 'nor a promise about a charge that nobody could look up', false );
has( 'sk_live', (string) file_get_contents( $zdz_log ), 'nor does the log keep them', false );
has( 'the payment of invoice #' . $inv['id'] . ' could not be started (create: stripe_http, HTTP 401)', (string) file_get_contents( $zdz_log ), 'the log says which and why' );
page_asks( $inv );
ZDZ_Test_Cards::$next = 'down';
is_same( array( 'unavailable', 1 ), array( err( page_asks( $inv ) ), count( ZDZ_Test_Cards::$pays ) ), 'a payment that cannot be read is never doubled' );

foreach ( array( array( 'pi_less', 2500, 'usd', 'asked $250.00 USD, got $25.00 USD' ), array( 'pi_eur', 25000, 'eur', 'asked $250.00 USD, got €250.00 EUR' ) ) as $c ) {
	fresh();
	$inv = invoice( 25000, 'usd' );
	is_same( 'first', ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( $c[0], $c[1], $c[2], (int) $inv['id'] ) ), $c[0] );
	is_same( 'check', row( $inv['id'] )['status'], "$c[0]: not what it asks is not simply paid" );
	is_same( array( 1, 'office@example.com' ), array( count( $zdz_mail ), $zdz_mail[0][0] ), "$c[0]: the business is told, and the customer gets no receipt" );
	has( 'Check this payment: invoice #' . $inv['id'] . ' ' . $c[3], $zdz_mail[0][1], "$c[0]: both amounts" );
	is_same( 'check', err( page_asks( $inv ) ), "$c[0]: the whole amount is not asked for on top" );
}
fresh();
$inv = invoice( 25000, 'usd' );
ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::other( 'pi_more', 30000, 'usd', (int) $inv['id'] ) );
is_same( 'paid', row( $inv['id'] )['status'], 'more than it asks is paid' );
has( "Amount: \$300.00\nAsked: \$250.00\n", $zdz_mail[1][2], 'and the business reads both' );

// rows from before: yen as the card service counted them
fresh();
foreach ( array( array( 1, 'pi_y', 500000, 100, 'jpy' ), array( 2, 'pi_d', 5120, 0, 'kwd' ), array( 3, 'pi_u', 12000, 0, 'usd' ), array( 4, 'pi_i', 50000, 0, 'isk' ) ) as $o ) {
	$wpdb->insert( 'wp_zic_payments', array( 'invoice_id' => $o[0], 'payment_intent_id' => $o[1], 'amount_cents' => $o[2], 'refunded_cents' => $o[3], 'currency' => $o[4], 'status' => 'succeeded', 'created_at' => '2026-05-01 00:00:00' ) );
}
ZIC_DB::payments_to_hundredths();
ZIC_DB::payments_to_hundredths();
is_same( array( '50000000/10000', '512/0', '12000/0', '50000/0' ), array_map( static function ( $r ) { return (int) $r['amount_cents'] . '/' . (int) $r['refunded_cents']; }, $wpdb->get_results( 'SELECT * FROM wp_zic_payments ORDER BY id' ) ), 'converted once, and only where the unit was another' );
is_same( array( '50000000/10000', '512/0', '12000/0', '50000/0' ), array_map( static function ( $o ) {
	$r = ZIC_DB::payment_from_earlier( array( 'amount_cents' => (string) $o[0], 'refunded_cents' => (string) $o[1], 'currency' => $o[2], 'status' => 'succeeded' ) );
	return $r['amount_cents'] . '/' . $r['refunded_cents'];
}, array( array( 500000, 100, 'jpy' ), array( 5120, 0, 'kwd' ), array( 12000, 0, 'usd' ), array( 50000, 0, 'isk' ) ) ), 'and so is one that comes in later, out of an earlier version\'s Company Data file' );
is_same( array( ZIC_DB::class, 'payment_from_earlier' ), ( include dirname( __DIR__, 2 ) . '/zorderz-apps/apps/invoice/company-data.php' )['older']['zic_payments'], 'which the import asks for' );

/* 4. giving back */
/** A paid invoice of $250.00, by its pay page: [ its id, its payment's ]. */
function paid_invoice(): array {
	fresh();
	$inv = invoice( 25000, 'usd' );
	page_asks( $inv );
	ZIC_Payment_Engine::record_payment_succeeded( $inv['id'], ZDZ_Test_Cards::pays( 'pi_1' ) );
	$GLOBALS['zdz_mail'] = array();
	return array( (int) $inv['id'], (int) payments( $inv['id'] )[0]['id'] );
}
list( $i, $p ) = paid_invoice();
$drawn = ZIC_Refunds::seen( payments( $i ) );
is_same( array( 'success', '$100.00 was given back on invoice #' . $i . ' (Morgan Example).' ), refund( $p, '100' ), 'a part' );
is_same( array( 'paid', '10000', 'partly refunded' ), array( row( $i )['status'], row( $i )['refunded_cents'], ZIC_Admin::status_words( 'paid', 10000 ) ), 'the invoice is partly refunded, and still paid' );
is_same( array( 'warning', 'Nothing more was given back on invoice #' . $i . ' (Morgan Example): $100.00 went back since your page was drawn. This is how it stands now. If there is more to give, press Refund again.' ), refund( $p, '100', $drawn ), 'pressed twice, or in another window: once' );
is_same( 10000, ZDZ_Test_Cards::gone( 'pi_1' ), 'and once at the card service' );
has( 'at most $150.00 of this payment can be given back', refund( $p, '150.01' )[1], 'not more than is left' );
has( 'at most $150.00', refund( $p, '0' )[1], 'nor nothing' );
has( 'at most two digits', refund( $p, '12.345' )[1], 'nor what is no amount' );
is_same( 'error', refund( 999, '1' )[0], 'a payment nobody knows' );
is_same( 'success', refund( $p, '150' )[0], 'the rest' );
is_same( array( 'refunded', '25000' ), array( row( $i )['status'], row( $i )['refunded_cents'] ), 'all of it went back' );
is_same( array( 'success', 'The card service says the same as this page about invoice #' . $i . ' (Morgan Example). Nothing was given back just now.' ), refund( $p, '', null, true ), 'Check with the card service' );
ZDZ_Test_Cards::$refunds[1]['status'] = 'failed';   // at the bank, days later
is_same( 'warning', refund( $p, '', null, true )[0], 'a refund that failed since' );
is_same( array( 'paid', '10000' ), array( row( $i )['status'], row( $i )['refunded_cents'] ), 'puts the page right' );
// given back at the card service itself: the rows are put right, and nothing goes back on that press
list( $i, $p ) = paid_invoice();
ZDZ_Test_Cards::$refunds[] = array( 'id' => 're_x', 'pi' => 'pi_1', 'amount' => 20000, 'status' => 'succeeded' );
$r = refund( $p, '250' );
is_same( array( 'warning', 20000, '20000' ), array( $r[0], ZDZ_Test_Cards::gone( 'pi_1' ), row( $i )['refunded_cents'] ), 'what went back elsewhere is not given again' );
has( 'The card service says that $200.00 of this payment is given back, not $0.00. This page now says so too. If there is more to give, press Refund again.', $r[1], 'and said' );
// two payments, and the one to give back is the only one left
list( $i, $p ) = paid_invoice();
ZIC_Payment_Engine::record_payment_succeeded( $i, ZDZ_Test_Cards::other( 'pi_b', 25000, 'usd', $i ) );
ZDZ_Test_Cards::$refunds[] = array( 'id' => 're_x', 'pi' => 'pi_1', 'amount' => 25000, 'status' => 'succeeded' );
$r = refund( payments( $i )[1]['id'], '250' );
is_same( array( 'warning', 0, 'paid', 'pi_b' ), array( $r[0], ZDZ_Test_Cards::gone( 'pi_b' ), row( $i )['status'], row( $i )['payment_intent_id'] ), 'the first went back elsewhere: the second is what the client paid, and stays' );
// rows of an earlier version: one refund written on every payment
fresh();
$inv = invoice( 25000, 'usd' );
$i   = (int) $inv['id'];
foreach ( array( 'pi_a', 'pi_b' ) as $id ) { ZIC_Payment_Engine::record_payment_succeeded( $i, ZDZ_Test_Cards::other( $id, 25000, 'usd', $i ) ); }
$wpdb->query( "UPDATE wp_zic_payments SET refunded_cents = 25000 WHERE invoice_id = $i" );
$wpdb->query( "UPDATE wp_zic_invoices SET refunded_cents = 25000, status = 'refunded', payment_intent_id = 'pi_b' WHERE id = $i" );
ZDZ_Test_Cards::$refunds[] = array( 'id' => 're_x', 'pi' => 'pi_b', 'amount' => 25000, 'status' => 'succeeded' );
refund( payments( $i )[0]['id'], '', null, true );
is_same( array( 'paid', 'pi_a', '0', '25000' ), array( row( $i )['status'], row( $i )['payment_intent_id'], payments( $i )[0]['refunded_cents'], payments( $i )[1]['refunded_cents'] ), 'the card service says which of them went back' );
// a payment of another account, or of test keys: its "nothing given back" is not believed
list( $i, $p ) = paid_invoice();
$wpdb->query( "UPDATE wp_zic_payments SET refunded_cents = 25000 WHERE id = $p" );
unset( ZDZ_Test_Cards::$pays['pi_1'] );
is_same( array( 'error', '25000' ), array( refund( $p, '', null, true )[0], payments( $i )[0]['refunded_cents'] ), 'a payment this account does not know changes nothing here' );
// lost answers, and refusals
$back = '~^POST /v1/refunds~';
list( $i, $p ) = paid_invoice();
ZDZ_Test_Cards::$next = 'lost';
ZDZ_Test_Cards::$when = $back;
is_same( array( 'success', 10000 ), array( refund( $p, '100' )[0], ZDZ_Test_Cards::gone( 'pi_1' ) ), 'the answer was lost, but the card service shows it' );
list( $i, $p ) = paid_invoice();
ZDZ_Test_Cards::$next = 'down';
ZDZ_Test_Cards::$when = $back;
has( 'it is not certain that $100.00 was given back', refund( $p, '100' )[1], 'no answer, and nothing shown' );
is_same( array( 'success', 10000 ), array( refund( $p, '100' )[0], ZDZ_Test_Cards::gone( 'pi_1' ) ), 'the same press again gives it once' );
$keys = array_column( array_filter( ZDZ_Test_Cards::$log, static function ( $l ) { return 'POST' === $l[0] && '/v1/refunds' === $l[1]; } ), 3 );
is_same( array( 2, 1, 0 ), array( count( $keys ), count( array_unique( $keys ) ), strpos( $keys[0] ?? '', 'zic-refund-' ) ), 'under one key' );
list( $i, $p ) = paid_invoice();
ZDZ_Test_Cards::$next = array( 400, array( 'error' => array( 'code' => 'balance_insufficient', 'message' => 'Insufficient funds in your account.' ) ) );
ZDZ_Test_Cards::$when = $back;
has( 'the card service said: HTTP 400: Insufficient funds in your account.', refund( $p, '100' )[1], 'refused: why, for the office' );
is_same( array( 'success', 10000 ), array( refund( $p, '100' )[0], ZDZ_Test_Cards::gone( 'pi_1' ) ), 'and another try is another ask' );
list( $i, $p ) = paid_invoice();
ZDZ_Test_Cards::$next = array( 500, array( 'error' => array( 'message' => 'sorry' ) ) );
ZDZ_Test_Cards::$when = $back;
is_same( 'error', refund( $p, '100' )[0], 'an error of the card service' );
is_same( array( 'success', 10000 ), array( refund( $p, '100' )[0], ZDZ_Test_Cards::gone( 'pi_1' ) ), 'is not repeated for a day' );
ZDZ_Test_Cards::$down = true;
is_same( array( 'error', 10000 ), array( refund( $p, '50' )[0], ZDZ_Test_Cards::gone( 'pi_1' ) ), 'the card service does not answer: nothing goes back' );
ZDZ_Test_Cards::$down = false;
$wpdb->fail = array( '/^UPDATE wp_zic_payments/' );
$r          = refund( $p, '50' );
is_same( array( 'success', 15000, '10000' ), array( $r[0], ZDZ_Test_Cards::gone( 'pi_1' ), payments( $i )[0]['refunded_cents'] ), 'the database takes nothing' );
has( 'could not be written down here', $r[1], 'said' );
$wpdb->fail = array();
is_same( array( 'warning', 15000, '15000' ), array( refund( $p, '50' )[0], ZDZ_Test_Cards::gone( 'pi_1' ), payments( $i )[0]['refunded_cents'] ), 'and the next press puts it right, giving nothing' );
// somebody else is giving back on this invoice
$name = static function ( $w ) { $m = new ReflectionMethod( 'ZIC_DB', 'lock_name' ); $m->setAccessible( true ); return $m->invoke( null, $w ); };
$wpdb->busy = array( $name( 'refund-' . $i ) );
is_same( array( 'warning', 15000 ), array( refund( $p, '50' )[0], ZDZ_Test_Cards::gone( 'pi_1' ) ), 'two at the same moment: one' );
$wpdb->busy = array();
is_same( array(), $wpdb->held, 'and no lock is left behind' );
// what another account and the platform had of it goes back with it, as the payment itself says
foreach ( array( array( 0, '', array() ), array( 0, 'acct_1', array( 'reverse_transfer' => 'true' ) ), array( 2, 'acct_1', array( 'reverse_transfer' => 'true', 'refund_application_fee' => 'true' ) ) ) as $c ) {
	$GLOBALS['zdz_test_options']['zic_platform_fee_percent']     = $c[0];
	$GLOBALS['zdz_test_options']['zic_stripe_connected_account'] = $c[1];
	list( $i, $p ) = paid_invoice();
	$GLOBALS['zdz_test_options']['zic_stripe_connected_account'] = 'acct_changed_since';
	refund( $p, '100' );
	is_same( $c[2], ZDZ_Test_Cards::$refunds[0]['asked'] ?? null, 'the refund of a payment ' . ( $c[1] ? 'to a connected account' : 'to this account' ) . ( $c[0] ? ' with a fee' : '' ) );
}
unset( $GLOBALS['zdz_test_options']['zic_platform_fee_percent'], $GLOBALS['zdz_test_options']['zic_stripe_connected_account'] );

/* 6. the card service's messages */
fresh();
$inv = invoice( 25000, 'usd' );
page_asks( $inv );
$pi  = ZDZ_Test_Cards::pays( 'pi_1' );
is_same( 'bad_sig', err( told( 'evt_0', $pi, 't=1,v1=' . str_repeat( '0', 64 ) ) ), 'a signature that does not fit' );
is_same( 'bad_sig', err( told( 'evt_0', $pi, 'v1=' . str_repeat( '0', 64 ) ) ), 'or none' );
$raw  = (string) json_encode( array( 'id' => 'evt_1', 'type' => 'payment_intent.succeeded', 'data' => array( 'object' => $pi ) ) );
$fits = hash_hmac( 'sha256', '1772000000.' . $raw, 'whsec_example' );
$wpdb->fail = array( '/INTO wp_zic_payments/' );
$r = told( 'evt_1', $pi );
is_same( array( 'retry', 500 ), array( err( $r ), is_wp_error( $r ) ? $r->get_error_data()['status'] : 0 ), 'a payment that could not be written down: the card service is asked to tell it again' );
$wpdb->fail = array();
is_same( array( 'received' => true, 'duplicate' => true ), told( 'evt_1', $pi, 't=1772000000,v1=' . $fits . ',v1=' . str_repeat( '0', 64 ) ), 'told again, with a second signature of a secret that is being changed' );
is_same( array( 'paid', 1, 2 ), array( row( $inv['id'] )['status'], count( payments( $inv['id'] ) ), count( $zdz_mail ) ), 'and now it is written down, and mailed' );
is_same( array( 'received' => true, 'duplicate' => true ), told( 'evt_1', $pi, 't=1772000000,v1=' . str_repeat( '0', 64 ) . ',v1=' . $fits ), 'the one that fits may stand last, too' );
is_same( array( 'received' => true ), told( 'evt_2', $pi ), 'told under another name' );
is_same( array( 1, 2 ), array( count( payments( $inv['id'] ) ), count( $zdz_mail ) ), 'nothing new, no letter' );
// the request that wrote the payment down died before the invoice was settled
fresh();
$inv = invoice( 25000, 'usd' );
page_asks( $inv );
$pi         = ZDZ_Test_Cards::pays( 'pi_1' );
$wpdb->fail = array( '/^UPDATE wp_zic_invoices SET status/' );
is_same( 'retry', err( told( 'evt_1', $pi ) ), 'half of it' );
$wpdb->fail = array();
told( 'evt_1', $pi );
is_same( array( 'paid', 1, 2 ), array( row( $inv['id'] )['status'], count( payments( $inv['id'] ) ), count( $zdz_mail ) ), 'told again: the rest is done, once' );
is_same( array( 'received' => true ), told( 'evt_9', array( 'id' => 'x' ), null, 'charge.refunded' ), 'any other message is only kept' );

/* a card payment is not in the billing system by itself: the office is asked to record it there */
$zdz_mail = array();
$base     = array( 'id' => 9, 'client_name' => 'Morgan Example', 'client_email' => 'morgan@example.com', 'amount_cents' => 1000, 'currency' => 'usd' );
$GLOBALS['zdz_test_options']['zic_billing_numbers'] = array( '1005' => 7000055 );
foreach ( array( '7000055', '7000099', '#1005', '1005', null, 'n/a' ) as $for ) { ZIC_Mailer::send_merchant_notification( $base + array( 'freshbooks_invoice_id' => $for ), array() ); }
is_same( array( '1005', 'id 7000099', '1005', '1005', '', '' ), array_map( static function ( $m ) { return preg_match( '/FreshBooks invoice \(([^)]+)\)\. This payment is not recorded there by itself/', $m[2], $x ) ? $x[1] : ''; }, $zdz_mail ), 'said for an invoice of the billing system, by the number people know, and for no other' );

/* 7. the business's own words */
$inv = array( 'id' => 9, 'client_name' => "Morgan \\'Mo\\' Example", 'client_email' => 'morgan@example.com', 'amount_cents' => 1000, 'currency' => 'usd' );
$zdz_mail = array();
ZIC_Mailer::send_client_receipt( $inv, array() );
is_same( array( 'morgan@example.com', 'Payment received, thank you', "Hi Morgan 'Mo' Example,\n\nThank you for your payment.\n\nAmount: \$10.00 USD\nInvoice: #9\n" ), $zdz_mail[0], 'none written: the neutral words' );
$own = array( 'zic_receipt_subject' => 'Thank you from {business}', 'zic_receipt_text' => "Dear {customer},\nsee you soon." );
$GLOBALS['zdz_test_options'] = $own + $GLOBALS['zdz_test_options'];
ZIC_Mailer::send_client_receipt( $inv, array() );
is_same( array( 'Thank you from ' . ZDZ_Business_Profile::name(), "Hi Morgan 'Mo' Example,\n\nDear Morgan 'Mo' Example,\nsee you soon.\n\nAmount: \$10.00 USD\nInvoice: #9\n" ), array_slice( $zdz_mail[1], 1 ), 'written: its own, and the amount and the number all the same' );
foreach ( array(
	array( 'receipt_subject', "  Thank\nyou\t<b>all</b> ", 'Thank you all' ),        // one line, plain
	array( 'receipt_text', "One  \r\n two\t three", "One \n two three" ),
	array( 'thanks_text', '', '' ),
	array( 'thanks_heading', null, '' ),
	array( 'receipt_subject', 'For {customer}', null ),
	array( 'thanks_text', 'Paid {amount}', null ),
	array( 'thanks_heading', str_repeat( 'x', 151 ), null ),
	array( 'thanks_heading', array( 'x' ), null ),
) as $c ) {
	is_same( $c[2], ZIC_Words::clean( $c[0], $c[1], $why ), 'checked: ' . json_encode( $c[1] ) );
	is_same( null === $c[2], '' !== $why, 'and why not' );
}
$zdz_said = array();
function add_settings_error( $s, $code, $text ) { $GLOBALS['zdz_said'][] = $text; }
is_same( array( 'Hello', array() ), array( ZIC_Words::posted( 'receipt_subject', 'Hello' ), $zdz_said ), 'the settings form' );
is_same( array( 'Thank you from {business}', array( 'Receipt email: subject: It uses {foo}. It may use {business}. It was left as it was.' ) ), array( ZIC_Words::posted( 'receipt_subject', '{foo}' ), $zdz_said ), 'a text that cannot be taken leaves the one there, and says why' );
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
$plan = ZIC_Words::plan( array( 'invoices.receipt_subject' => 'Thank you from {business}', 'invoices.thanks_heading' => 'Merci', 'invoices.thanks_text' => '{nobody}', 'invoices.thanks_url' => 'https://www.example.org/thank-you' ) );
is_same( array( array( 'zic_thanks_heading' => 'Merci', 'zic_return_url' => 'https://www.example.org/thank-you' ), array( 'invoices.thanks_text' ) ), array( array_column( $plan['writes'], 'value', 'option' ), array_column( $plan['refused'], 'path' ) ), 'an Identity Pack: what is new is written, what is so already is not, what cannot be is refused' );
foreach ( array( 'www.example.org', 'javascript:alert(1)', 'https://', array( 'x' ) ) as $bad ) {
	is_same( array( 0, 1 ), array( count( ( $plan = ZIC_Words::plan( array( 'invoices.thanks_url' => $bad ) ) )['writes'] ), count( $plan['refused'] ) ), 'no address: ' . json_encode( $bad ) );
}
is_same( 5, count( ZIC_Words::register_pack( array() )['invoices-words']['paths']['voice'] ?? array() ), 'and it is on the packs\' list' );

the_end();
