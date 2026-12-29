<?php
/**
 * Another app's Send from the person's own mailbox (the zib_app_send filter): the shipped ZIB_Compose, ZIB_Gatekeeper,
 * ZIB_Graph and ZIB_Vault over one person's mailbox in memory and a stand-in for the mail service.
 *
 *   - mail leaves a mailbox only inside the named app's own Send press, by the person signed in: anything else asking
 *     (another request, a cron, REST, the press's own shutdown, another person's id, an unknown app) is refused, logged,
 *     and nothing reaches the mail service;
 *   - one new email to one address: no cc, bcc, documents, attachments or reply; sizes capped;
 *   - an administrator allows sending first, and the person's grant includes it: the plan says "off" or "not-connected";
 *   - the answer is honest: "unsure" only when the email may have gone, never when the token failed first or the site
 *     itself stopped the request;
 *   - the desk alone may bring a layout, sent as the cleaner makes it; the plain words go when nothing is left of it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/mail-reply-doubles.php';
require_once __DIR__ . '/support/reach-doubles.php';
foreach ( array( 'connections', 'graph', 'vault', 'mail-html' ) as $zdz_reach_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-' . $zdz_reach_f . '.php';
}
unset( $zdz_reach_f );

final class InboxAppSendTest extends TestCase {

	const ALEX   = 7;
	const JORDAN = 8;
	const KIOSK  = 9;

	/** @var ZDZ_Test_Reach_Mailbox */
	private $db;
	/** @var array[] every request to the mail service: [method, path, decoded body, args] */
	private $net = array();
	/** @var array|WP_Error what the mail service answers a send */
	private $answer;
	private $saved = array();

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'zdz_test_options', 'zdz_test_filters', 'zdz_test_user_roles', 'zdz_test_user_caps', 'zdz_test_current_user', 'zdz_test_doing', 'zdz_test_home' ) as $k ) {
			$this->saved[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_options']      = array( 'zib_enabled' => 'yes', 'zib_write_enabled' => 'yes', 'zib_config' => array( 'tenant_id' => 'example-tenant', 'client_id' => 'example-client' ), 'zib_ms_secret' => 'example-secret' );
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_user_roles']   = array( self::ALEX => array( 'zdz_sales' ), self::JORDAN => array( 'zdz_sales' ), self::KIOSK => array( 'zdz_general' ) );
		$GLOBALS['zdz_test_user_caps']    = array_fill_keys( array( self::ALEX, self::JORDAN, self::KIOSK ), array( 'zdz_access_app' ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$GLOBALS['zdz_test_doing']        = array();
		$GLOBALS['zdz_test_home']         = 'https://app.example.com';
		$this->db = $GLOBALS['wpdb'] = new ZDZ_Test_Reach_Mailbox();
		$this->db->connect( self::ALEX, 3 );
		$this->db->connect( self::JORDAN, 4 );
		$this->db->connect( self::KIOSK, 5 );
		$this->net              = array();
		$this->answer           = self::http( 202 );
		ZIB_Graph::$transport = function ( $method, $url, $args ) {
			$this->net[] = array( $method, (string) preg_replace( '#^https://[^/]+(/v1\.0)?#', '', $url ), is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'], $args );
			return $this->answer;
		};
		if ( class_exists( 'ZDZ_Privacy_View' ) ) {
			ZDZ_Privacy_View::flush();
		}
	}

	protected function tearDown(): void {
		ZIB_Graph::$transport = null;
		foreach ( $this->saved as $k => $v ) {
			if ( null === $v ) {
				unset( $GLOBALS[ $k ] );
			} else {
				$GLOBALS[ $k ] = $v;
			}
		}
	}

	private static function http( int $code, string $body = '' ): array {
		return array( 'response' => array( 'code' => $code ), 'body' => $body );
	}

	private static function req( array $over = array() ): array {
		return $over + array( 'app' => 'leads', 'to' => 'casey@example.com', 'subject' => 'Your widgets', 'body' => "Hi Casey,\n\nYour widgets are three years old.\n\nAlex\n555-555-0142" );
	}

	/** The filter's handler inside these running hooks (the leads press by default). */
	private function send( $req, $doing = 'wp_ajax_zl_send_lead_email', $uid = self::ALEX ) {
		$this->net                 = array();
		$this->db->log             = array();
		$GLOBALS['zdz_test_doing'] = (array) $doing;
		$r                         = ZIB_Compose::f_app_send( null, $uid, $req );
		$GLOBALS['zdz_test_doing'] = array();
		return $r;
	}

	private function reason(): string {
		$l = end( $this->db->log );
		return $l ? (string) $l['reason'] : '';
	}

	private function message(): array {
		return (array) ( $this->net[0][2]['message'] ?? array() );
	}

	/* ── the press ───────────────────────────────────────────────────────── */

	public function test_the_three_presses_are_a_constant_and_nothing_else_is_one(): void {
		$this->assertSame( array(
			'leads'     => 'wp_ajax_zl_send_lead_email',
			'estimates' => 'wp_ajax_zest_reach_send',
			'desk'      => 'wp_ajax_zest_desk_email',
		), ZIB_Compose::APP_PRESS );
		foreach ( ZIB_Compose::APP_PRESS as $app => $hook ) {
			$GLOBALS['zdz_test_doing'] = array( $hook );
			foreach ( array_keys( ZIB_Compose::APP_PRESS ) as $other ) {
				$this->assertSame( $app === $other, ZIB_Compose::app_press( $other ), "$other inside $hook" );
			}
			$this->assertFalse( ZIB_Compose::app_press( '' ) );
			$this->assertFalse( ZIB_Compose::app_press( 'chat' ) );
			$GLOBALS['zdz_test_doing'] = array( $hook, 'shutdown' );
			$this->assertFalse( ZIB_Compose::app_press( $app ), 'a shutdown callback of the same request is no press' );
		}
	}

	public function test_inside_the_press_one_email_goes_from_the_persons_own_mailbox(): void {
		$r = $this->send( self::req() );
		$this->assertSame( array( 'ok' => true ), $r );
		$this->assertCount( 1, $this->net );
		$this->assertSame( array( 'POST', '/me/sendMail' ), array_slice( $this->net[0], 0, 2 ) );
		$this->assertSame( 'Bearer token-3', $this->net[0][3]['headers']['Authorization'], 'their own account' );
		$m = $this->message();
		$this->assertSame( array( array( 'emailAddress' => array( 'address' => 'casey@example.com' ) ) ), $m['toRecipients'] );
		$this->assertArrayNotHasKey( 'ccRecipients', $m );
		$this->assertArrayNotHasKey( 'bccRecipients', $m );
		$this->assertSame( 'Your widgets', $m['subject'] );
		$this->assertSame( array( 'contentType' => 'HTML', 'content' => ZIB_Compose::text_html( self::req()['body'] ) ), $m['body'], 'the words as the Email app sends them' );
		$this->assertCount( 1, $this->db->log );
		$l = $this->db->log[0];
		$this->assertSame( array( 'owner_send', 'allow', 'new:leads:' . substr( sha1( 'Your widgets' ), 0, 12 ), 1, self::ALEX, self::ALEX ), array( $l['path'], $l['decision'], $l['reason'], $l['result_count'], $l['actor_user_id'], $l['subject_owner_user_id'] ) );
		$this->assertStringNotContainsString( 'casey', strtolower( (string) json_encode( $l ) ), 'no address in the log' );
	}

	/** @dataProvider not_a_press */
	public function test_anything_that_is_not_the_press_is_refused_and_logged( $doing ): void {
		$r = $this->send( self::req(), $doing );
		$this->assertSame( array( 'ok' => false, 'reason' => 'denied' ), $r );
		$this->assertSame( array(), $this->net, 'nothing reaches the mail service' );
		$this->assertSame( 'deny', $this->db->log[0]['decision'] );
		$this->assertSame( 'new:app:leads:not-a-press', $this->reason() );
	}

	public static function not_a_press(): array {
		return array(
			'no action at all'        => array( array() ),
			'the chat\'s Confirm'     => array( 'wp_ajax_zana_confirm_pending_action' ),
			'another app\'s press'    => array( 'wp_ajax_zest_reach_send' ),
			'the app\'s own draft'    => array( 'wp_ajax_zl_draft_email' ),
			'REST'                    => array( 'rest_api_init' ),
			'a cron'                  => array( 'zl_background' ),
			'a look-alike'            => array( 'wp_ajax_zl_send_lead_email_x' ),
			'the press\'s shutdown'   => array( array( 'wp_ajax_zl_send_lead_email', 'shutdown' ) ),
		);
	}

	public function test_only_for_the_person_signed_in(): void {
		$r = $this->send( self::req(), 'wp_ajax_zl_send_lead_email', self::JORDAN );
		$this->assertSame( 'denied', $r['reason'] );
		$this->assertSame( array(), $this->net );
		$this->assertSame( array( self::ALEX, self::JORDAN ), array( $this->db->log[0]['actor_user_id'], $this->db->log[0]['subject_owner_user_id'] ), 'who asked, and whose mailbox' );
		$this->assertTrue( $this->send( self::req(), 'wp_ajax_zl_send_lead_email', (string) self::ALEX )['ok'], 'their own id as text is them' );
		$GLOBALS['zdz_test_current_user'] = 0;
		$this->assertSame( 'denied', $this->send( self::req(), 'wp_ajax_zl_send_lead_email', 0 )['reason'], 'nobody signed in' );
	}

	public function test_an_app_that_is_not_named_exactly_is_refused(): void {
		foreach ( array( 'Leads', ' leads', 'chat', '', 'le ads<x>' ) as $app ) {
			$this->assertSame( 'denied', $this->send( self::req( array( 'app' => $app ) ) )['reason'], '"' . $app . '"' );
			$this->assertSame( array(), $this->net );
		}
		$this->assertSame( 'new:app:leadsx:not-a-press', $this->reason(), 'the name is reduced to letters before it is logged' );
		$this->assertSame( 'denied', $this->send( self::req( array( 'app' => array( 'leads' ) ) ) )['reason'] );
		$this->assertSame( 'denied', $this->send( 'not an array' )['reason'] );
		$this->assertSame( array( 'ok' => false, 'reason' => 'earlier' ), ZIB_Compose::f_app_send( array( 'ok' => false, 'reason' => 'earlier' ), self::ALEX, self::req() ), 'an answer already given is passed on' );
	}

	public function test_never_the_shared_device_nor_a_person_without_the_app(): void {
		$GLOBALS['zdz_test_current_user'] = self::KIOSK;
		$this->assertSame( 'denied', $this->send( self::req(), 'wp_ajax_zl_send_lead_email', self::KIOSK )['reason'] );
		$this->assertSame( array(), $this->net );
		$GLOBALS['zdz_test_current_user']            = self::ALEX;
		$GLOBALS['zdz_test_user_caps'][ self::ALEX ] = array();
		$this->assertSame( 'denied', $this->send( self::req() )['reason'] );
		$this->assertSame( 'new:app:leads not permitted', $this->reason() );
	}

	/* ── one new email to one address ────────────────────────────────────── */

	public function test_exactly_one_address(): void {
		foreach ( array( 'casey@example.com, robin@example.com', 'casey@example.com; robin@example.com', "casey@example.com\nrobin@example.com", 'casey@example.com, not-an-address' ) as $to ) {
			$this->assertSame( 'no-recipients', $this->send( self::req( array( 'to' => $to ) ) )['reason'], $to );
			$this->assertSame( 'new:app:leads:not-one-recipient', $this->reason() );
			$this->assertSame( array(), $this->net );
		}
		foreach ( array( '', 'Casey', array( 'casey@example.com' ) ) as $to ) {
			$this->assertSame( 'no-recipients', $this->send( self::req( array( 'to' => $to ) ) )['reason'] );
			$this->assertSame( array(), $this->db->log, 'a missing address is not an attempt to reach two people' );
		}
		$this->assertTrue( $this->send( self::req( array( 'to' => 'Casey Example <CASEY@Example.com>' ) ) )['ok'] );
		$this->assertSame( 'casey@example.com', $this->message()['toRecipients'][0]['emailAddress']['address'] );
	}

	public function test_no_copies_documents_or_replies(): void {
		foreach ( array( 'cc' => 'robin@example.com', 'bcc' => 'robin@example.com', 'docs' => array( array( 'id' => 11 ) ), 'attachments' => array( array( 'name' => 'a.pdf' ) ) ) as $k => $v ) {
			$this->assertSame( 'denied', $this->send( self::req( array( $k => $v ) ) )['reason'], $k );
			$this->assertSame( 'new:app:leads:' . $k, $this->reason() );
			$this->assertSame( array(), $this->net );
		}
		$this->assertSame( 'denied', $this->send( self::req( array( 'mode' => 'reply', 'message_id' => 5 ) ) )['reason'] );
		$this->assertSame( 'new:app:leads:mode', $this->reason() );
		$this->assertTrue( $this->send( self::req( array( 'mode' => 'new', 'cc' => '', 'bcc' => null, 'docs' => array() ) ) )['ok'], 'empty ones are no ask' );
	}

	public function test_the_words_are_plain_text_kept_as_typed_and_capped(): void {
		$this->assertSame( 'empty', $this->send( self::req( array( 'subject' => ' ' ) ) )['reason'] );
		$this->assertSame( 'empty', $this->send( self::req( array( 'body' => " \n\r\n " ) ) )['reason'] );
		$this->assertSame( array(), $this->net );
		$this->assertTrue( $this->send( self::req( array( 'subject' => str_repeat( 'é', 200 ), 'body' => str_repeat( 'x', 10000 ) ) ) )['ok'], 'counted in characters' );
		$this->assertSame( 'too-long', $this->send( self::req( array( 'subject' => str_repeat( 'x', 201 ) ) ) )['reason'] );
		$this->assertSame( 'new:app:leads:too-long', $this->reason() );
		$this->assertSame( 'too-long', $this->send( self::req( array( 'body' => str_repeat( 'x', 10001 ) ) ) )['reason'] );
		$this->assertSame( array(), $this->net );
		$this->send( self::req( array( 'body' => "Hi,\r\n\r\n<b>A</b> & \x07b\x00." ) ) );
		$this->assertSame( ZIB_Compose::text_html( "Hi,\n\n<b>A</b> & b." ), $this->message()['body']['content'], 'markup is shown as typed, control characters go' );
	}

	/* ── may this person send at all ─────────────────────────────────────── */

	public function test_the_plan_says_whether_sending_is_ready_and_sends_nothing(): void {
		$plan = static function ( $uid = self::ALEX ) {
			return ZIB_Compose::f_plan( null, $uid, array() );
		};
		$this->assertSame( array( 'ok' => true, 'docs' => array() ), $plan() );
		$this->assertSame( array( 'ready' => true, 'reason' => '', 'why' => '', 'label' => 'Send' ), ZIB_Compose::app_send_state( self::ALEX ) );

		$this->db->accounts[ self::ALEX ]->scopes = 'openid Mail.Read';
		$this->assertSame( array( 'ok' => false, 'reason' => 'not-connected' ), $plan(), 'connected to read only' );
		unset( $this->db->accounts[ self::ALEX ] );
		$this->assertSame( 'not-connected', $plan()['reason'] );
		$this->assertSame( 'not-connected', $this->send( self::req() )['reason'] );

		$this->db->connect( self::ALEX, 3 );
		$GLOBALS['zdz_test_options']['zib_write_enabled'] = 'no';
		$this->assertSame( array( 'ok' => false, 'reason' => 'off' ), $plan(), 'an administrator has not allowed sending' );
		$this->assertSame( array( 'ok' => false, 'reason' => 'off' ), $this->send( self::req() ), 'and the send itself is refused too' );
		$this->assertSame( array(), $this->net );
		$s = ZIB_Compose::app_send_state( self::ALEX );
		$this->assertSame( array( false, 'off' ), array( $s['ready'], $s['reason'] ) );
		$this->assertStringContainsString( 'switched off', $s['why'] );

		$GLOBALS['zdz_test_options']['zib_enabled'] = 'no';
		$this->assertSame( 'not-here', ZIB_Compose::app_send_state( self::ALEX )['reason'], 'the Email feature is off' );
		$this->assertFalse( ZIB_Gatekeeper::can_send( self::ALEX ) );
	}

	public function test_every_reason_has_a_sentence_and_an_unknown_one_reads_as_an_error(): void {
		$error = ZIB_Compose::app_send_words( 'error' );
		$seen  = array();
		foreach ( array_merge( ZIB_Gatekeeper::APP_SEND_REASONS, array( 'not-here' ) ) as $r ) {
			$w = ZIB_Compose::app_send_words( $r );
			$this->assertNotSame( '', $w );
			$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', $w, 'no long dash' );
			$seen[ $w ][] = $r;
		}
		$this->assertSame( array( 'error' ), $seen[ $error ] );
		$this->assertSame( $error, ZIB_Compose::app_send_words( 'something new' ) );
		$this->assertStringContainsString( 'may have gone', ZIB_Compose::app_send_words( 'unsure' ) );
	}

	/* ── the answer, honestly ────────────────────────────────────────────── */

	/** @dataProvider outcomes */
	public function test_unsure_only_when_it_may_have_gone( $answer, string $want ): void {
		$this->answer = $answer;
		$this->assertSame( array( 'ok' => false, 'reason' => $want ), $this->send( self::req() ) );
		$this->assertCount( 1, $this->net, 'never tried again by itself' );
		$this->assertStringStartsWith( 'new:leads:graph:', $this->reason() );
	}

	public static function outcomes(): array {
		return array(
			'no answer'                 => array( new WP_Error( 'http_request_failed', 'timed out' ), 'unsure' ),
			'a 500'                     => array( self::http( 500 ), 'unsure' ),
			'a 503'                     => array( self::http( 503 ), 'unsure' ),
			'a 429 (refused)'           => array( self::http( 429 ), 'busy' ),
			'a 403 (no permission)'     => array( self::http( 403 ), 'reconnect' ),
			'a 401'                     => array( self::http( 401 ), 'auth' ),
			'a 400'                     => array( self::http( 400, '{"error":{"message":"bad"}}' ), 'error' ),
			'a copy of the live site'   => array( new WP_Error( 'zdz_staging_guard', 'Blocked' ), 'error' ),
			'outgoing requests off'     => array( new WP_Error( 'http_request_not_executed', 'Blocked' ), 'error' ),
		);
	}

	public function test_a_token_that_fails_comes_before_the_send_and_is_never_unsure(): void {
		$this->db->accounts[ self::ALEX ]->status = 'reauth_needed';
		$this->assertSame( array( 'ok' => false, 'reason' => 'reconnect' ), $this->send( self::req() ) );
		$this->assertSame( array(), $this->net );

		$a = $this->db->connect( self::ALEX, 3 );
		$a->token_expires_at = gmdate( 'Y-m-d H:i:s', time() - 60 );
		$this->answer        = new WP_Error( 'http_request_failed', 'timed out' );
		$this->assertSame( array( 'ok' => false, 'reason' => 'busy' ), $this->send( self::req() ), 'the refresh got no answer: nothing was sent' );
		$this->assertSame( array( '/example-tenant/oauth2/v2.0/token' ), array_column( $this->net, 1 ), 'and no send was made' );

		$this->answer = self::http( 401, '{"error":"invalid_client"}' );
		$this->assertSame( 'error', $this->send( self::req() )['reason'], 'the app\'s own credentials' );
		$this->answer = self::http( 400, '{"error":"invalid_grant"}' );
		$this->assertSame( 'reconnect', $this->send( self::req() )['reason'] );
	}

	public function test_the_email_apps_own_send_is_as_it_was(): void {
		$r = ZIB_Gatekeeper::owner_send_new( self::ALEX, 'casey@example.com', 'robin@example.com', 'Hello', 'B' );
		$this->assertSame( array( 'ok' => true ), $r );
		$this->assertSame( 'new:' . substr( sha1( 'Hello' ), 0, 12 ), $this->reason(), 'no app in its log line' );
		$this->assertCount( 1, $this->message()['ccRecipients'], 'its copy still goes' );
		$this->answer = self::http( 503 );
		$r            = ZIB_Gatekeeper::owner_send_new( self::ALEX, 'casey@example.com', '', 'Hello', 'B' );
		$this->assertSame( array( 'busy', true ), array( $r['reason'], $r['unsure'] ), 'the same reason; the flag rides beside it' );
	}

	/* ── the desk's layout ───────────────────────────────────────────────── */

	public function test_the_desk_alone_may_bring_a_layout(): void {
		$url  = 'https://app.example.com/estimate/' . str_repeat( 'Ab1_-', 8 ) . 'xyz/';
		$html = '<table width="100%"><tr><td style="color:rgb(1,2,3);">Estimate 1001</td></tr></table><p><a href="' . $url . '">View and approve</a></p><script>x()</script>';
		$want = '<table width="100%"><tr><td style="color:rgb(1,2,3);">Estimate 1001</td></tr></table><p><a href="' . $url . '">View and approve</a></p>';
		$desk = self::req( array( 'app' => 'desk', 'html' => $html ) );
		$this->assertTrue( $this->send( $desk, 'wp_ajax_zest_desk_email' )['ok'] );
		$this->assertSame( $want, $this->message()['body']['content'] );
		$this->assertStringStartsWith( 'new:desk:', $this->reason() );

		$this->assertTrue( $this->send( self::req( array( 'html' => $html ) ) )['ok'] );
		$this->assertSame( ZIB_Compose::text_html( self::req()['body'] ), $this->message()['body']['content'], 'from any other app it is not even read' );
	}

	public function test_a_layout_that_leaves_nothing_to_read_gives_way_to_the_plain_words(): void {
		foreach ( array( '<script>x()</script>', '<div style="color:red;">&nbsp;</div>', '<img src="https://example.com/a.gif">' ) as $html ) {
			$this->assertTrue( $this->send( self::req( array( 'app' => 'desk', 'html' => $html ) ), 'wp_ajax_zest_desk_email' )['ok'], $html );
			$this->assertSame( ZIB_Compose::text_html( self::req()['body'] ), $this->message()['body']['content'] );
		}
		$this->assertSame( 'empty', $this->send( self::req( array( 'app' => 'desk', 'html' => '<p>Hi</p>', 'body' => '' ) ), 'wp_ajax_zest_desk_email' )['reason'], 'the plain words are still needed' );
		$this->assertSame( 'error', $this->send( self::req( array( 'app' => 'desk', 'html' => array( 'x' ) ) ), 'wp_ajax_zest_desk_email' )['reason'] );
		$this->assertSame( 'too-long', $this->send( self::req( array( 'app' => 'desk', 'html' => str_repeat( 'x', 200001 ) ) ), 'wp_ajax_zest_desk_email' )['reason'] );
		$this->assertSame( array(), $this->net );
	}
}
