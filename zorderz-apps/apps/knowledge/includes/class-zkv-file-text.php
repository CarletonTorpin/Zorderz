<?php
/**
 * ZKV_File_Text — the words of a Word document, of a workbook, and of a plain text file.
 *
 * Word: paragraphs, table cells, tabs, and line breaks stay apart, and what was deleted or belongs to a field is left out.
 * A workbook: every sheet, row by row, with its figures, not only its words. Plain text: whatever it was saved in, as UTF-8.
 *
 * @package Zorderz\Knowledge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZKV_File_Text {

	/** The largest part of a file that is unpacked, in bytes. */
	const MAX_PART = 41943040;

	const MAX_SHEETS = 50;

	/** Is it a Word document? (The older .doc has the first type and gives no words.) */
	public static function is_word( string $mime ): bool {
		return false !== strpos( $mime, 'wordprocessingml' ) || 'application/msword' === $mime;
	}

	public static function is_workbook( string $mime ): bool {
		return false !== strpos( $mime, 'spreadsheetml' ) || false !== strpos( $mime, 'ms-excel' );
	}

	/** The words of a Word document or a workbook; '' when there are none, or it cannot be opened. */
	public static function office( string $path, string $mime ): string {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return '';
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return '';
		}
		$text = self::is_word( $mime ) ? self::word( self::part( $zip, 'word/document.xml' ) ) : self::workbook( $zip );
		$zip->close();
		return trim( $text );
	}

	private static function part( ZipArchive $zip, string $name ): string {
		$s = $zip->statName( $name );
		return is_array( $s ) && $s['size'] > 0 && $s['size'] <= self::MAX_PART ? (string) $zip->getFromName( $name ) : '';
	}

	/** Pure: word/document.xml as lines of text. */
	public static function word( string $xml ): string {
		$xml = (string) preg_replace( array( '#<w:(delText|instrText)\b[^>]*>.*?</w:\1>#s', '#<mc:Fallback\b.*?</mc:Fallback>#s', '#<w:noBreakHyphen\b[^>]*/>#' ), array( '', '', '-' ), $xml ); // Fallback: a text box once more, for an older Word
		$xml = str_replace( array( '</w:p></w:tc>', '</w:tr>', '</w:p>', '<w:txbxContent>' ), array( ' | ', "\n", "\n", "\n" ), $xml );
		$xml = (string) preg_replace( array( '#<w:tab\s*/>#', '#<w:(?:br|cr)\b[^>]*/>#' ), array( "\t", "\n" ), $xml );
		return self::plain( $xml );
	}

	/** Every sheet, a line a row, the cells kept apart. */
	private static function workbook( ZipArchive $zip ): string {
		$words = array();
		preg_match_all( '#<si\b[^>]*>(.*?)</si>#s', self::part( $zip, 'xl/sharedStrings.xml' ), $m );
		foreach ( $m[1] as $si ) {
			$words[] = self::plain( (string) preg_replace( '#<rPh\b.*?</rPh>#s', '', $si ) );   // without the reading aid some scripts carry
		}
		$out = array();
		for ( $n = 1; $n <= self::MAX_SHEETS; $n++ ) {
			$sheet = self::part( $zip, "xl/worksheets/sheet$n.xml" );
			$text  = '' === $sheet ? '' : self::sheet( $sheet, $words );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		return implode( "\n\n", $out );
	}

	/** Pure: one sheet's XML as lines. $words: the workbook's shared texts, in order. */
	public static function sheet( string $xml, array $words ): string {
		$out = array();
		preg_match_all( '#<row\b[^>]*>(.*?)</row>#s', $xml, $rows );
		foreach ( $rows[1] as $row ) {
			preg_match_all( '#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $row, $cells, PREG_SET_ORDER );
			$line = array();
			foreach ( $cells as $c ) {
				$in   = $c[2] ?? '';
				$kind = preg_match( '#\bt="([^"]+)"#', $c[1], $t ) ? $t[1] : '';
				$v    = preg_match( '#<v\b[^>]*>(.*?)</v>#s', $in, $x ) ? self::plain( $x[1] ) : '';
				if ( 's' === $kind ) {
					$v = $words[ (int) $v ] ?? '';
				} elseif ( 'inlineStr' === $kind ) {
					$v = self::plain( $in );
				} elseif ( '' === $kind && is_numeric( $v ) ) {
					$v = (string) round( (float) $v, 6 );   // 0.30000000000000004 is how a workbook keeps 0.3
				}
				$v = trim( (string) preg_replace( '/\s+/u', ' ', $v ) );
				if ( '' !== $v ) {
					$line[] = $v;
				}
			}
			if ( $line ) {
				$out[] = implode( ' | ', $line );
			}
		}
		return implode( "\n", $out );
	}

	private static function plain( string $xml ): string {
		return html_entity_decode( strip_tags( $xml ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/** A stored text file, as UTF-8 whatever it was saved in; '' when it cannot be read, or holds no text whatever it is called. */
	public static function read( string $path ): string {
		$raw = is_readable( $path ) ? (string) file_get_contents( $path ) : '';
		return self::utf8( '' === self::two_bytes( $raw ) ? self::without_noise( $raw ) : $raw );
	}

	/** Is it saved with two bytes for a letter? 'UTF-16LE', 'UTF-16BE', or ''. */
	private static function two_bytes( string $raw ): string {
		$bom = substr( $raw, 0, 2 );
		if ( "\xFF\xFE" === $bom || "\xFE\xFF" === $bom ) { return "\xFF\xFE" === $bom ? 'UTF-16LE' : 'UTF-16BE'; }
		return preg_match( '/^(?:([^\x00]\x00){4}|(?:\x00[^\x00]){4})/', $raw, $two ) ? ( isset( $two[1] ) ? 'UTF-16LE' : 'UTF-16BE' ) : '';
	}

	/** Bytes that no text has, more than two in a hundred: a program or a picture that is called a text. What reads as words for 24 letters in a row is kept. */
	private static function without_noise( string $raw ): string {
		$odd = 0;
		foreach ( count_chars( $raw, 1 ) as $byte => $n ) { $odd += $byte < 9 || ( $byte > 13 && $byte < 32 && 27 !== $byte ) ? $n : 0; }
		if ( 50 * $odd <= strlen( $raw ) ) { return $raw; }
		preg_match_all( '/(?:[\t\n\r\x20-\x7E]|[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}){24,}+/', $raw, $m );
		return implode( "\n", $m[0] ?? array() );
	}

	/**
	 * A text file's contents as UTF-8: UTF-16 by its first bytes or by the empty byte beside each letter, and what is neither
	 * is read as Western European, unless most of its letters are good UTF-8: then the damaged ones alone become "?".
	 */
	public static function utf8( string $raw ): string {
		$two = self::two_bytes( $raw );
		if ( '' !== $two ) {
			return (string) mb_convert_encoding( (string) preg_replace( '/^(?:\xFF\xFE|\xFE\xFF)/', '', $raw ), 'UTF-8', $two );
		}
		if ( 0 === strpos( $raw, "\xEF\xBB\xBF" ) ) {
			$raw = substr( $raw, 3 );
		}
		if ( 1 === preg_match( '//u', $raw ) ) {
			return $raw;
		}
		$good = (int) preg_match_all( '/[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}/', $raw );
		$mend = (string) mb_convert_encoding( $raw, 'UTF-8', 'UTF-8' );   // what is no letter becomes "?"
		return $good > substr_count( $mend, '?' ) - substr_count( $raw, '?' ) ? $mend : (string) mb_convert_encoding( $raw, 'UTF-8', 'Windows-1252' );
	}
}
