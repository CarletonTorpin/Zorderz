<?php
/**
 * Every table of the theme and the apps, on a real database: installing makes it, with every column and key its
 * definition names; no statement on the way fails or draws a warning; opening another page or replacing the files
 * changes nothing; and every column holds what its definition says it can hold.
 *
 * The definitions are read from the code (tests/unit/support/table-definitions.php) and the statements were noted while
 * the site was installed (tests/integration/support/site.php), so a new table is covered on the day it is written. What
 * a definition may look like is tests/unit/SchemaDefinitionsTest.php.
 *
 * @package Zorderz\Tests
 */

final class SchemaTest extends ZDZ_Database_Case {

	protected $in_transaction = false; // it makes tables

	/** A step's statements. */
	private static function step( string $name ): array {
		return ZDZ_Test_Site::$steps[ $name ];
	}

	/**
	 * Every definition the site was given while it was installed: table => [ definition, ... ] in the order they came
	 * (a later version of a table has one of its own).
	 */
	private static function given(): array {
		static $out = null;
		if ( null !== $out ) {
			return $out;
		}
		$out = array();
		foreach ( array( 'install', 'first page', 'first use' ) as $name ) {
			$sent = array_filter( ZDZ_DB_Watch::ddl( self::step( $name )['log'] ), function ( $sql ) {
				return 1 === preg_match( '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?\S+\s*\(/i', $sql );
			} );
			foreach ( array_merge( self::step( $name )['defined'], $sent ) as $sql ) {
				if ( preg_match( '/^CREATE\s+TABLE\s/i', $sql ) ) {
					$def = array( 'sql' => $sql ) + ZDZ_Table_Definitions::parse( $sql );
					$out[ $def['table'] ][ md5( $sql ) ] = $def;
				}
			}
		}
		return array_map( 'array_values', $out );
	}

	/** What tells one definition from another: its columns' names, in their order. */
	private static function mark( array $def ): string {
		return implode( ',', array_keys( $def['columns'] ) );
	}

