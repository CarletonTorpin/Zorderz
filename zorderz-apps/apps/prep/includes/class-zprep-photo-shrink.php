<?php
/**
 * ZPREP_Photo_Shrink — a photo drawn again, small enough for the business's own hub.
 *
 * The hub takes a few pictures of about two megabytes each, and a phone's photo is often four to eight. So the copy that
 * goes to it is drawn again: turned upright from the camera's own note, at most MAX_PX on its long side, as a JPEG.
 * Drawing it again also leaves behind everything that is not the picture: the camera's notes, the place and the time.
 *
 * GD only. Without it, or with a picture it cannot open (HEIC, a broken file) or one too big to open in the memory there
 * is, the answer is null and the hub is not asked: the person is told to type the rows.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Photo_Shrink {

	/** The long side, in pixels: enough to read handwriting on a full page. */
	const MAX_PX = 1600;
	/** The most one picture may weigh once it is drawn again, in bytes. */
	const MAX_BYTES = 1900000;
	const QUALITY   = array( 82, 70, 58 );
	/** The most pixels a picture may have to be opened at all. */
	const MAX_SOURCE_PX = 48000000;
	/** What an open picture costs in memory, a pixel, with room. */
	const BYTES_PER_PX = 5;

	/** Can this site shrink a photo at all? */
	public static function ready(): bool {
		return function_exists( 'imagecreatefromstring' ) && function_exists( 'imagejpeg' ) && function_exists( 'imagecopyresampled' );
	}

	/** A picture's bytes from a data: URL, or null. Read with string functions: a photo is megabytes long. */
	public static function bytes( string $data_url ): ?string {
		$comma = strpos( $data_url, ',' );
		if ( false === $comma || $comma > 80 || 0 !== strpos( $data_url, 'data:image/' ) || false === strpos( substr( $data_url, 0, $comma ), ';base64' ) ) {
			return null;
		}
		$bin = base64_decode( substr( $data_url, $comma + 1 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the picture of a data: URL, read strictly.
		return ( false === $bin || '' === $bin ) ? null : $bin;
	}

	/** The camera's turn (EXIF orientation 1 to 8) of a JPEG, read from its bytes; 1 when there is none, or nothing to read it with. */
	public static function orientation( string $bin ): int {
		if ( "\xff\xd8" !== substr( $bin, 0, 2 ) || ! function_exists( 'exif_read_data' ) ) {
			return 1;
		}
		$exif = @exif_read_data( 'data://image/jpeg;base64,' . base64_encode( substr( $bin, 0, 131072 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.NoSilencedErrors.Discouraged -- the first bytes of the photo, handed to PHP's own reader; a photo with a broken note warns and is read as upright.
		$o    = is_array( $exif ) ? (int) ( $exif['Orientation'] ?? 1 ) : 1;
		return ( $o >= 1 && $o <= 8 ) ? $o : 1;
	}

	/**
	 * A data: URL drawn again: upright, at most MAX_PX on its long side, a JPEG of at most MAX_BYTES with nothing in it but
	 * the picture. null when that cannot be done.
	 */
	public static function shrink( string $data_url ): ?string {
		$bin = self::ready() ? self::bytes( $data_url ) : null;
		if ( null === $bin ) {
			return null;
		}
		// The header says how big the picture is: one too big is refused before it is opened (a small file can describe a
		// picture that would take gigabytes).
		$size = @getimagesizefromstring( $bin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not a picture: refused on the next line.
		if ( ! is_array( $size ) || ! self::opens( (int) $size[0], (int) $size[1] ) ) {
			return null;
		}
		$turn = self::orientation( $bin );
		$im   = @imagecreatefromstring( $bin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken file gives false, handled below.
		unset( $bin );
		if ( false === $im ) {
			return null;
		}
		$w   = imagesx( $im );
		$h   = imagesy( $im );
		$k   = min( 1.0, self::MAX_PX / max( $w, $h, 1 ) );
		$nw  = max( 1, (int) round( $w * $k ) );
		$nh  = max( 1, (int) round( $h * $k ) );
		$out = imagecreatetruecolor( $nw, $nh );
		if ( false === $out ) {
			return null;
		}
		imagefilledrectangle( $out, 0, 0, $nw, $nh, (int) imagecolorallocate( $out, 255, 255, 255 ) ); // a see-through picture reads as on white paper
		imagecopyresampled( $out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h );
		unset( $im );
		$out = self::upright( $out, $turn );
		foreach ( self::QUALITY as $q ) {
			ob_start();
			imagejpeg( $out, null, $q );
			$jpg = (string) ob_get_clean();
			if ( '' !== $jpg && strlen( $jpg ) <= self::MAX_BYTES ) {
				return 'data:image/jpeg;base64,' . base64_encode( $jpg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a picture as a data: URL.
			}
		}
		return null;
	}

	/** May a picture of this size be opened: not past the cap, and within the memory this request has left? */
	public static function opens( int $w, int $h, ?int $free = null ): bool {
		if ( $w <= 0 || $h <= 0 || $w * $h > self::MAX_SOURCE_PX ) {
			return false;
		}
		$needs = ( $w * $h + self::MAX_PX * self::MAX_PX * 2 ) * self::BYTES_PER_PX;
		if ( null !== $free ) {
			return $needs <= $free;
		}
		$free = self::memory_free();
		if ( $needs > $free && function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
			$free = self::memory_free();
		}
		return $needs <= $free;
	}

	/** Bytes of memory this request may still take. */
	private static function memory_free(): int {
		$limit = (string) ini_get( 'memory_limit' );
		if ( '' === $limit || (int) $limit <= 0 ) {
			return PHP_INT_MAX;
		}
		$unit = strtolower( substr( trim( $limit ), -1 ) );
		$max  = (int) $limit * ( 'g' === $unit ? 1073741824 : ( 'm' === $unit ? 1048576 : ( 'k' === $unit ? 1024 : 1 ) ) );
		return max( 0, $max - memory_get_usage( true ) );
	}

	/** Turn a picture by the camera's note (turns and mirror images only; 1 is as it is). */
	private static function upright( $im, int $o ) {
		if ( in_array( $o, array( 2, 4, 5, 7 ), true ) && function_exists( 'imageflip' ) ) {
			imageflip( $im, IMG_FLIP_HORIZONTAL );
		}
		$turns = array( 3 => 180, 4 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90 ); // anticlockwise
		if ( isset( $turns[ $o ] ) && function_exists( 'imagerotate' ) ) {
			$r = imagerotate( $im, $turns[ $o ], 0 );
			if ( false !== $r ) {
				$im = $r;
			}
		}
		return $im;
	}
}
