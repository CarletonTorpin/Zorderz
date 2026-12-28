<?php
/**
 * The sealed history on the Document desk: its part of the Admin panel and who may touch it, the look-up of a number, an estimate
 * made in the billing system itself opened and sent again, what is refused and in which words, and the question before a second
 * invoice of one estimate.
 *
 * Standalone (a PHP process of its own). Run: php tests/unit/test-history-desk.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/history-site.php';

const OWNER  = 1;
const ADMIN  = 2;
const OFFICE = 3;
const SALES  = 4;
const TECH   = 5;

/** A site whose history has estimate 501 (made in the billing system itself) and invoice 9001, and lets such an estimate be sent again. */
function made_there( array $over = array(), array $ledger = array() ): void {
	foreach ( array( OWNER, ADMIN, OFFICE ) as $id ) {
		$GLOBALS['zdz_test_user_meta'][ $id ]['zdz_view_others_data'] = '1';
	}
	HistBooks::estimate( '501', $over + array( 'email' => 'morgan@example.com', 'terms' => 'Net 30' ) );
	HistSite::ledger_row( '501', $ledger );
	HistBooks::invoice( '9001' );
	HistInvoices::read( '9001', time() - 9000 );
	HistSite::on();
	HistSite::runs( 14 );
	update_option( ZEST_History_Copy::RESEND, 'on' );
}
function opened( int $uid = OWNER ): ZDZ_Test_DeskCore_Reply { return HistSite::press( $uid, 'old_get', array( 'kind' => 'estimate', 'fb_id' => '501' ) ); }
function linked( int $uid = OWNER ): ZDZ_Test_DeskCore_Reply { return HistSite::press( $uid, 'old_link', array( 'kind' => 'estimate', 'fb_id' => '501', 'for' => 'send', 'to' => 'morgan@example.com' ) ); }
function row_of( ZDZ_Test_DeskCore_Reply $r, string $id = '501' ): array { return array_column( $r->data['rows'] ?? array(), null, 'fb_id' )[ $id ] ?? array(); }

check( 'the panel and its switch', function () {
	HistBooks::estimate( '501' );
	$p = HistSite::press( OWNER, 'admin' )->data['history'];
	same( array( 'off', 'History of FreshBooks', 'Off: nothing is copied.' ), array( $p['mode'], $p['title'], $p['say'] ), 'off, as it ships' );
	foreach ( array( SALES, TECH ) as $uid ) {
		same( 403, HistSite::press( $uid, 'admin_set', array( 'history' => 'on', 'history_code' => ZEST_Docs_Gate::key_code() ) )->status, 'not for person ' . $uid );
		same( 403, HistSite::press( $uid, 'history_get', array( 'kind' => 'estimate', 'number' => 'N501' ) )->status, 'nor the look-up' );
	}
	same( 'off', ZEST_History_Copy::mode(), 'nothing changed' );
	$r = HistSite::press( OWNER, 'admin_set', array( 'history' => 'on' ) );
	same( array( false, 'history_need_code' ), array( $r->ok, $r->code() ), 'on asks for the code' );
	$r = HistSite::press( OWNER, 'admin_set', array( 'history' => 'on', 'history_code' => 'AAAA-BBBB-CCCC' ) );
	same( 'history_wrong', $r->code(), 'another code' );
	$r = HistSite::press( OWNER, 'admin_set', array( 'history' => 'on', 'history_code' => ZEST_Docs_Gate::key_code() ) );
	same( array( true, 'on', false ), array( $r->ok, $r->data['history']['mode'], $r->data['history']['need_code'] ), 'the right one' );
	same( 'on', HistSite::press( OWNER, 'admin_set', array( 'history_resend' => 'on' ) )->data['history']['resend'] ? 'on' : 'off', 'sending again allowed' );
	HistSite::press( OWNER, 'admin_set', array( 'history_resend' => 'off' ) );
	same( 'off', get_option( ZEST_History_Copy::RESEND ), 'and not' );
	same( 'paused', HistSite::press( OWNER, 'admin_set', array( 'history' => 'paused' ) )->data['history']['mode'], 'paused' );
	same( 'on', HistSite::press( OWNER, 'admin_set', array( 'history' => 'on' ) )->data['history']['mode'], 'on again without the code' );
	HistSite::press( OWNER, 'admin_set', array( 'schedule' => 'off' ) );
	same( 'on', ZEST_History_Copy::mode(), 'another switch leaves it alone' );
} );

