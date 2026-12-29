<?php
/**
 * Team Roles: the company's vehicles, and who may take which.
 *
 *   - The list is empty until an administrator adds to it. A key is made once and never changes; a name is used once.
 *   - The rule, in order: off the list, nobody; the admin tier, any; assigned to someone, theirs alone; a mark for it;
 *     else the ability the business chose. An unknown vehicle, someone not on the team and the shared device: no.
 *   - No ability chosen means no. The ability keeps the name the business gave it, and other apps ask for it by one key.
 *   - A mark for a vehicle is Can or Can't, kept in the history, and never makes Team Roles "in use" for other apps.
 *   - Who has a vehicle is the admin tier's to know: anyone else reads "someone", and gets their own answers only.
 *   - Lengths are kept in feet and written in the business's units.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}

require_once __DIR__ . '/TeamRolesTest.php'; // its WordPress stubs and the Team Roles classes
require_once __DIR__ . '/notify-media-stubs.php'; // what the Business Profile reads (after the stubs above)
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/team-roles/includes/class-zro-vehicles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/team-roles/includes/class-zro-rest.php';

if ( ! class_exists( 'ZDZ_Test_RL_Tables' ) ) {
	/** The two tables of Team Roles in an in-memory SQLite database, for the queries themselves. */
	final class ZDZ_Test_RL_Tables {
		public $prefix = 'wp_';
		private $pdo;
		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:' );
			$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->pdo->query( 'CREATE TABLE wp_zro_answers ( user_id INTEGER, ability TEXT, level TEXT )' );
			$this->pdo->query( 'CREATE TABLE wp_zro_history ( id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, ability TEXT, to_level TEXT )' );
		}
		public function mark( int $uid, string $ability, string $level ): void {
			$this->pdo->prepare( 'INSERT INTO wp_zro_answers VALUES (?,?,?)' )->execute( array( $uid, $ability, $level ) );
			$this->pdo->prepare( 'INSERT INTO wp_zro_history (user_id, ability, to_level) VALUES (?,?,?)' )->execute( array( $uid, $ability, $level ) );
		}
		public function prepare( $sql, $args ) {
			$i = 0;
			return str_replace( '%%', '%', preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
			}, $sql ) );
		}
		public function get_var( $sql ) {
			$v = $this->pdo->query( $sql )->fetchColumn();
			return false === $v ? null : $v;
		}
		public function get_results( $sql, $as = null ) { return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
	}
}

final class TeamRolesVehiclesTest extends TestCase {

	const ALEX   = 31; // sales
	const JORDAN = 32; // sales
	const SAM    = 33; // tech
	const RILEY  = 34; // the shared device
	const CASEY  = 35; // owner (admin tier)
	const BLAKE  = 36; // administrator (admin tier)
	const ROBIN  = 37; // not on the team

