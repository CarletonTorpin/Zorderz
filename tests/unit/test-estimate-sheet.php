<?php
/**
 * One estimate's sheet and the lists, with the whole Estimates app loaded: a customer's yes recorded and what follows from
 * it, where an estimate stands, an email address and a correction, the reference and the notes, asking the billing system,
 * what it was made from, off the lists and back, whose it is, and what each person may see and change.
 *
 * Standalone (its own PHP process: working hooks, and requests that end). Run: php tests/unit/test-estimate-sheet.php
 */

require __DIR__ . '/support/estimate-site.php';

foreach ( array( 'get_user_meta', 'update_user_meta', 'add_user_meta' ) as $f ) {
	if ( ! function_exists( $f ) ) {
		if ( 'get_user_meta' === $f ) { function get_user_meta( $uid, $key = '', $single = false ) { $m = $GLOBALS['zdz_test_user_meta'][ (int) $uid ] ?? array(); return '' === $key ? array_map( static function ( $v ) { return array( $v ); }, $m ) : ( $m[ $key ] ?? '' ); } }
		if ( 'update_user_meta' === $f ) { function update_user_meta( $uid, $key, $v ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; } }
		if ( 'add_user_meta' === $f ) { function add_user_meta( $uid, $key, $v, $one = false ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; } }
	}
}

/** The billing system: documents and customers by id. `down`: nothing answers; `refuses`: no write is taken. */
final class Sheet_Billing {
	public static $docs    = array();
	public static $clients = array();
	public static $down    = false;
	public static $refuses = false;
	public static $puts    = array();

	public static function call( $method, $path, $body = array() ) {
		if ( self::$down ) { return null; }
		if ( 'LIST' === $method ) { return array( 'items' => array_values( array_filter( self::$docs, static function ( $d ) use ( $path ) { return isset( $d[ $path . '_number' ] ); } ) ), 'pages' => 1 ); }
		if ( preg_match( '#/users/clients/(\d+)#', $path, $m ) ) {
			if ( 'PUT' === $method ) {
				self::$puts[] = array( 'client', $m[1], $body['client'] );
				if ( self::$refuses ) { return null; }
				self::$clients[ $m[1] ] = $body['client'] + self::$clients[ $m[1] ];
			}
			return array( 'response' => array( 'result' => array( 'client' => self::$clients[ $m[1] ] ?? null ) ) );
		}
		if ( ! preg_match( '#/(estimate|invoice)s/\1s/(\d+)#', $path, $m ) || ! isset( self::$docs[ $m[2] ] ) ) { return array( 'response' => array( 'result' => array() ) ); }
		if ( 'PUT' === $method ) {
			self::$puts[] = array( $m[1], $m[2], $body[ $m[1] ] );
			if ( self::$refuses ) { return null; }
			foreach ( $body[ $m[1] ] as $k => $v ) {
				if ( 'action_email' === $k ) { self::$docs[ $m[2] ]['status'] = 2; }
				elseif ( ! in_array( $k, array( 'email_recipients', 'estimate_customized_email' ), true ) ) { self::$docs[ $m[2] ][ $k ] = $v; }
			}
		}
		return array( 'response' => array( 'result' => array( $m[1] => self::$docs[ $m[2] ] ) ) );
	}
}
/** The platform's own connection: only whether it is there. */
final class ZDZ_Core_FreshBooks {
	public function is_configured() { return true; }
	/** What a list asked for by a parameter it does not have gives: any other list. */
	public function get_estimates( $q = array() ) { return array( 'response' => array( 'result' => array( 'estimates' => array_values( Sheet_Billing::$docs ) ) ) ); }
	public function __call( $m, $a ) { return array(); }
}

const ALEX  = 61; // sales
const SAM   = 62; // sales
const DEVIN = 63; // the office
const RILEY = 64; // the shared device
const CASEY = 65; // the owner
$db = est_site_boot( array(
	ALEX  => array( 'zdz_sales', 'AA', 'Alex Example', 'alex@example.com' ),
	SAM   => array( 'zdz_sales', 'SS', 'Sam Example', 'sam@example.com' ),
	DEVIN => array( 'zdz_operator', 'DD', 'Devin Example', 'devin@example.com' ),
	RILEY => array( 'zdz_general', '', 'Riley', 'riley@example.com' ),
	CASEY => array( 'zdz_owner', 'CC', 'Casey Example', 'casey@example.com' ),
) );
ZEST_Billing_Doc::$account   = 'acc1';
ZEST_Billing_Doc::$transport = array( 'Sheet_Billing', 'call' );

function row( int $id ): array { global $wpdb; return (array) $wpdb->get_row( "SELECT * FROM wp_zest_estimates WHERE id = {$id}", ARRAY_A ); }
/** An estimate of Alex's: its row id. With a billing id it is there too, for the same two widgets at 100. */
function made( array $over = array(), array $there = array() ): int {
	global $wpdb;
	static $n = 1000;
	$n++;
	$over += array( 'customer_name' => 'Morgan Example', 'customer_email' => 'morgan@example.com', 'customer_phone' => '555-0142', 'customer_street' => '12 Example Street', 'customer_city' => 'Springfield', 'customer_state' => 'NY', 'customer_zip' => '00001',
		'salesperson' => 'AA', 'created_by' => ALEX, 'created_at' => current_time( 'mysql' ), 'billing_doc_num' => (string) $n, 'billing_doc_id' => (string) ( 4000 + $n ), 'billing_cust_id' => '77', 'doc_type' => 'estimate', 'status' => 'created', 'item_count' => 1,
		'items_json' => '[{"description":"Widget","sub_description":"Blue","unit_price":100,"quantity":2}]', 'rejected_json' => '[]', 'notes' => 'Leave it by the door.', 'input_text' => '' );
	$wpdb->insert( 'wp_zest_estimates', $over );
	$id = (int) $wpdb->insert_id;
	if ( '' !== $over['billing_doc_id'] ) {
		Sheet_Billing::$docs[ $over['billing_doc_id'] ] = $there + array( 'id' => (int) $over['billing_doc_id'], 'estimate_number' => $over['billing_doc_num'], 'vis_state' => 0, 'status' => 1, 'create_date' => '2026-01-05', 'customerid' => 77, 'notes' => $over['notes'], 'terms' => 'Payment on completion.', 'po_number' => '',
			'amount' => array( 'amount' => '200.00', 'code' => 'USD' ), 'fname' => 'Morgan', 'lname' => 'Example', 'lines' => array( array( 'name' => 'Widget', 'description' => 'Blue', 'qty' => '2', 'unit_cost' => array( 'amount' => '100.00', 'code' => 'USD' ), 'type' => 0 ) ) );
		Sheet_Billing::$clients['77'] = array( 'id' => 77, 'fname' => 'Morgan', 'lname' => 'Example', 'email' => 'morgan@example.com', 'mob_phone' => '555-0142', 'p_street' => '12 Example Street', 'p_city' => 'Springfield', 'p_province' => 'NY', 'p_code' => '00001' );
	}
	return $id;
}
function doc_of( int $id ): array { return Sheet_Billing::$docs[ row( $id )['billing_doc_id'] ]; }
function load( int $id ) { return est_site_post( 'zest_line_edits_load', array( 'id' => (string) $id ) ); }
function events( string $hook ): array { return array_values( array_filter( est_site_fired(), static function ( $e ) use ( $hook ) { return $hook === ( $e[0] ?? $e ); } ) ); }

