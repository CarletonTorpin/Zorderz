<?php
/**
 * What the Email app keeps of a message (ZIB_Ingest::normalize_graph_message).
 *
 *   - a long preview, subject, or list of people is cut between characters, never inside one: half a character is not
 *     valid text, the database refuses the row, and the email would be missing from the list;
 *   - read or unread comes from the mail service; when it does not say, it stays open.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_check_invalid_utf8' ) ) {
	function wp_check_invalid_utf8( $s, $strip = false ) {
		return 1 === preg_match( '//u', (string) $s ) ? (string) $s : ( $strip ? (string) iconv( 'utf-8', 'utf-8//IGNORE', (string) $s ) : '' );
	}
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-ingest.php';

final class InboxIngestTest extends TestCase {

	private static function mail( array $o = array() ): array {
		$who = static function ( $name, $addr ) { return array( 'emailAddress' => array( 'name' => $name, 'address' => $addr ) ); };
		return $o + array(
			'id' => 'M1', 'conversationId' => 'C1', 'receivedDateTime' => '2027-03-10T18:00:00Z', 'subject' => 'Hello', 'bodyPreview' => 'Hi',
			'from' => $who( 'Alex Example', 'Alex@Example.com' ), 'toRecipients' => array( $who( 'Sam', 'sam@example.com' ) ),
		);
	}

	public function test_text_is_cut_between_characters(): void {
		foreach ( array( '棚の見積もり', 'éàü', '🎉', 'مرحبا' ) as $word ) {
			$n = ZIB_Ingest::normalize_graph_message( self::mail( array( 'bodyPreview' => 'a' . str_repeat( $word, 600 ), 'subject' => 'ab' . str_repeat( $word, 600 ), 'toRecipients' => array_fill( 0, 300, array( 'emailAddress' => array( 'name' => $word, 'address' => 'sam@example.com' ) ) ) ) ), 'inbox' );
			foreach ( array( 'snippet' => 512, 'subject' => 512, 'parties_text' => 2000 ) as $k => $max ) {
				$this->assertSame( 1, preg_match( '//u', $n[ $k ] ), $k . ' is valid text: ' . $word );
				$this->assertSame( $max, mb_strlen( $n[ $k ] ), $k . ' uses the room there is' );
			}
		}
	}

	public function test_read_and_unread_as_the_mail_service_says(): void {
		$is = static function ( array $o ) { return ZIB_Ingest::normalize_graph_message( self::mail( $o ), 'inbox' )['is_read']; };
		$this->assertSame( 0, $is( array( 'isRead' => false ) ) );
		$this->assertSame( 1, $is( array( 'isRead' => true ) ) );
		$this->assertNull( $is( array() ) );
		$this->assertStringContainsString( 'isRead', (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-graph.php' ), 'and it is asked for' );
	}
}