	protected function setUp(): void {
		$GLOBALS['zdz_test_options']    = array();
		$GLOBALS['zdz_test_user_roles'] = array(
			self::ALEX   => array( 'zdz_sales' ),
			self::JORDAN => array( 'zdz_sales' ),
			self::SAM    => array( 'zdz_tech' ),
			self::RILEY  => array( 'zdz_general' ),
			self::CASEY  => array( 'zdz_owner' ),
			self::BLAKE  => array( 'administrator' ),
			self::ROBIN  => array( 'subscriber' ),
		);
		$GLOBALS['zdz_test_user_names'] = array( self::ALEX => 'Alex Example', self::JORDAN => 'Jordan Example', self::SAM => 'Sam Example', self::RILEY => 'Riley', self::CASEY => 'Casey', self::BLAKE => 'Blake', self::ROBIN => 'Robin' );
		$GLOBALS['zdz_test_users']      = TeamRolesTest::users();
		$GLOBALS['zdz_test_user_meta']  = array();
		$GLOBALS['zdz_test_filters']    = array();
		$this->as_user( self::CASEY );
		ZRO_DB::memory( true );
		ZRO_Abilities::use_catalog( array( 'TeamRolesTest', 'catalog' ) );
		ZRO_Vehicles::flush();
		ZJOB_Project_Types::flush_memo();
		ZDZ_Capabilities::flush();
		ZDZ_Business_Profile::flush();
		zro_team( true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_names'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_users'], $GLOBALS['zdz_test_current_user'], $GLOBALS['wpdb'] );
		ZRO_DB::memory( false );
		ZRO_Abilities::use_catalog( null );
		ZRO_Vehicles::flush();
		ZJOB_Project_Types::flush_memo();
		ZDZ_Capabilities::flush();
		ZDZ_Business_Profile::flush();
		zro_team( true );
	}

	/* ── helpers ──────────────────────────────────────────────────────────────────────────── */

	private function as_user( int $uid ): void {
		$GLOBALS['zdz_test_current_user'] = $uid;
	}

	/** Add a vehicle (a trailer unless said otherwise); its key. */
	private function vehicle( string $name, array $more = array() ): string {
		$v = ZRO_Vehicles::add( $more + array( 'kind' => 'trailer', 'name' => $name ), self::CASEY );
		$this->assertIsArray( $v, $name );
		return $v['key'];
	}

	/** Choose the ability that decides; its key. */
	private function driving(): string {
		$k = ZRO_Vehicles::set_general( ZRO_Vehicles::GENERAL_ADD, self::CASEY );
		$this->assertIsString( $k );
		return $k;
	}

	/** The answer as any app gets it. */
	private static function ask( $uid, string $key ): array {
		return ZRO_Roles::person_can_filter( null, $uid, 'vehicle:' . $key );
	}

	private static function post( string $route, array $p ) {
		return ZRO_REST::$route( new WP_REST_Request( $p ) );
	}

	private static function code( $r ): string {
		return is_wp_error( $r ) ? $r->get_error_code() : '';
	}

	private static function row( array $list, string $key ): array {
		foreach ( $list as $v ) {
			if ( $v['key'] === $key ) {
				return $v;
			}
		}
		return array();
	}

	/* ── the list ─────────────────────────────────────────────────────────────────────────── */

	public function test_the_list_is_empty_until_someone_adds_to_it(): void {
		$this->assertSame( array(), ZRO_Vehicles::all() );
		$this->assertSame( array(), ZRO_Vehicles::filter_list( null, array( 'kind' => 'trailer', 'for' => self::ALEX ) ), 'an empty list, not "no Team Roles"' );
		$this->assertSame( '', ZRO_Vehicles::general_key() );
		$this->assertArrayNotHasKey( ZRO_Vehicles::OPTION, $GLOBALS['zdz_test_options'], 'reading writes nothing' );
	}

	public function test_a_new_entry_gets_a_key_that_never_changes(): void {
		$v = ZRO_Vehicles::add( array( 'kind' => 'truck', 'name' => '  White   truck ', 'brand' => 'Example Co', 'length_ft' => '20' ), self::CASEY );
		$this->assertSame( array( 'truck_white_truck', 'White truck', 'Example Co', 0.0, true, 0 ), array( $v['key'], $v['name'], $v['brand'], $v['length_ft'], $v['on'], $v['assigned_to'] ), 'a length only for a trailer' );
		$t = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Trailer & rack', 'length_ft' => '18.25' ), self::CASEY );
		$this->assertSame( array( 'trailer_and_rack', 18.3 ), array( $t['key'], $t['length_ft'] ), 'the kind is not said twice; one decimal' );
		$n = ZRO_Vehicles::edit( $t['key'], array( 'name' => 'Long trailer', 'kind' => 'trailer', 'length_ft' => '26' ), self::CASEY );
		$this->assertSame( array( 'trailer_and_rack', 'Long trailer', 26.0 ), array( $n['key'], $n['name'], $n['length_ft'] ) );
		$this->assertSame( array( 'truck_white_truck', 'trailer_and_rack' ), array_keys( ZRO_Vehicles::all() ), 'trucks before trailers' );
		foreach ( array_keys( ZRO_Vehicles::all() ) as $k ) {
			$this->assertTrue( ZRO_Vehicles::key_ok( $k ) );
		}
	}

	public function test_a_name_is_used_once_and_a_key_is_never_shared(): void {
		$this->vehicle( 'Big trailer' );
		$again = ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'BIG trailer' ), self::CASEY );
		$this->assertSame( array( 'exists', 409 ), array( self::code( $again ), $again->get_error_data()['status'] ) );
		$a = $this->vehicle( 'Side trailer!' );
		$b = $this->vehicle( 'Side trailer?' );
		$this->assertNotSame( $a, $b, 'two names that give one word get two keys' );
		$this->assertSame( 'exists', self::code( ZRO_Vehicles::edit( $b, array( 'name' => 'Side trailer!' ), self::CASEY ) ) );
		$this->assertIsArray( ZRO_Vehicles::edit( $b, array( 'name' => 'side TRAILER?' ), self::CASEY ), 'its own name in other letters is not a second one' );
	}

	public function test_what_is_refused(): void {
		$bad = array(
			'bad_kind'   => array( 'kind' => 'boat', 'name' => 'Example boat' ),
			'no_name'    => array( 'kind' => 'trailer', 'name' => " \t " ),
			'bad_length' => array( 'kind' => 'trailer', 'name' => 'Too long', 'length_ft' => '200' ),
			'no_person'  => array( 'kind' => 'van', 'name' => 'Example van', 'assigned_to' => self::ROBIN ),
		);
		foreach ( $bad as $code => $in ) {
			$this->assertSame( $code, self::code( ZRO_Vehicles::add( $in, self::CASEY ) ) );
		}
		$this->assertSame( 'no_person', self::code( ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'Example van', 'assigned_to' => self::RILEY ), self::CASEY ) ), 'never the shared device' );
		$this->assertSame( 'bad_length', self::code( ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Odd', 'length_ft' => 'twenty' ), self::CASEY ) ) );
		$this->assertSame( 'no_vehicle', self::code( ZRO_Vehicles::edit( 'trailer_none', array( 'name' => 'X' ), self::CASEY ) ) );
		$this->assertSame( array(), ZRO_Vehicles::all(), 'nothing was added' );
		for ( $i = 1; $i <= ZRO_Vehicles::MAX_COUNT; $i++ ) {
			$this->vehicle( 'Van number ' . $i, array( 'kind' => 'van' ) );
		}
		$this->assertSame( 'too_many', self::code( ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'One more' ), self::CASEY ) ) );
	}

	public function test_a_stored_entry_that_is_not_one_is_left_out(): void {
		$GLOBALS['zdz_test_options'][ ZRO_Vehicles::OPTION ] = array( 'x', array( 'key' => 'Bad Key', 'name' => 'A' ), array( 'key' => 'van_ok', 'name' => '' ), array( 'key' => "van_ok\n", 'name' => 'Line end' ), array( 'key' => 'van_ok', 'name' => 'Kept', 'kind' => 'van', 'length_ft' => 12, 'assigned_to' => '-4' ) );
		ZRO_Vehicles::flush();
		$all = ZRO_Vehicles::all();
		$this->assertSame( array( 'van_ok' ), array_keys( $all ) );
		$this->assertSame( array( 0.0, 0, true ), array( $all['van_ok']['length_ft'], $all['van_ok']['assigned_to'], $all['van_ok']['on'] ) );
	}

	public function test_a_site_may_add_a_kind(): void {
		$GLOBALS['zdz_test_filters']['zro_vehicle_kinds'] = function ( $k ) { return $k + array( 'forklift' => 'Forklift', 'truck' => 'Lorry', 'Bad Slug' => 'No', 'crane' => '' ); };
		$this->assertSame( array( 'truck' => 'Truck', 'van' => 'Van', 'car' => 'Car', 'trailer' => 'Trailer', 'forklift' => 'Forklift' ), ZRO_Vehicles::kinds(), 'added, never replaced' );
		$k = $this->vehicle( 'Yard forklift', array( 'kind' => 'forklift' ) );
		unset( $GLOBALS['zdz_test_filters']['zro_vehicle_kinds'] );
		ZRO_Vehicles::flush();
		$this->assertSame( 'forklift', ZRO_Vehicles::get( $k )['kind'], 'the vehicle stays when the kind is no longer added' );
		$this->assertIsArray( ZRO_Vehicles::edit( $k, array( 'kind' => 'forklift', 'brand' => 'Example Co' ), self::CASEY ), 'and can still be edited' );
	}

	public function test_a_save_keeps_what_someone_else_added_meanwhile(): void {
		$this->vehicle( 'Big trailer' );
		$GLOBALS['zdz_test_options'][ ZRO_Vehicles::OPTION ][] = array( 'key' => 'van_new', 'name' => 'Added elsewhere', 'kind' => 'van' ); // another request, after this one read the list
		ZRO_Vehicles::edit( 'trailer_big_trailer', array( 'brand' => 'Example Co' ), self::CASEY );
		$this->assertSame( array( 'van_new', 'trailer_big_trailer' ), array_keys( ZRO_Vehicles::all() ) );
	}

	/* ── the rule ─────────────────────────────────────────────────────────────────────────── */

	public function test_the_rule_in_order(): void {
		$big   = $this->vehicle( 'Big trailer' );
		$small = $this->vehicle( 'Side trailer' );
		$drive = $this->driving();
		foreach ( array( self::CASEY, self::BLAKE ) as $admin ) {
			$this->assertSame( array( 'can' => true, 'level' => 'can', 'why' => 'Owners and administrators may take any vehicle.' ), self::ask( $admin, $big ) );
		}
		$this->assertSame( array( 'can' => false, 'level' => 'cannot', 'why' => 'Not marked Can for "Drive a company vehicle".' ), self::ask( self::ALEX, $big ) );
		ZRO_DB::set( self::ALEX, $drive, 'can', '', '', self::CASEY );
		$this->assertSame( array( 'can' => true, 'level' => 'can', 'why' => 'Marked Can for "Drive a company vehicle".' ), self::ask( self::ALEX, $big ), 'the ability decides, at once' );
		ZRO_DB::set( self::ALEX, 'vehicle:' . $big, 'cannot', '', '', self::CASEY, 'grid', '', true );
		$this->assertSame( 'Marked Can\'t for Big trailer.', self::ask( self::ALEX, $big )['why'], 'a mark for this one wins over the ability' );
		$this->assertTrue( self::ask( self::ALEX, $small )['can'], 'the others still' );
		ZRO_DB::set( self::JORDAN, 'vehicle:' . $small, 'can', '', '', self::CASEY, 'grid', '', true );
		$this->assertTrue( self::ask( self::JORDAN, $small )['can'], 'marked for one vehicle, without the ability' );
		$this->assertFalse( self::ask( self::JORDAN, $big )['can'], 'that one only' );
		ZRO_DB::set( self::SAM, $drive, 'learning', '', '', self::CASEY );
		$this->assertSame( array( 'can' => false, 'level' => 'learning', 'why' => 'Still learning "Drive a company vehicle", so not alone yet.' ), self::ask( self::SAM, $small ) );

		ZRO_Vehicles::edit( $big, array( 'assigned_to' => self::SAM ), self::CASEY );
		$this->assertSame( 'Big trailer is assigned to you.', self::ask( self::SAM, $big )['why'], 'theirs, even while learning' );
		ZRO_DB::set( self::ALEX, 'vehicle:' . $big, 'can', '', '', self::CASEY );
		$this->assertSame( array( 'can' => false, 'level' => 'cannot', 'why' => 'Big trailer is assigned to someone else.' ), self::ask( self::ALEX, $big ), 'and nobody else\'s, whatever their mark says' );
		$this->assertTrue( self::ask( self::CASEY, $big )['can'], 'but the admin tier\'s' );
		ZRO_DB::set( self::SAM, 'vehicle:' . $big, 'cannot', '', '', self::CASEY, 'grid', '', true );
		$this->assertTrue( self::ask( self::SAM, $big )['can'], 'assigned wins over a stray mark' );

		ZRO_Vehicles::edit( $big, array( 'on' => 0 ), self::CASEY );
		foreach ( array( self::CASEY, self::SAM, self::ALEX ) as $uid ) {
			$this->assertSame( 'Big trailer is off the list.', self::ask( $uid, $big )['why'], 'off the list: nobody' );
		}
	}

	public function test_nobody_outside_the_team_and_no_unknown_vehicle(): void {
		$big = $this->vehicle( 'Big trailer' );
		$this->driving();
		foreach ( array( self::RILEY, self::ROBIN, 0, 999, 'x', null ) as $uid ) {
			$a = self::ask( $uid, $big );
			$this->assertSame( array( false, 'cannot', 'Only someone on the team may take a company vehicle.' ), array_values( $a ), var_export( $uid, true ) );
		}
		foreach ( array( 'trailer_none', '', 'big trailer', $big . '_2', strtoupper( $big ) ) as $key ) {
			$this->assertFalse( self::ask( self::CASEY, $key )['can'], 'not even for an owner: ' . var_export( $key, true ) );
		}
		$this->assertSame( array( 'can', 'level', 'why' ), array_keys( self::ask( self::ALEX, $big ) ) );
	}

	public function test_with_no_ability_chosen_nobody_gets_one_by_the_rule(): void {
		$big = $this->vehicle( 'Big trailer' );
		$own = ZRO_Abilities::add( 'Work at height', 'site', '', self::CASEY );
		ZRO_DB::set( self::ALEX, $own['key'], 'can', '', '', self::CASEY );
		$this->assertSame( array( 'can' => false, 'level' => 'cannot', 'why' => 'Not marked for this vehicle.' ), self::ask( self::ALEX, $big ) );
		$g = ZRO_Roles::person_can_filter( null, self::ALEX, ZRO_Vehicles::GENERAL );
		$this->assertSame( array( false, 'No ability is chosen for driving the company\'s vehicles.' ), array( $g['can'], $g['why'] ) );
		$this->assertFalse( ZRO_Roles::person_can_filter( null, 0, ZRO_Vehicles::GENERAL )['can'] );
	}

	/* ── the ability that decides ─────────────────────────────────────────────────────────── */

	public function test_the_business_chooses_the_ability_and_other_apps_ask_by_one_key(): void {
		$big  = $this->vehicle( 'Big trailer' );
		$tow  = ZRO_Abilities::add( 'Tow with the pickup', 'task', '', self::CASEY );
		$this->assertSame( $tow['key'], ZRO_Vehicles::set_general( $tow['key'], self::CASEY ) );
		ZRO_DB::set( self::ALEX, $tow['key'], 'can', '', '', self::CASEY );
		$this->assertSame( 'Marked Can for "Tow with the pickup".', self::ask( self::ALEX, $big )['why'] );
		$this->assertTrue( ZRO_Roles::person_can_filter( null, self::ALEX, ZRO_Vehicles::GENERAL )['can'], 'the same ability, by the key other apps use' );
		ZRO_Abilities::edit( $tow['key'], 'Tow and park', null, null, self::CASEY );
		$this->assertSame( 'Marked Can for "Tow and park".', self::ask( self::ALEX, $big )['why'], 'a new name, the same marks' );
		ZRO_Abilities::retire( $tow['key'], true, self::CASEY );
		ZRO_Vehicles::flush();
		$this->assertSame( '', ZRO_Vehicles::general_key() );
		$this->assertFalse( self::ask( self::ALEX, $big )['can'], 'a retired ability decides nothing' );
		$this->assertSame( '', ZRO_Vehicles::set_general( '', self::CASEY ), 'and it can be set back to none' );
	}

	public function test_an_ability_kept_under_that_very_key_is_used_without_a_choice(): void {
		$big = $this->vehicle( 'Big trailer' );
		$GLOBALS['zdz_test_options'][ ZRO_Abilities::OPTION ] = array( array( 'key' => ZRO_Vehicles::GENERAL, 'label' => 'Drive', 'group' => 'task', 'order' => 10 ) );
		ZRO_Vehicles::flush();
		$this->assertSame( ZRO_Vehicles::GENERAL, ZRO_Vehicles::general_key() );
		ZRO_DB::set( self::ALEX, ZRO_Vehicles::GENERAL, 'can', '', '', self::CASEY );
		$this->assertTrue( self::ask( self::ALEX, $big )['can'] );
		$this->assertTrue( ZRO_Roles::person_can_filter( null, self::ALEX, ZRO_Vehicles::GENERAL )['can'], 'and answers for itself' );
		ZRO_Vehicles::set_general( '', self::CASEY );
		$this->assertFalse( self::ask( self::ALEX, $big )['can'], 'unless the business said none' );
	}

	public function test_adding_the_ability_from_the_page(): void {
		$k = $this->driving();
		$this->assertSame( array( 'Drive a company vehicle', 'task' ), array( ZRO_Abilities::get( $k )['label'], ZRO_Abilities::get( $k )['group'] ) );
		$this->assertSame( $k, ZRO_Vehicles::set_general( ZRO_Vehicles::GENERAL_ADD, self::CASEY ), 'asked again: the one that is there' );
		$this->assertCount( 1, array_filter( ZRO_Abilities::all(), function ( $a ) { return 'Drive a company vehicle' === $a['label']; } ) );
		foreach ( array( 'gadget', 'gadget__sell', 'nothing', array( 'x' ) ) as $bad ) {
			$r = ZRO_Vehicles::set_general( $bad, self::CASEY );
			$this->assertSame( is_array( $bad ) ? '' : 'no_ability', self::code( $r ), 'an item is sold and installed, not driven' );
		}
		$this->assertStringNotContainsString( ZRO_Vehicles::GENERAL_ADD, implode( array_keys( ZRO_Abilities::all() ) ), 'the page\'s word for "add one" can never be an ability' );
	}

	/* ── marks ────────────────────────────────────────────────────────────────────────────── */

	public function test_a_mark_is_can_or_cannot_and_goes_away_again(): void {
		$big   = $this->vehicle( 'Big trailer' );
		$drive = $this->driving();
		ZRO_DB::set( self::SAM, $drive, 'learning', '', '', self::CASEY );
		$cell = function ( $uid, $key, $level ) { return self::post( 'cell', array( 'user' => $uid, 'ability' => 'vehicle:' . $key, 'level' => $level ) ); };
		$r = $cell( self::SAM, $big, 'cannot' );
		$this->assertSame( array( true, 'cannot', 'Marked Can\'t for Big trailer.' ), array( $r['changed'], $r['cell']['level'], $r['answer']['why'] ), 'a first Can\'t is a mark: no mark would follow the ability' );
		$this->assertNotNull( ZRO_DB::answer( self::SAM, 'vehicle:' . $big ) );
		$this->assertTrue( $cell( self::SAM, $big, 'can' )['answer']['can'] );
		$r = $cell( self::SAM, $big, 'unset' );
		$this->assertSame( array( true, null, 'learning' ), array( $r['changed'], $r['cell'], $r['answer']['level'] ), 'back to the rule' );
		$this->assertNull( ZRO_DB::answer( self::SAM, 'vehicle:' . $big ) );
		$this->assertFalse( $cell( self::SAM, $big, 'unset' )['changed'], 'nothing left to clear' );
		$this->assertSame( 'bad_level', self::code( $cell( self::SAM, $big, 'learning' ) ) );
		$this->assertSame( 'no_vehicle', self::code( $cell( self::SAM, 'trailer_none', 'can' ) ) );
		$this->assertSame( 'no_person', self::code( $cell( self::ROBIN, $big, 'can' ) ) );
		$this->assertSame( 'no_person', self::code( $cell( self::RILEY, $big, 'can' ) ), 'never the shared device' );
	}

	public function test_a_vehicle_mark_never_makes_team_roles_in_use(): void {
		$big = $this->vehicle( 'Big trailer' );
		ZRO_DB::set( self::ALEX, 'vehicle:' . $big, 'can', '', '', self::CASEY );
		$this->assertFalse( ZRO_DB::has_marks(), 'other apps hold work or pay for a missing mark only once people are marked for what they do' );
		ZRO_DB::set( self::ALEX, 'gadget__install', 'can', '', '', self::CASEY );
		$this->assertTrue( ZRO_DB::has_marks() );
		$this->assertSame( array(), ZRO_Roles::who_can_filter( null, 'vehicle:' . $big, array() ), 'and nobody is listed for one' );
	}

	public function test_the_queries_leave_vehicle_marks_out_too(): void {
		ZRO_DB::memory( false );
		$db = new ZDZ_Test_RL_Tables();
		$GLOBALS['wpdb'] = $db;
		$db->mark( self::ALEX, 'vehicle:big', 'can' );
		$this->assertFalse( ZRO_DB::has_marks() );
		$db->mark( self::ALEX, 'gadget__install', 'can' );
		$this->assertTrue( ZRO_DB::has_marks() );
		foreach ( array( 'can', 'cannot', 'can' ) as $l ) {
			$db->mark( self::JORDAN, 'vehicle:big', $l );
		}
		$team = array( self::ALEX, self::JORDAN );
		$this->assertSame( array( 5, 4, 3, 2, 1 ), array_map( 'intval', array_column( ZRO_DB::history( $team, '', 50 ), 'id' ) ) );
		$this->assertSame( array( 2, 1 ), array_map( 'intval', array_column( ZRO_DB::history( $team, '', 50, 0, self::ALEX ), 'id' ) ), 'someone else\'s vehicle marks are left out in the query; one\'s own stay' );
		$this->assertSame( array( 2 ), array_map( 'intval', array_column( ZRO_DB::history( $team, '', 1, 0, self::ALEX ), 'id' ) ), 'so a page is full' );
		$this->assertSame( array( 1 ), array_map( 'intval', array_column( ZRO_DB::history( $team, 'vehicle:big', 50, 2, self::ALEX ), 'id' ) ) );
	}

	public function test_every_change_is_in_the_history(): void {
		$big = $this->vehicle( 'Big trailer', array( 'length_ft' => 20 ) );
		ZRO_Vehicles::edit( $big, array( 'name' => 'Grey trailer', 'assigned_to' => self::ALEX ), self::CASEY );
		ZRO_Vehicles::edit( $big, array( 'on' => 0 ), self::CASEY );
		ZRO_Vehicles::edit( $big, array( 'on' => 0 ), self::CASEY ); // nothing changed: nothing written
		self::post( 'cell', array( 'user' => self::ALEX, 'ability' => 'vehicle:' . $big, 'level' => 'can' ) );
		$h = self::post( 'history', array() )['rows'];
		$this->assertSame( array(
			array( 'Alex Example', 'Grey trailer', 'can', '' ),
			array( '', 'Grey trailer', '', 'Vehicles: Grey trailer: off the list' ),
			array( '', 'Grey trailer', '', 'Vehicles: Grey trailer: renamed from "Big trailer"; assigned to Alex Example' ),
			array( '', 'Grey trailer', '', 'Vehicles: Added Big trailer (Trailer, 20 ft)' ),
		), array_map( function ( $r ) { return array( $r['person'], $r['ability'], $r['to'], $r['detail'] ); }, $h ), 'a mark names the vehicle, not its key' );
		$this->assertCount( 1, self::post( 'history', array( 'user' => self::ALEX, 'ability' => 'vehicle:' . $big ) )['rows'] );
	}

	/* ── the page's requests ──────────────────────────────────────────────────────────────── */

	public function test_adding_and_changing_from_the_page(): void {
		$r = self::post( 'vehicle', array( 'kind' => 'trailer', 'name' => 'Big trailer', 'brand' => 'Example Co', 'length_ft' => '20', 'assigned_to' => (string) self::ALEX, 'on' => '1' ) );
		$this->assertSame( array( 'trailer_big_trailer', 'Added "Big trailer".' ), array( $r['vehicle'], $r['message'] ) );
		$v = self::row( $r['vehicles']['list'], 'trailer_big_trailer' );
		$this->assertSame( array( 20.0, '20 ft', self::ALEX, 'Alex Example', true ), array( $v['length_ft'], $v['length'], $v['assigned_to'], $v['assigned_name'], $v['on'] ) );
		$r = self::post( 'vehicle', array( 'key' => 'trailer_big_trailer', 'length_ft' => '', 'on' => 0 ) );
		$v = self::row( $r['vehicles']['list'], 'trailer_big_trailer' );
		$this->assertSame( array( 'Saved.', 0.0, '', false, self::ALEX, 'Example Co' ), array( $r['message'], $v['length_ft'], $v['length'], $v['on'], $v['assigned_to'], $v['brand'] ), 'only what was sent changes' );
		$this->assertSame( 'no_vehicle', self::code( self::post( 'vehicle', array( 'key' => 'trailer_none', 'name' => 'X' ) ) ) );
		$r = self::post( 'vehicle_rule', array( 'ability' => ZRO_Vehicles::GENERAL_ADD ) );
		$this->assertSame( 'Drive a company vehicle', $r['vehicles']['general']['label'] );
		$this->assertContains( 'Drive a company vehicle', array_column( $r['abilities'], 'label' ), 'the page gets the new ability with it' );
	}

	public function test_someone_who_left_the_team_keeps_the_vehicle_until_it_is_given_to_someone_else(): void {
		$big   = $this->vehicle( 'Big trailer', array( 'assigned_to' => self::ALEX ) );
		$small = $this->vehicle( 'Side trailer' );
		$GLOBALS['zdz_test_user_roles'][ self::ALEX ] = array( 'subscriber' );
		$GLOBALS['zdz_test_users']                    = TeamRolesTest::users();
		zro_team( true );
		$r = self::post( 'vehicle', array( 'key' => $big, 'length_ft' => '18', 'assigned_to' => (string) self::ALEX ) );
		$this->assertSame( array( 18.0, self::ALEX, 'Alex Example' ), array( ZRO_Vehicles::get( $big )['length_ft'], ZRO_Vehicles::get( $big )['assigned_to'], self::row( $r['vehicles']['list'], $big )['assigned_name'] ), 'it can still be measured' );
		$this->assertSame( 'no_person', self::code( self::post( 'vehicle', array( 'key' => $small, 'assigned_to' => self::ALEX ) ) ), 'nothing new goes to them' );
		$this->assertFalse( self::ask( self::ALEX, $big )['can'] );
		$this->assertFalse( self::ask( self::JORDAN, $big )['can'], 'and it is not open to everybody meanwhile' );
	}

	public function test_the_ability_that_decides_changes_what_a_person_may_take_at_once(): void {
		$big   = $this->vehicle( 'Big trailer' );
		$drive = $this->driving();
		$r     = self::post( 'cell', array( 'user' => self::ALEX, 'ability' => $drive, 'level' => 'can' ) );
		$this->assertTrue( ( (array) $r['vehicles'] )[ $big ]['can'], 'the reply carries it, so the page is right without a reload' );
		$r = self::post( 'cell', array( 'user' => self::ALEX, 'ability' => $drive, 'level' => 'unset' ) );
		$this->assertFalse( ( (array) $r['vehicles'] )[ $big ]['can'] );
		$r = self::post( 'cell', array( 'user' => self::ALEX, 'ability' => 'gadget__sell', 'level' => 'can' ) );
		$this->assertNull( $r['vehicles'], 'another ability says nothing about vehicles' );
	}

	public function test_copying_a_person_does_not_copy_their_vehicles(): void {
		$big = $this->vehicle( 'Big trailer' );
		ZRO_DB::set( self::ALEX, 'vehicle:' . $big, 'can', '', '', self::CASEY );
		ZRO_DB::set( self::ALEX, 'gadget__sell', 'can', '', '', self::CASEY );
		$this->assertSame( 1, self::post( 'copy', array( 'from' => self::ALEX, 'to' => self::JORDAN ) )['changed'] );
		$this->assertNull( ZRO_DB::answer( self::JORDAN, 'vehicle:' . $big ) );
	}

	/* ── who sees what ────────────────────────────────────────────────────────────────────── */

	public function test_a_person_sees_the_vehicles_in_use_and_never_who_has_one(): void {
		$big   = $this->vehicle( 'Big trailer', array( 'assigned_to' => self::JORDAN ) );
		$small = $this->vehicle( 'Side trailer' );
		$off   = $this->vehicle( 'Old van', array( 'kind' => 'van', 'on' => 0 ) );
		$this->driving();
		ZRO_DB::set( self::ALEX, 'vehicle:' . $small, 'can', '', '', self::CASEY );
		$this->as_user( self::ALEX );
		$g    = ZRO_REST::grid( new WP_REST_Request() );
		$list = $g['vehicles']['list'];
		$this->assertSame( array( $big, $small ), array_column( $list, 'key' ), 'one off the list is not on the page' );
		$this->assertSame( array( 'someone', '' ), array_column( $list, 'assigned' ) );
		$json = json_encode( $g['vehicles'] );
		foreach ( array( 'Jordan', 'assigned_to', 'assigned_name', 'Old van', '"add":"Drive' ) as $never ) {
			$this->assertStringNotContainsString( $never, $json );
		}
		$may = (array) $g['vehicles']['may'];
		$this->assertSame( array( self::ALEX ), array_keys( $may ), 'their own answers only' );
		$this->assertSame( array( false, true ), array( $may[ self::ALEX ][ $big ]['can'], $may[ self::ALEX ][ $small ]['can'] ) );
		$this->assertSame( array( '', 'Drive a company vehicle' ), array( $g['vehicles']['general']['key'], $g['vehicles']['general']['label'] ), 'the ability by name, not by key' );
		$this->as_user( self::JORDAN );
		$g = ZRO_REST::grid( new WP_REST_Request() );
		$this->assertSame( array( 'yours', '' ), array_column( $g['vehicles']['list'], 'assigned' ) );
		$this->assertSame( 'Big trailer is assigned to you.', ( (array) $g['vehicles']['may'] )[ self::JORDAN ][ $big ]['why'] );
	}

	public function test_the_admin_tier_sees_all_of_it(): void {
		$big = $this->vehicle( 'Big trailer', array( 'assigned_to' => self::JORDAN ) );
		$off = $this->vehicle( 'Old van', array( 'kind' => 'van', 'on' => 0 ) );
		ZRO_DB::set( self::ALEX, $this->driving(), 'can', '', '', self::CASEY );
		ZRO_DB::set( self::SAM, 'vehicle:' . $big, 'can', '', '', self::CASEY );
		$g   = ZRO_REST::grid( new WP_REST_Request() );
		$may = (array) $g['vehicles']['may'];
		$this->assertSame( array( $off, $big ), array_column( $g['vehicles']['list'], 'key' ) );
		$this->assertSame( array( self::JORDAN, 'Jordan Example' ), array( self::row( $g['vehicles']['list'], $big )['assigned_to'], self::row( $g['vehicles']['list'], $big )['assigned_name'] ) );
		$this->assertCount( 5, $may, 'everyone on the team; the shared device has no row' );
		$this->assertSame( 'Big trailer is assigned to them.', $may[ self::JORDAN ][ $big ]['why'] );
		foreach ( $may as $pid => $vs ) {
			foreach ( $vs as $k => $a ) {
				$one = ZRO_Vehicles::may_take( $pid, $k, self::CASEY );
				$this->assertSame( array( $one['can'], $one['why'] ), array( $a['can'], $a['why'] ), "the page, read in one query, agrees with the single question: $pid $k" );
			}
		}
	}

	public function test_what_other_apps_get(): void {
		$big   = $this->vehicle( 'Big trailer', array( 'brand' => 'Example Co', 'length_ft' => 20, 'assigned_to' => self::JORDAN ) );
		$small = $this->vehicle( 'Side trailer', array( 'on' => 0 ) );
		$this->vehicle( 'White truck', array( 'kind' => 'truck' ) );
		$l = ZRO_Vehicles::filter_list( array( 'an older answer' ), array( 'kind' => 'trailer', 'for' => self::JORDAN ) );
		$this->assertSame( array( array( 'key' => $big, 'kind' => 'trailer', 'kind_label' => 'Trailer', 'name' => 'Big trailer', 'brand' => 'Example Co', 'length_ft' => 20.0, 'on' => true, 'assigned' => 'yours', 'may' => true, 'why' => 'Big trailer is assigned to you.' ) ), $l );
		$l = ZRO_Vehicles::filter_list( null, array( 'kind' => 'trailer', 'for' => self::ALEX, 'off' => true ) );
		$this->assertSame( array( $big, $small ), array_column( $l, 'key' ) );
		$this->assertSame( array( 'someone', '' ), array_column( $l, 'assigned' ) );
		$this->assertStringNotContainsString( 'Jordan', json_encode( $l ) );
		$this->assertCount( 2, ZRO_Vehicles::filter_list( null ), 'every kind in use, with no arguments' );
		$this->assertArrayNotHasKey( 'may', ZRO_Vehicles::filter_list( null, array( 'for' => 0 ) )[0] );
		$this->assertSame( array(), ZRO_Vehicles::filter_list( null, array( 'kind' => 'boat' ) ) );
		foreach ( array( 'x', array( 'kind' => array( 'trailer' ), 'for' => array( 1 ) ) ) as $odd ) {
			$this->assertCount( 2, ZRO_Vehicles::filter_list( null, $odd ), 'arguments that are none' );
		}
	}

	/* ── words ────────────────────────────────────────────────────────────────────────────── */

	public function test_lengths_are_kept_in_feet_and_written_in_the_businesss_units(): void {
		$this->assertSame( array( '20 ft', '18.5 ft', '' ), array( ZRO_Vehicles::length_words( 20 ), ZRO_Vehicles::length_words( 18.5 ), ZRO_Vehicles::length_words( 0 ) ) );
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => 'United Kingdom' ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( '6.1 m', '6 m' ), array( ZRO_Vehicles::length_words( 20 ), ZRO_Vehicles::length_words( 19.7 ) ) );
		$r = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Too long', 'length_ft' => 90 ), self::CASEY );
		$this->assertStringContainsString( '24.4 m', $r->get_error_message(), 'the limit too' );
	}

	public function test_a_name_is_plain_text_of_a_bounded_length(): void {
		$v = ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => "Van\n<b>one</b>" . str_repeat( 'é', 60 ) ), self::CASEY );
		$this->assertSame( 40, mb_strlen( $v['name'] ) );
		$this->assertStringStartsWith( 'Van <b>one</b>é', $v['name'], 'kept as typed: the page escapes it' );
		$this->assertLessThanOrEqual( 40, strlen( $v['key'] ) );
		$this->assertMatchesRegularExpression( '/\A[a-z][a-z0-9_]*\z/', $v['key'] );
	}
}
