<?php
/**
 * An estimate made in Estimates, its lead in the CRM, and what is said on that lead afterwards, each through the app's own
 * classes and the platform's own CRM client, down to the HTTP request:
 *
 *   1. the save itself (ZEST_Dashboard::create_core()) asks the CRM nothing, whether the leads are switched on or not
 *   2. switched off: no lead, and every other note about the estimate says so without a failure
 *   3. switched on: one lead, its id on the estimate's row; then a follow-up's note, a change's note, added measurements and
 *      the rows read from a photo each find it
 *   4. a lead that waits in the CRM becomes an estimate without prices, for somebody, once
 *   5. the photos an estimate was read from stay with it, and measurements are added by photo
 *   6. the CRM's failures are logged by the call's name and a code, never by its words
 *
 * Standalone (its own PHP process): it loads the app's dashboard and answers WordPress' HTTP requests itself, which the
 * in-process unit tests must not. Nothing leaves this process. Run: php tests/unit/test-estimate-lead.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );
require __DIR__ . '/../bootstrap-unit.php';
$zdz_log = tempnam( sys_get_temp_dir(), 'lead' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $zdz_log );
class_alias( 'stdClass', 'PHPUnit\Framework\TestCase' );   // the shared set-up is written as a test's

/* ── WordPress' HTTP requests and its cron ────────────────────────────────── */

/** The CRM's address: JSON-RPC over the CRM in memory. */
final class ZDZ_Test_CrmLine {
	/** @var ZDZ_Test_DeskOld_Crm */
	public static $crm;
	/** @var array[] [ address, method, params ] of every request */
	public static $sent = array();

	public static function answer( string $url, array $args ) {
		$in           = json_decode( (string) $args['body'], true );
		self::$sent[] = array( $url, $in['method'], $in['params'] );
		$r            = self::$crm->rpc_outcome( $in['method'], $in['params'], (int) $args['timeout'] );
		if ( 0 === $r['code'] ) {
			return new WP_Error( 'http_request_failed', 'Operation timed out for Morgan Example' );
		}
		$says = '' !== $r['error'] ? array( 'error' => array( 'code' => -32000, 'message' => $r['error'], 'data' => $in['params'] ) ) : array( 'result' => $r['result'] );
		return array( 'response' => array( 'code' => $r['code'] ), 'body' => json_encode( array( 'jsonrpc' => '2.0', 'id' => $in['id'] ) + $says ) );
	}

	public static function methods(): array {
		return array_column( self::$sent, 1 );
	}
}
function wp_remote_post( $url, $args = array() ) { return ZDZ_Test_CrmLine::answer( (string) $url, (array) $args ); }

$zdz_cron = array();   // [ hook, args, time ]
function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['zdz_cron'][] = array( $hook, $args, $at ); return true; }
function wp_schedule_event( $at, $every, $hook, $args = array() ) { return wp_schedule_single_event( $at, $hook, $args ); }
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['zdz_cron'] as $e ) {
		if ( $hook === $e[0] && $args === $e[1] ) {
			return $e[2];
		}
	}
	return false;
}
function wp_unschedule_event( $at, $hook, $args = array() ) {
	$GLOBALS['zdz_cron'] = array_values( array_filter( $GLOBALS['zdz_cron'], static function ( $e ) use ( $at, $hook, $args ) { return array( $hook, $args, $at ) !== $e; } ) );
	return true;
}
function wp_unschedule_hook( $hook ) {
	$GLOBALS['zdz_cron'] = array_values( array_filter( $GLOBALS['zdz_cron'], static function ( $e ) use ( $hook ) { return $hook !== $e[0]; } ) );
	return 1;
}
function wp_clear_scheduled_hook( $hook ) { return wp_unschedule_hook( $hook ); }

/** The events of this hook run now, as cron would; what they set in turn stays for the next time. How many there were. */
function cron_comes( string $hook, callable $run ): int {
	$due = array_values( array_filter( $GLOBALS['zdz_cron'], static function ( $e ) use ( $hook ) { return $hook === $e[0]; } ) );
	wp_unschedule_hook( $hook );
	foreach ( $due as $e ) {
		$run( ...$e[1] );
	}
	return count( $due );
}

/* ── the billing system, connected or not ─────────────────────────────────── */

final class ZDZ_Core_FreshBooks {
	public static $on = false;
	/** @var ZDZ_Test_EstBook_Billing */
	public static $books;
	public function is_configured(): bool { return self::$on; }
	/** One request of the adapter a new estimate is made with: it knows no customer yet, and takes what it is sent. */
	public function account(): string { return 'acc1'; }
	public function exchange( string $method, string $path, array $query = array(), ?array $data = null, int $timeout = 30, bool $v = true ): array {
		$say = static function ( array $result ) { return array( 'stage' => 'answered', 'code' => 200, 'body' => json_encode( array( 'response' => array( 'result' => $result ) ) ), 'reason' => '' ); };
		if ( false !== strpos( $path, '/users/clients' ) ) {
			return $say( 'POST' === $method ? array( 'client' => array( 'id' => 77 ) ) : array( 'clients' => array(), 'pages' => 1 ) );
		}
		$est   = $data['estimate'];
		$n     = 1042 + count( self::$books->docs['estimate'] );
		$lines = array_map( static function ( $l ) { return array( $l['name'], $l['description'], $l['qty'], (float) $l['unit_cost']['amount'] ); }, $est['lines'] );
		self::$books->add( 'estimate', 900 + $n, (string) $n, $lines, array( 'amount' => array( 'amount' => '240.09', 'code' => 'USD' ), 'customerid' => $est['customerid'], 'po_number' => $est['po_number'] ) );
		return $say( array( 'estimate' => self::$books->docs['estimate'][ (string) ( 900 + $n ) ] ) );
	}
}

