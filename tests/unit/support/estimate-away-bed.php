<?php
/**
 * What the tests of "Estimates while the billing system does not answer" start from: Estimates, the Document desk and its
 * line as they are, FreshBooks in memory (estimate-billing-world.php), the documents store in memory, a CRM in memory, and a
 * database in SQLite. Each such test is a PHP process of its own.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

require __DIR__ . '/estimate-billing-world.php';
$GLOBALS['zdz_hears']['zest_billing_saved'] = array( array( 'ZEST_Away', 'written' ), array( 'ZEST_Last_Word', 'on_saved' ) );
require __DIR__ . '/../../bootstrap-unit.php';
$zdz_log = tempnam( sys_get_temp_dir(), 'away' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $zdz_log );
class_alias( 'stdClass', 'PHPUnit\Framework\TestCase' );   // the shared set-up is written as a test's
require __DIR__ . '/estimate-book-stubs.php';
require __DIR__ . '/desk-lead-stubs.php';
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $p = '' ) { return 'https://example.com' . $p; }
}
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $r, $h ) { return (string) ( $r['headers'][ $h ] ?? '' ); }
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() { return $GLOBALS['zdz_test_current_user'] > 0; }
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $h ) { return isset( $GLOBALS['zdz_test_filters'][ $h ] ); }
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-away-no-theme'; }
}
if ( ! function_exists( 'get_template_directory_uri' ) ) {
	function get_template_directory_uri() { return 'https://example.com/theme'; }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'set_url_scheme' ) ) {
	function set_url_scheme( $url, $scheme = null ) { return (string) $url; }
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir( ...$a ) { return array( 'basedir' => sys_get_temp_dir(), 'baseurl' => 'https://example.com/uploads', 'error' => false ); }
}
if ( ! function_exists( 'wp_roles' ) ) {
	function wp_roles() { return (object) array( 'role_names' => array() ); }
}
if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( ...$a ) { return true; }
}
if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( $s, $f = 'Y-m-d H:i:s' ) { return gmdate( $f, (int) strtotime( $s . ' UTC' ) ); }
}
$zdz_root = dirname( __DIR__, 3 );
$zdz_est  = $zdz_root . '/zorderz-apps/apps/estimate/includes/';
foreach ( array( 'core-freshbooks', 'doc-guard', 'doc-preservation' ) as $zdz_f ) {
	require_once $zdz_root . '/zorderz/inc/class-zdz-' . $zdz_f . '.php';
}
foreach ( array( 'interface-zest-ai-provider', 'interface-zest-desk-billing', 'class-zest-desk-billing-freshbooks', 'class-zest-poe-client', 'class-zest-router-client', 'class-zest-engine', 'class-zest-followup-ajax', 'class-zest-rows-note', 'class-zest-dashboard', 'class-zest-approve', 'class-zest-accept-watch', 'class-zest-accept-record', 'class-zest-code-gate', 'class-zest-last-word', 'class-zest-sheet', 'class-zest-lists', 'class-zest-desk-paper', 'class-zest-desk-pdf', 'class-zest-desk-view', 'class-zest-desk-catchup', 'class-zest-away', 'class-zest-later', 'class-zest-away-client', 'class-zest-rights', 'class-zest-pack', 'class-zest-billing-view', 'class-zest-put-lines', 'class-zest-sheet-customer', 'class-zest-sale-paper', 'class-zest-sale-form', 'class-zest-added-measurements', 'class-zest-measurements-add' ) as $zdz_f ) {
	require_once $zdz_est . $zdz_f . '.php';
}

/** The model that works out a change asked for in words: what the test says it answers. */
final class ZDZ_Test_Away_Model implements ZEST_AI_Provider {
	/** @var callable the lines it is shown => the lines it answers */
	public static $does;
	public function is_configured(): bool { return true; }
	public function complete( array $messages, array $opts = array() ): array {
		return array( 'ok' => true, 'text' => json_encode( array( 'line_items' => call_user_func( self::$does, json_decode( $messages[1]['content'], true )['existing_line_items'] ) ) ), 'error' => '' );
	}
	public function parse_json( string $text ) { return json_decode( $text, true ); }
}