echo "== the customer said yes\n";
/** What the billing system's own estimate is told. */
final class Sheet_Books {
	public static $said  = array();
	public static $takes = true;
}
$heard = array();
add_action( 'zest_estimate_accepted', static function ( $row, $source, $detail ) use ( &$heard ) { $heard[] = array( (int) $row['id'], $source, $detail['who'], $detail['via'] ); }, 10, 3 );
ZEST_Accept_Record::$books = static function () { return null; };
$id = made();
as_user( SAM );
$r = est_site_post( 'zest_mark_accepted', array( 'id' => (string) $id ) );
ok( false === $r->ok && 'not_yours' === $r->data['code'] && 403 === $r->status, 'only by somebody it belongs to', $r->data );
as_user( RILEY );
ok( 403 === est_site_post( 'zest_mark_accepted', array( 'id' => (string) $id ) )->status, 'never on the shared device' );
as_user( ALEX );
$fp = ZEST_Approve::approval_fp( ZEST_Deposit_Check::doc_for( row( $id ), false )[0] );
$r  = est_site_post( 'zest_mark_accepted', array( 'id' => (string) $id ) );
$is = row( $id );
ok( $r->ok && 'accepted' === $is['status'] && (string) ALEX === (string) $is['accepted_by'] && 'manual' === $is['accepted_source'] && ! empty( $is['accepted_at'] ), 'recorded, by whom and how', array( $r->data, $is ) );
$last = substr( $is['notes'], strrpos( $is['notes'], "\n" ) + 1 );
ok( 0 === strpos( $is['notes'], "Leave it by the door.\n" ) && 'Accepted for the customer, recorded by AA - ' . wp_date( 'n/j/Y' ) === $last && ZEST_Accept_Record::is_line( $last ), 'one line in the notes, under what was there', $is['notes'] );
same( array( array( $id, 'manual', 'staff', 'manual' ) ), $heard, 'everything that waits for an acceptance is told, once' );
same( $fp, ZEST_Approve::approval_fp( ZEST_Deposit_Check::doc_for( $is, false )[0] ), 'an approval stands: that line changes nothing the customer was asked' );
$r = est_site_post( 'zest_mark_accepted', array( 'id' => (string) $id ) );
ok( false === $r->ok && 'already' === $r->data['code'] && 1 === count( $heard ) && 1 === substr_count( row( $id )['notes'], 'Accepted for the customer' ), 'a second press says so and does nothing', $r->data );
foreach ( array( 'accepted for the customer' => false, 'Accepted for the customer, recorded by AA - 1/5/2026' => true, 'Accepted for the customer, recorded by AA - 1/5/2026 and call him' => false ) as $words => $is_one ) {
	same( $is_one, ZEST_Accept_Record::is_line( $words ), '  the line and nothing else: ' . $words );
}
$GLOBALS['zdz_test_user_meta'][ SAM ]['zdz_user_initials'] = '';
$named = made( array( 'created_by' => SAM, 'salesperson' => '', 'notes' => '' ) );
as_user( SAM );
est_site_post( 'zest_mark_accepted', array( 'id' => (string) $named ) );
ok( 0 === strpos( row( $named )['notes'], 'Accepted for the customer, recorded by Sam Example - ' ) && '' === ZEST_Accept_Record::without_line( row( $named )['notes'] ), 'somebody without a code is named, and the line is still known', row( $named )['notes'] );
$GLOBALS['zdz_test_user_meta'][ SAM ]['zdz_user_initials'] = 'SS';
$db->query( "DELETE FROM wp_zest_estimates WHERE id = {$named}" );
$heard = array_slice( $heard, 0, 1 );
ZEST_Salesperson::flush();
as_user( ALEX );
$void = made( array( 'status' => 'void' ) );
ok( 'void' === est_site_post( 'zest_mark_accepted', array( 'id' => (string) $void ) )->data['code'] && false === ZEST_Accept_Watch::stamp( row( $void ), 'sync' ), 'one that is off the lists is not accepted, by nobody' );

echo "== by signing the agreement\n";
$heard = array();
$paper = made();
do_action( 'zagr_signed', $paper, array( 'via' => 'paper', 'by' => ALEX ) );
$is = row( $paper );
same( array( 'accepted', 'paper', (string) ALEX, array( array( $paper, 'manual', 'staff', 'paper' ) ), 'Leave it by the door.' ), array( $is['status'], $is['accepted_source'], (string) $is['accepted_by'], $heard, $is['notes'] ), 'on paper: accepted, and by whom it was recorded' );
do_action( 'zagr_signature_undone', $paper );
$is = row( $paper );
same( array( 'created', '', null ), array( $is['status'], $is['accepted_source'], $is['accepted_at'] ), 'taken back by an administrator: open again' );
$online = made( array( 'sent_at' => '2026-01-06 10:00:00', 'status' => 'sent' ) );
do_action( 'zagr_signed', $online, array( 'via' => 'online', 'by' => 0 ) );
same( array( 'agreement', '0', array( $online, 'agreement', 'customer', 'agreement' ) ), array( row( $online )['accepted_source'], (string) row( $online )['accepted_by'], end( $heard ) ), 'on their own page: the customer did it' );
do_action( 'zagr_signature_undone', $online );
do_action( 'zagr_signature_undone', $id );
same( array( 'accepted', 'accepted' ), array( row( $online )['status'], row( $id )['status'] ), 'an acceptance of another kind is not taken back with a paper' );