require __DIR__ . '/support/estimate-book-stubs.php';
require __DIR__ . '/support/desk-lead-stubs.php';
$zdz_root = dirname( __DIR__, 2 );
require $zdz_root . '/zorderz/inc/class-zdz-core-nutshell.php';
foreach ( array( 'poe-client', 'router-client', 'engine', 'followup-ajax', 'rows-note', 'dashboard', 'measurements-add', 'lead-queue' ) as $zdz_f ) {
	require_once $zdz_root . '/zorderz-apps/apps/estimate/includes/' . ( 'poe-client' === $zdz_f ? 'interface-zest-ai-provider.php' : 'class-zest-' . $zdz_f . '.php' );
	if ( 'poe-client' === $zdz_f ) {
		require_once $zdz_root . '/zorderz-apps/apps/estimate/includes/class-zest-poe-client.php';
	}
}

/* ── the checks ───────────────────────────────────────────────────────────── */

require_once $zdz_root . '/zorderz-apps/apps/estimate/includes/interface-zest-desk-billing.php';
require_once $zdz_root . '/zorderz-apps/apps/estimate/includes/class-zest-desk-billing-freshbooks.php';
ZEST_FreshBooks::$books = static function () { return new ZEST_Desk_Billing_FreshBooks( new ZDZ_Core_FreshBooks() ); };
$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want ) . "\n     got      " . json_encode( $got );
	}
}
function has( string $needle, string $hay, string $what, bool $want = true ): void { is_same( $want, false !== strpos( $hay, $needle ), $what . ' [' . $needle . ']' ); }

/** The site the tests of a lead start from: seven people, the app's own tables, a CRM in memory. */
$site = new class() extends ZDZ_Test_DeskOld_LeadCase {
	public function start(): void {
		$this->setUp();
		$made = new ReflectionMethod( 'ZDZ_Test_DeskOld_Case', 'create_of' );
		$made->setAccessible( true );
		$this->db->table( $made->invoke( null, 'zorderz-apps/apps/estimate/includes/class-zest-db.php', '{$changes}', 'wp_zest_line_changes' ) );
		ZEST_Nutshell::$test_client = null;   // the platform's own client, over the requests above
		ZEST_Desk_Lead::$cron       = null;   // and WordPress' own cron
		ZEST_Desk_Lead::$billing    = null;
		ZDZ_Test_CrmLine::$crm      = $this->crm;
		ZDZ_Core_FreshBooks::$books = new ZDZ_Test_EstBook_Billing();
		$GLOBALS['zdz_test_options'] += array( 'zdz_core_ns_email' => 'api@example.com', 'zdz_core_ns_api_key' => 'example-key', 'zest_change_notes_mode' => 'on' );
		$this->catalog( array( 'sample-widget' => 'Widget' ) );
	}
	public function db(): ZDZ_Test_DeskOld_DB { return $this->db; }
	public function crm(): ZDZ_Test_DeskOld_Crm { return $this->crm; }
	public function switched( bool $on, array $names = array() ): void { $this->wants( false, array( 'estimates' => $on ? 1 : 0 ) + $names ); }
	/** The worker at each of these moments, by its own cron event. */
	public function works( int ...$after ): void {
		foreach ( $after as $s ) {
			$this->passes( $s );
			cron_comes( ZEST_Desk_Lead::HOOK, array( 'ZEST_Desk_Lead', 'tick' ) );
		}
	}
	public function row( int $id ): array { return (array) $this->db->one( 'wp_zest_estimates', 'id', $id ); }
	public function markers(): int { return (int) $this->db->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'zest_desk_lead_%'" ); }
};
$site->start();
const ALEX = 81;   // sales, AA

/** An estimate made in the app: what create_core() answered. */
function make( string $customer = 'Morgan Example', string $email = 'morgan@example.com' ): array {
	return ZEST_Dashboard::create_core( array(
		'customer'   => array( 'name' => $customer, 'email' => $email, 'phone' => '555-555-0101', 'street' => '1 First Street', 'city' => 'Springfield', 'state' => 'ST', 'zip' => '00001' ),
		'line_items' => array(
			array( 'description' => 'Location', 'sub_description' => 'Springfield - (AA)', 'unit_price' => 0, 'quantity' => 1 ),
			array( 'description' => 'Widget', 'sub_description' => 'Blue', 'unit_price' => 111, 'quantity' => 2, 'measurements' => '12 x 24' ),
		),
	), ALEX );
}

/** A follow-up of this estimate was answered; its note goes to the CRM from cron. Where the follow-up says it got to. */
function follow_up( int $estimate, string $words ): string {
	$id = ZEST_Followup::ask( array( 'estimate_id' => $estimate, 'sent_by' => 85, 'sent_to' => ALEX ) );
	ZEST_Followup::queue_note( $id, $words );
	ZEST_Followup_Ajax::cron_crm_note( $id );
	return (string) ZEST_Followup::get( $id )['crm_state'];
}

/** A count changed on the billing document, saved in the app; its note goes from cron. Where the change says it got to. */
function change( string $billing_id, string $batch, string $to ): int {
	global $wpdb;
	$doc = ZDZ_Core_FreshBooks::$books->docs['estimate'][ $billing_id ];
	$r   = ZEST_Billing_View::save( 'estimate', $billing_id, ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] ), $batch, '', array( array( 'type' => 'qty', 'line' => 1, 'to' => $to ) ), ALEX );
	is_same( true, $r[0], 'the change was saved: ' . json_encode( $r[1] ) );
	cron_comes( ZEST_Change_Note::CRON, array( 'ZEST_Change_Note', 'run' ) );
	return (int) $wpdb->get_var( "SELECT crm_lead FROM wp_zest_line_changes WHERE batch = '{$batch}'" );
}

