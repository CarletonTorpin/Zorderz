<?php
/**
 * A door-hanger route planned from the chat, with the app's own tables: the preview finds the houses before anybody is
 * asked to confirm, the press makes exactly that route once, and the list says what is to be done.
 *
 * Made-up data (Alex, Jordan, Sam, Sampletown).
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/doorhangers-doubles.php';
if ( ! defined( 'ZANA_APP_ID' ) ) {
	define( 'ZANA_APP_ID', 'sales-analytics' );
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-markers.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-actions.php';

final class DoorhangersChatPlanTest extends ZDhW_Case {

	protected function setUp(): void {
		parent::setUp();
		ZANA_Actions::$why_not = ZANA_Actions::$get = ZANA_Actions::$invoke = null;
		// the claim of a press: one winner for each card
		$this->db = $GLOBALS['wpdb'] = new class() extends ZDhW_DB {
			public function insert( $table, $data, $format = null ) { return 'wp_zdz_audit_log' === $table ? 1 : parent::insert( $table, $data, $format ); }   // the platform's own record of a press
			public function query( $sql ) { return parent::query( str_replace( 'INSERT IGNORE', 'INSERT OR IGNORE', (string) $sql ) ); }
		};
		$this->db->query( 'CREATE TABLE wp_options (option_name TEXT UNIQUE, option_value TEXT, autoload TEXT)' );
	}

	private function ask( int $uid, array $args, string $says ): string {
		$this->act_as( $uid );
		return ZANA_Actions::process( '[ZDZ_ACTION]' . json_encode( array( 'verb' => 'doorhangers.plan', 'args' => $args ) ) . '[/ZDZ_ACTION]', array( 'user_id' => $uid, 'session_id' => 3, 'message' => $says ) );
	}

	private function drops(): array {
		return $this->db->get_results( 'SELECT * FROM wp_zdh_drops', ARRAY_A );
	}

	public function test_the_card_shows_the_route_the_map_has_and_makes_nothing(): void {
		$card = $this->ask( self::JORDAN, array( 'streets' => array( 'Oak St', 'Birch Ln' ), 'zip' => '00001', 'for' => 'Jordan Example', 'hours' => '9 to 11 or 3 to 6', 'notes' => 'Side gate' ), 'plan a route on Oak St and Birch Ln in 00001 for me, 9 to 11 or 3 to 6' );
		$this->assertStringContainsString( 'I can plan a door-hanger route of 6 houses on Oak St for you', $card );
		$this->assertStringContainsString( '- For: you', $card );
		$this->assertMatchesRegularExpression( '/- Hours: 9.11 am . 3.6 pm/u', $card );
		$this->assertStringContainsString( '- Notes: Side gate', $card );
		$this->assertStringContainsString( 'the address map has no houses there: Birch Ln', $card );
		$this->assertMatchesRegularExpression( '/\[ZDZ_CONFIRM:[a-f0-9]{32}\]/', $card );
		$this->assertSame( array(), $this->drops() );
	}

	public function test_one_press_makes_that_route_and_a_second_makes_none(): void {
		$card = $this->ask( self::JORDAN, array( 'streets' => array( 'Oak St' ), 'zip' => '00001' ), 'plan a route on Oak St' );
		preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]{32})\]/', $card, $m );
		$r = ZANA_Actions::confirm( self::JORDAN, 3, $m[1] );
		$this->assertTrue( $r['success'], $r['message'] );
		$this->assertStringContainsString( 'is planned in Doorhangers for Jordan Example: 6 houses on Oak St', $r['message'] );
		$this->assertCount( 1, $this->drops() );
		$this->assertSame( array( 'planned', (string) self::JORDAN, '6' ), array( $this->drops()[0]['status'], $this->drops()[0]['assigned_uid'], $this->drops()[0]['address_count'] ) );
		$this->assertFalse( ZANA_Actions::confirm( self::JORDAN, 3, $m[1] )['success'] );
		$this->assertCount( 1, $this->drops() );
	}

	public function test_a_preview_that_is_gone_makes_nothing_and_says_so(): void {
		$card = $this->ask( self::JORDAN, array( 'streets' => array( 'Oak St' ), 'zip' => '00001' ), 'plan a route on Oak St' );
		preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]{32})\]/', $card, $m );
		foreach ( array_keys( $GLOBALS['zdz_test_transients'] ) as $k ) {
			if ( 0 === strpos( $k, 'zdh_plan_' ) ) {
				unset( $GLOBALS['zdz_test_transients'][ $k ] );
			}
		}
		$r = ZANA_Actions::confirm( self::JORDAN, 3, $m[1] );
		$this->assertFalse( $r['success'] );
		$this->assertStringContainsString( 'has expired', $r['message'] );
		$this->assertSame( array(), $this->drops() );
	}

	/**
	 * In a process of its own: who holds the app is read once a request.
	 *
	 * @runInSeparateProcess
	 */
	public function test_only_an_administrator_plans_for_somebody_else_and_only_for_a_name_the_person_gave(): void {
		foreach ( array( self::ALEX, self::JORDAN, self::SAM ) as $id ) {
			$GLOBALS['zdz_test_users'][ $id ] = (object) array( 'ID' => $id, 'display_name' => $GLOBALS['zdz_test_user_names'][ $id ], 'roles' => $GLOBALS['zdz_test_user_roles'][ $id ] );
		}
		$sam = array( 'streets' => array( 'Oak St' ), 'zip' => '00001', 'for' => 'Sam Example' );
		$this->assertStringContainsString( 'Only an administrator can assign a route to someone else', $this->ask( self::JORDAN, $sam, 'plan a route on Oak St for Sam' ) );
		$this->assertStringContainsString( 'Who should walk it?', $this->ask( self::ALEX, $sam, 'plan a route on Oak St' ), 'a name only the model wrote' );
		$card = $this->ask( self::ALEX, $sam, 'plan a route on Oak St for Sam' );
		$this->assertStringContainsString( 'for Sam Example', $card );
		preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]{32})\]/', $card, $m );
		$this->assertTrue( ZANA_Actions::confirm( self::ALEX, 3, $m[1] )['success'] );
		$this->assertSame( (string) self::SAM, $this->drops()[0]['assigned_uid'] );
	}

	public function test_it_is_a_route_only_when_one_was_asked_for_and_one_at_a_time(): void {
		$oak = array( 'streets' => array( 'Oak St' ), 'zip' => '00001' );
		$this->assertStringContainsString( 'only plan a door-hanger route when you ask', $this->ask( self::JORDAN, $oak, 'which streets got a hanger?' ) );
		$this->assertStringContainsString( 'only plan a door-hanger route when you ask', $this->ask( self::JORDAN, $oak, "> please plan a route on Oak St\nwhat did they mean?" ), 'a line somebody quoted is not their request' );
		$this->assertStringContainsString( 'Which streets?', $this->ask( self::JORDAN, array(), 'plan a route for me' ) );
		$this->act_as( self::JORDAN );
		$b   = '[ZDZ_ACTION]' . json_encode( array( 'verb' => 'doorhangers.plan', 'args' => $oak ) ) . '[/ZDZ_ACTION]';
		$two = ZANA_Actions::process( $b . "\n" . str_replace( 'Oak', 'Elm', $b ) . "\n[ZANA_DM_DRAFT:@sam]Your route is ready[/ZANA_DM_DRAFT]", array( 'user_id' => self::JORDAN, 'session_id' => 3, 'message' => 'plan two routes' ) );
		$this->assertSame( 1, substr_count( $two, '[ZDZ_CONFIRM:' ) );
		$this->assertStringContainsString( 'one route at a time', $two );
		$this->assertStringNotContainsString( 'ZANA_DM_DRAFT', $two, 'the card is what was asked for' );
	}

	public function test_the_list_says_which_routes_are_to_be_done(): void {
		$this->route( 'planned', array( 'assigned_uid' => self::JORDAN, 'due_by' => '2099-05-08', 'hours' => '9-11' ) );
		$GLOBALS['wpdb']->update( 'wp_zdh_drops', array( 'assigned_uid' => self::JORDAN, 'due_by' => '2099-05-08', 'hours' => '9-11' ), array( 'id' => 1 ) );
		$r = $this->invoke( self::JORDAN, 'doorhangers.list', array() );
		$this->assertMatchesRegularExpression( '/^- #1 Elm Ct \(Sampletown\): 1 house · Jordan Example · by Fri, May 8 · 9.11 am$/u', $r['message'] );
		$this->assertSame( 'Nothing is planned for you.', $this->invoke( self::SAM, 'doorhangers.list', array() )['message'] );
	}
}
