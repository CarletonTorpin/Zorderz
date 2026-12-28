<?php
/**
 * Surveys: a batch from the first press to the last line (ZSV_Batch), with the platform's own billing client, service
 * breaker and capability registry, the survey tables in memory and a CRM that keeps what it is given.
 *
 *   - every invoice gets one outcome, and the numbers add up; what is settled is not looked at again;
 *   - it is worked through in short steps, keeps its place, and is gone on with after whatever stopped it;
 *   - a customer whose CRM contact has the do-not-survey tag is left out, and so is one the CRM could not say about;
 *   - a customer who could not be looked up is left out of that batch only; when nobody can be looked up it stops,
 *     goes back to the first of them, and the next press goes on from there;
 *   - with the site's own copies it runs from start to end while the billing system is down;
 *   - one batch at a time, one follow-up per customer in it.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-surveys-batch.php
 */

require __DIR__ . '/support/surveys-billing-world.php';
zsv220_load( array( 'db', 'settings', 'budget', 'owed', 'note-reader', 'send-once', 'billing', 'copies', 'sources', 'batch', 'survey-manager', 'dashboard' ) );
ZSV_Billing::$clock   = array( 'ZSV220_Billing', 'now' );
ZSV_Billing::$sleeper = array( 'ZSV220_Billing', 'sleep' );
zsv220_registry();
require $zsv220_root . '/zorderz/inc/class-zdz-core-crypto.php';
require $zsv220_root . '/zorderz/inc/class-zdz-sealed.php';

use ZSV220_Billing as B;
use ZSV220_Owners as Own;

