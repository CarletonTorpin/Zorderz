<?php
/**
 * A text somebody typed is shortened between characters, never inside one, before it is stored: half a character is not
 * valid text, WordPress refuses the whole row, and what the person saved is gone. This reads the code: the value of a
 * column that holds people's words is never cut with substr(), which counts bytes.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class TextCutBetweenCharactersTest extends TestCase {

	public function test_words_are_not_cut_by_bytes(): void {
		$root = dirname( __DIR__, 2 );
		$bad  = array();
		foreach ( array( '/zorderz/inc', '/zorderz-apps/apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( 'php' !== $f->getExtension() ) {
					continue;
				}
				foreach ( file( $f->getPathname() ) as $n => $line ) {
					// name, note, reason, … => substr( sanitize_…( … ), 0, 191 )
					if ( preg_match( "/'(?:name|label|note|notes|reason|detail|job_label|streets|streets_summary|paper_key|title|description|address|customer_(?:name|street|city))'\s*=>[^,]*(?<![a-z_])substr\(\s*(?:trim\(\s*)?(?:sanitize_text|\\\$(?:label|note|reason|name|title)\b)/", $line ) ) {
						$bad[] = str_replace( $root . '/', '', $f->getPathname() ) . ':' . ( $n + 1 );
					}
				}
			}
		}
		$this->assertSame( array(), $bad, 'use mb_substr()' );
	}
}
