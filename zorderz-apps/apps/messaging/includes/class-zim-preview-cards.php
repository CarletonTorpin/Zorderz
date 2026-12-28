<?php
/**
 * The estimate and invoice numbers in a message ("#1234").
 *
 * widget.js draws each as a chip, and an IntersectionObserver asks for it (`zim_preview_ref`) only as it scrolls into
 * view, so opening a long conversation does not ask for every document at once. What a chip shows and who may open the
 * document is ZIM_Doc_Shares.
 *
 * @package Messaging
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIM_Preview_Cards {

	/**
	 * `#` and 3 to 8 digits, with no digit or letter against it, so nothing is found inside a number (1#1234), a
	 * markdown anchor, or an entity ("&#105;"). widget.js uses the same rule.
	 */
	const REF_REGEX = '/(?<![\w#&])#(\d{3,8})(?!\d|[.\/_-][0-9A-Za-z]|:\d)/';   // "#2026/0014" is another document than #2026: it stays text

	/**
	 * Scan a body and return all distinct reference numbers.
	 *
	 * @return int[] Unique numbers, preserving first-seen order.
	 */
	public static function extract_refs( $body ) {
		if ( ! is_string( $body ) || '' === $body ) {
			return array();
		}
		if ( ! preg_match_all( self::REF_REGEX, $body, $m, PREG_SET_ORDER ) ) {
			return array();
		}
		$seen = array();
		foreach ( $m as $hit ) {
			$n = (int) $hit[1];
			if ( $n > 0 && ! isset( $seen[ $n ] ) ) {
				$seen[ $n ] = true;
			}
		}
		return array_keys( $seen );
	}
}
