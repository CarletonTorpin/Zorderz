<?php
/**
 * What a table's definition may look like, for every CREATE TABLE in the theme and the apps.
 *
 * WordPress's dbDelta() makes a table and brings an older one up to date by reading the statement line by line and
 * comparing it with what the database says. It is easy to write a definition that every server accepts and dbDelta
 * cannot match: then each update of the site alters the same columns again (each time locking the table), or never adds
 * a new column at all. And MySQL and MariaDB differ: a default on a TEXT column or an unquoted reserved word works on
 * one and stops the installation on the other.
 *
 * Each rule below is one such case. The definitions are found by reading the code (support/table-definitions.php), so a
 * new table is covered on the day it is written. What a real server makes of them is tests/integration/SchemaTest.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/table-definitions.php';

final class SchemaDefinitionsTest extends TestCase {

	/** What a server shows for an integer column written without a width (MySQL before 8.0.17, every MariaDB). */
	const WIDTHS = array(
		'tinyint'            => 'tinyint(4)',
		'tinyint unsigned'   => 'tinyint(3) unsigned',
		'smallint'           => 'smallint(6)',
		'smallint unsigned'  => 'smallint(5) unsigned',
		'mediumint'          => 'mediumint(9)',
		'mediumint unsigned' => 'mediumint(8) unsigned',
		'int'                => 'int(11)',
		'int unsigned'       => 'int(10) unsigned',
		'bigint'             => 'bigint(20)',
		'bigint unsigned'    => 'bigint(20) unsigned',
	);

	/** Types a server stores under another name, so the definition never matches the table again. */
	const RENAMED = array( 'bool', 'boolean', 'integer', 'dec', 'numeric', 'fixed', 'real', 'json', 'serial' );

	private static function definitions(): array {
		static $all = null;
		$all = $all ?? ZDZ_Table_Definitions::all( dirname( __DIR__, 2 ) );
		return $all;
	}

	/**
	 * Calls $look for every column of every table: $look( name, type in lower case, the column's line as written ), and
	 * collects what it complains about with the file and line of the table.
	 */
	private function each_column( callable $look ): array {
		$bad = array();
		foreach ( self::definitions() as $d ) {
			foreach ( $d['columns'] as $name => $line ) {
				$type = preg_match( '/^`?\w+`?\s+([a-z]+(?:\s*\([^)]*\))?(?:\s+unsigned)?)/i', $line, $m ) ? strtolower( preg_replace( '/\s+/', ' ', $m[1] ) ) : '';
				$says = $look( (string) $name, $type, $line );
				if ( null !== $says ) {
					$bad[] = "{$d['file']}:{$d['line']} {$name}: {$says}";
				}
			}
		}
		return $bad;
	}

	private function assertNone( array $bad, string $why ): void {
		$this->assertEmpty( $bad, $why . "\n  " . implode( "\n  ", $bad ) . "\n" );
	}

	public function test_the_definitions_are_found(): void {
		$all = self::definitions();
		$this->assertGreaterThan( 150, count( $all ) );
		foreach ( $all as $d ) {
			$this->assertNotEmpty( $d['columns'], $d['file'] . ':' . $d['line'] . ' has no column this test can read' );
			$this->assertCount( count( $d['columns'] ) + count( $d['keys'] ), $d['lines'], $d['file'] . ':' . $d['line'] . ' has a part that is neither a column nor a key: ' . implode( ' | ', $d['lines'] ) );
		}
	}

	public function test_each_column_and_key_has_a_line_of_its_own(): void {
		$bad = array();
		foreach ( self::definitions() as $d ) {
			$body  = substr( $d['sql'], strpos( $d['sql'], '(' ) + 1, strrpos( $d['sql'], ')' ) - strpos( $d['sql'], '(' ) - 1 );
			$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $body ) ), 'strlen' ) );
			if ( count( $lines ) !== count( $d['lines'] ) ) {
				$bad[] = "{$d['file']}:{$d['line']} has " . count( $d['lines'] ) . ' columns and keys on ' . count( $lines ) . ' lines';
			}
			foreach ( $lines as $line ) {
				if ( preg_match( '~^(--|#|/\*)~', $line ) || false !== strpos( $line, ';' ) ) {
					$bad[] = "{$d['file']}:{$d['line']} dbDelta would read this as a column, or as the end of the statement: {$line}";
				}
			}
		}
		$this->assertNone( $bad, 'dbDelta() reads one column or key per line, and nothing else.' );
	}

	public function test_one_space_stands_between_a_column_and_its_type(): void {
		$this->assertNone(
			$this->each_column( function ( $name, $type, $line ) {
				return preg_match( '/^`?\w+`? \S/', $line ) ? null : 'write "' . preg_replace( '/^(`?\w+`?)\s+/', '$1 ', $line ) . '"';
			} ),
			'After a column\'s name dbDelta() looks one space further for its type. With more spaces (columns lined up) it reads no type and alters the column again on every update.'
		);
	}

	public function test_an_integer_has_the_width_a_server_shows(): void {
		$this->assertNone(
			$this->each_column( function ( $name, $type ) {
				return isset( self::WIDTHS[ $type ] ) ? 'write ' . self::WIDTHS[ $type ] . ", not {$type}" : null;
			} ),
			'MariaDB and older MySQL give an integer a width by themselves. Before WordPress 7.2 dbDelta() takes that for a change and alters the column again on every update.'
		);
	}

	public function test_a_type_keeps_its_name(): void {
		$this->assertNone(
			$this->each_column( function ( $name, $type ) {
				$word = preg_replace( '/[^a-z].*/', '', $type );
				if ( in_array( $word, self::RENAMED, true ) ) {
					return "a server stores {$word} under another name";
				}
				return 'decimal' === $type ? 'write its size: decimal(10,0)' : null;
			} ),
			'The definition has to say what the server will say, or dbDelta() alters the column again on every update.'
		);
	}

	public function test_a_quoted_default_is_written_as_the_server_shows_it(): void {
		$this->assertNone(
			$this->each_column( function ( $name, $type, $line ) {
				if ( ! preg_match( "/\bDEFAULT\s+'([^']*)'/i", $line, $m ) ) {
					return null;
				}
				if ( preg_match( '/^decimal\(\d+,\s*(\d+)\)/', $type, $t ) ) {
					$want = number_format( (float) $m[1], (int) $t[1], '.', '' );
					return $want === $m[1] ? null : "DEFAULT '{$m[1]}' is shown as '{$want}'";
				}
				if ( preg_match( '/^[a-z]*int\b/', $type ) ) {
					return (string) (int) $m[1] === $m[1] ? null : "DEFAULT '{$m[1]}' is no whole number";
				}
				if ( preg_match( '/^(datetime|timestamp)\b/', $type ) ) {
					return preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $m[1] ) ? null : "DEFAULT '{$m[1]}' is shown in full";
				}
				return null;
			} ),
			'dbDelta() compares a quoted default letter by letter with what the server shows, and sets it again on every update when they differ.'
		);
	}

	public function test_no_text_column_has_a_default(): void {
		$this->assertNone(
			$this->each_column( function ( $name, $type, $line ) {
				return preg_match( '/^(tiny|medium|long)?(text|blob)\b/', $type ) && preg_match( '/\bDEFAULT\b(?!\s+NULL\b)/i', $line ) ? 'has a default' : null;
			} ),
			'MySQL refuses a default on a TEXT or BLOB column, and the whole table with it (MariaDB takes it).'
		);
	}

	public function test_a_key_is_never_part_of_a_columns_line(): void {
		$this->assertNone(
			$this->each_column( function ( $name, $type, $line ) {
				return preg_match( "/\b(PRIMARY\s+KEY|UNIQUE)\b/i", preg_replace( "/'[^']*'/", '', $line ) ) ? 'makes its key in its own line' : null;
			} ),
			'When dbDelta() changes such a column it makes the key a second time, which is an error. A key has a line of its own.'
		);
	}

	public function test_a_reserved_word_is_quoted(): void {
		$bad = array();
		foreach ( self::definitions() as $d ) {
			foreach ( $d['lines'] as $line ) {
				if ( preg_match( '/^(?:PRIMARY\s+KEY|(?:UNIQUE|FULLTEXT)\s+(?:KEY|INDEX)|KEY|INDEX)\s*(`?\w*`?)\s*\((.*)\)$/i', $line, $k ) ) {
					$names = array_merge( array( $k[1] ), preg_split( '/\s*,\s*/', preg_replace( '/\(\d+\)|\s+(?:ASC|DESC)\b/i', '', $k[2] ) ) );
				} else {
					$names = array( preg_match( '/^(`?\w+`?)\s/', $line, $c ) ? $c[1] : '' );
				}
				foreach ( $names as $name ) {
					if ( '' !== $name && '`' !== $name[0] && ZDZ_Table_Definitions::is_reserved( $name ) ) {
						$bad[] = "{$d['file']}:{$d['line']} {$name}";
					}
				}
			}
		}
		$this->assertNone( $bad, 'A word MySQL or MariaDB keeps for itself is no name without backticks: on that server the table is not made.' );
	}

	public function test_a_key_names_real_columns_and_fits(): void {
		$bad = array();
		foreach ( self::definitions() as $d ) {
			$columns = array_change_key_case( $d['columns'] );
			$at      = "{$d['file']}:{$d['line']}";
			$names   = array();
			foreach ( $d['keys'] as $key ) {
				$label = $key['type'] . ' ' . $key['name'];
				if ( 'PRIMARY' !== $key['name'] && ( '' === (string) $key['name'] || isset( $names[ strtolower( $key['name'] ) ] ) ) ) {
					$bad[] = "{$at} {$label}: a key needs a name of its own";
				}
				$names[ strtolower( (string) $key['name'] ) ] = true;
				$bytes = 0;
				foreach ( $key['columns'] as $col ) {
					preg_match( '/^(\w+?)(?:\((\d+)\))?(?:ASC|DESC)?$/', $col, $m );
					$line = $columns[ strtolower( $m[1] ?? '' ) ] ?? null;
					if ( null === $line ) {
						$bad[] = "{$at} {$label}: there is no column {$col}";
						continue;
					}
					$prefix = (int) ( $m[2] ?? 0 );
					if ( preg_match( '/^`?\w+`?\s+(?:tiny|medium|long)?(?:text|blob)\b/i', $line ) ) {
						if ( ! $prefix && 0 !== strpos( $key['type'], 'FULLTEXT' ) ) {
							$bad[] = "{$at} {$label}: {$col} is a TEXT column, whose key needs a length";
						}
						$bytes += $prefix * 4;
					} elseif ( preg_match( '/^`?\w+`?\s+(?:var)?char\s*\((\d+)\)(.*)/i', $line, $c ) ) {
						$chars = $prefix ? $prefix : (int) $c[1];
						$one   = preg_match( '/\b(ascii|latin1|binary)\b/i', $c[2] ) ? 1 : 4;
						$bytes += $chars * $one + 2;
					} else {
						$bytes += 9;
					}
				}
				if ( $bytes > 3072 ) {
					$bad[] = "{$at} {$label}: {$bytes} bytes, more than the 3072 a key may have";
				}
			}
		}
		$this->assertNone( $bad, 'A key that names no column, or is too long for its table, stops the installation.' );
	}

	public function test_a_row_fits(): void {
		$bad = array();
		foreach ( self::definitions() as $d ) {
			$bytes = 0;
			foreach ( $d['columns'] as $line ) {
				$bytes += preg_match( '/^`?\w+`?\s+(?:var)?char\s*\((\d+)\)/i', $line, $m ) ? 4 * (int) $m[1] + 2 : 12;
			}
			if ( $bytes > 65535 ) {
				$bad[] = "{$d['file']}:{$d['line']} {$bytes} bytes";
			}
		}
		$this->assertNone( $bad, 'All columns of a row but its TEXTs have to fit in 65535 bytes, four for each character.' );
	}

	public function test_dbdelta_can_read_every_key(): void {
		$bad = array();
		foreach ( self::definitions() as $d ) {
			foreach ( $d['lines'] as $line ) {
				if ( preg_match( '/^(PRIMARY|UNIQUE|FULLTEXT|KEY|INDEX)\b/i', $line ) && ! preg_match( '/^(?:PRIMARY\s+KEY|(?:UNIQUE|FULLTEXT)\s+(?:KEY|INDEX)|KEY|INDEX)\s+(?:`?\w+`?\s+)?\(.+\)$/i', $line ) ) {
					$bad[] = "{$d['file']}:{$d['line']} {$line}";
				}
			}
		}
		$this->assertNone( $bad, 'dbDelta() reads a key as KIND, name, columns in brackets, with a space between each.' );
	}
}
