<?php
/**
 * Team Roles for an account in Privacy View (ZRO_Privacy_View, with the platform's ZDZ_Privacy_View).
 *
 *   - Closed until an administrator opens it; opened, the account has three requests and nothing else of this app: the
 *     platform is told about exactly those, with the only fields each may carry, and about no REST route.
 *   - Every count is true and no row is a person: each column is shuffled on its own, for every reply, under made-up
 *     names; the keys in a reply are the reply's own.
 *   - The counts stand for a week, one set for every such account, with nobody in what is kept. A team too small to be
 *     counted without saying who gets no counts.
 *   - Its own row, and what it may take itself, are true. Whoever has a vehicle is "someone".
 *   - Its test vehicles are its own: always marked as made up, at most five, never in the company's list.
 *   - The account is never a user of the app, nor of its admin tier, whatever its role.
 *
 * The requests themselves (the lock, the nonce, the refusals) are pinned by test-team-roles-doors.php, in its own process.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TeamRolesVehiclesTest.php'; // its WordPress stubs and the Team Roles classes
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-privacy-view.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/team-roles/includes/class-zro-privacy-view.php';

if ( ! class_exists( 'ZDZ_Test_RL_Coder' ) ) {
	/** A stand-in for the platform's customer coder: it knows nobody. */
	final class ZDZ_Test_RL_Coder {
		public function encode( $t ) { return (string) $t; }
		public function names_only( $t ) { return (string) $t; }
		public function open( $c ) { return null; }
		public function ledger_name( $id ) { return null; }
		public function index() { return array( 'ledger' => array(), 'other' => array() ); }
	}
}

final class TeamRolesPrivacyViewTest extends TestCase {

	const ALEX   = 41; // sales
	const JORDAN = 42; // sales
	const SAM    = 43; // tech
	const RILEY  = 44; // the shared device
	const CASEY  = 45; // owner
	const BLAKE  = 46; // administrator
	const MORGAN = 47; // operator
	const DEVIN  = 48; // the workshop
	const PV     = 50; // the account, with an administrator's role
	const LOOK   = 51; // a second one, with a salesperson's

	const OTHERS = array( self::ALEX, self::JORDAN, self::SAM, self::CASEY, self::BLAKE, self::MORGAN, self::DEVIN );

