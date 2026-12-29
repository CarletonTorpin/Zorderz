<?php
/**
 * A small site for the tests of the sealed history (ZEST_History_Copy): WordPress' hooks, options, cron and HTTP as they work
 * together, over an in-memory SQLite database; the documents gateway's hist.* half; FreshBooks with estimates and invoices; and
 * Commission's copy of the invoices. The app's own classes are the real ones.
 *
 * For a script with a process of its own: it declares functions the other suites stand in for differently.
 *
 *   HistSite      sets the site up; its clock; one run of the job; what was logged
 *   HistBooks     FreshBooks: documents as it answers them, its lists by day and page, changes that do not move `updated`
 *   HistStore     hist.put / get / find / stats as the gateway answers them, with ways to be old, lost, replaced or put back
 *   HistInvoices  Commission's invoice copy, as ZCC_Invoice_Copy_Bridge hands it out
 *   HistDb        $wpdb
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

/* ── WordPress' hooks ─────────────────────────────────────────────────────── */

$GLOBALS['hist_hooks'] = array();
$GLOBALS['hist_doing'] = array();

function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['hist_hooks'][ $hook ][ $prio ][] = array( $cb, $args );
	return true;
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { return add_filter( $hook, $cb, $prio, $args ); }
function remove_filter( $hook, $cb, $prio = 10 ) {
	foreach ( $GLOBALS['hist_hooks'][ $hook ][ $prio ] ?? array() as $i => $x ) {
		if ( $x[0] === $cb ) {
			unset( $GLOBALS['hist_hooks'][ $hook ][ $prio ][ $i ] );
			return true;
		}
	}
	return false;
}
function has_filter( $hook, $cb = false ) { return ! empty( $GLOBALS['hist_hooks'][ $hook ] ); }
function hist_run( $hook, array $args, bool $filter ) {
	$GLOBALS['hist_doing'][] = $hook;
	$by                      = $GLOBALS['hist_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			$r = call_user_func_array( $x[0], array_slice( $args, 0, $x[1] ) );
			if ( $filter ) {
				$args[0] = $r;
			}
		}
	}
	array_pop( $GLOBALS['hist_doing'] );
	return $args[0] ?? null;
}
function apply_filters( $hook, $value = null, ...$args ) { return hist_run( $hook, array_merge( array( $value ), $args ), true ); }
function do_action( $hook, ...$args ) { hist_run( $hook, $args, false ); }
function doing_action( $hook = null ) { return in_array( $hook, $GLOBALS['hist_doing'], true ); }

/* ── options, kept in the database as WordPress keeps them ─────────────────── */

function get_option( $k, $d = false ) {
	global $wpdb;
	$v = $wpdb instanceof HistDb ? $wpdb->option( $k ) : null;
	if ( null === $v ) {
		return $GLOBALS['zdz_test_options'][ $k ] ?? $d;
	}
	$x = 1 === preg_match( '/^(?:a|s|i|b|d):|^N;/', $v ) ? @unserialize( $v, array( 'allowed_classes' => false ) ) : $v; // sentinel:allow a stand-in for get_option() in tests, no classes
	return false === $x && 'b:0;' !== $v ? $v : $x;
}
function update_option( $k, $v, $autoload = null ) {
	global $wpdb;
	$wpdb->keep_option( $k, is_array( $v ) ? serialize( $v ) : (string) $v );
	return true;
}
function add_option( $k, $v = '', $deprecated = '', $autoload = true ) { return null === $GLOBALS['wpdb']->option( $k ) && update_option( $k, $v ); }
function delete_option( $k ) {
	$GLOBALS['wpdb']->forget_option( $k );
	unset( $GLOBALS['zdz_test_options'][ $k ] );
	return true;
}

/* ── its cron ──────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_cron'] = array();
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['zdz_test_cron'][ $hook ] ?? array() as $e ) {
		if ( $args === $e['args'] ) {
			return $e['at'];
		}
	}
	return false;
}
function wp_schedule_event( $at, $every, $hook, $args = array() ) { $GLOBALS['zdz_test_cron'][ $hook ][] = compact( 'at', 'every', 'args' ); return true; }
function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['zdz_test_cron'][ $hook ][] = compact( 'at', 'args' ); return true; }
function wp_unschedule_hook( $hook ) { unset( $GLOBALS['zdz_test_cron'][ $hook ] ); return 1; }
function wp_clear_scheduled_hook( $hook, $args = array() ) { return wp_unschedule_hook( $hook ); }

/* ── its HTTP: WordPress' own filters around it, and the action after it ───── */

