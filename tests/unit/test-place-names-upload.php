<?php
/**
 * An uploaded list of place names, from the file to the name of a photo's place: a plain file, a GeoNames .zip with its
 * readme, the list before it removed, and every refusal leaving things as they were.
 *
 * Standalone (its own PHP process: it needs a folder of uploads of its own).
 * Run: php tests/unit/test-place-names-upload.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );
$dir = sys_get_temp_dir() . '/zdzplaces' . bin2hex( random_bytes( 4 ) );
mkdir( $dir, 0700, true );
$options = array();
$filters = array();
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); return true; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['filters'][ $h ][] = $cb; return true; }
function apply_filters( $h, $v, ...$a ) { foreach ( $GLOBALS['filters'][ $h ] ?? array() as $cb ) { $v = $cb( $v, ...$a ); } return $v; }
function wp_upload_dir() { return array( 'basedir' => $GLOBALS['dir'] ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0700, true ); }
function wp_is_writable( $d ) { return is_writable( $d ); }
function wp_delete_file( $f ) { @unlink( $f ); }
function wp_generate_password( $n ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
function current_time( $t ) { return '2026-01-15 10:00:00'; }
function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $s ); }
function _n( $one, $many, $n ) { return 1 === $n ? $one : $many; }
function number_format_i18n( $n ) { return (string) $n; }
require __DIR__ . '/../bootstrap-unit.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-place-names.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-media-geocoder.php';

$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want ) . "\n     got      " . json_encode( $got );
	}
}
function upload( string $name, string $content, int $error = 0 ): array {
	$tmp = tempnam( $GLOBALS['dir'], 'up' );
	file_put_contents( $tmp, $content );
	$r = ZDZ_Place_Names::take( array( 'name' => $name, 'tmp_name' => $tmp, 'error' => $error ), static function ( $p ) use ( $tmp ) { return $p === $tmp; } );
	@unlink( $tmp );
	return $r;
}
/** The name of a point, with the list read anew as another page load would. */
function place( float $lat, float $lng ): string {
	$p = new ReflectionProperty( 'ZDZ_Media_Geocoder', 'places' );
	$p->setAccessible( true );
	$p->setValue( null, null );
	return (string) ( ZDZ_Media_Geocoder::resolve( $lat, $lng )['label'] ?? '' );
}
function lists(): array { return array_values( (array) glob( ZDZ_Place_Names::dir() . '/places-*.tsv' ) ); }

ZDZ_Place_Names::boot();
is_same( 'Chicago, IL 60602', place( 41.8781, -87.6298 ), 'the sample, before anything is uploaded' );
is_same( '', place( 40.5, -3.25 ), 'which knows nothing there' );

$r = upload( 'mine.csv', "\xEF\xBB\xBFname,lat,lng\nSampletown,40.5,-3.25,PPL,EX,ES,00001\nUptown,40.52,-3.25,PPLX,EX,ES,00002,Sampletown\n" );
is_same( true, $r['ok'], $r['said'] );
is_same( array( 2, 'mine.csv' ), array( ZDZ_Place_Names::kept()['places'], ZDZ_Place_Names::kept()['from'] ), 'two places; the heading is none' );
is_same( 'Sampletown, EX 00001', place( 40.5, -3.25 ), 'a town' );
is_same( 'Uptown, Sampletown, EX 00002', place( 40.521, -3.25 ), 'a neighborhood of it' );
is_same( '', place( 41.8781, -87.6298 ), 'the list is the whole answer: the sample is not mixed in' );
is_same( array( true, true ), array( is_file( ZDZ_Place_Names::dir() . '/.htaccess' ), is_file( ZDZ_Place_Names::dir() . '/index.php' ) ), 'the folder is closed to the web' );
$first = ZDZ_Place_Names::mark();

foreach ( array(
	'nothing in it'    => upload( 'empty.txt', "only words\n" ),
	'cut on the way'   => upload( 'mine.txt', "Sampletown\t40.5\t-3.25\n", UPLOAD_ERR_PARTIAL ),
	'no zip'           => upload( 'mine.zip', 'not a zip' ),
	'no file'          => ZDZ_Place_Names::take( array() ),
	'too many places'  => upload( 'world.txt', str_repeat( "Sampletown\t40.5\t-3.25\n", ZDZ_Place_Names::MAX_PLACES + 1 ) ),
	'not from a form'  => ZDZ_Place_Names::take( array( 'name' => 'x.txt', 'tmp_name' => __FILE__, 'error' => 0 ) ),
) as $what => $r ) {
	is_same( array( false, $first, 1 ), array( $r['ok'], ZDZ_Place_Names::mark(), count( lists() ) ), $what . ': refused, and the list stays; ' . $r['said'] );
}

if ( class_exists( 'ZipArchive' ) ) {
	$z = new ZipArchive();
	$f = $dir . '/es.zip';
	$z->open( $f, ZipArchive::CREATE );
	$z->addFromString( 'readme.txt', str_repeat( "Readme for the postal code files\n", 500 ) );
	$z->addFromString( 'ES.txt', "ES\t00009\tNorthtown\tExample\tEX\t\t\t\t\t42.5\t-3.25\t4\n" );
	$z->close();
	$r = upload( 'ES.zip', (string) file_get_contents( $f ) );
	is_same( array( true, 'Northtown, EX 00009' ), array( $r['ok'], place( 42.5, -3.25 ) ), 'a country as it is downloaded: ' . $r['said'] );
	is_same( array( 1, true ), array( count( lists() ), $first !== ZDZ_Place_Names::mark() ), 'the list before it is gone' );
}
ZDZ_Place_Names::remove();
is_same( array( 0, 'Chicago, IL 60602' ), array( count( lists() ), place( 41.8781, -87.6298 ) ), 'taken away: the sample answers again' );

foreach ( array( ZDZ_Place_Names::dir(), $dir ) as $d ) {
	foreach ( (array) scandir( $d ) as $f ) {
		if ( is_file( $d . '/' . $f ) ) { unlink( $d . '/' . $f ); }
	}
	rmdir( $d );
}
if ( $failed ) {
	echo count( $failed ) . ' of ' . $checks . " checks failed\n - " . implode( "\n - ", $failed ) . "\n";
	exit( 1 );
}
echo "OK ({$checks} checks)\n";
