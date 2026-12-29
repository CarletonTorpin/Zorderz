<?php
/**
 * The photo check (ZML_Provenance): is an added photo a real one? From the file's metadata only.
 *
 *   - clear evidence refuses an upload: a "made by a trained model" source type, a generator named in a tool field, a
 *     generator's own settings; an Ai EDIT of a real photo is a soft sign only;
 *   - a generator's name in a caption, a comment or the image data itself never counts;
 *   - the app's own camera leaves no EXIF: nothing missing there counts against a photo, only its own location fix does;
 *   - soft signs are recorded in plain words and refuse nothing until an administrator says so;
 *   - a screenshot or a graphic is kept and never proof; a file that cannot be read is never refused and never proof;
 *   - the log keeps no file name and no place.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once __DIR__ . '/support/media-3d-photos.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-provenance.php';

if ( ! class_exists( 'Media3d_Photos_DB' ) ) {
	/** The person's earlier photos: [ user id => [ meta_json, newest last ] ]. */
	final class Media3d_Photos_DB extends ZDZ_Test_Empty_DB {
		public $photos = array();
		public $reads  = 0;
		public function get_results( $sql, $out = null ) {
			$this->reads++;
			if ( ! preg_match( '/user_id = (\d+)/', $sql, $m ) ) {
				return array();
			}
			$rows = array();
			foreach ( array_reverse( $this->photos[ (int) $m[1] ] ?? array() ) as $meta ) {
				$rows[] = array( 'meta_json' => json_encode( $meta ) );
			}
			return $rows;
		}
	}
}

final class MediaPhotoCheckTest extends TestCase {

	private const NOW = '2027-03-10 18:00:00';

	/** A phone's photo of yesterday, with its place. */
	private const PHONE = array( 'make' => 'Apple', 'model' => 'iPhone 17', 'software' => '18.1', 'taken' => '2027:03:09 15:30:00', 'lat' => 10.25, 'lng' => 20.5, 'err' => 4.2 );

	private $db_before;
	private $filters_before;

