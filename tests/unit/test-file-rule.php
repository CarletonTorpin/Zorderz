<?php
/**
 * The rule for the business's own server (ZDZ_File_Rule), as the settings page prints it: every way of writing a stored file's
 * address is held against the very lines, for Apache and LiteSpeed, for nginx, and for a host's panel. No address may fall
 * through to the file, none may become a second key or a second header, and what other plugins keep in uploads is not touched.
 *
 * A small server stands in here: it reads the printed lines the way the real ones do (the path decoded and tidied for the
 * pattern, the request as it was sent for the part that goes behind the key).
 *
 * Run: php tests/unit/test-file-rule.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );
$ROOT = dirname( __DIR__, 2 );
$fail = 0;
$n    = 0;
function check( $ok, string $what, $more = '' ): void {
	global $fail, $n;
	$n++;
	if ( true !== $ok ) {
		$fail++;
		echo "FAIL $what " . ( is_scalar( $more ) ? $more : json_encode( $more ) ) . "\n";
	}
}

final class FR_WP {
	public static $home = 'https://app.example.com', $base = 'https://app.example.com/wp-content/uploads', $dir = '', $months = 1, $root_file = null;
}
function home_url( $p = '' ) { return FR_WP::$home . $p; }
function site_url( $p = '' ) { return FR_WP::$home . $p; }
function wp_get_upload_dir() { return array( 'baseurl' => FR_WP::$base, 'basedir' => FR_WP::$dir ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }
function get_option( $k, $d = false ) { return 'uploads_use_yearmonth_folders' === $k ? FR_WP::$months : $d; }
function __( $s, $d = null ) { return $s; }
final class FR_DB {
	public $postmeta = 'wp_postmeta';
	public function prepare( $q, ...$a ) { return $q; }
	public function get_var( $q ) { return FR_WP::$root_file; }
}
$wpdb        = new FR_DB();
FR_WP::$dir  = sys_get_temp_dir() . '/zdz-file-rule-' . bin2hex( random_bytes( 4 ) );
mkdir( FR_WP::$dir . '/zkv-vault', 0700, true );
mkdir( FR_WP::$dir . '/elementor', 0700, true );
file_put_contents( FR_WP::$dir . '/zkv-vault/.htaccess', "Require all denied\nDeny from all\n" );
file_put_contents( FR_WP::$dir . '/elementor/.htaccess', "Options -Indexes\n" );
require $ROOT . '/zorderz/inc/class-zdz-file-door.php';
require $ROOT . '/zorderz/inc/class-zdz-file-rule.php';

/** The path as a server reads it before it looks at its rules: decoded, "//", "." and ".." tidied. */
function tidy( string $sent ): string {
	$out = array();
	foreach ( explode( '/', rawurldecode( (string) strtok( $sent, '?' ) ) ) as $i => $p ) {
		if ( '..' === $p ) { array_pop( $out ); continue; }
		if ( '.' === $p || ( '' === $p && $i > 0 ) ) { continue; }
		$out[] = $p;
	}
	return '/' . ltrim( implode( '/', $out ), '/' );
}

/** What Apache answers with these lines in the uploads folder: a status, and where to. */
function apache( string $sent ): array {
	$base = ZDZ_File_Door::base_path() . '/';
	$path = tidy( $sent );
	if ( 0 !== strpos( $path, $base ) ) {
		return array( 0, '' );
	}
	$ok   = true;
	$back = array();
	foreach ( explode( "\n", ZDZ_File_Rule::apache() ) as $l ) {
		if ( preg_match( '/^RewriteCond %\{THE_REQUEST\} "(.*)" \[NC\]$/', $l, $m ) ) {
			$ok = 1 === preg_match( '~' . $m[1] . '~i', "GET $sent HTTP/1.1", $back );
		} elseif ( preg_match( '/^RewriteRule (\S+) (\S+) \[R=(\d+),L(?:,NE)?\]$/', $l, $m ) ) {
			if ( $ok && preg_match( '~' . $m[1] . '~', substr( $path, strlen( $base ) ) ) ) {
				return array( (int) $m[3], '-' === $m[2] ? '' : str_replace( '%1', $back[1], $m[2] ) );
			}
			$ok = true;
		}
	}
	return array( 0, '' );
}

function nginx( string $sent ): array {
	preg_match_all( '/^location ~\* (\S+) \{\n(.*?)^\}/ms', ZDZ_File_Rule::nginx(), $at, PREG_SET_ORDER );
	foreach ( $at as $l ) {
		if ( preg_match( '~' . $l[1] . '~i', tidy( $sent ) ) ) {
			return preg_match( '/if \(\$request_uri ~\* "(.*)"\) \{\s*return 302 (\S+);/', $l[2], $m ) && preg_match( '~' . $m[1] . '~i', $sent, $b ) ? array( 302, str_replace( '$1', $b[1], $m[2] ) ) : array( 404, '' );
		}
	}
	return array( 0, '' );
}

/** The file the door reads out of where it was sent. */
function at_the_door( string $to ): string {
	$_SERVER['QUERY_STRING'] = (string) parse_url( $to, PHP_URL_QUERY );
	return (string) ZDZ_File_Door::asked();
}
function wp_unslash( $s ) { return $s; }