	/** A table's columns as the server shows them: name in lower case => { Type, Null, Default }. */
	private function columns( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "DESCRIBE `{$table}`" ) as $c ) {
			$out[ strtolower( $c->Field ) ] = $c;
		}
		return $out;
	}

	/** What a table lacks of a definition: columns and keys, in words. */
	private function missing( string $table, array $def ): array {
		global $wpdb;
		$columns = $this->columns( $table );
		if ( ! $columns ) {
			return array( "{$table} is not there" );
		}
		$keys   = array();
		$unique = array();
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`" ) as $k ) {
			$keys[ strtolower( $k->Key_name ) ][ (int) $k->Seq_in_index ] = strtolower( $k->Column_name );
			$unique[ strtolower( $k->Key_name ) ]                         = 0 === (int) $k->Non_unique;
		}
		$out = array();
		foreach ( array_keys( $def['columns'] ) as $name ) {
			if ( ! isset( $columns[ strtolower( $name ) ] ) ) {
				$out[] = "{$table} has no column {$name}";
			}
		}
		foreach ( $def['keys'] as $key ) {
			$name = strtolower( $key['name'] );
			$want = array_map( function ( $c ) { return strtolower( preg_replace( '/\(.*|(?:ASC|DESC)$/', '', $c ) ); }, $key['columns'] );
			$have = $keys[ $name ] ?? array();
			ksort( $have );
			if ( array_values( $have ) !== $want ) {
				$out[] = "{$table} has key {$key['name']} on (" . implode( ',', $have ) . ') and not on (' . implode( ',', $want ) . ')';
			} elseif ( $unique[ $name ] !== ( 'PRIMARY' === $key['name'] || 0 === strpos( $key['type'], 'UNIQUE' ) ) ) {
				$out[] = "{$table}'s key {$key['name']} is " . ( $unique[ $name ] ? '' : 'not ' ) . 'unique';
			}
		}
		return $out;
	}

	private function assertNone( array $bad, string $why ): void {
		$this->assertEmpty( $bad, $why . "\n  " . implode( "\n  ", $bad ) . "\n" );
	}

	/* ── The requests ───────────────────────────────────────────────────────────────────────────────────────── */

	public function test_every_request_before_the_tests_came_to_its_end(): void {
		foreach ( ZDZ_Test_Site::$steps as $name => $said ) {
			$this->assertTrue( $said['done'], "The request \"{$name}\" stopped early:\n" . $said['said'] );
			$this->assertNotEmpty( $said['log'], "The request \"{$name}\" sent no statement" );
		}
	}

	public function test_no_statement_of_the_installation_failed_or_drew_a_warning(): void {
		foreach ( ZDZ_Test_Site::$steps as $name => $said ) {
			$this->assertNone( ZDZ_DB_Watch::faults( $said['log'] ), "In the request \"{$name}\":" );
		}
	}

	public function test_a_second_page_and_new_files_change_no_table(): void {
		foreach ( array( 'second page', 'new files' ) as $name ) {
			$this->assertNone( ZDZ_DB_Watch::ddl( self::step( $name )['log'] ), "In the request \"{$name}\" tables were made or changed that were right already:" );
		}
	}

	/* ── The tables ─────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_every_table_in_the_code_is_there_whole(): void {
		$given = array();
		foreach ( self::given() as $table => $defs ) {
			foreach ( $defs as $def ) {
				$given[ self::mark( $def ) ][] = $table;
			}
		}
		$bad  = array();
		$here = 0;
		foreach ( ZDZ_Table_Definitions::all( ZDZ_Test_Site::root() ) as $def ) {
			$tables = array_unique( $given[ self::mark( $def ) ] ?? array() );
			if ( ! $tables ) {
				$tables = array( $this->make_by_hand( $def ) );
			}
			foreach ( $tables as $table ) {
				$here++;
				foreach ( $this->missing( $table, $def ) as $m ) {
					$bad[] = "{$def['file']}:{$def['line']} {$m}";
				}
			}
		}
		$this->assertNone( $bad, 'The database does not have what the code defines:' );
		$this->assertGreaterThan( 150, $here );
	}

	/**
	 * A definition no request gave the server (a fallback for a site that lacks a part of Zorderz): make its table under a
	 * name of the test's own, so that the server has read it all the same.
	 */
	private function make_by_hand( array $def ): string {
		global $wpdb;
		$table = self::t( 'zdz_test_definition' );
		$sql   = preg_replace( '/^(CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?)[^\s(`]+/i', '${1}' . $table, $def['sql'] );
		$tail  = strrpos( $sql, ')' );
		$sql   = substr( $sql, 0, $tail + 1 ) . ' ' . $wpdb->get_charset_collate();
		$this->assertStringNotContainsString( '{…}', $sql, "{$def['file']}:{$def['line']}: no request makes this table, and the test cannot make it from the text alone" );
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		$wpdb->query( $sql );
		$this->assertSame( '', $wpdb->last_error, "{$def['file']}:{$def['line']}" );
		return $table;
	}

	public function test_dbdelta_finds_nothing_to_change(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$bad = array();
		foreach ( self::given() as $defs ) {
			foreach ( $defs as $def ) {
				$says = dbDelta( preg_replace( '/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+/i', 'CREATE TABLE ', $def['sql'] ), false );
				foreach ( $says as $one ) {
					$bad[] = $one;
				}
			}
		}
		$this->assertNone( $bad, 'The installers would change these on every update:' );
	}

	public function test_dbdelta_is_never_given_a_guarded_statement(): void {
		$bad = array();
		foreach ( ZDZ_Test_Site::$steps as $said ) {
			foreach ( $said['defined'] as $sql ) {
				if ( preg_match( '/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+(\S+)/i', $sql, $m ) ) {
					$bad[] = $m[1];
				}
			}
		}
		$this->assertNone( array_unique( $bad ), 'dbDelta() takes "IF" for the table\'s name: such a table is made, and never gets a new column.' );
	}

	/* ── What the columns hold ──────────────────────────────────────────────────────────────────────────────── */

	/** The most a column may hold, as a value; null for one the test leaves alone. */
	private static function most( string $type ) {
		if ( preg_match( '/^(?:var)?char\((\d+)\)/i', $type, $m ) ) {
			return str_repeat( "\u{1F4D0}", (int) $m[1] ); // four bytes for each character
		}
		if ( preg_match( '/^(tinytext|text|mediumtext|longtext)/i', $type, $m ) ) {
			return str_repeat( "\u{1F4D0}", array( 'tinytext' => 63, 'text' => 16383, 'mediumtext' => 20000, 'longtext' => 20000 )[ strtolower( $m[1] ) ] );
		}
		if ( preg_match( '/^(tinyint|smallint|mediumint|int|bigint)\b(?:\(\d+\))?( unsigned)?/i', $type, $m ) ) {
			$most = array( 'tinyint' => array( '127', '255' ), 'smallint' => array( '32767', '65535' ), 'mediumint' => array( '8388607', '16777215' ), 'int' => array( '2147483647', '4294967295' ), 'bigint' => array( '9223372036854775807', '9223372036854775807' ) );
			return $most[ strtolower( $m[1] ) ][ empty( $m[2] ) ? 0 : 1 ];
		}
		if ( preg_match( '/^(float|double)/i', $type ) ) {
			return '1234.5';
		}
		if ( preg_match( '/^decimal\((\d+),(\d+)\)/i', $type, $m ) ) {
			$figures = ZDZ_DB_Watch::is_sqlite() ? min( 14, (int) $m[1] ) : (int) $m[1];   // SQLite keeps a number and not its figures, and PHP writes 14 of them
			return str_repeat( '9', $figures - $m[2] ) . ( $m[2] ? '.' . str_repeat( '9', (int) $m[2] ) : '' );
		}
		if ( preg_match( '/^(datetime|timestamp)/i', $type, $m ) ) {
			return 'timestamp' === strtolower( $m[1] ) ? '2037-12-31 23:59:59' : '9999-12-31 23:59:59';
		}
		return array( 'date' => '9999-12-31', 'time' => '23:59:59', 'year' => '2155' )[ strtolower( $type ) ] ?? null;
	}

	/** Every column of every table at once: a row whose every value fills its column, and reads back the same. */
	public function test_every_column_holds_what_its_definition_promises(): void {
		global $wpdb;
		$bad    = array();
		$tables = 0;
		foreach ( array_keys( self::given() ) as $table ) {
			$row = array();
			foreach ( $this->columns( $table ) as $c ) {
				if ( preg_match( '/generated|auto_increment/i', (string) ( $c->Extra ?? '' ) ) ) {
					continue; // a table's own count stays where it is: a server does not take it back with the row
				}
				$row[ $c->Field ] = self::most( $c->Type );
				if ( null === $row[ $c->Field ] ) {
					$bad[] = "{$table}.{$c->Field}: this test does not know the type {$c->Type}";
				}
			}
			$names = '`' . implode( '`,`', array_keys( $row ) ) . '`';
			$sql   = "INSERT INTO `{$table}` ({$names}) VALUES (" . implode( ',', array_fill( 0, count( $row ), '%s' ) ) . ')';
			$wpdb->query( 'START TRANSACTION' );
			if ( $wpdb->get_var( "SELECT 1 FROM `{$table}` LIMIT 1" ) ) {
				$wpdb->query( "DELETE FROM `{$table}`" );
			}
			if ( 1 !== $wpdb->query( $wpdb->prepare( $sql, array_values( $row ) ) ) ) {
				$bad[] = "{$table} refused the row: " . substr( wp_strip_all_tags( $wpdb->last_error ), 0, 300 );
			} else {
				$tables++;
				$back = $wpdb->get_row( "SELECT {$names} FROM `{$table}`", ARRAY_A );
				foreach ( $row as $name => $value ) {
					if ( (string) $value !== (string) ( $back[ $name ] ?? '' ) ) {
						$bad[] = "{$table}.{$name}: " . strlen( (string) $value ) . ' bytes went in and ' . strlen( (string) ( $back[ $name ] ?? '' ) ) . ' came back: ' . substr( (string) ( $back[ $name ] ?? 'NULL' ), 0, 40 );
					}
				}
			}
			$wpdb->query( 'ROLLBACK' );
		}
		$this->assertNone( $bad, 'Columns that do not hold what they promise:' );
		$this->assertGreaterThan( 150, $tables );
	}

	/** A site that updates: a column for money that was too narrow for a large sum keeps its highest number in its place. */
	public function test_an_update_widens_the_columns_for_money_and_keeps_what_is_in_them(): void {
		global $wpdb;
		$e = ZEST_DB::estimates_table();
		$i = $wpdb->prefix . 'zest_invoices';
		foreach ( array( $e => 'MODIFY COLUMN tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0', $i => 'MODIFY COLUMN total_amount DECIMAL(14,2) NOT NULL DEFAULT 0' ) as $t => $how ) {
			$wpdb->query( "ALTER TABLE {$t} {$how}" );
		}
		$wpdb->query( "ALTER TABLE {$e} DROP COLUMN had_prices" );
		$wpdb->insert( $e, array( 'customer_name' => 'Casey Example', 'tax_amount' => '45.19', 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'terms' => '' ) );
		$id  = (int) $wpdb->insert_id;
		$was = get_option( 'zest_db_version' );
		update_option( 'zest_db_version', '1.34.1' );
		ZEST_DB::maybe_upgrade();
		$type = static function ( string $table, string $name ) use ( $wpdb ): string { return strtolower( str_replace( ' ', '', (string) $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $name ), ARRAY_A )['Type'] ) ); };
		$this->assertSame( array( $was, 'decimal(15,2)', 'decimal(15,2)' ), array( get_option( 'zest_db_version' ), $type( $e, 'tax_amount' ), $type( $i, 'total_amount' ) ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT tax_amount, had_prices FROM {$e} WHERE id = %d", $id ), ARRAY_A );
		$this->assertSame( array( 45.19, 0 ), array( (float) $row['tax_amount'], (int) $row['had_prices'] ) );
		$wpdb->update( $e, array( 'tax_amount' => 180500000001.25 ), array( 'id' => $id ) );
		$this->assertSame( 180500000001.25, (float) $wpdb->get_var( $wpdb->prepare( "SELECT tax_amount FROM {$e} WHERE id = %d", $id ) ) );
		$wpdb->delete( $e, array( 'id' => $id ) );
	}

	public static function tear_down_after_class() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'zdz_test_definition`' );
		parent::tear_down_after_class();
	}

	/** The names by which the site knows its own tables and background work from another plugin's (table-collation.php). */
	public function test_every_name_of_ours_is_known_as_ours(): void {
		global $wpdb;
		$names = array_map( static function ( $t ) use ( $wpdb ) { return substr( $t, strlen( $wpdb->prefix ) ); }, $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'z' ) . '%' ) ) );
		$this->assertGreaterThan( 150, count( $names ) );
		foreach ( _get_cron_array() as $hooks ) {
			$names = array_merge( $names, array_filter( array_keys( (array) $hooks ), static function ( $h ) { return 'z' === $h[0]; } ) );
		}
		$this->assertSame( array(), array_values( preg_grep( '/^' . ZDZ_OWN_NAMES . '/', array_unique( $names ), PREG_GREP_INVERT ) ) );
		foreach ( array( 'zbs_contacts', 'zoho_sync', 'zapier_push', 'zotpress_cache', 'zeta' ) as $other ) {
			$this->assertDoesNotMatchRegularExpression( '/^' . ZDZ_OWN_NAMES . '/', $other );
		}
	}
}
