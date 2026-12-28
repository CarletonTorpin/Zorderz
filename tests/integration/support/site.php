<?php
/**
 * The site the integration suite runs on: Zorderz installed and loaded the way WordPress does it, with nothing leaving
 * the machine. The test library has just made an empty WordPress; each step after that is a request of its own
 * (request.php), so what one leaves behind is all the next one has.
 *
 * @package Zorderz\Tests
 */

require_once dirname( __DIR__, 2 ) . '/unit/support/table-definitions.php';
require_once __DIR__ . '/rows-changed.php';

final class ZDZ_Test_Site {

	/** What each request before the tests said: name => { done, log, defined, said } (see request.php). */
	public static $steps = array();

	/** The older sites that were updated: version => table prefix. */
	public static $old = array();

	/** The repository's root: it is a themes folder too (the theme is the folder zorderz/ in it). */
	public static function root(): string {
		return dirname( __DIR__, 3 );
	}

	/** The apps' entry file: the plugin a site activates. */
	public static function apps_file(): string {
		return self::root() . '/zorderz-apps/zorderz-apps.php';
	}

	/* ── In the bootstrap: the requests before the tests ────────────────────────────────────────────────────── */

	/**
	 * An empty WordPress, Zorderz installed on it, its first page, the tables that wait for their first use, one more page,
	 * and a page after the files of the theme and the apps were replaced.
	 */
	public static function make( string $tests_dir, string $config ): void {
		self::make_wordpress( $tests_dir, $config );
		foreach ( array( 'install' => 'install', 'first page' => 'page', 'first use' => 'first-use', 'second page' => 'page', 'new files' => 'new-files' ) as $name => $step ) {
			self::request( $tests_dir, $config, $step, $name );
		}
	}

	/**
	 * A site of an older version beside the first one (its tables have a prefix of their own), and then Zorderz' files put
	 * over it: the first page after that brings its tables up to date.
	 *
	 * @return string The site's table prefix.
	 */
	public static function make_old( string $tests_dir, string $config, string $version ): string {
		$prefix = 'zdzold' . preg_replace( '/\D/', '', $version ) . '_';
		$own    = tempnam( sys_get_temp_dir(), 'zdz-cfg-' );
		file_put_contents( $own, '<?php require ' . var_export( $config, true ) . '; $table_prefix = ' . var_export( $prefix, true ) . ';' );
		self::make_wordpress( $tests_dir, $own );
		putenv( 'ZDZ_TEST_OLD_VERSION=' . $version );
		foreach ( array( 'fixture' => 'fixture', 'first page' => 'new-files', 'first use' => 'first-use', 'second page' => 'page' ) as $name => $step ) {
			self::request( $tests_dir, $own, $step, "{$version}: {$name}" );
		}
		putenv( 'ZDZ_TEST_OLD_VERSION' );
		unlink( $own );
		self::$old[ $version ] = $prefix;
		return $prefix;
	}