/** The documents gateway in memory, with the store's own rules, for ZEST_Docs_Gate::$transport. */
final class ZDZ_Test_Away_Store {
	public $docs  = array();
	public $pays  = array();
	public $calls = array();
	/** It answers nothing; or operations whose next answer is lost after they were carried out, or does not say the id. */
	public $down = false;
	public $lose = array();
	public $mute = array();
	/** @var callable|null runs before each operation: ( op, args, store ) */
	public $on   = null;
	private $n   = 0;

	public function __invoke( $url, $args ) {
		$in            = json_decode( (string) $args['body'], true );
		$op            = (string) $in['op'];
		$this->calls[] = $op;
		if ( null !== $this->on ) {
			call_user_func( $this->on, $op, (array) $in['args'], $this );
		}
		if ( $this->down ) {
			return new WP_Error( 'http_request_failed', 'no answer' );
		}
		$r = $this->run( $op, (array) $in['args'] );
		$k = array_search( $op, $this->lose, true );
		if ( false !== $k ) {
			unset( $this->lose[ $k ] );
			return new WP_Error( 'http_request_failed', 'timed out' );
		}
		$k = array_search( $op, $this->mute, true );
		if ( false !== $k ) {
			unset( $this->mute[ $k ], $r['id'] );
		}
		return array( 'response' => array( 'code' => is_string( $r ) ? 409 : 200 ), 'body' => json_encode( is_string( $r ) ? array( 'ok' => false, 'error' => $r ) : array( 'ok' => true, 'result' => $r ) ) );
	}

	private static function now(): string { return gmdate( 'Y-m-d\TH:i:s\Z' ); }

	private function out( array $d ): array { unset( $d['body'], $d['view_hash'] ); return $d; }

	/** One change of the billing system's state: from one of $from, with the claim's number when it is given. */
	private function turn( array $a, array $from, array $set ) {
		$t = 'pay' === ( $a['kind'] ?? 'doc' ) ? 'pays' : 'docs';
		$r = $this->{$t}[ $a['id'] ] ?? null;
		if ( null === $r ) {
			return 'not_found';
		}
		if ( ! in_array( $r['fb_state'], $from, true ) || ( isset( $a['tries'] ) && (int) $a['tries'] !== (int) $r['fb_tries'] ) ) {
			return 'bad_state';
		}
		$this->{$t}[ $a['id'] ] = $set + array( 'fb_at' => self::now() ) + $r;
		return array( 'ok' => true );
	}

	private function by_link( string $hash ): ?string {
		foreach ( $this->docs as $id => $d ) {
			if ( $hash === $d['view_hash'] && '' !== $hash ) {
				return $id;
			}
		}
		return null;
	}

