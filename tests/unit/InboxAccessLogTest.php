<?php
/**
 * The access log on the Inbox settings page (ZIB_Gatekeeper::access_log_recent, ZIB_Admin::render_access_log):
 *
 *   - administrators only;
 *   - first the reads of a mailbox by somebody who is not its owner, then, on a link, everything;
 *   - each row says who, whose mailbox, when on the site's clock, what in plain words, and how many results;
 *   - a refused read says so, a deleted account is named by its number, and names are escaped.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/mail-reply-doubles.php';
require_once __DIR__ . '/support/reach-doubles.php';
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $f, $ts = null, $tz = null ) { return gmdate( $f, null === $ts ? time() : $ts ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $p = '' ) { return 'https://example.com/wp-admin/' . ltrim( (string) $p, '/' ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-admin.php';

final class InboxAccessLogTest extends TestCase {

	private $saved = array();
	private $db;

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'zdz_test_options', 'zdz_test_user_roles', 'zdz_test_user_caps', 'zdz_test_user_names', 'zdz_test_current_user' ) as $k ) {
			$this->saved[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_options']      = array( 'date_format' => 'Y-m-d', 'time_format' => 'H:i' );
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ), 7 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_user_caps']    = array( 1 => array( 'manage_options' ), 7 => array( 'zdz_access_app' ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->db = $GLOBALS['wpdb'] = new class {
			public $prefix     = 'wp_';
			public $last_error = '';
			public $asked      = array();
			public $rows       = array();
			public function prepare( $sql, ...$a ) { return vsprintf( $sql, $a ); }
			public function get_results( $sql, $o = null ) {
				$this->asked[] = $sql;
				$others        = false !== strpos( $sql, 'WHERE' );
				return array_values( array_filter( $this->rows, static function ( $r ) use ( $others ) { return ! $others || ( 'admin_search' === $r['path'] && $r['actor_user_id'] !== $r['subject_owner_user_id'] ); } ) );
			}
		};
		$this->db->rows = array(
			self::row( 1, 7, 'admin_search', 'allow', 'open:55', 1 ),
			self::row( 1, 7, 'admin_search', 'allow', '', 12 ),
			self::row( 1, 7, 'admin_search', 'allow', 'gate:on', 1 ),
			self::row( 990, 7, 'admin_search', 'deny', 'not permitted', 0 ),
			self::row( 7, 7, 'owner_search', 'allow', '', 3 ),
			self::row( 7, 7, 'owner_triage', 'allow', 'move:archive:11', 0 ),
		);
	}

	protected function tearDown(): void {
		unset( $_GET['zib_log'] );
		foreach ( $this->saved as $k => $v ) {
			if ( null === $v ) {
				unset( $GLOBALS[ $k ] );
			} else {
				$GLOBALS[ $k ] = $v;
			}
		}
	}

	private static function row( int $actor, int $subject, string $path, string $decision, string $reason, int $count ): array {
		return array( 'ts' => '2026-12-01 09:30:00', 'actor_user_id' => $actor, 'subject_owner_user_id' => $subject, 'path' => $path, 'decision' => $decision, 'reason' => $reason, 'result_count' => $count );
	}

	private function page(): string {
		ob_start();
		ZIB_Admin::render_access_log();
		return (string) ob_get_clean();
	}

	public function test_reads_of_another_persons_mailbox_in_words(): void {
		$log = ZIB_Gatekeeper::access_log_recent( 1, true );
		$this->assertTrue( $log['ok'] );
		$this->assertSame( array( 'Read an email', 'Searched the mailbox', 'Opened the mailbox to administrators', 'Searched the mailbox' ), array_column( $log['rows'], 'what' ) );
		$this->assertSame( array( false, false, false, true ), array_column( $log['rows'], 'denied' ) );
		$this->assertSame( array( '2026-12-01 09:30', 12, true ), array( $log['rows'][1]['ts'], $log['rows'][1]['count'], $log['rows'][1]['other'] ) );
	}

	public function test_everything_is_behind_a_link(): void {
		$this->assertStringNotContainsString( 'Searched own email', $this->page() );
		$_GET['zib_log'] = 'all';
		$html            = $this->page();
		$this->assertStringContainsString( 'Searched own email', $html );
		$this->assertStringContainsString( 'Moved an email or marked it read', $html );
		$this->assertStringContainsString( '(refused)', $html );
	}

	public function test_administrators_only(): void {
		$this->assertSame( array( 'ok' => false, 'rows' => array() ), ZIB_Gatekeeper::access_log_recent( 7 ) );
		$this->assertSame( array( 'ok' => false, 'rows' => array() ), ZIB_Gatekeeper::access_log_recent( 0 ) );
		$GLOBALS['zdz_test_current_user'] = 7;
		$this->assertSame( '', $this->page() );
		$this->assertSame( array(), $this->db->asked );
	}

	public function test_an_empty_log_and_a_log_that_cannot_be_read_differ(): void {
		$this->db->rows = array();
		$this->assertStringContainsString( 'Nobody has read another person', $this->page() );
		$this->db->last_error = 'no such table';
		$this->assertStringContainsString( 'could not be read', $this->page() );
	}
}
