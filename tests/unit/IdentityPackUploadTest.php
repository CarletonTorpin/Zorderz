<?php
/**
 * An Identity Pack from a person's computer (ZDZ_Identity_Pack_Upload): what is kept of a .zip or of single files, what is
 * left out and said, that nothing is applied by adding it, and that only a pack that came this way can be taken away.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
if ( ! function_exists( 'wp_is_writable' ) ) {
	function wp_is_writable( $p ) { return is_writable( $p ); }
}
if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( $f ) { return is_file( $f ) && unlink( $f ); }
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $n ) { return preg_replace( '/[^\w.\-]+/', '-', (string) $n ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack-upload.php';

final class IdentityPackUploadTest extends TestCase {

	/** @var string[] */
	private $tmp = array();

	protected function tearDown(): void {
		foreach ( $this->tmp as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
		}
	}

	private function file( string $content ): string {
		$f = (string) tempnam( sys_get_temp_dir(), 'zdzpack' );
		file_put_contents( $f, $content );
		$this->tmp[] = $f;
		return $f;
	}

	private function field( array $files ): array {
		$out = array( 'name' => array(), 'tmp_name' => array(), 'error' => array(), 'size' => array() );
		foreach ( $files as $name => $content ) {
			$out['name'][]     = $name;
			$out['tmp_name'][] = $this->file( $content );
			$out['error'][]    = UPLOAD_ERR_OK;
			$out['size'][]     = strlen( $content );
		}
		return $out;
	}

	private function zip( array $entries ): string {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'No zip here.' );
		}
		$f = $this->file( '' );
		$z = new ZipArchive();
		$z->open( $f, ZipArchive::OVERWRITE );
		foreach ( $entries as $n => $c ) {
			$z->addFromString( $n, $c );
		}
		$z->close();
		return (string) file_get_contents( $f );
	}

	public function test_single_files_are_kept_by_name_and_the_rest_is_named(): void {
		list( $kept, $said ) = ZDZ_Identity_Pack_Upload::read( $this->field( array(
			'Profile.yml' => "identity:\n  trading_name: Example Lamps\n",
			'org.json'    => '{}',
			'shell.php'   => '<?php echo 1;',
			'prices.yml'  => 'a: 1',
			'rules.yml'   => "a\0b",
		) ), 'is_file' );
		$this->assertSame( array( 'profile.yml', 'org.json' ), array_keys( $kept ) );
		$this->assertCount( 3, $said );
		$this->assertStringContainsString( 'shell.php', $said[0] );
		$this->assertStringContainsString( 'prices.yml', $said[1] );
		$this->assertStringContainsString( 'rules.yml', $said[2] );
	}

	public function test_a_zip_may_have_folders_and_never_writes_outside(): void {
		$zip = $this->zip( array(
			'example lamps/profile.yml'          => "identity:\n  trading_name: Example Lamps\n",
			'example lamps/../../../rules.yml'   => 'login: {}',
			'__MACOSX/example lamps/._profile.yml' => 'x',
			'example lamps/.DS_Store'            => 'x',
			'other/profile.yml'                  => 'identity: {}',
		) );
		list( $kept, $said, $name ) = ZDZ_Identity_Pack_Upload::read( $this->field( array( 'example lamps.zip' => $zip ) ), 'is_file' );
		$this->assertSame( array( 'profile.yml', 'rules.yml' ), array_keys( $kept ), 'by name alone: a path in the archive says nothing about where a file goes' );
		$this->assertStringContainsString( 'Example Lamps', $kept['profile.yml'] );
		$this->assertCount( 1, $said );
		$this->assertSame( 'example lamps', $name );
	}

	public function test_a_file_php_did_not_receive_with_the_form_is_not_read(): void {
		list( $kept, $said ) = ZDZ_Identity_Pack_Upload::read( $this->field( array( 'profile.yml' => 'identity: {}' ) ) );
		$this->assertSame( array(), $kept );
		$this->assertCount( 1, $said );
	}

	public function test_a_file_that_is_too_large_is_left_out(): void {
		$zip = $this->zip( array( 'knowledge.yml' => str_repeat( 'a', ZDZ_Identity_Pack_Upload::MAX_FILE + 10 ), 'org.yml' => 'roles: {}' ) );
		list( $kept, $said ) = ZDZ_Identity_Pack_Upload::read( $this->field( array( 'pack.zip' => $zip ) ), 'is_file' );
		$this->assertSame( array( 'org.yml' ), array_keys( $kept ) );
		$this->assertStringContainsString( 'too large', $said[0] );
	}

	public function test_an_added_pack_is_there_to_look_at_and_can_be_taken_away(): void {
		$field = $this->field( array( 'profile.yml' => "identity:\n  trading_name: Example Lamps\n" ) );
		list( $slug, $said ) = ZDZ_Identity_Pack_Upload::take( $field, 'is_file' );
		$this->assertMatchesRegularExpression( '/^pack-[a-z0-9]{12}$/', $slug );
		$this->assertStringContainsString( 'profile.yml', $said[0] );
		$this->assertSame( 'Example Lamps', ZDZ_Identity_Pack::discover()[ $slug ]['label'] );
		$this->assertFalse( get_option( ZDZ_Business_Profile::OPTION, false ), 'nothing is applied by adding a pack' );
		$this->assertTrue( ZDZ_Identity_Pack_Upload::came_from_page( $slug ) );
		$this->assertTrue( ZDZ_Identity_Pack_Upload::remove( $slug ) );
		$this->assertArrayNotHasKey( $slug, ZDZ_Identity_Pack::discover() );
		$this->assertFalse( ZDZ_Identity_Pack_Upload::remove( '../themes' ) );
	}

	public function test_the_same_pack_added_twice_stands_there_once(): void {
		$pack = array( 'pack.yml' => "slug: example-lamps\n", 'profile.yml' => "identity:\n  display_name: Example Lamps\n" );
		list( $first ) = ZDZ_Identity_Pack_Upload::take( $this->field( $pack ), 'is_file' );
		$this->assertMatchesRegularExpression( '/^example-lamps-[a-z0-9]{12}$/', $first, 'single files go by the name the pack gives itself' );
		$this->assertEqualsWithDelta( time(), ZDZ_Identity_Pack_Upload::added_at( $first ), 5 );
		$this->assertSame( 'Example Lamps', ZDZ_Identity_Pack::discover()[ $first ]['label'] );
		list( $second, $said ) = ZDZ_Identity_Pack_Upload::take( $this->field( $pack ), 'is_file' );
		$this->assertSame( $first, $second );
		$this->assertStringContainsString( 'already', $said[0] );
		$pack['profile.yml'] .= "  short_name: Lamps\n";
		list( $third ) = ZDZ_Identity_Pack_Upload::take( $this->field( $pack ), 'is_file' );
		$this->assertNotSame( $first, $third, 'one changed line is another pack' );
		ZDZ_Identity_Pack_Upload::remove( $first );
		ZDZ_Identity_Pack_Upload::remove( $third );
		$this->assertSame( 0, ZDZ_Identity_Pack_Upload::added_at( 'example-business' ), 'a pack that came another way has no such day' );
	}

	public function test_a_pack_without_a_name_is_not_called_by_the_random_end_of_its_folder(): void {
		list( $slug ) = ZDZ_Identity_Pack_Upload::take( $this->field( array( 'flows.yml' => "appointments:\n  invite_by_email: false\n" ) ), 'is_file' );
		$this->assertSame( 'Pack', ZDZ_Identity_Pack::discover()[ $slug ]['label'] );
		ZDZ_Identity_Pack_Upload::remove( $slug );
	}

	public function test_a_part_names_itself_once(): void {
		$this->assertSame( 'Prep: put back.', ZDZ_Identity_Pack::said_by( 'Prep', 'Prep: put back.' ) );
		$this->assertSame( 'Abilities: 2 changes put back.', ZDZ_Identity_Pack::said_by( 'Abilities', '2 changes put back.' ) );
	}

	public function test_nothing_chosen_says_so(): void {
		list( $slug, $said ) = ZDZ_Identity_Pack_Upload::take( array(), 'is_file' );
		$this->assertSame( '', $slug );
		$this->assertCount( 1, $said );
	}
}
