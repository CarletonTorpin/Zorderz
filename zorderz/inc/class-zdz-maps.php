<?php
/**
 * ZDZ_Maps — the map service the apps' address links open.
 *
 * The page builds a map link from an address in one place, window.zdzMapsUrl()
 * (theme assets/js/app.js), which the chat's addresses and the jobs pages use too.
 * This class is the server's half: it holds the services' base addresses and hands
 * them to the page. The defaults are Apple Maps on an Apple device and Google Maps
 * elsewhere (the script holds the same ones, for a page this never reached); a
 * business that uses another service sends its own on the filter
 *
 *   apply_filters( 'zdz_maps_providers', <defaults> )
 *
 * SECURITY: every base is a whole https:// address that ends at its query
 * parameter, and the page appends only an encodeURIComponent()-escaped address.
 * No scheme is ever derived from data, so a crafted address cannot become a
 * javascript:/data: link.
 *
 * WHERE A LINK LANDS. Apple Maps looks words up near wherever the DEVICE thinks it
 * is, and a device without GPS guesses that from its network, sometimes in another
 * country. So a link that knows the house's checked map point pins it (applePin,
 * applePinDirections), with the address as its label; one that has only words says
 * the business's country after them (country()), when the business has given one.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Maps {

	/**
	 * Core default provider base-URLs, keyed by device family + intent.
	 * Each value is a complete https:// prefix; the client concatenates the
	 * encodeURIComponent()-escaped address onto it. Keys mirror the branches in
	 * window.zdzMapsUrl() exactly.
	 */
	const CORE_DEFAULTS = array(
		'appleSearch'      => 'https://maps.apple.com/?q=',
		'appleDirections'  => 'https://maps.apple.com/?daddr=',
		'googleSearch'     => 'https://www.google.com/maps/search/?api=1&query=',
		'googleDirections' => 'https://www.google.com/maps/dir/?api=1&destination=',
	);

	/**
	 * The links that pin a checked point, for the same two intents on an Apple device: whole addresses in which {point}
	 * is "lat,lng" and {label} the escaped address. (These are the forms every version of Maps in use understands.)
	 */
	const PINS = array(
		'applePin'           => 'https://maps.apple.com/?ll={point}&q={label}',
		'applePinDirections' => 'https://maps.apple.com/?daddr={point}',
	);

	/** Each pinned form's words-only sibling: a business that changes one without giving the other gets no pinned form. */
	const PIN_OF = array( 'applePin' => 'appleSearch', 'applePinDirections' => 'appleDirections' );

	/** Countries that write a house number after the street's name ("Musterstrasse 12"). */
	const NUMBER_LAST = array( 'AR', 'AT', 'BE', 'BR', 'CH', 'CL', 'CO', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'GR', 'HR', 'HU', 'IS', 'IT', 'LT', 'LV',
		'MX', 'NL', 'NO', 'PE', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'TR', 'UY' );

	/**
	 * Resolve the provider base-URLs: the Core defaults, run through the
	 * `zdz_maps_providers` filter so an Identity Pack or a business's plugin can swap
	 * the maps service. Any missing key falls back to its Core default, so a
	 * partial override can never produce an empty base. The two pinned forms (PINS)
	 * follow the business's choice: once it sends addresses to another service, a pin
	 * goes nowhere else, so its form is '' (the words are used) until it gives one.
	 *
	 * Pure aside from the one filter — safe to call anywhere, and callable under
	 * a no-WP harness (returns the Core defaults when apply_filters is absent).
	 *
	 * @return array<string,string> the four base-URLs, keyed as CORE_DEFAULTS, and the two of PINS.
	 */
	public static function providers(): array {
		$defaults = self::CORE_DEFAULTS;
		$providers = function_exists( 'apply_filters' )
			? apply_filters( 'zdz_maps_providers', $defaults )
			: $defaults;
		if ( ! is_array( $providers ) ) {
			$providers = $defaults;
		}
		// Merge over defaults so every key is always present and non-empty.
		$out = $defaults;
		foreach ( $defaults as $k => $_ ) {
			if ( isset( $providers[ $k ] ) && is_string( $providers[ $k ] ) && '' !== $providers[ $k ] ) {
				$out[ $k ] = $providers[ $k ];
			}
		}
		foreach ( self::PINS as $k => $form ) {
			$own       = isset( $providers[ $k ] ) && is_string( $providers[ $k ] ) && 0 === strpos( $providers[ $k ], 'https://' ) && false !== strpos( $providers[ $k ], '{point}' );
			$changed   = $out[ self::PIN_OF[ $k ] ] !== $defaults[ self::PIN_OF[ $k ] ];
			$out[ $k ] = $own ? $providers[ $k ] : ( $changed ? '' : $form );
		}
		return $out;
	}

	/**
	 * The business's country, for an address given as words: [ 'name' => 'United States', 'known' => [ every country name
	 * an address may already end with, lower case, without dots ] ], or [] when the business has not said its country
	 * (Contact → Address → Country). Nothing is guessed: the wrong country is worse than none.
	 *
	 * @return array{name?:string,known?:string[]}
	 */
	public static function country(): array {
		$said = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) preg_replace( '/\s+/', ' ', (string) ZDZ_Business_Profile::get( 'contact.address.country', '' ) ) ) : '';
		if ( '' === $said ) {
			return array();
		}
		$names = ZDZ_Business_Profile::COUNTRY_NAMES;
		$up    = strtoupper( $said );
		if ( strlen( str_replace( '.', '', $up ) ) <= 3 ) {   // "US", "U.S.A.", "GB": Maps is told the name
			$code = $names[ $up ] ?? ( 'UK' === $up ? 'GB' : $up );
			$full = array_search( $code, $names, true );
			if ( false === $full ) {
				return array();
			}
			$said = ucwords( strtolower( $full ) );
		}
		$known = array();
		foreach ( array_merge( array_keys( $names ), array( $said ) ) as $n ) {
			$known[] = strtolower( str_replace( '.', '', $n ) );
		}
		return array( 'name' => $said, 'known' => array_values( array_unique( $known ) ) );
	}

	/** Does the business's country write a house number after the street's name? */
	public static function number_last(): bool {
		return class_exists( 'ZDZ_Business_Profile' ) && in_array( ZDZ_Business_Profile::country(), self::NUMBER_LAST, true );
	}

	/**
	 * Locale street-grammar EXTENSION for the chat address linkifier, keyed
	 * `strong` / `weak` / `first` (each an array of street-type tokens; `first`
	 * holds the words written BEFORE the street's name).
	 * The linkifier has a default of common words and takes each key given here in
	 * place of it. When the business's region adds street-first words
	 * (the knowledge pack's addresses.street_first_words, read by
	 * ZDZ_Sealed::street_first_words()), `first` carries the full list; the
	 * `zdz_street_grammar` filter can set any key. Empty by default => the JS
	 * defaults stand unchanged.
	 *
	 * @return array<string,array<int,string>> grammar overrides, or [] for none.
	 */
	public static function street_grammar(): array {
		$grammar = array();
		if ( class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'street_first_words' ) ) {
			$first = ZDZ_Sealed::street_first_words();
			if ( array_diff( $first, ZDZ_Sealed::STREET_FIRST ) ) {
				$grammar['first'] = array_values( array_map( static function ( $w ) {
					return mb_convert_case( $w, MB_CASE_TITLE, 'UTF-8' );
				}, $first ) );
			}
		}
		$grammar = function_exists( 'apply_filters' )
			? apply_filters( 'zdz_street_grammar', $grammar )
			: $grammar;
		return is_array( $grammar ) ? $grammar : array();
	}

	/** Register the client-config emitter. Self-boots when WordPress is present. */
	public static function boot(): void {
		if ( function_exists( 'add_action' ) ) {
			// Priority 20 so it runs AFTER the theme has enqueued zdz-app-js.
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'emit_config' ), 20 );
		}
	}

	/**
	 * Attach window.zdzMapsProviders (and window.zdzMapsCountry, when the business
	 * has said its country) just before the theme app script runs, so
	 * window.zdzMapsUrl() (and every surface reusing it) sees the business's
	 * choice. A no-op on any page where zdz-app-js is not enqueued.
	 */
	public static function emit_config(): void {
		if ( ! function_exists( 'wp_add_inline_script' ) || ! function_exists( 'wp_json_encode' ) ) {
			return;
		}
		$json = wp_json_encode( self::providers() );
		if ( ! is_string( $json ) || '' === $json ) {
			return;
		}
		$script  = 'window.zdzMapsProviders = ' . $json . ';';
		$country = wp_json_encode( self::country() );
		if ( is_string( $country ) && '[]' !== $country ) {
			$script .= ' window.zdzMapsCountry = ' . $country . ';';
		}
		// Only attach a street-grammar override when a pack actually supplies one.
		$grammar = self::street_grammar();
		if ( ! empty( $grammar ) ) {
			$gjson = wp_json_encode( $grammar );
			if ( is_string( $gjson ) && '' !== $gjson ) {
				$script .= ' window.zdzStreetGrammar = ' . $gjson . ';';
			}
		}
		wp_add_inline_script( 'zdz-app-js', $script, 'before' );
	}
}

// Self-boot (schema/behaviour only; no data). Guarded for the no-WP harness.
if ( function_exists( 'add_action' ) ) {
	ZDZ_Maps::boot();
}
