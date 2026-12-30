<?php
/**
 * New estimate on the server, with the whole Estimates app loaded and an Ai that answers what the test tells it: a reading is
 * kept until it is an estimate or is put away, one press makes one estimate, a stopped reading is noticed, several are read one
 * after the other, whose estimate it is, the customer who was picked, an estimate that waits for its prices, lines put on one
 * that is there, a line worked out again, and what was left out.
 *
 * Standalone (its own PHP process: working hooks, and requests that end). Run: php tests/unit/test-estimate-new.php
 */

require __DIR__ . '/support/estimate-site.php';

foreach ( array( 'get_user_meta', 'update_user_meta', 'add_user_meta' ) as $f ) {
	if ( ! function_exists( $f ) ) {
		if ( 'get_user_meta' === $f ) { function get_user_meta( $uid, $key = '', $single = false ) { $m = $GLOBALS['zdz_test_user_meta'][ (int) $uid ] ?? array(); return '' === $key ? array_map( static function ( $v ) { return array( $v ); }, $m ) : ( $m[ $key ] ?? '' ); } }
		if ( 'update_user_meta' === $f ) { function update_user_meta( $uid, $key, $v ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; } }
		if ( 'add_user_meta' === $f ) { function add_user_meta( $uid, $key, $v, $one = false ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; } }
	}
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

/** The Ai: answers in turn, and what it was asked. */
final class New_Ai implements ZEST_AI_Provider {
	public static $says  = array();
	public static $asked = array();
	public static $on    = true;
	public function is_configured(): bool { return self::$on; }
	public function complete( array $messages, array $opts = array() ): array {
		self::$asked[] = array( $messages, $opts );
		$a             = array_shift( self::$says );
		return null === $a ? array( 'ok' => false, 'text' => '', 'error' => 'The Ai did not answer.', 'raw' => array() ) : array( 'ok' => true, 'text' => is_array( $a ) ? (string) json_encode( $a ) : $a, 'error' => '', 'raw' => array() );
	}
	public function parse_json( string $response ): ?array { $j = json_decode( $response, true ); return is_array( $j ) ? $j : null; }
}
( static function () { self::$engine = new ZEST_Estimate_Engine( new New_Ai() ); } )->bindTo( null, 'ZEST_Background' )();

function read_as( string $name, array $lines, string $email = 'morgan@example.com' ): array {
	return array( 'customer' => array( 'name' => $name, 'email' => $email, 'street' => '12 Example Street', 'city' => 'Springfield' ), 'line_items' => $lines, 'notes' => '', 'reference' => '' );
}
function line( string $name, $qty = 1, $price = 100.0, array $more = array() ): array { return array( 'description' => $name, 'sub_description' => '', 'quantity' => $qty, 'unit_price' => $price ) + $more; }
function job( int $id ): array { global $wpdb; return (array) $wpdb->get_row( 'SELECT * FROM ' . ZEST_DB::jobs_table() . " WHERE id = {$id}", ARRAY_A ); }
function row( int $id ): array { global $wpdb; return (array) $wpdb->get_row( "SELECT * FROM wp_zest_estimates WHERE id = {$id}", ARRAY_A ); }
function rows(): int { global $wpdb; return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zest_estimates' ); }
function aged( int $job, int $seconds ): void { global $wpdb; $at = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - $seconds ); $wpdb->query( 'UPDATE ' . ZEST_DB::jobs_table() . " SET updated_at = '{$at}' WHERE id = {$job}" ); }
function key_of( int $n ): string { return str_pad( dechex( $n ), 32, '0', STR_PAD_LEFT ); }
function parse( array $answer, int $n, array $more = array() ) { New_Ai::$says = array( $answer ); return est_site_post( 'zest_parse', array( 'text' => 'two lamps for Morgan', 'key' => key_of( $n ) ) + $more ); }
function readings(): array { return est_site_post( 'zest_readings' )->data['readings']; }
function called(): array { return array_map( static function ( $c ) { return (int) $c['args']['body']['job']; }, array_values( array_filter( est_site_calls(), static function ( $c ) { return 'zest_run_loopback' === ( $c['args']['body']['action'] ?? '' ); } ) ) ); }

echo "== a reading is kept, and is its person's alone\n";
as_user( ALEX );
$r   = parse( read_as( 'Morgan Example', array( line( 'Lamp', 2 ) ) ), 1 );
$one = (int) $r->data['job'];
ok( $r->ok && $one > 0 && 'Lamp' === $r->data['estimate']['line_items'][0]['description'], 'typed words are read, and the reading has its number', $r->data );
same( 'two lamps for Morgan', $r->data['estimate']['input_text'], 'the words it was made from stay with it' );
$before = count( New_Ai::$asked );
$again  = est_site_post( 'zest_parse', array( 'text' => 'two lamps for Morgan', 'key' => key_of( 1 ) ) );
ok( $again->ok && $one === (int) $again->data['job'] && count( New_Ai::$asked ) === $before, 'the same press again finds it, and nothing is read twice' );
$list = readings();
ok( 1 === count( $list ) && array( 'done', 'Morgan Example', 1, 'two lamps for Morgan' ) === array( $list[0]['status'], $list[0]['name'], $list[0]['items'], $list[0]['words'] ), 'it stands among the readings that wait', $list );
as_user( SAM );
same( array(), readings(), 'somebody else does not see it' );
ok( false === est_site_post( 'zest_reading_keep', array( 'job' => (string) $one, 'estimate' => json_encode( read_as( 'Other', array() ) ) ) )->ok, 'or change it' );
est_site_post( 'zest_reading_away', array( 'job' => (string) $one ) );
same( 'done', job( $one )['status'], 'or put it away' );
ok( false === est_site_post( 'zest_job_status', array( 'job' => (string) $one ) )->ok, 'or read it' );
as_user( RILEY );
ok( 403 === est_site_post( 'zest_readings' )->status, 'never on the shared device' );
ok( 403 === est_site_post( 'zest_readings', array( 'nonce' => 'wrong' ) )->status, 'nor without the page it belongs to' );

echo "== what was changed on it is kept\n";
as_user( ALEX );
$est                         = $again->data['estimate'];
$est['line_items'][0]['quantity'] = 3;
$est['customer']['phone']    = '555-0142';
$est['surprise']             = 'x';
ok( est_site_post( 'zest_reading_keep', array( 'job' => (string) $one, 'estimate' => json_encode( $est + array( 'rejected' => array( array( 'text' => 'a shelf' ) ) ) ) ) )->ok, 'it is taken' );
$kept = est_site_post( 'zest_job_status', array( 'job' => (string) $one ) )->data['result'];
ok( 3 === $kept['estimate']['line_items'][0]['quantity'] && '555-0142' === $kept['estimate']['customer']['phone'] && 'a shelf' === $kept['rejected'][0]['text'], 'and there when it is opened again' );
ok( ! isset( $kept['estimate']['surprise'] ) && 'two lamps for Morgan' === $kept['estimate']['input_text'], 'only what the screen can change is written over' );

echo "== one reading, one estimate\n";
$had = rows();
$r   = est_site_post( 'zest_create', array( 'job' => (string) $one, 'estimate' => json_encode( $kept['estimate'] ) ) );
ok( $r->ok && $r->data['row_id'] > 0 && '' !== $r->data['number'], 'it becomes an estimate', $r->data );
$made = (int) $r->data['row_id'];
same( 'two lamps for Morgan', row( $made )['input_text'], 'which keeps the words it was made from' );
$r = est_site_post( 'zest_create', array( 'job' => (string) $one, 'estimate' => json_encode( $kept['estimate'] ) ) );
ok( $r->ok && $made === (int) $r->data['row_id'] && $had + 1 === rows(), 'the same press again leads to the same one', $r->data );
same( array(), readings(), 'and it waits no longer' );
$two = (int) parse( read_as( 'Morgan Example', array( line( 'Lamp' ) ) ), 2 )->data['job'];
/** The second reading, begun so many seconds before (or, with a minus, after) the estimate was made. */
function begun_before( int $job, int $seconds, int $made ): void {
	global $db;
	$db->query( 'UPDATE ' . ZEST_DB::jobs_table() . " SET created_at = '" . gmdate( 'Y-m-d H:i:s', strtotime( row( $made )['created_at'] . ' UTC' ) - $seconds ) . "' WHERE id = {$job}" );
}
begun_before( $two, -5, $made );
same( '', readings()[0]['twin'], 'a second reading for the same name, begun after that one was made, is new work' );
begun_before( $two, 5, $made );
same( row( $made )['billing_doc_num'], readings()[0]['twin'], 'one begun before says that an estimate was made meanwhile' );
$db->query( 'UPDATE ' . ZEST_DB::jobs_table() . " SET status = 'making', updated_at = '" . current_time( 'mysql' ) . "' WHERE id = {$two}" );
$had = rows();
$r   = est_site_post( 'zest_create', array( 'job' => (string) $two, 'estimate' => json_encode( read_as( 'Morgan Example', array( line( 'Lamp' ) ) ) ) ) );
ok( false === $r->ok && 'busy' === $r->data['code'] && rows() === $had, 'while one press is at work another one waits', $r->data );
aged( $two, 400 );
same( 'done', readings()[0]['status'], 'a press that died before anything was made gives it back' );
$db->query( 'UPDATE ' . ZEST_DB::jobs_table() . " SET status = 'making', estimate_row = {$made} WHERE id = {$two}" );
aged( $two, 400 );
$r = est_site_post( 'zest_create', array( 'job' => (string) $two, 'estimate' => json_encode( read_as( 'Morgan Example', array( line( 'Lamp' ) ) ) ) ) );
ok( $r->ok && $made === (int) $r->data['row_id'] && rows() === $had, 'one that died after the estimate was there leads to it' );
$three = (int) parse( read_as( 'Jordan Example', array( line( 'Lamp' ) ), '' ), 3 )->data['job'];
$bad   = read_as( 'Jordan Example', array( line( 'Lamp', 1, 100 ), line( 'Shelf', 1, 0 ) ), '' );
$r     = est_site_post( 'zest_create', array( 'job' => (string) $three, 'estimate' => json_encode( $bad ) ) );
ok( false === $r->ok && 'done' === job( $three )['status'] && 2 === count( json_decode( job( $three )['result_json'], true )['estimate']['line_items'] ), 'one that is refused waits again, as the screen had it', $r->data );

echo "== put away, and read again\n";
est_site_post( 'zest_reading_away', array( 'job' => (string) $three ) );
same( array(), readings(), 'what is put away is gone from the list' );
New_Ai::$says = array();
$r            = est_site_post( 'zest_parse', array( 'text' => 'a shelf', 'key' => key_of( 4 ) ) );
$four         = (int) $r->data['job'];
ok( false === $r->ok && 'The Ai did not answer.' === $r->data['message'] && 'error' === readings()[0]['status'], 'one that failed says why, and stays with its words', $r->data );
$calls = count( called() );
ok( est_site_post( 'zest_reading_again', array( 'job' => (string) $four ) )->ok && 'queued' === job( $four )['status'] && count( called() ) === $calls + 1, 'it can be read again' );
ok( false === est_site_post( 'zest_reading_again', array( 'job' => (string) $four ) )->ok, 'once' );

echo "== nobody is left waiting\n";
$calls = count( called() );
aged( $four, 20 );
readings();
readings();
same( $calls + 1, count( called() ), 'a worker that never came is called again, once' );
aged( $four, 60 );
New_Ai::$says = array( read_as( 'Casey Example', array( line( 'Shelf' ) ) ) );
$r            = est_site_post( 'zest_job_status', array( 'job' => (string) $four ) );
ok( 'done' === $r->data['status'] && 'Shelf' === $r->data['result']['estimate']['line_items'][0]['description'], 'and when none comes at all, the page that asks reads it itself', $r->data );
$db->query( 'UPDATE ' . ZEST_DB::jobs_table() . " SET status = 'running' WHERE id = {$four}" );
aged( $four, 1000 );
$r = readings()[0];
ok( 'error' === $r['status'] && false !== strpos( $r['error'], 'What you gave is kept' ), 'one that stopped in the middle is said to have stopped', $r );
$db->query( 'UPDATE ' . ZEST_DB::jobs_table() . " SET created_at = '" . gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - 8 * 86400 ) . "' WHERE id = {$four}" );
same( array(), readings(), 'after a week it is not shown any more' );
ZEST_Background::cleanup_stale();
same( array(), job( $four ), 'and cleared away' );