echo "== found by what was said\n";
as_user( ALEX );
$one = est_site_post( 'zest_find_mine', array( 'number' => '#0' . row( $id )['billing_doc_num'] ) )->data['rows'];
same( array( $id, 'Morgan Example', 'Accepted' ), array( $one[0]['id'] ?? 0, $one[0]['customer'] ?? '', $one[0]['word'] ?? '' ), 'by its number, with or without zeros' );
$all = est_site_post( 'zest_find_mine', array( 'customer' => 'exam morgan' ) )->data['rows'];
ok( count( $all ) >= 3 && $paper === $all[0]['id'], 'by the customer\'s name, the undecided ones first', $all );
as_user( SAM );
same( array(), est_site_post( 'zest_find_mine', array( 'customer' => 'Morgan' ) )->data['rows'], 'never somebody else\'s' );
same( array(), est_site_post( 'zest_find_mine', array( 'customer' => '' ) )->data['rows'], 'nothing said, nothing found' );

echo "== where it stands\n";
as_user( ALEX );
$id = made();
$d  = load( $id )->data;
same( array( 'no', '', '', 'Not sent', 'morgan@example.com', false, false ), array( $d['state']['approved'], $d['state']['sent_on'], $d['state']['accepted'], $d['state']['word'], $d['state']['email'], $d['state']['needs_email'], $d['state']['needs_price'] ), 'a new one' );
same( array( 'approve' => true, 'send' => true, 'invoice' => false, 'accept' => true, 'person' => true, 'refresh' => true, 'off' => false, 'back' => false ), $d['state']['may'], '  and what may be done with it' );
Sheet_Billing::$docs[ row( $id )['billing_doc_id'] ]['lines'][0]['qty'] = '3';
$r = est_site_post( 'zest_approve', array( 'id' => (string) $id, 'fp' => $d['state']['fp'] ) );
ok( false === $r->ok && 'moved' === $r->data['code'] && '' === (string) row( $id )['approved_fp'], 'changed since it was looked at: not approved unseen', $r->data );
$fp = load( $id )->data['state']['fp'];
$r  = est_site_post( 'zest_approve', array( 'id' => (string) $id, 'fp' => $fp ) );
$s  = load( $id )->data['state'];
ok( $r->ok && 'yes' === $s['approved'] && 'AA' === $s['approved_by'] && '' !== $s['approved_on'] && 'Approved, not sent' === $s['word'], 'approved: by whom and when', array( $r->data, $s ) );
same( array( true, true, false ), array( $r->data['same'], $fp === $s['fp'], est_site_post( 'zest_approve', array( 'id' => (string) $id ) )->data['same'] ), '  and whether the copy on the screen is that very one' );
$r = est_site_post( 'zest_send', array( 'id' => (string) $id ) );
$s = load( $id )->data['state'];
ok( $r->ok && 'Sent to morgan@example.com.' === $r->data['message'] && 'Sent' === $s['word'] && '' !== $s['sent_on'], 'sent: to whom, and when', array( $r->data, $s ) );
ok( 'just_sent' === est_site_post( 'zest_send', array( 'id' => (string) $id ) )->data['code'], 'two presses never write twice' );
delete_transient( 'zest_sent_now_' . $id );
Sheet_Billing::$docs[ row( $id )['billing_doc_id'] ]['lines'][0]['qty'] = '4';
$s = load( $id )->data['state'];
same( array( 'changed', false ), array( $s['approved'], est_site_post( 'zest_send', array( 'id' => (string) $id ) )->ok ), 'changed after it was approved: said, and not sent' );
est_site_post( 'zest_approve', array( 'id' => (string) $id ) );
$r = est_site_post( 'zest_send', array( 'id' => (string) $id ) );
same( 'Sent again to morgan@example.com.', $r->data['message'], 'sent once more' );
$won = made( array( 'status' => 'accepted', 'accepted_at' => '2026-01-07 09:00:00', 'accepted_source' => 'watch', 'sent_at' => '2026-01-06 10:00:00' ) );
est_site_post( 'zest_approve', array( 'id' => (string) $won ) );
est_site_post( 'zest_send', array( 'id' => (string) $won ) );
same( 'accepted', row( $won )['status'], 'an accepted one sent once more stays accepted' );
delete_transient( 'zest_sent_now_' . $id );
Sheet_Billing::$down = true;
$s = load( $id )->data;
same( array( 'local', 'unread', '' ), array( $s['from'], $s['state']['approved'], $s['state']['fp'] ), 'the billing system away: nobody says whether the approval stands' );
same( array( false, 'unread' ), array( est_site_post( 'zest_send', array( 'id' => (string) $id ) )->ok, est_site_post( 'zest_send', array( 'id' => (string) $id ) )->data['code'] ), '  and nothing is sent' );
Sheet_Billing::$down = false;
$free = made( array( 'items_json' => '[{"description":"Widget","unit_price":0,"quantity":1}]' ) );
Sheet_Billing::$docs[ row( $free )['billing_doc_id'] ]['lines'][0]['unit_cost']['amount'] = '0';
est_site_post( 'zest_approve', array( 'id' => (string) $free ) );
same( 'no_price', est_site_post( 'zest_send', array( 'id' => (string) $free ) )->data['code'], 'one without a price is not sent by a salesperson' );
update_option( 'zest_zero_by', 'sellers' );
ok( 'no_price' !== ( est_site_post( 'zest_send', array( 'id' => (string) $free ) )->data['code'] ?? '' ), '  unless the business lets sellers save one without prices: whoever may save it may send it' );
delete_option( 'zest_zero_by' );

