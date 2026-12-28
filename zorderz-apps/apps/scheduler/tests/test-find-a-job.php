<?php
/**
 * Schedule: "which job?", the search behind the week board's Book button.
 *
 *   - without the Projects app there is nothing to search, and the answer says so;
 *   - with it, only the Projects it lists for this person are matched: by their code, by the customer's name or
 *     business, or by the address;
 *   - a Project's id is text and comes back exactly as it was;
 *   - a Project that already has its visit says which appointment that is;
 *   - fewer than two characters is not a search, and at most twelve Projects are given.
 *
 * Runs in its own process, with a small stand-in for the Projects app.
 * Run: php zorderz-apps/apps/scheduler/tests/test-find-a-job.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;   // a test, not a page
}
error_reporting( E_ALL & ~E_DEPRECATED );
$root = dirname( __DIR__, 4 );
require $root . '/tests/bootstrap-unit.php';

defined( 'ZDZ_REST_NS' ) || define( 'ZDZ_REST_NS', 'zorderz/v1' );
if ( ! function_exists( 'register_activation_hook' ) ) {
	function register_activation_hook( ...$a ) { return true; }
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( ...$a ) { return true; }
}
require $root . '/zorderz-apps/apps/scheduler/app.php';
foreach ( array( 'visits', 'booking' ) as $f ) {
	require_once $root . '/zorderz-apps/apps/scheduler/includes/class-zsch-' . $f . '.php';
}

const ALEX  = 1;
const SAM   = 3;
const ONE   = '01J8ZQ4T7M0000000000000001';
const TWO   = '01J8ZQ4T7M0000000000000002';
const THREE = '01J8ZQ4T7M0000000000000003';

$pass = 0;
$fail = 0;
function ok( bool $c, string $m ): void {
	global $pass, $fail;
	if ( $c ) {
		$pass++;
		echo "  ok   $m\n";
	} else {
		$fail++;
		echo "  FAIL $m\n";
	}
}
function ids( array $res ): array {
	return array_column( $res['results'], 'id' );
}

echo "Without the Projects app\n";
ok( array( 'success' => true, 'available' => false, 'results' => array() ) === ZSCH_Booking::find_projects( ALEX, 'sample' ), 'there is nothing to search, and the answer says so' );

if ( true ) {   // declared here, so the check above ran without them
	/** The Projects app, as far as the search asks it. */
	class Zjob_Project {
		public static $reads = 0;
		public static $extra = 0;
		public static function list_for( int $viewer, array $args = array() ): array {
			$all = array(
				array( 'id' => ONE, 'human_code' => 'P-1001' ),
				array( 'id' => TWO, 'human_code' => 'P-1002' ),
				array( 'id' => THREE, 'human_code' => 'P-1003' ),
			);
			for ( $i = 0; $i < self::$extra; $i++ ) {
				$all[] = array( 'id' => sprintf( '01J8ZQ4T7M00000000000001%02d', $i ), 'human_code' => 'P-2' );
			}
			return SAM === $viewer ? array( $all[1] ) : $all;   // Sam is on one of them
		}
		public static function jobs_for( string $project_id ): array {
			self::$reads++;
			$jobs = array(
				ONE   => array( array( 'customer_name' => 'Casey Example', 'customer_address' => '12 Sample Street, Springfield' ) ),
				TWO   => array( array( 'customer_name' => 'Morgan Example', 'customer_address' => '34 Sample Street, Northtown' ) ),
				THREE => array(
					array( 'customer_name' => 'Devin Example', 'customer_address' => '56 Main Street, Sampletown' ),
					array( 'customer_name' => 'Devin Example', 'customer_business' => 'Example Co', 'customer_address' => '78 Main Street, Sampletown' ),
				),
			);
			return $jobs[ $project_id ] ?? array();
		}
	}
	class Zjob_Appointment_Link {
		public static function appointments_for( array $project_ids ): array {
			return in_array( TWO, $project_ids, true ) ? array( TWO => 111 ) : array();
		}
	}
}

echo "With it\n";
$r = ZSCH_Booking::find_projects( ALEX, 'casey' );
ok( true === $r['available'] && array( ONE ) === ids( $r ), 'a customer is found by name, whatever the case' );
ok( array( 'id' => ONE, 'code' => 'P-1001', 'name' => 'Casey Example', 'address' => '12 Sample Street, Springfield', 'appointment_id' => 0 ) === $r['results'][0], 'with the code, the name and the address, and the id as text' );
ok( array( ONE, TWO ) === ids( ZSCH_Booking::find_projects( ALEX, 'Sample Street' ) ), 'a street finds every job on it' );
ok( array( THREE ) === ids( ZSCH_Booking::find_projects( ALEX, 'P-1003' ) ), 'a code finds its Project' );
$r = ZSCH_Booking::find_projects( ALEX, 'example co' );
ok( array( THREE ) === ids( $r ) && '78 Main Street, Sampletown' === $r['results'][0]['address'], 'a business finds the job that carries it, with that job\'s address' );
ok( 111 === ZSCH_Booking::find_projects( ALEX, 'morgan' )['results'][0]['appointment_id'], 'a job that has its visit says which one it is' );
ok( array() === ids( ZSCH_Booking::find_projects( SAM, 'casey' ) ) && array( TWO ) === ids( ZSCH_Booking::find_projects( SAM, 'sample' ) ), 'nobody is told of a Project the Projects app does not list for them' );
ok( array() === ids( ZSCH_Booking::find_projects( ALEX, 'c' ) ) && array() === ids( ZSCH_Booking::find_projects( ALEX, '  ' ) ) && array() === ids( ZSCH_Booking::find_projects( ALEX, array( 'casey' ) ) ), 'one character, spaces or a list is not a search' );
ok( array() === ids( ZSCH_Booking::find_projects( 0, 'casey' ) ), 'and nobody signed in finds nothing' );

Zjob_Project::$extra = 150;
Zjob_Project::$reads = 0;
ok( array() === ids( ZSCH_Booking::find_projects( ALEX, 'no such words' ) ) && Zjob_Project::$reads <= ZSCH_Booking::SEARCH_READS, 'a long list is read only so far' );
ok( 12 === count( ids( ZSCH_Booking::find_projects( ALEX, 'P-2' ) ) ), 'and at most twelve are given' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