$db = $crm = null;
/** An empty site: $n paid invoices 1001…, newest first, each with its own customer 6001…. */
function site( int $n = 3, array $plan = array() ): void {
	global $db, $crm, $wpdb;
	B::reset( $plan );
	Own::reset();
	ZDZ_Capabilities::flush();
	$GLOBALS['zdz_test_options'] = array( 'zsv_operator_name' => 'Casey Example', 'zsv_batch_size' => 10 );
	unset( $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_filters']['zdz_survey_enrich_invoice'], $GLOBALS['zdz_test_filters']['zdz_survey_billing_fetch_params'] );
	$db  = $wpdb = new ZSV220_DB();
	$crm = new ZSV220_CRM();
	B::$invoices = B::$clients = array();
	for ( $i = 1; $i <= $n; $i++ ) {
		B::$invoices[]            = B::invoice( 1000 + $i, $i, 100 + $i, 0, 6000 + $i );
		B::$clients[ 6000 + $i ] = B::client( 6000 + $i );
	}
}
function manager( string $token = 'test-token' ): ZSV_Survey_Manager { return new ZSV_Survey_Manager( zsv220_client( $token ), $GLOBALS['crm'] ); }
/** One request's step. */
function step( string $id = '', string $token = 'test-token' ): array { return manager( $token )->batch()->step( $id ); }
/** Press and go on until the batch is done or stops; how many requests it took is in $steps. */
function through( ?int &$steps = null, string $token = 'test-token' ): array {
	$steps = 1;
	$a     = step( '', $token );
	while ( empty( $a['error'] ) && ! $a['done'] && $steps < 60 ) {
		$a = step( $a['batch'], $token );
		$steps++;
	}
	return $a;
}
function people(): array { return array_values( array_map( static function ( $r ) { return $r['email']; }, $GLOBALS['db']->rows ) ); }
function last_row(): array { return $GLOBALS['db']->batches ? end( $GLOBALS['db']->batches ) : array(); }
function kept(): ?array { return $GLOBALS['zdz_test_options']['zsv_batch_run'] ?? null; }
/** The invoices kept with it, read as the app reads them. */
function kept_invoices(): array { return (array) json_decode( ZDZ_Core_Crypto::plain( (string) ( $GLOBALS['zdz_test_options']['zsv_batch_run_items'] ?? '' ) ), true ); }
function copies( int $hours_ago = 5, array $ids = array() ): void {
	Own::$why       = 'stale';
	Own::$caught_up = time() - 20 * 3600;
	Own::$invoices  = B::$invoices;
	Own::$contacts  = '';
	Own::$swept     = time() - $hours_ago * 3600;
	foreach ( $ids ?: array_keys( B::$clients ) as $id ) {
		Own::$clients[ $id ] = Own::client( $id, array( 'email' => "copy$id@example.com" ) );
	}
}
$down = static function () { return B::page( 502 ); };
/** Customers that take this long to look up; the list is quick. */
function slow_customers( float $secs ): array {
	return array( static function ( $u, $x ) use ( $secs ) { return B::is_customer( $u ) ? ( B::slow( $secs, 'world' ) )( $u, $x ) : 'world'; } );
}

echo "── a batch, start to end\n";
site( 3 );
B::$invoices[]            = B::invoice( 1010, 9, 500, 500, 6010 );   // still owed
B::$invoices[]            = B::invoice( 1011, 9, 0, 0, 6011 );       // nothing charged
B::$clients[6001]         = B::client( 6001, array( 'fname' => 'Riley', 'lname' => 'Example', 'email' => ' Riley@Example.com ', 'p_city' => 'Northtown', 'mob_phone' => '555-0123' ) );
B::$invoices[0]['fname'] = 'Someone';
$a = step();
ok( $a['done'] && 3 === $a['created'] && 3 === $a['processed'] && 5 === $a['fetched'] && 'billing' === $a['source'] && '' === $a['why'], 'three paid invoices, three follow-ups, in one step', $a );
ok( array( 'riley@example.com', 'customer6002@example.com', 'customer6003@example.com' ) === people(), 'each customer was looked up', people() );
$r = $db->rows[1];
ok( 'Riley' === $r['first_name'] && 'Northtown' === $r['city'] && 'Service' === $r['work_description'] && 101.0 === $r['total_amount'], 'the customer\'s own record goes before what the invoice says', $r );
$row = last_row();
ok( array( 1, 1, 1 ) === array_column( $db->rows, 'batch_id' ) && 1 === $row['id'], 'the follow-ups carry their batch\'s number' );
ok( 5 === $row['total_invoices'] && 3 === $row['leads_created'] && 1 === $row['zero_amount'] && 3 === $row['eligible'] && 0 === $row['lookup_failed'] && 'completed' === $row['status'], 'the batch\'s numbers are on its row', $row );
ok( 5 === array_sum( $a['stats'] ), 'every invoice read has one outcome', $a['stats'] );
ok( null === kept() && ! isset( $GLOBALS['zdz_test_options']['zsv_batch_run_items'] ) && array() === $db->locks, 'nothing is kept once it is done, and the lock is let go' );
ok( 1 === $crm->users && array( 71, 71, 71 ) === array_column( array_column( $crm->created, 'assignee' ), 'id' ), 'who makes the calls is looked up once for the whole batch' );
$notes = array_map( static function ( $l ) { return $l['note'][0]['body']; }, $crm->created );
ok( false !== strpos( $notes[0], 'Riley Example: Service' ) && false !== strpos( $notes[0], 'Phone: 555-0123.' ) && false === strpos( $notes[1], 'Phone' ), 'the CRM lead has the number to call, when there is one', $notes );
B::$asked = array();
$a = step();
ok( $a['done'] && 0 === $a['created'] && 3 === $a['stats']['previously_seen'] && 0 === B::customers_asked(), 'the next batch: those three are settled, and nobody is looked up for them', $a['stats'] );
ok( 'created' === $db->memory[1001] && 'source_disagreement' === $db->memory[1010], 'what is remembered stays as it was' );

echo "── settled, or not\n";
site( 4 );
B::$clients[6001]['email'] = '';
unset( B::$clients[6002] );
$fail_3   = true;
B::$plan = array( static function ( $u ) use ( &$fail_3 ) { return $fail_3 && B::is_customer( $u ) && 6003 === B::customer( $u ) ? B::page( 503 ) : 'world'; } );
$a = through();
ok( 1 === $a['created'] && 2 === $a['stats']['no_email'] && 1 === $a['lookup_failed'] && $a['done'], 'no e-mail, no such customer, one that could not be asked about, one follow-up', $a );
ok( 'no_email' === $db->memory[1001] && 'no_email' === $db->memory[1002] && ! isset( $db->memory[1003] ), 'the billing system\'s own word is remembered; that nobody could ask is not', $db->memory );
ok( 1 === last_row()['lookup_failed'] && 2 === last_row()['no_email'], 'and both are on the batch\'s row' );
$fail_3   = false;
B::$asked = array();
$a = through();
ok( 1 === $a['created'] && 1 === B::customers_asked() && in_array( 'customer6003@example.com', people(), true ), 'the next batch asks about that one customer, and only them', $a );

site( 2 );
B::$invoices[] = B::invoice( 1003, 5, 100, 0, 6001 );             // the first customer again
B::$clients[6002]['email'] = 'customer6001@example.com';           // one address, two customers
$a = through();
ok( 1 === $a['created'] && 1 === $a['stats']['duplicate_customer'] && 1 === $a['stats']['recently_surveyed'], 'one customer with two invoices, and one address under two customers: one follow-up', $a['stats'] );
ok( ! isset( $db->memory[1003] ), 'that a customer was already in this batch says nothing about the invoice' );

site( 3 );
B::$invoices[0]['email'] = 'own@example.com';
$a = through();
ok( 3 === $a['created'] && 2 === B::customers_asked() && 'own@example.com' === people()[0], 'an invoice that carries its customer\'s address needs no lookup' );

site( 3 );
$GLOBALS['zdz_test_options']['zsv_excluded_companies'] = array( 'blake', '@partner.example.com' );
B::$invoices[0] += array( 'fname' => 'Blake', 'lname' => 'Example' );
B::$clients[6002]['email'] = 'office@partner.example.com';
$a = through();
ok( 1 === $a['created'] && 2 === $a['stats']['excluded_company'] && 2 === B::customers_asked(), 'an excluded customer is known by the name on the invoice, and is not looked up; by an address, once they are', array( $a['stats'], B::customers_asked() ) );

echo "── the batch size\n";
site( 5 );
$GLOBALS['zdz_test_options']['zsv_batch_size'] = 2;
$a = through();
ok( $a['done'] && 2 === $a['created'] && 3 === $a['stats']['capacity_cap'] && 2 === B::customers_asked() && 5 === array_sum( $a['stats'] ), 'two follow-ups, and nobody is looked up for the rest', $a );
$a = through();
ok( 2 === $a['created'] && 4 === count( $db->rows ), 'the next batch opens the next two' );

echo "── short steps\n";
site( 7, slow_customers( 3 ) );
$a = step();
ok( ! $a['done'] && 3 === $a['processed'] && 7 === $a['total'], 'lookups of 3 s: no further customer is begun after 8 s', $a );
ok( 'running' === last_row()['status'] && 3 === kept()['at'], 'the batch keeps its place on the site' );
$b = step( $a['batch'] );
ok( 6 === $b['processed'] && $a['batch'] === $b['batch'] && ! $b['resumed'], 'the next request goes on from there', $b );
$c = step( $a['batch'] );
ok( $c['done'] && 7 === $c['created'] && 7 === count( $db->rows ) && 1 === count( array_filter( B::$asked, static function ( $q ) { return ! B::is_customer( $q[0] ); } ) ), 'and the last one finishes; the list was read once' );
site( 2, array( static function ( $u ) { if ( ! B::is_customer( $u ) ) { B::$now += 28; } return 'world'; } ) );
$a = step();
ok( ! $a['done'] && 0 === $a['processed'] && 0 === B::customers_asked(), 'a list that took most of the request: the customers are for the next one', $a );
ok( 2 === step( $a['batch'] )['created'], 'which does them' );
site( 2 );
B::$clients[6001] += array( 'mob_phone' => '555-0100', 'p_street' => '1 Main St, gate code 4821', 'note' => 'x' );
B::$plan = array( static function ( $u ) { if ( B::is_customer( $u ) ) { B::$now += 13; return 1 === B::customers_asked() ? B::page( 502 ) : 'world'; } return 'world'; } );
$a = step();
ok( ! $a['done'] && 0 === $a['processed'] && 0 === count( $db->rows ) && array( 'fname' => 'Sam', 'lname' => 'Example', 'organization' => '', 'email' => 'customer6001@example.com', 'p_city' => 'Springfield', 'mob_phone' => '555-0100' ) === ( kept_invoices()[0]['_customer'] ?? null ), 'a lookup that took 28 s: no CRM lead is begun that late, and what the follow-up needs of the customer is kept', kept_invoices() );
$n = B::customers_asked();
$b = step( $a['batch'] );
ok( 1 <= $b['created'] && 'customer6001@example.com' === people()[0] && $n + 1 === B::customers_asked(), 'the next step opens their follow-up without looking them up again', $b );
site( 1 );
B::$invoices[0] += array( 'address' => '1 Main St', 'code' => '12345' );
B::$invoices[0]['lines'][0] += array( 'unit_cost' => array( 'amount' => '3.00' ) );
B::$invoices[0]['lines'][0]['description'] = str_repeat( 'é', 900 );
B::$takes = 9.0;
$a     = step();
$items = kept_invoices();
ok( ! isset( $items[0]['address'], $items[0]['code'], $items[0]['lines'][0]['unit_cost'] ) && 500 >= strlen( $items[0]['lines'][0]['description'] ) && false !== json_encode( $items ), 'only what a batch reads is kept, long texts cut between two letters', $items );
site( 1 );
B::$invoices[0]['fname']            = 'Riley';
B::$invoices[0]['lines'][0]['name'] = 'Hinges. Gate code 4821';
B::$takes = 9.0;
$a = step();
$k = json_encode( array( $GLOBALS['zdz_test_options']['zsv_batch_run'], $GLOBALS['zdz_test_options']['zsv_batch_run_items'] ) );
ok( false === strpos( $k, 'Riley' ) && false === strpos( $k, '4821' ) && 'Riley' === kept_invoices()[0]['fname'], 'nobody who reads the database can read what is kept' );
$db->rows = array();
$b = step( $a['batch'] );
ok( 1 === $b['created'] && 'Hinges. [gate code sealed]' === $db->rows[1]['work_description'] && false === strpos( (string) json_encode( $crm->created ), '4821' ), 'and a door code goes neither on the follow-up nor to the CRM', $db->rows );
site( 2, slow_customers( 9 ) );
$a = step();
$GLOBALS['zdz_test_options']['zsv_batch_run_items'] = 'x' . $GLOBALS['zdz_test_options']['zsv_batch_run_items'];
ok( 'gone' === step( $a['batch'] )['code'] && null === kept() && 'stopped' === last_row()['status'], 'kept invoices that cannot be read (the site\'s keys changed): said, and dropped' );

echo "── gone on with\n";
site( 5, slow_customers( 5 ) );
$a = step();
$b = step();
ok( 2 === $a['processed'] && $b['resumed'] && $b['batch'] === $a['batch'] && 4 === $b['processed'], 'a press while a batch is waiting goes on with it, on any screen', $b );
ok( 'gone' === ( step( 'feedbeeffeedbeef' )['code'] ?? '' ) && 4 === kept()['at'], 'a page with another batch\'s number is told so, and nothing is touched' );
ok( step( $a['batch'] )['done'], 'the first page can still finish it' );
$x = step( $a['batch'] );
ok( 'gone' === $x['code'] && false !== strpos( $x['error'], 'finished, or started over' ), 'and after that it is over', $x );
site( 5, slow_customers( 5 ) );
$a = step();
$GLOBALS['zdz_test_options']['zsv_batch_run']['touched'] = time() - 3700;
B::$plan = array();
$b = step();
ok( ! $b['resumed'] && $b['batch'] !== $a['batch'] && $b['done'] && 3 === $b['created'] && 2 === $b['stats']['previously_seen'], 'one that was left for over an hour: a new batch, which takes the rest', $b );
ok( 'stopped' === $db->batches[1]['status'] && 2 === $db->batches[1]['leads_created'], 'what the old one did is on its row', $db->batches[1] );
site( 3, array( B::slow( 9, 'world' ) ) );
$a = step();
unset( $GLOBALS['zdz_test_options']['zsv_batch_run_items'] );
ok( 'gone' === step( $a['batch'] )['code'] && null === kept(), 'its invoices are not there any more: said, and dropped' );

echo "── a sweep once a day\n";
site( 3, array( B::slow( 9, 'world' ) ) );
step();
ZSV_Batch::tidy();
ok( null !== kept(), 'a batch that is being worked through is left alone' );
$GLOBALS['zdz_test_options']['zsv_batch_run']['touched'] = time() - 3700;
$db->proc = 'B';
$db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, %d)', $db->lock_asks[0], 0 ) );
$db->proc = 'A';
ZSV_Batch::tidy();
ok( null !== kept(), 'also while somebody holds it' );
$db->locks = array();
ZSV_Batch::tidy();
ok( null === kept() && ! isset( $GLOBALS['zdz_test_options']['zsv_batch_run_items'] ) && 'stopped' === last_row()['status'] && array() === $db->locks, 'one nobody went on with is dropped, its invoices with it' );