echo "== an email address, and a correction\n";
Sheet_Billing::$puts = array();
$id = made( array( 'customer_email' => '' ) );
Sheet_Billing::$clients['77']['email'] = '';
ok( true === load( $id )->data['state']['needs_email'], 'it says that one is missing' );
ok( 'email' === est_site_post( 'zest_sheet_email', array( 'id' => (string) $id, 'email' => 'morgan at example' ) )->data['code'], 'what is no address is refused' );
$r = est_site_post( 'zest_sheet_email', array( 'id' => (string) $id, 'email' => ' Morgan@Example.com. ' ) );
ok( $r->ok && 'morgan@example.com' === row( $id )['customer_email'] && array( array( 'client', '77', array( 'email' => 'morgan@example.com' ) ) ) === Sheet_Billing::$puts, 'on the estimate, and on the customer in the billing system: that and nothing else', array( $r->data, Sheet_Billing::$puts ) );
ok( ! load( $id )->data['state']['needs_email'], 'and it can be sent' );
Sheet_Billing::$puts = array();
$seen = load( $id )->data['customer'];
$form = $seen['boxes'];
$r = est_site_post( 'zest_sheet_customer', array( 'id' => (string) $id, 'seen' => $seen['print'], 'phone' => '555-0143' ) + $form );
ok( $r->ok && '555-0143' === row( $id )['customer_phone'] && array( array( 'client', '77', array( 'mob_phone' => '555-0143' ) ) ) === Sheet_Billing::$puts, 'a phone number put right: only that is written', array( $r->data, Sheet_Billing::$puts ) );
$r = est_site_post( 'zest_sheet_customer', array( 'id' => (string) $id, 'seen' => $seen['print'], 'phone' => '555-0144' ) + $form );
ok( false === $r->ok && 'moved' === $r->data['code'] && '555-0143' === row( $id )['customer_phone'], 'somebody changed the customer meanwhile: nothing is written over', $r->data );
$seen = load( $id )->data['customer'];
Sheet_Billing::$clients['77']['p_street'] = '99 Other Street';
Sheet_Billing::$puts = array();
$new = array( 'id' => (string) $id, 'seen' => $seen['print'], 'street' => '14 Example Street', 'name' => 'Morgan Van Example' ) + $seen['boxes'];
$r = est_site_post( 'zest_sheet_customer', $new );
ok( false === $r->ok && true === $r->data['ask'] && false !== strpos( $r->data['message'], '99 Other Street' ) && ! Sheet_Billing::$puts && '12 Example Street' === row( $id )['customer_street'], 'the billing system says something else: asked first', $r->data );
$r = est_site_post( 'zest_sheet_customer', $new + array( 'sure' => '1' ) );
ok( $r->ok && array( 'fname' => 'Morgan', 'lname' => 'Van Example', 'p_street' => '14 Example Street' ) == Sheet_Billing::$puts[0][2] && 'Morgan Van Example' === row( $id )['customer_name'], 'and then written', Sheet_Billing::$puts );
Sheet_Billing::$refuses = true;
$seen = load( $id )->data['customer'];
$r = est_site_post( 'zest_sheet_customer', array( 'id' => (string) $id, 'seen' => $seen['print'], 'zip' => '00002' ) + $seen['boxes'] );
ok( $r->ok && 'not_saved' === $r->data['there'] && '00002' === row( $id )['customer_zip'], 'the billing system does not take it: the estimate has it, and the answer says so', $r->data );
Sheet_Billing::$refuses = false;
ok( 'name' === est_site_post( 'zest_sheet_customer', array( 'id' => (string) $id, 'seen' => load( $id )->data['customer']['print'], 'name' => ' ', 'org' => '' ) )->data['code'], 'a customer keeps a name' );
est_site_post( 'zest_sheet_email', array( 'id' => (string) $id, 'email' => 'morgan2@example.com', 'name' => 'Somebody Else', 'sure' => '1' ) );
ok( 'morgan2@example.com' === row( $id )['customer_email'] && 'Somebody Else' !== row( $id )['customer_name'], 'and the box for a missing email address does not rename anybody', row( $id )['customer_name'] );
$bare = array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'customer_street' => '', 'customer_city' => '', 'customer_state' => '', 'customer_zip' => '', 'billing_doc_id' => '', 'billing_cust_id' => '' );
$id   = made( $bare );
$r    = est_site_post( 'zest_sheet_email', array( 'id' => (string) $id, 'email' => 'riley@example.com' ) );
ok( $r->ok && 'riley@example.com' === row( $id )['customer_email'] && '' === row( $id )['customer_name'], 'an estimate that was saved without a name takes an email address without one', $r->data );
$id = made( $bare );
$r  = est_site_post( 'zest_sheet_email', array( 'id' => (string) $id, 'email' => 'riley@example.com', 'name' => ' Riley  Example ' ) );
ok( $r->ok && array( 'riley@example.com', 'Riley Example' ) === array( row( $id )['customer_email'], row( $id )['customer_name'] ), 'or with one', $r->data );
ok( 'name' === est_site_post( 'zest_sheet_customer', array( 'id' => (string) $id, 'seen' => load( $id )->data['customer']['print'], 'name' => '', 'org' => '' ) )->data['code'], 'which it keeps from then on' );

echo "== the reference and the notes\n";
$id = made();
$d  = load( $id )->data;
same( array( 'reference' => '', 'notes' => 'Leave it by the door.', 'may' => true, 'max_reference' => 100 ), $d['words'], 'as a person reads them' );
$save = static function ( int $id, array $d, array $words, array $changes = array(), string $batch = '' ) {
	return est_site_post( 'zest_line_edits_save', array( 'id' => (string) $id, 'token' => $d['token'], 'base' => $d['base'], 'changes' => addslashes( json_encode( $changes ) ), 'words' => addslashes( json_encode( $words ) ), 'batch' => '' !== $batch ? $batch : str_repeat( 'ab', 12 ) . dechex( random_int( 1, 99999 ) ) ) );
};
$words = array( 'reference' => array( 'to' => ' Order  7 ', 'was' => '' ), 'notes' => array( 'to' => "Ring twice.\nThen wait.", 'was' => 'Leave it by the door.' ) );
$r = $save( $id, $d, $words );
ok( $r->ok && 'Order 7' === doc_of( $id )['po_number'] && 0 === strpos( doc_of( $id )['notes'], "Ring twice.\nThen wait." ) && 'Order 7' === row( $id )['reference'], 'saved there and here, with no line changed', array( $r->data, doc_of( $id ) ) );
same( array( 'Reference "Order 7" added', 'Notes changed' ), $r->data['summary'], 'said in words' );
$hist = load( $id )->data['changes']['history'];
ok( 2 === count( $hist ) && in_array( 'Reference "Order 7" added', array_column( $hist, 'what' ), true ), 'and in the history', $hist );
$r = $save( $id, load( $id )->data, array( 'notes' => array( 'to' => 'Mine.', 'was' => 'Leave it by the door.' ) ) );
ok( false === $r->ok && 'changed' === $r->data['code'], 'notes that are not those the person saw are not written over', $r->data );
$d = load( $id )->data;
$r = $save( $id, $d, array( 'reference' => array( 'to' => 'Order 8', 'was' => 'Order 7' ) ), array( array( 'type' => 'qty', 'line' => 0, 'to' => '3' ) ) );
same( array( true, 'Order 8', '3' ), array( $r->ok, doc_of( $id )['po_number'], doc_of( $id )['lines'][0]['qty'] ), 'with a line in the same save' );
$home = made( array( 'billing_doc_id' => '', 'billing_doc_num' => 'EST-0050' ) );
$d    = load( $home )->data;
$r    = $save( $home, $d, array( 'reference' => array( 'to' => 'Order 9', 'was' => '' ), 'notes' => array( 'to' => 'By the gate.', 'was' => 'Leave it by the door.' ) ) );
ok( $r->ok && 'Order 9' === row( $home )['reference'] && 0 === strpos( row( $home )['notes'], 'By the gate.' ), 'the same for one this site keeps itself', array( $r->data, row( $home )['notes'] ) );
$r = $save( $home, load( $home )->data, array( 'reference' => array( 'to' => str_repeat( 'x', 101 ), 'was' => 'Order 9' ) ) );
ok( false === $r->ok && 'Order 9' === row( $home )['reference'], 'one that is too long is refused, never cut', $r->data );

