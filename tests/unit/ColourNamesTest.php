<?php
/**
 * Every colour name an app asks the theme for exists. A name the theme does not define falls back to the one colour
 * written beside it, in every mode: white words on a white band once it is dark.
 */

use PHPUnit\Framework\TestCase;

final class ColourNamesTest extends TestCase {

	/** Names with a reason: a font does not change with the mode, and these pages bring a dark set of their own. */
	private const LEFT = array(
		'--sys-font'         => '',
		'--sys-font-family'  => '',
		'--sys-font-wt-n'    => '',
		'--sys-radius-md'    => '',
		'--sys-accent'       => 'zorderz/assets/css/app.css zorderz-apps/apps/prep/ zorderz-apps/apps/scheduler/',
		'--sys-surface-2'    => 'zorderz-apps/apps/prep/',
		'--sys-surface-3'    => 'zorderz-apps/apps/prep/',
		'--sys-ok'           => 'zorderz-apps/apps/agreements/',
		'--sys-ok-bg'        => 'zorderz-apps/apps/agreements/',
		'--sys-bad'          => 'zorderz-apps/apps/agreements/',
		'--sys-bad-bg'       => 'zorderz-apps/apps/agreements/',
		'--sys-warn'         => 'zorderz-apps/apps/agreements/',
		'--sys-warn-bg'      => 'zorderz-apps/apps/agreements/',
		'--sys-focus-ring'   => 'zorderz-apps/apps/agreements/',
		'--sys-link'         => 'zorderz-apps/apps/agreements/',
		'--sys-surface-alt'  => 'zorderz-apps/apps/agreements/',
	);

	/** @return array<string,string> path => text, of the files that carry styles */
	private static function files(): array {
		$root = dirname( __DIR__, 2 );
		$out  = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$dir", FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				$path = substr( $file->getPathname(), strlen( $root ) + 1 );
				if ( ! in_array( $file->getExtension(), array( 'css', 'js', 'php' ), true ) || preg_match( '#/(?:vendor|tests|bundled|node_modules)/#', $path ) ) {
					continue;
				}
				$out[ $path ] = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $file->getPathname() ) );
			}
		}
		return $out;
	}

	public function test_every_colour_name_exists(): void {
		$files   = self::files();
		$defined = array();
		foreach ( $files as $path => $text ) {
			if ( 0 === strpos( $path, 'zorderz/' ) && preg_match_all( '/(--sys-[a-z0-9-]+)\s*:/', $text, $m ) ) {
				$defined += array_flip( $m[1] );
			}
		}
		$this->assertGreaterThan( 60, count( $defined ), 'the theme\'s names were not found' );
		$this->assertArrayHasKey( '--sys-bg-subtle', $defined );

		$missing = array();
		$seen    = 0;
		foreach ( $files as $path => $text ) {
			preg_match_all( '/var\(\s*(--sys-[a-z0-9-]*[a-z0-9])\s*[,)]/', $text, $m );
			foreach ( array_unique( $m[1] ) as $name ) {
				$seen++;
				if ( isset( $defined[ $name ] ) ) { continue; }
				$left = self::LEFT[ $name ] ?? null;
				$ok   = '' === $left;
				foreach ( null === $left || '' === $left ? array() : explode( ' ', $left ) as $where ) {
					$ok = $ok || 0 === strpos( $path, $where );
				}
				if ( ! $ok ) { $missing[] = "$path asks for $name"; }
			}
		}
		$this->assertGreaterThan( 500, $seen );
		$this->assertSame( array(), $missing );
	}

	/** Where a name is left out on purpose, no page may write the theme's text colour on a fixed light ground. */
	public function test_no_fixed_light_ground_under_the_themes_text(): void {
		$bad = array();
		foreach ( self::files() as $path => $text ) {
			if ( '.css' !== substr( $path, -4 ) ) { continue; }
			preg_match_all( '/\{([^{}]*)\}/', $text, $rules );
			foreach ( $rules[1] as $rule ) {
				if ( ! preg_match( '/(?<![-a-z])color:\s*var\(\s*--sys-(?:text|on-surface)\s*[,)]/', $rule ) ) { continue; }
				if ( preg_match( '/background(?:-color)?:\s*(?:#(?:fff|FFF|ffffff|FFFFFF|[ef][0-9a-fA-F]{5})\b|white|var\(\s*--sys-(?:surface-[23]|accent)\s*,\s*#[efEF])/', $rule, $m ) ) {
					$bad[] = $path . ': ' . $m[0];
				}
			}
		}
		$this->assertSame( array(), $bad );
	}

	/** --sys-text-brand is the colour of words on a filled button, white as a rule: where nothing is filled, nobody sees them. */
	public function test_the_words_of_a_filled_button_stand_on_something_filled(): void {
		$bad  = array();
		$seen = 0;
		foreach ( self::files() as $path => $text ) {
			if ( '.css' !== substr( $path, -4 ) ) { continue; }
			preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $text, $rules, PREG_SET_ORDER );
			foreach ( $rules as $rule ) {
				if ( ! preg_match( '/(?<![-a-z])color:\s*var\(\s*--sys-text-brand\s*[,)]/', $rule[2] ) ) { continue; }
				$seen++;
				if ( false === strpos( $rule[1], '::' ) && ( ! preg_match( '/(?<![-a-z])background(?:-color|-image)?:/', $rule[2] ) || preg_match( '/(?<![-a-z])background(?:-color)?:\s*(?:none|transparent)/', $rule[2] ) ) ) {
					$bad[] = $path . ': ' . trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) );
				}
			}
		}
		$this->assertGreaterThan( 50, $seen );
		$this->assertSame( array(), $bad );
	}
}