check( 'the panel while the gateway is an old one, and while it is away', function () {
	made_there();
	HistSite::$store->is = 'old';
	$r = HistSite::press( OWNER, 'admin' );
	same( array( true, null ), array( $r->ok, $r->data['history']['table']['rows'][0][2] === '-' ? null : 'counted' ), 'the desk\'s panel is drawn, and what the store has is not claimed' );
	HistSite::$store->is = '';
	HistSite::$desk->wrong['stats'] = array( 'down' );
	$n = count( HistSite::$store->ops );
	HistSite::press( OWNER, 'admin' );
	same( $n, count( HistSite::$store->ops ), 'a gateway that gave no answer a moment ago is not asked again' );
} );

check( 'a number, looked up', function () {
	made_there( array( 'estimate_number' => '0016' ) );
	$r = HistSite::press( OWNER, 'history_get', array( 'kind' => 'estimate', 'number' => '#16' ) );
	same( array( true, '0016', 'Morgan Example', '200.00', false, '' ), array( $r->ok, $r->data['found']['number'], $r->data['found']['customer'], $r->data['found']['total'], $r->data['found']['summary'], $r->data['found']['currency'] ), 'found, however it is typed' );
	ok( 0 === strpos( $r->data['found']['say'], 'From the sealed copy. Its status in the billing system then: Sent.' ) && isset( $r->data['paper']['lines'] ), 'with what it is, and its paper' );
	same( '200.00', HistSite::press( OWNER, 'history_get', array( 'kind' => 'invoice', 'number' => 'N9001' ) )->data['found']['owed'], 'an invoice, with what is owed' );
	same( array( 'not_found', 'There is no estimate #77 in the copy that you can open.' ), array( ( $n = HistSite::press( OWNER, 'history_get', array( 'kind' => 'estimate', 'number' => '77' ) ) )->code(), $n->data['message'] ), 'one that is not there' );
	same( 'history_number', HistSite::press( OWNER, 'history_get', array( 'kind' => 'estimate', 'number' => ' ' ) )->code(), 'no number' );
	HistBooks::estimate( '502', array( 'estimate_number' => '16', 'fname' => 'Casey' ) );
	HistSite::ledger_page( 'estimates', array( HistBooks::$estimates['502'] ) );
	HistSite::run();
	$r = HistSite::press( OWNER, 'history_get', array( 'kind' => 'estimate', 'number' => '16' ) );
	same( array( 2, '2 documents have this number. Choose one.' ), array( count( $r->data['pick'] ?? array() ), $r->data['say'] ?? '' ), 'two with one number: a choice' );
	same( 'Casey Example', HistSite::press( OWNER, 'history_get', array( 'kind' => 'estimate', 'number' => '16', 'fb_id' => '502' ) )->data['found']['customer'], 'and the chosen one' );
	foreach ( array( 'Morgan', 'Casey' ) as $w ) {
		ok( false === strpos( HistSite::log(), $w ), 'no log line has a name' );
	}
	ZEST_Docs_Gate::$key = base64_encode( str_repeat( "\x02", 32 ) );
	same( 'not_found', HistSite::press( OWNER, 'history_get', array( 'kind' => 'estimate', 'number' => '16' ) )->code(), 'with another key nothing is found' );
} );

check( 'a tax or a discount there is said with its own total', function () {
	made_there( array( 'amount' => array( 'amount' => '205.00', 'code' => 'USD' ), 'discount_total' => array( 'amount' => '-10.00', 'code' => 'USD' ) ) );
	$t = HistSite::press( OWNER, 'history_get', array( 'kind' => 'estimate', 'number' => 'N501' ) )->data['paper'];
	ok( false !== strpos( (string) json_encode( $t ), '205.00' ) && false !== strpos( (string) json_encode( $t ), '15.00' ), 'the billing system\'s total, its tax, and its discount: ' . json_encode( $t['totals'] ?? $t ) );
	$r = opened();
	same( array( true, 'history_totals' ), array( $r->ok, $r->data['old']['resend_code'] ), 'it can be read, and not sent again' );
	same( 'history_totals', linked()->code(), 'not by a request either' );
} );

check( 'today\'s behavior until it is allowed', function () {
	made_there();
	update_option( ZEST_History_Copy::RESEND, 'off' );
	$r = row_of( HistSite::press( OWNER, 'old_list', array( 'kind' => 'estimate' ) ) );
	same( array( true, false ), array( $r['fb_only'], isset( $r['in_copy'] ) ), 'a line in the list' );
	$o = opened();
	same( array( false, 'That document was not found.' ), array( $o->ok, $o->data['message'] ), 'that does not open' );
	same( false, linked()->ok, 'nor is it sent' );
} );

