<?php
/**
 * How Notes fits the platform: in the bundle's list, on the staff roles and in a group; its pack words previewed and
 * checked; its page script's words all there; its registration taken by the platform's Privacy View; and what a person wrote
 * for themselves held back from the company's data file.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/zdz-pb-no-content' );
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-pb-no-theme'; }
}
require_once __DIR__ . '/support/privacy-stubs.php';

$zdz_notes_root = dirname( __DIR__, 2 );
foreach ( array( 'zorderz/inc/interface-zdz-app.php', 'zorderz/inc/class-zdz-business-profile.php', 'zorderz/inc/class-zdz-identity-pack.php', 'zorderz/inc/class-zdz-user-roles.php',
	'zorderz/inc/class-zdz-app-groups.php', 'zorderz/inc/class-zdz-privacy-view.php', 'zorderz/inc/class-zdz-data-portability.php' ) as $zdz_notes_f ) {
	require_once $zdz_notes_root . '/' . $zdz_notes_f;
}
if ( ! defined( 'ZNOTE_APP_ID' ) ) {
	define( 'ZNOTE_APP_ID', 'zdz-notes' );
}
foreach ( array( 'db', 'notes', 'mkt', 'today', 'pack', 'remind', 'read', 'privacy-view', 'alone', 'app' ) as $zdz_notes_f ) {
	require_once $zdz_notes_root . '/zorderz-apps/apps/notes/includes/class-znote-' . $zdz_notes_f . '.php';
}
unset( $zdz_notes_root, $zdz_notes_f );

/** A $wpdb for the data file: two tables of Notes and one of another app. */
final class ZDZ_Test_Notes_Export_DB {
	public $prefix = 'wp_', $last_error = '';
	public $tables = array(
		'wp_zdz_notes'     => array( array( 'id' => 1, 'share' => 'me', 'body' => 'private words' ), array( 'id' => 2, 'share' => 'job', 'body' => 'shared words' ) ),
		'wp_zdz_note_log'  => array( array( 'id' => 1, 'note_id' => 1, 'was' => 'earlier private words' ) ),
		'wp_zest_estimates' => array( array( 'id' => 9 ) ),
	);
	public function get_col( $sql, $i = 0 ) { return 'SHOW TABLES' === $sql ? array_keys( $this->tables ) : array( 'id', 'body' ); }
	public function get_results( $sql, $o = null ) { return preg_match( '/FROM `(\w+)`/', $sql, $m ) ? $this->tables[ $m[1] ] : array(); }
}

final class NotesWiringTest extends TestCase {

	private $wpdb;

	private function root(): string {
		return dirname( __DIR__, 2 );
	}

	protected function setUp(): void {
		$this->wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		ZDZ_Privacy_View::flush();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdb;
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_current_user'] );
		ZDZ_Privacy_View::flush();
	}

	/* ------------------------------------------------------------------ in the bundle */

	public function test_the_bundle_lists_the_app_with_its_first_run_work(): void {
		$main = file_get_contents( $this->root() . '/zorderz-apps/zorderz-apps.php' );
		$this->assertMatchesRegularExpression( "/'notes' => \\[\\s+'label'\\s+=> 'Notes',\\s+'file'\\s+=> 'apps\\/notes\\/app.php',\\s+'activate'\\s+=> 'znote_activate',\\s+'deactivate'\\s+=> 'znote_deactivate',/", $main );
		$this->assertMatchesRegularExpression( '/ \* Description: .*, Notes, /', $main, 'named in the header' );
	}

