<?php
/**
 * The named locks of a site on SQLite (named-locks.php): one request has a lock, another waits as long as it said and is told no,
 * and a request that dies leaves nothing locked. Two real processes, since a lock inside one of them proves nothing.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class NamedLocksTest extends TestCase {

	/** Another process with the same file; it does what it is told, line by line. */
	private static function other( string $code ): array {
		$run = 'define( "ABSPATH", "/a-made-up-site/" ); class WP_SQLite_DB {} $wpdb = new WP_SQLite_DB(); $file = ' . var_export( dirname( __DIR__, 2 ) . '/zorderz-apps/named-locks.php', true ) . ';
			function get_temp_dir() { return ' . var_export( self::$dir, true ) . '; } function add_filter() {} require $file;
			function say( $x ) { echo json_encode( $x ), "\n"; } ' . $code;
		$p = proc_open( array( PHP_BINARY, '-r', $run ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $io ); // sentinel:allow a test: this PHP itself, as an array, so no shell reads it
		return array( $p, $io );
	}

	private static $dir = '';

	protected function setUp(): void {
		self::$dir = sys_get_temp_dir() . '/zdz-locks-' . getmypid() . '/';
		mkdir( self::$dir );
	}

	protected function tearDown(): void {
		array_map( 'unlink', (array) glob( self::$dir . '*' ) );
		rmdir( self::$dir );
	}

	private static function line( array $of ): string {
		return trim( (string) fgets( $of[1][1] ) );
	}

	private static function end( array $of ): void {
		fclose( $of[1][0] );
		$left = stream_get_contents( $of[1][1] ) . stream_get_contents( $of[1][2] );
		proc_close( $of[0] );
		self::assertSame( '', $left );
	}

	public function test_the_theme_and_the_apps_hold_the_same_file(): void {
		$root = dirname( __DIR__, 2 );
		$this->assertFileEquals( $root . '/zorderz-apps/named-locks.php', $root . '/zorderz/inc/named-locks.php' );
	}

	public function test_one_has_it_and_the_other_is_told_no(): void {
		$a = self::other( 'say( zdz_named_lock( "SELECT GET_LOCK(\'one\', 5)" ) ); fgets( STDIN ); say( zdz_named_lock( "SELECT RELEASE_LOCK(\'one\')" ) ); fgets( STDIN );' );
		$this->assertSame( '"SELECT 1"', self::line( $a ) );
		$b = self::other( 'say( zdz_named_lock( "SELECT GET_LOCK( \'one\', 0 )" ) ); say( zdz_named_lock( "SELECT GET_LOCK(\'two\', 0)" ) ); fgets( STDIN ); say( zdz_named_lock( "SELECT GET_LOCK(\'one\', 5)" ) );' );
		$this->assertSame( '"SELECT 0"', self::line( $b ) );
		$this->assertSame( '"SELECT 1"', self::line( $b ), 'another name is another lock' );
		fwrite( $b[1][0], "\n" );   // it waits now
		usleep( 200000 );
		fwrite( $a[1][0], "\n" );
		$this->assertSame( '"SELECT 1"', self::line( $a ) );
		$this->assertSame( '"SELECT 1"', self::line( $b ), 'and has it as soon as it is given back' );
		fwrite( $a[1][0], "\n" );
		self::end( $a );
		self::end( $b );
	}

	public function test_a_request_that_dies_leaves_nothing_locked(): void {
		$a = self::other( 'say( zdz_named_lock( "SELECT GET_LOCK(\'one\', 0)" ) );' );
		$this->assertSame( '"SELECT 1"', self::line( $a ) );
		self::end( $a );
		$b = self::other( 'say( zdz_named_lock( "SELECT GET_LOCK(\'one\', 0)" ) );' );
		$this->assertSame( '"SELECT 1"', self::line( $b ) );
		self::end( $b );
	}

	/** WP-CLI as another user left it: it can be read and not written, and still nobody has it. */
	public function test_a_file_left_by_another_user_does_not_block(): void {
		$path = self::$dir . 'zdz-lock-' . md5( '/a-made-up-site/|one' );
		touch( $path );
		$b = self::other( 'say( zdz_named_lock( "SELECT GET_LOCK(\'one\', 0)" ) );' );
		$this->assertSame( '"SELECT 1"', self::line( $b ) );
		self::end( $b );
		$this->assertStringContainsString( "@fopen( \$path, 'c' ) ?: @fopen( \$path, 'r' )", (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/named-locks.php' ), 'the tests run as a user whom no file refuses' );
	}

	/** A web server and a cron job can have a temporary folder each: the folder of the database is one and the same. */
	public function test_the_lock_stands_beside_the_database(): void {
		$at = self::$dir;
		$a  = self::other( 'define( "FQDBDIR", ' . var_export( $at, true ) . ' ); say( zdz_named_lock( "SELECT GET_LOCK(\'one\', 0)" ) ); fgets( STDIN );' );
		$this->assertSame( '"SELECT 1"', self::line( $a ) );
		$this->assertCount( 1, (array) glob( $at . 'zdz-lock-*' ) );
		fwrite( $a[1][0], "\n" );
		self::end( $a );
	}

	public function test_taken_twice_it_is_given_back_twice(): void {
		$b = self::other( '$q = static function ( $s ) { return zdz_named_lock( $s ); };
			say( array( $q( "SELECT GET_LOCK(\'one\', 0)" ), $q( "SELECT GET_LOCK(\'one\', 0)" ), $q( "SELECT RELEASE_LOCK(\'one\')" ), count( glob( get_temp_dir() . "*" ) ), $q( "SELECT RELEASE_LOCK(\'one\')" ), count( glob( get_temp_dir() . "*" ) ), $q( "SELECT RELEASE_LOCK(\'one\')" ) ) );
			$is = "SELECT IS_USED_LOCK(\'one\') = CONNECTION_ID()"; $a = $q( $is ); $q( "SELECT GET_LOCK(\'one\', 0)" ); $b = $q( $is ); $q( "SELECT RELEASE_LOCK(\'one\')" ); say( array( $a, $b, $q( $is ) ) );
			say( array( $q( "SELECT 1" ), $q( "SELECT GET_LOCK(\'a\', 1), 5" ), $q( null ) ) ); $wpdb = new stdClass(); say( $q( "SELECT GET_LOCK(\'one\', 0)" ) );' );
		$this->assertSame( '["SELECT 1","SELECT 1","SELECT 1",1,"SELECT 1",0,"SELECT 0"]', self::line( $b ) );
		$this->assertSame( '["SELECT 0","SELECT 1","SELECT 0"]', self::line( $b ), 'and says whose it is' );
		$this->assertSame( '["SELECT 1","SELECT GET_LOCK(\'a\', 1), 5",null]', self::line( $b ), 'any other question is left alone' );
		$this->assertSame( '"SELECT GET_LOCK(\'one\', 0)"', self::line( $b ), 'and so is every question on MySQL' );
		self::end( $b );
	}
}
