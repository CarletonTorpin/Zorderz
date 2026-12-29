<?php
/**
 * Stock: "Auto-deduct from billed jobs", with a billing system that answers in pages.
 *
 *   what counts   paid, partly paid and collected-by-itself invoices; never a draft or an unpaid one; a line taken back is
 *                 taken off again;
 *   from when     the start day, never the years before it: the day this version came, or the day the switch was turned on
 *                 when nothing had been read lately, or the day a person chose;
 *   once          the same invoice again takes nothing more, though the catalog has changed since; a payment that comes weeks
 *                 after the invoice's date is found;
 *   put right     an invoice that is changed, deleted or no longer paid brings the ledger to what it says now;
 *   changed here  an invoice this site itself changed, of which the billing system does not say that it changed, is looked at
 *                 once; a link that was put on it takes nothing off again;
 *   honest        a page that does not come is said, and the date does not move; every page is read; a read that ends in the
 *                 middle leaves nothing half done for good.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-stock-sweep.php
 */

$GLOBALS['now'] = '2026-06-15 09:00:00';
/** The site's clock: the test's. */
function current_time( $f, $gmt = 0 ) { return gmdate( 'mysql' === $f ? 'Y-m-d H:i:s' : $f, strtotime( $GLOBALS['now'] . ' UTC' ) ); }
require __DIR__ . '/support/leads-groups-harness.php';

const ZSTOCK_APP_ID = 'stock';
function zstock_log( $m ) {}
/** What a Widget and a Lamp are made of; a business changes its catalog in the middle. */
class ZSTOCK_Catalog {
	public static $made = array( 'widget' => array( 'bracket' => 2, 'screw' => 4 ), 'lamp' => array( 'bulb' => 1 ) );
	public static function resolve_consumption( $name, $qty ) {
		$out = array();
		foreach ( self::$made[ strtolower( $name ) ] ?? array() as $id => $per ) {
			$out[] = array( 'item_id' => $id, 'quantity' => $qty * $per, 'uom' => 'each', 'source_line' => $name, 'qty_per_unit' => $per );
		}
		return $out;
	}
	public static function stock_item_ids() { return array( 'bracket', 'screw', 'bulb' ); }
	public static function view( $id, $state = array() ) { return array( 'id' => $id, 'name' => ucfirst( $id ), 'unit' => 'each', 'current_stock' => (float) ( $state['current_stock'] ?? 0 ), 'par_level' => 10, 'reorder_point' => 5, 'unit_cost' => 1 ); }
}
if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $a = 0, $b = 0 ) { return random_int( $a, $b ); }
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $x ) { return false; }
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
}
foreach ( array( 'db', 'orders', 'engine', 'sweep', 'own', 'admin' ) as $f ) {
	require_once __DIR__ . '/../../zorderz-apps/apps/stock/includes/class-zstock-' . $f . '.php';
}
$db = $GLOBALS['wpdb'];
$held = false;
$db->pdo->sqliteCreateFunction( 'GET_LOCK', function () use ( &$held ) { return $held ? 0 : 1; }, 2 );
$db->pdo->sqliteCreateFunction( 'RELEASE_LOCK', function () { return 1; }, 1 );
foreach ( array(
	'CREATE TABLE wp_zstock_ledger ( id INTEGER PRIMARY KEY AUTOINCREMENT, item_id TEXT, transaction_type TEXT, quantity_change REAL, reference_type TEXT, reference_id TEXT, reference_label TEXT, user_id INTEGER, notes TEXT, created_at TEXT )',
	'CREATE TABLE wp_zstock_stock ( item_id TEXT PRIMARY KEY, current_stock REAL DEFAULT 0, par_level REAL, reorder_point REAL, counted_at TEXT, updated_at TEXT )',
	"CREATE TABLE wp_zstock_sync_log ( id INTEGER PRIMARY KEY AUTOINCREMENT, source_invoice_id TEXT UNIQUE, invoice_date TEXT, items_count INTEGER DEFAULT 0, lines_key TEXT NOT NULL DEFAULT '', synced_at TEXT )",
) as $q ) {
	$db->pdo->query( $q );
}