function wp_remote_request( $url, $args = array() ) {
	$args = apply_filters( 'http_request_args', $args + array( 'method' => 'GET', 'redirection' => 5, 'body' => null ), $url );
	$pre  = apply_filters( 'pre_http_request', false, $args, $url );
	if ( false !== $pre ) {
		return $pre;
	}
	$r = HistBooks::answer( (string) $url, $args );
	do_action( 'http_api_debug', $r, 'response', 'Requests', $args, $url );
	return $r;
}
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }

/** The platform's settings: a FreshBooks that is connected. */
class ZDZ_Core_Settings {
	public static $connected = true;
	public static function secret_fields(): array { return array( 'fb_access_token', 'fb_refresh_token' ); }
	public static function get_credential( string $key ): string { return ''; }
	public static function get_fb_client_id(): string { return self::$connected ? 'example-client' : ''; }
	public static function get_fb_client_secret(): string { return self::$connected ? 'example-client-secret' : ''; }
	public static function get_fb_access_token(): string { return self::$connected ? 'example-access-1' : ''; }
	public static function get_fb_refresh_token(): string { return self::$connected ? 'example-refresh-1' : ''; }
	public static function get_fb_account_id(): string { return self::$connected ? 'exAcct' : ''; }
}
/** The one place that renews the sign-in. It counts who asked. */
class ZDZ_Token_Service {
	public static $asked = 0;
	public static function refresh( ...$a ) { self::$asked++; return null; }
}

/** The assistant's ledger: when it last read the billing system, and what it is told to. */
class ZANA_Ledger {
	/** Unix; null: just now. */
	public static $read = null;
	public static function coverage(): array {
		return array( 'estimates' => array( 'last_ok' => gmdate( 'Y-m-d H:i:s', (int) ( self::$read ?? HistSite::$now ) ), 'loaded_from' => null ) );
	}
}

require_once dirname( __DIR__, 2 ) . '/bootstrap-unit.php';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-sealed.php';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-core-freshbooks.php';
require_once __DIR__ . '/desk-core-doubles.php';
require_once dirname( __DIR__, 3 ) . '/zorderz-apps/apps/estimate/includes/class-zest-book.php';

/** Estimates' table can tell a test record of an account in Privacy View. */
final class HistPrivacy {
	public static function has_col(): bool { return true; }
}

/* ── $wpdb ─────────────────────────────────────────────────────────────────── */

