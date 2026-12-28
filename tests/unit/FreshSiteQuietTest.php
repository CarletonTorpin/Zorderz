<?php
/**
 * A new site stays quiet and whole: what installing on a managed host and opening every screen showed.
 *
 *   - Media: a site with no table gets it whole, and a site that had 1.x or 2.0 gets the columns its table lacks,
 *     on the first request.
 *   - Integration Health names say what they check, with no build-stage labels.
 *   - Home: a tile's "as of" is written the business's way, like the figure beside it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-media.php';

/** Answers the few statements these paths send; records every one. */
final class Zdz_Fresh_Site_Db {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $queries    = array();
	public $tables     = array();
	/** @var string[][] what DESCRIBE and SHOW INDEX answer, and the word that makes a statement fail */
	public $has        = array( array(), array() );
	public $fails_on   = '';

	public function get_charset_collate() { return ''; }

	public function get_var( $q ) {
		$this->queries[] = $q;
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $q, $m ) ) {
			return in_array( $m[1], $this->tables, true ) ? $m[1] : null;
		}
		return null;
	}

	public function get_col( $q, $i = 0 ) {
		$this->queries[] = $q;
		return $this->has[ 0 === strpos( $q, 'SHOW INDEX' ) ? 1 : 0 ];
	}

	public function get_results( $q, $output = null ) {
		$this->queries[] = $q;
		return array();
	}

	public function query( $q ) {
		$this->queries[]  = $q;
		$this->last_error = '' !== $this->fails_on && false !== strpos( $q, $this->fails_on ) ? 'no permission' : '';
		if ( preg_match( '/CREATE TABLE IF NOT EXISTS `([^`]+)`/', $q, $m ) ) {
			$this->tables[] = $m[1];
		}
		return true;
	}

	public function prepare( $q, ...$args ) { return $q; }
}

final class FreshSiteQuietTest extends TestCase {

	private $db;