/* ── the billing system: invoices, each with the day it last changed ── */
$books = array();
$asked = array();
$break = null;   // [ list, page ] that does not come
$per   = 2;      // invoices on a page
ZSTOCK_Sweep::$reader = function ( array $search, int $page ) use ( &$books, &$asked, &$break, &$per ) {
	$asked[] = $search + array( 'page' => $page );
	$vis     = (int) ( $search['vis_state'] ?? 0 );
	if ( $break === array( $vis, $page ) ) {
		throw new RuntimeException( 'Billing read failed (HTTP 502)' );
	}
	$hit = array_values( array_filter( $books, function ( $i ) use ( $search, $vis ) {
		return $vis === (int) $i['vis_state'] && ( ! isset( $search['date_min'] ) || $i['create_date'] >= $search['date_min'] ) && ( ! isset( $search['updated_min'] ) || $i['updated'] >= $search['updated_min'] );
	} ) );
	return array( 'items' => array_slice( $hit, ( $page - 1 ) * $per, $per ), 'pages' => max( 1, (int) ceil( count( $hit ) / $per ) ), 'total' => count( $hit ) );
};
$bill  = function ( int $id, string $day, array $lines, string $status = 'paid', array $more = array() ) use ( &$books ) {
	$books[ $id ] = $more + array( 'id' => $id, 'invoice_number' => (string) ( 1000 + $id ), 'create_date' => $day, 'updated' => $day, 'v3_status' => $status, 'vis_state' => 0,
		'lines' => array_map( function ( $l ) { return array( 'name' => $l[0], 'qty' => (string) $l[1] ); }, $lines ) );
};
$stock = function () use ( $db ): array {
	$out = array();
	foreach ( $db->get_results( 'SELECT item_id, SUM(quantity_change) AS n FROM wp_zstock_ledger GROUP BY item_id ORDER BY item_id', 'ARRAY_A' ) as $r ) {
		$out[ $r['item_id'] ] = (float) $r['n'];
	}
	return array_filter( $out );
};
$fresh = function ( string $day = '2026-06-15' ) use ( $db, &$books, &$asked, &$break, &$per ) {
	$books = $asked = array();
	$break = null;
	$per   = 2;
	foreach ( array( 'zstock_sweep_from', 'zstock_sweep_state', 'zstock_last_sync', 'zstock_auto_sync' ) as $o ) { delete_option( $o ); }
	foreach ( array( 'ledger', 'stock', 'sync_log' ) as $t ) { $db->pdo->query( 'DELETE FROM wp_zstock_' . $t ); }
	ZSTOCK_Catalog::$made = array( 'widget' => array( 'bracket' => 2, 'screw' => 4 ), 'lamp' => array( 'bulb' => 1 ) );
	$GLOBALS['now']       = $day . ' 09:00:00';
	ZSTOCK_Sweep::from();   // as the update leaves it
};
$sum = function ( array $r ): array { return array( $r['invoices_processed'], $r['invoices_corrected'], $r['items_consumed'], $r['error'] ); };

/* ── from the day it came, never the years before ── */
$fresh();
$bill( 1, '2023-02-01', array( array( 'Widget', 500 ) ) );
$bill( 2, '2026-06-14', array( array( 'Widget', 7 ) ), 'paid', array( 'updated' => '2026-06-15' ) );
$bill( 3, '2026-06-15', array( array( 'Widget', 3 ), array( 'Lamp', 1.5 ), array( 'Delivery', 1 ) ) );
update_option( 'zstock_last_sync', '2023-01-01 08:00:00' );   // the date an older version moved on, read after read
$r = ZSTOCK_Engine::run_consumption_sweep();
same( array( 1, 0, 3, '' ), $sum( $r ), 'years on, only what is dated from the start day' );
same( array( 'bracket' => -6.0, 'bulb' => -1.5, 'screw' => -12.0 ), $stock(), 'three widgets and one lamp and a half' );
same( 'Job invoice #1003', $db->get_var( 'SELECT reference_label FROM wp_zstock_ledger LIMIT 1' ), 'by the number people know' );
same( array( array( 'date_min' => '2026-06-15', 'page' => 1 ), array( 'date_min' => '2026-06-15', 'vis_state' => 2, 'page' => 1 ), array( 'date_min' => '2026-06-15', 'vis_state' => 1, 'page' => 1 ) ), $asked, 'the current, the archived and the deleted ones' );
ok( false !== strpos( implode( ' ', ZSTOCK_Sweep::page_words() ), 'dated from Jun 15, 2026 on. Older ones are left alone' ), 'the settings page says so', ZSTOCK_Sweep::page_words() );

