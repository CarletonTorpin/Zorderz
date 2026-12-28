<?php
/**
 * Shared set-up for the unit tests of the Document desk's paper, its PDF and the customer's page: the kernel and app
 * classes they read, and small helpers (all prefixed zdz_test_deskpg_). Every WordPress stand-in is guarded and reads the
 * suite's shared globals.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/agreements-stubs.php';
require_once __DIR__ . '/estimate-stubs.php';

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/zdz-deskpg-no-content' );
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-deskpg-no-theme'; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
}
if ( ! function_exists( 'wp_roles' ) ) {
	function wp_roles() { return (object) array( 'role_names' => array() ); }
}

$zdz_deskpg_root = dirname( __DIR__, 3 );
foreach ( array( 'capabilities', 'item-engine', 'business-profile', 'identity-pack', 'privacy-view', 'price-book', 'doc-conventions' ) as $zdz_deskpg_f ) {
	require_once $zdz_deskpg_root . '/zorderz/inc/class-zdz-' . $zdz_deskpg_f . '.php';
}
foreach ( array( 'pack', 'desk-paper', 'desk-pdf' ) as $zdz_deskpg_f ) {
	require_once $zdz_deskpg_root . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_deskpg_f . '.php';
}
unset( $zdz_deskpg_root, $zdz_deskpg_f );

if ( ! function_exists( 'zdz_test_deskpg_book' ) ) {
	/** A published price book with these families: key => [ 'names' => words, 'warranty_url' =>, 'warranty_line' => ]. */
	function zdz_test_deskpg_book( array $families ): void {
		$book = array( 'version' => 'test', 'families' => array(), 'items' => array() );
		foreach ( $families as $key => $match ) {
			$book['families'][ $key ] = array( 'key' => $key, 'item_id' => $key, 'label' => ucfirst( str_replace( '_', ' ', $key ) ), 'brand' => '', 'aliases' => array(),
				'price_rules' => array(), 'rules' => array(), 'prompt' => '', 'match' => $match );
		}
		$p = new ReflectionProperty( 'ZDZ_Price_Book', 'pub' );
		$p->setAccessible( true );
		$p->setValue( null, $book );
	}
	/** A desk line. */
	function zdz_test_deskpg_line( string $name, int $cents = 0, string $qty = '1', string $desc = '' ): array {
		return array( 'name' => $name, 'description' => $desc, 'qty' => $qty, 'rate_cents' => $cents );
	}
	/** Everything these classes keep between calls, forgotten; the shared globals as a fresh site has them. */
	function zdz_test_deskpg_reset(): void {
		$GLOBALS['zdz_test_options']    = array();
		$GLOBALS['zdz_test_transients'] = array();
		$GLOBALS['zdz_test_filters']    = array( 'zagr_agreement_pack' => static function () { return 'us-federal'; } );
		zdz_test_deskpg_forget();
	}
	function zdz_test_deskpg_forget(): void {
		ZAGR_Pack::forget();
		ZEST_Deposit_Limit::reset();
		ZEST_Payment_Plan::set_config( null );
		ZDZ_Price_Book::flush();
		ZDZ_Doc_Conventions::flush();
		ZDZ_Business_Profile::flush();
	}
}