	protected function setUp(): void {
		$this->db_before      = $GLOBALS['wpdb'] ?? null;
		$this->filters_before = $GLOBALS['zdz_test_filters'] ?? array();
		$GLOBALS['wpdb']      = new Media3d_Photos_DB();
		self::forget();
		ZML_Provenance::$now = ( new DateTimeImmutable( self::NOW, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']             = $this->db_before;
		$GLOBALS['zdz_test_filters'] = $this->filters_before;
		ZML_Provenance::$now         = null;
		self::forget();
		Media3d_Photo_Bytes::clean();
	}

	private static function forget(): void {
		foreach ( array( 'zdz_business_profile', 'zml_provenance_mode', 'zml_provenance_soft', 'zml_provenance_since', 'zml_provenance_log' ) as $k ) {
			unset( $GLOBALS['zdz_test_options'][ $k ] );
		}
		unset( $GLOBALS['zdz_test_filters']['zml_photo_check_limits'], $_SERVER['HTTP_CF_RAY'], $_SERVER['HTTP_CF_IPCOUNTRY'] );
		ZDZ_Business_Profile::flush();
		ZML_Provenance::forget();
	}

	private static function judge( string $bytes, string $ext = 'jpg', array $ctx = array() ): array {
		$mime = array( 'jpg' => 'image/jpeg', 'png' => 'image/png', 'heic' => 'image/heic' )[ $ext ];
		return ZML_Provenance::judge( Media3d_Photo_Bytes::file( $bytes, $ext ), $ctx + array( 'source' => 'upload', 'user_id' => 7, 'mime' => $mime ) );
	}

	private static function phone( array $changes = array(), string $more = '' ): string {
		return Media3d_Photo_Bytes::jpeg( Media3d_Photo_Bytes::exif( $changes + self::PHONE ) . $more );
	}

	private function needs_exif(): void {
		if ( ! function_exists( 'exif_read_data' ) ) {
			$this->markTestSkipped( 'PHP has no exif reader here.' );
		}
	}

	/* ── a real photo ── */

	public function test_a_phone_photo_with_its_date_and_place_is_a_photo(): void {
		$this->needs_exif();
		$v = self::judge( self::phone() );
		$this->assertSame( 'photo', $v['verdict'] );
		$this->assertSame( array(), $v['clear'] );
		$this->assertSame( array(), $v['soft'] );
		$this->assertSame( 'Apple iPhone 17', $v['device'] );
		$this->assertSame( 'upload', $v['source'] );
	}

	public function test_the_same_phone_has_the_same_name_from_a_jpeg_and_from_a_heic(): void {
		$this->needs_exif();
		$model = 'iPad (10th generation)';
		$jpeg  = self::judge( self::phone( array( 'model' => $model ) ) );
		$heic  = self::judge( Media3d_Photo_Bytes::heic( str_repeat( "\x9c", 99 ) . "\0Apple\0" . $model . "\0" ), 'heic' );
		$this->assertSame( 'Apple ' . $model, $jpeg['device'] );
		$this->assertSame( $jpeg['device'], $heic['device'] );
	}

	public function test_a_heic_with_the_date_and_place_the_page_read_is_a_photo(): void {
		$v = self::judge(
			Media3d_Photo_Bytes::heic( str_repeat( "\0", 200 ) . "Exif\0\0MM\0*Apple\0iPhone 17 Pro Max\0" . str_repeat( "\x11", 5000 ) ),
			'heic',
			array( 'time_source' => 'exif', 'captured_at' => '2027-03-09 15:30:00', 'gps_lat' => '10.25', 'gps_lng' => '20.5', 'geo_source' => 'exif' )
		);
		$this->assertSame( 'photo', $v['verdict'] );
		$this->assertSame( 'Apple iPhone 17 Pro Max', $v['device'] );
	}

	/* ── clear marks of Ai ── */

	public static function clear_marks(): array {
		$b    = 'Media3d_Photo_Bytes';
		$u    = "UNICODE\0" . mb_convert_encoding( 'a red house, Steps: 30, Sampler: DPM++ 2M, CFG scale: 7, Seed: 1', 'UTF-16BE', 'UTF-8' );
		$c    = "JP\0\x01\0\0\0\x01jumbc2pa claim_generator OpenAI-API/1.0 c2pa.actions c2pa.created";
		$made = 'Iptc4xmpExt:DigitalSourceType="http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia"';
		return array(
			'the source type of a trained model, even beside a phone\'s own details' => array( 'ai_source', self::phone( array(), $b::xmp( $made ) ), 'jpg' ),
			'fill bytes before a marker hide nothing'            => array( 'ai_source', $b::jpeg( "\xFF\xFF\xFF" . $b::xmp( $made ) ), 'jpg' ),
			'content credentials naming the maker'               => array( 'ai_made', self::phone( array(), $b::seg( 0xEB, $c ) ), 'jpg' ),
			'an XMP creator tool'                                => array( 'ai_made', $b::jpeg( $b::xmp( 'xmp:CreatorTool="Midjourney v6"' ) ), 'jpg' ),
			'an XMP creator tool, another'                       => array( 'ai_made', $b::jpeg( $b::xmp( 'xmp:CreatorTool="Stable Diffusion XL"' ) ), 'jpg' ),
			'an XMP creator tool, a phone\'s picture maker'      => array( 'ai_made', $b::jpeg( $b::xmp( 'xmp:CreatorTool="Image Playground"' ) ), 'jpg' ),
			'a compressed PNG software chunk'                    => array( 'ai_made', $b::png( $b::chunk( 'zTXt', "Software\0\0" . gzcompress( 'Midjourney v6' ) ) ), 'png' ),
			'a PNG settings block'                               => array( 'ai_settings', $b::png( $b::chunk( 'tEXt', "parameters\0a red house, Steps: 30, Sampler: DPM++ 2M, CFG scale: 7" ) ), 'png' ),
			'a node graph that never says which program made it' => array( 'ai_settings', $b::png( $b::chunk( 'tEXt', "prompt\0" . '{"3":{"inputs":{"seed":1},"class_type":"KSampler"}}' ) ), 'png' ),
			'settings in a JPEG comment field, as UTF-16'        => array( 'ai_settings', $b::jpeg( $b::exif( array( 'comment' => $u ) ) ), 'jpg' ),
		);
	}

	/** @dataProvider clear_marks */
	public function test_a_clear_mark_is_not_a_photo( string $code, string $bytes, string $ext ): void {
		$this->needs_exif();
		$v = self::judge( $bytes, $ext );
		$this->assertSame( 'not_a_photo', $v['verdict'] );
		$this->assertContains( $code, $v['clear'] );
		$this->assertNotSame( '', implode( '', $v['why'] ) );
		$this->assertTrue( ZML_Provenance::refuse_upload( $v ) );
	}

	public function test_a_generator_in_the_software_field_is_named_in_the_words(): void {
		$this->needs_exif();
		$v = self::judge( self::phone( array( 'software' => 'Adobe Firefly' ) ) );
		$this->assertSame( array( 'ai_made' ), $v['clear'] );
		$this->assertStringContainsString( 'Adobe Firefly', implode( ' ', $v['why'] ) );
		// A pattern that insists on valid UTF-8 fails without a word beside a byte that is none.
		$this->assertSame( 'not_a_photo', self::judge( self::phone( array( 'software' => "Midjourney \xFF 6" ) ) )['verdict'] );
	}

	public function test_an_ai_edit_of_a_real_photo_is_a_soft_sign_only(): void {
		$this->needs_exif();
		foreach ( array(
			'Iptc4xmpExt:DigitalSourceType="http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia"',
			'softwareAgent="Adobe Firefly" action="c2pa.edited"',
			'photoshop:Credit="Modified with Clean Up"',
		) as $mark ) {
			$v = self::judge( self::phone( array(), Media3d_Photo_Bytes::xmp( $mark ) ) );
			$this->assertSame( 'doubtful', $v['verdict'], $mark );
			$this->assertSame( array(), $v['clear'], $mark );
			$this->assertContains( 'ai_edited', $v['soft'], $mark );
		}
	}

	public function test_a_cameras_own_content_credentials_count_for_nothing_against_it(): void {
		$this->needs_exif();
		$v = self::judge( self::phone( array(), Media3d_Photo_Bytes::seg( 0xEB, "JP\0\x01\0\0\0\x01jumbc2pa claim_generator Some_Phone_Camera digitalsourcetype/digitalCapture" ) ) );
		$this->assertSame( 'photo', $v['verdict'] );
	}

	/* ── words in the wrong place never count ── */

	public function test_a_tool_named_in_free_text_is_never_clear(): void {
		$b = 'Media3d_Photo_Bytes';
		foreach ( array(
			$b::jpeg( $b::seg( 0xFE, 'Touched up with help from ChatGPT' ) ),
			$b::jpeg( $b::xmp( 'dc:description="My Midjourney mood board"' ) ),
		) as $i => $bytes ) {
			$this->assertSame( array(), self::judge( $bytes )['clear'], (string) $i );
		}
	}

	public function test_words_spelled_by_image_bytes_never_count(): void {
		$b = 'Media3d_Photo_Bytes';
		foreach ( array(
			'in a JPEG after its scan starts'   => array( $b::jpeg( '', 'OpenAI Midjourney stable diffusion trainedAlgorithmicMedia' ), 'jpg' ),
			'in a PNG\'s image chunk'           => array( $b::png( $b::chunk( 'IDAT', 'software: midjourney openai' ) ), 'png' ),
			'between other bytes in a HEIC'     => array( $b::heic( "\x8a\x03SdXl\x9f\xe1dall-e\x00\x91OpenAI\x02" . str_repeat( "\xc3\x11", 4000 ) ), 'heic' ),
			'in an EXIF block\'s own thumbnail' => array( $b::jpeg( $b::seg( 0xE1, "Exif\0\0" . str_repeat( "\x11", 300 ) . "\x00sdxl\x00\x93midjourney\x01" . str_repeat( "\x22", 300 ) ) ), 'jpg' ),
		) as $where => $f ) {
			$this->assertSame( array(), self::judge( $f[0], $f[1] )['clear'], $where );
		}
	}

	public function test_random_bytes_never_make_a_clear_mark(): void {
		for ( $i = 0; $i < 12; $i++ ) {
			$this->assertSame( array(), self::judge( Media3d_Photo_Bytes::heic( random_bytes( 1048576 ) ), 'heic' )['clear'] );
		}
	}

	/* ── the app's own camera ── */

	public function test_the_apps_camera_is_judged_by_its_own_location_fix(): void {
		$cam  = array( 'source' => 'camera', 'geo_source' => 'device_fallback', 'time_source' => 'device_clock', 'captured_at' => '2027-03-10 17:58:00' );
		$fix  = static function ( $m ) use ( $cam ) { return $cam + array( 'gps_lat' => '10.25', 'gps_lng' => '20.5', 'gps_accuracy' => $m ); };
		$file = Media3d_Photo_Bytes::jpeg();

		$v = self::judge( $file, 'jpg', $fix( '8' ) );
		$this->assertSame( array( 'photo', array(), 'camera' ), array( $v['verdict'], $v['soft'], $v['source'] ), 'no EXIF is normal there' );
		$this->assertSame( array( 'no_location' ), self::judge( $file, 'jpg', $cam )['soft'] );
		$rough = self::judge( $file, 'jpg', $fix( '250' ) );
		$this->assertSame( array( 'rough_location' ), $rough['soft'] );
		$this->assertStringContainsString( '250', $rough['why'][0] );
		$this->assertSame( 'photo', self::judge( Media3d_Photo_Bytes::png(), 'png', $fix( '8' ) )['verdict'], 'its own picture is never called a graphic' );
	}

	public function test_a_clear_mark_counts_from_the_camera_too(): void {
		$v = self::judge( Media3d_Photo_Bytes::jpeg( Media3d_Photo_Bytes::xmp( 'x="trainedAlgorithmicMedia"' ) ), 'jpg', array( 'source' => 'camera', 'gps_lat' => '10.25', 'gps_lng' => '20.5', 'gps_accuracy' => '5' ) );
		$this->assertSame( 'not_a_photo', $v['verdict'] );
	}

	/* ── soft signs ── */

	public function test_a_jpeg_with_nothing_in_it_has_soft_signs_only(): void {
		$v = self::judge( Media3d_Photo_Bytes::jpeg() );
		$this->assertSame( 'doubtful', $v['verdict'] );
		$this->assertSame( array( 'no_location', 'no_camera', 'no_date_taken' ), $v['soft'] );
		$this->assertFalse( ZML_Provenance::refuse_upload( $v ) );
	}

	public function test_dates_and_editing_apps(): void {
		$this->needs_exif();
		$old = self::judge( self::phone( array( 'taken' => '2027:02:05 12:00:00' ) ) );
		$this->assertSame( array( 'old_photo' ), $old['soft'] );
		$this->assertStringContainsString( '33 days', $old['why'][0] );
		$this->assertSame( array(), self::judge( self::phone( array( 'taken' => '2027:02:28 12:00:00' ) ) )['soft'], 'ten days is not old' );
		$this->assertSame( array( 'future_date' ), self::judge( self::phone( array( 'taken' => '2027:03:14 12:00:00' ) ) )['soft'] );
		$edited = self::judge( self::phone( array( 'software' => 'Adobe Photoshop 26.1' ) ) );
		$this->assertSame( array( 'edited' ), $edited['soft'] );
		$this->assertStringContainsString( 'Photoshop', $edited['why'][0] );
	}

	public function test_a_rough_location_and_the_two_measures_a_business_may_set(): void {
		$this->needs_exif();
		$rough = self::phone( array( 'err' => 180 ) );
		$old   = self::phone( array( 'taken' => '2027:02:05 12:00:00' ) );
		$this->assertSame( array( 'rough_location' ), self::judge( $rough )['soft'] );

		$GLOBALS['zdz_test_filters']['zml_photo_check_limits'] = static function ( $d ) { return array( 'rough_m' => 200, 'old_days' => 40 ) + $d; };
		$this->assertSame( array(), self::judge( $rough )['soft'] );
		$this->assertSame( array(), self::judge( $old )['soft'] );

		$GLOBALS['zdz_test_filters']['zml_photo_check_limits'] = static function () { return array( 'rough_m' => 0, 'old_days' => 'never' ); };
		$this->assertSame( array( 'rough_m' => 100, 'old_days' => 14 ), ZML_Provenance::limits(), 'nonsense changes nothing' );
	}

	public function test_an_upload_from_another_country_is_a_sign_only_when_both_countries_are_known(): void {
		$this->needs_exif();
		$photo = self::phone();
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'CA';
		$_SERVER['HTTP_CF_RAY']       = '8f0000000000aa-AAA';
		$this->assertSame( array(), self::judge( $photo )['soft'], 'a business that names no country has no "outside"' );

		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => 'United Kingdom' ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( 'outside_country' ), self::judge( $photo )['soft'] );

		unset( $_SERVER['HTTP_CF_RAY'] );
		$this->assertSame( array(), self::judge( $photo )['soft'], 'a country header with no ray id is a visitor\'s own claim' );

		$_SERVER['HTTP_CF_RAY'] = '8f0000000000aa-AAA';
		foreach ( array( 'GB', 'XX', 'T1', '' ) as $code ) {
			$_SERVER['HTTP_CF_IPCOUNTRY'] = $code;
			$this->assertSame( array(), self::judge( $photo )['soft'], 'header: ' . $code );
		}

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'CA';
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => 'Nowhere Land' ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array(), self::judge( $photo )['soft'], 'a country it does not know is never guessed' );
	}

