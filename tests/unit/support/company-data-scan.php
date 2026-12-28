<?php
/**
 * CompanyDataScan: reads the PHP files of the theme and the apps, without running them, and lists every table they make
 * and every stored setting they name. The Company Data tests hold that list against what each app says of its own data
 * (company-data.php), so that no app's records can be forgotten.
 *
 * It follows a name through constants, defines, simple functions ("return $wpdb->prefix . 'zrp_' . $name;"), the
 * variables of one function, loops over a list, and the calls that hand a function its name. A part that is only known
 * while the site runs (a person's number, a hash) is written "*". A name it cannot follow at all is reported, never
 * skipped: unread() lists the file and the words of the expression.
 *
 * @package Zorderz\Tests
 */

class CompanyDataScan {

	/** Stands for $wpdb->prefix in a table's name. */
	const P = "\x01";

	/** Most variants kept of one expression. */
	const MOST = 600;

	/** Files whose words are held in memory at a time. */
	const OPEN = 90;

	/** A function called from more places than this is not followed back to its callers. */
	const CALLERS = 400;

	/** Calls that take a stored setting's name first. */
	const OPTION_CALLS = array( 'get_option', 'update_option', 'add_option', 'delete_option', 'get_site_option', 'update_site_option', 'add_site_option', 'delete_site_option' );

	/** Calls whose answer is their first argument, near enough for a name. */
	const SAME = array( 'trim', 'strtolower', 'esc_sql', 'sanitize_key', 'strval', 'wp_unslash', 'rtrim', 'ltrim' );

	/** @var array<string,string> file (relative) => path */
	private $files = array();
	/** @var array<string,array> */
	private $tokens = array();
	/** @var array<string,array{file:string,parent:string,uses:string[],const:array}> by class name, lower case */
	private $classes = array();
	/** @var array<string,array<int,array>> by function name, lower case: every function or method of that name */
	private $funcs = array();
	/** @var array<string,array{0:string,1:int,2:int}> by constant's name: file, first and last token of its value */
	private $defines = array();
	/** @var array<string,array<int,array>> by function name, lower case: every call's file, token, how it is called ("", "::", "->"), the word before that, and the class around it */
	private $calls = array();
	/** @var array<string,array<int,array>> file => its functions */
	private $byfile = array();
	/** @var array<string,?array> what a call answered, by function and arguments */
	private $said = array();
	/** @var array<string,bool> callers being looked up just now */
	private $asking = array();

	/** @var array<string,array<string,bool>> name => files */
	public $options = array();
	/** @var array<string,array<string,bool>> name (without the site's prefix) => files */
	public $tables = array();
	/** @var array<string,bool> "table.column" of every table whose columns stand in its statement */
	public $columns = array();
	/** @var array<string,array<string,bool>> name => files */
	public $user_meta = array();
	/** @var array<string,array<string,bool>> name => files: post types and taxonomies that are made */
	public $kinds = array();
	/** @var array<string,array<string,bool>> file => expressions nobody could follow */
	public $unread = array();
	/** @var array<string,array<string,bool>> file => expressions of the $known list that are really there */
	public $met = array();

	/** @var array<string,array<string,string[]>> file => expression => the names it stands for, read by a person */
	private $known = array();

	/**
	 * @param array<string,string>                 $files relative name => path (or => PHP text, when $text is true).
	 * @param array<string,array<string,string[]>> $known expressions nobody can follow by reading: file => expression => names.
	 */
	public function __construct( array $files, array $known = array(), bool $text = false ) {
		$this->known = $known;
		foreach ( $files as $rel => $path ) {
			$src = $text ? $path : (string) file_get_contents( $path );
			$this->files[ $rel ] = $src;
			$this->index( $rel );
		}
		foreach ( $this->files as $rel => $src ) {
			if ( preg_match( '/_option\s*\(|_user_meta\s*\(|register_(?:post_type|taxonomy)\s*\(|CREATE\s+TABLE|->options\b|\bcursor_key\b/i', $src ) ) {
				$this->read( $rel );
			}
		}
		$this->tokens = array();
		ksort( $this->options );
		ksort( $this->tables );
		ksort( $this->user_meta );
		ksort( $this->kinds );
		ksort( $this->unread );
	}