/* ── the customer's page: the rest of WordPress it touches ─────────────── */

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {   // the folder a test names in zdz_test_uploads, as the suite's other stand-in reads it
	function wp_upload_dir( ...$a ) {
		return array( 'basedir' => $GLOBALS['zdz_test_uploads'] ?? sys_get_temp_dir(), 'baseurl' => 'https://app.example.com/wp-content/uploads' );
	}
}
if ( ! function_exists( 'get_template_directory_uri' ) ) {
	function get_template_directory_uri() { return home_url( '/wp-content/themes/zorderz' ); }
}
if ( ! function_exists( 'set_url_scheme' ) ) {
	function set_url_scheme( $url, $scheme = null ) { return $scheme ? (string) preg_replace( '#^\w+://#', $scheme . '://', (string) $url ) : (string) $url; }
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
}
if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( ...$a ) { return true; }
}
if ( ! function_exists( 'add_rewrite_rule' ) ) {
	function add_rewrite_rule( $rule, $to, $where = 'bottom' ) { $GLOBALS['zdz_test_deskpg_rules'][] = array( $rule, $to, $where ); }
}
if ( ! function_exists( 'flush_rewrite_rules' ) ) {
	function flush_rewrite_rules( $hard = true ) { $GLOBALS['zdz_test_deskpg_flushes'][] = $hard; }
}
$zdz_deskpg_inc = dirname( __DIR__, 3 ) . '/zorderz-apps/apps/estimate/includes/';
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-client-ip.php';
if ( is_file( $zdz_deskpg_inc . 'class-zest-desk.php' ) ) {   // the desk itself: without it the page has nothing to show
	require_once $zdz_deskpg_inc . 'class-zest-desk.php';
	require_once $zdz_deskpg_inc . 'class-zest-desk-view.php';
}
unset( $zdz_deskpg_inc );

