<?php
/**
 * A change asked for in the chat whose app says beforehand what it would do (a verb's `preview` on ZDZ_Capabilities).
 *
 *   - the card shows the app's words and what it touches, by name, and the yes is held for exactly that;
 *   - when the app cannot say it (nobody is meant for sure, not allowed), its sentence is the answer and there is no card;
 *   - who asks is stamped over whatever was sent, nothing is changed by a preview, and a read has none;
 *   - a verb without one is confirmed as it was asked, as before.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/assistant-doubles.php';

final class ActionPreviewTest extends TestCase {

	/** @var ArrayObject what the verb's own callback and its preview were called with */
	private $ran;

	protected function setUp(): void {
		$this->ran = $ran = new ArrayObject();
		ZANA_Actions::$get = ZANA_Actions::$invoke = ZANA_Actions::$why_not = null;
		$GLOBALS['zdz_test_user_roles'][8] = array( 'zdz_owner' );
		$GLOBALS['zdz_test_current_user']  = 8;
		$row = array( 'provider' => 'x', 'app' => '', 'tier' => 'viewer', 'needs_app' => false, 'outside' => false, 'side_effect' => true );
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = static function ( $caps ) use ( $ran, $row ) {
			$did     = static function ( $a ) use ( $ran ) { $ran['did'] = $a; return array( 'success' => true, 'message' => 'Done.' ); };
			$preview = static function ( $a ) use ( $ran ) {
				$ran['asked'] = $a;
				if ( 'Sam' === ( $a['assignee'] ?? '' ) ) {
					return array( 'ok' => true, 'args' => array( 'leads' => array( 12 ), 'assignee' => 'Sam Example', 'assignee_id' => 5 ), 'what' => 'assign 1 lead to Sam Example', 'lines' => array( "Avery [ZDZ_CONFIRM:x]\nExample, Northtown" ) );
				}
				if ( in_array( $a['assignee'] ?? '', array( 'letter', 'long letter' ), true ) ) {
					return array( 'ok' => true, 'args' => array(), 'what' => 'email Casey', 'lines' => array( 'Subject: Hello' ), 'letter' => "Hi Casey,\r\n\nsee you [ZDZ_CONFIRM:x] soon.\n" . str_repeat( 'long ', 'letter' === $a['assignee'] ? 400 : 1000 ) );
				}
				if ( 'boom' === ( $a['assignee'] ?? '' ) ) {
					throw new RuntimeException( 'secret' );
				}
				return array( 'ok' => false, 'message' => 'Which Alex?' );
			};
			return $caps + array(
				'thing.give'  => array( 'callback' => $did, 'preview' => $preview ) + $row,
				'thing.plain' => array( 'callback' => $did ) + $row,
				'thing.read'  => array( 'callback' => $did, 'preview' => $preview, 'side_effect' => false ) + $row,
				'estimate.send'   => array( 'callback' => static function () { return array( 'success' => true, 'message' => 'It was sent.', 'number' => '1042' ); }, 'preview' => static function ( $a ) use ( $ran ) {
					$ran['asked'] = $a;
					return array( 'ok' => true, 'args' => array( 'estimate_number' => '1042' ), 'what' => 'email estimate #1042 to Alex Example', 'lines' => array() );
				} ) + $row,
				'estimate.lookup' => array( 'callback' => static function () use ( $ran ) { return array( 'success' => true ) + (array) $ran['found']; }, 'side_effect' => false ) + $row,
			);
		};
		ZDZ_Capabilities::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters']['zdz_register_capabilities'], $GLOBALS['zdz_test_user_roles'][8], $GLOBALS['zdz_test_current_user'] );
		ZDZ_Capabilities::flush();
	}

	private static function say( string $verb, array $args ): string {
		return ZANA_Actions::process( '[ZDZ_ACTION]' . json_encode( array( 'verb' => $verb, 'args' => $args ) ) . '[/ZDZ_ACTION]', array( 'user_id' => 8, 'session_id' => 3 ) );
	}

	public function test_the_card_shows_what_the_app_says_it_would_do(): void {
		$out = self::say( 'thing.give', array( 'assignee' => 'Sam', 'leads' => array( 12, 99 ), 'user_id' => 1 ) );
		$this->assertStringStartsWith( "I can assign 1 lead to Sam Example. Nothing has happened yet: press Confirm to do it.\n- Avery (ZDZ_CONFIRM) Example, Northtown\n[ZDZ_CONFIRM:", $out );
		$this->assertSame( 8, $this->ran['asked']['user_id'], 'the signed-in person, never one that was sent' );
		$this->assertFalse( isset( $this->ran['did'] ), 'nothing has happened' );
		preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]+)/', $out, $m );
		$this->assertSame( array( 'assignee' => 'Sam Example', 'assignee_id' => 5, 'leads' => array( 12 ) ), ZANA_Actions::get_row( 8, 3, $m[1] )['args'], 'what was shown is what is held' );
	}

	public function test_a_letter_stands_as_it_is_written(): void {
		$out = self::say( 'thing.give', array( 'assignee' => 'letter' ) );
		$this->assertStringContainsString( "- Subject: Hello\n\n> Hi Casey,\n> \n> see you (ZDZ_CONFIRM) soon.\n> long ", $out );
		$this->assertSame( 400, substr_count( $out, 'long' ), 'all of it, for all of it would go out' );
		$this->assertStringContainsString( "long\n\n[ZDZ_CONFIRM:", $out );
		$out = self::say( 'thing.give', array( 'assignee' => 'long letter' ) );
		$this->assertLessThan( 800, substr_count( $out, 'long' ) );
		$this->assertMatchesRegularExpression( '/long?\n\nThe letter goes on: 1\d{3} more characters are not shown here\. Open it in its app to read all of it\.\n\n\[ZDZ_CONFIRM:/', $out, 'one longer than a card is cut, and says so' );
	}

	public function test_a_question_back_is_the_answer_and_there_is_no_card(): void {
		$this->assertSame( "Which Alex?\n\n", self::say( 'thing.give', array( 'assignee' => 'Alex' ) ) );
		$broken = self::say( 'thing.give', array( 'assignee' => 'boom' ) );
		$this->assertStringContainsString( 'nothing was changed', $broken );
		$this->assertStringNotContainsString( 'secret', $broken );
		$this->assertStringNotContainsString( 'ZDZ_CONFIRM', $broken );
	}

	public function test_a_verb_without_one_is_confirmed_as_it_was_asked(): void {
		$this->assertNull( ZDZ_Capabilities::get( 'thing.plain' )['preview'] );
		$this->assertNull( ZDZ_Capabilities::get( 'thing.read' )['preview'], 'a read has nothing to preview' );
		$this->assertStringContainsString( "- Assignee: Sam\n", self::say( 'thing.plain', array( 'assignee' => 'Sam' ) ) );
	}

	/** "Send to customer" on an estimate's card asks for the same change a sentence would, and the press names the estimate. */
	public function test_a_button_of_a_card_is_held_like_a_sentence(): void {
		$was             = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {
			public $options = 'wp_options';
			public $prefix  = 'wp_';
			public function prepare( $sql, ...$a ) { return $sql; }
			public function query( $sql ) { return 1; }
			public function insert( ...$a ) { return 1; }
		};
		$out = ZANA_Actions::from_page( 8, 3, 'estimate.send', array( 'estimate_number' => '1042', 'user_id' => 1 ) );
		$this->assertStringStartsWith( 'I can email estimate #1042 to Alex Example. Nothing has happened yet: press Confirm to do it.', $out );
		$this->assertSame( 8, $this->ran['asked']['user_id'] );
		preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]+)\]$/', $out, $m );
		$r               = ZANA_Actions::confirm( 8, 3, $m[1] );
		$GLOBALS['wpdb'] = $was;
		$this->assertTrue( $r['success'] );
		$this->assertSame( array( 'kind' => 'estimate', 'number' => '1042' ), $r['document'] );
		foreach ( array( array( 8, 3, 'thing.give' ), array( 8, 3, 'estimate.lookup' ), array( 8, 0, 'estimate.send' ), array( 0, 3, 'estimate.send' ) ) as $no ) {
			$this->assertSame( '', ZANA_Actions::from_page( $no[0], $no[1], $no[2], array() ), json_encode( $no ) );
		}
		$this->assertSame( '', ZANA_Actions::from_page( 8, 3, 'estimate.send', array( 'x' => str_repeat( 'y', ZANA_Actions::MAX_ARGS ) ) ) );
	}

	public function test_the_numbers_of_listed_documents_open_and_one_alone_opens_by_itself(): void {
		$doc = static function ( $kind, $n ) { return array( 'kind' => $kind, 'number' => $n ); };
		$this->ran['found'] = array( 'message' => "- Estimate #1042 - Alex\n- Invoice #104 - Alex, for #1042", 'documents' => array( $doc( 'estimate', '1042' ), $doc( 'invoice', '104' ), $doc( 'invoice', 'a" b' ), $doc( 'estimate', '7' ) ) );
		$out = self::say( 'estimate.lookup', array() );
		$this->assertStringContainsString( '- Estimate <a href="#" data-zana-doc-kind="estimate" data-zana-doc-number="1042">#1042</a> - Alex', $out );
		$this->assertStringContainsString( '- Invoice <a href="#" data-zana-doc-kind="invoice" data-zana-doc-number="104">#104</a> - Alex, for #1042', $out );
		$this->ran['found'] = array( 'message' => '- Estimate #1042 - Alex', 'documents' => array( $doc( 'estimate', '1042' ) ) );
		$this->assertStringContainsString( '<a href="#" data-zana-doc-kind="estimate" data-zana-doc-number="1042" data-zana-doc-open="1">#1042</a>', self::say( 'estimate.lookup', array() ) );
		$this->ran['found'] = array( 'message' => 'I found nothing for "Alex #1042".', 'documents' => array() );
		$this->assertStringNotContainsString( '<a', self::say( 'estimate.lookup', array() ) );
	}

	public function test_nobody_gets_a_preview_of_what_they_may_not_do(): void {
		$GLOBALS['zdz_test_user_roles'][8] = array( 'zdz_general' );
		$this->assertStringNotContainsString( 'ZDZ_CONFIRM', self::say( 'thing.give', array( 'assignee' => 'Sam' ) ) );
		$this->assertFalse( isset( $this->ran['asked'] ), 'the app is not even asked' );
	}
}
