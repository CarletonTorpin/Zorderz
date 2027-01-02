<?php
/**
 * A test that talks to the database. It fails when any statement in it fails or draws a warning, also one whose caller
 * looks away: on MySQL and MariaDB the connection is in strict mode (ZDZ_Test_Site::strict()).
 *
 * Each test runs in a transaction that is taken back at its end (WordPress's own test case does that), so it finds the
 * tables as the installation left them. A test that makes or changes tables sets $in_transaction to false: a server
 * ends a transaction there by itself.
 *
 * @package Zorderz\Tests
 */

abstract class ZDZ_Database_Case extends WP_UnitTestCase {

	protected $in_transaction = true;

	/** Patterns of faults a test means to cause. */
	private $meant = array();

	/** Where PHP's log went before the test. */
	private $log = '';

	public function set_up() {
		parent::set_up();
		$this->meant = array();
		$this->log   = (string) ini_get( 'error_log' );
		ini_set( 'error_log', sys_get_temp_dir() . '/zdz-integration.log' ); // what the apps say while they work, not among the results
		if ( class_exists( 'ZDZ_Data_Permissions' ) ) {
			ZDZ_Data_Permissions::flush_cache(); // its answers last a request, and each test is one
		}
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			ZDZ_Business_Profile::flush(); // so do these: a time zone one test set is not the next one's
		}
		ZDZ_Test_Site::strict();
		$GLOBALS['wpdb']->suppress_errors( true ); // said at the end of the test, once and in one line
		ZDZ_DB_Watch::start();
	}

	public function start_transaction() {
		if ( $this->in_transaction ) {
			parent::start_transaction();
			add_filter( 'query', array( $this, 'inside_the_tests_own' ), 0 );
		}
	}

	/**
	 * The `query` filter: a transaction of the app's own, inside the test's. A server knows no transaction in a transaction
	 * (it would end the test's where the app's begins), so the app's is a save point: what it takes back is taken back.
	 */
	public function inside_the_tests_own( $sql ) {
		$as = array( 'START TRANSACTION' => 'SAVEPOINT zdz_app', 'BEGIN' => 'SAVEPOINT zdz_app', 'COMMIT' => 'RELEASE SAVEPOINT zdz_app', 'ROLLBACK' => 'ROLLBACK TO SAVEPOINT zdz_app' );
		return $as[ strtoupper( trim( (string) $sql, " ;\n\t" ) ) ] ?? $sql;
	}

	public function tear_down() {
		remove_filter( 'query', array( $this, 'inside_the_tests_own' ), 0 );
		ZDZ_DB_Watch::stop();
		ini_set( 'error_log', $this->log );
		parent::tear_down();
	}

	protected function assert_post_conditions() {
		parent::assert_post_conditions();
		$faults = array_filter(
			ZDZ_DB_Watch::faults( ZDZ_DB_Watch::log() ),
			function ( $fault ) {
				foreach ( $this->meant as $pattern ) {
					if ( preg_match( $pattern, $fault ) ) {
						return false;
					}
				}
				return true;
			}
		);
		$this->assertEmpty( $faults, "The database complained during this test:\n" . implode( "\n", $faults ) );
		if ( $this->in_transaction ) {
			$this->assertSame( array(), ZDZ_DB_Watch::ddl( ZDZ_DB_Watch::log() ), 'A table was made or changed in this test: a server ends the test\'s transaction there, and its rows stay behind. Set $in_transaction to false and clear up.' );
		}
	}

	/** This test causes a fault on purpose; the pattern is matched against the fault's words and its statement. */
	protected function means_fault( string $pattern ): void {
		$this->meant[] = $pattern;
	}

	/** Skips the test on SQLite, saying what it cannot do. On MySQL and MariaDB nothing is skipped. */
	protected function needs_server( string $what ): void {
		if ( ZDZ_DB_Watch::is_sqlite() ) {
			$this->markTestSkipped( 'SQLite has no ' . $what . '; this runs on MySQL and MariaDB.' );
		}
	}

	/** A table's full name. */
	protected static function t( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/** Put a row in a table; its id (0 for a table that has none). Fails when the row is refused. */
	protected function put( string $table, array $row ): int {
		global $wpdb;
		$this->assertSame( 1, $wpdb->insert( self::t( $table ), $row ), "a row for {$table}: " . ZDZ_DB_Watch::plain( $wpdb->last_error ) );
		return (int) $wpdb->insert_id;
	}

	/** One value. */
	protected function value( string $sql, ...$args ) {
		global $wpdb;
		return $wpdb->get_var( $args ? $wpdb->prepare( $sql, ...$args ) : $sql );
	}

	/** Somebody of the team, with the code they sign with when they have one. */
	protected function person( string $name, string $role = 'zdz_sales', string $code = '' ): int {
		list( $first, $last ) = explode( ' ', $name . ' ' );
		$uid                  = self::factory()->user->create( array( 'display_name' => $name, 'first_name' => $first, 'last_name' => $last, 'user_email' => strtolower( "{$first}.{$last}@example.com" ), 'role' => $role ) );
		if ( '' !== $code ) {
			update_user_meta( $uid, ZEST_Salesperson::META, $code );
		}
		return $uid;
	}

	/** A request of an app's own page (admin-ajax.php), asked as this person: [ success, data ]. */
	protected function page_asks( int $uid, string $action, string $nonce, array $post ): array {
		wp_set_current_user( $uid );
		$_POST    = wp_slash( array_map( 'strval', $post ) ) + array( 'nonce' => wp_create_nonce( $nonce ) );
		$_REQUEST = $_POST;
		$end      = static function () { return static function () { throw new WPDieException( 'sent' ); }; };
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $end, 99 );
		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
			$this->fail( "$action did not answer" );
		} catch ( WPDieException $e ) {
			$said = json_decode( (string) ob_get_clean(), true );
		} finally {
			remove_filter( 'wp_die_ajax_handler', $end, 99 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$_POST    = array();
			$_REQUEST = array();
		}
		return array( (bool) ( $said['success'] ?? false ), $said['data'] ?? null );
	}

	/** Call a method of a class, also one it keeps to itself: a statement is run by the class that owns it, as the app does. */
	protected static function call( string $class, string $method, ...$args ) {
		$m = new ReflectionMethod( $class, $method );
		$m->setAccessible( true );
		return $m->invoke( null, ...$args );
	}

	/**
	 * Another request's connection to the same database, for what two requests may not both have (a named lock). It does
	 * not see this test's rows: they are in a transaction that is taken back. Only on a server.
	 */
	protected function another_request(): wpdb {
		global $wpdb;
		$this->needs_server( 'named locks' );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->set_prefix( $wpdb->prefix );
		return $other;
	}
}
