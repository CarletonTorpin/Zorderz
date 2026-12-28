<?php
/**
 * The sealed history of the billing system, from the switch to the store, on a small site of its own (support/history-site.php):
 * what goes there and how, which version stays, what a change made through this site does, what happens when the store, the
 * billing system or the database fails, and what the Admin panel says of it all.
 *
 * Standalone (a PHP process of its own). Run: php tests/unit/test-history-copy.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/history-site.php';

/** The number of requests the store has had for its history. */
function store_ops(): int { return count( HistSite::$store->ops ); }
/** The first line name of a document in the store. */
function first_line( string $kind, string $id ): string { return (string) ( HistSite::$store->open( $kind, $id )['lines'][0]['name'] ?? '' ); }
function hist_row( string $k ): array { return $GLOBALS['wpdb']->history()[ $k ] ?? array(); }
function panel(): array { HistSite::request(); return (array) ZEST_History_Copy::panel(); }
function notes(): string { return implode( ' | ', panel()['notes'] ); }
/** A site with one estimate and one invoice, all of it copied. */
function copied_site(): void {
	HistBooks::estimate( '501' );
	HistSite::ledger_row( '501' );
	HistBooks::invoice( '9001' );
	HistInvoices::read( '9001', time() - 9000 );
	HistSite::on();
	HistSite::runs( 12 );
}

check( 'off as it ships', function () {
	global $wpdb;
	HistBooks::estimate( '501' );
	same( 'off', ZEST_History_Copy::mode(), 'the switch is off' );
	same( 'off', get_option( ZEST_History_Copy::OPTION ), 'and written once, so no request looks for it in vain' );
	same( array( false, false, false ), array( has_filter( 'http_api_debug' ), has_filter( 'zana_ledger_fb_items' ), wp_next_scheduled( ZEST_History_Copy::HOOK ) ), 'no listener and no job' );
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'x' ) );
	same( 'off', HistSite::run()['why'], 'a run that comes all the same does nothing' );
	same( null, $wpdb->get_var( "SHOW TABLES LIKE 'wp_zest_history'" ), 'there is no table' );
	same( 0, store_ops(), 'the store is not asked' );
	$p = panel();
	same( array( 'off', false, true, null, array() ), array( $p['mode'], $p['ever'], $p['need_code'], $p['table'], $p['notes'] ), 'the panel has the switch alone' );
	same( 0, store_ops(), 'and drawing it asks nothing' );
} );

check( 'only with the check code of the key', function () {
	HistBooks::estimate( '501' );
	$try = static function ( string $code ): string { return (string) ( ZEST_History_Copy::press( 1, 'on', $code )['code'] ?? 'on' ); };
	same( array( 'history_need_code', 'history_not_code', 'history_wrong', 'history_wrong' ), array( $try( '' ), $try( 'abc' ), $try( '0000-0000-0000' ), $try( strrev( ZEST_Docs_Gate::key_code() ) ) ), 'no code, no code at all, another one' );
	same( 'off', ZEST_History_Copy::mode(), 'nothing was turned on' );
	$code = ZEST_Docs_Gate::key_code();
	same( 'on', $try( strtolower( substr( $code, 0, 4 ) . '-' . substr( $code, 4, 4 ) . ' ' . substr( $code, 8 ) ) ), 'the right one, however it is written' );
	same( 'on', ZEST_History_Copy::mode(), 'on' );
	ok( false !== wp_next_scheduled( ZEST_History_Copy::HOOK ), 'the job is on the schedule' );
	ZEST_History_Copy::press( 1, 'off' );
	same( 'on', $try( '' ), 'the same key and site: no code again' );
	ok( false === strpos( HistSite::log(), $code ), 'the code is in no log line' );
	ok( false === strpos( (string) json_encode( get_option( ZEST_History_Copy::KEY ) ), $code ), 'nor kept' );
} );

check( 'it cannot be turned on where there is nothing to keep', function () {
	ZDZ_Core_Settings::$connected = false;
	HistSite::request();
	same( null, ZEST_History_Copy::panel(), 'no billing system: no panel' );
	same( 'history_cannot', ZEST_History_Copy::press( 1, 'on', ZEST_Docs_Gate::key_code() )['code'], 'and no switch' );
} );