echo "== several that were sent together\n";
$group = array( 'group' => 'abcdef0123456789' );
$jobs  = array();
$calls = count( called() );
foreach ( array( 5, 6, 7 ) as $n ) {
	$jobs[] = (int) est_site_post( 'zest_enqueue_parse', array( 'text' => "estimate {$n}", 'key' => key_of( $n ), 'number' => (string) ( 2000 + $n ) ) + $group )->data['job'];
}
same( array( $jobs[0] ), array_slice( called(), $calls ), 'only the first is begun' );
New_Ai::$says = array( read_as( 'Morgan Example', array( line( 'Lamp' ) ) ) );
ZEST_Background::run_job( $jobs[0] );
same( array( $jobs[0], $jobs[1] ), array_slice( called(), $calls ), 'when it is read, the next one is' );
New_Ai::$says = array();
ZEST_Background::run_job( $jobs[1] );
same( $jobs, array_slice( called(), $calls ), 'one that cannot be read does not hold up the rest' );
$list = readings();
same( array( array( $jobs[2], 'queued', '2007' ), array( $jobs[1], 'error', '2006' ), array( $jobs[0], 'done', '2005' ) ), array_map( static function ( $x ) { return array( $x['job'], $x['status'], $x['number'] ); }, $list ), 'each stands with its own number' );
same( 'abcdef0123456789', $list[0]['group'], 'and they know that they belong together' );
foreach ( $jobs as $j ) {
	est_site_post( 'zest_reading_away', array( 'job' => (string) $j ) );
}

