<?php
/**
 * Test estimates of an account in Privacy View, with the whole Estimates app loaded: what the account may ask for, what
 * is made of it, who sees it, and what it never reaches.
 *
 *   - closed unless both switches are on; every request carries its own fields and nothing else;
 *   - the server decides who it is for: the test mark, a number kept for fiction, the administrator's own email; nothing
 *     a page posts goes into one;
 *   - the account and its administrator see it, in a list of their own; no list, count, look-up, follow-up or screen of
 *     anybody shows one, and no other request of the app works on one;
 *   - nothing is asked of the billing system or the CRM, both connected; no event is fired, whatever becomes of it;
 *   - its email leaves with the administrator's address and no other, or not at all;
 *   - a reading makes one estimate; a day is counted; a removed one is gone for everybody and its id is never used again.
 *
 * Standalone (its own PHP process: working hooks, and requests that end). Run: php tests/unit/test-estimate-test-estimates.php
 */

require __DIR__ . '/support/estimate-site.php';

/** The Ai: answers what the test tells it to, and says who asked. Names it knows arrive coded, as from the real router. */
final class ZDZ_Core_LLM {
	public static $answer = array();
	public static $asked  = array();
	public static function models() { return array( 'primary' => 'example-model' ); }
	public static function ask( $role, $request, $ctx ) {
		self::$asked[] = array( 'session' => get_current_user_id(), 'said' => $request['messages'][0]['content'] );
		return is_array( self::$answer ) ? array( 'text' => json_encode( self::$answer, JSON_UNESCAPED_UNICODE ), 'model' => 'example-model', 'usd' => 0.0 ) : new WP_Error( 'off', 'The Ai said something of its own about Morgan Example.' );
	}
	public static function parse_json( $s ) { return json_decode( (string) $s, true ); }
}
final class ZDZ_Private {
	const PLAIN_WORDS_OPT = 'zdz_private_plain_words';
	public static function for( $purpose ) { return new self(); }
	public function encode( $s ) { return (string) $s; }
	/** A coded name comes back as the person's own only when it is asked for whole. */
	public function decode( $s, $show ) { return $show ? str_replace( 'NAME_1', 'Morgan', (string) $s ) : (string) $s; }
}
/** What the business sells: widgets and gadgets, 25 each where nobody said a price. */
final class ZDZ_Item_Engine {
	const ITEMS = array( 'widget' => 'Example Widget', 'gadget' => 'Example Gadget' );
	public static $away = false;
	public static function version() { return 1; }
	public static function kinds() { return array_keys( self::ITEMS ); }
	public static function get( $id ) { return isset( self::ITEMS[ $id ] ) ? array( 'id' => $id, 'display_name' => self::ITEMS[ $id ], 'pricing_scheme_id' => 'each' ) : null; }
	public static function classify( $text ) {
		foreach ( self::ITEMS as $id => $name ) {
			if ( false !== stripos( $text, $id ) ) { return $id; }
		}
		return null;
	}
	public static function match( $text, $opts = array() ) {
		if ( self::$away ) { throw new RuntimeException( 'the catalog is away' ); }
		return self::get( (string) self::classify( $text ) );
	}
	public static function resolve_price( $scheme, $ctx = array() ) { return array( 'amount' => 25.0, 'method' => 'each' ); }
}
/** The billing system and the CRM, connected: whatever is asked of either is kept. */
class Est_Site_Outside {
	public function is_configured() { return ! empty( $GLOBALS['est_site']['connected'] ); }
	public function __call( $m, $a ) { $GLOBALS['est_site']['outside'][] = static::class . '::' . $m; return array(); }
}
final class ZDZ_Core_FreshBooks extends Est_Site_Outside {}
final class ZDZ_Core_Nutshell extends Est_Site_Outside {}
$GLOBALS['est_site']['outside'] = array();
$GLOBALS['est_site']['connected'] = true;

const ALEX   = 61; // sales
const RILEY  = 64; // the shared device
const CASEY  = 65; // the owner
const ROBIN  = 66; // the administrator the account may message
const MORGAN = 67; // another administrator
const PV     = 70; // the account, with an administrator's role
const SECOND = 71; // another account in Privacy View
$db = est_site_boot( array(
	ALEX   => array( 'zdz_sales', 'AA', 'Alex Example', 'alex@example.com' ),
	RILEY  => array( 'zdz_general', '', 'Riley', 'riley@example.com' ),
	CASEY  => array( 'zdz_owner', 'CC', 'Casey Example', 'casey@example.com' ),
	ROBIN  => array( 'administrator', 'RR', 'Robin Example', 'robin@example.com' ),
	MORGAN => array( 'administrator', 'MM', 'Morgan Example', 'morgan@example.com' ),
	PV     => array( 'administrator', 'PV', 'Assistant', 'assistant@example.com' ),
	SECOND => array( 'administrator', '', 'Second assistant', 'second@example.com' ),
) );
foreach ( array( PV, SECOND ) as $u ) {
	$GLOBALS['zdz_test_user_meta'][ $u ]['zdz_privacy_view'] = '1';
}
/** Every event of the app's that tells other apps about an estimate. */
$told = array( 'zest_estimate_saved', 'zest_estimate_created', 'zest_estimate_accepted', 'zest_estimate_sent', 'zest_estimate_approved', 'zest_estimate_billing_saved', 'zdz_estimate_created', 'zdz_estimate_accepted' );