	private function run( string $op, array $a ) {
		$id = (string) ( $a['id'] ?? '' );
		if ( in_array( $op, array( 'doc.get', 'doc.update', 'doc.void', 'doc.view', 'doc.unview', 'doc.emailed' ), true ) && ! isset( $this->docs[ $id ] ) ) {
			return 'not_found';
		}
		switch ( $op ) {
			case 'doc.create':
				foreach ( $this->docs as $d ) {
					if ( $d['number'] === $a['number'] ) {
						return 'number_taken';
					}
				}
				$id                = 'd_' . str_pad( strtr( (string) ++$this->n, '0189', 'abcd' ), 20, 'a', STR_PAD_LEFT );
				$this->docs[ $id ] = array( 'id' => $id, 'version' => 1, 'status' => 'draft', 'paid_cents' => 0, 'created_at' => self::now(), 'fb_state' => 'waiting', 'fb_id' => '', 'fb_number' => '', 'fb_client_id' => '', 'fb_note' => '',
					'fb_at' => '', 'fb_tries' => 0, 'fb_checked' => 0, 'emailed_at' => '', 'emailed_count' => 0, 'approved_at' => '', 'fb_accept' => '', 'view_hash' => '', 'view_sealed' => '', 'view_at' => '', 'from_doc' => '', 'from_fb' => '' );
				$this->docs[ $id ] = array_intersect_key( $a, array_flip( array( 'kind', 'number', 'total_cents', 'label', 'body', 'created_by', 'from_doc', 'from_fb' ) ) ) + $this->docs[ $id ];
				return array( 'id' => $id, 'version' => 1, 'number' => $a['number'] );
			case 'doc.find':
				foreach ( $this->docs as $d ) {
					if ( $d['number'] === $a['number'] ) {
						return array( 'doc' => $this->out( $d ) );
					}
				}
				return 'not_found';
			case 'doc.get':
				return array( 'doc' => $this->out( $this->docs[ $id ] ), 'body' => $this->docs[ $id ]['body'], 'pays' => array_values( array_filter( $this->pays, static function ( $p ) use ( $id ) { return $id === $p['doc_id']; } ) ) );
			case 'doc.update':
				$d = $this->docs[ $id ];
				if ( 'void' === $d['status'] || '' !== $d['approved_at'] || 'waiting' !== $d['fb_state'] || $d['fb_checked'] ) {
					return '' !== $d['approved_at'] ? 'approved' : ( 'void' === $d['status'] ? 'void' : 'locked' );
				}
				if ( (int) $a['base_version'] !== $d['version'] ) {
					return 'changed';
				}
				$this->docs[ $id ] = array( 'version' => $d['version'] + 1 ) + array_intersect_key( $a, array_flip( array( 'total_cents', 'label', 'body' ) ) ) + $d;
				return array( 'version' => $d['version'] + 1 );
			case 'doc.void':
				if ( 'waiting' !== $this->docs[ $id ]['fb_state'] ) {
					return 'sent_to_billing';
				}
				$this->docs[ $id ]['status'] = 'void';
				return array( 'doc' => $this->out( $this->docs[ $id ] ) );
			case 'doc.view':
				if ( '' === $this->docs[ $id ]['view_hash'] ) {
					$this->docs[ $id ] = array( 'view_hash' => $a['view_hash'], 'view_sealed' => $a['view_sealed'], 'view_at' => self::now() ) + $this->docs[ $id ];
				}
				return array( 'doc' => $this->out( $this->docs[ $id ] ) );
			case 'doc.unview':
				$this->docs[ $id ] = array( 'view_hash' => '', 'view_sealed' => '', 'view_at' => '' ) + $this->docs[ $id ];
				return array( 'doc' => $this->out( $this->docs[ $id ] ) );
			case 'doc.emailed':
				$this->docs[ $id ] = array( 'emailed_at' => self::now(), 'emailed_count' => $this->docs[ $id ]['emailed_count'] + 1, 'status' => 'sent' ) + $this->docs[ $id ];
				return array( 'doc' => $this->out( $this->docs[ $id ] ) );
			case 'doc.by_view':
				$id = $this->by_link( (string) $a['view_hash'] );
				return null === $id ? 'not_found' : array( 'doc' => $this->out( $this->docs[ $id ] ), 'body' => $this->docs[ $id ]['body'], 'pays' => array() );
			case 'doc.approve':
				$id = $this->by_link( (string) $a['view_hash'] );
				if ( null === $id ) {
					return 'not_found';
				}
				if ( '' !== $this->docs[ $id ]['approved_at'] ) {
					return array( 'doc' => $this->out( $this->docs[ $id ] ), 'again' => true );
				}
				if ( (int) $a['version'] !== $this->docs[ $id ]['version'] ) {
					return 'changed';
				}
				$this->docs[ $id ] = array( 'approved_at' => self::now(), 'fb_accept' => 'waiting' ) + $this->docs[ $id ];
				return array( 'doc' => $this->out( $this->docs[ $id ] ) );
			case 'doc.list':
				return array( 'docs' => array_values( array_map( array( $this, 'out' ), array_reverse( $this->docs ) ) ), 'next' => null );
			case 'fb.stuck':
				$n = 0;
				foreach ( $this->docs as $k => $d ) {
					if ( 'sending' === $d['fb_state'] && strtotime( $d['fb_at'] ) < time() - (int) $a['older_than_s'] ) {
						$this->docs[ $k ] = array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => 'interrupted' ) + $d;
						$n++;
					}
				}
				return array( 'moved' => $n );
			case 'fb.queue':
				$docs = array_values( array_filter( $this->docs, static function ( $d ) { return 'waiting' === $d['fb_state'] && 'void' !== $d['status']; } ) );
				return array( 'docs' => array_map( function ( $d ) { return array( 'doc' => $this->out( $d ), 'body' => $d['body'] ); }, array_slice( $docs, 0, (int) $a['limit'] ) ), 'pays' => array(), 'missing_body' => array() );
			case 'fb.claim':
				if ( 'waiting' !== ( $this->docs[ $id ]['fb_state'] ?? '' ) ) {
					return array( 'claimed' => false );
				}
				$this->docs[ $id ] = array( 'fb_state' => 'sending', 'fb_at' => self::now(), 'fb_tries' => $this->docs[ $id ]['fb_tries'] + 1 ) + $this->docs[ $id ];
				return array( 'claimed' => true, 'tries' => $this->docs[ $id ]['fb_tries'], 'version' => $this->docs[ $id ]['version'], 'body' => $this->docs[ $id ]['body'] );
			case 'fb.done':
				return $this->turn( $a, isset( $a['tries'] ) ? array( 'sending', 'check' ) : array( 'check' ), array( 'fb_state' => 'done', 'fb_note' => '' ) + array_intersect_key( $a, array_flip( array( 'fb_id', 'fb_number', 'fb_client_id' ) ) ) );
			case 'fb.back':
				return $this->turn( $a, array( 'sending' ), array( 'fb_state' => 'waiting', 'fb_note' => (string) $a['note'] ) );
			case 'fb.check':
				return $this->turn( $a, array( 'sending' ), array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => (string) $a['note'] ) );
			case 'fb.retry':
				return $this->turn( $a, array( 'check' ), array( 'fb_state' => 'waiting' ) );
			case 'fb.checklist':
				return array( 'docs' => array_values( array_map( array( $this, 'out' ), array_filter( $this->docs, static function ( $d ) { return 'check' === $d['fb_state']; } ) ) ), 'pays' => array() );
			case 'fb.accept_queue':
				$state = (string) ( $a['state'] ?? 'waiting' );
				return array( 'items' => array_values( array_map( array( $this, 'out' ), array_filter( $this->docs, static function ( $d ) use ( $state ) { return $state === $d['fb_accept'] && 'done' === $d['fb_state']; } ) ) ) );
			case 'fb.accepted':
				$this->docs[ $id ] = array( 'fb_accept' => $a['result'], 'fb_note' => (string) ( $a['note'] ?? '' ) ) + $this->docs[ $id ];
				return array( 'doc' => $this->out( $this->docs[ $id ] ) );
			case 'stats':
				$out = array( 'docs' => array(), 'pays' => array(), 'oldest_waiting_at' => null );
				foreach ( $this->docs as $d ) {
					$out['docs'][ $d['fb_state'] ] = ( $out['docs'][ $d['fb_state'] ] ?? 0 ) + 1;
					if ( 'waiting' === $d['fb_state'] && 'void' !== $d['status'] ) {
						$out['oldest_waiting_at'] = min( $out['oldest_waiting_at'] ?? $d['created_at'], $d['created_at'] );
					}
				}
				return $out;
		}
		return 'unknown_op';
	}

	public function asked( string $op ): int { return count( array_keys( $this->calls, $op, true ) ); }
}

