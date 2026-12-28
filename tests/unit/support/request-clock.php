<?php
/**
 * Every test starts a request of its own. Several classes count the time they have left from the moment the request
 * arrived ($_SERVER['REQUEST_TIME_FLOAT']); in a test run that moment is the start of the whole run, so a slow machine,
 * or a longer suite, would make them stop short with "no time left".
 *
 * @package Zorderz\Tests
 */

final class Zdz_Test_Request_Clock implements PHPUnit\Runner\BeforeTestHook, PHPUnit\Runner\AfterLastTestHook {

	/** @var array the run's own times, for PHPUnit's last line */
	private $run = array();

	public function __construct() {
		foreach ( array( 'REQUEST_TIME', 'REQUEST_TIME_FLOAT' ) as $k ) {
			$this->run[ $k ] = $_SERVER[ $k ] ?? null;
		}
	}

	public function executeBeforeTest( string $test ): void {
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		$_SERVER['REQUEST_TIME']       = time();
	}

	public function executeAfterLastTest(): void {
		foreach ( $this->run as $k => $v ) {
			$_SERVER[ $k ] = $v;
		}
	}
}