	protected function setUp(): void {
		$GLOBALS['zdz_test_user_roles'] = array(
			self::ALEX   => array( 'zdz_sales' ),
			self::JORDAN => array( 'zdz_sales' ),
			self::SAM    => array( 'zdz_tech' ),
			self::RILEY  => array( 'zdz_general' ),
			self::CASEY  => array( 'zdz_owner' ),
			self::BLAKE  => array( 'administrator' ),
			self::MORGAN => array( 'zdz_operator' ),
			self::DEVIN  => array( 'zdz_mfg' ),
			self::PV     => array( 'administrator' ),
			self::LOOK   => array( 'zdz_sales' ),
		);
		$GLOBALS['zdz_test_user_names'] = array( self::ALEX => 'Alex Example', self::JORDAN => 'Jordan Example', self::SAM => 'Sam Example', self::RILEY => 'Riley', self::CASEY => 'Casey Example', self::BLAKE => 'Blake Example', self::MORGAN => 'Morgan Example', self::DEVIN => 'Devin Example', self::PV => 'Assistant One', self::LOOK => 'Assistant Two' );
		$GLOBALS['zdz_test_users']      = TeamRolesTest::users();
		$GLOBALS['zdz_test_user_meta']  = array( self::PV => array( 'zdz_privacy_view' => '1' ), self::LOOK => array( 'zdz_privacy_view' => '1' ) );
		$GLOBALS['zdz_test_options']    = array( ZRO_Privacy_View::MODE_OPTION => 'on' );
		$GLOBALS['zdz_test_filters']    = array();
		$GLOBALS['zdz_test_current_user'] = self::PV;
		ZRO_DB::memory( true );
		ZRO_Abilities::use_catalog( array( 'TeamRolesTest', 'catalog' ) );
		ZRO_Vehicles::flush();
		ZJOB_Project_Types::flush_memo();
		ZDZ_Capabilities::flush();
		ZDZ_Business_Profile::flush();
		ZDZ_Privacy_View::flush();
		zro_team( true );
		$this->fresh_look();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_names'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_users'], $GLOBALS['zdz_test_current_user'] );
		ZRO_DB::memory( false );
		ZRO_Abilities::use_catalog( null );
		ZRO_Vehicles::flush();
		ZJOB_Project_Types::flush_memo();
		ZDZ_Capabilities::flush();
		ZDZ_Business_Profile::flush();
		ZDZ_Privacy_View::flush();
		zro_team( true );
	}

	/* ── helpers ──────────────────────────────────────────────────────────────────────────── */

	/** A new view, as each reply of the platform has: nothing kept from the one before. */
	private function fresh_look(): void {
		$coder = new ReflectionProperty( 'ZDZ_Privacy_View', 'coder' );
		$coder->setAccessible( true );
		$coder->setValue( null, new ZDZ_Test_RL_Coder() );
		ZDZ_Privacy_View::new_view();
	}

	private function look( int $uid = self::PV ): array {
		$this->fresh_look();
		$g = ZRO_Privacy_View::answer( 'zro_pv_grid', array(), $uid );
		$this->assertIsArray( $g );
		return ZRO_Privacy_View::code_reply( $g );
	}

	private static function mark( int $uid, string $key, string $level, string $since = '', string $note = '' ): void {
		ZRO_DB::set( $uid, $key, $level, $note, $since, self::CASEY, 'grid', '', true );
	}

	/** Each other person can do exactly one thing nobody else can, set on a day of its own: a pattern that names them. */
	private function telling_marks(): array {
		$keys = array();
		foreach ( self::OTHERS as $i => $uid ) {
			$a      = ZRO_Abilities::add( 'Task number ' . ( $i + 1 ), 'task', '', self::CASEY );
			$keys[] = $a['key'];
			self::mark( $uid, $a['key'], 'can', '2026-0' . ( $i + 1 ) . '-1' . $i, 'A private remark ' . $i );
			self::mark( $uid, 'gadget__install', 0 === $i % 2 ? 'learning' : 'cannot', '2025-11-0' . ( $i + 1 ) );
		}
		return $keys;
	}

	/** The real keys of the page's columns, in the page's order. */
	private static function columns(): array {
		$out = array();
		foreach ( ZRO_Abilities::export( false ) as $a ) {
			foreach ( 'item' === $a['group'] ? array_column( $a['roles'], 'key' ) : array( $a['key'] ) as $k ) {
				$out[] = $k;
			}
		}
		foreach ( array_keys( ZRO_Vehicles::all( true ) ) as $k ) {
			$out[] = ZRO_Vehicles::cell( $k );
		}
		return $out;
	}

	/** The reply's keys of the same columns, in the reply's order. */
	private static function reply_columns( array $g ): array {
		$out = array();
		foreach ( $g['abilities'] as $a ) {
			foreach ( ! empty( $a['roles'] ) ? array_column( $a['roles'], 'key' ) : array( $a['key'] ) as $k ) {
				$out[] = $k;
			}
		}
		return array_merge( $out, array_column( $g['vehicles']['list'], 'cell' ) );
	}

	/** One column of a reply among the made-up rows: the levels, '' for none, sorted unless told not to. */
	private static function levels( array $g, string $reply_key, bool $sort = true ): array {
		$out = array();
		foreach ( $g['people'] as $p ) {
			if ( ! $p['me'] ) {
				$out[] = ( (array) $p['cells'] )[ $reply_key ]['level'] ?? '';
			}
		}
		if ( $sort ) {
			sort( $out );
		}
		return $out;
	}

	private static function truth( string $key ): array {
		$out = array();
		foreach ( self::OTHERS as $uid ) {
			$out[] = (string) ( ZRO_DB::answer( $uid, $key )['level'] ?? '' );
		}
		sort( $out );
		return $out;
	}

	private static function turn_the_week(): void {
		$GLOBALS['zdz_test_options'][ ZRO_Privacy_View::COUNTS ]['week'] = '2000-W01';
	}

	private static function app_file( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/team-roles/' . $rel );
	}

	/* ── the switch, and what the platform is told ────────────────────────────────────────── */

	public function test_closed_until_an_administrator_opens_it(): void {
		foreach ( array( null, 'off', 'ON', '1', true, 'on ' ) as $stored ) {
			$GLOBALS['zdz_test_options'] = null === $stored ? array() : array( ZRO_Privacy_View::MODE_OPTION => $stored );
			$this->assertFalse( ZRO_Privacy_View::open(), var_export( $stored, true ) );
			$this->assertSame( array( 'x' ), ZRO_Privacy_View::allowed_apps( array( 'x' ) ) );
			$this->assertSame( array( 'x' ), ZRO_Privacy_View::allowed_ajax( array( 'x' ) ) );
			$this->assertSame( array(), ZRO_Privacy_View::ajax_keys( array() ) );
			$this->assertSame( array(), ZRO_Privacy_View::app_only( array() ) );
			$this->assertSame( array(), ZRO_Privacy_View::app_phrases( array() ) );
			$this->assertSame( 'action', ZRO_Privacy_View::why_not( 'zro_pv_grid', 'POST', array( 'action', 'nonce' ) ) );
			$this->assertSame( 403, ZRO_Privacy_View::answer( 'zro_pv_grid', array(), self::PV )->get_error_data()['status'] );
			$this->assertSame( array(), ZRO_Privacy_View::filter_vehicles( null, self::PV ) );
		}
		$this->assertSame( array( 'on', 'off', 'off', 'off' ), array_map( array( 'ZRO_Privacy_View', 'clean_mode' ), array( 'on', 'off', 'yes', null ) ) );
	}

	public function test_opened_the_platform_is_told_three_requests_and_no_rest_route(): void {
		foreach ( array( 'allowed_apps', 'allowed_ajax', 'ajax_keys', 'allowed_rest', 'app_only', 'app_phrases' ) as $f ) {
			$GLOBALS['zdz_test_filters'][ 'zdz_privacy_view_' . $f ] = array( 'ZRO_Privacy_View', $f );
		}
		$this->assertSame( array( 'zro_pv_grid', 'zro_pv_vehicle', 'zro_pv_vehicle_remove' ), array_keys( ZRO_Privacy_View::FIELDS ) );
		foreach ( ZRO_Privacy_View::FIELDS as $action => $fields ) {
			$this->assertTrue( ZDZ_Privacy_View::ajax_allowed( $action ), $action );
			$this->assertEqualsCanonicalizing( array_merge( array( 'action', 'nonce' ), $fields ), ZDZ_Privacy_View::ajax_keys( $action ) );
			$this->assertSame( array(), array_intersect( $fields, array( 'brand', 'assigned_to', 'user', 'key' ) ) );
		}
		$this->assertTrue( ZDZ_Privacy_View::app_allowed( 'team-roles' ) );
		$this->assertFalse( ZDZ_Privacy_View::ajax_allowed( 'zro_cell' ) );
		$this->assertSame( array( 'team-roles' ), ZRO_Privacy_View::app_only( array( 'team-roles' ) ), 'once; the chat\'s verbs that need the app stay shut' );
		$routes = array( '/zorderz/v1/consent', '/zorderz/v1/team-roles/grid', 'zorderz/v1/team-roles/cell', '/Zorderz/V1/Team-Roles/vehicle' );
		$this->assertSame( array( '/zorderz/v1/consent' ), ZRO_Privacy_View::allowed_rest( $routes ), 'no route of this app, in any case of letters, whoever added it' );
		foreach ( ZRO_Privacy_View::app_phrases( array() ) as $p ) {
			$this->assertMatchesRegularExpression( '/\A[A-Za-z %,.\'&\/()\-]{1,60}\z/', $p, 'a phrase of the app\'s own, as the platform takes one' );
			$this->assertGreaterThan( 1, count( explode( ' ', $p ) ), $p );
		}
	}

	public function test_only_the_three_by_post_with_only_their_fields(): void {
		$base = array( 'action', 'nonce' );
		$this->assertSame( '', ZRO_Privacy_View::why_not( 'zro_pv_grid', 'POST', $base ) );
		$this->assertSame( '', ZRO_Privacy_View::why_not( 'zro_pv_vehicle', 'post', array_merge( $base, ZRO_Privacy_View::FIELDS['zro_pv_vehicle'] ) ) );
		$this->assertSame( '', ZRO_Privacy_View::why_not( 'zro_pv_vehicle_remove', 'POST', array_merge( $base, array( 'vehicle' ) ) ) );
		foreach ( array( 'GET', 'HEAD', 'PUT', '' ) as $method ) {
			$this->assertSame( 'field', ZRO_Privacy_View::why_not( 'zro_pv_grid', $method, $base ), $method );
		}
		$this->assertSame( 'field', ZRO_Privacy_View::why_not( 'zro_pv_grid', 'POST', array_merge( $base, array( 'user' ) ) ) );
		$this->assertSame( 'field', ZRO_Privacy_View::why_not( 'zro_pv_vehicle', 'POST', array_merge( $base, array( 'brand' ) ) ) );
		$this->assertSame( 'field', ZRO_Privacy_View::why_not( 'zro_pv_vehicle', 'POST', array_merge( $base, array( 0 ) ) ), 'a field with a number for a name' );
		$this->assertSame( 'field', ZRO_Privacy_View::why_not( 'zro_pv_vehicle', 'POST', $base, true ), 'a file' );
		foreach ( array( 'zro_cell', 'zro_pv', 'zro_pv_grid2', '', 'ZRO_PV_GRID' ) as $other ) {
			$this->assertSame( 'action', ZRO_Privacy_View::why_not( $other, 'POST', $base ), $other );
		}
	}

	public function test_the_apps_part_is_hooked_as_its_files_load(): void {
		$app = self::app_file( 'app.php' );
		$at  = strpos( $app, "\nZRO_Privacy_View::boot();" );
		$this->assertNotFalse( $at, 'at the top level of the file' );
		$this->assertLessThan( strpos( $app, "'plugins_loaded'" ), $at, 'before any app boots: the platform\'s gate runs first' );
		preg_match_all( "/'wp_ajax_(nopriv_)?([a-z0-9_]+)'/", $app . self::app_file( 'includes/class-zro-privacy-view.php' ) . self::app_file( 'includes/class-zro-rest.php' ), $m );
		$this->assertSame( array_keys( ZRO_Privacy_View::FIELDS ), $m[2], 'the app has no other admin-ajax request' );
		$this->assertSame( array( '', '', '' ), $m[1], 'none for someone signed out' );
	}

	/* ── counts true, no row a person ─────────────────────────────────────────────────────── */

	public function test_every_count_is_true(): void {
		$this->telling_marks();
		$big = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Big trailer' ), self::CASEY );
		self::mark( self::ALEX, 'vehicle:' . $big['key'], 'cannot' );
		self::mark( self::JORDAN, 'vehicle:' . $big['key'], 'can' );
		self::mark( self::LOOK, 'vehicle:' . $big['key'], 'can' ); // another such account: not one of the others
		self::mark( self::LOOK, 'gadget__install', 'can' );
		$g    = $this->look();
		$real = self::columns();
		$got  = self::reply_columns( $g );
		$this->assertCount( count( $real ), $got, 'every column of the page' );
		foreach ( $real as $i => $k ) {
			$this->assertSame( self::truth( $k ), self::levels( $g, $got[ $i ] ), $k );
		}
		$this->assertSame( array( false, 'everyone', null, false ), array( $g['canEdit'], $g['scope'], $g['migration'], $g['few'] ) );
		$this->assertSame( gmdate( 'Y-m-d' ), $g['as_of'], 'and it says of which day' );
	}

	public function test_no_row_is_a_person(): void {
		$keys = $this->telling_marks();
		$g    = $this->look();
		$this->assertSame( array( 'You', 'Person A', 'Person B', 'Person C', 'Person D', 'Person E', 'Person F', 'Person G' ), array_column( $g['people'], 'name' ), 'the account, then one made-up row for each of the others; no row for the other account or the shared device' );
		$this->assertSame( range( 1, 8 ), array_column( $g['people'], 'id' ), 'the reply\'s own numbers, never a user id' );
		$json = json_encode( $g );
		foreach ( array( 'Alex', 'Jordan', 'Casey', 'Assistant', 'private remark', '2026-03-12', '2025-11-02' ) as $never ) {
			$this->assertStringNotContainsString( $never, $json );
		}
		foreach ( $g['people'] as $p ) {
			$this->assertSame( array( '', '', '' ), array( $p['initials'], $p['color'], $p['ink'] ) );
			foreach ( $p['me'] ? array() : (array) $p['cells'] as $c ) {
				$this->assertSame( array( '', '', false, '', '' ), array( $c['since'], $c['note'], $c['held'], $c['by'], $c['at'] ), 'a level, and not even that a note exists' );
			}
		}
		// each person's real pattern over the tasks and the gadget; a reply of made-up rows holds the same set only by luck
		$pattern = function ( array $rows ) { sort( $rows ); return $rows; };
		$real    = array();
		foreach ( self::OTHERS as $uid ) {
			$real[] = implode( ',', array_map( function ( $k ) use ( $uid ) { return (string) ( ZRO_DB::answer( $uid, $k )['level'] ?? '' ); }, array_merge( $keys, array( 'gadget__install' ) ) ) );
		}
		$at    = array_flip( self::columns() );
		$same  = 0;
		$last  = null;
		$again = 0;
		for ( $t = 0; $t < 40; $t++ ) {
			$g    = $this->look();
			$cols = self::reply_columns( $g );
			$rows = array_fill( 0, count( self::OTHERS ), array() );
			foreach ( array_merge( $keys, array( 'gadget__install' ) ) as $k ) {
				foreach ( self::levels( $g, $cols[ $at[ $k ] ], false ) as $i => $l ) {
					$rows[ $i ][] = $l;
				}
			}
			$rows   = array_map( function ( $r ) { return implode( ',', $r ); }, $rows );
			$same  += $pattern( $rows ) === $pattern( $real ) ? 1 : 0;
			$again += $rows === $last ? 1 : 0;
			$last   = $rows;
		}
		$this->assertLessThanOrEqual( 10, $same, 'each column is shuffled on its own' );
		$this->assertLessThanOrEqual( 3, $again, 'and again for every look' );
	}

	public function test_the_keys_of_a_reply_are_its_own(): void {
		$rack = ZRO_Abilities::add( 'Alex ladder rack', 'site', '', self::CASEY );
		$van  = ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'Alex van' ), self::CASEY );
		$this->assertStringContainsString( 'alex', $van['key'], 'the real key carries the name' );
		self::mark( self::ALEX, $rack['key'], 'can' );
		self::mark( self::SAM, 'vehicle:' . $van['key'], 'can' );
		self::mark( self::PV, 'trim-kit__sell', 'can' );
		self::mark( self::PV, 'gadget__sell', 'can' );
		$g = $this->look();
		$n = count( self::columns() );
		$this->assertSame( array_map( function ( $i ) { return 'k' . $i; }, range( 1, $n ) ), self::reply_columns( $g ), 'in the page\'s order: never the order anybody\'s marks were read in' );
		$this->assertSame( array( 'v1' ), array_column( $g['vehicles']['list'], 'key' ) );
		foreach ( $g['people'] as $p ) {
			$order = array_map( function ( $k ) { return (int) substr( $k, 1 ); }, array_keys( (array) $p['cells'] ) );
			$ascending = $order;
			sort( $ascending );
			$this->assertSame( $ascending, $order, $p['name'] );
		}
		$this->assertStringNotContainsStringIgnoringCase( 'alex', json_encode( $g ), 'nor in a label: those go through the platform\'s rule for names' );
		$this->assertSame( array( 'i1', 'i2', 'i3' ), array_column( array_filter( $g['abilities'], function ( $a ) { return 'item' === $a['group']; } ), 'key' ) );
	}

	/* ── a week ───────────────────────────────────────────────────────────────────────────── */

	public function test_the_counts_stand_for_a_week_for_every_such_account(): void {
		$this->telling_marks();
		$at  = array_flip( self::columns() )['fixture__sell'];
		$can = function ( array $g ) use ( $at ) { return count( array_keys( self::levels( $g, self::reply_columns( $g )[ $at ] ), 'can', true ) ); };
		$this->assertSame( 0, $can( $this->look() ) );
		self::mark( self::ALEX, 'fixture__sell', 'can' );
		self::mark( self::SAM, 'fixture__sell', 'can' );
		$this->assertSame( 0, $can( $this->look() ), 'two looks around one change do not show the change' );
		$this->assertSame( 0, $can( $this->look( self::LOOK ) ), 'nor does another account\'s first look of the week' );
		$kept = json_encode( $GLOBALS['zdz_test_options'][ ZRO_Privacy_View::COUNTS ] );
		$this->assertDoesNotMatchRegularExpression( '/"4[0-9]"|user|"by"|2026-0[1-7]-1|remark/', $kept, 'what is kept is a number for each column, with nobody in it' );
		self::turn_the_week();
		$this->assertSame( 2, $can( $this->look( self::LOOK ) ) );
		$this->assertSame( 2, $can( $this->look() ) );
	}

	public function test_a_team_too_small_to_count_without_saying_who_gets_no_counts(): void {
		$GLOBALS['zdz_test_user_roles'] = array_intersect_key( $GLOBALS['zdz_test_user_roles'], array_flip( array( self::ALEX, self::JORDAN, self::SAM, self::CASEY, self::PV, self::LOOK ) ) );
		$GLOBALS['zdz_test_users']      = TeamRolesTest::users();
		zro_team( true );
		self::mark( self::ALEX, 'gadget__sell', 'can' );
		self::mark( self::PV, 'gadget__sell', 'learning' );
		$g = $this->look();
		$this->assertTrue( $g['few'] );
		$this->assertCount( 5, $g['people'] );
		foreach ( $g['people'] as $p ) {
			$this->assertCount( $p['me'] ? 1 : 0, (array) $p['cells'], $p['name'] );
		}
	}

	/* ── its own row, and the vehicles ────────────────────────────────────────────────────── */

	public function test_its_own_row_is_true(): void {
		ZRO_DB::set( self::PV, 'gadget__sell', 'can', 'Only small ones', '2026-03-01', self::CASEY );
		ZRO_DB::set( self::PV, 'fixture__repair', 'learning', '', '', self::PV );
		$g  = $this->look();
		$me = $g['people'][0];
		$at = array_flip( self::columns() );
		$k  = self::reply_columns( $g );
		$c  = (array) $me['cells'];
		$this->assertTrue( $me['me'] );
		$this->assertSame( array( 'can', '2026-03-01', '', true, 'the team' ), array( $c[ $k[ $at['gadget__sell'] ] ]['level'], $c[ $k[ $at['gadget__sell'] ] ]['since'], $c[ $k[ $at['gadget__sell'] ] ]['note'], $c[ $k[ $at['gadget__sell'] ] ]['held'], $c[ $k[ $at['gadget__sell'] ] ]['by'] ), 'with its date; that there is a note, never what it says' );
		$this->assertSame( 'You', $c[ $k[ $at['fixture__repair'] ] ]['by'] );
	}

	public function test_the_companys_vehicles_are_to_look_at(): void {
		$drive = ZRO_Vehicles::set_general( ZRO_Vehicles::GENERAL_ADD, self::CASEY );
		$big   = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Big trailer', 'length_ft' => 20, 'assigned_to' => self::ALEX ), self::CASEY );
		$small = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Side trailer' ), self::CASEY );
		$mine  = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Third trailer', 'assigned_to' => self::PV ), self::CASEY );
		ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'Old van', 'on' => 0 ), self::CASEY );
		self::mark( self::PV, $drive, 'can' );
		$v = $this->look()['vehicles'];
		$this->assertSame( array( 'someone', '', 'yours' ), array_column( $v['list'], 'assigned' ), 'one off the list is not there' );
		$this->assertSame( array( 'key', 'cell', 'kind', 'kind_label', 'name', 'brand', 'length_ft', 'length', 'on', 'assigned' ), array_keys( $v['list'][0] ) );
		$may = (array) $v['may'];
		$this->assertSame( array( 1 ), array_keys( $may ), 'who may take which, for itself only: the reasons behind anyone else\'s would lead back to their marks' );
		$this->assertSame( array( false, true, true ), array_values( array_map( function ( $a ) { return $a['can']; }, $may[1] ) ) );
		$this->assertStringNotContainsString( 'Owners and administrators', json_encode( $v ), 'its role makes it no administrator here' );
		$this->assertSame( array( '', '' ), array( $v['general']['key'], $v['general']['add'] ) );
	}

	public function test_the_account_is_never_a_user_or_the_admin_tier_of_the_app(): void {
		$this->assertTrue( zro_is_privacy_view( self::PV ) );
		$this->assertFalse( zro_user_can_use( self::PV ) );
		$this->assertFalse( zro_user_is_admin( self::PV ) );
		$this->assertTrue( zro_user_is_admin( self::BLAKE ) );
		$this->assertFalse( ZRO_REST::can_use() );
		$this->assertFalse( ZRO_REST::can_admin() );
		$this->assertSame( array( self::PV ), array_column( zro_visible_team( self::PV ), 'id' ), 'and sees nobody\'s row' );
	}

	/* ── its own test vehicles ────────────────────────────────────────────────────────────── */

	private function save( array $in, int $uid = self::PV ) {
		return ZRO_Privacy_View::answer( 'zro_pv_vehicle', $in, $uid );
	}

	public function test_a_test_vehicle_is_always_marked_and_belongs_to_the_account_alone(): void {
		$mark = ZRO_Privacy_View::mark();
		$this->assertNotSame( '', $mark );
		$r = $this->save( array( 'kind' => 'trailer', 'name' => 'event trailer', 'length_ft' => '18.5', 'on' => '1', 'brand' => 'Example Co', 'assigned_to' => (string) self::ALEX ) );
		$this->assertSame( array( array( 'key' => 't1', 'kind' => 'trailer', 'kind_label' => 'Trailer', 'name' => $mark . ' event trailer', 'length_ft' => 18.5, 'on' => true, 'test' => true, 'bare' => 'event trailer', 'length' => '18.5 ft' ) ), $r['test_vehicles'], 'no brand, nobody assigned: those are not its fields' );
		$this->assertSame( array(), ZRO_Vehicles::all(), 'never in the company\'s list' );
		$this->assertSame( array(), ZRO_Vehicles::filter_list( null, array( 'for' => self::PV ) ) );
		$mine = ZRO_Privacy_View::filter_vehicles( null, self::PV );
		$this->assertSame( array( 'test_1', $mark . ' event trailer' ), array( $mine[0]['key'], $mine[0]['name'] ), 'the Route Planner gets it, by a key that stays' );
		foreach ( array( self::LOOK, self::CASEY, self::ALEX, 0, 'x', null ) as $uid ) {
			$this->assertSame( array(), ZRO_Privacy_View::filter_vehicles( null, $uid ), 'and nobody else does: ' . var_export( $uid, true ) );
		}
		$this->assertSame( array(), $this->look( self::LOOK )['test_vehicles'] );
		$this->assertCount( 1, $this->look()['test_vehicles'] );
	}

	public function test_the_mark_is_never_typed_twice_or_left_out(): void {
		$mark = ZRO_Privacy_View::mark();
		$typed = array( strtoupper( $mark ) . '  ' . $mark . ' yard' => $mark . ' yard', $mark => $mark . ' trailer', '' => $mark . ' trailer', $mark . 's own' => $mark . ' ' . $mark . 's own' );
		foreach ( $typed as $in => $out ) {
			$r = $this->save( array( 'name' => (string) $in ) );
			$this->assertSame( $out, end( $r['test_vehicles'] )['name'], (string) $in );
		}
		$long = $this->save( array( 'name' => str_repeat( 'x', 90 ) ) );
		$this->assertSame( $mark . ' ' . str_repeat( 'x', 32 ), end( $long['test_vehicles'] )['name'], 'the mark whole, the rest cut' );
	}

	public function test_changing_removing_and_no_more_than_five(): void {
		for ( $i = 1; $i <= ZRO_Privacy_View::MAX; $i++ ) {
			$r = $this->save( array( 'name' => 'number ' . $i ) );
		}
		$this->assertSame( array( 't1', 't2', 't3', 't4', 't5' ), array_column( $r['test_vehicles'], 'key' ) );
		$full = $this->save( array( 'name' => 'one more' ) );
		$this->assertSame( array( 'full', 409 ), array( $full->get_error_code(), $full->get_error_data()['status'] ) );
		$r = $this->save( array( 'vehicle' => 't2', 'kind' => 'van', 'name' => 'white van', 'length_ft' => '30', 'on' => '0' ) );
		$this->assertSame( array( 'van', 'white van', 0.0, false ), array( $r['test_vehicles'][1]['kind'], $r['test_vehicles'][1]['bare'], $r['test_vehicles'][1]['length_ft'], $r['test_vehicles'][1]['on'] ) );
		$r = ZRO_Privacy_View::answer( 'zro_pv_vehicle_remove', array( 'vehicle' => 't5' ), self::PV );
		$this->assertCount( 4, $r['test_vehicles'] );
		$r = $this->save( array( 'name' => 'after a removal' ) );
		$this->assertSame( 't6', end( $r['test_vehicles'] )['key'], 'a removed one\'s key is never given again: old records would take the new name' );
	}

	public function test_it_can_reach_no_vehicle_but_its_own(): void {
		$big = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Big trailer' ), self::CASEY );
		$this->save( array( 'name' => 'mine' ) );
		foreach ( array( $big['key'], 'v1', 'test_1', "t1\n", 't01x', 't2', 'T1' ) as $key ) {
			foreach ( array( 'zro_pv_vehicle', 'zro_pv_vehicle_remove' ) as $action ) {
				$r = ZRO_Privacy_View::answer( $action, array( 'vehicle' => $key, 'name' => 'renamed' ), self::PV );
				$this->assertInstanceOf( 'WP_Error', $r, $action . ' ' . var_export( $key, true ) );
				$this->assertSame( 404, $r->get_error_data()['status'] );
			}
		}
		$this->assertInstanceOf( 'WP_Error', $this->save( array( 'vehicle' => 't1', 'name' => 'mine now' ), self::LOOK ), 'nor another account\'s' );
		$this->assertSame( 'mine', $this->look()['test_vehicles'][0]['bare'] );
		$this->assertSame( 'Big trailer', ZRO_Vehicles::get( $big['key'] )['name'] );
	}

	public function test_nobody_else_gets_an_answer(): void {
		foreach ( array( self::CASEY, self::ALEX, self::RILEY, 0, 999 ) as $uid ) {
			foreach ( array_keys( ZRO_Privacy_View::FIELDS ) as $action ) {
				$this->assertSame( 403, ZRO_Privacy_View::answer( $action, array( 'name' => 'x', 'vehicle' => 't1' ), $uid )->get_error_data()['status'], "$action $uid" );
			}
		}
		$this->assertSame( 403, ZRO_Privacy_View::answer( 'zro_pv_everything', array(), self::PV )->get_error_data()['status'] );
	}

	/* ── the last check ───────────────────────────────────────────────────────────────────── */

	public function test_the_platforms_masking_leaves_the_replies_as_they_are(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_app_phrases'] = array( 'ZRO_Privacy_View', 'app_phrases' );
		$this->telling_marks();
		$drive = ZRO_Vehicles::set_general( ZRO_Vehicles::GENERAL_ADD, self::CASEY );
		self::mark( self::PV, $drive, 'learning' );
		ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Big trailer', 'length_ft' => 20, 'assigned_to' => self::ALEX ), self::CASEY );
		ZRO_Vehicles::add( array( 'kind' => 'truck', 'name' => 'White truck', 'assigned_to' => self::PV ), self::CASEY );
		ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Side trailer' ), self::CASEY );
		$saved = $this->save( array( 'kind' => 'trailer', 'name' => 'event trailer', 'length_ft' => '18' ) );
		$gone  = ZRO_Privacy_View::answer( 'zro_pv_vehicle_remove', array( 'vehicle' => 't9' ), self::PV )->get_error_message();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->save( array( 'name' => 'number' ) );
		}
		$full = $this->save( array( 'name' => 'one more' ) )->get_error_message();
		$page = json_decode( json_encode( $this->look() ), true );
		foreach ( array( $page, $saved, array( 'message' => $gone ), array( 'message' => $full ) ) as $reply ) {
			$this->assertSame( $reply, ZDZ_Privacy_View::mask_value( $reply ), 'every key, count, made-up name and fixed sentence comes through whole' );
		}
	}

	public function test_what_never_leaves_is_emptied_at_any_depth(): void {
		$c = ZRO_Privacy_View::code_reply( array( 'people' => array( array( 'name' => 'Person A', 'note' => 'secret', 'email' => 'a@example.com', 'assigned_to' => 41, 'cells' => (object) array( 'k1' => array( 'level' => 'can', 'note' => array( 'inner' ), 'updated_by' => 45 ) ) ) ) ) );
		$p = $c['people'][0];
		$this->assertSame( array( 'Person A', '', '', '' ), array( $p['name'], $p['note'], $p['email'], $p['assigned_to'] ) );
		$this->assertSame( array( 'level' => 'can', 'note' => array(), 'updated_by' => '' ), ( (array) $p['cells'] )['k1'] );
	}
}
