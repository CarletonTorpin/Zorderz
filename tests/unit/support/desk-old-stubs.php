<?php
/**
 * Shared stand-ins for the tests of the Document desk's older documents, its CRM leads and the client-contact verb:
 * a $wpdb over an in-memory SQLite database (ZDZ_Test_DeskOld_DB) that takes the tables from the classes' own schemas,
 * and the app's classes those tests need. Every double carries the ZDZ_Test_DeskOld_ prefix, because the whole suite
 * runs in one PHP process.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/estimate-stubs.php';

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $e ) { return filter_var( (string) $e, FILTER_VALIDATE_EMAIL ) ? (string) $e : ''; }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $k, $g = '' ) { return true; }
}

// The platform's own classes, so that each of these files also runs by itself. Not its data permissions: other suites test
// what happens where that class is not there, in this same process. The one test here that needs it has its own process.
$zdz_deskold_root = dirname( __DIR__, 3 );
foreach ( array( 'doc-conventions', 'privacy-view', 'capabilities', 'business-profile', 'user-roles', 'plugin-api', 'item-engine', 'price-book' ) as $zdz_deskold_f ) {
	require_once $zdz_deskold_root . '/zorderz/inc/class-zdz-' . $zdz_deskold_f . '.php';
}
foreach ( array( 'followup', 'client-contacts', 'docs-gate', 'desk', 'desk-old' ) as $zdz_deskold_f ) {
	$zdz_deskold_f = $zdz_deskold_root . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_deskold_f . '.php';
	if ( is_readable( $zdz_deskold_f ) ) {
		require_once $zdz_deskold_f;
	}
}
unset( $zdz_deskold_root, $zdz_deskold_f );

if ( ! class_exists( 'ZDZ_Test_DeskOld_DB' ) ) {
	/**
	 * A $wpdb over SQLite. The MySQL the classes write is put into SQLite's words here (INSERT IGNORE, TRIM(LEADING),
	 * REGEXP, named locks, SHOW TABLES / COLUMNS). `fail` holds patterns: a statement that matches one is a failed
	 * read or write, as a lost connection would be. `log` keeps every statement.
	 */
	final class ZDZ_Test_DeskOld_DB {
		public $prefix     = 'wp_';
		public $options    = 'wp_options';
		public $insert_id  = 0;
		public $last_error = '';
		/** @var string[] patterns of statements that fail */
		public $fail = array();
		/** @var string[] every statement run, in order */
		public $log = array();
		/** @var string[] named locks somebody else holds */
		public $busy = array();
		/** @var string[] named locks taken and not given back */
		public $held = array();
		/** @var callable|null runs once, just before the first statement matching its pattern: [ pattern, callable ] */
		public $before = null;
		private $pdo;
		private $tables = array();

		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:' );
			$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->pdo->sqliteCreateFunction( 'CONCAT', static function ( ...$parts ) {
				return implode( '', array_map( 'strval', $parts ) );
			} );
			$this->pdo->sqliteCreateFunction( 'REGEXP', static function ( $pattern, $value ) {
				return 1 === preg_match( '~' . str_replace( '~', '\~', (string) $pattern ) . '~i', (string) $value ) ? 1 : 0;
			}, 2 );
			$this->pdo->sqliteCreateFunction( 'GREATEST', static function ( ...$v ) {
				return max( $v );
			} );
			$this->table( 'CREATE TABLE wp_options ( option_id bigint(20) NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL DEFAULT \'\', option_value longtext NOT NULL,'
				. ' autoload varchar(20) NOT NULL DEFAULT \'yes\', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name) )' );
		}

		/** A table from the MySQL text a class gives dbDelta(). */
		public function table( string $create ): void {
			if ( ! preg_match( '/CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?\s*\((.*)\)[^)]*$/s', trim( $create ), $m ) ) {
				throw new RuntimeException( 'no table in: ' . substr( $create, 0, 60 ) );
			}
			$name = $m[1];
			$cols = array();
			$keys = array();
			$auto = '';
			foreach ( preg_split( '/,\s*(?=`?[A-Za-z_]\w*`?[ (])(?![^()]*\))/', trim( $m[2] ) ) as $def ) {
				$def = trim( preg_replace( '/\s+/', ' ', $def ) );
				if ( preg_match( '/^PRIMARY KEY ?\(([^)]+)\)/i', $def, $k ) ) {
					$keys[] = 'PRIMARY KEY (' . $k[1] . ')';
				} elseif ( preg_match( '/^UNIQUE KEY \w+ ?\(([^)]+)\)/i', $def, $k ) ) {
					$keys[] = 'UNIQUE (' . preg_replace( '/\(\d+\)/', '', $k[1] ) . ')';
				} elseif ( preg_match( '/^(?:KEY|INDEX|FULLTEXT)\b/i', $def ) ) {
					continue;
				} elseif ( preg_match( '/^`?(\w+)`? (\w+)(.*)$/', $def, $c ) ) {
					$int = 1 === preg_match( '/int$/i', $c[2] );
					if ( false !== stripos( $c[3], 'AUTO_INCREMENT' ) ) {
						$auto   = $c[1];
						$cols[] = $c[1] . ' INTEGER PRIMARY KEY AUTOINCREMENT';
						continue;
					}
					$default = '';
					if ( preg_match( '/DEFAULT (\'[^\']*\'|NULL|CURRENT_TIMESTAMP|-?[\d.]+)/i', $c[3], $d ) ) {
						$default = ' DEFAULT ' . $d[1];
					} elseif ( false !== stripos( $c[3], 'NOT NULL' ) ) {
						$default = $int ? ' DEFAULT 0' : " DEFAULT ''";   // MySQL out of strict mode: an empty value, never a refusal
					}
					$cols[] = $c[1] . ( $int ? ' INTEGER' : ( 0 === stripos( $c[2], 'decimal' ) ? ' NUMERIC' : ' TEXT COLLATE NOCASE' ) ) . ( false !== stripos( $c[3], 'NOT NULL' ) ? ' NOT NULL' : '' ) . $default;
				}
			}
			if ( '' !== $auto ) {
				$keys = array_values( array_filter( $keys, static function ( $k ) {
					return 0 !== strpos( $k, 'PRIMARY' );
				} ) );
			}
			$this->pdo->query( 'DROP TABLE IF EXISTS ' . $name );
			$this->pdo->query( 'CREATE TABLE ' . $name . ' ( ' . implode( ', ', array_merge( $cols, $keys ) ) . ' )' );
			$this->tables[ $name ] = true;
		}

		public function drop( string $name ): void {
			$this->pdo->query( 'DROP TABLE IF EXISTS ' . $name );
			unset( $this->tables[ $name ] );
		}

		/** One column more, as an upgrade would add it, when the table's own schema does not have it. */
		public function add_column( string $table, string $def ): void {
			if ( ! in_array( strtok( $def, ' ' ), $this->columns( $table ), true ) ) {
				$this->pdo->query( 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $def );
			}
		}

		public function suppress_errors( $on = true ) {
			return false;
		}

		public function get_charset_collate() {
			return '';
		}

		public function esc_like( $s ) {
			return addcslashes( (string) $s, '_%\\' );
		}

		public function prepare( $sql, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$pdo = $this->pdo;
			$i   = 0;
			return preg_replace_callback( '/%(%|d|s|f|F)/', static function ( $m ) use ( &$i, $args, $pdo ) {
				if ( '%' === $m[1] ) {
					return '%';
				}
				if ( ! array_key_exists( $i, $args ) ) {
					throw new RuntimeException( 'prepare(): fewer values than placeholders' );
				}
				$v = $args[ $i++ ];
				if ( 'd' === $m[1] ) {
					return (string) (int) $v;
				}
				return 's' === $m[1] ? $pdo->quote( (string) $v ) : (string) (float) $v;
			}, (string) $sql );
		}

		private function words( string $sql ): string {
			$sql = preg_replace( '/^\s*INSERT IGNORE INTO/i', 'INSERT OR IGNORE INTO', $sql );
			$sql = preg_replace( '/^\s*START TRANSACTION\s*$/i', 'BEGIN', $sql );
			$sql = preg_replace( "/TRIM\(\s*LEADING '0' FROM ([\w.]+)\s*\)/i", "LTRIM(\$1, '0')", $sql );
			$sql = preg_replace( '/\bBINARY\s+(?=[\w\'.])/i', '', $sql );
			if ( preg_match( '/^\s*INSERT INTO \S+ \((\w+).*?\) VALUES .*? ON DUPLICATE KEY UPDATE /is', $sql, $m ) ) {   // (the key is the first column)
				list( $new, $upd ) = explode( ' ON DUPLICATE KEY UPDATE ', $sql, 2 );
				$sql               = $new . ' ON CONFLICT(' . $m[1] . ') DO UPDATE SET ' . preg_replace( '/VALUES\((\w+)\)/i', 'excluded.$1', $upd );
			}
			$sql = preg_replace( '/\bIF\(/', 'IIF(', $sql );
			$sql = preg_replace( '/\s+COLLATE\s+utf8mb4_\w+/i', '', $sql );
			$sql = preg_replace( '/\s+FOR UPDATE\s*$/i', '', $sql );
			$sql = preg_replace( "/(LIKE '(?:[^']|'')*')(?!\s*ESCAPE)/i", "\$1 ESCAPE '\\'", $sql );
			if ( preg_match( '/^\s*(?:UPDATE|DELETE)\b/i', $sql ) ) {
				$sql = preg_replace( '/\s+LIMIT \d+\s*$/i', '', $sql );
			}
			return $sql;
		}

		/** A statement the database itself does not know; false when it is an ordinary one. */
		private function special( string $sql ) {
			if ( preg_match( "/^\s*SELECT GET_LOCK\(\s*'((?:[^']|'')*)'/i", $sql, $m ) ) {
				if ( in_array( $m[1], $this->busy, true ) || in_array( $m[1], $this->held, true ) ) {
					return '0';
				}
				$this->held[] = $m[1];
				return '1';
			}
			if ( preg_match( "/^\s*SELECT RELEASE_LOCK\(\s*'((?:[^']|'')*)'/i", $sql, $m ) ) {
				$this->held = array_values( array_diff( $this->held, array( $m[1] ) ) );
				return '1';
			}
			if ( preg_match( "/^\s*SHOW TABLES LIKE '((?:[^']|'')*)'/i", $sql, $m ) ) {
				$t = stripslashes( $m[1] );
				return isset( $this->tables[ $t ] ) ? $t : null;
			}
			if ( preg_match( "/^\s*SHOW COLUMNS FROM `?(\w+)`? LIKE '((?:[^']|'')*)'/i", $sql, $m ) ) {
				if ( ! isset( $this->tables[ $m[1] ] ) ) {
					$this->last_error = 'no such table';
					return null;
				}
				return in_array( stripslashes( $m[2] ), $this->columns( $m[1] ), true ) ? stripslashes( $m[2] ) : null;
			}
			return false;
		}

		/** The columns of a table. */
		public function columns( string $table ): array {
			return array_map( static function ( $c ) {
				return (string) $c['name'];
			}, $this->pdo->query( 'PRAGMA table_info(' . $table . ')' )->fetchAll( PDO::FETCH_ASSOC ) );
		}

		private function starts( string $sql ): bool {
			$this->log[]      = $sql;
			$this->last_error = '';
			if ( is_array( $this->before ) && 1 === preg_match( $this->before[0], $sql ) ) {
				$run          = $this->before[1];
				$this->before = null;
				$run( $this );
				$this->last_error = '';
			}
			foreach ( $this->fail as $p ) {
				if ( 1 === preg_match( $p, $sql ) ) {
					$this->last_error = 'made-up failure';
					return false;
				}
			}
			return true;
		}

		private function run( string $sql ) {
			if ( ! $this->starts( $sql ) ) {
				return null;
			}
			try {
				return $this->pdo->query( $this->words( $sql ) );
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage() . ' in ' . $sql;
				return null;
			}
		}

		public function get_var( $sql ) {
			if ( preg_match( '/^\s*(?:SHOW|SELECT (?:GET|RELEASE)_LOCK)/i', (string) $sql ) ) {
				return $this->starts( (string) $sql ) ? $this->special( (string) $sql ) : null;
			}
			$st = $this->run( (string) $sql );
			$v  = $st ? $st->fetchColumn() : false;
			return false === $v ? null : ( null === $v ? null : (string) $v );
		}

		public function get_row( $sql, $out = null ) {
			$st = $this->run( (string) $sql );
			$r  = $st ? $st->fetch( PDO::FETCH_ASSOC ) : false;
			return false === $r ? null : self::text( $r );
		}

		public function get_results( $sql, $out = null ) {
			$st = $this->run( (string) $sql );
			return $st ? array_map( array( __CLASS__, 'text' ), $st->fetchAll( PDO::FETCH_ASSOC ) ) : array();   // a failed read is an empty list to WordPress: only last_error tells
		}

		public function get_col( $sql ) {
			$st = $this->run( (string) $sql );
			return $st ? array_map( 'strval', $st->fetchAll( PDO::FETCH_COLUMN, 0 ) ) : array();
		}

		/** Every value is text or null, as the real one answers. */
		private static function text( array $row ): array {
			return array_map( static function ( $v ) {
				return null === $v ? null : (string) $v;
			}, $row );
		}

		public function query( $sql ) {
			if ( preg_match( '/^\s*(?:SHOW|SELECT (?:GET|RELEASE)_LOCK)/i', (string) $sql ) ) {
				return $this->starts( (string) $sql ) && null !== $this->special( (string) $sql ) ? 1 : false;
			}
			$st = $this->run( (string) $sql );
			if ( ! $st ) {
				return false;
			}
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return $st->rowCount();
		}

		private function value( $v ): string {
			return null === $v ? 'NULL' : ( is_int( $v ) || is_bool( $v ) ? (string) (int) $v : ( is_float( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) ) );
		}

		private function put( string $how, string $table, array $data ) {
			$st = $this->run( $how . ' INTO ' . $table . ' (' . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( array( $this, 'value' ), array_values( $data ) ) ) . ')' );
			if ( ! $st ) {
				return false;
			}
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}

		public function insert( $table, $data, $fmt = null ) {
			return $this->put( 'INSERT', $table, $data );
		}

		public function replace( $table, $data, $fmt = null ) {
			return $this->put( 'INSERT OR REPLACE', $table, $data );
		}

		public function update( $table, $data, $where, $fmt = null, $wfmt = null ) {
			$set = array();
			foreach ( $data as $k => $v ) {
				$set[] = $k . ' = ' . $this->value( $v );
			}
			$cond = array();
			foreach ( $where as $k => $v ) {
				$cond[] = null === $v ? $k . ' IS NULL' : $k . ' = ' . $this->value( $v );
			}
			$st = $this->run( 'UPDATE ' . $table . ' SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $cond ) );
			return $st ? $st->rowCount() : false;
		}

		public function delete( $table, $where, $fmt = null ) {
			$cond = array();
			foreach ( $where as $k => $v ) {
				$cond[] = $k . ' = ' . $this->value( $v );
			}
			$st = $this->run( 'DELETE FROM ' . $table . ' WHERE ' . implode( ' AND ', $cond ) );
			return $st ? $st->rowCount() : false;
		}

		/** What a test reads: one row by a column, or null. */
		public function one( string $table, string $col, $value ): ?array {
			$st = $this->pdo->prepare( 'SELECT * FROM ' . $table . ' WHERE ' . $col . ' = ?' );
			$st->execute( array( $value ) );
			$r = $st->fetch( PDO::FETCH_ASSOC );
			return false === $r ? null : self::text( $r );
		}

		/** One option row as the database holds it, or null. */
		public function option( string $name ): ?string {
			$r = $this->one( 'wp_options', 'option_name', $name );
			return $r ? (string) $r['option_value'] : null;
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskOld_Store' ) ) {
	/**
	 * The documents gateway in memory, for ZEST_Docs_Gate::$transport: the operations an older document's record needs,
	 * with the store's own rules (a number once, a claim held by its tries, done only from sending with that claim or from
	 * check). `lose` names operations whose next answer is lost after they were carried out; `down` answers nothing.
	 */
	final class ZDZ_Test_DeskOld_Store {
		public $docs  = array();
		public $calls = array();
		public $lose  = array();
		public $down  = false;
		/** @var string[] operation => the code it refuses with */
		public $refuse = array();
		/** How many documents a page of its list holds; 0: all of them on one. */
		public $page = 0;
		/** @var callable|null runs before each operation: ( op, args, store ) */
		public $on = null;
		private $next = 0;

		public function __invoke( $url, $args ) {
			$in            = json_decode( (string) $args['body'], true );
			$op            = (string) $in['op'];
			$a             = (array) $in['args'];
			$this->calls[] = $op;
			if ( null !== $this->on ) {
				call_user_func( $this->on, $op, $a, $this );
			}
			if ( $this->down ) {
				return new WP_Error( 'http_request_failed', 'no answer' );
			}
			$r = $this->refuse[ $op ] ?? $this->run( $op, $a );
			$k = array_search( $op, $this->lose, true );
			if ( false !== $k ) {
				unset( $this->lose[ $k ] );
				return new WP_Error( 'http_request_failed', 'timed out' );
			}
			return array( 'response' => array( 'code' => is_string( $r ) ? 409 : 200 ), 'body' => json_encode( is_string( $r ) ? array( 'ok' => false, 'error' => $r ) : array( 'ok' => true, 'result' => $r ) ) );
		}

		private function row( array $d ): array {
			unset( $d['body'] );
			return $d;
		}

		private function run( string $op, array $a ) {
			$id = (string) ( $a['id'] ?? '' );
			switch ( $op ) {
				case 'doc.create':
					foreach ( $this->docs as $d ) {
						if ( $d['number'] === $a['number'] ) {
							return 'number_taken';
						}
					}
					$id                = 'd_' . str_pad( strtr( (string) ++$this->next, '0189', 'abcd' ), 20, 'a', STR_PAD_LEFT );
					$this->docs[ $id ] = array( 'id' => $id, 'kind' => $a['kind'], 'number' => $a['number'], 'version' => 1, 'status' => 'draft', 'total_cents' => $a['total_cents'], 'paid_cents' => 0,
						'label' => $a['label'], 'body' => $a['body'], 'created_by' => $a['created_by'], 'created_at' => '2026-01-10T10:00:00Z', 'fb_state' => 'waiting', 'fb_id' => '', 'fb_number' => '',
						'fb_client_id' => '', 'fb_note' => '', 'fb_at' => '', 'fb_tries' => 0, 'fb_checked' => 0, 'emailed_at' => '', 'emailed_count' => 0, 'approved_at' => '', 'fb_accept' => '' );
					return array( 'id' => $id, 'version' => 1, 'number' => $a['number'] );
				case 'doc.find':
					foreach ( $this->docs as $d ) {
						if ( $d['number'] === $a['number'] ) {
							return array( 'doc' => $this->row( $d ) );
						}
					}
					return 'not_found';
				case 'doc.get':
					return isset( $this->docs[ $id ] ) ? array( 'doc' => $this->row( $this->docs[ $id ] ), 'body' => $this->docs[ $id ]['body'], 'pays' => array() ) : 'not_found';
				case 'doc.list':
					$out = array();
					foreach ( array_reverse( $this->docs ) as $d ) {
						if ( $d['kind'] === ( $a['kind'] ?? $d['kind'] ) ) {
							$out[] = $this->row( $d );
						}
					}
					$from = (int) ( $a['before'] ?? 0 );
					$more = $this->page > 0 && $from + $this->page < count( $out );
					return array( 'docs' => $this->page > 0 ? array_slice( $out, $from, $this->page ) : $out, 'next' => $more ? (string) ( $from + $this->page ) : null );
				case 'fb.claim':
					if ( 'waiting' !== ( $this->docs[ $id ]['fb_state'] ?? '' ) ) {
						return array( 'claimed' => false );
					}
					$this->docs[ $id ]['fb_state'] = 'sending';
					$this->docs[ $id ]['fb_at']    = gmdate( 'Y-m-d\\TH:i:s\\Z' );
					return array( 'claimed' => true, 'tries' => ++$this->docs[ $id ]['fb_tries'], 'version' => 1, 'body' => $this->docs[ $id ]['body'] );
				case 'fb.done':
					$d  = $this->docs[ $id ];
					$ok = isset( $a['tries'] ) ? in_array( $d['fb_state'], array( 'sending', 'check' ), true ) && $d['fb_tries'] === $a['tries'] : 'check' === $d['fb_state'];
					if ( ! $ok ) {
						return 'bad_state';
					}
					$this->docs[ $id ] = array( 'fb_state' => 'done', 'fb_id' => $a['fb_id'], 'fb_number' => $a['fb_number'] ?? '', 'fb_client_id' => $a['fb_client_id'] ?? '' ) + $d;
					return array( 'ok' => true );
				case 'fb.stuck':
					$n = 0;
					foreach ( $this->docs as $k => $d ) {
						if ( 'sending' === $d['fb_state'] && time() - strtotime( $d['fb_at'] ) >= $a['older_than_s'] ) {
							$this->docs[ $k ]['fb_state'] = 'check';
							$n++;
						}
					}
					return array( 'moved' => $n );
			}
			return 'unknown_op';
		}

		/** How often an operation was asked for. */
		public function asked( string $op ): int {
			return count( array_keys( $this->calls, $op, true ) );
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskOld_Book' ) ) {
	/** The invoice list and an invoice from the ledger alone, in the shapes ZEST_Desk_Old asks its book class for. */
	final class ZDZ_Test_DeskOld_Book {
		const WINDOW_DAYS = 400;
		/** @var array|null fb_estimates()'s rows */
		public static $billing_only = null;
		/** @var array id => a saved invoice, for saved_doc() */
		public static $saved = array();

		public static function lines_from_items( $items ): array {
			return (array) json_decode( (string) $items, true );
		}

		public static function facts( array $lines, string $notes = '', bool $by_price = true ): array {
			return array( 'sp' => '', 'area' => '', 'item' => (string) ( $lines[0]['description'] ?? '' ), 'more' => 0 );
		}

		public static function invoice_state( float $amount, float $paid, float $owed, int $status ): string {
			return 0 === $status ? 'draft' : ( $owed <= 0.004 && $amount > 0 ? 'paid' : ( $paid > 0.004 ? 'part' : 'unpaid' ) );
		}

		public static function fb_estimates( bool $open_only, int $limit, ?string $today = null ): array {
			return array( 'ok' => null !== self::$billing_only, 'rows' => (array) self::$billing_only );
		}

		public static function saved_doc( string $kind, string $id, string $number ): ?array {
			return self::$saved[ $id ] ?? null;
		}

		public static function invoices( ?string $today = null, ?array $only = null ): array {
			$rows = $GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_zana_ledger_invoices WHERE invoice_id IN ( ' . implode( ',', array_map( 'intval', (array) $only ) ) . ' ) ORDER BY inv_date DESC, invoice_id DESC', ARRAY_A );
			return array( 'ok' => is_array( $rows ), 'why' => 'read_failed', 'as_of' => '', 'rows' => array_map( static function ( $r ) {
				return array( 'id' => $r['invoice_id'], 'number' => $r['invoice_number'], 'customer' => $r['customer_name'], 'sp' => $r['rep_code'], 'area' => $r['city'], 'item' => '', 'total' => (float) $r['amount'],
					'paid' => (float) $r['paid'], 'owed' => (float) $r['outstanding'], 'state' => 'unpaid', 'seen' => false, 'overdue' => false, 'issued' => $r['inv_date'], 'due' => '' );
			}, (array) $rows ) );
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskOld_Tests' ) ) {
	/** Estimates' Privacy View part, on a site that has test estimates: its table can tell them, its contacts are known. */
	final class ZDZ_Test_DeskOld_Tests {
		public static function has_col(): bool {
			return true;
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskOld_Bridge' ) ) {
	/** Commission's invoice copy, as its bridge answers it. */
	final class ZDZ_Test_DeskOld_Bridge {
		const VERSIONS = array( 1 );
		/** @var array|null id => the invoice; null: every read fails */
		public static $copies = array();
		/** @var array estimate id => invoice ids; code => invoice ids */
		public static $by_estimate = array();
		public static $by_code     = array();
		public static $caught_up   = 0;

		public static function copies( array $ids ): ?array {
			return null === self::$copies ? null : array_intersect_key( self::$copies, array_flip( $ids ) );
		}

		public static function estimate_candidates( array $ids, string $since ): ?array {
			return null === self::$copies ? null : array_merge( array(), ...array_values( array_intersect_key( self::$by_estimate, array_flip( $ids ) ) ) );
		}

		public static function code_candidates( string $code, string $since = '' ): ?array {
			return null === self::$copies ? null : ( self::$by_code[ $code ] ?? array() );
		}

		public static function caught_up_at(): ?int {
			return self::$caught_up > 0 ? self::$caught_up : null;
		}

		public static function reset(): void {
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskOld_Case' ) ) {
	/**
	 * What every test of the older documents starts from: seven people, the site's tables (from the classes' own schemas),
	 * an empty store behind the gateway, and nothing remembered from another test.
	 */
	abstract class ZDZ_Test_DeskOld_Case extends PHPUnit\Framework\TestCase {

		const ALEX   = 81;  // sales, AA
		const JORDAN = 82;  // sales, JJ
		const SAM    = 83;  // the office
		const RILEY  = 84;  // the shared device
		const CASEY  = 85;  // the administrator tier
		const BLAKE  = 86;  // sales, shares the code QQ with Robin
		const ROBIN  = 87;

		/** @var ZDZ_Test_DeskOld_DB */
		protected $db;
		/** @var ZDZ_Test_DeskOld_Store */
		protected $store;

		protected function setUp(): void {
			if ( ! class_exists( 'ZEST_Desk' ) || ! class_exists( 'ZEST_Docs_Gate' ) ) {
				$this->markTestSkipped( 'The document desk itself is not part of this copy.' );
			}
			$people = array(
				self::ALEX  => array( 'zdz_sales', 'AA' ), self::JORDAN => array( 'zdz_sales', 'JJ' ), self::SAM => array( 'zdz_operator', 'SS' ), self::RILEY => array( 'zdz_general', '' ),
				self::CASEY => array( 'zdz_owner', 'CC' ), self::BLAKE => array( 'zdz_sales', 'QQ' ), self::ROBIN => array( 'zdz_sales', 'QQ' ),
			);
			$GLOBALS['zdz_test_users'] = array();
			foreach ( $people as $id => $p ) {
				$GLOBALS['zdz_test_user_roles'][ $id ] = array( $p[0] );
				$GLOBALS['zdz_test_user_caps'][ $id ]  = array( 'zdz_access_app' );
				$GLOBALS['zdz_test_user_meta'][ $id ]  = array( 'zdz_user_initials' => $p[1], 'zdz_allowed_apps' => array( 'estimate-creator' ) );
				$GLOBALS['zdz_test_users'][]           = (object) array( 'ID' => $id, 'roles' => array( $p[0] ), 'display_name' => 'Person ' . $id );
			}
			$GLOBALS['zdz_test_options']      = array( 'zest_docs_gate_url' => 'https://docs.example.com', 'zest_desk_mode' => 'on' );
			$GLOBALS['zdz_test_filters']      = array();
			$GLOBALS['zdz_test_transients']   = array();
			$GLOBALS['zdz_test_current_user'] = self::ALEX;
			$this->db                         = new ZDZ_Test_DeskOld_DB();
			$GLOBALS['wpdb']                  = $this->db;
			$this->tables();
			$this->store               = new ZDZ_Test_DeskOld_Store();
			ZEST_Docs_Gate::$transport = $this->store;
			ZEST_Docs_Gate::$secret    = 'example-secret-0123456789-abcdefghij';
			ZEST_Docs_Gate::$key       = base64_encode( str_repeat( "\x01", 32 ) );
			$this->fresh();
		}

		protected function tearDown(): void {
			if ( class_exists( 'ZEST_Docs_Gate' ) && class_exists( 'ZEST_Desk' ) ) {
				ZEST_Docs_Gate::$transport = null;
				ZEST_Docs_Gate::$secret    = null;
				ZEST_Docs_Gate::$key       = null;
				$this->fresh();
				ZEST_Desk_Old::$book   = 'ZEST_Book';
				ZEST_Desk_Old::$bridge = 'ZCC_Invoice_Copy_Bridge';
				ZEST_Desk_Old::$copy   = 'ZCC_Invoice_Copy';
				ZEST_Desk_Old::$privacy = 'ZEST_Privacy_View';
			}
			foreach ( array( 'users', 'user_roles', 'user_caps', 'user_meta', 'options', 'filters', 'transients', 'current_user' ) as $k ) {
				unset( $GLOBALS[ 'zdz_test_' . $k ] );
			}
			unset( $GLOBALS['wpdb'] );
		}

		/** A new request: nothing read before is remembered. */
		protected function fresh(): void {
			ZEST_Desk_Old::$book   = 'ZDZ_Test_DeskOld_Book';
			ZEST_Desk_Old::$bridge = 'ZDZ_Test_DeskOld_Bridge';
			ZEST_Desk_Old::$copy   = 'ZDZ_Test_DeskOld_Bridge';
			ZEST_Desk_Old::$clock  = null;
			ZEST_Desk_Old::$pause  = null;
			ZEST_Desk_Old::flush();
			ZEST_Desk::flush();
			ZEST_Salesperson::flush();
			if ( class_exists( 'ZEST_Desk_Catchup', false ) && method_exists( 'ZEST_Desk_Catchup', 'flush' ) ) {
				ZEST_Desk_Catchup::flush();   // it keeps whom a document can be for
			}
			ZDZ_Doc_Conventions::flush();
			ZEST_Terms_Note::reset();
			ZEST_Deposit_Limit::reset();
			if ( class_exists( 'ZDZ_Data_Permissions', false ) ) {
				ZDZ_Data_Permissions::flush_cache();
			}
			$this->reset_doubles();
		}

		private function reset_doubles(): void {
			ZDZ_Test_DeskOld_Book::$billing_only  = null;
			ZDZ_Test_DeskOld_Book::$saved         = array();
			ZDZ_Test_DeskOld_Bridge::$copies      = array();
			ZDZ_Test_DeskOld_Bridge::$by_estimate = array();
			ZDZ_Test_DeskOld_Bridge::$by_code     = array();
			ZDZ_Test_DeskOld_Bridge::$caught_up   = 0;
		}

		/** A new request that keeps what the site's copies hold. */
		protected function again(): void {
			ZEST_Desk_Old::flush();
			ZEST_Desk::flush();
		}

		private function tables(): void {
			$this->db->table( self::create_of( 'zorderz-apps/apps/estimate/includes/class-zest-db.php', '{$estimates}', 'wp_zest_estimates' ) );
			$this->db->table( ZEST_Followup::schema( 'wp_', '' ) );
			$this->db->table( ZEST_Client_Index::schema( 'wp_', '' ) );
			$ledger = 'zorderz-apps/apps/analytics/includes/class-zana-ledger-store.php';
			$this->db->table( self::create_of( $ledger, "' . self::table( 'invoices' ) . \"", 'wp_zana_ledger_invoices' ) );
			$this->db->table( self::create_of( $ledger, "' . self::table( 'estimates' ) . \"", 'wp_zana_ledger_estimates' ) );
			$this->db->table( self::create_of( 'zorderz-apps/apps/charts/includes/class-zch-feed.php', '$t', 'wp_zch_feed' ) );
		}

		/** The CREATE TABLE a class writes for this table, read from its own file, so a changed column fails a test here. */
		private static function create_of( string $file, string $as, string $name ): string {
			$php = (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . $file );
			$at  = strpos( $php, 'CREATE TABLE ' . $as );
			if ( false === $at || ! preg_match( '/\A(.*?\n\s*\)) ?(?:\{\$\w+\}|\$charset);/s', substr( $php, $at + strlen( 'CREATE TABLE ' . $as ) ), $m ) ) {
				throw new RuntimeException( 'no CREATE TABLE for ' . $name );
			}
			return 'CREATE TABLE ' . $name . $m[1];
		}

		/** One Estimates row: neutral values, anything given laid over them. Its id. */
		protected function estimate( array $over = array() ): int {
			$this->db->insert( 'wp_zest_estimates', $over + array(
				'customer_name'   => 'Morgan Example', 'customer_email' => 'morgan@example.com', 'customer_phone' => '555-555-0101', 'customer_street' => '1 First Street', 'customer_city' => 'Springfield',
				'customer_state'  => 'ST', 'customer_zip' => '00001', 'salesperson' => 'AA', 'billing_doc_num' => '1001', 'billing_doc_id' => '501', 'billing_cust_id' => '77',
				'items_json'      => (string) json_encode( array(
					array( 'description' => 'Location', 'sub_description' => 'Springfield - (AA)', 'unit_price' => 0, 'quantity' => 1 ),
					array( 'description' => 'Widget', 'sub_description' => 'Blue, 12x24', 'unit_price' => 111, 'quantity' => 2 ),
				) ),
				'item_count' => 1, 'rejected_json' => '[]', 'notes' => 'Call before you come.', 'input_text' => '', 'status' => 'sent', 'doc_type' => 'estimate', 'created_by' => self::ALEX,
				'created_at' => '2026-01-05 10:00:00', 'sent_at' => '2026-01-05 11:00:00',
			) );
			return $this->db->insert_id;
		}

		/** The ledger's row of an estimate. */
		protected function ledger_estimate( string $id, array $over = array() ): void {
			$this->db->replace( 'wp_zana_ledger_estimates', $over + array( 'estimate_id' => $id, 'estimate_number' => '1001', 'customer_id' => 77, 'customer_name' => 'Morgan Example', 'est_date' => '2026-01-05', 'amount' => '222.00', 'status_label' => 'sent', 'synced_at' => '2026-01-06 00:00:00' ) );
		}

		/** The ledger's row of an invoice. */
		protected function ledger_invoice( string $id, array $over = array() ): void {
			$this->db->replace( 'wp_zana_ledger_invoices', $over + array( 'invoice_id' => $id, 'invoice_number' => '2001', 'customer_id' => 77, 'customer_name' => 'Morgan Example', 'inv_date' => gmdate( 'Y-m-d', time() - 86400 ), 'amount' => '222.00', 'paid' => '22.00', 'outstanding' => '200.00', 'status' => 2, 'synced_at' => '2026-01-06 00:00:00' ) );
		}

		/** Commission's copy of an invoice. */
		protected function copy( string $id, array $over = array() ): void {
			ZDZ_Test_DeskOld_Bridge::$copies[ $id ] = $over + array(
				'invoiceid' => $id, 'invoice_number' => '2001', 'customerid' => '77', 'estimateid' => '', 'create_date' => '2026-01-05', 'due_date' => '', 'v3_status' => 'sent', 'status' => 2,
				'fname' => 'Morgan', 'lname' => 'Example', 'organization' => '', 'street' => '1 First Street', 'street2' => '', 'city' => 'Springfield', 'province' => 'ST', 'code' => '00001',
				'amount' => array( 'amount' => '222.00' ), 'paid' => array( 'amount' => '22.00' ), 'outstanding' => array( 'amount' => '200.00' ), 'discount_total' => array( 'amount' => '0.00' ), 'notes' => '', 'terms' => '',
				'lines' => array( array( 'name' => 'Widget', 'description' => 'Blue, 12x24', 'qty' => '2', 'unit_cost' => array( 'amount' => '111.00' ), 'amount' => array( 'amount' => '222.00' ) ) ),
				'_vis' => 0, '_stored' => 1767600000,
			);
		}

		/** The items of a location line that names this code, and one priced line. */
		protected static function items( string $code, $price = 111, string $what = 'Widget' ): string {
			return (string) json_encode( array(
				array( 'description' => 'Location', 'sub_description' => 'Springfield - (' . $code . ')', 'unit_price' => 0, 'quantity' => 1 ),
				array( 'description' => $what, 'sub_description' => 'Blue, 12x24', 'unit_price' => $price, 'quantity' => 2 ),
			) );
		}

		/** The older document as this person opens it, brought onto the desk: link()'s answer. */
		protected function linked( string $id = '501', string $kind = 'estimate', int $uid = self::ALEX ): array {
			$d = ZEST_Desk_Old::doc( $uid, $kind, $id );
			$this->assertIsArray( $d );
			return ZEST_Desk_Old::link( $uid, $d, 'morgan@example.com' );
		}
	}
}
