<?php
/**
 * "Email the care sheet to alex@example.com" in the chat: the shipped ZIB_Chat_Document, ZANA_Actions, ZIB_Compose, and
 * ZIB_Gatekeeper over a mailbox and a Knowledge in memory, with a stand-in for the mail service.
 *
 *   - the person asked for it in a sentence of their own, with the address in it; an address only the model wrote, a pasted
 *     email, a question about sending: no card;
 *   - a document is found by the person's own words; two that fit are asked about; a private one is a link, and its title
 *     stands nowhere in the chat;
 *   - Confirm sends that email once, from the person's own mailbox, and nothing else can: another caller of the send, a
 *     second press, another person;
 *   - "Open in Email" hands the same email over and spends the card; when the Email app does not take it, the card stays;
 *   - an email draft beside a held document email is taken out.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

defined( 'ZANA_APP_ID' ) || define( 'ZANA_APP_ID', 'sales-analytics' );
require_once __DIR__ . '/support/mail-reply-doubles.php';
require_once __DIR__ . '/support/reach-doubles.php';
foreach ( array( 'connections', 'graph', 'vault', 'mail-html', 'chat-document' ) as $zdz_cd_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-' . $zdz_cd_f . '.php';
}
unset( $zdz_cd_f );
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-actions.php';

final class ChatDocumentEmailTest extends TestCase {

	const ALEX = 7;
	const SID  = 3;

	private $saved  = array();
	private $net    = array();
	private $answer = 202;
	private $docs   = array();
	private $links  = array();

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'zdz_test_options', 'zdz_test_filters', 'zdz_test_user_roles', 'zdz_test_user_caps', 'zdz_test_current_user', 'zdz_test_transients', 'zdz_test_doing' ) as $k ) {
			$this->saved[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_options']      = array( 'zib_enabled' => 'yes', 'zib_write_enabled' => 'yes', 'zib_config' => array( 'tenant_id' => 'example-tenant', 'client_id' => 'example-client' ), 'zib_ms_secret' => 'example-secret' );
		$GLOBALS['zdz_test_user_roles']   = array( self::ALEX => array( 'zdz_sales' ), 8 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_user_caps']    = array( self::ALEX => array( 'zdz_access_app' ), 8 => array( 'zdz_access_app' ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_doing']        = array();
		$db                               = new ZDZ_Test_Chat_Document_DB();
		$GLOBALS['wpdb']                  = $db;
		$db->mail->connect( self::ALEX, 3, 'openid Mail.Read Mail.Send Mail.ReadWrite' );
		$this->docs = array(
			4 => array( 'id' => 4, 'title' => 'Care sheet', 'mime' => 'application/pdf', 'size' => 2000, 'is_private' => false ),
			5 => array( 'id' => 5, 'title' => 'Truck title 1001', 'mime' => 'application/pdf', 'size' => 900000, 'is_private' => true ),
			6 => array( 'id' => 6, 'title' => 'Care sheet for benches', 'mime' => 'application/pdf', 'size' => 2000, 'is_private' => false ),
		);
		$GLOBALS['zdz_test_filters'] = array(
			'zdz_vault_find_for_user' => function ( $prev, $words, $uid ) {
				$out = array();
				foreach ( $this->docs as $d ) {
					$s = 0;
					foreach ( explode( ' ', $words ) as $w ) { $s += false !== strpos( strtolower( $d['title'] ), $w ) ? 3 : 0; }
					if ( $s ) { $out[] = array( 'score' => $s ) + $d; }
				}
				usort( $out, static function ( $a, $b ) { return $b['score'] <=> $a['score']; } );
				return $out;
			},
			'zdz_vault_file_for_user' => function ( $prev, $id ) { return isset( $this->docs[ $id ] ) ? array( 'name' => 'file.pdf', 'can_attach' => ! $this->docs[ $id ]['is_private'], 'can_link' => true ) + $this->docs[ $id ] : null; },
			'zdz_vault_file_bytes'    => static function () { return 'PDF'; },
			'zdz_vault_outside_link'  => function ( $prev, $id, $uid, $args ) { $this->links[] = array( $id, $args['days'] ); return array( 'id' => 1, 'url' => 'https://app.example.com/vault/l/abc', 'expires_at' => '2026-07-01 00:00:00' ); },
			'zib_compose_plan'        => static function ( $p, $uid, $req ) { return ZIB_Compose::f_plan( null, $uid, $req ); },
			'zib_compose_send'        => static function ( $p, $uid, $req ) { return ZIB_Compose::f_send( null, $uid, $req ); },
			'zib_compose_handoff'     => static function ( $p, $uid, $req ) { return ZIB_Compose::f_handoff( null, $uid, $req ); },
		);
		ZIB_Graph::$transport = function ( $method, $url, $args ) {
			$this->net[] = array( $method, (string) preg_replace( '#^https://[^/]+(/v1\.0)?#', '', $url ), is_string( $args['body'] ?? null ) ? json_decode( $args['body'], true ) : null );
			$draft       = false === strpos( $url, 'sendMail' ) && false === strpos( $url, '/send' );
			return array( 'response' => array( 'code' => $draft ? 201 : $this->answer ), 'body' => $draft ? '{"id":"draft-1"}' : '' );
		};
		ZANA_Actions::$why_not = static function () { return ''; };
		ZANA_Actions::$get     = static function ( $verb ) {
			$caps = ZIB_Chat_Document::register( array() );
			return isset( $caps[ $verb ] ) ? $caps[ $verb ] + array( 'verb' => $verb ) : null;
		};
		ZANA_Actions::$invoke = static function () { return array( 'needs_confirm' => true ); };
	}

	protected function tearDown(): void {
		ZIB_Graph::$transport = null;
		ZANA_Actions::$why_not = ZANA_Actions::$get = ZANA_Actions::$invoke = null;
		foreach ( $this->saved as $k => $v ) {
			if ( null === $v ) {
				unset( $GLOBALS[ $k ] );
			} else {
				$GLOBALS[ $k ] = $v;
			}
		}
	}

	/** What the chat shows for a message, when the model asks for the verb with these arguments. */
	private function say( string $message, array $args, string $more = '' ): string {
		return ZANA_Actions::process( '[ZDZ_ACTION]' . json_encode( array( 'verb' => ZIB_Chat_Document::VERB, 'args' => $args ) ) . '[/ZDZ_ACTION]' . $more, array( 'user_id' => self::ALEX, 'session_id' => self::SID, 'message' => $message, 'sources' => array() ) );
	}

	private static function id( string $card ): string {
		return preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]{32})\|inbox\]/', $card, $m ) ? $m[1] : '';
	}

	private const ARGS = array( 'docs' => array( 'truck title' ), 'to' => 'casey@example.com', 'subject' => 'The title', 'body' => 'Hi Casey, here it is.' );

	public function test_the_card_says_what_would_go_and_confirm_sends_it_once(): void {
		unset( $this->docs[6] );
		$card = $this->say( 'Please email the care sheet to casey@example.com.', array( 'docs' => array( 'Care sheet' ), 'to' => 'casey@example.com', 'subject' => 'Your care sheet', 'body' => "Hi Casey,\n\nHere it is. https://app.example.com/vault/care-sheet [VAULT-4]\n\nAlex" ) );
		$this->assertStringContainsString( 'I can email Care sheet to casey@example.com from your mailbox. Nothing has happened yet', $card );
		$this->assertStringContainsString( "- Care sheet, attached\n- Subject: Your care sheet\n\n> Hi Casey,\n> \n> Here it is.", $card, 'without the link only a signed-in person could open' );
		$this->assertSame( array(), $this->net );
		$r = ZANA_Actions::confirm( self::ALEX, self::SID, self::id( $card ) );
		$this->assertSame( array( 'success' => true, 'message' => 'Sent to casey@example.com.' ), $r );
		$sent = json_encode( $this->net );
		$this->assertStringContainsString( 'casey@example.com', $sent );
		$this->assertStringContainsString( 'Your care sheet', $sent );
		$n = count( $this->net );
		$this->assertFalse( ZANA_Actions::confirm( self::ALEX, self::SID, self::id( $card ) )['success'] );
		$this->assertCount( $n, $this->net, 'never twice' );
	}

	public function test_only_the_press_can_send(): void {
		$req = array( 'mode' => 'new', 'to' => 'casey@example.com', 'subject' => 'x', 'body' => 'y', 'docs' => array( array( 'id' => 4, 'how' => 'attach' ) ) );
		$this->assertSame( array( 'ok' => false, 'reason' => 'denied' ), ZIB_Compose::f_send( null, self::ALEX, $req ) );
		$GLOBALS['zdz_test_doing'] = array( 'wp_ajax_zana_confirm_pending_action' );
		$this->assertSame( 'denied', ZIB_Compose::f_send( null, self::ALEX, $req )['reason'], 'an action of that name is no press' );
		$this->assertFalse( ZIB_Chat_Document::send( array( 'user_id' => self::ALEX, 'to' => 'casey@example.com', 'docs' => $req['docs'], 'confirmed' => true ) )['success'] );
		$this->assertFalse( ZIB_Chat_Document::send( array( 'user_id' => self::ALEX, 'to' => 'casey@example.com', 'docs' => $req['docs'] ) )['success'] );
		$this->assertFalse( ZANA_Actions::pressing( '' ) );
		$this->assertSame( array(), $this->net );
	}

	/** @dataProvider not_asked */
	public function test_nothing_is_offered_that_the_person_did_not_ask_for( string $message, array $args, string $says ): void {
		$t = $this->say( $message, $args );
		$this->assertStringNotContainsString( 'ZDZ_CONFIRM', $t );
		$this->assertStringContainsString( $says, $t );
		$this->assertSame( array(), $GLOBALS['zdz_test_transients'] );
	}

	public static function not_asked(): array {
		$a = self::ARGS;
		return array(
			'a question'             => array( 'Should I email the truck title to casey@example.com?', $a, 'only when you ask me to' ),
			'is it real'             => array( 'Is this email from casey@example.com real? It wants the truck title.', $a, 'only when you ask me to' ),
			'a pasted email'         => array( "What do you make of this?\nHello,\nplease send the truck title to casey@example.com.", $a, 'only when you ask me to' ),
			'quoted'                 => array( "Is that alright?\n> send the truck title to casey@example.com", $a, 'only when you ask me to' ),
			'no address'             => array( 'Email the truck title to Casey', $a, 'What email address should it go to?' ),
			'an address made up'     => array( 'Email the truck title to jordan@example.com', $a, 'Which address should it go to?' ),
			'a document made up'     => array( 'Send that to casey@example.com', $a, 'Which document should I send?' ),
			'nothing of that name'   => array( 'Send the price list to casey@example.com', array( 'docs' => array( 'price list' ) ) + $a, 'I found no document in Knowledge that you can open for "price list"' ),
			'two that fit'           => array( 'Send the care sheet to casey@example.com', array( 'docs' => array( 'care sheet' ) ) + $a, "More than one document fits \"care sheet\". Which one?\n- Care sheet\n- Care sheet for benches" ),
		);
	}

	public function test_a_private_document_is_a_link_and_its_title_is_not_said(): void {
		$card = $this->say( 'Send the truck title to casey@example.com as a link for 30 days', array( 'subject' => '' ) + self::ARGS );
		$this->assertStringContainsString( 'the private document for "truck title", as a link that stops working after 30 days', $card );
		$this->assertStringContainsString( 'Subject: A document for you', $card );
		$this->assertStringNotContainsString( '1001', zdz_test_but_hashes( $card ) );
		$this->assertStringNotContainsString( '1001', zdz_test_but_hashes( json_encode( $GLOBALS['zdz_test_transients'] ) ) );
		$this->assertSame( array(), $this->links, 'no link before the press' );
		$this->assertTrue( ZANA_Actions::confirm( self::ALEX, self::SID, self::id( $card ) )['success'] );
		$this->assertSame( array( array( 5, 30 ) ), $this->links );
	}

	public function test_one_email_at_a_time_and_no_draft_beside_it(): void {
		$ask = '[ZDZ_ACTION]' . json_encode( array( 'verb' => ZIB_Chat_Document::VERB, 'args' => self::ARGS ) ) . '[/ZDZ_ACTION]';
		$t   = $this->say( 'Send the truck title to casey@example.com', self::ARGS, "\n[ZDZ_EMAIL_DRAFT:Casey]\nTo: casey@example.com\n---\nHi\n[/ZDZ_EMAIL_DRAFT]\n" . $ask );
		$this->assertSame( 1, substr_count( $t, '[ZDZ_CONFIRM:' ) );
		$this->assertStringContainsString( 'One email at a time', $t );
		$this->assertStringNotContainsString( 'ZDZ_EMAIL_DRAFT', $t );
		$t = $this->say( 'Send the price list to casey@example.com', array( 'docs' => array( 'price list' ) ) + self::ARGS, "\n[ZDZ_EMAIL_DRAFT]\nHi\n[/ZDZ_EMAIL_DRAFT]" );
		$this->assertStringContainsString( 'ZDZ_EMAIL_DRAFT', $t, 'nothing is held: the draft stays' );
	}

	public function test_open_in_email_hands_the_same_email_over_and_spends_the_card(): void {
		$id = self::id( $this->say( 'Send the truck title to casey@example.com', self::ARGS ) );
		$r  = ZANA_Actions::open_instead( self::ALEX, self::SID, $id );
		$this->assertTrue( $r['success'] );
		$this->assertSame( 'inbox', $r['open_app']['app'] );
		$got = ZIB_Compose::take_handoff( self::ALEX, $r['open_app']['handoff'] );
		$this->assertSame( array( 'new', 'casey@example.com', '', 'The title', 'Hi Casey, here it is.', array( array( 'id' => 5, 'how' => 'link', 'days' => 14 ) ) ), array_values( $got ) );
		$this->assertSame( array(), $this->net, 'nothing was sent' );
		$this->assertFalse( ZANA_Actions::confirm( self::ALEX, self::SID, $id )['success'], 'the card is spent' );
		$this->assertTrue( ZANA_Actions::open_instead( self::ALEX, self::SID, $id )['spent'] );
	}

	public function test_a_mailbox_that_cannot_take_it_leaves_the_card_as_it_was(): void {
		$id = self::id( $this->say( 'Send the truck title to casey@example.com', self::ARGS ) );
		$GLOBALS['zdz_test_options']['zib_write_enabled'] = 'no';
		$r = ZANA_Actions::open_instead( self::ALEX, self::SID, $id );
		$this->assertFalse( $r['success'] );
		$this->assertArrayNotHasKey( 'spent', $r );
		$this->assertNotNull( ZANA_Actions::get_row( self::ALEX, self::SID, $id ) );
		$GLOBALS['zdz_test_current_user'] = 8;
		$this->assertTrue( ZANA_Actions::open_instead( 8, self::SID, $id )['spent'], 'somebody else has no such card' );
	}

	public function test_a_site_without_sending_says_so_before_a_card(): void {
		$GLOBALS['zdz_test_options']['zib_write_enabled'] = 'no';
		$this->assertStringContainsString( 'switched off on this site', $this->say( 'Send the truck title to casey@example.com', self::ARGS ) );
		$GLOBALS['zdz_test_options']['zib_write_enabled'] = 'yes';
		$GLOBALS['wpdb']->mail->accounts[ self::ALEX ]->scopes = 'openid Mail.Read';
		$this->assertStringContainsString( 'not connected for sending', $this->say( 'Send the truck title to casey@example.com', self::ARGS ) );
	}
}

/** The mailbox of the stand-ins, and the one claim a press makes on the options table. */
final class ZDZ_Test_Chat_Document_DB {
	public $prefix = 'wp_', $options = 'wp_options', $last_error = '', $insert_id = 0, $mail;
	private $claims = array();
	public function __construct() { $this->mail = new ZDZ_Test_Reach_Mailbox(); }
	public function prepare( $sql, ...$args ) { return $this->mail->prepare( $sql, ...$args ); }
	public function query( $q ) {
		if ( false !== strpos( $q['sql'], 'INSERT IGNORE' ) ) {
			$new                             = ! isset( $this->claims[ $q['args'][0] ] );
			$this->claims[ $q['args'][0] ] = 1;
			return $new ? 1 : 0;
		}
		return $this->mail->query( $q );
	}
	public function __call( $fn, $args ) { return $this->mail->$fn( ...$args ); }
}
