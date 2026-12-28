<?php
/**
 * Messaging: what a person types is what is kept, and a correction reaches an open conversation.
 *
 *   - "<rosa@example.com>", "<customer>" and "<https://…>" are words, not markup: they stay, while real HTML elements go
 *     to the sanitizer as before.
 *   - The edit box gets the characters that were typed, not the entities they are stored as.
 *   - A notice whose message was read in the app before it went out is not sent.
 *   - ZIM_Messages::fetch_changed() returns the messages a reader already has that were edited or deleted since.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/messaging-test-doubles.php';
foreach ( array( 'attachments', 'mentions' ) as $zim_part ) {
	require_once dirname( __DIR__, 2 ) . "/zorderz-apps/apps/messaging/includes/class-zim-$zim_part.php";
}

final class MessagingTypedTextTest extends TestCase {

	protected function setUp(): void {
		zdz_test_msg_reset();
		zdz_test_msg_people( array( 41 => 'staff', 42 => 'staff' ) );
	}

	protected function tearDown(): void {
		zdz_test_msg_teardown();
	}

	/** @dataProvider typed */
	public function test_words_between_brackets_stay( string $typed, string $kept ): void {
		$this->assertSame( $kept, ZIM_Messages::keep_typed_brackets( $typed ) );
	}

	public static function typed(): array {
		return array(
			'an address'          => array( 'Jane <jane@example.com> asks', 'Jane &lt;jane@example.com> asks' ),
			'a link'              => array( 'see <https://example.com/a>', 'see &lt;https://example.com/a>' ),
			'a word'              => array( 'send to <customer>, not </customer>', 'send to &lt;customer>, not &lt;/customer>' ),
			'less than'           => array( '5 < 6 and I <3 it', '5 < 6 and I <3 it' ),   // the sanitizer keeps these itself
			'markup'              => array( '<b>yes</b><br><a href="https://example.com">x</a>', '<b>yes</b><br><a href="https://example.com">x</a>' ),
			'what must be cut'    => array( '<script>x</script><IFRAME src=x><svg onload=x><math-x>', '<script>x</script><IFRAME src=x><svg onload=x><math-x>' ),
			'nothing to do'       => array( 'plain & simple', 'plain & simple' ),
		);
	}

	public function test_the_edit_box_gets_what_was_typed(): void {
		$this->assertSame( 'O\'Brien & Sons <jane@example.com> 5 < 6 "now"', ZIM_Messages::typed( 'O\'Brien &amp; Sons &lt;jane@example.com&gt; 5 &lt; 6 &quot;now&quot;' ) );
		$this->assertSame( '&lt;', ZIM_Messages::typed( '&amp;lt;' ), 'one layer only' );
	}

	public function test_corrections_since_the_last_answer(): void {
		$row = static function ( $id, $edited, $deleted ) {
			return array( 'id' => $id, 'conversation_id' => 70, 'author_user_id' => 41, 'body' => 'm' . $id, 'created_at' => '2027-03-10 17:00:00', 'edited_at' => $edited, 'deleted_at' => $deleted, 'deleted_by_user_id' => null );
		};
		$GLOBALS['wpdb']->on_results = static function ( $sql ) use ( $row ) {
			if ( false === strpos( $sql, 'ORDER BY id DESC' ) ) {
				return array();   // attachments, mentions
			}
			return array( $row( 5, null, null ), $row( 4, null, '2027-03-10 18:00:07' ), $row( 3, '2027-03-10 18:00:05', null ), $row( 2, '2027-03-10 17:59:00', null ) );
		};
		$got = ZIM_Messages::fetch_changed( 70, 5, gmmktime( 18, 0, 5, 3, 10, 2027 ) );
		$this->assertSame( array( 3, 4 ), array_column( $got, 'id' ), 'oldest first, and only what changed since' );
		$this->assertTrue( $got[1]['deleted'] );
		$this->assertSame( array(), ZIM_Messages::fetch_changed( 70, 5, 0 ), 'no time given: nothing is asked' );
	}

	public function test_a_message_already_read_sends_no_notice(): void {
		$db   = $GLOBALS['wpdb'];
		$rows = array();
		foreach ( array( 40, 50 ) as $i => $mid ) {
			$rows[] = array( 'id' => $i + 1, 'user_id' => 42, 'conversation_id' => 70, 'message_id' => $mid, 'kind' => 'first_unread', 'payload_json' => '{"author_user_id":41}' );
		}
		$db->on_results = static function ( $sql ) use ( $rows ) {
			return false !== strpos( $sql, 'zim_notification_queue' ) ? $rows : array();
		};
		$db->on_var = static function ( $sql ) {
			return false !== strpos( $sql, 'last_read_message_id' ) ? 50 : 1;   // a member, who has read up to 50
		};
		$db->on_row = static function () {
			throw new RuntimeException( 'the conversation is looked up only for a notice that goes out' );
		};
		$db->on_query = static function () {
			return 1;
		};
		ZIM_Notifications::dispatch_due();
		$this->assertCount( 2, preg_grep( '/SET fired_at = NOW\(\)\s+WHERE id = [12] /', $db->queries ), 'both are finished with' );
	}
}
