<?php
/**
 * ZRCPT HEIC: a phone's HEIC photo made a JPEG on the server, with Imagick. Browsers and the
 * Ai router read JPEG, PNG, GIF, and WebP. Where it cannot be done, the person is asked to
 * upload the photo as a JPEG.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class ZRCPT_HEIC {

	/**
	 * Convert a HEIC/HEIF file in-place to JPEG. Returns the JPEG path on
	 * success, WP_Error on failure.
	 *
	 * @param string $path Filesystem path to the HEIC file.
	 * @return string|\WP_Error Path to the new .jpg file, or WP_Error.
	 */
	public static function to_jpeg( string $path ) {
		if ( ! file_exists( $path ) ) {
			return new \WP_Error( 'zrcpt_heic_not_found', 'HEIC file not found: ' . $path );
		}

		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'heic', 'heif' ], true ) ) {
			// Not HEIC: as it is.
			return $path;
		}

		if ( ! class_exists( '\Imagick' ) ) {
			error_log( '[ZRCPT_HEIC] Imagick not installed — cannot convert ' . basename( $path ) );
			return new \WP_Error( 'zrcpt_heic_no_imagick', 'Server is missing Imagick. Please re-upload the photo as JPEG.' );
		}

		try {
			$im = new \Imagick();
			$im->readImage( $path );
			$im->autoOrient();
			$im->setImageFormat( 'jpeg' );
			$im->setImageCompressionQuality( 85 );
			$im->stripImage();
			// At most 2400 pixels on a side.
			$w = $im->getImageWidth();
			$h = $im->getImageHeight();
			if ( $w > 2400 || $h > 2400 ) {
				$im->thumbnailImage( 2400, 2400, true );
			}
			$jpeg_path = preg_replace( '/\.(heic|heif)$/i', '.jpg', $path );
			if ( $jpeg_path === $path ) $jpeg_path = $path . '.jpg';
			$im->writeImage( $jpeg_path );
			$im->destroy();

			error_log( sprintf( '[ZRCPT_HEIC] Converted %s → %s (%dx%d)', basename( $path ), basename( $jpeg_path ), $w, $h ) );
			return $jpeg_path;
		} catch ( \Exception $e ) {
			error_log( '[ZRCPT_HEIC] Conversion failed for ' . basename( $path ) . ': ' . $e->getMessage() );
			return new \WP_Error( 'zrcpt_heic_fail', 'HEIC conversion failed: ' . $e->getMessage() );
		}
	}
}