const SAID = "Estimate for Alex at 12 Example Street in Springfield, zip 00001. Two widgets 12 by 24 at 100 each.\nCall him at 555-0199 or write to alex@example.net. See https://example.net/x";
/** What the Ai makes of it. $over is laid over the customer; $lines, when given, are the lines. */
function read_as( array $over = array(), ?array $lines = null, string $notes = 'Leave it by the gate.' ): void {
	ZDZ_Core_LLM::$answer = array(
		'customer'   => $over + array( 'name' => 'Alex', 'email' => 'alex@example.net', 'phone' => '555-0199', 'street' => '12 Example St', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '00001' ),
		'line_items' => $lines ?? array( array( 'description' => 'Widget for the office', 'sub_description' => "12 x 24\nBlue, call 555-0199", 'quantity' => 2, 'unit_price' => 100, 'item_id' => 'widget' ) ),
		'notes'      => $notes,
	);
}
function switches( string $look, string $tests ): void {
	update_option( 'zest_privacy_view_mode', $look );
	update_option( 'zest_privacy_view_tests', $tests );
}
function press_key(): string { static $n = 0; return 'press' . str_pad( (string) ++$n, 12, '0', STR_PAD_LEFT ); }
/** The worker's request, as the site makes it to itself: nobody signed in. Runs every one asked for since the last time. */
function worker(): array {
	$out = array();
	foreach ( est_site_calls() as $i => $c ) {
		if ( 'zest_run_loopback' === ( $c['args']['body']['action'] ?? '' ) && empty( $GLOBALS['est_site']['calls'][ $i ]['ran'] ) ) {
			$GLOBALS['est_site']['calls'][ $i ]['ran'] = true;
			$who = get_current_user_id();
			as_user( 0 );
			$out[] = est_site_post( 'zest_run_loopback', array( 'nonce' => null ) + $c['args']['body'] );
			as_user( $who );
		}
	}
	return $out;
}
/** A dictation read: its job id. */
function reading( string $said = SAID ): string {
	as_user( PV );
	$r = est_site_post( 'zest_pv_parse', array( 'text' => $said, 'client_key' => press_key() ) );
	worker();
	return (string) ( $r->data['job_id'] ?? '' );
}
/** A test estimate made: its row id. The day's count is not in the way. */
function made( array $over = array(), string $said = SAID ): int {
	global $wpdb;
	$wpdb->query( "DELETE FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_%'" );
	read_as( $over );
	$r = est_site_post( 'zest_pv_create', array( 'job_id' => reading( $said ) ) );
	return (int) ( $r->data['estimate_id'] ?? 0 );
}
function row( int $id ): array { global $wpdb; return (array) $wpdb->get_row( "SELECT * FROM wp_zest_estimates WHERE id = {$id}", ARRAY_A ); }
function a_real_one( array $over = array() ): int {
	global $wpdb;
	$wpdb->insert( 'wp_zest_estimates', $over + array( 'customer_name' => 'Jordan Example', 'salesperson' => 'AA', 'billing_doc_num' => '1001', 'billing_doc_id' => '501', 'items_json' => '[{"description":"Widget","unit_price":100,"quantity":1}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'item_count' => 1, 'created_by' => ALEX ) );
	return (int) $wpdb->insert_id;
}
function said_no( Est_Site_Reply $r, string $key, int $status, string $m ): void {
	ok( false === $r->ok && array( 'code' => 'zest_pv_test', 'message' => ZEST_PV_Test::words( $key ) ) === $r->data && $status === $r->status, $m, array( $r->ok, $r->data, $r->status ) );
}
$ACTIONS = array( 'zest_pv_parse' => array( 'text' => 'x', 'client_key' => 'x' ), 'zest_pv_status' => array( 'job_id' => '1' ), 'zest_pv_create' => array( 'job_id' => '1' ), 'zest_pv_send' => array( 'estimate_id' => '1' ), 'zest_pv_remove' => array( 'estimate_id' => '1' ) );
$platform_no = array( 'code' => 'zdz_privacy_view', 'message' => 'Not available in Privacy View.' );

echo "== who may ask\n";
update_option( 'zdz_privacy_view_dm_to', ROBIN );
foreach ( array( array( 'off', 'off' ), array( 'look', 'off' ), array( 'off', 'on' ), array( 'look', 'ON' ), array( 'look', 1 ) ) as $s ) {
	update_option( 'zest_privacy_view_mode', $s[0] );
	update_option( 'zest_privacy_view_tests', $s[1] );
	as_user( PV );
	$got = array();
	foreach ( $ACTIONS as $a => $f ) { $r = est_site_post( $a, $f ); $got[] = $platform_no === $r->data && 403 === $r->status; }
	ok( ! in_array( false, $got, true ), 'closed: ' . json_encode( $s ), $got );
	$keys = ZEST_Privacy_View::ajax_keys( array() );
	same( 'look' === $s[0] ? array_keys( ZEST_Privacy_View::READS ) : array(), array_keys( $keys ), '  and the platform is told of the four reads at most' );
}
switches( 'look', 'on' );
same( array_merge( array_keys( ZEST_Privacy_View::READS ), array_keys( $ACTIONS ) ), array_keys( ZEST_Privacy_View::ajax_keys( array() ) ), 'open: the platform is told of five more' );
foreach ( $ACTIONS as $a => $f ) { same( array_keys( $f ), ZEST_Privacy_View::ajax_keys( array() )[ $a ], "  {$a} with its own fields" ); }
$nine = array_merge( array_keys( ZEST_Privacy_View::READS ), array_keys( $ACTIONS ) );
same( array( array_merge( array( 'x' ), $nine ), array_merge( array( 'x' ), $nine ), array( 'x', 'estimate-creator' ), array( 'x', 'estimate-creator' ) ), array_map( static function ( $f ) { return apply_filters( 'zdz_privacy_view_' . $f, array( 'x' ) ); }, array( 'allowed_ajax', 'net_actions', 'allowed_apps', 'app_only' ) ), '  every one of their replies goes to the second reader, and the chat\'s estimate verbs stay closed' );
as_user( PV );
$html = ZEST_Privacy_View::render_widget( PV );
ok( 1 === preg_match( '#<p class="zest-w-pv-note" role="note" data-zest-pv-note hidden></p>\s*<section class="zest-pvt" id="zest-pvt" hidden></section>#', $html ) && in_array( 'zest-privacy-view', $GLOBALS['est_site']['scripts'], true ) && array() === array_intersect( array( 'zest-dashboard', 'zest-book' ), $GLOBALS['est_site']['scripts'] ), '  the page brings the panel as empty holders, and none of the editor\'s scripts', $html );
switches( 'look', 'off' );
ok( false === strpos( ZEST_Privacy_View::render_widget( PV ), 'zest-pvt' ) && ! in_array( 'zest_pv_parse', apply_filters( 'zdz_privacy_view_net_actions', array() ), true ) && array() === apply_filters( 'zdz_privacy_view_app_phrases', array() ), '  switched off: no holder, no request, no phrase' );
switches( 'look', 'on' );
same( $ACTIONS ? array( 'zest_pv_accept' ) : 0, array_values( array_diff( array( 'zest_pv_accept' ), ZEST_Privacy_View::allowed_ajax( array() ) ) ), '  the administrator\'s own is not the account\'s' );
$r = est_site_post( 'zest_pv_accept', array( 'estimate_id' => '1' ) );
ok( $platform_no === $r->data && 403 === $r->status, '  and is refused to it' );
foreach ( array( ALEX, CASEY, ROBIN, MORGAN, RILEY ) as $who ) {
	as_user( $who );
	$got = array();
	foreach ( array( 'zest_pv_parse', 'zest_pv_status', 'zest_pv_create', 'zest_pv_send' ) as $a ) { $r = est_site_post( $a, $ACTIONS[ $a ] ); $got[] = false === $r->ok && 403 === $r->status; }
	ok( ! in_array( false, $got, true ), "only for an account in Privacy View (user {$who})", $got );
}
as_user( 0 );
$got = array();
foreach ( $ACTIONS as $a => $f ) { $r = est_site_post( $a, $f ); $got[] = $r->ok; }
ok( ! array_filter( $got ), 'nobody signed in: nothing answers', $got );
as_user( PV );
foreach ( $ACTIONS as $a => $f ) {
	$bad = array( est_site_post( $a, array( 'nonce' => 'x' ) + $f ), est_site_post( $a, $f + array( 'user_id' => '66' ) ), est_site_post( $a, $f, array( 'customer_email' => 'x' ) ) );
	$_FILES = array( 'photo' => array() );
	$bad[]  = est_site_post( $a, $f );
	ok( ! array_filter( $bad, static function ( $r ) { return false !== $r->ok || 403 !== $r->status; } ), "{$a}: no nonce, a field that is not its own (in the body, in the address), a file: refused" );
	ok( array( $platform_no, $platform_no, $platform_no ) === array( $bad[1]->data, $bad[2]->data, $bad[3]->data ), '  the odd ones before the app does anything' );
}
same( 0, (int) $db->get_var( 'SELECT COUNT(*) FROM wp_zest_parse_jobs' ), 'and nothing was read' );

echo "== the dictation\n";
read_as();
said_no( est_site_post( 'zest_pv_parse', array( 'text' => "  \n ", 'client_key' => '' ) ), 'empty', 400, 'nothing written' );
said_no( est_site_post( 'zest_pv_parse', array( 'text' => str_repeat( 'é', 6001 ), 'client_key' => '' ) ), 'long', 400, 'too much written' );
foreach ( array( 'Customer·AB12C', '⟦name⟧', 'for [name]', '[STREET] 12' ) as $t ) {
	said_no( est_site_post( 'zest_pv_parse', array( 'text' => 'Estimate ' . $t, 'client_key' => '' ) ), 'code', 400, "a code in it: {$t}" );
}
said_no( est_site_post( 'zest_pv_parse', array( 'text' => array( 'x' ), 'client_key' => '' ) ), 'refused', 400, 'words that are no words' );
same( array( 0, array() ), array( (int) $db->get_var( 'SELECT COUNT(*) FROM wp_zest_parse_jobs' ), est_site_calls() ), 'none of these is kept, read or counted' );

$key = press_key();
$r   = est_site_post( 'zest_pv_parse', array( 'text' => SAID, 'client_key' => $key ) );
$job = (string) $r->data['job_id'];
ok( true === $r->ok && array( 'job_id' => $job, 'status' => 'queued' ) === $r->data, 'queued', $r->data );
$again = est_site_post( 'zest_pv_parse', array( 'text' => SAID, 'client_key' => $key ) );
same( array( $r->data, 1, 1 ), array( $again->data, (int) $db->get_var( 'SELECT COUNT(*) FROM wp_zest_parse_jobs' ), (int) $db->get_var( "SELECT option_value FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_parse%'" ) ), 'the same press sent again is the same reading, counted once' );
same( array( array(), 1 ), array( est_site_calls()[0]['args']['cookies'], count( est_site_calls() ) ), 'its worker is called once, without the visitor\'s cookies' );
same( array( 'status' => 'queued' ), est_site_post( 'zest_pv_status', array( 'job_id' => $job ) )->data, 'waiting' );
$r = est_site_post( 'zest_run_loopback', array( 'nonce' => null ) + est_site_calls()[0]['args']['body'] );
ok( 403 === $r->status && ! ZDZ_Core_LLM::$asked, 'the account itself cannot run it', array( $r->ok, $r->data, $r->status ) );
as_user( 0 );
$r = est_site_post( 'zest_run_loopback', array( 'nonce' => null, 'sig' => str_repeat( '0', 32 ) ) + est_site_calls()[0]['args']['body'] );
ok( 403 === $r->status && ! ZDZ_Core_LLM::$asked, 'nor anybody without its pass' );
as_user( PV );
worker();
same( array( 0, SAID ), array( ZDZ_Core_LLM::$asked[0]['session'], ZDZ_Core_LLM::$asked[0]['said'] ), 'read as nobody signed in, from the words as they were dictated' );
$r = est_site_post( 'zest_pv_status', array( 'job_id' => $job ) );
same( array( 'status' => 'done', 'review' => array( 'name' => 'Test Customer Alex', 'street' => ZDZ_Privacy_View::street( '12 Example St' ), 'lines' => array( array( 'qty' => 2, 'product' => 'Example Widget', 'size' => '12 x 24', 'priced' => true ) ), 'words_left_out' => 3 ) ), $r->data, 'what comes back: the test customer, the street as a code, the product by the business\'s own name, the size, no amount, how many lines of words are left out' );
ok( ! preg_match( '/Example St|Springfield|00001|0199|example\.net|gate|office|Blue|100/', json_encode( $r->data ) ), 'and nothing else of what was dictated', $r->data );
$phrases = apply_filters( 'zdz_privacy_view_app_phrases', array() );
ok( in_array( 'Example Widget', $phrases, true ) && ! in_array( 'Example Gadget', $phrases, true ), 'the platform is told the products named in this reply', $phrases );

$called = array( ZEST_PV_Test::product( array( 'description' => 'the blue widget for Morgan' ) ), ZEST_PV_Test::product( array( 'description' => 'something for Morgan' ) ), ZEST_PV_Test::product( array() ) );
ZDZ_Item_Engine::$away = true;
$called[] = ZEST_PV_Test::product( array( 'description' => 'widget' ) );
ZDZ_Item_Engine::$away = false;
same( array( 'Example Widget', '[other item]', '[other item]', '[other item]' ), $called, 'a line is called by the business\'s own name for what it sells, else by none' );

foreach ( array( array( SECOND, 'another account in Privacy View' ), array( PV, 'the widget\'s own question', 'zest_job_status' ) ) as $x ) {
	as_user( $x[0] );
	$r = est_site_post( $x[2] ?? 'zest_pv_status', array( ( isset( $x[2] ) ? 'job' : 'job_id' ) => $job ) );
	ok( ! isset( $r->data['review'] ) && ! isset( $r->data['result'] ), "not told to {$x[1]}", $r->data );
}
$_REQUEST = $_POST = array( 'nonce' => 'nonce-' . ZEST_NONCE, 'job' => $job );
try { as_user( PV ); ZEST_Background::ajax_status(); } catch ( Est_Site_Reply $r ) { same( array( 'message' => 'Job not found.' ), $r->data, '  nor would it be, were that question ever open to the account' ); }
$_REQUEST = $_POST = array();
same( array( 'status' => 'failed', 'message' => ZEST_PV_Test::words( 'gone' ) ), est_site_post( 'zest_pv_status', array( 'job_id' => '99' ) )->data, 'a reading that is not there' );
as_user( ALEX );
$db->insert( 'wp_zest_parse_jobs', array( 'user_id' => PV, 'status' => 'done', 'input_text' => 'x', 'context_json' => '{"user_id":70}', 'result_json' => '{"ok":true,"estimate":{}}' ) );
$plain = (string) $db->insert_id;
as_user( PV );
same( ZEST_PV_Test::words( 'gone' ), est_site_post( 'zest_pv_status', array( 'job_id' => $plain ) )->data['message'], 'an ordinary reading is no test\'s' );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $plain ) ), 'gone', 400, '  and makes none' );
foreach ( array( '0', '-1', '1 ', '1e3', '0x1', "1'", '99999999999999999999' ) as $bad ) {
	$bad_ids[] = est_site_post( 'zest_pv_create', array( 'job_id' => $bad ) )->data['message'];
}
same( array( ZEST_PV_Test::words( 'gone' ) ), array_values( array_unique( $bad_ids ) ), 'an id is digits' );