/* ── the checks ───────────────────────────────────────────────────────────── */

$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want, JSON_UNESCAPED_UNICODE ) . "\n     got      " . json_encode( $got, JSON_UNESCAPED_UNICODE );
	}
}
function has( string $needle, string $hay, string $what, bool $want = true ): void { is_same( $want, false !== strpos( $hay, $needle ), $what . ' [' . $needle . ']' . ( $want ? ' in "' . substr( $hay, 0, 400 ) . '"' : '' ) ); }
function no_word_of_it( string $words, string $what ): void { is_same( 0, preg_match( '/billing|freshbooks|temporar|waits/i', $words ), $what . ': no word about a billing system in "' . substr( $words, 0, 300 ) . '"' ); }

$site = new class() extends ZDZ_Test_DeskOld_LeadCase {
	public function start(): void {
		$this->setUp();
		$this->store               = new ZDZ_Test_Away_Store();
		ZEST_Docs_Gate::$transport = $this->store;
		$this->catalog( array( 'sample-widget' => 'Widget' ) );
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => array( 'provenance_line' => array( 'enabled' => true ) ) );
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::KEPT ] = ZDZ_Doc_Conventions::PATTERNS_BEFORE;   // a site from before 2.2: what it asks of the billing system is what it was
		ZDZ_Doc_Conventions::flush();
		$this->db->table( ZEST_Away::schema( 'wp_', '' ) );
		$made = ( new ReflectionMethod( ZDZ_Test_DeskOld_Case::class, 'create_of' ) )->getClosure();
		$this->db->table( $made( 'zorderz-apps/apps/estimate/includes/class-zest-db.php', '{$changes}', 'wp_zest_line_changes' ) );
		$this->db->table( $made( 'zorderz-apps/apps/estimate/includes/class-zest-db.php', '{$wpdb->prefix}zest_desk_made', 'wp_zest_desk_made' ) );
		foreach ( array_column( $GLOBALS['zdz_test_users'], 'ID' ) as $u ) {
			$GLOBALS['zdz_test_user_meta'][ $u ]['zdz_allowed_apps'] = array( 'estimate-creator', 'document-desk' );
		}
	}
	/** This site's copy of the billing system's customer list, read once and ready. */
	public function copies(): void {
		$this->db->table( ZEST_Client_Index::schema( 'wp_', '' ) );
		update_option( ZEST_Client_Index::DB_OPTION, ZEST_Client_Index::DB_VERSION );
		update_option( ZEST_Client_Index::STATE_OPTION, array( 'complete' => true ) );
	}
	public function sign_in( string $state ): void { ZEST_Desk_Catchup::$sign_in_probe = static function () use ( $state ) { return array( 'state' => $state ); }; }
	public function store(): ZDZ_Test_Away_Store { return $this->store; }
	public function db(): ZDZ_Test_DeskOld_DB { return $this->db; }
	public function crm(): ZDZ_Test_DeskOld_Crm { return $this->crm; }
	public function row( int $id ): array { return (array) $this->db->one( 'wp_zest_estimates', 'id', $id ); }
	public function rec( int $id ): array { return (array) $this->db->one( 'wp_zest_away', 'row_id', $id ); }
	/** The background work on CRM leads, a while later. */
	public function leads_worked( int ...$after ): array { return $this->work( ...$after ); }
	/** A new request, a minute after the last one: nothing read before is remembered, and a silence counts no more. */
	public function later(): void {
		$this->again();
		ZEST_Away::flush();
		ZEST_Desk_Catchup::flush();
		unset( $GLOBALS['zdz_test_transients']['zest_away_down'] );
		foreach ( array_keys( $GLOBALS['zdz_test_transients'] ) as $k ) {
			if ( 0 === strpos( (string) $k, 'zest_sent_now_' ) ) {
				unset( $GLOBALS['zdz_test_transients'][ $k ] );
			}
		}
	}
};
$site->start();
$site->sign_in( 'ok' );
$zdz_engine = new ReflectionProperty( 'ZEST_Dashboard', 'engine' );
$zdz_engine->setAccessible( true );
$zdz_engine->setValue( null, new ZEST_Estimate_Engine( new ZDZ_Test_Away_Model() ) );
const ALEX   = 81;  // sales, AA
const JORDAN = 82;  // sales, JJ
const SAM    = 83;  // the office
const CASEY  = 85;  // the administrator tier

