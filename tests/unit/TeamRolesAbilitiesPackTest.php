<?php
/**
 * The business's own abilities in an Identity Pack: org.yml `team_roles.abilities`.
 *
 *   - Preview writes nothing; apply writes through the page's own checks; revert puts back what was there and takes out
 *     what the pack added.
 *   - An ability is matched by its key, else by its name; only the values the pack names change; a retired one comes back.
 *   - A mark, and the ability that decides about vehicles, may name one the same pack adds.
 *   - An entry that fails a check is refused whole.
 *   - What someone changed or used after the pack stays, and the revert says so.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TeamRolesVehiclesPackTest.php'; // its stubs and the pack reader
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/team-roles/includes/class-zro-abilities-pack.php';

final class TeamRolesAbilitiesPackTest extends TestCase {

	const ALEX  = 21; // sales, AA
	const SAM   = 23; // tech, SS
	const CASEY = 25; // owner, CC

	private $root;

	protected function setUp(): void {
		$people = array( self::ALEX => array( 'zdz_sales', 'Alex', 'AA' ), self::SAM => array( 'zdz_tech', 'Sam', 'SS' ), self::CASEY => array( 'zdz_owner', 'Casey', 'CC' ) );
		$GLOBALS['zdz_test_options'] = array();
		foreach ( $people as $id => $p ) {
			$GLOBALS['zdz_test_user_roles'][ $id ] = array( $p[0] );
			$GLOBALS['zdz_test_user_names'][ $id ] = $p[1];
			$GLOBALS['zdz_test_user_meta'][ $id ]  = array( 'zdz_user_initials' => $p[2] );
		}
		$GLOBALS['zdz_test_users']        = TeamRolesTest::users();
		$GLOBALS['zdz_test_current_user'] = self::CASEY;
		$this->root                       = sys_get_temp_dir() . '/zdz-pack-abilities-' . getmypid() . '-' . mt_rand();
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

	private static function plain(): array {
		return array_filter( ZRO_Abilities::all( true ), function ( $a ) { return 'item' !== $a['group']; } );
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
		ZRO_Abilities::add( 'Roof work', 'site', '', self::CASEY );
		ZRO_Abilities::add( 'Old task', 'task', '', self::CASEY );
		ZRO_Abilities::retire( 'old_task', true, self::CASEY );
		$before = self::plain();
		$this->file( 'org', "team_roles:\n  driving_ability: drive-van\n  abilities:\n    - { key: heavy-lifting, label: \"Heavy lifting\", group: site }\n    - { key: drive-van, label: \"Drive the van\", group: task, job_role: installer }\n    - { label: \"Tidy up\", group: task }\n    - { label: \"ROOF work\" }\n    - { key: old_task, label: \"Old task, again\" }\n" );
		$this->file( 'parties', "people:\n  - initials: SS\n    team_roles:\n      abilities:\n        heavy-lifting: learning\n        old_task: can\n" );

		$p = ZDZ_Identity_Pack::preview( 'example-co' );
		$this->assertSame( array(), $p['errors'] );
		$this->assertSame( array(), $p['refused'] );
		$this->assertSame( array( '(not on the list)', 'Heavy lifting (Site conditions)' ), self::change( $p, 'team_roles.abilities.heavy-lifting' ) );
		$this->assertSame( array( '(not on the list)', 'Drive the van (Tasks, installer)' ), self::change( $p, 'team_roles.abilities.drive-van' ) );
		$this->assertSame( array( 'Old task (Tasks); not in use', 'Old task, again (Tasks)' ), self::change( $p, 'team_roles.abilities.old_task' ) );
		$this->assertSame( array( '(none)', 'Drive the van' ), self::change( $p, 'team_roles.driving_ability' ), 'the same pack adds it' );
		$this->assertSame( array( '(not marked)', 'learning' ), self::change( $p, 'people.SS.heavy-lifting' ) );
		$this->assertSame( $before, self::plain(), 'a preview writes nothing' );

		$this->assertTrue( ZDZ_Identity_Pack::apply( 'example-co', true )['ok'] );
		$now = self::plain();
		$this->assertSame( array( 'roof_work', 'heavy-lifting', 'old_task', 'drive-van', 'tidy_up' ), array_keys( $now ), 'the keys the pack chose, and one made from the name' );
		$this->assertSame( array( 'ROOF work', 'site' ), array( $now['roof_work']['label'], $now['roof_work']['group'] ), 'matched by its name; its group stays' );
		$this->assertSame( array( false, 'installer' ), array( $now['old_task']['retired'], $now['drive-van']['job_role'] ) );
		$this->assertSame( 'drive-van', ZRO_Vehicles::general_key() );
		$this->assertSame( array( 'learning', 'can' ), array( ZRO_DB::answer( self::SAM, 'heavy-lifting' )['level'], ZRO_DB::answer( self::SAM, 'old_task' )['level'] ) );
		$this->assertSame( array(), ZDZ_Identity_Pack::preview( 'example-co' )['changes'], 'applied: nothing left to change' );

		ZDZ_Identity_Pack::revert();
		$this->assertSame( $before, self::plain() );
		$this->assertSame( '', ZRO_Vehicles::general_key() );
		$this->assertNull( ZRO_DB::answer( self::SAM, 'heavy-lifting' ) );
		$this->assertArrayNotHasKey( ZRO_Abilities_Pack::APPLIED_OPTION, $GLOBALS['zdz_test_options'] );
	}

	public function test_what_is_refused_is_refused_whole(): void {
		ZRO_Abilities::add( 'Roof work', 'site', '', self::CASEY );
		$item = array_key_first( ZRO_Abilities::items() );
		$this->file( 'org', "team_roles:\n  abilities:\n    - { key: no_group, label: \"No group\" }\n    - { key: no_name, group: task }\n    - { key: Bad Key, label: Bad, group: task }\n    - { key: two__under, label: Under, group: task }\n"
			. "    - { key: $item, label: \"An item\", group: task }\n    - { key: as_item, label: \"As an item\", group: item }\n    - { key: other, label: \"Roof work\", group: site }\n    - { key: a_step, label: Step, group: task, job_role: juggler }\n"
			. "    - { key: site_step, label: \"Site step\", group: site, job_role: installer }\n    - { key: site_type, label: \"Site type\", group: site, type: installs }\n    - { key: twice, label: Twice, group: task }\n    - { key: twice, label: \"Twice again\", group: task }\n    - { key: fine, label: Fine, group: task, colour: red }\n" );
		$p    = ZDZ_Identity_Pack::preview( 'example-co' );
		$want = array();
		foreach ( array( 'no_group', 'no_name', 'Bad Key', 'two__under', $item, 'as_item', 'other', 'a_step', 'site_step', 'site_type', 'twice' ) as $k ) {
			$want[] = 'team_roles.abilities.' . $k;
		}
		$this->assertEqualsCanonicalizing( $want, array_column( $p['refused'], 'path' ) );
		$this->assertContains( 'org: team_roles.abilities.fine.colour', $p['unconsumed'] );
		ZDZ_Identity_Pack::apply( 'example-co', true );
		$this->assertSame( array( 'roof_work', 'twice', 'fine' ), array_keys( self::plain() ) );
	}

	public function test_what_someone_changed_or_used_since_stays(): void {
		$this->file( 'org', "team_roles:\n  abilities:\n    - { key: used, label: Used, group: task }\n    - { key: renamed, label: Renamed, group: task }\n    - { key: untouched, label: Untouched, group: task }\n" );
		$this->file( 'parties', "people:\n  - initials: SS\n    team_roles:\n      abilities: { untouched: can, used: can }\n" );
		ZDZ_Identity_Pack::apply( 'example-co', true );
		ZRO_DB::set( self::ALEX, 'used', 'can', '', '', self::CASEY );
		ZRO_Abilities::edit( 'renamed', 'Called something else', null, null, self::CASEY );
		$msg = implode( ' ', ZDZ_Identity_Pack::revert()['messages'] );
		$this->assertStringContainsString( 'changed or used since the pack, so left as they are: Used, Called something else', $msg );
		$this->assertSame( array( 'used', 'renamed' ), array_keys( self::plain() ), 'the one nobody touched is taken out again, with the pack\'s own mark' );
		$this->assertSame( array( 'used' ), array_keys( ZRO_DB::answers_for( array( self::ALEX ) )[ self::ALEX ] ) );
		$this->assertNull( ZRO_DB::answer( self::SAM, 'used' ) );
	}

	public function test_a_pack_that_says_nothing_about_abilities_changes_none(): void {
		ZRO_Abilities::add( 'Roof work', 'site', '', self::CASEY );
		$before = $GLOBALS['zdz_test_options'][ ZRO_Abilities::OPTION ];
		$this->file( 'org', "team_roles:\n  abilities: []\n" );
		$this->assertSame( array(), ZDZ_Identity_Pack::preview( 'example-co' )['changes'] );
		ZDZ_Identity_Pack::apply( 'example-co', true );
		ZDZ_Identity_Pack::revert();
		$this->file( 'org', "team_roles:\n  abilities: { key: big }\n" );
		$this->assertSame( array( 'team_roles.abilities' ), array_column( ZDZ_Identity_Pack::preview( 'example-co' )['refused'], 'path' ), 'not a list' );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'][ ZRO_Abilities::OPTION ] );
	}

	public function test_the_shipped_example(): void {
		$GLOBALS['zdz_test_filters']['zdz_identity_pack_paths'] = function () { return array( dirname( __DIR__, 2 ) . '/zorderz/identity-packs' ); };
		$GLOBALS['zdz_test_user_meta'][ self::SAM ]['zdz_user_initials'] = 'SE';
		zro_team( true );
		$p = ZDZ_Identity_Pack::preview( 'example-business' );
		$this->assertSame( array( '(not on the list)', 'Heavy lifting (Site conditions)' ), self::change( $p, 'team_roles.abilities.heavy-lifting' ) );
		$this->assertSame( array( '(not marked)', 'learning' ), self::change( $p, 'people.SE.heavy-lifting' ) );
	}
}