echo "── one at a time\n";
site( 3 );
step();
$name = $db->lock_asks[0];
ok( strlen( $name ) <= 64 && 0 === strpos( $name, 'zsv_batch_' ), 'the lock\'s name fits' );
$db->locks = array( $name => 'B' );
$a = step();
ok( 'busy' === $a['code'] && false !== strpos( $a['error'], 'another screen' ) && array( $name => 'B' ) === $db->locks, 'a batch being worked on elsewhere: said, nothing done', $a );
$db->locks     = array();
$db->no_answer = array( 'zsv_batch_' );
ok( 'lock_unavailable' === step()['code'], 'the database does not answer the lock: nothing is done' );
$db->no_answer = array();
site( 1 );
$GLOBALS['zdz_test_filters']['zdz_survey_enrich_invoice'] = static function () { throw new RuntimeException( 'an add-on failed' ); };
try {
	step();
	$threw = false;
} catch ( RuntimeException $e ) {
	$threw = true;
}
ok( $threw && array() === $db->locks, 'whatever happens in a step, the lock is let go' );

echo "── the billing system stops answering halfway, and there is no copy\n";
site( 6 );
$bad      = true;
B::$plan = array( static function ( $u ) use ( &$bad ) { return $bad && B::is_customer( $u ) && B::customer( $u ) >= 6003 ? B::page( 502 ) : 'world'; } );
$a = through();
ok( 'stopped' === $a['code'] && 2 === $a['processed'] && 2 === $a['created'] && 0 === $a['lookup_failed'], 'two in a row fail: it stops, and goes back to the first of them', $a );
ok( 0 === strpos( $a['error'], 'The billing system is not answering customer lookups right now' ) && false !== strpos( $a['error'], 'Looked at 2 of 6 invoices, follow-ups opened: 2. Run batch goes on from there.' ), 'it says why, how far it got, and what a press does', $a['error'] );
ok( ! isset( $db->memory[1003] ) && 2 === kept()['at'] && 'running' === last_row()['status'] && array() === $db->locks, 'nothing is remembered against the customers nobody could ask about' );
$n = count( B::$asked );
$a = step();
ok( 'stopped' === $a['code'] && 1 === count( B::$asked ) - $n && array( 2 ) === array_values( array_unique( array( $a['processed'] ) ) ), 'a press while it is still down: one lookup, and it stops again at the same place', count( B::$asked ) - $n );
$bad = false;
$a = through();
ok( $a['done'] && 6 === $a['created'] && 6 === count( $db->rows ) && 0 === $a['lookup_failed'] && 6 === count( array_unique( people() ) ), 'back again: a press opens the other four, each once', $a );
ok( 1 === count( $db->batches ) && 6 === last_row()['leads_created'], 'and it is still one batch' );