check( 'the first copy', function () {
	global $wpdb;
	$people = array( HistBooks::line( 'Location - Exampleville (AA)', '', 1, 0.0 ), HistBooks::line( 'Widget', 'by the gate, code 4821', 3, 50.0 ) );
	HistBooks::estimate( '501', array( 'lines' => $people, 'notes' => 'Gate code: 4821. Call first.', 'terms' => 'Due upon completion' ) );
	HistBooks::estimate( '502', array( 'create_date' => '2024-05-05', 'vis_state' => 2, 'lines' => array( HistBooks::line( 'Location - Exampleville (ZZ)', '', 1, 0.0 ) ) ) );
	HistBooks::estimate( '503', array( 'create_date' => '1999-05-05' ) );
	HistBooks::estimate( '504', array( 'vis_state' => 1 ) );
	foreach ( array( '501', '502', '503', '504' ) as $id ) {
		HistSite::ledger_row( $id );
	}
	HistBooks::invoice( '9001', array( 'estimateid' => 501 ) );
	HistInvoices::read( '9001', time() - 9000 );
	$wpdb->insert( 'wp_zest_client_index', array( 'client_id' => 77, 'email' => 'morgan@example.com', 'mob_phone' => '555-0100' ) );
	HistSite::on();
	HistSite::run();
	same( array( 'invoice 9001', 'estimate 501', 'estimate 502', 'estimate 503' ), array_keys( HistSite::$store->rows ), 'one run: the invoices, and every estimate at least as a summary, never one deleted there' );
	ok( false !== strpos( panel()['say'], 'On: copying.' ), 'the panel says it is copying' );
	HistSite::runs( 14 );
	$b = HistSite::$store->open( 'estimate', '501' );
	same( array( 30, 'Widget', '3', 15000, 'morgan@example.com', '555-0100', 'Due upon completion' ), array( $b['grade'], $b['lines'][1]['name'], $b['lines'][1]['qty'], $b['amount_cents'], $b['customer']['email'], $b['customer']['phone'], $b['terms'] ), 'then with its own lines, and the customer list\'s email and phone' );
	same( array( 30, 30, 30 ), array( HistSite::$store->rows['estimate 502']['grade'], HistSite::$store->rows['estimate 503']['grade'], HistSite::$store->rows['invoice 9001']['grade'] ), 'the archived one, the one from long ago, and the invoice too' );
	ok( false === strpos( (string) json_encode( HistSite::$store->open( 'estimate', '501' ) ), '4821' ), 'a gate code is cut before it is locked' );
	$plain = HistSite::$store->readable();
	foreach ( array( 'Morgan', 'Example', 'N501', 'morgan@', '555-0100', 'Widget', '4821' ) as $w ) {
		ok( false === strpos( $plain, $w ), 'nobody reads "' . $w . '" in the store' );
	}
	same( array( 'AA', '' ), array( HistSite::$store->rows['estimate 501']['codes'], HistSite::$store->rows['estimate 502']['codes'] ), 'a salesperson\'s code stands in a readable column only when it is one of ours' );
	same( array( 'GET' ), array_values( array_unique( array_column( HistBooks::$asked, 0 ) ) ), 'the billing system was only read' );
	same( 0, ZDZ_Token_Service::$asked, 'and its sign-in never renewed' );
	$p = panel();
	same( array( true, array() ), array( $p['good'], $p['notes'] ), 'nothing to say against it' );
	ok( 0 === strpos( $p['say'], 'On: every estimate and invoice is copied.' ), 'the panel says all is copied: ' . $p['say'] );
	same( array( array( 'Invoices', '1', '1' ), array( 'Estimates', '3', '3' ), array( 'Estimates with all their lines', '', '3' ), array( 'Waiting to go', '0', '' ), array( 'Set aside', '0', '' ) ), $p['table']['rows'], 'here, and there' );
	foreach ( array( 'Morgan', 'N501', 'morgan@' ) as $w ) {
		ok( false === strpos( HistSite::log(), $w ), 'and no log line has it' );
	}
} );

check( 'Estimates\' own row goes first, and gives way to the document itself', function () {
	global $wpdb;
	HistBooks::estimate( '501' );
	HistSite::ledger_row( '501' );
	$row = array( 'billing_doc_id' => '501', 'billing_doc_num' => 'N501', 'customer_name' => 'Morgan Example', 'items_json' => '[{"description":"Widget","sub_description":"blue","unit_price":100,"quantity":2}]', 'status' => 'sent', 'doc_type' => 'estimate' );
	$wpdb->insert( 'wp_zest_estimates', $row );
	$wpdb->insert( 'wp_zest_estimates', array( 'billing_doc_id' => '601', 'pv_test' => 1 ) + $row );
	$wpdb->insert( 'wp_zest_estimates', array( 'billing_doc_id' => '602', 'doc_type' => 'invoice' ) + $row );
	ZDZ_Core_Settings::$connected = false;   // only what the site has
	ZEST_History_Copy::$origin    = null;
	ZDZ_Core_Settings::$connected = true;
	HistBooks::$fault             = 500;
	HistSite::on();
	HistSite::run();
	same( array( 10, 1 ), array( HistSite::$store->rows['estimate 501']['grade'], HistSite::$store->rows['estimate 501']['has_lines'] ), 'the row, with its lines' );
	same( array( 'estimate 501' ), array_keys( HistSite::$store->rows ), 'never a test record of Privacy View, nor an invoice\'s row' );
	HistBooks::$fault = null;
	HistSite::runs( 16, 1800 );
	same( 30, HistSite::$store->rows['estimate 501']['grade'], 'then the billing system\'s own' );
} );