echo "== a site whose worker never comes, or comes back with nothing\n";
$age = static function ( string $id, int $s ) use ( $db ) {
	$c = json_decode( $db->get_var( "SELECT context_json FROM wp_zest_parse_jobs WHERE id = {$id}" ), true );
	$db->update( 'wp_zest_parse_jobs', array( 'context_json' => json_encode( array( '_pv_at' => $c['_pv_at'] - $s ) + $c ) ), array( 'id' => (int) $id ) );
};
read_as( array( 'name' => 'NAME_1' ) );
$late = (string) est_site_post( 'zest_pv_parse', array( 'text' => 'Estimate for Morgan, 12 Example Street, two widgets at 100', 'client_key' => press_key() ) )->data['job_id'];
$n    = count( ZDZ_Core_LLM::$asked );
same( 'queued', est_site_post( 'zest_pv_status', array( 'job_id' => $late ) )->data['status'], 'at first the question waits for it' );
$age( $late, 11 );
$r = est_site_post( 'zest_pv_status', array( 'job_id' => $late ) );
same( array( 'done', 'Test Customer Morgan', PV, $n + 1 ), array( $r->data['status'], $r->data['review']['name'] ?? '', end( ZDZ_Core_LLM::$asked )['session'], count( ZDZ_Core_LLM::$asked ) ), 'then does the work itself, the names whole for what is kept' );
worker();
same( $n + 1, count( ZDZ_Core_LLM::$asked ), 'a worker that comes after all reads nothing twice' );
ZDZ_Core_LLM::$answer = 'fails';
$lost = (string) est_site_post( 'zest_pv_parse', array( 'text' => SAID, 'client_key' => press_key() ) )->data['job_id'];
worker();
$n = count( ZDZ_Core_LLM::$asked );
$r = est_site_post( 'zest_pv_status', array( 'job_id' => $lost ) );
same( array( array( 'status' => 'failed', 'message' => ZEST_PV_Test::words( 'not_read' ) ), $n + 1 ), array( $r->data, count( ZDZ_Core_LLM::$asked ) ), 'a worker that failed: the question tries once, and says so in its own words' );
read_as();
same( array( 'failed', $n + 1 ), array( est_site_post( 'zest_pv_status', array( 'job_id' => $lost ) )->data['status'], count( ZDZ_Core_LLM::$asked ) ), '  once, not each time it is asked' );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $lost ) ), 'not_read', 400, '  and it makes no estimate' );
ZDZ_Core_LLM::$answer = 'fails';
$saved = (string) est_site_post( 'zest_pv_parse', array( 'text' => SAID, 'client_key' => press_key() ) )->data['job_id'];
worker();
read_as();
same( 'done', est_site_post( 'zest_pv_status', array( 'job_id' => $saved ) )->data['status'], 'where only the worker cannot reach the Ai, it is still read' );
$db->update( 'wp_zest_parse_jobs', array( 'status' => 'running' ), array( 'id' => (int) $saved ) );
set_transient( 'zest_job_' . $saved, array( 'updated_at' => time() - 10 ) );
same( 'running', est_site_post( 'zest_pv_status', array( 'job_id' => $saved ) )->data['status'], 'being read' );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $saved ) ), 'still', 400, '  so not made yet' );
set_transient( 'zest_job_' . $saved, array( 'updated_at' => time() - 241 ) );
same( 'failed', est_site_post( 'zest_pv_status', array( 'job_id' => $saved ) )->data['status'], 'a worker that died' );

echo "== the estimate\n";
$real = a_real_one();
$from = count( $GLOBALS['est_site']['fired'] );
$r    = est_site_post( 'zest_pv_create', array( 'job_id' => $job ) );
$id   = (int) ( $r->data['estimate_id'] ?? 0 );
$many = ZEST_PV_Test::items( array_fill( 0, 205, array( 'description' => 'Example Widget', 'quantity' => 1, 'unit_price' => 950000000 ) ) );
same( array( 205, 950000000.0 ), array( count( $many ), (float) $many[204]['unit_price'] ), 'every line of a long one is kept, and a price where a unit of money is small' );
$row  = row( $id );
$num  = 'TEST-' . gmdate( 'ymd' ) . '-' . $job;
same( array( 'estimate_id' => $id, 'number' => ZDZ_Privacy_View::doc( 'estimate', $num ), 'review' => array( 'name' => 'Test Customer Alex', 'street' => ZDZ_Privacy_View::street( '12 Example St' ), 'lines' => array( array( 'qty' => 2, 'product' => 'Example Widget', 'size' => '12 x 24', 'priced' => true ) ), 'words_left_out' => 4 ) ), $r->data, 'made, and shown as before (its notes now say first what it is)' );
$want = array( 'customer_name' => 'Test Customer Alex', 'customer_email' => 'robin@example.com', 'customer_phone' => '555-0100', 'customer_street' => '12 Example St', 'customer_city' => 'Springfield', 'customer_state' => 'NY', 'customer_zip' => '00001',
	'billing_doc_num' => $num, 'billing_doc_id' => '', 'billing_cust_id' => '', 'crm_lead_id' => '', 'crm_contact_id' => '', 'status' => 'created', 'doc_type' => 'estimate', 'doc_number' => '', 'seal_hold' => '', 'image_url' => '', 'salesperson' => 'PV' );
