<?php
/**
 * ZRCPT_QR: a QR code of a web address, drawn here, so no address of a customer's invoice goes to a service that draws
 * codes.
 *
 * matrix() gives the squares (error correction M, up to 412 letters: versions 1 to 15) and svg() the drawing for a page.
 * A longer text has no code: both answer empty, and the page still shows the address in letters.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_QR {

	/** By version: correction bytes of a block, then blocks and their data bytes, twice where a code has two sizes of block. */
	const BLOCKS = array(
		1  => array( 10, 1, 16 ),
		2  => array( 16, 1, 28 ),
		3  => array( 26, 1, 44 ),
		4  => array( 18, 2, 32 ),
		5  => array( 24, 2, 43 ),
		6  => array( 16, 4, 27 ),
		7  => array( 18, 4, 31 ),
		8  => array( 22, 2, 38, 2, 39 ),
		9  => array( 22, 3, 36, 2, 37 ),
		10 => array( 26, 4, 43, 1, 44 ),
		11 => array( 30, 1, 50, 4, 51 ),
		12 => array( 22, 6, 36, 2, 37 ),
		13 => array( 22, 8, 37, 1, 38 ),
		14 => array( 24, 4, 40, 5, 41 ),
		15 => array( 24, 5, 41, 5, 42 ),
	);

	/** Where the small squares that hold a code straight stand, by version. */
	const ALIGN = array(
		1  => array(),
		2  => array( 6, 18 ),
		3  => array( 6, 22 ),
		4  => array( 6, 26 ),
		5  => array( 6, 30 ),
		6  => array( 6, 34 ),
		7  => array( 6, 22, 38 ),
		8  => array( 6, 24, 42 ),
		9  => array( 6, 26, 46 ),
		10 => array( 6, 28, 50 ),
		11 => array( 6, 30, 54 ),
		12 => array( 6, 32, 58 ),
		13 => array( 6, 34, 62 ),
		14 => array( 6, 26, 46, 66 ),
		15 => array( 6, 26, 48, 70 ),
	);

	/**
	 * The code of $text as rows of 0 and 1 (1 is a dark square), without the white edge around it.
	 *
	 * @return array<int,int[]> empty for an empty text or one that is too long
	 */
	public static function matrix( string $text ): array {
		$long = strlen( $text );
		foreach ( self::BLOCKS as $version => $b ) {
			$data = $b[1] * $b[2] + ( $b[3] ?? 0 ) * ( $b[4] ?? 0 );
			if ( $long && $data * 8 >= 4 + ( $version > 9 ? 16 : 8 ) + 8 * $long ) {
				return self::draw( $version, self::words( $text, $version, $data ) );
			}
		}
		return array();
	}

	/** The code as a drawing for a page, with the white edge a reader needs; '' without a code. $label says what it opens. */
	public static function svg( string $text, int $px, string $label ): string {
		$m = self::matrix( $text );
		if ( ! $m ) {
			return '';
		}
		$path = '';
		foreach ( self::runs( $m ) as $r ) {
			$path .= 'M' . ( $r[0] + 4 ) . ' ' . ( $r[1] + 4 ) . 'h' . $r[2] . 'v1h-' . $r[2] . 'z';
		}
		$size = count( $m ) + 8;
		return '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="' . esc_attr( $label ) . '" width="' . $px . '" height="' . $px . '" viewBox="0 0 ' . $size . ' ' . $size . '">'
			. '<rect width="' . $size . '" height="' . $size . '" fill="#ffffff"></rect><path fill="#000000" d="' . $path . '"></path></svg>';
	}

	/** The dark squares as runs along each row: column, row, length. */
	public static function runs( array $m ): array {
		$out = array();
		foreach ( $m as $y => $row ) {
			for ( $x = 0, $n = count( $row ); $x < $n; $x++ ) {
				$from = $x;
				while ( $x < $n && $row[ $x ] ) {
					$x++;
				}
				if ( $x > $from ) {
					$out[] = array( $from, $y, $x - $from );
				}
			}
		}
		return $out;
	}

	/* ================================================================== the bytes */

	/** The text as the code's bytes: filled up, each block with its correction, the blocks woven together. */
	private static function words( string $text, int $version, int $data ): array {
		$bits = '0100' . str_pad( decbin( strlen( $text ) ), $version > 9 ? 16 : 8, '0', STR_PAD_LEFT );
		foreach ( str_split( $text ) as $c ) {
			$bits .= str_pad( decbin( ord( $c ) ), 8, '0', STR_PAD_LEFT );
		}
		$bits  = substr( $bits . '0000', 0, $data * 8 );
		$bits .= str_repeat( '0', ( 8 - strlen( $bits ) % 8 ) % 8 );
		$bytes = array_map( 'bindec', str_split( $bits, 8 ) );
		for ( $pad = 0xEC; count( $bytes ) < $data; $pad ^= 0xEC ^ 0x11 ) {
			$bytes[] = $pad;
		}
		$b      = self::BLOCKS[ $version ];
		$sizes  = array_merge( array_fill( 0, $b[1], $b[2] ), isset( $b[3] ) ? array_fill( 0, $b[3], $b[4] ) : array() );
		$blocks = array();
		$check  = array();
		foreach ( $sizes as $n ) {
			$one      = array_splice( $bytes, 0, $n );
			$blocks[] = $one;
			$check[]  = self::correction( $one, $b[0] );
		}
		$out = array();
		foreach ( array( array( $blocks, max( $sizes ) ), array( $check, $b[0] ) ) as $part ) {
			for ( $i = 0; $i < $part[1]; $i++ ) {
				foreach ( $part[0] as $one ) {
					if ( isset( $one[ $i ] ) ) {
						$out[] = $one[ $i ];
					}
				}
			}
		}
		return $out;
	}

	/** The $n correction bytes of a block (Reed-Solomon over the 256 numbers of a byte). */
	private static function correction( array $block, int $n ): array {
		static $exp = array(), $log = array();
		if ( ! $exp ) {
			for ( $i = 0, $x = 1; $i < 255; $i++ ) {
				$exp[ $i ] = $x;
				$log[ $x ] = $i;
				$x         = $x << 1 ^ ( $x & 0x80 ? 0x11D : 0 );
			}
		}
		$times = function ( int $a, int $b ) use ( &$exp, &$log ): int {
			return $a && $b ? $exp[ ( $log[ $a ] + $log[ $b ] ) % 255 ] : 0;
		};
		$by = array( 1 );
		for ( $i = 0; $i < $n; $i++ ) {
			$by[] = 0;
			for ( $j = count( $by ) - 1; $j > 0; $j-- ) {
				$by[ $j ] ^= $times( $by[ $j - 1 ], $exp[ $i ] );
			}
		}
		$left = array_merge( $block, array_fill( 0, $n, 0 ) );
		for ( $i = 0, $k = count( $block ); $i < $k; $i++ ) {
			$lead = $left[ $i ];
			foreach ( $by as $j => $g ) {
				$left[ $i + $j ] ^= $times( $g, $lead );
			}
		}
		return array_slice( $left, count( $block ) );
	}

	/* ================================================================== the squares */

	/** The squares of a version with these bytes, under the pattern that a reader finds easiest. */
	private static function draw( int $version, array $words ): array {
		$n    = 17 + 4 * $version;
		$grid = array_fill( 0, $n, array_fill( 0, $n, 0 ) );
		$kept = $grid; // 1 where a square belongs to the code itself and holds no data
		$set  = function ( int $x, int $y, int $v ) use ( &$grid, &$kept, $n ) {
			if ( $x >= 0 && $y >= 0 && $x < $n && $y < $n ) {
				$grid[ $y ][ $x ] = $v;
				$kept[ $y ][ $x ] = 1;
			}
		};
		foreach ( array( array( 3, 3 ), array( $n - 4, 3 ), array( 3, $n - 4 ) ) as $c ) { // the three corners
			for ( $dy = -4; $dy <= 4; $dy++ ) {
				for ( $dx = -4; $dx <= 4; $dx++ ) {
					$far = max( abs( $dx ), abs( $dy ) );
					$set( $c[0] + $dx, $c[1] + $dy, (int) ( 2 !== $far && 4 !== $far ) );
				}
			}
		}
		for ( $i = 8; $i < $n - 8; $i++ ) { // the two rulers between them
			$set( $i, 6, 1 - $i % 2 );
			$set( 6, $i, 1 - $i % 2 );
		}
		$at   = self::ALIGN[ $version ];
		$last = $at ? end( $at ) : 0;
		foreach ( $at as $y ) {
			foreach ( $at as $x ) {
				if ( ( 6 === $x && 6 === $y ) || ( 6 === $x && $last === $y ) || ( $last === $x && 6 === $y ) ) {
					continue; // a corner stands there
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$set( $x + $dx, $y + $dy, (int) ( 1 !== max( abs( $dx ), abs( $dy ) ) ) );
					}
				}
			}
		}
		if ( $version >= 7 ) { // from 7 on a code says its version
			$v = $version << 12 | self::rest( $version << 12, 0x1F25, 12 );
			for ( $i = 0; $i < 18; $i++ ) {
				$set( $n - 11 + $i % 3, intdiv( $i, 3 ), $v >> $i & 1 );
				$set( intdiv( $i, 3 ), $n - 11 + $i % 3, $v >> $i & 1 );
			}
		}
		self::form( $set, $n, 0 );

		$i    = 0; // the data: two columns at a time from the right, up and down in turn
		$all  = 8 * count( $words );
		$free = array();
		for ( $right = $n - 1, $up = true; $right > 0; $right -= 2, $up = ! $up ) {
			$right = 6 === $right ? 5 : $right;
			for ( $k = 0; $k < $n; $k++ ) {
				$y = $up ? $n - 1 - $k : $k;
				foreach ( array( $right, $right - 1 ) as $x ) {
					if ( ! $kept[ $y ][ $x ] ) {
						$grid[ $y ][ $x ] = $i < $all ? $words[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) & 1 : 0;
						$free[]           = array( $x, $y );
						$i++;
					}
				}
			}
		}

		$plain = $grid;
		$best  = array();
		$least = PHP_INT_MAX;
		for ( $mask = 0; $mask < 8; $mask++ ) {
			$grid = $plain;
			foreach ( $free as $p ) {
				$grid[ $p[1] ][ $p[0] ] ^= self::masked( $mask, $p[0], $p[1] );
			}
			self::form( $set, $n, $mask );
			$cost = self::cost( $grid, $n );
			if ( $cost < $least ) {
				$least = $cost;
				$best  = $grid;
			}
		}
		return $best;
	}

	/** The squares that say the correction level (M) and the pattern, twice, and the one that is always dark. */
	private static function form( callable $set, int $n, int $mask ): void {
		$f = ( $mask << 10 | self::rest( $mask << 10, 0x537, 10 ) ) ^ 0x5412;
		for ( $i = 0; $i < 15; $i++ ) {
			$v = $f >> $i & 1;
			$set( 8, $i < 6 ? $i : ( $i < 8 ? $i + 1 : $n - 15 + $i ), $v );
			$set( $i < 8 ? $n - 1 - $i : ( 8 === $i ? 7 : 14 - $i ), 8, $v );
		}
		$set( 8, $n - 8, 1 );
	}

	private static function rest( int $v, int $by, int $bits ): int {
		for ( $i = 17; $i >= $bits; $i-- ) {
			if ( $v >> $i & 1 ) {
				$v ^= $by << ( $i - $bits );
			}
		}
		return $v;
	}

	private static function masked( int $mask, int $x, int $y ): int {
		switch ( $mask ) {
			case 0:
				return (int) ( 0 === ( $x + $y ) % 2 );
			case 1:
				return (int) ( 0 === $y % 2 );
			case 2:
				return (int) ( 0 === $x % 3 );
			case 3:
				return (int) ( 0 === ( $x + $y ) % 3 );
			case 4:
				return (int) ( 0 === ( intdiv( $y, 2 ) + intdiv( $x, 3 ) ) % 2 );
			case 5:
				return (int) ( 0 === $x * $y % 2 + $x * $y % 3 );
			case 6:
				return (int) ( 0 === ( $x * $y % 2 + $x * $y % 3 ) % 2 );
			default:
				return (int) ( 0 === ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2 );
		}
	}

	/** How hard a pattern is to read: long runs, whole blocks, shapes like a corner, and too much of one colour. */
	private static function cost( array $g, int $n ): int {
		$cost = 0;
		$dark = 0;
		for ( $a = 0; $a < $n; $a++ ) {
			$row   = implode( '', $g[ $a ] );
			$col   = implode( '', array_column( $g, $a ) );
			$dark += substr_count( $row, '1' );
			foreach ( array( $row, $col ) as $line ) {
				preg_match_all( '/0{5,}|1{5,}/', $line, $m );
				foreach ( $m[0] as $run ) {
					$cost += strlen( $run ) - 2;
				}
				$cost += 40 * ( preg_match_all( '/(?=10111010000)/', $line ) + preg_match_all( '/(?=00001011101)/', $line ) );
			}
			for ( $b = 0; $a < $n - 1 && $b < $n - 1; $b++ ) {
				$cost += 3 * (int) ( $g[ $a ][ $b ] === $g[ $a ][ $b + 1 ] && $g[ $a ][ $b ] === $g[ $a + 1 ][ $b ] && $g[ $a ][ $b ] === $g[ $a + 1 ][ $b + 1 ] );
			}
		}
		return $cost + 10 * (int) floor( abs( $dark * 20 - $n * $n * 10 ) / ( $n * $n ) );
	}
}
