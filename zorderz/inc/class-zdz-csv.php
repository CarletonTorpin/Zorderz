<?php
/**
 * ZDZ_Csv — the one way the platform writes a table a spreadsheet will open.
 *
 * A spreadsheet reads a cell that begins with = + - or @ as a formula, and runs it for whoever opens the file. Customers'
 * names, notes and titles are typed by many people, so every text cell of every export goes through cell(): one that
 * would be read as a formula gets an apostrophe before it, which a spreadsheet takes as "this is text". A plain number,
 * negative too, stays a number, and so does a pair of them (a place).
 *
 * put() and line() write a row. They double every quote mark and use no escape character: with PHP's default one, a
 * typed backslash before a quote ends the cell early, and what follows it becomes a cell of its own, past the guard.
 *
 * The Charts screen makes its file in the page (charts.js, downloadCsv()) and follows the same rule.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Csv {

	/** A plain number, or two with a comma between them (a decimal comma, or a place's two numbers). */
	const NUMBERS = '/\A[+-]?\d[\d.]*(?:[eE][+-]?\d+)?(?:, ?[+-]?\d[\d.]*)?\z/';

	/** One cell as text, safe for a spreadsheet. null is an empty cell. */
	public static function cell( $v ): string {
		if ( null === $v || is_array( $v ) || is_object( $v ) ) {
			return '';
		}
		$s = is_bool( $v ) ? ( $v ? '1' : '0' ) : (string) $v;
		return self::is_formula( ltrim( $s, "'" ) ) ? "'" . $s : $s;   // (one that has an apostrophe of its own gets a second, so that read() gives it back)
	}

	/** Would a spreadsheet read this as a formula? Blanks and control marks before the sign do not hide it, nor does a full-width sign. */
	public static function is_formula( string $s ): bool {
		if ( '' === $s || preg_match( self::NUMBERS, $s ) ) {
			return false;
		}
		if ( strspn( $s, "\t\r\n" ) > 0 ) {
			return true;   // some spreadsheets drop these and read what follows
		}
		$at = preg_match( '/\A[\s\x{0000}-\x{001F}\x{007F}\x{00A0}\x{200B}\x{FEFF}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $s );
		return false === $at ? 1 === preg_match( '/\A[\s\x00-\x1F\x7F]*[=+\-@]/', $s ) : 1 === $at;   // false: not UTF-8, so read as bytes
	}

	/** What cell() was given, from a cell of a file that comes back (an import of our own export). */
	public static function read( string $cell ): string {
		return '' !== $cell && "'" === $cell[0] && self::is_formula( ltrim( $cell, "'" ) ) ? substr( $cell, 1 ) : $cell;
	}

	/**
	 * Write one row to an open file or stream.
	 *
	 * @param resource $fh
	 */
	public static function put( $fh, array $cells ): void {
		fputcsv( $fh, array_map( array( __CLASS__, 'cell' ), array_values( $cells ) ), ',', '"', '' );
	}

	/** One row as text, every cell in quote marks. */
	public static function line( array $cells, string $end = "\r\n" ): string {
		$out = array();
		foreach ( $cells as $c ) {
			$out[] = '"' . str_replace( '"', '""', self::cell( $c ) ) . '"';
		}
		return implode( ',', $out ) . $end;
	}
}