/** "Add measurements": the preview, then the same words applied. [ ok, answer ] */
function measure( int $estimate, string $words ): array {
	$ask = array( 'id' => (string) $estimate, 'text' => $words );
	$see = zdz_test_estbook_ajax( array( 'ZEST_Measurements_Add', 'ajax' ), ALEX, $ask + array( 'step' => 'preview' ) );
	is_same( true, $see[0] ?? null, 'the block is shown first: ' . json_encode( $see[1] ?? null ) );
	return zdz_test_estbook_ajax( array( 'ZEST_Measurements_Add', 'ajax' ), ALEX, $ask + array( 'step' => 'apply', 'token' => $see[1]['token'] ?? '' ) );
}

/** An update that read these rows from a photo, confirmed. */
function update_with_rows( int $estimate, array $rows ): array {
	$row  = $GLOBALS['site']->row( $estimate );
	$doc  = array( 'customer' => array( 'name' => $row['customer_name'], 'email' => $row['customer_email'] ), 'line_items' => json_decode( $row['items_json'], true ), 'notes' => $row['notes'], 'reference' => $row['reference'], 'measurement_rows' => $rows );
	$hash = new ReflectionMethod( 'ZEST_Dashboard', 'canonical_doc_hash' );
	$hash->setAccessible( true );
	return ZEST_Dashboard::commit_update( array( 'estimate_number' => $row['billing_doc_num'], 'estimate_id' => $estimate, 'confirm_hash' => $hash->invoke( null, $doc ), 'doc' => $doc, 'image_urls' => array() ), ALEX );
}

/* 1 and 2. switched off, as every site is after the update */

$site->switched( false );
$off = make();
is_same( array( true, 'EST-0001', true ), array( $off['ok'], $off['number'], $off['local'] ), 'off: the estimate is saved' );
is_same( array( array(), array(), 0 ), array( ZDZ_Test_CrmLine::$sent, $zdz_cron, $site->markers() ), 'off: nothing is sent, nothing waits' );
is_same( 'none', follow_up( $off['row_id'], 'A call.' ), 'off: a follow-up keeps its words in the app' );
$no = measure( $off['row_id'], '2 widget' );
is_same( array( false, 'choose' ), array( $no[0], $no[1]['code'] ?? '' ), 'off: added measurements ask on which lead, for none names the estimate' );
is_same( array( 'searchByEmail', 'searchContacts', 'searchLeads' ), ZDZ_Test_CrmLine::methods(), 'off: for that the CRM is only looked at' );
ZDZ_Test_CrmLine::$sent = array();
is_same( true, update_with_rows( $off['row_id'], array( 'Kitchen 24 x 36' ) )['ok'], 'off: an update is saved' );
is_same( array( array(), 0 ), array( ZDZ_Test_CrmLine::$sent, cron_comes( ZEST_Rows_Note::CRON, array( 'ZEST_Rows_Note', 'run' ) ) ), 'off: and its rows wait for nothing' );
$site->works( 60, 86400 );
is_same( array(), ZDZ_Test_CrmLine::$sent, 'off: still nothing' );

/* 3. switched on */

$site->switched( true, array( 'number_field' => 'Estimate Number' ) );
$site->works( 60 );
is_same( array(), ZDZ_Test_CrmLine::$sent, 'on: an estimate from before gets none' );
ZDZ_Core_FreshBooks::$on = true;
ZEST_Billing_Doc::$account   = 'acc1';
ZEST_Billing_Doc::$transport = ZDZ_Core_FreshBooks::$books;
$on = make();
is_same( array( true, '1042', '1942' ), array( $on['ok'], $on['number'], $on['id'] ), 'on: the estimate is saved in the billing system' );
is_same( array(), ZDZ_Test_CrmLine::$sent, 'on: the save asked the CRM nothing' );
is_same( 'queued', follow_up( $on['row_id'], 'A call before the lead is there.' ), 'on: a follow-up waits for the lead' );
$soon = measure( $on['row_id'], '2 widget' );
is_same( array( false, 'lead_waits' ), array( $soon[0], $soon[1]['code'] ?? '' ), 'on: added measurements say that it is still being made' );
is_same( ZEST_Change_Note::REFUSED, change( '1942', str_repeat( 'a', 32 ), '3' ), 'on: a change waits for it too (tried again, never "no lead")' );

