<?php
/**
 * Make zorderz-apps/class-files.php: the apps' files that hold classes and do nothing when they are read.
 *
 *     php bin/class-files.php
 *
 * Run it after a class file was added, renamed, or given something that runs by itself. zorderz-apps/class-loader.php
 * says what the list is for; tests/unit/ClassFilesTest.php fails while it is out of date.
 *
 * A file is listed when all that stands in it beside its classes, interfaces, and traits is: the check for ABSPATH,
 * declare( strict_types=1 ), and require_once of another listed file beside it. A class may stand in a check that it
 * is not there yet. A call, a function, a constant, or a variable outside the classes keeps a file off the list.
 *
 * @package Zorderz
 */

/** The classes of a file that does nothing when it is read; null for any other file. */
function zdz_classes_of( string $file, array $asking = array() ): ?array {
	static $known = array();
	$file = (string) realpath( $file );
	if ( '' === $file || isset( $asking[ $file ] ) ) {
		return '' === $file ? null : array(); // two files that ask for each other: neither is held against the other
	}
	if ( ! array_key_exists( $file, $known ) ) {
		$asking[ $file ] = true;
		$answer          = zdz_only_classes( token_get_all( (string) file_get_contents( $file ) ), dirname( $file ), $asking );
		if ( count( $asking ) > 1 && null !== $answer ) {
			return $answer; // asked on the way to another file, perhaps in a circle: worked out again when it is its own turn
		}
		$known[ $file ] = $answer;
	}
	return $known[ $file ];
}

/** The names of the classes in these tokens if nothing else happens in them, else null. */
function zdz_only_classes( array $tokens, string $dir, array $asking ): ?array {
	$tokens = array_values( array_filter( $tokens, static function ( $t ) { return ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG ), true ); } ) );
	$word   = static function ( $t ): string { return is_array( $t ) ? $t[1] : $t; };
	$kind   = static function ( $t ) { return is_array( $t ) ? $t[0] : $t; };
	$end    = static function ( int $from ) use ( $tokens, $kind ): int { // the place after the block that opens at or after $from
		for ( $i = $from, $deep = 0, $n = count( $tokens ); $i < $n; $i++ ) {
			$k = $kind( $tokens[ $i ] );
			if ( '{' === $k || T_CURLY_OPEN === $k || T_DOLLAR_OPEN_CURLY_BRACES === $k ) {
				$deep++;
			} elseif ( '}' === $k && 0 === --$deep ) {
				return $i + 1;
			}
		}
		return $n;
	};
	$names = array();
	for ( $i = 0, $n = count( $tokens ); $i < $n; ) {
		$k = $kind( $tokens[ $i ] );
		if ( in_array( $k, array( T_FINAL, T_ABSTRACT, T_CLASS, T_INTERFACE, T_TRAIT ), true ) ) {
			while ( T_STRING !== $kind( $tokens[ $i ] ) ) {
				$i++;
			}
			$names[] = $word( $tokens[ $i ] );
			$i       = $end( $i );
			continue;
		}
		// Any other statement, as far as its ";" or the end of its block.
		$from = $i;
		while ( $i < $n && ! in_array( $kind( $tokens[ $i ] ), array( ';', '{', ':' ), true ) ) {
			$i++;
		}
		$head = implode( ' ', array_map( $word, array_slice( $tokens, $from, $i - $from ) ) );
		$at   = $i < $n ? $kind( $tokens[ $i ] ) : '';
		if ( ';' === $at ) {
			$i++;
			if ( preg_match( '/^(defined \( \'ABSPATH\' \) \|\| (exit|die)( \( \))?|if \( ! defined \( \'ABSPATH\' \) \) (exit|return|die)( \( \))?|declare \( strict_types = 1 \))$/', $head ) ) {
				continue;
			}
			if ( preg_match( '/^require_once (__DIR__|dirname \( __DIR__ \)) \. \'([^\']+\.php)\'$/', $head, $m ) ) {
				$more = zdz_classes_of( ( '__DIR__' === $m[1] ? $dir : dirname( $dir ) ) . $m[2], $asking );
				if ( null !== $more ) {
					continue;
				}
			}
			return null;
		}
		if ( '{' === $at ) {
			$to    = $end( $i );
			$block = array_slice( $tokens, $i + 1, $to - $i - 2 );
			$i     = $to;
			if ( 'if ( ! defined ( \'ABSPATH\' ) )' === $head && preg_match( '/^(exit|return|die)( \( \))? ;$/', implode( ' ', array_map( $word, $block ) ) ) ) {
				continue;
			}
		} elseif ( ':' === $at ) { // if ( … ) : … endif;
			for ( $to = $i; $to < $n && T_ENDIF !== $kind( $tokens[ $to ] ); $to++ );
			$block = array_slice( $tokens, $i + 1, $to - $i - 1 );
			$i     = $to + 2;
		} else {
			return null;
		}
		if ( ! preg_match( '/^if \( ! class_exists \( \'(\w+)\'( , false)? \) \)$/', $head, $m ) ) {
			return null;
		}
		$more = zdz_only_classes( $block, $dir, $asking );
		if ( null === $more || ( $more && array( $m[1] ) !== $more ) ) {
			return null;
		}
		$names = array_merge( $names, $more );
	}
	return $names;
}

