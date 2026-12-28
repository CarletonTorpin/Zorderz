<?php
/**
 * Another app's draft in the person's own mailbox (the zib_app_draft filter): one new email with one file on it, left in the
 * Drafts folder. The shipped ZIB_Compose, ZIB_Gatekeeper, ZIB_Graph and ZIB_Vault over a mailbox in memory and a stand-in
 * for the mail service.
 *
 *   - it is made only inside the named app's own press, by the person signed in, and nothing is ever sent;
 *   - the file is a PDF or a spreadsheet by its first bytes, of a limited size, and there is one address at most;
 *   - an administrator allows it first, and the person's grant includes it;
 *   - a draft whose file could not be put on it is said to be one.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/mail-reply-doubles.php';
require_once __DIR__ . '/support/reach-doubles.php';
foreach ( array( 'connections', 'graph', 'vault', 'mail-html' ) as $zdz_draft_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-' . $zdz_draft_f . '.php';
}
unset( $zdz_draft_f );

final class InboxAppDraftTest extends TestCase {

	const ALEX = 7;
	const HOOK = 'wp_ajax_zjob_order_paper';
	const PDF  = "%PDF-1.7\nan order";

	/** @var ZDZ_Test_Reach_Mailbox */
	private $db;
	/** @var array[] every request to the mail service: [method, path, decoded body] */
	private $net = array();
	/** @var array[] what the mail service answers, by the end of the path */
	private $answers = array();
	private $saved = array();

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'zdz_test_options', 'zdz_test_filters', 'zdz_test_user_roles', 'zdz_test_user_caps', 'zdz_test_current_user', 'zdz_test_doing', 'zdz_test_home' ) as $k ) {
			$this->saved[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_options']      = array( 'zib_enabled' => 'yes', 'zib_write_enabled' => 'yes', 'zib_config' => array( 'tenant_id' => 'example-tenant', 'client_id' => 'example-client' ), 'zib_ms_secret' => 'example-secret' );
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_user_roles']   = array( self::ALEX => array( 'zdz_sales' ), 8 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_user_caps']    = array_fill_keys( array( self::ALEX, 8 ), array( 'zdz_access_app' ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$GLOBALS['zdz_test_home']         = 'https://app.example.com';
		$this->db = $GLOBALS['wpdb'] = new ZDZ_Test_Reach_Mailbox();
		$this->db->connect( self::ALEX, 3, 'openid Mail.Read Mail.Send Mail.ReadWrite' );
		$this->db->connect( 8, 4, 'openid Mail.Read Mail.Send' );
		$this->answers        = array(
			'/me/messages' => array( 'response' => array( 'code' => 201 ), 'body' => '{"id":"D1","webLink":"https://outlook.office.com/mail/drafts/D1"}' ),
			'/attachments' => array( 'response' => array( 'code' => 201 ), 'body' => '{"id":"A1"}' ),
		);
		ZIB_Graph::$transport = function ( $method, $url, $args ) {
			$path        = (string) preg_replace( '#^https://[^/]+(/v1\.0)?#', '', $url );
			$this->net[] = array( $method, $path, is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'] );
			return $this->answers[ '/me/messages' === $path ? $path : '/attachments' ];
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

	private static function req( array $over = array(), array $file = array() ): array {
		return $over + array( 'app' => 'jobs', 'to' => 'orders@example.com', 'subject' => 'Order PO-1001', 'body' => "Hello,\n\nOur order is on the form.", 'file' => $file + array( 'name' => 'Order PO-1001.pdf', 'mime' => 'application/pdf', 'bytes' => self::PDF ) );
	}

	private function draft( $req, $doing = self::HOOK, int $uid = self::ALEX ): array {
		$this->net                 = array();
		$this->db->log             = array();
		$GLOBALS['zdz_test_doing'] = (array) $doing;
		$r                         = ZIB_Compose::f_app_draft( null, $uid, $req );
		$GLOBALS['zdz_test_doing'] = array();
		return $r;
	}

	private function reason(): string {
		$l = end( $this->db->log );
		return $l ? (string) $l['reason'] : '';
	}

	public function test_a_draft_with_its_file_and_nothing_is_sent(): void {
		$this->assertSame( array( 'ok' => true, 'link' => 'https://outlook.office.com/mail/drafts/D1' ), $this->draft( self::req() ) );
		$this->assertSame( array( array( 'POST', '/me/messages' ), array( 'POST', '/me/messages/D1/attachments' ) ), array_map( static function ( $n ) {
			return array_slice( $n, 0, 2 );
		}, $this->net ) );
		$m = $this->net[0][2];
		$this->assertSame( array( 'Order PO-1001', 'orders@example.com' ), array( $m['subject'], $m['toRecipients'][0]['emailAddress']['address'] ) );
		$this->assertStringContainsString( 'Our order is on the form.', $m['body']['content'] );
		$this->assertSame( array( 'Order PO-1001.pdf', self::PDF ), array( $this->net[1][2]['name'], base64_decode( $this->net[1][2]['contentBytes'] ) ) );
		$this->assertStringNotContainsString( 'send', strtolower( (string) json_encode( array_column( $this->net, 1 ) ) ) );
		$this->assertStringContainsString( 'draft:app:jobs:', $this->reason() );
		$this->assertStringNotContainsString( 'PO-1001', $this->reason(), 'the log has no words of the email' );
	}

	public function test_only_the_apps_own_press_leaves_one(): void {
		foreach ( array( array(), array( 'wp_ajax_zjob_order_act' ), array( 'wp_ajax_zest_reach_send' ), array( self::HOOK, 'shutdown' ), array( 'zdz_cron' ) ) as $doing ) {
			$this->assertSame( array( 'ok' => false, 'reason' => 'denied' ), $this->draft( self::req(), $doing ) );
			$this->assertSame( array(), $this->net );
		}
		$this->assertSame( 'denied', $this->draft( self::req( array( 'app' => 'leads' ) ) )['reason'], 'an app that sends does not leave drafts' );
		$this->assertSame( 'denied', $this->draft( self::req(), self::HOOK, 8 )['reason'], 'never in another person\'s mailbox' );
		$this->assertSame( array( 'jobs' => self::HOOK ), ZIB_Compose::APP_DRAFT_PRESS );
		$this->assertFalse( ZIB_Compose::app_press( 'jobs' ), 'and this one never sends' );
	}

	public function test_what_may_be_on_it(): void {
		foreach ( array(
			self::req( array(), array( 'bytes' => '<html>' ) ),
			self::req( array(), array( 'mime' => 'text/html' ) ),
			self::req( array(), array( 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' ) ),
			self::req( array(), array( 'bytes' => self::PDF . str_repeat( 'x', ZIB_Gatekeeper::APP_DRAFT_FILE_MAX ) ) ),
			self::req( array( 'file' => null ) ),
			self::req( array( 'to' => 'orders@example.com, sam@example.com' ) ),
			self::req( array( 'to' => 'nobody' ) ),
			self::req( array( 'subject' => '' ) ),
			self::req( array( 'body' => ' ' ) ),
		) as $i => $req ) {
			$this->assertSame( array( 'ok' => false, 'reason' => 'error' ), $this->draft( $req ), (string) $i );
			$this->assertSame( array(), $this->net );
		}
		$this->assertTrue( $this->draft( self::req( array( 'to' => '' ) ) )['ok'], 'the supplier\'s address may be left for the person' );
		$this->assertTrue( $this->draft( self::req( array(), array( 'name' => 'Order.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'bytes' => "PK\x03\x04x" ) ) )['ok'] );
	}

	public function test_it_waits_for_an_administrator_and_for_the_persons_own_grant(): void {
		$GLOBALS['zdz_test_options']['zib_write_enabled'] = 'no';
		$this->assertSame( 'off', $this->draft( self::req() )['reason'] );
		$GLOBALS['zdz_test_options']['zib_write_enabled'] = 'yes';
		$GLOBALS['zdz_test_current_user']                 = 8;
		$this->assertSame( 'not-connected', $this->draft( self::req(), self::HOOK, 8 )['reason'], 'a grant that sends but keeps no drafts' );
		$this->assertSame( array(), $this->net );
	}

	public function test_what_went_wrong_is_said_as_it_is(): void {
		$this->answers['/attachments'] = array( 'response' => array( 'code' => 413 ), 'body' => '' );
		$this->assertSame( 'no-file', $this->draft( self::req() )['reason'] );
		$this->answers['/me/messages'] = array( 'response' => array( 'code' => 429 ), 'body' => '' );
		$r = $this->draft( self::req() );
		$this->assertFalse( $r['ok'] );
		$this->assertNotSame( 'no-file', $r['reason'] );
		$this->answers['/me/messages']  = array( 'response' => array( 'code' => 201 ), 'body' => '{"id":"D2","webLink":"https://example.net/x"}' );
		$this->answers['/attachments'] = array( 'response' => array( 'code' => 201 ), 'body' => '{}' );
		$this->assertSame( array( 'ok' => true, 'link' => '' ), $this->draft( self::req() ), 'only the mail service\'s own address is a link' );
		foreach ( array( 'off', 'not-connected', 'reconnect', 'busy', 'no-file', 'error' ) as $why ) {
			$this->assertNotSame( '', ZIB_Compose::app_draft_words( $why ) );
		}
		$this->assertStringContainsString( 'Drafts folder', ZIB_Compose::app_draft_words( 'no-file' ) );
	}
}
