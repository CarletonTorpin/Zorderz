<?php
/**
 * Reads every CREATE TABLE the code holds, from the code itself, so that a test about tables covers a new table on the
 * day it is written. Used by SchemaDefinitionsTest (what a definition may look like) and by the integration suite (what
 * the database really has).
 *
 * @package Zorderz\Tests
 */

final class ZDZ_Table_Definitions {

	/** Folders that hold no code of ours. */
	const SKIP = array( 'tests', 'vendor', 'bundled', 'node_modules', 'lib' );

	/**
	 * Words MySQL (up to 8.4 and 9) or MariaDB (up to 10.11) keeps for itself: as a name of ours each needs backticks.
	 */
	const RESERVED = '
		accessible add all alter analyze and as asc asensitive before between bigint binary blob both by call cascade case
		change char character check collate column condition constraint continue convert create cross cube cume_dist
		current_date current_role current_time current_timestamp current_user cursor database databases day_hour
		day_microsecond day_minute day_second dec decimal declare default delayed delete delete_domain_id dense_rank desc
		describe deterministic distinct distinctrow div do_domain_ids double drop dual each else elseif empty enclosed
		escaped except exists exit explain false fetch first_value float float4 float8 for force foreign from fulltext
		function generated get grant group grouping groups having high_priority hour_microsecond hour_minute hour_second if
		ignore ignore_domain_ids in index infile inner inout insensitive insert int int1 int2 int3 int4 int8 integer
		intersect interval into io_after_gtids io_before_gtids is iterate join json_table key keys kill lag last_value
		lateral lead leading leave left library like limit linear lines load localtime localtimestamp lock long longblob
		longtext loop low_priority manual master_bind master_demote_to_replica master_demote_to_slave
		master_ssl_verify_server_cert match maxvalue mediumblob mediumint mediumtext middleint minute_microsecond
		minute_second mod modifies natural no_write_to_binlog not nth_value ntile null numeric of offset on optimize
		optimizer_costs option optionally or order out outer outfile over page_checksum parallel parse_vcol_expr partition
		percent_rank portion precision primary procedure purge qualify range rank read read_write reads real recursive
		ref_system_id references regexp release rename repeat replace require resignal restrict return returning revoke
		right rlike row row_number rows schema schemas second_microsecond select sensitive separator set show signal
		smallint spatial specific sql sql_big_result sql_calc_found_rows sql_small_result sqlexception sqlstate sqlwarning
		ssl starting stats_auto_recalc stats_persistent stats_sample_pages stored straight_join system table tablesample
		terminated then tinyblob tinyint tinytext to trailing trigger true undo union unique unlock unsigned update usage
		use using utc_date utc_time utc_timestamp values varbinary varchar varcharacter varying virtual when where while
		window with write xor year_month zerofill';

	/** Is this word one a server keeps for itself? */
	public static function is_reserved( string $word ): bool {
		static $words = null;
		$words = $words ?? array_fill_keys( preg_split( '/\s+/', trim( self::RESERVED ) ), true );
		return isset( $words[ strtolower( $word ) ] );
	}

	/**
	 * Every CREATE TABLE statement in the theme and the apps.
	 *
	 * @return array[] Each { file, line, class, function, sql } and what parse() reads from sql. In sql, whatever is not
	 *                 plain text (a table's name in a variable) reads {…}.
	 */
	public static function all( string $root ): array {
		$out = array();
		foreach ( self::files( $root ) as $file ) {
			$code = (string) file_get_contents( $file );
			if ( false === stripos( $code, 'CREATE TABLE' ) ) {
				continue;
			}
			foreach ( self::strings( $code ) as $s ) {
				$at = 0;
				while ( preg_match( '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?[^\s(]+\s*\(/i', $s['text'], $m, PREG_OFFSET_CAPTURE, $at ) ) {
					$sql   = self::statement( $s['text'], $m[0][1] );
					$at    = $m[0][1] + strlen( $sql );
					$out[] = array(
						'file'     => substr( $file, strlen( $root ) + 1 ),
						'line'     => $s['line'] + substr_count( $s['text'], "\n", 0, $m[0][1] ),
						'class'    => $s['class'],
						'function' => $s['function'],
						'sql'      => $sql,
					) + self::parse( $sql );
				}
			}
		}
		return $out;
	}