same( $want, array_intersect_key( array_merge( $want, $row ), $want ), 'for the test mark, a number kept for fiction and the administrator\'s own email' );
same( array( PV, PV, null, null, null ), array( (int) $row['pv_test'], (int) $row['created_by'], $row['pv_removed_at'], $row['sent_at'], $row['accepted_at'] ), 'marked as the account\'s in the row that makes it' );
ok( 0 === strpos( $row['notes'], 'TEST estimate made by a Privacy View account; not a customer.' ), 'its notes say first what it is', $row['notes'] );
$all = json_encode( $row, JSON_UNESCAPED_SLASHES );
ok( ! preg_match( '/0199|example\.net|https?:/', $all ), 'nothing in it can be called, written to or followed', $row );
same( array(), $GLOBALS['est_site']['outside'], 'neither the billing system nor the CRM, both connected, was asked anything' );
same( array(), array_values( array_intersect( $told, est_site_fired( $from ) ) ), 'and no other app was told' );
$j = $db->get_row( "SELECT status, input_text, result_json FROM wp_zest_parse_jobs WHERE id = {$job}", ARRAY_A );
same( array( 'status' => 'used', 'input_text' => '', 'result_json' => '' ), $j, 'the reading is used up, its words gone' );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $job ) ), 'made', 400, 'it makes no second one' );
$db->update( 'wp_zest_parse_jobs', array( 'status' => 'done', 'input_text' => SAID, 'result_json' => json_encode( array( 'estimate' => array( 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => 5 ) ) ) ) ) ), array( 'id' => (int) $job ) );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $job ) ), 'made', 400, '  whatever became of the answer that said so' );
same( 1, (int) $db->get_var( 'SELECT COUNT(*) FROM wp_zest_estimates WHERE pv_test > 0' ), '  one estimate' );
as_user( SECOND );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $saved ) ), 'gone', 400, 'nor for another account' );
as_user( PV );

$tries = array(
	array( 'the street that was read is not the one that was dictated', array( 'street' => '14 Example St' ), null, 'address' ),
	array( 'nor is its name', array( 'street' => '12 Sample St' ), null, 'address' ),
	array( 'a line has no price', array(), array( array( 'description' => 'Widget', 'unit_price' => 100 ), array( 'description' => 'Something', 'unit_price' => 0 ) ), 'all_priced' ),
	array( 'no line has one', array(), array( array( 'description' => 'Something', 'unit_price' => 0 ) ), 'priced' ),
	array( 'nothing was read', array(), array(), 'priced' ),
	array( 'a code came back in the name', array( 'name' => 'Customer·AB12C' ), null, 'code' ),
	array( 'or in a line', array(), array( array( 'description' => 'Widget for [name]', 'unit_price' => 100 ) ), 'code' ),
);
foreach ( $tries as $t ) {
	read_as( $t[1], $t[2] );
	$j = reading();
	said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $j ) ), $t[3], 400, 'not made: ' . $t[0] );
}
$db->held = array( 'zest_pv_job_' . $j );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $j ) ), 'making', 400, 'two presses at once: one waits' );
$db->held = array();
read_as();
$db->query( "DELETE FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_%'" );
$j = reading();
foreach ( array( 0, MORGAN + 900, ALEX, SECOND ) as $dm ) {
	update_option( 'zdz_privacy_view_dm_to', $dm );
	$got_dm[] = est_site_post( 'zest_pv_create', array( 'job_id' => $j ) )->data['message'];
}
same( array( ZEST_PV_Test::words( 'no_admin' ) ), array_values( array_unique( $got_dm ) ), 'with no administrator who may be written to there is no test estimate' );
update_option( 'zdz_privacy_view_dm_to', ROBIN );
$db->fail = static function ( $sql ) { return 0 === strpos( $sql, 'INSERT INTO wp_zest_estimates' ); };
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $j ) ), 'not_made', 400, 'a row that could not be kept' );
$db->fail = null;
same( '0', $db->get_var( "SELECT option_value FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_create%'" ), '  is not counted' );
$r = est_site_post( 'zest_pv_create', array( 'job_id' => $j ) );
ok( true === $r->ok && $r->data['estimate_id'] > $id, '  and the same reading may still make one' );
$other = (int) $r->data['estimate_id'];

foreach ( array( array( 'AA', 'PV', '' ), array( 'PV', 'PV', 'PV' ) ) as $t ) {   // the account's short code: another person's too, then its own alone
	$GLOBALS['zdz_test_user_meta'][ ALEX ]['zdz_user_initials'] = 'AA' === $t[0] ? 'PV' : 'AA';
	ZEST_Salesperson::flush();
	$by[] = row( made( array(), SAID ) )['salesperson'];
}
same( array( '', 'PV' ), $by, 'a code that is somebody else\'s too is not put on it' );
$db->query( "DELETE FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_%'" );
read_as( array(), array( array( 'description' => 'Location: 12 Example Street (AA)', 'unit_price' => 0 ), array( 'description' => 'Widget', 'unit_price' => 10 ) ), "Submitted by: AA\nBring a ladder" );
$r    = est_site_post( 'zest_pv_create', array( 'job_id' => reading() ) );
$held = row( (int) ( $r->data['estimate_id'] ?? 0 ) );
ok( true === $r->ok && ! preg_match( '/\bAA\b/', $held['items_json'] . $held['notes'] ) && false !== strpos( $held['notes'], 'Bring a ladder' ), 'nor does it name a salesperson the reading named', array( $r->data, $held['items_json'] ?? '', $held['notes'] ?? '' ) );
$db->query( 'UPDATE wp_zest_estimates SET pv_removed_at = NOW() WHERE pv_test > 0 AND id > ' . $other );

echo "== a day's count\n";
$db->query( "DELETE FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_%'" );
$db->insert( 'wp_options', array( 'option_name' => 'zest_pv_n_parse_' . PV . '_20200101', 'option_value' => '15' ) );
for ( $i = 0; $i < 15; $i++ ) { $day[] = est_site_post( 'zest_pv_parse', array( 'text' => 'x', 'client_key' => press_key() ) )->ok; }
same( array( true ), array_values( array_unique( $day ) ), 'fifteen readings' );
said_no( est_site_post( 'zest_pv_parse', array( 'text' => 'x', 'client_key' => press_key() ) ), 'day_full', 429, 'and no more today' );
same( array( 'zest_pv_n_parse_' . PV . '_' . gmdate( 'Ymd' ) ), $db->get_col( "SELECT option_name FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_%'" ), 'another day\'s count is cleared' );
as_user( SECOND );
ok( true === est_site_post( 'zest_pv_parse', array( 'text' => 'x', 'client_key' => press_key() ) )->ok, 'each account has its own' );
as_user( PV );
$db->fail = static function ( $sql ) { return false !== strpos( $sql, 'wp_options' ); };
said_no( est_site_post( 'zest_pv_parse', array( 'text' => 'x', 'client_key' => press_key() ) ), 'uncounted', 400, 'what cannot be counted is not done' );
$db->fail = null;

echo "== who sees it\n";
$ids  = static function ( int $who, string $key ): array {
	as_user( $who );
	$r = est_site_post( 'zest_list_open' );
	return array_map( static function ( $x ) { return $x['id']; }, (array) ( $r->data[ $key ] ?? array() ) );
};
foreach ( array( PV => array( $other, $id ), ROBIN => array( $other, $id ), SECOND => array(), MORGAN => array(), CASEY => array(), ALEX => array() ) as $who => $tests ) {
	same( array( array( $real ), $tests ), array( $ids( $who, 'rows' ), $ids( $who, 'tests' ) ), "user {$who}: the open list has the real one, and " . count( $tests ) . ' of the tests beside it' );
}
as_user( PV );
$mine = est_site_post( 'zest_list_open' )->data['tests'][1];
same( array( ZDZ_Privacy_View::customer( 'Test Customer Alex' ), ZDZ_Privacy_View::doc( 'estimate', $num ), 'Not sent', false, false, true ), array( $mine['customer'], $mine['number'], $mine['state'], $mine['sent'], $mine['accepted'], $mine['test'] ), 'the account\'s own list has codes, as every row it is sent' );
as_user( ROBIN );
$his = est_site_post( 'zest_list_open' )->data['tests'][1];
same( array( 'Test Customer Alex', $num ), array( $his['customer'], $his['number'] ), 'its administrator\'s has the words' );
foreach ( array( 0, RILEY ) as $who ) { same( array(), ZEST_PV_Test::rows( $who ), "nobody's list for user {$who}" ); }
foreach ( array( PV => true, ROBIN => true, SECOND => false, MORGAN => false, CASEY => false, ALEX => false, RILEY => false, 0 => false ) as $who => $may ) {
	same( $may, ZEST_Privacy_View::sees_row( $row, $who ) && ZEST_Access::may_open( $row, $who ), "opens for user {$who}: " . ( $may ? 'yes' : 'no' ) );
}
as_user( PV );
$r = est_site_post( 'zest_pv_estimate', array( 'id' => (string) $id ) );
ok( true === $r->ok && 'Test Customer Alex' === $r->data['estimate']['review']['name'] && true === $r->data['estimate']['test'] && null === $r->data['estimate']['followup'], 'the account looks at it', $r->data );
ok( ! isset( est_site_post( 'zest_pv_estimate', array( 'id' => (string) $real ) )->data['estimate']['review'] ), 'a real one shows as it always did' );
as_user( SECOND );
same( array( 'message' => 'Estimate not found.' ), est_site_post( 'zest_pv_estimate', array( 'id' => (string) $id ) )->data, 'another account: not there' );
update_option( 'zdz_privacy_view_dm_to', MORGAN );
same( array( array(), array( $other, $id ) ), array( $ids( ROBIN, 'tests' ), $ids( MORGAN, 'tests' ) ), 'the administrator is asked for each time: another one chosen sees them instead' );
update_option( 'zdz_privacy_view_dm_to', ROBIN );