site( 6, array( static function ( $u, $x ) { return B::is_customer( $u ) && B::customer( $u ) >= 6002 ? B::hang( $x ) : 'world'; } ) );
$a = through( $steps );
ok( 'stopped' === $a['code'] && 1 === $a['processed'] && 2 === $steps && B::is_marked(), 'lookups that hang, one to a request: the second request stops it, not the sixth', array( $a['processed'], $steps ) );
site( 3, array( static function ( $u ) { return B::is_customer( $u ) ? B::code( 401 ) : 'world'; } ) );
$a = step();
ok( 'stopped' === $a['code'] && 0 === $a['processed'] && 1 === B::customers_asked() && false !== strpos( $a['error'], 'refused the customer lookups' ), 'refused: it stops at the first', $a );
site( 4, array( static function ( $u ) { return B::is_customer( $u ) && 6002 === B::customer( $u ) ? B::page( 502 ) : 'world'; } ) );
$a = through();
ok( $a['done'] && 3 === $a['created'] && 1 === $a['lookup_failed'], 'one customer who cannot be looked up does not stop the rest', $a );

echo "── the list cannot be read\n";
site( 3, array( $down ) );
$a = step();
ok( 'billing_unavailable' === $a['code'] && false !== strpos( $a['error'], 'having trouble right now' ) && null === kept() && array() === $db->batches && array() === $db->memory_writes && array() === $db->locks, 'a sentence, and nothing was changed', $a );
site( 3 );
$a = step( '', '' );
ok( 'billing_unavailable' === $a['code'] && false !== strpos( $a['error'], 'is not connected' ), 'no billing connection and no copies: said', $a );
site( 3 );
$crm = null;
$a   = step();
ok( 'crm_unavailable' === $a['code'] && array() === B::$asked && array() === $db->lock_asks, 'no CRM: said, before anything is read', $a );