ZDZ_Test_CrmLine::$sent = array();
$site->works( 30, 60 );
$crm  = $site->crm();
$lead = (int) array_key_first( $crm->leads );
$row  = $site->row( $on['row_id'] );
is_same( array( 1, (string) $lead, (string) array_key_first( $crm->contacts ) ), array( count( $crm->leads ), $row['crm_lead_id'], $row['crm_contact_id'] ), 'one lead, and the row knows it' );
is_same( array( 'searchByEmail', 'newContact', 'newLead', 'newNote' ), ZDZ_Test_CrmLine::methods(), 'four requests' );
is_same( array( 'https://app.nutshell.com/api/v1/json' ), array_values( array_unique( array_column( ZDZ_Test_CrmLine::$sent, 0 ) ) ), 'all to the CRM' );
is_same( array( 'lead' ), array_keys( ZDZ_Test_CrmLine::$sent[2][2] ), 'the lead is sent in its envelope' );
is_same( array( array( 'amount' => 240.09, 'currency' => 'USD' ), array( 'Estimate Number' => '1042' ) ), array( $crm->leads[ $lead ]['value'], $crm->leads[ $lead ]['customFields'] ), 'the billing system\'s total, and its number' );
has( "1. Widget - Blue [12 x 24] \u{00D7} 3", $crm->notes( $lead )[0], 'what was measured is on the lead, the count as it stands by then' );

$at = count( $crm->notes( $lead ) );
cron_comes( ZEST_Followup_Ajax::CRON, array( 'ZEST_Followup_Ajax', 'cron_crm_note' ) );
is_same( array( $at + 1, 'A call before the lead is there.' ), array( count( $crm->notes( $lead ) ), $crm->notes( $lead )[ $at ] ), 'the follow-up that waited reached it' );
is_same( 'posted', follow_up( $on['row_id'], 'Another call.' ), 'a follow-up made now goes on it' );
is_same( 'Another call.', $crm->notes( $lead )[ $at + 1 ], 'word for word' );

cron_comes( ZEST_Change_Note::CRON, array( 'ZEST_Change_Note', 'run' ) );
is_same( $lead, (int) $site->db()->get_var( "SELECT crm_lead FROM wp_zest_line_changes WHERE batch = '" . str_repeat( 'a', 32 ) . "'" ), 'the change that waited reached it' );
has( 'Line 2 (Widget): quantity 2 to 3', $crm->notes( $lead )[ $at + 2 ], 'the change is told' );
is_same( $lead, change( '1942', str_repeat( 'b', 32 ), '4' ), 'a change saved now goes on it' );

$yes = measure( $on['row_id'], '2 widget' );
is_same( array( true, true ), array( $yes[0], $yes[1]['added'] ?? null ), 'added measurements find it: ' . json_encode( $yes[1] ) );
has( 'MEASUREMENTS ADDED', end( $crm->leads[ $lead ]['notes'] )['body'], 'and the block is on it' );

$have = count( $crm->notes( $lead ) );
is_same( true, update_with_rows( $on['row_id'], array( 'Kitchen 24 x 36', 'Bath 12 x 24' ) )['ok'], 'an update with rows from a photo is saved' );
is_same( $have, count( $crm->notes( $lead ) ), 'and does not wait for the CRM' );
is_same( 1, cron_comes( ZEST_Rows_Note::CRON, array( 'ZEST_Rows_Note', 'run' ) ), 'its rows wait in cron' );
is_same( array( $have + 1, 1 ), array( count( $crm->notes( $lead ) ), count( $crm->leads ) ), 'one note, no lead' );
has( "\u{2022} Kitchen 24 x 36\n\u{2022} Bath 12 x 24", end( $crm->leads[ $lead ]['notes'] )['body'], 'the rows are on it' );
is_same( 1, count( array_keys( array_column( ZDZ_Test_CrmLine::$sent, 1 ), 'newLead', true ) ), 'one lead was asked for in all this' );

// rows whose cron event was lost are taken up again, and nothing is kept longer than a week
update_with_rows( $on['row_id'], array( 'Hall 18 x 40' ) );
$key = array_values( preg_grep( '/^zest_rows_note_/', array_keys( $GLOBALS['zdz_test_options'] ) ) )[0];
$site->db()->insert( 'wp_options', array( 'option_name' => $key, 'option_value' => '', 'autoload' => 'no' ) );   // the same row, for the statement that looks for it
ZEST_Rows_Note::sweep();
is_same( 1, count( array_filter( $zdz_cron, static function ( $e ) { return ZEST_Rows_Note::CRON === $e[0]; } ) ), 'one that has its event gets no second' );
ZEST_Rows_Note::unschedule();
is_same( 0, cron_comes( ZEST_Rows_Note::CRON, static function () {} ), 'switched off, the app leaves nothing in cron' );
ZEST_Rows_Note::sweep();
is_same( 1, cron_comes( ZEST_Rows_Note::CRON, static function () {} ), 'a lost event is set again' );
$GLOBALS['zdz_test_options'][ $key ]['at'] -= 8 * 86400;
ZEST_Rows_Note::sweep();
is_same( array( false, 0 ), array( isset( $GLOBALS['zdz_test_options'][ $key ] ), cron_comes( ZEST_Rows_Note::CRON, static function () {} ) ), 'and after a week it goes' );

// one without a billing system, its number this site's own, whose customer has no email address
ZDZ_Core_FreshBooks::$on = false;
$local = ZEST_Dashboard::create_core( array( 'customer' => array( 'name' => 'Riley Example', 'phone' => '555-555-0102', 'city' => 'Northtown' ), 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => 50, 'quantity' => 1 ) ) ), 85 );
is_same( array( true, 'EST-0003' ), array( $local['ok'], $local['number'] ), 'without a billing system: saved here (' . ( $local['error'] ?? '' ) . ')' );
$site->works( 30, 60 );
is_same( 2, count( $crm->leads ), 'and it has its own lead' );
is_same( 'posted', follow_up( $local['row_id'], 'A call.' ), 'which a follow-up finds by its number' );

