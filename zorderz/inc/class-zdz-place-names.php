<?php
/**
 * ZDZ_Place_Names: the business's own list of places, from which "Details" of a photo reads the neighborhood, the town, and
 * the postal code. The search itself is ZDZ_Media_Geocoder's and stays on this server; Zorderz comes with a short sample.
 *
 * An administrator uploads one file on Zorderz → Settings. It may be
 *   - a GeoNames postal code file or place file, as it is downloaded (.zip or .txt), or
 *   - a list of one's own, a place on each line, with tabs or commas between:
 *     name, latitude, longitude, and if known: kind (PPL a town, PPLX a neighborhood), region, country, postal code, town
 *     it belongs to.
 * It is written anew into that last shape and kept in a folder of the uploads that no web address opens.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Place_Names {

	/** { file (its name in dir()), places, from (what was uploaded), at (site time) }. */
	const OPT = 'zdz_place_names';

	/** More places than a region has; a whole continent would make every photo wait. */
	const MAX_PLACES = 60000;

	/** Bytes read out of a file, unpacked. */
	const MAX_BYTES = 400000000;

	public static function boot(): void {
		add_filter( 'zdz_media_geocode_dataset_path', array( __CLASS__, 'path' ), 5 );   // site code on the same filter has the last word
	}

	/** The folder the list lies in. */
	public static function dir(): string {
		return rtrim( (string) ( wp_upload_dir()['basedir'] ?? '' ), '/' ) . '/zorderz-places';
	}

	/** What is kept: the option's row, or null. */
	public static function kept(): ?array {
		$v = get_option( self::OPT, null );
		return is_array( $v ) && 1 === preg_match( '/\Aplaces-[a-z0-9]{8,40}\.tsv\z/', (string) ( $v['file'] ?? '' ) ) ? $v : null;
	}

	/** What tells this list from the one before: '' for the sample that comes with Zorderz. */
	public static function mark(): string {
		$kept = self::kept();
		return $kept ? substr( sha1( $kept['file'] ), 0, 12 ) : '';
	}

	/** Filter zdz_media_geocode_dataset_path: the business's list, or the one it was handed when there is none to read. */
	public static function path( $path ) {
		$kept = self::kept();
		$mine = $kept ? self::dir() . '/' . $kept['file'] : '';
		return '' !== $mine && is_readable( $mine ) ? $mine : $path;
	}

	/**
	 * One line of an uploaded file as a line of the list, or '' when it holds no place. PURE.
	 * The shape is told by the line itself: 19 columns are a GeoNames place file (its inhabited places only), 11 or 12 that
	 * begin with a country code a postal code file; anything else has to begin with a name and two numbers.
	 */
	public static function line( string $raw ): string {
		$raw = trim( $raw, "\r\n\xEF\xBB\xBF" );
		if ( '' === $raw || '#' === $raw[0] ) {
			return '';
		}
		$c = false !== strpos( $raw, "\t" ) ? explode( "\t", $raw ) : str_getcsv( $raw, ',', '"', '\\' );
		$c = array_map( static function ( $v ) { return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $v ) ); }, $c );
		$n = count( $c );
		if ( $n >= 19 && ctype_digit( $c[0] ) ) {
			if ( 'P' !== $c[6] ) {
				return '';   // a river, a road, a building
			}
			$p = array( $c[1], $c[4], $c[5], $c[7], $c[10], $c[8], '', '' );
		} elseif ( $n >= 11 && 1 === preg_match( '/\A[A-Z]{2}\z/', $c[0] ) && is_numeric( $c[9] ) ) {
			$p = array( $c[2], $c[9], $c[10], 'PPL', $c[4], $c[0], $c[1], '' );
		} else {
			$p = array_slice( array_pad( $c, 8, '' ), 0, 8 );
		}
		if ( '' === $p[0] || ! is_numeric( $p[1] ) || ! is_numeric( $p[2] ) || abs( (float) $p[1] ) > 90 || abs( (float) $p[2] ) > 180 || ( 0.0 === (float) $p[1] && 0.0 === (float) $p[2] ) ) {
			return '';
		}
		$p[4] = ctype_digit( $p[4] ) ? '' : $p[4];   // a region's number says nothing to a reader
		return implode( "\t", $p );
	}

	/**
	 * Takes an upload: reads it through, keeps the list, and removes the one before. Returns what to tell the person;
	 * `ok` false when nothing was changed.
	 *
	 * @param array    $file One entry of $_FILES.
	 * @param callable $came callable( string $path ): bool, did PHP receive this file with the form?
	 * @return array{ok:bool,said:string}
	 */
	public static function take( array $file, $came = 'is_uploaded_file' ): array {
		$no  = static function ( string $said ): array { return array( 'ok' => false, 'said' => $said ); };
		$tmp = (string) ( $file['tmp_name'] ?? '' );
		$err = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_NO_FILE === $err ) {
			return $no( __( 'Choose the file first.', 'zorderz' ) );
		}
		if ( UPLOAD_ERR_OK !== $err || ! $came( $tmp ) ) {
			return $no( __( 'The file did not arrive whole. It may be larger than this server takes.', 'zorderz' ) );
		}
		list( $in, $zip ) = self::open( $tmp, (string) ( $file['name'] ?? '' ) );   // $zip is only held: its stream ends with it
		if ( ! $in ) {
			return $no( __( 'The file could not be read. Unpack it and upload the .txt file in it.', 'zorderz' ) );
		}
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the upload opened above
			return $no( __( 'The list could not be saved: this server does not let the site write into its uploads.', 'zorderz' ) );
		}
		foreach ( array( '.htaccess' => "Require all denied\nDeny from all\n", 'index.php' => "<?php\n// Nothing to see here.\n" ) as $f => $text ) {
			if ( ! file_exists( $dir . '/' . $f ) ) {
				file_put_contents( $dir . '/' . $f, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a guard file with fixed text in a folder this class made
			}
		}
		$name = 'places-' . strtolower( wp_generate_password( 20, false ) ) . '.tsv';
		$out  = fopen( $dir . '/' . $name, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- written line by line: the source may be far larger than memory
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- a file of a whole country; some hosts refuse the call, which is no fault
		}
		$places = 0;
		$bytes  = 0;
		$ok     = (bool) $out;
		while ( $ok && $places <= self::MAX_PLACES && $bytes <= self::MAX_BYTES && false !== ( $raw = fgets( $in, 20000 ) ) ) {
			$bytes += strlen( $raw );
			$line   = self::line( $raw );
			if ( '' !== $line ) {
				$places++;
				$ok = strlen( $line ) + 1 === fwrite( $out, $line . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- as above
			}
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the upload opened above
		if ( $out ) {
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above
		}
		$why = '';
		if ( ! $ok ) {
			$why = __( 'The list could not be saved: the disk may be full. Nothing was changed.', 'zorderz' );
		} elseif ( 0 === $places ) {
			$why = __( 'No place was found in the file. Each line needs a name, a latitude, and a longitude. Nothing was changed.', 'zorderz' );
		} elseif ( $places > self::MAX_PLACES || $bytes > self::MAX_BYTES ) {
			/* translators: %s: a number of places */
			$why = sprintf( __( 'The file has more than %s places. Take the postal code file of your country, or the file of your region. Nothing was changed.', 'zorderz' ), number_format_i18n( self::MAX_PLACES ) );
		}
		if ( '' !== $why ) {
			wp_delete_file( $dir . '/' . $name );
			return $no( $why );
		}
		$old = self::kept();
		update_option( self::OPT, array( 'file' => $name, 'places' => $places, 'from' => sanitize_file_name( (string) ( $file['name'] ?? '' ) ), 'at' => current_time( 'mysql' ) ), false );
		if ( $old ) {
			wp_delete_file( $dir . '/' . $old['file'] );
		}
		/* translators: %s: a number of places */
		return array( 'ok' => true, 'said' => sprintf( _n( 'Saved: %s place. A photo is named from it the next time somebody opens its details.', 'Saved: %s places. A photo is named from them the next time somebody opens its details.', $places, 'zorderz' ), number_format_i18n( $places ) ) );
	}

	/** Takes the business's list away; the sample answers again. */
	public static function remove(): void {
		$old = self::kept();
		delete_option( self::OPT );
		if ( $old ) {
			wp_delete_file( self::dir() . '/' . $old['file'] );
		}
	}

	/**
	 * The upload as a stream: the file itself, or the largest text in a .zip (GeoNames packs a readme beside it).
	 *
	 * @return array{0:resource|null,1:ZipArchive|null} The archive has to be kept for as long as its stream is read.
	 */
	private static function open( string $tmp, string $name ): array {
		if ( ! preg_match( '/\.zip$/i', $name ) ) {
			$in = is_readable( $tmp ) ? fopen( $tmp, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read line by line: it may be far larger than memory
			return array( $in ? $in : null, null );
		}
		$zip = class_exists( 'ZipArchive' ) ? new ZipArchive() : null;
		if ( ! $zip || true !== $zip->open( $tmp ) ) {
			return array( null, null );
		}
		$best = null;
		for ( $i = 0; $i < min( 50, $zip->numFiles ); $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive's own name
			$s = $zip->statIndex( $i );
			if ( is_array( $s ) && preg_match( '/\.(?:txt|tsv|csv)$/i', $s['name'] ) && ! preg_match( '#(?:^|/)(?:readme|\.)#i', $s['name'] ) && ( ! $best || $s['size'] > $best['size'] ) ) {
				$best = $s;
			}
		}
		$in = $best ? $zip->getStream( $best['name'] ) : false;
		return array( $in ? $in : null, $zip );
	}
}
