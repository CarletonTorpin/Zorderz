<?php
/**
 * A person's own chats and favorite questions (ZANA_Chat_List, ZANA_Favorites), without the database:
 *
 *   - "What did we say last week about the porch lamp?": what it is about, and when; and the questions that are about the
 *     business, not about a chat, which are left to the rest of the chat;
 *   - a message as plain words for the list: no data block, card, mark-up, or link address;
 *   - who may keep a list in order: never the shared device, never an account in Privacy View;
 *   - favorite questions: the same words once, the newest twenty, one's own only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once __DIR__ . '/support/records-chat-env.php';
foreach ( array( 'chat-list', 'favorites' ) as $zdz_test_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_test_f . '.php';
}
if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( $uid, $key ) { unset( $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ); return true; }
}

final class ChatListTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options']    = array();
		$GLOBALS['zdz_test_filters']    = array();
		$GLOBALS['zdz_test_user_meta']  = array( 3 => array( 'zdz_privacy_view' => '1' ) );
		$GLOBALS['zdz_test_user_roles'] = array( 1 => array( 'administrator' ), 2 => array( 'zdz_sales' ), 3 => array( 'zdz_sales' ), 4 => array( 'zdz_general' ) );
		ZDZ_Privacy_View::flush();
		ZANA_Ledger_Periods::$now = strtotime( '2026-05-13 12:00:00 UTC' );   // a Wednesday
	}

	protected function tearDown(): void {
		ZANA_Ledger_Periods::$now = null;
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_roles'] );
		ZDZ_Privacy_View::flush();
	}

	public function test_what_somebody_asks_of_earlier_chats(): void {
		$about = function ( string $q ) {
			$f = ZANA_Chat_List::recall_asked( $q );
			return null === $f ? null : array( $f['about'], null === $f['period'] ? '' : $f['period'][0] . '/' . $f['period'][1] );
		};
		$this->assertSame( array( 'porch lamp', '' ), $about( 'What did we say about the porch lamp?' ) );
		$this->assertSame( array( 'parking rules', '2026-05-04/2026-05-10' ), $about( 'What did you tell me last week about parking rules?' ) );
		$this->assertSame( array( 'parking rules', '2026-05-12/2026-05-12' ), $about( 'what did I ask yesterday about parking rules' ) );
		$this->assertSame( array( 'white paint', '' ), $about( 'Did we ever talk about white paint?' ) );
		$this->assertSame( array( 'alex example', '' ), $about( 'Find my earlier chat about Alex Example' ) );
		$this->assertSame( '', $about( 'What did we discuss yesterday?' )[0], 'a time alone lists that time\'s chats' );
	}

	public function test_a_question_about_the_business_is_not_one_about_a_chat(): void {
		foreach ( array( 'How did May go?', 'What did we sell last week?', 'What did Alex Example say in the survey?', 'What did we say?', 'Show my open estimates', 'Which jobs were late last week?', 'When did we install the lamp?', str_repeat( 'What did we say about it ', 12 ) ) as $q ) {
			$this->assertNull( ZANA_Chat_List::recall_asked( $q ), $q );
		}
	}

	public function test_a_message_as_plain_words(): void {
		$this->assertSame( 'May went well', ZANA_Chat_List::plain( "## May went **well**\n\n---\n" ) );
		$this->assertSame( 'See the guide .', ZANA_Chat_List::plain( 'See [the guide](https://example.com/a) <!--ZANA_OPEN_PAGE:{"url":"https://example.com"}-->.' ) );
		$this->assertSame( 'Which was better?', ZANA_Chat_List::plain( "Which was better?\n\n" . ZANA_Markers::data_start() . " — what the person is looking at.\nRevenue: \$5\n" . ZANA_Markers::data_end() ) );
		$this->assertStringNotContainsString( 'example.com', ZANA_Chat_List::plain( "Here it is.\n[ZDZ_EMAIL_DRAFT:alex@example.com]Hello[/ZDZ_EMAIL_DRAFT]" ) );
		$this->assertSame( 'Item Price Lamp 5', ZANA_Chat_List::plain( "| Item | Price |\n|---|---|\n| Lamp | 5 |" ) );
		$this->assertSame( 'part_no_12 and 3-4 stay', ZANA_Chat_List::plain( 'part_no_12 and 3-4 stay' ) );
	}

	public function test_who_may_keep_a_list_in_order(): void {
		$this->assertSame( array( false, true, true, false, false ), array_map( array( 'ZANA_Chat_List', 'allowed' ), array( 0, 1, 2, 3, 4 ) ), 'nobody, an administrator, a salesperson, Privacy View, the shared device' );
		$this->assertNull( ZANA_Chat_List::recall( 3, 'What did we say about the porch lamp?' ) );
	}

	public function test_favorite_questions(): void {
		$a = ZANA_Favorites::add( 1, " How did  **May** go?\n" );
		$this->assertSame( 'How did May go?', $a['text'] );
		$this->assertSame( $a, ZANA_Favorites::add( 1, 'how did may go?' ), 'the same words are one question' );
		$this->assertSame( array(), ZANA_Favorites::of( 2 ), 'one\'s own only' );
		$this->assertNull( ZANA_Favorites::add( 1, "  \n" ) );
		$this->assertNull( ZANA_Favorites::add( 3, 'How did May go?' ), 'not in Privacy View' );
		$this->assertNull( ZANA_Favorites::add( 4, 'How did May go?' ), 'not on the shared device' );
		for ( $i = 1; $i <= ZANA_Favorites::MAX; $i++ ) {
			ZANA_Favorites::add( 1, 'Question ' . $i );
		}
		$all = ZANA_Favorites::of( 1 );
		$this->assertSame( array( ZANA_Favorites::MAX, 'Question 1', 'Question 20' ), array( count( $all ), $all[0]['text'], end( $all )['text'] ), 'the oldest goes' );
		$this->assertFalse( ZANA_Favorites::remove( 1, $a['id'] ) );
		$this->assertTrue( ZANA_Favorites::remove( 1, $all[0]['id'] ) );
		$this->assertCount( ZANA_Favorites::MAX - 1, ZANA_Favorites::of( 1 ) );
		$this->assertSame( 200, mb_strlen( ZANA_Favorites::add( 2, str_repeat( 'long ', 100 ) )['text'] ) + 1, 'cut, not refused' );
	}
}