echo "== whose estimate it is\n";
if ( ! class_exists( 'ZDZ_Party' ) ) {
	/** The platform's list of the people who can be given something. */
	final class ZDZ_Party {
		public static function selectable_people(): array { return array( array( 'id' => ALEX, 'name' => 'Alex Example', 'initials' => 'AA' ), array( 'id' => SAM, 'name' => 'Sam Example', 'initials' => 'SS' ), array( 'id' => RILEY, 'name' => 'Riley', 'initials' => '' ) ); }
	}
}
$full = static function ( string $who ): string { return (string) json_encode( read_as( $who, array( line( 'Lamp' ) ) ) ); };
as_user( CASEY );
$r = est_site_post( 'zest_create', array( 'estimate' => $full( 'Morgan Example' ), 'for_user' => (string) SAM ) );
ok( $r->ok && 'SS' === row( (int) $r->data['row_id'] )['salesperson'], 'an administrator makes one for a salesperson', $r->data );
$r = est_site_post( 'zest_create', array( 'estimate' => $full( 'Morgan Example' ), 'for_user' => '999' ) );
ok( $r->ok && 'CC' === row( (int) $r->data['row_id'] )['salesperson'], 'for somebody who is no salesperson it is their own' );
as_user( ALEX );
$r = est_site_post( 'zest_create', array( 'estimate' => $full( 'Morgan Example' ), 'for_user' => (string) SAM ) );
ok( $r->ok && 'AA' === row( (int) $r->data['row_id'] )['salesperson'], 'a salesperson makes their own only' );

echo "== an estimate that waits for its prices\n";
global $wpdb;
$stub = static function ( array $over = array() ) use ( $wpdb ): int {
	static $n = 3000;
	$n++;
	$wpdb->insert( 'wp_zest_estimates', $over + array( 'customer_name' => 'Robin Example', 'customer_email' => 'robin@example.com', 'customer_phone' => '', 'customer_street' => '5 Example Road', 'customer_city' => 'Northtown', 'salesperson' => 'AA', 'created_by' => ALEX, 'created_at' => current_time( 'mysql' ),
		'billing_doc_num' => (string) $n, 'billing_doc_id' => '', 'billing_cust_id' => '', 'doc_type' => 'estimate', 'status' => 'created', 'item_count' => 1, 'items_json' => '[{"description":"Visit","sub_description":"","unit_price":0,"quantity":1}]', 'rejected_json' => '[]', 'notes' => 'Ring twice.', 'input_text' => 'Robin wants a visit' ) );
	return (int) $wpdb->insert_id;
};
$wait = $stub();
$ask  = static function ( array $f ): array { return array_column( est_site_post( 'zest_waiting', $f )->data['estimates'], 'id' ); };
same( array( $wait ), $ask( array( 'email' => 'Robin@example.com ' ) ), 'it is offered when the same customer is read again' );
same( array(), $ask( array( 'email' => 'other@example.com' ) ), 'not for another one' );
as_user( SAM );
same( array(), $ask( array( 'email' => 'robin@example.com' ) ), 'nor to somebody it is not of' );
as_user( ALEX );
foreach ( array( 'has a price' => array( 'items_json' => '[{"description":"Visit","unit_price":50,"quantity":1}]' ), 'was sent' => array( 'sent_at' => current_time( 'mysql' ) ), 'is a void one' => array( 'status' => 'void' ), 'is over half a year old' => array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 200 * 86400 ) ) ) as $why => $over ) {
	$id = $stub( $over );
	same( array( $wait ), $ask( array( 'email' => 'robin@example.com' ) ), 'one that ' . $why . ' is not' );
	$wpdb->query( "DELETE FROM wp_zest_estimates WHERE id = {$id}" );
}
update_option( 'zest_same_customer', array( 'days' => 0, 'places' => array() ) );
same( array(), $ask( array( 'email' => 'robin@example.com' ) ), 'a business can turn the question off' );
delete_option( 'zest_same_customer' );
$more = array();
for ( $i = 0; $i < 6; $i++ ) { $more[] = $stub( array( 'customer_street' => ( 20 + $i ) . ' Example Road' ) ); }
same( array( $more[3] ), $ask( array( 'email' => 'robin@example.com', 'street' => '23 Example Rd' ) ), 'of somebody with many addresses only the one at this address' );
foreach ( $more as $id ) { $wpdb->query( "DELETE FROM wp_zest_estimates WHERE id = {$id}" ); }

echo "== by its number\n";
$num = row( $wait )['billing_doc_num'];
$n   = est_site_post( 'zest_for_number', array( 'number' => '#' . $num ) )->data;
ok( 'mine' === $n['state'] && $wait === $n['id'] && false === $n['priced'] && '' === $n['closed'] && 0.0 === (float) $n['total'], 'their own is found', $n );
same( 'none', est_site_post( 'zest_for_number', array( 'number' => '77777' ) )->data['state'], 'one that is not there is said to be not there' );
as_user( SAM );
$n = est_site_post( 'zest_for_number', array( 'number' => $num ) )->data;
ok( 'not_yours' === $n['state'] && ! isset( $n['customer'] ) && ! isset( $n['id'] ), 'of somebody else\'s only that it is somebody else\'s', $n );
as_user( ALEX );

echo "== its lines are put on it\n";
$five = (int) parse( read_as( 'Robin Example', array( line( 'Lamp', 2, 80 ) ), 'robin@example.com' ), 8, array( 'for_id' => (string) $wait ) )->data['job'];
same( array( 'id' => $wait, 'number' => $num, 'customer' => 'Robin Example' ), readings()[0]['for'], 'the reading knows which one it is for' );
$put = array( 'customer' => array( 'name' => 'Somebody Else', 'phone' => '555-0177', 'email' => 'new@example.com' ), 'line_items' => array( line( 'Lamp', 2, 80 ) ), 'notes' => 'Black ones.', 'reference' => 'Order 9', 'input_text' => 'two black lamps', 'rejected' => array( array( 'text' => 'a shelf' ) ) );
as_user( SAM );
ok( false === est_site_post( 'zest_put_lines', array( 'id' => (string) $wait, 'estimate' => json_encode( $put ) ) )->ok && false === strpos( row( $wait )['items_json'], 'Lamp' ), 'by nobody else' );
as_user( ALEX );
$had = rows();
$r   = est_site_post( 'zest_put_lines', array( 'id' => (string) $wait, 'job' => (string) $five, 'estimate' => json_encode( $put ) ) );
$now = row( $wait );
ok( $r->ok && $wait === (int) $r->data['row_id'] && rows() === $had, 'no second estimate is made', $r->data );
ok( false !== strpos( $now['items_json'], 'Lamp' ) && false === strpos( $now['items_json'], 'Visit' ), 'the lines stand in place of what was there', $now['items_json'] );
ok( 'Robin Example' === $now['customer_name'] && 'robin@example.com' === $now['customer_email'] && '555-0177' === $now['customer_phone'], 'the customer stays who it is; only an empty box is filled', $now );
ok( "Ring twice.\nBlack ones." === $now['notes'] && "Robin wants a visit\n\ntwo black lamps" === $now['input_text'] && false !== strpos( $now['rejected_json'], 'a shelf' ), 'the notes, the words, and what was left out are kept beside what was there', array( $now['notes'], $now['input_text'], $now['rejected_json'] ) );
same( array(), readings(), 'the reading is used' );
$r = est_site_post( 'zest_put_lines', array( 'id' => (string) $wait, 'job' => (string) $five, 'estimate' => json_encode( $put ) ) );
ok( $r->ok && row( $wait )['notes'] === $now['notes'], 'the same press again changes nothing more', $r->data );
$r = est_site_post( 'zest_put_lines', array( 'id' => (string) $wait, 'estimate' => json_encode( array( 'line_items' => array( line( 'Shelf', 1, 10 ) ) ) + $put ) ) );
ok( false === $r->ok && false === strpos( row( $wait )['items_json'], 'Shelf' ), 'one that has prices is not written over unasked', $r->data );
$r = est_site_post( 'zest_put_lines', array( 'id' => (string) $wait, 'over' => '1', 'estimate' => json_encode( array( 'line_items' => array( line( 'Shelf', 1, 10 ) ) ) + $put ) ) );
ok( $r->ok && false !== strpos( row( $wait )['items_json'], 'Shelf' ), 'after a yes it is', $r->data );
$wpdb->query( "UPDATE wp_zest_estimates SET accepted_at = '2026-01-05 10:00:00' WHERE id = {$wait}" );
$r = est_site_post( 'zest_put_lines', array( 'id' => (string) $wait, 'over' => '1', 'estimate' => json_encode( $put ) ) );
ok( false === $r->ok && false !== strpos( $r->data['message'], 'accepted' ), 'one the customer accepted is never', $r->data );
foreach ( array( ALEX => 'a salesperson', RILEY => 'the shared device', CASEY => 'an administrator without a billing system' ) as $who => $say ) {
	as_user( $who );
	$r = est_site_post( 'zest_put_lines', array( 'id' => '0', 'bill' => '5001', 'estimate' => json_encode( $put ) ) );
	ok( false === $r->ok && 403 === $r->status, 'one that stands only in the billing system: not by ' . $say, $r->data );
}
as_user( ALEX );