	public function test_an_unusual_device_needs_three_known_photos_of_the_same_person(): void {
		$this->needs_exif();
		$other = self::phone( array( 'make' => 'examplephone', 'model' => 'EX-100' ) );
		$db    = $GLOBALS['wpdb'];
		$db->photos[7] = array(
			array( 'provenance' => array( 'device' => 'Apple iPhone 17' ) ),
			array( 'exif' => array( 'Make' => 'Apple', 'Model' => 'iPhone 17' ) ),
			array( 'exif' => 'broken' ),
		);
		$this->assertSame( array(), self::judge( $other )['soft'], 'two known photos are not enough' );

		ZML_Provenance::forget();
		$db->photos[7][] = array( 'provenance' => array( 'device' => 'Apple iPhone 17' ) );
		$v = self::judge( $other );
		$this->assertSame( array( 'unusual_device' ), $v['soft'] );
		$this->assertStringContainsString( 'examplephone EX-100', $v['why'][0] );
		$this->assertSame( array(), self::judge( self::phone() )['soft'], 'their usual phone' );
		$this->assertSame( array(), self::judge( $other, 'jpg', array( 'user_id' => 8 ) )['soft'], 'another person\'s photos are not theirs' );
	}

	public function test_arrays_where_words_belong_are_ignored(): void {
		$v = self::judge( Media3d_Photo_Bytes::jpeg(), 'jpg', array( 'gps_lat' => array( '1' ), 'gps_lng' => array( '2' ), 'gps_accuracy' => array( 3 ), 'filename' => array( 'x' ), 'captured_at' => array( 'y' ), 'time_source' => array( 'exif' ) ) );
		$this->assertContains( 'no_location', $v['soft'] );
	}

