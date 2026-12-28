<?php
/**
 * The parts of an opened Project (ZJOB_Project_Parts): each says its own piece, one that fails is left out, and in Privacy
 * View only those that said they may be shown there are asked.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-project-parts.php';

final class JobsProjectPartsTest extends TestCase {

	protected function setUp(): void { ZJOB_Project_Parts::reset(); }
	protected function tearDown(): void { ZJOB_Project_Parts::reset(); }

	public function test_each_part_says_its_own_and_one_that_fails_is_left_out(): void {
		ZJOB_Project_Parts::add( 'people', array(
			'detail' => static function ( array $p, array $jobs, int $uid, array $seen ) { return array( $p['id'], count( $jobs ), $uid, count( $seen ) ); },
			'cards'  => static function ( array $ids, int $uid ) { return array( $ids[1] => array( 'n' => $uid ), 'x' => 'no list' ); },
		) );
		ZJOB_Project_Parts::add( 'sold', array( 'detail' => static function () { throw new RuntimeException( 'x' ); }, 'cards' => static function () { throw new RuntimeException( 'x' ); } ) );
		ZJOB_Project_Parts::add( 'billing', array( 'detail' => static function () { return null; } ) );
		$log = ini_set( 'error_log', '/dev/null' );
		$this->assertSame( array( 'people' => array( '01J', 2, 7, 1 ) ), ZJOB_Project_Parts::detail( array( 'id' => '01J' ), array( 1, 2 ), 7, array( 1 ) ) );
		$this->assertSame( array( '02J' => array( 'people' => array( 'n' => 7 ) ) ), ZJOB_Project_Parts::cards( array( '01J', '02J' ), 7 ) );
		$this->assertSame( array(), ZJOB_Project_Parts::cards( array(), 7 ) );
		ini_set( 'error_log', (string) $log );
		$this->assertTrue( ZJOB_Project_Parts::has( 'sold' ) );
		$this->assertFalse( ZJOB_Project_Parts::has( 'teams' ) );
	}

	public function test_every_class_and_script_of_a_part_has_a_name_on_the_list(): void {
		$dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/';
		foreach ( array_merge( glob( $dir . 'includes/parts/class-zjob-part-*.php' ) ?: array(), glob( $dir . 'assets/js/part-*.js' ) ?: array() ) as $f ) {
			$this->assertContains( preg_replace( '/^(?:class-zjob-)?part-|\.(?:php|js)$/', '', basename( $f ) ), ZJOB_Project_Parts::NAMES, basename( $f ) );
		}
		$this->assertSame( ZJOB_Project_Parts::NAMES, array_values( array_unique( ZJOB_Project_Parts::NAMES ) ) );
	}
}