check( 'an estimate made in the billing system, opened and sent again', function () {
	made_there();
	foreach ( array( OWNER, ADMIN, OFFICE ) as $uid ) {
		$r = row_of( HistSite::press( $uid, 'old_list', array( 'kind' => 'estimate' ) ) );
		same( true, $r['in_copy'] ?? null, 'person ' . $uid . ' can open it' );
	}
	foreach ( array( SALES, TECH ) as $uid ) {
		same( array(), row_of( HistSite::press( $uid, 'old_list', array( 'kind' => 'estimate' ) ) ), 'person ' . $uid . ' has no line of it' );
		same( array( false, false ), array( opened( $uid )->ok, linked( $uid )->ok ), 'and cannot open or send it' );
	}
	$o = opened( OFFICE );
	same( array( true, 'history', true, '', '200.00', 'sent' ), array( $o->ok, $o->data['old']['source'], $o->data['old']['can_resend'], $o->data['old']['resend_no'], $o->data['old']['total'], $o->data['old']['status'] ), 'opened by the office' );
	$l = linked( OFFICE );
	same( true, $l->ok, 'brought onto the desk: ' . ( $l->data['message'] ?? '' ) );
	$id = $l->data['id'];
	$e  = HistSite::press( OFFICE, 'email', array( 'id' => $id, 'to' => 'morgan@example.com' ) );
	same( true, $e->ok, 'and sent: ' . ( $e->data['message'] ?? '' ) );
	same( 'morgan@example.com', ZEST_Desk::$mailer->sent[0]['to'], 'to the customer' );
	ok( false !== strpos( ZEST_Desk::$mailer->sent[0]['html'], 'N501' ), 'with the billing system\'s number' );
	same( 1, row_of( HistSite::press( OWNER, 'old_list', array( 'kind' => 'estimate' ) ) )['desk']['emailed_count'], 'the list says it was sent' );
	same( 'Net 30', HistSite::press( OWNER, 'get', array( 'id' => $id ) )->data['doc']['terms'], 'its page shows the billing system\'s own terms' );
	same( array(), array_values( array_filter( HistBooks::$asked, static function ( $a ) { return 'GET' !== $a[0]; } ) ), 'nothing was written to the billing system' );

	// it is changed there after that
	HistBooks::edited( 'estimate', '501', array( 'terms' => 'Net 10' ), '2026-06-01 10:00:00' );
	HistSite::request();
	HistSite::ledger_page( 'estimates', array( HistBooks::$estimates['501'] ) );
	HistSite::ledger_row( '501' );
	$x = HistSite::press( OWNER, 'email', array( 'id' => $id, 'to' => 'morgan@example.com' ) );
	same( 'stale', $x->code(), 'a newer version is on its way: not now' );
	HistSite::run();
	$x = HistSite::press( OWNER, 'email', array( 'id' => $id, 'to' => 'morgan@example.com' ) );
	same( 'changed_since', $x->code(), 'the desk\'s copy says other terms than the estimate has now: not sent' );
	same( 'changed_since', opened()->data['old']['resend_code'], 'and the opened document says so too' );
	same( 1, count( ZEST_Desk::$mailer->sent ), 'the customer got one email' );

	// what is on the desk stays readable, and says why it does not go
	$say = static function () use ( $id ): string { return (string) HistSite::press( OWNER, 'email', array( 'id' => $id, 'to' => 'morgan@example.com' ) )->data['message']; };
	update_option( ZEST_History_Copy::RESEND, 'off' );
	ok( false !== strpos( $say(), 'is not allowed on this site any more' ), 'forbidden since: said so, never "not found"' );
	ZEST_History_Copy::press( OWNER, 'off' );
	ok( false !== strpos( $say(), 'The history of the billing system is not on now' ), 'the history is off' );
	same( true, HistSite::press( OWNER, 'get', array( 'id' => $id ) )->ok, 'the record itself opens' );
} );

check( 'what is not sent again, and why', function () {
	$cases = array(
		'accepted'         => array( array( 'ui_status' => 'accepted' ), array() ),
		'not_open'         => array( array( 'vis_state' => 2 ), array() ),
		'history_unknown'  => array( array( 'ui_status' => 'something' ), array() ),
		'stale'            => array( array(), array( 'amount' => '250.00' ) ),
		'history_currency' => array( array( 'currency_code' => 'EUR' ), array() ),
		'history_long'     => array( array( 'lines' => array( HistBooks::line( str_repeat( 'Widget ', 40 ), '', 1, 10.0 ) ) ), array() ),
		'zero'             => array( array( 'lines' => array( HistBooks::line( 'Widget', '', 1, 0.0 ) ) ), array() ),
		'history_number'   => array( array( 'estimate_number' => 'N(501)' ), array() ),
	);
	foreach ( $cases as $code => $c ) {
		HistSite::fresh();
		made_there( $c[0], $c[1] );
		$o = opened();
		same( array( true, false, $code ), array( $o->ok, $o->data['old']['can_resend'], $o->data['old']['resend_code'] ), $code . ': it opens, and says why not' );
		$l = linked();
		same( array( false, $o->data['old']['resend_no'] ), array( $l->ok, $l->data['message'] ), $code . ': the same words for the request itself' );
	}
	HistSite::fresh();
	made_there( array(), array( 'vis_state' => 1 ) );
	same( 'That document was not found.', opened()->data['message'], 'deleted there: not found' );
	HistSite::fresh();
	made_there();
	$GLOBALS['wpdb']->insert( 'wp_zest_estimates', array( 'billing_doc_id' => '501', 'pv_test' => 1, 'doc_type' => 'estimate' ) );
	same( 'That document was not found.', opened()->data['message'], 'a test record of it stays hidden' );
	HistSite::fresh();
	made_there();
	HistSite::$desk->wrong['hist.get'] = array( 'down' );
	same( 'The sealed copy of this estimate could not be read just now. Try again in a moment.', opened()->data['message'], 'the store is away: said so' );
	$GLOBALS['wpdb']->broken = array( 'wp_zana_ledger_estimates' );
	same( 'read_failed', opened()->code(), 'the ledger is away: never "nothing against it"' );
} );

