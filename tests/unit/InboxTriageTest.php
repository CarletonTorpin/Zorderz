<?php
/**
 * The buttons beside an open email: Archive, Delete, Spam, Undo, a forward, and the pictures inside the message, over
 * the shipped ZIB_Gatekeeper and ZIB_Graph with one person's mailbox in memory and a stand-in for the mail service.
 *
 *   - each button moves the person's own message to its folder, and any other folder name is refused;
 *   - another person's message is not found, and nothing reaches the mail service;
 *   - a reply or a forward whose last step got no answer may have gone, and says so; one that failed before it did not;
 *   - a forward and an inline picture ask the mail service for the message that is on screen.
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
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) { return isset( $GLOBALS['zdz_test_rpt_get'] ) ? call_user_func( $GLOBALS['zdz_test_rpt_get'], $url, $args ) : new WP_Error( 'off', 'no network in a test' ); }
}

/** The mailbox of the send tests, with messages: id => owner, account, the mail service's id. */
final class Zdz_Test_Triage_Db {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $insert_id  = 0;
	/** @var ZDZ_Test_Reach_Mailbox */
	public $box;
	private $messages = array(
		11 => array( 'owner' => 7, 'account_id' => 3, 'ms_message_id' => 'msg-11' ),
		12 => array( 'owner' => 8, 'account_id' => 4, 'ms_message_id' => 'msg-12' ),
	);

	public function __construct() {
		$this->box = new ZDZ_Test_Reach_Mailbox();
	}

	public function prepare( $sql, ...$args ) { return $this->box->prepare( $sql, ...$args ); }
	public function get_var( $q ) { return $this->box->get_var( $q ); }
	public function query( $q ) { return $this->box->query( $q ); }
	public function insert( $table, $row, $fmt = null ) { return $this->box->insert( $table, $row, $fmt ); }
	public function update( $table, $row, $where, $fmt = null, $wfmt = null ) { return $this->box->update( $table, $row, $where, $fmt, $wfmt ); }

	public function get_row( $q, $out = null ) {
		if ( is_array( $q ) && false !== strpos( $q['sql'], 'zib_messages' ) ) {
			list( $id, $owner ) = $q['args'];
			$m = $this->messages[ $id ] ?? null;
			return $m && $m['owner'] === $owner ? (object) ( $m + array( 'has_attachments' => 1 ) ) : null;
		}
		return $this->box->get_row( $q, $out );
	}
}

final class InboxTriageTest extends TestCase {

	const ALEX   = 7;
	const JORDAN = 8;