	/** An empty WordPress on the database the config file names. */
	public static function make_wordpress( string $tests_dir, string $config ): void {
		$rc = 1;
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $tests_dir . '/includes/install.php' ) . ' ' . escapeshellarg( $config ) . ' no_ms_tests no_core_tests', $rc ); // sentinel:allow every argument is escapeshellarg()'d; runs WordPress's own test installer
		if ( 0 !== $rc ) {
			exit( $rc );
		}
	}

	/** One request in a process of its own. Its answer is kept under $name, with the last lines it printed. */
	public static function request( string $tests_dir, string $config, string $step, string $name ): void {
		$file = tempnam( sys_get_temp_dir(), 'zdz-req-' );
		$rc   = 1;
		$out  = array();
		exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=1G ' . escapeshellarg( __DIR__ . '/request.php' ) . ' ' . escapeshellarg( $tests_dir ) . ' ' . escapeshellarg( $config ) . ' ' . escapeshellarg( $step ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $out, $rc ); // sentinel:allow every argument is escapeshellarg()'d; runs this suite's own script
		$said = json_decode( (string) file_get_contents( $file ), true );
		unlink( $file );
		$said                 = ( is_array( $said ) ? $said : array() ) + array( 'done' => false, 'log' => array(), 'defined' => array() );
		$said['said']         = implode( "\n", array_slice( $out, -40 ) );
		self::$steps[ $name ] = $said;
	}

	/* ── In a request ───────────────────────────────────────────────────────────────────────────────────────── */

	/** On muplugins_loaded, before WordPress loads its plugins and its theme: the theme was just made the active one. */
	public static function load_new_theme(): void {
		self::quiet();
		self::drop_leftovers();
		self::name_the_theme();
		update_option( 'theme_switched', 'default' ); // what switch_theme() leaves: WordPress runs after_switch_theme on init
		self::watch();
	}

	/**
	 * A first install starts with WordPress's own tables and no others. The test library makes those anew and leaves the
	 * rest, so an earlier run's tables would still be there. (The library's config file says it: every table with the
	 * test prefix is dropped.)
	 */
	private static function drop_leftovers(): void {
		global $wpdb;
		$own = array_map( 'strtolower', array_values( $wpdb->tables( 'all' ) ) );
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) {
			if ( ! in_array( strtolower( $table ), $own, true ) ) {
				$wpdb->query( "DROP TABLE `{$table}`" );
			}
		}
	}

	/** On muplugins_loaded: both are active. */
	public static function load(): void {
		self::quiet();
		self::name_the_theme();
		self::watch();
		require_once self::apps_file();
	}

	/** On muplugins_loaded: plain WordPress. */
	public static function load_nothing(): void {
		self::quiet();
		self::drop_leftovers();
		self::watch();
	}

	/** On muplugins_loaded, first: the site last ran another version's files. */
	public static function forget_the_apps_version(): void {
		update_option( 'zdz_apps_version', '0.0.0', false );
	}

	/** The apps are activated: WordPress loads the plugin's file and calls its activation hook, in one request. */
	public static function activate_apps(): void {
		$file = self::apps_file();
		require_once $file;
		do_action( 'activate_' . plugin_basename( $file ), false );
	}

	/** The rest of a wp-admin page an administrator opens. (WordPress's own update checks are left out: no network.) */
	public static function admin_page(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		wp_set_current_user( 1 );
		foreach ( array( '_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes' ) as $fn ) {
			remove_action( 'admin_init', $fn );
		}
		do_action( 'admin_init' );
	}

	/**
	 * Some tables are only made when something first needs them. Each has an installer that can be called with nothing:
	 * the function its definition stands in, or the one of its class that makes tables.
	 */
	public static function use_everything_once(): void {
		foreach ( ZDZ_Table_Definitions::all( self::root() ) as $def ) {
			$installer = self::installer( $def );
			if ( null !== $installer ) {
				$installer->setAccessible( true );
				$installer->invoke( null );
			}
		}
	}

	/** The installer of a definition that stands in a class; null when nothing there can be called with no arguments. */
	private static function installer( array $def ): ?ReflectionMethod {
		if ( '' === $def['class'] || ! class_exists( $def['class'] ) ) {
			return null;
		}
		foreach ( array( $def['function'], 'maybe_install', 'install', 'ensure_table', 'ensure_tables', 'ensure_schema', 'create_tables', 'migrate' ) as $name ) {
			if ( '' === $name || ! method_exists( $def['class'], $name ) ) {
				continue;
			}
			$m = new ReflectionMethod( $def['class'], $name );
			if ( $m->isStatic() && 0 === $m->getNumberOfRequiredParameters() && ! in_array( (string) $m->getReturnType(), array( 'string', 'array' ), true ) ) {
				return $m;
			}
		}
		return null;
	}

	private static function name_the_theme(): void {
		$root = self::root();
		register_theme_directory( $root );
		foreach ( array( 'template' => 'zorderz', 'stylesheet' => 'zorderz', 'template_root' => $root, 'stylesheet_root' => $root ) as $option => $value ) {
			update_option( $option, $value );
		}
	}

	private static function watch(): void {
		self::strict();
		ZDZ_DB_Watch::start();
	}

	/**
	 * Strict mode for this connection, as a MySQL or MariaDB server has it by itself. WordPress switches it off, and a
	 * value that does not fit its column is then cut without a word; here it is an error. (Zero dates stay allowed:
	 * WordPress's own tables have them.) SQLite's layer knows some of its rules, and is given one more.
	 */
	public static function strict(): void {
		global $wpdb;
		$wpdb->query( "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'" );
		ZDZ_Rows_Changed::start();
	}

	/** Nothing leaves the machine: a request no test has answered fails, as with no connection. */
	private static function quiet(): void {
		add_filter( 'pre_http_request', array( __CLASS__, 'no_network' ), PHP_INT_MAX - 1, 3 );
	}

	public static function no_network( $answer, $args = array(), $url = '' ) {
		return false === $answer ? new WP_Error( 'http_request_failed', 'The integration suite has no network.' ) : $answer;
	}
}