if ( ! class_exists( 'ZDZ_Test_DeskPg_DB' ) ) {
	/** No tables; only the options row that one request in a race can make. */
	class ZDZ_Test_DeskPg_DB extends ZDZ_Test_Empty_DB {
		public $made = array();
		public function query( $sql ) {
			if ( preg_match( "/^INSERT IGNORE INTO wp_options \\(option_name, option_value, autoload\\) VALUES \\('([^']+)'/", (string) $sql, $m ) ) {
				$new                 = ! isset( $this->made[ $m[1] ] );
				$this->made[ $m[1] ] = true;
				return $new ? 1 : 0;
			}
			return parent::query( $sql );
		}
	}

	/**
	 * The documents gateway's three operations for a customer's page, in memory: a document found by its link's hash, seen, and
	 * approved. $lose: an operation whose next answer is lost after it did its work; $down: no answer at all; $before: a
	 * callable( $op, $args ) run before an operation (an edit landing in between).
	 */
	final class ZDZ_Test_DeskPg_Store {
		public $docs   = array();
		public $calls  = array();
		public $down   = false;
		public $lose   = '';
		public $before = null;
		public $fail   = '';     // this operation answers server_error
		private $n     = 0;

		public function __invoke( $url, $args ) {
			$b             = json_decode( (string) $args['body'], true );
			$op            = (string) $b['op'];
			$a             = (array) $b['args'];
			$this->calls[] = array( $op, $a );
			if ( null !== $this->before ) {
				call_user_func( $this->before, $op, $a );
			}
			if ( $this->down ) {
				return new WP_Error( 'http_request_failed', 'no answer' );
			}
			list( $code, $res ) = $op === $this->fail ? array( 500, array( 'ok' => false, 'error' => 'server_error' ) ) : $this->answer( $op, $a );
			if ( $op === $this->lose ) {
				$this->lose = '';
				return new WP_Error( 'http_request_failed', 'timed out' );
			}
			return array( 'response' => array( 'code' => $code ), 'body' => json_encode( $res ), 'headers' => array() );
		}

		private function answer( string $op, array $a ): array {
			$no = static function ( string $code, int $http ) { return array( $http, array( 'ok' => false, 'error' => $code ) ); };
			$id = null;
			foreach ( $this->docs as $k => $d ) {
				if ( '' !== (string) $d['view_hash'] && hash_equals( (string) $d['view_hash'], (string) ( $a['view_hash'] ?? '' ) ) ) {
					$id = $k;
				}
			}
			if ( null === $id || 'void' === $this->docs[ $id ]['status'] ) {
				return $no( 'not_found', 404 );
			}
			$d = &$this->docs[ $id ];
			if ( 'doc.by_view' === $op ) {
				return array( 200, array( 'ok' => true, 'result' => array( 'doc' => $this->shown( $d ), 'body' => $d['body'], 'pays' => $d['pays'] ) ) );
			}
			if ( 'doc.seen' === $op ) {
				if ( ! in_array( $a['level'] ?? '', array( 'opened', 'viewed', 'engaged' ), true ) ) {
					return $no( 'bad_request', 400 );
				}
				$d[ $a['level'] . '_count' ]++;
				return array( 200, array( 'ok' => true, 'result' => array( 'ok' => true ) ) );
			}
			if ( 'doc.approve' === $op ) {
				if ( 'estimate' !== $d['kind'] ) {
					return $no( 'not_estimate', 400 );
				}
				if ( ! empty( $d['approved_at'] ) ) {
					return array( 200, array( 'ok' => true, 'result' => array( 'doc' => $this->shown( $d ), 'again' => true ) ) );
				}
				if ( (int) ( $a['version'] ?? 0 ) !== (int) $d['version'] ) {
					return $no( 'changed', 409 );
				}
				$d['approved_at']      = gmdate( 'Y-m-d\TH:i:s\Z' );
				$d['approved_version'] = (int) $a['version'];
				return array( 200, array( 'ok' => true, 'result' => array( 'doc' => $this->shown( $d ) ) ) );
			}
			return $no( 'unknown_op', 400 );
		}

		private function shown( array $d ): array {
			unset( $d['view_hash'], $d['body'], $d['pays'] );
			return $d;
		}

		/** A document with a link: [ id, token ]. */
		public function seed( array $row = array(), array $body = array(), array $pays = array() ): array {
			$this->n++;
			$inv   = 'invoice' === ( $row['kind'] ?? 'estimate' );
			$id    = 'd_deskpg' . str_pad( strtr( (string) $this->n, '0189', 'abcd' ), 14, 'a', STR_PAD_LEFT );
			$token = ZEST_Desk_View::new_token();
			$now   = gmdate( 'Y-m-d\TH:i:s\Z' );
			$body  = $body + array(
				'v' => 1, 'kind' => $inv ? 'invoice' : 'estimate', 'number' => sprintf( 'DESK-%s-1217-A%sBC', $inv ? 'I' : 'E', chr( 64 + $this->n ) ), 'issued' => '2026-12-17',
				'customer' => array( 'name' => 'Alex Rivera', 'first' => 'Alex', 'last' => 'Rivera', 'email' => 'alex@example.com', 'phone' => '555-0100', 'street' => '100 Example Way', 'city' => 'Springfield', 'state' => 'CA', 'zip' => '00000' ),
				'lines' => array( zdz_test_deskpg_line( 'Widget', 12500, '2', 'Plain, 12x24' ), zdz_test_deskpg_line( 'Gadget', 125050 ) ),
				'notes' => 'Call first', 'terms' => 'Due upon completion', 'reference' => 'REF-1001', 'from_fb' => '', 'made_by' => array( 'id' => 11, 'name' => 'Casey Example' ),
			);
			$this->docs[ $id ] = $row + array(
				'id' => $id, 'kind' => 'estimate', 'number' => $body['number'], 'version' => 1, 'status' => 'emailed', 'total_cents' => 150050, 'paid_cents' => 0,
				'created_by' => 11, 'created_at' => $now, 'updated_at' => $now, 'emailed_at' => $now, 'emailed_count' => 1, 'fb_state' => 'waiting', 'fb_checked' => 0,
				'view_hash' => hash( 'sha256', $token ), 'view_at' => $now, 'opened_count' => 0, 'viewed_count' => 0, 'engaged_count' => 0, 'approved_at' => null, 'approved_version' => null,
				'body' => ZEST_Docs_Gate::seal( $body ), 'pays' => $pays,
			);
			return array( $id, $token );
		}

		/** What was asked of it, by operation. */
		public function ops(): array {
			return array_column( $this->calls, 0 );
		}
	}
}