final class HistDb {
	public $prefix        = 'wp_';
	public $options       = 'wp_options';
	public $usermeta      = 'wp_usermeta';
	public $insert_id     = 0;
	public $last_error    = '';
	public $last_query    = '';
	public $last_result   = array();
	public $rows_affected = 0;
	public $num_rows      = 0;
	/** @var string[] words: a statement that holds one of them fails */
	public $broken = array();
	/** @var string[] every statement */
	public $log = array();
	/** @var callable|null told of each statement before it runs */
	public $before = null;
	private $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
		$text = static function ( string $names ): string {
			return implode( ', ', array_map( static function ( $n ) { return $n . " TEXT DEFAULT ''"; }, explode( ' ', $names ) ) );
		};
		foreach ( array(
			'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT )',
			'CREATE TABLE wp_zest_estimates ( id INTEGER PRIMARY KEY AUTOINCREMENT, created_by INTEGER DEFAULT 0, sent_at TEXT, accepted_at TEXT, pv_test INTEGER DEFAULT 0, converted_invoice_id INTEGER DEFAULT 0, billing_status INTEGER DEFAULT 0, '
				. $text( 'customer_name customer_org customer_email customer_phone customer_street customer_city customer_state customer_zip salesperson billing_doc_id billing_doc_num billing_cust_id billing_invoice_id billing_invoice_num items_json notes terms reference status doc_type accepted_source accepted_by discount_type discount_value tax_amount shipping_amount' ) . ", created_at TEXT DEFAULT '2026-01-05 10:00:00' )",
			'CREATE TABLE wp_zest_client_index ( client_id INTEGER, ' . $text( 'email mob_phone home_phone bus_phone fname lname organization' ) . ' )',
			'CREATE TABLE wp_zana_ledger_estimates ( estimate_id INTEGER PRIMARY KEY, customer_id INTEGER DEFAULT 0, amount REAL DEFAULT 0, accepted INTEGER DEFAULT 0, invoiced INTEGER DEFAULT 0, vis_state INTEGER DEFAULT 0, '
				. $text( 'estimate_number customer_name city est_date status_label fb_updated rep_code synced_at mix' ) . ' )',
			'CREATE TABLE wp_zana_ledger_invoices ( invoice_id INTEGER PRIMARY KEY, estimate_id INTEGER DEFAULT 0, vis_state INTEGER DEFAULT 0, ' . $text( 'invoice_number' ) . ' )',
		) as $sql ) {
			$this->pdo->query( $sql );
		}
	}

	public function option( string $k ): ?string {
		$st = $this->pdo->query( 'SELECT option_value FROM wp_options WHERE option_name = ' . $this->pdo->quote( $k ) );
		$v  = $st->fetchColumn();
		return false === $v ? null : (string) $v;
	}
	public function keep_option( string $k, string $v ): void {
		$this->pdo->query( 'INSERT INTO wp_options (option_name, option_value) VALUES (' . $this->pdo->quote( $k ) . ', ' . $this->pdo->quote( $v ) . ') ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value' );
	}
	public function forget_option( string $k ): void { $this->pdo->query( 'DELETE FROM wp_options WHERE option_name = ' . $this->pdo->quote( $k ) ); }

	public function suppress_errors( $on = true ) { return false; }
	public function get_charset_collate() { return ''; }
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function prepare( $sql, ...$args ) {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? array_values( $args[0] ) : $args;
		$i    = 0;
		return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : $this->pdo->quote( (string) $v ) );
		}, $sql );
	}

	private static function dialect( string $sql ): string {
		if ( preg_match( "/^SHOW COLUMNS FROM `?(\w+)`?(?: LIKE '([^']*)')?/", $sql, $m ) ) {
			return "SELECT name AS Field FROM pragma_table_info('" . $m[1] . "')" . ( isset( $m[2] ) ? " WHERE name = '" . stripslashes( $m[2] ) . "'" : '' );
		}
		if ( preg_match( "/^SHOW TABLES LIKE '([^']*)'/", $sql, $m ) ) {
			return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . stripslashes( $m[1] ) . "'";
		}
		$sql = 0 === strpos( $sql, 'CREATE TABLE' ) ? preg_replace( array( '/,\s*KEY \w+ \([^)]*\)/', '/INT\(\d+\)(?: UNSIGNED)?/' ), array( '', 'INT' ), $sql ) : $sql;
		$sql = str_replace( array( 'INSERT IGNORE', 'ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', 'AS UNSIGNED', 'AS SIGNED' ), array( 'INSERT OR IGNORE', 'ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value', 'AS INTEGER', 'AS INTEGER' ), $sql );
		return preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql );
	}

	private function run( string $sql ) {
		$this->log[]      = $sql;
		$this->last_query = $sql;
		$this->last_error = '';
		if ( $this->before ) {
			call_user_func( $this->before, $sql );
		}
		foreach ( $this->broken as $w ) {
			if ( false !== strpos( $sql, $w ) ) {
				$this->last_error = 'the database is away';
				return null;
			}
		}
		try {
			return $this->pdo->query( self::dialect( $sql ) );
		} catch ( \PDOException $e ) {
			$this->last_error = $e->getMessage();
			HistSite::$errors[] = $e->getMessage() . ' in ' . $sql;
			return null;
		}
	}
	public function get_results( $sql, $out = null ) {
		$st                = $this->run( (string) $sql );
		$this->last_result = $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : array();
		$this->num_rows    = count( $this->last_result );
		return $st ? $this->last_result : null;
	}
	public function get_var( $sql ) {
		$r = $this->get_results( $sql );
		return $r ? array_values( $r[0] )[0] : null;
	}
	public function get_row( $sql, $out = null ) { return $this->get_results( $sql )[0] ?? null; }
	public function get_col( $sql ) { return array_map( 'current', (array) $this->get_results( $sql ) ); }
	public function query( $sql ) {
		$st                  = $this->run( (string) $sql );
		$this->rows_affected = $st ? $st->rowCount() : 0;
		return $st ? $this->rows_affected : false;
	}
	public function insert( $table, $data, $fmt = null ) {
		$n = $this->query( 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( function ( $v ) { return null === $v ? 'NULL' : $this->pdo->quote( (string) $v ); }, $data ) ) . ')' );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $n;
	}

	/** The history's rows: "e:501" => row. */
	public function history(): array {
		$out = array();
		foreach ( $this->pdo->query( 'SELECT * FROM wp_zest_history ORDER BY kind, doc_id' )->fetchAll( PDO::FETCH_ASSOC ) as $r ) {
			$out[ $r['kind'] . ':' . $r['doc_id'] ] = $r;
		}
		return $out;
	}
	public function drop( string $table ): void { $this->pdo->query( 'DROP TABLE ' . $table ); }
	public function raw( string $sql ): void { $this->pdo->query( $sql ); }
}

