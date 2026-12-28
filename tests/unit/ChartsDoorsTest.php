<?php
/**
 * What Charts' narrow doors to the hub share, and the locks in front of all of them:
 *
 *   - each door's sealed block names its own caller, its own flag and its own ops, and asks for nothing of the
 *     business's records;
 *   - whether the hub can do what a door asks comes from the feature's own row in its health answer, never from a
 *     version; a yes is kept an hour, a hub without it is left alone an hour, one that did not answer a few minutes, and
 *     a time from the future counts for nothing;
 *   - the store's figures share one five-minute memory of a hub that did not answer;
 *   - a page the hub sealed to this site's key opens here and nowhere else;
 *   - an account in Privacy View has no access to Charts, whatever its role, and a second factor refused by either
 *     check stays refused.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/charts-doors-doubles.php';

final class ChartsDoorsTest extends TestCase {

	protected function setUp(): void { zdz_test_doors_start( new ZDZ_Test_Doors_Hub() ); }
	protected function tearDown(): void { zdz_test_doors_stop(); }

	/* ── the sealed blocks ─────────────────────────────────────────────────────────────────────────── */

	public function test_every_door_asks_for_its_own_ops_and_nothing_of_the_records(): void {
		$doors = array(
			'notes_only'  => array( ZCH_Notes::block(), 'app:znotes', array( 'health', 'note_read' ) ),
			'photos_only' => array( ZCH_Photos::block(), 'app:zprep', array( 'health', 'photo_read' ) ),
			'pv_only'     => array( ZCH_PV::block(), 'app:zdz-privacy-view', array( 'health', 'pv_scrub' ) ),
			'see_only'    => array( ZCH_See::block(), 'app:zml', array( 'health', 'see_read' ) ),
			'gates_only'  => array( ZCH_Gates::block(), 'app:zch-gates', array( 'health', 'gated_customers', 'gates_outbox' ) ),
			'walk_only'   => array( ZCH_Walk::block(), 'app:zch-walk', array( 'health', 'walk_facts' ) ),
		);
		$callers = array();
		foreach ( $doors as $flag => list( $block, $caller, $ops ) ) {
			$this->assertSame( $caller, $block['caller'] );
			$this->assertTrue( $block[ $flag ] );
			$this->assertSame( $ops, $block['ops'] );
			$this->assertSame( array(), $block['scope'], $flag );
			$this->assertSame( array( false, false, false, false, false ), array( $block['money'], $block['by_person'], $block['accounts'], $block['compare'], $block['kiosk'] ), $flag );
			$this->assertSame( array( 'none', 'none', null ), array( $block['line_items'], $block['invoices'], $block['me'] ), $flag );
			$flags = array_filter( array_keys( $block ), function ( $k ) { return '_only' === substr( $k, -5 ); } );
			$this->assertSame( array( $flag ), array_values( $flags ), 'one flag, its own' );
			$callers[] = $caller;
		}
		$this->assertSame( $callers, array_unique( $callers ) );
	}

	/* ── can the hub do it? ────────────────────────────────────────────────────────────────────────── */

	public function test_the_features_own_row_says_whether_the_hub_has_it(): void {
		$say = function ( $data ) { return ZCH_Door::feature( array( 'ok' => true, 'data' => $data ), 'notes' ); };
		$this->assertSame( 'on', $say( array( 'notes' => array( 'mode' => 'on' ) ) ) );
		$this->assertSame( 'on', $say( array( 'notes' => array( 'mode' => 'on', 'model' => 'local-model' ) ) ) );
		$this->assertSame( 'old', $say( array( 'notes' => array( 'mode' => 'on', 'model' => '' ) ) ), 'switched on, with no model set up' );
		$this->assertSame( 'old', $say( array( 'notes' => array( 'mode' => 'off' ) ) ) );
		$this->assertSame( 'old', $say( array( 'hub_version' => '99.0.0' ) ), 'a version alone is no answer' );
		$this->assertSame( 'old', $say( array( 'photos' => array( 'mode' => 'on' ) ) ), 'another feature\'s row' );
		$this->assertSame( 'old', ZCH_Door::feature( zdz_test_doors_error( 'forbidden' ), 'notes' ), 'it does not know the block' );
		$this->assertSame( 'old', ZCH_Door::feature( zdz_test_doors_error( 'bad_request' ), 'notes' ) );
		$this->assertSame( 'busy', ZCH_Door::feature( zdz_test_doors_error( 'rate_limited' ), 'notes' ) );
		$this->assertSame( 'asleep', ZCH_Door::feature( zdz_test_doors_error( 'hub_unavailable' ), 'notes' ) );
		$this->assertSame( 'asleep', ZCH_Door::feature( zdz_test_doors_error( 'internal' ), 'notes' ) );
		$this->assertSame( 'asleep', ZCH_Door::feature( null, 'notes' ) );
	}

	public function test_a_yes_is_kept_an_hour_and_a_no_is_remembered(): void {
		$hub = new ZDZ_Test_Doors_Hub( null, array( 'notes' => array( 'mode' => 'on' ) ) );
		$ask = function () use ( $hub ) { return ZCH_Door::ready( $hub, 'notes', 'notes', ZCH_Notes::block(), 'wp_1', 6 ); };
		$this->assertNull( $ask() );
		$this->assertNull( $ask() );
		$this->assertCount( 1, $hub->asked, 'the yes is kept' );
		$this->assertSame( ZCH_Notes::block(), $hub->asked[0]['body']['access'] );
		$this->assertSame( 6, $hub->asked[0]['timeout'] );
		$GLOBALS['zdz_test_options']['zch_notes_ready'] = time() - 3601;
		$ask();
		$this->assertCount( 2, $hub->asked, '... for an hour' );

		$GLOBALS['zdz_test_options'] = array();
		$hub->health                 = zdz_test_doors_error( 'hub_unavailable' );
		$this->assertSame( 'asleep', $ask() );
		$this->assertArrayHasKey( 'zch_notes_fail', $GLOBALS['zdz_test_options'] );
		$this->assertArrayNotHasKey( 'zch_notes_off', $GLOBALS['zdz_test_options'], 'no answer is never an hour\'s rest' );

		$GLOBALS['zdz_test_options'] = array();
		$hub->health                 = array( 'ok' => true, 'data' => array() );
		$this->assertSame( 'old', $ask() );
		$this->assertSame( array( 'zch_notes_off' ), array_keys( $GLOBALS['zdz_test_options'] ) );

		$GLOBALS['zdz_test_options'] = array();
		$hub->health                 = zdz_test_doors_error( 'rate_limited' );
		$this->assertSame( 'busy', $ask() );
		$this->assertSame( array(), $GLOBALS['zdz_test_options'], 'a busy hub: nothing is remembered' );
	}

	public function test_a_time_from_the_future_counts_for_nothing(): void {
		$GLOBALS['zdz_test_options'] = array( 'a' => time() + 3600, 'b' => time() - 10, 'c' => time() - 400, 'zch_last_fail' => time() + 3600 );
		$this->assertFalse( ZCH_Door::resting( 'a', 300 ) );
		$this->assertTrue( ZCH_Door::resting( 'b', 300 ) );
		$this->assertFalse( ZCH_Door::resting( 'c', 300 ) );
		$this->assertFalse( ZCH_Door::resting( 'none', 300 ) );
		$this->assertFalse( ZCH_Hub_Client::backed_off() );
	}

	/* ── the client ────────────────────────────────────────────────────────────────────────────────── */

	public function test_one_memory_of_a_hub_that_did_not_answer(): void {
		$this->assertSame( 300, ZCH_Hub_Client::BACKOFF_S );
		$this->assertFalse( ZCH_Hub_Client::backed_off() );
		ZCH_Hub_Client::failed();
		$this->assertTrue( ZCH_Hub_Client::backed_off() );
		ZCH_Hub_Client::answered();
		$this->assertFalse( ZCH_Hub_Client::backed_off() );
		$GLOBALS['zdz_test_options']['zch_last_fail'] = time() - 299;
		$this->assertTrue( ZCH_Hub_Client::backed_off() );
		$GLOBALS['zdz_test_options']['zch_last_fail'] = time() - 300;
		$this->assertFalse( ZCH_Hub_Client::backed_off() );
	}

	public function test_a_note_and_a_question_are_given_longer(): void {
		$this->assertSame( 20, ZCH_Hub_Client::WAIT );
		$this->assertSame( 60, ZCH_Hub_Client::WAITS['ask'] );
		$this->assertGreaterThanOrEqual( 28, ZCH_Hub_Client::WAITS['note_read'], 'the hub gives itself 25 seconds for a note' );
	}

	public function test_a_page_sealed_to_this_site_opens_here_and_nowhere_else(): void {
		list( $sk, $pk )     = ZCH_Envelope::keygen();
		list( , $hub_pk )    = ZCH_Envelope::keygen();
		list( $other, $opk ) = ZCH_Envelope::keygen();
		$mine                = new ZCH_Hub_Client( 'https://charts.example.com/v1/rpc', $sk, $hub_pk );
		$box                 = ZCH_Envelope::b64e( sodium_crypto_box_seal( 'a page', ZCH_Envelope::b64d( $pk ) ) );
		$this->assertSame( 'a page', $mine->open_sealed( $box ) );
		$this->assertNull( ( new ZCH_Hub_Client( 'https://charts.example.com/v1/rpc', $other, $hub_pk ) )->open_sealed( $box ), 'another key' );
		$this->assertNull( $mine->open_sealed( ZCH_Envelope::b64e( sodium_crypto_box_seal( 'a page', ZCH_Envelope::b64d( $opk ) ) ) ) );
		$this->assertNull( $mine->open_sealed( substr( $box, 0, -6 ) . 'AAAAAA' ), 'changed on the way' );
		foreach ( array( '', 'AAAA', '@@', null ) as $bad ) {
			$this->assertNull( $mine->open_sealed( $bad ) );
		}
	}

	/* ── who may use Charts ────────────────────────────────────────────────────────────────────────── */

	public function test_an_account_in_privacy_view_has_nothing_here_whatever_its_role(): void {
		$GLOBALS['zdz_test_filters']['zch_role_defaults'] = function ( $d ) { $d['zdz_owner'] = array_fill_keys( ZCH_Access::KEYS, 'allow' ); return $d; };
		$this->assertTrue( ZCH_Access::privacy_view( 3 ) );
		$this->assertSame( array_fill_keys( ZCH_Access::KEYS, 'deny' ), ZCH_Access::resolve( 3 ) );
		$this->assertFalse( ZCH_Access::allowed( 3 ) );
		$this->assertSame( array( 'health' ), ZCH_Access::block( 3 )['ops'] );
		$this->assertSame( 'none', ZCH_Access::invoice_breadth( 3 ) );
		$this->assertSame( array( 'media' ), ZCH_Access::extra_allowed( array( 'media' ), 3 ), 'no tile' );
		$this->assertSame( 'allow', ZCH_Access::by_role( 3 )['charts_company'], 'its role\'s own settings are still there to read' );
		unset( $GLOBALS['zdz_test_user_meta'][3]['zdz_privacy_view'] );
		ZCH_Access::flush();
		$this->assertTrue( ZCH_Access::allowed( 3 ), 'the same person, out of Privacy View' );
		$this->assertFalse( ZCH_Access::privacy_view( 0 ) );
	}

	public function test_a_no_from_either_second_factor_check_stands(): void {
		$GLOBALS['zdz_test_filters']['zch_role_defaults'] = function ( $d ) { $d['administrator'] = array_fill_keys( ZCH_Access::KEYS, 'allow' ); return $d; };
		$this->assertTrue( ZCH_Access::allowed( 1 ) );
		$yes = function () { return true; };
		$no  = function () { return false; };
		foreach ( array( array( $no, $yes ), array( $yes, $no ), array( $no, $no ) ) as list( $first, $second ) ) {
			$GLOBALS['zdz_test_filters']['zch_user_has_2fa']        = $first;
			$GLOBALS['zdz_test_filters']['zdz_charts_user_has_2fa'] = $second;
			$this->assertFalse( ZCH_Access::allowed( 1 ) );
		}
		$GLOBALS['zdz_test_filters']['zch_user_has_2fa']        = $yes;
		$GLOBALS['zdz_test_filters']['zdz_charts_user_has_2fa'] = $yes;
		$this->assertTrue( ZCH_Access::allowed( 1 ) );
	}
}
