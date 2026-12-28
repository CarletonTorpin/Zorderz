<?php
/**
 * A business of one person: whoever runs everything can give a job to themselves (ZJOB_Jobs::assignable_people), also when
 * nobody else is there; a team keeps the rule that a job goes to somebody else. An Identity Pack can say so
 * (rules.yml jobs.solo_operator).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/messaging-test-doubles.php';
if ( ! class_exists( 'WP_User' ) ) {
	class WP_User {
		public $ID           = 0;
		public $roles        = array();
		public $user_email   = '';
		public $display_name = '';
		public $user_login   = '';
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
$zjob_one_root = dirname( __DIR__, 2 );
require_once $zjob_one_root . '/zorderz/inc/class-zdz-party.php';
require_once $zjob_one_root . '/zorderz/inc/class-zdz-hierarchy.php';
foreach ( array( 'jobs', 'project-orders', 'my-next', 'project-people', 'parcels', 'sign-homes', 'ask-finished', 'pack' ) as $zjob_one_file ) {
	require_once $zjob_one_root . '/zorderz-apps/apps/jobs/includes/class-zjob-' . $zjob_one_file . '.php';
}

final class JobsOnePersonTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options']    = array();
		$GLOBALS['zdz_test_user_roles'] = array( 5 => array( 'administrator' ), 7 => array( 'zdz_tech' ), 6 => array( 'zdz_general' ) );
		$GLOBALS['zdz_test_user_names'] = array( 5 => 'Alex Example', 7 => 'Jordan Sample', 6 => 'Shared Device' );
		$this->people( 5, 7, 6 );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_users'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_names'] );
		$GLOBALS['zdz_test_options'] = array();
		$this->flush();
	}

	private function flush(): void {
		$r = new ReflectionProperty( 'ZDZ_Party', 'memo' );
		$r->setAccessible( true );
		$r->setValue( null, array() );
	}

	/** Who has an account here. */
	private function people( int ...$ids ): void {
		$GLOBALS['zdz_test_users'] = array_map( static function ( $id ) {
			$u               = new WP_User();
			$u->ID           = $id;
			$u->display_name = $GLOBALS['zdz_test_user_names'][ $id ];
			$u->user_email   = 'user' . $id . '@example.com';
			$u->roles        = $GLOBALS['zdz_test_user_roles'][ $id ];
			return $u;
		}, $ids );
		$this->flush();
	}

	public function test_on_a_team_a_job_goes_to_somebody_else(): void {
		$this->assertFalse( ZJOB_Jobs::solo() );
		$this->assertSame( array( array( 'id' => 7, 'name' => 'Jordan Sample' ) ), ZJOB_Jobs::assignable_people( 5 ), 'neither the person themselves nor the shared device' );
	}

	public function test_where_nobody_else_is_there_a_job_goes_to_oneself_without_any_setting(): void {
		$this->assertFalse( ZJOB_Jobs::solo() );
		$me = array( array( 'id' => 5, 'name' => 'Me (Alex Example)', 'me' => true ) );
		$this->people( 5 );
		$this->assertSame( $me, ZJOB_Jobs::assignable_people( 5 ) );
		$this->people( 5, 6 );
		$this->assertSame( $me, ZJOB_Jobs::assignable_people( 5 ), 'a shared device is nobody' );
		$this->assertSame( array( array( 'id' => 5, 'name' => 'Alex Example' ) ), ZJOB_Jobs::assignable_people( 6 ), 'the device itself is never offered' );
	}

	public function test_who_runs_everything_can_give_a_job_to_themselves(): void {
		update_option( 'zjob_solo_operator', 1 );
		$me = array( 'id' => 5, 'name' => 'Me (Alex Example)', 'me' => true );
		$this->assertSame( array( $me, array( 'id' => 7, 'name' => 'Jordan Sample' ) ), ZJOB_Jobs::assignable_people( 5 ), 'first, and once' );
		$this->people( 5 );
		$this->assertSame( array( $me ), ZJOB_Jobs::assignable_people( 5 ), 'also when nobody else is there' );
		$this->people( 6 );
		$this->assertSame( array(), ZJOB_Jobs::assignable_people( 6 ), 'never the shared device' );
		$this->assertSame( array(), ZJOB_Jobs::assignable_people( 0 ) );
	}

	public function test_a_job_given_to_oneself_can_be_done_from_beginning_to_end(): void {
		$job = array( 'id' => 1, 'assigned_user_id' => 7, 'created_by' => 5, 'status' => 'pending_close' );
		$this->assertFalse( ZJOB_Jobs::self_attest_allowed( $job, 7 ), 'on a team the other person signs it off' );
		update_option( 'zjob_solo_operator', 1 );
		$own = array( 'created_by' => 7 ) + $job;
		$this->assertTrue( ZJOB_Jobs::actor_can_self_schedule( 7, $own ) );
		$this->assertTrue( ZJOB_Jobs::self_attest_allowed( $own, 7 ) );
		$this->assertFalse( ZJOB_Jobs::actor_can_close( 7, $own ), 'and it never counts as signed off by two' );
	}

	/** A job somebody else made: on a team its time is theirs as the business has it, and signing it off never is. */
	public function test_who_sets_the_time_is_the_business_s_to_say(): void {
		$job = array( 'id' => 1, 'assigned_user_id' => 7, 'created_by' => 5, 'status' => 'open' );
		$this->assertSame( array( 'ask', 'own', 'office' ), array_keys( ZJOB_Set_Time::choices() ) );
		foreach ( array( '' => true, 'ask' => true, 'own' => true, 'office' => false, 'nonsense' => true ) as $rule => $may ) {
			update_option( 'zjob_time_rule', $rule );
			$this->assertSame( $may, ZJOB_Jobs::actor_can_self_schedule( 7, $job ), "'$rule', a job without a time" );
			$this->assertTrue( ZJOB_Jobs::actor_can_self_schedule( 5, $job ), "'$rule', whoever made it" );
			$this->assertFalse( ZJOB_Jobs::actor_can_schedule( 7, $job ), 'whoever does it is not in charge of it' );
			$this->assertFalse( ZJOB_Jobs::actor_can_close( 7, $job ) );
			$this->assertFalse( ZJOB_Jobs::actor_can_self_schedule( 6, array( 'assigned_user_id' => 6 ) + $job ), 'never the shared device' );
			$this->assertFalse( ZJOB_Jobs::actor_can_self_schedule( 7, array( 'status' => 'done' ) + $job ), 'work that is done needs no time' );
		}
		update_option( 'zjob_time_rule', 'office' );
		$this->assertSame( 'office', ZJOB_Set_Time::schedule_rule( 'ask' ), 'the Schedule keeps to it, too' );
		update_option( 'zjob_solo_operator', 1 );
		$this->assertSame( array( 'own', 'free' ), array( ZJOB_Set_Time::rule(), ZJOB_Set_Time::schedule_rule( 'ask' ) ), 'one person asks nobody' );
	}

	public function test_an_identity_pack_says_who_sets_the_time(): void {
		$files = array( 'rules' => array( 'jobs' => array( 'time_rule' => 'office' ) ) );
		$kept  = ZJOB_Pack::snapshot( $files );
		$row   = ZJOB_Pack::preview( $files )[0];
		$this->assertSame( array( 'jobs.time_rule', '(none)', 'office' ), array( $row['path'], $row['from'], $row['to'] ) );
		ZJOB_Pack::apply( $files );
		$this->assertSame( 'office', ZJOB_Set_Time::rule() );
		ZJOB_Pack::restore( $kept );
		$this->assertSame( 'ask', ZJOB_Set_Time::rule() );
		foreach ( array( 'boss', true, array( 'ask' ) ) as $no ) {
			$plan = ZJOB_Pack::plan( array( 'rules' => array( 'jobs' => array( 'time_rule' => $no ) ) ) );
			$this->assertSame( array( 'rules.jobs.time_rule' ), array_column( $plan['refused'], 'path' ) );
			$this->assertArrayNotHasKey( 'zjob_time_rule', $plan['write'] );
		}
	}

	public function test_an_identity_pack_turns_it_on_and_a_revert_off_again(): void {
		$files = array( 'rules' => array( 'jobs' => array( 'solo_operator' => true ) ) );
		$kept  = ZJOB_Pack::snapshot( $files );
		$row   = ZJOB_Pack::preview( $files )[0];
		$this->assertSame( array( 'jobs.solo_operator', '(none)', 'on' ), array( $row['path'], $row['from'], $row['to'] ) );
		ZJOB_Pack::apply( $files );
		$this->assertTrue( ZJOB_Jobs::solo() );
		$this->assertSame( array(), ZJOB_Pack::preview( $files ), 'nothing is left to change' );
		update_option( 'zjob_solo_operator', '1' );
		$this->assertSame( array(), ZJOB_Pack::preview( $files ), 'as a database gives it back, it is the same setting' );
		ZJOB_Pack::restore( $kept );
		$this->assertFalse( ZJOB_Jobs::solo() );
		$this->assertSame( array( 'rules.jobs.solo_operator' ), array_column( ZJOB_Pack::plan( array( 'rules' => array( 'jobs' => array( 'solo_operator' => 'yes' ) ) ) )['refused'], 'path' ) );
	}
}