echo "== every other request of the app, with its id and its number\n";
$had   = row( $id );
$from  = array( count( $GLOBALS['est_site']['fired'] ), count( est_site_mail() ) );
$names = array();
foreach ( array_keys( $GLOBALS['est_site']['hooks'] ) as $h ) {
	if ( preg_match( '/^wp_ajax_(zest_(?!pv_|run_loopback|create$|lead_to_stub$|sync_now$)\w+)$/', $h, $m ) ) { $names[] = $m[1]; }   // (two make an estimate and take none; sync_now asks the billing system about every estimate it has)
}
ok( count( $names ) > 45, 'there are ' . count( $names ) . ' of them' );
$fields = array( 'id' => (string) $id, 'estimate_id' => (string) $id, 'row_id' => (string) $id, 'doc_id' => (string) $id, 'job' => $job, 'number' => $num, 'estimate_number' => $num, 'q' => 'Test Customer', 'query' => 'Test Customer', 'name' => 'Test Customer', 'lname' => 'Customer', 'fname' => 'Test', 'ref' => $num, 'kind' => 'estimate',
	'instruction' => 'add a widget', 'email' => 'jordan@example.com', 'step' => 'apply', 'answer' => 'tried', 'channel' => 'call', 'note' => 'x', 'to' => (string) ALEX, 'expect' => '0', 'confirm' => '1', 'token' => 'x' );
$none     = array( 'id' => '999999', 'estimate_id' => '999999', 'row_id' => '999999', 'doc_id' => '999999', 'number' => 'TEST-990101-9999', 'estimate_number' => 'TEST-990101-9999', 'ref' => 'TEST-990101-9999', 'q' => 'Nobody Known', 'query' => 'Nobody Known', 'name' => 'Nobody Known', 'lname' => 'Known', 'fname' => 'Nobody' ) + $fields;
$db->log  = array();
foreach ( array( ROBIN, MORGAN, CASEY, ALEX ) as $who ) {
	$leaks = array(); $tells = array();
	foreach ( $names as $a ) {
		as_user( $who );
		$r    = est_site_post( $a, $fields );
		$data = $r->data;
		if ( ROBIN === $who && is_array( $data ) ) {   // what is meant for the account's administrator alone
			unset( $data['tests'] );
			$data = 'pv_test' === ( $data['code'] ?? '' ) || ( 'zest_fu_history' === $a && array( 'number' => $num, 'rows' => array() ) === $data ) ? null : $data;
		}
		if ( preg_match( '/Test Customer Alex|TEST-\d/', (string) json_encode( $data ) ) ) { $leaks[ $a ] = $data; }
		if ( ROBIN === $who || in_array( $a, array( 'zest_enqueue_parse' ), true ) ) { continue; }
		$q = est_site_post( $a, $none );   // the same asked about an estimate that never was
		if ( array( $r->ok, $r->status, str_replace( array( $num, 'Test Customer' ), array( 'TEST-990101-9999', 'Nobody Known' ), (string) json_encode( $r->data ) ) ) !== array( $q->ok, $q->status, (string) json_encode( $q->data ) ) ) { $tells[ $a ] = array( $r->data, $q->data ); }
	}
	ok( ! $leaks, "none says anything of it to user {$who}", $leaks );
	ok( ! $tells, '  nor that there is one: the answer is that of an estimate that never was', $tells );
}
$loose = array_filter( $db->log, static function ( $q ) {
	return preg_match( '/(?:FROM|JOIN)\s+`?wp_zest_estimates\b/', $q ) && ! preg_match( "/pv_test|WHERE id = \d+|WHERE id IN \(|billing_doc_id (?:=|IN|<>)|SHOW /", $q );
} );
ok( ! $loose, 'every list, count and look-up among them leaves tests out by its own statement', array_values( array_unique( $loose ) ) );
same( array( $had, count( est_site_mail() ), array() ), array( row( $id ), $from[1], $GLOBALS['est_site']['outside'] ), 'none changed it, emailed it or asked another system about it' );
same( 0, (int) $db->get_var( "SELECT COUNT(*) FROM wp_zest_followups WHERE estimate_id = {$id}" ), 'none began a follow-up' );
same( array( false, 'pv_test', false, 'pv_test', false ), array( ( $x = ZEST_Approve::approve( $had, ROBIN ) )['ok'], $x['code'], ( $y = ZEST_Approve::send( $had, ROBIN ) )['ok'], $y['code'], ZEST_Followup_Ajax::may_send( ROBIN, $had ) ), 'approving, sending and asking for a follow-up refuse it themselves' );
as_user( ROBIN );
$r = est_site_post( 'zest_line_edits_load', array( 'id' => (string) $id ) );
same( array( 403, 'pv_test', array( 'id' => $id, 'number' => $num, 'customer' => 'Test Customer Alex', 'state' => 'Not sent', 'paper' => 'https://app.example.com/?zest_doc=' . $id, 'may_accept' => true, 'may_remove' => true ) ), array( $r->status, $r->data['code'] ?? '', $r->data['test'] ?? null ), 'its administrator opens it: what it is, its paper, and the two things they may do' );
foreach ( array( MORGAN, CASEY, ALEX ) as $who ) { as_user( $who ); same( 404, est_site_post( 'zest_line_edits_load', array( 'id' => (string) $id ) )->status, "for user {$who} it is not there" ); }

