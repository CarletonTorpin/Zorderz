<?php
/**
 * ZDZ_Fresh_Page: what a customer reads after pressing a button is the page as it is now.
 *
 * Every page a customer opens by a link (an estimate, an invoice, a payment, a receipt, an agreement, a shared document) says
 * "no-store, private". Some hosts keep pages for signed-out visitors for some minutes all the same. Whoever pressed Approve
 * was then sent back to the same address and read the page from before the press. So:
 *
 *   - after() is the address somebody is sent to after a press: the same page under an address nobody has asked for yet;
 *   - PATHS are the beginnings of those pages. Tools → Zorderz Integration Health asks each for a page of its own twice, from the
 *     administrator's browser, as a visitor. probe() answers it as a customer's page is answered (found, "no-store, private"),
 *     with other words each time: the same words twice are a kept copy. And it says which addresses to ask the host to leave out.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Fresh_Page {

	const ARG   = 'zdz_at';
	const PROBE = 'zdz-probe-';
	const PATHS = array( 'estimate', 'invoice', 'pay', 'receipt', 'agreement', 'vault/l' );

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'probe' ), 0 );
	}

	/** Is this address the health check's own page under one of PATHS? PURE. */
	public static function is_probe( string $address ): bool {
		return false !== strpos( $address, self::PROBE )
			&& 1 === preg_match( '#/(?:' . implode( '|', array_map( 'preg_quote', self::PATHS ) ) . ')/' . self::PROBE . '[a-z0-9]{8,40}/?$#D', (string) strtok( $address, '?#' ) );
	}

	/** Answer the health check. It holds nothing, and is another each time. */
	public static function probe(): void {
		if ( ! self::is_probe( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' ) ) {
			return;
		}
		status_header( 200 );
		nocache_headers();
		header( 'Cache-Control: no-store, private' );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo '<!doctype html><title>Zorderz</title><p>' . esc_html( wp_generate_password( 24, false ) ) . '</p>';
		exit;
	}

	/** The same page, under an address no cache has. Whatever stands behind "#" stays there. PURE but for the clock. */
	public static function after( string $url ): string {
		list( $page, $part ) = explode( '#', $url, 2 ) + array( 1 => null );
		$page = rtrim( (string) preg_replace( '/([?&])' . self::ARG . '=\d*(?:&|$)/', '$1', $page ), '?&' );
		return $page . ( false === strpos( $page, '?' ) ? '?' : '&' ) . self::ARG . '=' . (int) ( microtime( true ) * 1000 ) . ( null === $part ? '' : '#' . $part );
	}
}

ZDZ_Fresh_Page::init();