/* ── once, and a late payment ── */
$bill( 4, '2026-06-16', array( array( 'Lamp', 2 ) ), 'sent' );
$GLOBALS['now'] = '2026-06-16 09:00:00';
same( array( 0, 0, 0, '' ), $sum( ZSTOCK_Sweep::run() ), 'the same again takes nothing more, and an unpaid one takes nothing' );
same( array( 'updated_min' => '2026-06-14', 'page' => 1 ), $asked[3], 'after the first time: what changed since the day before' );
$books[4]['v3_status'] = 'paid';
$books[4]['updated']   = '2026-07-20';
$GLOBALS['now']        = '2026-07-20 18:00:00';
same( array( 1, 0, 1, '' ), $sum( ZSTOCK_Sweep::run() ), 'paid five weeks after its date: found then' );
same( -3.5, $stock()['bulb'], 'and taken off' );

/* ── what is paid ── */
$fresh();
foreach ( array( 'paid', 'partial', 'autopaid', 'auto-paid', 'draft', 'sent', 'viewed', 'overdue', 'outstanding', 'disputed' ) as $i => $w ) {
	$bill( 10 + $i, '2026-06-15', array( array( 'Lamp', 1 ) ), $w );
}
$bill( 30, '2026-06-15', array( array( 'Lamp', 1 ) ), 'overdue', array( 'payment_status' => 'partial' ) );
$bill( 31, '2026-06-15', array( array( 'Lamp', 1 ) ), 'draft', array( 'payment_status' => 'paid' ) );
$bill( 32, '2026-06-15', array( array( 'Lamp', 1 ) ), 'paid', array( 'vis_state' => 2 ) );
same( array( 6, 0, 6, '' ), $sum( ZSTOCK_Sweep::run() ), 'paid, partly paid, collected by itself, partly paid and late, paid and archived; no draft and nothing unpaid' );
ok( count( $asked ) > 6, 'every page of every list is read', count( $asked ) );
same( null, ZSTOCK_Sweep::is_paid( array( 'id' => 1, 'status' => 4 ) ), 'a number says nothing here' );

/* ── a change is put right ── */
$fresh();
$bill( 1, '2026-06-15', array( array( 'Widget', 3 ) ) );
ZSTOCK_Sweep::run();
$books[1]['lines'][0]['qty'] = '5';
$books[1]['lines'][]         = array( 'name' => 'Lamp', 'qty' => '1' );
same( array( 0, 1, 3, '' ), $sum( ZSTOCK_Sweep::run() ), 'two more widgets and a lamp on the same invoice' );
same( array( 'bracket' => -10.0, 'bulb' => -1.0, 'screw' => -20.0 ), $stock(), 'the ledger is brought to it' );
$books[1]['lines'][] = array( 'name' => 'Widget', 'qty' => '-2' );
ZSTOCK_Sweep::run();
same( array( 'bracket' => -6.0, 'bulb' => -1.0, 'screw' => -12.0 ), $stock(), 'two taken back' );
$books[1]['v3_status'] = 'sent';
same( array( 0, 1, 3, '' ), $sum( ZSTOCK_Sweep::run() ), 'the payment was undone' );
same( array(), $stock(), 'and nothing is taken off for it' );
$books[1]['v3_status'] = 'paid';
ZSTOCK_Sweep::run();
$n = (int) $db->get_var( 'SELECT COUNT(*) FROM wp_zstock_ledger' );
$books[1]['vis_state'] = 1;
$books[1]['updated']   = '2026-06-15';
same( array( 0, 1, 3, '' ), $sum( ZSTOCK_Sweep::run() ), 'then the invoice was deleted' );
same( array( array(), $n + 3, 'The invoice was deleted.' ), array( $stock(), (int) $db->get_var( 'SELECT COUNT(*) FROM wp_zstock_ledger' ), $db->get_var( 'SELECT notes FROM wp_zstock_ledger ORDER BY id DESC LIMIT 1' ) ), 'given back by new rows: none is changed or removed' );
same( array( 0, 0, 0, '' ), $sum( ZSTOCK_Sweep::run() ), 'once' );
$used = array_column( ZSTOCK_Engine::forecast_usage( 90, 30 )['items'], 'avg_daily_usage', 'item_id' );
same( array( 0.0, 0.0, 0.0 ), array( $used['bracket'], $used['screw'], $used['bulb'] ), 'what was given back was not used, for the forecast too' );

