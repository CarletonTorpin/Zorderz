<?php
/**
 * Words people see:
 *
 *   - "Ai", never "AI", in every PHP string and inline HTML (server log lines aside) and every quoted JavaScript
 *     string of the theme and the apps;
 *   - in what is translated, page markup and script strings: real plurals and never "(s)"; "email"; one name for the
 *     site's Ai; a menu path with an arrow ("Zorderz → Credentials"); the sign "…" and never three dots;
 *   - the bottom bar's labels (Jobs, Team, Schedule, Notices) come from the server's translations, with the English
 *     word only as a fallback;
 *   - the Receipts menu is "Receipts", translatable, and no file carries double-encoded (garbled) characters;
 *   - Charts in local mode (no hub set up) answers 200, and 503 only when a hub that is set up cannot be reached.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class OnScreenWordsTest extends TestCase {

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/** Theme and apps source files with this extension (no vendored code, no built copy, no minified files). */
	private static function files( string $ext ): array {
		$out = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $dir ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::root() . '/' . $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				$p = str_replace( '\\', '/', $f->getPathname() );
				if ( substr( $p, -strlen( $ext ) ) === $ext && ! preg_match( '#/(vendor|node_modules|bundled)/|\.min\.js$#', $p ) ) {
					$out[] = $p;
				}
			}
		}
		sort( $out );
		return $out;
	}

	/** A word asked for under another name is never found in a translation. */
	public function test_every_word_is_asked_for_in_the_same_translation(): void {
		$bad = array();
		foreach ( self::files( '.php' ) as $file ) {
			if ( preg_match_all( "/\\b(?:__|_e|_x|_n|esc_html__|esc_html_e|esc_html_x|esc_attr__|esc_attr_e)\\( *(?:'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\")(?: *, *'([a-z][a-z0-9-]*)')? *\\)/", (string) file_get_contents( $file ), $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $x ) {
					if ( 'zorderz' !== ( $x[1] ?? '' ) && false === strpos( $x[0], 'put your unique phrase here' ) ) {   // WordPress' own sentence
						$bad[] = basename( $file ) . ': ' . mb_substr( $x[0], 0, 90 );
					}
				}
			}
		}
		$this->assertSame( array(), array_values( array_unique( $bad ) ) );
	}

	public function test_php_strings_say_ai(): void {
		$bad = array();
		foreach ( self::files( '.php' ) as $file ) {
			$toks = token_get_all( (string) file_get_contents( $file ) );
			$sig  = array_values( array_filter( $toks, function ( $t ) {
				return ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
			} ) );
			foreach ( $sig as $i => $t ) {
				if ( ! is_array( $t ) || ! in_array( $t[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML ), true ) || ! preg_match( '/\bAI\b/', str_replace( '-FOR-AI.md', '', $t[1] ) ) ) {   // the address of a guide is spelled as its file is
					continue;
				}
				if ( '/inc/data/countries.php' === substr( $file, -23 ) && "'AI'" === $t[1] ) {
					continue; // Anguilla
				}
				// a server log line may say what it likes: walk out through the calls this string sits in
				$depth = 0;
				$log   = false;
				for ( $j = $i - 1; $j >= 0 && $j > $i - 80; $j-- ) {
					$tx = is_array( $sig[ $j ] ) ? $sig[ $j ][1] : $sig[ $j ];
					if ( ')' === $tx ) {
						$depth++;
					} elseif ( '(' === $tx ) {
						if ( 0 === $depth ) {
							$name = $sig[ $j - 1 ] ?? '';
							if ( 'error_log' === ( is_array( $name ) ? $name[1] : $name ) ) {
								$log = true;
								break;
							}
							continue;
						}
						$depth--;
					} elseif ( ';' === $tx && 0 === $depth ) {
						break;
					}
				}
				if ( ! $log ) {
					$bad[] = substr( $file, strlen( self::root() ) + 1 ) . ':' . $t[2];
				}
			}
		}
		$this->assertSame( array(), $bad, 'Ai, not AI, in words people see' );
	}

	public function test_javascript_strings_say_ai(): void {
		$bad = array();
		foreach ( self::files( '.js' ) as $file ) {
			foreach ( preg_split( '/\R/', (string) file_get_contents( $file ) ) as $n => $line ) {
				$code = ltrim( $line );
				if ( '' === $code || 0 === strpos( $code, '//' ) || 0 === strpos( $code, '*' ) || 0 === strpos( $code, '/*' ) ) {
					continue;
				}
				if ( preg_match_all( '/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`/', $line, $m ) ) {
					foreach ( $m[0] as $s ) {
						if ( preg_match( '/\bAI\b/', $s ) ) {
							$bad[] = substr( $file, strlen( self::root() ) + 1 ) . ':' . ( $n + 1 );
						}
					}
				}
			}
		}
		$this->assertSame( array(), $bad, 'Ai, not AI, in words people see' );
	}

	/** The faults that have a shape: what it is called => how it looks. */
	private const FAULTS = array(
		'a plural written "(s)"'                                    => '/(?<!\.test)(?<=\p{L})\((?:e?s)\)(?![.;{(\[])/u',
		'"e-mail" (email)'                                          => '/(?<![a-z|])e-mail(?!\|)/i',
		'the Ai by another name (the site\'s Ai)'                   => '/platform\\\\?[\'’]s Ai\b|\bAi router\b/u',
		'a menu path without its arrow (Zorderz → Credentials)'     => '/\bZorderz(?:,| ->| >) (?:Settings|Credentials|Ai usage|Ai checks|Privacy View|Price Book|Item Engine|Route Planner|Doorhangers|Team Roles|Gate code key|Identity Pack|Business Profile|Territories|Hours|Chat|Photo reader|Photo check|3D uploads)\b|\bSettings(?:,| ->| >) Zorderz\b/',
		'three dots (…)'                                            => '/[\p{L}\d%)}] ?\.\.\.(?=$|["\'`<\s\\\\])/u',
	);

	/** Sentences that stay as they are: Prep's cutting instructions, because a plan is compared to the byte. */
	private const KEPT = array(
		'Cut %1$d square(s) of %2$s"×%3$s" in %4$s. Two pieces come out of each.',
		'Cut one sheet of %1$s"×%2$s" in %3$s. %4$d perpendicular cut(s), %5$d row(s). Yields %6$d piece(s) of %7$s.%8$s',
	);

	/** The faults of one text, by name. */
	private static function faults( string $text ): array {
		if ( in_array( trim( $text, '\'"' ), self::KEPT, true ) ) {
			return array();
		}
		return array_keys( array_filter( self::FAULTS, static function ( $look ) use ( $text ) {
			return 1 === preg_match( $look, $text );
		} ) );
	}

	/** What people read in a PHP file: the strings of translation calls, and page markup (without its scripts). [ [ line, text ] ] */
	private static function words_of_php( string $src ): array {
		$calls = array( '__', '_e', '_n', '_x', '_nx', 'esc_html__', 'esc_html_e', 'esc_html_x', 'esc_attr__', 'esc_attr_e', 'esc_attr_x' );
		$out   = array();
		$in    = array();
		$was   = '';
		$code  = '';   // the end tag of the script or style that a piece of markup left open: PHP can stand in the middle of one
		foreach ( token_get_all( $src ) as $t ) {
			$x = is_array( $t ) ? $t[1] : $t;
			if ( '(' === $x ) {
				$in[] = $was;
			} elseif ( ')' === $x ) {
				array_pop( $in );
			}
			if ( is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] && $in && in_array( end( $in ), $calls, true ) ) {
				$out[] = array( $t[2], $x );
			} elseif ( is_array( $t ) && T_INLINE_HTML === $t[0] ) {
				$text = $x;
				if ( '' !== $code ) {
					$end  = strpos( $text, $code );
					$text = false === $end ? '' : substr( $text, $end );
					$code = false === $end ? $code : '';
				}
				$text = (string) preg_replace( '~<(script|style)\b.*?</\1>|<!--.*?-->~s', '', $text );
				if ( preg_match( '#<(script|style)\b.*\z#s', $text, $m, PREG_OFFSET_CAPTURE ) ) {
					$code = '</' . $m[1][0] . '>';
					$text = substr( $text, 0, $m[0][1] );
				}
				$out[] = array( $t[2], $text );
			}
			if ( ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$was = $x;
			}
		}
		return $out;
	}

	/** The quoted strings of a script, its comment lines aside. [ [ line, text ] ] */
	private static function words_of_script( string $src ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $src ) as $n => $line ) {
			if ( preg_match( '#^\s*(//|\*|/\*|$)#', $line ) || ! preg_match_all( '/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`/', $line, $m ) ) {
				continue;
			}
			foreach ( $m[0] as $s ) {
				$out[] = array( $n + 1, $s );
			}
		}
		return $out;
	}

	public function test_the_faults_are_seen_and_good_words_are_not(): void {
		$one = static function ( string $php ): array {
			$out = array();
			foreach ( self::words_of_php( "<?php\n" . $php ) as $w ) {
				$out = array_merge( $out, self::faults( $w[1] ) );
			}
			return $out;
		};
		$this->assertCount( 1, $one( "__( '%d line(s) saved.', 'zorderz' );" ) );
		$this->assertCount( 1, $one( "sprintf( esc_html__( 'Two match(es)', 'zorderz' ), 2 );" ) );
		$this->assertCount( 1, $one( "esc_html_e( 'Send an E-mail', 'zorderz' );" ) );
		$this->assertCount( 1, $one( "__( 'The platform\\'s Ai is off.', 'zorderz' );" ) );
		$this->assertCount( 1, $one( "__( 'Type it under Zorderz, Credentials.', 'zorderz' );" ) );
		$this->assertCount( 1, $one( "__( 'Type it under Zorderz -> Credentials.', 'zorderz' );" ) );
		$this->assertCount( 1, $one( "__( 'Saving...', 'zorderz' );" ) );
		$this->assertCount( 1, $one( '?><p>Loading...</p><?php ' ) );
		$this->assertSame( array(), $one( "__( 'An email of Example Co (s. below) on Zorderz → Credentials…', 'zorderz' ); error_log( '3 row(s) by e-mail...' );" ), 'a log line may say what it likes' );
		$this->assertSame( array(), $one( '?><script>function f(s) { return "a..."; }</script><?php ' ) );
		$this->assertCount( 1, $one( '?><script>var a = "a..."; <?php echo 1; ?> var s = "b..."; </script><p>c...</p><?php ' ), 'the script goes on after the PHP in it; what follows it is read' );
		$this->assertCount( 1, self::faults( self::words_of_script( "say( n + ' photo(s)' );" )[0][1] ) );
		$this->assertSame( array(), self::words_of_script( "	// it's 3 photo(s) by e-mail..." ) );
		$this->assertSame( array(), self::faults( "'\\\\b(?:email|e-mail|note)\\\\b'" ), 'a pattern that reads both spellings' );
	}

	public function test_the_simple_faults_stay_out_of_the_words_people_read(): void {
		$bad = array();
		foreach ( array_merge( self::files( '.php' ), self::files( '.js' ) ) as $file ) {
			$src = (string) file_get_contents( $file );
			foreach ( '.js' === substr( $file, -3 ) ? self::words_of_script( $src ) : self::words_of_php( $src ) as $w ) {
				foreach ( self::faults( $w[1] ) as $fault ) {
					$bad[] = substr( $file, strlen( self::root() ) + 1 ) . ':' . $w[0] . ' ' . $fault;
				}
			}
		}
		$this->assertSame( array(), $bad );
	}

	public function test_the_bottom_bar_labels_are_translated(): void {
		$r = self::root();
		$pairs = array(
			array( 'zorderz-apps/apps/jobs/app.php', "'label'      => __( 'Jobs', 'zorderz' )", 'zorderz-apps/apps/jobs/assets/js/nav.js', 'Jobs' ),
			array( 'zorderz-apps/apps/messaging/app.php', "'label'   => __( 'Team', 'zorderz' )", 'zorderz-apps/apps/messaging/assets/js/nav-inject.js', 'Team' ),
			array( 'zorderz/functions.php', "'notices' => __( 'Notices', 'zorderz' )", 'zorderz/assets/js/zdz-bell.js', 'Notices' ),
		);
		foreach ( $pairs as $p ) {
			$this->assertStringContainsString( $p[1], (string) file_get_contents( $r . '/' . $p[0] ), $p[0] . ' hands the script its word' );
			$js = (string) file_get_contents( $r . '/' . $p[2] );
			$this->assertStringNotContainsString( '>' . $p[3] . '</span>', $js, $p[2] . ': no fixed English label in the markup' );
			$this->assertStringNotContainsString( "'aria-label', '" . $p[3] . "'", $js, $p[2] . ': no fixed English name' );
			$this->assertStringContainsString( "|| '" . $p[3] . "'", $js, $p[2] . ': English only as the fallback' );
		}
	}

	public function test_the_receipts_menu_says_receipts(): void {
		$php = (string) file_get_contents( self::root() . '/zorderz-apps/apps/receipts/includes/class-zrcpt-receipt.php' );
		$this->assertStringContainsString( "'name'               => __( 'Receipts', 'zorderz' )", $php );
		$this->assertStringContainsString( "__( 'Receipt · %s', 'zorderz' )", $php, 'a new receipt is titled Receipt' );
		$this->assertStringContainsString( "zrcpt_document_convention( 'receipt_link_label', 'Receipt - Link' )", $php );
		// outside comments, the trade's word is left only where an older invoice's link line is still recognised
		$code = '';
		foreach ( token_get_all( $php ) as $tok ) {
			if ( ! is_array( $tok ) || ! in_array( $tok[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$code .= is_array( $tok ) ? $tok[1] : $tok;
			}
		}
		$this->assertSame( 0, substr_count( $code, 'Installation Receipt' ) );
		$builder = (string) file_get_contents( self::root() . '/zorderz-apps/apps/receipts/includes/class-zrcpt-receipt-builder.php' );
		$this->assertSame( 1, substr_count( $builder, 'Installation Receipt' ) );
		$this->assertStringContainsString( "const LINK_LABELS = array( 'Receipt - Link', 'Installation Receipt - Link' );", $builder );
	}

	public function test_no_file_carries_double_encoded_characters(): void {
		$bad = array();
		foreach ( array_merge( self::files( '.php' ), self::files( '.js' ) ) as $file ) {
			// UTF-8 read as Latin-1 and saved again: "â" followed by two C1 control characters
			if ( preg_match( '/\x{00E2}[\x{0080}-\x{00BF}][\x{0080}-\x{00BF}]/u', (string) file_get_contents( $file ) ) ) {
				$bad[] = substr( $file, strlen( self::root() ) + 1 );
			}
		}
		$this->assertSame( array(), $bad );
	}

	public function test_charts_answers_200_in_local_mode_and_503_for_an_unreachable_hub(): void {
		if ( ! class_exists( 'ZCH_REST' ) ) {
			require_once self::root() . '/zorderz-apps/apps/charts/includes/class-zch-rest.php';
		}
		$out = new ReflectionMethod( 'ZCH_REST', 'out' );
		$out->setAccessible( true );
		$local = $out->invoke( null, array( 'ok' => false, 'error' => array( 'code' => 'hub_unavailable', 'local' => true, 'message' => 'Local mode.' ) ) );
		$this->assertSame( 200, $local->get_status(), 'local mode is how the site runs, not an outage' );
		$this->assertTrue( $local->get_data()['error']['local'] );
		$down = $out->invoke( null, array( 'ok' => false, 'error' => array( 'code' => 'hub_unavailable', 'message' => 'The hub is asleep.' ) ) );
		$this->assertSame( 503, $down->get_status(), 'a hub that is set up and unreachable is an outage' );
		$other = $out->invoke( null, array( 'ok' => false, 'error' => array( 'code' => 'bad_question' ) ) );
		$this->assertSame( 200, $other->get_status() );
	}
}