echo "== counts, look-ups and other apps\n";
as_user( ALEX );
$real2 = a_real_one( array( 'billing_doc_num' => '', 'billing_doc_id' => '' ) );
$next  = new ReflectionMethod( 'ZEST_Dashboard', 'local_number' );
$next->setAccessible( true );
$local = (string) $next->invoke( null, $real2 );
same( 1, preg_match( '/(\d+)\D*$/', $local, $m ), 'a number of the app\'s own' );
same( (int) $db->get_var( 'SELECT COUNT(*) FROM wp_zest_estimates WHERE pv_test = 0' ), (int) $m[1], '  runs on as if the tests were not there: ' . $local );
same( array( null, null ), array( ZEST_Access::row_by_number( $num ), ZEST_Access::row_by_number( '#' . $num ) ), 'no estimate has its number' );
list( $own, $args ) = ZEST_Salesperson::mine_sql( PV );
same( array(), $db->get_col( $db->prepare( "SELECT id FROM wp_zest_estimates WHERE {$own}", $args ) ), 'nor is it among anybody\'s own estimates, its maker\'s included' );
same( array(), ZEST_DB::active_dates( array(), PV ), 'it is no day\'s work' );
foreach ( array( ROBIN, CASEY ) as $who ) {
	same( array( array(), 0 ), ZEST_ZANA_Bridge::documents_for( 'Test Customer', $who, true, true ), "the chat finds none by the customer (user {$who}), nor that there is one" );
}
$had   = row( $id );
$verbs = array_diff_key( apply_filters( 'zdz_register_capabilities', array() ), array( 'estimate.create' => 1, 'estimate.stub' => 1 ) );   // (those two make one, and take none)
foreach ( array( PV, ROBIN, MORGAN, ALEX, 0 ) as $who ) {
	as_user( $who );
	$leaks = array();
	foreach ( $verbs as $v => $c ) {
		foreach ( array( $num, '#' . $num, 'estimate:' . $id ) as $n ) {
			$args = array( 'estimate_number' => $n, 'number' => $n, 'ref' => $n, 'instruction' => 'add a widget', 'email' => 'jordan@example.com', 'user_id' => $who, 'confirmed' => true, 'confirm' => true );
			foreach ( array( $args, array( 'customer' => 'Test Customer' ) + $args ) as $a ) {
				$got = (string) json_encode( call_user_func( $c['callback'] ?? $c['callable'], $a ) );
				if ( preg_match( '/Test Customer Alex|Example St|robin@|555-0100|"documents":\[\{/', $got ) ) { $leaks[ $v ] = $got; }
			}
		}
	}
	ok( count( $verbs ) > 4 && ! $leaks, 'the chat\'s ' . count( $verbs ) . " verbs on its number and its customer's name say nothing of it to user {$who}", $leaks );
}
same( array( $had, array() ), array( row( $id ), $GLOBALS['est_site']['outside'] ), '  and none changes or sends it' );
$bridge = new ReflectionMethod( 'ZEST_ZANA_Bridge', 'own_row' );
$bridge->setAccessible( true );
$got = $bridge->invoke( null, $num, ROBIN );
ok( is_array( $got ) && false === strpos( json_encode( $got ), 'Test Customer' ), '  asked for by number, it says one thing of any number like it', $got );
same( json_encode( $got ), json_encode( $bridge->invoke( null, 'TEST-990101-9999', ROBIN ) ), '  whether or not there is such an estimate' );
same( array( null, 0 ), array( ZEST_Follow_Clock::for_rows( array( $row ) )[ $id ] ?? null, count( array_intersect( array( $id, $other ), ZEST_Follow_Clock::due_ids() ) ) ), 'no follow-up clock runs for it' );
$db->query( "UPDATE wp_zest_estimates SET sent_at = '2020-01-01 00:00:00', status = 'sent' WHERE id = {$other}" );
ZEST_Follow_Clock::forget_due();
same( array(), array_values( array_intersect( array( $id, $other ), ZEST_Follow_Clock::due_ids() ) ), '  nor when it was sent long ago' );
foreach ( array( PV, ROBIN, CASEY ) as $who ) {
	as_user( $who );
	$lines = apply_filters( 'zdz_estimate_followups', array(), array( $id, $other ), $who, array() );
	same( array(), array_intersect_key( (array) $lines, array( $id => 1, $other => 1 ) ), "  other apps are told of no follow-up on it (user {$who})" );
}
$db->query( "UPDATE wp_zest_estimates SET sent_at = NULL, status = 'created' WHERE id = {$other}" );
/* The company's data file, which every administrator can make, and the page that offers it. */
function get_post_types( ...$a ) { return array(); }
function get_taxonomies( ...$a ) { return array(); }
function get_posts( ...$a ) { return array(); }
function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
function wp_get_upload_dir() { return array( 'basedir' => sys_get_temp_dir(), 'baseurl' => 'https://app.example.com/wp-content/uploads' ); }
$db->query( 'CREATE TABLE wp_posts ( ID INTEGER, post_type TEXT, post_status TEXT )' );
$db->query( 'CREATE TABLE wp_users ( ID INTEGER )' );
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-portability.php';
$file   = static function () {
	$get  = new ReflectionMethod( 'ZDZ_Data_Portability', 'collect_tables' );
	$get->setAccessible( true );
	$left = array();
	return array( $get->invokeArgs( null, array( &$left ) ), $left );
};
$reals  = array_map( 'intval', $db->get_col( 'SELECT id FROM wp_zest_estimates WHERE pv_test = 0' ) );
$tested = array_map( 'intval', $db->get_col( 'SELECT id FROM wp_zest_estimates WHERE pv_test > 0' ) );
list( $tables, $left ) = $file();
same( $reals, array_map( 'intval', array_column( $tables['zest_estimates'], 'id' ) ), 'the company\'s data file holds every real estimate and no other' );
ok( ! preg_match( '/Test Customer|Example St|TEST-\d|robin@/', (string) json_encode( $tables ) ) && ! isset( $tables['zest_parse_jobs'] ), '  nor a word of one in any table it carries', array_keys( $tables ) );
ok( in_array( 'zest_estimates (' . count( $tested ) . ' private rows)', $left, true ), '  and says that rows were kept back, not whose or what', $left );
same( count( $reals ), ZDZ_Data_Portability::manifest_counts()['tables']['zest_estimates'], '  the page that offers it counts the real ones' );
$more   = static function ( $n ) { return $n + 100; };
add_filter( 'zdz_export_table_count', $more, 99 );
same( count( $reals ) + count( $tested ), ZDZ_Data_Portability::manifest_counts()['tables']['zest_estimates'], '  and nobody can make that more than there are rows' );
remove_filter( 'zdz_export_table_count', $more, 99 );
$some   = array( array( 'id' => 1, 'pv_test' => PV ) );
same( array( $some, 7, null ), array( apply_filters( 'zdz_export_table_rows', $some, 'zest_invoices' ), apply_filters( 'zdz_export_table_count', 7, 'zest_invoices' ), apply_filters( 'zdz_export_table_rows', null, 'zest_estimates' ) ), '  another table is left alone' );
same( array( true, true, true, false ), array_map( array( 'ZDZ_Data_Portability', 'is_non_portable_option' ), array( 'zest_privacy_view_tests', 'zest_pv_n_parse_' . PV . '_20260101', 'zest_pv_job_7', 'zest_follow_rhythm' ) ), '  the switch, the day\'s counts and the locks belong to this site: no file brings them' );
/* A person's best month. */
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-personal-records.php';
$best     = static function ( int $who ) use ( $db ) {
	$db->log = array();
	ZDZ_Personal_Records::on_estimate_created( $who );
	return preg_match( "/'most_estimates_in_month', ([\d.]+)/", implode( "\n", $db->log ), $m ) ? (int) $m[1] : 0;
};
$db->fail = static function ( $sql ) { return false !== strpos( $sql, 'INTO wp_zdz_personal_records' ); };   // (MySQL's own words; what it was asked to keep is what counts)
$month    = static function ( int $who ) use ( $db ) { return (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM wp_zest_estimates WHERE pv_test = 0 AND created_by = %d AND created_at >= %s', $who, gmdate( 'Y-m-01 00:00:00' ) ) ); };
same( array( 0, $month( ALEX ) ), array( $best( PV ), $best( ALEX ) ), 'nobody\'s best month counts one, its maker\'s included' );
ok( $month( ALEX ) > 0, '  while a real one is' );
$db->fail = null;
/* The Jobs app: a Project for every estimate, but for these. */
$jobs_app = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/';
foreach ( array( 'zdz-ulid', 'zdz-flow-db', 'zdz-flow-refs', 'zdz-flow' ) as $c ) {
	require_once $jobs_app . 'flow/class-' . $c . '.php';
}
Zdz_Flow_DB::install();
add_filter( 'zdz_work_item_ref_namespaces', array( 'Zjob_Project', 'register_namespaces' ) );
add_filter( 'zdz_flow_definitions', array( 'Zjob_Project', 'register_definition' ) );
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-project.php';
same( array( $real, $real2 ), Zjob_Project::unminted_estimate_ids( 50 ), 'Jobs looks for the real estimates that have no Project yet, and never for these' );
$db->log = array();
same( array( '', array() ), array( Zjob_Project::ensure_for_estimate( $id ), array_values( preg_grep( '/^\s*(?:INSERT|UPDATE)|GET_LOCK/i', $db->log ) ) ), '  asked for one all the same, it makes none' );
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-db.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-jobs.php';
ZJOB_DB::install();
$as_job = static function ( int $of ) { return ZJOB_Jobs::create( array( 'assigned_user_id' => ALEX, 'customer_name' => 'Test Customer Alex', 'estimate_id' => $of ), ROBIN ); };
ok( 0 === $as_job( $id ) && $as_job( $real ) > 0, '  nor is it sent to anybody as a job, as a real one is' );
$db->fail = static function ( $sql ) { return false !== strpos( $sql, 'pv_test' ); };
ZEST_Privacy_View::cols_changed();
same( array( '', 0 ), array( Zjob_Project::ensure_for_estimate( $real ), $as_job( $real ) ), '  nor either while it cannot tell' );
$db->fail = null;
ZEST_Privacy_View::cols_changed();

echo "== its paper\n";
$paper = static function ( int $who, int $id ): string { as_user( $who ); return ZEST_Doc_Renderer::render_estimate( $id ); };
ok( false !== strpos( $paper( ROBIN, $id ), 'Test Customer Alex' ), 'opens for the administrator' );
foreach ( array( MORGAN, CASEY, ALEX, RILEY, 0 ) as $who ) { same( '', $paper( $who, $id ), "is not there for user {$who}" ); }
as_user( ROBIN );
same( 0, (int) ZEST_Doc_Renderer::convert_estimate_to_invoice( $id ), 'never becomes an invoice' );

echo "== its email\n";
$db->query( "DELETE FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_%'" );
as_user( PV );
$count = static function () use ( $db ) { return (string) $db->get_var( "SELECT option_value FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_send%'" ); };
foreach ( array( (string) $real, '999', 'x' ) as $x ) { said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => $x ) ), 'not_here', 400, "an estimate that is not its own test ({$x})" ); }
as_user( SECOND );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'not_here', 400, 'nor another account\'s' );
as_user( PV );
update_option( 'zdz_privacy_view_dm_to', MORGAN );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'mail', 400, 'another administrator was chosen since it was made: not sent' );
update_option( 'zdz_privacy_view_dm_to', 0 );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'no_admin', 400, 'none is chosen: not sent' );
update_option( 'zdz_privacy_view_dm_to', ROBIN );
$GLOBALS['est_site']['mail_fails'] = true;
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'not_sent', 400, 'the mailer refused it' );
$GLOBALS['est_site']['mail_fails'] = false;
same( array( null, 'created', '0', array() ), array( row( $id )['sent_at'], row( $id )['status'], $count(), est_site_mail() ), '  so it is not sent, and not counted' );
/* Other parts of a site that add to every message. */
$meddle = static function ( $a ) { $a['to'] = array( $a['to'], 'jordan@example.com' ); $a['headers'][] = 'Bcc: sam@example.com'; $a['headers'][] = 'cc : casey@example.com'; return $a; };
$copy   = static function ( $m ) { $m->addBCC( 'quinn@example.com' ); };
add_filter( 'wp_mail', $meddle );
add_action( 'phpmailer_init', $copy );
$from = count( $GLOBALS['est_site']['fired'] );
$r    = est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) );
$mail = est_site_mail()[0] ?? array( 'to' => null, 'headers' => array(), 'body' => '', 'subject' => '' );
same( array( 'sent' => true, 'to' => 'admin' ), $r->data, 'sent' );
same( array( 'robin@example.com' ), $mail['to'], 'to the administrator and nobody else, whatever other parts of the site add to a message' );
ok( ! preg_grep( '/cc\s*:/i', $mail['headers'] ), '  no copy in its headers either', $mail['headers'] );
ok( false !== strpos( $mail['subject'], 'Test estimate ' . $num ) && false !== strpos( $mail['body'], 'it was sent to you alone' ) && false !== strpos( $mail['body'], 'Test Customer Alex' ), 'it says what it is, and holds the paper', $mail['subject'] );
same( array( array(), array() ), array( array_values( array_intersect( $told, est_site_fired( $from ) ) ), $GLOBALS['est_site']['outside'] ), 'no app was told, no system asked' );
$sent = row( $id );
same( array( 'sent', '1', (string) PV ), array( $sent['status'], $count(), (string) $sent['approved_by'] ), 'its row says it was sent; counted once' );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'just_sent', 400, 'not twice in a minute' );
delete_transient( 'zest_pv_sent_' . $id );
$db->held = array( 'zest_pv_send_' . $id );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'sending', 400, 'two at once: one waits' );
$db->held = array();
$quiet = static function ( $m ) { $m->clearAllRecipients(); };
add_action( 'phpmailer_init', $quiet, PHP_INT_MAX );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'not_sent', 400, 'a copy of the site that lets nothing out still has the last word' );
remove_action( 'phpmailer_init', $quiet, PHP_INT_MAX );
wp_mail( 'alex@example.com', 'x', 'x', array() );
same( array( 'alex@example.com', 'jordan@example.com', 'sam@example.com', 'casey@example.com', 'quinn@example.com' ), est_site_mail()[1]['to'], 'the next message is not touched by any of this' );
remove_filter( 'wp_mail', $meddle );
remove_action( 'phpmailer_init', $copy );
for ( $i = 0; $i < 4; $i++ ) { delete_transient( 'zest_pv_sent_' . $id ); $five[] = est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) )->ok; }
delete_transient( 'zest_pv_sent_' . $id );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'day_full', 429, 'five emails a day' );
same( array( true, true, true, true ), $five, '  and no fewer' );

