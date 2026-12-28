<?php
/**
 * wp_parse_url(), for a test that runs without WordPress; loaded only where the function is not there.
 *
 * @package Zorderz\Tests
 */

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}