/* ── the store ─────────────────────────────────────────────────────────────── */

final class HistStore {
	public $rows  = array();   // "invoice 9001" => item + { version, seq }
	public $epoch = 'epoch-1';
	public $seq   = 0;
	/** '' | old (no hist.* at all) | nodb | down | lost (done, and no answer) | rubbish | short (answers for one fewer) */
	public $is   = '';
	public $puts = array();    // how many documents each hist.put carried
	public $ops  = array();
	/** @var callable|null told of every item before it is judged */
	public $seen = null;

	public function answer( string $op, array $a ) {
		$this->ops[] = $op;
		if ( 'old' === $this->is ) { return 'unknown_op'; }
		if ( 'nodb' === $this->is ) { return 'history_not_configured'; }
		switch ( $op ) {
			case 'hist.put':
				return $this->put( $a['items'] );
			case 'hist.get':
				$x = $this->rows[ $a['kind'] . ' ' . $a['fb_id'] ] ?? null;
				return null === $x ? 'not_found' : array( 'row' => array_diff_key( $x, array( 'body' => 1, 'number_key' => 1 ) ), 'body' => $x['body'] );
			case 'hist.find':
				return array( 'rows' => array_values( array_filter( $this->rows, static function ( $x ) use ( $a ) { return $a['kind'] === $x['kind'] && $a['number_key'] === $x['number_key']; } ) ) );
			case 'hist.stats':
				$by = array();
				foreach ( $this->rows as $x ) {
					$k        = $x['kind'] . $x['grade'] . $x['has_lines'];
					$by[ $k ] = array( 'kind' => $x['kind'], 'grade' => $x['grade'], 'has_lines' => $x['has_lines'], 'n' => ( $by[ $k ]['n'] ?? 0 ) + 1 );
				}
				return array( 'epoch' => $this->epoch, 'seq' => $this->seq, 'rows' => count( $this->rows ), 'by' => array_values( $by ), 'kids' => array() );
		}
		return 'unknown_op';
	}

	private function put( array $items ): array {
		$this->puts[] = count( $items );
		$this->seq++;
		$out = array();
		foreach ( $items as $i => $x ) {
			if ( $this->seen ) {
				$why = call_user_func( $this->seen, $x );
				if ( is_string( $why ) ) {
					$out[] = array( 'i' => $i, 'r' => 'bad', 'why' => $why );
					continue;
				}
			}
			foreach ( array( 'label', 'body' ) as $k ) {
				if ( 1 !== preg_match( '#^s1:[A-Za-z0-9+/]+={0,2}\z#', $x[ $k ] ) ) {
					HistSite::$errors[] = 'a ' . $k . ' came unsealed';
				}
			}
			$k   = $x['kind'] . ' ' . $x['fb_id'];
			$had = $this->rows[ $k ] ?? null;
			if ( null === $had ) {
				$r = 'new';
			} elseif ( $had['grade'] === $x['grade'] && $had['fb_updated'] === $x['fb_updated'] && $had['body_hash'] === $x['body_hash'] ) {
				$r = 'same';
			} else {
				$r = ZEST_History_Row::wins( $x['grade'], $x['fb_updated'], $had['grade'], $had['fb_updated'] ) ? 'changed' : 'older';
			}
			if ( in_array( $r, array( 'new', 'changed' ), true ) ) {
				$this->rows[ $k ] = $x + array( 'seq' => $this->seq );
			}
			$out[] = array( 'i' => $i, 'r' => $r, 'id' => 'h_' . $i, 'grade' => $this->rows[ $k ]['grade'], 'fb_updated' => $this->rows[ $k ]['fb_updated'] );
		}
		return array( 'epoch' => $this->epoch, 'seq' => $this->seq, 'results' => 'short' === $this->is ? array_slice( $out, 1 ) : $out );
	}