echo "== yes, as the customer\n";
foreach ( array( MORGAN, CASEY, ALEX, RILEY ) as $who ) {
	as_user( $who );
	$r = est_site_post( 'zest_pv_accept', array( 'estimate_id' => (string) $id ) );
	$q = est_site_post( 'zest_pv_remove', array( 'estimate_id' => (string) $id ) );
	same( array( false, 403, false, 403 ), array( $r->ok, $r->status, $q->ok, $q->status ), "not for user {$who} to say, nor to remove it" );
}
as_user( ROBIN );
said_no( est_site_post( 'zest_pv_accept', array( 'estimate_id' => (string) $real ) ), 'not_here', 400, 'a real estimate is not accepted this way' );
said_no( est_site_post( 'zest_pv_remove', array( 'estimate_id' => (string) $real ) ), 'not_here', 400, '  nor removed' );
$from = count( $GLOBALS['est_site']['fired'] );
same( array( 'accepted' => true ), est_site_post( 'zest_pv_accept', array( 'estimate_id' => (string) $id ) )->data, 'the administrator says yes' );
$yes = row( $id );
same( array( 'accepted', (string) ROBIN, 'manual' ), array( $yes['status'], (string) $yes['accepted_by'], $yes['accepted_source'] ), '  it is on the row' );
same( array( array(), array(), array() ), array( array_values( array_intersect( $told, est_site_fired( $from ) ) ), $GLOBALS['est_site']['outside'], array_values( array_intersect( $GLOBALS['est_site']['cron'], array( 'zest_accept_announce' ) ) ) ), '  no app was told, now or later; no system asked' );
same( array( 'accepted' => true ), est_site_post( 'zest_pv_accept', array( 'estimate_id' => (string) $id ) )->data, 'said twice is said once' );
same( $yes, row( $id ), '  the first yes stands' );
ok( ! ZEST_Accept_Watch::stamp( $yes, 'billing', 0 ) && row( $id ) === $yes, 'no other path records it again' );
as_user( PV );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $id ) ), 'not_again', 400, 'an accepted one is not sent again' );
said_no( est_site_post( 'zest_pv_remove', array( 'estimate_id' => (string) $id ) ), 'stays', 400, '  and the account does not remove it' );
same( array( $real, $real2 ), array_values( array_reverse( $ids( ROBIN, 'rows' ) ) ), 'and it is still on nobody\'s list' );

echo "== removed\n";
as_user( PV );
$r = est_site_post( 'zest_pv_remove', array( 'estimate_id' => (string) $other ) );
same( array( 'removed' => true ), $r->data, 'the account removes its own' );
$gone = row( $other );
ok( ! empty( $gone['pv_removed_at'] ) && PV === (int) $gone['pv_test'], 'the row is kept, marked' );
said_no( est_site_post( 'zest_pv_remove', array( 'estimate_id' => (string) $other ) ), 'not_here', 400, 'once' );
said_no( est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $other ) ), 'not_here', 400, 'it is not sent' );
as_user( ROBIN );
said_no( est_site_post( 'zest_pv_accept', array( 'estimate_id' => (string) $other ) ), 'not_here', 400, 'nor accepted' );
same( 404, est_site_post( 'zest_line_edits_load', array( 'id' => (string) $other ) )->status, 'nor opened, by its administrator either' );
same( array( '', array( $id ), array( $id ) ), array( $paper( ROBIN, $other ), $ids( ROBIN, 'tests' ), $ids( PV, 'tests' ) ), 'its paper is gone, and it is on neither list' );
same( array( 'message' => 'Estimate not found.' ), est_site_post( 'zest_pv_estimate', array( 'id' => (string) $other ) )->data, 'the account looks: not there' );
ok( ! ZEST_Accept_Watch::stamp( $gone, 'manual', ROBIN ) && null === row( $other )['accepted_at'], 'and nothing is recorded on it any more' );
as_user( ROBIN );
same( array( 'removed' => true ), est_site_post( 'zest_pv_remove', array( 'estimate_id' => (string) $id ) )->data, 'the administrator removes an accepted one' );
same( array( array(), array() ), array( $ids( ROBIN, 'tests' ), $ids( PV, 'tests' ) ), 'then there is none' );
$last = a_real_one( array( 'billing_doc_num' => '1002', 'billing_doc_id' => '502' ) );
ok( $last > max( $id, $other ), 'and no other estimate is given its id' );