check( 'a test record is stopped at the last step, whatever door it came through', function () {
	global $wpdb;
	HistBooks::estimate( '501' );
	HistBooks::invoice( '9001' );
	HistInvoices::read( '9001', time() - 9000 );
	$wpdb->insert( 'wp_zest_estimates', array( 'billing_doc_id' => '501', 'billing_invoice_id' => '9001', 'pv_test' => 1, 'doc_type' => 'estimate' ) );
	HistSite::on();
	HistSite::runs( 14 );
	same( array(), HistSite::$store->rows, 'neither the estimate nor its invoice' );
} );

check( 'only the first of two runs at once works', function () {
	copied_site();
	update_option( ZEST_History_Copy::LOCK, time() . '.x' );
	same( 'busy', HistSite::run()['why'], 'a run that holds the lock' );
	update_option( ZEST_History_Copy::LOCK, ( time() - 9999 ) . '.x' );
	same( '', HistSite::run()['why'], 'one that died is taken over' );
} );

check( 'a change made here: the billing system\'s own time does not move, and the store has it all the same', function () {
	copied_site();
	$stamp = HistBooks::$estimates['501']['updated'];
	$ops   = store_ops();
	HistSite::request();
	HistSite::app_changes( 'estimate', '501', array( 'lines' => array( array( 'name' => 'Gadget', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '300.00' ) ) ) ) );
	same( $stamp, HistBooks::$estimates['501']['updated'], 'its time is the old one' );
	same( $ops, store_ops(), 'the save itself waits for no store' );
	same( '2', hist_row( 'e:501' )['want'], 'the new text waits on this site, sealed' );
	ok( false === strpos( hist_row( 'e:501' )['item'], 'Gadget' ), 'and is not readable here' );
	HistSite::run();
	same( array( 'Gadget', 30000 ), array( first_line( 'estimate', '501' ), HistSite::$store->rows['estimate 501']['total_cents'] ), 'the next run brings it' );
} );

check( 'an older page after it does not put the old text back', function () {
	copied_site();
	$old = HistBooks::$estimates['501'];
	HistSite::request();
	HistSite::app_changes( 'estimate', '501', array( 'lines' => array( array( 'name' => 'Gadget', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '300.00' ) ) ) ) );
	HistSite::ledger_page( 'estimates', array( $old ) );   // read from the billing system a moment before the change
	HistSite::runs( 3 );
	same( 'Gadget', first_line( 'estimate', '501' ), 'the change stays' );
} );

check( 'an answer without its lines: what was sent goes at once, and the document is read by its id', function () {
	copied_site();
	HistBooks::$answers_lines = false;
	HistSite::request();
	HistSite::app_changes( 'estimate', '501', array( 'lines' => array( array( 'name' => 'Gadget', 'description' => 'red', 'qty' => '2', 'unit_cost' => array( 'amount' => '150.00' ) ) ) ) );
	HistBooks::$answers_lines = true;
	same( '1', hist_row( 'e:501' )['want'], 'what the store has is the whole older one: the new one is to be read' );
	HistSite::runs( 2 );
	same( array( 30, 'Gadget', '0' ), array( HistSite::$store->rows['estimate 501']['grade'], first_line( 'estimate', '501' ), hist_row( 'e:501' )['want'] ), 'and is, by its id' );
	HistBooks::$answers_lines = false;
	HistSite::request();
	HistBooks::$estimates['888'] = array( 'notes' => '' );
	HistSite::app_changes( 'estimate', '888', array( 'lines' => array( array( 'name' => 'Lamp', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '20.00' ) ) ) ) );
	$went                     = array();
	HistSite::$store->seen    = static function ( $x ) use ( &$went ) { $went[] = $x['grade']; return null; };
	HistBooks::$answers_lines = true;
	HistSite::runs( 2 );
	same( array( 25, 30 ), $went, 'one the store has nothing of: the lines as this app sent them go first, then the whole document' );
} );

