<?php
/**
 * Stand-ins for the tests of Commission's invoice copy, on top of commission-doubles.php.
 *
 *   ZCC_Test_Copy_DB   a $wpdb whose SQL really runs, on an in-memory SQLite database made from the app's own CREATE TABLE
 *                      text, with the few things MySQL writes its own way translated (INSERT IGNORE, SHOW TABLES, LIKE with
 *                      its escape character, CAST … AS BINARY, LOCATE). A statement that matches $fail fails the way $wpdb
 *                      reports it.
 *   ZCC_Test_Copy      a site whose copy can be walked, heard, trusted and compared: a clock, the ledger's stamps, a full
 *                      walk in one call.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/commission-doubles.php';
foreach ( array( 'invoice-copy', 'copy-check', 'invoice-copy-bridge', 'paid-recent' ) as $zcc_part ) {
	require_once dirname( __DIR__, 3 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_part . '.php';
}

final class ZCC_Test_Copy_DB {

	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $last_error = '';
	public $insert_id  = 0;
	/** @var string[] every statement, in order */
	public $log = array();
	/** @var string a pattern; a statement that matches it fails */
	public $fail = '';
	/** @var bool is error printing off? */
	public $quiet = false;
	/** @var bool[] was it off at each write? */
	public $quiet_at_write = array();
	/** @var PDO */
	private $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
		$like = static function ( $pattern, $s, string $flags ): int {
			$re = '';
			for ( $i = 0, $n = strlen( (string) $pattern ); $i < $n; $i++ ) {
				$c = $pattern[ $i ];
				if ( '\\' === $c && $i + 1 < $n ) {
					$re .= preg_quote( $pattern[ ++$i ], '/' );
				} else {
					$re .= '%' === $c ? '.*' : ( '_' === $c ? '.' : preg_quote( $c, '/' ) );
				}
			}
			return null === $s ? 0 : preg_match( '/^' . $re . '$/s' . $flags, (string) $s );
		};
		$this->pdo->sqliteCreateFunction( 'like', static function ( $p, $s ) use ( $like ) { return $like( $p, $s, 'i' ); }, 2 );
		$this->pdo->sqliteCreateFunction( 'binary_like', static function ( $s, $p ) use ( $like ) { return $like( $p, $s, '' ); }, 2 );
		$this->pdo->sqliteCreateFunction( 'LOCATE', static function ( $needle, $s, $from = 1 ) {
			$at = stripos( (string) $s, (string) $needle, max( 0, (int) $from - 1 ) );
			return false === $at ? 0 : $at + 1;
		} );
		$this->pdo->query( 'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)' );
	}

	/** The table of the app's own migration, made here (its indexes left out). */
	public function make_copy_table(): void {
		$php = (string) file_get_contents( dirname( __DIR__, 3 ) . '/zorderz-apps/apps/commission/db/migrate-1.1.0.php' );
		preg_match( '/CREATE TABLE \{\$table\} \((.*?)\) \{\$charset\}/s', $php, $m );
		preg_match_all( '/^\s*(\w+)\s+(BIGINT|INT|DATE|VARCHAR|CHAR|LONGTEXT)\b/m', $m[1], $cols, PREG_SET_ORDER );
		$defs = array();
		foreach ( $cols as $c ) {
			$defs[] = $c[1] . ( 'invoice_id' === $c[1] ? ' INTEGER PRIMARY KEY' : ( 'BIGINT' === $c[2] || 'INT' === $c[2] ? ' INTEGER' : ' TEXT' ) );
		}
		$this->pdo->query( 'CREATE TABLE wp_zcc_invoice_copy (' . implode( ', ', $defs ) . ')' );
	}

	/** The Assistant's ledger table, with the columns the copy's readers look at. */
	public function make_ledger_table(): void {
		$this->pdo->query( 'CREATE TABLE wp_zana_ledger_invoices (invoice_id INTEGER PRIMARY KEY, inv_date TEXT, outstanding REAL, vis_state INTEGER)' );
	}

	public function sql( string $sql ): void {
		$this->pdo->query( $sql );
	}

	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function get_charset_collate() { return ''; }
	public function suppress_errors( $on = true ) {
		$was         = $this->quiet;
		$this->quiet = (bool) $on;
		return $was;
	}

	public function prepare( $sql, ...$args ) {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
		$i    = 0;
		return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%s' === $m[0] ? $this->pdo->quote( (string) $v ) : ( '%d' === $m[0] ? (string) (int) $v : (string) (float) $v );
		}, $sql );
	}

	/** @return PDOStatement|null null when it failed, with last_error set */
	private function run( string $sql ) {
		$this->log[]      = $sql;
		$this->last_error = '';
		if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE)/i', $sql ) ) {
			$this->quiet_at_write[] = $this->quiet;
		}
		if ( '' !== $this->fail && preg_match( $this->fail, $sql ) ) {
			$this->last_error = 'made to fail';
			return null;
		}
		if ( preg_match( "/^\s*SHOW TABLES LIKE ('.*')\s*$/s", $sql, $m ) ) {
			$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE {$m[1]}";
		}
		$sql = preg_replace( '/\bINSERT IGNORE\b/', 'INSERT OR IGNORE', $sql );
		$sql = preg_replace( "/CAST\( doc_json AS BINARY \) LIKE ('(?:[^']|'')*')/", 'binary_like( doc_json, $1 )', $sql );
		try {
			return $this->pdo->query( $sql );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return null;
		}
	}

	public function get_var( $sql ) {
		$st  = $this->run( (string) $sql );
		$row = $st ? $st->fetch( PDO::FETCH_NUM ) : false;
		return $row ? $row[0] : null;
	}
	public function get_col( $sql ) {
		$st = $this->run( (string) $sql );
		return $st ? $st->fetchAll( PDO::FETCH_COLUMN, 0 ) : array();
	}
	public function get_results( $sql, $output = ARRAY_A ) {
		$st = $this->run( (string) $sql );
		return $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : null;
	}
	public function query( $sql ) {
		$st = $this->run( (string) $sql );
		return $st ? $st->rowCount() : false;
	}
	public function insert( $table, $data, $format = null ) {
		$vals = array_map( function ( $v ) { return null === $v ? 'NULL' : ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) ); }, array_values( $data ) );
		return $this->run( "INSERT INTO {$table} (" . implode( ', ', array_keys( $data ) ) . ') VALUES (' . implode( ', ', $vals ) . ')' ) ? 1 : false;
	}

	/** One stored row, or null. */
	public function row( int $id ): ?array {
		$r = $this->pdo->query( 'SELECT * FROM wp_zcc_invoice_copy WHERE invoice_id = ' . $id )->fetch( PDO::FETCH_ASSOC );
		return $r ? $r : null;
	}
	/** Everything the table holds, as one text. */
	public function dump(): string {
		return (string) json_encode( $this->pdo->query( 'SELECT * FROM wp_zcc_invoice_copy' )->fetchAll( PDO::FETCH_ASSOC ), JSON_UNESCAPED_SLASHES );
	}
	public function ids(): array {
		return array_map( 'intval', $this->pdo->query( 'SELECT invoice_id FROM wp_zcc_invoice_copy ORDER BY invoice_id' )->fetchAll( PDO::FETCH_COLUMN, 0 ) );
	}
}