/* 4. an estimate from a lead that waits in the CRM */

/** The CRM as the list of open leads needs it: it finds them without a contact, and keeps every field that is changed. */
final class ZDZ_Test_CrmQueue {
	public $in;
	public $plans = array();
	public function __construct( ZDZ_Test_DeskOld_Crm $in ) { $this->in = $in; }
	public function rpc_outcome( string $method, array $params = array(), int $timeout = 30 ): array {
		$say = static function ( array $r ) { return array( 'ok' => true, 'result' => $r, 'code' => 200, 'error' => '' ); };
		if ( 'findLeads' === $method && ! isset( $params['query']['contactId'] ) && ! $this->in->dead ) {
			return $say( array_values( array_filter( array_reverse( $this->in->leads ), static function ( $l ) { return 0 === ( $l['status'] ?? 0 ); } ) ) );
		}
		if ( 'findActivities' === $method ) {
			return $say( $this->plans );
		}
		$fields = $params['lead'] ?? array();
		if ( 'editLead' === $method ) {
			$params['lead'] += array( 'customFields' => array() );
		}
		$r = $this->in->rpc_outcome( $method, $params, $timeout );
		if ( 'editLead' === $method && $r['ok'] ) {
			$this->in->leads[ $params['leadId'] ] = array_diff_key( $fields, array( 'customFields' => 1 ) ) + $this->in->leads[ $params['leadId'] ];
		}
		return $r;
	}
}
if ( ! class_exists( 'ZDZ_Party' ) ) {
	final class ZDZ_Party {
		public static function selectable_people(): array { return array( array( 'id' => 81, 'name' => 'Alex Example', 'initials' => 'AA' ), array( 'id' => 82, 'name' => 'Jordan Example', 'initials' => 'JJ' ), array( 'id' => 88, 'name' => 'Sam Example', 'initials' => '' ) ); }
	}
}
$queue                 = new ZDZ_Test_CrmQueue( $crm );
ZDZ_Test_CrmLine::$crm = $queue;
ZDZ_Core_FreshBooks::$on = true;
$crm->contacts[41] = array( 'id' => 41, 'name' => array( 'givenName' => 'Devin', 'familyName' => 'Example', 'displayName' => 'Devin Example' ), 'email' => array( '--primary' => array( 'address' => 'devin@example.com' ) ), 'phone' => array(), 'address' => array( array( 'address_1' => '12 Hill Road 555-555-0103', 'city' => 'Northtown', 'state' => 'ST', 'postalCode' => '00002' ) ), 'notes' => array() );
$waits = (int) $crm->lead( array( 'description' => 'Windows, from the website', 'number' => 1201, 'contacts' => array( array( 'id' => 41, 'name' => array( 'displayName' => 'Devin Example' ) ) ), 'sources' => array( array( 'name' => 'Website' ) ), 'status' => 0 ) )['id'];
$bare  = (int) $crm->lead( array( 'description' => 'Nobody', 'contacts' => array(), 'status' => 0 ) )['id'];
$queue->plans = array( array( 'startTime' => gmdate( 'Y-m-d', time() - 9 * 86400 ) . ' 10:00:00' ), array( 'startTime' => '2099-07-03 10:00:00' ), array( 'startTime' => '2099-08-01 10:00:00' ) );
ZDZ_Test_CrmLine::$sent = array();
$chat = static function ( array $payload ): array {
	$GLOBALS['zdz_test_current_user'] = 85;   // the administrator tier
	return ZEST_ZANA_Bridge::stub_from_lead( $payload + array( 'user_id' => 85 ) );
};
$see = $chat( array( 'lead' => 'devin exampel', 'assignee' => 'jj', 'preview' => true ) );
is_same( array( true, (string) $waits, 82 ), array( $see['ok'], $see['lead_id'] ?? null, $see['assignee_id'] ?? null ), 'a lead by its name, two letters off: ' . $see['message'] );
is_same( array( 'findLeads' ), ZDZ_Test_CrmLine::methods(), 'a preview only looks' );
foreach ( array( '#1201' => true, '1201' => true, 'the newest lead' => false, 'Somebody Else' => false, '' => false ) as $said => $fits ) {
	$r = $chat( array( 'lead' => $said, 'assignee' => 'jj', 'preview' => true ) );
	is_same( $fits, ! empty( $r['ok'] ) && (string) $waits === $r['lead_id'], 'which lead: "' . $said . '"' );
}
has( 'Devin Example (#1201)', $chat( array( 'lead' => 'Somebody Else', 'preview' => true ) )['message'], 'not found: the ones it could be are named' );
is_same( false, $chat( array( 'lead' => '1201', 'assignee' => 'zz', 'preview' => true ) )['ok'], 'a person nobody knows' );
is_same( false, $chat( array( 'lead' => '1201', 'assignee' => 'Sam Example' ) )['ok'], 'nor one without a code' );
is_same( 0, count( preg_grep( '/^(new|edit)/', ZDZ_Test_CrmLine::methods() ) ), 'nothing was written for any of that' );

