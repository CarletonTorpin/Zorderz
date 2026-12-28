<?php
/**
 * Small photo files built byte by byte, for the tests of the photo check (Media), of the camera's save and of 3D files.
 *
 * A JPEG here is a start marker, the metadata segments a test asks for, a scan marker and a few bytes of "image data":
 * everything a metadata reader looks at, with no image library needed. A PNG is a header, the chunks asked for and an
 * end. A HEIC is a type box and the bytes a test gives it.
 *
 * @package Zorderz\Tests
 */

if ( ! class_exists( 'Media3d_Photo_Bytes' ) ) {
	final class Media3d_Photo_Bytes {

		/** @var string[] files written in this process, removed by clean() */
		private static $files = array();

		public static function file( string $bytes, string $ext = 'jpg' ): string {
			$p = tempnam( sys_get_temp_dir(), 'zdz-photo-' );
			@unlink( $p );
			$p .= '.' . $ext;
			file_put_contents( $p, $bytes );
			self::$files[] = $p;
			return $p;
		}

		public static function clean(): void {
			foreach ( self::$files as $f ) {
				if ( is_file( $f ) ) {
					unlink( $f );
				}
			}
			self::$files = array();
		}

		/** One JPEG segment: marker, length, payload. */
		public static function seg( int $code, string $payload ): string {
			return "\xFF" . chr( $code ) . pack( 'n', strlen( $payload ) + 2 ) . $payload;
		}

		/** An XMP packet holding one description with these attributes. */
		public static function xmp( string $attributes ): string {
			return self::seg( 0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta xmlns:x=\"adobe:ns:meta/\"><rdf:RDF><rdf:Description " . $attributes . '/></rdf:RDF></x:xmpmeta>' );
		}

		/** A JPEG's frame header: how wide and how high it says it is. */
		public static function frame( int $w, int $h ): string {
			return self::seg( 0xC0, "\x08" . pack( 'nn', $h, $w ) . "\x01\x01\x11\x00" );
		}

		public static function jpeg( string $segments = '', string $image_data = "\x5A\xA5\x5A\xA5" ): string {
			return "\xFF\xD8" . $segments . "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00" . $image_data . "\xFF\xD9";
		}

		public static function chunk( string $type, string $data ): string {
			return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		}

		public static function png( string ...$chunks ): string {
			return "\x89PNG\r\n\x1a\n" . self::chunk( 'IHDR', pack( 'NNC5', 1, 1, 8, 2, 0, 0, 0 ) )
				. implode( '', $chunks ) . self::chunk( 'IDAT', gzcompress( "\0\x80\x80\x80" ) ) . self::chunk( 'IEND', '' );
		}

		public static function heic( string $bytes = '' ): string {
			return "\0\0\0\x18ftypheic\0\0\0\0mif1heic" . $bytes;
		}

		private static function text( int $tag, string $s ): array {
			return array( $tag, 2, strlen( $s ) + 1, $s . "\0" );
		}

		private static function rational( int $tag, array $pairs ): array {
			$b = '';
			foreach ( $pairs as $p ) {
				$b .= pack( 'VV', $p[0], $p[1] );
			}
			return array( $tag, 5, count( $pairs ), $b );
		}

		/** One image file directory: values longer than four bytes stand after it. */
		private static function ifd( array $entries, int $start ): string {
			$head = pack( 'v', count( $entries ) );
			$at   = $start + 2 + count( $entries ) * 12 + 4;
			$data = '';
			foreach ( $entries as $e ) {
				list( $tag, $type, $count, $bytes ) = $e;
				if ( strlen( $bytes ) <= 4 ) {
					$head .= pack( 'vvV', $tag, $type, $count ) . str_pad( $bytes, 4, "\0" );
					continue;
				}
				$head .= pack( 'vvVV', $tag, $type, $count, $at + strlen( $data ) );
				$data .= $bytes . ( strlen( $bytes ) % 2 ? "\0" : '' );
			}
			return $head . pack( 'V', 0 ) . $data;
		}

		/**
		 * An EXIF segment. $o: make, model, software, taken ("Y:m:d H:i:s"), comment (raw UserComment bytes), lat, lng,
		 * err (the location's error in metres).
		 */
		public static function exif( array $o ): string {
			$main = array();
			$ex   = array();
			$gps  = array();
			foreach ( array( 'make' => 0x010F, 'model' => 0x0110, 'software' => 0x0131 ) as $k => $tag ) {
				if ( isset( $o[ $k ] ) ) {
					$main[] = self::text( $tag, $o[ $k ] );
				}
			}
			if ( isset( $o['taken'] ) ) {
				$ex[] = self::text( 0x9003, $o['taken'] );
			}
			if ( isset( $o['comment'] ) ) {
				$ex[] = array( 0x9286, 7, strlen( $o['comment'] ), $o['comment'] );
			}
			if ( isset( $o['lat'] ) ) {
				$dms   = static function ( float $v ): array {
					$v = abs( $v );
					$d = (int) $v;
					$m = (int) ( ( $v - $d ) * 60 );
					return array( array( $d, 1 ), array( $m, 1 ), array( (int) round( ( ( $v - $d ) * 60 - $m ) * 6000 ), 100 ) );
				};
				$gps[] = self::text( 0x0001, 'N' );
				$gps[] = self::rational( 0x0002, $dms( $o['lat'] ) );
				$gps[] = self::text( 0x0003, 'W' );
				$gps[] = self::rational( 0x0004, $dms( $o['lng'] ) );
				if ( isset( $o['err'] ) ) {
					$gps[] = self::rational( 0x001F, array( array( (int) round( $o['err'] * 10 ), 10 ) ) );
				}
			}
			$with = static function ( int $ex_at, int $gps_at ) use ( $main, $ex, $gps ): array {
				$e = $main;
				if ( $ex ) {
					$e[] = array( 0x8769, 4, 1, pack( 'V', $ex_at ) );
				}
				if ( $gps ) {
					$e[] = array( 0x8825, 4, 1, pack( 'V', $gps_at ) );
				}
				return $e;
			};
			$ex_at  = 8 + strlen( self::ifd( $with( 0, 0 ), 8 ) );
			$ex_b   = $ex ? self::ifd( $ex, $ex_at ) : '';
			$gps_at = $ex_at + strlen( $ex_b );
			$gps_b  = $gps ? self::ifd( $gps, $gps_at ) : '';
			return self::seg( 0xE1, "Exif\0\0II*\0" . pack( 'V', 8 ) . self::ifd( $with( $ex_at, $gps_at ), 8 ) . $ex_b . $gps_b );
		}
	}
}
