<?php
/**
 * What is asked of each person, photo, or file of a list is read together: the answers are the same, the statements do not
 * grow with the list. On a small SQLite database, in a PHP of its own.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class ReadTogetherTest extends TestCase {

	private function run_php( string $code ): array {
		$apps = var_export( dirname( __DIR__, 2 ) . '/zorderz-apps/', true );
		$head = 'define( "ABSPATH", "/" ); define( "ARRAY_A", "ARRAY_A" ); date_default_timezone_set( "UTC" ); $apps = ' . $apps . '; $theme = dirname( $apps ) . "/zorderz/inc/";
			function add_action() {} function add_filter() {} function apply_filters( $h, $v ) { return $v; } function do_action() {} function get_option( $k, $d = false ) { return $d; }
			function get_current_user_id() { return 1; } function current_time( $f ) { return "2026-06-01 12:00:00"; }
			$wpdb = new class() { public $prefix = "wp_"; public $p; public $said = array(); public $last_error = "";
				public function __construct() { $this->p = new PDO( "sqlite::memory:" ); $this->p->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION ); }
				public function prepare( $q, ...$a ) { foreach ( is_array( $a[0] ?? null ) ? $a[0] : $a as $x ) { $q = preg_replace( "/%[sd]/", is_int( $x ) ? (string) $x : $this->p->quote( $x ), $q, 1 ); } return $q; }
				public function get_results( $q ) { $this->said[] = $q; return $this->p->query( $q )->fetchAll( PDO::FETCH_ASSOC ); }
				public function get_col( $q ) { $this->said[] = $q; return $this->p->query( $q )->fetchAll( PDO::FETCH_COLUMN ); }
				public function get_var( $q ) { $this->said[] = $q; $r = $this->p->query( $q )->fetchColumn(); return false === $r ? null : $r; } };
			function said() { global $wpdb; $n = count( $wpdb->said ); $wpdb->said = array(); return $n; }
			';
		$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -r ' . escapeshellarg( $head . $code ) );
		$this->assertIsArray( json_decode( $out, true ), $out );
		return json_decode( $out, true );
	}

	public function test_a_list_of_people_is_asked_of_wordpress_at_once(): void {
		$r = $this->run_php( 'function cache_users( $ids ) { $GLOBALS["got"][] = $ids; } $got = array(); require $apps . "boot-reads.php";
			zdz_people_ready( array( 3, "4", (object) array( "ID" => "5" ) ) ); zdz_people_ready( array( 9 ) ); zdz_people_ready( array() ); echo json_encode( $got );' );
		$this->assertSame( array( array( 3, 4, 5 ) ), $r, 'one person reads their own, nobody reads nothing' );
	}

	public function test_who_holds_a_zip_is_read_once_for_everybody(): void {
		$r = $this->run_php( 'require $theme . "class-zdz-postcode.php"; require $apps . "apps/territories/includes/class-zter-area.php"; require $apps . "apps/territories/includes/class-zter-db.php"; $t = $wpdb->prefix . "zter_zips";
			$wpdb->p->query( "CREATE TABLE $t ( user_id INTEGER, zip TEXT )" ); $wpdb->p->query( "INSERT INTO $t VALUES ( 7, \'00501\' ), ( 7, \'00502\' ), ( 9, \'00503\' )" );
			$a = array(); foreach ( range( 1, 60 ) as $u ) { if ( ZTER_DB::has_zips( $u ) ) { $a[] = $u; } } echo json_encode( array( $a, said() ) );' );
		$this->assertSame( array( array( 7, 9 ), 1 ), $r );
	}

	public function test_a_grant_is_the_same_answer_asked_of_one_or_of_the_whole_team(): void {
		$r = $this->run_php( 'require $apps . "apps/prep/includes/class-zprep-assignments.php"; $t = ZPREP_Assignments::table_name();
			$wpdb->p->query( "CREATE TABLE $t ( assignee_id INTEGER, revoked_at TEXT, expires_at TEXT )" );
			$wpdb->p->query( "INSERT INTO $t VALUES ( 2, NULL, NULL ), ( 3, NULL, \'2026-06-02 00:00:00\' ), ( 4, NULL, \'2026-05-31 00:00:00\' ), ( 5, \'2026-05-01 00:00:00\', NULL ), ( 50, NULL, NULL ), ( 50, \'2026-05-01 00:00:00\', NULL )" );
			$all = array(); foreach ( range( 1, 60 ) as $u ) { if ( ZPREP_Assignments::has_live_grant( $u ) ) { $all[] = $u; } } $n = said(); $one = array();
			$memo = new ReflectionProperty( "ZPREP_Assignments", "memo" ); foreach ( range( 1, 60 ) as $u ) { $memo->setValue( null, array() ); if ( ZPREP_Assignments::has_live_grant( $u ) ) { $one[] = $u; } } echo json_encode( array( $all, $n, $one ) );' );
		$this->assertSame( array( 2, 3, 50 ), $r[0] );
		$this->assertSame( 3, $r[1], 'two people by themselves, then everybody' );
		$this->assertSame( $r[0], $r[2] );
	}

	public function test_the_links_of_many_job_photos_are_read_together(): void {
		$r = $this->run_php( 'class ZDZ_User_Media { public static $n = 0; public static function get_by_id( $id ) { self::$n++; return array( "id" => $id, "share_token" => str_repeat( "n", 32 ) ); } }
			require $apps . "apps/jobs/includes/class-zjob-photos.php"; $wpdb->p->query( "CREATE TABLE wp_zdz_user_media ( id INTEGER PRIMARY KEY, share_token TEXT )" );
			foreach ( range( 1, 900 ) as $i ) { $wpdb->p->query( "INSERT INTO wp_zdz_user_media VALUES ( $i, \'" . ( 5 === $i ? "short" : str_pad( "t$i", 32, "x" ) ) . "\' )" ); }
			ZJOB_Photos::tokens_ready( range( 1, 900 ) ); $n = array( said() ); ZJOB_Photos::tokens_ready( array( 1, 2, 3 ) ); $n[] = said(); $m = new ReflectionMethod( "ZJOB_Photos", "token_for_media" );
			echo json_encode( array( $n, $m->invoke( null, 899 ), ZDZ_User_Media::$n, $m->invoke( null, 5 ), ZDZ_User_Media::$n ) );' );
		$this->assertSame( array( 2, 0 ), $r[0], '500 at a time, and nothing twice' );
		$this->assertSame( str_pad( 't899', 32, 'x' ), $r[1] );
		$this->assertSame( 0, $r[2] );
		$this->assertSame( array( str_repeat( 'n', 32 ), 1 ), array_slice( $r, 3 ), 'a photo without a proper link is given one' );
	}

	public function test_every_file_of_a_long_library_is_counted_and_what_was_read_is_let_go(): void {
		$r = $this->run_php( '$dir = sys_get_temp_dir() . "/zdz-files-" . getmypid(); mkdir( $dir ); touch( "$dir/one.jpg" ); touch( "$dir/one-150.jpg" ); $ready = array(); $most = 0; $asked = 0;
			function trailingslashit( $s ) { return rtrim( $s, "/" ) . "/"; } function wp_get_upload_dir() { return array( "basedir" => $GLOBALS["dir"] ); } function get_posts( $a ) { return range( 1, 1203 ); }
			function update_meta_cache( $t, $ids ) { global $ready, $most, $asked; $asked++; foreach ( $ids as $i ) { $ready[ $i ] = 1; } $most = max( $most, count( $ready ) ); } function wp_cache_delete( $i, $g ) { unset( $GLOBALS["ready"][ $i ] ); }
			function get_post_meta( $i, $k, $one ) { if ( ! isset( $GLOBALS["ready"][ $i ] ) ) { exit( "read by itself: $i" ); } return 1203 === $i || 501 === $i ? "one.jpg" : "gone-$i.jpg"; }
			function wp_get_attachment_metadata( $i ) { return array( "sizes" => array( "thumbnail" => array( "file" => "one-150.jpg" ), "medium" => array( "file" => "gone.jpg" ) ) ); }
			require $theme . "class-zdz-data-portability.php"; $f = ( new ReflectionMethod( "ZDZ_Data_Portability", "attachment_files" ) )->invoke( null );
			unlink( "$dir/one.jpg" ); unlink( "$dir/one-150.jpg" ); rmdir( $dir ); echo json_encode( array( array_keys( $f ), $asked, $most ) );' );
		$this->assertEqualsCanonicalizing( array( 'one.jpg', 'one-150.jpg' ), $r[0] );
		$this->assertSame( array( 3, 500 ), array_slice( $r, 1 ) );
	}
}
