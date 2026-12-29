<?php
/**
 * How many a job is for: 1.5 hours stay 1.5, on the job and in the signature that ties it to its estimate line; the kind of
 * work of a line comes from the catalog, and a line the catalog does not know is said to be none.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

$zjob_half_root = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-';
foreach ( array( 'jobs', 'ajax' ) as $zjob_half_file ) {
	require_once $zjob_half_root . $zjob_half_file . '.php';
}

final class JobsHalfQuantitiesTest extends TestCase {

	protected function tearDown(): void {
		$GLOBALS['zdz_test_filters'] = array();
	}

	public function test_how_many(): void {
		foreach ( array( array( 2, 2 ), array( '2', 2 ), array( '2.00', 2 ), array( 1.5, 1.5 ), array( '1.50', 1.5 ), array( 0.25, 0.25 ), array( 1.005, 1.01 ), array( '0.00', 0 ), array( -3, 0 ), array( 'many', 0 ), array( null, 0 ), array( array( 4 ), 0 ) ) as $c ) {
			$this->assertSame( $c[1], ZJOB_Jobs::count_of( $c[0] ), var_export( $c[0], true ) );
		}
	}

	public function test_a_line_s_signature_keeps_what_it_was_for_whole_numbers(): void {
		$this->assertSame( 'shelf install||||q2', ZJOB_Jobs::line_sig( 'Shelf  install', '', '', 2 ) );
		$this->assertSame( ZJOB_Jobs::line_sig( 'Shelf install', '', '', 2 ), ZJOB_Jobs::line_sig( 'Shelf install', '', '', '2.00' ) );
		$this->assertSame( 'labor, per hour||||q1.5', ZJOB_Jobs::line_sig( 'Labor, per hour', '', '', 1.5 ) );
	}

	public function test_a_line_s_signature_is_the_page_s_own_whatever_its_letters(): void {
		$cases = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/js/support/line-signatures.json' ), true );   // jobs-line-signature.test.mjs reads them, too
		$this->assertNotEmpty( $cases );
		foreach ( $cases as $c ) {
			$this->assertSame( $c[4], ZJOB_Jobs::line_sig( $c[0], $c[1], $c[2], $c[3] ) );
		}
		$this->assertSame( str_repeat( '🔌', 191 ), ZJOB_Jobs::line_sig( str_repeat( '🔌', 300 ), '', '', 1 ) );
		$long = ZJOB_Jobs::line_sig( str_repeat( 'é', 300 ), '', '', 1 );
		$this->assertSame( 191, mb_strlen( $long, 'UTF-8' ), 'as many letters as the page keeps' );
		$this->assertSame( 1, preg_match( '//u', $long ), 'and never half a letter, which a database refuses' );
	}

	public function test_the_kind_of_work_of_a_line_is_the_catalog_s_or_none(): void {
		$GLOBALS['zdz_test_filters']['zdz_job_components']         = static function () { return array( 'mounting' => 'Mounting', 'walls' => 'Walls' ); };
		$GLOBALS['zdz_test_filters']['zdz_job_classify_component'] = static function ( $v, $t ) { return array( 'TV mount' => 'mounting', 'Drywall patch' => 'walls', 'Gone' => 'not-a-kind-any-more' )[ $t ] ?? $v; };
		if ( ! function_exists( 'zjob_components' ) ) {
			require_once __DIR__ . '/support/job-components.php';
		}
		$this->assertSame( array( 'walls', 'mounting', '', '', '' ), ZJOB_AJAX::types_of( array( 'Drywall patch', 'TV mount', 'Materials', 'Gone', array( 'x' ) ) ) );
	}
}
