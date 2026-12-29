<?php
/**
 * Which clock a stored time is on. An app writes a time in UTC or in the site's own time, and each reader knows which.
 * A column that an insert leaves out is filled in by the database server, on a clock of its own that the site cannot
 * know: a lead from five minutes ago is then hours old, and an estimate of the evening is dated tomorrow. So an insert
 * names every such column, and no query compares a stored time with the server's clock. The few that may are listed here
 * with the reason.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class StoredTimesTest extends TestCase {

	/** table => why an insert may leave its time to the database. */
	const LEFT_TO_THE_DATABASE = array(
		'zdz_audit_log'         => 'every reader asks the database for the moment (UNIX_TIMESTAMP, FROM_UNIXTIME)',
		'zcc_audit_log'         => 'its one reader asks the database for the moment (UNIX_TIMESTAMP)',
		'zcc_commission_ledger' => 'no reader',
		'zcc_rep_overrides'     => 'no reader',
		'zdz_user_goals'        => 'no reader',
		'zib_extracts'          => 'no reader: a fact\'s day is its email\'s, received_at',
		'zib_tags'              => 'no reader',
	);

	/** file => how many times its queries may ask for the server's clock, and why. */
	const ASKS_THE_SERVER = array(
		'zorderz-apps/apps/commission/includes/class-zcc-ledger.php'        => array( 1, 'finalized_at: set or not is read, and its day by Dot Plot, which takes it for the server\'s time' ),
		'zorderz-apps/apps/dotplot/includes/class-zdp-marks.php'            => array( 1, 'how far the server\'s time is from UTC, to read a column it wrote' ),
		'zorderz-apps/apps/estimate/includes/class-zest-db.php'             => array( 1, 'the edge of a year of active days' ),
		'zorderz-apps/apps/messaging/includes/class-zim-notifications.php'  => array( 2, 'cancelled_at, fired_at: set or not is all that is read' ),
		'zorderz-apps/apps/messaging/includes/class-zim-push.php'           => array( 1, 'rotated_at: set or not is all that is read' ),
	);

	/** @var array<string,string> file => its code, without its comments (each keeps its lines) */
	private static $code = array();

	/** @var array<string,string[]> class or trait => the files it is in */
	private static $classes = array();

	public static function setUpBeforeClass(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				$name = substr( $f->getPathname(), strlen( $root ) + 1 );
				if ( '.php' === substr( $name, -4 ) && ! preg_match( '#/(tests|vendor|bundled)/#', $name ) ) {
					$s = '';
					foreach ( token_get_all( (string) file_get_contents( $f->getPathname() ) ) as $t ) {
						$s .= ! is_array( $t ) ? $t : ( in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? str_repeat( "\n", substr_count( $t[1], "\n" ) ) : $t[1] );
					}
					self::$code[ $name ] = $s;
					if ( preg_match_all( '/^\s*(?:final\s+|abstract\s+)*(?:class|trait)\s+(\w+)/mi', $s, $m ) ) {
						foreach ( $m[1] as $class ) {
							self::$classes[ strtolower( $class ) ][] = $name;
						}
					}
				}
			}
		}
	}

	public static function tearDownAfterClass(): void {
		self::$code    = array();
		self::$classes = array();
	}

	/** What closes the bracket that opens at $i: the text between. */
	private static function inside( string $s, int $i ): string {
		$n = strlen( $s );
		for ( $d = 0, $j = $i; $j < $n; $j++ ) {
			if ( '\'' === $s[ $j ] || '"' === $s[ $j ] ) {
				for ( $q = $s[ $j ], $j++; $j < $n && $s[ $j ] !== $q; $j++ ) {
					$j += '\\' === $s[ $j ] ? 1 : 0;
				}
			} elseif ( '(' === $s[ $j ] || '[' === $s[ $j ] ) {
				$d++;
			} elseif ( ( ')' === $s[ $j ] || ']' === $s[ $j ] ) && 0 === --$d ) {
				return substr( $s, $i + 1, $j - $i - 1 );
			}
		}
		return substr( $s, $i + 1 );
	}

	/** Every table with a time the database fills in: [ table without its prefix => [ column ] ]. */
	private static function server_clock_columns(): array {
		$out = array();
		foreach ( self::$code as $file => $s ) {
			preg_match_all( '/CREATE TABLE(?: IF NOT EXISTS)?\s+(\S+)\s*\(/i', $s, $m, PREG_OFFSET_CAPTURE );
			foreach ( $m[0] as $k => $at ) {
				$body = self::inside( $s, $at[1] + strlen( $at[0] ) - 1 );
				if ( preg_match_all( '/^\s*`?(\w+)`?\s+(?:datetime|timestamp)\b[^,\n]*DEFAULT\s+CURRENT_TIMESTAMP/im', $body, $c ) ) {
					$table = self::table( $m[1][ $k ][0], $file, $s, $at[1] );
					if ( '' === $table ) {
						$table = '? ' . $file . ' ' . $m[1][ $k ][0];
					}
					$out[ $table ] = array_values( array_unique( array_merge( $out[ $table ] ?? array(), $c[1] ) ) );
				}
			}
		}
		return $out;
	}

	/** The table an expression stands for, without its prefix ("$t", "ZEST_DB::jobs_table()", "$wpdb->prefix . 'zl_leads'"); '' when it cannot be told. */
	private static function table( string $x, string $file, string $s, int $at, int $deep = 0 ): string {
		$x = trim( $x, " \t\n`" );
		if ( $deep > 4 || '' === $x ) {
			return '';
		}
		if ( preg_match( '/(\w+)::([A-Z][A-Z_]+)\b(?!\s*\()/', $x, $m ) ) {
			foreach ( self::class_code( $m[1], $file ) as $c ) {
				if ( preg_match( '/const\s+' . $m[2] . '\s*=\s*[\'"](\w+)[\'"]/', $c, $v ) ) {
					return $v[1];
				}
			}
		}
		if ( preg_match( '/db->(?!prefix\b)(\w+)\}?$/', $x, $m ) || preg_match( '/\)\s*\.\s*\'(\w+)\'$/', $x, $m ) ) {
			return $m[1];   // one of WordPress's own, or a prefix chosen in brackets
		}
		if ( preg_match( '/(?:prefix|\{\$p\}|\$p\b)\}?[\s.\'"]*(\w+)/', $x, $m ) && 'prefix' !== $m[1] ) {
			return $m[1];
		}
		if ( preg_match( '/([\w$>-]+?)(?:::|->)(\w+)\s*\(\s*(?:[\'"](\w+)[\'"])?/', $x, $m ) ) {
			foreach ( self::class_code( $m[1], $file ) as $its => $c ) {
				if ( preg_match( '/function\s+' . preg_quote( $m[2], '/' ) . '\s*\([^)]*\)[^{]*\{(.*?)\n\s*\}|function\s+' . preg_quote( $m[2], '/' ) . '\s*\([^)]*\)[^{]*\{([^}\n]*)\}/s', $c, $b ) ) {
					$body = '' !== ( $b[1] ?? '' ) ? $b[1] : ( $b[2] ?? '' );
					if ( preg_match( '/return\s+(.*?);/s', $body, $r ) ) {
						$name = self::table( $r[1], $its, $c, 0, $deep + 1 );
						return '' !== $name ? $name . ( isset( $m[3] ) && '_' === substr( $name, -1 ) ? $m[3] : '' ) : '';
					}
				}
			}
			return '';
		}
		if ( preg_match( '/^\{?\$(?:this->)?(\w+)\}?$/', $x, $m ) ) {
			$before = $at > 0 ? substr( $s, 0, $at ) : $s;
			if ( preg_match_all( '/\$(?:this->)?' . $m[1] . '\s*=\s*([^;]+);/', $before, $v ) ) {
				return self::table( (string) end( $v[1] ), $file, $s, 0, $deep + 1 );
			}
		}
		return '';
	}

	/** The app a file belongs to ("zorderz-apps/apps/leads"), or the theme ("zorderz"). */
	private static function app( string $file ): string {
		return preg_match( '#^zorderz-apps/apps/[^/]+#', $file, $m ) ? $m[0] : strtok( $file, '/' );
	}

	/** The code of a class, by its file ("self", "static" and "$this": this file's own). */
	private static function class_code( string $class, string $file ): array {
		if ( in_array( $class, array( 'self', 'static', '$this' ), true ) ) {
			return array( $file => self::$code[ $file ] );
		}
		return array_intersect_key( self::$code, array_flip( self::$classes[ strtolower( $class ) ] ?? array() ) );
	}

	/** Every row an app puts in a table: [ file, line, table, the columns it names ]. */
	private static function inserts(): array {
		$out = array();
		foreach ( self::$code as $file => $s ) {
			preg_match_all( '/->insert\s*\(/', $s, $m, PREG_OFFSET_CAPTURE );
			foreach ( $m[0] as $at ) {
				$args = self::inside( $s, $at[1] + strlen( $at[0] ) - 1 );
				for ( $d = 0, $i = 0; $i < strlen( $args ) && ( $d || ',' !== $args[ $i ] ); $i++ ) {
					$d += in_array( $args[ $i ], array( '(', '[' ), true ) ? 1 : ( in_array( $args[ $i ], array( ')', ']' ), true ) ? -1 : 0 );
				}
				$row = substr( $args, $i + 1 );
				$before = substr( $s, max( 0, $at[1] - 6000 ), min( 6000, $at[1] ) );
				$known  = array();
				for ( $round = 0; $round < 3 && preg_match_all( '/\$(\w+)/', $row, $v ); $round++ ) {   // the row is, or takes up, a variable: what was put in it before
					foreach ( array_diff( array_unique( $v[1] ), $known ) as $name ) {
						$known[] = $name;
						$row    .= preg_match_all( '/\$' . $name . '\s*(?:\[[^\]]*\]\s*)?=[^=].*?;/s', $before, $w ) ? implode( "\n", $w[0] ) : '';
					}
				}
				$out[] = array( $file, substr_count( $s, "\n", 0, $at[1] ) + 1, self::table( substr( $args, 0, $i ), $file, $s, $at[1] ), $row );
			}
			preg_match_all( '/INSERT\s+(?:IGNORE\s+)?INTO\s+(.{1,90}?)\s*\(([\w`,\s]+)\)/is', $s, $m, PREG_OFFSET_CAPTURE );
			foreach ( $m[0] as $k => $at ) {
				$out[] = array( $file, substr_count( $s, "\n", 0, $at[1] ) + 1, self::table( trim( preg_replace( '/^[\'"\s.]+|[\'"\s.]+$/', '', $m[1][ $k ][0] ) ), $file, $s, $at[1] ), preg_replace( '/\b(\w+)\b/', "'$1'", $m[2][ $k ][0] ) );
			}
		}
		return $out;
	}

	public function test_an_insert_names_every_time_the_database_would_fill_in(): void {
		$columns = self::server_clock_columns();
		$this->assertGreaterThan( 40, count( $columns ), 'the tables are found' );
		$this->assertSame( array(), array_values( preg_grep( '/^\?/', array_keys( $columns ) ) ), 'a table whose name this test cannot read: teach table() the new way to write it' );
		$apps = array_flip( array_map( array( self::class, 'app' ), array_keys( preg_grep( '/DEFAULT\s+CURRENT_TIMESTAMP/i', self::$code ) ) ) );
		$seen = array();
		$left = array();
		$used = array();
		foreach ( self::inserts() as list( $file, $line, $table, $row ) ) {
			if ( '' === $table && isset( $apps[ self::app( $file ) ] ) && 'zorderz/inc/class-zdz-rename-migration.php' !== $file ) {   // (that one copies whole rows)
				$left[] = "$file:$line: this test cannot read which table this is; teach table() the new way to write it";
			}
			if ( ! isset( $columns[ $table ] ) ) {
				continue;
			}
			$seen[ $table ] = true;
			$missing        = array_filter( $columns[ $table ], static function ( $c ) use ( $row ) { return ! preg_match( '/[\'"]' . $c . '[\'"]/', $row ); } );
			if ( $missing && isset( self::LEFT_TO_THE_DATABASE[ $table ] ) ) {
				$used[ $table ] = true;
			} elseif ( $missing ) {
				$left[] = "$file:$line leaves " . implode( ', ', $missing ) . " of $table to the database server's clock";
			}
		}
		$this->assertSame( array(), $left, 'write current_time( \'mysql\' ) or current_time( \'mysql\', true ), whichever the readers of the column take it for' );
		$this->assertGreaterThan( 30, count( $seen ), 'the inserts are found' );
		$this->assertSame( array(), array_values( array_diff( array_keys( self::LEFT_TO_THE_DATABASE ), array_keys( $used ) ) ), 'an exception that nothing needs any more' );
	}

	public function test_no_query_measures_a_stored_time_by_the_servers_clock(): void {
		$asks = array();
		foreach ( self::$code as $file => $s ) {
			$n = preg_match_all( '/\b(?:NOW|CURDATE|CURTIME|SYSDATE)\s*\(\s*\)|\bCURRENT_(?:DATE|TIME)\b/', $s );
			if ( $n > 0 ) {
				$asks[ $file ] = $n;
			}
		}
		$may = array_map( static function ( $e ) { return $e[0]; }, self::ASKS_THE_SERVER );
		ksort( $asks );
		ksort( $may );
		$this->assertSame( $may, $asks, 'compare with a time made in PHP: gmdate() for a column in UTC, wp_date() for one in the site\'s time' );
	}
}
