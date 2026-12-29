<?php
/**
 * The media door: clips in stretches, covers, and the sharp small picture.
 *
 *   - ZDZ_File_Stream::answer(): 206 with the right stretch, 416 past the end, the whole file for anything else.
 *   - The door itself, on PHP's own web server: the bytes and headers of each, HEAD, that a refused person gets no
 *     stretch either, that the tile of a clip is its cover or a drawn sign and never the clip, and which copy of a photo
 *     a sharp screen gets.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-view-served.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-file-stream.php';

final class ThemeMediaServeTest extends TestCase {

	const TOKEN = '0123456789abcdef0123456789abcdef';

	/** @var ZDZ_Test_Kpv_Server|null */
	private static $server = null;
	private static $dir    = '';
	private static $clip   = '';

	public static function tearDownAfterClass(): void {
		if ( self::$server ) {
			self::$server->stop();
			self::$server = null;
		}
		if ( '' !== self::$dir ) {
			ZDZ_Test_Kpv_Server::remove_tree( self::$dir );
			self::$dir = '';
		}
		putenv( 'ZDZ_SERVE_DIR' );
	}

	/* ── what to answer ───────────────────────────────────────────────────── */

	/** @dataProvider ranges */
	public function test_which_stretch_is_answered( string $range, int $status, int $start, int $length, string $content_range ): void {
		$this->assertSame(
			array( 'status' => $status, 'start' => $start, 'length' => $length, 'content_range' => $content_range ),
			ZDZ_File_Stream::answer( 1000, $range )
		);
	}

	public static function ranges(): array {
		return array(
			'nothing asked'            => array( '', 200, 0, 1000, '' ),
			'the first two bytes'      => array( 'bytes=0-1', 206, 0, 2, 'bytes 0-1/1000' ),
			'one byte'                 => array( 'bytes=999-999', 206, 999, 1, 'bytes 999-999/1000' ),
			'a middle stretch'         => array( 'bytes=200-299', 206, 200, 100, 'bytes 200-299/1000' ),
			'from here to the end'     => array( 'bytes=900-', 206, 900, 100, 'bytes 900-999/1000' ),
			'the last bytes'           => array( 'bytes=-10', 206, 990, 10, 'bytes 990-999/1000' ),
			'more last bytes than are' => array( 'bytes=-5000', 206, 0, 1000, 'bytes 0-999/1000' ),
			'an end past the end'      => array( 'bytes=990-5000', 206, 990, 10, 'bytes 990-999/1000' ),
			'spaces and capitals'      => array( ' Bytes = 5 - 9 ', 206, 5, 5, 'bytes 5-9/1000' ),
			'a start past the end'     => array( 'bytes=1000-', 416, 0, 0, 'bytes */1000' ),
			'the last zero bytes'      => array( 'bytes=-0', 416, 0, 0, 'bytes */1000' ),
			'backwards is no stretch'  => array( 'bytes=9-5', 200, 0, 1000, '' ),
			'two stretches'            => array( 'bytes=0-1,5-6', 200, 0, 1000, '' ),
			'another unit'             => array( 'items=0-1', 200, 0, 1000, '' ),
			'no numbers'               => array( 'bytes=-', 200, 0, 1000, '' ),
			'a number no file has'     => array( 'bytes=99999999999999999999-', 200, 0, 1000, '' ),
		);
	}

	public function test_only_a_plain_get_is_answered_with_a_stretch(): void {
		$this->assertSame( 200, ZDZ_File_Stream::answer( 1000, 'bytes=0-1', 'HEAD' )['status'] );
		$this->assertSame( 200, ZDZ_File_Stream::answer( 1000, 'bytes=0-1', 'GET', '"abc"' )['status'], 'a condition that cannot be checked: the whole file' );
		$this->assertSame( 416, ZDZ_File_Stream::answer( 0, 'bytes=0-1' )['status'], 'an empty file has no first byte' );
		$this->assertSame( 0, ZDZ_File_Stream::answer( 0 )['length'] );
	}

	/* ── the door ─────────────────────────────────────────────────────────── */

	/** One request at the door as $user. */
	private function ask( int $id, string $size = '', array $headers = array(), int $user = 1, string $method = 'GET' ): array {
		if ( null === self::$server ) {
			self::$dir = sys_get_temp_dir() . '/zdzserve' . bin2hex( random_bytes( 4 ) );
			mkdir( self::$dir . '/uploads', 0700, true );
			// longer than one piece, so a stretch crosses from one to the next
			self::$clip = substr( str_repeat( implode( '', array_map( 'chr', range( 0, 250 ) ) ), 1300 ), 0, 300007 );
			foreach ( array( 'clip.mp4' => self::$clip, 'cover.jpg' => 'COVER', 'photo.jpg' => 'ORIGINAL', 'photo-300.jpg' => 'SMALL', 'photo-768.jpg' => 'SHARP', 'tiny.jpg' => 'TINY', 'paper.pdf' => 'PAPER' ) as $name => $bytes ) {
				file_put_contents( self::$dir . '/uploads/' . $name, $bytes );
			}
			putenv( 'ZDZ_SERVE_DIR=' . self::$dir );
			self::$server = ZDZ_Test_Kpv_Server::start( __DIR__ . '/support/media-serve-router.php' );
		}
		if ( ! self::$server ) {
			$this->markTestSkipped( 'a local web server cannot be started here' );
		}
		$url = 'https://app.example.com/wp-content/uploads/';
		$row = static function ( int $id, int $att, string $file, string $thumb ) use ( $url ): array {
			return array( 'id' => $id, 'user_id' => 1, 'privacy' => 'private', 'wp_attachment_id' => $att, 'file_url' => $url . $file, 'thumbnail_url' => $url . $thumb, 'filename' => $file, 'share_token' => self::TOKEN, 'created_at' => '2026-01-15 10:00:00' );
		};
		file_put_contents( self::$dir . '/state.json', json_encode( array(
			'user'  => $user,
			'rows'  => array(
				1 => $row( 1, 11, 'clip.mp4', 'cover.jpg' ),
				2 => $row( 2, 12, 'clip.mp4', 'clip.mp4' ),
				3 => $row( 3, 13, 'photo.jpg', 'photo-300.jpg' ),
				4 => $row( 4, 14, 'tiny.jpg', 'tiny.jpg' ),
				5 => $row( 5, 0, 'photo.jpg', 'photo-300.jpg' ),
				6 => $row( 6, 16, 'paper.pdf', 'paper.pdf' ),
				7 => $row( 7, 0, '../state.json', '../state.json' ),
			),
			'files' => array( 11 => 'clip.mp4', 12 => 'clip.mp4', 13 => 'photo.jpg', 14 => 'tiny.jpg', 16 => 'paper.pdf' ),
			'sizes' => array( 13 => array( 'medium' => 'photo-300.jpg', 'medium_large' => 'photo-768.jpg' ) ),
		) ) );
		$r = self::$server->send( $method, '/?zdz_media=' . $id . '&t=' . self::TOKEN . ( '' !== $size ? '&s=' . $size : '' ), null, $headers );
		$this->assertIsArray( $r );
		return $r;
	}

	public function test_a_clip_is_sent_whole_or_in_the_stretch_asked(): void {
		$r = $this->ask( 1 );
		$this->assertSame( 200, $r['status'] );
		$this->assertTrue( self::$clip === $r['text'], 'every byte, and nothing of what the page had written before' );
		$this->assertStringContainsString( 'Content-Type: video/mp4', $r['head'] );
		$this->assertStringContainsString( 'Accept-Ranges: bytes', $r['head'] );
		$this->assertStringContainsString( 'Content-Length: 300007', $r['head'] );

		$r = $this->ask( 1, '', array( 'Range' => 'bytes=0-1' ) );
		$this->assertSame( 206, $r['status'], 'the two bytes a phone asks for first' );
		$this->assertStringContainsString( 'Content-Range: bytes 0-1/300007', $r['head'] );
		$this->assertStringContainsString( 'Content-Length: 2', $r['head'] );
		$this->assertSame( "\0\1", $r['text'] );

		$r = $this->ask( 1, '', array( 'Range' => 'bytes=131000-270000' ) );
		$this->assertSame( 206, $r['status'] );
		$this->assertTrue( substr( self::$clip, 131000, 139001 ) === $r['text'], 'a stretch that crosses from one piece to the next' );

		$r = $this->ask( 1, '', array( 'Range' => 'bytes=-7' ) );
		$this->assertTrue( substr( self::$clip, -7 ) === $r['text'] );
	}

	public function test_past_the_end_and_head(): void {
		$r = $this->ask( 1, '', array( 'Range' => 'bytes=300007-' ) );
		$this->assertSame( 416, $r['status'] );
		$this->assertStringContainsString( 'Content-Range: bytes */300007', $r['head'] );
		$this->assertSame( '', $r['text'] );

		$r = $this->ask( 1, '', array( 'Range' => 'bytes=0-1' ), 1, 'HEAD' );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'Content-Length: 300007', $r['head'] );
		$this->assertSame( '', $r['text'], 'the headers only' );
	}

	public function test_somebody_who_may_not_see_it_gets_no_stretch_of_it(): void {
		foreach ( array( 0, 2 ) as $user ) {
			$r = $this->ask( 1, '', array( 'Range' => 'bytes=0-1' ), $user );
			$this->assertSame( 404, $r['status'], "user $user" );
			$this->assertStringNotContainsString( 'Content-Range', $r['head'] );
			$this->assertStringNotContainsString( "\0\1", $r['text'] );
			$this->assertSame( 404, $this->ask( 2, 'thumb', array(), $user )['status'], 'nor the drawn tile' );
		}
	}

	public function test_the_tile_of_a_clip_is_its_cover_or_a_drawn_sign(): void {
		foreach ( array( 'thumb', 'thumb2' ) as $size ) {
			$r = $this->ask( 1, $size );
			$this->assertSame( 'COVER', $r['text'] );
			$this->assertStringContainsString( 'Content-Type: image/jpeg', $r['head'] );

			$r = $this->ask( 2, $size );
			$this->assertSame( 200, $r['status'] );
			$this->assertStringContainsString( 'Content-Type: image/svg+xml', $r['head'] );
			$this->assertStringStartsWith( '<svg ', $r['text'] );
			$this->assertStringNotContainsString( 'clip', $r['text'] . $r['head'], 'nothing of the item in it' );
		}
	}

	public function test_a_photo_answers_with_the_copy_that_fits(): void {
		$this->assertSame( 'ORIGINAL', $this->ask( 3 )['text'] );
		$this->assertSame( 'SMALL', $this->ask( 3, 'thumb' )['text'] );
		$this->assertSame( 'SHARP', $this->ask( 3, 'thumb2' )['text'] );
		$this->assertSame( 'TINY', $this->ask( 4, 'thumb2' )['text'], 'a picture smaller than every copy' );
		$this->assertSame( 'SMALL', $this->ask( 5, 'thumb' )['text'], 'no attachment: the stored small picture' );
		$this->assertSame( 'PAPER', $this->ask( 6, 'thumb' )['text'], 'a document has no tile and is sent as it is' );
		$this->assertSame( 404, $this->ask( 7 )['status'], 'a path outside the uploads' );
	}

	public function test_a_sharp_address_goes_with_every_item(): void {
		require_once __DIR__ . '/notify-media-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-media.php';
		$row = array( 'id' => 10, 'share_token' => self::TOKEN, 'updated_at' => '2026-01-15 10:05:00' );
		$this->assertStringContainsString( 's=thumb2', ZDZ_User_Media::secure_url( $row, 'thumb2x' ) );
		$this->assertStringNotContainsString( 's=', str_replace( 'zdz_media=', '', ZDZ_User_Media::secure_url( $row, 'full' ) ) );
	}
}
