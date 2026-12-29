<?php
/**
 * A person's role, and what the Audit Log says of it: who did it, to whom, and only the rows that were asked for. A role
 * that is taken away first and followed by another one later takes its apps with it all the same.
 *
 * @package Zorderz\Tests
 */

final class RolesAndTheLogTest extends ZDZ_Database_Case {

	private static function ask( string $method, string $path, array $body = array(), array $query = array() ): array {
		$req = new WP_REST_Request( $method, '/zorderz/v1/' . $path );
		if ( $body ) {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( wp_json_encode( $body ) );
		}
		foreach ( $query as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return (array) rest_do_request( $req )->get_data();
	}

	private static function rows( array $query = array() ): array {
		return self::ask( 'GET', 'admin/audit-log', array(), $query )['data']['items'];
	}

	private static function apps( int $uid ): array {
		$apps = (array) get_user_meta( $uid, 'zdz_allowed_apps', true );
		sort( $apps );
		return $apps;
	}

	public function test_a_role_taken_away_takes_its_apps_when_the_next_one_comes(): void {
		$new = $this->person( 'Tia New', 'zdz_tech' );
		$ben = $this->person( 'Ben Two', 'zdz_sales' );
		$had = self::apps( $ben );
		get_userdata( $ben )->set_role( '' );
		$this->assertSame( $had, self::apps( $ben ), 'the list stays while there is no role' );
		$this->assertSame( 'zdz_sales', get_user_meta( $ben, 'zdz_role_before', true ) );
		get_userdata( $ben )->set_role( 'zdz_tech' );
		$this->assertSame( self::apps( $new ), self::apps( $ben ) );
		$this->assertSame( '', get_user_meta( $ben, 'zdz_role_before', true ) );

		$own = self::apps( $ben );
		update_user_meta( $ben, 'zdz_allowed_apps', array_merge( $own, array( 'zdz-given-by-hand' ) ) );
		get_userdata( $ben )->set_role( '' );
		get_userdata( $ben )->set_role( 'zdz_tech' );
		$this->assertContains( 'zdz-given-by-hand', self::apps( $ben ), 'the same role again changes nothing' );
	}

	public function test_the_log_names_who_did_it_and_whom_it_was_done_to(): void {
		$boss = $this->person( 'Bo Boss', 'administrator' );
		$mo   = $this->person( 'Mo Mover', 'zdz_shop' );
		wp_set_current_user( $boss );
		self::ask( 'POST', "admin/users/$mo", array( 'role' => 'zdz_sales' ) );
		self::ask( 'POST', "admin/users/$mo/permissions", array( 'allowed_apps' => array( 'zdz-notes' ) ) );
		$rows = self::rows( array( 'action' => 'role_change' ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Bo Boss', $rows[0]['user_name'] );
		$this->assertMatchesRegularExpression( '/^Role of Mo Mover changed from .+ to .+$/', $rows[0]['detail'] );
		$this->assertStringNotContainsString( 'zdz_', $rows[0]['detail'] );
		$this->assertSame( $mo, json_decode( $rows[0]['meta_json'], true )['about'] );
		$this->assertSame( array( 'permission_change', 'role_change' ), array_column( self::rows( array( 'user_id' => $mo ) ), 'action' ), 'what was done to somebody is on their own list' );
		$this->assertSame( array( 'permission_change', 'role_change' ), array_column( self::rows( array( 'user_id' => $boss ) ), 'action' ) );
		$rows = self::rows( array( 'action' => 'permission_change' ) );
		$this->assertSame( array( 'Bo Boss', 'Apps of Mo Mover changed' ), array( $rows[0]['user_name'], $rows[0]['detail'] ) );
	}

	public function test_the_log_shows_the_kind_that_was_asked_for(): void {
		$boss = $this->person( 'Bo Boss', 'administrator' );
		wp_set_current_user( $boss );
		ZDZ_Admin_Dashboard::log_action( $boss, 'role_change', 'Role changed from zdz_shop to zdz_sales' );   // as rows were before: the person it was done to
		ZDZ_Admin_Dashboard::log_action( $boss, 'bug_reported', 'something else' );
		$this->assertGreaterThan( 1, count( self::rows() ) );
		$this->assertSame( array( 'bug_reported' ), array_column( self::rows( array( 'action' => 'bug_reported' ) ), 'action' ) );
		$this->assertSame( array( 'bug_reported' ), array_column( self::rows( array( 'action_type' => 'bug_reported' ) ), 'action' ) );
		$this->assertSame( array( 'Not kept (about Bo Boss)' ), array_column( self::rows( array( 'action' => 'role_change' ) ), 'user_name' ) );
	}

	public function test_a_quarter_is_as_long_as_it_is(): void {
		$this->assertSame( array( 90, 91, 91, 92, 92, 92 ), array(
			ZDZ_User_Goals::period_length_days( 'quarter', '2027-01-01' ),
			ZDZ_User_Goals::period_length_days( 'quarter', '2028-01-01' ),
			ZDZ_User_Goals::period_length_days( 'quarter', '2027-04-01' ),
			ZDZ_User_Goals::period_length_days( 'quarter', '2027-07-01' ),
			ZDZ_User_Goals::period_length_days( 'quarter', '2027-10-01' ),
			ZDZ_User_Goals::period_length_days( 'quarter', '2026-10-01' ),
		) );
	}
}
