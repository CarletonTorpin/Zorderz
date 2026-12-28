<?php
/**
 * The company's vehicles in an Identity Pack: org.yml `team_roles` and the marks for them in parties.yml.
 *
 *   - Preview writes nothing; apply writes through the page's own checks; revert puts back what was there and takes out
 *     what the pack added.
 *   - A vehicle is matched by its key, else by its name; only the values the pack names change.
 *   - An entry that fails a check is refused whole. One whose person can't be found is never added for everybody instead.
 *   - A mark may name a vehicle the same pack adds. Can and cannot only.
 *   - What someone changed after the pack stays, and the revert says so.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WrittenByAPackAppsTest.php'; // its WordPress stubs, the pack reader and the apps' classes
require_once __DIR__ . '/TeamRolesVehiclesTest.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/team-roles/includes/class-zro-vehicles-pack.php';

final class TeamRolesVehiclesPackTest extends TestCase {

	const ALEX   = 21; // sales, AA
	const JORDAN = 22; // sales, JJ
	const SAM    = 23; // tech, SS
	const RILEY  = 24; // the shared device, RR
	const CASEY  = 25; // owner, CC

	private $root;

	protected function setUp(): void {
		$people = array( self::ALEX => array( 'zdz_sales', 'Alex', 'AA' ), self::JORDAN => array( 'zdz_sales', 'Jordan', 'JJ' ), self::SAM => array( 'zdz_tech', 'Sam', 'SS' ), self::RILEY => array( 'zdz_general', 'Riley', 'RR' ), self::CASEY => array( 'zdz_owner', 'Casey', 'CC' ) );
		$GLOBALS['zdz_test_options'] = array();
		foreach ( $people as $id => $p ) {
			$GLOBALS['zdz_test_user_roles'][ $id ] = array( $p[0] );
			$GLOBALS['zdz_test_user_names'][ $id ] = $p[1];
			$GLOBALS['zdz_test_user_meta'][ $id ]  = array( 'zdz_user_initials' => $p[2] );
		}
		$GLOBALS['zdz_test_users']        = TeamRolesTest::users();
		$GLOBALS['zdz_test_current_user'] = self::CASEY;
		$this->root                       = sys_get_temp_dir() . '/zdz-pack-vehicles-' . getmypid() . '-' . mt_rand();
		@mkdir( $this->root . '/example-co', 0700, true );
		$root                        = $this->root;
		$GLOBALS['zdz_test_filters'] = array(
			'zdz_identity_pack_paths'     => function () use ( $root ) { return array( $root ); },
			'zdz_identity_pack_consumers' => array( 'ZRO_Pack', 'register' ),
		);
		$this->forget();
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->root . '/example-co/*' ) as $f ) {
			@unlink( $f );
		}
		@rmdir( $this->root . '/example-co' );
		@rmdir( $this->root );
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_names'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_users'], $GLOBALS['zdz_test_current_user'] );
		$this->forget();
		ZRO_DB::memory( false );
		ZRO_Abilities::use_catalog( null );
	}

	private function forget(): void {
		ZRO_DB::memory( true );
		ZRO_Abilities::use_catalog( array( 'TerritoriesTest', 'catalog' ) );
		ZRO_Vehicles::flush();
		ZDZ_Capabilities::flush();
		ZDZ_Business_Profile::flush();
		zro_team( true );
	}

	private function file( string $stem, string $yaml ): void {
		file_put_contents( $this->root . '/example-co/' . $stem . '.yml', $yaml );
	}

	private static function refused( array $p ): array {
		return array_map( function ( $r ) { return $r['file'] . ':' . $r['path']; }, $p['refused'] );
	}

	private static function change( array $p, string $path ): array {
		foreach ( $p['changes'] as $c ) {
			if ( $c['path'] === $path ) {
				return array( $c['from'], $c['to'] );
			}
		}
		return array();
	}

	public function test_round_trip(): void {
		ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'Old van', 'brand' => 'Example Co', 'assigned_to' => self::SAM ), self::CASEY );
		$tow    = ZRO_Abilities::add( 'Tow a trailer', 'task', '', self::CASEY )['key'];
		$before = ZRO_Vehicles::all();
		$this->file( 'org', "team_roles:\n  driving_ability: $tow\n  vehicles:\n    - key: big_trailer\n      kind: trailer\n      name: Big trailer\n      brand: Example Co\n      length_m: 6.1\n      assigned_to: AA\n    - kind: truck\n      name: White truck\n    - name: old VAN\n      in_use: false\n" );
		$this->file( 'parties', "people:\n  - initials: JJ\n    team_roles:\n      vehicles:\n        big_trailer: cannot\n        van_old_van: can\n" );

		$p = ZDZ_Identity_Pack::preview( 'example-co' );
		$this->assertSame( array(), $p['errors'] );
		$this->assertSame( array(), $p['refused'] );
		$this->assertSame( array( '(not on the list)', 'Big trailer (Trailer, Example Co, 20 ft); assigned to Alex' ), self::change( $p, 'team_roles.vehicles.big_trailer' ) );
		$this->assertSame( array( 'Old van (Van, Example Co); assigned to Sam', 'old VAN (Van, Example Co); assigned to Sam; off the list' ), self::change( $p, 'team_roles.vehicles.old VAN' ), 'matched by its name; what the pack does not say stays' );
		$this->assertSame( array( '(none)', 'Tow a trailer' ), self::change( $p, 'team_roles.driving_ability' ) );
		$this->assertSame( array( '(not marked)', 'cannot' ), self::change( $p, 'people.JJ.vehicle:big_trailer' ), 'a mark for a vehicle this pack adds; a first Can\'t is a mark' );
		$this->assertSame( $before, ZRO_Vehicles::all(), 'a preview writes nothing' );

		$this->assertTrue( ZDZ_Identity_Pack::apply( 'example-co', true )['ok'] );
		$now = ZRO_Vehicles::all();
		$this->assertSame( array( 'truck_white_truck', 'van_old_van', 'big_trailer' ), array_keys( $now ), 'the key the pack chose, and one made from the name' );
		$this->assertSame( array( 20.0, self::ALEX, 'Example Co', true ), array( $now['big_trailer']['length_ft'], $now['big_trailer']['assigned_to'], $now['big_trailer']['brand'], $now['big_trailer']['on'] ) );
		$this->assertSame( array( 'old VAN', false, self::SAM ), array( $now['van_old_van']['name'], $now['van_old_van']['on'], $now['van_old_van']['assigned_to'] ) );
		$this->assertSame( $tow, ZRO_Vehicles::general_key() );
		$this->assertSame( 'cannot', ZRO_DB::answer( self::JORDAN, 'vehicle:big_trailer' )['level'] );
		$this->assertSame( array(), ZDZ_Identity_Pack::preview( 'example-co' )['changes'], 'applied: nothing left to change' );

		ZDZ_Identity_Pack::revert();
		$this->assertSame( $before, ZRO_Vehicles::all() );
		$this->assertSame( '', ZRO_Vehicles::general_key() );
		$this->assertArrayNotHasKey( ZRO_Vehicles::GENERAL_OPTION, $GLOBALS['zdz_test_options'], 'never chosen before: never chosen now' );
		$this->assertNull( ZRO_DB::answer( self::JORDAN, 'vehicle:big_trailer' ) );
		$this->assertArrayNotHasKey( ZRO_Vehicles_Pack::APPLIED_OPTION, $GLOBALS['zdz_test_options'] );
	}

	public function test_what_is_refused_is_refused_whole(): void {
		ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'Old van' ), self::CASEY );
		$this->file( 'org', "team_roles:\n  driving_ability: no_such_ability\n  vehicles:\n"
			. "    - { key: for_nobody, name: \"For nobody\", assigned_to: QQ }\n    - { key: for_device, name: \"For the device\", assigned_to: RR }\n    - { key: \"Bad Key\", name: \"Bad key\" }\n    - { key: no_name }\n"
			. "    - { key: boat, kind: boat, name: Boat }\n    - { key: too_long, kind: trailer, name: \"Too long\", length_ft: 300 }\n    - { key: odd_length, kind: trailer, name: Odd, length_m: \"two\" }\n    - { key: another, name: \"Old van\" }\n"
			. "    - { key: twice, name: Twice }\n    - { key: twice, name: \"Twice again\" }\n    - { key: said_maybe, name: Maybe, in_use: maybe }\n    - { key: fine, kind: car, name: Fine, colour: red }\n" );
		$this->file( 'parties', "people:\n  - initials: JJ\n    team_roles:\n      vehicles:\n        fine: learning\n        for_nobody: can\n        van_old_van: maybe\n        twice: can\n" );
		$p    = ZDZ_Identity_Pack::preview( 'example-co' );
		$want = array( 'org:team_roles.driving_ability', 'parties:people.JJ.team_roles.vehicles.fine', 'parties:people.JJ.team_roles.vehicles.for_nobody', 'parties:people.JJ.team_roles.vehicles.van_old_van' );
		foreach ( array( 'for_nobody', 'for_device', 'Bad Key', 'no_name', 'boat', 'too_long', 'odd_length', 'another', 'twice', 'said_maybe' ) as $k ) {
			$want[] = 'org:team_roles.vehicles.' . $k;
		}
		$this->assertEqualsCanonicalizing( $want, self::refused( $p ) );
		$this->assertContains( 'org: team_roles.vehicles.fine.colour', $p['unconsumed'] );
		$r = ZDZ_Identity_Pack::apply( 'example-co', true );
		$this->assertSame( array( 'fine', 'twice', 'van_old_van' ), array_values( array_intersect( array( 'fine', 'twice', 'van_old_van', 'for_nobody', 'for_device', 'another' ), array_keys( ZRO_Vehicles::all() ) ) ) );
		$this->assertCount( 3, ZRO_Vehicles::all(), 'a vehicle whose person can\'t be found is not opened to everybody' );
		$this->assertSame( array( 'vehicle:twice' ), array_keys( ZRO_DB::answers_for( array( self::JORDAN ) )[ self::JORDAN ] ) );
		$this->assertStringContainsString( 'so it is not open to everybody instead', implode( ' ', $r['messages'] ) );
	}

	public function test_what_someone_changed_since_stays(): void {
		ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'Old van' ), self::CASEY );
		$this->file( 'org', "team_roles:\n  vehicles:\n    - { key: big_trailer, kind: trailer, name: \"Big trailer\" }\n    - { key: side_trailer, kind: trailer, name: \"Side trailer\" }\n    - { key: van_old_van, brand: \"Example Co\" }\n" );
		ZDZ_Identity_Pack::apply( 'example-co', true );
		ZRO_Vehicles::edit( 'big_trailer', array( 'assigned_to' => self::ALEX ), self::CASEY );
		$msg = implode( ' ', ZDZ_Identity_Pack::revert()['messages'] );
		$this->assertStringContainsString( 'changed since the pack, so left as they are: Big trailer', $msg );
		$all = ZRO_Vehicles::all();
		$this->assertSame( array( 'van_old_van', 'big_trailer' ), array_keys( $all ), 'the one nobody touched is taken out again' );
		$this->assertSame( array( '', self::ALEX ), array( $all['van_old_van']['brand'], $all['big_trailer']['assigned_to'] ) );
	}

	public function test_a_pack_that_says_nothing_about_vehicles_changes_none(): void {
		ZRO_Vehicles::add( array( 'kind' => 'van', 'name' => 'Old van' ), self::CASEY );
		$before = $GLOBALS['zdz_test_options'][ ZRO_Vehicles::OPTION ];
		$this->file( 'org', "team_roles:\n  vehicles: []\n" );
		$this->assertSame( array(), ZDZ_Identity_Pack::preview( 'example-co' )['changes'] );
		ZDZ_Identity_Pack::apply( 'example-co', true );
		ZDZ_Identity_Pack::revert();
		$this->file( 'org', "team_roles:\n  vehicles: { key: big }\n" );
		$this->assertSame( array( 'org:team_roles.vehicles' ), self::refused( ZDZ_Identity_Pack::preview( 'example-co' ) ), 'not a list' );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'][ ZRO_Vehicles::OPTION ] );
	}

	public function test_the_shipped_example(): void {
		$GLOBALS['zdz_test_filters']['zdz_identity_pack_paths'] = function () { return array( dirname( __DIR__, 2 ) . '/zorderz/identity-packs' ); };
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_user_initials'] = 'AE';
		$GLOBALS['zdz_test_user_meta'][ self::SAM ]['zdz_user_initials']  = 'SE';
		zro_team( true );
		$p = ZDZ_Identity_Pack::preview( 'example-business' );
		$this->assertSame( array( '(not on the list)', 'Van 1 (Van, Blue Harbor); assigned to Alex' ), self::change( $p, 'team_roles.vehicles.van_1' ) );
		$this->assertSame( array( '(not on the list)', 'Service trailer (Trailer, 10 ft)' ), self::change( $p, 'team_roles.vehicles.service_trailer' ) );
		$this->assertSame( array( '(not marked)', 'can' ), self::change( $p, 'people.SE.vehicle:service_trailer' ) );
		$this->assertSame( array(), array_filter( self::refused( $p ), function ( $r ) { return 0 === strpos( $r, 'org:team_roles' ); } ) );
	}
}
