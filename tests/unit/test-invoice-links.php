<?php
/**
 * Invoices: New Invoice, pressed as a person presses it, beside a FreshBooks and a card service that behave as theirs do.
 *
 *   1. the invoice is found by the number printed on it, has to be the same customer's, and keeps every line of its own
 *   2. one unpaid pay link for an invoice: an earlier one, unpaid or paid, is asked about by a box that names it, and the
 *      box says only what was on the screen
 *   3. without FreshBooks: the link keeps which invoice it is for
 *   4. what FreshBooks does to the line, and what the page then says
 *   5. the database or the card service takes nothing: nothing is made, and the earlier link still works
 *   6. pressed twice, gone back to, changed, and never read: what a press has to say is kept until somebody has read it
 *   7. a payment on a link that had been replaced, and the second payment of one invoice
 *   8. the Invoices page
 *
 * Standalone (support/invoice-world.php). Run: php tests/unit/test-invoice-links.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/invoice-world.php';

/* ── a browser, small: a page's lines, its form, its boxes ────────────────── */

/** New Invoice as it is drawn: lines [ type, text ], fields (name => value), boxes (name => [ value, words, is it ticked ]). $key: of the press that led here. */
function new_invoice( string $key = '' ): array {
	$_GET = '' === $key ? array() : array( 'zic_said' => $key );
	ob_start();
	ZIC_Admin::render_new_invoice();
	$html = (string) ob_get_clean();
	$_GET = array();
	$dom  = new DOMDocument();
	libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
	libxml_clear_errors();
	$page = array( 'lines' => lines_of( $dom ), 'fields' => array(), 'boxes' => array(), 'html' => $html );
	foreach ( $dom->getElementsByTagName( 'input' ) as $e ) {
		if ( 'checkbox' === $e->getAttribute( 'type' ) ) {
			$page['boxes'][ $e->getAttribute( 'name' ) ] = array( $e->getAttribute( 'value' ), trim( $e->parentNode->textContent ), $e->hasAttribute( 'checked' ) );
		} else {
			$page['fields'][ $e->getAttribute( 'name' ) ] = $e->getAttribute( 'value' );
		}
	}
	foreach ( $dom->getElementsByTagName( 'textarea' ) as $e ) {
		$page['fields'][ $e->getAttribute( 'name' ) ] = $e->textContent;
	}
	return $page;
}
function lines_of( DOMDocument $dom ): array {
	$out = array();
	foreach ( $dom->getElementsByTagName( 'div' ) as $e ) {
		if ( preg_match( '/\bnotice notice-(\w+) is-dismissible/', $e->getAttribute( 'class' ), $m ) ) {
			$out[] = array( $m[1], trim( $e->textContent ) );
		}
	}
	return $out;
}
/** Create Invoice pressed on that page: what was typed over it, and the boxes ticked (null: as they are drawn). The key of the page it leads to. */
function press( array $page, array $typed = array(), ?array $ticked = null ): string {
	$in = $typed + $page['fields'];
	foreach ( $page['boxes'] as $name => $b ) {
		if ( null === $ticked ? $b[2] : in_array( $name, $ticked, true ) ) {
			$in[ $name ] = $b[0];
		}
	}
	list( $to, $key ) = ZIC_Admin::press( $in );
	is_same( 'zic_new_invoice', $to, 'a press leads to New Invoice' );
	return $key;
}
const MORGAN = array( 'client_name' => 'Morgan Example', 'client_email' => 'morgan@example.com', 'description' => 'Two lamps & a shelf', 'amount' => '500', 'currency' => 'gbp', 'freshbooks_invoice_number' => '1005' );
const CASEY  = array( 'client_name' => 'Casey Sample', 'client_email' => 'casey@example.com', 'description' => 'A shelf', 'amount' => '100', 'currency' => 'usd', 'freshbooks_invoice_number' => '1006' );
/** A press on a fresh page, and the page it leads to. */
function make( array $typed, ?array $ticked = null ): array { return new_invoice( press( new_invoice(), $typed, $ticked ) ); }
function text( array $page ): string { return implode( "\n", array_map( static function ( $l ) { return $l[0] . ': ' . $l[1]; }, $page['lines'] ) ); }
function link_of( $id ): string { return 'https://app.example.com/pay/' . row( $id )['token']; }
function statuses(): array { return array_column( rows(), 'status' ); }
/** The words of an invoice's lines, without the site's own address. */
function lines_in( int $id ): array { return array_map( static function ( $l ) { return trim( $l['name'] . ' ' . preg_replace( '~https://\S+~', '(link)', $l['description'] ) ); }, ZDZ_Test_Books::$docs[ $id ]['lines'] ); }
const LAMPS = 7000055;
$today = gmdate( 'M j, Y' );

