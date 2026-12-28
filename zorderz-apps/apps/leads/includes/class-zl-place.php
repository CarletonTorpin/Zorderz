<?php
/**
 * ZL_Place: a customer's place and phone, the way the business's country writes them.
 *
 * A lead's row keeps its place as one line, "City, REGION POSTCODE", put together from the billing address (line()). The
 * service area is asked by the postal code in it, and the CRM is given its parts. Postal codes are read by ZDZ_Postcode, for
 * every app alike.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Place {

	/** Countries where a phone is ten digits with one way to write it. */
	const TEN_DIGITS = array( 'US', 'CA' );

	/** The business's country, as a two-letter code. */
	public static function country(): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'country' ) ? (string) ZDZ_Business_Profile::country() : 'US';
	}

	/** What the country calls a postal code: "ZIP code", "postcode". */
	public static function postcode_word(): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'postcode_word' ) ? (string) ZDZ_Business_Profile::postcode_word() : __( 'postal code', 'zorderz' );
	}

	/** "Springfield, IL 62704" from the parts of a billing address; what is missing is left out. */
	public static function line( string $city, string $region, string $postcode ): string {
		$out = trim( $city );
		if ( '' !== trim( $region ) ) {
			$region = trim( $region );
			$out   .= ( '' !== $out ? ', ' : '' ) . ( strlen( $region ) <= 3 ? strtoupper( $region ) : $region );
		}
		if ( '' !== trim( $postcode ) ) {
			$out .= ( '' !== $out ? ' ' : '' ) . trim( $postcode );
		}
		return $out;
	}

	/** A postal code as a key, the way the business's country writes one (ZDZ_Postcode::key()). */
	public static function postal_key( string $postcode, string $country = '' ): string {
		return ZDZ_Postcode::key( $postcode, $country );
	}

	/** What a map of postal codes says about a key, or '' (ZDZ_Postcode::in_map(): outside a ZIP country an area may be named by how its codes begin). */
	public static function in_map( string $key, array $map, string $country = '' ): string {
		return ZDZ_Postcode::in_map( $key, $map, $country );
	}

	/** A place line in parts, for the CRM: { city, state, postalCode }, each only when it is there. */
	public static function parts( string $line, string $country = '' ): array {
		return ZDZ_Postcode::parts( $line, $country );
	}

	/** A phone number as the CRM should show it: "(555) 555-0190" where numbers have ten digits, else as it was written. */
	public static function phone( $phone, string $country = '' ): string {
		$phone = is_string( $phone ) ? trim( $phone ) : '';
		if ( '' === $phone || ! in_array( '' !== $country ? $country : self::country(), self::TEN_DIGITS, true ) ) {
			return $phone;
		}
		$d = (string) preg_replace( '/[^0-9]/', '', $phone );
		$d = 11 === strlen( $d ) && '1' === $d[0] ? substr( $d, 1 ) : $d;
		if ( 10 === strlen( $d ) ) {
			return '(' . substr( $d, 0, 3 ) . ') ' . substr( $d, 3, 3 ) . '-' . substr( $d, 6, 4 );
		}
		return 7 === strlen( $d ) ? substr( $d, 0, 3 ) . '-' . substr( $d, 3, 4 ) : $phone;
	}
}