echo "== lines worked out again, and what was left out\n";
$six  = (int) parse( read_as( 'Morgan Example', array( line( 'Lamp' ) ) ), 9 )->data['job'];
$est  = read_as( 'Morgan Example', array( line( 'Lamp', 4, 90 ), line( 'Something new', 1, null ) ) );
$r    = est_site_post( 'zest_lines_again', array( 'job' => (string) $six, 'estimate' => json_encode( $est ) ) );
ok( $r->ok && 90 === (int) $r->data['line_items'][0]['unit_price'] && 0 === (int) $r->data['line_items'][1]['unit_price'], 'a price somebody typed stays; one that nobody knows is none, never a guess', $r->data );
same( 4, json_decode( job( $six )['result_json'], true )['estimate']['line_items'][0]['quantity'], 'and it is kept with the reading' );
New_Ai::$says = array( read_as( '', array( line( 'Laminator', 1, 0, array( 'confidence' => 0, 'notes' => 'OUT_OF_SCOPE: not sold here' ) ), line( 'Lamp' ) ) ) );
$r            = est_site_post( 'zest_parse', array( 'text' => 'a lamp and a laminator', 'key' => key_of( 10 ) ) );
ok( 1 === count( $r->data['estimate']['line_items'] ) && 'Laminator' === $r->data['rejected'][0]['description'] && 'not sold here' === $r->data['rejected'][0]['reject_reason'] && '' === $r->data['rejected'][0]['notes'], 'what the business does not do is left out, with its reason', $r->data );
New_Ai::$says  = array( read_as( '', array( line( 'Laminating', 1, 30 ) ) ), read_as( '', array( line( 'Laminator', 1, 0, array( 'confidence' => 0, 'notes' => 'OUT_OF_SCOPE: not sold here' ) ) ) ) );
New_Ai::$asked = array();
$r             = est_site_post( 'zest_left_out', array( 'item' => json_encode( array( 'description' => 'Laminator', 'quantity' => 2 ) ), 'word' => 'we do laminating' ) );
ok( $r->ok && 'Laminating' === $r->data['lines'][0]['description'] && '' === $r->data['why'], 'it is read once more', $r->data );
$asked = (string) json_encode( New_Ai::$asked[0][0] );
ok( false !== strpos( $asked, '2 x Laminator\\nwe do laminating' ) && false !== strpos( $asked, 'belongs on the estimate' ), 'with the word that was typed, and that somebody who knows says it belongs there', $asked );
$r = est_site_post( 'zest_left_out', array( 'item' => json_encode( array( 'text' => 'Laminator' ) ), 'word' => '' ) );
ok( $r->ok && array() === $r->data['lines'] && 'not sold here' === $r->data['why'], 'and when it still does not belong, why', $r->data );
ok( false === est_site_post( 'zest_left_out', array( 'item' => '{}' ) )->ok, 'nothing is nothing' );

echo "== put away in one window, made in another\n";
$gone = (int) parse( read_as( 'Emery Example', array( line( 'Lamp' ) ) ), 11 )->data['job'];
est_site_post( 'zest_reading_away', array( 'job' => (string) $gone ) );
$had  = rows();
$one_press = array( 'job' => (string) $gone, 'estimate' => json_encode( read_as( 'Emery Example', array( line( 'Lamp' ) ) ) ) );
$r    = est_site_post( 'zest_create', $one_press );
$twin = est_site_post( 'zest_create', $one_press );   // its answer was lost, so the screen sends the press again
ok( $r->ok && $twin->ok && $r->data['row_id'] === $twin->data['row_id'] && $had + 1 === rows(), 'the press on the screen that still shows it makes one estimate, however often it is sent', array( $r->data, $twin->data, rows() - $had ) );

echo "== a change that waited, and a newer one\n";
ZEST_Dashboard::boot( new ZEST_Estimate_Engine( new New_Ai() ) );
$it   = (int) $r->data['row_id'];
$ask  = array( 'estimate_id' => (string) $it, 'instruction' => 'two lamps' );
$read = static function () use ( $ask ) { New_Ai::$says = array( array( 'line_items' => array( line( 'Lamp', 2 ) ) ) ); return est_site_post( 'zest_update', $ask ); };
$say  = static function ( $r ) use ( $ask ) { return est_site_post( 'zest_update', $ask + array( 'confirm_hash' => $r->data['confirm_hash'], 'doc' => json_encode( $r->data['preview'] ) ) ); };
$old  = $read();
ok( $old->ok && '' !== $old->data['confirm_hash'], 'a change is worked out and shown', $old->data );
$db->query( "UPDATE wp_zest_estimates SET items_json = '" . json_encode( array( line( 'Lamp', 1, 175.0 ), line( 'Shelf', 1, 60.0 ) ) ) . "' WHERE id = {$it}" );   // somebody changed the lines on the sheet meanwhile
$r    = $say( $old );
ok( false === $r->ok && false !== strpos( $r->data['message'], 'changed since' ) && false !== strpos( row( $it )['items_json'], 'Shelf' ), 'it is not written over what is newer, and says so', array( $r->data, row( $it )['items_json'] ) );
$now  = $read();
$r    = $say( $now );
ok( $r->ok && false === strpos( row( $it )['items_json'], 'Shelf' ) && 2 === (int) json_decode( row( $it )['items_json'], true )[0]['quantity'], 'worked out again on what stands there, it is', array( $r->data, row( $it )['items_json'] ) );

