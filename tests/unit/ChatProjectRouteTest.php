<?php
/**
 * Which questions are about where one Project stands, and what the chat does with the Jobs app's answer.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ZANA_DIR' ) ) {
	define( 'ZANA_DIR', dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/' );
}
require_once ZANA_DIR . 'includes/class-zana-markers.php';
require_once ZANA_DIR . 'includes/class-zana-sealed.php';
require_once ZANA_DIR . 'includes/class-zana-app-reads.php';
require_once ZANA_DIR . 'includes/class-zana-project-route.php';

final class ChatProjectRouteTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_filters']['zdz_project_code_prefix'] );
		ZANA_App_Reads::reset();
	}

	protected function tearDown(): void {
		ZANA_App_Reads::$invoke = null;
		ZANA_App_Reads::reset();
	}

	/** @dataProvider questions */
	public function test_which_questions_ask_for_a_project( string $q, ?string $words, bool $code = false ): void {
		$d = ZANA_Project_Route::detect( $q );
		$this->assertSame( $words, $d['words'] ?? null, $q );
		if ( null !== $words ) {
			$this->assertSame( $code, $d['code'], $q );
		}
	}

	public static function questions(): array {
		$out = array();
		foreach ( array(
			array( 'PRJ-2026-0042', 'PRJ-2026-0042', true ),
			array( 'what\'s the status of prj-2026-0042?', 'PRJ-2026-0042', true ),
			array( 'Where does the job on Oak Street stand?', 'Oak Street' ),
			array( 'Where is the job at 12 Oak Street?', '12 Oak Street' ),
			array( 'Where does the Exampleton project stand?', 'Exampleton' ),
			array( 'Where does Casey Exampleton’s project stand?', 'Casey Exampleton' ),
			array( 'How is the Exampleton job going?', 'Exampleton' ),
			array( 'how’s the job for Example Co coming along', 'Example Co' ),
			array( 'What is the status of the Exampleton project?', 'Exampleton' ),
			array( 'status of the job on Oak Street', 'Oak Street' ),
			array( 'Is the Exampleton job finished yet?', 'Exampleton' ),
			array( 'Where is my job?', null ),
			array( 'How is the new job going?', null ),
			array( 'how are sales going', null ),
			array( 'status of invoice 1001', null ),
			array( 'email Casey about PRJ-2026-0042', null ),
			array( 'book PRJ-2026-0042 for Friday', null ),
			array( 'compare PRJ-2026-0042 and PRJ-2026-0043', null ),
			array( 'Good morning', null ),
		) as $r ) {
			$out[ $r[0] ] = $r;
		}
		return $out;
	}

	private function app_says( array $r ): void {
		ZANA_App_Reads::reset();
		ZANA_App_Reads::$invoke = function ( $verb, $payload ) use ( $r ) {
			$this->assertSame( 'jobs.project_lookup', $verb );
			$this->assertSame( array( 'query' ), array_keys( $payload ), 'never who is asking' );
			return $r;
		};
	}

	public function test_the_apps_own_words_are_shown(): void {
		$this->app_says( array( 'success' => true, 'found' => 1, 'message' => '**Casey Exampleton** (PRJ-2026-0042)' ) );
		$this->assertSame( "**Casey Exampleton** (PRJ-2026-0042)\n\n_From Projects._", ZANA_Project_Route::route( 7, 'Where does the job on Oak Street stand?' ) );
		$this->app_says( array( 'success' => true, 'needs_clarify' => true, 'found' => 2, 'message' => 'More than one project fits' ) );
		$this->assertStringStartsWith( 'More than one project fits', (string) ZANA_Project_Route::route( 7, 'Where does the job on Oak Street stand?' ) );
	}

	public function test_a_name_without_a_project_goes_on_and_a_code_is_answered(): void {
		$this->app_says( array( 'success' => true, 'needs_clarify' => true, 'found' => 0, 'message' => 'I found no project of yours.' ) );
		$this->assertNull( ZANA_Project_Route::route( 7, 'How is the Exampleton job going?' ) );
		$this->assertStringStartsWith( 'I found no project of yours.', (string) ZANA_Project_Route::route( 7, 'PRJ-2026-0042' ) );
		$this->app_says( array( 'success' => false, 'denied' => true, 'message' => 'Not on your account.' ) );
		$this->assertNull( ZANA_Project_Route::route( 7, 'How is the Exampleton job going?' ) );
		$this->assertSame( 'Not on your account.', ZANA_Project_Route::route( 7, 'PRJ-2026-0042' ) );
		$this->app_says( array( 'success' => false, 'error' => 'threw' ) );
		$this->assertStringContainsString( 'couldn\'t check Projects', (string) ZANA_Project_Route::route( 7, 'PRJ-2026-0042' ), 'a failure is never "there is none"' );
		$this->assertNull( ZANA_Project_Route::route( 0, 'PRJ-2026-0042' ) );
	}

	public function test_a_business_with_its_own_code_prefix(): void {
		$GLOBALS['zdz_test_filters']['zdz_project_code_prefix'] = function () { return 'EXAMPLE2'; };
		$this->assertSame( 'EXAMPLE2-2026-0042', ZANA_Project_Route::detect( 'example2-2026-0042' )['words'] ?? null );
		unset( $GLOBALS['zdz_test_filters']['zdz_project_code_prefix'] );
	}
}
