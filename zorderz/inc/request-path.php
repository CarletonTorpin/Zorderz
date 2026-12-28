<?php
/**
 * The site's own addresses: the asked-for one below the home address ("/vault/x" both on example.com and on
 * example.com/team), and a word to the administrator where WordPress is set to addresses the customer pages cannot have.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zdz_request_path' ) ) {
	/**
	 * @param string|null $uri an address or a path; this request's when null.
	 * @return string a path that starts with "/"; "/" for the home page itself.
	 */
	function zdz_request_path( ?string $uri = null ): string {
		$uri  = $uri ?? ( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- its path is only compared with fixed ones by the callers; never printed or stored here
		$path = '/' . ltrim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && ( $path === $home || 0 === strpos( $path, $home . '/' ) ) ) {
			$path = '/' . ltrim( substr( $path, strlen( $home ) ), '/' );
		}
		return $path;
	}
}

if ( ! function_exists( 'zdz_is_well_known_request' ) ) {
	/**
	 * A health check, or a check before a certificate is issued ("/.well-known/acme-challenge/…"): the sign-in page lets it
	 * by. Only at the start of the address, where such a request has it: "?x=/.well-known/" on any other address is not one.
	 *
	 * @param string|null $uri this request's address when null.
	 */
	function zdz_is_well_known_request( ?string $uri = null ): bool {
		$uri = $uri ?? ( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only its beginning is compared with fixed text; never printed or stored
		return 0 === strpos( $uri, '/.well-known/' );
	}
}

if ( ! function_exists( 'zdz_plain_links_notice' ) ) {
	/**
	 * With WordPress's "Plain" permalinks the app itself works, and a customer who opens an estimate's link gets the team's
	 * sign-in page: nothing else would tell.
	 */
	function zdz_plain_links_notice(): void {
		if ( '' !== (string) get_option( 'permalink_structure', '' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>Zorderz:</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'Links for customers (estimates, agreements, receipts, and shared documents) do not open on this site: whoever follows one gets the sign-in page. WordPress is set to "Plain" permalinks. Choose "Post name" and save.', 'zorderz' ),
			esc_url( admin_url( 'options-permalink.php' ) ),
			esc_html__( 'Open the permalink settings', 'zorderz' )
		);
	}
	add_action( 'admin_notices', 'zdz_plain_links_notice' );
}
