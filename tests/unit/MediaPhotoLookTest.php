<?php
/**
 * What the photo reader is told about the business, and what it is allowed to say back.
 *
 *   - catalog.yml photo_look through the real pack registry: previewed, applied, put back; what cannot be used is left
 *     out and named; YAML's yes and no are words again; every limit and every reserved key.
 *   - ZML_Product_Look::check(), the one place a draft is held to the business's closed lists.
 *   - A person's label: its fields, the answers that do not apply, its tags, and the words on screen.
 *   - ZML_See's pure parts: the form, the label, the names, the JPEG with nothing but its picture.
 *
 * The queue, the pass and the page run against a database in test-media-see.php and test-media-product-look.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/zdz-pb-no-content' );
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-pb-no-theme'; }
}
if ( ! function_exists( 'wp_roles' ) ) {
	function wp_roles() { return (object) array( 'role_names' => array() ); }
}
if ( ! function_exists( 'get_role' ) ) {
	function get_role( $slug ) { return $GLOBALS['zdz_test_roles'][ $slug ] ?? null; }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $a = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}

require_once __DIR__ . '/notify-media-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-see.php';

final class MediaPhotoLookTest extends TestCase {

	private const CATALOG = <<<'YAML'
pack:
  schema: 1

photo_look:
  trailers:
    - key: big
      label: The big trailer
      vehicles: [trailer_big]
      words: [Example Co]
      look: a red one
      picture: big
    - {key: box, label: The box trailer}
  words: [Example Shade, Example Co]
  label: Planters
  tag: planter
  none: No planter
  about: planters on porches and steps
  kinds:
    - {key: porch, label: Porch planter, look: clay or metal on a porch}
    - {key: top_rail, label: Railing planter}
    - {key: step, label: Step planter}
  questions:
    - key: filled
      label: Filled
      ask: is main_kind filled?
      options:
        - {key: yes, label: Yes, draft: looks filled, look: something grows in it, tag: filled}
        - {key: no, label: No, draft: empty, tag: empty}
    - key: pot
      label: Pot
      when:
        filled: [yes]
      options:
        - {key: clay, label: Clay, draft: clay}
        - {key: metal, label: Metal}
    - key: folds
      label: Folds
      person: no
      options:
        - {key: folds, label: Folds away}
  examples:
    - {picture: example-1, words: "Example 1 is filled: leaves stand above the rim."}
YAML;

	/** A draft that is on the lists. */
	private const DRAFT = array( 'main_kind' => 'porch', 'kinds_seen' => array( 'porch', 'step' ), 'count' => 2, 'filled' => 'yes', 'pot' => 'clay', 'folds' => 'folds' );

	private $root = '';

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		update_option( 'zml_photo_look', self::block( self::CATALOG ) );
	}

	protected function tearDown(): void {
		if ( '' !== $this->root ) {
			foreach ( (array) glob( $this->root . '/example-co/*' ) as $f ) {
				unlink( $f );
			}
			rmdir( $this->root . '/example-co' );
			rmdir( $this->root );
			$this->root = '';
		}
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Business_Profile::flush();
	}

	/** The photo_look block of a catalog file, as the pack reader parses it. */
	private static function block( string $yaml ): array {
		return ZDZ_Identity_Pack::parse_yaml( $yaml )['photo_look'];
	}

	/** Clean a block; returns [ what is kept, the paths left out ]. */
	private static function clean( array $block ): array {
		$bad = array();
		$out = ZML_Photo_Look_Pack::clean( $block, $bad );
		return array( $out, array_column( $bad, 'path' ) );
	}

	// ------------------------------------------------------------------ the pack

	public function test_a_pack_block_is_read_through_the_real_parser(): void {
		list( $look, $bad ) = self::clean( self::block( self::CATALOG ) );
		$this->assertSame( array(), $bad );
		$this->assertSame( array( 'Planters', 'planter', 'No planter', 'planters on porches and steps' ), array( $look['label'], $look['tag'], $look['none'], $look['about'] ) );
		$this->assertSame( array( 'porch' => 'Porch planter', 'top_rail' => 'Railing planter', 'step' => 'Step planter' ), array_column( $look['kinds'], 'label', 'key' ) );
		$this->assertSame( array( 'key' => 'big', 'label' => 'The big trailer', 'vehicles' => array( 'trailer_big' ), 'words' => array( 'Example Co' ), 'look' => 'a red one', 'picture' => 'big' ), $look['trailers'][0] );
		$this->assertSame( array( array(), array( 'Example Shade', 'Example Co' ) ), array( $look['trailers'][1]['words'], $look['words'] ) );
		$this->assertArrayNotHasKey( 'examples', $look, "the reader's own pack holds them" );
	}

	public function test_the_example_pack_has_a_look_with_nothing_left_out(): void {
		$file = ZDZ_Identity_Pack::read_file( dirname( __DIR__, 2 ) . '/zorderz/identity-packs/example-business', 'catalog' );
		list( $look, $bad ) = self::clean( $file['photo_look'] );
		$this->assertSame( array(), $bad );
		$this->assertSame( array( 1, 3, 2 ), array( count( $look['trailers'] ), count( $look['kinds'] ), count( $look['questions'] ) ) );
		$this->assertSame( array( 'leaking' => array( 'yes' ) ), $look['questions'][1]['when'] );
		$this->assertSame( array( '', '18in round', '' ), array_map( static function ( $k ) use ( $look ) { return ZML_Photo_Size::usual( $k, $look ); }, array( 'pump', 'sand_filter', 'heater' ) ) );
		$this->assertSame( array( '18in round', '15in round', '12x36in', '20x20in' ), ZML_Photo_Size::offered( $look ) );
		$form = array( 'main_kind' => 'pump', 'kinds_seen' => array( 'pump' ), 'count' => 1, 'leaking' => 'yes', 'leak_at' => 'joint' );
		$this->assertSame( $form, ZML_Product_Look::check( $form, $look ) );
		$this->assertSame( array( 'equipment', 'equipment-pump', 'equipment-leaking' ), ZML_Product_Look::tags_for( ZML_Product_Look::label_of_draft( $form, $look ), $look ) );
	}

	public function test_yes_and_no_are_words_again_wherever_yaml_reads_them_as_true_and_false(): void {
		$q = self::clean( self::block( self::CATALOG ) )[0]['questions'];
		$this->assertSame( array( 'yes' => 'Yes', 'no' => 'No' ), array_column( $q[0]['options'], 'label', 'key' ) );
		$this->assertSame( array( 'filled' => array( 'yes' ) ), $q[1]['when'] );
		$this->assertSame( array( true, true, false ), array_column( $q, 'person' ), 'a person answers a question unless it says no' );
		$json = self::clean( array( 'kinds' => array( array( 'key' => 'a' ) ), 'questions' => array( array( 'key' => 'q', 'person' => 'no', 'options' => array( array( 'key' => 'x' ) ) ) ) ) )[0];
		$this->assertFalse( $json['questions'][0]['person'], 'a JSON pack may write the word' );
	}

	public function test_what_is_not_given_has_a_plain_default(): void {
		$look = self::clean( array( 'kinds' => array( array( 'key' => 'top_rail' ) ) ) )[0];
		$this->assertSame( array( 'Products', 'products', 'Products: none in this photo' ), array( $look['label'], $look['tag'], $look['none'] ) );
		$this->assertSame( 'Top rail', $look['kinds'][0]['label'], 'a kind with no label is named by its key' );
		$this->assertSame( 'big-planters', self::clean( array( 'label' => 'Big planters' ) )[0]['tag'] );
		$this->assertSame( 'product', self::clean( array( 'label' => 'Ümlaut & more' ) )[0]['tag'], 'a label that makes no tag' );
		$this->assertSame( array(), ZML_Photo_Look_Pack::clean( 'nonsense' )['kinds'] );
		$this->assertSame( array(), ZML_Photo_Look_Pack::clean( null )['trailers'] );
	}

	/** @dataProvider bad_entries */
	public function test_an_entry_that_cannot_be_used_is_left_out_and_named( array $block, string $path ): void {
		$good = array( 'kinds' => array( array( 'key' => 'porch' ), array( 'key' => 'step' ) ) );
		list( $look, $bad ) = self::clean( array_merge_recursive( $good, $block ) );
		$this->assertContains( $path, $bad );
		$this->assertSame( array( 'porch', 'step' ), array_column( $look['kinds'], 'key' ), 'the rest stands' );
	}

	public static function bad_entries(): array {
		$q = static function ( array $x ) { return array( 'questions' => array( array_merge( array( 'key' => 'state', 'options' => array( array( 'key' => 'a' ) ) ), $x ) ) ); };
		return array(
			'a key with a capital'        => array( array( 'kinds' => array( array( 'key' => 'Window' ) ) ), 'photo_look.kinds #3' ),
			'a key that starts with 3'    => array( array( 'kinds' => array( array( 'key' => '3hole' ) ) ), 'photo_look.kinds #3' ),
			'a key with a newline'        => array( array( 'kinds' => array( array( 'key' => "top\nrail" ) ) ), 'photo_look.kinds #3' ),
			'a key of 33 letters'         => array( array( 'kinds' => array( array( 'key' => str_repeat( 'a', 33 ) ) ) ), 'photo_look.kinds #3' ),
			'no key'                      => array( array( 'kinds' => array( array( 'label' => 'Railing planter' ) ) ), 'photo_look.kinds #3' ),
			'a kind used twice'           => array( array( 'kinds' => array( array( 'key' => 'step' ) ) ), 'photo_look.kinds #3' ),
			'a kind that is only a word'  => array( array( 'kinds' => array( 'step' ) ), 'photo_look.kinds #3' ),
			'a kind called none'          => array( array( 'kinds' => array( array( 'key' => 'none' ) ) ), 'photo_look.kinds #3' ),
			'a question called count'     => array( $q( array( 'key' => 'count' ) ), 'photo_look.questions #1' ),
			'a question with no answers'  => array( $q( array( 'options' => array() ) ), 'photo_look.questions #1' ),
			'an answer called not_sure'   => array( $q( array( 'options' => array( array( 'key' => 'a' ), array( 'key' => 'not_sure' ) ) ) ), 'photo_look.questions #1.options #2' ),
			'when: a question not listed' => array( $q( array( 'when' => array( 'size' => array( 'a' ) ) ) ), 'photo_look.questions (state).when' ),
			'when: itself'                => array( $q( array( 'when' => array( 'state' => array( 'a' ) ) ) ), 'photo_look.questions (state).when' ),
			'when: not a map'             => array( $q( array( 'when' => 'always' ) ), 'photo_look.questions (state).when' ),
			'a trailer called neither'    => array( array( 'trailers' => array( array( 'key' => 'neither' ) ) ), 'photo_look.trailers #1' ),
			'a trailer key of 25 letters' => array( array( 'trailers' => array( array( 'key' => str_repeat( 'a', 25 ) ) ) ), 'photo_look.trailers #1' ),
			'a vehicle that is no key'    => array( array( 'trailers' => array( array( 'key' => 'big', 'vehicles' => array( 'the big one' ) ) ) ), 'photo_look.trailers #1.vehicles' ),
			'a tag with a space'          => array( array( 'tag' => 'big planter' ), 'photo_look.tag' ),
			'a setting nobody knows'      => array( array( 'colour' => 'red' ), 'photo_look.colour' ),
		);
	}

	public function test_every_list_has_an_end(): void {
		$many = static function ( int $n ) { return array_map( static function ( $i ) { return array( 'key' => 'k' . $i, 'options' => array( array( 'key' => 'a' ) ) ); }, range( 1, $n ) ); };
		list( $look, $bad ) = self::clean( array( 'kinds' => $many( 41 ), 'questions' => $many( 7 ), 'trailers' => $many( 13 ) ) );
		$this->assertSame( array( 40, 6, 12 ), array( count( $look['kinds'] ), count( $look['questions'] ), count( $look['trailers'] ) ) );
		$this->assertSame( array( 'photo_look.kinds', 'photo_look.trailers', 'photo_look.questions' ), $bad );
		$nine = self::clean( array( 'kinds' => $many( 1 ), 'questions' => array( array( 'key' => 'q', 'options' => $many( 9 ) ) ) ) );
		$this->assertCount( 8, $nine[0]['questions'][0]['options'] );
	}

	/** The reader keeps its own pack's lists by these same rules: one that differed would answer with kinds not on ours. */
	public function test_the_end_counts_the_entries_that_can_be_used(): void {
		$rows = array_map( static function ( $i ) { return array( 'key' => 3 === $i ? 'Bad Key' : 'k' . $i ); }, range( 1, 41 ) );
		list( $look, $bad ) = self::clean( array( 'kinds' => $rows ) );
		$this->assertCount( 40, $look['kinds'] );
		$this->assertSame( 'k41', $look['kinds'][39]['key'], 'the one that cannot be used takes no place' );
		$this->assertSame( array( 'photo_look.kinds #3' ), $bad );

		$q = static function ( string $key, array $options ) { return array( 'key' => $key, 'options' => $options ); };
		list( $look, $bad ) = self::clean( array( 'kinds' => array( array( 'key' => 'porch' ) ), 'questions' => array( $q( 'state', array() ), $q( 'state', array( array( 'key' => 'a' ) ) ) ) ) );
		$this->assertSame( array( array(), array( 'photo_look.questions #2', 'photo_look.questions #1' ) ), array( $look['questions'], $bad ), 'a key is spent by its first entry, even one with no answers' );
	}

	public function test_one_entry_needs_no_list_and_a_map_of_entries_is_not_one(): void {
		$look = self::clean( array( 'kinds' => array( 'key' => 'porch', 'label' => 'Porch planter' ), 'trailers' => array( 'key' => 'big', 'words' => 'Example Co' ) ) )[0];
		$this->assertSame( array( 'Porch planter' ), array_column( $look['kinds'], 'label' ) );
		$this->assertSame( array( array( 'Example Co' ) ), array_column( $look['trailers'], 'words' ) );
		list( $look, $bad ) = self::clean( array( 'kinds' => array( 'porch' => array( 'key' => 'porch' ), 'step' => array( 'key' => 'step' ) ) ) );
		$this->assertSame( array( array(), array( 'photo_look.kinds #1' ) ), array( $look['kinds'], $bad ) );
	}

	public function test_a_question_that_hung_on_one_left_out_goes_with_it(): void {
		$ask = static function ( string $key, array $when ) { return array( 'key' => $key, 'when' => $when, 'options' => array( array( 'key' => 'a' ) ) ); };
		list( $look, $bad ) = self::clean( array( 'kinds' => array( array( 'key' => 'porch' ) ), 'questions' => array( $ask( 'one', array() ), $ask( 'three', array( 'two' => array( 'a' ) ) ), $ask( 'two', array( 'one' => array( 'gone' ) ) ) ) ) );
		$this->assertSame( array( 'one' ), array_column( $look['questions'], 'key' ), 'asked without its rule, it would be asked where it does not apply' );
		$this->assertSame( array( 'photo_look.questions (two).when', 'photo_look.questions (three).when' ), $bad );
	}

	public function test_words_are_plain_one_line_and_short(): void {
		$look = self::clean( array( 'label' => "  <b>Planters</b>\n and more ", 'kinds' => array( array( 'key' => 'porch', 'label' => str_repeat( 'x', 90 ), 'look' => str_repeat( 'y', 400 ) ) ), 'trailers' => array( array( 'key' => 'big', 'words' => array( str_repeat( 'z', 60 ), array( 'x' ), ' Example   Co ' ) ) ) ) )[0];
		$this->assertSame( 'Planters and more', $look['label'] );
		$this->assertSame( array( 60, 300 ), array( strlen( $look['kinds'][0]['label'] ), strlen( $look['kinds'][0]['look'] ) ) );
		$this->assertSame( array( str_repeat( 'z', 40 ), 'Example Co' ), $look['trailers'][0]['words'] );
		$this->assertSame( array( 'Example Shade' ), self::clean( array( 'words' => ' <i>Example</i>  Shade' ) )[0]['words'], 'one name needs no list' );
		$this->assertCount( 20, self::clean( array( 'words' => array_map( static function ( $i ) { return 'Name ' . $i; }, range( 1, 30 ) ) ) )[0]['words'] );
	}

	public function test_a_tag_always_fits_a_media_tag(): void {
		$long = str_repeat( 'a', 32 );
		$look = self::clean( array( 'tag' => str_repeat( 't', 20 ), 'kinds' => array( array( 'key' => $long ) ), 'questions' => array( array( 'key' => 'q', 'options' => array( array( 'key' => 'x', 'tag' => $long ), array( 'key' => 'y', 'tag' => $long . 'a' ) ) ) ) ) )[0];
		$this->assertSame( array( $long, '' ), array_column( $look['questions'][0]['options'], 'tag' ), 'one that is too long is no tag' );
		foreach ( ZML_Product_Look::tags_for( array( 'main_kind' => $long, 'answers' => array( 'q' => 'x' ) ), $look ) as $t ) {
			$this->assertMatchesRegularExpression( '/\A[a-z0-9-]{1,60}\z/', $t );
		}
	}

	public function test_a_pack_previews_applies_and_is_put_back(): void {
		$this->root = sys_get_temp_dir() . '/zdz-photo-look-' . getmypid() . '-' . mt_rand();
		mkdir( $this->root . '/example-co', 0700, true );
		file_put_contents( $this->root . '/example-co/catalog.yml', str_replace( '{key: step, label: Step planter}', "{key: step, label: Step planter}\n    - {key: Bad Key, label: Porch}", self::CATALOG ) );
		$root = $this->root;
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array(
			'zdz_identity_pack_paths'     => static function () use ( $root ) { return array( $root ); },
			'zdz_identity_pack_consumers' => array( 'ZML_Photo_Look_Pack', 'register' ),
		);
		$p = ZDZ_Identity_Pack::preview( 'example-co' );
		$this->assertFalse( $p['blocked'] );
		$this->assertContains( 'photo_look', array_column( $p['changes'], 'path' ) );
		$this->assertContains( 'photo_look.kinds #4', array_column( $p['refused'], 'path' ), 'the entry left out is named' );
		$this->assertStringContainsString( 'examples', wp_json_encode( $p['notes'] ) );
		$this->assertFalse( get_option( 'zml_photo_look', false ), 'a preview writes nothing' );

		$this->assertTrue( ZDZ_Identity_Pack::apply( 'example-co', true )['ok'] );
		$this->assertSame( array( 'porch', 'top_rail', 'step' ), array_column( ZML_Photo_Look_Pack::stored()['kinds'], 'key' ) );
		$this->assertSame( array( 'big', 'box' ), array_keys( ZML_See::trailers() ) );
		ZDZ_Identity_Pack::revert();
		$this->assertSame( array(), ZML_Photo_Look_Pack::stored()['kinds'], 'a revert takes the look away again' );
	}

	public function test_a_pack_can_bring_names_for_photos_in_media(): void {
		$file = ZDZ_Identity_Pack::read_file( dirname( __DIR__, 2 ) . '/zorderz/identity-packs/example-business', 'catalog' );
		$plan = ZML_Photo_Look_Pack::plan( $file );
		$this->assertSame( array(), $plan['refused'] );
		$this->assertSame( array( 'zml_photo_look', 'zml_photo_names' ), array_column( $plan['writes'], 'option' ) );
		$list = $plan['writes'][1]['value'];
		$this->assertSame( '2026-03-31 23:59:59', $list['until'] );
		$this->assertSame( array(
			'{"main_kind":"pump","count":1,"answers":{"leaking":"yes","leak_at":"joint"}}'     => substr( sha1( '2026/02/pump-room.jpg' ), 0, 12 ),
			'{"main_kind":"sand_filter","kinds_also":["heater"],"size":"15in round"}' => substr( sha1( '2026/03/filter-1.jpg' ), 0, 12 ) . ' 6f1ed002ab55',
		), $list['photos'], 'only what an entry says is kept; a path becomes a fingerprint' );
		$this->assertSame( array( '(not set)', '3 photos, added up to 2026-03-31' ), array( $plan['changes'][1]['from'], $plan['changes'][1]['to'] ), 'the preview says how many, not which' );
		update_option( 'zml_photo_look', $plan['writes'][0]['value'] );
		update_option( 'zml_photo_names', $list );
		$this->assertCount( 3, ZML_Photo_Names::kept()['names'] );
		$this->assertCount( 0, ZML_Photo_Look_Pack::plan( $file )['writes'], 'the same pack again changes nothing' );
	}

	/** @dataProvider bad_names */
	public function test_names_that_cannot_be_used_are_left_out_and_named( $names, array $paths, int $kept ): void {
		$plan = ZML_Photo_Look_Pack::plan( array( 'photo_look' => array( 'kinds' => array( array( 'key' => 'porch' ) ), 'names' => $names ) ) );
		$this->assertSame( $paths, array_column( $plan['refused'], 'path' ) );
		$this->assertSame( $kept, count( $plan['writes'] ) - 1 );
	}

	public function bad_names(): array {
		$one = array( 'kind' => 'porch', 'photos' => array( 'a.jpg' ) );
		return array(
			'none'                     => array( null, array(), 0 ),
			'no day'                   => array( array( 'list' => array( $one ) ), array( 'photo_look.names' ), 0 ),
			'a day that never was'     => array( array( 'until' => '2026-02-30', 'list' => array( $one ) ), array( 'photo_look.names' ), 0 ),
			'no list'                  => array( array( 'until' => '2026-03-31' ), array( 'photo_look.names' ), 0 ),
			'an unknown kind, said once' => array( array( 'until' => '2026-03-31', 'list' => array( array( 'kind' => 'fountain', 'photos' => array( 'a.jpg', 'b.jpg' ) ), $one ) ), array( 'photo_look.names.list #1' ), 1 ),
			'no photos'                => array( array( 'until' => '2026-03-31', 'list' => array( array( 'kind' => 'porch' ), $one ) ), array( 'photo_look.names.list #1' ), 1 ),
			'a list of nothing'        => array( array( 'until' => '2026-03-31', 'list' => array( 'x' ) ), array( 'photo_look.names.list #1' ), 0 ),
		);
	}

	public function test_names_need_kinds(): void {
		$plan = ZML_Photo_Look_Pack::plan( array( 'photo_look' => array( 'words' => array( 'Example Shade' ), 'names' => array( 'until' => '2026-03-31', 'list' => array( array( 'kind' => 'porch', 'photos' => array( 'a.jpg' ) ) ) ) ) ) );
		$this->assertSame( array( 'photo_look.names' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array( 'zml_photo_look' ), array_column( $plan['writes'], 'option' ) );
	}

	public function test_a_pack_with_nothing_usable_writes_nothing(): void {
		$plan = ZML_Photo_Look_Pack::plan( array( 'photo_look' => array( 'kinds' => array( array( 'key' => 'Bad Key' ) ) ) ) );
		$this->assertSame( array(), $plan['writes'] );
		$this->assertCount( 1, $plan['refused'] );
		$this->assertNotSame( array(), ZML_Photo_Look_Pack::plan( array( 'photo_look' => array( 'words' => array( 'Example Shade' ) ) ) )['writes'], 'names alone are worth writing' );
	}

	public function test_the_names_a_business_starts_with(): void {
		update_option( ZDZ_Business_Profile::OPTION, array( 'identity' => array( 'trading_name' => 'Example Company', 'legal_name' => 'Example Company Inc', 'short_name' => 'Example', 'former_names' => array( 'Example Works', array( 'x' ) ) ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( 'Example Company', 'Example', 'Example Company Inc', 'Example Co', 'Example Shade', 'Example Works' ), ZML_See::words(), 'its own, its trailers\', the other names in its pack, and the ones it had before' );
		update_option( 'zml_see_words', array( 'Example Porch' ) );
		$this->assertSame( array( 'Example Porch' ), ZML_See::words(), 'until an administrator saves a list' );
		update_option( 'zml_see_words', array() );
		$this->assertSame( array(), ZML_See::words(), 'an empty list is a list: nothing is ours' );
	}

	// ------------------------------------------------------------------ check(): the one place that holds a draft

	public function test_a_draft_on_the_lists_is_kept_as_it_is(): void {
		$this->assertSame( self::DRAFT, ZML_Product_Look::check( self::DRAFT ) );
		$mixed = array_reverse( self::DRAFT, true );
		$this->assertSame( self::DRAFT, ZML_Product_Look::check( $mixed ), 'the order of the keys does not matter, and is ours when kept' );
		foreach ( array( array( 'main_kind' => 'none', 'kinds_seen' => array(), 'count' => 0 ), array( 'main_kind' => 'not_sure' ), array( 'filled' => 'none' ), array( 'pot' => 'not_sure' ), array( 'count' => 20 ), array( 'kinds_seen' => array() ) ) as $x ) {
			$this->assertNotNull( ZML_Product_Look::check( array_merge( self::DRAFT, $x ) ), json_encode( $x ) );
		}
		$this->assertSame( array( 'porch', 'step' ), ZML_Product_Look::check( array_merge( self::DRAFT, array( 'kinds_seen' => array( 'porch', 'step', 'porch' ) ) ) )['kinds_seen'], 'each kind once' );
	}

	/** @dataProvider off_the_lists */
	public function test_a_draft_off_the_lists_is_no_draft( $change, array $without = array() ): void {
		$v = is_array( $change ) ? array_diff_key( array_merge( self::DRAFT, $change ), array_flip( $without ) ) : $change;
		$this->assertNull( ZML_Product_Look::check( $v ) );
	}

	public static function off_the_lists(): array {
		return array(
			'an unknown kind'                  => array( array( 'main_kind' => 'fountain' ) ),
			'a kind by its label'              => array( array( 'main_kind' => 'Porch planter' ) ),
			'a kind in capitals'               => array( array( 'main_kind' => 'WINDOW' ) ),
			'a kind that is no word'           => array( array( 'main_kind' => 0 ) ),
			'a kind that is a list'            => array( array( 'main_kind' => array( 'porch' ) ) ),
			'no kind at all'                   => array( array( 'main_kind' => null ) ),
			'true for a kind'                  => array( array( 'main_kind' => true ) ),
			'an unknown answer'                => array( array( 'filled' => 'maybe' ) ),
			"another question's answer"        => array( array( 'filled' => 'clay' ) ),
			'true for yes'                     => array( array( 'filled' => true ) ),
			'a number for an answer'           => array( array( 'pot' => 1 ) ),
			'a list for an answer'             => array( array( 'pot' => array( 'clay' ) ) ),
			'an answer nobody asked a person'  => array( array( 'folds' => 'never' ) ),
			'a question missing'               => array( array(), array( 'pot' ) ),
			'a question missing, one made up'  => array( array( 'size' => 'clay' ), array( 'pot' ) ),
			'the count missing'                => array( array(), array( 'count' ) ),
			'the kinds seen missing'           => array( array(), array( 'kinds_seen' ) ),
			'an extra key'                     => array( array( 'note' => 'free text from the reader' ) ),
			'an extra key with no name'        => array( array( 'x' ) ),
			'a count past 20'                  => array( array( 'count' => 21 ) ),
			'a count below 0'                  => array( array( 'count' => -1 ) ),
			'a count in words'                 => array( array( 'count' => '2' ) ),
			'half of one'                      => array( array( 'count' => 1.5 ) ),
			'a whole number as a fraction'     => array( array( 'count' => 2.0 ) ),
			'true for a count'                 => array( array( 'count' => true ) ),
			'an unknown kind seen'             => array( array( 'kinds_seen' => array( 'porch', 'fountain' ) ) ),
			'none among the kinds seen'        => array( array( 'kinds_seen' => array( 'none' ) ) ),
			'not_sure among the kinds seen'    => array( array( 'kinds_seen' => array( 'not_sure' ) ) ),
			'a kind seen that is a list'       => array( array( 'kinds_seen' => array( array( 'porch' ) ) ) ),
			'kinds seen as one word'           => array( array( 'kinds_seen' => 'porch' ) ),
			'kinds seen with names'            => array( array( 'kinds_seen' => array( 'a' => 'porch' ) ) ),
			'seven kinds seen'                 => array( array( 'kinds_seen' => array( 'porch', 'step', 'top_rail', 'porch', 'step', 'top_rail', 'porch' ) ) ),
			'a sentence'                       => array( 'porch' ),
			'nothing'                          => array( null ),
			'a plain list'                     => array( array_values( self::DRAFT ), array( 'main_kind', 'kinds_seen', 'count', 'filled', 'pot', 'folds' ) ),
			'an empty form'                    => array( array(), array( 'main_kind', 'kinds_seen', 'count', 'filled', 'pot', 'folds' ) ),
		);
	}

	public function test_with_no_kinds_listed_nothing_is_a_draft(): void {
		$GLOBALS['zdz_test_options'] = array();
		$this->assertNull( ZML_Product_Look::check( self::DRAFT ) );
		$this->assertNull( ZML_Product_Look::check( array( 'main_kind' => 'none', 'kinds_seen' => array(), 'count' => 0 ) ) );
	}

	public function test_an_option_edited_by_hand_is_held_to_the_same_shape(): void {
		update_option( 'zml_photo_look', array( 'kinds' => array( array( 'key' => 'porch' ), array( 'key' => 'Bad Key' ), 'x' ), 'questions' => 'none' ) );
		$form = array( 'main_kind' => 'Bad Key', 'kinds_seen' => array(), 'count' => 1 );
		$this->assertNull( ZML_Product_Look::check( $form ) );
		$this->assertNotNull( ZML_Product_Look::check( array_merge( $form, array( 'main_kind' => 'porch' ) ) ) );
	}

	public function test_the_look_never_fails_the_reading_it_came_with(): void {
		$this->assertNull( ZML_Product_Look::from_answer( array( 'product' => self::DRAFT ) ), 'no why: the look was not asked' );
		$this->assertSame( array( 'form' => self::DRAFT, 'why' => 'read', 'ver' => 'p1+768b' ), ZML_Product_Look::from_answer( array( 'product' => self::DRAFT, 'product_why' => 'read', 'product_ver' => 'p1+768 <b>' ) ), 'a version is a code, never words' );
		foreach ( array( 'skipped', 'time', 'shrink', 'busy', 'call', 'form', 'hub_old', 'shape', 'off' ) as $why ) {
			$this->assertSame( array( 'form' => null, 'why' => $why, 'ver' => '' ), ZML_Product_Look::from_answer( array( 'product' => self::DRAFT, 'product_why' => $why, 'product_ver' => 'p1' ) ), 'only a draft that was read is one' );
		}
		foreach ( array( 'a word nobody knows', array( 'read' ), null, true ) as $why ) {
			$this->assertSame( 'shape', ZML_Product_Look::from_answer( array( 'product' => self::DRAFT, 'product_why' => $why ) )['why'] );
		}
		$this->assertSame( array( 'form' => null, 'why' => 'shape', 'ver' => '' ), ZML_Product_Look::from_answer( array( 'product' => array( 'main_kind' => 'porch' ), 'product_why' => 'read', 'product_ver' => 'p1' ) ) );
	}

	// ------------------------------------------------------------------ a person's label

	private const FIELDS = array( 'main_kind' => 'step', 'count' => '3', 'answers' => array( 'filled' => 'yes', 'pot' => 'metal' ), 'kinds_also' => array( 'porch', 'step' ) );

	public function test_a_label_is_what_the_fields_say(): void {
		$this->assertSame( array( 'main_kind' => 'step', 'count' => 3, 'answers' => array( 'filled' => 'yes', 'pot' => 'metal' ), 'kinds_also' => array( 'porch' ) ), ZML_Product_Look::label_from( self::FIELDS ) );
		$none = ZML_Product_Look::label_from( array_merge( self::FIELDS, array( 'main_kind' => 'none' ) ) );
		$this->assertSame( array( 'main_kind' => 'none', 'count' => 0, 'answers' => array( 'filled' => 'none', 'pot' => 'none' ), 'kinds_also' => array() ), $none, 'none in the photo: a count of 0, and nothing else' );
	}

	/** @dataProvider bad_fields */
	public function test_a_label_off_the_lists_is_refused( array $change ): void {
		$this->assertNull( ZML_Product_Look::label_from( array_merge( self::FIELDS, $change ) ) );
	}

	public static function bad_fields(): array {
		return array(
			'an unknown kind'        => array( array( 'main_kind' => 'fountain' ) ),
			'not sure is no label'   => array( array( 'main_kind' => 'not_sure' ) ),
			'nothing chosen'         => array( array( 'main_kind' => '' ) ),
			'a kind, and none of it' => array( array( 'count' => '0' ) ),
			'21 of them'             => array( array( 'count' => '21' ) ),
			'minus one'              => array( array( 'count' => '-1' ) ),
			'one and a half'         => array( array( 'count' => '1.5' ) ),
			'a count with a newline' => array( array( 'count' => "3\n" ) ),
			'an unknown answer'      => array( array( 'answers' => array( 'filled' => 'maybe', 'pot' => 'metal' ) ) ),
			'a question not answered' => array( array( 'answers' => array( 'filled' => 'yes' ) ) ),
			"a question not a person's" => array( array( 'answers' => array( 'filled' => 'yes', 'pot' => 'metal', 'folds' => 'folds' ) ) ),
			'answers as a word'      => array( array( 'answers' => 'yes' ) ),
			'other kinds as a word'  => array( array( 'kinds_also' => 'porch' ) ),
			'an unknown other kind'  => array( array( 'kinds_also' => array( 'fountain' ) ) ),
			'none as another kind'   => array( array( 'kinds_also' => array( 'none' ) ) ),
			'seven other kinds'      => array( array( 'kinds_also' => array_fill( 0, 7, 'porch' ) ) ),
		);
	}

	public function test_an_answer_that_does_not_apply_is_none_unless_not_sure(): void {
		$pot = static function ( string $filled, string $pot ) { return ZML_Product_Look::label_from( array( 'main_kind' => 'step', 'count' => 1, 'answers' => array( 'filled' => $filled, 'pot' => $pot ) ) )['answers']['pot']; };
		$this->assertSame( array( 'clay', 'none', 'none', 'not_sure', 'none' ), array( $pot( 'yes', 'clay' ), $pot( 'no', 'clay' ), $pot( 'not_sure', 'clay' ), $pot( 'no', 'not_sure' ), $pot( 'none', 'metal' ) ) );
		$ask  = static function ( string $key, array $when ) { return array( 'key' => $key, 'when' => $when, 'options' => array( array( 'key' => 'a' ), array( 'key' => 'b' ) ) ); };
		$look = ZML_Photo_Look_Pack::clean( array( 'kinds' => array( array( 'key' => 'step' ) ), 'questions' => array( $ask( 'three', array( 'two' => array( 'a' ) ) ), $ask( 'two', array( 'one' => array( 'a' ) ) ), $ask( 'one', array() ) ) ) );
		$got  = ZML_Product_Look::label_from( array( 'main_kind' => 'step', 'count' => 1, 'answers' => array( 'one' => 'b', 'two' => 'a', 'three' => 'a' ) ), $look );
		$this->assertSame( array( 'three' => 'none', 'two' => 'none', 'one' => 'b' ), $got['answers'], 'one question hangs on another that hangs on a third, whatever their order' );
	}

	public function test_a_draft_becomes_a_label_only_when_it_says_something(): void {
		$l = ZML_Product_Look::label_of_draft( self::DRAFT );
		$this->assertSame( array( 'main_kind' => 'porch', 'count' => 2, 'answers' => array( 'filled' => 'yes', 'pot' => 'clay' ), 'kinds_also' => array( 'step' ) ), $l );
		$this->assertSame( 1, ZML_Product_Look::label_of_draft( array_merge( self::DRAFT, array( 'count' => 0 ) ) )['count'], 'a kind the reader saw is at least one' );
		$this->assertSame( 'none', ZML_Product_Look::label_of_draft( array_merge( self::DRAFT, array( 'main_kind' => 'none' ) ) )['main_kind'] );
		$this->assertNull( ZML_Product_Look::label_of_draft( array_merge( self::DRAFT, array( 'main_kind' => 'not_sure' ) ) ) );
		$this->assertNull( ZML_Product_Look::label_of_draft( null ) );
		$this->assertNull( ZML_Product_Look::label_of_draft( array_merge( self::DRAFT, array( 'main_kind' => 'gone' ) ) ), 'a kind that has left the lists since' );
		$old = self::DRAFT;
		unset( $old['pot'] );
		$this->assertSame( 'not_sure', ZML_Product_Look::label_of_draft( $old )['answers']['pot'], 'a question added since the draft' );
	}

	public function test_the_other_kinds_are_kept_in_the_list_s_own_order(): void {
		$a = ZML_Product_Look::label_from( array_merge( self::FIELDS, array( 'kinds_also' => array( 'top_rail', 'porch' ) ) ) );
		$b = ZML_Product_Look::label_from( array_merge( self::FIELDS, array( 'kinds_also' => array( 'porch', 'top_rail' ) ) ) );
		$this->assertSame( $a, $b, 'the same photo is the same label, however it was picked' );
	}

	public function test_a_label_s_tags(): void {
		$this->assertSame( array( 'planter', 'planter-porch', 'planter-step', 'planter-filled' ), ZML_Product_Look::tags_for( ZML_Product_Look::label_of_draft( self::DRAFT ) ) );
		$this->assertSame( array( 'planter', 'planter-top-rail', 'planter-empty' ), ZML_Product_Look::tags_for( array( 'main_kind' => 'top_rail', 'answers' => array( 'filled' => 'no', 'pot' => 'none' ) ) ) );
		$this->assertSame( array( 'planter', 'planter-step' ), ZML_Product_Look::tags_for( array( 'main_kind' => 'step', 'answers' => array( 'filled' => 'not_sure' ) ) ) );
		$this->assertSame( array(), ZML_Product_Look::tags_for( array( 'main_kind' => 'none' ) ), 'none in the photo tags nothing' );
		$this->assertSame( array(), ZML_Product_Look::tags_for( array( 'main_kind' => 'gone' ) ) );
	}

	public function test_the_words_on_screen(): void {
		$this->assertSame( 'Porch planter x2 · looks filled, clay? · also: Step planter', ZML_Product_Look::draft_words( self::DRAFT ) );
		$this->assertSame( 'Step planter x1 · Filled: not sure, Metal?', ZML_Product_Look::draft_words( array( 'main_kind' => 'step', 'kinds_seen' => array( 'step' ), 'count' => 1, 'filled' => 'not_sure', 'pot' => 'metal', 'folds' => 'folds' ) ), 'an answer with no words of its own for a draft is its label; a question no person is asked says nothing' );
		$this->assertSame( 'No planter', ZML_Product_Look::draft_words( array( 'main_kind' => 'none' ) ) );
		$this->assertSame( 'Not sure · also: Railing planter', ZML_Product_Look::draft_words( array( 'main_kind' => 'not_sure', 'kinds_seen' => array( 'top_rail' ) ) ) );
		$this->assertSame( '', ZML_Product_Look::draft_words( null ) );
		$this->assertSame( 'Porch planter x2 · Yes, Clay · also: Step planter', ZML_Product_Look::label_words( ZML_Product_Look::label_of_draft( self::DRAFT ) ) );
		$this->assertSame( 'No planter', ZML_Product_Look::label_words( array( 'main_kind' => 'none' ) ) );
		$this->assertSame( 'gone x1', ZML_Product_Look::label_words( array( 'main_kind' => 'gone', 'count' => 1 ) ), 'a kind that has left the lists is shown by its key' );
		$this->assertSame( '', ZML_Product_Look::label_words( null ) );
	}

	public function test_a_long_dash_is_on_no_screen(): void {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-see.php' ) . file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-product-look.php' );
		$this->assertSame( 0, preg_match( '/[\x{2013}\x{2014}]/u', $src ) );
	}

	public function test_the_look_is_offered_only_with_kinds_and_a_reader_that_knows_it(): void {
		$GLOBALS['zdz_test_filters']['zml_product_look_door'] = static function () { return true; };
		$this->assertTrue( ZML_Product_Look::ok() );
		$this->assertSame( '', ZML_Product_Look::why_not() );
		$GLOBALS['zdz_test_filters']['zml_product_look_door'] = static function () { return 'yes'; };
		$this->assertFalse( ZML_Product_Look::ok(), 'only true is a yes' );
		$this->assertStringContainsString( 'does not know the product look', ZML_Product_Look::why_not() );
		$GLOBALS['zdz_test_filters']['zml_product_look_door'] = static function () { return true; };
		$GLOBALS['zdz_test_options'] = array();
		$this->assertFalse( ZML_Product_Look::ok() );
		$this->assertStringContainsString( 'photo_look', ZML_Product_Look::why_not() );
	}

	// ------------------------------------------------------------------ the reading's own form

	private const FORM = array( 'what' => 'trailer', 'standing' => 'not_a_sign', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'big' );

	public function test_a_trailer_that_is_not_in_the_pack_is_not_sure(): void {
		$which = static function ( $w ) { return ZML_See::check( array_merge( self::FORM, array( 'which_trailer' => $w ) ), array() )['form']['which_trailer'] ?? null; };
		$this->assertSame( array( 'big', 'box', 'neither', 'not_sure', 'not_sure', 'not_sure', 'not_sure' ), array_map( $which, array( 'big', 'box', 'neither', 'not_sure', 'gone', 'BIG', '' ) ) );
		$this->assertNull( $which( array( 'big' ) ), 'and one that is no word is off the form' );
		$gone = self::FORM;
		unset( $gone['which_trailer'] );
		$this->assertSame( 'not_sure', ZML_See::check( $gone, array() )['form']['which_trailer'] );
		$GLOBALS['zdz_test_options'] = array();
		$this->assertSame( array( 'not_sure', 'neither' ), array( $which( 'big' ), $which( 'neither' ) ), 'no trailers listed: none is ever ours' );
	}

	public function test_a_site_may_add_a_trailer_of_its_own(): void {
		$add = static function ( $list ) { return array_merge( array_column( $list, null, 'key' ), array( 'van' => array( 'key' => 'van', 'label' => 'The van trailer' ), 'x' => array( 'key' => 'Bad Key' ) ) ); };
		$GLOBALS['zdz_test_filters']['zml_see_trailers'] = $add;
		$this->assertSame( array( 'big', 'box', 'van' ), array_keys( ZML_See::trailers() ), 'keyed by name or not, and held to the same shape' );
		$GLOBALS['zdz_test_filters']['zml_see_trailers'] = static function () { return 'nonsense'; };
		$this->assertSame( array(), ZML_See::trailers() );
	}

	public function test_the_form_is_closed(): void {
		foreach ( array( 'what' => 'car', 'standing' => 'leaning', 'paper_is' => 'a menu', 'has_sizes' => 'maybe' ) as $k => $v ) {
			$this->assertNull( ZML_See::check( array_merge( self::FORM, array( $k => $v ) ), array() ), $k );
			$this->assertNull( ZML_See::check( array_merge( self::FORM, array( $k => true ) ), array() ), $k );
			$this->assertNull( ZML_See::check( array_diff_key( self::FORM, array( $k => 1 ) ), array() ), $k . ' missing' );
		}
		$c = ZML_See::check( array( 'form' => self::FORM, 'words_found' => array( 'example co' ), 'ms' => '5', 'reader_ver' => array(), 'note' => 'free text' ), array( 'Example Co' ) );
		$this->assertSame( array( 'form' => self::FORM, 'words' => array( 'Example Co' ), 'reader_ver' => '', 'model' => '', 'ms' => 5, 'product' => null ), $c );
		$this->assertSame( 600000, ZML_See::check( self::FORM + array( 'ms' => 9e9 ), array() )['ms'] );
		$this->assertNull( ZML_See::check( self::FORM + array( 'ms' => -1.5 ), array() ) );
	}

	/** @dataProvider labels */
	public function test_what_a_photo_is( string $want, array $form, bool $named ): void {
		$form = array_merge( array( 'what' => 'none_of_these', 'standing' => 'not_a_sign', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'not_sure' ), $form );
		$this->assertSame( $want, ZML_See::label( $form, $named ? array( 'Example Co' ) : array( '', 3 ), array( 'big' => array() ) ) );
	}

	public static function labels(): array {
		$sign    = array( 'what' => 'yard_sign', 'standing' => 'in_the_ground' );
		$trailer = array( 'what' => 'trailer', 'which_trailer' => 'big' );
		$paper   = array( 'what' => 'paperwork', 'paper_is' => 'handwritten_notes' );
		return array(
			'our sign, in the ground'           => array( 'our_sign', $sign, true ),
			'our sign, in a stack'              => array( 'other', array( 'standing' => 'not_in_the_ground' ) + $sign, true ),
			'our sign, standing not sure'       => array( 'other', array( 'standing' => 'not_sure' ) + $sign, true ),
			"another business's sign"           => array( 'other', $sign, false ),
			'our trailer'                       => array( 'our_trailer', $trailer, true ),
			'a trailer with no name of ours'    => array( 'other', $trailer, false ),
			'our name on a trailer not ours'    => array( 'other', array( 'which_trailer' => 'neither' ) + $trailer, true ),
			'our name, and which is not sure'   => array( 'other', array( 'which_trailer' => 'not_sure' ) + $trailer, true ),
			'handwritten notes, no sizes'       => array( 'estimate_notes', $paper, false ),
			'handwritten notes, with sizes'     => array( 'estimate_notes', array( 'has_sizes' => 'yes' ) + $paper, false ),
			'a printed form filled in by hand'  => array( 'estimate_notes', array( 'paper_is' => 'printed_form_filled_by_hand' ) + $paper, false ),
			'a printed form'                    => array( 'other', array( 'paper_is' => 'printed_form' ) + $paper, false ),
			'a receipt with our name on it'     => array( 'other', array( 'paper_is' => 'receipt_or_invoice', 'has_sizes' => 'yes' ) + $paper, true ),
			'something else'                    => array( 'other', array(), true ),
			'the reader is not sure'            => array( 'not_sure', array( 'what' => 'not_sure', 'standing' => 'in_the_ground' ), true ),
		);
	}

	public function test_what_a_label_would_offer_and_what_acts(): void {
		$uses = array( 'sign' => 'watch', 'trailer' => 'on', 'paper' => 'on' );
		$this->assertSame( array( 'sign', 'trailer', 'paper', '', '' ), array_map( static function ( $l ) use ( $uses ) { return ZML_See::would_offer( $l, $uses ); }, array( 'our_sign', 'our_trailer', 'estimate_notes', 'other', '' ) ) );
		$this->assertSame( array( '', 'trailer', '', '' ), array_map( static function ( $l ) use ( $uses ) { return ZML_See::would_act( $l, $uses ); }, array( 'our_sign', 'our_trailer', 'estimate_notes', 'other' ) ), 'paperwork never acts' );
		$this->assertSame( '', ZML_See::would_offer( 'our_sign', array( 'sign' => 'off' ) ) );
	}

	public function test_the_names_looked_for(): void {
		$w = ZML_See::sanitize_words( "  Example   Co \r\nexample co\n<b>Example Works</b>\n\n" . str_repeat( 'x', 60 ) );
		$this->assertSame( array( 'Example Co', 'Example Works', str_repeat( 'x', 40 ) ), $w, 'one a line, each once in any case, no tags, 40 characters' );
		$this->assertCount( 20, ZML_See::sanitize_words( array_map( static function ( $i ) { return 'Name ' . $i; }, range( 1, 30 ) ) ) );
		$this->assertSame( array(), ZML_See::sanitize_words( array( array( 'x' ), 3, null ) ) );
		$this->assertSame( array( 'Example Co' ), ZML_See::sanitize_words( "Example\x07\x00Co\x7F" ), 'a control character is a space: a reader refuses a word that holds one' );
		$this->assertSame( array( 'Example Co' ), ZML_See::match_words( array( 'EXAMPLE  co', 'Example', 'Example Cost', 'Example Co', array( 'x' ) ), array( 'Example Co', 'Example Works' ) ), 'whole names only, as the list spells them' );
	}

	public function test_the_names_that_say_which_trailer(): void {
		$big = ZML_See::trailers()['big'];
		$box = ZML_See::trailers()['box'];
		$this->assertSame( array( 'Example Co', 'EXAMPLE-CO.' ), ZML_See::trailer_words( $big, array( 'Example Works', 'EXAMPLE-CO.' ) ), 'its own names, and the list\'s spelling of them' );
		$this->assertSame( array( 'Example Works', 'Example Co' ), ZML_See::trailer_words( $box, array( 'Example Works', 'Example Co' ) ), 'a trailer with none of its own is named by any of ours' );
		$this->assertSame( array(), ZML_See::trailer_words_missing( array( 'example co' ) ) );
		$this->assertSame( array( 'The big trailer' => array( 'Example Co' ) ), ZML_See::trailer_words_missing( array( 'Example Co Incorporated', 'Example' ) ), 'a longer line, or a part of one, does not stand in for it' );
	}

	public function test_a_jpeg_with_nothing_but_its_picture(): void {
		$seg   = static function ( int $code, string $data ) { return "\xFF" . chr( $code ) . pack( 'n', strlen( $data ) + 2 ) . $data; };
		$jfif  = $seg( 0xE0, "JFIF\0" );
		$adobe = $seg( 0xEE, 'Adobe' );
		$scan  = $seg( 0xDA, "\x01" ) . "\x10\xFF\0\x20\xFF\xD3\x30";
		$table = $seg( 0xC4, 'table' );
		$clean = "\xFF\xD8" . $jfif . $adobe . $table . $scan . $table . $scan . "\xFF\xD9";
		$dirty = "\xFF\xD8" . $jfif . $seg( 0xE1, "Exif\0\0GPS 45.5231" ) . $adobe . $seg( 0xED, 'IPTC' ) . $seg( 0xEF, 'x' ) . $seg( 0xFE, 'a comment' ) . "\xFF" . $table . $scan . $table . $seg( 0xE2, 'ICC' ) . $scan . "\xFF\xD9" . 'after the end 45.5231';
		$this->assertSame( $clean, ZML_See::strip_jpeg_meta( $dirty ), 'every scan and every table stays; everything about the photo goes' );
		$this->assertSame( $clean, ZML_See::strip_jpeg_meta( $clean ) );
		foreach ( array( 'not a jpeg', '', "\xFF\xD8", "\xFF\xD8\xFF\xE1\xFF", "\xFF\xD8\xFF\xE1\x00\x01", substr( $clean, 0, -2 ), "\xFF\xD8" . $jfif . 'x' ) as $bad ) {
			$this->assertSame( '', ZML_See::strip_jpeg_meta( $bad ), 'not a whole JPEG' );
		}
	}

	public function test_only_its_own_taker_hands_a_reading_on(): void {
		$row = static function ( array $x ) { return array_merge( array( 'user_id' => '7', 'acted' => '', 'state' => 'read', 'label' => 'our_sign', 'verdict' => '' ), $x ); };
		$may = static function ( array $x ) use ( $row ) { return ZML_See::may_ask_again( $row( $x ), 7, array( 'our_sign' ) ); };
		$this->assertTrue( $may( array() ) );
		foreach ( array( 'queued', 'waiting', 'dropped' ) as $s ) {
			$this->assertTrue( $may( array( 'state' => $s, 'label' => '' ) ), $s );
		}
		foreach ( array( array( 'user_id' => 8 ), array( 'acted' => 'logged' ), array( 'verdict' => 'wrong' ), array( 'label' => 'other' ), array( 'label' => 'our_trailer' ), array( 'state' => 'failed' ) ) as $x ) {
			$this->assertFalse( $may( $x ), json_encode( $x ) );
		}
		$this->assertTrue( $may( array( 'verdict' => 'right' ) ) );
	}
}