echo "== asking the billing system now\n";
$id = made( array( 'status' => 'sent', 'sent_at' => '2026-01-06 10:00:00' ), array( 'status' => 3, 'audit_logs' => array( array( 'event' => 'sent_by_email', 'created_at' => '2026-01-06 10:00:00' ), array( 'nothing' => 'readable' ), 'x' ), 'comments' => array( array( 'comment' => '<b>Can you do Friday?</b>', 'commenter' => 'Morgan', 'date' => '2026-01-07' ), array( 'author' => 'x' ) ) ) );
$r  = est_site_post( 'zest_sheet_refresh', array( 'id' => (string) $id ) );
same( array( array( array( 'what' => 'Sent by email', 'on' => '1/6/2026' ) ), array( array( 'who' => 'Morgan', 'text' => 'Can you do Friday?', 'on' => '1/7/2026' ) ) ), array( $r->data['events'] ?? $r->data, $r->data['messages'] ?? null ), 'what happened to it there, and what was written; what says nothing is left out' );
Sheet_Billing::$docs[ row( $id )['billing_doc_id'] ]['status'] = 5;
$r = est_site_post( 'zest_sheet_refresh', array( 'id' => (string) $id ) );
ok( $r->ok && 'accepted' === row( $id )['status'] && 'Accepted' === $r->data['state']['word'], 'an acceptance it shows is recorded', $r->data );
Sheet_Billing::$down = true;
ok( false === est_site_post( 'zest_sheet_refresh', array( 'id' => (string) $id ) )->ok, 'no answer: said, and nothing is guessed' );
Sheet_Billing::$down = false;

echo "== what it was made from\n";
$id = made( array( 'input_text' => 'Two blue widgets, and a gizmo', 'rejected_json' => '[{"text":"a gizmo","reason":"not in the catalog"},{"x":1}]', 'image_url' => 'https://example.com/note.jpg' ) );
same( array( 'words' => 'Two blue widgets, and a gizmo', 'photos' => array( array( 'thumb' => 'https://example.com/note.jpg', 'full' => 'https://example.com/note.jpg' ) ), 'left_out' => array( array( 'what' => 'a gizmo', 'why' => 'not in the catalog' ) ) ), est_site_post( 'zest_sheet_original', array( 'id' => (string) $id ) )->data, 'the words, the photo, and what was left out' );

echo "== off the lists, and back\n";
$id = made( array( 'status' => 'sent', 'sent_at' => '2026-01-06 10:00:00' ) );
same( false, est_site_post( 'zest_sheet_off', array( 'id' => (string) $id ) )->ok, 'not by a salesperson' );
$ids = static function ( string $a ): array { return array_column( est_site_post( $a )->data['rows'] ?? array(), 'id' ); };
as_user( CASEY );
Sheet_Billing::$puts = array();
$r = est_site_post( 'zest_sheet_off', array( 'id' => (string) $id ) );
ok( $r->ok && ! in_array( $id, $ids( 'zest_list_open' ), true ) && in_array( $id, $ids( 'zest_history' ), true ) && ! Sheet_Billing::$puts, 'off Open; an administrator still finds it in History; the billing system is not touched', $r->data );
ok( ( '' !== (string) row( $id )['billing_doc_id'] ) === ( false !== strpos( (string) $r->data['message'], 'in the billing system or in the CRM' ) ), '  the billing system and the CRM are named only where one of them has something of it', $r->data );
as_user( ALEX );
ok( ! in_array( $id, $ids( 'zest_history' ), true ), '  its salesperson does not see it any more' );
same( array( 'void', 'void' ), array( est_site_post( 'zest_send', array( 'id' => (string) $id ) )->data['code'], est_site_post( 'zest_approve', array( 'id' => (string) $id ) )->data['code'] ), '  and it is neither approved nor sent' );
as_user( CASEY );
$r = est_site_post( 'zest_sheet_off', array( 'id' => (string) $id, 'back' => '1' ) );
same( array( true, 'sent' ), array( $r->ok, row( $id )['status'] ), 'back as what it was' );
$r = est_site_post( 'zest_sync_counts' );
ok( $r->ok && $r->data['estimates'] >= $r->data['billing'] && 0 === $r->data['crm'], 'three totals', $r->data );
as_user( ALEX );
same( array( 403, 403 ), array( est_site_post( 'zest_sync_counts' )->status, est_site_post( 'zest_sync_now' )->status ), '  for the owner and administrators only' );
as_user( CASEY );
Sheet_Billing::$docs[ row( $id )['billing_doc_id'] ]['status'] = 5;
$r = est_site_post( 'zest_sync_now' );
same( array( true, 'accepted' ), array( $r->ok, row( $id )['status'] ), 'the round, now' );
same( false, est_site_post( 'zest_sync_now' )->ok, '  not twice in a minute' );
delete_transient( 'zest_sync_now' );
Sheet_Billing::$down = true;
$r = est_site_post( 'zest_sync_now' );
ok( ! $r->ok && false !== strpos( (string) $r->data['message'], 'Nothing was compared' ), '  no answer is said, and not "compared"', $r->data );
Sheet_Billing::$down = false;
delete_transient( 'zest_sync_now' );

echo "== a change that got no answer, and somebody opens the estimate\n";
$quiet = made();
$bill  = (string) row( $quiet )['billing_doc_id'];
$then  = Sheet_Billing::$docs[ $bill ];
$sent  = $then['lines'];
$sent[0]['qty'] = '7';
ZEST_Lost_Answer::note( 'estimate', $bill, 'a wish', array( 'lines' => $sent ), $then );
est_site_post( 'zest_line_edits_load', array( 'id' => (string) $quiet ) );
ok( array() !== get_option( ZEST_Lost_Answer::OPT, array() ), 'it is not there yet: still looked for' );
Sheet_Billing::$docs[ $bill ]['lines'] = $sent;   // and now it is
$r = est_site_post( 'zest_line_edits_load', array( 'id' => (string) $quiet ) );
same( array( true, 7.0, 7.0, array() ), array( $r->ok, (float) $r->data['lines'][0]['qty'], (float) json_decode( row( $quiet )['items_json'], true )[0]['quantity'], get_option( ZEST_Lost_Answer::OPT, array() ) ), 'the person sees it, this app\'s copy has it, and nothing is left to look for' );