$stub = $chat( array( 'lead_id' => $see['lead_id'], 'assignee_id' => $see['assignee_id'] ) );
is_same( true, $stub['ok'], 'the estimate is made: ' . $stub['message'] );
$row = $site->row( (int) $stub['row_id'] );
is_same( array( 'Devin Example', 'devin@example.com', '555-555-0103', '12 Hill Road', 'Northtown', '00002', 'JJ', 85, (string) $waits, '41', $stub['number'] ),
	array( $row['customer_name'], $row['customer_email'], $row['customer_phone'], $row['customer_street'], $row['customer_city'], $row['customer_zip'], $row['salesperson'], (int) $row['created_by'], $row['crm_lead_id'], $row['crm_contact_id'], $row['billing_doc_num'] ), 'whose it is, for whom, by whom, and from which lead' );
has( 'Appointment: Fri 7/3/2099, 10:00 am', $row['notes'], 'the appointment, as the clock on the wall says it' );
has( 'Source: Website.', $row['input_text'], 'where it came from is for the team' );
is_same( array( array( 'To be priced', 0 ) ), array_map( static function ( $l ) { return array( $l['description'], $l['unit_price'] ); }, json_decode( $row['items_json'], true ) ), 'one line, without a price' );
is_same( true, isset( ZDZ_Core_FreshBooks::$books->docs['estimate'][ $row['billing_doc_id'] ] ), 'it is in the billing system' );
is_same( array( 0, 1 ), array( count( $crm->notes( $waits ) ), cron_comes( ZEST_Lead_Queue::HOOK, array( 'ZEST_Lead_Queue', 'tell' ) ) ), 'the lead hears of it a moment later' );
is_same( array( $row['billing_doc_num'], 1 ), array( $crm->leads[ $waits ]['customFields']['Estimate Number'] ?? '', count( $crm->notes( $waits ) ) ), 'then it knows its number, with one note' );
has( 'for Jordan Example (JJ). It has no prices yet.' . "\n" . 'Estimate #: ' . $row['billing_doc_num'], $crm->notes( $waits )[0], 'which says whose it is, and ends with the line a look-up by the number reads' );
$leads = count( $crm->leads );
$site->works( 60, 900 );
is_same( $leads, count( $crm->leads ), 'and it gets no second lead' );
$twice = $chat( array( 'lead_id' => (string) $waits, 'assignee_id' => 82 ) );
is_same( array( false, 'has_one' ), array( $twice['ok'], $twice['code'] ?? '' ), 'one open estimate for a lead: ' . $twice['message'] );
is_same( 'no_customer', $chat( array( 'lead_id' => (string) $bare, 'assignee_id' => 0 ) )['code'] ?? '', 'a lead of nobody makes none' );
$site->db()->update( 'wp_zest_estimates', array( 'status' => 'void' ), array( 'id' => (int) $stub['row_id'] ) );
$GLOBALS['zdz_test_options']['zest_stub_line'] = array( 'name' => 'Visit', 'text' => '' );
$open = $chat( array( 'lead_id' => (string) $waits, 'assignee' => 'unassigned' ) );
$row  = $site->row( (int) ( $open['row_id'] ?? 0 ) );
is_same( array( true, '', 'Visit' ), array( $open['ok'], $row['salesperson'], json_decode( $row['items_json'], true )[0]['description'] ), 'one off the lists is in nobody\'s way; for nobody yet, with the business\'s own line: ' . $open['message'] );
$crm->dead = array( '*' );
is_same( 'silent', $chat( array( 'lead' => 'newest', 'assignee_id' => 0 ) )['code'] ?? '', 'no answer: nothing' );
$crm->dead             = array();
ZDZ_Test_CrmLine::$crm = $crm;

/* 5. the photos an estimate was read from stay with it; measurements by photo; a change by words */