/* ── the catalog changes, the past does not ── */
$fresh();
$bill( 1, '2026-06-15', array( array( 'Widget', 1 ) ) );
ZSTOCK_Sweep::run();
ZSTOCK_Catalog::$made['widget']['bracket'] = 9;
same( array( 0, 0, 0, '' ), $sum( ZSTOCK_Sweep::run() ), 'an invoice seen again with the same lines stands as it was counted' );

/* ── a page that does not come ── */
$fresh();
foreach ( range( 1, 5 ) as $i ) {
	$bill( $i, '2026-06-15', array( array( 'Lamp', 1 ) ) );
}
$break = array( 0, 3 );
$r     = ZSTOCK_Sweep::run();
same( array( 4, 0, 4, 'The billing system could not be read just now. It is tried again with the next read, from the same day.' ), $sum( $r ), 'four of five came: said' );
same( array( '', false ), array( ZSTOCK_Sweep::state()['done'], ZSTOCK_Sweep::state()['ok'] ), 'and the date does not move' );
ok( false !== strpos( ZSTOCK_Sweep::page_words()[1], 'could not be read' ), 'the settings page says it too' );
$break          = null;
$GLOBALS['now'] = '2026-06-18 09:00:00';
same( array( 1, 0, 1, '' ), $sum( ZSTOCK_Sweep::run() ), 'three days later the fifth is still found, and the four are not taken twice' );
same( '2026-06-18', ZSTOCK_Sweep::state()['done'], 'now it moves' );
$keep                 = ZSTOCK_Sweep::$reader;
ZSTOCK_Sweep::$reader = function () { return array( 'response' => 'something else' ); };
same( array( false, '2026-06-18' ), array( '' === ZSTOCK_Sweep::run()['error'], ZSTOCK_Sweep::state()['done'] ), 'an answer that is no list is not an empty list' );
ZSTOCK_Sweep::$reader = function () { return array( 'items' => array(), 'pages' => 51 ); };
ok( false !== strpos( ZSTOCK_Sweep::run()['error'], 'more than 5,000 invoices' ), 'too many at once is said' );
ZSTOCK_Sweep::$reader = null;
ok( false !== strpos( ZSTOCK_Sweep::run()['error'], 'is not connected' ), 'and a billing system that is not connected' );
ZSTOCK_Sweep::$reader = $keep;

/* ── a read that ends in the middle of an invoice ── */
$fresh();
$bill( 1, '2026-06-15', array( array( 'Widget', 1 ) ) );
$n        = 0;
$db->fail = function ( $sql ) use ( &$n ) { return false !== strpos( $sql, 'INSERT INTO wp_zstock_ledger' ) && 2 === ++$n; };
$r        = @ZSTOCK_Sweep::run();
$GLOBALS['leads_sql_errors'] = 0;
$db->fail = null;
ok( '' !== $r['error'] && array( 'bracket' => -2.0 ) === $stock(), 'one of two rows was written', $stock() );
same( array( 1, 0, 1, '' ), $sum( ZSTOCK_Sweep::run() ), 'the next read writes the one that is missing' );
same( array( 'bracket' => -2.0, 'screw' => -4.0 ), $stock(), 'and nothing twice' );
$held = true;
ok( false !== strpos( ZSTOCK_Sweep::run()['error'], 'being read already' ), 'two reads at once: the second waits its turn' );
$held = false;

