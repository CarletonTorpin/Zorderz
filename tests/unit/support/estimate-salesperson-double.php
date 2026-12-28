<?php
/**
 * Estimates' answer to "who made the estimate of this sale?", for tests of Commission. Loaded only in a process of its own.
 *
 * @package Zorderz\Tests
 */

final class ZEST_Salesperson {
	/** @var array the sales asked about */
	public static $asked = array();
	/** @var array the answer */
	public static $who = array();

	public static function who_sold( array $a ): array {
		self::$asked = $a;
		return self::$who;
	}
}
