<?php
/**
 * How the apps read their class files: when a class is first used, and not before.
 *
 * PHP turns every file it reads into code first. A server with a code cache (OPcache) does that once and keeps the
 * result. A server without one does it again for every request, and there the time an answer takes is, more than
 * anything, the size of the files that were read for it. One request needs a small part of the apps' classes.
 *
 * class-files.php lists the files that hold classes and do nothing when they are read. zdz_app_file() notes those, and
 * the files each asks for itself, and reads a file when one of its classes is first used. Any other file is read at
 * once, as with require_once. bin/class-files.php makes the list; tests/unit/ClassFilesTest.php says when it is old.
 *
 * Because of this, class_exists( 'A_Class', false ) says "not used yet" for such a class, not "not there". Ask with
 * class_exists( 'A_Class' ).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zdz_app_file' ) ) {
	/** Reads a file of an app: at once, or, if it holds nothing but classes, when one of them is first used. */
	function zdz_app_file( string $file ): void {
		static $list = null, $waiting = null, $root = '';
		if ( null === $list ) {
			$list    = (array) require __DIR__ . '/class-files.php';
			$waiting = new ArrayObject(); // class, in small letters => its file
			$root    = strtr( __DIR__, '\\', '/' ) . '/apps/';
			spl_autoload_register(
				static function ( $class ) use ( $waiting ) {
					$class = strtolower( $class );
					if ( isset( $waiting[ $class ] ) ) {
						require_once $waiting[ $class ];
					}
				}
			);
		}
		$path = strtr( $file, '\\', '/' );
		$path = 0 === strncmp( $path, $root, strlen( $root ) ) ? substr( $path, strlen( $root ) ) : '';
		if ( ! isset( $list['classes'][ $path ] ) ) {
			require_once $file;
			return;
		}
		foreach ( array_merge( array( $path ), (array) ( $list['with'][ $path ] ?? array() ) ) as $one ) {
			foreach ( (array) $list['classes'][ $one ] as $class ) {
				if ( ! isset( $waiting[ strtolower( $class ) ] ) ) {
					$waiting[ strtolower( $class ) ] = $root . $one; // the first file that brings a class has it, as with require_once
				}
			}
		}
	}
}
