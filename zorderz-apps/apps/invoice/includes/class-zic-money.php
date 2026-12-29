<?php
/**
 * ZIC_Money - the amounts of this app, typed, stored and written.
 *
 * STORED: every amount this app keeps (amount_cents, refunded_cents, application_fee_cents) is in hundredths of the
 * currency's unit, whatever the currency: 5,000 yen is 500000, 120 pounds is 12000, 5.12 dinars is 512. What the card
 * service counts in is its own affair, and only ZIC_Stripe converts (units(), from_units()).
 *
 * WRITTEN: with the currency's own sign and its own number of digits (ZDZ_Business_Profile::minor_digits()): "¥5,000",
 * "£120.00", "KWD 5.120". TYPED: with no more digits than the currency has, and never more than two (a card payment has
 * none finer, in any currency).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Money {

	/** A currency code as three capital letters ("GBP"), or '' when it is none. */
	public static function code( $code ): string {
		$c = strtoupper( trim( is_scalar( $code ) ? (string) $code : '' ) );
		return 1 === preg_match( '/\A[A-Z]{3}\z/', $c ) ? $c : '';
	}

	/** Digits after the decimal mark: 0, 2 or 3. */
	public static function digits( $code ): int {
		$c = self::code( $code );
		return '' !== $c && method_exists( 'ZDZ_Business_Profile', 'minor_digits' ) ? (int) ZDZ_Business_Profile::minor_digits( $c ) : 2;
	}

	/** An amount as people read it: "¥5,000", "£120.00". */
	public static function text( $hundredths, $code ): string {
		$v = (int) $hundredths / 100;
		$d = self::digits( $code );
		if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
			return trim( self::code( $code ) . ' ' . number_format( $v, $d ) );
		}
		return ( $v < 0 ? '-' : '' ) . ZDZ_Business_Profile::sign_for( (string) $code ) . ZDZ_Business_Profile::number( abs( $v ), $d );
	}

	/** The same with its currency's code behind it, once: "£120.00 GBP", "CHF 40.00". For a letter, where a sign alone can be another country's. */
	public static function text_code( $hundredths, $code ): string {
		$t = self::text( $hundredths, $code );
		$c = self::code( $code );
		return '' === $c || false !== strpos( $t, $c ) ? $t : $t . ' ' . $c;
	}

	/** A plain figure, for a file or an input box: "5000", "120.00". */
	public static function plain( $hundredths, $code ): string {
		return number_format( (int) $hundredths / 100, self::digits( $code ), '.', '' );
	}

	/** The step of an input box for amounts of this currency: "1" or "0.01". */
	public static function step( $code ): string {
		return 0 === self::digits( $code ) ? '1' : '0.01';
	}

	/** The smallest amount a card payment is made for: half a unit, or fifty of a currency without cents. In hundredths. */
	public static function least( $code ): int {
		return 0 === self::digits( $code ) ? 5000 : 50;
	}

	/**
	 * What was typed, in hundredths; null when it is no amount of this currency: not a plain number, below zero, or with
	 * more digits than the currency has ("12.50" yen, "5.125" of anything). Never rounded: what is charged is what was typed.
	 */
	public static function read( $typed, $code ): ?int {
		$s = trim( is_scalar( $typed ) ? (string) $typed : '' );
		if ( 1 !== preg_match( '/\A([0-9]{1,12})(?:\.([0-9]*))?\z/', $s, $m ) ) {
			return null;
		}
		$rest = rtrim( $m[2] ?? '', '0' );
		if ( strlen( $rest ) > min( 2, self::digits( $code ) ) ) {
			return null;
		}
		return (int) $m[1] * 100 + (int) str_pad( $rest, 2, '0' );
	}

	/** Why an amount was not taken. */
	public static function refusal( $code ): string {
		$c = self::code( $code );
		if ( 0 === self::digits( $c ) ) {
			/* translators: %s: a currency code */
			return sprintf( __( 'Type a whole amount: %s has no smaller unit.', 'zorderz' ), $c );
		}
		return __( 'Type a plain amount with at most two digits after the point.', 'zorderz' );
	}
}