	/* ── screenshots and graphics ── */

	public function test_screenshots_and_graphics_are_images_kept_and_never_proof(): void {
		$this->needs_exif();
		$b = 'Media3d_Photo_Bytes';
		foreach ( array(
			array( 'screenshot', $b::jpeg( $b::exif( array( 'comment' => "ASCII\0\0\0Screenshot" ) ) ), 'jpg', array() ),
			array( 'screenshot', $b::png( $b::chunk( 'iTXt', "XML:com.adobe.xmp\0\0\0\0\0<exif:UserComment>Screenshot</exif:UserComment>" ) ), 'png', array() ),
			array( 'screenshot', $b::jpeg(), 'jpg', array( 'filename' => 'Screenshot 2027-03-09.jpg' ) ),
			array( 'graphic', $b::png(), 'png', array( 'filename' => 'door-hanger.png' ) ),
		) as $i => $c ) {
			$v = self::judge( $c[1], $c[2], $c[3] );
			$this->assertSame( array( 'image', array( $c[0] ) ), array( $v['verdict'], $v['soft'] ), (string) $i );
			$this->assertFalse( ZML_Provenance::refuse_upload( $v ) );
			$this->assertFalse( ZML_Provenance::as_proof( $v )['ok'] );
		}
	}

	/* ── files that cannot be read, and files built to hurt ── */