/* 1. found by its number, the same customer's, and whole */
fresh();
$was = ZDZ_Test_Books::$docs[ LAMPS ];
$p   = make( MORGAN );
is_same( array(
	array( 'success', 'Invoice created for Morgan Example, £500.00. Pay URL: ' . link_of( rows()[0]['id'] ) ),
	array( 'success', 'The pay link is on FreshBooks invoice 1005 as one more line. The invoice still has its 2 lines and a total of £1,000.00.' ),
), $p['lines'], 'all well: what the page says' );
$now = ZDZ_Test_Books::$docs[ LAMPS ];
$sent = array( 'lineid' => 1, 'type' => 1, 'name' => 1, 'description' => 1, 'qty' => 1, 'unit_cost' => 1, 'taxName1' => 1, 'taxAmount1' => 1, 'taxNumber1' => 1, 'compounded_tax' => 1, 'expenseid' => 1 );
is_same( array_map( static function ( $l ) use ( $sent ) { return array_filter( array_intersect_key( $l, $sent ), static function ( $v ) { return null !== $v; } ); }, $was['lines'] ), array_slice( $now['lines'], 0, 2 ), 'each of its lines as it was: words, price, tax, tax number, compound tax, expense' );
is_same( array( 3, '2026-03-02' ), array( count( $now['lines'] ), $now['create_date'] ), 'one more line, and its date' );
is_same( array( 'Pay online', '0', '0.00', 'GBP', 'Pay this invoice online: ' . link_of( rows()[0]['id'] ) ), array( $now['lines'][2]['name'], $now['lines'][2]['qty'], $now['lines'][2]['unit_cost']['amount'], $now['lines'][2]['unit_cost']['code'], $now['lines'][2]['description'] ), 'which costs nothing, in the invoice\'s own currency, and holds the link' );
is_same( (string) LAMPS, rows()[0]['freshbooks_invoice_id'], 'the link keeps which invoice it is for' );
is_same( array( '', '' ), array( $p['fields']['client_name'], $p['fields']['freshbooks_invoice_number'] ), 'the form is empty again' );
is_same( array(), $wpdb->held, 'no lock is left behind' );
foreach ( array( '#1006', ' 001006 ', '1006' ) as $typed ) {
	fresh();
	has( 'is on FreshBooks invoice 1006', text( make( array( 'freshbooks_invoice_number' => $typed ) + CASEY ) ), "found as \"$typed\", though FreshBooks keeps 0001006" );
}
foreach ( array(
	'Sample, Casey' => 'nobody@example.com', 'Mrs. Casey Sample' => 'nobody@example.com', 'Example Shelves' => 'nobody@example.com', 'THE EXAMPLE SHELVES LTD' => 'nobody@example.com', 'C.' => 'CASEY@example.com',
) as $name => $email ) {
	fresh();
	has( 'is on FreshBooks invoice 1006', text( make( array( 'client_name' => $name, 'client_email' => $email ) + CASEY ) ), "the same customer: $name, $email" );
}
$zdz_doc = static function ( array $more ) { ZDZ_Test_Books::$docs[7000060] = $more + array( 'id' => 7000060, 'invoice_number' => '1060' ) + ZDZ_Test_Books::$docs[7000056]; };
foreach ( array(
	'another\'s'       => array( array(), array( 'client_name' => 'Mrs. Sample', 'client_email' => 'x@example.com' ) + CASEY, 'Invoice 1006 in FreshBooks is for Casey Sample, not for Mrs. Sample. Check the number, or the client\'s name and email.' ),
	'none'             => array( array(), array( 'freshbooks_invoice_number' => '4444' ) + CASEY, 'FreshBooks has no invoice with the number 4444. To make a link that is not for a FreshBooks invoice, leave the number empty.' ),
	'archived'         => array( array( 'vis_state' => 2 ), array( 'freshbooks_invoice_number' => '1060' ) + CASEY, 'Invoice 1060 is archived in FreshBooks. Take it out of the archive there first.' ),
	'deleted'          => array( array( 'vis_state' => 1 ), array( 'freshbooks_invoice_number' => '1060' ) + CASEY, 'FreshBooks has no invoice with the number 1060.' ),
	'two of them'      => array( array( 'invoice_number' => '0001006' ), array( 'freshbooks_invoice_number' => '0001006' ) + CASEY, 'FreshBooks has more than one invoice with the number 0001006.' ),
	'no number at all' => array( array(), array( 'freshbooks_invoice_number' => 'n/a' ) + CASEY, 'That is not an invoice number.' ),
	'too little'       => array( array(), array( 'amount' => '0.49' ) + CASEY, 'The smallest amount a card is charged is $0.50.' ),
	'half a yen'       => array( array(), array( 'amount' => '50.5', 'currency' => 'jpy' ) + CASEY, 'Type a whole amount: JPY has no smaller unit.' ),
	'no currency'      => array( array(), array( 'currency' => 'dollars' ) + CASEY, 'Type the currency as its three letters' ),
	'no email'         => array( array(), array( 'client_email' => 'casey at example' ) + CASEY, 'Type the client\'s name and an email address.' ),
) as $what => $c ) {
	fresh();
	$zdz_doc( $c[0] );
	$p = make( $c[1] );
	has( "error: No pay link was made for {$c[1]['client_name']}. {$c[2]}", text( $p ), "$what: said" );
	is_same( array( 0, 0 ), array( count( rows() ), ZDZ_Test_Books::writes() ), "$what: nothing is made, and nothing written" );
	$in_form = array_intersect_key( $p['fields'], $c[1] );
	ksort( $in_form );
	ksort( $c[1] );
	is_same( $c[1], $in_form, "$what: what was typed is still in the form, as it was typed" );
}

