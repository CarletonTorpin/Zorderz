<?php
/**
 * Stand-ins for the Document desk's tests, on top of the Estimates ones:
 *
 *   ZDZ_Test_DeskCore_Store    the documents gateway, in memory, behind ZEST_Docs_Gate::$transport: its operations and
 *                              refusals as the gateway answers them, with ways to be down, to lose an answer after the work
 *                              was done, or to answer rubbish.
 *   ZDZ_Test_DeskCore_DB       a $wpdb over an in-memory SQLite database: the options table (locks and counters), the
 *                              estimates, the client index and the item catalogue.
 *   ZDZ_Test_DeskCore_Request  the nonce and the JSON answer, behind ZEST_Desk::$request.
 *   ZDZ_Test_DeskCore_Mails    the site's mailer, behind ZEST_Desk::$mailer.
 *
 * zdz_test_deskcore_start() gives a test a team, a desk that is on and an empty store; zdz_test_deskcore_press() is one
 * request of one person. Everything reads the suite's shared globals.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/estimate-followup-stubs.php';

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $k, $g = '' ) { return true; }
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $e ) { return filter_var( trim( (string) $e ), FILTER_VALIDATE_EMAIL ) ? trim( (string) $e ) : ''; }
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook, $cb = false ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
}
if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( ...$a ) { return true; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'taxonomy_exists' ) ) {
	function taxonomy_exists( $taxonomy ) { return false; }
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-desk-no-theme'; }
}
if ( ! function_exists( 'get_template_directory_uri' ) ) {
	function get_template_directory_uri() { return 'https://app.example.com/wp-content/themes/zorderz'; }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir( ...$a ) { return array( 'baseurl' => 'https://app.example.com/wp-content/uploads', 'basedir' => $GLOBALS['zdz_test_uploads'] ?? sys_get_temp_dir() . '/zdz-desk-no-uploads' ); }
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
}
if ( ! function_exists( 'set_url_scheme' ) ) {
	function set_url_scheme( $url, $scheme = null ) { return preg_replace( '#^\w+://#', ( $scheme ? $scheme : 'https' ) . '://', (string) $url ); }
}

$zdz_deskcore_root = dirname( __DIR__, 3 );
// Not the platform's data permissions: other suites test what happens where that class is not there, in this same process.
// What the desk asks of it is tested in test-desk-with-billing.php, which has a process of its own and loads it first.
foreach ( array( 'business-profile', 'user-roles', 'plugin-api', 'item-engine', 'price-book', 'identity-pack' ) as $zdz_deskcore_f ) {
	require_once $zdz_deskcore_root . '/zorderz/inc/class-zdz-' . $zdz_deskcore_f . '.php';
}
require_once $zdz_deskcore_root . '/zorderz-apps/apps/estimate/includes/class-zest-doc-renderer.php';
require_once $zdz_deskcore_root . '/zorderz-apps/apps/estimate/includes/class-zest-desk.php';
unset( $zdz_deskcore_root, $zdz_deskcore_f );
ZEST_Desk::load();

if ( ! class_exists( 'ZDZ_Test_DeskCore_Reply' ) ) {
	/** A request that ended with its JSON answer. */
	final class ZDZ_Test_DeskCore_Reply extends Exception {
		public $ok;
		public $data;
		public $status;
		public function __construct( bool $ok, array $data, int $status ) {
			parent::__construct( (string) ( $data['message'] ?? '' ) );
			$this->ok     = $ok;
			$this->data   = $data;
			$this->status = $status;
		}
		public function code(): string { return (string) ( $this->data['code'] ?? '' ); }
	}

	final class ZDZ_Test_DeskCore_Request {
		public $nonce_ok = true;
		public function nonce( string $action ): bool { return $this->nonce_ok && 'zest_desk' === $action; }
		public function reply( bool $ok, array $data, int $status ): void { throw new ZDZ_Test_DeskCore_Reply( $ok, $data, $status ); }
	}

	/** The site's mailer: what it was given, and whether it takes it. */
	final class ZDZ_Test_DeskCore_Mails {
		public $sent = array();
		public $down = false;
		public function __invoke( $to, $subject, $html, $headers ) {
			if ( $this->down ) {
				return false;
			}
			$this->sent[] = array( 'to' => $to, 'subject' => $subject, 'html' => $html, 'headers' => $headers );
			return true;
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskCore_DB' ) ) {
	final class ZDZ_Test_DeskCore_DB {
		public $prefix     = 'wp_';
		public $options    = 'wp_options';
		public $insert_id  = 0;
		public $last_error = '';
		/** @var string[] table names whose reads fail */
		public $broken = array();
		/** @var string[] every statement run, in order */
		public $log = array();
		private $pdo;

		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:' );
			$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
			$this->pdo->sqliteCreateFunction( 'CONCAT', static function ( ...$p ) { return implode( '', array_map( 'strval', $p ) ); } );
			$text = static function ( string $names ): string {
				return implode( ', ', array_map( static function ( $n ) { return $n . " TEXT DEFAULT ''"; }, explode( ' ', $names ) ) );
			};
			$this->pdo->query( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT )' );
			$this->pdo->query( 'CREATE TABLE wp_zest_estimates ( id INTEGER PRIMARY KEY AUTOINCREMENT, created_by INTEGER DEFAULT 0, sent_at TEXT, accepted_at TEXT, '
				. $text( 'customer_name customer_org customer_email customer_phone customer_street customer_city customer_state customer_zip salesperson billing_doc_id billing_doc_num billing_cust_id items_json notes reference status doc_type created_at' ) . ' )' );
			$this->pdo->query( 'CREATE TABLE wp_zest_client_index ( client_id INTEGER PRIMARY KEY, vis_state INTEGER DEFAULT 0, sweep INTEGER DEFAULT 0, '
				. $text( 'fname lname organization fkey lkey lsound okey email phones mob_phone home_phone bus_phone p_street p_street2 p_city p_province p_code fb_updated synced_at' ) . ' )' );
			$this->pdo->query( 'CREATE TABLE wp_' . ZDZ_Item_Engine::ITEMS_TABLE . ' ( id TEXT PRIMARY KEY, match_priority INTEGER DEFAULT 50, countable INTEGER DEFAULT 0, active INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0, '
				. $text( 'type subtype display_name aliases negative_aliases attributes sellable consumes pricing_scheme_id rules external_refs unit_noun_singular unit_noun_plural parent_item_id' ) . ' )' );
			$this->pdo->query( 'CREATE TABLE wp_' . ZDZ_Item_Engine::SCHEMES_TABLE . ' ( id TEXT PRIMARY KEY, ' . $text( 'name method params expression scope cloned_from currency' ) . ' )' );
		}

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

		/** The few spellings SQLite writes another way. */
		private static function dialect( string $sql ): string {
			if ( preg_match( "/^SHOW COLUMNS FROM `?(\w+)`?(?: LIKE '([^']*)')?/", $sql, $m ) ) {
				return "SELECT name AS Field FROM pragma_table_info('" . $m[1] . "')" . ( isset( $m[2] ) ? " WHERE name = '" . stripslashes( $m[2] ) . "'" : '' );
			}
			$sql = str_replace( 'INSERT IGNORE', 'INSERT OR IGNORE', $sql );
			$sql = preg_replace( '/ON DUPLICATE KEY UPDATE option_value = GREATEST\(CAST\(option_value AS SIGNED\) \+ (-?\d+), 0\)/', 'ON CONFLICT(option_name) DO UPDATE SET option_value = MAX(CAST(option_value AS INTEGER) + $1, 0)', $sql );
			$sql = preg_replace( "/TRIM\(LEADING '0' FROM (\w+)\)/", "LTRIM($1, '0')", $sql );
			return preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql );
		}

		private function run( string $sql ) {
			$this->log[]      = $sql;
			$this->last_error = '';
			foreach ( $this->broken as $t ) {
				if ( false !== strpos( $sql, $t ) ) {
					$this->last_error = 'the table could not be read';
					return null;
				}
			}
			try {
				return $this->pdo->query( self::dialect( $sql ) );
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				return null;
			}
		}

		public function get_var( $sql ) {
			if ( preg_match( "/^SHOW TABLES LIKE '([^']*)'/", $sql, $m ) ) {
				$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . $m[1] . "'";
			}
			$st = $this->run( (string) $sql );
			$v  = $st ? $st->fetchColumn() : false;
			return false === $v ? null : $v;
		}
		public function get_row( $sql, $out = null ) {
			$st = $this->run( (string) $sql );
			$r  = $st ? $st->fetch( PDO::FETCH_ASSOC ) : false;
			return false === $r ? null : $r;
		}
		public function get_results( $sql, $out = null ) {
			$st = $this->run( (string) $sql );
			return $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : null;
		}
		public function get_col( $sql ) {
			$st = $this->run( (string) $sql );
			return $st ? $st->fetchAll( PDO::FETCH_COLUMN, 0 ) : array();
		}
		public function query( $sql ) {
			$st = $this->run( (string) $sql );
			return $st ? $st->rowCount() : false;
		}
		public function insert( $table, $data, $fmt = null ) {
			$st = $this->run( 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( function ( $v ) {
				return null === $v ? 'NULL' : $this->pdo->quote( (string) $v );
			}, $data ) ) . ')' );
			$this->insert_id = $st ? (int) $this->pdo->lastInsertId() : 0;
			return $st ? 1 : false;
		}

		/* ---- what a test puts in ---- */

		public function estimate( array $over = array() ): int {
			$this->insert( 'wp_zest_estimates', $over + array(
				'customer_name' => 'Morgan Example', 'customer_email' => 'morgan@example.com', 'billing_doc_num' => '1001', 'billing_doc_id' => '501', 'billing_cust_id' => '77', 'status' => 'sent', 'doc_type' => 'estimate',
				'items_json'    => '[{"description":"Widget","sub_description":"blue","unit_price":100,"quantity":2}]', 'created_by' => 0, 'created_at' => '2026-01-05 10:00:00',
			) );
			return $this->insert_id;
		}
		public function client( int $id, array $c ): void {
			$phones = array_filter( array_map( array( 'ZEST_Client_Index', 'phone_key' ), array( $c['mob_phone'] ?? '', $c['home_phone'] ?? '', $c['bus_phone'] ?? '' ) ) );
			$this->insert( 'wp_zest_client_index', $c + array(
				'client_id' => $id, 'fkey' => ZEST_Client_Index::key( $c['fname'] ?? '' ), 'lkey' => ZEST_Client_Index::key( $c['lname'] ?? '' ), 'okey' => ZEST_Client_Index::key( $c['organization'] ?? '' ),
				'lsound' => ZEST_Client_Index::sound( ZEST_Client_Index::key( $c['lname'] ?? '' ) ), 'phones' => implode( ' ', $phones ),
			) );
		}
		public function item( string $id, array $item, array $scheme = array() ): void {
			if ( $scheme ) {
				$this->insert( 'wp_' . ZDZ_Item_Engine::SCHEMES_TABLE, array( 'id' => 'p-' . $id, 'name' => $id, 'method' => $scheme[0], 'params' => json_encode( $scheme[1] ) ) );
			}
			foreach ( array( 'aliases', 'attributes' ) as $k ) {
				$item[ $k ] = json_encode( $item[ $k ] ?? array() );
			}
			$this->insert( 'wp_' . ZDZ_Item_Engine::ITEMS_TABLE, $item + array( 'id' => $id, 'type' => 'product', 'sellable' => 'standalone', 'pricing_scheme_id' => $scheme ? 'p-' . $id : '' ) );
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_DeskCore_Store' ) ) {
	/** The documents gateway. It holds sealed text only, and checks that it is sealed, as the real one does. */
	final class ZDZ_Test_DeskCore_Store {
		public $docs  = array();   // id => row
		public $body  = array();   // id => sealed body
		public $pays  = array();   // id => row
		public $tokens = array();  // id => the sealed token of the customer's link
		public $calls = array();   // [ op, args ]
		public $urls  = array();
		public $hops  = array();   // how many redirects each request would have followed
		public $heads = array();   // the headers of the last request
		/** What goes wrong: op => [ 'down' | 'lost' (done, but no answer) | 'rubbish' | an error code, ... ], one per call. */
		public $wrong = array();
		/** Run just before an operation: op => callable( array &$args, $store ), once. */
		public $before = array();
		/** Answers for operations this stand-in has no records for (those about the billing system): op => result, error code, or Closure( $args, $store ). */
		public $say = array();
		public $health = array( 'ok' => true, 'service' => 'zdz-docs-gate', 'version' => '1.0.0', 'ready' => array( 'database' => true, 'bucket' => true, 'gate_secret' => true ) );
		private $n = 0;

		public function __invoke( $url, $args ) {
			$this->urls[] = $url;
			$this->hops[] = $args['redirection'] ?? 5;   // what WordPress follows unless told not to
			if ( 'GET' === $args['method'] ) {
				return self::http( 200, $this->health );
			}
			$this->heads = $args['headers'];
			$req         = json_decode( $args['body'], true );
			$op          = (string) $req['op'];
			$in          = (array) $req['args'];
			$this->calls[] = array( $op, $in );
			$wrong         = isset( $this->wrong[ $op ] ) && $this->wrong[ $op ] ? array_shift( $this->wrong[ $op ] ) : '';
			if ( 'down' === $wrong ) {
				return new WP_Error( 'http', 'no answer' );
			}
			if ( 'rubbish' === $wrong ) {
				return array( 'response' => array( 'code' => 502 ), 'body' => '<html>' );
			}
			if ( '' !== $wrong && 'lost' !== $wrong ) {
				return self::http( 409, array( 'ok' => false, 'error' => $wrong, 'message' => 'for a developer' ) );
			}
			if ( isset( $this->before[ $op ] ) ) {
				$f = $this->before[ $op ];
				unset( $this->before[ $op ] );
				$f( $in, $this );
			}
			$r = $this->answer( $op, $in );
			if ( 'lost' === $wrong ) {
				return new WP_Error( 'http', 'timed out' );
			}
			return is_string( $r ) ? self::http( 409, array( 'ok' => false, 'error' => $r, 'message' => 'for a developer' ) ) : self::http( 200, array( 'ok' => true, 'result' => $r ) );
		}

		private static function http( int $code, array $data ): array {
			return array( 'response' => array( 'code' => $code ), 'body' => json_encode( $data ) );
		}

		private static function sealed( $v ): bool { return is_string( $v ) && 1 === preg_match( '#^s1:[A-Za-z0-9+/]{56,}={0,2}\z#', $v ); }

		/** The next id: twenty letters, different each time. */
		public function id( string $p ): string {
			$this->n++;
			return $p . '_' . str_pad( strtr( base_convert( (string) $this->n, 10, 26 ), '0123456789abcdefghijklmnop', 'abcdefghijklmnopqrstuvwxyz' ), 20, 'q', STR_PAD_LEFT );
		}

		public function now(): string { return gmdate( 'Y-m-d\TH:i:s\Z' ); }

		private function paid( string $id ): int {
			return array_sum( array_map( static function ( $p ) use ( $id ) { return $p['doc_id'] === $id && ! $p['void'] ? $p['amount_cents'] : 0; }, $this->pays ) );
		}

		private function answer( string $op, array $a ) {
			$id = (string) ( $a['id'] ?? '' );
			$d  = $this->docs[ $id ] ?? null;
			if ( array_key_exists( $op, $this->say ) ) {
				return $this->say[ $op ] instanceof Closure ? ( $this->say[ $op ] )( $a, $this ) : $this->say[ $op ];
			}
			switch ( $op ) {
				case 'stats':
					return array( 'docs' => array( 'waiting' => count( $this->docs ) ), 'approved' => 2, 'accept_waiting' => 1, 'accept_failed' => 1 );
				case 'doc.create':
					if ( ! self::sealed( $a['label'] ) || ! self::sealed( $a['body'] ) ) { return 'not_sealed'; }
					if ( in_array( $a['number'], array_column( $this->docs, 'number' ), true ) ) { return 'number_taken'; }
					$new = $this->id( 'd' );
					$this->docs[ $new ] = array( 'id' => $new, 'version' => 1, 'status' => 'draft', 'paid_cents' => 0, 'created_at' => $this->now(), 'updated_at' => $this->now(), 'emailed_at' => '', 'emailed_count' => 0, 'fb_state' => 'waiting', 'fb_id' => '', 'fb_number' => '', 'fb_note' => '',
						'fb_checked' => 0, 'view_at' => '', 'approved_at' => '', 'fb_accept' => '', 'from_doc' => (string) ( $a['from_doc'] ?? '' ), 'from_fb' => (string) ( $a['from_fb'] ?? '' ) ) + array_diff_key( $a, array( 'body' => 1, 'from_doc' => 1, 'from_fb' => 1 ) );
					$this->body[ $new ] = $a['body'];
					return array( 'id' => $new, 'version' => 1, 'number' => $a['number'] );
				case 'doc.update':
					if ( ! $d ) { return 'not_found'; }
					if ( '' !== $d['approved_at'] ) { return 'approved'; }
					if ( 'waiting' !== $d['fb_state'] || $d['fb_checked'] || 'void' === $d['status'] ) { return 'locked'; }
					if ( $d['version'] !== (int) $a['base_version'] ) { return 'changed'; }
					if ( $a['total_cents'] < $this->paid( $id ) ) { return 'below_paid'; }
					$this->docs[ $id ] = array_merge( $d, array( 'version' => $d['version'] + 1, 'total_cents' => $a['total_cents'], 'label' => $a['label'], 'updated_at' => $this->now(), 'updated_by' => $a['updated_by'] ) );
					$this->body[ $id ] = $a['body'];
					return array( 'id' => $id, 'version' => $d['version'] + 1 );
				case 'doc.get':
					if ( ! $d ) { return 'not_found'; }
					return array( 'doc' => array( 'paid_cents' => $this->paid( $id ) ) + $d, 'body' => $this->body[ $id ], 'pays' => array_values( array_reverse( array_filter( $this->pays, static function ( $p ) use ( $id ) { return $p['doc_id'] === $id; } ) ) ) );
				case 'doc.find':
					foreach ( $this->docs as $x ) {
						if ( $x['number'] === $a['number'] ) { return array( 'doc' => $x ); }
					}
					return 'not_found';
				case 'doc.list':
					$out = array();
					$cur = (string) ( $a['before'] ?? '' );
					$all = $this->docs;
					uasort( $all, static function ( $x, $y ) { return strcmp( $y['updated_at'] . '|' . $y['id'], $x['updated_at'] . '|' . $x['id'] ); } );
					foreach ( $all as $x ) {
						if ( ( '' !== $cur && strcmp( $x['updated_at'] . '|' . $x['id'], $cur ) >= 0 ) || ( isset( $a['kind'] ) && $x['kind'] !== $a['kind'] ) || ( isset( $a['created_by'] ) && $x['created_by'] !== (int) $a['created_by'] ) ) { continue; }
						if ( count( $out ) >= (int) ( $a['limit'] ?? 100 ) ) {
							$last = end( $out );
							return array( 'docs' => $out, 'next' => $last['updated_at'] . '|' . $last['id'] );
						}
						$out[] = array( 'paid_cents' => $this->paid( $x['id'] ) ) + $x;
					}
					return array( 'docs' => $out, 'next' => null );
				case 'doc.emailed':
					$this->docs[ $id ] = array_merge( $d, array( 'emailed_at' => $this->now(), 'emailed_count' => $d['emailed_count'] + 1, 'status' => 'emailed' ) );
					return array( 'doc' => $this->docs[ $id ] );
				case 'doc.void':
					if ( ! $d ) { return 'not_found'; }
					if ( $this->paid( $id ) > 0 ) { return 'has_payments'; }
					if ( 'waiting' !== $d['fb_state'] || $d['fb_checked'] ) { return 'sent_to_billing'; }
					$this->docs[ $id ]['status'] = 'void';
					return array( 'doc' => $this->docs[ $id ] );
				case 'doc.view':
					if ( ! $d || 'void' === $d['status'] ) { return $d ? 'void' : 'not_found'; }
					if ( ! self::sealed( $a['view_sealed'] ) ) { return 'not_sealed'; }
					if ( '' === $d['view_at'] ) {   // the first token it is given is the document's
						$this->docs[ $id ]['view_at'] = $this->now();
						$this->tokens[ $id ]          = $a['view_sealed'];
					}
					return array( 'doc' => $this->docs[ $id ] + array( 'view_sealed' => $this->tokens[ $id ] ) );
				case 'doc.unview':
					if ( isset( $a['view_at'] ) && $a['view_at'] !== $d['view_at'] && '' !== $d['view_at'] ) { return 'changed'; }
					$this->docs[ $id ]['view_at'] = '';
					return array( 'doc' => $this->docs[ $id ], 'cleared' => true );
				case 'pay.add':
					$x = $this->docs[ (string) $a['doc_id'] ] ?? null;
					if ( isset( $this->pays[ (string) ( $a['id'] ?? '' ) ] ) ) { return array( 'pay' => $this->pays[ $a['id'] ], 'doc' => $x ); }
					if ( ! $x ) { return 'not_found'; }
					if ( 'invoice' !== $x['kind'] ) { return 'not_invoice'; }
					if ( $this->paid( $x['id'] ) + $a['amount_cents'] > $x['total_cents'] ) { return 'over'; }
					$this->pays[ $a['id'] ] = $a + array( 'void' => 0, 'created_at' => $this->now(), 'fb_state' => 'waiting', 'fb_checked' => 0, 'fb_at' => '' );
					return array( 'pay' => $this->pays[ $a['id'] ], 'doc' => $x );
				case 'pay.void':
					if ( ! isset( $this->pays[ $id ] ) ) { return 'not_found'; }
					if ( 'waiting' !== $this->pays[ $id ]['fb_state'] ) { return 'sent_to_billing'; }
					$this->pays[ $id ]['void'] = 1;
					return array( 'pay' => $this->pays[ $id ], 'doc' => array() );
			}
			return 'unknown_op';
		}

		/* ---- what a test reads ---- */

		public function ops(): array { return array_column( $this->calls, 0 ); }
		public function last( string $op ): array {
			foreach ( array_reverse( $this->calls ) as $c ) {
				if ( $c[0] === $op ) { return $c[1]; }
			}
			return array();
		}
		public function opened( string $id ): array { return (array) ZEST_Docs_Gate::unseal( $this->body[ $id ] ?? '' ); }
		public function label( string $id ): array { return (array) ZEST_Docs_Gate::unseal( $this->docs[ $id ]['label'] ?? '' ); }
	}
}