$GLOBALS['zdz_test_options']['zdz_media_schema'] = 6;
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $p = '' ) { return 'https://app.example.com' . $p; }
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
}
if ( ! function_exists( 'attachment_url_to_postid' ) ) {
	function attachment_url_to_postid( $url ) { return 0; }
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $n ) { return (string) $n; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $n ) { return abs( (int) $n ); }
}
require_once $zdz_root . '/zorderz/inc/class-zdz-user-media.php';
$db = $site->db();
$db->table( "CREATE TABLE wp_zdz_user_media (
	id bigint(20) NOT NULL AUTO_INCREMENT,
	user_id bigint(20) NOT NULL DEFAULT 0,
	file_url text NOT NULL,
	thumbnail_url text,
	filename varchar(255) NOT NULL DEFAULT '',
	media_type varchar(50) NOT NULL DEFAULT 'photo',
	source_app varchar(50) NOT NULL DEFAULT '',
	source_ref varchar(191) NOT NULL DEFAULT '',
	title varchar(255) NOT NULL DEFAULT '',
	description text,
	privacy varchar(20) NOT NULL DEFAULT 'private',
	wp_attachment_id bigint(20) NOT NULL DEFAULT 0,
	share_token varchar(64) NOT NULL DEFAULT '',
	meta_json longtext,
	marks_json longtext,
	created_at datetime,
	updated_at datetime,
	captured_at datetime,
	gps_lat decimal(10,7),
	gps_lng decimal(10,7),
	PRIMARY KEY  (id)
) ;" );
/** A photo somebody sent to the reader: its address. */
function sent_photo( int $uid, string $name ): string {
	ZDZ_User_Media::save( array( 'user_id' => $uid, 'file_url' => 'https://app.example.com/up/' . $name, 'source_app' => ZEST_APP_ID, 'source_ref' => 'est-note:' . $name, 'privacy' => 'private' ) );
	return 'https://app.example.com/up/' . $name;
}
function media( string $where = '1=1' ): array { return (array) $GLOBALS['site']->db()->get_results( 'SELECT * FROM wp_zdz_user_media WHERE ' . $where . ' ORDER BY id', ARRAY_A ); }
$read = static function ( array $urls, string $who, string $email ): array {
	return ZEST_Dashboard::create_core( array( 'customer' => array( 'name' => $who, 'email' => $email, 'phone' => '555-555-0104' ), 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => 50, 'quantity' => 1 ) ), 'image_urls' => $urls, 'input_text' => 'One widget.' ), ALEX );
};
$GLOBALS['zdz_test_current_user'] = ALEX;
$mine = sent_photo( ALEX, 'one.jpg' );
$his  = sent_photo( 82, 'his.jpg' );
$est  = $read( array( $mine, $his, 'https://elsewhere.example.com/x.jpg' ), 'Casey Example', 'casey@example.com' );
$row  = $site->row( $est['row_id'] );
$kept = media( 'user_id = 81' );
is_same( array( 1, 'est-' . $est['number'], 'private', 'Estimate #' . $est['number'] . ', photo 1' ), array( count( $kept ), substr( $kept[0]['source_ref'], 0, 4 + strlen( $est['number'] ) ), $kept[0]['privacy'], $kept[0]['title'] ), 'one row in Media, the estimate\'s' );
is_same( 'media:' . $kept[0]['id'], $row['image_url'], 'the estimate knows it, and nobody else\'s' );
is_same( array( 'est-note:his.jpg' ), array_column( media( 'user_id = 82' ), 'source_ref' ), 'somebody else\'s photo stays theirs' );
is_same( array( 1, 0 ), array( count( ZEST_Estimate_Photos::of_estimate( array(), $row, ALEX ) ), count( ZEST_Estimate_Photos::of_estimate( array(), $row, 82 ) ) ), 'its maker sees it, another salesperson does not' );
$site->works( 60 );
has( 'Photo 1:', $crm->notes( (int) $site->row( $est['row_id'] )['crm_lead_id'] )[0], 'the lead says nothing of it', false );

$GLOBALS['zdz_test_options']['zest_crm_keep'] = array( 'photos' => 1 );
$est  = $read( array( sent_photo( ALEX, 'two.jpg' ) ), 'Blake Example', 'blake@example.com' );
$site->works( 60 );
$its = (int) $site->row( $est['row_id'] )['crm_lead_id'];
$link = ZDZ_User_Media::get_by_id( ZEST_Estimate_Photos::ids( $site->row( $est['row_id'] )['image_url'] )[0] );
is_same( 'team', $link['privacy'], 'where the business wants links, the team may open them' );
has( "-- PHOTOS AND SKETCHES --\nPhoto 1: " . $link['file_url'] . "\n(", $crm->notes( $its )[0], 'the lead has the link, which asks who opens it' );
has( '/up/two.jpg', $crm->notes( $its )[0], 'never the file\'s own address', false );

$job = static function ( int $uid, string $for, string $url ) use ( $db ): int {
	$db->insert( 'wp_zest_parse_jobs', array( 'user_id' => $uid, 'status' => 'done', 'input_text' => '', 'image_urls' => json_encode( array( $url ) ), 'context_json' => json_encode( array( 'user_id' => $uid, 'mode' => 'measure', 'for' => $for ) ), 'result_json' => json_encode( array( 'ok' => true, 'estimate' => array( 'line_items' => array( array( 'description' => 'Widget', 'dimensions' => '36 x 48 in', 'quantity' => 1 ) ) ), 'warnings' => array() ) ) ) );
	return (int) $db->insert_id;
};
$made = new ReflectionMethod( 'ZDZ_Test_DeskOld_Case', 'create_of' );
$made->setAccessible( true );
$db->table( $made->invoke( null, 'zorderz-apps/apps/estimate/includes/class-zest-db.php', '{$jobs}', 'wp_zest_parse_jobs' ) );
$url  = sent_photo( ALEX, 'three.jpg' );
$ask  = static function ( array $f, int $uid = ALEX ) { return zdz_test_estbook_ajax( array( 'ZEST_Measurements_Add', 'ajax' ), $uid, $f ); };
$id   = (string) $est['row_id'];
$see  = $ask( array( 'id' => $id, 'step' => 'check' ) );
is_same( array( true, 'one', 'row:' . $id ), array( $see[0], $see[1]['lead']['state'], $see[1]['ref'] ), 'its lead is found' );
is_same( false, $ask( array( 'id' => $id, 'step' => 'preview', 'job' => (string) $job( ALEX, 'row:1', $url ) ) )[0], 'photos read for another estimate are not this one\'s' );
is_same( false, $ask( array( 'id' => $id, 'step' => 'preview', 'job' => (string) $job( 82, 'row:' . $id, $url ) ) )[0], 'nor somebody else\'s' );
$see = $ask( array( 'id' => $id, 'step' => 'preview', 'job' => (string) $job( ALEX, 'row:' . $id, $url ), 'text' => '' ) );
has( "[36 x 48 in] \u{00D7} 1", $see[1]['note'], 'what the photo said' );
has( 'Photo 1: https://app.example.com/', $see[1]['note'], 'with the photo' );
$n = count( $crm->notes( $its ) );
is_same( true, $ask( array( 'id' => $id, 'step' => 'apply', 'token' => $see[1]['token'], 'text' => '' ) )[0], 'added' );
is_same( array( $n + 1, 2 ), array( count( $crm->notes( $its ) ), count( ZEST_Estimate_Photos::ids( $site->row( $est['row_id'] )['image_url'] ) ) ), 'once, and the estimate has both photos' );