check( 'an invoice changed here: Commission\'s older copy never goes over it', function () {
	copied_site();
	HistSite::request();
	HistSite::app_changes( 'invoice', '9001', array( 'notes' => 'Receipt: https://example.com/r/1' ) );
	HistSite::run();
	same( 'Receipt: https://example.com/r/1', HistSite::$store->open( 'invoice', '9001' )['notes'], 'the change is there' );
	HistSite::runs( 3, 80000 );   // the daily comparison finds the copy's older text
	same( 'Receipt: https://example.com/r/1', HistSite::$store->open( 'invoice', '9001' )['notes'], 'and stays, though the copy still has the old text with the same time' );
	HistBooks::edited( 'invoice', '9001', array( 'notes' => 'By a person' ), '2026-06-01 10:00:00' );
	HistInvoices::read( '9001', (int) HistSite::$now );
	HistSite::ledger_page( 'invoices', array( HistBooks::$invoices['9001'] ) );
	HistSite::run();
	same( 'By a person', HistSite::$store->open( 'invoice', '9001' )['notes'], 'a later change made there goes through the copy' );
} );

check( 'a payment recorded through this site is a change of its invoice', function () {
	copied_site();
	HistBooks::$invoices['9001'] = array( 'v3_status' => 'partial', 'paid' => array( 'amount' => '40.00', 'code' => 'USD' ), 'outstanding' => array( 'amount' => '160.00', 'code' => 'USD' ) ) + HistBooks::$invoices['9001'];
	HistSite::request();
	do_action( 'http_api_debug', array( 'response' => array( 'code' => 200 ), 'body' => '{"response":{"result":{"payment":{"id":5,"invoiceid":9001}}}}' ), 'response', 'Requests', array( 'method' => 'POST', 'body' => '{}' ), 'https://api.freshbooks.com/accounting/account/exAcct/payments/payments' );
	HistSite::runs( 2 );
	same( array( 4000, 16000, 'partial' ), array( HistSite::$store->rows['invoice 9001']['paid_cents'], HistSite::$store->rows['invoice 9001']['outstanding_cents'], HistSite::$store->rows['invoice 9001']['status'] ), 'its money is read again, though its time did not move' );
} );

check( 'a person changes an estimate in the billing system', function () {
	copied_site();
	HistBooks::edited( 'estimate', '501', array( 'lines' => array( HistBooks::line( 'Gizmo', '', 1, 10.0 ) ) ), '2026-06-01 10:00:00' );
	HistSite::request();
	HistSite::ledger_page( 'estimates', array( HistBooks::$estimates['501'] ) );
	HistSite::run();
	same( array( 'Gizmo', '2026-06-01 10:00:00' ), array( first_line( 'estimate', '501' ), HistSite::$store->rows['estimate 501']['fb_updated'] ), 'the ledger\'s page brings it, and nothing was asked for it' );
	HistBooks::edited( 'estimate', '501', array( 'vis_state' => 1 ), '2026-06-02 10:00:00' );
	HistSite::ledger_page( 'estimates', array( HistBooks::$estimates['501'] ) );
	HistSite::run();
	same( 1, HistSite::$store->rows['estimate 501']['vis_state'], 'deleted there: said so, and kept' );
	HistBooks::estimate( '777', array( 'vis_state' => 1 ) );
	HistSite::ledger_page( 'estimates', array( HistBooks::$estimates['777'] ) );
	HistSite::runs( 2 );
	ok( ! isset( HistSite::$store->rows['estimate 777'] ), 'one that was deleted before the store ever had it stays out' );
} );

check( 'the listeners never touch the network and never stop a save', function () {
	global $wpdb;
	copied_site();
	$ops   = store_ops();
	$asked = count( HistBooks::$asked );
	HistSite::request();
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'one' ) );
	HistSite::ledger_page( 'estimates', array( HistBooks::$estimates['501'] ) );
	HistSite::ledger_page( 'invoices', array( HistBooks::$invoices['9001'] ) );
	same( array( $ops, $asked + 1 ), array( store_ops(), count( HistBooks::$asked ) ), 'only the save itself went out' );
	$wpdb->broken = array( 'wp_zest_history' );
	HistSite::request();
	$wpdb->insert( 'wp_zest_client_index', array( 'client_id' => 5 ) );
	$was = array( $wpdb->insert_id, $wpdb->rows_affected, $wpdb->last_query, $wpdb->last_error );
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'two' ) );
	same( 'two', HistBooks::$estimates['501']['notes'], 'the table is away: the save went through' );
	same( $was, array( $wpdb->insert_id, $wpdb->rows_affected, $wpdb->last_query, $wpdb->last_error ), 'and what the database last answered is as it was' );
	$n = count( $wpdb->log );
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'three' ) );
	same( $n, count( $wpdb->log ), 'after a failure it is silent for the rest of the request' );
	same( 1, substr_count( HistSite::log(), 'listening stopped' ), 'and says so once' );
	$wpdb->broken = array();
	HistSite::runs( 3, 80000 );
	same( array( '0' ), array( hist_row( 'e:501' )['want'] ), 'the next daily comparison goes on' );
} );