check( 'an approval counts only for what its customer saw', function () {
	made_there();
	$body = HistSite::$desk->opened( linked()->data['id'] );
	$seen = ZEST_Desk_Old::approved_seen( 'd_' . str_repeat( 'a', 20 ), $body );
	$live = HistBooks::$estimates['501'];
	same( true, $seen['h'] ?? false, 'it is known to come from the history' );
	$ask  = static function ( array $over ) use ( $seen, $live ): ?bool { return ZEST_Desk_Old::fb_still( 20000, $seen, $over + $live, true ); };
	same( array( true, false, false, false, null ), array( $ask( array() ), $ask( array( 'terms' => 'Net 10' ) ), $ask( array( 'notes' => 'More' ) ), $ask( array( 'currency_code' => 'EUR' ) ), $ask( array( 'lines' => array() ) ) ), 'the same; other terms; other notes; another currency; an answer without lines' );
} );

check( 'a second invoice of one estimate is asked for first', function () {
	global $wpdb;
	made_there( array( 'ui_status' => 'invoiced' ) );
	$wpdb->insert( 'wp_zana_ledger_invoices', array( 'invoice_id' => 9001, 'estimate_id' => 501, 'invoice_number' => 'INV-7' ) );
	$wpdb->insert( 'wp_zest_estimates', array( 'billing_doc_id' => '501', 'billing_doc_num' => 'N501', 'customer_name' => 'Morgan Example', 'items_json' => '[{"description":"Widget","unit_price":100,"quantity":2}]', 'status' => 'sent', 'doc_type' => 'estimate', 'created_by' => SALES ) );
	same( array( 'number' => 'INV-7', 'key' => '501:INV-7' ), ZEST_Desk_Old::invoiced( '501' ), 'the billing system has one' );
	$post = array( 'kind' => 'invoice', 'customer' => array( 'name' => 'Morgan Example', 'email' => 'morgan@example.com' ), 'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'rate' => '10.00' ) ), 'notes' => '', 'terms' => '', 'for' => OWNER, 'from_fb' => 'N501' );
	$r    = HistSite::press( OWNER, 'save', $post );
	same( array( false, 'invoiced', '501:INV-7' ), array( $r->ok, $r->code(), $r->data['fb_invoice']['key'] ?? '' ), 'not saved: ' . ( $r->data['message'] ?? '' ) );
	ok( false !== strpos( (string) $r->data['message'], '#INV-7' ), 'with its number' );
	same( 'invoiced', HistSite::press( OWNER, 'save', array( 'second_invoice' => '501:INV-6' ) + $post )->code(), 'a yes to another invoice is no yes to this one' );
	$r = HistSite::press( OWNER, 'save', array( 'second_invoice' => '501:INV-7' ) + $post );
	same( true, $r->ok, 'confirmed: saved. ' . ( $r->data['message'] ?? '' ) );
	same( true, HistSite::press( OWNER, 'save', array( 'kind' => 'estimate' ) + $post )->ok, 'a new estimate from it is nobody\'s question' );
	$wpdb->raw( 'UPDATE wp_zana_ledger_invoices SET vis_state = 1' );
	$wpdb->raw( "UPDATE wp_zana_ledger_estimates SET invoiced = 0, status_label = 'accepted', accepted = 1" );
	same( null, ZEST_Desk_Old::invoiced( '501' ), 'the invoice was deleted there, and the estimate is only accepted: no question' );
	$wpdb->broken = array( 'wp_zana_ledger_' );
	ZEST_Desk_Old::flush();
	same( null, ZEST_Desk_Old::invoiced( '501' ), 'what cannot be read just now is not asked about' );
} );

finish();