	/** A document as it is there, opened with the site's key; null for none. */
	public function open( string $kind, string $id ): ?array {
		$x = $this->rows[ $kind . ' ' . $id ] ?? null;
		return null === $x ? null : ZEST_Docs_Gate::unseal( $x['body'] );
	}
	/** What anybody who can read the database reads: everything but the sealed texts. */
	public function readable(): string {
		return (string) json_encode( array_map( static function ( $x ) { return array_diff_key( $x, array( 'body' => 1, 'label' => 1, 'body_hash' => 1, 'number_key' => 1 ) ); }, $this->rows ) );
	}
}

/* ── FreshBooks ────────────────────────────────────────────────────────────── */

final class HistBooks {
	public static $estimates = array();
	public static $invoices  = array();
	/** Every request that reached it: [ method, address ]. */
	public static $asked = array();
	/** An HTTP status it answers everything with, 0 for "no answer", null: it works. */
	public static $fault = null;
	/** One document whose read by its id gets such an answer, whatever becomes of the others: id => status, 0 for "no answer". Or a day: every list with that day in it. */
	public static $sick = array();
	/** Does its answer to a change carry the lines? */
	public static $answers_lines = true;
	/** Documents a page holds at most (it says 100). */
	public static $page = 100;

	public static function reset(): void {
		self::$estimates     = array();
		self::$invoices      = array();
		self::$asked         = array();
		self::$fault         = null;
		self::$sick          = array();
		self::$answers_lines = true;
	}

	/** One of its documents, neutral but for what is given. */
	public static function doc( string $kind, string $id, array $over = array() ): array {
		$lines = $over['lines'] ?? array( self::line( 'Widget', 'blue', 2, 100.0 ) );
		$total = 0.0;
		foreach ( $lines as $l ) {
			$total += (float) $l['amount']['amount'];
		}
		$inv = 'invoice' === $kind;
		$d   = $over + array(
			'id'               => (int) $id,
			$kind . 'id'       => (int) $id,
			$kind . '_number'  => 'N' . $id,
			'customerid'       => 77,
			'fname'            => 'Morgan',
			'lname'            => 'Example',
			'organization'     => '',
			'street'           => '1 Example Street',
			'street2'          => '',
			'city'             => 'Exampleville',
			'province'         => 'EX',
			'code'             => '00000',
			'country'          => '',
			'email'            => '',
			'create_date'      => '2026-02-03',
			'updated'          => '2026-02-03 09:00:00',
			'notes'            => '',
			'terms'            => '',
			'po_number'        => '',
			'vis_state'        => 0,
			'currency_code'    => 'USD',
			'amount'           => array( 'amount' => number_format( $total, 2, '.', '' ), 'code' => 'USD' ),
			'discount_total'   => array( 'amount' => '0.00', 'code' => 'USD' ),
			'lines'            => $lines,
		) + ( $inv ? array( 'v3_status' => 'sent', 'due_date' => '2026-03-03', 'paid' => array( 'amount' => '0.00', 'code' => 'USD' ), 'outstanding' => array( 'amount' => number_format( $total, 2, '.', '' ), 'code' => 'USD' ), 'estimateid' => 0 ) : array( 'ui_status' => 'sent' ) );
		return $d;
	}
	public static function line( string $name, string $desc, $qty, float $rate ): array {
		return array( 'name' => $name, 'description' => $desc, 'qty' => (string) $qty, 'unit_cost' => array( 'amount' => number_format( $rate, 2, '.', '' ), 'code' => 'USD' ), 'amount' => array( 'amount' => number_format( $qty * $rate, 2, '.', '' ), 'code' => 'USD' ) );
	}
	/** An estimate it has. */
	public static function estimate( string $id, array $over = array() ): array { return self::$estimates[ $id ] = self::doc( 'estimate', $id, $over ); }
	public static function invoice( string $id, array $over = array() ): array { return self::$invoices[ $id ] = self::doc( 'invoice', $id, $over ); }
	/** A person changes a document there: its time moves. */
	public static function edited( string $kind, string $id, array $over, string $at ): void {
		$all        = 'invoice' === $kind ? 'invoices' : 'estimates';
		$d          = self::${$all}[ $id ];
		$lines      = $over['lines'] ?? $d['lines'];
		$d          = array_diff_key( $over + $d, isset( $over['lines'] ) && ! isset( $over['amount'] ) ? array( 'amount' => 1, 'outstanding' => 1 ) : array() );
		self::${$all}[ $id ] = self::doc( $kind, $id, array( 'updated' => $at, 'lines' => $lines ) + $d );
	}

	private static function http( int $code, array $data ): array { return array( 'response' => array( 'code' => $code ), 'body' => (string) json_encode( $data ) ); }

