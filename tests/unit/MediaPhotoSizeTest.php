<?php
/**
 * The size of a product in a photo (ZML_Photo_Size): how one is read, kept, shown and tagged, in inches, centimeters, and
 * millimeters; the sizes a pack offers; the one the reader says in its version tag; and what a draft and a label say of it.
 *
 * Labels and lists against a database: test-media-photo-sizes.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-see.php';

final class MediaPhotoSizeTest extends TestCase {

	private const CATALOG = <<<'YAML'
photo_look:
  label: Planters
  tag: planter
  none: No planter
  size_range: [3, 80]
  kinds:
    - {key: porch, label: Porch planter, sizes: ["12 x 36", 15x30, {size: "18 round", spaces: 5, often: 9}], usual_size: no}
    - {key: step, label: Step planter, sizes: ["20 x 10", 30x10]}
    - {key: top_rail, label: Railing planter, sizes: 40 x 9 5/8}
    - {key: other, label: Another planter}
  questions:
    - {key: filled, label: Filled, options: [{key: yes, label: Filled, draft: looks filled, tag: filled}, {key: no, label: Empty, tag: empty}]}
  measure: {part: slat}
YAML;

	private const DRAFT = array( 'main_kind' => 'porch', 'kinds_seen' => array( 'porch' ), 'count' => 1, 'filled' => 'yes' );

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		ZDZ_Business_Profile::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Business_Profile::flush();
	}

	private static function business( array $locale ): void {
		update_option( 'zdz_business_profile', array( 'locale' => $locale ) );
		ZDZ_Business_Profile::flush();
	}

	private static function look( array $more = array(), ?array &$bad = null ): array {
		$bad = array();
		return ZML_Photo_Look_Pack::clean( array_merge( ZDZ_Identity_Pack::parse_yaml( self::CATALOG )['photo_look'], $more ), $bad );
	}

	// ------------------------------------------------------------------ reading one

	/** @dataProvider written */
	public function test_a_size_is_read_as_people_write_it( string $unit, bool $comma, string $typed, ?string $kept ): void {
		self::business( array( 'number_format' => $comma ? '1.234,56' : '1,234.56' ) );
		$this->assertSame( $kept, ZML_Photo_Size::read( $typed, array( 'size_unit' => $unit ) ) );
	}

	/** The table that the Charts hub's reader of the same block is held to as well. */
	public static function written(): array {
		$out = array();
		foreach ( json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/photo-sizes.json' ), true )['sizes'] as $r ) {
			$out[ $r['unit'] . ( empty( $r['comma'] ) ? '' : ', a decimal comma' ) . ': ' . $r['typed'] ] = array( $r['unit'], ! empty( $r['comma'] ), $r['typed'], $r['kept'] );
		}
		return $out;
	}

	public function test_what_no_table_can_hold_is_no_size(): void {
		$in = array( 'size_unit' => 'in' );
		foreach ( array( "10 x \xE9", '<b>10 x 20</b>', '10 x 20 on the porch', str_repeat( ' ', 60 ) . '10 x 20', '15241 x 600 mm' ) as $v ) {
			$this->assertNull( ZML_Photo_Size::read( $v, $in ), (string) json_encode( $v, JSON_INVALID_UTF8_SUBSTITUTE ) );
		}
	}

	public function test_a_unit_may_be_written_as_the_screen_names_it(): void {
		foreach ( array( 'in' => '10x20in', 'cm' => '10x20cm', 'mm' => '10x20mm' ) as $unit => $kept ) {
			$look = array( 'size_unit' => $unit );
			$this->assertSame( $kept, ZML_Photo_Size::read( '10 x 20 ' . ZML_Photo_Size::unit_words( $look ), $look ) );
		}
	}

	public function test_what_is_no_text_is_no_size(): void {
		foreach ( array( null, 10, 1.5, true, array( '10 x 20' ) ) as $v ) {
			$this->assertNull( ZML_Photo_Size::read( $v, array() ), json_encode( $v ) );
		}
	}

	public function test_a_number_without_a_unit_is_in_the_business_s(): void {
		self::business( array( 'units' => 'metric' ) );
		$this->assertSame( array( '35x60cm', '25.4x50.8cm', '35x60cm', '60cm round' ), array_map( static function ( $v ) { return ZML_Photo_Size::read( $v, array() ); }, array( '35 x 60', '10 x 20 in', '350 x 600 mm', '60 round' ) ) );
		$mm = array( 'size_unit' => 'mm' );
		$this->assertSame( array( '350x600mm', '350x600mm', '254x508mm', '1200x600mm' ), array_map( static function ( $v ) use ( $mm ) { return ZML_Photo_Size::read( $v, $mm ); }, array( '350 x 600', '35 x 60 cm', '10" x 20"', '1200 x 600' ) ), 'the pack says it measures in millimeters' );
		self::business( array( 'units' => 'us' ) );
		$this->assertSame( '35x60in', ZML_Photo_Size::read( '35 x 60', array() ) );
		$this->assertSame( '35x60cm', ZML_Photo_Size::read( '35 x 60', array( 'size_unit' => 'cm' ) ), "the look's own unit counts before the profile's" );
	}

	public function test_no_size_is_longer_than_50_feet_and_a_business_may_say_less(): void {
		$this->assertSame( '600x600in', ZML_Photo_Size::read( '600 x 600', array( 'size_unit' => 'in' ) ) );
		$this->assertNull( ZML_Photo_Size::read( '15241 x 600', array( 'size_unit' => 'mm' ) ) );
		$look = self::look();
		$this->assertSame( array( '3x80in', null, null, null ), array_map( static function ( $v ) use ( $look ) { return ZML_Photo_Size::read( $v, $look ); }, array( '3 x 80', '2.99 x 80', '3 x 80.5', '81 round' ) ) );
	}

	/** @dataProvider ways_of_measuring */
	public function test_what_is_kept_is_read_again_as_the_same_size( array $locale, array $look ): void {
		self::business( $locale );
		foreach ( array( '10 x 20', '30.5 x 15.25', '60 round', '35.5 x 60 cm', '350 x 600 mm', '12 1/2 x 3 3/4 in' ) as $typed ) {
			$kept = ZML_Photo_Size::read( $typed, $look );
			$this->assertNotEmpty( $kept );
			$this->assertSame( array( $kept, $kept, $kept ), array( ZML_Photo_Size::read( $kept, $look ), ZML_Photo_Size::read( ZML_Photo_Size::typed( $kept, $look ), $look ), ZML_Photo_Size::read( ZML_Photo_Size::words( $kept, $look ), $look ) ), "$typed: as it is kept, as it stands in the box, as it is shown" );
		}
	}

	public static function ways_of_measuring(): array {
		return array(
			'inches'                                     => array( array( 'units' => 'us' ), array() ),
			'centimeters and a decimal comma'            => array( array( 'units' => 'metric', 'number_format' => '1.234,56' ), array( 'round_words' => array( 'rund', 'Durchmesser' ) ) ),
			'millimeters'                                => array( array( 'units' => 'metric' ), array( 'size_unit' => 'mm' ) ),
		);
	}

	public function test_a_size_that_was_kept_means_the_same_after_the_unit_changed(): void {
		self::business( array( 'units' => 'metric', 'number_format' => '1.234,56' ) );
		$this->assertSame( array( '10 x 20 in', '10 x 20 in', '25.4x50.8cm' ), array( ZML_Photo_Size::words( '10x20in', array() ), ZML_Photo_Size::typed( '10x20in', array() ), ZML_Photo_Size::read( '10x20in', array() ) ), 'shown as it was said, and turned when it is saved again' );
	}

	public function test_in_words_in_the_box_and_as_a_tag(): void {
		$all = static function ( string $kept, array $look ) { return array( ZML_Photo_Size::words( $kept, $look ), ZML_Photo_Size::typed( $kept, $look ), ZML_Photo_Size::tag( $kept, $look ) ); };
		$this->assertSame( array( '10 x 20 in', '10 x 20', '10x20' ), $all( '10x20in', array() ) );
		$this->assertSame( array( '15.5 x 30 in', '15.5 x 30', '15-5x30' ), $all( '15.5x30in', array() ) );
		$this->assertSame( array( '18 in round', '18 round', '18-round' ), $all( '18in round', array() ) );
		self::business( array( 'units' => 'metric', 'number_format' => '1.234,56' ) );
		$this->assertSame( array( '35,5 x 60 cm', '35,5 x 60', '35-5x60cm' ), $all( '35.5x60cm', array() ) );
		$this->assertSame( array( '60 cm rund', '60 rund', '60cm-rund' ), $all( '60cm round', array( 'round_words' => array( 'rund' ) ) ) );
		$this->assertSame( '60cm-round', $all( '60cm round', array( 'round_words' => array( 'für runde' ) ) )[2], 'a word that makes no tag' );
		foreach ( array( '', '10x20', '10in', '10x20in round', 'x20in', '10x20 in', '<b>' ) as $none ) {
			$this->assertSame( array( '', '', '' ), $all( $none, array() ), $none . ': not a size that was kept' );
		}
	}

	// ------------------------------------------------------------------ the pack

	public function test_a_pack_offers_sizes_for_its_kinds(): void {
		$look = self::look( array(), $bad );
		$this->assertSame( array(), $bad );
		$this->assertSame( array( array( '12x36in', '15x30in', '18in round' ), array( '20x10in', '30x10in' ), array( '40x9.63in' ), null ), array_map( static function ( $k ) { return $k['sizes'] ?? null; }, $look['kinds'] ) );
		$this->assertSame( array( '', '20x10in', '40x9.63in', '', '' ), array_map( static function ( $k ) use ( $look ) { return ZML_Photo_Size::usual( $k, $look ); }, array( 'porch', 'step', 'top_rail', 'other', 'gone' ) ), 'the first one, unless the kind comes in too many' );
		$this->assertSame( array( '3in', '80in' ), $look['size_range'] );
		$this->assertSame( $look, ZML_Photo_Look_Pack::clean( $look ), 'what is kept is read again as it is' );
		$this->assertCount( 6, ZML_Photo_Size::offered( $look ) );
	}

	public function test_a_business_without_sizes_has_the_look_it_had(): void {
		$look = ZML_Photo_Look_Pack::clean( array( 'kinds' => array( array( 'key' => 'porch', 'sizes' => array() ) ) ) );
		$this->assertSame( array( 'key' => 'porch', 'label' => 'Porch', 'look' => '' ), $look['kinds'][0] );
		$this->assertSame( array( 'trailers', 'words', 'label', 'tag', 'none', 'about', 'kinds', 'questions' ), array_keys( $look ) );
		$this->assertFalse( ZML_Photo_Size::on( $look ) );
		$this->assertArrayNotHasKey( 'size', ZML_Product_Look::label_from( array( 'main_kind' => 'porch', 'count' => 1 ), $look ) );
	}

	public function test_a_size_that_cannot_be_used_is_left_out_and_named(): void {
		$look = self::look( array( 'kinds' => array( array( 'key' => 'porch', 'sizes' => array( '12 x 36', 'large', '12x36', 61, array( 'spaces' => 5 ), '70 x 90' ) ) ), 'size_unit' => 'feet', 'size_range' => array( 80, 3 ) ), $bad );
		$this->assertSame( array( 'photo_look.size_unit', 'photo_look.size_range', 'photo_look.kinds #1.sizes', 'photo_look.kinds #1.sizes', 'photo_look.kinds #1.sizes' ), array_column( $bad, 'path' ) );
		$this->assertSame( '"large": A size is width x height in inches, like 10 x 20, or one measure and a word, like 18 round.', $bad[2]['why'] );
		$this->assertSame( array( '12x36in', '70x90in' ), $look['kinds'][0]['sizes'], 'each once, and the rest stands' );
		$this->assertArrayNotHasKey( 'size_range', $look );
		$this->assertStringEndsWith( 'like 18 round. No side is under 3 or over 80.', ZML_Photo_Size::say( self::look() ), 'where the business says how small and how large' );
		foreach ( array( 'five', array( 2 ), array( 2, 'x' ), array( 0, 60 ), array( 5, 5 ) ) as $range ) {
			$this->assertArrayNotHasKey( 'size_range', self::look( array( 'size_range' => $range ), $bad ), json_encode( $range ) );
			$this->assertContains( 'photo_look.size_range', array_column( $bad, 'path' ) );
		}
		$many = array_map( static function ( $i ) { return $i . ' x 10'; }, range( 2, 30 ) );
		$this->assertCount( 20, self::look( array( 'kinds' => array( array( 'key' => 'porch', 'sizes' => $many ) ) ) )['kinds'][0]['sizes'] );
	}

	public function test_a_metric_business_offers_sizes_in_its_unit(): void {
		self::business( array( 'units' => 'metric', 'number_format' => '1.234,56' ) );
		$look = ZML_Photo_Look_Pack::clean( array( 'size_range' => array( '50 mm', 200 ), 'round_words' => array( 'rund' ), 'kinds' => array( array( 'key' => 'porch', 'sizes' => array( '35,5 x 60', '60 rund', '10 x 20 in' ) ) ) ) );
		$this->assertSame( array( '35.5x60cm', '60cm round', '25.4x50.8cm' ), $look['kinds'][0]['sizes'] );
		$this->assertSame( array( '5cm', '200cm' ), $look['size_range'] );
		$this->assertSame( 'A size is width x height in centimeters, like 35,5 x 60, or one measure and a word, like 60 rund. No side is under 5 or over 200.', ZML_Photo_Size::say( $look ) );
	}

	public function test_the_look_in_use_follows_the_business_s_unit(): void {
		update_option( 'zml_photo_look', array( 'kinds' => array( array( 'key' => 'porch', 'sizes' => array( '35 x 60' ) ) ) ) );
		self::business( array( 'units' => 'us' ) );
		$this->assertSame( array( '35x60in' ), ZML_Product_Look::look()['kinds'][0]['sizes'] );
		self::business( array( 'units' => 'metric' ) );
		$this->assertSame( array( '35x60cm' ), ZML_Product_Look::look()['kinds'][0]['sizes'] );
		$this->assertSame( '35x60cm', ZML_Photo_Size::measured( 'look1+768+aa+s35x60', ZML_Product_Look::look() ), 'the reader has the same block, and says its sizes in the same unit' );
		update_option( 'zml_photo_look', array( 'kinds' => array( array( 'key' => 'porch' ) ) ) );
		update_option( 'zml_photo_names', array( 'until' => '2026-06-30 23:59:59', 'photos' => array( '{"main_kind":"porch","size":"35x60cm"}' => '6f1ed002ab55' ) ) );
		$this->assertSame( '35x60cm', ZML_Photo_Names::kept()['names']['6f1ed002ab55']['size'] );
		self::business( array( 'units' => 'us' ) );
		$this->assertSame( '13.78x23.62in', ZML_Photo_Names::kept()['names']['6f1ed002ab55']['size'] );
	}

	// ------------------------------------------------------------------ what the reader says

	/** @dataProvider tags_of_readers */
	public function test_the_size_in_a_reader_s_version( string $ver, string $size ): void {
		$this->assertSame( $size, ZML_Photo_Size::measured( ZML_See::tag( $ver ), self::look() ) );
	}

	public static function tags_of_readers(): array {
		return array(
			'measured'                              => array( 'look1+768+1a2b3c4d+ex4+m3f9a1c+u2+s10x20', '10x20in' ),
			'half an inch'                          => array( 'look1+768+1a2b3c4d+s40x9.625', '40x9.63in' ),
			'it names its unit'                     => array( 'look1+768+1a2b3c4d+s35x60cm', '13.78x23.62in' ),
			'an older reader'                       => array( 'look1+768+1a2b3c4d+ex4', '' ),
			'none'                                  => array( '', '' ),
			'parts nobody knows, before and after'  => array( 'look9+q7+zz.1+s10x20+later', '10x20in' ),
			'a word that begins like one'           => array( 'look1+small+s10', '' ),
			'half of one'                           => array( 'look1+s10x', '' ),
			'more than a size'                      => array( 'look1+s10x20x3', '' ),
			'a size without its plus'               => array( 'look1+768s10x20', '' ),
			'none that the business can have'       => array( 'look1+s10x99', '' ),
			'cut short: 10 x 20 became 10 x 2'      => array( 'look1+768+' . str_repeat( 'a', 48 ) . '+s10x20', '' ),
		);
	}

	public function test_about_what_was_measured_and_usually_what_its_kind_has(): void {
		$look = self::look();
		$of   = static function ( string $kind, string $ver ) use ( $look ) { return array_values( ZML_Photo_Size::of_draft( array( 'main_kind' => $kind ) + self::DRAFT, $ver, $look ) ); };
		$this->assertSame( array( '10x20in', 'photo' ), $of( 'porch', 'look1+s10x20' ) );
		$this->assertSame( array( '10x20in', 'photo' ), $of( 'step', 'look1+s10x20' ), 'what was measured counts before the usual one' );
		$this->assertSame( array( '20x10in', 'usual' ), $of( 'step', 'look1' ) );
		$this->assertSame( array( '', '' ), $of( 'porch', 'look1' ), 'its sizes differ too much' );
		$this->assertSame( array( '', '' ), $of( 'other', 'look1' ), 'none is offered' );
		foreach ( array( 'none', 'not_sure', 'gone' ) as $k ) {
			$this->assertSame( array( '', '' ), $of( $k, 'look1+s10x20' ), $k );
		}
		$this->assertSame( array( 'size' => '', 'how' => '' ), ZML_Photo_Size::of_draft( null, 'look1+s10x20', $look ) );
		$this->assertSame( 'Porch planter x1, about 10 x 20 in · looks filled?', ZML_Product_Look::draft_words( self::DRAFT, $look, 'look1+s10x20' ) );
		$this->assertSame( 'Step planter x1, usually 20 x 10 in · looks filled?', ZML_Product_Look::draft_words( array( 'main_kind' => 'step', 'kinds_seen' => array() ) + self::DRAFT, $look, 'look1' ) );
		$this->assertSame( 'Porch planter x1 · looks filled?', ZML_Product_Look::draft_words( self::DRAFT, $look ) );
	}

	public function test_right_keeps_a_measured_size_and_never_a_usual_one(): void {
		$look = self::look();
		$this->assertSame( '10x20in', ZML_Product_Look::label_of_draft( self::DRAFT, $look, 'look1+s10x20' )['size'] );
		$this->assertArrayNotHasKey( 'size', ZML_Product_Look::label_of_draft( array( 'main_kind' => 'step', 'kinds_seen' => array() ) + self::DRAFT, $look, 'look1' ) );
		$this->assertArrayNotHasKey( 'size', ZML_Product_Look::label_of_draft( array( 'main_kind' => 'none', 'kinds_seen' => array() ) + self::DRAFT, $look, 'look1+s10x20' ), 'none in the photo has no size' );
	}

	public function test_which_words_a_draft_was_asked_with(): void {
		foreach ( array(
			'look1+768+aa'                  => 'look1+768+aa',
			'look1+768+aa+ex4+s10x20'       => 'look1+768+aa+ex4',
			'look1+768+aa+ex4+m3f+u2+s1.5x2' => 'look1+768+aa+ex4+m3f',
			'look1+768+aa+u3'               => 'look1+768+aa',
			'look1+768+aa+s35x60cm+later'   => 'look1+768+aa+later',
			'look1+768+u7+small'            => 'look1+768+u7+small',
		) as $ver => $words ) {
			$this->assertSame( $words, ZML_Product_Look::words_ver( $ver ), $ver );
		}
	}

	// ------------------------------------------------------------------ a label

	public function test_a_label_has_the_size_a_person_typed(): void {
		$look = self::look();
		$of   = static function ( $size, string $kind = 'porch' ) use ( $look ) { return ZML_Product_Look::label_from( array( 'main_kind' => $kind, 'count' => '1', 'answers' => array( 'filled' => 'yes' ), 'size' => $size ), $look ); };
		$this->assertSame( array( 'main_kind' => 'porch', 'count' => 1, 'answers' => array( 'filled' => 'yes' ), 'kinds_also' => array(), 'size' => '9.63x40in' ), $of( '9 5/8 x 40' ), 'also one that is not offered' );
		$this->assertArrayNotHasKey( 'size', $of( ' ' ) );
		foreach ( array( 'large', '10', '10 x 99', array( '10 x 20' ), 10, null ) as $bad ) {
			null === $bad ? $this->assertNotNull( $of( $bad ) ) : $this->assertNull( $of( $bad ), json_encode( $bad ) );
		}
		$this->assertArrayNotHasKey( 'size', $of( '10 x 20', 'none' ) );
		$this->assertSame( array( 'planter', 'planter-porch', 'planter-filled', 'planter-9-63x40' ), ZML_Product_Look::tags_for( $of( '9 5/8 x 40' ), $look ) );
		$this->assertSame( 'Porch planter x1, 9.63 x 40 in · Filled', ZML_Product_Look::label_words( $of( '9 5/8 x 40' ), $look ) );
		$this->assertSame( 'Planters: Porch planter, 18 in round', ZML_Product_Look::seen( 'other', null, json_encode( $of( '18 round' ) ), $look ) );
	}

	public function test_only_a_list_s_name_says_the_usual_size(): void {
		$look = self::look();
		$l    = array( 'main_kind' => 'step', 'count' => 0, 'answers' => array( 'filled' => 'yes' ) );
		$this->assertSame( 'Step planter, usually 20 x 10 in · Filled', ZML_Product_Look::label_words( $l + array( 'how' => 'list' ), $look ) );
		$this->assertSame( 'Step planter, 30 x 10 in · Filled', ZML_Product_Look::label_words( $l + array( 'how' => 'list', 'size' => '30x10in' ), $look ) );
		$this->assertSame( 'Step planter · Filled', ZML_Product_Look::label_words( $l + array( 'how' => 'changed' ), $look ), 'a person who left it out meant to' );
	}

	// ------------------------------------------------------------------ a list

	public function test_a_list_may_say_a_size_and_may_take_a_name_off(): void {
		$look = self::look();
		$csv  = ZML_Photo_Names::from_csv( "photo,kind,size,place\n2026/03/a.jpg,porch,10 x 20,7\n2026/03/b.jpg,step,,7\n2026/03/c.jpg,off,,\n2026/03/d.jpg,step,huge,\n", '2026-06-30', $look );
		$this->assertSame( array( '10x20in', '', '' ), array_map( static function ( $j ) { return json_decode( $j, true )['size'] ?? ''; }, array_keys( $csv['list']['photos'] ) ) );
		$this->assertSame( '{"off":true}', array_keys( $csv['list']['photos'] )[2] );
		$this->assertSame( array( array( 'Line 5', '"huge": ' . ZML_Photo_Size::say( $look ) ) ), $csv['bad'] );
		$pack = ZML_Photo_Names::from_pack( array( 'until' => '2026-06-30', 'list' => array( array( 'kind' => 'porch', 'size' => '10x20', 'photos' => array( '2026/03/a.jpg' ) ), array( 'kind' => 'off', 'photos' => array( '2026/03/c.jpg' ) ) ) ), $look );
		$this->assertSame( array( array_keys( $csv['list']['photos'] )[0], '{"off":true}' ), array_keys( $pack['photos'] ) );
	}

	public function test_a_business_s_own_words_come_first(): void {
		$own = ZML_Photo_Look_Pack::clean( array( 'kinds' => array( array( 'key' => 'off', 'label' => 'Off the wall' ) ), 'questions' => array( array( 'key' => 'how_big', 'label' => 'Size', 'options' => array( array( 'key' => 'big' ) ) ) ) ) );
		$got = ZML_Photo_Names::from_csv( "photo,kind,size\n2026/03/a.jpg,off,big\n", '2026-06-30', $own );
		$this->assertSame( array( '{"main_kind":"off","answers":{"how_big":"big"}}' ), array_keys( $got['list']['photos'] ), 'a kind of the name "off", and a question of the name "Size"' );
	}
}