/* ── the switch and the start day ── */
$fresh( '2026-01-10' );
$GLOBALS['now'] = '2026-06-15 09:00:00';
ZSTOCK_Sweep::switched( '', '1' );
same( '2026-06-15', ZSTOCK_Sweep::from(), 'turned on five months after the update: it starts today' );
ZSTOCK_Sweep::switched( '1', '1' );
$GLOBALS['now'] = '2026-06-20 09:00:00';
ZSTOCK_Sweep::run();
ZSTOCK_Sweep::switched( '', '1' );
same( array( '2026-06-15', '2026-06-20' ), array( ZSTOCK_Sweep::from(), ZSTOCK_Sweep::state()['done'] ), 'read by hand lately: turning it on goes on from there' );
$bill( 1, '2026-06-01', array( array( 'Lamp', 1 ) ) );
same( array( 0, 0, 0, '' ), $sum( ZSTOCK_Sweep::run() ), 'an invoice from before' );
foreach ( array( 'yesterday', '2026-13-40', '2027-01-01', '' ) as $bad ) {
	same( '2026-06-15', ZSTOCK_Sweep::sanitize_from( $bad ), "\"{$bad}\" is no start day" );
}
update_option( 'zstock_sweep_from', ZSTOCK_Sweep::sanitize_from( '2026-05-30' ) );
ZSTOCK_Sweep::switched( '', '1' );
same( '2026-05-30', ZSTOCK_Sweep::from(), 'a day a person chose stands, also when the switch is turned on with it' );
same( array( 1, 0, 1, '' ), $sum( ZSTOCK_Sweep::run() ), 'and is read from' );

/* ── a business with a source of its own ── */
$fresh();
$db->insert( 'wp_zstock_sync_log', array( 'source_invoice_id' => 'j-1', 'invoice_date' => '2026-05-01', 'items_count' => 1, 'synced_at' => '2026-05-01 10:00:00' ) );   // counted before the log kept a key
$db->insert( 'wp_zstock_ledger', array( 'item_id' => 'bulb', 'transaction_type' => 'JOB_CONSUMPTION', 'quantity_change' => -4, 'reference_type' => 'invoice', 'reference_id' => 'j-1' ) );
update_option( 'zstock_last_sync', '2026-06-10 14:30:00' );
$jobs  = array( array( 'id' => 'j-1', 'lines' => array( array( 'name' => 'Lamp', 'qty' => 5 ) ) ), array( 'id' => 'j-2', 'create_date' => '2025-01-01', 'lines' => array( array( 'name' => 'Lamp', 'qty' => 1 ) ) ), array( 'lines' => array() ) );
$since = '';
add_filter( 'zstock_consumption_invoices', function ( $none, $day ) use ( &$jobs, &$since ) { $since = $day; return $jobs; }, 10, 2 );
same( array( 1, 0, 1, '' ), $sum( ZSTOCK_Sweep::run() ), 'its list is taken as billed, whatever its dates' );
same( array( '2026-06-09', -5.0 ), array( $since, $stock()['bulb'] ), 'from the whole day before the last read; what was counted before stands' );
$jobs[0]['lines'][0]['qty'] = 6;
same( array( 0, 1, 1, '' ), $sum( ZSTOCK_Sweep::run() ), 'and is watched from now on' );
same( -7.0, $stock()['bulb'], 'six and one' );