echo "== what a round says of itself\n";
$db->query( 'DELETE FROM wp_zest_estimates' );
$asked = array();
/** One round, each request answered by $says( which one it is ): null as the billing system does, 'none' nothing, else as given. */
$round = static function ( ?callable $says = null ) use ( &$asked ): array {
	$asked                       = array();
	ZEST_Billing_Doc::$transport = static function ( $method, $path, $body = array() ) use ( $says, &$asked ) {
		if ( 1 === preg_match( '#/estimates/estimates/(\d+)#', (string) $path, $m ) ) {
			$asked[] = $m[1];
			$one     = $says ? $says( count( $asked ), $m[1] ) : null;
			if ( null !== $one ) { return 'none' === $one ? null : $one; }
		}
		return Sheet_Billing::call( $method, $path, $body );
	};
	delete_transient( 'zest_sync_now' );
	$r                           = est_site_post( 'zest_sync_now' );
	ZEST_Billing_Doc::$transport = array( 'Sheet_Billing', 'call' );
	return array( $r->ok, (string) ( $r->data['message'] ?? '' ), count( $asked ) );
};
$r = $round();
ok( $r[0] && false !== strpos( $r[1], 'nothing to compare' ), 'no estimate is there', $r );
$five = array();
for ( $i = 0; $i < 5; $i++ ) { $five[] = made(); }
$nums = array_map( static function ( $id ) { return (string) row( $id )['billing_doc_id']; }, $five );
$r    = $round();
ok( $r[0] && 5 === $r[2] && 0 === strpos( $r[1], 'All 5 estimates' ), 'all of them', $r );
$r = $round( static function () { return '(HTTP 403)'; } );
ok( ! $r[0] && 3 === $r[2] && false !== strpos( $r[1], 'does not let this connection read estimates' ) && false !== strpos( $r[1], 'Nothing was compared' ), 'no permission: said, and it does not go on asking', $r );
foreach ( array( '(HTTP 404)', '(HTTP 400)' ) as $no ) {
	$r = $round( static function () use ( $no ) { return $no; } );
	ok( ! $r[0] && 5 === $r[2] && false !== strpos( $r[1], 'gave none of the estimates' ), 'an answer without a document is not one that was read: ' . $no, $r );
}
$r = $round( static function () { return array( 'message' => 'Back soon' ); } );
ok( ! $r[0] && false !== strpos( $r[1], 'does not answer' ), 'nor is a page that says it is closed', $r );
$r = $round( static function ( int $n ) { return 1 === $n ? null : 'none'; } );
ok( $r[0] && 4 === $r[2] && 0 === strpos( $r[1], '1 of the 5 estimates' ) && false !== strpos( $r[1], 'stopped answering' ), 'one, then nothing: how many of how many, and what ended it', $r );
$r = $round( static function ( int $n ) { return 1 === $n ? null : '(HTTP 401)'; } );
ok( $r[0] && 2 === $r[2] && 0 === strpos( $r[1], '1 of the 5 estimates' ) && false !== strpos( $r[1], 'refused the sign-in' ), 'one, then the sign-in is refused', $r );
$r = $round( static function ( int $n ) { return 0 === $n % 2 ? '(HTTP 404)' : null; } );
ok( $r[0] && 5 === $r[2] && 0 === strpos( $r[1], '3 of the 5 estimates' ) && false !== strpos( $r[1], 'no document for 2' ), 'two that are not there', $r );

echo "== whose turn it is in a round\n";
delete_option( 'zest_sync_reads' );
$round( static function ( int $n ) { return 1 === $n ? null : '(HTTP 401)'; } );   // two were asked about
$began = $asked;
same( array( $nums[4], $nums[3] ), $began, 'the newest first' );
$reads = get_option( 'zest_sync_reads' );
update_option( 'zest_sync_reads', array_map( static function ( $t ) { return $t - 60; }, $reads ) );
$round();
same( array( $nums[2], $nums[1], $nums[0], $nums[4], $nums[3] ), $asked, 'the next time those that did not have their turn, then the others' );
update_option( 'zest_sync_reads', array( $nums[0] => time() - 900, $nums[1] => time() - 60, $nums[2] => time() - 600, $nums[3] => time() - 60, $nums[4] => time() - 300, '999999' => time() - 5 ) );
$round();
same( array( $nums[0], $nums[2], $nums[4], $nums[3], $nums[1] ), $asked, 'by how long ago it was' );
same( array(), array_diff( array_keys( get_option( 'zest_sync_reads' ) ), $nums ), 'and one that is out of the round is forgotten' );
for ( $i = 0; $i < 3; $i++ ) { made( array( 'status' => 'converted' ) ); }
made( array( 'status' => 'accepted' ) );
$twice = made();
$db->query( "UPDATE wp_zest_estimates SET billing_doc_id = '{$nums[0]}' WHERE id = {$twice}" );
$r = $round();
ok( 5 === $r[2] && 0 === strpos( $r[1], 'All 5 estimates' ), 'an invoiced one is not asked about, and one with two rows is asked about once', $r );
Sheet_Billing::$docs[ $nums[0] ]['status'] = 5;
$round();
same( array( 'accepted', 'accepted' ), array( row( $five[0] )['status'], row( $twice )['status'] ), 'and what it says is kept on both' );

