<?php
/**
 * The totals door of Charts (ZCH_Agg), the one door an account in Privacy View has:
 *
 *   - open only to such an account, only while an administrator has switched it on, at the level "aggregate", with Charts
 *     on its role, its session past its passkey, and a hub that says the level is on;
 *   - each of the four requests by POST with exactly its own fields; every refusal the same sentence, one audit line, and
 *     the hub not asked;
 *   - the sealed block carries totals only, dollars only with both rights to them;
 *   - the assistant asks through the same door, only from inside the request that sent the message, only with the
 *     account's own sign-in cookie, only while its chat is switched to totals;
 *   - every other request, page and route of Charts' is closed to the account, and the owner's are untouched;
 *   - its card is its own, never Charts' widget.
 *
 * Invented data; the platform's Privacy View and passkey classes are stand-ins.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/charts-doors-doubles.php';
require_once __DIR__ . '/ChartsTotalsShapeTest.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/interface-zdz-app.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/charts/includes/class-zch-app.php';

if ( ! class_exists( 'ZDZ_Test_Doors_Level' ) ) {
	/** Privacy View's say: the account's level and its chat's switch. An exception instance is thrown. */
	final class ZDZ_Test_Doors_Level {
		public static $level = 'aggregate';
		public static $chat  = true;
		public static function level( $uid ) { if ( self::$level instanceof Exception ) { throw self::$level; } return 3 === (int) $uid ? self::$level : ''; }
		public static function chat_aggregate( $uid ) { if ( self::$chat instanceof Exception ) { throw self::$chat; } return self::$chat; }
	}
	/** The passkey check: has this session passed, and which of the account's cookies does the request carry? */
	final class ZDZ_Test_Doors_Key {
		public static $passed = true;
		public static $tokens = array( 'a-session' );
		public static function charts_2fa( $has, $uid = 0 ) { if ( self::$passed instanceof Exception ) { throw self::$passed; } return self::$passed; }
		public static function request_tokens( $uid ) { if ( self::$tokens instanceof Exception ) { throw self::$tokens; } return self::$tokens; }
	}
	final class ZDZ_Test_Doors_Route {
		private $route;
		public function __construct( string $route ) { $this->route = $route; }
		public function get_route() { return $this->route; }
	}
}

final class ChartsTotalsDoorTest extends TestCase {

	const ACCOUNT = 3;
	const REFUSAL = 'Not available at this access level';

	/** @var ZDZ_Test_Doors_Hub */
	private $hub;
	private $sent = array();

	protected function setUp(): void {
		$this->hub = new ZDZ_Test_Doors_Hub( array( $this, 'answer' ), array( 'agg' => array( 'mode' => 'on', 'min_customers' => 5, 'reader' => true ) ) );
		zdz_test_doors_start( $this->hub );
		ZDZ_Test_Doors_Level::$level = 'aggregate';
		ZDZ_Test_Doors_Level::$chat  = true;
		ZDZ_Test_Doors_Key::$passed  = true;
		ZDZ_Test_Doors_Key::$tokens  = array( 'a-session' );
		$GLOBALS['zdz_test_filters'] = array(
			'zch_role_defaults'       => function ( $d ) { $d['zdz_owner'] = array_fill_keys( ZCH_Access::KEYS, 'allow' ); $d['administrator'] = $d['zdz_owner']; return $d; },
			'zdz_charts_user_has_2fa' => array( 'ZDZ_Test_Doors_Key', 'charts_2fa' ),
			'wp_doing_ajax'           => function () { return true; },
		);
		$GLOBALS['zdz_test_current_user'] = self::ACCOUNT;
		ZCH_Store::$settings              = array( 'pv_totals' => true );
		self::door( 'privacy', 'ZDZ_Test_Doors_Level' );
		self::door( 'passkey', 'ZDZ_Test_Doors_Key' );
		self::door( 'nonce', function ( $nonce, $action ) { return 'good' === $nonce && 'zch_pv' === $action ? 1 : false; } );
		self::door( 'body', null );
		self::door( 'end', function ( $status, $body ) { $this->sent[] = array( $status, $body ); } );
		$this->sent = array();
		$this->post( 'zch_pv_ask', array( 'question' => 'x' ) );
	}