/* ── invoices this site itself changed: the billing system does not move their time ── */
require_once __DIR__ . '/../../zorderz/inc/class-zdz-core-freshbooks.php';
$fresh();
remove_all_filters( 'zstock_consumption_invoices' );
$one = array();
$away = false;
ZSTOCK_Own::$reader = function ( string $id ) use ( &$books, &$one, &$away ) {
	$one[] = $id;
	return $away ? array( 'state' => 'failed', 'doc' => array() ) : ( isset( $books[ $id ] ) ? array( 'state' => 'found', 'doc' => $books[ $id ] ) : array( 'state' => 'none', 'doc' => array() ) );
};
$sent = function ( string $path, array $answer, int $code = 200, string $how = 'PUT' ) {
	ZSTOCK_Own::heard( array( 'response' => array( 'code' => $code ), 'body' => json_encode( array( 'response' => array( 'result' => $answer ) ) ) ), 'response', '', array( 'method' => $how, 'body' => '{}' ), 'https://api.freshbooks.com/accounting/account/ex/' . $path );
};
$ids  = function (): array { return array_column( ZSTOCK_Own::noted(), 'id' ); };
$bill( 1, '2026-06-15', array( array( 'Widget', 3 ) ), 'sent' );
$bill( 2, '2026-06-01', array( array( 'Widget', 9 ) ) );
$sent( 'invoices/invoices/1', array( 'invoice' => array( 'invoiceid' => 1 ) ) );
same( array(), $ids(), 'nobody reads billed jobs here: nothing is noted' );
update_option( 'zstock_auto_sync', '1' );
ZSTOCK_Sweep::run();
$GLOBALS['now'] = '2026-06-30 09:00:00';
ZSTOCK_Sweep::run();
$books[1]['v3_status'] = 'paid';   // paid through this site; "updated" stays as it was
$sum_of = function () use ( $sum, &$one ) { $one = array(); return $sum( ZSTOCK_Sweep::run() ); };
same( array( 0, 0, 0, '' ), $sum_of(), 'the lists never bring it' );
same( array(), $one, 'and nothing more is asked where nothing was changed here' );
$sent( 'payments/payments', array( 'payment' => array( 'id' => 5, 'invoiceid' => 1 ) ), 200, 'POST' );
$sent( 'payments/payments', array( 'payment' => array( 'id' => 5, 'invoiceid' => 1 ) ), 200, 'POST' );
$sent( 'invoices/invoices/2', array( 'invoice' => array( 'invoiceid' => 2 ) ) );
$sent( 'invoices/invoices/77', array( 'invoice' => array( 'invoiceid' => 77 ) ) );
$sent( 'invoices/invoices/3', array( 'invoice' => array( 'invoiceid' => 3 ) ), 422 );
$sent( 'estimates/estimates/4', array( 'estimate' => array( 'estimateid' => 4 ) ) );
$sent( 'invoices/invoices/8', array( 'invoice' => array( 'invoiceid' => 8 ) ), 200, 'GET' );
$said = $ids();
sort( $said );
same( array( '1', '2', '77' ), $said, 'each invoice once; no refused change, no estimate, nothing that was only read' );
same( array( 1, 0, 2, '' ), $sum_of(), 'the paid one is taken off; the one dated before the start day is left, the one that is not there passed over' );
same( array( 'bracket' => -6.0, 'screw' => -12.0 ), $stock(), 'three widgets' );
same( array(), $ids(), 'looked at once' );
$books[1]['updated'] = '2026-06-30';
same( array( 0, 0, 0, '' ), $sum_of(), 'and nothing twice when the lists bring it after all' );

// a link on an invoice that was counted, after the catalog changed
ZSTOCK_Catalog::$made['widget'] = array( 'bracket' => 3 );
$put = function ( ...$lines ) use ( &$books, $sent ) {
	$books[1]['lines'] = $lines;
	$sent( 'invoices/invoices/1', array( 'invoice' => array( 'invoiceid' => 1 ) ) );
};
$books[1]['updated'] = '2026-06-15';
$w    = array( 'name' => 'Widget', 'qty' => '3' );
$pay  = array( 'name' => 'Pay online', 'qty' => '0' );
$link = array( 'name' => 'Receipt', 'qty' => '1' );
$put( $w, $pay, $link );
same( array( 0, 0, 0, '' ), $sum_of(), 'two links beside it: what was taken off stands, though a widget is made of other things now' );
same( array( '1' ), $one, 'it was looked at' );
same( array( 0, 0, 0, '' ), $sum_of(), 'and stands after that' );
$put( $w, $pay, $link, array( 'name' => 'Lamp', 'qty' => '2' ) );
same( array( 0, 1, 3, '' ), $sum_of(), 'a line that uses something is a change' );
same( array( 'bracket' => -9.0, 'bulb' => -2.0 ), $stock(), 'put right by the catalog of now, as with every change' );