echo "== without the marks\n";
$new = made();
ok( $new > 0, 'another one' );
$db->fail = static function ( $sql ) { return false !== strpos( $sql, 'SHOW COLUMNS FROM wp_zest_estimates' ); };
ZEST_Privacy_View::cols_changed();
same( array( null, true, ' AND pv_test = 0' ), array( ZEST_Privacy_View::marks_state(), ZEST_Privacy_View::has_col(), ZEST_Privacy_View::real_sql() ), 'when the database does not say whether they are there, every filter stays on' );
$j = reading();
as_user( PV );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $j ) ), 'updating', 400, '  and no test estimate is made' );
same( array( $last ), array_slice( $ids( CASEY, 'rows' ), 0, 1 ), '  the lists go on without tests' );
$db->fail = static function ( $sql ) { return false !== strpos( $sql, 'SELECT pv_test, pv_removed_at FROM' ); };
$part = array( 'id' => $new, 'billing_doc_num' => 'x', 'created_by' => PV );
same( array( false, false, true ), array( ZEST_Privacy_View::sees_row( $part, ROBIN ), ZEST_Access::may_open( $part, ROBIN ), ZEST_Privacy_View::may_be_test( $part ) ), 'a row whose marks cannot be read opens for nobody, and nothing works on it' );
$db->fail = null;
ZEST_Privacy_View::cols_changed();
same( array( true, true, false ), array( ZEST_Privacy_View::sees_row( $part, ROBIN ), ZEST_Privacy_View::sees_row( $part, PV ), ZEST_Privacy_View::sees_row( $part, CASEY ) ), 'a row read without them is asked about by its id' );
/* A site from before: the table without the two columns. */
$db->query( 'DELETE FROM wp_zest_estimates WHERE pv_test > 0' );
$db->query( 'ALTER TABLE wp_zest_estimates DROP COLUMN pv_test' );
$db->query( 'ALTER TABLE wp_zest_estimates DROP COLUMN pv_removed_at' );
ZEST_Privacy_View::cols_changed();
same( array( false, '' ), array( ZEST_Privacy_View::marks_state(), ZEST_Privacy_View::real_sql() ), 'before the upgrade the statements are as they were' );
same( array( $last ), array_slice( $ids( CASEY, 'rows' ), 0, 1 ), '  and the lists work' );
same( array(), $ids( ROBIN, 'tests' ), '  with no test in them' );
as_user( PV );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $j ) ), 'updating', 400, '  none is made' );
same( array( false, array() ), array( get_option( ZEST_Doc_Renderer::PAY_NAMES_OPT ), ZEST_Doc_Renderer::pay_names() ), 'a new site names no way to pay on its paper' );
update_option( 'zest_db_version', '1.29.0' );
$db->fail = static function ( $sql ) { return false !== strpos( $sql, 'ALTER TABLE wp_zest_estimates' ); };
ZEST_DB::maybe_upgrade();
same( '1.29.0', get_option( 'zest_db_version' ), 'an upgrade that could not add them is not done' );
$db->fail = null;
ZEST_DB::maybe_upgrade();
same( array( ZEST_DB::DB_VERSION, true ), array( get_option( 'zest_db_version' ), ZEST_Privacy_View::marks_state() ), 'and runs again until it is' );
same( array( 'PO', 'Check', 'ACH', 'Card' ), ZEST_Doc_Renderer::pay_names(), 'an updated site goes on naming the ways its paper named, as its own list' );
update_option( ZEST_Doc_Renderer::PAY_NAMES_OPT, array( 'Cash' ) );
update_option( 'zest_db_version', '1.28.0' );
ZEST_DB::maybe_upgrade();
same( array( 'Cash' ), ZEST_Doc_Renderer::pay_names(), 'a list it has is never written over' );
update_option( ZEST_Doc_Renderer::PAY_NAMES_OPT, array() );
ZEST_DB::install();
same( array(), ZEST_Doc_Renderer::pay_names(), 'and one it emptied stays empty' );
$r = est_site_post( 'zest_pv_create', array( 'job_id' => $j ) );
ok( true === $r->ok, 'then one can be made' );

echo "== a site with no billing system, no CRM and no Ai\n";
$GLOBALS['est_site']['connected'] = false;
update_option( 'zest_ai_route', 'gateway' );
$db->query( "DELETE FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_n\\_%'" );
$j = reading( "2 widgets\n1 gadget" );
$r = est_site_post( 'zest_pv_status', array( 'job_id' => $j ) );
same( array( 'status' => 'done', 'review' => array( 'name' => 'Test Customer estimate', 'street' => '', 'lines' => array( array( 'qty' => 2, 'product' => 'Example Widget', 'size' => '', 'priced' => true ), array( 'qty' => 1, 'product' => 'Example Gadget', 'size' => '', 'priced' => true ) ), 'words_left_out' => 0 ) ), $r->data, 'read from the catalog; nobody was named' );
$r = est_site_post( 'zest_pv_create', array( 'job_id' => $j ) );
$g = (int) ( $r->data['estimate_id'] ?? 0 );
same( array( 'sent' => true, 'to' => 'admin' ), est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $g ) )->data, 'made and sent all the same' );

echo "== where Jobs has its own part for test Projects\n";
$project = static function ( int $of ) use ( $db ) { return (string) $db->get_var( "SELECT work_item_id FROM wp_zdz_work_item_refs WHERE `system` = 'estimate' AND external_id = '{$of}'" ); };
$one     = made();
same( '', $project( $one ), 'without it, nothing is made there' );
require_once $jobs_app . 'class-zjob-project-pv-test.php';
$early = made();
ok( $early > $one && '' === $project( $early ) && 0 === $as_job( $early ), 'nor while that part has no table to keep the mark in: no Project, no job' );
ZJOB_Project_PV_Test::install();
same( true, ZJOB_Project_PV_Test::ready(), 'its table is made' );
$two = made();
$pid = $project( $two );
ok( Zdz_Ulid::is_valid( $pid ), 'then the estimate has its Project at once', $pid );
same( PV, ZJOB_Project_PV_Test::of( $pid ), '  marked as the account\'s test' );
same( array( true, true, false, false, false ), array_map( static function ( $u ) use ( $pid ) { return ZJOB_Project_PV_Test::sees( $u, $pid ); }, array( PV, ROBIN, MORGAN, CASEY, SECOND ) ), '  for the account and its administrator, by the platform\'s own word on who they are' );
same( array( true, true ), array( in_array( $one, ZJOB_Project_PV_Test::unminted(), true ), in_array( $early, ZJOB_Project_PV_Test::unminted(), true ) ), '  and the sweep finds the ones made before' );
ok( ! array_intersect( array( $one, $early, $two ), Zjob_Project::unminted_estimate_ids( 50 ) ), '  in a window of their own, never among the real ones' );
ok( 0 === $as_job( $two ), 'a job of it goes to nobody but the two' );
same( array(), array_values( array_intersect( $told, est_site_fired( count( $GLOBALS['est_site']['fired'] ) - 40 ) ) ), '  still without an event' );

require_once $jobs_app . 'class-zjob-ajax.php';
$jobs_of = new ReflectionMethod( 'ZJOB_Project_PV_Test', 'jobs_of' );
$jobs_of->setAccessible( true );
$jobs_of->invoke( null, array( 'items_json' => json_encode( array( array( 'description' => 'Example Widget', 'quantity' => 2.5, 'unit_price' => 10 ), array( 'description' => 'Example Widget, small', 'quantity' => 0.5, 'unit_price' => 5 ), array( 'description' => 'Example Widget, large', 'quantity' => 1, 'unit_price' => 5 ) ) ), 'customer_name' => 'Test Customer Alex' ) + (array) $db->get_row( "SELECT * FROM wp_zest_estimates WHERE id = {$two}", ARRAY_A ) );
$did = (array) $db->get_row( 'SELECT qty, notes FROM ' . ZJOB_DB::table() . " WHERE estimate_id = {$two}", ARRAY_A );
same( array( 4.0, "2.5 x Example Widget\n0.5 x Example Widget, small\n1 x Example Widget, large" ), array( (float) ( $did['qty'] ?? 0 ), $did['notes'] ?? '' ), '  accepted, its job has every half piece' );

echo "== a database with no named locks\n";
$db->named = false;
$locks     = static function () use ( $db ) { return (int) $db->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'zest\\_pv\\_job\\_%' OR option_name LIKE 'zest\\_pv\\_send\\_%'" ); };
$j         = reading();
$db->insert( 'wp_options', array( 'option_name' => 'zest_pv_job_' . $j, 'option_value' => (string) ( time() - 60 ) ) );
said_no( est_site_post( 'zest_pv_create', array( 'job_id' => $j ) ), 'making', 400, 'two presses at once: one still waits' );
$db->update( 'wp_options', array( 'option_value' => (string) ( time() - 121 ) ), array( 'option_name' => 'zest_pv_job_' . $j ) );
$r = est_site_post( 'zest_pv_create', array( 'job_id' => $j ) );
ok( true === $r->ok && 0 === $locks(), 'what a request that died left behind is cleared, and nothing stays', array( $r->data, $locks() ) );
ok( true === est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $r->data['estimate_id'] ) )->ok && 0 === $locks(), 'and it is sent' );
$db->named = true;

echo "== switched off again\n";
switches( 'look', 'off' );
as_user( PV );
$r = est_site_post( 'zest_pv_send', array( 'estimate_id' => (string) $g ) );
ok( $platform_no === $r->data, 'closed at once' );
as_user( ROBIN );
ok( array() !== $ids( ROBIN, 'tests' ) && true === est_site_post( 'zest_pv_remove', array( 'estimate_id' => (string) $two ) )->ok, 'the administrator still has them, to remove' );

est_site_done( 'test estimates' );