echo "== the customer who was picked\n";
/** The billing system's customers, for ZEST_Billing_Doc. */
final class New_Billing {
	public static $clients = array();
	public static $down    = false;
	public static $puts    = array();
	public static function call( $method, $path, $body = array() ) {
		if ( self::$down ) { return null; }
		if ( ! preg_match( '#/users/clients/(\d+)#', $path, $m ) ) { return array( 'response' => array( 'result' => array() ) ); }
		if ( 'PUT' === $method ) { self::$puts[] = array( $m[1], $body['client'] ); }
		return array( 'response' => array( 'result' => array( 'client' => self::$clients[ $m[1] ] ?? null ) ) );
	}
}
New_Billing::$clients = array(
	'77' => array( 'id' => 77, 'fname' => 'Morgan', 'lname' => 'Example', 'email' => 'morgan@example.com', 'mob_phone' => '555-0142', 'p_street' => '12 Example Street', 'p_city' => 'Springfield', 'vis_state' => 0 ),
	'78' => array( 'id' => 78, 'fname' => 'Blake', 'lname' => 'Example', 'email' => '', 'mob_phone' => '', 'p_street' => '', 'p_city' => '', 'vis_state' => 0 ),
	'79' => array( 'id' => 79, 'fname' => 'Robin', 'lname' => 'Example', 'email' => 'robin@example.com', 'vis_state' => 1 ),
);
ZEST_Billing_Doc::$account   = 'acc1';
ZEST_Billing_Doc::$transport = array( 'New_Billing', 'call' );
$pick = static function ( string $id, string $name, string $email = '' ): array { return array( 'billing_cust_id' => $id, 'customer_name' => $name, 'customer_email' => $email, 'customer' => array( 'name' => $name, 'email' => $email, 'street' => '' ), 'line_items' => array() ); };
$p    = ZEST_Picked::settle( $pick( '77', 'Morgan Example' ), ALEX );
ok( '' !== $p['error'] && ! isset( $p['raw']['billing_cust_id'] ), 'a customer the person was never shown is not taken from the request', $p );
$p = ZEST_Picked::settle( $pick( '77', 'Morgan Example', 'typed@example.com' ), ALEX );
ok( '' === $p['error'] && ! isset( $p['raw']['billing_cust_id'] ) && 'typed@example.com' === $p['raw']['customer_email'], 'with an address of their own they are looked for by that' );
ZEST_Picked::remember( ALEX, array( array( 'id' => 77 ), array( 'id' => 78 ), array( 'id' => 79 ) ) );
$p = ZEST_Picked::settle( $pick( '77', 'Morgan Example' ), ALEX );
ok( '' === $p['error'] && '77' === $p['raw']['billing_cust_id'] && array( 'morgan@example.com', '555-0142', '12 Example Street' ) === array( $p['raw']['customer_email'], $p['raw']['customer']['phone'], $p['raw']['customer']['street'] ), 'one they were shown is the customer, with what is on file', $p );
ok( '' !== ZEST_Picked::settle( $pick( '77', 'Morgan Example' ), SAM )['error'], 'shown to one person is not shown to another' );
$p = ZEST_Picked::settle( $pick( '77', 'Morgan Example', 'other@example.com' ), ALEX );
ok( 'morgan@example.com' === $p['raw']['customer_email'] && false !== strpos( $p['note'], 'morgan@example.com' ), 'the address on file is kept, and said', $p );
$p = ZEST_Picked::settle( $pick( '78', 'Blake Example', 'blake@example.com' ), ALEX );
ok( '78' === $p['raw']['billing_cust_id'] && 'blake@example.com' === $p['add_email'], 'a record without an address keeps the customer, and is to get the one that was typed', $p );
ok( '' !== ZEST_Picked::settle( $pick( '77', 'Robin Sample' ), ALEX )['error'], 'another name on the estimate is another customer' );
ok( '' === ZEST_Picked::settle( $pick( '77', 'Morgen Example' ), ALEX )['error'], 'a slip of the pen is not' );
ok( '' !== ZEST_Picked::settle( $pick( '79', 'Robin Example' ), ALEX )['error'], 'a customer who was deleted there is none' );
New_Billing::$down = true;
$p                 = ZEST_Picked::settle( $pick( '77', 'Morgan Example' ), ALEX );
ok( '' === $p['error'] && '77' === $p['raw']['billing_cust_id'], 'while the billing system does not answer the pick stands', $p );

echo "== an update of the app\n";
New_Ai::$says = array( read_as( 'Morgan Example', array( line( 'Lamp' ) ) ) );
$old          = (int) est_site_post( 'zest_enqueue_parse', array( 'text' => 'a lamp' ) )->data['job'];
ZEST_Background::run_job( $old );
$new = (int) parse( read_as( 'Morgan Example', array( line( 'Lamp' ) ) ), 20 )->data['job'];
ZEST_DB::close_old_readings( ZEST_DB::DB_VERSION );
same( 'done', job( $old )['status'], 'a site that has this version keeps its readings' );
ZEST_DB::close_old_readings( '1.32.0' );
same( array( 'used', 'done' ), array( job( $old )['status'], job( $new )['status'] ), 'what an older version read does not come up as something that waits' );