check( 'the read can neither write nor renew the sign-in, nor go anywhere else', function () {
	$http = new class() {
		public $got = array();
		public function account(): string { return 'exAcct'; }
		public function exchange( ...$a ): array {
			$there = 'https://api.freshbooks.com/accounting/account/exAcct/';
			foreach ( array( array( 'POST', $there . 'estimates/estimates' ), array( 'GET', $there . 'users/clients' ), array( 'GET', 'https://elsewhere.example.com/x' ), array( 'GET', 'https://api.freshbooks.com/auth/oauth/token' ), array( 'GET', $there . 'estimates/estimates/501' ) ) as $r ) {
				$x           = wp_remote_request( $r[1], array( 'method' => $r[0] ) );
				$this->got[] = is_wp_error( $x ) ? $x->get_error_code() : 'sent';
			}
			return array( 'stage' => 'answered', 'code' => 500, 'body' => '' );
		}
	};
	ZEST_History_Copy::$origin = new ZEST_History_FreshBooks( $http );
	HistSite::on();
	HistSite::run();
	same( array( 'zest_history_refused', 'zest_history_refused', 'zest_history_refused', 'zest_history_refused', 'sent' ), $http->got, 'only a GET of its own two lists leaves the site' );
	same( 1, count( HistBooks::$asked ), 'one request got out' );
	ZEST_History_Copy::$origin = null;
	same( 'sent', is_wp_error( wp_remote_request( 'https://elsewhere.example.com/x', array( 'method' => 'POST' ) ) ) ? 'refused' : 'sent', 'and the guard is gone when the read is' );
} );

check( 'the sign-in was refused: it waits, and renews nothing', function () {
	HistBooks::estimate( '501' );
	HistSite::on();
	HistBooks::$fault = 401;
	HistSite::run();
	$n = count( HistBooks::$asked );
	HistSite::run();
	same( array( 0, $n ), array( ZDZ_Token_Service::$asked, count( HistBooks::$asked ) ), 'nobody asked for a new one, and it is left alone for a while' );
	ok( false !== strpos( notes(), 'cannot be read just now' ), 'the panel says the lines wait' );
	HistBooks::$fault = null;
	HistSite::runs( 14, 900 );
	same( 30, HistSite::$store->rows['estimate 501']['grade'], 'it goes on by itself' );
	update_option( 'zdz_tok_fb_expires_at', '0' );
	$n = count( HistBooks::$asked );
	HistSite::request();
	HistSite::ledger_row( '501', array( 'fb_updated' => '2027-01-01 00:00:00' ) );
	HistSite::runs( 3, 80000 );
	same( $n, count( HistBooks::$asked ), 'without a good sign-in it does not even ask' );
} );

check( 'the store does not answer, or not as it should', function () {
	copied_site();
	$panel_says = array( 'down' => 'did not answer', 'old' => 'needs its update first', 'nodb' => 'not connected to the documents gateway' );
	foreach ( array( 'old', 'nodb' ) as $is ) {
		HistSite::request();
		HistSite::app_changes( 'estimate', '501', array( 'notes' => 'after ' . $is ) );
		HistSite::$store->is = $is;
		same( 'wait', HistSite::run( 1000 )['why'], $is . ': the run waits' );
		ok( false !== strpos( notes(), $panel_says[ $is ] ), $is . ': the panel says what is missing: ' . notes() );
		same( array( false, true ), array( panel()['good'], ZEST_Docs_Gate::call( 'stats' )['ok'] ), $is . ': the desk\'s own operations go on' );
		HistSite::$store->is = '';
		HistSite::run( 1000 );
		same( 'after ' . $is, HistSite::$store->open( 'estimate', '501' )['notes'], $is . ': and it goes when the store has it' );
	}
	foreach ( array( 'down', 'rubbish', 'lost' ) as $is ) {
		HistSite::request();
		HistSite::app_changes( 'estimate', '501', array( 'notes' => 'after ' . $is ) );
		HistSite::$desk->wrong['hist.put'] = array( $is );
		same( 'wait', HistSite::run( 4000 )['why'], $is . ': the run waits' );
		same( '2', hist_row( 'e:501' )['want'], $is . ': nothing is counted as sent' );
		$ops = store_ops();
		HistSite::run( 60 );
		same( $ops, store_ops(), $is . ': it is left alone for a while' );
		HistSite::run( 4000 );
		same( array( 'after ' . $is, '0' ), array( HistSite::$store->open( 'estimate', '501' )['notes'], hist_row( 'e:501' )['want'] ), $is . ': then it is there' );
	}
	HistSite::request();
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'short' ) );
	HistSite::$store->is = 'short';
	same( 'wait', HistSite::run( 4000 )['why'], 'an answer for fewer documents than were sent is no answer' );
	same( '2', hist_row( 'e:501' )['want'], 'and nothing moves past it' );
} );