	/** @var Zdz_Test_Triage_Db */
	private $db;
	/** @var array[] every request to the mail service: [method, path, decoded body] */
	private $net = array();
	/** @var callable (method, path) => [status, body] */
	private $answer;
	private $saved = array();

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'zdz_test_options', 'zdz_test_filters', 'zdz_test_user_roles', 'zdz_test_user_caps', 'zdz_test_current_user', 'zdz_test_rpt_get' ) as $k ) {
			$this->saved[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_options']      = array( 'zib_enabled' => 'yes', 'zib_write_enabled' => 'yes', 'zib_config' => array( 'tenant_id' => 'example-tenant', 'client_id' => 'example-client' ), 'zib_ms_secret' => 'example-secret' );
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_user_roles']   = array( self::ALEX => array( 'zdz_sales' ), self::JORDAN => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_user_caps']    = array_fill_keys( array( self::ALEX, self::JORDAN ), array( 'zdz_access_app' ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$this->db                         = new Zdz_Test_Triage_Db();
		$GLOBALS['wpdb']                  = $this->db;
		$this->db->box->connect( self::ALEX, 3 );
		$this->db->box->connect( self::JORDAN, 4 );
		$this->net            = array();
		$this->answer         = static function () { return array( 201, '{"id":"moved"}' ); };
		ZIB_Graph::$transport = function ( $method, $url, $args ) {
			$path        = (string) preg_replace( '#^https://[^/]+(/v1\.0)?#', '', $url );
			$body        = $args['body'] ?? null;
			$this->net[] = array( $method, $path, is_string( $body ) ? json_decode( $body, true ) : $body );
			list( $code, $text ) = ( $this->answer )( $method, $path );
			return array( 'response' => array( 'code' => $code ), 'body' => $text );
		};
		$GLOBALS['zdz_test_rpt_get'] = static function ( $url, $args ) { return ( ZIB_Graph::$transport )( 'GET', $url, $args ); };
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

	/** @dataProvider folders */
	public function test_each_button_moves_the_persons_own_message( string $asked, string $folder ): void {
		$this->assertSame( array( 'ok' => true ), ZIB_Gatekeeper::owner_move( self::ALEX, 11, $asked ) );
		$this->assertSame( array( array( 'POST', '/me/messages/msg-11/move', array( 'destinationId' => $folder ) ) ), $this->net );
		$log = end( $this->db->box->log );
		$this->assertSame( array( 'owner_triage', 'allow', 'move:' . $folder . ':11' ), array( $log['path'], $log['decision'], $log['reason'] ) );
	}

	public static function folders(): array {
		return array(
			'Archive'                 => array( 'archive', 'archive' ),
			'Delete'                  => array( 'deleteditems', 'deleteditems' ),
			'Spam'                    => array( 'junkemail', 'junkemail' ),
			'Undo'                    => array( 'inbox', 'inbox' ),
			'spaces and capitals' => array( ' Archive ', 'archive' ),
		);
	}

	public function test_no_other_folder_and_no_other_persons_message(): void {
		foreach ( array( '', 'outbox', 'AAMkAGI2' ) as $dest ) {
			$this->assertSame( array( 'ok' => false, 'reason' => 'bad-dest' ), ZIB_Gatekeeper::owner_move( self::ALEX, 11, $dest ) );
		}
		$this->assertSame( array( 'ok' => false, 'reason' => 'not-found' ), ZIB_Gatekeeper::owner_move( self::ALEX, 12, 'archive' ) );
		$this->assertSame( array(), $this->net );
	}

	public function test_read_and_unread(): void {
		$this->assertTrue( ZIB_Gatekeeper::owner_mark_read( self::ALEX, 11, false )['ok'] );
		$this->assertSame( array( 'PATCH', '/me/messages/msg-11', array( 'isRead' => false ) ), $this->net[0] );
	}

	public function test_a_forward_goes_through_a_draft_of_the_message(): void {
		$this->answer = static function ( $method, $path ) {
			return false !== strpos( $path, 'createForward' ) ? array( 201, '{"id":"draft-1","body":{"content":"<body>original</body>"}}' ) : array( 200, '{}' );
		};
		$this->assertSame( array( 'ok' => true ), ZIB_Gatekeeper::owner_send_forward( self::ALEX, 11, 'For you', 'casey@example.com' ) );
		$this->assertSame( array( '/me/messages/msg-11/createForward', '/me/messages/draft-1', '/me/messages/draft-1/send' ), array_column( $this->net, 1 ) );
	}

	/** @dataProvider last_steps */
	public function test_only_the_last_step_can_have_gone_anyway( string $fails, int $code, array $want ): void {
		$this->answer = static function ( $method, $path ) use ( $fails, $code ) {
			if ( false !== strpos( $path, $fails ) ) {
				return array( $code, '' );
			}
			return false !== strpos( $path, 'createReply' ) || false !== strpos( $path, 'createForward' ) ? array( 201, '{"id":"draft-1","body":{"content":"<body>original</body>"}}' ) : array( 200, '{}' );
		};
		$this->assertSame( $want, ZIB_Gatekeeper::owner_send_reply( self::ALEX, 11, 'Yes', false ) );
		$this->assertSame( $want, ZIB_Gatekeeper::owner_send_forward( self::ALEX, 11, 'For you', 'casey@example.com' ) );
	}

	public static function last_steps(): array {
		$no = array( 'ok' => false, 'reason' => 'busy' );
		return array(
			'the draft is not made'      => array( '/create', 503, $no ),
			'the draft is not filled'    => array( '/me/messages/draft-1', 503, $no ),   // the PATCH comes first and stops it
			'sending: refused, too busy' => array( '/send', 429, $no ),
			'sending: a 502'             => array( '/send', 502, $no + array( 'unsure' => true ) ),
		);
	}

	public function test_a_picture_inside_the_message_is_fetched_whole(): void {
		$png          = base64_encode( 'picture' );
		$this->answer = static function ( $method, $path ) use ( $png ) {
			$row = '"id":"att-1","name":"lamp.png","contentType":"image/png","size":7,"isInline":true,"@odata.type":"#microsoft.graph.fileAttachment"';
			return array( 200, false !== strpos( $path, '/attachments/att-1' ) ? '{' . $row . ',"contentId":"<lamp@example>","contentBytes":"' . $png . '"}' : '{"value":[{' . $row . '}]}' );
		};
		$warned = array();
		set_error_handler( static function ( $no, $text ) use ( &$warned ) { $warned[] = $text; return true; } );
		$r = ZIB_Gatekeeper::owner_list_inline_images( self::ALEX, 11 );
		restore_error_handler();
		$this->assertSame( array(), $warned );
		$this->assertTrue( $r['ok'] );
		$this->assertCount( 1, $r['images'] );
		$this->assertSame( '/me/messages/msg-11/attachments/att-1', $this->net[1][1] );
	}
}
