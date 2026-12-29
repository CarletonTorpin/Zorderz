<?php
/**
 * The Identity Packs guide (zorderz/identity-packs/README.md) names every key this version reads from a pack, and no key
 * that nothing reads. The keys come from the code itself: every class that registers on `zdz_identity_pack_consumers` is
 * found in the sources and asked, so a new key without a word in the guide's table fails here.
 *
 * A process of its own (StandaloneScriptsTest runs it): it loads one class of nearly every app.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );
$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap-unit.php';

// Every class of the theme and the apps, by its file, loaded when it is asked for.
$files = array();
foreach ( array( 'zorderz/inc', 'zorderz-apps/apps' ) as $dir ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$dir", FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		$path = $f->getPathname();
		if ( 'php' === $f->getExtension() && ! preg_match( '#/(tests|vendor)/#', $path ) ) {
			$files[ $path ] = (string) file_get_contents( $path );
		}
	}
}
ksort( $files );
$class_file = array();
foreach ( $files as $path => $src ) {
	preg_match_all( '/^\s*(?:final\s+|abstract\s+)?(?:class|trait|interface)\s+([A-Za-z_]\w*)/m', $src, $m );
	foreach ( $m[1] as $c ) {
		$class_file[ strtolower( $c ) ] = $class_file[ strtolower( $c ) ] ?? $path;
	}
}
spl_autoload_register( function ( $c ) use ( $class_file ) {
	if ( isset( $class_file[ strtolower( $c ) ] ) ) {
		require_once $class_file[ strtolower( $c ) ];
	}
} );

$pass = 0;
$fail = 0;
function ok( $cond, $what ) {
	global $pass, $fail;
	$cond ? $pass++ : $fail++;
	if ( ! $cond ) {
		echo "FAIL $what\n";
	}
}

// An app with several parts lets each add keys on a filter of its own (`zrp_pack_entries`): put them behind it, as the site does.
$parts = array();
foreach ( $files as $path => $src ) {
	preg_match_all( "/add_filter\(\s*'(\w+_pack_entries)',\s*array\(\s*__CLASS__\s*,\s*'(\w+)'/", $src, $m, PREG_SET_ORDER );
	foreach ( $m as $x ) {
		if ( preg_match( '/^\s*(?:final\s+|abstract\s+)?class\s+(\w+)/m', $src, $own ) ) {
			$parts[ $x[1] ][] = array( $own[1], $x[2] );
		}
	}
}
foreach ( $parts as $hook => $calls ) {
	$GLOBALS['zdz_test_filters'][ $hook ] = function ( $rows ) use ( $calls ) {
		foreach ( $calls as $call ) {
			$rows = call_user_func( $call, $rows );
		}
		return $rows;
	};
}
ok( count( $parts['zrp_pack_entries'] ?? array() ) >= 3, "the parts of an app that add keys of their own were found" );

// Who registers: array( 'Class', 'method' ), or __CLASS__ inside the class itself.
$consumers = ZDZ_Identity_Pack::settings_consumers();
$asked     = 0;
foreach ( $files as $path => $src ) {
	preg_match_all( "/add_filter\(\s*'zdz_identity_pack_consumers',\s*(?:array\(|\[)\s*(?:'(\w+)'|__CLASS__)\s*,\s*'(\w+)'/", $src, $m, PREG_SET_ORDER );
	foreach ( $m as $x ) {
		$class = $x[1];
		if ( '' === $class && preg_match( '/^\s*(?:final\s+|abstract\s+)?class\s+(\w+)/m', $src, $own ) ) {
			$class = $own[1];
		}
		$asked++;
		$got = call_user_func( array( $class, $x[2] ), $consumers );
		ok( is_array( $got ) && count( $got ) > count( $consumers ), "$class::{$x[2]}() adds its entry" );
		$consumers = is_array( $got ) ? $got : $consumers;
	}
}
ok( $asked >= 20, "the registrations were found ($asked)" );

// The paths each file is read for. An entry without paths reads the keys its class says; the guide names them by hand.
$read  = array();
$whole = array();
foreach ( $consumers as $c ) {
	foreach ( (array) $c['files'] as $file ) {
		foreach ( (array) ( $c['paths'][ $file ] ?? array() ) as $p ) {
			$read[ $file ][ $p ] = true;
		}
		if ( empty( $c['paths'][ $file ] ) ) {
			$whole[ $file ] = true;
		}
	}
}

$guide = (string) file_get_contents( $root . '/zorderz/identity-packs/README.md' );
foreach ( ZDZ_Identity_Pack::KNOWN as $file ) {
	if ( ! preg_match( '/^\| `' . preg_quote( $file, '/' ) . '\.yml` \|[^|]*\|(.*)\|$/m', $guide, $row ) ) {
		ok( false, "the guide's table has a row for $file.yml" );
		continue;
	}
	// The keys of the row; ".url" after "documents_gateway.url" is a sibling of it; "ledger.*" is everything under it.
	preg_match_all( '/`([^`]+)`/', $row[1], $m );
	$named  = array();
	$parent = '';
	foreach ( $m[1] as $key ) {
		if ( '.' === $key[0] ) {
			$key = $parent . $key;
		} elseif ( false !== strrpos( $key, '.' ) ) {
			$parent = substr( $key, 0, strrpos( $key, '.' ) );
		}
		$named[] = str_replace( '[]', '', preg_replace( '/\.\*$/', '', $key ) );
	}
	foreach ( array_keys( $read[ $file ] ?? array() ) as $p ) {
		$there = array_filter( $named, function ( $n ) use ( $p ) { return $n === $p || 0 === strpos( $p, "$n." ) || 0 === strpos( $n, "$p." ); } );
		ok( (bool) $there, "$file.yml $p is read, and the guide's table does not name it" );
	}
	if ( in_array( $file, array( 'profile', 'org', 'parties' ), true ) || isset( $whole[ $file ] ) ) {
		continue;   // the kernel, or a class that lists its keys itself, reads more of these than the registry says
	}
	foreach ( $named as $n ) {
		$real = array_filter( array_keys( $read[ $file ] ?? array() ), function ( $p ) use ( $n ) { return $n === $p || 0 === strpos( $p, "$n." ) || 0 === strpos( $n, "$p." ); } );
		ok( (bool) $real, "the guide's table names $file.yml $n, and nothing reads it" );
	}
}

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
