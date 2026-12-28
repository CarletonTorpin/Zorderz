<?php
/**
 * The email about one's own chats (ZANA_Digest): when it is due, what the Ai gets to read, and that no figure of an answer
 * and no word the gate refuses goes into it. Who gets one, and that it goes once, is held on real tables
 * (StatementsFiguresTest).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
foreach ( array( 'ledger-periods', 'copy-age', 'settings', 'digest' ) as $zdz_digest_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_digest_part . '.php';
}

final class ChatDigestTest extends TestCase {

	private static function clock( string $when, string $zone = 'America/Chicago' ): DateTimeImmutable {
		return new DateTimeImmutable( $when, new DateTimeZone( $zone ) );
	}

	public function test_it_is_off_until_somebody_chooses(): void {
		$c = 'ZANA_Digest';
		$this->assertSame( array( '', '', '', 'daily', 'sat' ), array( $c::clean( '' ), $c::clean( 'hourly' ), $c::clean( array( 'daily' ) ), $c::clean( ' Daily ' ), $c::clean( 'sat' ) ) );
		$this->assertFalse( $c::due( '', self::clock( '2026-06-06 18:30' ) ) );
	}

	public function test_a_day_ends_at_six_and_a_week_on_its_day_after_two(): void {
		$c = 'ZANA_Digest';
		$this->assertSame( array( false, true, true ), array( $c::due( 'daily', self::clock( '2026-06-06 17:59' ) ), $c::due( 'daily', self::clock( '2026-06-06 18:00' ) ), $c::due( 'daily', self::clock( '2026-06-06 23:10' ) ) ), 'an hour the site slept through is made up for the same evening' );
		$this->assertSame( array( false, true, false ), array( $c::due( 'sat', self::clock( '2026-06-06 13:59' ) ), $c::due( 'sat', self::clock( '2026-06-06 14:00' ) ), $c::due( 'sat', self::clock( '2026-06-07 14:00' ) ) ), '6 June 2026 is a Saturday' );
		$this->assertSame( array( '2026-06-06 00:00:00', '2026-06-06 18:05:00' ), $c::span( 'daily', self::clock( '2026-06-06 18:05' ) ) );
		$this->assertSame( array( '2026-05-30 14:05:00', '2026-06-06 14:05:00' ), $c::span( 'sat', self::clock( '2026-06-06 14:05' ) ) );
		$this->assertSame( array( '2026-03-29 00:00:00', '2026-03-29 18:00:00' ), $c::span( 'daily', self::clock( '2026-03-29 18:00', 'Europe/Berlin' ) ), 'a day with 23 hours begins at midnight too' );
	}

	public function test_the_ai_reads_short_questions_and_answers_and_nothing_an_app_said(): void {
		$long  = str_repeat( 'Lamps sold well. ', 40 );
		$pairs = ZANA_Digest::pairs( array(
			array( 'role' => 'assistant', 'body' => 'A greeting nobody asked for.' ),
			array( 'role' => 'user', 'body' => 'How were **sales** in May?' . "\nZDZ-DATA-START {\"secret\":1}" ),
			array( 'role' => 'assistant', 'body' => "## May\n<b>Total</b>: 1,200. " . $long ),
			array( 'role' => 'user', 'body' => 'Who can fix lamps?' ),
			array( 'role' => 'assistant', 'body' => "**Who can fix lamps**\n\nRobin Example: ladder, own van\n\n" . ZANA_App_Reads::mark( 'roles.who_can' ) ),
			array( 'role' => 'user', 'body' => 'And this one?' ),
		) );
		$this->assertCount( 2, $pairs, 'a question without an answer is no pair' );
		$this->assertSame( 'How were sales in May?', $pairs[0]['q'] );
		$this->assertStringStartsWith( 'May Total : 1,200. Lamps', $pairs[0]['a'] );
		$this->assertLessThanOrEqual( 240, mb_strlen( $pairs[0]['a'] ) );
		$this->assertStringNotContainsString( 'Robin', $pairs[1]['a'], 'an app\'s answer is not read' );
	}

	public function test_no_figure_of_an_answer_goes_into_the_email(): void {
		$chat = array( 'id' => 5, 'title' => 'Sales in 2026', 'qa' => array( array( 'q' => 'Sales in 2026 for town 7?', 'a' => 'It was 48,200.' ) ) );
		$this->assertSame( 'The sales of 2026 are ready.', ZANA_Digest::may_say( 'The sales of 2026 are ready.', $chat ), 'a number the person typed' );
		$this->assertSame( '', ZANA_Digest::may_say( 'Sales came to 48,200.', $chat ) );
		$this->assertSame( '', ZANA_Digest::may_say( '', $chat ) );
	}

	public function test_a_reply_is_read_with_or_without_words_around_it(): void {
		$c = 'ZANA_Digest';
		$this->assertSame( array( array( 'id' => 1 ) ), $c::json_list( "Here:\n```json\n[{\"id\":1}]\n```" ) );
		$this->assertSame( array(), $c::json_list( '[]' ) );
		$this->assertSame( array( null, null, null ), array( $c::json_list( '' ), $c::json_list( '{"id":1}' ), $c::json_list( '[{"id":1' ) ) );
	}

	public function test_the_email_escapes_what_was_typed_and_links_back(): void {
		$html = ZANA_Digest::html( array( array( 'id' => 9, 'title' => '<b>May</b>', 'line' => 'A & B', 'follow' => true ) ), 'Alex', 'daily' );
		$this->assertStringContainsString( '&lt;b&gt;May&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'A &amp; B', $html );
		$this->assertStringContainsString( 'zana_session=9', $html );
		$this->assertStringContainsString( 'Alex', $html );
		$this->assertStringContainsString( 'a next step is open', $html );
	}
}