echo "== the open list\n";
$db->query( 'DELETE FROM wp_zest_estimates' );
$new  = made();
$sent = made( array( 'status' => 'sent', 'sent_at' => '2026-01-06 10:00:00', 'customer_email' => '' ) );
$stub = made( array( 'items_json' => '[]', 'salesperson' => 'SS', 'created_by' => DEVIN ) );
$over = made( array( 'status' => 'accepted', 'accepted_at' => '2026-01-07 09:00:00' ) );
$rows = array_column( est_site_post( 'zest_list_open' )->data['rows'], null, 'id' );
same( array( $stub, $sent, $new ), array_keys( $rows ), 'a sent one stays until it is answered; an accepted one leaves' );
same( array( 200.0, 'Not sent', false, false, array( 'Alex Example' ) ), array( $rows[ $new ]['total'], $rows[ $new ]['word'], $rows[ $new ]['needs_email'], $rows[ $new ]['needs_price'], $rows[ $new ]['who'] ), 'what it comes to, how it stands, whose it is' );
same( array( 'Sent', true, true ), array( $rows[ $sent ]['word'], $rows[ $sent ]['needs_email'], $rows[ $stub ]['needs_price'] ), 'what is still missing' );
same( array( 'Alex Example', 'Sam Example' ), est_site_post( 'zest_list_open' )->data['people'], 'the people it can be narrowed to' );
as_user( DEVIN );
same( array( $stub ), $ids( 'zest_list_open' ), 'the office sees its own' );
update_option( 'zest_office_sees_open', 'on' );
$r = est_site_post( 'zest_list_open' )->data;
same( array( array( $stub, $sent, $new ), array( 'Alex Example', 'Sam Example' ) ), array( array_column( $r['rows'], 'id' ), $r['people'] ), 'switched on: everybody\'s' );
ok( 'not_yours' === load( $new )->data['code'] && ! in_array( $new, $ids( 'zest_history' ), true ), '  opening one still goes by whose it is, and History stays its own' );
as_user( SAM );
same( array( $stub ), $ids( 'zest_list_open' ), '  a salesperson\'s list does not change' );
delete_option( 'zest_office_sees_open' );

echo "== asking for somebody else's\n";
$num = row( $new )['billing_doc_num'];
$r   = est_site_post( 'zest_request_access', array( 'number' => $num, 'note' => 'I am there tomorrow' ) );
ok( null !== $r->data && 404 !== $r->status, 'by its number', $r->data );
$r = est_site_post( 'zest_request_access', array( 'number' => '999999' ) );
ok( 404 === $r->status && false !== strpos( $r->data['message'], 'no estimate with that number' ), 'one this app does not have: said', $r->data );

echo "== what each may see and change\n";
as_user( ALEX );
$rights = static function ( int $uid ): array { return array_keys( array_filter( ZEST_Access::field_permissions( $uid ) ) ); };
same( ZEST_Rights::RIGHTS, $rights( ALEX ), 'nothing set: every right, as before' );
update_option( 'zest_field_rights', array( 'zdz_sales' => array( 'edit_pricing' => false ), 'zdz_owner' => array( 'view_pricing' => false ) ) );
same( array( array( 'view_pricing', 'edit_quantity', 'edit_wording' ), ZEST_Rights::RIGHTS ), array( $rights( ALEX ), $rights( CASEY ) ), 'by role; never the owner' );
update_user_meta( ALEX, 'zest_field_rights', array( 'edit_pricing' => 'yes', 'edit_wording' => 'no', 'other' => 'yes' ) );
same( array( array( 'view_pricing', 'edit_pricing', 'edit_quantity' ), array( 'view_pricing', 'edit_quantity', 'edit_wording' ) ), array( $rights( ALEX ), $rights( SAM ) ), 'and by person' );
ok( false === load( $new )->data['rights']['text'] && false === load( $new )->data['words']['may'], '  the sheet follows', load( $new )->data['rights'] );
delete_user_meta( ALEX, 'zest_field_rights' );
delete_option( 'zest_field_rights' );
update_option( 'zest_blind_pricing', '1' );
$d = load( $new )->data;
same( array( null, null, false, true ), array( $d['lines'][0]['rate'], $d['head']['total'], $d['rights']['price'], $d['rights']['text'] ), 'Safe Mode: no price on the sheet' );
ok( ! array_key_exists( 'total', est_site_post( 'zest_list_open' )->data['rows'][0] ), '  nor on the list' );
as_user( CASEY );
same( array( 100.0, true ), array( load( $new )->data['lines'][0]['rate'], load( $new )->data['rights']['price'] ), '  the owner still sees and changes them' );
as_user( ALEX );
$res = array( 'ok' => true, 'estimate' => array( 'line_items' => array( array( 'description' => 'Widget', 'sub_description' => 'Blue', 'quantity' => 2, 'unit_price' => 100, 'pb' => array( 'x' => 1 ) ), array( 'description' => 'Gadget', 'quantity' => 1, 'unit_price' => 30 ) ) ) );
$out = apply_filters( 'zest_parse_result', $res );
ok( null === $out['estimate']['line_items'][0]['unit_price'] && ! isset( $out['estimate']['line_items'][0]['pb'] ) && 32 === strlen( $out['estimate']['price_hold'] ) && $out === apply_filters( 'zest_parse_result', $out ), 'an estimate is read without prices on the screen', $out );
$told = apply_filters( 'zest_parse_result', array( 'tax' => array( 'rows' => array(), 'total' => 230 ), 'rejected' => array( array( 'description' => 'Gizmo', 'unit_price' => 12 ) ), 'warnings' => array( 'Priced $100.00 from the price book (the line had $90.00).', 'Check the 2 widgets.' ) ) + $res );
same( array( false, array( array( 'description' => 'Gizmo' ) ), array( 'Check the 2 widgets.' ) ), array( isset( $told['tax'] ), $told['rejected'], $told['warnings'] ), '  nor the total, what a left-out line costs, or a sentence with an amount' );
$back = $out['estimate'];
$back['line_items'][1]['description'] = 'Another gadget';
$back['line_items'][0]['unit_price']  = 1;
$got = ZEST_Rights::with_prices( $back, ALEX );
same( array( 100, 0 ), array_column( $got['line_items'], 'unit_price' ), '  its prices come back when it is made, by the line; one that was reworded has none' );
same( null, ZEST_Rights::with_prices( $back, SAM ), '  and nobody else can use them' );
delete_option( 'zest_blind_pricing' );
same( array( 100, 30 ), array_column( apply_filters( 'zest_parse_result', $res )['estimate']['line_items'], 'unit_price' ), 'without Safe Mode the answer is untouched' );
update_user_meta( ALEX, 'zest_can_create_estimate', '0' );
$r = ZEST_Dashboard::create_core( array( 'customer_name' => 'Morgan Example', 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => 5, 'quantity' => 1 ) ) ), ALEX );
ok( false === $r['ok'] && false !== strpos( $r['error'], 'does not make estimates' ), 'somebody who may not make estimates makes none', $r );
delete_user_meta( ALEX, 'zest_can_create_estimate' );
$_POST = array( 'zest_rights_shown' => '1', 'zest_field_rights' => array( 'view_pricing' => 'no', 'edit_pricing' => 'maybe' ) );
ZEST_Rights::save_person( SAM, $_POST );
same( array( array( 'view_pricing' => 'no' ), '0', false ), array( get_user_meta( SAM, 'zest_field_rights', true ), get_user_meta( SAM, 'zest_can_create_estimate', true ), ZEST_Rights::may_make( SAM ) ), 'the row on a user\'s page' );
ZEST_Rights::save_person( SAM, array( 'zest_rights_shown' => '1', 'zest_can_create_estimate' => '1', 'zest_field_rights' => array( 'view_pricing' => '' ) ) );
same( array( array(), true ), array( ZEST_Rights::own( SAM ), ZEST_Rights::may_make( SAM ) ), '  and as their role again' );
same( array( 'zdz_sales' => array( 'view_pricing' => true, 'edit_pricing' => false, 'edit_quantity' => true, 'edit_wording' => true ) ), ZEST_Rights::from_form( array( 'shown' => array( 'zdz_sales', 'zdz_mfg', 'zdz_owner' ), 'zdz_sales' => array( 'view_pricing' => '1', 'edit_quantity' => '1', 'edit_wording' => '1' ), 'zdz_mfg' => array_fill_keys( ZEST_Rights::RIGHTS, '1' ) ) ), 'the table as its form sends it' );
$plan = ZEST_Pack::preview( array( 'rules' => array( 'estimates' => array( 'field_rights' => array( 'zdz_mfg' => array( 'view_pricing' => false ) ), 'blind_pricing' => true, 'shared_device_lookup' => true, 'office_sees_open' => 'yes' ) ), 'document-conventions' => array( 'estimate' => array( 'accepted_by_line' => 'Said yes to {initials}' ) ) ) );
same( array( array( 'zest_field_rights', '{"zdz_mfg":{"view_pricing":false}}' ), array( 'zest_blind_pricing', '"1"' ), array( 'zest_shared_device_lookup', '"1"' ) ), array_values( array_map( static function ( $r ) { return array( $r['path'], $r['to'] ); }, array_filter( $plan, static function ( $r ) { return empty( $r['kind'] ); } ) ) ), 'from an Identity Pack' );
same( array( 'estimates.office_sees_open', 'estimate.accepted_by_line' ), array_column( array_filter( $plan, static function ( $r ) { return 'refused' === ( $r['kind'] ?? '' ); } ), 'path' ), '  a value it cannot use is refused' );