	public function test_an_unreadable_file_is_unchecked_never_refused_never_proof(): void {
		$v = ZML_Provenance::judge( '/nonexistent/photo.jpg', array( 'source' => 'camera', 'gps_lat' => '10.25', 'gps_lng' => '20.5', 'gps_accuracy' => '5' ) );
		$this->assertSame( 'unchecked', $v['verdict'] );
		$this->assertFalse( ZML_Provenance::refuse_upload( $v ) );
		$this->assertFalse( ZML_Provenance::as_proof( $v )['ok'] );
	}

	public function test_a_small_file_that_inflates_to_a_giant_one_stops_at_one_megabyte(): void {
		$z  = deflate_init( ZLIB_ENCODING_DEFLATE, array( 'level' => 9 ) );
		$mb = str_repeat( 'A', 1048576 );
		$s  = '';
		for ( $i = 0; $i < 40; $i++ ) {
			$s .= deflate_add( $z, $mb, ZLIB_NO_FLUSH );
		}
		$s .= deflate_add( $z, '', ZLIB_FINISH );
		$m  = ZML_Provenance::read( Media3d_Photo_Bytes::file( Media3d_Photo_Bytes::png( Media3d_Photo_Bytes::chunk( 'zTXt', "Comment\0\0" . $s ) ), 'png' ), 'image/png' );
		$this->assertTrue( $m['read'] );
		$this->assertLessThan( ZML_Provenance::INFLATE_MAX + 200, strlen( $m['fields'] ) );
	}

