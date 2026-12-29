<?php
/**
 * Route Planner for an account in Privacy View: test logs of its own, and nothing of the team's.
 *
 *   - Closed until an administrator opens it; then ten requests, each with its own fields, and nothing else.
 *   - Its logs are in tables of their own: never on the team's lists, never a log of the team's on its.
 *   - No place, no photo, no camera; trailers of its own; everything marked as a test.
 *   - Its limits; its steps and items for other apps; the one administrator who sees its logs, read only.
 *
 * The page, the settings and the platform's gate are in test-route-planner-privacy-view.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-logs.php';
require_once __DIR__ . '/support/privacy-view-gate-doubles.php';

final class RoutePlannerPrivacyViewTest extends TestCase {

	const PV    = ZDZ_Test_Rpl::PV;
	const ANN   = ZDZ_Test_Rpl::ANN;
	const OWNER = ZDZ_Test_Rpl::OWNER;
	const NEXT  = 13;   // another account in Privacy View

	protected function setUp(): void {
		ZDZ_Test_Rpl::open();
		$GLOBALS['zdz_test_options']['zrp_privacy_view_mode'] = 'on';
		$GLOBALS['zdz_test_options']['zrp_jurisdictions']     = array( 'EX' => array( 'name' => 'Exampleton' ), '012' => array( 'name' => 'Northtown' ), 'SP' => array( 'name' => 'Springfield' ) );
		$GLOBALS['zdz_test_user_roles'][ self::NEXT ]         = array( 'administrator' );
		$GLOBALS['zdz_test_user_meta'][ self::NEXT ]          = array( ZDZ_Privacy_View::META => '1' );
		ZDZ_Test_Rpl::be( self::PV );
	}
	protected function tearDown(): void { ZDZ_Test_Rpl::close(); }

	private function db(): ZDZ_Test_Rpl_DB { return $GLOBALS['wpdb']; }
	private function ask( $what, array $in = array(), $uid = self::PV ) { return ZRP_Privacy_View::answer( 'zrp_pv_' . $what, $in, $uid ); }
	private function code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() . ' ' . $r->get_error_data()['status'] : 'ok'; }
	private function logged( $kind, array $in = array(), $uid = self::PV ): int { return $this->ask( 'log', array( 'kind' => $kind ) + $in, $uid )['item']['id']; }
	private function row( $id ) { return $this->db()->get_row( 'SELECT * FROM wp_zrp_pv_placements WHERE id = ' . (int) $id, ARRAY_A ); }
	private function rows( $table ): int { return (int) $this->db()->get_var( 'SELECT COUNT(*) FROM wp_' . $table ); }

	/* ── the switch ────────────────────────────────────────────────────────────── */

	public function test_it_is_closed_until_an_administrator_opens_it(): void {
		foreach ( array( 'off', '', null, '1', 'On' ) as $mode ) {
			$GLOBALS['zdz_test_options']['zrp_privacy_view_mode'] = $mode;
			$this->assertFalse( ZRP_Privacy_View::open(), var_export( $mode, true ) );
		}
		unset( $GLOBALS['zdz_test_options']['zrp_privacy_view_mode'] );
		$this->assertSame( array( 'a' ), ZRP_Privacy_View::app_open( array( 'a' ) ) );
		$this->assertSame( array( 'b' ), ZRP_Privacy_View::allowed_ajax( array( 'b' ) ) );
		$this->assertSame( array(), ZRP_Privacy_View::ajax_keys( array() ) );
		$this->assertSame( array(), ZRP_Privacy_View::app_phrases( array() ) );
		$this->assertSame( 'not_account 403', $this->code( $this->ask( 'boot' ) ) );
		$this->assertSame( 'action', ZRP_Privacy_View::why_not( 'zrp_pv_boot', 'POST', array( 'action', 'nonce' ) ) );
		$this->assertSame( array(), ZRP_Mkt::filter_my_next( array(), self::PV ) );
		$this->assertSame( array(), ZRP_Privacy_View::items_for_account( array(), self::PV ) );
		$this->assertFalse( ZRP_Privacy_View::may_open( self::PV ) );
	}

	public function test_what_the_platform_is_told_once_it_is_open(): void {
		$this->assertSame( array( 'a', 'route-planner' ), ZRP_Privacy_View::app_open( array( 'a' ) ) );
		$this->assertSame( array( 'route-planner' ), ZRP_Privacy_View::app_open( array( 'route-planner' ) ) );
		$this->assertCount( 10, ZRP_Privacy_View::allowed_ajax( array() ) );
		$this->assertSame( ZRP_Privacy_View::FIELDS, ZRP_Privacy_View::ajax_keys( array() ) );
		$this->assertSame( array( 'x/v1/other', 'zorderz/v1/route-plans' ), ZRP_Privacy_View::allowed_rest( array( 'x/v1/other', 'zorderz/v1/route-planner', '/Zorderz/V1/Route-Planner/mkt', 'zorderz/v1/route-plans' ) ), 'no route of this app, whoever added it, in any case of letters' );
		foreach ( ZRP_Privacy_View::app_phrases( array() ) as $p ) {
			$this->assertMatchesRegularExpression( "~\A(?=.{1,60}\z)[\p{L}%]+(?:[ ,.'&/()-]+[\p{L}%]+)+[.]?\z~u", str_replace( '%d', '%', $p ), $p );
		}
	}

	public function test_no_request_has_a_field_for_a_place_or_a_photo(): void {
		$all = array_merge( ...array_values( ZRP_Privacy_View::FIELDS ) );
		$this->assertSame( array(), array_intersect( $all, array( 'lat', 'lng', 'acc', 'gps_lat', 'gps_lng', 'photo', 'uids', 'user', 'user_id' ) ) );
	}

	/** @dataProvider requests */
	public function test_which_requests_are_let_by( $want, $action, $method, array $fields, $files = false ): void {
		$this->assertSame( $want, ZRP_Privacy_View::why_not( $action, $method, $fields, $files ) );
	}
	public function requests(): array {
		return array(
			'its own'            => array( '', 'zrp_pv_log', 'POST', array( 'action', 'nonce', 'kind', 'city' ) ),
			'one field more'     => array( 'field', 'zrp_pv_log', 'POST', array( 'action', 'nonce', 'kind', 'lat' ) ),
			'another\'s field'   => array( 'field', 'zrp_pv_list', 'POST', array( 'action', 'nonce', 'id' ) ),
			'in the address'     => array( 'field', 'zrp_pv_boot', 'GET', array( 'action', 'nonce' ) ),
			'a file'             => array( 'field', 'zrp_pv_test_photo', 'POST', array( 'action', 'nonce', 'id', 'role' ), true ),
			'any other request'  => array( 'action', 'zrp_codes_reveal', 'POST', array( 'action', 'nonce' ) ),
			'other letters'      => array( 'action', 'ZRP_PV_LOG', 'POST', array( 'action', 'nonce' ) ),
		);
	}

	public function test_only_an_account_in_privacy_view_is_answered(): void {
		foreach ( array( self::OWNER, self::ANN, ZDZ_Test_Rpl::DEVICE, 0 ) as $u ) {
			$this->assertSame( 'not_account 403', $this->code( $this->ask( 'log', array( 'kind' => 'signs' ), $u ) ) );
		}
		$this->assertSame( 'zdz_privacy_view 403', $this->code( ZRP_Privacy_View::answer( 'zrp_pv_everything', array(), self::PV ) ) );
		$this->assertSame( 0, $this->rows( 'zrp_pv_placements' ) );
	}

	public function test_only_an_answer_reaches_what_writes(): void {
		$open = array_map( function ( $m ) { return $m->getName(); }, ( new ReflectionClass( 'ZRP_Privacy_View' ) )->getMethods( ReflectionMethod::IS_PUBLIC ) );
		$this->assertSame( array(), array_intersect( $open, array( 'log', 'test_photo', 'placed', 'left', 'add_sign', 'pickup', 'sign_act', 'change', 'undo', 'remove', 'put', 'rows', 'own', 'listing', 'boot_for' ) ), 'they work on whichever tables are set, so nothing calls them past the switch' );
	}

	/* ── its logs ──────────────────────────────────────────────────────────────── */

	public function test_what_its_page_starts_from(): void {
		$b = $this->ask( 'boot' );
		$this->assertSame( array( 1, 0, array( 'log' => 1, 'tow' => 1, 'admin' => 0 ) ), array( $b['pv'], $b['camera'], $b['may'] ) );
		$this->assertSame( array( array( 'key' => 't0', 'name' => 'Test Customer trailer', 'brand' => '', 'color' => '', 'banner' => '' ) ), $b['trailers'], 'with no Team Roles to ask, one made-up trailer; never one of the company\'s' );
		$this->assertSame( array( array( 'code' => 'EX', 'name' => 'Exampleton' ), array( 'code' => '012', 'name' => 'Northtown' ), array( 'code' => 'SP', 'name' => 'Springfield' ) ), $b['cities'] );
		$this->assertSame( array( 'EX', array( 'Rug cleaning', 'Lamp repair' ), 'Rug cleaning', '' ), array( $b['city'], $b['promote'], $b['promoting'], $b['hint'] ) );
		$this->assertSame( array( array(), false, 1 ), array( $b['list']['items'], $b['list']['everyone'], $b['list']['test'] ) );
		$this->assertArrayNotHasKey( 'designs', $b, 'nor the designs it owns and how many are free' );
	}

	public function test_a_business_that_set_nothing_up(): void {
		$GLOBALS['zdz_test_options']['zrp_jurisdictions'] = array();
		ZDZ_Test_Rpl::set( 'trailer_signs', '' );
		$b = $this->ask( 'boot' );
		$this->assertSame( array( array(), '', array(), '' ), array( $b['cities'], $b['city'], $b['promote'], $b['promoting'] ) );
		$it = $this->ask( 'log', array( 'kind' => 'trailer', 'city' => 'EX' ) )['item'];
		$this->assertSame( array( '', '', 'Test Customer spot' ), array( $it['city'], $it['promoting'], $it['where'] ) );
	}

	public function test_a_trailers_whole_story(): void {
		$r = $this->ask( 'log', array( 'kind' => 'trailer', 'city' => 'sp', 'client' => 'abcdef0123456789' ) );
		$t = $r['item'];
		$this->assertSame( array( true, 'Test Customer trailer', 'Test Customer spot', 'Springfield', 1, 't0' ), array( $t['incomplete'], $t['title'], $t['where'], $t['city'], $t['test'], $t['trailer'] ) );
		$this->assertSame( $t['id'], $this->ask( 'log', array( 'kind' => 'trailer', 'client' => 'abcdef0123456789' ) )['item']['id'], 'the same tap sent twice is one log' );
		$this->assertSame( 'no_start 409', $this->code( $this->ask( 'pickup', array( 'id' => $t['id'] ) ) ) );
		$this->assertSame( 'no_start 409', $this->code( $this->ask( 'test_photo', array( 'id' => $t['id'], 'role' => 'end' ) ) ) );
		$t = $this->ask( 'test_photo', array( 'id' => $t['id'], 'role' => 'start' ) )['item'];
		$this->assertSame( array( 'out', false, 1, '2026-01-07T16:00' ), array( $t['status'], $t['incomplete'], $t['photos'], $t['due_at'] ) );
		$this->assertSame( array( true, true, true, false, true ), array_values( $t['can'] ) );
		$t = $this->ask( 'pickup', array( 'id' => $t['id'] ) )['item'];
		$this->assertSame( array( true, 'end' ), array( $t['incomplete'], $t['next']['role'] ) );
		$t = $this->ask( 'test_photo', array( 'id' => $t['id'], 'role' => 'end' ) )['item'];
		$this->assertSame( array( 'back', 'done', 2 ), array( $t['status'], $t['section'], $t['photos'] ) );
		$this->assertSame( 'not_out 409', $this->code( $this->ask( 'pickup', array( 'id' => $t['id'] ) ) ) );
		$this->assertSame( array( 'ok' => true, 'id' => $t['id'] ), $this->ask( 'remove', array( 'id' => $t['id'] ) ) );
		$this->assertSame( array( 'not_found 404', 0 ), array( $this->code( $this->ask( 'one', array( 'id' => $t['id'] ) ) ), $this->rows( 'zrp_pv_placements' ) ) );
	}

	public function test_undo_takes_a_log_off_for_a_while(): void {
		$id = $this->logged( 'trailer' );
		$this->ask( 'test_photo', array( 'id' => $id, 'role' => 'start' ) );
		$this->assertSame( array( 'ok' => true, 'id' => $id ), $this->ask( 'undo', array( 'id' => $id ) ) );
		$this->assertSame( 'not_found 404', $this->code( $this->ask( 'one', array( 'id' => $id ) ) ) );
		$id = $this->logged( 'trailer' );
		$this->ask( 'test_photo', array( 'id' => $id, 'role' => 'start' ) );
		ZDZ_Test_Rpl::later( ZRP_Mkt::UNDO_S + 1 );
		$this->assertSame( 'too_late 409', $this->code( $this->ask( 'undo', array( 'id' => $id ) ) ) );
	}

	public function test_a_drop_of_test_signs(): void {
		$d = $this->ask( 'log', array( 'kind' => 'signs', 'city' => '012', 'promoting' => 'Lamp repair' ) )['item'];
		$this->assertSame( array( true, 'Test Customer yard signs', 'Lamp repair' ), array( $d['incomplete'], $d['title'], $d['promoting'] ) );
		$this->ask( 'test_photo', array( 'id' => $d['id'], 'role' => 'sign' ) );
		$d = $this->ask( 'test_photo', array( 'id' => $d['id'], 'role' => 'sign' ) )['item'];
		$this->assertSame( array( 'Test Customer corner 1', 'Test Customer corner 2' ), array_column( $d['signs'], 'where' ) );
		$this->assertSame( array( 2, 2, 'Northtown', false ), array( $d['count']['total'], $d['photos'], $d['signs'][0]['city'], $d['incomplete'] ) );
		for ( $i = 2; $i < ZRP_Privacy_View::MAX_SIGNS; $i++ ) {
			$this->ask( 'test_photo', array( 'id' => $d['id'], 'role' => 'sign' ) );
		}
		$this->assertSame( 'too_many 409', $this->code( $this->ask( 'test_photo', array( 'id' => $d['id'], 'role' => 'sign' ) ) ) );
		$sid = $d['signs'][0]['id'];
		$d   = $this->ask( 'sign', array( 'sid' => $sid, 'act' => 'got' ) )['item'];
		$this->assertSame( array( 5, 1 ), array( $d['count']['out'], $d['count']['back'] ) );
		$this->assertSame( 'not_out 409', $this->code( $this->ask( 'sign', array( 'sid' => $sid, 'act' => 'got' ) ) ) );
		$this->assertSame( 6, $this->ask( 'sign', array( 'sid' => $sid, 'act' => 'out' ) )['item']['count']['out'], 'the tick undone' );
		$this->assertSame( 5, $this->ask( 'sign', array( 'sid' => $sid, 'act' => 'undo' ) )['item']['count']['total'] );
		$this->assertSame( 'not_found 404', $this->code( $this->ask( 'sign', array( 'sid' => $sid, 'act' => 'got' ) ) ) );
		$this->assertSame( 'act 400', $this->code( $this->ask( 'sign', array( 'sid' => $sid + 1, 'act' => 'home' ) ) ), 'a test sign is never at a customer\'s home' );
		foreach ( range( 1, 5 ) as $i ) {
			$d = $this->ask( 'sign', array( 'sid' => $sid + $i, 'act' => $i < 5 ? 'got' : 'missing' ) )['item'];
		}
		$this->assertSame( array( 'back', 4, 1 ), array( $d['status'], $d['count']['back'], $d['count']['missing'] ) );
		$this->ask( 'remove', array( 'id' => $d['id'] ) );
		$this->assertSame( 0, $this->rows( 'zrp_pv_signs' ), 'removed with its signs' );
	}

	public function test_a_tick_and_a_sign_are_taken_back_for_a_while_only(): void {
		$d = $this->logged( 'signs' );
		$this->ask( 'test_photo', array( 'id' => $d, 'role' => 'sign' ) );
		$this->ask( 'test_photo', array( 'id' => $d, 'role' => 'sign' ) );
		$this->ask( 'sign', array( 'sid' => 1, 'act' => 'got' ) );
		ZDZ_Test_Rpl::later( ZRP_Mkt::UNDO_S + 1 );
		foreach ( array( array( 1, 'out' ), array( 2, 'undo' ) ) as $x ) {
			$this->assertSame( 'too_late 409', $this->code( $this->ask( 'sign', array( 'sid' => $x[0], 'act' => $x[1] ) ) ), $x[1] );
		}
		$this->assertSame( array( 'back', 'out' ), array_column( $this->ask( 'one', array( 'id' => $d ) )['item']['signs'], 'state' ) );
	}

	public function test_change_takes_only_what_is_on_the_lists(): void {
		$d = $this->logged( 'signs' );
		$this->ask( 'test_photo', array( 'id' => $d, 'role' => 'sign' ) );
		$it = $this->ask( 'change', array( 'id' => $d, 'city' => 'sp', 'promoting' => 'Lamp repair' ) )['item'];
		$this->assertSame( array( 'Springfield', 'Springfield', 'Lamp repair', 'Test Customer corner 1' ), array( $it['city'], $it['signs'][0]['city'], $it['signs'][0]['promoting'], $it['signs'][0]['where'] ) );
		foreach ( array( 'city 400' => array( 'city' => 'QQ' ), 'promote 400' => array( 'promoting' => 'Anything' ), 'trailer 400' => array( 'trailer' => 't0' ), 'nothing 400' => array() ) as $want => $in ) {
			$this->assertSame( $want, $this->code( $this->ask( 'change', array( 'id' => $d ) + $in ) ) );
		}
		$t = $this->logged( 'trailer' );
		$this->assertSame( 'trailer 400', $this->code( $this->ask( 'change', array( 'id' => $t, 'trailer' => 'big' ) ) ), 'one of the company\'s' );
		$this->assertSame( 'Springfield', $this->ask( 'boot' )['cities'][2]['name'] );
		$this->assertSame( 'SP', $this->ask( 'boot' )['city'], 'the next log starts from the last place' );
	}

	/* ── kept apart ────────────────────────────────────────────────────────────── */

	public function test_nothing_of_its_reaches_the_team_and_nothing_of_the_teams_reaches_it(): void {
		$this->logged( 'signs' );
		$t = $this->logged( 'trailer' );
		$this->assertSame( array( 0, 0, 0, 2 ), array( $this->rows( 'zrp_placements' ), $this->rows( 'zrp_signs' ), $this->rows( 'zrp_events' ), $this->rows( 'zrp_pv_placements' ) ) );
		$real = ZDZ_Test_Rpl::log( self::ANN, 'signs' )['id'];
		$this->assertSame( 1, $real );
		$this->assertSame( array( 1 ), array_column( ZRP_Mkt::listing( self::OWNER )['items'], 'id' ) );
		$this->assertSame( array( 'signs:1' ), array_column( ZRP_Mkt::filter_items( array(), self::OWNER ), 'key' ), 'an administrator the account may not write to sees none of it' );
		$this->assertSame( array( 'Yard signs' ), array_column( array_column( ZRP_Mkt::filter_my_next( array(), self::ANN ), 'project' ), 'code' ) );
		$this->assertSame( array( 'Test Customer trailer', 'Test Customer yard signs' ), array_column( $this->ask( 'list' )['items'], 'title' ) );
		$other = $this->logged( 'signs', array(), self::NEXT );
		foreach ( array( 'one', 'undo', 'remove', 'pickup', 'change' ) as $what ) {
			$this->assertSame( 'not_found 404', $this->code( $this->ask( $what, array( 'id' => $other, 'city' => 'SP' ) ) ), 'another account\'s: ' . $what );
		}
		$this->assertSame( array(), ZRP_Mkt::filter_items( array(), self::PV ), 'the team\'s list says nothing to it' );
		$this->assertSame( array(), ZRP_Mkt::rows_for( self::PV ) );
		$this->assertNull( ZRP_Mkt::boot_for( self::PV ) );
		$this->assertFalse( ZRP_Mkt::$pv );
		$this->assertSame( 'Test Customer trailer', $this->ask( 'one', array( 'id' => $t ) )['item']['title'] );
	}

	public function test_the_switch_between_the_tables_is_put_back_when_the_work_fails(): void {
		try {
			ZRP_Privacy_View::pv( function () { throw new RuntimeException( 'x' ); } );
			$this->fail();
		} catch ( RuntimeException $e ) {
			$this->assertFalse( ZRP_Mkt::$pv );
			$this->assertSame( 'wp_zrp_placements', ZRP_Mkt::t_place() );
		}
	}

	public function test_no_place_is_ever_kept_or_sent(): void {
		$d = $this->ask( 'log', array( 'kind' => 'signs', 'lat' => '40.5', 'lng' => '-90.5', 'acc' => '5' ) )['item']['id'];
		$this->ask( 'test_photo', array( 'id' => $d, 'role' => 'sign', 'lat' => '40.5', 'lng' => '-90.5' ) );
		foreach ( array( 'zrp_pv_placements', 'zrp_pv_signs' ) as $t ) {
			$this->assertSame( '0', $this->db()->get_var( "SELECT COUNT(*) FROM wp_$t WHERE lat IS NOT NULL OR lng IS NOT NULL OR acc_m IS NOT NULL" ) );
		}
		$reply = ZRP_Privacy_View::code_reply( array( 'item' => array( 'pin' => array( 1, 2 ), 'signs' => array( array( 'lat' => 1, 'id' => 5, 'home' => array( 'project' => ZDZ_Test_Rpl::PROJECT ) ) ) ), 'list' => array( 'items' => array( array( 'home_project' => 'x', 'n' => 1 ) ) ) ) );
		$this->assertSame( array( 'item' => array( 'pin' => null, 'signs' => array( array( 'lat' => null, 'id' => 5, 'home' => null ) ) ), 'list' => array( 'items' => array( array( 'home_project' => null, 'n' => 1 ) ) ) ), $reply, 'whatever built the reply, at any depth' );
	}

	public function test_whatever_its_tables_hold_no_list_of_another_app_carries_a_place(): void {
		$t = $this->logged( 'trailer' );
		$d = $this->logged( 'signs' );
		$this->ask( 'test_photo', array( 'id' => $d, 'role' => 'sign' ) );
		foreach ( array( 'zrp_pv_placements', 'zrp_pv_signs' ) as $x ) {
			$this->db()->elsewhere( "UPDATE wp_$x SET lat = 40.5, lng = -90.5, acc_m = 5" );
		}
		$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View::DM_OPTION ] = self::OWNER;
		$all = array_merge( ZRP_Privacy_View::items_for_account( array(), self::PV ), ZRP_Privacy_View::partner_items( array(), self::OWNER ), array( $this->ask( 'one', array( 'id' => $d ) )['item'], $this->ask( 'one', array( 'id' => $t ) )['item'] ) );
		$this->assertCount( 6, $all );
		foreach ( $all as $it ) {
			$this->assertNull( $it['pin'] );
			$this->assertSame( array( 'pin' ), array_values( array_intersect( ZRP_Privacy_View::NEVER, array_keys( $it ) ) ) );
		}
	}

	public function test_words_the_team_wrote_go_through_the_platforms_rule(): void {
		$GLOBALS['zdz_test_users'] = array( (object) array( 'ID' => self::OWNER, 'display_name' => 'Olive Owner', 'user_login' => 'olive', 'roles' => array( 'administrator' ) ) );
		$this->team_read_again();
		$coder = ZDZ_Test_Kpv_Request::get( 'coder' );
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		try {
			ZDZ_Test_Rpl::set( 'trailer_signs', "Rug cleaning\nAsk Olive Owner" );
			$b = ZRP_Privacy_View::code_reply( $this->ask( 'boot' ) );
			$this->assertCount( 2, $b['promote'] );
			$this->assertSame( 'Rug cleaning', $b['promote'][0] );
			$this->assertStringStartsWith( 'Ask ', $b['promote'][1] );
			$this->assertDoesNotMatchRegularExpression( '/Olive|Owner/', json_encode( $b['promote'] ) );
			$this->assertSame( 'Exampleton', $b['cities'][0]['name'], 'a town is a town' );
		} finally {
			unset( $GLOBALS['zdz_test_users'] );
			ZDZ_Test_Kpv_Request::set( 'coder', $coder );
			$this->team_read_again();
		}
	}
	/** The platform reads the team's names once a request. */
	private function team_read_again(): void { ZDZ_Test_Kpv_Request::set( 'staff', null ); }

	/* ── its trailers ──────────────────────────────────────────────────────────── */

	public function test_its_trailers_are_the_ones_team_roles_keeps_for_it(): void {
		$own = array( array( 'key' => 'test_2', 'kind' => 'trailer', 'name' => 'Test Customer flatbed', 'length_ft' => 16, 'on' => true ), array( 'key' => 'test_3', 'kind' => 'truck', 'name' => 'Test Customer truck', 'on' => true ), array( 'key' => 'test_4', 'kind' => 'trailer', 'name' => 'Test Customer spare', 'on' => false ), array( 'key' => 'big', 'kind' => 'trailer', 'name' => 'Big trailer', 'on' => true ), array( 'key' => 'test_9', 'kind' => 'trailer', 'name' => 'Box', 'on' => true ) );
		ZDZ_Test_Rpl::filter( 'zro_pv_vehicles', function ( $x, $uid ) use ( $own ) { return self::PV === $uid ? $own : array(); } );
		$b = $this->ask( 'boot' );
		$this->assertSame( array( 't2' => 'Test Customer flatbed', 't9' => 'Test Customer Box' ), array_column( $b['trailers'], 'name', 'key' ), 'in use, trailers, and its own; each reads as a test' );
		$t = $this->ask( 'log', array( 'kind' => 'trailer', 'trailer' => 't9' ) )['item'];
		$this->assertSame( array( 't9', 'Test Customer Box' ), array( $t['trailer'], $t['title'] ) );
		$this->assertSame( 't9', $this->ask( 'boot' )['trailer'], 'its last is the next one\'s' );
		$this->assertSame( 't9', $this->ask( 'log', array( 'kind' => 'trailer', 'trailer' => 'big' ) )['item']['trailer'], 'one that is not its own is never logged' );
		$this->assertSame( 'Test Customer flatbed', $this->ask( 'change', array( 'id' => $t['id'], 'trailer' => 't2' ) )['item']['title'] );
		ZDZ_Test_Rpl::filter( 'zro_pv_vehicles', function () { throw new RuntimeException( 'not now' ); } );
		$this->assertSame( array( 't0' ), array_column( $this->ask( 'boot' )['trailers'], 'key' ) );
		$this->assertSame( 'Test Customer trailer', $this->ask( 'one', array( 'id' => $t['id'] ) )['item']['title'], 'a trailer it removed is still a test\'s' );
	}

	public function test_at_most_five_of_its_trailers_are_offered(): void {
		ZDZ_Test_Rpl::filter( 'zro_pv_vehicles', function () {
			return array_map( function ( $n ) { return array( 'key' => 'test_' . $n, 'kind' => 'trailer', 'name' => 'Test Customer ' . $n, 'on' => true ); }, range( 1, 8 ) );
		} );
		$this->assertSame( array( 't1', 't2', 't3', 't4', 't5' ), array_column( $this->ask( 'boot' )['trailers'], 'key' ) );
		$this->assertSame( 't1', $this->ask( 'log', array( 'kind' => 'trailer', 'trailer' => 't8' ) )['item']['trailer'] );
	}

	public function test_a_real_trailer_with_the_same_key_never_lends_its_name(): void {
		ZDZ_Test_Rpl::set( 'mkt_trailers', array( 't0' => array( 'name' => 'Company trailer', 'color' => '#0072B2', 'active' => 1 ) ) );
		$t = $this->ask( 'log', array( 'kind' => 'trailer' ) )['item'];
		$this->assertSame( array( 'Test Customer trailer', '' ), array( $t['title'], $t['color'] ) );
	}

	/* ── limits ────────────────────────────────────────────────────────────────── */

	public function test_so_many_a_day_and_removing_one_gives_nothing_back(): void {
		for ( $i = 0; $i < ZRP_Privacy_View::MAX_DAY; $i++ ) {
			$this->ask( 'remove', array( 'id' => $this->logged( 'signs' ) ) );
		}
		$this->assertSame( 'enough 429', $this->code( $this->ask( 'log', array( 'kind' => 'signs' ) ) ) );
		$this->assertSame( 'ok', $this->code( $this->ask( 'log', array( 'kind' => 'signs' ), self::NEXT ) ), 'another account has its own' );
		ZDZ_Test_Rpl::later( 86400 );
		$this->assertSame( 'ok', $this->code( $this->ask( 'log', array( 'kind' => 'signs' ) ) ) );
	}

	public function test_so_many_kept_at_once(): void {
		for ( $i = 0; $i < ZRP_Privacy_View::MAX_KEPT; $i++ ) {
			$this->db()->elsewhere( "INSERT INTO wp_zrp_pv_placements ( kind, user_id, state, created_at, updated_at ) VALUES ( 'signs', " . self::PV . ", 'out', '2025-12-01 00:00:00', '2025-12-01 00:00:00' )" );
		}
		$this->assertSame( 'full 409', $this->code( $this->ask( 'log', array( 'kind' => 'signs' ) ) ) );
		$this->ask( 'remove', array( 'id' => 1 ) );
		$this->assertSame( 'ok', $this->code( $this->ask( 'log', array( 'kind' => 'signs' ) ) ) );
	}

	/* ── other apps ────────────────────────────────────────────────────────────── */

	public function test_its_next_steps_open_the_route_planner_at_its_own_logs(): void {
		$t = $this->logged( 'trailer' );
		$n = ZRP_Mkt::filter_my_next( array( 'before' ), self::PV );
		$this->assertSame( 'before', $n[0] );
		$this->assertSame( array( 'mkt:' . $t, 'mkt_finish', 'Finish logging Test Customer trailer', array( 'app' => 'route-planner', 'options' => array( 'mkt' => $t, 'do' => 'photo' ), 'label' => 'Use a test photo' ), '' ), array( $n[1]['key'], $n[1]['step'], $n[1]['label'], $n[1]['start'], $n[1]['project']['id'] ) );
		$this->ask( 'test_photo', array( 'id' => $t, 'role' => 'start' ) );
		$this->assertSame( array(), ZRP_Mkt::filter_my_next( array(), self::PV ) );
		ZDZ_Test_Rpl::later( 3 * 86400 );
		$this->assertSame( array( 'trailer_move', true ), array( ZRP_Mkt::filter_my_next( array(), self::PV )[0]['step'], ZRP_Mkt::filter_my_next( array(), self::PV )[0]['overdue'] ) );
		$this->ask( 'remove', array( 'id' => $t ) );
		$d = $this->logged( 'signs' );
		$this->ask( 'test_photo', array( 'id' => $d, 'role' => 'sign' ) );
		ZDZ_Test_Rpl::later( 28 * 86400 );
		$this->assertSame( array( 'signs_pickup', 'Pick up Test Customer yard signs' ), array( ZRP_Mkt::filter_my_next( array(), self::PV )[0]['step'], ZRP_Mkt::filter_my_next( array(), self::PV )[0]['label'] ) );
	}

	public function test_projects_shows_the_account_its_own(): void {
		$t = $this->logged( 'trailer' );
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$items = ZRP_Privacy_View::items_for_account( array(), self::PV, array( 'days' => 60 ) );
		$this->assertSame( array( array( 'route-planner', true, $t, null, 1 ) ), array_map( function ( $i ) { return array( $i['app'], $i['mine'], $i['id'], $i['pin'], $i['test'] ); }, $items ) );
		$this->assertArrayNotHasKey( 'color', $items[0] );
		$this->assertSame( array(), ZRP_Privacy_View::items_for_account( array(), self::ANN ) );
		$this->assertSame( array(), ZRP_Privacy_View::items_for_account( array(), self::OWNER ) );
	}

	public function test_the_one_administrator_it_may_write_to_sees_them_and_can_do_nothing(): void {
		$t = $this->logged( 'trailer' );
		$this->logged( 'signs', array(), self::NEXT );
		$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View::DM_OPTION ] = self::OWNER;
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$items = ZRP_Mkt::filter_items( array(), self::OWNER );
		$this->assertSame( array( 'signs:1', 'pvtest:2', 'pvtest:' . $t ), array_column( $items, 'key' ) );
		foreach ( array_slice( $items, 1 ) as $it ) {
			$this->assertSame( array( null, null, false, null, 1 ), array( $it['open'], $it['next'], $it['mine'], $it['pin'], $it['test'] ) );
		}
		$this->assertCount( 1, ZRP_Mkt::filter_items( array(), self::OWNER, array( 'mine' => true ) ) ?: array( 1 ), 'never among the administrator\'s own' );
		$this->assertSame( array(), array_filter( ZRP_Mkt::filter_items( array(), self::ANN ), function ( $i ) { return isset( $i['test'] ); } ) );
		unset( $GLOBALS['zdz_test_user_meta'][ self::NEXT ][ ZDZ_Privacy_View::META ] );
		ZDZ_Privacy_View::flush();
		$this->assertSame( array( 'signs:1', 'pvtest:' . $t ), array_column( ZRP_Mkt::filter_items( array(), self::OWNER ), 'key' ), 'an account no longer in Privacy View: nobody\'s to show' );
		$GLOBALS['zdz_test_options']['zrp_privacy_view_mode'] = 'off';
		$this->assertSame( array( 'signs:1' ), array_column( ZRP_Mkt::filter_items( array(), self::OWNER ), 'key' ) );
	}
}
