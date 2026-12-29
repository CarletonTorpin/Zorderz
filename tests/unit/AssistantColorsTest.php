<?php
/**
 * The Assistant's colors come from the theme, in each of its looks: light, dark, dark by the device's own setting, and the
 * high-contrast one for sunlight. A name that nothing defines shows its fallback everywhere, so every name the app's styles use is
 * one of the theme's (or its own), and wherever a rule sets the words and what is behind them, they can be read in every look.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class AssistantColorsTest extends TestCase {

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/** A stylesheet's rules: [ selector, { property => value } ], those in an @media with its condition in front. */
	private static function rules( string $css ): array {
		$css = (string) preg_replace( '~/\*.*?\*/~s', '', $css );
		$out = array();
		$at  = '';
		$sel = '';
		foreach ( preg_split( '/([{}])/', $css, -1, PREG_SPLIT_DELIM_CAPTURE ) as $part ) {
			if ( '{' === $part ) {
				if ( 0 === strpos( trim( $sel ), '@' ) && 1 !== preg_match( '/^@(?:font-face|page)/', trim( $sel ) ) ) {
					$at  = trim( $sel );
					$sel = '';
				}
				continue;
			}
			if ( '}' === $part ) {
				$at  = '' === trim( $sel ) ? '' : $at;
				$sel = '';
				continue;
			}
			if ( '' !== trim( $sel ) ) {
				$props = array();
				foreach ( explode( ';', $part ) as $d ) {
					$kv = explode( ':', $d, 2 );
					if ( 2 === count( $kv ) ) {
						$props[ trim( $kv[0] ) ] = trim( $kv[1] );
					}
				}
				$out[] = array( trim( $at . ' ' . trim( $sel ) ), $props );
				$sel   = '}';   // what stands before the next } is none
				continue;
			}
			$sel = $part;
		}
		return $out;
	}

	/** The theme's names in each look: look => { name => value }. */
	private static function looks(): array {
		$base = array();
		$more = array( 'light' => array(), 'dark' => array(), 'sunlight' => array(), 'the device, dark' => array() );
		foreach ( array( '/zorderz/style.css', '/zorderz/assets/css/app.css', '/zorderz/assets/css/zdz-kit.css' ) as $f ) {
			foreach ( self::rules( (string) file_get_contents( self::root() . $f ) ) as list( $sel, $props ) ) {
				$vars = array_filter( $props, static function ( $k ) { return 0 === strpos( $k, '--' ); }, ARRAY_FILTER_USE_KEY );
				if ( ! $vars ) {
					continue;
				}
				if ( 1 === preg_match( '/prefers-color-scheme:\s*dark/', $sel ) ) {
					$more['the device, dark'] = $vars + $more['the device, dark'];
				} elseif ( 1 === preg_match( '/data-theme="?(light|dark|sunlight)"?\]/', $sel, $m ) ) {
					$more[ $m[1] ] = $vars + $more[ $m[1] ];
				} elseif ( 0 !== strpos( $sel, '@' ) ) {
					$base = $vars + $base;
				}
			}
		}
		return array_map( static function ( $v ) use ( $base ) { return $v + $base; }, $more );
	}

	/** A value as red, green, blue; null for what is no plain color. */
	private static function rgb( string $v, array $names, int $deep = 0 ): ?array {
		if ( 1 === preg_match( '/^var\(\s*(--[\w-]+)\s*(?:,\s*(.+))?\)$/s', trim( $v ), $m ) ) {
			return $deep > 8 ? null : self::rgb( $names[ $m[1] ] ?? ( $m[2] ?? '' ), $names, $deep + 1 );
		}
		if ( 1 !== preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', trim( $v ), $m ) ) {
			return null;
		}
		$h = 3 === strlen( $m[1] ) ? preg_replace( '/(.)/', '$1$1', $m[1] ) : $m[1];
		return array_map( 'hexdec', str_split( $h, 2 ) );
	}

	private static function contrast( array $a, array $b ): float {
		$l = static function ( array $c ): float {
			$c = array_map( static function ( $x ) { $x /= 255; return $x <= 0.03928 ? $x / 12.92 : ( ( $x + 0.055 ) / 1.055 ) ** 2.4; }, $c );
			return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
		};
		$a = $l( $a );
		$b = $l( $b );
		return ( max( $a, $b ) + 0.05 ) / ( min( $a, $b ) + 0.05 );
	}

	public function test_every_name_is_one_the_theme_or_the_app_defines(): void {
		$own  = '';
		$uses = array();
		foreach ( array_merge( glob( self::root() . '/zorderz-apps/apps/analytics/assets/css/*.css' ), glob( self::root() . '/zorderz-apps/apps/analytics/assets/js/*.js' ) ) as $f ) {
			$t    = (string) file_get_contents( $f );
			$own .= $t;
			preg_match_all( '/var\(\s*(--[\w-]+)/', $t, $m );
			foreach ( $m[1] as $n ) {
				$uses[ $n ] = basename( $f );
			}
		}
		$this->assertGreaterThan( 25, count( $uses ) );
		foreach ( self::looks() as $look => $names ) {
			$gone = array_filter( array_diff_key( $uses, $names ), static function ( $n ) use ( $own ) { return 1 !== preg_match( '/' . preg_quote( $n, '/' ) . '[\'"]?\s*[:,](?!\s*\))/', (string) preg_replace( '/var\([^)]*\)/', '', $own ) ); }, ARRAY_FILTER_USE_KEY );
			$this->assertSame( array(), $gone, $look );
		}
	}

	public function test_words_can_be_read_on_what_is_behind_them_in_every_look(): void {
		$rules = array();
		foreach ( glob( self::root() . '/zorderz-apps/apps/analytics/assets/css/*.css' ) as $f ) {
			$rules = array_merge( $rules, self::rules( (string) file_get_contents( $f ) ) );
		}
		$pairs = 0;
		$pale  = array();
		foreach ( self::looks() as $look => $names ) {
			foreach ( $rules as list( $sel, $props ) ) {
				if ( 0 === strpos( $sel, '@media print' ) || ( false !== strpos( $sel, 'data-theme=' ) && false === strpos( $sel, '"' . $look . '"' ) ) ) {
					continue;
				}
				$bg = self::rgb( $props['background'] ?? ( $props['background-color'] ?? '' ), $names );
				$fg = self::rgb( $props['color'] ?? '', $names );
				if ( null !== $bg && null !== $fg ) {
					++$pairs;
					if ( self::contrast( $bg, $fg ) < 4.5 ) {
						$pale[] = $look . ': ' . $sel . ' ' . round( self::contrast( $bg, $fg ), 2 );
					}
				}
			}
			foreach ( array( '--sys-text', '--sys-text-sec' ) as $w ) {   // words without a ground of their own stand on the page or a card
				foreach ( array( '--sys-surface', '--sys-bg' ) as $g ) {
					$this->assertGreaterThan( 4.5, self::contrast( self::rgb( "var($w)", $names ), self::rgb( "var($g)", $names ) ), "$look: $w on $g" );
				}
			}
		}
		$this->assertSame( array(), $pale );
		$this->assertGreaterThan( 25, $pairs );
	}
}
