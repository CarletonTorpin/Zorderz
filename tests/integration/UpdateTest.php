<?php
/**
 * An older site updated in place: its files are replaced, the next page brings its tables up to date, and nothing in
 * them is lost. The older site is made from that version's own statements (support/old-site.php, fixtures/<version>); the
 * update itself ran before the tests, request by request (support/site.php).
 *
 * @package Zorderz\Tests
 */

final class UpdateTest extends ZDZ_Database_Case {

	/** Each version there is a fixture for, with its site's table prefix. */
	public function versions(): array {
		$out = array();
		foreach ( ZDZ_Old_Site::versions() as $v ) {
			$out[ $v ] = array( $v );
		}
		return $out;
	}

	private function assertNone( array $bad, string $why ): void {
		$this->assertEmpty( $bad, $why . "\n  " . implode( "\n  ", $bad ) . "\n" );
	}

	/** Columns an update fills or sets on purpose: table => columns (StatementsExactIdsTest looks at them). */
	const SET_BY_THE_UPDATE = array( 'zib_messages' => array( 'ms_message_hash' ), 'zib_seen' => array( 'ms_message_hash' ), 'zib_accounts' => array( 'backfill_status', 'backfill_cursor', 'delta_inbox_cursor', 'delta_sent_cursor' ) );

