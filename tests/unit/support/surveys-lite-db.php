<?php
/**
 * The survey tables in a real (SQLite, in memory) database, for tests of what the app's statements do: the tables are
 * made from the app's own CREATE statements, the statements run as the app writes them, and MySQL's named locks and its
 * "on duplicate key" are translated. Beside it a CRM that keeps leads, contacts and notes, and a world of people.
 *
 * Made-up data; nothing is sent anywhere.
 *
 * @package Zorderz\Tests
 */

require_once dirname( __DIR__ ) . '/surveys-test-doubles.php';

if ( ! function_exists( 'dbDelta' ) ) {
	/** Other test files of the same process have databases of their own, which take a statement as it is. */
	function dbDelta( $sql ) {
		$db = $GLOBALS['wpdb'];
		method_exists( $db, 'create' ) ? $db->create( (string) $sql ) : $db->query( $sql );
		return array();
	}
}

class ZSV_Lite_DB {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $users      = 'wp_users';
	public $last_error = '';
	public $insert_id  = 0;
	public $locks      = array();
	public $proc       = 'A';
	public $broken     = array();   // parts of a statement that fail
	public $ran        = array();   // every statement, in order
	private $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );   // as MySQL hands values over
		$this->pdo->sqliteCreateFunction( 'CONCAT', static function ( ...$a ) { return implode( '', $a ); }, -1 );
	}

	public function get_charset_collate() { return ''; }

	public function create( string $sql ): void {
		if ( ! preg_match( '/CREATE TABLE (\w+) \((.*)\)\s*;?\s*$/s', $sql, $m ) ) {
			throw new RuntimeException( 'not a table: ' . $sql );
		}
		$cols = $index = array();
		foreach ( preg_split( '/,\s*\n/', $m[2] ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^UNIQUE KEY \w+ \((.+)\)$/', $line, $k ) ) {
				$index[] = "CREATE UNIQUE INDEX {$m[1]}_u" . count( $index ) . " ON {$m[1]} ({$k[1]})";
			} elseif ( ! preg_match( '/^(PRIMARY )?KEY /', $line ) ) {
				$cols[] = 1 === preg_match( '/AUTO_INCREMENT/', $line ) ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : str_replace( ' unsigned', '', $line );
			}
		}
		$this->pdo->exec( "CREATE TABLE IF NOT EXISTS {$m[1]} (" . implode( ', ', $cols ) . ')' ); // sentinel:allow PDO's exec on a test database in memory, no shell
		foreach ( $index as $i ) {
			$this->pdo->exec( str_replace( 'UNIQUE INDEX', 'UNIQUE INDEX IF NOT EXISTS', $i ) ); // sentinel:allow PDO's exec on a test database in memory, no shell
		}
	}

	public function prepare( $q, ...$a ) {
		$a = 1 === count( $a ) && is_array( $a[0] ) ? array_values( $a[0] ) : $a;
		$n = 0;
		$q = preg_replace_callback( '/%[sdf]/', function ( $m ) use ( $a, &$n ) {
			if ( ! array_key_exists( $n, $a ) ) {
				throw new RuntimeException( 'a placeholder without its value' );
			}
			$v = $a[ $n++ ];
			return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : $this->pdo->quote( (string) $v ) );
		}, str_replace( '%%', "\x01", $q ) );
		if ( $n !== count( $a ) ) {
			throw new RuntimeException( 'more values than placeholders' );
		}
		return str_replace( "\x01", '%', $q );
	}

	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }

	private function run( string $q ) {
		$this->last_error = '';
		$this->ran[]      = $q;
		foreach ( $this->broken as $part ) {
			if ( false !== strpos( $q, $part ) ) {
				$this->last_error = 'the statement failed';
				return false;
			}
		}
		if ( preg_match( "/SELECT (GET|RELEASE)_LOCK\('([^']+)'/", $q, $m ) ) {
			$mine = ( $this->locks[ $m[2] ] ?? $this->proc ) === $this->proc;
			if ( $mine && 'GET' === $m[1] ) {
				$this->locks[ $m[2] ] = $this->proc;
			} elseif ( $mine ) {
				unset( $this->locks[ $m[2] ] );
			}
			return array( array( 'l' => $mine ? '1' : '0' ) );
		}
		if ( false !== strpos( $q, 'FROM wp_options' ) && preg_match( "/option_name = '([^']+)'/", $q, $m ) ) {
			$o = (array) ( $GLOBALS['zdz_test_options'] ?? array() );
			return array_key_exists( $m[1], $o ) ? array( array( 'option_value' => is_scalar( $o[ $m[1] ] ) ? (string) $o[ $m[1] ] : serialize( $o[ $m[1] ] ) ) ) : array();
		}
		$q = preg_replace_callback( '/ON DUPLICATE KEY UPDATE (.+)$/s', static function ( $m ) { return 'ON CONFLICT DO UPDATE SET ' . preg_replace( '/VALUES\((\w+)\)/', 'excluded.$1', $m[1] ); }, $q );
		try {
			if ( preg_match( '/^\s*(SELECT|SHOW)/i', $q ) ) {
				return $this->pdo->query( $q )->fetchAll( PDO::FETCH_ASSOC );
			}
			$n               = $this->pdo->exec( $q ); // sentinel:allow PDO's exec on a test database in memory, no shell
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return $n;
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}

	public function get_results( $q, $out = null ) { $r = $this->run( (string) $q ); return is_array( $r ) ? $r : array(); }
	public function get_row( $q, $out = null ) { $r = $this->run( (string) $q ); return is_array( $r ) && $r ? $r[0] : null; }
	public function get_var( $q ) { $r = $this->get_row( $q ); return $r ? reset( $r ) : null; }
	public function get_col( $q ) { return array_map( 'reset', $this->get_results( $q ) ); }
	public function query( $q ) { $r = $this->run( (string) $q ); return is_array( $r ) ? count( $r ) : $r; }

	private function lit( $v ): string { return null === $v ? 'NULL' : ( is_int( $v ) || is_float( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) ); }
	public function insert( $t, $data, $f = null ) {
		if ( null !== $f && count( $f ) !== count( $data ) ) {
			throw new RuntimeException( 'formats and values do not match' );
		}
		return $this->run( "INSERT INTO $t (" . implode( ', ', array_keys( $data ) ) . ') VALUES (' . implode( ', ', array_map( array( $this, 'lit' ), $data ) ) . ')' );
	}
	public function update( $t, $data, $where, $f = null, $wf = null ) {
		$set = $w = array();
		foreach ( $data as $k => $v ) { $set[] = "$k = " . $this->lit( $v ); }
		foreach ( $where as $k => $v ) { $w[] = "$k = " . $this->lit( $v ); }
		return $this->run( "UPDATE $t SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $w ) );
	}

	/** One follow-up, with what a test does not say filled in. */
	public function follow_up( array $more = array() ): int {
		$this->insert( 'wp_zdz_survey_leads', $more + array( 'batch_id' => 1, 'first_name' => 'Sam', 'last_name' => 'Example', 'email' => 'sam@example.com', 'operator_status' => 'satisfied', 'status' => 'created', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
		return $this->insert_id;
	}
	public function row( int $id ): array { return (array) $this->get_row( "SELECT * FROM wp_zdz_survey_leads WHERE id = $id" ); }
}

/** A CRM that keeps leads, contacts, and notes, and says how each request ended. */
class ZSV_Lite_CRM {
	public $leads    = array();   // id => [ status, notes, … ]
	public $calls    = array();   // lead id => activities; null: it does not answer about them
	public $contacts = array();   // id => [ email, tags, leads, notes ]
	public $people   = array( array( 'id' => 71 ) );
	public $sets     = array();   // pipelines
	public $silent   = false;     // it does not answer at all
	public $refuses  = array();   // method => words
	public $asked    = array();   // [ method, params ]
	public $notes    = array();   // "Leads:7" => bodies

	public function rpc_outcome( string $method, array $p = array(), int $timeout = 30 ): array {
		$this->asked[] = array( $method, $p );
		$no            = array( 'ok' => false, 'result' => null, 'code' => 0, 'error' => '' );
		if ( $this->silent ) {
			return $no;
		}
		if ( isset( $this->refuses[ $method ] ) ) {
			return array( 'code' => 400, 'error' => $this->refuses[ $method ] ) + $no;
		}
		$r = $this->answer( $method, $p );
		return is_string( $r ) ? array( 'code' => 400, 'error' => $r ) + $no : array( 'ok' => null !== $r, 'result' => $r, 'code' => 200, 'error' => '' );
	}
	public function rpc_call( string $method, array $p = array() ) { return $this->rpc_outcome( $method, $p )['result']; }
	public function get_lead( $id, $rev = '0' ) { return $this->rpc_call( 'getLead', array( 'leadId' => $id ) ); }
	public function get_activities( $q ) { return $this->rpc_call( 'findActivities', $q ); }
	public function add_note( $a ) { return $this->rpc_call( 'newNote', $a ); }
	public function create_lead( $a ) { return $this->rpc_call( 'newLead', $a ); }
	public function resolve_won_outcome() { return $this->silent ? null : array( 'id' => 5, 'name' => 'Won' ); }
	public function close_lead_by_outcome( $id, $outcome, $note = '' ) {
		if ( $this->silent ) {
			return array( 'closed' => false, 'verified' => false, 'status' => 0 );
		}
		$this->leads[ (int) $id ]['status'] = 10;
		return array( 'closed' => true, 'verified' => true, 'status' => 10 );
	}

	private function answer( string $m, array $p ) {
		switch ( $m ) {
			case 'getLead':
				return $this->leads[ (int) $p['leadId'] ] ?? 'Lead not found';
			case 'findActivities':
				return array_key_exists( (int) $p['entityId'], $this->calls ) ? $this->calls[ (int) $p['entityId'] ] : array();
			case 'findUsers':
				return $this->people;
			case 'findStagesets':
				return $this->sets;
			case 'searchByEmail':
				$hit = array_filter( $this->contacts, static function ( $c ) use ( $p ) { return strtolower( $c['email'] ?? '' ) === strtolower( $p['emailAddressString'] ); } );
				return array( 'contacts' => array_map( static function ( $id ) { return array( 'id' => $id, 'entityType' => 'Contacts' ); }, array_keys( $hit ) ), 'accounts' => array() );
			case 'searchContacts':
				return array_map( static function ( $id ) { return array( 'id' => $id, 'entityType' => 'Contacts' ); }, array_keys( $this->contacts ) );
			case 'getContact':
				return isset( $this->contacts[ (int) $p['contactId'] ] ) ? array( 'id' => (int) $p['contactId'], 'rev' => '3' ) + $this->contacts[ (int) $p['contactId'] ] : 'Contact not found';
			case 'editContact':
				$this->contacts[ (int) $p['contactId'] ] = $p['contact'] + $this->contacts[ (int) $p['contactId'] ];
				return array( 'id' => (int) $p['contactId'] );
			case 'newContact':
				$id = 500 + count( $this->contacts );
				$this->contacts[ $id ] = array( 'email' => $p['contact']['email'][0]['address'] ?? '', 'made' => $p['contact'] );
				return array( 'id' => $id );
			case 'newLead':
				$id = 9001 + count( $this->leads );
				$this->leads[ $id ] = array( 'id' => $id, 'status' => 0, 'made' => $p['lead'] );
				return array( 'id' => $id );
			case 'newNote':
				$this->notes[ ucfirst( strtolower( $p['entity']['entityType'] ) ) . ':' . $p['entity']['id'] ][] = $p['note']['body'];
				return array( 'id' => 1 );
		}
		return null;
	}
	/** The requests of one kind. */
	public function asked( string $method ): array { return array_values( array_column( array_filter( $this->asked, static function ( $a ) use ( $method ) { return $method === $a[0]; } ), 1 ) ); }
}

/** An empty site: the tables, no settings, a CRM. Hands back the database. */
function zsv_lite_site(): ZSV_Lite_DB {
	$GLOBALS['zdz_test_options'] = array( 'zsv_db_version' => '2.15.0' );
	unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'] );
	$db = $GLOBALS['wpdb'] = new ZSV_Lite_DB();
	ZSV_DB::install();
	return $db;
}
