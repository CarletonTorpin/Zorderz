<?php
/**
 * From an opened estimate or invoice to the Document desk (ZEST_Desk_Door): there is a way only while the desk can do what the
 * billing system cannot just now, or for good where there is none; to the very document, the newest one; and only for
 * somebody who may use the desk and sees prices.
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-desk-door.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/estimate-away-bed.php';
require_once $zdz_est . 'class-zest-desk-door.php';
$desk              = $site->store();
ZEST_Desk::$mailer = static function () { return true; };
ZEST_Desk_Catchup::set( true );
ZEST_Away::set( true );

/** The way from the opened estimate, as its screen is told. */
function door( array $r, int $uid = ALEX ): ?array {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$row = row( $r );
	list( , $from ) = ZEST_Deposit_Check::doc_for( $row );
	return ZEST_Desk_Door::for_row( $row, $from, $uid );
}
function copy_door( string $kind, string $id, int $uid = ALEX ): ?array {
	$GLOBALS['zdz_test_current_user'] = $uid;
	return ZEST_Desk_Door::for_copy( $kind, $id, $uid );
}

$r  = make();
$id = (string) $r['id'];
ZEST_Billing_Doc::read( 'estimate', $id );
is_same( null, door( $r ), 'the billing system answers: it does all of this itself' );
away();
$site->later();
$d = door( $r );
is_same( array( 'old' => array( 'kind' => 'estimate', 'id' => $id ) ), $d['what'] ?? null, 'it does not answer: the desk has the estimate too' );
is_same( 'Make its invoice, or save a PDF', $d['label'] ?? '', 'sending it is on its own sheet' );
is_same( $d['what'], copy_door( 'estimate', $id )['what'] ?? null, 'the same from the copy under Documents' );
has( 'Send it', copy_door( 'estimate', $id )['label'] ?? '', 'where it could not be sent otherwise' );
is_same( null, door( $r, JORDAN ), 'somebody whose estimate it is not has no way there' );
is_same( null, copy_door( 'estimate', $id, JORDAN ), 'nor from the copy' );
$answer = request( array( 'ZEST_Desk', 'ajax_old_get' ), array( 'kind' => 'estimate', 'fb_id' => $id ) );
is_same( array( true, '1001' ), array( $answer[0], $answer[1]['old']['number'] ?? '' ), 'and the desk opens it: ' . ( $answer[1]['message'] ?? '' ) );
$link = request( array( 'ZEST_Desk', 'ajax_old_link' ), array( 'kind' => 'estimate', 'fb_id' => $id, 'for' => 'paper' ) );
is_same( array( true, true, 0 ), array( $link[0], $link[1]['made'] ?? null, $desk->asked( 'doc.emailed' ) ), 'its record for an invoice or a PDF is made without an email: ' . ( $link[1]['message'] ?? '' ) );
is_same( false, request( array( 'ZEST_Desk', 'ajax_old_link' ), array( 'kind' => 'estimate', 'fb_id' => $id, 'for' => 'paper' ) )[1]['made'] ?? null, 'and only once' );

list( $ok, $out ) = by_hand( $r, array( array( 'type' => 'qty', 'line' => 1, 'to' => '4' ) ) );
is_same( true, $ok, 'changed meanwhile: ' . ( $out['message'] ?? '' ) );
is_same( array( 'doc' => rec( $r )['doc_id'] ), door( $r )['what'] ?? null, 'now the way is to the changed one, never to the older one beside it' );
is_same( array( 'doc' => rec( $r )['doc_id'] ), copy_door( 'estimate', $id )['what'] ?? null, 'from the copy too' );
$g = request( array( 'ZEST_Desk', 'ajax_get' ), array( 'id' => rec( $r )['doc_id'] ) );
is_same( array( true, (int) $r['row_id'] ), array( $g[0], $g[1]['doc']['est_row'] ?? 0 ), 'which the desk opens as the estimate it stands for' );

$n = make();
is_same( array( 'doc' => rec( $n )['doc_id'] ), door( $n )['what'] ?? null, 'a new one that only the desk has' );
back();
line();
is_same( array( null, null ), array( door( $n ), door( $r ) ), 'once the billing system has them, it is as always' );

/* its customer said yes, and then the billing system does not answer: the invoice is what is wanted now */

$y  = make();
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'accepted', 'accepted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $y['row_id'] ) );
ZEST_Billing_Doc::read( 'estimate', (string) $y['id'] );
away();
$site->later();
is_same( array( 'old' => array( 'kind' => 'estimate', 'id' => (string) $y['id'] ) ), door( $y )['what'] ?? null, 'an accepted one: the way is there' );
$yes = request( array( 'ZEST_Desk', 'ajax_old_get' ), array( 'kind' => 'estimate', 'fb_id' => (string) $y['id'] ) )[1]['old'] ?? array();
is_same( array( false, true ), array( $yes['can_resend'] ?? null, $yes['can_paper'] ?? null ), 'it is not sent again, and has its invoice and its PDF: ' . ( $yes['resend_no'] ?? '' ) );
is_same( array( false, 'accepted' ), array_slice( array( ( $l = request( array( 'ZEST_Desk', 'ajax_old_link' ), array( 'kind' => 'estimate', 'fb_id' => (string) $y['id'], 'for' => 'send' ) ) )[0], $l[1]['code'] ?? '' ), 0, 2 ), 'nobody sends it again' );
$l = request( array( 'ZEST_Desk', 'ajax_old_link' ), array( 'kind' => 'estimate', 'fb_id' => (string) $y['id'], 'for' => 'paper' ) );
is_same( true, $l[0], 'its record for the invoice: ' . ( $l[1]['message'] ?? '' ) );
back();
line();