/* 2. an invoice that has a pay link */
fresh();
make( MORGAN );
page_asks( rows()[0] );   // the client opened it: a payment is waiting
$p = make( MORGAN );
has( "error: No pay link was made for Morgan Example. Invoice 1005 already has a pay link that is not paid: #{$wpdb->insert_id} on the Invoices page, £500.00, made $today. To use a new one in its place, tick the box above the button and press Create Invoice again. The earlier link then stops working.", str_replace( '#' . rows()[0]['id'] . ' ', "#{$wpdb->insert_id} ", text( $p ) ), 'an unpaid link: asked about' );
is_same( array( array( 'pending' ), 'requires_payment_method', 1 ), array( statuses(), ZDZ_Test_Cards::$pays['pi_1']['status'], ZDZ_Test_Books::writes() ), 'and nothing is made or closed' );
is_same( array( rows()[0]['id'] . ';', 'Close the earlier pay link (#' . rows()[0]['id'] . " on the Invoices page, £500.00, made $today) and use this one in its place", false ), $p['boxes']['replace'] ?? null, 'the box names it, and is not ticked' );
$p = new_invoice( press( $p, array( 'amount' => '750' ), array( 'replace' ) ) );
is_same( array( array( 'replaced', 'pending' ), 'canceled' ), array( statuses(), ZDZ_Test_Cards::$pays['pi_1']['status'] ), 'ticked: the new one in its place, and nobody can pay the earlier one' );
has( 'success: The earlier pay link (#' . rows()[0]['id'] . " on the Invoices page, £500.00, made $today) is closed. If the client has it, send the new one.", text( $p ), 'said' );
has( 'The pay link is on FreshBooks invoice 1005 in place of the earlier one. The invoice still has its 2 lines and a total of £1,000.00.', text( $p ), 'and where the link is' );
is_same( array( 3, 'Pay this invoice online: ' . link_of( rows()[1]['id'] ) ), array( count( ZDZ_Test_Books::$docs[ LAMPS ]['lines'] ), ZDZ_Test_Books::$docs[ LAMPS ]['lines'][2]['description'] ), 'one pay line, with the new link' );
is_same( 'replaced', err( page_asks( rows()[0] ) ), 'the earlier link says that it is closed' );
// a line an earlier version wrote, and one a person typed
fresh();
$old = 'https://app.example.com/pay/OldTokenOfAnEarlierLink012345678';
ZDZ_Test_Books::$docs[ LAMPS ]['lines'][] = array( 'lineid' => 3, 'type' => 0, 'name' => '', 'description' => "Click Here to Pay: $old", 'qty' => '0', 'unit_cost' => array( 'amount' => '0.00', 'code' => 'GBP' ) );
ZDZ_Test_Books::$docs[ LAMPS ]['lines'][] = array( 'lineid' => 4, 'type' => 0, 'name' => 'Note', 'description' => "Deposit by Friday, please: $old", 'qty' => '0', 'unit_cost' => array( 'amount' => '0.00', 'code' => 'GBP' ) );
make( MORGAN );
is_same( array( 'Table lamp brass', 'Shelf 12 x 24', 'Pay online Pay this invoice online: (link)', 'Note Deposit by Friday, please: (link)' ), lines_in( LAMPS ), 'ours gives way to the new one; a link somebody typed into a line of their own is theirs, and stays' );
// paid by pay link before
fresh();
make( MORGAN );
page_asks( rows()[0] );
told( 'evt_1', ZDZ_Test_Cards::pays( 'pi_1' ) );
$p = make( array( 'amount' => '200' ) + MORGAN );
has( 'Invoice 1005 was paid by pay link before: #' . rows()[0]['id'] . " on the Invoices page, £500.00, paid $today. FreshBooks is not told of such a payment, so the invoice can look unpaid there. If there is more to pay on it, tick the box above the button and press Create Invoice again.", text( $p ), 'a paid link: asked about too' );
is_same( array( ';' . rows()[0]['id'], 'There is more to pay on this invoice, so make another pay link', false ), $p['boxes']['replace'] ?? null, 'its box' );
new_invoice( press( $p, array(), array( 'replace' ) ) );
is_same( array( 'paid', 'pending' ), statuses(), 'ticked: another link, and the paid one stays' );
$p = make( array( 'amount' => '200' ) + MORGAN );
has( 'already has a pay link that is not paid: #' . rows()[1]['id'], text( $p ), 'now it has both' );
has( 'It was also paid by pay link before: #' . rows()[0]['id'], text( $p ), 'and both are said' );
is_same( rows()[1]['id'] . ';' . rows()[0]['id'], $p['boxes']['replace'][0] ?? null, 'and in the box' );
// what the box named is not so any more
page_asks( rows()[1] );
told( 'evt_2', ZDZ_Test_Cards::pays( 'pi_2' ) );   // paid between drawing the page and pressing the button
$q = new_invoice( press( $p, array(), array( 'replace' ) ) );
is_same( array( 2, false, ';' . rows()[0]['id'] . ',' . rows()[1]['id'] ), array( count( rows() ), $q['boxes']['replace'][2] ?? null, $q['boxes']['replace'][0] ?? null ), 'paid meanwhile: nothing is made, and the box is there again as it is now, not ticked' );
fresh();
make( MORGAN );
$p     = make( MORGAN );
$other = new_invoice( press( make( MORGAN ), array(), array( 'replace' ) ) );   // somebody else replaced it meanwhile
$q     = new_invoice( press( $p, array(), array( 'replace' ) ) );
is_same( array( array( 'replaced', 'pending' ), rows()[1]['id'] . ';' ), array( statuses(), $q['boxes']['replace'][0] ?? null ), 'another link was made meanwhile: that one is asked about, not closed unseen' );
// made for the client's firm: it says whose it is
fresh();
make( array( 'client_name' => 'Example Shelves', 'client_email' => 'office@example.org' ) + CASEY );
$p = make( CASEY );
has( ", made $today, for Example Shelves", $p['boxes']['replace'][1] ?? '', 'a link for another name says whose it is, in the box' );
has( ", for Example Shelves) is closed", text( new_invoice( press( $p, array(), array( 'replace' ) ) ) ), 'and in what was done' );
// a box ticked for one client closes nothing of another
fresh();
make( CASEY );
$p = make( CASEY );
$q = new_invoice( press( $p, MORGAN, array( 'replace' ) ) );
is_same( array( 'pending', 'pending' ), statuses(), 'the form was used for another client' );
has( 'error: The earlier pay link (#' . rows()[0]['id'] . " on the Invoices page, \$100.00, made $today, for Casey Sample) was not closed and can still be paid.", text( $q ), 'and the page says that the box closed nothing' );
// ...also when the number is taken out: the new link is not for that other client's invoice
fresh();
make( CASEY );
$q = new_invoice( press( make( CASEY ), array( 'freshbooks_invoice_number' => '' ) + MORGAN, array( 'replace' ) ) );
is_same( array( array( 'pending', 'pending' ), null ), array( statuses(), rows()[1]['freshbooks_invoice_id'] ), 'another client, and no number' );
has( 'for Casey Sample) was not closed and can still be paid.', text( $q ), 'said' );
// the number was taken out, and the box is ticked
fresh();
make( MORGAN );
$p = make( MORGAN );
$q = new_invoice( press( $p, array( 'freshbooks_invoice_number' => '' ), array( 'replace' ) ) );
is_same( array( array( 'replaced', 'pending' ), (string) LAMPS ), array( statuses(), rows()[1]['freshbooks_invoice_id'] ), 'the earlier one is closed, and the new one is for its invoice' );
has( 'warning: The new pay link is not on the FreshBooks invoice. If the invoice shows the earlier link, that one no longer works.', text( $q ), 'said' );
// a link of an earlier version, which has only the number that was typed
foreach ( array( '1005', '#1005', '0001005' ) as $typed ) {
	fresh();
	$wpdb->insert( 'wp_zic_invoices', array( 'token' => 'abc', 'client_name' => "Morgan \\'Mo\\' Example", 'client_email' => 'mo@example.com', 'description' => 'x', 'amount_cents' => 100, 'currency' => 'gbp', 'freshbooks_invoice_id' => $typed, 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	has( 'already has a pay link that is not paid', text( make( MORGAN ) ), "a link kept under \"$typed\" is found" );
	is_same( (string) LAMPS, rows()[0]['freshbooks_invoice_id'], 'and kept under the invoice from here on' );
}
// another client's link has the same number: a typing mistake, then or now
fresh();
$wpdb->insert( 'wp_zic_invoices', array( 'token' => 'abc', 'client_name' => 'Riley Other', 'client_email' => 'riley@example.com', 'description' => 'x', 'amount_cents' => 100, 'currency' => 'gbp', 'freshbooks_invoice_id' => '1005', 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
$q = make( MORGAN );
is_same( array( 'pending', 'pending' ), statuses(), 'the link is made, and that one left as it is' );
has( 'warning: Another pay link has the same invoice number: #' . rows()[0]['id'] . " on the Invoices page, £1.00, made $today, for Riley Other, not paid. It seems to be another client's, so it was left open.", text( $q ), 'which one, for whom' );
// the same client, the same amount, and one of the two without a number
fresh();
make( array( 'freshbooks_invoice_number' => '' ) + MORGAN );
$twin = 'This client has another open pay link for the same amount: #' . rows()[0]['id'] . " on the Invoices page, £500.00, made $today. If both are for the same thing, send only one of them: both can be paid.";
has( $twin, text( make( array( 'freshbooks_invoice_number' => '' ) + MORGAN ) ), 'two links without a number' );
has( 'This client has 2 other open pay links for the same amount', text( make( MORGAN ) ), 'and one with it' );
has( 'same amount', text( make( array( 'freshbooks_invoice_number' => '', 'amount' => '499' ) + MORGAN ) ), 'not for another amount', false );

/* 3. FreshBooks does not answer */
fresh();
make( MORGAN );                         // while it answered: the number is known from here on
ZDZ_Test_Books::$says = array( 'search' => 'down' );
$p = make( array( 'client_name' => 'Casey Sample' ) + CASEY );
has( 'FreshBooks did not answer, so the invoice could not be looked up. Try again in a few minutes. To make the link without FreshBooks, tick the box above the button.', text( $p ), 'nothing is made without a word' );
is_same( array( array( 'pending' ), array( '1006', 'Make the pay link without FreshBooks. I will put it on invoice 1006 myself', false ) ), array( statuses(), $p['boxes']['alone'] ?? null ), 'and a box offers to go on without it' );
$q = new_invoice( press( $p, array(), array( 'alone' ) ) );
is_same( '#1006', rows()[1]['freshbooks_invoice_id'], 'the link keeps the number' );
has( 'warning: The new pay link is not on FreshBooks invoice 1006. Copy the link above into it when FreshBooks answers again. While FreshBooks does not answer, this page cannot be sure that the invoice had no other pay link before. Look at the Invoices page.', text( $q ), 'and the page says what is left to do' );
$p = make( MORGAN );
$p = new_invoice( press( $p, array(), array( 'alone' ) ) );
has( 'Invoice 1005 already has a pay link that is not paid', text( $p ), 'an invoice that was found before: its earlier link is asked about all the same' );
is_same( true, $p['boxes']['alone'][2] ?? null, 'the box for going on stays ticked' );
$q = new_invoice( press( $p, array(), array( 'alone', 'replace' ) ) );
is_same( array( array( 'replaced', 'pending', 'pending' ), (string) LAMPS ), array( statuses(), rows()[2]['freshbooks_invoice_id'] ), 'both boxes: the earlier one is closed' );
has( 'cannot be sure', text( $q ), 'and here the page is sure', false );
has( 'If the invoice shows the earlier link, that one no longer works.', text( $q ), 'and says what the invoice still shows' );
ZDZ_Test_Books::$says = array();
$p = make( CASEY );
has( 'Invoice 1006 already has a pay link that is not paid: #' . rows()[1]['id'], text( $p ), 'FreshBooks answers again: a link made without it is found by the number' );
is_same( '7000056', rows()[1]['freshbooks_invoice_id'], 'and kept under the invoice' );
// a long number is never taken for an id: another client's link with it is not this invoice's
fresh();
ZDZ_Test_Books::$says = array( 'search' => 'down' );
$long = array( 'freshbooks_invoice_number' => '20260001' );
new_invoice( press( make( $long + CASEY ), array(), array( 'alone' ) ) );
$q = new_invoice( press( make( $long + MORGAN ), array(), array( 'alone' ) ) );
is_same( array( 'pending', 'pending' ), statuses(), 'a long number typed by two' );
has( 'for Casey Sample, not paid. It seems to be another client\'s', text( $q ), 'is told, not closed' );
// the box is for one number, not for another that is typed after
$p = make( $long + CASEY );
is_same( 2, count( rows() ), 'refused' );
new_invoice( press( $p, array( 'freshbooks_invoice_number' => '1006' ), array( 'alone' ) ) );
is_same( 2, count( rows() ), 'and with another number the ticked box counts for nothing' );
// the sign-in is not taken, and nothing is connected
fresh();
ZDZ_Test_Books::$says = array( 'search' => array( 401, '{}' ) );
$p = make( MORGAN );
has( 'FreshBooks did not accept this site\'s sign-in, so the invoice could not be looked up. Connect it again under Invoices, Settings.', text( $p ), 'a sign-in that is not taken' );
is_same( true, isset( $p['boxes']['alone'] ), 'and the box to go on' );
ZDZ_Test_Books::$says = array( 'client' => 'down' );
has( 'so the invoice\'s customer could not be checked', text( make( array( 'client_name' => 'Somebody Else' ) + MORGAN ) ), 'whose it is could not be asked: nothing is made' );
is_same( 0, count( rows() ), 'nothing' );
$GLOBALS['zdz_test_options']['zic_freshbooks_account_id'] = '';
has( 'FreshBooks is not connected here', text( make( MORGAN ) ), 'not connected' );
has( 'Invoice created', text( make( array( 'freshbooks_invoice_number' => '' ) + MORGAN ) ), 'and a link without a number needs none of it' );
$GLOBALS['zdz_test_options']['zic_freshbooks_account_id'] = 'acc1';

/* 4. what becomes of the line */
$ends = static function ( $says, $odd = null, array $doc = array() ) {
	fresh();
	ZDZ_Test_Books::$docs[ LAMPS ] = $doc + ZDZ_Test_Books::$docs[ LAMPS ];
	ZDZ_Test_Books::$says          = $says;
	ZDZ_Test_Books::$odd           = $odd;
	return text( make( MORGAN ) );
};
$t = $ends( array( 'PUT' => array( 422, '{}' ) ) );
has( 'error: The pay link was made, but it is not on the FreshBooks invoice. FreshBooks did not take the line, so nothing on the invoice was changed. You can copy the link above into the invoice yourself.', $t, 'refused' );
is_same( array( array( 'pending' ), 2 ), array( statuses(), count( ZDZ_Test_Books::$docs[ LAMPS ]['lines'] ) ), 'the link works all the same' );
has( 'FreshBooks did not answer in time. The line is not on the invoice now, and nothing else on it was changed, but FreshBooks may still add it: look at invoice 1005 there in a few minutes.', $ends( array( 'PUT' => 'down' ) ), 'no answer, and the line is not there' );
has( 'success: The pay link is on FreshBooks invoice 1005', $ends( array( 'PUT' => 'lost' ) ), 'the answer was lost, but the line is there' );
$t = $ends( array(), static function ( $d ) { ZDZ_Test_Books::$says = array( 'GET' => 'down' ); return $d; } );
has( 'error: The pay link was made, but something went wrong on the FreshBooks invoice. FreshBooks stopped answering while the link was being added. Open invoice 1005 in FreshBooks and check it: it had 2 lines and a total of £1,000.00.', $t, 'it stopped answering after the write' );
has( 'nothing on the invoice was changed', $ends( array( 'GET' => 'down' ) ), 'and before it: nothing is written' );
is_same( 0, ZDZ_Test_Books::writes(), 'nothing' );
foreach ( array(
	'it had 2 lines and a total of £1,000.00, and after the link was added FreshBooks says 1 line and a total of £900.00' => static function ( $d ) { array_splice( $d['lines'], 1, 1 ); return $d; },
	'the line "Table lamp" is not as it was'            => static function ( $d ) { $d['lines'][0]['description'] = ''; return $d; },
	'the line "Shelf" is not as it was'                 => static function ( $d ) { unset( $d['lines'][1]['expenseid'] ); return $d; },
	'its date was 2026-03-02 and is now 2026-04-01'     => static function ( $d ) { $d['create_date'] = '2026-04-01'; return $d; },
) as $words => $does ) {
	has( "something went wrong on the FreshBooks invoice. Open invoice 1005 in FreshBooks and check it now: $words.", $ends( array(), $does ), 'compared afterwards' );
}
has( 'belongs to a project, to hours, or to a retainer', $ends( array(), null, array( 'lines' => array( array( 'lineid' => 1, 'type' => 0, 'name' => 'Hours', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '10.00', 'code' => 'GBP' ), 'modern_project_id' => 5 ) ) ) ), 'a line that cannot be written back whole' );
is_same( 0, ZDZ_Test_Books::writes(), 'is not written' );
$t = $ends( array(), null, array( 'lines' => array() ) );
has( 'warning: Look at invoice 1005 in FreshBooks: it has no lines of its own and a total of £0.00.', $t, 'an invoice that was emptied' );
is_same( 1, count( ZDZ_Test_Books::$docs[ LAMPS ]['lines'] ), 'gets its line' );
$t = $ends( array(), null, array( 'lines' => array(), 'amount' => array( 'amount' => '1000.00', 'code' => 'GBP' ) ) );
is_same( array( true, 0 ), array( false !== strpos( $t, 'nothing on the invoice was changed' ), ZDZ_Test_Books::writes() ), 'a total without a line is no answer: nothing is written' );
has( 'warning: FreshBooks has invoice 1005 as paid already. Check it before you send the link.', $ends( array(), null, array( 'outstanding' => array( 'amount' => '0.00' ) ) ), 'paid there' );

// the line only says something: Commission's reading of an invoice passes over it, by its words
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-reading.php';
is_same( false, ZCC_Reading::is_quiet( 'Pay online' ) || ZCC_Reading::is_quiet( 'Pay this invoice online: https://app.example.com/pay/x' ), 'not by itself' );
is_same( 1, count( $zdz_filters['zcc_quiet_words'] ?? array() ), 'this app tells it' );
$GLOBALS['zdz_test_filters']['zcc_quiet_words'] = $zdz_filters['zcc_quiet_words'][0];
is_same( array( true, true, true, false ), array( ZCC_Reading::is_quiet( 'Pay online' ), ZCC_Reading::is_quiet( 'Pay this invoice online: https://app.example.com/pay/x' ), ZCC_Reading::is_quiet( 'sales tax' ), ZCC_Reading::is_quiet( 'Table lamp' ) ), 'and what was quiet stays so' );
unset( $GLOBALS['zdz_test_filters']['zcc_quiet_words'] );

/* 5. the card service, or the database, takes nothing */
fresh();
make( MORGAN );
page_asks( rows()[0] );
$p = make( MORGAN );
ZDZ_Test_Cards::$down = true;
$q = new_invoice( press( $p, array(), array( 'replace' ) ) );
has( 'could not be closed: the card service did not answer. No new link was made. Try again in a few minutes.', text( $q ), 'an earlier link that cannot be closed' );
is_same( array( array( 'pending' ), true ), array( statuses(), $q['boxes']['replace'][2] ?? null ), 'nothing is made, and the box stays ticked' );
ZDZ_Test_Cards::$down = false;
ZDZ_Test_Cards::$pays['pi_1']['status'] = 'processing';
has( 'has a payment on its way, so it cannot be closed and no new link was made.', text( new_invoice( press( $q ) ) ), 'nor one with a payment on its way' );
ZDZ_Test_Cards::pays( 'pi_1' );
$r = new_invoice( press( $p = make( MORGAN ), array(), array( 'replace' ) ) );
has( 'has been paid just now, so no new link was made.', text( $r ), 'paid in the very moment' );
is_same( array( array( 'paid' ), 2 ), array( statuses(), count( $zdz_mail ) ), 'and that payment is written down, and mailed' );
foreach ( array( '/^INSERT INTO wp_zic_invoices/', '/^COMMIT/' ) as $fails ) {
	fresh();
	make( MORGAN );
	$p          = make( MORGAN );
	$wpdb->fail = array( $fails );
	has( 'The pay link could not be saved, so nothing was made, and the earlier one still works. Try again.', text( new_invoice( press( $p, array(), array( 'replace' ) ) ) ), "$fails fails" );
	$wpdb->fail = array();
	is_same( array( 'pending' ), statuses(), 'closing the old one and making the new one is one step' );
}
fresh();
make( MORGAN );
$p          = make( MORGAN );
$wpdb->before = array( '/^UPDATE wp_zic_invoices SET status = \'replaced\'/', static function ( $db ) { $db->query( "UPDATE wp_zic_invoices SET payment_intent_id = 'pi_new'" ); } );
has( 'was opened or paid at this moment, so no new link was made.', text( new_invoice( press( $p, array(), array( 'replace' ) ) ) ), 'opened between closing its payment and closing the link' );
is_same( array( 'pending' ), statuses(), 'then nothing is made: nobody cancelled that new payment' );
fresh();
make( MORGAN );
$p          = make( MORGAN );
$wpdb->fail = array( '/FROM wp_zic_invoices WHERE freshbooks_invoice_id IN/' );
has( 'could not be looked up, so nothing was made', text( new_invoice( press( $p ) ) ), 'the links it has could not be read' );
$wpdb->fail = array();
// paid between the save and the look after it
fresh();
make( MORGAN );
page_asks( rows()[0] );
$p            = make( MORGAN );
$wpdb->before = array( '/^COMMIT/', static function ( $db ) { $db->query( "UPDATE wp_zic_invoices SET status = 'paid' WHERE status = 'replaced'" ); } );
has( 'has been paid just now, so the new one was closed again. If there is more to pay, press Create Invoice again.', text( new_invoice( press( $p, array(), array( 'replace' ) ) ) ), 'the earlier one was paid after all' );
is_same( array( 'paid', 'replaced' ), statuses(), 'then the new one is closed' );
// two people at the same moment
$name = static function ( $w ) { $m = new ReflectionMethod( 'ZIC_DB', 'lock_name' ); $m->setAccessible( true ); return $m->invoke( null, $w ); };
fresh();
is_same( array( true, true ), array( ZIC_DB::hold( 'x', 0 ), ZIC_DB::hold( 'x', 0 ) ), 'whoever holds a lock may take it again' );
ZIC_DB::let_go( 'x' );
is_same( 1, count( $wpdb->held ), 'and holds it until it was let go as often' );
ZIC_DB::let_go( 'x' );
is_same( 0, count( $wpdb->held ), 'then not' );
$wpdb->busy = array( $name( 'for-' . LAMPS ) );
has( 'Another pay link is being made for this invoice at this moment.', text( make( MORGAN ) ), 'one waits for the other' );
is_same( 0, count( rows() ), 'and makes nothing when it cannot' );
$wpdb->busy = array();

/* 6. pressed twice, gone back to, never read */
fresh();
$p = new_invoice();
press( $p, MORGAN );
press( $p, MORGAN );
$q = new_invoice( press( $p, MORGAN ) );
is_same( array( 1, 1 ), array( count( rows() ), ZDZ_Test_Books::writes() ), 'pressed three times: one link' );
is_same( array( 'Invoice created', 'The pay link is', 'That form was sent more than once, and nothing was made twice.' ), array_map( static function ( $l, $n ) { return substr( $l[1], 0, $n ); }, $q['lines'], array( 15, 15, 80 ) ), 'what came of it, once, and that' );
is_same( array(), new_invoice()['lines'], 'and the next page has nothing to say' );
$q = new_invoice( press( $p, array( 'amount' => '900' ) + MORGAN ) );
is_same( 1, count( rows() ), 'the page of a form that made its link is sent again, changed: nothing is made' );
has( 'warning: This form was sent already. Look at the Invoices page to see what became of it before you send it again.', text( $q ), 'said' );
is_same( array( '900', 'Two lamps & a shelf' ), array( $q['fields']['amount'], $q['fields']['description'] ), 'and what was typed comes back' );
is_same( true, $q['fields']['zic_once'] !== $p['fields']['zic_once'], 'in a form of its own' );
// the first press is still being worked on
fresh();
$p          = new_invoice();
$wpdb->busy = array( $name( 'once-' . $p['fields']['zic_once'] ) );
has( 'the first press is still being worked on', text( new_invoice( press( $p, MORGAN ) ) ), 'a second press while the first is at work' );
is_same( 0, count( rows() ), 'makes nothing' );
$wpdb->busy = array();
// a refused form, put right on the same page
fresh();
make( MORGAN );
$p = new_invoice();
$k = press( $p, MORGAN );                                  // refused: there is a link already
$q = new_invoice( press( $p, array( 'freshbooks_invoice_number' => '' ) + MORGAN ) );   // the browser went back, and the number was taken out
is_same( 2, count( rows() ), 'as if it were the first time' );
is_same( 1, preg_match( '/^error: Pressed \w+ \d+, \d+:\d\d [ap]m: No pay link was made for Morgan Example\. Invoice 1005 already has .* After that the form was changed and sent again, and a box below is for the form as it is now\.$/m', text( $q ) ), 'what was refused is said first, with its time' );
has( 'Invoice created', text( $q ), 'then what came of it now' );
// nobody saw the page a press led to
fresh();
list( $a, $b ) = array( new_invoice(), new_invoice() );                      // two windows
press( $a, array( 'freshbooks_invoice_number' => '4444' ) + MORGAN );   // refused, and the person went on
press( $b, CASEY );
ob_start();
ZIC_Admin::render_dashboard();
$dash = (string) ob_get_clean();
is_same( array( 1, 1 ), array( preg_match( '/Pressed [^:]+:\d\d [ap]m: No pay link was made for Morgan Example\./', $dash ), preg_match( '/Pressed [^:]+:\d\d [ap]m: Invoice created for Casey Sample, \$100\.00\. Pay URL:/', $dash ) ), 'the next Invoices page says all of it, each line with its time' );
has( 'Its form comes back when you open New Invoice.', $dash, 'and where the form is' );
$q = new_invoice();
is_same( array( 'Morgan Example', '4444' ), array( $q['fields']['client_name'], $q['fields']['freshbooks_invoice_number'] ), 'the refused form comes back' );
is_same( '', new_invoice()['fields']['client_name'], 'once' );
// refused, changed, refused again, and read on another page: when the form comes back, only what the last press said comes with it
list( $a, $b ) = array( new_invoice(), new_invoice() );
press( $a, array( 'freshbooks_invoice_number' => '4444' ) + MORGAN );
press( $a, array( 'freshbooks_invoice_number' => '5555' ) + MORGAN );
ob_start();
ZIC_Admin::render_dashboard();
$dash = (string) ob_get_clean();
is_same( array( 1, 1 ), array( substr_count( $dash, 'with the number 4444' ), substr_count( $dash, 'with the number 5555' ) ), 'the page says both' );
$t = text( $q = new_invoice() );
is_same( array( '5555', 0, 1 ), array( $q['fields']['freshbooks_invoice_number'], substr_count( $t, 'with the number 4444' ), substr_count( $t, 'with the number 5555' ) ), 'the form comes back with its own' );
// its own page says it once, in whichever window; another key finds nothing of it
$k = press( new_invoice(), array( 'freshbooks_invoice_number' => '4444' ) + MORGAN );
is_same( array( 1, 0 ), array( count( new_invoice( $k )['lines'] ), count( new_invoice( $k )['lines'] ) ), 'loaded again, a page does not say it again' );
// another person's
$k = press( new_invoice(), array( 'freshbooks_invoice_number' => '4444' ) + MORGAN );
$GLOBALS['zdz_test_current_user'] = 2;
$GLOBALS['zdz_test_user_roles'][2] = array( 'administrator' );
is_same( array(), new_invoice( $k )['lines'], 'a line is told to the person who pressed, to nobody else' );
$GLOBALS['zdz_test_current_user'] = 3;
$GLOBALS['zdz_test_user_roles'][3] = array( 'editor' );
is_same( '', new_invoice()['html'], 'and the page is an administrator\'s' );
$GLOBALS['zdz_test_current_user'] = 1;
// after four days nobody asks any more
foreach ( $zdz_people as &$r ) { $r[2] = (string) json_encode( array( 'at' => time() - 5 * 86400 ) + json_decode( $r[2], true ) ); }
unset( $r );
is_same( array( array(), 0 ), array( new_invoice()['lines'], count( $zdz_people ) ), 'an old line is given up' );

/* 7. payments and links */
// a page left open on a link that was replaced is paid all the same
fresh();
make( MORGAN );
$p = make( MORGAN );
new_invoice( press( $p, array(), array( 'replace' ) ) );
page_asks( rows()[1] );
$zdz_mail = array();
told( 'evt_1', ZDZ_Test_Cards::other( 'pi_old', 50000, 'gbp', (int) rows()[0]['id'] ) );
is_same( array( array( 'paid', 'replaced' ), 'canceled' ), array( statuses(), ZDZ_Test_Cards::$pays['pi_1']['status'] ), 'the link that took its place is closed, so that nobody pays both' );
is_same( 'Look at this payment: £500.00 · Invoice #' . rows()[0]['id'], $zdz_mail[1][1] ?? '', 'the office is told to look' );
has( 'It was paid on a pay link that a newer one had replaced. The newer pay link (#' . rows()[1]['id'] . " on the Invoices page, £500.00, made $today) is closed now, so that it is not paid as well.", $zdz_mail[1][2] ?? '', 'why' );
// the same with a payment that is not what was asked
fresh();
make( MORGAN );
new_invoice( press( make( MORGAN ), array(), array( 'replace' ) ) );
$zdz_mail = array();
told( 'evt_1', ZDZ_Test_Cards::other( 'pi_old', 100, 'gbp', (int) rows()[0]['id'] ) );
is_same( array( 1, 'check' ), array( count( $zdz_mail ), rows()[0]['status'] ), 'a payment to check' );
has( 'It was paid on a pay link that a newer one had replaced.', $zdz_mail[0][2] ?? '', 'says that too' );
// a deposit, then the rest: said, since it can be the same bill paid twice
fresh();
make( MORGAN );
told( 'evt_1', ZDZ_Test_Cards::other( 'pi_a', 50000, 'gbp', (int) rows()[0]['id'] ) );
new_invoice( press( make( MORGAN ), array(), array( 'replace' ) ) );
$zdz_mail = array();
told( 'evt_2', ZDZ_Test_Cards::other( 'pi_b', 50000, 'gbp', (int) rows()[1]['id'] ) );
is_same( array( 'paid', 'paid' ), statuses(), 'both are paid' );
has( 'The same FreshBooks invoice was paid by pay link before: #' . rows()[0]['id'] . " on the Invoices page, £500.00, paid $today. If both were meant, a deposit and then the rest, there is nothing to do. If not, the client has paid twice, and one has to go back.", $zdz_mail[1][2] ?? '', 'the office reads that there was one before' );
has( 'The pay link was for a FreshBooks invoice (1005). This payment is not recorded there by itself', $zdz_mail[1][2] ?? '', 'and that it has to be recorded' );

/* 8. the Invoices page */
fresh();
make( MORGAN );
$i = (int) rows()[0]['id'];
foreach ( array( 'pi_a', 'pi_b' ) as $id ) { told( "evt_$id", ZDZ_Test_Cards::other( $id, 50000, 'gbp', $i ) ); }
new_invoice( press( make( MORGAN ), array(), array( 'replace' ) ) );
new_invoice( press( make( MORGAN ), array(), array( 'replace' ) ) );
make( CASEY );
told( 'evt_less', ZDZ_Test_Cards::other( 'pi_less', 2500, 'usd', (int) rows()[3]['id'] ) );
$draw = static function () { ob_start(); ZIC_Admin::render_dashboard(); return (string) preg_replace( '/\s+/', ' ', (string) ob_get_clean() ); };
$d    = $draw();
has( '<strong>Paid twice.</strong> A second payment came in for an invoice that was already paid. Give it back here.', $d, 'Paid twice' );
is_same( array( 1, 1, 1 ), array( preg_match( '#<td>' . $i . '</td><td>Morgan Example</td><td>[^<]+</td><td>£500\.00</td><td>.*?name="payment_id" value="' . payments( $i )[1]['id'] . '".*?value="500\.00"#', $d ), substr_count( $d, '<td>closed</td>' ), substr_count( $d, 'paid, please check<br><small>asked $100.00, got $25.00</small>' ) ), 'the second payment with its whole amount filled in, the replaced link closed, and the odd one with both sums' );
refund( payments( $i )[1]['id'], '500' );
refund( payments( $i )[0]['id'], '500' );
$d = $draw();
has( 'Paid twice.', $d, 'nothing is left to give back', false );
has( '>Check with the card service</button> <br><small>2 payments came in for this invoice</small>', $d, 'and what is written here can be asked about' );
is_same( array(), array_values( array_filter( explode( "\n", (string) file_get_contents( $zdz_log ) ), static function ( $l ) { return (bool) preg_match( '~/pay/|example\.com|Morgan|Casey|PHP (?:Warning|Notice|Fatal|Deprecated)~', $l ); } ) ), 'the log holds no link, no name, and no warning' );

the_end();