	public static function answer( string $url, array $args ) {
		self::$asked[] = array( $args['method'], $url );
		if ( 0 === self::$fault ) { return new WP_Error( 'http_request_failed', 'timed out' ); }
		if ( null !== self::$fault ) { return self::http( self::$fault, array( 'message' => 'no' ) ); }
		if ( 1 !== preg_match( '#^https://api\.freshbooks\.com/accounting/account/exAcct/(estimate|invoice)s/\1s(?:/(\d+))?(?:\?(.*))?\z#', $url, $m ) ) { return self::http( 404, array( 'message' => 'no such place' ) ); }
		$kind = $m[1];
		$all  = &self::${ $kind . 's' };
		$id   = $m[2] ?? '';
		if ( 'GET' !== $args['method'] ) {
			$in = json_decode( (string) $args['body'], true )[ $kind ];
			$id = '' !== $id ? $id : (string) ( 700 + count( $all ) );
			$d  = $all[ $id ] ?? array();
			if ( isset( $in['lines'] ) ) {
				$in['lines'] = array_map( static function ( $l ) { return self::line( (string) $l['name'], (string) ( $l['description'] ?? '' ), $l['qty'], (float) $l['unit_cost']['amount'] ); }, $in['lines'] );
				unset( $d['amount'], $d['outstanding'] );
			}
			$all[ $id ] = self::doc( $kind, $id, $in + $d );   // `updated` stays: a program's change does not move it
			$say        = $all[ $id ];
			if ( ! self::$answers_lines ) { unset( $say['lines'] ); }
			return self::http( 200, array( 'response' => array( 'result' => array( $kind => $say ) ) ) );
		}
		if ( isset( self::$sick[ $id ] ) ) { return 0 === self::$sick[ $id ] ? new WP_Error( 'http_request_failed', 'timed out' ) : self::http( self::$sick[ $id ], array( 'message' => 'no' ) ); }
		if ( '' !== $id ) {
			return isset( $all[ $id ] ) ? self::http( 200, array( 'response' => array( 'result' => array( $kind => $all[ $id ] ) ) ) ) : self::http( 404, array( 'response' => array( 'errors' => array( array( 'message' => 'not found' ) ) ) ) );
		}
		$q = array();
		foreach ( explode( '&', $m[3] ?? '' ) as $p ) {
			list( $k, $v )         = explode( '=', $p, 2 ) + array( 1 => '' );
			$q[ rawurldecode( $k ) ] = rawurldecode( $v );
		}
		foreach ( self::$sick as $day => $code ) {
			if ( false !== strpos( (string) $day, '-' ) && $day >= $q['search[date_min]'] && $day <= $q['search[date_max]'] ) { return 0 === $code ? new WP_Error( 'http_request_failed', 'timed out' ) : self::http( $code, array( 'message' => 'no' ) ); }
		}
		$list = (int) ( $q['search[vis_state]'] ?? 0 );
		$hit  = array_values( array_filter( $all, static function ( $d ) use ( $q, $list ) { return $list === $d['vis_state'] && $d['create_date'] >= $q['search[date_min]'] && $d['create_date'] <= $q['search[date_max]']; } ) );
		$n    = min( self::$page, (int) $q['per_page'] );
		return self::http( 200, array( 'response' => array( 'result' => array( 'estimates' => array_slice( $hit, ( (int) $q['page'] - 1 ) * $n, $n ), 'pages' => (int) ceil( count( $hit ) / $n ), 'page' => (int) $q['page'], 'total' => count( $hit ) ) ) ) );
	}
}

/* ── Commission's copy of the invoices ─────────────────────────────────────── */

