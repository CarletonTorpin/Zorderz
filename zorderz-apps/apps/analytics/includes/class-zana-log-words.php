<?php
/**
 * ZANA_Log_Words: a failure, in words that may stand in the server's log. Another system's error text can repeat what it was
 * asked: a customer's name, an address, a whole page. So the log gets what kind of failure it was, its number, and what is
 * general in its words; never a name, a question, or an answer.
 *
 *   why( $e )     "RuntimeException HTTP 503: Billing read failed"
 *   plain( $s )   "Contact 'Example Homes' was not found for 42"  =>  "Contact was not found for"
 *   ref( $s )     "len=14 #3fa9c1": to tell two of them apart
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Log_Words {

	/** A capital is kept only where such a sentence begins with one of these: "Example Homes was not found" begins with a name. */
	const FIRST = 'The|An?|This|You|Your|Invalid|No|Not|Missing|Unable|Cannot|Could|Must|Duplicate|Unknown|Bad|Too|Rate|Internal|Service|Server|Request|Method|Resource|Field|Parameter|Value|User|Error|Access|Authentication|Unauthorized|Forbidden|Contact|Customer|Client|Invoice|Estimate|Lead|Account|Token|Timeout|Connection|Operation|Failed|Billing|Database|Incorrect|Data|Lost|Lock|Out|Deadlock|Table|Column|Only|CRM|SQL|MySQL|RPC|HTTP|JSON|API';

	public static function plain( $s ): string {
		$s = is_scalar( $s ) ? (string) $s : '';
		if ( 1 !== preg_match( '//u', $s ) || 1 === preg_match( '/<\w[^>]*>/', $s ) ) {
			return '';   // no text, or a page
		}
		$s = (string) preg_replace( array( '/&(?:quot|#0?39|#x27);/i', '/\(?\bHTTP \d{3}\b\)?/', '/"[^"]*"|\'[^\']*\'|`[^`]*`|\x{201c}[^\x{201d}]*\x{201d}/u', '/["\'`].*$/su', '/\S*[@\d]\S*/u' ), array( '"', ' ', ' ', ' ', ' ' ), $s );
		$out = array();
		foreach ( array_slice( (array) preg_split( '/\s+/u', trim( $s ), -1, PREG_SPLIT_NO_EMPTY ), 0, 30 ) as $i => $w ) {
			if ( 1 !== preg_match( '/^\W*\p{Lu}/u', $w ) || 1 === preg_match( '/^\W*(?:' . ( 0 === $i ? self::FIRST : 'CRM|SQL|MySQL|RPC|HTTP|JSON|API' ) . ')\W*$/u', $w ) ) {
				$out[] = $w;
			}
		}
		return trim( substr( (string) preg_replace( '/\(\s*\)|[(:;,\s]+$/', '', implode( ' ', $out ) ), 0, 160 ) );
	}

	/** @param \Throwable|mixed $e a failure, or another system's own words about one */
	public static function why( $e ): string {
		$m    = $e instanceof \Throwable ? $e->getMessage() : ( is_scalar( $e ) ? (string) $e : '' );
		$code = 1 === preg_match( '/\bHTTP (\d{3})\b|\berrno"?[ :=]+"?(\d{3,5})\b/', $m, $x ) ? ( '' !== $x[1] ? 'HTTP ' . $x[1] : 'errno ' . $x[2] ) : '';
		$said = self::plain( $m );
		$head = trim( ( $e instanceof \Throwable ? get_class( $e ) : '' ) . ' ' . $code );
		return '' === $said ? ( '' !== $head ? $head : 'no reason given' ) : ( '' !== $head ? $head . ': ' : '' ) . $said;
	}

	public static function ref( $s ): string {
		$s = is_scalar( $s ) ? (string) $s : '';
		return 'len=' . strlen( $s ) . ( '' !== $s ? ' #' . substr( hash( 'sha256', function_exists( 'wp_salt' ) ? wp_salt( 'nonce' ) . $s : $s ), 0, 6 ) : '' );
	}
}