echo "── on the site's own copies, the billing system down from start to end\n";
site( 4, array( $down ) );
copies( 5, array( 6001, 6002, 6004 ) );
$a = through( $steps );
ok( $a['done'] && 3 === $a['created'] && 1 === $a['lookup_failed'] && array( 'copy6001@example.com', 'copy6002@example.com', 'copy6004@example.com' ) === people(), 'the customers the copy holds get their follow-ups; the one it lacks is left out of this batch', $a );
ok( 'copy_stale' === $a['source'] && 'down' === $a['why'] && 'copy' === $a['contacts'] && '' !== $a['as_of'] && ! $a['back'], 'and the answer says where the list came from, how old it is and why', $a );
ok( 3 === count( array_filter( B::$asked, static function ( $q ) { return ! B::is_customer( $q[0] ); } ) ) && 1 === B::customers_asked() && 2 === $steps, 'the list was asked for three times; about customers one lookup, which sees whether the billing system is back', array( B::customers_asked(), $steps ) );
ok( ! isset( $db->memory[1003] ) && false !== strpos( zsv220_log(), 'invoices from the invoice copy as of' ), 'the one left out is not remembered; the log says which list it was' );
$n = count( B::$asked );
$a = step();
ok( $n === count( B::$asked ) && ! $a['done'] && 'copy_stale' === $a['source'], 'the next batch, still down: at once from the copies', $a );
$a = step( $a['batch'] );
ok( $n + 1 === count( B::$asked ) && $a['done'] && 0 === $a['created'] && 1 === $a['lookup_failed'], 'and one lookup sees whether the billing system is back', $a );
B::$plan = array();
B::marked( -5 );
$a = through();
ok( 1 === $a['created'] && 'billing' === $a['source'] && 'customer6003@example.com' === people()[3], 'the billing system is back: the customer left out is found there', $a );

site( 3, array( static function ( $u ) { return B::is_customer( $u ) ? 'world' : B::page( 502 ); } ) );
copies( 40, array( 6001 ) );
$a = through();
ok( $a['done'] && 3 === $a['created'] && 'copy_stale' === $a['source'] && $a['back'] && ! B::is_marked(), 'only the list fails: the next request finds out that customers can be looked up', $a );
site( 3, array( B::slow( 5, 'world' ) ) );
copies( 40, array( 6001 ) );
B::marked( 120 );
$a = through();
ok( 'copy_stale' === $a['source'] && true === $a['back'] && 3 === $a['created'] && ! B::is_marked(), 'the billing system comes back during the batch: noticed, used, and said', $a );
ok( array( 'copy6001@example.com', 'customer6002@example.com', 'customer6003@example.com' ) === people(), 'the copy\'s customer from the copy, the others from the billing system', people() );

site( 3 );
copies( 5 );
$a = through( $steps, '' );
ok( $a['done'] && 3 === $a['created'] && 'not_connected' === $a['why'] && 'not_connected' === $a['lookup_why'] && array() === B::$asked, 'no billing connection at all: the copies are enough', $a );
site( 3, array( $down ) );
copies( 5 );
Own::$contacts = 'tier';
$a = through();
ok( 'stopped' === $a['code'] && 0 === strpos( $a['error'], 'Your account cannot read the site\'s own customer copy' ), 'an account the customer copy refuses, the billing system down: it stops and says who can run it', $a );
Own::$contacts = '';
ZDZ_Capabilities::flush();
$a = through();
ok( $a['done'] && 3 === $a['created'], 'and somebody the copy answers goes on with it' );

echo "── what an add-on may still do\n";
site( 2, array( static function ( $u ) { return B::is_customer( $u ) && 6002 === B::customer( $u ) ? B::page( 502 ) : 'world'; } ) );
$seen = array();
$GLOBALS['zdz_test_filters']['zdz_survey_enrich_invoice'] = static function ( $inv, $raw ) use ( &$seen ) {
	$seen[] = array( $inv['email'], $raw['invoiceid'] );
	if ( 1002 === $inv['invoice_id'] ) {
		$inv['email'] = 'elsewhere@example.com';
	}
	return $inv;
};
$a = through();
ok( array( 'customer6001@example.com', 1001 ) === $seen[0] && 2 === $a['created'] && 'elsewhere@example.com' === people()[1], 'it sees the invoice with its customer, and an address it knows counts when nobody else had one', $seen );
site( 2 );
B::$invoices[1]['create_date'] = gmdate( 'Y-m-d', time() - 300 * 86400 );
copies( 5 );
Own::$why = '';
$GLOBALS['zdz_test_filters']['zdz_survey_billing_fetch_params'] = static function ( $p ) { return array( 'search[date_min]' => '2000-01-01', 'per_page' => 100 ); };
$a = through();
ok( 'billing' === $a['source'] && 2 === $a['fetched'], 'its own list request goes to the billing system, not to the copy', $a );