check( 'the store was replaced: everything is sent again; twice in a day: it pauses itself', function () {
	copied_site();
	HistSite::$store->rows  = array();
	HistSite::$store->epoch = 'epoch-2';
	HistSite::$store->seq   = 0;
	HistSite::runs( 16, 80000 );
	same( array( 'estimate 501', 'invoice 9001' ), array_values( array_intersect( array( 'estimate 501', 'invoice 9001' ), array_keys( HistSite::$store->rows ) ) ), 'both are there again' );
	same( 30, HistSite::$store->rows['estimate 501']['grade'], 'whole' );
	HistSite::request();
	foreach ( array( 'epoch-3', 'epoch-4' ) as $e ) {
		HistSite::$store->rows  = array();
		HistSite::$store->epoch = $e;
		HistSite::$store->seq   = 0;
		HistSite::app_changes( 'estimate', '501', array( 'notes' => $e ) );
		HistSite::runs( 2 );
	}
	same( 'paused', ZEST_History_Copy::mode(), 'the second time within a day it stops' );
	ok( 0 === strpos( panel()['say'], 'Paused by itself: the store was replaced' ), 'and says why: ' . panel()['say'] );
	ok( false !== strpos( (string) json_encode( get_option( 'zest_desk_admin_notes' ) ), 'paused itself' ), 'the administrators have a note' );
	HistSite::on();
	HistSite::runs( 14 );
	same( array( 'on', 30 ), array( ZEST_History_Copy::mode(), HistSite::$store->rows['estimate 501']['grade'] ), 'a person turns it on again, and it is all there' );
	ok( false === strpos( (string) json_encode( get_option( 'zest_desk_admin_notes' ) ), 'paused itself' ), 'the note is gone' );
} );

check( 'the store was put back to yesterday', function () {
	copied_site();
	$was = array( HistSite::$store->rows, HistSite::$store->seq );
	HistSite::request();
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'today' ) );
	HistSite::run();
	same( 'today', HistSite::$store->open( 'estimate', '501' )['notes'], 'today\'s change was there' );
	list( HistSite::$store->rows, HistSite::$store->seq ) = $was;
	HistSite::runs( 30, 8000 );
	same( 'today', HistSite::$store->open( 'estimate', '501' )['notes'], 'and is again, though nobody told this site' );
} );

check( 'the site\'s own table was lost', function () {
	global $wpdb;
	copied_site();
	HistSite::request();
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'newest' ) );
	HistSite::run();
	$wpdb->drop( 'wp_zest_history' );
	HistSite::runs( 14 );
	same( array( 'newest', 'newest' ), array( HistSite::$store->open( 'estimate', '501' )['notes'], HistBooks::$estimates['501']['notes'] ), 'it is made again, and the store keeps the newest' );
	same( array( '30', '30' ), array( hist_row( 'e:501' )['grade'], hist_row( 'i:9001' )['grade'] ), 'and the table knows what the store has' );
	ok( panel()['good'], 'all is copied: ' . panel()['say'] . ' ' . notes() );
} );

check( 'off, paused, and on again', function () {
	copied_site();
	ZEST_History_Copy::press( 1, 'paused' );
	HistSite::boot();
	$ops = store_ops();
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'while paused' ) );
	HistSite::run();
	same( array( $ops, '2' ), array( store_ops(), hist_row( 'e:501' )['want'] ), 'paused: noted here, and not sent' );
	ZEST_History_Copy::press( 1, 'off' );
	HistSite::boot();
	same( array( '1', null ), array( hist_row( 'e:501' )['want'], hist_row( 'e:501' )['item'] ), 'off: no text waits on this site' );
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'while off' ) );
	HistSite::on();
	HistSite::runs( 40, 1200 );
	same( 'while off', HistSite::$store->open( 'estimate', '501' )['notes'], 'on again: what changed meanwhile is found' );
	ok( panel()['good'], 'and the panel is content again: ' . panel()['say'] . ' ' . notes() );
} );