	public function test_broken_lengths_end_the_reading_without_a_word(): void {
		foreach ( array( "\xFF\xD8", "\xFF\xD8\xFF", "\xFF\xD8\xFF\xE1\x00", "\xFF\xD8\xFF\xE1\x00\x00", "\xFF\xD8\xFF\xE1\xFF\xFFabc", "\xFF\xD8garbage" ) as $bytes ) {
			$this->assertSame( array(), self::judge( $bytes )['clear'] );
		}
		foreach ( array( "\x89PNG\r\n\x1a\n", "\x89PNG\r\n\x1a\n\x00\x00", "\x89PNG\r\n\x1a\n\xFF\xFF\xFF\xFFtEXtabc" ) as $bytes ) {
			$this->assertSame( array(), self::judge( $bytes, 'png' )['clear'] );
		}
	}

	/* ── what a verdict means ── */

	public function test_recording_only_refuses_nothing(): void {
		$v = array( 'verdict' => 'not_a_photo', 'why' => array( 'The file says it was made by an Ai model.' ) );
		$this->assertTrue( ZML_Provenance::refuse_upload( $v ) );
		$this->assertStringStartsWith( 'This doesn\'t look like a real photo', ZML_Provenance::refusal_words( $v ) );
		$GLOBALS['zdz_test_options']['zml_provenance_mode'] = 'record';
		$this->assertFalse( ZML_Provenance::refuse_upload( $v ) );
		$this->assertFalse( ZML_Provenance::as_proof( $v )['ok'], 'recorded, and still never proof' );
		$GLOBALS['zdz_test_options']['zml_provenance_mode'] = 'anything else';
		$this->assertTrue( ZML_Provenance::refuse_upload( $v ) );
	}