	public function test_every_staff_role_has_it_and_the_shared_device_never(): void {
		foreach ( array( 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' ) as $role ) {
			$this->assertContains( ZNOTE_APP_ID, ZDZ_User_Roles::get_default_apps_for_role( $role ), $role );
		}
		$this->assertNotContains( ZNOTE_APP_ID, ZDZ_User_Roles::get_default_apps_for_role( 'zdz_general' ) );
		$this->assertSame( 'team', ZDZ_App_Groups::group_for( ZNOTE_APP_ID ) );
	}

	/* ------------------------------------------------------------------ the page's words */

	public function test_the_page_script_and_its_words_agree(): void {
		$js    = file_get_contents( $this->root() . '/zorderz-apps/apps/notes/assets/js/notes.js' );
		$words = ZNOTE_App::words();
		// every key the script names, wherever it names one: t( 'key' ), or a key chosen inside t( … )
		preg_match_all( "/'([a-z][A-Za-z0-9]*)'/", $js, $m );
		$named = array_unique( $m[1] );
		foreach ( array_keys( $words ) as $key ) {
			$this->assertContains( $key, $named, "the script never uses the words \"$key\"" );
		}
		preg_match_all( "/\\bt\\('([A-Za-z0-9]+)'/", $js, $m );
		$this->assertNotEmpty( $m[1] );
		foreach ( array_unique( $m[1] ) as $key ) {
			$this->assertArrayHasKey( $key, $words, "the script asks for words that are not there: \"$key\"" );
		}
	}

	public function test_each_sentence_takes_what_the_script_puts_in(): void {
		$js = file_get_contents( $this->root() . '/zorderz-apps/apps/notes/assets/js/notes.js' );
		preg_match_all( "/\\bt\\('([A-Za-z0-9]+)'(,)?/", $js, $m, PREG_SET_ORDER );
		$words = ZNOTE_App::words();
		foreach ( $m as $use ) {
			$this->assertSame( isset( $use[2] ), 1 === preg_match( '/%[sd]/', $words[ $use[1] ] ), $use[1] . ': "' . $words[ $use[1] ] . '"' );
		}
		foreach ( $words as $key => $text ) {
			$this->assertLessThanOrEqual( 1, preg_match_all( '/%(?:\d\$)?[sd]/', $text ), $key );
			$this->assertDoesNotMatchRegularExpression( "/[\u{2013}\u{2014}]/u", $text, "$key: no long dash on screen" );
			$this->assertDoesNotMatchRegularExpression( '/\bAI\b/', $text, $key );
		}
	}

	public function test_the_script_holds_no_sentence_of_its_own_and_makes_no_number_of_an_id(): void {
		$js   = file_get_contents( $this->root() . '/zorderz-apps/apps/notes/assets/js/notes.js' );
		$code = preg_replace( array( '#/\*.*?\*/#s', '#(?<!:)//[^\n]*#' ), '', $js );
		preg_match_all( "/'([A-Z][a-z]+(?: [a-z’']+)+[.?]?)'/u", $code, $m );
		$this->assertSame( array(), $m[1], 'words written in the script' );
		$this->assertDoesNotMatchRegularExpression( '/parseInt|Number\(|\+\s*(?:id|key|pid|c\.id|project)\b(?!\s*[+\'"])/', $code );
	}

	/* ------------------------------------------------------------------ the pack */

	public function test_a_pack_gives_the_business_its_own_words(): void {
		$c = ZNOTE_Pack::register( array() );
		$this->assertSame( array( 'notes-words' ), array_keys( $c ) );
		$this->assertSame( array( 'voice' ), $c['notes-words']['files'] );
		$plan = ZNOTE_Pack::plan( array( 'notes' => array( 'crew_words' => array( 'Gardeners', 'the night team' ), 'places' => 'the nursery, Example Mart' ) ) );
		$this->assertSame( array(), $plan['refused'] );
		$this->assertSame( array( array( 'option' => 'znote_words', 'key' => 'crew_words', 'value' => array( 'gardeners', 'night team' ) ), array( 'option' => 'znote_words', 'key' => 'places', 'value' => array( 'nursery', 'example mart' ) ) ), $plan['writes'] );
		$this->assertSame( array( 'notes.crew_words', 'notes.places' ), array_column( $plan['changes'], 'path' ) );
	}

	public function test_a_pack_cannot_write_a_pattern_or_a_setting_notes_does_not_have(): void {
		$plan = ZNOTE_Pack::plan( array( 'notes' => array( 'crew_words' => array( '.*', 'x|y', 'gardeners' ), 'reader' => 'on' ) ) );
		$this->assertSame( array( 'notes.reader', 'notes.crew_words', 'notes.crew_words' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array( array( 'gardeners' ) ), array_column( $plan['writes'], 'value' ) );
		$this->assertSame( array( 'notes' ), array_column( ZNOTE_Pack::plan( array( 'notes' => 'gardeners' ) )['refused'], 'path' ) );
		$many = ZNOTE_Pack::plan( array( 'notes' => array( 'places' => array_map( static function ( $i ) { return "place $i"; }, range( 1, 41 ) ) ) ) );
		$this->assertSame( array(), $many['writes'] );
		$this->assertSame( array( 'notes.places' ), array_column( $many['refused'], 'path' ) );
	}

	/* ------------------------------------------------------------------ the platform's Privacy View */

	private function register( string $mode ): void {
		$GLOBALS['zdz_test_options']['znote_privacy_view_mode'] = $mode;
		$GLOBALS['zdz_test_filters'] = array(
			'zdz_privacy_view_allowed_apps' => array( 'ZNOTE_Privacy_View', 'allowed_apps' ),
			'zdz_privacy_view_allowed_ajax' => array( 'ZNOTE_Privacy_View', 'allowed_ajax' ),
			'zdz_privacy_view_ajax_keys'    => array( 'ZNOTE_Privacy_View', 'ajax_keys' ),
		);
		ZDZ_Privacy_View::flush();
	}

	public function test_the_platform_takes_the_apps_list_only_while_it_is_open(): void {
		foreach ( array( 'off', '', 'yes' ) as $closed ) {
			$this->register( $closed );
			$this->assertFalse( ZDZ_Privacy_View::app_allowed( ZNOTE_APP_ID ) );
			$this->assertFalse( ZDZ_Privacy_View::ajax_allowed( 'znote_today' ) );
		}
		$this->register( 'on' );
		$this->assertTrue( ZDZ_Privacy_View::app_allowed( ZNOTE_APP_ID ) );
		foreach ( ZNOTE_Privacy_View::ACTIONS as $action => $fields ) {
			$this->assertTrue( ZDZ_Privacy_View::ajax_allowed( $action ), $action );
			$keys = ZDZ_Privacy_View::ajax_keys( $action );
			sort( $keys );
			$want = array_merge( array( 'action', 'nonce' ), $fields );
			sort( $want );
			$this->assertSame( $want, $keys, $action );
		}
		foreach ( array( 'znote_set_anchor', 'znote_set_mkt', 'znote_for_mkt' ) as $action ) {
			$this->assertFalse( ZDZ_Privacy_View::ajax_allowed( $action ), $action );
		}
	}

	/* ------------------------------------------------------------------ the company's data file */

	public function test_an_app_may_hold_its_private_rows_back_and_the_file_says_how_many(): void {
		$GLOBALS['wpdb'] = new ZDZ_Test_Notes_Export_DB();
		$collect = new ReflectionMethod( 'ZDZ_Data_Portability', 'collect_tables' );
		$collect->setAccessible( true );
		$run = static function () use ( $collect ) {
			$left = array();
			return array( $collect->invokeArgs( null, array( &$left ) ), $left );
		};
		$all = $run();
		$this->assertCount( 2, $all[0]['zdz_notes'], 'with nobody asking, every row goes, as before' );
		$this->assertSame( array(), $all[1] );

		$GLOBALS['zdz_test_filters']['zdz_export_table_rows'] = array( 'ZNOTE_DB', 'export_rows' );
		list( $tables, $left ) = $run();
		$this->assertSame( array( 'shared words' ), array_column( $tables['zdz_notes'], 'body' ) );
		$this->assertSame( array(), $tables['zdz_note_log'] );
		$this->assertSame( array( array( 'id' => 9 ) ), $tables['zest_estimates'], 'another app\'s table is whole' );
		$this->assertSame( array( 'zdz_note_log (1 private rows)', 'zdz_notes (1 private rows)' ), $left );

		$GLOBALS['zdz_test_filters']['zdz_export_table_rows'] = static function ( $rows ) { return array_merge( $rows, array( array( 'id' => 666 ) ) ); };
		$this->assertCount( 2, $run()[0]['zdz_notes'], 'a filter takes rows away; it never adds one' );
	}
}