	/** The theme's and the apps' PHP files. */
	public static function files( string $root ): array {
		$out = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $top ) {
			$it = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $root . '/' . $top, FilesystemIterator::SKIP_DOTS ),
					function ( $f ) {
						return $f->isDir() ? ! in_array( $f->getFilename(), self::SKIP, true ) : 'php' === $f->getExtension();
					}
				)
			);
			foreach ( $it as $f ) {
				$out[] = $f->getPathname();
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * A CREATE TABLE statement in parts: its table's name, its columns and its keys, as written.
	 *
	 * @return array { table: string, guarded: bool (IF NOT EXISTS), columns: name => its line, keys: { type, name, columns }[],
	 *                 lines: every line between the brackets, tail: what follows the closing bracket }
	 */
	public static function parse( string $sql ): array {
		preg_match( '/CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?([^\s(`]+)`?\s*\(/i', $sql, $m );
		$body  = substr( $sql, strlen( $m[0] ) );
		$close = strrpos( $body, ')' );
		$tail  = false === $close ? '' : trim( substr( $body, $close + 1 ) );
		$body  = false === $close ? $body : substr( $body, 0, $close );
		$out   = array( 'table' => $m[2], 'guarded' => '' !== trim( $m[1] ?? '' ), 'columns' => array(), 'keys' => array(), 'lines' => array(), 'tail' => $tail );
		foreach ( self::pieces( $body ) as $line ) {
			$out['lines'][] = $line;
			if ( preg_match( '/^(PRIMARY\s+KEY|(?:UNIQUE|FULLTEXT|SPATIAL)(?:\s+(?:KEY|INDEX))?|KEY|INDEX)\s*(?:`?(\w+)`?\s*)?\((.*)\)$/is', $line, $k ) ) {
				$type          = strtoupper( preg_replace( '/\s+/', ' ', $k[1] ) );
				$out['keys'][] = array(
					'type'    => $type,
					'name'    => 'PRIMARY KEY' === $type ? 'PRIMARY' : $k[2],
					'columns' => array_map( function ( $c ) { return str_replace( array( '`', ' ' ), '', $c ); }, self::pieces( $k[3] ) ),
				);
			} elseif ( preg_match( '/^`?(\w+)`?\s/', $line, $c ) ) {
				$out['columns'][ $c[1] ] = $line;
			}
		}
		return $out;
	}

	/** A comma-separated list, split where a comma is outside brackets and quotes. */
	public static function pieces( string $s ): array {
		$out   = array( '' );
		$depth = 0;
		$quote = '';
		for ( $i = 0, $n = strlen( $s ); $i < $n; $i++ ) {
			$c = $s[ $i ];
			if ( '' !== $quote ) {
				$quote = $c === $quote ? '' : $quote;
			} elseif ( "'" === $c || '"' === $c ) {
				$quote = $c;
			} elseif ( '(' === $c ) {
				$depth++;
			} elseif ( ')' === $c ) {
				$depth--;
			} elseif ( ',' === $c && 0 === $depth ) {
				$out[] = '';
				continue;
			}
			$out[ count( $out ) - 1 ] .= $c;
		}
		return array_values( array_filter( array_map( 'trim', $out ), 'strlen' ) );
	}

	/** The statement that starts at $at: up to its closing bracket and the rest of its line (engine, character set). */
	private static function statement( string $s, int $at ): string {
		$depth = 0;
		$quote = '';
		for ( $i = strpos( $s, '(', $at ), $n = strlen( $s ); $i < $n; $i++ ) {
			$c = $s[ $i ];
			if ( '' !== $quote ) {
				$quote = $c === $quote ? '' : $quote;
			} elseif ( "'" === $c ) {
				$quote = $c;
			} elseif ( '(' === $c ) {
				$depth++;
			} elseif ( ')' === $c && 0 === --$depth ) {
				break;
			}
		}
		$end = $i + 1 + strcspn( $s, ";\n", min( $i + 1, $n ) );
		return substr( $s, $at, $end - $at );
	}

	/**
	 * Every piece of text in a PHP file, put together where it is joined with dots, with the class and function it is in.
	 * What is not plain text reads {…}. Comments are no text.
	 */
	public static function strings( string $code ): array {
		$out      = array();
		$tokens   = token_get_all( $code );
		$class    = '';
		$function = '';
		$depth    = 0;
		$fn_depth = null;
		$cl_depth = null;
		$line     = 1;
		$text     = null;   // the text being put together
		$from     = 0;      // the line it starts on
		$inside   = false;  // between the quotes of a text with variables in it
		$joined   = false;  // a dot was the last thing seen
		$hole     = 0;      // brackets open in a value inside the text

		$finish = function () use ( &$out, &$text, &$from, &$class, &$function, &$joined ) {
			if ( null !== $text ) {
				$out[] = array( 'text' => $text, 'line' => $from, 'class' => $class, 'function' => $function );
			}
			$text   = null;
			$joined = false;
		};
		$add = function ( string $s ) use ( &$text, &$from, &$line, &$joined, &$finish ) {
			if ( null !== $text && ! $joined ) {
				$finish();
			}
			if ( null === $text ) {
				$from = $line;
			}
			$text   = (string) $text . $s;
			$joined = false;
		};

		$n = count( $tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			$t    = $tokens[ $i ];
			$id   = is_array( $t ) ? $t[0] : null;
			$s    = is_array( $t ) ? $t[1] : $t;
			$line = is_array( $t ) ? $t[2] : ( is_array( $tokens[ $i + 1 ] ?? null ) ? $tokens[ $i + 1 ][2] : $line );

			if ( $inside ) {
				if ( $hole > 0 ) {
					$hole += '{' === $s || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ? 1 : ( '}' === $s ? -1 : 0 );
				} elseif ( T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
					$hole  = 1;
					$text .= '{…}';
				} elseif ( T_ENCAPSED_AND_WHITESPACE === $id ) {
					$text .= stripcslashes( $s );
				} elseif ( '"' === $s || T_END_HEREDOC === $id ) {
					$inside = false;
					$joined = false;
				} elseif ( T_VARIABLE === $id ) {
					$text .= '{…}';
				}
				continue;
			}
			if ( T_WHITESPACE === $id || T_COMMENT === $id || T_DOC_COMMENT === $id ) {
				continue;
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$add( "'" === $s[0] ? strtr( substr( $s, 1, -1 ), array( "\\'" => "'", '\\\\' => '\\' ) ) : stripcslashes( substr( $s, 1, -1 ) ) );
				continue;
			}
			if ( '"' === $s || T_START_HEREDOC === $id ) {
				$add( '' );
				$inside = true;
				continue;
			}
			if ( '.' === $s && null !== $text ) {
				$joined = true;
				continue;
			}
			if ( null !== $text && $joined ) {
				// A value between the dots: a variable, a call. It ends at the next dot, or with the expression.
				$text .= '{…}';
				$open  = 0;
				for ( ; $i < $n; $i++ ) {
					$u = is_array( $tokens[ $i ] ) ? '' : $tokens[ $i ];
					if ( 0 === $open && in_array( $u, array( '.', ';', ',', ')', ']', '?', ':' ), true ) ) {
						break;
					}
					$open += in_array( $u, array( '(', '[', '{' ), true ) ? 1 : ( in_array( $u, array( ')', ']', '}' ), true ) ? -1 : 0 );
				}
				$joined = $i < $n && '.' === $tokens[ $i ];
				if ( ! $joined ) {
					$finish();
					$i--;
				}
				continue;
			}
			$finish();
			if ( T_CLASS === $id || T_TRAIT === $id ) {
				for ( $j = $i + 1; $j < $n && T_WHITESPACE === ( is_array( $tokens[ $j ] ) ? $tokens[ $j ][0] : null ); $j++ ) {} // phpcs:ignore
				if ( is_array( $tokens[ $j ] ?? null ) && T_STRING === $tokens[ $j ][0] && null === $cl_depth ) {
					$class    = $tokens[ $j ][1];
					$cl_depth = $depth;
				}
			} elseif ( T_FUNCTION === $id && null === $fn_depth ) {
				for ( $j = $i + 1; $j < $n && ( '&' === $tokens[ $j ] || T_WHITESPACE === ( is_array( $tokens[ $j ] ) ? $tokens[ $j ][0] : null ) ); $j++ ) {} // phpcs:ignore
				if ( is_array( $tokens[ $j ] ?? null ) && T_STRING === $tokens[ $j ][0] ) {
					$function = $tokens[ $j ][1];
					$fn_depth = $depth;
				}
			} elseif ( '{' === $s ) {
				$depth++;
			} elseif ( '}' === $s ) {
				$depth--;
				if ( $depth === $fn_depth ) {
					$function = '';
					$fn_depth = null;
				}
				if ( $depth === $cl_depth ) {
					$class    = '';
					$cl_depth = null;
				}
			} elseif ( ';' === $s && $depth === $fn_depth ) {
				$function = ''; // a function without a body (an interface's)
				$fn_depth = null;
			}
		}
		$finish();
		return $out;
	}
}