	/** Every PHP file of the theme and the apps that runs on a site: relative name => path. */
	public static function tree( string $root ): array {
		$out = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $d ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$d", FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				$p = str_replace( '\\', '/', (string) $f );
				if ( '.php' === substr( $p, -4 ) && ! preg_match( '#/(?:tests|vendor|bundled|node_modules)/#', substr( $p, strlen( $root ) ) ) ) {
					$out[ substr( $p, strlen( $root ) + 1 ) ] = $p;
				}
			}
		}
		ksort( $out );
		return $out;
	}

	/* ── one file's words ─────────────────────────────────────────────────── */

	private function tok( string $rel ): array {
		if ( ! isset( $this->tokens[ $rel ] ) ) {
			$out = array();
			$ln  = 1;
			foreach ( token_get_all( $this->files[ $rel ] ) as $t ) {
				if ( is_array( $t ) ) {
					$ln = $t[2];
					if ( in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_CLOSE_TAG ), true ) ) {
						continue;
					}
					$out[] = $t;
				} else {
					$out[] = array( 0, $t, $ln );
				}
			}
			if ( count( $this->tokens ) >= self::OPEN ) {
				unset( $this->tokens[ key( $this->tokens ) ] ); // the one opened longest ago
			}
			$this->tokens[ $rel ] = $out;
		}
		return $this->tokens[ $rel ];
	}

	/** Does this token open a bracket (+1), close one (-1), or neither (0)? A bracket inside a text is no bracket. */
	private static function step( array $x ): int {
		if ( T_CURLY_OPEN === $x[0] || T_DOLLAR_OPEN_CURLY_BRACES === $x[0] || T_ATTRIBUTE === $x[0] ) {
			return 1;
		}
		if ( 0 !== $x[0] ) {
			return 0;
		}
		return in_array( $x[1], array( '(', '[', '{' ), true ) ? 1 : ( in_array( $x[1], array( ')', ']', '}' ), true ) ? -1 : 0 );
	}

	/** The end of a bracket that opens at $i (its closing token's number). */
	private static function close( array $t, int $i ): int {
		$d = 0;
		$n = count( $t );
		for ( ; $i < $n; $i++ ) {
			$by = self::step( $t[ $i ] );
			$d += $by;
			if ( -1 === $by && 0 === $d ) {
				return $i;
			}
		}
		return $n - 1;
	}

	/** The parts of $t between $a and $b split at a mark that stands outside any bracket. */
	private static function split( array $t, string $mark ): array {
		$out = array( array() );
		$d   = 0;
		foreach ( $t as $x ) {
			$d += self::step( $x );
			if ( 0 === $d && $mark === $x[1] && ( 0 === $x[0] || T_DOUBLE_ARROW === $x[0] || T_COALESCE === $x[0] ) ) {
				$out[] = array();
				continue;
			}
			$out[ count( $out ) - 1 ][] = $x;
		}
		return $out;
	}

	/** Constants, functions and defines of one file. */
	private function index( string $rel ): void {
		$t     = $this->tok( $rel );
		$n     = count( $t );
		$stack = array(); // [ class name, number of the brace that ends it ]
		$fn    = array();
		for ( $i = 0; $i < $n; $i++ ) {
			while ( $stack && $i > end( $stack )[1] ) {
				array_pop( $stack );
			}
			$cls = $stack ? end( $stack )[0] : '';
			$id  = $t[ $i ][0];
			if ( in_array( $id, array( T_CLASS, T_TRAIT, T_INTERFACE ), true ) && T_STRING === ( $t[ $i + 1 ][0] ?? 0 ) && T_DOUBLE_COLON !== ( $t[ $i - 1 ][0] ?? 0 ) ) {
				$name   = strtolower( $t[ $i + 1 ][1] );
				$parent = '';
				$j      = $i + 2;
				while ( $j < $n && '{' !== $t[ $j ][1] ) {
					if ( T_EXTENDS === $t[ $j ][0] ) {
						$parent = strtolower( ltrim( $t[ $j + 1 ][1], '\\' ) );
					}
					++$j;
				}
				$stack[]                = array( $name, self::close( $t, $j ) );
				$this->classes[ $name ] = array( 'file' => $rel, 'parent' => $parent, 'uses' => array(), 'const' => $this->classes[ $name ]['const'] ?? array() );
				$i                      = $j;
				continue;
			}
			if ( T_USE === $id && '' !== $cls && ')' !== ( $t[ $i - 1 ][1] ?? '' ) ) {
				for ( $j = $i + 1; $j < $n && ! in_array( $t[ $j ][1], array( ';', '{' ), true ); $j++ ) {
					if ( ',' !== $t[ $j ][1] ) {
						$this->classes[ $cls ]['uses'][] = strtolower( ltrim( $t[ $j ][1], '\\' ) );
					}
				}
				$i = $j;
				continue;
			}
			if ( T_CONST === $id ) {
				$j = $i + 1;
				while ( $j < $n && ';' !== $t[ $j ][1] ) {
					if ( '=' === $t[ $j + 1 ][1] ) {
						$name = $t[ $j ][1];
						$a    = $j + 2;
						$d    = 0;
						for ( $k = $a; $k < $n; $k++ ) {
							$d += self::step( $t[ $k ] );
							if ( 0 === $d && 0 === $t[ $k ][0] && ( ';' === $t[ $k ][1] || ',' === $t[ $k ][1] ) ) {
								break;
							}
						}
						if ( '' === $cls ) {
							$this->defines[ $name ] = array( $rel, $a, $k - 1, '' );
						} else {
							$this->classes[ $cls ]['const'][ $name ] = array( $rel, $a, $k - 1, $cls );
						}
						$j = $k;
						if ( ';' === $t[ $j ][1] ) {
							break;
						}
					}
					++$j;
				}
				$i = $j;
				continue;
			}
			if ( T_STRING === $id && 'define' === strtolower( $t[ $i ][1] ) && '(' === ( $t[ $i + 1 ][1] ?? '' ) && T_CONSTANT_ENCAPSED_STRING === ( $t[ $i + 2 ][0] ?? 0 ) ) {
				$this->defines[ trim( $t[ $i + 2 ][1], "'\"" ) ] = array( $rel, $i + 4, self::close( $t, $i + 1 ) - 1, $cls );
				continue;
			}
			if ( T_FUNCTION === $id ) {
				$j = $i + 1;
				if ( '&' === $t[ $j ][1] ) {
					++$j;
				}
				if ( T_STRING !== $t[ $j ][0] && ! preg_match( '/^[A-Za-z_]\w*$/', $t[ $j ][1] ) ) {
					continue; // a closure: read as part of the function around it
				}
				if ( '(' !== $t[ $j + 1 ][1] ) {
					continue;
				}
				$end = self::close( $t, $j + 1 );
				$b   = $end + 1;
				while ( $b < $n && '{' !== $t[ $b ][1] && ';' !== $t[ $b ][1] ) {
					++$b;
				}
				$stop = '{' === ( $t[ $b ][1] ?? '' ) ? self::close( $t, $b ) : $b;
				$name = strtolower( $t[ $j ][1] );
				$f    = array( 'name' => $name, 'file' => $rel, 'class' => $cls, 'args' => array( $j + 2, $end - 1 ), 'body' => array( $b, $stop ) );

				$this->funcs[ $name ][] = $f;
				$this->byfile[ $rel ][] = $f;
				continue;
			}
			if ( T_STRING === $id && '(' === ( $t[ $i + 1 ][1] ?? '' ) ) {
				$by = $t[ $i - 1 ][0] ?? 0;
				$by = T_DOUBLE_COLON === $by ? '::' : ( T_OBJECT_OPERATOR === $by ? '->' : '' );
				if ( '->' !== $by || '$this' === $t[ $i - 2 ][1] ) {
					$this->calls[ strtolower( $t[ $i ][1] ) ][] = array( $rel, $i, $by, '' === $by ? '' : strtolower( ltrim( $t[ $i - 2 ][1], '\\' ) ), $cls );
				}
			}
		}
	}

	/** The function that holds token $i of a file, or null at the top of the file. */
	private function around( string $rel, int $i ): ?array {
		$best = null;
		foreach ( $this->byfile[ $rel ] ?? array() as $f ) {
			if ( $f['args'][0] <= $i && $i <= $f['body'][1] && ( null === $best || $f['body'][0] > $best['body'][0] ) ) {
				$best = $f;
			}
		}
		return $best;
	}

	/** The class a token stands in ('' outside any). */
	private function class_at( string $rel, int $i ): string {
		$f = $this->around( $rel, $i );
		return $f ? $f['class'] : '';
	}

	/* ── what a file stores ───────────────────────────────────────────────── */

	private function read( string $rel ): void {
		$t = $this->tok( $rel );
		$n = count( $t );
		for ( $i = 0; $i < $n; $i++ ) {
			$x    = $t[ $i ];
			$word = strtolower( ltrim( $x[1], '\\' ) );
			$call = '(' === ( $t[ $i + 1 ][1] ?? '' ) && ! in_array( $t[ $i - 1 ][0] ?? 0, array( T_FUNCTION, T_DOUBLE_COLON, T_NEW ), true );
			if ( $call && T_OBJECT_OPERATOR !== ( $t[ $i - 1 ][0] ?? 0 ) && in_array( $word, self::OPTION_CALLS, true ) ) {
				$this->note( 'options', $rel, $i, self::split( array_slice( $t, $i + 2, self::close( $t, $i + 1 ) - $i - 2 ), ',' )[0] );
			} elseif ( $call && T_OBJECT_OPERATOR !== ( $t[ $i - 1 ][0] ?? 0 ) && ( 'register_post_type' === $word || 'register_taxonomy' === $word ) ) {
				$this->note( 'kinds', $rel, $i, self::split( array_slice( $t, $i + 2, self::close( $t, $i + 1 ) - $i - 2 ), ',' )[0] );
			} elseif ( $call && T_OBJECT_OPERATOR !== ( $t[ $i - 1 ][0] ?? 0 ) && preg_match( '/^(?:get|update|add|delete)_user_meta$/', $word ) ) {
				$args = self::split( array_slice( $t, $i + 2, self::close( $t, $i + 1 ) - $i - 2 ), ',' );
				if ( isset( $args[1] ) && $args[1] ) {
					$this->note( 'user_meta', $rel, $i, $args[1] );
				}
			} elseif ( $call && T_OBJECT_OPERATOR === ( $t[ $i - 1 ][0] ?? 0 ) && in_array( $word, array( 'prepare', 'insert', 'replace', 'delete', 'update' ), true ) ) {
				$inner = array_slice( $t, $i + 2, self::close( $t, $i + 1 ) - $i - 2 );
				$this->raw( $rel, $i, $word, self::split( $inner, ',' ) );
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $x[0] && 'cursor_key' === trim( $x[1], "'\"" ) && T_DOUBLE_ARROW === ( $t[ $i + 1 ][0] ?? 0 ) ) {
				$this->note( 'options', $rel, $i, $this->until( $t, $i + 2 ) ); // the place a sweep has reached, kept under this name
			}
			if ( in_array( $x[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ), true ) && preg_match( '/CREATE\s+(?:TEMPORARY\s+)?TABLE/i', $x[1] ) ) {
				$this->made( $rel, $i );
			}
		}
	}

	/** A statement written by hand on the table of settings: the names it is handed. */
	private function raw( string $rel, int $i, string $word, array $args ): void {
		$first = implode( '', array_column( $args[0] ?? array(), 1 ) );
		if ( false === strpos( $first, '->options' ) ) {
			return;
		}
		$rest = 'prepare' === $word ? array_slice( $args, 1 ) : array();
		foreach ( 'prepare' === $word ? array() : array_slice( $args, 1 ) as $a ) {
			foreach ( $a as $k => $x ) {
				if ( T_CONSTANT_ENCAPSED_STRING === $x[0] && 'option_name' === trim( $x[1], "'\"" ) && T_DOUBLE_ARROW === ( $a[ $k + 1 ][0] ?? 0 ) ) {
					$rest[] = self::split( array_slice( $a, $k + 2 ), ',' )[0];
				}
			}
		}
		foreach ( $rest as $a ) {
			foreach ( (array) $this->value( $a, $this->context( $rel, $i ) ) as $name ) {
				if ( preg_match( '/^_?z[a-z]+_/', (string) $name ) ) {
					$this->options[ rtrim( str_replace( '%', '*', $name ), '*' ) . ( preg_match( '/[%*]$/', $name ) ? '*' : '' ) ][ $rel ] = true;
				}
			}
		}
	}

	/** A CREATE TABLE: the name it makes. */
	private function made( string $rel, int $i ): void {
		$t = $this->tok( $rel );
		// The whole sentence the words belong to: back to where it starts, on to where it ends.
		$a = $i;
		$d = 0;
		while ( $a > 0 ) {
			$x  = $t[ $a - 1 ];
			$by = self::step( $x );
			if ( 1 === $by && 0 === $d ) {
				break;
			}
			$d -= $by;
			if ( 0 === $d && ( ( 0 === $x[0] && in_array( $x[1], array( ';', ',', '=', '?', ':' ), true ) ) || in_array( $x[0], array( T_RETURN, T_DOUBLE_ARROW, T_CONCAT_EQUAL ), true ) ) ) {
				break;
			}
			--$a;
		}
		$b = $i;
		$d = 0;
		$n = count( $t );
		while ( $b < $n ) {
			$by = self::step( $t[ $b ] );
			if ( ( -1 === $by && 0 === $d ) || ( 0 === $d && 0 === $t[ $b ][0] && ( ';' === $t[ $b ][1] || ',' === $t[ $b ][1] ) ) ) {
				break;
			}
			$d += $by;
			++$b;
		}
		$found = array();
		$part  = false;
		foreach ( (array) $this->value( array_slice( $t, $a, $b - $a ), $this->context( $rel, $i ) ) as $sql ) {
			$sql = str_replace( self::P, '', (string) $sql );
			if ( preg_match( '/CREATE\s+(?:TEMPORARY\s+)?TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s*[\/\'"]?\s*$/i', $sql ) ) {
				$part = true; // only the words themselves (a pattern, a text about them): nothing is made here
			}
			if ( ! preg_match_all( '/CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?([A-Za-z0-9_*]+)[`"]?\s*(\(.*)?/is', $sql, $m, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $m as $x ) {
				if ( ! in_array( strtoupper( $x[1] ), array( '*', 'IF' ), true ) ) {
					$found[ $x[1] ] = ( $found[ $x[1] ] ?? '' ) . ( $x[2] ?? '' );
				}
			}
		}
		// A list that holds a table's name and its key column gives both: the names that look like a table's are meant.
		$ours = preg_grep( '/^z[a-z]+_/', array_keys( $found ) );
		foreach ( $ours ? array_intersect_key( $found, array_flip( $ours ) ) : $found as $name => $body ) {
			$this->tables[ $name ][ $rel ] = true;
			if ( preg_match_all( '/(?:^|[(,])\s*`?([a-z][a-z0-9_]*)`?\s+(?:bigint|int|tinyint|smallint|mediumint|decimal|float|double|varchar|char|text|tinytext|mediumtext|longtext|date|datetime|timestamp|time|json|bit|bool|boolean|enum|set|year)\b/im', $body, $c ) ) {
				foreach ( $c[1] as $col ) {
					$this->columns[ $name . '.' . strtolower( $col ) ] = true;
				}
			}
		}
		if ( ! $found && ! $part ) {
			$this->unread[ $rel ][ 'CREATE TABLE ' . substr( implode( '', array_column( array_slice( $t, $i, 6 ), 1 ) ), 0, 60 ) ] = true;
		}
	}

	private function note( string $what, string $rel, int $i, array $expr ): void {
		$said = array( 'options' => '', 'user_meta' => 'user meta ', 'kinds' => 'kind ' )[ $what ] . implode( '', array_column( $expr, 1 ) );
		if ( isset( $this->known[ $rel ][ $said ] ) ) {
			$this->met[ $rel ][ $said ] = true;
			$names                      = $this->known[ $rel ][ $said ];
		} else {
			$names = array_values( array_diff( (array) $this->value( $expr, $this->context( $rel, $i ) ), array( '*', '' ) ) );
			if ( ! $names || preg_grep( '/^\*/', $names ) ) {
				$this->unread[ $rel ][ $said ] = true;
			}
		}
		foreach ( $names as $name ) {
			$name = (string) preg_replace( '/\*+/', '*', str_replace( self::P, '{prefix}', (string) $name ) );
			$this->{$what}[ $name ][ $rel ] = true;
		}
	}

	/* ── what an expression says ──────────────────────────────────────────── */

	/** Where a token stands: its file, class, function, and the values handed to that function (when known). */
	private function context( string $rel, int $i, array $bound = array(), int $depth = 0 ): array {
		$f = $this->around( $rel, $i );
		return array( 'file' => $rel, 'at' => $i, 'class' => $f ? $f['class'] : '', 'fn' => $f, 'bound' => $bound, 'depth' => $depth );
	}

	/**
	 * Every text an expression may be, "*" for a part only known at run time; null when nothing of it can be told.
	 *
	 * @return string[]|null
	 */
	private function value( array $e, array $c ): ?array {
		$list = $this->list_of( $e, $c );
		return null === $list ? null : array_slice( array_values( array_unique( array_map( 'strval', $list ) ) ), 0, self::MOST );
	}

	/** Like value(); an array gives all of its values. */
	private function list_of( array $e, array $c, bool $keys = false ): ?array {
		++$c['depth'];
		if ( ! $e || $c['depth'] > 14 ) {
			return null;
		}
		while ( $e && ( in_array( $e[0][0], array( T_STRING_CAST, T_ARRAY_CAST, T_INT_CAST ), true ) || '@' === $e[0][1] ) ) {
			if ( T_INT_CAST === $e[0][0] ) {
				return array( '*' );
			}
			array_shift( $e );
		}
		if ( ! $e ) {
			return null;
		}
		$n = count( $e );
		if ( '(' === $e[0][1] && self::close( $e, 0 ) === $n - 1 ) {
			return $this->list_of( array_slice( $e, 1, -1 ), $c, $keys );
		}
		// a ? b : c, a ?? b
		$q = self::split( $e, '?' );
		if ( 2 === count( $q ) ) {
			$r = self::split( $q[1], ':' );
			return self::join( $this->list_of( $r[0] ? $r[0] : $q[0], $c, $keys ), $this->list_of( $r[1] ?? array(), $c, $keys ) );
		}
		$q = self::split( $e, '??' );
		if ( count( $q ) > 1 ) {
			$out = null;
			foreach ( $q as $part ) {
				$out = self::join( $out, $this->list_of( $part, $c, $keys ) );
			}
			return $out;
		}
		// a . b . c
		$q = self::split( $e, '.' );
		if ( count( $q ) > 1 ) {
			$out = array( '' );
			$any = false;
			foreach ( $q as $part ) {
				$r   = $this->value( $part, $c );
				$any = $any || ( null !== $r && array( '*' ) !== $r );
				$new = array();
				foreach ( $out as $x ) {
					foreach ( null === $r ? array( '*' ) : $r as $y ) {
						$new[ $x . $y ] = true;
						if ( count( $new ) >= self::MOST ) {
							break 2;
						}
					}
				}
				$out = array_map( 'strval', array_keys( $new ) );
			}
			return $any ? $out : null;
		}
		// a list written out
		if ( ( T_ARRAY === $e[0][0] && '(' === ( $e[1][1] ?? '' ) && self::close( $e, 1 ) === $n - 1 ) || ( '[' === $e[0][1] && self::close( $e, 0 ) === $n - 1 ) ) {
			$out = null;
			foreach ( self::split( array_slice( $e, T_ARRAY === $e[0][0] ? 2 : 1, -1 ), ',' ) as $row ) {
				$kv  = self::split( $row, '=>' );
				$out = self::join( $out, $this->list_of( $keys ? ( isset( $kv[1] ) ? $kv[0] : array() ) : (array) end( $kv ), $c ) );
			}
			return $out;
		}
		if ( 1 === $n ) {
			return $this->word( $e[0], $c, $keys );
		}
		// "text $x {$y}"
		if ( '"' === $e[0][1] || T_START_HEREDOC === $e[0][0] ) {
			return $this->quoted( $e, $c );
		}
		// $wpdb->prefix, $this->prefix
		if ( T_VARIABLE === $e[0][0] && T_OBJECT_OPERATOR === $e[1][0] && 3 === $n ) {
			if ( in_array( $e[2][1], array( 'prefix', 'base_prefix' ), true ) ) {
				return array( self::P );
			}
			return $this->property( $e[2][1], $c );
		}
		// X::NAME, X::$name
		if ( T_DOUBLE_COLON === $e[1][0] && 3 === $n ) {
			if ( T_VARIABLE === $e[2][0] ) {
				return $this->property( ltrim( $e[2][1], '$' ), $c );
			}
			return $this->constant( $this->class_word( $e[0][1], $c ), $e[2][1], $c, $keys );
		}
		// a call: f( … ), X::f( … ), $this->f( … ), $wpdb->prepare( … )
		$at = T_DOUBLE_COLON === ( $e[1][0] ?? 0 ) || T_OBJECT_OPERATOR === ( $e[1][0] ?? 0 ) ? 2 : 0;
		if ( '(' === ( $e[ $at + 1 ][1] ?? '' ) && self::close( $e, $at + 1 ) === $n - 1 ) {
			return $this->called( $e, $at, $c, $keys );
		}
		// $list[ … ], X::LIST[ … ], ( … )[ … ]
		if ( ']' === $e[ $n - 1 ][1] ) {
			for ( $k = $n - 2, $d = 0; $k > 0; $k-- ) {
				if ( ']' === $e[ $k ][1] ) {
					++$d;
				} elseif ( '[' === $e[ $k ][1] && 0 === $d-- ) {
					break;
				}
			}
			return $k > 0 ? $this->list_of( array_slice( $e, 0, $k ), $c, false ) : null;
		}
		return null;
	}

	private static function join( ?array $a, ?array $b ): ?array {
		if ( null === $a || null === $b ) {
			return null === $a ? $b : $a;
		}
		return array_slice( array_values( array_unique( array_merge( $a, $b ) ) ), 0, self::MOST );
	}

	private function word( array $x, array $c, bool $keys ): ?array {
		if ( T_CONSTANT_ENCAPSED_STRING === $x[0] ) {
			return array( "'" === $x[1][0] ? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $x[1], 1, -1 ) ) : stripcslashes( substr( $x[1], 1, -1 ) ) );
		}
		if ( T_LNUMBER === $x[0] ) {
			return array( $x[1] );
		}
		if ( T_VARIABLE === $x[0] ) {
			return $this->variable( $x[1], $c, $keys );
		}
		if ( isset( $this->defines[ ltrim( $x[1], '\\' ) ] ) ) {
			return $this->stored( $this->defines[ ltrim( $x[1], '\\' ) ], $c, $keys );
		}
		return null;
	}

	/** A constant's value, read in the class that writes it. */
	private function stored( array $k, array $c, bool $keys, string $as = '' ): ?array {
		return $this->list_of( array_slice( $this->tok( $k[0] ), $k[1], $k[2] - $k[1] + 1 ), array( 'file' => $k[0], 'at' => $k[1], 'class' => '' !== $as ? $as : $k[3], 'fn' => null, 'bound' => array(), 'depth' => $c['depth'] ), $keys );
	}

	private function class_word( string $w, array $c ): string {
		$w = strtolower( ltrim( $w, '\\' ) );
		return in_array( $w, array( 'self', 'static' ), true ) ? $c['class'] : ( 'parent' === $w ? ( $this->classes[ $c['class'] ]['parent'] ?? '' ) : $w );
	}

	/** The classes a word of $class may mean: itself, its parents, its traits, and (for a trait) the classes that use it. */
	private function family( string $class ): array {
		$out  = array();
		$todo = array( $class );
		while ( $todo ) {
			$x = array_shift( $todo );
			if ( '' === $x || isset( $out[ $x ] ) || ! isset( $this->classes[ $x ] ) ) {
				continue;
			}
			$out[ $x ] = true;
			$todo[]    = $this->classes[ $x ]['parent'];
			$todo      = array_merge( $todo, $this->classes[ $x ]['uses'] );
			foreach ( $this->classes as $name => $k ) {
				if ( in_array( $x, $k['uses'], true ) || $x === $k['parent'] ) {
					$todo[] = $name;
				}
			}
		}
		return array_keys( $out );
	}

	private function constant( string $class, string $name, array $c, bool $keys ): ?array {
		if ( isset( $this->classes[ $class ]['const'][ $name ] ) ) {
			return $this->stored( $this->classes[ $class ]['const'][ $name ], $c, $keys );
		}
		$out = null;
		foreach ( $this->family( $class ) as $f ) {
			if ( isset( $this->classes[ $f ]['const'][ $name ] ) ) {
				$out = self::join( $out, $this->stored( $this->classes[ $f ]['const'][ $name ], $c, $keys ) );
			}
		}
		return $out;
	}

	/** A property: what its class gives it, anywhere in its file. */
	private function property( string $name, array $c ): ?array {
		$file = $this->classes[ $c['class'] ]['file'] ?? $c['file'];
		$t    = $this->tok( $file );
		$out  = null;
		foreach ( $t as $i => $x ) {
			if ( ltrim( $x[1], '$' ) === $name && '=' === ( $t[ $i + 1 ][1] ?? '' ) && ( T_VARIABLE === $x[0] || T_OBJECT_OPERATOR === ( $t[ $i - 1 ][0] ?? 0 ) ) ) {
				$out = self::join( $out, $this->list_of( $this->until( $t, $i + 2 ), $this->context( $file, $i, array(), $c['depth'] ) ) );
			}
		}
		return $out;
	}

	/** The expression that starts at $i, up to the end of its sentence. */
	private function until( array $t, int $i ): array {
		$out = array();
		$d   = 0;
		for ( $n = count( $t ); $i < $n; $i++ ) {
			$x  = $t[ $i ];
			$by = self::step( $x );
			if ( ( -1 === $by && 0 === $d ) || ( 0 === $d && 0 === $x[0] && ( ';' === $x[1] || ',' === $x[1] ) ) ) {
				break;
			}
			$d    += $by;
			$out[] = $x;
		}
		return $out;
	}

	/** A variable: what its function gives it, a loop gives it, or a caller hands it. */
	private function variable( string $name, array $c, bool $keys ): ?array {
		if ( isset( $c['bound'][ $name ] ) ) {
			return $c['bound'][ $name ];
		}
		$f = $c['fn'];
		$t = $this->tok( $c['file'] );
		$a = $f ? $f['args'][0] : 0;
		$b = $f ? $f['body'][1] : count( $t ) - 1;
		if ( ! empty( $c['seen'][ $name ] ) ) {
			return null;
		}
		$c['seen'][ $name ] = true;
		$out                = null;
		for ( $i = $f ? $f['body'][0] : 0; $i <= $b; $i++ ) {
			if ( T_VARIABLE !== $t[ $i ][0] || $name !== $t[ $i ][1] ) {
				continue;
			}
			$next = $t[ $i + 1 ][1] ?? '';
			if ( '=' === $next ) {
				$out = self::join( $out, $this->list_of( $this->until( $t, $i + 2 ), $c, $keys ) );
			} elseif ( in_array( $t[ $i - 1 ][0], array( T_AS, T_DOUBLE_ARROW ), true ) || ( '&' === $t[ $i - 1 ][1] && T_AS === $t[ $i - 2 ][0] ) ) {
				// foreach ( LIST as $name ), foreach ( LIST as $k => $name ), foreach ( LIST as $name => $v )
				for ( $k = $i - 1; $k > $a && T_AS !== $t[ $k ][0] && $i - $k < 6; $k-- ); // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				if ( T_AS !== $t[ $k ][0] ) {
					continue;
				}
				for ( $j = $k; $j > $a && T_FOREACH !== $t[ $j ][0]; $j-- ); // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				if ( T_FOREACH === $t[ $j ][0] ) {
					$out = self::join( $out, $this->list_of( array_slice( $t, $j + 2, $k - $j - 2 ), $c, '=>' === $next ) );
				}
			}
		}
		if ( $f ) {
			$out = self::join( $out, $this->handed( $name, $f, $c ) );
		}
		return $out;
	}

	/** What callers in the same family of classes (or anywhere, for a plain function) hand to a function's argument. */
	private function handed( string $name, array $f, array $c ): ?array {
		$t   = $this->tok( $f['file'] );
		$pos = null;
		$out = null;
		foreach ( self::split( array_slice( $t, $f['args'][0], $f['args'][1] - $f['args'][0] + 1 ), ',' ) as $k => $arg ) {
			$eq = self::split( $arg, '=' );
			foreach ( $eq[0] as $x ) {
				if ( T_VARIABLE === $x[0] && $name === $x[1] ) {
					$pos = $k;
					$out = isset( $eq[1] ) ? $this->list_of( $eq[1], $c ) : null;
				}
			}
		}
		$sites = $this->calls[ $f['name'] ] ?? array();
		$me    = $f['file'] . '|' . $f['body'][0] . '|' . $name;
		if ( null === $pos || count( $sites ) > self::CALLERS || isset( $this->asking[ $me ] ) || count( $this->asking ) > 3 ) {
			return $out;
		}
		if ( array_key_exists( $me, $this->said ) ) {
			return self::join( $out, $this->said[ $me ] );
		}
		$this->asking[ $me ] = true;
		$fam                 = '' === $f['class'] ? array() : $this->family( $f['class'] );
		$got                 = null;
		foreach ( $sites as $site ) {
			list( $rel, $i, $by, $left, $in ) = $site;
			if ( ( '' === $f['class'] ) !== ( '' === $by ) || ( '->' === $by && ! in_array( $in, $fam, true ) )
				|| ( '::' === $by && ! in_array( in_array( $left, array( 'self', 'static', 'parent' ), true ) ? $in : $left, $fam, true ) ) ) {
				continue; // another function of the same name
			}
			$tt = $this->tok( $rel );
			$cc = $this->context( $rel, $i, array(), $c['depth'] );
			$args = self::split( array_slice( $tt, $i + 2, self::close( $tt, $i + 1 ) - $i - 2 ), ',' );
			if ( isset( $args[ $pos ] ) && $args[ $pos ] ) {
				$got = self::join( $got, $this->list_of( $args[ $pos ], $cc ) );
			}
		}
		unset( $this->asking[ $me ] );
		if ( ! $this->asking ) {
			$this->said[ $me ] = $got;
		}
		return self::join( $out, $got );
	}

	/** A call: what the function returns, its arguments known. */
	private function called( array $e, int $at, array $c, bool $keys ): ?array {
		$word = strtolower( ltrim( $e[ $at ][1], '\\' ) );
		$args = self::split( array_slice( $e, $at + 2, -1 ), ',' );
		if ( 0 === $at ) {
			if ( in_array( $word, self::SAME, true ) || 'apply_filters' === $word ) {
				return $this->list_of( $args[ 'apply_filters' === $word ? 1 : 0 ] ?? array(), $c, $keys );
			}
			if ( in_array( $word, array( 'array_merge', 'array_unique', 'array_values', 'array_filter', 'array_diff' ), true ) ) {
				$out = null;
				foreach ( $args as $a ) {
					$out = self::join( $out, $this->list_of( $a, $c, $keys ) );
				}
				return $out;
			}
			if ( 'array_keys' === $word ) {
				return $this->list_of( $args[0], $c, true );
			}
			if ( 'constant' === $word ) {
				$out = null;
				foreach ( (array) $this->value( $args[0], $c ) as $name ) {
					$p   = explode( '::', $name );
					$out = self::join( $out, isset( $p[1] ) ? $this->constant( strtolower( $p[0] ), $p[1], $c, $keys ) : ( isset( $this->defines[ $name ] ) ? $this->stored( $this->defines[ $name ], $c, $keys ) : null ) );
				}
				return $out;
			}
			if ( in_array( $word, array( 'sprintf', 'str_replace', 'preg_replace' ), true ) ) {
				$out = $this->value( $args[ 'sprintf' === $word ? 0 : 2 ] ?? array(), $c );
				return null === $out ? null : array_map( function ( $s ) { return (string) preg_replace( "/%(?:\\d+\\$)?[-+0-9.']*[a-zA-Z]/", '*', $s ); }, $out );
			}
		} elseif ( 'prepare' === $word ) {
			return $this->value( $args[0] ?? array(), $c );
		}
		if ( ! isset( $this->funcs[ $word ] ) || count( $this->funcs[ $word ] ) > 60 && 0 === $at ) {
			return null;
		}
		$fam = 2 === $at ? $this->family( '$this' === $e[0][1] ? $c['class'] : $this->class_word( $e[0][1], $c ) ) : array( '' );
		$out = null;
		foreach ( $this->funcs[ $word ] as $f ) {
			if ( ! in_array( $f['class'], $fam, true ) ) {
				continue;
			}
			$t     = $this->tok( $f['file'] );
			$bound = array();
			foreach ( self::split( array_slice( $t, $f['args'][0], $f['args'][1] - $f['args'][0] + 1 ), ',' ) as $k => $arg ) {
				foreach ( $arg as $x ) {
					if ( T_VARIABLE === $x[0] ) {
						$v = isset( $args[ $k ] ) && $args[ $k ] ? $this->list_of( $args[ $k ], $c ) : ( isset( self::split( $arg, '=' )[1] ) ? $this->list_of( self::split( $arg, '=' )[1], $c ) : null );
						$bound[ $x[1] ] = null === $v ? array( '*' ) : $v;
						break;
					}
				}
			}
			$cc  = array( 'file' => $f['file'], 'at' => $f['body'][0], 'class' => $f['class'], 'fn' => $f, 'bound' => $bound, 'depth' => $c['depth'] );
			$key = $f['file'] . '|' . $f['body'][0] . '|' . (int) $keys . '|' . md5( serialize( $bound ) );
			if ( ! array_key_exists( $key, $this->said ) ) {
				$this->said[ $key ] = null; // a function that calls itself
				$got                = null;
				for ( $i = $f['body'][0]; $i <= $f['body'][1]; $i++ ) {
					if ( T_RETURN === ( $t[ $i ][0] ?? 0 ) ) {
						$got = self::join( $got, $this->list_of( $this->until( $t, $i + 1 ), $cc, $keys ) );
					}
				}
				$this->said[ $key ] = $got;
			}
			$out = self::join( $out, $this->said[ $key ] );
		}
		return $out;
	}

	/** "words $x {$y->z} words": the words, with each part's value. */
	private function quoted( array $e, array $c ): array {
		$out = array( '' );
		$n   = count( $e ) - 1;
		for ( $i = 1; $i < $n; $i++ ) {
			$x = $e[ $i ];
			if ( T_ENCAPSED_AND_WHITESPACE === $x[0] ) {
				$r = array( stripcslashes( $x[1] ) );
			} elseif ( T_CURLY_OPEN === $x[0] || T_DOLLAR_OPEN_CURLY_BRACES === $x[0] ) {
				$k = self::close( $e, $i );
				$r = $this->value( array_slice( $e, $i + 1, $k - $i - 1 ), $c );
				$i = $k;
			} elseif ( T_VARIABLE === $x[0] ) {
				if ( T_OBJECT_OPERATOR === ( $e[ $i + 1 ][0] ?? 0 ) ) {
					$r  = $this->list_of( array_slice( $e, $i, 3 ), $c );
					$i += 2;
				} elseif ( '[' === ( $e[ $i + 1 ][1] ?? '' ) ) {
					$k = self::close( $e, $i + 1 );
					$r = null;
					$i = $k;
				} else {
					$r = $this->value( array( $x ), $c );
				}
			} else {
				$r = null;
			}
			$new = array();
			foreach ( $out as $a ) {
				foreach ( null === $r ? array( '*' ) : $r as $b ) {
					$new[ $a . $b ] = true;
					if ( count( $new ) >= self::MOST ) {
						break 2;
					}
				}
			}
			$out = array_map( 'strval', array_keys( $new ) );
		}
		return $out;
	}
}