final class HistInvoices {
	public static $rows  = array();   // id => { doc, vis, stored }
	public static $state = 'yes';
	/** Until when it is up to date (unix); null: until just now. */
	public static $kept  = null;
	/** The copy reads what the billing system has. */
	public static function read( string $id, int $at ): void {
		$d                 = HistBooks::$invoices[ $id ];
		self::$rows[ $id ] = array( 'doc' => $d, 'vis' => $d['vis_state'], 'stored' => $at );
		ksort( self::$rows );
	}
	public static function copy_state(): string { return self::$state; }
	public static function kept_until(): int { return (int) ( self::$kept ?? HistSite::$now ); }
	public static function count_live(): ?int { return count( array_filter( self::$rows, static function ( $r ) { return 1 !== $r['vis']; } ) ); }
	private static function mark( string $id, array $r ): array {
		return array( 'id' => $id, 'hash' => sha1( (string) json_encode( $r['doc'] ) ), 'vis' => $r['vis'], 'stamp' => $r['doc']['updated'], 'stored' => $r['stored'], 'size' => strlen( (string) json_encode( $r['doc'] ) ) );
	}
	public static function marks_after( int $after, int $limit ): ?array {
		$out = array();
		foreach ( self::$rows as $id => $r ) {
			if ( (int) $id > $after && count( $out ) < $limit ) { $out[] = self::mark( (string) $id, $r ); }
		}
		return $out;
	}
	public static function marks( array $ids ): ?array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( self::$rows[ $id ] ) ) { $out[ $id ] = self::mark( (string) $id, self::$rows[ $id ] ); }
		}
		return $out;
	}
	public static function copies( array $ids ): ?array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( self::$rows[ $id ] ) ) { $out[ $id ] = array( '_vis' => self::$rows[ $id ]['vis'], '_stored' => self::$rows[ $id ]['stored'] ) + array_diff_key( self::$rows[ $id ]['doc'], array( 'vis_state' => 1 ) ); }
		}
		return $out;
	}
}

/* ── the site ──────────────────────────────────────────────────────────────── */

final class HistSite {
	public static $now    = 0.0;
	public static $tick   = 0.05;      // what every look at the clock costs
	/** @var string[] statements that failed though nothing was broken, documents that came unsealed */
	public static $errors = array();
	/** @var HistStore */
	public static $store;
	public static $desk;
	private static $log;

	/** A new site: the owner (1), an administrator (2), the office (3), a salesperson AA (4), a technician (5). The history is off. */
	public static function fresh(): void {
		if ( null === self::$log ) {
			self::$log = tempnam( sys_get_temp_dir(), 'hist' );
			ini_set( 'log_errors', '1' );
			ini_set( 'error_log', self::$log );
			register_shutdown_function( static function () { @unlink( HistSite::log_file() ); } );
		}
		file_put_contents( self::$log, '' );
		$GLOBALS['hist_hooks']    = array();
		$GLOBALS['zdz_test_cron'] = array();
		list( self::$desk )       = zdz_test_deskcore_start( array( 1 => array( 'administrator', 'OW', 'Alex' ), 2 => array( 'zdz_owner', '', 'Sam' ), 3 => array( 'zdz_admin', '', 'Riley' ), 4 => array( 'zdz_sales', 'AA', 'Jordan' ), 5 => array( 'zdz_tech', '', 'Casey' ) ) );
		$GLOBALS['wpdb']          = new HistDb();
		self::$now                = (float) time();
		self::$store              = new HistStore();
		foreach ( array( 'hist.put', 'hist.get', 'hist.find', 'hist.stats' ) as $op ) {
			self::$desk->say[ $op ] = static function ( $a ) use ( $op ) { return HistSite::$store->answer( $op, $a ); };
		}
		// a record of the desk, claimed and marked done with the billing system's own id
		self::$desk->say['fb.claim'] = static function ( $a, $store ) {
			$store->docs[ $a['id'] ] = array( 'fb_state' => 'sending', 'fb_tries' => (int) ( $store->docs[ $a['id'] ]['fb_tries'] ?? 0 ) + 1 ) + $store->docs[ $a['id'] ];
			return array( 'claimed' => true, 'tries' => $store->docs[ $a['id'] ]['fb_tries'] );
		};
		self::$desk->say['fb.done']  = static function ( $a, $store ) {
			$store->docs[ $a['id'] ] = array( 'fb_state' => 'done', 'fb_id' => $a['fb_id'], 'fb_number' => $a['fb_number'] ?? '' ) + $store->docs[ $a['id'] ];
			return array( 'ok' => true );
		};
		HistBooks::reset();
		HistInvoices::$rows          = array();
		HistInvoices::$state         = 'yes';
		HistInvoices::$kept          = null;
		ZDZ_Core_Settings::$connected = true;
		ZDZ_Token_Service::$asked    = 0;
		ZANA_Ledger::$read           = null;
		update_option( 'zdz_tok_fb_expires_at', (string) ( time() + 40000 ) );
		update_option( 'zdz_tok_fb_access_token', 'example-access-1' );
		ZEST_History_Copy::$copies   = 'HistInvoices';
		ZEST_History_Copy::$clock    = static function () { return HistSite::$now += HistSite::$tick; };
		ZEST_Desk_Old::$bridge       = 'HistNoBridge';
		ZEST_Desk_Old::$privacy      = 'HistPrivacy';
		self::request();
		ZEST_History_Copy::boot();
	}