	protected function setUp(): void {
		$this->db        = new Zdz_Fresh_Site_Db();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['zdz_test_options'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'] );
	}

	private static function src( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/* ── Media table ──────────────────────────────────────────────────────── */

	public function test_a_site_with_no_table_gets_it_whole(): void {
		ZDZ_User_Media::install();
		$old = array_filter( $this->db->queries, static function ( $q ) {
			return false !== strpos( $q, 'CREATE TABLE' ) && false === strpos( $q, 'gps_lat' );
		} );
		$this->assertCount( 0, $old, 'the columns for time and place are there from the start' );
		$this->assertNotSame( 2, $GLOBALS['zdz_test_options']['zdz_media_schema'] ?? null, 'and is stamped as whole' );
	}

	public function test_the_new_table_has_every_column_the_upgrade_adds(): void {
		$src = self::src( 'zorderz/inc/class-zdz-user-media.php' );
		$this->assertSame( 1, preg_match( '/CREATE TABLE IF NOT EXISTS `\{\$table\}` \((.*?)\) \{\$charset\}/s', $src, $m ) );
		preg_match_all( '/ADD COLUMN `([a-z_]+)`/', $src, $added );
		$this->assertNotEmpty( $added[1] );
		foreach ( array_unique( $added[1] ) as $col ) {
			$this->assertStringContainsString( '`' . $col . '`', $m[1], $col . ' is in the table made from scratch' );
		}
		preg_match_all( '/ADD KEY `([a-z_]+)`/', $src, $keys );
		foreach ( array_unique( $keys[1] ) as $key ) {
			$this->assertStringContainsString( 'KEY `' . $key . '`', $m[1], $key . ' is in the table made from scratch' );
		}
	}

	/** The table as 1.x and 2.0 made it on a site that had not saved a photo yet. */
	private function first_table(): void {
		$this->db->tables = array( 'wp_zdz_user_media' );
		$this->db->has    = array(
			array( 'id', 'user_id', 'file_url', 'thumbnail_url', 'filename', 'media_type', 'source_app', 'source_ref', 'title', 'description', 'privacy', 'wp_attachment_id', 'meta_json', 'created_at', 'updated_at' ),
			array( 'PRIMARY', 'user_id', 'media_type', 'source_app', 'privacy' ),
		);
		$GLOBALS['zdz_test_options']['zdz_media_schema'] = 2;
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_site_that_never_saved_a_photo_gets_every_column_and_key(): void {
		$this->first_table();
		ZDZ_User_Media::install();
		preg_match_all( '/ADD (?:COLUMN|KEY) `([a-z_]+)`/', implode( "\n", $this->db->queries ), $m );
		$this->assertSame( array( 'captured_at', 'gps_lat', 'gps_lng', 'share_token', 'marks_json', 'idx_captured', 'idx_geo', 'idx_source_ref' ), $m[1] );
		$this->assertSame( ZDZ_User_Media::SCHEMA_VERSION, $GLOBALS['zdz_test_options']['zdz_media_schema'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_change_the_database_refuses_is_tried_again(): void {
		$this->first_table();
		$this->db->fails_on = 'gps_lat';
		ZDZ_User_Media::install();
		$this->assertSame( 2, $GLOBALS['zdz_test_options']['zdz_media_schema'], 'not stamped' );
		$this->db->fails_on  = '';
		$this->db->has[0][]  = 'captured_at';
		$this->db->queries   = array();
		ZDZ_User_Media::install();
		$this->assertStringNotContainsString( 'ADD COLUMN `captured_at`', implode( "\n", $this->db->queries ), 'what went through stays' );
		$this->assertSame( ZDZ_User_Media::SCHEMA_VERSION, $GLOBALS['zdz_test_options']['zdz_media_schema'] );
	}

	public function test_every_request_brings_an_older_table_up_to_date(): void {
		$this->assertTrue( method_exists( 'ZDZ_User_Media', 'install' ) );
		foreach ( array( 'init', 'after_switch_theme' ) as $hook ) {
			$this->assertStringContainsString( "add_action( '$hook', array( 'ZDZ_User_Media', 'install' ) );", self::src( 'zorderz/inc/class-zdz-user-media.php' ) );
		}
	}

	/* ── Integration Health ───────────────────────────────────────────────── */

	public function test_health_check_names_carry_no_build_stage_labels(): void {
		$src = self::src( 'zorderz/inc/class-zdz-integration-tests.php' );
		$this->assertDoesNotMatchRegularExpression( '/\(Group \d+[A-Z]?\)|Group \d+[A-Z]? not yet deployed/', $src );
		$this->assertStringContainsString( "'name'   => 'Permission System',", $src );
	}

	/* ── Home: "as of" ────────────────────────────────────────────────────── */

	public function test_a_tiles_as_of_is_written_the_business_way(): void {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) ); // sentinel:allow fixed command, no input
		if ( '' === $node ) {
			$this->markTestSkipped( 'node is not installed here' );
		}
		$js  = file_get_contents( __DIR__ . '/support/app-js-asof.js' );
		$app = dirname( __DIR__, 2 ) . '/zorderz/assets/js/app.js';
		$out = shell_exec( escapeshellarg( $node ) . ' -e ' . escapeshellarg( $js ) . ' ' . escapeshellarg( $app ) . ' 2>&1' ); // sentinel:allow every argument is escapeshellarg()'d
		$res = json_decode( (string) $out, true );
		$this->assertIsArray( $res, 'the page side did not run: ' . substr( (string) $out, 0, 400 ) );
		$this->assertSame( 'as of 22:05', $res['gb'] );
		$this->assertMatchesRegularExpression( '/^as of 10:05\s?PM$/u', $res['us'] );
		$this->assertStringContainsString( '05', $res['odd'], 'a locale the browser refuses falls back, never throws' );
	}
}
