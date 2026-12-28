<?php
/**
 * Route Planner: is a gate code on file, and what a card may say at a private road.
 *
 *   - routeplanner.gate_codes says whether a code is on file and since which month, never the code, a label or a name;
 *   - never the shared device, never Privacy View, only for people who hold Doorhangers or the Route Planner;
 *   - what could not be read is an error, never "none on file";
 *   - a code from an invoice counts only when it is a gate's, and is listed for the administrators only;
 *   - a private road is known by its kind; one to four customers there are "few".
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-hang.php';

final class RoutePlannerGatesTest extends TestCase {

	const STREETS = array( array( 'street_key' => 'sample gate ct', 'zip' => '12345' ), array( 'street_key' => 'quiet way', 'zip' => '12345' ) );

	protected function setUp(): void { ZDZ_Test_Rph::open(); }
	protected function tearDown(): void { ZDZ_Test_Rph::close(); }

	/** The verb as another app asks it, through the registry. */
	private function ask( array $args = array(), int $uid = ZDZ_Test_Rph::ANN ): array {
		ZDZ_Test_Rpl::be( $uid );
		return ZRP_Gates::from_capability( $args + array( 'user_id' => $uid, 'streets' => self::STREETS ) );
	}

	/* ── the verb ─────────────────────────────────────────────────────────────────── */

	public function test_it_says_on_file_and_since_when_and_nothing_else(): void {
		ZDZ_Test_Rph::code( 'sample gate ct', '12345', array( 'days' => 30, 'label' => 'Front gate of the Smith house', 'vault_id' => 9 ) );
		ZDZ_Test_Rph::code( 'sample gate ct', '12345', array( 'days' => 900 ) );
		$r = $this->ask();
		$this->assertSame( array( 'success', 'verb', 'streets', 'old_days' ), array_keys( $r ) );
		$this->assertSame( array( 'street_key' => 'sample gate ct', 'zip' => '12345', 'on_file' => true, 'from' => gmdate( 'Y-m', time() - 30 * 86400 ), 'old' => false ), $r['streets'][0], 'the newest one counts' );
		$this->assertSame( array( 'street_key' => 'quiet way', 'zip' => '12345', 'on_file' => false, 'from' => '', 'old' => false ), $r['streets'][1] );
		$this->assertStringNotContainsString( 'Smith', json_encode( $r ) );
	}

	public function test_a_code_older_than_a_year_may_have_changed(): void {
		ZDZ_Test_Rph::code( 'quiet way', '12345', array( 'days' => 400 ) );
		$this->assertTrue( $this->ask()['streets'][1]['old'] );
	}

	public function test_a_street_with_no_zip_matches_its_codes_under_any(): void {
		ZDZ_Test_Rph::code( 'quiet way', '12346' );
		$this->assertTrue( $this->ask( array( 'streets' => array( array( 'street_key' => 'quiet way', 'zip' => '' ) ) ) )['streets'][0]['on_file'] );
		$this->assertFalse( $this->ask( array( 'streets' => array( array( 'street_key' => 'quiet way', 'zip' => '12345' ) ) ) )['streets'][0]['on_file'], 'a street of that name in another town' );
	}

	public function test_only_a_code_that_opens_a_gate(): void {
		ZDZ_Test_Rph::code( 'sample gate ct', '12345', array( 'kind' => 'garage' ) );
		ZDZ_Test_Rph::code( 'quiet way', '12345', array( 'kind' => 'keypad', 'source' => 'invoice' ) );
		$this->assertSame( array( false, false ), array_column( $this->ask()['streets'], 'on_file' ), 'a keypad on a customer\'s invoice is that house\'s, not the community\'s' );
		ZDZ_Test_Rph::code( 'quiet way', '12345', array( 'kind' => 'gate', 'source' => 'invoice' ) );
		$this->assertTrue( $this->ask()['streets'][1]['on_file'] );
	}

	public function test_who_may_ask(): void {
		$why = function ( array $args, int $uid ) { $r = $this->ask( $args, $uid ); return array( $r['success'], $r['reason'] ?? '' ); };
		$this->assertSame( array( false, 'kiosk' ), $why( array(), ZDZ_Test_Rph::DEVICE ) );
		$this->assertSame( array( false, 'kiosk' ), $why( array( 'is_kiosk' => true ), ZDZ_Test_Rph::OWNER ) );
		$this->assertSame( array( false, 'privacy_view' ), $why( array(), ZDZ_Test_Rph::PV ) );
		$this->assertSame( array( false, 'signed_out' ), $why( array( 'user_id' => 0 ), ZDZ_Test_Rph::ANN ) );
		$GLOBALS['zdz_test_user_roles'][20]                    = array( 'subscriber' );
		$GLOBALS['zdz_test_user_meta'][20]['zdz_denied_apps']  = array( 'doorhangers', 'route-planner' );
		$this->assertSame( array( false, 'no_app' ), $why( array(), 20 ) );
	}

	public function test_a_failed_read_is_an_error_and_never_none_on_file(): void {
		ZDZ_Test_Rph::code( 'sample gate ct', '12345' );
		$GLOBALS['wpdb']->fail = '/FROM wp_zrp_codes/';
		$r = $this->ask();
		$this->assertSame( array( false, 'read_failed' ), array( $r['success'], $r['error'] ) );
		$this->assertArrayNotHasKey( 'streets', $r );
	}

	public function test_what_is_asked_is_bounded_and_cleaned(): void {
		$this->assertSame( 'no_streets', $this->ask( array( 'streets' => 'all' ) )['error'] );
		$this->assertSame( 'too_many', $this->ask( array( 'streets' => array_fill( 0, 51, self::STREETS[0] ) ) )['error'] );
		$this->assertSame( array( 'sample gate ct', '12345' ), ZRP_Gates::clean_street( array( 'street_key' => '  SAMPLE   Gate;Ct ', 'zip' => '12345' ) ) );
		$this->assertNull( ZRP_Gates::clean_street( array( 'street_key' => 'quiet way', 'zip' => '123' ) ) );
		$this->assertNull( ZRP_Gates::clean_street( array( 'street_key' => array( 'x' ) ) ) );
	}

	public function test_doorhangers_reads_it_as_it_is(): void {
		$GLOBALS['zdz_test_user_meta'][ ZDZ_Test_Rph::ANN ]['zdz_allowed_apps'] = array( 'route-planner', 'doorhangers' );
		ZDZ_Test_Rph::code( 'sample gate ct', '12345', array( 'days' => 500 ) );
		$r = ZDH_Gates::status( self::STREETS, ZDZ_Test_Rph::ANN );
		$this->assertTrue( $r['codes'] );
		$this->assertSame( array( array( 'on_file' => true, 'from' => gmdate( 'Y-m', time() - 500 * 86400 ), 'old' => true ), array( 'on_file' => false, 'from' => '', 'old' => false ) ), array_column( $r['streets'], 'code' ) );
		$GLOBALS['wpdb']->fail = '/FROM wp_zrp_codes/';
		$r = ZDH_Gates::status( self::STREETS, ZDZ_Test_Rph::ANN );
		$this->assertSame( array( false, array( null, null ) ), array( $r['codes'], array_column( $r['streets'], 'code' ) ), 'not known is never "none"' );
	}

	public function test_the_registry_knows_it_as_a_plain_read(): void {
		$d = ZRP_Gates::descriptor();
		$this->assertSame( array( 'routeplanner.gate_codes', 'viewer', false, false, false ), array( $d['verb'], $d['tier'], $d['side_effect'], $d['kiosk'], $d['kiosk_bounded'] ) );
	}

	/* ── the plan's houses ────────────────────────────────────────────────────────── */

	/** plan/area for one box, with a private road, a public one and a private entrance that has no houses. */
	private function area( $customers = null, array &$asked = null ) {
		ZDZ_Test_Rph::verbs( array(
			ZRP_Plan::VERB_AREA  => function () {
				$house = function ( $seg, $key, $n ) { return array( 'seg' => $seg, 'street_key' => $key, 'street' => ucwords( $key ), 'number' => (string) $n, 'zip' => '12345', 'lat' => 40.0 + $n / 1e5, 'lng' => -90.0 ); };
				return array( 'success' => true, 'holder' => true, 'houses' => array( $house( 1, 'sample gate ct', 10 ), $house( 2, 'example ln', 20 ) ), 'segments' => array(
					array( 'id' => 1, 'key' => 'sample gate ct', 'kind' => 'private' ), array( 'id' => 2, 'key' => 'example ln', 'kind' => 'local' ), array( 'id' => 3, 'key' => 'entry way', 'kind' => 'private' ) ) );
			},
			ZRP_Plan::VERB_TAGS  => function () { return array( 'success' => true, 'streets' => array(), 'areas' => array() ); },
			ZRP_Plan::VERB_HUNG  => function () { return array( 'success' => true, 'rows' => array() ); },
			ZRP_Plan::VERB_GATED => function ( $args ) use ( $customers ) {
				return null === $customers ? array( 'success' => false, 'error' => 'hub_unavailable', 'message' => 'Asleep.' ) : array( 'success' => true, 'ready' => true, 'streets' => array_map( function ( $s ) use ( $customers ) { return $s + array( 'customers' => $customers ); }, $args['streets'] ) );
			},
		), $asked );
		return ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_area' ), array( 'envelope' => array( 'xmin' => -90.005, 'ymin' => 39.998, 'xmax' => -89.995, 'ymax' => 40.004 ) ) );
	}

	public function test_a_private_road_says_code_on_file_and_how_many_customers(): void {
		ZDZ_Test_Rph::code( 'sample gate ct', '12345' );
		$r = (array) $this->area( 'few', $asked )['gates'];
		$this->assertSame( array( 'sample gate ct|12345', 'entry way|' ), array_keys( $r ), 'private roads only, by their kind' );
		$this->assertSame( array( true, 'few' ), array( $r['sample gate ct|12345']['on_file'], $r['sample gate ct|12345']['customers'] ) );
		$this->assertArrayNotHasKey( 'customers', $r['entry way|'] );
		$gated = array_values( array_filter( $asked, function ( $a ) { return ZRP_Plan::VERB_GATED === $a[0]; } ) );
		$this->assertSame( array( array( 'street_key' => 'sample gate ct', 'zip' => '12345' ) ), $gated[0][1]['streets'], 'a street with no ZIP code is never counted' );
	}

	public function test_a_small_count_is_never_passed_on(): void {
		$this->assertArrayNotHasKey( 'customers', ( (array) $this->area( 3 )['gates'] )['sample gate ct|12345'], 'an exact 3 is not said, whoever sent it' );
		$this->assertSame( 12, ( (array) $this->area( 12 )['gates'] )['sample gate ct|12345']['customers'] );
		$this->assertArrayNotHasKey( 'customers', ( (array) $this->area( null )['gates'] )['sample gate ct|12345'], 'Charts asleep: nothing about customers, and the plan goes on' );
	}

	public function test_codes_that_cannot_be_read_leave_the_gate_unknown(): void {
		$GLOBALS['wpdb']->fail = '/FROM wp_zrp_codes/';
		$this->assertSame( array(), (array) $this->area( 'few' )['gates'], 'the page then says "Gate not known"' );
	}

	/* ── the list on the Codes tab ────────────────────────────────────────────────── */

	public function test_a_code_from_an_invoice_is_listed_for_the_administrators(): void {
		ZDZ_Test_Rph::code( 'quiet way', '12345', array( 'label' => 'Typed at the gate' ) );
		ZDZ_Test_Rph::code( 'quiet way', '12345', array( 'label' => 'From an invoice', 'source' => 'invoice' ) );
		$see = function ( int $uid ) { ZDZ_Test_Rpl::be( $uid ); return array_column( ZDZ_Test_Rph::post( array( 'ZRP_REST', 'codes_list' ) )['codes'], 'label' ); };
		$this->assertSame( array( 'Typed at the gate', 'From an invoice' ), $see( ZDZ_Test_Rph::OWNER ) );
		$this->assertSame( array( 'Typed at the gate' ), $see( ZDZ_Test_Rph::ANN ), 'it is a customer\'s house' );
		$this->assertSame( array( null ), array_column( ZDZ_Test_Rph::post( array( 'ZRP_REST', 'codes_list' ) )['codes'], 'digits' ), 'how long a code is, only an administrator reads' );
	}

	/** Ann walks Quiet Way today. */
	private function ann_walks(): void {
		$today = ( new DateTime( 'now', function_exists( 'zdh_timezone' ) ? zdh_timezone() : wp_timezone() ) )->format( 'Y-m-d' );
		ZDZ_Test_Rph::verbs( array( 'doorhangers.list' => function () use ( $today ) {
			return array( 'success' => true, 'routes' => array( array( 'id' => 5, 'status' => 'planned', 'due_by' => $today, 'zip' => '12345', 'streets' => 'Example Ln / Quiet Way', 'assigned_uid' => ZDZ_Test_Rph::ANN ) ) );
		} ) );
		ZDZ_Test_Rpl::be( ZDZ_Test_Rph::ANN );
	}

	public function test_a_customers_own_alarm_or_lockbox_code_opens_for_no_walker(): void {
		$this->ann_walks();
		$may = function ( string $kind, string $source ) {
			static $vid = 100;
			ZDZ_Test_Rph::code( 'quiet way', '12345', array( 'vault_id' => ++$vid, 'kind' => $kind, 'source' => $source ) );
			return ZRP_Codes::may_open( false, array( 'id' => $vid, 'scope_type' => 'street', 'scope_id' => 'quiet way|12345' ), ZDZ_Test_Rph::ANN );
		};
		$this->assertSame( 'route #5', $may( 'gate', 'invoice' ), 'the way in' );
		foreach ( array( 'alarm', 'lockbox', 'door', 'keypad' ) as $kind ) {
			$this->assertFalse( $may( $kind, 'invoice' ), $kind . ': written on a customer\'s invoice, it is their own house' );
		}
		$this->assertSame( 'route #5', $may( 'keypad', 'typed' ), 'a keypad somebody typed in at the street is the street\'s' );
		$GLOBALS['wpdb']->fail = '/FROM wp_zrp_codes/';
		$this->assertFalse( ZRP_Codes::for_walkers( 101 ), 'a list that cannot be read opens nothing' );
	}

	public function test_a_deleted_code_opens_for_nobody_but_the_administrators(): void {
		$id  = ZDZ_Test_Rph::code( 'quiet way', '12345', array( 'vault_id' => 77, 'source' => 'invoice', 'fp' => str_repeat( 'a', 24 ) ) );
		$row = array( 'id' => 77, 'scope_type' => 'street', 'scope_id' => 'quiet way|12345' );
		$this->ann_walks();
		$this->assertSame( 'route #5', ZRP_Codes::may_open( false, $row, ZDZ_Test_Rph::ANN ), 'its walker, that day' );
		$this->assertFalse( ZRP_Codes::may_open( false, array( 'id' => 78 ) + $row, ZDZ_Test_Rph::ANN ), 'one that was sealed and never filed here' );
		$this->assertFalse( ZRP_Codes::may_open( false, array( 'scope_id' => 'quiet way|12346' ) + $row, ZDZ_Test_Rph::ANN ), 'the street of that name in another town' );
		ZDZ_Test_Rpl::be( ZDZ_Test_Rph::OWNER );
		ZDZ_Test_Rph::post( array( 'ZRP_REST', 'code_delete' ), array( 'id' => $id ) );
		ZDZ_Test_Rpl::be( ZDZ_Test_Rph::ANN );
		$this->assertFalse( ZRP_Codes::may_open( false, $row, ZDZ_Test_Rph::ANN ), 'taken off the list, it opens for no walker' );
		$this->assertSame( array( str_repeat( 'a', 24 ) ), get_option( ZRP_Codes::DELETED_FPS ), 'and it does not come back the next time codes are brought in' );
	}
}