echo "── the CRM\n";
site( 4 );
$crm->create = static function ( $p ) { static $n = 0; if ( 2 === ++$n ) { throw new RuntimeException( 'the CRM refused' ); } return array( 'id' => 9000 + $n ); };
$a = through();
ok( 3 === $a['created'] && 1 === $a['stats']['create_failed'] && 1 === last_row()['errors'] && 4 === last_row()['eligible'], 'a lead the CRM refuses: counted, the batch goes on', $a );
ok( 'create_failed' === $db->memory[1002], 'and it is not settled' );
$crm->create = null;
ok( 1 === through()['created'], 'the next batch tries that one again' );
site( 3 );
$crm->users_answer = null;
$a = through();
ok( 3 === $a['created'] && 2 === $crm->users && array() === array_filter( array_column( $crm->created, 'assignee' ) ), 'the CRM does not say who makes the calls: asked twice, then the leads are nobody\'s', $crm->users );
site( 3 );
$db->insert_fails = 1;
$a = through();
ok( 2 === $a['created'] && 1 === $a['stats']['create_failed'], 'a follow-up whose row could not be written is not counted as opened', $a );

echo "── a customer who asked not to be surveyed\n";
site( 5 );
$crm->contacts = array(
	'customer6001@example.com' => array( 301 => array( 'Newsletter', ' do not SURVEY ' ) ),
	'customer6002@example.com' => array( 302 => array( 'Newsletter' ), 303 => array( array( 'id' => 9, 'name' => 'Do Not Survey' ) ) ),
	'customer6003@example.com' => array( 304 => array( 'Do Not Survey Again Soon' ) ),
);
$a = through();
ok( 3 === $a['created'] && 2 === $a['stats']['do_not_survey'] && array( 'customer6003@example.com', 'customer6004@example.com', 'customer6005@example.com' ) === people(), 'the tag on their CRM contact keeps them out, on any contact with that address, however it is written; another tag does not', array( $a['stats'], people() ) );
ok( 3 === count( $crm->created ) && 2 === last_row()['do_not_survey'] && 5 === array_sum( $a['stats'] ), 'no lead is opened for them, and the batch\'s row counts them', last_row() );
$crm->contacts = array();
ok( 2 === through()['created'], 'it is not settled: with the tag gone the next batch takes them' );
site( 2 );
$GLOBALS['zdz_test_options']['zsv_do_not_survey_tag'] = ' ';
ok( 2 === through()['created'] && array() === preg_grep( '/^contact /', $crm->asked ), 'a business with no such tag: nobody\'s contact is read; the lead still finds the one it goes on', $crm->asked );
site( 3 );
$crm->on_ask = static function ( $q ) { return 'search customer6002@example.com' === $q ? null : 'world'; };
$a = through();
ok( 2 === $a['created'] && 1 === $a['stats']['create_failed'] && ! in_array( 'customer6002@example.com', people(), true ), 'the CRM could not say: nobody is surveyed on a guess', $a['stats'] );
$crm->on_ask = null;
ok( 1 === through()['created'] && in_array( 'customer6002@example.com', people(), true ), 'and the next batch asks again' );
site( 1 );
$crm->contacts = array( 'customer6001@example.com' => array( 301 => array(), 302 => array() ) );
$crm->on_ask   = static function ( $q ) { if ( 'contact 302' === $q ) { throw new RuntimeException( 'the CRM hung up' ); } return 'world'; };
ok( 1 === through()['stats']['create_failed'] && array() === $db->rows, 'one of their contacts could not be read: the same' );
site( 6 );
$crm->on_ask = static function () { return null; };
$a = through();
ok( 6 === $a['stats']['create_failed'] && 3 === count( $crm->asked ) && $a['done'], 'a CRM that does not answer is left alone after three', $crm->asked );
unset( $GLOBALS['zdz_test_options']['zdz_breaker_surveys_crm_until'], $GLOBALS['zdz_test_options']['zdz_breaker_surveys_crm_fails'] );
site( 2 );
$crm->on_ask = static function ( $q ) { return 0 === strpos( $q, 'search' ) ? array( 'contacts' => array(), 'accounts' => array( array( 'id' => 301, 'entityType' => 'Accounts' ) ) ) : null; };
ok( 2 === through()['created'], 'an account is not a contact' );
site( 1 );
$crm->on_ask = static function () { B::$now += 30; return 'world'; };
$a = step();
$k = kept_invoices();
$b = step( $a['batch'] );
ok( ! $a['done'] && 0 === $a['processed'] && 1 === ( $k[0]['_cleared'] ?? 0 ) && $b['done'] && 1 === $b['created'] && 1 === count( $crm->asked ) && 1 === B::customers_asked(), 'a slow CRM: the next step opens the follow-up without asking again', array( $a, $b, $crm->asked ) );

