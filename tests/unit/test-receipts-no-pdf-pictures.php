<?php
/**
 * Receipts on a server whose image tool can't draw a thing: Imagick is there, Ghostscript (for a PDF) is not.
 *
 * All of test-receipts-generate.php runs again beside an Imagick that refuses every file. An uploaded invoice is kept
 * with its receipt as it came. Where the real Imagick is loaded, it is used: it can't read the made-up PDF either.
 *
 * Run: php tests/unit/test-receipts-no-pdf-pictures.php
 */

if ( ! class_exists( 'Imagick' ) ) {
	class ImagickException extends Exception {}
	class Imagick {
		const LAYERMETHOD_FLATTEN = 14;
		public function __call( $name, $args ) { throw new ImagickException( "$name: no delegate for this file" ); }
	}
}
require __DIR__ . '/test-receipts-generate.php';