// one that only the billing system knows
ZDZ_Core_FreshBooks::$books->add( 'estimate', 7001, '7001', array( array( 'Location', 'Springfield - (AA)', 1, 0 ), array( 'Widget', 'Blue', 2, 75 ) ), array( 'fname' => 'Robin', 'lname' => 'Example', 'email' => 'robin@example.com', 'customerid' => '', 'amount' => array( 'amount' => '150.00', 'code' => 'USD' ) ) );
$see = $ask( array( 'doc' => '7001', 'step' => 'check' ) );
is_same( array( true, 'choose', true, 'doc:7001' ), array( $see[0], $see[1]['lead']['state'] ?? '', $see[1]['lead']['make']['ok'] ?? null, $see[1]['ref'] ?? '' ), 'an estimate of the billing system alone: ' . json_encode( $see[1] ) );
is_same( 'not_yours', $ask( array( 'doc' => '7001', 'step' => 'check' ), 82 )[1]['code'] ?? '', 'not somebody else\'s' );
$see = $ask( array( 'doc' => '7001', 'step' => 'preview', 'job' => (string) $job( ALEX, 'doc:7001', $url ), 'text' => '' ) );
$put = $ask( array( 'doc' => '7001', 'step' => 'apply', 'token' => $see[1]['token'], 'text' => '', 'choice' => 'new' ) );
$new = end( $crm->leads );
is_same( array( true, '2 Widget for Robin Example', 150.0, '7001' ), array( $put[0], $new['description'], (float) $new['value']['amount'], $new['customFields']['Estimate Number'] ), 'its lead is made, with the billing system\'s total: ' . json_encode( $put[1] ) );
is_same( 0, (int) $db->get_var( "SELECT COUNT(*) FROM wp_zest_estimates WHERE billing_doc_id = '7001'" ), 'and it stays an estimate of the billing system' );

// a change by words, told as one made line by line is
$row  = $site->row( $est['row_id'] );
$doc  = array( 'customer' => array( 'name' => 'Blake Example', 'email' => 'blake@example.com' ), 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => 50, 'quantity' => 3 ), array( 'description' => 'Lamp', 'unit_price' => 20, 'quantity' => 1 ) ), 'notes' => $row['notes'], 'reference' => '' );
$hash = new ReflectionMethod( 'ZEST_Dashboard', 'canonical_doc_hash' );
$hash->setAccessible( true );
$n = count( $crm->notes( $its ) );
is_same( true, ZEST_Dashboard::commit_update( array( 'estimate_number' => $row['billing_doc_num'], 'estimate_id' => (int) $row['id'], 'confirm_hash' => $hash->invoke( null, $doc ), 'doc' => $doc, 'image_urls' => array() ), ALEX )['ok'], 'a change by words is saved' );
cron_comes( ZEST_Change_Note::CRON, array( 'ZEST_Change_Note', 'run' ) );
is_same( $n + 1, count( $crm->notes( $its ) ), 'one note' );
has( 'Line 1 (Widget): quantity 1 to 3', end( $crm->leads[ $its ]['notes'] )['body'], 'what it says' );
has( 'Line 2 (Lamp) added: Lamp (quantity 1)', end( $crm->leads[ $its ]['notes'] )['body'], 'what it says' );

/* 6. what the CRM says never reaches the log */

$crm->say = array( 'newNote' => array( array( 400, 'The note "Call Morgan Example at 555-555-0101" was refused' ) ), 'findLeads' => array( array( 500, 'morgan@example.com' ) ) );
$client   = new ZDZ_Core_Nutshell();
is_same( array( null, null ), array( $client->add_note( array( 'entity' => array( 'entityType' => 'Leads', 'id' => $lead ), 'note' => 'Call Morgan Example' ) ), $client->find_leads( array( 'q' => 'Morgan' ) ) ), 'what the caller gets is as it was' );
$crm->dead = array( '*' );
is_same( null, $client->find_leads( array( 'q' => 'Morgan' ) ), 'no answer: nothing' );
$said = (string) file_get_contents( $zdz_log );
unlink( $zdz_log );
if ( in_array( '--show-log', $argv, true ) ) {
	echo $said;
}
has( 'Nutshell API Error: newNote was refused (code -32000, HTTP 400)', $said, 'log: the call and the codes' );
has( 'Nutshell API Error: findLeads was refused (code -32000, HTTP 500)', $said, 'log: the call and the codes' );
has( 'Nutshell RPC Error: findLeads got no answer (http_request_failed)', $said, 'log: no answer' );
has( '1042 (#1042): lead ' . $lead . ' is on its row.', $said, 'log: the worker says what it did' );
foreach ( array( 'Morgan', 'morgan', 'Riley', '@example', '555-', 'First Street', 'Springfield', 'Kitchen' ) as $never ) {
	has( $never, $said, 'log: never holds this', false );
}

if ( $failed ) {
	echo implode( "\n", $failed ), "\n", count( $failed ), ' of ', $checks, " checks failed\n";
	exit( 1 );
}
echo $checks, " checks passed\n";