echo "== several that were sent together, with photos\n";
if ( ! class_exists( 'ZDZ_User_Media' ) ) {
	/** People's own photos, over the table the app reads itself. */
	final class ZDZ_User_Media {
		public static function save( array $a ): ?array {
			global $wpdb;
			$wpdb->insert( 'wp_zdz_user_media', array_intersect_key( $a, array_flip( array( 'user_id', 'file_url', 'wp_attachment_id', 'source_app', 'source_ref', 'title', 'privacy' ) ) ) );
			return self::get_by_id( (int) $wpdb->insert_id );
		}
		public static function get_by_id( int $id ): ?array { global $wpdb; $r = $wpdb->get_row( "SELECT * FROM wp_zdz_user_media WHERE id = {$id}", ARRAY_A ); return $r ? array( 'thumbnail_url' => 'https://app.example.com/?thumb=' . $id ) + $r : null; }
		public static function get_by_source_ref( int $uid, string $ref ): ?array { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM wp_zdz_user_media WHERE user_id = %d AND source_ref = %s', $uid, $ref ), ARRAY_A ); }
		public static function may_see_photo( int $uid, array $row ): bool { return $uid === (int) $row['user_id']; }
	}
}
$db->query( 'CREATE TABLE wp_zdz_user_media ( id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, file_url TEXT, wp_attachment_id INTEGER, source_app TEXT, source_ref TEXT, title TEXT, privacy TEXT )' );
$photo = static function ( string $name, int $uid = ALEX ): string {
	static $n = 0;
	$url = 'https://app.example.com/files/' . $name . '.jpg';
	ZDZ_User_Media::save( array( 'user_id' => $uid, 'file_url' => $url, 'wp_attachment_id' => ++$n, 'source_app' => ZEST_APP_ID, 'source_ref' => 'est-note:' . $n, 'privacy' => 'private' ) );
	return $url;
};
$pics  = array( $photo( 'porch' ), $photo( 'gate' ), $photo( 'note' ) );
$other = $photo( 'other', SAM );
as_user( ALEX );
$send  = static function ( int $n, array $more = array() ) use ( $pics, $other ): int {
	return (int) est_site_post( 'zest_enqueue_parse', $more + array( 'text' => "a lamp, number {$n}", 'key' => key_of( $n ), 'group' => '0123456789abcdef', 'pool' => array_merge( $pics, array( $other ) ) ) )->data['job'];
};
$fresh = static function (): void { ( static function () { self::$pools = array(); } )->bindTo( null, 'ZEST_Reading_Photos' )(); };
$give  = static function ( int $job, array $urls, array $more = array() ) use ( $fresh ) { $fresh(); return est_site_post( 'zest_reading_photos', $more + array( 'job' => (string) $job, 'photos' => $urls ) ); };
$a     = $send( 31 );
$b     = $send( 32 );
$asked = count( New_Ai::$asked );
New_Ai::$says = array( read_as( 'Morgan Example', array( line( 'Lamp' ) ) ) );
ZEST_Background::run_job( $a );
New_Ai::$says = array( read_as( 'Robin Example', array( line( 'Shelf' ) ), 'robin2@example.com' ) );
ZEST_Background::run_job( $b );
same( array( $asked + 2, array( '', '' ) ), array( count( New_Ai::$asked ), array_map( static function ( $q ) { return implode( ',', (array) ( $q[1]['images'] ?? array() ) ); }, array_slice( New_Ai::$asked, $asked ) ) ), 'only the words are read: nobody said yet whose a photo is' );
$fresh();
list( $cb, $ca ) = readings();
same( $pics, array_column( $ca['pool'], 'url' ), 'each knows the photos that came with them, and no photo of somebody else' );
ok( false !== strpos( $ca['pool'][0]['thumb'], '?thumb=' ) && false === $ca['pool'][0]['gone'] && array() === $ca['given'], 'their small pictures ask who looks, and nobody was given one yet', $ca );
$r = $give( $a, array( $pics[0], $other, 'https://elsewhere.example.com/x.jpg' ) );
ok( $r->ok && array( $pics[0] ) === $r->data['given'], 'a card is given what is this person\'s and came with them, nothing else', $r->data );
same( array( $pics[0] ), readings()[1]['given'], 'and keeps it' );
as_user( SAM );
ok( false === $give( $a, array( $pics[1] ) )->ok, 'nobody else gives it one' );
as_user( RILEY );
ok( 403 === $give( $a, array( $pics[1] ) )->status, 'never the shared device' );
as_user( ALEX );
$read = est_site_post( 'zest_job_status', array( 'job' => (string) $a ) )->data['result'];
same( array( $pics[0] ), $read['estimate']['image_urls'], 'it is opened with the photo it was given' );
same( array(), est_site_post( 'zest_job_status', array( 'job' => (string) $b ) )->data['result']['estimate']['image_urls'], 'and the other without one' );
$r = est_site_post( 'zest_create', array( 'job' => (string) $a, 'estimate' => json_encode( $read['estimate'] ) ) );
ok( $r->ok && 1 === preg_match( '/^media:\d+$/', row( (int) $r->data['row_id'] )['image_url'] ), 'the photo stays with the estimate that is made', row( (int) $r->data['row_id'] )['image_url'] ?? '' );
$fresh();
same( array( true, false, false ), array_column( readings()[0]['pool'], 'gone' ), 'the ones that wait know that it is on an estimate now' );
ok( false === $give( $a, array( $pics[1] ) )->ok, 'one that was made is given nothing more' );

echo "== a photo of one of several is read when somebody asks for it\n";
ok( false === $give( $b, array(), array( 'read' => '1' ) )->ok, 'one that has none has none to read' );
$calls = count( called() );
$r     = $give( $b, array( $pics[2] ), array( 'read' => '1' ) );
ok( $r->ok && 'queued' === job( $b )['status'] && count( called() ) === $calls + 1, 'it goes to the reader once more', $r->data );
ok( false === $give( $b, array( $pics[2] ), array( 'read' => '1' ) )->ok, 'one press, one reading' );
New_Ai::$says = array( "Shelf 2\nBracket 4", read_as( 'Robin Example', array( line( 'Shelf', 2 ), line( 'Bracket', 4 ) ), 'robin2@example.com' ) );
$asked        = count( New_Ai::$asked );
ZEST_Background::run_job( $b );
same( array( $pics[2] ), New_Ai::$asked[ $asked ][1]['images'], 'with its own photo alone' );
$fresh();
$cb = readings()[0];
ok( 'done' === $cb['status'] && 2 === $cb['items'] && array( $pics[2] ) === $cb['read'], 'the lines are those of its words and its photo, and the card says that it was read', $cb );
$give( $b, array( $pics[1], $pics[2] ), array( 'read' => '1' ) );
New_Ai::$says = array();
ZEST_Background::run_job( $b );
$fresh();
$cb   = readings()[0];
$read = est_site_post( 'zest_job_status', array( 'job' => (string) $b ) )->data['result'];
ok( 'done' === $cb['status'] && 2 === $cb['items'] && false !== strpos( implode( ' ', $read['warnings'] ), 'The photos could not be read' ), 'when that fails, what was read before stands, and says so', $read['warnings'] );
same( array( array( $pics[2] ), array( $pics[1], $pics[2] ) ), array( $cb['read'], $read['estimate']['image_urls'] ), 'and it keeps both photos' );
ok( false === isset( readings()[0]['pool'][3] ) && ! array_key_exists( 'pool', ZEST_Readings::view( job( (int) parse( read_as( 'Casey Example', array( line( 'Lamp' ) ) ), 33 )->data['job'] ) ) ), 'a reading by itself has no such list' );

echo "== only a photo of one's own is ever read\n";
$asked = count( New_Ai::$asked );
$had   = count( readings() );
foreach ( array( '' => 'a new estimate', 'measure' => 'measurements', 'modify' => 'a change' ) as $mode => $what ) {
	foreach ( array( array( $other ), array( $pics[0], $other ), array( 'https://elsewhere.example.com/x.jpg' ), array( array( $other ) ) ) as $sent ) {
		$r = est_site_post( 'zest_enqueue_parse', array( 'mode' => $mode, 'text' => 'read it', 'instruction' => 'read it', 'images' => $sent ) );
		ok( false === $r->ok && false !== strpos( $r->data['message'], 'Add the photo again' ), "a photo of somebody else is not read for {$what}", $r->data );
	}
}
same( array( $asked, $had ), array( count( New_Ai::$asked ), count( readings() ) ), 'nothing was sent to the Ai, and nothing waits' );
$r = est_site_post( 'zest_enqueue_parse', array( 'text' => 'read it', 'images' => array( $pics[0], '', $pics[0], $pics[1] ) ) );
ok( $r->ok && array( $pics[0], $pics[1] ) === json_decode( job( (int) $r->data['job'] )['image_urls'], true ), 'their own are, each once', $r->data );
est_site_post( 'zest_reading_away', array( 'job' => (string) $r->data['job'] ) );
$mine_row = (int) est_site_post( 'zest_create', array( 'job' => (string) parse( read_as( 'Drew Example', array( line( 'Lamp' ) ), 'drew@example.com' ), 34 )->data['job'], 'estimate' => json_encode( read_as( 'Drew Example', array( line( 'Lamp' ) ), 'drew@example.com' ) ) ) )->data['row_id'];
$asked    = count( New_Ai::$asked );
foreach ( array( 'the page' => ZEST_Dashboard::compute_update_preview( array( 'estimate_id' => $mine_row, 'instruction' => 'read it', 'image_urls' => array( $other ) ), ALEX ), 'the chat' => ZEST_ZANA_Bridge::update_from_chat( array( 'estimate_id' => $mine_row, 'instruction' => 'read it', 'image_urls' => array( $other ) ) ) ) as $road => $r ) {
	ok( empty( $r['ok'] ) && false !== strpos( (string) ( $r['error'] ?? '' ) . (string) ( $r['message'] ?? '' ), 'Add the photo again' ), "nor for a change that comes from {$road}", $r );
}
same( $asked, count( New_Ai::$asked ), 'and nothing of it reached the Ai' );

echo "== a saved line with a list where words belong\n";
global $wpdb;
$whole = row( $mine_row )['items_json'];
foreach ( array( 'description', 'sub_description', 'quantity', 'unit_price', 'name', 'sizes', 'tax' ) as $field ) {
	$wpdb->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array( array( $field => array( 'a', array( 'b' ) ) ) + line( 'Lamp' ), 'a stray word', line( 'Shelf', 1.5, 40.0 ) ) ) ), array( 'id' => $mine_row ) );
	foreach ( array( 'zest_line_edits_load' => array( ALEX, array( 'id' => $mine_row ) ), 'zest_for_number' => array( ALEX, array( 'number' => row( $mine_row )['billing_doc_num'] ) ), 'zest_book_estimates' => array( CASEY, array() ) ) as $action => $ask ) {
		as_user( $ask[0] );
		try {
			$r = est_site_post( $action, $ask[1] );
			ok( $r->ok, "a list as its {$field}: {$action} answers", $r->data );
		} catch ( \Throwable $e ) {
			ok( false, "a list as its {$field}: {$action} answers", $e->getMessage() . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine() );
		}
	}
	as_user( ALEX );
}
$wpdb->update( 'wp_zest_estimates', array( 'items_json' => $whole ), array( 'id' => $mine_row ) );

