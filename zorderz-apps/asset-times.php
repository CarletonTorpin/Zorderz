<?php
/**
 * A changed script or style reaches every browser at once.
 *
 * A host may tell browsers to keep a script for a year, and go by its address alone. An address that carries nothing but
 * the app's version stays the same when a file changes and the version does not, and people then go on with the old
 * script beside the new server. So the address of every script and style of the apps and the theme carries the time the
 * file last changed (?ver=<version>.<time>). Libraries in a vendor folder keep their own version: a new one has a new
 * number.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zdz_asset_src' ) ) {
	/**
	 * The address with the time its file last changed.
	 *
	 * @param mixed                 $src   A script's or style's address.
	 * @param array<string,string>  $homes Address of a folder => the folder, both with a slash at the end. Left out: the apps and the theme.
	 * @return mixed The address, unchanged when it is not one of ours, has a time already, or has no file.
	 */
	function zdz_asset_src( $src, $homes = array() ) {
		static $ours = null;
		if ( ! is_string( $src ) || '' === $src || false !== strpos( $src, '/vendor/' ) || preg_match( '~[?&]ver=[^&#]*\d{10}~', $src ) ) {
			return $src;
		}
		if ( ! is_array( $homes ) || ! $homes ) { // the filters hand over the script's name here
			if ( null === $ours ) {
				$ours = array(
					plugin_dir_url( __FILE__ )             => plugin_dir_path( __FILE__ ),
					get_template_directory_uri() . '/' => get_template_directory() . '/',
				);
			}
			$homes = $ours;
		}
		$bare = (string) preg_replace( '~^https?:~', '', $src );
		foreach ( $homes as $url => $dir ) {
			$url = (string) preg_replace( '~^https?:~', '', (string) $url );
			if ( 0 !== strncmp( $bare, $url, strlen( $url ) ) ) {
				continue;
			}
			$file = (string) preg_replace( '~[?#].*$~', '', substr( $bare, strlen( $url ) ) );
			$time = false === strpos( $file, '..' ) ? (int) @filemtime( $dir . $file ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- no such file: the address stays as it is
			if ( ! $time ) {
				return $src;
			}
			return preg_match( '~[?&]ver=[^&#]+~', $src )
				? (string) preg_replace( '~([?&]ver=[^&#]+)~', '${1}.' . $time, $src, 1 )
				: (string) preg_replace( '~^([^?#]*)(\??)([^#]*)~', '${1}?ver=' . $time . ( false !== strpos( $src, '?' ) ? '&${3}' : '' ), $src, 1 );
		}
		return $src;
	}
	add_filter( 'script_loader_src', 'zdz_asset_src', 20 );
	add_filter( 'style_loader_src', 'zdz_asset_src', 20 );
}
