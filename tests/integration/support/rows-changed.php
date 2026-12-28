<?php
/**
 * MySQL's way of counting an UPDATE, on SQLite.
 *
 * As WordPress connects to it, MySQL (and MariaDB) answers an UPDATE with the rows it changed: a row that already has
 * every value it is given is not counted. SQLite counts the rows it found. Code that takes "no row" for "somebody else
 * was first", or for a failure, can so pass here and be wrong on a site. This gives the statement MySQL's rule before
 * SQLite sees it: rows that would not change are left out.
 *
 * Only for a developer's machine; on a server it does nothing.
 *
 * @package Zorderz\Tests
 */

final class ZDZ_Rows_Changed {

	/** Count as MySQL does from here on (once in a request). Last of the `query` filters: every other one sees the statement as written. */
	public static function start(): void {
		if ( ZDZ_DB_Watch::is_sqlite() && ! has_filter( 'query', array( __CLASS__, 'rule' ) ) ) {
			add_filter( 'query', array( __CLASS__, 'rule' ), PHP_INT_MAX );
		}
	}

	/** The `query` filter. */
	public static function rule( $sql ) {
		if ( ! is_string( $sql ) || ! preg_match( '/^\s*UPDATE\s/i', $sql ) ) {
			return $sql;
		}
		$p = self::parts( $sql );
		if ( null === $p ) {
			return $sql;
		}
		$same = array();
		foreach ( $p['set'] as $column => $value ) {
			// HEX() because text is compared here without regard to capitals, and "a" made "A" is a change
			$same[] = "COALESCE( ( {$column} IS NULL AND ( {$value} ) IS NULL ) OR ( {$column} = ( {$value} ) AND HEX( {$column} ) = HEX( {$value} ) ), 0 )";
		}
		return rtrim( $p['head'] ) . ' WHERE ' . ( '' === $p['where'] ? '' : '( ' . $p['where'] . ' ) AND ' ) . 'NOT ( ' . implode( ' AND ', $same ) . ' )';
	}

	/**
	 * A one-table UPDATE in parts, found outside quoted text and brackets: head (up to its WHERE), set (column => value, as
	 * written), where. Null for one with an ORDER BY or a LIMIT of its own, or more than one table.
	 */
	public static function parts( string $sql ): ?array {
		$at    = array();   // where each part starts
		$words = array( 'SET', 'WHERE', 'ORDER', 'LIMIT' );
		$cuts  = array();
		$depth = 0;
		$n     = strlen( $sql );
		for ( $i = 0; $i < $n; $i++ ) {
			$c = $sql[ $i ];
			if ( "'" === $c || '"' === $c || '`' === $c ) {
				for ( $i++; $i < $n; $i++ ) {
					if ( '\\' === $sql[ $i ] && '`' !== $c ) {
						$i++;
					} elseif ( $sql[ $i ] === $c ) {
						if ( ( $sql[ $i + 1 ] ?? '' ) !== $c ) {
							break;
						}
						$i++;
					}
				}
			} elseif ( '(' === $c || ')' === $c ) {
				$depth += '(' === $c ? 1 : -1;
			} elseif ( 0 === $depth && ',' === $c ) {
				$cuts[] = $i;
			} elseif ( 0 === $depth && ctype_alpha( $c ) && ! preg_match( '/[\w.]/', $sql[ $i - 1 ] ?? ' ' ) ) {
				$word = strtoupper( substr( $sql, $i, strspn( $sql, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_0123456789', $i ) ) );
				if ( in_array( $word, $words, true ) && ! isset( $at[ $word ] ) ) {
					$at[ $word ] = $i;
				}
				$i += strlen( $word ) - 1;
			}
		}
		if ( ! isset( $at['SET'] ) || isset( $at['ORDER'] ) || isset( $at['LIMIT'] ) || preg_match( '/,|\sJOIN\s/i', substr( $sql, 0, $at['SET'] ) ) ) {
			return null;
		}
		$end  = $at['WHERE'] ?? $n;
		$set  = array();
		$from = $at['SET'] + 3;
		foreach ( array_merge( array_filter( $cuts, function ( $c ) use ( $end ) { return $c < $end; } ), array( $end ) ) as $to ) {
			if ( ! preg_match( '/^\s*(`?\w+`?)\s*=\s*(.*\S)\s*$/s', substr( $sql, $from, $to - $from ), $m ) ) {
				return null;
			}
			$set[ $m[1] ] = $m[2];
			$from         = $to + 1;
		}
		return array( 'head' => substr( $sql, 0, $end ), 'set' => $set, 'where' => isset( $at['WHERE'] ) ? trim( rtrim( trim( substr( $sql, $end + 5 ) ), ';' ) ) : '' );
	}
}