/* who has it at all */

away();
$site->later();
$GLOBALS['zdz_test_user_meta'][ ALEX ]['zdz_allowed_apps'] = array( 'estimate-creator' );
is_same( null, door( $n ), 'without the desk among their apps: no way there' );
$GLOBALS['zdz_test_user_meta'][ ALEX ]['zdz_allowed_apps'] = array( 'estimate-creator', 'document-desk' );
$GLOBALS['zdz_test_filters']['zest_field_permissions'] = static function ( $p ) { return array( 'view_pricing' => false ) + (array) $p; };
is_same( array( null, null ), array( door( $n ), copy_door( 'estimate', $id ) ), 'somebody who sees no prices: every paper there has them' );
unset( $GLOBALS['zdz_test_filters']['zest_field_permissions'] );
is_same( false, null === door( $n ), '(they are back)' );
is_same( null, ZEST_Desk_Door::for_row( array( 'status' => 'void' ) + row( $n ), 'local', ALEX ), 'one that was taken off the lists' );

/* the switch off: the screen shows its own copy, and the desk can still send the billing system's */

ZEST_Away::set( false );
$site->later();
away();
$d = door( $n );
is_same( array( array( 'old' => array( 'kind' => 'estimate', 'id' => (string) row( $n )['billing_doc_id'] ) ), 'Send it, make its invoice, or save a PDF' ), array( $d['what'] ?? null, $d['label'] ?? '' ), 'with the switch off the desk is the way to send it' );
update_option( 'zest_desk_mode', 'off' );
is_same( null, door( $n ), 'the desk off: no way' );
update_option( 'zest_desk_mode', 'on' );
back();

/* no billing system */

ZEST_Away::set( true );
ZDZ_Test_FB::$on = false;
$site->later();
$o = make();
$d = door( $o );
is_same( array( array( 'doc' => rec( $o )['doc_id'] ), 'Make its invoice, or save a PDF' ), array( $d['what'] ?? null, $d['label'] ?? '' ), 'no billing system: the desk has it for good, and makes its invoice and its PDF' );
no_word_of_it( $d['label'] ?? '', 'the button' );

/* one estimate, one invoice: here or on the desk */

function zest_rest_admin_only() { return ALEX === (int) $GLOBALS['zdz_test_current_user']; }
$GLOBALS['zdz_test_current_user'] = ALEX;
is_same( null, ZEST_Sheet::own_invoice( row( $o ) ), 'the desk makes its invoice, so the site offers none beside it' );
is_same( false, request( array( 'ZEST_Sheet', 'ajax_invoice' ), array( 'id' => (string) $o['row_id'] ) )[0], '  nor when it is asked for all the same' );
update_option( 'zest_desk_mode', 'off' );
is_same( 0, ZEST_Sheet::own_invoice( row( $o ) )['id'] ?? null, 'with the desk off the site makes it' );
$wpdb->query( 'CREATE TABLE wp_zest_invoices ( id INTEGER PRIMARY KEY, invoice_number TEXT, total_amount REAL, status TEXT, customer_name TEXT )' );
$wpdb->query( "INSERT INTO wp_zest_invoices ( id, invoice_number, total_amount, status, customer_name ) VALUES ( 41, '1007', 300, 'sent', 'Morgan Example' )" );
$here = 41;
$wpdb->update( 'wp_zest_estimates', array( 'converted_invoice_id' => $here, 'status' => 'converted' ), array( 'id' => $o['row_id'] ) );
update_option( 'zest_desk_mode', 'on' );
is_same( '1007', ZEST_Sheet::own_invoice( row( $o ) )['number'] ?? null, 'one that is there is opened' );
$form = array( 'kind' => 'invoice', 'number' => '', 'from_id' => rec( $o )['doc_id'], 'customer' => json_encode( array( 'first' => 'Morgan', 'last' => 'Example', 'email' => 'morgan@example.com' ) ), 'lines' => json_encode( array( array( 'name' => 'Widget', 'qty' => '1', 'rate' => '10' ) ) ) );
$had  = count( $desk->docs );
$r    = request( array( 'ZEST_Desk', 'ajax_save' ), $form );
is_same( array( false, 'invoiced', '1007', true, $had ), array( $r[0], $r[1]['code'] ?? '', $r[1]['fb_invoice']['number'] ?? '', $r[1]['fb_invoice']['here'] ?? null, count( $desk->docs ) ), 'and the desk asks before it makes a second one: ' . ( $r[1]['message'] ?? '' ) );
$r = request( array( 'ZEST_Desk', 'ajax_save' ), array( 'second_invoice' => 'site:' . $here ) + $form );
is_same( array( true, $had + 1 ), array( $r[0], count( $desk->docs ) ), '  a yes to it is a yes: ' . ( $r[1]['message'] ?? '' ) );
done();