/** An estimate as New estimate sends it. */
function make( array $over = array(), int $uid = ALEX, ?array $for = null ): array {
	$GLOBALS['zdz_test_current_user'] = $uid;
	return ZEST_Dashboard::create_core( $over + array(
		'customer'       => array( 'first_name' => 'Morgan', 'last_name' => 'Example', 'email' => 'morgan@example.com', 'phone' => '555-555-0101', 'street' => '1 First Street', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '10001' ),
		'customer_email' => 'morgan@example.com',
		'customer_name'  => 'Morgan Example',
		'line_items'     => array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 3, 'unit_price' => 300 ), array( 'description' => 'Fitting', 'quantity' => 1.5, 'unit_price' => 40 ) ),
		'notes'          => 'Thank you.',
		'reference'      => 'LAMP-7',
	), $uid, $for );
}
function row( array $res ): array { return $GLOBALS['site']->row( (int) $res['row_id'] ); }
function rec( array $res ): array { return $GLOBALS['site']->rec( (int) $res['row_id'] ); }
/** The document of the desk that stands for it, and its body. */
function doc_of( array $res ): array { return $GLOBALS['site']->store()->docs[ rec( $res )['doc_id'] ] ?? array(); }
function body_of( array $res ): array { return (array) ZEST_Docs_Gate::unseal( (string) ( doc_of( $res )['body'] ?? '' ) ); }
/** Its customer, with the link of their email: callable( 'GET' | 'POST', the form ) => the page. Signed in nowhere. */
function visitor( array $res ): callable {
	$link = (string) ( ZEST_Docs_Gate::unseal( (string) doc_of( $res )['view_sealed'] )['t'] ?? '' );
	return static function ( string $how, array $post = array() ) use ( $link ): array {
		$was                              = $GLOBALS['zdz_test_current_user'];
		$GLOBALS['zdz_test_current_user'] = 0;
		$page                             = ZEST_Desk_View::handle( $link, $how, array(), $post, array( 'REMOTE_ADDR' => '203.0.113.7', 'REQUEST_URI' => '/estimate/' . $link . '/' ) );
		$GLOBALS['zdz_test_current_user'] = $was;
		return $page;
	};
}
/** The billing system goes away: no request reaches it, or (lost) each is carried out and its answer lost. */
function away( string $how = 'down' ): void { ZDZ_Test_FB::$says = array( 'GET ' => $how, 'POST ' => $how, 'PUT ' => $how ); }
function back(): void { ZDZ_Test_FB::$says = array(); $GLOBALS['site']->later(); }
/** A change by hand on the opened estimate: { type, line, to } each; $words: { notes, terms, reference }. [ ok, answer ]. */
function by_hand( array $res, array $changes, array $words = array(), int $uid = ALEX ): array {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$id  = (string) row( $res )['billing_doc_id'];
	$doc = (array) ZEST_Billing_Doc::read( 'estimate', $id );
	return ZEST_Billing_View::save( 'estimate', $id, ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) ( $doc['notes'] ?? '' ) ), substr( hash( 'sha256', uniqid( '', true ) ), 0, 40 ), '', $changes, $uid, array(), true, $words );
}
/** A change asked for in words. */
function in_words( array $res, callable $does, int $uid = ALEX ): array {
	$GLOBALS['zdz_test_current_user'] = $uid;
	ZDZ_Test_Away_Model::$does        = $does;
	$args = array( 'estimate_number' => '', 'estimate_id' => (int) $res['row_id'], 'instruction' => 'change it', 'image_urls' => array(), 'confirm_hash' => '', 'doc' => null );
	$pre  = ZEST_Dashboard::compute_update_preview( $args, $uid );
	return empty( $pre['ok'] ) ? $pre : ZEST_Dashboard::commit_update( array( 'confirm_hash' => $pre['confirm_hash'], 'doc' => json_decode( json_encode( $pre['preview'] ), true ) ) + $args, $uid );
}
/** The estimate as the billing system has it, whatever waits here. */
function there( array $res ): array { return ZDZ_Test_FB::$ests[ (int) row( $res )['billing_doc_id'] ] ?? array(); }
function lines_there( array $res ): array { return array_map( static function ( $l ) { return $l['name'] . ' ' . ( 0 + $l['qty'] ) . ' x ' . $l['unit_cost']['amount']; }, there( $res )['lines'] ?? array() ); }
/** A request of the screen, by this person: [ ok, what it answers ]. */
function request( callable $handler, array $post, int $uid = ALEX ): array {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$_POST                            = array( 'nonce' => 'good' ) + $post;
	try {
		$handler();
	} catch ( ZPrepIo_Stop $r ) {
		return array( $r->ok, $r->data );
	} finally {
		$_POST = array();
	}
	return array( false, null );
}
/** One run of the desk's line. */
function line(): array { $GLOBALS['site']->later(); return ZEST_Desk_Catchup::run_once(); }
function done(): void {
	global $checks, $failed, $zdz_log;
	if ( $failed ) {
		echo count( $failed ) . ' of ' . $checks . " failed\n\n - " . implode( "\n - ", $failed ) . "\n";
		echo "\n--- log ---\n" . substr( (string) file_get_contents( $zdz_log ), -3000 );
		unlink( $zdz_log );
		exit( 1 );
	}
	unlink( $zdz_log );
	echo 'OK (' . $checks . " checks)\n";
}