	protected function tearDown(): void {
		self::door( 'privacy', 'ZDZ_Privacy_View' );
		self::door( 'passkey', 'ZDZ_Passkey' );
		self::door( 'nonce', 'wp_verify_nonce' );
		self::door( 'body', null );
		self::door( 'end', null );
		$_POST = $_GET = $_REQUEST = $_FILES = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['QUERY_STRING'] );
		zdz_test_doors_stop();
	}

	private static function door( string $name, $value ): void {
		$p = new ReflectionProperty( 'ZCH_Agg', $name );
		$p->setAccessible( true );
		$p->setValue( null, $value );
	}

	public function answer( string $op, array $body ): array {
		return array( 'ok' => true, 'data' => 'vocab' === $op ? ChartsTotalsShapeTest::lists() : ChartsTotalsShapeTest::reply() );
	}

	/** This request, as WordPress has it. */
	private function post( string $action, array $fields = array(), array $change = array() ): void {
		$_POST                     = $change + $fields + array( 'action' => $action, 'nonce' => 'good' );
		$_REQUEST                  = $_POST;
		$_GET                      = array();
		$_FILES                    = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['QUERY_STRING']   = '';
	}
	/** Send it, and read what came back: [ status, body ]. */
	private function send( string $action, array $fields = array() ): array {
		$this->post( $action, $fields );
		ZCH_Agg::handle();
		return array_pop( $this->sent );
	}
	private function audit(): array {
		return array_map( function ( $r ) { return array( $r[1]['op'], (bool) $r[1]['ok'], $r[1]['code'], $r[1]['question'] ); }, $GLOBALS['wpdb']->rows );
	}
	private function refused( string $why, array $got, string $op = 'agg_ask' ): void {
		$this->assertSame( 403, $got[0], $why );
		$this->assertSame( array( 'code' => $why, 'message' => 'nonce' === $why ? 'The page is out of date. Reload it.' : self::REFUSAL ), $got[1] );
		$lines = $this->audit();
		$this->assertSame( array( $op, false, 'refused_' . $why ), array_slice( end( $lines ), 0, 3 ) );
	}
	private function fresh(): void { $GLOBALS['wpdb']->rows = array(); $this->hub->calls = array(); $this->hub->asked = array(); }

	/* ── who ───────────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_door_is_open_to_the_account_and_to_nobody_else(): void {
		$this->assertSame( '', ZCH_Agg::why_closed( self::ACCOUNT ) );
		$this->assertTrue( ZCH_Agg::pv_open( self::ACCOUNT ) );
		$this->assertTrue( ZCH_Agg::pv_open() );
		foreach ( array( 1, 2, 5, 0, 99 ) as $uid ) {
			$this->assertSame( 'account', ZCH_Agg::why_closed( $uid ), 'an owner has Charts itself' );
			$GLOBALS['zdz_test_current_user'] = $uid;
			$this->assertFalse( ZCH_Agg::pv_open( $uid ) );
			$this->assertFalse( ZCH_Agg::pv_open( self::ACCOUNT ), 'asked about the account from somebody else\'s page' );
		}
		$this->assertCount( 1, $this->hub->asked, 'and the hub is not asked on that page' );
	}

	public function test_every_condition_closes_it(): void {
		$cases = array(
			'switch'  => array( function () { ZCH_Store::$settings = array(); }, function () { ZCH_Store::$settings = array( 'pv_totals' => '' ); } ),
			'level'   => array(
				function () { ZDZ_Test_Doors_Level::$level = ''; }, function () { ZDZ_Test_Doors_Level::$level = 'Aggregate'; }, function () { ZDZ_Test_Doors_Level::$level = true; },
				function () { ZDZ_Test_Doors_Level::$level = new Exception( 'x' ); }, function () { self::door( 'privacy', 'ZDZ_Test_No_Such_Class' ); },
			),
			'access'  => array( function () { $GLOBALS['zdz_test_user_meta'][3]['zch_permissions'] = array( 'charts_access' => 'deny' ); }, function () { $GLOBALS['zdz_test_user_roles'][3] = array( 'zdz_general' ); } ),
			'passkey' => array(
				function () { ZDZ_Test_Doors_Key::$passed = false; }, function () { ZDZ_Test_Doors_Key::$passed = 1; }, function () { ZDZ_Test_Doors_Key::$passed = new Exception( 'x' ); }, function () { self::door( 'passkey', 'ZDZ_Test_No_Such_Class' ); },
				function () { unset( $GLOBALS['zdz_test_filters']['zdz_charts_user_has_2fa'] ); }, function () { $GLOBALS['zdz_test_filters']['zdz_charts_user_has_2fa'] = function () { return false; }; }, function () { $GLOBALS['zdz_test_filters']['zch_user_has_2fa'] = function () { return false; }; },
			),
		);
		foreach ( $cases as $why => $changes ) {
			foreach ( $changes as $i => $change ) {
				$this->setUp();
				$change();
				$this->assertSame( $why, ZCH_Agg::why_closed( self::ACCOUNT ), $why . ' ' . $i );
				$this->assertFalse( ZCH_Agg::pv_open( self::ACCOUNT ) );
				$this->refused( $why, $this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) ), 'agg_run' );
				$this->assertSame( 0, $this->hub->spoken(), 'not even how it is' );
			}
		}
	}

	public function test_a_filter_added_later_cannot_say_yes_where_the_platform_said_no(): void {
		$GLOBALS['zdz_test_filters']['zdz_charts_user_has_2fa'] = function () { return true; };
		$this->assertSame( '', ZCH_Agg::why_closed( self::ACCOUNT ) );
		ZDZ_Test_Doors_Key::$passed = false;
		$this->assertSame( 'passkey', ZCH_Agg::why_closed( self::ACCOUNT ), 'the platform\'s own check is asked directly' );
	}

	public function test_off_until_an_administrator_turns_it_on(): void {
		ZCH_Store::$settings = null;
		$this->assertFalse( ZCH_Store::settings()['pv_totals'] );
		$this->assertFalse( ZCH_Agg::switched_on() );
	}

	/* ── the sealed block ──────────────────────────────────────────────────────────────────────────── */

	public function test_the_block_is_totals_only_and_dollars_need_both_rights(): void {
		$b = ZCH_Agg::block( self::ACCOUNT );
		$this->assertSame( array( 'app:zch-agg', true, array( 'health', 'vocab', 'ask', 'run_v2' ), array(), true ), array( $b['caller'], $b['agg_only'], $b['ops'], $b['scope'], $b['money'] ) );
		$this->assertSame( array( false, 'none', false, false, 'none', null, false ), array( $b['by_person'], $b['line_items'], $b['kiosk'], $b['accounts'], $b['invoices'], $b['me'], $b['compare'] ) );
		$this->assertSame( array( array( 'health' ), false ), array( ZCH_Agg::block( self::ACCOUNT, true )['ops'], ZCH_Agg::block( self::ACCOUNT, true )['money'] ) );
		foreach ( array( 'charts_money', 'charts_company' ) as $right ) {
			$GLOBALS['zdz_test_user_meta'][3]['zch_permissions'] = array( $right => 'deny' );
			$this->assertFalse( ZCH_Agg::block( self::ACCOUNT )['money'], $right );
			$this->refused( 'spec', $this->send( 'zch_pv_run', array( 'spec' => '{"measure":"revenue"}' ) ), 'agg_run' );
			$this->assertSame( 'ok', $this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) )[1]['status'], 'counts as ever' );
		}
		$GLOBALS['zdz_test_user_meta'][3]['zch_permissions'] = array( 'charts_ask' => 'deny' );
		$this->assertSame( array( 'health', 'vocab', 'run_v2' ), ZCH_Agg::block( self::ACCOUNT )['ops'] );
		$this->refused( 'ask', $this->send( 'zch_pv_ask', array( 'question' => 'Jobs in 2025' ) ) );
		$this->assertFalse( $this->send( 'zch_pv_health' )[1]['ask'] );
	}

	/* ── the four requests ─────────────────────────────────────────────────────────────────────────── */

	public function test_a_question_and_its_answer(): void {
		$r = $this->send( 'zch_pv_ask', array( 'question' => " How many jobs\n in 2025? " ) );
		$this->assertSame( array( 200, 'ok', array( 'value' => 65 ) ), array( $r[0], $r[1]['status'], $r[1]['total'] ) );
		$call = $this->hub->calls[0];
		$this->assertSame( array( 'ask', 'wp_3', wp_date( 'Y-m-d' ), 20 ), array( $call['op'], $call['user'], $call['today'], $call['timeout'] ) );
		$this->assertSame( array( 'question' => 'How many jobs in 2025?', 'access' => ZCH_Agg::block( self::ACCOUNT ) ), $call['body'] );
		$this->assertSame( array( 'vocab', 5 ), array( $this->hub->calls[1]['op'], $this->hub->calls[1]['timeout'] ), 'the lists, for the labels of this reply, with a short wait' );
		$this->assertSame( array( array( 'agg_ask', true, null, 'How many jobs in 2025?' ), array( 'agg_vocab', true, null, null ) ), $this->audit() );
		$row = $GLOBALS['wpdb']->rows[0][1];
		$this->assertSame( array( 'app:zch-agg', 2, 4 ), array( $row['caller'], $row['rows_out'], $row['ms'] ) );
		$this->assertStringNotContainsString( 'Northtown', zdz_test_doors_audit(), 'never a result' );
		$this->send( 'zch_pv_ask', array( 'question' => 'Jobs in 2025' ) );
		$this->assertCount( 3, $this->hub->calls, 'the lists are kept' );
	}

	public function test_a_spec_is_rebuilt_before_it_is_sent(): void {
		$this->send( 'zch_pv_run', array( 'spec' => '{\"split\":\"area\",\"measure\":\"jobs\",\"filters\":{\"payment\":\"any\"}}' ) );
		$this->assertSame( array( 'run_v2', array( 'measure' => 'jobs', 'split' => 'area' ) ), array( $this->hub->calls[0]['op'], $this->hub->calls[0]['body']['spec'] ), 'WordPress\'s slashes come off first' );
		$this->assertSame( '{"measure":"jobs","split":"area"}', $this->audit()[0][3] );
		$this->fresh();
		$long = '{"measure":"jobs","filters":{"areas":["' . str_repeat( 'x', 5000 ) . '"]}}';
		foreach ( array( '{"measure":"jobs","drill":1}', 'x', '', '[]', '7', $long ) as $bad ) {
			$this->refused( 'spec', $this->send( 'zch_pv_run', array( 'spec' => $bad ) ), 'agg_run' );
		}
		$this->assertSame( 500, strlen( $this->audit()[5][3] ), 'what was tried, cut short' );
		$this->assertSame( 0, $this->hub->spoken() );
	}

	public function test_a_question_is_plain_english(): void {
		foreach ( array( '', "  \n ", str_repeat( 'x', 301 ), "Jobs\u{200B} in 2025", 'Trabajos en Peñasco', "Jobs in \u{FF12}025", "\xff\xfe" ) as $bad ) {
			$this->refused( 'question', $this->send( 'zch_pv_ask', array( 'question' => $bad ) ) );
		}
		$this->assertSame( array( null ), array_values( array_unique( array_column( $this->audit(), 3 ) ) ), 'and not a word of it is written down' );
		$this->assertSame( 0, $this->hub->spoken() );
		$this->assertSame( 200, $this->send( 'zch_pv_ask', array( 'question' => "What\u{2019}s \u{201C}2025\u{201D} \u{2014} jobs\u{2026}" ) )[0], 'the quotes, dashes and dots a phone writes' );
	}

	public function test_only_a_request_of_exactly_this_shape_is_read(): void {
		$this->post( 'zch_pv_ask', array( 'question' => 'Jobs' ), array( 'nonce' => 'old' ) );
		ZCH_Agg::handle();
		$this->refused( 'nonce', array_pop( $this->sent ) );
		foreach ( array(
			function () { $_SERVER['REQUEST_METHOD'] = 'GET'; },
			function () { $_GET = array( 'x' => '1' ); },
			function () { $_SERVER['QUERY_STRING'] = '&&'; },
			function () { $_FILES = array( 'f' => array() ); },
			function () { $_POST['format'] = 'csv'; },
			function () { unset( $_POST['question'] ); },
			function () { $_POST['question'] = array( 'Jobs' ); },
		) as $i => $change ) {
			$this->post( 'zch_pv_ask', array( 'question' => 'Jobs' ) );
			$change();
			ZCH_Agg::handle();
			$this->refused( 'field', array_pop( $this->sent ) );
		}
		$lines = array_column( $this->audit(), 3 );
		$this->assertSame( 'fields: format', $lines[5], 'the name of the field, never what was in it' );
		$this->assertSame( 'fields: question', $lines[6] );
		$this->assertSame( 0, $this->hub->spoken() );
		$this->refused( 'action', ZCH_Agg::serve( 'zch_pv_export', self::ACCOUNT ), 'agg' );
	}

	public function test_the_four_answer_only_for_the_person_signed_in(): void {
		$GLOBALS['zdz_test_current_user'] = 1;
		foreach ( array( 'health' => array(), 'vocab' => array(), 'run' => array( array( 'measure' => 'jobs' ) ), 'ask' => array( 'Jobs', 'page' ) ) as $what => $args ) {
			$this->refused( 'account', ZCH_Agg::$what( self::ACCOUNT, ...$args ), 'agg_' . $what );
		}
		$this->assertSame( 0, $this->hub->spoken() );
	}

	public function test_anything_that_throws_is_one_plain_sentence(): void {
		$this->hub->answer = function () { throw new Exception( 'a secret' ); };
		$this->assertSame( array( 500, array( 'code' => 'failed', 'message' => 'Charts could not answer that. Try again.' ) ), $this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) ) );
	}

	/* ── the hub ───────────────────────────────────────────────────────────────────────────────────── */

	public function test_what_the_hub_last_said_of_the_level(): void {
		$this->assertSame( 'on', ZCH_Agg::hub_state() );
		$this->assertSame( 'on', ZCH_Agg::hub_state() );
		$this->assertCount( 1, $this->hub->asked );
		$this->assertSame( array( 4, ZCH_Agg::block( self::ACCOUNT, true ) ), array( $this->hub->asked[0]['timeout'], $this->hub->asked[0]['body']['access'] ) );

		$GLOBALS['zdz_test_options']['zch_agg_on'] = time() - 3600;
		$this->hub->health                         = array( 'ok' => true, 'data' => array( 'agg' => array( 'mode' => 'off' ) ) );
		$this->assertSame( 'off', ZCH_Agg::hub_state(), 'asked again after an hour' );
		$this->assertSame( array( 'zch_agg_off' ), array_keys( $GLOBALS['zdz_test_options'] ), 'its older "on" is forgotten' );
		$this->hub->health = array( 'ok' => true, 'data' => array( 'agg' => array( 'mode' => 'on' ) ) );
		$this->assertSame( 'off', ZCH_Agg::hub_state(), 'and kept ten minutes' );
		$GLOBALS['zdz_test_options']['zch_agg_off'] = time() - 600;
		$this->assertSame( 'on', ZCH_Agg::hub_state() );

		foreach ( array( array(), array( 'agg' => 'on' ), array( 'agg' => array( 'mode' => true ) ), array( 'hub_version' => '9.9.9' ) ) as $data ) {
			$GLOBALS['zdz_test_options'] = array();
			$this->hub->health           = array( 'ok' => true, 'data' => $data );
			$this->assertSame( 'off', ZCH_Agg::hub_state() );
		}
	}

	public function test_a_hub_that_is_asleep_changes_nothing_it_said(): void {
		$this->hub->health = zdz_test_doors_error( 'hub_unavailable' );
		$this->assertSame( 'unknown', ZCH_Agg::hub_state() );
		$this->assertFalse( ZCH_Agg::pv_open() );
		$this->assertCount( 1, $this->hub->asked, 'left alone for two minutes' );
		$GLOBALS['zdz_test_options'] = array( 'zch_agg_on' => time() - 7200 );
		$this->assertTrue( ZCH_Agg::pv_open(), 'the card stays' );
		$r = $this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) );
		$this->assertSame( array( 200, 'unavailable' ), array( $r[0], $r[1]['status'] ), '... and says that Charts did not answer' );
		$this->assertStringContainsString( 'Charts', $r[1]['message'] );
		$this->assertCount( 0, $this->hub->calls, 'nothing waits for it again' );
		$GLOBALS['zdz_test_options'] = array( 'zch_agg_on' => time() - 7200 );
		$this->assertSame( 'unavailable', $this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) )[1]['status'], 'its health check got no answer just now: the question is not sent after it' );
		$this->assertCount( 0, $this->hub->calls );
		$GLOBALS['zdz_test_options'] = array( 'zch_agg_on' => time() + 999, 'zch_agg_off' => time() + 999, 'zch_agg_fail' => time() + 999 );
		$this->hub->health           = array( 'ok' => true, 'data' => array( 'agg' => array( 'mode' => 'on' ) ) );
		$n = count( $this->hub->asked );
		$this->assertSame( 'on', ZCH_Agg::hub_state() );
		$this->assertCount( $n + 1, $this->hub->asked, 'a time from the future is nobody\'s' );
		ZCH_Hub_Client::$instead = false;
		$GLOBALS['zdz_test_options'] = array( 'zch_agg_on' => time() - 7200 );
		$this->assertSame( 'unknown', ZCH_Agg::hub_state(), 'no hub connected here' );
	}

	public function test_what_the_hub_refuses_or_fails_at(): void {
		$run = function ( string $code ) {
			$GLOBALS['zdz_test_options'] = array( 'zch_agg_on' => time() );
			$this->hub->answer           = zdz_test_doors_error( $code );
			return $this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) );
		};
		foreach ( array( 'forbidden', 'bad_request', 'not_configured' ) as $code ) {
			$this->assertSame( array( 200, array( 'status' => 'not_available', 'message' => self::REFUSAL ) ), $run( $code ) );
			$this->assertSame( 'not_configured' === $code, isset( $GLOBALS['zdz_test_options']['zch_agg_on'] ), $code . ': is this the hub that said "on"?' );
		}
		$this->assertSame( array( 200, array( 'status' => 'error', 'message' => 'Charts could not answer that. Try again.' ) ), $run( 'internal' ) );
		$this->assertSame( 429, $run( 'rate_limited' )[0] );
		$this->assertSame( 'unavailable', $run( 'hub_unavailable' )[1]['status'] );
		$this->assertArrayHasKey( 'zch_agg_fail', $GLOBALS['zdz_test_options'] );
		$this->assertSame( 'error', $run( 'Jordan lives there' )[1]['status'] );
		$lines = array_column( $this->audit(), 2 );
		$this->assertSame( 'hub_error', end( $lines ), 'a code, never the hub\'s words' );
	}

	public function test_the_lists_are_kept_an_hour_for_each_shape_of_access(): void {
		$first = $this->send( 'zch_pv_vocab' );
		$this->assertSame( array( 200, 'ok' ), array( $first[0], $first[1]['status'] ) );
		$this->assertSame( $first, $this->send( 'zch_pv_vocab' ) );
		$this->assertCount( 1, $this->hub->calls );
		$this->assertSame( 'kept', $this->audit()[1][2] );
		$GLOBALS['zdz_test_user_meta'][3]['zch_permissions'] = array( 'charts_money' => 'deny' );
		$this->assertSame( array( 'jobs', 'customers' ), array_column( $this->send( 'zch_pv_vocab' )[1]['measures'], 'key' ), 'never served to somebody without dollars' );
		$this->assertCount( 2, $this->hub->calls );
		$GLOBALS['zdz_test_options'] = array( 'zch_agg_off' => time() );
		$this->assertSame( self::REFUSAL, $this->send( 'zch_pv_vocab' )[1]['message'], 'nor while the hub does not say "on"' );
	}

	public function test_a_hub_that_refuses_its_lists_closes_the_door_now(): void {
		$this->hub->answer = array( 'ok' => true, 'data' => array( 'status' => 'not_available', 'message' => self::REFUSAL ) );
		$this->assertTrue( ZCH_Agg::pv_open() );
		$this->assertSame( self::REFUSAL, $this->send( 'zch_pv_vocab' )[1]['message'] );
		$this->assertFalse( ZCH_Agg::pv_open(), 'not when the hour that "on" is kept has passed' );
	}

	public function test_an_answer_too_slow_reads_no_lists_beside_it(): void {
		$this->hub->last_ms = 10000;
		$this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) );
		$this->assertSame( array( 'run_v2' ), array_column( $this->hub->calls, 'op' ) );
	}

	/* ── limits ────────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_requests_a_minute_are_one_budget(): void {
		ZCH_Store::$settings = array( 'pv_totals' => true, 'charts_per_minute' => 2 );
		$this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) );
		$this->post( 'zana_send_message' );
		$this->assertSame( 200, ZCH_Agg::ask( self::ACCOUNT, 'Jobs in 2025', 'chat' )[0] );
		$n = $this->hub->spoken();
		$this->assertSame( array( 429, array( 'code' => 'rate', 'message' => 'Too many requests. Wait a minute and try again.' ) ), $this->send( 'zch_pv_vocab' ), 'the kept lists count as well' );
		$this->assertSame( $n, $this->hub->spoken() );
	}

	public function test_refusals_do_not_fill_the_audit_table(): void {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->assertSame( 403, $this->send( 'zch_pv_run', array( 'spec' => 'x' ) )[0] );
		}
		$lines = $this->audit();
		$this->assertCount( 41, $lines );
		$this->assertSame( array( 'agg', false, 'capped_refusals', null ), end( $lines ), 'and one line says that lines were left out' );
		$this->send( 'zch_pv_health' );
		$this->assertCount( 42, $this->audit(), 'other lines have a count of their own' );
	}

	/* ── the assistant's lane ──────────────────────────────────────────────────────────────────────── */

	public function test_the_chat_asks_through_the_same_door(): void {
		$page = $this->send( 'zch_pv_ask', array( 'question' => 'Jobs in 2025' ) );
		$this->post( 'zana_send_message', array( 'message' => 'Jobs in 2025' ) );
		$this->assertSame( $page, ZCH_Agg::ask( self::ACCOUNT, 'Jobs in 2025', 'chat' ), 'the same body' );
		$lines = $this->audit();
		$this->assertSame( array( 'agg_chat_ask', true, null, 'Jobs in 2025' ), end( $lines ), 'under a name of its own' );
	}

	public function test_each_asks_only_from_inside_its_own_request(): void {
		foreach ( array( null, '', 'Chat', 'cron', 1, true ) as $via ) {
			$this->refused( 'via', ZCH_Agg::ask( self::ACCOUNT, 'Jobs', $via ) );
		}
		$this->refused( 'via', ZCH_Agg::ask( self::ACCOUNT, 'Jobs', 'chat' ), 'agg_chat_ask' );      // inside the card's request.
		$this->post( 'zana_send_message' );
		$this->refused( 'via', ZCH_Agg::ask( self::ACCOUNT, 'Jobs', 'page' ) );
		$GLOBALS['zdz_test_filters']['wp_doing_ajax'] = function () { return false; };
		$this->refused( 'via', ZCH_Agg::ask( self::ACCOUNT, 'Jobs', 'chat' ), 'agg_chat_ask' );      // a worker, or a scheduled job.
		$this->assertSame( 0, $this->hub->spoken() );
	}

	public function test_the_chat_needs_the_account_s_own_cookie_and_its_switch(): void {
		$this->post( 'zana_send_message' );
		foreach ( array( array(), false, null, new Exception( 'x' ) ) as $none ) {
			ZDZ_Test_Doors_Key::$tokens = $none;
			$this->refused( 'passkey', ZCH_Agg::ask( self::ACCOUNT, 'Jobs', 'chat' ), 'agg_chat_ask' );
		}
		ZDZ_Test_Doors_Key::$tokens = array( 'a-session' );
		foreach ( array( false, 1, 'on', null, new Exception( 'x' ) ) as $off ) {
			ZDZ_Test_Doors_Level::$chat = $off;
			$this->refused( 'chat', ZCH_Agg::ask( self::ACCOUNT, 'Jobs', 'chat' ), 'agg_chat_ask' );
		}
		$this->assertSame( 0, $this->hub->spoken() );
		$this->assertSame( 200, $this->send( 'zch_pv_ask', array( 'question' => 'Jobs in 2025' ) )[0], 'the card is not touched by the chat\'s switch' );
	}

	/* ── everything else of Charts' ────────────────────────────────────────────────────────────────── */

	public function test_every_other_request_and_page_of_charts_is_closed_to_the_account(): void {
		$guard = function () { $this->sent = array(); ZCH_Agg::guard(); return $this->sent; };
		foreach ( array( 'zch_pv_asks', 'zch_export', 'ZCH_Search' ) as $action ) {
			$this->post( $action );
			$this->assertSame( array( array( 403, array( 'code' => 'privacy_view', 'message' => 'Not available in Privacy View.' ) ) ), $guard(), $action );
		}
		foreach ( array( 'zch_pv_health', 'zch_pv_run', 'zana_send_message', 'zml_list' ) as $action ) {
			$this->post( $action );
			$this->assertSame( array(), $guard(), $action );
		}
		$GLOBALS['zdz_test_filters']['wp_doing_ajax'] = function () { return false; };
		foreach ( array( array( 'page' => 'zorderz-charts' ), array( 'page' => 'zorderz-charts-settings' ), array( 'page' => " /\tZorderz-Charts" ), array( 'action' => 'zch_settings' ), array( 'action' => ' ZCH_hub' ) ) as $in ) {
			foreach ( array( 'address', 'body', 'both' ) as $where ) {
				$_GET     = 'address' === $where ? $in : array();
				$_POST    = 'body' === $where ? $in : array();
				$_REQUEST = 'both' === $where ? $in : array();
				$this->assertSame( array( array( 403, 'Not available in Privacy View.' ) ), $guard(), json_encode( $in ) . ' in ' . $where );
			}
		}
		$_GET = $_POST = $_REQUEST = array( 'page' => 'zorderz' );
		$this->assertSame( array(), $guard() );
		$GLOBALS['zdz_test_current_user'] = 1;
		$_REQUEST                         = array( 'page' => 'zorderz-charts' );
		$this->assertSame( array(), $guard(), 'the owner\'s own pages are untouched' );
	}

	public function test_every_charts_route_is_closed_to_the_account(): void {
		foreach ( array( '/zorderz/v1/charts/ask', '/Zorderz/V1/Charts/lines', '/zorderz/v1/charts', 'zorderz/v1/charts/saved/7' ) as $route ) {
			$got = ZCH_Agg::rest_guard( null, null, new ZDZ_Test_Doors_Route( $route ) );
			$this->assertInstanceOf( WP_Error::class, $got, $route );
			$this->assertSame( array( 'status' => 403 ), $got->get_error_data() );
		}
		foreach ( array( '/zorderz/v1/media', '/zorderz/v1/chartsish/x', '/wp/v2/posts', '' ) as $route ) {
			$this->assertNull( ZCH_Agg::rest_guard( null, null, new ZDZ_Test_Doors_Route( $route ) ), $route );
		}
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->assertSame( 'kept', ZCH_Agg::rest_guard( 'kept', null, new ZDZ_Test_Doors_Route( '/zorderz/v1/charts/ask' ) ) );
	}

	/* ── the platform ──────────────────────────────────────────────────────────────────────────────── */

	public function test_the_tile_and_the_card(): void {
		$app = new ZCH_App();
		$this->assertSame( array( 'notes', 'charts' ), ZCH_Agg::allowed_apps( array( 'notes' ), self::ACCOUNT ) );
		$this->assertSame( array( 'charts' ), ZCH_Agg::allowed_apps( null ) );
		$this->assertSame( array( 'charts' ), ZCH_Access::extra_allowed( array(), self::ACCOUNT ) );
		$this->assertSame( array( 'x', 'charts' ), ZCH_Agg::app_only( array( 'x' ) ), 'the tile opens none of Charts\' verbs' );
		$this->assertSame( 'totals', ZCH_App::card_of( self::ACCOUNT ) );
		$card = $app->render_dashboard_widget( self::ACCOUNT );
		$this->assertStringContainsString( 'data-zch-agg="1"', $card );
		$this->assertStringNotContainsString( 'data-zch-widget', $card );
		ZDZ_Test_Doors_Key::$passed = false;
		$this->assertSame( array( 'notes' ), ZCH_Agg::allowed_apps( array( 'notes' ), self::ACCOUNT ) );
		$this->assertSame( array(), ZCH_Access::extra_allowed( array(), self::ACCOUNT ) );
		$this->assertNull( $app->render_dashboard_widget( self::ACCOUNT ), 'no card at all, never an empty one' );
		ZDZ_Test_Doors_Key::$passed       = true;
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->assertStringContainsString( 'data-zch-widget="1"', $app->render_dashboard_widget( 1 ), 'the owner has Charts\' own' );
		$this->assertNull( $app->render_dashboard_widget( 5 ), 'the shared device none' );
	}

	public function test_privacy_view_is_given_the_labels_of_this_reply_and_of_no_other_request(): void {
		$this->assertSame( array( 'x' ), ZCH_Agg::keep_labels( array( 'x' ) ), 'before anything was answered' );
		$this->send( 'zch_pv_run', array( 'spec' => '{"measure":"jobs"}' ) );
		$given = ZCH_Agg::keep_labels( array( 'x' ) );
		foreach ( array( 'x', 'Northtown', 'Springfield', 'Jobs', 'Measure:' ) as $l ) {
			$this->assertContains( $l, $given );
		}
		$this->assertNotContains( 'Garden lamps', $given, 'a word of the lists that this reply does not hold' );
		$n = $this->hub->spoken();
		$_REQUEST['action'] = 'zana_send_message';
		$this->assertSame( array( 'x' ), ZCH_Agg::keep_labels( array( 'x' ) ), 'any other request' );
		$this->send( 'zch_pv_run', array( 'spec' => 'x' ) );
		$this->assertSame( array( self::REFUSAL ), ZCH_Agg::keep_labels( null ), 'a refusal: its one sentence' );
		$this->assertSame( $n, $this->hub->spoken(), 'the hub is never asked from here' );
	}

	public function test_the_platform_finds_the_door_as_it_looks_for_it(): void {
		$this->assertSame( array( 'zch_pv_health' => array(), 'zch_pv_vocab' => array(), 'zch_pv_ask' => array( 'question' ), 'zch_pv_run' => array( 'spec' ) ), ZCH_Agg::FIELDS );
		foreach ( array( 'REFUSAL', 'NOT_HERE', 'TOO_BIG', 'BUSY', 'FAILED', 'STALE' ) as $c ) {
			$this->assertIsString( constant( 'ZCH_Agg::' . $c ) );
		}
		$this->assertCount( 6, ZCH_Agg::NOTES );
		$open = new ReflectionMethod( 'ZCH_Agg', 'pv_open' );
		$this->assertTrue( $open->isPublic() && $open->isStatic() && $open->getNumberOfParameters() >= 1 );
		$this->assertSame( JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, ZCH_Agg::JSON_FLAGS );
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/charts/includes/class-zch-agg.php' );
		foreach ( array_keys( ZCH_Agg::FIELDS ) as $action ) {
			$this->assertStringContainsString( "add_action( 'wp_ajax_" . $action . "'", $src );
			$this->assertStringNotContainsString( 'wp_ajax_nopriv', $src, 'for signed-in people only' );
		}
	}
}
