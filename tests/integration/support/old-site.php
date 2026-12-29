<?php
/**
 * A site of an older version, made from that version's own table statements (fixtures/<version>/tables.sql, in the order
 * it sent them), the version numbers its installers left (options.json) and made-up rows: those of rows.json, and two of
 * its own making in every other table, so that whatever table a later version changes has something in it.
 *
 * {prefix} and {charset} in the statements stand for the site's table prefix and character set. The site was moved since: its
 * tables have another collation than WordPress gives a new one here (table-collation.php).
 *
 * @package Zorderz\Tests
 */

final class ZDZ_Old_Site {

	/** The versions there is a fixture for. */
	public static function versions(): array {
		return array_map( 'basename', glob( dirname( __DIR__ ) . '/fixtures/*', GLOB_ONLYDIR ) );
	}

	private static function file( string $version, string $name ): string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $version . '/' . $name );
	}

	/** The collation its tables came with; '' on SQLite, which has none. */
	const CAME_WITH = 'utf8mb4_general_ci';

	/** Make the site. Returns every row as the database gives it back: table => rows. */
	public static function put( string $version ): array {
		global $wpdb;
		$tables = array();
		foreach ( explode( ";\n", self::file( $version, 'tables.sql' ) ) as $sql ) {
			if ( '' === trim( $sql ) ) {
				continue;
			}
			$wpdb->query( strtr( $sql, array( '{prefix}' => $wpdb->prefix, '{charset}' => (string) preg_replace( '/COLLATE \w+/', 'COLLATE ' . self::CAME_WITH, $wpdb->get_charset_collate() ) ) ) );
			if ( preg_match( '/^CREATE TABLE (?:IF NOT EXISTS )?`?\{prefix\}(\w+)/', $sql, $m ) ) {
				$tables[ $m[1] ] = true;
			}
		}
		foreach ( json_decode( self::file( $version, 'options.json' ), true ) as $name => $value ) {
			update_option( $name, $value );
		}
		$rows = json_decode( self::file( $version, 'rows.json' ), true );
		$back = array();
		foreach ( array_keys( $tables ) as $table ) {
			foreach ( $rows[ $table ] ?? array( self::made_up( $table, 1 ), self::made_up( $table, 2 ) ) as $row ) {
				$wpdb->insert( $wpdb->prefix . $table, $row );
			}
			$back[ $table ] = $wpdb->get_results( "SELECT * FROM `{$wpdb->prefix}{$table}`", ARRAY_A );
		}
		return $back;
	}

	/** A row with something in every column, by the column's type; $n tells one row from another. */
	private static function made_up( string $table, int $n ): array {
		global $wpdb;
		$row = array();
		foreach ( $wpdb->get_results( "DESCRIBE `{$wpdb->prefix}{$table}`" ) as $i => $c ) {
			$type = strtolower( $c->Type );
			if ( preg_match( '/^(?:var)?char\((\d+)\)/', $type, $m ) ) {
				$value = 0 === strpos( $type, 'char' ) ? str_pad( (string) $n, (int) $m[1], 'a' ) : substr( "{$n} {$c->Field}", 0, (int) $m[1] );
			} elseif ( false !== strpos( $type, 'text' ) ) {
				$value = preg_match( '/_?json$/', $c->Field ) ? '{"row":' . $n . '}' : "{$c->Field} of row {$n}";
			} elseif ( 0 === strpos( $type, 'tinyint' ) ) {
				$value = $n % 2;
			} elseif ( false !== strpos( $type, 'int' ) ) {
				$value = 100 * $n + $i;
			} elseif ( preg_match( '/^(date|datetime|timestamp)\b/', $type, $m ) ) {
				$value = sprintf( '2026-11-%02d', $n ) . ( 'date' === $m[1] ? '' : ' 10:00:00' );
			} else {
				$value = $n + 0.5;
			}
			$row[ $c->Field ] = $value;
		}
		return $row;
	}
}
