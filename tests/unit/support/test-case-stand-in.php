<?php
/**
 * Stands in for PHPUnit's TestCase in a script that runs without PHPUnit: the shared set-ups are written as a test's.
 * A class of our own, because class_alias() takes one of PHP's own (stdClass) only from PHP 8.3 on.
 *
 * @package Zorderz\Tests
 */

class ZDZ_Test_Case_Stand_In {}
class_alias( 'ZDZ_Test_Case_Stand_In', 'PHPUnit\Framework\TestCase' );
