<?php
/**
 * How this business's e-mails sound, and how one person's do (ZANA_Writing_Voice, the verb writing.voice_for), and the
 * pack key behind it (voice.yml email.voice, ZANA_Identity::plan_email_voice):
 *
 *   - the business's own text when it wrote one; else the assistant's lines and Core's plain floor; else the floor. A
 *     text too short to be a voice does not count, so there is always a voice;
 *   - the verb is for staff, needs no app, never the shared device, and asks nothing of an Ai;
 *   - a person's rules only when they are learned from, the ones for every draft first, never one earned only in
 *     messages or posts; their own sent e-mails never for an account in Privacy View;
 *   - the chat's instructions for an e-mail carry the business's voice only when it wrote one.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/assistant-doubles.php';

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}

$zdz_anv_root = dirname( __DIR__, 2 );
require_once $zdz_anv_root . '/zorderz/inc/class-zdz-business-profile.php';
require_once $zdz_anv_root . '/zorderz/inc/class-zdz-identity-pack.php';
require_once $zdz_anv_root . '/zorderz/inc/class-zdz-hierarchy.php';
require_once $zdz_anv_root . '/zorderz/inc/class-zdz-capabilities.php';
require_once $zdz_anv_root . '/zorderz/inc/class-zdz-privacy-view.php';
foreach ( array( 'allowance', 'llm-client', 'prompt-builder', 'user-memory', 'style-memory', 'writing-voice', 'identity' ) as $zdz_anv_f ) {
	require_once $zdz_anv_root . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_anv_f . '.php';
}

final class AssistantWritingVoiceTest extends TestCase {

	const ALEX   = 51;   // an administrator
	const CASEY  = 52;   // sales staff
	const JORDAN = 53;   // a viewer
	const ROBIN  = 54;   // staff in Privacy View
	const SHARED = 55;   // the shared device

	/** What the Email app was asked. */
	private $asked = array();

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_users'] );
		$GLOBALS['zdz_test_user_roles'] = array(
			self::ALEX   => array( 'administrator' ),
			self::CASEY  => array( 'zdz_sales' ),
			self::JORDAN => array( 'zdz_tech' ),
			self::ROBIN  => array( 'zdz_sales' ),
			self::SHARED => array( 'zdz_general' ),
		);
		$GLOBALS['zdz_test_user_caps']    = array();
		$GLOBALS['zdz_test_user_names']   = array( self::ALEX => 'Alex Example', self::CASEY => 'Casey Example', self::ROBIN => 'Robin' );
		$GLOBALS['zdz_test_user_meta'][ self::ROBIN ]['zdz_privacy_view'] = '1';
		$GLOBALS['zdz_test_current_user'] = self::CASEY;
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities']   = array( 'ZANA_Writing_Voice', 'register' );
		$GLOBALS['zdz_test_filters']['zdz_capability_annotations']  = array( 'ZANA_Writing_Voice', 'annotate' );
		ZDZ_Business_Profile::flush();
		ZDZ_Privacy_View::flush();
		ZDZ_Capabilities::flush();
		$this->asked                  = array();
		ZANA_Writing_Voice::$examples = function ( $uid, $topic, $limit ) {
			$this->asked[] = array( $uid, $topic, $limit );
			return array( 'ok' => true, 'examples' => array(
				array( 'subject' => 'Your visit', 'body' => 'Hi Riley, see you on Friday.' ),
				array( 'subject' => 'Empty', 'body' => '  ' ),
				'not an e-mail',
				array( 'body' => 'Hi Sam, all set.' ),
				array( 'subject' => 'Three', 'body' => 'Three.' ),
				array( 'subject' => 'Four', 'body' => 'Four.' ),
			) );
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_roles'],
			$GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_user_names'], $GLOBALS['zdz_test_current_user'] );
		ZANA_Writing_Voice::$examples = null;
		ZDZ_Business_Profile::flush();
		ZDZ_Privacy_View::flush();
		ZDZ_Capabilities::flush();
	}

	private static function text( int $n = 240 ): string {
		return substr( 'Greet by first name. ' . str_repeat( 'Plain words. ', 40 ), 0, $n );
	}

	/* ── the business's voice ─────────────────────────────────────────────── */

	public function test_there_is_always_a_voice(): void {
		list( $v, $state ) = ZANA_Writing_Voice::voice();
		$this->assertSame( 'fallback', $state );
		$this->assertSame( ZANA_Writing_Voice::floor(), $v );
		$this->assertGreaterThanOrEqual( ZANA_Writing_Voice::VOICE_MIN, mb_strlen( $v ) );
		$this->assertStringContainsString( 'and the business\'s name.', $v );

		$GLOBALS['zdz_test_options']['zana_voice'] = array( 'name' => 'Robin', 'lines' => array( 'Be brief.' ) );
		list( $v, $state ) = ZANA_Writing_Voice::voice();
		$this->assertSame( 'partial', $state );
		$this->assertSame( "How this business sounds:\n- Be brief.\n\n" . ZANA_Writing_Voice::floor(), $v, 'its lines, then the floor' );

		$GLOBALS['zdz_test_options'][ ZANA_Writing_Voice::OPTION ] = "  " . self::text() . "\n";
		$this->assertSame( array( trim( self::text() ), 'full' ), ZANA_Writing_Voice::voice() );
		foreach ( array( 'Too short to be a voice.', array( 'x' ), str_repeat( ' ', 400 ), false ) as $bad ) {
			$GLOBALS['zdz_test_options'][ ZANA_Writing_Voice::OPTION ] = $bad;
			$this->assertSame( 'partial', ZANA_Writing_Voice::voice()[1], 'not a voice: ' . json_encode( $bad ) );
		}
	}

	public function test_the_floor_signs_with_the_business_and_names_nobody(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'identity' => array( 'trading_name' => 'Example Co' ) );
		ZDZ_Business_Profile::flush();
		$this->assertStringContainsString( 'Sign with the sender\'s first name, then Example Co on the next line.', ZANA_Writing_Voice::floor() );
	}

	public function test_a_filter_may_replace_the_voice_but_never_empty_it(): void {
		$seen = array();
		$GLOBALS['zdz_test_filters']['zana_house_voice_prompt'] = function ( $v, $state ) use ( &$seen ) {
			$seen[] = $state;
			return self::text( 300 );
		};
		$this->assertSame( array( trim( self::text( 300 ) ), 'full' ), ZANA_Writing_Voice::voice() );
		$this->assertSame( array( 'fallback' ), $seen );
		$GLOBALS['zdz_test_options'][ ZANA_Writing_Voice::OPTION ] = self::text();
		foreach ( array( '', 'Be nice.', null, array() ) as $bad ) {
			$GLOBALS['zdz_test_filters']['zana_house_voice_prompt'] = function () use ( $bad ) { return $bad; };
			$this->assertSame( array( ZANA_Writing_Voice::floor(), 'fallback' ), ZANA_Writing_Voice::voice() );
		}
	}

	/* ── the verb ─────────────────────────────────────────────────────────── */

	public function test_the_verb_is_for_staff_and_never_the_shared_device(): void {
		$c = ZDZ_Capabilities::get( 'writing.voice_for' );
		$this->assertSame( array( 'staff', false, false, false, false ), array( $c['tier'], $c['kiosk'], $c['kiosk_bounded'], $c['side_effect'], $c['needs_app'] ) );
		foreach ( array( self::ALEX => '', self::CASEY => '', self::ROBIN => '', self::JORDAN => 'tier', self::SHARED => 'kiosk', 0 => 'signed_out' ) as $uid => $why ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			$r = ZDZ_Capabilities::invoke( 'writing.voice_for', array( 'topic' => 'x' ) );
			$this->assertSame( $why, (string) ( $r['reason'] ?? '' ), 'user ' . $uid );
			$this->assertSame( '' !== $why, ! empty( $r['denied'] ), 'user ' . $uid );
			$this->assertSame( '' === $why, isset( $r['voice'] ), 'user ' . $uid );
		}
		// asked directly, the verb refuses the same people
		$this->assertSame( 'signed_out', ZANA_Writing_Voice::from_capability( array() )['reason'] );
		$this->assertSame( 'kiosk', ZANA_Writing_Voice::from_capability( array( 'user_id' => self::SHARED ) )['reason'] );
		$this->assertSame( 'kiosk', ZANA_Writing_Voice::from_capability( array( 'user_id' => self::CASEY, 'is_kiosk' => true ) )['reason'] );
	}

	public function test_what_the_verb_gives(): void {
		ZANA_Style_Memory::add_rule( self::CASEY, 'customer', 'No exclamation marks.' );
		ZANA_Style_Memory::add_rule( self::CASEY, 'staff', 'First names only, no titles.' );
		ZANA_Style_Memory::add_rule( self::CASEY, 'all', 'Write plainly.' );
		$rules   = ZANA_Style_Memory::rules( self::CASEY );
		$rules[] = array( 'id' => 'aaaaaaaaaa', 'audience' => 'customer', 'rule' => 'Two short lines at most.', 'source' => 'learned', 'kind' => 'dm' );
		$rules[] = array( 'id' => 'bbbbbbbbbb', 'audience' => 'customer', 'rule' => 'Say when we arrive.', 'source' => 'learned', 'kind' => 'email' );
		$GLOBALS['zdz_test_user_meta'][ self::CASEY ][ ZANA_Style_Memory::META_RULES ] = $rules;
		$r = ZDZ_Capabilities::invoke( 'writing.voice_for', array( 'topic' => "  <b>Rugs</b>\n for a visit " . str_repeat( 'x', 200 ), 'user_id' => self::ALEX ) );
		$this->assertSame( array( 'success', 'verb', 'source', 'voice', 'voice_state', 'rules', 'examples', 'first_name', 'learning' ), array_keys( $r ) );
		$this->assertTrue( $r['success'] );
		$this->assertSame( 'fallback', $r['voice_state'] );
		$this->assertSame( array( 'Write plainly.', 'No exclamation marks.', 'Say when we arrive.' ), $r['rules'], 'for every draft first, then for customers; not one earned in messages' );
		$this->assertSame( array( array( 'subject' => 'Your visit', 'body' => 'Hi Riley, see you on Friday.' ), array( 'subject' => '', 'body' => 'Hi Sam, all set.' ), array( 'subject' => 'Three', 'body' => 'Three.' ) ), $r['examples'] );
		$this->assertSame( 'Casey', $r['first_name'] );
		$this->assertTrue( $r['learning'] );
		$this->assertSame( self::CASEY, $this->asked[0][0], 'the signed-in person\'s own, whoever a caller names' );
		$this->assertSame( ZANA_Writing_Voice::TOPIC_MAX, mb_strlen( $this->asked[0][1] ) );
		$this->assertSame( 0, strpos( $this->asked[0][1], 'Rugs for a visit x' ) );
		$this->assertSame( array( 'Write plainly.' ), ZDZ_Capabilities::invoke( 'writing.voice_for', array( 'audience' => 'all' ) )['rules'] );
		$this->assertCount( 3, ZDZ_Capabilities::invoke( 'writing.voice_for', array( 'audience' => 'somebody' ) )['rules'], 'any other audience reads as customers' );
	}

	public function test_privacy_view_and_learning_off_give_no_rules_and_no_examples(): void {
		$GLOBALS['zdz_test_current_user'] = self::ROBIN;
		$GLOBALS['zdz_test_user_meta'][ self::ROBIN ][ ZANA_Style_Memory::META_RULES ] = array( array( 'id' => 'aaaaaaaaaa', 'audience' => 'all', 'rule' => 'Write plainly.', 'source' => 'added' ) );
		$r = ZDZ_Capabilities::invoke( 'writing.voice_for' );
		$this->assertSame( array( array(), array(), false ), array( $r['rules'], $r['examples'], $r['learning'] ) );
		$this->assertSame( array(), $this->asked, 'their mailbox is not even asked' );
		$GLOBALS['zdz_test_current_user'] = self::CASEY;
		$GLOBALS['zdz_test_options'][ ZANA_Style_Memory::OPTION ] = '0';
		ZANA_Style_Memory::add_rule( self::CASEY, 'all', 'Write plainly.' );
		$r = ZDZ_Capabilities::invoke( 'writing.voice_for' );
		$this->assertSame( array( array(), false ), array( $r['rules'], $r['learning'] ) );
	}

	public function test_an_email_app_that_fails_or_says_no_gives_no_examples(): void {
		foreach ( array( null, array( 'ok' => false, 'examples' => array( array( 'body' => 'x' ) ) ), array( 'ok' => true ), 'broken' ) as $a ) {
			ZANA_Writing_Voice::$examples = function () use ( $a ) { return $a; };
			$this->assertSame( array(), ZANA_Writing_Voice::examples_for( self::CASEY, 'x' ) );
		}
		ZANA_Writing_Voice::$examples = function () { throw new RuntimeException( 'down' ); };
		$this->assertSame( array(), ZANA_Writing_Voice::examples_for( self::CASEY, 'x' ) );
	}

	public function test_a_first_name_is_a_name(): void {
		$this->assertSame( 'Alex', ZANA_Writing_Voice::first_name( self::ALEX ) );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['first_name'] = ' Devin ';
		$this->assertSame( 'Devin', ZANA_Writing_Voice::first_name( self::ALEX ) );
		unset( $GLOBALS['zdz_test_user_meta'][ self::ALEX ] );
		$GLOBALS['zdz_test_user_names'][ self::ALEX ] = 'alex@example.com';
		$this->assertSame( '', ZANA_Writing_Voice::first_name( self::ALEX ), 'an address is not a name' );
		$this->assertSame( '', ZANA_Writing_Voice::first_name( 999 ) );
	}

	/* ── the chat's own drafts ────────────────────────────────────────────── */

	public function test_the_chat_carries_the_voice_only_when_the_business_wrote_one(): void {
		$this->assertSame( '', ZANA_Writing_Voice::chat_block() );
		$GLOBALS['zdz_test_options']['zana_voice'] = array( 'lines' => array( 'Be brief.' ) );
		$this->assertSame( '', ZANA_Writing_Voice::chat_block(), 'its lines are in the instructions already' );
		$GLOBALS['zdz_test_options'][ ZANA_Writing_Voice::OPTION ] = self::text();
		$b = ZANA_Writing_Voice::chat_block();
		$this->assertStringContainsString( 'never a change to the draft\'s format', $b );
		$this->assertStringContainsString( trim( self::text() ), $b );
		$inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/';
		foreach ( array( 'class-zana-routes.php', 'class-zana-mail-reply-route.php' ) as $f ) {
			$src = (string) file_get_contents( $inc . $f );
			$this->assertSame( 1, substr_count( $src, 'ZANA_Writing_Voice::chat_block()' ), $f );
			$this->assertLessThan( strpos( $src, 'ZANA_Writing_Voice::chat_block()' ), strpos( $src, 'ZANA_Compose::draft_rules()' ), $f . ': after the format it may not change' );
		}
	}

	/* ── the pack key ─────────────────────────────────────────────────────── */

	public function test_the_pack_key_takes_a_text_or_a_list_and_refuses_the_rest(): void {
		$p = ZANA_Identity::plan_email_voice( array( 'email.voice' => self::text( 260 ) . "\r\nLast line.\r\n" ) );
		$this->assertSame( array(), $p['refused'] );
		$this->assertSame( ZANA_Writing_Voice::OPTION, $p['writes'][0]['option'] );
		$this->assertSame( self::text( 260 ) . "\nLast line.", $p['writes'][0]['value'] );
		$list = array_fill( 0, 12, 'Short sentences, plain words.' );
		$p    = ZANA_Identity::plan_email_voice( array( 'email.voice' => $list ) );
		$this->assertSame( '- ' . implode( "\n- ", $list ), $p['writes'][0]['value'] );
		foreach ( array( 'Too short.', array( 'Too', 'short.' ), array_merge( $list, array( array( 'nested' ) ) ), str_repeat( 'x', ZANA_Writing_Voice::VOICE_MAX + 1 ), 42, null, array() ) as $bad ) {
			$p = ZANA_Identity::plan_email_voice( array( 'email.voice' => $bad ) );
			$this->assertSame( array( 'email.voice' ), array_column( $p['refused'], 'path' ), json_encode( $bad ) );
			$this->assertSame( array(), $p['writes'] );
		}
		$c = ZANA_Identity::register( array() );
		$this->assertSame( array( 'voice' => array( 'email.voice' ) ), $c['email-voice']['paths'] );
	}
}