final class ZCC_Test_Copy {

	/** The tests' first "now": a day in February 2026, noon UTC. */
	const T0 = 1770724800;   // 2026-02-10 12:00:00 UTC

	/** A connected business whose copy is made and switched this way; nothing walked yet. */
	public static function set_up( string $switch = 'on' ): array {
		$billing = ZCC_Test_World::set_up();
		$db      = new ZCC_Test_Copy_DB();
		$db->make_copy_table();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['zdz_test_options'][ ZCC_Invoice_Copy::DB_OPTION ]     = ZCC_Invoice_Copy::SCHEMA;
		$GLOBALS['zdz_test_options'][ ZCC_Invoice_Copy::SWITCH_OPTION ] = $switch;
		ZCC_Invoice_Copy::$now         = self::T0;
		ZCC_Invoice_Copy::$in_cron     = true;
		ZCC_Invoice_Copy::$staging     = false;
		ZCC_Invoice_Copy::$ledger_here = true;
		ZCC_Copy_Check::$request_start = microtime( true );
		ZCC_Paid_Recent::$now          = self::T0;
		ZCC_Invoice_Copy_Bridge::reset();
		self::ledger( self::T0 );
		return array( $billing, $db );
	}

	public static function tear_down(): void {
		ZCC_Copy_Check::run_queued();   // nothing left waiting for the next test
		foreach ( array( 'fb', 'now', 'in_cron', 'staging', 'ledger_here', 'budget', 'max_requests', 'read_mem', 'account' ) as $k ) {
			ZCC_Invoice_Copy::${$k} = null;
		}
		foreach ( array( 'request_start', 'shutdown_mem', 'budget' ) as $k ) {
			ZCC_Copy_Check::${$k} = null;
		}
		ZCC_Paid_Recent::$now = null;
		ZCC_Invoice_Copy_Bridge::reset();
		ZCC_Test_World::tear_down();
	}

	/** The ledger last read every list of invoices to its end at this time. */
	public static function ledger( ?int $caught_up_at, array $more = array() ): void {
		$GLOBALS['zdz_test_options'][ ZCC_Invoice_Copy::ZANA_STATE ] = array( 'invoices' => $more + array(
			'done'         => true,
			'loaded_from'  => 2024,
			'caught_up_at' => null === $caught_up_at ? null : gmdate( 'Y-m-d H:i:s', $caught_up_at ),
			'last_ok'      => null === $caught_up_at ? null : gmdate( 'Y-m-d H:i:s', $caught_up_at ),
		) );
	}

	/** Steps until the walk has nothing more to read. Returns how many it took. */
	public static function walk( int $limit = 20 ): int {
		for ( $i = 1; $i <= $limit; $i++ ) {
			if ( empty( ZCC_Invoice_Copy::walk_step()['more'] ) ) {
				return $i;
			}
		}
		return $limit + 1;
	}

	/** January's invoices, walked into a trusted copy, a minute ago. */
	public static function trusted( ZCC_Test_Billing $billing ): void {
		ZCC_Test_World::january( $billing );
		self::walk();
		ZCC_Invoice_Copy::$now = self::T0 + 60;
		$billing->asked        = array();
	}

	public static function option( string $k ) {
		return $GLOBALS['zdz_test_options'][ $k ] ?? null;
	}
}