if ( ! function_exists( 'zdz_test_deskcore_start' ) ) {
	/** A team (id => [ role, code, name? ]), a desk that is on, an empty store: [ store, db, mails ]. */
	function zdz_test_deskcore_start( array $people ): array {
		zdz_test_estfu_people( $people );
		foreach ( $people as $id => $p ) {
			$GLOBALS['zdz_test_user_names'][ $id ] = $p[2] ?? 'Person ' . $id;
			$GLOBALS['zdz_test_user_emails'][ $id ] = isset( $p[2] ) ? strtolower( $p[2] ) . '@example.org' : '';
			if ( '' === $p[1] ) {
				unset( $GLOBALS['zdz_test_user_meta'][ $id ]['zdz_user_initials'] );
			}
		}
		$GLOBALS['wpdb']                 = new ZDZ_Test_DeskCore_DB();
		$GLOBALS['zdz_test_transients']  = array();
		$GLOBALS['zdz_test_home']        = 'https://app.example.com';
		$GLOBALS['zdz_test_filters']     = array( 'zdz_extra_allowed_apps' => array( 'ZEST_Desk', 'grant' ) );
		$GLOBALS['zdz_test_options']     = array(
			'zest_desk_mode'                    => 'on',
			'zest_desk_since'                   => '2026-01-05T10:00:00Z',
			'zest_docs_gate_url'                => 'https://docs.example.com',
			ZDZ_Item_Engine::SCHEMA_OPTION      => ZDZ_Item_Engine::SCHEMA_VERSION,
			ZEST_Client_Index::STATE_OPTION     => array( 'complete' => true ),
			ZEST_Client_Index::DB_OPTION        => ZEST_Client_Index::DB_VERSION,
			ZDZ_Business_Profile::OPTION        => array( 'identity' => array( 'trading_name' => 'Example Co' ), 'contact' => array( 'phone' => '555-0100' ) ),
		);
		$store                      = new ZDZ_Test_DeskCore_Store();
		$mails                      = new ZDZ_Test_DeskCore_Mails();
		ZEST_Docs_Gate::$transport  = $store;
		ZEST_Docs_Gate::$secret     = 'example-secret-0123456789-abcdefghij';
		ZEST_Docs_Gate::$key        = base64_encode( str_repeat( "\x01", 32 ) );
		ZEST_Desk::$screens         = true;
		ZEST_Desk::$request         = new ZDZ_Test_DeskCore_Request();
		ZEST_Desk::$mailer          = $mails;
		zdz_test_deskcore_flush();
		return array( $store, $GLOBALS['wpdb'], $mails );
	}

	/** Every cache of one request, forgotten: the next press is a new one. */
	function zdz_test_deskcore_flush(): void {
		zdz_test_estfu_flush();
		ZEST_Desk::flush();
		foreach ( array( 'ZEST_Desk_Old', 'ZEST_Desk_Catchup' ) as $part ) {
			if ( method_exists( $part, 'flush' ) ) {
				call_user_func( array( $part, 'flush' ) );
			}
		}
		ZEST_Docs_Gate::flush_creds();
		ZDZ_Business_Profile::flush();
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		if ( class_exists( 'ZDZ_Data_Permissions', false ) ) {
			$cache = new ReflectionProperty( 'ZDZ_Data_Permissions', 'resolved_cache' );
			$cache->setAccessible( true );
			$cache->setValue( null, array() );
		}
		$installed = new ReflectionProperty( 'ZEST_Client_Index', 'installed' );
		$installed->setAccessible( true );
		$installed->setValue( null, null );
	}

	/** One request of one person: $action without its prefix, the posted fields. */
	function zdz_test_deskcore_press( int $uid, string $action, array $post = array() ): ZDZ_Test_DeskCore_Reply {
		zdz_test_deskcore_flush();
		$GLOBALS['zdz_test_current_user'] = $uid;
		$_POST                            = array_map( static function ( $v ) {
			return is_array( $v ) ? json_encode( $v ) : (string) $v;
		}, $post );
		$_POST                            = array_map( 'addslashes', $_POST );
		try {
			call_user_func( array( 'ZEST_Desk', 'ajax_' . $action ) );
		} catch ( ZDZ_Test_DeskCore_Reply $r ) {
			return $r;
		} finally {
			$_POST = array();
		}
		throw new RuntimeException( $action . ' ended without an answer' );
	}

	function zdz_test_deskcore_end(): void {
		ZEST_Docs_Gate::$transport = null;
		ZEST_Docs_Gate::$secret    = null;
		ZEST_Docs_Gate::$key       = null;
		ZEST_Desk::$screens        = null;
		ZEST_Desk::$request        = null;
		ZEST_Desk::$mailer         = null;
		ZEST_Desk::$clock          = null;
		ZEST_Desk::$exec_limit     = null;
		$GLOBALS['zdz_test_options'] = array();
		zdz_test_deskcore_flush();
		zdz_test_estfu_teardown();
		unset( $GLOBALS['zdz_test_user_names'], $GLOBALS['zdz_test_user_emails'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_home'] );
	}
}