check( 'another key, another address', function () {
	copied_site();
	$old                  = ZEST_Docs_Gate::$key;
	ZEST_Docs_Gate::$key  = base64_encode( str_repeat( "\x02", 32 ) );
	same( 'key', HistSite::run()['why'], 'the key is another one: no document is locked with it' );
	same( array( 'paused', true ), array( ZEST_History_Copy::mode(), panel()['need_code'] ), 'it paused itself and wants its code' );
	HistSite::on();
	HistSite::runs( 14 );
	same( array( true, 30 ), array( is_array( HistSite::$store->open( 'estimate', '501' ) ), HistSite::$store->rows['estimate 501']['grade'] ), 'on with the new code: everything is locked with it and sent again' );
	ZEST_Docs_Gate::$key = $old;
	HistSite::run();
	same( 'paused', ZEST_History_Copy::mode(), 'the old one back: another key again' );
	HistSite::on();
	$GLOBALS['zdz_test_home'] = 'https://copy.example.com';
	same( 'host', HistSite::run()['why'], 'a copy of the site at another address never writes into the history' );
	ok( 0 === strpos( panel()['say'], 'Paused by itself: this is not the site' ), 'and says so' );
	$GLOBALS['zdz_test_home'] = 'https://app.example.com';
} );

check( 'one document that cannot be kept does not hold up the others', function () {
	foreach ( array( '501', '502', '503' ) as $id ) {
		HistBooks::estimate( $id );
		HistSite::ledger_row( $id );
	}
	HistSite::$store->seen = static function ( $x ) { return '502' === $x['fb_id'] ? 'issued' : null; };
	HistSite::on();
	HistSite::runs( 14 );
	same( array( 30, false, 30 ), array( HistSite::$store->rows['estimate 501']['grade'], isset( HistSite::$store->rows['estimate 502'] ), HistSite::$store->rows['estimate 503']['grade'] ), 'the others are there' );
	$p = panel();
	same( array( false, 'bad_issued' ), array( $p['good'], hist_row( 'e:502' )['why'] ), 'it is set aside, with why' );
	ok( false !== strpos( implode( ' ', $p['notes'] ), '1 could not be copied' ), 'and counted on the panel' );
	HistSite::$store->seen = null;
	HistBooks::edited( 'estimate', '502', array( 'notes' => 'mended' ), '2026-06-01 10:00:00' );
	HistSite::request();
	HistSite::ledger_page( 'estimates', array( HistBooks::$estimates['502'] ) );
	HistSite::run();
	same( 'mended', HistSite::$store->open( 'estimate', '502' )['notes'], 'its next version goes' );
	HistSite::runs( 2, 80000 );
	ok( panel()['good'], 'and the panel is content: ' . panel()['say'] . ' ' . notes());
} );

check( 'a database that cannot be read is never "nothing there"', function () {
	global $wpdb;
	copied_site();
	$rows         = HistSite::$store->rows;
	$wpdb->broken = array( 'wp_zana_ledger_estimates' );
	same( 'read', HistSite::run( 90000 )['why'], 'the run stops' );
	ok( false !== strpos( notes(), 'cannot be read just now' ), 'the panel says why: ' . notes() );
	$wpdb->broken = array( 'FROM wp_zest_history' );
	same( '-', panel()['table']['rows'][3][1], 'a count that could not be read is a dash, never 0' );
	$wpdb->broken = array();
	HistSite::run();
	same( $rows, HistSite::$store->rows, 'nothing was changed there' );
	ok( panel()['good'], 'and it goes on: ' . panel()['say'] . ' ' . notes());
} );