echo "== the papers that ask too much up front\n";
$db->query( 'DELETE FROM wp_zest_estimates' );
Sheet_Billing::$docs = array();
as_user( CASEY );
update_option( 'zest_deposit_house_limit', array( 'percent' => 10, 'fixed_cents' => 0 ) );
$ask  = 'Terms: 50% deposit required.';
$day  = gmdate( 'Y-m-d', time() - 86400 * 5 );
$mine = made( array( 'notes' => $ask ) );
$line = array( array( 'name' => 'Widget', 'description' => 'Blue', 'qty' => '1', 'unit_cost' => array( 'amount' => '1000.00', 'code' => 'USD' ), 'type' => 0 ) );
$base = array( 'vis_state' => 0, 'status' => 2, 'create_date' => $day, 'customerid' => 77, 'notes' => $ask, 'terms' => '', 'amount' => array( 'amount' => '1000.00', 'code' => 'USD' ), 'fname' => 'Blake', 'lname' => 'Example', 'province' => 'NY', 'lines' => $line );
Sheet_Billing::$docs += array(
	'8001' => array( 'id' => 8001, 'estimate_number' => '81' ) + $base, '8002' => array( 'id' => 8002, 'estimate_number' => '82', 'status' => 5 ) + $base, '8005' => array( 'id' => 8005, 'estimate_number' => '85', 'status' => 6 ) + $base, '8003' => array( 'id' => 8003, 'estimate_number' => '83', 'create_date' => '2020-01-05' ) + $base,
	'8004' => array( 'id' => 8004, 'estimate_number' => '84', 'notes' => 'Ring twice.' ) + $base, '9001' => array( 'id' => 9001, 'invoice_number' => '91', 'outstanding' => array( 'amount' => '1000.00' ) ) + $base, '9002' => array( 'id' => 9002, 'invoice_number' => '92', 'outstanding' => array( 'amount' => '0.00' ) ) + $base,
);
$scan = static function ( string $kind ) { $r = est_site_post( 'zest_dep_scan', array( 'kind' => $kind, 'page' => '0' ) ); return array( array_map( static function ( $x ) { return array( $x['kind'], $x['number'], $x['sure'], $x['stage'] ); }, $r->data['rows'] ?? array() ), $r->data['next'] ?? null ); };
same( array( array( array( 'own', row( $mine )['billing_doc_num'], 1, 'draft' ) ), 'estimate' ), $scan( 'own' ), 'this app\'s own, then what the billing system has' );
same( array( array( array( 'estimate', '81', 1, 'sent' ), array( 'estimate', '82', 1, 'accepted' ) ), 'invoice' ), $scan( 'estimate' ), 'its estimates that this app does not have, and where each stands: no invoiced one, no old one, none twice' );
same( array( array( array( 'invoice', '91', 1, 'invoice' ) ), '' ), $scan( 'invoice' ), 'and its invoices with money owing' );
foreach ( array( 'sent' => array( array( 'sent_at' => $day . ' 10:00:00' ), 'sent' ), 'seen by the customer' => array( array( 'status' => 'updated', 'billing_status' => 3 ), 'sent' ), 'accepted' => array( array( 'status' => 'accepted', 'accepted_at' => $day . ' 10:00:00' ), 'accepted' ), 'accepted long ago' => array( array( 'status' => 'accepted', 'accepted_at' => '2020-01-05 10:00:00' ), '' ), 'invoiced' => array( array( 'status' => 'converted', 'accepted_at' => $day . ' 10:00:00' ), '' ) ) as $say => $c ) {
	$id = made( array( 'notes' => $ask ) );
	$db->update( 'wp_zest_estimates', $c[0], array( 'id' => $id ) );
	same( '' === $c[1] ? array() : array( $c[1] ), array_column( array_filter( est_site_post( 'zest_dep_scan', array( 'kind' => 'own', 'page' => '0' ) )->data['rows'], static function ( $x ) use ( $id ) { return $id === $x['id']; } ), 'stage' ), 'one of this app that is ' . $say );
}
Sheet_Billing::$down = true;
same( false, est_site_post( 'zest_dep_scan', array( 'kind' => 'invoice', 'page' => '0' ) )->ok, 'no answer is said, never an empty list' );
Sheet_Billing::$down = false;
as_user( ALEX );
same( 403, est_site_post( 'zest_dep_scan', array( 'kind' => 'estimate', 'page' => '0' ) )->status, 'for the admin tier only' );
delete_option( 'zest_deposit_house_limit' );

est_site_done( 'the sheet' );