	public function test_what_may_be_proof(): void {
		$ok = static function ( $v ) { return ZML_Provenance::filter_proof( null, $v )['ok']; };
		$this->assertTrue( $ok( array( 'verdict' => 'photo' ) ) );
		$this->assertTrue( $ok( array( 'verdict' => 'doubtful' ) ) );
		foreach ( array( array(), null, 'photo', array( 'verdict' => '' ), array( 'verdict' => 'fine' ), array( 'verdict' => 'image' ), array( 'verdict' => 'unchecked' ), array( 'verdict' => 'not_a_photo' ) ) as $v ) {
			$this->assertFalse( $ok( $v ), json_encode( $v ) );
		}
		$GLOBALS['zdz_test_options']['zml_provenance_soft'] = 'proof';
		$this->assertTrue( $ok( array( 'verdict' => 'photo' ) ) );
		$r = ZML_Provenance::as_proof( array( 'verdict' => 'doubtful', 'why' => array( 'No location in the photo.' ) ) );
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'No location', $r['why'] );
	}

	public function test_an_identity_pack_sets_the_two_choices_and_nothing_else(): void {
		$plan = ZML_Provenance::plan( array( 'media.photo_check.clear_evidence' => 'record', 'media.photo_check.soft_signs' => 'refuse_as_proof' ) );
		$this->assertSame( array(), $plan['refused'] );
		$this->assertSame( array( 'zml_provenance_mode' => 'record', 'zml_provenance_soft' => 'proof' ), array_column( $plan['writes'], 'value', 'option' ) );
		foreach ( array( 'off', 'reject', true, array( 'record' ) ) as $bad ) {
			$plan = ZML_Provenance::plan( array( 'media.photo_check.clear_evidence' => $bad ) );
			$this->assertSame( array(), $plan['writes'], json_encode( $bad ) );
			$this->assertSame( 'media.photo_check.clear_evidence', $plan['refused'][0]['path'] );
		}
		$c = ZML_Provenance::pack_consumer( array() );
		$this->assertSame( array( 'rules' => array( 'media.photo_check.clear_evidence', 'media.photo_check.soft_signs' ) ), $c['media-photo-check']['paths'] );
	}

	/* ── the log and the report ── */

	public function test_the_log_keeps_no_file_name_and_no_place_and_stops_at_five_hundred(): void {
		$file = Media3d_Photo_Bytes::file( Media3d_Photo_Bytes::jpeg() );
		$v    = ZML_Provenance::filter_judge( null, $file, array( 'user_id' => 7, 'app' => 'zdz-media', 'filename' => 'back-yard-gate.jpg', 'gps_lat' => '10.2512', 'gps_lng' => '20.5033' ) );
		$this->assertSame( array( 'no_camera', 'no_date_taken' ), $v['soft'] );
		$log = $GLOBALS['zdz_test_options']['zml_provenance_log'];
		$this->assertSame( array( 7, 'zdz-media', 'upload', 'doubtful', array( 'no_camera', 'no_date_taken' ), 0 ), array( $log[0]['u'], $log[0]['a'], $log[0]['s'], $log[0]['v'], $log[0]['r'], $log[0]['m'] ) );
		$text = json_encode( $log );
		foreach ( array( 'gate', '10.25', '20.50' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text );
		}
		$GLOBALS['zdz_test_options']['zml_provenance_log'] = array_fill( 0, 500, $log[0] );
		ZML_Provenance::filter_judge( null, $file, array( 'user_id' => 9 ) );
		$log = $GLOBALS['zdz_test_options']['zml_provenance_log'];
		$this->assertCount( 500, $log );
		$this->assertSame( 9, $log[499]['u'] );
	}

	public function test_the_report_counts_the_last_days_and_lists_the_newest_doubtful_first(): void {
		$row = static function ( $days, $verdict, $reasons, $u ) {
			return array( 't' => gmdate( 'Y-m-d H:i:s', time() - $days * 86400 ), 'u' => $u, 'a' => 'zdz-camera', 's' => 'camera', 'v' => $verdict, 'r' => $reasons, 'm' => 1 );
		};
		$GLOBALS['zdz_test_options']['zml_provenance_log'] = array(
			$row( 30, 'not_a_photo', array( 'ai_source' ), 1 ),
			$row( 3, 'photo', array(), 2 ),
			$row( 2, 'doubtful', array( 'no_location' ), 3 ),
			$row( 1, 'not_a_photo', array( 'ai_made' ), 4 ),
			'not a row',
		);
		$r = ZML_Provenance::report( 7 );
		$this->assertSame( 3, $r['total'] );
		$this->assertSame( array( 'photo' => 1, 'doubtful' => 1, 'not_a_photo' => 1 ), $r['verdicts'] );
		$this->assertSame( array( 'no_location' => 1, 'ai_made' => 1 ), $r['reasons'] );
		$this->assertSame( array( 4, 3 ), array_column( $r['recent'], 'u' ) );
	}

	public function test_every_reason_has_words_that_read_well_with_nothing_filled_in(): void {
		foreach ( array_keys( ZML_Provenance::words() ) as $code ) {
			$w = ZML_Provenance::plain_words( $code );
			$this->assertNotSame( $code, $w );
			$this->assertStringNotContainsString( '%', $w );
			$this->assertDoesNotMatchRegularExpression( '/\(\s*\)|\s\s|[\x{2013}\x{2014}]/u', $w );
		}
	}
}
