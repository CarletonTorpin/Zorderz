<?php
/**
 * The shop of ZPrepIo_Case with two people more and the platform's real alert router, for the tests of orders the shop
 * sends and of test orders:
 *
 *   7 Blake   an administrator whose account is in Privacy View (never named on a screen; "the account" in the tests)
 *   8 Robin   an administrator, and not the one that account may message
 *
 * Alex (1) is the administrator the account may message. Notices are really written: a test reads them back as the bell
 * does.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/prep-reader-doubles.php';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-alert-router.php';
foreach ( array( 'photo-shrink', 'photo-reader', 'photo-desk', 'sections', 'billing', 'install-date', 'match-desk' ) as $zprepsh_file ) {
	require_once dirname( __DIR__, 3 ) . '/zorderz-apps/apps/prep/includes/class-zprep-' . $zprepsh_file . '.php';
}
unset( $zprepsh_file );
defined( 'ZPREP_URL' ) || define( 'ZPREP_URL', 'https://example.com/prep/' );

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax() { return (bool) apply_filters( 'wp_doing_ajax', defined( 'DOING_AJAX' ) && DOING_AJAX ); }
}

// What drawing the page and saving a form call. A redirect ends the request, as it does on a site.
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $a, $d = array() ) { return array_merge( $d, is_array( $a ) ? $a : array() ); }
}
if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() { $u = get_userdata( get_current_user_id() ); return $u ? $u : (object) array( 'ID' => 0, 'display_name' => '', 'roles' => array() ); }
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $s ) { return strip_tags( (string) $s, '<a><strong><em><ul><ol><li><br><p><code><pre>' ); }
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $a = '' ) { return 'abc123nonce'; }
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( ...$a ) {}
}
if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( ...$a ) {}
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( ...$a ) {}
}
if ( ! function_exists( 'zprep_asset_ver' ) ) {
	function zprep_asset_ver( $rel ) { return 'x'; }
}
if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( $url, $status = 302 ) { throw new ZPrepIo_Stop( null, 'to ' . $url, $status ); }
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $a = -1, $n = '_wpnonce', $r = true, $echo = true ) { $h = '<input type="hidden" name="_wpnonce" value="x">'; if ( $echo ) { echo $h; } return $h; }
}
if ( ! function_exists( 'submit_button' ) ) {
	function submit_button( $t = 'Save' ) { echo '<button>' . htmlspecialchars( (string) $t ) . '</button>'; }
}

if ( ! class_exists( 'ZPrepSh_Case' ) ) {
	abstract class ZPrepSh_Case extends ZPrepIo_Case {

		const ACCOUNT = 7;
		const ROBIN   = 8;

		/** @var array|null */
		private $users = null;
		/** @var array the flow events fired. */
		protected $events = array();

		protected function setUp(): void {
			parent::setUp();
			$this->users = $GLOBALS['zdz_test_users'] ?? null;
			$GLOBALS['zdz_test_user_roles'] += array( self::ACCOUNT => array( 'administrator' ), self::ROBIN => array( 'administrator' ) );
			$GLOBALS['zdz_test_user_names'] += array( self::ACCOUNT => 'Blake', self::ROBIN => 'Robin' );
			$GLOBALS['zdz_test_user_meta'][ self::ACCOUNT ] = array( ZDZ_Privacy_View::META => '1' );
			$GLOBALS['zdz_test_options']['zdz_privacy_view_dm_to'] = self::ALEX;
			$this->db->statement( 'CREATE TABLE `wp_zdz_notifications` ( id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, alert_type TEXT, title TEXT, message TEXT, source_plugin TEXT, source_id INTEGER, source_meta TEXT, is_read INTEGER DEFAULT 0, read_at TEXT, created_at TEXT )' );
			ZPREP_Shop_Notice::register_types( ZDZ_Alert_Router::get_instance() );
			$this->db->delta( str_replace( 'NOT NULL ', '', self::sections_table() ) );
			ZPREP_Test_Jobs::flush();
			$this->people();
		}

		/** The table of field-measured sections, from the class's own statement. */
		private static function sections_table(): string {
			$src = (string) file_get_contents( ( new ReflectionClass( 'ZPREP_Sections' ) )->getFileName() );
			return preg_match( '/"(CREATE TABLE \{\$table\} \(.*?\) \{\$charset\};)"/s', $src, $m ) ? str_replace( array( '{$table}', ' {$charset};' ), array( 'wp_zprep_sections', '' ), $m[1] ) : '';
		}

		protected function tearDown(): void {
			if ( null === $this->users ) {
				unset( $GLOBALS['zdz_test_users'] );
			} else {
				$GLOBALS['zdz_test_users'] = $this->users;
			}
			ZPREP_Test_Jobs::$jobs    = null;
			ZPREP_Test_Jobs::$billing = null;
			ZPREP_Photo_Reader::$hub = null;
			ZPREP_Test_Jobs::flush();
			parent::tearDown();
		}

		/** The list get_users() reads, from the roles as they are now. */
		protected function people(): void {
			$GLOBALS['zdz_test_users'] = array();
			foreach ( $GLOBALS['zdz_test_user_roles'] as $id => $roles ) {
				$GLOBALS['zdz_test_users'][] = (object) array( 'ID' => $id, 'roles' => $roles, 'display_name' => $GLOBALS['zdz_test_user_names'][ $id ] );
			}
			ZDZ_Privacy_View::flush();
		}

		/** Name who may send an order (as the settings form saves it), and the person it goes to. */
		protected function lets( array $may, int $to = 0 ): void {
			$GLOBALS['zdz_test_options'][ ZPREP_Photo_Order::OPT_PEOPLE ] = $may;
			$GLOBALS['zdz_test_options'][ ZPREP_Photo_Order::OPT_ROUTER ] = $to;
		}

		/** Open Prep to accounts in Privacy View. */
		protected function open_prep(): void {
			$GLOBALS['zdz_test_options'][ ZPREP_Privacy_View::MODE_OPTION ] = 'on';
			$GLOBALS['zdz_test_filters']['zdz_privacy_view_allowed_apps']   = array( 'ZPREP_Privacy_View', 'allowed_apps' );
		}

		/** What the shop's form posts: an order cut from sheets, its rows as one JSON text. */
		protected static function form( array $over = array() ): array {
			$f           = self::order( $over );
			$f['pieces'] = is_string( $f['pieces'] ) ? $f['pieces'] : json_encode( $f['pieces'] );
			return $f;
		}

		/** Send an order as $uid through the request itself, and hand back its card; the test fails here when it is refused. */
		protected function sent( int $uid, array $over = array() ): array {
			$r = $this->ask( array( 'ZPREP_Shop_Desk', 'ajax_shop_create' ), $uid, self::form( $over ) );
			$this->assertTrue( $r[0], (string) ( is_array( $r[2] ) ? ( $r[2]['message'] ?? '' ) : $r[2] ) );
			return $r[2]['remake'];
		}

		/** Run one request as one person: [ ok, status, data ]. */
		protected function ask( $handler, int $uid, array $post = array(), string $nonce = 'good' ): array {
			if ( ! zprepio_doubles_are_live( 'wp_send_json_error', 'wp_send_json_success', 'check_ajax_referer' ) ) {
				$this->markTestSkipped( 'another test file defined the JSON reply functions first' );
			}
			$handler                          = is_string( $handler ) ? array( 'ZPREP_Dashboard', $handler ) : $handler;
			$GLOBALS['zdz_test_current_user'] = $uid;
			$_POST                            = array_merge( array( 'nonce' => $nonce ), $post );
			$level                            = ob_get_level();
			$sent                             = array( null, 0, 'the handler sent nothing' );
			try {
				call_user_func( $handler );
			} catch ( ZPrepIo_Stop $stop ) {
				$sent = array( $stop->ok, $stop->status, $stop->data );
			} finally {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
				while ( ob_get_level() < $level ) {
					ob_start(); // the guard ended the buffer the test runner opened
				}
				$_POST                            = array();
				$GLOBALS['zdz_test_current_user'] = 0;
			}
			return $sent;
		}

		/** The unread notices about waiting orders: [ [ user, order id, message ], ... ] */
		protected function bell(): array {
			$out = array();
			foreach ( $this->db->get_results( "SELECT user_id, source_id, message FROM wp_zdz_notifications WHERE alert_type = 'zprep_shop_order' AND is_read = 0 ORDER BY id", ARRAY_A ) as $n ) {
				$out[] = array( (int) $n['user_id'], (int) $n['source_id'], $n['message'] );
			}
			return $out;
		}

		protected function status( array $card ): string {
			return (string) ZPREP_Remakes::get( (int) $card['remake_id'] )['status'];
		}

		/** The job keys in $uid's list, top then tail. */
		protected function listed( int $uid ): array {
			$jobs = ZPREP_Dashboard::shop_jobs_for( $uid );
			return array_column( array_merge( $jobs['top'], $jobs['tail'] ), 'job_key' );
		}
	}
}
