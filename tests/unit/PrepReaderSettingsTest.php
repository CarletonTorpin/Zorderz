<?php
/**
 * What a business sets for the Ai that reads its notes, on Prep's settings page and in its Identity Pack; and the money
 * that is taken out of a note before anyone reads it.
 *
 *   - both go through the same checks, so a pack can store nothing the page would refuse;
 *   - a pack that says nothing about the reader changes nothing, and what one did is undone exactly, "never set" included;
 *   - an amount goes, the line it stood on and the line after it stay two lines.
 *
 * @package Zorderz\Tests
 */

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once __DIR__ . '/support/prep-reader-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
if ( ! function_exists( 'checked' ) ) {
	function checked( $a, $b = true, $echo = true ) {
		$out = ( (string) $a === (string) $b ) ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
}
if ( ! function_exists( 'register_setting' ) ) {
	function register_setting( $group, $name, $args = array() ) { $GLOBALS['zdz_test_registered_settings'][ $name ] = array( $group, $args ); }
}

final class PrepReaderSettingsTest extends ZPrepAi_Case {

	protected function tearDown(): void {
		parent::tearDown();
		ZDZ_Business_Profile::flush();
	}

	private const PACK = array(
		'catalog'     => array( 'prep' => array( 'reader_words' => array( 'pieces' => array( 'Gizmo', 'phone' ), 'brands' => array( 'Examplebrand' ), 'short_forms' => array( 'XQZ' ) ) ) ),
		'rules'       => array( 'prep' => array( 'reader' => array( 'road' => 'gateway', 'seconds' => 90, 'lines' => 'anything', 'tell_team' => false ) ) ),
		'connections' => array( 'prep' => array( 'backup_model' => 'example-fast-2' ) ),
	);

	/* ── the Identity Pack ─────────────────────────────────────────────── */

	public function test_a_pack_sets_the_reader_and_is_undone(): void {
		$c = ZPREP_Reader_Pack::register( array() )['prep-reader'];
		$this->assertSame( array( 'catalog' => array( 'prep.reader_words' ), 'rules' => array( 'prep.reader' ), 'connections' => array( 'prep.backup_model' ) ), $c['paths'] );
		$slot   = ZPREP_Reader_Pack::backup_opt();
		$before = $GLOBALS['zdz_test_options'];
		$this->assertArrayNotHasKey( $slot, $before );

		$rows = call_user_func( $c['preview'], self::PACK );
		$this->assertSame( array( 'prep.reader_words', 'prep.reader', 'prep.backup_model' ), array_column( $rows, 'path' ) );
		$this->assertSame( '(none)', $rows[2]['from'] );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'], 'a preview writes nothing' );

		$kept = call_user_func( $c['snapshot'], self::PACK, 'example' );
		$this->assertCount( 3, call_user_func( $c['apply'], self::PACK, 'example' ) );
		$this->assertSame( array( 'pieces' => array( 'gizmo' ), 'colors' => array(), 'brands' => array( 'examplebrand' ), 'short_forms' => array( 'xqz' ), 'ordinary' => array() ), ZPREP_Reader_Words::stored(), 'a word that is held private is not taken from a pack either' );
		$this->assertSame( array( 'road' => 'gateway', 'lines' => 'strict', 'seconds' => 90, 'tell_team' => false ), ZPREP_AI::options() );
		$this->assertSame( 'example-fast-2', $GLOBALS['zdz_test_options'][ $slot ] );
		$this->assertSame( 'D', ZPREP_Reader_Words::known( 'gizmos' ), 'read at once' );
		$this->assertSame( array(), call_user_func( $c['preview'], self::PACK ), 'and applied again it changes nothing' );

		call_user_func( $c['restore'], $kept );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'] );
		$this->assertSame( '', ZPREP_Reader_Words::known( 'gizmos' ) );
	}

	public function test_a_pack_without_the_reader_changes_nothing(): void {
		foreach ( array( array(), array( 'catalog' => array( 'items' => array() ), 'rules' => array( 'prep' => array( 'sheets' => array() ) ), 'connections' => array() ),
			array( 'catalog' => array( 'prep' => array( 'reader_words' => 'gizmo' ) ), 'rules' => array( 'prep' => array( 'reader' => 'fast' ) ), 'connections' => array( 'prep' => array( 'backup_model' => "x\n<b>" ) ) ) ) as $files ) {
			$this->assertSame( array(), ZPREP_Reader_Pack::plan( $files ) );
			$this->assertSame( array(), ZPREP_Reader_Pack::snapshot( $files ) );
		}
		$this->assertSame( '', ZPREP_Reader_Pack::clean_model( array( 'x' ) ) );
		$this->assertSame( 'Example-Fast 2.1', ZPREP_Reader_Pack::clean_model( ' Example-Fast 2.1 ' ) );
		$was = $GLOBALS['zdz_test_options'];
		ZPREP_Reader_Pack::restore( array( 'zprep_settings' => null, 'siteurl' => 'x' ) );
		$this->assertSame( $was, $GLOBALS['zdz_test_options'], 'only the reader\'s own options are ever put back' );
	}

	/* ── the settings page ─────────────────────────────────────────────── */

	public function test_the_settings_page(): void {
		$GLOBALS['zdz_test_registered_settings'] = array();
		if ( ( new ReflectionFunction( 'register_setting' ) )->getFileName() === __FILE__ ) {
			ZPREP_AI_Admin::register();
			$reg = $GLOBALS['zdz_test_registered_settings'];
			$this->assertSame( array( ZPREP_AI::OPT, ZPREP_Reader_Words::OPT, ZPREP_Reader_Pack::backup_opt() ), array_keys( $reg ) );
			foreach ( $reg as $name => $r ) {
				$this->assertSame( 'zprep_settings_group', $r[0], $name . ' is saved with the page\'s own form' );
				$this->assertIsCallable( $r[1]['sanitize_callback'] );
			}
			$this->assertSame( array( 'gizmo' ), call_user_func( $reg[ ZPREP_Reader_Words::OPT ][1]['sanitize_callback'], array( 'pieces' => "Gizmo\nphone" ) )['pieces'] );
		}
		$draw = static function ( int $uid, array $caps ): string {
			$GLOBALS['zdz_test_current_user'] = $uid;
			$GLOBALS['zdz_test_user_roles']   = array( $uid => $caps ? array( 'administrator' ) : array( 'zdz_tech' ) );
			$GLOBALS['zdz_test_user_caps']    = array( $uid => $caps );
			ob_start();
			ZPREP_AI_Admin::render();
			return (string) ob_get_clean();
		};
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'road' => 'router', 'seconds' => 45, 'tell_team' => 0 );
		$h = $draw( 1, array( 'manage_options' ) );
		foreach ( array( 'zprep_reader[road]', 'zprep_reader[seconds]', 'zprep_reader[lines]', 'zprep_reader[tell_team]', ZPREP_Reader_Pack::backup_opt(), 'zprep_reader_words[pieces]', 'zprep_reader_words[colors]', 'zprep_reader_words[brands]', 'zprep_reader_words[short_forms]', 'zprep_reader_words[ordinary]' ) as $name ) {
			$this->assertStringContainsString( 'name="' . $name . '"', $h );
		}
		$this->assertMatchesRegularExpression( '/value="router"\s+selected/', $h );
		$this->assertStringContainsString( 'value="45"', $h );
		$this->assertStringNotContainsString( 'checked=', $h );
		$this->assertStringContainsString( 'bookcase, bookcases, bench', $h );
		$this->assertStringContainsString( 'Nothing reads notes here yet', $h );
		$this->assertDoesNotMatchRegularExpression( '/[—–]|\bAI\b/u', html_entity_decode( (string) preg_replace( '/<[^>]+>/', ' ', $h ), ENT_QUOTES ) );
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			$this->fail( 'the administrator of this test is not one' );
		}
		$this->assertSame( '', $draw( 2, array() ), 'an administrator\'s page only' );
	}

	/* ── the money ─────────────────────────────────────────────────────── */

	private static function strip( string $t ): string {
		$m = new ReflectionMethod( 'ZPREP_Crm', 'without_money' );
		$m->setAccessible( true );
		return (string) preg_replace( '/[ ]+$/m', '', (string) $m->invoke( ( new ReflectionClass( 'ZPREP_Crm' ) )->newInstanceWithoutConstructor(), $t ) );
	}

	public function test_an_amount_goes_and_its_line_stays_a_line(): void {
		$this->assertSame(
			"1. Bench bookcase [12\" x 24\"] × 2\n2. Wall bookcase [25\" x 25\"] × 1\nTotal:\nNote: x",
			self::strip( "1. Bench bookcase [12\" x 24\"] × 2 @ $40.00 = $80.00\n2. Wall bookcase [25\" x 25\"] × 1 @ $60.00/sq ft\nTotal: $1,234.00\nNote: x" )
		);
		$this->assertSame( "2 bench 12 x 24\n$\n3 wall 9 x 9", self::strip( "2 bench 12 x 24\n$\n3 wall 9 x 9" ), 'a sign alone, with a number on the next line' );
		$this->assertSame( "12 x 24 each\r\n9 x 9", self::strip( "12 x 24 $45 each\r\n9 x 9" ) );
		$this->assertSame( "2 bench 12 x 24\n each\n9 x 9", self::strip( "2 bench 12 x 24\n$45 each\n9 x 9" ), 'a line that begins with a price stays under the one before' );
		$this->assertSame( 'no money, 12 x 24', self::strip( 'no money, 12 x 24' ) );
	}

	public function test_a_currency_of_its_own(): void {
		$sign = static function ( string $s ): void {
			$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency_sign' => $s ) );
			ZDZ_Business_Profile::flush();
		};
		$sign( '£' );
		$this->assertSame( "2 bench 12 x 24\n3 wall", self::strip( "2 bench 12 x 24 @ £1,040.50 = £2,081\n3 wall $5" ) );
		$sign( 'R' );
		$this->assertSame( "2 bench 12 x 24\nr 4 and FR30 stay", self::strip( "2 bench 12 x 24 @ R 1040.50\nr 4 and FR30 stay" ), 'a sign written in letters is never part of a word' );
		$this->assertSame( "2 BENCH 12 x 24\n3 bench R 9 x 9", self::strip( "2 BENCH 12 x 24\n3 bench R 9 x 9" ), 'a size after that letter is a size' );
		$this->assertSame( "2 bench 12 x 24\n3 wall 9 x 9", self::strip( "2 bench 12 x 24 R 1 040,50\n3 wall 9 x 9 @ R450" ) );
		$sign( 'kr' );
		$this->assertSame( "2 bench 12 x 24\n3 wall 9 x 9 grey", self::strip( "2 bench 12 x 24 1 040,50 kr\n3 wall 9 x 9 kr 1 040,50 grey" ), 'on either side of the figure' );
	}
}