/** The files that this one asks for with require_once, and what those ask for in turn. */
function zdz_files_with( string $file, array $found = array() ): array {
	preg_match_all( '/\brequire_once\s+(__DIR__|dirname\(\s*__DIR__\s*\))\s*\.\s*\'([^\']+\.php)\'\s*;/', zdz_outside_classes( $file ), $all, PREG_SET_ORDER );
	foreach ( $all as $m ) {
		$next = (string) realpath( ( '__DIR__' === $m[1] ? dirname( $file ) : dirname( $file, 2 ) ) . $m[2] );
		if ( '' !== $next && ! isset( $found[ $next ] ) ) {
			$found[ $next ] = true;
			$found          = zdz_files_with( $next, $found );
		}
	}
	return $found;
}

/** What stands in a file before its first class: there it asks for others. */
function zdz_outside_classes( string $file ): string {
	return (string) preg_split( '/^\s*(?:final\s+|abstract\s+)*(?:class|interface|trait)\s+\w/m', (string) file_get_contents( $file ), 2 )[0];
}

/** Every such file of the apps under this folder: its path => its classes, and in 'with' the listed files it asks for. */
function zdz_class_files( string $apps ): array {
	$list = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $apps, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		$path = strtr( substr( (string) $f, strlen( rtrim( $apps, '/' ) ) + 1 ), '\\', '/' );
		if ( 'php' !== $f->getExtension() || ! preg_match( '#^[a-z0-9-]+/(?!tests/|vendor/)(?:[\w-]+/)*(?:class|trait|interface)-[\w-]+\.php$#', $path ) ) {
			continue;
		}
		$names = zdz_classes_of( (string) $f );
		if ( $names ) {
			$list[ $path ] = $names;
		}
	}
	ksort( $list );
	$with = array();
	$base = rtrim( (string) realpath( $apps ), '/' ) . '/';
	foreach ( array_keys( $list ) as $path ) {
		foreach ( array_keys( zdz_files_with( $base . $path ) ) as $f ) {
			$f = 0 === strncmp( $f, $base, strlen( $base ) ) ? strtr( substr( $f, strlen( $base ) ), '\\', '/' ) : '';
			if ( $f !== $path && isset( $list[ $f ] ) ) {
				$with[ $path ][] = $f;
			}
		}
	}
	return array( 'classes' => $list, 'with' => $with );
}

/** The list as the file that is shipped. */
function zdz_class_files_php( array $all ): string {
	$some = static function ( array $names ): string { return 1 === count( $names ) ? "'" . $names[0] . "'" : "array( '" . implode( "', '", $names ) . "' )"; };
	$out  = "<?php\n/**\n * The apps' files that hold classes and do nothing when they are read: class-loader.php reads each when one of its\n * classes is first used. 'classes': the file => what it holds. 'with': the file => the listed files it asks for itself.\n * Made by bin/class-files.php; do not edit.\n *\n * @package Zorderz\n */\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nreturn array(\n";
	foreach ( $all as $what => $list ) {
		$out .= "\t'" . $what . "' => array(\n";
		foreach ( $list as $path => $names ) {
			$out .= "\t\t'" . $path . "' => " . $some( $names ) . ",\n";
		}
		$out .= "\t),\n";
	}
	return $out . ");\n";
}

if ( 'cli' === PHP_SAPI && isset( $argv[0] ) && realpath( $argv[0] ) === __FILE__ ) {
	$list = zdz_class_files( dirname( __DIR__ ) . '/zorderz-apps/apps' );
	file_put_contents( dirname( __DIR__ ) . '/zorderz-apps/class-files.php', zdz_class_files_php( $list ) );
	echo count( $list['classes'] ), ' files, ', count( $list['with'] ), " of them with others\n";
}