// the billing system does not answer, or not with the whole invoice
$away = true;
$put( $w );
$r = ZSTOCK_Sweep::run();
ok( false !== strpos( $r['error'], 'changed here could not be read' ), 'it is said', $r );
same( array( '1' ), $ids(), 'and kept for the next read' );
$away = false;
$whole = $books[1];
unset( $books[1]['lines'] );
ok( '' !== $sum_of()[3], 'an answer without the lines is no invoice of nothing' );
$books[1] = $whole;
unset( $books[1]['v3_status'] );
ok( '' !== $sum_of()[3], 'nor is one without a word of its payment a paid one' );
same( array( 'bracket' => -9.0, 'bulb' => -2.0 ), $stock(), 'nothing moved' );
$books[1] = $whole;
same( array( 0, 1, 1, '' ), $sum_of(), 'then it is put right' );
$again = false;
$was_reader = ZSTOCK_Own::$reader;
ZSTOCK_Own::$reader = function ( string $id ) use ( $was_reader, $sent, &$again ) {
	$r = $was_reader( $id );
	if ( ! $again ) { $again = true; $sent( 'invoices/invoices/1', array( 'invoice' => array( 'invoiceid' => 1 ) ) ); }
	return $r;
};
$sent( 'invoices/invoices/1', array( 'invoice' => array( 'invoiceid' => 1 ) ) );
ZSTOCK_Sweep::run();
same( array( '1' ), $ids(), 'changed once more while it was read: looked at once more' );
ZSTOCK_Own::$reader = $was_reader;
$books[1]['vis_state'] = 1;
unset( $books[1]['lines'] );
same( array( 0, 1, 1, '' ), $sum_of(), 'deleted here' );
same( array(), $stock(), 'and everything is back' );
$db->query( $db->prepare( "UPDATE wp_options SET option_value = '1000.5' WHERE option_name = %s", ZSTOCK_Own::PREFIX . '1' ) );
$away = true;
$sent( 'invoices/invoices/6', array( 'invoice' => array( 'invoiceid' => 6 ) ) );
$db->query( "UPDATE wp_options SET option_value = '1000.5'" );
ZSTOCK_Sweep::run();
same( array(), $ids(), 'one that could not be read for days is let go' );
$away = false;
foreach ( array( 91, 92, 93 ) as $k ) {   // the billing system never gives these with their lines
	$bill( $k, '2026-06-20', array( array( 'Widget', 1 ) ) );
	unset( $books[ $k ]['lines'] );
	$books[ $k ]['updated'] = '2026-01-01';
	$sent( 'invoices/invoices/' . $k, array( 'invoice' => array( 'invoiceid' => $k ) ) );
	$db->query( $db->prepare( 'UPDATE wp_options SET option_value = %s WHERE option_name = %s', ( time() - 600 + $k ) . '.1', ZSTOCK_Own::PREFIX . $k ) );
}
$bill( 94, '2026-06-20', array( array( 'Lamp', 1 ) ) );
$books[94]['updated'] = '2026-01-01';
$sent( 'invoices/invoices/94', array( 'invoice' => array( 'invoiceid' => 94 ) ) );
$sum_of();
$sum_of();
ok( ! in_array( '94', $ids(), true ) && 3 === count( $ids() ), 'three that never come do not hold up the one behind them', $ids() );
foreach ( array( 91, 92, 93, 94 ) as $k ) { unset( $books[ $k ] ); }
$sum_of();
same( array(), $ids(), 'and are let go once they are gone there' );
$sent( 'invoices/invoices/6', array( 'invoice' => array( 'invoiceid' => 6 ) ) );
add_filter( 'zstock_consumption_invoices', function () { return array(); } );
ZSTOCK_Sweep::run();
same( array(), $ids(), 'a business with a source of its own: the billing system is not asked' );

leads_harness_done( 'what paid invoices take off the shelf' );
