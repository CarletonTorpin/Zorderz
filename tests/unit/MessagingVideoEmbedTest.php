<?php
/**
 * A video embed pasted into a message is distilled to a [zdz-video] token before the sanitizer: Zorderz's own class
 * names out of the box, another producer's when a business names them with the zim_video_embed_classes filter. Which
 * video sites count is the business's choice (ZIM_Videos), Vimeo alone until then, and never an address from a message.
 * Where a message is read as plain text (the email about it), a video and a set of shared photos are said in words.
 * Made-up video ids only.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/messaging-test-doubles.php';
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}

final class MessagingVideoEmbedTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'][ ZIM_Messages::VIDEO_CLASSES_OPT ], $GLOBALS['zdz_test_options'][ ZIM_Videos::OPT ], $GLOBALS['wpdb'] );
	}

	private static function embed( string $box, string $ch, string $title ): string {
		return '<div class="' . $box . '"><iframe src="https://player.vimeo.com/video/123456789?h=abc123"></iframe>'
			. '<a class="' . $ch . '" data-t="0"><span class="' . $title . '">Start</span></a>'
			. '<a class="' . $ch . '" data-t="75.5"><span class="' . $title . '">Part two</span></a></div>';
	}

	private static function decode( string $body ): array {
		if ( ! preg_match( '/\[zdz-video\]([0-9a-f]+)\[\/zdz-video\]/', $body, $m ) ) {
			return array();
		}
		return (array) json_decode( hex2bin( $m[1] ), true );
	}

	public function test_zorderz_classes_carry_the_chapters(): void {
		$p = self::decode( ZIM_Messages::extract_video_embeds( self::embed( 'zdz-video-embed', 'zdz-video-chapter', 'zdz-video-title' ) ) );
		$this->assertSame( '123456789', $p['v'] );
		$this->assertSame( array( array( 0, 'Start' ), array( 75, 'Part two' ) ), $p['c'] );
	}

	public function test_another_producers_classes_need_the_filter(): void {
		$html = self::embed( 'other-embed', 'other-ch', 'other-title' );
		$this->assertSame( array(), self::decode( ZIM_Messages::extract_video_embeds( $html ) )['c'] ?? array(), 'the player alone' );
		$GLOBALS['zdz_test_filters']['zim_video_embed_classes'] = function () {
			return array( 'embed' => 'other-embed', 'chapter' => 'other-ch', 'heading' => 'other-heading', 'title' => 'other-title' );
		};
		$this->assertCount( 2, self::decode( ZIM_Messages::extract_video_embeds( $html ) )['c'] );
	}

	public function test_an_identity_pack_names_the_businesss_own_classes(): void {
		$html = self::embed( 'other-embed', 'other-ch', 'other-title' );
		$GLOBALS['zdz_test_options'][ ZIM_Messages::VIDEO_CLASSES_OPT ] = array( 'embed' => 'other-embed', 'chapter' => 'other-ch', 'title' => 'other-title' );
		$this->assertCount( 2, self::decode( ZIM_Messages::extract_video_embeds( $html ) )['c'], 'the stored names are read; heading stays Core\'s' );

		if ( ! class_exists( 'ZDZ_Identity_Pack' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
		}
		unset( $GLOBALS['zdz_test_options'][ ZIM_Messages::VIDEO_CLASSES_OPT ] );
		$plan = ZIM_Messages::plan_video_classes( array( 'messaging.video_embed_classes' => array( 'embed' => 'other-embed', 'chapter' => 'x|.*', 'colour' => 'red' ) ) );
		$this->assertSame( array( array( 'option' => ZIM_Messages::VIDEO_CLASSES_OPT, 'key' => null, 'value' => array( 'embed' => 'other-embed' ) ) ), $plan['writes'] );
		$this->assertSame( array( 'messaging.video_embed_classes.chapter', 'messaging.video_embed_classes.colour' ), array_column( $plan['refused'], 'path' ) );
		$this->assertNotEmpty( ZIM_Messages::plan_video_classes( array( 'messaging.video_embed_classes' => 'other-embed' ) )['refused'] );
		$c = ZIM_Messages::pack_consumer( array() );
		$this->assertSame( array( 'mappings' ), $c['messaging-video']['files'] );
		$this->assertSame( array( 'mappings' => array( 'messaging.video_embed_classes' ) ), $c['messaging-video']['paths'] );
	}

	public function test_a_class_name_never_changes_the_pattern(): void {
		$GLOBALS['zdz_test_filters']['zim_video_embed_classes'] = function () {
			return array( 'embed' => 'x|.*', 'chapter' => 'zdz-video-chapter' );
		};
		$p = self::decode( ZIM_Messages::extract_video_embeds( self::embed( 'zdz-video-embed', 'zdz-video-chapter', 'zdz-video-title' ) ) );
		$this->assertCount( 2, $p['c'], 'a bad class name falls back to Core\'s own' );
	}

	private static function frame( string $src ): string {
		return 'Look: <iframe width="560" src="' . $src . '" allowfullscreen></iframe>';
	}

	public function test_only_a_chosen_site_becomes_a_player(): void {
		$tube = self::frame( 'https://www.youtube.com/embed/abcDEF_-123?si=xyz&amp;start=5' );
		$this->assertSame( array( 'vimeo' ), ZIM_Videos::chosen(), 'where nobody chose' );
		$this->assertSame( $tube, ZIM_Messages::extract_video_embeds( $tube ), 'left for the sanitizer, which cuts it' );

		ZIM_Videos::choose( array( 'youtube', 'vimeo', 'elsewhere' ) );
		$this->assertSame( array( 'vimeo', 'youtube' ), ZIM_Videos::chosen(), 'known sites only' );
		$out = ZIM_Messages::extract_video_embeds( $tube );
		$this->assertStringStartsWith( 'Look: [zdz-video]', $out );
		$this->assertSame( array( 'v' => 'abcDEF_-123', 'h' => '', 'c' => array(), 'p' => 'youtube' ), self::decode( $out ) );
		$this->assertArrayNotHasKey( 'p', self::decode( ZIM_Messages::extract_video_embeds( self::frame( 'https://player.vimeo.com/video/123456789' ) ) ), 'a Vimeo mark reads as it always did' );

		ZIM_Videos::choose( array() );
		$vimeo = self::frame( 'https://player.vimeo.com/video/123456789' );
		$this->assertSame( $vimeo, ZIM_Messages::extract_video_embeds( $vimeo ), 'none is a choice too' );
	}

	/** @dataProvider not_players */
	public function test_nothing_else_is_ever_a_player( string $src ): void {
		ZIM_Videos::choose( array( 'youtube', 'vimeo' ) );
		$this->assertNull( ZIM_Videos::read( $src, ZIM_Videos::hosts() ) );
	}

	public static function not_players(): array {
		return array(
			'a look-alike host'        => array( 'https://www.youtube.com.example.com/embed/abcDEF_-123' ),
			'the host in the path'     => array( 'https://example.com/www.youtube.com/embed/abcDEF_-123' ),
			'the host as a user name'  => array( 'https://www.youtube.com@example.com/embed/abcDEF_-123' ),
			'without a secure address' => array( 'http://www.youtube.com/embed/abcDEF_-123' ),
			'an id of another length'  => array( 'https://www.youtube.com/embed/abcDEF_-1234' ),
			'a page, not a player'     => array( 'https://www.youtube.com/watch?v=abcDEF_-123' ),
			'one site\'s id at another' => array( 'https://player.vimeo.com/video/abcDEF_-123' ),
			'a script'                 => array( 'javascript:alert(1)' ),
		);
	}

	public function test_a_host_from_the_filter_is_a_vimeo_player(): void {
		$GLOBALS['zdz_test_filters']['zim_video_embed_hosts'] = static function ( $h ) { return array_merge( $h, array( 'Videos.example.com' ) ); };
		$this->assertSame( array( 'site' => 'vimeo', 'id' => '55', 'hash' => '' ), ZIM_Videos::read( 'https://videos.example.com/video/55', ZIM_Videos::hosts() ) );
	}

	public function test_a_pack_names_the_sites(): void {
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
		}
		$plan = ZIM_Videos::plan( array( 'messaging.video_hosts' => array( 'YouTube', 'elsewhere' ) ) );
		$this->assertSame( array( array( 'option' => ZIM_Videos::OPT, 'key' => null, 'value' => array( 'youtube' ) ) ), $plan['writes'] );
		$this->assertSame( array( 'messaging.video_hosts.1' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array(), ZIM_Videos::plan( array( 'messaging.video_hosts' => array() ) )['writes'][0]['value'], 'an empty list: none' );
		$this->assertSame( array(), ZIM_Videos::plan( array( 'messaging.video_hosts' => array( 'elsewhere' ) ) )['writes'], 'nothing known: nothing changes' );
		$this->assertNotEmpty( ZIM_Videos::plan( array( 'messaging.video_hosts' => 'youtube' ) )['refused'] );
		$this->assertSame( array( 'mappings' => array( 'messaging.video_hosts' ) ), ZIM_Messages::pack_consumer( array() )['messaging-video-sites']['paths'] );
	}

	/* ── in words ─────────────────────────────────────────────────────────── */

	public function test_the_email_says_a_video_and_shared_photos_in_words(): void {
		zdz_test_msg_reset();
		$mark = static function ( array $chapters ): string {
			return '[zdz-video]' . bin2hex( (string) json_encode( array( 'v' => '123', 'h' => '', 'c' => $chapters ) ) ) . '[/zdz-video]';
		};
		$bodies = array(
			1 => 'New one &amp; good ' . $mark( array( array( 0, "Before you\nstart" ), array( 75, 'Cut & fold <both>' ) ) ),
			2 => $mark( array( array( 5, 'Only part' ) ) ) . ' and ' . $mark( array() ),
			3 => '[ZDZ-MEDIA-SHARE-0123456789abcdef0123]',
			4 => '[zdz-video]7b2[/zdz-video]',
		);
		$GLOBALS['wpdb']->on_results = static function () use ( $bodies ) {
			return array_map( static function ( $id, $b ) { return array( 'id' => $id, 'body' => $b, 'deleted_at' => null ); }, array_keys( $bodies ), $bodies );
		};
		$m = new ReflectionMethod( 'ZIM_Notifications', 'dm_email_message_body' );
		$m->setAccessible( true );
		$text = $m->invoke( null, 70, array_map( static function ( $id ) { return array( 'message_id' => $id ); }, array_keys( $bodies ) ) );
		$this->assertSame( implode( "\n\n", array(
			'New one & good [Video with 2 chapters: Before you start, Cut & fold <both>. Open Messages to watch it.]',
			'[Video with 1 chapter: Only part. Open Messages to watch it.] and [Video. Open Messages to watch it.]',
			'[Photos or videos were shared with you. Open Messages to see them.]',
			'[Video. Open Messages to watch it.]',
		) ), $text );
	}
}
