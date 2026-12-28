<?php
/**
 * Each test has a request of its own, just begun (support/request-clock.php): a class that counts its time from the
 * request's arrival finds all of it, however long the run has been going.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class RequestClockTest extends TestCase {

	/** @var float|null */
	private static $first = null;

	public function test_the_request_has_just_begun(): void {
		self::$first = (float) $_SERVER['REQUEST_TIME_FLOAT'];
		$this->assertLessThan( 5.0, microtime( true ) - self::$first );
		usleep( 20000 );
	}

	/** @depends test_the_request_has_just_begun */
	public function test_and_so_has_the_next_ones(): void {
		$this->assertGreaterThan( self::$first + 0.01, (float) $_SERVER['REQUEST_TIME_FLOAT'] );
		$this->assertLessThan( 5, abs( time() - (int) $_SERVER['REQUEST_TIME'] ) );
	}
}