site( 3 );
foreach ( array( 6001 => 'excluded', 6002 => 'satisfied' ) as $id => $status ) {
	$db->rows[ 90 + $id ] = array( 'id' => 90 + $id, 'batch_id' => 1, 'email' => "customer$id@example.com", 'operator_status' => $status, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 500 * 86400 ) );
}
$a = through();
ok( 2 === $a['created'] && 1 === $a['stats']['recently_surveyed'] && array() === preg_grep( '/6001/', $crm->asked ), 'somebody excluded by a person stays out, however long ago; somebody surveyed longer ago than the cooldown is asked again', array( $a['stats'], $crm->asked ) );
site( 2 );
$db->broken = array( 'FROM wp_zdz_survey_leads WHERE email IN (' );
$a = through();
ok( 0 === $a['created'] && 2 === $a['stats']['create_failed'] && empty( $a['stats']['recently_surveyed'] ), 'the follow-ups cannot be read: nobody is surveyed twice on a guess, and nobody is said to have been surveyed', $a['stats'] );
$db->broken = array();
ok( 2 === through()['created'], 'and the next batch looks again' );

echo "── on a follow-up already, by the site's own list\n";
$ago = static function ( int $days ): string { return gmdate( 'Y-m-d H:i:s', time() - $days * 86400 ); };
site( 4 );
$db->rows[91] = array( 'id' => 91, 'batch_id' => 1, 'email' => 'Customer6001@example.com', 'operator_status' => 'satisfied', 'created_at' => $ago( 500 ), 'email_sent_at' => $ago( 300 ), 'email_send_log' => null );
$db->rows[92] = array( 'id' => 92, 'batch_id' => 1, 'email' => 'customer6002@example.com', 'operator_status' => 'satisfied', 'created_at' => $ago( 500 ), 'email_sent_at' => $ago( 400 ), 'email_send_log' => null );
$db->rows[93] = array( 'id' => 93, 'batch_id' => 1, 'email' => 'customer6003@example.com', 'operator_status' => 'satisfied', 'created_at' => $ago( 500 ), 'email_sent_at' => null, 'email_send_log' => null );
$GLOBALS['zdz_test_options']['zsv_emailed_unrecorded'] = array( 93 => $ago( 20 ) );
$a = through();
ok( 2 === $a['created'] && 2 === $a['stats']['recently_surveyed'] && in_array( 'customer6002@example.com', people(), true ), 'a year counts from the email too, one that only the remembered list knows of among them; after a year they are asked again', $a['stats'] );
ok( array() === preg_grep( '/customer600[13]/', $crm->asked ), 'and the CRM is not asked about them', $crm->asked );
unset( $GLOBALS['zdz_test_options']['zsv_emailed_unrecorded'] );
site( 2 );
$db->rows[91] = array( 'id' => 91, 'batch_id' => 1, 'email' => 'customer6001@example.com', 'operator_status' => 'not_contacted', 'created_at' => $ago( 30 ), 'email_sent_at' => null, 'email_send_log' => null );
$crm->on_ask  = static function () { return null; };
$a = through();
ok( 0 === $a['created'] && 1 === $a['stats']['recently_surveyed'] && 1 === $a['stats']['create_failed'], 'while the CRM does not answer, somebody on a follow-up of the last year gets no second one', $a['stats'] );

echo "── the newest job is the one asked about\n";
$jobs = static function ( array $days ): void {   // invoices of customer 6001, by how many days ago; and one of somebody else
	B::$invoices = array();
	foreach ( $days as $no => $d ) {
		B::$invoices[] = B::invoice( $no, $d, 100, 0, 6001, array( 'lines' => array( array( 'name' => 'Job of day ' . $d ) ) ) );
	}
	B::$invoices[] = B::invoice( 1090, 40, 100, 0, 6002 );
};
$about = static function () { return array_column( array_filter( $GLOBALS['db']->rows, static function ( $r ) { return 'customer6001@example.com' === $r['email']; } ), 'work_description' ); };
foreach ( array( 'on' => 10, 'off' => 1 ) as $what => $size ) {   // with room for everybody, and with room for one (then the batch chooses)
	site( 2 );
	$jobs( array( 1011 => 60, 1012 => 3, 1013 => 25 ) );
	update_option( 'zsv_batch_size', $size );
	$a = through();
	ok( array( 'Job of day 3' ) === array_values( $about() ), 'whatever order the list has', array( $about(), $a['stats'] ) );
}
delete_option( 'zsv_batch_size' );
$t = static function ( int $c, string $day, int $p ): array { return array( 'customerid' => $c, 'create_date' => $day, '_t' => array( 's' => 'ae', 't' => '', 'k' => '', 'p' => $p ) ); };
$x = ZSV_Batch::newest_first( array( $t( 1, '2026-02-01', 2 ), $t( 2, '2026-01-01', 0 ), $t( 0, '2026-01-01', 0 ), $t( 1, '2026-03-01', 0 ), $t( 0, '2026-04-01', 0 ) ) );
ok( array( '2026-03-01', '2026-01-01', '2026-01-01', '2026-02-01', '2026-04-01' ) === array_column( $x, 'create_date' ), 'only the places of one customer change; an invoice without a customer keeps its own', $x );
$x = ZSV_Batch::by_their_newest( $x );
ok( 2 === $x[0]['_t']['p'] && 'ae' === $x[0]['_t']['s'] && ZSV_Choice::next( array( 3, 1, 0 ), 0, $x, array() ) === 2, 'a larger older job still counts for the customer, and the newest is what they are asked about', $x );

