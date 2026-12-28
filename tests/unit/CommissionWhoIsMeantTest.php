<?php
/**
 * Whose commission is asked for (ZCC_ZANA_Bridge): a name typed right, a part of one, one that was mistyped or misheard, and
 * who is told the names it could be. A guess is asked about and never worked out.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
foreach ( array( 'period', 'statement' ) as $zcc_who_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_who_part . '.php';
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-name-match.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-party.php';

final class CommissionWhoIsMeantTest extends TestCase {

	protected function setUp(): void {
		ZCC_Test_World::set_up();
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$GLOBALS['zdz_test_user_meta'][104] = array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 5 );
		$this->people( array( ZCC_Test_World::ALEX => 'Alex Morgan', ZCC_Test_World::JORDAN => 'Jordan Sample', 104 => 'Morgan Blake', ZCC_Test_World::STAFF => 'Jorden Porch' ) );
	}

	protected function tearDown(): void {
		$this->people( null );
		ZCC_Test_World::tear_down();
	}

	private function people( ?array $names ): void {
		$memo = new ReflectionProperty( 'ZDZ_Party', 'memo' );
		$memo->setAccessible( true );
		$rows = array();
		foreach ( (array) $names as $id => $name ) {
			$rows[] = array( 'id' => $id, 'name' => $name, 'initials' => implode( '', array_map( static function ( $w ) { return $w[0]; }, explode( ' ', $name ) ) ), 'shown' => '', 'role' => '', '_email' => 'x@example.com' );
		}
		$memo->setValue( null, null === $names ? array() : array( 'base' => $rows ) );
		ZDZ_Compensation::flush_code_cache();
	}

	private static function who( string $typed, int $as = ZCC_Test_World::ADMIN ): array {
		$m = new ReflectionMethod( 'ZCC_ZANA_Bridge', 'resolve_subject' );
		$m->setAccessible( true );
		return $m->invoke( null, $typed, $as );
	}

	private static function ask( string $typed ): array {
		return ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => $typed, 'period' => '2026-01' ) );
	}

	public function test_a_name_that_is_surely_somebodys(): void {
		foreach ( array( 'Jordan Sample', 'jordan sample', 'sample', "Jordan Sample's", "sample\u{2019}s", 'JS', "JS's" ) as $typed ) {
			$this->assertSame( ZCC_Test_World::JORDAN, self::who( $typed )['party_id'], $typed );
		}
	}

	public function test_a_mistyped_name_is_asked_about_and_nothing_is_worked_out(): void {
		foreach ( array( 'Jordn Sample', 'Jordan Sampel', 'Sampple', 'Jordan S.' ) as $typed ) {
			$this->assertSame( array( 'party_id' => 0, 'display_name' => '', 'near' => array( 'Jordan Sample' ) ), self::who( $typed ), $typed );
		}
		$a = self::ask( 'Jordn Sample' );
		$this->assertTrue( $a['success'] );
		$this->assertSame( 'Nobody is called "Jordn Sample" here. Did you mean Jordan Sample?', $a['message'] );
		$this->assertArrayNotHasKey( 'amount', $a );
	}

	public function test_a_name_of_several_is_asked_with_their_names(): void {
		$this->assertStringContainsString( 'Alex Morgan, Morgan Blake. Who do you mean?', self::ask( 'Morgan' )['message'] );
		$this->assertSame( array( 'Alex Morgan', 'Morgan Blake' ), self::who( 'Morgen' )['near'] );
	}

	public function test_nobody_without_a_plan_is_offered_and_a_stranger_is_nobody(): void {
		$this->assertSame( array( 'Jordan Sample' ), self::who( 'Jordann' )['near'], 'Jorden has no plan' );
		$this->assertSame( array( 'Jordan Sample' ), self::who( 'Jord' )['near'], 'nor by a part of the name' );
		$this->assertSame( array(), self::who( 'Robin Devin' )['near'] );
		$this->assertStringContainsString( 'Say their full name', self::ask( 'Robin Devin' )['message'] );
	}

	/** Names of colleagues are offered to somebody who may ask about others; to anybody else a name that is nobody's says no more than that. */
	public function test_who_may_not_ask_about_others_is_told_no_name(): void {
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ALEX;
		foreach ( array( 'Jordn Sample', 'Morgan' ) as $typed ) {
			$m = self::ask( $typed )['message'];
			$this->assertStringContainsString( 'Say their full name', $m );
			$this->assertStringNotContainsString( 'Jordan', $m );
			$this->assertStringNotContainsString( 'Blake', $m );
		}
	}

	public function test_a_refusal_does_not_complete_a_name(): void {
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ALEX;
		$a = self::ask( 'sample' );
		$this->assertTrue( $a['denied'] );
		$this->assertStringNotContainsString( 'Jordan', (string) wp_json_encode( $a ) );
	}
}
