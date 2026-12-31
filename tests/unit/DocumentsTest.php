<?php
/**
 * What the documents say, held to what the code does: the number of apps, the links between the documents, and the
 * samples of the Identity Packs guide, which people and agents copy into a pack.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return dirname( __DIR__, 2 ) . '/zorderz'; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

final class DocumentsTest extends TestCase {

	/** The documents a person or an Ai agent reads, from the repository's root. */
	const DOCUMENTS = array(
		'README.md', 'AGENTS.md', 'SECURITY.md', 'CHANGELOG.md', 'docs/INSTALL-FOR-AI.md', 'docs/HUB-FOR-AI.md', 'docs/SECURITY-REVIEW.md',
		'hub/README.md', 'gateway/README.md', 'gateway/docs-gate/RESTORE.md', 'zorderz/identity-packs/README.md',
	);

	private static function read( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
	}

	/** How many apps the bundle's manifest lists. */
	private static function apps(): int {
		return preg_match_all( "#'file'\s*=>\s*'apps/[a-z-]+/app\.php'#", self::read( 'zorderz-apps/zorderz-apps.php' ) );
	}

	public function test_every_document_counts_the_apps_as_the_manifest_does(): void {
		$n = self::apps();
		$this->assertGreaterThan( 30, $n );
		foreach ( array( 'README.md', 'AGENTS.md', 'docs/INSTALL-FOR-AI.md' ) as $file ) {
			preg_match_all( '/(?<![-\d])(\d{2,}) apps\b/', self::read( $file ), $m );
			$this->assertNotSame( array(), $m[1], "$file says how many apps there are" );
			$this->assertSame( array( (string) $n ), array_values( array_unique( $m[1] ) ), "$file: the number of apps" );
		}
	}

	public function test_the_readme_has_one_row_for_each_app(): void {
		$s = self::read( 'README.md' );
		$this->assertSame( 1, preg_match( '/^\| App \| What it does \|$(.*?)^---$/ms', $s, $m ), 'the table of apps' );
		$this->assertSame( self::apps(), preg_match_all( '/^\| \*\*[^*]+\*\* \| \S/m', $m[1] ) );
	}

	public function test_links_between_the_documents_lead_somewhere(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( self::DOCUMENTS as $file ) {
			preg_match_all( '/\]\(([^)#\s]+)(?:#[^)]*)?\)/', self::read( $file ), $m );
			foreach ( $m[1] as $to ) {
				if ( ! preg_match( '#^[a-z]+:#', $to ) ) {
					$this->assertFileExists( $root . '/' . ltrim( dirname( $file ) . '/' . $to, './' ), "$file links to $to" );
				}
			}
		}
	}

	/** "Where many of these ideas come from": each row names a part that is there, a version that came out, and a video. */
	public function test_the_table_of_ideas_names_parts_that_are_there(): void {
		$root = dirname( __DIR__, 2 );
		$doc  = self::read( 'docs/SECURITY-REVIEW.md' );
		$doc  = substr( $doc, (int) strpos( $doc, '## Where many of these ideas come from' ) );
		$this->assertGreaterThan( 10, preg_match_all( '/^\| ([^|]+\.) \| ([^|]+) \| ([\d., ]+) \| ([^|]+) \|$/m', $doc, $rows, PREG_SET_ORDER ) );
		$this->assertSame( preg_match_all( '/^\| /m', $doc ) - 1, count( $rows ), 'every row of the table is read' );
		$seen = array();
		foreach ( $rows as $r ) {
			$this->assertGreaterThan( 0, preg_match_all( '#`([a-z][\w./-]*(?:\.(?:php|py|md)|/))`#', $r[2], $m ), $r[1] );
			foreach ( $m[1] as $name ) {
				$hits = array();
				foreach ( array( '', 'zorderz/', 'zorderz/inc/', 'hub/zorderz_hub/', 'zorderz-apps/apps/*/includes/' ) as $dir ) {
					$hits = array_merge( $hits, glob( $root . '/' . $dir . rtrim( $name, '/' ) ) ?: array() );
				}
				$this->assertNotEmpty( $hits, "$name is named for \"{$r[1]}\" and is not in the repository" );
			}
			foreach ( explode( ', ', $r[3] ) as $version ) {
				$this->assertStringContainsString( "\n## [$version] - ", self::read( 'CHANGELOG.md' ), $r[1] );
			}
			$this->assertSame( substr_count( $r[4], '](' ), preg_match_all( '#\]\(https://www\.youtube\.com/watch\?v=([\w-]{11})\)#', $r[4], $v ), $r[1] );
			$seen = array_merge( $seen, $v[1] );
		}
		$this->assertSame( array_values( array_unique( $seen ) ), $seen, 'a video stands beside one idea' );
	}

	/** Each sample names its files in comments ("# rules.yml"), so that a reader knows where a key goes. */
	private static function samples(): array {
		preg_match_all( '/^```yaml\n(.*?)^```$/ms', self::read( 'zorderz/identity-packs/README.md' ), $m );
		$out = array();
		foreach ( $m[1] as $block ) {
			$parts = preg_split( '/^# ([a-z-]+)\.yml\b.*$/m', $block, -1, PREG_SPLIT_DELIM_CAPTURE );
			$out[] = array( trim( (string) array_shift( $parts ) ), array_map( null, array_chunk( $parts, 2 ) ) );
		}
		return $out;
	}

	public function test_the_pack_reader_reads_every_sample_as_it_is_written(): void {
		$samples = self::samples();
		$this->assertGreaterThan( 12, count( $samples ) );
		$odd = function ( $v, string $at ) use ( &$odd ) {
			foreach ( is_array( $v ) ? $v : array() as $k => $x ) {
				$this->assertDoesNotMatchRegularExpression( '/["\'{}\[\]]/', (string) $k, "$at: \"$k\" is not a key anybody wrote" );
				$this->assertNotContains( $x, array( '|', '>' ), "$at.$k: the reader takes no block text" );
				$odd( $x, "$at.$k" );
			}
		};
		foreach ( $samples as list( $before, $files ) ) {
			$this->assertSame( '', $before, 'a sample begins with the name of its file' );
			$this->assertNotSame( array(), $files );
			foreach ( $files as list( $stem, $text ) ) {
				$this->assertContains( $stem, ZDZ_Identity_Pack::KNOWN, "$stem.yml is a file of a pack" );
				$data = ZDZ_Identity_Pack::parse_yaml( $text );
				$this->assertNotSame( array(), $data, "$stem.yml: nothing was read" );
				$odd( $data, $stem );
			}
		}
	}

	public function test_the_guide_names_every_file_of_a_pack(): void {
		$s = self::read( 'zorderz/identity-packs/README.md' );
		foreach ( ZDZ_Identity_Pack::KNOWN as $stem ) {
			$this->assertStringContainsString( "| `$stem.yml` |", $s );
		}
	}

	/** A host that keeps pages for visitors answers /wp-json/ with a copy from before the install: every check asks for a new address. */
	public function test_the_guide_never_reads_a_kept_copy(): void {
		preg_match_all( '#^\s*curl .*"\$?SITE/(?:wp-json/|zdz-manifest\.json)(?:"|\s).*$#m', self::read( 'docs/INSTALL-FOR-AI.md' ), $m );
		$this->assertSame( array(), $m[0] );
	}

	/** The install guide's check for the REST namespace finds it in the answer WordPress really writes ("zorderz\/v1"). */
	public function test_the_guide_s_namespace_check_finds_what_wordpress_writes(): void {
		preg_match_all( '#wp-json/\?n=\$\(date \+%s\)" \| grep -oE \'([^\']+)\'#', self::read( 'docs/INSTALL-FOR-AI.md' ), $m );
		$this->assertCount( 3, $m[1], 'the short path, and steps 4 and 7' );
		foreach ( $m[1] as $pattern ) {
			foreach ( array( JSON_UNESCAPED_SLASHES, 0 ) as $how ) {
				$this->assertSame( 1, preg_match( '~' . $pattern . '~', (string) json_encode( array( 'namespaces' => array( 'wp/v2', 'zorderz/v1' ) ), $how ) ) );
			}
		}
	}

	/**
	 * What an agent reads first starts where a new site starts: with the question on the home screen, in the words that stand on
	 * the buttons. Somebody who works alone is led to the first estimate, not through a walk of forms.
	 */
	public function test_the_guides_start_where_the_home_screen_starts(): void {
		$home = self::read( 'zorderz/inc/class-zdz-home-start.php' );
		foreach ( array( 'askTitle' => 'Who is this for?', 'alone' => 'Just me', 'team' => 'Me and a team' ) as $key => $words ) {
			$this->assertMatchesRegularExpression( "/'$key'\s*=>\s*__\( '" . preg_quote( $words, '/' ) . "', 'zorderz' \)/", $home, "the button or question \"$words\"" );
			foreach ( array( 'README.md', 'AGENTS.md', 'docs/INSTALL-FOR-AI.md' ) as $file ) {
				$this->assertStringContainsString( $words, self::read( $file ), "$file names \"$words\"" );
			}
		}
		foreach ( array( 'AGENTS.md' => '/^\| My own business, and I work alone \|(.+)\|$/m', 'docs/INSTALL-FOR-AI.md' => '/^\| 2\. Alone \|(.+)\|$/m' ) as $file => $row ) {
			$this->assertSame( 1, preg_match( $row, self::read( $file ), $m ), "$file says what to do for somebody who works alone" );
			$this->assertStringContainsString( '**Just me**', $m[1], $file );
			$this->assertStringContainsString( 'first estimate', $m[1], $file );
			$this->assertStringNotContainsString( 'walk', $m[1], "$file: no walk for somebody who works alone" );
		}
	}
}
