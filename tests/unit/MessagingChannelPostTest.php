<?php
/**
 * A post in a team channel pressed in another app (the shipped ZIM_Channel_Post over the shipped ZIM_Messages):
 *
 *   - the channels a person is offered are those they are in and may write in; announcements only for an administrator;
 *   - somebody outside the channel, the shared device, an account without Messages: refused in words, nothing written;
 *   - the words arrive as they were, and the chat they came from is kept for the author alone.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/messaging-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/messaging/includes/class-zim-channel-post.php';
if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; }
}

final class MessagingChannelPostTest extends TestCase {

	private $db;
	private $member = array( 7 => array( 11, 12 ), 1 => array( 12 ) );

	protected function setUp(): void {
		$GLOBALS['zdz_test_user_roles']   = array( 7 => array( 'zdz_sales' ), 8 => array( 'zdz_sales' ), 9 => array( 'zdz_general' ), 1 => array( 'administrator' ) );
		$GLOBALS['zdz_test_user_caps']    = array( 7 => array( 'zdz_access_app' ), 8 => array( 'zdz_access_app' ), 9 => array( 'zdz_access_app' ), 1 => array( 'manage_options', 'zdz_access_app' ) );
		$GLOBALS['zdz_test_user_meta']    = array();
		$GLOBALS['zdz_test_current_user'] = 7;
		$this->db = $GLOBALS['wpdb'] = new ZDZ_Test_Msg_DB();
		$this->db->on_results = function ( $sql ) {
			if ( false === strpos( $sql, 'm.user_id = ' ) || ! preg_match( '/m\.user_id = (\d+)/', $sql, $m ) ) {
				return array();
			}
			$all = array( 11 => array( 'id' => '11', 'slug' => 'general', 'name' => 'General', 'is_announcements' => '0' ), 12 => array( 'id' => '12', 'slug' => 'announcements', 'name' => 'Announcements', 'is_announcements' => '1' ) );
			return array_values( array_intersect_key( $all, array_flip( $this->member[ (int) $m[1] ] ?? array() ) ) );
		};
		$this->db->on_row = function ( $sql ) { return (object) array( 'kind' => 'channel', 'is_announcements' => false !== strpos( $sql, 'id = 12' ) ? 1 : 0 ); };
	}

	protected function tearDown(): void {
		zdz_test_msg_teardown();
	}

	private function posted(): array {
		return array_values( array_filter( $this->db->inserted, static function ( $r ) { return 'wp_zim_messages' === $r[0]; } ) );
	}

	public function test_only_the_channels_they_may_write_in_are_offered(): void {
		$slugs = static function ( $uid ) { return array_column( ZIM_Channel_Post::channels( null, $uid ), 'slug' ); };
		$this->assertSame( array( 'general' ), $slugs( 7 ), 'in announcements to read' );
		$this->assertSame( array( 'announcements' ), $slugs( 1 ) );
		$this->assertSame( array(), $slugs( 8 ) );
		$this->assertSame( array(), $slugs( 9 ), 'the shared device reads only' );
		$this->assertSame( array(), $slugs( 0 ) );
		$this->assertSame( array( 'x' ), ZIM_Channel_Post::channels( array( 'x' ), 7 ), 'somebody answered first' );
	}

	public function test_a_post_is_theirs_word_for_word_and_remembers_its_chat(): void {
		$r = ZIM_Channel_Post::post( null, 7, '#General', 'It\'s 5 \ 6 done', array( 'source' => array( 'app' => 'chat', 'session_id' => 3 ) ) );
		$this->assertSame( array( 11, 'General' ), array( $r['conversation_id'], $r['name'] ) );
		$row = $this->posted()[0][1];
		$this->assertSame( array( 11, 7, 'It\'s 5 \ 6 done' ), array( $row['conversation_id'], $row['author_user_id'], $row['body'] ) );
		$this->assertSame( array( $r['message_id'] => array( 's' => 3, 'm' => 0 ) ), $GLOBALS['zdz_test_user_meta'][7][ ZIM_DM_Send::SOURCES_META ] );
	}

	public function test_nobody_posts_where_they_may_not(): void {
		foreach ( array( array( 7, 'announcements' ), array( 7, 'nowhere' ), array( 8, 'general' ), array( 9, 'general' ), array( 0, 'general' ) ) as $c ) {
			$r = ZIM_Channel_Post::post( null, $c[0], $c[1], 'Hello' );
			$this->assertTrue( is_wp_error( $r ), json_encode( $c ) );
			$this->assertMatchesRegularExpression( '/^\p{Lu}.+\.$/u', $r->get_error_message() );
		}
		$this->assertTrue( is_wp_error( ZIM_Channel_Post::post( null, 7, 'general', '   ' ) ) );
		$this->assertSame( array(), $this->posted() );
	}

	/** The door other programs use: it answers with the number of the very message it stored. */
	public function test_the_rest_door_gives_back_the_messages_number(): void {
		foreach ( array( 'rest', 'widget' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/messaging/includes/class-zim-' . $f . '.php';
		}
		$this->db->on_row = function ( $sql ) { return false !== strpos( $sql, 'slug = ' ) && false === strpos( $sql, "'general'" ) ? null : (object) array( 'id' => 11, 'kind' => 'channel', 'is_announcements' => 0 ); };
		$this->db->on_var = static function () { return 1; };
		$this->db->insert( 'wp_other', array() );
		$this->db->insert( 'wp_other', array() );
		$r = ZIM_REST::post_message( new WP_REST_Request( array( 'channel_slug' => 'general', 'body' => 'It is 5 \ 6 done' ) ) );
		$this->assertInstanceOf( WP_REST_Response::class, $r );
		$this->assertSame( array( true, 3, '#general' ), array( $r->get_data()['success'], $r->get_data()['message_id'], $r->get_data()['channel'] ) );
		$this->assertSame( 'It is 5 \ 6 done', $this->posted()[0][1]['body'], 'word for word' );
		$r = ZIM_REST::post_message( new WP_REST_Request( array( 'channel_slug' => 'nowhere', 'body' => 'x' ) ) );
		$this->assertInstanceOf( WP_Error::class, $r );
	}
}