foreach ( array(
	'at the root'              => array( 'https://app.example.com', 'https://app.example.com/wp-content/uploads' ),
	'in a folder'              => array( 'https://example.com/team', 'https://example.com/team/wp-content/uploads' ),
	'a site of a network'      => array( 'https://two.example.com', 'https://two.example.com/wp-content/uploads/sites/2' ),
	'files under another name' => array( 'https://example.com', 'https://example.com/my-files' ),
) as $where => list( FR_WP::$home, FR_WP::$base ) ) {
	$U = ZDZ_File_Door::base_path();
	foreach ( array( 'apache', 'nginx' ) as $server ) {
		foreach ( array(
			'/2026/12/IMG_1.jpg'              => '2026/12/IMG_1.jpg',
			'/2026/12/IMG_1.jpg?ver=3&a=b'    => '2026/12/IMG_1.jpg',
			'/2026/12/K%C3%BCche%40x.jpg'     => '2026/12/Küche@x.jpg',
			'/2026/12/a%20b+c.jpg'            => '2026/12/a b+c.jpg',
			'/2026/12/a%26zdz_file%3Dx.jpg'   => '2026/12/a&zdz_file=x.jpg',
			'/2026/12/a&b.jpg'                => '2026/12/a&b.jpg',
			'//2026/12/IMG_1.jpg'             => '2026/12/IMG_1.jpg',
			'/2026/12/noending'               => '2026/12/noending',
			'/2026/12/a%0d%0aSet-Cookie:x.jpg' => '',
			'/2026/12/%2ehtaccess'            => '',
			'/./2026/12/IMG_1.jpg'            => '',
			'/2026/11/../12/IMG_1.jpg'        => '',
		) as $sent => $want ) {
			list( $code, $to ) = $server( $U . $sent );
			check( 302 === $code && 0 === strpos( $to, FR_WP::$home . '/?zdz_file=' ), "$where, $server: sent to the door: $sent", array( $code, $to ) );
			check( ! preg_match( '/[\s\r\n]/', $to ), "$where, $server: one line: $sent", $to );
			check( $want === at_the_door( $to ), "$where, $server: the door reads the file: $sent", at_the_door( $to ) );
		}
		foreach ( array( substr( $U, 0, -3 ) . sprintf( '%%%02x', ord( $U[ strlen( $U ) - 3 ] ) ) . substr( $U, -2 ) . '/2026/12/IMG_1.jpg', '/x/..' . $U . '/2026/12/IMG_1.jpg', '/' . $U . '/2026/12/IMG_1.jpg', $U . '/2026/%31%32/IMG_1.jpg' ) as $sent ) {
			$code = $server( $sent )[0];
			check( in_array( $code, array( 302, 404 ), true ), "$where, $server: written another way, never the file itself: $sent", $code );
		}
		foreach ( array( '/elementor/css/post-1.css', '/2026/12/sub/x.jpg', '/logo.png', '/2026/x.jpg', '/2026/12/' ) as $sent ) {
			check( 0 === $server( $U . $sent )[0], "$where, $server: not touched: $sent", $server( $U . $sent ) );
		}
	}
	check( 404 === nginx( $U . '/zkv-vault/a.pdf' )[0], "$where: nginx keeps the apps' own folders closed too" );
	$panel = array_values( ZDZ_File_Rule::panel() );
	check( 1 === preg_match( '~' . $panel[0] . '~', $U . '/2026/12/IMG_1.jpg', $m ) && FR_WP::$home . '/?zdz_file=2026/12/IMG_1.jpg' === str_replace( '$1', $m[1], $panel[1] ), "$where: a host's panel", $panel );
}

// A site that keeps no months: its files lie in uploads itself.
FR_WP::$home   = 'https://app.example.com';
FR_WP::$base   = 'https://app.example.com/wp-content/uploads';
FR_WP::$months = 0;
foreach ( array( 'apache', 'nginx' ) as $server ) {
	check( 302 === $server( '/wp-content/uploads/a.jpg' )[0] && 302 === $server( '/wp-content/uploads/2026/12/a.jpg' )[0] && 0 === $server( '/wp-content/uploads/elementor/a.css' )[0], "$server: without months" );
}
FR_WP::$months    = 1;
FR_WP::$root_file = '12';
check( 302 === apache( '/wp-content/uploads/a.jpg' )[0], 'files from a time without months' );
FR_WP::$root_file = null;

// The block comes in and goes out, and the rest of the file stays byte for byte.
$own = "# a security plugin\r\nOptions -Indexes\n\n<Files *.php>\nDeny from all\n</Files>";
check( $own === ZDZ_File_Rule::without( ZDZ_File_Rule::apache() . $own ), 'taken out: what was there stays' );
check( $own === ZDZ_File_Rule::without( $own ) && "a\nb\n" === ZDZ_File_Rule::without( "a\n" . ZDZ_File_Rule::apache() . "b\n" ), 'in the middle, and where there is none' );
check( ! preg_match( '/\bR=30[18]\b|\[P|\bPT\b|rewrite /', ZDZ_File_Rule::apache() . ZDZ_File_Rule::nginx() ), 'a temporary redirect, and nothing else' );

// What a name is a copy of.
foreach ( array( 'IMG_1-300x200.jpg' => 'IMG_1', 'IMG_1-scaled.jpg' => 'IMG_1', 'IMG_1-e1700000000000-300x200.jpg' => 'IMG_1', 'IMG_1.jpg.webp' => 'IMG_1', 'paper-pdf-212x300.jpg' => 'paper', 'IMG_1-1.jpg' => 'IMG_1-1', 'IMG_1' => 'IMG_1', '-300x200.jpg' => '-300x200' ) as $f => $stem ) {
	check( $stem === ZDZ_File_Door::stem( $f ), "a copy of: $f", ZDZ_File_Door::stem( $f ) );
}
foreach ( array( 'zkv-vault', 'elementor' ) as $d ) {
	unlink( FR_WP::$dir . "/$d/.htaccess" );
	rmdir( FR_WP::$dir . "/$d" );
}
rmdir( FR_WP::$dir );
echo $fail ? "$fail of $n failed\n" : "OK, $n checks\n";
exit( $fail ? 1 : 0 );
