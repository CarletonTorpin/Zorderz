<?php
/**
 * Sending a file the way a video player asks for it.
 *
 * A player does not fetch a clip in one go. It asks for a stretch of bytes ("Range: bytes=0-1"), looks at the answer, and
 * then asks for the next stretch, or for one further on when somebody winds forward. A phone's browser that gets the
 * whole file for such a question plays nothing at all. So a door that hands out clips answers 206 with the stretch, 416
 * for a stretch that is not in the file, and the whole file when nothing (or nothing readable) was asked.
 *
 * The door decides who may have the file and sends its own headers first. This class only does the bytes, and it is the
 * last thing a request does:
 *
 *     ZDZ_File_Stream::send( $path );
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_File_Stream {

	/** How much is held in memory at a time: 128 KB, whatever the file's size. */
	const PIECE = 131072;

	/**
	 * What to answer. PURE.
	 *
	 * One stretch only: "bytes=5-9", "bytes=5-" (to the end), "bytes=-5" (the last five). Several stretches at once, any
	 * other unit, and anything unreadable count as no stretch: the whole file, which is always a right answer. The same
	 * goes for a HEAD request, and for a stretch asked under a condition (If-Range), which this door cannot check.
	 *
	 * @param int    $size     The file's size in bytes.
	 * @param string $range    The request's Range header.
	 * @param string $method   GET or HEAD.
	 * @param string $if_range The request's If-Range header.
	 * @return array{status:int,start:int,length:int,content_range:string} `length` is what Content-Length says.
	 */
	public static function answer( int $size, string $range = '', string $method = 'GET', string $if_range = '' ): array {
		$whole = array( 'status' => 200, 'start' => 0, 'length' => max( 0, $size ), 'content_range' => '' );
		if ( 'GET' !== strtoupper( $method ) || '' !== trim( $if_range ) ) {
			return $whole;
		}
		if ( ! preg_match( '/\A\s*bytes\s*=\s*(\d{0,18})\s*-\s*(\d{0,18})\s*\z/i', $range, $m ) || ( '' === $m[1] && '' === $m[2] ) ) {
			return $whole;
		}
		if ( '' === $m[1] ) {
			// the last so many bytes; more than there are means all of them
			$start = (int) $m[2] > 0 ? max( 0, $size - (int) $m[2] ) : $size;
			$end   = $size - 1;
		} else {
			$start = (int) $m[1];
			$end   = '' === $m[2] ? $size - 1 : (int) $m[2];
			if ( $end < $start && '' !== $m[2] ) {
				return $whole;   // "bytes=9-5" is no stretch at all
			}
			$end = min( $end, $size - 1 );
		}
		if ( $start >= $size ) {
			return array( 'status' => 416, 'start' => 0, 'length' => 0, 'content_range' => 'bytes */' . max( 0, $size ) );
		}
		return array( 'status' => 206, 'start' => $start, 'length' => $end - $start + 1, 'content_range' => 'bytes ' . $start . '-' . $end . '/' . $size );
	}

	/**
	 * Sends the file, or the stretch this request asked for, in pieces. The door has sent its other headers. True when
	 * the answer went out; false, with nothing sent, when the file cannot be opened.
	 */
	public static function send( string $path ): bool {
		$fp = is_file( $path ) ? @fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a file that went away meanwhile is answered below; WP_Filesystem cannot read a stretch
		if ( ! $fp ) {
			return false;
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- read by a pattern in answer(), never stored or shown
		$header = static function ( string $name ): string {
			return isset( $_SERVER[ $name ] ) && is_string( $_SERVER[ $name ] ) ? $_SERVER[ $name ] : '';
		};
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput
		$method = strtoupper( $header( 'REQUEST_METHOD' ) );
		$a      = self::answer( (int) filesize( $path ), $header( 'HTTP_RANGE' ), '' === $method ? 'GET' : $method, $header( 'HTTP_IF_RANGE' ) );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- a long clip on a slow line; some hosts refuse the call, which is no fault
		}
		header( 'Accept-Ranges: bytes' );
		if ( 200 !== $a['status'] ) {
			status_header( $a['status'] );
			header( 'Content-Range: ' . $a['content_range'] );
		}
		header( 'Content-Length: ' . $a['length'] );
		if ( 'HEAD' !== $method && $a['length'] > 0 ) {
			self::pieces( $fp, $a['start'], $a['length'] );
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- opened above
		return true;
	}

	/**
	 * Writes $length bytes from $start on, a piece at a time, and stops when the reader has gone.
	 *
	 * @param resource $fp
	 */
	private static function pieces( $fp, int $start, int $length ): void {
		if ( $start > 0 && 0 !== fseek( $fp, $start ) ) {
			return;
		}
		while ( $length > 0 && ! feof( $fp ) ) {
			$piece = fread( $fp, min( self::PIECE, $length ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- a stretch of a file, see send()
			if ( false === $piece || '' === $piece ) {
				return;
			}
			echo $piece; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the file's own bytes, under the type and the nosniff header its door sent
			$length -= strlen( $piece );
			flush();
			if ( connection_aborted() ) {
				return;
			}
		}
	}
}
