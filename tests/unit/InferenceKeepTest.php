<?php
/**
 * How long a day read from the paperwork stays (Zdz_Inference): exactly as long as the paper says it, the invoice over
 * the estimate, and never past a reading that stands still.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron() { return ! empty( $GLOBALS['zdz_test_doing_cron'] ); }
}

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-inference.php';

final class InferenceKeepTest extends TestCase {

	/** @var array key => documents, or null for "cannot be read" */
	private $docs = array();

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array(
			'zdz_inference_parser'    => static function () {
				return array( 'day' => static function ( $doc ) { return array( 'date' => $doc['day'], 'basis' => $doc['basis'] ?? '', 'assignee' => $doc['who'] ?? '' ); } );
			},
			'zdz_inference_sources'   => function () {
				$read = function ( string $key ): callable {
					return function () use ( $key ) {
						if ( null === $this->docs[ $key ] ) {
							throw new RuntimeException( 'no answer' );
						}
						return $this->docs[ $key ];
					};
				};
				$id = static function ( $d ) { return (string) $d['id']; };
				return array(
					array( 'key' => 'estimate', 'parser' => 'day', 'reader' => $read( 'estimate' ), 'id_of' => $id, 'number_of' => static function ( $d ) { return $d['num'] ?? ''; } ),
					array( 'key' => 'invoice', 'parser' => 'day', 'reader' => $read( 'invoice' ), 'id_of' => $id, 'answers_for' => static function ( $d ) { return isset( $d['from'] ) ? array( 'estimate:' . $d['from'] ) : array(); } ),
				);
			},
		);
		$GLOBALS['zdz_test_doing_cron'] = true;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_doing_cron'], $GLOBALS['zdz_test_user_meta'] );
	}

	private function run_with( ?array $estimates, ?array $invoices ): void {
		$this->docs = array( 'estimate' => $estimates, 'invoice' => $invoices );
		$log        = ini_set( 'error_log', '/dev/null' );
		Zdz_Inference::cron_tick();
		ini_set( 'error_log', (string) $log );
	}

	private static function day( string $ref ): string {
		list( $scope, $id ) = explode( ':', $ref );
		return Zdz_Inference::infer( array( 'scope' => $scope, 'id' => $id ) )['date'];
	}

	public function test_a_day_taken_off_the_paper_is_gone(): void {
		$this->run_with( array( array( 'id' => 5, 'num' => '0001001', 'day' => '2027-01-06' ), array( 'id' => 6, 'day' => '2027-01-07' ) ), array() );
		$this->assertSame( array( '2027-01-06', '2027-01-07' ), array( self::day( 'estimate:5' ), self::day( 'estimate:6' ) ) );
		$this->assertSame( '2027-01-06', Zdz_Inference::for_estimate( '1001' )['date'], 'its number finds it too, with or without zeros' );
		$this->assertSame( array( 'estimate:5' ), Zdz_Inference::known( array( 'estimate:5', 'estimate:9' ) ) );
		$this->assertSame( array( 'ok', 2, 2 ), array_values( array_intersect_key( Zdz_Inference::last_run(), array_flip( array( 'status', 'read', 'hints' ) ) ) ) );
		$this->run_with( array( array( 'id' => 5, 'num' => '0001001', 'day' => '' ), array( 'id' => 6, 'day' => '2027-01-08' ) ), array() );
		$this->assertSame( array( '', '2027-01-08' ), array( self::day( 'estimate:5' ), self::day( 'estimate:6' ) ) );
		$this->assertSame( array( 'estimate:6' ), array_keys( $GLOBALS['zdz_test_options'][ Zdz_Inference::INDEX_OPTION ] ) );
	}

	public function test_the_invoice_wins_and_its_failure_takes_nothing_away(): void {
		$est = array( array( 'id' => 5, 'day' => '2027-01-06' ) );
		$this->run_with( $est, array( array( 'id' => 70, 'from' => 5, 'day' => '2027-02-01', 'basis' => 'Inv #111' ) ) );
		$this->assertSame( '2027-02-01', self::day( 'estimate:5' ) );
		$this->run_with( $est, null );
		$this->assertSame( array( '2027-02-01', '2027-02-01' ), array( self::day( 'estimate:5' ), self::day( 'invoice:70' ) ), 'invoices that cannot be read: the estimate\'s older day does not come back' );
		$this->assertSame( 'part', Zdz_Inference::last_run()['status'] );
		$this->run_with( $est, array() );
		$this->assertSame( array( '2027-01-06', '' ), array( self::day( 'estimate:5' ), self::day( 'invoice:70' ) ), 'the invoice is gone: the estimate\'s own day again' );
		$this->run_with( null, array( array( 'id' => 70, 'from' => 5, 'day' => '2027-02-02' ) ) );
		$this->assertSame( '2027-02-02', self::day( 'estimate:5' ), 'and estimates that cannot be read stand in no invoice\'s way' );
	}

	public function test_nothing_read_for_six_hours_is_not_given_out(): void {
		$this->run_with( array( array( 'id' => 5, 'day' => '2027-01-06' ) ), array() );
		$key = 'zdz_infer_' . md5( 'estimate:5' );
		$GLOBALS['zdz_test_options'][ $key ]['cached_at'] = time() - Zdz_Inference::HINT_MAX_AGE - 5;
		$e = Zdz_Inference::for_estimate( '5' );
		$this->assertSame( array( '', 0 ), array( $e['date'], $e['cached_at'] ) );
	}

	public function test_switched_off_everything_found_goes_and_nothing_is_read(): void {
		$this->run_with( array( array( 'id' => 5, 'day' => '2027-01-06' ) ), array() );
		unset( $GLOBALS['zdz_test_filters']['zdz_inference_parser'] );
		$this->docs = array( 'estimate' => null, 'invoice' => null );
		$GLOBALS['zdz_test_doing_cron'] = false;
		Zdz_Inference::run_now(); // an administrator's own press, outside cron
		$this->assertSame( array(), array_filter( array_keys( $GLOBALS['zdz_test_options'] ), static function ( $k ) { return 0 === strpos( $k, 'zdz_infer_' ) && ! in_array( $k, array( Zdz_Inference::INDEX_OPTION, Zdz_Inference::LAST_OPTION ), true ); } ) );
		$this->assertSame( array(), $GLOBALS['zdz_test_options'][ Zdz_Inference::INDEX_OPTION ] );
	}

	public function test_what_the_crm_says_stands_beside_the_day_and_never_changes_it(): void {
		$e = array( 'date' => '2027-01-06', 'crm_date' => '2027-01-08', 'crm_name' => 'Casey Sampleton', 'crm_owner' => 'Alex' );
		$this->assertSame( array( 'name' => 'Casey Sampleton', 'owner' => 'Alex', 'date' => '2027-01-08', 'agrees' => 'no' ), Zdz_Inference::crm_beside( $e ) );
		$this->assertSame( 'yes', Zdz_Inference::crm_beside( array( 'crm_date' => '2027-01-06' ) + $e )['agrees'] );
		$this->assertSame( array( 'name' => '', 'owner' => '', 'date' => '', 'agrees' => '' ), Zdz_Inference::crm_beside( array( 'date' => '2027-01-06' ) ) );
	}

	public function test_a_lead_is_read_once_in_a_while_and_only_a_known_one(): void {
		$asked = array();
		$GLOBALS['zdz_test_filters']['zdz_infer_lead_map'] = static function ( $map, $refs ) use ( &$asked ) {
			$asked = $refs;
			return array( 'estimate:5' => 900 );
		};
		$old = array( 'crm_lead_id' => 900, 'crm_at' => time() - 60, 'crm_name' => 'Casey Sampleton', 'crm_owner' => '', 'crm_date' => '' );
		$GLOBALS['zdz_test_options'][ 'zdz_infer_' . md5( 'estimate:5' ) ] = array( 'date' => '2027-01-05', 'source' => 'estimate' ) + $old;
		$this->run_with( array( array( 'id' => 5, 'day' => '2027-01-06' ) ), array() );
		$e = Zdz_Inference::for_estimate( '5' );
		$this->assertSame( array( 'estimate:5' ), $asked );
		$this->assertSame( array( '2027-01-06', 'Casey Sampleton', 900 ), array( $e['date'], $e['crm_name'], $e['crm_lead_id'] ), 'what is known of a lead is used again' );
	}
}
