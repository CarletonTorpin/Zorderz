<?php
/**
 * A server whose PHP has only what WordPress itself needs: no mbstring, no ctype, no glob() with {a,b}, no DOM, no zip.
 * And times that are added across a clock change, which PHP 8.0 and modify() answer an hour out.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

$zdz_root = dirname( __DIR__, 2 );
require_once $zdz_root . '/zorderz/inc/missing-php-functions.php';
require_once $zdz_root . '/zorderz-apps/apps/scheduler/includes/class-zsch-tzdata.php';
require_once $zdz_root . '/zorderz-apps/apps/scheduler/includes/class-zsch-duration.php';
require_once $zdz_root . '/zorderz-apps/apps/scheduler/includes/class-zsch-suggest.php';

final class LeanHostTest extends TestCase {

	/** Every PHP file that ships, its path from the root => its text. */
	private static function shipped(): array {
		static $out = null;
		if ( null === $out ) {
			$root = dirname( __DIR__, 2 );
			$out  = array();
			foreach ( array( 'zorderz', 'zorderz-apps' ) as $top ) {
				foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $top, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
					if ( 'php' === $f->getExtension() && false === strpos( $f->getPathname(), '/zorderz/bundled/' ) ) { // (the build's copy of the apps)
						$out[ substr( $f->getPathname(), strlen( $root ) + 1 ) ] = (string) file_get_contents( $f->getPathname() );
					}
				}
			}
		}
		return $out;
	}

	public function test_the_fallback_answers_as_php_does_for_single_letters(): void {
		$ranges = array( array( 0x00, 0x17F ), array( 0x180, 0x24F ), array( 0x391, 0x3CE ), array( 0x400, 0x52F ), array( 0x531, 0x586 ), array( 0x1E00, 0x1E95 ), array( 0x1EA0, 0x1EFF ), array( 0x2010, 0x2122 ), array( 0xFF21, 0xFF5A ), array( 0x1F600, 0x1F610 ) );
		foreach ( $ranges as $r ) {
			for ( $c = $r[0]; $c <= $r[1]; $c++ ) {
				$s = mb_chr( $c, 'UTF-8' );
				$n = dechex( $c );
				$this->assertSame( $s, ZDZ_Text_Functions::chr( $c ), $n );
				$this->assertSame( $c, ZDZ_Text_Functions::ord( $s ), $n );
				$this->assertSame( mb_strtolower( $s, 'UTF-8' ), ZDZ_Text_Functions::lower( $s ), "$n small" );
				$this->assertSame( mb_strtoupper( $s, 'UTF-8' ), ZDZ_Text_Functions::upper( $s ), "$n capital" );
				$this->assertSame( mb_convert_case( $s, MB_CASE_TITLE, 'UTF-8' ), ZDZ_Text_Functions::title( $s ), "$n first" );
				if ( $c < 0x80 || $c > 0x9F ) { // PHP's versions differ over these control characters
					$this->assertSame( mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' ), ZDZ_Text_Functions::convert( $s, 'Windows-1252', 'UTF-8' ), "$n to Windows" );
				}
			}
		}
		for ( $b = 0; $b < 256; $b++ ) {
			foreach ( in_array( $b, array( 0x81, 0x8D, 0x8F, 0x90, 0x9D ), true ) ? array() : array( 'ISO-8859-1', 'Windows-1252' ) as $e ) {
				$this->assertSame( mb_convert_encoding( chr( $b ), 'UTF-8', $e ), ZDZ_Text_Functions::convert( chr( $b ), 'UTF-8', $e ), "$b from $e" );
			}
		}
	}

	public function test_the_fallback_answers_as_php_does_for_text(): void {
		foreach ( array( '', 'plain words', "FIVE O'CLOCK, CAFÉ-CRÈME", "l’été à Zürich", 'ŁÓDŹ, Ωμέγα, ЖУК', 'straße 12/3', '漢字 a漢b', '😀 ok 👩‍👩‍👧', "e\u{0301}a", "two\nlines" ) as $s ) {
			$this->assertSame( mb_strlen( $s, 'UTF-8' ), ZDZ_Text_Functions::len( $s ), $s );
			$this->assertSame( mb_strtolower( $s, 'UTF-8' ), ZDZ_Text_Functions::lower( $s ), $s );
			$this->assertSame( mb_strtoupper( $s, 'UTF-8' ), ZDZ_Text_Functions::upper( $s ), $s );
			$this->assertSame( mb_convert_case( $s, MB_CASE_TITLE, 'UTF-8' ), ZDZ_Text_Functions::title( $s ), $s );
			$this->assertSame( mb_str_split( $s, 3, 'UTF-8' ), ZDZ_Text_Functions::split( $s, 3 ), $s );
			$this->assertSame( mb_encode_numericentity( $s, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), 'UTF-8' ), ZDZ_Text_Functions::entities( $s, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ) ), $s );
			for ( $a = -9; $a <= 9; $a++ ) {
				foreach ( array( null, -4, -1, 0, 1, 5, 40 ) as $l ) {
					$this->assertSame( mb_substr( $s, $a, $l, 'UTF-8' ), ZDZ_Text_Functions::sub( $s, $a, $l ), "$s $a $l" );
					$this->assertSame( mb_strcut( $s, $a, $l, 'UTF-8' ), ZDZ_Text_Functions::cut( $s, $a, $l ), "$s cut $a $l" );
				}
			}
			foreach ( array( 'a', 'É', 'o', '漢', ' ' ) as $w ) {
				$this->assertSame( mb_strpos( $s, $w, 0, 'UTF-8' ), ZDZ_Text_Functions::pos( $s, $w ), "$s $w" );
				$this->assertSame( mb_strrpos( $s, $w, 0, 'UTF-8' ), ZDZ_Text_Functions::pos( $s, $w, 0, true ), "$s last $w" );
			}
		}
		foreach ( array( "caf\xE9", "\xC3", "a\xE2\x82b", "\xF0\x9F\x98", "\xED\xA0\x80", "\xC0\xAF", 'good é' ) as $bad ) {
			$this->assertSame( mb_check_encoding( $bad, 'UTF-8' ), ZDZ_Text_Functions::valid( $bad ), bin2hex( $bad ) );
			$this->assertTrue( ZDZ_Text_Functions::valid( ZDZ_Text_Functions::scrub( $bad ) ), bin2hex( $bad ) );
		}
		$this->assertSame( 'caf?', ZDZ_Text_Functions::scrub( "caf\xE9" ) );
	}

	public function test_the_fallback_knows_digits_and_letters_as_ctype_does(): void {
		$kinds = array( 'digit' => '0-9', 'alpha' => 'A-Za-z', 'alnum' => 'A-Za-z0-9', 'upper' => 'A-Z', 'lower' => 'a-z', 'xdigit' => 'A-Fa-f0-9', 'space' => '\x09-\x0D\x20', 'punct' => '\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E' );
		$src   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/missing-php-functions.php' );
		foreach ( $kinds as $k => $in ) {
			$this->assertStringContainsString( 'function ctype_' . $k . '( $text ) { return ZDZ_Text_Functions::only( \'' . $in . '\', $text ); }', $src );
			$this->assertFalse( ZDZ_Text_Functions::only( $in, '' ), $k );
			$this->assertFalse( ZDZ_Text_Functions::only( $in, null ), $k );
			for ( $b = 0; $b < 128; $b++ ) {
				$this->assertSame( ( 'ctype_' . $k )( chr( $b ) ), ZDZ_Text_Functions::only( $in, chr( $b ) ), "$k $b" );
			}
		}
	}

	/** A new mb_ or ctype_ function in the code needs a fallback here too, or one more page dies on such a server. */
	public function test_every_such_function_the_code_calls_has_a_fallback(): void {
		$src = self::shipped()['zorderz/inc/missing-php-functions.php'];
		preg_match_all( "/function_exists\( '((?:mb|ctype)_[a-z_]+)' \)/", $src, $m );
		$have = array_flip( $m[1] );
		$own  = '/function\s+(mb_[a-z_]+)\s*\(/';
		$lack = array();
		foreach ( self::shipped() as $path => $text ) {
			if ( 'zorderz/inc/missing-php-functions.php' === $path || ! preg_match_all( '/(?<![\w>:$])((?:mb|ctype)_[a-z_]+)\s*\(/', $text, $c ) ) {
				continue;
			}
			preg_match_all( $own, $text, $mine );
			foreach ( array_unique( $c[1] ) as $fn ) {
				if ( ! isset( $have[ $fn ] ) && function_exists( $fn ) && ! in_array( $fn, $mine[1], true ) ) {
					$lack[] = "$fn in $path";
				}
			}
		}
		$this->assertSame( array(), $lack );
		preg_match_all( "#^require_once get_template_directory\(\) \. '/inc/([^']+)'#m", self::shipped()['zorderz/functions.php'], $order );
		$this->assertSame( array( 'php-jit.php', 'missing-php-functions.php' ), array_slice( $order[1], 0, 2 ), 'loaded before anything that may call one' );
		$this->assertSame( 0, preg_match( '/\b(?:mb_|ctype_|set_time_limit)/', self::shipped()['zorderz/inc/php-jit.php'] ), 'the one file before it calls none' );
	}

	/** Parts of PHP a server may lack, each used only after asking for it. */
	public function test_other_parts_are_asked_for_before_use(): void {
		$gated = array(
			// Agreements lays its PDFs out from HTML; its checklist holds every agreement back on a server that cannot.
			'zorderz-apps/apps/agreements/includes/class-zagr-pdf-paper.php'  => 'DOMDocument',
			'zorderz-apps/apps/agreements/includes/class-zagr-pdf-render.php' => 'DOMDocument',
		);
		$this->assertStringContainsString( "if ( ! class_exists( 'DOMDocument' ) )", self::shipped()['zorderz-apps/apps/agreements/includes/class-zagr-settings.php'] );
		$lack = array();
		foreach ( self::shipped() as $path => $text ) {
			$this->assertStringNotContainsString( 'GLOB_BRACE', $text, $path );
			foreach ( array( 'DOMDocument', 'ZipArchive', 'Normalizer', 'NumberFormatter', 'IntlDateFormatter', 'Imagick' ) as $class ) {
				if ( preg_match( '/(new\s+\\\\?' . $class . '\b|\b' . $class . '::)/', $text ) && ! preg_match( "/(class|extension)_(exists|loaded)\( '\\\\*" . $class . "'/i", $text ) && $class !== ( $gated[ $path ] ?? '' ) ) {
					$lack[] = "$class in $path";
				}
			}
			foreach ( array( 'imagecreatefromstring', 'exif_read_data', 'curl_init', 'curl_multi_init', 'iconv' ) as $fn ) {
				if ( preg_match( '/(?<![\w>:$\'])' . $fn . '\s*\((?!\))/', $text ) && ! preg_match( "/(function_exists|is_callable)\(\s*'" . $fn . "'/", $text ) && ! preg_match( "/function_exists\(\s*'(imagecreatetruecolor|curl_multi_init)'/", $text ) ) {
					$lack[] = "$fn in $path";
				}
			}
		}
		$this->assertSame( array(), $lack );
	}

	public function test_hours_pass_and_days_keep_the_wall_clock(): void {
		$ny = 'America/New_York';
		$this->assertSame( '2026-03-08 14:00:00', ZSCH_Duration::derive_end_utc( '2026-03-07 14:00:00', 'PT24H', $ny ) );
		$this->assertSame( '2026-03-08 13:00:00', ZSCH_Duration::derive_end_utc( '2026-03-07 14:00:00', 'P1D', $ny ) );
		$this->assertSame( '2026-03-08 15:30:00', ZSCH_Duration::derive_end_utc( '2026-03-07 14:00:00', 'P1DT2H30M', $ny ) );
		$this->assertSame( '2026-11-01 06:30:00', ZSCH_Duration::derive_end_utc( '2026-11-01 05:30:00', 'PT1H', $ny ), 'one hour from the first of the two 01:30s is the second' );
		$this->assertSame( '2026-01-19 14:00:00', ZSCH_Duration::derive_end_utc( '2026-01-05 14:00:00', 'P2W', $ny ) );
	}

	public function test_free_times_are_whole_and_ahead(): void {
		$had             = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() { // an empty calendar
			public $prefix = 'wp_';
			public function __call( $name, $args ) { return 'prepare' === $name ? (string) $args[0] : array(); }
		};
		$slots           = Zsch_Suggest::open_slots( 7, array( 'duration_min' => 90, 'horizon_days' => 14 ) );
		$GLOBALS['wpdb'] = $had;
		$this->assertNotEmpty( $slots );
		$before = 0;
		foreach ( $slots as $s ) {
			$from = strtotime( $s['start_utc'] );
			$this->assertSame( 5400, strtotime( $s['end_utc'] ) - $from );
			$this->assertGreaterThanOrEqual( time() - 5, $from );
			$this->assertGreaterThan( $before, $from );
			$this->assertContains( substr( $s['start_local'], -2 ), array( '00', '30' ) );
			$before = $from;
		}
	}

	/** modify( '+60 minutes' ) on a time in a zone with summer time is an hour out on the night the clock goes back. */
	public function test_no_minutes_are_added_to_a_local_time_with_modify(): void {
		$this->assertStringNotContainsString( " . ' minutes' )", self::shipped()['zorderz-apps/apps/scheduler/includes/class-zsch-suggest.php'] );
		foreach ( self::shipped() as $path => $text ) {
			$this->assertSame( 0, preg_match( '/setTimezone\((?:[^()]|\([^()]*\))*\)\s*->modify\([^)]*(hour|minute|second)/i', $text ), $path );
		}
	}
}
