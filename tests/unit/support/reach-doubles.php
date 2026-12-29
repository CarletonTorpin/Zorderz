<?php
/**
 * Shared stand-ins for the tests of another app's send from a person's mailbox (InboxAppSendTest, InboxMailHtmlTest)
 * and of Estimates' follow-up clock and its three buttons: the few WordPress functions those paths touch, and one
 * person's mailbox account in memory. The mail service itself is ZIB_Graph::$transport.
 *
 *   $GLOBALS['zdz_test_doing']  the hooks running now, as doing_action() is asked about them.
 *
 * Every function is guarded; every double carries the ZDZ_Test_Reach_ prefix. Not a test itself.
 *
 * @package Zorderz\Tests
 */

if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( $hook = null ) {
		$now = (array) ( $GLOBALS['zdz_test_doing'] ?? array() );
		return null === $hook ? (bool) $now : in_array( $hook, $now, true );
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) { return array_merge( (array) $defaults, (array) $args ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $r, $h ) { return is_array( $r ) ? (string) ( array_change_key_case( (array) ( $r['headers'] ?? array() ) )[ strtolower( (string) $h ) ] ?? '' ) : ''; }   // a header's name in any case, as WordPress reads it
}
if ( ! defined( 'DB_NAME' ) ) {
	define( 'DB_NAME', 'zdz_test' );
}

if ( ! class_exists( 'ZDZ_Test_Reach_Mailbox' ) ) {
	/**
	 * The inbox app's accounts table for these tests: one mailbox a person, its token sealed as the app seals it, and
	 * the access log's rows as they are written. Named locks are always free.
	 */
	final class ZDZ_Test_Reach_Mailbox {
		public $prefix     = 'wp_';
		public $last_error = '';
		public $insert_id  = 0;
		/** @var array<int,object> person id => their account row */
		public $accounts = array();
		/** @var array[] the access log */
		public $log = array();

		public function connect( int $uid, int $account, string $scopes = 'openid Mail.Read Mail.Send' ): object {
			return $this->accounts[ $uid ] = (object) array(
				'id' => $account, 'owner_user_id' => $uid, 'scopes' => $scopes, 'status' => 'ok', 'token_version' => 1,
				'access_token_enc' => ZIB_Vault::encrypt( 'token-' . $account ), 'refresh_token_enc' => ZIB_Vault::encrypt( 'refresh-' . $account ),
				'token_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3000 ),
			);
		}

		public function prepare( $sql, ...$args ) {
			return array( 'sql' => (string) $sql, 'args' => 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args );
		}

		private function account( int $id ): ?object {
			foreach ( $this->accounts as $a ) {
				if ( (int) $a->id === $id ) {
					return $a;
				}
			}
			return null;
		}

		public function get_var( $q ) {
			$sql = is_array( $q ) ? $q['sql'] : (string) $q;
			$arg = is_array( $q ) ? (int) ( $q['args'][0] ?? 0 ) : 0;
			if ( false !== strpos( $sql, 'GET_LOCK' ) ) {
				return '1';
			}
			if ( false !== strpos( $sql, 'zib_accounts' ) && isset( $this->accounts[ $arg ] ) ) {
				return false !== strpos( $sql, 'SELECT scopes' ) ? $this->accounts[ $arg ]->scopes : $this->accounts[ $arg ]->id;
			}
			return null;
		}

		public function get_row( $q, $out = null ) {
			return is_array( $q ) && false !== strpos( $q['sql'], 'zib_accounts' ) ? $this->account( (int) $q['args'][0] ) : null;
		}

		public function query( $q ) {
			return 1;
		}

		public function insert( $table, $row, $fmt = null ) {
			if ( 'wp_zib_access_log' === $table ) {
				$this->log[] = $row;
			}
			return 1;
		}

		public function update( $table, $row, $where, $fmt = null, $wfmt = null ) {
			$a = $this->account( (int) ( $where['id'] ?? 0 ) );
			foreach ( $a ? $row : array() as $k => $v ) {
				$a->$k = $v;
			}
			return 1;
		}
	}
}