echo "== prices as the business rounds them, before anybody presses\n";
$rounds = static function ( ?array $how ): void {
	$c = (array) get_option( 'zdz_document_conventions', array() );
	unset( $c['rounding'] );
	update_option( 'zdz_document_conventions', $c + ( $how ? array( 'rounding' => array( 'price' => $how ) ) : array() ) );
	ZDZ_Doc_Conventions::flush();
};
$prices = static function ( array $lines ): array { return array_map( 'floatval', array_column( $lines, 'unit_price' ) ); };
$stored = static function ( int $id ) use ( $prices ): array { return $prices( json_decode( row( $id )['items_json'], true ) ); };
$three  = read_as( 'Avery Example', array( line( 'Lamp', 1, 101.2 ), line( 'Shelf', 1.5, 40 ), line( 'Money off', 1, -7.5 ) ), 'avery@example.com' );
$plain  = parse( $three, 41 );
same( array( 101.2, 40.0, -7.5 ), $prices( $plain->data['estimate']['line_items'] ), 'a business that rounds nothing is shown what was read' );
ok( ! array_filter( $plain->data['estimate']['line_items'], static function ( $l ) { return array_key_exists( 'price_stands', $l ); } ), 'and its lines have nothing more on them' );
$standing = (int) est_site_post( 'zest_create', array( 'job' => (string) $plain->data['job'], 'estimate' => json_encode( $plain->data['estimate'] ) ) )->data['row_id'];
same( array( 101.2, 40.0, -7.5 ), $stored( $standing ), 'and gets it' );
ok( false === strpos( row( $standing )['items_json'], 'price_stands' ), 'word for word as before' );

$rounds( array( 'increment' => 5, 'mode' => 'ceil' ) );
$r = parse( $three, 42 );
same( array( 105.0, 40.0, -7.5 ), $prices( $r->data['estimate']['line_items'] ), 'one that rounds sees the rounded price at once, and money off as it is' );
same( array( 105.0, 40.0, -7.5 ), $prices( est_site_post( 'zest_job_status', array( 'job' => (string) $r->data['job'] ) )->data['result']['estimate']['line_items'] ), 'opened again, the same' );
$why = 'Your business rounds its prices up to the next $5.00, so $101.20 for "Lamp" is $105.00.';
same( array( 1, true ), array( count( preg_grep( '/rounds/', $r->data['warnings'] ) ), in_array( $why, $r->data['warnings'], true ) ), 'and reads why, of the line it changed alone' );
same( 1, count( preg_grep( '/rounds/', est_site_post( 'zest_job_status', array( 'job' => (string) $r->data['job'] ) )->data['result']['warnings'] ) ), 'once, also when it is opened again' );
update_user_meta( ALEX, ZEST_Rights::META, array( 'view_pricing' => 'no', 'edit_pricing' => 'no' ) );
same( array( array(), false ), array( array_values( preg_grep( '/rounds/', ( $blind = parse( $three, 47 ) )->data['warnings'] ) ), strpos( (string) json_encode( $blind->data ), '101.2' ) ), 'somebody who sees no prices reads nothing of it' );
delete_user_meta( ALEX, ZEST_Rights::META );
est_site_post( 'zest_reading_away', array( 'job' => (string) $blind->data['job'] ) );
$est                                = $r->data['estimate'];
$est['line_items'][1]['unit_price'] = 41.01;
$again                              = est_site_post( 'zest_lines_again', array( 'job' => (string) $r->data['job'], 'estimate' => json_encode( $est ) ) );
same( array( 105.0, 45.0, -7.5 ), $prices( $again->data['line_items'] ), 'a price that somebody types is rounded too' );
$said = implode( ' ', $again->data['warnings'] );
ok( false !== strpos( $said, 'Shelf' ) && false !== strpos( $said, '45' ) && false === strpos( $said, 'Lamp' ), 'and that is said, of that line alone', $said );
$est['line_items'] = $again->data['line_items'];
same( array(), est_site_post( 'zest_lines_again', array( 'job' => (string) $r->data['job'], 'estimate' => json_encode( $est ) ) )->data['warnings'], 'once' );
$made = est_site_post( 'zest_create', array( 'job' => (string) $r->data['job'], 'estimate' => json_encode( $est ) ) );
same( $prices( $again->data['line_items'] ), $stored( (int) $made->data['row_id'] ), 'what was shown is what is made' );
$est['line_items'][1]['unit_price'] = 41.01;
$late = est_site_post( 'zest_create', array( 'estimate' => json_encode( $est ) ) );
same( array( 105.0, 45.0, -7.5 ), $stored( (int) $late->data['row_id'] ), 'one whose lines were not worked out again is made by the same rule' );

New_Ai::$says = array( read_as( 'Avery Example', array( line( 'Lamp', 2, 101.2 ), line( 'Bracket', 1, 12.3 ) ), 'avery@example.com' ) );
$job          = (int) est_site_post( 'zest_enqueue_parse', array( 'text' => 'two lamps and a bracket', 'key' => key_of( 43 ), 'for_id' => (string) $standing ) )->data['job'];
ZEST_Background::run_job( $job );
$shown = est_site_post( 'zest_job_status', array( 'job' => (string) $job ) )->data['result']['estimate'];
same( array( 101.2, 15.0 ), $prices( $shown['line_items'] ), 'lines for an estimate that stands: its own price stays to the cent, the new one is rounded' );
same( array( 101.2, 15.0 ), $prices( est_site_post( 'zest_lines_again', array( 'job' => (string) $job, 'for' => (string) $standing, 'estimate' => json_encode( $shown ) ) )->data['line_items'] ), 'worked out again, the same' );
same( array( 105.0, 15.0 ), $prices( est_site_post( 'zest_lines_again', array( 'job' => (string) $job, 'estimate' => json_encode( $shown ) ) )->data['line_items'] ), 'and made a new one of instead, both are' );
as_user( SAM );
same( array( 105.0, 15.0 ), $prices( est_site_post( 'zest_lines_again', array( 'for' => (string) $standing, 'estimate' => json_encode( $shown ) ) )->data['line_items'] ), 'somebody else\'s estimate tells nobody its prices' );
as_user( ALEX );
$put = est_site_post( 'zest_put_lines', array( 'id' => (string) $standing, 'over' => '1', 'job' => (string) $job, 'estimate' => json_encode( $shown ) ) );
same( array( true, array( 101.2, 15.0 ) ), array( $put->ok, $stored( $standing ) ), 'and that is what is on it then' );