	public static function log_file(): string { return (string) self::$log; }
	public static function log(): string { return (string) file_get_contents( self::$log ); }

	/** A new request begins. */
	public static function request(): void {
		zdz_test_deskcore_flush();
		ZEST_History_Copy::flush();
		ZEST_History_Copy::$began = self::$now;
	}

	/** The hooks of a site whose history is in this mode. */
	public static function boot(): void {
		foreach ( array( 'http_api_debug', 'zana_ledger_fb_items', ZEST_History_Copy::HOOK ) as $h ) {
			unset( $GLOBALS['hist_hooks'][ $h ] );
		}
		self::request();
		ZEST_History_Copy::boot();
	}

	/** Turned on by the owner, with the code of the key. */
	public static function on(): ?array {
		self::request();
		$no = ZEST_History_Copy::press( 1, 'on', ZEST_Docs_Gate::key_code() );
		self::boot();
		return $no;
	}

	/** One run, $later seconds after the last. */
	public static function run( int $later = 300 ): array {
		self::$now += $later;
		self::request();
		return ZEST_History_Copy::run();
	}
	/** Runs until nothing is left to do, or this many. */
	public static function runs( int $n = 12, int $later = 300 ): void {
		for ( $i = 0; $i < $n; $i++ ) {
			self::run( $later );
		}
	}

	/** The billing system's own page, handed on by the ledger. */
	public static function ledger_page( string $kind, array $docs ): void { do_action( 'zana_ledger_fb_items', $kind, $docs ); }

	/** A row of the ledger that says what FreshBooks says of this estimate. */
	public static function ledger_row( string $id, array $over = array() ): void {
		global $wpdb;
		$d = HistBooks::$estimates[ $id ];
		$wpdb->raw( 'DELETE FROM wp_zana_ledger_estimates WHERE estimate_id = ' . (int) $id );
		$wpdb->insert( 'wp_zana_ledger_estimates', $over + array( 'estimate_id' => $id, 'estimate_number' => $d['estimate_number'], 'customer_id' => $d['customerid'], 'customer_name' => trim( $d['fname'] . ' ' . $d['lname'] ), 'city' => $d['city'], 'est_date' => $d['create_date'],
			'amount' => $d['amount']['amount'], 'status_label' => $d['ui_status'], 'accepted' => 'accepted' === $d['ui_status'] ? 1 : 0, 'invoiced' => 'invoiced' === $d['ui_status'] ? 1 : 0, 'vis_state' => $d['vis_state'], 'fb_updated' => $d['updated'] ) );
	}

	/** This app changes a document in FreshBooks, as the edit window does. */
	public static function app_changes( string $kind, string $id, array $fields ): void {
		( new ZDZ_Core_FreshBooks() )->exchange( 'PUT', '/accounting/account/exAcct/' . $kind . 's/' . $kind . 's/' . $id, array(), array( $kind => $fields ) );
	}

	public static function state(): array { return (array) get_option( ZEST_History_Copy::STATE, array() ); }
	public static function press( int $uid, string $action, array $post = array() ): ZDZ_Test_DeskCore_Reply {
		ZEST_History_Copy::flush();
		return zdz_test_deskcore_press( $uid, $action, $post );
	}
}

/* ── one check after another ───────────────────────────────────────────────── */

$GLOBALS['hist_passed'] = 0;
$GLOBALS['hist_failed'] = 0;
function ok( $cond, string $what ): void {
	$GLOBALS[ $cond ? 'hist_passed' : 'hist_failed' ]++;
	if ( ! $cond ) {
		echo 'FAIL ' . $what . "\n";
	}
}
function same( $want, $got, string $what ): void {
	ok( $want === $got, $what . ( $want === $got ? '' : "\n     wanted " . json_encode( $want ) . "\n     got    " . json_encode( $got ) ) );
}
function check( string $what, callable $f ): void {
	HistSite::fresh();
	HistSite::$errors = array();
	try {
		$f();
	} catch ( \Throwable $e ) {
		ok( false, $what . ': ' . get_class( $e ) . ' ' . $e->getMessage() . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
	same( array(), HistSite::$errors, $what . ': every statement and document was in order' );
}
function finish(): void {
	echo $GLOBALS['hist_passed'] . ' checks passed, ' . $GLOBALS['hist_failed'] . " failed\n";
	exit( $GLOBALS['hist_failed'] ? 1 : 0 );
}