echo "── for a caller with no page behind it\n";
site( 7, array( B::slow( 3, 'world' ) ) );
$r = manager()->run_batch();
ok( 7 === $r['created'] && 7 === $r['fetched'] && true === $r['done'] && ! isset( $r['error'], $r['dispositions']['created'] ), 'run_batch() takes every step itself', $r );
site( 7, array( B::slow( 14, 'world' ) ) );
$t0 = B::$now;
$r  = manager()->run_batch();
ok( false === $r['done'] && $r['created'] >= 2 && B::$now - $t0 < 60 && null !== kept(), 'no further step after 40 s; the batch waits', array( $r, B::$now - $t0 ) );
ok( manager()->run_batch()['created'] > $r['created'], 'and the next call goes on with it' );
site( 3, array( $down ) );
$r = manager()->run_batch();
ok( 'billing_unavailable' === $r['error'] && false !== strpos( $r['message'], 'having trouble' ) && 0 === $r['fetched'], 'it fails loudly, never as an empty batch', $r );
site( 2 );
manager()->run_batch( 1 );
ok( 1 === count( $db->rows ), 'its own limit counts' );

echo "── the request itself\n";
class ZSV220_Answer extends Exception {
	public $good;
	public $data;
	public function __construct( bool $good, $data ) { parent::__construct( 'answered' ); $this->good = $good; $this->data = $data; }
}
define( 'ZSV_NONCE', 'zsv_nonce' );
function check_ajax_referer( $action, $field ) { if ( 'zsv_nonce' !== $action || 'good' !== ( $_POST[ $field ] ?? '' ) ) { throw new ZSV220_Answer( false, 'nonce' ); } }
function wp_send_json_success( $d = null ) { throw new ZSV220_Answer( true, $d ); }
function wp_send_json_error( $d = null ) { throw new ZSV220_Answer( false, $d ); }
require $zsv220_root . '/zorderz/inc/class-zdz-core-nutshell.php';
function press( array $post = array() ): ZSV220_Answer {
	$_POST = $post + array( 'nonce' => 'good' );
	try {
		ZSV_Dashboard::ajax_run_batch();
	} catch ( ZSV220_Answer $a ) {
		return $a;
	}
	return new ZSV220_Answer( false, 'no answer' );
}
site( 5, slow_customers( 5 ) );
$GLOBALS['zsv210_usage'] = $GLOBALS['zsv220_rpc'] = array();
$a = press( array( 'nonce' => 'bad' ) );
ok( ! $a->good && 'nonce' === $a->data, 'a request without the page\'s own nonce is refused' );
$GLOBALS['zdz_test_user_roles'][52] = array( 'zdz_sales' );
$a = press();
ok( ! $a->good && 'Unauthorized' === $a->data && array() === B::$asked && array() === $db->lock_asks, 'so is somebody who may not see survey customers, before anything is read' );
$GLOBALS['zdz_test_user_roles'][52] = array( 'administrator' );
$a = press();
ok( $a->good && ! $a->data['done'] && 2 === $a->data['created'], 'an administrator: the first step', $a->data );
ok( array() === $GLOBALS['zsv210_usage'], 'not counted while it runs' );
$b = press( array( 'batch' => $a->data['batch'] ) );
$c = press( array( 'batch' => $a->data['batch'] ) );
ok( 4 === $b->data['processed'] && $c->data['done'] && 5 === $c->data['created'] && array( array( 'survey_batch_created', 0 ) ) === $GLOBALS['zsv210_usage'], 'the page sends the batch back until it is done, and it is counted once', array( $c->data, $GLOBALS['zsv210_usage'] ) );
ok( array( 'searchByEmail' => 5, 'findUsers' => 1, 'newContact' => 5, 'newLead' => 5 ) === array_count_values( $GLOBALS['zsv220_rpc'] ), 'five leads in the CRM, each on a contact, and the address asked about once', $GLOBALS['zsv220_rpc'] );
$d = press( array( 'batch' => $a->data['batch'] ) );
ok( ! $d->good && is_string( $d->data ) && false !== strpos( $d->data, 'finished, or started over' ), 'an error is a sentence', $d->data );
$d = press();
ok( $d->good && $d->data['done'] && 0 === $d->data['created'] && 1 === count( $GLOBALS['zsv210_usage'] ), 'a batch that opened nothing is not counted', $d->data );
ZDZ_Core_Settings::$crm = '';
$d = press();
ok( ! $d->good && false !== strpos( $d->data, 'The CRM is not connected' ), 'no CRM: a sentence', $d->data );
ZDZ_Core_Settings::$crm   = 'test-key';
ZDZ_Core_Settings::$token = '';
$d = press();
ok( ! $d->good && false !== strpos( $d->data, 'The billing system is not connected' ), 'no billing connection: a sentence', $d->data );

ok( array() === $db->unknown, 'and every question to the database was one this test knows', array_values( array_unique( $db->unknown ) ) );

zsv220_done();