$load = est_site_post( 'zest_line_edits_load', array( 'id' => (string) $standing ) )->data;
$save = est_site_post( 'zest_line_edits_save', array( 'id' => (string) $standing, 'token' => $load['token'] ?? '', 'base' => $load['base'], 'changes' => json_encode( array( array( 'type' => 'rate', 'line' => 1, 'to' => '12.34' ), array( 'type' => 'add', 'name' => 'Hook', 'qty' => '1', 'rate' => '3.21' ) ) ) ) );
ok( $save->ok && array( 101.2, 12.34, 3.21 ) === $stored( $standing ), 'under "Edit lines" a price is what somebody types', array( $save->data, $stored( $standing ) ) );
$rounds( null );

echo "== a line with a price that the business puts on every estimate\n";
$three['line_items'] = array( line( 'Lamp', 2, 100 ) );
$none                = parse( $three, 44 );
same( false, array_key_exists( 'house', $none->data ), 'a business without one: nothing of it in the answer' );
$again = est_site_post( 'zest_lines_again', array( 'estimate' => json_encode( $none->data['estimate'] ) ) );
same( array( 'line_items', 'price_hold', 'seal_hold', 'warnings', 'tax' ), array_keys( $again->data ), 'nor when the lines are worked out again' );
$had_style = array( get_option( 'zdz_document_conventions', array() ), get_option( ZEST_Making::LOCATION, array() ) );
update_option( 'zdz_document_conventions', array( 'rounding' => array( 'price' => array( 'increment' => 10, 'mode' => 'ceil' ) ), 'estimate' => array( 'leading' => array( array( 'description' => 'Call-out', 'price' => 45.5 ) ), 'trailing' => array( array( 'text' => 'Delivery', 'price' => 30 ) ) ) ) );
ZDZ_Doc_Conventions::flush();
$own = static function ( $r ): array { return array_map( static function ( $l ) { return array( $l['description'], $l['unit_price'], $l['first'] ?? false ); }, $r->data['house'] ?? array() ); };
$see = parse( $three, 45 );
same( array( array( 'Call-out', 45.5, true ), array( 'Delivery', 30.0, false ) ), $own( $see ), 'with nothing connected, too, the screen has them' );
$job  = array( 'job' => (string) $see->data['job'], 'estimate' => json_encode( $see->data['estimate'] ) );
$sum  = est_site_post( 'zest_lines_again', $job )->data;
$sum  = array_sum( array_map( static function ( $l ) { return $l['quantity'] * $l['unit_price']; }, array_merge( $sum['line_items'], $sum['house'] ) ) );
$made = est_site_post( 'zest_create', $job );
$row  = row( (int) $made->data['row_id'] );
same( array( 275.5, 275.5, 1 ), array( $sum, ZEST_Doc_Renderer::row_total( $row ), (int) $row['house_lines'] ), 'counts them, and that is what is made' );
update_option( ZEST_Making::LOCATION, array( 'name' => 'Location', 'complete' => true ) );
ZDZ_Doc_Conventions::flush();
$see = parse( $three, 46 );
same( array( array( 'Call-out', 45.5, true ), array( 'Delivery', 30.0, false ) ), $own( $see ), 'beside the line that says where the job is, each once' );
$again = est_site_post( 'zest_lines_again', array( 'job' => (string) $see->data['job'], 'estimate' => json_encode( $see->data['estimate'] ) ) );
same( $see->data['house'], $again->data['house'] ?? null, 'worked out again, too' );
same( $see->data['house'], est_site_post( 'zest_job_status', array( 'job' => (string) $see->data['job'] ) )->data['result']['house'] ?? null, 'and opened again' );
$made = est_site_post( 'zest_create', array( 'job' => (string) $see->data['job'], 'estimate' => json_encode( $see->data['estimate'] ) ) );
same( array( 100.0, 45.5, 30.0 ), array_values( array_filter( ( static function ( array $p ): array { rsort( $p ); return $p; } )( $stored( (int) $made->data['row_id'] ) ) ) ), 'and that is what is saved, at the price it was given' );
update_option( 'zdz_document_conventions', $had_style[0] );
update_option( ZEST_Making::LOCATION, $had_style[1] );
ZDZ_Doc_Conventions::flush();

echo "== its list of changes, on an estimate that only this app has\n";
$open = static function ( int $id ): array { return (array) est_site_post( 'zest_line_edits_load', array( 'id' => (string) $id ) )->data; };
$told = static function ( array $load ): array { return array_reverse( array_map( static function ( $h ) { return array( $h['what'], $h['reason'], false !== strpos( $h['who'], 'Alex Example' ), '' !== $h['when'] ); }, $load['changes']['history'] ) ); };
$id   = (int) est_site_post( 'zest_create', array( 'estimate' => json_encode( array( 'notes' => '50% deposit due at signing.' ) + read_as( 'Avery Example', array( line( 'Lamp', 2, 100 ) ), 'avery@example.com' ) ) ) )->data['row_id'];
$load = $open( $id );
same( array(), $told( $load ), 'none yet' );
$save = array( 'id' => (string) $id, 'token' => $load['token'], 'base' => $load['base'], 'reason' => 'The hall has three.', 'changes' => json_encode( array( array( 'type' => 'qty', 'line' => 0, 'to' => '3' ) ) ), 'words' => json_encode( array( 'reference' => array( 'was' => '', 'to' => 'HALL-3' ) ) ) );
est_site_post( 'zest_line_edits_save', $save );
est_site_post( 'zest_line_edits_save', $save );   // the same press again
$load = $open( $id );
same( array( array( 'Line 1 (Lamp): quantity 2 to 3', 'The hall has three.', true, true ), array( 'Reference "HALL-3" added', 'The hall has three.', true, true ) ), $told( $load ), 'by hand: once, with who, when, and why' );
update_option( ZEST_Deposit_Limit::HOUSE_OPT, array( 'percent' => 10, 'fixed_cents' => 100000 ) );
ZEST_Deposit_Limit::reset();
$fix = est_site_post( 'zest_dep_fix', array( 'id' => (string) $id ) );
$fix = est_site_post( 'zest_dep_fix', array( 'id' => (string) $id, 'step' => 'apply', 'token' => $fix->data['token'] ?? '' ) );
$new = array_slice( $told( $open( $id ) ), 2 );
ok( $fix->ok && $new && array( 'The deposit wording was put right.', true, true ) === array_slice( $new[0], 1 ), 'the deposit wording put right is one of them', array( $fix->data, $new ) );
delete_option( ZEST_Deposit_Limit::HOUSE_OPT );
ZEST_Deposit_Limit::reset();
update_user_meta( ALEX, ZEST_Rights::META, array( 'view_pricing' => 'no', 'edit_pricing' => 'no' ) );
same( 0, count( preg_grep( '/[$]/', array_column( $open( $id )['changes']['history'], 'what' ) ) ), 'and no price for somebody who sees none' );
delete_user_meta( ALEX, ZEST_Rights::META );

echo "== without an Ai\n";
New_Ai::$on = false;
$r          = est_site_post( 'zest_photo' );
ok( false === $r->ok && false !== strpos( $r->data['message'], 'Type the items instead' ), 'a photo says that nothing reads it', $r->data );

est_site_done( 'test-estimate-new' );