	/** A table's columns and keys as the server shows them (an integer's display width says nothing about it: left out). */
	private function shape( string $table ): array {
		global $wpdb;
		$out = array( 'columns' => array(), 'keys' => array() );
		foreach ( (array) $wpdb->get_results( "DESCRIBE `{$table}`" ) as $c ) {
			$out['columns'][ strtolower( $c->Field ) ] = preg_replace( '/int\(\d+\)/', 'int', strtolower( $c->Type ) ) . ( 'NO' === $c->Null ? ' not null' : '' ) . ( null === $c->Default ? '' : ' default ' . strtolower( (string) $c->Default ) );
		}
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`" ) as $k ) {
			$out['keys'][ strtolower( $k->Key_name ) ][ (int) $k->Seq_in_index ] = strtolower( $k->Column_name ) . ( $k->Non_unique ? '' : ' (unique)' );
		}
		return $out;
	}

	/** @dataProvider versions */
	public function test_the_update_runs_without_a_fault( string $version ): void {
		foreach ( array( 'fixture', 'first page', 'first use', 'second page' ) as $name ) {
			$said = ZDZ_Test_Site::$steps[ "{$version}: {$name}" ];
			$this->assertTrue( $said['done'], "The request \"{$name}\" stopped early:\n" . $said['said'] );
			$this->assertNone( ZDZ_DB_Watch::faults( $said['log'] ), "In the request \"{$name}\":" );
		}
		$this->assertNone( ZDZ_DB_Watch::ddl( ZDZ_Test_Site::$steps[ "{$version}: second page" ]['log'] ), 'The page after the update still changes tables:' );
	}

	/** The Schedule's tables are brought up to date under a named lock: on SQLite nobody ever got one, and nothing was done. */
	public function test_a_page_alone_brings_the_schedule_up_to_date(): void {
		update_option( 'zsch_db_version', '1.12.0' );
		zsch_maybe_upgrade();
		$this->assertSame( ZSCH_VERSION, get_option( 'zsch_db_version' ) );
	}

	/** @dataProvider versions */
	public function test_an_updated_site_has_every_table_column_and_key_of_a_new_one( string $version ): void {
		global $wpdb;
		$old = ZDZ_Test_Site::$old[ $version ];
		$bad = array();
		$n   = 0;
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) {
			$name = substr( $table, strlen( $wpdb->prefix ) );
			$new  = $this->shape( $table );
			$its  = $this->shape( $old . $name );
			$n++;
			if ( ! $its['columns'] ) {
				$bad[] = "{$name} is not there";
				continue;
			}
			foreach ( $new['columns'] as $column => $is ) {
				if ( ( $its['columns'][ $column ] ?? null ) !== $is ) {
					$bad[] = "{$name}.{$column} is " . ( $its['columns'][ $column ] ?? 'not there' ) . ", on a new site {$is}";
				}
			}
			foreach ( $new['keys'] as $key => $on ) {
				if ( ( $its['keys'][ $key ] ?? null ) !== $on ) {
					$bad[] = "{$name}'s key {$key} is on (" . implode( ', ', $its['keys'][ $key ] ?? array() ) . '), on a new site on (' . implode( ', ', $on ) . ')';
				}
			}
		}
		$this->assertNone( $bad, "A site updated from {$version} differs from a new one:" );
		$this->assertGreaterThan( 150, $n );
	}

	/** @dataProvider versions */
	public function test_new_tables_can_be_compared_with_the_old_ones( string $version ): void {
		$this->needs_server( 'collations' );
		global $wpdb;
		$old = ZDZ_Test_Site::$old[ $version ];
		$bad = $wpdb->get_col( $wpdb->prepare( 'SELECT CONCAT( TABLE_NAME, " ", TABLE_COLLATION ) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s AND TABLE_COLLATION <> %s', DB_NAME, $wpdb->esc_like( $old . 'z' ) . '%', ZDZ_Old_Site::CAME_WITH ) );
		$this->assertNone( $bad, 'Tables with another collation than the ones that were there:' );
		$new = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s', DB_NAME, $wpdb->esc_like( $wpdb->prefix . 'z' ) . '%' ) );
		$this->assertCount( 1, $new, 'a new site has one collation' );
		$this->assertNotSame( ZDZ_Old_Site::CAME_WITH, $new[0], 'the two sites are different here, or this test says nothing' );
	}

	/** A number is the same number with and without places behind it: a whole count that became one with cents ("3", "3.00"). */
	private static function numbers( array $row ): array {
		return array_map( static function ( $v ) { return is_string( $v ) && preg_match( '/^-?\d+\.\d*0+$|^-?\d+\.0*$/', $v ) ? rtrim( rtrim( $v, '0' ), '.' ) : $v; }, $row );
	}

	/** @dataProvider versions */
	public function test_the_old_rows_read_the_same( string $version ): void {
		global $wpdb;
		$old   = ZDZ_Test_Site::$old[ $version ];
		$bad   = array();
		$count = 0;
		foreach ( ZDZ_Test_Site::$steps[ "{$version}: fixture" ]['rows'] as $table => $rows ) {
			$this->assertNotEmpty( $rows, "the fixture put nothing in {$table}" );
			$columns = array_diff( array_keys( $rows[0] ), self::SET_BY_THE_UPDATE[ $table ] ?? array() );
			$now     = array();
			foreach ( $wpdb->get_results( 'SELECT `' . implode( '`,`', $columns ) . "` FROM `{$old}{$table}`", ARRAY_A ) as $row ) {
				$now[ wp_json_encode( self::numbers( $row ) ) ] = true;
			}
			foreach ( $rows as $row ) {
				$row = self::numbers( array_intersect_key( $row, array_flip( $columns ) ) );
				$count++;
				if ( ! isset( $now[ wp_json_encode( $row ) ] ) ) {
					$bad[] = "{$table}: " . substr( wp_json_encode( $row ), 0, 300 ) . "\n      now: " . substr( implode( "\n           ", array_keys( $now ) ), 0, 600 );
				}
			}
		}
		$this->assertNone( $bad, "Rows of {$version} that the update changed or lost:" );
		$this->assertGreaterThan( 250, $count );
	}

	/** @dataProvider versions */
	public function test_a_house_keeps_its_parcel_number_under_the_columns_new_name( string $version ): void {
		global $wpdb;
		$old = ZDZ_Test_Site::$old[ $version ];
		foreach ( array( 'zdh_addresses', 'zdh_nosolicit' ) as $table ) {
			$was = array_values( array_filter( array_column( ZDZ_Test_Site::$steps[ "{$version}: fixture" ]['rows'][ $table ] ?? array(), ZDH_DB::PARCEL_BEFORE ), 'strlen' ) );
			$now = $wpdb->get_col( "SELECT parcel FROM `{$old}{$table}`" );
			$this->assertNotEmpty( $was, "the fixture has no parcel number in {$table}" );
			$this->assertSame( array(), array_values( array_diff( $was, $now ) ), $table );
		}
	}

	/** @dataProvider versions */
	public function test_an_updated_sites_papers_go_on_as_they_were_and_a_new_site_starts_plain( string $version ): void {
		global $wpdb;
		$kept = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM `' . ZDZ_Test_Site::$old[ $version ] . 'options` WHERE option_name = %s', ZDZ_Doc_Conventions::KEPT ) );
		$this->assertSame( ZDZ_Doc_Conventions::PATTERNS_BEFORE, maybe_unserialize( $kept ) );
		$this->assertSame( array(), get_option( ZDZ_Doc_Conventions::KEPT ) );
	}

	/**
	 * Each installer stamps its version only when its tables are right; an unstamped one runs again on every page.
	 *
	 * @dataProvider versions
	 */
	public function test_every_installer_left_the_version_it_leaves_on_a_new_site( string $version ): void {
		global $wpdb;
		$old = ZDZ_Test_Site::$old[ $version ];
		$bad = array();
		foreach ( array_keys( json_decode( (string) file_get_contents( __DIR__ . "/fixtures/{$version}/options.json" ), true ) ) as $name ) {
			if ( ! preg_match( '/_(db|version|ver|schema|ready)$|_db_|_schema_/', $name ) ) {
				continue;
			}
			$here  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			$there = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$old}options` WHERE option_name = %s", $name ) );
			if ( null !== $here && $here !== $there ) {
				$bad[] = "{$name} is {$there}, on a new site {$here}";
			}
		}
		$this->assertNone( $bad, "Installers that did not finish on a site updated from {$version}:" );
	}
}
