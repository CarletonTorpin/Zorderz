<?php
/**
 * Shared stand-ins for the tests of the owner's lists, the saved copy, changes made in the billing system and extra
 * pieces: the Estimates database (ZDZ_Test_EstFu_DB) with every column the app has, the app's own invoices, and the two
 * copies other apps keep (the stored ledger's invoices and estimates, the charts app's lines). Every double carries the
 * ZDZ_Test_EstBook_ prefix, because the whole suite runs in one PHP process.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/estimate-followup-stubs.php';
require_once __DIR__ . '/prep-internal-doubles.php';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-for-you.php';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-capabilities.php';   // who may be given work
if ( ! function_exists( 'register_setting' ) ) {
	function register_setting( $group, $name, $args = array() ) { $GLOBALS['zdz_test_settings'][ $name ] = $args; }
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $k, $v = '', $deprecated = '', $autoload = true ) {
		if ( isset( $GLOBALS['zdz_test_options'][ $k ] ) ) {
			return false;
		}
		$GLOBALS['zdz_test_options'][ $k ] = $v;
		return true;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
foreach ( array( 'doc-renderer', 'book', 'book-ajax', 'change-note', 'fb-sizes', 'outside-watch', 'outside-pass', 'change-settings' ) as $zdz_estbk_f ) {
	require_once dirname( __DIR__, 3 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_estbk_f . '.php';
}
unset( $zdz_estbk_f );

if ( ! class_exists( 'ZDZ_Test_EstBook_DB' ) ) {
	/**
	 * The follow-up tests' database, with the rest of the app's columns and the copies. It also answers "SHOW COLUMNS
	 * FROM x LIKE 'y'", and a table named in `broken` fails every read the way a database does: an empty list, and the
	 * reason in last_error.
	 */
	final class ZDZ_Test_EstBook_DB {
		/** @var ZDZ_Test_EstFu_DB */
		public $in;
		public $prefix     = 'wp_';
		public $last_error = '';
		public $insert_id  = 0;
		/** @var string[] tables whose reads fail */
		public $broken = array();
		/** @var int statements that write, since the test last set it to 0 */
		public $writes = 0;

		public function __construct() {
			$this->in = new ZDZ_Test_EstFu_DB();
			foreach ( array(
				'reference TEXT DEFAULT \'\'', 'terms TEXT', 'discount_type TEXT DEFAULT \'none\'', 'discount_value REAL DEFAULT 0', 'tax_amount REAL DEFAULT 0',
				'shipping_amount REAL DEFAULT 0', 'updated_at TEXT', 'converted_invoice_id INTEGER DEFAULT 0',
			) as $col ) {
				$this->in->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN ' . $col );
			}
			$this->in->query( 'ALTER TABLE wp_zest_line_changes ADD COLUMN line_label TEXT DEFAULT \'\'' );
			$this->in->query( 'ALTER TABLE wp_zest_line_changes ADD COLUMN crm_lead INTEGER DEFAULT 0' );
			$this->in->query( 'CREATE TABLE wp_zest_invoices ( id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_number TEXT DEFAULT \'\', customer_name TEXT DEFAULT \'\', customer_org TEXT DEFAULT \'\', customer_city TEXT DEFAULT \'\','
				. ' salesperson TEXT DEFAULT \'\', items_json TEXT DEFAULT \'[]\', notes TEXT, total_amount REAL DEFAULT 0, amount_paid REAL DEFAULT 0, status TEXT DEFAULT \'draft\', doc_date TEXT, due_date TEXT,'
				. ' paid_at TEXT, created_at TEXT DEFAULT \'2026-01-05 10:00:00\' )' );
			$this->in->query( 'CREATE TABLE wp_zana_ledger_invoices ( invoice_id INTEGER PRIMARY KEY, invoice_number TEXT DEFAULT \'\', customer_name TEXT DEFAULT \'\', city TEXT DEFAULT \'\', zip TEXT DEFAULT \'\','
				. ' inv_date TEXT, due_date TEXT, paid_date TEXT, amount REAL DEFAULT 0, paid REAL DEFAULT 0, outstanding REAL DEFAULT 0, status INTEGER DEFAULT 2, rep_code TEXT DEFAULT \'\', rep_inferred INTEGER DEFAULT 0,'
				. ' vis_state INTEGER DEFAULT 0, synced_at TEXT DEFAULT \'2026-01-20 16:00:00\' )' );
			$this->in->query( 'CREATE TABLE wp_zana_ledger_estimates ( estimate_id INTEGER PRIMARY KEY, estimate_number TEXT DEFAULT \'\', customer_name TEXT DEFAULT \'\', city TEXT DEFAULT \'\', est_date TEXT,'
				. ' amount REAL DEFAULT 0, status_label TEXT DEFAULT \'\', accepted INTEGER DEFAULT 0, invoiced INTEGER DEFAULT 0, rep_code TEXT DEFAULT \'\', mix TEXT, vis_state INTEGER DEFAULT 0,'
				. ' synced_at TEXT DEFAULT \'2026-01-20 16:00:00\' )' );
			$this->in->query( 'CREATE TABLE wp_zch_feed ( invoice_id INTEGER PRIMARY KEY, invoice_number TEXT DEFAULT \'\', estimate_id TEXT DEFAULT \'\', vis_state INTEGER DEFAULT 0, row_json TEXT DEFAULT \'{}\' )' );
		}

		private function bad( $sql ): bool {
			foreach ( $this->broken as $t ) {
				if ( false !== strpos( (string) $sql, $t ) && 0 !== strpos( (string) $sql, 'SHOW' ) ) {
					$this->last_error = 'the read failed';
					return true;
				}
			}
			return false;
		}
		private function done( $r ) {
			$this->last_error = $this->in->last_error;
			$this->insert_id  = $this->in->insert_id;
			return $r;
		}
		public function prepare( $sql, ...$a ) { return $this->in->prepare( $sql, ...$a ); }
		public function esc_like( $s ) { return $this->in->esc_like( $s ); }
		public function suppress_errors( $on = true ) { return false; }
		public function get_charset_collate() { return ''; }
		public function get_var( $sql ) {
			if ( preg_match( "/^SHOW COLUMNS FROM (\S+) LIKE '([^']*)'/", (string) $sql, $m ) ) {
				return in_array( $m[2], $this->in->columns( $m[1] ), true ) ? $m[2] : null;
			}
			return $this->bad( $sql ) ? null : $this->done( $this->in->get_var( $sql ) );
		}
		public function get_row( $sql, $o = null ) { return $this->bad( $sql ) ? null : $this->done( $this->in->get_row( $sql ) ); }
		public function get_results( $sql, $o = null ) { return $this->bad( $sql ) ? array() : $this->done( $this->in->get_results( $sql ) ); }
		public function get_col( $sql ) { return $this->bad( $sql ) ? array() : $this->done( $this->in->get_col( $sql ) ); }
		public function query( $sql ) { ++$this->writes; return $this->bad( $sql ) ? false : $this->done( $this->in->query( self::table_made_here( (string) $sql ) ) ); }

		/** A CREATE TABLE as the app writes it, in this database's words: the same columns, defaults and unique key. */
		private static function table_made_here( string $sql ): string {
			if ( ! preg_match( '/^(CREATE TABLE IF NOT EXISTS \S+) \((.*)\)\s*$/s', $sql, $m ) ) {
				return $sql;
			}
			$out = array();
			foreach ( preg_split( '/,\s*\n/', trim( $m[2] ) ) as $l ) {
				$l = trim( $l );
				if ( preg_match( '/^UNIQUE KEY \w+ (\(.*\))$/', $l, $k ) ) {
					$out[] = 'UNIQUE ' . $k[1];
				} elseif ( ! preg_match( '/^(?:PRIMARY )?KEY /', $l ) ) {
					$out[] = preg_replace( '/^(\w+)\s+BIGINT(?:\(20\))? UNSIGNED NOT NULL AUTO_INCREMENT$/', '$1 INTEGER PRIMARY KEY AUTOINCREMENT', $l );
				}
			}
			return $m[1] . ' (' . implode( ', ', $out ) . ')';
		}
		public function insert( $t, $d, $f = null ) { ++$this->writes; return $this->bad( $t ) ? false : $this->done( $this->in->insert( $t, $d ) ); }
		public function update( $t, $d, $w, $f = null, $wf = null ) { ++$this->writes; return $this->bad( $t ) ? false : $this->done( $this->in->update( $t, $d, $w ) ); }

		/** One estimate of this app's. */
		public function estimate( array $over = array() ): int { return $this->done( $this->in->estimate( $over ) ); }
		/** One invoice in the stored ledger; $feed: the charts app's copy { estimate, L: lines }, or null for none. */
		public function invoice( int $id, array $over = array(), ?array $feed = null ): void {
			$this->in->insert( 'wp_zana_ledger_invoices', $over + array( 'invoice_id' => $id, 'invoice_number' => (string) $id, 'customer_name' => 'Morgan Example', 'inv_date' => '2026-01-10', 'due_date' => '2026-02-10' ) );
			if ( null !== $feed ) {
				$this->in->insert( 'wp_zch_feed', array( 'invoice_id' => $id, 'estimate_id' => (string) ( $feed['estimate'] ?? '' ), 'row_json' => json_encode( array( 'L' => $feed['L'] ?? array() ) ) ) );
			}
		}
		/** One estimate in the stored ledger. */
		public function ledger_estimate( int $id, array $over = array() ): void {
			$this->in->insert( 'wp_zana_ledger_estimates', $over + array( 'estimate_id' => $id, 'estimate_number' => (string) $id, 'customer_name' => 'Robin Example', 'est_date' => '2026-01-10', 'amount' => 100, 'status_label' => 'sent' ) );
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_EstBook_Billing' ) ) {
	/**
	 * The billing system, for ZEST_Billing_Doc::$transport: estimates and invoices by id, and its lists of what changed or
	 * is dated since a day. A write moves the document's `updated` stamp on by a minute, as the billing system does. `down`:
	 * nothing answers; `down_after`: nothing answers once this many calls were made. `overheard`: this site's own listener is
	 * told of every request for one document, as WordPress does.
	 */
	final class ZDZ_Test_EstBook_Billing {
		public $docs       = array( 'estimate' => array(), 'invoice' => array() );
		public $calls      = array();
		public $down       = false;
		public $down_after = 0;
		/** @var callable|null what a write stores in place of what it was sent */
		public $rewrite = null;
		/** @var bool see above */
		public $overheard = false;
		/** @var callable|null what an answer to a write says in place of the document */
		public $answers = null;
		/** @var int pages every list says it has (0: as many as it has) */
		public $pages = 0;

		public function __invoke( $method, $path, $body = array() ) {
			$this->calls[] = $method . ' ' . $path;
			if ( $this->down || ( $this->down_after > 0 && count( $this->calls ) > $this->down_after ) ) {
				return null;
			}
			if ( 'LIST' === $method ) {
				$this->calls[ count( $this->calls ) - 1 ] .= ' ' . http_build_query( $body );
				$items = array_values( array_filter( $this->docs[ $path ], static function ( $d ) use ( $body ) {
					return (int) $d['vis_state'] === (int) ( $body['vis_state'] ?? 0 ) && substr( $d['updated'], 0, 10 ) >= ( $body['updated_min'] ?? '' ) && $d['create_date'] >= ( $body['date_min'] ?? '' );
				} ) );
				return array( 'items' => array_slice( $items, 100 * ( $body['page'] - 1 ), 100 ), 'pages' => $this->pages ? $this->pages : max( 1, (int) ceil( count( $items ) / 100 ) ) );
			}
			if ( ! preg_match( '#/(estimate|invoice)s/\1s/(\d+)#', $path, $m ) || ! isset( $this->docs[ $m[1] ][ $m[2] ] ) ) {
				return array( 'response' => array( 'result' => array() ) );
			}
			$d = &$this->docs[ $m[1] ][ $m[2] ];
			if ( 'PUT' === $method ) {
				foreach ( (array) ( $body[ $m[1] ] ?? array() ) as $k => $v ) {
					$d[ $k ] = $v;
				}
				if ( $this->rewrite ) {
					$d = call_user_func( $this->rewrite, $d );
				}
				$d['updated'] = self::later( $d );
			}
			$says   = 'PUT' === $method && $this->answers ? call_user_func( $this->answers, $d ) : $d;
			$answer = array( 'response' => array( 'result' => array( $m[1] => $says ) ) );
			if ( $this->overheard ) {
				ZEST_Outside_Watch::on_http( array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $answer ) ), 'response', 'Requests', array( 'method' => $method, 'body' => 'PUT' === $method ? json_encode( $body ) : null ), 'https://api.freshbooks.com' . $path );
			}
			return $answer;
		}

		private static function later( array $d ): string {
			return gmdate( 'Y-m-d H:i:s', strtotime( $d['updated'] . ' UTC' ) + 60 );
		}

		/** Somebody changes a document in the billing system itself: $change gets its lines and returns them. */
		public function by_hand( string $kind, string $id, callable $change ): array {
			$d            = &$this->docs[ $kind ][ $id ];
			$d['lines']   = array_values( $change( $d['lines'] ) );
			$d['updated'] = self::later( $d );
			return $d;
		}

		public function puts(): int {
			return count( preg_grep( '/^PUT/', $this->calls ) );
		}

		/** A document with these lines: [ name, description, quantity, price ]. */
		public function add( string $kind, int $id, string $number, array $lines, array $over = array() ): void {
			$out = array();
			foreach ( $lines as $l ) {
				$out[] = array( 'name' => $l[0], 'description' => $l[1], 'qty' => (string) $l[2], 'unit_cost' => array( 'amount' => number_format( $l[3] ?? 0, 2, '.', '' ), 'code' => 'USD' ), 'type' => 0 );
			}
			$this->docs[ $kind ][ (string) $id ] = $over + array( 'id' => $id, $kind . '_number' => $number, 'vis_state' => 0, 'create_date' => '2026-01-05', 'notes' => '', 'fname' => 'Morgan', 'lname' => 'Example', 'organization' => '', 'lines' => $out, 'updated' => '2026-01-05 09:00:00' );
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_EstBook_Crm' ) ) {
	/** The CRM, for ZEST_Nutshell::$test_client: a note added to a lead is on it when the lead is read again. */
	final class ZDZ_Test_EstBook_Crm {
		public $leads = array();
		/** @var string[] what the next notes meet, in order: refuse (not stored) | lose (stored, but the answer is lost); then all is well */
		public $next = array();
		/** @var int reads of a lead that fail, once this many were made (0: none) */
		public $blind_after = 0;
		public $reads       = 0;

		public function read_lead( $id ) {
			++$this->reads;
			if ( $this->blind_after > 0 && $this->reads > $this->blind_after ) {
				return null;
			}
			return $this->leads[ (int) $id ] ?? null;
		}
		public function add_note( $args ) {
			$how = array_shift( $this->next );
			if ( 'refuse' === $how ) {
				return null;
			}
			$this->leads[ (int) $args['entity']['id'] ]['notes'][] = array( 'body' => (string) $args['note'] );
			return 'lose' === $how ? null : array( 'id' => 1 );
		}
		/** The bodies on a lead; $first: only those whose first line holds this. */
		public function notes( int $lead, string $first = '' ): array {
			$b = array_column( $this->leads[ $lead ]['notes'] ?? array(), 'body' );
			return '' === $first ? $b : array_values( array_filter( $b, static function ( $n ) use ( $first ) { return false !== strpos( (string) strtok( $n, "\n" ), $first ); } ) );
		}
	}
}

if ( ! class_exists( 'ZDZ_Test_EstBook_Prep' ) ) {
	/**
	 * The preparation app's six answers (the zdz_prep_* filters), by the rules both apps follow: a widget and a gadget are
	 * kinds, a trim is a piece with no named kind, anything else is no piece. `on` false: it answers nothing.
	 */
	final class ZDZ_Test_EstBook_Prep {
		public $on    = true;
		public $paper = null;

		public function __construct() {
			foreach ( array( 'piece_kind', 'measurement_block', 'block_tally', 'lines_tally', 'reader_adjustments', 'paper' ) as $f ) {
				$GLOBALS['zdz_test_filters'][ 'zdz_prep_' . $f ] = function ( $was, $arg ) use ( $f ) {
					return $this->on ? $this->$f( $arg ) : $was;
				};
			}
		}
		private function piece_kind( string $t ): string {
			return preg_match( '/\b(widget|gadget)s?\b/i', $t, $m ) ? strtolower( $m[1] ) : ( preg_match( '/\btrims?\b/i', $t ) ? 'other' : '' );
		}
		private static function count( array $rows ): array {
			$t = array();
			foreach ( $rows as $r ) {
				if ( '' !== $r[0] && $r[1] > 0 ) {
					$t[ $r[0] ] = ( $t[ $r[0] ] ?? 0 ) + $r[1];
				}
			}
			ksort( $t );
			return array( 'total' => array_sum( $t ), 'types' => $t, 'bundle' => false );
		}
		private function lines_tally( array $lines ): array {
			return self::count( array_map( function ( $l ) { return array( $this->piece_kind( $l['name'] . ' - ' . $l['description'] ), (int) $l['qty'] ); }, $lines ) );
		}
		private function block_tally( string $b ): array {
			preg_match_all( '/^(.*)\x{00D7}\s*(\d+)\s*$/mu', $b, $m, PREG_SET_ORDER );
			return self::count( array_map( function ( $r ) { return array( $this->piece_kind( $r[1] ) ?: 'other', (int) $r[2] ); }, $m ) );
		}
		private static function at( string $n, string $label ): int {
			return preg_match( '/^' . $label . ':\s*(\S+)/m', $n, $m ) ? (int) strtotime( $m[1] ) : 0;
		}
		private static function is_block( string $n ): bool {
			return false !== strpos( (string) strtok( $n, "\n" ), 'ZDZ Measurements - FULL MEASUREMENTS' );
		}
		private function measurement_block( array $notes ): array {
			$best = '';
			foreach ( $notes as $n ) {
				if ( self::is_block( $n ) && ( '' === $best || self::at( $n, 'Measurements added' ) > self::at( $best, 'Measurements added' ) ) ) {
					$best = $n;
				}
			}
			$est = preg_match( '/^Estimate #:\s*(\d+)/m', $best, $m ) ? $m[1] : '';
			$add = preg_match( '/^Measurements added:\s*(.+)$/m', $best, $m ) ? $m[1] : '';
			return array( 'block' => $best, 'est' => $est, 'added_at' => $add, 'm_at' => max( self::at( $best, 'Measurements added' ), self::at( $best, 'Note written' ) ), 'tally' => $this->block_tally( $best ) );
		}
		/** What the reader is handed on top of the block: a note that names the block's estimate and is no newer is left out. */
		private function reader_adjustments( array $notes ): array {
			$base = $this->measurement_block( $notes );
			$at   = self::at( $base['block'], 'Measurements added' );
			return array_values( array_filter( $notes, static function ( $n ) use ( $base, $at ) {
				if ( self::is_block( $n ) ) {
					return false;
				}
				$named = preg_match( '/^Estimate #:\s*(\d+)/m', $n, $m ) && $m[1] === $base['est'];
				return ! ( $named && self::at( $n, 'Note written' ) <= $at );
			} ) );
		}
		private function paper( string $est ): ?array {
			return $this->paper;
		}
	}
}

if ( ! function_exists( 'zdz_test_estbook_start' ) ) {
	/** The team as in zdz_test_estfu_people(), on a fresh database with the copies. */
	function zdz_test_estbook_start( array $people = array() ): ZDZ_Test_EstBook_DB {
		zdz_test_estfu_people( $people );
		$GLOBALS['zdz_test_transients'] = array();
		$GLOBALS['wpdb']                = new ZDZ_Test_EstBook_DB();
		ZEST_Book::$limit               = null;
		ZEST_Change_Note::$scheduler    = static function ( ...$a ) { $GLOBALS['zdz_test_estbook_cron'][] = $a; };
		ZEST_Outside_Watch::$clock      = null;
		$GLOBALS['zdz_test_estbook_cron'] = array();
		ZDZ_Business_Profile::flush();
		return $GLOBALS['wpdb'];
	}
	function zdz_test_estbook_end(): void {
		ZEST_Book::$limit            = null;
		ZEST_Change_Note::$scheduler = null;
		ZEST_Outside_Watch::$clock   = null;
		unset( $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_estbook_cron'] );
		zdz_test_estfu_teardown();
		ZDZ_Business_Profile::flush();
	}

	/**
	 * One request of the app's, as the signed-in person: [ ok, data, status ], or null when it sent nothing. The suite's
	 * stand-ins end a request with an exception that carries the reply, whichever file defined them first (one of them gives
	 * no status), and they do not agree on what a good nonce is: the one in force is found by asking.
	 */
	function zdz_test_estbook_ajax( callable $request, int $uid, array $post = array() ): ?array {
		foreach ( array( 'good', 'good-' . ( defined( 'ZEST_NONCE' ) ? ZEST_NONCE : 'zest_nonce' ) ) as $nonce ) {
			$r = zdz_test_estbook_ajax_once( $request, $uid, $post + array( 'nonce' => $nonce ) );
			if ( null === $r || 'bad nonce' !== ( is_array( $r[1] ) ? ( $r[1]['message'] ?? '' ) : $r[1] ) ) {
				break;
			}
		}
		return $r;
	}

	function zdz_test_estbook_ajax_once( callable $request, int $uid, array $post ): ?array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		$_POST                            = $post;
		$_REQUEST                         = $_POST;
		try {
			call_user_func( $request );
		} catch ( \Exception $e ) {
			if ( ! property_exists( $e, 'ok' ) ) {
				throw $e;
			}
			return array( $e->ok, $e->data, (int) ( $e->status ?? 0 ) );
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
		return null;
	}
}
