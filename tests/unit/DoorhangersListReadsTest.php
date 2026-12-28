<?php
/**
 * The list of door-hanger walks reads no GPS track it has read before, and never all of them at once
 * (ZDH_DB::list_drops()). On a small SQLite database, in a PHP of its own.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class DoorhangersListReadsTest extends TestCase {

	private function run_php( string $code ): array {
		$root = dirname( __DIR__, 2 );
		$head = 'define( "ABSPATH", "/" ); define( "ARRAY_A", "ARRAY_A" ); $o = array(); date_default_timezone_set( "UTC" );
			function get_option( $k, $d = false ) { return $GLOBALS["o"][ $k ] ?? $d; } function update_option( $k, $v, $a = null ) { $GLOBALS["o"][ $k ] = $v; return true; }
			function add_action() {} function add_filter() {} function apply_filters( $h, $v ) { return $v; } function get_current_user_id() { return 1; }
			$wpdb = new class() { public $prefix = "wp_"; public $p; public $said = array(); public $last_error = "";
				public function __construct() { $this->p = new PDO( "sqlite::memory:" ); $this->p->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION ); }
				public function prepare( $q, ...$a ) { foreach ( is_array( $a[0] ?? null ) ? $a[0] : $a as $x ) { $q = preg_replace( "/%[sd]/", is_int( $x ) ? (string) $x : $this->p->quote( $x ), $q, 1 ); } return $q; }
				public function get_results( $q ) { $this->said[] = $q; return $this->p->query( $q )->fetchAll( PDO::FETCH_ASSOC ); }
				public function get_col( $q ) { if ( 0 === strpos( $q, "SHOW COLUMNS FROM " ) ) { return $this->p->query( "SELECT name FROM pragma_table_info(\'" . substr( $q, 18 ) . "\')" )->fetchAll( PDO::FETCH_COLUMN ); } return $this->p->query( $q )->fetchAll( PDO::FETCH_COLUMN ); }
				public function get_var( $q ) { $this->said[] = $q; $r = $this->p->query( $q )->fetchColumn(); return false === $r ? null : $r; } };
			$text = "created_at created_by drop_date drop_time delivered_by delivered_by_uid source_app hanger_type service quantity city state zip county streets_summary description notes lat lng address_count marker_color responses converted attachment_ids geometry_json analysis_json enrichment_json status hanger_side revisit_days method name started_at finished_at track_json walks_json assigned_uid due_by hours plan_source";
			$wpdb->p->query( "CREATE TABLE wp_zdh_drops ( id INTEGER PRIMARY KEY, " . str_replace( " ", " TEXT, ", $text ) . " TEXT )" );
			$wpdb->p->query( "CREATE TABLE wp_zdh_addresses ( drop_id INTEGER, walk INTEGER, delivered INTEGER )" );
			foreach ( array( "geo", "db" ) as $f ) { require ' . var_export( $root . '/zorderz-apps/apps/doorhangers/includes/', true ) . ' . "class-zdh-$f.php"; }
			function walk( $id, $n, $status = "done", $method = "plan" ) { global $wpdb; $t = array(); for ( $i = 0; $i < $n; $i++ ) { $t[] = array( 40 + $i / 10000, -90, 1000000 + $i * 5000, 5 ); }
				$wpdb->p->prepare( "REPLACE INTO wp_zdh_drops ( id, drop_date, status, method, address_count, track_json ) VALUES ( ?, ?, ?, ?, 3, ? )" )->execute( array( $id, "2026-01-0$id", $status, $method, $n ? json_encode( $t ) : null ) ); }
			function tracks() { global $wpdb; $n = 0; foreach ( $wpdb->said as $q ) { $n += preg_match( "/SELECT (id, )?track_json/", $q ); } $wpdb->said = array(); return $n; }
			';
		$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -r ' . escapeshellarg( $head . $code ) );
		$this->assertIsArray( json_decode( $out, true ), $out );
		return json_decode( $out, true );
	}

	public function test_a_track_is_read_once_and_again_only_when_it_grew(): void {
		$r = $this->run_php( 'walk( 1, 11 ); walk( 2, 0 ); walk( 3, 1 );
			$a = array_column( ZDH_DB::list_drops(), "walked_m", "id" ); $t = array( tracks() );
			$b = array_column( ZDH_DB::list_drops(), "walked_m", "id" ); $t[] = tracks();
			walk( 1, 21 ); $c = array_column( ZDH_DB::list_drops(), "walked_m", "id" ); $t[] = tracks();
			$wpdb->p->query( "DELETE FROM wp_zdh_drops WHERE id = 1" ); ZDH_DB::list_drops(); echo json_encode( array( $a, $b, $c, $t, array_keys( $o["zdh_walked_m"] ) ) );' );
		$this->assertEqualsWithDelta( 111, $r[0]['1'], 2, 'ten steps of eleven metres' );
		$this->assertNull( $r[0]['2'] );
		$this->assertNull( $r[0]['3'] );
		$this->assertSame( $r[0], $r[1] );
		$this->assertEqualsWithDelta( 222, $r[2]['1'], 3 );
		$this->assertSame( array( 1, 0, 1 ), $r[3], 'how often tracks were read' );
		$this->assertSame( array( 3 ), $r[4], 'a walk that is gone is forgotten' );
	}

	public function test_a_walk_under_way_still_says_what_the_site_has_of_it(): void {
		$r = $this->run_php( 'walk( 1, 11, "in_progress", "quick" ); $d = ZDH_DB::list_drops()[0]; echo json_encode( array( $d["track_points"], $d["track_m"], $d["track_last"], array_key_exists( "track", $d ), array_key_exists( "track_len", $d ) ) );' );
		$this->assertSame( 11, $r[0] );
		$this->assertEqualsWithDelta( 111, $r[1], 2 );
		$this->assertSame( array( 1050000, false, false ), array_slice( $r, 2 ) );
	}
}