check( 'when the ledger read an estimate is no part of what it says', function () {
	global $wpdb;
	HistBooks::estimate( '501' );
	HistSite::ledger_row( '501', array( 'synced_at' => '2026-02-01 00:00:00' ) );
	$wpdb->insert( 'wp_zest_estimates', array( 'billing_doc_id' => '501', 'billing_doc_num' => 'N501', 'customer_name' => 'Morgan Example', 'items_json' => '[{"description":"Widget","unit_price":100,"quantity":2}]', 'status' => 'sent', 'doc_type' => 'estimate', 'created_at' => '2026-01-05 10:00:00' ) );
	HistBooks::$fault = 500;   // only what the site has
	HistSite::on();
	HistSite::run();
	$mark = static function () use ( $wpdb ): string { return (string) $wpdb->get_var( "SELECT text_mark FROM wp_zest_history WHERE kind = 'e' AND doc_id = '501'" ); };
	$was  = $mark();
	ok( '' !== $was, 'it was looked at' );
	$wpdb->raw( "UPDATE wp_zana_ledger_estimates SET synced_at = '2031-01-01 00:00:00'" );
	ZEST_History_Copy::press( 1, 'again' );
	HistSite::runs( 3 );
	same( $was, $mark(), 'the same words, read later: nothing new' );
	$wpdb->raw( 'UPDATE wp_zana_ledger_estimates SET accepted = 1' );
	ZEST_History_Copy::press( 1, 'again' );
	HistSite::runs( 3 );
	ok( $was !== $mark(), 'other words are' );
	$wpdb->raw( "UPDATE wp_zana_ledger_estimates SET accepted = 0, amount = 200, synced_at = '2026-02-01 00:00:00'" );
	$again = static function (): array {
		HistSite::request();
		HistSite::runs( 16, 80000 );
		$d = HistSite::$store->open( 'estimate', '501' );
		return array( $d['amount_cents'], count( $d['lines'] ) );
	};
	same( array( 20000, 1 ), $again(), 'the row, with its lines' );
	if ( ! class_exists( 'ZEST_Last_Word' ) ) {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-last-word.php';
	}
	update_option( 'zest_est_said', array( 'since' => '2026-01-01 00:00:00', 'of' => array( '501' => array( '2026-03-01 00:00:00', 250.0, 0 ) ) ) );
	same( array( 25000, 0 ), $again(), 'the billing system said another price since: a summary at that price, until the document is read' );
	$wpdb->raw( "UPDATE wp_zana_ledger_estimates SET synced_at = '2026-04-01 00:00:00'" );
	same( array( 20000, 1 ), $again(), 'and the ledger read it after that, changed back' );
	delete_option( 'zest_est_said' );
	HistBooks::$fault = null;
} );

check( 'what the panel says without the other copies', function () {
	HistBooks::estimate( '501' );
	HistSite::ledger_row( '501' );
	HistInvoices::$state = 'absent';
	HistSite::on();
	HistSite::runs( 14 );
	ok( 0 === strpos( panel()['say'], 'On: every estimate is copied.' ) && false !== strpos( notes(), 'Invoices are not copied' ), 'no invoice copy: only the estimates are claimed' );
	HistInvoices::$state = 'loading';
	HistSite::runs( 3, 80000 );
	ok( false !== strpos( notes(), 'still building its copy' ), 'Commission is still building it' );
	HistInvoices::$state = 'yes';
	HistInvoices::$kept  = (int) HistSite::$now - 200000;
	ok( false !== strpos( notes(), 'has not been brought up to date since' ), 'its copy is an old one' );
	$GLOBALS['wpdb']->drop( 'wp_zana_ledger_estimates' );
	ok( false !== strpos( notes(), 'ledger is not on this site' ), 'no ledger: changes made there are not noticed, and it says so' );
	HistSite::$now += 4000;
	ok( false !== strpos( notes(), 'Nothing has been copied since' ), 'the job has had no turn' );
	$look = false;
	foreach ( panel()['notes'] as $n ) {
		$look = $look || false !== strpos( $n, '%' );
	}
	ok( ! $look, 'every sentence is whole' );
} );

check( 'the day\'s limit, and "Check everything again"', function () {
	copied_site();
	$st               = HistSite::state();
	$st['out']        = array( 'day' => gmdate( 'Y-m-d', (int) HistSite::$now + 300 ), 'n' => ZEST_History_Copy::DAY_MAX );
	update_option( ZEST_History_Copy::STATE, $st );
	HistSite::request();
	HistSite::app_changes( 'estimate', '501', array( 'notes' => 'one too many' ) );
	same( 'brake', HistSite::run()['why'], 'past the day\'s limit it waits' );
	ok( false !== strpos( notes(), 'Today\'s limit was reached' ), 'the panel says so' );
	ZEST_History_Copy::press( 1, 'again' );
	ok( 0 === strpos( panel()['say'], 'On: checking everything again since' ), 'a person asked for everything' );
	HistSite::runs( 14 );
	same( 'one too many', HistSite::$store->open( 'estimate', '501' )['notes'], 'a whole comparison has no such limit' );
	ok( panel()['good'], 'and ends: ' . panel()['say'] . ' ' . notes());
} );

check( 'many documents: read by day and page, each once', function () {
	HistBooks::$page = 10;
	for ( $i = 0; $i < 60; $i++ ) {
		HistBooks::estimate( (string) ( 1000 + $i ), array( 'create_date' => $i < 25 ? '2026-02-03' : '2025-0' . ( 1 + $i % 9 ) . '-10' ) );
	}
	HistSite::on();
	HistSite::runs( 40 );
	HistBooks::$page = 100;
	same( 60, count( array_filter( HistSite::$store->rows, static function ( $x ) { return 30 === $x['grade']; } ) ), 'all sixty, whole' );
	same( 60, array_sum( HistSite::$store->puts ), 'and none was sent twice' );
	ok( HistSite::state()['walk']['done'] > 0, 'the walk has ended' );
} );

finish();
